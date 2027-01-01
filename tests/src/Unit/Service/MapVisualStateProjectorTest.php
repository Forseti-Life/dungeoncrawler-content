<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\NavigationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * Covers visual-map contract projection.
 *
 * @group dungeoncrawler_content
 * @group map
 */
class MapVisualStateProjectorTest extends UnitTestCase {

  public function testImpassableTerrainCannotProjectAsPassable(): void {
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'hexes' => [[
            'q' => 0,
            'r' => 0,
            'terrain_type' => 'wall',
            'passable' => TRUE,
            'objects' => [],
          ]],
        ],
      ],
    ]);

    $this->assertFalse($result['topology']['rooms']['room']['hexes'][0]['passable']);
  }

  public function testDistrictProjectionUsesRuntimeVisibilityAndDiscovery(): void {
    $visible = '8e754e64b8ae8df';
    $hidden = '8e754e64b8ae8d7';
    $result = (new MapVisualStateProjector())->project([
      'district' => [
        'district_id' => 'district-a',
        'state' => [
          'visible_hex_ids' => [$visible],
          'discovered_hexes' => [$hidden],
        ],
        'hexes' => [
          [
            'q' => 0, 'r' => 0, 'h3_index_res14' => $visible,
            'objects' => [['instance_id' => 'pc', 'definition_ref' => ['family' => 'actor'], 'state' => ['entity_type' => 'player_character']]],
          ],
          [
            'q' => 1, 'r' => 0, 'h3_index_res14' => $hidden,
            'objects' => [['instance_id' => 'npc', 'definition_ref' => ['family' => 'actor'], 'state' => ['entity_type' => 'npc']]],
          ],
        ],
      ],
    ]);

    $this->assertTrue($result['topology']['hexes'][0]['is_visible']);
    $this->assertFalse($result['topology']['hexes'][1]['is_visible']);
    $this->assertTrue($result['topology']['hexes'][1]['is_discovered']);
    $this->assertSame([$visible], $result['visibility']['visible_hex_ids']);
    $this->assertSame(['pc'], array_column($result['occupants']['actors'], 'occupant_id'));
  }

  public function testOffScopeActorH3UnloadsInsteadOfUsingStaleCoordinates(): void {
    $loaded_h3 = '8e754e64992d6df';
    $actor_h3 = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($loaded_h3, 20, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'metadata' => $marker,
          'hexes' => [['q' => 4, 'r' => -12, 'h3_index_res14' => $loaded_h3]],
        ],
      ],
      'entities' => [[
        'entity_type' => 'npc',
        'instance_id' => 'npc-off-scope',
        'placement' => [
          'room_id' => 'room',
          'h3_index_res14' => $actor_h3,
          'hex' => ['q' => 4, 'r' => -12, 'h3_index_res14' => $actor_h3],
        ],
      ]],
    ], [], [], [
      'cells_by_room' => ['room' => [$loaded_h3 => '4:-12:0:0']],
    ]);

    $this->assertSame([], $result['occupants']['entities']);
  }

  public function testNativeScopeH3PlacesActorWhenRoomLayoutH3IsStale(): void {
    $old_h3 = '8e2aacb258e659f';
    $actor_h3 = '8e2a134d459e59f';
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $actor_id = 'pc-1-5871';
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'metadata' => $marker,
          'hexes' => [['q' => 15, 'r' => -31, 'h3_index_res14' => $old_h3]],
        ],
      ],
      'entities' => [[
        'entity_type' => 'player_character',
        'instance_id' => $actor_id,
        'placement' => [
          'room_id' => 'room',
          'h3_index_res14' => $actor_h3,
          'hex' => ['q' => 15, 'r' => -31, 'h3_index_res14' => $old_h3],
        ],
        'state' => ['metadata' => ['team' => 'player']],
      ]],
    ], [], ['instance_id' => $actor_id], [
      'cells_by_room' => ['room' => [$actor_h3 => '15:-31:0:0']],
    ]);

    $this->assertCount(1, $result['occupants']['party']);
    $this->assertSame($actor_id, $result['occupants']['party'][0]['occupant_id']);
    $this->assertSame($actor_h3, $result['occupants']['party'][0]['hex_id']);
  }

  /**
   * Native cells identify every projected reference in their owner room.
   */
  public function testNativeH3IdentitiesAreSharedByMapReferences(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a',
          'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => [' A:0:0 ']],
          'hexes' => [[
            'q' => 0, 'r' => 0, 'h3_index_res14' => $a,
            'objects' => [['object_id' => 'table']],
          ]],
        ],
        'b' => [
          'room_id' => 'b',
          'metadata' => $marker,
          'hexes' => [['q' => 1, 'r' => 0, 'h3_index_res14' => $b]],
        ],
      ],
      'connections' => [[
        'connection_id' => 'door',
        'from' => ['room_id' => 'a', 'q' => 5, 'r' => -2],
        'to' => ['room_id' => 'b', 'q' => 6, 'r' => -2],
        'from_h3_index_res14' => $a,
        'to_h3_index_res14' => $b,
      ]],
      'entities' => [
        [
          'entity_type' => 'npc', 'instance_id' => 'actor',
          'placement' => [
            'room_id' => 'a',
            'h3_index_res14' => $a,
            'hex' => ['q' => 99, 'r' => 99, 'h3_index_res14' => $a],
          ],
          'state' => ['metadata' => ['team' => 'player']],
        ],
        [
          'entity_type' => 'item', 'instance_id' => 'prop',
          'placement' => [
            'room_id' => 'a',
            'h3_index_res14' => $a,
            'hex' => ['q' => 99, 'r' => 99, 'h3_index_res14' => $a],
          ],
        ],
      ],
    ]);

    $hex = $result['topology']['rooms']['a']['hexes'][0];
    $this->assertSame($a, $hex['hex_id']);
    $this->assertTrue($hex['is_visible']);
    $this->assertSame([$a], $result['visibility']['visible_hex_ids_by_room']['a']);
    foreach ($hex['objects'] as $object) {
      $this->assertSame($a, $object['placement']['hex_id']);
    }
    $this->assertCount(2, $hex['objects']);
    $this->assertSame($a, $result['occupants']['party'][0]['hex_id']);
    $this->assertSame(0, $result['occupants']['party'][0]['placement']['q']);
    $this->assertSame(0, $result['occupants']['party'][0]['placement']['r']);
    $this->assertTrue($result['occupants']['party'][0]['visible']);
    $this->assertSame($a, $result['topology']['connections'][0]['from_hex_id']);
    $this->assertSame($b, $result['topology']['connections'][0]['to_hex_id']);
    $this->assertSame(0, $result['topology']['connections'][0]['from']['q']);
    $this->assertSame(1, $result['topology']['connections'][0]['to']['q']);
    $this->assertSame($a, $result['topology']['rooms']['a']['exits'][0]['origin_hex']['hex_id']);
    $this->assertSame($b, $result['topology']['rooms']['a']['exits'][0]['target_hex']['hex_id']);
  }

  public function testRoomOnlyEntitiesAreNotPlacedAtAxialOrigin(): void {
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a',
          'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => '8e754e64992d6df']],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'item',
          'instance_id' => 'room-only',
          'placement' => ['room_id' => 'a'],
        ],
        [
          'entity_type' => 'item',
          'instance_id' => 'empty-anchor',
          'placement' => ['room_id' => 'a', 'hex' => []],
        ],
        [
          'entity_type' => 'item',
          'instance_id' => 'null-anchor',
          'placement' => ['room_id' => 'a', 'hex' => NULL],
        ],
      ],
    ]);

    $this->assertSame([], $result['topology']['rooms']['a']['hexes'][0]['objects']);
    $this->assertSame([], $result['occupants']['entities']);
  }

  public function testRoomOnlyInteractablesAreNotPlacedAtAxialOrigin(): void {
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'hexes' => [['q' => 0, 'r' => 0]],
          'interactables' => [
            ['id' => 'room-feature'],
            ['id' => 'empty-anchor', 'hex' => []],
            ['id' => 'null-anchor', 'hex' => NULL],
          ],
        ],
      ],
    ]);

    $interactables = $result['topology']['rooms']['room']['interactables'];
    $this->assertCount(3, $interactables);
    foreach ($interactables as $interactable) {
      $this->assertNull($interactable['position']);
    }
  }

  /**
   * Native visual delivery filters cells and occupants but keeps scoped exits.
   */
  public function testNativeH3VisualProjectionFiltersScopeAndKeepsBoundaryExit(): void {
    $a = '8e754e64992d6df';
    $outside = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a',
          'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => ['a:0:0', 'a:1:0']],
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => $a, 'objects' => [['object_id' => 'in-scope']]],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => $outside, 'objects' => [['object_id' => 'out-of-scope']]],
          ],
        ],
        'b' => [
          'room_id' => 'b',
          'metadata' => $marker,
          'hexes' => [['q' => 4, 'r' => 0, 'h3_index_res14' => $b]],
        ],
      ],
      'connections' => [[
        'connection_id' => 'boundary-exit',
        'from' => ['room_id' => 'a', 'q' => 0, 'r' => 0],
        'to' => ['room_id' => 'b', 'q' => 4, 'r' => 0],
        'from_h3_index_res14' => $a,
        'to_h3_index_res14' => $b,
      ]],
      'entities' => [
        [
          'entity_type' => 'npc', 'instance_id' => 'in-scope-actor',
          'placement' => ['room_id' => 'a', 'hex' => ['q' => 0, 'r' => 0]],
          'state' => ['metadata' => ['team' => 'player']],
        ],
        [
          'entity_type' => 'npc', 'instance_id' => 'out-of-scope-actor',
          'placement' => ['room_id' => 'a', 'hex' => ['q' => 1, 'r' => 0]],
        ],
      ],
    ], [], [], [
      'cells_by_room' => ['a' => [$a => ['h3_chunk_res11' => 'chunk']]],
    ]);

    $this->assertSame([$a], array_column($result['topology']['rooms']['a']['hexes'], 'hex_id'));
    $this->assertSame([$a], $result['visibility']['visible_hex_ids_by_room']['a']);
    $this->assertSame([
      'has_hexes' => TRUE,
      'hex_count' => 1,
      'min_q' => 0,
      'max_q' => 0,
      'min_r' => 0,
      'max_r' => 0,
    ], $result['topology']['rooms']['a']['hex_bounds']);
    $this->assertSame([], $result['topology']['rooms']['b']['hexes']);
    $this->assertFalse($result['topology']['rooms']['b']['hex_bounds']['has_hexes']);
    $this->assertSame(0, $result['topology']['rooms']['b']['hex_bounds']['min_q']);
    $this->assertSame(['in-scope-actor'], array_column($result['occupants']['party'], 'occupant_id'));
    $this->assertSame(['in-scope-actor'], array_column($result['actor_roster']['entries'], 'runtime_instance_id'));
    $this->assertSame('boundary-exit', $result['topology']['connections'][0]['connection_id']);
    $this->assertSame($b, $result['topology']['rooms']['a']['exits'][0]['target_hex']['hex_id']);
  }

  public function testFullDistrictProjectionKeepsUnseenScopedH14Geometry(): void {
    $origin = '8e754e64992d6df';
    $neighbor = H3SpatialHelper::h3CellAtOffset($origin, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'district',
      'rooms' => [
        'district' => [
          'room_id' => 'district',
          'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => [$origin]],
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => $origin, 'terrain_type' => 'grass'],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => $neighbor, 'terrain_type' => 'grass'],
          ],
        ],
      ],
      'connections' => [],
      'entities' => [],
    ], [], [], [
      'full_district' => TRUE,
      'cells_by_room' => [
        'district' => [
          $origin => '0:0:0:0',
          $neighbor => '1:0:1:0',
        ],
      ],
    ]);

    $hexes = array_column($result['topology']['rooms']['district']['hexes'], NULL, 'hex_id');
    $this->assertCount(2, $hexes);
    $this->assertTrue($hexes[$origin]['is_visible']);
    $this->assertFalse($hexes[$neighbor]['is_visible']);
    $this->assertTrue($hexes[$neighbor]['is_discovered']);
    $this->assertTrue($hexes[$neighbor]['passable']);
    $this->assertFalse($hexes[$neighbor]['blocks_sight']);
  }

  public function testNativeScopeAllowsAnEntryOutsideTheLoadedRoomCells(): void {
    $cell = '8e754e64992d6df';
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'metadata' => $marker,
          'entry_points' => [['q' => 0, 'r' => 0, 'is_default' => TRUE]],
          'hexes' => [['q' => 1, 'r' => 0, 'h3_index_res14' => $cell]],
        ],
        'boundary' => [
          'room_id' => 'boundary',
          'metadata' => $marker,
          'entry_points' => [['q' => 0, 'r' => 0, 'is_default' => TRUE]],
          'hexes' => [],
        ],
      ],
    ], [], [], ['cells_by_room' => ['room' => [$cell => []]]]);

    $this->assertSame([$cell], array_column($result['topology']['rooms']['room']['hexes'], 'hex_id'));
    $this->assertFalse($result['topology']['rooms']['room']['hexes'][0]['is_entry']);
    $this->assertSame([], $result['topology']['rooms']['boundary']['hexes']);
  }

  public function testNativeScopeKeepsConnectionToClippedBoundaryRoom(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a',
          'metadata' => $marker,
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $a]],
        ],
        'b' => [
          'room_id' => 'b',
          'metadata' => $marker,
          'hexes' => [],
        ],
      ],
      'connections' => [[
        'connection_id' => 'boundary',
        'from' => ['room_id' => 'a', 'q' => 0, 'r' => 0],
        'to' => ['room_id' => 'b', 'q' => 1, 'r' => 0],
        'from_h3_index_res14' => $a,
        'to_h3_index_res14' => $b,
      ]],
    ], [], [], ['cells_by_room' => ['a' => [$a => []]]]);

    $this->assertSame($b, $result['topology']['connections'][0]['to_hex_id']);
    $this->assertSame($b, $result['topology']['rooms']['a']['exits'][0]['target_hex']['hex_id']);
    $this->assertSame([], $result['topology']['rooms']['b']['hexes']);
  }

  public function testNativeScopeDoesNotExposeUnseenNeighborContents(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector())->project([
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a', 'metadata' => $marker,
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $a]],
        ],
        'b' => [
          'room_id' => 'b', 'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => []],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $b, 'objects' => [['object_id' => 'hidden-item']]]],
          'interactables' => [['id' => 'hidden-lever', 'hex' => ['q' => 0, 'r' => 0]]],
        ],
      ],
      'entities' => [[
        'entity_type' => 'npc', 'instance_id' => 'hidden-actor',
        'placement' => ['room_id' => 'b', 'hex' => ['q' => 0, 'r' => 0]],
      ]],
    ], [], [], ['cells_by_room' => ['a' => [$a => []], 'b' => [$b => []]]]);

    $this->assertSame([], $result['topology']['rooms']['b']['hexes']);
    $this->assertSame([], $result['topology']['rooms']['b']['interactables']);
    $this->assertSame([], $result['occupants']['entities']);
    $this->assertSame([], $result['actor_roster']['entries']);
  }

  public function testNeighborMapOnlyMarkersRespectFogAndStayOutOfRoster(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $c = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = [
      'active_room_id' => 'a',
      'rooms' => [
        'a' => ['room_id' => 'a', 'metadata' => $marker, 'hexes' => [
          ['q' => 0, 'r' => 0, 'h3_index_res14' => $a],
        ]],
        'b' => [
          'room_id' => 'b', 'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => [$b]],
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => $b],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => $c],
          ],
        ],
      ],
      'entities' => [
        ['entity_type' => 'npc', 'instance_id' => 'visible', 'h3_map_only' => TRUE,
          'placement' => ['room_id' => 'b', 'hex' => ['q' => 0, 'r' => 0]]],
        ['entity_type' => 'npc', 'instance_id' => 'fogged', 'h3_map_only' => TRUE,
          'placement' => ['room_id' => 'b', 'hex' => ['q' => 1, 'r' => 0]]],
      ],
    ];
    $scope = ['cells_by_room' => ['a' => [$a => []], 'b' => [$b => [], $c => []]]];
    $result = (new MapVisualStateProjector())->project($payload, [], [], $scope);
    $this->assertSame(['visible'], array_column($result['occupants']['entities'], 'occupant_id'));
    $this->assertSame([], $result['actor_roster']['entries']);
  }

  /**
   * Native interactables retain real anchors without inventing an origin.
   */
  public function testNativeInteractablesUseAuthoritativeHexAnchors(): void {
    $hidden_cell = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset('8e754e64992d6df', 1, 0);
    $room = [
      'room_id' => 'room',
      'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
      'gameplay_state' => ['visible_hex_ids' => ['room:0:0']],
      'hexes' => [
        ['q' => 0, 'r' => 0, 'h3_index_res14' => '8e754e64992d6df'],
        ['q' => 1, 'r' => 0, 'h3_index_res14' => $hidden_cell],
      ],
      'interactables' => [
        ['id' => 'lever', 'hex' => ['q' => 0, 'r' => 0]],
        ['id' => 'room-feature'],
        ['id' => 'empty-anchor', 'hex' => []],
        'room description',
        ['id' => 'hidden', 'hex' => ['q' => 1, 'r' => 0]],
      ],
    ];
    $projector = new MapVisualStateProjector();
    $interactables = $projector->project([
      'active_room_id' => 'room',
      'rooms' => ['room' => $room],
    ])['topology']['rooms']['room']['interactables'];
    $this->assertSame(['q' => 0, 'r' => 0, 'hex_id' => '8e754e64992d6df'], $interactables[0]['position']);
    $this->assertNull($interactables[1]['position']);
    $this->assertNull($interactables[2]['position']);
    $this->assertSame('room description', $interactables[3]);
    $this->assertCount(4, $interactables);
  }

  /**
   * Quest waypoint references use the same native cells as room topology.
   */
  public function testNativeQuestWaypointReferencesUseH3(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $navigation = $this->createMock(NavigationService::class);
    $navigation->method('buildNavigationCapabilitiesWithQuestTargets')->willReturn([[
      'target_room_id' => 'b',
      'quest_reference' => TRUE,
      'origin_hex' => ['hex_id' => 'a:0:0', 'q' => 0, 'r' => 0],
      'target_hex' => ['hex_id' => 'b:1:0', 'q' => 1, 'r' => 0],
    ]]);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = [
      'active_room_id' => 'a',
      'rooms' => [
        ['room_id' => 'a', 'metadata' => $marker, 'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $a]]],
        ['room_id' => 'b', 'metadata' => $marker, 'hexes' => [['q' => 1, 'r' => 0, 'h3_index_res14' => $b]]],
      ],
      'quest_summary' => ['active' => [['quest_id' => 'quest-1']]],
    ];
    $projector = new MapVisualStateProjector($navigation);
    foreach ([NULL, ['cells_by_room' => ['a' => [$a => []], 'b' => [$b => []]]]] as $scope) {
      $result = $projector->project($payload, [], [], $scope);
      $exit = $result['topology']['rooms']['a']['exits'][0];
      $this->assertSame($a, $exit['origin_hex']['hex_id']);
      $this->assertSame($b, $exit['target_hex']['hex_id']);
    }
  }

  /**
   * Visibility and quest waypoints can reference custom authored hex IDs.
   */
  public function testNativeCustomHexReferencesUseH3(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $navigation = $this->createMock(NavigationService::class);
    $navigation->method('buildNavigationCapabilitiesWithQuestTargets')->willReturn([[
      'target_room_id' => 'b',
      'quest_reference' => TRUE,
      'origin_hex' => ['hex_id' => 'origin-alias', 'q' => 0, 'r' => 0],
      'target_hex' => ['hex_id' => 'destination-alias', 'q' => 1, 'r' => 0],
    ]]);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $result = (new MapVisualStateProjector($navigation))->project([
      'active_room_id' => 'a',
      'rooms' => [
        [
          'room_id' => 'a',
          'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => ['ORIGIN-ALIAS']],
          'hexes' => [['q' => 0, 'r' => 0, 'hex_id' => 'origin-alias', 'h3_index_res14' => $a]],
        ],
        [
          'room_id' => 'b',
          'metadata' => $marker,
          'hexes' => [['q' => 1, 'r' => 0, 'hex_id' => 'destination-alias', 'h3_index_res14' => $b]],
        ],
      ],
      'quest_summary' => ['active' => [['quest_id' => 'quest-1']]],
    ]);
    $this->assertSame([$a], $result['visibility']['visible_hex_ids_by_room']['a']);
    $exit = $result['topology']['rooms']['a']['exits'][0];
    $this->assertSame($a, $exit['origin_hex']['hex_id']);
    $this->assertSame($b, $exit['target_hex']['hex_id']);
  }

  /**
   * Projects every rotated building cell into the map's hexes.
   */
  public function testBuildingFootprintAppearsOnEveryOccupiedHex(): void {
    $room = [
      'room_id' => 'street',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor'],
        ['q' => 0, 'r' => 1, 'terrain_type' => 'stone_floor'],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor'],
      ],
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
    $state = (new MapVisualStateProjector())->project(['active_room_id' => 'street', 'rooms' => ['street' => $room]]);
    $hexes = $state['topology']['rooms']['street']['hexes'];
    $this->assertSame([TRUE, TRUE, FALSE], array_column($hexes, 'building_footprint'));
  }

  public function testSourceMapProjectionRequiresStagedAssetsAndKeepsPlacement(): void {
    $projector = new MapVisualStateProjector();
    $room = [
      'room_id' => 'island-room',
      'hexes' => [['q' => 0, 'r' => 0]],
      'metadata' => ['module_conversion' => ['source_scene' => [
        'conversion_state' => 'original_gameplay_generated_map_staged',
        'width_px' => 3984,
        'height_px' => 5082,
        'map_assets' => [
          'background' => ['url' => '/sites/default/files/island-map.webp', 'license_notice_url' => '/sites/default/files/island-map.LICENSE.txt', 'width' => 3984, 'height' => 5082],
          'tiles' => [
            ['url' => '/sites/default/files/island-tile.webp', 'license_notice_url' => '/sites/default/files/island-tile.LICENSE.txt', 'placement' => [
              'x' => 12.5, 'y' => 40, 'width' => 180, 'height' => 100,
              'rotation' => 15, 'alpha' => 0.8,
            ]],
          ],
        ],
      ]]],
    ];
    $payload = ['active_room_id' => 'island-room', 'rooms' => ['island-room' => $room]];
    $map = $projector->project($payload)['topology']['rooms']['island-room']['source_map'];
    $this->assertSame(3984, $map['width_px']);
    $this->assertSame(5082, $map['height_px']);
    $this->assertSame('/sites/default/files/island-map.webp', $map['background_url']);
    $this->assertSame(3984, $map['background_width_px']);
    $this->assertSame(5082, $map['background_height_px']);
    $this->assertSame('/sites/default/files/island-map.LICENSE.txt', $map['background_license_notice_url']);
    $this->assertSame([[
      'url' => '/sites/default/files/island-tile.webp',
      'license_notice_url' => '/sites/default/files/island-tile.LICENSE.txt',
      'x' => 12.5, 'y' => 40, 'width' => 180, 'height' => 100,
      'rotation' => 15, 'alpha' => 0.8,
    ]], $map['tiles']);
    $this->assertNull($map['alignment']);

    $payload['rooms']['island-room']['metadata']['module_conversion']['source_scene']['map_alignment'] = [
      'status' => 'reviewed',
      'origin_x_px' => 2000, 'origin_y_px' => 2500,
      'source_hex_radius_px' => 50, 'rotation_degrees' => 0,
    ];
    $aligned = $projector->project($payload)['topology']['rooms']['island-room']['source_map'];
    $this->assertSame(50, $aligned['alignment']['source_hex_radius_px']);
    $scene = &$payload['rooms']['island-room']['metadata']['module_conversion']['source_scene'];
    $scene['width_px'] = 5000;
    $scene['height_px'] = 5000;
    $scene['map_assets']['background']['width'] = 500;
    $scene['map_assets']['background']['height'] = 500;
    $this->assertSame(500, $projector->project($payload)['topology']['rooms']['island-room']['source_map']['background_width_px']);
    unset($scene);

    $payload['rooms']['island-room']['metadata']['module_conversion']['source_scene']['conversion_state'] = 'original_gameplay_generated_map_unattached';
    $this->assertNull($projector->project($payload)['topology']['rooms']['island-room']['source_map']);
  }

  public function testStagedSourceMapWithMissingPlacementFailsClosed(): void {
    $projector = new MapVisualStateProjector();
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('source_map_projection_invalid');
    $projector->project(['active_room_id' => 'island-room', 'rooms' => [
      'island-room' => [
        'room_id' => 'island-room',
        'metadata' => ['module_conversion' => ['source_scene' => [
          'conversion_state' => 'original_gameplay_generated_map_staged',
          'width_px' => 3984,
          'height_px' => 5082,
          'map_assets' => [
            'background' => ['url' => '/sites/default/files/island-map.webp', 'license_notice_url' => '/sites/default/files/island-map.LICENSE.txt'],
            'tiles' => [['url' => '/sites/default/files/island-tile.webp', 'license_notice_url' => '/sites/default/files/island-tile.LICENSE.txt', 'placement' => NULL]],
          ],
        ]]],
      ],
    ]]);
  }

  public function testSourceMapRejectsDistortedReviewedAlignment(): void {
    $projector = new MapVisualStateProjector();
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('source_map_alignment_invalid');
    $projector->project(['active_room_id' => 'room-a', 'rooms' => [
      'room-a' => [
        'room_id' => 'room-a',
        'metadata' => ['module_conversion' => ['source_scene' => [
          'conversion_state' => 'original_gameplay_generated_map_staged',
          'width_px' => 5000, 'height_px' => 5000,
          'map_assets' => [
            'background' => ['url' => '/map.png', 'license_notice_url' => '/map.LICENSE.txt', 'width' => 500, 'height' => 300],
            'tiles' => [],
          ],
          'map_alignment' => [
            'status' => 'reviewed', 'origin_x_px' => 2500, 'origin_y_px' => 2500,
            'source_hex_radius_px' => 100, 'rotation_degrees' => 0,
          ],
        ]]],
      ],
    ]]);
  }

  /**
   * Verifies the projector emits canonical room, connection, and occupant fields.
   */
  public function testProjectBuildsCanonicalVisualState(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'schema_version' => '9.9.9',
      'level_id' => 'level-1',
      'map_id' => 'map-1',
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'name' => 'Room A',
          'subtitle' => 'Downstairs',
          'description' => 'First room',
          'lighting' => 'normal',
          'room_type' => 'tavern',
          'size_category' => 'medium',
          'terrain' => ['type' => 'wood_floor', 'difficult_terrain' => FALSE],
          'gameplay_state' => [
            'explored' => TRUE,
            'visible_hex_ids' => ['room-a:0:0', 'room-a:2:-1'],
          ],
          'hexes' => [
            [
              'q' => 0,
              'r' => 0,
              'objects' => [
                [
                  'object_id' => 'table',
                  'label' => 'Table',
                  'blocks_movement' => TRUE,
                  'passable' => FALSE,
                  'movable' => TRUE,
                  'collectible' => FALSE,
                ],
              ],
            ],
            [
              'q' => 2,
              'r' => -1,
              'objects' => [],
            ],
          ],
          'interactables' => [
            [
              'interactable_id' => 'lever-1',
              'name' => 'Rune Lever',
              'description' => 'Opens the next door.',
              'hex' => ['q' => 0, 'r' => 0],
              'options' => ['Inspect', 'Pull'],
            ],
          ],
        ],
        'room-b' => [
          'room_id' => 'room-b',
          'name' => 'Room B',
          'description' => 'Second room',
          'lighting' => ['level' => 'dim_light'],
          'room_type' => 'hallway',
          'size_category' => 'small',
          'hexes' => [
            [
              'q' => 1,
              'r' => 0,
              'objects' => [],
            ],
          ],
        ],
      ],
      'connections' => [
        [
          'connection_id' => 'door-1',
          'from' => ['room_id' => 'room-a', 'q' => 0, 'r' => 0],
          'to' => ['room_id' => 'room-b', 'q' => 1, 'r' => 0],
          'type' => 'door',
          'is_known' => TRUE,
          'is_passable' => TRUE,
        ],
      ],
      'fog_mode' => 'hex',
      'entities' => [
        [
          'entity_type' => 'npc',
          'instance_id' => 'pc-1',
          'entity_ref' => ['content_id' => 'hero'],
          'placement' => [
            'room_id' => 'room-a',
            'hex' => ['q' => 0, 'r' => 0],
            'orientation' => 'sw',
          ],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Hero',
              'team' => 'player',
              'character_id' => 365,
              'portrait_url' => 'https://example.com/hero.png',
            ],
          ],
        ],
      ],
      'object_definitions' => [
        'table' => [
          'object_id' => 'table',
          'label' => 'Table',
          'category' => 'furniture',
          'visual' => [
            'sprite_id' => 'table',
            'orientation' => 's',
          ],
        ],
      ],
    ], [
      'campaign_id' => 94,
      'dungeon_level_id' => 'level-1',
    ], [
      'instance_id' => 'pc-1',
      'id' => 365,
    ]);

    $this->assertSame('1.0.0', $result['schema_version']);
    $this->assertSame(94, $result['map_meta']['campaign_id']);
    $this->assertSame('room-a', $result['map_meta']['active_room_id']);
    $this->assertSame('Downstairs', $result['topology']['rooms']['room-a']['subtitle']);
    $this->assertTrue($result['topology']['rooms']['room-a']['hex_bounds']['has_hexes']);
    $this->assertSame(2, $result['topology']['rooms']['room-a']['hex_bounds']['hex_count']);
    $this->assertSame(0, $result['topology']['rooms']['room-a']['hex_bounds']['min_q']);
    $this->assertSame(2, $result['topology']['rooms']['room-a']['hex_bounds']['max_q']);
    $this->assertSame(-1, $result['topology']['rooms']['room-a']['hex_bounds']['min_r']);
    $this->assertSame(0, $result['topology']['rooms']['room-a']['hex_bounds']['max_r']);

    $roomAHex00 = NULL;
    $roomAFilledHex = NULL;
    foreach ($result['topology']['rooms']['room-a']['hexes'] as $candidate) {
      if (!is_array($candidate)) {
        continue;
      }
      if ((int) ($candidate['q'] ?? 0) === 0 && (int) ($candidate['r'] ?? 0) === 0) {
        $roomAHex00 = $candidate;
      }
      if ((int) ($candidate['q'] ?? 0) === 1 && (int) ($candidate['r'] ?? 0) === -1) {
        $roomAFilledHex = $candidate;
      }
    }

    $this->assertNotNull($roomAHex00);
    $this->assertSame('room-a:0:0', $roomAHex00['hex_id']);
    $this->assertTrue($roomAHex00['is_visible']);
    $this->assertSame('normal', $roomAHex00['lighting']);
    $this->assertSame(0.0, $roomAHex00['elevation_ft']);

    $this->assertNull($roomAFilledHex);
    $this->assertFalse($result['topology']['rooms']['room-b']['state']['explored']);
    $this->assertSame('wood_floor', $result['topology']['rooms']['room-a']['terrain']['type']);
    $this->assertSame('dim_light', $result['topology']['rooms']['room-b']['lighting']);

    $roomBHex00 = NULL;
    foreach ($result['topology']['rooms']['room-b']['hexes'] as $candidate) {
      if (!is_array($candidate)) {
        continue;
      }
      if ((int) ($candidate['q'] ?? 0) === 1 && (int) ($candidate['r'] ?? 0) === 0) {
        $roomBHex00 = $candidate;
      }
    }
    $this->assertNotNull($roomBHex00);
    $this->assertSame('dim_light', $roomBHex00['lighting']);
    $this->assertSame(0.0, $roomBHex00['elevation_ft']);
    $this->assertSame('room-a:0:0:table:0', $roomAHex00['objects'][0]['object_instance_id']);
    $this->assertSame('room-a:0:0', $roomAHex00['objects'][0]['placement']['hex_id']);
    $this->assertSame('n', $roomAHex00['objects'][0]['orientation']);
    $this->assertTrue($roomAHex00['objects'][0]['blocks_movement']);
    $this->assertFalse($roomAHex00['objects'][0]['passable']);
    $this->assertTrue($roomAHex00['objects'][0]['movable']);
    $this->assertSame('Rune Lever', $result['topology']['rooms']['room-a']['interactables'][0]['label']);
    $this->assertSame(['Inspect', 'Pull'], $result['topology']['rooms']['room-a']['interactables'][0]['options']);
    $this->assertSame(['q' => 0, 'r' => 0], $result['topology']['rooms']['room-a']['interactables'][0]['position']);
    $this->assertSame('room-a', $result['topology']['connections'][0]['from_room_id']);
    $this->assertSame('room-a:0:0', $result['topology']['connections'][0]['from_hex_id']);
    $this->assertSame(0, $result['topology']['connections'][0]['from']['q']);
    $this->assertSame(0, $result['topology']['connections'][0]['from']['r']);
    $this->assertSame('room-b', $result['topology']['rooms']['room-a']['exits'][0]['target_room_id']);
    $this->assertSame('door-1', $result['topology']['rooms']['room-a']['exits'][0]['connection_id']);
    $this->assertTrue($result['topology']['rooms']['room-a']['exits'][0]['is_passable']);
    $this->assertSame('room-a:0:0', $result['topology']['rooms']['room-a']['exits'][0]['origin_hex']['hex_id']);
    $this->assertSame('room-b:1:0', $result['topology']['rooms']['room-a']['exits'][0]['target_hex']['hex_id']);
    $this->assertSame('room-a', $result['topology']['rooms']['room-b']['exits'][0]['target_room_id']);
    $this->assertSame('room-b:1:0', $result['topology']['rooms']['room-b']['exits'][0]['origin_hex']['hex_id']);
    $this->assertSame('room-a:0:0', $result['topology']['rooms']['room-b']['exits'][0]['target_hex']['hex_id']);
    $this->assertSame('room', $result['topology']['rooms']['room-b']['exits'][0]['destination_type']);
    $this->assertSame('room-a', $result['topology']['rooms']['room-b']['exits'][0]['destination_id']);
    $this->assertSame('pc-1', $result['occupants']['party'][0]['occupant_id']);
    $this->assertSame(365, $result['occupants']['party'][0]['character_id']);
    $this->assertSame('room-a:0:0', $result['occupants']['party'][0]['hex_id']);
    $this->assertSame('sw', $result['occupants']['party'][0]['placement']['orientation']);
    $this->assertArrayNotHasKey('destroyed', $result['occupants']['party'][0]['state']);
    $this->assertSame('actor-roster-v1', $result['actor_roster']['schema_version']);
    $this->assertSame('room-a', $result['actor_roster']['room_id']);
    $this->assertSame('party', $result['actor_roster']['default_filter']);
    $this->assertSame('party', $result['actor_roster']['entries'][0]['side']);
    $this->assertSame('character', $result['actor_roster']['entries'][0]['sheet_ref']['sheet_type']);
    $this->assertSame('dungeoncrawler_content.character_view', $result['actor_roster']['entries'][0]['sheet_ref']['route_name']);
    $this->assertSame(365, $result['actor_roster']['entries'][0]['sheet_ref']['route_params']['character_id']);
    $this->assertSame('props', $result['presentation']['object_definitions']['table']['visual']['layer']);
    $this->assertTrue($result['presentation']['object_definitions']['table']['movement']['passable']);
    $this->assertFalse($result['presentation']['object_definitions']['table']['movement']['blocks_movement']);
    $this->assertSame('hex', $result['visibility']['fog_mode']);
    $this->assertSame('Npc', $result['presentation']['legend']['occupant_types']['npc']['label']);
    $this->assertSame('Door', $result['presentation']['legend']['connection_types']['door']['label']);
    $this->assertSame('Wood Floor', $result['presentation']['legend']['terrain_types']['wood_floor']['label']);
    $this->assertSame('Floor', $result['presentation']['legend']['terrain_types']['floor']['label']);
    $this->assertSame(['room-a'], $result['visibility']['discovered_room_ids']);
  }

  /**
   * Verifies authored entry hex controls is_entry and grid origin.
   */
  public function testProjectUsesAuthoredEntryHexForOrigin(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [
            ['q' => 0, 'r' => 0],
            ['q' => 3, 'r' => -2, 'is_entry' => TRUE],
            ['q' => 4, 'r' => -2],
          ],
        ],
      ],
    ], [], []);

    $this->assertSame(3, $result['map_meta']['hex_grid']['origin']['q']);
    $this->assertSame(-2, $result['map_meta']['hex_grid']['origin']['r']);

    $hex00 = NULL;
    $hexEntry = NULL;
    foreach ($result['topology']['rooms']['room-a']['hexes'] as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      if ((int) ($hex['q'] ?? 0) === 0 && (int) ($hex['r'] ?? 0) === 0) {
        $hex00 = $hex;
      }
      if ((int) ($hex['q'] ?? 0) === 3 && (int) ($hex['r'] ?? 0) === -2) {
        $hexEntry = $hex;
      }
    }

    $this->assertNotNull($hex00);
    $this->assertNotNull($hexEntry);
    $this->assertFalse((bool) ($hex00['is_entry'] ?? FALSE));
    $this->assertTrue((bool) ($hexEntry['is_entry'] ?? FALSE));
  }

  public function testProjectUsesEntryPortAndDoesNotInventFloorInsideBounds(): void {
    $projector = new MapVisualStateProjector();
    $room = [
      'room_id' => 'island-room',
      'hexes' => [
        ['q' => -3, 'r' => 0],
        ['q' => 0, 'r' => 0],
        ['q' => 3, 'r' => 0],
      ],
      'entry_points' => [['q' => -3, 'r' => 0, 'is_default' => TRUE]],
    ];
    $result = $projector->project([
      'active_room_id' => 'island-room',
      'rooms' => ['island-room' => $room],
    ]);
    $hexes = $result['topology']['rooms']['island-room']['hexes'];
    $this->assertCount(3, $hexes);
    $this->assertSame(-3, $result['map_meta']['hex_grid']['origin']['q']);
    $this->assertSame(0, $result['map_meta']['hex_grid']['origin']['r']);
    $this->assertSame([TRUE, FALSE, FALSE], array_column($hexes, 'is_entry'));
  }

  public function testProjectRejectsEntryPortOutsideAuthoredFootprint(): void {
    $projector = new MapVisualStateProjector();
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('authored entry is outside its hex footprint');
    $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [['q' => 0, 'r' => 0]],
          'entry_points' => [['q' => 2, 'r' => 1, 'is_default' => TRUE]],
        ],
      ],
    ]);
  }

  /**
   * Verifies missing connection endpoint hexes do not project fake origin ids.
   */
  public function testProjectLeavesConnectionHexIdsBlankWhenEndpointsAreMissing(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [['q' => 0, 'r' => 0]],
        ],
        'room-b' => [
          'room_id' => 'room-b',
          'hexes' => [['q' => 1, 'r' => 0]],
        ],
      ],
      'connections' => [
        [
          'connection_id' => 'open-1',
          'from_room' => 'room-a',
          'to_room' => 'room-b',
          'type' => 'open_passage',
        ],
      ],
    ], [], []);

    $this->assertSame('', $result['topology']['connections'][0]['from_hex_id']);
    $this->assertSame('', $result['topology']['connections'][0]['to_hex_id']);
    $this->assertTrue($result['topology']['connections'][0]['is_discovered']);
    $this->assertSame('visible', $result['topology']['connections'][0]['visibility_state']);
  }

  /**
   * Verifies projector accepts hex_map connections and derives canonical implicit ids.
   */
  public function testProjectNormalizesHexMapConnectionIdsCanonically(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [['q' => 0, 'r' => 0]],
        ],
        'room-b' => [
          'room_id' => 'room-b',
          'hexes' => [['q' => 1, 'r' => 0]],
        ],
      ],
      'hex_map' => [
        'connections' => [
          [
            'from_room_id' => 'room-a',
            'to_room_id' => 'room-b',
            'type' => 'passage',
            'from' => ['q' => 0, 'r' => 0],
            'to' => ['q' => 1, 'r' => 0],
          ],
        ],
      ],
    ], [], []);

    $this->assertCount(1, $result['topology']['connections']);
    $this->assertSame('room-a__room-b__passage__0:0__1:0', $result['topology']['connections'][0]['connection_id']);
    $this->assertSame('room-a__room-b__passage__0:0__1:0', $result['topology']['rooms']['room-a']['exits'][0]['connection_id']);
  }

  /**
   * Verifies occupant presentation includes role and is_merchant fields.
   */
  public function testOccupantPresentationIncludesMerchantAndRole(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [['q' => 0, 'r' => 0]],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'npc',
          'entity_instance_id' => 'npc-shopkeeper',
          'entity_ref' => ['content_id' => 'guildsmith'],
          'placement' => [
            'room_id' => 'room-a',
            'hex' => ['q' => 0, 'r' => 0],
          ],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Guild Smith',
              'role' => 'blacksmith',
              'portrait_url' => 'https://example.com/smith.png',
            ],
          ],
        ],
        [
          'entity_type' => 'npc',
          'entity_instance_id' => 'npc-guard',
          'entity_ref' => ['content_id' => 'city-guard'],
          'placement' => [
            'room_id' => 'room-a',
            'hex' => ['q' => 0, 'r' => 0],
          ],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'City Guard',
              'occupation' => 'guard',
            ],
          ],
        ],
        [
          'entity_type' => 'npc',
          'entity_instance_id' => 'npc-vendor-explicit',
          'entity_ref' => ['content_id' => 'potion-vendor'],
          'placement' => [
            'room_id' => 'room-a',
            'hex' => ['q' => 0, 'r' => 0],
          ],
          'state' => [
            'merchant_enabled' => TRUE,
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Potion Seller',
            ],
          ],
        ],
      ],
    ], [], []);

    $occupants = array_merge(
      $result['occupants']['party'] ?? [],
      $result['occupants']['entities'] ?? []
    );
    $byId = [];
    foreach ($occupants as $occ) {
      $byId[$occ['occupant_id']] = $occ;
    }

    // Blacksmith: keyword-detected as merchant, role from metadata.
    $this->assertTrue($byId['npc-shopkeeper']['presentation']['is_merchant'], 'Blacksmith NPC detected as merchant via keyword');
    $this->assertSame('blacksmith', $byId['npc-shopkeeper']['presentation']['role'], 'Role emitted from metadata.role');
    $this->assertSame('https://example.com/smith.png', $byId['npc-shopkeeper']['presentation']['portrait_url']);

    // City guard: not a merchant, role from occupation fallback.
    $this->assertFalse($byId['npc-guard']['presentation']['is_merchant'], 'Guard NPC not flagged as merchant');
    $this->assertSame('guard', $byId['npc-guard']['presentation']['role'], 'Role falls back to metadata.occupation');

    // Explicit merchant_enabled flag.
    $this->assertTrue($byId['npc-vendor-explicit']['presentation']['is_merchant'], 'Explicit merchant_enabled flag detected');
    $this->assertSame('', $byId['npc-vendor-explicit']['presentation']['role'], 'Role is empty string when no role/occupation');
  }

  /**
   * Actor roster projection preserves side and sheet contract for mixed actors.
   */
  public function testProjectBuildsActorRosterForMixedSides(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 2, 'r' => 0]],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'player_character',
          'entity_instance_id' => 'pc-1',
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 0, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Hero',
              'team' => 'player',
              'character_id' => 365,
              'campaign_character_id' => 1001,
            ],
          ],
        ],
        [
          'entity_type' => 'npc',
          'entity_instance_id' => 'npc-skeleton-a',
          'entity_ref' => ['content_id' => 'skeleton_guard'],
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 1, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Skeleton Guard',
              'team' => 'enemy',
              'initiative' => 18,
            ],
          ],
        ],
        [
          'entity_type' => 'hazard',
          'entity_instance_id' => 'hazard-spike-trap',
          'entity_ref' => ['content_id' => 'spike_trap'],
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 2, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Spike Trap',
            ],
          ],
        ],
      ],
    ], ['campaign_id' => 42], ['instance_id' => 'pc-1', 'id' => 365]);

    $this->assertSame('actor-roster-v1', $result['actor_roster']['schema_version']);
    $this->assertCount(3, $result['actor_roster']['entries']);
    $byRuntimeId = [];
    foreach ($result['actor_roster']['entries'] as $entry) {
      $byRuntimeId[$entry['runtime_instance_id']] = $entry;
    }

    $this->assertSame('party', $byRuntimeId['pc-1']['side']);
    $this->assertSame('character', $byRuntimeId['pc-1']['sheet_ref']['sheet_type']);
    $this->assertSame('hostile', $byRuntimeId['npc-skeleton-a']['side']);
    $this->assertSame('actor', $byRuntimeId['npc-skeleton-a']['sheet_ref']['sheet_type']);
    $this->assertSame('hazard', $byRuntimeId['hazard-spike-trap']['side']);
    $this->assertSame('actor', $byRuntimeId['hazard-spike-trap']['sheet_ref']['sheet_type']);
  }

  /**
   * Duplicate runtime rows must collapse to one logical actor in room projections.
   */
  public function testProjectDedupesLogicalDuplicateRoomActors(): void {
    $projector = new MapVisualStateProjector();

    $result = $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 2, 'r' => 0], ['q' => 3, 'r' => 0]],
        ],
      ],
      'entities' => [
        [
          'entity_type' => 'player_character',
          'entity_instance_id' => 'pc-816-992',
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 0, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Burasco',
              'team' => 'player',
              'character_id' => 992,
              'campaign_character_id' => 992,
              'source_character_id' => 4773,
              'runtime_entity_id' => 'pc-816-992',
            ],
          ],
        ],
        [
          'entity_type' => 'player_character',
          'entity_instance_id' => 'pc-816-811',
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 1, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Burasco',
              'team' => 'player',
              'character_id' => 811,
              'campaign_character_id' => 811,
              'source_character_id' => 4773,
              'runtime_entity_id' => 'pc-816-811',
            ],
          ],
        ],
        [
          'entity_type' => 'npc',
          'entity_instance_id' => 'familiar-4773',
          'entity_ref' => ['content_id' => 'familiar_weasel'],
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 2, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Mimi',
              'team' => 'ally',
              'character_id' => 931,
              'campaign_character_id' => 931,
              'runtime_entity_id' => 'familiar-4773',
              'follower_kind' => 'familiar',
              'owner_character_id' => 992,
              'owner_source_character_id' => 4773,
              'follower_source_character_id' => 3239,
            ],
          ],
        ],
        [
          'entity_type' => 'npc',
          'entity_instance_id' => 'familiar-4773-dup',
          'entity_ref' => ['content_id' => 'familiar_weasel'],
          'placement' => ['room_id' => 'room-a', 'hex' => ['q' => 3, 'r' => 0]],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => 'Mimi',
              'team' => 'ally',
              'character_id' => 944,
              'campaign_character_id' => 944,
              'runtime_entity_id' => 'familiar-4773-dup',
              'follower_kind' => 'familiar',
              'owner_character_id' => 992,
              'owner_source_character_id' => 4773,
              'follower_source_character_id' => 3239,
            ],
          ],
        ],
      ],
    ], ['campaign_id' => 816], ['instance_id' => 'pc-816-992', 'id' => 4773]);

    $occupants = array_merge(
      $result['occupants']['party'] ?? [],
      $result['occupants']['entities'] ?? []
    );
    $this->assertCount(2, $occupants);
    $this->assertSame(['Burasco', 'Mimi'], array_values(array_map(
      static fn(array $occupant): string => (string) ($occupant['label'] ?? ''),
      $occupants
    )));

    $this->assertCount(2, $result['actor_roster']['entries']);
    $byRuntimeId = [];
    foreach ($result['actor_roster']['entries'] as $entry) {
      $byRuntimeId[$entry['runtime_instance_id']] = $entry;
    }
    $this->assertArrayHasKey('pc-816-992', $byRuntimeId);
    $this->assertArrayHasKey('familiar-4773', $byRuntimeId);
    $this->assertArrayNotHasKey('pc-816-811', $byRuntimeId);
    $this->assertArrayNotHasKey('familiar-4773-dup', $byRuntimeId);
    $this->assertSame('follower', $byRuntimeId['familiar-4773']['actor_kind']);
    $this->assertSame('follower', $byRuntimeId['familiar-4773']['sheet_ref']['sheet_type']);
  }

  /**
   * Quest destinations are surfaced as synthetic exits in the active room.
   */
  public function testProjectAddsQuestDestinationExitForActiveRoom(): void {
    $navigation = $this->createMock(NavigationService::class);
    $navigation->expects($this->once())->method('buildNavigationCapabilitiesWithQuestTargets')
      ->willReturn([[
        'target_room_id' => 'room-b',
        'quest_reference' => TRUE,
        'quest_ids' => ['quest-1'],
      ]]);
    $projector = new MapVisualStateProjector($navigation);

    $result = $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'name' => 'Room A',
          'hexes' => [['q' => 0, 'r' => 0]],
        ],
        'room-b' => [
          'room_id' => 'room-b',
          'name' => 'Room B',
          'hexes' => [['q' => 1, 'r' => 0]],
        ],
      ],
      'connections' => [],
      'quest_summary' => [
        'active' => [
          [
            'quest_id' => 'quest-1',
            'generated_objectives' => [
              [
                'phase' => 1,
                'objectives' => [
                  ['destination_id' => 'room-b'],
                ],
              ],
            ],
          ],
        ],
      ],
    ], [], []);

    $exits = $result['topology']['rooms']['room-a']['exits'] ?? [];
    $this->assertCount(1, $exits);
    $this->assertSame('room-b', (string) ($exits[0]['target_room_id'] ?? ''));
    $this->assertTrue(!empty($exits[0]['quest_reference']));
    $this->assertSame(['quest-1'], (array) ($exits[0]['quest_ids'] ?? []));
  }

  /**
   * Invalid quest destination references hard-fail visual projection.
   */
  public function testProjectRejectsInvalidQuestDestinationContract(): void {
    $navigation = $this->createMock(NavigationService::class);
    $navigation->method('buildNavigationCapabilitiesWithQuestTargets')
      ->willThrowException(new \InvalidArgumentException('Quest destination contract violation'));
    $projector = new MapVisualStateProjector($navigation);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Quest destination contract violation');

    $projector->project([
      'active_room_id' => 'room-a',
      'rooms' => [
        'room-a' => [
          'room_id' => 'room-a',
          'name' => 'Room A',
          'hexes' => [['q' => 0, 'r' => 0]],
        ],
      ],
      'connections' => [],
      'quest_summary' => [
        'active' => [
          [
            'quest_id' => 'quest-1',
            'generated_objectives' => [
              [
                'phase' => 1,
                'objectives' => [
                  ['destination_id' => 'missing-room'],
                ],
              ],
            ],
          ],
        ],
      ],
    ], [], []);
  }

}
