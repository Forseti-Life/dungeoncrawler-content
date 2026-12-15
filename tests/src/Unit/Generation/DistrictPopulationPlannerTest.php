<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictPopulationPlanner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('generation')]
final class DistrictPopulationPlannerTest extends TestCase {

  public function testSecondaryMultiplierAndActorCountAreStable(): void {
    $draws = [];
    foreach (range(0, 99) as $index) {
      $target = DistrictPopulationPlanner::target(4, 'district-' . $index);
      $this->assertSame($target, DistrictPopulationPlanner::target(4, 'district-' . $index));
      $this->assertGreaterThanOrEqual(0.75, $target['secondary_multiplier']);
      $this->assertLessThanOrEqual(5, $target['secondary_multiplier']);
      $this->assertSame((int) ceil(4 * 1.5 * $target['secondary_multiplier']), $target['actor_count']);
      $draws[] = $target['secondary_multiplier'];
    }
    $this->assertCount(100, array_unique($draws));
    $this->assertLessThan(1, min($draws));
    $this->assertGreaterThan(4.75, max($draws));
  }

  public function testCountAndSeededPlacementPreserveCanonicalVersions(): void {
    $cells = H3SpatialHelper::h3GridDisk(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14), 2);
    $definitions = $this->definitions();
    $plan = DistrictPopulationPlanner::plan(6, $definitions, $cells, 'seed');
    $this->assertSame($plan, DistrictPopulationPlanner::plan(6, array_reverse($definitions), array_reverse($cells), 'seed'));
    $this->assertCount(6, $plan['placements']);
    $this->assertCount(6, array_unique(array_column($plan['placements'], 'h3_index')));
    $this->assertCount(6, array_unique(array_column($plan['placements'], 'instance_key')));
    foreach ($plan['placements'] as $placement) {
      $this->assertContains($placement['h3_index'], $cells);
      $candidate = array_values(array_filter($definitions, static fn(array $definition): bool => $definition['actor_id'] === $placement['actor_id']))[0];
      foreach (['version', 'level', 'name', 'description'] as $key) {
        $this->assertSame($candidate[$key], $placement[$key]);
      }
    }
    $this->assertNotSame($plan, DistrictPopulationPlanner::plan(6, $definitions, $cells, 'other'));
  }

  public function testInsufficientSpaceFailsWithoutPartialPopulation(): void {
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_insufficient_legal_cells');
    DistrictPopulationPlanner::plan(2, $this->definitions(), [H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14)], 'seed');
  }

  public function testUnsupportedFootprintFailsExplicitly(): void {
    $definitions = $this->definitions();
    $definitions[0]['hex_footprint'] = 2;
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_population_multicell_actor_not_supported');
    DistrictPopulationPlanner::plan(1, $definitions, [H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14)], 'seed');
  }

  public function testMissingDescriptionFails(): void {
    $definitions = $this->definitions();
    $definitions[0]['description'] = '';
    $this->expectException(\InvalidArgumentException::class);
    DistrictPopulationPlanner::plan(1, $definitions, [H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14)], 'seed');
  }

  private function definitions(): array {
    return [
      ['actor_id' => 'forest-creature-a', 'version' => '1.0.0', 'level' => 1, 'name' => 'Forest creature A', 'description' => 'An original small woodland creature.', 'hex_footprint' => 1],
      ['actor_id' => 'forest-creature-b', 'version' => '2.0.0', 'level' => 2, 'name' => 'Forest creature B', 'description' => 'An original creature of wooded trails.', 'hex_footprint' => 1],
    ];
  }

}
