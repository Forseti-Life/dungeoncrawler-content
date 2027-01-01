<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests native movement against campaign-owned hex state.
 *
 * @group dungeoncrawler_content
 */
class NativeHexMovementServiceTest extends UnitTestCase {

  public function testStructuredClientPathValidatesCrossSurfaceEdge(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)");
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, is_active INTEGER)");
    $start = '8e754e64992d6df';
    $target = H3SpatialHelper::h3CellAtOffset($start, 1, 0);
    foreach ([[0, 'upper', $start], [-1, 'lower', $target]] as [$level, $room, $h14]) {
      $map = 'map-' . $room;
      $database->insert('dc_campaign_maps')->fields([
        'campaign_id' => 42,
        'dungeon_id' => $map,
        'world_id' => 'world',
        'level_id' => $level,
      ])->execute();
      $layout = [
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [[
          'q' => $level === 0 ? 0 : 1,
          'r' => 0,
          'h3_index_res14' => $h14,
          'terrain_type' => $level === 0 ? 'grass' : 'rough_stone',
          'elevation_ft' => 0,
          'objects' => [],
        ]],
      ];
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 42,
        'room_id' => $room,
        'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR),
      ])->execute();
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => $map,
        'room_id' => $room,
        'h3_index' => $h14,
        'cell_role' => 'room_hex',
        'h3_resolution' => 14,
        'source_q' => $level === 0 ? 0 : 1,
        'source_r' => 0,
      ])->execute();
    }
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->expects(self::never())->method('forResolvedActor');
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    $result = $service->planMove(
      42,
      'actor',
      $target,
      1,
      [
        'id' => 1,
        'instance_id' => 'actor',
        'h3_index' => $start,
        'dungeon_id' => 'map-upper',
        'world_id' => 'world',
        'level_id' => 0,
        'level_q' => 0,
        'level_r' => 0,
      ],
      client_h3_path: [$start, $target],
      client_destination: [
        'worldId' => 'world',
        'levelId' => -1,
        'dungeonId' => 'map-lower',
        'roomId' => 'lower',
        'q' => 1,
        'r' => 0,
      ],
      client_path_steps: [
        ['h14' => $start, 'worldId' => 'world', 'levelId' => 0],
        ['h14' => $target, 'worldId' => 'world', 'levelId' => -1],
      ],
    );

    $this->assertSame(-1, $result['destination']['level_id']);
    $this->assertSame('map-lower', $result['destination']['dungeon_id']);
    $this->assertSame($target, $result['destination']['h3_index_res14']);
    $this->assertCount(2, $result['path_steps']);
  }

  public function testClientCanonicalDestinationDoesNotRequireServerIndex(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $service = new NativeHexMovementService(
      $database,
      $this->createMock(NativeH3ScopeService::class),
      new MovementResolverService(new HexUtilityService()),
    );
    $start = '8e754e64992d6df';
    $target = H3SpatialHelper::h3CellAtOffset($start, 1, 0);

    $result = $service->planMove(
      42,
      'actor',
      $target,
      PHP_INT_MAX,
      [
        'id' => 1,
        'instance_id' => 'actor',
        'h3_index' => $start,
        'dungeon_id' => 'origin-map',
        'world_id' => 'world',
        'level_id' => 0,
        'level_q' => 0,
        'level_r' => 0,
      ],
      client_h3_path: [$start, $target],
      client_destination: [
        'worldId' => 'world',
        'levelId' => -1,
        'dungeonId' => 'loaded-lower-map',
        'roomId' => 'loaded-lower-room',
        'q' => 1,
        'r' => 0,
      ],
    );

    $this->assertSame('loaded-lower-map', $result['destination']['dungeon_id']);
    $this->assertSame('loaded-lower-room', $result['destination']['room_id']);
    $this->assertSame(-1, $result['destination']['level_id']);
  }

  public function testStructuredClientPathPreservesClientAuthority(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)");
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, is_active INTEGER)");
    $start = '8e754e64992d6df';
    $target = H3SpatialHelper::h3CellAtOffset($start, 1, 0);
    foreach ([[0, 'upper', $start, 0], [-1, 'lower', $target, 6]] as [$level, $room, $h14, $elevation]) {
      $map = 'map-' . $room;
      $database->insert('dc_campaign_maps')->fields([
        'campaign_id' => 42, 'dungeon_id' => $map, 'world_id' => 'world', 'level_id' => $level,
      ])->execute();
      $layout = [
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [[
          'q' => $level === 0 ? 0 : 1, 'r' => 0, 'h3_index_res14' => $h14,
          'terrain_type' => 'rough_stone', 'elevation_ft' => $elevation, 'objects' => [],
        ]],
      ];
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 42, 'room_id' => $room,
        'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR),
      ])->execute();
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => $map, 'room_id' => $room, 'h3_index' => $h14,
        'cell_role' => 'room_hex', 'h3_resolution' => 14,
        'source_q' => $level === 0 ? 0 : 1, 'source_r' => 0,
      ])->execute();
    }
    $service = new NativeHexMovementService(
      $database,
      $this->createMock(NativeH3ScopeService::class),
      new MovementResolverService(new HexUtilityService()),
    );
    $actor = [
      'id' => 1, 'instance_id' => 'actor', 'h3_index' => $start,
      'dungeon_id' => 'map-upper', 'world_id' => 'world', 'level_id' => 0,
      'level_q' => 0, 'level_r' => 0,
    ];
    $sixFeet = $service->planMove(
      42, 'actor', $target, 1, $actor,
      client_h3_path: [$start, $target],
      client_destination: ['worldId' => 'world', 'levelId' => -1],
      client_path_steps: [
        ['h14' => $start, 'worldId' => 'world', 'levelId' => 0],
        ['h14' => $target, 'worldId' => 'world', 'levelId' => -1],
      ],
    );
    $this->assertSame(-1, $sixFeet['destination']['level_id']);

    $sameCell = $service->planMove(
      42, 'actor', $start, 1, $actor,
      client_h3_path: [$start, $start],
      client_destination: ['worldId' => 'world', 'levelId' => -1],
      client_path_steps: [
        ['h14' => $start, 'worldId' => 'world', 'levelId' => 0],
        ['h14' => $start, 'worldId' => 'world', 'levelId' => -1],
      ],
    );
    $this->assertSame('destination_not_indexed', $sameCell['code']);
  }

  public function testClientPathIsAcceptedWithoutServerPathfinding(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 42,
      'dungeon_id' => 'destination-map-lower',
      'world_id' => 'world',
      'level_id' => -1,
    ])->execute();
    $target = H3SpatialHelper::h3CellAtOffset('8e754e64992d6df', 2, 0);
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'destination-map-lower',
      'room_id' => 'destination-room',
      'h3_index' => $target,
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'source_q' => 2,
      'source_r' => 0,
    ])->execute();
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->expects(self::never())->method('forResolvedActor');
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    $path = [
      '8e754e64992d6df',
      H3SpatialHelper::h3CellAtOffset('8e754e64992d6df', 1, 0),
      $target,
    ];
    $result = $service->planMove(
      42,
      'actor',
      $target,
      PHP_INT_MAX,
      [
        'id' => 1,
        'instance_id' => 'actor',
        'h3_index' => $path[0],
        'dungeon_id' => 'origin-map',
        'world_id' => 'world',
        'level_id' => 0,
        'level_q' => 0,
        'level_r' => 0,
      ],
      client_h3_path: $path,
      client_destination: [
        'worldId' => 'world',
        'levelId' => -1,
      ],
    );

    $this->assertSame(
      $path,
      array_column($result['h3_path'], 'h3_index_res14'),
    );
    $this->assertSame('destination-map-lower', $result['destination']['dungeon_id']);
    $this->assertSame(-1, $result['destination']['level_id']);
    $this->assertSame($target, $result['destination']['h3_index_res14']);
    $this->assertArrayHasKey('client_path_accept_ms', $result['stage_timings_ms']);
  }

  /**
   * Routes across room representations and respects doors and occupancy.
   */
  public function testMovementUsesLoadedSharedHexState(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, fog_state TEXT)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $a = '8e754e64992d6df';
    $b = H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $c = H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $hex = static fn(int $q, string $cell, array $objects = []): array => [
      'q' => $q,
      'r' => 0,
      'h3_index_res14' => $cell,
      'terrain_type' => 'stone_floor',
      'objects' => $objects,
    ];
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $district = ['metadata' => $metadata, 'hexes' => [$hex(0, $a), $hex(1, $b), $hex(2, $c)]];
    $room = ['metadata' => $metadata, 'hexes' => [$hex(0, $b)]];
    foreach (['district' => $district, 'room' => $room] as $id => $layout) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 42,
        'room_id' => $id,
        'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR),
        'contents_data' => '{"obstacles":[]}',
      ])->execute();
    }
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 42, 'dungeon_id' => 'map', 'dungeon_data' => '{}',
    ])->execute();
    foreach ([['district', $a, 0], ['room', $b, 1]] as [$room_id, $cell, $q]) {
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => 'map', 'room_id' => $room_id, 'h3_index' => $cell,
        'cell_role' => 'room_hex', 'h3_resolution' => 14, 'source_q' => $q, 'source_r' => 0,
      ])->execute();
    }
    $database->insert('dc_campaign_district_states')->fields([
      'campaign_id' => 42, 'room_id' => 'room',
      'fog_state' => json_encode(['visible_hex_ids' => [$b]], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 42,
      'instance_id' => 'actor',
      'position_h3' => $a,
      'position_world_id' => '',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $scope = [
      'h3_index_res14' => $a,
      'level_q' => 0,
      'level_r' => 0,
      'display_resolution' => 14,
      'room_dungeons' => ['district' => 'map', 'room' => 'map'],
      'cells_by_room' => [
        'district' => [
          $a => '0:0:0:0',
          $b => '1:0:1:0',
          $c => '2:0:2:0',
        ],
        'room' => [
          $b => '1:0:1:0',
        ],
      ],
    ];
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturnCallback(static function () use (&$scope): array {
      return $scope;
    });
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    $actor_position = [
      'id' => 1,
      'instance_id' => 'actor',
      'h3_index' => $a,
      'dungeon_id' => 'map',
      'world_id' => '',
      'level_id' => 0,
      'level_q' => 0,
      'level_r' => 0,
    ];
    $result = $service->planMove(42, 'actor', $c, 20, $actor_position);
    $this->assertSame(10, $result['cost']);
    $this->assertSame($a, $result['starting_h3']);
    $this->assertSame('district', $result['destination']['room_id']);
    $this->assertSame($c, $result['destination']['h3_index_res14']);
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', 'outside', 20, $actor_position));
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2,
      'campaign_id' => 42,
      'instance_id' => 'other',
      'position_h3' => $b,
      'position_world_id' => '',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', $c, 20, $actor_position));
    $database->update('dc_campaign_characters')->fields([
      'position_h3' => $c,
    ])->condition('instance_id', 'other')->execute();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', $c, 20, $actor_position));
    $database->update('dc_campaign_characters')->fields([
      'position_h3' => NULL,
    ])->condition('instance_id', 'other')->execute();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', 'outside', 20, $actor_position));
    try {
      $service->planMove(42, 'actor', $c, 20, $actor_position);
      $this->fail('An in-scope actor must have an authoritative hex.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('has no hex position', $exception->getMessage());
    }
    $database->update('dc_campaign_characters')->fields([
      'position_h3' => $b,
      'position_level_id' => -1,
    ])->condition('instance_id', 'other')->execute();
    $this->assertSame(10, $service->planMove(42, 'actor', $c, 20, $actor_position)['cost']);
    unset($scope['cells_by_room']['district'][$a]);
    try {
      $service->planMove(42, 'actor', $c, 20, $actor_position);
      $this->fail('Movement must require the actor hex to be loaded.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('missing the actor hex', $exception->getMessage());
    }
  }

  /**
   * Adjacent hexes differing by five feet or less are normal movement.
   */
  public function testElevationStepsWithinFiveFeetAreNormalMovement(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $base = '8e754e64992d6df';
    $cells = [];
    foreach ([0, 1, 2, 3, 4] as $step) {
      $cells[] = H3SpatialHelper::h3CellAtOffset($base, $step, 0);
    }
    $hexes = [];
    $scope_cells = [];
    foreach ($cells as $index => $cell) {
      $hexes[] = [
        'q' => $index,
        'r' => 0,
        'h3_index_res14' => $cell,
        'terrain_type' => 'stone_floor',
        'elevation_ft' => 5 * $index,
        'objects' => [],
      ];
      $scope_cells[$cell] = $index . ':0:' . $index . ':0';
    }
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 43,
      'room_id' => 'district',
      'layout_data' => json_encode(['metadata' => $metadata, 'hexes' => $hexes], JSON_THROW_ON_ERROR),
      'contents_data' => '{"obstacles":[]}',
    ])->execute();
    foreach ($cells as $index => $cell) {
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => 'district',
        'room_id' => 'district',
        'h3_index' => $cell,
        'cell_role' => 'room_hex',
        'h3_resolution' => 14,
        'source_q' => $index,
        'source_r' => 0,
      ])->execute();
    }
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 43,
      'instance_id' => 'actor',
      'position_h3' => $cells[0],
      'position_world_id' => 'world',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $scope = [
      'h3_index_res14' => $cells[0],
      'level_q' => 0,
      'level_r' => 0,
      'display_resolution' => 14,
      'world_id' => 'world',
      'level_id' => 0,
      'dungeon_ids' => ['district'],
      'adjacent_dungeon_ids' => [],
      'room_dungeons' => ['district' => 'district'],
      'cells_by_room' => ['district' => $scope_cells],
      'full_district' => FALSE,
    ];
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn($scope);
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    $actor_position = [
      'id' => 1,
      'instance_id' => 'actor',
      'h3_index' => $cells[0],
      'dungeon_id' => 'district',
      'world_id' => 'world',
      'level_id' => 0,
      'level_q' => 0,
      'level_r' => 0,
    ];

    $walk = $service->planMove(43, 'actor', $cells[1], 30, $actor_position);
    $this->assertSame(5, $walk['cost']);
    $this->assertSame(0, $walk['destination']['level_id']);
    $this->assertSame($cells[1], $walk['destination']['h3_index_res14']);
    $this->assertSame([$cells[0], $cells[1]], array_column($walk['h3_path'], 'h3_index_res14'));

    $climb = $service->planMove(43, 'actor', $cells[4], 30, $actor_position);
    $this->assertArrayNotHasKey('error', $climb);
    $this->assertSame(20, $climb['cost']);
    $this->assertSame(0, $climb['destination']['level_id']);
    $this->assertSame('district', $climb['destination']['room_id']);
    $this->assertSame($cells[4], $climb['destination']['h3_index_res14']);
    $this->assertSame($cells, array_column($climb['h3_path'], 'h3_index_res14'));
  }

  /**
   * Adjacent hexes differing by more than five feet are blocked.
   */
  public function testElevationBorderGreaterThanFiveFeetIsBlocked(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $base = '8e754e64992d6df';
    $cells = [];
    foreach ([0, 1, 2] as $step) {
      $cells[] = H3SpatialHelper::h3CellAtOffset($base, $step, 0);
    }
    $elevations = [0, 10, 20];
    $hexes = [];
    $scope_cells = [];
    foreach ($cells as $index => $cell) {
      $hexes[] = [
        'q' => $index,
        'r' => 0,
        'h3_index_res14' => $cell,
        'terrain_type' => 'stone_floor',
        'elevation_ft' => $elevations[$index],
        'objects' => [],
      ];
      $scope_cells[$cell] = $index . ':0:' . $index . ':0';
    }
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 43,
      'room_id' => 'district',
      'layout_data' => json_encode(['metadata' => $metadata, 'hexes' => $hexes], JSON_THROW_ON_ERROR),
      'contents_data' => '{"obstacles":[]}',
    ])->execute();
    foreach ($cells as $index => $cell) {
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => 'district',
        'room_id' => 'district',
        'h3_index' => $cell,
        'cell_role' => 'room_hex',
        'h3_resolution' => 14,
        'source_q' => $index,
        'source_r' => 0,
      ])->execute();
    }
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 43,
      'instance_id' => 'actor',
      'position_h3' => $cells[0],
      'position_world_id' => 'world',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $scope = [
      'h3_index_res14' => $cells[0],
      'level_q' => 0,
      'level_r' => 0,
      'display_resolution' => 14,
      'world_id' => 'world',
      'level_id' => 0,
      'dungeon_ids' => ['district'],
      'adjacent_dungeon_ids' => [],
      'room_dungeons' => ['district' => 'district'],
      'cells_by_room' => ['district' => $scope_cells],
      'full_district' => FALSE,
    ];
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn($scope);
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    $actor_position = [
      'id' => 1,
      'instance_id' => 'actor',
      'h3_index' => $cells[0],
      'dungeon_id' => 'district',
      'world_id' => 'world',
      'level_id' => 0,
      'level_q' => 0,
      'level_r' => 0,
    ];

    $blocked = $service->planMove(43, 'actor', $cells[1], 30, $actor_position);
    $this->assertSame('Movement crosses an elevation border greater than 5 ft.', $blocked['error']);
    $unreachable = $service->planMove(43, 'actor', $cells[2], 30, $actor_position);
    $this->assertSame('Movement crosses an elevation border greater than 5 ft.', $unreachable['error']);
  }

  public function testGeneratedVerticalTransitionUsesConnectorAndMovementCapability(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $start = '8e754e64992d6df';
    $path = array_map(
      static fn(int $offset): string => H3SpatialHelper::h3CellAtOffset($start, $offset, 0),
      [0, 1, 2, 3, 4],
    );
    $transfer = $path[4];
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $hex = static fn(int $q, string $cell, int $elevation): array => [
      'q' => $q,
      'r' => 0,
      'h3_index_res14' => $cell,
      'terrain_type' => 'dirt',
      'elevation_ft' => $elevation,
      'objects' => [],
    ];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 46,
      'room_id' => 'upper',
      'layout_data' => json_encode([
        'metadata' => $metadata,
        'hexes' => array_map(
          static fn(int $index, string $cell): array => $hex($index, $cell, -5 * $index),
          array_keys($path),
          $path,
        ),
      ], JSON_THROW_ON_ERROR),
      'contents_data' => '{"obstacles":[]}',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 46,
      'instance_id' => 'actor',
      'position_h3' => $start,
      'position_world_id' => 'world',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $scope = [
      'h3_index_res14' => $start,
      'level_q' => 0,
      'level_r' => 0,
      'display_resolution' => 14,
      'world_id' => 'world',
      'level_id' => 0,
      'dungeon_ids' => ['upper'],
      'adjacent_dungeon_ids' => [-1 => ['lower']],
      'room_dungeons' => ['upper' => 'upper'],
      'cells_by_room' => ['upper' => array_combine(
        $path,
        array_map(static fn(int $index): string => $index . ':0:' . $index . ':0', array_keys($path)),
      )],
    ];
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn($scope);
    $connector = $this->createMock(ConnectorDefinitionService::class);
    $connector->expects($this->exactly(2))
      ->method('resolveCampaignLevelTransition')
      ->with(46, 'world', 0, -1, $transfer, ['upper'], ['lower'], FALSE)
      ->willReturn([
        'connection_id' => 'generated-transition',
        'world_id' => 'world',
        'level_id' => -1,
        'dungeon_id' => 'lower',
        'room_id' => 'lower',
        'local_hex' => ['q' => 1, 'r' => 0],
        'h3_index_res14' => $transfer,
        'kind' => 'elevation_transition',
        'requirements_data' => ['allowed_movement_modes' => ['climb']],
      ]);
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
      $connector,
    );
    $actor_position = [
      'id' => 1,
      'instance_id' => 'actor',
      'h3_index' => $start,
      'dungeon_id' => 'upper',
      'world_id' => 'world',
      'level_id' => 0,
      'level_q' => 0,
      'level_r' => 0,
    ];

    $blocked = $service->planMove(46, 'actor', $transfer, 20, $actor_position);
    $this->assertSame('vertical_transition_capability_required', $blocked['code']);
    $this->assertSame('generated-transition', $blocked['connector_id']);

    $climb = $service->planMove(46, 'actor', $transfer, 20, $actor_position, 'climb');
    $this->assertSame(-1, $climb['destination']['level_id']);
    $this->assertSame('lower', $climb['destination']['dungeon_id']);
    $this->assertSame('generated-transition', $climb['destination']['connector_id']);
    $this->assertSame('elevation_transition', $climb['destination']['transition_kind']);
    $this->assertTrue($climb['destination']['passable']);
  }

  private function classificationService(NativeH3ScopeService $scopes, array $scope): NativeHexMovementService {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $a = $scope['h3_index_res14'];
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 44,
      'room_id' => 'origin',
      'layout_data' => json_encode(['metadata' => $metadata, 'hexes' => [[
        'q' => 0, 'r' => 0, 'h3_index_res14' => $a, 'terrain_type' => 'stone_floor', 'objects' => [],
      ]]], JSON_THROW_ON_ERROR),
      'contents_data' => '{"obstacles":[]}',
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'origin', 'room_id' => 'origin', 'h3_index' => $a,
      'cell_role' => 'room_hex', 'h3_resolution' => 14, 'source_q' => 0, 'source_r' => 0,
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 44, 'instance_id' => 'actor',
      'position_h3' => $a, 'position_world_id' => 'world', 'position_level_id' => 0, 'is_active' => 1,
    ])->execute();
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    return $service;
  }

  /**
   * Targets outside render scope map to explicit district states, not generic 422s.
   */
  public function testUnloadedTargetMapsToExplicitDistrictState(): void {
    $a = '8e754e64992d6df';
    $a_r10 = strtolower(H3SpatialHelper::h3CellParent($a, 10));
    $vertical_r10 = strtolower(H3SpatialHelper::h3CellParent(H3SpatialHelper::h3CellAtOffset($a_r10, 9, 9), 10));
    $target = H3SpatialHelper::h3CellAtOffset($a, 12, 12);
    while (H3SpatialHelper::h3CellResolution($target) > 14) {
      $target = H3SpatialHelper::h3CellParent($target, 14);
    }
    $this->assertNotSame($a_r10, strtolower(H3SpatialHelper::h3CellParent($target, 10)));
    $scope = [
      'h3_index_res14' => $a,
      'level_q' => 0,
      'level_r' => 0,
      'display_resolution' => 14,
      'world_id' => 'world',
      'level_id' => 0,
      'dungeon_ids' => ['origin'],
      'adjacent_dungeon_ids' => [],
      'adjacent_dungeon_districts' => [-1 => [$vertical_r10]],
      'room_dungeons' => ['origin' => 'origin'],
      'cells_by_room' => ['origin' => [$a => '0:0:0:0']],
    ];
    $captured = [];
    $loading = ['status' => 'loading', 'retryAfter' => 7, 'retryCursor' => '2026-01-01T00:00:00Z', 'district_id' => 'd1'];
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturnCallback(static function (int $campaign, array $actor, int $display_resolution = 14, mixed $budget = NULL, bool $full_district = FALSE, array $additional_h3_cells = [], bool $refresh_streaming = TRUE) use (&$scope, &$captured): array {
      $captured['additional'] = $additional_h3_cells;
      $captured['actor_instance'] = $actor['instance_id'] ?? NULL;
      $captured['full_district'] = $full_district;
      $captured['refresh_streaming'] = $refresh_streaming;
      return $scope;
    });
    $calls = [];
    $scopes->method('resolveTargetH3DistrictForActor')->willReturnCallback(static function (int $campaign, string $world, int $level, string $h3, string $actor_h3) use (&$calls): array {
      $calls[] = ['method' => 'same', 'world' => $world, 'level' => $level, 'h3' => $h3, 'actor_h3' => $actor_h3];
      return ['status' => 'loading', 'retryAfter' => 7, 'retryCursor' => 'cursor-1', 'district' => ['district_id' => 'd1']];
    });
    $scopes->method('resolveVerticalTargetH3DistrictForActor')->willReturnCallback(static function (int $campaign, string $world, int $from_level, int $to_level, string $h3, string $actor_h3) use (&$calls): array {
      $calls[] = ['method' => 'vertical', 'from' => $from_level, 'to' => $to_level, 'h3' => $h3, 'actor_h3' => $actor_h3];
      return ['status' => 'not_applicable', 'vertical' => TRUE, 'is_vertical' => TRUE, 'message' => 'Not reachable vertically.'];
    });
    $service = $this->classificationService($scopes, $scope);
    $actor_position = [
      'id' => 1, 'instance_id' => 'actor', 'h3_index' => $a, 'dungeon_id' => 'origin',
      'world_id' => 'world', 'level_id' => 0, 'level_q' => 0, 'level_r' => 0,
    ];

    // Same-level target outside render scope uses the actor-anchored resolver.
    $result = $service->planMove(44, 'actor', $target, 20, $actor_position);
    $this->assertSame('district_loading', $result['code']);
    $this->assertTrue($result['retryable']);
    $this->assertSame(7, $result['retryAfter']);
    $this->assertSame('cursor-1', $result['retryCursor']);
    $this->assertSame('loading', $result['district']['status']);
    $this->assertSame('d1', $result['district']['district']['district_id']);
    $this->assertSame([$target], $captured['additional']);
    $this->assertTrue($captured['full_district']);
    $this->assertFalse($captured['refresh_streaming']);
    $this->assertSame('same', $calls[0]['method']);
    $this->assertSame($a, $calls[0]['actor_h3']);
    $this->assertSame($target, $calls[0]['h3']);

    // A non-sibling R10 at another level is not treated as vertical.
    $scope['adjacent_dungeon_districts'] = [-1 => [strtolower(H3SpatialHelper::h3CellParent($a, 10))]];
    $calls = [];
    $service->planMove(44, 'actor', $target, 20, $actor_position);
    $this->assertSame('same', $calls[0]['method']);

    // A target R10 advertised at an adjacent level routes to the vertical resolver.
    $scope['adjacent_dungeon_districts'] = [-1 => [strtolower(H3SpatialHelper::h3CellParent($target, 10))]];
    $calls = [];
    $result = $service->planMove(44, 'actor', $target, 20, $actor_position);
    $this->assertSame('vertical', $calls[0]['method']);
    $this->assertSame(-1, $calls[0]['to']);
    $this->assertSame('district_not_applicable_vertical', $result['code']);
    $this->assertFalse($result['retryable']);
    $this->assertNull($result['retryAfter']);
  }

  /**
   * Every loader state maps to its stable code and retry metadata.
   */
  public function testDistrictFailureStatesMapToStableCodes(): void {
    $a = '8e754e64992d6df';
    $target = H3SpatialHelper::h3CellAtOffset($a, 12, 12);
    while (H3SpatialHelper::h3CellResolution($target) > 14) {
      $target = H3SpatialHelper::h3CellParent($target, 14);
    }
    $this->assertNotSame(strtolower(H3SpatialHelper::h3CellParent($a, 10)), strtolower(H3SpatialHelper::h3CellParent($target, 10)));
    $scope = [
      'h3_index_res14' => $a,
      'level_q' => 0, 'level_r' => 0, 'display_resolution' => 14,
      'world_id' => 'world', 'level_id' => 0,
      'dungeon_ids' => ['origin'], 'adjacent_dungeon_ids' => [],
      'adjacent_dungeon_districts' => [],
      'room_dungeons' => ['origin' => 'origin'],
      'cells_by_room' => ['origin' => [$a => '0:0:0:0']],
    ];
    $envelope = ['status' => 'loading'];
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn($scope);
    $scopes->method('resolveTargetH3DistrictForActor')->willReturnCallback(static function () use (&$envelope): array {
      return $envelope;
    });
    $captured = [];
    $service = $this->classificationService($scopes, $scope);
    $actor_position = [
      'id' => 1, 'instance_id' => 'actor', 'h3_index' => $a, 'dungeon_id' => 'origin',
      'world_id' => 'world', 'level_id' => 0, 'level_q' => 0, 'level_r' => 0,
    ];
    $cases = [
      ['status' => 'loading', 'retryAfter' => 3, 'retryCursor' => 'c', 'retryable' => TRUE],
      ['status' => 'queued', 'retryable' => TRUE],
      ['status' => 'failed', 'retryAfter' => 5, 'retryable' => TRUE],
      ['status' => 'blocked', 'retryable' => FALSE],
      ['status' => 'missing', 'retryable' => FALSE],
      ['status' => 'not_applicable', 'retryable' => FALSE],
    ];
    $expected = [
      'district_loading', 'district_queued', 'district_failed', 'district_blocked', 'district_missing', 'district_not_applicable',
    ];
    foreach ($cases as $index => $case) {
      $envelope = $case;
      $result = $service->planMove(44, 'actor', $target, 20, $actor_position);
      $this->assertSame($expected[$index], $result['code'], 'missing expected code for status ' . $case['status']);
      $this->assertSame($case['retryable'], $result['retryable']);
      $this->assertSame($case['retryAfter'] ?? NULL, $result['retryAfter']);
      $this->assertArrayHasKey('district', $result);
      if (isset($case['retryCursor'])) {
        $this->assertSame('c', $result['retryCursor']);
      }
    }
    $envelope = ['status' => 'ready'];
    $result = $service->planMove(44, 'actor', $target, 20, $actor_position);
    $this->assertSame('The destination hex is not available in the published gameplay scope.', $result['error']);
    $this->assertSame('destination_not_indexed', $result['code']);
    $this->assertFalse($result['retryable']);
  }

  /**
   * Active actors on other levels still block the destination hex.
   */
  public function testOccupantOnAnotherLevelBlocksDestination(): void {
    $a = '8e754e64992d6df';
    $c = H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $scope = [
      'h3_index_res14' => $a,
      'level_q' => 0, 'level_r' => 0, 'display_resolution' => 14,
      'world_id' => 'world', 'level_id' => 0,
      'dungeon_ids' => ['origin'], 'adjacent_dungeon_ids' => [],
      'adjacent_dungeon_districts' => [],
      'room_dungeons' => ['origin' => 'origin'],
      'cells_by_room' => ['origin' => [
        $a => '0:0:0:0',
        H3SpatialHelper::h3CellAtOffset($a, 1, 0) => '1:0:1:0',
        $c => '2:0:2:0',
      ]],
    ];
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $hex = static fn(int $q, string $cell): array => [
      'q' => $q, 'r' => 0, 'h3_index_res14' => $cell, 'terrain_type' => 'stone_floor', 'objects' => [],
    ];
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 45, 'room_id' => 'origin',
      'layout_data' => json_encode(['metadata' => $metadata, 'hexes' => [
        $hex(0, $a), $hex(1, H3SpatialHelper::h3CellAtOffset($a, 1, 0)), $hex(2, $c),
      ]], JSON_THROW_ON_ERROR),
      'contents_data' => '{"obstacles":[]}',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 45, 'instance_id' => 'actor', 'position_h3' => $a,
      'position_world_id' => 'world', 'position_level_id' => 0, 'is_active' => 1,
    ])->execute();
    // Occupant is at the same hex on a different level.
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 45, 'instance_id' => 'other', 'position_h3' => $c,
      'position_world_id' => 'world', 'position_level_id' => 1, 'is_active' => 1,
    ])->execute();
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn($scope);
    $service = new NativeHexMovementService(
      $database,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
    );
    $actor_position = [
      'id' => 1, 'instance_id' => 'actor', 'h3_index' => $a, 'dungeon_id' => 'origin',
      'world_id' => 'world', 'level_id' => 0, 'level_q' => 0, 'level_r' => 0,
    ];
    $result = $service->planMove(45, 'actor', $c, 20, $actor_position);
    $this->assertSame('The destination hex is occupied.', $result['error']);
  }

}
