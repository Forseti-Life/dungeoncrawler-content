<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\dungeoncrawler_content\Controller\WorldController;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class WorldControllerDensityTest extends UnitTestCase {

  public function testDensityAggregatesUniqueStorylinesAtEveryResolution(): void {
    $controller = new class($this->createMock(GeneratedImageRepository::class)) extends WorldController {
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

    $this->assertSame(range(5, 14), array_map('intval', array_keys($payload['resolutions'])));
    $this->assertSame(2, $payload['storyline_count']);
    $this->assertSame(2, $payload['district_count']);
    foreach ($payload['resolutions'] as $resolution) {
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
    $controller = new class($this->createMock(GeneratedImageRepository::class)) extends WorldController {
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
    $controller = new class($this->createMock(GeneratedImageRepository::class)) extends WorldController {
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
    $this->assertSame(['pole', 'city', 'sewer'], array_column($markers, 'dungeon_id'));
    $this->assertSame('North Pole District', $markers[0]['name']);
    $this->assertSame('North Pole', $markers[0]['family']);
    $this->assertSame(90.0, $markers[0]['latitude']);
    $this->assertSame(0.0, $markers[0]['longitude']);
    $this->assertSame(-1, $markers[2]['level_id']);
    foreach ($markers as $marker) {
      $this->assertSame('Forseti', $marker['world_id']);
      foreach (range(5, 14) as $resolution) {
        $this->assertSame(
          H3SpatialHelper::latLngToH3Index($marker['latitude'], $marker['longitude'], $resolution),
          $marker['h3_indexes'][$resolution],
        );
      }
    }
  }

  public function testObjectHeatmapCountsAnchorsAndFiltersWorldAndLevel(): void {
    $controller = new class($this->createMock(GeneratedImageRepository::class)) extends WorldController {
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
    $this->assertSame([], $payload['resolutions'][13]['features']);
    $this->assertSame(1, $payload['unlocated_object_count']);
  }

}
