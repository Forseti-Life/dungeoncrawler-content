<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Geometry;

/**
 * Plans solid infill without covering rooms or severing existing paths.
 */
final class DistrictInfillPlanner {

  /**
   * Checks whether existing infill has split an original walkable component.
   */
  public static function disconnectsPaths(array $room, array $room_hexes): bool {
    $buildings = [];
    foreach ((array) ($room['placements'] ?? []) as $placement) {
      if (($placement['definition_ref']['family'] ?? '') === 'obstacle' && count($placement['footprint'] ?? []) > 1) {
        $buildings[] = (string) $placement['instance_id'];
      }
    }
    if ($buildings === []) {
      return FALSE;
    }
    $other_occupied = PlacementRules::solidOccupancy($room, $buildings);
    $all_occupied = PlacementRules::solidOccupancy($room);
    $baseline = [];
    $remaining = [];
    foreach (PlacementRules::terrainByHex($room) as $key => $terrain) {
      if (in_array($terrain, PlacementRules::BLOCKING_TERRAIN, TRUE)
        || isset($other_occupied[$key]) || isset($room_hexes[$key])) {
        continue;
      }
      $baseline[$key] = TRUE;
      if (!isset($all_occupied[$key])) {
        $remaining[$key] = TRUE;
      }
    }
    return !self::preservesComponents($remaining, self::components($baseline));
  }

  /**
   * Builds a safe, non-mutating placement plan.
   *
   * @return array{items: array, keep_clear: array, rejected: array}
   *   Accepted commands, explicitly protected coordinates, and rejections.
   */
  public static function plan(array $room, array $district, array $items, array $definitions, array $requested_clear = []): array {
    if (count($items) > 200) {
      throw new \InvalidArgumentException('district_infill_plan_limit_200');
    }
    if (($district['kind'] ?? '') !== 'district') {
      throw new \DomainException('district_infill_requires_district');
    }
    $streets = array_values(array_filter($district['placements'] ?? [], static fn(array $p): bool =>
      ($p['room_id'] ?? '') === ($room['room_id'] ?? '') && ($p['room']['room_type'] ?? '') === 'street'));
    if (count($streets) !== 1) {
      throw new \DomainException('district_infill_street_ambiguous');
    }
    $street = $streets[0];
    $spec = ['origin' => $street['origin'], 'rotation_steps' => $street['rotation_steps']];
    $clear = PlacementRules::keptClear($room, ['keep_clear' => $requested_clear]);
    foreach ($district['placements'] as $placement) {
      if (($placement['placement_id'] ?? '') === $street['placement_id']) {
        continue;
      }
      if (empty($placement['resolved'])) {
        throw new \DomainException('district_infill_room_unresolved');
      }
      $other_spec = ['origin' => $placement['origin'], 'rotation_steps' => $placement['rotation_steps']];
      foreach ($placement['room']['hexes'] as $hex) {
        $local = RoomPlacementTransformer::toRoomLocal(RoomPlacementTransformer::toLevel($hex, $other_spec), $spec);
        $clear[RoomPlacementTransformer::hexKey($local)] = 'room';
      }
      foreach ($placement['room']['ports'] as $port) {
        $level = RoomPlacementTransformer::toLevelPort(['q' => $port['q'], 'r' => $port['r']], $port['edge'], $other_spec);
        $outside = RoomPlacementTransformer::neighbor($level, $level['edge']);
        $local = RoomPlacementTransformer::toRoomLocal($outside, $spec);
        $clear[RoomPlacementTransformer::hexKey($local)] = 'room_port';
      }
    }
    $terrain = PlacementRules::terrainByHex($room);
    $occupied = PlacementRules::solidOccupancy($room);
    $walkable = [];
    foreach ($terrain as $key => $type) {
      if (!in_array($type, PlacementRules::BLOCKING_TERRAIN, TRUE) && !isset($occupied[$key]) && ($clear[$key] ?? '') !== 'room') {
        $walkable[$key] = TRUE;
      }
    }
    $components = self::components($walkable);
    $accepted = [];
    $rejected = [];
    foreach ($items as $item) {
      $ref = $item['definition_ref'];
      $key = $ref['family'] . ':' . $ref['definition_id'] . ':' . $ref['version'];
      $definition = $definitions[$key] ?? NULL;
      if (!is_array($definition)) {
        throw new \DomainException('district_infill_definition_unavailable:' . $key);
      }
      $candidate = [
        'definition_ref' => $ref,
        'anchor_hex' => $item['anchor_hex'],
        'facing' => $item['facing'],
        'footprint' => $definition['footprint'],
      ];
      $refusal = PlacementRules::placementRefusal($terrain, $clear, $occupied, $candidate);
      $candidate_hexes = PlacementRules::placementHexes($candidate);
      $removed = [];
      if ($refusal === NULL) {
        foreach ($candidate_hexes as $hex) {
          $removed[RoomPlacementTransformer::hexKey($hex)] = TRUE;
        }
        if (!self::preservesLocalConnectivity($walkable, $removed, $components)) {
          $refusal = ['reason' => 'district_path_disconnected', 'blocker' => 'walkable_routes'];
        }
      }
      if ($refusal !== NULL) {
        $rejected[] = ['item' => $item, 'refusal' => $refusal];
        continue;
      }
      $accepted[] = $item;
      foreach ($candidate_hexes as $hex) {
        $key = RoomPlacementTransformer::hexKey($hex);
        $occupied[$key] = 'planned_infill';
        unset($walkable[$key]);
      }
    }
    return ['items' => $accepted, 'keep_clear' => $requested_clear, 'rejected' => $rejected];
  }

