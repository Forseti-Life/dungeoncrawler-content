<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for validating quest prerequisites and availability.
 *
 * Handles:
 * - Checking if character meets quest prerequisites
 * - Validating level requirements
 * - Checking completed quest requirements
 * - Verifying reputation requirements
 * - Checking item requirements
 */
class QuestValidatorService {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * Logger instance.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Constructs a QuestValidatorService object.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService $canonicalQuestTemplates
   *   The authority for current canonical quest rows.
   */
  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    protected CanonicalQuestTemplateService $canonicalQuestTemplates,
    protected ?InstitutionMembershipService $institutionMembership = NULL,
    protected ?InstitutionLibraryService $institutionLibrary = NULL
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
  }

  /**
   * Check if character meets quest prerequisites.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int $character_id
   *   Character ID.
   * @param array|null $quest_source_pin
   *   Captured quest source; callers must verify publication and quarantine.
   * @param array|null $institution_sources
   *   Captured institution roots and sources. Required for pinned reputation
   *   prerequisites; callers must verify publication and quarantine.
   *
   * @return array
   *   [
   *     'valid' => bool,
   *     'missing' => array of missing prerequisites
   *   ]
   */
  public function validatePrerequisites(
    int $campaign_id,
    string $quest_id,
    int $character_id,
    ?array $quest_source_pin = NULL,
    ?array $institution_sources = NULL
  ): array {
    $strict_binding = FALSE;
    try {
      // Load quest
      $quest = $this->loadQuest($campaign_id, $quest_id);
      if (empty($quest)) {
        if ($quest_source_pin === NULL && $institution_sources !== NULL) {
          throw new \InvalidArgumentException('storyline_quest_institution_sources_require_quest_pin');
        }
        return ['valid' => FALSE, 'missing' => ['quest_not_found']];
      }

      $strict_binding = TRUE;
      $binding = (new StorylineQuestSourceBindingStorage($this->database))->find($quest);
      if ($binding !== NULL) {
        if (($quest['quest_id'] ?? NULL) !== $quest_id || (int) ($quest['campaign_id'] ?? 0) !== $campaign_id) {
          throw new \UnexpectedValueException('storyline_quest_binding_identity_invalid:' . $quest_id);
        }
        if ($quest_source_pin !== NULL) {
          CanonicalQuestTemplateService::requireStorylineQuestSourcePin($binding['template_id'], $quest_source_pin);
          if (!hash_equals($binding['source_hash'], $quest_source_pin['snapshot_hash'])) {
            throw new \UnexpectedValueException('storyline_quest_prerequisite_binding_mismatch:' . $quest_id);
          }
        }
        if ($institution_sources !== NULL
          && !hash_equals(
            hash('sha256', $binding['institution_sources_data']),
            StorylineQuestSourceBindingStorage::sourceHash($institution_sources),
          )) {
          throw new \UnexpectedValueException('storyline_quest_institution_binding_mismatch:' . $quest_id);
        }
        $institution_sources = $binding['institution_sources'];
        $quest_source_pin = $this->canonicalQuestTemplates->describeRecordedStorylineQuestSource(
          $binding['template_id'], $binding['template_version'], $binding['source_hash'],
        );
      }
      $strict_binding = $binding !== NULL;
      if ($quest_source_pin === NULL && $institution_sources !== NULL) {
        throw new \InvalidArgumentException('storyline_quest_institution_sources_require_quest_pin');
      }
      if ($quest_source_pin !== NULL) {
        $template_id = $quest['source_template_id'] ?? NULL;
        $version = $quest['template_version'] ?? NULL;
        if (!is_string($template_id) || $template_id === '' || trim($template_id) !== $template_id
          || !is_string($version) || $version === '' || trim($version) !== $version) {
          throw new \UnexpectedValueException('storyline_quest_prerequisite_source_missing');
        }
        $template = CanonicalQuestTemplateService::requireStorylineQuestSourcePin($template_id, $quest_source_pin);
        if (($template['version'] ?? NULL) !== $version) {
          throw new \UnexpectedValueException('storyline_quest_prerequisite_version_mismatch:' . $template_id);
        }
        $prerequisites = CanonicalQuestTemplateService::storylineQuestPrerequisites($template_id, $quest_source_pin);
      }
      else {
        // Published versions resolve through the canonical quest authority.
        $version = trim((string) ($quest['template_version'] ?? ''));
        $template = $this->canonicalQuestTemplates->requireCampaignQuestTemplateRow(
          $campaign_id,
          (string) ($quest['storyline_id'] ?? ''),
          (string) ($quest['source_template_id'] ?? ''),
          $version !== '' ? $version : NULL
        );

        $raw_prerequisites = trim((string) ($template['prerequisites'] ?? ''));
        if ($raw_prerequisites === '') {
          return ['valid' => TRUE, 'missing' => []];
        }
        $prerequisites = json_decode($raw_prerequisites, TRUE);
        if (!is_array($prerequisites)) {
          return ['valid' => FALSE, 'missing' => ['invalid_prerequisites_payload']];
        }
      }
      if ($prerequisites === []) {
        return ['valid' => TRUE, 'missing' => []];
      }

      $missing = [];
      $character = $this->loadCharacter($campaign_id, $character_id);
      if (empty($character)) {
        return ['valid' => FALSE, 'missing' => ['character_not_found']];
      }

      // Check level requirement (supports level_min and level_max).
      if (isset($prerequisites['level_min']) || isset($prerequisites['level_max'])) {
        $min_level = isset($prerequisites['level_min']) ? (int) $prerequisites['level_min'] : 1;
        $max_level = isset($prerequisites['level_max']) ? (int) $prerequisites['level_max'] : PHP_INT_MAX;
        if ($min_level < 1 || $max_level < $min_level) {
          return ['valid' => FALSE, 'missing' => ['invalid_level_prerequisite']];
        }
        if (!$this->checkLevelRequirement((int) ($character['level'] ?? 0), $min_level, $max_level)) {
          $missing[] = $max_level === PHP_INT_MAX
            ? "Level {$min_level}+ required"
            : "Level {$min_level}-{$max_level} required";
        }
      }

      // Check completed quests
      if (!empty($prerequisites['completed_quests'])) {
        $required_quests = $this->normalizeStringList($prerequisites['completed_quests']);
        if ($required_quests === []) {
          return ['valid' => FALSE, 'missing' => ['invalid_completed_quests_prerequisite']];
        }
        $completed_missing = $this->checkCompletedQuests(
          $campaign_id,
          $character_id,
          $required_quests
        );
        $missing = array_merge($missing, $completed_missing);
      }

      // Check reputation
      if (!empty($prerequisites['reputation'])) {
        $reputation_missing = $this->checkReputationRequirements(
          $campaign_id,
          $character_id,
          is_array($prerequisites['reputation']) ? $prerequisites['reputation'] : [],
          $quest_source_pin !== NULL,
          $institution_sources
        );
        $missing = array_merge($missing, $reputation_missing);
      }

      // Check items
      if (!empty($prerequisites['items'])) {
        $item_missing = $this->checkItemRequirements(
          $campaign_id,
          $character_id,
          is_array($prerequisites['items']) ? $prerequisites['items'] : []
        );
        $missing = array_merge($missing, $item_missing);
      }

      return [
        'valid' => empty($missing),
        'missing' => $missing,
      ];
    }
    catch (\Exception $e) {
      if ($quest_source_pin !== NULL || $strict_binding || $institution_sources !== NULL) {
        throw $e;
      }
      $this->logger->error('Prerequisite validation failed: @error', ['@error' => $e->getMessage()]);
      return ['valid' => FALSE, 'missing' => ['validation_error: ' . $e->getMessage()]];
    }
  }

  /**
   * Check level requirements.
   *
   * @param int $character_level
   *   Character level.
   * @param int $min_level
   *   Minimum level.
   * @param int $max_level
   *   Maximum level.
   *
   * @return bool
   *   TRUE if level is within range.
   */
  protected function checkLevelRequirement(
    int $character_level,
    int $min_level,
    int $max_level
  ): bool {
    return $character_level >= $min_level && $character_level <= $max_level;
  }

  /**
   * Check completed quest requirements.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param int $character_id
   *   Character ID.
   * @param array $required_quests
   *   Required quest IDs.
   *
   * @return array
   *   Missing quest completions.
   */
  protected function checkCompletedQuests(
    int $campaign_id,
    int $character_id,
    array $required_quests
  ): array {
    $missing = [];

    foreach ($required_quests as $required_quest_id) {
      $completed = $this->database->select('dc_campaign_quest_progress', 'qp')
        ->condition('campaign_id', $campaign_id)
        ->condition('quest_id', $required_quest_id)
        ->condition('character_id', $character_id)
        ->condition('completed_at', NULL, 'IS NOT NULL')
        ->countQuery()
        ->execute()
        ->fetchField();

      if ($completed == 0) {
        $missing[] = "Quest required: $required_quest_id";
      }
    }

    return $missing;
  }

  /**
   * Check reputation requirements.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param int $character_id
   *   Character ID.
   * @param array $reputation_requirements
   *   Reputation requirements.
   * @param bool $pinned
   *   Whether the quest source is pinned.
   * @param array|null $institution_sources
   *   Captured institution roots and sources.
   *
   * @return array
   *   Missing reputation.
   */
  protected function checkReputationRequirements(
    int $campaign_id,
    int $character_id,
    array $reputation_requirements,
    bool $pinned,
    ?array $institution_sources,
  ): array {
    // Reputation is the character's standing with an institution: the
    // actor-held institution sentiment the institution framework stores.
    if ($this->institutionMembership === NULL || (!$pinned && $this->institutionLibrary === NULL)) {
      throw new \RuntimeException('Quest reputation prerequisites require the institution membership and library services.');
    }
    if ($pinned && $institution_sources === NULL) {
      throw new \UnexpectedValueException('storyline_quest_institution_sources_missing');
    }
    if (!array_is_list($reputation_requirements) || $reputation_requirements === []) {
      return ['invalid_reputation_prerequisite'];
    }
    $character = $this->loadCharacter($campaign_id, $character_id);
    $instance_id = trim((string) ($character['instance_id'] ?? ''));
    if ($instance_id === '') {
      return [sprintf('Character %d is not an actor of campaign %d.', $character_id, $campaign_id)];
    }
    $standing = [];
    foreach ($this->institutionMembership->listActorInstitutionSentiments($campaign_id, 'campaign_character', $instance_id) as $sentiment) {
      $standing[(string) $sentiment['target_id']] = (int) $sentiment['score'];
    }
    $missing = [];
    foreach ($reputation_requirements as $requirement) {
      if (!is_array($requirement) || !is_string($requirement['institution'] ?? NULL) || !is_int($requirement['minimum'] ?? NULL)) {
        return ['invalid_reputation_prerequisite'];
      }
      $record = $pinned
        ? InstitutionLibraryService::requireStorylineInstitutionReference($requirement['institution'], $institution_sources)
        : $this->institutionLibrary->loadByReference($requirement['institution']);
      if ($record === NULL) {
        return [sprintf('Reputation prerequisite names "%s", which is not in the institution library.', $requirement['institution'])];
      }
      $current = $standing[(string) $record['librarySubjectId']] ?? 0;
      if ($current < $requirement['minimum']) {
        $missing[] = sprintf('Standing with %s requires %d (current %d)', (string) $record['canonicalLabel'], $requirement['minimum'], $current);
      }
    }

    return $missing;
  }

  /**
   * Check item requirements.
   *
   * @param int $character_id
   *   Character ID.
   * @param array $required_items
   *   Required items.
   *
   * @return array
   *   Missing items.
   */
  protected function checkItemRequirements(
    int $campaign_id,
    int $character_id,
    array $required_items
  ): array {
    $requirements = $this->normalizeItemRequirements($required_items);
    if ($requirements === []) {
      return ['invalid_item_prerequisite'];
    }

    if (!$this->database->schema()->tableExists('dc_campaign_item_instances')) {
      return array_map(static fn(array $requirement): string => sprintf(
        'Item prerequisite unavailable: %s x%d',
        $requirement['item_id'],
        $requirement['quantity']
      ), $requirements);
    }

    $missing = [];
    foreach ($requirements as $requirement) {
      $item_id = $requirement['item_id'];
      $required_quantity = $requirement['quantity'];

      $quantity_owned = (int) $this->database->select('dc_campaign_item_instances', 'i')
        ->addExpression('COALESCE(SUM(i.quantity), 0)', 'quantity_owned')
        ->condition('campaign_id', $campaign_id)
        ->condition('location_ref', (string) $character_id)
        ->condition('item_id', $item_id)
        ->execute()
        ->fetchField();

      $this->logger->debug('Checking item @item for character @char (required @required, owned @owned)', [
        '@item' => $item_id,
        '@char' => $character_id,
        '@required' => $required_quantity,
        '@owned' => $quantity_owned,
      ]);

      if ($quantity_owned < $required_quantity) {
        $missing[] = sprintf(
          'Item required: %s x%d (owned %d)',
          $item_id,
          $required_quantity,
          $quantity_owned
        );
      }
    }

    return $missing;
  }

  /**
   * Load quest.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   *
   * @return array|null
   *   Quest data or NULL.
   */
  protected function loadQuest(int $campaign_id, string $quest_id): ?array {
    $result = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest_id)
      ->execute()
      ->fetchAssoc();

    return $result ?: NULL;
  }

  /**
   * Load character.
   *
   * @param int $character_id
   *   Character ID.
   *
   * @return array|null
   *   Character data or NULL.
   */
  protected function loadCharacter(int $campaign_id, int $character_id): ?array {
    $result = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'instance_id', 'level', 'character_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $character_id)
      ->execute()
      ->fetchAssoc();

    return $result ?: NULL;
  }

  /**
   * Checks that captured institutions cover a quest's prerequisite references.
   *
   * This validates captured inputs, not publication or quarantine.
   */
  public function assertStorylineInstitutionPrerequisiteSources(array $prerequisites, ?array $sources): void {
    foreach ($this->describePrerequisiteReferences($prerequisites) as $reference) {
      if ($reference['kind'] !== 'institution') {
        continue;
      }
      if ($sources === NULL) {
        throw new \UnexpectedValueException('storyline_quest_institution_sources_missing');
      }
      InstitutionLibraryService::requireStorylineInstitutionReference($reference['value'], $sources);
    }
  }

  /**
   * Describes prerequisite references using the runtime normalization rules.
   *
   * Completed quest IDs refer to campaign quest instances, not templates.
   * These references are not ownership claims or immutable object pins.
   */
  public function describePrerequisiteReferences(array $prerequisites): array {
    $references = [];
    if (!empty($prerequisites['completed_quests'])) {
      $input = $prerequisites['completed_quests'];
      foreach (is_array($input) ? $input : [$input] as $entry) {
        if (!is_scalar($entry) && $entry !== NULL) {
          throw new \UnexpectedValueException('quest_prerequisite_completed_quests_invalid');
        }
      }
      $quest_ids = $this->normalizeStringList($input);
      if ($quest_ids === []) {
        throw new \UnexpectedValueException('quest_prerequisite_completed_quests_invalid');
      }
      foreach ($quest_ids as $id) {
        $references[] = ['kind' => 'campaign_quest', 'value' => $id];
      }
    }
    if (!empty($prerequisites['reputation'])) {
      $requirements = $prerequisites['reputation'];
      if (!is_array($requirements) || !array_is_list($requirements)) {
        throw new \UnexpectedValueException('quest_prerequisite_reputation_invalid');
      }
      foreach ($requirements as $requirement) {
        if (!is_array($requirement) || !is_string($requirement['institution'] ?? NULL)
          || trim($requirement['institution']) === '' || !is_int($requirement['minimum'] ?? NULL)) {
          throw new \UnexpectedValueException('quest_prerequisite_reputation_invalid');
        }
        $references[] = ['kind' => 'institution', 'value' => trim($requirement['institution'])];
      }
    }
    if (!empty($prerequisites['items'])) {
      if (!is_array($prerequisites['items'])) {
        throw new \UnexpectedValueException('quest_prerequisite_items_invalid');
      }
      $input = $prerequisites['items'];
      if (!array_is_list($input) && !isset($input['item_id'])) {
        foreach ($input as $quantity) {
          if (!is_scalar($quantity) && $quantity !== NULL) {
            throw new \UnexpectedValueException('quest_prerequisite_items_invalid');
          }
        }
      }
      else {
        foreach (array_is_list($input) ? $input : [$input] as $entry) {
          if (is_array($entry)) {
            foreach (['item_id', 'id', 'quantity'] as $field) {
              if (isset($entry[$field]) && !is_scalar($entry[$field])) {
                throw new \UnexpectedValueException('quest_prerequisite_items_invalid');
              }
            }
          }
          elseif (!is_scalar($entry) && $entry !== NULL) {
            throw new \UnexpectedValueException('quest_prerequisite_items_invalid');
          }
        }
      }
      $items = $this->normalizeItemRequirements($input);
      if ($items === []) {
        throw new \UnexpectedValueException('quest_prerequisite_items_invalid');
      }
      foreach ($items as $item) {
        $references[] = ['kind' => 'inventory_item', 'value' => $item['item_id']];
      }
    }
    foreach (array_keys($prerequisites) as $key) {
      if (!in_array($key, ['level_min', 'level_max', 'completed_quests', 'reputation', 'items'], TRUE)) {
        $references[] = ['kind' => 'uninterpreted_field', 'value' => (string) $key];
      }
    }
    return $references;
  }

  /**
   * Normalize prerequisite scalar/list input into a trimmed string list.
   *
   * @return array<int, string>
   *   Normalized non-empty values.
   */
  protected function normalizeStringList(mixed $values): array {
    if (!is_array($values)) {
      $single = trim((string) $values);
      return $single === '' ? [] : [$single];
    }

    $normalized = [];
    foreach ($values as $value) {
      $normalized_value = trim((string) $value);
      if ($normalized_value !== '') {
        $normalized[] = $normalized_value;
      }
    }

    return array_values(array_unique($normalized));
  }

  /**
   * Normalize quest item prerequisites into canonical requirement rows.
   *
   * @return array<int, array{item_id: string, quantity: int}>
   *   Canonical item requirements.
   */
  protected function normalizeItemRequirements(array $required_items): array {
    $requirements = [];
    $is_associative = array_keys($required_items) !== range(0, count($required_items) - 1);

    if ($is_associative && isset($required_items['item_id'])) {
      $item_id = trim((string) ($required_items['item_id'] ?? ''));
      $quantity = max(1, (int) ($required_items['quantity'] ?? 1));
      if ($item_id !== '') {
        $requirements[] = ['item_id' => $item_id, 'quantity' => $quantity];
      }
      return $requirements;
    }

    if ($is_associative) {
      foreach ($required_items as $item_id => $quantity) {
        $normalized_item_id = trim((string) $item_id);
        if ($normalized_item_id === '') {
          continue;
        }
        $requirements[] = [
          'item_id' => $normalized_item_id,
          'quantity' => max(1, (int) $quantity),
        ];
      }
      return $requirements;
    }

    foreach ($required_items as $entry) {
      if (is_array($entry)) {
        $item_id = trim((string) ($entry['item_id'] ?? $entry['id'] ?? ''));
        $quantity = max(1, (int) ($entry['quantity'] ?? 1));
      }
      else {
        $item_id = trim((string) $entry);
        $quantity = 1;
      }

      if ($item_id !== '') {
        $requirements[] = ['item_id' => $item_id, 'quantity' => $quantity];
      }
    }

    return $requirements;
  }

}
