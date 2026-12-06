<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Geometry;

use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer as T;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementContainment;
use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\dungeoncrawler_content\Geometry\DistrictInfillPlanner;
use Drupal\dungeoncrawler_content\Geometry\DungeonReflowPlanner;
use Drupal\dungeoncrawler_content\Geometry\HexShapes;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies the frozen room placement transform.
 *
 * The specification these assertions encode is normative:
 * copilot-hq 20260904-dc-canonical-dungeon-editor-architecture/
 *   10-placement-transform-spec.md
 *
 * @group dungeoncrawler_content
 * @group dungeon_editor
 */
class RoomPlacementTransformerTest extends UnitTestCase {

  public function testInnermostPlacementResolvesNestedRoomHexes(): void {
    $footprints = [
      'street' => ['0:0' => TRUE, '1:0' => TRUE, '2:0' => TRUE, '3:0' => TRUE],
      'building' => ['1:0' => TRUE, '2:0' => TRUE, '3:0' => TRUE],
      'cellar' => ['2:0' => TRUE],
    ];
    $this->assertSame('street', RoomPlacementContainment::innermostAtHex($footprints, ['q' => 0, 'r' => 0]));
    $this->assertSame('building', RoomPlacementContainment::innermostAtHex($footprints, ['q' => 1, 'r' => 0]));
    $this->assertSame('cellar', RoomPlacementContainment::innermostAtHex(array_reverse($footprints, TRUE), ['q' => 2, 'r' => 0]));
    $this->assertNull(RoomPlacementContainment::innermostAtHex($footprints, ['q' => 9, 'r' => 0]));
  }

  public function testInnermostPlacementRejectsAmbiguousOverlaps(): void {
    $footprints = [
      'room-a' => ['0:0' => TRUE, '1:0' => TRUE],
      'room-b' => ['0:0' => TRUE, '-1:0' => TRUE],
      'nested' => ['0:0' => TRUE],
    ];
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('overlap without strict containment');
    RoomPlacementContainment::innermostAtHex($footprints, ['q' => 0, 'r' => 0]);
  }

