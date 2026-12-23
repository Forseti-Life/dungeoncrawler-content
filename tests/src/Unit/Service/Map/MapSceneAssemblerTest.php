<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\dungeoncrawler_content\Service\Map\MapSceneValidator;
use Drupal\Tests\UnitTestCase;

use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class MapSceneAssemblerTest extends UnitTestCase {

  use MapTestSupport;

  private function asset(string $key, string $kind): array {
    return [
      'asset_key' => $key,
      'kind' => $kind,
      'variant' => 'original',
      'status' => 'available',
      'url' => 'public://map/asset.png',
      'missing_reason' => NULL,
      'source' => 'generated_image',
      'hash' => str_repeat('a', 64),
      'width' => 64,
      'height' => 48,
      'mime_type' => 'image/png',
    ];
  }

  public function testAssemblesRoomEditorAxialScene(): void {
    $scene = $this->assembler($this)->assemble([
      'profile' => 'room_editor',
      'scene_id' => 'room_editor:room-1',
      'context_id' => 'room-1',
      'revision' => 4,
      'cells' => [[
        'cell_key' => 'axial:0,0',
        'terrain_type' => 'grass',
        'terrain_asset_key' => 'terrain:grass',
        'tags' => ['walkable', 'walkable'],
      ]],
      'placements' => [[
        'placement_id' => 'object-chair-1',
        'kind' => 'object',
        'object_ref' => 'furniture:chair',
        'cell_key' => 'axial:0,0',
        'asset_key' => 'object:furniture:chair',
        'interactive' => TRUE,
        'hit_area' => ['shape' => 'circle', 'width' => 20, 'height' => 20],
      ]],
      'assets' => [
        $this->asset('terrain:grass', 'terrain'),
        $this->asset('object:furniture:chair', 'object'),
      ],
    ]);

    $this->assertSame('map-scene-v1', $scene['schema_version']);
    $this->assertSame('room_editor', $scene['profile']);
    $this->assertSame('room-1', $scene['surface_binding']['context_id']);
    $this->assertSame(4, $scene['revision']);
    $this->assertSame(MapSceneValidator::LAYER_ORDER, array_column($scene['layers'], 'id'));
    $this->assertFalse($scene['capabilities']['source_art']);
    $this->assertTrue($scene['capabilities']['edit']);
    $this->assertSame(['walkable'], $scene['cells'][0]['tags']);
    $this->assertSame('axial', $scene['cells'][0]['cell_ref']['domain']);
    $this->assertSame(0, $scene['cells'][0]['cell_ref']['axial']['q']);
    $this->assertSame('objects', $scene['placements'][0]['layer_id']);
    $this->assertSame(['object:furniture:chair', 'terrain:grass'], array_column($scene['assets'], 'asset_key'));
  }

  public function testSourceArtStaysEnabledWhenSourceMapAssetProvided(): void {
    $scene = $this->assembler($this)->assemble([
      'profile' => 'room_editor',
      'scene_id' => 'room_editor:room-1',
      'context_id' => 'room-1',
      'source_map_asset_key' => 'source_map:room:room-1',
      'cells' => [['cell_key' => 'axial:0,0']],
      'assets' => [
        $this->asset('source_map:room:room-1', 'source_map'),
      ],
    ]);

    $this->assertTrue($scene['capabilities']['source_art']);
    $source_layer = $scene['layers'][array_search('source_art', array_column($scene['layers'], 'id'), TRUE)];
    $this->assertSame('source_map:room:room-1', $source_layer['asset_key']);
    $this->assertTrue($source_layer['visible']);
  }

  public function testAssemblesH3WorldSceneWithDerivedBounds(): void {
    $scene = $this->assembler($this)->assemble([
      'profile' => 'world_map',
      'scene_id' => 'world_map:global',
      'context_id' => 'global',
      'domain' => 'h3',
      'cells' => [['cell_key' => 'h3:8928308280fffff']],
    ]);

    $this->assertSame('h3', $scene['coordinate_system']['domain']);
    $this->assertSame('8928308280fffff', $scene['cells'][0]['cell_ref']['h3']);
    $this->assertLessThanOrEqual($scene['bounds']['max_x'], $scene['bounds']['min_x']);
    $this->assertLessThanOrEqual($scene['bounds']['max_y'], $scene['bounds']['min_y']);
    $this->assertFalse($scene['capabilities']['source_art']);
    $this->assertFalse($scene['capabilities']['fog_of_war']);
  }

  public function testRejectsUnknownProfile(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('map_scene_profile_invalid:bogus');
    $this->assembler($this)->assemble(['profile' => 'bogus']);
  }

  public function testRejectsMalformedAxialCellKey(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('map_scene_cell_key_invalid:0,0');
    $this->assembler($this)->assemble([
      'profile' => 'room_editor',
      'scene_id' => 'room_editor:room-1',
      'context_id' => 'room-1',
      'cells' => [['cell_key' => '0,0']],
    ]);
  }

  public function testRejectsPlacementWithUnknownKind(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('map_scene_placement_kind_invalid:actor');
    $this->assembler($this)->assemble([
      'profile' => 'room_editor',
      'scene_id' => 'room_editor:room-1',
      'context_id' => 'room-1',
      'placements' => [['placement_id' => 'p1', 'kind' => 'actor']],
    ]);
  }

  public function testFailsLoudlyWhenAssembledSceneViolatesContract(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('map_scene_invalid:');
    $this->assembler($this)->assemble([
      'profile' => 'room_editor',
      'scene_id' => 'room_editor:room-1',
      'context_id' => '',
    ]);
  }

}
