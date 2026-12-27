<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationProviderInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\OpenTopoDataElevationProvider;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;

/**
 * @group dungeoncrawler_content
 */
class DistrictElevationServiceTest extends UnitTestCase {

  private function loggerFactory(): LoggerChannelFactoryInterface {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return $loggerFactory;
  }

  private function service(Connection $database, ?ElevationProviderInterface $provider = NULL): DistrictElevationService {
    return new DistrictElevationService(
      $database,
      $provider ?? $this->createMock(ElevationProviderInterface::class),
      $this->loggerFactory(),
    );
  }

  public function testOpenTopoDataProviderSelectsDatasetsAndResolution(): void {
    $provider = new OpenTopoDataElevationProvider($this->createMock(ClientInterface::class));

    $this->assertSame('opentopodata', $provider->source());
    $this->assertSame('ned10m', $provider->datasetForPoint(39.95, -75.16));
    $this->assertSame('eudem25m', $provider->datasetForPoint(48.0, 10.0));
    $this->assertSame('mapzen', $provider->datasetForPoint(-33.8, 151.2));
    $this->assertSame(10.0, $provider->resolutionMeters('ned10m'));
    $this->assertSame(25.0, $provider->resolutionMeters('eudem25m'));
    $this->assertSame(30.0, $provider->resolutionMeters('mapzen'));
    $this->assertSame(30.0, $provider->resolutionMeters('unknown'));
  }

  public function testRelativeElevationClamping(): void {
    $service = $this->service($this->createMock(Connection::class));

    $relative = new \ReflectionMethod($service, 'relativeElevationFt');
    $this->assertSame(-20, $relative->invoke($service, -100.0));
    $this->assertSame(-10, $relative->invoke($service, -12.0));
    $this->assertSame(0, $relative->invoke($service, 2.0));
    $this->assertSame(20, $relative->invoke($service, 100.0));
  }

  public function testMedianIsStable(): void {
    $service = $this->service($this->createMock(Connection::class));
    $median = new \ReflectionMethod($service, 'median');
    $this->assertSame(20.0, $median->invoke($service, [10.0, 30.0, 20.0]));
    $this->assertSame(25.0, $median->invoke($service, [10.0, 20.0, 30.0, 40.0]));
  }

  public function testOpenTopoDataProviderNormalizesResponse(): void {
    $cell = H3SpatialHelper::latLngToH3Index(39.95, -75.16, H3SpatialHelper::TACTICAL_RESOLUTION);
    $center = H3SpatialHelper::h3CellCenter($cell);
    $requestOptions = NULL;
    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())
      ->method('request')
      ->with(
        'GET',
        'https://api.opentopodata.org/v1/ned10m',
        $this->callback(function (array $options) use (&$requestOptions): bool {
          $requestOptions = $options;
          return TRUE;
        }),
      )
      ->willReturn(new Response(200, [], json_encode([
        'results' => [['elevation' => 123.456]],
      ], JSON_THROW_ON_ERROR)));

    $provider = new OpenTopoDataElevationProvider($http);
    $results = $provider->fetchElevations([$cell], 'ned10m');

