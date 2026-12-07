<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Geometry;

/**
 * Whether an obstacle or item may stand on a room hex.
 *
 * The one rule set behind the bulk placement commands and every tool that
 * looks for a free hex. Pure functions of a room aggregate.
 */
final class PlacementRules {

  /**
   * Terrain no placed object stands on.
   */
  public const BLOCKING_TERRAIN = ['void', 'wall'];

  /**
   * Hex key => terrain type for every hex of the room.
   *
   * @return array<string, string>
   */
  public static function terrainByHex(array $room): array {
    $map = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      $map[$hex['q'] . ':' . $hex['r']] = (string) ($hex['terrain_type'] ?? '');
    }
    return $map;
  }

  /**
   * Hexes a bulk command leaves empty: ports, the hex outside each, and any
   * hex the caller names in `keep_clear`.
   *
   * @return array<string, string>
   *   Reason ("port" or "caller") keyed by "q:r".
   */
  public static function keptClear(array $room, array $options): array {
    $clear = [];
    foreach ((array) ($options['keep_clear'] ?? []) as $hex) {
      $clear[((int) ($hex['q'] ?? PHP_INT_MAX)) . ':' . ((int) ($hex['r'] ?? PHP_INT_MAX))] = 'caller';
    }
    if (($options['keep_ports_clear'] ?? TRUE) !== FALSE) {
      foreach (['entry_ports', 'exit_ports'] as $bucket) {
        foreach ((array) ($room[$bucket] ?? []) as $port) {
          $hex = $port['hex'];
          $clear[$hex['q'] . ':' . $hex['r']] = 'port';
          $outside = RoomPlacementTransformer::neighbor($hex, (int) $port['edge']);
          $clear[$outside['q'] . ':' . $outside['r']] = 'port';
        }
      }
    }
    return $clear;
  }

  /**
   * Solid (actor and obstacle) placements by hex, leaving out `$moving`.
   *
   * @param list<string> $moving
   *   Instance IDs treated as already gone.
   *
   * @return array<string, string>
   *   Instance ID keyed by "q:r".
   */
  public static function solidOccupancy(array $room, array $moving = []): array {
    $occupied = [];
    foreach ((array) ($room['placements'] ?? []) as $placement) {
      if (in_array($placement['instance_id'] ?? NULL, $moving, TRUE)
        || !in_array($placement['definition_ref']['family'] ?? '', ['actor', 'obstacle'], TRUE)) {
        continue;
      }
      foreach (self::placementHexes($placement) as $hex) {
        $occupied[RoomPlacementTransformer::hexKey($hex)] = (string) $placement['instance_id'];
      }
    }
    return $occupied;
  }

  /**
   * Projects a placement's local footprint into room coordinates.
   *
   * @return list<array{q: int, r: int}>
   *   Occupied hexes in room coordinates.
   */
  public static function placementHexes(array $placement): array {
    $transform = [
      'origin' => $placement['anchor_hex'],
      'rotation_steps' => $placement['facing'],
    ];
    return array_map(
      static fn(array $offset): array => RoomPlacementTransformer::toLevel($offset, $transform),
      $placement['footprint'],
    );
  }

  /**
   * Checks every occupied cell of a proposed placement.
   *
   * @return array{reason: string, blocker: string}|null
   *   The first refusal, or NULL if the placement fits.
   */
  public static function placementRefusal(array $terrain_by_hex, array $clear, array $occupied, array $placement): ?array {
    $family = (string) ($placement['definition_ref']['family'] ?? '');
    foreach (self::placementHexes($placement) as $hex) {
      $refusal = self::refusal($terrain_by_hex, $clear, $occupied, $family, RoomPlacementTransformer::hexKey($hex));
      if ($refusal !== NULL) {
        return $refusal;
      }
    }
    return NULL;
  }

  /**
   * Indexes fixed multi-hex blocking obstacles from a runtime room.
   *
   * @return array<string, bool>
   *   Occupied hex keys.
   */
  public static function fixedObstacleOccupancy(array $obstacles): array {
    $occupied = [];
    foreach ($obstacles as $obstacle) {
      $footprint = $obstacle['footprint'] ?? NULL;
      if (!is_array($footprint) || count($footprint) <= 1) {
        continue;
      }
      $definition = $obstacle['campaign_definition'] ?? $obstacle['definition_snapshot']['payload'] ?? NULL;
      if (!is_array($definition)
        || !is_bool($definition['movable'] ?? NULL)
        || !is_bool($definition['movement']['blocks_movement'] ?? NULL)
        || !is_array($obstacle['position'] ?? NULL)
        || !is_int($obstacle['orientation'] ?? NULL)) {
        throw new \RuntimeException('Runtime contract violation: multi-hex obstacle is missing its immutable definition, position or orientation.');
      }
      if ($definition['movable'] || !$definition['movement']['blocks_movement']) {
        continue;
      }
      foreach (self::placementHexes([
        'anchor_hex' => $obstacle['position'],
        'footprint' => $footprint,
        'facing' => $obstacle['orientation'],
      ]) as $hex) {
        $occupied[RoomPlacementTransformer::hexKey($hex)] = TRUE;
      }
    }
    return $occupied;
  }

  /**
   * Every hex a runtime obstacle that blocks movement covers.
   *
   * Movable furniture still blocks entry until it is moved; single-hex and
   * multi-hex obstacles are treated alike.
   *
   * @return array<string, true>
   */
  public static function movementBlockedHexes(array $obstacles): array {
    $blocked = [];
    foreach ($obstacles as $obstacle) {
      if (!is_array($obstacle)) {
        throw new \RuntimeException('Runtime contract violation: malformed room obstacle.');
      }
      $covered = self::runtimeObstacleHexes($obstacle);
      if (!$covered['definition']['movement']['blocks_movement']) {
        continue;
      }
      foreach ($covered['hexes'] as $hex) {
        $blocked[RoomPlacementTransformer::hexKey($hex)] = TRUE;
      }
    }
    return $blocked;
  }

  /**
   * The one sight rule: only structural walls block line of sight.
   *
   * Furniture, counters, crates and other blockers stop movement but never
   * vision. Server perception scope and client LOS both read this.
   */
  public static function blocksSight(array $definition): bool {
    if (!is_string($definition['category'] ?? NULL)) {
      throw new \RuntimeException(sprintf('Runtime contract violation: obstacle definition %s has no category.', (string) ($definition['object_id'] ?? '?')));
    }
    return $definition['category'] === 'wall';
  }

  /**
   * Every hex a runtime room obstacle covers, with its definition payload.
   *
   * Runtime obstacles carry position/orientation/footprint (not the
   * placement anchor_hex/facing form) plus an immutable definition snapshot.
   *
   * @return array{definition: array, hexes: array<int, array{q:int,r:int}>}
   */
  public static function runtimeObstacleHexes(array $obstacle): array {
    $definition = $obstacle['campaign_definition'] ?? $obstacle['definition_snapshot']['payload'] ?? NULL;
    if (!is_array($definition)
      || !is_bool($definition['movable'] ?? NULL)
      || !is_bool($definition['movement']['blocks_movement'] ?? NULL)
      || !is_array($obstacle['position'] ?? NULL)) {
      throw new \RuntimeException(sprintf('Runtime contract violation: obstacle %s is missing its immutable definition or position.', (string) ($obstacle['instance_id'] ?? '?')));
    }
    $footprint = is_array($obstacle['footprint'] ?? NULL) && $obstacle['footprint'] !== []
      ? $obstacle['footprint']
      : [['q' => 0, 'r' => 0]];
    return [
      'definition' => $definition,
      'hexes' => self::placementHexes([
        'anchor_hex' => $obstacle['position'],
        'footprint' => $footprint,
        'facing' => (int) ($obstacle['orientation'] ?? 0),
      ]),
    ];
  }

  /**
   * Why an object may not stand on a hex, or NULL when it may.
   *
   * @return array{reason: string, blocker: string}|null
   */
  public static function refusal(array $terrain_by_hex, array $clear, array $occupied, string $family, string $key): ?array {
    if (!isset($terrain_by_hex[$key])) {
      return ['reason' => 'hex_not_in_room', 'blocker' => ''];
    }
    if (isset($clear[$key])) {
      return ['reason' => 'hex_kept_clear', 'blocker' => $clear[$key]];
    }
    if (in_array($terrain_by_hex[$key], self::BLOCKING_TERRAIN, TRUE)) {
      return ['reason' => 'hex_blocked_by_terrain', 'blocker' => $terrain_by_hex[$key]];
    }
    if (in_array($family, ['actor', 'obstacle'], TRUE) && isset($occupied[$key])) {
      return ['reason' => 'hex_blocked_by_object', 'blocker' => $occupied[$key]];
    }
    return NULL;
  }

}
