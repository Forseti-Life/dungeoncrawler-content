<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictElevationEdgeReconciler;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Focused cross-district border elevation reconciliation tests for DG-014b.
 *
 * @group dungeoncrawler_content
 */
#[Group('dungeoncrawler_content')]
final class DistrictElevationEdgeReconcilerTest extends UnitTestCase {

  private static ?array $geometry = NULL;

  public function testEqualBorderElevationsProduceNoAdjustments(): void {
    $geometry = $this->geometry();
    $district_a = $this->district('district-a', $geometry['origin_a'], [
      '0:0' => 10,
      $geometry['interior_key_a'] => 20,
    ]);
    $district_b = $this->district('district-b', $geometry['origin_b'], [
      '0:0' => 10,
      $geometry['interior_key_b'] => -20,
    ]);
    $original = [$district_a, $district_b];

    $plan = (new DistrictElevationEdgeReconciler())->reconcile([$district_a, $district_b]);

    $this->assertSame(DistrictElevationEdgeReconciler::SCHEMA_VERSION, $plan['schema_version']);
    $this->assertSame(DistrictElevationEdgeReconciler::BASIS, $plan['basis']);
    $this->assertSame(DistrictElevationEdgeReconciler::POLICY, $plan['policy']);
    $this->assertSame(['district-a', 'district-b'], $plan['districts']);
    $this->assertSame([], $plan['skipped_districts']);
    $this->assertSame([], $plan['warnings']);
    $this->assertSame(1, $plan['counts']['adjacent_pairs']);
    $this->assertSame(1, $plan['counts']['border_edges']);
    $this->assertSame(2, $plan['counts']['border_cells']);
    $this->assertSame(1, $plan['counts']['matched_edges']);
    $this->assertSame(0, $plan['counts']['mismatched_edges']);
    $this->assertSame(0, $plan['counts']['adjustments']);
    $this->assertSame([], $plan['mismatches']);
    $this->assertSame([], $plan['adjustments']);
    $this->assertSame([], $plan['locked_cells']);
    $this->assertSame([], $plan['unresolved_conflicts']);
    $pair = $plan['adjacent_pairs'][0];
    $this->assertSame('district-a', $pair['district_a']);
    $this->assertSame('district-b', $pair['district_b']);
    $this->assertSame($geometry['r10_a'], $pair['r10_a']);
    $this->assertSame($geometry['r10_b'], $pair['r10_b']);
    $this->assertSame($original, [$district_a, $district_b]);
  }