  /**
   * Checks that each affected component's boundary remains connected.
   */
  private static function preservesLocalConnectivity(array $walkable, array $removed, array $components): bool {
    $boundaries = [];
    foreach ($removed as $key => $_) {
      [$q, $r] = array_map('intval', explode(':', $key));
      for ($edge = 0; $edge < 6; $edge++) {
        $neighbor = RoomPlacementTransformer::neighbor(['q' => $q, 'r' => $r], $edge);
        $neighbor_key = RoomPlacementTransformer::hexKey($neighbor);
        if (isset($walkable[$neighbor_key]) && !isset($removed[$neighbor_key])) {
          $boundaries[$components[$neighbor_key]][$neighbor_key] = TRUE;
        }
      }
    }
    foreach ($boundaries as $targets) {
      if (count($targets) < 2) {
        continue;
      }
      $start = array_key_first($targets);
      $queue = [$start];
      $seen = [$start => TRUE];
      unset($targets[$start]);
      for ($i = 0; $i < count($queue) && $targets !== []; $i++) {
        [$q, $r] = array_map('intval', explode(':', $queue[$i]));
        for ($edge = 0; $edge < 6; $edge++) {
          $neighbor = RoomPlacementTransformer::neighbor(['q' => $q, 'r' => $r], $edge);
          $key = RoomPlacementTransformer::hexKey($neighbor);
          if (isset($walkable[$key]) && !isset($removed[$key]) && !isset($seen[$key])) {
            $seen[$key] = TRUE;
            unset($targets[$key]);
            $queue[] = $key;
          }
        }
      }
      if ($targets !== []) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Finds connected walkable components.
   *
   * @return array<string, int>
   *   Initial connected-component identifier by hex.
   */
  private static function components(array $walkable): array {
    $components = [];
    $component = 0;
    foreach ($walkable as $key => $_) {
      if (isset($components[$key])) {
        continue;
      }
      $component++;
      self::flood($key, $walkable, $components, $component);
    }
    return $components;
  }

  /**
   * Checks that no original component has been split.
   */
  private static function preservesComponents(array $walkable, array $original): bool {
    $seen = [];
    $visited_components = [];
    foreach ($walkable as $key => $_) {
      if (isset($seen[$key])) {
        continue;
      }
      $component = $original[$key];
      if (isset($visited_components[$component])) {
        return FALSE;
      }
      $visited_components[$component] = TRUE;
      self::flood($key, $walkable, $seen, $component);
    }
    return TRUE;
  }

  /**
   * Marks the connected walkable cells reachable from a starting cell.
   */
  private static function flood(string $start, array $walkable, array &$seen, int $component): void {
    $queue = [$start];
    $seen[$start] = $component;
    for ($i = 0; $i < count($queue); $i++) {
      [$q, $r] = array_map('intval', explode(':', $queue[$i]));
      for ($edge = 0; $edge < 6; $edge++) {
        $neighbor = RoomPlacementTransformer::neighbor(['q' => $q, 'r' => $r], $edge);
        $key = RoomPlacementTransformer::hexKey($neighbor);
        if (isset($walkable[$key]) && !isset($seen[$key])) {
          $seen[$key] = $component;
          $queue[] = $key;
        }
      }
    }
  }

}
