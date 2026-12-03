<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

class StorylineQuestLinkContinuityTest extends UnitTestCase {

  public function testAttachmentRetainsExistingQuestLinksAndAddsMissingLinks(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, storyline_id TEXT, storyline_chapter_id TEXT, storyline_scene_id TEXT, status TEXT)');
    $db->query("INSERT INTO {dc_campaign_quests} VALUES (1, 'old', 'old-story', 'old-chapter', 'old-scene', 'completed'), (1, 'new', NULL, NULL, NULL, 'active')");
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new StorylineQuestLifecycleService($db, $this->createMock(LockBackendInterface::class), $this->createMock(QuestTrackerService::class), $logger);

    $service->attachStorylineReferenceToQuestRow(1, 'old', 'new-story', 'new-chapter', 'new-scene', TRUE);
    $service->attachStorylineReferenceToQuestRow(1, 'new', 'new-story', 'new-chapter', 'new-scene', TRUE);
    $rows = $db->select('dc_campaign_quests', 'q')->fields('q')->orderBy('quest_id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame('new-story', $rows[0]['storyline_id']);
    $this->assertSame('active', $rows[0]['status']);
    $this->assertSame('old-story', $rows[1]['storyline_id']);
    $this->assertSame('old-chapter', $rows[1]['storyline_chapter_id']);
    $this->assertSame('old-scene', $rows[1]['storyline_scene_id']);
    $this->assertSame('completed', $rows[1]['status']);
  }

}
