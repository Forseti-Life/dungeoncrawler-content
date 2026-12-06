<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers storyline quest lifecycle re-offer suppression.
 *
 * @group dungeoncrawler_content
 * @group quest
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService
 */
final class StorylineQuestLifecycleServiceTest extends UnitTestCase {

  /**
   * Legacy reuse must not reassign or suppress a published quest instance.
   */
  public function testLegacyReuseDoesNotClaimPublishedStorylineQuests(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, source_template_id TEXT, template_version TEXT, quest_id TEXT, storyline_id TEXT, storyline_chapter_id TEXT, storyline_scene_id TEXT, status TEXT, quest_data TEXT, created_at INTEGER, revision INTEGER NOT NULL DEFAULT 1)');
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, storyline_data TEXT)');
    $data = json_encode(['metadata' => [
      'quest_capture_contract' => 'published-v1',
      'quest_source_captures' => [
        ['quest_id' => 'quest', 'version' => '1.0.1'],
      ],
    ]], JSON_THROW_ON_ERROR);
    foreach ([['published-done', 'completed'], ['published-open', 'lead']] as [$storyline_id, $status]) {
      $database->insert('dc_campaign_storylines')->fields([
        'campaign_id' => 1,
        'storyline_id' => $storyline_id,
        'storyline_data' => $data,
      ])->execute();
      $database->insert('dc_campaign_quests')->fields([
        'campaign_id' => 1,
        'source_template_id' => 'quest',
        'template_version' => '1.0.1',
        'quest_id' => $storyline_id . '-quest',
        'storyline_id' => $storyline_id,
        'status' => $status,
        'quest_data' => '{}',
        'created_at' => 1,
      ])->execute();
    }
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new class($database, $lock, $this->createMock(QuestTrackerService::class), $logger_factory) extends StorylineQuestLifecycleService {

      /**
       * Spatial materialization is outside this lifecycle test.
       */
      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {
      }

    };

    $this->assertFalse($service->hasCompletedQuestForTemplate(1, 'quest'));
    $this->assertNull($service->loadQuestByTemplate(1, 'quest'));
    $this->assertFalse($service->promoteLeadRowsAndDetectTemplatePresence(1, 'quest'));
    $this->assertTrue($service->ensureOfferedQuestFromTemplate(1, 'quest', static fn(): array => [
      'campaign_id' => 1,
      'source_template_id' => 'quest',
      'template_version' => '1.0.1',
      'quest_id' => 'legacy-quest',
      'storyline_id' => 'legacy',
      'status' => 'offered',
      'quest_data' => '{}',
      'created_at' => 2,
    ]));
    $this->assertSame('legacy-quest', $service->loadQuestByTemplate(1, 'quest')['quest_id']);
    $service->attachStorylineReferenceToQuestRow(1, 'legacy-quest', 'another-legacy');
    $this->assertSame('another-legacy', $service->loadQuestById(1, 'legacy-quest')['storyline_id']);
    $this->assertSame('lead', $service->loadQuestById(1, 'published-open-quest')['status']);
    $this->assertTrue($service->hasCompletedQuestForTemplate(1, 'quest', '1.0.1', 'published-done'));
    $this->assertTrue($service->ensureOfferedQuestFromTemplate(1, 'quest', static fn(): array => [
      'campaign_id' => 1,
      'source_template_id' => 'quest',
      'template_version' => '1.0.1',
      'quest_id' => 'new-storyline-quest',
      'status' => 'offered',
      'quest_data' => '{}',
      'created_at' => 3,
    ], NULL, NULL, '1.0.1', 'new-storyline'));
    $this->assertSame('new-storyline-quest', $service->loadQuestByTemplate(1, 'quest', '1.0.1', 'new-storyline')['quest_id']);
    $this->assertSame('lead', $service->loadQuestById(1, 'published-open-quest')['status']);
    $this->assertFalse($service->ensureOfferedQuestFromTemplate(1, 'quest', static function (): array {
      throw new \LogicException('The storyline quest should be reused.');
    }, NULL, NULL, '1.0.1', 'new-storyline'));
    try {
      $service->attachStorylineReferenceToQuestRow(1, 'published-open-quest', 'legacy');
      $this->fail('A published storyline quest must not be reassigned.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_owned_by_another_storyline:published-open-quest', $exception->getMessage());
    }
    $this->assertSame('published-open', $service->loadQuestById(1, 'published-open-quest')['storyline_id']);
  }

  public function testQuestLifecycleDistinguishesPublishedVersions(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, source_template_id TEXT, template_version TEXT, quest_id TEXT, status TEXT, quest_data TEXT, created_at INTEGER, revision INTEGER NOT NULL DEFAULT 1)');
    foreach ([['1.0.1', 'done', 'completed'], ['1.0.2', 'open', 'offered']] as [$version, $id, $status]) {
      $database->insert('dc_campaign_quests')->fields([
        'campaign_id' => 1, 'source_template_id' => 'quest', 'template_version' => $version,
        'quest_id' => $id, 'status' => $status, 'quest_data' => '{}', 'created_at' => 1,
      ])->execute();
    }
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new class($database, $lock, $this->createMock(QuestTrackerService::class), $logger_factory) extends StorylineQuestLifecycleService {
      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {}
    };
    $this->assertFalse($service->ensureOfferedQuestFromTemplate(1, 'quest', static function (): array {
      throw new \LogicException('Existing exact version should be reused.');
    }, NULL, NULL, '1.0.2'));
    $this->assertTrue($service->ensureOfferedQuestFromTemplate(1, 'quest', static fn(): array => [
      'campaign_id' => 1, 'source_template_id' => 'quest', 'template_version' => '1.0.3',
      'quest_id' => 'new', 'status' => 'offered', 'quest_data' => '{}', 'created_at' => 2,
    ], NULL, NULL, '1.0.3'));
    $this->assertSame('open', $service->loadQuestByTemplate(1, 'quest', '1.0.2')['quest_id']);
    $this->assertSame('new', $service->loadQuestByTemplate(1, 'quest', '1.0.3')['quest_id']);
    $this->assertTrue($service->hasCompletedQuestForTemplate(1, 'quest', '1.0.1'));
    $this->assertFalse($service->hasCompletedQuestForTemplate(1, 'quest', '1.0.2'));
    $service->promoteLeadRowsAndDetectTemplatePresence(1, 'quest');
    $this->assertSame('offered', $database->query("SELECT status FROM {dc_campaign_quests} WHERE quest_id = 'open'")->fetchField());
    $this->assertSame('offered', $database->query("SELECT status FROM {dc_campaign_quests} WHERE quest_id = 'new'")->fetchField());
    try {
      $service->ensureOfferedQuestFromTemplate(1, 'quest', static fn(): array => [
        'template_version' => '1.0.3', 'quest_id' => 'wrong',
      ], NULL, NULL, '1.0.4');
      $this->fail('The generated version must match the requested version.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_version_mismatch:quest', $exception->getMessage());
    }
    $this->assertSame(3, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_quests}')->fetchField());
  }

  public function testPromotionKeepsDifferentVersionsIndependent(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY, campaign_id INTEGER, source_template_id TEXT, template_version TEXT, quest_id TEXT, status TEXT, quest_data TEXT, created_at INTEGER, revision INTEGER NOT NULL DEFAULT 1)');
    foreach ([['a', '1.0.1'], ['b', '1.0.2']] as $id => [$quest, $version]) {
      $database->insert('dc_campaign_quests')->fields([
        'id' => $id + 1, 'campaign_id' => 1, 'source_template_id' => 'quest',
        'template_version' => $version, 'quest_id' => $quest, 'status' => 'lead',
        'quest_data' => '{}', 'created_at' => 1,
      ])->execute();
    }
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $service = new StorylineQuestLifecycleService($database, $this->createMock(LockBackendInterface::class), $this->createMock(QuestTrackerService::class), $logger_factory);
    $this->assertTrue($service->promoteLeadRowsAndDetectTemplatePresence(1, 'quest'));
    $this->assertSame(['offered', 'offered'], $database->query('SELECT status FROM {dc_campaign_quests} ORDER BY id')->fetchCol());
    $this->assertSame([2, 2], array_map('intval', $database->query('SELECT revision FROM {dc_campaign_quests} ORDER BY id')->fetchCol()));
  }

  /**
   * Completed templates suppress re-offer materialization.
   *
   * @covers ::ensureOfferedQuestFromTemplate
   */
  public function testEnsureOfferedQuestFromTemplateSkipsCompletedTemplateReoffer(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())
      ->method('acquire')
      ->with('dungeoncrawler_content:quest_template:417:gather_wine', 10.0)
      ->willReturn(TRUE);
    $lock->expects($this->once())
      ->method('release')
      ->with('dungeoncrawler_content:quest_template:417:gather_wine');

    $service = new class(
      $this->createMock(Connection::class),
      $lock,
      $this->createMock(QuestTrackerService::class),
      $logger_factory
    ) extends StorylineQuestLifecycleService {
      public function __construct(
        Connection $database,
        LockBackendInterface $lock,
        QuestTrackerService $quest_tracker,
        LoggerChannelFactoryInterface $logger_factory
      ) {
        parent::__construct($database, $lock, $quest_tracker, $logger_factory);
      }

      public function setCompleted(bool $completed): void {
        $this->completed = $completed;
      }

      protected bool $completed = TRUE;

      public function hasCompletedQuestForTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return $this->completed;
      }

      public function promoteLeadRowsAndDetectTemplatePresence(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return FALSE;
      }

      public function startOfferedQuest(int $campaign_id, string $quest_id, ?int $character_id = NULL, ?int $party_id = NULL): bool {
        throw new \RuntimeException('startOfferedQuest should not be called when reoffer is suppressed.');
      }
    };

    $quest_data_factory = function (): array {
      throw new \RuntimeException('Quest data factory should not be invoked when reoffer is suppressed.');
    };

    $result = $service->ensureOfferedQuestFromTemplate(417, 'gather_wine', $quest_data_factory, 2023);

    $this->assertFalse($result);
  }

  /**
   * Completed quest rows are detected directly from campaign quest storage.
   *
   * @covers ::hasCompletedQuestForTemplate
   */
  public function testHasCompletedQuestForTemplateDetectsCompletedRows(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY, campaign_id INTEGER, source_template_id TEXT, quest_id TEXT, status TEXT, quest_data TEXT)');
    $database->insert('dc_campaign_quests')->fields([
      'id' => 1,
      'campaign_id' => 417,
      'source_template_id' => 'gather_wine',
      'quest_id' => 'gather_wine_417_done',
      'status' => 'completed',
      'quest_data' => '{}',
    ])->execute();

    $service = new StorylineQuestLifecycleService(
      $database,
      $this->createMock(LockBackendInterface::class),
      $this->createMock(QuestTrackerService::class),
      $logger_factory
    );

    $this->assertTrue($service->hasCompletedQuestForTemplate(417, 'gather_wine'));
  }

  /**
   * Offered rows remain non-started when no character/party scope is provided.
   *
   * @covers ::ensureOfferedQuestFromTemplate
   */
  public function testEnsureOfferedQuestFromTemplateDoesNotAutoStartWithoutScope(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())
      ->method('acquire')
      ->with('dungeoncrawler_content:quest_template:447:tal-intro')
      ->willReturn(TRUE);
    $lock->expects($this->once())
      ->method('release')
      ->with('dungeoncrawler_content:quest_template:447:tal-intro');

    $insert_query = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['fields', 'execute'])
      ->getMock();
    $insert_query->expects($this->once())
      ->method('fields')
      ->with($this->callback(static function (array $fields): bool {
        return (string) ($fields['quest_id'] ?? '') === 'tal_intro_447'
          && (string) ($fields['source_template_id'] ?? '') === 'tal-intro'
          && (string) ($fields['status'] ?? '') === 'offered';
      }))
      ->willReturnSelf();
    $insert_query->expects($this->once())
      ->method('execute')
      ->willReturn(1);

    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('insert')
      ->with('dc_campaign_quests')
      ->willReturn($insert_query);

    $service = new class(
      $database,
      $lock,
      $this->createMock(QuestTrackerService::class),
      $logger_factory
    ) extends StorylineQuestLifecycleService {
      public function hasCompletedQuestForTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return FALSE;
      }

      public function promoteLeadRowsAndDetectTemplatePresence(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return FALSE;
      }

      public function loadQuestByTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): ?array {
        return NULL;
      }

      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {}

      public function startOfferedQuest(int $campaign_id, string $quest_id, ?int $character_id = NULL, ?int $party_id = NULL): bool {
        throw new \RuntimeException('startOfferedQuest should not be called when no scope is provided.');
      }
    };

    $result = $service->ensureOfferedQuestFromTemplate(
      447,
      'tal-intro',
      static function (): array {
        return [
          'campaign_id' => 447,
          'quest_id' => 'tal_intro_447',
          'quest_name' => 'Torment and Legacy Introduction',
          'status' => 'offered',
          'source_template_id' => 'tal-intro',
          'generated_objectives' => '[]',
        ];
      }
    );

    $this->assertTrue($result);
  }

  /**
   * Existing quest-log rows suppress duplicate inserts even if upstream presence detection misses.
   *
   * @covers ::ensureOfferedQuestFromTemplate
   */
  public function testEnsureOfferedQuestFromTemplateSkipsDuplicateQuestLogInsert(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())
      ->method('acquire')
      ->with('dungeoncrawler_content:quest_template:541:recover_blackmail_ledger', 10.0)
      ->willReturn(TRUE);
    $lock->expects($this->once())
      ->method('release')
      ->with('dungeoncrawler_content:quest_template:541:recover_blackmail_ledger');

    $database = $this->createMock(Connection::class);
    $database->expects($this->never())
      ->method('insert');

    $service = new class(
      $database,
      $lock,
      $this->createMock(QuestTrackerService::class),
      $logger_factory
    ) extends StorylineQuestLifecycleService {
      public function hasCompletedQuestForTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return FALSE;
      }

      public function promoteLeadRowsAndDetectTemplatePresence(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return FALSE;
      }

      protected function hasQuestLogEntryForTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
        return TRUE;
      }

      public function loadQuestByTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): ?array {
        return NULL;
      }
    };

    $result = $service->ensureOfferedQuestFromTemplate(
      541,
      'recover_blackmail_ledger',
      static function (): array {
        return [
          'campaign_id' => 541,
          'quest_id' => 'recover_blackmail_ledger_541_dup',
          'quest_name' => 'Recover Blackmail Ledger',
          'status' => 'offered',
          'source_template_id' => 'recover_blackmail_ledger',
          'generated_objectives' => '[]',
        ];
      }
    );

    $this->assertFalse($result);
  }

}
