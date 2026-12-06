<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionValidationException;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;

/**
 * The single authority for canonical placeable object definitions.
 *
 * Specification:
 * copilot-hq 20260904-dc-canonical-dungeon-editor-architecture/
 *   19-definition-editor-spec.md
 *
 * Extracted from RoomEditorService so that the Room Editor, the Dungeon
 * Editor, the definition editors and the editor GM harness all read and write
 * definitions through one service rather than reaching into two storage
 * tables from four places.
 *
 * The old RoomEditorService methods were removed, not wrapped: a delegating
 * shim would leave two entry points and the drift it is meant to prevent.
 *
 * Storage is deliberately not uniform, and this service is the only place that
 * knows it:
 *  - item, trap, hazard           -> dungeoncrawler_content_registry
 *  - obstacle                     -> the same table, but content_type is
 *                                    'obstacle_object', not 'obstacle'
 *  - actor (pc, npc)              -> the library actor row, read and
 *                                    written only through
 *                                    ActorDefinitionMirror
 *  - actor (trap, obstacle, party) -> dc_canonical_actors, until those
 *                                    placeables get their own home
 */
class CanonicalDefinitionService {

  /**
   * The canonical definition families.
   */
  public const FAMILIES = ['actor', 'item', 'obstacle', 'trap', 'hazard'];

  /**
   * The family stored outside the content registry.
   */
  private const ACTOR_FAMILY = 'actor';

  /**
   * The `state_data.class` that makes an actor definition a creature.
   */
  public const CREATURE_CLASS = 'creature';

  /**
   * Actor types whose definition is a library actor row.
   */
  public const LIBRARY_ACTOR_TYPES = ['pc', 'npc'];

  /**
   * Keys the library row adds around a definition's state_data.
   */
  public const LIBRARY_ROW_KEYS = ['actor_id', 'canonical_actor_version', 'canonical_definition'];

  /**
   * Family to schema file, relative to config/schemas.
   *
   * Every family has a schema. A family without one cannot be edited or
   * written by anything, and that is enforced, not defaulted.
   */
  public const SCHEMA_FILES = [
    'actor' => 'canonical_actor.schema.json',
    'item' => 'item.schema.json',
    'obstacle' => 'obstacle.schema.json',
    'trap' => 'trap.schema.json',
    'hazard' => 'hazard.schema.json',
  ];

  /**
   * Payload property that carries the definition identity per family.
   */
  public const ID_PROPERTIES = [
    'actor' => 'actor_id',
    'item' => 'item_id',
    'obstacle' => 'object_id',
    'trap' => 'trap_id',
    'hazard' => 'hazard_id',
  ];

  /**
   * Payload property that carries the display name per family.
   */
  public const NAME_PROPERTIES = [
    'actor' => 'display_name',
    'item' => 'name',
    'obstacle' => 'label',
    'trap' => 'name',
    'hazard' => 'name',
  ];

  /**
   * Loaded schemas, keyed by family.
   *
   * @var array<string, array>
   */
  private array $schemas = [];

  public function __construct(
    protected Connection $database,
    protected DefinitionSchemaValidator $validator,
    protected ?string $schemaDirectory = NULL,
    protected ?ObjectImageValidationService $imageValidation = NULL,
  ) {
    $this->schemaDirectory ??= dirname(__DIR__, 2) . '/config/schemas';
  }

  /**
   * Returns the family JSON Schema.
   *
   * @throws \RuntimeException
   *   `definition_schema_missing:<family>` when the file is absent or invalid.
   */
  public function schemaForFamily(string $family): array {
    $this->assertFamily($family);
    if (!isset($this->schemas[$family])) {
      $path = $this->schemaDirectory . '/' . self::SCHEMA_FILES[$family];
      $decoded = is_file($path) ? json_decode((string) file_get_contents($path), TRUE) : NULL;
      if (!is_array($decoded)) {
        throw new \RuntimeException('definition_schema_missing:' . $family);
      }
      $this->schemas[$family] = $decoded;
    }

    return $this->schemas[$family];
  }

  /**
   * Whether a definition is quarantined (excluded from canonical selection).
   *
   * The quarantine holding set records definitions that cannot be losslessly
   * canonicalized. A quarantined definition is not part of the canonical
   * library and must never back a runtime instance. This service is the single
   * authority that knows the quarantine table exists.
   */
  public function isQuarantined(string $family, string $definition_id): bool {
    $this->assertFamily($family);
    $definition_id = trim($definition_id);
    if ($definition_id === '') {
      return FALSE;
    }
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_definition_quarantine')) {
      return FALSE;
    }

    return (bool) $this->database->select('dungeoncrawler_content_definition_quarantine', 'q')
      ->fields('q', ['id'])
      ->condition('family', $family)
      ->condition('definition_id', $definition_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
  }

  /**
   * Resolve the canonical, non-quarantined definition reference or hard-fail.
   *
   * This is the definition authority's answer to "what immutable canonical
   * definition does this identity point at?". It hard-fails when the identity
   * is missing from the canonical library or is quarantined; it never
   * substitutes a definition by slug/name. Callers that own mutable runtime
   * instances (e.g. ItemStateService) use this to bind an instance to its
   * canonical definition ref/version explicitly.
   *
   * @return array{definition_id:string,version:string,family:string,label:string,category:string,source_table:string,source_hash:string}
   *
   * @throws \OutOfBoundsException
   *   `definition_missing:<family>:<id>` or `definition_quarantined:<family>:<id>`.
   */
  public function requireCanonicalDefinitionRef(string $family, string $definition_id): array {
    $this->assertFamily($family);
    $definition_id = trim($definition_id);
    if ($definition_id === '') {
      throw new \OutOfBoundsException('definition_missing:' . $family . ':');
    }
    $entry = $this->catalogEntry($family, $definition_id);
    if ($entry === NULL) {
      throw new \OutOfBoundsException('definition_missing:' . $family . ':' . $definition_id);
    }
    if ($this->isQuarantined($family, $definition_id)) {
      throw new \OutOfBoundsException('definition_quarantined:' . $family . ':' . $definition_id);
    }

    $source_authority = is_array($entry['source_authority'] ?? NULL) ? $entry['source_authority'] : [];

    return [
      'definition_id' => (string) ($entry['definition_id'] ?? $definition_id),
      'version' => (string) ($entry['definition_version'] ?? ''),
      'family' => (string) ($entry['family'] ?? $family),
      'label' => (string) ($entry['label'] ?? ''),
      'category' => (string) ($entry['category'] ?? ''),
      'source_table' => (string) ($source_authority['source_table'] ?? ''),
      'source_hash' => (string) ($source_authority['source_hash'] ?? ''),
    ];
  }

