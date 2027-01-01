<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('dungeoncrawler_content')]
#[Group('generation')]
final class ForestCaveDistrictPlannerTest extends TestCase {

  public function testForestIsDeterministicAndRequiredCellsRemainTraversable(): void {
    $entrance = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $footprint = H3SpatialHelper::h3GridDisk($entrance, 6);
    $transitions = [$footprint[20], $footprint[80]];
    $original = $footprint;
    $plan = ForestCaveDistrictPlanner::plan($footprint, $entrance, $transitions, 'forest-seed', 0);
    $this->assertSame($original, $footprint);
    $this->assertSame($plan, ForestCaveDistrictPlanner::plan(array_reverse($footprint), $entrance, array_reverse($transitions), 'forest-seed', 0));
    $this->assertNotSame($plan, ForestCaveDistrictPlanner::plan($footprint, $entrance, $transitions, 'other-seed', 0));
    $this->assertSame('forest', $plan['profile']);
    $this->assertCount(count($footprint), $plan['cells']);
    $this->assertNotEmpty($plan['obstacles']);
    $terrain_counts = array_count_values(array_column($plan['cells'], 'terrain_type'));
    $this->assertSame((int) round(count($footprint) * 0.20), $terrain_counts['wall'] ?? 0);
    $this->assertSame((int) round(count($footprint) * 0.40), $terrain_counts['grass'] ?? 0);
    foreach ($plan['cells'] as $cell) {
      $this->assertContains($cell['terrain_type'], ['grass', 'dirt', 'wall']);
      $this->assertSame($cell['terrain_type'] !== 'wall', $cell['passable']);
      $this->assertSame('ground', $cell['role']);
    }
    $blocked = array_fill_keys(array_column($plan['obstacles'], 'h3_index'), TRUE);
    $this->assertSame([], array_values(array_intersect(array_keys($blocked), $plan['protected_cells'])));
    foreach ($plan['obstacles'] as $obstacle) {
      $this->assertSame('obstacle', $obstacle['family']);
      $this->assertSame('custom', $obstacle['category']);
      $this->assertFalse($obstacle['passable']);
      $this->assertNotEmpty($obstacle['description']);
    }
    $open = array_diff($footprint, array_keys($blocked));
    $reachable = $this->reachable($entrance, $open);
    $this->assertCount(count($open), $reachable);
    foreach ([$entrance, ...$transitions] as $required) {
      $this->assertArrayHasKey($required, $reachable);
    }
  }

  public function testForestRegenerationChangesCoherentTerrainRegions(): void {
    $entrance = H3SpatialHelper::latLngToH3Index(41.8781, -87.6298, 14);
    $footprint = H3SpatialHelper::h3GridDisk($entrance, 8);
    $transitions = [$footprint[30], $footprint[100]];
    $first = ForestCaveDistrictPlanner::plan($footprint, $entrance, $transitions, 'visible-region-a', 0);
    $second = ForestCaveDistrictPlanner::plan($footprint, $entrance, $transitions, 'visible-region-b', 0);
    $first_walls = array_fill_keys(array_column(array_filter(
      $first['cells'],
      static fn(array $cell): bool => $cell['terrain_type'] === 'wall',
    ), 'h3_index'), TRUE);
    $second_walls = array_fill_keys(array_column(array_filter(
      $second['cells'],
      static fn(array $cell): bool => $cell['terrain_type'] === 'wall',
    ), 'h3_index'), TRUE);
    $changed = array_merge(
      array_diff_key($first_walls, $second_walls),
      array_diff_key($second_walls, $first_walls),
    );

    $this->assertGreaterThanOrEqual(count($first_walls), count($changed));
    $this->assertGreaterThan(0.35, $this->sameWallNeighborRatio($first_walls));
    $this->assertGreaterThan(0.35, $this->sameWallNeighborRatio($second_walls));
  }

  public function testForestGenerationOptionsControlPercentagesAndDistribution(): void {
    $entrance = H3SpatialHelper::latLngToH3Index(41.8781, -87.6298, 14);
    $footprint = H3SpatialHelper::h3GridDisk($entrance, 7);
    $plan = ForestCaveDistrictPlanner::plan(
      $footprint,
      $entrance,
      [],
      'configured-forest',
      0,
      ['distribution' => 'scattered', 'wall_percent' => 10, 'grass_percent' => 50],
    );
    $counts = array_count_values(array_column($plan['cells'], 'terrain_type'));
    $this->assertSame((int) round(count($footprint) * 0.10), $counts['wall'] ?? 0);
    $this->assertSame((int) round(count($footprint) * 0.50), $counts['grass'] ?? 0);
    $this->assertSame('scattered', $plan['generation_options']['distribution']);
  }

