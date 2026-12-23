<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\CreatePairedDistrictStairsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\RepairDistrictLevelTransitionTool;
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
    $this->assertCount(2, $result['connector_ids']);
  }

  public function testRejectsStairPathOutsideDungeonOriginCell(): void {
    $fixture = $this->stairFixture(TRUE);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('paired_stair_dungeon_cell_mismatch');

    $fixture['tool']->execute($fixture['arguments'], $fixture['context']);
  }

  public function testCreatesDirectionalConnectorsForDistinctLayerH3Paths(): void {
    $fixture = $this->stairFixture(FALSE, TRUE);
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertNotSame($fixture['h3_cells'], $fixture['other_h3_cells']);
    $this->assertSame($fixture['other_h3_cells'], $result['other_h3_cells']);
    $this->assertSame(['down', 'up'], $result['connector_ids']);
  }

  public function testCreatesBaseAndRoomStairProfilesWhenOneDistrictUsesBaseGround(): void {
    $fixture = $this->stairFixture(FALSE, FALSE, 'upper');
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertSame('', $result['upper']['version_id']);
    $this->assertSame(5, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame('lower-stairs-version', $result['lower']['version_id']);
    $this->assertSame('retarget_room_placement', $result['lower']['command_plan']['steps'][0]['command_type']);
    $this->assertSame(1, $result['lower']['applied_command_plan']['applied_count']);
    $this->assertCount(2, $result['connector_ids']);
  }

  public function testLeavesAlreadyAuthoredStairsUnchanged(): void {
    $fixture = $this->stairFixture(FALSE, FALSE, '', TRUE);
    $result = $fixture['tool']->execute($fixture['arguments'], $fixture['context']);

    $this->assertSame('upper-version', $result['upper']['version_id']);
    $this->assertSame('lower-version', $result['lower']['version_id']);
    $this->assertSame(0, $result['upper']['applied_command_plan']['applied_count']);
    $this->assertSame(0, $result['lower']['applied_command_plan']['applied_count']);
  }

  public function testRepairsOnlyTheMissingDistrictLevel(): void {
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
    for ($q = 0; $q < 1; $q++) {
      $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
      $h3_cells[] = $cell;
      $local_hexes[] = H3SpatialHelper::h3CellOffset($anchor, $cell);
    }
    $upper_room = $this->groundRoom('upper-room', $anchor, $local_hexes);
    foreach ($upper_room['hexes'] as $index => &$hex) {
      $hex['terrain_type'] = 'stairs';
      $hex['elevation_ft'] = -5 * $index;
    }
    unset($hex);
    $lower_room = $this->groundRoom('lower-room', $anchor, $local_hexes);
    $upper_placement = $this->groundPlacement('upper-ground', 'upper-room', 'upper-version');
    $lower_placement = $this->groundPlacement('lower-ground', 'lower-room', 'lower-version');
    $upper_draft = $this->draft('upper-draft', 'upper-district', 0, $parent);
    $lower_draft = $this->draft('lower-draft', 'lower-district', -1, $parent);
    $upper_draft['dungeon']['room_placements'] = [$upper_placement];
    $lower_draft['dungeon']['room_placements'] = [$lower_placement];
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('latestAccessibleDraftId')->with('upper-district')->willReturn('upper-draft');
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
    $lower_after = $lower_draft;
    $lower_after['revision']++;
    $editor->expects($this->once())
      ->method('applyCommand')
      ->with('lower-draft', $this->callback(static fn(array $command): bool =>
        ($command['type'] ?? '') === 'retarget_room_placement'
          && ($command['payload']['version_id'] ?? '') === 'lower-stairs-version'
      ))
      ->willReturn(['draft' => $lower_after, 'result_revision' => 4]);
    $editor->method('validateDraft')->with('lower-draft', 'editing')->willReturn(['is_valid' => TRUE]);
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $expected_profile = $this->profile($local_hexes, 20);
    $rooms->expects($this->once())
      ->method('createLevelTransitionSet')
      ->with('lower-room', $expected_profile, 'Repaired canonical stairs for the adjacent district level.')
      ->willReturn([
        'version_id' => 'lower-stairs-version',
        'version' => '1.1.0',
      ]);
    $context = new DungeonEditorGmToolContext(
      'lower-draft',
      'editing',
      $editor,
      $this->createMock(CanonicalDefinitionService::class),
    );

    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('00000002-0000-4000-8000-000000000002');
    $result = (new RepairDistrictLevelTransitionTool($rooms, $uuid))->execute([
      'other_district_id' => 'upper-district',
      'ground_placement_id' => 'lower-ground',
      'h3_cells' => $h3_cells,
    ], $context);

    $this->assertSame('lower-stairs-version', $result['version_id']);
    $this->assertSame('retarget_room_placement', $result['command_plan']['steps'][0]['command_type']);
    $this->assertSame(4, $result['final_revision']);
    $this->assertTrue($result['validated_after_repair']);
  }

  /**
   * @return array<string, mixed>
   */
  private function stairFixture(bool $mismatched_origin = FALSE, bool $distinct_lower_path = FALSE, string $base_side = '', bool $already_authored = FALSE): array {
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
    $other_h3_cells = $h3_cells;
    $other_local_hexes = $local_hexes;
    if ($distinct_lower_path) {
      $other_h3_cells = [];
      $other_local_hexes = [];
      for ($q = 5; $q < 10; $q++) {
        $cell = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
        $this->assertSame($parent, H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION));
        $other_h3_cells[] = $cell;
        $other_local_hexes[] = H3SpatialHelper::h3CellOffset($anchor, $cell);
      }
    }

    $upper_room = $this->groundRoom('upper-room', $anchor, $local_hexes);
    $lower_room = $this->groundRoom('lower-room', $anchor, $other_local_hexes);
    if ($already_authored) {
      foreach ($upper_room['hexes'] as $index => &$hex) {
        $hex['terrain_type'] = 'stairs';
        $hex['elevation_ft'] = -5 * $index;
      }
      unset($hex);
      foreach ($lower_room['hexes'] as $index => &$hex) {
        $hex['terrain_type'] = 'stairs';
        $hex['elevation_ft'] = 20 - (5 * $index);
      }
      unset($hex);
    }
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
    $upper_model = $base_side === 'upper'
      ? $this->model($upper_placement, $local_hexes, $local_hexes)
      : $this->model($upper_placement, $local_hexes);
    $lower_model = $base_side === 'lower'
      ? $this->model($lower_placement, $other_local_hexes, $other_local_hexes)
      : $this->model($lower_placement, $other_local_hexes);
    $editor->method('describe')->willReturnMap([
      ['upper-draft', $upper_model],
      ['lower-draft', $lower_model],
    ]);
    $editor->method('roomVersion')->willReturnMap([
      ['upper-version', $upper_room],
      ['lower-version', $lower_room],
    ]);
    $apply_count = $mismatched_origin || $already_authored ? 0 : ($base_side === 'upper' ? 6 : 2);
    $editor->expects($this->exactly($apply_count))
      ->method('applyCommand')
      ->willReturnCallback(static fn(string $draft_id): array => ['result_revision' => 4]);
    $rooms = $this->createMock(CanonicalRoomBuildService::class);
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    if (!$mismatched_origin) {
      if ($base_side === 'upper') {
        $rooms->expects($this->once())
          ->method('createSlopeSet')
          ->with(
            'lower-room',
            $this->profile($other_local_hexes, 20),
            'Paired five-foot stairs between adjacent world levels.',
          )
          ->willReturn(['version_id' => 'lower-stairs-version']);
      }
      elseif (!$already_authored) {
        $rooms->expects($this->once())
          ->method('createPairedSlopeSets')
          ->with(
            'upper-room',
            $this->profile($local_hexes, 0),
            'lower-room',
            $this->profile($other_local_hexes, 20),
            'Paired five-foot stairs between adjacent world levels.',
          )
          ->willReturn([
            'upper' => ['version_id' => 'upper-stairs-version'],
            'lower' => ['version_id' => 'lower-stairs-version'],
          ]);
      }
      $connectors->expects($this->once())
        ->method('saveCanonicalConnectors')
        ->with($this->callback(static function (array $payloads) use ($h3_cells, $other_h3_cells): bool {
          if (count($payloads) !== 2) {
            return FALSE;
          }
          foreach ($payloads as $payload) {
            if (($payload['kind'] ?? NULL) !== 'stairs'
              || ($payload['direction'] ?? NULL) !== 'one_way'
              || !is_int($payload['from_level_id'] ?? NULL)
              || !is_int($payload['to_level_id'] ?? NULL)) {
              return FALSE;
            }
          }
          return $payloads[0]['from_h3_index_res14'] === $h3_cells[2]
            && $payloads[0]['to_h3_index_res14'] === $other_h3_cells[2]
            && $payloads[1]['from_h3_index_res14'] === $other_h3_cells[2]
            && $payloads[1]['to_h3_index_res14'] === $h3_cells[2];
        }))
        ->willReturn(['down', 'up']);
    }
    $context = new DungeonEditorGmToolContext(
      'upper-draft',
      'editing',
      $editor,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('00000003-0000-4000-8000-000000000003');
    return [
      'tool' => new CreatePairedDistrictStairsTool(
        $rooms,
        $connectors,
        $uuid,
      ),
      'context' => $context,
      'arguments' => [
        'other_district_draft_id' => 'lower-draft',
        ...($base_side === 'upper' ? [] : ['current_ground_placement_id' => 'upper-ground']),
        ...($base_side === 'lower' ? [] : ['other_ground_placement_id' => 'lower-ground']),
        'h3_cells' => $h3_cells,
        ...($distinct_lower_path ? ['other_h3_cells' => $other_h3_cells] : []),
      ],
      'h3_cells' => $h3_cells,
      'other_h3_cells' => $other_h3_cells,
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

  private function model(array $placement, array $local_hexes, ?array $base_hexes = NULL): array {
    $occupancy = [];
    foreach ($local_hexes as $hex) {
      $occupancy[RoomPlacementTransformer::hexKey($hex)] = [$placement['placement_id']];
    }
    return [
      'placements' => [$placement],
      'occupancy' => $occupancy,
      'base_hexes' => $base_hexes === NULL ? [] : array_map(
        static fn(array $hex): array => $hex + ['terrain_type' => 'dirt', 'elevation_ft' => 0],
        $base_hexes,
      ),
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