  /**
   * Resolves the canonical item source selected by its exact version.
   */
  public function requireCanonicalItemVersion(string $item_id, string $version): array {
    if ($this->isQuarantined('item', $item_id)) {
      throw new \OutOfBoundsException('definition_quarantined:item:' . $item_id);
    }

    $source = (new CanonicalItemVersionStorage($this->database))->load($item_id, $version);
    $data = json_decode((string) $source['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $category = $data['category'] ?? $data['item_type'] ?? $data['type'] ?? 'item';
    $entry = $this->normalizeDefinition('item', $item_id, $version, (string) $source['name'], (string) $category, $data, 'dungeoncrawler_content_registry');
    return [
      'definition_id' => $item_id,
      'version' => $version,
      'family' => 'item',
      'label' => $entry['label'],
      'category' => $entry['category'],
      'source_table' => $entry['source_authority']['source_table'],
      'source_hash' => $entry['source_authority']['source_hash'],
    ];
  }

  /**
   * Resolves an item's current published canonical definition.
   */
  public function requireCurrentCanonicalItem(string $item_id): array {
    $current = (new CanonicalItemVersionStorage($this->database))->describe($item_id);
    return $this->requireCanonicalItemVersion($item_id, $current['version']);
  }

  /**
   * Builds a definition reference from a campaign's item copy.
   */
  public function campaignItemDefinitionRef(string $item_id, array $source): array {
    $data = self::decodeSnapshotRegistryPayload('item', $item_id, $source['schema_data']);
    $category = $data['category'] ?? $data['item_type'] ?? $data['type'] ?? 'item';
    $entry = $this->normalizeDefinition('item', $item_id, $source['source_version'], $source['name'], (string) $category, $data, 'dc_campaign_content_registry');
    return [
      'definition_id' => $item_id,
      'version' => $source['source_version'],
      'family' => 'item',
      'label' => $entry['label'],
      'category' => $entry['category'],
      'source_table' => $entry['source_authority']['source_table'],
      'source_hash' => $entry['source_authority']['source_hash'],
    ];
  }

  /**
   * Payload property holding the identity for a family.
   */
  public function idProperty(string $family): string {
    $this->assertFamily($family);

    return self::ID_PROPERTIES[$family];
  }

  /**
   * Payload property holding the display name for a family.
   */
  public function nameProperty(string $family): string {
    $this->assertFamily($family);

    return self::NAME_PROPERTIES[$family];
  }

  public function definitionLifecycle(string $family, string $definition_id): array {
    $this->assertFamily($family);
    if ($this->currentVersion($family, $definition_id) === NULL) {
      throw new \OutOfBoundsException('definition_not_found');
    }
    $state = $this->lifecycleState($family, $definition_id);
    return $state + ['family' => $family, 'definition_id' => $definition_id, 'definition_version' => $this->currentVersion($family, $definition_id)];
  }

  private function lifecycleState(string $family, string $definition_id): array {
    $row = $this->database->select('dungeoncrawler_content_definition_lifecycle', 'l')
      ->fields('l')
      ->condition('family', $family)
      ->condition('definition_id', $definition_id)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return ['status' => 'active', 'revision' => 0, 'reason' => '', 'changed_by' => NULL, 'changed_at' => NULL];
    }
    if (!in_array($row['status'], ['active', 'retired'], TRUE)) {
      throw new \DomainException('definition_lifecycle_status_invalid:' . $family . ':' . $definition_id);
    }
    foreach (['revision', 'changed_by', 'changed_at'] as $key) {
      $row[$key] = (int) $row[$key];
    }
    return $row;
  }

  public function assertDefinitionSelectable(string $family, string $definition_id): void {
    $this->assertFamily($family);
    if ($this->lifecycleState($family, $definition_id)['status'] === 'retired') {
      throw new \DomainException('definition_retired:' . $family . ':' . $definition_id);
    }
  }

  /**
   * IDs of one family's retired definitions.
   *
   * @return array<string, true>
   */
  public function retiredDefinitionIds(string $family): array {
    $this->assertFamily($family);
    return array_fill_keys(array_map('strval', $this->database->select('dungeoncrawler_content_definition_lifecycle', 'l')
      ->fields('l', ['definition_id'])
      ->condition('family', $family)
      ->condition('status', 'retired')
      ->execute()
      ->fetchCol()), TRUE);
  }

  private function retiredDefinitionKeys(): array {
    $keys = [];
    $rows = $this->database->select('dungeoncrawler_content_definition_lifecycle', 'l')
      ->fields('l', ['family', 'definition_id'])
      ->condition('status', 'retired')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
      $keys[$row['family'] . ':' . $row['definition_id']] = TRUE;
    }
    return $keys;
  }

  /**
   * Change selection eligibility, never delete the definition or its references.
   */
  public function setDefinitionLifecycle(string $family, string $definition_id, string $status, string $expected_version, int $expected_revision, string $reason, AccountInterface $account): array {
    if (!$account->hasPermission('administer dungeoncrawler content')) {
      throw new \UnexpectedValueException('definition_lifecycle_access_denied');
    }
    if (!in_array($status, ['active', 'retired'], TRUE) || trim($reason) === '' || mb_strlen($reason) > 2000 || $expected_revision < 0) {
      throw new \InvalidArgumentException('definition_lifecycle_request_invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      $state = $this->definitionLifecycle($family, $definition_id);
      if ($state['definition_version'] !== $expected_version || $state['revision'] !== $expected_revision) {
        throw new \RuntimeException('definition_lifecycle_conflict', 409);
      }
      if ($state['status'] === $status) {
        throw new \DomainException('definition_lifecycle_already_' . $status);
      }
      $fields = [
        'status' => $status,
        'revision' => $expected_revision + 1,
        'reason' => trim($reason),
        'changed_by' => (int) $account->id(),
        'changed_at' => time(),
      ];
      if ($expected_revision === 0) {
        $this->database->insert('dungeoncrawler_content_definition_lifecycle')
          ->fields($fields + ['family' => $family, 'definition_id' => $definition_id])
          ->execute();
      }
      else {
        $changed = $this->database->update('dungeoncrawler_content_definition_lifecycle')
          ->fields($fields)
          ->condition('family', $family)
          ->condition('definition_id', $definition_id)
          ->condition('revision', $expected_revision)
          ->execute();
        if ($changed !== 1) {
          throw new \RuntimeException('definition_lifecycle_conflict', 409);
        }
      }
      return $this->definitionLifecycle($family, $definition_id) + ['affected_published_rooms' => $this->publishedRoomsReferencing($family, $definition_id)];
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      $transaction->rollBack();
      throw new \RuntimeException('definition_lifecycle_conflict', 409, $exception);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * The schema-shaped payload for one stored definition.
   *
   * For registry families this is `schema_data`. For actors the schema
   * governs the whole row, so the row is assembled into the payload.
   */
  public function definitionPayload(string $family, string $definition_id): array {
    $entry = $this->loadCanonicalEntry($family, $definition_id);
    if ($family !== self::ACTOR_FAMILY) {
      return $entry['schema_data'];
    }

    return $this->actorPayload([
      'actor_id' => $entry['definition_id'],
      'version' => $entry['version'],
      'actor_type' => $entry['category'],
      'display_name' => $entry['name'],
      'state_data' => $entry['schema_data'],
      'source_module' => $entry['source_module'],
      'metadata' => $entry['metadata'],
    ]);
  }

  /**
   * The schema-shaped payload of one stored actor record.
   */
  private function actorPayload(array $record): array {
    $payload = [
      'actor_id' => $record['actor_id'],
      'version' => $record['version'],
      'actor_type' => $record['actor_type'],
      'display_name' => $record['display_name'],
      'state_data' => $record['state_data'],
      'source_module' => $record['source_module'],
    ];
    if (is_array($record['metadata'])) {
      $payload['metadata'] = $record['metadata'];
    }

    return $payload;
  }

  /**
   * Validates a payload against its family schema.
   *
   * @return array<int, array{code: string, pointer: string, schema_pointer: string, message: string}>
   *   Per-pointer findings. Empty means valid.
   */
  public function validateDefinition(string $family, array $payload): array {
    $findings = $this->validator->validate($this->schemaForFamily($family), $payload);
    if ($findings === [] && $family === 'obstacle' && isset($payload['footprint'])) {
      if (count($payload['footprint']) > 1
        && (($payload['movable'] ?? NULL) !== FALSE || ($payload['movement']['blocks_movement'] ?? NULL) !== TRUE)) {
        $findings[] = [
          'code' => 'footprint_requires_fixed_blocking',
          'pointer' => '/footprint',
          'schema_pointer' => '#/properties/footprint',
          'message' => 'Multi-hex obstacles must be fixed and block movement.',
        ];
      }
      $coordinates = [];
      foreach ($payload['footprint'] as $hex) {
        $coordinates[$hex['q'] . ':' . $hex['r']] = $hex;
      }
      if (count($coordinates) !== count($payload['footprint'])) {
        $findings[] = [
          'code' => 'footprint_duplicate',
          'pointer' => '/footprint',
          'schema_pointer' => '#/properties/footprint',
          'message' => 'Footprint coordinates must be unique.',
        ];
      }
      if (!isset($coordinates['0:0'])) {
        $findings[] = [
          'code' => 'footprint_anchor_missing',
          'pointer' => '/footprint',
          'schema_pointer' => '#/properties/footprint',
          'message' => 'The footprint must contain its anchor offset (0,0).',
        ];
      }
      else {
        $visited = ['0:0' => TRUE];
        $queue = [$coordinates['0:0']];
        for ($i = 0; $i < count($queue); $i++) {
          for ($edge = 0; $edge < 6; $edge++) {
            $next = \Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer::neighbor($queue[$i], $edge);
            $key = $next['q'] . ':' . $next['r'];
            if (isset($coordinates[$key]) && !isset($visited[$key])) {
              $visited[$key] = TRUE;
              $queue[] = $next;
            }
          }
        }
        if (count($visited) !== count($coordinates)) {
          $findings[] = [
            'code' => 'footprint_disconnected',
            'pointer' => '/footprint',
            'schema_pointer' => '#/properties/footprint',
            'message' => 'The footprint must form one connected shape.',
          ];
        }
      }
    }
    return $findings;
  }

  /**
   * Resolves the one authoritative portrait link target for an actor.
   *
   * @return array{string,string,string,string}
   */
  public function actorPortraitTarget(string $actor_id): array {
    $record = $this->actorRecords($actor_id)[0] ?? NULL;
    if ($record === NULL) {
      throw new \OutOfBoundsException('definition_missing:actor:' . $actor_id);
    }
    if (($record['source_table'] ?? NULL) === ActorDefinitionMirror::SOURCE_TABLE) {
      $row = $this->actorLibrary()->libraryRow($actor_id);
      if ($row !== NULL) {
        return ['dc_campaign_characters', (string) $row['id'], 'portrait', 'original'];
      }
    }
    return ['dc_canonical_actors', $actor_id, 'portrait', 'original'];
  }

  /**
   * Resolves the exact current canonical payload frozen into a publication.
   *
   * @return array<string, mixed>
   */
  public function placementSnapshot(string $family, string $definition_id): array {
    if ($definition_id === '' || trim($definition_id) !== $definition_id) {
      throw new \InvalidArgumentException('definition_snapshot_identity_invalid:' . $family . ':' . $definition_id);
    }
    $this->assertFamily($family);
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_definition_quarantine')) {
      throw new \LogicException('definition_quarantine_storage_unavailable:' . $family . ':' . $definition_id);
    }
    if ($this->isQuarantined($family, $definition_id)) {
      throw new \OutOfBoundsException('definition_quarantined:' . $family . ':' . $definition_id);
    }
    $entry = $this->loadCanonicalEntryInternal($family, $definition_id, TRUE);
    return $this->snapshotEntry($family, $definition_id, $entry);
  }

  /**
   * Captures a candidate item placement snapshot, not publication evidence.
   */
  public function describeStorylineItemDefinition(string $item_id): array {
    $snapshot = $this->placementSnapshot('item', $item_id);
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', self::encodeStorylineDefinitionSnapshot($snapshot)),
    ];
  }

  /**
   * Captures a candidate actor placement snapshot, not publication evidence.
   */
  public function describeStorylineActorDefinition(string $actor_id): array {
    $snapshot = $this->placementSnapshot('actor', $actor_id);
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', self::encodeStorylineDefinitionSnapshot($snapshot)),
    ];
  }

