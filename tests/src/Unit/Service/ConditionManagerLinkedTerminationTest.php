<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group condition
 */
class ConditionManagerLinkedTerminationTest extends UnitTestCase {

  public function testRecoveringLinkConditionEndsLinkedPersistentDamage(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query(
      'CREATE TABLE {combat_encounters} '
      . '(id INTEGER PRIMARY KEY, current_round INTEGER)'
    );
    $database->query(
      'CREATE TABLE {combat_conditions} ('
      . 'id INTEGER PRIMARY KEY, participant_id INTEGER, encounter_id INTEGER, '
      . 'condition_type TEXT, value INTEGER, duration_type TEXT, '
      . 'duration_remaining INTEGER, source TEXT, applied_at_round INTEGER, '
      . 'removed_at_round INTEGER, created INTEGER, updated INTEGER)'
    );
    $database->insert('combat_encounters')->fields([
      'id' => 9,
      'current_round' => 1,
    ])->execute();
    $manager = new ConditionManager($database);

    $manager->applyCondition(
      2,
      'sickened',
      1,
      ['type' => 'fixed_seconds', 'remaining' => 60],
      [
        'condition_link_group' => 'spell-phantom-pain',
        'ends_linked_conditions' => ['persistent_damage_mental'],
      ],
      9
    );
    $manager->applyCondition(
      2,
      'persistent_damage_mental',
      2,
      ['type' => 'fixed_seconds', 'remaining' => 60],
      [
        'condition_link_group' => 'spell-phantom-pain',
      ],
      9
    );

    $manager->decrementCondition(2, 'sickened', 9);

    $this->assertSame([], $manager->getActiveConditions(2, 9));
  }

}
