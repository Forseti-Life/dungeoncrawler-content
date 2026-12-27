<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\ActorCandidateResolver;
use Drupal\dungeoncrawler_content\Service\Generation\ActorPlacementPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPopulationPlanner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('dungeoncrawler_content')]
final class ActorPlacementPlannerTest extends TestCase {

  public function testDeterministicPlacementConsumesCanonicalReceiptsAndReusesPlanner(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $definitions = $this->definitions();
    $receipt_a = $this->receipt([$definitions[0]], 'city');
    $receipt_b = $this->receipt([$definitions[1]], 'city');
    $request = [
      'candidate_receipts' => [$receipt_a, $receipt_b],
      'cells' => $cells,
      'seed' => 'dg028-placement-seed',
      'profile' => 'urban',
      'party_level' => 3,
    ];

    $plan = ActorPlacementPlanner::plan($request);
    $reversed = $request;
    $reversed['candidate_receipts'] = array_reverse($reversed['candidate_receipts']);
    $reversed['cells'] = array_reverse($cells);
    $this->assertSame($plan, ActorPlacementPlanner::plan($reversed));

    $this->assertSame(ActorPlacementPlanner::SCHEMA_VERSION, $plan['schema_version']);
    $this->assertSame(ActorPlacementPlanner::BASIS, $plan['basis']);
    $this->assertSame(ActorPlacementPlanner::STATUS_PLANNED, $plan['status']);
    $this->assertSame('city', $plan['profile_id']);
    $this->assertSame('dg028-placement-seed', $plan['seed']);
    $this->assertSame(3, $plan['party_level']);
    $target = DistrictPopulationPlanner::target(3, 'dg028-placement-seed');
    $this->assertSame($target, $plan['target']);
    $this->assertSame($target['actor_count'], $plan['actor_count']);
    $this->assertCount($target['actor_count'], $plan['placements']);
    $this->assertCount($target['actor_count'], array_unique(array_column($plan['placements'], 'h3_index')));
    $this->assertCount($target['actor_count'], array_unique(array_column($plan['placements'], 'instance_key')));

    $expected = DistrictPopulationPlanner::plan($target['actor_count'], array_reverse($definitions), array_reverse($cells), 'dg028-placement-seed');
    $this->assertSame($expected['placements'], $plan['placements']);
    $this->assertSame($this->sorted($cells), $plan['legal_cells']);
    $this->assertCount(count($cells), $plan['legal_cells']);

    $this->assertSame(2, $plan['evidence']['candidate_receipts']);
    $this->assertSame(2, $plan['evidence']['canonical_candidates']);
    $this->assertSame(count($cells), $plan['evidence']['input_cells']);
    $this->assertSame(count($cells), $plan['evidence']['legal_cells']);
    $this->assertSame(0, $plan['evidence']['excluded_cells']);
    $this->assertSame($target['actor_count'], $plan['evidence']['placement_count']);
    $this->assertSame(DistrictPopulationPlanner::class, $plan['evidence']['planner']);
    $this->assertFalse($plan['evidence']['model_prompt_used']);
    $this->assertFalse($plan['evidence']['mutation_performed']);
    $this->assertFalse($plan['evidence']['placement_performed']);
    $this->assertFalse($plan['evidence']['actor_instantiated']);
  }

