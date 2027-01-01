<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\TargetEffectProjectionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * Tests hex passability and terrain resolution.
 *
 * Regression cover: hex payloads carry `terrain_type`, never `terrain`.
 * Reading the wrong key made every hex in the game resolve as impassable,
 * which rejected every NPC stride and burned each actor's whole turn.
 *
 * @group dungeoncrawler_content
 * @group movement
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\MovementResolverService
 */
class MovementResolverServiceTest extends UnitTestCase {

  protected MovementResolverService $resolver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->resolver = new MovementResolverService(new HexUtilityService());
  }

  /**
   * Build a dungeon payload shaped like live room layout data.
   */
  protected function dungeonWithHexes(array $hexes): array {
    return [
      'active_room_id' => 'test_room',
      'rooms' => [
        'test_room' => ['hexes' => $hexes],
      ],
    ];
  }

  /**
   * Hex payload using the canonical live key name.
   */
  protected function hex(int $q, int $r, string $terrain_type = 'stone_floor'): array {
    return [
      'q' => $q,
      'r' => $r,
      'terrain_type' => $terrain_type,
      'elevation_ft' => 0,
      'objects' => [],
    ];
  }

  /**
   * Objects on a hex control whether it can be entered.
   */
  public function testHexObjectsControlPassability(): void {
    $hex = $this->hex(0, 0);
    $hex['passable'] = TRUE;
    $hex['objects'] = [['category' => 'door', 'passable' => FALSE]];
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $this->dungeonWithHexes([$hex])));

    $hex['objects'][0]['passable'] = TRUE;
    $hex['objects'][] = ['category' => 'barrier', 'blocks_movement' => TRUE];
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $this->dungeonWithHexes([$hex])));

    $hex['objects'][1]['blocks_movement'] = FALSE;
    $this->assertTrue($this->resolver->isPassable(['q' => 0, 'r' => 0], $this->dungeonWithHexes([$hex])));
  }

  public function testImpassableTerrainCannotBeOverriddenByPassableFlag(): void {
    $hex = $this->hex(0, 0, 'wall');
    $hex['passable'] = TRUE;

    $this->assertFalse(
      $this->resolver->isPassable(['q' => 0, 'r' => 0], $this->dungeonWithHexes([$hex])),
    );
  }

  public function testMorphPolicySuppliesFlightSpeed(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 47,
      'definition_id' => 'spell-wild-morph',
      'value_payload' => [
        'kind' => 'temporary_grant_set',
        'condition_names' => ['Soaring Shape'],
        'fly_speed_ft' => 30,
      ],
    ]]);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $resolver = new MovementResolverService(
      new HexUtilityService(),
      NULL,
      $modifier
    );

    $this->assertSame(30, $resolver->getCreatureSpeed([
      'entity_id' => 'druid',
      'entity_ref' => json_encode([
        'speeds' => [],
      ]),
    ], 'fly'));
  }

  public function testBelievedTerrainIllusionAddsDifficultTerrainCost(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 52,
      'effect_instance_id' => 'eff_warped',
      'value_payload' => [
        'kind' => 'terrain_illusion',
        'difficult_terrain' => TRUE,
      ],
    ]]);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $resolver = new MovementResolverService(
      new HexUtilityService(),
      NULL,
      $modifier
    );
    $scope = $this->dungeonWithHexes([
      $this->hex(1, 0),
    ]);
    $scope['participant'] = [
      'entity_id' => 'observer',
      'entity_ref' => '{}',
    ];
    $scope['game_state'] = [];

    $cost = $resolver->calculateMovementCost(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      $scope
    );

    $this->assertSame(10, $cost['cost']);
    $this->assertSame('difficult', $cost['terrain_type']);
  }

  /**
   * Selects the target or the nearest passable, unoccupied room hex.
   */
  public function testClosestAvailableHex(): void {
    $target = ['q' => 0, 'r' => 0];
    $dungeon = $this->dungeonWithHexes([
      $this->hex(3, 0), $this->hex(1, 0, 'wall'),
      $this->hex(0, 1), $this->hex(-1, 0), $this->hex(0, 0),
    ]);
    $this->assertSame($target, $this->resolver->findClosestAvailableHex($target, $dungeon, []));
    $this->assertSame(
      ['q' => -1, 'r' => 0],
      $this->resolver->findClosestAvailableHex($target, $dungeon, [$target])
    );
    $this->assertSame(
      ['q' => 0, 'r' => 1],
      $this->resolver->findClosestAvailableHex($target, $dungeon, [$target, ['q' => -1, 'r' => 0]])
    );
    $this->assertNull($this->resolver->findClosestAvailableHex($target, $dungeon, [
      $target, ['q' => -1, 'r' => 0], ['q' => 0, 'r' => 1], ['q' => 3, 'r' => 0],
    ]));
  }

  /**
   * Fixed obstacle footprints use the same passability rules as movement.
   */
  public function testClosestAvailableHexAvoidsFixedObstacleFootprint(): void {
    $dungeon = $this->dungeonWithHexes([$this->hex(0, 0), $this->hex(1, 0), $this->hex(0, 1)]);
    $dungeon['rooms']['test_room']['obstacles'] = [[
      'position' => ['q' => 0, 'r' => 0],
      'orientation' => 0,
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'definition_snapshot' => [
        'payload' => [
          'movable' => FALSE,
          'movement' => ['blocks_movement' => TRUE],
        ],
      ],
    ]];
    $scope = $this->resolver->buildMovementScope($dungeon);
    $this->assertSame(['q' => 0, 'r' => 1], $this->resolver->findClosestAvailableHex(['q' => 0, 'r' => 0], $scope, []));
  }

  public function testClosestAvailableHexFitsTheEntireRotatedFootprint(): void {
    $room = $this->dungeonWithHexes([
      $this->hex(0, 0), $this->hex(1, 0), $this->hex(0, 1),
      $this->hex(1, 1), $this->hex(2, 0, 'wall'),
    ]);
    $footprint = [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]];
    $target = ['q' => 0, 'r' => 0];
    $this->assertSame($target, $this->resolver->findClosestAvailableHex($target, $room, [], $footprint));
    $this->assertSame(
      ['q' => 0, 'r' => 1],
      $this->resolver->findClosestAvailableHex($target, $room, [['q' => 1, 'r' => 0]], $footprint)
    );
    $this->assertSame(
      $target,
      $this->resolver->findClosestAvailableHex($target, $room, [['q' => 1, 'r' => 0]], $footprint, 1)
    );
    $this->assertNull($this->resolver->findClosestAvailableHex($target, $room, [
      ['q' => 1, 'r' => 0], ['q' => 1, 'r' => 1],
    ], $footprint));
  }

  public function testClosestAvailableHexRejectsDuplicateFootprintOffsets(): void {
    $this->expectExceptionMessage('Hex placement footprint contains duplicate coordinates: 0:0');
    $this->resolver->findClosestAvailableHex(
      ['q' => 0, 'r' => 0],
      $this->dungeonWithHexes([$this->hex(0, 0)]),
      [],
      [['q' => 0, 'r' => 0], ['q' => 0, 'r' => 0]],
    );
  }

  /**
   * Duplicate room coordinates cannot be used to select a placement.
   */
  public function testClosestAvailableHexRejectsAmbiguousRoomHexes(): void {
    $this->expectExceptionMessage('Hex placement scope contains duplicate coordinates: 0:0');
    $this->resolver->findClosestAvailableHex(['q' => 0, 'r' => 0], $this->dungeonWithHexes([
      $this->hex(0, 0), $this->hex(0, 0, 'wall'),
    ]), []);
  }

  /**
   * Invalid occupancy cannot be mistaken for an available cell.
   */
  public function testClosestAvailableHexRejectsMalformedOccupancy(): void {
    $this->expectExceptionMessage('Hex placement occupancy requires integer q and r.');
    $this->resolver->findClosestAvailableHex(['q' => 0, 'r' => 0], $this->dungeonWithHexes([
      $this->hex(0, 0),
    ]), [['q' => '0', 'r' => 0]]);
  }

  /**
   * Builds one complete authorized level for movement-owner qualification.
   */
  protected function levelMovementFixture(): array {
    return [
      [
        'campaign_id' => 42,
        'dungeon_instance_id' => 'district-instance',
        'level_instance_id' => 'ground-level',
        'frame_id' => H3SpatialHelper::LOCAL_FIVE_FOOT_FRAME,
      ],
      [
        [
          'room_id' => 'outer',
          'placement' => ['origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0],
          'room' => [
            'hexes' => [
              $this->hex(0, 0), $this->hex(1, 0),
              $this->hex(1, 1), $this->hex(2, 0),
            ],
          ],
        ],
        [
          'room_id' => 'inner',
          'placement' => ['origin' => ['q' => 1, 'r' => 0], 'rotation_steps' => 1],
          'room' => [
            'hexes' => [
              $this->hex(0, 0), $this->hex(1, 0, 'wall'),
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * Tests owner selection and terrain through a rotated nested room boundary.
   */
  public function testLevelMovementResolvesNestedRoomAndRotatedTerrain(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $scope = $this->resolver->buildLevelMovementScope($context, $rooms);
    $this->assertSame([
      'room_id' => 'outer',
      'local_hex' => ['q' => 0, 'r' => 0],
      'passable' => TRUE,
    ], $this->resolver->resolveLevelMovementDestination(['q' => 0, 'r' => 0], $scope));
    $this->assertSame([
      'room_id' => 'inner',
      'local_hex' => ['q' => 0, 'r' => 0],
      'passable' => TRUE,
    ], $this->resolver->resolveLevelMovementDestination(['q' => 1, 'r' => 0], $scope));
    $this->assertSame([
      'room_id' => 'inner',
      'local_hex' => ['q' => 1, 'r' => 0],
      'passable' => FALSE,
    ], $this->resolver->resolveLevelMovementDestination(['q' => 1, 'r' => 1], $scope));
    $this->assertSame([
      'room_id' => 'outer',
      'local_hex' => ['q' => 2, 'r' => 0],
      'passable' => TRUE,
    ], $this->resolver->resolveLevelMovementDestination(['q' => 2, 'r' => 0], $scope));
    $this->assertNull($this->resolver->resolveLevelMovementDestination(['q' => 9, 'r' => 9], $scope));
  }

  public function testLevelMovementUsesStandardTerrainRulesAcrossRoomBoundary(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $rooms[1]['room']['hexes'][0]['terrain_type'] = 'rubble';
    $scope = $this->resolver->buildLevelMovementScope($context, $rooms);
    $ground = ['q' => 0, 'r' => 0];
    $room = ['q' => 1, 'r' => 0];
    $wall = ['q' => 1, 'r' => 1];

    $this->assertTrue($this->resolver->isPassable($ground, $scope));
    $this->assertTrue($this->resolver->isPassable($room, $scope));
    $this->assertFalse($this->resolver->isPassable($wall, $scope));
    $this->assertFalse($this->resolver->isPassable(['q' => 9, 'r' => 9], $scope));
    $this->assertTrue($this->resolver->isDifficultTerrain($room, $scope));
    $this->assertSame(10, $this->resolver->calculateMovementCost($ground, $room, $scope)['cost']);
    $this->assertSame(5, $this->resolver->calculateMovementCost($room, $ground, $scope)['cost']);
  }

  public function testLevelMovementAppliesTerrainEffectsAtRoomLocalHex(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->expects($this->once())
      ->method('activeTargetEffects')
      ->with('hex', '0:0')
      ->willReturn([[
        'value_payload' => ['kind' => 'terrain_overlay', 'difficult_terrain' => TRUE],
      ]]);
    $resolver = new MovementResolverService(new HexUtilityService(), new TargetEffectProjectionService($lifecycle));
    $scope = $resolver->buildLevelMovementScope($context, $rooms);
    $this->assertSame(10, $resolver->calculateMovementCost(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      $scope
    )['cost']);
  }

  public function testNativeScopeUsesIndexedCoordinatesAndFullRoomOwnership(): void {
    [, $rooms] = $this->levelMovementFixture();
    $outer = $rooms[0]['room'];
    $outer['room_id'] = 'outer';
    foreach ($outer['hexes'] as $index => &$hex) {
      $hex['h3_index_res14'] = 'cell-' . $index;
    }
    unset($hex);
    $inner = $rooms[1]['room'];
    $inner['room_id'] = 'inner';
    $inner['hexes'][0]['h3_index_res14'] = 'cell-1';
    $inner['hexes'][0]['terrain_type'] = 'rubble';
    $inner['hexes'][1]['h3_index_res14'] = 'cell-2';
    $neighbor = [
      'room_id' => 'neighbor',
      'hexes' => [$this->hex(0, 0) + ['h3_index_res14' => 'cell-4']],
    ];
    $scope = $this->resolver->buildNativeH3MovementScope([
      'room_dungeons' => ['outer' => 'site', 'inner' => 'site', 'neighbor' => 'neighbor-site'],
      'cells_by_room' => [
        'outer' => ['cell-1' => '1:0:1:0'],
        'inner' => ['cell-1' => '1:0:1:0'],
        'neighbor' => ['cell-4' => '2:0:2:0'],
      ],
    ], [$outer, $inner, $neighbor]);

    $this->assertSame([
      'room_id' => 'inner',
      'local_hex' => ['q' => 0, 'r' => 0],
      'passable' => TRUE,
      'h3_index_res14' => 'cell-1',
      'dungeon_id' => 'site',
    ], $this->resolver->resolveLevelMovementDestination(['q' => 1, 'r' => 0], $scope));
    $this->assertSame([
      'room_id' => 'neighbor',
      'local_hex' => ['q' => 0, 'r' => 0],
      'passable' => TRUE,
      'h3_index_res14' => 'cell-4',
      'dungeon_id' => 'neighbor-site',
    ], $this->resolver->resolveLevelMovementDestination(['q' => 2, 'r' => 0], $scope));
    $this->assertSame(10, $this->resolver->calculateMovementCost(['q' => 2, 'r' => 0], ['q' => 1, 'r' => 0], $scope)['cost']);
    $this->assertSame(['cost' => 10, 'new_diagonal_count' => 0], $this->resolver->calculateMovementPathCost(
      [['q' => 2, 'r' => 0], ['q' => 1, 'r' => 0]],
      ['q' => 2, 'r' => 0],
      ['q' => 1, 'r' => 0],
      $scope,
      10,
    ));
    $this->assertFalse($this->resolver->isPassable(['q' => 9, 'r' => 9], $scope));
  }

  public function testNativeIndexedMovementAppliesHexEffects(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->expects($this->once())
      ->method('activeTargetEffects')
      ->with('hex', '0:0')
      ->willReturn([[
        'value_payload' => ['kind' => 'terrain_overlay', 'difficult_terrain' => TRUE],
      ]]);
    $resolver = new MovementResolverService(new HexUtilityService(), new TargetEffectProjectionService($lifecycle));
    $room = ['room_id' => 'room', 'hexes' => [
      $this->hex(0, 0) + ['h3_index_res14' => 'cell-1'],
    ]];
    $scope = $resolver->buildNativeH3MovementScope(['room_dungeons' => ['room' => 'site'], 'cells_by_room' => [
      'room' => ['cell-1' => '1:0:1:0'],
    ]], [$room]);

    $this->assertSame(10, $resolver->calculateMovementCost(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      $scope
    )['cost']);
  }

  /**
   * Native movement chooses a frame without rewriting the indexed scope.
   */
  public function testNativeMovementUsesRequestedFrameWithoutChangingScope(): void {
    $rooms = [
      [
        'room_id' => 'room',
        'hexes' => [$this->hex(0, 0) + ['h3_index_res14' => 'cell-1']],
      ],
    ];
    $native = [
      'display_resolution' => 14,
      'room_dungeons' => ['room' => 'site'],
      'cells_by_room' => ['room' => ['cell-1' => '-5:7:1:-2']],
    ];
    $original = $native;
    $level = $this->resolver->buildNativeH3MovementScope($native, $rooms);
    $tactical = $this->resolver->buildNativeH3MovementScope($native, $rooms, TRUE);
    $this->assertSame('cell-1', $this->resolver->resolveLevelMovementDestination(['q' => -5, 'r' => 7], $level)['h3_index_res14']);
    $this->assertSame('cell-1', $this->resolver->resolveLevelMovementDestination(['q' => 1, 'r' => -2], $tactical)['h3_index_res14']);
    $this->assertNull($this->resolver->resolveLevelMovementDestination(['q' => -5, 'r' => 7], $tactical));
    $this->assertSame($original, $native);
    $native['cells_by_room']['room']['cell-1'] = '-5:7:invalid:-2';
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('invalid coordinates');
    $this->resolver->buildNativeH3MovementScope($native, $rooms, TRUE);
  }

  public function testNativeDistrictRouteFindsDetourAroundBlockedHex(): void {
    $room = ['room_id' => 'district', 'hexes' => []];
    $cells = [];
    for ($q = -50; $q < 50; $q++) {
      for ($r = -50; $r < 50; $r++) {
        $id = "cell-$q:$r";
        $hex = $this->hex($q, $r) + ['h3_index_res14' => $id];
        if ($q === 20 && $r === 0) {
          $hex['objects'] = [['category' => 'door', 'passable' => FALSE]];
        }
        $room['hexes'][] = $hex;
        $cells[$id] = "$q:$r:$q:$r";
      }
    }
    $scope = $this->resolver->buildNativeH3MovementScope(['room_dungeons' => ['district' => 'site'], 'cells_by_room' => ['district' => $cells]], [$room]);
    $route = $this->resolver->findMovementPath(['q' => 0, 'r' => 0], ['q' => 40, 'r' => 0], $scope, 205);

    $this->assertSame(205, $route['cost']);
    $this->assertCount(42, $route['path']);
    $this->assertNotContains(['q' => 20, 'r' => 0], $route['path']);
  }

  /**
   * Objects on any overlapping representation of a cell block movement.
   */
  public function testNativeScopeHonorsOverlappingHexObjects(): void {
    $outer = ['room_id' => 'outer', 'hexes' => [
      array_replace($this->hex(0, 0), ['h3_index_res14' => 'cell-1', 'objects' => [
        ['category' => 'door', 'passable' => FALSE],
      ]]),
      $this->hex(1, 0) + ['h3_index_res14' => 'cell-2'],
    ]];
    $inner = ['room_id' => 'inner', 'hexes' => [
      $this->hex(0, 0) + ['h3_index_res14' => 'cell-1'],
    ]];
    $cells = ['room_dungeons' => ['outer' => 'site', 'inner' => 'site'], 'cells_by_room' => [
      'outer' => ['cell-1' => '0:0:0:0'],
      'inner' => ['cell-1' => '0:0:0:0'],
    ]];
    $scope = $this->resolver->buildNativeH3MovementScope($cells, [$outer, $inner]);
    $this->assertSame('inner', $this->resolver->resolveLevelMovementDestination(['q' => 0, 'r' => 0], $scope)['room_id']);
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $scope));
    $outer['hexes'][0]['objects'][0]['passable'] = TRUE;
    $scope = $this->resolver->buildNativeH3MovementScope($cells, [$inner, $outer]);
    $this->assertTrue($this->resolver->isPassable(['q' => 0, 'r' => 0], $scope));
  }

  /**
   * Coordinate frame conflicts must not silently merge different cells.
   */
  public function testNativeScopeRejectsConflictingCellCoordinates(): void {
    $rooms = [
      ['room_id' => 'one', 'hexes' => [$this->hex(0, 0) + ['h3_index_res14' => 'cell-1']]],
      ['room_id' => 'two', 'hexes' => [$this->hex(0, 0) + ['h3_index_res14' => 'cell-2']]],
    ];
    $cells = ['room_dungeons' => ['one' => 'one', 'two' => 'two'], 'cells_by_room' => [
      'one' => ['cell-1' => '0:0:0:0'],
      'two' => ['cell-2' => '0:0:0:0'],
    ]];
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('conflicting H3 cells');
    $this->resolver->buildNativeH3MovementScope($cells, $rooms);
  }

  /**
   * One H3 cell cannot have two positions in the prepared scope.
   */
  public function testNativeScopeRejectsConflictingPositionsForCell(): void {
    $rooms = [
      ['room_id' => 'one', 'hexes' => [$this->hex(0, 0) + ['h3_index_res14' => 'cell-1']]],
      ['room_id' => 'two', 'hexes' => [$this->hex(0, 0) + ['h3_index_res14' => 'cell-1']]],
    ];
    $cells = ['room_dungeons' => ['one' => 'one', 'two' => 'two'], 'cells_by_room' => [
      'one' => ['cell-1' => '0:0:0:0'],
      'two' => ['cell-1' => '1:0:1:0'],
    ]];
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('conflicting coordinates');
    $this->resolver->buildNativeH3MovementScope($cells, $rooms);
  }

  public function testMovementPathCostsEachHexAcrossRoomBoundaries(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $rooms[1]['room']['hexes'][0]['terrain_type'] = 'rubble';
    $scope = $this->resolver->buildLevelMovementScope($context, $rooms);
    $path = [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 2, 'r' => 0]];
    $result = $this->resolver->calculateMovementPathCost($path, $path[0], $path[2], $scope, 15);
    $this->assertSame(['cost' => 15, 'new_diagonal_count' => 0], $result);
    $this->assertSame(['error' => 'Movement path exceeds the movement range.'],
      $this->resolver->calculateMovementPathCost($path, $path[0], $path[2], $scope, 10));
    $this->assertSame(['cost' => 10, 'new_diagonal_count' => 0],
      $this->resolver->calculateMovementPathCost($path, $path[0], $path[2], $scope, 10, 0, 'fly'));
  }

  public function testMovementPathAllowsOnlyFiveFootOrLessElevationBorders(): void {
    $start = $this->hex(0, 0);
    $start['elevation_ft'] = 0;
    $stepFive = $this->hex(1, 0);
    $stepFive['elevation_ft'] = 5;
    $scope = $this->dungeonWithHexes([$start, $stepFive]);
    $this->assertSame(
      [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      $this->resolver->findMovementPath(
        ['q' => 0, 'r' => 0],
        ['q' => 1, 'r' => 0],
        $scope,
        10,
      )['path'] ?? [],
    );

    $stepFive['elevation_ft'] = 15;
    $stepFifteen = $this->hex(2, 0);
    $stepFifteen['elevation_ft'] = 20;
    $scope = $this->dungeonWithHexes([$start, $stepFive, $stepFifteen]);
    $this->assertSame(
      [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 2, 'r' => 0]],
      $this->resolver->findMovementPath(
        ['q' => 0, 'r' => 0],
        ['q' => 2, 'r' => 0],
        $scope,
        20,
      )['path'] ?? [],
    );

    $stepTen = $this->hex(1, 1);
    $stepTen['elevation_ft'] = 10;
    $scope = $this->dungeonWithHexes([$start, $stepTen]);
    $blocked = $this->resolver->findMovementPath(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 1],
      $scope,
      20,
    );
    $this->assertSame('Movement crosses an elevation border greater than 5 ft.', $blocked['error'] ?? NULL);
  }

  public function testMovementPathRejectsInvalidOrBlockedSteps(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $scope = $this->resolver->buildLevelMovementScope($context, $rooms);
    $start = ['q' => 0, 'r' => 0];
    $middle = ['q' => 1, 'r' => 0];
    $end = ['q' => 2, 'r' => 0];
    $this->assertSame(['error' => 'Movement path does not match the actor position and destination.'],
      $this->resolver->calculateMovementPathCost([$middle, $end], $start, $end, $scope, 20));
    $this->assertSame(['error' => 'Movement path contains a non-adjacent step.'],
      $this->resolver->calculateMovementPathCost([$start, $end], $start, $end, $scope, 20));
    $wall = ['q' => 1, 'r' => 1];
    $this->assertSame(['error' => 'Movement path is blocked.'],
      $this->resolver->calculateMovementPathCost([$start, $middle, $wall], $start, $wall, $scope, 20));
    $outside = ['q' => 3, 'r' => 0];
    $this->assertSame(['error' => 'Movement path is blocked.'],
      $this->resolver->calculateMovementPathCost([$start, $middle, $end, $outside], $start, $outside, $scope, 20));
    $this->assertSame(['error' => 'Movement path requires integer q and r coordinates.'],
      $this->resolver->calculateMovementPathCost([$start, ['q' => '1', 'r' => 0]], $start, $middle, $scope, 20));
  }

  /**
   * Routes cannot jump across a closed door or occupied hex.
   */
  public function testFindMovementPathUsesHexStateAndOccupancy(): void {
    $start = $this->hex(0, 0);
    $door = $this->hex(1, 0);
    $door['objects'] = [['category' => 'door', 'passable' => FALSE]];
    $destination = $this->hex(2, 0);
    $from = ['q' => 0, 'r' => 0];
    $to = ['q' => 2, 'r' => 0];
    $scope = $this->dungeonWithHexes([$start, $door, $destination]);
    $this->assertArrayHasKey('error', $this->resolver->findMovementPath($from, $to, $scope, 20));
    $door['objects'][0]['passable'] = TRUE;
    $scope = $this->dungeonWithHexes([$start, $door, $destination]);
    $this->assertArrayHasKey('error', $this->resolver->findMovementPath($from, $to, $scope, 20, [['q' => 1, 'r' => 0]]));
    $this->assertArrayHasKey('error', $this->resolver->findMovementPath($from, $to, $scope, 5));
    $route = $this->resolver->findMovementPath($from, $to, $scope, 10);
    $this->assertSame([$from, ['q' => 1, 'r' => 0], $to], $route['path']);
    $this->assertSame(10, $route['cost']);
  }

  /**
   * Routes use terrain costs rather than selecting the shortest hex count.
   */
  public function testFindMovementPathChoosesLeastCostRoute(): void {
    $scope = $this->dungeonWithHexes([
      $this->hex(0, 0),
      $this->hex(1, 0, 'dense_rubble'),
      $this->hex(2, 0),
      $this->hex(0, 1),
      $this->hex(1, 1),
    ]);
    $from = ['q' => 0, 'r' => 0];
    $to = ['q' => 2, 'r' => 0];
    $route = $this->resolver->findMovementPath($from, $to, $scope, 15);
    $this->assertSame([$from, ['q' => 0, 'r' => 1], ['q' => 1, 'r' => 1], $to], $route['path']);
    $this->assertSame(15, $route['cost']);
    $this->assertArrayHasKey('error', $this->resolver->findMovementPath($from, $to, $scope, 15, [['q' => 0, 'r' => 1]]));
  }

  /**
   * Tests the chosen room's existing obstacle owner remains authoritative.
   */
  public function testLevelMovementUsesInnermostRoomFixedObstacleRules(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $rooms[1]['room']['obstacles'] = [
      [
        'position' => ['q' => 0, 'r' => 0],
        'orientation' => 0,
        'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
        'definition_snapshot' => [
          'payload' => [
            'movable' => FALSE,
            'movement' => ['blocks_movement' => TRUE],
          ],
        ],
      ],
    ];
    $scope = $this->resolver->buildLevelMovementScope($context, $rooms);
    $result = $this->resolver->resolveLevelMovementDestination(['q' => 1, 'r' => 0], $scope);
    $this->assertSame('inner', $result['room_id']);
    $this->assertFalse($result['passable']);
    $this->assertFalse($this->resolver->isPassable(['q' => 1, 'r' => 0], $scope));
    $this->assertTrue($this->resolver->resolveLevelMovementDestination(['q' => 0, 'r' => 0], $scope)['passable']);
  }

  /**
   * Tests equally owned overlaps are rejected instead of guessed.
   */
  public function testLevelMovementRejectsAmbiguousOverlappingRoomOwners(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $rooms[1]['room']['hexes'] = [$this->hex(0, 0), $this->hex(1, 0), $this->hex(2, 0)];
    $scope = $this->resolver->buildLevelMovementScope($context, $rooms);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('overlap without strict containment');
    $this->resolver->resolveLevelMovementDestination(['q' => 1, 'r' => 0], $scope);
  }

  /**
   * Tests matching H3 coordinates do not merge separate level contexts.
   */
  public function testLevelMovementKeepsSameCoordinatesInTheirOwningContext(): void {
    [$context, $rooms] = $this->levelMovementFixture();
    $first = $this->resolver->buildLevelMovementScope($context, $rooms);
    $other_context = array_replace($context, ['dungeon_instance_id' => 'other-district']);
    $other_rooms = [$rooms[0]];
    $other_rooms[0]['room_id'] = 'other-ground';
    $other_rooms[0]['room']['hexes'][0]['terrain_type'] = 'wall';
    $second = $this->resolver->buildLevelMovementScope($other_context, $other_rooms);
    $this->assertSame($context, $first['context']);
    $this->assertSame($other_context, $second['context']);
    $this->assertTrue($this->resolver->resolveLevelMovementDestination(['q' => 0, 'r' => 0], $first)['passable']);
    $destination = $this->resolver->resolveLevelMovementDestination(['q' => 0, 'r' => 0], $second);
    $this->assertSame('other-ground', $destination['room_id']);
    $this->assertFalse($destination['passable']);
  }

  /**
   * Floor terrain observed in live data must be walkable.
   *
   * @covers ::isPassable
   * @dataProvider walkableTerrainProvider
   */
  public function testFloorTerrainIsPassable(string $terrain_type): void {
    $dungeon = $this->dungeonWithHexes([$this->hex(0, 0, $terrain_type)]);
    $this->assertTrue(
      $this->resolver->isPassable(['q' => 0, 'r' => 0], $dungeon),
      sprintf('Terrain "%s" must be passable.', $terrain_type)
    );
  }

  /**
   * Terrain types present in live room layout data.
   */
  public static function walkableTerrainProvider(): array {
    return [
      ['cobblestone'],
      ['stone_floor'],
      ['wooden_floor'],
      ['water'],
      ['packed_dirt'],
      ['lava_hazard'],
      ['stairs'],
      ['stairs_up'],
      ['stairs_down'],
    ];
  }

  /**
   * A three-cell stair run keeps the gap cell unavailable to movement.
   *
   * @covers ::isPassable
   */
  public function testThreeHexStairRunPassability(): void {
    $dungeon = $this->dungeonWithHexes([
      $this->hex(0, 0, 'stairs'),
      $this->hex(1, 0, 'noplatform'),
      $this->hex(2, 0, 'stairs'),
    ]);

    $this->assertTrue($this->resolver->isPassable(['q' => 0, 'r' => 0], $dungeon));
    $this->assertFalse($this->resolver->isPassable(['q' => 1, 'r' => 0], $dungeon));
    $this->assertTrue($this->resolver->isPassable(['q' => 2, 'r' => 0], $dungeon));
  }

  /**
   * Hexes omitted from the room set are walls.
   *
   * @covers ::isPassable
   */
  public function testHexOutsideRoomSetIsImpassable(): void {
    $dungeon = $this->dungeonWithHexes([$this->hex(0, 0)]);
    $this->assertFalse($this->resolver->isPassable(['q' => 9, 'r' => 9], $dungeon));
  }

  /**
   * Explicitly solid terrain blocks movement.
   *
   * @covers ::isPassable
   */
  public function testSolidTerrainIsImpassable(): void {
    $dungeon = $this->dungeonWithHexes([$this->hex(0, 0, 'wall')]);
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $dungeon));
  }

  /**
   * Open air marks a 20-foot-or-greater drop, not a walkable surface.
   *
   * @covers ::isPassable
   */
  public function testOpenAirIsImpassableToOrdinaryMovement(): void {
    $dungeon = $this->dungeonWithHexes([$this->hex(0, 0, 'open_air')]);
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $dungeon));
  }

  /**
   * @covers ::resolveCreatureReachFeet
   */
  public function testReachBonusExtendsCanonicalMeleeReach(): void {
    $participant = ['entity_ref' => json_encode(['size' => 'medium'])];

    $this->assertSame(5, $this->resolver->resolveCreatureReachFeet($participant));
    $this->assertSame(
      10,
      $this->resolver->resolveCreatureReachFeet($participant, ['type' => 'melee', 'reach_bonus_ft' => 5])
    );
  }

  public function testDragonRageFlightUsesLandSpeed(): void {
    $participant = [
      'speed' => 30,
      'entity_ref' => json_encode([
        'rage_state' => ['movement_modes' => ['fly' => 'land']],
      ]),
    ];
    $this->assertSame(30, $this->resolver->getCreatureSpeed($participant, 'fly'));
  }

  /**
   * An explicit passable flag wins over terrain inference.
   *
   * @covers ::isPassable
   */
  public function testExplicitPassableFlagIsAuthoritative(): void {
    $hex = $this->hex(0, 0, 'stone_floor');
    $hex['passable'] = FALSE;
    $dungeon = $this->dungeonWithHexes([$hex]);
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $dungeon));
  }

  /**
   * Fixed blocking buildings occupy their entire rotated footprint.
   *
   * @covers ::isPassable
   * @covers ::buildMovementScope
   */
  public function testFixedBuildingBlocksItsRotatedFootprint(): void {
    $dungeon = $this->dungeonWithHexes([
      $this->hex(0, 0), $this->hex(0, 1), $this->hex(1, 0),
    ]);
    $dungeon['rooms']['test_room']['obstacles'] = [[
      'position' => ['q' => 0, 'r' => 0],
      'orientation' => 1,
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'definition_snapshot' => ['payload' => [
        'movable' => FALSE,
        'movement' => ['blocks_movement' => TRUE],
      ]],
    ]];
    $scope = $this->resolver->buildMovementScope($dungeon);
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 0], $scope));
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 1], $scope));
    $this->assertTrue($this->resolver->isPassable(['q' => 1, 'r' => 0], $scope));
  }

  public function testBuildingBlocksMovementInHexMapRoomPayload(): void {
    $room = [
      'room_id' => 'test_room',
      'hexes' => [$this->hex(0, 0), $this->hex(0, 1)],
      'obstacles' => [[
        'position' => ['q' => 0, 'r' => 0],
        'orientation' => 1,
        'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
        'definition_snapshot' => ['payload' => [
          'movable' => FALSE,
          'movement' => ['blocks_movement' => TRUE],
        ]],
      ]],
    ];
    $scope = $this->resolver->buildMovementScope([
      'active_room_id' => 'test_room',
      'hex_map' => ['rooms' => [$room]],
    ]);
    $this->assertFalse($this->resolver->isPassable(['q' => 0, 'r' => 1], $scope));
  }

  /**
   * A hex with no terrain identity is a contract violation, not open floor.
   *
   * @covers ::isPassable
   */
  public function testHexWithoutTerrainIdentityThrows(): void {
    $dungeon = $this->dungeonWithHexes([['q' => 0, 'r' => 0, 'elevation_ft' => 0]]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('carries no terrain identity');
    $this->resolver->isPassable(['q' => 0, 'r' => 0], $dungeon);
  }

  /**
   * Difficult terrain is detected from the canonical key.
   *
   * @covers ::isDifficultTerrain
   */
  public function testDifficultTerrainUsesCanonicalKey(): void {
    $dungeon = $this->dungeonWithHexes([$this->hex(0, 0, 'rubble')]);
    $this->assertTrue($this->resolver->isDifficultTerrain(['q' => 0, 'r' => 0], $dungeon));

    $open = $this->dungeonWithHexes([$this->hex(1, 1, 'stone_floor')]);
    $this->assertFalse($this->resolver->isDifficultTerrain(['q' => 1, 'r' => 1], $open));
  }

  /**
   * Movement cost reflects terrain read from the canonical key.
   *
   * @covers ::calculateMovementCost
   */
  public function testMovementCostAppliesDifficultTerrainSurcharge(): void {
    $dungeon = $this->dungeonWithHexes([
      $this->hex(0, 0),
      $this->hex(1, 0, 'rubble'),
    ]);
    $result = $this->resolver->calculateMovementCost(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      $dungeon
    );
    $this->assertSame('rubble', $result['terrain_type']);
    $this->assertSame(10, $result['cost'], 'Difficult terrain adds +5ft to the 5ft base cost.');
  }

  public function testMovementCostTreatsEverySquareAsDifficultForLoseThePath(): void {
    $dungeon = $this->dungeonWithHexes([
      $this->hex(0, 0),
      $this->hex(1, 0, 'stone_floor'),
    ]);
    $dungeon['all_squares_difficult_terrain'] = TRUE;
    $result = $this->resolver->calculateMovementCost(
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      $dungeon
    );

    $this->assertSame('difficult', $result['terrain_type']);
    $this->assertSame(10, $result['cost']);
  }

  public function testAgileFeetEffectAddsSpeedAndIgnoresDifficultTerrain(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 91,
      'definition_id' => 'spell-agile-feet-speed',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['speed'],
        'value' => 5,
        'modifier_type' => 'status',
        'ignore_difficult_terrain' => TRUE,
      ],
    ]]);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $resolver = new MovementResolverService(
      new HexUtilityService(),
      NULL,
      $effects
    );
    $participant = [
      'id' => 1,
      'entity_id' => 'caster',
      'entity_ref' => '{"entity_id":"caster","speed":25}',
    ];
    $scope = $this->dungeonWithHexes([
      $this->hex(0, 0),
      $this->hex(1, 0, 'rubble'),
    ]);
    $scope['participant'] = $participant;

    $this->assertSame(30, $resolver->getCreatureSpeed($participant));
    $this->assertSame(
      5,
      $resolver->calculateMovementCost(
        ['q' => 0, 'r' => 0],
        ['q' => 1, 'r' => 0],
        $scope
      )['cost']
    );
  }

  /**
   * An open floor line grants no cover.
   *
   * @covers ::calculateCover
   */
  public function testOpenFloorGrantsNoCover(): void {
    $hexes = [];
    for ($q = 0; $q <= 4; $q++) {
      $hexes[] = $this->hex($q, 0);
    }
    $cover = $this->resolver->calculateCover(
      ['q' => 0, 'r' => 0],
      ['q' => 4, 'r' => 0],
      $this->dungeonWithHexes($hexes)
    );
    $this->assertSame('none', $cover['tier']);
  }

  /**
   * A wall between attacker and defender grants cover.
   *
   * @covers ::calculateCover
   */
  public function testWallBetweenCombatantsGrantsCover(): void {
    $hexes = [
      $this->hex(0, 0),
      $this->hex(1, 0),
      $this->hex(2, 0, 'wall'),
      $this->hex(3, 0),
      $this->hex(4, 0),
    ];
    $cover = $this->resolver->calculateCover(
      ['q' => 0, 'r' => 0],
      ['q' => 4, 'r' => 0],
      $this->dungeonWithHexes($hexes)
    );
    $this->assertNotSame('none', $cover['tier']);
  }

}
