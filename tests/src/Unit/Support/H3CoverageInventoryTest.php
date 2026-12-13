<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Support;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class H3CoverageInventoryTest extends UnitTestCase {

  public function testStoredAndRepresentedCountsDeduplicateWithoutInventingChildren(): void {
    $cell = H3SpatialHelper::latLngToH3Index(30.2674, -97.7435, 14);
    $parent = H3SpatialHelper::h3CellParent($cell, 13);
    $siblings = array_values(array_filter(H3SpatialHelper::h3GridDisk($cell, 1),
      static fn(string $candidate): bool => $candidate !== $cell
        && H3SpatialHelper::h3CellParent($candidate, 13) === $parent));
    $this->assertNotEmpty($siblings);
    $grandparent = H3SpatialHelper::h3CellParent($parent, 12);
    $inventory = H3SpatialHelper::resolutionCoverageInventory([
      ['h3_index' => $cell, 'h3_resolution' => '14'],
      ['h3_index' => strtoupper($cell), 'h3_resolution' => 14],
      ['h3_index' => $siblings[0], 'h3_resolution' => 14],
      ['h3_index' => $parent, 'h3_resolution' => 13],
      ['h3_index' => $grandparent, 'h3_resolution' => 12],
      ['h3_index' => 'not-h3', 'h3_resolution' => 14],
      ['h3_index' => $parent, 'h3_resolution' => 14],
    ]);
    $this->assertSame(range(0, 15), array_keys($inventory));
    $this->assertSame(2, $inventory[14]['database_cell_count']);
    $this->assertSame(2, $inventory[14]['represented_cell_count']);
    $this->assertSame(2, $inventory[14]['excluded_index_count']);
    $this->assertSame(1, $inventory[13]['database_cell_count']);
    $this->assertSame(1, $inventory[13]['represented_cell_count']);
    $this->assertSame(1, $inventory[12]['represented_cell_count']);
    $this->assertSame(0, $inventory[11]['database_cell_count']);
    $this->assertSame(1, $inventory[11]['represented_cell_count']);
    $this->assertSame(0, $inventory[15]['represented_cell_count']);
    $this->assertSame(81386768741882, $inventory[14]['globe_cell_count']);
    $this->assertSame(2 / 81386768741882 * 100, $inventory[14]['coverage_percent']);
  }

}
