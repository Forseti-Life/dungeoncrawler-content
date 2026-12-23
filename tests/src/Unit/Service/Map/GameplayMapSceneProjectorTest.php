<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\dungeoncrawler_content\Service\Map\Projector\GameplayMapSceneProjector;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class GameplayMapSceneProjectorTest extends UnitTestCase {

  use MapTestSupport;

  private function projector(bool $allowed = TRUE): GameplayMapSceneProjector {
    $catalog = $this->catalog($this, fn() => $this->availableRows());
    return new GameplayMapSceneProjector($this->assembler($this), $catalog);
  }

  public function testProjectsRoomBranchWithSourceMapAndObjects(): void {
    $scene = $this->projector()->project([
      'map_meta' => [
        'campaign_id' => 4,
        'map_id' => 'level-1',
        'active_room_id' => 'room-1',
      ],
      'topology' => ['rooms' => [[
        'room_id' => 'room-1',
        'source_map' => ['url' => 'public://map/room-1.png'],
        'hexes' => [[
          'q' => 0,
          'r' => 0,
          'terrain_type' => 'grass',
          'is_visible' => TRUE,
          'objects' => [
            ['object_id' => 'hero-1', 'category' => 'actor'],
            ['object_id' => 'rope', 'category' => 'item'],
          ],
        ]],
      ]]],
    ]);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    $this->assertSame('gameplay:room-1', $scene['scene_id']);
    $this->assertSame('gameplay_map', $scene['profile']);
    $this->assertSame('axial', $scene['coordinate_system']['domain']);
    $this->assertSame(4, $scene['surface_binding']['campaign_id']);
    $this->assertFalse($scene['capabilities']['edit']);
    $this->assertTrue($scene['capabilities']['tokens']);
    $this->assertSame('source_map:room:room-1', $scene['layers'][0]['asset_key']);
    $this->assertSame('grass', $scene['cells'][0]['terrain_type']);
    $this->assertCount(2, $scene['placements']);
    $by_kind = [];
    foreach ($scene['placements'] as $placement) {
      $by_kind[$placement['kind']] = $placement;
    }
    $this->assertSame('token:room-1:0:0:hero-1', $by_kind['token']['placement_id']);
    $this->assertSame('token:actor:hero-1', $by_kind['token']['asset_key']);
    $this->assertSame('object:room-1:0:1:rope', $by_kind['object']['placement_id']);
    $this->assertSame('object:item:rope', $by_kind['object']['asset_key']);
    $keys = array_column($scene['assets'], 'asset_key');
    sort($keys);
    $this->assertSame(['object:item:rope', 'source_map:room:room-1', 'terrain:grass', 'token:actor:hero-1'], $keys);
  }

  public function testInactiveRoomHexesUseDiscoveredVisibility(): void {
    $scene = $this->projector()->project([
      'map_meta' => ['map_id' => 'level-1', 'active_room_id' => 'room-1'],
      'topology' => [
        'rooms' => [[
          'room_id' => 'room-1',
          'hexes' => [['q' => 0, 'r' => 0, 'is_visible' => TRUE]],
        ], [
          'room_id' => 'room-2',
          'hexes' => [['q' => 5, 'r' => 0, 'is_discovered' => TRUE]],
        ]],
      ],
    ]);

    $cells = [];
    foreach ($scene['cells'] as $cell) {
      $cells[$cell['cell_key']] = $cell;
    }
    $this->assertTrue($cells['axial:0,0']['visible']);
    $this->assertTrue($cells['axial:5,0']['visible']);
    $this->assertNull($cells['axial:5,0']['terrain_type']);
  }

  public function testProjectsDistrictH3BranchAndSkipsInvalidCells(): void {
    $h3 = H3SpatialHelper::latLngToH3Index(30.2674, -97.7435, 14);
    $h3b = H3SpatialHelper::latLngToH3Index(30.2774, -97.7435, 14);
    $this->assertNotSame($h3, $h3b);
    $scene = $this->projector()->project([
      'map_meta' => ['campaign_id' => 2, 'district_id' => 'district-1'],
      'topology' => ['hexes' => [
        ['h3_index_res14' => strtoupper($h3), 'terrain_type' => 'grass', 'is_visible' => FALSE],
        ['h3_index_res14' => 'not-an-h3'],
        ['h3_index_res14' => $h3, 'terrain_type' => 'snow'],
        ['h3_index_res14' => $h3b, 'terrain_type' => 'snow'],
      ]],
    ]);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    $this->assertSame('gameplay:district:district-1', $scene['scene_id']);
    $this->assertSame('h3', $scene['coordinate_system']['domain']);
    $this->assertCount(2, $scene['cells']);
    $cells = [];
    foreach ($scene['cells'] as $cell) {
      $cells[$cell['cell_key']] = $cell;
    }
    $this->assertSame('h3:' . $h3, $cells['h3:' . $h3]['cell_key']);
    $this->assertFalse($cells['h3:' . $h3]['visible']);
    $this->assertSame('grass', $cells['h3:' . $h3]['terrain_type']);
    $this->assertSame('snow', $cells['h3:' . $h3b]['terrain_type']);
  }

  public function testDuplicatePlacementIdsAreSuffixed(): void {
    $scene = $this->projector()->project([
      'map_meta' => ['map_id' => 'level-1'],
      'topology' => ['rooms' => [
        ['room_id' => 'room-1', 'hexes' => [['q' => 0, 'r' => 0, 'objects' => [
          ['object_id' => 'rope', 'category' => 'item'],
        ]]]],
        ['room_id' => 'room-1', 'hexes' => [['q' => 0, 'r' => 0, 'objects' => [
          ['object_id' => 'rope', 'category' => 'item'],
        ]]]],
      ]],
    ]);

    $ids = array_column($scene['placements'], 'placement_id');
    $this->assertCount(2, $ids);
    $this->assertNotSame($ids[0], $ids[1]);
    $this->assertStringEndsWith('-2', $ids[1]);
  }

  public function testInvalidDistrictBoundsFailLoudly(): void {
    $h3 = H3SpatialHelper::latLngToH3Index(30.2674, -97.7435, 14);
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('map_scene_invalid: scene.bounds');
    $this->projector()->project([
      'map_meta' => ['district_id' => 'district-1'],
      'topology' => ['hexes' => [['h3_index_res14' => $h3]]],
    ], ['bounds' => ['min_x' => 10, 'min_y' => 0, 'max_x' => 1, 'max_y' => 1]]);
  }

}
