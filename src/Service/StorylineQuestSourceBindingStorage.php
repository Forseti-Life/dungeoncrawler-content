<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Exception\StorylineSyncContractException;

/**
 * Binds a quest instance to recorded source history, not publication.
 */
final class StorylineQuestSourceBindingStorage {

  public const TABLE = 'dc_storyline_quest_source_bindings';
  public const MARKER = 'storyline_quest_source_binding';
  public const GOAL_RUNTIME_SOURCE_VERSION = 'goal-runtime-v2';
  public const INSTANCE_SOURCE_FIELDS = [
    'quest_name', 'quest_description', 'quest_type', 'generated_objectives',
    'generated_rewards', 'giver_npc_id', 'location_id', 'storyline_id',
    'storyline_chapter_id', 'storyline_scene_id', 'contract_hash',
  ];

  public function __construct(private readonly Connection $database) {}

  /**
   * Creates a unique instance marker for an exact recorded source.
   */
  public static function newMarker(
    string $source_hash,
    array $instance,
    ?array $institution_sources = NULL,
    ?array $objective_type_source = NULL,
    ?array $label_source = NULL,
    ?array $goal_source = NULL,
    ?string $instance_source_version = NULL,
  ): array {
    if (preg_match('/^[a-f0-9]{64}$/D', $source_hash) !== 1) {
      throw new \InvalidArgumentException('storyline_quest_binding_source_hash_invalid');
    }
    if ($instance_source_version !== NULL && $instance_source_version !== self::GOAL_RUNTIME_SOURCE_VERSION) {
      throw new \InvalidArgumentException('storyline_quest_binding_source_version_invalid');
    }
    $source = self::instanceSource($instance, $instance_source_version);
    if ($instance_source_version !== NULL && $goal_source === NULL) {
      throw new \UnexpectedValueException('storyline_quest_binding_goal_source_missing');
    }
    $marker = [
      'source_hash' => $source_hash,
      'instance_token' => bin2hex(random_bytes(32)),
      'instance_source_hash' => self::sourceHash($source),
      'institution_sources_hash' => self::sourceHash($institution_sources),
      'objective_type_source_hash' => self::sourceHash($objective_type_source),
      'label_source_hash' => self::sourceHash($label_source),
      'goal_source_hash' => self::sourceHash($goal_source),
    ];
    if ($instance_source_version !== NULL) {
      $marker['instance_source_version'] = $instance_source_version;
    }
    return $marker;
  }

