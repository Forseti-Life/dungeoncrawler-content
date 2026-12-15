<?php

namespace Drupal\dungeoncrawler_content\Commands;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\ActorProcessFlowPlanner;
use Drupal\dungeoncrawler_content\Service\ActorContextProjectionService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\NavigationService;
use Drupal\dungeoncrawler_content\Service\PlayerAgentRuntimeAdapterInterface;
use Drupal\dungeoncrawler_content\Service\ProcessFlowEventStoreService;
use Drupal\dungeoncrawler_content\Service\ProcessFlowStateStoreService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\RuntimeBootstrapService;
use Drush\Commands\DrushCommands;

/**
 * Drush command surface for LangGraph actor-harness orchestration.
 */
class ActorHarnessLangGraphCommands extends DrushCommands {

  public function __construct(
    protected CampaignInitializationService $campaignInitialization,
    protected CharacterRepository $characterRepository,
    protected CampaignCharacterRuntimeResolverService $runtimeResolver,
    protected QuestTrackerService $questTracker,
    protected NavigationService $navigationService,
    protected PlayerAgentRuntimeAdapterInterface $runtimeAdapter,
    protected ?ActorProcessFlowPlanner $actorProcessFlowPlanner,
    protected RuntimeBootstrapService $runtimeBootstrap,
    protected ProcessFlowStateStoreService $processFlowStateStore,
    protected ProcessFlowEventStoreService $processFlowEventStore,
    protected Connection $database,
    protected AccountProxyInterface $currentUser,
    protected ?object $processFlowRegistry = NULL,
    protected ?ActorContextProjectionService $actorContextProjection = NULL,
  ) {
    parent::__construct();
  }

