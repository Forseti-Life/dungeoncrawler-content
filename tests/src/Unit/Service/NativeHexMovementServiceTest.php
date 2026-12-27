<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests native movement against campaign-owned hex state.
 *
 * @group dungeoncrawler_content
 */
class NativeHexMovementServiceTest extends UnitTestCase {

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
    $positions = $this->createMock(NativeRoomPositionResolver::class);
    $positions->method('findH3')->willReturn([
      'h3_index' => $a,
      'dungeon_id' => 'map',
      'level_q' => 0,
      'level_r' => 0,
      'level_id' => 0,
      'world_id' => '',
    ]);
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
      $positions,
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

  public function testElevationLayerSwitchKeepsSameH3Tuple(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $h3 = '8e0326233ab03a7';
    $lower_h3 = $h3;
    $upper_h3 = $h3;
    $positions = $this->createMock(NativeRoomPositionResolver::class);
    $positions->method('findTuple')->willReturnCallback(static function (int $campaign, string $world, int $level, string $cell) use ($h3): ?array {
      if ($campaign !== 42 || $world !== 'world' || $cell !== $h3 || !in_array($level, [-1, 1], TRUE)) {
        return NULL;
      }
      return [
        'h3_index' => $h3, 'dungeon_id' => $level < 0 ? 'lower' : 'upper',
        'room_id' => $level < 0 ? 'lower-room' : 'upper-room',
        'q' => $level < 0 ? -4 : 4, 'r' => $level < 0 ? 4 : -4,
      ];
    });
    $positions->method('findH3')->willReturnCallback(static function (int $campaign, string $cell, array $dungeons) use ($lower_h3, $upper_h3): ?array {
      if ($campaign !== 42) {
        return NULL;
      }
      if ($dungeons === ['lower'] && $cell === $lower_h3) {
        return ['h3_index' => $lower_h3, 'dungeon_id' => 'lower', 'room_id' => 'lower-room', 'q' => -4, 'r' => 4, 'level_q' => -4, 'level_r' => 4];
      }
      if ($dungeons === ['upper'] && $cell === $upper_h3) {
        return ['h3_index' => $upper_h3, 'dungeon_id' => 'upper', 'room_id' => 'upper-room', 'q' => 4, 'r' => -4, 'level_q' => 4, 'level_r' => -4];
      }
      return NULL;
    });
    $positions->method('nativeRoomHexes')->willReturnCallback(static function (int $campaign, string $room_id) use ($lower_h3, $upper_h3): ?array {
      if ($campaign !== 42 || !in_array($room_id, ['lower-room', 'upper-room'], TRUE)) {
        return NULL;
      }
      return [[
        'q' => $room_id === 'lower-room' ? -4 : 4,
        'r' => $room_id === 'lower-room' ? 4 : -4,
        'h3_index_res14' => $room_id === 'lower-room' ? $lower_h3 : $upper_h3,
        'terrain_type' => 'stairs',
        'elevation_ft' => $room_id === 'lower-room' ? 10 : -10,
        'objects' => [],
      ]];
    });
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->method('resolveCampaignLevelTransition')->willReturnCallback(static function (
      int $campaign, string $world, int $from_level, int $to_level, string $cell, array $from_maps, array $to_maps
    ): array {
      return [
        'connection_id' => 'stair', 'world_id' => $world, 'level_id' => $to_level,
        'dungeon_id' => $to_level < 0 ? 'lower' : 'upper',
        'room_id' => $to_level < 0 ? 'lower-room' : 'upper-room',
        'local_hex' => $to_level < 0 ? ['q' => -4, 'r' => 4] : ['q' => 4, 'r' => -4],
        'h3_index_res14' => $cell,
      ];
    });
    $service = new NativeHexMovementService(
      $database,
      $positions,
      $this->createMock(NativeH3ScopeService::class),
      new MovementResolverService(new HexUtilityService()),
      $connectors,
    );
    $resolve = new \ReflectionMethod($service, 'resolveElevationLayerTransition');
    $resolve->setAccessible(TRUE);
    $scope = [
      'level_id' => 0,
      'world_id' => 'world',
      'dungeon_ids' => ['current'],
      'adjacent_dungeon_ids' => [-1 => ['lower'], 1 => ['upper']],
    ];
    $movement_scope = [
      'rooms' => [
        'room:current' => ['movement' => ['hex_lookup' => ['0:0' => [
          'q' => 0, 'r' => 0, 'terrain_type' => 'stairs', 'elevation_ft' => -10,
        ]]]],
      ],
    ];
    $destination = ['room_id' => 'current', 'local_hex' => ['q' => 0, 'r' => 0]];

    self::assertSame('lower-room', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    self::assertSame($lower_h3, $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['h3_index_res14']);
    $movement_scope['rooms']['room:current']['movement']['hex_lookup']['0:0']['elevation_ft'] = -11;
    self::assertSame('lower-room', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    self::assertSame($lower_h3, $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['h3_index_res14']);
    $movement_scope['rooms']['room:current']['movement']['hex_lookup']['0:0']['elevation_ft'] = 10;
    self::assertSame('upper-room', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    $movement_scope['rooms']['room:current']['movement']['hex_lookup']['0:0']['elevation_ft'] = 11;
    self::assertSame('upper-room', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    $scope['adjacent_dungeon_ids'][1] = [];
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('no loaded destination district');
    $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope);
  }

  /**
   * Stair ramp moves cross levels only at a canonical connector.
   */
  public function testStairRampRoutesCrossLevelsOnlyAtCanonicalConnector(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query("CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT DEFAULT '{}', updated INTEGER)");
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER, h3_chunk_res11 TEXT)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $base = '8e754e64992d6df';
    $cells = [];
    for ($q = 0; $q <= 4; $q++) {
      $cells[$q] = H3SpatialHelper::h3CellAtOffset($base, $q, 0);
    }
    $hex = static fn(int $q, string $cell, float $elevation): array => [
      'q' => $q,
      'r' => 0,
      'h3_index_res14' => $cell,
      'terrain_type' => 'stairs',
      'elevation_ft' => $elevation,
      'objects' => [],
    ];
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $lower_hexes = [];
    $upper_hexes = [];
    foreach ($cells as $q => $cell) {
      $lower_hexes[] = $hex($q, $cell, (float) (5 * $q));
      $upper_hexes[] = $hex($q, $cell, (float) (5 * $q - 20));
    }
    foreach (['lower' => $lower_hexes, 'upper' => $upper_hexes] as $room_id => $hexes) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 43,
        'room_id' => $room_id,
        'layout_data' => json_encode(['metadata' => $metadata, 'hexes' => $hexes], JSON_THROW_ON_ERROR),
        'contents_data' => '{"obstacles":[]}',
      ])->execute();
      foreach ($cells as $q => $cell) {
        $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
          'dungeon_id' => $room_id,
          'room_id' => $room_id,
          'h3_index' => $cell,
          'cell_role' => 'room_hex',
          'h3_resolution' => 14,
          'source_q' => $q,
          'source_r' => 0,
          'h3_chunk_res11' => 'chunk',
        ])->execute();
      }
    }
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 43,
      'instance_id' => 'actor',
      'position_h3' => $cells[0],
      'position_world_id' => 'world',
      'position_level_id' => -1,
      'is_active' => 1,
    ])->execute();
    $positions = $this->createMock(NativeRoomPositionResolver::class);
    $positions->method('findTuple')->willReturnCallback(static function (
      int $campaign, string $world, int $level, string $cell
    ) use ($cells): ?array {
      if ($campaign !== 43 || $world !== 'world' || $level !== 0) {
        return NULL;
      }
      $q = array_search($cell, $cells, TRUE);
      if ($q === FALSE) {
        return NULL;
      }
      return [
        'h3_index' => $cell,
        'dungeon_id' => 'upper',
        'room_id' => 'upper',
        'q' => $q,
        'r' => 0,
      ];
    });
    $connector_h3 = $cells[2];
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->method('resolveCampaignLevelTransition')->willReturnCallback(static function (
      int $campaign, string $world, int $from_level, int $to_level, string $cell
    ) use ($connector_h3): array {
      if ($campaign !== 43 || $world !== 'world' || $from_level !== -1
        || $to_level !== 0 || $cell !== $connector_h3) {
        throw new \RuntimeException('No canonical connector for this threshold.');
      }
      return [
        'connection_id' => 'stair',
        'world_id' => $world,
        'level_id' => $to_level,
        'dungeon_id' => 'upper',
        'room_id' => 'upper',
        'local_hex' => ['q' => 2, 'r' => 0],
        'h3_index_res14' => $cell,
      ];
    });
    $scope = [
      'h3_index_res14' => $cells[0],
      'level_q' => 0,
      'level_r' => 0,
      'display_resolution' => 14,
      'world_id' => 'world',
      'level_id' => -1,
      'dungeon_ids' => ['lower'],
      'adjacent_dungeon_ids' => [0 => ['upper']],
      'room_dungeons' => ['lower' => 'lower'],
      'cells_by_room' => ['lower' => []],
      'full_district' => FALSE,
    ];
    foreach ($cells as $q => $cell) {
      $scope['cells_by_room']['lower'][$cell] = $q . ':0:' . $q . ':0';
    }
    $scopes = $this->createMock(NativeH3ScopeService::class);
    $scopes->method('forResolvedActor')->willReturn($scope);
    $service = new NativeHexMovementService(
      $database,
      $positions,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
      $connectors,
    );
    $actor_position = [
      'id' => 1,
      'instance_id' => 'actor',
      'h3_index' => $cells[0],
      'dungeon_id' => 'lower',
      'world_id' => 'world',
      'level_id' => -1,
      'level_q' => 0,
      'level_r' => 0,
    ];

    $walk = $service->planMove(43, 'actor', $cells[1], 30, $actor_position);
    $this->assertSame(5, $walk['cost']);
    $this->assertSame(-1, $walk['destination']['level_id']);
    $this->assertSame($cells[1], $walk['destination']['h3_index_res14']);
    $this->assertSame([$cells[0], $cells[1]], array_column($walk['h3_path'], 'h3_index_res14'));

    $connector = $service->planMove(43, 'actor', $cells[2], 30, $actor_position);
    $this->assertSame(10, $connector['cost']);
    $this->assertSame(0, $connector['destination']['level_id']);
    $this->assertSame('upper', $connector['destination']['room_id']);
    $this->assertSame($cells[2], $connector['destination']['h3_index_res14']);
    $this->assertSame([$cells[0], $cells[1], $cells[2]], array_column($connector['h3_path'], 'h3_index_res14'));

    $beyond = $service->planMove(43, 'actor', $cells[4], 30, $actor_position);
    $this->assertSame(20, $beyond['cost']);
    $this->assertSame(0, $beyond['destination']['level_id']);
    $this->assertSame('upper', $beyond['destination']['room_id']);
    $this->assertSame($cells[4], $beyond['destination']['h3_index_res14']);
    $this->assertSame(array_values($cells), array_column($beyond['h3_path'], 'h3_index_res14'));
    $this->assertArrayNotHasKey('error', $beyond);
    $this->assertArrayHasKey('error', $service->planMove(43, 'actor', $cells[4], 10, $actor_position));

    $database->insert('dc_campaign_characters')->fields([
      'id' => 2,
      'campaign_id' => 43,
      'instance_id' => 'blocker',
      'position_h3' => $cells[2],
      'position_world_id' => 'world',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $this->assertArrayHasKey('error', $service->planMove(43, 'actor', $cells[2], 30, $actor_position));
    $this->assertArrayHasKey('error', $service->planMove(43, 'actor', $cells[4], 30, $actor_position));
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
    $positions = $this->createMock(NativeRoomPositionResolver::class);
    $service = new NativeHexMovementService(
      $database,
      $positions,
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
    $scopes->method('forResolvedActor')->willReturnCallback(static function (int $campaign, array $actor, int $display_resolution = 14, mixed $budget = NULL, bool $full_district = FALSE, array $additional_h3_cells = []) use (&$scope, &$captured): array {
      $captured['additional'] = $additional_h3_cells;
      $captured['actor_instance'] = $actor['instance_id'] ?? NULL;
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
    $this->assertSame('The destination hex is not loaded.', $result['error']);
    $this->assertArrayNotHasKey('code', $result);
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
      $this->createMock(NativeRoomPositionResolver::class),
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