  public function testMismatchedBorderElevationsProduceDeterministicMinimumPlan(): void {
    $geometry = $this->geometry();
    $district_a = $this->district('district-a', $geometry['origin_a'], [
      '0:0' => 12,
      $geometry['interior_key_a'] => 20,
    ]);
    $district_b = $this->district('district-b', $geometry['origin_b'], [
      '0:0' => 2,
      $geometry['interior_key_b'] => -20,
    ]);
    $service = new DistrictElevationEdgeReconciler();

    $plan = $service->reconcile([$district_a, $district_b]);

    $this->assertSame(1, $plan['counts']['border_edges']);
    $this->assertSame(1, $plan['counts']['mismatched_edges']);
    $this->assertSame(0, $plan['counts']['matched_edges']);
    $mismatch = $plan['mismatches'][0];
    $this->assertSame('district-a', $mismatch['district_a']);
    $this->assertSame(10, $mismatch['elevation_a_ft']);
    $this->assertSame('district-b', $mismatch['district_b']);
    $this->assertSame(0, $mismatch['elevation_b_ft']);
    $this->assertSame(10, $mismatch['elevation_delta_ft']);
    $this->assertSame(0, $mismatch['proposed_target_ft']);

    $this->assertCount(1, $plan['adjustments']);
    $adjustment = $plan['adjustments'][0];
    $this->assertSame('district-a', $adjustment['district_id']);
    $this->assertSame($geometry['cell_a'], $adjustment['h3_index_res14']);
    $this->assertSame(0, $adjustment['q']);
    $this->assertSame(0, $adjustment['r']);
    $this->assertSame(10, $adjustment['current_elevation_ft']);
    $this->assertSame(0, $adjustment['proposed_elevation_ft']);
    $this->assertSame(-10, $adjustment['delta_ft']);
    $this->assertSame('border_component_minimum', $adjustment['reason']);
    $this->assertCount(1, $adjustment['neighbors']);
    $this->assertSame('district-b', $adjustment['neighbors'][0]['district_id']);
    $this->assertSame($geometry['cell_b'], $adjustment['neighbors'][0]['h3_index_res14']);
    $this->assertSame(0, $adjustment['neighbors'][0]['elevation_ft']);
    $this->assertFalse($adjustment['neighbors'][0]['locked']);

    foreach ($plan['adjustments'] as $proposal) {
      $this->assertSame(0, $proposal['proposed_elevation_ft'] % 5);
      $this->assertGreaterThanOrEqual(DistrictTransitionRules::ELEVATION_MIN, $proposal['proposed_elevation_ft']);
      $this->assertLessThanOrEqual(DistrictTransitionRules::ELEVATION_MAX, $proposal['proposed_elevation_ft']);
    }

    $this->assertSame($plan, $service->reconcile([$district_b, $district_a]));
    $this->assertSame($plan, $service->reconcile([$district_a, $district_b]));
  }

  public function testBaseOverrideWinsOverProfileAndPlanStaysWithinBounds(): void {
    $geometry = $this->geometry();
    $district_a = $this->district(
      'district-a',
      $geometry['origin_a'],
      ['0:0' => 10],
      ['0:0' => ['elevation_ft' => -15]],
    );
    $district_b = $this->district('district-b', $geometry['origin_b'], ['0:0' => -12]);

    $plan = (new DistrictElevationEdgeReconciler())->reconcile([$district_a, $district_b]);

    $this->assertCount(1, $plan['mismatches']);
    $this->assertSame(-15, $plan['mismatches'][0]['elevation_a_ft']);
    $this->assertSame(-10, $plan['mismatches'][0]['elevation_b_ft']);
    $this->assertSame(-15, $plan['mismatches'][0]['proposed_target_ft']);
    $this->assertCount(1, $plan['adjustments']);
    $this->assertSame('district-b', $plan['adjustments'][0]['district_id']);
    $this->assertSame(-10, $plan['adjustments'][0]['current_elevation_ft']);
    $this->assertSame(-15, $plan['adjustments'][0]['proposed_elevation_ft']);
    $this->assertSame(-5, $plan['adjustments'][0]['delta_ft']);
  }

  public function testOutOfRangeElevationsClampToTransitionBounds(): void {
    $geometry = $this->geometry();
    $district_a = $this->district('district-a', $geometry['origin_a'], ['0:0' => 100]);
    $district_b = $this->district('district-b', $geometry['origin_b'], ['0:0' => -100]);

    $plan = (new DistrictElevationEdgeReconciler())->reconcile([$district_a, $district_b]);

    $this->assertCount(1, $plan['mismatches']);
    $this->assertSame(DistrictTransitionRules::ELEVATION_MAX, $plan['mismatches'][0]['elevation_a_ft']);
    $this->assertSame(DistrictTransitionRules::ELEVATION_MIN, $plan['mismatches'][0]['elevation_b_ft']);
    $this->assertSame(DistrictTransitionRules::ELEVATION_MIN, $plan['mismatches'][0]['proposed_target_ft']);
    $this->assertCount(1, $plan['adjustments']);
    $this->assertSame(DistrictTransitionRules::ELEVATION_MAX, $plan['adjustments'][0]['current_elevation_ft']);
    $this->assertSame(DistrictTransitionRules::ELEVATION_MIN, $plan['adjustments'][0]['proposed_elevation_ft']);
    $this->assertSame(-40, $plan['adjustments'][0]['delta_ft']);
  }