  /**
   * Records a binding for a marked instance inside its creation transaction.
   *
   * Goal captures verify generation consistency only. The caller must attest
   * publication, quarantine and campaign-to-storyline mapping separately.
   */
  public function record(
    int $row_id,
    CanonicalQuestTemplateService $quests,
    QuestValidatorService $validator,
    ?array $institution_sources = NULL,
    ?array $objective_type_source = NULL,
    ?array $label_source = NULL,
    ?ObjectiveTypeService $objective_types = NULL,
    ?StateValidationService $validation = NULL,
    ?array $goal_source = NULL,
    ?QuestGeneratorService $generator = NULL,
  ): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('storyline_quest_binding_transaction_required');
    }
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      throw new \RuntimeException('storyline_quest_binding_storage_unavailable');
    }
    $row = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')->condition('id', $row_id)->forUpdate()->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \UnexpectedValueException('storyline_quest_binding_instance_missing:' . $row_id);
    }
    $marker = $this->marker($row);
    if ($marker === NULL) {
      throw new \UnexpectedValueException('storyline_quest_binding_marker_missing:' . $row_id);
    }
    if (($marker['instance_source_version'] ?? NULL) === self::GOAL_RUNTIME_SOURCE_VERSION
      && $goal_source === NULL) {
      throw new \UnexpectedValueException('storyline_quest_binding_goal_source_missing');
    }
    $binding = [
      'campaign_quest_id' => $row_id,
      'campaign_id' => (int) ($row['campaign_id'] ?? 0),
      'quest_id' => $row['quest_id'] ?? NULL,
      'template_id' => $row['source_template_id'] ?? NULL,
      'template_version' => $row['template_version'] ?? NULL,
      'source_hash' => $marker['source_hash'],
      'instance_token' => $marker['instance_token'],
      'instance_source_hash' => $marker['instance_source_hash'],
      'captures_hash' => self::captureHash($marker),
      'institution_sources_data' => self::encodeSource($institution_sources),
      'objective_type_source_data' => self::encodeSource($objective_type_source),
      'label_source_data' => self::encodeSource($label_source),
      'goal_source_data' => self::encodeSource($goal_source),
    ];
    $this->assertMatches($row, $binding, $marker);
    $quest_source = $quests->describeRecordedStorylineQuestSource($binding['template_id'], $binding['template_version'], $binding['source_hash']);
    $validator->assertStorylineInstitutionPrerequisiteSources(
      CanonicalQuestTemplateService::storylineQuestPrerequisites($binding['template_id'], $quest_source),
      $institution_sources,
    );
    $phases = CanonicalQuestTemplateService::storylineQuestObjectivePhases($binding['template_id'], $quest_source);
    try {
      $runtime_phases = json_decode((string) ($row['generated_objectives'] ?? ''), FALSE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_quest_binding_objectives_invalid:' . $row_id, 0, $exception);
    }
    if (!is_array($runtime_phases)) {
      throw new \UnexpectedValueException('storyline_quest_binding_objectives_invalid:' . $row_id);
    }
    if ($objective_type_source === NULL && ($phases !== [] || $runtime_phases !== [])) {
      throw new \UnexpectedValueException('storyline_quest_binding_objective_source_missing:' . $row_id);
    }
    if ($objective_type_source !== NULL) {
      if ($objective_types === NULL || $validation === NULL) {
        throw new \LogicException('storyline_quest_binding_objective_validator_missing:' . $row_id);
      }
      $objective_types->withStorylineObjectiveTypeSource($objective_type_source, $validation);
    }
    if ($label_source !== NULL) {
      QuestGeneratorService::requireStorylineQuestLabelSourcePin(
        $binding['template_id'], $binding['template_version'], $binding['source_hash'], $label_source,
      );
    }
    if ($goal_source !== NULL) {
      $definition = $goal_source['definition'] ?? NULL;
      $goal_pin = $goal_source['goal_pin'] ?? NULL;
      $runtime_storyline_id = $goal_source['runtime_storyline_id'] ?? NULL;
      if (!is_array($definition) || !is_array($goal_pin)
        || !is_string($runtime_storyline_id) || $runtime_storyline_id === ''
        || trim($runtime_storyline_id) !== $runtime_storyline_id
        || ($row['storyline_id'] ?? NULL) !== $runtime_storyline_id) {
        throw new \UnexpectedValueException('storyline_quest_binding_goal_source_invalid:' . $row_id);
      }
      if ($generator === NULL) {
        throw new \LogicException('storyline_quest_binding_goal_validator_missing:' . $row_id);
      }
      $storyline_goal = QuestGoalContract::requireStorylineGoalSource(
        $definition, $binding['template_id'], $quest_source, $goal_pin,
      );
      $generator->assertPinnedInitialQuestGoal($binding['template_id'], $quest_source, $row, $storyline_goal);
    }
    $this->database->insert(self::TABLE)->fields($binding)->execute();
    $saved_row = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')->condition('id', $row_id)->forUpdate()->execute()->fetchAssoc();
    if (!is_array($saved_row) || $this->marker($saved_row) !== $marker) {
      throw new \UnexpectedValueException('storyline_quest_binding_write_invalid:' . $row_id);
    }
    $this->assertMatches($saved_row, $binding, $marker);
    $saved = $this->find($saved_row);
    if ($saved === NULL || $saved['source_hash'] !== $binding['source_hash']
      || $saved['instance_token'] !== $binding['instance_token']
      || $saved['instance_source_hash'] !== $binding['instance_source_hash']
      || $saved['captures_hash'] !== $binding['captures_hash']
      || $saved['institution_sources_data'] !== $binding['institution_sources_data']
      || $saved['objective_type_source_data'] !== $binding['objective_type_source_data']
      || $saved['label_source_data'] !== $binding['label_source_data']
      || $saved['goal_source_data'] !== $binding['goal_source_data']) {
      throw new \UnexpectedValueException('storyline_quest_binding_write_invalid:' . $row_id);
    }
    $quests->describeRecordedStorylineQuestSource($binding['template_id'], $binding['template_version'], $binding['source_hash']);
  }

  /**
   * Finds and validates a binding, rejecting an orphaned instance marker.
   */
  public function find(array $instance): ?array {
    $marker = $this->marker($instance);
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      if ($marker !== NULL) {
        throw new \RuntimeException('storyline_quest_binding_storage_unavailable');
      }
      return NULL;
    }
    $row_id = (int) ($instance['id'] ?? 0);
    if ($row_id <= 0) {
      if ($marker !== NULL) {
        throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $row_id);
      }
      return NULL;
    }
    $rows = $this->database->select(self::TABLE, 'b')->fields('b')
      ->condition('campaign_quest_id', $row_id)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      if ($marker !== NULL) {
        throw new \UnexpectedValueException('storyline_quest_binding_missing:' . $row_id);
      }
      return NULL;
    }
    if (count($rows) !== 1 || $marker === NULL) {
      throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $row_id);
    }
    $this->assertMatches($instance, $rows[0], $marker);
    foreach (['institution_sources', 'objective_type_source', 'label_source', 'goal_source'] as $name) {
      try {
        $decoded = json_decode($rows[0][$name . '_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $exception) {
        throw new \UnexpectedValueException('storyline_quest_binding_source_invalid:' . $row_id . ':' . $name, 0, $exception);
      }
      if ($decoded !== NULL && !is_array($decoded)) {
        throw new \UnexpectedValueException('storyline_quest_binding_source_invalid:' . $row_id . ':' . $name);
      }
      $rows[0][$name] = $decoded;
    }
    return $rows[0];
  }

  /**
   * Rejects bound quests until their runtime inputs are composed.
   */
  public function assertRuntimeCompositionReady(array $instance): void {
    $campaign_id = (int) ($instance['campaign_id'] ?? 0);
    $quest_id = (string) ($instance['quest_id'] ?? '');
    try {
      $binding = $this->find($instance);
    }
    catch (\RuntimeException | \JsonException $exception) {
      throw new StorylineSyncContractException(sprintf(
        'Quest source binding invalid (campaign=%d, quest=%s): %s',
        $campaign_id,
        $quest_id,
        $exception->getMessage()
      ), 0, $exception);
    }
    if ($binding !== NULL) {
      throw new StorylineSyncContractException(sprintf(
        'Quest runtime composition is not ready for source-bound quest (campaign=%d, quest=%s).',
        $campaign_id,
        $quest_id
      ));
    }
  }

  /**
   * Blocks deletion before it can orphan or detach uncomposed sources.
   */
  public function assertCampaignDeletionReady(int $campaign_id): void {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('storyline_campaign_deletion_identity_invalid');
    }
    (new StorylineActorSourceBindingStorage($this->database))
      ->assertCampaignInventoryCompositionReady($campaign_id);
    if ($this->database->schema()->tableExists('dc_campaign_quests')) {
      $rows = $this->database->select('dc_campaign_quests', 'q')
        ->fields('q')->condition('campaign_id', $campaign_id)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $this->assertRuntimeCompositionReady($row);
      }
    }
    if ($this->database->schema()->tableExists(self::TABLE)) {
      $orphan = $this->database->select(self::TABLE, 'b')->fields('b', ['campaign_quest_id'])
        ->condition('campaign_id', $campaign_id)->range(0, 1)->execute()->fetchField();
      if ($orphan !== FALSE) {
        throw new \LogicException('storyline_quest_binding_deletion_unavailable:' . $orphan);
      }
    }
  }

  /**
   * Reserves binding markers for an eventual transactional binding writer.
   */
  public static function assertMarkerNotSupplied(mixed $data): void {
    if (is_string($data)) {
      try {
        $data = json_decode($data, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $exception) {
        throw new \UnexpectedValueException('storyline_quest_binding_marker_data_invalid', 0, $exception);
      }
    }
    if (is_object($data)) {
      $data = (array) $data;
    }
    if (is_array($data) && array_key_exists(self::MARKER, $data)) {
      throw new \DomainException('storyline_quest_binding_marker_write_forbidden');
    }
  }

  /**
   * Encodes the capture consistently for storage and hashing.
   */
  private static function encodeSource(?array $sources): string {
    return json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
  }

  /**
   * Hashes one captured source without attesting publication.
   */
  public static function sourceHash(?array $source): string {
    return hash('sha256', self::encodeSource($source));
  }

  /**
   * Anchors all capture hashes in the binding independently of the marker.
   */
  private static function captureHash(array $marker): string {
    $hashes = [];
    foreach (['institution_sources', 'objective_type_source', 'label_source', 'goal_source'] as $name) {
      $hashes[$name] = $marker[$name . '_hash'];
    }
    return self::sourceHash($hashes);
  }

  /**
   * Selects immutable generated inputs and the still-uncomposed goal.
   */
  private static function instanceSource(array $instance, ?string $version = NULL): array {
    $source = [];
    if ($version !== NULL) {
      if ($version !== self::GOAL_RUNTIME_SOURCE_VERSION) {
        throw new \UnexpectedValueException('storyline_quest_binding_source_version_invalid');
      }
      $source['instance_source_version'] = $version;
    }
    foreach (['quest_name', 'quest_description', 'quest_type', 'generated_objectives', 'generated_rewards'] as $name) {
      if (!is_string($instance[$name] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_quest_binding_instance_source_invalid:' . $name);
      }
      $source[$name] = $instance[$name];
    }
    foreach (['location_id', 'storyline_id', 'storyline_chapter_id', 'storyline_scene_id', 'contract_hash'] as $name) {
      if (!array_key_exists($name, $instance) || ($instance[$name] !== NULL && !is_string($instance[$name]))) {
        throw new \UnexpectedValueException('storyline_quest_binding_instance_source_invalid:' . $name);
      }
      $source[$name] = $instance[$name];
    }
    $giver = $instance['giver_npc_id'] ?? NULL;
    if (!array_key_exists('giver_npc_id', $instance)
      || ($giver !== NULL && (!is_int($giver) && (!is_string($giver)
        || preg_match('/^-?(0|[1-9][0-9]*)$/D', $giver) !== 1 || (string) (int) $giver !== $giver)))) {
      throw new \UnexpectedValueException('storyline_quest_binding_instance_source_invalid:giver_npc_id');
    }
    $source['giver_npc_id'] = $giver === NULL ? NULL : (int) $giver;
    try {
      $data = json_decode((string) ($instance['quest_data'] ?? ''), FALSE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_quest_binding_instance_source_invalid:quest_data', 0, $exception);
    }
    if (!$data instanceof \stdClass) {
      throw new \UnexpectedValueException('storyline_quest_binding_instance_source_invalid:quest_data');
    }
    foreach (['variables', 'party_level', 'difficulty', 'goal'] as $name) {
      $source[$name . '_present'] = property_exists($data, $name);
      if ($source[$name . '_present']) {
        $source[$name] = $name === 'goal' && $version === self::GOAL_RUNTIME_SOURCE_VERSION
          ? self::authoredGoal($data->goal, $instance)
          : $data->$name;
      }
    }
    return $source;
  }

  /**
   * Validates runtime state and retains the exact authored JSON shape.
   */
  private static function authoredGoal(mixed $goal, array $instance): \stdClass {
    $id = (int) ($instance['id'] ?? 0);
    if (!$goal instanceof \stdClass
      || !isset($goal->approaches) || !is_array($goal->approaches)
      || !isset($goal->revealed) || !is_array($goal->revealed)
      || !property_exists($goal, 'resolved')
      || ($goal->resolved !== NULL && !$goal->resolved instanceof \stdClass)) {
      throw new \UnexpectedValueException('storyline_quest_binding_goal_runtime_invalid:' . $id);
    }
    foreach ($goal->approaches as $approach) {
      if (!$approach instanceof \stdClass) {
        throw new \UnexpectedValueException('storyline_quest_binding_goal_runtime_invalid:' . $id);
      }
    }
    try {
      $decoded = json_decode(json_encode($goal, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
      $phases = json_decode((string) ($instance['generated_objectives'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($phases) || !array_is_list($phases)) {
        throw new \DomainException('quest_goal_runtime_invalid');
      }
      QuestGoalContract::assertValid($decoded, $phases);
      QuestGoalContract::assertRuntimeState($decoded);
    }
    catch (\JsonException | \DomainException $exception) {
      throw new \UnexpectedValueException('storyline_quest_binding_goal_runtime_invalid:' . $id, 0, $exception);
    }
    $definition = clone $goal;
    unset($definition->revealed, $definition->resolved);
    return $definition;
  }

  /**
   * Validates a present source-binding marker.
   */
  private function marker(array $instance): ?array {
    $encoded = $instance['quest_data'] ?? NULL;
    if ($encoded === NULL || $encoded === '') {
      return NULL;
    }
    if (!is_string($encoded)) {
      throw new \UnexpectedValueException('storyline_quest_binding_marker_data_invalid');
    }
    try {
      $object = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
      $data = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_quest_binding_marker_data_invalid', 0, $exception);
    }
    if (!$object instanceof \stdClass || !is_array($data)) {
      throw new \UnexpectedValueException('storyline_quest_binding_marker_data_invalid');
    }
    if (!array_key_exists(self::MARKER, $data)) {
      return NULL;
    }
    $marker = $data[self::MARKER];
    $version = is_array($marker) ? ($marker['instance_source_version'] ?? NULL) : NULL;
    if (!is_array($marker) || count($marker) !== ($version === NULL ? 7 : 8)
      || ($version !== NULL && $version !== self::GOAL_RUNTIME_SOURCE_VERSION)
      || !is_string($marker['source_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['source_hash']) !== 1
      || !is_string($marker['instance_token'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['instance_token']) !== 1
      || !is_string($marker['instance_source_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['instance_source_hash']) !== 1
      || !is_string($marker['institution_sources_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['institution_sources_hash']) !== 1
      || !is_string($marker['objective_type_source_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['objective_type_source_hash']) !== 1
      || !is_string($marker['label_source_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['label_source_hash']) !== 1
      || !is_string($marker['goal_source_hash'] ?? NULL)
      || preg_match('/^[a-f0-9]{64}$/D', $marker['goal_source_hash']) !== 1) {
      throw new \UnexpectedValueException('storyline_quest_binding_marker_invalid:' . (string) ($instance['id'] ?? ''));
    }
    return $marker;
  }

  /**
   * Requires the binding, marker and instance identities to agree.
   */
  private function assertMatches(array $instance, array $binding, array $marker): void {
    $id = (int) ($instance['id'] ?? 0);
    if ($id <= 0 || (int) ($binding['campaign_quest_id'] ?? 0) !== $id
      || (int) ($instance['campaign_id'] ?? 0) <= 0
      || (int) ($binding['campaign_id'] ?? 0) !== (int) $instance['campaign_id']) {
      throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $id);
    }
    foreach (['quest_id' => 'quest_id', 'source_template_id' => 'template_id', 'template_version' => 'template_version'] as $row_key => $binding_key) {
      $value = $instance[$row_key] ?? NULL;
      if (!is_string($value) || $value === '' || trim($value) !== $value
        || ($binding[$binding_key] ?? NULL) !== $value) {
        throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $id);
      }
    }
    if (($binding['source_hash'] ?? NULL) !== $marker['source_hash']
      || ($binding['instance_token'] ?? NULL) !== $marker['instance_token']
      || ($binding['instance_source_hash'] ?? NULL) !== $marker['instance_source_hash']
      || !is_string($binding['captures_hash'] ?? NULL)
      || !hash_equals($binding['captures_hash'], self::captureHash($marker))
      || !hash_equals($marker['instance_source_hash'], self::sourceHash(self::instanceSource($instance, $marker['instance_source_version'] ?? NULL)))) {
      throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $id);
    }
    foreach (['institution_sources', 'objective_type_source', 'label_source', 'goal_source'] as $name) {
      $data = $binding[$name . '_data'] ?? NULL;
      if (!is_string($data) || !hash_equals($marker[$name . '_hash'], hash('sha256', $data))) {
        throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $id);
      }
    }
  }

}
