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
 * Current canonical rows are mutable; published versions are immutable.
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
  public const SOURCE_HISTORY_TABLE = 'dc_canonical_quest_source_versions';
  public const PUBLICATION_TABLE = 'dc_canonical_quest_publications';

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
   * Binds a runtime instance to an exact published version when available,
   * or to a current canonical row for legacy references.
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
      'source_table' => $version !== NULL && $this->loadPublishedQuestSource(trim($template_id), trim($version)) !== NULL
        ? self::SOURCE_HISTORY_TABLE : self::CANONICAL_TABLE,
    ];
  }

  /**
   * Resolves the quest version used by a campaign instance.
   */
  public function requireCampaignQuestTemplateRow(int $campaign_id, string $storyline_id, string $template_id, ?string $version): array {
    if ($version === NULL || !str_starts_with($version, 'd:')) {
      return $this->requireCanonicalQuestTemplateRow($template_id, $version);
    }
    $json = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('storyline_id', $storyline_id)
      ->execute()->fetchField();
    if ($json === FALSE) {
      throw new \OutOfBoundsException('storyline_quest_draft_source_missing:' . $template_id . ':' . $version);
    }
    $storyline = json_decode((string) $json, TRUE, 512, JSON_THROW_ON_ERROR);
    $source = $storyline['metadata']['quest_draft_sources'][$template_id] ?? NULL;
    if (!is_array($source) || ($source['template_id'] ?? NULL) !== $template_id || ($source['version'] ?? NULL) !== $version) {
      throw new \OutOfBoundsException('storyline_quest_draft_source_missing:' . $template_id . ':' . $version);
    }
    return $source;
  }

  /**
   * Resolve an exact published version or a unique current row.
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
    if ($version !== NULL && $version !== '') {
      $published = $this->loadPublishedQuestSource($template_id, $version);
      if ($published !== NULL) {
        if ($this->isQuarantined($template_id)) {
          throw new \OutOfBoundsException('quest_template_quarantined:' . $template_id);
        }
        return $published;
      }
    }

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
   * Loads the content named by an exact published version, if one exists.
   */
  private function loadPublishedQuestSource(string $template_id, string $version): ?array {
    if (!$this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
      return NULL;
    }
    $publication = $this->database->select(self::PUBLICATION_TABLE, 'p')
      ->fields('p')->condition('template_id', $template_id)->condition('version', $version)
      ->execute()->fetchAssoc();
    if (!is_array($publication)) {
      return NULL;
    }
    if ($publication['template_id'] !== $template_id || $publication['version'] !== $version) {
      throw new \OutOfBoundsException('quest_template_missing:' . $template_id);
    }
    $encoded = $this->database->select(self::SOURCE_HISTORY_TABLE, 's')
      ->fields('s', ['source_data'])
      ->condition('source_hash', $publication['source_hash'])
      ->condition('template_id', $template_id)
      ->condition('version', $version)
      ->execute()->fetchField();
    if ($encoded === FALSE) {
      throw new \OutOfBoundsException('quest_published_source_missing:' . $template_id . ':' . $version);
    }
    $snapshot = json_decode((string) $encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($snapshot['source'] ?? NULL)) {
      throw new \UnexpectedValueException('quest_published_source_invalid:' . $template_id . ':' . $version);
    }
    return $snapshot['source'];
  }

  /**
   * Requires a published quest version, without selecting a mutable row.
   */
  public function requirePublishedQuestTemplateRow(string $template_id, string $version): array {
    if (!$this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
      throw new \RuntimeException('storyline_quest_publication_storage_unavailable');
    }
    $source = $this->loadPublishedQuestSource($template_id, $version);
    if ($source === NULL) {
      throw new \OutOfBoundsException('quest_published_version_missing:' . $template_id . ':' . $version);
    }
    if ($this->isQuarantined($template_id)) {
      throw new \OutOfBoundsException('quest_template_quarantined:' . $template_id);
    }
    return $source;
  }

  /**
   * Loads the latest published canonical quest, never a draft.
   */
  public function requireLatestPublishedQuestTemplateRow(string $template_id): array {
    if (!$this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
      throw new \RuntimeException('storyline_quest_publication_storage_unavailable');
    }
    $versions = $this->database->select(self::PUBLICATION_TABLE, 'p')
      ->fields('p', ['version'])
      ->condition('template_id', $template_id)
      ->execute()->fetchCol();
    $latest = NULL;
    foreach ($versions as $version) {
      if (!is_string($version) || trim($version) === '') {
        throw new \UnexpectedValueException('quest_published_version_invalid:' . $template_id);
      }
      if ($latest === NULL || version_compare($version, $latest, '>')) {
        $latest = $version;
      }
    }
    if ($latest === NULL) {
      throw new \OutOfBoundsException('quest_published_version_missing:' . $template_id);
    }
    return $this->requirePublishedQuestTemplateRow($template_id, $latest);
  }

  /**
   * Publishes an owned quest source as a new immutable semantic version.
   *
   * The enclosing transaction writes the source and holds the quest owner lock.
   */
  public function publishStorylineQuestVersion(string $template_id, string $version, string $storyline_id): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_quest_record_transaction_required');
    }
    if (!$this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
      throw new \RuntimeException('storyline_quest_publication_storage_unavailable');
    }
    $this->lockQuestOwner($template_id, $storyline_id);
    $source = $this->loadQuestRowForSourceHistory($template_id, $version);
    $this->assertQuestOwnerMatches($template_id, $source['storyline_template_id'], $storyline_id);
    $latest_publication = $this->loadLatestPublishedQuestPublication($template_id);
    if ($latest_publication !== NULL) {
      $published_source = $this->loadPublishedQuestSource($template_id, $latest_publication['version']);
      if ($published_source !== NULL && $this->questSourceContentMatches($source, $published_source)) {
        return [
          'template_id' => $template_id,
          'version' => $latest_publication['version'],
          'source_hash' => $latest_publication['source_hash'],
        ];
      }
    }
    $used = [];
    foreach ([self::CANONICAL_TABLE, self::SOURCE_HISTORY_TABLE, self::PUBLICATION_TABLE] as $table) {
      $versions = $this->database->select($table, 'q')->fields('q', ['version'])
        ->condition('template_id', $template_id)->execute()->fetchCol();
      foreach ($versions as $used_version) {
        $used[(string) $used_version] = TRUE;
      }
    }
    if ($this->database->schema()->tableExists('dc_campaign_quests')) {
      $versions = $this->database->select('dc_campaign_quests', 'q')
        ->fields('q', ['template_version'])->condition('source_template_id', $template_id)
        ->execute()->fetchCol();
      foreach ($versions as $used_version) {
        $used[(string) $used_version] = TRUE;
      }
    }
    $latest = '1.0.0';
    foreach (array_keys($used) as $used_version) {
      if (preg_match('/^\d+\.\d+\.\d+$/D', $used_version)
        && version_compare($used_version, $latest, '>')) {
        $latest = $used_version;
      }
    }
    [$major, $minor, $patch] = explode('.', $latest);
    $published_version = $major . '.' . $minor . '.' . ((int) $patch + 1);
    $source['version'] = $published_version;
    return $this->recordPublishedQuestSource($source);
  }

  private function loadLatestPublishedQuestPublication(string $template_id): ?array {
    if (!$this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
      throw new \RuntimeException('storyline_quest_publication_storage_unavailable');
    }
    $rows = $this->database->select(self::PUBLICATION_TABLE, 'p')
      ->fields('p')->condition('template_id', $template_id)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $latest = NULL;
    foreach ($rows as $row) {
      if (($row['template_id'] ?? NULL) !== $template_id
        || !is_string($row['version'] ?? NULL)
        || preg_match('/^\d+\.\d+\.\d+$/D', $row['version']) !== 1
        || !is_string($row['source_hash'] ?? NULL)
        || preg_match('/^[a-f0-9]{64}$/D', $row['source_hash']) !== 1) {
        throw new \UnexpectedValueException('quest_published_version_invalid:' . $template_id);
      }
      if ($latest === NULL || version_compare($row['version'], $latest['version'], '>')) {
        $latest = $row;
      }
    }
    return $latest;
  }

  private function questSourceContentMatches(array $candidate, array $published): bool {
    $encode = static fn(mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    foreach ([
      'name', 'description', 'quest_type', 'level_min', 'level_max',
      'estimated_duration_minutes', 'storyline_template_id',
      'entry_point_actor_id', 'entry_point_location_id',
    ] as $field) {
      $left = $candidate[$field] ?? NULL;
      $right = $published[$field] ?? NULL;
      if ($left === NULL || $right === NULL) {
        if ($left !== $right) {
          return FALSE;
        }
        continue;
      }
      if ((string) $left !== (string) $right) {
        return FALSE;
      }
    }
    // Legacy published sources lack gm_notes; NULL and empty notes are equivalent.
    if ((string) ($candidate['gm_notes'] ?? '') !== (string) ($published['gm_notes'] ?? '')) {
      return FALSE;
    }
    foreach (['tags', 'prerequisites', 'objectives_schema', 'rewards_schema', 'story_impact'] as $field) {
      $left = $candidate[$field] ?? '[]';
      $right = $published[$field] ?? '[]';
      $left = is_string($left) ? json_decode($left, TRUE, 512, JSON_THROW_ON_ERROR) : $left;
      $right = is_string($right) ? json_decode($right, TRUE, 512, JSON_THROW_ON_ERROR) : $right;
      if ($encode($left) !== $encode($right)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Publishes the exact version just written in the enclosing transaction.
   */
  public function publishQuestVersion(string $template_id, string $version, string $storyline_id): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_quest_record_transaction_required');
    }
    if (!$this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
      throw new \RuntimeException('storyline_quest_publication_storage_unavailable');
    }
    $this->lockQuestOwner($template_id, $storyline_id);
    $source = $this->loadQuestRowForSourceHistory($template_id, $version);
    $this->assertQuestOwnerMatches($template_id, $source['storyline_template_id'], $storyline_id);
    return $this->recordPublishedQuestSource($source);
  }

  /**
   * Stores a published source selected under the quest owner lock.
   */
  private function recordPublishedQuestSource(array $source): array {
    $published_hash = $this->recordQuestSource($source);
    $this->database->insert(self::PUBLICATION_TABLE)->fields([
      'template_id' => $source['template_id'],
      'version' => $source['version'],
      'source_hash' => $published_hash,
    ])->execute();
    return [
      'template_id' => $source['template_id'],
      'version' => $source['version'],
      'source_hash' => $published_hash,
    ];
  }

  /**
   * Captures a candidate exact quest source, not a publication attestation.
   */
  public function describeStorylineQuestSource(string $template_id, string $version): array {
    if ($template_id === '' || trim($template_id) !== $template_id
      || $version === '' || trim($version) !== $version) {
      throw new \InvalidArgumentException('storyline_quest_source_reference_invalid');
    }
    $this->assertQuestNotQuarantinedForSourceCapture($template_id);
    $row = $this->requireCanonicalQuestTemplateRow($template_id, $version);
    return self::questSourcePin($row);
  }

  /**
   * Describes a published quest without selecting a mutable current row.
   */
  public function describePublishedStorylineQuestSource(string $template_id, string $version): array {
    $this->assertQuestNotQuarantinedForSourceCapture($template_id);
    return self::questSourcePin($this->requirePublishedQuestTemplateRow($template_id, $version));
  }

  /**
   * Builds the same source representation for current and recorded rows.
   */
  private static function questSourcePin(array $row): array {
    $snapshot = [
      'schema_version' => 'storyline-quest-source-v1',
      'template_id' => $row['template_id'],
      'version' => $row['version'],
      'source' => $row,
    ];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Loads exact recorded source content, without implying publication trust.
   */
  public function loadRecordedQuestSource(string $template_id, string $version, string $hash): array {
    if ($template_id === '' || trim($template_id) !== $template_id
      || $version === '' || trim($version) !== $version
      || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
      throw new \InvalidArgumentException('storyline_quest_source_reference_invalid');
    }
    $rows = $this->database->select(self::SOURCE_HISTORY_TABLE, 's')->fields('s')
      ->condition('source_hash', $hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('storyline_quest_source_history_missing:' . $template_id . ':' . $hash);
    }
    $row = $rows[0];
    if (count($rows) !== 1 || ($row['source_hash'] ?? NULL) !== $hash
      || ($row['template_id'] ?? NULL) !== $template_id || ($row['version'] ?? NULL) !== $version
      || !is_string($row['source_data'] ?? NULL)
      || (!is_int($row['captured_at'] ?? NULL) && (!is_string($row['captured_at'] ?? NULL)
        || preg_match('/^[1-9][0-9]*$/D', $row['captured_at']) !== 1
        || (string) (int) $row['captured_at'] !== $row['captured_at']))
      || (int) $row['captured_at'] <= 0) {
      throw new \UnexpectedValueException('storyline_quest_source_history_invalid:' . $template_id . ':' . $hash);
    }
    $snapshot = json_decode($row['source_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($snapshot)) {
      throw new \UnexpectedValueException('storyline_quest_source_history_invalid:' . $template_id . ':' . $hash);
    }
    $pin = ['snapshot' => $snapshot, 'snapshot_hash' => $hash];
    $source = self::requireStorylineQuestSourcePin($template_id, $pin);
    if (($source['version'] ?? NULL) !== $version
      || !hash_equals($hash, hash('sha256', $row['source_data']))) {
      throw new \UnexpectedValueException('storyline_quest_source_history_invalid:' . $template_id . ':' . $hash);
    }
    return $pin;
  }

  /**
   * Selects recorded quest content for an unattested storyline candidate.
   */
  public function describeRecordedStorylineQuestSource(string $template_id, string $version, string $hash): array {
    $this->assertQuestNotQuarantinedForSourceCapture($template_id);
    return $this->loadRecordedQuestSource($template_id, $version, $hash);
  }

  /**
   * Reports ownership evidence without creating or transferring ownership.
   */
  public function describeStorylineQuestOwnership(string $template_id, array $pin): array {
    $source = self::requireStorylineQuestSourcePin($template_id, $pin);
    if (!array_key_exists('storyline_template_id', $source)
      || ($source['storyline_template_id'] !== NULL && (!is_string($source['storyline_template_id'])
        || trim($source['storyline_template_id']) !== $source['storyline_template_id']))) {
      throw new \UnexpectedValueException('storyline_quest_source_owner_invalid:' . $template_id);
    }
    if (!$this->database->schema()->tableExists(self::OWNER_TABLE)) {
      throw new \LogicException('storyline_quest_owner_storage_unavailable:' . $template_id);
    }
    $rows = $this->database->select(self::OWNER_TABLE, 'o')->fields('o')
      ->condition('template_id', $template_id)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) > 1) {
      throw new \UnexpectedValueException('storyline_quest_owner_record_invalid:' . $template_id);
    }
    $declared = $source['storyline_template_id'] === '' ? NULL : $source['storyline_template_id'];
    if ($rows === []) {
      return ['status' => 'unregistered', 'source_owner' => $declared, 'authority_owner' => NULL];
    }
    $owner = $rows[0];
    $this->assertQuestOwnerRecordValid($template_id, $owner);
    if ((int) $owner['initialized'] === 0) {
      return ['status' => 'unregistered', 'source_owner' => $declared, 'authority_owner' => NULL];
    }
    $authority = $owner['storyline_template_id'];
    $status = $authority !== $declared ? 'mismatch' : ($authority === NULL ? 'unowned' : 'matched');
    return ['status' => $status, 'source_owner' => $declared, 'authority_owner' => $authority];
  }

  /**
   * Records an unchanged current source after an owner-locked revision check.
   *
   * The returned source is history, not an object publication attestation.
   */
  public function recordCurrentStorylineQuestSource(string $template_id, string $version, string $storyline_id, string $expected_hash): array {
    if ($template_id === '' || trim($template_id) !== $template_id
      || $version === '' || trim($version) !== $version
      || $storyline_id === '' || trim($storyline_id) !== $storyline_id
      || preg_match('/^[a-f0-9]{64}$/D', $expected_hash) !== 1) {
      throw new \InvalidArgumentException('storyline_quest_source_reference_invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->assertQuestNotQuarantinedForSourceCapture($template_id);
      $this->lockQuestOwner($template_id, $storyline_id);
      $row = $this->loadQuestRowForSourceHistory($template_id, $version);
      $this->assertQuestOwnerMatches($template_id, $row['storyline_template_id'], $storyline_id);
      $pin = self::questSourcePin($row);
      if (!hash_equals($expected_hash, $pin['snapshot_hash'])) {
        throw new \DomainException('storyline_quest_source_revision_conflict:' . $template_id . ':' . $version);
      }
      $this->recordQuestSource($row);
      return $pin;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Requires available quarantine storage and an unquarantined quest.
   */
  private function assertQuestNotQuarantinedForSourceCapture(string $template_id): void {
    if (!$this->database->schema()->tableExists(self::QUARANTINE_TABLE)) {
      throw new \LogicException('quest_quarantine_storage_unavailable:' . $template_id);
    }
    if ($this->isQuarantined($template_id)) {
      throw new \OutOfBoundsException('quest_template_quarantined:' . $template_id);
    }
  }

  /**
   * Records an exact source while its canonical writer holds the owner lock.
   */
  private function recordQuestSource(array $row): string {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_quest_source_history_transaction_required');
    }
    $pin = self::questSourcePin($row);
    $id = $row['template_id'];
    $version = $row['version'];
    self::requireStorylineQuestSourcePin($id, $pin);
    $encoded = json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $hash = $pin['snapshot_hash'];
    $existing = $this->database->select(self::SOURCE_HISTORY_TABLE, 's')->fields('s')
      ->condition('source_hash', $hash)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($existing === []) {
      $this->database->insert(self::SOURCE_HISTORY_TABLE)->fields([
        'source_hash' => $hash,
        'template_id' => $id,
        'version' => $version,
        'source_data' => $encoded,
        'captured_at' => time(),
      ])->execute();
    }
    $saved = $this->loadRecordedQuestSource($id, $version, $hash);
    if ($saved !== $pin || ($existing !== [] && (count($existing) !== 1 || ($existing[0]['source_data'] ?? NULL) !== $encoded))) {
      throw new \UnexpectedValueException('storyline_quest_source_history_integrity_invalid:' . $id . ':' . $hash);
    }
    return $hash;
  }

  /**
   * Reads one just-written quest row by exact identity.
   */
  private function loadQuestRowForSourceHistory(string $template_id, string $version): array {
    $rows = $this->database->select(self::CANONICAL_TABLE, 'q')->fields('q')
      ->condition('template_id', $template_id)->condition('version', $version)
      ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || ($rows[0]['template_id'] ?? NULL) !== $template_id
      || ($rows[0]['version'] ?? NULL) !== $version) {
      throw new \UnexpectedValueException('storyline_quest_source_history_row_invalid:' . $template_id . ':' . $version);
    }
    return $rows[0];
  }

  /**
   * Requires stored fields to match the writer's intended database values.
   */
  private function assertWrittenQuestSource(array $row, array $fields): void {
    foreach ($fields as $field => $expected) {
      if (!array_key_exists($field, $row)
        || ($expected === NULL ? $row[$field] !== NULL : ($row[$field] === NULL || (string) $row[$field] !== (string) $expected))) {
        throw new \UnexpectedValueException('storyline_quest_source_write_mismatch:' . $row['template_id'] . ':' . $field);
      }
    }
  }

  /**
   * Validates captured quest content without consulting the mutable row.
   *
   * Publication attestation and quarantine decisions remain caller duties.
   */
  public static function requireStorylineQuestSourcePin(string $template_id, array $pin): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if ($template_id === '' || trim($template_id) !== $template_id || !is_array($snapshot) || !is_string($hash)
      || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_quest_source_pin_invalid:' . $template_id);
    }
    $version = $snapshot['version'] ?? NULL;
    $source = $snapshot['source'] ?? NULL;
    if (($snapshot['schema_version'] ?? NULL) !== 'storyline-quest-source-v1'
      || ($snapshot['template_id'] ?? NULL) !== $template_id
      || !is_string($version) || $version === '' || trim($version) !== $version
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
      self::assertStorylineQuestObjectiveShapes($phase->objectives, 'objectives_schema[' . $index . '].objectives');
    }
    return json_decode($source['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Checks JSON shapes before associative decoding conflates objects and lists.
   */
  private static function assertStorylineQuestObjectiveShapes(array $objectives, string $path): void {
    foreach ($objectives as $index => $objective) {
      $objective_path = $path . '[' . $index . ']';
      if (!is_object($objective)) {
        throw new \UnexpectedValueException('storyline_quest_reference_objective_invalid:' . $objective_path);
      }
      foreach (['children', 'objectives', 'sub_objectives'] as $field) {
        if (!property_exists($objective, $field)) {
          continue;
        }
        if (!is_array($objective->{$field})) {
          throw new \UnexpectedValueException('storyline_quest_reference_children_invalid:' . $objective_path . ':' . $field);
        }
        self::assertStorylineQuestObjectiveShapes($objective->{$field}, $objective_path . '.' . $field);
      }
    }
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
    array_push($references, ...self::describeStorylineQuestRewardReferences($template_id, $decoded['rewards_schema'], 'rewards_schema'));
    return $references;
  }

  /**
   * Lists unresolved references in a quest reward payload.
   *
   * This does not validate reward quantities or attest referenced objects.
   */
  public static function describeStorylineQuestRewardReferences(string $template_id, array $rewards, string $path): array {
    $references = [];
    if (array_key_exists('items', $rewards)) {
      $items = $rewards['items'];
      if (!is_array($items)) {
        throw new \UnexpectedValueException('storyline_quest_reference_rewards_invalid:' . $template_id);
      }
      $entries = array_is_list($items) ? $items : [$items];
      foreach ($entries as $index => $entry) {
        $item_path = array_is_list($items) ? $path . '.items[' . $index . ']' : $path . '.items';
        if (is_string($entry)) {
          if (trim($entry) === '') {
            throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $item_path);
          }
          self::appendQuestReference($references, 'item', $item_path, $entry);
        }
        elseif (is_array($entry)) {
          if (isset($entry['item_id']) || isset($entry['id'])) {
            $field = isset($entry['item_id']) ? 'item_id' : 'id';
            if (!is_string($entry[$field]) || trim($entry[$field]) === '') {
              throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $item_path);
            }
            self::appendQuestReference($references, 'item', $item_path . '.' . $field, $entry[$field]);
          }
          elseif (!array_is_list($items) && isset($entry['loot_table'])) {
            if (!is_string($entry['loot_table']) || trim($entry['loot_table']) === '') {
              throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $item_path);
            }
            self::appendQuestReference($references, 'loot_table', $item_path . '.loot_table', $entry['loot_table']);
          }
          else {
            throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $item_path);
          }
        }
        else {
          throw new \UnexpectedValueException('storyline_quest_reference_reward_entry_invalid:' . $template_id . ':' . $item_path);
        }
      }
    }
    if (array_key_exists('reputation', $rewards)) {
      $reputation = $rewards['reputation'];
      if (!is_array($reputation) || !array_is_list($reputation)) {
        throw new \UnexpectedValueException('storyline_quest_reference_reputation_invalid:' . $template_id);
      }
      foreach ($reputation as $index => $entry) {
        if (!is_array($entry) || !is_string($entry['institution'] ?? NULL) || trim($entry['institution']) === '') {
          throw new \UnexpectedValueException('storyline_quest_reference_reputation_entry_invalid:' . $template_id . ':' . $index);
        }
        self::appendQuestReference($references, 'institution', $path . '.reputation[' . $index . '].institution', $entry['institution']);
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
      foreach (['children', 'objectives', 'sub_objectives'] as $field) {
        if (!array_key_exists($field, $objective)) {
          continue;
        }
        if (!is_array($objective[$field]) || !array_is_list($objective[$field])) {
          throw new \UnexpectedValueException('storyline_quest_reference_children_invalid:' . $objective_path . ':' . $field);
        }
        self::collectQuestObjectiveReferences($objective[$field], $objective_path . '.' . $field, $references);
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
      $this->recordQuestSource($row);
      $this->database->update(self::CANONICAL_TABLE)->fields($fields)->condition('id', $row['id'])->execute();
      $written = $this->loadQuestRowForSourceHistory($template_id, $version);
      $this->assertWrittenQuestSource($written, $fields);
      $source_hash = $this->recordQuestSource($written);
      return [
        'template_id' => $template_id,
        'version' => $version,
        'source_hash' => $source_hash,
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
    return $this->writeQuestRecord($record, $create_only, FALSE, FALSE, $hash, $serialized_fields, TRUE);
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

  private function writeQuestRecord(array $record, bool $create_only, bool $owner_required, bool $objectives_required, ?string $contract_hash = NULL, array $serialized_fields = [], bool $allow_published_replay = FALSE): array {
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
    $published = $this->loadPublishedQuestSource($template_id, $version);
    if ($published !== NULL && !$allow_published_replay) {
      throw new \DomainException('quest_published_version_immutable:' . $template_id . ':' . $version);
    }
    $existing = $this->database->select(self::CANONICAL_TABLE, 'q')
      ->fields('q')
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
      if ($this->database->schema()->tableExists(self::PUBLICATION_TABLE)) {
        $latest_publication = $this->loadLatestPublishedQuestPublication($template_id);
        if ($latest_publication !== NULL) {
          return [
            'template_id' => $template_id,
            'version' => $latest_publication['version'],
            'source_hash' => $latest_publication['source_hash'],
            'created' => FALSE,
          ];
        }
      }
      $latest_row = NULL;
      foreach ($existing as $row) {
        if (!is_string($row['version'] ?? NULL)
          || preg_match('/^\d+\.\d+\.\d+$/D', $row['version']) !== 1) {
          throw new \UnexpectedValueException('storyline_quest_record_version_invalid:' . $template_id);
        }
        if ($latest_row === NULL || version_compare($row['version'], $latest_row['version'], '>')) {
          $latest_row = $row;
        }
      }
      $source_hash = $this->recordQuestSource($latest_row);
      return [
        'template_id' => $template_id,
        'version' => $latest_row['version'],
        'source_hash' => $source_hash,
        'created' => FALSE,
      ];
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
      'gm_notes' => (string) ($record['gm_notes'] ?? ''),
      'updated_at' => $now,
    ];
    if ($published !== NULL) {
      foreach ($fields as $field => $value) {
        if (in_array($field, ['updated_at', 'contract_hash'], TRUE)) {
          continue;
        }
        $previous = $published[$field] ?? NULL;
        if ($field === 'gm_notes') {
          if ((string) ($previous ?? '') !== (string) ($value ?? '')) {
            throw new \DomainException('quest_published_version_immutable:' . $template_id . ':' . $version);
          }
          continue;
        }
        if (in_array($field, ['tags', 'prerequisites', 'objectives_schema', 'rewards_schema', 'story_impact'], TRUE)) {
          $previous = $encode(json_decode((string) $previous, FALSE, 512, JSON_THROW_ON_ERROR));
          $value = $encode(json_decode((string) $value, FALSE, 512, JSON_THROW_ON_ERROR));
        }
        if ($previous !== $value && !($previous !== NULL && $value !== NULL && !is_array($previous) && !is_array($value) && (string) $previous === (string) $value)) {
          throw new \DomainException('quest_published_version_immutable:' . $template_id . ':' . $version);
        }
      }
      return [
        'template_id' => $template_id,
        'version' => $version,
        'created' => FALSE,
        'published_replay' => TRUE,
        'contract_hash' => $contract_hash,
      ];
    }
    $insert_fields = $fields + ['template_id' => $template_id, 'version' => $version, 'created_at' => $now];
    if ($version_row === NULL) {
      $this->database->insert(self::CANONICAL_TABLE)->fields($insert_fields)->execute();
    }
    else {
      $this->recordQuestSource($version_row);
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

    $written = $this->loadQuestRowForSourceHistory($template_id, $version);
    $this->assertWrittenQuestSource($written, $version_row === NULL ? $insert_fields : $fields);
    $source_hash = $this->recordQuestSource($written);
    $receipt = ['template_id' => $template_id, 'version' => $version, 'source_hash' => $source_hash, 'created' => $existing === []];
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
