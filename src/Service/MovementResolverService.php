<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementContainment;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;

/**
 * Resolves PF2e movement rules for the DungeonCrawler combat system.
 *
 * Handles: movement types and speed, diagonal movement cost, terrain cost,
 * size/space/reach constants, fall damage, flanking detection,
 * cover calculation, forced movement, aquatic combat, and suffocation.
 *
 * REQs 2233-2266.
 */
class MovementResolverService {

  /**
   * Size categories: occupied space in feet.
   *
   * REQs 2238-2239.
   */
  const SIZE_SPACES = [
    'tiny'       => 2.5,
    'small'      => 5,
    'medium'     => 5,
    'large'      => 10,
    'huge'       => 15,
    'gargantuan' => 20,
  ];

  /**
   * Melee reach in feet for tall creatures (default form).
   *
   * Long creatures use half this value. REQs 2238-2239.
   */
  const SIZE_REACH = [
    'tiny'       => 0,
    'small'      => 5,
    'medium'     => 5,
    'large'      => 10,
    'huge'       => 15,
    'gargantuan' => 20,
  ];

  /**
   * Valid movement types.
   *
   * REQ 2233.
   */
  const MOVEMENT_TYPES = ['land', 'burrow', 'climb', 'fly', 'swim'];

  /**
   * Terrain type strings that count as difficult terrain.
   *
   * REQ 2249: +5 ft cost per square.
   */
  const DIFFICULT_TERRAIN_TYPES = [
    'natural_earth', 'natural_rock', 'rubble', 'mud',
    'shallow_water', 'sand', 'ice', 'snow',
  ];

  /**
   * Terrain type strings that count as greater difficult terrain.
   *
   * REQ 2250: +10 ft cost per square.
   */
  const GREATER_DIFFICULT_TERRAIN_TYPES = [
    'deep_water', 'thick_mud', 'dense_rubble',
  ];

  /**
   * Terrain type strings that block movement entirely.
   *
   * Room geometry normally models walls by omitting the hex from the room hex
   * set, so findHex() returning NULL is the primary impassability signal.
   * These values cover payloads that represent blockers as present-but-solid.
   */
  const IMPASSABLE_TERRAIN_TYPES = [
    'void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air',
  ];

  protected HexUtilityService $hexUtility;
  protected ?TargetEffectProjectionService $effectProjection;
  protected ?CombatEffectModifierService $combatEffectModifier;

  public function __construct(
    HexUtilityService $hex_utility,
    ?TargetEffectProjectionService $effect_projection = NULL,
    ?CombatEffectModifierService $combat_effect_modifier = NULL
  ) {
    $this->hexUtility = $hex_utility;
    $this->effectProjection = $effect_projection;
    $this->combatEffectModifier = $combat_effect_modifier;
  }

  /**
   * Build a minimal movement scope from a full dungeon payload.
   *
   * @return array{
   *   __scope_type:string,
   *   active_room_id:string,
   *   room_hexes:array<int,array<string,mixed>>,
   *   hexes:array<int,array<string,mixed>>,
   *   is_underwater:bool
   * }
   *   Minimal scope required for movement/terrain lookups.
   */
  public function buildMovementScope(array $dungeon_data): array {
    return $this->normalizeMovementScope($dungeon_data);
  }

  /**
   * Prepare room-local movement data for one already-authorized level scope.
   *
   * The caller supplies authorized owner data for the level. This prepares
   * movement only; it neither grants access nor persists an actor transition.
   *
   * @param array $context
   *   Campaign, dungeon instance, level instance and shared frame identity.
   * @param array $rooms
   *   Room instance IDs, owner layouts and room-to-level placements.
   *
   * @return array
   *   Prepared level movement scope.
   */
  public function buildLevelMovementScope(array $context, array $rooms): array {
    $footprints = [];
    $prepared_rooms = [];
    foreach ($rooms as $entry) {
      $key = 'room:' . $entry['room_id'];
      $footprints[$key] = RoomPlacementContainment::hexes($entry['room'], $entry['placement']);
      $prepared_rooms[$key] = [
        'room_id' => $entry['room_id'],
        'placement' => $entry['placement'],
        'movement' => $this->buildMovementScope([
          'active_room_id' => $entry['room_id'],
          'rooms' => [$entry['room_id'] => $entry['room']],
        ]),
      ];
    }
    return [
      '__scope_type' => 'level_movement',
      'context' => $context,
      'footprints' => $footprints,
      'rooms' => $prepared_rooms,
    ];
  }

