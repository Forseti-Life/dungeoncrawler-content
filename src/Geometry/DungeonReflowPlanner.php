<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Geometry;

use Drupal\dungeoncrawler_content\Service\MovementResolverService;

/**
 * Computes deterministic compact or expanded layouts without mutating drafts.
 */
final class DungeonReflowPlanner {

  /**
   * Packs room and ground-object footprints with the requested clear gap.
   *
   * Ground is a containing room, not an item to pack. Room contents remain
   * in their room; only placements directly on the ground move independently.
   */
  public static function plan(array $placements, ?array $street, ?array $ground, string $mode, int $gap, int $buffer): array {
    if (!in_array($mode, ['compact', 'expand'], TRUE) || $gap < 0 || $gap > 20 || $buffer < 1 || $buffer > 50) {
      throw new \InvalidArgumentException('dungeon_reflow_parameters_invalid');
    }
    $items = [];
    foreach ($placements as $placement) {
      if (empty($placement['resolved'])) {
        throw new \DomainException('dungeon_reflow_unresolved_room');
      }
      if ($street !== NULL && $placement['placement_id'] === $street['placement_id']) {
        continue;
      }
      $offsets = [];
      foreach ($placement['room']['hexes'] as $hex) {
        $offsets[] = RoomPlacementTransformer::toLevel($hex, [
          'origin' => ['q' => 0, 'r' => 0],
          'rotation_steps' => $placement['rotation_steps'],
        ]);
      }
      if ($offsets === []) {
        throw new \DomainException('dungeon_reflow_empty_room');
      }
      $items[] = [
        'kind' => 'room',
        'id' => $placement['placement_id'],
        'origin' => $placement['origin'],
        'offsets' => $offsets,
      ];
    }
    if ($street !== NULL && $ground !== NULL) {
      foreach ((array) ($ground['placements'] ?? []) as $object) {
        $origin = RoomPlacementTransformer::toLevel($object['anchor_hex'], $street);
        $offsets = [];
        foreach (PlacementRules::placementHexes($object) as $hex) {
          $level = RoomPlacementTransformer::toLevel($hex, $street);
          $offsets[] = ['q' => $level['q'] - $origin['q'], 'r' => $level['r'] - $origin['r']];
        }
        $items[] = ['kind' => 'object', 'id' => $object['instance_id'], 'origin' => $origin, 'offsets' => $offsets];
      }
    }
    if ($items === [] || count($items) > 500) {
      throw new \DomainException('dungeon_reflow_item_count_invalid');
    }
    $original = [];
    foreach ($items as $item) {
      foreach ($item['offsets'] as $offset) {
        $hex = ['q' => $item['origin']['q'] + $offset['q'], 'r' => $item['origin']['r'] + $offset['r']];
        $key = HexShapes::key($hex);
        $owner = $item['kind'] . ':' . $item['id'];
        if (isset($original[$key]) && $original[$key] !== $owner) {
          throw new \DomainException('dungeon_reflow_overlapping_items_require_manual_review');
        }
        $original[$key] = $owner;
      }
    }
    $q = $r = 0.0;
    foreach ($items as &$item) {
      $item['centre'] = self::centre($item['origin'], $item['offsets']);
      $q += $item['centre']['q'];
      $r += $item['centre']['r'];
    }
    unset($item);
    $centre = ['q' => (int) round($q / count($items)), 'r' => (int) round($r / count($items))];
    usort($items, static function (array $a, array $b) use ($centre): int {
      $distance = HexShapes::distance($a['centre'], $centre) <=> HexShapes::distance($b['centre'], $centre);
      return $distance ?: (count($b['offsets']) <=> count($a['offsets']) ?: strcmp($a['id'], $b['id']));
    });
    $factor = $mode === 'compact' ? 0.4 : 1.5;
    $forbidden = [];
    $occupied = [];
    $moves = [];
    $object_moves = [];
    foreach ($items as $item) {
      $desired = [
        'q' => $item['origin']['q'] + (int) round(($centre['q'] - $item['centre']['q']) * (1 - $factor)),
        'r' => $item['origin']['r'] + (int) round(($centre['r'] - $item['centre']['r']) * (1 - $factor)),
      ];
      $chosen = NULL;
      for ($radius = 0; $radius <= 250 && $chosen === NULL; $radius++) {
        foreach (HexShapes::ring($desired, $radius) as $candidate) {
          $fits = TRUE;
          foreach ($item['offsets'] as $offset) {
            $q = $candidate['q'] + $offset['q'];
            $r = $candidate['r'] + $offset['r'];
            if (abs($q) > 1000 || abs($r) > 1000 || isset($forbidden[$q . ':' . $r])) {
              $fits = FALSE;
              break;
            }
          }
          if ($fits) {
            $chosen = $candidate;
            break;
          }
        }
      }
      if ($chosen === NULL) {
        throw new \DomainException('dungeon_reflow_no_placement:' . $item['id']);
      }
      foreach ($item['offsets'] as $offset) {
        $hex = ['q' => $chosen['q'] + $offset['q'], 'r' => $chosen['r'] + $offset['r']];
        $occupied[HexShapes::key($hex)] = $hex;
        foreach (HexShapes::disk($hex, $gap) as $reserved) {
          $forbidden[HexShapes::key($reserved)] = TRUE;
        }
      }
      if ($item['kind'] === 'room') {
        $moves[] = ['placement_id' => $item['id'], 'origin' => $chosen];
      }
      else {
        $object_moves[] = [
          'instance_id' => $item['id'],
          'anchor_hex' => RoomPlacementTransformer::toRoomLocal($chosen, $street),
        ];
      }
    }
    $min_q = $min_r = $min_s = PHP_INT_MAX;
    $max_q = $max_r = $max_s = PHP_INT_MIN;
    foreach ($occupied as $hex) {
      $sum = $hex['q'] + $hex['r'];
      $min_q = min($min_q, $hex['q']);
      $max_q = max($max_q, $hex['q']);
      $min_r = min($min_r, $hex['r']);
      $max_r = max($max_r, $hex['r']);
      $min_s = min($min_s, $sum);
      $max_s = max($max_s, $sum);
    }
    $bounds = [
      'min_q' => $min_q - $buffer,
      'max_q' => $max_q + $buffer,
      'min_r' => $min_r - $buffer,
      'max_r' => $max_r + $buffer,
      'min_sum' => $min_s - $buffer,
      'max_sum' => $max_s + $buffer,
    ];
    if ($mode === 'expand' && $street !== NULL && $ground !== NULL) {
      foreach ($ground['hexes'] as $hex) {
        $level = RoomPlacementTransformer::toLevel($hex, $street);
        $sum = $level['q'] + $level['r'];
        $bounds['min_q'] = min($bounds['min_q'], $level['q'] - 1);
        $bounds['max_q'] = max($bounds['max_q'], $level['q'] + 1);
        $bounds['min_r'] = min($bounds['min_r'], $level['r'] - 1);
        $bounds['max_r'] = max($bounds['max_r'], $level['r'] + 1);
        $bounds['min_sum'] = min($bounds['min_sum'], $sum - 1);
        $bounds['max_sum'] = max($bounds['max_sum'], $sum + 1);
      }
    }
    $result = [
      'centre' => $centre,
      'bounds' => $bounds,
      'moves' => $moves,
      'object_moves' => $object_moves,
      'occupied_count' => count($occupied),
    ];
    $before = self::enclosingArea(array_keys($original));
    $after = self::enclosingArea(array_keys($occupied));
    if (count($items) > 1 || $street === NULL) {
      if (($mode === 'compact' && $after >= $before) || ($mode === 'expand' && $after <= $before)) {
        throw new \DomainException('dungeon_reflow_area_not_changed_in_requested_direction');
      }
    }
    $result['layout_hexes_before'] = $before;
    $result['layout_hexes_after'] = $after;
    if ($street !== NULL && $ground !== NULL) {
      $result['ground'] = self::groundLayout($street, $ground, $result['bounds'], $object_moves);
    }
    return $result;
  }

