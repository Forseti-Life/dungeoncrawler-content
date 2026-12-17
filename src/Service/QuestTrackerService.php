<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\dungeoncrawler_content\Exception\StorylineSyncContractException;
use Psr\Log\LoggerInterface;

/**
 * Service for tracking quest progress.
 *
 * Handles:
 * - Starting quests for characters/parties
 * - Updating objective progress
 * - Checking completion status
 * - Advancing quest phases
 * - Logging quest events
 */
class QuestTrackerService {

  const ROOM_CHAT_MESSAGE_LIMIT = 500;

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
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected TimeInterface $time;

  /**
   * Optional storyline orchestration service.
   *
   * @var \Drupal\dungeoncrawler_content\Service\StorylineManagerService|null
   */
  protected ?StorylineManagerService $storylineManager;

  /**
   * Objective type service.
   */
  protected ?ObjectiveTypeService $objectiveTypeService;

  /**
   * Optional chat-session manager for narrator quest updates.
   */
  protected ?ChatSessionManager $chatSessionManager;

  /**
   * Character-state service for canonical campaign instance persistence.
   */
  protected ?CharacterStateService $characterStateService;

  /**
   * Inventory management service for reward item grants.
   */
  protected ?InventoryManagementService $inventoryManagementService;

  /**
   * Quest prerequisite validator service.
   */
  protected ?QuestValidatorService $questValidatorService;

  /**
   * Shared mutable-state persistence lane for dungeon snapshots.
   */
  protected DungeonPayloadStatePersistenceService $dungeonPayloadStatePersistence;
  protected ?RoomStateService $roomStateService;

  /**
   * Constructs a QuestTrackerService object.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    TimeInterface $time,
    DungeonPayloadStatePersistenceService $dungeon_payload_state_persistence,
    ?StorylineManagerService $storyline_manager = NULL,
    ?ObjectiveTypeService $objective_type_service = NULL,
    ?ChatSessionManager $chat_session_manager = NULL,
    ?CharacterStateService $character_state_service = NULL,
    ?InventoryManagementService $inventory_management_service = NULL,
    ?QuestValidatorService $quest_validator_service = NULL,
    ?RoomStateService $room_state_service = NULL,
    protected ?QuestInstitutionDispositionMutationService $questStanding = NULL
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
    $this->time = $time;
    $this->storylineManager = $storyline_manager;
    $this->objectiveTypeService = $objective_type_service;
    $this->chatSessionManager = $chat_session_manager;
    $this->characterStateService = $character_state_service;
    $this->inventoryManagementService = $inventory_management_service;
    $this->questValidatorService = $quest_validator_service;
    $this->dungeonPayloadStatePersistence = $dungeon_payload_state_persistence;
    $this->roomStateService = $room_state_service;
    if (
      $this->chatSessionManager === NULL
      && \Drupal::hasService('dungeoncrawler_content.chat_session_manager')
    ) {
      $candidate = \Drupal::service('dungeoncrawler_content.chat_session_manager');
      $this->chatSessionManager = $candidate instanceof ChatSessionManager ? $candidate : NULL;
    }
    if (
      $this->characterStateService === NULL
      && \Drupal::hasService('dungeoncrawler_content.character_state')
    ) {
      $candidate = \Drupal::service('dungeoncrawler_content.character_state');
      $this->characterStateService = $candidate instanceof CharacterStateService ? $candidate : NULL;
    }
    if (
      $this->inventoryManagementService === NULL
      && \Drupal::hasService('dungeoncrawler_content.inventory_management')
    ) {
      $candidate = \Drupal::service('dungeoncrawler_content.inventory_management');
      $this->inventoryManagementService = $candidate instanceof InventoryManagementService ? $candidate : NULL;
    }
  }

  /**
   * Start a quest for a character or party.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int|null $character_id
   *   Character ID (NULL for party quest).
   * @param int|null $party_id
   *   Party ID (NULL for individual quest).
   *
   * @return bool
   *   TRUE if successfully started.
   */
  public function startQuest(
    int $campaign_id,
    string $quest_id,
    ?int $character_id = NULL,
    ?int $party_id = NULL
  ): bool {
    try {
      // Load quest
      $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
      if (empty($quest)) {
        $this->logger->error('Quest not found: @quest in campaign @campaign', [
          '@quest' => $quest_id,
          '@campaign' => $campaign_id,
        ]);
        return FALSE;
      }

      $quest_status = strtolower(trim((string) ($quest['status'] ?? '')));
      $has_active_progress = $this->hasActiveProgress($campaign_id, $quest_id, $character_id, $party_id);
      if (
        $character_id !== NULL
        && $character_id > 0
        && !$this->isPlayerCharacterQuestScope($campaign_id, $character_id)
      ) {
        throw new \InvalidArgumentException(sprintf(
          'Quest start rejected for non-player scope (campaign=%d quest=%s character=%d).',
          $campaign_id,
          $quest_id,
          $character_id
        ));
      }
      if ($quest_status !== 'offered' && $quest_status !== 'active' && $quest_status !== 'ready_for_turn_in') {
        $this->logger->warning('Quest cannot be started from status @status: @quest', [
          '@status' => $quest_status !== '' ? $quest_status : 'unknown',
          '@quest' => $quest_id,
        ]);
        return FALSE;
      }
      if ($has_active_progress) {
        $progress_record = $this->loadProgressByScope($campaign_id, $quest_id, $character_id, $party_id);
        $active_phase = max(1, (int) ($progress_record['current_phase'] ?? 1));
        if ($quest_status === 'offered') {
          (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $quest_id, ['status' => 'active']);
          $this->notifyStorylineManager($campaign_id, $quest_id, 'quest_started', $character_id, [
            'party_id' => $party_id,
            'status' => 'active',
          ]);
        }
        $this->materializeCollectQuestItemsForActivePhase($campaign_id, $quest, $active_phase);
        if ($character_id !== NULL && $character_id > 0) {
          $this->reconcileCarriedCollectObjectivesForCharacter($campaign_id, $quest, $character_id);
        }
        return TRUE;
      }

      if ($character_id !== NULL && $character_id > 0) {
        if ($this->questValidatorService === NULL) {
          throw new \RuntimeException('QuestValidatorService is required to enforce quest prerequisite contracts.');
        }
        $prerequisite_validation = $this->questValidatorService->validatePrerequisites($campaign_id, $quest_id, $character_id);
        if (empty($prerequisite_validation['valid'])) {
          $missing = array_values(array_filter(array_map('strval', (array) ($prerequisite_validation['missing'] ?? []))));
          $this->logger->warning('Quest prerequisites not met for quest @quest (character @character): @missing', [
            '@quest' => $quest_id,
            '@character' => $character_id,
            '@missing' => $missing !== [] ? implode('; ', $missing) : 'unknown prerequisite failure',
          ]);
          return FALSE;
        }
      }

      // Initialize objective states.
      $objectives = json_decode($quest['generated_objectives'], TRUE);
      if (!is_array($objectives)) {
        throw new \RuntimeException(sprintf(
          'Quest activation contract violation: quest "%s" has invalid generated_objectives JSON.',
          $quest_id
        ));
      }
      $objective_states = $this->initializeObjectiveStates($objectives);
      $progress_phase = 1;
      $unscoped_progress = NULL;
      $reconciled_from_unscoped_progress = FALSE;
      if ($quest_status !== 'offered') {
        $unscoped_progress = $this->loadProgressByScope($campaign_id, $quest_id, NULL, NULL);
        if (is_array($unscoped_progress)) {
          $reconciled_from_unscoped_progress = TRUE;
          $progress_phase = max(1, (int) ($unscoped_progress['current_phase'] ?? 1));
          $seed_states = json_decode((string) ($unscoped_progress['objective_states'] ?? '[]'), TRUE);
          if (is_array($seed_states) && $seed_states !== []) {
            $objective_states = $seed_states;
          }
        }
      }
      if (
        $character_id !== NULL
        && $character_id > 0
        && $party_id === NULL
        && is_array($unscoped_progress)
      ) {
        $this->promoteUnscopedProgressToCharacterScope($campaign_id, $quest_id, $character_id, $unscoped_progress);
      }

      $this->ensureProgressRecord(
        $campaign_id,
        $quest_id,
        $character_id,
        $party_id,
        $objective_states,
        $progress_phase
      );

      if ($quest_status === 'offered') {
        // Update quest status to active.
        (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $quest_id, ['status' => 'active']);
      }

      $this->materializeCollectQuestItemsForActivePhase($campaign_id, $quest, $progress_phase);

      if (!$reconciled_from_unscoped_progress) {
        // Log a canonical start event only for first activation, not for
        // scope-reconciliation promotions of existing active progress.
        $this->logQuestEvent(
          $campaign_id,
          $quest_id,
          'started',
          ['started_by' => $character_id ?? $party_id],
          'Quest started: ' . $quest['quest_name'],
          $character_id
        );

        $this->logger->info('Started quest @quest for @entity', [
          '@quest' => $quest_id,
          '@entity' => $character_id ? "character $character_id" : "party $party_id",
        ]);
      }

      if ($quest_status === 'offered') {
        $this->notifyStorylineManager($campaign_id, $quest_id, 'quest_started', $character_id, [
          'party_id' => $party_id,
          'status' => 'active',
        ]);
      }

      if ($character_id !== NULL && $character_id > 0 && $this->roomStateService !== NULL) {
        $this->reconcileDiscoveredExploreObjectives($campaign_id, $quest_id, $character_id, $objective_states, $progress_phase);
      }

      if ($character_id !== NULL && $character_id > 0) {
        $this->reconcileCarriedCollectObjectivesForCharacter($campaign_id, $quest, $character_id);
      }

      return TRUE;
    }
    catch (\Exception $e) {
      if ($e instanceof \InvalidArgumentException) {
        throw $e;
      }
      if ($this->isContractCriticalStorylineSyncFailure($e)) {
        throw $e;
      }
      $this->logger->error('Failed to start quest: @error', ['@error' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Apply exploration objectives already fulfilled before quest acceptance.
   */
  private function reconcileDiscoveredExploreObjectives(int $campaign_id, string $quest_id, int $character_id, array $phases, int $active_phase): void {
    foreach ($phases as $phase) {
      if ((int) ($phase['phase'] ?? 0) !== $active_phase) {
        continue;
      }
      foreach ((array) ($phase['objectives'] ?? []) as $objective) {
        if (!is_array($objective) || ($objective['type'] ?? NULL) !== 'explore'
          || !empty($objective['search_narration'])
          || !empty($objective['completed'])
          || (array_key_exists('revealed', $objective) && empty($objective['revealed']))
          || !empty($objective['depends_on'])) {
          continue;
        }
        $location = trim((string) ($objective['location_id'] ?? $objective['location'] ?? ''));
        $objective_id = trim((string) ($objective['objective_id'] ?? ''));
        if ($location === '' || $objective_id === '' || !$this->roomStateService->isDiscovered($campaign_id, $location)) {
          continue;
        }
        $result = $this->updateObjectiveProgress($campaign_id, $quest_id, $objective_id, 1, $character_id);
        if (empty($result['success'])) {
          throw new \RuntimeException(sprintf(
            'Quest discovery reconciliation failed for campaign %d quest %s objective %s: %s',
            $campaign_id, $quest_id, $objective_id, (string) ($result['error'] ?? 'unknown error')
          ));
        }
      }
    }
  }

  /**
   * Validate that a quest-character scope points at an active player character.
   */
  protected function isPlayerCharacterQuestScope(int $campaign_id, int $character_id): bool {
    if ($campaign_id <= 0 || $character_id <= 0) {
      return FALSE;
    }

    $matches = $this->database->select('dc_campaign_characters', 'cc')
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $character_id)
      ->condition('type', 'pc')
      ->condition('role', 'player')
      ->condition('is_active', 1)
      ->countQuery()
      ->execute()
      ->fetchField();

    return (int) $matches > 0;
  }

  /**
   * Ensure active-phase collect objectives have room item instances to collect.
   */
  protected function materializeCollectQuestItemsForActivePhase(int $campaign_id, array $quest, int $active_phase = 1): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->materializeCollectQuestItemsLocked($campaign_id, $quest, $active_phase);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw new StorylineSyncContractException(sprintf(
        'Quest collectible materialization failed for campaign %d quest "%s": %s',
        $campaign_id,
        (string) ($quest['quest_id'] ?? ''),
        $exception->getMessage(),
      ), 0, $exception);
    }
  }

  /**
   * Materializes collectibles while the campaign actor guard is held.
   */
  private function materializeCollectQuestItemsLocked(int $campaign_id, array $quest, int $active_phase): void {
    if (
      $campaign_id <= 0
      || !$this->database->schema()->tableExists('dc_campaign_item_instances')
    ) {
      return;
    }

    $objective_states = json_decode((string) ($quest['generated_objectives'] ?? '[]'), TRUE);
    if (!is_array($objective_states) || $objective_states === []) {
      return;
    }

    $quest_id = trim((string) ($quest['quest_id'] ?? ''));
    if ($quest_id === '') {
      return;
    }
    $quest_source = trim((string) ($quest['source_template_id'] ?? $quest_id));
    if ($quest_source === '') {
      $quest_source = $quest_id;
    }
    $fallback_room_id = trim((string) ($quest['location_id'] ?? ''));
    $now = $this->time->getRequestTime();
    $collect_objectives = $this->collectQuestCollectObjectivesForPhase($objective_states, max(1, $active_phase));
    $goal = $this->loadQuestGoal($quest);
    $approach_map = ($goal !== NULL && isset($goal['approaches']) && is_array($goal['approaches']))
      ? QuestGoalContract::approachObjectives($goal)
      : [];

    foreach ($collect_objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id === '') {
        continue;
      }
      $room_id = trim((string) ($objective['location_id'] ?? $objective['location'] ?? $fallback_room_id));
      if ($room_id === '') {
        continue;
      }
      if ($this->collectObjectiveIsHiddenRoute($objective, $goal, $approach_map)) {
        continue;
      }

      $spec = $this->collectObjectiveDependencySpec($objective);
      if (empty($spec['runtime_spawn']) || !empty($spec['ambiguous']) || $spec['requirements'] === []) {
        continue;
      }
      $approach_id = trim((string) ($objective['approach_id'] ?? $objective['_inherited_approach_id'] ?? ($approach_map[$objective_id] ?? '')));
      $visibility = trim((string) ($objective['_effective_visibility'] ?? $objective['visibility'] ?? ''));

      foreach ($spec['requirements'] as $requirement) {
        $canonical_item_id = $this->buildQuestCollectibleRequirementItemId($quest_source, $objective_id, $requirement);
        $existing = $this->countQuestCollectibleRequirement(
          $campaign_id,
          $room_id,
          $quest_source,
          $objective_id,
          $requirement,
          (bool) $spec['shared'],
          FALSE
        );
        $required_instances = max(1, (int) $requirement['quantity']);
        if ($existing >= $required_instances) {
          continue;
        }

        $item_name = $this->humanizeQuestCollectibleItemLabel((string) $requirement['token']);
        $description = sprintf('Collectible for %s.', (string) ($quest['quest_name'] ?? $quest_id));
        (new CampaignItemDefinitionStorage($this->database))->ensureGenerated($campaign_id, $canonical_item_id, [
          'item_id' => $canonical_item_id,
          'content_id' => $canonical_item_id,
          'name' => $item_name,
          'item_type' => 'quest_collectible_item',
          'description' => $description,
          'quest_association' => $quest_source,
          'tags' => ['collectible', 'quest_item'],
        ]);

        $seed = $quest_source . '|' . $objective_id;
        if (!empty($requirement['identity_seeded'])) {
          $seed .= '|' . (string) $requirement['key'];
        }
        for ($slot = $existing + 1; $slot <= $required_instances; $slot++) {
          $item_instance_id = sprintf(
            'quest_item_%d_%s_%02d',
            $campaign_id,
            substr(hash('sha256', $seed), 0, 16),
            $slot
          );
          $spawn = [
            'source' => 'quest_start',
            'quest_id' => $quest_id,
            'quest_source' => $quest_source,
            'objective_id' => $objective_id,
            'room_id' => $room_id,
            'identity' => (string) $requirement['key'],
            'shared' => (bool) $spec['shared'],
          ];
          if ($approach_id !== '') {
            $spawn['route'] = $approach_id;
          }
          if ($visibility !== '') {
            $spawn['visibility'] = $visibility;
          }
          $item_state = [
            'id' => $canonical_item_id,
            'content_id' => (string) $requirement['token'],
            'name' => $item_name,
            'type' => 'quest_collectible_item',
            'description' => $description,
            'quest_association' => $quest_source,
            'objective_id' => $objective_id,
            'collectible_identity' => (string) $requirement['key'],
            'identity' => (string) $requirement['key'],
            'tags' => ['collectible', 'quest_item'],
            '_spawn' => $spawn,
          ];

          $this->database->merge('dc_campaign_item_instances')
            ->insertFields([
              'item_id' => $canonical_item_id,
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
          $rows = $this->database->select('dc_campaign_item_instances', 'i')
            ->fields('i', ['campaign_id', 'item_instance_id', 'item_id'])
            ->condition('campaign_id', $campaign_id)
            ->condition('item_instance_id', $item_instance_id)
            ->range(0, 2)
            ->forUpdate()
            ->execute()
            ->fetchAll(\PDO::FETCH_ASSOC);
          if (count($rows) !== 1 || (int) $rows[0]['campaign_id'] !== $campaign_id
            || $rows[0]['item_instance_id'] !== $item_instance_id
            || $rows[0]['item_id'] !== $canonical_item_id) {
            throw new \UnexpectedValueException('storyline_quest_collectible_identity_conflict:' . $item_instance_id);
          }
        }
      }
    }
  }

  /**
   * Return collect objectives for one quest phase, including nested nodes.
   */
  protected function collectQuestCollectObjectivesForPhase(array $objective_states, int $phase_number): array {
    foreach ($objective_states as $phase) {
      if (!is_array($phase) || (int) ($phase['phase'] ?? 1) !== $phase_number) {
        continue;
      }
      return $this->collectQuestCollectObjectiveNodes((array) ($phase['objectives'] ?? []));
    }
    return [];
  }

  /**
   * Recursively collect "collect" objective nodes from a tree.
   */
  protected function collectQuestCollectObjectiveNodes(
    array $objectives,
    string $inherited_visibility = '',
    string $inherited_approach = '',
    string $inherited_location = ''
  ): array {
    $result = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $visibility = strtolower(trim((string) ($objective['visibility'] ?? '')));
      if (!empty($objective['hidden']) && $visibility === '') {
        $visibility = 'hidden';
      }
      if ($visibility === '' || $visibility === 'visible') {
        $visibility = $inherited_visibility;
      }
      elseif (!empty($objective['revealed']) || !empty($objective['completed'])) {
        $visibility = '';
      }
      $approach_id = trim((string) ($objective['approach_id'] ?? $inherited_approach));
      $location_id = trim((string) ($objective['location_id'] ?? $objective['location'] ?? $inherited_location));
      if (strtolower((string) ($objective['type'] ?? '')) === 'collect') {
        $node = $objective;
        if ($visibility !== '') {
          $node['_effective_visibility'] = $visibility;
        }
        if ($approach_id !== '' && trim((string) ($objective['approach_id'] ?? '')) === '') {
          $node['_inherited_approach_id'] = $approach_id;
        }
        if ($location_id !== '' && trim((string) ($objective['location_id'] ?? $objective['location'] ?? '')) === '') {
          $node['location_id'] = $location_id;
        }
        $result[] = $node;
      }
      foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
        if (!is_array($objective[$children_key] ?? NULL)) {
          continue;
        }
        $result = array_merge($result, $this->collectQuestCollectObjectiveNodes(
          $objective[$children_key],
          $visibility,
          $approach_id,
          $location_id
        ));
      }
    }
    return $result;
  }