  /**
   * Prepare movement from an authorized native H3 scope and its full rooms.
   *
   * Indexed cells carry level coordinates; room hexes carry local coordinates.
   * Room sizes use the full layouts so clipping does not change ownership.
   *
   * @param bool $tactical_frame
   *   Use actor-relative r14 coordinates instead of indexed level coordinates.
   */
  public function buildNativeH3MovementScope(array $native_scope, array $rooms, bool $tactical_frame = FALSE): array {
    if ($tactical_frame && ($native_scope['display_resolution'] ?? NULL) !== 14) {
      throw new \RuntimeException('Native tactical movement requires resolution 14 coordinates.');
    }
    $rooms_by_id = [];
    foreach ($rooms as $room) {
      $rooms_by_id[$room['room_id']] = $room;
    }

    $prepared_rooms = [];
    $owners = [];
    $cell_positions = [];
    foreach ($native_scope['cells_by_room'] as $room_id => $cells) {
      $dungeon_id = $native_scope['room_dungeons'][$room_id] ?? NULL;
      if (!is_string($dungeon_id) || $dungeon_id === '') {
        throw new \RuntimeException(sprintf('Native movement room %s has no district authority.', $room_id));
      }
      $room = $rooms_by_id[$room_id];
      $key = 'room:' . $room_id;
      $prepared_rooms[$key] = [
        'room_id' => $room_id,
        'movement' => $this->buildMovementScope([
          'active_room_id' => $room_id,
          'rooms' => [$room_id => $room],
        ]),
      ];
      $local_by_cell = [];
      foreach ($room['hexes'] as $hex) {
        $local_by_cell[strtolower($hex['h3_index_res14'])] = $hex;
        $local_key = (int) $hex['q'] . ':' . (int) $hex['r'];
        $prepared_rooms[$key]['movement']['hex_lookup'][$local_key] ??= $hex;
      }
      $room_size = count($room['hexes']);
      foreach ($cells as $cell => $position) {
        [$level_q, $level_r, $display_q, $display_r] = NativeH3ScopeService::cellCoordinates($position);
        $level_key = $tactical_frame ? $display_q . ':' . $display_r : $level_q . ':' . $level_r;
        $cell = strtolower($cell);
        if (!isset($local_by_cell[$cell])) {
          throw new \RuntimeException(sprintf('Movement scope room %s is missing indexed hex %s.', $room_id, $cell));
        }
        if (isset($owners[$level_key]) && $owners[$level_key]['h3_index_res14'] !== $cell) {
          throw new \RuntimeException(sprintf('Movement scope has conflicting H3 cells at %s.', $level_key));
        }
        if (isset($cell_positions[$cell]) && $cell_positions[$cell] !== $level_key) {
          throw new \RuntimeException(sprintf('Movement scope has conflicting coordinates for H3 cell %s.', $cell));
        }
        $cell_positions[$cell] = $level_key;
        $object_blocked = ($owners[$level_key]['object_blocked'] ?? FALSE)
          || $this->hexObjectsBlockMovement($local_by_cell[$cell]);
        if (!isset($owners[$level_key]) || $room_size < $owners[$level_key]['room_size']) {
          $local_hex = $local_by_cell[$cell];
          $terrain_type = $this->resolveHexTerrainType($local_hex);
          $owners[$level_key] = [
            'room_key' => $key,
            'room_size' => $room_size,
            'local_hex' => ['q' => $local_hex['q'], 'r' => $local_hex['r']],
            'h3_index_res14' => $cell,
            'dungeon_id' => $dungeon_id,
            'hex' => $local_hex,
            'elevation_ft' => (float) ($local_hex['elevation_ft'] ?? 0),
            'terrain_type' => $terrain_type,
          ];
        }
        $owners[$level_key]['object_blocked'] = $object_blocked;
        $owner = $owners[$level_key];
        $movement_scope = $prepared_rooms[$owner['room_key']]['movement'];
        $local_key = (int) $owner['local_hex']['q'] . ':' . (int) $owner['local_hex']['r'];
        $local_hex = $owner['hex'];
        $terrain_blocked = !empty($local_hex['passable'])
          ? FALSE
          : in_array((string) $owner['terrain_type'], self::IMPASSABLE_TERRAIN_TYPES, TRUE);
        if (array_key_exists('passable', $local_hex)) {
          $terrain_blocked = empty($local_hex['passable']);
        }
        $owners[$level_key]['passable'] = !$object_blocked
          && !isset($movement_scope['blocked_hexes'][$local_key])
          && !$terrain_blocked;
      }
    }
    return [
      '__scope_type' => 'level_movement',
      'rooms' => $prepared_rooms,
      'indexed_owners' => $owners,
    ];
  }

  /**
   * Resolve a destination's innermost room and its existing terrain rules.
   *
   * @param array $level_hex
   *   Integer q/r in the prepared scope's level frame.
   * @param array $scope
   *   Authorized scope built by buildLevelMovementScope() or
   *   buildNativeH3MovementScope().
   *
   * @return array|null
   *   Room identity, local hex and passability, or NULL when no room owns it.
   *   Native H3 scopes also return the indexed cell and campaign dungeon ID.
   */
  public function resolveLevelMovementDestination(array $level_hex, array $scope): ?array {
    $resolved = $this->resolveLevelMovementRoom($level_hex, $scope);
    if ($resolved === NULL) {
      return NULL;
    }
    $destination = [
      'room_id' => $resolved['room']['room_id'],
      'local_hex' => $resolved['local_hex'],
      'passable' => array_key_exists('passable', $resolved)
        ? (bool) $resolved['passable']
        : (empty($resolved['object_blocked']) && $this->isPassable($resolved['local_hex'], $resolved['room']['movement'])),
    ];
    if (isset($resolved['h3_index_res14'])) {
      $destination['h3_index_res14'] = $resolved['h3_index_res14'];
      $destination['dungeon_id'] = $resolved['dungeon_id'];
    }
    return $destination;
  }

  private function resolveLevelMovementRoom(array $level_hex, array $scope): ?array {
    if (isset($scope['indexed_owners'])) {
      $owner = $scope['indexed_owners'][$level_hex['q'] . ':' . $level_hex['r']] ?? NULL;
      return $owner === NULL ? NULL : [
        'room' => $scope['rooms'][$owner['room_key']],
        'local_hex' => $owner['local_hex'],
        'h3_index_res14' => $owner['h3_index_res14'],
        'dungeon_id' => $owner['dungeon_id'],
        'object_blocked' => $owner['object_blocked'],
        'passable' => $owner['passable'] ?? NULL,
      ];
    }
    $key = RoomPlacementContainment::innermostAtHex($scope['footprints'], $level_hex);
    if ($key === NULL) {
      return NULL;
    }
    $room = $scope['rooms'][$key];
    return [
      'room' => $room,
      'local_hex' => RoomPlacementTransformer::toRoomLocal($level_hex, $room['placement']),
    ];
  }