  public function testLockedTransitionCellDefinesBorderTarget(): void {
    $geometry = $this->geometry();
    $district_a = $this->district('district-a', $geometry['origin_a'], ['0:0' => 5]);
    $district_a['room_placements'] = [[
      'placement_id' => 'ground-a',
      'room_id' => 'district-ground-a',
      'version_id' => 'version-a',
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'is_level_entrance' => TRUE,
      'tags' => [],
    ]];
    $district_b = $this->district('district-b', $geometry['origin_b'], ['0:0' => 0]);
    $rooms = [
      'version-a' => [
        'room_id' => 'district-ground-a',
        'room_type' => 'street',
        'hexes' => [
          ['q' => 0, 'r' => 0, 'terrain_type' => 'stairs', 'elevation_ft' => 5],
        ],
        'exit_ports' => [],
        'placements' => [],
        'metadata' => [],
      ],
    ];
    $seen_versions = [];
    $room_version = static function (string $version_id) use (&$seen_versions, $rooms): ?array {
      $seen_versions[] = $version_id;
      return $rooms[$version_id] ?? NULL;
    };

    $plan = (new DistrictElevationEdgeReconciler())->reconcile(
      [$district_a, $district_b],
      $room_version,
    );

    $this->assertContains('version-a', $seen_versions);
    $this->assertCount(1, $plan['locked_cells']);
    $locked = $plan['locked_cells'][0];
    $this->assertSame('district-a', $locked['district_id']);
    $this->assertSame($geometry['cell_a'], $locked['h3_index_res14']);
    $this->assertSame(5, $locked['current_elevation_ft']);
    $this->assertSame(5, $locked['locked_elevation_ft']);
    $this->assertSame('terrain', $locked['transition']['source']);
    $this->assertSame('stairs', $locked['transition']['terrain_type']);
    $this->assertSame(5, $locked['transition']['elevation_ft']);
    $this->assertSame('ground-a', $locked['transition']['placement_id']);
    $this->assertSame('district-ground-a', $locked['transition']['room_id']);

    $this->assertCount(1, $plan['mismatches']);
    $this->assertSame(5, $plan['mismatches'][0]['proposed_target_ft']);
    $this->assertCount(1, $plan['adjustments']);
    $adjustment = $plan['adjustments'][0];
    $this->assertSame('district-b', $adjustment['district_id']);
    $this->assertSame(0, $adjustment['current_elevation_ft']);
    $this->assertSame(5, $adjustment['proposed_elevation_ft']);
    $this->assertSame(5, $adjustment['delta_ft']);
    $this->assertSame('match_locked_transition', $adjustment['reason']);
    $this->assertTrue($adjustment['neighbors'][0]['locked']);
    $this->assertSame([], $plan['unresolved_conflicts']);
  }

  public function testConflictingLockedTransitionsReturnUnresolvedConflict(): void {
    $geometry = $this->geometry();
    $district_a = $this->district('district-a', $geometry['origin_a'], ['0:0' => 5]);
    $district_b = $this->district('district-b', $geometry['origin_b'], ['0:0' => 10]);
    $district_a['room_placements'] = [$this->groundPlacement('ground-a', 'version-a')];
    $district_b['room_placements'] = [$this->groundPlacement('ground-b', 'version-b')];
    $rooms = [
      'version-a' => $this->groundRoom('district-ground-a', 5),
      'version-b' => $this->groundRoom('district-ground-b', 10),
    ];
    $room_version = static fn(string $version_id): ?array => $rooms[$version_id] ?? NULL;

    $plan = (new DistrictElevationEdgeReconciler())->reconcile(
      [$district_a, $district_b],
      $room_version,
    );

    $this->assertSame(2, $plan['counts']['locked_cells']);
    $this->assertSame(1, $plan['counts']['mismatched_edges']);
    $this->assertSame(0, $plan['counts']['adjustments']);
    $this->assertSame(1, $plan['counts']['unresolved_conflicts']);
    $this->assertSame(NULL, $plan['mismatches'][0]['proposed_target_ft']);
    $this->assertSame([], $plan['adjustments']);
    $conflict = $plan['unresolved_conflicts'][0];
    $this->assertSame('conflicting_locked_transition_elevations', $conflict['type']);
    $this->assertSame(['district-a', 'district-b'], $conflict['district_ids']);
    $this->assertCount(2, $conflict['cells']);
    $this->assertSame([5, 10], array_map(
      static fn(array $cell): int => $cell['locked_elevation_ft'],
      $conflict['cells'],
    ));
    $this->assertCount(1, $conflict['edge_keys']);
  }

