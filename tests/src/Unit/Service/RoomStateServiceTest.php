<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Covers room-state runtime hardening.
 *
 * @group dungeoncrawler_content
 * @group room
 */
class RoomStateServiceTest extends UnitTestCase {

  /**
   * Visibility accepts canonical, authored, and room-coordinate identities.
   */
  public function testHexVisibilityUsesNormalizedIdentifiers(): void {
    $hex = ['q' => 1, 'r' => -2, 'h3_index_res14' => 'cell', 'id' => ' authored '];
    foreach (['cell', 'authored', 'room:1:-2'] as $id) {
      $this->assertTrue(RoomStateService::isHexVisible(['visible_hex_ids' => [$id]], 'room', FALSE, $hex));
    }
    $this->assertFalse(RoomStateService::isHexVisible(['visible_hex_ids' => ['other']], 'room', TRUE, $hex));
    $this->assertTrue(RoomStateService::isHexVisible(['visible_hex_ids' => ['', NULL]], 'room', TRUE, $hex));
    $this->assertFalse(RoomStateService::isHexVisible(['visible_hex_ids' => ['', NULL]], 'room', FALSE, $hex));
    $this->assertTrue(RoomStateService::isHexVisible(['visibleHexIds' => ['cell']], 'room', FALSE, $hex));
    $this->assertTrue(RoomStateService::isHexVisible(['visible_hex_ids' => [' AUTHORED ']], 'room', FALSE, $hex));
  }

