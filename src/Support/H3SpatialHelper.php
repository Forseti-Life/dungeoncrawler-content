<?php

namespace Drupal\dungeoncrawler_content\Support;

/**
 * Shared H3 + spatial projection helpers for runtime and update hooks.
 */
final class H3SpatialHelper {

  /**
   * Active res14 hex size in meters for axial projection.
   */
  public const H3_HEX_SIZE_METERS = 2.2;

  /**
   * Earth meters-per-degree latitude approximation.
   */
  public const METERS_PER_DEGREE_LATITUDE = 111320.0;

  public const LOCAL_FIVE_FOOT_FRAME = 'local-flat-top-5ft-v1';
  public const NATIVE_H3_LEVEL_SPACE = 'native_h3_level_space';
  public const DISTRICT_RESOLUTION = 10;
  public const TACTICAL_RESOLUTION = 14;
  public const TACTICAL_STEP_METERS = 1.524;
  public const LOCAL_FRAME_LIMIT_METERS = 10000.0;

  /**
   * Shared libh3 FFI handle.
   *
   * @var \FFI|null
   */
  private static ?\FFI $h3Ffi = NULL;

  /**
   * Get shared libh3 FFI handle.
   */
  public static function getH3Ffi(): \FFI {
    if (self::$h3Ffi instanceof \FFI) {
      return self::$h3Ffi;
    }
    if (!extension_loaded('ffi')) {
      throw new \RuntimeException('True H3 index generation requires PHP FFI extension (ext-ffi).');
    }

    try {
      $ffi = \FFI::cdef(
        'typedef unsigned long long H3Index;
         typedef unsigned int H3Error;
         typedef struct { double lat; double lng; } LatLng;
         typedef struct { int numVerts; LatLng verts[10]; } CellBoundary;
         typedef struct { int i; int j; } CoordIJ;
         H3Error latLngToCell(const LatLng* g, int res, H3Index* out);
         H3Error cellToLatLng(H3Index h, LatLng* g);
         H3Error gridDistance(H3Index origin, H3Index h3, long long* distance);
         int isValidCell(H3Index h);
         int isPentagon(H3Index h);
         int getResolution(H3Index h);
         H3Error getNumCells(int res, long long* out);
         H3Error cellToParent(H3Index h, int parentRes, H3Index* parent);
         H3Error cellToChildrenSize(H3Index h, int childRes, long long* out);
         H3Error cellToChildren(H3Index h, int childRes, H3Index* children);
         H3Error cellToChildPos(H3Index child, int parentRes, long long* out);
         H3Error childPosToCell(long long pos, H3Index parent, int childRes, H3Index* out);
         H3Error cellToBoundary(H3Index h, CellBoundary* boundary);
         H3Error cellToLocalIj(H3Index origin, H3Index h, unsigned int mode, CoordIJ* out);
         H3Error localIjToCell(H3Index origin, const CoordIJ* ij, unsigned int mode, H3Index* out);
         H3Error maxGridDiskSize(int k, long long* out);
         H3Error gridDisk(H3Index origin, int k, H3Index* out);',
        'libh3.so.1'
      );
      if (\FFI::sizeof($ffi->new('H3Index')) !== 8
        || \FFI::sizeof($ffi->new('H3Error')) !== 4
        || \FFI::sizeof($ffi->new('LatLng')) !== 16
        || \FFI::sizeof($ffi->new('CellBoundary')) !== 168
        || \FFI::sizeof($ffi->new('CoordIJ')) !== 8
        || pack('S', 1) !== "\x01\x00") {
        throw new \RuntimeException('Unsupported H3 FFI ABI or byte order.');
      }
      self::$h3Ffi = $ffi;
    }
    catch (\Throwable $e) {
      throw new \RuntimeException(
        sprintf(
          'True H3 index generation requires usable PHP FFI + libh3.so.1. FFI bootstrap failed: %s',
          $e->getMessage()
        ),
        0,
        $e
      );
    }

    return self::$h3Ffi;
  }

  /**
   * Convert WGS84 degrees lat/lng into canonical H3 index string.
   */
  public static function latLngToH3Index(float $latitude, float $longitude, int $resolution): string {
    if ($resolution < 0 || $resolution > 15) {
      throw new \RuntimeException(sprintf('H3 resolution %d is out of range (expected 0-15).', $resolution));
    }
    if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
      throw new \InvalidArgumentException('H3 latitude and longitude must be finite and within [-90, 90] and [-180, 180] degrees.');
    }

