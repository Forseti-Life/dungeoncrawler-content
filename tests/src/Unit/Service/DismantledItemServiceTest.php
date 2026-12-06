<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\DismantledItemService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
final class DismantledItemServiceTest extends TestCase {

  public function testDisassemblesAndRestoresOriginalItemState(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query(
      'CREATE TABLE {dc_campaign_item_instances} ('
      . 'item_instance_id TEXT PRIMARY KEY, campaign_id INTEGER, '
      . 'location_ref TEXT, state_data TEXT, updated INTEGER)'
    );
    $database->insert('dc_campaign_item_instances')->fields([
      'item_instance_id' => 'item-7',
      'campaign_id' => 7,
      'location_ref' => 'caster',
      'state_data' => json_encode([
        'component_pieces' => TRUE,
        'bulk' => 0.5,
        'broken' => FALSE,
        'hidden' => FALSE,
        'visibility' => 'visible',
        'conditions' => [],
        'hit_points' => ['current' => 10, 'maximum' => 10],
      ], JSON_THROW_ON_ERROR),
      'updated' => 1,
    ])->execute();
    $service = new DismantledItemService($database);

    $service->dismantle(
      7,
      'caster',
      'item-7',
      'spell:dismantle'
    );
    $active = json_decode((string) $database->select(
      'dc_campaign_item_instances',
      'i'
    )->fields('i', ['state_data'])->execute()->fetchField(), TRUE);
    $this->assertTrue($active['dismantled']);
    $this->assertTrue($active['broken']);
    $this->assertTrue($active['hidden']);

    $restored = $service->restore(
      7,
      'caster',
      'spell:dismantle'
    );
    $this->assertSame(['item-7'], $restored['restored_item_instance_ids']);
    $state = json_decode((string) $database->select(
      'dc_campaign_item_instances',
      'i'
    )->fields('i', ['state_data'])->execute()->fetchField(), TRUE);
    $this->assertFalse($state['broken']);
    $this->assertFalse($state['hidden']);
    $this->assertSame(10, $state['hit_points']['current']);
  }

}
