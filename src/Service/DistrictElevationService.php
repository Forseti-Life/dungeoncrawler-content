<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationProviderInterface;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Psr\Log\LoggerInterface;

/**
 * Resolves and caches terrain elevation for canonical R14 district cells.
 */
final class DistrictElevationService {

  private ElevationCacheRepository $cache;

  private LoggerInterface $logger;

  public function __construct(
    Connection $database,
    private readonly ElevationProviderInterface $elevationProvider,
    LoggerChannelFactoryInterface $logger_factory,
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
    ?ElevationCacheRepository $cache = NULL,
  ) {
    $this->cache = $cache ?? new ElevationCacheRepository($database);
    $this->logger = $logger_factory->get('dungeoncrawler_content');
  }

  /**
   * Fill district metadata with the R14 elevation profile before generation.
   *
   * Elevations from the DEM are stored as absolute meters and as a 5-ft
   * relative profile centered on the district median in
   * district_elevation_profile.r14_elevations. Relative values are clamped to
   * the district movement model range -20..20 ft. Authored
   * district_hex_overrides are left untouched.
   *
   * @return array<string,mixed>
   *   Elevation profile metadata.
   */
  public function fillDistrictElevation(array &$dungeon): array {
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    if ($origin === NULL) {
      throw new \RuntimeException('district_elevation_origin_missing');
    }
    $anchor = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $cells = H3SpatialHelper::districtTacticalCells($anchor);
    if ($cells === []) {
      throw new \RuntimeException('district_elevation_r14_cells_empty');
    }

    $absolute = $this->resolveElevations($cells);
    $meters = array_values(array_filter($absolute, 'is_numeric'));
    if ($meters === []) {
      throw new \RuntimeException('district_elevation_provider_no_values');
    }
    sort($meters, SORT_NUMERIC);
    $baseline_meters = $this->median($meters);
    $baseline_ft = $baseline_meters * 3.280839895;
    $r14_elevations = [];

    foreach ($cells as $h3_index) {
      $meter_value = $absolute[$h3_index] ?? NULL;
      if (!is_numeric($meter_value)) {
        throw new \RuntimeException('district_elevation_missing_r14:' . $h3_index);
      }
      $delta_ft = ((float) $meter_value - $baseline_meters) * 3.280839895;
      $relative_ft = $this->relativeElevationFt($delta_ft);
      $offset = H3SpatialHelper::h3CellOffset($anchor, $h3_index);
      $key = (int) $offset['q'] . ':' . (int) $offset['r'];
      $r14_elevations[$key] = $relative_ft;
    }

    $dataset = $this->elevationProvider->datasetForPoint((float) $origin['latitude'], (float) $origin['longitude']);
    $profile = [
      'schema_version' => 'district-elevation-profile-v1',
      'units' => 'meters_and_feet',
      'source' => $this->elevationProvider->source(),
      'dataset' => $dataset,
      'resolution_meters' => $this->elevationProvider->resolutionMeters($dataset),
      'baseline_meters' => round($baseline_meters, 3),
      'baseline_ft' => (int) round($baseline_ft),
      'hex_count' => count($cells),
      'r14_count' => count($cells),
      'r10_origin' => H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION),
      'generated_at' => gmdate(DATE_RFC3339),
      'r14_elevations' => $r14_elevations,
    ];

    $metadata = is_array($dungeon['metadata'] ?? NULL) ? $dungeon['metadata'] : [];
    $metadata['district_elevation_profile'] = $profile;
    $dungeon['metadata'] = $metadata;
    return $profile;
  }

  /**
   * Resolve elevations by H3 R14 index, using persistent cache first.
   *
   * @param list<string> $h3_indexes
   *
   * @return array<string,float>
   */
  public function resolveElevations(array $h3_indexes): array {
    $h3_indexes = array_values(array_unique(array_filter(
      array_map(static fn(mixed $value): string => strtolower(trim((string) $value)), $h3_indexes),
      static fn(string $value): bool => $value !== '',
    )));
    $result = [];
    $missing = [];

    foreach ($h3_indexes as $h3_index) {
      if (H3SpatialHelper::h3CellResolution($h3_index) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
        throw new \InvalidArgumentException('district_elevation_requires_r14');
      }
      $entry = $this->cache->read($h3_index);
      if ($this->cache->classify($entry) === ElevationCacheRepository::STATE_FRESH) {
        $result[$h3_index] = $entry['elevation_meters'];
      }
      else {
        $missing[] = $h3_index;
      }
    }

    if ($missing === []) {
      return $result;
    }

    $first_h3_index = $missing[0];
    $first_point = H3SpatialHelper::h3CellCenter($first_h3_index);
    $dataset = $this->elevationProvider->datasetForPoint(
      (float) $first_point['latitude'],
      (float) $first_point['longitude'],
    );
    $batches = array_chunk($missing, 100);
    foreach ($batches as $batch) {
      $points = $this->elevationProvider->fetchElevations($batch, $dataset);
      foreach ($batch as $h3_index) {
        $point = $points[$h3_index] ?? NULL;
        if (!$point instanceof ElevationPointResult) {
          throw new \RuntimeException('district_elevation_provider_missing_value:' . $h3_index);
        }
        $this->cache->store($point);
        $result[$h3_index] = $point->elevationMeters;
      }
    }
    return $result;
  }

  private function median(array $values): float {
    sort($values, SORT_NUMERIC);
    $count = count($values);
    if ($count === 0) {
      throw new \RuntimeException('district_elevation_median_empty');
    }
    $middle = intdiv($count, 2);
    return $count % 2 === 0
      ? ((float) $values[$middle - 1] + (float) $values[$middle]) / 2.0
      : (float) $values[$middle];
  }

  private function relativeElevationFt(float $delta_ft): int {
    $normalized = DistrictTransitionRules::normalizeElevationFt($delta_ft);
    if ($normalized === NULL) {
      throw new \RuntimeException('district_elevation_normalization_failed');
    }
    return $normalized;
  }
}