  /**
   * Count room or carried collectibles already present for one quest objective.
   */
  protected function countRoomQuestCollectiblesForObjective(int $campaign_id, string $room_id, string $quest_source, string $objective_id): int {
    $spec = $this->collectObjectiveDependencySpec(['objective_id' => $objective_id, 'item' => 'Quest Item']);
    $requirement = $spec['requirements'][0] ?? [
      'key' => 'quest_item',
      'token' => 'Quest Item',
      'quantity' => 1,
      'legacy' => TRUE,
      'distinct' => FALSE,
    ];
    return $this->countQuestCollectibleRequirement(
      $campaign_id,
      $room_id,
      $quest_source,
      $objective_id,
      $requirement,
      FALSE,
      TRUE
    );
  }

  /**
   * Normalize authored collect identity, supply, and spawn declarations.
   */
  protected function collectObjectiveDependencySpec(array $objective): array {
    $identity_raw = strtolower(trim((string) ($objective['identity'] ?? '')));
    $distinct = in_array($identity_raw, ['distinct', 'unique', 'individual'], TRUE)
      || $this->truthyQuestFlag($objective['distinct'] ?? NULL)
      || $this->truthyQuestFlag($objective['unique'] ?? NULL);
    $mixed = in_array($identity_raw, ['mixed', 'mixed_identity'], TRUE);

    $runtime_spawn = TRUE;
    if (array_key_exists('runtime_spawn', $objective)) {
      $runtime_spawn = $this->truthyQuestFlag($objective['runtime_spawn']);
    }
    elseif (array_key_exists('spawn', $objective)) {
      $runtime_spawn = $this->truthyQuestFlag($objective['spawn']);
    }
    foreach (['supply_source', 'spawn_source'] as $source_key) {
      if (!array_key_exists($source_key, $objective)) {
        continue;
      }
      $source_value = $objective[$source_key];
      if (is_bool($source_value)) {
        $runtime_spawn = $source_value;
      }
      else {
        $normalized = strtolower(trim((string) $source_value));
        if (in_array($normalized, ['authored', 'placed', 'world', 'none', 'false', '0', 'no'], TRUE)) {
          $runtime_spawn = FALSE;
        }
        elseif (in_array($normalized, ['runtime', 'generated', 'quest_start', 'true', '1', 'yes'], TRUE)) {
          $runtime_spawn = TRUE;
        }
      }
    }

    $shared = $this->truthyQuestFlag($objective['shares_supply'] ?? NULL)
      || $this->truthyQuestFlag($objective['shared_supply'] ?? NULL);
    if (array_key_exists('consumes', $objective) && !$this->truthyQuestFlag($objective['consumes'])) {
      $shared = TRUE;
    }

    $target_count = max(1, (int) ($objective['target_count'] ?? $objective['completion_criteria']['target_count'] ?? 1));
    $base_token = trim((string) ($objective['item'] ?? $objective['item_id'] ?? $objective['target_item_id'] ?? $objective['required_item_id'] ?? ''));
    if ($base_token === '') {
      $base_token = 'Quest Item';
    }

    $declared_items = [];
    foreach (['items', 'item_list', 'required_items'] as $items_key) {
      if (is_array($objective[$items_key] ?? NULL) && $objective[$items_key] !== []) {
        $declared_items = $objective[$items_key];
        break;
      }
    }

    $requirements = [];
    $ambiguous = FALSE;
    if ($declared_items !== []) {
      foreach ($declared_items as $entry) {
        $entry_distinct = $distinct;
        $token = '';
        $identity_hint = '';
        $quantity = 1;
        if (is_array($entry)) {
          $token = trim((string) ($entry['item'] ?? $entry['item_id'] ?? $entry['id'] ?? $entry['target_item_id'] ?? $entry['required_item_id'] ?? $entry['name'] ?? ''));
          $identity_hint = trim((string) ($entry['identity_key'] ?? $entry['collectible_id'] ?? $entry['name'] ?? $entry['label'] ?? ''));
          $quantity = max(1, (int) ($entry['quantity'] ?? $entry['required'] ?? $entry['target_count'] ?? 1));
          if (array_key_exists('identity', $entry)) {
            $entry_identity = strtolower(trim((string) $entry['identity']));
            $entry_distinct = in_array($entry_identity, ['distinct', 'unique', 'individual'], TRUE);
          }
          elseif (array_key_exists('distinct', $entry) || array_key_exists('unique', $entry)) {
            $entry_distinct = $this->truthyQuestFlag($entry['distinct'] ?? $entry['unique'] ?? NULL);
          }
          elseif ($mixed) {
            $entry_distinct = $quantity <= 1 && !$this->truthyQuestFlag($entry['interchangeable'] ?? NULL);
          }
          elseif ($this->truthyQuestFlag($entry['interchangeable'] ?? NULL)) {
            $entry_distinct = FALSE;
          }
        }
        else {
          $token = trim((string) $entry);
          if ($mixed) {
            $entry_distinct = TRUE;
          }
        }
        if ($token === '') {
          $token = $base_token;
        }
        $key_source = ($entry_distinct && $identity_hint !== '') ? $identity_hint : $token;
        $key = $this->normalizeQuestCollectibleIdentity($key_source);
        if ($key === '') {
          $key = 'quest_item';
        }
        if (!isset($requirements[$key])) {
          $requirements[$key] = [
            'key' => $key,
            'token' => $token,
            'quantity' => 0,
            'distinct' => (bool) $entry_distinct,
            'legacy' => FALSE,
            'identity_seeded' => TRUE,
          ];
        }
        $requirements[$key]['quantity'] += $quantity;
        $requirements[$key]['distinct'] = $requirements[$key]['distinct'] || (bool) $entry_distinct;
      }
    }
    elseif ($distinct && $target_count > 1) {
      $ambiguous = TRUE;
    }
    else {
      $key = $this->normalizeQuestCollectibleIdentity($base_token);
      if ($key === '') {
        $key = 'quest_item';
      }
      $legacy = !$distinct && !$mixed && !$shared;
      $requirements[$key] = [
        'key' => $key,
        'token' => $base_token,
        'quantity' => $target_count,
        'distinct' => FALSE,
        'legacy' => $legacy,
        'identity_seeded' => !$legacy,
      ];
    }

    return [
      'identity' => $distinct ? 'distinct' : ($mixed ? 'mixed' : 'interchangeable'),
      'distinct' => $distinct,
      'mixed' => $mixed,
      'exact' => ($distinct || $mixed || $declared_items !== []),
      'runtime_spawn' => $runtime_spawn,
      'shared' => $shared,
      'target_count' => $target_count,
      'requirements' => array_values($requirements),
      'ambiguous' => $ambiguous,
    ];
  }

