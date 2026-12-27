<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Geometry\DistrictLevelTransition;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Pure cross-district elevation reconciliation planner for DG-014b.
 *
 * Compares R14 cells that belong to adjacent R10 district parents and share
 * an H3 neighbor edge. Effective elevations follow the same precedence as the
 * surface compiler: normalized elevation profile, base override, then default
 * zero. Cells carrying a DistrictLevelTransition marker are locked to their
 * transition elevation.
 *
 * The service only reads its inputs and returns a deterministic adjustment
 * plan. It never mutates district aggregates, persists data, or publishes.
 */
final class DistrictElevationEdgeReconciler {

  public const SCHEMA_VERSION = 'district-elevation-edge-plan-v1';

  public const BASIS = 'adjacent-r10-r14-h3-neighbor-border';

  public const POLICY = 'locked-transition-or-border-component-minimum';

  private const STEP_FT = 5;

  /**
   * Build a deterministic elevation edge adjustment plan for districts.
   *
   * @param array<int|string, array<string, mixed>> $districts
   *   District aggregates keyed arbitrarily. Each must contain dungeon_id.
   * @param callable|null $room_version
   *   Optional room version resolver used to read DistrictLevelTransition
   *   markers from room placements. When omitted, only base district
   *   overrides can contribute transition markers.
   *
   * @return array<string, mixed>
   *   Read-only reconciliation plan.
   */
  public function reconcile(array $districts, ?callable $room_version = NULL): array {
    $skipped = [];
    $warnings = [];
    $entries = [];
    foreach ($districts as $index => $district) {
      if (!is_array($district)) {
        throw new \InvalidArgumentException(sprintf('District at index %s must be an aggregate array.', (string) $index));
      }
      $district_id = $district['dungeon_id'] ?? NULL;
      if (!is_string($district_id) || $district_id === '') {
        throw new \InvalidArgumentException(sprintf('District at index %s must contain a non-empty dungeon_id.', (string) $index));
      }
      if (isset($entries[$district_id])) {
        throw new \InvalidArgumentException(sprintf('Duplicate district id "%s" supplied for elevation edge reconciliation.', $district_id));
      }
      if (($district['kind'] ?? NULL) !== 'district') {
        $skipped[] = ['district_id' => $district_id, 'reason' => 'not_a_district'];
        continue;
      }
      try {
        $origin = H3SpatialHelper::districtOrigin($district);
      }
      catch (\InvalidArgumentException) {
        $skipped[] = ['district_id' => $district_id, 'reason' => 'h3_origin_invalid'];
        continue;
      }
      if ($origin === NULL) {
        $skipped[] = ['district_id' => $district_id, 'reason' => 'h3_origin_missing'];
        continue;
      }
      $entries[$district_id] = ['district' => $district, 'origin' => $origin];
    }
    ksort($entries, SORT_STRING);
    usort($skipped, static fn(array $a, array $b): int => strcmp($a['district_id'], $b['district_id']));

    $prepared = [];
    foreach ($entries as $district_id => $entry) {
      $district_id = (string) $district_id;
      $origin = $entry['origin'];
      $anchor = H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      );
      $r10 = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
      $prepared[$district_id] = $this->prepareDistrict(
        $entry['district'],
        $district_id,
        $origin,
        $anchor,
        $r10,
        $room_version,
        $warnings,
      );
    }

    $r10_districts = [];
    foreach ($prepared as $district_id => $state) {
      $r10_districts[$state['r10']][$district_id] = TRUE;
    }
    $r10_disks = [];
    foreach (array_keys($r10_districts) as $r10) {
      $r10_disks[$r10] = array_fill_keys(H3SpatialHelper::h3GridDisk((string) $r10, 1), TRUE);
    }