  public function testMissingInvalidAndNonDistrictInputsAreSkipped(): void {
    $missing_origin = [
      'dungeon_id' => 'district-missing',
      'kind' => 'district',
      'metadata' => [],
    ];
    $invalid_origin = [
      'dungeon_id' => 'district-invalid',
      'kind' => 'district',
      'metadata' => [
        'h3_origin' => ['latitude' => 200.0, 'longitude' => -75.0],
      ],
    ];
    $not_district = [
      'dungeon_id' => 'district-dungeon',
      'kind' => 'dungeon',
      'metadata' => [
        'h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0],
      ],
    ];

    $plan = (new DistrictElevationEdgeReconciler())->reconcile([
      $not_district,
      $invalid_origin,
      $missing_origin,
    ]);

    $this->assertSame(0, $plan['counts']['districts']);
    $this->assertSame(0, $plan['counts']['border_edges']);
    $this->assertSame([], $plan['adjacent_pairs']);
    $this->assertSame([], $plan['mismatches']);
    $this->assertSame([], $plan['adjustments']);
    $this->assertSame([], $plan['warnings']);
    $this->assertSame([
      ['district_id' => 'district-dungeon', 'reason' => 'not_a_district'],
      ['district_id' => 'district-invalid', 'reason' => 'h3_origin_invalid'],
      ['district_id' => 'district-missing', 'reason' => 'h3_origin_missing'],
    ], $plan['skipped_districts']);
  }

  public function testCandidateCanonExactTenPassesWithoutChanges(): void {
    $geometry = $this->geometry();
    $candidate = $this->candidateHex($geometry['cell_a'], 10);
    $canon = $this->canonHex($geometry['cell_b'], 20);

    $plan = (new DistrictElevationEdgeReconciler())->reconcileCandidateToCanon(
      $geometry['r10_a'],
      [$geometry['cell_a'] => $candidate],
      [$geometry['cell_b'] => $canon],
    );

    $this->assertSame([], $plan['changes']);
    $this->assertSame([], $plan['conflicts']);
    $this->assertSame(1, $plan['counts']['canon_edges']);
  }

  public function testCandidateCanonPassableFifteenAdjustsCandidateOnly(): void {
    $geometry = $this->geometry();
    $candidate = $this->candidateHex($geometry['cell_a'], -5);
    $canon = $this->canonHex($geometry['cell_b'], 10);
    $original = $canon;

    $plan = (new DistrictElevationEdgeReconciler())->reconcileCandidateToCanon(
      $geometry['r10_a'],
      [$geometry['cell_a'] => $candidate],
      [$geometry['cell_b'] => $canon],
    );

    $this->assertSame([], $plan['conflicts']);
    $this->assertSame(-5, $plan['changes'][$geometry['cell_a']]['from_ft']);
    $this->assertSame(0, $plan['changes'][$geometry['cell_a']]['to_ft']);
    $this->assertSame('canon_frontier', $plan['changes'][$geometry['cell_a']]['reason']);
    $this->assertSame($original, $canon);
  }