  /**
   * Convert a declared flag-like value to a boolean.
   */
  protected function truthyQuestFlag(mixed $value): bool {
    if (is_bool($value)) {
      return $value;
    }
    if (is_int($value) || is_float($value)) {
      return $value != 0;
    }
    if (is_string($value)) {
      return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'runtime', 'generated', 'quest_start'], TRUE);
    }
    return FALSE;
  }

  /**
   * Build the canonical catalog item id for one collect requirement.
   */
  protected function buildQuestCollectibleRequirementItemId(string $quest_source, string $objective_id, array $requirement): string {
    $token = trim((string) ($requirement['token'] ?? ''));
    if ($token === '') {
      return '';
    }
    $label = $token;
    $key = trim((string) ($requirement['key'] ?? ''));
    if (!empty($requirement['distinct']) && $key !== '' && $key !== $this->normalizeQuestCollectibleIdentity($token)) {
      $label = $token . '-' . $key;
    }
    return $this->buildQuestCollectibleItemId($quest_source, $objective_id, $label);
  }

  /**
   * Normalize item labels and identities for matching.
   */
  protected function normalizeQuestCollectibleIdentity(string $value): string {
    return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $value) ?? '', '_'));
  }

  /**
   * Whether the collect node belongs to an unrevealed hidden or discoverable route.
   */
  protected function collectObjectiveIsHiddenRoute(array $objective, ?array $goal, array $approach_map): bool {
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    $approach_id = trim((string) ($objective['approach_id'] ?? $objective['_inherited_approach_id'] ?? ''));
    if ($approach_id === '' && $objective_id !== '') {
      $approach_id = trim((string) ($approach_map[$objective_id] ?? ''));
    }
    if ($approach_id !== '' && $goal !== NULL && isset($goal['approaches']) && is_array($goal['approaches'])) {
      if (!QuestGoalContract::isRevealed($goal, $approach_id)) {
        return TRUE;
      }
    }
    $visibility = strtolower(trim((string) ($objective['_effective_visibility'] ?? $objective['visibility'] ?? '')));
    if (in_array($visibility, ['hidden', 'discoverable'], TRUE)
      && empty($objective['revealed'])
      && empty($objective['completed'])) {
      return TRUE;
    }
    if ($this->truthyQuestFlag($objective['hidden_route'] ?? NULL)
      && empty($objective['revealed'])
      && empty($objective['completed'])) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Count matching collectible rows for one normalized requirement.
   */
  protected function countQuestCollectibleRequirement(
    int $campaign_id,
    string $room_id,
    string $quest_source,
    string $objective_id,
    array $requirement,
    bool $shared,
    bool $legacy_fallback
  ): int {
    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['state_data', 'quantity', 'location_type', 'location_ref', 'item_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', ['room', 'carried', 'inventory', 'equipped', 'worn', 'stashed'], 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    return $this->sumMatchingQuestCollectibles(
      $rows,
      $room_id,
      $quest_source,
      $objective_id,
      $requirement,
      $shared,
      $legacy_fallback
    );
  }

  /**
   * Sum rows matching a requirement identity and quest scope.
   */
  protected function sumMatchingQuestCollectibles(
    array $rows,
    string $room_id,
    string $quest_source,
    string $objective_id,
    array $requirement,
    bool $shared,
    bool $legacy_fallback
  ): int {
    $count = 0;
    $key = (string) ($requirement['key'] ?? '');
    $token = $this->normalizeQuestCollectibleIdentity((string) ($requirement['token'] ?? ''));
    $canonical_item_id = trim((string) ($requirement['canonical_item_id'] ?? ''));
    foreach ($rows as $row) {
      $loc_type = (string) ($row['location_type'] ?? '');
      $loc_ref = (string) ($row['location_ref'] ?? '');
      if ($loc_type === 'room' && $room_id !== '' && $loc_ref !== $room_id) {
        continue;
      }
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
      $state = is_array($state) ? $state : [];
      $spawn = is_array($state['_spawn'] ?? NULL) ? $state['_spawn'] : [];
      $association = trim((string) ($state['quest_association'] ?? $spawn['quest_source'] ?? $spawn['quest_association'] ?? ''));
      if ($association !== '' && $quest_source !== '' && $association !== $quest_source) {
        continue;
      }
      $state_objective_id = trim((string) ($state['objective_id'] ?? $spawn['objective_id'] ?? ''));
      if (!$shared && !$legacy_fallback && $state_objective_id !== '' && $state_objective_id !== $objective_id) {
        continue;
      }
      if (!$shared && $legacy_fallback && $state_objective_id !== '' && $state_objective_id !== $objective_id) {
        continue;
      }
      $row_identity = trim((string) ($state['collectible_identity'] ?? $state['identity'] ?? $spawn['identity'] ?? ''));
      if ($row_identity !== '') {
        if ($key !== '' && $this->normalizeQuestCollectibleIdentity($row_identity) !== $key) {
          continue;
        }
        $count += max(1, (int) ($row['quantity'] ?? 1));
        continue;
      }
      if ($legacy_fallback && !$shared) {
        $count += max(1, (int) ($row['quantity'] ?? 1));
        continue;
      }
      $item_id = trim((string) ($row['item_id'] ?? $state['id'] ?? ''));
      if ($canonical_item_id !== '' && $item_id === $canonical_item_id) {
        $count += max(1, (int) ($row['quantity'] ?? 1));
        continue;
      }
      foreach ([
        $item_id,
        (string) ($state['item_id'] ?? ''),
        (string) ($state['id'] ?? ''),
        (string) ($state['content_id'] ?? ''),
        (string) ($state['name'] ?? ''),
      ] as $candidate) {
        $norm = $this->normalizeQuestCollectibleIdentity($candidate);
        if ($norm !== '' && ($norm === $key || $norm === $token)) {
          $count += max(1, (int) ($row['quantity'] ?? 1));
          break;
        }
      }
    }
    return $count;
  }

  /**
   * Whether carried rows satisfy one exact collect requirement set.
   */
  protected function characterCarriedQuestCollectiblesSatisfy(
    int $campaign_id,
    string $character_id,
    string $quest_source,
    string $objective_id,
    array $spec
  ): bool {
    if ($campaign_id <= 0 || $character_id === '' || !$this->database->schema()->tableExists('dc_campaign_item_instances')) {
      return TRUE;
    }
    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['state_data', 'quantity', 'location_type', 'location_ref', 'item_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', ['carried', 'inventory', 'equipped', 'worn', 'stashed'], 'IN')
      ->condition('location_ref', $character_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    foreach ($spec['requirements'] as $requirement) {
      $required = max(1, (int) ($requirement['quantity'] ?? 1));
      $available = $this->sumMatchingQuestCollectibles(
        $rows,
        '',
        $quest_source,
        $objective_id,
        $requirement,
        (bool) $spec['shared'],
        FALSE
      );
      if ($available < $required) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Humanize snake_case or kebab-case item tokens into readable display labels.
   */
  protected function humanizeQuestCollectibleItemLabel(string $label): string {
    $label = trim($label);
    if ($label === '') {
      return 'Quest Item';
    }
    if (preg_match('/^[a-z0-9]+(?:[_-][a-z0-9]+)+$/', $label) === 1) {
      return ucwords(str_replace(['_', '-'], ' ', $label));
    }
    return $label;
  }

  /**
   * Reconcile active-phase collect objectives against items already carried by the character.
   */
  public function reconcileCarriedCollectObjectivesForCharacter(int $campaign_id, array $quest, int $character_id): void {
    if (
      $campaign_id <= 0
      || $character_id <= 0
      || !$this->database->schema()->tableExists('dc_campaign_item_instances')
    ) {
      return;
    }

    $quest_id = trim((string) ($quest['quest_id'] ?? ''));
    if ($quest_id === '') {
      return;
    }
    $quest_source = trim((string) ($quest['source_template_id'] ?? $quest_id));
    $progress_record = $this->loadProgressByScope($campaign_id, $quest_id, $character_id, NULL);
    if (!is_array($progress_record)) {
      return;
    }

    $active_phase = max(1, (int) ($progress_record['current_phase'] ?? 1));
    $objective_states = json_decode((string) ($progress_record['objective_states'] ?? '[]'), TRUE);
    if (!is_array($objective_states) || $objective_states === []) {
      return;
    }

    $collect_objectives = $this->collectQuestCollectObjectivesForPhase($objective_states, $active_phase);
    if ($collect_objectives === []) {
      return;
    }
    $goal = $this->loadQuestGoal($quest);
    $approach_map = ($goal !== NULL && isset($goal['approaches']) && is_array($goal['approaches']))
      ? QuestGoalContract::approachObjectives($goal)
      : [];

    $carried_rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['state_data', 'quantity', 'item_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', ['carried', 'inventory', 'equipped', 'worn', 'stashed'], 'IN')
      ->condition('location_ref', (string) $character_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    if ($carried_rows === []) {
      return;
    }

    foreach ($collect_objectives as $objective) {
      if (!is_array($objective) || !empty($objective['completed'])) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id === '') {
        continue;
      }
      if ($this->collectObjectiveIsHiddenRoute($objective, $goal, $approach_map)) {
        continue;
      }
      $spec = $this->collectObjectiveDependencySpec($objective);
      if ($spec['requirements'] === []) {
        continue;
      }
      $target_count = max(1, (int) $spec['target_count']);
      $current_count = max(0, (int) ($objective['current'] ?? 0));
      if ($current_count >= $target_count) {
        continue;
      }

      $satisfied = 0;
      foreach ($spec['requirements'] as $requirement) {
        $required = max(1, (int) $requirement['quantity']);
        $available = $this->sumMatchingQuestCollectibles(
          $carried_rows,
          '',
          $quest_source,
          $objective_id,
          $requirement,
          (bool) $spec['shared'],
          !empty($requirement['legacy'])
        );
        $satisfied += min($required, $available);
      }
      if (!empty($spec['exact'])) {
        $all_present = TRUE;
        foreach ($spec['requirements'] as $requirement) {
          $required = max(1, (int) $requirement['quantity']);
          $available = $this->sumMatchingQuestCollectibles(
            $carried_rows,
            '',
            $quest_source,
            $objective_id,
            $requirement,
            (bool) $spec['shared'],
            FALSE
          );
          if ($available < $required) {
            $all_present = FALSE;
            break;
          }
        }
        if (!$all_present) {
          continue;
        }
      }
      $delta = min($target_count, $satisfied) - $current_count;
      if ($delta > 0) {
        $this->updateObjectiveProgress($campaign_id, $quest_id, $objective_id, $delta, $character_id);
      }
    }
  }

  /**
   * Build a stable item id for generated collect quest items.
   */
  protected function buildQuestCollectibleItemId(string $quest_source, string $objective_id, string $item_name): string {
    $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $item_name) ?? ''));
    $slug = trim($slug, '_');
    if ($slug === '') {
      $slug = 'quest_item';
    }
    return sprintf('quest_collect_%s_%s_%s', substr(hash('sha256', $quest_source), 0, 8), substr(hash('sha256', $objective_id), 0, 8), $slug);
  }

  /**
   * Update objective progress.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param string $objective_id
   *   Objective identifier.
   * @param int $progress
   *   New progress value (increment for counters).
   * @param int|null $character_id
   *   Character ID.
   * @param bool $explicit_search
   *   Whether the Search handler matched this clue in the actor's room.
   *
   * @return array
   *   Updated quest state including completion status.
   */
  public function updateObjectiveProgress(
    int $campaign_id,
    string $quest_id,
    string $objective_id,
    int $progress,
    ?int $character_id = NULL,
    bool $explicit_search = FALSE,
  ): array {
    $transaction = NULL;
    try {
      // Load current progress
      $progress_record = $this->loadProgress($campaign_id, $quest_id, $character_id);
      if (empty($progress_record)) {
        return ['success' => FALSE, 'error' => 'Quest progress not found'];
      }

      $objective_states = json_decode($progress_record['objective_states'], TRUE);
      $objective = $this->findObjectiveNodeById($objective_states, $objective_id);
      if (!$explicit_search && !empty($objective['search_narration'])) {
        return ['success' => FALSE, 'error' => 'This objective requires Search in its room.'];
      }
      $current_phase = (int) $progress_record['current_phase'];
      $progress_character_id = !empty($progress_record['character_id']) ? (int) $progress_record['character_id'] : $character_id;
      $progress_party_id = !empty($progress_record['party_id']) ? (int) $progress_record['party_id'] : NULL;
      $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
      if (
        is_array($objective)
        && strtolower((string) ($objective['type'] ?? '')) === 'collect'
        && !empty($quest)
        && $progress_character_id > 0
      ) {
        $spec = $this->collectObjectiveDependencySpec($objective);
        if (!empty($spec['exact']) && $spec['requirements'] !== []) {
          $target = max(1, (int) $spec['target_count']);
          $current = max(0, (int) ($objective['current'] ?? 0));
          if (min($target, $current + max(0, $progress)) >= $target) {
            $quest_source = trim((string) ($quest['source_template_id'] ?? $quest_id));
            if ($quest_source === '') {
              $quest_source = $quest_id;
            }
            if (!$this->characterCarriedQuestCollectiblesSatisfy(
              $campaign_id,
              (string) $progress_character_id,
              $quest_source,
              $objective_id,
              $spec
            )) {
              return [
                'success' => FALSE,
                'error' => 'quest_collect_requirements_incomplete:' . $objective_id,
              ];
            }
          }
        }
      }

      ['updated' => $updated, 'objective_completed' => $objective_completed] = $this->applyObjectiveUpdate(
        $objective_states,
        $current_phase,
        $objective_id,
        $progress
      );

      if (!$updated) {
        return ['success' => FALSE, 'error' => 'Objective not found'];
      }

      $transaction = $this->database->startTransaction();
      $goal = !empty($quest) ? $this->loadQuestGoal($quest) : NULL;
      if ($goal !== NULL && $goal['resolved'] === NULL) {
        $goal = $this->advanceQuestGoalFromObjectives($campaign_id, $quest, $goal, $objective_states, (int) $progress_character_id);
      }

      // Check if phase is complete
      $phase_complete = $this->isPhaseComplete($objective_states, $current_phase, $goal);
      $quest_complete = $this->isQuestCompleted($objective_states, $goal);
      $narrator_notes = [];

      // Log if objective completed
      if ($objective_completed) {
        if (!empty($quest)) {
          $this->transferTurnInCollectiblesForCompletedObjective(
            $campaign_id,
            $quest,
            $objective_states,
            $objective_id,
            $progress_character_id
          );
        }
        $this->logQuestEvent(
          $campaign_id,
          $quest_id,
          'objective_completed',
          ['objective_id' => $objective_id],
          "Objective completed: $objective_id",
          $character_id
        );
        if (!empty($quest)) {
          $next_step = $quest_complete
            ? ''
            : $this->resolveNextObjectiveNarrationLabel($objective_states, $current_phase);
          $narrator_notes[] = $this->postQuestObjectiveCompletionNarratorNote($campaign_id, $quest, $objective_id, $progress_character_id, $next_step);
        }
      }

      // Save updated progress for the caller scope.
      $this->saveProgressRecord(
        $campaign_id,
        $quest_id,
        $progress_character_id,
        $progress_party_id,
        $objective_states,
        $current_phase
      );

      if ($quest_complete) {
        $completion_result = $this->completeQuest($campaign_id, $quest_id, $progress_character_id);
        $narrator_notes = array_values(array_merge(
          $narrator_notes,
          array_values(array_filter((array) ($completion_result['narrator_notes'] ?? []), 'is_string'))
        ));
      }
      elseif ($phase_complete && $this->hasPhase($objective_states, $current_phase + 1)) {
        $this->advancePhase($campaign_id, $quest_id, $progress_character_id);
      }

      unset($transaction);
      return [
        'success' => TRUE,
        'objective_states' => $objective_states,
        'quest_completed' => $quest_complete,
        'phase_completed' => $phase_complete,
        'objective_completed' => $objective_completed,
        'quest_status' => $quest_complete ? 'completed' : 'active',
        'narrator_notes' => array_values(array_filter($narrator_notes, static fn($note): bool => is_string($note) && trim($note) !== '')),
      ];
    }
    catch (\Throwable $e) {
      if ($transaction !== NULL) {
        $transaction->rollBack();
      }
      if (!$e instanceof \Exception || $this->isContractCriticalStorylineSyncFailure($e)) {
        throw $e;
      }
      $this->logger->error('Failed to update objective: @error', ['@error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => $e->getMessage()];
    }
  }

  /**
   * The quest's goal with its runtime state, or NULL when it has none.
   */
  public function loadQuestGoal(array $quest): ?array {
    $quest_data = json_decode((string) ($quest['quest_data'] ?? ''), TRUE);
    $goal = is_array($quest_data) ? ($quest_data['goal'] ?? NULL) : NULL;

    return is_array($goal) ? $goal : NULL;
  }

  protected function saveQuestGoal(int $campaign_id, string $quest_id, array $goal): void {
    $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
    $quest_data = json_decode((string) ($quest['quest_data'] ?? ''), TRUE);
    if (!is_array($quest) || !is_array($quest_data)) {
      throw new \DomainException('quest_goal_quest_data_invalid:' . $quest_id);
    }
    $quest_data['goal'] = $goal;
    (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $quest_id, [
      'quest_data' => json_encode($quest_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
  }

  /**
   * Top-level objective ids completed in any phase.
   *
   * @return string[]
   */
  protected function completedTopLevelObjectiveIds(array $objective_states): array {
    $ids = [];
    foreach ($objective_states as $phase) {
      foreach ((array) ($phase['objectives'] ?? []) as $objective) {
        if (is_array($objective) && !empty($objective['completed'])) {
          $ids[] = (string) ($objective['objective_id'] ?? '');
        }
      }
    }

    return $ids;
  }

  /**
   * Reveals and achieves approaches that completed objectives now satisfy.
   *
   * @return array
   *   The goal after any change.
   */
  protected function advanceQuestGoalFromObjectives(int $campaign_id, array $quest, array $goal, array $objective_states, int $character_id): array {
    $quest_id = (string) $quest['quest_id'];
    $completed = $this->completedTopLevelObjectiveIds($objective_states);
    foreach (QuestGoalContract::revealedByObjectives($goal, $completed) as $approach_id) {
      $goal = $this->recordApproachRevealed($campaign_id, $quest_id, $goal, $approach_id, 'An objective was completed.', $character_id);
    }
    $achieved = QuestGoalContract::achievedByObjectives($goal, $completed);
    if ($achieved !== NULL) {
      $goal = $this->recordGoalResolution($campaign_id, $quest, $goal, $achieved, 'criteria', $character_id, 'Its objectives were completed.', TRUE);
    }

    return $goal;
  }

  protected function recordApproachRevealed(int $campaign_id, string $quest_id, array $goal, string $approach_id, string $reason, ?int $character_id): array {
    $goal['revealed'][] = $approach_id;
    $this->saveQuestGoal($campaign_id, $quest_id, $goal);
    $approach = QuestGoalContract::approach($goal, $approach_id);
    $this->logQuestEvent(
      $campaign_id,
      $quest_id,
      'approach_revealed',
      ['approach_id' => $approach_id, 'reason' => $reason],
      'New way forward: ' . $approach['label'],
      $character_id
    );

    return $goal;
  }

  /**
   * Records how the goal was achieved and applies the approach's storyline
   * choice. It does not complete the quest; the caller does.
   */
  protected function recordGoalResolution(int $campaign_id, array $quest, array $goal, string $approach_id, string $resolved_by, int $character_id, string $evidence, bool $advance_storyline): array {
    $quest_id = (string) $quest['quest_id'];
    $approach = $approach_id === QuestGoalContract::UNPLANNED
      ? ['label' => 'An unplanned way', 'outcome_label' => $evidence]
      : QuestGoalContract::approach($goal, $approach_id);
    $goal['resolved'] = [
      'approach_id' => $approach_id,
      'label' => $approach['label'],
      'outcome_label' => $approach['outcome_label'],
      'evidence' => $evidence,
      'resolved_by' => $resolved_by,
      'character_id' => $character_id,
      'at' => $this->time->getRequestTime(),
    ];
    if ($approach_id !== QuestGoalContract::UNPLANNED && !QuestGoalContract::isRevealed($goal, $approach_id)) {
      $goal['revealed'][] = $approach_id;
    }
    $this->saveQuestGoal($campaign_id, $quest_id, $goal);
    $this->logQuestEvent(
      $campaign_id,
      $quest_id,
      'goal_resolved',
      $goal['resolved'],
      'Goal achieved: ' . $approach['outcome_label'],
      $character_id
    );

    $branch = $approach['branch'] ?? NULL;
    $storyline_id = trim((string) ($quest['storyline_id'] ?? ''));
    if ($advance_storyline && $branch !== NULL && $storyline_id !== '') {
      $storyline_manager = $this->resolveStorylineManagerService();
      if ($storyline_manager === NULL) {
        throw new StorylineSyncContractException('quest_goal_storyline_manager_required:' . $quest_id);
      }
      $storyline_manager->advanceCampaignStoryline($campaign_id, $storyline_id, [
        'branch_choice' => ['decision_id' => $branch['decision_id'], 'choice_id' => $branch['choice_id']],
        'narrative_text' => $approach['outcome_label'],
      ]);
    }

    return $goal;
  }

  /**
   * The GM achieves a quest's goal by a named approach, or an unplanned one.
   *
   * @param string $approach_id
   *   An approach of the goal, or QuestGoalContract::UNPLANNED.
   * @param string $evidence
   *   What happened in play that achieved the goal. For an unplanned way this
   *   is also what players read as the outcome.
   * @param bool $advance_storyline
   *   FALSE when the caller already resolved the approach's storyline choice.
   *
   * @return array
   *   The quest completion result plus `goal` (GM view).
   *
   * @throws \DomainException
   *   `quest_unknown`, `quest_goal_missing`, `quest_not_active`,
   *   `quest_goal_already_resolved`, `quest_goal_evidence_required`,
   *   `quest_goal_approach_unknown`, `quest_goal_unplanned_not_allowed`.
   */
  public function resolveQuestGoal(int $campaign_id, string $quest_id, string $approach_id, int $character_id, string $evidence, bool $advance_storyline = TRUE): array {
    $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
    if (!is_array($quest)) {
      throw new \DomainException('quest_unknown:' . $quest_id);
    }
    $goal = $this->loadQuestGoal($quest);
    if ($goal === NULL) {
      throw new \DomainException('quest_goal_missing:' . $quest_id);
    }
    if (!in_array(strtolower((string) $quest['status']), ['active', 'ready_for_turn_in'], TRUE)) {
      throw new \DomainException('quest_not_active:' . $quest_id . ':' . $quest['status']);
    }
    if ($goal['resolved'] !== NULL) {
      throw new \DomainException('quest_goal_already_resolved:' . $quest_id . ':' . $goal['resolved']['approach_id']);
    }
    if (trim($evidence) === '') {
      throw new \DomainException('quest_goal_evidence_required:' . $quest_id);
    }
    if ($approach_id === QuestGoalContract::UNPLANNED) {
      if (($goal['open_resolution'] ?? FALSE) !== TRUE) {
        throw new \DomainException('quest_goal_unplanned_not_allowed:' . $quest_id);
      }
    }
    elseif (QuestGoalContract::approach($goal, $approach_id) === NULL) {
      throw new \DomainException('quest_goal_approach_unknown:' . $quest_id . ':' . $approach_id);
    }

    $transaction = $this->database->startTransaction();
    try {
      $goal = $this->recordGoalResolution($campaign_id, $quest, $goal, $approach_id, 'gm', $character_id, trim($evidence), $advance_storyline);
      $result = $this->completeQuest($campaign_id, $quest_id, $character_id);
      $result['goal'] = QuestGoalContract::view($goal, 'gm');
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);

    return $result;
  }

  /**
   * The GM lets the party learn of an approach.
   *
   * @return array
   *   The goal (GM view).
   *
   * @throws \DomainException
   *   `quest_unknown`, `quest_goal_missing`, `quest_goal_already_resolved`,
   *   `quest_goal_approach_unknown`, `quest_goal_approach_already_revealed`.
   */
  public function revealQuestApproach(int $campaign_id, string $quest_id, string $approach_id, string $reason, ?int $character_id = NULL): array {
    $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
    if (!is_array($quest)) {
      throw new \DomainException('quest_unknown:' . $quest_id);
    }
    $goal = $this->loadQuestGoal($quest);
    if ($goal === NULL) {
      throw new \DomainException('quest_goal_missing:' . $quest_id);
    }
    if ($goal['resolved'] !== NULL) {
      throw new \DomainException('quest_goal_already_resolved:' . $quest_id . ':' . $goal['resolved']['approach_id']);
    }
    if (QuestGoalContract::approach($goal, $approach_id) === NULL) {
      throw new \DomainException('quest_goal_approach_unknown:' . $quest_id . ':' . $approach_id);
    }
    if (QuestGoalContract::isRevealed($goal, $approach_id)) {
      throw new \DomainException('quest_goal_approach_already_revealed:' . $quest_id . ':' . $approach_id);
    }

    return QuestGoalContract::view($this->recordApproachRevealed($campaign_id, $quest_id, $goal, $approach_id, $reason, $character_id), 'gm');
  }

  /**
   * Reveals discoverable approaches of the campaign's active quests that a
   * game event has just uncovered.
   *
   * @return array<int, array{quest_id:string, approach_id:string, label:string}>
   */
  public function revealQuestApproachesForTouchpoint(int $campaign_id, array $touchpoint, ?int $character_id = NULL): array {
    $quests = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['active', 'ready_for_turn_in'], 'IN')
      ->condition('quest_data', '%"goal"%', 'LIKE')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    foreach ($quests as $quest) {
    }
    $revealed = [];
    foreach ($quests as $quest) {
      $goal = $this->loadQuestGoal($quest);
      if ($goal === NULL || $goal['resolved'] !== NULL) {
        continue;
      }
      foreach (QuestGoalContract::revealedByTouchpoint($goal, $touchpoint) as $approach_id) {
        $goal = $this->recordApproachRevealed($campaign_id, (string) $quest['quest_id'], $goal, $approach_id, 'A game event uncovered it.', $character_id);
        $revealed[] = [
          'quest_id' => (string) $quest['quest_id'],
          'approach_id' => $approach_id,
          'label' => QuestGoalContract::approach($goal, $approach_id)['label'],
        ];
      }
    }

    return $revealed;
  }

  /**
   * Active campaign quests that state a goal not yet achieved.
   *
   * @return array<int, array{quest: array, goal: array}>
   */
  protected function openGoalQuests(int $campaign_id): array {
    $quests = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['active', 'ready_for_turn_in'], 'IN')
      ->condition('quest_data', '%"goal"%', 'LIKE')
      ->orderBy('created_at')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $open = [];
    foreach ($quests as $quest) {
      $goal = $this->loadQuestGoal($quest);
      if ($goal !== NULL && $goal['resolved'] === NULL) {
        $open[] = ['quest' => $quest, 'goal' => $goal];
      }
    }

    return $open;
  }

  /**
   * The open quest approach a storyline choice belongs to, if any.
   *
   * @return array{quest_id:string, approach_id:string}|null
   */
  public function findQuestApproachForStorylineChoice(int $campaign_id, string $storyline_id, string $decision_id, string $choice_id): ?array {
    foreach ($this->openGoalQuests($campaign_id) as ['quest' => $quest, 'goal' => $goal]) {
      if ((string) ($quest['storyline_id'] ?? '') !== $storyline_id) {
        continue;
      }
      foreach ($goal['approaches'] as $approach) {
        $branch = $approach['branch'] ?? NULL;
        if ($branch !== NULL && $branch['decision_id'] === $decision_id && $branch['choice_id'] === $choice_id) {
          return ['quest_id' => (string) $quest['quest_id'], 'approach_id' => $approach['approach_id']];
        }
      }
    }

    return NULL;
  }

  /**
   * What the gameplay GM needs to know about open quest goals.
   *
   * It lists every approach, including those the players have not learned
   * of, and says so, so the GM can recognise one without giving it away.
   */
  public function buildQuestGoalPromptContext(int $campaign_id): string {
    $open = $this->openGoalQuests($campaign_id);
    if ($open === []) {
      return '';
    }

    $lines = [
      '=== QUEST GOALS ===',
      'Each quest below has a goal that can be achieved in more than one way. Players see only the ways marked KNOWN TO PLAYERS. Never name or hint at a way marked HIDDEN unless play uncovers it.',
    ];
    foreach ($open as ['quest' => $quest, 'goal' => $goal]) {
      $lines[] = sprintf('- %s {quest_id: %s} goal: %s', (string) $quest['quest_name'], (string) $quest['quest_id'], $goal['goal_text']);
      if (trim((string) ($goal['gm_notes'] ?? '')) !== '') {
        $lines[] = '  GM notes (never repeat to players): ' . trim($goal['gm_notes']);
      }
      foreach ($goal['approaches'] as $approach) {
        $lines[] = sprintf(
          '  approach_id %s [%s; %s]: %s',
          $approach['approach_id'],
          QuestGoalContract::isRevealed($goal, $approach['approach_id']) ? 'KNOWN TO PLAYERS' : 'HIDDEN',
          ($approach['objective_ids'] ?? []) === [] ? 'you judge when it is achieved' : 'tracked by objectives ' . implode(', ', $approach['objective_ids']),
          $approach['label']
        );
      }
      if (($goal['open_resolution'] ?? FALSE) === TRUE) {
        $lines[] = '  An unplanned way may also achieve this goal: use approach_id "' . QuestGoalContract::UNPLANNED . '".';
      }
    }
    $lines[] = 'When play achieves a goal, emit a resolve_quest_goal action with details.goal {quest_id, approach_id, evidence}. It completes the quest, grants the reward for that way, and applies its story consequences. Narrate the outcome; do not emit it for an attempt that has not yet succeeded.';
    $lines[] = 'When play uncovers a HIDDEN way without achieving the goal, emit a reveal_quest_approach action with details.goal {quest_id, approach_id, reason}.';

    return implode("\n", $lines);
  }

  /**
   * Complete a quest.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int|null $character_id
   *   Character ID.
   * @param string $outcome
   *   Outcome: success, failure, partial, abandoned.
   *
   * @return array
   *   Quest completion data including rewards.
   */
  public function completeQuest(
    int $campaign_id,
    string $quest_id,
    ?int $character_id = NULL,
    string $outcome = 'success'
  ): array {
    if ($character_id === NULL || $character_id <= 0) {
      throw new \InvalidArgumentException('Quest completion requires a positive character_id.');
    }
    // A quest is completed as a success or a failure. A quest the story has
    // moved past is superseded (StorylineQuestLifecycleService), not
    // completed: it pays nothing and costs nothing.
    $outcome = strtolower(trim($outcome));
    if (!in_array($outcome, ['success', 'failure'], TRUE)) {
      throw new \InvalidArgumentException(sprintf("Quest completion outcome must be 'success' or 'failure'; got '%s' (campaign_id=%d, quest_id=%s).", $outcome, $campaign_id, $quest_id));
    }

    $now = $this->time->getRequestTime();
    $progress_record = $this->loadProgress($campaign_id, $quest_id, $character_id);
    $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
    if (!is_array($quest)) {
      throw new \RuntimeException(sprintf(
        'Quest not found for completion (campaign_id=%d, quest_id=%s).',
        $campaign_id,
        $quest_id
      ));
    }

    $goal = $this->loadQuestGoal($quest);
    if ($goal !== NULL && $goal['resolved'] === NULL && strtolower(trim($outcome)) === 'success') {
      // A goal is achieved through an approach, so the way is always on record.
      throw new \DomainException('quest_goal_unresolved:' . $quest_id);
    }

    $already_completed = !empty($progress_record['completed_at'])
      || in_array(strtolower((string) ($quest['status'] ?? '')), StorylineManagerService::SETTLED_QUEST_STATUSES, TRUE);
    $progress_character_id = !empty($progress_record['character_id'])
      ? (int) $progress_record['character_id']
      : $character_id;
    // Validate reward contract and canonical reward target before mutating quest state.
    $achieved_approach = $goal !== NULL && $goal['resolved'] !== NULL
      ? QuestGoalContract::approach($goal, $goal['resolved']['approach_id'])
      : NULL;
    // The approach that achieved the goal may carry its own reward.
    $rewards = QuestRewardContract::validate(
      $achieved_approach['rewards'] ?? json_decode((string) ($quest['generated_rewards'] ?? ''), TRUE),
      $quest_id
    );
    $reward_target = $this->resolveQuestRewardCharacterTarget($campaign_id, $character_id);
    if ($reward_target === NULL) {
      throw new \RuntimeException(sprintf(
        'Unable to resolve campaign character reward target (campaign_id=%d, character_id=%d).',
        $campaign_id,
        $character_id
      ));
    }
    $reward_claim_character_id = (int) ($reward_target['row_id'] ?? 0);
    if ($reward_claim_character_id <= 0) {
      throw new \RuntimeException(sprintf(
        'Resolved reward target is missing a valid row id (campaign_id=%d, character_id=%d).',
        $campaign_id,
        $character_id
      ));
    }
    if ($outcome === 'success') {
    }
    $rewards_applied = [];
    $narrator_notes = [];
    $succeeded = strtolower(trim($outcome)) === 'success';
    if ($this->questStanding === NULL) {
      throw new \RuntimeException('QuestInstitutionDispositionMutationService is required to apply quest standing.');
    }
    $reward_transaction = $this->database->startTransaction();
    try {
      $completion_objective_states = json_decode((string) ($progress_record['objective_states'] ?? '[]'), TRUE);
      if ($succeeded && is_array($completion_objective_states)) {
        $this->transferQuestCompletionTurnInCollectibles(
          $campaign_id,
          $quest,
          $completion_objective_states,
          $progress_character_id
        );
      }

      (new CampaignQuestStorage($this->database))->updateProgress($campaign_id, $quest_id, [
        'completed_at' => $now,
        'outcome' => $outcome,
      ], [['character_id', $progress_character_id]]);
      (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $quest_id, [
        'status' => $succeeded ? 'completed' : 'failed',
      ]);

      $reward_claim_started = $this->beginQuestRewardGrant($campaign_id, $quest_id, $reward_claim_character_id);
      if ($reward_claim_started) {
        $rewards_applied = $succeeded ? $this->applyQuestRewardsToTarget($reward_target, $rewards) : [];
        $rewards_applied['standing'] = $this->questStanding->applyQuestCompletionStanding($campaign_id, $quest, (string) $reward_target['instance_id'], $succeeded, $rewards['reputation']);
        $this->finalizeQuestRewardGrant($campaign_id, $quest_id, $reward_claim_character_id, $rewards_applied);
      }
      // Quests belong to the party: every other member earns the experience
      // and the standing. Gold and items go once, to the character who
      // completed the quest.
      foreach ($this->partyCharacterRowIds($campaign_id) as $member_row_id) {
        if ($member_row_id === $reward_claim_character_id) {
          continue;
        }
        if ($this->beginQuestRewardGrant($campaign_id, $quest_id, $member_row_id)) {
          $member_target = $this->resolveQuestRewardCharacterTarget($campaign_id, $member_row_id);
          $member_applied = [];
          if ($succeeded && $rewards['xp'] > 0) {
            $this->applyQuestXpReward($member_target, $rewards['xp']);
            $member_applied['xp'] = $rewards['xp'];
          }
          $member_applied['standing'] = $this->questStanding->applyQuestCompletionStanding($campaign_id, $quest, (string) $member_target['instance_id'], $succeeded, $rewards['reputation']);
          $this->finalizeQuestRewardGrant($campaign_id, $quest_id, $member_row_id, $member_applied);
        }
      }
      $this->logQuestEvent(
        $campaign_id,
        $quest_id,
        'completed',
        ['outcome' => $outcome, 'rewards' => $rewards, 'rewards_applied' => $rewards_applied, 'approach' => $goal['resolved'] ?? NULL],
        "Quest completed with outcome: $outcome",
        $character_id
      );
      if (!$already_completed) {
        $narrator_notes[] = $this->postQuestCompletionNarratorNote($campaign_id, $quest, $character_id);
      }

      $this->notifyStorylineManager($campaign_id, $quest_id, 'quest_completed', $character_id, [
        'outcome' => $outcome,
        'status' => 'completed',
      ]);
    }
    catch (\Throwable $exception) {
      $reward_transaction->rollBack();
      throw $exception;
    }
    unset($reward_transaction);

    $this->logger->info('Completed quest @quest with outcome @outcome', [
      '@quest' => $quest_id,
      '@outcome' => $outcome,
    ]);

    return [
      'success' => TRUE,
      'quest_id' => $quest_id,
      'outcome' => $outcome,
      'rewards' => $rewards,
      'rewards_applied' => $rewards_applied,
      'completed_at' => $now,
      'narrator_notes' => array_values(array_filter($narrator_notes, static fn($note): bool => is_string($note) && trim($note) !== '')),
    ];
  }

  /**
   * Post a narrator note when an objective is completed.
   */
  protected function postQuestObjectiveCompletionNarratorNote(
    int $campaign_id,
    array $quest,
    string $objective_id,
    ?int $character_id,
    string $next_step = ''
  ): string {
    $quest_name = trim((string) ($quest['quest_name'] ?? $quest['name'] ?? $quest['quest_id'] ?? 'Quest'));
    $objective_label = $this->resolveQuestObjectiveNarrationLabel($quest, $objective_id);
    $objective_label = $objective_label !== '' ? $this->normalizeQuestNarratorSentence($objective_label) : '';
    $message = $objective_label !== ''
      ? sprintf('Objective completed for %s: %s', $quest_name, $objective_label)
      : sprintf('Objective completed for %s.', $quest_name);
    $next_step = trim($next_step);
    if ($next_step !== '') {
      $message .= "\nNext step: " . $this->normalizeQuestNarratorSentence($next_step);
    }

    $this->postQuestNarratorNote($campaign_id, $quest, $message, [
      'event' => 'quest_objective_completed',
      'message_class' => 'quest_objective_completion',
      'quest_id' => (string) ($quest['quest_id'] ?? ''),
      'objective_id' => $objective_id,
      'character_id' => $character_id,
      'next_step' => $next_step,
    ]);
    return $message;
  }

  /**
   * Post a narrator note when a quest is completed.
   */
  protected function postQuestCompletionNarratorNote(int $campaign_id, array $quest, ?int $character_id): string {
    $quest_name = trim((string) ($quest['quest_name'] ?? $quest['name'] ?? $quest['quest_id'] ?? 'Quest'));
    // $quest was loaded before the goal was resolved, so read the goal fresh.
    $current = $this->loadCampaignQuest($campaign_id, (string) ($quest['quest_id'] ?? ''));
    $goal = is_array($current) ? $this->loadQuestGoal($current) : NULL;
    $message = $goal !== NULL && $goal['resolved'] !== NULL
      ? sprintf('Quest completed: %s. %s.', $quest_name, rtrim($goal['resolved']['outcome_label'], '.'))
      : sprintf('Quest completed: %s. All goals accomplished.', $quest_name);
    $this->postQuestNarratorNote($campaign_id, $quest, $message, [
      'event' => 'quest_completed',
      'message_class' => 'quest_completion',
      'quest_id' => (string) ($quest['quest_id'] ?? ''),
      'character_id' => $character_id,
    ]);
    return $message;
  }

  /**
   * Post a narrator quest note to the deterministic room chat path.
   */
  protected function postQuestNarratorNote(int $campaign_id, array $quest, string $message, array $metadata = []): void {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('Quest narrator note requires a valid campaign_id.');
    }
    if (trim($message) === '') {
      throw new \InvalidArgumentException('Quest narrator note requires a non-empty message.');
    }
    if (!$this->chatSessionManager) {
      throw new \RuntimeException('ChatSessionManager is required to post quest narrator notes.');
    }

    [$dungeon_id, $room_id, $room_name] = $this->resolveQuestNarrationContext($campaign_id, $quest);
    if ($dungeon_id === '' || $room_id === '') {
      throw new \RuntimeException('Quest narrator note requires resolved dungeon_id and room_id context.');
    }

    $this->appendQuestNarratorNoteToLegacyRoomChat($campaign_id, $dungeon_id, $room_id, $message, $metadata);

    $source_template_id = strtolower(trim((string) ($quest['source_template_id'] ?? $quest['quest_id'] ?? '')));
    if (
      $source_template_id === 'tavern_storyline_leads'
      && ($metadata['event'] ?? '') === 'quest_objective_completed'
    ) {
      return;
    }

    $room_session = $this->chatSessionManager->ensureRoomSession($campaign_id, $dungeon_id, $room_id, $room_name);
    $session_id = (int) ($room_session['id'] ?? 0);
    if ($session_id <= 0) {
      throw new \RuntimeException('Failed to resolve room chat session for quest narrator note.');
    }
    $this->chatSessionManager->postMessage(
      $session_id,
      $campaign_id,
      'Narrator',
      'narrator',
      '',
      $message,
      'narrative',
      'public',
      $metadata
    );
  }

  /**
   * Append narrator quest notes to the legacy room-chat transcript used by hexmap.
   */
  protected function appendQuestNarratorNoteToLegacyRoomChat(
    int $campaign_id,
    string $dungeon_id,
    string $room_id,
    string $message,
    array $metadata = []
  ): bool {
    // Quest narrator chat authority is the normalized room chat session tables.
    // Avoid decoding/rewriting large dungeon_data blobs on narrator updates.
    return TRUE;
  }

  /**
   * Find room key by runtime room id or canonical source room id.
   */
  protected function findQuestNarrationRoomIndex(array $rooms, string $room_id): int|string|null {
    if ($room_id === '') {
      return NULL;
    }

    if (isset($rooms[$room_id]) && is_array($rooms[$room_id])) {
      return $room_id;
    }

    foreach ($rooms as $key => $room) {
      if (!is_array($room)) {
        continue;
      }
      $candidate_room_id = trim((string) ($room['room_id'] ?? $room['id'] ?? ''));
      $candidate_source_room_id = trim((string) ($room['source_room_id'] ?? ''));
      if ($candidate_room_id === $room_id || ($candidate_source_room_id !== '' && $candidate_source_room_id === $room_id)) {
        return $key;
      }
    }

    return NULL;
  }

  /**
   * Resolve dungeon+room context for quest narrator notes.
   *
   * @return array{0:string,1:string,2:string}
   */
  protected function resolveQuestNarrationContext(int $campaign_id, array $quest): array {
    $room_id = trim((string) ($quest['location_id'] ?? ''));
    $room_name = '';
    if ($room_id !== '') {
      $room_row = $this->database->select('dc_campaign_districts', 'r')
        ->fields('r', ['name'])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', $room_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (is_array($room_row)) {
        $room_name = trim((string) ($room_row['name'] ?? ''));
      }
    }

    $dungeon_row = $this->loadLatestQuestNarrationDungeonRow($campaign_id, $room_id);
    $dungeon_id = is_array($dungeon_row) ? trim((string) ($dungeon_row['dungeon_id'] ?? '')) : '';

    if ($room_id === '' && is_array($dungeon_row)) {
      $dungeon_data = json_decode((string) ($dungeon_row['dungeon_data'] ?? '{}'), TRUE);
      if (is_array($dungeon_data)) {
        $room_id = trim((string) ($dungeon_data['active_room_id'] ?? ''));
      }
    }

    if ($room_name === '' && $room_id !== '') {
      $room_row = $this->database->select('dc_campaign_districts', 'r')
        ->fields('r', ['name'])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', $room_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (is_array($room_row)) {
        $room_name = trim((string) ($room_row['name'] ?? ''));
      }
    }

    return [$dungeon_id, $room_id, $room_name];
  }

  /**
   * Load the latest dungeon snapshot row for narrator quest notes.
   *
   * When a room id is provided, prefer the newest snapshot that actually
   * contains that room instead of blindly using the newest dungeon row.
   *
   * @return array<string, mixed>|null
   *   The resolved dungeon row, or NULL when none exist.
   */
  protected function loadLatestQuestNarrationDungeonRow(int $campaign_id, string $room_id = ''): ?array {
    $rows = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['id', 'dungeon_id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    if ($rows === []) {
      return NULL;
    }

    $room_id = trim($room_id);
    if ($room_id === '') {
      return $rows[0];
    }

    foreach ($rows as $row) {
      $dungeon_data = json_decode((string) ($row['dungeon_data'] ?? '{}'), TRUE);
      if (!is_array($dungeon_data)) {
        continue;
      }
      foreach ((array) ($dungeon_data['room_ids'] ?? []) as $listed_room_id) {
        if (trim((string) $listed_room_id) === $room_id) {
          return $row;
        }
      }
      $rooms = is_array($dungeon_data['rooms'] ?? NULL) ? $dungeon_data['rooms'] : [];
      if ($this->findQuestNarrationRoomIndex($rooms, $room_id) !== NULL) {
        return $row;
      }
    }

    return $rows[0];
  }

  /**
   * Resolve a display label for a quest objective.
   */
  protected function resolveQuestObjectiveNarrationLabel(array $quest, string $objective_id): string {
    $objective_id = trim($objective_id);
    if ($objective_id === '') {
      return '';
    }

    $phases = json_decode((string) ($quest['objective_states'] ?? $quest['generated_objectives'] ?? '[]'), TRUE);
    if (!is_array($phases)) {
      return $objective_id;
    }

    foreach ($phases as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $label = $this->findObjectiveNarrationLabelInNodes((array) ($phase['objectives'] ?? []), $objective_id);
      if ($label !== '') {
        return $label;
      }
    }

    return $objective_id;
  }

  /**
   * Resolve the next objective narration label for a quest progress snapshot.
   */
  protected function resolveNextObjectiveNarrationLabel(array $objective_states, int $current_phase): string {
    if (!is_array($objective_states) || $objective_states === []) {
      return '';
    }

    $phase_rows = array_values(array_filter($objective_states, static fn($row): bool => is_array($row)));
    usort($phase_rows, static function (array $left, array $right): int {
      return ((int) ($left['phase'] ?? 0)) <=> ((int) ($right['phase'] ?? 0));
    });

    $min_phase = max(1, $current_phase);
    foreach ($phase_rows as $phase_row) {
      $phase = (int) ($phase_row['phase'] ?? 0);
      if ($phase < $min_phase) {
        continue;
      }

      $objectives = $this->collectObjectivesForDisplay((array) ($phase_row['objectives'] ?? []), TRUE);
      foreach ($objectives as $objective) {
        if (!is_array($objective)) {
          continue;
        }
        $label = $this->resolveObjectiveNarrationLabelFromState($objective);
        if ($label !== '') {
          return $label;
        }
      }
    }

    return '';
  }

  /**
   * Resolve a readable narration label for an objective state node.
   */
  protected function resolveObjectiveNarrationLabelFromState(array $objective): string {
    $description = trim((string) ($objective['description'] ?? ''));
    if ($description === '') {
      return trim((string) ($objective['objective_id'] ?? ''));
    }

    foreach ([
      'item' => 'item_label',
      'target' => 'target_label',
      'location' => 'location_label',
      'destination' => 'destination_label',
    ] as $field => $label_field) {
      $value = trim((string) ($objective[$field] ?? ''));
      if ($value === '') {
        continue;
      }
      $label = trim((string) ($objective[$label_field] ?? $this->humanizeQuestReference($value)));
      if ($label !== '' && $label !== $value) {
        $description = str_replace($value, $label, $description);
      }
    }

    return trim($description);
  }

  /**
   * Ensure narrator note fragments end with terminal punctuation.
   */
  protected function normalizeQuestNarratorSentence(string $text): string {
    $trimmed = trim($text);
    if ($trimmed === '') {
      return '';
    }
    if (preg_match('/[.!?]$/', $trimmed)) {
      return $trimmed;
    }
    return $trimmed . '.';
  }

  /**
   * Recursively find the best narration label for an objective.
   */
  protected function findObjectiveNarrationLabelInNodes(array $nodes, string $objective_id): string {
    foreach ($nodes as $node) {
      if (!is_array($node)) {
        continue;
      }
      if ((string) ($node['objective_id'] ?? '') === $objective_id) {
        return trim((string) ($node['description'] ?? $objective_id));
      }
      foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
        $label = $this->findObjectiveNarrationLabelInNodes((array) ($node[$children_key] ?? []), $objective_id);
        if ($label !== '') {
          return $label;
        }
      }
    }
    return '';
  }

  /**
   * Apply quest rewards to the owning character exactly once on completion.
   *
   * @param array<string, mixed> $rewards
   *   Normalized generated reward payload.
   *
   * @return array<string, mixed>
   *   Reward amounts that were persisted.
   */
  protected function applyQuestRewards(int $campaign_id, ?int $character_id, array $rewards): array {
    if ($campaign_id <= 0 || $character_id === NULL || $character_id <= 0) {
      throw new \InvalidArgumentException('Quest reward application requires a valid campaign_id and character_id.');
    }

    $reward_target = $this->resolveQuestRewardCharacterTarget($campaign_id, $character_id);
    if ($reward_target === NULL) {
      throw new \RuntimeException(sprintf(
        'Unable to resolve campaign character reward target (campaign_id=%d, character_id=%d).',
        $campaign_id,
        $character_id
      ));
    }

    return $this->applyQuestRewardsToTarget($reward_target, $rewards);
  }

  /**
   * Apply canonical quest rewards to a resolved campaign-runtime target row.
   *
   * @param array<string, mixed> $reward_target
   *   Canonical runtime target metadata.
   * @param array<string, mixed> $rewards
   *   Canonical quest rewards payload.
   *
   * @return array<string, mixed>
   *   Reward amounts that were persisted.
   */
  protected function applyQuestRewardsToTarget(array $reward_target, array $rewards): array {
    $row_id = (int) ($reward_target['row_id'] ?? 0);
    if ($row_id <= 0) {
      throw new \RuntimeException('Quest reward target is missing canonical row_id.');
    }

    $normalized_items = QuestRewardContract::normalizeItems($rewards['items'] ?? []);
    $applied = [];

    $xp = (int) $rewards['xp'];
    if ($xp > 0) {
      $this->applyQuestXpReward($reward_target, $xp);
      $applied['xp'] = $xp;
    }

    $gold = (int) $rewards['gold'];
    if ($gold > 0) {
      $this->applyQuestGoldReward($reward_target, $gold);
      $applied['gold'] = $gold;
    }

    if ($normalized_items !== []) {
      $applied_items = $this->applyQuestItemRewards($reward_target, $normalized_items);
      if ($applied_items !== []) {
        $applied['items'] = $applied_items;
      }
    }

    return $applied;
  }

  /**
   * Resolve the authoritative campaign character row that receives quest rewards.
   *
   * @return array<string, mixed>|null
   *   Reward target metadata (row id + campaign scope), or NULL when missing.
   */
  protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
    $runtime_row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'campaign_id', 'instance_id', 'type'])
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'pc')
      ->condition('id', $character_id);

    $row = $runtime_row
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if ($row) {
      return [
        'row_id' => (int) ($row['id'] ?? 0),
        'campaign_id' => (int) ($row['campaign_id'] ?? $campaign_id),
        'instance_id' => (string) ($row['instance_id'] ?? ''),
      ];
    }

    $source_rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'campaign_id', 'instance_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'pc')
      ->condition('character_id', $character_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (!is_array($source_rows) || $source_rows === []) {
      return NULL;
    }
    if (count($source_rows) !== 1) {
      throw new \RuntimeException(sprintf(
        'Ambiguous campaign character reward target (campaign_id=%d, character_id=%d, matches=%d).',
        $campaign_id,
        $character_id,
        count($source_rows)
      ));
    }

    $source = $source_rows[0];
    return [
      'row_id' => (int) ($source['id'] ?? 0),
      'campaign_id' => (int) ($source['campaign_id'] ?? $campaign_id),
      'instance_id' => (string) ($source['instance_id'] ?? ''),
    ];
  }

  /**
   * Persist quest XP rewards into canonical campaign character state.
   *
   * @param array<string, mixed> $target
   *   Reward target metadata.
   */
  protected function applyQuestXpReward(array $target, int $xp): void {
    if ($xp <= 0) {
      return;
    }
    if (!$this->characterStateService) {
      throw new \RuntimeException('CharacterStateService is required to apply XP quest rewards.');
    }

    $this->characterStateService->gainExperience(
      (string) ($target['row_id'] ?? 0),
      $xp,
      (int) ($target['campaign_id'] ?? 0),
      (string) ($target['instance_id'] ?? '')
    );
  }

  /**
   * Persist quest gold rewards into canonical campaign character state.
   *
   * @param array<string, mixed> $target
   *   Reward target metadata.
   */
  protected function applyQuestGoldReward(array $target, int $gold): void {
    if ($gold <= 0) {
      return;
    }
    if (!$this->characterStateService) {
      throw new \RuntimeException('CharacterStateService is required to apply gold quest rewards.');
    }

    $character_id = (string) ($target['row_id'] ?? 0);
    $campaign_id = (int) ($target['campaign_id'] ?? 0);
    $instance_id = (string) ($target['instance_id'] ?? '');

    $state = $this->characterStateService->getState($character_id, $campaign_id, $instance_id);
    $inventory = is_array($state['inventory'] ?? NULL) ? $state['inventory'] : [];
    $raw_currency = is_array($inventory['currency'] ?? NULL)
      ? $inventory['currency']
      : (is_array($state['currency'] ?? NULL) ? $state['currency'] : []);

    $currency = DowntimeEconomyRules::normalizeCurrencyDenominations(
      $raw_currency,
      isset($state['gold']) ? (float) $state['gold'] : NULL
    );
    $currency['gp'] = (int) ($currency['gp'] ?? 0) + $gold;

    $state['inventory'] = $inventory;
    $state['inventory']['currency'] = $currency;
    $state['currency'] = $currency;
    $state['gold'] = (int) ($currency['gp'] ?? 0);
    if (!isset($state['basicInfo']) || !is_array($state['basicInfo'])) {
      $state['basicInfo'] = [];
    }
    $state['basicInfo']['gold'] = (int) ($currency['gp'] ?? 0);

    $this->characterStateService->setState($character_id, $state, NULL, $campaign_id, $instance_id);
  }

  /**
   * Persist normalized quest item rewards into campaign inventory state.
   *
   * @param array<string, mixed> $target
   *   Reward target metadata.
   * @param array<int, array<string, mixed>> $items
   *   Normalized reward items.
   *
   * @return array<int, array<string, mixed>>
   *   Applied item grants.
   */
  protected function applyQuestItemRewards(array $target, array $items): array {
    if ($items === []) {
      return [];
    }
    if (!$this->inventoryManagementService) {
      throw new \RuntimeException('InventoryManagementService is required to apply item quest rewards.');
    }

    $granted = [];
    $owner_id = (string) ($target['row_id'] ?? 0);
    $campaign_id = (int) ($target['campaign_id'] ?? 0);

    foreach ($items as $item_reward) {
      if (!is_array($item_reward)) {
        continue;
      }

      $item_id = trim((string) ($item_reward['item_id'] ?? ''));
      if ($item_id === '') {
        continue;
      }
      $quantity = max(1, (int) ($item_reward['quantity'] ?? 1));
      $source = is_array($item_reward['source'] ?? NULL) ? $item_reward['source'] : [];

      $item_name = trim((string) ($source['name'] ?? $source['item_name'] ?? ''));
      if ($item_name === '') {
        $item_name = $this->humanizeQuestReference($item_id);
      }
      $item_type = trim((string) ($source['item_type'] ?? $source['type'] ?? 'treasure'));
      if ($item_type === '') {
        $item_type = 'treasure';
      }

      $inventory_item = [
        'id' => $item_id,
        'name' => $item_name !== '' ? $item_name : 'Quest Reward',
        'item_type' => $item_type,
        'type' => $item_type,
      ];
      if (!empty($source['description'])) {
        $inventory_item['description'] = (string) $source['description'];
      }

      $this->inventoryManagementService->addItemToInventory(
        $owner_id,
        'character',
        $inventory_item,
        'carried',
        $quantity,
        $campaign_id
      );

      $granted[] = [
        'item_id' => $item_id,
        'quantity' => $quantity,
      ];
    }

    return $granted;
  }

  /**
   * Start an atomic quest reward claim for this quest+character scope.
   *
   * @return bool
   *   TRUE when this request owns reward application, FALSE when already claimed.
   */
  protected function beginQuestRewardGrant(int $campaign_id, string $quest_id, ?int $character_id): bool {
    if ($campaign_id <= 0 || trim($quest_id) === '' || $character_id === NULL || $character_id <= 0) {
      throw new \InvalidArgumentException('Reward claim start requires campaign_id, quest_id, and character_id.');
    }

    try {
      $this->database->insert('dc_campaign_quest_rewards_claimed')
        ->fields([
          'campaign_id' => $campaign_id,
          'quest_id' => $quest_id,
          'character_id' => $character_id,
          'reward_data' => json_encode(['status' => 'pending'], JSON_UNESCAPED_UNICODE),
          'claimed_at' => $this->time->getRequestTime(),
        ])
        ->execute();
      return TRUE;
    }
    catch (IntegrityConstraintViolationException) {
      return FALSE;
    }
  }

  /**
   * Finalize an active quest reward claim record.
   *
   * @param array<string, mixed> $reward_data
   *   Applied reward payload.
   */
  protected function finalizeQuestRewardGrant(int $campaign_id, string $quest_id, ?int $character_id, array $reward_data): void {
    if ($campaign_id <= 0 || trim($quest_id) === '' || $character_id === NULL || $character_id <= 0) {
      throw new \InvalidArgumentException('Reward claim finalize requires campaign_id, quest_id, and character_id.');
    }

    $updated = (int) $this->database->update('dc_campaign_quest_rewards_claimed')
      ->fields([
        'reward_data' => json_encode($reward_data, JSON_UNESCAPED_UNICODE),
        'claimed_at' => $this->time->getRequestTime(),
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest_id)
      ->condition('character_id', $character_id)
      ->execute();
    if ($updated !== 1) {
      throw new \RuntimeException(sprintf(
        'Failed to finalize reward claim row (campaign_id=%d, quest_id=%s, character_id=%d).',
        $campaign_id,
        $quest_id,
        $character_id
      ));
    }
  }

  /**
   * Get active quests for a character.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param int $character_id
   *   Character ID.
   *
   * @return array
   *   Array of active quests with progress.
   */
  public function getActiveQuests(int $campaign_id, int $character_id): array {
    $active = array_values(array_filter(
      $this->loadCharacterQuestRows($campaign_id, $character_id),
      static function (array $quest): bool {
        return in_array(strtolower((string) ($quest['status'] ?? '')), ['active', 'ready_for_turn_in'], TRUE)
          && empty($quest['completed_at']);
      }
    ));

    $reconciled = FALSE;
    foreach ($active as $quest) {
      $quest_id = trim((string) ($quest['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }
      $progress_character_id = isset($quest['character_id']) ? (int) $quest['character_id'] : 0;
      if ($progress_character_id > 0) {
        continue;
      }
      if ($this->startQuest($campaign_id, $quest_id, $character_id)) {
        $reconciled = TRUE;
      }
    }

    if ($reconciled) {
      $active = array_values(array_filter(
        $this->loadCharacterQuestRows($campaign_id, $character_id),
        static function (array $quest): bool {
          return in_array(strtolower((string) ($quest['status'] ?? '')), ['active', 'ready_for_turn_in'], TRUE)
            && empty($quest['completed_at']);
        }
      ));
    }

    $hydrated = [];
    foreach ($active as $quest) {
      if (!is_array($quest)) {
        continue;
      }

      $quest = $this->normalizeQuestPromptRow($quest);
      $current_phase = max(1, (int) ($quest['current_phase'] ?? 1));
      $quest['current_objectives'] = $this->getObjectivesForPhase($quest, $current_phase, TRUE);
      $quest['next_objectives'] = $this->getObjectivesForPhase($quest, $current_phase + 1, FALSE);
      $hydrated[] = $quest;
    }

    return $hydrated;
  }

  /**
   * Get quest offers at a location.
   */
  public function getOfferQuests(int $campaign_id, string $location_id, int $character_id): array {
    return array_values(array_filter(
      $this->getAvailableQuests($campaign_id, $location_id, $character_id),
      static function (array $quest): bool {
        return in_array(
          strtolower((string) ($quest['status'] ?? '')),
          ['offered', 'available'],
          TRUE,
        );
      }
    ));
  }

  /**
   * Get quest leads at a location.
   */
  public function getLeadQuests(int $campaign_id, string $location_id, int $character_id): array {
    return array_values(array_filter(
      $this->getAvailableQuests($campaign_id, $location_id, $character_id),
      static function (array $quest): bool {
        return strtolower((string) ($quest['status'] ?? '')) === 'lead';
      }
    ));
  }

  /**
   * Get campaign-scoped quest tracking records.
   *
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Campaign-level quest tracking rows.
   */
  public function getCampaignQuestTracking(int $campaign_id): array {
    return $this->loadCampaignQuestRows($campaign_id);
  }

  /**
   * Get character-scoped quest tracking records.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param int $character_id
   *   Character ID.
   *
   * @return array
   *   Character-level quest tracking rows.
   */
  public function getCharacterQuestTracking(int $campaign_id, int $character_id): array {
    return $this->loadCharacterQuestRows($campaign_id, $character_id);
  }

  // Phase 4 (object-state authority): the legacy public single-quest read
  // getQuestState() is REMOVED. It inferred one quest's current state by
  // loading the character/campaign quest *list* and filtering it, which is the
  // exact list-inference anti-pattern the reconciliation eliminates. The single
  // canonical quest current-state authority is now QuestStateService, which
  // performs direct single-quest retrieval by canonical identity and binds the
  // canonical quest template. QuestTrackerService remains collection/progress
  // write orchestration only; if it ever needs a single-quest read it must
  // delegate to that owner. There is no compatibility adapter or fallback.

  /**
   * Load quest rows visible to a character, overlaying the best progress scope.
   *
   * Character journals need more than rows that already have direct
   * character-owned progress: they must also surface campaign-scoped active
   * quests and newly available leads that were introduced through dialogue.
   *
   * @return array<int, array<string, mixed>>
   *   Quest rows with progress fields merged in when available.
   */
  protected function loadCharacterQuestRows(int $campaign_id, int $character_id): array {
    $tracking_ids = $this->resolveQuestTrackingCharacterIds($campaign_id, $character_id);
    if ($campaign_id <= 0 || $tracking_ids === []) {
      return [];
    }

    $quests = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('q.campaign_id', $campaign_id)
      ->orderBy('q.created_at', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    if ($quests === []) {
      return [];
    }

    $progress_rows = $this->database->select('dc_campaign_quest_progress', 'qp')
      ->fields('qp')
      ->condition('qp.campaign_id', $campaign_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $progress_by_quest = [];
    foreach ($progress_rows as $row) {
      $quest_id = trim((string) ($row['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }

      $scope_rank = $this->rankQuestProgressScope($row, $tracking_ids);
      if ($scope_rank === NULL) {
        continue;
      }

      if (!isset($progress_by_quest[$quest_id])) {
        $progress_by_quest[$quest_id] = ['rank' => $scope_rank, 'row' => $row];
        continue;
      }

      $existing = $progress_by_quest[$quest_id];
      $existing_rank = (int) ($existing['rank'] ?? PHP_INT_MAX);
      $existing_updated = (int) (($existing['row']['last_updated'] ?? 0));
      $candidate_updated = (int) ($row['last_updated'] ?? 0);
      if ($scope_rank < $existing_rank || ($scope_rank === $existing_rank && $candidate_updated > $existing_updated)) {
        $progress_by_quest[$quest_id] = ['rank' => $scope_rank, 'row' => $row];
      }
    }

    $merged_rows = [];
    foreach ($quests as $quest) {
      $quest_id = trim((string) ($quest['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }

      $merged = $quest;
      $progress = $progress_by_quest[$quest_id]['row'] ?? NULL;
      if (is_array($progress)) {
        foreach (['character_id', 'party_id', 'objective_states', 'current_phase', 'started_at', 'last_updated', 'completed_at', 'outcome'] as $field) {
          $merged[$field] = $progress[$field] ?? NULL;
        }
      }
      $merged_rows[] = $merged;
    }

    return $this->dedupeOpenQuestRowsByTemplate($merged_rows);
  }

  /**
   * Load quest rows for the campaign journal, overlaying the best progress row.
   *
   * @return array<int, array<string, mixed>>
   *   Quest rows with progress fields merged in when available.
   */
  protected function loadCampaignQuestRows(int $campaign_id): array {
    if ($campaign_id <= 0) {
      return [];
    }

    $quests = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('q.campaign_id', $campaign_id)
      ->orderBy('q.created_at', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    if ($quests === []) {
      return [];
    }

    $progress_rows = $this->database->select('dc_campaign_quest_progress', 'qp')
      ->fields('qp')
      ->condition('qp.campaign_id', $campaign_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $progress_by_quest = [];
    foreach ($progress_rows as $row) {
      $quest_id = trim((string) ($row['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }

      $scope_rank = $this->rankCampaignProgressScope($row);
      if (!isset($progress_by_quest[$quest_id])) {
        $progress_by_quest[$quest_id] = ['rank' => $scope_rank, 'row' => $row];
        continue;
      }

      $existing = $progress_by_quest[$quest_id];
      $existing_rank = (int) ($existing['rank'] ?? PHP_INT_MAX);
      $existing_updated = (int) ($existing['row']['last_updated'] ?? 0);
      $candidate_updated = (int) ($row['last_updated'] ?? 0);
      if ($scope_rank < $existing_rank || ($scope_rank === $existing_rank && $candidate_updated > $existing_updated)) {
        $progress_by_quest[$quest_id] = ['rank' => $scope_rank, 'row' => $row];
      }
    }

    $merged_rows = [];
    foreach ($quests as $quest) {
      $quest_id = trim((string) ($quest['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }

      $merged = $quest;
      $progress = $progress_by_quest[$quest_id]['row'] ?? NULL;
      if (is_array($progress)) {
        foreach (['character_id', 'party_id', 'objective_states', 'current_phase', 'started_at', 'last_updated', 'completed_at', 'outcome'] as $field) {
          $merged[$field] = $progress[$field] ?? NULL;
        }
      }
      $merged_rows[] = $merged;
    }

    return $this->dedupeOpenQuestRowsByTemplate($merged_rows);
  }

  /**
   * Deduplicate open quest rows by campaign source identity.
   *
   * @param array<int, array<string, mixed>> $rows
   *   Quest rows with merged progress.
   *
   * @return array<int, array<string, mixed>>
   *   Quest rows with duplicate open entries removed.
   */
  protected function dedupeOpenQuestRowsByTemplate(array $rows): array {
    if ($rows === []) {
      return [];
    }

    $open_status_rank = [
      'active' => 0,
      'ready_for_turn_in' => 1,
      'offered' => 2,
      'lead' => 3,
      'available' => 4,
    ];

    $deduped = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }

      $status = strtolower(trim((string) ($row['status'] ?? '')));
      $template_id = trim((string) ($row['source_template_id'] ?? ''));
      $quest_id = trim((string) ($row['quest_id'] ?? ''));

      if ($quest_id === '') {
        continue;
      }

      $is_open = isset($open_status_rank[$status]);
      if ($template_id === '' || !$is_open) {
        $deduped[] = $row;
        continue;
      }

      $key = json_encode(['source', $template_id], JSON_THROW_ON_ERROR);
      if (!isset($deduped[$key])) {
        $deduped[$key] = $row;
        continue;
      }

      $existing = $deduped[$key];
      $existing_status = strtolower(trim((string) ($existing['status'] ?? '')));
      $existing_rank = $open_status_rank[$existing_status] ?? 99;
      $candidate_rank = $open_status_rank[$status] ?? 99;
      $existing_phase = max(1, (int) ($existing['current_phase'] ?? 1));
      $candidate_phase = max(1, (int) ($row['current_phase'] ?? 1));
      $existing_updated = (int) ($existing['last_updated'] ?? $existing['updated_at'] ?? 0);
      $candidate_updated = (int) ($row['last_updated'] ?? $row['updated_at'] ?? 0);
      $existing_created = (int) ($existing['created_at'] ?? 0);
      $candidate_created = (int) ($row['created_at'] ?? 0);
      $existing_id = (int) ($existing['id'] ?? 0);
      $candidate_id = (int) ($row['id'] ?? 0);

      $replace = FALSE;
      if ($candidate_rank < $existing_rank) {
        $replace = TRUE;
      }
      elseif ($candidate_rank === $existing_rank && $candidate_phase > $existing_phase) {
        $replace = TRUE;
      }
      elseif ($candidate_rank === $existing_rank && $candidate_phase === $existing_phase && $candidate_updated > $existing_updated) {
        $replace = TRUE;
      }
      elseif ($candidate_rank === $existing_rank && $candidate_phase === $existing_phase && $candidate_updated === $existing_updated && $candidate_created > $existing_created) {
        $replace = TRUE;
      }
      elseif ($candidate_rank === $existing_rank && $candidate_phase === $existing_phase && $candidate_updated === $existing_updated && $candidate_created === $existing_created && $candidate_id > $existing_id) {
        $replace = TRUE;
      }

      if ($replace) {
        $deduped[$key] = $row;
      }
    }

    $normalized = array_values(array_filter($deduped, 'is_array'));
    usort($normalized, static function (array $a, array $b): int {
      $a_created = (int) ($a['created_at'] ?? 0);
      $b_created = (int) ($b['created_at'] ?? 0);
      if ($a_created !== $b_created) {
        return $b_created <=> $a_created;
      }
      return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
    });

    return $normalized;
  }

  /**
   * Rank whether a progress row applies to the current character journal.
   *
   * Lower numbers are better. NULL means the row should not be considered.
   */
  protected function rankQuestProgressScope(array $row, array $tracking_ids): ?int {
    $character_id = isset($row['character_id']) ? (int) $row['character_id'] : 0;
    $party_id = isset($row['party_id']) ? (int) $row['party_id'] : 0;

    if ($character_id > 0) {
      $position = array_search($character_id, $tracking_ids, TRUE);
      return $position === FALSE ? NULL : (int) $position;
    }

    if ($party_id > 0) {
      return NULL;
    }

    return 1000;
  }

  /**
   * Rank quest progress rows for campaign-level journal views.
   */
  protected function rankCampaignProgressScope(array $row): int {
    $character_id = isset($row['character_id']) ? (int) $row['character_id'] : 0;
    $party_id = isset($row['party_id']) ? (int) $row['party_id'] : 0;
    if ($party_id > 0) {
      return 0;
    }
    if ($character_id > 0) {
      return 1;
    }
    return 2;
  }

  /**
   * Build a concise quest-context block for GM prompts when quests are referenced.
   */
  public function buildRelevantQuestPromptContext(int $campaign_id, ?int $character_id, string $player_text, int $max_quests = 3): string {
    $normalized_text = $this->normalizeQuestSearchText($player_text);
    if ($campaign_id <= 0 || $normalized_text === '') {
      return '';
    }

    $quest_reference_detected = $this->hasQuestReferenceCue($normalized_text);
    $status_review_detected = $this->hasQuestStatusReviewCue($normalized_text);
    $include_completed_context = $quest_reference_detected && $status_review_detected;

    if ($character_id !== NULL && $character_id > 0) {
      $quests = $include_completed_context
        ? $this->getCharacterQuestTracking($campaign_id, $character_id)
        : $this->getActiveQuests($campaign_id, $character_id);
    }
    else {
      $quests = array_values(array_filter($this->getCampaignQuestTracking($campaign_id), function (array $quest) use ($include_completed_context): bool {
        if ($include_completed_context) {
          return TRUE;
        }
        return empty($quest['completed_at']) && (($quest['status'] ?? '') === 'active');
      }));
    }

    if ($quests === []) {
      return '';
    }

    $quest_rows = [];
    foreach ($quests as $quest) {
      if (!is_array($quest)) {
        continue;
      }

      $quest = $this->normalizeQuestPromptRow($quest);
      $current_objectives = $this->getObjectivesForPhase($quest, (int) ($quest['current_phase'] ?? 1), !$include_completed_context);
      if ($current_objectives === []) {
        continue;
      }

      $quest['current_objectives'] = $current_objectives;
      $quest['next_objectives'] = empty($quest['completed_at'])
        ? $this->getObjectivesForPhase($quest, ((int) ($quest['current_phase'] ?? 1)) + 1, FALSE)
        : [];
      $quest['match_score'] = $this->scoreQuestAgainstPrompt($normalized_text, $quest);
      $quest_rows[] = $quest;
    }

    if ($quest_rows === []) {
      return '';
    }

    $matched = array_values(array_filter($quest_rows, static fn(array $quest): bool => (int) ($quest['match_score'] ?? 0) >= 4));

    if ($matched === [] && !$quest_reference_detected) {
      return '';
    }

    usort($quest_rows, static function (array $a, array $b): int {
      $score_compare = ((int) ($b['match_score'] ?? 0)) <=> ((int) ($a['match_score'] ?? 0));
      if ($score_compare !== 0) {
        return $score_compare;
      }

      return ((int) ($b['last_updated'] ?? 0)) <=> ((int) ($a['last_updated'] ?? 0));
    });

    $selected = array_slice($matched !== [] ? $quest_rows : $quest_rows, 0, max(1, $max_quests));
    if ($selected === []) {
      return '';
    }

    $lines = [
      '=== RELEVANT QUEST CONTEXT ===',
      'The player referenced quest progress, a quest item, or a quest target. Use the quest ids and objective ids below if you need to discuss or resolve quest work.',
    ];

    foreach ($selected as $quest) {
      $quest_id = (string) ($quest['quest_id'] ?? 'unknown_quest');
      $quest_name = (string) ($quest['quest_name'] ?? $quest_id);
      $status = (string) ($quest['status'] ?? 'active');
      $current_phase = max(1, (int) ($quest['current_phase'] ?? 1));
      $completion_note = !empty($quest['completed_at']) ? ', completed: yes' : '';
      $lines[] = "- {$quest_name} {quest_id: {$quest_id}} [status: {$status}, current_phase: {$current_phase}{$completion_note}]";

      foreach (array_slice($quest['current_objectives'] ?? [], 0, 3) as $objective) {
        $objective_label = !empty($objective['completed']) ? 'Completed objective' : 'Current objective';
        $lines[] = '  ' . $objective_label . ': ' . $this->formatObjectiveForPrompt($objective);
      }

      foreach (array_slice($quest['next_objectives'] ?? [], 0, 2) as $objective) {
        $lines[] = '  Upcoming objective: ' . $this->formatObjectiveForPrompt($objective);
      }
    }

    return implode("\n", $lines);
  }

  /**
   * Get campaign-level quest log entries.
   *
   * @param int $campaign_id
   *   Campaign ID.
   *
   * @return array
   *   Campaign log entries.
   */
  public function getCampaignQuestLog(int $campaign_id): array {
    return $this->database->select('dc_campaign_quest_log', 'ql')
      ->fields('ql')
      ->condition('campaign_id', $campaign_id)
      ->orderBy('timestamp', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Get character-level quest log entries.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param int $character_id
   *   Character ID.
   *
   * @return array
   *   Character log entries.
   */
  public function getCharacterQuestLog(int $campaign_id, int $character_id): array {
    $tracking_ids = $this->resolveQuestTrackingCharacterIds($campaign_id, $character_id);
    if ($tracking_ids === []) {
      return [];
    }

    return $this->database->select('dc_campaign_quest_log', 'ql')
      ->fields('ql')
      ->condition('campaign_id', $campaign_id)
      ->condition('character_id', $tracking_ids, 'IN')
      ->orderBy('timestamp', 'DESC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Get available quests at a location.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $location_id
   *   Location identifier.
   * @param int $character_id
   *   Character ID (to check prerequisites).
   *
   * @return array
   *   Array of available quests.
   */
  public function getAvailableQuests(
    int $campaign_id,
    string $location_id,
    int $character_id
  ): array {
    // TODO: Add prerequisite checking
    $quests = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('location_id', $location_id)
      ->condition('status', ['offered', 'lead', 'available'], 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return $quests;
  }

  /**
   * Find location quests clearly referenced by text for a character.
   */
  public function findMentionedAvailableQuests(
    int $campaign_id,
    string $location_id,
    int $character_id,
    string $text,
    int $max_matches = 3,
    int $minimum_score = 4
  ): array {
    $normalized_text = $this->normalizeQuestSearchText($text);
    if ($campaign_id <= 0 || $location_id === '' || $character_id <= 0 || $normalized_text === '') {
      return [];
    }

    $active_quests = $this->getActiveQuests($campaign_id, $character_id);
    $active_ids = array_fill_keys(array_map(static fn(array $quest): string => (string) ($quest['quest_id'] ?? ''), $active_quests), TRUE);
    $matches = [];
    $candidate_rows = [];

    foreach ($this->getAvailableQuests($campaign_id, $location_id, $character_id) as $quest) {
      if (is_array($quest)) {
        $candidate_rows[(string) ($quest['quest_id'] ?? '')] = $quest;
      }
    }
    foreach ($this->getCampaignQuestTracking($campaign_id) as $quest) {
      if (!is_array($quest)) {
        continue;
      }
      if ((string) ($quest['location_id'] ?? '') !== $location_id) {
        continue;
      }
      if (!empty($quest['completed_at']) || strtolower((string) ($quest['status'] ?? '')) !== 'active') {
        continue;
      }
      $candidate_rows[(string) ($quest['quest_id'] ?? '')] = $quest;
    }

    foreach ($candidate_rows as $quest) {
      if (!is_array($quest)) {
        continue;
      }

      $quest = $this->normalizeQuestPromptRow($quest);
      $quest_id = (string) ($quest['quest_id'] ?? '');
      if ($quest_id === '' || isset($active_ids[$quest_id])) {
        continue;
      }

      $current_phase = max(1, (int) ($quest['current_phase'] ?? 1));
      $quest['current_objectives'] = $this->getObjectivesForPhase($quest, $current_phase, TRUE);
      $quest['next_objectives'] = $this->getObjectivesForPhase($quest, $current_phase + 1, FALSE);
      $quest['match_score'] = $this->scoreQuestAgainstPrompt($normalized_text, $quest);
      if ((int) $quest['match_score'] < $minimum_score) {
        continue;
      }

      $matches[] = $quest;
    }

    if ($matches === []) {
      return [];
    }

    usort($matches, static function (array $a, array $b): int {
      $score_compare = ((int) ($b['match_score'] ?? 0)) <=> ((int) ($a['match_score'] ?? 0));
      if ($score_compare !== 0) {
        return $score_compare;
      }
      return strcmp((string) ($a['quest_id'] ?? ''), (string) ($b['quest_id'] ?? ''));
    });

    return array_slice($matches, 0, max(1, $max_matches));
  }

  /**
   * Load campaign quest.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   *
   * @return array|null
   *   Quest data or NULL.
   */
  protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
    $result = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest_id)
      ->execute()
      ->fetchAssoc();

    return $result ?: NULL;
  }

  private function objectiveActorReferences(array $objective): array {
    foreach (['entity_ref', 'npc_ref'] as $field) {
      $reference = trim((string) ($objective[$field] ?? ''));
      if ($reference !== '') {
        return [$reference];
      }
    }
    $item_ref = trim((string) ($objective['item'] ?? ''));
    $references = [];
    foreach ([$objective['target'] ?? '', $objective['completion_criteria']['target'] ?? ''] as $value) {
      $value = trim((string) $value);
      if ($value !== '' && $value !== $item_ref) {
        $references[$value] = TRUE;
      }
    }
    return array_keys($references);
  }

  /**
   * Load quest progress.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int|null $character_id
   *   Character ID.
   *
   * @return array|null
   *   Progress record or NULL.
   */
  protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
    return $this->loadProgressByScope($campaign_id, $quest_id, $character_id, NULL);
  }

  /**
   * Load quest progress for a specific tracking scope.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int|null $character_id
   *   Character ID (NULL for non-character scopes).
   * @param int|null $party_id
   *   Party ID (NULL for non-party scopes).
   *
   * @return array|null
   *   Progress record or NULL.
   */
  protected function loadProgressByScope(
    int $campaign_id,
    string $quest_id,
    ?int $character_id,
    ?int $party_id
  ): ?array {
    $query = $this->database->select('dc_campaign_quest_progress', 'qp')
      ->fields('qp')
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest_id);

    if ($character_id !== NULL) {
      $tracking_ids = $this->resolveQuestTrackingCharacterIds($campaign_id, $character_id);
      if ($tracking_ids === []) {
        return NULL;
      }
      $query->condition('character_id', $tracking_ids, 'IN');
      $query->condition('party_id', NULL, 'IS NULL');
      $query->orderBy('started_at')->orderBy('id');
    }
    elseif ($party_id !== NULL) {
      $query->condition('party_id', $party_id);
      $query->condition('character_id', NULL, 'IS NULL');
    }
    else {
      $query->condition('character_id', NULL, 'IS NULL');
      $query->condition('party_id', NULL, 'IS NULL');
    }

    $result = $query->execute()->fetchAssoc();
    return $result ?: NULL;
  }

  /**
   * Promote one unscoped progress row to a character scope.
   *
   * @param array<string,mixed> $unscoped_progress
   *   Progress row loaded with NULL character_id/party_id scope.
   */
  protected function promoteUnscopedProgressToCharacterScope(
    int $campaign_id,
    string $quest_id,
    int $character_id,
    array $unscoped_progress
  ): void {
    if ($campaign_id <= 0 || trim($quest_id) === '' || $character_id <= 0) {
      throw new \InvalidArgumentException('Progress promotion requires campaign_id, quest_id, and character_id.');
    }

    $progress_row_id = isset($unscoped_progress['id']) && is_numeric($unscoped_progress['id'])
      ? (int) $unscoped_progress['id']
      : 0;
    if ($progress_row_id <= 0) {
      return;
    }

    (new CampaignQuestStorage($this->database))->updateProgress($campaign_id, $quest_id, [
      'character_id' => $character_id,
      'party_id' => NULL,
      'last_updated' => $this->time->getRequestTime(),
    ], [
      ['id', $progress_row_id],
      ['character_id', NULL, 'IS NULL'],
      ['party_id', NULL, 'IS NULL'],
    ]);
  }

  /**
   * Resolve runtime/source character ids that may own quest state.
   *
   * @return array<int>
   *   Positive ids used for quest lookups.
   */
  protected function resolveQuestTrackingCharacterIds(int $campaign_id, int $character_id): array {
    if ($campaign_id <= 0 || $character_id <= 0) {
      return [];
    }

    $ids = [$character_id];

    $runtime_row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'character_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $character_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($runtime_row) && !empty($runtime_row['character_id'])) {
      $ids[] = (int) $runtime_row['character_id'];
    }

    $runtime_ids = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('character_id', $character_id)
      ->execute()
      ->fetchCol();
    foreach ($runtime_ids as $runtime_id) {
      if (is_numeric($runtime_id)) {
        $ids[] = (int) $runtime_id;
      }
    }

    // Quest progress is shared by the party, so any member's lookup finds the
    // state another member started.
    if ($this->isPlayerCharacterQuestScope($campaign_id, $character_id)) {
      $party = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id', 'character_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('type', 'pc')
        ->condition('role', 'player')
        ->condition('is_active', 1)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($party as $member) {
        $ids[] = (int) $member['id'];
        $ids[] = (int) $member['character_id'];
      }
    }

    return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
  }

  /**
   * Row ids of the player characters in the campaign's party.
   *
   * @return int[]
   */
  protected function partyCharacterRowIds(int $campaign_id): array {
    return array_map('intval', $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'pc')
      ->condition('role', 'player')
      ->condition('is_active', 1)
      ->execute()
      ->fetchCol());
  }

  /**
   * Ensure a progress record exists for a specific scope.
   */
  protected function ensureProgressRecord(
    int $campaign_id,
    string $quest_id,
    ?int $character_id,
    ?int $party_id,
    array $objective_states,
    int $current_phase
  ): void {
    $existing = $this->loadProgressByScope($campaign_id, $quest_id, $character_id, $party_id);
    if (!empty($existing)) {
      return;
    }

    $now = $this->time->getRequestTime();
    (new CampaignQuestStorage($this->database))->insertProgress([
      'campaign_id' => $campaign_id,
      'quest_id' => $quest_id,
      'character_id' => $character_id,
      'party_id' => $party_id,
      'objective_states' => json_encode($objective_states),
      'current_phase' => $current_phase,
      'started_at' => $now,
      'last_updated' => $now,
    ]);
  }

  /**
   * Save quest progress for a specific scope.
   */
  protected function saveProgressRecord(
    int $campaign_id,
    string $quest_id,
    ?int $character_id,
    ?int $party_id,
    array $objective_states,
    int $current_phase
  ): void {
    if ($character_id !== NULL) {
      $conditions = [['character_id', $character_id], ['party_id', NULL, 'IS NULL']];
    }
    elseif ($party_id !== NULL) {
      $conditions = [['party_id', $party_id], ['character_id', NULL, 'IS NULL']];
    }
    else {
      $conditions = [['character_id', NULL, 'IS NULL'], ['party_id', NULL, 'IS NULL']];
    }

    (new CampaignQuestStorage($this->database))->updateProgress($campaign_id, $quest_id, [
      'objective_states' => json_encode($objective_states),
      'current_phase' => $current_phase,
      'last_updated' => $this->time->getRequestTime(),
    ], $conditions);
  }

  /**
   * Apply a quest objective update for a phase and objective.
   *
   * @param array $objective_states
   *   Objective states (updated by reference).
   * @param int $current_phase
   *   Current phase to update.
   * @param string $objective_id
   *   Objective ID.
   * @param int $progress
   *   Progress amount.
   *
   * @return array
   *   Flags: updated, objective_completed.
   */
  protected function applyObjectiveUpdate(
    array &$objective_states,
    int $current_phase,
    string $objective_id,
    int $progress
  ): array {
    $updated = FALSE;
    $objective_completed = FALSE;

    foreach ($objective_states as &$phase) {
      if (($phase['phase'] ?? NULL) != $current_phase) {
        continue;
      }

      $phase_objectives = is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [];
      $completed_before = $this->collectCompletedObjectiveIds($phase_objectives);
      $updated = $this->applyObjectiveUpdateToCollection($phase_objectives, $objective_id, $progress);
      if ($updated) {
        $this->refreshObjectiveCollection($phase_objectives);
        $this->normalizeObjectiveCollectionVisibility($phase_objectives, TRUE);
        $phase['objectives'] = $phase_objectives;
        $completed_after = $this->collectCompletedObjectiveIds($phase_objectives);
        $objective_completed = array_diff($completed_after, $completed_before) !== [];
        break;
      }
    }

    return [
      'updated' => $updated,
      'objective_completed' => $objective_completed,
    ];
  }

  /**
   * Transfer collected quest items to the turn-in target when handoff completes.
   */
  protected function transferTurnInCollectiblesForCompletedObjective(
    int $campaign_id,
    array $quest,
    array $objective_states,
    string $completed_objective_id,
    ?int $character_id
  ): void {
    if (
      $campaign_id <= 0
      || !$character_id
      || $character_id <= 0
      || !$this->inventoryManagementService
      || !$this->database->schema()->tableExists('dc_campaign_item_instances')
    ) {
      return;
    }

    $completed_objective = $this->findObjectiveNodeById($objective_states, $completed_objective_id);
    if (!is_array($completed_objective) || strtolower((string) ($completed_objective['type'] ?? '')) !== 'interact') {
      return;
    }

    $depends_on = array_values(array_filter(
      array_map(
        static fn($value): string => trim((string) $value),
        is_array($completed_objective['depends_on'] ?? NULL) ? $completed_objective['depends_on'] : []
      ),
      static fn(string $value): bool => $value !== ''
    ));
    if ($depends_on === []) {
      return;
    }
    $target_character_id = $this->resolveTurnInTargetCharacterId($campaign_id, $quest, $completed_objective);
    if ($target_character_id === NULL) {
      throw new \RuntimeException(sprintf(
        'Quest turn-in target not found for objective "%s" (campaign_id=%d, quest_id=%s).',
        $completed_objective_id,
        $campaign_id,
        (string) ($quest['quest_id'] ?? '')
      ));
    }

    $quest_source = trim((string) ($quest['source_template_id'] ?? $quest['quest_id'] ?? ''));
    if ($quest_source === '') {
      $quest_source = trim((string) ($quest['quest_id'] ?? ''));
    }
    $quest_id = trim((string) ($quest['quest_id'] ?? ''));

    foreach ($depends_on as $dependency_objective_id) {
      $dependency_objective = $this->findObjectiveNodeById($objective_states, $dependency_objective_id);
      if (!is_array($dependency_objective)) {
        continue;
      }
      if (strtolower((string) ($dependency_objective['type'] ?? '')) !== 'collect') {
        continue;
      }

      $spec = $this->collectObjectiveDependencySpec($dependency_objective);
      if (!empty($spec['shared'])) {
        continue;
      }
      if (!empty($spec['requirements'])) {
        foreach ($spec['requirements'] as $requirement) {
          $requirement_quantity = max(1, (int) ($requirement['quantity'] ?? 1));
          $requirement_token = trim((string) ($requirement['token'] ?? ''));
          $canonical_item_id = $this->buildQuestCollectibleRequirementItemId(
            $quest_source,
            $dependency_objective_id,
            $requirement
          );
          $this->transferQuestCollectibleInventoryByObjective(
            $campaign_id,
            (string) $character_id,
            (string) $target_character_id,
            $quest_source,
            $quest_id,
            $dependency_objective_id,
            $canonical_item_id,
            $requirement_quantity,
            !empty($requirement['legacy']) ? '' : (string) ($requirement['key'] ?? '')
          );
        }
        continue;
      }

      $target_quantity = max(
        1,
        (int) ($dependency_objective['target_count'] ?? $dependency_objective['completion_criteria']['target_count'] ?? 1)
      );
      $item_label = trim((string) ($dependency_objective['item'] ?? ''));
      $canonical_item_id = $item_label !== ''
        ? $this->buildQuestCollectibleItemId($quest_source, $dependency_objective_id, $item_label)
        : '';

      $this->transferQuestCollectibleInventoryByObjective(
        $campaign_id,
        (string) $character_id,
        (string) $target_character_id,
        $quest_source,
        $quest_id,
        $dependency_objective_id,
        $canonical_item_id,
        $target_quantity
      );
    }
  }

  /**
   * Transfer collectible inventory rows that belong to one collect objective.
   */
  protected function transferQuestCollectibleInventoryByObjective(
    int $campaign_id,
    string $character_id,
    string $target_character_id,
    string $quest_source,
    string $quest_id,
    string $objective_id,
    string $canonical_item_id,
    int $required_quantity,
    string $required_identity = ''
  ): void {
    if ($required_quantity <= 0) {
      return;
    }
    $transfer_correlation_id = uniqid('quest_turn_in_', TRUE);

    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['item_instance_id', 'item_id', 'quantity', 'state_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('location_ref', $character_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $candidates = [];
    foreach ($rows as $row) {
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
      $state = is_array($state) ? $state : [];
      $spawn = is_array($state['_spawn'] ?? NULL) ? $state['_spawn'] : [];
      $state_objective_id = trim((string) ($state['objective_id'] ?? $spawn['objective_id'] ?? ''));
      $state_quest_association = trim((string) ($state['quest_association'] ?? $spawn['quest_source'] ?? ''));
      $state_spawn_quest_id = trim((string) ($spawn['quest_id'] ?? ''));
      $item_type = strtolower(trim((string) ($state['type'] ?? '')));
      $tags = array_map(
        static fn($value): string => strtolower(trim((string) $value)),
        is_array($state['tags'] ?? NULL) ? $state['tags'] : []
      );

      $is_collectible = str_contains($item_type, 'collectible')
        || in_array('collectible', $tags, TRUE)
        || in_array('quest_item', $tags, TRUE);
      if (!$is_collectible) {
        continue;
      }

      $item_id = trim((string) ($row['item_id'] ?? ''));
      $matches_objective = $state_objective_id !== '' && $state_objective_id === $objective_id;
      $matches_association = $state_quest_association !== '' && (
        $state_quest_association === $quest_source
        || $state_quest_association === $quest_id
        || ($quest_id !== '' && str_starts_with($quest_id, $state_quest_association . '_'))
      );
      $matches_quest_id = $state_spawn_quest_id !== '' && $state_spawn_quest_id === $quest_id;
      $matches_canonical_item_id = $canonical_item_id !== '' && $item_id === $canonical_item_id;
      $row_identity = trim((string) ($state['collectible_identity'] ?? $state['identity'] ?? $spawn['identity'] ?? ''));
      if ($required_identity !== '') {
        $matches_identity = $row_identity !== ''
          && $this->normalizeQuestCollectibleIdentity($row_identity) === $required_identity;
        if (!$matches_identity && $row_identity === '') {
          foreach ([
            $item_id,
            (string) ($state['content_id'] ?? ''),
            (string) ($state['id'] ?? ''),
            (string) ($state['name'] ?? ''),
          ] as $candidate_label) {
            if ($this->normalizeQuestCollectibleIdentity($candidate_label) === $required_identity) {
              $matches_identity = TRUE;
              break;
            }
          }
        }
        if (!$matches_identity) {
          continue;
        }
      }

      if (!$matches_objective && !$matches_association && !$matches_quest_id && !$matches_canonical_item_id) {
        continue;
      }

      $priority = 0;
      if ($matches_objective) {
        $priority += 4;
      }
      if ($matches_quest_id) {
        $priority += 2;
      }
      if ($matches_canonical_item_id) {
        $priority += 1;
      }
      if ($matches_association) {
        $priority += 1;
      }

      $candidates[] = [
        'item_instance_id' => (string) ($row['item_instance_id'] ?? ''),
        'item_id' => $item_id,
        'quantity' => max(0, (int) ($row['quantity'] ?? 0)),
        'priority' => $priority,
        'state_data' => $state,
      ];
    }

    if ($candidates === []) {
      $this->recordQuestTurnInTransferAudit($campaign_id, $transfer_correlation_id, 'no_candidates', [
        'quest_source' => $quest_source,
        'quest_id' => $quest_id,
        'objective_id' => $objective_id,
        'required_quantity' => $required_quantity,
        'source_character_id' => $character_id,
        'target_character_id' => $target_character_id,
        'canonical_item_id' => $canonical_item_id,
      ]);
      return;
    }

    usort($candidates, static function (array $left, array $right): int {
      if ($left['priority'] !== $right['priority']) {
        return $right['priority'] <=> $left['priority'];
      }
      return strcmp($left['item_instance_id'], $right['item_instance_id']);
    });

    $available_quantity = array_reduce($candidates, static function (int $carry, array $candidate): int {
      return $carry + max(0, (int) ($candidate['quantity'] ?? 0));
    }, 0);
    $this->recordQuestTurnInTransferAudit($campaign_id, $transfer_correlation_id, 'start', [
      'quest_source' => $quest_source,
      'quest_id' => $quest_id,
      'objective_id' => $objective_id,
      'required_quantity' => $required_quantity,
      'available_quantity' => $available_quantity,
      'source_character_id' => $character_id,
      'target_character_id' => $target_character_id,
      'canonical_item_id' => $canonical_item_id,
      'candidate_count' => count($candidates),
    ]);
    $remaining = $required_quantity;
    foreach ($candidates as $candidate) {
      if ($remaining <= 0) {
        break;
      }
      if (($candidate['item_instance_id'] ?? '') === '' || (int) ($candidate['quantity'] ?? 0) <= 0) {
        continue;
      }

      $transfer_quantity = min($remaining, (int) $candidate['quantity']);
      $state_data = is_array($candidate['state_data'] ?? NULL) ? $candidate['state_data'] : [];
      $item_id = trim((string) ($candidate['item_id'] ?? ''));
      if ($item_id === '') {
        $item_id = trim((string) ($state_data['id'] ?? $state_data['content_id'] ?? 'quest_item'));
      }
      $item_name = trim((string) ($state_data['name'] ?? $this->humanizeQuestReference($item_id) ?? 'Quest Item'));
      if ($item_name === '') {
        $item_name = 'Quest Item';
      }
      $item_type = trim((string) ($state_data['type'] ?? $state_data['item_type'] ?? 'quest_collectible_item'));
      if ($item_type === '') {
        $item_type = 'quest_collectible_item';
      }
      $transfer_payload = $state_data;
      $transfer_payload['id'] = $item_id;
      $transfer_payload['name'] = $item_name;
      $transfer_payload['type'] = $item_type;

      $this->inventoryManagementService->removeItemFromInventory(
        $character_id,
        'character',
        $candidate['item_instance_id'],
        $transfer_quantity,
        $campaign_id
      );
      $this->inventoryManagementService->addItemToInventory(
        $target_character_id,
        'character',
        $transfer_payload,
        'carried',
        $transfer_quantity,
        $campaign_id
      );
      $this->recordQuestTurnInTransferAudit($campaign_id, $transfer_correlation_id, 'item_transferred', [
        'quest_source' => $quest_source,
        'quest_id' => $quest_id,
        'objective_id' => $objective_id,
        'source_character_id' => $character_id,
        'target_character_id' => $target_character_id,
        'item_instance_id' => $candidate['item_instance_id'],
        'item_id' => $item_id,
        'transfer_quantity' => $transfer_quantity,
        'remaining_after' => max(0, $remaining - $transfer_quantity),
      ]);
      $remaining -= $transfer_quantity;
    }

    if ($remaining > 0) {
      $this->recordQuestTurnInTransferAudit($campaign_id, $transfer_correlation_id, 'incomplete', [
        'quest_source' => $quest_source,
        'quest_id' => $quest_id,
        'objective_id' => $objective_id,
        'required_quantity' => $required_quantity,
        'available_quantity' => $available_quantity,
        'remaining_quantity' => $remaining,
        'source_character_id' => $character_id,
        'target_character_id' => $target_character_id,
      ]);
      throw new \RuntimeException(sprintf(
        'Quest hand-in transfer incomplete for objective "%s": missing %d collectible item(s).',
        $objective_id,
        $remaining
      ));
    }
    $this->recordQuestTurnInTransferAudit($campaign_id, $transfer_correlation_id, 'complete', [
      'quest_source' => $quest_source,
      'quest_id' => $quest_id,
      'objective_id' => $objective_id,
      'required_quantity' => $required_quantity,
      'available_quantity' => $available_quantity,
      'source_character_id' => $character_id,
      'target_character_id' => $target_character_id,
    ]);
  }

  /**
   * Persist quest turn-in transfer audit rows for campaign-level RCA correlation.
   */
  protected function recordQuestTurnInTransferAudit(
    int $campaign_id,
    string $transfer_correlation_id,
    string $event,
    array $context
  ): void {
    $context_payload = [
      'event' => $event,
      'transfer_correlation_id' => $transfer_correlation_id,
      'timestamp' => date('c'),
    ] + $context;
    $context_json = json_encode($context_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($context_json)) {
      throw new \RuntimeException('Failed to encode quest turn-in transfer audit context JSON.');
    }

    $this->database->insert('dc_campaign_log')
      ->fields([
        'campaign_id' => $campaign_id,
        'log_type' => 'quest_turn_in_transfer',
        'message' => 'quest_turn_in_transfer:' . $event,
        'context' => $context_json,
        'encounter_instance_id' => NULL,
        'room_id' => NULL,
        'created' => time(),
      ])
      ->execute();
  }

  /**
   * Transfer any completed turn-in collectible handoffs before quest finalization.
   */
  protected function transferQuestCompletionTurnInCollectibles(
    int $campaign_id,
    array $quest,
    array $objective_states,
    ?int $character_id
  ): void {
    if (
      $campaign_id <= 0
      || !$character_id
      || $character_id <= 0
    ) {
      return;
    }

    $interact_objective_ids = $this->collectCompletedInteractObjectiveIds($objective_states);
    foreach ($interact_objective_ids as $objective_id) {
      $this->transferTurnInCollectiblesForCompletedObjective(
        $campaign_id,
        $quest,
        $objective_states,
        $objective_id,
        $character_id
      );
    }
  }

  /**
   * Collect completed interact objective ids from phase/objective trees.
   *
   * @return array<int, string>
   *   Completed interact objective ids.
   */
  protected function collectCompletedInteractObjectiveIds(array $objective_states): array {
    $ids = [];
    foreach ($objective_states as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $phase_objectives = is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [];
      foreach ($phase_objectives as $objective) {
        $this->collectCompletedInteractObjectiveIdsFromNode($objective, $ids);
      }
    }

    return array_values(array_unique($ids));
  }

  /**
   * Collect completed interact objective ids from one objective node subtree.
   *
   * @param array<string, mixed> $objective
   *   Objective definition.
   * @param array<int, string> $ids
   *   Interact ids accumulator.
   */
  protected function collectCompletedInteractObjectiveIdsFromNode(array $objective, array &$ids): void {
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    if (
      $objective_id !== ''
      && !empty($objective['completed'])
      && strtolower(trim((string) ($objective['type'] ?? ''))) === 'interact'
    ) {
      $ids[] = $objective_id;
    }

    foreach ($this->getObjectiveChildren($objective) as $child) {
      if (!is_array($child)) {
        continue;
      }
      $this->collectCompletedInteractObjectiveIdsFromNode($child, $ids);
    }
  }

  /**
   * Find one objective node by objective_id from the nested phase/objective tree.
   */
  protected function findObjectiveNodeById(array $objective_states, string $objective_id): ?array {
    $objective_id = trim($objective_id);
    if ($objective_id === '') {
      return NULL;
    }

    foreach ($objective_states as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $found = $this->findObjectiveNodeByIdInCollection((array) ($phase['objectives'] ?? []), $objective_id);
      if (is_array($found)) {
        return $found;
      }
    }

    return NULL;
  }

  /**
   * Resolve the runtime NPC character row that should receive hand-in items.
   */
  protected function resolveTurnInTargetCharacterId(int $campaign_id, array $quest, array $completed_objective): ?int {
    $actor_refs = $this->objectiveActorReferences($completed_objective);
    $explicit = trim((string) ($completed_objective['entity_ref'] ?? '')) !== ''
      || trim((string) ($completed_objective['npc_ref'] ?? '')) !== '';
    foreach ($actor_refs as $raw_ref) {
      $reference = $raw_ref;
      $exact = $explicit;
      $target_refs = $exact ? [$reference] : $this->expandTurnInNpcReferenceCandidates($reference);
      $target_match = $this->lookupNpcCharacterRowIdByReferences($campaign_id, $target_refs, $exact);
      if ($target_match !== NULL) {
        return $target_match;
      }
    }
    return NULL;
  }

  /**
   * Expand one NPC target token into normalized lookup candidates.
   *
   * @return array<int, string>
   *   Candidate instance/character ids to match in dc_campaign_characters.
   */
  protected function expandTurnInNpcReferenceCandidates(string $raw_ref): array {
    $raw_ref = trim($raw_ref);
    if ($raw_ref === '') {
      return [];
    }

    $normalized = strtolower($raw_ref);
    $normalized = preg_replace('/\s+/', '_', $normalized) ?? $normalized;
    $normalized = preg_replace('/[^a-z0-9_:-]/', '', $normalized) ?? $normalized;
    $normalized = trim($normalized, '_');
    if ($normalized === '') {
      return [];
    }

    $candidates = [$normalized];
    if (str_starts_with($normalized, 'npc_')) {
      $without_prefix = substr($normalized, 4);
      if ($without_prefix !== '') {
        $candidates[] = $without_prefix;
      }
    }
    else {
      $candidates[] = 'npc_' . $normalized;
    }

    return array_values(array_unique(array_filter($candidates, static fn(string $value): bool => $value !== '')));
  }

  /**
   * Resolve one NPC runtime row id from reference candidates.
   *
   * @param array<int, string> $raw_refs
   *   Candidate reference values.
   */
  protected function lookupNpcCharacterRowIdByReferences(int $campaign_id, array $raw_refs, bool $exact = FALSE): ?int {
    $instance_refs = [];
    $numeric_ids = [];

    foreach ($raw_refs as $raw_ref) {
      $raw_ref = trim((string) $raw_ref);
      if ($raw_ref === '') {
        continue;
      }
      foreach ($exact ? [$raw_ref] : $this->expandTurnInNpcReferenceCandidates($raw_ref) as $candidate) {
        if ($candidate === '') {
          continue;
        }
        $instance_refs[] = $candidate;
        if (ctype_digit($candidate)) {
          $numeric_value = (int) $candidate;
          if ($numeric_value > 0) {
            $numeric_ids[] = $numeric_value;
          }
        }
      }
    }

    $instance_refs = array_values(array_unique($instance_refs));
    $numeric_ids = array_values(array_unique($numeric_ids));
    if ($instance_refs === [] && $numeric_ids === []) {
      return NULL;
    }

    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'npc');
    $or = $query->orConditionGroup();
    if ($instance_refs !== []) {
      $or->condition('instance_id', $instance_refs, 'IN');
    }
    if ($numeric_ids !== []) {
      $or->condition('id', $numeric_ids, 'IN');
      if (!$exact) {
        $or->condition('character_id', $numeric_ids, 'IN');
      }
    }
    $query->condition($or)
      ->orderBy('id', 'DESC')
      ->range(0, 1);

    $row = $query->execute()->fetchAssoc();
    if (!is_array($row) || empty($row['id'])) {
      return NULL;
    }

    return (int) $row['id'];
  }

  /**
   * Recursively find one objective node by objective_id.
   */
  protected function findObjectiveNodeByIdInCollection(array $objectives, string $objective_id): ?array {
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      if (trim((string) ($objective['objective_id'] ?? '')) === $objective_id) {
        return $objective;
      }
      foreach (['children', 'objectives', 'sub_objectives'] as $children_key) {
        if (!is_array($objective[$children_key] ?? NULL)) {
          continue;
        }
        $found = $this->findObjectiveNodeByIdInCollection($objective[$children_key], $objective_id);
        if (is_array($found)) {
          return $found;
        }
      }
    }

    return NULL;
  }

  /**
   * Apply a quest objective update across a nested objective collection.
   */
  protected function applyObjectiveUpdateToCollection(array &$objectives, string $objective_id, int $progress): bool {
    foreach ($objectives as &$objective) {
      if (!is_array($objective)) {
        continue;
      }
      if ($this->applyObjectiveUpdateToNode($objective, $objective_id, $progress)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Apply a quest objective update to one node or a nested child node.
   */
  protected function applyObjectiveUpdateToNode(array &$objective, string $objective_id, int $progress): bool {
    $type = (string) ($objective['type'] ?? '');
    $candidate_id = (string) ($objective['objective_id'] ?? '');
    $matches = $candidate_id === $objective_id
      || ($objective_id === 'explore' && $type === 'explore')
      || ($objective_id === 'kill_enemies' && $type === 'kill');

    if ($matches) {
      $this->applyObjectiveNodeProgress($objective, $progress);
      return TRUE;
    }

    foreach ($this->getObjectiveChildren($objective) as &$child_objective) {
      if (!is_array($child_objective)) {
        continue;
      }
      if ($this->applyObjectiveUpdateToNode($child_objective, $objective_id, $progress)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Apply progress to a single objective node.
   */
  protected function applyObjectiveNodeProgress(array &$objective, int $progress): void {
    $this->getObjectiveTypeService()->applyProgress($objective, $progress);
  }

  /**
   * Refresh completion state for an objective collection.
   */
  protected function refreshObjectiveCollection(array &$objectives): void {
    foreach ($objectives as &$objective) {
      if (!is_array($objective)) {
        continue;
      }
      $this->refreshObjectiveCompletionState($objective);
      $this->syncEscortRuntimeMetadata($objective);
    }
  }

  /**
   * Reveal hidden sibling objectives in sequence for active collections.
   */
  protected function normalizeObjectiveCollectionVisibility(array &$objectives, bool $allow_hidden_reveal): void {
    $all_previous_completed = TRUE;

    foreach ($objectives as &$objective) {
      if (!is_array($objective)) {
        continue;
      }

      if (!empty($objective['hidden'])) {
        $objective['revealed'] = !empty($objective['completed']) || ($allow_hidden_reveal && $all_previous_completed);
      }

      $children = &$this->getObjectiveChildren($objective);
      if ($children !== []) {
        $child_reveal_allowed = $allow_hidden_reveal
          && (!array_key_exists('revealed', $objective) || !empty($objective['revealed']) || !empty($objective['completed']));
        $this->normalizeObjectiveCollectionVisibility($children, $child_reveal_allowed);
      }

      if (empty($objective['completed'])) {
        $all_previous_completed = FALSE;
      }
    }
  }

  /**
   * Keep escort runtime metadata aligned with child-objective completion state.
   */
  protected function syncEscortRuntimeMetadata(array &$objective): void {
    $children = $this->getObjectiveChildren($objective);
    if ($children === []) {
      return;
    }

    $encounter_completion = [];
    $arrival_completed = FALSE;
    foreach ($children as $child) {
      if (!is_array($child)) {
        continue;
      }

      $encounter_id = trim((string) ($child['encounter_id'] ?? ''));
      if ($encounter_id !== '') {
        $encounter_completion[$encounter_id] = !empty($child['completed']);
      }

      if (!empty($child['escort_arrival']) && !empty($child['completed'])) {
        $arrival_completed = TRUE;
      }
    }

    if (is_array($objective['path_encounters'] ?? NULL)) {
      foreach ($objective['path_encounters'] as &$encounter) {
        if (!is_array($encounter)) {
          continue;
        }

        $encounter_id = trim((string) ($encounter['encounter_id'] ?? ''));
        if ($encounter_id !== '' && array_key_exists($encounter_id, $encounter_completion)) {
          $encounter['resolved'] = $encounter_completion[$encounter_id];
        }
      }
      unset($encounter);
    }

    if (($objective['type'] ?? NULL) === 'escort') {
      $objective['arrived'] = $arrival_completed || !empty($objective['completed']);
    }
  }

  /**
   * Mark an objective collection as revealed or hidden for the quest journal.
   */
  protected function setObjectiveCollectionRevealed(array &$objectives, bool $revealed): void {
    foreach ($objectives as &$objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective['revealed'] = !empty($objective['hidden']) ? !empty($objective['completed']) : $revealed;
      $children = &$this->getObjectiveChildren($objective);
      if ($children !== []) {
        $this->setObjectiveCollectionRevealed($children, $revealed);
      }
    }
  }

  /**
   * Refresh the computed completion state for one objective node.
   */
  protected function refreshObjectiveCompletionState(array &$objective): bool {
    return $this->getObjectiveTypeService()->refreshCompletion($objective);
  }

  /**
   * Determine whether every objective in a collection is complete.
   */
  protected function areObjectiveCollectionCompleted(array $objectives): bool {
    return $this->getObjectiveTypeService()->areObjectiveCollectionCompleted($objectives);
  }

  /**
   * Collect completed objective ids from a nested objective tree.
   *
   * @return array<int, string>
   *   Completed objective ids.
   */
  protected function collectCompletedObjectiveIds(array $objectives): array {
    $ids = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      if (!empty($objective['completed']) && !empty($objective['objective_id'])) {
        $ids[] = (string) $objective['objective_id'];
      }
      $ids = array_merge($ids, $this->collectCompletedObjectiveIds($this->getObjectiveChildren($objective)));
    }

    return $ids;
  }

  /**
   * Flatten a nested objective tree into actionable display rows.
   */
  protected function collectObjectivesForDisplay(array $objectives, bool $exclude_completed): array {
    $flattened = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      if (!empty($objective['hidden']) && empty($objective['completed'])) {
        continue;
      }

      $children = $this->getObjectiveChildren($objective);
      if ($children !== []) {
        $flattened = array_merge($flattened, $this->collectObjectivesForDisplay($children, $exclude_completed));
        continue;
      }

      if ($exclude_completed && !empty($objective['completed'])) {
        continue;
      }

      $target_count = (int) ($objective['target_count'] ?? 0);
      $current = (int) ($objective['current'] ?? 0);
      if ($exclude_completed && $target_count > 0 && $current >= $target_count) {
        continue;
      }

      $flattened[] = $objective;
    }

    return array_values($flattened);
  }

  /**
   * Return nested objective children by reference.
   */
  protected function &getObjectiveChildren(array &$objective): array {
    if (!isset($objective['children']) || !is_array($objective['children'])) {
      $objective['children'] = [];
    }

    return $objective['children'];
  }

  /**
   * Resolve completion criteria for an objective, defaulting when omitted.
   */
  protected function resolveObjectiveCompletionCriteria(array $objective): array {
    return $this->getObjectiveTypeService()->normalizeCompletionCriteria($objective['completion_criteria'] ?? [], $objective);
  }

  /**
   * Resolve required objective type service for quest objective state logic.
   */
  protected function getObjectiveTypeService(): ObjectiveTypeService {
    if (!($this->objectiveTypeService instanceof ObjectiveTypeService)) {
      throw new \RuntimeException('ObjectiveTypeService is required for quest objective state validation and progression.');
    }

    return $this->objectiveTypeService;
  }

  /**
   * Check if quest has active progress.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int|null $character_id
   *   Character ID.
   * @param int|null $party_id
   *   Party ID.
   *
   * @return bool
   *   TRUE if active progress exists.
   */
  protected function hasActiveProgress(
    int $campaign_id,
    string $quest_id,
    ?int $character_id,
    ?int $party_id
  ): bool {
    $query = $this->database->select('dc_campaign_quest_progress', 'qp')
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest_id)
      ->condition('completed_at', NULL, 'IS NULL');

    if ($character_id) {
      $query->condition('character_id', $this->resolveQuestTrackingCharacterIds($campaign_id, $character_id), 'IN');
    }
    elseif ($party_id) {
      $query->condition('party_id', $party_id);
    }

    return $query->countQuery()->execute()->fetchField() > 0;
  }

  /**
   * Notifies storyline orchestration for contract-critical quest state changes.
   */
  protected function notifyStorylineManager(
    int $campaign_id,
    string $quest_id,
    string $event_type,
    ?int $character_id,
    array $event_data = []
  ): void {
    $storyline_manager = $this->resolveStorylineManagerService();
    if ($storyline_manager === NULL) {
      throw new StorylineSyncContractException(sprintf(
        'Storyline synchronization failed for quest "%s": StorylineManagerService is required for event "%s".',
        $quest_id,
        $event_type
      ));
    }

    try {
      $storyline_manager->recordQuestStateChange(
        $campaign_id,
        $quest_id,
        $event_type,
        $character_id,
        $event_data
      );
    }
    catch (\Throwable $throwable) {
      throw new StorylineSyncContractException(sprintf(
        'Storyline synchronization failed for quest "%s" on event "%s": %s',
        $quest_id,
        $event_type,
        $throwable->getMessage()
      ), 0, $throwable);
    }
  }

  /**
   * Identify contract-critical sync failures that must not degrade to soft-fail.
   */
  protected function isContractCriticalStorylineSyncFailure(\Throwable $throwable): bool {
    return $throwable instanceof StorylineSyncContractException;
  }

  /**
   * Resolve storyline manager lazily to avoid constructor-time DI ordering drift.
   */
  protected function resolveStorylineManagerService(): ?StorylineManagerService {
    if ($this->storylineManager instanceof StorylineManagerService) {
      return $this->storylineManager;
    }
    if (!\Drupal::hasService('dungeoncrawler_content.storyline_manager')) {
      return NULL;
    }

    $candidate = \Drupal::service('dungeoncrawler_content.storyline_manager');
    if ($candidate instanceof StorylineManagerService) {
      $this->storylineManager = $candidate;
      return $this->storylineManager;
    }

    return NULL;
  }

  /**
   * Initialize objective states from objectives.
   *
   * @param array $objectives
   *   Objectives array.
   *
   * @return array
   *   Initial objective states.
   */
  protected function initializeObjectiveStates(array $objectives): array {
    foreach ($objectives as &$phase) {
      if (!is_array($phase)) {
        continue;
      }
      $phase_number = max(1, (int) ($phase['phase'] ?? 1));
      $this->preparePhaseObjectiveCollection($phase, $phase_number === 1);
    }
    return $objectives;
  }

  /**
   * Normalize and refresh one phase objective collection for journal visibility.
   */
  protected function preparePhaseObjectiveCollection(array &$phase_row, bool $allow_hidden_reveal): void {
    $phase_row['objectives'] = is_array($phase_row['objectives'] ?? NULL) ? $phase_row['objectives'] : [];
    $this->setObjectiveCollectionRevealed($phase_row['objectives'], $allow_hidden_reveal);
    $this->refreshObjectiveCollection($phase_row['objectives']);
    $this->normalizeObjectiveCollectionVisibility($phase_row['objectives'], $allow_hidden_reveal);
  }

  /**
   * Check if a phase is complete.
   *
   * @param array $objective_states
   *   Objective states.
   * @param int $phase
   *   Phase number.
   *
   * @return bool
   *   TRUE if all objectives in phase are complete.
   */
  protected function isPhaseComplete(array $objective_states, int $phase, ?array $goal = NULL): bool {
    // Objectives that belong to an approach are alternatives; they never hold
    // a phase open. The goal itself completes the quest.
    $alternatives = $goal !== NULL ? QuestGoalContract::approachObjectives($goal) : [];
    foreach ($objective_states as $phase_data) {
      if ($phase_data['phase'] == $phase) {
        $objectives = is_array($phase_data['objectives'] ?? NULL) ? $phase_data['objectives'] : [];
        return $this->areObjectiveCollectionCompleted(array_values(array_filter(
          $objectives,
          static fn($objective): bool => is_array($objective) && !isset($alternatives[(string) ($objective['objective_id'] ?? '')])
        )));
      }
    }
    return FALSE;
  }

  /**
   * Whether the objective states hold the given phase.
   */
  protected function hasPhase(array $objective_states, int $phase): bool {
    foreach ($objective_states as $phase_data) {
      if ((int) ($phase_data['phase'] ?? 0) === $phase) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Check if quest is completed (all phases done).
   *
   * @param array $objective_states
   *   Current objective states.
   *
   * @return bool
   *   TRUE if all objectives complete.
   */
  protected function isQuestCompleted(array $objective_states, ?array $goal = NULL): bool {
    if ($goal !== NULL) {
      return $goal['resolved'] !== NULL;
    }
    foreach ($objective_states as $phase) {
      if (!$this->areObjectiveCollectionCompleted(is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Advance to next quest phase.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param int|null $character_id
   *   Character ID.
   */
  protected function advancePhase(int $campaign_id, string $quest_id, ?int $character_id, bool $log_event = TRUE): void {
    $progress = $this->loadProgress($campaign_id, $quest_id, $character_id);
    if ($progress) {
      $new_phase = $progress['current_phase'] + 1;
      $objective_states = json_decode((string) ($progress['objective_states'] ?? '[]'), TRUE) ?? [];
      foreach ($objective_states as &$phase_row) {
        if (!is_array($phase_row)) {
          continue;
        }
        if ((int) ($phase_row['phase'] ?? 0) !== $new_phase) {
          continue;
        }
        $this->preparePhaseObjectiveCollection($phase_row, TRUE);
      }
      unset($phase_row);

      (new CampaignQuestStorage($this->database))->updateProgress($campaign_id, $quest_id, [
        'current_phase' => $new_phase,
        'objective_states' => json_encode($objective_states),
      ], [['character_id', $character_id, is_null($character_id) ? 'IS NULL' : '=']]);

      $quest = $this->loadCampaignQuest($campaign_id, $quest_id);
      if (is_array($quest) && $quest !== []) {
        $this->materializeCollectQuestItemsForActivePhase($campaign_id, $quest, (int) $new_phase);
      }

      if ($log_event) {
        $this->logQuestEvent(
          $campaign_id,
          $quest_id,
          'phase_advanced',
          ['old_phase' => $progress['current_phase'], 'new_phase' => $new_phase],
          "Advanced to phase $new_phase",
          $character_id
        );
      }
    }
  }

  /**
   * Log a quest event.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $quest_id
   *   Quest ID.
   * @param string $event_type
   *   Event type.
   * @param array $event_data
   *   Event data.
   * @param string|null $narrative_text
   *   Human-readable narrative.
   * @param int|null $character_id
   *   Character ID.
   */
  protected function logQuestEvent(
    int $campaign_id,
    string $quest_id,
    string $event_type,
    array $event_data,
    ?string $narrative_text = NULL,
    ?int $character_id = NULL
  ): void {
    $timestamp = $this->time->getRequestTime();

    $this->database->insert('dc_campaign_quest_log')
      ->fields([
        'campaign_id' => $campaign_id,
        'quest_id' => $quest_id,
        'character_id' => $character_id,
        'event_type' => $event_type,
        'event_data' => json_encode($event_data),
        'narrative_text' => $narrative_text,
        'timestamp' => $timestamp,
      ])
      ->execute();
  }

  /**
   * Normalize quest tracking rows for prompt use.
   */
  protected function normalizeQuestPromptRow(array $quest): array {
    $quest['generated_objectives'] = json_decode((string) ($quest['generated_objectives'] ?? '[]'), TRUE) ?? [];
    $quest['objective_states'] = json_decode((string) ($quest['objective_states'] ?? '[]'), TRUE) ?? [];
    // Prompt relevance scoring does not consume quest_data. Avoid decoding large
    // embedded blobs (for example legacy inline dungeon_data) on chat paths.
    // The goal is the exception: the quest summary needs it to decide what
    // each viewer may see.
    $goal = is_string($quest['quest_data'] ?? NULL) && str_contains($quest['quest_data'], '"goal"')
      ? $this->loadQuestGoal($quest)
      : NULL;
    $quest['quest_data'] = $goal !== NULL ? ['goal' => $goal] : [];
    return $quest;
  }

  /**
   * Return objectives for a given phase, optionally excluding completed rows.
   */
  protected function getObjectivesForPhase(array $quest, int $phase, bool $exclude_completed): array {
    if ($phase <= 0) {
      $phase = 1;
    }

    $phase_rows = is_array($quest['objective_states'] ?? NULL) && $quest['objective_states'] !== []
      ? $quest['objective_states']
      : (is_array($quest['generated_objectives'] ?? NULL) ? $quest['generated_objectives'] : []);

    foreach ($phase_rows as $phase_row) {
      if ((int) ($phase_row['phase'] ?? 0) !== $phase) {
        continue;
      }

      $objectives = is_array($phase_row['objectives'] ?? NULL) ? $phase_row['objectives'] : [];
      return $this->collectObjectivesForDisplay($objectives, $exclude_completed);
    }

    return [];
  }

  /**
   * Score whether a quest is relevant to the player's current request.
   */
  protected function scoreQuestAgainstPrompt(string $normalized_text, array $quest): int {
    $score = 0;

    foreach ($this->buildQuestReferencePhrases($quest) as $phrase) {
      if ($phrase === '') {
        continue;
      }

      if (strlen($phrase) >= 4 && str_contains($normalized_text, $phrase)) {
        $score += strlen($phrase) >= 12 ? 6 : 4;
      }

      foreach (explode(' ', $phrase) as $token) {
        if (strlen($token) < 4 || $this->isQuestStopWord($token)) {
          continue;
        }

        if (preg_match('/\b' . preg_quote($token, '/') . '\b/', $normalized_text)) {
          $score++;
        }
      }
    }

    return $score;
  }

  /**
   * Build searchable phrases from quest metadata and objectives.
   */
  protected function buildQuestReferencePhrases(array $quest): array {
    $phrases = [
      $quest['quest_id'] ?? '',
      $quest['quest_name'] ?? '',
      $quest['quest_description'] ?? '',
      $quest['giver_npc_id'] ?? '',
    ];

    foreach (['current_objectives', 'next_objectives'] as $objective_list_key) {
      foreach (($quest[$objective_list_key] ?? []) as $objective) {
        $phrases[] = $objective['objective_id'] ?? '';
        $phrases[] = $objective['description'] ?? '';
        $phrases[] = $objective['item'] ?? '';
        $phrases[] = $objective['target'] ?? '';
        $phrases[] = $objective['npc_ref'] ?? '';
      }
    }

    $normalized = [];
    foreach ($phrases as $phrase) {
      $normalized_phrase = $this->normalizeQuestSearchText((string) $phrase);
      if ($normalized_phrase !== '') {
        $normalized[$normalized_phrase] = TRUE;
      }
    }

    return array_keys($normalized);
  }

  /**
   * Format a current or upcoming objective for prompt context.
   */
  protected function formatObjectiveForPrompt(array $objective): string {
    $objective_id = (string) ($objective['objective_id'] ?? 'objective');
    $description = (string) ($objective['description'] ?? $objective_id);
    foreach ([
      'item' => 'item_label',
      'target' => 'target_label',
      'location' => 'location_label',
      'destination' => 'destination_label',
    ] as $field => $label_field) {
      $value = trim((string) ($objective[$field] ?? ''));
      if ($value === '') {
        continue;
      }
      $label = (string) ($objective[$label_field] ?? $this->humanizeQuestReference($value));
      if ($label !== '' && $label !== $value) {
        $description = str_replace($value, $label, $description);
      }
    }
    $parts = ["{$description} {objective_id: {$objective_id}}"];

    $type = (string) ($objective['type'] ?? '');
    if ($type !== '') {
      $parts[] = "type: {$type}";
    }

    $target_count = (int) ($objective['target_count'] ?? 0);
    if ($target_count > 0) {
      $parts[] = 'progress: ' . (int) ($objective['current'] ?? 0) . '/' . $target_count;
    }

    if (!empty($objective['item'])) {
      $parts[] = 'item: ' . ($objective['item_label'] ?? $this->humanizeQuestReference((string) $objective['item']));
    }
    if (!empty($objective['target'])) {
      $parts[] = 'target: ' . ($objective['target_label'] ?? $this->humanizeQuestReference((string) $objective['target']));
    }

    return implode(' | ', $parts);
  }

  /**
   * Humanize internal quest/objective references for prompt readability.
   */
  protected function humanizeQuestReference(string $value): string {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    return ucwords(str_replace(['_', '-'], ' ', $value));
  }

  /**
   * Detect whether the player message explicitly asks about quests/tasks.
   */
  protected function hasQuestReferenceCue(string $normalized_text): bool {
    foreach ([
      'quest',
      'quests',
      'objective',
      'objectives',
      'task',
      'tasks',
      'mission',
      'missions',
      'job',
      'jobs',
      'assignment',
      'assignments',
    ] as $cue) {
      if (preg_match('/\b' . preg_quote($cue, '/') . '\b/', $normalized_text)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Detect whether the player asks for status/progress/completion details.
   */
  protected function hasQuestStatusReviewCue(string $normalized_text): bool {
    foreach ([
      'journal',
      'updated',
      'update',
      'complete',
      'completed',
      'completion',
      'done',
      'finished',
      'progress',
      'status',
      'why',
      'did',
      'didnt',
      'didn t',
    ] as $cue) {
      if (preg_match('/\b' . preg_quote($cue, '/') . '\b/', $normalized_text)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Normalize text for loose quest matching.
   */
  protected function normalizeQuestSearchText(string $value): string {
    $value = strtolower(trim($value));
    $value = str_replace(['_', '-'], ' ', $value);
    $value = preg_replace('/[^a-z0-9\s]+/', ' ', $value);
    $value = preg_replace('/\s+/', ' ', $value);
    return trim((string) $value);
  }

  /**
   * Ignore common non-discriminating search tokens.
   */
  protected function isQuestStopWord(string $token): bool {
    return in_array($token, [
      'that',
      'with',
      'from',
      'this',
      'have',
      'need',
      'your',
      'their',
      'them',
      'into',
      'then',
      'tavern',
      'room',
      'return',
      'gather',
      'collect',
      'talk',
      'give',
      'bring',
      'find',
    ], TRUE);
  }

}