    $adjacent_pairs = [];
    $adjacency = [];
    $district_ids = array_keys($prepared);
    $district_count = count($district_ids);
    for ($i = 0; $i < $district_count; $i++) {
      for ($j = $i + 1; $j < $district_count; $j++) {
        $id_a = (string) $district_ids[$i];
        $id_b = (string) $district_ids[$j];
        $r10_a = (string) $prepared[$id_a]['r10'];
        $r10_b = (string) $prepared[$id_b]['r10'];
        if ($r10_a === $r10_b || !isset($r10_disks[$r10_a][$r10_b])) {
          continue;
        }
        $adjacent_pairs[] = [
          'district_a' => $id_a,
          'district_b' => $id_b,
          'r10_a' => $r10_a,
          'r10_b' => $r10_b,
        ];
        $adjacency[$id_a][$id_b] = TRUE;
        $adjacency[$id_b][$id_a] = TRUE;
      }
    }

    $cell_index = [];
    foreach ($prepared as $district_id => $state) {
      if (!isset($adjacency[$district_id])) {
        continue;
      }
      foreach ($state['cells'] as $cell) {
        $cell_index[$cell['h3_index_res14']][] = [
          'district_id' => $district_id,
          'cell' => $cell,
        ];
      }
    }

    $vertex_id = static fn(string $district_id, string $h3): string => $district_id . '|' . $h3;
    $edges = [];
    foreach ($prepared as $district_a => $state_a) {
      if (!isset($adjacency[$district_a])) {
        continue;
      }
      foreach ($state_a['cells'] as $cell_a) {
        $disk = H3SpatialHelper::h3GridDisk($cell_a['h3_index_res14'], 1);
        array_shift($disk);
        foreach ($disk as $neighbor_h3) {
          foreach ($cell_index[$neighbor_h3] ?? [] as $other) {
            $district_b = $other['district_id'];
            if ($district_b === $district_a || !isset($adjacency[$district_a][$district_b])) {
              continue;
            }
            $cell_b = $other['cell'];
            if ($district_a < $district_b) {
              $a = $cell_a;
              $b = $cell_b;
              $id_a = $district_a;
              $id_b = $district_b;
            }
            else {
              $a = $cell_b;
              $b = $cell_a;
              $id_a = $district_b;
              $id_b = $district_a;
            }
            $edge_key = $id_a . '|' . $a['h3_index_res14'] . '|' . $id_b . '|' . $b['h3_index_res14'];
            $edges[$edge_key] = [
              'key' => $edge_key,
              'a_id' => $id_a,
              'b_id' => $id_b,
              'a' => $a,
              'b' => $b,
              'a_vertex' => $vertex_id($id_a, $a['h3_index_res14']),
              'b_vertex' => $vertex_id($id_b, $b['h3_index_res14']),
              'matched' => $a['elevation_ft'] === $b['elevation_ft'],
            ];
          }
        }
      }
    }
    ksort($edges, SORT_STRING);

    $all_vertices = [];
    $graph = [];
    foreach ($edges as $edge) {
      foreach ([$edge['a_vertex'], $edge['b_vertex']] as $endpoint) {
        $all_vertices[$endpoint] = TRUE;
        $graph[$endpoint] = $graph[$endpoint] ?? [];
      }
      $graph[$edge['a_vertex']][$edge['b_vertex']] = $edge['key'];
      $graph[$edge['b_vertex']][$edge['a_vertex']] = $edge['key'];
    }
    ksort($all_vertices, SORT_STRING);

    $vertex_cells = [];
    foreach ($edges as $edge) {
      $vertex_cells[$edge['a_vertex']] = $edge['a'];
      $vertex_cells[$edge['b_vertex']] = $edge['b'];
    }
    ksort($vertex_cells, SORT_STRING);

