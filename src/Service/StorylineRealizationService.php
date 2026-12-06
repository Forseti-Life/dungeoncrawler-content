<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage;

/**
 * Realizes generated storyline assets and NPCs into library and campaign data.
 */
class StorylineRealizationService {

  private const ACTOR_ASSET_TYPES = ['actor', 'npc', 'npc_template', 'campaign_npc', 'character', 'creature'];

  private const LIBRARY_ACTOR_COPY_FIELDS = [
    'name', 'level', 'ancestry', 'class', 'hp_current', 'hp_max',
    'armor_class', 'experience_points', 'character_data', 'default_character_data',
    'default_locations', 'portrait', 'uid', 'role',
  ];

  public function __construct(
    protected readonly Connection $database,
    protected readonly ?NpcSheetGenerationService $npcSheetGenerationService = NULL,
    protected readonly ?StateValidationService $stateValidationService = NULL,
    protected readonly ?ActorCommandProcessor $actorCommands = NULL,
    protected readonly ?AccountInterface $materializationPrincipal = NULL,
  ) {}

  /**
   * Captures the versions used by actors referenced by a storyline.
   */
  public function captureStorylineActorVersions(array $definition): array {
    return $this->storylineActorVersions($definition, TRUE);
  }

  /**
   * Describes the actor versions a draft would use without writing them.
   */
  public function describeStorylineActorVersions(array $definition): array {
    return $this->storylineActorVersions($definition, FALSE);
  }

  /**
   * Captures item sources used by a storyline.
   */
  public function captureStorylineItemVersions(array $definition): array {
    return $this->storylineItemVersions($definition, TRUE);
  }

  /**
   * Describes item sources a draft would use without writing them.
   */
  public function describeStorylineItemVersions(array $definition): array {
    return $this->storylineItemVersions($definition, FALSE);
  }

  private function storylineItemVersions(array $definition, bool $capture): array {
    $item_ids = [];
    foreach ($this->collectStorylineAssetReferences($definition, ['item']) as $reference) {
      $item_ids[$reference['asset_id']] = TRUE;
    }
    if (isset($definition['metadata']['generated_outline']['dungeons'])) {
      foreach ($this->extractStorylineDungeonOutlines($definition) as $dungeon) {
        foreach ((array) ($dungeon['rooms'] ?? []) as $room) {
          foreach ((array) ($room['item_ids'] ?? []) as $item_id) {
            $item_id = trim((string) $item_id);
            if ($item_id !== '') {
              $item_ids[$item_id] = TRUE;
            }
          }
        }
      }
    }
    $storage = new CanonicalItemVersionStorage($this->database);
    $captures = [];
    foreach (array_keys($item_ids) as $item_id) {
      $captures[] = $capture ? $storage->capture($item_id) : $storage->describe($item_id);
    }
    return $captures;
  }

  private function storylineActorVersions(array $definition, bool $capture): array {
    $captures = [];
    $storage = new CanonicalActorVersionStorage($this->database);
    $actors = $this->describeStorylineActors(
      $definition,
      $this->collectStorylineAssetReferences($definition, self::ACTOR_ASSET_TYPES),
    );
    foreach ((array) ($definition['contacts'] ?? []) as $contact) {
      if (is_array($contact) && strtolower(trim((string) ($contact['entity_type'] ?? ''))) === 'character_template') {
        $actors[] = ['entity_ref' => $contact['entity_id'] ?? ''];
      }
    }
    foreach ($actors as $actor) {
      $actor_id = trim((string) ($actor['entity_ref'] ?? ''));
      if ($actor_id === '' || isset($captures[$actor_id])) {
        continue;
      }
      $row = $this->loadStorylineLibraryActor($actor_id, $capture);
      if ($row === []) {
        throw new \OutOfBoundsException('storyline_actor_source_missing:' . $actor_id);
      }
      if ($capture) {
        $captures[$actor_id] = $storage->capture($row);
      }
      else {
        $data = json_decode((string) ($row['character_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        $version = $data['canonical_actor_version'] ?? NULL;
        if (!is_string($version) || $version === '') {
          throw new \UnexpectedValueException('canonical_actor_version_source_invalid:' . $actor_id);
        }
        $captures[$actor_id] = ['actor_id' => $actor_id, 'version' => $version];
      }
    }
    return array_values($captures);
  }

  /**
   * Describe authored assets without mutating canonical or campaign storage.
   *
   * This is the single storyline-asset extraction path used by realization and
   * campaign attachment planning.
   *
   * @return array<string, mixed>
   *   Normalized dungeons, rooms, actors, items, quests, and entry point.
   */
  public function describeStorylineAssets(array $storyline): array {
    $storyline_data = is_array($storyline['storyline_data'] ?? NULL)
      ? $storyline['storyline_data']
      : (is_array($storyline['template_data'] ?? NULL) ? $storyline['template_data'] : $storyline);
    $dungeons = [];
    $rooms = [];
    $items = [];
    $locations = [];
    $metadata = is_array($storyline_data['metadata'] ?? NULL) ? $storyline_data['metadata'] : [];
    $outline = is_array($metadata['generated_outline'] ?? NULL) ? $metadata['generated_outline'] : [];
    $authored_references = is_array($metadata['storyline_builder'] ?? NULL)
      && !array_key_exists('dungeons', $outline);
    $outlines = $authored_references ? [] : $this->extractStorylineDungeonOutlines($storyline_data);

    foreach ($outlines as $dungeon) {
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      if ($dungeon_id === '') {
        throw new \RuntimeException('Storyline asset manifest contract violation: dungeon_id is required.');
      }
      $room_ids = [];
      foreach (array_values(array_filter((array) ($dungeon['rooms'] ?? []), 'is_array')) as $room) {
        $room_id = trim((string) ($room['room_id'] ?? ''));
        if ($room_id === '') {
          throw new \RuntimeException(sprintf(
            'Storyline asset manifest contract violation: dungeon %s contains a room without room_id.',
            $dungeon_id
          ));
        }
        $room_ids[] = $room_id;
        $rooms[$room_id] = [
          'room_id' => $room_id,
          'dungeon_id' => $dungeon_id,
          'name' => (string) ($room['name'] ?? $room_id),
          'room_role' => (string) ($room['room_role'] ?? 'room'),
        ];
        foreach (array_values(array_filter(array_map('strval', (array) ($room['item_ids'] ?? [])))) as $item_id) {
          $items[$item_id] ??= [
            'content_id' => $item_id,
            'room_ids' => [],
          ];
          $items[$item_id]['room_ids'][] = $room_id;
        }
      }
      $dungeons[$dungeon_id] = [
        'dungeon_id' => $dungeon_id,
        'name' => (string) ($dungeon['name'] ?? $dungeon_id),
        'entrance_room_id' => trim((string) ($dungeon['entrance_room_id'] ?? '')),
        'room_ids' => array_values(array_unique($room_ids)),
      ];
    }

    $asset_references = $this->collectStorylineAssetReferences($storyline_data);
    $explicit_room_dungeons = [];
    foreach ($asset_references as $reference) {
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      $asset_id = trim((string) ($reference['asset_id'] ?? ''));
      $link_data = is_array($reference['link_data'] ?? NULL) ? $reference['link_data'] : [];
      if ($asset_type === 'dungeon' && $asset_id !== '') {
        $dungeons[$asset_id] ??= [
          'dungeon_id' => $asset_id,
          'name' => $asset_id,
          'entrance_room_id' => trim((string) ($link_data['entrance_room_id'] ?? '')),
          'room_ids' => [],
        ];
      }
      if (in_array($asset_type, ['room', 'location'], TRUE) && $asset_id !== '') {
        $dungeon_id = trim((string) ($link_data['dungeon_id'] ?? ''));
        if ($dungeon_id !== '') {
          if (isset($explicit_room_dungeons[$asset_id]) && $explicit_room_dungeons[$asset_id] !== $dungeon_id) {
            throw new \RuntimeException(sprintf(
              'Storyline asset manifest contract violation: room %s is assigned to multiple dungeons (%s and %s).',
              $asset_id,
              $explicit_room_dungeons[$asset_id],
              $dungeon_id
            ));
          }
          $explicit_room_dungeons[$asset_id] = $dungeon_id;
        }
      }
    }
    foreach ($asset_references as $reference) {
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      $asset_id = trim((string) ($reference['asset_id'] ?? ''));
      if ($asset_id === '') {
        continue;
      }
      $link_data = is_array($reference['link_data'] ?? NULL) ? $reference['link_data'] : [];
      if ($asset_type === 'dungeon') {
        continue;
      }
      if (in_array($asset_type, ['room', 'location'], TRUE)) {
        $linked_dungeon_id = $explicit_room_dungeons[$asset_id] ?? '';
        $outline_dungeon_ids = [];
        foreach ($dungeons as $dungeon_id => $dungeon) {
          if (in_array($asset_id, (array) ($dungeon['room_ids'] ?? []), TRUE)) {
            $outline_dungeon_ids[] = $dungeon_id;
          }
        }
        if ($linked_dungeon_id !== '' && $outline_dungeon_ids !== [] && !in_array($linked_dungeon_id, $outline_dungeon_ids, TRUE)) {
          throw new \RuntimeException(sprintf(
            'Storyline asset manifest contract violation: room %s is assigned to dungeon %s in asset references but to %s in generated_outline.',
            $asset_id,
            $linked_dungeon_id,
            implode(', ', $outline_dungeon_ids)
          ));
        }
        $dungeon_id = $linked_dungeon_id;
        if ($dungeon_id === '' && count($outline_dungeon_ids) === 1) {
          $dungeon_id = $outline_dungeon_ids[0];
        }
        if ($dungeon_id === '' && $authored_references && $asset_type === 'location') {
          $locations[$asset_id] = ['location_id' => $asset_id];
          continue;
        }
        if ($dungeon_id === '' && count($dungeons) === 1) {
          $dungeon_id = (string) array_key_first($dungeons);
        }
        if ($dungeon_id === '' || !isset($dungeons[$dungeon_id])) {
          throw new \RuntimeException(sprintf(
            'Storyline asset manifest contract violation: room %s cannot be assigned to exactly one declared dungeon.',
            $asset_id
          ));
        }
        $dungeons[$dungeon_id]['room_ids'][] = $asset_id;
        $rooms[$asset_id] ??= [
          'room_id' => $asset_id,
          'dungeon_id' => $dungeon_id,
          'name' => $asset_id,
          'room_role' => (string) ($reference['asset_role'] ?? 'room'),
        ];
        if ((string) $rooms[$asset_id]['dungeon_id'] !== $dungeon_id) {
          throw new \RuntimeException(sprintf(
            'Storyline asset manifest contract violation: room %s is assigned to multiple dungeons (%s and %s).',
            $asset_id,
            (string) $rooms[$asset_id]['dungeon_id'],
            $dungeon_id
          ));
        }
        continue;
      }
      if ($asset_type === 'item') {
        $room_id = trim((string) ($link_data['room_id'] ?? $link_data['location_id'] ?? ''));
        $items[$asset_id] ??= [
          'content_id' => $asset_id,
          'room_ids' => [],
        ];
        if ($room_id !== '') {
          $items[$asset_id]['room_ids'][] = $room_id;
        }
      }
    }
    foreach ($dungeons as &$dungeon) {
      $dungeon['room_ids'] = array_values(array_unique(array_map('strval', (array) $dungeon['room_ids'])));
    }
    unset($dungeon);

    $actors = $this->describeStorylineActors($storyline_data, $asset_references);

    $quests = [];
    foreach ((array) ($storyline_data['linked_quests'] ?? []) as $quest) {
      $quest_id = is_array($quest)
        ? trim((string) ($quest['quest_template_id'] ?? $quest['quest_id'] ?? $quest['id'] ?? ''))
        : trim((string) $quest);
      if ($quest_id !== '') {
        $quests[$quest_id] = [
          'quest_id' => $quest_id,
          'source' => is_array($quest) ? $quest : ['quest_id' => $quest_id],
        ];
      }
    }
    foreach ($asset_references as $reference) {
      if (strtolower(trim((string) ($reference['asset_type'] ?? ''))) !== 'quest') {
        continue;
      }
      $quest_id = trim((string) ($reference['asset_id'] ?? ''));
      if ($quest_id !== '') {
        $quests[$quest_id] ??= [
          'quest_id' => $quest_id,
          'source' => $reference,
        ];
      }
    }
    $append_quest = static function (mixed $value, string $scope) use (&$quests): void {
      if (!is_string($value)) {
        throw new \UnexpectedValueException('storyline_asset_manifest_quest_reference_invalid:' . $scope);
      }
      $id = trim($value);
      if ($id !== '') {
        $quests[$id] ??= ['quest_id' => $id, 'source' => ['quest_id' => $id, 'scope' => $scope]];
      }
    };
    foreach ((array) ($storyline_data['chapters'] ?? []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      foreach ((array) ($chapter['quest_ids'] ?? []) as $quest_id) {
        $append_quest($quest_id, 'chapter');
      }
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        if (!is_array($scene)) {
          continue;
        }
        foreach ((array) ($scene['quest_ids'] ?? []) as $quest_id) {
          $append_quest($quest_id, 'scene');
        }
      }
    }
    $questline = is_array($storyline_data['questline'] ?? NULL) ? $storyline_data['questline'] : [];
    if (isset($questline['primary_quest_id'])) {
      $append_quest($questline['primary_quest_id'], 'questline');
    }
    foreach ((array) ($questline['ordered_quest_ids'] ?? []) as $quest_id) {
      $append_quest($quest_id, 'questline');
    }
    $choices = (array) ($questline['storyline_choices'] ?? []);
    foreach ((array) ($questline['quest_nodes'] ?? []) as $node) {
      if (!is_array($node)) {
        continue;
      }
      if (isset($node['quest_id'])) {
        $append_quest($node['quest_id'], 'questline_node');
      }
      foreach (['unlocks_after', 'unlocks_to'] as $field) {
        foreach ((array) ($node[$field] ?? []) as $quest_id) {
          $append_quest($quest_id, 'questline_node');
        }
      }
      $choices = array_merge($choices, (array) ($node['choices'] ?? []));
    }
    foreach ($choices as $choice) {
      if (is_array($choice) && isset($choice['target_quest_id'])) {
        $append_quest($choice['target_quest_id'], 'questline_choice');
      }
    }

    $outline = is_array($storyline_data['metadata']['generated_outline'] ?? NULL)
      ? $storyline_data['metadata']['generated_outline']
      : [];
    $entry_point = is_array($outline['entry_point'] ?? NULL) ? $outline['entry_point'] : [];
    $entry_dungeon = is_array($outline['entry_dungeon'] ?? NULL) ? $outline['entry_dungeon'] : [];
    foreach (['primary_quest_id', 'quest_id', 'initial_quest_id'] as $field) {
      if (isset($entry_point[$field])) {
        $append_quest($entry_point[$field], 'entry_point');
      }
    }

    return [
      'dungeons' => array_values($dungeons),
      'rooms' => array_values($rooms),
      'locations' => array_values($locations),
      'actors' => $actors,
      'items' => array_values(array_map(static function (array $item): array {
        $item['room_ids'] = array_values(array_unique($item['room_ids']));
        return $item;
      }, $items)),
      'quests' => array_values($quests),
      'entry_point' => [
        'dungeon_id' => self::primaryEntryDungeonId($storyline_data),
        'room_id' => trim((string) (
          $entry_point['primary_location_id']
          ?? $entry_point['primary_scene_id']
          ?? $entry_point['room_id']
          ?? $entry_point['location_id']
          ?? $entry_dungeon['entrance_room_id']
          ?? ''
        )),
        'actor_id' => trim((string) (
          $entry_point['primary_quest_giver_id']
          ?? $entry_point['primary_actor_id']
          ?? $entry_point['actor_id']
          ?? $entry_point['quest_giver_id']
          ?? ''
        )),
        'quest_id' => trim((string) (
          $entry_point['primary_quest_id']
          ?? $entry_point['quest_id']
          ?? $entry_point['initial_quest_id']
          ?? ''
        )),
      ],
    ];
  }

  /**
   * Resolves the published storyline's primary entry district or dungeon.
   */
  public static function primaryEntryDungeonId(array $storyline_data): string {
    $outline = $storyline_data['metadata']['generated_outline'] ?? [];
    $entry = $outline['entry_point'] ?? [];
    return trim((string) ($entry['primary_dungeon_id']
      ?? $entry['dungeon_id']
      ?? $outline['entry_dungeon']['dungeon_id']
      ?? ''));
  }

  /**
   * Collect normalized canonical asset references from every authored scope.
   *
   * @return array<int, array<string, mixed>>
   */
  private function describeStorylineActors(array $storyline_data, array $asset_references): array {
    $actors = [];
    foreach ($this->buildStorylineNpcSpecs($storyline_data) as $spec) {
      $entity_ref = trim((string) ($spec['entity_ref'] ?? ''));
      if ($entity_ref === '') {
        continue;
      }
      $actors[] = [
        'entity_ref' => $entity_ref,
        'runtime_instance_id' => $this->normalizeNpcInstanceId($entity_ref),
        'name' => (string) ($spec['name'] ?? $entity_ref),
        'role' => (string) ($spec['role'] ?? 'neutral'),
        'canonical_location_id' => trim((string) ($spec['canonical_location_id'] ?? '')),
        'spec' => $spec,
      ];
    }
    $actor_index = array_flip(array_column($actors, 'entity_ref'));
    $reference_locations = [];
    foreach ($asset_references as $reference) {
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      $entity_ref = trim((string) ($reference['asset_id'] ?? ''));
      if ($entity_ref === '' || !in_array($asset_type, self::ACTOR_ASSET_TYPES, TRUE)) {
        continue;
      }
      $location = trim((string) (
        $reference['link_data']['room_id']
        ?? $reference['link_data']['location_id']
        ?? ''
      ));
      if ($location !== '') {
        $reference_locations[$entity_ref][$location] = TRUE;
      }
      if (isset($actor_index[$entity_ref])) {
        continue;
      }
      $actors[] = [
        'entity_ref' => $entity_ref,
        'runtime_instance_id' => $this->normalizeNpcInstanceId($entity_ref),
        'name' => $entity_ref,
        'role' => (string) ($reference['asset_role'] ?? 'neutral'),
        'canonical_location_id' => '',
        'spec' => NULL,
      ];
      $actor_index[$entity_ref] = array_key_last($actors);
    }
    foreach ($actors as &$actor) {
      $locations = array_keys($reference_locations[$actor['entity_ref']] ?? []);
      if ($actor['canonical_location_id'] === '' && count($locations) === 1) {
        $actor['canonical_location_id'] = $locations[0];
        if ($actor['spec'] !== NULL) {
          $actor['spec']['canonical_location_id'] = $locations[0];
        }
      }
    }
    unset($actor);
    return $actors;
  }

  public static function collectStorylineAssetReferences(array $storyline_data, ?array $types = NULL): array {
    $references = [];
    $append = static function (array $raw, string $chapter_id = '', string $scene_id = '') use (&$references, $types): void {
      foreach ($raw as $reference) {
        if (!is_array($reference)) {
          continue;
        }
        $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? $reference['type'] ?? '')));
        $asset_id = trim((string) ($reference['asset_id'] ?? $reference['id'] ?? ''));
        if ($asset_type === '' || $asset_id === '' || ($types !== NULL && !in_array($asset_type, $types, TRUE))) {
          continue;
        }
        $reference['asset_type'] = $asset_type;
        $reference['asset_id'] = $asset_id;
        $reference['chapter_id'] = trim((string) ($reference['chapter_id'] ?? $chapter_id));
        $reference['scene_id'] = trim((string) ($reference['scene_id'] ?? $scene_id));
        $reference['link_data'] = is_array($reference['link_data'] ?? NULL) ? $reference['link_data'] : [];
        $key = implode('|', [
          $asset_type,
          $asset_id,
          $reference['chapter_id'],
          $reference['scene_id'],
          trim((string) ($reference['asset_role'] ?? '')),
        ]);
        if (isset($references[$key])) {
          $existing_link_data = $references[$key]['link_data'];
          foreach (['dungeon_id', 'room_id', 'location_id'] as $field) {
            if (array_key_exists($field, $reference['link_data'])
              && array_key_exists($field, $existing_link_data)
              && $existing_link_data[$field] !== $reference['link_data'][$field]) {
              throw new \RuntimeException(sprintf(
                'Storyline asset manifest contract violation: conflicting %s on reference %s %s.',
                $field,
                $asset_type,
                $asset_id
              ));
            }
          }
          $reference['link_data'] = array_replace($existing_link_data, $reference['link_data']);
        }
        $references[$key] = $reference;
      }
    };

    $append((array) ($storyline_data['asset_references'] ?? []));
    foreach ((array) ($storyline_data['chapters'] ?? []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $append((array) ($chapter['asset_references'] ?? []), $chapter_id);
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        if (!is_array($scene)) {
          continue;
        }
        $append(
          (array) ($scene['asset_references'] ?? []),
          $chapter_id,
          trim((string) ($scene['scene_id'] ?? ''))
        );
      }
    }

    return array_values($references);
  }

