<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\ActionTargetingService;
use Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\dungeoncrawler_content\Service\NavigationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests room lookup helpers in exploration phase handling.
 *
 * @group dungeoncrawler_content
 * @group exploration
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler
 */
class ExplorationPhaseHandlerRoomLookupTest extends UnitTestCase {

  /**
   * Invalid stored dungeon data must abort exploration persistence.
   */
  public function testDungeonPersistenceFailurePropagates(): void {
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))->newInstanceWithoutConstructor();
    $persistence = $this->createMock(DungeonPayloadStatePersistenceService::class);
    $persistence->expects($this->once())->method('mutateStateByDungeonId')
      ->willThrowException(new \UnexpectedValueException('dungeon_payload_state_invalid:1:1'));
    (new \ReflectionProperty(ExplorationPhaseHandler::class, 'dungeonPayloadStatePersistence'))->setValue($handler, $persistence);
    $this->expectExceptionMessage('dungeon_payload_state_invalid:1:1');
    (new \ReflectionMethod($handler, 'persistDungeonData'))->invoke($handler, 1, ['dungeon_id' => 'dungeon']);
  }

  /**
   * Collectible operations reject uncomposed actors before accessing items.
   *
   * @dataProvider collectibleOperations
   */
  public function testCollectibleAccessRejectsUncomposedActors(string $method, array $args): void {
    [$handler, $database] = $this->collectibleFixture();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'state_data' => '{"storyline_actor_source_hash":"unverified"}',
    ])->execute();
    try {
      (new \ReflectionMethod($handler, $method))->invokeArgs($handler, $args);
      $this->fail('Collectible access must not bypass source composition.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertSame('room', $database->query('SELECT location_type FROM {dc_campaign_item_instances} WHERE id = 1')->fetchField());
  }

  /**
   * Item access and transfer entry points.
   */
  public static function collectibleOperations(): array {
    return [
      ['countCharacterQuestCollectiblesForObjective', [1, 1, 'quest', 'objective']],
      ['findNextSearchCollectibleItem', [1, 'room', []]],
      ['findNextQuestRelatedSearchItem', [1, 'room', []]],
      [
        'transferQuestSearchCollectible',
        [
          1,
          1,
          [
            'id' => 1,
            'item_instance_id' => 'item',
            'location_ref' => 'room',
          ],
        ],
      ],
    ];
  }

  /**
   * Unbound character inventory remains available to collectible searches.
   */
  public function testUnboundCollectibleCountRemainsAvailable(): void {
    [$handler, $database] = $this->collectibleFixture();
    $database->update('dc_campaign_item_instances')->fields([
      'location_type' => 'carried',
      'location_ref' => '1',
    ])->condition('id', 1)->execute();
    $count = (new \ReflectionMethod($handler, 'countCharacterQuestCollectiblesForObjective'))
      ->invoke($handler, 1, 1, 'quest', 'objective');
    $this->assertSame(2, $count);
  }

  /**
   * Transfer rechecks actor composition after starting its transaction.
   */
  public function testCollectibleTransferRechecksBeforeWrite(): void {
    $options = ['database' => ':memory:'];
    $database = new class(SqliteConnection::open($options), $options) extends SqliteConnection {

      /**
       * Simulates an actor becoming marked between preflight and transaction.
       */
      public function startTransaction($name = '') {
        $this->update('dc_campaign_characters')->fields([
          'state_data' => '{"storyline_actor_source_hash":"unverified"}',
        ])->condition('id', 1)->execute();
        return parent::startTransaction($name);
      }

    };
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_item_instances} (id INTEGER PRIMARY KEY, campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, updated INTEGER)');
    $database->insert('dc_campaign_characters')->fields(['id' => 1, 'campaign_id' => 1, 'state_data' => '{}'])->execute();
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'item_instance_id' => 'item',
      'item_id' => 'item',
      'location_type' => 'room',
      'location_ref' => 'room',
      'quantity' => 1,
      'state_data' => '{}',
    ])->execute();
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(ExplorationPhaseHandler::class, 'database'))->setValue($handler, $database);
    try {
      (new \ReflectionMethod($handler, 'transferQuestSearchCollectible'))->invoke($handler, 1, 1, [
        'id' => 1,
        'item_instance_id' => 'item',
        'location_ref' => 'room',
      ]);
      $this->fail('A newly marked actor must block item transfer.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertSame('room', $database->query('SELECT location_type FROM {dc_campaign_item_instances} WHERE id = 1')->fetchField());
    $this->assertFalse($database->inTransaction());
  }

  /**
   * Creates a small campaign and collectible fixture.
   */
  private function collectibleFixture(): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_item_instances} (id INTEGER PRIMARY KEY, campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, updated INTEGER)');
    $database->insert('dc_campaign_item_instances')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'item_instance_id' => 'item',
      'item_id' => 'item',
      'location_type' => 'room',
      'location_ref' => 'room',
      'quantity' => 2,
      'state_data' => '{"quest_id":"quest","objective_id":"objective"}',
    ])->execute();
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(ExplorationPhaseHandler::class, 'database'))->setValue($handler, $database);
    return [$handler, $database];
  }

  /**
   * @covers ::findRoomIndexById
   */
  public function testFindRoomIndexByIdReturnsMatchingIndex(): void {
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($handler, 'findRoomIndexById');
    $method->setAccessible(TRUE);

    $dungeon_data = [
      'rooms' => [
        ['room_id' => 'room-a'],
        ['room_id' => 'room-b'],
      ],
    ];

    $this->assertSame(1, $method->invoke($handler, 'room-b', $dungeon_data));
    $this->assertNull($method->invoke($handler, 'room-z', $dungeon_data));
  }

  /**
   * @covers ::getActiveRoom
   * @covers ::getActiveRoomIndex
   */
  public function testGetActiveRoomResolvesRoomFromActiveId(): void {
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))
      ->newInstanceWithoutConstructor();
    $get_active_room = new \ReflectionMethod($handler, 'getActiveRoom');
    $get_active_room->setAccessible(TRUE);
    $get_active_room_index = new \ReflectionMethod($handler, 'getActiveRoomIndex');
    $get_active_room_index->setAccessible(TRUE);

    $dungeon_data = [
      'active_room_id' => 'room-b',
      'rooms' => [
        ['room_id' => 'room-a', 'name' => 'Entry'],
        ['room_id' => 'room-b', 'name' => 'Vault'],
      ],
    ];

    $this->assertSame(1, $get_active_room_index->invoke($handler, $dungeon_data));
    $this->assertSame('Vault', $get_active_room->invoke($handler, $dungeon_data)['name']);
  }

  /**
   * @covers ::findRoomInDungeon
   */
  public function testFindRoomInDungeonReturnsRoomById(): void {
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($handler, 'findRoomInDungeon');
    $method->setAccessible(TRUE);

    $dungeon_data = [
      'rooms' => [
        ['room_id' => 'room-a', 'name' => 'Entry'],
        ['room_id' => 'room-b', 'name' => 'Vault'],
      ],
    ];

    $this->assertSame('Entry', $method->invoke($handler, 'room-a', $dungeon_data)['name']);
    $this->assertNull($method->invoke($handler, 'room-z', $dungeon_data));
  }

  /**
   * @covers ::validateIntent
   */
  public function testPublishedTransitionRequiresAvailableCanonicalExit(): void {
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))
      ->newInstanceWithoutConstructor();
    $navigation = $this->createMock(NavigationService::class);
    (new \ReflectionProperty(ExplorationPhaseHandler::class, 'navigationService'))
      ->setValue($handler, $navigation);
    $dungeon = [
      'source_dungeon_id' => 'published-dungeon',
      'active_room_id' => 'entry',
      'rooms' => [
        ['room_id' => 'entry'],
        ['room_id' => 'next'],
        ['room_id' => 'distant'],
      ],
    ];
    $intent = [
      'type' => 'transition',
      'params' => [
        'target_room_id' => 'next',
        'connection_id' => 'entry-next',
        'target_hex' => ['q' => 1, 'r' => 0],
      ],
    ];
    $resolved = NULL;
    $navigation->expects($this->exactly(5))
      ->method('resolveRequestedCapability')
      ->with($dungeon, 'entry', 'entry-next', ['q' => 1, 'r' => 0])
      ->willReturnCallback(static function () use (&$resolved): ?array {
        return $resolved;
      });

    $this->assertFalse($handler->validateIntent($intent, [], $dungeon)['valid']);
    $resolved = ['target_room_id' => 'distant', 'available' => TRUE, 'is_discovered' => TRUE];
    $this->assertFalse($handler->validateIntent($intent, [], $dungeon)['valid']);
    $resolved = ['target_room_id' => 'next', 'available' => FALSE, 'is_discovered' => TRUE, 'blocked_reason' => 'locked'];
    $this->assertFalse($handler->validateIntent($intent, [], $dungeon)['valid']);
    $resolved = ['target_room_id' => 'next', 'available' => TRUE, 'is_discovered' => FALSE];
    $this->assertFalse($handler->validateIntent($intent, [], $dungeon)['valid']);
    $resolved = ['target_room_id' => 'next', 'available' => TRUE, 'is_discovered' => TRUE];
    $this->assertTrue($handler->validateIntent($intent, [], $dungeon)['valid']);
  }

  /**
   * @covers ::validateIntent
   */
  public function testPublishedInteractionRequiresPlacementInActiveRoom(): void {
    $handler = (new \ReflectionClass(ExplorationPhaseHandler::class))
      ->newInstanceWithoutConstructor();
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchField')->willReturn(json_encode([
      'entities' => [['instance_id' => 'entry-marker']],
    ], JSON_THROW_ON_ERROR));
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->with('dc_campaign_districts', 'r')->willReturn($select);
    (new \ReflectionProperty(ExplorationPhaseHandler::class, 'database'))->setValue($handler, $database);
    $targeting = $this->createMock(ActionTargetingService::class);
    $targeting->method('normalizeTargetRef')->willReturnCallback(static fn(?string $target): ?string => $target);
    (new \ReflectionProperty(ExplorationPhaseHandler::class, 'actionTargetingService'))->setValue($handler, $targeting);
    $dungeon = [
      'source_dungeon_id' => 'published-dungeon',
      'campaign_id' => 123,
      'active_room_id' => 'entry',
      'rooms' => [
        ['room_id' => 'entry', 'entities' => [['instance_id' => 'entry-marker']]],
        ['room_id' => 'next', 'entities' => [['instance_id' => 'next-marker']]],
      ],
    ];
    foreach ([NULL, '', 'next-marker', 'invented-marker'] as $target) {
      $this->assertFalse($handler->validateIntent([
        'type' => 'interact',
        'target' => $target,
      ], [], $dungeon)['valid']);
    }
    $this->assertTrue($handler->validateIntent([
      'type' => 'interact',
      'target' => 'entry-marker',
    ], [], $dungeon)['valid']);
    unset($dungeon['source_dungeon_id']);
    $this->assertTrue($handler->validateIntent([
      'type' => 'interact',
      'target' => 'invented-marker',
    ], [], $dungeon)['valid']);
  }

}
