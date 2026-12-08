<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\CreatePairedDistrictStairsTool;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * Tests matching five-foot stair runs across adjacent district levels.
 *
 * @group dungeoncrawler_content
 */
final class PairedDistrictStairsToolTest extends UnitTestCase {

  public function testCreatesComplementaryStairProfilesOnSharedH3Cells(): void {
    $fixture = $this->stairFixture();
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertSame($fixture['h3_cells'], $result['h3_cells']);
    $this->assertSame(0, $result['upper']['level_id']);
    $this->assertSame(-1, $result['lower']['level_id']);
    $this->assertSame('upper-stairs-version', $result['upper']['version_id']);
    $this->assertSame('lower-stairs-version', $result['lower']['version_id']);
    $this->assertSame('retarget_room_placement', $result['upper']['command_plan']['steps'][0]['command_type']);
    $this->assertSame('retarget_room_placement', $result['lower']['command_plan']['steps'][0]['command_type']);
  }

  public function testRejectsStairPathOutsideDungeonOriginCell(): void {
    $fixture = $this->stairFixture(TRUE);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('paired_stair_dungeon_cell_mismatch');

    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  /**
   * @return array<string, mixed>
   */
  private function stairFixture(bool $mismatched_origin = FALSE): array {
    $initial_cell = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $parent = H3SpatialHelper::h3CellParent($initial_cell, H3SpatialHelper::DISTRICT_RESOLUTION);
    $centre = H3SpatialHelper::h3CellCenter($parent);
    $anchor = H3SpatialHelper::latLngToH3Index(
      $centre['latitude'],
      $centre['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $h3_cells = [];
    $local_hexes = [];
    for ($q = 0; $q < 5; $q++) {
      $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
      $this->assertSame($parent, H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION));
      $h3_cells[] = $cell;
      $local_hexes[] = H3SpatialHelper::h3CellOffset($anchor, $cell);
    }

    $upper_room = $this->groundRoom('upper-room', $anchor, $local_hexes);
    $lower_room = $this->groundRoom('lower-room', $anchor, $local_hexes);
    $upper_placement = $this->groundPlacement('upper-ground', 'upper-room', 'upper-version');
    $lower_placement = $this->groundPlacement('lower-ground', 'lower-room', 'lower-version');
    $upper_origin_cell = $mismatched_origin
      ? H3SpatialHelper::latLngToH3Index(0, 0, H3SpatialHelper::DISTRICT_RESOLUTION)
      : $parent;
    $upper_draft = $this->draft('upper-draft', 'upper-district', 0, $upper_origin_cell);
    $lower_draft = $this->draft('lower-draft', 'lower-district', -1, $parent);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('getDraft')->willReturnMap([
      ['upper-draft', $upper_draft],
      ['lower-draft', $lower_draft],
    ]);
    $editor->method('describe')->willReturnMap([
      ['upper-draft', $this->model($upper_placement, $local_hexes)],
      ['lower-draft', $this->model($lower_placement, $local_hexes)],
    ]);
    $editor->method('roomVersion')->willReturnMap([
      ['upper-version', $upper_room],
      ['lower-version', $lower_room],
    ]);
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    if (!$mismatched_origin) {
      $rooms->expects($this->once())
        ->method('createPairedSlopeSets')
        ->with(
          'upper-room',
          $this->profile($local_hexes, 0),
          'lower-room',
          $this->profile($local_hexes, 20),
          'Paired five-foot stairs between adjacent world levels.',
        )
        ->willReturn([
          'upper' => ['version_id' => 'upper-stairs-version'],
          'lower' => ['version_id' => 'lower-stairs-version'],
        ]);
    }
    $context = new DungeonEditorGmToolContext(
      'upper-draft',
      'editing',
      $editor,
      $this->createMock(CanonicalDefinitionService::class),
    );
    return [
      'tool' => new CreatePairedDistrictStairsTool($rooms),
      'context' => $context,
      'arguments' => [
        'other_district_draft_id' => 'lower-draft',
        'current_ground_placement_id' => 'upper-ground',
        'other_ground_placement_id' => 'lower-ground',
        'h3_cells' => $h3_cells,
      ],
      'h3_cells' => $h3_cells,
    ];
  }

  private function groundRoom(string $room_id, string $anchor, array $local_hexes): array {
    return [
      'room_id' => $room_id,
      'metadata' => ['district_footprint_anchor' => $anchor],
      'hexes' => array_map(static fn(array $hex): array => $hex + [
        'terrain_type' => 'dirt',
        'elevation_ft' => 0,
      ], $local_hexes),
    ];
  }

  private function groundPlacement(string $placement_id, string $room_id, string $version_id): array {
    return [
      'placement_id' => $placement_id,
      'room_id' => $room_id,
      'version_id' => $version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'resolved' => TRUE,
      'label' => $room_id,
    ];
  }

  private function draft(string $draft_id, string $dungeon_id, int $level_id, string $origin_cell): array {
    $origin = H3SpatialHelper::h3CellCenter($origin_cell);
    return [
      'draft_id' => $draft_id,
      'revision' => 3,
      'status' => 'active',
      'dungeon' => [
        'dungeon_id' => $dungeon_id,
        'kind' => 'district',
        'metadata' => [
          'world_id' => 'Forseti',
          'level_id' => $level_id,
          'h3_origin' => ['latitude' => $origin['latitude'], 'longitude' => $origin['longitude']],
        ],
      ],
    ];
  }

  private function model(array $placement, array $local_hexes): array {
    $occupancy = [];
    foreach ($local_hexes as $hex) {
      $occupancy[RoomPlacementTransformer::hexKey($hex)] = [$placement['placement_id']];
    }
    return [
      'placements' => [$placement],
      'occupancy' => $occupancy,
    ];
  }

  private function profile(array $hexes, int $first_elevation): array {
    $profile = [];
    foreach ($hexes as $index => $hex) {
      $profile[] = $hex + ['elevation_ft' => $first_elevation - (5 * $index)];
    }
    return $profile;
  }

}