  public function testExcludesOccupiedProtectedStairImpassableAndInvalidElevationCells(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $descriptors = [];
    foreach ($cells as $index => $cell) {
      $descriptors[$index] = [
        'h3_index' => $cell,
        'terrain_type' => 'dirt',
        'passable' => TRUE,
        'role' => 'ground',
      ];
    }
    $descriptors[5]['passable'] = FALSE;
    $descriptors[6]['terrain_type'] = 'stairs';
    $descriptors[6]['elevation_ft'] = 0;
    $descriptors[7]['elevation_status'] = 'failed';
    $descriptors[8]['elevation_valid'] = FALSE;
    $descriptors[9]['elevation_ft'] = 'unknown';
    $descriptors[10]['elevation_status'] = 'ready';
    $descriptors[10]['elevation_ft'] = 0;

    $layout = [
      'profile' => 'forest',
      'cells' => array_values($descriptors),
      'entrance_cell' => $cells[2],
      'transition_cells' => [],
      'protected_cells' => [$cells[3]],
      'obstacles' => [
        ['h3_index' => $cells[4], 'family' => 'obstacle', 'passable' => FALSE],
      ],
    ];
    $plan = ActorPlacementPlanner::plan([
      'candidate_receipts' => $this->receipt($this->definitions(), 'forest'),
      'layout' => $layout,
      'seed' => 'dg028-exclusions-seed',
      'profile' => 'forest',
      'party_level' => 1,
      'exclusions' => [
        'occupied_cells' => [$cells[1]],
      ],
    ]);

    $expected_legal = [$cells[0], $cells[10], $cells[11], $cells[12], $cells[13], $cells[14], $cells[15], $cells[16], $cells[17], $cells[18]];
    sort($expected_legal, SORT_STRING);
    $this->assertSame($expected_legal, $plan['legal_cells']);
    $this->assertSame(10, $plan['legal_cell_count']);
    $this->assertSame(19, $plan['evidence']['input_cells']);
    $this->assertSame(9, $plan['evidence']['excluded_cells']);
    $this->assertSame([
      ActorPlacementPlanner::EXCLUSION_IMPASSABLE => 2,
      ActorPlacementPlanner::EXCLUSION_OCCUPIED => 1,
      ActorPlacementPlanner::EXCLUSION_PROTECTED => 2,
      ActorPlacementPlanner::EXCLUSION_STAIRS => 1,
      ActorPlacementPlanner::EXCLUSION_INVALID_ELEVATION => 3,
    ], $plan['excluded_counts']);
    $this->assertSame([$cells[4], $cells[5]], $this->sorted([$cells[4], $cells[5]]));
    $this->assertSame($this->sorted([$cells[4], $cells[5]]), $plan['excluded'][ActorPlacementPlanner::EXCLUSION_IMPASSABLE]);
    $this->assertSame([$cells[1]], $plan['excluded'][ActorPlacementPlanner::EXCLUSION_OCCUPIED]);
    $this->assertSame($this->sorted([$cells[2], $cells[3]]), $plan['excluded'][ActorPlacementPlanner::EXCLUSION_PROTECTED]);
    $this->assertSame([$cells[6]], $plan['excluded'][ActorPlacementPlanner::EXCLUSION_STAIRS]);
    $this->assertSame($this->sorted([$cells[7], $cells[8], $cells[9]]), $plan['excluded'][ActorPlacementPlanner::EXCLUSION_INVALID_ELEVATION]);

    $this->assertCount($plan['actor_count'], $plan['placements']);
    foreach ($plan['placements'] as $placement) {
      $this->assertContains($placement['h3_index'], $expected_legal);
    }
    $this->assertNotContains($cells[6], $plan['legal_cells']);
    $this->assertNotContains($cells[7], $plan['legal_cells']);
  }