  public function testCandidateCanonImpassableCliffIsPreserved(): void {
    $geometry = $this->geometry();
    $candidate = $this->candidateHex($geometry['cell_a'], 20);
    $canon = $this->canonHex($geometry['cell_b'], -20, FALSE);

    $plan = (new DistrictElevationEdgeReconciler())->reconcileCandidateToCanon(
      $geometry['r10_a'],
      [$geometry['cell_a'] => $candidate],
      [$geometry['cell_b'] => $canon],
    );

    $this->assertSame([], $plan['changes']);
    $this->assertSame([], $plan['conflicts']);
    $this->assertSame(0, $plan['counts']['frontier_cells']);
    $this->assertSame(0, $plan['counts']['canon_edges']);
  }

  public function testCandidateCanonLockedCliffConflictIsExplicit(): void {
    $geometry = $this->geometry();
    $candidate = $this->candidateHex($geometry['cell_a'], 20, TRUE, TRUE);
    $canon = $this->canonHex($geometry['cell_b'], -10);

    $plan = (new DistrictElevationEdgeReconciler())->reconcileCandidateToCanon(
      $geometry['r10_a'],
      [$geometry['cell_a'] => $candidate],
      [$geometry['cell_b'] => $canon],
    );

    $this->assertSame([], $plan['changes']);
    $this->assertSame('candidate_domain_empty', $plan['conflicts'][0]['code']);
  }