  public function testCaveAllTraversableCellsArePhysicallyConnected(): void {
    $entrance = H3SpatialHelper::latLngToH3Index(37.7749, -122.4194, 14);
    $footprint = H3SpatialHelper::h3GridDisk($entrance, 7);
    $transitions = [$footprint[30], $footprint[100]];
    $plan = ForestCaveDistrictPlanner::plan($footprint, $entrance, $transitions, 'cave-seed', -2);
    $this->assertSame($plan, ForestCaveDistrictPlanner::plan(array_reverse($footprint), $entrance, array_reverse($transitions), 'cave-seed', -2));
    $this->assertSame('cave', $plan['profile']);
    $this->assertSame([], $plan['obstacles']);
    $roles = array_column($plan['cells'], 'role');
    $this->assertContains('chamber', $roles);
    $this->assertContains('corridor', $roles);
    $this->assertContains('wall', $roles);
    $open = [];
    foreach ($plan['cells'] as $cell) {
      $this->assertSame($cell['role'] !== 'wall', $cell['passable']);
      $this->assertSame($cell['passable'] ? 'rough_stone' : 'wall', $cell['terrain_type']);
      if ($cell['passable']) {
        $open[] = $cell['h3_index'];
      }
    }
    $reachable = $this->reachable($entrance, $open);
    $this->assertCount(count($open), $reachable);
    foreach ($transitions as $cell) {
      $this->assertArrayHasKey($cell, $reachable);
    }
  }

  public function testRealFullDistrictAndPentagon(): void {
    $anchor = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $district = H3SpatialHelper::districtTacticalCells($anchor);
    $plan = ForestCaveDistrictPlanner::plan($district, $anchor, [$district[0], end($district)], 'full', -1);
    $this->assertCount(count($district), $plan['cells']);
    $open = array_column(array_filter($plan['cells'], static fn(array $cell): bool => $cell['passable']), 'h3_index');
    $this->assertCount(count($open), $this->reachable($anchor, $open));

    $pentagon = '8e0800000000007';
    $disk = H3SpatialHelper::h3GridDisk($pentagon, 2);
    $plan = ForestCaveDistrictPlanner::plan($disk, $pentagon, [end($disk)], 'pentagon', -1);
    $open = array_column(array_filter($plan['cells'], static fn(array $cell): bool => $cell['passable']), 'h3_index');
    $this->assertCount(count($open), $this->reachable($pentagon, $open));
  }

  public function testSingleCellFootprintRemainsTraversable(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    foreach ([0, -1, 1, 2, -4] as $level) {
      $plan = ForestCaveDistrictPlanner::plan([$cell], $cell, [$cell], 'seed', $level);
      $this->assertTrue($plan['cells'][0]['passable']);
      $this->assertSame([], $plan['obstacles']);
      $this->assertSame($level === 0 ? 'forest' : 'cave', $plan['profile']);
      $this->assertSame($level, $plan['level']);
    }
  }

  public function testPositiveLevelsUseCaveProfileAndDeterminism(): void {
    $entrance = H3SpatialHelper::latLngToH3Index(41.8781, -87.6298, 14);
    $footprint = H3SpatialHelper::h3GridDisk($entrance, 5);
    $transitions = [$footprint[25], $footprint[55]];
    foreach ([1, 3, 12] as $level) {
      $plan = ForestCaveDistrictPlanner::plan($footprint, $entrance, $transitions, 'upper-seed', $level);
      $this->assertSame($plan, ForestCaveDistrictPlanner::plan(array_reverse($footprint), $entrance, array_reverse($transitions), 'upper-seed', $level));
      $this->assertSame('cave', $plan['profile']);
      $this->assertSame($level, $plan['level']);
      $this->assertSame([], $plan['obstacles']);
      $roles = array_column($plan['cells'], 'role');
      $this->assertContains('chamber', $roles);
      $this->assertContains('corridor', $roles);
      $open = array_column(array_filter($plan['cells'], static fn(array $cell): bool => $cell['passable']), 'h3_index');
      $reachable = $this->reachable($entrance, $open);
      $this->assertCount(count($open), $reachable);
      foreach ($transitions as $cell) {
        $this->assertArrayHasKey($cell, $reachable);
      }
    }
  }