    $ffi = self::getH3Ffi();
    $coord = $ffi->new('LatLng');
    $coord->lat = deg2rad($latitude);
    $coord->lng = deg2rad($longitude);
    $out = $ffi->new('H3Index[1]');
    $error = (int) $ffi->latLngToCell(\FFI::addr($coord), $resolution, $out);
    if ($error !== 0) {
      throw new \RuntimeException(sprintf(
        'libh3 latLngToCell failed with error code %d for lat=%0.8f lng=%0.8f res=%d.',
        $error,
        $latitude,
        $longitude,
        $resolution
      ));
    }

    $raw = \FFI::string($ffi->cast('char *', \FFI::addr($out[0])), 8);
    $hex = ltrim(bin2hex(strrev($raw)), '0');
    if ($hex === '') {
      throw new \RuntimeException(sprintf(
        'libh3 returned empty H3 index for lat=%0.8f lng=%0.8f res=%d.',
        $latitude,
        $longitude,
        $resolution
      ));
    }

    return strtolower($hex);
  }

  /**
   * Project a level axial center into the versioned shared local frame.
   *
   * This checks the center only; callers must separately validate full extents.
   *
   * @return array{x_m: float, y_m: float, latitude: float, longitude: float}
   *   Unrounded metric and synthetic address coordinates.
   */
  public static function projectLevelAxialToLocalFiveFootFrame(int $q, int $r): array {
    $x = (sqrt(3.0) / 2.0) * self::TACTICAL_STEP_METERS * $q;
    $y = self::TACTICAL_STEP_METERS * ($r + $q / 2.0);
    if (!is_finite($x) || !is_finite($y)
      || abs($x) > self::LOCAL_FRAME_LIMIT_METERS
      || abs($y) > self::LOCAL_FRAME_LIMIT_METERS) {
      throw new \OutOfRangeException(sprintf(
        'Level axial center (%d, %d) is outside the %s domain.',
        $q,
        $r,
        self::LOCAL_FIVE_FOOT_FRAME
      ));
    }

    return [
      'x_m' => $x,
      'y_m' => $y,
      'latitude' => $y / self::METERS_PER_DEGREE_LATITUDE,
      'longitude' => $x / self::METERS_PER_DEGREE_LATITUDE,
    ];
  }

  /**
   * Index a level axial center directly at the requested H3 resolution.
   */
  public static function localFiveFootFrameH3Index(int $q, int $r, int $resolution): string {
    $point = self::projectLevelAxialToLocalFiveFootFrame($q, $r);
    return self::latLngToH3Index($point['latitude'], $point['longitude'], $resolution);
  }

  /**
   * Resolve a center's native H3 disk without using hierarchical parents.
   *
   * @return list<string>
   *   Current cell followed by its actual neighbors in deterministic order.
   */
  public static function localFiveFootFrameH3Disk(int $q, int $r, int $resolution, int $radius): array {
    return self::h3GridDisk(self::localFiveFootFrameH3Index($q, $r, $resolution), $radius);
  }

  /**
   * Compute grid distance between two canonical H3 indexes.
   */
  public static function h3GridDistance(string $origin_h3_index, string $target_h3_index): int {
    $ffi = self::getH3Ffi();
    $origin = self::parseCanonicalH3Index($origin_h3_index);
    $target = self::parseCanonicalH3Index($target_h3_index);
    $distance_out = $ffi->new('long long[1]');
    $error = (int) $ffi->gridDistance($origin[0], $target[0], $distance_out);
    if ($error !== 0) {
      throw new \RuntimeException(sprintf(
        'libh3 gridDistance failed with error code %d for origin=%s target=%s.',
        $error,
        $origin_h3_index,
        $target_h3_index
      ));
    }

    return (int) $distance_out[0];
  }

  /**
   * Return the resolution of a semantically valid H3 cell.
   */
  public static function h3CellResolution(string $h3_index): int {
    $ffi = self::getH3Ffi();
    $cell = self::parseCanonicalH3Index($h3_index);
    if ($ffi->isValidCell($cell[0]) !== 1) {
      throw new \InvalidArgumentException(sprintf('Expected a valid H3 cell, got "%s".', $h3_index));
    }
    return (int) $ffi->getResolution($cell[0]);
  }

  /**
   * Count stored cells and their represented parent cells at every resolution.
   */
  public static function resolutionCoverageInventory(iterable $rows): array {
    $ffi = self::getH3Ffi();
    $stored = array_fill_keys(range(0, 15), []);
    $excluded = array_fill_keys(range(0, 15), 0);
    $seen = [];
    foreach ($rows as $row) {
      $resolution = filter_var($row['h3_resolution'] ?? NULL, FILTER_VALIDATE_INT);
      $index = $row['h3_index'] ?? NULL;
      if (!is_string($index) || $resolution === FALSE || $resolution < 0 || $resolution > 15) {
        throw new \InvalidArgumentException('Stored H3 inventory requires index strings and resolutions 0-15.');
      }
      $normalized = strtolower(trim($index));
      $key = $resolution . ':' . $normalized;
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      if (!preg_match('/^[0-9a-f]{1,16}$/D', $normalized)) {
        $excluded[$resolution]++;
        continue;
      }
      $cell = self::parseCanonicalH3Index($normalized);
      if ($ffi->isValidCell($cell[0]) !== 1 || $ffi->getResolution($cell[0]) !== $resolution) {
        $excluded[$resolution]++;
        continue;
      }
      $stored[$resolution][$normalized] = TRUE;
    }
    $represented = $stored;
    $inventory = [];
    for ($resolution = 15; $resolution >= 0; $resolution--) {
      if ($resolution < 15) {
        foreach (array_keys($represented[$resolution + 1]) as $child) {
          $represented[$resolution][self::h3CellParent($child, $resolution)] = TRUE;
        }
      }
      $total = $ffi->new('long long[1]');
      $error = (int) $ffi->getNumCells($resolution, $total);
      if ($error !== 0 || (int) $total[0] <= 0) {
        throw new \RuntimeException("libh3 getNumCells failed at resolution $resolution (error $error).");
      }
      $inventory[$resolution] = [
        'resolution' => $resolution,
        'globe_cell_count' => (int) $total[0],
        'database_cell_count' => count($stored[$resolution]),
        'represented_cell_count' => count($represented[$resolution]),
        'excluded_index_count' => $excluded[$resolution],
        'coverage_percent' => count($represented[$resolution]) / (int) $total[0] * 100,
      ];
    }
    ksort($inventory, SORT_NUMERIC);
    return $inventory;
  }

  /**
   * Return H3 hierarchy lineage, not geometric point containment.
   */
  public static function h3CellParent(string $h3_index, int $parent_resolution): string {
    $resolution = self::h3CellResolution($h3_index);
    if ($parent_resolution < 0 || $parent_resolution > $resolution) {
      throw new \InvalidArgumentException(sprintf('H3 parent resolution %d is invalid for resolution %d.', $parent_resolution, $resolution));
    }
    $ffi = self::getH3Ffi();
    $cell = self::parseCanonicalH3Index($h3_index);
    $parent = $ffi->new('H3Index[1]');
    $error = (int) $ffi->cellToParent($cell[0], $parent_resolution, $parent);
    if ($error !== 0 || $ffi->isValidCell($parent[0]) !== 1 || $ffi->getResolution($parent[0]) !== $parent_resolution) {
      throw new \RuntimeException(sprintf('libh3 cellToParent failed for cell %s at resolution %d (error %d).', $h3_index, $parent_resolution, $error));
    }
    $raw = \FFI::string($ffi->cast('char *', \FFI::addr($parent[0])), 8);
    return ltrim(bin2hex(strrev($raw)), '0');
  }

  /**
   * Enumerate the tactical cells in the district containing an anchor cell.
   *
   * @return list<string>
   *   Resolution 14 descendants of the anchor's resolution 10 parent.
   */
  public static function districtTacticalCells(string $anchor_index): array {
    if (self::h3CellResolution($anchor_index) !== self::TACTICAL_RESOLUTION) {
      throw new \InvalidArgumentException('A district anchor must be an H3 resolution 14 cell.');
    }
    $parent_index = self::h3CellParent($anchor_index, self::DISTRICT_RESOLUTION);
    $ffi = self::getH3Ffi();
    $parent = self::parseCanonicalH3Index($parent_index);
    $size = $ffi->new('long long[1]');
    $error = (int) $ffi->cellToChildrenSize($parent[0], self::TACTICAL_RESOLUTION, $size);
    $expected = $ffi->isPentagon($parent[0]) === 1 ? 2001 : 2401;
    if ($error !== 0 || (int) $size[0] !== $expected) {
      throw new \RuntimeException(sprintf('H3 district child count failed for %s (error %d, count %d).', $parent_index, $error, $size[0]));
    }
    $children = $ffi->new('H3Index[' . $expected . ']');
    $error = (int) $ffi->cellToChildren($parent[0], self::TACTICAL_RESOLUTION, $children);
    if ($error !== 0) {
      throw new \RuntimeException(sprintf('H3 district child enumeration failed for %s (error %d).', $parent_index, $error));
    }
    $result = [];
    for ($i = 0; $i < $expected; $i++) {
      $raw = \FFI::string($ffi->cast('char *', \FFI::addr($children[$i])), 8);
      $index = ltrim(bin2hex(strrev($raw)), '0');
      if ($ffi->isValidCell($children[$i]) !== 1
        || $ffi->getResolution($children[$i]) !== self::TACTICAL_RESOLUTION
        || isset($result[$index])
        || self::h3CellParent($index, self::DISTRICT_RESOLUTION) !== $parent_index) {
        throw new \RuntimeException(sprintf('H3 returned an invalid district child for %s.', $parent_index));
      }
      $result[$index] = TRUE;
    }
    if (!isset($result[strtolower(ltrim(trim($anchor_index), '0'))])) {
      throw new \RuntimeException(sprintf('H3 district %s does not contain its anchor.', $parent_index));
    }
    return array_keys($result);
  }

  /**
   * Return a deterministic resolution 14 cell inside a resolution 10 district.
   */
  public static function districtRepresentativeCell(string $district_r10): string {
    if (self::h3CellResolution($district_r10) !== self::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('A representative cell requires an H3 resolution 10 district.');
    }
    $canonical = strtolower(ltrim(trim($district_r10), '0'));
    $center = self::h3CellCenterIndex($canonical, self::TACTICAL_RESOLUTION);
    if (self::h3CellParent($center, self::DISTRICT_RESOLUTION) === $canonical) {
      return $center;
    }
    $ffi = self::getH3Ffi();
    $parent = self::parseCanonicalH3Index($canonical);
    $size = $ffi->new('long long[1]');
    $error = (int) $ffi->cellToChildrenSize($parent[0], self::TACTICAL_RESOLUTION, $size);
    $count = (int) $size[0];
    if ($error !== 0 || $count <= 0) {
      throw new \RuntimeException(sprintf('H3 representative child count failed for %s (error %d).', $canonical, $error));
    }
    $children = $ffi->new('H3Index[' . $count . ']');
    $error = (int) $ffi->cellToChildren($parent[0], self::TACTICAL_RESOLUTION, $children);
    if ($error !== 0) {
      throw new \RuntimeException(sprintf('H3 representative child enumeration failed for %s (error %d).', $canonical, $error));
    }
    for ($i = 0; $i < $count; $i++) {
      if ($ffi->isValidCell($children[$i]) !== 1 || $ffi->getResolution($children[$i]) !== self::TACTICAL_RESOLUTION) {
        continue;
      }
      $raw = \FFI::string($ffi->cast('char *', \FFI::addr($children[$i])), 8);
      $index = ltrim(bin2hex(strrev($raw)), '0');
      if (self::h3CellParent($index, self::DISTRICT_RESOLUTION) === $canonical) {
        return $index;
      }
    }
    throw new \RuntimeException(sprintf('H3 district %s has no resolution 14 representative cell.', $canonical));
  }

  /**
   * Compare local R14 footprints using corresponding native child positions.
   *
   * This is a geometry check only, not a content or publication validation.
   */
  public static function districtRelocationGeometry(string $source_anchor, string $target_district): array {
    if (self::h3CellResolution($source_anchor) !== self::TACTICAL_RESOLUTION
      || self::h3CellResolution($target_district) !== self::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('district_relocation_resolution_invalid');
    }
    $target_district = strtolower(ltrim(trim($target_district), '0'));
    $source_cells = self::districtTacticalCells($source_anchor);
    $target_center = self::h3CellCenterIndex($target_district, self::TACTICAL_RESOLUTION);
    if (self::h3CellParent($target_center, self::DISTRICT_RESOLUTION) !== $target_district) {
      throw new \RuntimeException('district_relocation_target_center_parent_mismatch');
    }
    $target_cells = self::districtTacticalCells($target_center);
    $result = [
      'source_count' => count($source_cells),
      'target_count' => count($target_cells),
      'target_anchor' => NULL,
      'target_origin' => NULL,
      'same_offsets' => FALSE,
      'source_only' => NULL,
      'target_only' => NULL,
    ];
    if (count($source_cells) !== count($target_cells)) {
      return $result;
    }
    $ffi = self::getH3Ffi();
    $source = self::parseCanonicalH3Index($source_anchor);
    $target = self::parseCanonicalH3Index($target_district);
    $position = $ffi->new('long long[1]');
    $candidate = $ffi->new('H3Index[1]');
    $position_error = (int) $ffi->cellToChildPos($source[0], self::DISTRICT_RESOLUTION, $position);
    if ($position_error !== 0) {
      throw new \RuntimeException(sprintf('H3 district relocation child position failed (error %d).', $position_error));
    }
    $candidate_error = (int) $ffi->childPosToCell($position[0], $target[0], self::TACTICAL_RESOLUTION, $candidate);
    if ($candidate_error !== 0 || $ffi->isValidCell($candidate[0]) !== 1) {
      throw new \RuntimeException(sprintf('H3 district relocation child lookup failed (error %d).', $candidate_error));
    }
    $raw = \FFI::string($ffi->cast('char *', \FFI::addr($candidate[0])), 8);
    $target_anchor = ltrim(bin2hex(strrev($raw)), '0');
    if (self::h3CellParent($target_anchor, self::DISTRICT_RESOLUTION) !== $target_district) {
      throw new \RuntimeException('district_relocation_target_parent_mismatch');
    }
    $offsets = static function (string $anchor, array $cells): array {
      $result = [];
      foreach ($cells as $cell) {
        $offset = self::h3CellOffset($anchor, $cell);
        $key = $offset['q'] . ':' . $offset['r'];
        if (isset($result[$key])) {
          throw new \RuntimeException('district_relocation_duplicate_offset');
        }
        $result[$key] = TRUE;
      }
      return $result;
    };
    $source_offsets = $offsets($source_anchor, $source_cells);
    $target_offsets = $offsets($target_anchor, $target_cells);
    $source_only = count(array_diff_key($source_offsets, $target_offsets));
    $target_only = count(array_diff_key($target_offsets, $source_offsets));
    $target_origin = self::h3CellCenter($target_anchor);
    if (self::latLngToH3Index($target_origin['latitude'], $target_origin['longitude'], self::TACTICAL_RESOLUTION) !== $target_anchor) {
      throw new \RuntimeException('district_relocation_target_anchor_round_trip_failed');
    }
    $result['target_anchor'] = $target_anchor;
    $result['target_origin'] = $target_origin;
    $result['same_offsets'] = $source_only === 0 && $target_only === 0;
    $result['source_only'] = $source_only;
    $result['target_only'] = $target_only;
    return $result;
  }

  /**
   * Return the native center of an H3 cell in degrees.
   *
   * @return array{latitude: float, longitude: float}
   *   Cell center suitable for direct point indexing at another resolution.
   */
  public static function h3CellCenter(string $h3_index): array {
    self::h3CellResolution($h3_index);
    $ffi = self::getH3Ffi();
    $cell = self::parseCanonicalH3Index($h3_index);
    $center = $ffi->new('LatLng');
    $error = (int) $ffi->cellToLatLng($cell[0], \FFI::addr($center));
    if ($error !== 0 || !is_finite($center->lat) || !is_finite($center->lng)
      || abs($center->lat) > M_PI / 2 || abs($center->lng) > M_PI) {
      throw new \RuntimeException(sprintf('libh3 cellToLatLng failed for cell %s (error %d).', $h3_index, $error));
    }
    return [
      'latitude' => rad2deg($center->lat),
      'longitude' => rad2deg($center->lng),
    ];
  }

  /**
   * Index a cell's center directly, rather than using hierarchical lineage.
   */
  public static function h3CellCenterIndex(string $h3_index, int $resolution): string {
    $center = self::h3CellCenter($h3_index);
    return self::latLngToH3Index($center['latitude'], $center['longitude'], $resolution);
  }

  /**
   * Resolve a temporary axial offset to an actual H3 cell.
   *
   * H3 local coordinates are not persistent identifiers and may not be
   * available across pentagon distortions or distant cells.
   */
  public static function h3CellAtOffset(string $origin_index, int $q, int $r): string {
    $resolution = self::h3CellResolution($origin_index);
    if ($q < -2147483648 || $q > 2147483647 || $r < -2147483648 || $r > 2147483647) {
      throw new \OutOfRangeException('H3 local axial offset exceeds native coordinate range.');
    }
    $ffi = self::getH3Ffi();
    $origin = self::parseCanonicalH3Index($origin_index);
    $base = $ffi->new('CoordIJ');
    $error = (int) $ffi->cellToLocalIj($origin[0], $origin[0], 0, \FFI::addr($base));
    if ($error !== 0) {
      throw new \RuntimeException(sprintf('libh3 cellToLocalIj failed for origin %s (error %d).', $origin_index, $error));
    }
    $i = (int) $base->i + $q;
    $j = (int) $base->j - $r;
    if ($i < -2147483648 || $i > 2147483647 || $j < -2147483648 || $j > 2147483647) {
      throw new \OutOfRangeException('H3 local IJ coordinate exceeds native coordinate range.');
    }
    $ij = $ffi->new('CoordIJ');
    $ij->i = $i;
    $ij->j = $j;
    $cell = $ffi->new('H3Index[1]');
    $error = (int) $ffi->localIjToCell($origin[0], \FFI::addr($ij), 0, $cell);
    if ($error !== 0 || $ffi->isValidCell($cell[0]) !== 1 || $ffi->getResolution($cell[0]) !== $resolution) {
      throw new \RuntimeException(sprintf('libh3 localIjToCell failed for origin %s offset (%d, %d) (error %d).', $origin_index, $q, $r, $error));
    }
    $round_trip = $ffi->new('CoordIJ');
    $error = (int) $ffi->cellToLocalIj($origin[0], $cell[0], 0, \FFI::addr($round_trip));
    if ($error !== 0 || $round_trip->i !== $i || $round_trip->j !== $j) {
      throw new \RuntimeException(sprintf('H3 local IJ mapping is not reversible for origin %s offset (%d, %d) (error %d).', $origin_index, $q, $r, $error));
    }
    $raw = \FFI::string($ffi->cast('char *', \FFI::addr($cell[0])), 8);
    return ltrim(bin2hex(strrev($raw)), '0');
  }

  /**
   * Return a temporary axial offset for a cell in an origin's local IJ frame.
   *
   * @return array{q: int, r: int}
   *   Offset from the origin, not a persistent map-cell identity.
   */
  public static function h3CellOffset(string $origin_index, string $cell_index): array {
    $resolution = self::h3CellResolution($origin_index);
    if (self::h3CellResolution($cell_index) !== $resolution) {
      throw new \InvalidArgumentException('H3 local IJ cells must have the same resolution.');
    }
    $ffi = self::getH3Ffi();
    $origin = self::parseCanonicalH3Index($origin_index);
    $cell = self::parseCanonicalH3Index($cell_index);
    $base = $ffi->new('CoordIJ');
    $ij = $ffi->new('CoordIJ');
    $base_error = (int) $ffi->cellToLocalIj($origin[0], $origin[0], 0, \FFI::addr($base));
    $error = (int) $ffi->cellToLocalIj($origin[0], $cell[0], 0, \FFI::addr($ij));
    if ($base_error !== 0 || $error !== 0) {
      throw new \RuntimeException(sprintf('libh3 cellToLocalIj failed for origin %s and cell %s (errors %d, %d).', $origin_index, $cell_index, $base_error, $error));
    }
    $offset = ['q' => (int) $ij->i - (int) $base->i, 'r' => (int) $base->j - (int) $ij->j];
    if (self::h3CellAtOffset($origin_index, $offset['q'], $offset['r']) !== strtolower(ltrim(trim($cell_index), '0'))) {
      throw new \RuntimeException(sprintf('H3 local IJ mapping is not reversible for origin %s and cell %s.', $origin_index, $cell_index));
    }
    return $offset;
  }

  /**
   * Return the actual native cell boundary without rounding or reprojection.
   *
   * @return list<array{latitude_radians: float, longitude_radians: float}>
   *   Native H3 boundary vertices in radians, in native order.
   */
  public static function h3CellBoundary(string $h3_index): array {
    self::h3CellResolution($h3_index);
    $ffi = self::getH3Ffi();
    $cell = self::parseCanonicalH3Index($h3_index);
    $boundary = $ffi->new('CellBoundary');
    $error = (int) $ffi->cellToBoundary($cell[0], \FFI::addr($boundary));
    if ($error !== 0 || $boundary->numVerts < 5 || $boundary->numVerts > 10) {
      throw new \RuntimeException(sprintf('libh3 cellToBoundary failed for cell %s (error %d, vertices %d).', $h3_index, $error, $boundary->numVerts));
    }
    $vertices = [];
    for ($i = 0; $i < $boundary->numVerts; $i++) {
      $lat = (float) $boundary->verts[$i]->lat;
      $lng = (float) $boundary->verts[$i]->lng;
      if (!is_finite($lat) || !is_finite($lng) || abs($lat) > M_PI / 2 || abs($lng) > M_PI) {
        throw new \RuntimeException(sprintf('libh3 returned an invalid boundary vertex for cell %s.', $h3_index));
      }
      $vertices[] = ['latitude_radians' => $lat, 'longitude_radians' => $lng];
    }
    return $vertices;
  }

  /**
   * Return a bounded native H3 disk, with its origin first.
   *
   * @return list<string>
   *   Canonical H3 cell indexes at the origin's resolution.
   */
  public static function h3GridDisk(string $h3_index, int $radius): array {
    if ($radius < 0 || $radius > 16) {
      throw new \InvalidArgumentException(sprintf('H3 grid disk radius %d is out of range (expected 0-16).', $radius));
    }
    $ffi = self::getH3Ffi();
    $origin = self::parseCanonicalH3Index($h3_index);
    if ($ffi->isValidCell($origin[0]) !== 1) {
      throw new \InvalidArgumentException(sprintf('Expected a valid H3 cell, got "%s".', $h3_index));
    }
    $resolution = $ffi->getResolution($origin[0]);
    $size_out = $ffi->new('long long[1]');
    $error = (int) $ffi->maxGridDiskSize($radius, $size_out);
    if ($error !== 0) {
      throw new \RuntimeException(sprintf('libh3 maxGridDiskSize failed with error code %d for radius %d.', $error, $radius));
    }
    $size = (int) $size_out[0];
    if ($size < 1 || $size > 1024) {
      throw new \RuntimeException(sprintf('libh3 returned an unsupported grid disk size %d for radius %d.', $size, $radius));
    }

    $cells = $ffi->new('H3Index[' . $size . ']');
    $error = (int) $ffi->gridDisk($origin[0], $radius, $cells);
    if ($error !== 0) {
      throw new \RuntimeException(sprintf('libh3 gridDisk failed with error code %d for cell %s and radius %d.', $error, $h3_index, $radius));
    }

    $result = [];
    for ($i = 0; $i < $size; $i++) {
      $raw = \FFI::string($ffi->cast('char *', \FFI::addr($cells[$i])), 8);
      $cell = ltrim(bin2hex(strrev($raw)), '0');
      if ($cell === '') {
        continue;
      }
      if ($ffi->isValidCell($cells[$i]) !== 1 || $ffi->getResolution($cells[$i]) !== $resolution || isset($result[$cell])) {
        throw new \RuntimeException(sprintf('libh3 returned an invalid or duplicate cell for origin %s and radius %d.', $h3_index, $radius));
      }
      $result[$cell] = TRUE;
    }
    $current = ltrim(strtolower(trim($h3_index)), '0');
    if (!isset($result[$current])) {
      throw new \RuntimeException(sprintf('libh3 grid disk omitted its origin %s.', $h3_index));
    }
    unset($result[$current]);
    $neighbors = array_keys($result);
    sort($neighbors, SORT_STRING);
    return [$current, ...$neighbors];
  }

  /**
   * Return the r11 chunk and its actual adjacent chunks, current chunk first.
   *
   * @return list<string>
   *   Canonical H3 cells; pentagons have five neighbors rather than six.
   */
  public static function r11ChunkAndNeighbors(string $h3_index): array {
    $ffi = self::getH3Ffi();
    $origin = self::parseCanonicalH3Index($h3_index);
    if ($ffi->isValidCell($origin[0]) !== 1 || $ffi->getResolution($origin[0]) !== 11) {
      throw new \InvalidArgumentException(sprintf('Expected a valid r11 H3 chunk, got "%s".', $h3_index));
    }
    $cells = self::h3GridDisk($h3_index, 1);
    $expected_count = $ffi->isPentagon($origin[0]) === 1 ? 6 : 7;
    if (count($cells) !== $expected_count) {
      throw new \RuntimeException(sprintf('libh3 returned an incomplete neighborhood for r11 chunk %s.', $h3_index));
    }
    return $cells;
  }

  /**
   * Resolve a published level coordinate to a native r14 cell and its center.
   *
   * @return array{latitude: float, longitude: float, h3_index: string}
   *   The level-space center and its H3 index.
   */
  public static function projectDungeonLevelCell(string $dungeon_id, int $q, int $r, string $kind = 'dungeon', ?array $district_origin = NULL): array {
    if ($dungeon_id === '' || !in_array($kind, ['dungeon', 'district'], TRUE)) {
      throw new \InvalidArgumentException('Native H3 level projection requires a dungeon id and supported kind.');
    }
    if ($district_origin !== NULL && ($kind !== 'district'
      || !isset($district_origin['latitude'], $district_origin['longitude'])
      || (!is_int($district_origin['latitude']) && !is_float($district_origin['latitude']))
      || (!is_int($district_origin['longitude']) && !is_float($district_origin['longitude'])))) {
      throw new \InvalidArgumentException('Native H3 district origin requires numeric latitude and longitude.');
    }
    $origin_point = $kind === 'district'
      ? ($district_origin ?? ['latitude' => 0.0, 'longitude' => 0.0])
      : self::dungeonOrigin($dungeon_id);
    $origin = self::latLngToH3Index($origin_point['latitude'], $origin_point['longitude'], 14);
    $index = self::h3CellAtOffset($origin, $q, $r);
    $point = self::h3CellCenter($index);
    return [
      'latitude' => $point['latitude'],
      'longitude' => $point['longitude'],
      'h3_index' => $index,
    ];
  }

  /**
   * Read the optional geographic origin of a district aggregate.
   */
  public static function districtOrigin(array $aggregate): ?array {
    $metadata = $aggregate['metadata'] ?? [];
    if (!is_array($metadata)) {
      throw new \InvalidArgumentException('Native H3 district metadata must be an object.');
    }
    if (!array_key_exists('h3_origin', $metadata)) {
      return NULL;
    }
    $origin = $metadata['h3_origin'];
    if (($aggregate['kind'] ?? 'dungeon') !== 'district' || !is_array($origin)
      || !isset($origin['latitude'], $origin['longitude'])
      || (!is_int($origin['latitude']) && !is_float($origin['latitude']))
      || (!is_int($origin['longitude']) && !is_float($origin['longitude']))
      || !is_finite((float) $origin['latitude']) || abs($origin['latitude']) > 90
      || !is_finite((float) $origin['longitude']) || abs($origin['longitude']) > 180) {
      throw new \InvalidArgumentException('Native H3 district origin must contain valid latitude and longitude.');
    }
    return ['latitude' => $origin['latitude'], 'longitude' => $origin['longitude']];
  }

  /**
   * Choose the existing deterministic address origin for a dungeon.
   *
   * @return array{latitude: float, longitude: float}
   *   Origin coordinates.
   */
  private static function dungeonOrigin(string $dungeon_id): array {
    $hash = sprintf('%u', crc32($dungeon_id));
    return [
      'latitude' => ((int) $hash % 1000) / 1000000.0,
      'longitude' => (intdiv((int) $hash, 1000) % 1000) / 1000000.0,
    ];
  }

  /**
   * Parse one canonical H3 index string into native libh3 H3Index.
   */
  private static function parseCanonicalH3Index(string $h3_index): \FFI\CData {
    $normalized = strtolower(trim($h3_index));
    if ($normalized === '' || !preg_match('/^[0-9a-f]{1,16}$/', $normalized)) {
      throw new \RuntimeException(sprintf('Invalid canonical H3 index string: %s', $h3_index));
    }

    $normalized = str_pad($normalized, 16, '0', STR_PAD_LEFT);
    $raw_big_endian = hex2bin($normalized);
    if ($raw_big_endian === FALSE || strlen($raw_big_endian) !== 8) {
      throw new \RuntimeException(sprintf('Failed to decode canonical H3 index string: %s', $h3_index));
    }

    $raw_little_endian = strrev($raw_big_endian);
    $ffi = self::getH3Ffi();
    $native = $ffi->new('H3Index[1]');
    \FFI::memcpy(\FFI::addr($native[0]), $raw_little_endian, 8);

    return $native;
  }

}
