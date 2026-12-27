<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Controller\QuestTrackerController;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers authored storyline quest availability in the player journal.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class StorylineQuestJournalStatusTest extends UnitTestCase {

  public function testPublishedAvailableQuestBecomesAnOfferedJournalRow(): void {
    $manager = (new \ReflectionClass(StorylineManagerService::class))
      ->newInstanceWithoutConstructor();
    $resolve_status = new \ReflectionMethod(
      $manager,
      'resolvePublishedStorylineQuestInitialStatus',
    );
    $resolve_status->setAccessible(TRUE);

    $status = $resolve_status->invoke($manager, [
      'questline' => [
        'quest_nodes' => [[
          'quest_id' => 'entry-quest',
          'status' => 'available',
        ]],
      ],
    ], 'entry-quest');

    self::assertSame('available', $status);

    $controller = (new \ReflectionClass(QuestTrackerController::class))
      ->newInstanceWithoutConstructor();
    $partition = new \ReflectionMethod(
      $controller,
      'partitionQuestRowsForSummary',
    );
    $partition->setAccessible(TRUE);
    $summary = $partition->invoke($controller, [[
      'quest_id' => 'entry',
      'source_template_id' => 'entry-quest',
      'status' => 'available',
    ]]);

    self::assertSame('entry', $summary['offers'][0]['quest_id']);
    self::assertSame([], $summary['active']);
  }

  public function testPublishedOfferedQuestKeepsOfferedInitialStatus(): void {
    $manager = (new \ReflectionClass(StorylineManagerService::class))
      ->newInstanceWithoutConstructor();
    $resolve_status = new \ReflectionMethod(
      $manager,
      'resolvePublishedStorylineQuestInitialStatus',
    );
    $resolve_status->setAccessible(TRUE);

    self::assertSame(
      'offered',
      $resolve_status->invoke($manager, [
        'questline' => [
          'quest_nodes' => [[
            'quest_id' => 'r7-evidence-sluice-warnings-r7-briefing-48631ec7',
            'status' => 'offered',
          ]],
        ],
      ], 'r7-evidence-sluice-warnings-r7-briefing-48631ec7'),
    );
  }

  public function testUnlistedPublishedQuestRemainsLocked(): void {
    $manager = (new \ReflectionClass(StorylineManagerService::class))
      ->newInstanceWithoutConstructor();
    $resolve_status = new \ReflectionMethod(
      $manager,
      'resolvePublishedStorylineQuestInitialStatus',
    );
    $resolve_status->setAccessible(TRUE);

    self::assertSame(
      'locked',
      $resolve_status->invoke($manager, ['questline' => ['quest_nodes' => []]], 'later-quest'),
    );
  }

  public function testBootstrapIncludesAvailableQuestsAsOffers(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options,
    );
    $database->query('CREATE TABLE {dc_campaign_quests} (quest_id TEXT, campaign_id INTEGER, location_id TEXT, status TEXT)');
    foreach (['available', 'offered', 'lead', 'locked'] as $status) {
      $database->insert('dc_campaign_quests')->fields([
        'quest_id' => $status,
        'campaign_id' => 7,
        'location_id' => 'room-1',
        'status' => $status,
      ])->execute();
    }
    $tracker = (new \ReflectionClass(QuestTrackerService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty(QuestTrackerService::class, 'database'))
      ->setValue($tracker, $database);

    self::assertCount(
      3,
      $tracker->getAvailableQuests(7, 'room-1', 8),
    );
    self::assertEqualsCanonicalizing(
      ['available', 'offered'],
      array_column($tracker->getOfferQuests(7, 'room-1', 8), 'quest_id'),
    );
  }

}
