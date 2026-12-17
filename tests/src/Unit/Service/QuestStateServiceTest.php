<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Exception\LegacyCampaignArchivedException;
use Drupal\dungeoncrawler_content\Exception\StorylineSyncContractException;
use Drupal\dungeoncrawler_content\Service\CampaignLifecycleService;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\dungeoncrawler_content\Service\GameCoordinatorService;
use Drupal\dungeoncrawler_content\Service\GmToolExecutionService;
use Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\InstitutionDispositionMatrixService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ObjectState\ObjectRef;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestGoalContract;
use Drupal\dungeoncrawler_content\Service\QuestInstitutionDispositionMutationService;
use Drupal\dungeoncrawler_content\Service\QuestStateService;
use Drupal\dungeoncrawler_content\Service\QuestStateStore;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\RelationshipAttitudeService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestSourceBindingStorage;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Owner-assembly tests for the canonical quest current-state authority (Phase 4).
 *
 * QuestStateService owns direct single-quest retrieval, binds the canonical
 * quest template explicitly, merges the best applicable progress scope by
 * explicit precedence, and guards the owning campaign. These tests mock the
 * pure persistence lane (QuestStateStore), the quest-template definition
 * authority (CanonicalQuestTemplateService), and the campaign lifecycle guard.
 *
 * @group dungeoncrawler_content
 * @group quest_state
 */
class QuestStateServiceTest extends TestCase {

  public function testQuestReputationRewardUsesExistingCampaignSubject(): void {
    $subjects = $this->createMock(CampaignSubjectRegistryService::class);
    $subjects->expects($this->once())->method('findInstitutionByReference')
      ->with(42, 'guild')->willReturn(['subject_id' => 'campaign-guild']);
    $subjects->expects($this->never())->method('resolveOrCreateInstitutionSubject');
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->expects($this->once())->method('adjustInstitutionSentiment')
      ->with(42, 'campaign_character', 'hero', 'campaign-guild', 8, $this->anything());
    $service = new QuestInstitutionDispositionMutationService(
      $this->createMock(InstitutionDispositionMatrixService::class),
      $this->createMock(\Drupal\Core\Database\Connection::class),
      $this->createMock(RelationshipAttitudeService::class),
      $membership,
      $subjects,
    );
    $this->assertSame(
      ['giver_attitude_delta' => 0, 'institutions' => ['campaign-guild' => 8]],
      $service->applyQuestCompletionStanding(42, ['quest_id' => 'quest'], 'hero', TRUE, [['institution' => 'guild', 'amount' => 8]]),
    );
  }

  /**
   * Rejects item rewards before changing quest progress or status.
   */
  public function testItemRewardGuardPrecedesQuestCompletionMutations(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->query('ALTER TABLE {dc_campaign_quest_progress} ADD COLUMN character_id INTEGER');
    $db->query('ALTER TABLE {dc_campaign_quest_progress} ADD COLUMN completed_at INTEGER');
    $db->query('ALTER TABLE {dc_campaign_quest_progress} ADD COLUMN outcome TEXT');
    $db->insert('dc_campaign_quest_progress')->fields([
      'campaign_id' => 1, 'quest_id' => 'instance', 'character_id' => 5,
    ])->execute();
    $db->update('dc_campaign_quests')->fields([
      'quest_data' => '{}',
      'generated_rewards' => '{"xp":10,"gold":5,"items":[{"item_id":"original_reward"}]}',
    ])->execute();
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->once())->method('assertStorylineInventoryCompositionReady')
      ->with('5', 1)->willThrowException(new \LogicException('inventory composition unavailable'));
    $state->expects($this->never())->method('gainExperience');
    $state->expects($this->never())->method('setState');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $tracker = new class(
      $db, $logger_factory, $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
      NULL, NULL, NULL, $state,
    ) extends QuestTrackerService {
      public bool $transferred = FALSE;

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['character_id' => 5, 'objective_states' => '[]'];
      }

      protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
        return ['row_id' => 5, 'campaign_id' => 1, 'instance_id' => 'actor'];
      }

      protected function transferQuestCompletionTurnInCollectibles(int $campaign_id, array $quest, array $objective_states, ?int $character_id): void {
        $this->transferred = TRUE;
      }
    };
    try {
      $tracker->completeQuest(1, 'instance', 5);
      $this->fail('An uncomposed reward inventory must be rejected.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('inventory composition unavailable', $exception->getMessage());
    }
    $this->assertFalse($tracker->transferred);
    $this->assertSame('offered', $db->query('SELECT status FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
    $progress = $db->query('SELECT completed_at, outcome FROM {dc_campaign_quest_progress}')->fetchAssoc();
    $this->assertNull($progress['completed_at']);
    $this->assertNull($progress['outcome']);
  }

  /**
   * Failure and item-free completion do not need item composition.
   *
   * @dataProvider rewardGuardNotNeededProvider
   */
  public function testCompletionSkipsItemRewardGuardWhenNotNeeded(string $outcome, array $items): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->query('ALTER TABLE {dc_campaign_quest_progress} ADD COLUMN character_id INTEGER');
    $db->query('ALTER TABLE {dc_campaign_quest_progress} ADD COLUMN completed_at INTEGER');
    $db->query('ALTER TABLE {dc_campaign_quest_progress} ADD COLUMN outcome TEXT');
    $db->insert('dc_campaign_quest_progress')->fields([
      'campaign_id' => 1, 'quest_id' => 'instance', 'character_id' => 5,
    ])->execute();
    $db->update('dc_campaign_quests')->fields([
      'quest_data' => '{}',
      'generated_rewards' => json_encode(['xp' => 10, 'gold' => 5, 'items' => $items], JSON_THROW_ON_ERROR),
    ])->execute();
    $state = $this->createMock(CharacterStateService::class);
    $state->expects($this->never())->method('assertStorylineInventoryCompositionReady');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $tracker = new class(
      $db, $logger_factory, $time,
      $this->createMock(DungeonPayloadStatePersistenceService::class),
      NULL, NULL, NULL, $state, NULL, NULL, NULL,
      $this->createMock(QuestInstitutionDispositionMutationService::class),
    ) extends QuestTrackerService {
      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['character_id' => 5, 'objective_states' => '[]'];
      }

      protected function resolveQuestRewardCharacterTarget(int $campaign_id, int $character_id): ?array {
        return ['row_id' => 5, 'campaign_id' => 1, 'instance_id' => 'actor'];
      }

      protected function transferQuestCompletionTurnInCollectibles(int $campaign_id, array $quest, array $objective_states, ?int $character_id): void {}

      protected function beginQuestRewardGrant(int $campaign_id, string $quest_id, ?int $character_id): bool {
        return FALSE;
      }

      protected function partyCharacterRowIds(int $campaign_id): array {
        return [];
      }

      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}

      protected function postQuestCompletionNarratorNote(int $campaign_id, array $quest, ?int $character_id): string {
        return '';
      }

      protected function notifyStorylineManager(int $campaign_id, string $quest_id, string $event_type, ?int $character_id, array $event_data = []): void {}
    };
    $result = $tracker->completeQuest(1, 'instance', 5, $outcome);
    $this->assertTrue($result['success']);
    $this->assertSame($outcome === 'success' ? 'completed' : 'failed', $db->query('SELECT status FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
  }

  public static function rewardGuardNotNeededProvider(): array {
    return [
      ['success', []],
      ['failure', [['item_id' => 'original_reward']]],
    ];
  }

  /**
   * Tracker lifecycle operations must not mutate uncomposed quest instances.
   *
   * @dataProvider questTrackerActionProvider
   */
  public function testTrackerRejectsBoundQuestBeforeMutation(string $action): void {
    [, $db] = $this->boundQuestFixture();
    $tracker = $this->questTrackerFixture($db);
    try {
      match ($action) {
        'start' => $tracker->startQuest(1, 'instance'),
        'progress' => $tracker->updateObjectiveProgress(1, 'instance', 'objective', 1),
        'complete' => $tracker->completeQuest(1, 'instance', 5),
      };
      $this->fail('A source-bound quest cannot use uncomposed runtime inputs.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('Quest runtime composition is not ready', $exception->getMessage());
    }
    $this->assertSame('offered', $db->query('SELECT status FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quest_progress}')->fetchField());
  }

  public static function questTrackerActionProvider(): array {
    return [['start'], ['progress'], ['complete']];
  }

  /**
   * Tracker binding failures must escape the lifecycle's soft-error handler.
   *
   * @dataProvider invalidTrackerBindingProvider
   */
  public function testTrackerRejectsMissingBindingEvidenceWithoutSoftFailure(string $case, string $error): void {
    [, $db] = $this->boundQuestFixture();
    switch ($case) {
      case 'binding':
        $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
        break;

      case 'storage':
        $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
        break;

      case 'marker':
        $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
        break;
    }
    $tracker = $this->questTrackerFixture($db);
    $this->expectException(StorylineSyncContractException::class);
    $this->expectExceptionMessage($error);
    $tracker->startQuest(1, 'instance');
  }

  public static function invalidTrackerBindingProvider(): array {
    return [
      ['binding', 'storyline_quest_binding_missing:1'],
      ['storage', 'storyline_quest_binding_storage_unavailable'],
      ['marker', 'storyline_quest_binding_identity_invalid:1'],
    ];
  }

  public function testTrackerStillLoadsUnboundLegacyQuestWithoutBindingStorage(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $loader = new \ReflectionMethod(QuestTrackerService::class, 'loadCampaignQuest');
    $this->assertSame('instance', $loader->invoke($this->questTrackerFixture($db), 1, 'instance')['quest_id']);
  }

  public function testTrackerPropagatesInvalidEncodingInBoundInputs(): void {
    [, $db] = $this->boundQuestFixture();
    $db->update('dc_campaign_quests')->fields(['quest_name' => "\xff"])->execute();
    $this->expectException(StorylineSyncContractException::class);
    $this->expectExceptionMessage('Quest source binding invalid');
    $this->questTrackerFixture($db)->startQuest(1, 'instance');
  }

  /**
   * @dataProvider goalCollectionActionProvider
   */
  public function testTrackerGoalCollectionsRejectBoundQuests(string $action): void {
    $goal = [
      'goal_text' => 'A goal',
      'approaches' => [['approach_id' => 'way', 'visibility' => 'known']],
      'revealed' => ['way'],
      'resolved' => NULL,
    ];
    [, $db] = $this->boundQuestFixture(initial_data: ['goal' => $goal]);
    $db->update('dc_campaign_quests')->fields(['status' => 'active'])->execute();
    $tracker = $this->questTrackerFixture($db);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    try {
      match ($action) {
        'direct' => $tracker->loadQuestGoal($row),
        'touchpoint' => $tracker->revealQuestApproachesForTouchpoint(1, []),
        'choice' => $tracker->findQuestApproachForStorylineChoice(1, 'story', 'decision', 'choice'),
      };
      $this->fail('A goal collection cannot use uncomposed quest inputs.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('Quest runtime composition is not ready', $exception->getMessage());
    }
    $this->assertSame($row['quest_data'], $db->query('SELECT quest_data FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
  }

  public static function goalCollectionActionProvider(): array {
    return [['direct'], ['touchpoint'], ['choice']];
  }

  public function testTouchpointPreflightsAllGoalsBeforeRevealingAny(): void {
    $goal = [
      'goal_text' => 'A goal',
      'approaches' => [[
        'approach_id' => 'way', 'visibility' => 'discoverable', 'label' => 'A way',
        'reveal_when' => ['touchpoint' => ['objective_type' => 'interact', 'ref' => 'npc']],
      ]],
      'revealed' => [], 'resolved' => NULL,
    ];
    [, $db] = $this->boundQuestFixture(initial_data: ['goal' => $goal]);
    $db->update('dc_campaign_quests')->fields(['status' => 'active'])->execute();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 0, 'campaign_id' => 1, 'quest_id' => 'legacy', 'status' => 'active',
      'quest_data' => json_encode(['goal' => $goal], JSON_THROW_ON_ERROR),
    ])->execute();
    try {
      $this->questTrackerFixture($db)->revealQuestApproachesForTouchpoint(1, [
        'objective_type' => 'interact', 'npc_ref' => 'npc',
      ]);
      $this->fail('A bound goal must stop the collection before any reveals.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('Quest runtime composition is not ready', $exception->getMessage());
    }
    $data = json_decode($db->query("SELECT quest_data FROM {dc_campaign_quests} WHERE quest_id = 'legacy'")->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([], $data['goal']['revealed']);
  }

  public function testLegacyGoalCollectionWorksWithoutBindingStorage(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $goal = [
      'goal_text' => 'A goal',
      'approaches' => [[
        'approach_id' => 'way', 'visibility' => 'known',
        'branch' => ['decision_id' => 'decision', 'choice_id' => 'choice'],
      ]],
      'revealed' => ['way'], 'resolved' => NULL,
    ];
    $db->update('dc_campaign_quests')->fields([
      'status' => 'active', 'storyline_id' => 'story',
      'quest_data' => json_encode(['goal' => $goal], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $this->assertSame(
      ['quest_id' => 'instance', 'approach_id' => 'way'],
      $this->questTrackerFixture($db)->findQuestApproachForStorylineChoice(1, 'story', 'decision', 'choice'),
    );
  }

  /**
   * @dataProvider trackerCollectionProvider
   */
  public function testTrackerQuestCollectionsRejectBoundSources(string $collection): void {
    [, $db] = $this->boundQuestFixture(initial_location: 'room');
    $tracker = $this->questTrackerFixture($db);
    $this->expectException(StorylineSyncContractException::class);
    $this->expectExceptionMessage('Quest runtime composition is not ready');
    match ($collection) {
      'campaign' => $tracker->getCampaignQuestTracking(1),
      'character' => $tracker->getCharacterQuestTracking(1, 5),
      'available' => $tracker->getAvailableQuests(1, 'room', 5),
    };
  }

  public static function trackerCollectionProvider(): array {
    return [['campaign'], ['character'], ['available']];
  }

  public function testTrackerCollectionsStillReturnUnboundQuests(): void {
    [, $db] = $this->boundQuestFixture(FALSE, initial_location: 'room');
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $tracker = $this->questTrackerFixture($db);
    $this->assertSame('instance', $tracker->getCampaignQuestTracking(1)[0]['quest_id']);
    $this->assertSame('instance', $tracker->getCharacterQuestTracking(1, 5)[0]['quest_id']);
    $this->assertSame('instance', $tracker->getAvailableQuests(1, 'room', 5)[0]['quest_id']);
  }

  public function testBoundQuestStateRejectsUncomposedProgress(): void {
    [$service, $db] = $this->boundQuestFixture();
    $db->insert('dc_campaign_quest_progress')->fields(['campaign_id' => 1, 'quest_id' => 'instance'])->execute();
    $this->expectException(StorylineSyncContractException::class);
    $this->expectExceptionMessage('Quest progress composition is not ready');
    $service->getState(1, 'instance');
  }

  /**
   * @dataProvider lifecycleMutationProvider
   */
  public function testLifecycleRejectsBoundQuestBeforeDirectMutation(string $action, bool $missing_binding): void {
    [, $db] = $this->boundQuestFixture();
    $db->update('dc_campaign_quests')->fields(['status' => 'lead'])->execute();
    if ($missing_binding) {
      $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
    }
    $before = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    try {
      $this->runLifecycleMutation($this->questLifecycleFixture($db), $action);
      $this->fail('A lifecycle writer cannot mutate an uncomposed quest.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString(
        $missing_binding ? 'storyline_quest_binding_missing:1' : 'Quest runtime composition is not ready',
        $exception->getMessage(),
      );
    }
    $this->assertSame($before, $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc());
  }

  public static function lifecycleMutationProvider(): array {
    return [
      ['promote', FALSE], ['status', FALSE], ['attach', FALSE], ['supersede', FALSE],
      ['promote', TRUE], ['status', TRUE], ['attach', TRUE], ['supersede', TRUE],
    ];
  }

  /**
   * Legacy lookups must not expose or suppress an uncomposed quest.
   *
   * @dataProvider lifecycleReadProvider
   */
  public function testLifecycleReadsRejectBoundQuest(string $action, bool $missing_binding): void {
    [, $db] = $this->boundQuestFixture();
    $db->update('dc_campaign_quests')->fields(['status' => 'lead'])->execute();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 2,
      'campaign_id' => 1,
      'quest_id' => 'legacy',
      'source_template_id' => 'quest',
      'status' => 'completed',
      'quest_data' => '{}',
      'created_at' => 2,
    ])->execute();
    if ($missing_binding) {
      $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
    }
    $lifecycle = $this->questLifecycleFixture($db);
    try {
      match ($action) {
        'completed' => $lifecycle->hasCompletedQuestForTemplate(1, 'quest'),
        'template' => $lifecycle->loadQuestByTemplate(1, 'quest'),
        'id' => $lifecycle->loadQuestById(1, 'instance'),
      };
      $this->fail('Uncomposed quest data must not be used by lifecycle lookups.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString(
        $missing_binding ? 'storyline_quest_binding_missing:1' : 'Quest runtime composition is not ready',
        $exception->getMessage(),
      );
    }
    $this->assertSame(['lead', 'completed'], $db->query('SELECT status FROM {dc_campaign_quests} ORDER BY id')->fetchCol());
  }

  /**
   * Legacy lifecycle reads and binding conditions.
   */
  public static function lifecycleReadProvider(): array {
    return [
      ['completed', FALSE], ['template', FALSE], ['id', FALSE],
      ['completed', TRUE], ['template', TRUE], ['id', TRUE],
    ];
  }

  /**
   * A settled legacy row cannot hide a bound open row during re-offer.
   */
  public function testQuestReofferDoesNotSuppressBoundTemplate(): void {
    [, $db] = $this->boundQuestFixture();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 2,
      'campaign_id' => 1,
      'quest_id' => 'legacy',
      'source_template_id' => 'quest',
      'status' => 'completed',
      'quest_data' => '{}',
      'created_at' => 2,
    ])->execute();
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->expects($this->once())->method('release');
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn(new NullLogger());
    $lifecycle = new StorylineQuestLifecycleService($db, $lock, $this->questTrackerFixture($db), $logger);
    try {
      $lifecycle->ensureOfferedQuestFromTemplate(1, 'quest', static function (): array {
        throw new \LogicException('The factory must not run.');
      });
      $this->fail('A bound template must not be silently suppressed.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('Quest runtime composition is not ready', $exception->getMessage());
    }
    $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quests}')->fetchField());
  }

  /**
   * Legacy reads continue to work without a source binding.
   */
  public function testLifecycleReadsAllowUnboundQuest(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['status' => 'completed', 'quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $lifecycle = $this->questLifecycleFixture($db);
    $this->assertTrue($lifecycle->hasCompletedQuestForTemplate(1, 'quest'));
    $this->assertSame('instance', $lifecycle->loadQuestByTemplate(1, 'quest')['quest_id']);
    $this->assertSame('quest', $lifecycle->loadQuestById(1, 'instance')['source_template_id']);
  }

  /**
   * Invalid stored data cannot hide a quest binding marker.
   *
   * @dataProvider invalidQuestMarkerDataProvider
   */
  public function testQuestBindingRejectsInvalidMarkerData(string $encoded): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $db->update('dc_campaign_quests')->fields(['quest_data' => $encoded])->execute();
    $this->expectException(StorylineSyncContractException::class);
    $this->expectExceptionMessage('storyline_quest_binding_marker_data_invalid');
    $this->questLifecycleFixture($db)->loadQuestById(1, 'instance');
  }

  /**
   * Nonempty quest data must be a JSON object.
   */
  public static function invalidQuestMarkerDataProvider(): array {
    return [['{'], ['null'], ['[]']];
  }

  public function testLifecycleStillMutatesUnboundQuestWithoutBindingStorage(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['status' => 'lead', 'quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $lifecycle = $this->questLifecycleFixture($db);
    $this->assertTrue($lifecycle->promoteLeadToOfferedByQuestId(1, 'instance'));
    $this->assertTrue($lifecycle->setQuestStatusByQuestId(1, 'instance', 'active', ['offered']));
    $lifecycle->attachStorylineReferenceToQuestRow(1, 'instance', 'story');
    $lifecycle->attachStorylineReferenceToQuestRow(1, 'instance', 'other', NULL, NULL, TRUE);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->assertSame('active', $row['status']);
    $this->assertSame('story', $row['storyline_id']);
    $this->assertSame(4, (int) $row['revision']);
    $this->assertFalse($lifecycle->setQuestStatusByQuestId(1, 'missing', 'active'));
  }

  /**
   * @dataProvider templateBindingProvider
   */
  public function testTemplateCleanupRejectsBoundQuestBeforeAnyMutation(bool $missing_binding): void {
    [, $db] = $this->boundQuestFixture();
    $db->update('dc_campaign_quests')->fields(['status' => 'lead'])->execute();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 2, 'campaign_id' => 1, 'quest_id' => 'legacy', 'source_template_id' => 'quest',
      'status' => 'lead', 'quest_data' => '{}', 'created_at' => 2,
    ])->execute();
    if ($missing_binding) {
      $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
    }
    try {
      $this->questLifecycleFixture($db)->promoteLeadRowsAndDetectTemplatePresence(1, 'quest');
      $this->fail('A template cleanup must reject uncomposed quest rows.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString(
        $missing_binding ? 'storyline_quest_binding_missing:1' : 'Quest runtime composition is not ready',
        $exception->getMessage(),
      );
    }
    $statuses = $db->query('SELECT status FROM {dc_campaign_quests} ORDER BY id')->fetchCol();
    $this->assertSame(['lead', 'lead'], $statuses);
  }

  public static function templateBindingProvider(): array {
    return [[FALSE], [TRUE]];
  }

  public function testTemplateCleanupStillReconcilesUnboundRows(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['status' => 'lead', 'quest_data' => '{}'])->execute();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 2, 'campaign_id' => 1, 'quest_id' => 'legacy', 'source_template_id' => 'quest', 'template_version' => '1.0.0',
      'status' => 'lead', 'quest_data' => '{}', 'created_at' => 2,
    ])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $this->assertTrue($this->questLifecycleFixture($db)->promoteLeadRowsAndDetectTemplatePresence(1, 'quest'));
    $statuses = $db->query('SELECT status FROM {dc_campaign_quests} ORDER BY id')->fetchCol();
    $this->assertSame(['superseded', 'offered'], $statuses);
  }

  public function testLifecycleCannotInsertAnOrphanedBindingMarker(): void {
    [, $db] = $this->boundQuestFixture();
    $quest_data = $db->query('SELECT quest_data FROM {dc_campaign_quests} WHERE id = 1')->fetchField();
    $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
    $db->delete('dc_campaign_quests')->execute();
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->expects($this->once())->method('release');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $lifecycle = new StorylineQuestLifecycleService($db, $lock, $this->questTrackerFixture($db), $logger_factory);
    try {
      $lifecycle->ensureOfferedQuestFromTemplate(1, 'quest', static fn(): array => [
        'campaign_id' => 1, 'quest_id' => 'new', 'source_template_id' => 'quest',
        'quest_data' => $quest_data,
      ]);
      $this->fail('A legacy quest writer cannot create an orphaned binding marker.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_binding_marker_write_forbidden', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_quests}')->fetchField());
  }

  /**
   * @dataProvider gmQuestPatchProvider
   */
  public function testGmQuestPatchRejectsBoundOrInvalidEvidence(string $table, array $payload, bool $missing_binding): void {
    [, $db] = $this->boundQuestFixture();
    if ($missing_binding) {
      $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
    }
    $before = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $transaction = $db->startTransaction();
    try {
      $this->gmQuestFixture($db)->applyQuestPatchForTest($table, 1, $payload);
      $this->fail('A generic GM patch must not mutate uncomposed quest inputs.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString(
        $missing_binding ? 'storyline_quest_binding_missing:1' : 'Quest runtime composition is not ready',
        $exception->getMessage(),
      );
      $transaction->rollBack();
    }
    $this->assertSame($before, $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc());
  }

  public static function gmQuestPatchProvider(): array {
    return [
      ['dc_campaign_quests', ['where' => ['quest_id' => 'instance'], 'fields' => ['quest_name' => 'Changed']], FALSE],
      ['dc_campaign_quests', ['operation' => 'delete', 'where' => ['status' => 'offered']], FALSE],
      ['dc_campaign_quest_progress', ['operation' => 'insert', 'fields' => ['quest_id' => 'instance']], FALSE],
      ['dc_campaign_quests', ['where' => ['quest_id' => 'instance'], 'fields' => ['quest_name' => 'Changed']], TRUE],
    ];
  }

  /**
   * @dataProvider markerWriteProvider
   */
  public function testGmQuestPatchCannotCreateBindingMarker(string $part, mixed $quest_data, string $field = 'quest_data'): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $transaction = $db->startTransaction();
    try {
      $payload = [
        'where' => ['quest_id' => 'instance'], 'fields' => ['quest_name' => 'Changed'],
      ];
      $payload[$part][$field] = $quest_data;
      $this->gmQuestFixture($db)->applyQuestPatchForTest('dc_campaign_quests', 1, $payload);
      $this->fail('Generic GM patches cannot create binding markers.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_quest_binding_marker_write_forbidden', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame('{}', $db->query('SELECT quest_data FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
  }

  public static function markerWriteProvider(): array {
    return [
      ['fields', [StorylineQuestSourceBindingStorage::MARKER => []]],
      ['fields', '{"' . StorylineQuestSourceBindingStorage::MARKER . '":{}}'],
      ['keys', [StorylineQuestSourceBindingStorage::MARKER => []]],
      ['fields', [StorylineQuestSourceBindingStorage::MARKER => []], 'QUEST_DATA'],
      ['keys', [StorylineQuestSourceBindingStorage::MARKER => []], 'Quest_Data'],
    ];
  }

  public function testGmQuestPatchStillUpdatesUnboundQuest(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $transaction = $db->startTransaction();
    $result = $this->gmQuestFixture($db)->applyQuestPatchForTest('dc_campaign_quests', 1, [
      'where' => ['quest_id' => 'instance'], 'fields' => ['quest_name' => 'Changed'],
    ]);
    $this->assertSame(1, $result['mutated_rows']);
    $this->assertSame('Changed', $db->query('SELECT quest_name FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
    $transaction->rollBack();
  }

  public function testGmQuestPatchDoesNotBlockAnotherCampaign(): void {
    [, $db] = $this->boundQuestFixture();
    $db->insert('dc_campaign_quests')->fields([
      'id' => 2, 'campaign_id' => 2, 'quest_id' => 'legacy', 'quest_name' => 'Original',
      'status' => 'offered', 'quest_data' => '{}',
    ])->execute();
    $transaction = $db->startTransaction();
    $result = $this->gmQuestFixture($db)->applyQuestPatchForTest('dc_campaign_quests', 2, [
      'where' => ['quest_id' => 'legacy'], 'fields' => ['quest_name' => 'Changed'],
    ]);
    $this->assertSame(1, $result['mutated_rows']);
    $this->assertSame('Changed', $db->query('SELECT quest_name FROM {dc_campaign_quests} WHERE id = 2')->fetchField());
    $transaction->rollBack();
  }

  public function testGmQuestPatchRequiresTransaction(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('storyline_quest_runtime_guard_transaction_required');
    $this->gmQuestFixture($db)->applyQuestPatchForTest('dc_campaign_quests', 1, []);
  }

  public function testGmQuestPatchRejectsMalformedQuestData(): void {
    [, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $transaction = $db->startTransaction();
    try {
      $this->gmQuestFixture($db)->applyQuestPatchForTest('dc_campaign_quests', 1, [
        'where' => ['quest_id' => 'instance'], 'fields' => ['quest_data' => '{"broken"'],
      ]);
      $this->fail('Malformed quest data cannot bypass marker validation.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_binding_marker_data_invalid', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame('{}', $db->query('SELECT quest_data FROM {dc_campaign_quests} WHERE id = 1')->fetchField());
  }

  /**
   * @dataProvider gmQuestToolProvider
   */
  public function testGmQuestToolsRejectBoundQuest(string $tool, array $payload): void {
    [, $db] = $this->boundQuestFixture();
    $before = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    try {
      $this->gmQuestFixture($db)->execute($tool, $payload + [
        'campaign_id' => 1, 'correlation_id' => 'test',
      ]);
      $this->fail('A GM quest tool cannot mutate uncomposed quest inputs.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('Quest runtime composition is not ready', $exception->getMessage());
    }
    $this->assertFalse($db->inTransaction());
    $this->assertSame($before, $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc());
  }

  public static function gmQuestToolProvider(): array {
    return [
      ['modify_campaign_quest_progress', [
        'ownership_domain' => 'normalized_tables', 'target_table' => 'dc_campaign_quests',
        'where' => ['quest_id' => 'instance'], 'fields' => ['quest_name' => 'Changed'],
      ]],
      ['modify_campaign_quest_artifacts', [
        'ownership_domain' => 'normalized_tables', 'target_table' => 'dc_campaign_quest_log',
      ]],
      ['modify_quest_state', [
        'ownership_domain' => 'dungeon_blob', 'quest_id' => 'instance', 'patch' => ['progress' => 1],
      ]],
      ['modify_dungeon_state', [
        'ownership_domain' => 'dungeon_blob', 'patch' => ['quest_state' => ['instance' => ['progress' => 1]]],
      ]],
      ['modify_world_flag', [
        'ownership_domain' => 'dungeon_blob', 'flag_path' => ' . quest_state.instance.progress', 'value' => 1,
      ]],
      ['modify_world_flag', [
        'ownership_domain' => 'dungeon_blob', 'flag_path' => '0..quest_state.instance.progress', 'value' => 1,
      ]],
    ];
  }

  private function gmQuestFixture(Connection $db): GmToolExecutionService {
    $service = new class(
      $db,
      $this->createMock(GameCoordinatorService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(H3ProjectionQueueService::class),
      $this->createMock(CampaignAuthorizationService::class),
    ) extends GmToolExecutionService {

      public QuestTrackerService $tracker;

      protected function questTracker(): QuestTrackerService {
        return $this->tracker;
      }

      protected function assertGmAuthority(int $campaign_id, array $context): array {
        return [];
      }

      public function applyQuestPatchForTest(string $table, int $campaign_id, array $payload): array {
        return $this->applyGuardedCampaignQuestPatch($table, $campaign_id, $payload);
      }

    };
    $service->tracker = $this->questTrackerFixture($db);
    return $service;
  }

  private function questLifecycleFixture(Connection $db): StorylineQuestLifecycleService {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    return new StorylineQuestLifecycleService(
      $db, $this->createMock(LockBackendInterface::class), $this->questTrackerFixture($db), $logger_factory,
    );
  }

  private function runLifecycleMutation(StorylineQuestLifecycleService $lifecycle, string $action): void {
    match ($action) {
      'promote' => $lifecycle->promoteLeadToOfferedByQuestId(1, 'instance'),
      'status' => $lifecycle->setQuestStatusByQuestId(1, 'instance', 'active'),
      'attach' => $lifecycle->attachStorylineReferenceToQuestRow(1, 'instance', 'story'),
      'supersede' => $lifecycle->supersedeOpenQuest(1, 'instance'),
    };
  }

  private function questTrackerFixture(Connection $db): QuestTrackerService {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    return new class(
      $db,
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class),
    ) extends QuestTrackerService {

      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return ['objective_states' => '[]', 'current_phase' => 1];
      }

      protected function resolveQuestTrackingCharacterIds(int $campaign_id, int $character_id): array {
        return [$character_id];
      }

    };
  }

  public function testBoundQuestStateUsesRecordedSourceAfterMutableSourceChanges(): void {
    [$service, $db] = $this->boundQuestFixture();
    $db->delete('dc_canonical_quests')->execute();
    $state = $service->getState(1, 'instance');
    $this->assertSame('Original', $state['template']['name']);
    $this->assertSame('dc_canonical_quest_source_versions', $state['template']['source_table']);
    $this->assertSame('1.0.0', $state['template']['version']);
  }

  public function testUnboundQuestStateRetainsCurrentSourceWithoutBindingStorage(): void {
    [$service, $db] = $this->boundQuestFixture(FALSE);
    $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $state = $service->getState(1, 'instance');
    $this->assertSame('Changed', $state['template']['name']);
    $this->assertSame('dc_canonical_quests', $state['template']['source_table']);
  }

  public function testBoundQuestPrerequisitesUseRecordedSource(): void {
    [, $db, $quests] = $this->boundQuestFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 5, 'campaign_id' => 1, 'instance_id' => 'player',
      'level' => 2, 'character_data' => '{}',
    ])->execute();
    $logger_factory = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new \Psr\Log\NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $quests);
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Level 3+ required']],
      $validator->validatePrerequisites(1, 'instance', 5),
    );
    try {
      $validator->validatePrerequisites(1, 'instance', 5, $quests->describeStorylineQuestSource('quest', '1.0.0'));
      $this->fail('A different source cannot override the bound quest.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_prerequisite_binding_mismatch:instance', $exception->getMessage());
    }
    $db->delete('dc_canonical_quest_source_versions')->execute();
    $this->expectExceptionMessage('storyline_quest_source_history_missing:quest:');
    $validator->validatePrerequisites(1, 'instance', 5);
  }

  public function testBoundQuestUsesItsCapturedInstitutionPrerequisite(): void {
    $sources = $this->institutionSources();
    $prerequisites = ['reputation' => [['institution' => 'guild', 'minimum' => 10]]];
    [, $db, $quests] = $this->boundQuestFixture(TRUE, $prerequisites, $sources);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 5, 'campaign_id' => 1, 'instance_id' => 'player',
      'level' => 2, 'character_data' => '{}',
    ])->execute();
    $membership = $this->createMock(InstitutionMembershipService::class);
    $membership->method('listActorInstitutionSentiments')->willReturn([
      ['target_id' => 'guild-id', 'score' => 3],
    ]);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $quests, $membership);
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Standing with Original Guild requires 10 (current 3)']],
      $validator->validatePrerequisites(1, 'instance', 5),
    );
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Standing with Original Guild requires 10 (current 3)']],
      $validator->validatePrerequisites(1, 'instance', 5, NULL, $sources),
    );
    $other = $this->institutionSources('Changed Guild');
    $this->expectExceptionMessage('storyline_quest_institution_binding_mismatch:instance');
    $validator->validatePrerequisites(1, 'instance', 5, NULL, $other);
  }

  public function testQuestBindingRequiresInstitutionSourcesForReputation(): void {
    $prerequisites = ['reputation' => [['institution' => 'guild', 'minimum' => 10]]];
    [, $db, $quests, $validator] = $this->boundQuestFixture(FALSE, $prerequisites);
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(1, $quests, $validator);
      $this->fail('A reputation prerequisite requires its captured institution.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_institution_sources_missing', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  /**
   * @dataProvider invalidInstitutionCaptureProvider
   */
  public function testQuestBindingRejectsInvalidInstitutionCapture(string $case, string $error): void {
    $sources = $this->institutionSources();
    if ($case === 'missing') {
      $sources['roots'] = [];
    }
    elseif ($case === 'corrupt') {
      $sources['sources']['guild-id']['snapshot']['source']['canonicalLabel'] = 'Changed Guild';
    }
    $prerequisites = ['reputation' => [['institution' => 'guild', 'minimum' => 10]]];
    [, $db, $quests, $validator] = $this->boundQuestFixture(FALSE, $prerequisites, $sources);
    if ($case === 'marker') {
      $sources = $this->institutionSources('Changed Guild');
    }
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(1, $quests, $validator, $sources);
      $this->fail('Invalid institution evidence must not be recorded.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame($error, $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  public static function invalidInstitutionCaptureProvider(): array {
    return [
      ['missing', 'storyline_institution_reference_missing:guild'],
      ['corrupt', 'storyline_institution_source_pin_integrity_invalid:guild-id'],
      ['marker', 'storyline_quest_binding_identity_invalid:1'],
    ];
  }

  public function testQuestBindingRejectsAlteredInstitutionCapture(): void {
    $sources = $this->institutionSources();
    [, $db] = $this->boundQuestFixture(TRUE, [], $sources);
    $db->update(StorylineQuestSourceBindingStorage::TABLE)
      ->fields(['institution_sources_data' => json_encode($this->institutionSources('Changed Guild'), JSON_THROW_ON_ERROR)])
      ->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    (new StorylineQuestSourceBindingStorage($db))->find($row);
  }

  public function testQuestBindingRetainsObjectiveAndLabelSourcesForSummary(): void {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturn(['valid' => TRUE]);
    $objective_types = new class(ObjectiveTypeTestFactory::catalog()) extends ObjectiveTypeService {

      public function replaceRegistry(array $registry): void {
        $this->objectiveTypeRegistry = $registry;
      }

    };
    $objective_pin = $objective_types->describeStorylineObjectiveTypeSource($validation);
    $phases = [['phase' => 1, 'objectives' => [[
      'objective_id' => 'find', 'type' => 'explore',
      'description' => 'Find place.', 'location_id' => 'place',
    ]]]];
    [, $db, $quests, , $label_pin] = $this->boundQuestFixture(
      TRUE, [], NULL, $phases, $objective_pin, ['place' => 'Frozen Place'], $objective_types, $validation,
    );
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $binding = (new StorylineQuestSourceBindingStorage($db))->find($row);
    $this->assertSame($objective_pin, $binding['objective_type_source']);
    $this->assertSame($label_pin, $binding['label_source']);
    $source = $quests->describeRecordedStorylineQuestSource('quest', '1.0.0', $binding['source_hash']);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $generator = new QuestGeneratorService(
      $db, $logger_factory, $this->createMock(NumberGenerationService::class),
      $validation, $objective_types, NULL, NULL, NULL, NULL, NULL, $quests,
    );
    $db->delete('dc_canonical_quests')->execute();
    $objective_types->replaceRegistry(['objective_options' => []]);
    $row['quest_name'] = 'Changed input';
    $row['generated_objectives'] = '[]';
    $row['status'] = 'completed';
    $row['current_phase'] = 42;
    $row['objective_states'] = [['phase' => 42, 'objectives' => []]];
    $summary = $generator->buildQuestSummaryEntry($row);
    $this->assertSame('Generated', $summary['quest_name']);
    $this->assertSame('offered', $summary['status']);
    $this->assertSame(1, $summary['current_phase']);
    $this->assertSame('Find Frozen Place.', $summary['generated_objectives'][0]['objectives'][0]['description']);
    $this->assertSame('Find Frozen Place.', $summary['objective_states'][0]['objectives'][0]['description']);
    $this->assertArrayNotHasKey(StorylineQuestSourceBindingStorage::MARKER, $summary['quest_data']);
    $repeat = $generator->buildQuestSummaryEntry($summary);
    $this->assertSame('Find Frozen Place.', $repeat['generated_objectives'][0]['objectives'][0]['description']);
    $this->assertSame($source['snapshot_hash'], $binding['source_hash']);
  }

  public function testQuestBindingRetainsVerifiedGoalCandidate(): void {
    [$service, $db, , , , $goal_source] = $this->goalSourceBindingFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $binding = (new StorylineQuestSourceBindingStorage($db))->find($row);
    $this->assertSame($goal_source, $binding['goal_source']);
    $db->delete('dc_canonical_quests')->execute();
    $this->assertSame('quest', $service->getState(1, 'instance')['template']['template_id']);
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Help Lily', $data['goal']['goal_text']);
  }

  /**
   * A v2 binding permits valid progress without changing authored content.
   */
  public function testQuestBindingSeparatesGoalRuntimeState(): void {
    [, $db] = $this->goalSourceBindingFixture(mutable_goal: TRUE);
    $bindings = new StorylineQuestSourceBindingStorage($db);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(StorylineQuestSourceBindingStorage::GOAL_RUNTIME_SOURCE_VERSION, $data->{StorylineQuestSourceBindingStorage::MARKER}->instance_source_version);
    $this->assertNotNull($bindings->find($row));
    $data->goal->revealed[] = 'listen';
    $data->goal->resolved = (object) [
      'approach_id' => 'listen',
      'label' => 'Listen',
      'outcome_label' => 'Listened',
      'evidence' => 'The conversation helped.',
      'resolved_by' => 'gm',
      'character_id' => 1,
      'at' => 123,
    ];
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->assertNotNull($bindings->find($row));
    try {
      $bindings->assertRuntimeCompositionReady($row);
      $this->fail('A validated goal is not complete runtime composition.');
    }
    catch (StorylineSyncContractException $exception) {
      $this->assertStringContainsString('Quest runtime composition is not ready', $exception->getMessage());
    }
  }

  /**
   * @dataProvider invalidMutableGoalProvider
   */
  public function testQuestBindingRejectsInvalidMutableGoal(string $change): void {
    [, $db] = $this->goalSourceBindingFixture(mutable_goal: TRUE);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    if ($change === 'downgrade') {
      unset($data->{StorylineQuestSourceBindingStorage::MARKER}->instance_source_version);
    }
    else {
      match ($change) {
        'authored' => $data->goal->goal_text = 'Changed',
        'unknown' => $data->goal->revealed[] = 'unknown',
        'duplicate' => $data->goal->revealed[] = 'speak',
        'hidden-known' => $data->goal->revealed = [],
        'shape' => $data->goal->revealed = (object) [],
        'authored-shape' => $data->goal->approaches[0]->objective_ids = (object) [],
        'goal-null' => $data->goal = NULL,
        'resolved-shape' => $data->goal->resolved = [],
        'bad-resolution' => $data->goal->resolved = (object) [
          'approach_id' => 'speak',
          'label' => 'Forged',
          'outcome_label' => 'Helped Lily',
          'evidence' => 'Something happened.',
          'resolved_by' => 'gm',
          'character_id' => 1,
          'at' => 123,
        ],
        'version' => $data->{StorylineQuestSourceBindingStorage::MARKER}->instance_source_version = 'unknown',
      };
    }
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectException(\UnexpectedValueException::class);
    (new StorylineQuestSourceBindingStorage($db))->find($row);
  }

  /**
   * Invalid progress, authored content, shapes and version changes.
   */
  public static function invalidMutableGoalProvider(): array {
    return array_map(static fn(string $change): array => [$change], [
      'authored', 'unknown', 'duplicate', 'hidden-known', 'shape', 'authored-shape', 'goal-null',
      'resolved-shape', 'bad-resolution', 'version', 'downgrade',
    ]);
  }

  /**
   * Accepts runtime records emitted for both automatic and open resolutions.
   *
   * @dataProvider validGoalResolutionProvider
   */
  public function testVersionedQuestBindingAcceptsGoalResolution(array $resolution, array $revealed): void {
    [, $db] = $this->goalSourceBindingFixture(mutable_goal: TRUE);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    $data->goal->revealed = $revealed;
    $data->goal->resolved = (object) $resolution;
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->assertNotNull((new StorylineQuestSourceBindingStorage($db))->find($row));
  }

  /**
   * Goal resolutions matching tracker output.
   */
  public static function validGoalResolutionProvider(): array {
    return [
      'criteria' => [[
        'approach_id' => 'speak', 'label' => 'Speak with Lily', 'outcome_label' => 'Helped Lily',
        'evidence' => 'Its objectives were completed.', 'resolved_by' => 'criteria', 'character_id' => 1, 'at' => 123,
      ], ['speak']],
      'unplanned' => [[
        'approach_id' => 'other', 'label' => 'An unplanned way', 'outcome_label' => 'A new way.',
        'evidence' => 'A new way.', 'resolved_by' => 'gm', 'character_id' => 1, 'at' => 123,
      ], ['speak']],
    ];
  }

  public function testVersionedQuestBindingRequiresGoalEvidenceEvenWhenGoalIsAbsent(): void {
    $this->expectExceptionMessage('storyline_quest_binding_goal_source_missing');
    $this->boundQuestFixture(instance_source_version: StorylineQuestSourceBindingStorage::GOAL_RUNTIME_SOURCE_VERSION);
  }

  /**
   * Requires evidence again when the marked quest is recorded.
   */
  public function testVersionedQuestBindingRequiresGoalEvidenceAtRecord(): void {
    [, $db, $quests, $validator] = $this->goalSourceBindingFixture(record: FALSE, mutable_goal: TRUE);
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(1, $quests, $validator);
      $this->fail('A versioned goal binding requires its captured goal source.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_binding_goal_source_missing', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  public function testVersionedQuestBindingAcceptsVerifiedAbsentGoal(): void {
    $definition = [
      'template_id' => 'story',
      'questline' => ['quest_nodes' => [['quest_id' => 'quest']]],
    ];
    [, $db] = $this->boundQuestFixture(
      storyline_id: 'runtime-story',
      goal_source_factory: static fn(array $pin): array => [
        'definition' => $definition,
        'goal_pin' => QuestGoalContract::describeStorylineGoalSource($definition, 'quest', $pin),
        'runtime_storyline_id' => 'runtime-story',
      ],
      instance_source_version: StorylineQuestSourceBindingStorage::GOAL_RUNTIME_SOURCE_VERSION,
    );
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->assertNotNull((new StorylineQuestSourceBindingStorage($db))->find($row));
    $data = json_decode($row['quest_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    $data->goal = (object) [];
    $row['quest_data'] = json_encode($data, JSON_THROW_ON_ERROR);
    $this->expectException(\UnexpectedValueException::class);
    (new StorylineQuestSourceBindingStorage($db))->find($row);
  }

  /**
   * @dataProvider invalidGoalSourceProvider
   */
  public function testQuestBindingRejectsInvalidGoalCandidate(string $case, string $error): void {
    [, $db, $quests, $validator, , $goal_source, $generator] = $this->goalSourceBindingFixture(FALSE, $case);
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(
        1, $quests, $validator, goal_source: $goal_source,
        generator: $case === 'missing-validator' ? NULL : $generator,
      );
      $this->fail('Invalid goal evidence cannot be recorded.');
    }
    catch (\Throwable $exception) {
      $this->assertStringContainsString($error, $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  public static function invalidGoalSourceProvider(): array {
    return [
      ['storyline', 'storyline_quest_binding_goal_source_invalid:1'],
      ['source', 'storyline_quest_goal_source_mismatch:quest'],
      ['instance', 'storyline_quest_goal_instance_mismatch:quest'],
      ['missing-validator', 'storyline_quest_binding_goal_validator_missing:1'],
    ];
  }

  public function testQuestBindingRejectsAlteredGoalCandidate(): void {
    [, $db] = $this->goalSourceBindingFixture();
    $db->update(StorylineQuestSourceBindingStorage::TABLE)->fields(['goal_source_data' => 'null'])->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    (new StorylineQuestSourceBindingStorage($db))->find($row);
  }

  public function testQuestBindingRejectsRewrittenCaptureAndMarker(): void {
    [, $db] = $this->goalSourceBindingFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $data[StorylineQuestSourceBindingStorage::MARKER]['goal_source_hash'] = StorylineQuestSourceBindingStorage::sourceHash(NULL);
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $db->update(StorylineQuestSourceBindingStorage::TABLE)->fields(['goal_source_data' => 'null'])->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    (new StorylineQuestSourceBindingStorage($db))->find($row);
  }

  /**
   * @dataProvider changedQuestVariablesProvider
   */
  public function testQuestBindingRejectsChangedGenerationVariables(string $change): void {
    [$service, $db] = $this->goalSourceBindingFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if ($change === 'remove') {
      unset($data['variables']);
    }
    elseif ($change === 'add') {
      $data['variables']['extra'] = 1;
    }
    else {
      $data['variables']['name'] = 'Someone else';
    }
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    $service->getState(1, 'instance');
  }

  public static function changedQuestVariablesProvider(): array {
    return [['change'], ['add'], ['remove']];
  }

  /**
   * @dataProvider changedGenerationContextProvider
   */
  public function testQuestBindingRejectsChangedGenerationContext(string $field, mixed $value): void {
    [$service, $db] = $this->boundQuestFixture(initial_data: ['party_level' => 1, 'difficulty' => 'moderate']);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $data[$field] = $value;
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    $service->getState(1, 'instance');
  }

  public static function changedGenerationContextProvider(): array {
    return [['party_level', 2], ['difficulty', 'hard']];
  }

  private function goalSourceBindingFixture(bool $record = TRUE, string $case = '', bool $mutable_goal = FALSE): array {
    $authored_goal = [
      'goal_text' => 'Help {name}',
      'approaches' => [[
        'approach_id' => 'speak', 'label' => 'Speak with {name}', 'visibility' => 'known',
        'objective_ids' => [], 'outcome_label' => 'Helped {name}',
      ]],
    ];
    if ($mutable_goal) {
      $authored_goal['open_resolution'] = TRUE;
      $authored_goal['approaches'][] = [
        'approach_id' => 'listen', 'label' => 'Listen', 'visibility' => 'secret',
        'objective_ids' => [], 'outcome_label' => 'Listened',
      ];
    }
    $definition = [
      'template_id' => 'story',
      'questline' => ['quest_nodes' => [['quest_id' => 'quest', 'goal' => $authored_goal]]],
    ];
    $generated_goal = $authored_goal;
    $generated_goal['goal_text'] = $case === 'instance' ? 'Other goal' : 'Help Lily';
    $generated_goal['approaches'][0]['label'] = 'Speak with Lily';
    $generated_goal['approaches'][0]['outcome_label'] = 'Helped Lily';
    return $this->boundQuestFixture(
      record: $record,
      initial_data: ['variables' => ['name' => 'Lily'], 'goal' => QuestGoalContract::start($generated_goal)],
      storyline_id: 'runtime-story',
      instance_source_version: $mutable_goal ? StorylineQuestSourceBindingStorage::GOAL_RUNTIME_SOURCE_VERSION : NULL,
      goal_source_factory: static function (array $quest_pin) use ($definition, $case): array {
        $goal_pin = QuestGoalContract::describeStorylineGoalSource($definition, 'quest', $quest_pin);
        if ($case === 'source') {
          $goal_pin['snapshot']['quest_source_hash'] = str_repeat('a', 64);
          $goal_pin['snapshot_hash'] = hash('sha256', json_encode(
            $goal_pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
          ));
        }
        return [
          'definition' => $definition,
          'goal_pin' => $goal_pin,
          'runtime_storyline_id' => $case === 'storyline' ? 'other' : 'runtime-story',
        ];
      },
    );
  }

  public function testQuestBindingRequiresObjectiveSourceForObjectivePhases(): void {
    $phases = [['phase' => 1, 'objectives' => [['objective_id' => 'find', 'type' => 'explore']]]];
    [, $db, $quests, $validator] = $this->boundQuestFixture(FALSE, [], NULL, $phases);
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(1, $quests, $validator);
      $this->fail('Quest objectives require their captured objective registry.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_binding_objective_source_missing:1', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  public function testQuestBindingRejectsAlteredObjectiveCapture(): void {
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturn(['valid' => TRUE]);
    $objective_types = ObjectiveTypeTestFactory::service();
    $pin = $objective_types->describeStorylineObjectiveTypeSource($validation);
    [, $db] = $this->boundQuestFixture(TRUE, [], NULL, [], $pin, NULL, $objective_types, $validation);
    $db->update(StorylineQuestSourceBindingStorage::TABLE)
      ->fields(['objective_type_source_data' => 'null'])->execute();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    (new StorylineQuestSourceBindingStorage($db))->find($row);
  }

  /**
   * @dataProvider changedBoundInstanceProvider
   */
  public function testQuestBindingRejectsChangedGeneratedInputs(string $field, mixed $value): void {
    [$service, $db] = $this->boundQuestFixture();
    $db->update('dc_campaign_quests')->fields([$field => $value])->execute();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    $service->getState(1, 'instance');
  }

  public static function changedBoundInstanceProvider(): array {
    return [
      ['quest_name', 'Changed'],
      ['quest_description', 'Changed'],
      ['generated_objectives', '[{"phase":1,"objectives":[]}]'],
      ['generated_rewards', '{"xp":10}'],
      ['giver_npc_id', 15],
      ['location_id', 'other-room'],
      ['storyline_id', 'other-story'],
      ['contract_hash', 'changed'],
    ];
  }

  public function testQuestBindingAllowsMutableStatusAndQuestData(): void {
    [$service, $db] = $this->boundQuestFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $data['progress_note'] = 'updated';
    $db->update('dc_campaign_quests')->fields([
      'status' => 'active',
      'quest_data' => json_encode($data, JSON_THROW_ON_ERROR),
    ])->execute();
    $this->assertSame('active', $service->getState(1, 'instance')['status']);
  }

  /**
   * @dataProvider changedBoundGoalProvider
   */
  public function testQuestBindingRejectsGoalChanges(string $change): void {
    $goal = ['goal_text' => 'Original', 'approaches' => [], 'revealed' => [], 'resolved' => NULL];
    [$service, $db] = $this->boundQuestFixture(initial_data: $change === 'add' ? [] : ['goal' => $goal]);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if ($change === 'remove') {
      unset($data['goal']);
    }
    elseif ($change === 'state') {
      $data['goal']['revealed'] = ['other'];
    }
    else {
      $data['goal'] = $goal;
    }
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    $service->getState(1, 'instance');
  }

  public static function changedBoundGoalProvider(): array {
    return [['add'], ['remove'], ['state']];
  }

  public function testQuestBindingRejectsRewrittenInstanceAndMarker(): void {
    [$service, $db] = $this->boundQuestFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $row['quest_name'] = 'Changed';
    $replacement = StorylineQuestSourceBindingStorage::newMarker(
      $data[StorylineQuestSourceBindingStorage::MARKER]['source_hash'], $row,
    );
    $data[StorylineQuestSourceBindingStorage::MARKER]['instance_source_hash'] = $replacement['instance_source_hash'];
    $db->update('dc_campaign_quests')->fields([
      'quest_name' => 'Changed',
      'quest_data' => json_encode($data, JSON_THROW_ON_ERROR),
    ])->execute();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    $service->getState(1, 'instance');
  }

  public function testBoundSummaryRejectsMissingBindingAfterProjection(): void {
    [$generator, $db] = $this->boundSummaryFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $summary = $generator->buildQuestSummaryEntry($row);
    $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
    $this->expectExceptionMessage('storyline_quest_binding_missing:1');
    $generator->buildQuestSummaryEntry($summary);
  }

  public function testBoundSummaryRejectsConflictingCapture(): void {
    [$generator, $db] = $this->boundSummaryFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectExceptionMessage('storyline_quest_summary_binding_mismatch:instance:label_source');
    $generator->buildQuestSummaryEntry($row, 'player', NULL, ['other' => 'source']);
  }

  public function testBoundSummaryRejectsUncomposedProgress(): void {
    [$generator, $db] = $this->boundSummaryFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $db->insert('dc_campaign_quest_progress')->fields(['campaign_id' => 1, 'quest_id' => 'instance'])->execute();
    $this->expectExceptionMessage('storyline_quest_summary_progress_composition_not_ready:instance');
    $generator->buildQuestSummaryEntry($row);
  }

  public function testBoundSummaryRejectsUncomposedGoal(): void {
    [$generator, $db] = $this->boundSummaryFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $data = json_decode($row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $data['goal'] = ['goal_text' => 'Mutable goal'];
    $db->update('dc_campaign_quests')->fields(['quest_data' => json_encode($data, JSON_THROW_ON_ERROR)])->execute();
    $this->expectExceptionMessage('storyline_quest_binding_identity_invalid:1');
    $generator->buildQuestSummaryEntry($row);
  }

  /**
   * @dataProvider uncomposedGoalSourceProvider
   */
  public function testBoundSummaryRejectsUncomposedGoalSources(array $initial_data, ?string $storyline_id, ?string $impact, ?string $source_owner = NULL): void {
    [$generator, $db] = $this->boundSummaryFixture($initial_data, $storyline_id, $impact, $source_owner);
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $this->expectExceptionMessage('storyline_quest_summary_goal_composition_not_ready:instance');
    $generator->buildQuestSummaryEntry($row);
  }

  public static function uncomposedGoalSourceProvider(): array {
    return [
      'instance goal' => [['goal' => ['goal_text' => 'Goal']], NULL, NULL],
      'storyline goal unknown' => [[], 'story', NULL],
      'source goal missing from instance' => [[], NULL, '{"goal":{"goal_text":"Goal"}}'],
      'source storyline missing from instance' => [[], NULL, '{"storyline_id":"story"}'],
      'source owner missing from instance' => [[], NULL, NULL, 'story'],
    ];
  }

  public function testBoundSummaryRejectsMissingStorage(): void {
    [$generator, $db] = $this->boundSummaryFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
    $this->expectExceptionMessage('storyline_quest_binding_storage_unavailable');
    $generator->buildQuestSummaryEntry($row);
  }

  public function testBoundSummaryRejectsDeletedInstance(): void {
    [$generator, $db] = $this->boundSummaryFixture();
    $row = $db->select('dc_campaign_quests', 'q')->fields('q')->execute()->fetchAssoc();
    $db->delete('dc_campaign_quests')->execute();
    $this->expectExceptionMessage('storyline_quest_summary_instance_missing');
    $generator->buildQuestSummaryEntry($row);
  }

  private function boundSummaryFixture(array $initial_data = [], ?string $storyline_id = NULL, ?string $impact = NULL, ?string $source_owner = NULL): array {
    [, $db, $quests] = $this->boundQuestFixture(initial_data: $initial_data, storyline_id: $storyline_id, story_impact: $impact, source_owner: $source_owner);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $generator = new QuestGeneratorService(
      $db, $logger_factory, $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class), ObjectiveTypeTestFactory::service(),
      NULL, NULL, NULL, NULL, NULL, $quests,
    );
    return [$generator, $db];
  }

  private function institutionSources(string $label = 'Original Guild'): array {
    $snapshot = [
      'schema_version' => 'storyline-institution-source-v1',
      'institution_id' => 'guild-id',
      'source' => ['librarySubjectId' => 'guild-id', 'canonicalSlug' => 'guild', 'canonicalLabel' => $label],
    ];
    return [
      'roots' => ['guild' => 'guild-id'],
      'sources' => [
        'guild-id' => [
          'snapshot' => $snapshot,
          'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
        ],
      ],
    ];
  }

  /**
   * @dataProvider invalidQuestBindingProvider
   */
  public function testBoundQuestStateRejectsMissingOrChangedEvidence(string $case, string $error): void {
    [$service, $db] = $this->boundQuestFixture();
    switch ($case) {
      case 'marker':
        $db->update('dc_campaign_quests')->fields(['quest_data' => '{}'])->execute();
        break;

      case 'binding':
        $db->delete(StorylineQuestSourceBindingStorage::TABLE)->execute();
        break;

      case 'storage':
        $db->schema()->dropTable(StorylineQuestSourceBindingStorage::TABLE);
        break;

      case 'history':
        $db->delete('dc_canonical_quest_source_versions')->execute();
        break;

      case 'quarantine':
        $db->insert('dungeoncrawler_content_definition_quarantine')->fields([
          'family' => 'quest', 'definition_id' => 'quest',
        ])->execute();
        break;

      case 'identity':
        $db->update('dc_campaign_quests')->fields(['source_template_id' => 'other'])->execute();
        break;
    }
    $this->expectExceptionMessage($error);
    $service->getState(1, 'instance');
  }

  public static function invalidQuestBindingProvider(): array {
    return [
      'missing marker' => ['marker', 'storyline_quest_binding_identity_invalid:1'],
      'missing binding' => ['binding', 'storyline_quest_binding_missing:1'],
      'missing storage' => ['storage', 'storyline_quest_binding_storage_unavailable'],
      'missing history' => ['history', 'storyline_quest_source_history_missing:quest:'],
      'quarantined' => ['quarantine', 'quest_template_quarantined:quest'],
      'changed identity' => ['identity', 'storyline_quest_binding_identity_invalid:1'],
    ];
  }

  /**
   * @dataProvider invalidQuestBindingWriteProvider
   */
  public function testQuestBindingRejectsIgnoredOrAlteredWrites(string $trigger): void {
    [, $db, $quests, $validator] = $this->boundQuestFixture(FALSE);
    $db->getClientConnection()->exec($trigger);
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(1, $quests, $validator);
      $this->fail('An ignored or changed binding must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_quest_binding_', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  public static function invalidQuestBindingWriteProvider(): array {
    return [
      'ignored' => ["CREATE TRIGGER ignore_quest_binding BEFORE INSERT ON dc_storyline_quest_source_bindings BEGIN SELECT RAISE(IGNORE); END"],
      'altered' => ["CREATE TRIGGER alter_quest_binding AFTER INSERT ON dc_storyline_quest_source_bindings BEGIN UPDATE dc_storyline_quest_source_bindings SET source_hash = '" . str_repeat('a', 64) . "' WHERE campaign_quest_id = NEW.campaign_quest_id; END"],
      'altered institutions' => ["CREATE TRIGGER alter_quest_institutions AFTER INSERT ON dc_storyline_quest_source_bindings BEGIN UPDATE dc_storyline_quest_source_bindings SET institution_sources_data = '[]' WHERE campaign_quest_id = NEW.campaign_quest_id; END"],
      'altered goal' => ["CREATE TRIGGER alter_quest_goal AFTER INSERT ON dc_storyline_quest_source_bindings BEGIN UPDATE dc_storyline_quest_source_bindings SET goal_source_data = '[]' WHERE campaign_quest_id = NEW.campaign_quest_id; END"],
      'altered capture hash' => ["CREATE TRIGGER alter_quest_capture_hash AFTER INSERT ON dc_storyline_quest_source_bindings BEGIN UPDATE dc_storyline_quest_source_bindings SET captures_hash = '" . str_repeat('a', 64) . "' WHERE campaign_quest_id = NEW.campaign_quest_id; END"],
      'altered instance' => ["CREATE TRIGGER alter_quest_instance AFTER INSERT ON dc_storyline_quest_source_bindings BEGIN UPDATE dc_campaign_quests SET quest_data = '{}' WHERE id = NEW.campaign_quest_id; END"],
    ];
  }

  public function testQuestBindingRequiresTransactionAndRecordedSafeSource(): void {
    [, $db, $quests, $validator] = $this->boundQuestFixture(FALSE);
    $bindings = new StorylineQuestSourceBindingStorage($db);
    try {
      $bindings->record(1, $quests, $validator);
      $this->fail('A binding requires the instance creation transaction.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_quest_binding_transaction_required', $exception->getMessage());
    }
    $db->delete('dc_canonical_quest_source_versions')->execute();
    $transaction = $db->startTransaction();
    try {
      $bindings->record(1, $quests, $validator);
      $this->fail('A binding requires recorded source history.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertStringStartsWith('storyline_quest_source_history_missing:quest:', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
  }

  public function testQuestBindingRejectsSourceRemovedDuringInsert(): void {
    [, $db, $quests, $validator] = $this->boundQuestFixture(FALSE);
    $db->getClientConnection()->exec("CREATE TRIGGER remove_quest_source AFTER INSERT ON dc_storyline_quest_source_bindings BEGIN DELETE FROM dc_canonical_quest_source_versions WHERE source_hash = NEW.source_hash; END");
    $transaction = $db->startTransaction();
    try {
      (new StorylineQuestSourceBindingStorage($db))->record(1, $quests, $validator);
      $this->fail('A binding requires its source to remain available.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertStringStartsWith('storyline_quest_source_history_missing:quest:', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_quest_source_bindings}')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  public function testQuestStateRejectsCollationEquivalentInstanceIdentity(): void {
    $store = $this->createMock(QuestStateStore::class);
    $store->method('loadQuestInstanceRow')->willReturn($this->instance(['quest_id' => 'Different']));
    $store->expects($this->never())->method('loadStorylineSourceBinding');
    $service = new QuestStateService(
      $store,
      $this->createMock(CanonicalQuestTemplateService::class),
      $this->createMock(CampaignLifecycleService::class),
    );
    $this->expectExceptionMessage('quest_instance_identity_mismatch:different');
    $service->getState(986, 'different');
  }

  private function boundQuestFixture(
    bool $record = TRUE,
    array $prerequisites = ['level_min' => 3],
    ?array $institution_sources = NULL,
    array $phases = [],
    ?array $objective_type_source = NULL,
    ?array $label_values = NULL,
    ?ObjectiveTypeService $objective_types = NULL,
    ?StateValidationService $validation = NULL,
    array $initial_data = [],
    ?string $storyline_id = NULL,
    ?string $story_impact = NULL,
    ?string $source_owner = NULL,
    ?string $initial_location = NULL,
    ?callable $goal_source_factory = NULL,
    ?string $instance_source_version = NULL,
  ): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, level INTEGER, character_data TEXT, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY, campaign_id INTEGER, quest_id TEXT, source_template_id TEXT, template_version TEXT, quest_data TEXT, quest_name TEXT, quest_description TEXT, quest_type TEXT, status TEXT, generated_objectives TEXT, generated_rewards TEXT, giver_npc_id INTEGER, location_id TEXT, storyline_id TEXT, storyline_chapter_id TEXT, storyline_scene_id TEXT, contract_hash TEXT, created_at INTEGER, revision INTEGER NOT NULL DEFAULT 1)');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (campaign_id INTEGER, quest_id TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, quest_type TEXT, prerequisites TEXT, gm_notes TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT, version TEXT, source_data TEXT, captured_at INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY, family TEXT, definition_id TEXT)');
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable(StorylineQuestSourceBindingStorage::TABLE, dungeoncrawler_content_schema()[StorylineQuestSourceBindingStorage::TABLE]);
    $snapshot = [
      'schema_version' => 'storyline-quest-source-v1',
      'template_id' => 'quest',
      'version' => '1.0.0',
      'source' => ['template_id' => 'quest', 'version' => '1.0.0', 'name' => 'Original', 'quest_type' => 'story', 'prerequisites' => json_encode($prerequisites, JSON_THROW_ON_ERROR), 'objectives_schema' => json_encode($phases, JSON_THROW_ON_ERROR)],
    ];
    if ($story_impact !== NULL) {
      $snapshot['source']['story_impact'] = $story_impact;
    }
    if ($source_owner !== NULL) {
      $snapshot['source']['storyline_template_id'] = $source_owner;
    }
    $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $hash = hash('sha256', $encoded);
    $goal_source = $goal_source_factory === NULL ? NULL : $goal_source_factory([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $label_pin = NULL;
    if ($label_values !== NULL) {
      $label_snapshot = [
        'schema_version' => 'storyline-quest-label-source-v1',
        'template_id' => 'quest', 'version' => '1.0.0',
        'quest_source_hash' => $hash, 'labels' => $label_values,
      ];
      $label_pin = [
        'snapshot' => $label_snapshot,
        'snapshot_hash' => hash('sha256', json_encode($label_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
      ];
    }
    $db->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => $hash, 'template_id' => 'quest', 'version' => '1.0.0',
      'source_data' => $encoded, 'captured_at' => 1,
    ])->execute();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest', 'version' => '1.0.0', 'name' => 'Changed', 'quest_type' => 'story', 'prerequisites' => '{"level_min":1}',
    ])->execute();
    $instance = [
      'id' => 1, 'campaign_id' => 1, 'quest_id' => 'instance',
      'source_template_id' => 'quest', 'template_version' => '1.0.0',
      'quest_name' => 'Generated', 'quest_description' => 'Description',
      'quest_type' => 'story', 'status' => 'offered',
      'generated_objectives' => json_encode($phases, JSON_THROW_ON_ERROR), 'created_at' => 1,
      'generated_rewards' => '{}', 'giver_npc_id' => NULL, 'location_id' => $initial_location,
      'storyline_id' => $storyline_id, 'storyline_chapter_id' => NULL,
      'storyline_scene_id' => NULL, 'contract_hash' => NULL,
      'quest_data' => json_encode((object) $initial_data, JSON_THROW_ON_ERROR),
    ];
    $initial_data[StorylineQuestSourceBindingStorage::MARKER] = StorylineQuestSourceBindingStorage::newMarker(
      $hash, $instance, $institution_sources, $objective_type_source, $label_pin, $goal_source, $instance_source_version,
    );
    $instance['quest_data'] = json_encode($initial_data, JSON_THROW_ON_ERROR);
    $db->insert('dc_campaign_quests')->fields($instance)->execute();
    $quests = new CanonicalQuestTemplateService($db);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());
    $validator = new QuestValidatorService($db, $logger_factory, $quests);
    $generator = new QuestGeneratorService(
      $db, $logger_factory, $this->createMock(NumberGenerationService::class),
      $validation ?? $this->createMock(StateValidationService::class), $objective_types,
      NULL, NULL, NULL, NULL, NULL, $quests,
    );
    if ($record) {
      $transaction = $db->startTransaction();
      (new StorylineQuestSourceBindingStorage($db))->record(
        1, $quests, $validator, $institution_sources, $objective_type_source, $label_pin, $objective_types, $validation, $goal_source, $generator,
      );
      unset($transaction);
    }
    $lifecycle = $this->createMock(CampaignLifecycleService::class);
    return [new QuestStateService(new QuestStateStore($db), $quests, $lifecycle), $db, $quests, $validator, $label_pin, $goal_source, $generator];
  }

  /**
   * A canonical quest template ref returned by the definition authority.
   *
   * @return array<string,string>
   */
  private function templateRef(string $template_id = 'tavern_storyline_leads'): array {
    return [
      'template_id' => $template_id,
      'version' => '1.0.0',
      'name' => 'Gather Storyline Leads in the Tavern',
      'quest_type' => 'main_quest',
      'source_table' => 'dc_canonical_quests',
    ];
  }

  /**
   * A raw runtime quest instance row.
   *
   * @param array<string,mixed> $overrides
   *
   * @return array<string,mixed>
   */
  private function instance(array $overrides = []): array {
    return $overrides + [
      'id' => 2951,
      'campaign_id' => 986,
      'quest_id' => 'tavern_storyline_leads_986_abc',
      'source_template_id' => 'tavern_storyline_leads',
      'template_version' => '1.0.0',
      'quest_name' => 'Gather Storyline Leads',
      'quest_type' => 'main_quest',
      'status' => 'active',
      'generated_objectives' => json_encode([
        ['phase' => 1, 'objectives' => [['objective_id' => 'speak_to_eldric', 'completed' => FALSE]]],
      ]),
      'generated_rewards' => '{}',
      'created_at' => 1000,
      'revision' => 1,
    ];
  }

  /**
   * A raw progress row.
   *
   * @param array<string,mixed> $overrides
   *
   * @return array<string,mixed>
   */
  private function progress(array $overrides = []): array {
    return $overrides + [
      'id' => 2305,
      'campaign_id' => 986,
      'quest_id' => 'tavern_storyline_leads_986_abc',
      'character_id' => 5435,
      'party_id' => NULL,
      'objective_states' => json_encode([
        ['phase' => 1, 'objectives' => [['objective_id' => 'speak_to_eldric', 'completed' => TRUE]]],
      ]),
      'current_phase' => 1,
      'branch_choice' => NULL,
      'started_at' => 900,
      'last_updated' => 2000,
      'completed_at' => NULL,
      'outcome' => NULL,
    ];
  }

  /**
   * Build a service with stubbed store, template authority and lifecycle guard.
   *
   * @param array<string,mixed>|null $instance
   * @param array<int,array<string,mixed>> $progress_rows
   * @param array<int> $tracking_ids
   */
  private function service(
    ?array $instance,
    array $progress_rows = [],
    array $tracking_ids = [5435, 1033],
    ?array $template_ref = NULL,
    bool $archived = FALSE,
    ?\Throwable $template_exception = NULL,
  ): QuestStateService {
    $store = $this->createMock(QuestStateStore::class);
    $store->method('loadQuestInstanceRow')->willReturn($instance);
    $store->method('loadProgressRows')->willReturn($progress_rows);
    $store->method('resolveTrackingCharacterIds')->willReturn($tracking_ids);

    $templates = $this->createMock(CanonicalQuestTemplateService::class);
    if ($template_exception !== NULL) {
      $templates->method('requireCanonicalQuestTemplateRef')->willThrowException($template_exception);
    }
    else {
      $templates->method('requireCanonicalQuestTemplateRef')->willReturn($template_ref ?? $this->templateRef());
    }

    $lifecycle = $this->createMock(CampaignLifecycleService::class);
    if ($archived) {
      $lifecycle->method('assertLaunchable')->willThrowException(
        new LegacyCampaignArchivedException('legacy_campaign_archived: campaign 310 is archived and cannot be launched or read by the current runtime.')
      );
    }

    return new QuestStateService($store, $templates, $lifecycle);
  }

  /**
   * Campaign-scoped read: unscoped campaign progress applies, scope=campaign.
   */
  public function testCampaignScopedQuest(): void {
    $progress = $this->progress(['character_id' => NULL, 'party_id' => NULL]);
    $state = $this->service($this->instance(), [$progress])->getState(986, 'tavern_storyline_leads_986_abc');

    $this->assertSame('campaign', $state['scope']);
    $this->assertSame('tavern_storyline_leads', $state['template']['template_id']);
    $this->assertSame('1.0.0', $state['template']['version']);
    $this->assertSame(986, $state['campaign_id']);
    $this->assertTrue($state['has_progress']);
    $this->assertSame(1, $state['current_phase']);
  }

  public function testQuestStateVersionUsesInstanceRevisionInsteadOfProgressTime(): void {
    $instance = $this->instance(['revision' => 7]);
    $state = $this->service($instance, [$this->progress(['last_updated' => 2000])])
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);
    $this->assertSame(7, $state['version']);
    $this->assertSame('1.0.0', $state['template_version']);
    $this->assertSame(2000, $state['progress']['last_updated']);
  }

  /**
   * Character-scoped read: the character's own progress applies, scope=character.
   */
  public function testCharacterScopedQuest(): void {
    $state = $this->service($this->instance(), [$this->progress()])
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertSame('character', $state['scope']);
    $this->assertSame('character', $state['owner']['type']);
    $this->assertSame('5435', $state['owner']['ref']);
    $this->assertTrue($state['has_progress']);
  }

  /**
   * Precedence: character-owned progress beats unscoped campaign progress.
   */
  public function testCharacterPrecedenceBeatsCampaignScope(): void {
    $rows = [
      $this->progress(['id' => 1, 'character_id' => NULL, 'party_id' => NULL, 'current_phase' => 5, 'last_updated' => 9999]),
      $this->progress(['id' => 2, 'character_id' => 5435, 'party_id' => NULL, 'current_phase' => 2, 'last_updated' => 100]),
    ];
    $state = $this->service($this->instance(), $rows)->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertSame('character', $state['scope']);
    // The character row wins on precedence even though it is older/less advanced.
    $this->assertSame(2, $state['current_phase']);
  }

  /**
   * Precedence: for a campaign read, party progress beats character progress.
   */
  public function testPartyPrecedenceForCampaignScope(): void {
    $rows = [
      $this->progress(['id' => 1, 'character_id' => 5435, 'party_id' => NULL, 'current_phase' => 2, 'last_updated' => 9999]),
      $this->progress(['id' => 2, 'character_id' => NULL, 'party_id' => 77, 'current_phase' => 4, 'last_updated' => 100]),
    ];
    $state = $this->service($this->instance(), $rows)->getState(986, 'tavern_storyline_leads_986_abc');

    $this->assertSame('party', $state['scope']);
    $this->assertSame('party', $state['owner']['type']);
    $this->assertSame('77', $state['owner']['ref']);
    $this->assertSame(4, $state['current_phase']);
  }

  /**
   * Objectives and progress evidence are surfaced from the selected scope.
   */
  public function testObjectivesAndProgressEvidence(): void {
    $state = $this->service($this->instance(), [$this->progress()])
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertIsArray($state['objective_states']);
    $this->assertSame('speak_to_eldric', $state['objective_states'][0]['objectives'][0]['objective_id']);
    $this->assertTrue($state['objective_states'][0]['objectives'][0]['completed']);
    $this->assertSame(900, $state['progress']['started_at']);
    $this->assertSame(2000, $state['progress']['last_updated']);
  }

  public function testProgressUsesPublishedQuestAfterCurrentSourceChanges(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, quest_type TEXT, gm_notes TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $source = ['template_id' => 'tavern_storyline_leads', 'version' => '1.0.1', 'name' => 'Original', 'quest_type' => 'main_quest'];
    $snapshot = ['schema_version' => 'storyline-quest-source-v1', 'template_id' => $source['template_id'], 'version' => $source['version'], 'source' => $source];
    $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $hash = hash('sha256', $encoded);
    $db->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => $hash, 'template_id' => $source['template_id'], 'version' => $source['version'], 'source_data' => $encoded, 'captured_at' => 1,
    ])->execute();
    $db->insert('dc_canonical_quest_publications')->fields([
      'template_id' => $source['template_id'], 'version' => $source['version'], 'source_hash' => $hash,
    ])->execute();
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => $source['template_id'], 'version' => '1.0.0', 'name' => 'Changed', 'quest_type' => 'main_quest',
    ])->execute();
    $store = $this->createMock(QuestStateStore::class);
    $store->method('loadQuestInstanceRow')->willReturn($this->instance(['template_version' => '1.0.1']));
    $store->method('loadProgressRows')->willReturn([$this->progress()]);
    $store->method('resolveTrackingCharacterIds')->willReturn([5435]);
    $service = new QuestStateService($store, new CanonicalQuestTemplateService($db), $this->createMock(CampaignLifecycleService::class));
    $state = $service->getState(986, 'tavern_storyline_leads_986_abc', 5435);
    $this->assertSame('Original', $state['template']['name']);
    $this->assertSame('1.0.1', $state['template']['version']);
    $this->assertTrue($state['objective_states'][0]['objectives'][0]['completed']);
  }

  /**
   * Complete: an explicit completed outcome projects status=completed.
   */
  public function testCompletedStatus(): void {
    $rows = [$this->progress(['outcome' => 'completed', 'completed_at' => 2500])];
    $state = $this->service($this->instance(['status' => 'active']), $rows)
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertSame('completed', $state['status']);
  }

  /**
   * Failed: a failed outcome projects status=failed.
   */
  public function testFailedStatus(): void {
    $rows = [$this->progress(['outcome' => 'failed'])];
    $state = $this->service($this->instance(), $rows)
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertSame('failed', $state['status']);
  }

  /**
   * Abandoned: an abandoned outcome projects status=abandoned.
   */
  public function testAbandonedStatus(): void {
    $rows = [$this->progress(['outcome' => 'abandoned'])];
    $state = $this->service($this->instance(), $rows)
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertSame('abandoned', $state['status']);
  }

  /**
   * No progress overlay: status comes from the instance, objectives not started.
   */
  public function testMissingProgressReturnsInstanceStatus(): void {
    $state = $this->service($this->instance(['status' => 'offered']), [])
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    $this->assertFalse($state['has_progress']);
    $this->assertSame('offered', $state['status']);
    $this->assertSame(0, $state['current_phase']);
    // Objective states fall back to the not-yet-started generated objectives.
    $this->assertFalse($state['objective_states'][0]['objectives'][0]['completed']);
  }

  /**
   * Missing quest instance hard-fails visibly.
   */
  public function testMissingQuestInstanceHardFails(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Quest not found for campaign 986: nope');
    $this->service(NULL)->getState(986, 'nope');
  }

  /**
   * Wrong-campaign scope is treated as not found (never substituted).
   *
   * The store scopes by campaign + quest_id, so a quest that exists only in a
   * different campaign resolves to NULL and hard-fails here.
   */
  public function testWrongCampaignNotFound(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Quest not found for campaign 986');
    $this->service(NULL)->getState(986, 'tavern_storyline_leads_310_xyz');
  }

  /**
   * Instance with no source template id hard-fails before any substitution.
   */
  public function testMissingTemplateIdHardFails(): void {
    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('quest_template_missing');
    $this->service($this->instance(['source_template_id' => '']))
      ->getState(986, 'tavern_storyline_leads_986_abc');
  }

  /**
   * Missing/quarantined template hard-fails (propagated from the authority).
   */
  public function testQuarantinedTemplateHardFails(): void {
    $service = $this->service(
      $this->instance(),
      template_exception: new \OutOfBoundsException('quest_template_quarantined:tavern_storyline_leads'),
    );

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('quest_template_quarantined:tavern_storyline_leads');
    $service->getState(986, 'tavern_storyline_leads_986_abc');
  }

  /**
   * Ambiguous progress: two equally applicable rows at the winning tier fail.
   */
  public function testAmbiguousProgressHardFails(): void {
    $rows = [
      $this->progress(['id' => 1, 'character_id' => 5435, 'party_id' => NULL, 'last_updated' => 2000]),
      $this->progress(['id' => 2, 'character_id' => 1033, 'party_id' => NULL, 'last_updated' => 2000]),
    ];
    $service = $this->service($this->instance(), $rows, [5435, 1033]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('quest_progress_ambiguous');
    $service->getState(986, 'tavern_storyline_leads_986_abc', 5435);
  }

  /**
   * A foreign character's progress is never applicable to a character read.
   */
  public function testForeignCharacterProgressIgnored(): void {
    $rows = [$this->progress(['character_id' => 9999, 'party_id' => NULL])];
    $state = $this->service($this->instance(), $rows, [5435, 1033])
      ->getState(986, 'tavern_storyline_leads_986_abc', 5435);

    // No applicable progress → no overlay, scope defaults to character.
    $this->assertFalse($state['has_progress']);
    $this->assertSame('character', $state['scope']);
  }

  /**
   * Archived campaign rejects with legacy_campaign_archived before assembly.
   */
  public function testArchivedCampaignRejected(): void {
    $service = $this->service($this->instance(['campaign_id' => 310]), archived: TRUE);

    $this->expectException(LegacyCampaignArchivedException::class);
    $this->expectExceptionMessage('legacy_campaign_archived');
    $service->getState(310, 'tavern_storyline_leads_310_xyz');
  }

  /**
   * Empty scope input hard-fails.
   */
  public function testEmptyQuestIdHardFails(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Quest state requires campaign_id and quest_id.');
    $this->service($this->instance())->getState(986, '   ');
  }

  /**
   * getObjectState returns a canonical envelope with self-owner and projection.
   */
  public function testObjectStateEnvelope(): void {
    $service = $this->service($this->instance(), [$this->progress()]);

    $envelope = $service->getObjectState(
      ObjectRef::create('quest', 'tavern_storyline_leads_986_abc', ['campaign_id' => 986, 'character_id' => 5435])
    );
    $array = $envelope->toArray();

    $this->assertSame(1, $array['envelope_version']);
    $this->assertSame('quest', $array['object_type']);
    $this->assertSame('tavern_storyline_leads_986_abc', $array['object_id']);
    $this->assertSame(QuestStateService::class, $array['authority']['owner']);
    $this->assertSame(QuestStateService::class, $array['authority']['provider']);
    $this->assertSame(QuestStateService::AUTHORITY_SOURCE, $array['authority']['source']);
    $this->assertSame('character', $array['projection']['scope']);
    $this->assertSame(1, $array['projection']['current_phase']);
    $this->assertTrue($array['projection']['has_progress']);
    $this->assertSame('1.0.0', $array['projection']['template_version']);
  }

  /**
   * getObjectState requires campaign_id context.
   */
  public function testObjectStateRequiresCampaignContext(): void {
    $this->expectException(\Drupal\dungeoncrawler_content\Service\ObjectState\ObjectStateContractException::class);
    $this->service($this->instance())->getObjectState(ObjectRef::create('quest', 'q1'));
  }

  /**
   * The canonical owner declares the quest object type.
   */
  public function testObjectTypeAndSupports(): void {
    $service = $this->service($this->instance());
    $this->assertSame('quest', $service->objectType());
    $this->assertTrue($service->supports('quest'));
    $this->assertFalse($service->supports('item'));
  }

}
