<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\dungeoncrawler_content\Service\Map\Projector\RoomEditorMapSceneProjector;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class RoomEditorMapSceneProjectorTest extends UnitTestCase {

  use MapTestSupport;

  private function projector(): RoomEditorMapSceneProjector {
    $catalog = $this->catalog($this, fn() => $this->availableRows());
    return new RoomEditorMapSceneProjector($this->assembler($this), $catalog);
  }

  public function testProjectsRoomHexesAndPlacements(): void {
    $scene = $this->projector()->project([
      'room_id' => 'room-1',
      'revision' => 3,
      'room' => [
        'hexes' => [
          ['q' => 0, 'r' => 0, 'terrain_type' => 'grass'],
          ['q' => 1, 'r' => 0, 'terrain_type' => ''],
        ],
        'placements' => [[
          'instance_id' => 'inst-1',
          'definition_ref' => ['family' => 'item', 'definition_id' => 'rope'],
          'anchor_hex' => ['q' => 1, 'r' => 0],
          'facing' => 7,
          'label' => 'Coil of rope',
        ]],
      ],
    ]);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    $this->assertSame('room_editor:room-1', $scene['scene_id']);
    $this->assertSame('room_editor', $scene['profile']);
    $this->assertSame('axial', $scene['coordinate_system']['domain']);
    $this->assertSame('flat_top', $scene['coordinate_system']['orientation']);
    $this->assertCount(2, $scene['cells']);
    $this->assertSame('grass', $scene['cells'][0]['terrain_type']);
    $this->assertSame('terrain:grass', $scene['cells'][0]['terrain_asset_key']);
    $this->assertNull($scene['cells'][1]['terrain_type']);
    $this->assertCount(1, $scene['placements']);
    $placement = $scene['placements'][0];
    $this->assertSame('object:inst-1', $placement['placement_id']);
    $this->assertSame('item:rope', $placement['object_ref']);
    $this->assertSame('object:item:rope', $placement['asset_key']);
    $this->assertSame('axial:1,0', $placement['cell_key']);
    $this->assertSame(60.0, $placement['rotation_degrees']);
    $this->assertSame(['object:item:rope', 'terrain:grass'], array_column($scene['assets'], 'asset_key'));
  }

  public function testActorPlacementsAreSkippedWhileItemsRemain(): void {
    $scene = $this->projector()->project([
      'room_id' => 'room-1',
      'room' => [
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'grass']],
        'placements' => [
          [
            'instance_id' => 'actor-1',
            'definition_ref' => ['family' => 'actor', 'definition_id' => 'goblin'],
            'anchor_hex' => ['q' => 0, 'r' => 0],
          ],
          [
            'instance_id' => 'inst-1',
            'definition_ref' => ['family' => 'item', 'definition_id' => 'rope'],
            'anchor_hex' => ['q' => 0, 'r' => 0],
          ],
        ],
      ],
    ]);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    $this->assertCount(1, $scene['placements']);
    $this->assertSame('object:inst-1', $scene['placements'][0]['placement_id']);
    $this->assertSame('item:rope', $scene['placements'][0]['object_ref']);
    $this->assertSame(['object:item:rope', 'terrain:grass'], array_column($scene['assets'], 'asset_key'));
  }

  public function testPermissionDeniedMarksAssetsMissing(): void {
    $scene = $this->projector()->project([
      'room_id' => 'room-1',
      'room' => [
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'grass']],
        'placements' => [[
          'instance_id' => 'inst-1',
          'definition_ref' => ['family' => 'item', 'definition_id' => 'rope'],
          'anchor_hex' => ['q' => 0, 'r' => 0],
        ]],
      ],
    ], FALSE);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    foreach ($scene['assets'] as $asset) {
      $this->assertSame('missing', $asset['status']);
      $this->assertSame('permission_denied', $asset['missing_reason']);
    }
  }

  public function testMissingRoomIdFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_editor_projection_room_id_missing');
    $this->projector()->project(['room' => ['hexes' => []]]);
  }

  public function testInvalidHexFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_editor_projection_hex_invalid:room-1');
    $this->projector()->project([
      'room_id' => 'room-1',
      'room' => ['hexes' => [['q' => 0]]],
    ]);
  }

  public function testMissingDefinitionFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_editor_projection_placement_definition_missing:inst-1');
    $this->projector()->project([
      'room_id' => 'room-1',
      'room' => ['placements' => [['instance_id' => 'inst-1']]],
    ]);
  }

  public function testInvalidFamilyFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_editor_projection_placement_family_invalid:terrain');
    $this->projector()->project([
      'room_id' => 'room-1',
      'room' => ['placements' => [[
        'instance_id' => 'inst-1',
        'definition_ref' => ['family' => 'terrain', 'definition_id' => 'grass'],
      ]]],
    ]);
  }

  public function testMissingAnchorFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_editor_projection_placement_anchor_missing:inst-1');
    $this->projector()->project([
      'room_id' => 'room-1',
      'room' => ['placements' => [[
        'instance_id' => 'inst-1',
        'definition_ref' => ['family' => 'item', 'definition_id' => 'rope'],
      ]]],
    ]);
  }

}