  /**
   * Build two adjacent R10 districts with an R14 border pair.
   */
  private function geometry(): array {
    if (self::$geometry !== NULL) {
      return self::$geometry;
    }
    $anchor_a = H3SpatialHelper::latLngToH3Index(40.0, -75.0, H3SpatialHelper::TACTICAL_RESOLUTION);
    $r10_a = H3SpatialHelper::h3CellParent($anchor_a, H3SpatialHelper::DISTRICT_RESOLUTION);
    $disk = H3SpatialHelper::h3GridDisk($r10_a, 1);
    $r10_b = $disk[1];
    $center_b = H3SpatialHelper::h3CellCenter($r10_b);
    $anchor_b = H3SpatialHelper::latLngToH3Index(
      $center_b['latitude'],
      $center_b['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    if (H3SpatialHelper::h3CellParent($anchor_b, H3SpatialHelper::DISTRICT_RESOLUTION) !== $r10_b) {
      throw new \RuntimeException('Fixture failed to anchor adjacent R10 district.');
    }

    $shared = [];
    foreach (H3SpatialHelper::h3CellBoundary($r10_a) as $vertex_a) {
      foreach (H3SpatialHelper::h3CellBoundary($r10_b) as $vertex_b) {
        if (abs($vertex_a['latitude_radians'] - $vertex_b['latitude_radians']) < 1.0e-9
          && abs($vertex_a['longitude_radians'] - $vertex_b['longitude_radians']) < 1.0e-9) {
          $shared[] = $vertex_a;
        }
      }
    }
    if (count($shared) < 2) {
      throw new \RuntimeException('Fixture failed to find shared R10 boundary vertices.');
    }
    $seed = H3SpatialHelper::latLngToH3Index(
      rad2deg(($shared[0]['latitude_radians'] + $shared[1]['latitude_radians']) / 2),
      rad2deg(($shared[0]['longitude_radians'] + $shared[1]['longitude_radians']) / 2),
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $candidates = H3SpatialHelper::h3GridDisk($seed, 2);
    sort($candidates, SORT_STRING);
    $cells_a = [];
    $cells_b = [];
    foreach ($candidates as $candidate) {
      $parent = H3SpatialHelper::h3CellParent($candidate, H3SpatialHelper::DISTRICT_RESOLUTION);
      if ($parent === $r10_a) {
        $cells_a[] = $candidate;
      }
      elseif ($parent === $r10_b) {
        $cells_b[] = $candidate;
      }
    }
    $cell_a = NULL;
    $cell_b = NULL;
    foreach ($cells_a as $candidate_a) {
      foreach ($cells_b as $candidate_b) {
        if (H3SpatialHelper::h3GridDistance($candidate_a, $candidate_b) === 1) {
          $cell_a = $candidate_a;
          $cell_b = $candidate_b;
          break 2;
        }
      }
    }
    if ($cell_a === NULL || $cell_b === NULL) {
      throw new \RuntimeException('Fixture failed to find adjacent border R14 cells.');
    }
    $origin_a = H3SpatialHelper::h3CellCenter($cell_a);
    $origin_b = H3SpatialHelper::h3CellCenter($cell_b);
    if (H3SpatialHelper::latLngToH3Index($origin_a['latitude'], $origin_a['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION) !== $cell_a
      || H3SpatialHelper::latLngToH3Index($origin_b['latitude'], $origin_b['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION) !== $cell_b) {
      throw new \RuntimeException('Fixture border anchors do not project back to border R14 cells.');
    }

    self::$geometry = [
      'r10_a' => $r10_a,
      'r10_b' => $r10_b,
      'cell_a' => $cell_a,
      'cell_b' => $cell_b,
      'origin_a' => $origin_a,
      'origin_b' => $origin_b,
      'interior_key_a' => $this->interiorKey($cell_a, $cell_b, $r10_a),
      'interior_key_b' => $this->interiorKey($cell_b, $cell_a, $r10_b),
    ];
    return self::$geometry;
  }

  private function interiorKey(string $anchor, string $other_border_cell, string $r10): string {
    foreach ([[5, 5], [3, 4], [-4, 3], [8, -2], [10, 10], [15, 0], [-10, -10]] as [$q, $r]) {
      try {
        $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, $r);
      }
      catch (\InvalidArgumentException|\RuntimeException) {
        continue;
      }
      if (H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION) === $r10
        && H3SpatialHelper::h3GridDistance($cell, $other_border_cell) > 1) {
        return $q . ':' . $r;
      }
    }
    throw new \RuntimeException('Fixture failed to find an interior offset key.');
  }

  private function district(
    string $district_id,
    array $origin,
    array $elevations,
    array $base_overrides = [],
  ): array {
    $metadata = [
      'level_id' => 0,
      'h3_origin' => $origin,
      'district_elevation_profile' => [
        'schema_version' => 'district-elevation-profile-v1',
        'r14_elevations' => $elevations,
      ],
    ];
    if ($base_overrides !== []) {
      $metadata['district_hex_overrides'] = ['' => $base_overrides];
    }
    return [
      'dungeon_id' => $district_id,
      'kind' => 'district',
      'room_placements' => [],
      'metadata' => $metadata,
    ];
  }

  private function candidateHex(
    string $h3,
    int $elevation_ft,
    bool $passable = TRUE,
    bool $locked = FALSE,
  ): array {
    return [
      'h3_index_res14' => $h3,
      'q' => 0,
      'r' => 0,
      'elevation_ft' => $elevation_ft,
      'passable' => $passable,
      'locked' => $locked,
      'lock_kind' => $locked ? 'stairs' : NULL,
    ];
  }

  private function canonHex(string $h3, int $elevation_ft, bool $passable = TRUE): array {
    return [
      'district_r10' => H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION),
      'elevation_ft' => $elevation_ft,
      'terrain_type' => $passable ? 'dirt' : 'chasm',
      'passable' => $passable,
      'locked' => FALSE,
      'lock_kind' => NULL,
    ];
  }

  private function groundPlacement(string $placement_id, string $version_id): array {
    return [
      'placement_id' => $placement_id,
      'room_id' => 'district-ground-' . $placement_id,
      'version_id' => $version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'is_level_entrance' => TRUE,
      'tags' => [],
    ];
  }

  private function groundRoom(string $room_id, int $elevation_ft): array {
    return [
      'room_id' => $room_id,
      'room_type' => 'street',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'stairs', 'elevation_ft' => $elevation_ft],
      ],
      'exit_ports' => [],
      'placements' => [],
      'metadata' => [],
    ];
  }

}
