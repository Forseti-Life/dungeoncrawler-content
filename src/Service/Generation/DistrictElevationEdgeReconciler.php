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

  public const CANDIDATE_CANON_SCHEMA_VERSION = 'district-elevation-candidate-canon-plan-v1';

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
   * Reconcile a new candidate against immutable campaign canon.
   *
   * Only passable-to-passable same-level edges are constrained. Impassable
   * endpoints represent cliffs or walls and retain arbitrary elevations.
   *
   * @param array<string,array<string,mixed>> $candidate_hexes
   *   Candidate H14 cells keyed by H3.
   * @param array<string,array<string,mixed>> $canonical_hexes
   *   Committed canon H14 cells keyed by H3.
   *
   * @return array<string,mixed>
   *   Candidate-only deterministic adjustment plan.
   */
  public function reconcileCandidateToCanon(
    string $candidate_r10,
    array $candidate_hexes,
    array $canonical_hexes,
  ): array {
    $candidate_r10 = strtolower(trim($candidate_r10));
    if (H3SpatialHelper::h3CellResolution($candidate_r10) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('district_elevation_candidate_r10_invalid');
    }
    $candidate = [];
    foreach ($candidate_hexes as $key => $hex) {
      $h3 = strtolower(trim((string) $key));
      if (!is_array($hex)
        || strtolower(trim((string) ($hex['h3_index_res14'] ?? $h3))) !== $h3
        || H3SpatialHelper::h3CellResolution($h3) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION) !== $candidate_r10
        || !is_int($hex['q'] ?? NULL)
        || !is_int($hex['r'] ?? NULL)
        || !is_int($hex['elevation_ft'] ?? NULL)
        || $hex['elevation_ft'] % 5 !== 0
        || $hex['elevation_ft'] < DistrictTransitionRules::ELEVATION_MIN
        || $hex['elevation_ft'] > DistrictTransitionRules::ELEVATION_MAX
        || !is_bool($hex['passable'] ?? NULL)
        || !is_bool($hex['locked'] ?? NULL)) {
        throw new \InvalidArgumentException('district_elevation_candidate_hex_invalid:' . $h3);
      }
      $candidate[$h3] = $hex;
    }
    if ($candidate === []) {
      throw new \InvalidArgumentException('district_elevation_candidate_hexes_empty');
    }
    ksort($candidate, SORT_STRING);

    $canon = [];
    foreach ($canonical_hexes as $key => $hex) {
      $h3 = strtolower(trim((string) $key));
      if (!is_array($hex)
        || H3SpatialHelper::h3CellResolution($h3) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || !is_int($hex['elevation_ft'] ?? NULL)
        || $hex['elevation_ft'] % 5 !== 0
        || $hex['elevation_ft'] < DistrictTransitionRules::ELEVATION_MIN
        || $hex['elevation_ft'] > DistrictTransitionRules::ELEVATION_MAX
        || !is_bool($hex['passable'] ?? NULL)) {
        throw new \InvalidArgumentException('district_elevation_canon_hex_invalid:' . $h3);
      }
      $canon[$h3] = $hex;
    }
    ksort($canon, SORT_STRING);

    $domains = [];
    foreach ($candidate as $h3 => $hex) {
      if (!$hex['passable']) {
        continue;
      }
      $domains[$h3] = $hex['locked']
        ? [$hex['elevation_ft']]
        : range(
          DistrictTransitionRules::ELEVATION_MIN,
          DistrictTransitionRules::ELEVATION_MAX,
          5,
        );
    }

    $frontier = [];
    $canon_edges = [];
    $conflicts = [];
    foreach ($candidate as $h3 => $hex) {
      if (!$hex['passable']) {
        continue;
      }
      $neighbors = H3SpatialHelper::h3GridDisk($h3, 1);
      array_shift($neighbors);
      sort($neighbors, SORT_STRING);
      $canon_neighbors = [];
      foreach ($neighbors as $neighbor) {
        if (!isset($canon[$neighbor]) || !$canon[$neighbor]['passable']) {
          continue;
        }
        $canon_neighbors[$neighbor] = [
          'h3_index_res14' => $neighbor,
          'elevation_ft' => $canon[$neighbor]['elevation_ft'],
          'locked' => (bool) ($canon[$neighbor]['locked'] ?? FALSE),
        ];
      }
      if ($canon_neighbors === []) {
        continue;
      }
      ksort($canon_neighbors, SORT_STRING);
      $canon_values = array_column($canon_neighbors, 'elevation_ft');
      $low = max(DistrictTransitionRules::ELEVATION_MIN, max($canon_values) - 10);
      $high = min(DistrictTransitionRules::ELEVATION_MAX, min($canon_values) + 10);
      $frontier_domain = array_values(array_filter(
        $domains[$h3],
        static fn(int $value): bool => $value >= $low && $value <= $high,
      ));
      $domains[$h3] = $frontier_domain;
      foreach ($canon_neighbors as $neighbor => $canon_hex) {
        $canon_edges[$h3 . '|' . $neighbor] = [$h3, $neighbor];
      }
      $frontier[$h3] = [
        'domain_ft' => $frontier_domain,
        'canon_neighbors' => array_values($canon_neighbors),
      ];
      if ($frontier_domain === []) {
        $conflicts[] = [
          'code' => 'candidate_domain_empty',
          'candidate_h3' => $h3,
          'neighbor_h3' => NULL,
          'candidate_domain_ft' => [],
          'neighbor_domain_ft' => array_values(array_unique($canon_values)),
        ];
      }
    }
    ksort($frontier, SORT_STRING);
    ksort($canon_edges, SORT_STRING);

    $candidate_edges = [];
    $graph = [];
    foreach ($candidate as $h3 => $hex) {
      if (!$hex['passable']) {
        continue;
      }
      $neighbors = H3SpatialHelper::h3GridDisk($h3, 1);
      array_shift($neighbors);
      sort($neighbors, SORT_STRING);
      foreach ($neighbors as $neighbor) {
        if (!isset($candidate[$neighbor]) || !$candidate[$neighbor]['passable'] || strcmp($h3, $neighbor) >= 0) {
          continue;
        }
        $candidate_edges[$h3 . '|' . $neighbor] = [$h3, $neighbor];
        $graph[$h3][$neighbor] = TRUE;
        $graph[$neighbor][$h3] = TRUE;
      }
    }
    ksort($candidate_edges, SORT_STRING);

    if ($conflicts === []) {
      $changed = TRUE;
      while ($changed) {
        $changed = FALSE;
        foreach ($candidate_edges as [$a, $b]) {
          $domain_a = $domains[$a];
          $domain_b = $domains[$b];
          $next_a = array_values(array_filter(
            $domain_a,
            static fn(int $value): bool => count(array_filter(
              $domain_b,
              static fn(int $other): bool => abs($value - $other) <= 10,
            )) > 0,
          ));
          $next_b = array_values(array_filter(
            $domain_b,
            static fn(int $value): bool => count(array_filter(
              $next_a,
              static fn(int $other): bool => abs($value - $other) <= 10,
            )) > 0,
          ));
          if ($next_a === [] || $next_b === []) {
            $conflicts[] = [
              'code' => 'candidate_constraint_unsatisfiable',
              'candidate_h3' => $a,
              'neighbor_h3' => $b,
              'candidate_domain_ft' => $next_a,
              'neighbor_domain_ft' => $next_b,
            ];
            $changed = FALSE;
            break;
          }
          if ($next_a !== $domains[$a]) {
            $domains[$a] = $next_a;
            $changed = TRUE;
          }
          if ($next_b !== $domains[$b]) {
            $domains[$b] = $next_b;
            $changed = TRUE;
          }
        }
      }
    }

    $assigned = [];
    if ($conflicts === [] && $canon_edges !== []) {
      $original_valid = TRUE;
      foreach ($domains as $h3 => $domain) {
        if (!in_array($candidate[$h3]['elevation_ft'], $domain, TRUE)) {
          $original_valid = FALSE;
          break;
        }
      }
      if ($original_valid) {
        foreach ($candidate_edges as [$a, $b]) {
          if (abs($candidate[$a]['elevation_ft'] - $candidate[$b]['elevation_ft']) > 10) {
            $original_valid = FALSE;
            break;
          }
        }
      }
      if ($original_valid) {
        foreach ($canon_edges as [$candidate_h3, $canon_h3]) {
          if (abs($candidate[$candidate_h3]['elevation_ft'] - $canon[$canon_h3]['elevation_ft']) > 10) {
            $original_valid = FALSE;
            break;
          }
        }
      }
      $assigned = $original_valid
        ? array_map(
          static fn(array $hex): int => $hex['elevation_ft'],
          array_intersect_key($candidate, $domains),
        )
        : $this->assignCandidateDomains($candidate, $domains, $graph);
      if ($assigned === NULL) {
        $conflicts[] = [
          'code' => 'candidate_constraint_unsatisfiable',
          'candidate_h3' => NULL,
          'neighbor_h3' => NULL,
          'candidate_domain_ft' => [],
          'neighbor_domain_ft' => [],
        ];
      }
    }

    $changes = [];
    if ($conflicts === [] && $assigned !== []) {
      foreach ($assigned as $h3 => $value) {
        $hex = $candidate[$h3];
        if ($hex['elevation_ft'] === $value) {
          continue;
        }
        $changes[$h3] = [
          'from_ft' => $hex['elevation_ft'],
          'to_ft' => $value,
          'q' => $hex['q'],
          'r' => $hex['r'],
          'reason' => isset($frontier[$h3]) ? 'canon_frontier' : 'internal_domain',
        ];
      }
      ksort($changes, SORT_STRING);

      foreach ($canon_edges as [$candidate_h3, $canon_h3]) {
        if (abs($assigned[$candidate_h3] - $canon[$canon_h3]['elevation_ft']) > 10) {
          $conflicts[] = [
            'code' => 'candidate_locked_edge_invalid',
            'candidate_h3' => $candidate_h3,
            'neighbor_h3' => $canon_h3,
            'candidate_domain_ft' => [$assigned[$candidate_h3]],
            'neighbor_domain_ft' => [$canon[$canon_h3]['elevation_ft']],
          ];
          break;
        }
      }
      if ($conflicts === []) {
        foreach ($candidate_edges as [$a, $b]) {
          if (abs($assigned[$a] - $assigned[$b]) > 10) {
            $conflicts[] = [
              'code' => 'candidate_locked_edge_invalid',
              'candidate_h3' => $a,
              'neighbor_h3' => $b,
              'candidate_domain_ft' => [$assigned[$a]],
              'neighbor_domain_ft' => [$assigned[$b]],
            ];
            break;
          }
        }
      }
    }

    return [
      'schema_version' => self::CANDIDATE_CANON_SCHEMA_VERSION,
      'candidate_r10' => $candidate_r10,
      'changes' => $changes,
      'frontier' => $frontier,
      'conflicts' => $conflicts,
      'counts' => [
        'candidate_hexes' => count($candidate),
        'frontier_cells' => count($frontier),
        'canon_edges' => count($canon_edges),
        'candidate_edges' => count($candidate_edges),
        'changes' => count($changes),
        'conflicts' => count($conflicts),
      ],
    ];
  }

  /**
   * @param array<string,array<string,mixed>> $candidate
   * @param array<string,list<int>> $domains
   * @param array<string,array<string,bool>> $graph
   *
   * @return array<string,int>|null
   */
  private function assignCandidateDomains(array $candidate, array $domains, array $graph): ?array {
    $assigned = [];
    $remaining = array_fill_keys(array_keys($domains), TRUE);
    $visits = 0;
    $search = function () use (&$search, &$assigned, &$remaining, &$visits, $candidate, $domains, $graph): bool {
      if ($remaining === []) {
        return TRUE;
      }
      if (++$visits > 250000) {
        return FALSE;
      }
      $next = NULL;
      $next_values = [];
      foreach (array_keys($remaining) as $h3) {
        $values = array_values(array_filter(
          $domains[$h3],
          static function (int $value) use ($h3, $graph, $assigned): bool {
            foreach (array_keys($graph[$h3] ?? []) as $neighbor) {
              if (isset($assigned[$neighbor]) && abs($value - $assigned[$neighbor]) > 10) {
                return FALSE;
              }
            }
            return TRUE;
          },
        ));
        usort($values, static fn(int $a, int $b): int =>
          abs($a - $candidate[$h3]['elevation_ft']) <=> abs($b - $candidate[$h3]['elevation_ft'])
          ?: $a <=> $b);
        if ($values === []) {
          return FALSE;
        }
        if ($next === NULL || count($values) < count($next_values)
          || (count($values) === count($next_values) && strcmp($h3, $next) < 0)) {
          $next = $h3;
          $next_values = $values;
        }
      }
      if ($next === NULL) {
        return FALSE;
      }
      unset($remaining[$next]);
      foreach ($next_values as $value) {
        $assigned[$next] = $value;
        if ($search()) {
          return TRUE;
        }
        unset($assigned[$next]);
      }
      $remaining[$next] = TRUE;
      return FALSE;
    };
    return $search() ? $assigned : NULL;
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
    return DistrictTransitionRules::normalizeElevationFt($value);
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