    $this->assertNotNull($requestOptions);
    $this->assertSame(sprintf('%.8f,%.8f', $center['latitude'], $center['longitude']), $requestOptions['query']['locations']);
    $this->assertSame('cubic', $requestOptions['query']['interpolation']);
    $this->assertSame(30, $requestOptions['timeout']);
    $this->assertSame(10, $requestOptions['connect_timeout']);
    $this->assertArrayHasKey($cell, $results);
    $result = $results[$cell];
    $this->assertInstanceOf(ElevationPointResult::class, $result);
    $this->assertSame($cell, $result->h3Index);
    $this->assertSame(123.456, $result->elevationMeters);
    $this->assertSame('opentopodata', $result->source);
    $this->assertSame('ned10m', $result->dataset);
    $this->assertSame(10.0, $result->resolutionMeters);
    $this->assertSame('provider-native', $result->verticalDatum);
    $this->assertSame([
      'h3_index' => $cell,
      'elevation_meters' => 123.456,
      'source' => 'opentopodata',
      'dataset' => 'ned10m',
      'resolution_meters' => 10.0,
      'vertical_datum' => 'provider-native',
    ], $result->toArray());
  }

  public function testOpenTopoDataProviderPreservesFailureMessages(): void {
    $cell = H3SpatialHelper::latLngToH3Index(39.95, -75.16, H3SpatialHelper::TACTICAL_RESOLUTION);

    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())
      ->method('request')
      ->willReturn(new Response(400, [], 'bad request'));
    $provider = new OpenTopoDataElevationProvider($http);
    try {
      $provider->fetchElevations([$cell], 'ned10m');
      $this->fail('Expected HTTP status failure.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_elevation_provider_http_400', $exception->getMessage());
    }

    $http = $this->createMock(ClientInterface::class);
    $http->expects($this->once())
      ->method('request')
      ->willReturn(new Response(200, [], json_encode(['results' => []], JSON_THROW_ON_ERROR)));
    $provider = new OpenTopoDataElevationProvider($http);
    try {
      $provider->fetchElevations([$cell], 'ned10m');
      $this->fail('Expected response count failure.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_elevation_provider_response_count_mismatch', $exception->getMessage());
    }
  }

  public function testResolveElevationsUsesCacheAndPersistsProviderResult(): void {
    $cached_cell = H3SpatialHelper::latLngToH3Index(39.95, -75.16, H3SpatialHelper::TACTICAL_RESOLUTION);
    $missing_cell = H3SpatialHelper::h3CellAtOffset($cached_cell, 1, 0);
    $this->assertNotSame($cached_cell, $missing_cell);
    $center = H3SpatialHelper::h3CellCenter($missing_cell);
    $rows = [
      $cached_cell => ['elevation_meters' => '12.5', 'dataset' => 'ned10m'],
    ];

    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback(function () use ($rows): SelectInterface {
      $condition = NULL;
      $statement = $this->createMock(StatementInterface::class);
      $statement->method('fetchAssoc')->willReturnCallback(function () use (&$condition, $rows) {
        return $condition !== NULL && isset($rows[$condition]) ? $rows[$condition] : FALSE;
      });
      $select = $this->createMock(SelectInterface::class);
      $select->method('fields')->willReturnSelf();
      $select->method('condition')->willReturnCallback(function ($field, $value) use ($select, &$condition): SelectInterface {
        $condition = $value;
        return $select;
      });
      $select->method('range')->willReturnSelf();
      $select->method('execute')->willReturn($statement);
      return $select;
    });

    $provider = $this->createMock(ElevationProviderInterface::class);
    $provider->expects($this->once())
      ->method('datasetForPoint')
      ->with(
        $this->callback(fn(float $latitude): bool => abs($latitude - $center['latitude']) < 1e-12),
        $this->callback(fn(float $longitude): bool => abs($longitude - $center['longitude']) < 1e-12),
      )
      ->willReturn('ned10m');
    $provider->expects($this->once())
      ->method('fetchElevations')
      ->with([$missing_cell], 'ned10m')
      ->willReturn([
        $missing_cell => new ElevationPointResult($missing_cell, 42.25, 'opentopodata', 'ned10m', 10.0, 'provider-native'),
      ]);

    $captured_fields = NULL;
    $merge = $this->createMock(Merge::class);
    $merge->expects($this->once())
      ->method('keys')
      ->with(['h3_index_r14' => $missing_cell])
      ->willReturnSelf();
    $merge->expects($this->once())
      ->method('fields')
      ->willReturnCallback(function (array $fields) use (&$captured_fields, $merge): Merge {
        $captured_fields = $fields;
        return $merge;
      });
    $merge->expects($this->once())->method('execute')->willReturn(1);
    $database->expects($this->once())
      ->method('merge')
      ->with('dungeoncrawler_content_elevation_r14_lookup')
      ->willReturn($merge);

    $result = $this->service($database, $provider)->resolveElevations([$cached_cell, $missing_cell]);

    $this->assertSame([
      $cached_cell => 12.5,
      $missing_cell => 42.25,
    ], $result);
    $this->assertNotNull($captured_fields);
    $this->assertSame(42.25, $captured_fields['elevation_meters']);
    $this->assertSame('ned10m', $captured_fields['dataset']);
    $this->assertSame(10.0, $captured_fields['resolution_meters']);
    $this->assertSame('provider-native', $captured_fields['vertical_datum']);
    $this->assertIsInt($captured_fields['fetched_at']);
    $this->assertGreaterThan(0, $captured_fields['fetched_at']);
  }

  public function testResolveElevationsRejectsNonR14CellsBeforeIo(): void {
    $invalid_cell = H3SpatialHelper::latLngToH3Index(39.95, -75.16, 13);
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('select');
    $database->expects($this->never())->method('merge');
    $provider = $this->createMock(ElevationProviderInterface::class);
    $provider->expects($this->never())->method('datasetForPoint');
    $provider->expects($this->never())->method('fetchElevations');

    try {
      $this->service($database, $provider)->resolveElevations([$invalid_cell]);
      $this->fail('Expected non-R14 rejection.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('district_elevation_requires_r14', $exception->getMessage());
    }
  }

  public function testFillDistrictElevationBuildsProfileFromProvider(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');

    $provider = new class implements ElevationProviderInterface {

      public int $dataset_calls = 0;

      public int $fetch_calls = 0;

      public int $fetched_cells = 0;

      public array $batch_sizes = [];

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
        $this->fetch_calls++;
        $this->batch_sizes[] = count($h3_indexes);
        $this->fetched_cells += count($h3_indexes);
        $results = [];
        foreach ($h3_indexes as $h3_index) {
          $results[$h3_index] = new ElevationPointResult($h3_index, 100.0, 'opentopodata', $dataset, 10.0, 'provider-native');
        }
        return $results;
      }

    };

    $authored_overrides = [
      '' => [
        '0:0' => [
          'terrain_type' => 'stone_floor',
          'elevation_ft' => 15,
        ],
      ],
      'ground' => [
        '1:0' => [
          'elevation_ft' => -5,
        ],
      ],
    ];
    $dungeon = [
      'kind' => 'district',
      'metadata' => [
        'h3_origin' => ['latitude' => 39.95, 'longitude' => -75.16],
        'district_hex_overrides' => $authored_overrides,
      ],
    ];
    $service = $this->service($database, $provider);
    $profile = $service->fillDistrictElevation($dungeon);

    $anchor = H3SpatialHelper::latLngToH3Index(39.95, -75.16, H3SpatialHelper::TACTICAL_RESOLUTION);
    $this->assertSame('opentopodata', $profile['source']);
    $this->assertSame('ned10m', $profile['dataset']);
    $this->assertSame(10.0, $profile['resolution_meters']);
    $this->assertEqualsWithDelta(100.0, $profile['baseline_meters'], 0.001);
    $this->assertSame(328, $profile['baseline_ft']);
    $this->assertSame(2401, $profile['hex_count']);
    $this->assertSame(2401, $profile['r14_count']);
    $this->assertSame(H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION), $profile['r10_origin']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $profile['generated_at']);
    $this->assertSame($profile, $dungeon['metadata']['district_elevation_profile']);
    $this->assertCount(2401, $profile['r14_elevations']);
    $this->assertSame(0, $profile['r14_elevations']['0:0']);
    $this->assertSame($authored_overrides, $dungeon['metadata']['district_hex_overrides']);
    $this->assertSame(2401, $provider->fetched_cells);
    $this->assertSame(25, $provider->fetch_calls);
    $this->assertSame(array_fill(0, 24, 100), array_slice($provider->batch_sizes, 0, 24));
    $this->assertSame(1, $provider->batch_sizes[24]);
    $this->assertSame(2, $provider->dataset_calls);

    $stored = (int) $database->select('dungeoncrawler_content_elevation_r14_lookup', 'e')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(2401, $stored);

    $second = $service->resolveElevations([$anchor]);
    $this->assertSame([$anchor => 100.0], $second);
    $this->assertSame(2401, $provider->fetched_cells);
    $this->assertSame(25, $provider->fetch_calls);
  }

}
