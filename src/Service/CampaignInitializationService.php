<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Exception\QuestTemplateReferenceIntegrityException;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPredictivePrefetchService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionReleaseService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Psr\Log\LoggerInterface;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\ChatSessionManager;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;

/**
 * Orchestrates complete campaign initialization with default dungeon and rooms.
 *
 * Authority boundary:
 * - dc_campaign_districts = campaign room source of truth created during bootstrap
 * - dc_campaign_connections = campaign traversal source of truth created during bootstrap
 * - dc_campaign_maps.dungeon_data = server-managed delivery snapshot seeded
 *   from campaign room/connector authority for compatibility/bootstrap delivery
 *
 * Responsible for:
 * - Creating campaign record
 * - Creating default starter dungeon based on theme
 * - Loading initial game content (Tavern Entrance room)
 * - Setting up NPCs and interactive objects
 * - Initializing campaign state
 *
 * Creates a fully playable campaign in one operation.
 */
class CampaignInitializationService {

  private const STARTER_CITY_DUNGEON_NAME = 'Absalom';
  private const STARTER_CITY_DUNGEON_DESCRIPTION = 'City hub containing The Gilded Tankard and nearby starter routes.';
  private const STARTER_CITY_STREETS_ROOM_ID = 'tpl_room_absalom_streets';
  private const STARTER_CITY_STREETS_CANONICAL_ROOM_ID = 'absalom-city-district-streets';
  private const STARTER_DEFAULT_SOURCE_ROOM_ID = 'tavern_entrance';
  private const STARTER_DEFAULT_RUNTIME_ROOM_ID = 'tavern_entrance';
  private const STARTER_UNDEAD_SOURCE_ROOM_ID = 'tpl_room_crypt_anteroom';
  private const STARTER_UNDEAD_RUNTIME_ROOM_ID = 'undead_crypt_entry_hall';
  private const STARTER_CANONICAL_CONNECTOR_DUNGEON_ID = 'tpl_dungeon_absalom_city';
  private const STARTER_LIBRARY_CONNECTOR_DUNGEON_ID = 'asset-library-starter-room';
  private const H3_ACTIVE_RESOLUTION = 14;
  private const INIT_STEP_BOOTSTRAP = 'campaign_bootstrap';
  private const INIT_PHASE_STRUCTURAL_INITIALIZING = 'structural_initializing';
  private const INIT_PHASE_STRUCTURAL_READY = 'structural_ready';

  protected Connection $database;
  protected UuidInterface $uuid;
  protected TimeInterface $time;
  protected LoggerInterface $logger;
  protected ModuleExtensionList $moduleList;
  protected QuestGeneratorService $questGenerator;
  protected CampaignNameGeneratorService $campaignNameGenerator;
  protected ?ChatSessionManager $chatSessionManager;
  protected ?NpcSheetGenerationService $npcSheetGenerationService;
  protected ?RoomViewImageService $roomViewImageService;
  protected ?StorylineManagerService $storylineManager;
  protected ?RelationshipManagerService $relationshipManager;
  protected ?ExitConnectorAuthorityService $connectorDefinitionService;
  protected ?NavigationRuntimeService $navigationRuntime;
  protected ?H3ProjectionQueueService $h3ProjectionQueue;
  protected ?StarterProjectionArtifactRegistryService $starterProjectionArtifactRegistry;
  protected StorylineQuestLifecycleService $storylineQuestLifecycleService;
  protected CampaignClockService $campaignClockService;
  protected ConfigFactoryInterface $configFactory;
  protected ?DungeonEditorService $dungeonEditor;
  protected ?RuntimeCanonicalContentResolver $runtimeCanonicalContentResolver;
  protected ?CanonicalRoomProjectionService $canonicalRoomProjection;
  protected ?ModuleConversionReleaseService $moduleConversionReleaseService;
  protected ?CanonicalQuestTemplateService $canonicalQuestTemplateService;
  protected ?RoomStateService $roomStateService;
  protected ?StorylineRealizationService $storylineRealization = NULL;
  protected ?StorylineInstitutionRealizationService $storylineInstitutionRealization = NULL;
  protected ?PublishedDistrictCopyService $publishedDistrictCopy = NULL;

  public function __construct(
    Connection $database,
    UuidInterface $uuid,
    TimeInterface $time,
    LoggerChannelFactoryInterface $logger_factory,
    ModuleExtensionList $module_list,
    QuestGeneratorService $quest_generator,
    CampaignNameGeneratorService $campaign_name_generator,
    CampaignClockService $campaign_clock_service,
    StorylineQuestLifecycleService $storyline_quest_lifecycle_service,
    ?ChatSessionManager $chat_session_manager = NULL,
    ?NpcSheetGenerationService $npc_sheet_generation_service = NULL,
    ?RoomViewImageService $room_view_image_service = NULL,
    ?StorylineManagerService $storyline_manager = NULL,
    ?RelationshipManagerService $relationship_manager = NULL,
    ?ExitConnectorAuthorityService $connector_definition_service = NULL,
    ?NavigationRuntimeService $navigation_runtime = NULL,
    ?H3ProjectionQueueService $h3_projection_queue = NULL,
    ?StarterProjectionArtifactRegistryService $starter_projection_artifact_registry = NULL,
    ?ConfigFactoryInterface $config_factory = NULL,
    ?DungeonEditorService $dungeon_editor = NULL,
    ?RuntimeCanonicalContentResolver $runtime_canonical_content_resolver = NULL,
    ?CanonicalRoomProjectionService $canonical_room_projection = NULL,
    ?ModuleConversionReleaseService $module_conversion_release_service = NULL,
    ?CanonicalQuestTemplateService $canonical_quest_template_service = NULL,
    ?RoomStateService $room_state_service = NULL,
    protected ?CampaignMembershipService $campaignMembership = NULL,
    ?StorylineRealizationService $storyline_realization = NULL,
    ?StorylineInstitutionRealizationService $storyline_institution_realization = NULL,
    ?PublishedDistrictCopyService $published_district_copy = NULL,
    protected ?\Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue $forestCaveDistrictQueue = NULL,
    protected ?\Drupal\dungeoncrawler_content\Service\Generation\DistrictPredictivePrefetchService $districtPredictivePrefetch = NULL,
    protected ?\Drupal\dungeoncrawler_content\Service\Generation\DistrictQueueSubmission $districtQueueSubmission = NULL,
  ) {
    $this->database = $database;
    $this->uuid = $uuid;
    $this->time = $time;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
    $this->moduleList = $module_list;
    $this->questGenerator = $quest_generator;
    $this->campaignNameGenerator = $campaign_name_generator;
    $this->configFactory = $config_factory ?? Drupal::configFactory();
    $this->campaignClockService = $campaign_clock_service;
    $this->chatSessionManager = $chat_session_manager;
    $this->npcSheetGenerationService = $npc_sheet_generation_service;
    $this->roomViewImageService = $room_view_image_service;
    $this->storylineManager = $storyline_manager;
    $this->relationshipManager = $relationship_manager;
    $this->connectorDefinitionService = $connector_definition_service;
    $this->navigationRuntime = $navigation_runtime;
    $this->h3ProjectionQueue = $h3_projection_queue;
    $this->starterProjectionArtifactRegistry = $starter_projection_artifact_registry;
    $this->storylineQuestLifecycleService = $storyline_quest_lifecycle_service;
    $this->dungeonEditor = $dungeon_editor;
    $this->runtimeCanonicalContentResolver = $runtime_canonical_content_resolver;
    $this->canonicalRoomProjection = $canonical_room_projection;
    $this->moduleConversionReleaseService = $module_conversion_release_service;
    $this->canonicalQuestTemplateService = $canonical_quest_template_service;
    $this->roomStateService = $room_state_service;
    $this->storylineRealization = $storyline_realization;
    $this->storylineInstitutionRealization = $storyline_institution_realization;
    $this->publishedDistrictCopy = $published_district_copy;
  }

  /**
   * Initialize a complete campaign with default dungeon and starting content.
   *
   * @param int $uid
   *   Campaign owner user ID.
   * @param string $name
   *   Campaign name.
   * @param string $theme
   *   Campaign theme (classic_dungeon, goblin_warrens, undead_crypt).
   * @param string $difficulty
   *   Difficulty level (normal, hard, extreme).
   *
   * @return int
   *   Campaign ID on success, or 0 on failure.
   */
  public function initializeCampaign(
    int $uid,
    string $name,
    string $theme,
    string $difficulty,
    ?array $source = NULL
  ): int {
    $source = $this->normalizeCampaignSource($source, $theme);
    if ($source['kind'] === 'published_dungeon') {
      return $this->initializeCampaignFromPublishedDungeon($uid, $name, $difficulty, $source);
    }
    if ($source['kind'] === 'forest_cave') {
      return $this->initializeForestCaveCampaign($uid, $name, $difficulty, $source);
    }
    $theme = (string) $source['theme'];
    $now = $this->time->getRequestTime();
    $campaign_name = $this->resolveCampaignName($name, $theme, $uid, $now);
    $operation_uuid = $this->uuid->generate();
    $campaign_id = 0;
    $phase = 'bootstrap_start';

    $transaction = $this->database->startTransaction('campaign_init');
    try {
      // 1. Create campaign record
      $phase = 'create_campaign_record';
      $campaign_id = $this->createCampaign($uid, $campaign_name, $theme, $difficulty, $now);
      if (!$campaign_id) {
        return 0;
      }
      $phase = 'resolve_campaign_profile';
      $campaign_profile = $this->resolveCampaignProfile($theme);
      $phase = 'claim_initialization_step';
      $this->claimInitializationStep(
        $campaign_id,
        $operation_uuid,
        self::INIT_STEP_BOOTSTRAP,
        $now
      );

      $phase = 'resolve_starter_blueprint';
      $starter_blueprint = $this->resolveStarterBlueprint($campaign_profile, $theme);
      $this->assertStarterBlueprintContract($starter_blueprint);
      $phase = 'load_starter_room_seed';
      $starter_room = $this->loadStarterRoomSeed($starter_blueprint);
      if ($starter_room === NULL) {
        $transaction->rollBack();
        $this->logger->error('Failed to load explicit starter room asset for campaign {campaign_id}', [
          'campaign_id' => $campaign_id,
        ]);
        return 0;
      }
      $starter_room_ids = $this->resolveStarterRoomIdentifiers($starter_room);
      $starter_runtime_room_id = $starter_room_ids['runtime_room_id'];

      // 2. Create default starter dungeon
      $phase = 'create_starter_dungeon';
      $dungeon_id = $this->createStarterDungeon($campaign_id, $theme, $now, $starter_room, $starter_blueprint);
      if (!$dungeon_id) {
        $transaction->rollBack();
        $this->logger->error('Failed to create starter dungeon for campaign {campaign_id}', [
          'campaign_id' => $campaign_id,
        ]);
        return 0;
      }
      $connected_room_source_id = trim((string) ($starter_blueprint['connected_room_source_id'] ?? ''));
      if ($connected_room_source_id !== '') {
        $phase = 'seed_starter_connector_authority';
        $this->seedStarterConnectorAuthority($campaign_id, $dungeon_id, $starter_runtime_room_id);
      }
      $starter_frontier_room_ids = [$starter_runtime_room_id];
      if ($connected_room_source_id !== '') {
        $starter_frontier_room_ids[] = $connected_room_source_id;
      }
      $starter_frontier_room_ids = array_values(array_unique(array_filter(array_map(
        static fn(string $room_id): string => trim($room_id),
        $starter_frontier_room_ids
      ))));
      sort($starter_frontier_room_ids);
      $starter_profile_id = trim((string) ($starter_blueprint['starter_profile_id'] ?? ''));

      // 3. Load starter room and content.
      $phase = 'load_starter_room_into_campaign';
      if (!$this->loadStarterRoomIntoCampaign($campaign_id, $now, $starter_room, $starter_blueprint)) {
        $transaction->rollBack();
        $this->logger->error('Failed to load starter room into campaign {campaign_id}', [
          'campaign_id' => $campaign_id,
        ]);
        return 0;
      }

      $phase = 'seed_starter_quests';
      $this->seedStarterQuests($campaign_id, $difficulty, $now, $starter_runtime_room_id, $starter_blueprint);

      // 5. Bootstrap hierarchical chat sessions for the campaign.
      //    Include the starter dungeon and starter room so they get
      //    dedicated sessions from the very start.

      $phase = 'bootstrap_chat_sessions';
      $this->bootstrapChatSessions(
        $campaign_id,
        $campaign_name,
        $dungeon_id,
        $starter_runtime_room_id,
        (string) ($starter_room['name'] ?? 'The Gilded Tankard'),
        (string) ($starter_room['description'] ?? '')
      );
      if ($this->roomViewImageService) {
        $phase = 'warm_starter_room_view_image_cache';
        $this->roomViewImageService->warmRoomViewImageCache($starter_room, [
          'campaign_id' => $campaign_id,
          'dungeon_id' => $dungeon_id,
          'room_id' => $starter_runtime_room_id,
        ]);
      }
      if (!$this->h3ProjectionQueue) {
        throw new \RuntimeException('Campaign initialization contract violation: H3 projection provisioning service is required for starter readiness.');
      }
      $phase = 'provision_h3_launch_slice';
      $starter_provisioning_result = $this->h3ProjectionQueue->provisionLaunchSliceNow(
        $campaign_id,
        $dungeon_id,
        $starter_frontier_room_ids
      );
      $phase = 'persist_campaign_active_state';
      $this->persistCampaignActiveState($campaign_id, $dungeon_id, $starter_runtime_room_id, $now);
      $canonical_graph_version = trim((string) ($starter_provisioning_result['canonical_graph_version'] ?? ''));
      $campaign_graph_version = trim((string) ($starter_provisioning_result['campaign_graph_version'] ?? ''));
      if ($canonical_graph_version === '' || $campaign_graph_version === '') {
        throw new \RuntimeException('Campaign initialization contract violation: starter frontier provisioning did not return graph versions.');
      }
      if (!$this->starterProjectionArtifactRegistry) {
        throw new \RuntimeException('Campaign initialization contract violation: starter artifact registry service is required.');
      }
      $phase = 'upsert_starter_artifact_manifest';
      $starter_manifest = $this->starterProjectionArtifactRegistry->upsertStarterArtifactManifest(
        $starter_profile_id,
        $canonical_graph_version,
        $starter_frontier_room_ids,
        [
          'campaign_graph_version' => $campaign_graph_version,
          'trigger' => 'campaign_creation',
          'campaign_id' => $campaign_id,
          'dungeon_id' => $dungeon_id,
        ]
      );
      $starter_source_contract_hash = trim((string) ($starter_manifest['starter_source_contract_hash'] ?? ''));
      $starter_artifact_version = trim((string) ($starter_manifest['starter_artifact_version'] ?? ''));
      if ($starter_source_contract_hash === '' || $starter_artifact_version === '') {
        throw new \RuntimeException('Campaign initialization contract violation: starter artifact manifest is missing required version/hash metadata.');
      }
      $phase = 'complete_initialization_step';
      $this->completeInitializationStep(
        $campaign_id,
        self::INIT_STEP_BOOTSTRAP,
        $now,
        [
          'operation_uuid' => $operation_uuid,
          'dungeon_id' => $dungeon_id,
          'starter_room_id' => $starter_runtime_room_id,
        ]
      );
      $phase = 'persist_campaign_ready_phase';
      $this->persistCampaignInitPhase($campaign_id, self::INIT_PHASE_STRUCTURAL_READY, [
        'owner' => 'CampaignInitializationService',
        'ready_at' => gmdate('c', $now),
        'dungeon_id' => $dungeon_id,
        'runtime_dungeon_id' => $dungeon_id,
        'runtime_active_room_id' => $starter_runtime_room_id,
        'starter_room_id' => $starter_runtime_room_id,
        'operation_uuid' => $operation_uuid,
        'starter_profile_id' => $starter_profile_id,
        'starter_artifact_version' => $starter_artifact_version,
        'starter_source_contract_hash' => $starter_source_contract_hash,
        'starter_frontier_room_ids' => $starter_frontier_room_ids,
        'starter_frontier_scope_hash' => hash('sha256', implode(',', $starter_frontier_room_ids)),
        'starter_canonical_graph_version' => $canonical_graph_version,
        'starter_campaign_graph_version' => $campaign_graph_version,
        'starter_frontier_certified_at' => gmdate('c', $now),
        'starter_artifact_registry_content_type' => StarterProjectionArtifactRegistryService::CONTENT_TYPE,
        'starter_artifact_registry_content_id' => $starter_profile_id,
      ], $now);

      $this->logger->info('Campaign {campaign_id} initialized with starter dungeon {dungeon_id}', [
        'campaign_id' => $campaign_id,
        'dungeon_id' => $dungeon_id,
      ]);

      return $campaign_id;
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      $this->logger->error('Campaign initialization failed (operation={operation_uuid}, phase={phase}, campaign_id={campaign_id}, uid={uid}, theme={theme}, difficulty={difficulty}, exception={exception_class}): {error}', [
        'operation_uuid' => $operation_uuid,
        'phase' => $phase,
        'campaign_id' => $campaign_id,
        'uid' => $uid,
        'theme' => $theme,
        'difficulty' => $difficulty,
        'exception_class' => $e::class,
        'error' => $e->getMessage(),
      ]);
      $trace = $e->getTraceAsString();
      if ($trace !== '') {
        $this->logger->error('Campaign initialization failure trace (operation={operation_uuid}): {trace}', [
          'operation_uuid' => $operation_uuid,
          'trace' => substr($trace, 0, 4000),
        ]);
      }
      return 0;
    }
  }

  /**
   * Create a fresh opt-in campaign, failing closed until its district is ready.
   */
  private function initializeForestCaveCampaign(int $uid, string $name, string $difficulty, array $source): int {
    if ($this->forestCaveDistrictQueue === NULL || $this->districtQueueSubmission === NULL) {
      throw new \RuntimeException('forest_cave_campaign_queue_unavailable');
    }
    $now = (int) $this->time->getRequestTime();
    $campaign_name = trim($name) !== '' ? trim($name) : 'Forest Campaign';
    $operation = $this->uuid->generate();
    $profile = [
      'content_profile_id' => 'forest-cave-generated-v1',
      'starter_profile_id' => 'forest-cave-generated-v1',
      'launch_policy' => ['default_active_dungeon_id' => '', 'default_active_room_id' => '', 'runtime_fallback_mode' => 'campaign_profile_only'],
      'narrative_hub_policy' => ['primary_room_id' => '', 'primary_contact_actor_id' => NULL, 'quest_completion_room_id' => '', 'fallback_mode' => 'campaign_profile'],
    ];
    $transaction = $this->database->startTransaction('forest_cave_campaign_init');
    try {
      $campaign_id = $this->createCampaign($uid, $campaign_name, 'forest', $difficulty, $now, $profile);
      if ($campaign_id <= 0) {
        throw new \RuntimeException('forest_cave_campaign_creation_failed');
      }
      $this->claimInitializationStep($campaign_id, $operation, self::INIT_STEP_BOOTSTRAP, $now);
      $this->districtQueueSubmission->enqueue([
        'kind' => \Drupal\dungeoncrawler_content\Plugin\QueueWorker\ForestCaveCampaignInitializationQueueWorker::ITEM_KIND,
        'campaign_id' => $campaign_id,
        'operation_uuid' => $operation,
        'created' => $now,
        'campaign_name' => $campaign_name,
        'difficulty' => $difficulty,
        'source' => $source,
      ]);
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }

    return $campaign_id;
  }

