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

    $this->assertSame(range(5, 13), array_map('intval', array_keys($payload['resolutions'])));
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

}
