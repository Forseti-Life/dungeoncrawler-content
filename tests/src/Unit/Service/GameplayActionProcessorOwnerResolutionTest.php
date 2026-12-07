<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalActionRegistryService;
use Drupal\dungeoncrawler_content\Service\GameplayActionProcessor;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests owner-id placeholder resolution in gameplay inventory action specs.
 *
 * @group dungeoncrawler_content
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\GameplayActionProcessor
 */
final class GameplayActionProcessorOwnerResolutionTest extends UnitTestCase {

  /**
   * Gameplay state writes must not bypass campaign source composition.
   */
  public function testCharacterStateChangesRejectUncomposedCampaigns(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, character_data TEXT, state_data TEXT, changed INTEGER, updated INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'character_data' => '{"hit_points":{"current":5,"max":10}}',
      'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 2,
      'campaign_id' => 1,
      'character_data' => '{}',
      'state_data' => '{"storyline_actor_source_hash":"uncomposed"}',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $processor = new GameplayActionProcessor(
      $db,
      $logger_factory,
      $this->createMock(InventoryManagementService::class),
      $this->createMock(CanonicalActionRegistryService::class),
    );
    $actions = [['state_changes' => ['character' => ['hp_delta' => 2]]]];
    try {
      $processor->applyCharacterStateChanges(2, $actions);
      $this->fail('A marked actor must not be changed.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_gameplay_composition_unavailable:2', $exception->getMessage());
    }
    try {
      $processor->applyCharacterStateChanges(1, $actions);
      $this->fail('A marked campaign actor must block uncomposed gameplay state.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:2', $exception->getMessage());
    }
    $this->assertSame('{"hit_points":{"current":5,"max":10}}', $db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', 2)->execute();
    $result = $processor->applyCharacterStateChanges(1, $actions);
    $this->assertSame(5, $result['hp_before']);
    $this->assertSame(7, $result['hp_after']);
  }

  /**
   * Blocks uncomposed room inventory, while preserving unbound reads.
   */
  public function testRoomInventoryRejectsUncomposedActorsBeforeReadingItems(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT, name TEXT, type TEXT, character_data TEXT, location_type TEXT, location_ref TEXT)');
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, environment_tags TEXT, contents_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_id TEXT, item_instance_id TEXT, quantity INTEGER, state_data TEXT, location_type TEXT, location_ref TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17,
      'campaign_id' => 1,
      'state_data' => '{"storyline_actor_source_hash":"uncomposed"}',
    ])->execute();
    $db->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'room',
      'name' => 'Room',
      'environment_tags' => '[]',
      'contents_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1,
      'item_id' => 'torch',
      'item_instance_id' => 'item-1',
      'quantity' => 1,
      'state_data' => '{"name":"Torch"}',
      'location_type' => 'room',
      'location_ref' => 'room',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $inventory = $this->createMock(InventoryManagementService::class);
    $inventory->method('getInventory')->willReturn([]);
    $processor = new GameplayActionProcessor($db, $logger_factory, $inventory, $this->createMock(CanonicalActionRegistryService::class));

    try {
      $processor->buildRoomInventory(1, 'room', [], []);
      $this->fail('Uncomposed actors must block room inventory reads.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:17', $exception->getMessage());
    }

    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', 17)->execute();
    $result = $processor->buildRoomInventory(1, 'room', [], []);
    $this->assertSame('Torch', $result['items'][0]['name']);
    $this->assertSame('item-1', $result['items'][0]['item_instance_id']);
  }

  /**
   * @covers ::resolveActorStorageOwnerId
   */
  public function testResolveActorStorageOwnerIdResolvesActingCharacterToken(): void {
    $processor = $this->createProcessor();

    $this->assertSame('172', $processor->resolveActorStorageOwnerIdForTest('ACTING_CHARACTER', 172));
    $this->assertSame('172', $processor->resolveActorStorageOwnerIdForTest('acting_character', 172));
    $this->assertSame('vault-4', $processor->resolveActorStorageOwnerIdForTest('vault-4', 172));
  }

  /**
   * @covers ::extractTransferSpec
   */
  public function testExtractTransferSpecResolvesActingCharacterOwnerIds(): void {
    $processor = $this->createProcessor();

    $spec = $processor->extractTransferSpecForTest([
      'details' => [
        'transfer' => [
          'item_instance_id' => 'ii-9',
          'source_owner_type' => 'character',
          'source_owner_id' => 'ACTING_CHARACTER',
          'dest_owner_type' => 'container',
          'dest_owner_id' => 'ACTING_CHARACTER',
          'quantity' => 2,
        ],
      ],
    ], 333);

    $this->assertTrue($spec['valid']);
    $this->assertSame('333', $spec['source']['owner_id']);
    $this->assertSame('333', $spec['destination']['owner_id']);
  }

  /**
   * @covers ::extractCurrencyTransferSpec
   */
  public function testExtractCurrencyTransferSpecResolvesActingCharacterOwnerIds(): void {
    $processor = $this->createProcessor();

    $spec = $processor->extractCurrencyTransferSpecForTest([
      'details' => [
        'currency_transfer' => [
          'source_owner_type' => 'character',
          'source_owner_id' => 'acting_character',
          'dest_owner_type' => 'merchant',
          'dest_owner_id' => 'ACTING_CHARACTER',
          'denomination' => 'gp',
          'amount' => 4,
        ],
      ],
    ], 442);

    $this->assertTrue($spec['valid']);
    $this->assertSame('442', $spec['source']['owner_id']);
    $this->assertSame('442', $spec['destination']['owner_id']);
  }

  /**
   * @covers ::extractConsumeSpec
   */
  public function testExtractConsumeSpecResolvesActingCharacterOwnerId(): void {
    $processor = $this->createProcessor();

    $spec = $processor->extractConsumeSpecForTest([
      'details' => [
        'consume' => [
          'item_instance_id' => 'ii-11',
          'source_owner_type' => 'character',
          'source_owner_id' => 'ACTING_CHARACTER',
          'quantity' => 1,
        ],
      ],
    ], 551);

    $this->assertTrue($spec['valid']);
    $this->assertSame('551', $spec['source']['owner_id']);
  }

  private function createProcessor(): object {
    return new class extends GameplayActionProcessor {
      public function __construct() {}

      public function resolveActorStorageOwnerIdForTest(string $owner_id, int $acting_character_id): string {
        return $this->resolveActorStorageOwnerId($owner_id, $acting_character_id);
      }

      public function extractTransferSpecForTest(array $action, int $acting_character_id): array {
        return $this->extractTransferSpec($action, $acting_character_id);
      }

      public function extractCurrencyTransferSpecForTest(array $action, int $acting_character_id): array {
        return $this->extractCurrencyTransferSpec($action, $acting_character_id);
      }

      public function extractConsumeSpecForTest(array $action, int $acting_character_id): array {
        return $this->extractConsumeSpec($action, $acting_character_id);
      }
    };
  }

}
