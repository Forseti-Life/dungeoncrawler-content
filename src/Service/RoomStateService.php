<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectRef;
use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectStateEnvelope;
use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectStateProviderInterface;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Event\RoomDiscoveredEvent;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Manages per-room runtime state with optimistic versioning.
 */
class RoomStateService implements ObjectStateProviderInterface {

  public const OBJECT_TYPE = 'room';

  /**
   * Normalize the canonical room visibility identifiers.
   */
  public static function visibleHexIds(array $state): array {
    $visible = $state['visible_hex_ids'] ?? $state['visibleHexIds'] ?? [];
    if (!is_array($visible)) {
      throw new \UnexpectedValueException('Room visible hex IDs must be an array.');
    }
    return array_values(array_filter(array_map(
      static fn($id): string => strtolower(trim((string) $id)),
      $visible
    )));
  }

  /**
   * Check a room hex against the canonical room visibility state.
   */
  public static function isHexVisible(array $state, string $room_id, bool $active_room, array $hex): bool {
    return self::isHexVisibleInLookup(
      array_fill_keys(self::visibleHexIds($state), TRUE),
      $room_id,
      $active_room,
      $hex
    );
  }

  /**
   * Check visibility using previously normalized visible hex IDs.
   */
  public static function isHexVisibleInLookup(array $visible_lookup, string $room_id, bool $active_room, array $hex): bool {
    if ($visible_lookup === []) {
      return $active_room;
    }
    $ids = [
      (string) ($hex['h3_index_res14'] ?? ''),
      trim((string) ($hex['hex_id'] ?? $hex['hexId'] ?? $hex['id'] ?? '')),
      sprintf('%s:%d:%d', $room_id, $hex['q'], $hex['r']),
    ];
    foreach (array_filter($ids) as $id) {
      if (isset($visible_lookup[strtolower($id)])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private Connection $database;
  private LoggerInterface $logger;
  private EventDispatcherInterface $eventDispatcher;
  private StateValidationService $stateValidationService;

  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    EventDispatcherInterface $event_dispatcher,
    StateValidationService $state_validation_service
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler');
    $this->eventDispatcher = $event_dispatcher;
    $this->stateValidationService = $state_validation_service;
  }

  /**
   * Toggle a placed door in the campaign's hex container.
   *
   * The caller authorizes the actor and owns the action transaction.
   */
  public function toggleHexDoor(int $campaign_id, string $actor_id, string $room_id, array $coordinates, string $hex_id, string $object_id, bool $expected_passable): bool {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Hex door changes require an action transaction.');
    }
    if ($campaign_id <= 0 || $actor_id === '' || $room_id === '' || $hex_id === '' || $object_id === '') {
      throw new \InvalidArgumentException('Hex door change requires campaign, hex and object identities.');
    }
    CampaignActorLock::acquire($this->database, $campaign_id);
    $actor = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_h3', 'position_world_id', 'position_level_id', 'is_active'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $actor_id)
      ->range(0, 2)->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $actor_h3 = count($actor) === 1 ? strtolower(trim((string) ($actor[0]['position_h3'] ?? ''))) : '';
    if ($actor_h3 === '' || empty($actor[0]['is_active'])) {
      throw new \DomainException('The actor has no valid hex position.');
    }
    $resolver = new NativeRoomPositionResolver($this->database);
    $world_id = (string) ($actor[0]['position_world_id'] ?? '');
    $level_id = (int) ($actor[0]['position_level_id'] ?? 0);
    $from = $resolver->findTuple($campaign_id, $world_id, $level_id, $actor_h3);
    $target = $resolver->findTuple($campaign_id, $world_id, $level_id, strtolower($hex_id));
    if ($from === NULL || $target === NULL
      || $target['h3_index'] !== strtolower($hex_id)
      || strtolower((string) ($actor[0]['position_h3'] ?? '')) !== $from['h3_index']
      || H3SpatialHelper::h3GridDistance($from['h3_index'], $target['h3_index']) > 1) {
      throw new \DomainException('The door is not within reach.');
    }
    if ($from['dungeon_id'] !== $target['dungeon_id']) {
      $dungeons = $this->database->select('dc_campaign_maps', 'd')
        ->fields('d', ['dungeon_id', 'dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', [$from['dungeon_id'], $target['dungeon_id']], 'IN')
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($dungeons) !== 2) {
        throw new \RuntimeException('Door reach requires two unique campaign districts.');
      }
      $contexts = [];
      foreach ($dungeons as $dungeon) {
        $contexts[(string) $dungeon['dungeon_id']] = NativeH3ScopeService::mapContextId((string) $dungeon['dungeon_data']);
      }
      if (count($contexts) !== 2 || ($contexts[$from['dungeon_id']] ?? NULL) === NULL
        || $contexts[$from['dungeon_id']] !== ($contexts[$target['dungeon_id']] ?? NULL)) {
        throw new \DomainException('The door is not within reach.');
      }
    }
    $room = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->forUpdate()
      ->execute()->fetchAssoc();
    if (!$room) {
      throw new \DomainException('The door hex is unavailable.');
    }
    $layout = json_decode((string) $room['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($layout) || !is_array($layout['hexes'] ?? NULL)) {
      throw new \UnexpectedValueException('The door hex container is invalid.');
    }
    $matches = [];
    foreach ($layout['hexes'] as $hex_index => $hex) {
      if (!is_array($hex) || strtolower((string) ($hex['h3_index_res14'] ?? '')) !== strtolower($hex_id)) {
        continue;
      }
      foreach ((array) ($hex['objects'] ?? []) as $index => $object) {
        if (!is_array($object)) {
          throw new \UnexpectedValueException('Hex objects must be objects.');
        }
        $definition_id = (string) ($object['object_id'] ?? $object['id'] ?? $object['content_id'] ?? '');
        $instance_id = (string) ($object['object_instance_id'] ?? $object['instance_id'] ?? '');
        if ($instance_id === '') {
          $instance_id = sprintf('%s:%s:%s:%d', $room_id, $hex_id, $definition_id, $index);
        }
        if ($instance_id === $object_id) {
          $matches[] = [$hex_index, $index];
        }
      }
    }
    if (count($matches) !== 1) {
      throw new \DomainException('The door object is unavailable or ambiguous.');
    }
    [$hex_index, $object_index] = $matches[0];
    $fog_state = $this->database->select('dc_campaign_district_states', 's')
      ->fields('s', ['fog_state'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->forUpdate()
      ->execute()->fetchField();
    if ($fog_state === FALSE) {
      throw new \RuntimeException('The door hex has no room visibility state.');
    }
    $state = json_decode((string) $fog_state, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($state)) {
      throw new \UnexpectedValueException('The door hex visibility state is invalid.');
    }
    $actor_in_room = is_array($from) && (string) ($from['room_id'] ?? '') === $room_id;
    if (!self::isHexVisible($state, $room_id, $actor_in_room, $layout['hexes'][$hex_index])) {
      throw new \DomainException('The door hex is not visible.');
    }
    $object = &$layout['hexes'][$hex_index]['objects'][$object_index];
    if (($object['category'] ?? NULL) !== 'door' || !is_bool($object['passable'] ?? NULL)
      || $object['passable'] !== $expected_passable) {
      throw new \DomainException('The door is unavailable or its state has changed.');
    }
    $object['passable'] = !$expected_passable;
    $object['blocks_movement'] = $expected_passable;
    unset($object);
    $updated = $this->database->update('dc_campaign_districts')
      ->fields([
        'layout_data' => json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'updated' => time(),
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->execute();
    if ((int) $updated !== 1) {
      throw new \RuntimeException('Failed to persist the door hex.');
    }
    return !$expected_passable;
  }

  /**
   * Get room state for a campaign.
   *
   * @param bool $include_layout
   *   Whether to load the room layout in the returned room data.
   *
   * @throws \InvalidArgumentException 404 when not found.
   */
  public function getState(int $campaign_id, string $room_id, bool $include_layout = TRUE): array {
    // Static room definition (layout, contents, tags).
    $room_fields = ['room_id', 'campaign_id', 'name', 'description', 'environment_tags', 'contents_data'];
    if ($include_layout) {
      $room_fields[] = 'layout_data';
    }
    $room = $this->database->select('dc_campaign_districts', 'c')
      ->fields('c', $room_fields)
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!$room) {
      throw new \InvalidArgumentException('Room not found', 404);
    }

    // Runtime state row.
    $record = $this->database->select('dc_campaign_district_states', 'r')
      ->fields('r', ['room_id', 'campaign_id', 'is_cleared', 'fog_state', 'last_visited', 'updated'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!$record) {
      throw new \InvalidArgumentException('Room state not found', 404);
    }

    $state = json_decode($record['fog_state'] ?? '', TRUE);
    if (!is_array($state)) {
      $state = [];
    }

    $state['cleared'] = (bool) ($state['cleared'] ?? $record['is_cleared'] ?? 0);
    $state['isCleared'] = (bool) $state['cleared'];
    if (isset($state['visible_hex_ids']) && is_array($state['visible_hex_ids']) && !isset($state['visibleHexIds'])) {
      $state['visibleHexIds'] = $state['visible_hex_ids'];
    }

    $environment_tags = json_decode($room['environment_tags'] ?? '', TRUE);
    if (!is_array($environment_tags)) {
      $environment_tags = [];
    }

    $layout = $include_layout ? json_decode($room['layout_data'] ?? '', TRUE) : [];
    if (!is_array($layout)) {
      $layout = [];
    }

    $contents = json_decode($room['contents_data'] ?? '', TRUE);
    if (!is_array($contents)) {
      $contents = [];
    }

    // Fetch runtime entity instances for this room.
    $entities_query = $this->database->select('dc_campaign_characters', 'e')
      ->fields('e', ['instance_id', 'type', 'character_id', 'state_data', 'position_h3', 'position_world_id', 'position_level_id'])
      ->condition('campaign_id', $campaign_id)
      ->execute();

    $runtime_entities = [];
    while ($entity = $entities_query->fetchAssoc()) {
      $h3 = strtolower(trim((string) ($entity['position_h3'] ?? '')));
      if ($h3 === '') {
        continue;
      }
      $native = (new NativeRoomPositionResolver($this->database))->findTuple(
        $campaign_id,
        (string) ($entity['position_world_id'] ?? ''),
        (int) ($entity['position_level_id'] ?? 0),
        $h3,
      );
      if (!is_array($native) || (string) $native['room_id'] !== $room_id) {
        continue;
      }
      $entity_state = json_decode($entity['state_data'] ?? '{}', TRUE);
      if (!is_array($entity_state)) {
        $entity_state = [];
      }

      $runtime_entities[] = [
        'instanceId' => $entity['instance_id'],
        'type' => $entity['type'],
        'characterId' => (int) $entity['character_id'],
        'state' => $entity_state,
      ];
    }

    // Merge runtime entities with static contents (keep contents_data as template).
    // Runtime entities take precedence and are added to the entities array.
    if (!isset($contents['entities'])) {
      $contents['entities'] = [];
    }
    $contents['entities'] = array_merge($contents['entities'], $runtime_entities);

    // Limit layout hexes to those currently visible/LOS to the player to avoid leaking fogged areas.
    $visible_ids = [];
    if (isset($state['visibleHexIds']) && is_array($state['visibleHexIds'])) {
      $visible_ids = $state['visibleHexIds'];
    }
    elseif (isset($state['visible_hex_ids']) && is_array($state['visible_hex_ids'])) {
      $visible_ids = $state['visible_hex_ids'];
    }

    if (!empty($visible_ids) && isset($layout['hexes']) && is_array($layout['hexes'])) {
      $layout['hexes'] = array_values(array_filter($layout['hexes'], function ($hex) use ($visible_ids) {
        $id = $hex['id'] ?? $hex['hex_id'] ?? $hex['uuid'] ?? NULL;
        return $id !== NULL && in_array($id, $visible_ids, TRUE);
      }));
    }

    // Filter contents to only those placed in visible hexes, if placement data has hex refs.
    if (!empty($visible_ids) && isset($contents['objects']) && is_array($contents['objects'])) {
      $contents['objects'] = array_values(array_filter($contents['objects'], function ($obj) use ($visible_ids) {
        $hex_ref = $obj['hex_id'] ?? $obj['hexId'] ?? $obj['position']['hexId'] ?? NULL;
        return $hex_ref === NULL || in_array($hex_ref, $visible_ids, TRUE);
      }));
    }

    // Filter entities to only those in visible hexes or without location.
    // Also filter hidden/trap entities unless they are detected.
    if (!empty($visible_ids) && isset($contents['entities']) && is_array($contents['entities'])) {
      $contents['entities'] = array_values(array_filter($contents['entities'], function ($ent) use ($visible_ids) {
        // Check hex visibility.
        $hex_ref = $this->extractHexReference($ent);
        $in_visible_hex = $hex_ref === NULL || in_array($hex_ref, $visible_ids, TRUE);
        
        if (!$in_visible_hex) {
          return FALSE;
        }

        return self::shouldShowEntity($ent);
      }));
    }
    elseif (isset($contents['entities']) && is_array($contents['entities'])) {
      // Even without visibility filtering, apply detection rules.
      $contents['entities'] = array_values(array_filter($contents['entities'], function ($ent) {
        return self::shouldShowEntity($ent);
      }));
    }

    return [
      'campaignId' => $campaign_id,
      'roomId' => $record['room_id'],
      'room' => [
        'roomId' => $room['room_id'],
        'name' => $room['name'],
        'description' => $room['description'],
        'environmentTags' => $environment_tags,
        'layout' => $layout,
        'contents' => $contents,
      ],
      'state' => $state,
      'version' => (int) ($record['updated'] ?? 0),
      'updatedAt' => $record['updated'] ? date('c', (int) $record['updated']) : date('c'),
    ];
  }

  /**
   * Set room state with optimistic locking on updated timestamp.
   *
   * @throws \InvalidArgumentException 404 when base row missing and expectedVersion provided.
   * @throws \InvalidArgumentException 409 on version conflict.
   */
  public function setState(int $campaign_id, string $room_id, string $dungeon_id, array $state, ?int $expected_version): array {
    $record = $this->database->select('dc_campaign_district_states', 'r')
      ->fields('r', ['room_id', 'campaign_id', 'is_cleared', 'fog_state', 'last_visited', 'updated'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!$record && $expected_version !== NULL) {
      throw new \InvalidArgumentException('Room state not found', 404);
    }

    $current_version = (int) ($record['updated'] ?? 0);
    if ($expected_version !== NULL && $expected_version !== $current_version) {
      $this->logger->warning('Room state version conflict for room {room} campaign {campaign}: expected {expected} got {current}', [
        'room' => $room_id,
        'campaign' => $campaign_id,
        'expected' => $expected_version,
        'current' => $current_version,
      ]);
      throw new \InvalidArgumentException('Version conflict', 409);
    }

    $state_payload = $this->normalizeRoomStatePayload($state);
    $this->assertValidRoomStatePayload($state_payload);
    $previous_state = $record
      ? json_decode((string) $record['fog_state'], TRUE, 512, JSON_THROW_ON_ERROR)
      : [];
    if (!is_array($previous_state)) {
      throw new \UnexpectedValueException('Stored room state must be a JSON object.');
    }
    $first_discovery = !empty($state_payload['explored']) && empty($previous_state['explored']);
    $now = time();
    $is_cleared = !empty($state_payload['cleared']) ? 1 : 0;
    $fog_state = json_encode($state_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $transaction = $this->database->startTransaction();
    try {
      if ($record) {
        $this->database->update('dc_campaign_district_states')
          ->fields([
            'is_cleared' => $is_cleared,
            'fog_state' => $fog_state,
            'last_visited' => $now,
            'updated' => $now,
          ])
          ->condition('campaign_id', $campaign_id)
          ->condition('room_id', $room_id)
          ->execute();
      }
      else {
        $this->database->insert('dc_campaign_district_states')
          ->fields([
            'campaign_id' => $campaign_id,
            'room_id' => $room_id,
            'is_cleared' => $is_cleared,
            'fog_state' => $fog_state,
            'last_visited' => $now,
            'updated' => $now,
          ])
          ->execute();
      }

      if ($first_discovery) {
        $room = $this->database->select('dc_campaign_districts', 'c')
          ->fields('c', ['name', 'description', 'environment_tags'])
          ->condition('campaign_id', $campaign_id)
          ->condition('room_id', $room_id)
          ->range(0, 1)
          ->execute()
          ->fetchAssoc();
        if (!is_array($room)) {
          throw new \RuntimeException("Cannot discover missing campaign room {$room_id} in campaign {$campaign_id}.");
        }
        $environment_tags = json_decode((string) ($room['environment_tags'] ?? '[]'), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($environment_tags)) {
          throw new \UnexpectedValueException("Campaign room {$room_id} has invalid environment tags.");
        }
        $event = new RoomDiscoveredEvent(
          $campaign_id, $room_id, $dungeon_id,
          $room['name'] ?? 'Unknown Room', $room['description'] ?? '',
          $environment_tags, (bool) $is_cleared
        );
        $this->eventDispatcher->dispatch($event, RoomDiscoveredEvent::NAME);
      }

      return $this->getState($campaign_id, $room_id);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  /**
   * Precreated room-state rows do not count as room discovery.
   */
  public function isDiscovered(int $campaign_id, string $room_id): bool {
    $json = $this->database->select('dc_campaign_district_states', 's')
      ->fields('s', ['fog_state'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)->execute()->fetchField();
    if ($json === FALSE) {
      return FALSE;
    }
    $state = json_decode((string) $json, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($state)) {
      throw new \UnexpectedValueException('Stored room state must be a JSON object.');
    }
    return !empty($state['explored']);
  }

  /**
   * Record an authoritative arrival without discarding existing room progress.
   */
  public function recordArrival(int $campaign_id, string $room_id, string $dungeon_id): void {
    $row = $this->database->select('dc_campaign_district_states', 'r')
      ->fields('r', ['fog_state', 'is_cleared'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)->execute()->fetchAssoc();
    $previous = $row
      ? json_decode((string) $row['fog_state'], TRUE, 512, JSON_THROW_ON_ERROR)
      : [];
    if (!is_array($previous)) {
      throw new \UnexpectedValueException("Campaign room {$room_id} has invalid fog state.");
    }
    $preserved = array_intersect_key($previous, array_fill_keys([
      'explored_at', 'explored_by_party', 'looted', 'traps_disarmed',
      'notes', 'visible_hex_ids',
    ], TRUE));
    $this->setState($campaign_id, $room_id, $dungeon_id, $preserved + [
      'roomId' => $room_id,
      'dungeonId' => $dungeon_id,
      'explored' => TRUE,
      'visibility' => 'visible',
      'isCleared' => !empty($row['is_cleared']),
    ], NULL);
  }

  /**
   * Normalize room runtime state into canonical storage shape.
   */
  private function normalizeRoomStatePayload(array $state): array {
    $allowed_keys = [
      'explored',
      'explored_at',
      'exploredAt',
      'explored_by_party',
      'exploredByParty',
      'cleared',
      'isCleared',
      'is_cleared',
      'looted',
      'traps_disarmed',
      'trapsDisarmed',
      'visibility',
      'notes',
      'visible_hex_ids',
      'visibleHexIds',
      'roomId',
      'dungeonId',
    ];
    $unknown_keys = array_values(array_diff(array_keys($state), $allowed_keys));
    if ($unknown_keys !== []) {
      throw new \InvalidArgumentException('Room state contains unknown properties: ' . implode(', ', $unknown_keys), 400);
    }

    $normalized = $this->stateValidationService->normalizeRoomState($state);

    if (isset($state['visible_hex_ids']) || isset($state['visibleHexIds'])) {
      $visible_hex_ids = $state['visible_hex_ids'] ?? $state['visibleHexIds'];
      if (!is_array($visible_hex_ids)) {
        throw new \InvalidArgumentException('Room state visible_hex_ids must be an array when provided.', 400);
      }
      $normalized['visible_hex_ids'] = array_values(array_map('strval', $visible_hex_ids));
    }

    return $normalized;
  }

  /**
   * Validate room runtime payload against the canonical room state contract.
   */
  private function assertValidRoomStatePayload(array $state): void {
    $validation = $this->stateValidationService->validateRoomState($state);
    if (!($validation['valid'] ?? FALSE)) {
      throw new \InvalidArgumentException('Room state failed validation: ' . implode('; ', $validation['errors'] ?? []), 400);
    }
  }

  /**
   * Extract hex reference from entity data.
   *
   * Supports multiple naming conventions:
   * - hex_id: snake_case (database convention)
   * - hexId: camelCase (API/frontend convention)
   * - position.hexId: nested structure
   * - state.hexId: state-embedded location
   *
   * @param array $entity
   *   Entity data array.
   *
   * @return string|null
   *   Hex reference or NULL if not found.
   */
  private function extractHexReference(array $entity): ?string {
    if (!empty($entity['hex_id'])) {
      return $entity['hex_id'];
    }
    if (!empty($entity['hexId'])) {
      return $entity['hexId'];
    }
    if (isset($entity['position']) && is_array($entity['position']) && !empty($entity['position']['hexId'])) {
      return $entity['position']['hexId'];
    }
    if (isset($entity['state']) && is_array($entity['state']) && !empty($entity['state']['hexId'])) {
      return $entity['state']['hexId'];
    }
    return NULL;
  }

  /**
   * Determine if entity should be shown based on detection rules.
   *
   * @param array $entity
   *   Entity data array.
   *
   * @return bool
   *   TRUE if entity should be visible, FALSE otherwise.
   */
  public static function shouldShowEntity(array $entity): bool {
    $entity_type = $entity['type'] ?? $entity['entity_type'] ?? '';
    $conditions = is_array($entity['state']['conditions'] ?? NULL)
      ? $entity['state']['conditions']
      : (is_array($entity['state']['character_data']['conditions'] ?? NULL)
        ? $entity['state']['character_data']['conditions']
        : []);
    $condition_names = array_map(
      static fn(mixed $condition): string => is_array($condition)
        ? strtolower(trim((string) (
          $condition['condition_type'] ?? $condition['name'] ?? ''
        )))
        : '',
      $conditions
    );
    $is_hidden = in_array('hidden', $condition_names, TRUE)
      || in_array('invisible', $condition_names, TRUE)
      || !empty($entity['hidden']) || !empty($entity['state']['hidden'])
      || !empty($entity['state']['metadata']['hidden']);
    $is_detected = !empty($entity['detected']) || !empty($entity['state']['detected']);

    // Traps are hidden by default unless detected.
    if ($entity_type === 'trap' && !$is_detected) {
      return FALSE;
    }

    // Hidden entities are not shown unless detected.
    if ($is_hidden && !$is_detected) {
      return FALSE;
    }

    return TRUE;
  }


  /**
   * {@inheritdoc}
   */
  public function objectType(): string {
    return self::OBJECT_TYPE;
  }

  /**
   * {@inheritdoc}
   */
  public function supports(string $object_type): bool {
    return $object_type === self::OBJECT_TYPE;
  }

  /**
   * {@inheritdoc}
   */
  public function getObjectState(ObjectRef $ref): ObjectStateEnvelope {
    $campaign_id = $ref->requireContextInt('campaign_id', 'Room state requires campaign_id context.');
    $state = $this->getState($campaign_id, $ref->objectId);

    return ObjectStateEnvelope::create(
      self::OBJECT_TYPE,
      $ref->objectId,
      self::class,
      self::class,
      'campaign_tables',
      $state,
      isset($state['version']) ? (int) $state['version'] : NULL,
      isset($state['updatedAt']) ? (string) $state['updatedAt'] : NULL,
    );
  }

}