  public function testRoomStateCanOmitLayoutWithoutChangingContentsOrFog(): void {
    $options = ['database' => ':memory:'];
    $database = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_characters} (campaign_id INTEGER, instance_id TEXT, type TEXT, character_id INTEGER, state_data TEXT, location_type TEXT, location_ref TEXT)');
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 42,
      'room_id' => 'room',
      'name' => 'Room',
      'description' => '',
      'environment_tags' => '[]',
      'layout_data' => '{"hexes":[{"id":"shown"},{"id":"hidden"}]}',
      'contents_data' => '{"objects":[{"hex_id":"shown"},{"hex_id":"hidden"}]}',
    ])->execute();
    $database->insert('dc_campaign_district_states')->fields([
      'campaign_id' => 42,
      'room_id' => 'room',
      'is_cleared' => 0,
      'fog_state' => '{"visible_hex_ids":["shown"]}',
      'updated' => 1,
    ])->execute();
    $service = new RoomStateService(
      $database,
      $this->buildLoggerFactory(),
      $this->createMock(EventDispatcherInterface::class),
      new StateValidationService($this->buildLoggerFactory()),
    );
    $full = $service->getState(42, 'room');
    $without_layout = $service->getState(42, 'room', FALSE);

    $this->assertSame([['id' => 'shown']], $full['room']['layout']['hexes']);
    $this->assertSame([], $without_layout['room']['layout']);
    $this->assertSame($full['state'], $without_layout['state']);
    $this->assertSame($full['room']['contents'], $without_layout['room']['contents']);
  }

  /**
   * Door state lives on its campaign hex and participates in transactions.
   */
  public function testHexDoorStatePersistsAndRollsBack(): void {
    $door_cell = '8e754e64992d6df';
    $distant_cell = H3SpatialHelper::h3CellAtOffset($door_cell, 5, 0);
    $adjacent_cell = H3SpatialHelper::h3CellAtOffset($door_cell, 1, 0);
    $options = ['database' => ':memory:'];
    $database = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, fog_state TEXT)');
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, location_type TEXT, location_ref TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $layout = ['metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']], 'hexes' => [[
      'q' => 1,
      'r' => 2,
      'terrain_type' => 'stone_floor',
      'h3_index_res14' => $door_cell,
      'objects' => [['object_id' => 'door', 'category' => 'door', 'passable' => FALSE, 'blocks_movement' => TRUE]],
    ], ['q' => 2, 'r' => 2, 'h3_index_res14' => $distant_cell, 'objects' => []]]];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 42, 'room_id' => 'room-1',
      'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $database->insert('dc_campaign_district_states')->fields([
      'campaign_id' => 42, 'room_id' => 'room-1', 'fog_state' => '{}',
    ])->execute();
    $map = json_encode(['hex_map' => ['metadata' => ['canonical_metadata' => ['map_context_id' => 'world']]]], JSON_THROW_ON_ERROR);
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 42, 'dungeon_id' => 'district', 'dungeon_data' => $map])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district', 'room_id' => 'room-1', 'h3_index' => $door_cell,
      'cell_role' => 'room_hex', 'h3_resolution' => 14, 'source_q' => 3, 'source_r' => 4,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district', 'room_id' => 'room-1', 'h3_index' => $distant_cell,
      'cell_role' => 'room_hex', 'h3_resolution' => 14, 'source_q' => 8, 'source_r' => 4,
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'campaign_id' => 42, 'instance_id' => 'actor', 'location_type' => 'room', 'location_ref' => 'room-1',
      'position_q' => 1, 'position_r' => 2, 'position_h3' => $door_cell, 'is_active' => 1,
    ])->execute();
    $service = new RoomStateService(
      $database,
      $this->buildLoggerFactory(),
      $this->createMock(EventDispatcherInterface::class),
      new StateValidationService($this->buildLoggerFactory()),
    );
    $movement = new MovementResolverService(new HexUtilityService());
    $room_scope = static fn(array $room): array => [
      'active_room_id' => 'room-1',
      'rooms' => ['room-1' => $room],
    ];
    $this->assertFalse($movement->isPassable(['q' => 1, 'r' => 2], $room_scope($layout)));

    $transaction = $database->startTransaction();
    $this->assertTrue($service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', FALSE));
    unset($transaction);
    $read = static fn(): array => json_decode((string) $database->select('dc_campaign_districts', 'r')
      ->fields('r', ['layout_data'])->condition('campaign_id', 42)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($read()['hexes'][0]['objects'][0]['passable']);
    $this->assertFalse($read()['hexes'][0]['objects'][0]['blocks_movement']);
    $this->assertTrue($movement->isPassable(['q' => 1, 'r' => 2], $room_scope($read())));
    $project = new \ReflectionMethod(MapVisualStateProjector::class, 'normalizeHexObjects');
    $objects = $project->invoke(new MapVisualStateProjector(), $read()['hexes'][0], 'room-1', 1, 2, 'cell-1');
    $this->assertSame('room-1:1:2:door:0', $objects[0]['object_instance_id']);
    $this->assertTrue($objects[0]['passable']);

    $transaction = $database->startTransaction();
    $this->assertFalse($service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', TRUE));
    $transaction->rollBack();
    unset($transaction);
    $this->assertTrue($read()['hexes'][0]['objects'][0]['passable']);

    $database->update('dc_campaign_characters')->fields(['position_q' => 2, 'position_h3' => $distant_cell])
      ->condition('instance_id', 'actor')->execute();
    $transaction = $database->startTransaction();
    try {
      $service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', TRUE);
      $this->fail('A distant actor must not toggle the door.');
    }
    catch (\DomainException $e) {
      $this->assertSame('The door is not within reach.', $e->getMessage());
    }
    $transaction->rollBack();
    unset($transaction);
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 42, 'dungeon_id' => 'other-district', 'dungeon_data' => $map])->execute();
    $other_layout = ['metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']], 'hexes' => [
      ['q' => 0, 'r' => 0, 'h3_index_res14' => $adjacent_cell],
    ]];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 42, 'room_id' => 'other-room',
      'layout_data' => json_encode($other_layout, JSON_THROW_ON_ERROR), 'updated' => 1,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'other-district', 'room_id' => 'other-room', 'h3_index' => $adjacent_cell,
      'cell_role' => 'room_hex', 'h3_resolution' => 14, 'source_q' => 80, 'source_r' => 80,
    ])->execute();
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'other-room', 'position_q' => 0, 'position_r' => 0, 'position_h3' => $adjacent_cell,
    ])->condition('instance_id', 'actor')->execute();
    $transaction = $database->startTransaction();
    try {
      $service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', TRUE);
      $this->fail('A hidden door must not be interactable.');
    }
    catch (\DomainException $e) {
      $this->assertSame('The door hex is not visible.', $e->getMessage());
    }
    $transaction->rollBack();
    unset($transaction);
    $database->update('dc_campaign_district_states')->fields([
      'fog_state' => json_encode(['visible_hex_ids' => [$door_cell]], JSON_THROW_ON_ERROR),
    ])->condition('campaign_id', 42)->condition('room_id', 'room-1')->execute();
    $transaction = $database->startTransaction();
    $this->assertFalse($service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', TRUE));
    $transaction->rollBack();
    unset($transaction);
    $database->update('dc_campaign_maps')->fields([
      'dungeon_data' => json_encode(['hex_map' => ['metadata' => ['canonical_metadata' => ['map_context_id' => 'other-world']]]], JSON_THROW_ON_ERROR),
    ])->condition('dungeon_id', 'other-district')->execute();
    $transaction = $database->startTransaction();
    try {
      $service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', TRUE);
      $this->fail('A door in another map context must not be reachable.');
    }
    catch (\DomainException $e) {
      $this->assertSame('The door is not within reach.', $e->getMessage());
    }
    $transaction->rollBack();
    unset($transaction);
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'room-1', 'position_q' => 1, 'position_r' => 2, 'position_h3' => $door_cell,
    ])
      ->condition('instance_id', 'actor')->execute();

    $database->update('dc_campaign_district_states')->fields([
      'fog_state' => '{"visible_hex_ids":["another-hex"]}',
    ])->condition('campaign_id', 42)->condition('room_id', 'room-1')->execute();
    $transaction = $database->startTransaction();
    try {
      $service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', TRUE);
      $this->fail('A hidden door in the active room must not be interactable.');
    }
    catch (\DomainException $e) {
      $this->assertSame('The door hex is not visible.', $e->getMessage());
    }
    $transaction->rollBack();
    unset($transaction);
    $this->assertTrue($read()['hexes'][0]['objects'][0]['passable']);
    $database->update('dc_campaign_district_states')->fields([
      'fog_state' => '{}',
    ])->condition('campaign_id', 42)->condition('room_id', 'room-1')->execute();

    $transaction = $database->startTransaction();
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('state has changed');
    $service->toggleHexDoor(42, 'actor', 'room-1', ['q' => 1, 'r' => 2], $door_cell, 'room-1:1:2:door:0', FALSE);
  }

  /**
   * Detection applies to runtime map aliases and hazard metadata.
   */
  public function testEntityDetectionForRuntimeMapShapes(): void {
    $this->assertFalse(RoomStateService::shouldShowEntity([
      'entity_type' => 'trap',
    ]));
    $this->assertFalse(RoomStateService::shouldShowEntity([
      'type' => 'hazard',
      'state' => ['metadata' => ['hidden' => TRUE]],
    ]));
    $this->assertTrue(RoomStateService::shouldShowEntity([
      'entity_type' => 'trap',
      'state' => ['detected' => TRUE, 'metadata' => ['hidden' => TRUE]],
    ]));
    $this->assertTrue(RoomStateService::shouldShowEntity(['type' => 'npc']));
    $this->assertFalse(RoomStateService::shouldShowEntity([
      'type' => 'npc',
      'state' => [
        'conditions' => [[
          'name' => 'Invisible',
          'condition_type' => 'invisible',
        ]],
      ],
    ]));
    $this->assertTrue(RoomStateService::shouldShowEntity([
      'type' => 'npc',
      'state' => [
        'detected' => TRUE,
        'conditions' => [[
          'name' => 'Invisible',
          'condition_type' => 'invisible',
        ]],
      ],
    ]));
  }

  /**
   * Verifies runtime room writes fail closed on unexpected keys.
   */
  public function testSetStateRejectsUnknownRuntimeKeys(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_district_states', 'r')
      ->willReturn($this->buildSelectQueryMock([
        'room_id' => 'room-1',
        'campaign_id' => 42,
        'is_cleared' => 0,
        'fog_state' => '{}',
        'last_visited' => 100,
        'updated' => 100,
      ]));
    $database->expects($this->never())->method('update');
    $database->expects($this->never())->method('insert');

    $service = new RoomStateService(
      $database,
      $this->buildLoggerFactory(),
      $this->createMock(EventDispatcherInterface::class),
      new StateValidationService($this->buildLoggerFactory())
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Room state contains unknown properties');

    $service->setState(42, 'room-1', 'dungeon-1', [
      'explored' => TRUE,
      'visibility' => 'visible',
      'unexpectedFlag' => TRUE,
    ], NULL);
  }

  /**
   * Verifies room writes persist canonical keys instead of transport aliases.
   */
  public function testSetStateStoresCanonicalStatePayload(): void {
    $captured_fields = [];
    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('select')
      ->with('dc_campaign_district_states', 'r')
      ->willReturn($this->buildSelectQueryMock([
        'room_id' => 'room-1',
        'campaign_id' => 42,
        'is_cleared' => 0,
        'fog_state' => '{"explored":true}',
        'last_visited' => 100,
        'updated' => 7,
      ]));
    $database->expects($this->once())
      ->method('update')
      ->with('dc_campaign_district_states')
      ->willReturn($this->buildWriteQueryMock($captured_fields));

    $service = new class(
      $database,
      $this->buildLoggerFactory(),
      $this->createMock(EventDispatcherInterface::class),
      new StateValidationService($this->buildLoggerFactory())
    ) extends RoomStateService {
      public function getState(int $campaign_id, string $room_id, bool $include_layout = TRUE): array {
        return [
          'campaignId' => $campaign_id,
          'roomId' => $room_id,
          'state' => ['explored' => TRUE, 'cleared' => TRUE, 'isCleared' => TRUE],
          'version' => 8,
          'updatedAt' => '2026-05-20T18:00:00+00:00',
        ];
      }
    };

    $result = $service->setState(42, 'room-1', 'dungeon-1', [
      'roomId' => 'room-1',
      'dungeonId' => 'dungeon-1',
      'explored' => TRUE,
      'exploredAt' => '2026-05-20T17:00:00+00:00',
      'isCleared' => TRUE,
      'trapsDisarmed' => FALSE,
      'visibility' => 'visible',
      'visibleHexIds' => ['hex-a', 'hex-b'],
    ], NULL);

    $this->assertSame(1, $captured_fields['is_cleared']);
    $stored_state = json_decode((string) $captured_fields['fog_state'], TRUE);
    $this->assertIsArray($stored_state);
    $this->assertTrue($stored_state['explored']);
    $this->assertSame('2026-05-20T17:00:00+00:00', $stored_state['explored_at']);
    $this->assertTrue($stored_state['cleared']);
    $this->assertFalse($stored_state['traps_disarmed']);
    $this->assertSame('visible', $stored_state['visibility']);
    $this->assertSame(['hex-a', 'hex-b'], $stored_state['visible_hex_ids']);
    $this->assertArrayNotHasKey('roomId', $stored_state);
    $this->assertArrayNotHasKey('dungeonId', $stored_state);
    $this->assertArrayNotHasKey('isCleared', $stored_state);
    $this->assertSame('room-1', $result['roomId']);
    $this->assertTrue($result['state']['isCleared']);
  }

  /**
   * Build a logger factory mock.
   */
  private function buildLoggerFactory(): LoggerChannelFactoryInterface {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    return $logger_factory;
  }

  /**
   * Build a select-query mock that returns one record.
   */
  private function buildSelectQueryMock(?array $record): object {
    $statement = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fetchAssoc'])
      ->getMock();
    $statement->method('fetchAssoc')->willReturn($record);

    $select = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'range', 'execute'])
      ->getMock();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    return $select;
  }

  /**
   * Build an update-query mock and capture written fields.
   */
  private function buildWriteQueryMock(array &$captured_fields): object {
    $query = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'condition', 'execute'])
      ->getMock();
    $query->method('fields')->willReturnCallback(function (array $fields) use (&$captured_fields, $query) {
      $captured_fields = $fields;
      return $query;
    });
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn(1);

    return $query;
  }

}
