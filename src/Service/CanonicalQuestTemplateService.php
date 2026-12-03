<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Definition authority for canonical quest templates (Phase 4).
 *
 * This is the quest analogue of {@see CanonicalDefinitionService} for the item
 * family. It is the single service that knows the canonical quest-template
 * system of record (`dc_canonical_quests`) and the quarantine holding set.
 *
 * Current canonical rows are mutable, even at the same semantic version.
 * Runtime quest instances and their progress are owned by
 * {@see QuestStateService} via {@see QuestStateStore}.
 *
 * It hard-fails when the template is missing from the canonical library or is
 * quarantined; it NEVER substitutes a template by quest name/slug and never
 * falls back to the file-based reference templates. A runtime instance that
 * cannot be bound to a canonical, non-quarantined template is a visible failure,
 * not a degraded read.
 */
class CanonicalQuestTemplateService {

  /**
   * Canonical quest-template system of record.
   */
  public const CANONICAL_TABLE = 'dc_canonical_quests';
  public const OWNER_TABLE = 'dc_canonical_quest_owners';

  /**
   * Quarantine family label for quest templates.
   */
  public const QUARANTINE_FAMILY = 'quest';

  /**
   * Shared quarantine holding-set table.
   */
  private const QUARANTINE_TABLE = 'dungeoncrawler_content_definition_quarantine';

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Published quests by ID, as an author reads them.
   *
   * @param string[] $template_ids
   *
   * @param string|null $version
   *   Optional exact version when describing one ID.
   *
   * @return array{quests: array<int, array<string, mixed>>, ambiguous_ids: string[], versions_by_id: array<string, string[]>}
   *   Unique current rows, ambiguous IDs and their available versions.
   */
  public function describeQuests(array $template_ids, ?string $version = NULL): array {
    $template_ids = array_values(array_unique(array_filter(array_map('strval', $template_ids))));
    if ($version !== NULL && (count($template_ids) !== 1 || $version === '' || trim($version) !== $version)) {
      throw new \InvalidArgumentException('quest_description_version_invalid');
    }
    if ($template_ids === []) {
      return ['quests' => [], 'ambiguous_ids' => [], 'versions_by_id' => []];
    }
    $query = $this->database->select('dc_canonical_quests', 'q')
      ->fields('q', ['template_id', 'version', 'name', 'description', 'quest_type', 'storyline_template_id', 'entry_point_actor_id', 'entry_point_location_id', 'objectives_schema'])
      ->condition('template_id', $template_ids, 'IN');
    if ($version !== NULL) {
      $query->condition('version', $version);
    }
    $entries = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $rows = [];
    $ambiguous = [];
    $versions_by_id = [];
    foreach ($entries as $entry) {
      $id = (string) $entry['template_id'];
      if (!in_array($id, $template_ids, TRUE)
        || ($version !== NULL && (string) $entry['version'] !== $version)) {
        continue;
      }
      $versions_by_id[$id][] = (string) $entry['version'];
      if (isset($rows[$id])) {
        $ambiguous[$id] = TRUE;
      }
      else {
        $rows[$id] = $entry;
      }
    }
    $quests = [];
    $ambiguous_ids = [];
    foreach ($template_ids as $template_id) {
      if (!isset($rows[$template_id])) {
        continue;
      }
      if (isset($ambiguous[$template_id])) {
        $ambiguous_ids[] = $template_id;
        continue;
      }
      $row = $rows[$template_id];
      $objectives = [];
      foreach (json_decode((string) $row['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR) as $phase) {
        foreach ((array) ($phase['objectives'] ?? []) as $objective) {
          $objectives[] = array_filter([
            'phase' => $phase['phase'] ?? NULL,
            'objective_id' => $objective['objective_id'] ?? NULL,
            'type' => $objective['type'] ?? NULL,
            'description' => $objective['description'] ?? NULL,
            'next_step' => $objective['next_step'] ?? NULL,
            'target' => $objective['target'] ?? NULL,
            'item' => $objective['item'] ?? NULL,
            'location' => $objective['location_id'] ?? $objective['location'] ?? NULL,
            'destination' => $objective['destination_id'] ?? $objective['destination'] ?? NULL,
            'count' => $objective['target_count'] ?? NULL,
          ], static fn(mixed $value): bool => $value !== NULL && $value !== '');
        }
      }
      $quests[] = [
        'task_id' => $template_id,
        'version' => (string) $row['version'],
        'name' => (string) $row['name'],
        'description' => (string) $row['description'],
        'quest_type' => (string) $row['quest_type'],
        'belongs_to_storyline' => (string) $row['storyline_template_id'],
        'quest_giver' => (string) $row['entry_point_actor_id'],
        'starts_at' => (string) $row['entry_point_location_id'],
        'objectives' => $objectives,
      ];
    }
    foreach ($versions_by_id as &$versions) {
      $versions = array_values(array_unique($versions));
      sort($versions, SORT_STRING);
    }
    unset($versions);
    return ['quests' => $quests, 'ambiguous_ids' => $ambiguous_ids, 'versions_by_id' => $versions_by_id];
  }

  /**
   * Whether a quest template is quarantined (excluded from canonical selection).
   *
   * A quarantined template is not part of the canonical library and must never
   * back a runtime quest instance.
   */
  public function isQuarantined(string $template_id): bool {
    $template_id = trim($template_id);
    if ($template_id === '') {
      return FALSE;
    }
    if (!$this->database->schema()->tableExists(self::QUARANTINE_TABLE)) {
      return FALSE;
    }

    return (bool) $this->database->select(self::QUARANTINE_TABLE, 'q')
      ->fields('q', ['id'])
      ->condition('family', self::QUARANTINE_FAMILY)
      ->condition('definition_id', $template_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
  }

  /**
   * Resolve the canonical, non-quarantined quest template ref or hard-fail.
   *
   * Binds a runtime instance's `source_template_id` (+ optional
   * `template_version`) to a current canonical row. A semantic version does
   * not make that row immutable. Missing, quarantined or ambiguous sources
   * fail rather than substituting a template by name or selecting arbitrarily.
   *
   * @param string $template_id
   *   Canonical quest template id (the instance `source_template_id`).
   * @param string|null $version
   *   Optional exact semantic version. Without one, the ID must have a single
   *   current version.
   *
   * @return array{template_id:string,version:string,name:string,quest_type:string,source_table:string}
   *
   * @throws \OutOfBoundsException
   *   `quest_template_missing:<id>` or `quest_template_quarantined:<id>`.
   * @throws \UnexpectedValueException
   *   `quest_template_version_ambiguous:<id>`.
   */
  public function requireCanonicalQuestTemplateRef(string $template_id, ?string $version = NULL): array {
    $entry = $this->requireCanonicalQuestTemplateRow($template_id, $version);
    return [
      'template_id' => (string) $entry['template_id'],
      'version' => (string) $entry['version'],
      'name' => (string) ($entry['name'] ?? ''),
      'quest_type' => (string) ($entry['quest_type'] ?? ''),
      'source_table' => self::CANONICAL_TABLE,
    ];
  }

  /**
   * Resolve a unique current row, not an immutable publication snapshot.
   *
   * An omitted version is allowed only when the ID has one current row.
   */
  public function requireCanonicalQuestTemplateRow(string $template_id, ?string $version = NULL): array {
    $template_id = trim($template_id);
    if ($template_id === '') {
      throw new \OutOfBoundsException('quest_template_missing:');
    }
    if (!$this->database->schema()->tableExists(self::CANONICAL_TABLE)) {
      throw new \RuntimeException(sprintf(
        'Canonical quest table %s is required as the system of record for quest template binding. No file-based fallback is permitted.',
        self::CANONICAL_TABLE
      ));
    }

    $version = $version !== NULL ? trim($version) : NULL;

    $query = $this->database->select(self::CANONICAL_TABLE, 't')
      ->fields('t')
      ->condition('t.template_id', $template_id);
    if ($version !== NULL && $version !== '') {
      $query->condition('t.version', $version);
    }
    $entries = [];
    $result = $query->execute();
    while ($entry = $result->fetch(\PDO::FETCH_ASSOC)) {
      if (($entry['template_id'] ?? NULL) !== $template_id
        || ($version !== NULL && $version !== '' && ($entry['version'] ?? NULL) !== $version)) {
        continue;
      }
      $entries[] = $entry;
      if (count($entries) === 2) {
        break;
      }
    }
    if ($entries === []) {
      throw new \OutOfBoundsException('quest_template_missing:' . $template_id);
    }
    if (count($entries) !== 1) {
      throw new \UnexpectedValueException('quest_template_version_ambiguous:' . $template_id);
    }
    $entry = $entries[0];
    if ($this->isQuarantined($template_id)) {
      throw new \OutOfBoundsException('quest_template_quarantined:' . $template_id);
    }

    return $entry;
  }

  /**
   * Captures a candidate exact quest source, not a publication attestation.
   */
  public function describeStorylineQuestSource(string $template_id, string $version): array {
    if ($template_id === '' || trim($template_id) !== $template_id
      || $version === '' || trim($version) !== $version) {
      throw new \InvalidArgumentException('storyline_quest_source_reference_invalid');
    }
    $row = $this->requireCanonicalQuestTemplateRow($template_id, $version);
    $snapshot = [
      'schema_version' => 'storyline-quest-source-v1',
      'template_id' => $template_id,
      'version' => $version,
      'source' => $row,
    ];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Validates captured quest content without consulting the mutable row.
   *
   * Publication attestation and quarantine decisions remain caller duties.
   */
  public static function requireStorylineQuestSourcePin(string $template_id, array $pin): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if ($template_id === '' || !is_array($snapshot) || !is_string($hash)
      || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_quest_source_pin_invalid:' . $template_id);
    }
    $version = $snapshot['version'] ?? NULL;
    $source = $snapshot['source'] ?? NULL;
    if (($snapshot['schema_version'] ?? NULL) !== 'storyline-quest-source-v1'
      || ($snapshot['template_id'] ?? NULL) !== $template_id
      || !is_string($version) || $version === ''
      || !is_array($source) || ($source['template_id'] ?? NULL) !== $template_id
      || ($source['version'] ?? NULL) !== $version) {
      throw new \UnexpectedValueException('storyline_quest_source_pin_identity_invalid:' . $template_id);
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_quest_source_pin_integrity_invalid:' . $template_id);
    }
    return $source;
  }

  /**
   * Reads prerequisites from a verified captured quest row.
   */
  public static function storylineQuestPrerequisites(string $template_id, array $pin): array {
    return self::decodeStorylineQuestPrerequisites($template_id, self::requireStorylineQuestSourcePin($template_id, $pin));
  }

  /**
   * Reads objective phases from a verified captured quest row.
   */
  public static function storylineQuestObjectivePhases(string $template_id, array $pin): array {
    return self::decodeStorylineQuestObjectivePhases($template_id, self::requireStorylineQuestSourcePin($template_id, $pin));
  }

  private static function decodeStorylineQuestObjectivePhases(string $template_id, array $source): array {
    if (!is_string($source['objectives_schema'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_quest_reference_schema_invalid:' . $template_id . ':objectives_schema');
    }
    $objects = json_decode($source['objectives_schema'], FALSE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($objects)) {
      throw new \UnexpectedValueException('storyline_quest_reference_phases_invalid:' . $template_id);
    }
    foreach ($objects as $index => $phase) {
      if (!is_object($phase) || !is_array($phase->objectives ?? NULL)) {
        throw new \UnexpectedValueException('storyline_quest_reference_phase_invalid:' . $template_id . ':' . $index);
      }
    }
    return json_decode($source['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private static function decodeStorylineQuestPrerequisites(string $template_id, array $source): array {
    $prerequisites = $source['prerequisites'] ?? NULL;
    if ($prerequisites === NULL || $prerequisites === '') {
      return [];
    }
    if (!is_string($prerequisites)) {
      throw new \UnexpectedValueException('storyline_quest_reference_schema_invalid:' . $template_id . ':prerequisites');
    }
    $decoded = json_decode($prerequisites, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
      throw new \UnexpectedValueException('storyline_quest_reference_schema_invalid:' . $template_id . ':prerequisites');
    }
    return $decoded;
  }

  /**
   * Lists reference-bearing fields in a verified quest source.
   *
   * These are unverified references, not object pins or ownership claims.
   * Objective targets and locations remain unclassified.
   */
  public static function describeStorylineQuestReferences(string $template_id, array $pin): array {
    $source = self::requireStorylineQuestSourcePin($template_id, $pin);
    $references = [];
    foreach (['entry_point_actor_id' => 'actor', 'entry_point_location_id' => 'location'] as $field => $kind) {
      self::appendQuestReference($references, $kind, $field, $source[$field] ?? NULL);
    }
    if (self::decodeStorylineQuestPrerequisites($template_id, $source) !== []) {
      self::appendQuestReference($references, 'unresolved_prerequisites', 'prerequisites', $source['prerequisites']);
    }
    $decoded['objectives_schema'] = self::decodeStorylineQuestObjectivePhases($template_id, $source);
    if (!is_string($source['rewards_schema'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_quest_reference_schema_invalid:' . $template_id . ':rewards_schema');
    }
    $decoded['rewards_schema'] = json_decode($source['rewards_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded['rewards_schema'])) {
      throw new \UnexpectedValueException('storyline_quest_reference_schema_invalid:' . $template_id . ':rewards_schema');
    }
    foreach ($decoded['objectives_schema'] as $index => $phase) {
      self::collectQuestObjectiveReferences($phase['objectives'], 'objectives_schema[' . $index . '].objectives', $references);
    }
    if (array_key_exists('items', $decoded['rewards_schema'])) {
      $items = $decoded['rewards_schema']['items'];
      if (!is_array($items)) {
        throw new \UnexpectedValueException('storyline_quest_reference_rewards_invalid:' . $template_id);
      }
      $entries = array_is_list($items) ? $items : [$items];
      foreach ($entries as $index => $entry) {
        $path = array_is_list($items) ? 'rewards_schema.items[' . $index . ']' : 'rewards_schema.items';
        if (is_string($entry)) {
          if (trim($entry) === '') {
            throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $path);
          }
          self::appendQuestReference($references, 'item', $path, $entry);
        }
        elseif (is_array($entry)) {
          if (isset($entry['item_id']) || isset($entry['id'])) {
            $field = isset($entry['item_id']) ? 'item_id' : 'id';
            if (!is_string($entry[$field]) || trim($entry[$field]) === '') {
              throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $path);
            }
            self::appendQuestReference($references, 'item', $path . '.' . $field, $entry[$field]);
          }
          elseif (!array_is_list($items) && isset($entry['loot_table'])) {
            if (!is_string($entry['loot_table']) || trim($entry['loot_table']) === '') {
              throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $path);
            }
            self::appendQuestReference($references, 'loot_table', $path . '.loot_table', $entry['loot_table']);
          }
          else {
            throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $path);
          }
        }
        else {
          throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $path);
        }
      }
    }
    if (array_key_exists('reputation', $decoded['rewards_schema'])) {
      $reputation = $decoded['rewards_schema']['reputation'];
      if (!is_array($reputation) || !array_is_list($reputation)) {
        throw new \UnexpectedValueException('storyline_quest_reference_reputation_invalid:' . $template_id);
      }
      foreach ($reputation as $index => $entry) {
        if (!is_array($entry) || !is_string($entry['institution'] ?? NULL) || trim($entry['institution']) === '') {
          throw new \UnexpectedValueException('storyline_quest_reference_reputation_entry_invalid:' . $template_id . ':' . $index);
        }
        self::appendQuestReference($references, 'institution', 'rewards_schema.reputation[' . $index . '].institution', $entry['institution']);
      }
    }
    return $references;
  }

  private static function collectQuestObjectiveReferences(array $objectives, string $path, array &$references): void {
    foreach ($objectives as $index => $objective) {
      $objective_path = $path . '[' . $index . ']';
      if (!is_array($objective) || array_is_list($objective)) {
        throw new \UnexpectedValueException('storyline_quest_reference_objective_invalid:' . $objective_path);
      }
      foreach ([
        'target' => 'unclassified_target',
        'npc_id' => 'actor',
        'item' => 'item',
        'location' => 'location',
        'location_id' => 'location',
        'destination' => 'location',
        'destination_id' => 'location',
      ] as $field => $kind) {
        self::appendQuestReference($references, $kind, $objective_path . '.' . $field, $objective[$field] ?? NULL);
      }
      if (array_key_exists('children', $objective)) {
        if (!is_array($objective['children']) || !array_is_list($objective['children'])) {
          throw new \UnexpectedValueException('storyline_quest_reference_children_invalid:' . $objective_path);
        }
        self::collectQuestObjectiveReferences($objective['children'], $objective_path . '.children', $references);
      }
    }
  }

  private static function appendQuestReference(array &$references, string $kind, string $path, mixed $value): void {
    if ($value === NULL || $value === '') {
      return;
    }
    if (!is_string($value) || trim($value) === '') {
      throw new \UnexpectedValueException('storyline_quest_reference_value_invalid:' . $path);
    }
    $references[] = [
      'kind' => $kind,
      'path' => $path,
      'value' => $value,
    ];
  }

  /**
   * Plans metadata-only repairs for exact linked canonical quest records.
   */
  public function planStorylineReferenceRepairs(array $template_ids, string $storyline_id): array {
    $assessment = $this->assessStorylineReferenceRepairs($template_ids, $storyline_id);
    if ($assessment['blocked'] !== []) {
      $blocked = $assessment['blocked'][0];
      if (($blocked['reason'] ?? '') === 'owner_record_mismatch') {
        throw new \DomainException('storyline_quest_owner_record_mismatch:' . $blocked['template_id']);
      }
      $this->assertQuestOwnerMatches($blocked['template_id'], $blocked['current_owner'], $storyline_id);
    }
    return $assessment['repairs'];
  }

  /**
   * Describes safe repairs and ownership conflicts without mutating quests.
   */
  public function assessStorylineReferenceRepairs(array $template_ids, string $storyline_id): array {
    $storyline_id = trim($storyline_id);
    if ($storyline_id === '') {
      throw new \InvalidArgumentException('quest_storyline_reference_target_required');
    }
    $repairs = [];
    $blocked = [];
    foreach (array_unique($template_ids) as $template_id) {
      $this->requireCanonicalQuestTemplateRef($template_id);
      $rows = $this->database->select(self::CANONICAL_TABLE, 'q')
        ->fields('q')->condition('template_id', $template_id)
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) !== 1) {
        throw new \DomainException('quest_storyline_reference_version_ambiguous:' . $template_id);
      }
      $row = $rows[0];
      $owner = trim((string) $row['storyline_template_id']);
      $authority = $this->database->select(self::OWNER_TABLE, 'o')
        ->fields('o')
        ->condition('template_id', $template_id)
        ->execute()
        ->fetchAssoc();
      if (is_array($authority)) {
        $this->assertQuestOwnerRecordValid($template_id, $authority);
        $authoritative_owner = trim((string) $authority['storyline_template_id']);
        if ((int) $authority['initialized'] === 1 && $authoritative_owner !== $owner) {
          $blocked[] = [
            'template_id' => $template_id,
            'current_owner' => $authoritative_owner,
            'requested_storyline' => $storyline_id,
            'reason' => 'owner_record_mismatch',
            'record_owner' => $owner,
          ];
          continue;
        }
      }
      if ($owner !== $storyline_id) {
        $blocked[] = [
          'template_id' => $template_id,
          'current_owner' => $owner,
          'requested_storyline' => $storyline_id,
        ];
        continue;
      }
      $impact = json_decode($row['story_impact'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($impact)) {
        throw new \UnexpectedValueException('quest_story_impact_invalid:' . $template_id);
      }
      if (($row['storyline_template_id'] ?? '') === $storyline_id && ($impact['storyline_id'] ?? '') === $storyline_id) {
        continue;
      }
      $repairs[] = [
        'action' => 'repair_storyline_references',
        'template_id' => $template_id,
        'version' => $row['version'],
        'storyline_template_id' => $storyline_id,
        'expected_row_hash' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
        'previous_storyline_template_id' => $row['storyline_template_id'],
        'previous_story_impact_storyline_id' => $impact['storyline_id'] ?? NULL,
      ];
    }
    return ['repairs' => $repairs, 'blocked' => $blocked];
  }

  /**
   * Repairs only storyline references, preserving quest content and instances.
   */
  public function applyStorylineReferenceRepair(array $plan): array {
    $template_id = trim((string) ($plan['template_id'] ?? ''));
    $storyline_id = trim((string) ($plan['storyline_template_id'] ?? ''));
    $version = trim((string) ($plan['version'] ?? ''));
    if ($template_id === '' || $storyline_id === '' || $version === '' || !is_string($plan['expected_row_hash'] ?? NULL)) {
      throw new \InvalidArgumentException('quest_storyline_reference_plan_invalid');
    }
    $this->requireCanonicalQuestTemplateRef($template_id, $version);
    $transaction = $this->database->startTransaction();
    try {
      $this->lockQuestOwner($template_id, $storyline_id);
      $row = $this->database->select(self::CANONICAL_TABLE, 'q')->fields('q')
        ->condition('template_id', $template_id)->condition('version', $version)
        ->forUpdate()->execute()->fetchAssoc();
      if (!is_array($row) || ($row['template_id'] ?? NULL) !== $template_id || ($row['version'] ?? NULL) !== $version) {
        throw new \OutOfBoundsException('quest_template_missing:' . $template_id);
      }
      $this->assertQuestOwnerMatches($template_id, $row['storyline_template_id'], $storyline_id);
      $impact = json_decode($row['story_impact'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($impact)) {
        throw new \UnexpectedValueException('quest_story_impact_invalid:' . $template_id);
      }
      if ($row['storyline_template_id'] === $storyline_id && ($impact['storyline_id'] ?? '') === $storyline_id) {
        return ['template_id' => $template_id, 'version' => $version, 'created' => FALSE, 'updated' => FALSE, 'references_already_aligned' => TRUE];
      }
      if (!hash_equals($plan['expected_row_hash'], hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)))) {
        throw new \DomainException('quest_storyline_reference_revision_conflict:' . $template_id);
      }
      $impact['storyline_id'] = $storyline_id;
      $fields = [
        'storyline_template_id' => $storyline_id,
        'story_impact' => json_encode($impact, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'updated_at' => time(),
      ];
      $contract = array_replace($row, $fields);
      unset($contract['id'], $contract['created_at'], $contract['updated_at'], $contract['contract_hash']);
      $fields['contract_hash'] = hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR));
      $this->database->update(self::CANONICAL_TABLE)->fields($fields)->condition('id', $row['id'])->execute();
      return [
        'template_id' => $template_id,
        'version' => $version,
        'created' => FALSE,
        'updated' => TRUE,
        'storyline_references_repaired' => TRUE,
        'storyline_template_id' => $storyline_id,
      ];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Writes the quest record a published storyline task is played as.
   *
   * The record is derived from the storyline, so it replaces the stored one.
   * In create-only mode, existing records for the storyline stay unchanged.
   * A record that belongs to another storyline is never overwritten.
   */
  public function saveStorylineQuestRecord(array $record, bool $create_only = FALSE): array {
    return $this->writeQuestRecord($record, $create_only, TRUE, TRUE);
  }

  /**
   * Synchronizes an imported quest without taking a different owner's record.
   */
  public function saveImportedQuestRecord(array $record, array $serialized_fields, bool $create_only = FALSE): array {
    foreach (['tags', 'prerequisites', 'objectives_schema', 'rewards_schema'] as $field) {
      if (!array_key_exists($field, $record)
        || !is_string($serialized_fields[$field] ?? NULL)
        || json_decode($serialized_fields[$field], TRUE, 512, JSON_THROW_ON_ERROR) !== $record[$field]) {
        throw new \UnexpectedValueException('quest_import_serialized_field_invalid:' . $field);
      }
    }
    $hash = hash('sha256', json_encode([
      'template_id' => $record['template_id'],
      'objectives_schema' => $record['objectives_schema'],
      'story_impact' => $record['story_impact'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    return $this->writeQuestRecord($record, $create_only, FALSE, FALSE, $hash, $serialized_fields);
  }

  /**
   * Saves a validated generated quest through the same owner-aware writer.
   */
  public function saveGeneratedQuestRecord(array $record): array {
    $transaction = $this->database->startTransaction();
    try {
      return $this->writeQuestRecord($record, FALSE, FALSE, TRUE);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  private function writeQuestRecord(array $record, bool $create_only, bool $owner_required, bool $objectives_required, ?string $contract_hash = NULL, array $serialized_fields = []): array {
    $template_id = trim((string) ($record['template_id'] ?? ''));
    $storyline_id = trim((string) ($record['storyline_template_id'] ?? ''));
    $version = trim((string) ($record['version'] ?? ''));
    if ($template_id === '' || ($owner_required && $storyline_id === '') || $version === '') {
      throw new \InvalidArgumentException('storyline_quest_record_identity_required');
    }
    if ($objectives_required && (array) ($record['objectives_schema'] ?? []) === []) {
      throw new \DomainException('storyline_quest_record_objective_required:' . $template_id);
    }
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_quest_record_transaction_required');
    }
    $this->lockQuestOwner($template_id, $storyline_id);
    $existing = $this->database->select(self::CANONICAL_TABLE, 'q')
      ->fields('q', ['id', 'template_id', 'version', 'storyline_template_id'])
      ->condition('template_id', $template_id)
      ->forUpdate()
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $version_row = NULL;
    foreach ($existing as $row) {
      if (($row['template_id'] ?? NULL) !== $template_id) {
        throw new \UnexpectedValueException('storyline_quest_record_identity_conflict:' . $template_id);
      }
      $this->assertQuestOwnerMatches($template_id, $row['storyline_template_id'], $storyline_id);
      if ($row['version'] === $version) {
        if ($version_row !== NULL) {
          throw new \UnexpectedValueException('storyline_quest_record_version_ambiguous:' . $template_id . ':' . $version);
        }
        $version_row = $row;
      }
    }
    if ($create_only && $existing !== []) {
      return ['template_id' => $template_id, 'created' => FALSE];
    }
    $encode = static fn(mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $now = time();
    $fields = [
      'name' => (string) $record['name'],
      'description' => (string) $record['description'],
      'quest_type' => (string) $record['quest_type'],
      'level_min' => (int) $record['level_min'],
      'level_max' => (int) $record['level_max'],
      'tags' => $serialized_fields['tags'] ?? $encode(array_values((array) $record['tags'])),
      'prerequisites' => $serialized_fields['prerequisites'] ?? $encode((array) ($record['prerequisites'] ?? [])),
      'estimated_duration_minutes' => $contract_hash !== NULL && array_key_exists('estimated_duration_minutes', $record) && $record['estimated_duration_minutes'] === NULL
        ? NULL
        : (int) ($record['estimated_duration_minutes'] ?? 20),
      'storyline_template_id' => $storyline_id !== '' ? $storyline_id : NULL,
      'entry_point_actor_id' => $record['entry_point_actor_id'] ?? NULL,
      'entry_point_location_id' => $record['entry_point_location_id'] ?? NULL,
      'contract_hash' => $contract_hash ?? hash('sha256', $encode($record)),
      'objectives_schema' => $serialized_fields['objectives_schema'] ?? $encode(array_values((array) $record['objectives_schema'])),
      'rewards_schema' => $serialized_fields['rewards_schema'] ?? $encode((array) $record['rewards_schema']),
      'story_impact' => $encode((array) ($record['story_impact'] ?? [])),
      'updated_at' => $now,
    ];
    $insert_fields = $fields + ['template_id' => $template_id, 'version' => $version, 'created_at' => $now];
    if ($version_row === NULL) {
      $this->database->insert(self::CANONICAL_TABLE)->fields($insert_fields)->execute();
    }
    else {
      $query = $this->database->update(self::CANONICAL_TABLE)
        ->fields($fields)
        ->condition('id', $version_row['id']);
      if ($version_row['storyline_template_id'] === NULL) {
        $query->isNull('storyline_template_id');
      }
      else {
        $query->condition('storyline_template_id', $version_row['storyline_template_id']);
      }
      $query->execute();
    }

    $receipt = ['template_id' => $template_id, 'created' => $existing === []];
    if ($contract_hash !== NULL) {
      $receipt['contract_hash'] = $contract_hash;
    }
    return $receipt;
  }

  /**
   * Serializes every version of one quest until the enclosing transaction ends.
   */
  private function lockQuestOwner(string $template_id, string $storyline_id): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_quest_record_transaction_required');
    }
    $this->database->upsert(self::OWNER_TABLE)
      ->key('template_id')
      ->fields(['template_id' => $template_id, 'lock_marker' => 0])
      ->execute();
    $owner = $this->database->select(self::OWNER_TABLE, 'o')
      ->fields('o')
      ->condition('template_id', $template_id)
      ->forUpdate()
      ->execute()
      ->fetchAssoc();
    if (!is_array($owner)) {
      throw new \UnexpectedValueException('storyline_quest_owner_record_invalid:' . $template_id);
    }
    $this->assertQuestOwnerRecordValid($template_id, $owner);
    if ((int) $owner['initialized'] === 0) {
      $rows = $this->database->select(self::CANONICAL_TABLE, 'q')
        ->fields('q', ['template_id', 'storyline_template_id'])
        ->condition('template_id', $template_id)
        ->forUpdate()
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      $established_owner = $rows === [] ? $storyline_id : trim((string) $rows[0]['storyline_template_id']);
      foreach ($rows as $row) {
        if (($row['template_id'] ?? NULL) !== $template_id) {
          throw new \UnexpectedValueException('storyline_quest_record_identity_conflict:' . $template_id);
        }
        $this->assertQuestOwnerMatches($template_id, $row['storyline_template_id'], $established_owner);
      }
      $this->assertQuestOwnerMatches($template_id, $established_owner, $storyline_id);
      $this->database->update(self::OWNER_TABLE)->fields([
        'initialized' => 1,
        'storyline_template_id' => $established_owner === '' ? NULL : $established_owner,
      ])->condition('template_id', $template_id)->execute();
      $owner['storyline_template_id'] = $established_owner;
    }
    $this->assertQuestOwnerMatches($template_id, $owner['storyline_template_id'], $storyline_id);
  }

  private function assertQuestOwnerRecordValid(string $template_id, array $owner): void {
    $initialized = $owner['initialized'] ?? NULL;
    $owner_id = $owner['storyline_template_id'] ?? NULL;
    if (($owner['template_id'] ?? NULL) !== $template_id
      || !in_array($initialized, [0, 1, '0', '1'], TRUE)
      || ($owner_id !== NULL && (!is_string($owner_id) || $owner_id === '' || trim($owner_id) !== $owner_id))
      || ((int) $initialized === 0 && $owner_id !== NULL)) {
      throw new \UnexpectedValueException('storyline_quest_owner_record_invalid:' . $template_id);
    }
  }

  private function assertQuestOwnerMatches(string $template_id, mixed $owner, string $storyline_id): void {
    $owner_id = trim((string) $owner);
    if ($owner_id !== trim($storyline_id)) {
      throw new \DomainException(sprintf('storyline_quest_record_owned_elsewhere:%s:%s', $template_id, $owner_id));
    }
  }

}