  /**
   * Get a creature's speed for a given movement type, including bonuses/penalties.
   *
   * REQs 2233-2236: Movement types (land, burrow, climb, fly, swim); bonuses apply.
   *
   * @param array $participant
   *   Participant row from combat_participants (may include entity_ref JSON).
   * @param string $movement_type
   *   One of: land, burrow, climb, fly, swim.
   *
   * @return int
   *   Speed in feet. Returns 0 if the creature lacks that movement type.
   *   Minimum 5 ft when the type exists (REQ 2236).
   */
  public function getCreatureSpeed(
    array $participant,
    string $movement_type = 'land',
    bool $ignore_speed_penalties = FALSE
  ): int {
    $entity = !empty($participant['entity_ref']) ? (json_decode($participant['entity_ref'], TRUE) ?? []) : [];
    $actor_ref = (string) (
      $participant['entity_id']
      ?? $participant['id']
      ?? $entity['entity_id']
      ?? ''
    );

    if ($movement_type === 'land') {
      $base = (int) ($participant['speed'] ?? $entity['speed'] ?? 25);
    }
    else {
      // Non-land speeds stored in entity_ref['speeds'][type] or entity_ref[type.'_speed'].
      $speeds = $entity['speeds'] ?? [];
      $base = (int) ($speeds[$movement_type] ?? $entity[$movement_type . '_speed'] ?? 0);
      if ($this->combatEffectModifier !== NULL) {
        $base = max(
          $base,
          $this->combatEffectModifier->resolveMovementModeSpeed(
            $actor_ref,
            $movement_type
          )
        );
      }
      $rage_modes = is_array($entity['rage_state']['movement_modes'] ?? NULL)
        ? $entity['rage_state']['movement_modes']
        : [];
      $rage_source = strtolower((string) ($rage_modes[$movement_type] ?? ''));
      if ($base <= 0 && $rage_source === 'land') {
        $base = (int) ($participant['speed'] ?? $entity['speed'] ?? 25);
      }
      $celestial_form = $entity['features']['featEffects']['feat_overrides']['celestial-form'] ?? [];
      if ($movement_type === 'fly'
        && is_array($celestial_form)
        && !empty($celestial_form['fly_speed_equals_speed'])
        && $base <= 0) {
        $base = (int) ($participant['speed'] ?? $entity['speed'] ?? 25);
      }
      if ($movement_type === 'swim'
        && $base <= 0
        && $this->combatEffectModifier !== NULL
        && $this->combatEffectModifier->adaptsToEnvironment(
          $actor_ref,
          'swim'
        )) {
        $half_speed = max(
          5,
          (int) floor(
            (int) ($participant['speed'] ?? $entity['speed'] ?? 25) / 2
          )
        );
        $base = max(5, (int) (floor($half_speed / 5) * 5));
      }
    }

    if ($base <= 0) {
      return 0;
    }

    // Apply stacking bonuses (largest of each type) and penalties.
    // REQ 2236: circumstance, item, status bonuses stack individually.
    $status_bonus = (int) ($entity['speed_status_bonus'] ?? 0);
    $movement_policy = $this->resolveParticipantMovementPolicy(
      $participant,
      $entity
    );
    $status_bonus = max(
      $status_bonus,
      (int) ($movement_policy['speed'] ?? 0)
    );
    $circ_bonus = (int) ($entity['speed_circumstance_bonus'] ?? 0);
    $item_bonus = (int) ($entity['speed_item_bonus'] ?? 0);
    $penalty = (int) ($entity['speed_penalty'] ?? 0);
    $class_id = strtolower((string) (
      $entity['basicInfo']['class'] ?? $entity['class'] ?? ''
    ));
    $level = max(1, (int) (
      $entity['basicInfo']['level'] ?? $entity['level'] ?? 1
    ));
    if ($class_id === 'monk' && $level >= 3 && empty($entity['armor_worn'])) {
      $status_bonus = max(
        $status_bonus,
        10 + (int) floor(max(0, $level - 3) / 4) * 5
      );
    }
    if ($class_id === 'swashbuckler') {
      $status_bonus = max(
        $status_bonus,
        (new SwashbucklerRuntimeService())->movementBonus($entity)
      );
    }
    foreach ((array) ($entity['stance_state']['active_stances'] ?? []) as $stance) {
      $stance_id = strtolower((string) (
        is_array($stance) ? ($stance['stance_id'] ?? '') : $stance
      ));
      $action = ClassFeatEffects::EFFECTS[$stance_id]['actions'][0] ?? [];
      $penalty += (int) ($action['effects']['speed_penalty_feet'] ?? 0);
    }
    if ($ignore_speed_penalties) {
      $status_bonus = max(0, $status_bonus);
      $circ_bonus = max(0, $circ_bonus);
      $penalty = 0;
    }
    $total = $base + $status_bonus + $circ_bonus + $item_bonus - $penalty;

    return max(5, $total);
  }

  /**
   * Calculate movement cost in feet from one hex to a destination hex.
   *
   * REQ 2237: Diagonal grid movement alternates 5 ft / 10 ft per square.
   * REQ 2249: Difficult terrain adds +5 ft cost per square.
   * REQ 2250: Greater difficult terrain adds +10 ft per square (not doubled diagonally).
   *
   * On a flat-top hex grid, all adjacent moves are 5 ft and the PF2e
   * diagonal alternation rule is tracked via diagonal_count for compatibility
   * with conversion to square-grid contexts. For pure hex play the cost is
   * distance × 5 ft plus terrain surcharge.
   *
   * @param array $from_hex
   *   Source hex {'q' => int, 'r' => int}.
   * @param array $to_hex
   *   Destination hex {'q' => int, 'r' => int}.
   * @param array $dungeon_data
   *   Dungeon data array containing 'hexes' key.
   * @param int $diagonal_count
   *   Number of diagonal-equivalent moves taken this turn (for 1-2-1-2 rule).
   * @param string $movement_type
   *   Movement type; 'fly' ignores ground terrain costs.
   *
   * @return array
   *   ['cost' => int, 'new_diagonal_count' => int, 'terrain_type' => string]
   */
  public function calculateMovementCost(
    array $from_hex,
    array $to_hex,
    array $dungeon_data,
    int $diagonal_count = 0,
    string $movement_type = 'land'
  ): array {
    $hex_distance = $this->hexUtility->distance($from_hex, $to_hex);
    $base_cost = $hex_distance * 5;
    $new_diagonal_count = $diagonal_count;

    $terrain_cost = 0;
    $terrain_type = 'normal';

    if ($movement_type !== 'fly') {
      $hex_data = $this->findHex($to_hex, $dungeon_data);
      if ($hex_data) {
        $terrain_type = $this->resolveHexTerrainType($hex_data);
        if (in_array($terrain_type, self::GREATER_DIFFICULT_TERRAIN_TYPES)) {
          // REQ 2250: +10 ft per square (not doubled).
          $terrain_cost = $hex_distance * 10;
        }
        elseif (in_array($terrain_type, self::DIFFICULT_TERRAIN_TYPES)) {
          // REQ 2249: +5 ft per square.
          $terrain_cost = $hex_distance * 5;
        }
      }
      if (!empty($dungeon_data['all_squares_difficult_terrain'])) {
        $terrain_cost = max($terrain_cost, $hex_distance * 5);
        if ($terrain_cost === $hex_distance * 5) {
          $terrain_type = 'difficult';
        }
      }
    }
    if (!empty($dungeon_data['ignore_difficult_terrain'])) {
      $terrain_cost = 0;
      $terrain_type = 'normal';
    }
    $participant = is_array($dungeon_data['participant'] ?? NULL)
      ? $dungeon_data['participant']
      : NULL;
    if ($this->combatEffectModifier !== NULL
      && is_array($participant)) {
      $observer_ref = (string) (
        $participant['entity_id'] ?? $participant['id'] ?? ''
      );
      $hex_id = (int) ($to_hex['q'] ?? 0)
        . ':' . (int) ($to_hex['r'] ?? 0);
      $illusion = $this->combatEffectModifier->resolveHexTerrainIllusion(
        $observer_ref,
        $hex_id,
        is_array($dungeon_data['game_state'] ?? NULL)
          ? $dungeon_data['game_state']
          : []
      );
      if (!empty($illusion['difficult_terrain'])) {
        $terrain_cost = max($terrain_cost, $hex_distance * 5);
        $terrain_type = 'difficult';
      }
    }
    if ($terrain_cost > 0 && is_array($participant = $dungeon_data['participant'] ?? NULL)) {
      $entity = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
      $entity = is_array($entity) ? $entity : [];
      $overrides = $entity['features']['featEffects']['feat_overrides'] ?? [];
      $favored = array_map(
        'strtolower',
        (array) ($entity['ranger_state']['favored_terrains'] ?? [])
      );
      $movement_policy = $this->resolveParticipantMovementPolicy(
        $participant,
        $entity
      );
      if (!empty($movement_policy['ignore_difficult_terrain'])
        || !empty($dungeon_data['ignore_difficult_terrain'])
        || !empty($overrides['wild-stride']['ignore_nonmagical_difficult_terrain'])
        || !empty($overrides['light-step']['ignore_difficult_terrain_on_stride_or_step'])
        || (!empty($overrides['favored-terrain']) && in_array(
          strtolower($terrain_type),
          $favored,
          TRUE
        ))
        || !empty($overrides['ultimate-skirmisher']['ignore_difficult_terrain'])) {
        $terrain_cost = 0;
      }
    }

    return [
      'cost'               => $base_cost + $terrain_cost,
      'new_diagonal_count' => $new_diagonal_count,
      'terrain_type'       => $terrain_type,
    ];
  }

