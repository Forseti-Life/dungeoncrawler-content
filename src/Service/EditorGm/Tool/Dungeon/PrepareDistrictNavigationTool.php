<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Geometry\HexShapes;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;

/**
 * Carves the district entry route and blocks the remaining ground in one edit.
 */
final class PrepareDistrictNavigationTool implements EditorGmToolInterface {

  public function __construct(private readonly CanonicalRoomBuildService $rooms) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'prepare_district_navigation',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Prepare a district for play: carve a passable corridor from the district ground external entry port to the first room door, then make every other uncovered ground hex wall or void. Hexes beneath current room placements stay untouched, so rooms can be moved later and the tool can be rerun to rebuild the route. Publishes one street version and returns a repin plan.',
      TRUE,
      'CanonicalRoomBuildService::paintRoomTerrainMap()',
      [
        EditorGmToolDefinition::argument('street_placement_id', 'string', TRUE, 'Placement of the district ground.'),
        EditorGmToolDefinition::argument('first_room_placement_id', 'string', TRUE, 'First room reached from the district external entry.'),
        EditorGmToolDefinition::argument('width', 'integer', FALSE, 'Path width in hexes, 1 to 10; default 3.'),
        EditorGmToolDefinition::argument('path_terrain', 'string', FALSE, 'Passable path terrain; default dirt.'),
        EditorGmToolDefinition::argument('blocked_terrain', 'string', FALSE, 'Impassable terrain for the rest; wall or void, default wall.'),
        EditorGmToolDefinition::argument('reason', 'string', FALSE, 'Publication note.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $model = $context->model();
    $street = DungeonPlanSteps::placement(
      $model,
      EditorGmToolContext::requireString($arguments, 'street_placement_id'),
    );
    $first_room = DungeonPlanSteps::placement(
      $model,
      EditorGmToolContext::requireString($arguments, 'first_room_placement_id'),
    );
    $width = isset($arguments['width']) ? EditorGmToolContext::requireInt($arguments, 'width') : 3;
    if ($width < 1 || $width > 10) {
      throw new \InvalidArgumentException('district_navigation_width_invalid');
    }
    $path_terrain = trim((string) ($arguments['path_terrain'] ?? 'dirt'));
    $blocked_terrain = trim((string) ($arguments['blocked_terrain'] ?? 'wall'));
    if ($path_terrain === '' || !in_array($blocked_terrain, ['wall', 'void'], TRUE)) {
      throw new \InvalidArgumentException('district_navigation_terrain_invalid');
    }

    $street_draft = $this->rooms->editableRoomDraft((string) $street['room_id']);
    $street_room = $street_draft['room'];
    $from = DistrictGround::doorHex($context, $street, '', $street_room);
    $to = DistrictGround::doorHex($context, $first_room);
    $note = isset($arguments['reason']) ? trim((string) $arguments['reason']) : '';
    $applied_strips = [[$from, $to]];
    try {
      $result = self::applyStrips($context, $this->rooms, $street, $street_room, $applied_strips, [
        'width' => $width,
        'path_terrain' => $path_terrain,
        'blocked_terrain' => $blocked_terrain,
        'note' => $note !== '' ? $note : 'District entry path carved and remaining ground blocked.',
        'what' => sprintf('%d-hex wide %s route with remaining ground set to %s', $width, $path_terrain, $blocked_terrain),
        'flatten_elevation' => ($arguments['elevation'] ?? NULL) === 'set',
      ]);
    }
    catch (\DomainException $exception) {
      if (!str_starts_with($exception->getMessage(), 'canonical_room_terrain_unchanged:')) {
        throw $exception;
      }
      $plan = self::planStrips($context, $street, $street_room, [[$from, $to]], [
        'width' => $width,
        'path_terrain' => $path_terrain,
        'blocked_terrain' => $blocked_terrain,
      ]);
      return [
        'already_configured' => TRUE,
        'room_id' => (string) $street['room_id'],
        'version_id' => (string) ($street_draft['base_version_id'] ?? ''),
        'path_hexes' => count($plan['path']),
        'blocked_hexes' => count($plan['blocked']),
        'assistant_response' => 'The district navigation path is already configured with the requested terrain; no new room version is needed.',
        'next_step' => 'Validate the dungeon and continue.',
      ];
    }
    $result['external_entry'] = $from;
    $result['first_room_entry'] = $to;
    $result['width'] = $width;
    $result['room_movement'] = 'Current room footprints are excluded from terrain edits. Rooms may move over the underlay without terrain validation errors; rerun prepare_district_navigation after the move.';
    if (($arguments['elevation'] ?? NULL) === 'set' && array_key_exists('elevation_ft', $arguments)) {
      $plan = self::planStrips($context, $street, $street_room, $applied_strips, [
        'width' => $width,
        'path_terrain' => $path_terrain,
        'blocked_terrain' => $blocked_terrain,
        'include_path' => TRUE,
      ]);
      $result['elevation_plan'] = self::planElevation($street_room, $plan['path'], (int) $arguments['elevation_ft']);
      $result['elevation_plan_sequence'] = 1;
    }
    $result['next_step'] = 'Apply the repin plan, then validate. After any later room move or reflow, rerun prepare_district_navigation to redraw the entry route.';
    return $result;
  }

  /**
   * Plans passable strips across district ground by terrain only.
   *
   * Shared by the GM tool and the district generator so both carve routes
   * with the same HexShapes::strip geometry, DistrictGround::split exclusions
   * and blocked remainder.
   *
   * @param array<string, mixed> $street
   *   The street placement from the dungeon model.
   * @param array<string, mixed> $street_room
   *   Room payload of the street.
   * @param list<array{0: array{q: int, r: int}, 1: array{q: int, r: int}}> $strips
   *   Level-space endpoint pairs; each pair yields one HexShapes::strip path.
   * @param array{width: int, path_terrain: string, blocked_terrain: string, include_path?: bool, exact_steps?: list<list<array{q: int, r: int}>>} $options
   *   Width 1..10, passable path terrain, impassable blocked terrain (wall or
   *   void), whether the plan carries the ordered path hex list, and optional
   *   exact corridor steps (each a list of level-space hexes) carved in
   *   addition to the wide strips.
   *
   * @return array{path: array<string, array{q: int, r: int}>, blocked: array<string, array{q: int, r: int}>, ground_split: array{paint: list<array{q: int, r: int}>, under_rooms: int, off_ground: int}, path_split: array{paint: list<array{q: int, r: int}>, under_rooms: int, off_ground: int}, path_terrain: string, blocked_terrain: string, width: int}
   */
  public static function planStrips(
    DungeonEditorGmToolContext $context,
    array $street,
    array $street_room,
    array $strips,
    array $options,
  ): array {
    $width = (int) ($options['width'] ?? 3);
    if ($width < 1 || $width > 10) {
      throw new \InvalidArgumentException('district_navigation_width_invalid');
    }
    $path_terrain = trim((string) ($options['path_terrain'] ?? 'dirt'));
    $blocked_terrain = trim((string) ($options['blocked_terrain'] ?? 'wall'));
    if ($path_terrain === '' || !in_array($blocked_terrain, ['wall', 'void'], TRUE)) {
      throw new \InvalidArgumentException('district_navigation_terrain_invalid');
    }
    $path_level = [];
    // Exact corridor steps: a strip narrower than the requested width
    // (district generation falls back to a 1-hex step where a wide strip
    // would leave the district ground) still carves the exact endpoint cells.
    foreach ((array) ($options['exact_steps'] ?? []) as $step) {
      foreach ($step as $hex) {
        $path_level[HexShapes::key($hex)] = $hex;
      }
    }
    foreach ($strips as $strip) {
      foreach (HexShapes::strip($strip[0], $strip[1], $width) as $hex) {
        $path_level[HexShapes::key($hex)] = $hex;
      }
    }
    if ($path_level === []) {
      throw new \DomainException('district_navigation_path_unavailable');
    }
    // The ground is the street room payload itself (room-local hexes); the
    // level-space split only tells which strip hexes stand on clear ground.
    $ground = [];
    foreach ((array) $street_room['hexes'] as $hex) {
      $ground[RoomPlacementTransformer::hexKey($hex)] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
    }
    $path_split = DistrictGround::split($context, $street, array_values($path_level), $ground);
    if ($path_split['paint'] === [] && empty($options['include_path'])) {
      throw new \DomainException('district_navigation_path_unavailable');
    }
    $ground_level = array_map(
      static fn(array $hex): array => RoomPlacementTransformer::toLevel($hex, $street),
      $ground,
    );
    $ground_split = DistrictGround::split($context, $street, $ground_level, $ground);
    $path = [];
    foreach ($path_split['paint'] as $hex) {
      $path[HexShapes::key($hex)] = $hex;
    }
    // The generator carves routes before the placement is repinned to the
    // street's new version, so occupancy cannot confirm every strip hex yet.
    // With include_path the strip geometry decides the path; the GM tool on a
    // resolved placement calls split() with include_path unset and repaints
    // the same hexes because the published ground already matches.
    if (!empty($options['include_path'])) {
      foreach ($path_level as $level_hex) {
        $local = RoomPlacementTransformer::toRoomLocal($level_hex, $street);
        $key = RoomPlacementTransformer::hexKey($local);
        if (isset($ground[$key])) {
          $path[$key] = $ground[$key];
        }
      }
    }
    if ($path === []) {
      throw new \DomainException('district_navigation_path_unavailable');
    }
    $blocked = [];
    foreach (array_diff_key($ground, $path) as $key => $hex) {
      $blocked[$key] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
    }
    return [
      'path' => $path,
      'blocked' => $blocked,
      'ground_split' => $ground_split,
      'path_split' => $path_split,
      'path_terrain' => $path_terrain,
      'blocked_terrain' => $blocked_terrain,
      'width' => $width,
    ];
  }

  /**
   * Paints a planned strip layout through CanonicalRoomBuildService.
   *
   * @param array<string, mixed> $street
   *   The street placement from the dungeon model.
   * @param array<string, mixed> $street_room
   *   Room payload of the street.
   * @param list<array{0: array{q: int, r: int}, 1: array{q: int, r: int}}> $strips
   *   Level-space endpoint pairs.
   * @param array{width: int, path_terrain: string, blocked_terrain: string, note: string, what: string} $options
   *   Planner options plus publication note and repin summary.
   *
   * @return array<string, mixed>
   *   Build result, counts, command plan (repin) and next step.
   */
  public static function applyStrips(
    DungeonEditorGmToolContext $context,
    CanonicalRoomBuildService $rooms,
    array $street,
    array $street_room,
    array $strips,
    array $options,
  ): array {
    $plan = self::planStrips($context, $street, $street_room, $strips, $options);
    $regions = [];
    // The path is painted last so straddling width overlap stays passable.
    if ($plan['blocked'] !== []) {
      $regions[] = ['hexes' => array_values($plan['blocked']), 'terrain_type' => $plan['blocked_terrain']];
    }
    $regions[] = ['hexes' => array_values($plan['path']), 'terrain_type' => $plan['path_terrain']];
    $built = $rooms->paintRoomTerrainMap(
      (string) $street['room_id'],
      $regions,
      trim((string) ($options['note'] ?? 'District navigation terrain applied.')),
    );
    if (!empty($options['flatten_elevation']) && $plan['path'] !== []) {
      // The room payload may carry authored hex elevations, while the
      // compiled surface uses the district elevation profile whenever the
      // hex elevation is 0. Level to the requested target only when the
      // profile would otherwise leave a route step above the traversal
      // step; a profile that is already flat keeps its zero elevations.
      $target_elevation = isset($options['elevation_ft']) ? (int) $options['elevation_ft'] : NULL;
      $profile = self::planElevation($street_room, $plan['path'], $target_elevation);
      if ($profile !== []) {
        try {
          $rooms->setHexElevations(
            (string) $street['room_id'],
            $profile,
            trim((string) ($options['note'] ?? 'District navigation terrain applied.')) . ' Route elevations leveled.',
          );
        }
        catch (\DomainException $exception) {
          if (!str_starts_with($exception->getMessage(), 'canonical_room_hex_elevation_unchanged:')) {
            throw $exception;
          }
        }
      }
    }
    return DistrictGround::result($context, $street, $built, [
      'width' => $plan['width'],
      'path_hexes' => count($plan['path']),
      'blocked_hexes' => count($plan['blocked']),
      'skipped_under_rooms' => $plan['ground_split']['under_rooms'],
      'skipped_off_ground' => $plan['ground_split']['off_ground'],
      'path_skipped_under_rooms' => $plan['path_split']['under_rooms'],
    ], (string) ($options['what'] ?? 'District navigation terrain applied.'));
  }

  /**
   * Builds the published-room elevation profile that levels planned path hexes.
   *
   * @param array<string, mixed> $street_room
   *   Published room payload after terrain painting.
   * @param array<string, array{q: int, r: int}> $path
   *   Room-local hexes to level.
   * @param int $elevation_ft
   *   Target elevation in feet (-20..20).
   *
   * @return list<array{q: int, r: int, elevation_ft: int}>
   *   Profile points for CanonicalRoomBuildService::setHexElevations().
   */
  public static function planElevation(
    array $street_room,
    array $path,
    ?int $elevation_ft = NULL,
  ): array {
    if ($elevation_ft !== NULL && ($elevation_ft < -20 || $elevation_ft > 20)) {
      throw new \InvalidArgumentException('district_navigation_elevation_invalid');
    }
    $current = [];
    foreach ((array) $street_room['hexes'] as $hex) {
      $current[RoomPlacementTransformer::hexKey($hex)] = (int) ($hex['elevation_ft'] ?? 0);
    }
    $profile = [];
    foreach ($path as $hex) {
      $key = RoomPlacementTransformer::hexKey($hex);
      if (!array_key_exists($key, $current)) {
        continue;
      }
      $target = $elevation_ft ?? ($current[$key] !== 0 ? 0 : NULL);
      if ($target === NULL || $current[$key] === $target) {
        continue;
      }
      $profile[] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r'], 'elevation_ft' => $target];
    }
    return $profile;
  }

}