  public function testInnermostPlacementUsesTransformedRoomGeometryWithoutLinks(): void {
    $placement = ['origin' => ['q' => 4, 'r' => -3], 'rotation_steps' => 1];
    $footprints = [
      'outer' => RoomPlacementContainment::hexes(['hexes' => [
        ['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 0, 'r' => 1],
      ]], $placement),
      'inner' => RoomPlacementContainment::hexes(['hexes' => [['q' => 0, 'r' => 0]]], $placement),
    ];
    $this->assertSame('inner', RoomPlacementContainment::innermostAtHex($footprints, T::toLevel(['q' => 0, 'r' => 0], $placement)));
    $this->assertSame('outer', RoomPlacementContainment::innermostAtHex($footprints, T::toLevel(['q' => 1, 'r' => 0], $placement)));
  }

  public function testInnermostPlacementRequiresLevelCoordinates(): void {
    $this->expectException(\InvalidArgumentException::class);
    RoomPlacementContainment::innermostAtHex([], ['q' => 0]);
  }

  public function testDungeonReflowOrdinaryDungeonChangesEnclosure(): void {
    $rooms = [];
    foreach ([-20, 20] as $q) {
      $rooms[] = [
        'placement_id' => (string) $q,
        'origin' => ['q' => $q, 'r' => 0],
        'rotation_steps' => 1,
        'resolved' => TRUE,
        'room' => ['hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]],
      ];
    }
    $compact = DungeonReflowPlanner::plan($rooms, NULL, NULL, 'compact', 3, 10);
    $expand = DungeonReflowPlanner::plan($rooms, NULL, NULL, 'expand', 3, 10);
    $this->assertLessThan($compact['layout_hexes_before'], $compact['layout_hexes_after']);
    $this->assertGreaterThan($expand['layout_hexes_before'], $expand['layout_hexes_after']);
    foreach ([$compact, $expand] as $plan) {
      $cells = [];
      foreach ($plan['moves'] as $move) {
        $cells[] = array_map(static fn(array $hex): array => T::toLevel($hex, [
          'origin' => $move['origin'], 'rotation_steps' => 1,
        ]), $rooms[0]['room']['hexes']);
      }
      foreach ($cells[0] as $first) {
        foreach ($cells[1] as $second) {
          $this->assertGreaterThanOrEqual(4, HexShapes::distance($first, $second));
        }
      }
    }
  }

  public function testDungeonReflowRefusesNestedRooms(): void {
    $rooms = [];
    foreach (['outer', 'inner'] as $id) {
      $rooms[] = [
        'placement_id' => $id,
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'resolved' => TRUE,
        'room' => ['hexes' => [['q' => 0, 'r' => 0]]],
      ];
    }
    $this->expectExceptionMessage('dungeon_reflow_overlapping_items_require_manual_review');
    DungeonReflowPlanner::plan($rooms, NULL, NULL, 'compact', 3, 10);
  }

  public function testDungeonReflowHandlesRotatedStreetAndObject(): void {
    $street = [
      'placement_id' => 'street', 'origin' => ['q' => 20, 'r' => -10],
      'rotation_steps' => 2, 'resolved' => TRUE,
    ];
    $object = [
      'instance_id' => 'object', 'anchor_hex' => ['q' => 8, 'r' => 0],
      'facing' => 1, 'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
    ];
    $room = [
      'placement_id' => 'room', 'origin' => ['q' => 20, 'r' => -10],
      'rotation_steps' => 4, 'resolved' => TRUE,
      'room' => ['hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]],
    ];
    $ground = [
      'hexes' => array_map(static fn(array $hex): array => $hex + [
        'terrain_type' => 'dirt', 'elevation_ft' => 0, 'lighting' => 'bright_light',
      ], HexShapes::disk(['q' => 0, 'r' => 0], 15)),
      'placements' => [$object], 'entry_ports' => [], 'exit_ports' => [],
    ];
    $plan = DungeonReflowPlanner::plan([$street, $room], $street, $ground, 'compact', 3, 10);
    $object['anchor_hex'] = $plan['object_moves'][0]['anchor_hex'];
    $room['origin'] = $plan['moves'][0]['origin'];
    $ground_set = array_fill_keys(array_map([T::class, 'hexKey'], $plan['ground']['hexes']), TRUE);
    $object_cells = array_map(static fn(array $hex): array => T::toLevel($hex, $street), PlacementRules::placementHexes($object));
    foreach ($room['room']['hexes'] as $hex) {
      $level = T::toLevel($hex, $room);
      foreach ($object_cells as $object_cell) {
        $this->assertGreaterThanOrEqual(4, HexShapes::distance($level, $object_cell));
      }
    }
    foreach ($object_cells as $level) {
      foreach (HexShapes::disk($level, 10) as $hex) {
        $this->assertArrayHasKey(T::hexKey(T::toRoomLocal($hex, $street)), $ground_set);
      }
    }
  }

  public function testDungeonReflowSpacesRoomsAndGroundObjectsAndBuffersGround(): void {
    $ground = [
      'hexes' => [],
      'placements' => [[
        'instance_id' => 'object',
        'anchor_hex' => ['q' => 30, 'r' => 0],
        'facing' => 0,
        'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      ]],
      'entry_ports' => [['port_id' => 'entry', 'hex' => ['q' => -35, 'r' => 0], 'edge' => 3]],
      'exit_ports' => [],
    ];
    foreach (\Drupal\dungeoncrawler_content\Geometry\HexShapes::disk(['q' => 0, 'r' => 0], 35) as $hex) {
      $ground['hexes'][] = $hex + ['terrain_type' => 'dirt', 'elevation_ft' => 0, 'lighting' => 'bright_light'];
    }
    $street = ['placement_id' => 'street', 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'resolved' => TRUE];
    $room = static fn(string $id, int $q): array => [
      'placement_id' => $id,
      'origin' => ['q' => $q, 'r' => 0],
      'rotation_steps' => 0,
      'resolved' => TRUE,
      'room' => ['hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]],
    ];
    $plan = \Drupal\dungeoncrawler_content\Geometry\DungeonReflowPlanner::plan(
      [$street, $room('a', -30), $room('b', 0)], $street, $ground, 'compact', 3, 10,
    );
    $items = array_merge(array_column($plan['moves'], 'origin'), array_column($plan['object_moves'], 'anchor_hex'));
    for ($i = 0; $i < count($items); $i++) {
      for ($j = $i + 1; $j < count($items); $j++) {
        foreach ([0, 1] as $a) {
          foreach ([0, 1] as $b) {
            $this->assertGreaterThanOrEqual(4, \Drupal\dungeoncrawler_content\Geometry\HexShapes::distance(
              ['q' => $items[$i]['q'] + $a, 'r' => $items[$i]['r']],
              ['q' => $items[$j]['q'] + $b, 'r' => $items[$j]['r']],
            ));
          }
        }
      }
    }
    $ground_hexes = array_fill_keys(array_map([T::class, 'hexKey'], $plan['ground']['hexes']), TRUE);
    foreach ($items as $item) {
      foreach ([0, 1] as $offset) {
        foreach (\Drupal\dungeoncrawler_content\Geometry\HexShapes::disk(['q' => $item['q'] + $offset, 'r' => $item['r']], 10) as $hex) {
          $this->assertArrayHasKey(T::hexKey($hex), $ground_hexes);
        }
      }
    }
    $this->assertSame('entry', $plan['ground']['reflow']['ports'][0]['port_id']);
    $this->assertCount(1, $plan['ground']['reflow']['objects']);
    $expanded = \Drupal\dungeoncrawler_content\Geometry\DungeonReflowPlanner::plan(
      [$street, $room('a', -30), $room('b', 0)], $street, $ground, 'expand', 3, 10,
    );
    $this->assertGreaterThan(count($ground['hexes']), count($expanded['ground']['hexes']));
  }

  public function testDungeonReflowRefusesToDiscardCustomizedGround(): void {
    $ground = [
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'dirt', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
        ['q' => 50, 'r' => 0, 'terrain_type' => 'water', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
      ],
      'placements' => [], 'entry_ports' => [], 'exit_ports' => [],
    ];
    $street = ['placement_id' => 'street', 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'resolved' => TRUE];
    $room = ['placement_id' => 'room', 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'resolved' => TRUE, 'room' => ['hexes' => [['q' => 0, 'r' => 0]]]];
    $this->expectExceptionMessage('dungeon_reflow_custom_ground_requires_manual_review');
    \Drupal\dungeoncrawler_content\Geometry\DungeonReflowPlanner::plan([$street, $room], $street, $ground, 'compact', 3, 10);
  }

  public function testDungeonReflowRejectsExpansionPastStreetLimit(): void {
    $ground = [
      'hexes' => array_map(static fn(array $hex): array => $hex + [
        'terrain_type' => 'dirt', 'elevation_ft' => 0, 'lighting' => 'bright_light',
      ], HexShapes::disk(['q' => 0, 'r' => 0], 128)),
      'placements' => [], 'entry_ports' => [], 'exit_ports' => [],
    ];
    $street = ['placement_id' => 'street', 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'resolved' => TRUE];
    $room = [
      'placement_id' => 'room', 'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0, 'resolved' => TRUE, 'room' => ['hexes' => [['q' => 0, 'r' => 0]]],
    ];
    $this->expectExceptionMessage('dungeon_reflow_ground_out_of_bounds');
    DungeonReflowPlanner::plan([$street, $room], $street, $ground, 'expand', 3, 10);
  }

  /**
   * Infill preserves room cells and existing walkable connections.
   */
  public function testDistrictInfillProtectsRoomsAndConnectedPaths(): void {
    $room = ['room_id' => 'street', 'hexes' => [], 'placements' => [], 'entry_ports' => [], 'exit_ports' => []];
    for ($q = 0; $q <= 5; $q++) {
      $room['hexes'][] = ['q' => $q, 'r' => 0, 'terrain_type' => 'stone_floor'];
    }
    $district = ['kind' => 'district', 'placements' => [
      ['placement_id' => 'street', 'room_id' => 'street', 'resolved' => TRUE, 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'room' => ['room_type' => 'street', 'hexes' => $room['hexes'], 'ports' => []]],
      ['placement_id' => 'room', 'room_id' => 'room', 'resolved' => TRUE, 'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0, 'room' => ['room_type' => 'room', 'hexes' => [['q' => 0, 'r' => 0]], 'ports' => []]],
    ]];
    $ref = ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'];
    $items = array_map(static fn(int $q): array => ['definition_ref' => $ref, 'anchor_hex' => ['q' => $q, 'r' => 0], 'facing' => 0], [2, 5, 0]);
    $plan = DistrictInfillPlanner::plan($room, $district, $items, [
      'obstacle:building:1.0.0' => ['footprint' => [['q' => 0, 'r' => 0]]],
    ], [['q' => 1, 'r' => 0]]);
    $this->assertSame([$items[1]], $plan['items']);
    $this->assertSame(['district_path_disconnected', 'hex_kept_clear'], array_column(array_column($plan['rejected'], 'refusal'), 'reason'));
    $protected = array_map(static fn(array $hex): string => $hex['q'] . ':' . $hex['r'], $plan['keep_clear']);
    $this->assertContains('1:0', $protected);
    $this->assertNotContains('2:0', $protected);
    $this->assertNotContains('5:0', $protected);
  }

  /**
   * District validation detects infill that splits existing paths.
   */
  public function testDistrictInfillConnectivityValidation(): void {
    $room = ['hexes' => [], 'placements' => []];
    for ($q = 0; $q <= 5; $q++) {
      $room['hexes'][] = ['q' => $q, 'r' => 0, 'terrain_type' => 'stone_floor'];
    }

    $room['placements'][] = [
      'instance_id' => 'building',
      'definition_ref' => ['family' => 'obstacle'],
      'anchor_hex' => ['q' => 2, 'r' => 0],
      'facing' => 0,
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
    ];
    $this->assertTrue(DistrictInfillPlanner::disconnectsPaths($room, []));
    $room['placements'][0]['anchor_hex']['q'] = 4;
    $this->assertFalse(DistrictInfillPlanner::disconnectsPaths($room, []));
  }

  public function testInfillRotatesBuildingsAndProtectsRotatedRoomPorts(): void {
    $room = ['room_id' => 'street', 'room_type' => 'street', 'hexes' => [], 'placements' => [], 'entry_ports' => [], 'exit_ports' => []];
    for ($q = 0; $q < 6; $q++) {
      for ($r = 0; $r < 6; $r++) {
        $room['hexes'][] = ['q' => $q, 'r' => $r, 'terrain_type' => 'stone_floor'];
      }
    }
    $streetSpec = ['origin' => ['q' => 10, 'r' => 20], 'rotation_steps' => 1];
    $houseOrigin = T::toLevel(['q' => 4, 'r' => 4], $streetSpec);
    $district = ['kind' => 'district', 'placements' => [
      ['placement_id' => 'street', 'room_id' => 'street', 'resolved' => TRUE, 'room' => ['room_type' => 'street', 'hexes' => $room['hexes'], 'ports' => []]] + $streetSpec,
      ['placement_id' => 'house', 'room_id' => 'house', 'resolved' => TRUE, 'origin' => $houseOrigin, 'rotation_steps' => 1,
        'room' => ['room_type' => 'room', 'hexes' => [['q' => 0, 'r' => 0]], 'ports' => [['q' => 0, 'r' => 0, 'edge' => 3]]]],
    ]];
    $ref = ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'];
    $items = array_map(static fn(array $anchor): array => ['definition_ref' => $ref, 'anchor_hex' => $anchor, 'facing' => 1], [
      ['q' => 0, 'r' => 0],
      ['q' => 0, 'r' => 1],
      ['q' => 3, 'r' => 4],
      ['q' => 4, 'r' => 3],
    ]);
    $plan = DistrictInfillPlanner::plan($room, $district, $items, [
      'obstacle:building:1.0.0' => ['footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]],
    ]);
    $this->assertSame([$items[0]], $plan['items']);
    $this->assertSame(['hex_blocked_by_object', 'hex_kept_clear', 'hex_kept_clear'], array_column(array_column($plan['rejected'], 'refusal'), 'reason'));
  }

  /**
   * Solid occupancy uses every rotated footprint cell, not just its anchor.
   */
  public function testSolidOccupancyIncludesRotatedFootprint(): void {
    $room = [
      'placements' => [
        [
          'instance_id' => 'building',
          'definition_ref' => ['family' => 'obstacle'],
          'anchor_hex' => ['q' => 10, 'r' => 20],
          'facing' => 1,
          'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 1, 'r' => 1]],
        ],
        [
          'instance_id' => 'item',
          'definition_ref' => ['family' => 'item'],
          'anchor_hex' => ['q' => 8, 'r' => 20],
          'facing' => 0,
          'footprint' => [['q' => 0, 'r' => 0]],
        ],
      ],
    ];
    $this->assertSame(['10:20' => 'building', '10:21' => 'building', '9:22' => 'building'], PlacementRules::solidOccupancy($room));
    $this->assertSame([], PlacementRules::solidOccupancy($room, ['building']));
  }

  /**
   * Loads the shared cross-language fixture vectors.
   */
  private function vectors(): array {
    $path = dirname(__DIR__, 4) . '/config/schemas/fixtures/placement_transform_vectors.json';
    $this->assertFileExists($path, 'Shared transform fixture vectors must exist.');

    return json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * The edge convention is frozen; drifting it silently breaks every port.
   */
  public function testEdgeDirectionsMatchTheFrozenConvention(): void {
    $expected = [
      ['q' => 1, 'r' => 0],
      ['q' => 0, 'r' => 1],
      ['q' => -1, 'r' => 1],
      ['q' => -1, 'r' => 0],
      ['q' => 0, 'r' => -1],
      ['q' => 1, 'r' => -1],
    ];

    $this->assertSame($expected, T::EDGE_DIRECTIONS);
    $this->assertSame($expected, $this->vectors()['edge_directions']);
  }

  /**
   * Rotation is order 6.
   */
  public function testRotationIsOrderSix(): void {
    for ($q = -6; $q <= 6; $q++) {
      for ($r = -6; $r <= 6; $r++) {
        $this->assertSame(['q' => $q, 'r' => $r], T::rotate($q, $r, 6));
        $this->assertSame(['q' => $q, 'r' => $r], T::rotate($q, $r, 0));
      }
    }
  }

  /**
   * Rotation preserves cube distance, so footprints never distort.
   */
  public function testRotationPreservesDistance(): void {
    for ($q = -6; $q <= 6; $q++) {
      for ($r = -6; $r <= 6; $r++) {
        $expected = T::distanceFromOrigin($q, $r);
        for ($k = 0; $k < 6; $k++) {
          $rotated = T::rotate($q, $r, $k);
          $this->assertSame(
            $expected,
            T::distanceFromOrigin($rotated['q'], $rotated['r']),
            "Distance changed rotating ({$q},{$r}) by {$k}."
          );
        }
      }
    }
  }

  /**
   * Rotation is a bijection on the hex lattice.
   */
  public function testRotationIsABijection(): void {
    for ($k = 0; $k < 6; $k++) {
      $seen = [];
      for ($q = -8; $q <= 8; $q++) {
        for ($r = -8; $r <= 8; $r++) {
          $seen[T::hexKey(T::rotate($q, $r, $k))] = TRUE;
        }
      }
      $this->assertCount(17 * 17, $seen, "Rotation by {$k} collided.");
    }
  }

  /**
   * The ordering exists so rotation becomes index arithmetic.
   */
  public function testEdgeRotationIsIndexArithmetic(): void {
    for ($e = 0; $e < 6; $e++) {
      $direction = T::EDGE_DIRECTIONS[$e];
      for ($k = 0; $k < 6; $k++) {
        $this->assertSame(
          T::EDGE_DIRECTIONS[($e + $k) % 6],
          T::rotate($direction['q'], $direction['r'], $k),
          "rotate(EDGE_DIRECTIONS[{$e}], {$k}) must equal EDGE_DIRECTIONS[" . (($e + $k) % 6) . "]."
        );
        $this->assertSame(($e + $k) % 6, T::rotateEdge($e, $k));
      }
    }
  }

  /**
   * Negating a direction yields the opposite edge.
   */
  public function testOppositeEdgeIsNegation(): void {
    for ($e = 0; $e < 6; $e++) {
      $direction = T::EDGE_DIRECTIONS[$e];
      $this->assertSame(
        T::EDGE_DIRECTIONS[($e + 3) % 6],
        ['q' => -$direction['q'], 'r' => -$direction['r']]
      );
      $this->assertSame(($e + 3) % 6, T::opposite($e));
      $this->assertSame($e, T::opposite(T::opposite($e)));
    }
  }

  /**
   * toRoomLocal is the exact inverse of toLevel.
   */
  public function testTransformRoundTrips(): void {
    foreach ($this->vectors()['cases'] as $i => $case) {
      $level = T::toLevel($case['hex'], $case['placement']);
      $this->assertSame(
        ['q' => $case['hex']['q'], 'r' => $case['hex']['r']],
        T::toRoomLocal($level, $case['placement']),
        "Round trip failed on fixture case {$i}."
      );
    }
  }

  /**
   * PHP agrees with the shared vectors, which JS is held to as well.
   *
   * This is what stops the two implementations drifting.
   */
  public function testPhpMatchesSharedCrossLanguageVectors(): void {
    $cases = $this->vectors()['cases'];
    $this->assertGreaterThan(200, count($cases), 'Fixture set must be substantial.');

    foreach ($cases as $i => $case) {
      $level = T::toLevel($case['hex'], $case['placement']);
      $this->assertSame($case['expected_level'], $level, "toLevel mismatch on case {$i}.");

      $port = T::toLevelPort($case['hex'], $case['edge'], $case['placement']);
      $this->assertSame($case['expected_edge'], $port['edge'], "Port edge mismatch on case {$i}.");

      $this->assertSame(
        $case['expected_neighbor'],
        T::neighbor(['q' => $port['q'], 'r' => $port['r']], $port['edge']),
        "Neighbour mismatch on case {$i}."
      );

      $this->assertSame($case['expected_opposite'], T::opposite($case['edge']));
    }
  }

  /**
   * A sealed link is legal only when the ports genuinely meet.
   */
  public function testSealedLinkAdjacencyRule(): void {
    $placement_a = ['origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0];
    $exit = T::toLevelPort(['q' => 0, 'r' => 0], 0, $placement_a);

    // A room placed exactly across the exit edge seals.
    $expected_hex = T::neighbor(['q' => $exit['q'], 'r' => $exit['r']], $exit['edge']);
    $placement_b = ['origin' => $expected_hex, 'rotation_steps' => 0];
    $entry = T::toLevelPort(['q' => 0, 'r' => 0], T::opposite($exit['edge']), $placement_b);

    $this->assertSame($expected_hex['q'], $entry['q']);
    $this->assertSame($expected_hex['r'], $entry['r']);
    $this->assertSame(T::opposite($exit['edge']), $entry['edge']);

    // Shifting the neighbour away breaks the seal.
    $shifted = [
      'origin' => ['q' => $expected_hex['q'] + 3, 'r' => $expected_hex['r']],
      'rotation_steps' => 0,
    ];
    $moved = T::toLevelPort(['q' => 0, 'r' => 0], T::opposite($exit['edge']), $shifted);
    $this->assertNotSame(
      [$expected_hex['q'], $expected_hex['r']],
      [$moved['q'], $moved['r']],
      'A displaced room must not satisfy the adjacency rule.'
    );
  }

  /**
   * Rotating a placement rotates its ports consistently, with no lookup table.
   */
  public function testPortsRotateWithTheirRoom(): void {
    $hex = ['q' => 2, 'r' => -1];

    for ($k = 0; $k < 6; $k++) {
      $placement = ['origin' => ['q' => 5, 'r' => 5], 'rotation_steps' => $k];
      $port = T::toLevelPort($hex, 1, $placement);

      $this->assertSame(T::toLevel($hex, $placement)['q'], $port['q']);
      $this->assertSame((1 + $k) % 6, $port['edge']);
    }
  }

  /**
   * Malformed input hard-fails with a specific code. No coercion, no defaults.
   */
  public function testMalformedInputHardFails(): void {
    $placement = ['origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0];

    $cases = [
      'placement_transform_hex_missing_axis:r' => fn() => T::toLevel(['q' => 1], $placement),
      'placement_transform_hex_axis_not_integer:q' => fn() => T::toLevel(['q' => '1', 'r' => 0], $placement),
      'placement_transform_origin_missing' => fn() => T::toLevel(['q' => 0, 'r' => 0], ['rotation_steps' => 0]),
      'placement_transform_rotation_missing' => fn() => T::toLevel(['q' => 0, 'r' => 0], ['origin' => ['q' => 0, 'r' => 0]]),
      'placement_transform_rotation_out_of_range:9' => fn() => T::toLevel(['q' => 0, 'r' => 0], ['origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 9]),
      'placement_transform_edge_out_of_range:6' => fn() => T::opposite(6),
    ];

    foreach ($cases as $code => $call) {
      try {
        $call();
        $this->fail("Expected hard failure {$code}, but the call succeeded.");
      }
      catch (\InvalidArgumentException $e) {
        $this->assertSame($code, $e->getMessage());
      }
    }
  }

  /**
   * The transform math must not be duplicated anywhere else in the codebase.
   */
  public function testTransformMathIsNotDuplicated(): void {
    $module_root = dirname(__DIR__, 4);
    $offenders = [];

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($module_root . '/src', \FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
      if ($file->getExtension() !== 'php') {
        continue;
      }
      $path = $file->getPathname();
      if (str_ends_with($path, 'Geometry/RoomPlacementTransformer.php')) {
        continue;
      }
      if (str_contains((string) file_get_contents($path), 'EDGE_DIRECTIONS = [')) {
        $offenders[] = $path;
      }
    }

    $this->assertSame([], $offenders, 'EDGE_DIRECTIONS may only be defined in RoomPlacementTransformer.');
  }

}