  /**
   * Resolve canonical active movement effects for one participant.
   *
   * @return array{speed:int,ignore_difficult_terrain:bool}
   */
  public function resolveParticipantMovementPolicy(
    array $participant,
    array $entity
  ): array {
    if ($this->combatEffectModifier === NULL) {
      return [
        'speed' => 0,
        'ignore_difficult_terrain' => FALSE,
      ];
    }
    $actor_ref = trim((string) (
      $participant['entity_id']
      ?? $entity['instance_id']
      ?? $entity['entity_id']
      ?? $entity['character_id']
      ?? $participant['id']
      ?? ''
    ));
    if ($actor_ref === '') {
      return [
        'speed' => 0,
        'ignore_difficult_terrain' => FALSE,
      ];
    }
    return $this->combatEffectModifier->resolveMovementPolicy(
      $actor_ref
    );
  }

  /**
   * Cost a proposed route using the existing movement rules for each step.
   *
   * The caller supplies authoritative endpoints and a movement budget.
   * This neither finds a route nor authorizes or persists movement.
   *
   * @return array
   *   A cost and diagonal count, or an error describing the rejected route.
   */
  public function calculateMovementPathCost(
    array $path,
    array $from_hex,
    array $to_hex,
    array $scope,
    int $max_distance,
    int $diagonal_count = 0,
    string $movement_type = 'land',
  ): array {
    if ($max_distance < 0 || !in_array($movement_type, self::MOVEMENT_TYPES, TRUE)) {
      throw new \InvalidArgumentException('Movement path requires a non-negative budget and a valid movement type.');
    }
    if (count($path) < 2 || count($path) - 1 > intdiv($max_distance, 5)) {
      return ['error' => 'Movement path is empty or exceeds the movement range.'];
    }
    foreach ([$from_hex, $to_hex, ...$path] as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        return ['error' => 'Movement path requires integer q and r coordinates.'];
      }
    }
    $path = array_values($path);
    if ($path[0]['q'] !== $from_hex['q'] || $path[0]['r'] !== $from_hex['r']
      || end($path)['q'] !== $to_hex['q'] || end($path)['r'] !== $to_hex['r']) {
      return ['error' => 'Movement path does not match the actor position and destination.'];
    }
    $cost = 0;
    for ($index = 1, $count = count($path); $index < $count; $index++) {
      $from = $path[$index - 1];
      $to = $path[$index];
      if ($this->hexUtility->distance($from, $to) !== 1) {
        return ['error' => 'Movement path contains a non-adjacent step.'];
      }
      if (!$this->isPassable($to, $scope)) {
        return ['error' => 'Movement path is blocked.'];
      }
      $step = $this->calculateMovementCost($from, $to, $scope, $diagonal_count, $movement_type);
      $cost += $step['cost'];
      $diagonal_count = $step['new_diagonal_count'];
      if ($cost > $max_distance) {
        return ['error' => 'Movement path exceeds the movement range.'];
      }
    }
    return ['cost' => $cost, 'new_diagonal_count' => $diagonal_count];
  }

  /**
   * Find the least-cost route through loaded, passable, unoccupied hexes.
   *
   * @param array $occupied
   *   Other actors' positions in the same frame as the movement scope.
   *
   * @return array
   *   The path and cost, or an error when the destination is unreachable.
   */
  public function findMovementPath(
    array $from_hex,
    array $to_hex,
    array $scope,
    int $max_distance,
    array $occupied = [],
    int $diagonal_count = 0,
    string $movement_type = 'land',
  ): array {
    if ($max_distance < 0 || !in_array($movement_type, self::MOVEMENT_TYPES, TRUE)) {
      throw new \InvalidArgumentException('Movement path requires a non-negative budget and a valid movement type.');
    }
    foreach ([$from_hex, $to_hex, ...$occupied] as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        throw new \InvalidArgumentException('Movement positions require integer q and r coordinates.');
      }
    }
    $start = $from_hex['q'] . ':' . $from_hex['r'];
    $end = $to_hex['q'] . ':' . $to_hex['r'];
    if ($start === $end) {
      return ['path' => [$from_hex], 'cost' => 0, 'new_diagonal_count' => $diagonal_count];
    }
    $blocked = [];
    foreach ($occupied as $hex) {
      $blocked[$hex['q'] . ':' . $hex['r']] = TRUE;
    }
    if (isset($blocked[$end]) || !$this->isPassable($to_hex, $scope)) {
      return ['error' => 'The destination hex is blocked or occupied.'];
    }
    $queue = new \SplPriorityQueue();
    $queue->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
    $sequence = 0;
    $queue->insert(['position' => $from_hex, 'cost' => 0], [
      -5 * $this->hexUtility->distance($from_hex, $to_hex),
      0,
      0,
    ]);
    $costs = [$start => 0];
    $diagonals = [$start => $diagonal_count];
    $positions = [$start => $from_hex];
    $previous = [];
    $elevationBorderBlocked = FALSE;
    while (!$queue->isEmpty()) {
      $entry = $queue->extract();
      $current = $entry['data']['position'];
      $key = $current['q'] . ':' . $current['r'];
      $current_cost = $entry['data']['cost'];
      if ($current_cost !== $costs[$key]) {
        continue;
      }
      if ($key === $end) {
        $path = [];
        do {
          $path[] = $positions[$key];
          $key = $previous[$key] ?? NULL;
        } while ($key !== NULL);
        return [
          'path' => array_reverse($path),
          'cost' => $current_cost,
          'new_diagonal_count' => $diagonals[$end],
        ];
      }
      foreach ($this->hexUtility->getNeighbors($current) as $next) {
        $next_key = $next['q'] . ':' . $next['r'];
        if (isset($blocked[$next_key]) || !$this->isPassable($next, $scope)) {
          continue;
        }
        $currentHex = $this->findHex($current, $scope);
        $nextHex = $this->findHex($next, $scope);
        $currentElevation = is_array($currentHex)
          ? (float) ($currentHex['elevation_ft'] ?? 0)
          : NULL;
        $nextElevation = is_array($nextHex)
          ? (float) ($nextHex['elevation_ft'] ?? 0)
          : NULL;
        $nextAtLayerThreshold = !empty($scope['block_elevation_threshold_cells'])
          && $nextElevation !== NULL
          && abs($nextElevation) >= 10.0;
        if ($nextAtLayerThreshold
          && ($next_key !== $end || empty($scope['allow_target_elevation_transition']))) {
          $elevationBorderBlocked = TRUE;
          continue;
        }
        if ($currentElevation !== NULL
          && $nextElevation !== NULL
          && abs($nextElevation - $currentElevation) > 5
          && !($next_key === $end && !empty($scope['allow_target_elevation_transition']))) {
          $elevationBorderBlocked = TRUE;
          continue;
        }
        $step = $this->calculateMovementCost($current, $next, $scope, $diagonals[$key], $movement_type);
        $next_cost = $current_cost + $step['cost'];
        if ($next_cost > $max_distance || (isset($costs[$next_key]) && $costs[$next_key] <= $next_cost)) {
          continue;
        }
        $costs[$next_key] = $next_cost;
        $diagonals[$next_key] = $step['new_diagonal_count'];
        $positions[$next_key] = $next;
        $previous[$next_key] = $key;
        $estimate = $next_cost + 5 * $this->hexUtility->distance($next, $to_hex);
        $queue->insert(['position' => $next, 'cost' => $next_cost], [-$estimate, -$next_cost, -++$sequence]);
      }
    }
    return $elevationBorderBlocked
      ? ['error' => 'Movement crosses a non-traversable elevation border (10 ft or more).']
      : ['error' => 'No passable route is available within the movement range.'];
  }

  /**
   * Determine if a hex has difficult terrain (standard, not greater).
   *
   * REQ 2251: Cannot Step into difficult terrain.
   */
  public function isDifficultTerrain(array $hex, array $dungeon_data): bool {
    $hex_data = $this->findHex($hex, $dungeon_data);
    if (!$hex_data) {
      return FALSE;
    }
    return in_array($this->resolveHexTerrainType($hex_data), self::DIFFICULT_TERRAIN_TYPES, TRUE);
  }

  /**
   * Determine if a hex is passable (not void/wall).
   */
  public function isPassable(array $hex, array $dungeon_data): bool {
    if (($dungeon_data['__scope_type'] ?? '') === 'level_movement') {
      $owner = $dungeon_data['indexed_owners'][$hex['q'] . ':' . $hex['r']] ?? NULL;
      if (is_array($owner) && array_key_exists('passable', $owner)) {
        return (bool) $owner['passable'];
      }
      return $this->resolveLevelMovementDestination($hex, $dungeon_data)['passable'] ?? FALSE;
    }
    $scope = $this->normalizeMovementScope($dungeon_data);
    if (isset($scope['blocked_hexes'][$hex['q'] . ':' . $hex['r']])) {
      return FALSE;
    }
    $hex_data = $this->findHex($hex, $scope);
    if (!$hex_data) {
      return FALSE;
    }
    if ($this->hexObjectsBlockMovement($hex_data)) {
      return FALSE;
    }
    // A hex present in the room set is walkable unless its terrain explicitly
    // blocks movement, or an explicit passable flag says otherwise.
    if (array_key_exists('passable', $hex_data)) {
      return !empty($hex_data['passable']);
    }

    return !in_array($this->resolveHexTerrainType($hex_data), self::IMPASSABLE_TERRAIN_TYPES, TRUE);
  }

  /**
   * Check whether any object in a hex blocks entry.
   */
  private function hexObjectsBlockMovement(array $hex): bool {
    foreach (($hex['objects'] ?? []) as $object) {
      if (is_array($object) && (($object['passable'] ?? TRUE) === FALSE
        || ($object['blocks_movement'] ?? FALSE) === TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Finds the closest passable, unoccupied hex in a complete movement scope.
   *
   * The caller supplies authoritative occupancy, including object footprints,
   * in the same coordinate frame as the scope and target. This does not
   * authorize or persist placement.
   *
   * @param array $target
   *   Integer q/r coordinates.
   * @param array $dungeon_data
   *   Room payload or prepared room movement scope.
   * @param array $occupied
   *   Occupied hexes as a list of integer q/r coordinates.
   * @param array $footprint
   *   Local q/r offsets occupied by the object.
   * @param int $facing
   *   Clockwise rotation in sixth-turns.
   *
   * @return array|null
   *   Integer q/r coordinates, or NULL when no hex is available.
   */
  public function findClosestAvailableHex(array $target, array $dungeon_data, array $occupied, array $footprint = [['q' => 0, 'r' => 0]], int $facing = 0): ?array {
    if (!is_int($target['q'] ?? NULL) || !is_int($target['r'] ?? NULL)) {
      throw new \InvalidArgumentException('Hex placement target requires integer q and r.');
    }
    $occupied_keys = [];
    foreach ($occupied as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        throw new \InvalidArgumentException('Hex placement occupancy requires integer q and r.');
      }
      $occupied_keys[$hex['q'] . ':' . $hex['r']] = TRUE;
    }
    if ($footprint === [] || !array_is_list($footprint) || $facing < 0 || $facing > 5) {
      throw new \InvalidArgumentException('Hex placement footprint or facing is invalid.');
    }
    $footprint_keys = [];
    foreach ($footprint as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        throw new \InvalidArgumentException('Hex placement footprint requires integer q and r.');
      }
      $key = $hex['q'] . ':' . $hex['r'];
      if (isset($footprint_keys[$key])) {
        throw new \InvalidArgumentException('Hex placement footprint contains duplicate coordinates: ' . $key);
      }
      $footprint_keys[$key] = TRUE;
    }
    $scope = $this->normalizeMovementScope($dungeon_data);
    $hexes = $scope['room_hexes'] !== [] ? $scope['room_hexes'] : $scope['hexes'];
    $best = NULL;
    $best_distance = NULL;
    $seen = [];
    foreach ($hexes as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        throw new \UnexpectedValueException('Hex placement scope contains invalid coordinates.');
      }
      $candidate = ['q' => $hex['q'], 'r' => $hex['r']];
      $key = $candidate['q'] . ':' . $candidate['r'];
      if (isset($seen[$key])) {
        throw new \UnexpectedValueException('Hex placement scope contains duplicate coordinates: ' . $key);
      }
      $seen[$key] = TRUE;
      $placement_hexes = PlacementRules::placementHexes([
        'anchor_hex' => $candidate,
        'footprint' => $footprint,
        'facing' => $facing,
      ]);
      $available = TRUE;
      foreach ($placement_hexes as $placement_hex) {
        if (isset($occupied_keys[$placement_hex['q'] . ':' . $placement_hex['r']]) || !$this->isPassable($placement_hex, $scope)) {
          $available = FALSE;
          break;
        }
      }
      if (!$available) {
        continue;
      }
      $distance = $this->hexUtility->distance($target, $candidate);
      if ($best === NULL || [$distance, $candidate['q'], $candidate['r']] < [$best_distance, $best['q'], $best['r']]) {
        $best = $candidate;
        $best_distance = $distance;
      }
    }
    return $best;
  }

  /**
   * Simulate forced movement in a direction, stopping at impassable terrain.
   *
   * REQ 2247: Forced movement does not trigger move-triggered reactions.
   * REQ 2248: Forced movement stops at impassable terrain/squares.
   *
   * @param array $from_hex
   *   Starting hex.
   * @param array $direction_hex
   *   Defines direction vector (target of push/pull).
   * @param int $max_feet
   *   Maximum push/pull distance in feet.
   * @param array $dungeon_data
   *   Dungeon hex data.
   *
   * @return array
   *   ['actual_feet' => int, 'final_hex' => array, 'is_forced' => true]
   */
  public function computeForcedMovement(
    array $from_hex,
    array $direction_hex,
    int $max_feet,
    array $dungeon_data
  ): array {
    $max_hexes = (int) ($max_feet / 5);
    $dq = $direction_hex['q'] - $from_hex['q'];
    $dr = $direction_hex['r'] - $from_hex['r'];

    $mag = max(abs($dq), abs($dr));
    if ($mag === 0) {
      return ['actual_feet' => 0, 'final_hex' => $from_hex, 'is_forced' => TRUE];
    }
    $step_q = (int) round($dq / $mag);
    $step_r = (int) round($dr / $mag);

    $current = $from_hex;
    $moved = 0;
    while ($moved < $max_hexes) {
      $next = ['q' => $current['q'] + $step_q, 'r' => $current['r'] + $step_r];
      if (!$this->isPassable($next, $dungeon_data)) {
        break;
      }
      $current = $next;
      $moved++;
    }
    return ['actual_feet' => $moved * 5, 'final_hex' => $current, 'is_forced' => TRUE];
  }

  /**
   * Detect flanking between an attacker, target, and a potential ally.
   *
   * REQ 2253: Two allies on opposite sides of target with melee reach.
   *
   * @param array $attacker_hex
   *   Attacker position {'q', 'r'}.
   * @param array $target_hex
   *   Target position {'q', 'r'}.
   * @param array $ally_hex
   *   Ally position {'q', 'r'}.
   *
   * @return bool
   *   TRUE if attacker and ally are flanking the target.
   */
  public function isFlanking(array $attacker_hex, array $target_hex, array $ally_hex): bool {
    return $this->isFlankingWithReach($attacker_hex, $target_hex, $ally_hex, 5, 5);
  }

  /**
   * Detect flanking while honoring each participant's effective melee reach.
   */
  public function isFlankingWithReach(
    array $attacker_hex,
    array $target_hex,
    array $ally_hex,
    int $attacker_reach_ft = 5,
    int $ally_reach_ft = 5
  ): bool {
    if (!$this->isWithinReach($attacker_hex, $target_hex, $attacker_reach_ft)) {
      return FALSE;
    }
    if (!$this->isWithinReach($ally_hex, $target_hex, $ally_reach_ft)) {
      return FALSE;
    }

    // Exact-opposite check in axial coordinates.
    $aq = $attacker_hex['q'] - $target_hex['q'];
    $ar = $attacker_hex['r'] - $target_hex['r'];
    $bq = $ally_hex['q'] - $target_hex['q'];
    $br = $ally_hex['r'] - $target_hex['r'];

    if ($aq + $bq === 0 && $ar + $br === 0) {
      return TRUE;
    }

    // Near-opposite: direction indices 3 or more apart on the 6-direction ring.
    $attacker_dir = $this->getDirectionIndex($aq, $ar);
    $ally_dir = $this->getDirectionIndex($bq, $br);
    if ($attacker_dir >= 0 && $ally_dir >= 0) {
      $diff = abs($attacker_dir - $ally_dir);
      $diff = min($diff, 6 - $diff);
      return $diff >= 3;
    }

    return FALSE;
  }

  /**
   * Resolve effective melee reach in feet for a participant with optional weapon.
   *
   * Baseline uses size reach; melee weapons with a reach trait can extend it.
   */
  public function resolveCreatureReachFeet(array $participant, array $weapon = []): int {
    $entity = !empty($participant['entity_ref']) ? (json_decode($participant['entity_ref'], TRUE) ?? []) : [];
    $size = strtolower(trim((string) (
      $participant['size']
      ?? $entity['size']
      ?? $entity['state']['metadata']['size']
      ?? 'medium'
    )));
    $base_reach = (int) (self::SIZE_REACH[$size] ?? 5);

    $weapon_type = strtolower(trim((string) ($weapon['type'] ?? 'melee')));
    if ($weapon !== [] && $weapon_type !== 'melee') {
      return 0;
    }

    $reach_ft = $base_reach;
    $explicit_reach = (int) ($weapon['reach_ft'] ?? $weapon['reach'] ?? 0);
    if ($explicit_reach > 0) {
      $reach_ft = max($reach_ft, $explicit_reach);
    }

    $traits = $weapon['traits'] ?? $weapon['weapon_traits'] ?? [];
    if (!is_array($traits)) {
      $traits = [];
    }
    foreach ($traits as $trait) {
      $token = strtolower(trim((string) $trait));
      if ($token === '') {
        continue;
      }
      if ($token === 'reach') {
        $reach_ft = max($reach_ft, $base_reach + 5);
        continue;
      }
      if (preg_match('/^reach(?:[-_\s])?(\d+)/', $token, $matches) === 1) {
        $reach_ft = max($reach_ft, (int) $matches[1]);
      }
    }
    $reach_ft += max(0, (int) ($weapon['reach_bonus_ft'] ?? 0));

    return max(0, $reach_ft);
  }

  /**
   * Determine whether target hex is inside a melee reach value.
   */
  public function isWithinReach(array $attacker_hex, array $target_hex, int $reach_feet): bool {
    if ($reach_feet < 0) {
      return FALSE;
    }
    $hex_reach = (int) ceil($reach_feet / 5);
    return $this->hexUtility->distance($attacker_hex, $target_hex) <= $hex_reach;
  }

  /**
   * Resolve axial distance in canonical five-foot combat units.
   */
  public function distanceFeet(array $from_hex, array $to_hex): int {
    return (int) ($this->hexUtility->distance($from_hex, $to_hex) * 5);
  }

  /**
   * Calculate cover tier between two positions.
   *
   * REQ 2255: Lesser (+1 AC/no hide), standard (+2 AC/Reflex/Stealth), greater (+4).
   * REQ 2256: Cover determined by line from attacker to target center.
   * REQ 2257: Cover is per attacker/defender pair.
   *
   * @param array $from_hex
   *   Attacker hex {'q', 'r'}.
   * @param array $to_hex
   *   Defender hex {'q', 'r'}.
   * @param array $dungeon_data
   *   Dungeon hex data.
   *
   * @return array
   *   ['tier' => 'none'|'lesser'|'standard'|'greater',
   *    'ac_bonus' => int, 'reflex_bonus' => int, 'stealth_bonus' => int]
   */
  public function calculateCover(array $from_hex, array $to_hex, array $dungeon_data): array {
    $line = $this->hexUtility->getLine($from_hex, $to_hex);
    $obstacles = 0;

    // Skip first (attacker) and last (defender) in the line.
    $mid = array_slice($line, 1, count($line) - 2);
    foreach ($mid as $hex) {
      // An obstacle is any hex that blocks movement: a solid terrain hex, or a
      // hex absent from the room set (walls are modelled by hex omission).
      if (!$this->isPassable($hex, $dungeon_data)) {
        $obstacles++;
      }
    }

    if ($obstacles === 0) {
      return ['tier' => 'none', 'ac_bonus' => 0, 'reflex_bonus' => 0, 'stealth_bonus' => 0];
    }
    if ($obstacles === 1) {
      // Standard cover: +2 AC, +2 Reflex, can hide.
      return ['tier' => 'standard', 'ac_bonus' => 2, 'reflex_bonus' => 2, 'stealth_bonus' => 2];
    }
    // Greater cover: +4 AC, +4 Reflex.
    return ['tier' => 'greater', 'ac_bonus' => 4, 'reflex_bonus' => 4, 'stealth_bonus' => 4];
  }

  /**
   * Calculate fall damage for a creature.
   *
   * REQ 2243: Damage = floor(distance / 2) bludgeoning; max 750 at 1500 ft.
   * REQ 2244: Soft surface (water, snow) reduces effective fall by 20 ft (30 if diving).
   * REQ 2246: Land prone on any fall damage.
   *
   * @param int $feet
   *   Distance fallen in feet.
   * @param bool $soft_surface
   *   TRUE if landing on water, snow, or similar soft surface.
   * @param bool $is_dive
   *   TRUE if the creature dove intentionally (reduces by 30 ft instead of 20).
   *
   * @return array
   *   ['damage' => int, 'damage_type' => 'bludgeoning', 'land_prone' => bool]
   */
  public function calculateFallDamage(int $feet, bool $soft_surface = FALSE, bool $is_dive = FALSE): array {
    if ($soft_surface) {
      $reduction = $is_dive ? 30 : 20;
      $feet = max(0, $feet - $reduction);
    }
    $feet = min($feet, 1500);
    $damage = (int) floor($feet / 2);

    return [
      'damage'      => $damage,
      'damage_type' => 'bludgeoning',
      'land_prone'  => $damage > 0,
    ];
  }

  /**
   * Return aquatic combat modifiers for a participant.
   *
   * REQ 2262: Flat-footed if underwater and no swim speed; resistance 5 to acid/fire;
   *           -2 circumstance to slashing attacks.
   * REQ 2263: Ranged bludgeoning/slashing auto-misses if attacker or target underwater.
   * REQ 2264: Fire trait actions automatically fail underwater.
   *
   * @param array $participant
   *   Participant row with optional entity_ref JSON.
   * @param array $dungeon_data
   *   Dungeon data (may contain 'is_underwater' flag).
   *
   * @return array
   *   ['is_underwater' => bool, 'flat_footed' => bool,
   *    'fire_resistance' => int, 'slashing_penalty' => int,
   *    'ranged_bludgeoning_blocked' => bool, 'ranged_slashing_blocked' => bool]
   */
  public function getAquaticModifiers(array $participant, array $dungeon_data): array {
    $entity = !empty($participant['entity_ref']) ? (json_decode($participant['entity_ref'], TRUE) ?? []) : [];
    $is_underwater = !empty($dungeon_data['is_underwater']) || !empty($entity['is_underwater']);

    if (!$is_underwater) {
      return [
        'is_underwater'             => FALSE,
        'flat_footed'               => FALSE,
        'fire_resistance'           => 0,
        'slashing_penalty'          => 0,
        'ranged_bludgeoning_blocked' => FALSE,
        'ranged_slashing_blocked'   => FALSE,
      ];
    }

    $speeds = $entity['speeds'] ?? [];
    $has_swim_speed = (int) ($speeds['swim'] ?? $entity['swim_speed'] ?? 0) > 0;
    $actor_ref = (string) (
      $participant['entity_id']
      ?? $participant['entity_ref']
      ?? $participant['id']
      ?? ''
    );
    if (!$has_swim_speed
      && $this->combatEffectModifier !== NULL) {
      $has_swim_speed = $this->combatEffectModifier
        ->adaptsToEnvironment($actor_ref, 'swim');
    }

    return [
      'is_underwater'             => TRUE,
      'flat_footed'               => !$has_swim_speed,
      'fire_resistance'           => 5,
      'slashing_penalty'          => -2,
      'ranged_bludgeoning_blocked' => TRUE,
      'ranged_slashing_blocked'   => TRUE,
    ];
  }

  /**
   * Get direction index (0-5) for an adjacent hex offset from a center.
   *
   * Matches HexUtilityService neighbor order (clockwise from east).
   */
  protected function getDirectionIndex(int $dq, int $dr): int {
    $dirs = [
      [1, 0], [1, -1], [0, -1], [-1, 0], [-1, 1], [0, 1],
    ];
    foreach ($dirs as $i => [$q, $r]) {
      if ($dq === $q && $dr === $r) {
        return $i;
      }
    }
    return -1;
  }

  /**
   * Resolve the canonical terrain type string for a hex payload.
   *
   * Hex records produced by room layout data carry `terrain_type`. Older or
   * externally sourced payloads may use `terrain`/`tile_type` as a scalar.
   * A hex with no terrain identity at all is a data contract violation and is
   * surfaced loudly rather than silently treated as open floor.
   *
   * @param array $hex_data
   *   Hex payload as returned by findHex().
   *
   * @return string
   *   Lowercased terrain type.
   *
   * @throws \RuntimeException
   *   When the hex payload carries no terrain identity.
   */
  protected function resolveHexTerrainType(array $hex_data): string {
    foreach ((array) ($hex_data['active_effects'] ?? []) as $effect) {
      $payload = is_array($effect['payload'] ?? NULL)
        ? $effect['payload']
        : [];
      if (($effect['kind'] ?? '') === 'terrain_overlay'
        && !empty($payload['difficult_terrain'])) {
        return 'rubble';
      }
    }
    foreach (['terrain_type', 'terrain', 'tile_type'] as $key) {
      $value = $hex_data[$key] ?? NULL;
      if (is_string($value) && trim($value) !== '') {
        return strtolower(trim($value));
      }
    }

    throw new \RuntimeException(sprintf(
      'Movement contract violation: hex (q=%s,r=%s) carries no terrain identity. '
      . 'Expected a non-empty "terrain_type" (or legacy "terrain"/"tile_type") string. Keys present: [%s]. '
      . 'Producer: room layout_data hex generation; consumer: MovementResolverService.',
      var_export($hex_data['q'] ?? NULL, TRUE),
      var_export($hex_data['r'] ?? NULL, TRUE),
      implode(', ', array_keys($hex_data))
    ));
  }

  /**
   * Look up a hex by q,r coordinates in dungeon_data.
   */
  protected function findHex(array $hex, array $dungeon_data): ?array {
    if (($dungeon_data['__scope_type'] ?? '') === 'level_movement') {
      $owner = $dungeon_data['indexed_owners'][$hex['q'] . ':' . $hex['r']] ?? NULL;
      if (is_array($owner) && isset($owner['hex'])) {
        return $owner['hex'];
      }
      $resolved = $this->resolveLevelMovementRoom($hex, $dungeon_data);
      if ($resolved === NULL) {
        return NULL;
      }
      return $this->findHex($resolved['local_hex'], $resolved['room']['movement']);
    }
    $scope = $this->normalizeMovementScope($dungeon_data);
    $matched = NULL;
    if (isset($scope['hex_lookup'])) {
      $matched = $scope['hex_lookup'][(int) $hex['q'] . ':' . (int) $hex['r']] ?? NULL;
    }
    else {
      $hexes = $scope['room_hexes'] !== [] ? $scope['room_hexes'] : $scope['hexes'];
      foreach ($hexes as $h) {
        if ((int) $h['q'] === (int) $hex['q'] && (int) $h['r'] === (int) $hex['r']) {
          $matched = $h;
          break;
        }
      }
    }
    if ($matched === NULL || $this->effectProjection === NULL) {
      return $matched;
    }
    $target_id = (string) ($matched['id'] ?? $matched['hex_id'] ?? ($hex['q'] . ':' . $hex['r']));
    return $this->effectProjection->project('hex', $target_id, $matched);
  }

  /**
   * Resolve room-scoped hex definitions from keyed or list-shaped payloads.
   *
   * @return array<int,array<string,mixed>>
   *   Room hex payloads.
   */
  protected function resolveRoomHexes(array $dungeon_data, string $room_id): array {
    return $this->resolveMovementRoom($dungeon_data, $room_id)['hexes'] ?? [];
  }

  private function resolveMovementRoom(array $dungeon_data, string $room_id): array {
    if ($room_id === '') {
      return [];
    }

    if (is_array($dungeon_data['rooms'][$room_id]['hexes'] ?? NULL)) {
      return $dungeon_data['rooms'][$room_id];
    }
    if (is_array($dungeon_data['hex_map']['rooms'][$room_id]['hexes'] ?? NULL)) {
      return $dungeon_data['hex_map']['rooms'][$room_id];
    }

    foreach ([
      (array) ($dungeon_data['rooms'] ?? []),
      (array) ($dungeon_data['hex_map']['rooms'] ?? []),
    ] as $rooms) {
      foreach ($rooms as $room) {
        if (($room['room_id'] ?? $room['id'] ?? '') !== $room_id || !is_array($room['hexes'] ?? NULL)) {
          continue;
        }
        return $room;
      }
    }

    return [];
  }

  /**
   * Normalize either a full dungeon payload or a minimal movement scope.
   *
   * @return array{
   *   __scope_type:string,
   *   active_room_id:string,
   *   room_hexes:array<int,array<string,mixed>>,
   *   hexes:array<int,array<string,mixed>>,
   *   is_underwater:bool
   * }
   *   Canonicalized movement lookup scope.
   */
  protected function normalizeMovementScope(array $payload): array {
    if (
      ($payload['__scope_type'] ?? '') === 'movement'
      && is_array($payload['room_hexes'] ?? NULL)
      && is_array($payload['hexes'] ?? NULL)
    ) {
      $scope = [
        '__scope_type' => 'movement',
        'active_room_id' => (string) ($payload['active_room_id'] ?? ''),
        'room_hexes' => $payload['room_hexes'],
        'hexes' => $payload['hexes'],
        'blocked_hexes' => $payload['blocked_hexes'] ?? [],
        'is_underwater' => !empty($payload['is_underwater']),
      ];
      if (isset($payload['hex_lookup'])) {
        $scope['hex_lookup'] = $payload['hex_lookup'];
      }
      return $scope;
    }

    $active_room_id = trim((string) (
      $payload['active_room_id']
      ?? $payload['current_room_id']
      ?? $payload['game_state']['active_room_id']
      ?? $payload['game_state']['encounter_context']['room_id']
      ?? $payload['encounter_context']['room_id']
      ?? ''
    ));

    $room = $this->resolveMovementRoom($payload, $active_room_id);
    $room_hexes = $this->resolveRoomHexes($payload, $active_room_id);
    $blocked_hexes = PlacementRules::movementBlockedHexes((array) ($room['obstacles'] ?? []));
    $hexes = [];
    if (is_array($payload['hexes'] ?? NULL)) {
      $hexes = $payload['hexes'];
    }
    elseif (is_array($payload['hexmap']['hexes'] ?? NULL)) {
      $hexes = $payload['hexmap']['hexes'];
    }

    return [
      '__scope_type' => 'movement',
      'active_room_id' => $active_room_id,
      'room_hexes' => $room_hexes,
      'hexes' => $hexes,
      'blocked_hexes' => $blocked_hexes,
      'is_underwater' => !empty($payload['is_underwater']),
    ];
  }

}