  public function testExplicitExclusionListsAndCellFlagsAreApplied(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $descriptors = [];
    foreach ($cells as $cell) {
      $descriptors[] = ['h3_index' => $cell, 'passable' => TRUE];
    }
    $descriptors[1]['occupied'] = TRUE;
    $descriptors[2]['protected'] = TRUE;
    $descriptors[3]['stairs'] = TRUE;
    $descriptors[4] = ['h3_index' => $cells[4], 'role' => 'wall'];
    $plan = ActorPlacementPlanner::plan([
      'receipts' => [$this->receipt($this->definitions(), 'cave')],
      'cells' => $descriptors,
      'seed' => 'dg028-flags-seed',
      'profile_id' => 'cave',
      'party_level' => 1,
      'exclusions' => [
        'occupied_cells' => [$cells[5]],
        'protected_cells' => [$cells[6]],
        'stair_cells' => [$cells[7]],
        'invalid_elevation_cells' => [$cells[8]],
      ],
    ]);
    $excluded = array_merge(...array_values($plan['excluded']));
    foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $index) {
      $this->assertContains($cells[$index], $excluded);
      $this->assertNotContains($cells[$index], $plan['legal_cells']);
    }
    $this->assertCount(11, $plan['legal_cells']);
    $this->assertSame(2, $plan['excluded_counts'][ActorPlacementPlanner::EXCLUSION_OCCUPIED]);
    $this->assertSame(2, $plan['excluded_counts'][ActorPlacementPlanner::EXCLUSION_PROTECTED]);
    $this->assertSame(2, $plan['excluded_counts'][ActorPlacementPlanner::EXCLUSION_STAIRS]);
    $this->assertSame(1, $plan['excluded_counts'][ActorPlacementPlanner::EXCLUSION_INVALID_ELEVATION]);
    $this->assertSame(1, $plan['excluded_counts'][ActorPlacementPlanner::EXCLUSION_IMPASSABLE]);
  }

  public function testUnsupportedFootprintFailsExplicitly(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $definitions = $this->definitions();
    $definitions[0]['hex_footprint'] = 3;
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_multicell_actor_not_supported:forest-creature-a');
    ActorPlacementPlanner::plan([
      'candidate_receipts' => $this->receipt($definitions, 'forest'),
      'cells' => $cells,
      'seed' => 'dg028-footprint-seed',
      'profile' => 'forest',
      'party_level' => 1,
    ]);
  }

  public function testFallbackGenerationReceiptFailsExplicitly(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $receipt = $this->receipt([], 'forest', ActorCandidateResolver::STATUS_FALLBACK_GENERATION);
    $receipt['fallback_generation'] = [
      'required' => TRUE,
      'family' => 'actor',
      'reason' => ActorCandidateResolver::FALLBACK_REASON_NO_MATCH,
    ];
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('actor_placement_fallback_generation_required');
    ActorPlacementPlanner::plan([
      'candidate_receipts' => $receipt,
      'cells' => $cells,
      'seed' => 'dg028-fallback-seed',
      'profile' => 'forest',
      'party_level' => 1,
    ]);
  }

  public function testInsufficientLegalCellsFailsWithoutPartialPlan(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_insufficient_legal_cells');
    ActorPlacementPlanner::plan([
      'candidate_receipts' => $this->receipt($this->definitions(), 'forest'),
      'cells' => [$cell],
      'seed' => 'dg028-insufficient-seed',
      'profile' => 'forest',
      'party_level' => 10,
    ]);
  }

  public function testMalformedInputsFailExplicitly(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $base = [
      'candidate_receipts' => $this->receipt($this->definitions(), 'forest'),
      'cells' => $cells,
      'seed' => 'dg028-invalid-seed',
      'profile' => 'forest',
      'party_level' => 1,
    ];

    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_profile_invalid', function () use ($base): void {
      $request = $base;
      $request['profile'] = 'moon';
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_cell_invalid', function () use ($base): void {
      $request = $base;
      $request['cells'] = [H3SpatialHelper::latLngToH3Index(0.0, 0.0, 15)];
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_cell_invalid', function () use ($base, $cells): void {
      $request = $base;
      $request['cells'] = [' ' . $cells[0]];
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_duplicate_cell:', function () use ($base, $cells): void {
      $request = $base;
      $request['cells'] = [$cells[0], ['h3_index' => $cells[0]]];
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_receipt_invalid', function () use ($base): void {
      $request = $base;
      $request['candidate_receipts']['schema_version'] = 'unknown';
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_receipt_profile_mismatch:cave', function () use ($base): void {
      $request = $base;
      $request['candidate_receipts'] = $this->receipt($this->definitions(), 'cave');
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_layout_profile_mismatch', function () use ($base, $cells): void {
      $request = $base;
      $request['cells'] = ['profile' => 'cave', 'cells' => $cells];
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_exclusions_invalid', function () use ($base, $cells): void {
      $request = $base;
      $request['exclusions'] = ['unknown_cells' => [$cells[0]]];
      ActorPlacementPlanner::plan($request);
    });
    $this->assertThrows(\InvalidArgumentException::class, 'actor_placement_duplicate_candidate:', function () use ($base): void {
      $definitions = $this->definitions();
      $conflict = $definitions[0];
      $conflict['name'] = 'Conflicting name';
      $request = $base;
      $request['candidate_receipts'] = [$this->receipt([$definitions[0]], 'forest'), $this->receipt([$conflict], 'forest')];
      ActorPlacementPlanner::plan($request);
    });
  }

  private function assertThrows(string $class, string $message, callable $callback): void {
    try {
      $callback();
      $this->fail('Expected ' . $class . ' containing ' . $message);
    }
    catch (\Throwable $e) {
      $this->assertInstanceOf($class, $e);
      $this->assertStringContainsString($message, $e->getMessage());
    }
  }

  private function receipt(array $candidates, string $profile, string $status = ActorCandidateResolver::STATUS_CANONICAL): array {
    return [
      'schema_version' => ActorCandidateResolver::SCHEMA_VERSION,
      'basis' => ActorCandidateResolver::BASIS,
      'status' => $status,
      'profile_id' => $profile,
      'criteria' => ['profile_id' => $profile],
      'candidates' => $candidates,
      'fallback_generation' => NULL,
      'rejected_candidates' => [],
      'evidence' => [
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
        'placement_performed' => FALSE,
        'actor_instantiated' => FALSE,
      ],
    ];
  }

  private function definitions(): array {
    return [
      [
        'family' => 'actor',
        'definition_id' => 'forest-creature-a',
        'actor_id' => 'forest-creature-a',
        'version' => '1.0.0',
        'name' => 'Forest creature A',
        'level' => 1,
        'description' => 'An original small woodland creature.',
        'hex_footprint' => 1,
        'rarity' => 'common',
        'tags' => ['forest'],
        'matched_tags' => ['forest'],
        'level_distance' => 0,
        'payload' => [],
      ],
      [
        'family' => 'actor',
        'definition_id' => 'forest-creature-b',
        'actor_id' => 'forest-creature-b',
        'version' => '2.0.0',
        'name' => 'Forest creature B',
        'level' => 2,
        'description' => 'An original creature of wooded trails.',
        'hex_footprint' => 1,
        'rarity' => 'common',
        'tags' => ['forest'],
        'matched_tags' => ['forest'],
        'level_distance' => 1,
        'payload' => [],
      ],
    ];
  }

  private function sorted(array $cells): array {
    sort($cells, SORT_STRING);
    return $cells;
  }

}
