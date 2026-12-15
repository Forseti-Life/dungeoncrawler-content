<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_repository
 */
class CharacterRepositoryTest extends UnitTestCase {

  public function testRepositoryOwnsCharacterReadAndProjectionOperations(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uid INTEGER, campaign_id INTEGER, type TEXT, role TEXT, status INTEGER, lifecycle_state TEXT, changed INTEGER, name TEXT, uuid TEXT, character_data TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, experience_points INTEGER, instance_id TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'uid' => 7,
      'campaign_id' => 4,
      'type' => 'pc',
      'role' => 'player',
      'status' => 1,
      'lifecycle_state' => 'campaign_runtime',
      'changed' => 1,
      'name' => 'Scout',
      'uuid' => 'repo-uuid',
      'character_data' => '{"basicInfo":{"level":1},"abilities":{"wis":14},"skills":{"survival":"trained"}}',
      'hp_current' => 8,
      'hp_max' => 10,
      'armor_class' => 16,
      'experience_points' => 3,
      'instance_id' => 'actor-1',
    ])->execute();

    $user = $this->createMock(AccountProxyInterface::class);
    $user->method('id')->willReturn(7);
    $repository = new CharacterRepository($database, $user);

    $record = $repository->loadCharacter(1);
    $this->assertNotFalse($record);
    $this->assertTrue($repository->isOwner($record));
    $this->assertCount(1, $repository->getUserCharacters(7, 4));
    $this->assertSame('Scout', $repository->loadByUuid('repo-uuid')->name);
    $this->assertSame(
      8,
      $repository->resolveHotColumnsForRecord($record, [])['hp_current']
    );
  }

}
