<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignQuestStorage;
use Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests quest instance and scoped progress revisions.
 *
 * @group dungeoncrawler_content
 */
final class CampaignQuestStorageTest extends UnitTestCase {

  /**
   * Existing quests retain their data when revision storage is installed.
   */
  public function testRevisionUpdatePreservesExistingQuest(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, template_version TEXT, status TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'campaign_id' => 1,
      'quest_id' => 'quest',
      'template_version' => '1.0.2',
      'status' => 'active',
    ])->execute();
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $db);
    \Drupal::setContainer($container);
    try {
      dungeoncrawler_content_update_10260();
      $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
      $this->assertSame(1, (int) $row['revision']);
      $this->assertSame('1.0.2', $row['template_version']);
      $this->assertSame('active', $row['status']);
      $db->update('dc_campaign_quests')->fields(['revision' => 3])->execute();
      dungeoncrawler_content_update_10260();
      $this->assertSame(3, (int) $db->query('SELECT revision FROM {dc_campaign_quests}')->fetchField());
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  /**
   * Older installations gain the generated objective field without data loss.
   */
  public function testObjectiveStatesUpdatePreservesExistingQuests(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (quest_id TEXT, generated_objectives TEXT)');
    $db->insert('dc_campaign_quests')->fields([
      'quest_id' => 'quest',
      'generated_objectives' => '[1]',
    ])->execute();
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $db);
    \Drupal::setContainer($container);
    try {
      dungeoncrawler_content_update_10261();
      $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
      $this->assertNull($row['objective_states']);
      $this->assertSame('[1]', $row['generated_objectives']);
      $db->update('dc_campaign_quests')->fields(['objective_states' => '[2]'])->execute();
      dungeoncrawler_content_update_10261();
      $this->assertSame('[2]', $db->query('SELECT objective_states FROM {dc_campaign_quests}')->fetchField());
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  /**
   * Quest and progress state changes share one revision, separate from source.
   */
  public function testQuestAndProgressAdvanceInstanceRevision(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, template_version TEXT, status TEXT, revision INTEGER, PRIMARY KEY (campaign_id, quest_id))');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, party_id INTEGER, objective_states TEXT, last_updated INTEGER)');
    $storage = new CampaignQuestStorage($db);
    foreach ([1, 2] as $campaign) {
      $storage->insertQuest([
        'campaign_id' => $campaign,
        'quest_id' => 'quest',
        'template_version' => '1.0.2',
        'status' => 'offered',
      ]);
    }
    $storage->insertProgress([
      'campaign_id' => 1,
      'quest_id' => 'quest',
      'character_id' => 7,
      'objective_states' => '[]',
      'last_updated' => 1,
    ]);
    $conditions = [['character_id', 7], ['party_id', NULL, 'IS NULL']];
    $this->assertSame(0, $storage->updateProgress(1, 'quest', ['objective_states' => '[]', 'last_updated' => 2], $conditions));
    $this->assertSame(2, (int) $db->query('SELECT last_updated FROM {dc_campaign_quest_progress}')->fetchField());
    $this->assertSame(1, $storage->updateProgress(1, 'quest', ['objective_states' => '[1]', 'last_updated' => 3], $conditions));
    $this->assertFalse($storage->updateQuest(1, 'quest', ['status' => 'completed'], [['status', ['active'], 'IN']]));
    $this->assertTrue($storage->updateQuest(1, 'quest', ['status' => 'active']));
    $this->assertFalse($storage->updateQuest(1, 'quest', ['status' => 'active']));
    $first = $db->select('dc_campaign_quests', 'q')->fields('q')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $second = $db->select('dc_campaign_quests', 'q')->fields('q')->condition('campaign_id', 2)->execute()->fetchAssoc();
    $this->assertSame(4, (int) $first['revision']);
    $this->assertSame('1.0.2', $first['template_version']);
    $this->assertSame(1, (int) $second['revision']);
    $this->assertSame('offered', $second['status']);
    $this->expectException(\OutOfBoundsException::class);
    $storage->insertProgress(['campaign_id' => 3, 'quest_id' => 'missing']);
  }

  /**
   * Same-second scoped changes remain distinct and outer rollback is honored.
   */
  public function testScopedChangesAndOuterRollback(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, template_version TEXT, status TEXT, revision INTEGER, PRIMARY KEY (campaign_id, quest_id))');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, party_id INTEGER, objective_states TEXT, last_updated INTEGER)');
    $storage = new CampaignQuestStorage($db);
    $storage->insertQuest([
      'campaign_id' => 1,
      'quest_id' => 'quest',
      'template_version' => '1.0.2',
      'status' => 'active',
    ]);
    foreach ([7, 8] as $character) {
      $storage->insertProgress([
        'campaign_id' => 1,
        'quest_id' => 'quest',
        'character_id' => $character,
        'objective_states' => '[]',
        'last_updated' => 10,
      ]);
    }
    $storage->updateProgress(1, 'quest', ['objective_states' => '[1]', 'last_updated' => 10], [['character_id', 7]]);
    $storage->updateProgress(1, 'quest', ['objective_states' => '[2]', 'last_updated' => 10], [['character_id', 7]]);
    $this->assertSame(5, (int) $db->query('SELECT revision FROM {dc_campaign_quests}')->fetchField());
    $this->assertSame(['[2]', '[]'], $db->query('SELECT objective_states FROM {dc_campaign_quest_progress} ORDER BY id')->fetchCol());

    $transaction = $db->startTransaction();
    $storage->updateProgress(1, 'quest', ['objective_states' => '[3]']);
    $storage->updateQuest(1, 'quest', ['status' => 'completed']);
    $transaction->rollBack();
    $this->assertSame(5, (int) $db->query('SELECT revision FROM {dc_campaign_quests}')->fetchField());
    $this->assertSame('active', $db->query('SELECT status FROM {dc_campaign_quests}')->fetchField());
    $this->assertSame(['[2]', '[]'], $db->query('SELECT objective_states FROM {dc_campaign_quest_progress} ORDER BY id')->fetchCol());
  }

  /**
   * Tracker and exploration writes share the revision and scope contract.
   */
  public function testTrackerAndExplorationProgressWrites(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, status TEXT, revision INTEGER, PRIMARY KEY (campaign_id, quest_id))');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, party_id INTEGER, objective_states TEXT, current_phase INTEGER, started_at INTEGER, last_updated INTEGER)');
    (new CampaignQuestStorage($db))->insertQuest(['campaign_id' => 1, 'quest_id' => 'quest', 'status' => 'active']);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(10);
    $tracker = new class($db, $time) extends QuestTrackerService {

      public function __construct($database, $time) {
        $this->database = $database;
        $this->time = $time;
      }

      /**
       * Exposes scoped tracker persistence.
       */
      public function saveForTest(array $states): void {
        $this->saveProgressRecord(1, 'quest', 7, NULL, $states, 1);
      }

    };
    $exploration = new class($db) extends ExplorationPhaseHandler {

      public function __construct($database) {
        $this->database = $database;
      }

      /**
       * Exposes collectible progress persistence.
       */
      public function syncForTest(array $target, int $current): void {
        $this->syncSearchCollectibleProgress(1, 7, $target, $current);
      }

    };
    $states = [['phase' => 1, 'objectives' => [['objective_id' => 'collect', 'completed' => FALSE]]]];
    $target = [
      'quest' => ['status' => 'active'],
      'quest_id' => 'quest',
      'objective_id' => 'collect',
      'objective_states' => $states,
      'target' => 2,
      'current_phase' => 1,
      'progress_exists' => FALSE,
    ];
    $exploration->syncForTest($target, 1);
    $this->assertSame(2, (int) $db->query('SELECT revision FROM {dc_campaign_quests}')->fetchField());
    $saved = json_decode($db->query('SELECT objective_states FROM {dc_campaign_quest_progress}')->fetchField(), TRUE);
    $this->assertSame(1, $saved[0]['objectives'][0]['current']);
    $tracker->saveForTest($saved);
    $this->assertSame(2, (int) $db->query('SELECT revision FROM {dc_campaign_quests}')->fetchField());
    $target['progress_exists'] = TRUE;
    $target['objective_states'] = $saved;
    $exploration->syncForTest($target, 2);
    $this->assertSame(3, (int) $db->query('SELECT revision FROM {dc_campaign_quests}')->fetchField());
    $saved = json_decode($db->query('SELECT objective_states FROM {dc_campaign_quest_progress}')->fetchField(), TRUE);
    $this->assertTrue($saved[0]['objectives'][0]['completed']);
  }

}