  /**
   * Counts cells in the smallest axial-bounded enclosure of a footprint.
   */
  private static function enclosingArea(array $keys): int {
    $min_q = $min_r = $min_s = PHP_INT_MAX;
    $max_q = $max_r = $max_s = PHP_INT_MIN;
    foreach ($keys as $key) {
      [$q, $r] = array_map('intval', explode(':', $key));
      $min_q = min($min_q, $q);
      $max_q = max($max_q, $q);
      $min_r = min($min_r, $r);
      $max_r = max($max_r, $r);
      $min_s = min($min_s, $q + $r);
      $max_s = max($max_s, $q + $r);
    }
    $count = 0;
    for ($q = $min_q; $q <= $max_q; $q++) {
      $count += max(0, min($max_r, $max_s - $q) - max($min_r, $min_s - $q) + 1);
    }
    return $count;
  }

  /**
   * Builds a buffered street while retaining authored terrain and ports.
   */
  private static function groundLayout(array $street, array $ground, array $bounds, array $object_moves): array {
    if (!empty($ground['obstacles']) || !empty($ground['hazards'])) {
      throw new \DomainException('dungeon_reflow_ground_features_require_manual_review');
    }
    $existing = [];
    $templates = [];
    foreach ($ground['hexes'] as $hex) {
      $existing[HexShapes::key($hex)] = $hex;
      $template = array_intersect_key($hex, array_flip(['terrain_type', 'elevation_ft', 'lighting']));
      $key = json_encode($template, JSON_THROW_ON_ERROR);
      $templates[$key] = ($templates[$key] ?? 0) + 1;
    }
    if ($templates === []) {
      throw new \DomainException('dungeon_reflow_empty_ground');
    }
    arsort($templates);
    $template = json_decode((string) array_key_first($templates), TRUE, 512, JSON_THROW_ON_ERROR);
    if (in_array($template['terrain_type'] ?? '', MovementResolverService::IMPASSABLE_TERRAIN_TYPES, TRUE)) {
      throw new \DomainException('dungeon_reflow_ground_impassable');
    }
    foreach ($existing as $hex) {
      if (array_diff_key($hex, ['q' => TRUE, 'r' => TRUE]) != $template) {
        throw new \DomainException('dungeon_reflow_custom_ground_requires_manual_review');
      }
    }
    $hexes = [];
    $remaining = $existing;
    $level_set = [];
    for ($q = $bounds['min_q']; $q <= $bounds['max_q']; $q++) {
      $low = max($bounds['min_r'], $bounds['min_sum'] - $q);
      $high = min($bounds['max_r'], $bounds['max_sum'] - $q);
      for ($r = $low; $r <= $high; $r++) {
        if (abs($q) > 1000 || abs($r) > 1000 || count($hexes) >= 50000) {
          throw new \DomainException('dungeon_reflow_ground_out_of_bounds');
        }
        $local = RoomPlacementTransformer::toRoomLocal(['q' => $q, 'r' => $r], $street);
        if (abs($local['q']) > 1000 || abs($local['r']) > 1000) {
          throw new \DomainException('dungeon_reflow_ground_out_of_bounds');
        }
        $key = HexShapes::key($local);
        $hexes[] = $existing[$key] ?? ($local + $template);
        unset($remaining[$key]);
        $level_set[$q . ':' . $r] = TRUE;
      }
    }
    foreach ($remaining as $hex) {
      $fields = array_diff_key($hex, ['q' => TRUE, 'r' => TRUE]);
      if ($fields != $template) {
        throw new \DomainException('dungeon_reflow_would_remove_authored_ground');
      }
    }
    $boundary = [];
    foreach ($level_set as $key => $_) {
      [$q, $r] = array_map('intval', explode(':', $key));
      for ($edge = 0; $edge < 6; $edge++) {
        $neighbor = RoomPlacementTransformer::neighbor(['q' => $q, 'r' => $r], $edge);
        if (!isset($level_set[HexShapes::key($neighbor)])) {
          $boundary[] = ['q' => $q, 'r' => $r, 'edge' => $edge];
        }
      }
    }
    $ports = [];
    $used = [];
    foreach (['entry_ports', 'exit_ports'] as $bucket) {
      foreach ($ground[$bucket] as $port) {
        $old = RoomPlacementTransformer::toLevel($port['hex'], $street);
        $best = NULL;
        $distance = PHP_INT_MAX;
        foreach ($boundary as $candidate) {
          $key = HexShapes::key($candidate);
          $d = HexShapes::distance($old, $candidate);
          if (!isset($used[$key]) && $d < $distance) {
            $best = $candidate;
            $distance = $d;
          }
        }
        if ($best === NULL) {
          throw new \DomainException('dungeon_reflow_no_port_boundary');
        }
        $used[HexShapes::key($best)] = TRUE;
        $ports[] = [
          'bucket' => $bucket,
          'port_id' => $port['port_id'],
          'hex' => RoomPlacementTransformer::toRoomLocal($best, $street),
          'edge' => RoomPlacementTransformer::rotateEdge($best['edge'], 6 - $street['rotation_steps']),
        ];
      }
    }
    return ['hexes' => $hexes, 'reflow' => ['objects' => $object_moves, 'ports' => $ports]];
  }

  /**
   * Finds the approximate centre of one translated footprint.
   */
  private static function centre(array $origin, array $offsets): array {
    $q = $r = 0;
    foreach ($offsets as $offset) {
      $q += $offset['q'];
      $r += $offset['r'];
    }
    return [
      'q' => $origin['q'] + (int) round($q / count($offsets)),
      'r' => $origin['r'] + (int) round($r / count($offsets)),
    ];
  }

}
