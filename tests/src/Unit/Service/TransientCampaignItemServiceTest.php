<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\TransientCampaignItemService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group transient_items
 */
class TransientCampaignItemServiceTest extends UnitTestCase {

  public function testSpawnReplacesPriorSourceItemAndUseObeysPolicy(): void {
    [$database, $inventory] = $this->services();
    $service = new TransientCampaignItemService($database, $inventory);
    $mutation = [
      'kind' => 'transient_item_spawn',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
      'value_payload' => [
        'source_definition' => 'spell:summon_instrument',
        'usable_by' => 'source',
        'item' => [
          'id' => 'summoned_instrument',
          'name' => 'Summoned Instrument',
          'type' => 'held_item',
        ],
      ],
    ];

    $first = $service->spawnFromMutation(
      $mutation,
      'actor-1',
      $this->context(1000)
    );
    $second = $service->spawnFromMutation(
      $mutation,
      'actor-1',
      $this->context(1010)
    );

    $this->assertSame(
      [$first['item_instance_id']],
      $second['replaced_item_instance_ids']
    );
    $this->assertCount(1, $database
      ->query('SELECT item_instance_id FROM {dc_campaign_item_instances}')
      ->fetchAll());
    $used = $service->use(
      $second['item_instance_id'],
      'actor-1',
      7,
      'perform',
      1020
    );
    $this->assertFalse($used['consumed']);
    $this->assertSame(1, $used['uses']);
    $this->assertCount(1, $database
      ->query('SELECT item_instance_id FROM {dc_campaign_item_instances}')
      ->fetchAll());

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("is not usable by 'actor-2'");
    $service->use(
      $second['item_instance_id'],
      'actor-2',
      7,
      'perform',
      1020
    );
  }

  public function testOneUsePlasterConsumesAndCarriesBenefits(): void {
    [$database, $inventory] = $this->services();
    $service = new TransientCampaignItemService($database, $inventory);
    $spawn = $service->spawnFromMutation([
      'kind' => 'transient_item_spawn',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
      'value_payload' => [
        'source_definition' => 'spell:healing_plaster',
        'max_uses' => 1,
        'consume_on_use' => TRUE,
        'allowed_actions' => ['administer_first_aid', 'treat_wounds'],
        'benefits' => [
          'substitutes_for' => ['healers_tools'],
          'medicine_item_bonus' => 1,
        ],
        'item' => [
          'id' => 'healing_plaster',
          'name' => 'Healing Plaster',
          'type' => 'consumable',
        ],
      ],
    ], 'actor-1', $this->context(1000));

    $used = $service->use(
      $spawn['item_instance_id'],
      'actor-1',
      7,
      'treat_wounds',
      1100
    );

    $this->assertTrue($used['consumed']);
    $this->assertSame(1, $used['benefits']['medicine_item_bonus']);
    $this->assertCount(0, $database
      ->query('SELECT item_instance_id FROM {dc_campaign_item_instances}')
      ->fetchAll());
  }

  public function testElapsedExpiryRemovesTransientRow(): void {
    [$database, $inventory] = $this->services();
    $service = new TransientCampaignItemService($database, $inventory);
    $spawn = $service->spawnFromMutation([
      'kind' => 'transient_item_spawn',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 10],
      'value_payload' => [
        'source_definition' => 'spell:summon_instrument',
        'item' => [
          'id' => 'summoned_instrument',
          'name' => 'Summoned Instrument',
          'type' => 'held_item',
        ],
      ],
    ], 'actor-1', $this->context(1000));

    $this->assertSame(
      [$spawn['item_instance_id']],
      $service->expireElapsed(7, 1010)
    );
    $this->assertCount(0, $database
      ->query('SELECT item_instance_id FROM {dc_campaign_item_instances}')
      ->fetchAll());
  }

  private function context(int $now): array {
    return [
      'campaign_id' => 7,
      'now' => $now,
      'action_id' => 'spell:test',
      'source' => [
        'scope' => 'participant',
        'id' => 'actor-1',
        'entity_ref' => 'actor-1',
      ],
    ];
  }

  private function services(): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query(
      'CREATE TABLE {dc_campaign_item_instances} '
      . '(id INTEGER PRIMARY KEY, campaign_id INTEGER, '
      . 'item_instance_id TEXT, item_id TEXT, location_type TEXT, '
      . 'location_ref TEXT, quantity INTEGER, state_data TEXT, '
      . 'created INTEGER, updated INTEGER)'
    );
    return [
      $database,
      new TransientInventoryStub($database),
    ];
  }

}

final class TransientInventoryStub extends InventoryManagementService {

  public function __construct(
    private readonly Connection $stubDatabase,
  ) {}

  public function addItemToInventory(
    string $owner_id,
    string $owner_type,
    array $item,
    string $location = 'carried',
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    $instance_id = 'transient-' . uniqid();
    $state = $item + ['item_instance_id' => $instance_id];
    $this->stubDatabase->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => $campaign_id ?? 0,
      'item_instance_id' => $instance_id,
      'item_id' => (string) ($item['id'] ?? ''),
      'location_type' => $location,
      'location_ref' => $owner_id,
      'quantity' => $quantity,
      'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
      'created' => time(),
      'updated' => time(),
    ])->execute();
    return [
      'success' => TRUE,
      'item_instance_id' => $instance_id,
    ];
  }

  public function removeItemFromInventory(
    string $owner_id,
    string $owner_type,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    $query = $this->stubDatabase->delete('dc_campaign_item_instances')
      ->condition('campaign_id', $campaign_id ?? 0)
      ->condition('item_instance_id', $item_instance_id);
    $query->execute();
    return ['success' => TRUE, 'inventory' => []];
  }

  public function consumeItemTransaction(
    array $source_storage,
    string $item_instance_id,
    int $quantity = 1,
    ?int $campaign_id = NULL
  ): array {
    return $this->removeItemFromInventory(
      (string) $source_storage['owner_id'],
      (string) $source_storage['owner_type'],
      $item_instance_id,
      $quantity,
      $campaign_id
    );
  }

}
