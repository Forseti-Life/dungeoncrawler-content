<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectRef;
use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectStateEnvelope;
use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectStateProviderInterface;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Manages dungeon state snapshots with optimistic versioning backed by DB.
 */
class DungeonStateService implements ObjectStateProviderInterface {

  public const OBJECT_TYPE = 'dungeon';

  private Connection $database;
  private LoggerInterface $logger;
  private StateValidationService $stateValidationService;

  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    StateValidationService $state_validation_service
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler');
    $this->stateValidationService = $state_validation_service;
  }

  /**
   * Retrieve current dungeon state from dc_campaign_dungeons.
   *
   * @param string $dungeon_id
   *   Dungeon/map identifier.
   * @param int|null $campaign_id
   *   Optional campaign scoping.
   */
  public function getState(string $dungeon_id, int $campaign_id): array {
    $record = $this->database->select('dc_campaign_dungeons', 'd')
      ->fields('d', ['dungeon_data', 'campaign_id', 'dungeon_id', 'created', 'updated', 'name', 'description', 'theme'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('campaign_id', $campaign_id)
      ->orderBy('updated', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!$record) {
      throw new \InvalidArgumentException('Dungeon not found', 404);
    }

    $decoded = $this->decodeStoredPayload((string) ($record['dungeon_data'] ?? ''), $dungeon_id, $campaign_id);

    $state = $decoded['state'] ?? ($decoded['dungeon_state'] ?? []);
    if (is_array($state)) {
      $this->backfillDungeonStateAliases($state, $dungeon_id);
    }
    $meta = $decoded['state_meta'] ?? [];
    $version = (int) ($meta['version'] ?? $record['updated'] ?? $record['created'] ?? 0);
    $updated_at = $meta['updatedAt'] ?? ($record['updated'] ? date('c', (int) $record['updated']) : date('c'));

    return [
      'dungeonId' => (string) ($decoded['dungeon_id'] ?? $record['dungeon_id'] ?? $dungeon_id),
      'campaignId' => (int) $campaign_id,
      'name' => $record['name'] ?? ($decoded['name'] ?? ''),
      'description' => $record['description'] ?? ($decoded['description'] ?? ''),
      'theme' => $record['theme'] ?? ($decoded['theme'] ?? NULL),
      'state' => $state,
      'version' => $version,
      'updatedAt' => $updated_at,
    ];
  }

  /**
   * Replace dungeon state with optimistic locking using dc_campaign_dungeons.
   */
  public function setState(string $dungeon_id, array $state, ?int $expected_version, int $campaign_id): array {
    $current = NULL;
    try {
      $current = $this->getState($dungeon_id, $campaign_id);
    }
    catch (\InvalidArgumentException $e) {
      // Missing record is allowed for first save; conflicts still bubble.
    }

    $current_version = (int) ($current['version'] ?? 0);

    if ($expected_version !== NULL && $expected_version !== $current_version) {
      $this->logger->warning('Dungeon state version conflict for {id}: expected {expected} got {current}', [
        'id' => $dungeon_id,
        'expected' => $expected_version,
        'current' => $current_version,
      ]);
      throw new \InvalidArgumentException('Version conflict', 409);
    }

    $state = $this->normalizeDungeonStatePayload($state);
    $this->assertValidDungeonStatePayload($state);
    $query = $this->database->select('dc_campaign_dungeons', 'd')
      ->fields('d', ['dungeon_data', 'campaign_id', 'name', 'description', 'theme'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('campaign_id', $campaign_id)
      ->range(0, 1);

    $record = $query->execute()->fetchAssoc();

    $now = time();
    $dungeon_data = $record
      ? $this->decodeStoredPayload((string) ($record['dungeon_data'] ?? ''), $dungeon_id, $campaign_id)
      : [];

    $next_version = $current_version + 1;
    $meta = [
      'version' => $next_version,
      'updatedAt' => date('c'),
    ];

    $dungeon_data['state'] = $state;
    $dungeon_data['state_meta'] = $meta;
    $dungeon_data['dungeon_id'] = $dungeon_data['dungeon_id'] ?? $dungeon_id;
    $dungeon_data['campaign_id'] = $campaign_id;

    $name = $record['name'] ?? ($dungeon_data['name'] ?? ('Dungeon ' . $dungeon_id));
    $description = $record['description'] ?? ($dungeon_data['description'] ?? NULL);
    $theme = $record['theme'] ?? ($dungeon_data['theme'] ?? NULL);
    $encoded = json_encode($dungeon_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

    if ($record) {
      $this->database->update('dc_campaign_dungeons')
        ->fields([
          'dungeon_data' => $encoded,
          'name' => $name,
          'description' => $description,
          'theme' => $theme,
          'updated' => $now,
        ])
        ->condition('dungeon_id', $dungeon_id)
        ->condition('campaign_id', $campaign_id)
        ->execute();
    }
    else {
      $this->database->insert('dc_campaign_dungeons')
        ->fields([
          'campaign_id' => $campaign_id,
          'dungeon_id' => $dungeon_id,
          'name' => $name,
          'description' => $description,
          'theme' => $theme,
          'dungeon_data' => $encoded,
          'created' => $now,
          'updated' => $now,
        ])
        ->execute();
    }

    return [
      'dungeonId' => (string) $dungeon_id,
      'campaignId' => $campaign_id,
      'state' => $state,
      'version' => $next_version,
      'updatedAt' => date('c', $now),
    ];
  }

  /**
   * Requires an intact dungeon object before reading or replacing its state.
   */
  private function decodeStoredPayload(string $encoded, string $dungeon_id, int $campaign_id): array {
    try {
      $object = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
      $payload = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException("dungeon_state_payload_invalid:{$campaign_id}:{$dungeon_id}", 0, $exception);
    }
    if (!$object instanceof \stdClass || !is_array($payload)) {
      throw new \UnexpectedValueException("dungeon_state_payload_invalid:{$campaign_id}:{$dungeon_id}");
    }
    return $payload;
  }

  /**
   * Normalize dungeon runtime state into canonical storage shape.
   */
  private function normalizeDungeonStatePayload(array $state): array {
    $allowed_keys = [
      'is_fully_generated',
      'isFullyGenerated',
      'rooms_generated',
      'roomsGenerated',
      'rooms_explored',
      'roomsExplored',
      'boss_defeated',
      'bossDefeated',
      'completion_percent',
      'completionPercent',
      'first_entered_at',
      'firstEnteredAt',
      'last_visited_at',
      'lastVisitedAt',
      'times_visited',
      'timesVisited',
      'dungeonId',
    ];
    $unknown_keys = array_values(array_diff(array_keys($state), $allowed_keys));
    if ($unknown_keys !== []) {
      throw new \InvalidArgumentException('Dungeon state contains unknown properties: ' . implode(', ', $unknown_keys), 400);
    }

    return $this->stateValidationService->normalizeDungeonState($state);
  }

  /**
   * Validate dungeon runtime payload against the canonical level-state contract.
   */
  private function assertValidDungeonStatePayload(array $state): void {
    $validation = $this->stateValidationService->validateDungeonState($state);
    if (!($validation['valid'] ?? FALSE)) {
      throw new \InvalidArgumentException('Dungeon state failed validation: ' . implode('; ', $validation['errors'] ?? []), 400);
    }
  }

  /**
   * Add compatibility aliases for downstream callers.
   */
  private function backfillDungeonStateAliases(array &$state, string $dungeon_id): void {
    $state['dungeonId'] = $dungeon_id;
    foreach ([
      'isFullyGenerated' => 'is_fully_generated',
      'roomsGenerated' => 'rooms_generated',
      'roomsExplored' => 'rooms_explored',
      'bossDefeated' => 'boss_defeated',
      'completionPercent' => 'completion_percent',
      'firstEnteredAt' => 'first_entered_at',
      'lastVisitedAt' => 'last_visited_at',
      'timesVisited' => 'times_visited',
    ] as $alias => $canonical) {
      if (array_key_exists($canonical, $state) && !array_key_exists($alias, $state)) {
        $state[$alias] = $state[$canonical];
      }
    }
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
    $campaign_id = $ref->requireContextInt('campaign_id', 'Dungeon state requires campaign_id context.');
    $state = $this->getState($ref->objectId, $campaign_id);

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
