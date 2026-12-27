<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Controller\WorldController;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class WorldControllerDensityTest extends UnitTestCase {

  public function testDensityAggregatesUniqueStorylinesAtEveryResolution(): void {
    $controller = new class($this->createMock(GeneratedImageRepository::class), $this->createMock(CsrfTokenGenerator::class)) extends WorldController {
      public function buildDensity(array $storylines, array $districts): array {
        return $this->buildStorylineDensityPayload($storylines, $districts);
      }
    };
    $storyline_a = [
      'template_id' => 'story-a',
      'name' => 'Story A',
      'template_data' => json_encode([
        'asset_references' => [
          ['asset_type' => 'dungeon', 'asset_id' => 'district-a'],
          ['asset_type' => 'dungeon', 'asset_id' => 'district-a'],
        ],
      ], JSON_THROW_ON_ERROR),
    ];
    $storyline_b = [
      'template_id' => 'story-b',
      'name' => 'Story B',
      'template_data' => json_encode([
        'asset_references' => [
          ['asset_type' => 'dungeon', 'asset_id' => 'district-a'],
        ],
      ], JSON_THROW_ON_ERROR),
    ];
    $district = [
      'dungeon_id' => 'district-a',
      'publication_status' => 'published',
      'dungeon_data' => json_encode([
        'kind' => 'district',
        'metadata' => [
          'h3_origin' => ['latitude' => 30.2672, 'longitude' => -97.7431],
          'world_id' => 'Forseti',
          'level_id' => 0,
        ],
      ], JSON_THROW_ON_ERROR),
    ];
    $other_district = [
      'dungeon_id' => 'district-b',
      'publication_status' => 'published',
      'dungeon_data' => json_encode([
        'kind' => 'district',
        'metadata' => [
          'h3_origin' => ['latitude' => 40.7128, 'longitude' => -74.0060],
          'world_id' => 'Forseti',
          'level_id' => 0,
        ],
      ], JSON_THROW_ON_ERROR),
    ];

    $payload = $controller->buildDensity([$storyline_a, $storyline_b], [$district, $other_district]);

    $this->assertSame([8, 10, 14], array_map('intval', array_keys($payload['resolutions'])));
    $this->assertSame(2, $payload['storyline_count']);
    $this->assertSame(2, $payload['district_count']);
    foreach ([10, 14] as $supported_resolution) {
      $resolution = $payload['resolutions'][(string) $supported_resolution];
      $this->assertSame(1, $resolution['cell_count']);
      $this->assertGreaterThan($resolution['cell_count'], $resolution['display_cell_count']);
      $occupied = array_values(array_filter(
        $resolution['features'],
        static fn(array $feature): bool => $feature['properties']['count'] > 0,
      ));
      $this->assertCount(1, $occupied);
      $feature = $occupied[0];
      $this->assertSame(2, $feature['properties']['count']);
      $this->assertSame(1, $feature['properties']['district_count']);
      $this->assertSame(2, $resolution['total_storyline_count']);
      $this->assertSame(2, $resolution['represented_storyline_count']);
      $this->assertSame(0, $resolution['missing_storyline_count']);
      $this->assertSame([], $resolution['missing_storyline_ids']);
      $this->assertSame('Polygon', $feature['geometry']['type']);
      $this->assertSame(
        $feature['geometry']['coordinates'][0][0],
        end($feature['geometry']['coordinates'][0]),
      );
    }
  }

  public function testPolarH3BoundariesPreserveNativeGeometry(): void {
    $controller = new class($this->createMock(GeneratedImageRepository::class), $this->createMock(CsrfTokenGenerator::class)) extends WorldController {
      public function buildDensity(array $storylines, array $districts): array {
        return $this->buildStorylineDensityPayload($storylines, $districts);
      }
    };
    $payload = $controller->buildDensity([[
      'template_id' => 'polar-story',
      'name' => 'Polar Story',
      'template_data' => json_encode([
        'asset_references' => [['asset_type' => 'dungeon', 'asset_id' => 'polar-district']],
      ], JSON_THROW_ON_ERROR),
    ]], [[
      'dungeon_id' => 'polar-district',
      'dungeon_data' => json_encode([
        'kind' => 'district',
        'metadata' => [
          'h3_origin' => ['latitude' => 89.995, 'longitude' => 174.6],
          'world_id' => 'Forseti',
          'level_id' => 0,
        ],
      ], JSON_THROW_ON_ERROR),
    ]]);

    foreach ($payload['resolutions'] as $data) {
      foreach ($data['features'] as $feature) {
        $native = array_map(static fn(array $vertex): array => [
          rad2deg($vertex['longitude_radians']),
          rad2deg($vertex['latitude_radians']),
        ], H3SpatialHelper::h3CellBoundary($feature['properties']['h3_index']));
        $native[] = $native[0];
        $this->assertSame($native, $feature['geometry']['coordinates'][0]);
      }
    }
  }

  public function testDistrictMarkersUsePublishedNamesAndNativeOrigins(): void {
    $controller = new class($this->createMock(GeneratedImageRepository::class), $this->createMock(CsrfTokenGenerator::class)) extends WorldController {
      public function buildDensity(array $storylines, array $districts): array {
        return $this->buildStorylineDensityPayload($storylines, $districts);
      }
    };
    $rows = [];
    foreach ([
      ['pole', 'NorthPole District', 90.0, 0.0, 0],
      ['city', 'Absalom City', 30.2674, -97.7435, 0],
      ['sewer', 'Absalom Sewer District', 30.2674, -97.7435, -1],
      ['other', 'Unmarked District', 40.0, -75.0, 0],
    ] as [$id, $name, $latitude, $longitude, $level]) {
      $rows[] = [
        'dungeon_id' => $id,
        'dungeon_data' => json_encode([
          'name' => $name,
          'metadata' => [
            'h3_origin' => ['latitude' => $latitude, 'longitude' => $longitude],
            'world_id' => 'Forseti',
            'level_id' => $level,
          ],
        ], JSON_THROW_ON_ERROR),
      ];
    }
    $payload = $controller->buildDensity([], $rows);
    $markers = $payload['district_markers'];
    $this->assertSame(['pole', 'city', 'sewer', 'other'], array_column($markers, 'dungeon_id'));
    $this->assertSame('NorthPole District', $markers[0]['name']);
    $this->assertSame('District', $markers[0]['family']);
    $this->assertSame(90.0, $markers[0]['latitude']);
    $this->assertSame(0.0, $markers[0]['longitude']);
    $this->assertSame(-1, $markers[2]['level_id']);
    foreach ($markers as $marker) {
      $this->assertSame('Forseti', $marker['world_id']);
      foreach ([8, 10, 14] as $resolution) {
        $this->assertSame(
          H3SpatialHelper::latLngToH3Index($marker['latitude'], $marker['longitude'], $resolution),
          $marker['h3_indexes'][$resolution],
        );
      }
    }
  }

  public function testObjectHeatmapCountsAnchorsAndFiltersWorldAndLevel(): void {
    $controller = new class($this->createMock(GeneratedImageRepository::class), $this->createMock(CsrfTokenGenerator::class)) extends WorldController {
      public function buildDensity(array $storylines, array $districts): array {
        return $this->buildStorylineDensityPayload($storylines, $districts);
      }
    };
    $origin = ['latitude' => 30.2674, 'longitude' => -97.7435];
    $object = static fn(string $id, string $family): array => [
      'instance_id' => $id,
      'definition_ref' => ['family' => $family],
      'anchor_hex' => ['q' => 2, 'r' => -1, 'h3_index_res14' => 'stale-embedded-index'],
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
    ];
    $rows = [];
    foreach ([
      ['surface', 'Forseti', 0, [$object('a', 'item'), $object('a', 'item'), $object('b', 'actor')]],
      ['cave', 'Forseti', -1, [$object('a', 'item')]],
      ['other', 'Other world', 0, [$object('a', 'obstacle')]],
    ] as [$id, $world, $level, $objects]) {
      $rows[] = ['dungeon_id' => $id, 'dungeon_data' => json_encode([
        'kind' => 'district',
        'metadata' => [
          'h3_origin' => $origin, 'world_id' => $world, 'level_id' => $level,
          'compiled_surface' => ['placements' => $objects],
        ],
      ], JSON_THROW_ON_ERROR)];
    }
    $rows[] = ['dungeon_id' => 'unlocated', 'dungeon_data' => json_encode([
      'kind' => 'district', 'metadata' => ['compiled_surface' => ['placements' => [$object('missing', 'item')]]],
    ], JSON_THROW_ON_ERROR)];
    $payload = $controller->buildDensity([], $rows);
    $cell = H3SpatialHelper::projectDungeonLevelCell('surface', 2, -1, 'district', $origin)['h3_index'];
    $occupied = array_values(array_filter($payload['resolutions'][14]['features'],
      static fn(array $feature): bool => $feature['properties']['h3_index'] === $cell));
    $this->assertCount(1, $occupied);
    $worlds = $occupied[0]['properties']['worlds'];
    $this->assertSame(2, $worlds['Forseti'][0]['object_count']);
    $this->assertSame(['item' => 1, 'actor' => 1], $worlds['Forseti'][0]['object_families']);
    $this->assertSame(1, $worlds['Forseti'][-1]['object_count']);
    $this->assertSame(1, $worlds['Other world'][0]['object_count']);
    $this->assertSame(['Forseti' => [0 => 2, -1 => 1], 'Other world' => [0 => 1]], $payload['world_object_counts']);
    $this->assertSame([-1, 0], $payload['world_levels']['Forseti']);
    $this->assertGreaterThan(1, count($payload['resolutions'][14]['features']));
    $this->assertArrayNotHasKey('13', $payload['resolutions']);
    $this->assertSame(1, $payload['unlocated_object_count']);
  }


  public function testGeographicRegionResolverUsesCanonicalEcoregionKoppenPrecedence(): void {
    $resolver = new GeographicRegionResolver(NULL);
    $resolved = $resolver->resolveRegionRows(
      [[
        'h3_index_h8' => '882A000000001',
        'source_dataset' => 'canonical_overlay',
        'source_resolution' => 'h8',
        'source_priority' => 7,
        'region_code' => 'CAN-01',
        'region_name' => 'Canonical Reach',
        'biome_name' => 'Temperate Woodland',
        'realm_name' => 'Forseti',
        'environment_type' => 'Forest',
      ]],
      [
        [
          'h3_index_h8' => '882A000000001',
          'source_dataset' => 'wwf',
          'source_priority' => 1,
          'region_code' => 'ECO-01',
          'region_name' => 'Ecoregion Name',
          'biome_name' => 'Temperate Broadleaf',
          'realm_name' => 'Palearctic',
          'environment_type' => 'Terrestrial',
        ],
        [
          'h3_index_h8' => '882A000000002',
          'source_dataset' => 'epa_l4',
          'source_priority' => 4,
          'region_code' => 'ECO-02',
          'region_name' => 'Ecoregion Fallback',
          'biome_name' => 'Plains',
          'realm_name' => 'Nearctic',
          'environment_type' => 'Grassland',
        ],
      ],
      [
        [
          'h3_index_h8' => '882A000000001',
          'source_dataset' => 'koppen_geiger_v1',
          'source_resolution' => '0p083',
          'climate_code' => 'Cfa',
          'climate_label' => 'Humid subtropical',
          'climate_group' => 'Temperate',
          'color_rgb' => '150 200 100',
        ],
        [
          'h3_index_h8' => '882A000000002',
          'source_dataset' => 'koppen_geiger_v1',
          'source_resolution' => '0p083',
          'climate_code' => 'BSk',
          'climate_label' => 'Cold semi-arid',
          'climate_group' => 'Arid',
          'color_rgb' => '220 180 90',
        ],
        [
          'h3_index_h8' => '882A000000003',
          'source_dataset' => 'koppen_geiger_v1',
          'source_resolution' => '0p083',
          'climate_code' => 'Af',
          'climate_label' => 'Tropical rainforest',
          'climate_group' => 'Tropical',
          'color_rgb' => '20 120 60',
        ],
      ],
    );

    $this->assertSame('CAN-01', $resolved['882a000000001']['region_code']);
    $this->assertSame('Canonical Reach', $resolved['882a000000001']['region_name']);
    $this->assertSame(7, $resolved['882a000000001']['source_priority']);
    $this->assertSame('canonical_overlay', $resolved['882a000000001']['source_dataset']);
    $this->assertSame('150 200 100', $resolved['882a000000001']['color_rgb']);

    $this->assertSame('ECO-02', $resolved['882a000000002']['region_code']);
    $this->assertSame('Ecoregion Fallback', $resolved['882a000000002']['region_name']);
    $this->assertSame(4, $resolved['882a000000002']['source_priority']);
    $this->assertSame('220 180 90', $resolved['882a000000002']['color_rgb']);

    $this->assertSame('Af', $resolved['882a000000003']['region_code']);
    $this->assertSame('Tropical rainforest', $resolved['882a000000003']['region_name']);
    $this->assertSame(GeographicRegionResolver::KOPPEN_FALLBACK_PRIORITY, $resolved['882a000000003']['source_priority']);
    $this->assertNotSame(1, $resolved['882a000000003']['source_priority']);
    $this->assertSame('20 120 60', $resolved['882a000000003']['color_rgb']);
  }

  public function testWorldDensityPayloadUsesResolvedRegionsWithKoppenColorAndOverlayPriority(): void {
    $cell = H3SpatialHelper::latLngToH3Index(30.2674, -97.7435, 8);
    $resolver = new GeographicRegionResolver(NULL);
    $resolved = $resolver->resolveRegionRows(
      [[
        'h3_index_h8' => $cell,
        'source_dataset' => 'canonical_overlay',
        'source_resolution' => 'h8',
        'source_priority' => 12,
        'region_code' => 'CAN-42',
        'region_name' => 'Canonical Region',
        'biome_name' => 'Canonical Biome',
        'realm_name' => 'Forseti',
        'environment_type' => 'Canonical Environment',
      ]],
      [],
      [[
        'h3_index_h8' => $cell,
        'source_dataset' => 'koppen_geiger_v1',
        'source_resolution' => '0p083',
        'climate_code' => 'Cfa',
        'climate_label' => 'Humid subtropical',
        'climate_group' => 'Temperate',
        'color_rgb' => '150 200 100',
      ]],
    );
    $controller = new class($this->createMock(GeneratedImageRepository::class), $this->createMock(CsrfTokenGenerator::class)) extends WorldController {
      public array $regionRows = [];

      public function buildDensity(array $storylines, array $districts): array {
        return $this->buildStorylineDensityPayload($storylines, $districts);
      }

      protected function loadResolution8RegionRows(): array {
        return $this->regionRows;
      }
    };
    $controller->regionRows = $resolved;

    $payload = $controller->buildDensity([], []);
    $features = array_values(array_filter(
      $payload['resolutions'][8]['features'],
      static fn(array $feature): bool => $feature['properties']['h3_index'] === strtolower($cell),
    ));
    $this->assertCount(1, $features);
    $regions = $features[0]['properties']['regions'];
    $this->assertCount(1, $regions);
    $this->assertSame('CAN-42', $regions[0]['region_code']);
    $this->assertSame('Canonical Region', $regions[0]['region_name']);
    $this->assertSame('150 200 100', $regions[0]['color_rgb']);
    $this->assertSame(12, $regions[0]['source_priority']);
    $this->assertSame('canonical_overlay', $regions[0]['source_dataset']);
    $this->assertSame(1, $features[0]['properties']['region_count']);
    $this->assertSame(1, $payload['region_count']);
  }

  public function testGeographicRegionResolverDegradesWhenViewsAreMissing(): void {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willThrowException(new \PDOException('SQLSTATE[42S02]: Base table or view not found: no such table'));

    $resolver = new GeographicRegionResolver($database);
    $this->assertSame([], $resolver->resolveH8Regions());
  }

}
