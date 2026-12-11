<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Controller\QuestTrackerController;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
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

}