  /**
   * Records an unchanged library NPC placement snapshot.
   */
  public function recordCurrentStorylineActorDefinition(string $actor_id, string $expected_hash): array {
    self::assertStorylineActorDefinitionReference($actor_id, $expected_hash);
    if (!$this->database->schema()->tableExists('dc_canonical_actor_definition_versions')) {
      throw new \LogicException('storyline_actor_definition_history_unavailable');
    }
    $transaction = $this->database->startTransaction();
    try {
      $source = $this->loadStorylineActorDefinitionRow($actor_id);
      $pin = $this->describeStorylineActorDefinition($actor_id);
      $this->assertActorSnapshotMatchesSource($actor_id, $pin['snapshot'], $source);
      if (!hash_equals($expected_hash, $pin['snapshot_hash'])) {
        throw new \DomainException('storyline_actor_definition_revision_conflict:' . $actor_id);
      }
      $encoded = self::encodeStorylineDefinitionSnapshot($pin['snapshot']);
      $existing = $this->database->select('dc_canonical_actor_definition_versions', 's')->fields('s')
        ->condition('snapshot_hash', $expected_hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if ($existing === []) {
        $this->database->insert('dc_canonical_actor_definition_versions')->fields([
          'snapshot_hash' => $expected_hash,
          'actor_id' => $actor_id,
          'snapshot_data' => $encoded,
          'captured_at' => time(),
        ])->execute();
      }
      $saved = $this->describeRecordedStorylineActorDefinition($actor_id, $expected_hash);
      $current_source = $this->loadStorylineActorDefinitionRow($actor_id);
      $current = $this->describeStorylineActorDefinition($actor_id);
      if ($saved !== $pin || $current !== $pin || $current_source !== $source
        || ($existing !== [] && (count($existing) !== 1 || ($existing[0]['snapshot_data'] ?? NULL) !== $encoded))) {
        throw new \UnexpectedValueException('storyline_actor_definition_history_integrity_invalid:' . $actor_id . ':' . $expected_hash);
      }
      return $pin;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Loads recorded actor placement history without asserting publication.
   */
  public function describeRecordedStorylineActorDefinition(string $actor_id, string $hash): array {
    self::assertStorylineActorDefinitionReference($actor_id, $hash);
    return $this->loadRecordedStorylineDefinition('actor', $actor_id, $hash);
  }

  /**
   * Requires an exact actor identity and snapshot hash.
   */
  private static function assertStorylineActorDefinitionReference(string $actor_id, string $hash): void {
    if ($actor_id === '' || trim($actor_id) !== $actor_id || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
      throw new \InvalidArgumentException('storyline_actor_definition_reference_invalid');
    }
  }

  /**
   * Locks and identifies the canonical library row for an NPC definition.
   */
  private function loadStorylineActorDefinitionRow(string $actor_id): array {
    $rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'instance_id', 'type', 'status', 'lifecycle_state', 'name', 'character_data'])
      ->condition('campaign_id', 0)->condition('instance_id', $actor_id)
      ->range(0, 2)->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || ($rows[0]['instance_id'] ?? NULL) !== $actor_id
      || (int) ($rows[0]['id'] ?? 0) <= 0 || (int) ($rows[0]['status'] ?? 0) === 2
      || ($rows[0]['type'] ?? NULL) !== 'npc' || ($rows[0]['lifecycle_state'] ?? NULL) !== 'canonical_template') {
      throw new \UnexpectedValueException('storyline_actor_definition_source_invalid:' . $actor_id);
    }
    return $rows[0];
  }