  /**
   * Bootstrap a campaign and attach a ready character by name.
   *
   * @command dungeoncrawler_content:actor-harness-bootstrap
   * @option character-name Character name to attach (default: Burasco).
   * @option campaign-name New campaign display name.
   * @option theme Campaign theme.
   * @option difficulty Campaign difficulty.
   * @option module-release-id Published module release to launch instead of a theme.
   * @option quest-template-id Required starter quest template for module runs.
   * @option uid Owner user ID for campaign + character lookup.
   * @aliases dc:actor-harness-bootstrap
   */
  public function bootstrap(array $options = [
    'character-name' => 'Burasco',
    'campaign-name' => 'Burasco LangGraph Harness Campaign',
    'theme' => 'classic_dungeon',
    'difficulty' => 'normal',
    'module-release-id' => NULL,
    'quest-template-id' => NULL,
    'uid' => NULL,
  ]): int {
    $uid = (int) ($options['uid'] ?? $this->currentUser->id());
    if ($uid <= 0) {
      $this->io()->error('A valid owner user id is required. Provide --uid for CLI execution.');
      return self::EXIT_FAILURE;
    }
    $principal = \Drupal\user\Entity\User::load($uid);
    if (!$principal instanceof \Drupal\Core\Session\AccountInterface) {
      $this->io()->error('The campaign owner account could not be loaded.');
      return self::EXIT_FAILURE;
    }

    $character_name = trim((string) ($options['character-name'] ?? ''));
    if ($character_name === '') {
      $this->io()->error('The --character-name option is required.');
      return self::EXIT_FAILURE;
    }

    $selected_character = $this->findReadyCharacterByName($uid, $character_name);
    if ($selected_character === NULL) {
      $this->io()->error(sprintf('No ready character named "%s" was found for user %d.', $character_name, $uid));
      return self::EXIT_FAILURE;
    }

    $campaign_name = trim((string) ($options['campaign-name'] ?? ''));
    $theme = trim((string) ($options['theme'] ?? 'classic_dungeon'));
    $difficulty = trim((string) ($options['difficulty'] ?? 'normal'));
    $module_release_id = trim((string) ($options['module-release-id'] ?? ''));
    $quest_template_id = trim((string) ($options['quest-template-id'] ?? ''));
    if ($module_release_id === '' && $quest_template_id !== '') {
      $this->io()->error('--quest-template-id requires --module-release-id.');
      return self::EXIT_FAILURE;
    }
    if ($campaign_name === '') {
      $this->io()->error('The --campaign-name option cannot be empty.');
      return self::EXIT_FAILURE;
    }

    $campaign_id = (int) $this->campaignInitialization->initializeCampaign(
      $uid,
      $campaign_name,
      $theme,
      $difficulty,
      $module_release_id === ''
        ? ['kind' => 'theme', 'theme' => $theme]
        : ['kind' => 'module_release', 'release_id' => $module_release_id]
    );
    if ($campaign_id <= 0) {
      $this->io()->error('Campaign initialization failed.');
      return self::EXIT_FAILURE;
    }

    $runtime_record = $this->runtimeResolver->upsertRuntimeRecord(
      $campaign_id,
      $selected_character,
      $selected_character,
      [],
      $principal
    );
    if (!is_array($runtime_record) || empty($runtime_record['id'])) {
      $this->io()->error('Failed to create campaign runtime character record.');
      return self::EXIT_FAILURE;
    }
    $runtime_character_id = (int) ($runtime_record['id'] ?? 0);
    if ($runtime_character_id <= 0) {
      $this->io()->error('Runtime character record did not include a valid campaign character row ID.');
      return self::EXIT_FAILURE;
    }
    $this->runtimeBootstrap->ensureRuntimeReady($campaign_id, $runtime_character_id);

    $canonical_character_id = (int) ($runtime_record['character_id'] ?? 0);
    if ($canonical_character_id <= 0) {
      $this->io()->error('Runtime character record did not include a canonical character ID.');
      return self::EXIT_FAILURE;
    }

    $started_quest_id = $this->startStarterQuest($campaign_id, $runtime_character_id, $quest_template_id);
    if ($started_quest_id === '') {
      $this->io()->error('No offered or available starter quest could be started for this campaign.');
      return self::EXIT_FAILURE;
    }

    $room_id = $this->runtimeResolver->resolveStarterRoomIdForCampaign($campaign_id);
    if ($room_id === '') {
      $this->io()->error('Failed to resolve starter room for campaign launch.');
      return self::EXIT_FAILURE;
    }

    $instance_id = trim((string) ($runtime_record['instance_id'] ?? ''));
    if ($instance_id === '') {
      $this->io()->error('Runtime character instance_id was empty; cannot derive actor_id.');
      return self::EXIT_FAILURE;
    }

    $payload = [
      'campaign_id' => $campaign_id,
      'campaign_name' => $campaign_name,
      'requested_character_name' => $character_name,
      'selected_character_row_id' => (int) ($selected_character->id ?? 0),
      'canonical_character_id' => $canonical_character_id,
      'runtime_character_row_id' => $runtime_character_id,
      'character_id' => $runtime_character_id,
      'actor_id' => $instance_id,
      'room_id' => $room_id,
      'started_quest_id' => $started_quest_id,
      'module_release_id' => $module_release_id,
      'status' => 'ready',
    ];

    $this->io()->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return self::EXIT_SUCCESS;
  }

  /**
   * Create a campaign from the current published version of a dungeon.
   *
   * @command dungeoncrawler_content:campaign-create
   * @option uid Owner user ID for campaign creation.
   * @option name Campaign display name.
   * @option dungeon Published canonical dungeon_id to launch.
   * @option difficulty Campaign difficulty.
   * @aliases dc:campaign-create
   */
  public function campaignCreate(array $options = [
    'uid' => NULL,
    'name' => NULL,
    'dungeon' => NULL,
    'difficulty' => 'normal',
  ]): int {
    $uid = (int) ($options['uid'] ?? $this->currentUser->id());
    if ($uid <= 0) {
      $this->io()->error('A valid owner user id is required. Provide --uid for CLI execution.');
      return self::EXIT_FAILURE;
    }
    $name = trim((string) ($options['name'] ?? ''));
    if ($name === '') {
      $this->io()->error('The --name option is required.');
      return self::EXIT_FAILURE;
    }
    $dungeon_id = trim((string) ($options['dungeon'] ?? ''));
    if ($dungeon_id === '') {
      $this->io()->error('The --dungeon option is required.');
      return self::EXIT_FAILURE;
    }
    $difficulty = trim((string) ($options['difficulty'] ?? 'normal'));
    if ($difficulty === '') {
      $difficulty = 'normal';
    }

    $version_id = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['published_version_id'])
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $version_id = trim((string) $version_id);
    if ($version_id === '') {
      $this->io()->error(sprintf('campaign_source_dungeon_version_not_published: dungeon_id=%s.', $dungeon_id));
      return self::EXIT_FAILURE;
    }

