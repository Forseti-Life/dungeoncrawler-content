<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\EffectInstanceService;
use Drupal\dungeoncrawler_content\Service\ItemEffectTargetAdapter;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class ItemEffectTargetAdapterTest extends UnitTestCase {

  public function testAppliesTypedDamageAndBrokenStateToCanonicalItem(): void {
    $database = $this->createMock(Connection::class);
    $select = $this->createMock(Select::class);
    $statement = $this->createMock(StatementInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $statement->method('fetchAssoc')->willReturn([
      'id' => 12,
      'item_instance_id' => 'item-44',
      'state_data' => json_encode([
        'hit_points' => [
          'current' => 10,
          'maximum' => 12,
          'broken_threshold' => 6,
        ],
        'hardness' => 2,
      ]),
    ]);
    $database->method('select')->willReturn($select);
    $update = $this->createMock(Update::class);
    $captured = [];
    $update->method('fields')->willReturnCallback(
      static function (array $fields) use (&$captured, $update): object {
        $captured = $fields;
        return $update;
      }
    );
    $update->method('condition')->willReturnSelf();
    $update->method('execute')->willReturn(1);
    $database->method('update')->willReturn($update);
    $adapter = new ItemEffectTargetAdapter(
      $database,
      $this->createMock(EffectInstanceService::class)
    );
    $result = $adapter->applyMutation(
      ['scope' => 'item', 'id' => 'item-44'],
      [
        'kind' => 'damage',
        'components' => [[
          'amount' => 7,
          'damage_type' => 'fire',
        ]],
      ],
      ['campaign_id' => 8]
    );
    $state = json_decode((string) $captured['state_data'], TRUE);
    $this->assertSame(5, $state['hit_points']['current']);
    $this->assertTrue($state['broken']);
    $this->assertFalse($state['destroyed']);
    $this->assertSame('item-44', $result['item_instance_id']);
  }

}
