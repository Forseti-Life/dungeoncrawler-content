<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\dungeoncrawler_content\Service\Map\Projector\DungeonEditorMapSceneProjector;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class DungeonEditorMapSceneProjectorTest extends UnitTestCase {

  use MapTestSupport;

  private function projector(bool $allowed = TRUE): DungeonEditorMapSceneProjector {
    $catalog = $this->catalog($this, fn() => $this->availableRows());
    return new DungeonEditorMapSceneProjector($this->assembler($this), $catalog);
  }

  public function testProjectsTransformedPlacementsAndLabels(): void {
    $scene = $this->projector()->project([
      'draft_id' => 'draft-1',
      'revision' => 2,
      'base_hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'grass']],
      'placements' => [[
        'placement_id' => 'p-1',
        'origin' => ['q' => 2, 'r' => 3],
        'rotation_steps' => 1,
        'room' => [
          'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'snow']],
          'ports' => [
            ['q' => 0, 'r' => 0, 'label' => 'North gate'],
            ['q' => 1, 'r' => 0],
          ],
          'objects' => [[
            'family' => 'obstacle',
            'definition_id' => 'boulder',
            'instance_id' => 'rock-1',
            'anchor_hex' => ['q' => 0, 'r' => 0],
            'name' => 'Large boulder',
            'facing' => 8,
          ], [
            'family' => 'actor',
            'definition_id' => 'skipped',
            'instance_id' => 'actor-1',
          ]],
        ],
      ]],
      'storyline_items' => [
        ['item_id' => 'note-1', 'name' => 'Weathered note', 'q' => 2, 'r' => 3],
      ],
    ]);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    $this->assertSame('dungeon_editor:draft-1', $scene['scene_id']);
    $this->assertSame('dungeon_editor', $scene['profile']);
    $this->assertSame('axial', $scene['coordinate_system']['domain']);
    $this->assertTrue($scene['capabilities']['edit']);
    $this->assertFalse($scene['capabilities']['tokens']);
    $cells = [];
    foreach ($scene['cells'] as $cell) {
      $cells[$cell['cell_key']] = $cell;
    }
    $this->assertSame(['axial:0,0', 'axial:2,3'], array_keys($cells));
    $this->assertSame('grass', $cells['axial:0,0']['terrain_type']);
    $this->assertSame('snow', $cells['axial:2,3']['terrain_type']);
    $this->assertCount(3, $scene['placements']);
    $by_id = [];
    foreach ($scene['placements'] as $placement) {
      $by_id[$placement['placement_id']] = $placement;
    }
    $this->assertSame('axial:2,3', $by_id['label:p-1:port:0']['cell_key']);
    $this->assertSame('North gate', $by_id['label:p-1:port:0']['label']);
    $rock = $by_id['object:p-1:rock-1'];
    $this->assertSame('obstacle:boulder', $rock['object_ref']);
    $this->assertSame('object:obstacle:boulder', $rock['asset_key']);
    $this->assertSame('axial:2,3', $rock['cell_key']);
    $this->assertSame(120.0, $rock['rotation_degrees']);
    $this->assertArrayHasKey('object:p-1:rock-1', $by_id);
    $this->assertArrayHasKey('label:storyline:0:note-1', $by_id);
    $this->assertSame('Weathered note', $by_id['label:storyline:0:note-1']['label']);
  }

  public function testDuplicateCellsAreDeduplicated(): void {
    $scene = $this->projector()->project([
      'dungeon_id' => 'dungeon-1',
      'base_hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'grass']],
      'placements' => [[
        'placement_id' => 'p-1',
        'origin' => ['q' => 0, 'r' => 0],
        'room' => ['hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'snow']]],
      ]],
    ]);
    $this->assertSame('dungeon_editor:dungeon-1', $scene['scene_id']);
    $this->assertCount(1, $scene['cells']);
    $this->assertSame('grass', $scene['cells'][0]['terrain_type']);
  }

  public function testDistrictGroundTerrainOverridesFallbackWalls(): void {
    $scene = $this->projector()->project([
      'dungeon_id' => 'dungeon-1',
      'base_hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'wall']],
      'placements' => [[
        'placement_id' => 'ground',
        'origin' => ['q' => 0, 'r' => 0],
        'room' => [
          'room_type' => 'street',
          'size_category' => 'district',
          'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'dirt']],
        ],
      ]],
    ]);

    $this->assertCount(1, $scene['cells']);
    $this->assertSame('dirt', $scene['cells'][0]['terrain_type']);
  }

  public function testMissingContextFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('dungeon_editor_projection_context_missing');
    $this->projector()->project([]);
  }

  public function testMissingOriginFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('dungeon_editor_projection_origin_missing:p-1');
    $this->projector()->project([
      'draft_id' => 'draft-1',
      'placements' => [['placement_id' => 'p-1', 'room' => ['hexes' => []]]],
    ]);
  }

  public function testNonIntegerHexAxisFailsLoudly(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('placement_transform_hex_axis_not_integer:q');
    $this->projector()->project([
      'draft_id' => 'draft-1',
      'placements' => [[
        'placement_id' => 'p-1',
        'origin' => ['q' => 0, 'r' => 0],
        'room' => ['hexes' => [['q' => 'x', 'r' => 0]]],
      ]],
    ]);
  }

  public function testMissingObjectAnchorFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('dungeon_editor_projection_object_anchor_missing:rock-1');
    $this->projector()->project([
      'draft_id' => 'draft-1',
      'placements' => [[
        'placement_id' => 'p-1',
        'origin' => ['q' => 0, 'r' => 0],
        'room' => ['objects' => [[
          'family' => 'obstacle',
          'definition_id' => 'boulder',
          'instance_id' => 'rock-1',
        ]]],
      ]],
    ]);
  }

}