    try {
      $campaign_id = (int) $this->campaignInitialization->initializeCampaign(
        $uid,
        $name,
        'authored',
        $difficulty,
        [
          'kind' => 'published_dungeon',
          'dungeon_id' => $dungeon_id,
          'version_id' => $version_id,
        ]
      );
    }
    catch (\Throwable $e) {
      $this->io()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if ($campaign_id <= 0) {
      $this->io()->error('Campaign initialization failed.');
      return self::EXIT_FAILURE;
    }

    $this->io()->success(sprintf('Created campaign %d from published dungeon %s version %s.', $campaign_id, $dungeon_id, $version_id));
    $this->io()->writeln((string) json_encode([
      'campaign_id' => $campaign_id,
      'dungeon_id' => $dungeon_id,
      'version_id' => $version_id,
      'difficulty' => $difficulty,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return self::EXIT_SUCCESS;
  }

  /**
   * Emit runtime snapshot and quest context for one actor.
   *
   * @command dungeoncrawler_content:actor-harness-snapshot
   * @option character-id Canonical character ID for quest tracking context.
   * @option event-cursor Last actor workflow event cursor.
   * @aliases dc:actor-harness-snapshot
   */
  public function snapshot(int $campaign_id, string $actor_id, array $options = [
    'character-id' => NULL,
    'event-cursor' => 0,
  ]): int {
    if ($campaign_id <= 0 || trim($actor_id) === '') {
      $this->io()->error('campaign_id and actor_id are required.');
      return self::EXIT_FAILURE;
    }

    $snapshot = $this->runtimeAdapter->buildSnapshot($campaign_id, trim($actor_id), [
      'event_cursor' => max(0, (int) ($options['event-cursor'] ?? 0)),
    ]);
    if (empty($snapshot['success'])) {
      $this->io()->writeln(json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      return self::EXIT_FAILURE;
    }

    $character_id = (int) ($options['character-id'] ?? 0);
    if ($character_id > 0) {
      $snapshot['quest_context'] = $this->questTracker->getCharacterQuestTracking($campaign_id, $character_id);
      $snapshot['active_quests'] = $this->questTracker->getActiveQuests($campaign_id, $character_id);
      $snapshot['deterministic_wayfinding'] = $this->resolveDeterministicWayfinding(
        $campaign_id,
        (string) ($snapshot['active_room_id'] ?? ''),
        is_array($snapshot['active_quests'] ?? NULL) ? $snapshot['active_quests'] : []
      );
    }

    $campaign_data_json = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['campaign_data'])
      ->condition('c.id', $campaign_id)
      ->range(0, 1)->execute()->fetchField();
    if (!is_string($campaign_data_json)) {
      throw new \RuntimeException('actor_harness_snapshot_campaign_missing: ' . $campaign_id);
    }
    $campaign_data = json_decode($campaign_data_json, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($campaign_data)) {
      throw new \RuntimeException('actor_harness_snapshot_campaign_invalid: ' . $campaign_id);
    }
    $snapshot['module_release_id'] = trim((string) ($campaign_data['init']['context']['module_release_id'] ?? ''));

    if ($snapshot['module_release_id'] !== '') {
      $room_id = trim((string) ($snapshot['active_room_id'] ?? ''));
      if ($room_id === '') {
        throw new \RuntimeException('actor_harness_snapshot_active_room_missing');
      }
      $contents_json = $this->database->select('dc_campaign_districts', 'r')
        ->fields('r', ['contents_data'])
        ->condition('r.campaign_id', $campaign_id)
        ->condition('r.room_id', $room_id)
        ->range(0, 1)->execute()->fetchField();
      if (!is_string($contents_json)) {
        throw new \RuntimeException('actor_harness_snapshot_room_contents_missing: ' . $room_id);
      }
      $contents = json_decode($contents_json, TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($contents) || !is_array($contents['entities'] ?? NULL)) {
        throw new \RuntimeException('actor_harness_snapshot_room_contents_invalid: ' . $room_id);
      }
      $snapshot['room_item_instances'] = [];
      foreach ($contents['entities'] as $entity) {
        if (!is_array($entity) || ($entity['definition_ref']['family'] ?? NULL) !== 'item') {
          continue;
        }
        $instance_id = trim((string) ($entity['instance_id'] ?? ''));
        $definition_id = trim((string) ($entity['definition_ref']['definition_id'] ?? ''));
        if ($instance_id === '' || $definition_id === '') {
          throw new \RuntimeException('actor_harness_snapshot_room_item_invalid: ' . $room_id);
        }
        $snapshot['room_item_instances'][] = [
          'instance_id' => $instance_id,
          'definition_id' => $definition_id,
          'room_id' => $room_id,
        ];
      }
    }

    $snapshot = $this->appendDeterministicActorPlannerContext(
      $snapshot,
      $campaign_id,
      trim($actor_id),
      $character_id
    );
    $snapshot['actor_workflow_bindings'] = $this->resolveActorWorkflowBindings();
    if (
      $this->actorContextProjection instanceof ActorContextProjectionService
      && is_array($snapshot['actor_entity'] ?? NULL)
    ) {
      $actor_entity = $snapshot['actor_entity'];
      $character_data = is_array($actor_entity['state']['character_data'] ?? NULL)
        ? $actor_entity['state']['character_data']
        : [];
      $resolved = $this->actorContextProjection->buildResolvedActorContext(
        $campaign_id,
        trim($actor_id),
        $actor_entity,
        $character_data
      );
      $snapshot['actor_entity']['resolved_actor_context'] = $resolved;
      $snapshot['actor_entity']['stance_summary'] = $resolved['stance'];
      $snapshot['actor_entity']['aggression_summary'] = $resolved['aggression'];
      $snapshot['actor_entity']['disposition_summary'] = $resolved['disposition'];
    }

    $this->io()->writeln(json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return self::EXIT_SUCCESS;
  }

  /**
   * Submit one canonical action intent payload.
   *
   * @command dungeoncrawler_content:actor-harness-action
   * @option payload Canonical action intent JSON object.
   * @aliases dc:actor-harness-action
   */
  public function action(int $campaign_id, array $options = [
    'payload' => NULL,
  ]): int {
    if ($campaign_id <= 0) {
      $this->io()->error('campaign_id must be greater than zero.');
      return self::EXIT_FAILURE;
    }

    $payload_raw = trim((string) ($options['payload'] ?? ''));
    if ($payload_raw === '') {
      $this->io()->error('The --payload option is required and must be valid JSON.');
      return self::EXIT_FAILURE;
    }

    $intent = json_decode($payload_raw, TRUE);
    if (!is_array($intent)) {
      $this->io()->error('The --payload option must be a JSON object.');
      return self::EXIT_FAILURE;
    }

    $result = $this->runtimeAdapter->submitIntent($campaign_id, $intent);
    $this->io()->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return !empty($result['success']) ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

  /**
   * Read or replace the latest durable LangGraph workflow state for one actor.
   *
   * @command dungeoncrawler_content:actor-harness-workflow-state
   * @option flow-id Canonical LangGraph flow ID.
   * @option payload JSON object containing the workflow state; omit to read.
   * @option event JSON object for an optional transition event.
   * @aliases dc:actor-harness-workflow-state
   */
  public function workflowState(
    int $campaign_id,
    string $actor_id,
    array $options = [
      'flow-id' => NULL,
      'payload' => NULL,
      'event' => NULL,
    ]
  ): int {
    $actor_id = trim($actor_id);
    $flow_id = trim((string) ($options['flow-id'] ?? ''));
    if ($campaign_id <= 0 || $actor_id === '' || $flow_id === '') {
      $this->io()->error('campaign_id, actor_id, and --flow-id are required.');
      return self::EXIT_FAILURE;
    }
    $workflow_actor_ref = $this->buildWorkflowActorRef($flow_id, $actor_id);

    $payload_raw = trim((string) ($options['payload'] ?? ''));
    if ($payload_raw === '') {
      $state = $this->processFlowStateStore->loadLatestState(
        $campaign_id,
        $workflow_actor_ref
      );
      if (
        is_array($state)
        && (string) (($state['summary']['flow_id'] ?? '')) !== $flow_id
      ) {
        $state = NULL;
      }
      $this->io()->writeln(json_encode(
        $state ?? new \stdClass(),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
      ));
      return self::EXIT_SUCCESS;
    }

    $payload = json_decode($payload_raw, TRUE);
    if (!is_array($payload)) {
      $this->io()->error('--payload must be a JSON object.');
      return self::EXIT_FAILURE;
    }
    $payload['flow_id'] = $flow_id;
    $payload['actor_ref'] = $actor_id;
    $state = $this->processFlowStateStore->storeLatestState(
      $campaign_id,
      $workflow_actor_ref,
      $payload,
      [
        'source_type' => 'langgraph_actor_runtime',
        'source_id' => $flow_id,
      ]
    );

    $event_raw = trim((string) ($options['event'] ?? ''));
    if ($event_raw !== '') {
      $event = json_decode($event_raw, TRUE);
      if (!is_array($event)) {
        $this->io()->error('--event must be a JSON object when provided.');
        return self::EXIT_FAILURE;
      }
      $event['flow_id'] = $flow_id;
      $this->processFlowEventStore->recordProcessFlowEvent(
        $campaign_id,
        $workflow_actor_ref,
        $event
      );
    }

    $this->io()->writeln(json_encode(
      $state,
      JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ));
    return self::EXIT_SUCCESS;
  }

  /**
   * Namespace one actor workflow checkpoint away from PHP process-flow state.
   */
  protected function buildWorkflowActorRef(string $flow_id, string $actor_id): string {
    return 'langgraph:' . $flow_id . ':' . $actor_id;
  }

  /**
   * Find a ready selectable character by exact display name.
   */
  protected function findReadyCharacterByName(int $uid, string $character_name): ?object {
    $normalized_name = strtolower(trim($character_name));
    if ($normalized_name === '') {
      return NULL;
    }

    $matches = [];
    foreach ($this->characterRepository->getUserCharacters($uid) as $record) {
      $candidate_name = strtolower(trim((string) ($record->name ?? '')));
      if ($candidate_name !== $normalized_name) {
        continue;
      }

      if (!$this->isReadyHarnessSelectableCharacterRecord($record)) {
        continue;
      }

      $matches[] = $record;
    }

    // Canonical library rows are campaign_id=0; prefer these so bootstrap does
    // not inherit campaign-scoped runtime/follower state from prior runs.
    foreach ($matches as $record) {
      if ((int) ($record->campaign_id ?? 0) === 0) {
        return $record;
      }
    }

    return NULL;
  }

  /**
   * Determine whether a character row is ready for harness selection.
   */
  protected function isReadyHarnessSelectableCharacterRecord(object $record): bool {
    $status = (int) ($record->status ?? 0);
    if ($status !== 1) {
      return FALSE;
    }

    $character_data = json_decode((string) ($record->character_data ?? '{}'), TRUE);
    $step = (int) ($character_data['step'] ?? 8);
    return $step >= 8;
  }

  /**
   * Append reusable deterministic actor-process-flow planner output.
   *
   * @param array<string,mixed> $snapshot
   *
   * @return array<string,mixed>
   *   Snapshot enriched with portable deterministic planner context.
   */
  protected function appendDeterministicActorPlannerContext(array $snapshot, int $campaign_id, string $actor_id, int $character_id): array {
    if (!$this->actorProcessFlowPlanner instanceof ActorProcessFlowPlanner || empty($snapshot['success'])) {
      return $snapshot;
    }

    $profile = $this->buildPlannerProfile($snapshot, $campaign_id, $actor_id, $character_id);
    $archetypes = $this->actorProcessFlowPlanner->resolveArchetypes($profile, $snapshot);
    $snapshot['actor_process_flow_archetypes'] = $archetypes;

    $decision = $this->actorProcessFlowPlanner->planDecision($profile, $snapshot, [], [
      'planner_mode' => 'langgraph',
    ]);
    if (is_array($decision) && ($decision['type'] ?? '') === 'intent') {
      $portable = $this->convertHarnessDecisionToRunnerDecision($decision);
      if ($portable !== NULL) {
        $snapshot['deterministic_actor_decision'] = $portable;
        $snapshot['deterministic_actor_process_flow'] = [
          'flow_id' => (string) ($decision['decision_meta']['flow_id'] ?? ''),
          'archetypes' => $archetypes,
          'reason' => (string) ($decision['reason'] ?? ''),
        ];
      }
    }

    return $snapshot;
  }

  /**
   * Load LangGraph workflow bindings from the canonical process-flow registry.
   *
   * @return array<int, array<string, mixed>>
   *   Registered workflow bindings.
   */
  protected function resolveActorWorkflowBindings(): array {
    if (!is_object($this->processFlowRegistry) || !method_exists($this->processFlowRegistry, 'allFlows')) {
      return [];
    }
    $bindings = [];
    foreach ($this->processFlowRegistry->allFlows() as $flow) {
      if (!is_array($flow['workflow_bindings'] ?? NULL)) {
        continue;
      }
      foreach ($flow['workflow_bindings'] as $binding) {
        if (is_array($binding)) {
          $bindings[] = $binding;
        }
      }
    }
    return $bindings;
  }

  /**
   * Build the smallest useful planner profile for read-only snapshot planning.
   *
   * @param array<string,mixed> $snapshot
   *
   * @return array<string,mixed>
   *   Planner profile.
   */
  protected function buildPlannerProfile(array $snapshot, int $campaign_id, string $actor_id, int $character_id): array {
    $actor_entity = is_array($snapshot['actor_entity'] ?? NULL) ? $snapshot['actor_entity'] : [];
    $metadata = is_array($actor_entity['state']['metadata'] ?? NULL) ? $actor_entity['state']['metadata'] : [];
    $display_name = trim((string) ($metadata['display_name'] ?? $metadata['name'] ?? $actor_entity['name'] ?? $actor_id));

    return [
      'campaign_id' => $campaign_id,
      'actor_id' => $actor_id,
      'character_id' => $character_id > 0 ? $character_id : NULL,
      'character_name' => $display_name,
      'persona' => [
        'tone' => 'curious',
      ],
    ];
  }

  /**
   * Convert a harness decision into the runner's tool-decision envelope.
   *
   * @param array<string,mixed> $decision
   *
   * @return array<string,mixed>|null
   *   Runner decision envelope or NULL.
   */
  protected function convertHarnessDecisionToRunnerDecision(array $decision): ?array {
    $intent = is_array($decision['intent'] ?? NULL) ? $decision['intent'] : [];
    $tool_name = trim((string) ($intent['type'] ?? ''));
    if ($tool_name === '') {
      return NULL;
    }

    return [
      'decision_type' => 'tool',
      'tool_name' => $tool_name,
      'tool_payload' => $intent,
      'reason' => (string) ($decision['reason'] ?? 'deterministic_actor_process_flow'),
      'decision_meta' => is_array($decision['decision_meta'] ?? NULL) ? $decision['decision_meta'] : [],
    ];
  }

  /**
   * Start the preferred starter quest and return its quest_id.
   */
  protected function startStarterQuest(int $campaign_id, int $character_id, string $required_template_id = ''): string {
    $preferred_templates = $required_template_id !== '' ? [$required_template_id] : ['tavern_storyline_leads'];
    $available = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['quest_id', 'source_template_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['offered', 'available', 'active', 'ready_for_turn_in'], 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    if (empty($available)) {
      return '';
    }

    $quest_id = '';
    foreach ($preferred_templates as $template_id) {
      foreach ($available as $quest) {
        if (($quest['source_template_id'] ?? '') === $template_id) {
          $quest_id = (string) ($quest['quest_id'] ?? '');
          break 2;
        }
      }
    }
    if ($quest_id === '' && $required_template_id !== '') {
      return '';
    }
    if ($quest_id === '') {
      $quest_id = (string) ($available[0]['quest_id'] ?? '');
    }

    if ($quest_id === '') {
      return '';
    }

    $started = $this->questTracker->startQuest($campaign_id, $quest_id, $character_id);
    return $started ? $quest_id : '';
  }

  /**
   * Resolve deterministic quest wayfinding from active objective destinations.
   *
   * @param array<int, array<string, mixed>> $active_quests
   *   Active quest rows including current objectives.
   *
   * @return array<string, mixed>
   *   Deterministic wayfinding payload.
   */
  protected function resolveDeterministicWayfinding(int $campaign_id, string $active_room_id, array $active_quests): array {
    if ($campaign_id <= 0 || trim($active_room_id) === '') {
      return [
        'available' => FALSE,
        'reason' => 'missing_runtime_context',
      ];
    }

    $objective_ref = $this->extractObjectiveDestinationReference($active_quests);
    if ($objective_ref === NULL) {
      return [
        'available' => FALSE,
        'reason' => 'no_objective_destination_reference',
      ];
    }

    $dungeon_data = $this->loadLatestDungeonData($campaign_id, $active_room_id);
    if ($dungeon_data === NULL) {
      return [
        'available' => FALSE,
        'reason' => 'missing_dungeon_payload',
      ];
    }

    $destination_room_id = $this->resolveDungeonRoomId($dungeon_data, (string) $objective_ref['destination']);
    if ($destination_room_id === '') {
      $destination_room_id = (string) $objective_ref['destination'];
    }
    if ($destination_room_id === $active_room_id) {
      return [
        'available' => FALSE,
        'reason' => 'objective_destination_in_active_room',
        'quest_id' => (string) $objective_ref['quest_id'],
        'objective_id' => (string) $objective_ref['objective_id'],
        'destination' => (string) $objective_ref['destination'],
        'destination_room_id' => $destination_room_id,
      ];
    }

    $route_plan = $this->navigationService->resolveRoomRoutePlan(
      $dungeon_data,
      $active_room_id,
      $destination_room_id
    );
    if (is_array($route_plan) && trim((string) ($route_plan['next_room_id'] ?? '')) !== '') {
      $next_room_hop = trim((string) $route_plan['next_room_id']);
      $capabilities = $this->navigationService->buildNavigationCapabilitiesWithRoadNetwork($dungeon_data, $active_room_id);
      $connection_id = '';
      foreach ($capabilities as $capability) {
        if (!is_array($capability) || empty($capability['available'])) {
          continue;
        }
        $target_room_id = trim((string) ($capability['target_room_id'] ?? ''));
        if ($target_room_id !== $next_room_hop) {
          continue;
        }
        $connection_id = trim((string) ($capability['connection_id'] ?? ''));
        break;
      }

      return [
        'available' => TRUE,
        'reason' => !empty($route_plan['is_direct'])
          ? 'quest_destination_capability'
          : 'quest_destination_route_hop',
        'quest_id' => (string) $objective_ref['quest_id'],
        'objective_id' => (string) $objective_ref['objective_id'],
        'destination' => (string) $objective_ref['destination'],
        'destination_room_id' => $destination_room_id,
        'target_room_id' => $next_room_hop,
        'connection_id' => $connection_id,
        'route_hop_count' => (int) ($route_plan['hop_count'] ?? 0),
      ];
    }

    return [
      'available' => FALSE,
      'reason' => 'no_available_quest_destination_capability',
      'quest_id' => (string) $objective_ref['quest_id'],
      'objective_id' => (string) $objective_ref['objective_id'],
      'destination' => (string) $objective_ref['destination'],
      'destination_room_id' => $destination_room_id,
    ];
  }

  /**
   * Extract current objective destination reference from active quests.
   *
   * @param array<int, array<string, mixed>> $active_quests
   *   Active quest rows.
   *
   * @return array<string, string>|null
   *   quest_id/objective_id/destination when available.
   */
  protected function extractObjectiveDestinationReference(array $active_quests): ?array {
    foreach ($active_quests as $quest) {
      if (!is_array($quest)) {
        continue;
      }
      $quest_id = trim((string) ($quest['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }
      $current_objectives = is_array($quest['current_objectives'] ?? NULL) ? $quest['current_objectives'] : [];
      foreach ($current_objectives as $objective) {
        if (!is_array($objective)) {
          continue;
        }
        $destination = trim((string) (
          $objective['destination_id']
          ?? $objective['destination']
          ?? $objective['location_id']
          ?? $objective['location']
          ?? ''
        ));
        if ($destination === '') {
          continue;
        }
        return [
          'quest_id' => $quest_id,
          'objective_id' => trim((string) ($objective['objective_id'] ?? '')),
          'destination' => $destination,
        ];
      }
    }

    return NULL;
  }

  /**
   * Load the latest dungeon_data payload for one campaign.
   */
  protected function loadLatestDungeonData(int $campaign_id, string $active_room_id = ''): ?array {
    if ($campaign_id <= 0) {
      return NULL;
    }
    $active_room_id = trim($active_room_id);
    $rows = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->orderBy('id', 'DESC')
      ->range(0, 12)
      ->execute()
      ->fetchCol();
    if (!is_array($rows) || $rows === []) {
      return NULL;
    }

    $fallback = NULL;
    foreach ($rows as $row) {
      if (!is_string($row) || trim($row) === '') {
        continue;
      }
      $decoded = json_decode($row, TRUE);
      if (!is_array($decoded)) {
        continue;
      }
      if ($fallback === NULL) {
        $fallback = $decoded;
      }
      if ($active_room_id === '') {
        return $decoded;
      }

      $rooms = is_array($decoded['rooms'] ?? NULL) ? $decoded['rooms'] : [];
      foreach ($rooms as $room) {
        if (!is_array($room)) {
          continue;
        }
        $room_id = trim((string) ($room['room_id'] ?? ''));
        $source_room_id = trim((string) ($room['source_room_id'] ?? ''));
        if ($room_id === $active_room_id || $source_room_id === $active_room_id) {
          return $decoded;
        }
      }
    }

    return $fallback;
  }

  /**
   * Resolve a destination token to a runtime room_id in dungeon_data.
   */
  protected function resolveDungeonRoomId(array $dungeon_data, string $destination): string {
    $destination = trim($destination);
    if ($destination === '') {
      return '';
    }

    $rooms = is_array($dungeon_data['rooms'] ?? NULL) ? $dungeon_data['rooms'] : [];
    foreach ($rooms as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = trim((string) ($room['room_id'] ?? ''));
      $source_room_id = trim((string) ($room['source_room_id'] ?? ''));
      if ($destination === $room_id || ($source_room_id !== '' && $destination === $source_room_id)) {
        return $room_id;
      }
    }

    return $destination;
  }

}