  /**
   * Records an unchanged current item placement snapshot.
   *
   * V1 snapshots do not preserve every JSON shape; registry source history
   * must be retained separately. This does not attest publication.
   */
  public function recordCurrentStorylineItemDefinition(string $item_id, string $expected_hash): array {
    self::assertStorylineItemDefinitionReference($item_id, $expected_hash);
    if (!$this->database->schema()->tableExists('dc_canonical_item_definition_versions')) {
      throw new \LogicException('storyline_item_definition_history_unavailable');
    }
    $transaction = $this->database->startTransaction();
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['content_id', 'content_type'])
        ->condition('content_type', 'item')->condition('content_id', $item_id)
        ->range(0, 2)->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) !== 1 || ($rows[0]['content_id'] ?? NULL) !== $item_id || ($rows[0]['content_type'] ?? NULL) !== 'item') {
        throw new \UnexpectedValueException('storyline_item_definition_source_invalid:' . $item_id);
      }
      $pin = $this->describeStorylineItemDefinition($item_id);
      if (!hash_equals($expected_hash, $pin['snapshot_hash'])) {
        throw new \DomainException('storyline_item_definition_revision_conflict:' . $item_id);
      }
      $encoded = self::encodeStorylineDefinitionSnapshot($pin['snapshot']);
      $existing = $this->database->select('dc_canonical_item_definition_versions', 's')->fields('s')
        ->condition('snapshot_hash', $expected_hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if ($existing === []) {
        $this->database->insert('dc_canonical_item_definition_versions')->fields([
          'snapshot_hash' => $expected_hash,
          'item_id' => $item_id,
          'snapshot_data' => $encoded,
          'captured_at' => time(),
        ])->execute();
      }
      $saved = $this->describeRecordedStorylineItemDefinition($item_id, $expected_hash);
      $current = $this->describeStorylineItemDefinition($item_id);
      if ($saved !== $pin || $current !== $pin
        || ($existing !== [] && (count($existing) !== 1 || ($existing[0]['snapshot_data'] ?? NULL) !== $encoded))) {
        throw new \UnexpectedValueException('storyline_item_definition_history_integrity_invalid:' . $item_id . ':' . $expected_hash);
      }
      return $pin;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Loads recorded item placement history without asserting publication.
   */
  public function describeRecordedStorylineItemDefinition(string $item_id, string $hash): array {
    self::assertStorylineItemDefinitionReference($item_id, $hash);
    return $this->loadRecordedStorylineDefinition('item', $item_id, $hash);
  }

  /**
   * Validates stored placement history using its canonical definition family.
   */
  private function loadRecordedStorylineDefinition(string $family, string $id, string $hash): array {
    $table = 'dc_canonical_' . $family . '_definition_versions';
    $id_field = $family . '_id';
    $error = 'storyline_' . $family . '_definition_history_';
    if (!$this->database->schema()->tableExists($table)) {
      throw new \LogicException($error . 'unavailable');
    }
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_definition_quarantine')) {
      throw new \LogicException('definition_quarantine_storage_unavailable:' . $family . ':' . $id);
    }
    if ($this->isQuarantined($family, $id)) {
      throw new \OutOfBoundsException('definition_quarantined:' . $family . ':' . $id);
    }
    $rows = $this->database->select($table, 's')->fields('s')
      ->condition('snapshot_hash', $hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException($error . 'missing:' . $id . ':' . $hash);
    }
    $row = $rows[0];
    $created = $row['captured_at'] ?? NULL;
    if (count($rows) !== 1 || ($row['snapshot_hash'] ?? NULL) !== $hash || ($row[$id_field] ?? NULL) !== $id
      || !is_string($row['snapshot_data'] ?? NULL)
      || (!is_int($created) && (!is_string($created) || preg_match('/^[1-9][0-9]*$/D', $created) !== 1
        || (string) (int) $created !== $created))
      || (int) $created <= 0 || !hash_equals($hash, hash('sha256', $row['snapshot_data']))) {
      throw new \UnexpectedValueException($error . 'invalid:' . $id . ':' . $hash);
    }
    try {
      $snapshot = json_decode($row['snapshot_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException($error . 'invalid:' . $id . ':' . $hash, 0, $exception);
    }
    $version = is_array($snapshot) ? ($snapshot['definition_version'] ?? NULL) : NULL;
    if (!is_string($version) || $version === '' || !self::placementSnapshotMatches($snapshot, $family, $id, $version)
      || self::encodeStorylineDefinitionSnapshot($snapshot) !== $row['snapshot_data']) {
      throw new \UnexpectedValueException($error . 'invalid:' . $id . ':' . $hash);
    }
    return ['snapshot' => $snapshot, 'snapshot_hash' => $hash];
  }

  /**
   * Requires an exact item identity and SHA-256 reference.
   */
  private static function assertStorylineItemDefinitionReference(string $item_id, string $hash): void {
    if ($item_id === '' || trim($item_id) !== $item_id || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
      throw new \InvalidArgumentException('storyline_item_definition_reference_invalid');
    }
  }

  /**
   * Preserves numeric types in the recorded snapshot encoding.
   */
  private static function encodeStorylineDefinitionSnapshot(array $snapshot): string {
    return json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
  }

  /**
   * Decodes the object payload of a registry source selected for capture.
   */
  public static function decodeSnapshotRegistryPayload(string $family, string $definition_id, string $encoded): array {
    try {
      $object = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
      $data = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('definition_snapshot_source_invalid:' . $family . ':' . $definition_id, 0, $exception);
    }
    if (!$object instanceof \stdClass || !is_array($data)) {
      throw new \UnexpectedValueException('definition_snapshot_source_invalid:' . $family . ':' . $definition_id);
    }
    return $data;
  }

  /**
   * Requires a runtime actor source and definition snapshot to agree.
   *
   * The caller must first verify the source pin through the realization
   * authority. This comparison is not publication attestation.
   */
  public function assertActorSnapshotMatchesSource(string $definition_id, array $snapshot, array $source): void {
    if (!is_string($source['name'] ?? NULL) || !is_string($source['character_data'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_actor_definition_source_invalid:' . $definition_id);
    }
    $record = $this->actorLibrary()->definitionRecordFromRow([
      'instance_id' => $definition_id,
      'name' => $source['name'],
      'type' => 'npc',
      'character_data' => $source['character_data'],
      'changed' => 0,
    ]);
    $entry = [
      'definition_id' => $record['actor_id'],
      'name' => $record['display_name'],
      'category' => $record['actor_type'],
      'version' => $record['version'],
      'schema_data' => $record['state_data'],
      'source_module' => $record['source_module'],
      'metadata' => $record['metadata'],
      'source_table' => $record['source_table'],
    ];
    if ($snapshot !== $this->snapshotEntry(self::ACTOR_FAMILY, $definition_id, $entry)) {
      throw new \UnexpectedValueException('storyline_actor_definition_source_conflict:' . $definition_id);
    }
  }

  /**
   * Builds a placement snapshot from one canonical definition entry.
   */
  private function snapshotEntry(string $family, string $definition_id, array $entry): array {
    $version = $this->normalizeSemanticVersion((string) $entry['version']);
    $payload = $family === self::ACTOR_FAMILY
      ? $this->actorPayload([
        'actor_id' => $entry['definition_id'],
        'version' => $entry['version'],
        'actor_type' => $entry['category'],
        'display_name' => $entry['name'],
        'state_data' => $entry['schema_data'],
        'source_module' => $entry['source_module'],
        'metadata' => $entry['metadata'],
      ])
      : $entry['schema_data'];
    $canonical = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => $family,
      'definition_id' => $definition_id,
      'definition_version' => $version,
      'payload' => $payload,
      'placeable' => $this->normalizeDefinition(
        $family,
        (string) $entry['definition_id'],
        $version,
        (string) $entry['name'],
        (string) $entry['category'],
        $entry['schema_data'],
        (string) $entry['source_table'],
      ),
    ];
    $canonical['payload_hash'] = hash('sha256', $this->encode($canonical['payload']));
    return $canonical;
  }

  public static function placementSnapshotMatches(array $snapshot, string $family, string $definition_id, string $version): bool {
    $payload = is_array($snapshot['payload'] ?? NULL) ? $snapshot['payload'] : NULL;
    if ($payload === NULL
      || !is_array($snapshot['placeable'] ?? NULL)
      || ($snapshot['schema_version'] ?? NULL) !== 'placeable-object-snapshot-v1'
      || ($snapshot['family'] ?? NULL) !== $family
      || ($snapshot['definition_id'] ?? NULL) !== $definition_id
      || ($snapshot['definition_version'] ?? NULL) !== $version
      || ($snapshot['placeable']['schema_version'] ?? NULL) !== 'placeable-object-v1'
      || ($snapshot['placeable']['family'] ?? NULL) !== $family
      || ($snapshot['placeable']['definition_id'] ?? NULL) !== $definition_id
      || ($snapshot['placeable']['definition_version'] ?? NULL) !== $version) {
      return FALSE;
    }
    return hash_equals(
      (string) ($snapshot['payload_hash'] ?? ''),
      hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
    );
  }

  /**
   * Returns non-blocking image warnings for a complete definition payload.
   *
   * @return array<int, array<string, mixed>>
   */
  public function imageValidationWarnings(string $family, array $payload): array {
    if ($this->imageValidation === NULL) {
      return [];
    }
    $definition_id = trim((string) ($payload[$this->idProperty($family)] ?? ''));
    return $definition_id === ''
      ? []
      : $this->imageValidation->warnings($family, $definition_id, $payload);
  }

  /**
   * Removes only redundant registry IDs from the validated item snapshots.
   *
   * @param array<string, string> $expected_hashes
   *   Canonical item IDs keyed to their validated payload hashes.
   */
  public function repairRedundantItemContentIds(array $expected_hashes): array {
    $transaction = $this->database->startTransaction();
    $receipts = [];
    try {
      ksort($expected_hashes, SORT_STRING);
      foreach ($expected_hashes as $id => $expected_hash) {
        $id = (string) $id;
        $row = $this->database->select('dungeoncrawler_content_registry', 'r')
          ->fields('r', ['schema_data', 'version'])
          ->condition('content_type', $this->registryContentType('item'))
          ->condition('content_id', $id)
          ->forUpdate()->execute()->fetchAssoc();
        if (!$row) {
          throw new \DomainException('Canonical item no longer exists: ' . $id);
        }
        $payload = json_decode($row['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
        if (!hash_equals($expected_hash, hash('sha256', serialize($payload)))) {
          throw new \DomainException('Canonical item changed since validation: ' . $id);
        }
        if (($payload['content_id'] ?? NULL) !== $id || ($payload['item_id'] ?? NULL) !== $id) {
          throw new \DomainException('Canonical item IDs disagree; no field was removed: ' . $id);
        }
        unset($payload['content_id']);
        $receipts[] = $this->saveDefinition('item', $id, $payload, $row['version']);
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $receipts;
  }

  /**
   * Whether an actor definition is a creature.
   *
   * A creature is an actor definition whose `state_data.class` is exactly
   * `creature`. This is the only place that rule is evaluated.
   *
   * @throws \OutOfBoundsException
   *   `definition_missing:actor:<id>` when no such actor definition exists.
   */
  public function isCreature(string $actor_id): bool {
    $record = $this->actorRecords($actor_id)[0] ?? NULL;
    if ($record === NULL) {
      throw new \OutOfBoundsException('definition_missing:actor:' . $actor_id);
    }

    return ($record['state_data']['class'] ?? NULL) === self::CREATURE_CLASS;
  }

  /**
   * Binds a native library sheet as its actor definition, without copying it.
   */
  public function attachCharacterSheet(string $actor_id, int $character_id, string $role, array $provenance): array {
    $transaction = $this->database->startTransaction();
    try {
      $receipt = $this->actorLibrary()->attachCharacterSheet($actor_id, $character_id, $role, $provenance, \Drupal::currentUser());
      $errors = $this->validateDefinition('actor', $this->definitionPayload('actor', $actor_id));
      if ($errors !== []) {
        throw new \RuntimeException('storyline_actor_sheet_definition_invalid:' . $actor_id . ':' . json_encode($errors, JSON_THROW_ON_ERROR));
      }
      return $receipt;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Published room versions whose placements pin this definition.
   *
   * @return array<int, array{room_id: string, version_id: string, version: string, pinned_definition_version: string, placement_count: int}>
   */
  public function publishedRoomsReferencing(string $family, string $definition_id): array {
    $this->assertFamily($family);
    $definition_id = trim($definition_id);
    if ($definition_id === '') {
      throw new \InvalidArgumentException('definition_id_required');
    }
    $rows = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['room_id', 'version_id', 'version', 'room_payload'])
      ->condition('room_payload', '%' . $this->database->escapeLike('"definition_id":"' . $definition_id . '"') . '%', 'LIKE')
      ->orderBy('room_id')
      ->orderBy('version')
      ->execute();

    $affected = [];
    foreach ($rows as $row) {
      $payload = json_decode((string) $row->room_payload, TRUE);
      $pinned = [];
      foreach ((array) ($payload['placements'] ?? []) as $placement) {
        $ref = $placement['definition_ref'] ?? [];
        if (($ref['family'] ?? NULL) === $family && ($ref['definition_id'] ?? NULL) === $definition_id) {
          $pinned[] = (string) ($ref['version'] ?? '');
        }
      }
      if ($pinned === []) {
        continue;
      }
      $affected[] = [
        'room_id' => (string) $row->room_id,
        'version_id' => (string) $row->version_id,
        'version' => (string) $row->version,
        'pinned_definition_version' => implode(',', array_unique($pinned)),
        'placement_count' => count($pinned),
      ];
    }

    return $affected;
  }

  /**
   * Validates and writes a definition.
   *
   * Rules (19-definition-editor-spec.md "Versioning"):
   *  - the payload must validate against the family schema;
   *  - identity is immutable: the payload id property must equal
   *    $definition_id for an existing row; a NULL $definition_id is an
   *    explicit create that takes its id from the payload and fails if the
   *    id already exists;
   *  - $expected_version, when given, must match the stored version or the
   *    save is rejected as a concurrent edit;
   *  - semantic-versioned actor and item edits advance the patch version;
   *    other definitions do so when referenced by a published room.
   *    Referencing rooms are reported so the author sees the blast radius.
   *
   * @return array{family: string, definition_id: string, created: bool, previous_version: ?string, version: string, affected_rooms: array}
   *
   * @throws DefinitionValidationException
   * @throws \InvalidArgumentException
   *   `definition_id_required`, `definition_id_mismatch`, `definition_exists`
   * @throws \OutOfBoundsException
   *   `definition_not_found`
   * @throws \RuntimeException
   *   `definition_version_conflict`
   */
  public function saveDefinition(string $family, ?string $definition_id, array $payload, ?string $expected_version = NULL): array {
    $this->assertFamily($family);
    $findings = $this->validateDefinition($family, $payload);
    if ($findings !== []) {
      throw new DefinitionValidationException($findings);
    }

    $id_property = $this->idProperty($family);
    $payload_id = trim((string) ($payload[$id_property] ?? ''));
    if ($payload_id === '') {
      throw new \InvalidArgumentException('definition_id_required');
    }
    $create_request = $definition_id === NULL;
    $definition_id = $create_request ? $payload_id : trim($definition_id);
    if ($definition_id !== $payload_id) {
      throw new \InvalidArgumentException('definition_id_mismatch');
    }
    $name = trim((string) ($payload[$this->nameProperty($family)] ?? ''));
    if ($name === '') {
      throw new \InvalidArgumentException('name_required');
    }

    $current = $this->currentVersion($family, $definition_id);
    $creating = $current === NULL;
    // A NULL $definition_id is an explicit create; it never silently updates.
    if ($create_request && !$creating) {
      throw new \InvalidArgumentException('definition_exists');
    }
    if (!$create_request && $creating) {
      throw new \OutOfBoundsException('definition_not_found');
    }
    if ($expected_version !== NULL) {
      if ($this->normalizeSemanticVersion($expected_version) !== $this->normalizeSemanticVersion($current)) {
        throw new \RuntimeException('definition_version_conflict');
      }
    }

    $affected_rooms = $creating ? [] : $this->publishedRoomsReferencing($family, $definition_id);
    if ($creating) {
      $version = $family === self::ACTOR_FAMILY
        ? $this->normalizeSemanticVersion($payload['version'] ?? '')
        : '1.0.0';
    }
    elseif (self::advancesVersionOnEdit($family, $current, $affected_rooms)) {
      $version = $this->incrementPatch($this->normalizeSemanticVersion($current));
    }
    else {
      $version = $this->normalizeSemanticVersion($current);
    }

    $now = time();
    if ($family === self::ACTOR_FAMILY) {
      // The bumped version is written back into the payload so the stored
      // row and the schema-shaped payload cannot disagree.
      $payload['version'] = $version;
      $library = in_array($payload['actor_type'], self::LIBRARY_ACTOR_TYPES, TRUE);
      if (!$creating && $library !== ($this->actorRecords($definition_id)[0]['source_table'] === ActorDefinitionMirror::SOURCE_TABLE)) {
        throw new \InvalidArgumentException('definition_actor_type_change_unsupported');
      }
      if ($library) {
        // One name: the row name is display_name, and state_data repeats it.
        $payload['state_data']['name'] = $name;
        // The library actor row is the definition. A definition the actor
        // contract cannot represent fails here.
        $this->actorLibrary()->mirror($definition_id, $payload, \Drupal::currentUser());
      }
      else {
        $fields = [
          'version' => $version,
          'actor_type' => (string) $payload['actor_type'],
          'display_name' => $name,
          'source_module' => isset($payload['source_module']) ? (string) $payload['source_module'] : NULL,
          'metadata' => isset($payload['metadata']) ? $this->encode($payload['metadata']) : NULL,
          'state_data' => $this->encode($payload['state_data']),
          'updated_at' => $now,
        ];
        if ($creating) {
          $this->database->insert('dc_canonical_actors')
            ->fields($fields + ['actor_id' => $definition_id, 'created_at' => $now])
            ->execute();
        }
        else {
          $this->database->update('dc_canonical_actors')
            ->fields($fields)
            ->condition('actor_id', $definition_id)
            ->execute();
        }
      }
    }
    else {
      // The registry keeps denormalized level/rarity/tags columns for the
      // catalog controllers; they are derived from the payload, never edited.
      $tags = $payload['tags'] ?? $payload['traits'] ?? NULL;
      $fields = [
        'name' => $name,
        'version' => $version,
        'level' => isset($payload['level']) && is_int($payload['level']) ? $payload['level'] : NULL,
        'rarity' => isset($payload['rarity']) && is_string($payload['rarity']) ? $payload['rarity'] : NULL,
        'tags' => is_array($tags) ? $this->encode(array_values($tags)) : NULL,
        'schema_data' => $this->encode($payload),
        'updated' => $now,
      ];
      $write = function () use ($family, $definition_id, $creating, $current, $fields, $now) {
        if ($family === 'item' && $this->currentVersion($family, $definition_id) !== $current) {
          throw new \RuntimeException('definition_version_conflict');
        }
        if ($creating) {
          return $this->database->insert('dungeoncrawler_content_registry')
            ->fields($fields + [
              'content_type' => $this->registryContentType($family),
              'content_id' => $definition_id,
              'source_file' => 'definition_editor',
              'created' => $now,
            ])
            ->execute();
        }
        else {
          return $this->database->update('dungeoncrawler_content_registry')
            ->fields($fields)
            ->condition('content_type', $this->registryContentType($family))
            ->condition('content_id', $definition_id)
            ->execute();
        }
      };
      if ($family === 'item') {
        (new CanonicalItemVersionStorage($this->database))->writeCurrent($definition_id, $write);
      }
      else {
        $write();
      }
    }

    return [
      'family' => $family,
      'definition_id' => $definition_id,
      'created' => $creating,
      'previous_version' => $current,
      'version' => $version,
      'affected_rooms' => $affected_rooms,
    ];
  }

  /**
   * Stored version string for a definition, or NULL when absent.
   */
  public function currentVersion(string $family, string $definition_id): ?string {
    $this->assertFamily($family);
    if ($family === self::ACTOR_FAMILY) {
      return $this->actorRecords($definition_id)[0]['version'] ?? NULL;
    }
    $version = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['version'])
      ->condition('content_type', $this->registryContentType($family))
      ->condition('content_id', $definition_id)
      ->execute()
      ->fetchField();

    return $version === FALSE ? NULL : (string) $version;
  }

  /**
   * Actor definition id => version, for every actor definition.
   *
   * @return array<string, string>
   *   Version by definition id.
   */
  public function actorDefinitionVersions(): array {
    return array_column($this->actorRecords(), 'version', 'actor_id');
  }

  /**
   * The actor library, which stores pc/npc definitions as actor rows.
   *
   * Resolved on use: the actor services depend on this one.
   */
  private function actorLibrary(): ActorDefinitionMirror {
    return \Drupal::service('dungeoncrawler_content.actor_definition_mirror');
  }

  /**
   * Stored actor definitions, from whichever store is their one home.
   *
   * @return array<int, array{actor_id: string, version: string, display_name: string, actor_type: string, source_module: ?string, metadata: ?array, state_data: array, updated_at: int, source_table: string}>
   *   Definition records.
   *
   */
  private function actorRecords(?string $definition_id = NULL, string $search = ''): array {
    $records = $this->actorLibrary()->definitionRecords($definition_id, $search);
    $other = $this->database->select('dc_canonical_actors', 'a')
      ->fields('a', ['actor_id', 'version', 'display_name', 'actor_type', 'source_module', 'metadata', 'state_data', 'updated_at'])
      ->condition('actor_type', self::LIBRARY_ACTOR_TYPES, 'NOT IN');
    if ($definition_id !== NULL) {
      $other->condition('actor_id', $definition_id);
    }
    if ($search !== '') {
      $like = '%' . $this->database->escapeLike($search) . '%';
      $other->condition($other->orConditionGroup()->condition('display_name', $like, 'LIKE')->condition('actor_id', $like, 'LIKE'));
    }
    foreach ($other->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      $records[] = [
        'actor_id' => (string) $row['actor_id'],
        'version' => (string) $row['version'],
        'display_name' => (string) $row['display_name'],
        'actor_type' => (string) $row['actor_type'],
        'source_module' => $row['source_module'],
        'metadata' => json_decode((string) ($row['metadata'] ?? ''), TRUE) ?: NULL,
        'state_data' => json_decode((string) $row['state_data'], TRUE) ?: [],
        'updated_at' => (int) $row['updated_at'],
        'source_table' => 'dc_canonical_actors',
      ];
    }

    return $records;
  }

  /**
   * Increments the patch component of a semantic version.
   */
  public function incrementPatch(string $version): string {
    if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $m)) {
      throw new \InvalidArgumentException('definition_version_invalid');
    }

    return $m[1] . '.' . $m[2] . '.' . ((int) $m[3] + 1);
  }

  /**
   * Whether an edit creates a new canonical version.
   */
  public static function advancesVersionOnEdit(string $family, string $current_version, array $affected_rooms): bool {
    return $affected_rooms !== [] || (in_array($family, [self::ACTOR_FAMILY, 'item'], TRUE)
      && preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $current_version) === 1);
  }

  /**
   * Returns the supported family list.
   */
  public function families(): array {
    return self::FAMILIES;
  }

  /**
   * Maps a family to its registry content_type.
   *
   * 'obstacle' is stored as 'obstacle_object'. This mapping is load bearing
   * and is the reason this lives in one place.
   */
  public function registryContentType(string $family): string {
    $this->assertFamily($family);

    return $family === 'obstacle' ? 'obstacle_object' : $family;
  }

  /**
   * Returns the storage table backing a family.
   */
  public function sourceTable(string $family): string {
    $this->assertFamily($family);

    return $family === self::ACTOR_FAMILY
      ? ActorDefinitionMirror::SOURCE_TABLE . ', dc_canonical_actors'
      : 'dungeoncrawler_content_registry';
  }

  /**
   * Returns a paginated, normalized placeable catalog.
   */
  public function catalog(?string $family, string $search, int $limit, int $offset): array {
    if ($family !== NULL) {
      $this->assertFamily($family);
    }
    $limit = max(1, min(250, $limit));
    $offset = max(0, $offset);
    $families = $family ? [$family] : self::FAMILIES;
    $definitions = [];

    foreach ($families as $current_family) {
      if ($current_family === self::ACTOR_FAMILY) {
        foreach ($this->actorRecords(NULL, $search) as $record) {
          $definitions[] = $this->normalizeDefinition(
            self::ACTOR_FAMILY,
            $record['actor_id'],
            $record['version'],
            $record['display_name'],
            $record['actor_type'],
            $record['state_data'],
            $record['source_table']
          );
        }
        continue;
      }

      $query = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['content_id', 'name', 'version', 'schema_data']);
      $query->condition('content_type', $this->registryContentType($current_family));
      if ($search !== '') {
        $or = $query->orConditionGroup()
          ->condition('name', '%' . $this->database->escapeLike($search) . '%', 'LIKE')
          ->condition('content_id', '%' . $this->database->escapeLike($search) . '%', 'LIKE');
        $query->condition($or);
      }
      foreach ($query->execute()->fetchAll() as $row) {
        $data = json_decode((string) $row->schema_data, TRUE) ?: [];
        $category = $data['category'] ?? $data[$current_family . '_type'] ?? $data['type'] ?? $current_family;
        $definitions[] = $this->normalizeDefinition(
          $current_family,
          $row->content_id,
          $row->version ?: ($data['schema_version'] ?? '1.0.0'),
          $row->name,
          (string) $category,
          $data,
          'dungeoncrawler_content_registry'
        );
      }
    }

    $retired = $this->retiredDefinitionKeys();
    $definitions = array_values(array_filter($definitions, static fn(array $entry): bool =>
      !isset($retired[$entry['family'] . ':' . $entry['definition_id']])
    ));
    usort($definitions, static fn(array $a, array $b): int =>
      [$a['family'], strtolower($a['label']), $a['definition_id']]
      <=> [$b['family'], strtolower($b['label']), $b['definition_id']]
    );

    return [
      'definitions' => array_slice($definitions, $offset, $limit),
      'total' => count($definitions),
      'limit' => $limit,
      'offset' => $offset,
      'catalog_version' => $this->catalogVersion(),
      'families' => self::FAMILIES,
    ];
  }

  /**
   * Returns one fully-normalized catalog definition, or NULL if absent.
   */
  public function catalogEntry(string $family, string $definition_id): ?array {
    $this->assertFamily($family);
    $definition_id = trim($definition_id);
    if ($definition_id === '') {
      return NULL;
    }

    if ($family === self::ACTOR_FAMILY) {
      $record = $this->actorRecords($definition_id)[0] ?? NULL;
      if ($record === NULL) {
        return NULL;
      }

      return $this->normalizeDefinition(
        self::ACTOR_FAMILY,
        $record['actor_id'],
        $record['version'],
        $record['display_name'],
        $record['actor_type'],
        $record['state_data'],
        $record['source_table']
      );
    }

    $row = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['content_id', 'name', 'version', 'schema_data'])
      ->condition('content_type', $this->registryContentType($family))
      ->condition('content_id', $definition_id)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $data = json_decode((string) $row['schema_data'], TRUE) ?: [];
    $category = $data['category'] ?? $data[$family . '_type'] ?? $data['type'] ?? $family;

    return $this->normalizeDefinition(
      $family,
      $row['content_id'],
      $row['version'] ?: ($data['schema_version'] ?? '1.0.0'),
      $row['name'],
      (string) $category,
      $data,
      'dungeoncrawler_content_registry'
    );
  }

  /**
   * List schema-valid published canonical definitions for runtime selection.
   *
   * The definition registry/current actor tables are the published canonical
   * library for definitions; invalid legacy registry rows are not eligible
   * runtime source content.
   *
   * @param array<string,mixed> $criteria
   *   Supported keys: level_min, level_max, tags_any, rarity, limit. The actor
   *   family requires `class` (exact `state_data.class`); no other family
   *   accepts it.
   *
   * @return array<int,array<string,mixed>>
   *   Rows with definition_id, version, label, level, rarity, tags, payload.
   */
  public function publishedDefinitions(string $family, array $criteria = []): array {
    $this->assertFamily($family);
    $limit = max(1, min(250, (int) ($criteria['limit'] ?? 100)));
    if ($family === self::ACTOR_FAMILY) {
      return $this->publishedActorDefinitions($criteria, $limit);
    }
    if (array_key_exists('class', $criteria)) {
      throw new \InvalidArgumentException('published_definition_criteria_unsupported:class');
    }

    $scan_limit = max($limit * 20, 5000);
    $query = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['content_id', 'name', 'version', 'level', 'rarity', 'tags', 'schema_data'])
      ->condition('content_type', $this->registryContentType($family))
      ->range(0, $scan_limit);
    if (isset($criteria['level_min']) && is_numeric($criteria['level_min'])) {
      $query->condition('level', (int) $criteria['level_min'], '>=');
    }
    if (isset($criteria['level_max']) && is_numeric($criteria['level_max'])) {
      $query->condition('level', (int) $criteria['level_max'], '<=');
    }
    if (isset($criteria['rarity']) && is_string($criteria['rarity']) && $criteria['rarity'] !== '') {
      $query->condition('rarity', $criteria['rarity']);
    }
    $query->orderBy('level', 'ASC')
      ->orderBy('name', 'ASC')
      ->orderBy('content_id', 'ASC');

    $tags_any = array_values(array_filter(array_map(
      static fn($tag): string => strtolower(trim((string) $tag)),
      (array) ($criteria['tags_any'] ?? [])
    ), static fn(string $tag): bool => $tag !== ''));
    $definitions = [];
    $retired = $this->retiredDefinitionKeys();
    foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      if (isset($retired[$family . ':' . $row['content_id']])) {
        continue;
      }
      $payload = json_decode((string) ($row['schema_data'] ?? ''), TRUE);
      if (!is_array($payload) || $this->validateDefinition($family, $payload) !== []) {
        continue;
      }
      $tags = is_array($payload['tags'] ?? NULL)
        ? array_values(array_map('strval', $payload['tags']))
        : (json_decode((string) ($row['tags'] ?? '[]'), TRUE) ?: []);
      $normalized_tags = array_values(array_unique(array_filter(array_map(
        static fn($tag): string => strtolower(trim((string) $tag)),
        $tags
      ), static fn(string $tag): bool => $tag !== '')));
      if ($tags_any !== [] && array_intersect($tags_any, $normalized_tags) === []) {
        continue;
      }
      $definitions[] = [
        'family' => $family,
        'definition_id' => (string) $row['content_id'],
        'version' => $this->normalizeSemanticVersion($row['version'] ?: ($payload['schema_version'] ?? '1.0.0')),
        'label' => (string) ($row['name'] ?: ($payload[$this->nameProperty($family)] ?? $row['content_id'])),
        'level' => isset($payload['level']) && is_int($payload['level']) ? $payload['level'] : (int) ($row['level'] ?? 0),
        'rarity' => (string) ($payload['rarity'] ?? $row['rarity'] ?? ''),
        'tags' => $normalized_tags,
        'payload' => $payload,
      ];
      if (count($definitions) >= $limit) {
        break;
      }
    }

    return $definitions;
  }

  /**
   * Schema-valid, active actor definitions of one class.
   *
   * An actor's tags are its traits and its spawn encounter themes.
   *
   * @return array<int,array<string,mixed>>
   *   Rows in the publishedDefinitions() shape, ordered by level, label, id.
   */
  private function publishedActorDefinitions(array $criteria, int $limit): array {
    $class = $criteria['class'] ?? NULL;
    if (!is_string($class) || $class === '') {
      throw new \InvalidArgumentException('published_definition_class_required');
    }
    $level_min = isset($criteria['level_min']) && is_numeric($criteria['level_min']) ? (int) $criteria['level_min'] : NULL;
    $level_max = isset($criteria['level_max']) && is_numeric($criteria['level_max']) ? (int) $criteria['level_max'] : NULL;
    $rarity = isset($criteria['rarity']) && is_string($criteria['rarity']) ? $criteria['rarity'] : '';
    $normalize_tags = static fn(array $tags): array => array_values(array_unique(array_filter(array_map(
      static fn($tag): string => strtolower(trim((string) $tag)),
      $tags
    ), static fn(string $tag): bool => $tag !== '')));
    $tags_any = $normalize_tags((array) ($criteria['tags_any'] ?? []));
    $retired = $this->retiredDefinitionKeys();

    $definitions = [];
    foreach ($this->actorRecords() as $record) {
      $state = $record['state_data'];
      if (($state['class'] ?? NULL) !== $class || isset($retired[self::ACTOR_FAMILY . ':' . $record['actor_id']])) {
        continue;
      }
      $payload = $this->actorPayload($record);
      if ($this->validateDefinition(self::ACTOR_FAMILY, $payload) !== []) {
        continue;
      }
      $level = $state['level'];
      if (($level_min !== NULL && $level < $level_min) || ($level_max !== NULL && $level > $level_max)) {
        continue;
      }
      $definition_rarity = (string) ($state['rarity'] ?? '');
      if ($rarity !== '' && $definition_rarity !== $rarity) {
        continue;
      }
      $tags = $normalize_tags(array_merge($state['traits'] ?? [], $state['spawn']['encounter_themes'] ?? []));
      if ($tags_any !== [] && array_intersect($tags_any, $tags) === []) {
        continue;
      }
      $definitions[] = [
        'family' => self::ACTOR_FAMILY,
        'definition_id' => $record['actor_id'],
        'version' => $this->normalizeSemanticVersion($record['version']),
        'label' => $record['display_name'],
        'level' => $level,
        'rarity' => $definition_rarity,
        'tags' => $tags,
        'payload' => $payload,
      ];
    }
    usort($definitions, static fn(array $a, array $b): int =>
      [$a['level'], $a['label'], $a['definition_id']] <=> [$b['level'], $b['label'], $b['definition_id']]
    );

    return array_slice($definitions, 0, $limit);
  }

  /**
   * Loads the raw editable record backing one catalog definition.
   *
   * Returns the full payload rather than the trimmed placeable-object-v1
   * projection, because editors need every attribute.
   */
  public function loadCanonicalEntry(string $family, string $definition_id): array {
    return $this->loadCanonicalEntryInternal($family, $definition_id, FALSE);
  }

  /**
   * Loads a definition, requiring one exact source when capturing a snapshot.
   */
  private function loadCanonicalEntryInternal(string $family, string $definition_id, bool $snapshot): array {
    $this->assertFamily($family);
    $definition_id = trim($definition_id);
    if ($definition_id === '') {
      throw new \InvalidArgumentException('definition_id_required');
    }

    if ($family === self::ACTOR_FAMILY) {
      $records = $this->actorRecords($definition_id);
      if ($snapshot && count($records) > 1) {
        throw new \UnexpectedValueException('definition_snapshot_source_ambiguous:' . $family . ':' . $definition_id);
      }
      $record = $records[0] ?? NULL;
      if ($record === NULL) {
        throw new \OutOfBoundsException('definition_not_found');
      }
      if ($snapshot && $record['actor_id'] !== $definition_id) {
        throw new \UnexpectedValueException('definition_snapshot_source_identity_mismatch:' . $family . ':' . $definition_id);
      }

      return [
        'family' => self::ACTOR_FAMILY,
        'definition_id' => $record['actor_id'],
        'name' => $record['display_name'],
        'category' => $record['actor_type'],
        'version' => $record['version'],
        'schema_data' => $record['state_data'],
        'source_module' => $record['source_module'],
        'metadata' => $record['metadata'],
        'source_table' => $record['source_table'],
      ];
    }

    $result = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['content_id', 'name', 'content_type', 'version', 'schema_data'])
      ->condition('content_type', $this->registryContentType($family))
      ->condition('content_id', $definition_id)
      ->execute();
    if ($snapshot) {
      $rows = $result->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) > 1) {
        throw new \UnexpectedValueException('definition_snapshot_source_ambiguous:' . $family . ':' . $definition_id);
      }
      $row = $rows[0] ?? NULL;
    }
    else {
      $row = $result->fetchAssoc();
    }
    if (!$row) {
      throw new \OutOfBoundsException('definition_not_found');
    }
    if ($snapshot && ($row['content_id'] !== $definition_id || $row['content_type'] !== $this->registryContentType($family))) {
      throw new \UnexpectedValueException('definition_snapshot_source_identity_mismatch:' . $family . ':' . $definition_id);
    }
    if ($snapshot) {
      $data = self::decodeSnapshotRegistryPayload($family, $definition_id, (string) $row['schema_data']);
    }
    else {
      $data = json_decode((string) $row['schema_data'], TRUE) ?: [];
    }

    return [
      'family' => $family,
      'definition_id' => $row['content_id'],
      'name' => (string) $row['name'],
      'category' => (string) ($data['category'] ?? $data[$family . '_type'] ?? $data['type'] ?? $family),
      'version' => (string) $row['version'],
      'schema_data' => $data,
      'source_table' => 'dungeoncrawler_content_registry',
    ];
  }

  /**
   * Whether a specific definition version exists.
   */
  public function definitionExists(string $family, string $definition_id, string $version): bool {
    if ($definition_id === '' || $version === '') {
      return FALSE;
    }
    $this->assertFamily($family);

    if ($family === self::ACTOR_FAMILY) {
      $versions = array_column($this->actorRecords($definition_id), 'version');
    }
    else {
      $versions = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['version'])
        ->condition('content_type', $this->registryContentType($family))
        ->condition('content_id', $definition_id)
        ->execute()
        ->fetchCol();
    }

    return in_array(
      $this->normalizeSemanticVersion($version),
      array_map([$this, 'normalizeSemanticVersion'], $versions),
      TRUE
    );
  }

  /**
   * A hash that changes whenever any definition changes.
   */
  public function catalogVersion(): string {
    $registry_query = $this->database->select('dungeoncrawler_content_registry', 'r');
    $registry_query->addExpression('MAX(updated)', 'max_updated');
    $registry_max = (string) ($registry_query->execute()->fetchField() ?: '0');

    $actor_query = $this->database->select('dc_canonical_actors', 'a');
    $actor_query->addExpression('MAX(updated_at)', 'max_updated');
    $actor_max = ($actor_query->execute()->fetchField() ?: '0') . '|' . $this->actorLibrary()->catalogStamp();

    $lifecycle = $this->database->select('dungeoncrawler_content_definition_lifecycle', 'l')
      ->fields('l', ['family', 'definition_id', 'status', 'revision'])
      ->orderBy('family')
      ->orderBy('definition_id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return hash('sha256', $registry_max . '|' . $actor_max . '|' . json_encode($lifecycle, JSON_THROW_ON_ERROR));
  }

  /**
   * Normalizes a stored record into the placeable-object-v1 projection.
   */
  public function normalizeDefinition(string $family, string $id, string $version, string $label, string $category, array $data, string $source_table): array {
    $visual = is_array($data['visual'] ?? NULL) ? $data['visual'] : [];

    return [
      'schema_version' => 'placeable-object-v1',
      'definition_id' => $id,
      'definition_version' => $this->normalizeSemanticVersion($version),
      'family' => $family,
      'label' => $label,
      'category' => $category,
      'description' => (string) ($data['description'] ?? ''),
      'tags' => array_values(array_filter((array) ($data['tags'] ?? $data['traits'] ?? []), 'is_string')),
      'footprint' => $family === 'obstacle' && isset($data['footprint'])
        ? $data['footprint']
        : [['q' => 0, 'r' => 0]],
      'visual' => [
        'sprite_id' => (string) ($visual['sprite_id'] ?? self::defaultSpriteId($family, $id)),
        'color' => (string) ($visual['color'] ?? ''),
        'sprite_explicit' => trim((string) ($visual['sprite_id'] ?? '')) !== '',
      ],
      'placement_constraints' => [
        'occupancy' => in_array($family, ['item', 'trap', 'hazard'], TRUE) ? 'overlay' : 'solid',
        'stackable' => (bool) ($data['stackable'] ?? $family === 'item'),
      ],
      'allowed_instance_overrides' => ['facing', 'elevation_ft', 'hidden'],
      'source_authority' => [
        'provider' => $family === self::ACTOR_FAMILY ? 'canonical_actor' : 'content_registry',
        'source_table' => $source_table,
        'source_id' => $id,
        'source_hash' => hash('sha256', $this->encode($data)),
      ],
    ];
  }

  public static function defaultSpriteId(string $family, string $definition_id): string {
    $family = strtolower(trim($family));
    $definition_id = strtolower(trim($definition_id));
    $raw = trim((string) preg_replace('/[^a-z0-9_-]+/', '_', $family . '_' . $definition_id), '_');
    if ($raw === '' || strlen($raw) > 99) {
      $hash = substr(hash('sha256', $family . ':' . $definition_id), 0, 12);
      $prefix = substr($raw, 0, 86);
      $raw = trim($prefix, '_') . '_' . $hash;
    }
    return $raw !== '' ? $raw : 'generic_' . $family;
  }

  /**
   * Coerces a version string to semantic form.
   */
  public function normalizeSemanticVersion(mixed $version): string {
    $version = trim((string) $version);
    if (preg_match('/^\d+\.\d+\.\d+$/', $version)) {
      return $version;
    }
    if (preg_match('/^(\d+)\.(\d+)$/', $version, $matches)) {
      return $matches[1] . '.' . $matches[2] . '.0';
    }

    return '1.0.0';
  }

  /**
   * Hard-fails on an unknown family. No default, no coercion.
   */
  private function assertFamily(string $family): void {
    if (!in_array($family, self::FAMILIES, TRUE)) {
      throw new \InvalidArgumentException('definition_family_unsupported');
    }
  }

  /**
   * Encodes a payload for storage.
   */
  private function encode(mixed $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

}
