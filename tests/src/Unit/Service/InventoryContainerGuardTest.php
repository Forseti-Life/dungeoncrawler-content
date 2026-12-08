<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\ContainerManagementService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\StorylineActorSourceBindingStorage;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Exercises source-bound inventory safety for nested containers.
 *
 * @group dungeoncrawler_content
 */
class InventoryContainerGuardTest extends TestCase {

  /**
   * Legacy unscoped container operations cannot bypass composition safety.
   *
   * @dataProvider legacyContainerOperations
   */
  public function testLegacyContainerOperationsFailBeforeAccess(string $operation): void {
    [, $db] = $this->fixture();
    $this->bindActor($db);
    $service = new ContainerManagementService($db);
    try {
      match ($operation) {
        'create' => $service->createContainer('new', 'chest', 'Chest', [], 2),
        'read' => $service->getContainer('inner', 2),
        'contents' => $service->getContainerContents('inner', 2),
        'lock' => $service->lockContainer('inner'),
        'unlock' => $service->unlockContainer('inner'),
        'locked' => $service->isLocked('inner'),
        'destroy' => $service->destroyContainer('inner', 'room', 'room', 2),
        'bulk' => $service->calculateContainerBulk('inner', 2),
        'capacity' => $service->getContainerCapacity('inner', 2),
      };
      $this->fail('Unscoped container access must not bypass source composition.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertSame(3, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
  }

  public static function legacyContainerOperations(): array {
    return array_map(static fn(string $operation): array => [$operation], [
      'create', 'read', 'contents', 'lock', 'unlock', 'locked',
      'destroy', 'bulk', 'capacity',
    ]);
  }

  public function testLegacyContainerReadsRemainAvailableWhenUnbound(): void {
    [, $db] = $this->fixture();
    $service = new ContainerManagementService($db);
    $this->assertSame('inner', $service->getContainer('inner')['container_id']);
    $this->assertSame('item', $service->getContainerContents('inner')[0]['item_instance_id']);
    $this->assertSame(0.1, $service->calculateContainerBulk('inner'));
    $this->assertFalse($service->isLocked('inner'));
  }

  /**
   * Container operations cannot bypass a source-bound character.
   *
   * @dataProvider operations
   */
  public function testNestedContainerOperationsFailBeforeAccess(string $operation): void {
    [$service, $db] = $this->fixture();
    $this->bindActor($db);
    $source = ['owner_id' => 'inner', 'owner_type' => 'container'];
    $destination = ['owner_id' => 'outer', 'owner_type' => 'container'];
    try {
      match ($operation) {
        'read' => $service->getInventory('inner', 'container', 1),
        'bulk' => $service->calculateCurrentBulk('inner', 'container', 1),
        'add' => $service->addItemToInventory('inner', 'container', [], 'container', 1, 1),
        'remove' => $service->removeItemFromInventory('inner', 'container', 'item', 1, 1),
        'sell' => $service->sellItem('inner', 'container', 'item', FALSE, 1),
        'consume' => $service->consumeItemTransaction($source, 'item', 1, 1),
        'validate-consume' => $service->validateConsumeItemTransaction($source, 'item', 1, 1),
        'transfer' => $service->transferItemTransaction($source, $destination, 'item', 1, 1),
        'validate-transfer' => $service->validateTransferTransaction($source, $destination, 'item', 1, 1),
        'room-read' => $service->getInventory('room', 'room', 1),
        'room-bulk' => $service->calculateCurrentBulk('room', 'room', 1),
        'room-transfer' => $service->transferItemTransaction(
          ['owner_id' => 'room', 'owner_type' => 'room'], $destination, 'item', 1, 1,
        ),
      };
      $this->fail('A nested container must not bypass source composition.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertSame(1, (int) $db->query("SELECT quantity FROM {dc_campaign_item_instances} WHERE item_instance_id = 'item'")->fetchField());
  }

  /**
   * Direct reads, mutations and their validation paths.
   */
  public static function operations(): array {
    return array_map(static fn(string $operation): array => [$operation], [
      'read', 'bulk', 'add', 'remove', 'sell', 'consume',
      'validate-consume', 'transfer', 'validate-transfer', 'room-read',
      'room-bulk', 'room-transfer',
    ]);
  }

  /**
   * Broad inventory writers recheck actors after the initial preflight.
   *
   * @dataProvider broadWriteOperations
   */
  public function testBroadWriteRechecksActorInTransaction(string $owner_type, string $operation): void {
    [, $db] = $this->fixture();
    $db->query('CREATE TABLE {dc_campaign_log} (campaign_id INTEGER, log_type TEXT, message TEXT, context TEXT, created INTEGER)');
    $service = new class($db, $this->createMock(AccountProxyInterface::class), $this->createMock(CharacterStateService::class)) extends InventoryManagementService {

      /**
       * Whether the test has introduced a marker.
       */
      private bool $introducedMarker = FALSE;

      /**
       * Simulates an actor becoming marked after the initial preflight.
       */
      protected function assertOwnerInventoryCompositionReady(string $owner_id, string $owner_type, ?int $campaign_id): void {
        parent::assertOwnerInventoryCompositionReady($owner_id, $owner_type, $campaign_id);
        if (!$this->introducedMarker) {
          $this->introducedMarker = TRUE;
          $this->database->update('dc_campaign_characters')->fields([
            'state_data' => json_encode(['storyline_actor_source_hash' => str_repeat('a', 64)], JSON_THROW_ON_ERROR),
          ])->condition('id', 1)->execute();
        }
      }

      /**
       * Capacity is unrelated to the binding recheck.
       */
      protected function validateAddCapacity(string $owner_id, string $owner_type, array $item, int $quantity, ?int $campaign_id = NULL): void {}

    };
    $owner_id = $owner_type === 'room' ? 'room' : 'inner';
    try {
      match ($operation) {
        'add' => $service->addItemToInventory($owner_id, $owner_type, [
          'id' => 'torch',
          'name' => 'Torch',
          'type' => 'gear',
        ], 'carried', 1, 1),
        'remove' => $service->removeItemFromInventory($owner_id, $owner_type, 'item', 1, 1),
        'location' => $service->changeItemLocation($owner_id, $owner_type, 'item', 'worn', 1),
      };
      $this->fail('A newly marked actor must block broad inventory mutation.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertSame(3, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertFalse($db->inTransaction());
  }

  /**
   * Room and container add, remove and location changes.
   */
  public static function broadWriteOperations(): array {
    return [
      ['room', 'add'], ['room', 'remove'], ['room', 'location'],
      ['container', 'add'], ['container', 'remove'], ['container', 'location'],
    ];
  }

  /**
   * An unbound nested container remains writable.
   */
  public function testUnboundContainerRemovalStillWorks(): void {
    [$service, $db] = $this->fixture();
    $db->query('CREATE TABLE {dc_campaign_log} (campaign_id INTEGER, log_type TEXT, message TEXT, context TEXT, created INTEGER)');
    $result = $service->removeItemFromInventory('inner', 'container', 'item', 1, 1);
    $this->assertTrue($result['success']);
    $this->assertSame([], $result['inventory']['items']);
    $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertFalse($db->inTransaction());
  }

  /**
   * Legacy container writes remain usable under their unscoped guard.
   */
  public function testUnboundLegacyContainerMutations(): void {
    [$inventory, $db] = $this->fixture();
    $db->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN id INTEGER');
    $db->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN created INTEGER');
    $db->query('ALTER TABLE {dc_campaign_item_instances} ADD COLUMN updated INTEGER');
    $service = new ContainerManagementService($db);
    $this->assertTrue($service->createContainer('new', 'chest', 'Chest', [], 1)['success']);
    $definition = $db->select('dc_campaign_content_registry', 'r')->fields('r', ['schema_data'])
      ->condition('campaign_id', 1)->condition('content_id', 'new')->execute()->fetchField();
    $this->assertSame(20, json_decode($definition, TRUE)['container_stats']['capacity']);
    $this->assertSame(20.0, $inventory->getInventoryCapacity('new', 'container', 1));
    $this->assertTrue($service->lockContainer('inner', 17)['success']);
    $this->assertTrue($service->isLocked('inner'));
    $this->assertTrue($service->unlockContainer('inner')['success']);
    $this->assertFalse($service->isLocked('inner'));
    $result = $service->destroyContainer('inner', 'room', 'room', 1);
    $this->assertSame(1, $result['items_moved']);
    $this->assertSame('Container destroyed; 1 items moved to room', $result['message']);
    $item = $db->select('dc_campaign_item_instances', 'i')->fields('i')
      ->condition('item_instance_id', 'item')->execute()->fetchAssoc();
    $this->assertSame('room', $item['location_type']);
    $this->assertSame('room', $item['location_ref']);
    $this->assertFalse($db->inTransaction());
  }

  /**
   * A failed legacy destroy rolls back its item moves.
   */
  public function testLegacyContainerDestroyRollsBackOnFailure(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query("CREATE TABLE {dc_campaign_item_instances} (item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT CHECK(location_ref != 'forbidden' OR item_id != 'second'), quantity INTEGER, state_data TEXT, updated INTEGER)");
    foreach ([['inner', 'outer'], ['item', 'inner'], ['second', 'inner']] as [$id, $owner]) {
      $db->insert('dc_campaign_item_instances')->fields([
        'item_instance_id' => $id,
        'item_id' => $id,
        'location_type' => 'container',
        'location_ref' => $owner,
        'quantity' => 1,
        'state_data' => '{}',
      ])->execute();
    }
    try {
      (new ContainerManagementService($db))->destroyContainer('inner', 'room', 'forbidden', 1);
      $this->fail('A failed item move must abort container destruction.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
    }
    $this->assertSame(3, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertSame('inner', $db->query("SELECT location_ref FROM {dc_campaign_item_instances} WHERE item_instance_id = 'item'")->fetchField());
    $this->assertFalse($db->inTransaction());
  }

  /**
   * An unscoped read must not bypass a binding in another campaign.
   */
  public function testUnscopedContainerReadFailsClosed(): void {
    [$service, $db] = $this->fixture();
    $this->bindActor($db);
    $this->expectExceptionMessage('storyline_actor_inventory_composition_unavailable:1');
    $service->getInventory('inner', 'container');
  }

  /**
   * A marker remains blocking even when binding storage is unavailable.
   */
  public function testUnverifiedMarkerBlocksContainerReadWithoutBindingTable(): void {
    [$service, $db] = $this->fixture();
    $db->schema()->dropTable('dc_storyline_actor_source_bindings');
    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"storyline_actor_source_hash":"forged"}',
    ])->condition('id', 1)->execute();
    $this->expectExceptionMessage('storyline_actor_inventory_composition_unavailable:1');
    $service->getInventory('inner', 'container', 1);
  }

  /**
   * Invalid nonempty actor state cannot hide a binding marker.
   *
   * @dataProvider invalidActorStates
   */
  public function testMalformedActorStateBlocksContainerRead(string $state): void {
    [$service, $db] = $this->fixture();
    $db->update('dc_campaign_characters')->fields(['state_data' => $state])
      ->condition('id', 1)->execute();
    try {
      (new StorylineActorSourceBindingStorage($db))->isBoundOrMarked(1, $state);
      $this->fail('Invalid actor state cannot be treated as unbound.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_inventory_state_invalid:1', $exception->getMessage());
    }
    $this->expectExceptionMessage('storyline_actor_inventory_state_invalid:1');
    $service->getInventory('inner', 'container', 1);
  }

  /**
   * Nonempty actor state must be a JSON object.
   */
  public static function invalidActorStates(): array {
    return [['{'], ['null'], ['[]']];
  }

  /**
   * Unmarked legacy actors remain readable without binding storage.
   */
  public function testLegacyContainerReadWithoutBindingTable(): void {
    [$service, $db] = $this->fixture();
    $db->schema()->dropTable('dc_storyline_actor_source_bindings');
    $inventory = $service->getInventory('inner', 'container', 1);
    $this->assertSame('item', $inventory['items'][0]['item_instance_id']);
  }

  /**
   * An unbound room remains readable.
   */
  public function testUnboundRoomInventoryRemainsReadable(): void {
    [$service] = $this->fixture();
    $inventory = $service->getInventory('room', 'room', 1);
    $this->assertSame([], $inventory['items']);
    $this->assertSame(0.0, $inventory['totalBulk']);
  }

  /**
   * Historical empty actor state does not imply a source binding.
   *
   * @dataProvider emptyActorStates
   */
  public function testLegacyEmptyActorStateRemainsReadable(?string $state): void {
    [$service, $db] = $this->fixture();
    $db->update('dc_campaign_characters')->fields(['state_data' => $state])
      ->condition('id', 1)->execute();
    $inventory = $service->getInventory('inner', 'container', 1);
    $this->assertSame('item', $inventory['items'][0]['item_instance_id']);
  }

  /**
   * Existing legacy empty state encodings.
   */
  public static function emptyActorStates(): array {
    return [[NULL], ['']];
  }

  /**
   * Bulk queries cannot bypass the character inventory preflight.
   */
  public function testCharacterBulkUsesCompositionPreflight(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->once())->method('assertStorylineInventoryCompositionReady')
      ->with('1', 1)->willThrowException(new \LogicException('storyline_actor_inventory_composition_unavailable:1'));
    $service = new InventoryManagementService($db, $this->createMock(AccountProxyInterface::class), $state);
    $this->expectExceptionMessage('storyline_actor_inventory_composition_unavailable:1');
    $service->calculateCurrentBulk('1', 'character', 1);
  }

  /**
   * Orphaned legacy owners in an unbound campaign remain readable.
   */
  public function testUnboundContainerWithUnresolvedOwnerRemainsReadable(): void {
    [$service, $db] = $this->fixture();
    $this->bindActor($db);
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 2,
      'item_instance_id' => 'legacy-pack',
      'item_id' => 'pack',
      'location_type' => 'carried',
      'location_ref' => 'missing-character',
      'quantity' => 1,
      'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 2,
      'item_instance_id' => 'legacy-item',
      'item_id' => 'item',
      'location_type' => 'container',
      'location_ref' => 'legacy-pack',
      'quantity' => 1,
      'state_data' => '{}',
    ])->execute();
    $inventory = $service->getInventory('legacy-pack', 'container', 2);
    $this->assertSame('legacy-item', $inventory['items'][0]['item_instance_id']);
    $this->assertSame(0.1, $inventory['totalBulk']);
  }

  /**
   * Creates real actor and nested item rows.
   */
  private function fixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, uuid TEXT, instance_id TEXT, source_character_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->query("CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, position_h3 TEXT DEFAULT '', quantity INTEGER, state_data TEXT)");
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, content_type, content_id))');
    foreach ([1, 2] as $campaign) {
      $db->insert('dc_campaign_content_registry')->fields([
        'campaign_id' => $campaign,
        'content_type' => 'item',
        'content_id' => 'item',
        'name' => 'Item',
        'schema_data' => '{"item_type":"gear","bulk":"L"}',
      ])->execute();
    }
    $db->query('CREATE TABLE {dc_campaign_districts} (room_id TEXT)');
    $db->insert('dc_campaign_districts')->fields(['room_id' => 'room'])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'uuid' => '11111111-1111-1111-1111-111111111111',
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => '{}',
    ])->execute();
    foreach ([
      ['outer', 'carried', '1'],
      ['inner', 'container', 'outer'],
      ['item', 'container', 'inner'],
    ] as [$id, $location, $owner]) {
      $db->insert('dc_campaign_item_instances')->fields([
        'campaign_id' => 1,
        'item_instance_id' => $id,
        'item_id' => $id,
        'location_type' => $location,
        'location_ref' => $owner,
        'quantity' => 1,
        'state_data' => '{}',
      ])->execute();
    }
    return [new InventoryManagementService(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CharacterStateService::class),
      ), $db,
    ];
  }

  /**
   * Creates a durable actor binding with no mutable state marker.
   */
  private function bindActor(Connection $db): void {
    $db->insert('dc_storyline_actor_source_bindings')->fields([
      'campaign_character_id' => 1,
      'actor_uuid' => '11111111-1111-1111-1111-111111111111',
      'campaign_id' => 1,
      'instance_id' => 'actor',
      'actor_id' => 'actor',
      'source_character_id' => 10,
      'source_hash' => str_repeat('a', 64),
    ])->execute();
  }

}