    $edge_targets = [];
    $vertex_targets = [];
    $unresolved = [];
    $visited = [];
    foreach (array_keys($all_vertices) as $start) {
      if (isset($visited[$start])) {
        continue;
      }
      $queue = [$start];
      $visited[$start] = TRUE;
      $component_vertices = [];
      $component_edge_keys = [];
      while ($queue !== []) {
        $vertex = array_shift($queue);
        $component_vertices[] = $vertex;
        $neighbor_vertices = array_keys($graph[$vertex] ?? []);
        sort($neighbor_vertices, SORT_STRING);
        foreach ($neighbor_vertices as $neighbor) {
          $component_edge_keys[$graph[$vertex][$neighbor]] = TRUE;
          if (!isset($visited[$neighbor])) {
            $visited[$neighbor] = TRUE;
            $queue[] = $neighbor;
          }
        }
      }
      sort($component_vertices, SORT_STRING);
      $component_edge_keys = array_keys($component_edge_keys);
      sort($component_edge_keys, SORT_STRING);

      $locked_elevations = [];
      $locked_cells = [];
      $all_elevations = [];
      foreach ($component_vertices as $vertex) {
        $cell = $vertex_cells[$vertex];
        $all_elevations[] = $cell['elevation_ft'];
        if ($cell['locked']) {
          $locked_elevations[$cell['locked_elevation_ft']] = TRUE;
          $locked_cells[] = [
            'district_id' => $cell['district_id'],
            'h3_index_res14' => $cell['h3_index_res14'],
            'q' => $cell['q'],
            'r' => $cell['r'],
            'current_elevation_ft' => $cell['elevation_ft'],
            'locked_elevation_ft' => $cell['locked_elevation_ft'],
            'transition' => $cell['transition'],
          ];
        }
      }
      $locked_values = array_map('intval', array_keys($locked_elevations));
      sort($locked_values, SORT_NUMERIC);
      if (count($locked_values) > 1) {
        $unresolved[] = [
          'type' => 'conflicting_locked_transition_elevations',
          'district_ids' => array_values(array_unique(array_map(
            static fn(string $vertex): string => (string) strstr($vertex, '|', TRUE),
            $component_vertices,
          ))),
          'cells' => $locked_cells,
          'edge_keys' => $component_edge_keys,
        ];
        $target = NULL;
      }
      elseif (count($locked_values) === 1) {
        $target = $locked_values[0];
      }
      else {
        $target = min($all_elevations);
      }
      foreach ($component_edge_keys as $edge_key) {
        $edge_targets[$edge_key] = $target;
      }
      foreach ($component_vertices as $vertex) {
        $vertex_targets[$vertex] = ['target' => $target, 'locked' => $locked_values !== []];
      }
    }

    $mismatches = [];
    foreach ($edges as $edge_key => $edge) {
      if ($edge['matched']) {
        continue;
      }
      $a = $edge['a'];
      $b = $edge['b'];
      $mismatches[] = [
        'district_a' => $edge['a_id'],
        'h3_index_res14_a' => $a['h3_index_res14'],
        'q_a' => $a['q'],
        'r_a' => $a['r'],
        'elevation_a_ft' => $a['elevation_ft'],
        'district_b' => $edge['b_id'],
        'h3_index_res14_b' => $b['h3_index_res14'],
        'q_b' => $b['q'],
        'r_b' => $b['r'],
        'elevation_b_ft' => $b['elevation_ft'],
        'elevation_delta_ft' => $a['elevation_ft'] - $b['elevation_ft'],
        'proposed_target_ft' => $edge_targets[$edge_key] ?? NULL,
      ];
    }

    $neighbor_cells = [];
    foreach ($edges as $edge) {
      $neighbor_cells[$edge['a_vertex']][$edge['b_vertex']] = $vertex_cells[$edge['b_vertex']];
      $neighbor_cells[$edge['b_vertex']][$edge['a_vertex']] = $vertex_cells[$edge['a_vertex']];
    }
    $adjustments = [];
    foreach ($vertex_cells as $vertex => $cell) {
      $target_info = $vertex_targets[$vertex] ?? NULL;
      $component_target = $target_info['target'] ?? NULL;
      if ($component_target === NULL || $cell['elevation_ft'] === $component_target) {
        continue;
      }
      $neighbors = $neighbor_cells[$vertex] ?? [];
      ksort($neighbors, SORT_STRING);
      $adjustments[] = [
        'district_id' => $cell['district_id'],
        'h3_index_res14' => $cell['h3_index_res14'],
        'q' => $cell['q'],
        'r' => $cell['r'],
        'current_elevation_ft' => $cell['elevation_ft'],
        'proposed_elevation_ft' => $component_target,
        'delta_ft' => $component_target - $cell['elevation_ft'],
        'reason' => !empty($target_info['locked'])
          ? ($cell['locked'] ? 'locked_transition' : 'match_locked_transition')
          : 'border_component_minimum',
        'neighbors' => array_values(array_map(
          static fn(array $neighbor): array => [
            'district_id' => $neighbor['district_id'],
            'h3_index_res14' => $neighbor['h3_index_res14'],
            'elevation_ft' => $neighbor['elevation_ft'],
            'locked' => $neighbor['locked'],
          ],
          $neighbors,
        )),
      ];
    }