  public function testInvalidInputsFailRatherThanInventingConnectivity(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $disk = H3SpatialHelper::h3GridDisk($cell, 2);
    $far = end($disk);
    $wrong_resolution = H3SpatialHelper::h3CellParent($cell, 13);
    $cases = [
      [[], $cell, [], 'seed', 0],
      [array_fill(0, 2402, $cell), $cell, [], 'seed', 0],
      [[$cell, $cell], $cell, [], 'seed', 0],
      [[$cell], $cell, [$cell, $cell], 'seed', 0],
      [[$cell], $cell, [$far], 'seed', 0],
      [[$cell, $far], $cell, [], 'seed', 0],
      [[$wrong_resolution], $wrong_resolution, [], 'seed', 0],
      [[strtoupper($cell)], strtoupper($cell), [], 'seed', 0],
      [['8e0000000000000'], '8e0000000000000', [], 'seed', 0],
      [[$cell], $cell, [], '', 0],
    ];
    foreach ($cases as $arguments) {
      try {
        ForestCaveDistrictPlanner::plan(...$arguments);
        $this->fail('Invalid planner inputs must fail.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertNotSame('', $exception->getMessage());
      }
    }

  }

  private function sameWallNeighborRatio(array $walls): float {
    $same = 0;
    $total = 0;
    foreach (array_keys($walls) as $cell) {
      foreach (array_slice(H3SpatialHelper::h3GridDisk($cell, 1), 1) as $neighbor) {
        $total++;
        if (isset($walls[$neighbor])) {
          $same++;
        }
      }
    }
    return $total > 0 ? $same / $total : 0.0;
  }

  public function testDownwardPolicyIsStableScopedAndBounded(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 10);
    $results = [];
    for ($i = 0; $i < 1000; $i++) {
      $results[] = ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $cell, 0);
    }
    $count = count(array_filter($results));
    $this->assertGreaterThan(150, $count);
    $this->assertLessThan(250, $count);
    $this->assertSame($results[23], ForestCaveDistrictPlanner::proposesDownward('campaign-23', 'world', $cell, 0));
    $this->assertNotSame(
      $results,
      array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'other-world', $cell, 0), range(0, 999))
    );
    $this->assertNotSame(
      $results,
      array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $cell, -1), range(0, 999))
    );
    $other_cell = H3SpatialHelper::h3GridDisk($cell, 1)[1];
    $this->assertNotSame(
      $results,
      array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $other_cell, 0), range(0, 999))
    );
    $positive = array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $cell, 1), range(0, 999));
    $this->assertNotSame($results, $positive);
    $this->assertContains(TRUE, $positive);
    $this->assertSame($positive, array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $cell, 1), range(0, 999)));
    $above = array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $cell, 2), range(0, 999));
    $this->assertNotSame($positive, $above);
    $this->assertContains(TRUE, $above);
    $below = array_map(static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward('campaign-' . $i, 'world', $cell, -2), range(0, 999));
    $this->assertNotSame($positive, $below);
    $this->assertContains(TRUE, $below);
    $this->assertIsBool(ForestCaveDistrictPlanner::proposesDownward('campaign-1', 'world', $cell, PHP_INT_MIN));
    $this->assertIsBool(ForestCaveDistrictPlanner::proposesDownward('campaign-1', 'world', $cell, PHP_INT_MAX));
    $this->expectException(\InvalidArgumentException::class);
    ForestCaveDistrictPlanner::proposesDownward(' ', 'world', $cell, 0);
  }

  public function testProfileOpeningProbabilityAndVariablePathLength(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 10);
    $forest = count(array_filter(array_map(
      static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward(
        'campaign-' . $i,
        'world',
        $cell,
        0,
        'forest',
      ),
      range(0, 999),
    )));
    $cave = count(array_filter(array_map(
      static fn(int $i): bool => ForestCaveDistrictPlanner::proposesDownward(
        'campaign-' . $i,
        'world',
        $cell,
        -1,
        'cave',
      ),
      range(0, 999),
    )));
    $this->assertGreaterThan(150, $forest);
    $this->assertLessThan(250, $forest);
    $this->assertGreaterThan(20, $cave);
    $this->assertLessThan(80, $cave);
    $this->assertFalse(ForestCaveDistrictPlanner::proposesDownward(
      'campaign-1',
      'world',
      $cell,
      0,
      'city',
    ));
    $lengths = [];
    foreach (range(0, 200) as $i) {
      $lengths[] = ForestCaveDistrictPlanner::transitionPathLength(
        'campaign-' . $i,
        'world',
        $cell,
        0,
        'forest',
      );
    }
    $this->assertGreaterThanOrEqual(5, min($lengths));
    $this->assertLessThanOrEqual(20, max($lengths));
    $this->assertContains(5, $lengths);
    $this->assertContains(20, $lengths);
  }

  /**
   * @param list<string> $open
   * @return array<string, bool>
   */
  private function reachable(string $start, array $open): array {
    $set = array_fill_keys($open, TRUE);
    if (!isset($set[$start])) {
      return [];
    }
    $seen = [$start => TRUE];
    $queue = [$start];
    for ($i = 0; $i < count($queue); $i++) {
      foreach (array_slice(H3SpatialHelper::h3GridDisk($queue[$i], 1), 1) as $neighbor) {
        if (isset($set[$neighbor]) && !isset($seen[$neighbor])) {
          $seen[$neighbor] = TRUE;
          $queue[] = $neighbor;
        }
      }
    }
    return $seen;
  }

}
