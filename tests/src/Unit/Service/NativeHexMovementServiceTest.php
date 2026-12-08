<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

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
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, fog_state TEXT)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, location_type TEXT, location_ref TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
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
    $room = ['metadata' => $metadata, 'hexes' => [$hex(0, $b, [[
      'object_id' => 'door', 'object_instance_id' => 'door-1',
      'category' => 'door', 'passable' => FALSE, 'blocks_movement' => TRUE,
    ]])]];
    foreach (['district' => $district, 'room' => $room] as $id => $layout) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 42,
        'room_id' => $id,
        'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR),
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
      'location_type' => 'room',
      'location_ref' => 'district',
      'position_q' => 0,
      'position_r' => 0,
      'position_h3' => $a,
      'position_world_id' => '',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $positions = $this->createMock(NativeRoomPositionResolver::class);
    $positions->method('resolveWithDungeon')->willReturn([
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
    $scopes->method('forAuthorizedActor')->willReturnCallback(static function () use (&$scope): array {
      return $scope;
    });
    $service = new NativeHexMovementService(
      $database,
      $positions,
      $scopes,
      new MovementResolverService(new HexUtilityService()),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $queue = $this->createMock(H3ProjectionQueueService::class);
    $queue->expects($this->once())->method('provisionLaunchSliceNow')
      ->with(42, 'map', ['district', 'room'])->willReturn(['ready' => TRUE]);
    $room_state = $this->getMockBuilder(RoomStateService::class)
      ->setConstructorArgs([
        $database,
        $logger,
        $this->createMock(EventDispatcherInterface::class),
        new StateValidationService($logger),
      ])
      ->onlyMethods(['doorProjectionQueue'])
      ->getMock();
    $room_state->method('doorProjectionQueue')->willReturn($queue);
    $transaction = $database->startTransaction();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', $c, 20));
    $this->assertTrue($room_state->toggleHexDoor(42, 'actor', 'room', ['q' => 0, 'r' => 0], $b, 'door-1', FALSE));
    $result = $service->planMove(42, 'actor', $c, 20);
    $this->assertSame(10, $result['cost']);
    $this->assertSame('district', $result['destination']['room_id']);
    $this->assertSame($c, $result['destination']['h3_index_res14']);
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', 'outside', 20));
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2,
      'campaign_id' => 42,
      'instance_id' => 'other',
      'location_type' => 'room',
      'location_ref' => 'room',
      'position_q' => 0,
      'position_r' => 0,
      'position_h3' => $b,
      'is_active' => 1,
    ])->execute();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', $c, 20));
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'another-room',
    ])->condition('instance_id', 'other')->execute();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', $c, 20));
    $database->update('dc_campaign_characters')->fields([
      'position_h3' => NULL,
    ])->condition('instance_id', 'other')->execute();
    $this->assertSame(10, $service->planMove(42, 'actor', $c, 20)['cost']);
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'room',
    ])->condition('instance_id', 'other')->execute();
    $this->assertArrayHasKey('error', $service->planMove(42, 'actor', 'outside', 20));
    try {
      $service->planMove(42, 'actor', $c, 20);
      $this->fail('An in-scope actor must have an authoritative hex.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('has no hex position', $exception->getMessage());
    }
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'another-room',
    ])->condition('instance_id', 'other')->execute();
    unset($scope['cells_by_room']['district'][$a]);
    try {
      $service->planMove(42, 'actor', $c, 20);
      $this->fail('Movement must require the actor hex to be loaded.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('missing the actor hex', $exception->getMessage());
    }
    $transaction->rollBack();
  }

  public function testElevationLayerSwitchUsesConnectorMappedH3Destination(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $h3 = '8e0326233ab03a7';
    $lower_h3 = H3SpatialHelper::h3CellAtOffset($h3, 3, 0);
    $upper_h3 = H3SpatialHelper::h3CellAtOffset($h3, -3, 0);
    $positions = $this->createMock(NativeRoomPositionResolver::class);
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
    $service = new NativeHexMovementService(
      $database,
      $positions,
      $this->createMock(NativeH3ScopeService::class),
      new MovementResolverService(new HexUtilityService()),
      $connectors = $this->createMock(ConnectorDefinitionService::class),
    );
    $connectors->method('resolveCampaignLevelTransition')->willReturnCallback(
      static function (int $campaign, string $world, int $from_level, int $to_level) use ($lower_h3, $upper_h3): array {
        self::assertSame(42, $campaign);
        self::assertSame('world', $world);
        return [
          'connection_id' => 'connector-' . $to_level,
          'world_id' => $world,
          'level_id' => $to_level,
          'dungeon_id' => $to_level < 0 ? 'lower' : 'upper',
          'room_id' => $to_level < 0 ? 'lower-room' : 'upper-room',
          'local_hex' => $to_level < 0 ? ['q' => -4, 'r' => 4] : ['q' => 4, 'r' => -4],
          'h3_index_res14' => $to_level < 0 ? $lower_h3 : $upper_h3,
        ];
      },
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
          'q' => 0, 'r' => 0, 'terrain_type' => 'snow', 'elevation_ft' => -10,
        ]]]],
      ],
    ];
    $destination = ['room_id' => 'current', 'local_hex' => ['q' => 0, 'r' => 0]];

    self::assertSame('current', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    $movement_scope['rooms']['room:current']['movement']['hex_lookup']['0:0']['elevation_ft'] = -11;
    self::assertSame('lower-room', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    self::assertSame($lower_h3, $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['h3_index_res14']);
    $movement_scope['rooms']['room:current']['movement']['hex_lookup']['0:0']['elevation_ft'] = 10;
    self::assertSame('current', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    $movement_scope['rooms']['room:current']['movement']['hex_lookup']['0:0']['elevation_ft'] = 11;
    self::assertSame('upper-room', $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope)['room_id']);
    $scope['adjacent_dungeon_ids'][1] = [];
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('no loaded destination district');
    $resolve->invoke($service, 42, $h3, $destination, $movement_scope, $scope);
  }

}
