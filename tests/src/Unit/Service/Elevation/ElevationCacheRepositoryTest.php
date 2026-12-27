<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Elevation;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationProviderInterface;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * @group dungeoncrawler_content
 */
class ElevationCacheRepositoryTest extends UnitTestCase {

  private function database(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    return $database;
  }

  private function cell(): string {
    return H3SpatialHelper::latLngToH3Index(39.95, -75.16, H3SpatialHelper::TACTICAL_RESOLUTION);
  }

  public function testRepositoryClassifiesMissFreshStaleAndStoresFullSample(): void {
    $database = $this->database();
    $repository = new ElevationCacheRepository($database, 100);
    $cell = $this->cell();

    $this->assertNull($repository->read($cell));
    $this->assertSame(ElevationCacheRepository::STATE_MISS, $repository->classify(NULL));

    $repository->store(new ElevationPointResult($cell, 42.25, 'opentopodata', 'ned10m', 10.0, 'NAVD88'), 1000);
    $entry = $repository->read($cell);
    $this->assertNotNull($entry);
    $this->assertSame(42.25, $entry['elevation_meters']);
    $this->assertSame('ned10m', $entry['dataset']);
    $this->assertSame(10.0, $entry['resolution_meters']);
    $this->assertSame('NAVD88', $entry['vertical_datum']);
    $this->assertSame(1000, $entry['fetched_at']);

    $this->assertSame(ElevationCacheRepository::STATE_FRESH, $repository->classify($entry, 1100));
    $this->assertSame(ElevationCacheRepository::STATE_STALE, $repository->classify($entry, 1101));

    $repository->store(new ElevationPointResult($cell, 1.0, 'opentopodata', 'mapzen', 30.0), 1000);
    $defaulted = $repository->read($cell);
    $this->assertSame('provider-native', $defaulted['vertical_datum']);
    $this->assertSame(ElevationCacheRepository::STATE_FRESH, $repository->classify([
      'h3_index_r14' => $cell,
      'elevation_meters' => 1.0,
      'dataset' => 'mapzen',
      'resolution_meters' => 30.0,
      'vertical_datum' => 'provider-native',
      'fetched_at' => 0,
    ], 999999));

    $r13 = H3SpatialHelper::h3CellParent($cell, 13);
    foreach ([fn() => $repository->read($r13), fn() => $repository->store(new ElevationPointResult($r13, 1.0, 'opentopodata', 'ned10m', 10.0))] as $call) {
      try {
        $call();
        $this->fail('Expected non-R14 rejection.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('district_elevation_requires_r14', $exception->getMessage());
      }
    }
  }

  public function testServiceServesFreshCacheAndRefetchesStaleAndMissingCells(): void {
    $database = $this->database();
    $repository = new ElevationCacheRepository($database, 100);
    $fresh = $this->cell();
    $stale = H3SpatialHelper::h3CellAtOffset($fresh, 1, 0);
    $missing = H3SpatialHelper::h3CellAtOffset($fresh, 2, 0);
    $this->assertCount(3, array_unique([$fresh, $stale, $missing]));

    $now = time();
    $repository->store(new ElevationPointResult($fresh, 11.0, 'opentopodata', 'ned10m', 10.0, 'NAVD88'), $now);
    $repository->store(new ElevationPointResult($stale, 22.0, 'opentopodata', 'mapzen', 30.0, 'provider-native'), $now - 101);

    $provider = new class implements ElevationProviderInterface {

      public array $fetched = [];

      public int $dataset_calls = 0;

      public function source(): string {
        return 'opentopodata';
      }

      public function datasetForPoint(float $latitude, float $longitude): string {
        $this->dataset_calls++;
        return 'ned10m';
      }

      public function resolutionMeters(string $dataset): float {
        return 10.0;
      }

      public function fetchElevations(array $h3_indexes, string $dataset): array {
        foreach ($h3_indexes as $h3_index) {
          $this->fetched[] = $h3_index;
        }
        $results = [];
        foreach ($h3_indexes as $h3_index) {
          $results[$h3_index] = new ElevationPointResult($h3_index, 33.0, 'opentopodata', $dataset, 10.0, 'provider-native');
        }
        return $results;
      }

    };
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = new DistrictElevationService($database, $provider, $loggerFactory, NULL, $repository);

    $resolved = $service->resolveElevations([$fresh, $stale, $missing]);
    $this->assertSame([$fresh => 11.0, $stale => 33.0, $missing => 33.0], $resolved);
    $this->assertSame([$stale, $missing], $provider->fetched);
    $this->assertSame(1, $provider->dataset_calls);

    $refreshed = $repository->read($stale);
    $this->assertSame(33.0, $refreshed['elevation_meters']);
    $this->assertSame('ned10m', $refreshed['dataset']);
    $this->assertSame(10.0, $refreshed['resolution_meters']);
    $this->assertSame('provider-native', $refreshed['vertical_datum']);
    $this->assertSame(ElevationCacheRepository::STATE_FRESH, $repository->classify($refreshed));

    $this->assertSame([$fresh => 11.0, $stale => 33.0, $missing => 33.0], $service->resolveElevations([$fresh, $stale, $missing]));
    $this->assertSame([$stale, $missing], $provider->fetched);
    $this->assertSame(1, $provider->dataset_calls);
  }

}