    $locked_cells = [];
    foreach ($vertex_cells as $cell) {
      if (!$cell['locked']) {
        continue;
      }
      $locked_cells[] = [
        'district_id' => $cell['district_id'],
        'h3_index_res14' => $cell['h3_index_res14'],
        'q' => $cell['q'],
        'r' => $cell['r'],
        'current_elevation_ft' => $cell['elevation_ft'],
        'locked_elevation_ft' => $cell['locked_elevation_ft'],
        'transition' => $cell['transition'],
      ];
    }

    $matched_edges = count($edges) - count($mismatches);
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'policy' => self::POLICY,
      'districts' => array_values($district_ids),
      'skipped_districts' => $skipped,
      'warnings' => $warnings,
      'adjacent_pairs' => $adjacent_pairs,
      'mismatches' => $mismatches,
      'adjustments' => $adjustments,
      'locked_cells' => $locked_cells,
      'unresolved_conflicts' => $unresolved,
      'counts' => [
        'districts' => count($district_ids),
        'skipped_districts' => count($skipped),
        'adjacent_pairs' => count($adjacent_pairs),
        'border_cells' => count($vertex_cells),
        'border_edges' => count($edges),
        'matched_edges' => $matched_edges,
        'mismatched_edges' => count($mismatches),
        'adjustments' => count($adjustments),
        'locked_cells' => count($locked_cells),
        'unresolved_conflicts' => count($unresolved),
        'warnings' => count($warnings),
      ],
    ];
  }


  /**
   * Resolve effective elevation cells and transition locks for one district.
   *
   * @return array<string, mixed>
   *   Prepared district state.
   */
  private function prepareDistrict(
    array $district,
    string $district_id,
    array $origin,
    string $anchor,
    string $r10,
    ?callable $room_version,
    array &$warnings,
  ): array {
    $metadata = is_array($district['metadata'] ?? NULL) ? $district['metadata'] : [];
    $overrides = $metadata['district_hex_overrides'] ?? NULL;
    $base_overrides = is_array($overrides) && is_array($overrides[''] ?? NULL) ? $overrides[''] : [];

    $profile_map = NULL;
    $profile = $metadata['district_elevation_profile'] ?? NULL;
    if (is_array($profile)) {
      foreach (['r14_elevations', 'relative_elevations', 'elevations'] as $key) {
        if (is_array($profile[$key] ?? NULL)) {
          $profile_map = $profile[$key];
          break;
        }
      }
    }
    $legacy_fallback = $profile_map === NULL;
    if ($profile_map === NULL) {
      $profile_map = $base_overrides;
    }

    $raw_cells = [];
    foreach ($profile_map as $key => $value) {
      $offset = $this->parseCellKey((string) $key);
      if ($offset === NULL) {
        continue;
      }
      $cell_key = $offset[0] . ':' . $offset[1];
      if ($legacy_fallback) {
        $override = is_array($value) ? $value : [];
        $raw_cells[$cell_key] = $this->normalizeElevationFt($override['elevation_ft'] ?? NULL) ?? 0;
      }
      else {
        $raw_cells[$cell_key] = $this->normalizeElevationFt($value) ?? 0;
      }
    }
    foreach ($base_overrides as $key => $override) {
      $offset = $this->parseCellKey((string) $key);
      if ($offset === NULL || !is_array($override) || !is_int($override['elevation_ft'] ?? NULL)) {
        continue;
      }
      $normalized = $this->normalizeElevationFt($override['elevation_ft']);
      if ($normalized === NULL) {
        continue;
      }
      $raw_cells[$offset[0] . ':' . $offset[1]] = $normalized;
    }

    $markers = $this->transitionMarkers($district, $district_id, $room_version, $base_overrides, $warnings);
    $cells = [];
    foreach ($raw_cells as $cell_key => $elevation) {
      [$q, $r] = array_map('intval', explode(':', $cell_key, 2));
      try {
        $h3 = H3SpatialHelper::h3CellAtOffset($anchor, $q, $r);
      }
      catch (\InvalidArgumentException|\RuntimeException) {
        continue;
      }
      if (H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $r10) {
        continue;
      }
      $marker = $markers[$h3] ?? NULL;
      $locked = is_array($marker);
      $locked_elevation = $locked
        ? ($this->normalizeElevationFt($marker['elevation_ft'] ?? NULL) ?? $elevation)
        : NULL;
      $cells[] = [
        'district_id' => $district_id,
        'h3_index_res14' => $h3,
        'q' => $q,
        'r' => $r,
        'elevation_ft' => $elevation,
        'locked' => $locked,
        'locked_elevation_ft' => $locked_elevation,
        'transition' => $locked ? $this->markerSummary($marker) : [],
      ];
    }
    usort($cells, static fn(array $a, array $b): int =>
      [$a['q'], $a['r']] <=> [$b['q'], $b['r']]);

    return [
      'district_id' => $district_id,
      'origin' => $origin,
      'anchor' => $anchor,
      'r10' => $r10,
      'cells' => $cells,
    ];
  }

  /**
   * Extract transition markers when the district can contribute any.
   *
   * @return array<string, array<string, mixed>>
   *   Transition markers keyed by R14 H3 index.
   */
  private function transitionMarkers(
    array $district,
    string $district_id,
    ?callable $room_version,
    array $base_overrides,
    array &$warnings,
  ): array {
    $has_placements = FALSE;
    foreach ((array) ($district['room_placements'] ?? []) as $placement) {
      if (is_array($placement)) {
        $has_placements = TRUE;
        break;
      }
    }
    $has_base_vertical = FALSE;
    foreach ($base_overrides as $override) {
      if (is_array($override)
        && in_array((string) ($override['terrain_type'] ?? ''), ['stairs', 'stairs_up', 'stairs_down'], TRUE)) {
        $has_base_vertical = TRUE;
        break;
      }
    }
    if ($has_base_vertical || ($has_placements && $room_version !== NULL)) {
      try {
        return DistrictLevelTransition::hexes($district, $room_version ?? static fn() => NULL);
      }
      catch (\Throwable $error) {
        $warnings[] = [
          'district_id' => $district_id,
          'code' => 'transition_markers_unavailable',
          'message' => $error->getMessage(),
        ];
      }
    }
    return [];
  }

  /**
   * Parse a "q:r" elevation profile key.
   *
   * @return array{0: int, 1: int}|null
   *   Parsed offset or NULL when invalid.
   */
  private function parseCellKey(string $key): ?array {
    if (!preg_match('/^(-?\d+):(-?\d+)$/D', trim($key), $matches)) {
      return NULL;
    }
    return [(int) $matches[1], (int) $matches[2]];
  }

  /**
   * Normalize an elevation to a bounded 5-ft step.
   */
  private function normalizeElevationFt(mixed $value): ?int {
    if (is_int($value)) {
      $numeric = (float) $value;
    }
    elseif (is_float($value)) {
      if (!is_finite($value)) {
        return NULL;
      }
      $numeric = $value;
    }
    elseif (is_string($value) && is_numeric($value)) {
      $numeric = (float) $value;
      if (!is_finite($numeric)) {
        return NULL;
      }
    }
    else {
      return NULL;
    }
    $stepped = (int) round($numeric / self::STEP_FT) * self::STEP_FT;
    return max(DistrictTransitionRules::ELEVATION_MIN, min(DistrictTransitionRules::ELEVATION_MAX, $stepped));
  }

  /**
   * Reduce a transition marker to stable plan fields.
   *
   * @return array<string, mixed>
   *   Marker summary.
   */
  private function markerSummary(array $marker): array {
    return [
      'source' => (string) ($marker['source'] ?? ''),
      'terrain_type' => (string) ($marker['terrain_type'] ?? ''),
      'elevation_ft' => $this->normalizeElevationFt($marker['elevation_ft'] ?? NULL),
      'placement_id' => (string) ($marker['placement_id'] ?? ''),
      'room_id' => (string) ($marker['room_id'] ?? ''),
    ];
  }

}
