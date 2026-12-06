<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Geometry;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\TestCase;

/**
 * Tests r11 chunk neighborhoods using the shared native H3 helper.
 *
 * @group dungeoncrawler_content
 */
class H3ChunkNeighborhoodTest extends TestCase {

  public function testFiveFootFrameProjectsAdjacentCentersAndIndexesDirectly(): void {
    $origin = H3SpatialHelper::projectLevelAxialToLocalFiveFootFrame(0, 0);
    $east = H3SpatialHelper::projectLevelAxialToLocalFiveFootFrame(1, 0);
    $north = H3SpatialHelper::projectLevelAxialToLocalFiveFootFrame(0, 1);
    $this->assertSame(0.0, $origin['latitude']);
    $this->assertSame(0.0, $origin['longitude']);
    $this->assertEqualsWithDelta(1.524, hypot($east['x_m'], $east['y_m']), 1e-12);
    $this->assertEqualsWithDelta(1.524, hypot($north['x_m'], $north['y_m']), 1e-12);
    $this->assertSame(
      H3SpatialHelper::latLngToH3Index(0.0, 0.0, 11),
      H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], 11),
    );
    $this->assertSame('89754e64937ffff', H3SpatialHelper::localFiveFootFrameH3Index(-517, -771, 9));
    $this->assertSame('89754e64927ffff', H3SpatialHelper::localFiveFootFrameH3Index(-589, -811, 9));
    $fine = H3SpatialHelper::localFiveFootFrameH3Index(-9, -4, 14);
    $direct = H3SpatialHelper::localFiveFootFrameH3Index(-9, -4, 13);
    $this->assertSame('8d754e64992957f', $direct);
    $this->assertNotSame(H3SpatialHelper::h3CellParent($fine, 13), $direct);
  }

  public function testFiveFootFrameRejectsCentersOutsideItsDomain(): void {
    $inside = H3SpatialHelper::projectLevelAxialToLocalFiveFootFrame(0, 6561);
    $this->assertLessThanOrEqual(10000.0, $inside['y_m']);
    foreach ([[0, 6562], [0, -6562], [PHP_INT_MAX, PHP_INT_MIN]] as [$q, $r]) {
      try {
        H3SpatialHelper::projectLevelAxialToLocalFiveFootFrame($q, $r);
        $this->fail('Out-of-domain coordinates must be rejected.');
      }
      catch (\OutOfRangeException $e) {
        $this->assertStringContainsString('local-flat-top-5ft-v1', $e->getMessage());
      }
    }
  }

  public function testFiveFootFrameScopeUsesDirectCellAndNativeDisk(): void {
    $current = H3SpatialHelper::localFiveFootFrameH3Index(-9, -4, 13);
    $scope = H3SpatialHelper::localFiveFootFrameH3Disk(-9, -4, 13, 1);
    $this->assertSame($current, $scope[0]);
    $this->assertSame(H3SpatialHelper::h3GridDisk($current, 1), $scope);
    $fine = H3SpatialHelper::localFiveFootFrameH3Index(-9, -4, 14);
    $this->assertNotSame(H3SpatialHelper::h3CellParent($fine, 13), $scope[0]);
    $this->assertSame([$current], H3SpatialHelper::localFiveFootFrameH3Disk(-9, -4, 13, 0));
  }

  public function testCurrentChunkPrecedesSixActualNeighbors(): void {
    $current = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 11);
    $cells = H3SpatialHelper::r11ChunkAndNeighbors(strtoupper($current));
    $this->assertCount(7, $cells);
    $this->assertSame($current, $cells[0]);
    $this->assertCount(7, array_unique($cells));
    $neighbors = array_slice($cells, 1);
    $sorted = $neighbors;
    sort($sorted, SORT_STRING);
    $this->assertSame($sorted, $neighbors);
    foreach ($neighbors as $neighbor) {
      $this->assertSame(1, H3SpatialHelper::h3GridDistance($current, $neighbor));
      $this->assertContains($current, H3SpatialHelper::r11ChunkAndNeighbors($neighbor));
    }
  }

  public function testPentagonHasFiveNeighbors(): void {
    $pentagon = '8b0800000000fff';
    $cells = H3SpatialHelper::r11ChunkAndNeighbors($pentagon);
    $this->assertCount(6, $cells);
    $this->assertSame($pentagon, $cells[0]);
    $this->assertCount(6, array_unique($cells));
    foreach (array_slice($cells, 1) as $neighbor) {
      $this->assertSame(1, H3SpatialHelper::h3GridDistance($pentagon, $neighbor));
      $neighborCells = H3SpatialHelper::r11ChunkAndNeighbors($neighbor);
      $this->assertCount(7, $neighborCells);
      $this->assertContains($pentagon, $neighborCells);
    }
  }

  public function testRejectsWrongResolution(): void {
    $this->expectException(\InvalidArgumentException::class);
    H3SpatialHelper::r11ChunkAndNeighbors(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 9));
  }

  public function testRejectsInvalidCell(): void {
    $this->expectException(\InvalidArgumentException::class);
    H3SpatialHelper::r11ChunkAndNeighbors('0');
  }

  public function testNativeDisksSupportDifferentResolutionsAndBoundedRadii(): void {
    foreach ([9, 11, 14] as $resolution) {
      $origin = H3SpatialHelper::latLngToH3Index(0.0, 0.0, $resolution);
      $this->assertSame([$origin], H3SpatialHelper::h3GridDisk($origin, 0));
      $disk = H3SpatialHelper::h3GridDisk($origin, 2);
      $this->assertCount(19, $disk);
      $this->assertSame($origin, $disk[0]);
      $this->assertCount(19, array_unique($disk));
      foreach ($disk as $cell) {
        $this->assertLessThanOrEqual(2, H3SpatialHelper::h3GridDistance($origin, $cell));
      }
    }
    $origin = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 11);
    $this->assertCount(817, H3SpatialHelper::h3GridDisk($origin, 16));
  }

  public function testNativeIndexAndBoundaryAbiAcrossEveryResolution(): void {
    for ($resolution = 0; $resolution <= 15; $resolution++) {
      $cell = H3SpatialHelper::latLngToH3Index(37.7749, -122.4194, $resolution);
      $this->assertSame($resolution, H3SpatialHelper::h3CellResolution($cell));
      $this->assertSame([$cell], H3SpatialHelper::h3GridDisk($cell, 0));
      $boundary = H3SpatialHelper::h3CellBoundary($cell);
      $this->assertGreaterThanOrEqual(5, count($boundary));
      $this->assertLessThanOrEqual(10, count($boundary));

      if ($resolution > 0) {
        $parent = H3SpatialHelper::h3CellParent($cell, $resolution - 1);
        $this->assertSame($resolution - 1, H3SpatialHelper::h3CellResolution($parent));
      }
    }
  }

  public function testNativeDiskHandlesPentagonAtLargerRadius(): void {
    $pentagon = '8b0800000000fff';
    $disk = H3SpatialHelper::h3GridDisk($pentagon, 2);
    $this->assertSame($pentagon, $disk[0]);
    $this->assertCount(16, $disk);
    $this->assertCount(16, array_unique($disk));
  }

  public function testProposedCityDistrictCellsAreNativeH3Neighbors(): void {
    $districts = ['89754e64937ffff', '89754a914cbffff', '89754e64927ffff'];
    foreach ($districts as $district) {
      $this->assertSame(9, H3SpatialHelper::h3CellResolution($district));
      $neighbors = H3SpatialHelper::h3GridDisk($district, 1);
      foreach ($districts as $other) {
        $this->assertContains($other, $neighbors);
      }
    }
  }

  public function testNativeDiskRejectsRadiusOutsideBudget(): void {
    $origin = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 11);
    foreach ([-1, 17] as $radius) {
      try {
        H3SpatialHelper::h3GridDisk($origin, $radius);
        $this->fail('Out-of-budget radius should be rejected.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString('radius', $e->getMessage());
      }
    }
  }

  public function testHierarchyDoesNotReplaceDirectGeometricIndexing(): void {
    $q = -10;
    $r = -2;
    $origin = ['latitude' => 0.000421, 'longitude' => 0.000870];
    $latitude = $origin['latitude'] + 1.524 * ($r + $q / 2) / 111320;
    $longitude = $origin['longitude'] + (sqrt(3) / 2) * 1.524 * $q / (111320 * cos(deg2rad($origin['latitude'])));
    $fine = H3SpatialHelper::latLngToH3Index($latitude, $longitude, 14);
    $this->assertSame('8e754e64d2d12af', $fine);
    $this->assertSame(14, H3SpatialHelper::h3CellResolution($fine));
    $this->assertSame('8d754e64d2d12bf', H3SpatialHelper::h3CellParent($fine, 13));
    $this->assertSame('8d754e64d2d123f', H3SpatialHelper::latLngToH3Index($latitude, $longitude, 13));
    $this->assertSame($fine, H3SpatialHelper::h3CellParent(strtoupper($fine), 14));
  }

  public function testDistrictEnumeratesItsNativeTacticalChildren(): void {
    foreach ([[90.0, 0.0], [0.0, 0.0]] as [$latitude, $longitude]) {
      $anchor = H3SpatialHelper::latLngToH3Index($latitude, $longitude, 14);
      $district = H3SpatialHelper::h3CellParent($anchor, 10);
      $cells = H3SpatialHelper::districtTacticalCells($anchor);
      $this->assertCount(2401, $cells);
      $this->assertCount(2401, array_unique($cells));
      $this->assertContains($anchor, $cells);
      foreach ($cells as $cell) {
        $this->assertSame($district, H3SpatialHelper::h3CellParent($cell, 10));
        $offset = H3SpatialHelper::h3CellOffset($anchor, $cell);
        $this->assertSame($cell, H3SpatialHelper::h3CellAtOffset($anchor, $offset['q'], $offset['r']));
      }
    }
  }

  public function testDistrictRejectsNonTacticalAnchor(): void {
    $this->expectException(\InvalidArgumentException::class);
    H3SpatialHelper::districtTacticalCells(H3SpatialHelper::latLngToH3Index(0.0, 0.0, 10));
  }

  public function testNativeBoundaryUsesActualCellVertices(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 11);
    $boundary = H3SpatialHelper::h3CellBoundary($cell);
    $this->assertCount(6, $boundary);
    $this->assertCount(6, array_unique(array_map('serialize', $boundary)));
    $this->assertNotSame($boundary[0], $boundary[5]);
    $pentagon = H3SpatialHelper::h3CellBoundary('8b0800000000fff');
    $this->assertGreaterThanOrEqual(5, count($pentagon));
    $this->assertLessThanOrEqual(10, count($pentagon));
  }

  /**
   * Tests native cell centers round-trip, including pentagons and poles.
   */
  public function testNativeCellCenterIndexesBackToTheSameCell(): void {
    $cells = ['8b0800000000fff'];
    foreach ([0, 9, 11, 14, 15] as $resolution) {
      foreach ([[0.0, 0.0], [37.7749, -122.4194], [89.9, 179.99]] as [$latitude, $longitude]) {
        $cells[] = H3SpatialHelper::latLngToH3Index($latitude, $longitude, $resolution);
      }
    }
    foreach ($cells as $cell) {
      $center = H3SpatialHelper::h3CellCenter(strtoupper($cell));
      $this->assertSame($cell, H3SpatialHelper::latLngToH3Index(
        $center['latitude'], $center['longitude'], H3SpatialHelper::h3CellResolution($cell),
      ));
    }
  }

  /**
   * Tests local offsets identify distinct native cells with native adjacency.
   */
  public function testLocalOffsetsRoundTripAndPreserveNeighborRelations(): void {
    $origin = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $cells = [];
    for ($q = -10; $q <= 10; $q++) {
      for ($r = -10; $r <= 10; $r++) {
        $cell = H3SpatialHelper::h3CellAtOffset($origin, $q, $r);
        $this->assertSame(['q' => $q, 'r' => $r], H3SpatialHelper::h3CellOffset($origin, $cell));
        $cells[] = $cell;
      }
    }
    $this->assertCount(441, array_unique($cells));
    foreach ([[1, 0], [0, 1], [-1, 1], [-1, 0], [0, -1], [1, -1]] as [$q, $r]) {
      $this->assertSame(1, H3SpatialHelper::h3GridDistance($origin, H3SpatialHelper::h3CellAtOffset($origin, $q, $r)));
    }
  }

  /**
   * Tests district-view coordinates remain reversible near pentagon distortion.
   */
  public function testDistrictLocalOffsetsRoundTripNearPentagon(): void {
    $pentagon_child = '8b0800000000fff';
    $origin = H3SpatialHelper::h3CellParent($pentagon_child, 9);
    $cells = H3SpatialHelper::h3GridDisk($origin, 2);
    $this->assertContains($origin, $cells);
    $offsets = [];
    foreach ($cells as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($origin, $cell);
      $this->assertSame($cell, H3SpatialHelper::h3CellAtOffset($origin, $offset['q'], $offset['r']));
      $offsets[] = $offset['q'] . ':' . $offset['r'];
    }
    $this->assertCount(count($cells), array_unique($offsets));
  }

  /**
   * Tests invalid and incompatible local coordinates fail explicitly.
   */
  public function testLocalOffsetsRejectInvalidInputs(): void {
    $origin = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    foreach ([[PHP_INT_MAX, 0], [0, PHP_INT_MIN]] as [$q, $r]) {
      try {
        H3SpatialHelper::h3CellAtOffset($origin, $q, $r);
        $this->fail('Out-of-range offsets must be rejected.');
      }
      catch (\OutOfRangeException $exception) {
        $this->assertStringContainsString('coordinate range', $exception->getMessage());
      }
    }
    $this->expectException(\InvalidArgumentException::class);
    H3SpatialHelper::h3CellOffset($origin, H3SpatialHelper::latLngToH3Index(0.0, 0.0, 11));
  }

  /**
   * Tests a pentagon's deleted direction does not invent a sixth neighbor.
   */
  public function testLocalOffsetRejectsDeletedPentagonDirection(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('localIjToCell failed');
    H3SpatialHelper::h3CellAtOffset('8b0800000000fff', -1, 1);
  }

  public function testInvalidParentResolutionIsRejected(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 9);
    foreach ([-1, 10] as $resolution) {
      try {
        H3SpatialHelper::h3CellParent($cell, $resolution);
        $this->fail('Invalid parent resolution should be rejected.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString('parent resolution', $e->getMessage());
      }
    }
  }

  public function testInvalidCellIsRejectedByBoundaryAndResolution(): void {
    foreach (['h3CellResolution', 'h3CellBoundary', 'h3CellCenter', 'h3CellParent'] as $method) {
      try {
        H3SpatialHelper::$method('0', ...($method === 'h3CellParent' ? [0] : []));
        $this->fail('Invalid cell should be rejected.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString('valid H3 cell', $e->getMessage());
      }
    }
  }

  public function testInvalidCoordinatesCannotProduceAValidLookingCell(): void {
    foreach ([[NAN, 0.0], [0.0, INF], [90.01, 0.0], [0.0, -180.01]] as [$latitude, $longitude]) {
      try {
        H3SpatialHelper::latLngToH3Index($latitude, $longitude, 11);
        $this->fail('Invalid H3 coordinates should be rejected.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString('latitude and longitude', $e->getMessage());
      }
    }
  }

  public function testBoundariesRemainAvailableAtPolesAndAntimeridian(): void {
    foreach ([[90.0, 0.0], [-90.0, 0.0], [0.0, 180.0], [0.0, -180.0]] as [$latitude, $longitude]) {
      $cell = H3SpatialHelper::latLngToH3Index($latitude, $longitude, 9);
      $boundary = H3SpatialHelper::h3CellBoundary($cell);
      $this->assertGreaterThanOrEqual(5, count($boundary));
      $this->assertLessThanOrEqual(10, count($boundary));
    }
  }

}