  /**
   * Runs the queued forest/cave campaign bootstrap outside the web request.
   */
  public function processForestCaveCampaignInitialization(array $item): void {
    if (($item['kind'] ?? NULL) !== \Drupal\dungeoncrawler_content\Plugin\QueueWorker\ForestCaveCampaignInitializationQueueWorker::ITEM_KIND
      || !is_int($item['campaign_id'] ?? NULL) || $item['campaign_id'] <= 0
      || !is_string($item['operation_uuid'] ?? NULL) || $item['operation_uuid'] === ''
      || !is_int($item['created'] ?? NULL)
      || !is_string($item['campaign_name'] ?? NULL) || $item['campaign_name'] === ''
      || !is_string($item['difficulty'] ?? NULL) || $item['difficulty'] === ''
      || !is_array($item['source'] ?? NULL)) {
      throw new \InvalidArgumentException('forest_cave_campaign_init_item_invalid');
    }
    if ($this->forestCaveDistrictQueue === NULL) {
      throw new \RuntimeException('forest_cave_district_queue_unavailable');
    }
    $campaign_id = $item['campaign_id'];
    $operation = $item['operation_uuid'];
    $now = $item['created'];
    $campaign_name = $item['campaign_name'];
    $difficulty = $item['difficulty'];
    $source = $item['source'];
    $step = $this->database->select('dc_campaign_initialization_steps', 's')
      ->fields('s', ['step_status'])
      ->condition('campaign_id', $campaign_id)
      ->condition('operation_uuid', $operation)
      ->condition('step_name', self::INIT_STEP_BOOTSTRAP)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($step === 'completed') {
      return;
    }
    if ($step !== 'in_progress') {
      throw new \RuntimeException('forest_cave_campaign_init_step_unavailable:' . $campaign_id);
    }
    $campaign_data_json = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['campaign_data'])
      ->condition('id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $campaign_data = is_string($campaign_data_json)
      ? json_decode($campaign_data_json, TRUE, 512, JSON_THROW_ON_ERROR)
      : NULL;
    $profile = is_array($campaign_data) ? ($campaign_data['profile'] ?? NULL) : NULL;
    if (!is_array($profile) || ($profile['content_profile_id'] ?? NULL) !== 'forest-cave-generated-v1') {
      throw new \RuntimeException('forest_cave_campaign_profile_invalid:' . $campaign_id);
    }

    try {
      $status = $this->forestCaveDistrictQueue->provisionInitial(
        $campaign_id, $source['world_id'], $source['district_h3'], $source['seed'],
        $source['party_level'], $source['population_rule'],
        $source['vertical_rule'] ?? ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER,
      );
      $transaction = $this->database->startTransaction('forest_cave_campaign_materialize');
      $runtime = (string) $status['runtime_district_id'];
      $profile['starter_runtime_room_id'] = $runtime;
      $profile['launch_policy']['default_active_dungeon_id'] = $runtime;
      $profile['launch_policy']['default_active_room_id'] = $runtime;
      $profile['narrative_hub_policy']['primary_room_id'] = $runtime;
      $profile['narrative_hub_policy']['quest_completion_room_id'] = $runtime;
      $this->persistCampaignActiveState($campaign_id, $runtime, $runtime, $now, $profile);
      $this->bootstrapChatSessions($campaign_id, $campaign_name, $runtime, $runtime, 'Forest district', 'A forest of old trees and mossy ground.');
      $details = [
        'source_kind' => 'forest_cave',
        'runtime_dungeon_id' => $runtime,
        'runtime_active_room_id' => $runtime,
        'starter_room_id' => $runtime,
        'operation_uuid' => $operation,
        'launch_slice_room_ids' => [$runtime],
      ];
      $this->completeInitializationStep($campaign_id, self::INIT_STEP_BOOTSTRAP, $now, $details);
      $this->persistCampaignInitPhase($campaign_id, self::INIT_PHASE_STRUCTURAL_READY, $details, $now);
      $storyline_template_id = trim((string) ($source['storyline_template_id'] ?? ''));
      if ($storyline_template_id !== '') {
        $phase = 'activate_generated_starting_storyline';
        $template = $this->storylineManager?->getLatestPublishedTemplate($storyline_template_id);
        $template_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
        $source_dungeon_id = StorylineRealizationService::primaryEntryDungeonId($template_data);
        if ($source_dungeon_id === '') {
          throw new \RuntimeException('forest_cave_storyline_entry_district_missing');
        }
        $origin = H3SpatialHelper::h3CellCenter($source['district_h3']);
        $tactical_hex_id = H3SpatialHelper::latLngToH3Index(
          (float) $origin['latitude'],
          (float) $origin['longitude'],
          H3SpatialHelper::TACTICAL_RESOLUTION,
        );
        $this->activateStartingStoryline(
          $campaign_id,
          $storyline_template_id,
          $source_dungeon_id,
          $runtime,
          [$source_dungeon_id => $runtime],
          ['tactical_hex_id' => $tactical_hex_id],
        );
      }
      if ($this->districtPredictivePrefetch !== NULL) {
        $prefetch = $this->districtPredictivePrefetch->prefetchAfterMovement(
          $campaign_id,
          (string) $source['world_id'],
          0,
          [H3SpatialHelper::districtRepresentativeCell((string) $source['district_h3'])],
          DistrictPredictivePrefetchService::MAX_RINGS,
        );
        if (($prefetch['status'] ?? NULL) !== 'planned') {
          throw new \RuntimeException('forest_cave_initial_prefetch_blocked');
        }
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      if (!\Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException::isBusy($exception)) {
        $this->markForestCaveInitializationFailed($campaign_id, $operation, $now, $exception);
      }
      throw $exception;
    }
  }

  private function markForestCaveInitializationFailed(
    int $campaign_id,
    string $operation,
    int $timestamp,
    \Throwable $exception,
  ): void {
    $transaction = $this->database->startTransaction('forest_cave_campaign_failure');
    try {
      $details = [
        'error' => mb_strcut($exception->getMessage(), 0, 1000, 'UTF-8'),
        'operation_uuid' => $operation,
      ];
      $this->database->update('dc_campaign_initialization_steps')
        ->fields([
          'step_status' => 'failed',
          'details' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
          'updated' => $timestamp,
        ])
        ->condition('campaign_id', $campaign_id)
        ->condition('operation_uuid', $operation)
        ->condition('step_name', self::INIT_STEP_BOOTSTRAP)
        ->condition('step_status', 'in_progress')
        ->execute();
      $this->persistCampaignInitPhase($campaign_id, 'structural_failed', $details, $timestamp);
      unset($transaction);
    }
    catch (\Throwable $failure) {
      $transaction->rollBack();
      throw new \RuntimeException(
        'forest_cave_campaign_failure_state_persist_failed:' . $campaign_id . ':' . $failure->getMessage(),
        0,
        $exception,
      );
    }
  }

  /**
   * Initialize a campaign from a current published canonical dungeon version.
   *
   * @param array{kind:string,dungeon_id:string,version_id?:string,storyline_template_id?:string,module_release_id?:string,module_id?:string,module_version?:string,module_archive_sha256?:string} $source
   *   Validated source selector.
   */
  private function initializeCampaignFromPublishedDungeon(
    int $uid,
    string $name,
    string $difficulty,
    array $source
  ): int {
    if ($this->publishedDistrictCopy !== NULL) {
      $trusted_package = $this->publishedDistrictCopy->loadPublishedSource($source);
      if (is_array($trusted_package)) {
        return $this->initializeCampaignFromTrustedDistrictCopy(
          $uid,
          $name,
          $difficulty,
          $source,
          $trusted_package,
        );
      }
    }
    $now = $this->time->getRequestTime();
    $operation_uuid = $this->uuid->generate();
    $campaign_id = 0;
    $phase = 'bootstrap_start';

    $transaction = $this->database->startTransaction('campaign_init');
    try {
      $phase = 'resolve_published_dungeon_source';
      $published = $this->resolvePublishedDungeonSource($source);
      $source = $published['source'];
      $aggregate = $published['aggregate'];
      $entrance_placement = $published['entrance_placement'];
      $runtime_dungeon_id = $this->uuid->generate();
      $campaign_theme = $this->resolvePublishedDungeonTheme($aggregate);
      $campaign_name = trim($name) !== '' ? trim($name) : (string) $aggregate['name'];
      $campaign_profile = $this->buildPublishedDungeonCampaignProfile($published, $runtime_dungeon_id);
      $module_quest = $this->resolvePublishedModuleQuest($published);

      $phase = 'create_campaign_record';
      $campaign_id = $this->createCampaign($uid, $campaign_name, $campaign_theme, $difficulty, $now, $campaign_profile);
      if (!$campaign_id) {
        return 0;
      }

      $phase = 'claim_initialization_step';
      $this->claimInitializationStep($campaign_id, $operation_uuid, self::INIT_STEP_BOOTSTRAP, $now);

      $phase = 'instantiate_published_dungeon_rooms';
      $room_context = $this->canonicalRoomProjection()->instantiatePublishedDungeonCampaignRooms($campaign_id, $published, $now);

      $phase = 'persist_published_district_surface';
      $connections = [];

      $phase = 'create_published_campaign_dungeon';
      $this->createPublishedCampaignDungeon($campaign_id, $runtime_dungeon_id, $published, $room_context['rooms'], $connections, $now);
      if (($aggregate['kind'] ?? 'dungeon') === 'district') {
        $this->instantiateCanonicalAdjacentDistricts(
          $campaign_id,
          $published,
          $room_context,
          $runtime_dungeon_id,
          $now,
        );
      }

      $phase = 'persist_published_sparse_h3_mappings';
      $this->canonicalRoomProjection()->persistPublishedCampaignSparseH3Mappings($runtime_dungeon_id, $room_context['sparse_h3_rooms'], $now);

      $entrance_room = $room_context['rooms_by_placement_id'][(string) $entrance_placement['placement_id']] ?? NULL;
      if (!is_array($entrance_room)) {
        throw new \RuntimeException('campaign_source_room_instantiation_invalid: entrance placement was not materialized.');
      }
      $entrance_room_id = (string) $entrance_room['room_id'];
      $launch_slice_room_ids = array_values(array_unique(array_map(
        static fn(array $room): string => (string) $room['room_id'],
        $room_context['rooms']
      )));
      unset($room_context, $published, $aggregate, $connections);

      if ($module_quest !== NULL) {
        $phase = 'seed_published_module_quest';
        $this->seedPublishedModuleQuest($campaign_id, $module_quest['template_id'], $difficulty, $entrance_room_id, $runtime_dungeon_id);
        if ($this->roomStateService === NULL) {
          throw new \RuntimeException('campaign_source_module_quest_invalid: room discovery authority is required.');
        }
        $this->roomStateService->recordArrival($campaign_id, $entrance_room_id, $runtime_dungeon_id);
      }
      elseif ($this->roomStateService !== NULL) {
        $this->roomStateService->recordArrival($campaign_id, $entrance_room_id, $runtime_dungeon_id);
      }

      $phase = 'bootstrap_chat_sessions';
      $this->bootstrapChatSessions(
        $campaign_id,
        $campaign_name,
        $runtime_dungeon_id,
        $entrance_room_id,
        (string) ($entrance_room['name'] ?? $entrance_room_id),
        (string) ($entrance_room['description'] ?? '')
      );

      $phase = 'persist_campaign_active_state';
      $this->persistCampaignActiveState($campaign_id, $runtime_dungeon_id, $entrance_room_id, $now);

      if ($launch_slice_room_ids === []) {
        throw new \RuntimeException('Published-dungeon campaign initialization contract violation: no runtime rooms for launch.');
      }
      sort($launch_slice_room_ids);

      $phase = 'complete_initialization_step';
      $source_kind = isset($source['module_release_id']) ? 'module_release' : 'published_dungeon';
      $release_source = isset($source['module_release_id'])
        ? ['source_version_id' => (string) $source['version_id']]
        : [];
      $this->completeInitializationStep($campaign_id, self::INIT_STEP_BOOTSTRAP, $now, [
        'operation_uuid' => $operation_uuid,
        'source_kind' => $source_kind,
        'source_dungeon_id' => (string) $source['dungeon_id'],
        'module_release_id' => isset($source['module_release_id']) ? (string) $source['module_release_id'] : NULL,
        'module_id' => isset($source['module_id']) ? (string) $source['module_id'] : NULL,
        'module_version' => isset($source['module_version']) ? (string) $source['module_version'] : NULL,
        'module_archive_sha256' => isset($source['module_archive_sha256']) ? (string) $source['module_archive_sha256'] : NULL,
        'runtime_dungeon_id' => $runtime_dungeon_id,
        'starter_room_id' => $entrance_room_id,
      ] + $release_source);

      $phase = 'persist_campaign_ready_phase';
      $this->persistCampaignInitPhase($campaign_id, self::INIT_PHASE_STRUCTURAL_READY, [
        'owner' => 'CampaignInitializationService',
        'ready_at' => gmdate('c', $now),
        'source_kind' => $source_kind,
        'source_dungeon_id' => (string) $source['dungeon_id'],
        'module_release_id' => isset($source['module_release_id']) ? (string) $source['module_release_id'] : NULL,
        'module_id' => isset($source['module_id']) ? (string) $source['module_id'] : NULL,
        'module_version' => isset($source['module_version']) ? (string) $source['module_version'] : NULL,
        'module_archive_sha256' => isset($source['module_archive_sha256']) ? (string) $source['module_archive_sha256'] : NULL,
        'dungeon_id' => $runtime_dungeon_id,
        'runtime_dungeon_id' => $runtime_dungeon_id,
        'runtime_active_room_id' => $entrance_room_id,
        'starter_room_id' => $entrance_room_id,
        'operation_uuid' => $operation_uuid,
        'launch_slice_room_ids' => $launch_slice_room_ids,
        'launch_slice_scope_hash' => hash('sha256', implode(',', $launch_slice_room_ids)),
      ] + $release_source, $now);

      $storyline_template_id = trim((string) ($source['storyline_template_id'] ?? ''));
      if ($storyline_template_id !== '') {
        $phase = 'activate_starting_storyline';
        $this->activateStartingStoryline(
          $campaign_id,
          $storyline_template_id,
          (string) $source['dungeon_id'],
          $runtime_dungeon_id,
          [$source['dungeon_id'] => $runtime_dungeon_id],
          is_array($campaign_profile['launch_policy']['start_location'] ?? NULL) ? $campaign_profile['launch_policy']['start_location'] : [],
        );
      }

      $this->logger->info('Campaign {campaign_id} initialized from source {source_kind} dungeon {source_dungeon_id} version {source_version_id}', [
        'campaign_id' => $campaign_id,
        'source_kind' => $source_kind,
        'source_dungeon_id' => (string) $source['dungeon_id'],
        'source_version_id' => (string) $source['version_id'],
      ]);

      return $campaign_id;
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      $this->logger->error('Published-dungeon campaign initialization failed (operation={operation_uuid}, phase={phase}, campaign_id={campaign_id}, uid={uid}, difficulty={difficulty}, exception={exception_class}): {error}', [
        'operation_uuid' => $operation_uuid,
        'phase' => $phase,
        'campaign_id' => $campaign_id,
        'uid' => $uid,
        'difficulty' => $difficulty,
        'exception_class' => $e::class,
        'error' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Initialize a district campaign by copying publication-time output verbatim.
   */
  private function initializeCampaignFromTrustedDistrictCopy(
    int $uid,
    string $name,
    string $difficulty,
    array $source,
    array $package,
  ): int {
    if ($this->publishedDistrictCopy === NULL) {
      throw new \RuntimeException('Published district copy service is required.');
    }
    $operation_started_at = hrtime(TRUE);
    $stage_started_at = $operation_started_at;
    $now = (int) ($this->time->getRequestTime() ?? time());
    $operation_uuid = $this->uuid->generate();
    $campaign_id = 0;
    $phase = 'trusted_copy_start';
    $published = is_array($package['published'] ?? NULL) ? $package['published'] : [];
    $aggregate = is_array($published['aggregate'] ?? NULL) ? $published['aggregate'] : [];
    $entrance_placement = is_array($published['entrance_placement'] ?? NULL) ? $published['entrance_placement'] : [];
    $campaign_theme = trim((string) ($package['theme'] ?? 'authored'));
    $campaign_name = trim($name) !== '' ? trim($name) : (string) ($package['name'] ?? '');
    $published['source'] = array_replace((array) ($published['source'] ?? []), $source);
    $campaign_profile = $this->buildPublishedDungeonCampaignProfile($published, '', is_array($package['start_location'] ?? NULL) ? $package['start_location'] : []);
    $module_quest = $this->resolvePublishedModuleQuest($published);
    $transaction = $this->database->startTransaction('campaign_init_trusted_district_copy');
    try {
      $phase = 'create_campaign_record';
      $campaign_id = $this->createCampaign($uid, $campaign_name, $campaign_theme, $difficulty, $now, $campaign_profile);
      if ($campaign_id <= 0) {
        throw new \RuntimeException('Campaign record creation failed.');
      }
      $runtime_dungeon_id = $this->publishedDistrictCopy->runtimeDistrictId($package, $campaign_id);
      $campaign_profile = $this->buildPublishedDungeonCampaignProfile($published, $runtime_dungeon_id, is_array($package['start_location'] ?? NULL) ? $package['start_location'] : []);
      $campaign_profile['starter_runtime_room_id'] = $runtime_dungeon_id;
      $campaign_profile['launch_policy']['default_active_room_id'] = $runtime_dungeon_id;
      $campaign_profile['narrative_hub_policy']['primary_room_id'] = $runtime_dungeon_id;
      $campaign_profile['narrative_hub_policy']['quest_completion_room_id'] = $runtime_dungeon_id;
      $this->logTrustedCopyStage($operation_uuid, $campaign_id, $phase, $stage_started_at);
      $stage_started_at = hrtime(TRUE);

      $phase = 'claim_initialization_step';
      $this->claimInitializationStep($campaign_id, $operation_uuid, self::INIT_STEP_BOOTSTRAP, $now);
      $phase = 'copy_published_district';
      $copy = $this->publishedDistrictCopy->copyIntoCampaign(
        $campaign_id,
        $runtime_dungeon_id,
        $package,
        $now,
      );
      $this->publishedDistrictCopy->materializeAdjacentDistrictCopies(
        $campaign_id,
        (string) $package['source_dungeon_id'],
      );
      $entrance_room_id = (string) $copy['district_id'];
      $this->logTrustedCopyStage($operation_uuid, $campaign_id, $phase, $stage_started_at);
      $stage_started_at = hrtime(TRUE);

      $phase = 'seed_campaign_mutable_state';
      if ($module_quest !== NULL) {
        $this->seedPublishedModuleQuest(
          $campaign_id,
          $module_quest['template_id'],
          $difficulty,
          $entrance_room_id,
          $runtime_dungeon_id,
        );
      }
      if ($this->roomStateService !== NULL) {
        $this->roomStateService->recordArrival($campaign_id, $entrance_room_id, $runtime_dungeon_id);
      }
      $this->bootstrapChatSessions(
        $campaign_id,
        $campaign_name,
        $runtime_dungeon_id,
        $entrance_room_id,
        (string) ($package['name'] ?? $entrance_room_id),
        (string) ($package['description'] ?? ''),
      );
      $this->persistCampaignActiveState($campaign_id, $runtime_dungeon_id, $entrance_room_id, $now, $campaign_profile);
      $this->logTrustedCopyStage($operation_uuid, $campaign_id, $phase, $stage_started_at);
      $stage_started_at = hrtime(TRUE);

      $this->persistCampaignInitPhase(
        $campaign_id,
        self::INIT_PHASE_STRUCTURAL_INITIALIZING,
        [
          'owner' => self::class,
          'source_kind' => 'published_district_copy',
          'source_dungeon_id' => (string) $package['source_dungeon_id'],
          'source_version_id' => (string) $package['source_version_id'],
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'runtime_active_room_id' => $entrance_room_id,
          'operation_uuid' => $operation_uuid,
          'trusted_copy' => TRUE,
        ],
        $now,
      );
      $storyline_template_id = trim((string) ($source['storyline_template_id'] ?? ''));
      if ($storyline_template_id !== '') {
        $phase = 'activate_starting_storyline';
        $this->activateStartingStoryline(
          $campaign_id,
          $storyline_template_id,
          (string) $package['source_dungeon_id'],
          $runtime_dungeon_id,
          [$package['source_dungeon_id'] => $runtime_dungeon_id],
          is_array($package['start_location'] ?? NULL) ? $package['start_location'] : [],
        );
        $this->logTrustedCopyStage($operation_uuid, $campaign_id, $phase, $stage_started_at);
      }

      $phase = 'complete_initialization_step';
      $this->completeInitializationStep(
        $campaign_id,
        self::INIT_STEP_BOOTSTRAP,
        $now,
        [
          'operation_uuid' => $operation_uuid,
          'source_kind' => 'published_district_copy',
          'source_dungeon_id' => (string) $package['source_dungeon_id'],
          'source_version_id' => (string) $package['source_version_id'],
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'starter_room_id' => $entrance_room_id,
        ],
      );
      $this->persistCampaignInitPhase(
        $campaign_id,
        self::INIT_PHASE_STRUCTURAL_READY,
        [
          'owner' => self::class,
          'ready_at' => gmdate('c', $now),
          'source_kind' => 'published_district_copy',
          'source_dungeon_id' => (string) $package['source_dungeon_id'],
          'source_version_id' => (string) $package['source_version_id'],
          'dungeon_id' => $runtime_dungeon_id,
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'runtime_active_room_id' => $entrance_room_id,
          'starter_room_id' => $entrance_room_id,
          'operation_uuid' => $operation_uuid,
          'launch_slice_room_ids' => [$entrance_room_id],
          'source_version_id' => (string) $package['source_version_id'],
          'trusted_copy' => TRUE,
        ],
        $now,
      );
      $this->logTrustedCopyStage($operation_uuid, $campaign_id, 'campaign_ready', $operation_started_at);
      $this->logger->info('Campaign {campaign_id} initialized by trusted district copy from {source_dungeon_id} version {source_version_id}.', [
        'campaign_id' => $campaign_id,
        'source_dungeon_id' => (string) $package['source_dungeon_id'],
        'source_version_id' => (string) $package['source_version_id'],
      ]);
      return $campaign_id;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      $this->logger->error('Trusted district campaign initialization failed (operation={operation_uuid}, phase={phase}, campaign_id={campaign_id}, uid={uid}, exception={exception_class}): {error}', [
        'operation_uuid' => $operation_uuid,
        'phase' => $phase,
        'campaign_id' => $campaign_id,
        'uid' => $uid,
        'exception_class' => $exception::class,
        'error' => $exception->getMessage(),
      ]);
      throw $exception;
    }
  }

  private function logTrustedCopyStage(
    string $operation_uuid,
    int $campaign_id,
    string $stage,
    int $started_at_ns,
  ): void {
    $this->logger->notice(
      'Campaign initialization timing: operation={operation_uuid} campaign={campaign_id} stage={stage} duration_ms={duration_ms}',
      [
        'operation_uuid' => $operation_uuid,
        'campaign_id' => $campaign_id,
        'stage' => $stage,
        'duration_ms' => (int) round((hrtime(TRUE) - $started_at_ns) / 1000000),
      ],
    );
  }

  private function activateStartingStoryline(
    int $campaign_id,
    string $template_id,
    string $source_dungeon_id,
    string $runtime_dungeon_id,
    array $district_mappings,
    array $start_location = [],
  ): void {
    if ($this->storylineManager === NULL) {
      throw new \RuntimeException('Starting a storyline requires the storyline manager.');
    }
    $template = $this->storylineManager->getLatestPublishedTemplate($template_id);
    if ($this->storylineManager->isTemplateArchived($template)) {
      throw new \RuntimeException('The starting storyline is unavailable.');
    }
    $data = $template['template_data'] ?? NULL;
    if (!is_array($data)) {
      throw new \RuntimeException('The starting storyline is incomplete.');
    }
    if (trim((string) ($start_location['tactical_hex_id'] ?? '')) === '') {
      throw new \RuntimeException('campaign_starting_storyline_start_location_missing: starting storyline requires a district campaign start location.');
    }
    $storyline = $this->storylineManager->instantiateStorylineTemplate($campaign_id, $template_id, [
      'status' => 'available',
      'realize_storyline_assets' => FALSE,
    ]);
    $storyline_id = trim((string) ($storyline['storyline_id'] ?? ''));
    if ($storyline_id === '') {
      throw new \RuntimeException('The starting storyline was not created.');
    }
    $owner_uid = (int) $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['uid'])
      ->condition('id', $campaign_id)
      ->execute()
      ->fetchField();
    $principal = $owner_uid > 0 ? \Drupal\user\Entity\User::load($owner_uid) : NULL;
    if (!$principal) {
      throw new \RuntimeException('The starting storyline campaign owner is missing.');
    }
    $storyline = $this->storylineManager->realizeCampaignStorylineActors(
      $campaign_id,
      $storyline,
      $district_mappings,
      $principal
    );
    $storyline = $this->storylineManager->recordCampaignAttachment($campaign_id, $storyline_id, [
      'schema_version' => 'storyline-campaign-attachment-v2',
      'storyline_hook_source_district_id' => $source_dungeon_id,
      'storyline_hook_district_id' => $runtime_dungeon_id,
      'dungeons' => [[
        'source_dungeon_id' => $source_dungeon_id,
        'runtime_dungeon_id' => $runtime_dungeon_id,
      ]],
      'district_mappings' => $district_mappings,
      'actor_mappings' => [],
      'attached_at' => time(),
    ]);
    $this->realizeStartingStorylineObjects($campaign_id, $storyline);
    $this->storylineManager->instantiatePublishedStorylineQuests($campaign_id, $storyline);
    if ($this->storylineManager->activateCampaignStoryline($campaign_id, $storyline_id, TRUE) === NULL) {
      throw new \RuntimeException('The starting storyline could not be activated.');
    }
  }

  private function realizeStartingStorylineObjects(int $campaign_id, array $storyline): void {
    if ($this->storylineRealization === NULL) {
      throw new \RuntimeException('Starting storyline object realization service is required.');
    }
    $manifest = $this->storylineRealization->describeStorylineAssets($storyline);
    $items = new CampaignItemDefinitionStorage($this->database);
    foreach ((array) ($manifest['items'] ?? []) as $item) {
      $items->ensurePublished($campaign_id, (string) ($item['content_id'] ?? ''));
    }
    if ($this->relationshipManager !== NULL) {
      $this->relationshipManager->seedLibraryRelationships($campaign_id);
      $this->relationshipManager->seedStorylineContacts($campaign_id, $storyline, [
        'storyline_attachment' => TRUE,
      ]);
    }
    if ($this->storylineInstitutionRealization !== NULL) {
      $this->storylineInstitutionRealization->realizeStorylineInstitutions($campaign_id, $storyline);
    }
  }

  /**
   * Reuse a district instance or instantiate a published dungeon.
   *
   * @return string
   *   The campaign dungeon ID.
   */
  public function instantiateOrReusePublishedDungeonIntoCampaign(int $campaign_id, array $source): string {
    $published = $this->resolvePublishedDungeonSource($source);
    if (($published['aggregate']['kind'] ?? 'dungeon') !== 'district') {
      return (string) $this->instantiatePublishedDungeonIntoCampaign($campaign_id, $source)['runtime_dungeon_id'];
    }
    return $this->instantiateOrReusePublishedDistrictIntoCampaign($campaign_id, $source);
  }

  /**
   * Reuse or instantiate a source already identified as a published district.
   */
  public function instantiateOrReusePublishedDistrictIntoCampaign(int $campaign_id, array $source): string {
    $transaction = $this->database->startTransaction();
    try {
      $this->database->select('dc_campaigns', 'c')
        ->fields('c', ['id'])
        ->condition('id', $campaign_id)
        ->forUpdate()
        ->execute()->fetchField();
      $instances = $this->database->select('dc_campaign_maps', 'd')
        ->fields('d', ['dungeon_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('source_dungeon_id', $source['dungeon_id'])
        ->forUpdate()
        ->range(0, 2)->execute()->fetchCol();
      if (count($instances) > 1) {
        throw new \RuntimeException(sprintf('Campaign %d has multiple instances of district %s.', $campaign_id, $source['dungeon_id']));
      }
      if ($instances !== []) {
        return (string) $instances[0];
      }
      return (string) $this->instantiatePublishedDungeonIntoCampaign($campaign_id, $source)['runtime_dungeon_id'];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Instantiate a published canonical dungeon into an existing campaign.
   *
   * Runtime generation reconciliation uses this public D-2 path so generated
   * dungeons are first published as canonical versions, then projected into
   * campaign runtime tables without a separate runtime dungeon generator.
   *
   * @param array{kind:string,dungeon_id:string,version_id:string,module_release_id?:string,module_id?:string,module_version?:string,module_archive_sha256?:string} $source
   *   Published dungeon source selector.
   * @param array<string,mixed> $options
   *   Options: persist_dungeon (bool, default TRUE), persist_sparse_h3 (bool,
   *   default TRUE).
   *
   * @return array<string,mixed>
   *   Published source, runtime dungeon id, dungeon_data, rooms, connections.
   */
  /**
   * Projects a published dungeon, optionally using an exact snapshot pin.
   *
   * The exact_published_version option requires the publication-time connector
   * snapshot. Ordinary campaign sources continue to require the current version.
   */
  public function instantiatePublishedDungeonIntoCampaign(
    int $campaign_id,
    array $source,
    ?string $runtime_dungeon_id = NULL,
    array $options = []
  ): array {
    if ($campaign_id <= 0) {
      throw new \RuntimeException('campaign_source_invalid: campaign_id is required for published dungeon instantiation.');
    }

    if (isset($options['exact_published_version']) && !is_bool($options['exact_published_version'])) {
      throw new \InvalidArgumentException('campaign_source_exact_version_option_invalid');
    }
    $now = (int) ($this->time->getRequestTime() ?? time());
    $exact = ($options['exact_published_version'] ?? FALSE) === TRUE;
    $published = $exact
      ? $this->runtimeCanonicalContentResolver()->resolvePinnedPublishedDungeonSource($source)
      : $this->resolvePublishedDungeonSource($source);
    $connector_rows = $exact
      ? (new DungeonConnectorSnapshotStorage($this->database))->load(
        (string) $published['source']['dungeon_id'],
        (string) $published['source']['version_id']
      )
      : NULL;
    $runtime_dungeon_id = trim((string) ($runtime_dungeon_id ?? ''));
    if ($runtime_dungeon_id === '') {
      $runtime_dungeon_id = '';
    }
    if (($published['aggregate']['kind'] ?? 'dungeon') === 'district') {
      if ($this->publishedDistrictCopy === NULL) {
        throw new \RuntimeException('Published district copy service is required.');
      }
      $package = $this->publishedDistrictCopy->loadPublishedSource($published['source']);
      if (!is_array($package)) {
        throw new \RuntimeException('published_district_copy_package_missing');
      }
      $runtime_dungeon_id = $this->publishedDistrictCopy->runtimeDistrictId($package, $campaign_id);
      $transaction = $this->database->startTransaction('published_district_campaign_copy');
      try {
        $copy = $this->publishedDistrictCopy->copyIntoCampaign(
          $campaign_id,
          $runtime_dungeon_id,
          $package,
          $now,
        );
        $this->publishedDistrictCopy->materializeAdjacentDistrictCopies(
          $campaign_id,
          (string) $package['source_dungeon_id'],
        );
        unset($transaction);
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
      $row = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $runtime_dungeon_id)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      $dungeon_data = json_decode((string) $row, TRUE, 512, JSON_THROW_ON_ERROR);
      $room_context = [
        'district' => is_array($dungeon_data['district'] ?? NULL) ? $dungeon_data['district'] : [],
        'district_id' => (string) $copy['district_id'],
      ];
      return [
        'published' => $published,
        'runtime_dungeon_id' => $runtime_dungeon_id,
        'dungeon_data' => $dungeon_data,
        'district' => $room_context['district'],
        'district_id' => $room_context['district_id'],
        'connections' => [],
        'room_context' => $room_context,
      ];
    }

    $transaction = $this->database->startTransaction('published_dungeon_campaign_projection');
    try {
      if (($published['aggregate']['kind'] ?? 'dungeon') === 'district'
        && ($options['persist_dungeon'] ?? TRUE) !== FALSE) {
        $this->database->select('dc_campaigns', 'c')
          ->fields('c', ['id'])
          ->condition('id', $campaign_id)
          ->forUpdate()
          ->execute()->fetchField();
      }
      $room_context = $this->canonicalRoomProjection()->instantiatePublishedDungeonCampaignRooms($campaign_id, $published, $now);
      $connections = $this->seedPublishedDungeonCampaignConnectors($campaign_id, $runtime_dungeon_id, $published, $room_context, $connector_rows);
      $dungeon_data = $this->buildPublishedCampaignDungeonData($campaign_id, $runtime_dungeon_id, $published, $room_context['rooms'], $connections, $now);

      if (($options['persist_dungeon'] ?? TRUE) !== FALSE) {
        $this->persistPublishedCampaignDungeon($campaign_id, $runtime_dungeon_id, $published, $dungeon_data, $now);
      }
      if (($options['persist_sparse_h3'] ?? TRUE) !== FALSE) {
        $this->canonicalRoomProjection()->persistPublishedCampaignSparseH3Mappings($runtime_dungeon_id, $room_context['sparse_h3_rooms'], $now);
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return [
      'published' => $published,
      'runtime_dungeon_id' => $runtime_dungeon_id,
      'dungeon_data' => $dungeon_data,
      'rooms' => $room_context['rooms'],
      'rooms_by_placement_id' => $room_context['rooms_by_placement_id'],
      'connections' => $connections,
      'room_context' => $room_context,
    ];
  }

  /**
   * Instantiates one runtime-generated dungeon aggregate without publication.
   */
  public function instantiateGeneratedDungeonIntoCampaign(
    int $campaign_id,
    array $aggregate,
    ?string $runtime_dungeon_id = NULL,
    array $options = []
  ): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_generated_dungeon_campaign_invalid');
    }
    $runtime_dungeon_id = trim((string) ($runtime_dungeon_id ?? $this->uuid->generate()));
    $runtime_version_id = 'runtime-' . $this->uuid->generate();
    $entrances = array_values(array_filter(
      (array) ($aggregate['room_placements'] ?? []),
      static fn(array $placement): bool => !empty($placement['is_level_entrance'])
    ));
    if (count($entrances) !== 1) {
      throw new \UnexpectedValueException('campaign_generated_dungeon_entrance_invalid');
    }
    $room_versions = [];
    foreach ((array) ($aggregate['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        throw new \UnexpectedValueException('campaign_generated_dungeon_placement_invalid');
      }
      $placement_id = (string) ($placement['placement_id'] ?? '');
      $room_versions[$placement_id] = $this->runtimeCanonicalContentResolver()
        ->loadPublishedRoomVersionForPlacement($placement);
    }
    $aggregate['metadata'] = is_array($aggregate['metadata'] ?? NULL)
      ? $aggregate['metadata']
      : [];
    $aggregate['metadata']['runtime_generated'] = TRUE;
    $published = [
        'source' => [
          'dungeon_id' => (string) ($aggregate['dungeon_id'] ?? $runtime_dungeon_id),
          'version_id' => $runtime_version_id,
        ],
        'version_row' => [
          'version_id' => $runtime_version_id,
          'version' => 'runtime',
        ],
        'aggregate' => $aggregate,
        'entrance_placement' => $entrances[0],
        'room_versions_by_placement' => $room_versions,
    ];
    $now = $this->time->getRequestTime();
    $transaction = $this->database->startTransaction('generated_dungeon_campaign_projection');
    try {
      $room_context = $this->canonicalRoomProjection()->instantiatePublishedDungeonCampaignRooms($campaign_id, $published, $now);
      $dungeon_data = $this->buildPublishedCampaignDungeonData(
        $campaign_id,
        $runtime_dungeon_id,
        $published,
        $room_context['rooms'],
        [],
        $now
      );
      if (($options['persist_dungeon'] ?? TRUE) !== FALSE) {
        $this->persistPublishedCampaignDungeon($campaign_id, $runtime_dungeon_id, $published, $dungeon_data, $now);
      }
      if (($options['persist_sparse_h3'] ?? TRUE) !== FALSE) {
        $this->canonicalRoomProjection()->persistPublishedCampaignSparseH3Mappings(
          $runtime_dungeon_id,
          $room_context['sparse_h3_rooms'],
          $now
        );
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return [
      'runtime_dungeon_id' => $runtime_dungeon_id,
      'dungeon_data' => $dungeon_data,
      'rooms' => $room_context['rooms'],
      'rooms_by_placement_id' => $room_context['rooms_by_placement_id'],
      'connections' => [],
      'room_context' => $room_context,
    ];
  }

  /**
   * Record a campaign initialization step claim as the single-flight authority.
   */
  private function claimInitializationStep(
    int $campaign_id,
    string $operation_uuid,
    string $step_name,
    int $timestamp
  ): void {
    if ($campaign_id <= 0) {
      throw new \RuntimeException('Campaign initialization contract violation: campaign id is required for step claims.');
    }
    if (trim($operation_uuid) === '') {
      throw new \RuntimeException('Campaign initialization contract violation: operation uuid is required for step claims.');
    }
    $step_name = trim($step_name);
    if ($step_name === '') {
      throw new \RuntimeException('Campaign initialization contract violation: step name is required for step claims.');
    }

    $schema = $this->database->schema();
    if (!$schema->tableExists('dc_campaign_initialization_steps')) {
      throw new \RuntimeException('Campaign initialization contract violation: required table dc_campaign_initialization_steps is missing.');
    }

    try {
      $this->database->insert('dc_campaign_initialization_steps')
        ->fields([
          'campaign_id' => $campaign_id,
          'operation_uuid' => $operation_uuid,
          'step_name' => $step_name,
          'step_status' => 'in_progress',
          'details' => NULL,
          'created' => $timestamp,
          'updated' => $timestamp,
        ])
        ->execute();
    }
    catch (\Exception $e) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization hard-failed: duplicate or invalid initialization step claim for campaign %d step %s (%s).',
        $campaign_id,
        $step_name,
        $e->getMessage()
      ), 0, $e);
    }
  }

  /**
   * Mark a claimed campaign initialization step as completed.
   */
  private function completeInitializationStep(
    int $campaign_id,
    string $step_name,
    int $timestamp,
    array $details = []
  ): void {
    $step_name = trim($step_name);
    if ($campaign_id <= 0 || $step_name === '') {
      throw new \RuntimeException('Campaign initialization contract violation: completion requires campaign id and step name.');
    }

    $schema = $this->database->schema();
    if (!$schema->tableExists('dc_campaign_initialization_steps')) {
      throw new \RuntimeException('Campaign initialization contract violation: required table dc_campaign_initialization_steps is missing.');
    }

    $encoded_details = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded_details)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: failed to encode completion details for campaign %d step %s.',
        $campaign_id,
        $step_name
      ));
    }

    $updated = (int) $this->database->update('dc_campaign_initialization_steps')
      ->fields([
        'step_status' => 'completed',
        'details' => $encoded_details,
        'updated' => $timestamp,
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('step_name', $step_name)
      ->condition('step_status', 'in_progress')
      ->execute();

    if ($updated !== 1) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: completion update affected %d rows for campaign %d step %s.',
        $updated,
        $campaign_id,
        $step_name
      ));
    }
  }

  /**
   * Normalize the caller-selected campaign source.
   *
   * @return array{kind:string,theme?:string,dungeon_id?:string,version_id?:string,storyline_template_id?:string,module_release_id?:string,module_id?:string,module_version?:string,module_archive_sha256?:string}
   *   Validated source selector.
   */
  private function normalizeCampaignSource(?array $source, string $theme): array {
    if ($source === NULL || $source === []) {
      $source = ['kind' => 'theme', 'theme' => $theme];
    }

    $kind = strtolower(trim((string) ($source['kind'] ?? '')));
    if ($kind === 'forest_cave') {
      foreach (['world_id', 'district_h3', 'seed', 'population_rule'] as $field) {
        if (!is_string($source[$field] ?? NULL) || $source[$field] === '' || trim($source[$field]) !== $source[$field]) {
          throw new \InvalidArgumentException('forest_cave_source_invalid:' . $field);
        }
      }
      if (!is_int($source['party_level'] ?? NULL)) {
        throw new \InvalidArgumentException('forest_cave_source_invalid:party_level');
      }
      $vertical_rule = (string) ($source['vertical_rule'] ?? ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER);
      if (!in_array($vertical_rule, [
        ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER,
        ForestCaveDistrictQueue::VERTICAL_RULE_PAIRED_BELOW,
      ], TRUE)) {
        throw new \InvalidArgumentException('forest_cave_source_invalid:vertical_rule');
      }
      $normalized = [
        'kind' => 'forest_cave',
        'world_id' => $source['world_id'],
        'district_h3' => $source['district_h3'],
        'seed' => $source['seed'],
        'party_level' => $source['party_level'],
        'population_rule' => $source['population_rule'],
        'vertical_rule' => $vertical_rule,
      ];
      if (array_key_exists('storyline_template_id', $source)) {
        $template_id = trim((string) $source['storyline_template_id']);
        if ($template_id === '') {
          throw new \InvalidArgumentException('forest_cave_source_invalid:storyline_template_id');
        }
        $normalized['storyline_template_id'] = $template_id;
      }
      return $normalized;
    }
    if ($kind === 'theme') {
      $selected_theme = trim((string) ($source['theme'] ?? $theme));
      if ($selected_theme === '') {
        throw new \RuntimeException('campaign_source_invalid: theme source requires a theme.');
      }
      if ($selected_theme === 'classic_dungeon') {
        $dungeon_id = self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID;
        $version_id = $this->database->select('dungeoncrawler_content_dungeons', 'd')
          ->fields('d', ['published_version_id'])
          ->condition('dungeon_id', $dungeon_id)
          ->execute()
          ->fetchField();
        if (!is_string($version_id) || trim($version_id) === '') {
          throw new \RuntimeException(sprintf('campaign_source_invalid: starter district %s has no published version.', $dungeon_id));
        }
        return [
          'kind' => 'published_dungeon',
          'dungeon_id' => $dungeon_id,
          'version_id' => trim($version_id),
        ];
      }
      return ['kind' => 'theme', 'theme' => $selected_theme];
    }
    if ($kind === 'published_dungeon') {
      $dungeon_id = trim((string) ($source['dungeon_id'] ?? ''));
      if ($dungeon_id === '') {
        throw new \RuntimeException('campaign_source_invalid: published_dungeon source requires dungeon_id.');
      }
      $normalized = [
        'kind' => 'published_dungeon',
        'dungeon_id' => $dungeon_id,
      ];
      if (array_key_exists('version_id', $source)) {
        $version_id = trim((string) $source['version_id']);
        if ($version_id === '') {
          throw new \RuntimeException('campaign_source_invalid: published_dungeon version_id must not be empty.');
        }
        $normalized['version_id'] = $version_id;
      }
      if (array_key_exists('storyline_template_id', $source)) {
        $template_id = trim((string) $source['storyline_template_id']);
        if ($template_id === '') {
          throw new \RuntimeException('campaign_source_invalid: storyline_template_id must not be empty.');
        }
        $normalized['storyline_template_id'] = $template_id;
      }
      return $normalized;
    }
    if ($kind === 'module_release') {
      $release_id = trim((string) ($source['release_id'] ?? ''));
      if ($release_id === '') {
        throw new \RuntimeException('campaign_source_invalid: module_release source requires release_id.');
      }
      $resolved = $this->moduleConversionReleaseService()->resolveCampaignSource($release_id);
      return [
        'kind' => 'published_dungeon',
        'dungeon_id' => (string) $resolved['dungeon_id'],
        'version_id' => (string) $resolved['version_id'],
        'module_release_id' => (string) $resolved['release_id'],
        'module_id' => (string) $resolved['module_id'],
        'module_version' => (string) $resolved['module_version'],
        'module_archive_sha256' => (string) $resolved['archive_sha256'],
      ];
    }

    throw new \RuntimeException(sprintf('campaign_source_invalid: unsupported source kind "%s".', $kind !== '' ? $kind : 'missing'));
  }

  /**
   * Resolve and validate a published canonical dungeon source.
   *
   * @param array{kind:string,dungeon_id:string,version_id:string,module_release_id?:string,module_id?:string,module_version?:string,module_archive_sha256?:string} $source
   *   Published dungeon source selector.
   *
   * @return array<string,mixed>
   *   Resolved source context.
   */
  private function resolvePublishedDungeonSource(array $source): array {
    return $this->runtimeCanonicalContentResolver()->resolvePublishedDungeonSource($source);
  }

  /**
   * Validate a release-pinned quest against its canonical scene objectives.
   *
   * A generic published dungeon never implicitly acquires a module quest.
   * Every scene placement must have an actionable canonical objective.
   */
  private function resolvePublishedModuleQuest(array $published): ?array {
    $source = $published['source'] ?? [];
    if (trim((string) ($source['module_release_id'] ?? '')) === '') {
      return NULL;
    }

    $aggregate = $published['aggregate'] ?? [];
    $conversion = $aggregate['metadata']['module_conversion'] ?? NULL;
    if (!is_array($conversion) || ($conversion['execution_mode'] ?? NULL) !== 'original_scene_generation') {
      throw new \RuntimeException('campaign_source_module_quest_invalid: verified module release requires original scene metadata.');
    }
    if (!array_key_exists('quest_template_id', $conversion)) {
      if (array_key_exists('scene_objectives', $conversion)) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: scene objectives require a quest template reference.');
      }
      return NULL;
    }

    $template_id = $conversion['quest_template_id'];
    if (!is_string($template_id) || trim($template_id) === '' || array_key_exists('scene_objectives', $conversion)) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: use a nonempty canonical quest_template_id; scene objectives belong to the canonical template.');
    }
    $template_id = trim($template_id);
    $placements = [];
    foreach (($aggregate['room_placements'] ?? []) as $placement) {
      if (!is_array($placement) || !is_string($placement['placement_id'] ?? NULL) || trim($placement['placement_id']) === '') {
        throw new \RuntimeException('campaign_source_module_quest_invalid: room placement is malformed.');
      }
      $placements[$placement['placement_id']] = TRUE;
    }

    $templates = $this->database->select('dc_canonical_quests', 'q')
      ->fields('q', ['template_id', 'version', 'objectives_schema'])
      ->condition('template_id', $template_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($templates) !== 1 || !is_array($templates[0]) || ($templates[0]['template_id'] ?? NULL) !== $template_id) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: expected exactly one canonical quest template version.');
    }
    $template = $templates[0];
    if ($this->canonicalQuestTemplateService === NULL) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: canonical quest template authority is required.');
    }
    $canonical_ref = $this->canonicalQuestTemplateService->requireCanonicalQuestTemplateRef($template_id, (string) ($template['version'] ?? ''));
    if ($canonical_ref['template_id'] !== $template_id || $canonical_ref['version'] !== ($template['version'] ?? NULL)) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: canonical quest template binding changed.');
    }
    try {
      $phases = json_decode((string) ($template['objectives_schema'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: canonical quest objectives are invalid.', 0, $e);
    }
    if (!is_array($phases) || !array_is_list($phases) || $phases === []) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: canonical quest objectives are missing.');
    }
    $canonical = [];
    $actionable_placements = [];
    foreach ($phases as $phase) {
      if (!is_array($phase) || !is_array($phase['objectives'] ?? NULL) || $phase['objectives'] === []) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: canonical quest phase is malformed.');
      }
      $this->collectPublishedModuleQuestObjectives($phase['objectives'], $placements, $canonical, $actionable_placements);
    }
    if ($canonical === []) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: canonical quest has no scene objectives.');
    }
    if (array_diff_key($placements, $actionable_placements) !== []) {
      throw new \RuntimeException('campaign_source_module_quest_invalid: every pinned scene placement requires an actionable canonical objective destination.');
    }
    return ['template_id' => $template_id];
  }

  /**
   * Offer a verified module quest through the existing quest lifecycle.
   */
  private function seedPublishedModuleQuest(int $campaign_id, string $template_id, string $difficulty, string $entrance_room_id, string $runtime_dungeon_id): void {
    $this->storylineQuestLifecycleService->ensureOfferedQuestFromTemplate(
      $campaign_id,
      $template_id,
      fn(): array => $this->questGenerator->generateQuestFromTemplate(
        $template_id,
        $campaign_id,
        [
          'party_level' => 1,
          'difficulty' => match ($difficulty) {
            'hard' => 'severe',
            'extreme' => 'extreme',
            default => 'moderate',
          },
          'location' => $entrance_room_id,
          'dungeon_id' => $runtime_dungeon_id,
          'initial_status' => 'offered',
        ]
      )
    );
  }

  /**
   * Collect nested canonical objectives and their pinned destinations.
   */
  private function collectPublishedModuleQuestObjectives(array $objectives, array $placements, array &$canonical, array &$actionable_placements): void {
    foreach ($objectives as $objective) {
      if (!is_array($objective) || !is_string($objective['objective_id'] ?? NULL)) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: canonical objective is malformed.');
      }
      $id = trim($objective['objective_id']);
      if ($id === '' || isset($canonical[$id])) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: canonical objective id is not unique.');
      }
      $type = $objective['type'] ?? NULL;
      if (array_key_exists('location', $objective)
        && (!is_string($objective['location']) || !is_string($objective['location_id'] ?? NULL)
          || $objective['location'] !== $objective['location_id']
          || !isset($placements[$objective['location']]))) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: location must equal a pinned placement location_id.');
      }
      if (is_string($type) && in_array(strtolower(trim($type)), ['explore', 'travel'], TRUE)
        && (!array_key_exists('location', $objective) || !array_key_exists('location_id', $objective))) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: explore objectives require both location and location_id.');
      }
      $destinations = [];
      foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
        if (array_key_exists($field, $objective)) {
          $destination = $objective[$field];
          if (!is_string($destination) || !isset($placements[trim($destination)])) {
            throw new \RuntimeException('campaign_source_module_quest_invalid: canonical objective references an unpinned scene placement.');
          }
          if ($field === 'location_id' || $field === 'destination_id') {
            $destinations[] = trim($destination);
          }
        }
      }
      $composite = is_string($type) && in_array(strtolower(trim($type)), ['composite', 'group', 'objective'], TRUE);
      if ($destinations === [] && (!$composite || empty($objective['children']))) {
        throw new \RuntimeException('campaign_source_module_quest_invalid: canonical objective has no scene destination.');
      }
      $criteria = $objective['completion_criteria'] ?? NULL;
      if (is_string($type) && trim($type) !== ''
        && !$composite
        && is_array($criteria) && trim((string) ($criteria['kind'] ?? '')) !== ''
        && trim((string) ($criteria['metric'] ?? '')) !== ''
        && trim((string) ($objective['next_step'] ?? '')) !== '') {
        foreach ($destinations as $destination) {
          $actionable_placements[$destination] = TRUE;
        }
      }
      $canonical[$id] = TRUE;
      if (isset($objective['children'])) {
        if (!is_array($objective['children'])) {
          throw new \RuntimeException('campaign_source_module_quest_invalid: canonical objective children are malformed.');
        }
        $this->collectPublishedModuleQuestObjectives($objective['children'], $placements, $canonical, $actionable_placements);
      }
    }
  }

  /**
   * Build the launch profile for an authored dungeon campaign.
   */
  private function buildPublishedDungeonCampaignProfile(array $published, string $runtime_dungeon_id, array $start_location = []): array {
    $aggregate = $published['aggregate'];
    $entrance = $published['entrance_placement'];
    $entrance_room_id = (string) $entrance['placement_id'];
    $published_start_location = $this->resolvePublishedStartLocation($published, $start_location);
    return [
      'content_profile_id' => 'published-dungeon-v1',
      'starter_profile_id' => 'published-dungeon-v1',
      'starter_source_room_id' => (string) $entrance['room_id'],
      'starter_runtime_room_id' => $entrance_room_id,
      'starter_source_dungeon_id' => (string) $published['source']['dungeon_id'],
      'starter_dungeon_name' => (string) $aggregate['name'],
      'starter_dungeon_description' => (string) $aggregate['description'],
      'connected_room_source_id' => '',
      'starter_room_tags_default' => array_values(array_map('strval', (array) ($aggregate['metadata']['tags'] ?? []))),
      'starter_location_tags' => array_values(array_map('strval', (array) ($entrance['tags'] ?? []))),
      'published_dungeon_source' => [
        'dungeon_id' => (string) $published['source']['dungeon_id'],
        'module_release_id' => (string) ($published['source']['module_release_id'] ?? ''),
        'module_id' => (string) ($published['source']['module_id'] ?? ''),
        'module_version' => (string) ($published['source']['module_version'] ?? ''),
        'module_archive_sha256' => (string) ($published['source']['module_archive_sha256'] ?? ''),
      ] + (isset($published['source']['module_release_id']) ? [
        'version_id' => (string) $published['source']['version_id'],
        'version' => (string) ($published['version_row']['version'] ?? ''),
      ] : []),
      'narrative_hub_policy' => [
        'primary_room_id' => $entrance_room_id,
        'primary_contact_actor_id' => NULL,
        'quest_completion_room_id' => $entrance_room_id,
        'fallback_mode' => 'campaign_profile',
      ],
      'launch_policy' => [
        'default_active_dungeon_id' => $runtime_dungeon_id,
        'default_active_room_id' => $entrance_room_id,
        'runtime_fallback_mode' => 'campaign_profile_only',
      ] + ($published_start_location !== NULL ? ['start_location' => $published_start_location] : []),
    ];
  }

  /**
   * Resolve the published district start location tuple for a launch profile.
   *
   * @return array{world_id:string,level_id:int,district_id:string,tactical_hex_id:string}|null
   *   Start location tuple, or NULL for non-district sources without a configured start.
   */
  private function resolvePublishedStartLocation(array $published, array $start_location = []): ?array {
    $aggregate = is_array($published['aggregate'] ?? NULL) ? $published['aggregate'] : [];
    $metadata = is_array($aggregate['metadata'] ?? NULL) ? $aggregate['metadata'] : [];
    $is_district = strtolower(trim((string) ($aggregate['kind'] ?? ''))) === 'district';
    if ($start_location === []) {
      $start_location = is_array($metadata['district_start_location'] ?? NULL) ? $metadata['district_start_location'] : [];
    }
    if ($start_location === []) {
      if ($is_district) {
        throw new \RuntimeException('campaign_published_start_location_missing: published district has no metadata.district_start_location.');
      }
      return NULL;
    }
    $world_id = is_string($start_location['world_id'] ?? NULL) ? trim($start_location['world_id']) : '';
    $level_id = $start_location['level_id'] ?? NULL;
    $tactical_hex_id = strtolower(trim((string) ($start_location['tactical_hex_id'] ?? '')));
    $district_id = strtolower(trim((string) ($start_location['district_id'] ?? '')));
    if ($world_id === ''
      || !is_int($level_id)
      || !preg_match('/^[0-9a-f]{15}$/D', $tactical_hex_id)
      || H3SpatialHelper::h3CellResolution($tactical_hex_id) !== 14
      || $district_id === ''
      || H3SpatialHelper::h3CellParent($tactical_hex_id, 10) !== $district_id) {
      throw new \RuntimeException('campaign_published_start_location_invalid: published district start location is incomplete or inconsistent.');
    }
    return [
      'world_id' => $world_id,
      'level_id' => $level_id,
      'district_id' => $district_id,
      'tactical_hex_id' => $tactical_hex_id,
    ];
  }

  /**
   * Resolve the campaign/runtime theme for a published dungeon source.
   */
  private function resolvePublishedDungeonTheme(array $aggregate): string {
    $metadata_theme = trim((string) ($aggregate['metadata']['theme'] ?? ''));
    if ($metadata_theme !== '') {
      return $metadata_theme;
    }
    return 'authored';
  }

  private function runtimeCanonicalContentResolver(): RuntimeCanonicalContentResolver {
    if (!$this->runtimeCanonicalContentResolver) {
      throw new \RuntimeException('campaign_source_invalid: RuntimeCanonicalContentResolver is required for published canonical source resolution.');
    }
    return $this->runtimeCanonicalContentResolver;
  }

  private function canonicalRoomProjection(): CanonicalRoomProjectionService {
    if (!$this->canonicalRoomProjection) {
      throw new \RuntimeException('campaign_source_room_instantiation_invalid: CanonicalRoomProjectionService is required for published canonical projection.');
    }
    return $this->canonicalRoomProjection;
  }

  private function moduleConversionReleaseService(): ModuleConversionReleaseService {
    if (!$this->moduleConversionReleaseService) {
      throw new \RuntimeException('campaign_source_invalid: ModuleConversionReleaseService is required for module_release source resolution.');
    }
    return $this->moduleConversionReleaseService;
  }

  /**
   * Seed runtime campaign connectors from the published connector projection.
   */
  private function seedPublishedDungeonCampaignConnectors(int $campaign_id, string $runtime_dungeon_id, array $published, array $room_context, ?array $connector_rows = NULL): array {
    if (!$this->connectorDefinitionService) {
      throw new \RuntimeException('campaign_source_invalid: ConnectorDefinitionService is required for published_dungeon connector instantiation.');
    }
    $source_dungeon_id = (string) $published['source']['dungeon_id'];
    $rows = $connector_rows ?? $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('dungeon_id', $source_dungeon_id)
      ->isNull('to_dungeon_id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $connections = [];
    $district_rooms = [];
    if (($published['aggregate']['kind'] ?? 'dungeon') === 'district') {
      foreach ((array) $published['aggregate']['room_placements'] as $placement) {
        $district_rooms[(string) $placement['room_id']] = TRUE;
      }
    }
    foreach ($rows as $row) {
      if (isset($district_rooms[(string) ($row['from_room_id'] ?? '')], $district_rooms[(string) ($row['to_room_id'] ?? '')])) {
        // Rooms inside a district are one compiled surface; no internal links.
        continue;
      }
      $payload = $this->buildPublishedDungeonCampaignConnectorPayload(
        $runtime_dungeon_id,
        $row,
        $room_context['footprints'],
        $source_dungeon_id,
        (string) ($published['aggregate']['kind'] ?? 'dungeon'),
        H3SpatialHelper::districtOrigin($published['aggregate'])
      );
      $this->connectorDefinitionService->saveCampaignConnector($campaign_id, $payload);
      $connections[] = $this->buildPublishedDungeonPayloadConnection($payload, $row);
    }
    return $connections;
  }

  /**
   * Build a saveCampaignConnector payload with remapped placement room IDs.
   */
  private function buildPublishedDungeonCampaignConnectorPayload(string $runtime_dungeon_id, array $row, array $footprints, string $source_dungeon_id, string $kind, ?array $district_origin = NULL): array {
    foreach (['from_hex_q', 'from_hex_r', 'to_hex_q', 'to_hex_r'] as $field) {
      if (!is_numeric($row[$field] ?? NULL)) {
        throw new \RuntimeException(sprintf('campaign_source_connector_unresolvable: connection_id=%s missing %s.', (string) ($row['connection_id'] ?? 'unknown'), $field));
      }
    }

    $from_source_room_id = trim((string) ($row['from_room_id'] ?? ''));
    $to_source_room_id = trim((string) ($row['to_room_id'] ?? ''));
    $from_hex = ['q' => (int) $row['from_hex_q'], 'r' => (int) $row['from_hex_r']];
    $to_hex = ['q' => (int) $row['to_hex_q'], 'r' => (int) $row['to_hex_r']];
    $from_h3 = H3SpatialHelper::projectDungeonLevelCell($source_dungeon_id, $from_hex['q'], $from_hex['r'], $kind, $district_origin)['h3_index'];
    $to_h3 = H3SpatialHelper::projectDungeonLevelCell($source_dungeon_id, $to_hex['q'], $to_hex['r'], $kind, $district_origin)['h3_index'];
    $from_placement_id = $this->resolveConnectorEndpointPlacement($from_source_room_id, $from_hex, $footprints, (string) ($row['connection_id'] ?? 'unknown'), 'from');
    $to_placement_id = $this->resolveConnectorEndpointPlacement($to_source_room_id, $to_hex, $footprints, (string) ($row['connection_id'] ?? 'unknown'), 'to');

    $payload = [
      'connection_id' => (string) ($row['connection_id'] ?? ''),
      'dungeon_id' => $runtime_dungeon_id,
      'from_room_id' => $from_placement_id,
      'to_room_id' => $to_placement_id,
      'from_hex' => $from_hex,
      'to_hex' => $to_hex,
      'from_h3_index_res14' => $from_h3,
      'to_h3_index_res14' => $to_h3,
      'direction' => (string) ($row['direction'] ?? 'bidirectional'),
      'kind' => (string) ($row['kind'] ?? 'hallway'),
      'default_state' => (string) ($row['default_state'] ?? 'open'),
      'state' => (string) ($row['default_state'] ?? 'open'),
      'description' => isset($row['description']) ? (string) $row['description'] : '',
      'travel_cost' => max(0, (int) ($row['travel_cost'] ?? 0)),
      'is_discovered_default' => (int) ($row['is_discovered_default'] ?? 1),
    ];
    foreach (['trap_data', 'lock_data', 'requirements_data'] as $json_field) {
      $decoded = $this->decodeOptionalConnectorJsonField($row, $json_field);
      if ($decoded !== NULL) {
        $payload[$json_field] = $decoded;
      }
    }
    if ($payload['connection_id'] === '' || $payload['from_room_id'] === '' || $payload['to_room_id'] === '') {
      throw new \RuntimeException(sprintf('campaign_source_connector_unresolvable: connection_id=%s produced an incomplete remap.', (string) ($row['connection_id'] ?? 'unknown')));
    }
    return $payload;
  }

  /**
   * Resolve one connector endpoint by transformed room footprint containment.
   */
  private function resolveConnectorEndpointPlacement(string $source_room_id, array $level_hex, array $footprints, string $connection_id, string $endpoint): string {
    $source_room_id = trim($source_room_id);
    if ($source_room_id === '') {
      throw new \RuntimeException(sprintf('campaign_source_connector_unresolvable: connection_id=%s %s endpoint has no source room id.', $connection_id, $endpoint));
    }
    $key = RoomPlacementTransformer::hexKey($level_hex);
    $candidates = $footprints[$source_room_id][$key] ?? [];
    if (count($candidates) !== 1) {
      throw new \RuntimeException(sprintf(
        'campaign_source_connector_unresolvable: connection_id=%s %s endpoint room_id=%s level_hex=%s resolved %d placements.',
        $connection_id,
        $endpoint,
        $source_room_id,
        $key,
        count($candidates)
      ));
    }
    return (string) $candidates[0];
  }

  /**
   * Decode nullable connector JSON fields from canonical connector rows.
   */
  private function decodeOptionalConnectorJsonField(array $row, string $field): ?array {
    if (!array_key_exists($field, $row) || $row[$field] === NULL || $row[$field] === '') {
      return NULL;
    }
    try {
      $decoded = is_string($row[$field])
        ? json_decode($row[$field], TRUE, 512, JSON_THROW_ON_ERROR)
        : $row[$field];
    }
    catch (\JsonException $e) {
      throw new \RuntimeException(sprintf('campaign_source_connector_unresolvable: connector %s is invalid JSON.', $field), 0, $e);
    }
    if (!is_array($decoded)) {
      throw new \RuntimeException(sprintf('campaign_source_connector_unresolvable: connector %s is not JSON object/array data.', $field));
    }
    return $decoded;
  }

  /**
   * Build the runtime dungeon_data connection mirror.
   */
  private function buildPublishedDungeonPayloadConnection(array $payload, array $row): array {
    $state = (string) ($payload['state'] ?? $payload['default_state'] ?? 'open');
    return [
      'connection_id' => (string) $payload['connection_id'],
      'source_connection_id' => (string) ($row['connection_id'] ?? ''),
      'from_room' => (string) $payload['from_room_id'],
      'from_room_id' => (string) $payload['from_room_id'],
      'to_room' => (string) $payload['to_room_id'],
      'to_room_id' => (string) $payload['to_room_id'],
      'type' => (string) ($payload['kind'] ?? 'hallway'),
      'kind' => (string) ($payload['kind'] ?? 'hallway'),
      'state' => $state,
      'bidirectional' => strtolower((string) ($payload['direction'] ?? 'bidirectional')) !== 'one_way',
      'is_discovered' => !empty($payload['is_discovered_default']),
      'is_passable' => !in_array($state, ['locked', 'barred', 'collapsed', 'destroyed', 'trapped'], TRUE),
      'destination_type' => 'room',
      'destination_id' => (string) $payload['to_room_id'],
      'from_hex' => $payload['from_hex'],
      'to_hex' => $payload['to_hex'],
      'from_h3_index_res14' => (string) $payload['from_h3_index_res14'],
      'to_h3_index_res14' => (string) $payload['to_h3_index_res14'],
      'travel_cost' => (int) ($payload['travel_cost'] ?? 0),
      'description' => (string) ($payload['description'] ?? ''),
    ];
  }

  /**
   * Persist the campaign dungeon row for a published source.
   */
  private function resolveRuntimeRoomIdForSource(array $runtime_rooms, string $source_room_id): string {
    $source_room_id = trim($source_room_id);
    if ($source_room_id === '') {
      return '';
    }
    foreach ($runtime_rooms as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_source = trim((string) (
        $room['_campaign_source']['source_room_id']
        ?? $room['source_room_id']
        ?? $room['room_id']
        ?? ''
      ));
      if ($room_source === $source_room_id) {
        return trim((string) ($room['room_id'] ?? ''));
      }
    }
    return '';
  }

  private function instantiateCanonicalAdjacentDistricts(
    int $campaign_id,
    array $published,
    array $room_context,
    string $runtime_dungeon_id,
    int $now,
  ): void {
    $source_dungeon_id = trim((string) ($published['source']['dungeon_id'] ?? ''));
    if ($source_dungeon_id === '') {
      throw new \RuntimeException('Published district source dungeon is unavailable.');
    }
    $rows = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('dungeon_id', $source_dungeon_id)
      ->isNotNull('to_dungeon_id')
      ->condition('kind', 'stairs')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return;
    }
    $source_surface_id = '';
    foreach ((array) ($room_context['rooms'] ?? []) as $runtime_room) {
      if (!is_array($runtime_room)) {
        continue;
      }
      $source_surface_id = trim((string) ($runtime_room['room_id'] ?? ''));
      if ($source_surface_id !== '') {
        break;
      }
    }
    if ($source_surface_id === '') {
      throw new \RuntimeException(sprintf('Campaign %d source district %s has no runtime surface ID.', $campaign_id, $source_dungeon_id));
    }
    $runtime_district_map = [];
    foreach ($rows as $row) {
      $target_source_dungeon_id = trim((string) ($row['to_dungeon_id'] ?? ''));
      if ($target_source_dungeon_id === '') {
        throw new \RuntimeException(sprintf(
          'Published district %s stair connector %s has no target district.',
          $source_dungeon_id,
          (string) ($row['connection_id'] ?? 'unknown'),
        ));
      }
      $target_runtime_dungeon_id = $this->instantiateOrReusePublishedDistrictIntoCampaign(
        $campaign_id,
        [
          'kind' => 'published_dungeon',
          'dungeon_id' => $target_source_dungeon_id,
        ],
      );

      $target_map = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_id', 'dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $target_runtime_dungeon_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (!is_array($target_map)) {
        throw new \RuntimeException(sprintf(
          'Campaign %d adjacent district %s has no runtime map.',
          $campaign_id,
          $target_source_dungeon_id,
        ));
      }
      $target_payload = json_decode((string) ($target_map['dungeon_data'] ?? '{}'), TRUE);
      $target_surface_id = trim((string) (
        $target_payload['active_room_id']
        ?? $target_payload['current_room_id']
        ?? $target_runtime_dungeon_id
      ));
      $canonical_cells = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->fields('c')
        ->condition('dungeon_id', $target_source_dungeon_id)
        ->condition('h3_resolution', 14)
        ->condition('cell_role', 'room_hex')
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($canonical_cells as $canonical_cell) {
        $h3 = strtolower(trim((string) ($canonical_cell['h3_index'] ?? '')));
        if ($h3 === '') {
          continue;
        }
        $exists = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
          ->fields('c', ['id'])
          ->condition('dungeon_id', $target_runtime_dungeon_id)
          ->condition('room_id', $target_surface_id)
          ->condition('h3_index', $h3)
          ->range(0, 1)
          ->execute()
          ->fetchField();
        if ($exists !== FALSE) {
          continue;
        }
        $this->database->insert('dungeoncrawler_content_h3_room_cells')
          ->fields([
            'dungeon_id' => $target_runtime_dungeon_id,
            'room_id' => $target_surface_id,
            'cell_role' => 'room_hex',
            'h3_resolution' => 14,
            'h3_index' => $h3,
            'source_q' => (int) ($canonical_cell['source_q'] ?? 0),
            'source_r' => (int) ($canonical_cell['source_r'] ?? 0),
            'center_latitude' => $canonical_cell['center_latitude'] ?? NULL,
            'center_longitude' => $canonical_cell['center_longitude'] ?? NULL,
            'metadata' => (string) ($canonical_cell['metadata'] ?? ''),
            'created' => $now,
            'updated' => $now,
            'h3_chunk_res11' => $canonical_cell['h3_chunk_res11'] ?? NULL,
          ])
          ->execute();
      }

      $target_map = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_id', 'dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $target_runtime_dungeon_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (!is_array($target_map)) {
        throw new \RuntimeException(sprintf(
          'Campaign %d cannot map stair connector %s to runtime districts.',
          $campaign_id,
          (string) ($row['connection_id'] ?? 'unknown'),
        ));
      }
      $target_payload = json_decode((string) ($target_map['dungeon_data'] ?? '{}'), TRUE);
      $runtime_to_room_id = trim((string) (
        $target_payload['active_room_id']
        ?? $target_payload['current_room_id']
        ?? $target_map['dungeon_id']
      ));
      if ($this->connectorDefinitionService === NULL) {
        throw new \RuntimeException('campaign_source_invalid: ConnectorDefinitionService is required for adjacent district stair projection.');
      }
      $this->connectorDefinitionService->saveCampaignConnector($campaign_id, [
        'connection_id' => (string) ($row['connection_id'] ?? ''),
        'dungeon_id' => $runtime_dungeon_id,
        'to_dungeon_id' => $target_runtime_dungeon_id,
        'world_id' => (string) ($row['world_id'] ?? ''),
        'from_level_id' => (int) ($row['from_level_id'] ?? 0),
        'to_level_id' => (int) ($row['to_level_id'] ?? 0),
        'from_room_id' => $source_surface_id,
        'to_room_id' => $runtime_to_room_id,
        'from_hex' => [
          'q' => (int) ($row['from_hex_q'] ?? 0),
          'r' => (int) ($row['from_hex_r'] ?? 0),
        ],
        'to_hex' => [
          'q' => (int) ($row['to_hex_q'] ?? 0),
          'r' => (int) ($row['to_hex_r'] ?? 0),
        ],
        'from_h3_index_res14' => strtolower(trim((string) ($row['from_h3_index_res14'] ?? ''))),
        'to_h3_index_res14' => strtolower(trim((string) ($row['to_h3_index_res14'] ?? ''))),
        'direction' => (string) ($row['direction'] ?? 'bidirectional'),
        'kind' => (string) ($row['kind'] ?? 'stairs'),
        'default_state' => (string) ($row['default_state'] ?? $row['state'] ?? 'open'),
        'state' => (string) ($row['state'] ?? $row['default_state'] ?? 'open'),
        'travel_cost' => (int) ($row['travel_cost'] ?? 0),
        'trap_data' => is_array(json_decode((string) ($row['trap_data'] ?? 'null'), TRUE)) ? json_decode((string) $row['trap_data'], TRUE) : NULL,
        'lock_data' => is_array(json_decode((string) ($row['lock_data'] ?? 'null'), TRUE)) ? json_decode((string) $row['lock_data'], TRUE) : NULL,
        'requirements_data' => is_array(json_decode((string) ($row['requirements_data'] ?? 'null'), TRUE)) ? json_decode((string) $row['requirements_data'], TRUE) : NULL,
      ]);
    }
  }

  private function createPublishedCampaignDungeon(int $campaign_id, string $runtime_dungeon_id, array $published, array $rooms, array $connections, int $now): array {
    $dungeon_data = $this->buildPublishedCampaignDungeonData($campaign_id, $runtime_dungeon_id, $published, $rooms, $connections, $now);
    $this->persistPublishedCampaignDungeon($campaign_id, $runtime_dungeon_id, $published, $dungeon_data, $now);
    return $dungeon_data;
  }

  /**
   * Build the runtime dungeon_data payload for a published source.
   */
  private function buildPublishedCampaignDungeonData(int $campaign_id, string $runtime_dungeon_id, array $published, array $rooms, array $connections, int $now): array {
    $aggregate = $published['aggregate'];
    $district_surface_id = ($aggregate['kind'] ?? 'dungeon') === 'district'
      ? (string) $aggregate['metadata']['compiled_surface']['surface_id']
      : NULL;
    $entrance_room_id = $district_surface_id ?? (string) $published['entrance_placement']['placement_id'];
    $theme = $this->resolvePublishedDungeonTheme($aggregate);
    return [
      'schema_version' => '1.0.0',
      'source_schema_version' => (string) ($aggregate['schema_version'] ?? ''),
      'campaign_id' => $campaign_id,
      'dungeon_id' => $runtime_dungeon_id,
      'source_dungeon_id' => (string) $published['source']['dungeon_id'],
      'source_version_id' => (string) $published['source']['version_id'],
      'active_room_id' => $entrance_room_id,
      'current_room_id' => $entrance_room_id,
      'level_id' => $runtime_dungeon_id,
      'depth' => (int) ($aggregate['depth'] ?? 0),
      'theme' => $theme,
      'custom_theme' => $theme,
      'name' => (string) $aggregate['name'],
      'flavor_text' => (string) $aggregate['description'],
      'created_at' => gmdate('c', $now),
      'updated_at' => gmdate('c', $now),
      'is_persistent' => TRUE,
      'hex_map' => [
        'map_id' => $runtime_dungeon_id,
        'name' => (string) $aggregate['name'],
        'hex_size_ft' => 5,
        'orientation' => 'flat-top',
        'connections' => $connections,
        'regions' => array_values(array_map(static fn(array $region): array => [
          'region_id' => (string) ($region['region_id'] ?? ''),
          'name' => (string) ($region['name'] ?? ''),
          'description' => (string) ($region['description'] ?? ''),
          'room_ids' => $district_surface_id !== NULL ? [$district_surface_id] : array_values(array_map('strval', (array) ($region['placement_ids'] ?? []))),
          'ambient_hazard_level' => (int) ($region['ambient_hazard_level'] ?? 0),
          'environmental_effects' => (array) ($region['environmental_effects'] ?? []),
        ], (array) ($aggregate['regions'] ?? []))),
        'metadata' => [
          'created_at' => gmdate('c', $now),
          'generated_by' => 'published_dungeon',
          'source_dungeon_id' => (string) $published['source']['dungeon_id'],
          'source_version_id' => (string) $published['source']['version_id'],
          'source_version' => (string) ($published['version_row']['version'] ?? ''),
          'is_finalized' => TRUE,
          'total_rooms' => count($rooms),
          'explored_rooms' => 0,
          'exploration_percentage' => 0,
          'canonical_metadata' => is_array($aggregate['metadata'] ?? NULL) ? $aggregate['metadata'] : [],
        ],
      ],
      'rooms' => $rooms,
      'connections' => $connections,
    ];
  }

  /**
   * Persist the campaign dungeon row for a published source.
   */
  private function persistPublishedCampaignDungeon(int $campaign_id, string $runtime_dungeon_id, array $published, array $dungeon_data, int $now): void {
    $aggregate = $published['aggregate'];
    $theme = $this->resolvePublishedDungeonTheme($aggregate);
    $encoded = json_encode($dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
      throw new \RuntimeException(sprintf('campaign_source_room_instantiation_invalid: failed to encode campaign dungeon payload for %s.', $runtime_dungeon_id));
    }
    $this->database->insert('dc_campaign_maps')
      ->fields([
        'campaign_id' => $campaign_id,
        'dungeon_id' => $runtime_dungeon_id,
        'name' => (string) $aggregate['name'],
        'description' => (string) $aggregate['description'],
        'theme' => $theme,
        'dungeon_data' => $encoded,
        'source_dungeon_id' => (string) $published['source']['dungeon_id'],
        'source_version_id' => (string) $published['source']['version_id'],
        'world_id' => is_string($aggregate['metadata']['world_id'] ?? NULL)
          ? $aggregate['metadata']['world_id']
          : NULL,
        'level_id' => is_int($aggregate['metadata']['level_id'] ?? NULL)
          ? $aggregate['metadata']['level_id']
          : NULL,
        'map_context_id' => is_string($aggregate['metadata']['map_context_id'] ?? NULL)
          ? $aggregate['metadata']['map_context_id']
          : NULL,
        'created' => $now,
        'updated' => $now,
      ])
      ->execute();
  }

  /**
   * Create a campaign record.
   *
   * @param int $uid
   *   Campaign owner.
   * @param string $name
   *   Campaign name.
   * @param string $theme
   *   Theme key.
   * @param string $difficulty
   *   Difficulty key.
   * @param int $now
   *   Current timestamp.
   *
   * @return int
   *   Campaign ID on success.
   */
  private function createCampaign(
    int $uid,
    string $name,
    string $theme,
    string $difficulty,
    int $now,
    ?array $profile_override = NULL
  ): int {
    $profile = $profile_override ?? $this->resolveCampaignProfile($theme);
    $default_active_room_id = trim((string) ($profile['launch_policy']['default_active_room_id'] ?? ''));
    $payload = [
      'state' => [
        'schema_version' => '1.0.0',
        'created_by' => $uid,
        'started' => FALSE,
        'progress' => [],
        'created_at' => gmdate('c', $now),
        'updated_at' => gmdate('c', $now),
        'active' => [
          'dungeon_id' => '',
          'room_id' => $default_active_room_id,
          'character_id' => 0,
        ],
        CampaignClockService::STATE_KEY => $this->campaignClockService->createClockFromTimestamp($now),
      ],
      'profile' => $profile,
      'children' => [
        'dungeon_ids' => [],
        'actor_ids' => [],
      ],
      'authority' => [
        'graph_source' => 'campaign_tables',
        'delivery_snapshot_policy' => 'projection_only',
      ],
      'state_meta' => [
        'version' => 1,
        'updatedAt' => gmdate('c', $now),
      ],
      'init' => [
        'phase' => self::INIT_PHASE_STRUCTURAL_INITIALIZING,
        'owner' => 'CampaignInitializationService',
        'version' => 1,
        'updated_at' => gmdate('c', $now),
        'context' => [
          'operation' => self::INIT_STEP_BOOTSTRAP,
        ],
      ],
    ];

    $this->campaignClockService->syncLegacyGameTime($payload['state']);

    $campaign_id = (int) $this->database->insert('dc_campaigns')
      ->fields([
        'uuid' => $this->uuid->generate(),
        'uid' => $uid,
        'name' => $name,
        'status' => 'ready',
        'theme' => $theme,
        'difficulty' => $difficulty,
        'campaign_data' => json_encode($payload, JSON_PRETTY_PRINT),
        'created' => $now,
        'changed' => $now,
      ])
      ->execute();
    $this->campaignMembership->enrolCreator($campaign_id, $uid);
    $this->enrollCampaignInLatencyCanaryIfEnabled($campaign_id);
    return $campaign_id;
  }

  /**
   * Auto-enroll newly created campaigns in latency canary cohort when enabled.
   */
  private function enrollCampaignInLatencyCanaryIfEnabled(int $campaign_id): void {
    if ($campaign_id <= 0 || !$this->shouldAutoEnrollNewCampaignForLatencyCanary()) {
      return;
    }
    $config = $this->configFactory->getEditable('dungeoncrawler_content.settings');
    $raw = (string) $config->get('latency_toggle_canary_campaign_ids');
    $campaign_ids = [];
    foreach (preg_split('/[\s,]+/', $raw, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
      $id = (int) $candidate;
      if ($id > 0) {
        $campaign_ids[$id] = TRUE;
      }
    }
    if (isset($campaign_ids[$campaign_id])) {
      return;
    }
    $campaign_ids[$campaign_id] = TRUE;
    $ids = array_keys($campaign_ids);
    sort($ids);
    $config->set('latency_toggle_canary_campaign_ids', implode(',', $ids))->save();
    $this->logger->notice('Latency canary auto-enrolled newly created campaign {campaign_id}.', [
      'campaign_id' => $campaign_id,
    ]);
  }

  /**
   * Returns whether newly created campaigns should auto-join latency canary.
   */
  private function shouldAutoEnrollNewCampaignForLatencyCanary(): bool {
    $raw = strtolower(trim((string) getenv('DC_LATENCY_AUTO_ENROLL_NEW_CAMPAIGNS')));
    if (in_array($raw, ['1', 'true', 'yes', 'on'], TRUE)) {
      return TRUE;
    }
    if (in_array($raw, ['0', 'false', 'no', 'off'], TRUE)) {
      return FALSE;
    }
    return (bool) $this->configFactory
      ->get('dungeoncrawler_content.settings')
      ->get('latency_toggle_auto_enroll_new_campaigns');
  }

  /**
   * Resolve campaign-owned content/starter profile contract for a theme.
   *
   * @return array<string, mixed>
   *   Campaign profile payload.
   */
  private function resolveCampaignProfile(string $theme): array {
    $normalized_theme = strtolower(trim($theme));
    if ($normalized_theme === '') {
      $normalized_theme = 'classic_dungeon';
    }

    if ($normalized_theme === 'undead_crypt') {
      return [
        'content_profile_id' => 'starter-undead-crypt-v1',
        'starter_profile_id' => 'starter-undead-crypt-room-40x40-v1',
        'starter_source_room_id' => self::STARTER_UNDEAD_SOURCE_ROOM_ID,
        'starter_runtime_room_id' => self::STARTER_UNDEAD_RUNTIME_ROOM_ID,
        'starter_source_dungeon_id' => 'tpl_dungeon_undead_crypt_intro',
        'starter_dungeon_name' => 'Undead Crypt',
        'starter_dungeon_description' => 'A cold crypt starter space for movement and combat iteration.',
        'connected_room_source_id' => self::STARTER_CITY_STREETS_ROOM_ID,
        'starter_room_tags_default' => ['undead', 'crypt', 'stone', 'starting_area', 'combat_testbed'],
        'starter_location_tags' => ['crypt', 'starting_area'],
        'narrative_hub_policy' => [
          'primary_room_id' => self::STARTER_UNDEAD_RUNTIME_ROOM_ID,
          'primary_contact_actor_id' => NULL,
          'quest_completion_room_id' => self::STARTER_UNDEAD_RUNTIME_ROOM_ID,
          'fallback_mode' => 'campaign_profile',
        ],
        'launch_policy' => [
          'default_active_dungeon_id' => 'campaign_starter_dungeon_primary',
          'default_active_room_id' => self::STARTER_UNDEAD_RUNTIME_ROOM_ID,
          'runtime_fallback_mode' => 'campaign_profile_only',
        ],
      ];
    }

    return [
      'content_profile_id' => 'starter-city-tavern-v1',
      'starter_profile_id' => 'starter-tavern-room-v1',
      'starter_source_room_id' => self::STARTER_DEFAULT_SOURCE_ROOM_ID,
      'starter_runtime_room_id' => self::STARTER_DEFAULT_RUNTIME_ROOM_ID,
      'starter_source_dungeon_id' => self::STARTER_LIBRARY_CONNECTOR_DUNGEON_ID,
      'starter_dungeon_name' => self::STARTER_CITY_DUNGEON_NAME,
      'starter_dungeon_description' => self::STARTER_CITY_DUNGEON_DESCRIPTION,
      'connected_room_source_id' => self::STARTER_CITY_STREETS_ROOM_ID,
      'starter_room_tags_default' => ['indoor', 'tavern', 'safe', 'starting_area'],
      'starter_location_tags' => ['tavern', 'starting_area'],
      'narrative_hub_policy' => [
        'primary_room_id' => self::STARTER_DEFAULT_RUNTIME_ROOM_ID,
        'primary_contact_actor_id' => 'tavern_keeper',
        'quest_completion_room_id' => self::STARTER_DEFAULT_RUNTIME_ROOM_ID,
        'fallback_mode' => 'campaign_profile',
      ],
      'launch_policy' => [
        'default_active_dungeon_id' => 'campaign_starter_dungeon_primary',
        'default_active_room_id' => self::STARTER_DEFAULT_RUNTIME_ROOM_ID,
        'runtime_fallback_mode' => 'campaign_profile_only',
      ],
    ];
  }

  /**
   * Resolve starter blueprint used by initialization orchestration.
   *
   * @param array<string, mixed> $campaign_profile
   *   Campaign profile payload.
   *
   * @return array<string, mixed>
   *   Starter blueprint payload.
   */
  private function resolveStarterBlueprint(array $campaign_profile, string $theme): array {
    return [
      'theme' => strtolower(trim($theme)),
      'content_profile_id' => (string) ($campaign_profile['content_profile_id'] ?? ''),
      'starter_profile_id' => (string) ($campaign_profile['starter_profile_id'] ?? ''),
      'source_room_id' => (string) ($campaign_profile['starter_source_room_id'] ?? ''),
      'runtime_room_id' => (string) ($campaign_profile['starter_runtime_room_id'] ?? ''),
      'source_dungeon_id' => (string) ($campaign_profile['starter_source_dungeon_id'] ?? ''),
      'connected_room_source_id' => (string) ($campaign_profile['connected_room_source_id'] ?? ''),
      'dungeon_name' => (string) ($campaign_profile['starter_dungeon_name'] ?? ''),
      'dungeon_description' => (string) ($campaign_profile['starter_dungeon_description'] ?? ''),
      'room_tags_default' => is_array($campaign_profile['starter_room_tags_default'] ?? NULL) ? $campaign_profile['starter_room_tags_default'] : [],
      'location_tags' => is_array($campaign_profile['starter_location_tags'] ?? NULL) ? $campaign_profile['starter_location_tags'] : [],
    ];
  }

  /**
   * Enforce strict starter blueprint requirements (no implicit defaults).
   */
  private function assertStarterBlueprintContract(array $starter_blueprint): void {
    $required_fields = [
      'theme',
      'content_profile_id',
      'starter_profile_id',
      'source_room_id',
      'runtime_room_id',
      'source_dungeon_id',
      'dungeon_name',
      'dungeon_description',
    ];
    foreach ($required_fields as $field) {
      $value = trim((string) ($starter_blueprint[$field] ?? ''));
      if ($value === '') {
        throw new \RuntimeException(sprintf(
          'Starter blueprint contract violation: required field "%s" is missing or empty.',
          $field
        ));
      }
    }

    $room_tags = is_array($starter_blueprint['room_tags_default'] ?? NULL) ? $starter_blueprint['room_tags_default'] : [];
    if ($room_tags === []) {
      throw new \RuntimeException('Starter blueprint contract violation: room_tags_default must be a non-empty array.');
    }

    if (
      strtolower((string) $starter_blueprint['theme']) === 'undead_crypt'
      && trim((string) ($starter_blueprint['connected_room_source_id'] ?? '')) === ''
    ) {
      throw new \RuntimeException('Starter blueprint contract violation: connected_room_source_id is required for undead_crypt starter graph readiness.');
    }
  }

  /**
   * Persist campaign-level active pointers after starter bootstrap.
   */
  private function persistCampaignActiveState(
    int $campaign_id,
    string $dungeon_id,
    string $starter_room_id,
    int $timestamp,
    ?array $profile = NULL,
  ): void {
    $campaign = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['campaign_data'])
      ->condition('id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($campaign)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: campaign %d missing during active-state persistence.',
        $campaign_id
      ));
    }

    $campaign_data = json_decode((string) ($campaign['campaign_data'] ?? '{}'), TRUE);
    if (!is_array($campaign_data)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: campaign %d campaign_data is invalid JSON during active-state persistence.',
        $campaign_id
      ));
    }

    $campaign_data['state'] = is_array($campaign_data['state'] ?? NULL) ? $campaign_data['state'] : [];
    if ($profile !== NULL) {
      $campaign_data['profile'] = $profile;
    }
    $campaign_data['state']['active'] = [
      'dungeon_id' => trim($dungeon_id),
      'room_id' => trim($starter_room_id),
      'character_id' => 0,
    ];
    $campaign_data['state']['updated_at'] = gmdate('c', $timestamp);
    $campaign_data['children'] = is_array($campaign_data['children'] ?? NULL) ? $campaign_data['children'] : [];
    $campaign_data['children']['dungeon_ids'] = array_values(array_unique(array_filter(array_map(
      static fn($id): string => trim((string) $id),
      array_merge((array) ($campaign_data['children']['dungeon_ids'] ?? []), [trim($dungeon_id)])
    ))));

    $encoded = json_encode($campaign_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: failed to encode campaign_data for campaign %d active-state persistence.',
        $campaign_id
      ));
    }

    $updated = (int) $this->database->update('dc_campaigns')
      ->fields([
        'campaign_data' => $encoded,
        'changed' => $timestamp,
      ])
      ->condition('id', $campaign_id)
      ->execute();
    if ($updated !== 1) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: active-state persistence affected %d rows for campaign %d.',
        $updated,
        $campaign_id
      ));
    }
  }

  /**
   * Resolve a usable campaign name from user input or the local generator.
   */
  private function resolveCampaignName(string $name, string $theme, int $uid, int $now): string {
    $trimmed = trim($name);
    if ($trimmed !== '') {
      return $trimmed;
    }

    $seed = abs(crc32($uid . ':' . $theme . ':' . $now));
    return $this->campaignNameGenerator->generate($theme, $seed);
  }

  /**
   * Persist authoritative initialization phase metadata.
   */
  private function persistCampaignInitPhase(int $campaign_id, string $phase, array $context, int $timestamp): void {
    $campaign = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['id', 'campaign_data'])
      ->condition('id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($campaign)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: campaign %d missing during init phase persistence.',
        $campaign_id
      ));
    }

    $campaign_data = json_decode((string) ($campaign['campaign_data'] ?? '{}'), TRUE);
    if (!is_array($campaign_data)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: campaign %d campaign_data is not valid JSON.',
        $campaign_id
      ));
    }

    $campaign_data['init'] = is_array($campaign_data['init'] ?? NULL) ? $campaign_data['init'] : [];
    $campaign_data['init']['phase'] = $phase;
    $campaign_data['init']['owner'] = 'CampaignInitializationService';
    $campaign_data['init']['version'] = (int) ($campaign_data['init']['version'] ?? 0) + 1;
    $campaign_data['init']['updated_at'] = gmdate('c', $timestamp);
    $campaign_data['init']['context'] = array_replace(
      is_array($campaign_data['init']['context'] ?? NULL) ? $campaign_data['init']['context'] : [],
      $context
    );

    $encoded = json_encode($campaign_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: failed encoding campaign_data for campaign %d.',
        $campaign_id
      ));
    }

    $updated = (int) $this->database->update('dc_campaigns')
      ->fields([
        'campaign_data' => $encoded,
        'changed' => $timestamp,
      ])
      ->condition('id', $campaign_id)
      ->execute();
    if ($updated !== 1) {
      throw new \RuntimeException(sprintf(
        'Campaign initialization contract violation: init phase update affected %d rows for campaign %d.',
        $updated,
        $campaign_id
      ));
    }
  }

  /**
   * Create a starter dungeon for the campaign.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $theme
   *   Theme key.
   * @param int $now
   *   Current timestamp.
   *
   * @return string|FALSE
   *   Dungeon ID on success, FALSE on failure.
   */
  private function createStarterDungeon(
    int $campaign_id,
    string $theme,
    int $now,
    array $starter_room,
    array $starter_blueprint = []
  ): string|FALSE {
    $runtime_room_id = trim((string) ($starter_room['runtime_room_id'] ?? ''));
    $layout_data = is_array($starter_room['layout_data'] ?? NULL) ? $starter_room['layout_data'] : [];

    if ($runtime_room_id === '' || empty($layout_data['hexes']) || empty($starter_room['contents_data']['npcs'])) {
      $this->logger->error('Starter room asset is incomplete; refusing to synthesize a dungeon from partial data.');
      return FALSE;
    }

    $dungeon_id = $this->uuid->generate();
    $level_id = $this->uuid->generate();
    $room_name = (string) ($starter_room['name'] ?? 'The Gilded Tankard');
    $room_description = (string) ($starter_room['description'] ?? 'Starter tavern asset.');
    $dungeon_name = trim((string) ($starter_blueprint['dungeon_name'] ?? '')) ?: self::STARTER_CITY_DUNGEON_NAME;
    $dungeon_description = trim((string) ($starter_blueprint['dungeon_description'] ?? '')) ?: self::STARTER_CITY_DUNGEON_DESCRIPTION;
    $dungeon_theme = $theme !== '' ? $theme : 'starter_asset';
    $room_payload = [
      'room_id' => $runtime_room_id,
      'source_room_id' => (string) ($starter_room['room_id'] ?? $runtime_room_id),
      'name' => $room_name,
      'description' => $room_description,
      'hexes' => is_array($layout_data['hexes'] ?? NULL) ? $layout_data['hexes'] : [],
      'entry_points' => is_array($layout_data['entry_points'] ?? NULL) ? $layout_data['entry_points'] : [],
      'exit_points' => is_array($layout_data['exit_points'] ?? NULL) ? $layout_data['exit_points'] : [],
      'exits' => is_array($layout_data['exits'] ?? NULL) ? $layout_data['exits'] : [],
      'terrain' => is_array($layout_data['terrain'] ?? NULL) ? $layout_data['terrain'] : [],
      'lighting' => is_array($layout_data['lighting'] ?? NULL) ? $layout_data['lighting'] : [],
    ];
    $room_payload = $this->requireStarterRoomHexH3Indexes($dungeon_id, $room_payload);
    $connected_room_payload = NULL;
    $connected_room_id = trim((string) ($starter_blueprint['connected_room_source_id'] ?? ''));
    if ($connected_room_id !== '') {
      $starter_connected_room = $this->loadStarterConnectedRoomSeed($connected_room_id);
      if (!is_array($starter_connected_room)) {
        $this->logger->error('Configured connected starter room asset {room_id} is missing; refusing starter dungeon synthesis.', [
          'room_id' => $connected_room_id,
        ]);
        return FALSE;
      }
      $connected_layout_data = is_array($starter_connected_room['layout_data'] ?? NULL) ? $starter_connected_room['layout_data'] : [];
      if (empty($connected_layout_data['hexes'])) {
        throw new \RuntimeException(sprintf(
          'Connected starter room asset %s is incomplete; hexes are required.',
          $connected_room_id
        ));
      }
      $connected_room_payload = [
        'room_id' => (string) ($starter_connected_room['room_id'] ?? $connected_room_id),
        'source_room_id' => (string) ($starter_connected_room['source_room_id'] ?? $connected_room_id),
        'name' => (string) ($starter_connected_room['name'] ?? $connected_room_id),
        'description' => (string) ($starter_connected_room['description'] ?? ''),
        'hexes' => is_array($connected_layout_data['hexes'] ?? NULL) ? $connected_layout_data['hexes'] : [],
        'entry_points' => is_array($connected_layout_data['entry_points'] ?? NULL) ? $connected_layout_data['entry_points'] : [],
        'exit_points' => is_array($connected_layout_data['exit_points'] ?? NULL) ? $connected_layout_data['exit_points'] : [],
        'exits' => is_array($connected_layout_data['exits'] ?? NULL) ? $connected_layout_data['exits'] : [],
        'terrain' => is_array($connected_layout_data['terrain'] ?? NULL) ? $connected_layout_data['terrain'] : [],
        'lighting' => is_array($connected_layout_data['lighting'] ?? NULL) ? $connected_layout_data['lighting'] : [],
        'room_type' => (string) ($connected_layout_data['room_type'] ?? 'connected_room'),
      ];
      $connected_room_payload = $this->requireStarterRoomHexH3Indexes($dungeon_id, $connected_room_payload);
    }
    $region_room_ids = [$runtime_room_id];
    $connections = [];
    if (is_array($connected_room_payload)) {
      $connected_runtime_room_id = trim((string) ($connected_room_payload['room_id'] ?? ''));
      if ($connected_runtime_room_id !== '') {
        $region_room_ids[] = $connected_runtime_room_id;
      }
      $connections = $this->buildStarterCanonicalConnections(
        $runtime_room_id,
        $connected_runtime_room_id,
        (string) ($room_payload['source_room_id'] ?? $runtime_room_id),
        (string) ($connected_room_payload['source_room_id'] ?? $connected_runtime_room_id)
      );
    }

    $dungeon_data = [
      'schema_version' => '1.0.0',
      'active_room_id' => $runtime_room_id,
      'current_room_id' => $runtime_room_id,
      'level_id' => $level_id,
      'depth' => 1,
      'theme' => 'starter_asset',
      'custom_theme' => $dungeon_theme,
      'name' => $dungeon_name,
      'flavor_text' => $dungeon_description,
      'created_at' => gmdate('c', $now),
      'updated_at' => gmdate('c', $now),
      'is_persistent' => TRUE,
      'hex_map' => [
        'map_id' => $dungeon_id,
        'name' => $dungeon_name,
        'hex_size_ft' => 5,
        'orientation' => 'flat-top',
        'connections' => $connections,
        'regions' => [
          [
            'region_id' => 'starter-region',
            'name' => $dungeon_name,
            'description' => $dungeon_description,
            'room_ids' => $region_room_ids,
            'ambient_hazard_level' => 0,
          ],
        ],
        'metadata' => [
          'created_at' => gmdate('c', $now),
          'generated_by' => 'asset-library',
          'is_finalized' => TRUE,
          'total_rooms' => count($region_room_ids),
          'explored_rooms' => 0,
          'exploration_percentage' => 0,
        ],
      ],
      'rooms' => array_values(array_filter([$room_payload, $connected_room_payload], 'is_array')),
    ];

    $this->database->insert('dc_campaign_maps')
      ->fields([
        'campaign_id' => $campaign_id,
        'dungeon_id' => $dungeon_id,
        'name' => $dungeon_name,
        'description' => $dungeon_description,
        'theme' => $dungeon_theme,
        'dungeon_data' => json_encode($dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'source_dungeon_id' => trim((string) ($starter_blueprint['source_dungeon_id'] ?? '')),
        'created' => $now,
        'updated' => $now,
      ])
      ->execute();
    $this->persistStarterDungeonSparseH3Mappings($dungeon_id, $dungeon_data, $now);

    return $dungeon_id;
  }

  /**
   * Build starter payload connection rows from canonical connector authority.
   *
   * @return array<int, array<string, mixed>>
   *   Canonical starter connections for payload mirroring.
   */
  private function buildStarterCanonicalConnections(
    string $starter_room_id,
    string $connected_room_id = self::STARTER_CITY_STREETS_ROOM_ID,
    string $starter_source_room_id = '',
    string $connected_source_room_id = ''
  ): array {
    $starter_room_id = trim($starter_room_id);
    $connected_room_id = trim($connected_room_id);
    if ($starter_room_id === '') {
      throw new \RuntimeException('Starter dungeon contract violation: starter room id is required for canonical starter connections.');
    }
    if ($connected_room_id === '') {
      throw new \RuntimeException('Starter dungeon contract violation: connected room id is required for canonical starter connections.');
    }
    $starter_source_room_id = trim($starter_source_room_id) !== '' ? trim($starter_source_room_id) : $starter_room_id;
    $connected_source_room_id = trim($connected_source_room_id) !== '' ? trim($connected_source_room_id) : $connected_room_id;
    $canonical_match = $this->resolveCanonicalStarterConnectorForRuntimePair(
      $starter_room_id,
      $connected_room_id,
      $starter_source_room_id,
      $connected_source_room_id
    );
    return [[
      'connection_id' => (string) ($canonical_match['connection_id'] ?? ''),
      'from_room' => (string) ($canonical_match['from_room_id'] ?? $starter_room_id),
      'from_room_id' => (string) ($canonical_match['from_room_id'] ?? $starter_room_id),
      'to_room' => (string) ($canonical_match['to_room_id'] ?? $connected_room_id),
      'to_room_id' => (string) ($canonical_match['to_room_id'] ?? $connected_room_id),
      'from_source_room_id' => $starter_source_room_id,
      'to_source_room_id' => $connected_source_room_id,
      'canonical_from_room_id' => (string) ($canonical_match['canonical_from_room_id'] ?? $starter_source_room_id),
      'canonical_to_room_id' => (string) ($canonical_match['canonical_to_room_id'] ?? $connected_source_room_id),
      'type' => (string) ($canonical_match['kind'] ?? 'hallway'),
      'kind' => (string) ($canonical_match['kind'] ?? 'hallway'),
      'state' => (string) ($canonical_match['state'] ?? $canonical_match['default_state'] ?? 'open'),
      'bidirectional' => strtolower((string) ($canonical_match['direction'] ?? 'bidirectional')) !== 'one_way',
      'is_discovered' => !empty($canonical_match['is_discovered_default']) || !empty($canonical_match['is_discovered']),
      'is_passable' => strtolower((string) ($canonical_match['state'] ?? $canonical_match['default_state'] ?? 'open')) === 'open',
      'destination_type' => 'room',
      'destination_id' => (string) ($canonical_match['to_room_id'] ?? $connected_room_id),
      'from_hex' => is_array($canonical_match['from_hex'] ?? NULL) ? $canonical_match['from_hex'] : NULL,
      'to_hex' => is_array($canonical_match['to_hex'] ?? NULL) ? $canonical_match['to_hex'] : NULL,
      'from_h3_index_res14' => (string) ($canonical_match['from_h3_index_res14'] ?? ''),
      'to_h3_index_res14' => (string) ($canonical_match['to_h3_index_res14'] ?? ''),
    ]];
  }

  /**
   * Seed authoritative connector rows for starter navigation.
   *
   * Runtime transition validation is DB-authoritative via connector tables.
   * Starter campaigns must persist both:
   * - campaign-scoped connectors for the runtime dungeon id, and
   * - canonical starter-library connectors for asset-library-starter-room.
   */
  private function seedStarterConnectorAuthority(int $campaign_id, string $runtime_dungeon_id, string $starter_room_id): void {
    if ($campaign_id <= 0 || trim($runtime_dungeon_id) === '' || trim($starter_room_id) === '') {
      throw new \RuntimeException('Starter connector authority contract violation: campaign_id, runtime_dungeon_id, and starter_room_id are required.');
    }
    if (!$this->connectorDefinitionService) {
      throw new \RuntimeException('Starter connector authority contract violation: ConnectorDefinitionService is required.');
    }

    $dungeon_payload_row = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $dungeon_row_id = (int) ($dungeon_payload_row['id'] ?? 0);
    $dungeon_payload = (string) ($dungeon_payload_row['dungeon_data'] ?? '');
    $dungeon_data = json_decode($dungeon_payload, TRUE);
    if (!is_array($dungeon_data)) {
      throw new \RuntimeException(sprintf(
        'Starter connector authority contract violation: campaign %d dungeon %s payload is invalid JSON.',
        $campaign_id,
        $runtime_dungeon_id
      ));
    }

    $starter_connections = [];
    foreach ([
      $dungeon_data['hex_map']['connections'] ?? [],
      $dungeon_data['connections'] ?? [],
    ] as $connection_bucket) {
      foreach (array_values(array_filter(is_array($connection_bucket) ? $connection_bucket : [], 'is_array')) as $connection) {
        $from_room_id = trim((string) ($connection['from_room'] ?? $connection['from_room_id'] ?? ''));
        $to_room_id = trim((string) ($connection['to_room'] ?? $connection['to_room_id'] ?? ''));
        if ($from_room_id === '' || $to_room_id === '') {
          continue;
        }
        if (
          !(
            ($from_room_id === $starter_room_id && $to_room_id === self::STARTER_CITY_STREETS_ROOM_ID)
            || ($from_room_id === self::STARTER_CITY_STREETS_ROOM_ID && $to_room_id === $starter_room_id)
          )
        ) {
          continue;
        }
        $starter_connections[] = [
          'from_room_id' => $from_room_id,
          'to_room_id' => $to_room_id,
          'from_source_room_id' => trim((string) ($connection['from_source_room_id'] ?? $from_room_id)),
          'to_source_room_id' => trim((string) ($connection['to_source_room_id'] ?? $to_room_id)),
          'connection_id' => trim((string) ($connection['connection_id'] ?? '')),
        ];
      }
    }
    if ($starter_connections === []) {
      throw new \RuntimeException(sprintf(
        'Starter connector authority contract violation: campaign %d dungeon %s has no starter-room connector %s <-> %s in dungeon_data.',
        $campaign_id,
        $runtime_dungeon_id,
        $starter_room_id,
        self::STARTER_CITY_STREETS_ROOM_ID
      ));
    }

    foreach ($starter_connections as $starter_connection) {
      $from_room_id = (string) $starter_connection['from_room_id'];
      $to_room_id = (string) $starter_connection['to_room_id'];
      $from_source_room_id = trim((string) ($starter_connection['from_source_room_id'] ?? $from_room_id));
      $to_source_room_id = trim((string) ($starter_connection['to_source_room_id'] ?? $to_room_id));
      $canonical_match = $this->resolveCanonicalStarterConnectorForRuntimePair(
        $from_room_id,
        $to_room_id,
        $from_source_room_id,
        $to_source_room_id
      );

      $connection_id = (string) ($starter_connection['connection_id'] ?? '');
      if ($connection_id === '') {
        $connection_id = (string) ($canonical_match['connection_id'] ?? '');
      }
      if ($connection_id === '') {
        $connection_id = sprintf(
          '%s::%s::%s::%s',
          $runtime_dungeon_id,
          $from_room_id,
          $to_room_id,
          (string) ($canonical_match['kind'] ?? 'hallway')
        );
      }

      $connector_payload = [
        'connection_id' => $connection_id,
        'from_room_id' => $from_room_id,
        'to_room_id' => $to_room_id,
        'kind' => (string) ($canonical_match['kind'] ?? 'hallway'),
        'direction' => (string) ($canonical_match['direction'] ?? 'bidirectional'),
        'default_state' => (string) ($canonical_match['default_state'] ?? 'open'),
        'state' => (string) ($canonical_match['state'] ?? $canonical_match['default_state'] ?? 'open'),
        'travel_cost' => max(0, (int) ($canonical_match['travel_cost'] ?? 1)),
        'description' => (string) ($canonical_match['description'] ?? ''),
        'is_discovered_default' => !empty($canonical_match['is_discovered_default']) || !empty($canonical_match['is_discovered']) ? 1 : 0,
        'from_hex' => is_array($canonical_match['from_hex'] ?? NULL) ? $canonical_match['from_hex'] : NULL,
        'to_hex' => is_array($canonical_match['to_hex'] ?? NULL) ? $canonical_match['to_hex'] : NULL,
        'from_h3_index_res14' => (string) ($canonical_match['from_h3_index_res14'] ?? ''),
        'to_h3_index_res14' => (string) ($canonical_match['to_h3_index_res14'] ?? ''),
      ];
      if (!is_array($connector_payload['from_hex']) || !is_array($connector_payload['to_hex'])) {
        throw new \RuntimeException(sprintf(
          'Starter connector authority contract violation: endpoint hexes unresolved for %s -> %s in campaign %d dungeon %s.',
          $from_room_id,
          $to_room_id,
          $campaign_id,
          $runtime_dungeon_id
        ));
      }

      $starter_library_connector_payload = $connector_payload;
      unset($starter_library_connector_payload['connection_id']);
      $this->connectorDefinitionService->saveCanonicalConnector($starter_library_connector_payload + [
        'dungeon_id' => self::STARTER_LIBRARY_CONNECTOR_DUNGEON_ID,
      ]);

      $this->connectorDefinitionService->saveCampaignConnector($campaign_id, $connector_payload + [
        'dungeon_id' => $runtime_dungeon_id,
      ]);
    }

    // Template-instantiation contract: room instantiation must also instantiate
    // connector rows immediately in campaign authority. Expand the starter
    // streets neighborhood inside bootstrap so newly created campaigns have
    // room rows + connector rows in one transaction.
    $this->expandStarterCityNeighborhoodFromTemplateInstantiation(
      $campaign_id,
      $runtime_dungeon_id,
      $dungeon_row_id,
      $dungeon_data,
      $starter_room_id
    );
  }

  /**
   * Materialize starter city neighborhood room+connector authority at bootstrap.
   *
   * @param array<string, mixed> $dungeon_data
   *   Mutable runtime dungeon payload for starter campaign.
   */
  private function expandStarterCityNeighborhoodFromTemplateInstantiation(
    int $campaign_id,
    string $runtime_dungeon_id,
    int $dungeon_row_id,
    array &$dungeon_data,
    string $starter_room_id
  ): void {
    if ($campaign_id <= 0 || trim($runtime_dungeon_id) === '' || $dungeon_row_id <= 0) {
      throw new \RuntimeException('Template room+connector instantiation contract violation: campaign_id, runtime_dungeon_id, and dungeon row id are required.');
    }
    if (!$this->navigationRuntime) {
      throw new \RuntimeException('Template room+connector instantiation contract violation: NavigationRuntimeService is required.');
    }
    if (trim((string) ($dungeon_data['dungeon_id'] ?? '')) === '') {
      $dungeon_data['dungeon_id'] = $runtime_dungeon_id;
    }
    if (!isset($dungeon_data['hex_map']) || !is_array($dungeon_data['hex_map'])) {
      $dungeon_data['hex_map'] = [];
    }
    if (trim((string) ($dungeon_data['hex_map']['map_id'] ?? '')) === '') {
      $dungeon_data['hex_map']['map_id'] = $runtime_dungeon_id;
    }
    $rooms_before = count((array) ($dungeon_data['rooms'] ?? []));
    $connections_before = $this->countPayloadConnectionRows($dungeon_data);

    $this->navigationRuntime->expandCanonicalRoomNeighborhood(
      $campaign_id,
      $dungeon_data,
      self::STARTER_CITY_STREETS_ROOM_ID,
      1
    );

    $rooms_after = count((array) ($dungeon_data['rooms'] ?? []));
    $connections_after = $this->countPayloadConnectionRows($dungeon_data);
    if ($rooms_after < $rooms_before || $connections_after < $connections_before) {
      throw new \RuntimeException(sprintf(
        'Template room+connector instantiation contract violation: expansion regressed graph state for campaign %d dungeon %s (rooms %d→%d, connections %d→%d).',
        $campaign_id,
        $runtime_dungeon_id,
        $rooms_before,
        $rooms_after,
        $connections_before,
        $connections_after
      ));
    }
    if ($rooms_after === $rooms_before && $connections_after === $connections_before) {
      $this->logger->notice(
        'Starter neighborhood expansion was already satisfied for campaign {campaign_id} dungeon {dungeon_id} (rooms={rooms}, connections={connections}).',
        [
          'campaign_id' => $campaign_id,
          'dungeon_id' => $runtime_dungeon_id,
          'rooms' => $rooms_after,
          'connections' => $connections_after,
        ]
      );
    }

    $this->trimStarterBootstrapSnapshot($dungeon_data, $starter_room_id);

    $encoded = json_encode($dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === FALSE) {
      throw new \RuntimeException(sprintf(
        'Template room+connector instantiation contract violation: unable to encode expanded dungeon payload for campaign %d dungeon %s.',
        $campaign_id,
        $runtime_dungeon_id
      ));
    }
    $now = $this->time->getRequestTime();
    $this->database->update('dc_campaign_maps')
      ->fields([
        'dungeon_data' => $encoded,
        'updated' => $now,
      ])
      ->condition('id', $dungeon_row_id)
      ->execute();
  }

  /**
   * Trim starter bootstrap dungeon snapshot to starter scope.
   *
   * Campaign authority rows (dc_campaign_districts/dc_campaign_connections) remain
   * fully materialized. This only keeps the delivery snapshot lightweight so
   * initial hexmap loads don't hydrate the entire city payload at once.
   *
   * @param array<string,mixed> $dungeon_data
   *   Mutable runtime dungeon payload.
   */
  private function trimStarterBootstrapSnapshot(array &$dungeon_data, string $starter_room_id): void {
    $starter_room_id = trim($starter_room_id);
    if ($starter_room_id === '') {
      throw new \RuntimeException('Starter snapshot trim contract violation: starter_room_id is required.');
    }
    $keep_room_ids = [
      $starter_room_id => TRUE,
      self::STARTER_CITY_STREETS_ROOM_ID => TRUE,
    ];

    $filter_rooms = static function (array $rooms, array $keep): array {
      return array_values(array_filter($rooms, static function ($room) use ($keep): bool {
        if (!is_array($room)) {
          return FALSE;
        }
        $room_id = trim((string) ($room['room_id'] ?? $room['id'] ?? ''));
        return $room_id !== '' && isset($keep[$room_id]);
      }));
    };

    $filter_connections = static function (array $connections, array $keep): array {
      return array_values(array_filter($connections, static function ($connection) use ($keep): bool {
        if (!is_array($connection)) {
          return FALSE;
        }
        $from_room_id = trim((string) ($connection['from_room_id'] ?? $connection['from_room'] ?? ''));
        $to_room_id = trim((string) ($connection['to_room_id'] ?? $connection['to_room'] ?? ''));
        return $from_room_id !== '' && $to_room_id !== ''
          && isset($keep[$from_room_id]) && isset($keep[$to_room_id]);
      }));
    };

    $dungeon_data['rooms'] = $filter_rooms((array) ($dungeon_data['rooms'] ?? []), $keep_room_ids);

    if (!isset($dungeon_data['hex_map']) || !is_array($dungeon_data['hex_map'])) {
      $dungeon_data['hex_map'] = [];
    }
    $dungeon_data['hex_map']['rooms'] = $filter_rooms((array) ($dungeon_data['hex_map']['rooms'] ?? []), $keep_room_ids);
    $dungeon_data['hex_map']['connections'] = $filter_connections((array) ($dungeon_data['hex_map']['connections'] ?? []), $keep_room_ids);
    if (isset($dungeon_data['connections']) && is_array($dungeon_data['connections'])) {
      $dungeon_data['connections'] = $filter_connections((array) $dungeon_data['connections'], $keep_room_ids);
    }
    if (!isset($dungeon_data['hex_map']['metadata']) || !is_array($dungeon_data['hex_map']['metadata'])) {
      $dungeon_data['hex_map']['metadata'] = [];
    }
    $dungeon_data['hex_map']['metadata']['total_rooms'] = count($dungeon_data['hex_map']['rooms']);
  }

  /**
   * Count unique connection rows across runtime payload connection buckets.
   */
  private function countPayloadConnectionRows(array $dungeon_data): int {
    $seen = [];
    foreach ([
      $dungeon_data['hex_map']['connections'] ?? [],
      $dungeon_data['connections'] ?? [],
    ] as $connection_bucket) {
      foreach (array_values(array_filter(is_array($connection_bucket) ? $connection_bucket : [], 'is_array')) as $connection) {
        $connection_id = trim((string) ($connection['connection_id'] ?? ''));
        if ($connection_id !== '') {
          $seen['id:' . $connection_id] = TRUE;
          continue;
        }
        $from_room_id = trim((string) ($connection['from_room_id'] ?? $connection['from_room'] ?? ''));
        $to_room_id = trim((string) ($connection['to_room_id'] ?? $connection['to_room'] ?? ''));
        if ($from_room_id === '' || $to_room_id === '') {
          continue;
        }
        $seen['edge:' . $from_room_id . '>' . $to_room_id] = TRUE;
      }
    }
    return count($seen);
  }

  /**
   * Resolve the canonical starter connector payload for a room pair.
   */
  private function resolveCanonicalStarterConnector(string $from_room_id, string $to_room_id): array {
    if (!$this->connectorDefinitionService) {
      throw new \RuntimeException('Starter connector authority contract violation: ConnectorDefinitionService is required.');
    }

    $canonical_connectors = $this->connectorDefinitionService->loadCanonicalConnectorsForDungeon(self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID);
    if ($canonical_connectors === []) {
      throw new \RuntimeException(sprintf(
        'Starter connector authority contract violation: canonical connector table is empty for %s.',
        self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID
      ));
    }

    $canonical_match = $this->matchCanonicalStarterConnector($canonical_connectors, $from_room_id, $to_room_id);
    if ($canonical_match === NULL) {
      throw new \RuntimeException(sprintf(
        'Starter connector authority contract violation: canonical connector missing for %s <-> %s in %s.',
        $from_room_id,
        $to_room_id,
        self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID
      ));
    }

    return $canonical_match;
  }

  /**
   * Resolve canonical starter connector for runtime ids using source-id fallback.
   */
  private function resolveCanonicalStarterConnectorForRuntimePair(
    string $runtime_from_room_id,
    string $runtime_to_room_id,
    string $source_from_room_id,
    string $source_to_room_id
  ): array {
    if (!$this->connectorDefinitionService) {
      throw new \RuntimeException('Starter connector authority contract violation: ConnectorDefinitionService is required.');
    }

    $runtime_from_room_id = trim($runtime_from_room_id);
    $runtime_to_room_id = trim($runtime_to_room_id);
    $source_from_room_id = trim($source_from_room_id) !== '' ? trim($source_from_room_id) : $runtime_from_room_id;
    $source_to_room_id = trim($source_to_room_id) !== '' ? trim($source_to_room_id) : $runtime_to_room_id;
    $canonical_connectors = $this->connectorDefinitionService->loadCanonicalConnectorsForDungeon(self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID);
    if ($canonical_connectors === []) {
      throw new \RuntimeException(sprintf(
        'Starter connector authority contract violation: canonical connector table is empty for %s.',
        self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID
      ));
    }

    $canonical_match = $this->matchCanonicalStarterConnector($canonical_connectors, $runtime_from_room_id, $runtime_to_room_id);
    if (
      $canonical_match === NULL
      && !($source_from_room_id === $runtime_from_room_id && $source_to_room_id === $runtime_to_room_id)
    ) {
      $canonical_match = $this->matchCanonicalStarterConnector($canonical_connectors, $source_from_room_id, $source_to_room_id);
    }
    if ($canonical_match === NULL) {
      $canonical_from_room_id = $this->resolveStarterCanonicalRoomAlias(
        $source_from_room_id
      );
      $canonical_to_room_id = $this->resolveStarterCanonicalRoomAlias(
        $source_to_room_id
      );
      if (
        $canonical_from_room_id !== $source_from_room_id
        || $canonical_to_room_id !== $source_to_room_id
      ) {
        $canonical_match = $this->matchCanonicalStarterConnector(
          $canonical_connectors,
          $canonical_from_room_id,
          $canonical_to_room_id
        );
      }
    }
    if ($canonical_match === NULL) {
      throw new \RuntimeException(sprintf(
        'Starter connector authority contract violation: canonical connector missing for runtime %s <-> %s (source %s <-> %s) in %s.',
        $runtime_from_room_id,
        $runtime_to_room_id,
        $source_from_room_id,
        $source_to_room_id,
        self::STARTER_CANONICAL_CONNECTOR_DUNGEON_ID
      ));
    }

    $canonical_match['canonical_from_room_id'] = (string) ($canonical_match['from_room_id'] ?? $source_from_room_id);
    $canonical_match['canonical_to_room_id'] = (string) ($canonical_match['to_room_id'] ?? $source_to_room_id);
    $canonical_match['from_room_id'] = $runtime_from_room_id;
    $canonical_match['to_room_id'] = $runtime_to_room_id;
    return $canonical_match;
  }

  /**
   * Map authored starter-room aliases to the published topology identity.
   */
  private function resolveStarterCanonicalRoomAlias(string $room_id): string {
    return match (trim($room_id)) {
      self::STARTER_CITY_STREETS_ROOM_ID =>
        self::STARTER_CITY_STREETS_CANONICAL_ROOM_ID,
      default => trim($room_id),
    };
  }

  /**
   * Resolve canonical starter connector payload and normalize endpoint direction.
   */
  private function matchCanonicalStarterConnector(array $canonical_connectors, string $from_room_id, string $to_room_id): ?array {
    $from_room_id = trim($from_room_id);
    $to_room_id = trim($to_room_id);
    if ($from_room_id === '' || $to_room_id === '') {
      return NULL;
    }
    foreach ($canonical_connectors as $connector) {
      if (!is_array($connector)) {
        continue;
      }
      $canonical_from = trim((string) ($connector['from_room_id'] ?? ''));
      $canonical_to = trim((string) ($connector['to_room_id'] ?? ''));
      if ($canonical_from === $from_room_id && $canonical_to === $to_room_id) {
        return $connector;
      }
      if ($canonical_from === $to_room_id && $canonical_to === $from_room_id) {
        $swapped = $connector;
        $swapped['from_room_id'] = $from_room_id;
        $swapped['to_room_id'] = $to_room_id;
        $from_hex = is_array($connector['from_hex'] ?? NULL) ? $connector['from_hex'] : NULL;
        $to_hex = is_array($connector['to_hex'] ?? NULL) ? $connector['to_hex'] : NULL;
        $swapped['from_hex'] = $to_hex;
        $swapped['to_hex'] = $from_hex;
        return $swapped;
      }
    }

    return NULL;
  }

  /**
   * Require starter room payload hexes to include canonical Res14 H3 indexes.
   *
   * Starter template instantiation must copy fixed spatial data and never
   * compute H3 at runtime.
   *
   * @param array<string, mixed> $room
   *   Starter room payload with a hexes array.
   *
   * @return array<string, mixed>
   *   Room payload with normalized lowercase h3_index_res14/h3_index values.
   */
  private function requireStarterRoomHexH3Indexes(string $dungeon_id, array $room): array {
    $room_id = trim((string) ($room['room_id'] ?? ''));
    $hexes = is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [];
    if ($hexes === []) {
      throw new \RuntimeException(sprintf(
        'H3 fixed-data contract violation: starter dungeon %s room %s has no hexes.',
        $dungeon_id,
        $room_id !== '' ? $room_id : 'unknown'
      ));
    }

    $fixed_h3_by_coordinate = $this->starterRoomFixedH3ByCoordinate($room_id);
    foreach ($hexes as $hex_index => &$hex) {
      if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        throw new \RuntimeException(sprintf(
          'H3 fixed-data contract violation: starter dungeon %s room %s hex[%d] must include numeric q/r.',
          $dungeon_id,
          $room_id !== '' ? $room_id : 'unknown',
          $hex_index
        ));
      }
      $h3_index = trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''));
      if ($h3_index === '') {
        $coordinate_key = ((int) $hex['q']) . ':' . ((int) $hex['r']);
        $h3_index = trim((string) ($fixed_h3_by_coordinate[$coordinate_key] ?? ''));
      }
      if ($h3_index === '') {
        throw new \RuntimeException(sprintf(
          'H3 fixed-data contract violation: starter dungeon %s room %s hex[%d] is missing h3_index_res14/h3_index.',
          $dungeon_id,
          $room_id !== '' ? $room_id : 'unknown',
          $hex_index
        ));
      }
      $normalized_h3 = strtolower($h3_index);
      $hex['h3_index_res14'] = $normalized_h3;
      if (trim((string) ($hex['h3_index'] ?? '')) === '') {
        $hex['h3_index'] = $normalized_h3;
      }
      elseif (strtolower((string) $hex['h3_index']) !== $normalized_h3) {
        $hex['h3_index'] = $normalized_h3;
      }
    }
    unset($hex);

    $room['hexes'] = $hexes;
    return $room;
  }

  /**
   * Resolve fixed H3 indexes for a starter room by source q/r coordinate.
   *
   * @return array<string,string>
   *   Map key "{q}:{r}" => lowercase h3 index.
   */
  private function starterRoomFixedH3ByCoordinate(string $room_id): array {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return [];
    }
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_h3_room_cells')) {
      return [];
    }

    $rows = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['source_q', 'source_r', 'h3_index', 'updated'])
      ->condition('room_id', $room_id)
      ->condition('cell_role', 'room_hex')
      ->condition('h3_index', '', '<>')
      ->orderBy('updated', 'DESC')
      ->execute()
      ->fetchAll();

    $map = [];
    foreach ($rows as $row) {
      $key = ((int) ($row->source_q ?? 0)) . ':' . ((int) ($row->source_r ?? 0));
      if (isset($map[$key])) {
        continue;
      }
      $map[$key] = strtolower(trim((string) ($row->h3_index ?? '')));
    }
    return $map;
  }

  /**
   * Persist sparse H3 anchor/cell rows for starter dungeon payloads.
   */
  private function persistStarterDungeonSparseH3Mappings(string $dungeon_id, array $dungeon_data, int $timestamp): void {
    $schema = $this->database->schema();
    foreach (['dungeoncrawler_content_h3_room_anchors', 'dungeoncrawler_content_h3_room_cells'] as $table) {
      if (!$schema->tableExists($table)) {
        throw new \RuntimeException(sprintf('H3 system-of-record contract violation: required table %s is missing.', $table));
      }
    }

    $rooms = is_array($dungeon_data['rooms'] ?? NULL) ? $dungeon_data['rooms'] : [];
    if ($rooms === []) {
      throw new \RuntimeException(sprintf('H3 system-of-record contract violation: starter dungeon %s has no rooms for sparse mapping persistence.', $dungeon_id));
    }

    $this->database->delete('dungeoncrawler_content_h3_room_cells')
      ->condition('dungeon_id', $dungeon_id)
      ->execute();
    $this->database->delete('dungeoncrawler_content_h3_room_anchors')
      ->condition('dungeon_id', $dungeon_id)
      ->execute();

    foreach ($rooms as $room_index => $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($room_id === '') {
        throw new \RuntimeException(sprintf('H3 system-of-record contract violation: starter dungeon %s room[%d] is missing room_id.', $dungeon_id, $room_index));
      }

      $hexes = is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [];
      if ($hexes === []) {
        throw new \RuntimeException(sprintf('H3 system-of-record contract violation: starter dungeon %s room %s has no hexes for sparse mapping persistence.', $dungeon_id, $room_id));
      }

      $entry_coordinate = $this->resolveStarterRoomEntryCoordinate($room, $dungeon_id, $room_id);
      $entry_hex = $this->findStarterRoomHexByCoordinate($hexes, $entry_coordinate['q'], $entry_coordinate['r']);
      if (!is_array($entry_hex)) {
        $entry_hex = $hexes[0] ?? NULL;
      }
      if (!is_array($entry_hex)) {
        throw new \RuntimeException(sprintf(
          'H3 fixed-data contract violation: starter dungeon %s room %s cannot resolve anchor hex.',
          $dungeon_id,
          $room_id
        ));
      }
      $anchor_h3 = trim((string) ($entry_hex['h3_index_res14'] ?? $entry_hex['h3_index'] ?? ''));
      if ($anchor_h3 === '') {
        throw new \RuntimeException(sprintf(
          'H3 fixed-data contract violation: starter dungeon %s room %s anchor hex is missing h3_index_res14/h3_index.',
          $dungeon_id,
          $room_id
        ));
      }
      $entry_latlng = [
        'latitude' => is_numeric($entry_hex['lat'] ?? NULL) ? (float) $entry_hex['lat'] : NULL,
        'longitude' => is_numeric($entry_hex['lng'] ?? NULL) ? (float) $entry_hex['lng'] : NULL,
      ];

      $anchor_metadata = [
        'status' => 'h3_index_assigned',
        'h3_index_source' => 'libh3',
        'normalization' => 'global_non_overlapping_axial',
        'normalization_version' => 'starter-runtime-persist-v1',
        'global_offset_q' => 0,
        'global_offset_r' => 0,
        'room_entrance_global_q' => $entry_coordinate['q'],
        'room_entrance_global_r' => $entry_coordinate['r'],
        'source' => 'campaign_initialization_starter_room',
      ];

      $this->database->insert('dungeoncrawler_content_h3_room_anchors')
        ->fields([
          'dungeon_id' => $dungeon_id,
          'room_id' => $room_id,
          'h3_resolution' => self::H3_ACTIVE_RESOLUTION,
          'h3_index' => strtolower($anchor_h3),
          'center_latitude' => $entry_latlng['latitude'],
          'center_longitude' => $entry_latlng['longitude'],
          'reference_q' => $entry_coordinate['q'],
          'reference_r' => $entry_coordinate['r'],
          'hex_size_meters' => H3SpatialHelper::H3_HEX_SIZE_METERS,
          'metadata' => json_encode($anchor_metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          'created' => $timestamp,
          'updated' => $timestamp,
        ])
        ->execute();

      $seen_coordinate_keys = [];
      foreach ($hexes as $hex_index => $hex) {
        if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
          throw new \RuntimeException(sprintf('H3 system-of-record contract violation: starter dungeon %s room %s hex[%d] must include numeric q/r.', $dungeon_id, $room_id, $hex_index));
        }
        $q = (int) $hex['q'];
        $r = (int) $hex['r'];
        $coordinate_key = $q . ':' . $r;
        if (isset($seen_coordinate_keys[$coordinate_key])) {
          throw new \RuntimeException(sprintf(
            'H3 system-of-record contract violation: starter dungeon %s room %s repeats source coordinate %s at hex[%d] and hex[%d].',
            $dungeon_id,
            $room_id,
            $coordinate_key,
            $seen_coordinate_keys[$coordinate_key],
            $hex_index
          ));
        }
        $seen_coordinate_keys[$coordinate_key] = $hex_index;
        $cell_h3 = trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''));
        if ($cell_h3 === '') {
          throw new \RuntimeException(sprintf(
            'H3 fixed-data contract violation: starter dungeon %s room %s hex[%d] is missing h3_index_res14/h3_index.',
            $dungeon_id,
            $room_id,
            $hex_index
          ));
        }
        $cell_latlng = [
          'latitude' => is_numeric($hex['lat'] ?? NULL) ? (float) $hex['lat'] : NULL,
          'longitude' => is_numeric($hex['lng'] ?? NULL) ? (float) $hex['lng'] : NULL,
        ];

        $cell_metadata = [
          'status' => 'h3_index_assigned',
          'h3_index_source' => 'libh3',
          'normalization' => 'global_non_overlapping_axial',
          'normalization_version' => 'starter-runtime-persist-v1',
          'global_offset_q' => 0,
          'global_offset_r' => 0,
          'local_source_q' => $q,
          'local_source_r' => $r,
          'global_source_q' => $q,
          'global_source_r' => $r,
          'room_entrance_global_q' => $entry_coordinate['q'],
          'room_entrance_global_r' => $entry_coordinate['r'],
          'source' => 'campaign_initialization_starter_room',
        ];

        $this->database->insert('dungeoncrawler_content_h3_room_cells')
          ->fields([
            'dungeon_id' => $dungeon_id,
            'room_id' => $room_id,
            'cell_role' => 'room_hex',
            'h3_resolution' => self::H3_ACTIVE_RESOLUTION,
            'h3_index' => strtolower($cell_h3),
            'source_q' => $q,
            'source_r' => $r,
            'center_latitude' => $cell_latlng['latitude'],
            'center_longitude' => $cell_latlng['longitude'],
            'metadata' => json_encode($cell_metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created' => $timestamp,
            'updated' => $timestamp,
          ])
          ->execute();
      }
    }
  }

  /**
   * Canonical contract for required undead-crypt starter NPC anchors.
   *
   * @return array<string, array{q:int,r:int}>
   *   Required npc content_id => anchor position.
   */
  private function undeadCryptStarterNpcContracts(): array {
    return [
      'skeleton_guard_alpha' => ['q' => 3, 'r' => 2],
      'skeleton_guard_beta' => ['q' => 2, 'r' => 3],
    ];
  }

  /**
   * Resolve the entry coordinate for a starter room.
   *
   * @return array{q:int, r:int}
   *   Entry q/r coordinate.
   */
  private function resolveStarterRoomEntryCoordinate(array $room, string $dungeon_id, string $room_id): array {
    $entry_points = is_array($room['entry_points'] ?? NULL) ? $room['entry_points'] : [];
    if ($entry_points !== []) {
      $entry_point = $entry_points[0] ?? NULL;
      if (is_array($entry_point) && is_numeric($entry_point['q'] ?? NULL) && is_numeric($entry_point['r'] ?? NULL)) {
        return [
          'q' => (int) $entry_point['q'],
          'r' => (int) $entry_point['r'],
        ];
      }
    }

    $hexes = is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [];
    $first_hex = $hexes[0] ?? NULL;
    if (is_array($first_hex) && is_numeric($first_hex['q'] ?? NULL) && is_numeric($first_hex['r'] ?? NULL)) {
      return [
        'q' => (int) $first_hex['q'],
        'r' => (int) $first_hex['r'],
      ];
    }

    throw new \RuntimeException(sprintf('H3 system-of-record contract violation: starter dungeon %s room %s has no numeric entry_points[0] or hexes[0] coordinate.', $dungeon_id, $room_id));
  }

  /**
   * Find one starter-room hex by source q/r coordinate.
   *
   * @param array<int, mixed> $hexes
   *   Room hex payloads.
   *
   * @return array<string, mixed>|null
   *   Matching hex payload.
   */
  private function findStarterRoomHexByCoordinate(array $hexes, int $q, int $r): ?array {
    foreach ($hexes as $hex) {
      if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        continue;
      }
      if ((int) $hex['q'] === $q && (int) $hex['r'] === $r) {
        return $hex;
      }
    }

    return NULL;
  }

  /**
   * Load the canonical starter-room asset used for new campaigns.
   *
   * Runtime surfaces (chat, hexmap, room view) use the authored runtime room id
   * from the dungeon seed when available, while `source_room_id` retains the
   * canonical asset-library slug (for example `tavern_entrance`).
   *
   * @return array|null
   *   Starter room data, or NULL if unavailable.
   */
  private function loadStarterRoomSeed(array $starter_blueprint = []): ?array {
    $source_room_id = trim((string) ($starter_blueprint['source_room_id'] ?? ''));
    if ($source_room_id === '') {
      $this->logger->error('Starter room asset contract violation: starter_blueprint.source_room_id is required.');
      return NULL;
    }
    $runtime_room_id = trim((string) ($starter_blueprint['runtime_room_id'] ?? ''));
    $default_room_tags = is_array($starter_blueprint['room_tags_default'] ?? NULL) ? $starter_blueprint['room_tags_default'] : [];
    $query = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'name', 'description', 'environment_tags', 'layout_data', 'contents_data', 'source_room_id']);
    $or = $query->orConditionGroup()
      ->condition('room_id', $source_room_id)
      ->condition('source_room_id', $source_room_id);
    if ($runtime_room_id !== '') {
      $or->condition('room_id', $runtime_room_id)
        ->condition('source_room_id', $runtime_room_id);
    }

    $record = $query
      ->condition($or)
      ->orderBy('updated', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!is_array($record)) {
      $this->logger->error('Starter room asset {room_id} not found in dungeoncrawler_content_rooms; campaign bootstrap aborted.', [
        'room_id' => $source_room_id,
      ]);
      return NULL;
    }

    $room_id = trim((string) ($record['source_room_id'] ?? ''));
    $resolved_runtime_room_id = $runtime_room_id !== '' ? $runtime_room_id : trim((string) ($record['room_id'] ?? ''));
    if ($room_id === '') {
      $room_id = trim((string) ($record['room_id'] ?? ''));
    }
    if ($room_id === '' || $resolved_runtime_room_id === '') {
      $this->logger->error('Starter room asset record is missing canonical room identifiers.');
      return NULL;
    }
    $layout_data = $this->decodeJsonArray($record['layout_data'] ?? NULL);
    $contents_data = $this->decodeJsonArray($record['contents_data'] ?? NULL);
    if ($this->isUndeadCryptStarterBlueprint($starter_blueprint) && !$this->starterRoomSeedHasRequiredBootstrapShape($layout_data, $contents_data)) {
      throw new \RuntimeException(sprintf(
        'Undead crypt starter room asset %s is structurally incomplete for campaign bootstrap.',
        $room_id
      ));
    }
    if ($this->isUndeadCryptStarterBlueprint($starter_blueprint)) {
      $this->assertUndeadCryptStarterSeedContract(
        $room_id,
        $resolved_runtime_room_id,
        $layout_data,
        $contents_data
      );
    }
    $this->assertRoomQuestTemplateReferencesExist($room_id, $contents_data);

    return [
      'room_id' => $room_id,
      'runtime_room_id' => $resolved_runtime_room_id,
      'name' => (string) ($record['name'] ?? 'The Gilded Tankard'),
      'description' => (string) ($record['description'] ?? ''),
      'environment_tags' => $this->decodeJsonArray($record['environment_tags'] ?? NULL) ?: $default_room_tags,
      'layout_data' => $layout_data,
      'contents_data' => $contents_data,
      'starter_default_source_room_id' => $source_room_id,
    ];
  }

  /**
   * Determine if the starter blueprint targets undead-crypt bootstrap.
   */
  private function isUndeadCryptStarterBlueprint(array $starter_blueprint): bool {
    $theme = strtolower(trim((string) ($starter_blueprint['theme'] ?? '')));
    $source_room_id = trim((string) ($starter_blueprint['source_room_id'] ?? ''));
    $runtime_room_id = trim((string) ($starter_blueprint['runtime_room_id'] ?? ''));

    return $theme === 'undead_crypt'
      || $source_room_id === self::STARTER_UNDEAD_SOURCE_ROOM_ID
      || $runtime_room_id === self::STARTER_UNDEAD_RUNTIME_ROOM_ID;
  }

  /**
   * Validate starter room seed includes bootstrap-required layout/content.
   */
  private function starterRoomSeedHasRequiredBootstrapShape(array $layout_data, array $contents_data): bool {
    $hexes = is_array($layout_data['hexes'] ?? NULL) ? $layout_data['hexes'] : [];
    $npcs = is_array($contents_data['npcs'] ?? NULL) ? $contents_data['npcs'] : [];

    return $hexes !== [] && $npcs !== [];
  }

  /**
   * Validate undead-crypt starter seed contract for canonical bootstrap.
   */
  private function assertUndeadCryptStarterSeedContract(
    string $source_room_id,
    string $runtime_room_id,
    array $layout_data,
    array $contents_data
  ): void {
    if ($source_room_id !== self::STARTER_UNDEAD_SOURCE_ROOM_ID) {
      throw new \RuntimeException(sprintf(
        'Undead crypt starter contract violation: source_room_id must be %s, got %s.',
        self::STARTER_UNDEAD_SOURCE_ROOM_ID,
        $source_room_id
      ));
    }
    if ($runtime_room_id !== self::STARTER_UNDEAD_RUNTIME_ROOM_ID) {
      throw new \RuntimeException(sprintf(
        'Undead crypt starter contract violation: runtime_room_id must be %s, got %s.',
        self::STARTER_UNDEAD_RUNTIME_ROOM_ID,
        $runtime_room_id
      ));
    }

    [$layout_width, $layout_height] = $this->starterLayoutDimensions($layout_data);
    if ($layout_width !== 8 || $layout_height !== 8) {
      throw new \RuntimeException('Undead crypt starter contract violation: layout dimensions must be 8x8 (40x40 feet).');
    }

    $entry_points = is_array($layout_data['entry_points'] ?? NULL) ? $layout_data['entry_points'] : [];
    $has_west_entry = FALSE;
    foreach ($entry_points as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $entry_side = strtolower(trim((string) ($entry['side'] ?? $entry['edge'] ?? '')));
      $is_west_entry = $entry_side === 'west' || $entry_side === '2';
      if (
        (int) ($entry['q'] ?? 999) === -4
        && (int) ($entry['r'] ?? 999) === 0
        && $is_west_entry
      ) {
        $has_west_entry = TRUE;
        break;
      }
    }
    if (!$has_west_entry) {
      throw new \RuntimeException('Undead crypt starter contract violation: west entry point (-4,0) is required.');
    }

    $hexes = is_array($layout_data['hexes'] ?? NULL) ? $layout_data['hexes'] : [];
    if (count($hexes) < 64) {
      throw new \RuntimeException(sprintf(
        'Undead crypt starter contract violation: expected at least 64 room hexes, got %d.',
        count($hexes)
      ));
    }

    $npcs = is_array($contents_data['npcs'] ?? NULL) ? $contents_data['npcs'] : [];
    $required_npcs = $this->undeadCryptStarterNpcContracts();
    foreach ($required_npcs as $content_id => $position) {
      $matched = NULL;
      foreach ($npcs as $npc) {
        if (!is_array($npc)) {
          continue;
        }
        if (trim((string) ($npc['content_id'] ?? '')) === $content_id) {
          $matched = $npc;
          break;
        }
      }

      if (!is_array($matched)) {
        throw new \RuntimeException(sprintf(
          'Undead crypt starter contract violation: required NPC %s is missing from contents_data.npcs.',
          $content_id
        ));
      }
      if (
        (int) ($matched['position']['q'] ?? 999) !== (int) $position['q']
        || (int) ($matched['position']['r'] ?? 999) !== (int) $position['r']
      ) {
        throw new \RuntimeException(sprintf(
          'Undead crypt starter contract violation: NPC %s must spawn at (%d,%d).',
          $content_id,
          (int) $position['q'],
          (int) $position['r']
        ));
      }
    }
  }

  /**
   * Resolve starter layout dimensions from explicit metadata or hex bounds.
   *
   * @return array{0:int,1:int}
   *   Width/height dimensions.
   */
  private function starterLayoutDimensions(array $layout_data): array {
    $width = (int) ($layout_data['width'] ?? 0);
    $height = (int) ($layout_data['height'] ?? 0);
    if ($width > 0 && $height > 0) {
      return [$width, $height];
    }

    $hexes = is_array($layout_data['hexes'] ?? NULL) ? $layout_data['hexes'] : [];
    $min_q = NULL;
    $max_q = NULL;
    $min_r = NULL;
    $max_r = NULL;
    foreach ($hexes as $hex) {
      if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        continue;
      }
      $q = (int) $hex['q'];
      $r = (int) $hex['r'];
      $min_q = $min_q === NULL ? $q : min($min_q, $q);
      $max_q = $max_q === NULL ? $q : max($max_q, $q);
      $min_r = $min_r === NULL ? $r : min($min_r, $r);
      $max_r = $max_r === NULL ? $r : max($max_r, $r);
    }
    if ($min_q === NULL || $max_q === NULL || $min_r === NULL || $max_r === NULL) {
      return [0, 0];
    }
    return [($max_q - $min_q) + 1, ($max_r - $min_r) + 1];
  }

  /**
   * Load canonical Absalom Streets room seed for starter dungeon linkage.
   */
  private function loadStarterCityStreetsRoomSeed(): ?array {
    return $this->loadStarterConnectedRoomSeed(self::STARTER_CITY_STREETS_ROOM_ID);
  }

  /**
   * Load one connected room seed by room identifier.
   */
  private function loadStarterConnectedRoomSeed(string $room_id): ?array {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return NULL;
    }

    $record = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'source_room_id', 'name', 'description', 'layout_data'])
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($record)) {
      return NULL;
    }

    $room_id = trim((string) ($record['room_id'] ?? ''));
    if ($room_id === '') {
      return NULL;
    }
    $source_room_id = trim((string) ($record['source_room_id'] ?? ''));
    if ($source_room_id === '') {
      $source_room_id = $room_id;
    }

    return [
      'room_id' => $room_id,
      'source_room_id' => $source_room_id,
      'name' => (string) ($record['name'] ?? $room_id),
      'description' => (string) ($record['description'] ?? ''),
      'layout_data' => $this->decodeJsonArray($record['layout_data'] ?? NULL),
    ];
  }

  /**
   * Decode a JSON column into an array.
   */
  private function decodeJsonArray(mixed $value): array {
    if (is_array($value)) {
      return $value;
    }
    if (!is_string($value) || trim($value) === '') {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Validate that room-authored NPC quest references resolve canonically.
   */
  private function assertRoomQuestTemplateReferencesExist(string $room_id, array $contents_data): void {
    $npcs = is_array($contents_data['npcs'] ?? NULL) ? $contents_data['npcs'] : [];
    if ($npcs === []) {
      return;
    }

    $schema = $this->database->schema();
    if (
      !$schema->tableExists('dc_canonical_quests')
      || !$schema->fieldExists('dc_canonical_quests', 'template_id')
    ) {
      throw new QuestTemplateReferenceIntegrityException(
        'Starter room quest reference validation requires dc_canonical_quests.template_id.'
      );
    }

    $quest_template_ids = [];
    foreach ($npcs as $npc) {
      if (!is_array($npc)) {
        continue;
      }
      foreach ((array) ($npc['quests'] ?? []) as $quest_entry) {
        if (!is_array($quest_entry)) {
          continue;
        }
        $quest_template_id = trim((string) ($quest_entry['quest_id'] ?? ''));
        if ($quest_template_id !== '') {
          $quest_template_ids[$quest_template_id] = TRUE;
        }
      }
    }
    if ($quest_template_ids === []) {
      return;
    }

    $requested_ids = array_keys($quest_template_ids);
    $existing_ids = $this->database->select('dc_canonical_quests', 'q')
      ->fields('q', ['template_id'])
      ->condition('template_id', $requested_ids, 'IN')
      ->execute()
      ->fetchCol();
    $existing_map = [];
    foreach ((array) $existing_ids as $existing_id) {
      $normalized = trim((string) $existing_id);
      if ($normalized !== '') {
        $existing_map[$normalized] = TRUE;
      }
    }

    $missing_ids = array_values(array_filter(
      $requested_ids,
      static fn(string $template_id): bool => !isset($existing_map[$template_id])
    ));
    if ($missing_ids !== []) {
      foreach ($missing_ids as $missing_id) {
        $this->ensureCanonicalQuestTemplateExists($missing_id);
      }
      $existing_ids = $this->database->select('dc_canonical_quests', 'q')
        ->fields('q', ['template_id'])
        ->condition('template_id', $missing_ids, 'IN')
        ->execute()
        ->fetchCol();
      foreach ((array) $existing_ids as $existing_id) {
        $normalized = trim((string) $existing_id);
        if ($normalized !== '') {
          $existing_map[$normalized] = TRUE;
        }
      }
      $missing_ids = array_values(array_filter(
        $requested_ids,
        static fn(string $template_id): bool => !isset($existing_map[$template_id])
      ));
    }
    if ($missing_ids !== []) {
      sort($missing_ids);
      throw new QuestTemplateReferenceIntegrityException(sprintf(
        'Starter room %s references missing canonical quest template ids: %s.',
        $room_id,
        implode(', ', $missing_ids)
      ));
    }
  }

  /**
   * Ensure one canonical quest template row exists for initialization integrity.
   */
  private function ensureCanonicalQuestTemplateExists(string $template_id): void {
    $normalized = trim($template_id);
    if ($normalized === '') {
      return;
    }
    $existing_id = $this->database->select('dc_canonical_quests', 'q')
      ->fields('q', ['id'])
      ->condition('template_id', $normalized)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($existing_id) {
      return;
    }

    $canonical = $this->loadCanonicalQuestTemplateDefinition($normalized);
    if ($canonical === NULL) {
      return;
    }
    if ($this->canonicalQuestTemplateService === NULL) {
      throw new \LogicException('Campaign initialization requires the canonical quest template service.');
    }
    $serialized = [];
    foreach (['tags', 'prerequisites', 'rewards_schema'] as $field) {
      $serialized[$field] = json_encode($canonical[$field], JSON_THROW_ON_ERROR);
    }
    $serialized['objectives_schema'] = json_encode($canonical['objectives_schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $transaction = $this->database->startTransaction();
    try {
      $this->canonicalQuestTemplateService->saveImportedQuestRecord($canonical, $serialized, TRUE);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Resolve the module's absolute filesystem path.
   *
   * @return string
   *   Absolute path to the dungeoncrawler_content module directory.
   */
  private function getModulePath(): string {
    // dirname(__DIR__, 2) navigates from src/Service/ up to the module root.
    return dirname(__DIR__, 2);
  }

  /**
   * Resolve map generator service for centralized campaign room persistence.
   */
  private function resolveMapGeneratorService(): MapGeneratorService {
    if (\Drupal::hasService('dungeoncrawler_content.map_generator')) {
      $candidate = \Drupal::service('dungeoncrawler_content.map_generator');
      if ($candidate instanceof MapGeneratorService) {
        return $candidate;
      }
    }
    throw new \RuntimeException('Campaign initialization contract violation: MapGeneratorService is required for campaign room persistence.');
  }

  /**
   * Load starter room and content into campaign.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param int $now
   *   Current timestamp.
   *
   * @return bool
   *   TRUE on success.
   */
  private function loadStarterRoomIntoCampaign(int $campaign_id, int $now, array $starter_room, array $starter_blueprint = []): bool {
    $room_ids = $this->resolveStarterRoomIdentifiers($starter_room);
    $source_room_id = $room_ids['source_room_id'];
    $runtime_room_id = $room_ids['runtime_room_id'];
    $room_name = (string) ($starter_room['name'] ?? 'The Gilded Tankard');
    $room_description = (string) ($starter_room['description'] ?? '');
    if ($room_description === '') {
      $room_description = 'The warm glow of candlelight fills the spacious tavern hall as the adventure begins.';
    }

    $starter_layout = is_array($starter_room['layout_data'] ?? NULL) ? $starter_room['layout_data'] : [];
    $runtime_room_payload = $this->loadRuntimeDungeonRoomPayload($campaign_id, $runtime_room_id);
    $runtime_layout_hexes = is_array($runtime_room_payload['hexes'] ?? NULL) ? $runtime_room_payload['hexes'] : [];
    $runtime_layout_entry_points = is_array($runtime_room_payload['entry_points'] ?? NULL) ? $runtime_room_payload['entry_points'] : [];
    $runtime_layout_exit_points = is_array($runtime_room_payload['exit_points'] ?? NULL) ? $runtime_room_payload['exit_points'] : [];
    $runtime_layout_exits = is_array($runtime_room_payload['exits'] ?? NULL) ? $runtime_room_payload['exits'] : [];
    $runtime_layout_terrain = is_array($runtime_room_payload['terrain'] ?? NULL) ? $runtime_room_payload['terrain'] : [];
    $runtime_layout_lighting = is_array($runtime_room_payload['lighting'] ?? NULL) ? $runtime_room_payload['lighting'] : [];
    $runtime_hex_h3_by_qr = [];
    foreach ($runtime_layout_hexes as $hex) {
      if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        continue;
      }
      $h3_index = strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? '')));
      if ($h3_index === '') {
        continue;
      }
      $runtime_hex_h3_by_qr[((int) $hex['q']) . ':' . ((int) $hex['r'])] = $h3_index;
    }

    $layout_data = [
      'hexes' => $runtime_layout_hexes,
      'entry_points' => $runtime_layout_entry_points,
      'exit_points' => $runtime_layout_exit_points,
      'exits' => $runtime_layout_exits,
      'terrain' => $runtime_layout_terrain,
      'lighting' => $runtime_layout_lighting,
      'room_type' => (string) ($runtime_room_payload['room_type'] ?? $starter_layout['room_type'] ?? 'starter_tavern'),
      'source' => 'runtime_dungeon_room_payload',
    ];
    if ($layout_data['hexes'] === []) {
      throw new \RuntimeException(sprintf(
        'Starter room contract violation: starter room %s must provide layout_data.hexes for campaign room persistence.',
        $runtime_room_id
      ));
    }

    $contents_data = is_array($starter_room['contents_data'] ?? NULL) ? $starter_room['contents_data'] : [];
    $starter_layer_identity = $this->resolveCampaignRoomLayerIdentity($campaign_id, $runtime_room_id, $runtime_room_payload);

    $this->resolveMapGeneratorService()->persistCanonicalCampaignRoom(
      $campaign_id,
      $runtime_room_id,
      $room_name,
      $room_description,
      $layout_data,
      $contents_data,
      is_array($starter_room['environment_tags'] ?? NULL)
        ? $starter_room['environment_tags']
        : (is_array($starter_blueprint['room_tags_default'] ?? NULL) ? $starter_blueprint['room_tags_default'] : ['starting_area']),
      $source_room_id
    );

    // Initialize room state
    $this->database->insert('dc_campaign_district_states')
      ->fields([
        'campaign_id' => $campaign_id,
        'room_id' => $runtime_room_id,
        'is_cleared' => 0,
        'fog_state' => json_encode([
          'visibility' => 'initial',
          'explored' => TRUE,
          'discovered_hexes' => [],
          'runtime_room_items_seeded' => TRUE,
        ]),
        'last_visited' => $now,
        'updated' => $now,
      ])
      ->execute();

    // Create content objects
    foreach ((array) ($contents_data['items'] ?? []) as $item) {
      $item = is_array($item) ? $item : [];
      $definition = (new CampaignItemDefinitionStorage($this->database))
        ->ensurePublished($campaign_id, (string) ($item['content_id'] ?? ''));
      $item = $this->hydrateStarterItemSeedFromCampaign($item, $definition);
      $item_type = strtolower(trim((string) ($item['type'] ?? '')));
      $quest_association = trim((string) ($item['quest_association'] ?? ''));
      $item_tags = array_values(array_unique(array_filter(array_map(
        static fn($tag): string => trim((string) $tag),
        (array) ($item['tags'] ?? [])
      ))));
      if ($item_tags === []) {
        $item_tags = ['collectible'];
      }

      if ($item_type === 'collectible_item' && $quest_association === '') {
        throw new \RuntimeException(sprintf(
          'Starter room collectible item "%s" is missing required quest_association.',
          (string) ($item['content_id'] ?? 'unknown')
        ));
      }

      $item_state = [
        'id' => $item['content_id'],
        'content_id' => $item['content_id'],
        'name' => $item['name'] ?? 'Unknown',
        'type' => 'collectible_item',
        'description' => $item['description'] ?? ($item['name'] ?? ''),
        'position' => $item['position'] ?? [],
        'quest_association' => $quest_association !== '' ? $quest_association : NULL,
        'tags' => $item_tags,
        '_spawn' => [
          'source' => 'campaign_initialization',
          'room_id' => $runtime_room_id,
          'content_id' => $item['content_id'],
        ],
      ];

      $this->database->insert('dc_campaign_item_instances')
        ->fields([
          'campaign_id' => $campaign_id,
          'item_instance_id' => sprintf('room_item_%d_%s', $campaign_id, $item['content_id']),
          'item_id' => $item['content_id'],
          'location_type' => 'room',
          'location_ref' => $runtime_room_id,
          'quantity' => 1,
          'state_data' => json_encode($item_state),
          'created' => $now,
          'updated' => $now,
        ])
        ->execute();
    }

    // Create NPCs from room-management canonical content IDs.
    $seen_content_ids = [];
    foreach ((array) ($contents_data['npcs'] ?? []) as $npc) {
      $content_id = $this->canonicalizeRoomNpcContentId((string) ($npc['content_id'] ?? ''));
      if ($content_id === '') {
        throw new \RuntimeException(sprintf(
          'Starter room NPC "%s" is missing canonical content_id.',
          (string) ($npc['name'] ?? 'unknown')
        ));
      }
      if (isset($seen_content_ids[$content_id])) {
        throw new \RuntimeException(sprintf(
          'Starter room contains duplicate NPC content_id "%s".',
          $content_id
        ));
      }
      $seen_content_ids[$content_id] = TRUE;
      $npc = $this->hydrateStarterNpcSeedFromCanonicalRegistry(
        is_array($npc) ? $npc : [],
        $content_id
      );

      $instance_id = 'npc_' . $content_id;
      $npc_stats = is_array($npc['stats'] ?? NULL) ? $npc['stats'] : [];
      $npc_level = max(1, (int) ($npc['level'] ?? 1));
      $npc_hp_current = max(0, (int) ($npc_stats['currentHp'] ?? 0));
      $npc_hp_max = max($npc_hp_current, (int) ($npc_stats['maxHp'] ?? 0));
      $npc_ac = max(0, (int) ($npc_stats['ac'] ?? 0));
      $npc_perception = (int) ($npc_stats['perception'] ?? 0);
      $npc_fortitude = (int) ($npc_stats['fortitude'] ?? 0);
      $npc_reflex = (int) ($npc_stats['reflex'] ?? 0);
      $npc_will = (int) ($npc_stats['will'] ?? 0);
      $npc_role = (string) ($npc['role'] ?? 'npc');
      $npc_class = (string) ($npc['class'] ?? 'npc');
      $npc_ancestry = (string) ($npc['ancestry'] ?? 'humanoid');
      $npc_position_h3 = strtolower(trim((string) ($npc['position']['h3_index_res14'] ?? $npc['position']['h3_index'] ?? '')));
      if ($npc_position_h3 === '') {
        throw new \RuntimeException('Campaign NPC placement requires H3; q/r is not an authority.');
      }
      $npc_seed_payload = [
        'content_id' => $content_id,
        'role' => $npc_role,
        'description' => $npc['description'] ?? '',
        'backstory' => $npc['backstory'] ?? '',
        'quests' => $npc['quests'] ?? [],
        'abilities' => is_array($npc['abilities'] ?? NULL) ? $npc['abilities'] : [],
        'skills' => is_array($npc['skills'] ?? NULL) ? $npc['skills'] : [],
        'attacks' => is_array($npc['attacks'] ?? NULL) ? $npc['attacks'] : [],
        'equipment' => is_array($npc['equipment'] ?? NULL) ? $npc['equipment'] : [],
        'languages' => is_array($npc['languages'] ?? NULL) ? $npc['languages'] : ['Common'],
        'senses' => is_array($npc['senses'] ?? NULL) ? $npc['senses'] : [],
        'goals' => is_array($npc['goals'] ?? NULL) ? $npc['goals'] : [],
        'motivations' => (string) ($npc['motivations'] ?? ''),
        'personality_traits' => is_array($npc['personality_traits'] ?? NULL) ? $npc['personality_traits'] : [],
        'fears' => (string) ($npc['fears'] ?? ''),
        'bonds' => (string) ($npc['bonds'] ?? ''),
        'psychology' => is_array($npc['psychology'] ?? NULL) ? $npc['psychology'] : [],
        'animation_state' => 'idle',
      ];
      $state_data = [
        'content_id' => $content_id,
        'role' => $npc_role,
        'description' => $npc['description'] ?? '',
        'quests' => $npc['quests'] ?? [],
        'animation_state' => 'idle',
      ];
      $state_data = array_replace_recursive($state_data, $npc_seed_payload, [
        'stats' => [
          'ac' => $npc_ac,
          'perception' => $npc_perception,
          'fortitude' => $npc_fortitude,
          'reflex' => $npc_reflex,
          'will' => $npc_will,
          'currentHp' => $npc_hp_current,
          'maxHp' => $npc_hp_max,
        ],
      ]);

      $npc_fields = [
          'campaign_id' => $campaign_id,
          'character_id' => 0,
          'source_character_id' => NULL,
          'name' => $npc['name'],
          'level' => $npc_level,
          'ancestry' => $npc_ancestry,
          'class' => $npc_class,
          'hp_current' => $npc_hp_current,
          'hp_max' => $npc_hp_max,
          'armor_class' => $npc_ac,
          'experience_points' => 0,
          'position_h3' => $npc_position_h3,
          'position_world_id' => $starter_layer_identity['world_id'],
          'position_level_id' => $starter_layer_identity['level_id'],
          'instance_id' => $instance_id,
          'type' => 'npc',
          'lifecycle_state' => 'campaign_npc',
          'character_data' => json_encode([
            'step' => 8,
            'name' => $npc['name'],
            'type' => 'npc',
            'role' => $npc_role,
            'description' => $npc['description'] ?? '',
            'class' => $npc_class,
            'ancestry' => $npc_ancestry,
            'level' => $npc_level,
            'backstory' => (string) ($npc['backstory'] ?? ''),
            'goals' => is_array($npc['goals'] ?? NULL) ? $npc['goals'] : [],
            'abilities' => is_array($npc['abilities'] ?? NULL) ? $npc['abilities'] : [],
            'skills' => is_array($npc['skills'] ?? NULL) ? $npc['skills'] : [],
            'attacks' => is_array($npc['attacks'] ?? NULL) ? $npc['attacks'] : [],
            'inventory' => [
              'carried' => is_array($npc['equipment'] ?? NULL) ? $npc['equipment'] : [],
              'currency' => ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0],
            ],
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          'state_data' => json_encode($state_data),
          'default_locations' => NULL,
          'portrait' => NULL,
          'is_active' => 1,
          'uid' => 0,
          'role' => $npc_role,
          'status' => 1,
          'joined' => $now,
          'created' => $now,
          'changed' => $now,
          'updated' => $now,
      ];
      $npc_row_id = $this->createStarterNpcActor(
        $campaign_id,
        (string) ($npc['content_id'] ?? ''),
        $npc_fields,
      );
      $this->seedRuntimeNpcPortraitFromExistingActor(
        $campaign_id,
        $npc_row_id,
        (string) $instance_id,
        (string) ($npc['name'] ?? ''),
        $now
      );

    }

    $this->loadConnectedRoomsForActiveStarterRoom($campaign_id, $runtime_room_id, $now);

    return TRUE;
  }

  /**
   * Backward-compatible alias while callers migrate to generic starter naming.
   */
  private function loadTavernEntranceRoom(int $campaign_id, int $now, array $starter_room): bool {
    return $this->loadStarterRoomIntoCampaign($campaign_id, $now, $starter_room);
  }

  private function createStarterNpcActor(int $campaign_id, string $actor_id, array $legacy_fields, ?\Drupal\Core\Session\AccountInterface $principal = NULL): int {
    if ($actor_id === '' || trim($actor_id) !== $actor_id) {
      throw new \UnexpectedValueException('starter_actor_source_invalid');
    }
    $identity = new \Drupal\dungeoncrawler_content\Service\Actor\CampaignActorIdentityResolver($this->database);
    $identity->lockCampaign($campaign_id);
    if ($principal === NULL) {
      $uid = (int) $this->database->select('dc_campaigns', 'c')->fields('c', ['uid'])
        ->condition('id', $campaign_id)->forUpdate()->execute()->fetchField();
      $principal = \Drupal\user\Entity\User::load($uid);
      if (!$principal) {
        throw new \UnexpectedValueException('starter_actor_campaign_owner_missing:' . $campaign_id);
      }
    }
    $realization = \Drupal::service('dungeoncrawler_content.storyline_realization_service');
    $authority = \Drupal::service('dungeoncrawler_content.actor_command_processor');
    if (!$realization instanceof StorylineRealizationService
      || !$authority instanceof \Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor) {
      throw new \LogicException('starter_actor_authority_unavailable');
    }
    $fields = $realization->prepareCanonicalCampaignActor($campaign_id, (string) $legacy_fields['instance_id'], $actor_id);
    foreach (['character_data', 'state_data'] as $column) {
      $canonical = json_decode((string) $fields[$column], TRUE, 512, JSON_THROW_ON_ERROR);
      $overlay = json_decode((string) $legacy_fields[$column], TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($canonical) || !is_array($overlay)) {
        throw new \UnexpectedValueException('starter_actor_data_invalid:' . $actor_id . ':' . $column);
      }
      if ($column === 'state_data') {
        unset($overlay['content_id'], $overlay['source_canonical_actor_id'], $overlay['source_canonical_actor_version']);
      }
      $fields[$column] = json_encode(array_replace_recursive($canonical, $overlay), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    foreach (['name', 'level', 'ancestry', 'class', 'role', 'hp_current', 'hp_max', 'armor_class', 'experience_points', 'position_h3', 'position_world_id', 'position_level_id', 'is_active', 'joined', 'updated'] as $key) {
      if (array_key_exists($key, $legacy_fields)) {
        $fields[$key] = $legacy_fields[$key];
      }
    }
    unset($fields['uid'], $fields['character_id'], $fields['version'], $fields['created'], $fields['changed']);
    $receipt = $authority->createPrepared('actor.campaign.instantiate', $fields, $principal);
    $id = (int) ($receipt['actor_row_id'] ?? 0);
    if ($id <= 0) {
      throw new \UnexpectedValueException('starter_actor_identity_invalid:' . $actor_id);
    }
    return $id;
  }

  /**
   * Load the authoritative runtime dungeon room payload for a campaign room.
   *
   * Campaign room rows must mirror this payload so navigation/state contracts
   * read the same room-hex authority everywhere.
   *
   * @return array<string, mixed>
   *   Room payload from dc_campaign_maps.dungeon_data.
   */
  private function loadRuntimeDungeonRoomPayload(int $campaign_id, string $room_id): array {
    $room_id = trim($room_id);
    if ($campaign_id <= 0 || $room_id === '') {
      throw new \RuntimeException('Campaign room contract violation: campaign_id and room_id are required for runtime dungeon room lookup.');
    }

    $rows = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->execute()
      ->fetchAllAssoc('id');
    if ($rows === []) {
      throw new \RuntimeException(sprintf(
        'Campaign room contract violation: campaign %d has no dungeon_data row.',
        $campaign_id
      ));
    }

    $district_fallback = NULL;
    foreach ($rows as $dungeon_row) {
      $dungeon_data = json_decode((string) ($dungeon_row->dungeon_data ?? '{}'), TRUE);
      if (!is_array($dungeon_data)) {
        continue;
      }
      $rooms = is_array($dungeon_data['rooms'] ?? NULL) ? $dungeon_data['rooms'] : [];
      foreach ($rooms as $key => $room) {
        if (!is_array($room)) {
          continue;
        }
        $candidate_id = trim((string) ($room['room_id'] ?? (is_string($key) ? $key : '')));
        if ($candidate_id === $room_id) {
          return $room;
        }
      }
      $district = is_array($dungeon_data['district'] ?? NULL) ? $dungeon_data['district'] : NULL;
      if ($district !== NULL
        && (trim((string) ($district['room_id'] ?? '')) === $room_id
          || trim((string) ($district['district_id'] ?? '')) === $room_id)) {
        $district_fallback = $district;
      }
    }
    if (is_array($district_fallback)) {
      return $district_fallback;
    }

    throw new \RuntimeException(sprintf(
      'Campaign room contract violation: room %s is missing from campaign %d dungeon_data.',
      $room_id,
      $campaign_id
    ));
  }

  /**
   * Resolve the world/level layer identity for a campaign room.
   *
   * @return array{world_id:string,level_id:int}
   *   Layer identity with safe defaults when metadata is unavailable.
   */
  private function resolveCampaignRoomLayerIdentity(int $campaign_id, string $room_id, array $room_payload = []): array {
    foreach ([
      $room_payload['world_id'] ?? NULL,
      $room_payload['metadata']['world_id'] ?? NULL,
      $room_payload['metadata']['canonical_metadata']['world_id'] ?? NULL,
    ] as $candidate) {
      if (is_string($candidate) && trim($candidate) !== '') {
        $world_id = trim($candidate);
        break;
      }
    }
    if (!isset($world_id) && $campaign_id > 0 && trim($room_id) !== '') {
      $row = $this->database->select('dc_campaign_districts', 'd')
        ->fields('d', ['layout_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', trim($room_id))
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (is_array($row)) {
        $layout = json_decode((string) ($row['layout_data'] ?? '{}'), TRUE);
        if (is_array($layout) && isset($layout['world_id']) && trim((string) $layout['world_id']) !== '') {
          $world_id = trim((string) $layout['world_id']);
        }
        if (is_array($layout) && isset($layout['level_id']) && (is_int($layout['level_id']) || preg_match('/^-?\d+$/D', (string) $layout['level_id']))) {
          $level_id = (int) $layout['level_id'];
        }
      }
    }
    if (!isset($world_id)) {
      $world_id = 'Forseti';
    }
    foreach ([
      $room_payload['level_id'] ?? NULL,
      $room_payload['metadata']['level_id'] ?? NULL,
      $room_payload['metadata']['canonical_metadata']['level_id'] ?? NULL,
    ] as $candidate) {
      if (is_int($candidate) || (is_string($candidate) && preg_match('/^-?\d+$/D', $candidate))) {
        $level_id = (int) $candidate;
        break;
      }
    }
    if (!isset($level_id)) {
      $level_id = 0;
    }
    return ['world_id' => $world_id, 'level_id' => $level_id];
  }

  /**
   * Preload campaign room rows for rooms connected to the active starter room.
   *
   * Quest destination contract checks validate against dc_campaign_districts. The
   * starter dungeon graph can already include adjacent rooms (for example
   * Absalom Streets), so we mirror those connected rooms into campaign room
   * storage at bootstrap time.
   */
  private function loadConnectedRoomsForActiveStarterRoom(
    int $campaign_id,
    string $active_room_id,
    int $now
  ): void {
    $active_room_id = trim($active_room_id);
    if ($campaign_id <= 0 || $active_room_id === '') {
      throw new \RuntimeException('Starter room preload contract violation: campaign_id and active_room_id are required.');
    }

    $dungeon_row = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($dungeon_row)) {
      throw new \RuntimeException(sprintf(
        'Starter room preload contract violation: campaign %d has no dungeon_data row.',
        $campaign_id
      ));
    }

    $dungeon_data = json_decode((string) ($dungeon_row['dungeon_data'] ?? '{}'), TRUE);
    if (!is_array($dungeon_data)) {
      throw new \RuntimeException(sprintf(
        'Starter room preload contract violation: campaign %d dungeon_data is invalid JSON.',
        $campaign_id
      ));
    }

    $rooms = array_values(array_filter(
      is_array($dungeon_data['rooms'] ?? NULL) ? $dungeon_data['rooms'] : [],
      'is_array'
    ));
    $rooms_by_id = [];
    foreach ($rooms as $room) {
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($room_id !== '') {
        $rooms_by_id[$room_id] = $room;
      }
    }
    if (!isset($rooms_by_id[$active_room_id])) {
      throw new \RuntimeException(sprintf(
        'Starter room preload contract violation: active room %s is not present in campaign %d dungeon_data rooms.',
        $active_room_id,
        $campaign_id
      ));
    }

    $connections = [];
    foreach ([
      $dungeon_data['hex_map']['connections'] ?? [],
      $dungeon_data['connections'] ?? [],
    ] as $connection_bucket) {
      foreach (array_values(array_filter(is_array($connection_bucket) ? $connection_bucket : [], 'is_array')) as $connection) {
        $from_room_id = trim((string) ($connection['from_room'] ?? $connection['from_room_id'] ?? ''));
        $to_room_id = trim((string) ($connection['to_room'] ?? $connection['to_room_id'] ?? ''));
        if ($from_room_id === '' || $to_room_id === '' || $from_room_id === $to_room_id) {
          continue;
        }
        $connections[] = [$from_room_id, $to_room_id];
      }
    }

    $connected_room_ids = [];
    foreach ($connections as [$from_room_id, $to_room_id]) {
      if ($from_room_id === $active_room_id && isset($rooms_by_id[$to_room_id])) {
        $connected_room_ids[$to_room_id] = TRUE;
      }
      elseif ($to_room_id === $active_room_id && isset($rooms_by_id[$from_room_id])) {
        $connected_room_ids[$from_room_id] = TRUE;
      }
    }

    foreach (array_keys($connected_room_ids) as $connected_room_id) {
      $room = $rooms_by_id[$connected_room_id];
      $environment_tags = is_array($room['environment_tags'] ?? NULL) ? $room['environment_tags'] : [];
      if ($environment_tags === []) {
        $environment_tags = ['connected_room', 'starter_region'];
      }

      $layout_data = [
        'hexes' => is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [],
        'entry_points' => is_array($room['entry_points'] ?? NULL) ? $room['entry_points'] : [],
        'exit_points' => is_array($room['exit_points'] ?? NULL) ? $room['exit_points'] : [],
        'exits' => is_array($room['exits'] ?? NULL) ? $room['exits'] : [],
        'terrain' => is_array($room['terrain'] ?? NULL) ? $room['terrain'] : [],
        'lighting' => is_array($room['lighting'] ?? NULL) ? $room['lighting'] : [],
        'room_type' => (string) ($room['room_type'] ?? 'starter_connected_room'),
        'source' => 'dungeon_data_room_payload',
      ];
      if ($layout_data['hexes'] === []) {
        throw new \RuntimeException(sprintf(
          'Starter room preload contract violation: connected room %s has no hexes in dungeon_data payload.',
          $connected_room_id
        ));
      }
      $contents_data = is_array($room['contents_data'] ?? NULL) ? $room['contents_data'] : [];
      $source_room_id = trim((string) ($room['source_room_id'] ?? $connected_room_id));
      if ($source_room_id === '') {
        $source_room_id = $connected_room_id;
      }

      $this->resolveMapGeneratorService()->persistCanonicalCampaignRoom(
        $campaign_id,
        $connected_room_id,
        (string) ($room['name'] ?? $connected_room_id),
        (string) ($room['description'] ?? ''),
        $layout_data,
        $contents_data,
        $environment_tags,
        $source_room_id
      );

      $fog_state = json_encode([
        'visibility' => 'initial',
        'discovered_hexes' => [],
        'runtime_room_items_seeded' => TRUE,
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      if (!is_string($fog_state)) {
        throw new \RuntimeException(sprintf(
          'Starter room preload contract violation: failed to encode room fog state for campaign %d room %s.',
          $campaign_id,
          $connected_room_id
        ));
      }

      $this->database->merge('dc_campaign_district_states')
        ->keys([
          'campaign_id' => $campaign_id,
          'room_id' => $connected_room_id,
        ])
        ->fields([
          'is_cleared' => 0,
          'fog_state' => $fog_state,
          'last_visited' => $now,
          'updated' => $now,
        ])
        ->execute();
    }
  }

  /**
   * Resolve canonical source/runtime identifiers for starter room persistence.
   *
   * @return array{source_room_id:string,runtime_room_id:string}
   *   Normalized starter room identifiers.
   */
  private function resolveStarterRoomIdentifiers(array $starter_room): array {
    $source_room_id = trim((string) ($starter_room['room_id'] ?? self::STARTER_DEFAULT_SOURCE_ROOM_ID));
    if ($source_room_id === '') {
      $source_room_id = self::STARTER_DEFAULT_SOURCE_ROOM_ID;
    }
    $runtime_room_id = trim((string) ($starter_room['runtime_room_id'] ?? $source_room_id));
    if ($runtime_room_id === '') {
      $runtime_room_id = $source_room_id;
    }

    return [
      'source_room_id' => $source_room_id,
      'runtime_room_id' => $runtime_room_id,
    ];
  }

  /**
   * Seed runtime NPC portrait from existing authoritative NPC actor rows.
   */
  private function seedRuntimeNpcPortraitFromExistingActor(
    int $campaign_id,
    int $target_row_id,
    string $instance_id,
    string $name,
    int $now
  ): void {
    if ($campaign_id <= 0 || $target_row_id <= 0) {
      return;
    }

    $target_portrait = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['portrait'])
      ->condition('cc.id', $target_row_id)
      ->condition('cc.campaign_id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (trim((string) $target_portrait) !== '') {
      return;
    }

    $instance_id = trim($instance_id);
    $name = trim($name);

    $canonical_source = $this->resolveCanonicalNpcPortraitSource($instance_id, $name);
    if ($canonical_source === NULL) {
      $this->logger->warning('NPC portrait canonical source missing; leaving runtime row empty for generation fallback. campaign_id={campaign_id} row_id={row_id} instance_id={instance_id} name={name}', [
        'campaign_id' => $campaign_id,
        'row_id' => $target_row_id,
        'instance_id' => $instance_id,
        'name' => $name,
      ]);
      return;
    }

    $image_id = (int) ($canonical_source['image_id'] ?? 0);
    $canonical_portrait = trim((string) ($canonical_source['portrait_url'] ?? ''));
    if ($image_id <= 0 || $canonical_portrait === '') {
      throw new \RuntimeException(sprintf('Canonical portrait source contract violation for NPC %s (instance_id=%s).', $name !== '' ? $name : 'unknown', $instance_id));
    }

    $this->database->update('dc_campaign_characters')
      ->fields([
        'portrait' => $canonical_portrait,
        'changed' => $now,
        'updated' => $now,
      ])
      ->condition('id', $target_row_id)
      ->condition('campaign_id', $campaign_id)
      ->execute();

    $link_exists = (bool) $this->database->select('dc_generated_image_links', 'l')
      ->fields('l', ['id'])
      ->condition('l.campaign_id', $campaign_id)
      ->condition('l.table_name', 'dc_campaign_characters')
      ->condition('l.object_id', (string) $target_row_id)
      ->condition('l.slot', 'portrait')
      ->condition('l.variant', 'original')
      ->condition('l.image_id', $image_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    if (!$link_exists) {
      $this->database->insert('dc_generated_image_links')
        ->fields([
          'image_id' => $image_id,
          'scope_type' => 'campaign',
          'campaign_id' => $campaign_id,
          'table_name' => 'dc_campaign_characters',
          'object_id' => (string) $target_row_id,
          'slot' => 'portrait',
          'variant' => 'original',
          'is_primary' => 1,
          'sort_weight' => 0,
          'visibility' => 'owner',
          'created' => $now,
          'updated' => $now,
        ])
        ->execute();
    }
  }

  /**
   * Resolve canonical library portrait source for a starter NPC identity.
   *
   * @return array{image_id:int,portrait_url:string}|null
   *   Canonical image source descriptor, or NULL when no canonical image exists.
   */
  private function resolveCanonicalNpcPortraitSource(string $instance_id, string $name): ?array {
    $library_row_id = $this->resolveCanonicalNpcLibraryRowId($instance_id, $name);
    if ($library_row_id === NULL) {
      return NULL;
    }

    $link_row = $this->database->select('dc_generated_image_links', 'l')
      ->fields('l', ['image_id'])
      ->condition('l.table_name', 'dungeoncrawler_content_characters')
      ->condition('l.object_id', (string) $library_row_id)
      ->condition('l.slot', 'portrait')
      ->condition('l.variant', 'original')
      ->isNull('l.campaign_id')
      ->orderBy('l.is_primary', 'DESC')
      ->orderBy('l.created', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!is_array($link_row)) {
      return NULL;
    }

    $image_id = (int) ($link_row['image_id'] ?? 0);
    if ($image_id <= 0) {
      return NULL;
    }

    $image_row = $this->database->select('dc_generated_images', 'i')
      ->fields('i', ['public_url', 'file_uri'])
      ->condition('i.id', $image_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!is_array($image_row)) {
      return NULL;
    }

    $public_url = trim((string) ($image_row['public_url'] ?? ''));
    if ($public_url === '') {
      $file_uri = trim((string) ($image_row['file_uri'] ?? ''));
      if ($file_uri === '' || !str_starts_with($file_uri, 'public://')) {
        return NULL;
      }
      $public_url = '/sites/default/files/' . ltrim(substr($file_uri, strlen('public://')), '/');
    }

    return [
      'image_id' => $image_id,
      'portrait_url' => $public_url,
    ];
  }

  /**
   * Resolve canonical library NPC row id by stable instance id, then exact name.
   */
  private function resolveCanonicalNpcLibraryRowId(string $instance_id, string $name): ?int {
    $instance_candidates = [];
    $instance_id = trim($instance_id);
    if ($instance_id !== '') {
      $instance_candidates[] = $instance_id;
      if (str_starts_with($instance_id, 'npc_')) {
        $instance_candidates[] = substr($instance_id, strlen('npc_'));
      }
    }
    $instance_candidates = array_values(array_unique(array_filter($instance_candidates, static fn(string $candidate): bool => $candidate !== '')));
    if ($instance_candidates !== []) {
      $row_id = $this->database->select('dungeoncrawler_content_characters', 'c')
        ->fields('c', ['id'])
        ->condition('c.type', 'npc')
        ->condition('c.instance_id', $instance_candidates, 'IN')
        ->orderBy('c.updated', 'DESC')
        ->orderBy('c.id', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($row_id !== FALSE) {
        return (int) $row_id;
      }
    }

    $name = trim($name);
    if ($name === '') {
      return NULL;
    }

    $candidates = $this->database->select('dungeoncrawler_content_characters', 'c')
      ->fields('c', ['id', 'state_data'])
      ->condition('c.type', 'npc')
      ->condition('c.state_data', '%' . $this->database->escapeLike($name) . '%', 'LIKE')
      ->orderBy('c.id', 'DESC')
      ->execute()
      ->fetchAllAssoc('id');
    if (!is_array($candidates) || $candidates === []) {
      return NULL;
    }

    foreach ($candidates as $candidate) {
      $state_data = json_decode((string) ($candidate->state_data ?? '{}'), TRUE);
      if (!is_array($state_data)) {
        continue;
      }
      if (trim((string) ($state_data['name'] ?? '')) !== $name) {
        continue;
      }
      return (int) ($candidate->id ?? 0) ?: NULL;
    }

    return NULL;
  }

  /**
   * Seed starter quest templates and create initial campaign quests.
   */
  private function seedStarterQuests(int $campaign_id, string $difficulty, int $now, string $starter_runtime_room_id, array $starter_blueprint = []): void {
    if (!$this->database->schema()->tableExists('dc_canonical_quests')
      || !$this->database->schema()->tableExists('dc_campaign_quests')) {
      return;
    }

    $starter_theme = strtolower(trim((string) ($starter_blueprint['theme'] ?? '')));
    $location_tags = is_array($starter_blueprint['location_tags'] ?? NULL) ? $starter_blueprint['location_tags'] : ['starting_area'];

    // Phase-1 scope: only tavern-aligned starts auto-seed storyline lead quests.
    if ($starter_theme === 'undead_crypt') {
      return;
    }

    $npc_ids = $this->resolveNpcInstanceIds($campaign_id, ['tavern_keeper', 'scholar_npc']);

    $starter_templates = [
      'tavern_storyline_leads' => [
        'giver_npc_id' => $npc_ids['tavern_keeper'] ?? NULL,
        'initial_status' => 'offered',
      ],
    ];

    $this->ensureQuestTemplatesLoaded(array_keys($starter_templates));

    $difficulty_map = [
      'normal' => 'moderate',
      'hard' => 'severe',
      'extreme' => 'extreme',
    ];
    $quest_difficulty = $difficulty_map[$difficulty] ?? 'moderate';

    foreach ($starter_templates as $template_id => $overrides) {
      $context = array_merge([
        'party_level' => 1,
        'difficulty' => $quest_difficulty,
        'location' => trim($starter_runtime_room_id) !== '' ? trim($starter_runtime_room_id) : 'tavern_entrance',
        'location_tags' => $location_tags,
      ], $overrides);

      $quest_data = $this->questGenerator->generateQuestFromTemplate(
        $template_id,
        $campaign_id,
        $context
      );

      if (empty($quest_data)) {
        $this->logger->warning('Starter quest generation failed for template {template_id}', [
          'template_id' => $template_id,
        ]);
        continue;
      }

      $this->storylineQuestLifecycleService->ensureOfferedQuestFromTemplate(
        $campaign_id,
        $template_id,
        static fn(): array => $quest_data
      );
    }
  }

  /**
   * Canonicalize room-management NPC content IDs.
   */
  private function canonicalizeRoomNpcContentId(string $content_id): string {
    return CanonicalRoomProjectionService::canonicalizeStarterActorId($content_id);
  }

  /**
   * Hydrate starter NPC payload from canonical registry when room seed is sparse.
   */
  private function hydrateStarterNpcSeedFromCanonicalRegistry(array $npc, string $content_id): array {
    $content_id = $this->canonicalizeRoomNpcContentId($content_id);
    if ($content_id === '') {
      throw new \RuntimeException('Starter NPC hydration contract violation: content_id is required.');
    }

    $canonical_definition = [];
    $row = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name', 'schema_data'])
      ->condition('content_type', 'npc')
      ->condition('content_id', $content_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($row)) {
      $canonical_definition = json_decode((string) ($row['schema_data'] ?? '{}'), TRUE);
      if (!is_array($canonical_definition)) {
        $canonical_definition = [];
      }
      if (trim((string) ($npc['name'] ?? '')) === '') {
        $npc['name'] = (string) ($row['name'] ?? '');
      }
    }

    $npc['name'] = trim((string) ($npc['name'] ?? $canonical_definition['name'] ?? ''));
    if ($npc['name'] === '') {
      throw new \RuntimeException(sprintf(
        'Starter room NPC contract violation: canonical name is required for content_id "%s".',
        $content_id
      ));
    }
    if (trim((string) ($npc['description'] ?? '')) === '') {
      $npc['description'] = (string) ($canonical_definition['description'] ?? '');
    }
    if (trim((string) ($npc['role'] ?? '')) === '') {
      $npc['role'] = (string) ($canonical_definition['role'] ?? 'npc');
    }
    if (trim((string) ($npc['class'] ?? '')) === '') {
      $npc['class'] = (string) ($canonical_definition['class'] ?? 'npc');
    }
    if (trim((string) ($npc['ancestry'] ?? '')) === '') {
      $npc['ancestry'] = (string) ($canonical_definition['ancestry'] ?? 'humanoid');
    }
    if (!is_numeric($npc['level'] ?? NULL) || (int) ($npc['level'] ?? 0) <= 0) {
      $npc['level'] = max(1, (int) ($canonical_definition['level'] ?? 1));
    }
    if (!is_array($npc['stats'] ?? NULL)) {
      $npc['stats'] = [];
    }
    $npc['stats']['ac'] = (int) ($npc['stats']['ac'] ?? $canonical_definition['stats']['ac'] ?? 0);
    $npc['stats']['perception'] = (int) ($npc['stats']['perception'] ?? $canonical_definition['stats']['perception'] ?? 0);
    $npc['stats']['fortitude'] = (int) ($npc['stats']['fortitude'] ?? $canonical_definition['stats']['fortitude'] ?? 0);
    $npc['stats']['reflex'] = (int) ($npc['stats']['reflex'] ?? $canonical_definition['stats']['reflex'] ?? 0);
    $npc['stats']['will'] = (int) ($npc['stats']['will'] ?? $canonical_definition['stats']['will'] ?? 0);
    $npc['stats']['currentHp'] = max(0, (int) ($npc['stats']['currentHp'] ?? $canonical_definition['stats']['currentHp'] ?? 0));
    $npc['stats']['maxHp'] = max(
      (int) $npc['stats']['currentHp'],
      (int) ($npc['stats']['maxHp'] ?? $canonical_definition['stats']['maxHp'] ?? 0)
    );
    if (array_key_exists('actor_quest_defaults_snapshot', $npc)) {
      $source_id = $npc['content_id'] ?? NULL;
      if (!is_string($source_id) || $this->canonicalizeRoomNpcContentId($source_id) !== $content_id) {
        throw new \UnexpectedValueException('room_actor_quest_defaults_identity_invalid:' . $content_id);
      }
      $captured = CanonicalRoomProjectionService::requireActorQuestDefaultsSnapshot($source_id, $npc['actor_quest_defaults_snapshot']);
      if (($npc['quests'] ?? NULL) !== $captured) {
        throw new \UnexpectedValueException('room_actor_quest_defaults_projection_mismatch:' . $source_id);
      }
      $npc['quests'] = $npc['actor_quest_defaults_snapshot']['starter_quests'] ?? $captured;
    }
    elseif (empty($npc['quests']) || !is_array($npc['quests'])) {
      $npc['quests'] = CanonicalRoomProjectionService::describeActorQuestDefaults($content_id);
    }

    return $npc;
  }

  /**
   * Hydrates a starter placement from its campaign-owned item definition.
   */
  private function hydrateStarterItemSeedFromCampaign(array $item, array $row): array {
    $content_id = trim((string) ($item['content_id'] ?? ''));
    $schema_data = json_decode((string) $row['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($schema_data)) {
      throw new \UnexpectedValueException('campaign_item_definition_invalid:' . $content_id);
    }
    $tags = $row['tags'] === NULL
      ? (is_array($schema_data['tags'] ?? NULL) ? $schema_data['tags'] : [])
      : json_decode((string) $row['tags'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($tags)) {
      throw new \UnexpectedValueException('campaign_item_tags_invalid:' . $content_id);
    }
    $quest_association = trim((string) ($schema_data['quest_association'] ?? $item['quest_association'] ?? ''));
    if ($quest_association !== '') {
      $item['quest_association'] = $quest_association;
      if (!in_array($quest_association, $tags, TRUE)) {
        $tags[] = $quest_association;
      }
    }
    $item_type = trim((string) ($schema_data['item_type'] ?? $schema_data['type'] ?? $item['type'] ?? ''));
    if ($item_type !== '') {
      $item['type'] = $item_type;
      if ($item_type === 'collectible_item' && !in_array('collectible', $tags, TRUE)) {
        $tags[] = 'collectible';
      }
    }
    $item['name'] = trim((string) ($row['name'] ?? $schema_data['name'] ?? $content_id));
    if (isset($schema_data['description'])) {
      $item['description'] = trim((string) $schema_data['description']);
    }
    if ($tags !== []) {
      $item['tags'] = array_values(array_unique(array_filter(array_map('strval', $tags))));
    }
    return $item;
  }

  /**
   * Resolve NPC instance IDs for a campaign by content IDs.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param array $content_ids
   *   Content IDs to resolve (without npc_ prefix).
   *
   * @return array
   *   Map of content_id => npc numeric ID.
   */
  private function resolveNpcInstanceIds(int $campaign_id, array $content_ids): array {
    if (empty($content_ids)) {
      return [];
    }

    $canonical_content_ids = array_values(array_filter(array_unique(array_map(
      fn(string $content_id): string => $this->canonicalizeRoomNpcContentId($content_id),
      $content_ids
    ))));
    if ($canonical_content_ids === []) {
      return [];
    }

    $instance_ids = array_map(static function (string $content_id): string {
      return 'npc_' . $content_id;
    }, $canonical_content_ids);

    $rows = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['id', 'instance_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $instance_ids, 'IN')
      ->execute()
      ->fetchAllKeyed(1, 0);

    $map = [];
    foreach ($rows as $instance_id => $id) {
      $content_id = preg_replace('/^npc_/', '', (string) $instance_id);
      $map[$content_id] = (int) $id;
    }

    return $map;
  }

  /**
   * Ensure required quest templates exist in the canonical asset library.
   */
  private function ensureQuestTemplatesLoaded(array $template_ids): void {
    foreach ($template_ids as $template_id) {
      $existing = $this->database->select('dc_canonical_quests', 'q')
        ->fields('q', ['id'])
        ->condition('template_id', $template_id)
        ->orderBy('updated_at', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchField();

      if (!$existing) {
        $this->logger->error('Required starter quest template missing from canonical asset library: {template_id}', [
          'template_id' => $template_id,
        ]);
      }
    }
  }

  /**
   * Load one canonical bundled quest template definition from the source file.
   */
  private function loadCanonicalQuestTemplateDefinition(string $template_id): ?array {
    $path = $this->moduleList->getPath('dungeoncrawler_content') . '/content/quest_templates.json';
    if (!is_file($path)) {
      return NULL;
    }

    $decoded = json_decode((string) file_get_contents($path), TRUE);
    if (!is_array($decoded)) {
      return NULL;
    }

    foreach ($decoded as $entry) {
      if (!is_array($entry) || trim((string) ($entry['template_id'] ?? '')) !== $template_id) {
        continue;
      }

      return [
        'template_id' => $template_id,
        'name' => (string) ($entry['name'] ?? ''),
        'description' => (string) ($entry['description'] ?? ''),
        'quest_type' => (string) ($entry['quest_type'] ?? 'side_quest'),
        'level_min' => (int) ($entry['level_min'] ?? 1),
        'level_max' => (int) ($entry['level_max'] ?? 20),
        'tags' => $entry['tags'] ?? [],
        'objectives_schema' => $entry['objectives_schema'] ?? [],
        'rewards_schema' => $entry['rewards_schema'] ?? [],
        'prerequisites' => $entry['prerequisites'] ?? [],
        'story_impact' => $entry['story_impact'] ?? [],
        'estimated_duration_minutes' => isset($entry['estimated_duration_minutes']) ? (int) $entry['estimated_duration_minutes'] : NULL,
        'version' => (string) ($entry['version'] ?? '1.0.0'),
      ];
    }

    return NULL;
  }

  /**
   * Bootstrap hierarchical chat sessions for a new campaign.
   *
   * Creates the campaign root (GM master feed), system log, party chat,
   * and the starter dungeon / room sessions so every tab in the chat
   * panel has a dedicated, campaign-specific instance from the start.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $campaign_name
   *   Campaign name for labeling.
   * @param string $dungeon_id
   *   Starter dungeon ID (from createStarterDungeon).
   * @param string $room_id
   *   Starter room ID (e.g. 'tavern_entrance').
   * @param string $room_name
   *   Human-readable room name.
   * @param string $room_description
   *   Authoritative room description text.
   */
  private function bootstrapChatSessions(
    int $campaign_id,
    string $campaign_name,
    string $dungeon_id = '',
    string $room_id = '',
    string $room_name = '',
    string $room_description = ''
  ): void {
    if (!$this->chatSessionManager) {
      $this->logger->notice('ChatSessionManager not available; skipping chat session bootstrap for campaign {id}', [
        'id' => $campaign_id,
      ]);
      return;
    }

    try {
      // 1. Campaign root + system_log + party.
      $root = $this->chatSessionManager->ensureCampaignSessions($campaign_id, $campaign_name);

      // 2. Post the initial GM system message.
      $this->chatSessionManager->postMessage(
        (int) $root['id'],
        $campaign_id,
        'System',
        'system',
        '',
        "Campaign \"{$campaign_name}\" initialized. GM master feed active.",
        'system',
        'gm_only',
        ['event' => 'campaign_init'],
        FALSE
      );

      // 3. Eagerly create dungeon + room sessions for the starter content
      //    so the chat panel has campaign-specific instances immediately.
      if ($dungeon_id !== '') {
        $dungeon_session = $this->chatSessionManager->ensureDungeonSession(
          $campaign_id,
          $dungeon_id,
          'Starter Dungeon'
        );

        if ($room_id !== '') {
          $this->chatSessionManager->ensureRoomSession(
            $campaign_id,
            $dungeon_id,
            $room_id,
            $room_name ?: $room_id,
          );
        }
      }

      // 4. Seed the system-log session with a mechanical entry so the
      //    Dice Log tab shows campaign context immediately.
      $sys_log_key = $this->chatSessionManager->systemLogSessionKey($campaign_id);
      $sys_log = $this->chatSessionManager->loadSession($sys_log_key);
      if ($sys_log) {
        $this->chatSessionManager->postMessage(
          (int) $sys_log['id'],
          $campaign_id,
          'System',
          'system',
          '',
          "Campaign \"{$campaign_name}\" created. Dice log ready.",
          'mechanical',
          'all',
          ['event' => 'campaign_init'],
          FALSE
        );
      }

      $this->logger->info('Chat sessions bootstrapped for campaign {id} (root session: {root_id})', [
        'id' => $campaign_id,
        'root_id' => $root['id'],
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to bootstrap chat sessions for campaign {id}: {error}', [
        'id' => $campaign_id,
        'error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Build the starter room opener text for canonical room-entry narration.
   */
  private function buildStarterRoomIntroMessage(string $room_name, string $room_description): string {
    $room_name = trim($room_name);
    $room_description = trim($room_description);

    if ($room_description !== '') {
      if ($room_name !== '' && stripos($room_description, $room_name) === FALSE) {
        return $room_name . "\n\n" . $room_description;
      }
      return $room_description;
    }

    return $room_name !== ''
      ? "You arrive at {$room_name}. The adventure begins..."
      : 'You enter the room. The adventure begins...';
  }

}
