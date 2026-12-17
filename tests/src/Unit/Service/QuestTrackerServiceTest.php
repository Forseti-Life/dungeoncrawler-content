<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Exception\StorylineSyncContractException;
use Drupal\dungeoncrawler_content\Service\ChatSessionManager;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\QuestInstitutionDispositionMutationService;
use Drupal\dungeoncrawler_content\Service\QuestRewardContract;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers nested objective tracking behavior.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class QuestTrackerServiceTest extends UnitTestCase {

  /**
   * Goal resolution must remain retryable when quest completion fails.
   */
  public function testGoalResolutionRollsBackWhenCompletionFails(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {quest_transition_test_state} (goal TEXT, event INTEGER)');
    $db->query("INSERT INTO {quest_transition_test_state} VALUES ('unresolved', 0)");
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $service = new class($db, $time) extends QuestTrackerService {

      public function __construct(Connection $database, TimeInterface $time) {
        $this->database = $database;
        $this->time = $time;
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return ['quest_id' => $quest_id, 'status' => 'active'];
      }

      public function loadQuestGoal(array $quest): ?array {
        return ['resolved' => NULL, 'open_resolution' => TRUE, 'revealed' => [], 'approaches' => []];
      }

      protected function saveQuestGoal(int $campaign_id, string $quest_id, array $goal): void {
        $this->database->update('quest_transition_test_state')->fields(['goal' => 'resolved'])->execute();
      }

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {
        $this->database->update('quest_transition_test_state')->fields(['event' => 1])->execute();
      }

      public function completeQuest(int $campaign_id, string $quest_id, ?int $character_id = NULL, string $outcome = 'success'): array {
        $nested = $this->database->startTransaction();
        $this->database->update('quest_transition_test_state')->fields(['event' => 2])->execute();
        unset($nested);
        throw new \RuntimeException('completion failed');
      }

    };

    try {
      $service->resolveQuestGoal(1, 'quest', 'other', 1, 'The party succeeded.');
      $this->fail('Quest completion failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('completion failed', $exception->getMessage());
    }
    $state = $db->query('SELECT goal, event FROM {quest_transition_test_state}')->fetchAssoc();
    $this->assertSame('unresolved', $state['goal']);
    $this->assertSame(0, (int) $state['event']);
  }

  /**
   * Objective progress and its goal changes roll back with failed completion.
   */
  public function testObjectiveProgressRollsBackWhenCompletionFails(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {quest_transition_test_state} (goal INTEGER, progress INTEGER, note INTEGER)');
    $db->query('INSERT INTO {quest_transition_test_state} VALUES (0, 0, 0)');
    $logger = $this->createMock(LoggerInterface::class);
    $service = new class($db, $logger) extends QuestTrackerService {

      public function __construct(Connection $database, LoggerInterface $logger) {
        $this->database = $database;
        $this->logger = $logger;
      }

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['character_id' => 1, 'current_phase' => 1, 'objective_states' => '[]'];
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return ['quest_id' => $quest_id];
      }

      public function loadQuestGoal(array $quest): ?array {
        return ['resolved' => NULL];
      }

      protected function applyObjectiveUpdate(array &$objective_states, int $current_phase, string $objective_id, int $progress): array {
        return ['updated' => TRUE, 'objective_completed' => TRUE];
      }

      protected function advanceQuestGoalFromObjectives(int $campaign_id, array $quest, array $goal, array $objective_states, int $character_id): array {
        $this->database->update('quest_transition_test_state')->fields(['goal' => 1])->execute();
        return ['resolved' => ['approach_id' => 'other'], 'approaches' => []];
      }

      protected function transferTurnInCollectiblesForCompletedObjective(int $campaign_id, array $quest, array $objective_states, string $objective_id, ?int $character_id): void {}

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}

      protected function postQuestObjectiveCompletionNarratorNote(int $campaign_id, array $quest, string $objective_id, ?int $character_id, string $next_step = ''): string {
        $this->database->update('quest_transition_test_state')->fields(['note' => 1])->execute();
        return 'completed';
      }

      protected function saveProgressRecord(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id, array $objective_states, int $current_phase): void {
        $this->database->update('quest_transition_test_state')->fields(['progress' => 1])->execute();
      }

      public function completeQuest(int $campaign_id, string $quest_id, ?int $character_id = NULL, string $outcome = 'success'): array {
        throw new \RuntimeException('completion failed');
      }

    };

    $result = $service->updateObjectiveProgress(1, 'quest', 'objective', 1, 1);
    $this->assertFalse($result['success']);
    $this->assertSame('completion failed', $result['error']);
    $state = $db->query('SELECT goal, progress, note FROM {quest_transition_test_state}')->fetchAssoc();
    $this->assertSame([0, 0, 0], array_map('intval', array_values($state)));
  }

  /**
   * A standing failure must undo completion, turn-in and reward writes.
   */
  public function testQuestCompletionRollsBackWhenStandingFails(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, status TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, completed_at INTEGER, outcome TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_rewards_claimed} (campaign_id INTEGER, quest_id TEXT, character_id INTEGER, reward_data TEXT, claimed_at INTEGER)');
    $db->query('CREATE TABLE {quest_completion_test_state} (turn_in INTEGER, xp INTEGER)');
    $db->insert('dc_campaign_characters')->fields(['id' => 1, 'campaign_id' => 1, 'state_data' => '{}'])->execute();
    $db->query("INSERT INTO {dc_campaign_quests} VALUES (1, 'quest', 'active')");
    $db->query("INSERT INTO {dc_campaign_quest_progress} VALUES (1, 1, 'quest', 1, NULL, NULL)");
    $db->query('INSERT INTO {quest_completion_test_state} VALUES (0, 0)');
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $standing = $this->createMock(QuestInstitutionDispositionMutationService::class);
    $standing->method('applyQuestCompletionStanding')->willThrowException(new \RuntimeException('missing campaign institution'));
    $service = new class($db, $time, $standing) extends QuestTrackerService {

      public function __construct(Connection $database, TimeInterface $time, QuestInstitutionDispositionMutationService $standing) {
        $this->database = $database;
        $this->time = $time;
        $this->questStanding = $standing;
      }

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['character_id' => 1, 'objective_states' => '[]'];
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return ['quest_id' => $quest_id, 'status' => 'active', 'generated_rewards' => '{"xp":10,"gold":0,"items":[]}'];
      }

      public function loadQuestGoal(array $quest): ?array {
        return NULL;
      }

      protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
        return ['row_id' => 1, 'campaign_id' => 1, 'instance_id' => 'actor'];
      }

      protected function transferQuestCompletionTurnInCollectibles(int $campaign_id, array $quest, array $objective_states, ?int $character_id): void {
        $this->database->update('quest_completion_test_state')->fields(['turn_in' => 1])->execute();
      }

      protected function applyQuestRewardsToTarget(array $reward_target, array $rewards): array {
        $this->database->update('quest_completion_test_state')->fields(['xp' => 10])->execute();
        return ['xp' => 10];
      }

    };

    try {
      $service->completeQuest(1, 'quest', 1);
      $this->fail('Quest completion must propagate the standing failure.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('missing campaign institution', $exception->getMessage());
    }
    $this->assertSame('active', $db->query('SELECT status FROM {dc_campaign_quests}')->fetchField());
    $progress = $db->query('SELECT completed_at, outcome FROM {dc_campaign_quest_progress}')->fetchAssoc();
    $this->assertNull($progress['completed_at']);
    $this->assertNull($progress['outcome']);
    $state = $db->query('SELECT turn_in, xp FROM {quest_completion_test_state}')->fetchAssoc();
    $this->assertSame(0, (int) $state['turn_in']);
    $this->assertSame(0, (int) $state['xp']);
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quest_rewards_claimed}')->fetchField());
  }

  /**
   * An achieved approach pays its own route and never union base rewards.
   */
  public function testQuestCompletionUsesAchievedApproachRewardsOnly(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, status TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, completed_at INTEGER, outcome TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_rewards_claimed} (campaign_id INTEGER, quest_id TEXT, character_id INTEGER, reward_data TEXT, claimed_at INTEGER)');
    $db->query("INSERT INTO {dc_campaign_quests} VALUES (1, 'quest', 'active')");
    $db->query("INSERT INTO {dc_campaign_quest_progress} VALUES (1, 1, 'quest', 1, NULL, NULL)");
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $logger = $this->createMock(LoggerInterface::class);
    $standing = $this->createMock(QuestInstitutionDispositionMutationService::class);
    $standing->method('applyQuestCompletionStanding')->willReturn([]);
    $service = new class($db, $time, $logger, $standing) extends QuestTrackerService {
      public array $applied_rewards = [];

      public function __construct(Connection $database, TimeInterface $time, LoggerInterface $logger, QuestInstitutionDispositionMutationService $standing) {
        $this->database = $database;
        $this->time = $time;
        $this->logger = $logger;
        $this->questStanding = $standing;
      }

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['character_id' => 1, 'objective_states' => '[]'];
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return [
          'quest_id' => $quest_id,
          'name' => 'Rock Quest',
          'status' => 'active',
          'generated_rewards' => '{"xp":999,"gold":3,"items":[{"item_id":"base-only","quantity":1}]}',
        ];
      }

      public function loadQuestGoal(array $quest): ?array {
        return [
          'goal_text' => 'Retrieve the rock.',
          'open_resolution' => FALSE,
          'resolved' => ['approach_id' => 'approach-ask'],
          'approaches' => [
            [
              'approach_id' => 'approach-ask',
              'label' => 'Ask nicely',
              'outcome_label' => 'Asked nicely',
              'visibility' => 'known',
              'rewards' => [
                'xp' => 25,
                'gold' => 5,
                'items' => [['item_id' => 'rock-a', 'quantity' => 2]],
              ],
            ],
          ],
        ];
      }

      protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
        return ['row_id' => 1, 'campaign_id' => 1, 'instance_id' => 'actor'];
      }

      protected function partyCharacterRowIds(int $campaign_id): array {
        return [];
      }

      protected function transferQuestCompletionTurnInCollectibles(int $campaign_id, array $quest, array $objective_states, ?int $character_id): void {}

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}

      protected function postQuestCompletionNarratorNote(int $campaign_id, array $quest, ?int $character_id): string {
        return '';
      }

      protected function applyQuestRewardsToTarget(array $reward_target, array $rewards): array {
        $this->applied_rewards = $rewards;
        return ['xp' => $rewards['xp'], 'gold' => $rewards['gold']];
      }

      protected function notifyStorylineManager(int $campaign_id, string $quest_id, string $event_type, ?int $character_id, array $event_data = []): void {}

    };

    $result = $service->completeQuest(1, 'quest', 1);
    $this->assertTrue($result['success']);
    $this->assertSame(25, $result['rewards']['xp']);
    $this->assertSame(5, $result['rewards']['gold']);
    $this->assertCount(1, $result['rewards']['items']);
    $this->assertSame('rock-a', $result['rewards']['items'][0]['item_id']);
    $this->assertSame(25, $service->applied_rewards['xp']);
    $this->assertSame(5, $service->applied_rewards['gold']);
    $this->assertCount(1, $service->applied_rewards['items']);
  }

  /**
   * Storyline sync failure must not leave an already-completed quest.
   */
  public function testQuestCompletionRollsBackWhenStorylineSyncFails(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, status TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, completed_at INTEGER, outcome TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_rewards_claimed} (campaign_id INTEGER, quest_id TEXT, character_id INTEGER, reward_data TEXT, claimed_at INTEGER)');
    $db->query('CREATE TABLE {quest_completion_test_state} (note INTEGER, storyline INTEGER)');
    $db->query("INSERT INTO {dc_campaign_quests} VALUES (1, 'quest', 'active')");
    $db->query("INSERT INTO {dc_campaign_quest_progress} VALUES (1, 1, 'quest', 1, NULL, NULL)");
    $db->query('INSERT INTO {quest_completion_test_state} VALUES (0, 0)');
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $standing = $this->createMock(QuestInstitutionDispositionMutationService::class);
    $standing->method('applyQuestCompletionStanding')->willReturn([]);
    $service = new class($db, $time, $standing) extends QuestTrackerService {

      public function __construct(Connection $database, TimeInterface $time, QuestInstitutionDispositionMutationService $standing) {
        $this->database = $database;
        $this->time = $time;
        $this->questStanding = $standing;
      }

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['character_id' => 1, 'objective_states' => '[]'];
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return ['quest_id' => $quest_id, 'status' => 'active', 'generated_rewards' => '{"xp":0,"gold":0,"items":[]}'];
      }

      public function loadQuestGoal(array $quest): ?array {
        return NULL;
      }

      protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
        return ['row_id' => 1, 'campaign_id' => 1, 'instance_id' => 'actor'];
      }

      protected function transferQuestCompletionTurnInCollectibles(int $campaign_id, array $quest, array $objective_states, ?int $character_id): void {}

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}

      protected function postQuestCompletionNarratorNote(int $campaign_id, array $quest, ?int $character_id): string {
        $this->database->update('quest_completion_test_state')->fields(['note' => 1])->execute();
        return 'completed';
      }

      protected function notifyStorylineManager(int $campaign_id, string $quest_id, string $event_type, ?int $character_id, array $event_data = []): void {
        $this->database->update('quest_completion_test_state')->fields(['storyline' => 1])->execute();
        throw new StorylineSyncContractException('sync failed');
      }

    };

    try {
      $service->completeQuest(1, 'quest', 1);
      $this->fail('Storyline sync failure must propagate.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertSame('sync failed', $exception->getMessage());
    }
    $this->assertSame('active', $db->query('SELECT status FROM {dc_campaign_quests}')->fetchField());
    $this->assertNull($db->query('SELECT completed_at FROM {dc_campaign_quest_progress}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quest_rewards_claimed}')->fetchField());
    $state = $db->query('SELECT note, storyline FROM {quest_completion_test_state}')->fetchAssoc();
    $this->assertSame([0, 0], array_map('intval', array_values($state)));
  }

  /**
   * A source quest has one campaign identity across storyline versions.
   */
  public function testQuestLogDeduplicatesByCampaignQuestSource(): void {
    $tracker = (new \ReflectionClass(QuestTrackerService::class))->newInstanceWithoutConstructor();
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, storyline_data TEXT)');
    foreach (['story-a', 'story-b'] as $storyline) {
      $database->insert('dc_campaign_storylines')->fields([
        'campaign_id' => 1,
        'storyline_id' => $storyline,
        'storyline_data' => json_encode(['metadata' => [
          'quest_capture_contract' => 'published-v1',
          'quest_source_captures' => [['quest_id' => 'shared', 'version' => '1.0.1']],
        ]], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    (new \ReflectionProperty(QuestTrackerService::class, 'database'))->setValue($tracker, $database);
    $rows = [];
    foreach ([
      ['a', 'story-a', '1.0.1', 'offered'],
      ['a-duplicate', 'story-a', '1.0.1', 'lead'],
      ['b', 'story-b', '1.0.1', 'offered'],
      ['c', 'story-a', '1.0.2', 'offered'],
    ] as [$id, $storyline, $version, $status]) {
      $rows[] = [
        'campaign_id' => 1,
        'quest_id' => $id,
        'source_template_id' => 'shared',
        'storyline_id' => $storyline,
        'template_version' => $version,
        'status' => $status,
      ];
    }
    $rows[] = ['campaign_id' => 1, 'quest_id' => 'legacy-a', 'source_template_id' => 'shared', 'storyline_id' => 'old-a', 'template_version' => '1', 'status' => 'offered'];
    $rows[] = ['campaign_id' => 1, 'quest_id' => 'legacy-b', 'source_template_id' => 'shared', 'storyline_id' => 'old-b', 'template_version' => '2', 'status' => 'lead'];
    $result = (new \ReflectionMethod($tracker, 'dedupeOpenQuestRowsByTemplate'))->invoke($tracker, $rows);
    $this->assertSame(['a'], array_column($result, 'quest_id'));
  }

  /**
   * Verifies nested child objectives drive parent completion and phase progress.
   */
  public function testNestedObjectivesCompleteParentWhenChildrenFinish(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function initializeStates(array $objectives): array {
        return $this->initializeObjectiveStates($objectives);
      }

      public function applyUpdate(array &$states, int $phase, string $objective_id, int $progress): array {
        return $this->applyObjectiveUpdate($states, $phase, $objective_id, $progress);
      }

      public function phaseComplete(array $states, int $phase): bool {
        return $this->isPhaseComplete($states, $phase);
      }
    };

    $states = $service->initializeStates([
      [
        'phase' => 1,
        'objectives' => [
          [
            'objective_id' => 'investigate_library',
            'type' => 'investigate',
            'description' => 'Investigate the ruined library.',
            'completed' => FALSE,
            'children' => [
              [
                'objective_id' => 'question_the_warden',
                'type' => 'investigate',
                'description' => 'Question the library warden.',
                'completed' => FALSE,
                'current' => 0,
                'target_count' => 1,
              ],
              [
                'objective_id' => 'report_to_eldric',
                'type' => 'interact',
                'description' => 'Report the findings to Eldric.',
                'completed' => FALSE,
              ],
            ],
          ],
        ],
      ],
    ]);

    $this->assertSame('all_children', $states[0]['objectives'][0]['completion_criteria']['kind']);
    $this->assertFalse($service->phaseComplete($states, 1));

    $first_update = $service->applyUpdate($states, 1, 'question_the_warden', 1);
    $this->assertTrue($first_update['updated']);
    $this->assertTrue($first_update['objective_completed']);
    $this->assertFalse($service->phaseComplete($states, 1));
    $this->assertFalse($states[0]['objectives'][0]['completed']);

    $second_update = $service->applyUpdate($states, 1, 'report_to_eldric', 1);
    $this->assertTrue($second_update['updated']);
    $this->assertTrue($second_update['objective_completed']);
    $this->assertTrue($service->phaseComplete($states, 1));
    $this->assertTrue($states[0]['objectives'][0]['completed']);
  }

  /**
   * Verifies only the current phase is revealed when quest progress starts.
   */
  public function testInitializeStatesRevealsOnlyCurrentPhaseObjectives(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function initializeStates(array $objectives): array {
        return $this->initializeObjectiveStates($objectives);
      }
    };

    $states = $service->initializeStates([
      [
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'speak_with_eldric',
          'type' => 'interact',
          'description' => 'Speak with Eldric.',
          'completed' => FALSE,
        ]],
      ],
      [
        'phase' => 2,
        'objectives' => [[
          'objective_id' => 'explore_the_archive',
          'type' => 'explore',
          'description' => 'Explore the hidden archive.',
          'completed' => FALSE,
        ]],
      ],
    ]);

    $this->assertTrue($states[0]['objectives'][0]['revealed']);
    $this->assertFalse($states[1]['objectives'][0]['revealed']);
  }

  /**
   * Verifies phase objective preparation normalizes objective shape and reveal flags.
   */
  public function testPreparePhaseObjectiveCollectionNormalizesObjectiveShape(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function preparePhase(array &$phase, bool $allow_hidden_reveal): void {
        $this->preparePhaseObjectiveCollection($phase, $allow_hidden_reveal);
      }
    };

    $invalid_phase = [
      'phase' => 2,
      'objectives' => 'not-an-array',
    ];
    $service->preparePhase($invalid_phase, TRUE);
    $this->assertSame([], $invalid_phase['objectives']);

    $hidden_phase = [
      'phase' => 2,
      'objectives' => [[
        'objective_id' => 'meet_the_contact',
        'type' => 'interact',
        'description' => 'Meet the contact in the market.',
        'hidden' => TRUE,
        'completed' => FALSE,
      ]],
    ];

    $service->preparePhase($hidden_phase, FALSE);
    $this->assertFalse($hidden_phase['objectives'][0]['revealed']);

    $service->preparePhase($hidden_phase, TRUE);
    $this->assertTrue($hidden_phase['objectives'][0]['revealed']);
  }

  /**
   * Verifies contract-critical sync fails when storyline manager is missing.
   */
  public function testNotifyStorylineManagerThrowsWhenManagerMissing(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function notifyForTest(int $campaign_id, string $quest_id, string $event_type, ?int $character_id, array $event_data = []): void {
        $this->notifyStorylineManager($campaign_id, $quest_id, $event_type, $character_id, $event_data);
      }
    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('StorylineManagerService is required for event "quest_started"');
    $service->notifyForTest(301, 'quest-alpha', 'quest_started', 99, []);
  }

  /**
   * Verifies contract-critical sync failures are surfaced instead of swallowed.
   */
  public function testNotifyStorylineManagerThrowsWhenSyncFails(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $storyline_manager = $this->createMock(StorylineManagerService::class);
    $storyline_manager->expects($this->once())
      ->method('recordQuestStateChange')
      ->willThrowException(new \RuntimeException('sync write failed'));

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $storyline_manager
    ) extends QuestTrackerService {
      public function notifyForTest(int $campaign_id, string $quest_id, string $event_type, ?int $character_id, array $event_data = []): void {
        $this->notifyStorylineManager($campaign_id, $quest_id, $event_type, $character_id, $event_data);
      }
    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Storyline synchronization failed for quest "quest-beta" on event "quest_completed": sync write failed');
    $service->notifyForTest(302, 'quest-beta', 'quest_completed', 44, []);
  }

  /**
   * Verifies contract-critical sync failures are classified for hard-fail propagation.
   */
  public function testContractCriticalSyncFailureClassification(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function isCriticalForTest(\Throwable $throwable): bool {
        return $this->isContractCriticalStorylineSyncFailure($throwable);
      }
    };

    $this->assertTrue($service->isCriticalForTest(
      new StorylineSyncContractException('Storyline synchronization failed for quest "quest-gamma" on event "quest_started": manager missing')
    ));
    $this->assertFalse($service->isCriticalForTest(
      new \RuntimeException('Failed to start quest: unrelated failure')
    ));
  }

  /**
   * Verifies prompt formatting avoids leaking raw opaque identifiers.
   */
  public function testFormatObjectiveForPromptHumanizesOpaqueTargets(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function formatObjective(array $objective): string {
        return $this->formatObjectiveForPrompt($objective);
      }
    };

    $formatted = $service->formatObjective([
      'objective_id' => 'accept_demo_briefing',
      'type' => 'interact',
      'description' => 'Hear the mission briefing and commit the party to the adventure.',
      'target' => 'tal-mission-handler',
    ]);

    $this->assertStringContainsString('Tal Mission Handler', $formatted);
    $this->assertStringNotContainsString('target: tal-mission-handler', $formatted);
  }

  /**
   * Verifies final-phase completion is recognized as terminal quest completion.
   */
  public function testFinalPhaseCompletionMarksQuestComplete(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
      NULL,
      ObjectiveTypeTestFactory::service(),
    ) extends QuestTrackerService {
      public function initializeStates(array $objectives): array {
        return $this->initializeObjectiveStates($objectives);
      }

      public function applyUpdate(array &$states, int $phase, string $objective_id, int $progress): array {
        return $this->applyObjectiveUpdate($states, $phase, $objective_id, $progress);
      }

      public function questComplete(array $states): bool {
        return $this->isQuestCompleted($states);
      }
    };

    $states = $service->initializeStates([
      [
        'phase' => 1,
        'objectives' => [
          [
            'objective_id' => 'speak_to_eldric',
            'type' => 'interact',
            'description' => 'Speak to Eldric.',
            'completed' => FALSE,
            'target' => 'tavern_keeper',
          ],
          [
            'objective_id' => 'speak_to_marta',
            'type' => 'interact',
            'description' => 'Speak to Marta.',
            'completed' => FALSE,
            'target' => 'scholar_npc',
          ],
        ],
      ],
    ]);

    $service->applyUpdate($states, 1, 'speak_to_eldric', 1);
    $this->assertFalse($service->questComplete($states));

    $result = $service->applyUpdate($states, 1, 'speak_to_marta', 1);
    $this->assertTrue($result['updated']);
    $this->assertTrue($result['objective_completed']);
    $this->assertTrue($service->questComplete($states));
  }

  /**
   * Verifies objective completion resolves a concrete next-step label.
   */
  public function testNextStepLabelUsesNextIncompleteObjective(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function initializeStates(array $objectives): array {
        return $this->initializeObjectiveStates($objectives);
      }

      public function applyUpdate(array &$states, int $phase, string $objective_id, int $progress): array {
        return $this->applyObjectiveUpdate($states, $phase, $objective_id, $progress);
      }

      public function nextStepLabel(array $states, int $phase): string {
        return $this->resolveNextObjectiveNarrationLabel($states, $phase);
      }
    };

    $states = $service->initializeStates([
      [
        'phase' => 1,
        'objectives' => [
          [
            'objective_id' => 'speak_to_eldric',
            'type' => 'interact',
            'description' => 'Speak to Eldric.',
            'completed' => FALSE,
          ],
          [
            'objective_id' => 'speak_to_marta',
            'type' => 'interact',
            'description' => 'Talk to Marta.',
            'completed' => FALSE,
          ],
        ],
      ],
    ]);

    $service->applyUpdate($states, 1, 'speak_to_eldric', 1);
    $this->assertSame('Talk to Marta.', $service->nextStepLabel($states, 1));
  }

  public function testQuestStartUsesSuppliedActorAndDistrictIds(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $service = new class($db, $this->createMock(LoggerInterface::class)) extends QuestTrackerService {
      public array $savedObjectives = [];

      public function __construct(Connection $database, LoggerInterface $logger) {
        $this->database = $database;
        $this->logger = $logger;
        $this->objectiveTypeService = ObjectiveTypeTestFactory::service();
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return [
          'quest_id' => $quest_id,
          'quest_name' => 'Quest',
          'status' => 'active',
          'generated_objectives' => json_encode([['phase' => 1, 'objectives' => [[
            'objective_id' => 'speak', 'type' => 'interact',
            'entity_ref' => 'actor-1', 'location_id' => 'district-1',
          ]]]], JSON_THROW_ON_ERROR),
        ];
      }

      protected function hasActiveProgress(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id): bool {
        return FALSE;
      }

      protected function loadProgressByScope(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id): ?array {
        return NULL;
      }

      protected function ensureProgressRecord(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id, array $objective_states, int $current_phase): void {
        $this->savedObjectives = $objective_states;
      }

      protected function materializeCollectQuestItemsForActivePhase(int $campaign_id, array $quest, int $active_phase = 1): void {}

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}
    };

    $this->assertTrue($service->startQuest(1, 'quest'));
    $this->assertSame('actor-1', $service->savedObjectives[0]['objectives'][0]['entity_ref']);
    $this->assertSame('district-1', $service->savedObjectives[0]['objectives'][0]['location_id']);
  }

  /**
   * Verifies hidden escort runtime steps reveal sequentially and sync metadata.
   */
  public function testEscortRuntimeStepsRevealSequentially(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public function initializeStates(array $objectives): array {
        return $this->initializeObjectiveStates($objectives);
      }

      public function applyUpdate(array &$states, int $phase, string $objective_id, int $progress): array {
        return $this->applyObjectiveUpdate($states, $phase, $objective_id, $progress);
      }
    };

    $states = $service->initializeStates([
      [
        'phase' => 1,
        'objectives' => [
          [
            'objective_id' => 'escort_to_safety',
            'type' => 'escort',
            'description' => 'Escort Marta to the safehouse.',
            'destination' => 'safehouse',
            'arrived' => FALSE,
            'path_encounters' => [
              [
                'encounter_id' => 'escort_to_safety_path_encounter_1',
                'resolved' => FALSE,
              ],
              [
                'encounter_id' => 'escort_to_safety_path_encounter_2',
                'resolved' => FALSE,
              ],
            ],
            'children' => [
              [
                'objective_id' => 'escort_to_safety_runtime_1',
                'type' => 'interact',
                'target' => 'escort_to_safety_path_encounter_1',
                'description' => 'Handle the first complication.',
                'encounter_id' => 'escort_to_safety_path_encounter_1',
                'completed' => FALSE,
                'hidden' => FALSE,
              ],
              [
                'objective_id' => 'escort_to_safety_runtime_2',
                'type' => 'interact',
                'target' => 'escort_to_safety_path_encounter_2',
                'description' => 'Handle the second complication.',
                'encounter_id' => 'escort_to_safety_path_encounter_2',
                'completed' => FALSE,
                'hidden' => TRUE,
              ],
              [
                'objective_id' => 'escort_to_safety_arrive',
                'type' => 'explore',
                'location' => 'safehouse',
                'description' => 'Reach the safehouse.',
                'escort_arrival' => TRUE,
                'completed' => FALSE,
                'hidden' => TRUE,
              ],
            ],
          ],
        ],
      ],
    ]);

    $escort = $states[0]['objectives'][0];
    $this->assertTrue($escort['children'][0]['revealed']);
    $this->assertFalse($escort['children'][1]['revealed']);
    $this->assertFalse($escort['children'][2]['revealed']);

    $service->applyUpdate($states, 1, 'escort_to_safety_runtime_1', 1);
    $escort = $states[0]['objectives'][0];
    $this->assertTrue($escort['path_encounters'][0]['resolved']);
    $this->assertTrue($escort['children'][1]['revealed']);
    $this->assertFalse($escort['children'][2]['revealed']);

    $service->applyUpdate($states, 1, 'escort_to_safety_runtime_2', 1);
    $escort = $states[0]['objectives'][0];
    $this->assertTrue($escort['path_encounters'][1]['resolved']);
    $this->assertTrue($escort['children'][2]['revealed']);

    $service->applyUpdate($states, 1, 'escort_to_safety_arrive', 1);
    $escort = $states[0]['objectives'][0];
    $this->assertTrue($escort['arrived']);
    $this->assertTrue($escort['completed']);
  }

  /**
   * Verifies objective completion notes write to room chat and session chat.
   */
  public function testObjectiveCompletionNarratorNoteWritesRoomAndSessionChat(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $chat_session_manager = $this->createMock(ChatSessionManager::class);
    $chat_session_manager->expects($this->once())
      ->method('ensureRoomSession')
      ->with(221, '77', 'tavern_entrance', 'Tavern Entrance')
      ->willReturn(['id' => 901]);
    $chat_session_manager->expects($this->once())
      ->method('postMessage')
      ->with(
        901,
        221,
        'Narrator',
        'narrator',
        '',
        $this->stringContains('Objective completed for The Missing Spellbooks'),
        'narrative',
        'public',
        $this->callback(function (array $metadata): bool {
          return ($metadata['event'] ?? '') === 'quest_objective_completed'
            && ($metadata['message_class'] ?? '') === 'quest_objective_completion';
        })
      )
      ->willReturn(1);
    $chat_session_manager->expects($this->never())
      ->method('ensureCampaignSessions');

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      NULL,
      NULL,
      $chat_session_manager
    ) extends QuestTrackerService {
      public array $legacyNotes = [];

      protected function resolveQuestNarrationContext(int $campaign_id, array $quest): array {
        return ['77', 'tavern_entrance', 'Tavern Entrance'];
      }

      protected function appendQuestNarratorNoteToLegacyRoomChat(
        int $campaign_id,
        string $dungeon_id,
        string $room_id,
        string $message,
        array $metadata = []
      ): bool {
        $this->legacyNotes[] = [
          'campaign_id' => $campaign_id,
          'dungeon_id' => $dungeon_id,
          'room_id' => $room_id,
          'message' => $message,
          'metadata' => $metadata,
        ];
        return TRUE;
      }

      public function emitObjectiveNarratorNote(int $campaign_id, array $quest, string $objective_id, ?int $character_id, string $next_step): void {
        $this->postQuestObjectiveCompletionNarratorNote($campaign_id, $quest, $objective_id, $character_id, $next_step);
      }
    };

    $quest = [
      'quest_id' => 'missing_spellbooks',
      'quest_name' => 'The Missing Spellbooks',
      'generated_objectives' => json_encode([
        [
          'phase' => 1,
          'objectives' => [
            [
              'objective_id' => 'collect_books',
              'description' => 'Collect all missing spellbooks',
              'completed' => TRUE,
            ],
          ],
        ],
      ]),
    ];

    $service->emitObjectiveNarratorNote(221, $quest, 'collect_books', 812, 'Return to Archivist Myra');

    $this->assertCount(1, $service->legacyNotes);
    $this->assertSame(221, $service->legacyNotes[0]['campaign_id']);
    $this->assertSame('77', $service->legacyNotes[0]['dungeon_id']);
    $this->assertSame('tavern_entrance', $service->legacyNotes[0]['room_id']);
    $this->assertStringContainsString('Objective completed for The Missing Spellbooks', $service->legacyNotes[0]['message']);
    $this->assertStringContainsString('Next step: Return to Archivist Myra.', $service->legacyNotes[0]['message']);
    $this->assertSame('quest_objective_completion', $service->legacyNotes[0]['metadata']['message_class'] ?? '');
  }

  /**
   * Verifies quest-completion notes fail fast when room context is missing.
   */
  public function testQuestCompletionNarratorNoteFailsWithoutRoomContext(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $chat_session_manager = $this->createMock(ChatSessionManager::class);
    $chat_session_manager->expects($this->never())->method('ensureCampaignSessions');
    $chat_session_manager->expects($this->never())->method('systemLogSessionKey');
    $chat_session_manager->expects($this->never())->method('loadSession');
    $chat_session_manager->expects($this->never())->method('postMessage');
    $chat_session_manager->expects($this->never())->method('ensureRoomSession');

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      NULL,
      NULL,
      $chat_session_manager
    ) extends QuestTrackerService {
      public array $legacyNotes = [];

      protected function resolveQuestNarrationContext(int $campaign_id, array $quest): array {
        return ['', '', ''];
      }

      protected function appendQuestNarratorNoteToLegacyRoomChat(
        int $campaign_id,
        string $dungeon_id,
        string $room_id,
        string $message,
        array $metadata = []
      ): bool {
        $this->legacyNotes[] = $message;
        return TRUE;
      }

      public function emitQuestCompletionNarratorNote(int $campaign_id, array $quest, ?int $character_id): void {
        $this->postQuestCompletionNarratorNote($campaign_id, $quest, $character_id);
      }
    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('requires resolved dungeon_id and room_id context');
    $service->emitQuestCompletionNarratorNote(305, [
      'quest_id' => 'hollow_promise',
      'quest_name' => 'Hollow Promise',
    ], 812);
  }

  /**
   * Verifies quest narration resolves the dungeon snapshot that contains the quest room.
   */
  public function testResolveQuestNarrationContextPrefersRoomMatchingDungeonSnapshot(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $statement = $this->createMock(\Drupal\Core\Database\StatementInterface::class);
    $statement->method('fetchAssoc')->willReturn(FALSE);

    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);

    $service = new class(
      $database,
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public array $requestedRooms = [];

      protected function loadLatestQuestNarrationDungeonRow(int $campaign_id, string $room_id = ''): ?array {
        $this->requestedRooms[] = $room_id;
        if ($room_id === 'tavern_entrance') {
          return [
            'id' => 378,
            'dungeon_id' => '23a74f50-58f8-4c34-aeb0-f885844244b7',
            'dungeon_data' => json_encode(['active_room_id' => 'tavern_entrance']),
          ];
        }

        return [
          'id' => 379,
          'dungeon_id' => 'onboarding',
          'dungeon_data' => json_encode(['active_room_id' => 'onboarding_start']),
        ];
      }

      public function resolveContextForTest(int $campaign_id, array $quest): array {
        return $this->resolveQuestNarrationContext($campaign_id, $quest);
      }
    };

    $context = $service->resolveContextForTest(266, [
      'quest_id' => 'tavern_storyline_leads',
      'location_id' => 'tavern_entrance',
    ]);

    $this->assertSame(['tavern_entrance'], $service->requestedRooms);
    $this->assertSame('23a74f50-58f8-4c34-aeb0-f885844244b7', $context[0]);
    $this->assertSame('tavern_entrance', $context[1]);
  }

  /**
   * Verifies canonical objective progress returns narrator notes for quest completion.
   */
  public function testUpdateObjectiveProgressReturnsQuestCompletionNarratorNotes(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, state_data TEXT)');

    $service = new class(
      $database,
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
      NULL,
      ObjectiveTypeTestFactory::service(),
    ) extends QuestTrackerService {
      public array $saved = [];

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id = NULL, ?int $party_id = NULL): ?array {
        return [
          'quest_id' => $quest_id,
          'character_id' => $character_id,
          'party_id' => NULL,
          'objective_states' => json_encode([
            [
              'phase' => 1,
              'objectives' => [
                [
                  'objective_id' => 'collect_codex',
                  'type' => 'collect',
                  'description' => 'Recover the Crystal-Bound Codex.',
                  'current' => 0,
                  'target_count' => 1,
                  'completed' => FALSE,
                  'completion_criteria' => [
                    'kind' => 'count',
                    'metric' => 'current',
                    'target_count' => 1,
                    'description' => 'Recover the Crystal-Bound Codex.',
                  ],
                ],
              ],
            ],
          ]),
          'current_phase' => 1,
        ];
      }

      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return [
          'quest_id' => $quest_id,
          'quest_name' => 'Gather Storyline Leads in the Tavern',
          'status' => 'active',
        ];
      }

      public function loadQuestGoal(array $quest): ?array {
        return NULL;
      }

      protected function saveProgressRecord(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id, array $objective_states, int $current_phase): void {
        $this->saved = [
          'campaign_id' => $campaign_id,
          'quest_id' => $quest_id,
          'character_id' => $character_id,
          'objective_states' => $objective_states,
          'current_phase' => $current_phase,
        ];
      }

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}

      protected function postQuestObjectiveCompletionNarratorNote(int $campaign_id, array $quest, string $objective_id, ?int $character_id, string $next_step = ''): string {
        return 'Objective completed for Gather Storyline Leads in the Tavern: Recover the Crystal-Bound Codex.';
      }

      public function completeQuest(int $campaign_id, string $quest_id, ?int $character_id = NULL, string $outcome = 'success'): array {
        return [
          'success' => TRUE,
          'quest_id' => $quest_id,
          'outcome' => $outcome,
          'rewards' => [],
          'rewards_applied' => [],
          'completed_at' => 123456,
          'narrator_notes' => [
            'Quest completed: Gather Storyline Leads in the Tavern. All goals accomplished.',
          ],
        ];
      }
    };

    $result = $service->updateObjectiveProgress(266, 'tavern_storyline_leads', 'collect_codex', 1, 984);

    $this->assertTrue($result['success']);
    $this->assertTrue($result['objective_completed']);
    $this->assertTrue($result['phase_completed']);
    $this->assertTrue($result['quest_completed']);
    $this->assertSame('completed', $result['quest_status']);
    $this->assertSame([
      'Objective completed for Gather Storyline Leads in the Tavern: Recover the Crystal-Bound Codex.',
      'Quest completed: Gather Storyline Leads in the Tavern. All goals accomplished.',
    ], $result['narrator_notes']);
  }

  /**
   * Rejects item rewards before applying experience or gold.
   */
  public function testItemRewardGuardPrecedesXpAndGold(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->once())->method('assertStorylineInventoryCompositionReady')
      ->with('901', 222)->willThrowException(new \LogicException('inventory composition unavailable'));
    $state->expects($this->never())->method('gainExperience');
    $state->expects($this->never())->method('getState');
    $state->expects($this->never())->method('setState');
    $service = new class(
      $this->createMock(Connection::class), $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
      NULL, NULL, NULL, $state,
    ) extends QuestTrackerService {
      public function applyForTest(array $rewards): array {
        return $this->applyQuestRewardsToTarget(['row_id' => 901, 'campaign_id' => 222], $rewards);
      }
    };
    $this->assertSame([], $service->applyForTest(['xp' => 0, 'gold' => 0, 'items' => []]));
    try {
      $service->applyForTest(['xp' => 120, 'gold' => 30, 'items' => [['item_id' => 'original_reward']]]);
      $this->fail('An uncomposed reward inventory must be rejected.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('inventory composition unavailable', $exception->getMessage());
    }
  }

  /**
   * Item rewards require the inventory-composition authority.
   */
  public function testItemRewardGuardRequiresCharacterStateAuthority(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = new class(
      $this->createMock(Connection::class), $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
    ) extends QuestTrackerService {
      public function applyWithoutAuthority(): array {
        $this->characterStateService = NULL;
        return $this->applyQuestRewardsToTarget(
          ['row_id' => 901, 'campaign_id' => 222],
          ['xp' => 1, 'gold' => 1, 'items' => [['item_id' => 'original_reward']]],
        );
      }
    };
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('CharacterStateService is required to validate quest item rewards');
    $service->applyWithoutAuthority();
  }

  /**
   * Verifies quest rewards persist into campaign character state and inventory.
   */
  public function testApplyQuestRewardsPersistsCampaignCharacterState(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $character_state = $this->createMock(CharacterStateService::class);
    $character_state->expects($this->once())
      ->method('gainExperience')
      ->with('901', 120, 222, 'inst-1');
    $character_state->expects($this->once())
      ->method('getState')
      ->with('901', 222, 'inst-1')
      ->willReturn([
        'basicInfo' => ['experiencePoints' => 340, 'gold' => 5],
        'inventory' => ['currency' => ['cp' => 0, 'sp' => 0, 'gp' => 5, 'pp' => 0]],
      ]);
    $character_state->expects($this->once())
      ->method('setState')
      ->with(
        '901',
        $this->callback(function (array $state): bool {
          return (int) ($state['inventory']['currency']['gp'] ?? 0) === 35
            && (int) ($state['gold'] ?? 0) === 35
            && (int) ($state['basicInfo']['gold'] ?? 0) === 35;
        }),
        NULL,
        222,
        'inst-1'
      )
      ->willReturn([]);

    $inventory_service = $this->createMock(InventoryManagementService::class);
    $inventory_service->expects($this->once())
      ->method('addItemToInventory')
      ->with(
        '901',
        'character',
        $this->callback(function (array $item): bool {
          return ($item['id'] ?? '') === 'quest_reward_bundle'
            && ($item['item_type'] ?? '') === 'treasure';
        }),
        'carried',
        2,
        222
      )
      ->willReturn(['success' => TRUE]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
      NULL,
      NULL,
      NULL,
      $character_state,
      $inventory_service
    ) extends QuestTrackerService {
      protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
        return [
          'row_id' => 901,
          'campaign_id' => $campaign_id,
          'instance_id' => 'inst-1',
        ];
      }

      public function applyRewardsForTest(int $campaign_id, ?int $character_id, array $rewards): array {
        return $this->applyQuestRewards($campaign_id, $character_id, $rewards);
      }
    };

    $applied = $service->applyRewardsForTest(222, 816, [
      'xp' => 120,
      'gold' => 30,
      'items' => [[
        'item_id' => 'quest_reward_bundle',
        'quantity' => 2,
      ]],
    ]);

    $this->assertSame(120, (int) ($applied['xp'] ?? 0));
    $this->assertSame(30, (int) ($applied['gold'] ?? 0));
    $this->assertCount(1, $applied['items'] ?? []);
    $this->assertSame('quest_reward_bundle', $applied['items'][0]['item_id'] ?? '');
    $this->assertSame(2, (int) ($applied['items'][0]['quantity'] ?? 0));
  }

  /**
   * Verifies quest reward application fails fast on non-canonical reward keys.
   */
  public function testApplyQuestRewardsRejectsNonCanonicalRewardShape(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('missing required key "xp"');

    QuestRewardContract::validate([
      'experience_points' => 50,
      'gp' => 5,
      'items' => [],
    ], 'quest_alpha');
  }

  /**
   * Ensures quest completion handoff transfer evaluates completed interact nodes.
   */
  public function testTransferQuestCompletionTurnInCollectiblesIncludesCompletedInteractObjectives(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class)
    ) extends QuestTrackerService {
      public array $transferred = [];

      protected function transferTurnInCollectiblesForCompletedObjective(
        int $campaign_id,
        array $quest,
        array $objective_states,
        string $completed_objective_id,
        ?int $character_id
      ): void {
        $this->transferred[] = $completed_objective_id;
      }

      public function transferForQuestCompletion(
        int $campaign_id,
        array $quest,
        array $objective_states,
        ?int $character_id
      ): void {
        $this->transferQuestCompletionTurnInCollectibles(
          $campaign_id,
          $quest,
          $objective_states,
          $character_id
        );
      }
    };

    $objective_states = [
      [
        'phase' => 1,
        'objectives' => [
          [
            'objective_id' => 'collect_wine',
            'type' => 'collect',
            'completed' => TRUE,
          ],
          [
            'objective_id' => 'return_wine',
            'type' => 'interact',
            'completed' => TRUE,
            'children' => [
              [
                'objective_id' => 'nested_interact',
                'type' => 'interact',
                'completed' => TRUE,
              ],
            ],
          ],
          [
            'objective_id' => 'return_books',
            'type' => 'interact',
            'completed' => FALSE,
          ],
        ],
      ],
    ];

    $service->transferForQuestCompletion(326, ['quest_id' => 'gather_wine'], $objective_states, 1583);

    sort($service->transferred);
    $this->assertSame(['nested_interact', 'return_wine'], $service->transferred);
  }

  /**
   * Ensures turn-in target resolution does not fallback to quest giver ids.
   */
  public function testResolveTurnInTargetCharacterIdDoesNotFallbackToQuestGiver(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class)
    ) extends QuestTrackerService {
      public array $lookup_calls = [];

      protected function lookupNpcCharacterRowIdByReferences(int $campaign_id, array $raw_refs, bool $exact = FALSE): ?int {
        $this->lookup_calls[] = array_values($raw_refs);
        if ($raw_refs === ['npc_missing_target']) {
          return NULL;
        }
        if ($raw_refs === ['1580']) {
          return 1580;
        }
        return NULL;
      }

      public function resolveTurnInTargetForTest(int $campaign_id, array $quest, array $objective): ?int {
        return $this->resolveTurnInTargetCharacterId($campaign_id, $quest, $objective);
      }
    };

    $resolved = $service->resolveTurnInTargetForTest(
      326,
      ['giver_npc_id' => '1580'],
      ['type' => 'interact', 'target' => 'npc_missing_target']
    );

    $this->assertNull($resolved);
    $this->assertCount(1, $service->lookup_calls);
    $this->assertSame(['npc_missing_target', 'missing_target'], $service->lookup_calls[0]);
  }

  public function testItemInteractionTargetIsNotMistakenForNpcActor(): void {
    $service = (new \ReflectionClass(QuestTrackerService::class))->newInstanceWithoutConstructor();
    $references = new \ReflectionMethod($service, 'objectiveActorReferences');
    $actor_refs = $references->invoke($service, [
      'type' => 'interact',
      'target' => 'original-wayfinding-marker',
      'item' => 'original-wayfinding-marker',
    ]);
    $this->assertSame([], $actor_refs);

    $actor_refs = $references->invoke($service, [
      'type' => 'interact',
      'target' => 'island-guide',
      'item' => 'original-wayfinding-marker',
    ]);
    $this->assertSame(['island-guide'], $actor_refs);
  }

  public function testQuestTurnInUsesMaterializedCampaignActorIdentity(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options,
    );
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, type TEXT, instance_id TEXT, character_id INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 4, 'type' => 'npc', 'instance_id' => 'npc_guide_a',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 2, 'campaign_id' => 4, 'type' => 'npc', 'instance_id' => 'guide_a',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 3, 'campaign_id' => 4, 'type' => 'npc', 'instance_id' => 'guide_b',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = new class($db, $logger_factory, $this->createMock(TimeInterface::class), $this->createMock(DungeonPayloadStatePersistenceService::class)) extends QuestTrackerService {
      public function resolveTurnIn(int $campaign_id, array $quest, array $objective): ?int {
        return $this->resolveTurnInTargetCharacterId($campaign_id, $quest, $objective);
      }
    };
    $phases = [['objectives' => [[
      'type' => 'interact',
      'target' => 'Guide display name',
      'npc_ref' => 'npc_guide_a',
      'entity_ref' => 'npc_guide_a',
      'completion_criteria' => ['target' => 'old display name'],
    ]]]];
    $this->assertSame(1, $service->resolveTurnIn(4, [], $phases[0]['objectives'][0]));
  }

  /**
   * Unbound campaigns still materialize and deduplicate quest collectibles.
   */
  public function testQuestCollectibleMaterializationInUnboundCampaign(): void {
    [$service, $db] = $this->questInventoryFixture();
    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"storyline_actor_source_hash":"unverified"}',
    ])->condition('id', 1)->execute();
    $quest = $this->collectQuestFixture();
    $service->materializeForTest(2, $quest);
    $service->materializeForTest(2, $quest);
    $rows = $db->query('SELECT campaign_id, item_id, location_ref, quantity FROM {dc_campaign_item_instances}')->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame(2, (int) $rows[0]['campaign_id']);
    $this->assertSame('room', $rows[0]['location_ref']);
    $this->assertSame(1, (int) $rows[0]['quantity']);
  }

  /**
   * Reseeding must not move or reset an already collected item.
   */
  public function testQuestCollectibleMaterializationPreservesCollectedItem(): void {
    [$service, $db] = $this->questInventoryFixture();
    $quest = $this->collectQuestFixture();
    $service->materializeForTest(1, $quest);
    $db->update('dc_campaign_item_instances')->fields([
      'location_type' => 'carried',
      'location_ref' => '1',
      'quantity' => 3,
      'state_data' => '{"condition":"used"}',
      'updated' => 200,
    ])->execute();
    $before = $db->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAssoc();
    $service->materializeForTest(1, $quest);
    $after = $db->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAssoc();
    $this->assertSame($before, $after);
  }

  /**
   * An instance collision rolls back the full collectible seed batch.
   */
  public function testQuestCollectibleMaterializationRejectsIdentityCollision(): void {
    [$service, $db] = $this->questInventoryFixture();
    $quest = $this->collectQuestFixture();
    $service->materializeForTest(1, $quest);
    $existing = $db->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAssoc();
    $collision_id = substr($existing['item_instance_id'], 0, -2) . '02';
    $db->update('dc_campaign_item_instances')->fields([
      'item_instance_id' => $collision_id,
      'item_id' => 'other',
      'location_type' => 'carried',
      'location_ref' => '1',
    ])->execute();
    $objectives = json_decode($quest['generated_objectives'], TRUE, 512, JSON_THROW_ON_ERROR);
    $objectives[0]['objectives'][0]['target_count'] = 2;
    $quest['generated_objectives'] = json_encode($objectives, JSON_THROW_ON_ERROR);
    try {
      $service->materializeForTest(1, $quest);
      $this->fail('A colliding collectible must not be overwritten.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertSame('storyline_quest_collectible_identity_conflict:' . $collision_id, $exception->getPrevious()->getMessage());
    }
    $rows = $db->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame($collision_id, $rows[0]['item_instance_id']);
    $this->assertSame('other', $rows[0]['item_id']);
  }

  /**
   * Unbound entry points retain their normal missing-quest behavior.
   */
  public function testUnboundQuestEntryPointsReachNormalMissingQuestHandling(): void {
    [$service] = $this->questInventoryFixture();
    $this->assertFalse($service->startQuest(1, 'missing'));
    $this->assertSame(
      ['success' => FALSE, 'error' => 'Quest progress not found'],
      $service->updateObjectiveProgress(1, 'missing', 'objective', 1),
    );
  }

  /**
   * Supplies a quest with a single collectible objective.
   */
  private function collectQuestFixture(): array {
    return [
      'quest_id' => 'quest',
      'quest_name' => 'Quest',
      'generated_objectives' => json_encode([
        [
          'phase' => 1,
          'objectives' => [
            [
              'objective_id' => 'collect',
              'type' => 'collect',
              'item' => 'marker',
              'location_id' => 'room',
            ],
          ],
        ],
      ]),
    ];
  }

  /**
   * Creates isolated actor and item storage.
   */
  private function questInventoryFixture(bool $mark_before_transaction = FALSE): array {
    $options = ['database' => ':memory:'];
    $db = new class(SqliteConnection::open($options), $options) extends SqliteConnection {

      /**
       * Whether to mark the actor immediately before the transaction.
       */
      public bool $markBeforeTransaction = FALSE;

      /**
       * Simulates a newly marked actor before the write transaction.
       */
      public function startTransaction($name = '') {
        if ($this->markBeforeTransaction) {
          $this->update('dc_campaign_characters')->fields([
            'state_data' => '{"storyline_actor_source_hash":"unverified"}',
          ])->condition('id', 1)->execute();
          $this->markBeforeTransaction = FALSE;
        }
        return parent::startTransaction($name);
      }

    };
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, uuid TEXT, instance_id TEXT, source_character_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER, UNIQUE (campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE (campaign_id, item_instance_id))');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'uuid' => '11111111-1111-1111-1111-111111111111',
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => '{}',
    ])->execute();
    $db->markBeforeTransaction = $mark_before_transaction;
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $service = new class($db, $time, $this->createMock(LoggerInterface::class)) extends QuestTrackerService {

      /**
       * Active quest returned by the fixture, if configured.
       */
      public ?array $activeQuest = NULL;

      /**
       * Creates a tracker backed by the isolated database.
       */
      public function __construct(Connection $database, TimeInterface $time, LoggerInterface $logger) {
        $this->database = $database;
        $this->time = $time;
        $this->logger = $logger;
      }

      /**
       * Exposes collectible materialization for the test.
       */
      public function materializeForTest(int $campaign_id, array $quest): void {
        $this->materializeCollectQuestItemsForActivePhase($campaign_id, $quest);
      }

      /**
       * Exposes collectible turn-in for the test.
       */
      public function transferForTest(int $campaign_id): void {
        $this->transferQuestCollectibleInventoryByObjective($campaign_id, '1', '2', 'quest', 'quest', 'collect', 'item', 1);
      }

      /**
       * {@inheritdoc}
       */
      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return $this->activeQuest;
      }

      /**
       * {@inheritdoc}
       */
      protected function hasActiveProgress(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id): bool {
        return $this->activeQuest !== NULL;
      }

      /**
       * {@inheritdoc}
       */
      protected function loadProgressByScope(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id): ?array {
        return $this->activeQuest === NULL ? NULL : ['current_phase' => 1];
      }

      /**
       * {@inheritdoc}
       */
      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return NULL;
      }

    };
    return [$service, $db];
  }

}