  /**
   * Lists directly authored asset identities, including uncommon asset types.
   */
  public function describeStorylineReferenceIdentities(array $storyline_data): array {
    $identities = [];
    foreach ($this->collectStorylineAssetReferences($storyline_data) as $reference) {
      $type = (string) $reference['asset_type'];
      if (in_array($type, ['dungeon', 'room', 'location', 'actor', 'npc', 'npc_template', 'campaign_npc', 'character', 'creature', 'item', 'quest'], TRUE)) {
        continue;
      }
      $identities[$type][(string) $reference['asset_id']] = TRUE;
    }
    return $identities;
  }

  /**
   * Finds the campaign actor linked to a canonical actor row, if unique.
   */
  public function findCampaignActorBySource(int $campaign_id, string $entity_ref): ?array {
    $source = $this->loadStorylineLibraryActor($entity_ref);
    if ($source === []) {
      return NULL;
    }
    $rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('source_character_id', (int) $source['id'])
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) > 1) {
      throw new \UnexpectedValueException('storyline_actor_source_instance_ambiguous:' . $entity_ref);
    }
    return $rows[0] ?? NULL;
  }

  /**
   * Materialize questgiver/boss storyline NPC references into real campaign NPCs.
   *
   * Future enhancement seam: dynamic party-relative actor level scaling and
   * retinue/rabble companion spawning (1..N) hook here and on lazy room entry.
   *
   * @see /docs/dungeoncrawler/STORYLINE_ACTOR_LEVEL_AND_RETINUE_SCALING_DESIGN.md
   *
   * @return array<int, string>
   *   Entity refs realized during this pass.
   */
  public function realizeStorylineNpcs(
    int $campaign_id,
    array $storyline,
    array $actor_mappings = [],
    array $room_mappings = [],
    ?array $pinned_actor_sources = NULL,
    ?AccountInterface $principal = NULL,
  ): array {
    if ($principal !== NULL && !$this->database->inTransaction()) {
      throw new \LogicException('storyline_actor_additions_transaction_required');
    }
    if ($pinned_actor_sources !== NULL && !$this->database->inTransaction()) {
      throw new \LogicException('storyline_actor_source_transaction_required');
    }
    if (!$this->database->inTransaction()) {
      $transaction = $this->database->startTransaction();
      try {
        return $this->realizeStorylineNpcsInTransaction($campaign_id, $storyline, $actor_mappings, $room_mappings, $pinned_actor_sources, $principal);
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
    }
    return $this->realizeStorylineNpcsInTransaction($campaign_id, $storyline, $actor_mappings, $room_mappings, $pinned_actor_sources, $principal);
  }

  private function realizeStorylineNpcsInTransaction(
    int $campaign_id,
    array $storyline,
    array $actor_mappings,
    array $room_mappings,
    ?array $pinned_actor_sources,
    ?AccountInterface $principal,
  ): array {
    $storyline_data = is_array($storyline['storyline_data'] ?? NULL) ? $storyline['storyline_data'] : [];
    $specs = [];
    $direct_refs = [];
    foreach ($this->describeStorylineActors(
      $storyline_data,
      $this->collectStorylineAssetReferences($storyline_data, self::ACTOR_ASSET_TYPES)
    ) as $actor) {
      if ($actor['spec'] !== NULL) {
        $specs[] = $actor['spec'];
      }
      // Pinned actor inventory composition is not yet available.
      elseif ($pinned_actor_sources === NULL) {
        $direct_refs[$actor['entity_ref']] = TRUE;
        $specs[] = $actor;
      }
    }
    $versioned = ($storyline_data['metadata']['actor_capture_contract'] ?? NULL) === 'published-v1';
    $versions = [];
    if ($versioned) {
      foreach ($storyline_data['metadata']['actor_source_captures'] ?? [] as $capture) {
        $versions[$capture['actor_id']] = $capture['version'];
      }
    }
    if ($pinned_actor_sources !== NULL) {
      if (!$this->database->inTransaction()) {
        throw new \LogicException('storyline_actor_source_transaction_required');
      }
      $expected = [];
      foreach ($this->describeStorylineAssets($storyline_data)['actors'] as $actor) {
        $ref = trim((string) ($actor['entity_ref'] ?? ''));
        if ($ref !== '') {
          $expected[$ref] = TRUE;
        }
      }
      if (array_diff_key($expected, $pinned_actor_sources) !== [] || array_diff_key($pinned_actor_sources, $expected) !== []) {
        throw new \UnexpectedValueException('storyline_actor_source_pins_incomplete');
      }
      foreach ($pinned_actor_sources as $ref => $pin) {
        $this->assertStorylineActorSourcePin((string) $ref, $pin);
        if (($actor_mappings[$ref]['action'] ?? '') === 'map') {
          throw new \DomainException('storyline_actor_source_mapping_unverified:' . $ref);
        }
        $this->assertStorylineActorSourceLineage((string) $ref, $pin['snapshot']['source']['id']);
      }
    }
    $realized = [];
    $runtime_entity_ids = [];
    $start_sheet_worker_after_commit = FALSE;

    foreach ($specs as $spec) {
      $canonical_location_id = trim((string) ($spec['canonical_location_id'] ?? ''));
      if ($canonical_location_id !== '' && isset($room_mappings[$canonical_location_id])) {
        $spec['canonical_location_id'] = (string) $room_mappings[$canonical_location_id];
      }
      $fields = $this->normalizeStorylineNpcFields($campaign_id, $spec);
      if ($fields === NULL) {
        continue;
      }

      $entity_ref = (string) $fields['entity_ref'];
      $mapping = is_array($actor_mappings[$entity_ref] ?? NULL) ? $actor_mappings[$entity_ref] : [];
      $pin = $pinned_actor_sources[$entity_ref] ?? NULL;
      $source_version = $versioned ? ($versions[$entity_ref] ?? NULL) : NULL;
      $library_actor = NULL;
      if (isset($direct_refs[$entity_ref])) {
        if ($versioned) {
          if (!is_string($source_version) || $source_version === '') {
            throw new \UnexpectedValueException('storyline_actor_version_missing:' . $entity_ref);
          }
          $library_actor = (new CanonicalActorVersionStorage($this->database))->load($entity_ref, $source_version);
          if (!in_array($library_actor['type'] ?? NULL, ['npc', 'pc'], TRUE)) {
            throw new \UnexpectedValueException('storyline_actor_source_type_invalid:' . $entity_ref);
          }
        }
        else {
          $library_actor = $this->loadStorylineLibraryActor($entity_ref);
        }
      }
      $instance_id = trim((string) ($mapping['runtime_instance_id'] ?? ''));
      if ($instance_id === '') {
        $instance_id = $this->normalizeNpcInstanceId($entity_ref);
      }
      $existing_query = $this->database->select('dc_campaign_characters', 'cc')
        ->fields('cc')
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $instance_id)
        ->range(0, 2);
      if ($pin !== NULL) {
        $existing_query->forUpdate();
      }
      $existing_rows = $existing_query->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($existing_rows) > 1) {
        throw new \UnexpectedValueException('storyline_actor_instance_ambiguous:' . $instance_id);
      }
      $existing = $existing_rows[0] ?? [];
      $source_match = FALSE;
      if ($existing === [] && $mapping === []) {
        $existing = $this->findCampaignActorBySource($campaign_id, $entity_ref) ?? [];
        if ($existing !== []) {
          $instance_id = (string) $existing['instance_id'];
          $source_match = TRUE;
        }
      }
      if ($existing !== [] && ($existing['instance_id'] ?? NULL) !== $instance_id) {
        throw new \UnexpectedValueException('storyline_actor_instance_identity_mismatch:' . $instance_id);
      }

      if ($existing !== []) {
        $existing_state = json_decode((string) ($existing['state_data'] ?? '{}'), TRUE);
        $existing_content_id = is_array($existing_state)
          ? trim((string) ($existing_state['content_id'] ?? ''))
          : '';
        $mapping_action = trim((string) ($mapping['action'] ?? ''));
        if (!$source_match && $mapping_action === 'map' && $existing_content_id !== $entity_ref) {
          $source_actor = $this->findCampaignActorBySource($campaign_id, $entity_ref);
          $source_match = $source_actor !== NULL && (int) $source_actor['id'] === (int) $existing['id'];
        }
        if ($source_match && $existing_content_id !== '' && $existing_content_id !== $entity_ref) {
          throw new \DomainException('storyline_actor_source_conflict:' . $entity_ref);
        }
        if (in_array($existing['type'] ?? '', ['npc', 'pc'], TRUE) && ($existing_content_id === $entity_ref || $source_match || $mapping_action === 'map')) {
          if ($versioned && ($existing_state['source_canonical_actor_id'] ?? ($source_match ? $entity_ref : $existing_content_id)) !== $entity_ref) {
            throw new \DomainException('storyline_actor_source_conflict:' . $entity_ref);
          }
          if ($pin === NULL && (new StorylineActorSourceBindingStorage($this->database))
            ->isBoundOrMarked((int) $existing['id'], $existing['state_data'] ?? NULL)) {
            throw new \DomainException('storyline_actor_source_reuse_unverified:' . $entity_ref);
          }
          if ($pin !== NULL) {
            $binding = (new StorylineActorSourceBindingStorage($this->database))->find((int) $existing['id']);
            if ($binding === NULL || $binding['actor_id'] !== $entity_ref || $binding['source_hash'] !== $pin['snapshot_hash']
              || (is_array($existing_state) && array_key_exists('storyline_actor_source_hash', $existing_state)
                && $existing_state['storyline_actor_source_hash'] !== $binding['source_hash'])) {
              throw new \DomainException('storyline_actor_source_reuse_unverified:' . $entity_ref);
            }
          }
          if ($principal !== NULL && $pin === NULL) {
            $details = [];
            $additional_attributes = [];
            if ($library_actor === NULL && $versioned && is_string($source_version) && $source_version !== '') {
              $library_actor = (new CanonicalActorVersionStorage($this->database))->load($entity_ref, $source_version);
            }
            elseif ($library_actor === NULL && !$versioned) {
              $library_actor = $this->loadStorylineLibraryActor($entity_ref);
            }
            if (is_array($library_actor) && $library_actor !== []) {
              if (!in_array($library_actor['type'] ?? NULL, ['npc', 'pc'], TRUE)) {
                throw new \UnexpectedValueException('storyline_actor_source_type_invalid:' . $entity_ref);
              }
              $state = $this->validateStorylineActorSourceData($entity_ref, $library_actor);
              $character = $this->decodeStorylineActorSourceObject($entity_ref, 'character_data', $library_actor['character_data'] ?? NULL);
              $defaults = $this->decodeStorylineActorSourceObject($entity_ref, 'default_character_data', $library_actor['default_character_data'] ?? NULL);
              $source = array_replace_recursive($defaults, $character);
              $overlay = new StorylineAdditiveOverlayService();
              foreach (['state_data', 'character_data', 'default_character_data'] as $column) {
                $raw = $library_actor[$column] ?? NULL;
                if ($raw === NULL || $raw === '') {
                  continue;
                }
                $object = json_decode($raw, FALSE, 512, JSON_THROW_ON_ERROR);
                if (property_exists($object, 'additional_attributes')) {
                  if (!$object->additional_attributes instanceof \stdClass
                    || !ActorCommandProcessor::storylineAttributesAreValid($object->additional_attributes)) {
                    throw new \UnexpectedValueException('storyline_actor_attributes_invalid:' . $entity_ref);
                  }
                  $operations = $overlay->additiveDiff((object) $additional_attributes, $object->additional_attributes);
                  $additional_attributes = $overlay->apply((object) $additional_attributes, $operations);
                }
              }
              foreach (ActorCommandProcessor::STORYLINE_DETAILS as $key) {
                $value = $source['basicInfo'][$key] ?? $source[$key] ?? NULL;
                if (!is_string($value) || trim($value) === '') {
                  $value = $state[$key] ?? NULL;
                }
                if (is_string($value) && trim($value) !== '') {
                  $details[$key] = $value;
                }
              }
            }
            [$details, $additional_attributes] = $this->collectStorylineContactAdditions(
              $storyline_data, $entity_ref, $details, $additional_attributes
            );
            if ($details !== [] || $additional_attributes !== []) {
              if ($existing_content_id !== $entity_ref && !$source_match) {
                throw new \DomainException('storyline_actor_add_identity_mismatch:' . $entity_ref);
              }
              $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
              if (!$authority instanceof ActorCommandProcessor) {
                throw new \RuntimeException('storyline_actor_authority_unavailable');
              }
              $authority->addStorylineDetails($campaign_id, (string) $existing['uuid'], $details, $principal, $additional_attributes);
            }
          }
          $runtime_entity_ids[$entity_ref] = $instance_id;
          $realized[] = $entity_ref;
          continue;
        }
        throw new \RuntimeException(sprintf(
          'Storyline actor realization conflict: runtime instance %s belongs to %s, not %s.',
          $instance_id,
          $existing_content_id !== '' ? $existing_content_id : 'an unidentifiable actor',
          $entity_ref
        ));
      }

      if (($principal !== NULL || isset($direct_refs[$entity_ref]))
        && $canonical_location_id !== '' && !isset($room_mappings[$canonical_location_id])) {
        throw new \DomainException('storyline_actor_location_mapping_missing:' . $entity_ref . ':' . $canonical_location_id);
      }
      if ($versioned) {
        if (!is_string($source_version) || $source_version === '') {
          throw new \UnexpectedValueException('storyline_actor_version_missing:' . $entity_ref);
        }
        $library_actor ??= (new CanonicalActorVersionStorage($this->database))->load($entity_ref, $source_version);
        $local = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c', ['id', 'uid'])->condition('campaign_id', 0)
          ->condition('instance_id', $entity_ref)->range(0, 1)->execute()->fetchAssoc();
        $library_actor['id'] = (int) ($local['id'] ?? 0);
        $library_actor['uid'] = (int) ($local['uid'] ?? 0);
      }
      else {
        $library_actor ??= $pin === NULL
          ? $this->loadStorylineLibraryActor($entity_ref)
          : $pin['snapshot']['source'];
      }
      if (isset($direct_refs[$entity_ref]) && $library_actor === []) {
        throw new \OutOfBoundsException('storyline_actor_source_missing:' . $entity_ref);
      }
      if ($library_actor === [] && $this->npcSheetGenerationService !== NULL) {
        $legacy_id = $this->database->select('dungeoncrawler_content_registry', 'r')
          ->fields('r', ['id'])
          ->condition('content_type', 'npc')
          ->condition('content_id', $entity_ref)
          ->range(0, 1)
          ->execute()
          ->fetchField();
        if ($legacy_id !== FALSE && $legacy_id !== NULL) {
          throw new \RuntimeException(sprintf('Storyline actor %s has a legacy NPC definition but no canonical actor; resolve the actor identity before realization.', $entity_ref));
        }
        $campaign_content_id = $this->database->select('dc_campaign_content_registry', 'r')
          ->fields('r', ['id'])
          ->condition('campaign_id', $campaign_id)
          ->condition('content_type', 'npc')
          ->condition('content_id', $entity_ref)
          ->range(0, 1)
          ->execute()
          ->fetchField();
        if ($campaign_content_id !== FALSE && $campaign_content_id !== NULL) {
          throw new \RuntimeException(sprintf('Storyline actor %s has an existing campaign NPC definition but no canonical actor; resolve the actor identity before realization.', $entity_ref));
        }
      }
      $upsert_fields = $library_actor === []
        ? $this->buildStorylineNpcActorFields($campaign_id, $instance_id, $fields)
        : $this->buildStorylineNpcFromLibrary($campaign_id, $instance_id, $fields, $library_actor);
      if ($pin !== NULL) {
        $state = json_decode((string) $upsert_fields['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
        $state['storyline_actor_source_hash'] = $pin['snapshot_hash'];
        $upsert_fields['state_data'] = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      }
      $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
      if (!$authority instanceof ActorCommandProcessor) {
        throw new \RuntimeException('storyline_actor_authority_unavailable');
      }
      $creation_fields = $upsert_fields;
      unset($creation_fields['uid'], $creation_fields['character_id'], $creation_fields['version'], $creation_fields['created'], $creation_fields['changed']);
      $receipt = $authority->createPrepared('actor.campaign.instantiate', $creation_fields, $principal ?? $this->materializationPrincipal ?? \Drupal::currentUser());
      $character_id = (int) ($receipt['actor_row_id'] ?? 0);
      if ($character_id <= 0) {
        throw new \UnexpectedValueException('storyline_actor_identity_invalid:' . $entity_ref);
      }
      if ($principal !== NULL && $pin === NULL) {
        [$details, $attributes] = $this->collectStorylineContactAdditions($storyline_data, $entity_ref);
        if ($details !== [] || $attributes !== []) {
          $actor_uuid = $this->database->select('dc_campaign_characters', 'c')
            ->fields('c', ['uuid'])->condition('id', $character_id)->execute()->fetchField();
          if (!is_string($actor_uuid) || $actor_uuid === '') {
            throw new \UnexpectedValueException('storyline_actor_identity_invalid:' . $entity_ref);
          }
          $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
          if (!$authority instanceof ActorCommandProcessor) {
            throw new \RuntimeException('storyline_actor_authority_unavailable');
          }
          $authority->addStorylineDetails($campaign_id, $actor_uuid, $details, $principal, $attributes);
        }
      }
      if ($pin !== NULL) {
        $rows = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c', array_keys($creation_fields))
          ->condition('id', $character_id)
          ->range(0, 2)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
          throw new \UnexpectedValueException('storyline_actor_realization_write_invalid:' . $entity_ref);
        }
        foreach ($creation_fields as $key => $expected) {
          $actual = $rows[0][$key] ?? NULL;
          if (($expected === NULL) !== ($actual === NULL)
            || ($expected !== NULL && (string) $actual !== (string) $expected)) {
            throw new \UnexpectedValueException('storyline_actor_realization_write_invalid:' . $entity_ref . ':' . $key);
          }
        }
        (new StorylineActorSourceBindingStorage($this->database))->record(
          $character_id, $campaign_id, $instance_id, $entity_ref, (int) $library_actor['id'], $pin['snapshot_hash'],
        );
      }

      if ($this->npcSheetGenerationService !== NULL && $library_actor === []) {
        $in_transaction = $this->database->inTransaction();
        $this->npcSheetGenerationService->enqueueNpcSheetGeneration(
          $campaign_id,
          $entity_ref,
          $this->buildNpcSheetSeedData($fields),
          !$in_transaction,
          TRUE
        );
        $start_sheet_worker_after_commit = $start_sheet_worker_after_commit || $in_transaction;
      }

      $runtime_entity_ids[$entity_ref] = $instance_id;
      $realized[] = $entity_ref;
    }

    if ($start_sheet_worker_after_commit) {
      $this->database->transactionManager()->addPostTransactionCallback(function (bool $committed): void {
        if ($committed) {
          $this->npcSheetGenerationService->launchDetachedWorker();
        }
      });
    }

    $storyline_id = trim((string) ($storyline['storyline_id'] ?? ''));
    if ($storyline_id !== '' && isset($storyline_data['contacts']) && is_array($storyline_data['contacts'])) {
      $original_contacts = array_values(array_filter($storyline_data['contacts'], 'is_array'));
      foreach ($storyline_data['contacts'] as &$contact) {
        if (!is_array($contact)) {
          continue;
        }
        $entity_id = trim((string) ($contact['entity_id'] ?? ''));
        if ($entity_id !== '' && isset($runtime_entity_ids[$entity_id])) {
          $contact['runtime_entity_id'] = $runtime_entity_ids[$entity_id];
        }
        if (is_array($contact['introduces_to'] ?? NULL)) {
          foreach ($contact['introduces_to'] as &$introduction) {
            if (!is_array($introduction)) {
              continue;
            }
            $introduced_id = trim((string) ($introduction['entity_id'] ?? ''));
            if (isset($runtime_entity_ids[$introduced_id])) {
              $introduction['runtime_entity_id'] = $runtime_entity_ids[$introduced_id];
            }
          }
          unset($introduction);
        }
      }
      unset($contact);
      $updated_contacts = $this->buildRuntimeStorylineContacts($storyline_data['contacts']);
      if ($updated_contacts !== $original_contacts) {
        $storyline_data['contacts'] = $updated_contacts;
        (new CampaignStorylineStorage($this->database))->update($campaign_id, $storyline_id, [
          'storyline_data' => json_encode($storyline_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
      }
    }

    return array_values(array_unique($realized));
  }

  /**
   * Collects contact additions for the actor revision authority.
   */
  private function collectStorylineContactAdditions(array $storyline_data, string $entity_ref, array $details = [], array $additional_attributes = []): array {
    foreach ((array) ($storyline_data['contacts'] ?? []) as $contact) {
      if (!is_array($contact) || ($contact['entity_id'] ?? NULL) !== $entity_ref) {
        continue;
      }
      $attributes = $contact['relationship_state']['storyline_attributes'] ?? [];
      if (!is_array($attributes)) {
        throw new \UnexpectedValueException('storyline_actor_attributes_invalid:' . $entity_ref);
      }
      foreach (ActorCommandProcessor::STORYLINE_DETAILS as $key) {
        $value = $attributes[$key] ?? NULL;
        if (is_string($value) && trim($value) !== '') {
          $details[$key] = $value;
        }
      }
      $additional = [];
      foreach ($attributes as $key => $value) {
        if (in_array($key, ActorCommandProcessor::STORYLINE_DETAILS, TRUE) && is_string($value) && trim($value) !== '') {
          continue;
        }
        $additional[$key] = $value;
      }
      if (!ActorCommandProcessor::storylineAttributesAreValid($additional)) {
        throw new \UnexpectedValueException('storyline_actor_attributes_invalid:' . $entity_ref);
      }
      $overlay = new StorylineAdditiveOverlayService();
      $operations = $overlay->additiveDiff((object) $additional_attributes, (object) $additional);
      $additional_attributes = $overlay->apply((object) $additional_attributes, $operations);
    }
    return [$details, $additional_attributes];
  }

  /**
   * Captures runtime NPC source inputs, without attesting a publication pin.
   */
  public function describeStorylineActorSource(string $entity_ref): array {
    if ($entity_ref === '' || trim($entity_ref) !== $entity_ref) {
      throw new \InvalidArgumentException('storyline_actor_source_identity_invalid');
    }
    return $this->storylineActorSourcePin($entity_ref, $this->loadStorylineLibraryActor($entity_ref, FALSE, TRUE));
  }

  /**
   * Builds a source pin from an exact library row.
   */
  private function storylineActorSourcePin(string $entity_ref, array $actor): array {
    if ($actor === []) {
      throw new \OutOfBoundsException('storyline_actor_source_missing:' . $entity_ref);
    }
    if ((int) ($actor['id'] ?? 0) <= 0) {
      throw new \UnexpectedValueException('storyline_actor_source_row_id_invalid:' . $entity_ref);
    }
    $this->validateStorylineActorSourceData($entity_ref, $actor);
    $source = ['id' => (int) $actor['id']];
    foreach (self::LIBRARY_ACTOR_COPY_FIELDS as $field) {
      if (array_key_exists($field, $actor)) {
        $source[$field] = $actor[$field];
      }
    }
    $source['state_data'] = $actor['state_data'] ?? NULL;
    $snapshot = [
      'schema_version' => 'storyline-actor-source-v1',
      'actor_id' => $entity_ref,
      'source' => $source,
    ];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Records an unchanged actor library source, without attesting publication.
   */
  public function recordCurrentStorylineActorSource(string $entity_ref, string $expected_hash): array {
    self::assertStorylineActorHistoryReference($entity_ref, $expected_hash);
    if (!$this->database->schema()->tableExists('dc_canonical_actor_source_versions')) {
      throw new \LogicException('storyline_actor_source_history_unavailable');
    }
    $transaction = $this->database->startTransaction();
    try {
      $pin = $this->storylineActorSourcePin($entity_ref, $this->loadStorylineLibraryActor($entity_ref, TRUE, TRUE));
      if (!hash_equals($expected_hash, $pin['snapshot_hash'])) {
        throw new \DomainException('storyline_actor_source_revision_conflict:' . $entity_ref);
      }
      $encoded = json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
      $existing = $this->database->select('dc_canonical_actor_source_versions', 's')->fields('s')
        ->condition('source_hash', $expected_hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if ($existing === []) {
        $this->database->insert('dc_canonical_actor_source_versions')->fields([
          'source_hash' => $expected_hash,
          'actor_id' => $entity_ref,
          'source_data' => $encoded,
          'captured_at' => time(),
        ])->execute();
      }
      $saved = $this->describeRecordedStorylineActorSource($entity_ref, $expected_hash);
      $current = $this->storylineActorSourcePin($entity_ref, $this->loadStorylineLibraryActor($entity_ref, TRUE, TRUE));
      if ($saved !== $pin || $current !== $pin
        || ($existing !== [] && (count($existing) !== 1 || ($existing[0]['source_data'] ?? NULL) !== $encoded))) {
        throw new \UnexpectedValueException('storyline_actor_source_history_integrity_invalid:' . $entity_ref . ':' . $expected_hash);
      }
      return $pin;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Loads recorded actor source history without asserting publication.
   */
  public function describeRecordedStorylineActorSource(string $entity_ref, string $hash): array {
    self::assertStorylineActorHistoryReference($entity_ref, $hash);
    if (!$this->database->schema()->tableExists('dc_canonical_actor_source_versions')) {
      throw new \LogicException('storyline_actor_source_history_unavailable');
    }
    $rows = $this->database->select('dc_canonical_actor_source_versions', 's')->fields('s')
      ->condition('source_hash', $hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('storyline_actor_source_history_missing:' . $entity_ref . ':' . $hash);
    }
    $row = $rows[0];
    $created = $row['captured_at'] ?? NULL;
    if (count($rows) !== 1 || ($row['source_hash'] ?? NULL) !== $hash || ($row['actor_id'] ?? NULL) !== $entity_ref
      || !is_string($row['source_data'] ?? NULL)
      || (!is_int($created) && (!is_string($created) || preg_match('/^[1-9][0-9]*$/D', $created) !== 1
        || (string) (int) $created !== $created))
      || (int) $created <= 0 || !hash_equals($hash, hash('sha256', $row['source_data']))) {
      throw new \UnexpectedValueException('storyline_actor_source_history_invalid:' . $entity_ref . ':' . $hash);
    }
    try {
      $snapshot = json_decode($row['source_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_actor_source_history_invalid:' . $entity_ref . ':' . $hash, 0, $exception);
    }
    if (!is_array($snapshot)
      || json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) !== $row['source_data']) {
      throw new \UnexpectedValueException('storyline_actor_source_history_invalid:' . $entity_ref . ':' . $hash);
    }
    $pin = ['snapshot' => $snapshot, 'snapshot_hash' => $hash];
    $this->assertStorylineActorSourcePin($entity_ref, $pin);
    return $pin;
  }

  /**
   * Requires an exact actor identity and source hash.
   */
  private static function assertStorylineActorHistoryReference(string $entity_ref, string $hash): void {
    if ($entity_ref === '' || trim($entity_ref) !== $entity_ref || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
      throw new \InvalidArgumentException('storyline_actor_source_history_reference_invalid');
    }
  }

  /**
   * Validates the identity and integrity of a captured runtime actor source.
   */
  public function assertStorylineActorSourcePin(string $entity_ref, mixed $pin): void {
    if (!is_array($pin) || !is_array($pin['snapshot'] ?? NULL)
      || !is_string($pin['snapshot_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/', $pin['snapshot_hash']) !== 1) {
      throw new \UnexpectedValueException('storyline_actor_source_pin_invalid:' . $entity_ref);
    }
    $snapshot = $pin['snapshot'];
    if (($snapshot['schema_version'] ?? NULL) !== 'storyline-actor-source-v1'
      || ($snapshot['actor_id'] ?? NULL) !== $entity_ref
      || !is_array($snapshot['source'] ?? NULL)
      || !is_int($snapshot['source']['id'] ?? NULL)
      || $snapshot['source']['id'] <= 0
      || !array_key_exists('state_data', $snapshot['source'])
      || (!is_string($snapshot['source']['state_data']) && $snapshot['source']['state_data'] !== NULL)) {
      throw new \UnexpectedValueException('storyline_actor_source_pin_identity_invalid:' . $entity_ref);
    }
    $hash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($pin['snapshot_hash'], $hash)) {
      throw new \UnexpectedValueException('storyline_actor_source_pin_integrity_invalid:' . $entity_ref);
    }
    $this->validateStorylineActorSourceData($entity_ref, $snapshot['source']);
  }

  /**
   * Validates actor JSON inputs without treating them as publication evidence.
   */
  private function validateStorylineActorSourceData(string $entity_ref, array $source): array {
    $state = $this->decodeStorylineActorSourceObject($entity_ref, 'state_data', $source['state_data'] ?? NULL);
    $this->assertLibrarySourceHasNoBindingMarker($entity_ref, $state);
    foreach (['character_data', 'default_character_data'] as $field) {
      if (array_key_exists($field, $source)) {
        $this->decodeStorylineActorSourceObject($entity_ref, $field, $source[$field]);
      }
    }
    return $state;
  }

  /**
   * Requires an object source while retaining legacy absent-state semantics.
   */
  private function decodeStorylineActorSourceObject(string $entity_ref, string $field, mixed $raw): array {
    $message = $field === 'state_data'
      ? 'storyline_actor_source_state_invalid:' . $entity_ref
      : 'storyline_actor_source_field_invalid:' . $entity_ref . ':' . $field;
    if ($raw === NULL || $raw === '') {
      return [];
    }
    if (!is_string($raw)) {
      throw new \UnexpectedValueException($message);
    }
    try {
      $object = json_decode($raw, FALSE, 512, JSON_THROW_ON_ERROR);
      $state = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException($message, 0, $exception);
    }
    if (!$object instanceof \stdClass || !is_array($state)) {
      throw new \UnexpectedValueException($message);
    }
    return $state;
  }

  private function assertLibrarySourceHasNoBindingMarker(string $entity_ref, array $state): void {
    if (array_key_exists('storyline_actor_source_hash', $state)) {
      throw new \UnexpectedValueException('storyline_actor_library_source_binding_invalid:' . $entity_ref);
    }
  }

  private function assertStorylineActorSourceLineage(string $entity_ref, int $source_id): void {
    $row = $this->loadStorylineLibraryActor($entity_ref, TRUE, TRUE);
    if ($row === [] || (int) ($row['id'] ?? 0) !== $source_id) {
      throw new \UnexpectedValueException('storyline_actor_source_lineage_missing:' . $entity_ref);
    }
  }

  private function loadStorylineLibraryActor(string $entity_ref, bool $lock = FALSE, bool $npc_only = FALSE): array {
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', 0)
      ->condition('instance_id', $entity_ref)
      ->range(0, 2);
    if ($lock) {
      if (!$this->database->inTransaction()) {
        throw new \LogicException('storyline_actor_source_transaction_required');
      }
      $query->forUpdate();
    }
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) > 1) {
      throw new \UnexpectedValueException('storyline_actor_source_ambiguous:' . $entity_ref);
    }
    $actor = $rows[0] ?? [];
    if ($actor !== [] && ($actor['instance_id'] ?? NULL) !== $entity_ref) {
      throw new \UnexpectedValueException('storyline_actor_source_identity_mismatch:' . $entity_ref);
    }
    if ($actor !== [] && ((!in_array($actor['type'] ?? '', $npc_only ? ['npc'] : ['pc', 'npc'], TRUE))
      || (int) ($actor['status'] ?? 0) === 2
      || ($actor['lifecycle_state'] ?? '') === 'archived')) {
      throw new \RuntimeException(sprintf('Storyline actor %s is not an available canonical %s.', $entity_ref, $npc_only ? 'NPC' : 'actor'));
    }
    return $actor;
  }

  /**
   * Materialize storyline dungeon, room, and item references into campaign rows.
   *
   * @return array<string, int>
   *   Counts of realized asset rows.
   */
  public function realizeStorylineAssets(int $campaign_id, array $storyline): array {
    (new StorylineActorSourceBindingStorage($this->database))
      ->assertCampaignInventoryCompositionReady($campaign_id);
    $storyline_id = trim((string) ($storyline['storyline_id'] ?? ''));
    $storyline_data = is_array($storyline['storyline_data'] ?? NULL) ? $storyline['storyline_data'] : [];
    $dungeons = $this->extractStorylineDungeonOutlines($storyline_data);
    $npc_name_map = [];
    foreach ($this->buildStorylineNpcSpecs($storyline_data) as $spec) {
      $entity_ref = trim((string) ($spec['entity_ref'] ?? ''));
      if ($entity_ref !== '') {
        $npc_name_map[$entity_ref] = (string) ($spec['name'] ?? $entity_ref);
      }
    }

    $summary = [
      'dungeons' => 0,
      'rooms' => 0,
      'items' => 0,
    ];
    $now = time();

    foreach ($dungeons as $dungeon) {
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      if ($dungeon_id === '') {
        continue;
      }

      $rooms = array_values(array_filter(is_array($dungeon['rooms'] ?? NULL) ? $dungeon['rooms'] : [], 'is_array'));
      $connections = [];
      for ($i = 0, $max = count($rooms) - 1; $i < $max; $i++) {
        $source_room_id = trim((string) ($rooms[$i]['room_id'] ?? ''));
        $target_room_id = trim((string) ($rooms[$i + 1]['room_id'] ?? ''));
        if ($source_room_id === '' || $target_room_id === '') {
          continue;
        }
        $connections[] = [
          'from_room_id' => $source_room_id,
          'to_room_id' => $target_room_id,
          'connector_type' => 'storyline_progression',
        ];
      }

      $canonical_dungeon_data = $this->buildCanonicalDungeonTemplateData($storyline_id, $dungeon, $rooms, $now);
      $campaign_rooms = array_values(array_map(function (array $room) use ($npc_name_map, $storyline_id, $dungeon_id): array {
        $room_id = trim((string) ($room['room_id'] ?? ''));
        if ($room_id === '') {
          throw new \RuntimeException(sprintf(
            'Storyline realization contract violation: storyline %s dungeon %s includes a room without room_id.',
            $storyline_id !== '' ? $storyline_id : 'unknown',
            $dungeon_id !== '' ? $dungeon_id : 'unknown'
          ));
        }

        // Hard contract: storyline rooms must be realized from canonical spatial templates.
        // No bypass/fallback payloads are allowed here.
        $layout_data = $this->requireCanonicalRoomLayoutData($room_id, $storyline_id, $dungeon_id);
        $hexes = (array) $layout_data['hexes'];

        $entry_points = is_array($layout_data['entry_points'] ?? NULL) ? $layout_data['entry_points'] : [];
        $exit_points = is_array($layout_data['exit_points'] ?? NULL) ? $layout_data['exit_points'] : [];
        if ($entry_points === []) {
          $entry_points[] = [
            'q' => (int) ($hexes[0]['q'] ?? 0),
            'r' => (int) ($hexes[0]['r'] ?? 0),
          ];
        }
        if ($exit_points === []) {
          $last_hex = end($hexes);
          $exit_points[] = [
            'q' => (int) ($last_hex['q'] ?? 0),
            'r' => (int) ($last_hex['r'] ?? 0),
          ];
        }

        return [
          'room_id' => $room_id,
          'name' => (string) ($room['name'] ?? 'Unknown Room'),
          'description' => (string) ($room['summary'] ?? ''),
          'npcs' => array_map(function (string $npc_id) use ($npc_name_map): array {
            return [
              'content_id' => $npc_id,
              'name' => $npc_name_map[$npc_id] ?? $this->humanizeGeneratedIdentifier($npc_id),
            ];
          }, array_values(array_filter(array_map('strval', is_array($room['npc_ids'] ?? NULL) ? $room['npc_ids'] : [])))),
          'items' => array_map(function (string $item_id): array {
            return [
              'content_id' => $item_id,
              'name' => $this->humanizeGeneratedIdentifier($item_id),
            ];
          }, array_values(array_filter(array_map('strval', is_array($room['item_ids'] ?? NULL) ? $room['item_ids'] : [])))),
          'hexes' => $hexes,
          'entry_points' => $entry_points,
          'exit_points' => $exit_points,
          'terrain' => is_array($layout_data['terrain'] ?? NULL) ? $layout_data['terrain'] : NULL,
          'lighting' => is_array($layout_data['lighting'] ?? NULL) ? $layout_data['lighting'] : NULL,
        ];
      }, $rooms));
      $candidate_room_ids = array_values(array_filter(array_map(
        static fn(array $room): string => trim((string) ($room['room_id'] ?? '')),
        $campaign_rooms
      )));
      $this->assertCampaignRoomBridgeContract($campaign_id, $candidate_room_ids, $storyline_id, $dungeon_id);
      $entry_room_id = (string) ($canonical_dungeon_data['entry_room'] ?? '');
      if ($entry_room_id === '' || !in_array($entry_room_id, array_map(static fn(array $room): string => (string) ($room['room_id'] ?? ''), $campaign_rooms), TRUE)) {
        throw new \RuntimeException(sprintf(
          'Storyline realization contract violation: entry room %s for storyline %s dungeon %s is not present in canonical spatial room payloads.',
          $entry_room_id !== '' ? $entry_room_id : '(empty)',
          $storyline_id !== '' ? $storyline_id : 'unknown',
          $dungeon_id !== '' ? $dungeon_id : 'unknown'
        ));
      }
      $campaign_dungeon_data = [
        'schema_version' => '1.0.0',
        'storyline_id' => $storyline_id,
        'goal_alignment' => (string) ($dungeon['goal_alignment'] ?? ''),
        'entry_room' => $entry_room_id,
        'level_id' => $entry_room_id,
        'hex_map' => [
          'map_id' => $dungeon_id,
          'connections' => $connections,
        ],
        'rooms' => $campaign_rooms,
        'entities' => [],
        'object_definitions' => [],
        'generation_context' => [
          'source' => 'storyline_generation',
          'generated_at' => date('c', $now),
        ],
      ];

      if (!$this->canonicalDungeonExists($dungeon_id)) {
        $this->database->merge('dungeoncrawler_content_dungeons')
          ->keys([
            'dungeon_id' => $dungeon_id,
          ])
          ->fields([
            'name' => (string) ($dungeon['name'] ?? $dungeon_id),
            'description' => (string) ($dungeon['goal_alignment'] ?? ''),
            'theme' => (string) ($dungeon['style'] ?? ''),
            'dungeon_data' => json_encode($canonical_dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'source_dungeon_id' => $storyline_id !== '' ? $storyline_id : NULL,
            'updated' => $now,
          ])
          ->expression('created', 'COALESCE(created, :created)', [':created' => $now])
          ->execute();
      }

      $this->database->merge('dc_campaign_dungeons')
        ->keys([
          'campaign_id' => $campaign_id,
          'dungeon_id' => $dungeon_id,
        ])
        ->fields([
          'name' => (string) ($dungeon['name'] ?? $dungeon_id),
          'description' => (string) ($dungeon['goal_alignment'] ?? ''),
          'theme' => (string) ($dungeon['style'] ?? ''),
          'dungeon_data' => json_encode($campaign_dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          'source_dungeon_id' => $dungeon_id,
          'updated' => $now,
        ])
        ->expression('created', 'COALESCE(created, :created)', [':created' => $now])
        ->execute();
      $summary['dungeons']++;

      foreach ($rooms as $room) {
        $room_id = trim((string) ($room['room_id'] ?? ''));
        if ($room_id === '') {
          continue;
        }
        $room_role = (string) ($room['room_role'] ?? 'room');
        $room_display_name = $this->resolveRoomDisplayName($room, $dungeon, $room_id);

        // Hard contract: do not write metadata-only fallback layout_data into campaign rows.
        $layout_data = $this->requireCanonicalRoomLayoutData($room_id, $storyline_id, $dungeon_id);
        $contents_data = [
          'npcs' => array_map(function (string $npc_id) use ($room, $npc_name_map): array {
            return [
              'content_id' => $npc_id,
              'name' => $npc_name_map[$npc_id] ?? $this->humanizeGeneratedIdentifier($npc_id),
              'role' => str_contains($npc_id, 'boss') || str_contains($npc_id, 'lieutenant') || str_contains($npc_id, 'sentinel') ? 'villain' : 'neutral',
              'description' => (string) ($room['summary'] ?? ''),
              'team' => 'storyline',
            ];
          }, array_values(array_filter(array_map('strval', is_array($room['npc_ids'] ?? NULL) ? $room['npc_ids'] : [])))),
          'items' => array_map(function (string $item_id) use ($room): array {
            return [
              'content_id' => $item_id,
              'name' => $this->humanizeGeneratedIdentifier($item_id),
              'description' => 'Storyline item aligned with ' . (string) ($room['style'] ?? 'the generated room') . '.',
              'quest_association' => (string) ($room['quest_template_id'] ?? ''),
              'tags' => ['storyline', 'generated', (string) ($room['room_role'] ?? 'room')],
            ];
          }, array_values(array_filter(array_map('strval', is_array($room['item_ids'] ?? NULL) ? $room['item_ids'] : [])))),
          'entities' => [],
          'obstacles' => [],
        ];

        $environment_tags = [
          'storyline',
          'generated',
          $room_role,
          (string) ($dungeon['style'] ?? 'generated'),
        ];
        $encoded_layout = json_encode($layout_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $encoded_contents = json_encode($contents_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (!$this->canonicalRoomExists($room_id)) {
          $this->database->merge('dungeoncrawler_content_rooms')
            ->keys([
              'room_id' => $room_id,
            ])
            ->fields([
              'name' => $room_display_name,
              'description' => (string) ($room['summary'] ?? ''),
              'environment_tags' => $environment_tags,
              'layout_data' => $encoded_layout,
              'contents_data' => $encoded_contents,
              'source_room_id' => NULL,
              'updated' => $now,
            ])
            ->expression('created', 'COALESCE(created, :created)', [':created' => $now])
            ->execute();
        }

        $this->resolveMapGeneratorService()->persistCanonicalCampaignRoom(
          $campaign_id,
          $room_id,
          $room_display_name,
          (string) ($room['summary'] ?? ''),
          $layout_data,
          $contents_data,
          $environment_tags,
          $room_id
        );
        $summary['rooms']++;

        $this->database->merge('dc_campaign_room_states')
          ->keys([
            'campaign_id' => $campaign_id,
            'room_id' => $room_id,
          ])
          ->fields([
            'is_cleared' => 0,
            'fog_state' => json_encode([
              'visibility' => 'initial',
              'discovered_hexes' => [],
              'runtime_room_items_seeded' => TRUE,
              'source' => 'storyline_generation',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'last_visited' => 0,
            'updated' => $now,
          ])
          ->execute();

        foreach ($contents_data['items'] as $item) {
          $content_id = trim((string) ($item['content_id'] ?? ''));
          if ($content_id === '') {
            continue;
          }

          $this->realizeGeneratedCampaignItem($campaign_id, $storyline_id, $room_id, $content_id, $item, $now);
          $summary['items']++;
        }
      }
    }

    return $summary;
  }

  protected function realizeGeneratedCampaignItem(int $campaign_id, string $storyline_id, string $room_id, string $content_id, array $item, int $now): void {
    $transaction = $this->database->startTransaction();
    try {
      $existing = $this->database->select('dc_campaign_content_registry', 'r')
        ->fields('r', ['content_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('content_type', 'item')
        ->condition('content_id', $content_id)
        ->forUpdate()->execute()->fetchField();
      if ($existing === FALSE) {
        $schema_data = $this->buildGeneratedItemContract($content_id, $item);
        $tags = json_encode($item['tags'] ?? ['storyline', 'generated'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->ensureGeneratedCanonicalItem($content_id, $item, $schema_data, $tags);
        $storage = new CanonicalItemVersionStorage($this->database);
        $version = $storage->describe($content_id)['version'];
        $source = $storage->load($content_id, $version);

        $this->database->merge('dc_campaign_content_registry')
          ->insertFields([
            'name' => $source['name'],
            'level' => $source['level'],
            'rarity' => $source['rarity'],
            'tags' => $source['tags'],
            'schema_data' => $source['schema_data'],
            'source_content_id' => $content_id,
            'source_version' => $version,
            'created' => $now,
            'updated' => $now,
          ])
          ->keys([
            'campaign_id' => $campaign_id,
            'content_type' => 'item',
            'content_id' => $content_id,
          ])
          ->execute();
      }

      $item_instance_id = sprintf('story_item_%d_%s', $campaign_id, substr(hash('sha256', $room_id . ':' . $content_id), 0, 16));
      $item_state = [
        'id' => $content_id,
        'content_id' => $content_id,
        'name' => (string) ($item['name'] ?? $content_id),
        'type' => 'storyline_item',
        'description' => (string) ($item['description'] ?? ''),
        'quest_association' => (string) ($item['quest_association'] ?? ''),
        'tags' => $item['tags'] ?? ['storyline', 'generated'],
        '_spawn' => [
          'source' => 'storyline_generation',
          'storyline_id' => $storyline_id,
          'room_id' => $room_id,
          'content_id' => $content_id,
        ],
      ];
      $this->database->merge('dc_campaign_item_instances')
        ->insertFields([
          'item_id' => $content_id,
          'location_type' => 'room',
          'location_ref' => $room_id,
          'quantity' => 1,
          'state_data' => json_encode($item_state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
          'created' => $now,
          'updated' => $now,
        ])
        ->keys([
          'campaign_id' => $campaign_id,
          'item_instance_id' => $item_instance_id,
        ])
        ->execute();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Build canonical dungeon template contract for dungeoncrawler_content_dungeons.
   *
   * Canonical template storage must use the validated storyline contract shape:
   * dungeon_data.entry_room + dungeon_data.rooms[string-room-id].
   *
   * @throws \InvalidArgumentException
   *   When required dungeon contract fields are missing or inconsistent.
   */
  protected function buildCanonicalDungeonTemplateData(string $storyline_id, array $dungeon, array $rooms, int $generated_at): array {
    $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
    if ($dungeon_id === '') {
      throw new \InvalidArgumentException('Canonical dungeon contract requires dungeon_id.');
    }

    $entry_room_id = trim((string) ($dungeon['entrance_room_id'] ?? ''));
    if ($entry_room_id === '') {
      throw new \InvalidArgumentException(sprintf(
        "Canonical dungeon '%s' contract requires entrance_room_id from storyline outline.",
        $dungeon_id
      ));
    }

    $room_ids = [];
    foreach (array_values($rooms) as $index => $room) {
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($room_id === '') {
        throw new \InvalidArgumentException(sprintf(
          "Canonical dungeon '%s' room[%d] is missing required room_id.",
          $dungeon_id,
          $index
        ));
      }
      $room_ids[$room_id] = TRUE;
    }
    if ($room_ids === []) {
      throw new \InvalidArgumentException(sprintf(
        "Canonical dungeon '%s' contract requires at least one room id in rooms[].",
        $dungeon_id
      ));
    }
    if (!isset($room_ids[$entry_room_id])) {
      throw new \InvalidArgumentException(sprintf(
        "Canonical dungeon '%s' contract requires entry room '%s' to exist in rooms[].",
        $dungeon_id,
        $entry_room_id
      ));
    }

    return [
      'schema_version' => '1.0.0',
      'storyline_id' => $storyline_id,
      'goal_alignment' => (string) ($dungeon['goal_alignment'] ?? ''),
      'entry_room' => $entry_room_id,
      'rooms' => array_values(array_keys($room_ids)),
      'generation_context' => [
        'source' => 'storyline_generation',
        'generated_at' => date('c', $generated_at),
      ],
    ];
  }

  /**
   * Load canonical room layout_data and enforce the spatial hard contract.
   *
   * @return array<string, mixed>
   *   Decoded canonical layout_data payload.
   */
  protected function requireCanonicalRoomLayoutData(string $room_id, string $storyline_id, string $dungeon_id): array {
    $room_id = trim($room_id);
    if ($room_id === '') {
      throw new \RuntimeException(sprintf(
        'Storyline realization contract violation: empty room_id for storyline %s dungeon %s.',
        $storyline_id !== '' ? $storyline_id : 'unknown',
        $dungeon_id !== '' ? $dungeon_id : 'unknown'
      ));
    }

    $layout_data = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['layout_data'])
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (!is_string($layout_data) || trim($layout_data) === '') {
      throw new \RuntimeException(sprintf(
        'Storyline realization contract violation: canonical room %s has no layout_data (storyline=%s dungeon=%s).',
        $room_id,
        $storyline_id !== '' ? $storyline_id : 'unknown',
        $dungeon_id !== '' ? $dungeon_id : 'unknown'
      ));
    }

    $decoded = json_decode($layout_data, TRUE);
    if (!is_array($decoded)) {
      throw new \RuntimeException(sprintf(
        'Storyline realization contract violation: canonical room %s layout_data is not valid JSON object (storyline=%s dungeon=%s).',
        $room_id,
        $storyline_id !== '' ? $storyline_id : 'unknown',
        $dungeon_id !== '' ? $dungeon_id : 'unknown'
      ));
    }

    $hexes = is_array($decoded['hexes'] ?? NULL) ? $decoded['hexes'] : [];
    if ($hexes === []) {
      throw new \RuntimeException(sprintf(
        'Storyline realization contract violation: canonical room %s has no hexes (storyline=%s dungeon=%s).',
        $room_id,
        $storyline_id !== '' ? $storyline_id : 'unknown',
        $dungeon_id !== '' ? $dungeon_id : 'unknown'
      ));
    }

    foreach ($hexes as $hex_index => $hex) {
      if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        throw new \RuntimeException(sprintf(
          'Storyline realization contract violation: canonical room %s hexes[%d] missing numeric q/r (storyline=%s dungeon=%s).',
          $room_id,
          $hex_index,
          $storyline_id !== '' ? $storyline_id : 'unknown',
          $dungeon_id !== '' ? $dungeon_id : 'unknown'
        ));
      }
    }

    return $decoded;
  }

  /**
   * Build campaign NPC specs from storyline contacts and generated boss outline.
   *
   * Future enhancement seam: replace static $level_bounds['min'|'max'] assignment
   * with StorylineScalingResolverService resolution against active campaign PCs.
   *
   * @see /docs/dungeoncrawler/STORYLINE_ACTOR_LEVEL_AND_RETINUE_SCALING_DESIGN.md
   *
   * @return array<int, array<string, mixed>>
   *   Normalized NPC specs keyed for canonical actor persistence.
   */
  public function buildStorylineNpcSpecs(array $storyline_data): array {
    $specs = [];
    $level_bounds = $this->parseLevelRange((string) ($storyline_data['metadata']['level_range'] ?? '1-4'));
    $mid_level = min(20, max($level_bounds['min'], (int) floor(($level_bounds['min'] + $level_bounds['max']) / 2)));

    foreach ((array) ($storyline_data['contacts'] ?? []) as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $entity_type = strtolower(trim((string) ($contact['entity_type'] ?? '')));
      if (!in_array($entity_type, ['campaign_npc', 'npc_template'], TRUE)) {
        continue;
      }

      $entity_ref = trim((string) ($contact['entity_id'] ?? ''));
      if ($entity_ref === '') {
        continue;
      }

      $specs[$entity_ref] = [
        'entity_ref' => $entity_ref,
        'name' => (string) ($contact['display_name'] ?? $entity_ref),
        'role' => 'contact',
        'attitude' => (string) ($contact['attitude'] ?? 'friendly'),
        'level' => $level_bounds['min'],
        'perception' => 4,
        'armor_class' => 14,
        'hit_points' => 20,
        'fort_save' => 4,
        'ref_save' => 4,
        'will_save' => 6,
        'lore_notes' => (string) ($contact['notes'] ?? ''),
        'dialogue_notes' => (string) ($contact['notes'] ?? ''),
        'canonical_location_id' => (string) (
          $contact['relationship_state']['runtime_materialization']['canonical_location_id']
          ?? ''
        ),
      ];
    }

    $outline = is_array($storyline_data['metadata']['generated_outline'] ?? NULL) ? $storyline_data['metadata']['generated_outline'] : [];
    $boss_specs = [];
    if (is_array($outline['sub_bosses'] ?? NULL)) {
      foreach (array_values($outline['sub_bosses']) as $index => $boss) {
        if (!is_array($boss)) {
          continue;
        }
        $boss_specs[(string) ($boss['boss_id'] ?? '')] = [
          'entity_ref' => (string) ($boss['boss_id'] ?? ''),
          'name' => (string) ($boss['name'] ?? 'Generated Lieutenant'),
          'role' => 'villain',
          'attitude' => 'hostile',
          'level' => $index === 0 ? $level_bounds['min'] : $mid_level,
          'perception' => 6 + $index,
          'armor_class' => 16 + $index,
          'hit_points' => 30 + ($index * 10),
          'fort_save' => 6 + $index,
          'ref_save' => 5 + $index,
          'will_save' => 6 + $index,
          'lore_notes' => trim((string) (($boss['style'] ?? '') . '. ' . ($boss['alignment_to_big_boss'] ?? ''))),
          'dialogue_notes' => 'Acts as a sub-boss in the storyline chain.',
        ];
      }
    }
    if (is_array($outline['big_boss'] ?? NULL)) {
      $boss = $outline['big_boss'];
      $boss_specs[(string) ($boss['boss_id'] ?? '')] = [
        'entity_ref' => (string) ($boss['boss_id'] ?? ''),
        'name' => (string) ($boss['name'] ?? 'Generated Final Boss'),
        'role' => 'villain',
        'attitude' => 'hostile',
        'level' => $level_bounds['max'],
        'perception' => 8,
        'armor_class' => 18,
        'hit_points' => 45,
        'fort_save' => 8,
        'ref_save' => 7,
        'will_save' => 8,
        'lore_notes' => trim((string) (($boss['style'] ?? '') . '. ' . ($boss['alignment_to_goal'] ?? ''))),
        'dialogue_notes' => 'Embodies the final goal anchor for the storyline.',
      ];
    }

    $dungeon_outlines = is_array($outline['dungeons'] ?? NULL)
      ? $this->extractStorylineDungeonOutlines($storyline_data)
      : [];
    foreach ($dungeon_outlines as $dungeon_index => $dungeon) {
      $rooms = array_values(array_filter(is_array($dungeon['rooms'] ?? NULL) ? $dungeon['rooms'] : [], 'is_array'));
      foreach ($rooms as $room) {
        $room_id = trim((string) ($room['room_id'] ?? ''));
        $room_name = (string) ($room['name'] ?? $room_id);
        $room_role = (string) ($room['room_role'] ?? 'room');
        foreach (array_values(array_filter(array_map('strval', is_array($room['npc_ids'] ?? NULL) ? $room['npc_ids'] : []))) as $npc_id) {
          if (isset($boss_specs[$npc_id]) || isset($specs[$npc_id])) {
            continue;
          }
          $boss_specs[$npc_id] = [
            'entity_ref' => $npc_id,
            'name' => $this->humanizeGeneratedIdentifier($npc_id),
            'role' => 'villain',
            'attitude' => 'hostile',
            'level' => min(20, max($level_bounds['min'], $level_bounds['min'] + $dungeon_index)),
            'perception' => 5 + $dungeon_index,
            'armor_class' => 15 + $dungeon_index,
            'hit_points' => 20 + ($dungeon_index * 8),
            'fort_save' => 5 + $dungeon_index,
            'ref_save' => 4 + $dungeon_index,
            'will_save' => 4 + $dungeon_index,
            'lore_notes' => 'Static storyline occupant for ' . $room_name . '.',
            'dialogue_notes' => 'Appears in the ' . $room_role . ' room of the storyline dungeon.',
            'canonical_location_id' => $room_id,
          ];
        }
      }
    }

    return array_values(array_filter(array_replace($specs, $boss_specs), static function (array $spec): bool {
      return trim((string) ($spec['entity_ref'] ?? '')) !== '';
    }));
  }

  /**
   * Normalize storyline-generated NPC fields for canonical actor persistence.
   */
  public function normalizeStorylineNpcFields(int $campaign_id, array $spec): ?array {
    $entity_ref = trim((string) ($spec['entity_ref'] ?? ''));
    if ($campaign_id <= 0 || $entity_ref === '') {
      return NULL;
    }

    return [
      'campaign_id' => $campaign_id,
      'name' => (string) ($spec['name'] ?? $entity_ref),
      'role' => (string) ($spec['role'] ?? 'neutral'),
      'attitude' => (string) ($spec['attitude'] ?? 'indifferent'),
      'level' => max(1, (int) ($spec['level'] ?? 1)),
      'perception' => max(0, (int) ($spec['perception'] ?? 0)),
      'armor_class' => max(10, (int) ($spec['armor_class'] ?? 10)),
      'hit_points' => max(1, (int) ($spec['hit_points'] ?? 1)),
      'fort_save' => (int) ($spec['fort_save'] ?? 0),
      'ref_save' => (int) ($spec['ref_save'] ?? 0),
      'will_save' => (int) ($spec['will_save'] ?? 0),
      'lore_notes' => (string) ($spec['lore_notes'] ?? ''),
      'dialogue_notes' => (string) ($spec['dialogue_notes'] ?? ''),
      'entity_ref' => $entity_ref,
      'location_type' => trim((string) ($spec['canonical_location_id'] ?? '')) !== '' ? 'room' : 'global',
      'location_ref' => trim((string) ($spec['canonical_location_id'] ?? '')),
      'updated' => time(),
    ];
  }

  /**
   * Normalize a content/entity ref into the canonical NPC runtime instance id.
   */
  protected function normalizeNpcInstanceId(string $entity_ref): string {
    $entity_ref = trim($entity_ref);
    if ($entity_ref === '') {
      return '';
    }
    return str_starts_with($entity_ref, 'npc_') ? $entity_ref : 'npc_' . $entity_ref;
  }

  /**
   * Normalize a storyline contact entity id into a runtime campaign NPC id.
   */
  protected function normalizeStorylineContactRuntimeId(string $entity_id): string {
    return $this->normalizeNpcInstanceId($entity_id);
  }

  /**
   * Rewrite storyline contacts into runtime-ready contact records.
   *
   * @param array<int, mixed> $contacts
   *   Storyline contact definitions.
   *
   * @return array<int, array<string, mixed>>
   *   Runtime contact definitions with resolved instance ids.
   */
  protected function buildRuntimeStorylineContacts(array $contacts): array {
    $runtime_contacts = [];

    foreach ($contacts as $contact) {
      if (!is_array($contact)) {
        continue;
      }

      $entity_type = strtolower(trim((string) ($contact['entity_type'] ?? '')));
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      if (!in_array($entity_type, ['campaign_npc', 'npc_template'], TRUE)) {
        throw new \RuntimeException(sprintf(
          'Storyline contact "%s" must use entity_type campaign_npc or npc_template before runtime realization.',
          $entity_id !== '' ? $entity_id : '(missing entity_id)'
        ));
      }
      if ($entity_id === '') {
        throw new \RuntimeException('Storyline contact is missing entity_id before runtime realization.');
      }

      $runtime_entity_id = trim((string) ($contact['runtime_entity_id'] ?? ''));
      if ($runtime_entity_id === '') {
        $runtime_entity_id = $this->normalizeStorylineContactRuntimeId($entity_id);
      }
      if ($runtime_entity_id === '') {
        continue;
      }

      $normalized_contact = $contact;
      $normalized_contact['entity_type'] = 'campaign_npc';
      $normalized_contact['entity_id'] = $entity_id;
      $normalized_contact['runtime_entity_id'] = $runtime_entity_id;
      $normalized_contact['introduces_to'] = $this->buildRuntimeStorylineIntroductions(
        is_array($contact['introduces_to'] ?? NULL) ? $contact['introduces_to'] : []
      );
      $runtime_contacts[] = $normalized_contact;
    }

    return $runtime_contacts;
  }

  /**
   * Rewrite storyline contact introductions into runtime-ready records.
   *
   * @param array<int, mixed> $introductions
   *   Storyline introduction definitions.
   *
   * @return array<int, array<string, mixed>>
   *   Runtime introduction definitions with resolved instance ids.
   */
  protected function buildRuntimeStorylineIntroductions(array $introductions): array {
    $runtime_introductions = [];

    foreach ($introductions as $introduction) {
      if (!is_array($introduction)) {
        continue;
      }

      $entity_type = strtolower(trim((string) ($introduction['entity_type'] ?? '')));
      $entity_id = trim((string) ($introduction['entity_id'] ?? ''));
      if (!in_array($entity_type, ['campaign_npc', 'npc_template'], TRUE)) {
        throw new \RuntimeException(sprintf(
          'Storyline introduction "%s" must use entity_type campaign_npc or npc_template before runtime realization.',
          $entity_id !== '' ? $entity_id : '(missing entity_id)'
        ));
      }
      if ($entity_id === '') {
        throw new \RuntimeException('Storyline introduction is missing entity_id before runtime realization.');
      }

      $runtime_entity_id = trim((string) ($introduction['runtime_entity_id'] ?? ''));
      if ($runtime_entity_id === '') {
        $runtime_entity_id = $this->normalizeStorylineContactRuntimeId($entity_id);
      }
      if ($runtime_entity_id === '') {
        continue;
      }

      $normalized_introduction = $introduction;
      $normalized_introduction['entity_type'] = 'campaign_npc';
      $normalized_introduction['entity_id'] = $entity_id;
      $normalized_introduction['runtime_entity_id'] = $runtime_entity_id;
      $runtime_introductions[] = $normalized_introduction;
    }

    return $runtime_introductions;
  }

  /**
   * Create a campaign instance from an existing canonical actor.
   */
  protected function buildStorylineNpcFromLibrary(int $campaign_id, string $instance_id, array $fields, array $library): array {
    $runtime = $this->buildStorylineNpcActorFields($campaign_id, $instance_id, $fields);
    foreach (self::LIBRARY_ACTOR_COPY_FIELDS as $key) {
      if (array_key_exists($key, $library)) {
        $runtime[$key] = $library[$key];
      }
    }
    $entity_ref = (string) $fields['entity_ref'];
    $state = $this->validateStorylineActorSourceData($entity_ref, $library);
    $state['content_id'] = (string) $fields['entity_ref'];
    $character_data = json_decode((string) ($library['character_data'] ?? '{}'), TRUE);
    if (is_array($character_data) && !empty($character_data['canonical_actor_version'])) {
      $state['source_canonical_actor_id'] = $entity_ref;
      $state['source_canonical_actor_version'] = $character_data['canonical_actor_version'];
    }
    $runtime['state_data'] = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $runtime['character_id'] = (int) $library['id'];
    $runtime['source_character_id'] = (int) $library['id'] ?: NULL;
    $runtime['type'] = (string) ($library['type'] ?? 'npc');
    $runtime['lifecycle_state'] = $runtime['type'] === 'pc'
      ? 'campaign_runtime'
      : (($runtime['role'] ?? '') === 'merchant' ? 'campaign_merchant' : 'campaign_npc');
    return $runtime;
  }

  /**
   * Build dc_campaign_characters upsert fields from normalized storyline NPC data.
   *
   * @param array<string, mixed> $fields
   * @param array<string, mixed> $existing
   *
   * @return array<string, mixed>
   */
  protected function buildStorylineNpcActorFields(int $campaign_id, string $instance_id, array $fields, array $existing = []): array {
    $now = time();
    $existing_state = json_decode((string) ($existing['state_data'] ?? '{}'), TRUE);
    if (!is_array($existing_state)) {
      $existing_state = [];
    }
    $existing_character_data = json_decode((string) ($existing['character_data'] ?? '{}'), TRUE);
    if (!is_array($existing_character_data)) {
      $existing_character_data = [];
    }

    $stats = is_array($existing_state['stats'] ?? NULL) ? $existing_state['stats'] : [];
    $stats['perception'] = max(0, (int) ($fields['perception'] ?? 0));
    $stats['ac'] = max(10, (int) ($fields['armor_class'] ?? 10));
    $stats['currentHp'] = max(1, (int) ($fields['hit_points'] ?? 1));
    $stats['maxHp'] = max(1, (int) ($fields['hit_points'] ?? 1));
    $stats['fortitude'] = (int) ($fields['fort_save'] ?? 0);
    $stats['reflex'] = (int) ($fields['ref_save'] ?? 0);
    $stats['will'] = (int) ($fields['will_save'] ?? 0);

    $state_data = $existing_state;
    $state_data['content_id'] = (string) ($fields['entity_ref'] ?? '');
    $state_data['role'] = (string) ($fields['role'] ?? 'neutral');
    $state_data['description'] = (string) ($fields['dialogue_notes'] ?? '');
    $state_data['backstory'] = (string) ($fields['lore_notes'] ?? '');
    $state_data['stats'] = $stats;
    $state_data['npc_profile'] = [
      'attitude' => (string) ($fields['attitude'] ?? 'indifferent'),
      'lore_notes' => (string) ($fields['lore_notes'] ?? ''),
      'dialogue_notes' => (string) ($fields['dialogue_notes'] ?? ''),
    ];

    $character_data = $existing_character_data;
    $character_data['name'] = (string) ($fields['name'] ?? $fields['entity_ref'] ?? '');
    $character_data['type'] = 'npc';
    $character_data['role'] = (string) ($fields['role'] ?? 'neutral');
    $character_data['step'] = 8;
    $character_data['level'] = max(1, (int) ($fields['level'] ?? 1));
    $character_data['description'] = (string) ($fields['dialogue_notes'] ?? '');
    $character_data['backstory'] = (string) ($fields['lore_notes'] ?? '');
    $character_data['attitude'] = (string) ($fields['attitude'] ?? 'indifferent');
    $character_data['stats'] = $stats;

    $requested_location_ref = trim((string) ($fields['location_ref'] ?? ''));
    $requested_location_type = strtolower(trim((string) ($fields['location_type'] ?? '')));
    $location_ref = $requested_location_ref !== ''
      ? $requested_location_ref
      : (string) ($existing['location_ref'] ?? '');
    if ($requested_location_ref !== '') {
      $location_type = $requested_location_type !== '' ? $requested_location_type : 'room';
    }
    else {
      $location_type = (string) ($existing['location_type'] ?? 'global');
      if (trim($location_type) === '') {
        $location_type = 'global';
      }
    }

    $role = (string) ($fields['role'] ?? 'neutral');
    $upsert = [
      'campaign_id' => $campaign_id,
      'character_id' => 0,
      'source_character_id' => NULL,
      'name' => (string) ($fields['name'] ?? $fields['entity_ref'] ?? ''),
      'level' => max(1, (int) ($fields['level'] ?? 1)),
      'ancestry' => (string) ($existing['ancestry'] ?? ''),
      'class' => (string) ($existing['class'] ?? ''),
      'hp_current' => max(1, (int) ($fields['hit_points'] ?? 1)),
      'hp_max' => max(1, (int) ($fields['hit_points'] ?? 1)),
      'armor_class' => max(10, (int) ($fields['armor_class'] ?? 10)),
      'experience_points' => (int) ($existing['experience_points'] ?? 0),
      'position_q' => (int) ($existing['position_q'] ?? 0),
      'position_r' => (int) ($existing['position_r'] ?? 0),
      'position_h3' => strtolower(trim((string) (
        $fields['position_h3']
        ?? $existing['position_h3']
        ?? ''
      ))),
      'last_room_id' => $location_type === 'room' ? $location_ref : (string) ($existing['last_room_id'] ?? ''),
      'instance_id' => $instance_id,
      'type' => 'npc',
      'character_data' => json_encode($character_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'state_data' => json_encode($state_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'status' => 1,
      'uid' => (int) ($existing['uid'] ?? 0),
      'role' => $role,
      'lifecycle_state' => $role === 'merchant' ? 'campaign_merchant' : 'campaign_npc',
      'location_type' => $location_type,
      'location_ref' => $location_ref,
      'is_active' => (int) ($existing['is_active'] ?? 1),
      'joined' => (int) ($existing['joined'] ?? $now),
      'updated' => $now,
      'changed' => $now,
    ];

    if (!isset($existing['id'])) {
      $upsert += [
        'created' => $now,
        'version' => 1,
        'default_character_data' => NULL,
        'default_locations' => NULL,
        'portrait' => NULL,
      ];
    }

    return $upsert;
  }

  /**
   * Build NPC sheet seed payload aligned with NpcService-generated jobs.
   */
  public function buildNpcSheetSeedData(array $fields): array {
    return [
      'entity_ref' => (string) ($fields['entity_ref'] ?? ''),
      'name' => (string) ($fields['name'] ?? ''),
      'role' => (string) ($fields['role'] ?? 'neutral'),
      'level' => max(1, (int) ($fields['level'] ?? 1)),
      'description' => (string) (($fields['dialogue_notes'] ?? '') !== '' ? $fields['dialogue_notes'] : ($fields['lore_notes'] ?? '')),
      'attitude' => (string) ($fields['attitude'] ?? 'indifferent'),
      'stats' => [
        'perception' => max(0, (int) ($fields['perception'] ?? 0)),
        'ac' => max(10, (int) ($fields['armor_class'] ?? 10)),
        'currentHp' => max(1, (int) ($fields['hit_points'] ?? 1)),
        'maxHp' => max(1, (int) ($fields['hit_points'] ?? 1)),
        'fortitude' => (int) ($fields['fort_save'] ?? 0),
        'reflex' => (int) ($fields['ref_save'] ?? 0),
        'will' => (int) ($fields['will_save'] ?? 0),
      ],
    ];
  }

  /**
   * Extract dungeon outlines from expanded storyline metadata.
   *
   * No fallback/synthetic outline generation is permitted. Storyline realization
   * requires canonical generated_outline.dungeons payloads.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized dungeon outline payloads.
   */
  public function extractStorylineDungeonOutlines(array $storyline_data): array {
    $outline = is_array($storyline_data['metadata']['generated_outline'] ?? NULL) ? $storyline_data['metadata']['generated_outline'] : [];
    $dungeons = array_values(array_filter(is_array($outline['dungeons'] ?? NULL) ? $outline['dungeons'] : [], 'is_array'));
    if ($dungeons !== []) {
      return $dungeons;
    }

    if (is_array($outline['entry_dungeon'] ?? NULL)) {
      throw new \RuntimeException('Storyline realization contract violation: generated_outline.dungeons is required; entry_dungeon fallback outlines are not allowed.');
    }
    if ($outline === []) {
      return [];
    }
    throw new \RuntimeException('Storyline realization contract violation: generated_outline.dungeons is missing or invalid.');
  }

  /**
   * Enforce generator-grade graph bridge requirements before campaign room writes.
   *
   * @param array<int, string> $candidate_room_ids
   *   Rooms scheduled for insertion into dc_campaign_rooms.
   */
  protected function assertCampaignRoomBridgeContract(
    int $campaign_id,
    array $candidate_room_ids,
    string $storyline_id,
    string $dungeon_id
  ): void {
    $candidate_room_ids = array_values(array_unique(array_filter(array_map('strval', $candidate_room_ids))));
    if ($campaign_id <= 0 || $candidate_room_ids === []) {
      return;
    }

    $existing_rows = $this->database->select('dc_campaign_rooms', 'r')
      ->fields('r', ['room_id'])
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchCol();
    $known_room_ids = [];
    foreach ((array) $existing_rows as $room_id) {
      $normalized = trim((string) $room_id);
      if ($normalized !== '') {
        $known_room_ids[$normalized] = TRUE;
      }
    }
    if ($known_room_ids === []) {
      return;
    }

    $pending = [];
    foreach ($candidate_room_ids as $room_id) {
      $layout_data = $this->requireCanonicalRoomLayoutData($room_id, $storyline_id, $dungeon_id);
      $pending[$room_id] = $this->extractExitTargetRoomIds($layout_data);
    }

    while ($pending !== []) {
      $progressed = FALSE;
      foreach ($pending as $room_id => $target_room_ids) {
        $bridges_known_graph = FALSE;
        foreach ($target_room_ids as $target_room_id) {
          if (isset($known_room_ids[$target_room_id])) {
            $bridges_known_graph = TRUE;
            break;
          }
        }
        if (!$bridges_known_graph) {
          continue;
        }

        $known_room_ids[$room_id] = TRUE;
        unset($pending[$room_id]);
        $progressed = TRUE;
      }

      if ($progressed) {
        continue;
      }

      throw new \RuntimeException(sprintf(
        'Storyline realization contract violation: campaign %d storyline %s dungeon %s would materialize disconnected room rows (%s).',
        $campaign_id,
        $storyline_id !== '' ? $storyline_id : 'unknown',
        $dungeon_id !== '' ? $dungeon_id : 'unknown',
        implode(', ', array_keys($pending))
      ));
    }
  }

  /**
   * Extract unique target room IDs from layout_data.exits.
   *
   * @return array<int, string>
   *   Target room IDs.
   */
  protected function extractExitTargetRoomIds(array $layout_data): array {
    $targets = [];
    foreach ((array) ($layout_data['exits'] ?? []) as $exit) {
      if (!is_array($exit)) {
        continue;
      }
      $target_room_id = trim((string) ($exit['target_room_id'] ?? $exit['destination_id'] ?? $exit['room_id'] ?? ''));
      if ($target_room_id !== '') {
        $targets[$target_room_id] = TRUE;
      }
    }
    return array_values(array_keys($targets));
  }

  /**
   * Resolve map generator service for centralized campaign room persistence.
   */
  protected function resolveMapGeneratorService(): MapGeneratorService {
    if (\Drupal::hasService('dungeoncrawler_content.map_generator')) {
      $candidate = \Drupal::service('dungeoncrawler_content.map_generator');
      if ($candidate instanceof MapGeneratorService) {
        return $candidate;
      }
    }
    throw new \RuntimeException('Storyline realization contract violation: MapGeneratorService is required for campaign room persistence.');
  }

  /**
   * Convert generated identifiers into readable fallback display text.
   */
  public function humanizeGeneratedIdentifier(string $identifier): string {
    $text = trim(str_replace(['_', '-'], ' ', $identifier));
    if ($text === '') {
      return 'Generated Asset';
    }
    return ucwords($text);
  }

  /**
   * Resolve a readable room display name and avoid role-only placeholders.
   */
  protected function resolveRoomDisplayName(array $room, array $dungeon, string $room_id): string {
    $raw_name = trim((string) ($room['name'] ?? ''));
    if ($raw_name !== '' && !$this->isGenericRoomName($raw_name)) {
      return $raw_name;
    }

    $room_role = trim((string) ($room['room_role'] ?? ''));
    if ($room_role === '') {
      $room_role = $this->inferRoomRoleFromRoomId($room_id);
    }
    $role_label = $this->humanizeRoomRoleLabel($room_role);
    $dungeon_label = $this->resolveDungeonDisplayName($dungeon, $room_id);

    if ($dungeon_label !== '') {
      return $dungeon_label . ' — ' . $role_label;
    }

    if ($raw_name !== '') {
      return $raw_name;
    }

    return $this->humanizeGeneratedIdentifier($room_id);
  }

  /**
   * Return TRUE when room name is an unhelpful role placeholder.
   */
  protected function isGenericRoomName(string $name): bool {
    $normalized = strtolower(trim($name));
    return in_array($normalized, [
      '',
      'room',
      'unknown room',
      'dungeon entrance',
      'entrance',
      'gauntlet',
      'sanctum',
      'lieutenant',
      'boss',
    ], TRUE);
  }

  /**
   * Resolve a readable dungeon label for room naming.
   */
  protected function resolveDungeonDisplayName(array $dungeon, string $room_id): string {
    $dungeon_name = trim((string) ($dungeon['name'] ?? ''));
    if ($dungeon_name !== '') {
      return $dungeon_name;
    }

    $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
    if ($dungeon_id === '') {
      $dungeon_id = preg_replace('/-(room-\d+|entrance)$/', '', $room_id) ?: $room_id;
    }

    $normalized_id = preg_replace('/-entry-dungeon$/', '', $dungeon_id) ?: $dungeon_id;
    $normalized_id = preg_replace('/^i-want-a-new-storyline-about-/', '', $normalized_id) ?: $normalized_id;
    $normalized_id = preg_replace('/^storyline-bootstrap-([a-z0-9]+)$/i', 'bootstrap-$1-storyline', $normalized_id) ?: $normalized_id;

    return $this->humanizeGeneratedIdentifier($normalized_id);
  }

  /**
   * Map room role to user-facing label.
   */
  protected function humanizeRoomRoleLabel(string $room_role): string {
    $normalized = strtolower(trim($room_role));
    return match ($normalized) {
      'entrance' => 'Entrance',
      'gauntlet' => 'Gauntlet',
      'sanctum' => 'Sanctum',
      'lieutenant' => 'Lieutenant Chamber',
      'boss' => 'Boss Chamber',
      default => $normalized !== '' ? $this->humanizeGeneratedIdentifier($normalized) : 'Room',
    };
  }

  /**
   * Infer room role from canonical room_id conventions.
   */
  protected function inferRoomRoleFromRoomId(string $room_id): string {
    $trimmed_id = trim($room_id);
    if ($trimmed_id === '') {
      return 'room';
    }
    if (str_ends_with($trimmed_id, '-entrance')) {
      return 'entrance';
    }
    if (preg_match('/-room-(\d+)$/', $trimmed_id, $matches)) {
      return match ((int) $matches[1]) {
        1 => 'entrance',
        2 => 'gauntlet',
        3 => 'sanctum',
        4 => 'lieutenant',
        5 => 'boss',
        default => 'room',
      };
    }
    return 'room';
  }

  /**
   * Build a canonical generated item contract.
   */
  protected function buildGeneratedItemContract(string $content_id, array $item): array {
    $contract = [
      'schema_version' => '1.0.0',
      'item_id' => $content_id,
      'name' => (string) ($item['name'] ?? $content_id),
      'item_type' => 'artifact',
      'level' => 1,
      'rarity' => 'common',
      'description' => (string) ($item['description'] ?? ''),
      'traits' => array_values(array_filter(array_map('strval', $item['tags'] ?? []))),
    ];

    if ($this->stateValidationService !== NULL) {
      $validation = $this->stateValidationService->validateItemDefinitionStructure($contract);
      if (!($validation['valid'] ?? FALSE)) {
        throw new \RuntimeException('Generated item contract violation: ' . implode('; ', $validation['errors'] ?? []));
      }
    }

    return $contract;
  }

  /**
   * Parse a level range string into numeric bounds.
   *
   * @return array{min:int,max:int}
   *   Normalized level bounds.
   */
  protected function parseLevelRange(string $range): array {
    if (preg_match('/^\s*(\d{1,2})\s*-\s*(\d{1,2})\s*$/', $range, $matches)) {
      $min = max(1, min(20, (int) $matches[1]));
      $max = max($min, min(20, (int) $matches[2]));
      return ['min' => $min, 'max' => $max];
    }

    $level = max(1, min(20, (int) preg_replace('/\D+/', '', $range)));
    if ($level <= 0) {
      $level = 1;
    }

    return ['min' => $level, 'max' => $level];
  }

  /**
   * Check whether a canonical dungeon template row already exists.
   */
  protected function canonicalDungeonExists(string $dungeon_id): bool {
    $dungeon_id = trim($dungeon_id);
    if ($dungeon_id === '') {
      return FALSE;
    }

    $existing = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->condition('dungeon_id', $dungeon_id)
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $existing > 0;
  }

  /**
   * Check whether a canonical room template row already exists.
   */
  protected function canonicalRoomExists(string $room_id): bool {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return FALSE;
    }

    $existing = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->condition('room_id', $room_id)
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $existing > 0;
  }

  /**
   * Capture an existing item or create and capture a generated source.
   */
  protected function ensureGeneratedCanonicalItem(string $content_id, array $item, array $schema_data, string $tags): void {
    (new CanonicalItemVersionStorage($this->database))->writeCurrent($content_id, function () use ($content_id, $item, $schema_data, $tags) {
      if ($this->canonicalRegistryItemExists($content_id)) {
        return 0;
      }
      return $this->database->insert('dungeoncrawler_content_registry')
        ->fields([
          'content_type' => 'item',
          'content_id' => $content_id,
          'name' => (string) ($item['name'] ?? $content_id),
          'level' => NULL,
          'rarity' => 'common',
          'tags' => $tags,
          'schema_data' => json_encode($schema_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
          'source_file' => 'storyline_generated',
          'version' => '1.0',
        ])
        ->execute();
    });
  }

  /**
   * Check whether a canonical item contract already exists.
   */
  protected function canonicalRegistryItemExists(string $content_id): bool {
    $content_id = trim($content_id);
    if ($content_id === '') {
      return FALSE;
    }

    $existing = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->condition('content_type', 'item')
      ->condition('content_id', $content_id)
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $existing > 0;
  }

}
