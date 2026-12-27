<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictCompileValidationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler as Compiler;
use Drupal\Tests\UnitTestCase;

/**
 * DG-044 contract: editor and DG compile callers share surface id and override projection.
 *
 * @group dungeoncrawler_content
 */
final class DistrictSurfaceCompilerIdentityOverridesTest extends UnitTestCase {

  public function testSurfaceIdentityInputIsExcludedFromDistrictsSurfaceId(): void {
    $dungeon = [
      'kind' => 'district',
      'dungeon_id' => '8a0326233ab7fff',
      'metadata' => [
        'world_id' => 'world',
        'level_id' => -1,
        'compiled_surface' => ['surface_id' => 'stale'],
        'storyline_item_locations' => ['892a107289bffff' => ['rock']],
        'storyline_item_draft_id' => 'draft-1',
        'district_start_location' => ['h3' => '892a107289bffff'],
      ],
    ];
    $encoded = json_encode(
      Compiler::surfaceIdentityInput($dungeon),
      JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );

    $this->assertSame(
      Compiler::stableUuid('district-surface:8a0326233ab7fff:' . $this->identityEncode($dungeon)),
      Compiler::districtSurfaceId($dungeon, $encoded),
      'The shared identity must match the editor-derived district-surface UUID for the same encode input.',
    );

    $overlay = $dungeon;
    $overlay['metadata']['compiled_surface'] = ['surface_id' => 'other'];
    $overlay['metadata']['storyline_item_locations'] = ['892a107289bffff' => ['rock', 'tree']];
    $overlay['metadata']['storyline_item_draft_id'] = 'draft-2';
    $overlay['metadata']['district_start_location'] = ['h3' => '892a107289bffff'];
    $this->assertSame(
      Compiler::districtSurfaceId($dungeon, $encoded),
      Compiler::districtSurfaceId(
        $overlay,
        json_encode(Compiler::surfaceIdentityInput($overlay), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ),
      'Storyline and compiled-surface metadata must not change the district surface identity.',
    );

    $geometry = $dungeon;
    $geometry['metadata']['district_hex_overrides'] = ['' => ['0:0' => ['terrain_type' => 'water']]];
    $this->assertNotSame(
      Compiler::districtSurfaceId($dungeon, $encoded),
      Compiler::districtSurfaceId(
        $geometry,
        json_encode(Compiler::surfaceIdentityInput($geometry), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ),
      'District geometry overrides are part of the surface identity.',
    );
  }

  public function testCompileValidationSurfaceIdUsesSharedDistrictIdentity(): void {
    $dungeon = [
      'kind' => 'district',
      'dungeon_id' => '8a0326233ab7fff',
      'metadata' => ['world_id' => 'world', 'level_id' => -1],
    ];
    $service = new DistrictCompileValidationService();
    $receipt = $service->validate($dungeon, [
      'room' => [
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light']],
        'entry_ports' => [['hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
      ],
    ]);

    $this->assertSame(
      Compiler::districtSurfaceId($dungeon, json_encode($dungeon, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
      $receipt['surface_id'] ?? NULL,
      'DG-024 validation must derive the surface id through DistrictSurfaceCompiler::districtSurfaceId().',
    );
  }

  public function testApplyHexOverridesProjectsTerrainElevationAndLightingOnly(): void {
    $dungeon = [
      'kind' => 'district',
      'dungeon_id' => '8a0326233ab7fff',
      'metadata' => [
        'district_hex_overrides' => [
          'placement-1' => [
            '0:0' => ['terrain_type' => 'stone_floor'],
            '1:0' => ['terrain_type' => 'dirt', 'elevation_ft' => -3, 'lighting' => 'bright_light', 'h3_index' => 'forged'],
          ],
        ],
      ],
    ];
    $original_room = [
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'wall', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'wall', 'elevation_ft' => 0, 'lighting' => 'dim_light'],
        ['q' => 2, 'r' => 0, 'terrain_type' => 'wall', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
      ],
    ];
    $rooms = ['placement-1' => $original_room];
    $projected = Compiler::applyHexOverrides($dungeon, $rooms);

    $this->assertSame('stone_floor', $projected['placement-1']['hexes'][0]['terrain_type']);
    $this->assertSame('dirt', $projected['placement-1']['hexes'][1]['terrain_type']);
    $this->assertSame(-3, $projected['placement-1']['hexes'][1]['elevation_ft']);
    $this->assertSame('bright_light', $projected['placement-1']['hexes'][1]['lighting']);
    $this->assertArrayNotHasKey('h3_index', $projected['placement-1']['hexes'][1]);
    $this->assertSame('wall', $projected['placement-1']['hexes'][2]['terrain_type']);
    $this->assertSame('wall', $rooms['placement-1']['hexes'][0]['terrain_type']);
    $this->assertSame('wall', $original_room['hexes'][0]['terrain_type']);

    $empty = Compiler::applyHexOverrides(['kind' => 'district', 'dungeon_id' => 'x', 'metadata' => []], $rooms);
    $this->assertSame($rooms, $empty);
  }

  public function testApplyHexOverridesProjectsBlankLevelMapOntoPlacedGround(): void {
    $dungeon = [
      'kind' => 'district',
      'dungeon_id' => '8a0326233ab7fff',
      'room_placements' => [[
        'placement_id' => 'ground',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
      ]],
      'metadata' => [
        'district_hex_overrides' => [
          '' => [
            '0:0' => ['terrain_type' => 'wall', 'elevation_ft' => 5, 'h3_index' => 'forged'],
            '1:0' => ['lighting' => 'darkness'],
          ],
        ],
      ],
    ];
    $rooms = ['ground' => ['hexes' => [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
      ['q' => 2, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
    ]]];
    $projected = Compiler::applyHexOverrides($dungeon, $rooms);
    $this->assertSame('wall', $projected['ground']['hexes'][0]['terrain_type']);
    $this->assertSame(5, $projected['ground']['hexes'][0]['elevation_ft']);
    $this->assertArrayNotHasKey('h3_index', $projected['ground']['hexes'][0]);
    $this->assertSame('darkness', $projected['ground']['hexes'][1]['lighting']);
    $this->assertSame('grass', $projected['ground']['hexes'][2]['terrain_type']);
    $this->assertSame('grass', $rooms['ground']['hexes'][0]['terrain_type']);
  }

  public function testAllWallGroundFailsTraversabilityContract(): void {
    $anchor = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::latLngToH3Index(40.0, -75.0, \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::TACTICAL_RESOLUTION);
    $district = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellParent($anchor, \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::DISTRICT_RESOLUTION);
    $hexes = [];
    foreach (\Drupal\dungeoncrawler_content\Support\H3SpatialHelper::districtTacticalCells($anchor) as $cell) {
      $offset = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellOffset($anchor, $cell);
      $hexes[] = [
        'q' => (int) $offset['q'],
        'r' => (int) $offset['r'],
        'terrain_type' => 'wall',
        'elevation_ft' => 0,
        'lighting' => 'bright_light',
        'h3_index_res14' => $cell,
      ];
    }
    $dungeon = [
      'kind' => 'district',
      'dungeon_id' => $district,
      'room_placements' => [[
        'placement_id' => 'ground',
        'room_id' => 'district-ground-x',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'is_level_entrance' => TRUE,
      ]],
      'metadata' => [
        'world_id' => 'world',
        'level_id' => 0,
        'h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0],
      ],
    ];
    $room = [
      'room_id' => 'district-ground-x',
      'room_type' => 'street',
      'hexes' => $hexes,
      'entry_ports' => [[
        'port_id' => 'entry-1',
        'hex' => ['q' => 0, 'r' => 0],
        'edge' => 0,
        'is_default' => TRUE,
      ]],
    ];
    $receipt = (new DistrictCompileValidationService())->validate($dungeon, ['ground' => $room]);
    $codes = array_map(static fn(array $b): string => (string) ($b['code'] ?? ''), (array) ($receipt['blockers'] ?? []));
    $this->assertTrue(
      array_intersect($codes, ['district_compile_ground_not_passable', 'district_compile_entry_not_passable']) !== [],
      'all-wall ground must fail traversability: ' . implode(',', $codes),
    );
  }

  private function identityEncode(array $dungeon): string {
    unset(
      $dungeon['metadata']['compiled_surface'],
      $dungeon['metadata']['storyline_item_locations'],
      $dungeon['metadata']['storyline_item_draft_id'],
      $dungeon['metadata']['district_start_location'],
    );
    return json_encode($dungeon, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

}
