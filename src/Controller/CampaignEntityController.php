<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Access\CampaignAccessCheck;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\HazardService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\StorylineActorSourceBindingStorage;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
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
      $container->get('dungeoncrawler_content.actor_command_processor')
    );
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
   * Hot columns (hp_current, hp_max, armor_class, experience_points, 
   * position_q, position_r, last_room_id) are extracted from stateData
   * for query optimization per hybrid columnar storage pattern.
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

    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Invalid JSON'], 400);
    }

    // Validate required fields.
    if (empty($data['type'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'type is required'], 400);
    }
    if (empty($data['instanceId'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'instanceId is required'], 400);
    }
    if (empty($data['locationType'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'locationType is required'], 400);
    }
    if (empty($data['locationRef'])) {
      return new JsonResponse(['success' => FALSE, 'error' => 'locationRef is required'], 400);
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
    $location_type = $data['locationType'];
    $location_ref = $data['locationRef'];
    $state_data = $data['stateData'] ?? [];
    if (is_array($state_data) && array_key_exists('storyline_actor_source_hash', $state_data)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'A storyline source binding cannot be supplied when spawning an entity.'], 400);
    }
    if ($type === 'npc') {
      if (!is_string($instance_id) || trim($instance_id) === '' || trim($instance_id) !== $instance_id
        || !is_string($location_type) || !is_string($location_ref)) {
        return new JsonResponse(['success' => FALSE, 'error' => 'NPC identity and location must be strings.'], 400);
      }
      return $this->spawnNpc($campaign_id, $instance_id, $character_id, $location_type, $location_ref, $state_data);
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
          'location_type' => $location_type,
          'location_ref' => $location_ref,
          'state_data' => json_encode($state_data, JSON_UNESCAPED_UNICODE),
          'default_locations' => NULL,
          'portrait' => NULL,
          'hp_current' => $hot_columns['hp_current'],
          'hp_max' => $hot_columns['hp_max'],
          'armor_class' => $hot_columns['armor_class'],
          'experience_points' => $hot_columns['experience_points'],
          'position_q' => $hot_columns['position_q'],
          'position_r' => $hot_columns['position_r'],
          'last_room_id' => $hot_columns['last_room_id'],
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
          'locationType' => $location_type,
          'locationRef' => $location_ref,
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
        'location_type' => $location_type,
        'location_ref' => $location_ref,
        'is_active' => 1,
        'status' => 1,
        'hp_current' => $hot['hp_current'],
        'hp_max' => $hot['hp_max'],
        'armor_class' => $hot['armor_class'],
        'experience_points' => $hot['experience_points'],
        'position_q' => $hot['position_q'],
        'position_r' => $hot['position_r'],
        'last_room_id' => $hot['last_room_id'],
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
   * Body: {
   *   "locationType": "room|dungeon|tavern",
   *   "locationRef": "room-id-456",
   *   "stateData": { ... optional updated state including position }
   * }
   * Native movement may instead supply only "targetH3"; its placement is
   * resolved from the server's loaded scope.
   * 
   * Updates location and position hot columns (position_q, position_r, last_room_id)
   * if position data is provided in stateData.
   */
  public function moveEntity(int $campaign_id, string $instance_id, Request $request): JsonResponse {
    $transaction = $this->database->startTransaction();
    try {
      return $this->moveEntityInTransaction($campaign_id, $instance_id, $request, $transaction);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

  private function moveEntityInTransaction(int $campaign_id, string $instance_id, Request $request, Transaction $transaction): JsonResponse {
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
    $legacy_missing_coordinates = FALSE;
    $target_h3 = NULL;
    if (array_key_exists('targetH3', $data)) {
      if (!is_string($data['targetH3']) || trim($data['targetH3']) === ''
        || isset($data['stateData']) || ($location_type !== '' && $location_type !== 'room')) {
        return new JsonResponse(['success' => FALSE, 'error' => 'H3 movement requires only a target hex.'], 400);
      }
      $target_h3 = strtolower(trim($data['targetH3']));
      $location_type = 'room';
    }

    // Backward compatibility for the existing hexmap room-transition payload.
    if (($location_type === '' || $location_ref === '') && !empty($data['room_id'])) {
      $location_type = 'room';
      $location_ref = (string) $data['room_id'];
      $legacy_missing_coordinates = !isset($data['q'], $data['r'])
        || !is_int($data['q']) || !is_int($data['r']);
      $placement_state = [
        'placement' => [
          'room_id' => $location_ref,
          'hex' => [
            'q' => (int) ($data['q'] ?? 0),
            'r' => (int) ($data['r'] ?? 0),
          ],
        ],
      ];
      $new_state_data = is_array($new_state_data)
        ? array_replace_recursive($new_state_data, $placement_state)
        : $placement_state;
    }

    // Validate required fields.
    if ($location_type === '') {
      return new JsonResponse(['success' => FALSE, 'error' => 'locationType is required'], 400);
    }
    if ($location_ref === '' && $target_h3 === NULL) {
      return new JsonResponse(['success' => FALSE, 'error' => 'locationRef is required'], 400);
    }

    if ($location_type === 'room') {
      $this->nativeMovement->lockActiveActors($campaign_id);
    }

    // Check if entity exists.
    $rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $instance_id)
      ->range(0, 2)
      ->forUpdate()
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
        'error' => 'This actor is an active combatant in an encounter and must move via the combat stride action, not a free room move.',
      ], 409);
    }

    $current_state = json_decode((string) ($entity['state_data'] ?? '{}'), TRUE);
    try {
      \Drupal\dungeoncrawler_content\Service\Actor\CampaignActorIdentityResolver::preserveRuntimeIdentity(
        is_array($current_state) ? $current_state : [], $new_state_data ?? []
      );
    }
    catch (\DomainException $exception) {
      return new JsonResponse(['success' => FALSE, 'error' => $exception->getMessage()], 409);
    }

    // Update location and hot columns.
    try {
      $planned_route = NULL;
      if ($target_h3 !== NULL) {
        $planned_route = $this->nativeMovement->planMove($campaign_id, $instance_id, $target_h3, PHP_INT_MAX);
        if (isset($planned_route['error'])) {
          $transaction->rollBack();
          return new JsonResponse(['success' => FALSE, 'error' => $planned_route['error']], 422);
        }
        $destination = $planned_route['destination'];
        $location_ref = $destination['room_id'];
        $new_state_data = [
          'placement' => [
            'room_id' => $location_ref,
            'hex' => $destination['local_hex'],
          ],
        ];
      }
      $existing_state = json_decode((string) ($entity['state_data'] ?? ''), TRUE);
      (new StorylineActorSourceBindingStorage($this->database))->validateStateMarkers(
        (int) $entity['id'],
        is_array($existing_state) ? $existing_state : [],
        $new_state_data ?? [],
        (string) $entity['id'],
      );
      $update_fields = [
        'location_type' => $location_type,
        'location_ref' => $location_ref,
        'updated' => time(),
      ];
      $hazard_events = [];
      $native_position = NULL;

      $placement_hex = $new_state_data['placement']['hex'] ?? NULL;
      $state_position = $new_state_data['position'] ?? NULL;
      $has_room_coordinates = is_array($placement_hex)
        && (array_key_exists('q', $placement_hex) || array_key_exists('r', $placement_hex))
        || is_array($state_position)
        && (array_key_exists('q', $state_position) || array_key_exists('r', $state_position));
      if ($location_type === 'room' && (!$has_room_coordinates || $legacy_missing_coordinates)) {
        (new NativeRoomPositionResolver($this->database))->resolve($campaign_id, $location_ref, NULL, NULL);
      }
      
      // If stateData is provided, merge with existing and update hot columns.
      if ($new_state_data !== NULL && is_array($new_state_data)) {
        $existing_state = json_decode($entity['state_data'] ?? '{}', TRUE);
        if (!is_array($existing_state)) {
          $existing_state = [];
        }
        
        // Merge new state with existing state.
        $merged_state = array_merge($existing_state, $new_state_data);
        $update_fields['state_data'] = json_encode($merged_state, JSON_UNESCAPED_UNICODE);
        
        // Extract and update position hot columns if position data is provided.
        $hot_columns = $this->extractHotColumnsFromStateData($new_state_data, $location_ref);
        $has_explicit_position = is_array($new_state_data['placement']['hex'] ?? NULL)
          && (array_key_exists('q', $new_state_data['placement']['hex']) || array_key_exists('r', $new_state_data['placement']['hex']))
          || is_array($new_state_data['position'] ?? NULL)
          && (array_key_exists('q', $new_state_data['position']) || array_key_exists('r', $new_state_data['position']));

        // Update position columns when new position data was provided (including 0,0).
        if ($has_explicit_position || $hot_columns['position_q'] !== 0 || $hot_columns['position_r'] !== 0) {
          $update_fields['position_q'] = $hot_columns['position_q'];
          $update_fields['position_r'] = $hot_columns['position_r'];
        }

        if ($location_type === 'room' && $has_explicit_position) {
          $position = $new_state_data['placement']['hex'] ?? $new_state_data['position'] ?? NULL;
          if (!is_array($position) || !is_int($position['q'] ?? NULL) || !is_int($position['r'] ?? NULL)) {
            throw new \InvalidArgumentException('Room movement requires integer q and r coordinates.');
          }
          $placement_room = $new_state_data['placement']['room_id'] ?? $location_ref;
          if ($placement_room !== $location_ref) {
            throw new \InvalidArgumentException('Room movement placement does not match the target room.');
          }
          $native_position = (new NativeRoomPositionResolver($this->database))->resolveWithDungeon($campaign_id, $location_ref, $position['q'], $position['r']);
          if ($native_position !== NULL) {
            $room_state = $this->roomState->getState($campaign_id, $location_ref, FALSE);
            $layout_data = $this->database->select('dc_campaign_rooms', 'r')
              ->fields('r', ['layout_data'])
              ->condition('campaign_id', $campaign_id)
              ->condition('room_id', $location_ref)
              ->execute()->fetchField();
            $layout = json_decode((string) $layout_data, TRUE, 512, JSON_THROW_ON_ERROR);
            $hexes = array_values(array_filter((array) ($layout['hexes'] ?? []), static fn($hex): bool =>
              is_array($hex) && ($hex['q'] ?? NULL) === $position['q'] && ($hex['r'] ?? NULL) === $position['r']));
            if (count($hexes) !== 1 || !RoomStateService::isHexVisible(
              $room_state['state'],
              $location_ref,
              $location_ref === (string) $entity['location_ref'],
              $hexes[0]
            )) {
              $transaction->rollBack();
              return new JsonResponse(['success' => FALSE, 'error' => 'The destination hex is not visible.'], 422);
            }
            $route = $planned_route ?? $this->nativeMovement->planMove($campaign_id, $instance_id, $native_position['h3_index'], PHP_INT_MAX);
            if (isset($route['error'])) {
              $transaction->rollBack();
              return new JsonResponse(['success' => FALSE, 'error' => $route['error']], 422);
            }
            $destination = $route['destination'];
            $location_ref = $destination['room_id'];
            $position = $destination['local_hex'];
            $native_position = [
              'h3_index' => $destination['h3_index_res14'],
              'dungeon_id' => $destination['dungeon_id'],
            ];
            $native_h3 = $destination['h3_index_res14'];
            $update_fields['location_ref'] = $location_ref;
            $update_fields['position_q'] = $position['q'];
            $update_fields['position_r'] = $position['r'];
            $update_fields['position_h3'] = $native_h3;
            $update_fields['last_room_id'] = $location_ref;
            if (isset($merged_state['placement']) && is_array($merged_state['placement'])) {
              $merged_state['placement']['room_id'] = $location_ref;
              $merged_state['placement']['h3_index_res14'] = $native_h3;
              if (array_key_exists('h3_index', $merged_state['placement'])) {
                $merged_state['placement']['h3_index'] = $native_h3;
              }
            }
            if (isset($merged_state['placement']['hex']) && is_array($merged_state['placement']['hex'])) {
              $merged_state['placement']['hex']['q'] = $position['q'];
              $merged_state['placement']['hex']['r'] = $position['r'];
              $merged_state['placement']['hex']['h3_index_res14'] = $native_h3;
              if (array_key_exists('h3_index', $merged_state['placement']['hex'])) {
                $merged_state['placement']['hex']['h3_index'] = $native_h3;
              }
            }
            if (isset($merged_state['position']) && is_array($merged_state['position'])) {
              $merged_state['position']['q'] = $position['q'];
              $merged_state['position']['r'] = $position['r'];
              $merged_state['position']['h3_index_res14'] = $native_h3;
              if (array_key_exists('h3_index', $merged_state['position'])) {
                $merged_state['position']['h3_index'] = $native_h3;
              }
            }
            $update_fields['state_data'] = json_encode($merged_state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
          }
        }
        
        // Update last_room_id if a room location is provided.
        if (!isset($update_fields['last_room_id']) && !empty($hot_columns['last_room_id'])) {
          $update_fields['last_room_id'] = $hot_columns['last_room_id'];
        }
        
        // Update other hot columns if provided.
        if ($hot_columns['hp_current'] !== 0 || $hot_columns['hp_max'] !== 0) {
          $update_fields['hp_current'] = $hot_columns['hp_current'];
          $update_fields['hp_max'] = $hot_columns['hp_max'];
        }
        if ($hot_columns['armor_class'] !== 10) {
          $update_fields['armor_class'] = $hot_columns['armor_class'];
        }
        if ($hot_columns['experience_points'] !== 0) {
          $update_fields['experience_points'] = $hot_columns['experience_points'];
        }
      }
      
      if ($location_type === 'room' && isset($update_fields['position_q'], $update_fields['position_r'])) {
        $this->runtimeStateStore->synchronizeRoomScenePosition(
          $campaign_id,
          $instance_id,
          $location_ref,
          (int) $update_fields['position_q'],
          (int) $update_fields['position_r'],
        );
      }
      $this->database->update('dc_campaign_characters')
        ->fields($update_fields)
        ->condition('campaign_id', $campaign_id)
        ->condition('id', (int) $entity['id'])
        ->execute();

      // Resolve passive room hazard triggers when movement targets a room hex.
      $moved_q = isset($update_fields['position_q']) ? (int) $update_fields['position_q'] : NULL;
      $moved_r = isset($update_fields['position_r']) ? (int) $update_fields['position_r'] : NULL;
      if ($location_type === 'room' && $moved_q !== NULL && $moved_r !== NULL) {
        $dungeon_record = $this->loadCampaignDungeonRecord($campaign_id, $native_position['dungeon_id'] ?? NULL);
        if ($native_position !== NULL && $dungeon_record === NULL) {
          throw new \RuntimeException(sprintf('Campaign %d destination dungeon %s is missing.', $campaign_id, $native_position['dungeon_id']));
        }
        if ($dungeon_record !== NULL && is_numeric($dungeon_record['id'] ?? NULL)) {
          $dungeon_data = json_decode((string) ($dungeon_record['dungeon_data'] ?? '{}'), TRUE);
          if (is_array($dungeon_data)) {
            $hazard_events = $this->resolvePassiveRoomMovementHazardEvents(
              $dungeon_data,
              $location_ref,
              $moved_q,
              $moved_r
            );
            $terrain_hazard = $this->resolveTerrainMovementHazardEvent(
              $dungeon_data,
              $location_ref,
              $moved_q,
              $moved_r
            );
            if ($terrain_hazard !== NULL) {
              $hazard_events[] = $terrain_hazard;
            }
            if ($hazard_events !== []) {
              $this->persistCampaignDungeonPayload((int) $dungeon_record['id'], $dungeon_data);
            }
          }
        }
      }

      // Return updated entity data.
      $state_data = json_decode($update_fields['state_data'] ?? $entity['state_data'] ?? '{}', TRUE);
      if (!is_array($state_data)) {
        $state_data = [];
      }
      $hazard_damage = $this->resolveTotalHazardDamage($hazard_events);
      if ($hazard_damage > 0) {
        $damage_applied = $this->applyDamageToStateData($state_data, $hazard_damage);
        if ($damage_applied > 0) {
          foreach ($hazard_events as &$hazard_event) {
            if (!is_array($hazard_event)) {
              continue;
            }
            $effect = is_array($hazard_event['effect'] ?? NULL) ? $hazard_event['effect'] : [];
            if (!isset($effect['resolved_damage']) || !is_numeric($effect['resolved_damage'])) {
              continue;
            }
            $effect['damage_applied'] = (int) $effect['resolved_damage'];
            $hazard_event['effect'] = $effect;
          }
          unset($hazard_event);

          $update_damage_fields = [
            'state_data' => json_encode($state_data, JSON_UNESCAPED_UNICODE),
            'hp_current' => $this->extractCurrentHpFromStateData($state_data),
            'updated' => time(),
          ];
          $this->database->update('dc_campaign_characters')
            ->fields($update_damage_fields)
            ->condition('campaign_id', $campaign_id)
            ->condition('id', (int) $entity['id'])
            ->execute();
        }
      }

      return new JsonResponse([
        'success' => TRUE,
        'data' => [
          'id' => (int) $entity['id'],
          'campaignId' => $campaign_id,
          'type' => $entity['type'],
          'instanceId' => $instance_id,
          'characterId' => (int) $entity['character_id'],
          'locationType' => $location_type,
          'locationRef' => $location_ref,
          'stateData' => $state_data,
          'hazardEvents' => $hazard_events,
        ],
      ]);
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to move entity: ' . $e->getMessage(),
      ], 500);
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
          ->fields('c', ['id', 'instance_id', 'state_data'])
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
        if ((new StorylineActorSourceBindingStorage($this->database))->isBoundOrMarked((int) $entity['id'], $entity['state_data'] ?? NULL)) {
          return new JsonResponse(['success' => FALSE, 'error' => 'This entity is linked to a storyline source and cannot be despawned yet.'], 409);
        }
        $this->database->delete('dc_campaign_characters')
          ->condition('id', (int) $entity['id'])
          ->condition('campaign_id', $campaign_id)
          ->execute();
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
   *   Location reference for last_room_id extraction.
   * 
   * @return array
   *   Hot column values: hp_current, hp_max, armor_class, experience_points,
   *   position_q, position_r, last_room_id.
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
    
    // Extract position from placement or hex coordinates.
    $position_q = 0;
    $position_r = 0;
    
    if (isset($state_data['placement']) && is_array($state_data['placement'])) {
      // entity_instance.schema.json format: {placement: {hex: {q, r}}}
      if (isset($state_data['placement']['hex']) && is_array($state_data['placement']['hex'])) {
        $position_q = (int) ($state_data['placement']['hex']['q'] ?? 0);
        $position_r = (int) ($state_data['placement']['hex']['r'] ?? 0);
      }
    }
    elseif (isset($state_data['q']) || isset($state_data['r'])) {
      // Direct q/r coordinates.
      $position_q = (int) ($state_data['q'] ?? 0);
      $position_r = (int) ($state_data['r'] ?? 0);
    }
    
    // Extract last room ID from placement or use location_ref if it's a room.
    $last_room_id = '';
    if (isset($state_data['placement']['room_id'])) {
      $last_room_id = (string) $state_data['placement']['room_id'];
    }
    elseif (isset($state_data['roomId'])) {
      $last_room_id = (string) $state_data['roomId'];
    }
    elseif (!empty($location_ref) && strpos($location_ref, 'room') !== FALSE) {
      $last_room_id = $location_ref;
    }
    
    return [
      'hp_current' => $hp_current,
      'hp_max' => $hp_max,
      'armor_class' => $armor_class,
      'experience_points' => $experience_points,
      'position_q' => $position_q,
      'position_r' => $position_r,
      'last_room_id' => $last_room_id,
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
    $query = $this->database->select('dc_campaign_dungeons', 'd')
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
    $this->database->update('dc_campaign_dungeons')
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

    // Apply optional filters.
    $location_type = $request->query->get('locationType');
    if ($location_type) {
      $query->condition('location_type', $location_type);
    }

    $location_ref = $request->query->get('locationRef');
    if ($location_ref) {
      $query->condition('location_ref', $location_ref);
    }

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
          'locationType' => $entity->location_type,
          'locationRef' => $entity->location_ref,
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
