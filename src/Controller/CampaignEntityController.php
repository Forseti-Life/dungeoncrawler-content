<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Access\CampaignAccessCheck;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\ActorPerceptionLifecycleService;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\GameEventLogger;
use Drupal\dungeoncrawler_content\Service\HazardService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API endpoints for campaign entity lifecycle (spawn/move/despawn).
 */
class CampaignEntityController extends ControllerBase {

  private Connection $database;
  private CampaignAccessCheck $campaignAccessCheck;
  private CampaignAuthorizationService $campaignAuthorization;
  private HazardService $hazardService;
  private CampaignRuntimeStateStore $runtimeStateStore;
  private NativeHexMovementService $nativeMovement;
  private RoomStateService $roomState;
  protected $currentUser;

  public function __construct(
    Connection $database,
    CampaignAccessCheck $campaign_access_check,
    CampaignAuthorizationService $campaign_authorization,
    HazardService $hazard_service,
    CampaignRuntimeStateStore $runtime_state_store,
    AccountInterface $current_user,
    NativeHexMovementService $native_movement,
    RoomStateService $room_state,
    private ?ActorCommandProcessor $actorCommands = NULL,
    private ?ActorPerceptionLifecycleService $actorPerceptionLifecycle = NULL,
    private ?\Drupal\dungeoncrawler_content\Service\RuntimeBootstrapService $runtimeBootstrap = NULL,
    private ?\Drupal\dungeoncrawler_content\Service\NativeH3ScopeService $nativeScope = NULL,
    private ?\Drupal\dungeoncrawler_content\Service\Generation\DistrictPredictivePrefetchService $districtPredictivePrefetch = NULL,
    private ?\Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue $forestCaveDistrictQueue = NULL,
    private ?GameEventLogger $gameEventLogger = NULL,
  ) {
    $this->database = $database;
    $this->campaignAccessCheck = $campaign_access_check;
    $this->campaignAuthorization = $campaign_authorization;
    $this->hazardService = $hazard_service;
    $this->runtimeStateStore = $runtime_state_store;
    $this->currentUser = $current_user;
    $this->nativeMovement = $native_movement;
    $this->roomState = $room_state;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('dungeoncrawler_content.campaign_access_check'),
      $container->get('dungeoncrawler_content.campaign_authorization'),
      $container->get('dungeoncrawler_content.hazard_service'),
      $container->get('dungeoncrawler_content.campaign_runtime_state_store'),
      $container->get('current_user'),
      $container->get('dungeoncrawler_content.native_hex_movement'),
      $container->get('dungeoncrawler_content.room_state_service'),
      $container->get('dungeoncrawler_content.actor_command_processor'),
      $container->has('dungeoncrawler_content.actor_perception_lifecycle')
        ? $container->get('dungeoncrawler_content.actor_perception_lifecycle')
        : NULL,
      $container->has('dungeoncrawler_content.runtime_bootstrap')
        ? $container->get('dungeoncrawler_content.runtime_bootstrap')
        : NULL,
      $container->has('dungeoncrawler_content.native_h3_scope')
        ? $container->get('dungeoncrawler_content.native_h3_scope')
        : NULL,
      $container->has('dungeoncrawler_content.district_predictive_prefetch')
        ? $container->get('dungeoncrawler_content.district_predictive_prefetch')
        : NULL,
      $container->has('dungeoncrawler_content.forest_cave_district_queue')
        ? $container->get('dungeoncrawler_content.forest_cave_district_queue')
        : NULL,
      $container->has('dungeoncrawler_content.game_event_logger')
        ? $container->get('dungeoncrawler_content.game_event_logger')
        : NULL,
    );
  }

  /**
   * Enqueue generation only after an authorized actor explicitly requests it.
   */
  public function generateDistrict(Request $request, int $campaign_id, string $instance_id): JsonResponse {
    if (!$this->campaignAccessCheck->access($this->currentUser, $campaign_id)->isAllowed()) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Access denied to campaign'], 403);
    }
    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data) || array_diff(array_keys($data), ['targetH3', 'acknowledge']) !== []
      || ($data['acknowledge'] ?? NULL) !== TRUE || !is_string($data['targetH3'] ?? NULL)
      || !preg_match('/^[0-9a-f]{15}$/D', $data['targetH3'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Explicit generation acknowledgment and targetH3 are required.'], 400);
    }
    if ($this->nativeScope === NULL || $this->forestCaveDistrictQueue === NULL) {
      return new JsonResponse(['success' => FALSE, 'error' => 'District generation is unavailable.'], 503);
    }
    $rows = $this->database->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', $campaign_id)->condition('instance_id', $instance_id)
      ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || (string) $rows[0]['instance_id'] !== $instance_id || !$this->canMoveEntity($campaign_id, $rows[0])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Actor unavailable or access denied.'], 403);
    }
    $actor = $rows[0];
    $world = (string) ($actor['position_world_id'] ?? '');
    $level = (int) ($actor['position_level_id'] ?? 0);
    $actor_h3 = strtolower((string) ($actor['position_h3'] ?? ''));
    try {
      $position = (new NativeRoomPositionResolver($this->database))->findTuple($campaign_id, $world, $level, $actor_h3);
      if ($position === NULL || $level !== 0 || $this->isEntityInActiveEncounter($campaign_id, $instance_id)) {
        return new JsonResponse([
          'success' => FALSE,
          'code' => 'district_generation_unavailable',
          'error' => 'Generation is unavailable for this actor or level.',
        ], 409);
      }
      $district = $this->nativeScope->resolveTargetH3DistrictForActor($campaign_id, $world, $level, $data['targetH3'], $actor_h3);
      $district_status = (string) ($district['status'] ?? '');
      if ($district_status === 'ready') {
        return new JsonResponse([
          'success' => TRUE,
          'district' => $district,
          'queued' => FALSE,
        ], 202);
      }
      $already_queued = in_array($district_status, ['loading', 'queued', 'generating'], TRUE);
      if ($already_queued) {
        return new JsonResponse(['success' => TRUE, 'district' => $district, 'queued' => TRUE], 202);
      }
      if ($district_status === 'failed'
        && ($district['retryable'] ?? FALSE) === TRUE
        && ($district['source_mode'] ?? NULL) === 'generated'
        && ($district['generation_path'] ?? NULL) === 'forest_level0') {
        $this->forestCaveDistrictQueue->retryFailed(
          $campaign_id,
          $world,
          $level,
          (string) ($district['h3_r10'] ?? ''),
        );
        $district = $this->nativeScope->resolveTargetH3DistrictForActor(
          $campaign_id,
          $world,
          $level,
          $data['targetH3'],
          $actor_h3,
        );
        return new JsonResponse([
          'success' => TRUE,
          'district' => $district,
          'queued' => TRUE,
          'retried' => TRUE,
        ], 202);
      }
      if ($district_status !== 'missing' || ($district['generation_required'] ?? FALSE) !== TRUE) {
        return new JsonResponse([
          'success' => FALSE,
          'code' => 'district_generation_ineligible',
          'error' => 'This district no longer requires generation.',
          'district' => $district,
        ], 409);
      }
      $this->forestCaveDistrictQueue->enqueueInitial(
        $campaign_id, $world, $district['h3_r10'], 'pickup-rocks:' . $world, 1,
        \Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue::POPULATION_RULE,
      );
      $district = $this->nativeScope->resolveTargetH3DistrictForActor($campaign_id, $world, $level, $data['targetH3'], $actor_h3);
      return new JsonResponse(['success' => TRUE, 'district' => $district], 202);
    }
    catch (\InvalidArgumentException $exception) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Invalid district target.'], 400);
    }
    catch (\Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException $exception) {
      return new JsonResponse(['success' => TRUE, 'message' => $exception->getMessage(), 'queued' => TRUE], 202);
    }
    catch (\Throwable $exception) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Unable to queue district generation.'], 503);
    }
  }

  /**
   * Determine whether an entity is a live combatant in an active encounter.
   *
   * Room-move (non-combat) requests must never be allowed to silently
   * reposition an entity that the encounter's own initiative order is
   * still authoritatively tracking; doing so desyncs the encounter state
   * from the character's persisted placement without any error surfaced
   * to the client, which previously manifested as drag/drop moves that
   * appeared to succeed in the UI but never reached combat resolution.
   */
  private function isEntityInActiveEncounter(int $campaign_id, string $instance_id): bool {
    $game_state = $this->runtimeStateStore->loadGameState($campaign_id);
    if (!is_array($game_state)) {
      return FALSE;
    }

    $phase = strtolower(trim((string) ($game_state['phase'] ?? '')));
    $encounter_id = (int) ($game_state['encounter_id'] ?? 0);
    $encounter_mode = strtolower(trim((string) ($game_state['encounter_context']['mode'] ?? '')));
    if ($phase !== 'encounter' || $encounter_id <= 0 || $encounter_mode === 'room_scene') {
      return FALSE;
    }

    foreach ((array) ($game_state['initiative_order'] ?? []) as $combatant) {
      if (!is_array($combatant)) {
        continue;
      }
      $entity_id = (string) ($combatant['entity_id'] ?? '');
      $is_defeated = (bool) ($combatant['is_defeated'] ?? FALSE);
      if ($entity_id === $instance_id && !$is_defeated) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * POST /api/campaign/{campaignId}/entity/spawn
   * 
   * Body: {
   *   "type": "npc|obstacle|trap|hazard|pc",
   *   "instanceId": "unique-instance-id",
   *   "characterId": 123 (optional, for pc; NPC sources use actor materialization),
   *   "locationType": "room|dungeon|tavern",
   *   "locationRef": "room-id-123",
   *   "stateData": { ... entity-specific state }
   * }
   * 
   * Runtime placement hot columns: position_h3, position_world_id, position_level_id.
   */
  public function spawnEntity(int $campaign_id, Request $request): JsonResponse {
    // Check campaign access.
    $access = $this->campaignAccessCheck->access($this->currentUser, $campaign_id);
    if (!$access->isAllowed()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Access denied to campaign',
      ], 403);
    }
    $mark('access');

    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Invalid JSON'], 400);
    }
    $mark('request_parse');

    // Validate required fields.
    if (empty($data['type'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'type is required'], 400);
    }
    if (empty($data['instanceId'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'instanceId is required'], 400);
    }
    $placement = is_array($data['stateData']['placement'] ?? NULL)
      ? $data['stateData']['placement']
      : [];
    $placement_h3 = strtolower(trim((string) ($placement['h3_index_res14'] ?? '')));
    if ($placement_h3 === '') {
      return new JsonResponse(['success' => FALSE, 'error' => 'placement.h3_index_res14 is required'], 400);
    }

    $type = $data['type'];
    $allowed_types = ['npc', 'obstacle', 'trap', 'hazard', 'pc'];
    if (!in_array($type, $allowed_types, TRUE)) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Invalid type. Allowed: ' . implode(', ', $allowed_types),
      ], 400);
    }

    $instance_id = $data['instanceId'];
    if ($type === 'npc' && isset($data['characterId'])
      && (!is_int($data['characterId']) || $data['characterId'] < 0)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'NPC characterId must be a nonnegative integer.'], 400);
    }
    $character_id = isset($data['characterId']) ? (int) $data['characterId'] : NULL;
    $state_data = $data['stateData'] ?? [];
    if (is_array($state_data) && array_key_exists('storyline_actor_source_hash', $state_data)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'A storyline source binding cannot be supplied when spawning an entity.'], 400);
    }
    if ($type === 'npc') {
      if (!is_string($instance_id) || trim($instance_id) === '' || trim($instance_id) !== $instance_id
        ) {
        return new JsonResponse(['success' => FALSE, 'error' => 'NPC identity must be a string.'], 400);
      }
      return $this->spawnNpc($campaign_id, $instance_id, $character_id, 'room', '', $state_data);
    }

    // Check if instance already exists.
    $existing = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $instance_id)
      ->execute()
      ->fetchField();

    if ($existing) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Entity with this instanceId already exists',
      ], 400);
    }

    // Insert entity.
    try {
      // Extract hot columns from state data for hybrid columnar storage.
      $hot_columns = $this->extractHotColumnsFromStateData($state_data, $location_ref);
      
      $id = $this->database->insert('dc_campaign_characters')
        ->fields([
          'campaign_id' => $campaign_id,
          'character_id' => $character_id ?? 0,
          'instance_id' => $instance_id,
          'type' => $type,
          'state_data' => json_encode($state_data, JSON_UNESCAPED_UNICODE),
          'default_locations' => NULL,
          'portrait' => NULL,
          'hp_current' => $hot_columns['hp_current'],
          'hp_max' => $hot_columns['hp_max'],
          'armor_class' => $hot_columns['armor_class'],
          'experience_points' => $hot_columns['experience_points'],
          'position_h3' => $hot_columns['position_h3'],
          'position_world_id' => $hot_columns['position_world_id'],
          'position_level_id' => $hot_columns['position_level_id'],
          'created' => time(),
          'updated' => time(),
        ])
        ->execute();

      return new JsonResponse([
        'success' => TRUE,
        'data' => [
          'id' => (int) $id,
          'campaignId' => $campaign_id,
          'type' => $type,
          'instanceId' => $instance_id,
          'characterId' => $character_id,
          'stateData' => $state_data,
        ],
      ], 201);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to spawn entity: ' . $e->getMessage(),
      ], 500);
    }
  }

  private function spawnNpc(int $campaign_id, string $instance_id, ?int $character_id, string $location_type, string $location_ref, mixed $state): JsonResponse {
    if (!is_array($state)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'stateData must be an object.'], 400);
    }
    if ($character_id !== NULL && $character_id !== 0) {
      return new JsonResponse(['success' => FALSE, 'error' => 'NPC spawn cannot use characterId; instantiate a canonical source through actor materialization.'], 409);
    }
    if (array_key_exists('_campaign_identity', $state) || array_key_exists('source_canonical_actor_version', $state)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'NPC spawn cannot supply actor identity metadata.'], 400);
    }
    $name = $state['name'] ?? NULL;
    if (!is_string($name) || trim($name) === '') {
      return new JsonResponse(['success' => FALSE, 'error' => 'NPC stateData.name is required.'], 400);
    }
    $transaction = $this->database->startTransaction();
    try {
      $hot = $this->extractHotColumnsFromStateData($state, $location_ref);
      $authority = $this->actorCommands ?? \Drupal::service('dungeoncrawler_content.actor_command_processor');
      if (!$authority instanceof ActorCommandProcessor) {
        throw new \LogicException('campaign_npc_actor_authority_unavailable');
      }
      $character = $state;
      $character['name'] = $name;
      $character['type'] = 'npc';
      $receipt = $authority->createPrepared('actor.campaign.create', [
        'campaign_id' => $campaign_id,
        'instance_id' => $instance_id,
        'type' => 'npc',
        'name' => $name,
        'level' => max(1, (int) ($state['level'] ?? 1)),
        'lifecycle_state' => 'campaign_npc',
        'is_active' => 1,
        'status' => 1,
        'hp_current' => $hot['hp_current'],
        'hp_max' => $hot['hp_max'],
        'armor_class' => $hot['armor_class'],
        'experience_points' => $hot['experience_points'],
        'position_h3' => $hot['position_h3'],
        'position_world_id' => $hot['position_world_id'],
        'position_level_id' => $hot['position_level_id'],
        'state_data' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'character_data' => json_encode($character, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      ], $this->currentUser);
      $id = (int) ($receipt['actor_row_id'] ?? 0);
      if ($id <= 0) {
        throw new \UnexpectedValueException('campaign_npc_actor_identity_invalid');
      }
      return new JsonResponse(['success' => TRUE, 'data' => [
        'id' => $id,
        'campaignId' => $campaign_id,
        'type' => 'npc',
        'instanceId' => $instance_id,
        'characterId' => $character_id,
        'locationType' => $location_type,
        'locationRef' => $location_ref,
        'stateData' => $state,
      ]], 201);
    }
    catch (\DomainException $exception) {
      $transaction->rollBack();
      $message = $exception->getMessage();
      if (str_starts_with($message, 'actor_campaign_instance_exists:')) {
        $message = 'Entity with this instanceId already exists';
      }
      return new JsonResponse(['success' => FALSE, 'error' => $message], 409);
    }
    catch (\InvalidArgumentException $exception) {
      $transaction->rollBack();
      $code = $exception->getCode();
      return new JsonResponse(['success' => FALSE, 'error' => $exception->getMessage()], $code >= 400 && $code < 500 ? $code : 400);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * POST /api/campaign/{campaignId}/entity/{instanceId}/move
   *
   * Native movement body: moveId, actorId, targetH3, path.
   * The server trusts the client-planned ordered H3 path.
   */
  public function moveEntity(int $campaign_id, string $instance_id, Request $request): JsonResponse {
     return $this->handleEntityMove($campaign_id, $instance_id, $request);
  }

   private function handleEntityMove(int $campaign_id, string $instance_id, Request $request): JsonResponse {
     $move_context = NULL;
     $movement_log = static function (string $level, string $message, array $extra = []) use (&$move_context): void {
       $variables = [];
       foreach (($move_context ?? []) + $extra as $key => $value) {
         $variables['@' . $key] = is_scalar($value)
           ? (string) $value
           : json_encode($value, JSON_UNESCAPED_SLASHES);
       }
       \Drupal::logger('dungeoncrawler_movement')->{$level}($message, $variables);
     };
    $stage_started = hrtime(TRUE);
    $timings = ['request_ms' => 0.0];
    $mark = function (string $stage) use (&$timings, &$stage_started): void {
      $now = hrtime(TRUE);
      $timings[$stage . '_ms'] = round(($now - $stage_started) / 1_000_000, 3);
      $stage_started = $now;
    };

    // Check campaign access.
    $access = $this->campaignAccessCheck->access($this->currentUser, $campaign_id);
    if (!$access->isAllowed()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Access denied to campaign',
      ], 403);
    }

    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Invalid JSON'], 400);
    }

    $location_type = (string) ($data['locationType'] ?? '');
    $location_ref = (string) ($data['locationRef'] ?? '');
    $new_state_data = is_array($data['stateData'] ?? NULL) ? $data['stateData'] : NULL;
    $target_h3 = NULL;
    $start_h3 = NULL;
    $dungeon_id = NULL;
    $delta_event = NULL;
    $movement_facing = NULL;
    $movement_orientation = NULL;
    if (array_key_exists('targetH3', $data)) {
      $expected_keys = ['moveId', 'actorId', 'targetH3', 'path', 'path_steps', 'destination', 'facing', 'orientation'];
      $unexpected_keys = array_values(array_diff(array_keys($data), $expected_keys));
      if ($unexpected_keys !== []
        || !is_string($data['moveId'] ?? NULL)
        || trim((string) $data['moveId']) === ''
        || !is_string($data['actorId'] ?? NULL)
        || trim((string) $data['actorId']) !== $instance_id
        || !is_string($data['targetH3'] ?? NULL)
        || trim((string) $data['targetH3']) === ''
        || !is_array($data['path'] ?? NULL)
        || $data['path'] === []
        || (array_key_exists('path_steps', $data) && !is_array($data['path_steps']))
        || (array_key_exists('facing', $data) && !is_int($data['facing']))
        || (array_key_exists('orientation', $data)
          && !in_array($data['orientation'], ['n', 'ne', 'se', 's', 'sw', 'nw'], TRUE))
        || (array_key_exists('destination', $data)
          && (!is_array($data['destination'])
            || !is_string($data['destination']['worldId'] ?? NULL)
            || trim((string) $data['destination']['worldId']) === ''
            || !is_int($data['destination']['levelId'] ?? NULL)
            || (array_key_exists('dungeonId', $data['destination'])
              && (!is_string($data['destination']['dungeonId'])
                || trim($data['destination']['dungeonId']) === ''))
            || (array_key_exists('roomId', $data['destination'])
              && (!is_string($data['destination']['roomId'])
                || trim($data['destination']['roomId']) === ''))
            || (array_key_exists('q', $data['destination'])
              && !is_int($data['destination']['q']))
            || (array_key_exists('r', $data['destination'])
              && !is_int($data['destination']['r']))))) {
        return new JsonResponse([
          'success' => FALSE,
          'code' => 'invalid_move',
          'error' => 'H3 movement requires moveId, actorId, targetH3, and a client-planned path.',
        ], 400);
      }
      $movement_facing = array_key_exists('facing', $data)
        ? ((int) $data['facing'] + 6) % 6
        : NULL;
      $movement_orientation = is_string($data['orientation'] ?? NULL)
        ? strtolower($data['orientation'])
        : NULL;
      $target_h3 = strtolower(trim($data['targetH3']));
      $start_h3 = '';
      $dungeon_id = NULL;
      $location_type = 'room';
      $move_context = [
        'move_id' => trim($data['moveId']),
        'campaign_id' => $campaign_id,
        'actor_id' => $instance_id,
        'start_h3' => $start_h3,
        'target_h3' => $target_h3,
        'dungeon_id' => '',
      ];
      $existing_move = $this->gameEventLogger?->findCommittedEvent($campaign_id, $move_context['move_id']);
      if ($existing_move !== NULL) {
        $delta = $existing_move['data'] ?? [];
        return new JsonResponse([
          'success' => TRUE,
          'data' => [
            'actorId' => $instance_id,
            'moveId' => $move_context['move_id'],
            'requestedTargetH3' => $target_h3,
            'targetH3' => (string) ($delta['to_h3'] ?? $target_h3),
            'mapId' => (string) ($delta['dungeon_id'] ?? ''),
            'districtR10' => (string) H3SpatialHelper::h3CellParent((string) ($delta['to_h3'] ?? $target_h3), 10),
            'worldId' => (string) ($delta['world_id'] ?? ''),
            'levelId' => (int) ($delta['level_id'] ?? 0),
            'path' => (array) ($delta['path'] ?? []),
            'delta' => $existing_move,
            'stateRevision' => (int) ($delta['state_revision'] ?? 0),
            'idempotentReplay' => TRUE,
            'stageTimingsMs' => [],
            'perceptionSync' => NULL,
          ],
        ]);
      }
      $movement_log(
        'notice',
        'Move accepted for processing: @move_id campaign=@campaign_id actor=@actor_id target=@target_h3',
      );
    }


    // Validate required fields.
    if ($location_type === '') {
      return new JsonResponse(['success' => FALSE, 'error' => 'locationType is required'], 400);
    }
    if ($target_h3 === NULL && $location_type === 'room') {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Native room movement requires targetH3; legacy q/r placement is not authority.',
      ], 400);
    }

    // Check if entity exists.
    $rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $instance_id)
      ->range(0, 2)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);

    if ($rows === []) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Entity not found',
      ], 404);
    }
    if (count($rows) !== 1 || $rows[0]['instance_id'] !== $instance_id) {
      return new JsonResponse(['success' => FALSE, 'error' => 'The entity identity is ambiguous or does not match exactly.'], 409);
    }
    $entity = $rows[0];

    if (!$this->canMoveEntity($campaign_id, $entity)) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'You are not allowed to move this actor.',
      ], 403);
    }

    if ($location_type === 'room' && $this->isEntityInActiveEncounter($campaign_id, $instance_id)) {
      return new JsonResponse([
        'success' => FALSE,
        'code' => 'active_encounter',
        'error' => 'This actor is an active combatant in an encounter and must move via the combat stride action, not a free room move.',
      ], 409);
    }

    // Update location and hot columns.
    try {
      if ($target_h3 !== NULL) {
        $requested_target_h3 = $target_h3;
        $authoritative_position = (new \Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver($this->database))
          ->findTuple(
            $campaign_id,
            (string) ($entity['position_world_id'] ?? ''),
            (int) ($entity['position_level_id'] ?? 0),
            strtolower((string) ($entity['position_h3'] ?? '')),
          );
        if (!is_array($authoritative_position)) {
          throw new \RuntimeException('The actor has no valid hex position.');
        }
        $start_h3 = strtolower((string) $authoritative_position['h3_index']);
        $dungeon_id = (string) $authoritative_position['dungeon_id'];
        $authoritative_position['id'] = (int) $entity['id'];
        $authoritative_position['instance_id'] = $instance_id;
        $authoritative_position['world_id'] = (string) ($entity['position_world_id'] ?? '');
        $authoritative_position['level_id'] = (int) ($entity['position_level_id'] ?? 0);
        $planned_route = $this->nativeMovement->planMove(
          $campaign_id,
          $instance_id,
          $target_h3,
          PHP_INT_MAX,
          $authoritative_position,
          'land',
          0,
          NULL,
          $data['path'],
          $data['destination'] ?? NULL,
          $data['path_steps'] ?? NULL,
        );
        if (isset($planned_route['error'])) {
          $code = (string) ($planned_route['code'] ?? 'invalid_route');
          $movement_log(
            'warning',
            'Move rejected by planner: @move_id campaign=@campaign_id actor=@actor_id code=@code error=@error',
            ['code' => $code, 'error' => (string) $planned_route['error']]
          );
          $planner_payload = [
            'success' => FALSE,
            'code' => $code,
            'error' => $planned_route['error'],
          ];
          foreach (['retryable', 'retryAfter', 'retryCursor', 'district'] as $extra_key) {
            if (array_key_exists($extra_key, $planned_route)) {
              $planner_payload[$extra_key] = $planned_route[$extra_key];
            }
          }
          $planner_status = match (TRUE) {
            str_starts_with($code, 'district_') && !empty($planned_route['retryable']) => 202,
            $code === 'district_blocked', str_starts_with($code, 'district_not_applicable'), str_ends_with($code, 'scope'), str_ends_with($code, 'position') => 409,
            $code === 'district_missing' => 404,
            default => 422,
          };
          if ($planner_status === 202) {
            $planner_retry_after = max(1, (int) ($planned_route['retryAfter'] ?? 2));
            $planner_headers = ['Retry-After' => (string) $planner_retry_after];
            $planner_payload['retryAfter'] = $planner_retry_after;
            return new JsonResponse($planner_payload, $planner_status, $planner_headers);
          }
          return new JsonResponse($planner_payload, $planner_status);
        }
        $mark('route_plan');
        foreach ((array) ($planned_route['stage_timings_ms'] ?? []) as $stage => $milliseconds) {
          $timings['plan_' . $stage] = (float) $milliseconds;
        }
        $destination = $planned_route['destination'];
        $destination_h3 = strtolower(trim((string) (
          $destination['h3_index_res14']
          ?? $destination['h3_index']
          ?? $target_h3
        )));
        if ($destination_h3 !== '') {
          $target_h3 = $destination_h3;
        }
        $native_position = $destination;
        $new_state_data = [
          'placement' => [
            'h3_index_res14' => (string) $target_h3,
            'world_id' => (string) ($native_position['world_id'] ?? ''),
            'level_id' => (int) ($native_position['level_id'] ?? 0),
            ...($movement_facing !== NULL ? ['facing' => $movement_facing] : []),
            ...($movement_orientation !== NULL ? ['orientation' => $movement_orientation] : []),
          ],
        ];
      }
      $update_fields = [
        'updated' => max(time(), (int) ($entity['updated'] ?? 0) + 1),
      ];
      // If stateData is provided, merge with existing and update hot columns.
      if ($new_state_data !== NULL && is_array($new_state_data)) {
        $existing_state = json_decode($entity['state_data'] ?? '{}', TRUE);
        if (!is_array($existing_state)) {
          $existing_state = [];
        }

        if (isset($existing_state['placement'], $new_state_data['placement'])
          && is_array($existing_state['placement']) && is_array($new_state_data['placement'])) {
          $new_state_data['placement'] = array_merge(
            $existing_state['placement'],
            $new_state_data['placement'],
          );
        }
        // Merge new state with existing state.
        $merged_state = array_merge($existing_state, $new_state_data);
        unset($merged_state['position']);
        $update_fields['state_data'] = json_encode($merged_state, JSON_UNESCAPED_UNICODE);

        if ($target_h3 !== NULL) {
          $update_fields['position_h3'] = $target_h3;
          $update_fields['position_world_id'] = (string) ($native_position['world_id'] ?? '');
          $update_fields['position_level_id'] = (int) ($native_position['level_id'] ?? 0);
        }
      }
      $response_path = array_values(array_map(
        static fn(array $step): string => strtolower((string) $step['h3_index_res14']),
        (array) ($planned_route['h3_path'] ?? [])
      ));
      $mark('path_project');
      $move_transaction = $this->database->startTransaction('campaign_entity_move');
      try {
        $updated = $this->database->update('dc_campaign_characters')
          ->fields($update_fields)
          ->condition('campaign_id', $campaign_id)
          ->condition('id', (int) $entity['id'])
          ->condition('position_h3', (string) ($entity['position_h3'] ?? ''))
          ->condition('updated', (int) ($entity['updated'] ?? 0))
          ->execute();
        if ($updated !== 1) {
          throw new \RuntimeException('Actor placement update failed.');
        }
        if ($this->gameEventLogger === NULL) {
          throw new \RuntimeException('game_event_logger_unavailable');
        }
        $move_revision = (int) $update_fields['updated'];
        $delta_event = $this->gameEventLogger->logCommittedEvent(
          $campaign_id,
          GameEventLogger::buildEvent(
            'actor_moved',
            'campaign',
            $instance_id,
            [
              'schema_version' => 'campaign-delta-v1',
              'delta_type' => 'actor_move',
              'idempotency_key' => (string) ($move_context['move_id'] ?? ''),
              'actor_id' => $instance_id,
              'from_h3' => $start_h3,
              'to_h3' => strtolower((string) $target_h3),
              'world_id' => (string) ($native_position['world_id'] ?? ''),
              'level_id' => (int) ($native_position['level_id'] ?? 0),
              'dungeon_id' => (string) ($native_position['dungeon_id'] ?? ''),
              'local_hex' => (array) ($native_position['local_hex'] ?? []),
              'path' => $response_path,
              'facing' => $movement_facing,
              'orientation' => $movement_orientation,
              'state_revision' => $move_revision,
            ],
          ),
        );
      }
      catch (\Throwable $exception) {
        $move_transaction->rollBack();
        throw $exception;
      }
      unset($move_transaction);
      $mark('persist');
      if ($target_h3 !== NULL) {
        $this->enqueueDistrictPrefetchAfterConfirmedPcMove(
          $campaign_id,
          (string) ($entity['type'] ?? ''),
          $start_h3,
          $target_h3,
          array_values(array_unique(array_merge([$start_h3], $response_path, [$target_h3]))),
          $native_position,
          $authoritative_position,
          $movement_log,
        );
      }
      $perception_sync = NULL;
      if ($this->actorPerceptionLifecycle !== NULL) {
        try {
          $sync = $this->actorPerceptionLifecycle->handlePositionChanged($campaign_id, [
            'moved_actor_ref' => $instance_id,
            'reason' => 'movement',
          ]);
          $perception_sync = [
            'changed_actor_refs' => array_keys((array) ($sync['changed'] ?? [])),
            'encounters' => (array) ($sync['encounters'] ?? []),
          ];
        }
        catch (\Throwable $perception_error) {
          $movement_log('warning', 'Perception sync failed after move: @move_id campaign=@campaign_id actor=@actor_id error=@error', [
            'move_id' => (string) ($move_context['move_id'] ?? ''),
            'error' => $perception_error->getMessage(),
          ]);
        }
      }
      if (
        $this->runtimeBootstrap !== NULL
        && $target_h3 !== NULL
        && (($entity['type'] ?? '') === 'pc')
      ) {
        try {
          $destination_tuple = (new \Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver($this->database))
            ->findTuple(
              $campaign_id,
              (string) ($native_position['world_id'] ?? ''),
              (int) ($native_position['level_id'] ?? 0),
              strtolower((string) $target_h3),
            );
          $runtime_state = $this->runtimeStateStore->loadGameState($campaign_id);
          $active_room_id = trim((string) (($runtime_state['active_room_id'] ?? '') ?: ($runtime_state['encounter_context']['room_id'] ?? '')));
          if (
            is_array($destination_tuple)
            && trim((string) ($destination_tuple['room_id'] ?? '')) !== ''
            && trim((string) $destination_tuple['room_id']) !== $active_room_id
          ) {
            $this->runtimeBootstrap->ensureRuntimeReady($campaign_id, (int) $entity['id']);
          }
        }
        catch (\Throwable $district_error) {
          $movement_log('warning', 'Active district rebind failed after move: @move_id campaign=@campaign_id actor=@actor_id error=@error', [
            'move_id' => (string) ($move_context['move_id'] ?? ''),
            'error' => $district_error->getMessage(),
          ]);
        }
      }
      $movement_log(
        'notice',
        'Move accepted: @move_id campaign=@campaign_id actor=@actor_id start=@start_h3 target=@target_h3 path_steps=@path_steps timings=@timings',
        [
          'path_steps' => count($response_path),
          'timings' => json_encode($timings, JSON_UNESCAPED_SLASHES),
        ]
      );
      return new JsonResponse([
        'success' => TRUE,
        'data' => [
          'actorId' => $instance_id,
          'moveId' => (string) ($move_context['move_id'] ?? ''),
          'requestedTargetH3' => (string) ($requested_target_h3 ?? $target_h3),
          'targetH3' => (string) $target_h3,
          'mapId' => (string) ($destination['dungeon_id'] ?? $authoritative_position['dungeon_id'] ?? ''),
          'districtR10' => (string) H3SpatialHelper::h3CellParent((string) $target_h3, 10),
          'worldId' => (string) ($native_position['world_id'] ?? ''),
          'levelId' => (int) ($native_position['level_id'] ?? 0),
          'path' => $response_path,
          'delta' => $delta_event ?? NULL,
          'stateRevision' => (int) ($update_fields['updated'] ?? 0),
          'stageTimingsMs' => $timings,
          'perceptionSync' => $perception_sync,
        ],
      ]);
    }
    catch (\Exception $e) {
      $movement_log(
        'error',
        'Move processing failed: @move_id campaign=@campaign_id actor=@actor_id error=@error trace=@trace',
        [
          'move_id' => 'unknown',
          'campaign_id' => $campaign_id,
          'actor_id' => $instance_id,
          'error' => $e->getMessage(),
          'trace' => substr($e->getTraceAsString(), 0, 12000),
        ]
      );
      if (str_starts_with($e->getMessage(), 'district_transition_loading:')) {
        $transition_retry_after = 2;
        return new JsonResponse([
          'success' => FALSE,
          'code' => 'district_loading',
          'error' => 'The destination district is loading. Try this move again shortly.',
          'retryable' => TRUE,
          'retryAfter' => $transition_retry_after,
        ], 202, ['Retry-After' => (string) $transition_retry_after]);
      }
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to move entity: ' . $e->getMessage(),
      ], 500);
    }
  }

  /**
   * Enqueues predictive R10 district prefetch after a confirmed PC move.
   *
   * Runs after the move transaction commits, so prefetch writes never block
   * or roll back the authoritative position update.
   *
   * @param list<string> $path_r14
   *   Confirmed R14 traversal cells in movement order.
   */
  private function enqueueDistrictPrefetchAfterConfirmedPcMove(
    int $campaign_id,
    string $type,
    string $start_h3,
    string $target_h3,
    array $path_r14,
    array $native_position,
    array $authoritative_position,
    callable $movement_log,
  ): void {
    if (strtolower(trim($type)) !== 'pc' || $this->districtPredictivePrefetch === NULL) {
      return;
    }
    $world_id = (string) ($native_position['world_id'] ?? $authoritative_position['world_id'] ?? '');
    $level_id = (int) ($native_position['level_id'] ?? $authoritative_position['level_id'] ?? 0);
    $path = array_values(array_filter(
      $path_r14,
      static fn($cell): bool => is_string($cell) && preg_match('/^[0-9a-f]{15}$/D', strtolower($cell)) === 1,
    ));
    if (
      $world_id !== (string) ($authoritative_position['world_id'] ?? '')
      || $level_id !== (int) ($authoritative_position['level_id'] ?? 0)
    ) {
      $path = [$target_h3];
    }
    if ($world_id === '' || $path === []) {
      return;
    }
    try {
      $this->districtPredictivePrefetch->prefetchAfterMovement(
        $campaign_id,
        $world_id,
        $level_id,
        $path,
      );
    }
    catch (\Throwable $exception) {
      $movement_log(
        'warning',
        'District prefetch after move failed: campaign=@campaign_id actor_start=@start_h3 actor_target=@target_h3 error=@error',
        ['error' => $exception->getMessage()]
      );
    }
  }

  /**
   * DELETE /api/campaign/{campaignId}/entity/{instanceId}
   */
  public function despawnEntity(int $campaign_id, string $instance_id): JsonResponse {
    // Check campaign access.
    $access = $this->campaignAccessCheck->access($this->currentUser, $campaign_id);
    if (!$access->isAllowed()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Access denied to campaign',
      ], 403);
    }

    try {
      $transaction = $this->database->startTransaction();
      try {
        $rows = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c', ['id', 'uuid', 'instance_id', 'type'])
          ->condition('campaign_id', $campaign_id)
          ->condition('instance_id', $instance_id)
          ->range(0, 2)
          ->forUpdate()
          ->execute()->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
          return new JsonResponse(['success' => FALSE, 'error' => 'Entity not found'], 404);
        }
        if (count($rows) !== 1 || $rows[0]['instance_id'] !== $instance_id) {
          return new JsonResponse(['success' => FALSE, 'error' => 'The entity identity is ambiguous or does not match exactly.'], 409);
        }
        $entity = $rows[0];
        if (($entity['type'] ?? NULL) !== 'npc' || !$this->actorCommands instanceof ActorCommandProcessor) {
          return new JsonResponse(['success' => FALSE, 'error' => 'This entity cannot be despawned through the actor authority.'], 409);
        }
        $this->actorCommands->deleteCampaignNpc(
          $campaign_id,
          (string) $entity['uuid'],
          $this->currentUser
        );
        return new JsonResponse(['success' => TRUE, 'message' => 'Entity despawned successfully']);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to despawn entity: ' . $e->getMessage(),
      ], 500);
    }
  }

  /**
   * Extract hot columns from entity state data for hybrid columnar storage.
   * 
   * Implements the pattern documented in SCHEMA_MAPPING.md:
   * - Hot columns enable fast indexed queries on runtime entity state
   * - Values extracted from stateData JSON payload
   * - Supports both legacy (hp, maxHp) and schema (hit_points.current/max) formats
   * 
   * @param array $state_data
   *   Entity state data from spawn/update request.
   * @param string $location_ref
   */
  private function extractHotColumnsFromStateData(array $state_data, string $location_ref = ''): array {
    // Extract hit points (support both formats).
    $hp_current = 0;
    $hp_max = 0;
    
    if (isset($state_data['hit_points']) && is_array($state_data['hit_points'])) {
      // entity_instance.schema.json format: {hit_points: {current, max}}
      $hp_current = (int) ($state_data['hit_points']['current'] ?? 0);
      $hp_max = (int) ($state_data['hit_points']['max'] ?? 0);
    }
    elseif (isset($state_data['hp']) || isset($state_data['maxHp'])) {
      // Legacy API format: {hp, maxHp}
      $hp_max = (int) ($state_data['maxHp'] ?? 0);
      $hp_current = (int) ($state_data['hp'] ?? $hp_max);
    }
    
    // Extract armor class.
    $armor_class = (int) ($state_data['armor_class'] ?? $state_data['ac'] ?? 10);
    
    // Extract experience points.
    $experience_points = (int) ($state_data['experience_points'] ?? $state_data['xp'] ?? 0);
    
    $position_h3 = strtolower(trim((string) (
      $state_data['placement']['h3_index_res14']
      ?? $state_data['position']['h3_index_res14']
      ?? ''
    )));
    $position_world_id = trim((string) ($state_data['placement']['world_id'] ?? ''));
    $position_level_id = is_numeric($state_data['placement']['level_id'] ?? NULL)
      ? (int) $state_data['placement']['level_id']
      : 0;
    
    return [
      'hp_current' => $hp_current,
      'hp_max' => $hp_max,
      'armor_class' => $armor_class,
      'experience_points' => $experience_points,
      'position_h3' => $position_h3,
      'position_world_id' => $position_world_id,
      'position_level_id' => $position_level_id,
    ];
  }

  /**
   * Enforce actor-scoped movement authority for room drag/drop moves.
   */
  private function canMoveEntity(int $campaign_id, array $entity): bool {
    $uid = (int) $this->currentUser->id();
    if ($uid <= 0) {
      return FALSE;
    }
    if ($this->currentUser->hasPermission('administer dungeoncrawler content')) {
      return TRUE;
    }

    $campaign_access = $this->campaignAuthorization->buildCampaignAccessContext($campaign_id, $uid);
    $current_mode = strtolower(trim((string) ($campaign_access['current_mode'] ?? 'player')));
    if ($current_mode === 'gm' && !empty($campaign_access['can_use_gm_mode'])) {
      return TRUE;
    }

    if (strtolower(trim((string) ($entity['type'] ?? ''))) !== 'pc') {
      $state_data = json_decode((string) ($entity['state_data'] ?? '{}'), TRUE);
      $metadata = [];
      if (is_array($state_data)) {
        $metadata = is_array($state_data['metadata'] ?? NULL)
          ? $state_data['metadata']
          : (is_array($state_data['state']['metadata'] ?? NULL) ? $state_data['state']['metadata'] : []);
      }
      $follower_kind = strtolower(trim((string) ($metadata['follower_kind'] ?? ($metadata['bond_contract']['follower_kind'] ?? ''))));
      if ($follower_kind === '') {
        return FALSE;
      }

      $owner_source_character_id = isset($metadata['owner_source_character_id']) && is_numeric($metadata['owner_source_character_id'])
        ? (int) $metadata['owner_source_character_id']
        : (isset($metadata['bond_contract']['owner_source_character_id']) && is_numeric($metadata['bond_contract']['owner_source_character_id'])
          ? (int) $metadata['bond_contract']['owner_source_character_id']
          : 0);
      $owner_character_id = isset($metadata['owner_character_id']) && is_numeric($metadata['owner_character_id'])
        ? (int) $metadata['owner_character_id']
        : (isset($metadata['bond_contract']['owner_character_id']) && is_numeric($metadata['bond_contract']['owner_character_id'])
          ? (int) $metadata['bond_contract']['owner_character_id']
          : 0);
      foreach ((array) ($campaign_access['playable_principals'] ?? []) as $principal) {
        if (!is_array($principal)) {
          continue;
        }
        $principal_character_id = isset($principal['character_id']) && is_numeric($principal['character_id']) ? (int) $principal['character_id'] : 0;
        if ($principal_character_id > 0 && ($principal_character_id === $owner_source_character_id || $principal_character_id === $owner_character_id)) {
          return TRUE;
        }
      }

      return FALSE;
    }

    $entity_uid = isset($entity['uid']) && is_numeric($entity['uid']) ? (int) $entity['uid'] : 0;
    if ($entity_uid > 0 && $entity_uid === $uid) {
      return TRUE;
    }

    $entity_character_id = isset($entity['character_id']) && is_numeric($entity['character_id']) ? (int) $entity['character_id'] : 0;
    $entity_instance_id = trim((string) ($entity['instance_id'] ?? ''));
    foreach ((array) ($campaign_access['playable_principals'] ?? []) as $principal) {
      if (!is_array($principal)) {
        continue;
      }
      $principal_character_id = isset($principal['character_id']) && is_numeric($principal['character_id']) ? (int) $principal['character_id'] : 0;
      $principal_instance_id = trim((string) ($principal['instance_id'] ?? ''));
      if (($entity_character_id > 0 && $principal_character_id === $entity_character_id) || ($entity_instance_id !== '' && $principal_instance_id === $entity_instance_id)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Load the owning dungeon, or the latest dungeon for legacy movement.
   */
  private function loadCampaignDungeonRecord(int $campaign_id, ?string $dungeon_id): ?array {
    $query = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id);
    if ($dungeon_id !== NULL) {
      $query->condition('dungeon_id', $dungeon_id);
    }
    else {
      $query->orderBy('updated', 'DESC');
    }
    $record = $query->range(0, 1)->execute()->fetchAssoc();

    return is_array($record) ? $record : NULL;
  }

  /**
   * Persist dungeon_data JSON after hazard-state mutation.
   */
  private function persistCampaignDungeonPayload(int $row_id, array $dungeon_data): void {
    $this->database->update('dc_campaign_maps')
      ->fields([
        'dungeon_data' => json_encode($dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'updated' => time(),
      ])
      ->condition('id', $row_id)
      ->execute();
  }

  /**
   * Resolve passive hazard triggers for in-room movement placement.
   *
   * @param array<string, mixed> $dungeon_data
   * @return array<int, array<string, mixed>>
   */
  private function resolvePassiveRoomMovementHazardEvents(array &$dungeon_data, string $room_id, int $q, int $r): array {
    if (!is_array($dungeon_data['entities'] ?? NULL)) {
      return [];
    }

    $events = [];
    foreach ($dungeon_data['entities'] as &$entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity_type = strtolower(trim((string) ($entity['entity_type'] ?? $entity['type'] ?? '')));
      if ($entity_type !== 'hazard') {
        continue;
      }
      $entity_room_id = trim((string) ($entity['placement']['room_id'] ?? ''));
      if ($entity_room_id !== $room_id) {
        continue;
      }
      $hex = is_array($entity['placement']['hex'] ?? NULL) ? $entity['placement']['hex'] : [];
      if (!is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        continue;
      }
      if ((int) $hex['q'] !== $q || (int) $hex['r'] !== $r) {
        continue;
      }

      $trigger_type = strtolower(trim((string) ($entity['trigger']['type'] ?? 'passive')));
      if ($trigger_type !== 'passive') {
        continue;
      }

      $trigger_result = $this->hazardService->triggerHazard($entity);
      if (!empty($trigger_result['triggered'])) {
        $events[] = [
          'type' => 'hazard_triggered',
          'instance_id' => (string) ($entity['instance_id'] ?? $entity['id'] ?? ''),
          'name' => (string) ($entity['name'] ?? 'Hazard'),
          'room_id' => $room_id,
          'hex' => ['q' => $q, 'r' => $r],
          'effect' => is_array($trigger_result['effect'] ?? NULL) ? $trigger_result['effect'] : [],
        ];
      }
    }
    unset($entity);

    return $events;
  }

  /**
   * Resolve terrain-based movement hazards (for example lava hex entry).
   *
   * @param array<string, mixed> $dungeon_data
   * @return array<string, mixed>|null
   */
  private function resolveTerrainMovementHazardEvent(array $dungeon_data, string $room_id, int $q, int $r): ?array {
    $terrain = $this->resolveRoomHexTerrainType($dungeon_data, $room_id, $q, $r);
    if ($terrain === '') {
      return NULL;
    }

    if (str_contains($terrain, 'lava')) {
      return [
        'type' => 'hazard_triggered',
        'instance_id' => 'terrain:lava',
        'name' => 'Lava',
        'room_id' => $room_id,
        'hex' => ['q' => $q, 'r' => $r],
        'effect' => [
          'description' => 'Molten terrain scorches the creature.',
          'damage' => 6,
          'damage_type' => 'fire',
          'resolved_damage' => 6,
        ],
      ];
    }

    return NULL;
  }

  /**
   * Resolve room-hex terrain label from dungeon payload.
   */
  private function resolveRoomHexTerrainType(array $dungeon_data, string $room_id, int $q, int $r): string {
    $room_nodes = [];
    if (is_array($dungeon_data['rooms'][$room_id] ?? NULL)) {
      $room_nodes[] = $dungeon_data['rooms'][$room_id];
    }
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room_node) {
      if (!is_array($room_node)) {
        continue;
      }
      $candidate_room_id = trim((string) ($room_node['room_id'] ?? $room_node['id'] ?? ''));
      if ($candidate_room_id === $room_id) {
        $room_nodes[] = $room_node;
      }
    }

    foreach ($room_nodes as $room_node) {
      foreach ((array) ($room_node['hexes'] ?? []) as $room_hex) {
        if (!is_array($room_hex)) {
          continue;
        }
        if (!is_numeric($room_hex['q'] ?? NULL) || !is_numeric($room_hex['r'] ?? NULL)) {
          continue;
        }
        if ((int) $room_hex['q'] !== $q || (int) $room_hex['r'] !== $r) {
          continue;
        }
        $terrain = strtolower(trim((string) ($room_hex['terrain_type'] ?? $room_hex['terrain'] ?? $room_hex['tile_type'] ?? '')));
        if ($terrain !== '') {
          return $terrain;
        }
      }
    }

    return '';
  }

  /**
   * Resolve aggregate damage from movement-triggered hazard events.
   *
   * @param array<int, array<string, mixed>> $hazard_events
   */
  private function resolveTotalHazardDamage(array &$hazard_events): int {
    $total = 0;
    foreach ($hazard_events as &$event) {
      if (!is_array($event)) {
        continue;
      }
      $effect = is_array($event['effect'] ?? NULL) ? $event['effect'] : [];
      $resolved_damage = $this->resolveHazardDamageValue($effect['damage'] ?? NULL);
      if ($resolved_damage <= 0) {
        continue;
      }
      $total += $resolved_damage;
      $effect['resolved_damage'] = $resolved_damage;
      $event['effect'] = $effect;
    }
    unset($event);

    return max(0, $total);
  }

  /**
   * Parse hazard damage value from numeric/scalar dice expressions.
   */
  private function resolveHazardDamageValue($damage): int {
    if (is_int($damage) || is_float($damage)) {
      return max(0, (int) floor((float) $damage));
    }
    if (!is_string($damage)) {
      return 0;
    }
    $trimmed = trim($damage);
    if ($trimmed === '') {
      return 0;
    }
    if (preg_match('/^\d+$/', $trimmed) === 1) {
      return (int) $trimmed;
    }
    if (preg_match('/^(\d+)d(\d+)(?:\s*([+-])\s*(\d+))?/i', $trimmed, $matches) === 1) {
      $dice_count = max(1, (int) ($matches[1] ?? 1));
      $die_sides = max(2, (int) ($matches[2] ?? 2));
      $modifier_sign = (string) ($matches[3] ?? '+');
      $modifier_value = (int) ($matches[4] ?? 0);
      $total = 0;
      for ($i = 0; $i < $dice_count; $i++) {
        $total += random_int(1, $die_sides);
      }
      $total += ($modifier_sign === '-') ? -$modifier_value : $modifier_value;
      return max(0, $total);
    }
    return 0;
  }

  /**
   * Apply damage to available HP fields in state payload.
   */
  private function applyDamageToStateData(array &$state_data, int $damage): int {
    if ($damage <= 0) {
      return 0;
    }
    $current_hp = $this->extractCurrentHpFromStateData($state_data);
    if ($current_hp <= 0) {
      return 0;
    }

    $next_hp = max(0, $current_hp - $damage);
    if (is_array($state_data['hit_points'] ?? NULL)) {
      $state_data['hit_points']['current'] = $next_hp;
    }
    if (isset($state_data['hp'])) {
      $state_data['hp'] = $next_hp;
    }
    if (is_array($state_data['resources']['hitPoints'] ?? NULL)) {
      $state_data['resources']['hitPoints']['current'] = $next_hp;
    }
    if (is_array($state_data['state']['hit_points'] ?? NULL)) {
      $state_data['state']['hit_points']['current'] = $next_hp;
    }
    if (is_array($state_data['state']['resources']['hitPoints'] ?? NULL)) {
      $state_data['state']['resources']['hitPoints']['current'] = $next_hp;
    }
    if (is_array($state_data['metadata']['stats'] ?? NULL)) {
      $state_data['metadata']['stats']['currentHp'] = $next_hp;
    }
    if (is_array($state_data['state']['metadata']['stats'] ?? NULL)) {
      $state_data['state']['metadata']['stats']['currentHp'] = $next_hp;
    }

    return max(0, $current_hp - $next_hp);
  }

  /**
   * Extract current HP from common runtime state-data shapes.
   */
  private function extractCurrentHpFromStateData(array $state_data): int {
    $candidates = [
      $state_data['hit_points']['current'] ?? NULL,
      $state_data['resources']['hitPoints']['current'] ?? NULL,
      $state_data['state']['hit_points']['current'] ?? NULL,
      $state_data['state']['resources']['hitPoints']['current'] ?? NULL,
      $state_data['metadata']['stats']['currentHp'] ?? NULL,
      $state_data['state']['metadata']['stats']['currentHp'] ?? NULL,
      $state_data['hp'] ?? NULL,
    ];
    foreach ($candidates as $candidate) {
      if (is_numeric($candidate)) {
        return max(0, (int) $candidate);
      }
    }
    return 0;
  }

  /**
   * GET /api/campaign/{campaignId}/entities
   * 
   * Query params: locationType, locationRef, type (all optional filters)
   */
  public function listEntities(int $campaign_id, Request $request): JsonResponse {
    // Check campaign access.
    $access = $this->campaignAccessCheck->access($this->currentUser, $campaign_id);
    if (!$access->isAllowed()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Access denied to campaign',
      ], 403);
    }

    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id);


    $type = $request->query->get('type');
    if ($type) {
      $query->condition('type', $type);
    }

    try {
      $results = $query->execute()->fetchAll();
      
      $entities = [];
      foreach ($results as $entity) {
        $state_data = json_decode($entity->state_data ?? '{}', TRUE);
        if (!is_array($state_data)) {
          $state_data = [];
        }

        $entities[] = [
          'id' => (int) $entity->id,
          'campaignId' => (int) $entity->campaign_id,
          'type' => $entity->type,
          'instanceId' => $entity->instance_id,
          'characterId' => (int) $entity->character_id,
          'stateData' => $state_data,
        ];
      }

      return new JsonResponse([
        'success' => TRUE,
        'data' => $entities,
        'count' => count($entities),
      ]);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to list entities: ' . $e->getMessage(),
      ], 500);
    }
  }

}
