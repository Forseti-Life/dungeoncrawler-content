<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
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
    'void', 'wall', 'solid_rock', 'chasm', 'pit',
  ];

  protected HexUtilityService $hexUtility;

  public function __construct(HexUtilityService $hex_utility) {
    $this->hexUtility = $hex_utility;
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
  public function getCreatureSpeed(array $participant, string $movement_type = 'land'): int {
    $entity = !empty($participant['entity_ref']) ? (json_decode($participant['entity_ref'], TRUE) ?? []) : [];

    if ($movement_type === 'land') {
      $base = (int) ($participant['speed'] ?? $entity['speed'] ?? 25);
    }
    else {
      // Non-land speeds stored in entity_ref['speeds'][type] or entity_ref[type.'_speed'].
      $speeds = $entity['speeds'] ?? [];
      $base = (int) ($speeds[$movement_type] ?? $entity[$movement_type . '_speed'] ?? 0);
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
    }

    if ($base <= 0) {
      return 0;
    }

    // Apply stacking bonuses (largest of each type) and penalties.
    // REQ 2236: circumstance, item, status bonuses stack individually.
    $status_bonus = (int) ($entity['speed_status_bonus'] ?? 0);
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
    }
    if ($terrain_cost > 0 && is_array($participant = $dungeon_data['participant'] ?? NULL)) {
      $entity = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
      $entity = is_array($entity) ? $entity : [];
      $overrides = $entity['features']['featEffects']['feat_overrides'] ?? [];
      $favored = array_map(
        'strtolower',
        (array) ($entity['ranger_state']['favored_terrains'] ?? [])
      );
      if (!empty($overrides['wild-stride']['ignore_nonmagical_difficult_terrain'])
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
    $scope = $this->normalizeMovementScope($dungeon_data);
    if (isset($scope['blocked_hexes'][$hex['q'] . ':' . $hex['r']])) {
      return FALSE;
    }
    $hex_data = $this->findHex($hex, $scope);
    if (!$hex_data) {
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
  protected function findHex(array $hex, array $dungeon_data): ?array {    $scope = $this->normalizeMovementScope($dungeon_data);
    $hexes = $scope['room_hexes'] !== [] ? $scope['room_hexes'] : $scope['hexes'];
    foreach ($hexes as $h) {
      if ((int) $h['q'] === (int) $hex['q'] && (int) $h['r'] === (int) $hex['r']) {
        return $h;
      }
    }
    return NULL;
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
      return [
        '__scope_type' => 'movement',
        'active_room_id' => (string) ($payload['active_room_id'] ?? ''),
        'room_hexes' => $payload['room_hexes'],
        'hexes' => $payload['hexes'],
        'blocked_hexes' => $payload['blocked_hexes'] ?? [],
        'is_underwater' => !empty($payload['is_underwater']),
      ];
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
    $blocked_hexes = PlacementRules::fixedObstacleOccupancy((array) ($room['obstacles'] ?? []));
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
