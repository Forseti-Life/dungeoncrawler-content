<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\CampaignLifecycleService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\QuestDestinationValidatorService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestStateService;
use Drupal\dungeoncrawler_content\Service\QuestStateStore;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\dungeoncrawler_content\Service\TreasureByLevelService;
use Drupal\dungeoncrawler_content\Exception\StorylineDraftValidationException;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests revision-safe, identity-matched partial roster edits.
 *
 * @group dungeoncrawler_content
 */
class StorylineDraftPatchTest extends UnitTestCase {

  public function testDraftAffiliationsDoNotChangeLibraryActor(): void {
    [, $draft] = $this->fixture();
    $institution_id = 'institution_organization_village-watch';
    $draft['payload']['objects']['institutions'] = [[
      'institution_id' => $institution_id, 'domain' => 'organization', 'name' => 'Village Watch',
    ]];
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT, owner_uid INTEGER, revision INTEGER, status TEXT, active_storyline_key TEXT, updated_at INTEGER, draft_payload TEXT, payload_hash TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER, draft_payload TEXT, payload_hash TEXT, created_at INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, character_data TEXT)');
    $original = '{"canonical_actor_version":"1.0.0","institution_refs":[]}';
    $database->insert('dc_campaign_characters')->fields(['id' => 42, 'character_data' => $original])->execute();
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-1', 'owner_uid' => 1, 'revision' => 12, 'status' => 'editing',
      'updated_at' => 1, 'draft_payload' => json_encode($draft['payload'], JSON_THROW_ON_ERROR), 'payload_hash' => '',
    ])->execute();
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->expects($this->exactly(2))->method('registerStorylineInstitutions');
    $library->expects($this->never())->method('updateCharacterMemberships');
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([
        $database, $this->createMock(StorylineManagerService::class), $account,
        $this->createMock(UuidInterface::class), $time,
        NULL, NULL, NULL, NULL, $library, NULL, NULL, $this->createMock(ActorDefinitionMirror::class),
      ])
      ->onlyMethods(['getDraft', 'summarizeDraftStatus', 'persistedDraftStatus'])->getMock();
    $service->method('getDraft')->willReturnCallback(static function () use ($database): array {
      $row = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')->fields('d')->execute()->fetchAssoc();
      $row['payload'] = json_decode($row['draft_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      return $row;
    });
    $service->method('summarizeDraftStatus')->willReturn([]);
    $service->method('persistedDraftStatus')->willReturn([]);
    $payload = $draft['payload'];
    $payload['objects']['actors']['generation_specs'][0]['affiliations'] = [
      ['institution_id' => $institution_id, 'standing' => 'member'],
    ];
    $saved = $service->saveDraft('draft-1', 12, $payload);
    $contacts = (new \ReflectionMethod($service, 'contactAffiliations'))
      ->invoke($service, $saved['payload']['objects']['actors']['generation_specs'][0], $saved['payload']);
    $this->assertSame('village-watch', $contacts[0]['source_asset_id']);
    unset($payload['objects']['actors']['generation_specs'][0]['affiliations']);
    $service->saveDraft('draft-1', 13, $payload);
    $snapshots = $database->select('dungeoncrawler_content_storyline_draft_revisions', 'r')
      ->fields('r', ['revision'])
      ->condition('draft_id', 'draft-1')
      ->execute()
      ->fetchCol();
    $this->assertSame(['14'], array_map('strval', $snapshots));
    $this->assertSame($original, $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['character_data'])->condition('id', 42)->execute()->fetchField());
  }

  /**
   * Saving a draft resequences duplicate scene orders within each chapter.
   */
  public function testSaveDraftNormalizesSceneOrderPerChapter(): void {
    [, $draft] = $this->fixture();
    $payload = $draft['payload'];
    $payload['process_flow']['chapters'] = [
      ['chapter_id' => 'chapter-1', 'title' => 'Chapter 1', 'order' => 1],
      ['chapter_id' => 'chapter-2', 'title' => 'Chapter 2', 'order' => 2],
    ];
    $payload['process_flow']['scenes'] = [
      ['scene_id' => 'scene-a', 'chapter_id' => 'chapter-1', 'title' => 'A', 'summary' => 'A', 'order' => 2],
      ['scene_id' => 'scene-b', 'chapter_id' => 'chapter-1', 'title' => 'B', 'summary' => 'B', 'order' => 2],
      ['scene_id' => 'scene-c', 'chapter_id' => 'chapter-2', 'title' => 'C', 'summary' => 'C', 'order' => 9],
    ];
    $payload['process_flow']['journal_entries'] = [
      ['scene_id' => 'scene-a', 'chapter_id' => 'chapter-1', 'title' => 'A', 'summary' => 'A', 'order' => 2],
      ['scene_id' => 'scene-b', 'chapter_id' => 'chapter-1', 'title' => 'B', 'summary' => 'B', 'order' => 2],
      ['scene_id' => 'scene-c', 'chapter_id' => 'chapter-2', 'title' => 'C', 'summary' => 'C', 'order' => 9],
    ];

    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT, owner_uid INTEGER, revision INTEGER, status TEXT, active_storyline_key TEXT, updated_at INTEGER, draft_payload TEXT, payload_hash TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER, draft_payload TEXT, payload_hash TEXT, created_at INTEGER)');
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-1',
      'owner_uid' => 1,
      'revision' => 12,
      'status' => 'editing',
      'updated_at' => 1,
      'draft_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
      'payload_hash' => '',
    ])->execute();

    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);

    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([
        $database,
        $this->createMock(StorylineManagerService::class),
        $account,
        $this->createMock(UuidInterface::class),
        $time,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        $this->createMock(ActorDefinitionMirror::class),
      ])
      ->onlyMethods(['getDraft', 'summarizeDraftStatus', 'persistedDraftStatus'])
      ->getMock();
    $service->method('getDraft')->willReturnCallback(static function () use ($database): array {
      $row = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')->fields('d')->execute()->fetchAssoc();
      $row['payload'] = json_decode($row['draft_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      return $row;
    });
    $service->method('summarizeDraftStatus')->willReturn([]);
    $service->method('persistedDraftStatus')->willReturn([]);

    $saved = $service->saveDraft('draft-1', 12, $payload);
    $saved_scenes = $saved['payload']['process_flow']['scenes'];
    $this->assertSame(1, $saved_scenes[0]['order']);
    $this->assertSame(2, $saved_scenes[1]['order']);
    $this->assertSame(1, $saved_scenes[2]['order']);
  }

  /**
   * Saving a brand-new storyline draft must never keep a shared generic ID.
   */
  public function testSaveDraftReplacesGenericStorylineIdentityForNewDraft(): void {
    [, $draft] = $this->fixture(static function (array $draft): array {
      $draft['payload']['storyline_id'] = 'storyline';
      return $draft;
    });
    $payload = $draft['payload'];

    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT, owner_uid INTEGER, source_template_id TEXT, revision INTEGER, status TEXT, active_storyline_key TEXT, updated_at INTEGER, draft_payload TEXT, payload_hash TEXT, last_validation_run TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER, draft_payload TEXT, payload_hash TEXT, created_at INTEGER)');
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-1',
      'owner_uid' => 1,
      'source_template_id' => NULL,
      'revision' => 12,
      'status' => 'editing',
      'active_storyline_key' => hash('sha256', 'storyline'),
      'updated_at' => 1,
      'draft_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
      'payload_hash' => '',
    ])->execute();

    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);

    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([
        $database,
        $this->createMock(StorylineManagerService::class),
        $account,
        $this->createMock(UuidInterface::class),
        $time,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        $this->createMock(ActorDefinitionMirror::class),
      ])
      ->onlyMethods(['getDraft', 'summarizeDraftStatus', 'persistedDraftStatus'])
      ->getMock();
    $service->method('getDraft')->willReturnCallback(static function () use ($database): array {
      $row = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')->fields('d')->execute()->fetchAssoc();
      $row['payload'] = json_decode($row['draft_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      return $row;
    });
    $service->method('summarizeDraftStatus')->willReturn([]);
    $service->method('persistedDraftStatus')->willReturn([]);

    $saved = $service->saveDraft('draft-1', 12, $payload);
    $this->assertSame('storyline-draft-1', $saved['payload']['storyline_id']);
    $stored_key = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')
      ->fields('d', ['active_storyline_key'])
      ->condition('draft_id', 'draft-1')
      ->execute()
      ->fetchField();
    $this->assertSame(hash('sha256', 'storyline-draft-1'), $stored_key);
  }

  /**
   * Planned operations must not keep generic IDs on standalone new drafts.
   */
  public function testPlanDraftOperationsReplacesGenericStorylineIdentityForNewDraft(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['storyline_id'] = 'storyline';
      $draft['source_template_id'] = '';
      return $draft;
    });

    $plan = $service->planDraftOperations('draft-1', 12, [[
      'type' => 'set',
      'path' => '/title',
      'value' => 'Updated title',
    ]]);

    $this->assertSame('storyline-draft-1', $plan['payload']['storyline_id']);
    $id_changes = array_values(array_filter(
      $plan['changes'],
      static fn(array $change): bool => ($change['path'] ?? '') === '/storyline_id'
    ));
    $this->assertNotSame([], $id_changes);
    $this->assertSame('storyline-draft-1', $id_changes[0]['after'] ?? '');
  }

  /**
   * Selects the latest edited draft when timestamps tie.
   */
  public function testLatestDraftUsesMostRecentRevisionWhenEditsShareASecond(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (id INTEGER PRIMARY KEY, draft_id TEXT, source_template_id TEXT, published_template_id TEXT, revision INTEGER, status TEXT, active_storyline_key TEXT, draft_payload TEXT, updated_at INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (id INTEGER PRIMARY KEY, draft_id TEXT, revision INTEGER)');
    foreach ([[1, 'older-draft', 2], [2, 'newer-draft', 1]] as [$id, $draft_id, $revision]) {
      $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
        'id' => $id,
        'draft_id' => $draft_id,
        'source_template_id' => 'story',
        'revision' => $revision,
        'status' => 'editing',
        'active_storyline_key' => hash('sha256', 'story'),
        'draft_payload' => json_encode(['storyline_id' => 'story'], JSON_THROW_ON_ERROR),
        'updated_at' => 100,
      ])->execute();
    }
    $database->insert('dungeoncrawler_content_storyline_draft_revisions')->fields([
      'id' => 1,
      'draft_id' => 'newer-draft',
      'revision' => 1,
    ])->execute();
    $database->insert('dungeoncrawler_content_storyline_draft_revisions')->fields([
      'id' => 2,
      'draft_id' => 'older-draft',
      'revision' => 2,
    ])->execute();
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $account->method('hasPermission')->willReturn(TRUE);
    $storylines = $this->createMock(StorylineManagerService::class);
    $storylines->method('getTemplate')->with('story')->willReturn([
      'template_id' => 'story',
      'name' => 'Story',
      'synopsis' => '',
      'template_data' => [
        'template_id' => 'story',
        'name' => 'Story',
      ],
    ]);
    $service = new class(
      $database, $storylines, $account,
      $this->createMock(UuidInterface::class), $this->createMock(TimeInterface::class)
    ) extends StorylineAuthoringDraftService {

      /**
       * {@inheritdoc}
       */
      public function getDraftForViewing(string $draft_id): array {
        return ['draft_id' => $draft_id];
      }

      public function getDraft(string $draft_id): array {
        return ['draft_id' => $draft_id];
      }

      public function persistedDraftStatus(string $draft_id, ?string $profile = NULL): array {
        return ['draft_id' => $draft_id];
      }

    };

    $this->assertSame('older-draft', $service->findLatestDraftForTemplate('story', TRUE)['draft_id']);
    $this->assertSame('older-draft', $service->createDraft('story')['draft_id']);
    $database->update('dungeoncrawler_content_storyline_authoring_drafts')
      ->fields(['status' => 'published'])->condition('draft_id', 'older-draft')->execute();
    $this->assertSame('newer-draft', $service->findLatestDraftForTemplate('story', TRUE)['draft_id']);
    $this->assertSame('older-draft', $service->findLatestDraftForTemplate('story')['draft_id']);
    $database->update('dungeoncrawler_content_storyline_authoring_drafts')
      ->fields(['source_template_id' => NULL, 'published_template_id' => 'story', 'updated_at' => 101])
      ->condition('draft_id', 'newer-draft')->execute();
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'id' => 3,
      'draft_id' => 'standalone-draft',
      'source_template_id' => NULL,
      'published_template_id' => NULL,
      'revision' => 1,
      'status' => 'editing',
      'active_storyline_key' => hash('sha256', 'story'),
      'draft_payload' => json_encode(['storyline_id' => 'story', 'title' => 'Standalone collision'], JSON_THROW_ON_ERROR),
      'updated_at' => 102,
    ])->execute();
    $this->assertSame('newer-draft', $service->findLatestDraftForTemplate('story', TRUE)['draft_id']);
    $this->assertNull($service->findLatestDraftForTemplate('unrelated', TRUE));
  }

  /**
   * Existing portrait URLs remain valid during draft edits.
   */
  public function testDraftOperationsAcceptExistingActorPortrait(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['objects']['actors']['generation_specs'][0]['portrait_url'] = '/files/actor.png';
      return $draft;
    });
    $plan = $service->planDraftOperations('draft-1', 12, [$this->patch(['display_name' => 'Rikka'])]);
    $actor = $plan['payload']['objects']['actors']['generation_specs'][0];
    $this->assertSame('/files/actor.png', $actor['portrait_url']);
    $this->assertSame('Rikka', $actor['display_name']);
  }

  public function testAppendingSavedRelationshipUpdatesItsDirectedPairWithoutDroppingFields(): void {
    [$service, $draft] = $this->fixture();
    $append = ['type' => 'append', 'path' => '/objects/actors/relationships', 'value' => [
      'source_actor_id' => 'actor-first',
      'target_actor_id' => 'actor-second',
      'attitude' => 'helpful',
    ]];
    $plan = $service->planDraftOperations('draft-1', 12, [$append]);
    $original = $draft['payload']['objects']['actors']['relationships'][0];
    $this->assertSame([array_replace($original, ['attitude' => 'helpful'])], $plan['payload']['objects']['actors']['relationships']);
    $this->assertSame('patch', $plan['changes'][0]['type']);

    $append['value']['attitude'] = 'friendly';
    $this->assertFalse($service->planDraftOperations('draft-1', 12, [$append])['has_changes']);
    $append['value']['source_actor_id'] = 'actor-second';
    $append['value']['target_actor_id'] = 'actor-first';
    $this->assertCount(2, $service->planDraftOperations('draft-1', 12, [$append])['payload']['objects']['actors']['relationships']);
    $this->expectExceptionMessage('storyline_draft_actor_relationship_duplicate:actor-second:actor-first');
    $service->planDraftOperations('draft-1', 12, [$append, $append]);
  }

  public function testAddingAnAlreadyAttachedInstitutionPreservesItsSavedDetails(): void {
    [$service, $draft] = $this->fixture(static function (array $draft): array {
      $draft['payload']['objects']['institutions'] = [[
        'institution_id' => 'institution_organization_village-watch',
        'domain' => 'organization',
        'name' => 'Village Watch',
        'description' => 'The saved description.',
      ]];
      return $draft;
    });
    $append = ['type' => 'append', 'path' => '/objects/institutions', 'value' => [
      'domain' => 'organization', 'name' => 'Village Watch', 'description' => 'Do not replace saved details.',
    ]];
    $plan = $service->planDraftOperations('draft-1', 12, [$append]);

    $this->assertFalse($plan['has_changes']);
    $this->assertSame(12, $plan['result_revision']);
    $this->assertSame($draft['payload'], $plan['payload']);
    $this->assertSame(['Village Watch'], $plan['already_present_institutions']);
    $summary = (new AgentHarnessManagementService())->synthesizeDeterministicMutationResponse('plan_storyline_draft_operations', $plan, [], 'Storyline Builder');
    $this->assertSame("Village Watch already exists in this storyline.\nNo changes were made.", $summary['answer']);

    $mixed = $service->planDraftOperations('draft-1', 12, [$append, $this->patch(['display_name' => 'Rikka'])]);
    $this->assertSame(['Village Watch'], $mixed['already_present_institutions']);
    $this->assertSame('Rikka', $mixed['payload']['objects']['actors']['generation_specs'][0]['display_name']);

    $append['value']['invalid_field'] = TRUE;
    $this->expectException(StorylineDraftValidationException::class);
    $service->planDraftOperations('draft-1', 12, [$append]);
  }

  public function testDuplicatingANewInstitutionInOneBatchIsRejected(): void {
    [$service] = $this->fixture();
    $append = ['type' => 'append', 'path' => '/objects/institutions', 'value' => [
      'domain' => 'organization', 'name' => 'Village Watch',
    ]];
    $this->expectExceptionMessage('storyline_draft_institution_duplicate:institution_organization_village-watch');
    $service->planDraftOperations('draft-1', 12, [$append, $append]);
  }

  public function testRepeatingAnExistingRoomBindingDoesNotReplaceItsNarrative(): void {
    $room = ['room_id' => 'market-street', 'dungeon_id' => 'city', 'scene_id' => 'intro', 'chapter_id' => 'chapter-1', 'narrative' => 'Existing street description.'];
    [$service] = $this->fixture(static function (array $draft) use ($room): array {
      $draft['payload']['objects']['rooms']['generation_specs'] = [$room];
      return $draft;
    });
    $append = ['type' => 'append', 'path' => '/objects/rooms/generation_specs', 'value' => ['narrative' => 'A reworded street description.'] + $room];
    $plan = $service->planDraftOperations('draft-1', 12, [$append, $this->patch(['display_name' => 'Rikka'])]);
    $this->assertSame([$room], $plan['payload']['objects']['rooms']['generation_specs']);
    $this->assertCount(1, $plan['changes']);
    $this->assertSame('Rikka', $plan['payload']['objects']['actors']['generation_specs'][0]['display_name']);
  }

  /**
   * Every materialized scene needs a district or nonempty room reference.
   */
  public function testSceneRoomAssignmentsAreValidated(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'roomSceneFindings');
    $payload = [
      'process_flow' => ['scenes' => [
        ['scene_id' => 'assigned', 'title' => 'Assigned'],
        ['scene_id' => 'missing', 'title' => 'Missing'],
        ['scene_id' => 'blank', 'title' => 'Blank'],
      ]],
      'objects' => ['rooms' => ['generation_specs' => [
        ['room_id' => 'room-a', 'scene_id' => 'assigned'],
        ['room_id' => 'room-b', 'scene_id' => 'unknown'],
      ]]],
    ];
    $definition = ['chapters' => [['scenes' => [
      ['scene_id' => 'assigned', 'asset_references' => [['asset_type' => 'Room', 'asset_id' => 'room-a']]],
      ['scene_id' => 'missing', 'asset_references' => [['asset_type' => 'actor', 'asset_id' => 'actor-a']]],
      ['scene_id' => 'blank', 'asset_references' => [['asset_type' => 'room', 'asset_id' => ' ']]],
    ]]]];

    $findings = $method->invoke(NULL, $payload, $definition);
    $this->assertSame(['room_scene_unknown', 'scene_location_missing', 'scene_location_missing'], array_column($findings, 'code'));
    $this->assertSame(['unknown', 'missing', 'blank'], array_column($findings, 'scene_id'));
    $this->assertSame(['error', 'error', 'error'], array_column($findings, 'severity'));

    $definition['chapters'][0]['scenes'][1]['asset_references'][] = ['asset_type' => 'room', 'asset_id' => 'room-b'];
    $definition['chapters'][0]['scenes'][2]['asset_references'][] = ['asset_type' => 'district', 'asset_id' => 'district-a'];
    $payload['objects']['rooms']['generation_specs'][1]['scene_id'] = 'missing';
    $this->assertSame([], $method->invoke(NULL, $payload, $definition));
  }

  /**
   * Scene room lists and room bindings both project into the validation input.
   */
  public function testSceneRoomValidationUsesMaterializedAssignments(): void {
    [$service, $draft] = $this->fixture();
    $payload = $draft['payload'];
    $payload['process_flow']['chapters'] = [
      ['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1'],
    ];
    $payload['process_flow']['scenes'] = [
      ['chapter_id' => 'chapter-1', 'scene_id' => 'direct', 'order' => 1, 'title' => 'Direct', 'room_ids' => 'hall'],
      ['chapter_id' => 'chapter-1', 'scene_id' => 'bound', 'order' => 2, 'title' => 'Bound'],
      ['chapter_id' => 'chapter-1', 'scene_id' => 'unassigned', 'order' => 3, 'title' => 'Unassigned'],
    ];
    $payload['objects']['dungeons']['generation_specs'] = [
      ['dungeon_id' => 'district-a'],
    ];
    $payload['objects']['rooms']['generation_specs'] = [
      ['room_id' => 'cave', 'scene_id' => 'bound'],
    ];
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn([
      'rooms' => [['room_id' => 'hall', 'dungeon_id' => 'district-a']],
      'resolved' => [['room_id' => 'hall', 'dungeon_id' => 'district-a']],
      'unresolved' => [],
    ]);
    $manager_property = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager');
    $manager_property->setAccessible(TRUE);
    $manager_property->setValue($service, $manager);
    $builder = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $definition = $builder->invoke($service, $payload);
    $direct_refs = $definition['chapters'][0]['scenes'][0]['asset_references'] ?? [];
    $direct_room_refs = array_values(array_filter(
      $direct_refs,
      static fn(array $reference): bool => ($reference['asset_type'] ?? '') === 'room'
    ));
    $this->assertSame('hall', $direct_room_refs[0]['asset_id'] ?? NULL);
    $this->assertSame('district-a', $direct_room_refs[0]['link_data']['district_id'] ?? NULL);
    foreach ($definition['chapters'][0]['scenes'] as &$scene) {
      if (($scene['scene_id'] ?? '') === 'unassigned') {
        $scene['asset_references'] = [];
      }
    }
    unset($scene);
    $findings = (new \ReflectionMethod($service, 'roomSceneFindings'))->invoke(NULL, $payload, $definition);

    $this->assertSame(['unassigned'], array_column($findings, 'scene_id'));
    $this->assertSame(['scene_location_missing'], array_column($findings, 'code'));
  }

  public function testBlankDraftIgnoresSyntheticFallbackSceneLocation(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'roomSceneFindings');
    $payload = [
      'process_flow' => ['scenes' => []],
      'objects' => ['rooms' => ['generation_specs' => []]],
    ];
    $definition = [
      'chapters' => [[
        'scenes' => [[
          'scene_id' => 'synthetic-opening-scene',
          'asset_references' => [],
        ]],
      ]],
      'asset_references' => [],
    ];

    $this->assertSame([], $method->invoke(NULL, $payload, $definition));
  }

  public function testChapterDistrictLocatesScenesWithoutRoomGroupings(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'roomSceneFindings');
    $payload = [
      'process_flow' => ['scenes' => [['scene_id' => 'opening', 'title' => 'Opening']]],
      'objects' => ['rooms' => ['generation_specs' => []]],
    ];
    $definition = ['chapters' => [[
      'chapter_id' => 'chapter-1',
      'asset_references' => [],
      'scenes' => [['scene_id' => 'opening', 'asset_references' => []]],
    ]], 'asset_references' => [[
      'asset_type' => 'district',
      'asset_id' => 'rocks',
      'chapter_id' => 'chapter-1',
      'scene_id' => '',
    ]]];

    $this->assertSame([], $method->invoke(NULL, $payload, $definition));
  }

  public function testOnlyOptionalProgressDeferralsCanCarryValidationForward(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'isProgressDeferralOnly');
    $check = StorylineAuthoringDraftService::deferrableProgressChecks()[0];
    $institution_checks = ['content_institution_seats', 'content_institution_leaders'];
    $this->assertContains($institution_checks[0], StorylineAuthoringDraftService::deferrableProgressChecks());
    $this->assertContains($institution_checks[1], StorylineAuthoringDraftService::deferrableProgressChecks());

    $this->assertTrue($method->invoke(NULL, [[
      'type' => 'set',
      'path' => '/process_flow/narrative_architecture/deferred_checks',
      'value' => array_merge([$check], $institution_checks),
    ]]));
    $this->assertFalse($method->invoke(NULL, [[
      'type' => 'set',
      'path' => '/process_flow/narrative_architecture/deferred_checks',
      'value' => ['scene_room_missing'],
    ]]));
    $this->assertFalse($method->invoke(NULL, [[
      'type' => 'set',
      'path' => '/title',
      'value' => 'Changed title',
    ]]));
  }

  public function testDeferrableCheckLabelsMatchSchemaEnumExactly(): void {
    $labels = StorylineAuthoringDraftService::deferrableCheckLabels();
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/storyline_authoring_draft.schema.json'), TRUE);
    $enum = $schema['$defs']['narrative_architecture']['properties']['deferred_checks']['items']['enum'] ?? [];
    $this->assertEqualsCanonicalizing($enum, array_keys($labels));
    $this->assertSame(count($enum), count($labels));
    $this->assertSame(count($enum), count(array_unique($labels)));
    foreach ($labels as $label) {
      $this->assertNotSame('', trim($label));
    }
  }

  public function testDeferredCheckFiltersPlainLanguageFlowAndDefinitionFindings(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'filterDeferredFindings');
    $flow_message = 'Choice "Find the path" is missing its trigger source.';
    $definition_message = 'The storyline synopsis is required.';
    $stages = [
      'questline_progression' => [
        'errors' => [$flow_message, 'An unrelated objective problem remains.'],
        'warnings' => [],
        'findings' => [
          ['severity' => 'error', 'code' => 'choice_trigger_source_missing', 'message' => $flow_message],
          ['severity' => 'error', 'code' => 'other', 'message' => 'An unrelated objective problem remains.'],
        ],
        'error_count' => 2,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
      'definition_completeness' => [
        'errors' => [$definition_message],
        'warnings' => [],
        'findings' => [
          ['severity' => 'error', 'code' => 'definition_synopsis_missing', 'message' => $definition_message],
        ],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
    ];

    $filtered = $method->invoke(NULL, $stages, [
      'flow_branch_triggers' => TRUE,
      'definition_synopsis' => TRUE,
    ]);

    $this->assertSame(['An unrelated objective problem remains.'], $filtered['questline_progression']['errors']);
    $this->assertCount(1, $filtered['questline_progression']['findings']);
    $this->assertSame(1, $filtered['questline_progression']['error_count']);
    $this->assertFalse($filtered['questline_progression']['valid']);
    $this->assertSame([], $filtered['definition_completeness']['errors']);
    $this->assertSame([], $filtered['definition_completeness']['findings']);
    $this->assertSame(0, $filtered['definition_completeness']['error_count']);
    $this->assertTrue($filtered['definition_completeness']['valid']);
  }

  public function testDeferringSceneLinkCheckClearsPlainLanguageSceneFindings(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'filterDeferredFindings');
    $message = 'Scene "Scene One" is not linked to a district. Link it to an existing district, or create a new district for it.';
    $filtered = $method->invoke(NULL, [
      'world_placement' => [
        'errors' => [$message],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => 'scene_location_missing',
          'scene_id' => 'scene-one',
          'message' => $message,
        ]],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
    ], ['content_scene_district_links' => TRUE]);

    $this->assertSame([], $filtered['world_placement']['errors']);
    $this->assertSame([], $filtered['world_placement']['findings']);
    $this->assertSame(0, $filtered['world_placement']['error_count']);
    $this->assertTrue($filtered['world_placement']['valid']);
  }

  public function testDeferredCheckFiltersPrefixedValidationCodeWithoutFindingCode(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'filterDeferredFindings');
    $message = '[DCV_NAV_ENTRY_DISTRICT_MISSING] Navigation entry must name an existing district.';
    $filtered = $method->invoke(NULL, [
      'cross_references' => [
        'errors' => [$message, 'The cast reference is missing.'],
        'warnings' => [],
        'findings' => [
          ['severity' => 'error', 'code' => '', 'message' => $message],
          ['severity' => 'error', 'code' => 'other', 'message' => 'The cast reference is missing.'],
        ],
        'error_count' => 2,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
    ], ['world_district_placement' => TRUE]);

    $this->assertSame(['The cast reference is missing.'], $filtered['cross_references']['errors']);
    $this->assertCount(1, $filtered['cross_references']['findings']);
    $this->assertSame('other', $filtered['cross_references']['findings'][0]['code']);
    $this->assertSame(1, $filtered['cross_references']['error_count']);
    $this->assertFalse($filtered['cross_references']['valid']);
  }

  public function testDeferredCheckFiltersRawObjectiveItemAndQuestCodeMappings(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'filterDeferredFindings');
    $stages = [
      'questline_progression' => [
        'errors' => ['Objective has no actor or target.'],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => 'objective_actor_spec_missing',
          'message' => 'Objective has no actor or target.',
        ]],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
      'items' => [
        'errors' => ['Item use is not referenced.'],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => 'item_flow_use_missing',
          'message' => 'Item use is not referenced.',
        ]],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
      'narrative_analysis' => [
        'errors' => ['Quest metadata defaulted.'],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => 'quest_metadata_default_used',
          'message' => 'Quest metadata defaulted.',
        ]],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
    ];

    $filtered = $method->invoke(NULL, $stages, [
      'flow_objective_actions' => TRUE,
      'content_items' => TRUE,
      'flow_validation' => TRUE,
    ]);

    foreach (['questline_progression', 'items', 'narrative_analysis'] as $stage_key) {
      $this->assertSame([], $filtered[$stage_key]['errors']);
      $this->assertSame([], $filtered[$stage_key]['findings']);
      $this->assertSame(0, $filtered[$stage_key]['error_count']);
      $this->assertTrue($filtered[$stage_key]['valid']);
    }
  }

  public function testStageBasedDeferralClearsCodelessFindings(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'filterDeferredFindings');
    $filtered = $method->invoke(NULL, [
      'cross_references' => [
        'errors' => ['Chapter reference is missing.'],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => '',
          'message' => 'Chapter reference is missing.',
        ]],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
      'district_contracts' => [
        'errors' => ['Scene "opening" is not linked to a district.'],
        'warnings' => [],
        'findings' => [[
          'severity' => 'error',
          'code' => '',
          'message' => 'Scene "opening" is not linked to a district.',
        ]],
        'error_count' => 1,
        'warning_count' => 0,
        'valid' => FALSE,
      ],
    ], [
      'definition_chapter' => TRUE,
      'content_scene_district_links' => TRUE,
    ]);

    $this->assertSame([], $filtered['cross_references']['errors']);
    $this->assertSame([], $filtered['cross_references']['findings']);
    $this->assertTrue($filtered['cross_references']['valid']);
    $this->assertSame([], $filtered['district_contracts']['errors']);
    $this->assertSame([], $filtered['district_contracts']['findings']);
    $this->assertTrue($filtered['district_contracts']['valid']);
  }

  public function testProgressDeferralLabelsNormalizeToCanonicalCheckIds(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'normalizeProgressDeferralOperations');
    $operations = [[
      'type' => 'set',
      'path' => '/process_flow/narrative_architecture/deferred_checks',
      'value' => [
        'At least one conflict',
        'Inciting incident',
        'Mentor or guide',
        'Scene district links',
        'Branch triggers',
        'Canonical validation',
        'At least one conflict',
      ],
    ]];

    $normalized = $method->invoke(NULL, $operations);

    $this->assertSame([
      'content_conflicts',
      'narrative_beat_inciting_incident',
      'adventure_requirement_mentor_guide',
      'content_scene_district_links',
      'flow_branch_triggers',
      'canonical_validation',
    ], $normalized[0]['value']);
  }

  public function testGeneratedLaunchSourcePersistsInCanonicalStorylineMetadata(): void {
    [$service, $draft] = $this->fixture();
    $draft['payload']['launch_source'] = [
      'kind' => 'forest_cave',
      'world_id' => 'Forseti',
      'district_h3' => '8a2a134d4497fff',
      'seed' => 'forest-frontier',
      'party_level' => 1,
      'population_rule' => 'party_level_1_5_seeded_0_75_to_5',
      'vertical_rule' => 'paired_below',
    ];

    $validate = new \ReflectionMethod($service, 'assertDraftPayloadValid');
    $validate->invoke($service, $draft['payload']);
    $build = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $template = $build->invoke($service, $draft['payload']);

    $this->assertSame(
      $draft['payload']['launch_source'],
      $template['metadata']['launch_source'],
    );
  }

  public function testCleanDraftObjectsArePendingPublicationNotWarnings(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftPendingPublication');
    $item_warning = '[entity_type_contracts:item] asset_references[1] (new-item): referenced item is missing from canonical registry.';
    $actor_warning = '[entity_type_contracts:npc] asset_references[0] (actor-1): referenced NPC-like entity was not found in canonical character templates or registry.';
    $district_warning = '[entity_type_contracts:district] asset_references[2] (new-district): referenced district is missing from canonical district storage.';
    [$pending, $messages] = $method->invoke(NULL, [
      'objects' => [
        'actors' => ['generation_specs' => [['actor_id' => 'actor-1']]],
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'new-district']]],
        'items' => ['generation_specs' => [['item_id' => 'new-item']]],
        'rooms' => ['generation_specs' => []],
      ],
    ], [
      'entity_type_contracts' => [
        'errors' => [$actor_warning, $item_warning, $district_warning],
      ],
      'actor_character_sheets' => [
        'errors' => ['Actor "actor-1" has no linked character sheet.'],
      ],
      'district_room_validation' => [
        'errors' => ['District "new-district" is not validation-clean.'],
      ],
    ], '');

    $this->assertSame([[
      'entity_type' => 'item',
      'entity_id' => 'new-item',
      'message' => 'New item (item) is authored and pending canonical publication.',
    ]], $pending);
    $this->assertSame([$item_warning => TRUE], $messages);
  }

  public function testPendingItemBlocksItemsFrameworkFromFullCompletion(): void {
    $item_id = 'draft-1-item-rocks';
    [$service] = $this->fixture(static function (array $draft) use ($item_id): array {
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['items']['generation_specs'] = [[
        'item_id' => $item_id,
        'purpose' => 'A collectible rock. The quest requires 7.',
      ]];
      return $draft;
    });
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 0,
      'warning_count' => 0,
      'pending_publication' => [[
        'entity_type' => 'item',
        'entity_id' => $item_id,
        'message' => 'A collectible rock. The quest requires 7 (item) is authored and pending canonical publication.',
      ]],
      'stages' => [],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $stage = array_column($state['stages'], NULL, 'stage')[7];
    $this->assertSame(63, $stage['completion_percent']);
    $this->assertFalse($stage['complete']);
    $this->assertSame(2, $stage['complete_checks']);
    $this->assertSame(4, $stage['total_checks']);
    $this->assertSame(0, $stage['metrics']['canonical_items']);
    $this->assertSame(1, $stage['metrics']['pending_items']);
    $this->assertSame('0/1', $stage['metrics']['items_validated']);
    $check = array_column($state['checklist'], NULL, 'id')['content_items_canonical'];
    $this->assertFalse($check['complete']);
    $this->assertSame('0/1', $check['detail']);
    $this->assertContains('Every item is created canonically and attached', $state['missing_content']);
    $this->assertSame(50, $state['hierarchy']['group_completion_percent']['items']);
    $this->assertFalse($state['hierarchy']['items'][0]['valid']);
  }

  public function testHierarchyRecordsTaskDependenciesOnPendingItems(): void {
    $item_id = 'draft-1-item-rocks';
    [$service] = $this->fixture(static function (array $draft) use ($item_id): array {
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['items']['generation_specs'] = [[
        'item_id' => $item_id,
        'purpose' => 'A collectible rock. The quest requires 7.',
        'quest_id' => 'task-rocks',
      ]];
      $draft['payload']['process_flow']['tasks'] = [[
        'task_id' => 'task-rocks',
        'status' => 'available',
        'goal_text' => 'Collect all 7 rocks',
      ]];
      $draft['payload']['process_flow']['objectives'] = [[
        'objective_id' => 'objective-collect-rocks',
        'task_id' => 'task-rocks',
        'type' => 'collect',
        'item' => $item_id,
        'required' => '7',
        'description' => 'Collect all 7 rocks',
      ]];
      return $draft;
    });
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 0,
      'warning_count' => 0,
      'pending_publication' => [[
        'entity_type' => 'item',
        'entity_id' => $item_id,
        'message' => 'A collectible rock. The quest requires 7 (item) is authored and pending canonical publication.',
      ]],
      'stages' => [],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $row = $state['hierarchy']['items'][0];
    $this->assertTrue($row['pending_publication']);
    $this->assertTrue($row['dependent']);
    $this->assertSame(7, $row['required_count']);
    $this->assertSame('task-rocks', $row['quest_id']);
    $this->assertSame('A collectible rock. The quest requires 7.', $row['purpose']);
    $required_by = array_column($row['required_by'], NULL, 'source');
    $this->assertSame($item_id, $required_by['objective']['item'] ?? NULL);
    $this->assertSame('task-rocks', $required_by['objective']['task_id']);
    $this->assertSame('objective-collect-rocks', $required_by['objective']['objective_id']);
    $this->assertSame('7', $required_by['objective']['required']);
    $this->assertSame('task-rocks', $required_by['quest']['task_id']);
  }

  public function testHierarchyMarksIndependentPendingItemAsNotDependent(): void {
    $item_id = 'draft-1-item-trinket';
    [$service] = $this->fixture(static function (array $draft) use ($item_id): array {
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['items']['generation_specs'] = [[
        'item_id' => $item_id,
        'purpose' => 'A flavour trinket.',
      ]];
      return $draft;
    });
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 0,
      'warning_count' => 0,
      'pending_publication' => [],
      'stages' => [],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $row = $state['hierarchy']['items'][0];
    $this->assertFalse($row['dependent']);
    $this->assertSame([], $row['required_by']);
    $this->assertSame(0, $row['required_count']);
  }

  public function testStageFiveIgnoresPendingItemHierarchyAverage(): void {
    $item_id = 'draft-1-item-rocks';
    [$service] = $this->fixture(static function (array $draft) use ($item_id): array {
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['dungeons']['generation_specs'] = [
        ['dungeon_id' => 'rocks', 'chapter_id' => 'chapter-1', 'purpose' => 'Primary site'],
        ['dungeon_id' => 'rocks-lower', 'chapter_id' => 'chapter-1', 'purpose' => 'Optional site', 'optional' => TRUE],
      ];
      $draft['payload']['objects']['items']['generation_specs'] = [[
        'item_id' => $item_id,
        'purpose' => 'A collectible rock. The quest requires 7.',
      ]];
      return $draft;
    });
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 0,
      'warning_count' => 0,
      'pending_publication' => [[
        'entity_type' => 'item',
        'entity_id' => $item_id,
        'message' => 'A collectible rock. The quest requires 7 (item) is authored and pending canonical publication.',
      ]],
      'stages' => [],
      'hierarchy' => [
        'valid' => TRUE,
        'completion_percent' => 75,
        'group_completion_percent' => ['dungeons' => 100, 'items' => 50],
        'dungeons' => [
          ['dungeon_id' => 'rocks', 'required' => TRUE, 'valid' => TRUE, 'canonical_valid' => TRUE, 'source' => 'published', 'completion_percent' => 100],
          ['dungeon_id' => 'rocks-lower', 'required' => FALSE, 'valid' => TRUE, 'canonical_valid' => TRUE, 'source' => 'published', 'completion_percent' => 100],
        ],
        'rooms' => [],
        'unique_rooms' => [],
        'items' => [[
          'item_id' => $item_id,
          'completion_percent' => 50,
          'valid' => FALSE,
          'pending_publication' => TRUE,
        ]],
      ],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $stages = array_column($state['stages'], NULL, 'stage');
    $this->assertSame(75, $state['hierarchy']['completion_percent']);
    $this->assertSame(100, $stages[5]['completion_percent']);
    $this->assertTrue($stages[5]['complete']);
    $this->assertSame(7, $stages[5]['complete_checks']);
    $this->assertSame(7, $stages[5]['total_checks']);
    $this->assertSame(2, $stages[5]['metrics']['dungeons']);
    $this->assertSame(63, $stages[7]['completion_percent']);
    $this->assertFalse($stages[7]['complete']);
  }

  public function testStageFiveUsesPinnedRoomStatusesFromDistrict(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['dungeons']['generation_specs'] = [
        ['dungeon_id' => 'rocks', 'chapter_id' => 'chapter-1', 'purpose' => 'Primary site'],
      ];
      $draft['payload']['objects']['rooms']['generation_specs'] = [[
        'room_id' => 'room-ground',
        'dungeon_id' => 'rocks',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
      ]];
      return $draft;
    }, NULL, ['dungeonHierarchyStatus', 'roomHierarchyStatus']);
    $service->method('dungeonHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'dungeon_id' => $id,
      'name' => 'Rocks',
      'valid' => TRUE,
      'canonical_valid' => TRUE,
      'completion_percent' => 100,
      'source' => 'published',
      'findings' => [],
      'rooms' => [[
        'room_id' => 'room-ground',
        'name' => 'District Ground',
        'valid' => TRUE,
        'completion_percent' => 100,
        'source' => 'pinned_version',
        'error_count' => 0,
        'warning_count' => 1,
      ]],
    ]);
    $service->method('roomHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'room_id' => $id,
      'name' => 'District Ground',
      'valid' => TRUE,
      'canonical_valid' => TRUE,
      'completion_percent' => 87,
      'source' => 'active_draft',
      'error_count' => 0,
      'warning_count' => 1,
      'findings' => [],
    ]);
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 0,
      'warning_count' => 0,
      'pending_publication' => [],
      'stages' => [],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $room = $state['hierarchy']['unique_rooms'][0];
    $this->assertSame('pinned_version', $room['source']);
    $this->assertSame(100, $room['completion_percent']);
    $this->assertTrue($room['canonical_valid']);
    $stages = array_column($state['stages'], NULL, 'stage');
    $this->assertSame(100, $stages[5]['completion_percent']);
    $this->assertTrue($stages[5]['complete']);
    $this->assertSame('100%', $stages[5]['metrics']['districts_published']);
    $this->assertSame('100%', $stages[5]['metrics']['rooms_published']);
  }

  public function testCanonicalItemCompletesItemsFramework(): void {
    $item_id = 'draft-1-item-rocks';
    [$service] = $this->fixture(static function (array $draft) use ($item_id): array {
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['items']['generation_specs'] = [[
        'item_id' => $item_id,
        'purpose' => 'A collectible rock. The quest requires 7.',
      ]];
      return $draft;
    });
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 0,
      'warning_count' => 0,
      'pending_publication' => [],
      'stages' => [],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $stage = array_column($state['stages'], NULL, 'stage')[7];
    $this->assertSame(100, $stage['completion_percent']);
    $this->assertTrue($stage['complete']);
    $this->assertSame(4, $stage['complete_checks']);
    $this->assertSame(4, $stage['total_checks']);
    $this->assertSame(1, $stage['metrics']['canonical_items']);
    $this->assertSame(0, $stage['metrics']['pending_items']);
    $this->assertSame('1/1', $stage['metrics']['items_validated']);
    $this->assertTrue(array_column($state['checklist'], NULL, 'id')['content_items_canonical']['complete']);
    $this->assertNotContains('Every item is created canonically and attached', $state['missing_content']);
  }

  public function testCanonicalItemValidationFailureBlocksItemAndStageSevenCompletion(): void {
    $flow = $this->taskObjectiveFlow();
    $objects = $this->taskObjectiveObjects();
    $objects['items']['generation_specs'][0]['quest_id'] = 'task-rock';
    [$service] = $this->fixture(function (array $draft) use ($flow, $objects): array {
      $draft['payload']['process_flow'] = $flow;
      $draft['payload']['objects']['actors']['generation_specs'] = [];
      $draft['payload']['objects']['actors']['relationships'] = [];
      $draft['payload']['objects']['items'] = $objects['items'];
      return $draft;
    });
    $definitions = $this->validatedItemDefinitions([
      'item-rock' => [
        'schema_version' => '1.0.0',
        'item_id' => 'item-rock',
        'name' => 'Rock',
        'description' => 'A plain rock.',
      ],
    ]);
    $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'definitions');
    $property->setAccessible(TRUE);
    $property->setValue($service, $definitions);
    $state = $service->summarizeDraftState($service->getDraft('draft-1'), [
      'valid' => FALSE,
      'profile' => 'editing',
      'error_count' => 1,
      'warning_count' => 0,
      'pending_publication' => [],
      'stages' => [],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ]);
    $hierarchy_item = $state['hierarchy']['items'][0];
    $checks = array_column($hierarchy_item['validation_checks'], NULL, 'check_id');
    $this->assertSame('item-rock', $hierarchy_item['item_id']);
    $this->assertSame(80, $hierarchy_item['completion_percent']);
    $this->assertFalse($hierarchy_item['valid']);
    $this->assertSame('fail', $checks['validation:item:item-rock']['state']);
    $this->assertTrue($checks['validation:item:item-rock']['blocks_publish']);
    $this->assertSame('storyline_item_validation_invalid', $checks['validation:item:item-rock']['finding_code']);
    $this->assertSame('draft_operation', $checks['validation:item:item-rock']['route']);
    $this->assertStringContainsString('Location (exactly one of three): None set', $checks['validation:item:item-rock']['detail']);
    $findings = array_values(array_filter(
      $state['hierarchy']['findings'],
      static fn(array $finding): bool => $finding['code'] === 'storyline_item_validation_invalid',
    ));
    $this->assertCount(1, $findings);
    $this->assertSame('item-rock', $findings[0]['entity_id']);
    $this->assertFalse($state['hierarchy']['valid']);
    $this->assertSame(80, $state['hierarchy']['group_completion_percent']['items']);
    $stage = array_column($state['stages'], NULL, 'stage')[7];
    $this->assertSame(4, $stage['total_checks']);
    $this->assertFalse($stage['complete']);
    $this->assertLessThan(100, $stage['completion_percent']);
    $this->assertSame('0/1', $stage['metrics']['items_validated']);
    $this->assertLessThan(100, $state['completion_percent']);
  }

  public function testCanonicalItemValidationPassesWithPlacement(): void {
    [$service] = $this->fixture();
    $objects = $this->taskObjectiveObjects();
    $objects['items']['generation_specs'][0]['quest_id'] = 'task-rock';
    $definitions = $this->validatedItemDefinitions([
      'item-rock' => [
        'schema_version' => '1.0.0',
        'item_id' => 'item-rock',
        'name' => 'Rock',
        'description' => 'A plain rock.',
        'storyline_id' => 'original-story',
        'storyline_location_h3' => '8928308280fffff',
      ],
    ]);
    $hierarchy = $this->taskObjectiveHierarchy($service, $definitions, $this->taskObjectiveFlow(), $objects);
    $item = $hierarchy['items'][0];
    $checks = array_column($item['validation_checks'], NULL, 'check_id');
    $this->assertSame(100, $item['completion_percent']);
    $this->assertTrue($item['valid']);
    $this->assertSame('pass', $checks['validation:item:item-rock']['state']);
    $this->assertSame('pass', $checks['flow:item:item-rock']['state']);
    $this->assertSame('5/5', $checks['validation:item:item-rock']['evidence']['checks_passed'] . '/' . $checks['validation:item:item-rock']['evidence']['total_checks']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testCanonicalItemValidationQuarantineBlocksItem(): void {
    [$service] = $this->fixture();
    $objects = $this->taskObjectiveObjects();
    $definitions = $this->validatedItemDefinitions([], [], TRUE);
    $hierarchy = $this->taskObjectiveHierarchy($service, $definitions, $this->taskObjectiveFlow(), $objects);
    $item = $hierarchy['items'][0];
    $checks = array_column($item['validation_checks'], NULL, 'check_id');
    $this->assertSame(0, $item['completion_percent']);
    $this->assertFalse($item['valid']);
    $this->assertSame('fail', $checks['validation:item:item-rock']['state']);
    $this->assertTrue($checks['validation:item:item-rock']['blocks_publish']);
    $this->assertSame('storyline_item_validation_invalid', $checks['validation:item:item-rock']['finding_code']);
    $findings = array_values(array_filter(
      $hierarchy['findings'],
      static fn(array $finding): bool => $finding['code'] === 'storyline_item_validation_invalid',
    ));
    $this->assertCount(1, $findings);
    $this->assertStringContainsString('quarantined', $findings[0]['message']);
  }

  public function testItemFlowResolvesRequiredProcessFlowItem(): void {
    [$service] = $this->fixture();
    $hierarchy = $this->taskObjectiveHierarchy(
      $service,
      $this->activeTaskDefinitions(),
      $this->taskObjectiveFlow(),
      $this->taskObjectiveObjects(),
    );

    $item = $hierarchy['items'][0];
    $checks = array_column($item['validation_checks'], NULL, 'check_id');
    $this->assertSame('item-rock', $item['item_id']);
    $this->assertSame(100, $item['completion_percent']);
    $this->assertTrue($item['valid']);
    $this->assertTrue($item['item_flow']['required']);
    $this->assertSame('pass', $item['item_flow']['state']);
    $this->assertSame('pass', $checks['flow:item:item-rock']['state']);
    $this->assertFalse($checks['flow:item:item-rock']['blocks_publish']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testItemFlowMarksOptionalUnusedItemNotApplicable(): void {
    [$service] = $this->fixture();
    $hierarchy = $this->taskObjectiveHierarchy(
      $service,
      $this->activeTaskDefinitions(),
      [],
      ['items' => ['generation_specs' => [
        ['item_id' => 'item-extra', 'purpose' => 'Optional flavour item.'],
      ]]],
    );

    $item = $hierarchy['items'][0];
    $checks = array_column($item['validation_checks'], NULL, 'check_id');
    $this->assertSame('item-extra', $item['item_id']);
    $this->assertSame(100, $item['completion_percent']);
    $this->assertTrue($item['valid']);
    $this->assertFalse($item['item_flow']['required']);
    $this->assertSame('na', $item['item_flow']['state']);
    $this->assertFalse($checks['flow:item:item-extra']['counts_toward_completion']);
    $this->assertSame('na', $checks['flow:item:item-extra']['state']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testItemFlowFailsRequiredItemWithoutReachableAcquisitionPath(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['objectives'][0]['runtime_spawn'] = FALSE;
    $objects = ['items' => ['generation_specs' => [
      ['item_id' => 'item-rock', 'purpose' => 'Quest item'],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $objects);

    $item = $hierarchy['items'][0];
    $checks = array_column($item['validation_checks'], NULL, 'check_id');
    $this->assertSame(0, $item['completion_percent']);
    $this->assertFalse($item['valid']);
    $this->assertSame('fail', $item['item_flow']['state']);
    $this->assertSame('creative', $item['item_flow']['resolution']);
    $this->assertSame('fail', $checks['flow:item:item-rock']['state']);
    $this->assertTrue($checks['flow:item:item-rock']['blocks_publish']);
    $this->assertSame('storyline_item_flow_invalid', $checks['flow:item:item-rock']['finding_code']);
    $this->assertSame('draft_operation', $checks['flow:item:item-rock']['route']);
    $issue_codes = array_column($item['item_flow']['issues'], 'code');
    $this->assertContains('item_flow_acquisition_missing', $issue_codes);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_item_flow_invalid'));
    $this->assertCount(1, $findings);
    $this->assertSame('item', $findings[0]['entity_type']);
    $this->assertSame('item-rock', $findings[0]['entity_id']);
    $this->assertSame('creative', $findings[0]['resolution']);
  }

  public function testItemFlowFailsSupplyShortfall(): void {
    [$service] = $this->fixture();
    $objects = ['items' => ['generation_specs' => [
      ['item_id' => 'item-rock', 'quantity' => 2, 'purpose' => 'Quest item'],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $objects);

    $item = $hierarchy['items'][0];
    $this->assertSame('fail', $item['item_flow']['state']);
    $this->assertSame('shortfall', $item['item_flow']['supply']['status']);
    $this->assertSame(2, $item['item_flow']['supply']['known_supply']);
    $this->assertSame(7, $item['item_flow']['supply']['demand']);
    $this->assertContains('item_flow_supply_shortfall', array_column($item['item_flow']['issues'], 'code'));
    $this->assertSame('creative', $item['item_flow']['resolution']);
    $this->assertSame(0, $item['completion_percent']);
    $this->assertFalse($item['valid']);
  }

  public function testItemFlowFailsChapterMismatchAsAutomated(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['chapters'][] = ['chapter_id' => 'chapter-two', 'title' => 'Chapter Two', 'order' => 2];
    $objects = ['items' => ['generation_specs' => [
      [
        'item_id' => 'item-rock',
        'quantity' => 10,
        'purpose' => 'Quest item',
        'scene_id' => 'scene-one',
        'chapter_id' => 'chapter-two',
      ],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $objects);

    $item = $hierarchy['items'][0];
    $this->assertSame('fail', $item['item_flow']['state']);
    $this->assertSame('automated', $item['item_flow']['resolution']);
    $this->assertContains('item_flow_chapter_mismatch', array_column($item['item_flow']['issues'], 'code'));
    $this->assertSame(0, $item['completion_percent']);
    $this->assertFalse($item['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_id'] === 'item-rock'));
    $this->assertCount(1, $findings);
    $this->assertSame('automated', $findings[0]['resolution']);
  }

  public function testItemFlowFailsSceneBindingWithoutReachableRoom(): void {
    [$service] = $this->fixture();
    $objects = ['items' => ['generation_specs' => [
      [
        'item_id' => 'item-rock',
        'quantity' => 10,
        'purpose' => 'Quest item',
        'scene_id' => 'scene-one',
      ],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $objects);

    $item = $hierarchy['items'][0];
    $this->assertSame('fail', $item['item_flow']['state']);
    $this->assertFalse($item['item_flow']['spatial']['resolved']);
    $this->assertContains('item_placement_missing', array_column($item['item_flow']['issues'], 'code'));
    $this->assertSame(0, $item['completion_percent']);
    $this->assertFalse($item['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_id'] === 'item-rock'));
    $this->assertCount(1, $findings);
    $this->assertSame('item_placement_missing', $findings[0]['code']);
    $this->assertSame('automated', $findings[0]['resolution']);
  }

  public function testItemFlowFailsUnknownPlacementLocation(): void {
    [$service] = $this->fixture();
    $objects = ['items' => ['generation_specs' => [
      [
        'item_id' => 'item-rock',
        'quantity' => 10,
        'purpose' => 'Quest item',
        'scene_id' => 'scene-one',
        'room_id' => 'missing-room',
      ],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $objects);

    $item = $hierarchy['items'][0];
    $this->assertSame('fail', $item['item_flow']['state']);
    $this->assertSame('automated', $item['item_flow']['resolution']);
    $this->assertContains('item_placement_unknown', array_column($item['item_flow']['issues'], 'code'));
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_id'] === 'item-rock'));
    $this->assertCount(1, $findings);
    $this->assertSame('item_placement_unknown', $findings[0]['code']);
  }

  public function testItemFlowFailsDanglingQuestBinding(): void {
    [$service] = $this->fixture();
    $objects = ['items' => ['generation_specs' => [
      [
        'item_id' => 'item-rock',
        'quantity' => 10,
        'purpose' => 'Quest item',
        'quest_id' => 'missing-quest',
      ],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $objects);

    $item = $hierarchy['items'][0];
    $this->assertSame('fail', $item['item_flow']['state']);
    $this->assertSame('automated', $item['item_flow']['resolution']);
    $this->assertContains('item_flow_quest_unknown', array_column($item['item_flow']['issues'], 'code'));
    $this->assertSame(0, $item['completion_percent']);
    $this->assertFalse($item['valid']);
  }

  public function testItemFlowResolvesRequiredPrerequisiteTarget(): void {
    [$service] = $this->fixture();
    $objects = ['items' => ['generation_specs' => [
      [
        'item_id' => 'item-rock',
        'quantity' => 10,
        'purpose' => 'Quest item',
        'prerequisite_ids' => ['item-component'],
      ],
      ['item_id' => 'item-component', 'quantity' => 10, 'purpose' => 'Crafting component'],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $objects);

    $by_id = array_column($hierarchy['items'], NULL, 'item_id');
    $component = $by_id['item-component'];
    $this->assertTrue($component['item_flow']['required']);
    $this->assertSame('pass', $component['item_flow']['state']);
    $this->assertSame(100, $component['completion_percent']);
    $this->assertTrue($component['valid']);
    $this->assertContains('prerequisite', array_column($component['item_flow']['use_nodes'], 'type'));
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testItemFlowEmitsOneFindingForDuplicateItemEntries(): void {
    [$service] = $this->fixture();
    $objects = ['items' => ['generation_specs' => [
      ['item_id' => 'item-rock', 'quantity' => 2, 'purpose' => 'Quest item'],
      ['item_id' => 'item-rock', 'quantity' => 2, 'purpose' => 'Quest item'],
    ]]];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $objects);

    $this->assertCount(2, $hierarchy['items']);
    $this->assertSame(0, $hierarchy['items'][0]['completion_percent']);
    $this->assertSame(0, $hierarchy['items'][1]['completion_percent']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'item' && $finding['entity_id'] === 'item-rock'));
    $this->assertCount(1, $findings);
  }

  public function testActorDependencyPassesResolvedReferences(): void {
    $graphs = [
      'actor:actor-first' => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [
            [
              'from_type' => 'actor',
              'from_id' => 'actor-first',
              'to_type' => 'institution',
              'to_id' => 'institution_organization_village-watch',
              'relation' => 'affiliation',
              'path' => 'objects.actors.generation_specs.actor-first.affiliations',
              'resolved' => TRUE,
            ],
            [
              'from_type' => 'actor',
              'from_id' => 'actor-second',
              'to_type' => 'actor',
              'to_id' => 'actor-first',
              'relation' => 'relationship',
              'path' => 'objects.actors.relationships.actor-second',
              'resolved' => TRUE,
            ],
          ],
          'findings' => [],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, $characters, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('pass', $status['dependency']['state']);
    $this->assertSame(2, $status['dependency']['counts']['references_checked']);
    $this->assertSame(0, $status['dependency']['counts']['unresolved']);
    $this->assertSame('pass', $checks['dependency:actor:actor-first']['state']);
    $this->assertFalse($checks['dependency:actor:actor-first']['blocks_publish']);
    $this->assertSame('draft_operation', $checks['dependency:actor:actor-first']['route']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testActorDependencyFailsDanglingReference(): void {
    $graphs = [
      'actor:actor-first' => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [[
            'from_type' => 'actor',
            'from_id' => 'actor-first',
            'to_type' => 'room',
            'to_id' => 'missing-room',
            'relation' => 'location',
            'path' => 'objects.actors.generation_specs.actor-first.location_id',
            'resolved' => FALSE,
          ]],
          'findings' => [[
            'object_type' => 'actor',
            'object_id' => 'actor-first',
            'code' => 'graph_dangling_reference',
            'path' => 'objects.actors.generation_specs.actor-first.location_id',
            'relation' => 'location',
            'target_id' => 'missing-room',
          ]],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, $characters, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $status['dependency']['state']);
    $this->assertSame(1, $status['dependency']['counts']['unresolved']);
    $this->assertSame('fail', $checks['dependency:actor:actor-first']['state']);
    $this->assertTrue($checks['dependency:actor:actor-first']['blocks_publish']);
    $this->assertSame('graph_dangling_reference', $checks['dependency:actor:actor-first']['finding_code']);
    $this->assertSame(0, $status['completion_percent']);
    $this->assertFalse($status['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'actor' && $finding['entity_id'] === 'actor-first'));
    $this->assertCount(1, $findings);
    $this->assertSame('storyline_actor_dependency_invalid', $findings[0]['code']);
    $this->assertStringContainsString('graph_dangling_reference', $findings[0]['message']);
    $this->assertStringContainsString('missing-room', $findings[0]['message']);
  }

  public function testActorDependencyProjectsPlacementFinding(): void {
    [$service] = $this->fixture();
    $statement = new class {

      public function fetchCol(): array {
        return [];
      }

    };
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $database->method('select')->willReturn($select);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database'))->setValue($service, $database);
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, $characters, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $status['dependency']['state']);
    $this->assertSame('actor_placement_missing', $checks['dependency:actor:actor-first']['finding_code']);
    $this->assertSame(0, $status['completion_percent']);
    $this->assertFalse($status['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'actor' && $finding['entity_id'] === 'actor-first'));
    $this->assertCount(1, $findings);
    $this->assertSame('actor_placement_missing', $findings[0]['code']);
  }

  public function testInstitutionDependencyPassesResolvedReferences(): void {
    $id = 'institution_organization_village-watch';
    $graphs = [
      'institution:' . $id => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [[
            'from_type' => 'institution',
            'from_id' => $id,
            'to_type' => 'institution',
            'to_id' => 'institution_organization_northmark',
            'relation' => 'parent_institution',
            'path' => 'objects.institutions.' . $id . '.parent_institution_id',
            'resolved' => TRUE,
          ]],
          'findings' => [],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('pass', $status['dependency']['state']);
    $this->assertSame(1, $status['dependency']['counts']['references_checked']);
    $this->assertSame('pass', $checks['dependency:institution:' . $id]['state']);
    $this->assertFalse($checks['dependency:institution:' . $id]['blocks_publish']);
    $this->assertTrue($checks['dependency:institution:' . $id]['counts_toward_completion']);
    $this->assertSame('draft_operation', $checks['dependency:institution:' . $id]['route']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testInstitutionDependencyFailsUnknownLeaderFromRuleOwner(): void {
    $id = 'institution_organization_village-watch';
    [$service] = $this->fixture();
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
      'leader_actor_id' => 'missing-leader',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $status['dependency']['state']);
    $this->assertSame('institution_leader_unknown', $checks['dependency:institution:' . $id]['finding_code']);
    $this->assertFalse($checks['dependency:institution:' . $id]['blocks_publish']);
    $this->assertFalse($checks['dependency:institution:' . $id]['counts_toward_completion']);
    $this->assertSame(EditorDraftStatusProjection::checkPercent($status['validation_checks']), $status['completion_percent']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'institution' && $finding['entity_id'] === $id));
    $this->assertSame([], $findings);
  }

  public function testInstitutionDependencyRelaysParentCycleMembership(): void {
    $id = 'institution_organization_village-watch';
    $graphs = [
      'institution:' . $id => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [
            [
              'from_type' => 'institution',
              'from_id' => $id,
              'to_type' => 'institution',
              'to_id' => 'institution_organization_northmark',
              'relation' => 'parent_institution',
              'path' => 'objects.institutions.' . $id . '.parent_institution_id',
              'resolved' => TRUE,
            ],
            [
              'from_type' => 'institution',
              'from_id' => 'institution_organization_northmark',
              'to_type' => 'institution',
              'to_id' => $id,
              'relation' => 'parent_institution',
              'path' => 'objects.institutions.institution_organization_northmark.parent_institution_id',
              'resolved' => TRUE,
            ],
          ],
          'findings' => [],
          'cycles' => [[
            ['type' => 'institution', 'institution_id' => 'institution_organization_northmark'],
            ['type' => 'institution', 'institution_id' => $id],
          ]],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $status['dependency']['state']);
    $this->assertSame('graph_parent_cycle', $checks['dependency:institution:' . $id]['finding_code']);
    $this->assertFalse($checks['dependency:institution:' . $id]['blocks_publish']);
    $this->assertTrue($status['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_id'] === $id));
    $this->assertCount(1, $findings);
    $this->assertSame('graph_parent_cycle', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertStringContainsString('cycle', $findings[0]['message']);
  }

  public function testInstitutionDependencyFailsUnresolvedIncomingMembership(): void {
    $id = 'institution_organization_village-watch';
    $graphs = [
      'institution:' . $id => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [[
            'from_type' => 'actor',
            'from_id' => 'missing-member',
            'to_type' => 'institution',
            'to_id' => $id,
            'relation' => 'affiliation',
            'path' => 'objects.actors.generation_specs.missing-member.affiliations',
            'resolved' => FALSE,
          ]],
          'findings' => [],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $status['dependency']['state']);
    $this->assertSame(1, $status['dependency']['counts']['unresolved']);
    $this->assertSame('warn', $checks['dependency:institution:' . $id]['state']);
    $this->assertFalse($checks['dependency:institution:' . $id]['blocks_publish']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_id'] === $id));
    $this->assertCount(1, $findings);
    $this->assertSame('storyline_institution_dependency_invalid', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertFalse($findings[0]['blocks_publish']);
  }

  public function testInstitutionDependencyFailsInvalidDomainNestingAndUnsupportedDomain(): void {
    $child_id = 'institution_state_northmark';
    $parent_id = 'institution_organization_village-watch';
    $graphs = [
      'institution:' . $parent_id => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [[
            'from_type' => 'institution',
            'from_id' => $child_id,
            'to_type' => 'institution',
            'to_id' => $parent_id,
            'relation' => 'parent_institution',
            'path' => 'objects.institutions.' . $child_id . '.parent_institution_id',
            'resolved' => TRUE,
          ]],
          'findings' => [],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    $unsupported_id = 'institution_guild_thieves-guild';
    $hierarchy = (new \ReflectionMethod($service, 'draftHierarchyStatus'))->invoke($service, [
      'draft_id' => 'draft-1',
      'payload' => ['objects' => ['institutions' => [
        [
          'institution_id' => $child_id,
          'domain' => 'state',
          'name' => 'Northmark',
          'description' => 'A realm.',
          'parent_institution_id' => $parent_id,
        ],
        [
          'institution_id' => $parent_id,
          'domain' => 'organization',
          'name' => 'Village Watch',
          'description' => 'Keeps the village roads safe.',
        ],
        [
          'institution_id' => $unsupported_id,
          'domain' => 'guild',
          'name' => 'Thieves Guild',
          'description' => 'An unsupported domain.',
        ],
      ]]],
    ]);
    $by_id = array_column($hierarchy['institutions'], NULL, 'institution_id');
    $child_checks = array_column($by_id[$child_id]['validation_checks'], NULL, 'check_id');
    $parent_checks = array_column($by_id[$parent_id]['validation_checks'], NULL, 'check_id');
    $unsupported_checks = array_column($by_id[$unsupported_id]['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $by_id[$child_id]['dependency']['state']);
    $this->assertSame('storyline_draft_institution_parent_type', $child_checks['dependency:institution:' . $child_id]['finding_code']);
    $this->assertFalse($child_checks['dependency:institution:' . $child_id]['blocks_publish']);
    $this->assertSame('pass', $by_id[$parent_id]['dependency']['state']);
    $this->assertSame('pass', $parent_checks['dependency:institution:' . $parent_id]['state']);
    $this->assertSame('warn', $by_id[$unsupported_id]['dependency']['state']);
    $this->assertSame('storyline_draft_institution_domain_unsupported', $unsupported_checks['dependency:institution:' . $unsupported_id]['finding_code']);
    $this->assertFalse($unsupported_checks['dependency:institution:' . $unsupported_id]['blocks_publish']);
    $codes = array_column(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'institution'), 'code');
    $this->assertContains('storyline_draft_institution_parent_type', $codes);
    $this->assertContains('storyline_draft_institution_domain_unsupported', $codes);
  }

  public function testInstitutionDependencyFailsSelfStance(): void {
    $id = 'institution_organization_village-watch';
    $graphs = [
      'institution:' . $id => [
        'draft_id' => 'draft-1',
        'graph' => [
          'edges' => [
            [
              'from_type' => 'institution',
              'from_id' => $id,
              'to_type' => 'institution',
              'to_id' => 'institution_organization_northmark',
              'relation' => 'parent_institution',
              'path' => 'objects.institutions.' . $id . '.parent_institution_id',
              'resolved' => TRUE,
            ],
            [
              'from_type' => 'institution',
              'from_id' => $id,
              'to_type' => 'institution',
              'to_id' => $id,
              'relation' => 'stance',
              'path' => 'objects.institutions.' . $id . '.stances.self.toward_institution_id',
              'resolved' => TRUE,
            ],
          ],
          'findings' => [[
            'object_type' => 'institution',
            'object_id' => $id,
            'code' => 'graph_self_stance',
            'path' => 'objects.institutions.' . $id . '.stances.self.toward_institution_id',
            'relation' => 'stance',
            'target_id' => $id,
          ]],
        ],
      ],
    ];
    [$service] = $this->fixture(NULL, $graphs);
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $status['dependency']['state']);
    $this->assertSame('graph_self_stance', $checks['dependency:institution:' . $id]['finding_code']);
    $this->assertFalse($checks['dependency:institution:' . $id]['blocks_publish']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_id'] === $id));
    $this->assertCount(1, $findings);
    $this->assertSame('graph_self_stance', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertStringContainsString('cannot hold a stance toward itself', $findings[0]['message']);
  }

  public function testActorFlowPassesPlacedCastInAuthoredScene(): void {
    $payload = $this->entityFlowPayload(
      [[
        'contact_id' => 'contact-first',
        'actor_id' => 'actor-first',
        'role' => 'scout',
        'display_name' => 'Scout',
        'character_id' => 42,
      ]],
      [],
      [
        'chapters' => [['chapter_id' => 'chapter-one']],
        'scenes' => [[
          'scene_id' => 'scene-one',
          'chapter_id' => 'chapter-one',
          'storyline_entry' => TRUE,
          'character_ids' => ['actor-first'],
        ]],
      ],
    );
    $hierarchy = $this->entityFlowHierarchy($payload, $this->canonicalActorMocks());
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:actor:actor-first'];

    $this->assertSame('pass', $flow_check['state']);
    $this->assertNull($flow_check['resolution']);
    $this->assertFalse($flow_check['blocks_publish']);
    $this->assertSame('pass', $status['actor_flow']['state']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertSame([], $hierarchy['creative_findings']);
  }

  public function testActorFlowFailsDanglingSceneReference(): void {
    $payload = $this->entityFlowPayload([[
      'contact_id' => 'contact-first',
      'actor_id' => 'actor-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
      'scene_id' => 'scene-missing',
    ]]);
    $hierarchy = $this->entityFlowHierarchy($payload, $this->canonicalActorMocks());
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:actor:actor-first'];

    $this->assertSame('fail', $flow_check['state']);
    $this->assertTrue($flow_check['blocks_publish']);
    $this->assertSame('draft_operation', $flow_check['route']);
    $this->assertSame('automated', $flow_check['resolution']);
    $this->assertSame('storyline_actor_flow_invalid', $flow_check['finding_code']);
    $this->assertSame(0, $status['completion_percent']);
    $this->assertFalse($status['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'actor' && $finding['entity_id'] === 'actor-first'));
    $this->assertCount(1, $findings);
    $this->assertSame('storyline_actor_flow_invalid', $findings[0]['code']);
    $this->assertStringContainsString('scene-missing', $findings[0]['message']);
    $this->assertFalse($hierarchy['valid']);
    $routes = (new \ReflectionClassConstant(StorylineAuthoringDraftService::class, 'FINDING_FIX_ROUTES'))->getValue();
    $this->assertSame('draft_operation', $routes['storyline_actor_flow_invalid']);
  }

  public function testActorFlowTreatsBackgroundActorAsNotApplicable(): void {
    $payload = $this->entityFlowPayload([[
      'contact_id' => 'contact-first',
      'actor_id' => 'actor-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
    ]]);
    $hierarchy = $this->entityFlowHierarchy($payload, $this->canonicalActorMocks());
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:actor:actor-first'];

    $this->assertSame('na', $flow_check['state']);
    $this->assertFalse($flow_check['applicable']);
    $this->assertFalse($flow_check['counts_toward_completion']);
    $this->assertStringContainsString('background cast', (string) $flow_check['detail']);
    $this->assertSame('na', $status['actor_flow']['state']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testActorFlowActiveUnlinkedActorYieldsCreativeFindingOnly(): void {
    $payload = $this->entityFlowPayload(
      [[
        'contact_id' => 'contact-first',
        'actor_id' => 'actor-first',
        'role' => 'scout',
        'display_name' => 'Scout',
        'character_id' => 42,
        'affiliations' => [['institution_id' => 'institution_organization_watch', 'standing' => 'member']],
      ]],
      [[
        'institution_id' => 'institution_organization_watch',
        'domain' => 'organization',
        'name' => 'Watch',
        'description' => 'Keeps the watch.',
      ]],
    );
    $hierarchy = $this->entityFlowHierarchy($payload, $this->canonicalActorMocks());
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:actor:actor-first'];

    $this->assertSame('warn', $flow_check['state']);
    $this->assertFalse($flow_check['counts_toward_completion']);
    $this->assertSame('creative', $flow_check['resolution']);
    $this->assertSame('storyline_actor_role_unset', $flow_check['finding_code']);
    $this->assertTrue($status['valid']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertSame([], $hierarchy['findings']);
    $creative = array_values(array_filter($hierarchy['creative_findings'], static fn(array $finding): bool => $finding['entity_type'] === 'actor' && $finding['entity_id'] === 'actor-first'));
    $this->assertCount(1, $creative);
    $this->assertSame('storyline_actor_role_unset', $creative[0]['finding_code']);
    $this->assertSame('creative', $creative[0]['resolution']);
    $this->assertSame("What is this actor's role in the story?", $creative[0]['prompt']);
    $this->assertFalse($creative[0]['blocks_publish']);
  }

  public function testInstitutionFlowPassesReferencedActiveInstitution(): void {
    $payload = $this->entityFlowPayload(
      [[
        'contact_id' => 'contact-first',
        'actor_id' => 'actor-first',
        'role' => 'leader',
        'display_name' => 'Leader',
        'character_id' => 42,
        'affiliations' => [['institution_id' => 'institution_organization_watch', 'standing' => 'leader']],
      ]],
      [[
        'institution_id' => 'institution_organization_watch',
        'domain' => 'organization',
        'name' => 'Watch',
        'description' => 'Keeps the watch.',
        'leader_actor_id' => 'actor-first',
      ]],
      [
        'chapters' => [['chapter_id' => 'chapter-one']],
        'scenes' => [[
          'scene_id' => 'scene-one',
          'chapter_id' => 'chapter-one',
          'storyline_entry' => TRUE,
          'character_ids' => ['actor-first'],
        ]],
        'branch_choices' => [[
          'choice_id' => 'choice-one',
          'trigger' => ['when' => ['subject_type' => 'institution', 'subject_id' => 'institution_organization_watch']],
          'effects' => [],
        ]],
      ],
    );
    $hierarchy = $this->entityFlowHierarchy($payload, $this->canonicalActorMocks());
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:institution:institution_organization_watch'];

    $this->assertSame('pass', $flow_check['state']);
    $this->assertNull($flow_check['resolution']);
    $this->assertSame('pass', $status['institution_flow']['state']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testInstitutionFlowFailsConditionWithoutCast(): void {
    $payload = $this->entityFlowPayload(
      [],
      [[
        'institution_id' => 'institution_organization_watch',
        'domain' => 'organization',
        'name' => 'Watch',
        'description' => 'Keeps the watch.',
      ]],
      ['branch_choices' => [[
        'choice_id' => 'choice-one',
        'trigger' => ['when' => ['subject_type' => 'institution', 'subject_id' => 'institution_organization_watch']],
        'effects' => [],
      ]]],
    );
    $hierarchy = $this->entityFlowHierarchy($payload);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:institution:institution_organization_watch'];

    $this->assertSame('warn', $flow_check['state']);
    $this->assertFalse($flow_check['blocks_publish']);
    $this->assertSame('storyline_institution_flow_invalid', $flow_check['finding_code']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['entity_type'] === 'institution' && $finding['entity_id'] === 'institution_organization_watch'));
    $this->assertCount(1, $findings);
    $this->assertSame('storyline_institution_flow_invalid', $findings[0]['code']);
    $this->assertSame('warning', $findings[0]['severity']);
    $this->assertSame('automated', $findings[0]['resolution']);
    $this->assertStringContainsString('no cast members', $findings[0]['message']);
    $this->assertTrue($hierarchy['valid']);
    $routes = (new \ReflectionClassConstant(StorylineAuthoringDraftService::class, 'FINDING_FIX_ROUTES'))->getValue();
    $this->assertSame('draft_operation', $routes['storyline_institution_flow_invalid']);
  }

  public function testInstitutionFlowTreatsBackgroundInstitutionAsNotApplicable(): void {
    $payload = $this->entityFlowPayload([], [[
      'institution_id' => 'institution_organization_watch',
      'domain' => 'organization',
      'name' => 'Watch',
      'description' => 'Keeps the watch.',
      'purpose' => 'Protect the roads.',
      'background' => TRUE,
    ]]);
    $hierarchy = $this->entityFlowHierarchy($payload);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:institution:institution_organization_watch'];

    $this->assertSame('na', $flow_check['state']);
    $this->assertFalse($flow_check['applicable']);
    $this->assertFalse($flow_check['counts_toward_completion']);
    $this->assertStringContainsString('marked as background worldbuilding', (string) $flow_check['detail']);
    $this->assertSame('na', $status['institution_flow']['state']);
    $this->assertTrue($status['valid']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertSame([], $hierarchy['creative_findings']);
  }

  public function testInstitutionFlowActiveUnlinkedInstitutionYieldsCreativeFindingOnly(): void {
    $payload = $this->entityFlowPayload([], [[
      'institution_id' => 'institution_organization_watch',
      'domain' => 'organization',
      'name' => 'Watch',
      'description' => 'Keeps the watch.',
      'purpose' => 'Protect the roads.',
    ]]);
    $hierarchy = $this->entityFlowHierarchy($payload);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow_check = $checks['flow:institution:institution_organization_watch'];

    $this->assertSame('warn', $flow_check['state']);
    $this->assertFalse($flow_check['counts_toward_completion']);
    $this->assertSame('creative', $flow_check['resolution']);
    $this->assertSame('storyline_institution_flow_unlinked', $flow_check['finding_code']);
    $this->assertTrue($status['valid']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertSame([], $hierarchy['findings']);
    $creative = array_values(array_filter($hierarchy['creative_findings'], static fn(array $finding): bool => $finding['entity_type'] === 'institution' && $finding['entity_id'] === 'institution_organization_watch'));
    $this->assertCount(1, $creative);
    $this->assertSame('storyline_institution_flow_unlinked', $creative[0]['finding_code']);
    $this->assertSame('creative', $creative[0]['resolution']);
    $this->assertSame('How does this institution affect the story?', $creative[0]['prompt']);
    $this->assertFalse($creative[0]['blocks_publish']);
  }

  public function testSimpleTaskObjectiveBecomesOneKnownCompletionApproach(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildQuestlineFromTaskRows');
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $questline = $method->invoke(
      $service,
      'story',
      [[
        'task_id' => 'available',
        'chapter_id' => 'chapter',
        'scene_id' => 'scene',
        'status' => 'available',
        'goal_text' => 'Collect all seven rocks',
      ]],
      [],
      [[
        'task_id' => 'available',
        'objective_id' => 'collect-rocks',
      ]],
    );

    $choice = $questline['quest_nodes'][0]['choices'][0];
    $this->assertTrue($choice['terminal']);
    $this->assertSame(['collect-rocks'], $choice['approach']['objective_ids']);
    $this->assertSame('known', $choice['approach']['visibility']);
    $this->assertSame('Collect all seven rocks', $choice['approach']['outcome_label']);
    $this->assertSame('', $choice['target_quest_id']);
  }

  public function testPrimaryDistrictIsTheOnlyRequiredStorylineDistrict(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'primaryDistrictId');
    $payload = [
      'entry_location_id' => 'side',
      'objects' => ['dungeons' => ['generation_specs' => [
        ['dungeon_id' => 'main'],
        ['dungeon_id' => 'side'],
      ]]],
    ];
    $this->assertSame('side', $method->invoke(NULL, $payload));
    unset($payload['entry_location_id']);
    $this->assertSame('main', $method->invoke(NULL, $payload));
  }

  public function testDraftDistrictAndRoomPlacementsProjectAsDistrictAssets(): void {
    [$service, $draft] = $this->fixture();
    $payload = $draft['payload'];
    $payload['objects']['dungeons']['generation_specs'] = [[
      'dungeon_id' => 'ashwick',
      'chapter_id' => 'storyline-chapter',
      'purpose' => 'City district',
    ]];
    $payload['objects']['rooms']['generation_specs'] = [[
      'room_id' => 'market',
      'dungeon_id' => 'ashwick',
      'chapter_id' => 'storyline-chapter',
      'scene_id' => 'scene-opening',
    ]];
    $payload['entry_location_id'] = 'market';
    $definition = (new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload'))
      ->invoke($service, $payload);
    $district = array_values(array_filter(
      $definition['asset_references'],
      static fn(array $reference): bool => ($reference['asset_type'] ?? '') === 'district',
    ))[0];
    $room = array_values(array_filter(
      $definition['asset_references'],
      static fn(array $reference): bool => ($reference['asset_type'] ?? '') === 'room',
    ))[0];
    $this->assertSame('ashwick', $district['asset_id']);
    $this->assertSame('ashwick', $room['link_data']['district_id']);
    $this->assertSame(
      'ashwick',
      $definition['metadata']['generated_outline']['entry_point']['primary_district_id'],
    );
  }

  public function testGeneratedStorylineContactsShareRuntimeMaterializationInvariant(): void {
    [$service, $draft] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $payload = $draft['payload'];
    $payload['objects']['actors']['generation_specs'][0]['location_id'] = 'village-square';
    $definition = (new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload'))->invoke($service, $payload);
    $contact = array_values(array_filter(
      $definition['contacts'],
      static fn(array $row): bool => ($row['contact_id'] ?? '') === 'contact-first',
    ))[0];

    $this->assertSame('npc_template', $contact['entity_type']);
    $this->assertTrue($contact['relationship_state']['runtime_materialization']['required_before_activation']);
    $this->assertSame('campaign_npc', $contact['relationship_state']['runtime_materialization']['registry_entity_type']);
    $this->assertSame('actor-first', $contact['relationship_state']['runtime_materialization']['canonical_actor_id']);
    $this->assertSame('village-square', $contact['relationship_state']['runtime_materialization']['canonical_location_id']);
  }

  public function testControlledActorChaptersProjectCampaignPerspectiveOutline(): void {
    [$service, $draft] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturnCallback(
      static fn(array $rooms): array => ['rooms' => $rooms],
    );
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->willReturn(NULL);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $mirror);
    $payload = $draft['payload'];
    $payload['process_flow']['chapters'] = [
      ['chapter_id' => 'chapter-i', 'title' => 'I', 'order' => 1, 'controlled_actor_id' => 'uther'],
      ['chapter_id' => 'chapter-ii', 'title' => 'II', 'order' => 2, 'controlled_actor_id' => 'uther'],
      ['chapter_id' => 'chapter-iii', 'title' => 'III', 'order' => 3, 'controlled_actor_id' => 'arthur'],
    ];
    $payload['process_flow']['scenes'] = [
      ['scene_id' => 'uther-court', 'chapter_id' => 'chapter-i', 'title' => 'Court', 'order' => 1],
      ['scene_id' => 'arthur-begins', 'chapter_id' => 'chapter-iii', 'title' => 'Begins', 'order' => 1],
    ];
    $payload['process_flow']['tasks'] = [[
      'task_id' => 'sword',
      'chapter_id' => 'chapter-iii',
      'scene_id' => 'arthur-begins',
    ]];
    $payload['objects']['actors']['generation_specs'] = [[
      'actor_id' => 'uther',
      'contact_id' => 'uther-contact',
      'display_name' => 'Uther',
      'scene_id' => 'uther-court',
      'location_id' => 'royal-court',
    ]];
    $payload['objects']['rooms']['generation_specs'] = [
      ['room_id' => 'royal-court', 'chapter_id' => 'chapter-i', 'scene_id' => 'uther-court'],
      ['room_id' => 'ector-estate', 'chapter_id' => 'chapter-iii', 'scene_id' => 'arthur-begins'],
    ];
    $build = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $definition = $build->invoke($service, $payload);
    $outline = $definition['metadata']['generated_outline'];

    $this->assertSame([
      'controlled_actor_id' => 'uther',
      'chapter_id' => 'chapter-i',
      'scene_id' => 'uther-court',
      'location_id' => 'royal-court',
    ], $outline['campaign_entry']);
    $this->assertSame(['uther', 'arthur'], array_column($outline['player_perspectives'], 'controlled_actor_id'));
    $this->assertSame('chapter-ii', $outline['player_perspectives'][0]['end_chapter_id']);
    $this->assertFalse($outline['player_perspectives'][0]['canonical_tasks']);
    $this->assertTrue($outline['player_perspectives'][1]['canonical_tasks']);
    $this->assertSame('ector-estate', $outline['perspective_handoff']['to_location_id']);
    $this->assertSame('chapter-iii', $outline['perspective_handoff']['to_chapter_id']);

    unset(
      $definition['metadata']['generated_outline']['campaign_entry'],
      $definition['metadata']['generated_outline']['player_perspectives'],
      $definition['metadata']['generated_outline']['perspective_handoff'],
    );
    $payload['canonical_template'] = $definition;
    $rebuilt = $build->invoke($service, $payload);
    $this->assertSame('uther', $rebuilt['metadata']['generated_outline']['campaign_entry']['controlled_actor_id']);
    $this->assertSame('arthur', $rebuilt['metadata']['generated_outline']['perspective_handoff']['to_actor_id']);
  }

  /**
   * Actor additions belong to the storyline and survive draft round trips.
   */
  public function testStorylineActorAttributesRoundTripWithoutChangingSheet(): void {
    [$service, $draft] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $this->createMock(ActorDefinitionMirror::class));
    $attributes = ['knows_secret' => TRUE, 'story_role' => 'witness', 'clues' => ['bell', 'tower']];
    $original = $draft['payload']['objects']['actors']['generation_specs'][0];
    $plan = $service->planDraftOperations('draft-1', 12, [$this->patch(['additional_attributes' => $attributes])]);
    $actor = $plan['payload']['objects']['actors']['generation_specs'][0];
    $this->assertSame(StorylineAuthoringDraftService::actorSpecHash($original), StorylineAuthoringDraftService::actorSpecHash($actor));

    $build = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $definition = $build->invoke($service, $plan['payload']);
    $this->assertSame($attributes, $definition['contacts'][0]['relationship_state']['storyline_attributes']);
    $hydrate = new \ReflectionMethod($service, 'hydrateDraftRowsFromCanonicalTemplate');
    $reopened = $hydrate->invoke($service, $plan['payload'], $definition);
    $this->assertSame($attributes, $reopened['objects']['actors']['generation_specs'][0]['additional_attributes']);
    $reopened['canonical_template'] = $definition;
    $updated = $build->invoke($service, $reopened);
    $this->assertSame($attributes, $updated['contacts'][0]['relationship_state']['storyline_attributes']);
    $this->assertArrayNotHasKey('additional_attributes', $original);

    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT PRIMARY KEY, template_id TEXT NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $normalizer = new StorylineManagerService(
      $database,
      $logger_factory,
      $this->createMock(UuidInterface::class),
      $this->createMock(CampaignStateService::class),
      $this->createMock(StateValidationService::class),
    );
    $normalized = $normalizer->prepareStorylineDefinition($definition);
    $storage = new StorylinePublicationStorage($database);
    $publication_id = $storage->recordPublished($normalized['template_id'], $normalized);
    $published = $storage->load($normalized['template_id'], $publication_id)['template_data'];
    $this->assertSame($attributes, $published['contacts'][0]['relationship_state']['storyline_attributes']);
    $realization = new StorylineRealizationService($database);
    $runtime_contacts = (new \ReflectionMethod($realization, 'buildRuntimeStorylineContacts'))
      ->invoke($realization, $published['contacts']);
    $this->assertSame('npc_actor-first', $runtime_contacts[0]['runtime_entity_id']);
    $this->assertSame($attributes, $runtime_contacts[0]['relationship_state']['storyline_attributes']);
  }

  /**
   * Item quantity and room fields survive canonical template round trips.
   */
  public function testItemQuantityAndRoomRoundTripThroughCanonicalTemplate(): void {
    [$service, $draft] = $this->fixture(static function (array $draft): array {
      $draft['payload']['objects']['items']['generation_specs'] = [
        ['item_id' => 'item-rock', 'purpose' => 'Quest item', 'quantity' => 7, 'room_id' => 'hall'],
        ['item_id' => 'item-charm', 'purpose' => 'Trinket', 'quantity' => '2', 'room_id' => ''],
      ];
      return $draft;
    });
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $this->createMock(ActorDefinitionMirror::class));
    $build = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $definition = $build->invoke($service, $draft['payload']);
    $refs = array_values(array_filter(
      (array) ($definition['asset_references'] ?? []),
      static fn(array $reference): bool => ($reference['asset_type'] ?? '') === 'item',
    ));
    $this->assertCount(2, $refs);
    $this->assertSame(7, $refs[0]['link_data']['quantity']);
    $this->assertSame('hall', $refs[0]['link_data']['room_id']);
    $this->assertSame(2, $refs[1]['link_data']['quantity']);
    $this->assertArrayNotHasKey('room_id', $refs[1]['link_data']);

    $hydrate = new \ReflectionMethod($service, 'hydrateDraftRowsFromCanonicalTemplate');
    $reopened = $hydrate->invoke($service, $draft['payload'], $definition);
    $items = $reopened['objects']['items']['generation_specs'];
    $this->assertSame(7, $items[0]['quantity']);
    $this->assertSame('hall', $items[0]['room_id']);
    $this->assertSame(2, $items[1]['quantity']);
    $this->assertArrayNotHasKey('room_id', $items[1]);
  }

  /**
   * Canonical item edits keep quantity and room bindings in link_data.
   */
  public function testCanonicalItemEditsSetAndClearQuantityAndRoom(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'applyCanonicalTemplateObjectEdits');
    $row = ['item_id' => 'item-rock', 'purpose' => 'Quest item', 'quantity' => 5, 'room_id' => 'hall'];
    $payload = ['objects' => ['items' => ['generation_specs' => [$row]]]];
    $template = ['asset_references' => [[
      'asset_type' => 'item',
      'asset_id' => 'item-rock',
      'link_data' => ['quantity' => 9, 'room_id' => 'old-room'],
    ]]];
    $result = $method->invoke($service, $payload, $template);
    $reference = $result['asset_references'][0];
    $this->assertSame(5, $reference['link_data']['quantity']);
    $this->assertSame('hall', $reference['link_data']['room_id']);

    $payload['objects']['items']['generation_specs'][0] = ['item_id' => 'item-rock', 'purpose' => 'Quest item'];
    $result = $method->invoke($service, $payload, $result);
    $reference = $result['asset_references'][0];
    $this->assertArrayNotHasKey('quantity', $reference['link_data']);
    $this->assertArrayNotHasKey('room_id', $reference['link_data']);
  }

  /**
   * The draft schema accepts quantity and room bindings for item rows.
   */
  public function testItemSchemaAcceptsQuantityAndRoomId(): void {
    $schema = json_decode(file_get_contents(__DIR__ . '/../../../../config/schemas/storyline_authoring_draft.schema.json'), TRUE);
    $validator = new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator();
    $base = ['item_id' => 'item-rock', 'purpose' => 'Quest item'];
    $payload = static fn(array $items): array => [
      'schema_version' => 'journal-model-v1',
      'storyline_id' => 'storyline-one',
      'title' => 'Title',
      'description' => 'Description',
      'premise' => 'Premise',
      'process_flow' => [
        'tasks' => [],
        'objectives' => [],
        'conflicts' => [],
        'narrative_architecture' => [
          'beats' => [
            'inciting_incident' => ['disruption' => 'Disruption', 'stakes' => 'Stakes'],
            'threshold_of_no_return' => ['crossing' => 'Crossing', 'point_of_no_return' => 'Point'],
            'progressive_complications' => ['road_of_trials' => 'Trials', 'midpoint_shift' => 'Shift'],
            'crisis' => ['dark_night' => 'Night', 'psychological_pivot' => 'Pivot'],
            'climax' => ['central_confrontation' => 'Confrontation', 'premise_resolution' => 'Resolution'],
            'denouement' => ['new_equilibrium' => 'Equilibrium', 'internal_shift' => 'Shift'],
          ],
          'adventure_requirements' => [
            'physical_quest' => 'Quest',
            'antagonistic_force' => 'Force',
            'mentor_guide' => 'Guide',
            'boon_macguffin' => 'Boon',
          ],
        ],
      ],
      'objects' => [
        'actors' => ['generation_specs' => [], 'validation_criteria' => []],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => [], 'validation_criteria' => []],
        'items' => ['generation_specs' => $items, 'validation_criteria' => []],
      ],
      'orchestration' => ['generation' => [], 'validation' => []],
    ];

    $this->assertSame([], $validator->validate($schema, $payload([$base + ['quantity' => 7, 'room_id' => 'hall']])));
    $this->assertSame([], $validator->validate($schema, $payload([$base + ['quantity' => '12']])));
    foreach ([0, -1, 1.5, '0', '-2', 'two'] as $invalid) {
      $this->assertNotEmpty($validator->validate($schema, $payload([$base + ['quantity' => $invalid]])), 'Rejected quantity ' . json_encode($invalid));
    }
    $this->assertNotEmpty($validator->validate($schema, $payload([$base + ['room_id' => 7]])));
    $this->assertNotEmpty($validator->validate($schema, $payload([$base + ['unexpected' => 'value']])));
  }

  /**
   * Empty maps are omitted and unsupported structured values are rejected.
   */
  public function testStorylineActorAttributeValueShapes(): void {
    [$service] = $this->fixture();
    $values = ['text' => 'witness', 'number' => 3.5, 'flag' => FALSE, 'unknown' => NULL, 'clues' => ['bell', 'tower']];
    $plan = $service->planDraftOperations('draft-1', 12, [$this->patch(['additional_attributes' => $values])]);
    $this->assertSame($values, $plan['payload']['objects']['actors']['generation_specs'][0]['additional_attributes']);

    $empty = $service->planDraftOperations('draft-1', 12, [$this->patch(['additional_attributes' => []])]);
    $this->assertArrayNotHasKey('additional_attributes', $empty['payload']['objects']['actors']['generation_specs'][0]);
    $this->assertFalse($empty['has_changes']);

    [$service_with_attributes] = $this->fixture(static function (array $draft): array {
      $draft['payload']['objects']['actors']['generation_specs'][0]['additional_attributes'] = ['fact' => 'present'];
      return $draft;
    });
    $cleared = $service_with_attributes->planDraftOperations('draft-1', 12, [$this->patch(['additional_attributes' => []])]);
    $this->assertTrue($cleared['has_changes']);
    $this->assertArrayNotHasKey('additional_attributes', $cleared['changes'][0]['after']);

    foreach ([[], ['child' => 'value'], [['child' => 'value']]] as $value) {
      try {
        $service->planDraftOperations('draft-1', 12, [$this->patch(['additional_attributes' => ['structured' => $value]])]);
        $this->fail('Structured attributes must not be silently changed by JSON decoding.');
      }
      catch (StorylineDraftValidationException $exception) {
        $this->assertSame('storyline_draft_schema_invalid', $exception->getMessage());
      }
    }
  }

  public function testDependencyPinCanBeDraftedAndProjected(): void {
    [$service] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $dependency = ['template_id' => 'base-story', 'version' => '1.2.0'];
    $plan = $service->planDraftOperations('draft-1', 12, [
      ['type' => 'append', 'path' => '/dependencies', 'value' => $dependency],
    ]);
    $this->assertSame([$dependency], $plan['payload']['dependencies']);
    $definition = (new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload'))->invoke($service, $plan['payload']);
    $this->assertSame([$dependency], $definition['metadata']['storyline_dependencies']);
  }

  public function testDependencyValidationWarnsAboutAttachmentAndRejectsMissingDependencies(): void {
    [$service] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveTemplateDependencies')->willReturnCallback(static function (string $id): array {
      if ($id === 'invalid') {
        throw new \OutOfBoundsException('storyline_publication_not_found:base');
      }
      return [];
    });
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $validate = new \ReflectionMethod($service, 'dependencyValidationStage');
    $this->assertNull($validate->invoke($service, ['template_id' => 'standalone']));
    $definition = ['template_id' => 'draft', 'metadata' => ['storyline_dependencies' => [
      ['template_id' => 'base', 'publication_id' => str_repeat('a', 64)],
    ]]];
    $result = $validate->invoke($service, $definition);
    $this->assertTrue($result['valid']);
    $this->assertStringContainsString('campaign attachment', $result['warnings'][0]);
    $this->assertSame('storyline_dependency_composition_unavailable', $result['findings'][0]['code']);
    $definition['template_id'] = 'invalid';
    $this->assertStringContainsString('storyline_publication_not_found:base', $validate->invoke($service, $definition)['errors'][0]);
  }

  public function testDependencyEditsSurviveCanonicalTemplateRoundTrip(): void {
    [$service, $draft] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->willReturn(NULL);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $mirror);
    $payload = $draft['payload'];
    $dependency = ['template_id' => 'base-story', 'publication_id' => str_repeat('a', 64)];
    $payload['dependencies'] = [$dependency];
    $build = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $payload['canonical_template'] = $build->invoke($service, $payload);
    $payload['dependencies'] = [];
    $updated = $build->invoke($service, $payload);
    $this->assertSame([], $updated['metadata']['storyline_dependencies']);
    $this->assertSame([$dependency], $payload['canonical_template']['metadata']['storyline_dependencies']);
  }

  /**
   * Importing canonical quests must not invent objective rows.
   */
  public function testCanonicalImportDoesNotInventObjectiveRows(): void {
    [$service, $draft] = $this->fixture();
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $this->createMock(ActorDefinitionMirror::class));
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $method = new \ReflectionMethod($service, 'hydrateDraftRowsFromCanonicalTemplate');
    $payload = $method->invoke($service, $draft['payload'], [
      'chapters' => [],
      'questline' => ['quest_nodes' => [['quest_id' => 'task-a']]],
      'metadata' => [],
    ]);

    $this->assertSame([], $payload['process_flow']['objectives']);
  }

  /**
   * Zero-based canonical chapter orders must hydrate to unique one-based draft orders.
   */
  public function testZeroBasedCanonicalChapterOrdersHydrateToUniqueOneBasedOrders(): void {
    [$service, $draft] = $this->fixture();
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $this->createMock(ActorDefinitionMirror::class));
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    $method = new \ReflectionMethod($service, 'hydrateDraftRowsFromCanonicalTemplate');
    $payload = $method->invoke($service, $draft['payload'], [
      'chapters' => [
        ['chapter_id' => 'upstairs', 'order' => 0, 'name' => 'Upstairs', 'scenes' => []],
        ['chapter_id' => 'the-tomb', 'order' => 1, 'name' => 'The Tomb', 'scenes' => []],
        ['chapter_id' => 'homecoming', 'order' => 2, 'name' => 'Homecoming', 'scenes' => []],
      ],
      'metadata' => [],
    ]);

    $orders = array_column($payload['process_flow']['chapters'], 'order', 'chapter_id');
    $this->assertSame(['upstairs' => 1, 'the-tomb' => 2, 'homecoming' => 3], $orders);
  }

  /**
   * Partial renaming must not overwrite existing links or narrative.
   */
  public function testRenamingPreservesEveryOtherFieldAndRelationship(): void {
    [$service, $draft] = $this->fixture();
    $plan = $service->planDraftOperations('draft-1', 12, [$this->patch(['display_name' => 'Rikka'])]);
    $expected = $draft['payload'];
    $expected['objects']['actors']['generation_specs'][0]['display_name'] = 'Rikka';
    $this->assertSame($expected, $plan['payload']);
    $this->assertSame(13, $plan['result_revision']);
    $this->assertCount(1, $plan['changes']);
    $this->assertSame('Unnamed scout', $draft['payload']['objects']['actors']['generation_specs'][0]['display_name']);
  }

  /**
   * A looked-up room can be bound and an actor placed in one revision.
   */
  public function testLibraryRoomAndActorPlacementPlan(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['process_flow']['chapters'] = [
        ['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'Chapter One'],
      ];
      $draft['payload']['process_flow']['scenes'][] = [
        'chapter_id' => 'chapter-one',
        'scene_id' => 'briefing',
        'order' => 1,
        'title' => 'Briefing',
        'summary' => 'The scout briefs the party.',
        'room_ids' => [],
      ];
      return $draft;
    });
    $operations = [
      ['type' => 'append', 'path' => '/objects/rooms/generation_specs', 'value' => [
        'room_id' => 'east-hall', 'dungeon_id' => 'city-watch', 'scene_id' => 'briefing',
        'narrative' => 'The scout briefs the party.',
      ]],
      $this->patch(['location_id' => 'east-hall', 'scene_id' => 'briefing']),
      ['type' => 'patch', 'path' => '/process_flow/scenes', 'match' => [
        'field' => 'scene_id', 'value' => 'briefing',
      ], 'value' => ['room_ids' => ['east-hall']]],
    ];
    $plan = $service->planDraftOperations('draft-1', 12, $operations);
    $this->assertSame('east-hall', $plan['payload']['objects']['rooms']['generation_specs'][0]['room_id']);
    $this->assertSame('east-hall', $plan['payload']['objects']['actors']['generation_specs'][0]['location_id']);
    $this->assertSame(['east-hall'], $plan['payload']['process_flow']['scenes'][0]['room_ids']);
    $stale_plan = $service->planDraftOperations('draft-1', 11, $operations);
    $this->assertSame(12, $stale_plan['expected_revision']);
    $this->assertSame($plan['payload'], $stale_plan['payload']);
  }

  /**
   * Scene-only unassignment preserves shared rooms and their dependants.
   *
   * @dataProvider sceneRoomListProvider
   */
  public function testSceneOnlyRoomRemovalPreservesReferences(bool $as_string): void {
    [$service, $draft] = $this->fixture(static function (array $draft) use ($as_string): array {
      $draft['payload']['process_flow']['chapters'] = [
        ['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'Chapter One'],
      ];
      $draft['payload']['process_flow']['scenes'] = [
        ['chapter_id' => 'chapter-one', 'scene_id' => 'briefing', 'order' => 1, 'title' => 'Briefing', 'summary' => 'The briefing.', 'room_ids' => $as_string ? 'briefing-hall, shared-hall, staging' : ['briefing-hall', 'shared-hall', 'staging']],
        ['chapter_id' => 'chapter-one', 'scene_id' => 'later', 'order' => 2, 'title' => 'Later', 'summary' => 'The later scene.', 'room_ids' => ['shared-hall']],
      ];
      $draft['payload']['objects']['rooms']['generation_specs'] = [
        ['room_id' => 'briefing-hall', 'dungeon_id' => 'town', 'scene_id' => 'briefing'],
        ['room_id' => 'shared-hall', 'dungeon_id' => 'town', 'scene_id' => 'briefing'],
        ['room_id' => 'staging', 'dungeon_id' => 'town', 'scene_id' => 'briefing'],
        ['room_id' => 'shared-hall', 'dungeon_id' => 'town', 'scene_id' => 'later'],
      ];
      $draft['payload']['objects']['actors']['generation_specs'][0]['location_id'] = 'shared-hall';
      $draft['payload']['process_flow']['objectives'][] = [
        'objective_id' => 'escort', 'description' => 'Reach staging.', 'location' => 'staging',
      ];
      return $draft;
    });
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $service, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineSceneRoomRemovalTool();
    $plan = $tool->execute(['expected_revision' => 12, 'scene_id' => 'briefing', 'remove_room_ids' => ['shared-hall', 'staging']], $context);
    $payload = $plan['payload'];
    $this->assertSame($as_string ? 'briefing-hall' : ['briefing-hall'], $payload['process_flow']['scenes'][0]['room_ids']);
    $this->assertSame($draft['payload']['process_flow']['scenes'][1], $payload['process_flow']['scenes'][1]);
    $this->assertSame(['briefing', '', '', 'later'], array_column($payload['objects']['rooms']['generation_specs'], 'scene_id'));
    $this->assertSame($draft['payload']['objects']['actors'], $payload['objects']['actors']);
    $this->assertSame($draft['payload']['process_flow']['objectives'], $payload['process_flow']['objectives']);
    $this->assertSame('apply_storyline_draft_operations', $plan['proposed_execution']['tool_name']);
    $this->assertSame(12, $plan['proposed_execution']['arguments']['expected_revision']);
  }

  public static function sceneRoomListProvider(): array {
    return ['array' => [FALSE], 'comma-separated string' => [TRUE]];
  }

  /**
   * Rooms bound only by room rows can be unassigned without deleting them.
   */
  public function testSceneRoomRemovalHandlesRowBindingsAndEmptyLists(): void {
    [$service, $draft] = $this->fixture(static function (array $draft): array {
      $draft['payload']['process_flow']['chapters'] = [
        ['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'Chapter One'],
      ];
      $draft['payload']['process_flow']['scenes'] = [
        ['chapter_id' => 'chapter-one', 'scene_id' => 'briefing', 'order' => 1, 'title' => 'Briefing', 'summary' => 'Briefing.', 'room_ids' => ['list-only']],
        ['chapter_id' => 'chapter-one', 'scene_id' => 'later', 'order' => 2, 'title' => 'Later', 'summary' => 'Later.', 'room_ids' => ['bound-only']],
      ];
      $draft['payload']['objects']['rooms']['generation_specs'] = [
        ['room_id' => 'bound-only', 'dungeon_id' => 'town', 'scene_id' => 'briefing'],
        ['room_id' => 'bound-only', 'dungeon_id' => 'town', 'scene_id' => 'briefing'],
        ['room_id' => 'bound-only', 'dungeon_id' => 'town', 'scene_id' => 'later'],
      ];
      return $draft;
    });
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $service, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineSceneRoomRemovalTool();
    $plan = $tool->execute([
      'expected_revision' => 12, 'scene_id' => 'briefing',
      'remove_room_ids' => ['list-only', 'bound-only', 'bound-only'],
    ], $context);
    $payload = $plan['payload'];
    $this->assertSame([], $payload['process_flow']['scenes'][0]['room_ids']);
    $this->assertSame($draft['payload']['process_flow']['scenes'][1], $payload['process_flow']['scenes'][1]);
    $this->assertSame(['', '', 'later'], array_column($payload['objects']['rooms']['generation_specs'], 'scene_id'));
    $this->assertSame(['bound-only', 'bound-only', 'bound-only'], array_column($payload['objects']['rooms']['generation_specs'], 'room_id'));
  }

  public function testSceneRoomRemovalAcceptsStaleRevisionAndRejectsUnrelatedRoom(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['process_flow']['chapters'] = [
        ['chapter_id' => 'chapter-one', 'order' => 1, 'title' => 'Chapter One'],
      ];
      $draft['payload']['process_flow']['scenes'][] = [
        'chapter_id' => 'chapter-one', 'scene_id' => 'briefing', 'order' => 1, 'title' => 'Briefing', 'summary' => 'Briefing.', 'room_ids' => ['hall'],
      ];
      return $draft;
    });
    $context = new \Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext(
      'draft-1', 'editing', $service, $this->createMock(\Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService::class),
    );
    $tool = new \Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineSceneRoomRemovalTool();
    $plan = $tool->execute(['expected_revision' => 11, 'scene_id' => 'briefing', 'remove_room_ids' => ['hall']], $context);
    $this->assertSame([], $plan['payload']['process_flow']['scenes'][0]['room_ids']);
    $this->assertSame(12, $plan['proposed_execution']['arguments']['expected_revision']);
    $this->expectExceptionMessage('storyline_scene_room_not_assigned:elsewhere');
    $tool->execute(['expected_revision' => 12, 'scene_id' => 'briefing', 'remove_room_ids' => ['hall', 'elsewhere']], $context);
  }

  /**
   * Changing a roster actor's ID changes every reference to it in one save.
   */
  public function testChangingAnActorsIdentityRebindsEveryReference(): void {
    [$service] = $this->fixture();
    $plan = $service->planDraftOperations('draft-1', 12, [$this->patch(['actor_id' => 'library-scout'])]);
    $actors = $plan['payload']['objects']['actors'];

    $this->assertSame('library-scout', $actors['generation_specs'][0]['actor_id']);
    $this->assertSame('contact-first', $actors['generation_specs'][0]['contact_id'], 'An identity that did not change is left alone.');
    $this->assertSame('library-scout', $actors['relationships'][0]['source_actor_id']);
    $this->assertSame('actor-second', $actors['relationships'][0]['target_actor_id']);
    $this->assertStringNotContainsString('actor-first', json_encode($plan['payload']));
  }

  public function testActorRebindPreservesOnlyUnambiguousAssetReferenceMetadata(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'applyCanonicalTemplateObjectEdits');
    $reference = [
      'asset_type' => 'npc', 'asset_id' => 'old', 'source_scope' => 'derived',
      'notes' => 'Original provenance', 'link_data' => ['derived' => TRUE],
    ];
    $contact = ['contact_id' => 'stable', 'entity_id' => 'old'];
    $row = ['contact_id' => 'stable', 'actor_id' => 'new'];
    $apply = static function (array $contacts, array $rows, array $references) use ($method, $service): array {
      $payload = ['objects' => ['actors' => ['generation_specs' => $rows]]];
      return $method->invoke($service, $payload, ['contacts' => $contacts, 'asset_references' => $references]);
    };

    $result = $apply([$contact], [$row], [$reference]);
    $this->assertSame('new', $result['asset_references'][0]['asset_id']);
    $this->assertSame('derived', $result['asset_references'][0]['source_scope']);
    $this->assertSame('Original provenance', $result['asset_references'][0]['notes']);
    $this->assertTrue($result['asset_references'][0]['link_data']['derived']);

    $equivalent = $reference;
    $equivalent['asset_role'] = 'another-role';
    $equivalent['link_data']['location_id'] = 'old-location';
    $result = $apply([$contact], [$row], [$reference, $equivalent]);
    $this->assertSame('derived', $result['asset_references'][0]['source_scope']);
    $this->assertTrue($result['asset_references'][0]['link_data']['derived']);

    $second = ['contact_id' => 'other', 'entity_id' => 'old'];
    $cases = [
      [[$contact, $second], [$row], [$reference]],
      [[$contact, $second], [$row, ['contact_id' => 'other', 'actor_id' => 'old']], [$reference]],
      [[$contact], [$row, ['contact_id' => 'other', 'actor_id' => 'new']], [$reference]],
    ];
    foreach ($cases as [$contacts, $rows, $references]) {
      $result = $apply($contacts, $rows, $references);
      $this->assertSame('asset_reference', $result['asset_references'][0]['source_scope']);
      $this->assertArrayNotHasKey('derived', $result['asset_references'][0]['link_data']);
    }

    $destination = ['asset_type' => 'npc', 'asset_id' => 'new', 'source_scope' => 'existing', 'notes' => 'Destination'];
    $result = $apply([$contact], [$row], [$reference, $destination]);
    $this->assertSame('existing', $result['asset_references'][0]['source_scope']);
    $this->assertSame('Destination', $result['asset_references'][0]['notes']);

    $conflicting = $reference;
    $conflicting['notes'] = 'Different provenance';
    $this->expectExceptionMessage('storyline_draft_actor_reference_ambiguous:old');
    $apply([$contact], [$row], [$reference, $conflicting]);
  }

  public function testChangingEntryActorRebindsInheritedBootstrapReferences(): void {
    [$service, $draft] = $this->fixture();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))->setValue($service, $manager);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $this->createMock(ActorDefinitionMirror::class));
    $build = new \ReflectionMethod($service, 'buildTemplateDefinitionFromDraftPayload');
    $payload = $draft['payload'];
    $template = $build->invoke($service, $payload);
    $template['metadata']['generated_outline']['entry_point']['primary_quest_giver_id'] = 'actor-first';
    $template['metadata']['generated_outline']['bootstrap_handoff']['speaker_npc_id'] = 'actor-first';
    $template['metadata']['generated_outline']['progression_connectors'] = [
      ['source_type' => 'npc', 'source_id' => 'actor-first'],
      ['source_type' => 'npc', 'source_id' => 'actor-second'],
    ];
    $payload['canonical_template'] = $template;
    $payload['entry_actor_id'] = 'library-scout';
    $result = $build->invoke($service, $payload);
    $outline = $result['metadata']['generated_outline'];
    $this->assertSame('library-scout', $outline['bootstrap_handoff']['speaker_npc_id']);
    $this->assertSame('library-scout', $outline['progression_connectors'][0]['source_id']);
    $this->assertSame('actor-second', $outline['progression_connectors'][1]['source_id']);
  }

  /**
   * IDs inside a comma-separated list are rebound too.
   */
  public function testIdentityChangeReachesCommaSeparatedLists(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'rebindChangedIdentities');
    $method->setAccessible(TRUE);
    $payload = static fn(string $id): array => [
      'objects' => ['actors' => ['generation_specs' => [['actor_id' => $id, 'contact_id' => $id]]]],
      'process_flow' => ['scenes' => [['character_ids' => 'guide, ' . $id, 'summary' => 'The captain, weary, waits.']]],
      'canonical_template' => ['note' => 'captain'],
    ];
    $after = $method->invoke(NULL, $payload('captain'), ['process_flow' => $payload('captain')['process_flow'], 'canonical_template' => ['note' => 'captain']] + $payload('tal-mission-handler'));

    $this->assertSame('guide, tal-mission-handler', $after['process_flow']['scenes'][0]['character_ids']);
    $this->assertSame('The captain, weary, waits.', $after['process_flow']['scenes'][0]['summary'], 'Prose is not an ID list.');
    $this->assertSame('captain', $after['canonical_template']['note']);
  }

  /**
   * A character new to the story is placed; a library character need not be.
   */
  public function testH3ActorPlacementIsValidInsideAttachedDistrictSurface(): void {
    [$service] = $this->fixture();
    $statement = new class {
      public function fetchCol(): array {
        return [json_encode([
          'metadata' => [
            'compiled_surface' => [
              'hexes' => [[
                'h3_index_res14' => '8e2a134d4590747',
                'h3_index' => '8e2a134d4590747',
              ]],
            ],
          ],
        ], JSON_THROW_ON_ERROR)];
      }
      public function fetchAll(): array {
        return [];
      }
    };
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $database->method('select')->willReturn($select);
    $schema = $this->createMock(\Drupal\Core\Database\Schema::class);
    $schema->method('tableExists')->willReturn(TRUE);
    $database->method('schema')->willReturn($schema);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database'))->setValue($service, $database);
    $method = new \ReflectionMethod($service, 'actorPlacementFindings');
    $findings = $method->invoke($service, ['payload' => [
      'objects' => [
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-1']]],
        'rooms' => ['generation_specs' => []],
        'actors' => ['generation_specs' => [[
          'actor_id' => 'samantha',
          'display_name' => 'Samantha',
          'storyline_location_h3' => '8e2a134d4590747',
        ]]],
      ],
    ]]);
    $this->assertSame([], $findings);
  }

  public function testH3ActorPlacementSatisfiesHomeWarning(): void {
    [$service] = $this->fixture();
    $payload = [
      'objects' => [
        'actors' => ['generation_specs' => [[
          'actor_id' => 'actor-1',
          'display_name' => 'Samantha',
          'storyline_location_h3' => '8e2a134d4590747',
        ]]],
        'institutions' => [],
      ],
    ];
    $findings = (new \ReflectionMethod(
      StorylineAuthoringDraftService::class,
      'actorHomeFindings',
    ))->invoke($service, $payload);
    $this->assertSame([], $findings);
  }

  public function testNewCharactersMustBePlacedInTheStory(): void {
    [$service] = $this->fixture();
    $statement = new class {

      public function fetchCol(): array {
        return ['captain'];
      }

    };
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $database->method('select')->willReturn($select);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database'))->setValue($service, $database);
    $method = new \ReflectionMethod($service, 'actorPlacementFindings');

    $findings = $method->invoke($service, ['created_at' => 100, 'payload' => ['objects' => [
      'rooms' => ['generation_specs' => [['room_id' => 'clan-hall']]],
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'clan-town']]],
      'actors' => ['generation_specs' => [
        ['actor_id' => 'captain', 'display_name' => 'The Captain'],
        ['actor_id' => 'chieftain', 'display_name' => 'The Chieftain', 'location_id' => 'clan-hall'],
        ['actor_id' => 'heir', 'display_name' => 'The Heir', 'location_id' => 'clan-town'],
        ['actor_id' => 'scout', 'display_name' => 'The Scout'],
        ['actor_id' => 'exile', 'display_name' => 'The Exile', 'location_id' => 'old-hut'],
      ]],
    ]]]);

    $this->assertSame(
      ['scout' => 'actor_placement_missing', 'exile' => 'actor_placement_unknown'],
      array_column($findings, 'code', 'actor_id'),
    );
  }

  /**
   * One actor ID or canonical character sheet may not have duplicate copies
   * in one storyline across districts.
   */
  public function testActorCopiesCannotBeDuplicatedAcrossStorylineDistricts(): void {
    [$service] = $this->fixture();
    $statement = new class {
      public function fetchCol(): array {
        return [];
      }
    };
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $database->method('select')->willReturn($select);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database'))->setValue($service, $database);
    $method = new \ReflectionMethod($service, 'actorPlacementFindings');

    $findings = $method->invoke($service, [
      'created_at' => 100,
      'payload' => [
        'objects' => [
          'rooms' => [
            'generation_specs' => [
              ['room_id' => 'hall-a'],
              ['room_id' => 'hall-b'],
            ],
          ],
          'dungeons' => [
            'generation_specs' => [
              ['dungeon_id' => 'district-a'],
              ['dungeon_id' => 'district-b'],
            ],
          ],
          'actors' => [
            'generation_specs' => [
              ['actor_id' => 'eldric', 'character_id' => 42, 'display_name' => 'Eldric', 'location_id' => 'district-a'],
              ['actor_id' => 'eldric', 'character_id' => 42, 'display_name' => 'Eldric', 'location_id' => 'district-b'],
              ['actor_id' => 'eldric-copy-a', 'character_id' => 43, 'display_name' => 'Eldric Alternate', 'location_id' => 'district-a'],
              ['actor_id' => 'eldric-copy-b', 'character_id' => 43, 'display_name' => 'Eldric Alternate', 'location_id' => 'district-b'],
            ],
          ],
        ],
      ],
    ]);

    $codes = array_column($findings, 'code');
    $this->assertContains('storyline_actor_duplicate_across_districts', $codes);
    $this->assertContains('storyline_actor_canonical_sheet_duplicate', $codes);
  }

  /**
   * A site's brief is what each storyline that names it needs from it.
   */
  public function testStoryBriefCollectsWhatTheStoryNeedsFromASite(): void {
    [$service] = $this->fixture();
    $payload = [
      'storyline_id' => 'clan-blight',
      'title' => 'The Clan\'s Blight',
      'premise' => 'A clan must leave its home.',
      'process_flow' => [
        'scenes' => [['scene_id' => 'scene-hall', 'title' => 'The Hall', 'summary' => 'The chieftain holds court.']],
        'tasks' => [['task_id' => 't1', 'scene_id' => 'scene-hall', 'goal_text' => 'Win the chieftain over.']],
        'objectives' => [['objective_id' => 'o1', 'location' => 'clan-hall', 'description' => 'Reach the hall.']],
      ],
      'objects' => [
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'clan-town', 'purpose' => 'The clan\'s home.', 'entrance_room' => 'clan-hall']]],
        'rooms' => ['generation_specs' => [
          ['dungeon_id' => 'clan-town', 'room_id' => 'clan-hall', 'scene_id' => 'scene-hall', 'narrative' => 'Where the chieftain rules.'],
          ['dungeon_id' => 'kobold-caves', 'room_id' => 'cave-mouth', 'scene_id' => 'scene-hall', 'narrative' => 'Elsewhere.'],
        ]],
        'actors' => ['generation_specs' => [['actor_id' => 'chieftain', 'display_name' => 'Grubba', 'role' => 'clan_chieftain', 'location_id' => 'clan-hall']]],
      ],
    ];
    $statement = new class([
      ['draft_id' => 'd1', 'status' => 'editing', 'revision' => 3, 'draft_payload' => json_encode($payload)],
      ['draft_id' => 'd2', 'status' => 'editing', 'revision' => 1, 'draft_payload' => json_encode(['storyline_id' => 'unrelated', 'title' => 'Unrelated'])],
    ]) {

      public function __construct(private array $rows) {}

      public function fetchAll(int $mode): array {
        return $this->rows;
      }

    };
    $select = $this->createMock(\Drupal\Core\Database\Query\SelectInterface::class);
    foreach (['fields', 'condition', 'orderBy'] as $method) {
      $select->method($method)->willReturnSelf();
    }
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $database->method('select')->willReturn($select);
    $user = $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class);
    $user->method('id')->willReturn(7);
    $user->method('hasPermission')->willReturn(TRUE);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database'))->setValue($service, $database);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'currentUser'))->setValue($service, $user);

    $brief = $service->storyBriefs('dungeon', 'clan-town')['storylines'];

    $this->assertSame(['d1'], array_column($brief, 'draft_id'));
    $this->assertSame('clan-hall', $brief[0]['entrance_room']);
    $this->assertSame(['clan-hall'], array_column($brief[0]['rooms'], 'room_id'));
    $room = $brief[0]['rooms'][0];
    $this->assertSame('The Hall', $room['scene']);
    $this->assertSame(['Win the chieftain over.'], $room['tasks']);
    $this->assertSame(['Reach the hall.'], $room['objectives']);
    $this->assertSame(['Grubba'], array_column($room['starting_cast'], 'name'));
    $this->assertSame(['cave-mouth'], array_column($service->storyBriefs('room', 'cave-mouth')['storylines'][0]['rooms'], 'room_id'));
  }

  /**
   * A room keeps its references when renamed; a used room cannot be removed.
   */
  public function testRoomIdentityIsCarriedAndAUsedRoomCannotBeRemoved(): void {
    $payload = static fn(array $rooms, string $actor_room): array => ['objects' => [
      'rooms' => ['generation_specs' => $rooms],
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'clan-town', 'entrance_room' => $actor_room]]],
      'actors' => ['generation_specs' => [['actor_id' => 'chieftain', 'contact_id' => 'chieftain', 'display_name' => 'Grubba', 'location_id' => $actor_room]]],
    ]];
    $room = static fn(string $id): array => ['room_id' => $id, 'dungeon_id' => 'clan-town'];
    $rebind = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'rebindChangedIdentities');
    $assert = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'assertRemovedPlacesAreUnreferenced');

    $after = $rebind->invoke(NULL, $payload([$room('hall')], 'hall'), ['objects' => ['rooms' => ['generation_specs' => [$room('great-hall')]]] + $payload([], 'hall')['objects']]);
    $this->assertSame('great-hall', $after['objects']['actors']['generation_specs'][0]['location_id']);
    $this->assertSame('great-hall', $after['objects']['dungeons']['generation_specs'][0]['entrance_room']);

    $assert->invoke(NULL, $payload([$room('hall'), $room('hut')], 'hall'), $payload([$room('hall')], 'hall'));
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage("room 'hall' is removed by this change but is still used by actor Grubba, entrance of site clan-town");
    $assert->invoke(NULL, $payload([$room('hall'), $room('hut')], 'hall'), $payload([$room('hut')], 'hall'));
  }

  /**
   * Repeating a field value must leave the revision unchanged.
   */
  public function testUnchangedPatchDoesNotAdvanceRevision(): void {
    [$service, $draft] = $this->fixture();
    $plan = $service->planDraftOperations('draft-1', 12, [$this->patch(['display_name' => 'Unnamed scout'])]);
    $this->assertFalse($plan['has_changes']);
    $this->assertSame(12, $plan['result_revision']);
    $this->assertSame([], $plan['changes']);
    $this->assertSame($draft['payload'], $plan['payload']);
  }

  /**
   * Partial edits require a nonempty field map.
   *
   * @dataProvider invalidPatchValues
   */
  public function testRejectsNonObjectOrEmptyPatch(mixed $value): void {
    [$service] = $this->fixture();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('storyline_draft_operation_patch_object_required:0');
    $service->planDraftOperations('draft-1', 12, [$this->patch($value)]);
  }

  /**
   * Provides malformed partial edits.
   */
  public static function invalidPatchValues(): array {
    return [
      'empty' => [[]],
      'list' => [['Rikka']],
      'null' => [NULL],
      'scalar' => ['Rikka'],
    ];
  }

  /**
   * A patch cannot bypass required field types.
   */
  public function testMergedRowMustStillConformToSchema(): void {
    [$service] = $this->fixture();
    $this->expectException(StorylineDraftValidationException::class);
    $service->planDraftOperations('draft-1', 12, [$this->patch(['display_name' => NULL])]);
  }

  /**
   * A patch cannot introduce undeclared actor fields.
   */
  public function testUnknownFieldIsRejectedBySchema(): void {
    [$service] = $this->fixture();
    $this->expectException(StorylineDraftValidationException::class);
    $service->planDraftOperations('draft-1', 12, [$this->patch(['invented_field' => 'value'])]);
  }

  public function testDungeonGenerationSpecSupportsOptionalSites(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['objects']['dungeons']['generation_specs'] = [[
        'dungeon_id' => 'optional-site',
        'chapter_id' => 'chapter-one',
        'purpose' => 'Optional exploration site.',
      ]];
      return $draft;
    });

    $plan = $service->planDraftOperations('draft-1', 12, [[
      'type' => 'patch',
      'path' => '/objects/dungeons/generation_specs',
      'match' => ['field' => 'dungeon_id', 'value' => 'optional-site'],
      'value' => ['optional' => TRUE],
    ]]);

    $this->assertTrue($plan['payload']['objects']['dungeons']['generation_specs'][0]['optional']);
  }

  /**
   * Missing target actors must fail rather than creating new rows.
   */
  public function testUnknownActorMatchIsRejected(): void {
    [$service] = $this->fixture();
    $operation = $this->patch(['display_name' => 'Rikka']);
    $operation['match']['value'] = 'unknown-actor';
    $this->expectException(\InvalidArgumentException::class);
    $service->planDraftOperations('draft-1', 12, [$operation]);
  }

  /**
   * Nonunique matches must fail rather than picking the first actor.
   */
  public function testAmbiguousMatchIsRejected(): void {
    [$service] = $this->fixture();
    $operation = $this->patch(['display_name' => 'Rikka']);
    $operation['match'] = ['field' => 'role', 'value' => 'scout'];
    $this->expectException(\InvalidArgumentException::class);
    $service->planDraftOperations('draft-1', 12, [$operation]);
  }

  /**
   * Composite identities must preserve every nonmatched row.
   */
  public function testCompositeMatchSelectsOneRow(): void {
    [$service, $draft] = $this->fixture();
    $operation = $this->patch(['display_name' => 'Tavvi']);
    $operation['match'] = ['fields' => ['actor_id' => 'actor-second', 'role' => 'scout']];
    $plan = $service->planDraftOperations('draft-1', 12, [$operation]);
    $expected = $draft['payload'];
    $expected['objects']['actors']['generation_specs'][1]['display_name'] = 'Tavvi';
    $this->assertSame($expected, $plan['payload']);
  }

  /**
   * Partial edits plan against the current draft even with a stale revision.
   */
  public function testStaleRevisionPlansAgainstCurrentDraft(): void {
    [$service, $draft] = $this->fixture();
    $plan = $service->planDraftOperations('draft-1', 11, [$this->patch(['display_name' => 'Rikka'])]);
    $expected = $draft['payload'];
    $expected['objects']['actors']['generation_specs'][0]['display_name'] = 'Rikka';
    $this->assertSame($expected, $plan['payload']);
    $this->assertSame(12, $plan['expected_revision']);
    $this->assertSame(13, $plan['result_revision']);
  }

  /**
   * New objects can be linked before the author or model knows their IDs.
   */
  public function testAllocatesIdsAndResolvesForwardReferencesDeterministically(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['payload']['process_flow']['chapters'] = [
        ['chapter_id' => 'arrival', 'order' => 1, 'title' => 'Arrival'],
      ];
      return $draft;
    });
    $operations = [
      [
        'type' => 'append',
        'path' => '/objects/actors/generation_specs',
        'key' => 'guide',
        'value' => [
          'role' => 'guide',
          'display_name' => 'Ena',
        ],
      ],
      [
        'type' => 'append',
        'path' => '/process_flow/tasks',
        'key' => 'task',
        'value' => [
          'chapter_id' => 'arrival',
          'scene_id' => ['$draft_ref' => 'scene.scene_id'],
        ],
      ],
      [
        'type' => 'append',
        'path' => '/objects/rooms/generation_specs',
        'key' => 'hall',
        'value' => [
          'dungeon_id' => ['$draft_ref' => 'site.dungeon_id'],
          'scene_id' => ['$draft_ref' => 'scene.scene_id'],
          'narrative' => 'meeting-room',
        ],
      ],
      [
        'type' => 'append',
        'path' => '/process_flow/scenes',
        'key' => 'scene',
        'value' => [
          'chapter_id' => 'arrival',
          'order' => 1,
          'title' => 'Meet the watch',
          'summary' => 'The guide introduces the village watch.',
        ],
      ],
      [
        'type' => 'append',
        'path' => '/objects/dungeons/generation_specs',
        'key' => 'site',
        'value' => [
          'chapter_id' => 'arrival',
          'purpose' => 'village-watch-house',
        ],
      ],
      [
        'type' => 'append',
        'path' => '/objects/actors/relationships',
        'value' => [
          'source_actor_id' => ['$draft_ref' => 'guide.actor_id'],
          'target_actor_id' => 'actor-first',
          'attitude' => 'friendly',
          'bond' => 'ally',
          'notes' => 'They serve the same watch.',
        ],
      ],
    ];
    $plan = $service->planDraftOperations('draft-1', 12, $operations);
    $payload = $plan['payload'];
    $this->assertCount(6, $plan['allocated_ids']);
    $this->assertSame($plan, $service->planDraftOperations('draft-1', 12, $operations));
    $this->assertSame(
      $payload['process_flow']['scenes'][0]['scene_id'],
      $payload['process_flow']['tasks'][0]['scene_id'],
    );
    $this->assertSame(
      $payload['objects']['dungeons']['generation_specs'][0]['dungeon_id'],
      $payload['objects']['rooms']['generation_specs'][0]['dungeon_id'],
    );
    $this->assertSame(
      $payload['objects']['actors']['generation_specs'][2]['actor_id'],
      $payload['objects']['actors']['relationships'][1]['source_actor_id'],
    );
    $this->assertStringNotContainsString('$draft_ref', json_encode($payload));
    $this->assertArrayNotHasKey('key', $payload['objects']['actors']['generation_specs'][2]);
  }

  /**
   * Allocation must account for IDs supplied later in the same batch.
   */
  public function testGeneratedIdsAvoidExplicitSameBatchCollisions(): void {
    [$service] = $this->fixture();
    $append = [
      'type' => 'append',
      'path' => '/objects/actors/generation_specs',
      'value' => [
        'role' => 'guide',
        'display_name' => 'New guide',
      ],
    ];
    $first = $service->planDraftOperations('draft-1', 12, [$append]);
    $reserved = $first['payload']['objects']['actors']['generation_specs'][2]['actor_id'];
    $explicit = $append;
    $explicit['value'] = [
      'actor_id' => $reserved,
      'contact_id' => 'contact-explicit',
      'role' => 'guide',
      'display_name' => 'Other guide',
    ];
    $plan = $service->planDraftOperations('draft-1', 12, [$append, $explicit]);
    $actors = $plan['payload']['objects']['actors']['generation_specs'];
    $this->assertSame($reserved . '-2', $actors[2]['actor_id']);
    $this->assertSame($reserved, $actors[3]['actor_id']);
  }

  /**
   * Bad symbolic references must fail rather than reach persisted payloads.
   *
   * @dataProvider invalidBatchReferences
   */
  public function testRejectsInvalidBatchReferences(array $reference, string $message): void {
    [$service] = $this->fixture();
    $operation = [
      'type' => 'append',
      'path' => '/objects/actors/generation_specs',
      'key' => 'guide',
      'value' => [
        'actor_id' => $reference,
        'role' => 'guide',
        'display_name' => 'Ena',
      ],
    ];
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($message);
    $service->planDraftOperations('draft-1', 12, [$operation]);
  }

  /**
   * Covers absent, cyclic, malformed, and non-identity reference targets.
   */
  public static function invalidBatchReferences(): array {
    return [
      'unknown key' => [['$draft_ref' => 'missing.actor_id'], 'storyline_draft_batch_reference_invalid'],
      'unknown field' => [['$draft_ref' => 'guide.missing_id'], 'storyline_draft_batch_reference_target_invalid'],
      'self cycle' => [['$draft_ref' => 'guide.actor_id'], 'storyline_draft_batch_reference_invalid'],
      'extra reference data' => [
        ['$draft_ref' => 'guide.actor_id', 'other' => TRUE],
        'storyline_draft_batch_reference_invalid',
      ],
      'not an identity' => [['$draft_ref' => 'guide.display_name'], 'storyline_draft_batch_reference_invalid'],
    ];
  }

  /**
   * A duplicate batch key must never silently select one of two new objects.
   */
  public function testRejectsDuplicateBatchKeys(): void {
    [$service] = $this->fixture();
    $append = [
      'type' => 'append',
      'path' => '/objects/actors/generation_specs',
      'key' => 'guide',
      'value' => [
        'role' => 'guide',
        'display_name' => 'Ena',
      ],
    ];
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('storyline_draft_batch_key_invalid_or_duplicate:1');
    $service->planDraftOperations('draft-1', 12, [$append, $append]);
  }

  /**
   * One-task approaches become terminal choices automatically.
   */
  public function testQuestApproachNormalizesToTerminalBranchChoice(): void {
    [$service] = $this->fixture();
    $payload = [
      'storyline_id' => 'storyline-test',
      'schema_version' => 'journal-model-v1',
      'process_flow' => [
        'tasks' => [[
          'task_id' => 'task-talk',
          'scene_id' => 'scene-opening',
          'chapter_id' => 'chapter-one',
          'goal' => ['text' => 'Talk to Samantha', 'completion' => 'any_approach'],
          'approaches' => [[
            'approach_id' => 'approach-talk',
            'label' => 'Speak with Samantha',
            'outcome_label' => 'The conversation is complete.',
            'objective_ids' => ['objective-talk'],
          ]],
          'unlocks_to' => [],
        ]],
        'branch_choices' => [],
        'objectives' => [],
      ],
      'objects' => [
        'actors' => ['generation_specs' => []],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
    ];
    $method = new \ReflectionMethod($service, 'normalizeBranchChoicesFromTaskFlow');
    $normalized = $method->invoke($service, $payload);
    $choice = $normalized['process_flow']['branch_choices'][0];
    $approach = $normalized['process_flow']['tasks'][0]['approaches'][0];

    $this->assertSame('task-talk', $choice['source_task_id']);
    $this->assertSame('approach-talk', $choice['approach_id']);
    $this->assertTrue($choice['terminal']);
    $this->assertSame('', $choice['target_task_id']);
    $this->assertSame('', $choice['target_scene_id']);
    $this->assertSame($choice['choice_id'], $approach['decision_choice_id']);
    $this->assertLessThanOrEqual(96, strlen($choice['decision_id']));
    $this->assertLessThanOrEqual(96, strlen($choice['choice_id']));
    $this->assertTrue($approach['terminal']);
    $this->assertSame('', $approach['target_task_id']);
    $this->assertSame('', $approach['target_scene_id']);
  }

  /**
   * Long task and approach IDs produce schema-valid, collision-safe IDs.
   */
  public function testLongTaskFlowBranchChoiceIdentifiersStayValid(): void {
    [$service] = $this->fixture();
    $task_id = 'draft-b3f7d9a7-fe5d-442d-a292-1d65c13fb5be-task-pick-up-the-first-rock';
    $payload = [
      'storyline_id' => 'storyline',
      'schema_version' => 'journal-model-v1',
      'process_flow' => [
        'tasks' => [[
          'task_id' => $task_id,
          'scene_id' => 'scene-opening',
          'chapter_id' => 'chapter-one',
          'approaches' => [
            [
              'approach_id' => 'approach-rock-pick-up-carefully',
              'label' => 'Pick it up carefully',
            ],
            [
              'approach_id' => 'approach-rock-pick-up-quickly',
              'label' => 'Pick it up quickly',
            ],
          ],
          'unlocks_to' => [],
        ]],
        'branch_choices' => [],
        'objectives' => [],
      ],
      'objects' => [
        'actors' => ['generation_specs' => []],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
    ];
    $method = new \ReflectionMethod($service, 'normalizeBranchChoicesFromTaskFlow');
    $normalized = $method->invoke($service, $payload);
    $choices = $normalized['process_flow']['branch_choices'];

    $this->assertCount(2, $choices);
    $pattern = \Drupal\dungeoncrawler_content\Service\StorylineDraftIdIntegrityService::ID_PATTERN;
    foreach ($choices as $choice) {
      foreach (['choice_id', 'decision_id'] as $field) {
        $id = $choice[$field];
        $this->assertLessThanOrEqual(96, strlen($id));
        $this->assertSame(1, preg_match($pattern, $id), $id);
      }
    }
    $this->assertSame(
      [$choices[0]['choice_id'], $choices[1]['choice_id']],
      array_values(array_unique(array_column($choices, 'choice_id'))),
    );
    $this->assertSame(
      [$choices[0]['decision_id'], $choices[1]['decision_id']],
      array_values(array_unique(array_column($choices, 'decision_id'))),
    );
  }

  /**
   * Missing continuation targets are filled from the next task and scene.
   */
  public function testNonTerminalChoiceGetsNextTaskAndSceneAutomatically(): void {
    [$service] = $this->fixture();
    $payload = [
      'storyline_id' => 'storyline-test',
      'schema_version' => 'journal-model-v1',
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'task-one', 'scene_id' => 'scene-one', 'approaches' => [[
            'approach_id' => 'approach-one',
            'label' => 'Open the gate',
            'decision_choice_id' => 'choice-one',
          ]], 'unlocks_to' => ['task-two']],
          ['task_id' => 'task-two', 'scene_id' => 'scene-two', 'approaches' => [], 'unlocks_to' => []],
        ],
        'branch_choices' => [[
          'decision_id' => 'decision-one',
          'source_task_id' => 'task-one',
          'choice_id' => 'choice-one',
          'label' => 'Open the gate',
          'approach_id' => 'approach-one',
          'trigger' => ['type' => 'objective_result', 'condition' => 'completed', 'source_id' => 'objective-one'],
          'effects' => ['summary' => 'The gate opens.'],
          'terminal' => FALSE,
          'target_task_id' => '',
          'target_scene_id' => '',
        ]],
      ],
    ];
    $method = new \ReflectionMethod($service, 'normalizeBranchChoicesFromTaskFlow');
    $normalized = $method->invoke($service, $payload);
    $choice = $normalized['process_flow']['branch_choices'][0];

    $this->assertSame('task-two', $choice['target_task_id']);
    $this->assertSame('scene-two', $choice['target_scene_id']);
    $this->assertFalse($choice['terminal']);
  }

  /**
   * Automatically allocated choices must belong to the same decision group.
   */
  public function testNewChoicesShareTheirAutomaticallyAllocatedDecision(): void {
    [$service] = $this->fixture();
    $append = [
      'type' => 'append',
      'path' => '/process_flow/branch_choices',
      'value' => [
        'source_task_id' => 'watch-task',
        'label' => 'Negotiate a truce',
        'trigger' => [
          'type' => 'player_choice',
          'condition' => 'The party selects this approach.',
          'source_id' => 'watch-task',
        ],
        'effects' => ['summary' => 'The watch dispute ends.', 'actors' => [], 'environment' => [], 'storyline' => []],
        'terminal' => TRUE,
      ],
    ];
    $second = $append;
    $second['value']['label'] = 'Challenge the captain';
    $plan = $service->planDraftOperations('draft-1', 12, [$append, $second]);
    $choices = $plan['payload']['process_flow']['branch_choices'];
    $this->assertSame($choices[0]['decision_id'], $choices[1]['decision_id']);
    $this->assertNotSame($choices[0]['choice_id'], $choices[1]['choice_id']);
    $second['value']['decision_id'] = 'grounded-existing-decision';
    $mixed = $service->planDraftOperations('draft-1', 12, [$append, $second]);
    $this->assertSame(
      ['grounded-existing-decision', 'grounded-existing-decision'],
      array_column($mixed['payload']['process_flow']['branch_choices'], 'decision_id'),
    );
  }

  /**
   * Operation-generated identifiers respect the 96-character schema limit.
   */
  public function testOperationGeneratedIdentifiersRespectSchemaLimit(): void {
    [$service] = $this->fixture();
    $append = [
      'type' => 'append',
      'path' => '/process_flow/branch_choices',
      'value' => [
        'source_task_id' => 'watch-task',
        'label' => 'Negotiate a truce with the long-winded captain ' . str_repeat('about the harbor rules ', 6),
        'trigger' => [
          'type' => 'player_choice',
          'condition' => 'The party selects this approach.',
          'source_id' => 'watch-task',
        ],
        'effects' => ['summary' => 'The watch dispute ends.', 'actors' => [], 'environment' => [], 'storyline' => []],
        'terminal' => TRUE,
      ],
    ];
    $plan = $service->planDraftOperations('draft-1', 12, [$append]);
    $choice = $plan['payload']['process_flow']['branch_choices'][0];
    $pattern = \Drupal\dungeoncrawler_content\Service\StorylineDraftIdIntegrityService::ID_PATTERN;
    foreach (['choice_id', 'decision_id'] as $field) {
      $id = $choice[$field];
      $this->assertLessThanOrEqual(96, strlen($id));
      $this->assertSame(1, preg_match($pattern, $id), $id);
    }
  }

  /**
   * String-array fields are preserved rather than cast to the literal "Array".
   */
  public function testSceneAnnotationCsvFieldsAcceptArraysAndStrings(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'buildStorylineAnalysisMetadata');
    $method->setAccessible(TRUE);
    $scenes = [[
      'scene_id' => 'scene-1',
      'summary' => 'Scene summary',
    ]];

    $from_arrays = $method->invoke($service, [
      'process_flow' => [
        'scenes' => [[
          'scene_id' => 'scene-1',
          'summary' => 'Scene summary',
          'themes' => ['threat', 'survival'],
          'character_ids' => ['guide', 'rival'],
        ]],
      ],
    ], $scenes);
    $from_csv = $method->invoke($service, [
      'process_flow' => [
        'scenes' => [[
          'scene_id' => 'scene-1',
          'summary' => 'Scene summary',
          'themes' => 'threat, survival',
          'character_ids' => 'guide, rival',
        ]],
      ],
    ], $scenes);

    $array_annotation = $from_arrays['scene_annotations']['scene-1'];
    $csv_annotation = $from_csv['scene_annotations']['scene-1'];

    $this->assertSame(['threat', 'survival'], $array_annotation['themes']);
    $this->assertSame(['guide', 'rival'], $array_annotation['character_ids']);
    $this->assertSame($array_annotation['themes'], $csv_annotation['themes']);
    $this->assertSame($array_annotation['character_ids'], $csv_annotation['character_ids']);
    $this->assertNotContains('Array', $array_annotation['themes']);
    $this->assertNotContains('Array', $array_annotation['character_ids']);
  }

  /**
   * Backward links come from resolved forward edges, not authored unlocks_after.
   */
  public function testQuestlineProjectionDerivesUnlocksAfterFromResolvedEdges(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'buildQuestlineFromTaskRows');
    $method->setAccessible(TRUE);

    $questline = $method->invoke($service, 'original-story', [
      [
        'task_id' => 'a',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
        'unlocks_to' => 'b',
      ],
      [
        'task_id' => 'b',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
        'unlocks_after' => 'z',
      ],
      [
        'task_id' => 'c',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
      ],
    ], []);
    $id = static fn(string $raw): string => StorylineQuestRecordBuilder::scopedQuestId('original-story', $raw);

    $nodes = [];
    foreach ($questline['quest_nodes'] as $node) {
      $nodes[$node['quest_id']] = $node;
    }
    $this->assertSame([$id('a')], $nodes[$id('b')]['unlocks_after']);
    $this->assertSame([$id('c')], $nodes[$id('b')]['unlocks_to']);
    $this->assertSame('complete_previous_quest', $nodes[$id('b')]['unlock_condition']);
    $this->assertSame([], $nodes[$id('a')]['unlocks_after']);
  }

  /**
   * Authored edge mismatch warnings explain which field to update.
   */
  public function testAuthoredQuestlineEdgeWarningsCallOutIgnoredFields(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'validateAuthoredQuestlineEdgeProjection');
    $method->setAccessible(TRUE);
    $warnings = $method->invoke($service, [
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'a', 'unlocks_to' => 'b,c'],
          ['task_id' => 'b', 'unlocks_after' => 'z'],
        ],
        'branch_choices' => [
          ['source_task_id' => 'a', 'target_task_id' => 'b', 'terminal' => FALSE],
        ],
      ],
    ], [
      'questline' => [
        'quest_nodes' => [
          ['quest_id' => 'a', 'unlocks_to' => ['b'], 'unlocks_after' => []],
          ['quest_id' => 'b', 'unlocks_to' => [], 'unlocks_after' => ['a']],
        ],
      ],
    ]);

    $this->assertSame(1, count($warnings));
    $this->assertStringContainsString("Task 'b' unlocks_after is not used", $warnings[0]);
  }

  /**
   * A choice that replaces a task's continuation is reported as the cause.
   */
  public function testChoiceThatDropsATasksContinuationIsReportedAsTheCause(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'authoredChoiceFindings');
    $method->setAccessible(TRUE);
    $findings = $method->invoke($service, ['process_flow' => [
      'tasks' => [
        ['task_id' => 'answer-summons', 'unlocks_to' => 'meet-hunters, staging'],
        ['task_id' => 'meet-hunters'],
        ['task_id' => 'staging', 'unlocks_to' => 'meet-hunters'],
      ],
      'branch_choices' => [
        ['choice_id' => 'c1', 'label' => 'Clan lost', 'source_task_id' => 'answer-summons', 'target_task_id' => '', 'terminal' => TRUE],
        ['choice_id' => 'c2', 'label' => 'Detour', 'source_task_id' => 'answer-summons', 'target_task_id' => 'staging', 'terminal' => FALSE],
        ['choice_id' => 'c3', 'label' => 'Orphan', 'source_task_id' => 'no-such-task', 'target_task_id' => 'staging', 'terminal' => FALSE],
        ['choice_id' => 'c4', 'label' => 'Anywhere', 'source_task_id' => '', 'target_task_id' => 'staging', 'terminal' => FALSE],
      ],
    ]]);

    $this->assertSame(['choice_source_task_unknown', 'continuation_replaced_by_choices'], array_column($findings, 'code'));
    $this->assertSame('c3', $findings[0]['choice_id']);
    $this->assertSame('answer-summons', $findings[1]['task_id']);
    $this->assertSame(['meet-hunters'], $findings[1]['dropped_task_ids'], 'Only the continuation no choice leads to is dropped.');
  }

  /**
   * Invalid approach rewards are reported and repaired through the draft path.
   */
  public function testChoiceApproachRewardFindingCanBeRepaired(): void {
    [$service, $draft] = $this->fixture(static function (array $draft): array {
      $draft['payload']['process_flow']['tasks'] = [[
        'task_id' => 'task',
        'chapter_id' => 'chapter',
        'scene_id' => 'scene',
        'goal' => ['goal_id' => 'goal-task', 'text' => 'Negotiate peace', 'completion' => 'any_approach'],
        'approaches' => [[
          'approach_id' => 'negotiate',
          'label' => 'Negotiate',
          'visibility' => 'known',
          'outcome_label' => 'Resolved',
          'objective_ids' => [],
          'rewards' => ['gold' => 3, 'items' => []],
        ]],
      ]];
      return $draft;
    });
    $payload = $draft['payload'];
    $find = new \ReflectionMethod($service, 'authoredChoiceFindings');
    $findings = $find->invoke($service, $payload);
    $this->assertSame('approach_rewards_invalid', $findings[0]['code']);
    $this->assertSame('negotiate', $findings[0]['approach_id']);
    $this->assertStringContainsString('missing required key "xp"', $findings[0]['message']);

    $approach = $payload['process_flow']['tasks'][0]['approaches'][0];
    $approach['rewards']['xp'] = 5;
    $operation = [
      'type' => 'patch',
      'path' => '/process_flow/tasks',
      'match' => ['fields' => ['task_id' => 'task']],
      'value' => ['approaches' => [$approach]],
    ];
    $plan = $service->planDraftOperations('draft-1', 12, [$operation]);
    $errors = array_values(array_filter(
      $find->invoke($service, $plan['payload']),
      static fn(array $finding): bool => ($finding['severity'] ?? '') === 'error',
    ));
    $this->assertSame([], $errors);
    $this->assertSame('known', $plan['payload']['process_flow']['tasks'][0]['approaches'][0]['visibility']);
  }

  /**
   * Routes rejoin on any one of them unless the task asks for all.
   */
  public function testRejoiningTaskOpensOnAnyRouteUnlessItAsksForAll(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'buildQuestlineFromTaskRows');
    $method->setAccessible(TRUE);
    $tasks = [
      ['task_id' => 'caves', 'unlocks_to' => 'wolf'],
      ['task_id' => 'kin'],
      ['task_id' => 'wolf'],
    ];
    $id = static fn(string $raw): string => StorylineQuestRecordBuilder::scopedQuestId('original-story', $raw);
    $nodes = array_column($method->invoke($service, 'original-story', $tasks, [])['quest_nodes'], NULL, 'quest_id');
    $this->assertSame([$id('caves'), $id('kin')], $nodes[$id('wolf')]['unlocks_after']);
    $this->assertSame('any', $nodes[$id('wolf')]['prerequisite_mode']);

    $tasks[2]['prerequisite_mode'] = 'all';
    $nodes = array_column($method->invoke($service, 'original-story', $tasks, [])['quest_nodes'], NULL, 'quest_id');
    $this->assertSame('all', $nodes[$id('wolf')]['prerequisite_mode']);
  }

  /**
   * An escort that can fail with nowhere for the story to go is reported.
   */
  public function testEscortWhoseFailureStrandsTheStoryIsReported(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'authoredChoiceFindings');
    $method->setAccessible(TRUE);
    $payload = ['process_flow' => [
      'tasks' => [['task_id' => 'road'], ['task_id' => 'arrive'], ['task_id' => 'report']],
      'objectives' => [
        ['objective_id' => 'o1', 'task_id' => 'road', 'type' => 'escort'],
        ['objective_id' => 'o2', 'task_id' => 'report', 'type' => 'escort'],
      ],
      'branch_choices' => [],
    ]];
    $findings = $method->invoke($service, $payload);
    $this->assertSame(['task_failure_strands_story'], array_column($findings, 'code'), 'The last task leads nowhere, so its failure strands nothing.');
    $this->assertSame('road', $findings[0]['task_id']);
    $this->assertSame('warning', $findings[0]['severity']);

    $payload['process_flow']['branch_choices'][] = [
      'choice_id' => 'lost', 'label' => 'The escort is lost', 'source_task_id' => '', 'target_task_id' => 'report', 'terminal' => FALSE,
      'trigger' => ['when' => ['subject_type' => 'task', 'subject_id' => 'road', 'measure' => 'failed']],
    ];
    $this->assertSame([], $method->invoke($service, $payload));
  }

  /**
   * A choice with no source task is storyline-wide, not a choice on a task.
   */
  public function testChoiceWithoutSourceTaskProjectsAsStorylineWide(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod($service, 'buildQuestlineFromTaskRows');
    $method->setAccessible(TRUE);
    $choice = static fn(string $id, string $source, string $target): array => [
      'decision_id' => 'd-' . $id, 'choice_id' => $id, 'label' => $id, 'source_task_id' => $source,
      'trigger' => ['type' => 'gm_decision', 'condition' => 'c', 'source_id' => 's'],
      'effects' => ['summary' => 's', 'actors' => [], 'environment' => [], 'storyline' => []],
      'target_task_id' => $target, 'target_scene_id' => $target === '' ? '' : 'scene-1', 'terminal' => $target === '',
    ];
    $questline = $method->invoke($service, 'original-story', [
      ['task_id' => 'a', 'chapter_id' => 'c', 'scene_id' => 'scene-1'],
      ['task_id' => 'b', 'chapter_id' => 'c', 'scene_id' => 'scene-1'],
      ['task_id' => 'debrief', 'chapter_id' => 'c', 'scene_id' => 'scene-1'],
    ], [$choice('clan-lost', '', 'debrief')]);
    $id = static fn(string $raw): string => StorylineQuestRecordBuilder::scopedQuestId('original-story', $raw);
    $nodes = array_column($questline['quest_nodes'], NULL, 'quest_id');

    $this->assertSame(['clan-lost'], array_column($questline['storyline_choices'], 'choice_id'));
    $this->assertSame($id('debrief'), $questline['storyline_choices'][0]['target_quest_id']);
    $this->assertSame([], $nodes[$id('a')]['choices']);
    $this->assertSame([$id('b')], $nodes[$id('a')]['unlocks_to'], 'The task keeps its normal continuation.');
    $this->assertArrayNotHasKey('storyline_choices', $method->invoke($service, 'original-story', [['task_id' => 'a']], []));
  }

  /**
   * A decision with a single choice is a decision.
   */
  public function testDecisionWithOneChoiceCountsAsADecision(): void {
    [$service] = $this->fixture();
    $state = $service->summarizeDraftState(['payload' => ['process_flow' => ['branch_choices' => [
      ['decision_id' => 'report', 'choice_id' => 'inform-captain'],
    ]]]], []);

    $this->assertSame(1, $state['counts']['decisions']);
    $this->assertSame(1, $state['counts']['choices']);
  }

  public function testStorylineNarrativeDoesNotChangeTheActorSheetHash(): void {
    $actor = ['actor_id' => 'scout', 'role' => 'guide', 'knowledge' => 'Old rumor', 'class' => 'ranger'];
    $original = StorylineAuthoringDraftService::actorSpecHash($actor);
    $actor['role'] = 'witness';
    $actor['knowledge'] = 'New rumor';
    $this->assertSame($original, StorylineAuthoringDraftService::actorSpecHash($actor));
    $actor['class'] = 'wizard';
    $this->assertNotSame($original, StorylineAuthoringDraftService::actorSpecHash($actor));
  }

  public function testEldricAliasIsConsolidatedWithoutChangingCanonicalSource(): void {
    [$service] = $this->fixture();
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->expects($this->once())->method('libraryRow')->with('tavern_keeper')->willReturn(NULL);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $mirror);
    $payload = [
      'entry_actor_id' => 'tavern_keeper',
      'entry_broker_id' => 'tavern_keeper',
      'entry_introduction_path' => 'brokered',
      'objects' => [
        'actors' => [
          'generation_specs' => [[
            'actor_id' => 'tavern_keeper',
            'contact_id' => 'tavern_keeper',
            'display_name' => 'Eldric',
            'role' => 'quest_giver',
            'attitude' => 'indifferent',
            'affiliations' => [['institution_id' => 'gilded-tankard', 'standing' => 'leader']],
          ], [
            'actor_id' => 'npc_tavern_keeper',
            'contact_id' => 'eldric-broker',
            'display_name' => 'Eldric',
            'role' => 'broker',
            'attitude' => 'friendly',
            'motivation' => 'Introduce promising adventurers.',
            'affiliations' => [],
          ]],
          'relationships' => [[
            'source_actor_id' => 'tavern_keeper',
            'target_actor_id' => 'captain',
          ]],
        ],
      ],
      'canonical_template' => [
        'contacts' => [['entity_id' => 'tavern_keeper']],
      ],
    ];
    $normalize = new \ReflectionMethod($service, 'normalizeStorylineActorAliases');
    $normalize->setAccessible(TRUE);

    $normalized = $normalize->invoke($service, $payload);

    $this->assertSame('npc_tavern_keeper', $normalized['entry_actor_id']);
    $this->assertSame('', $normalized['entry_broker_id']);
    $this->assertSame('direct', $normalized['entry_introduction_path']);
    $this->assertCount(1, $normalized['objects']['actors']['generation_specs']);
    $actor = $normalized['objects']['actors']['generation_specs'][0];
    $this->assertSame('npc_tavern_keeper', $actor['actor_id']);
    $this->assertSame('quest_giver', $actor['role']);
    $this->assertSame('friendly', $actor['attitude']);
    $this->assertSame('Introduce promising adventurers.', $actor['motivation']);
    $this->assertSame('npc_tavern_keeper', $normalized['objects']['actors']['relationships'][0]['source_actor_id']);
    $this->assertSame('tavern_keeper', $normalized['canonical_template']['contacts'][0]['entity_id']);
  }

  /**
   * Distinct library actors retain their identities and linked sheets.
   */
  public function testExistingLegacyActorIsNotReplacedByAlias(): void {
    [$service] = $this->fixture();
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->expects($this->once())->method('libraryRow')->with('tavern_keeper')
      ->willReturn(['id' => 5605, 'uuid' => 'actor-uuid', 'version' => 8]);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'actorMirror'))->setValue($service, $mirror);
    $payload = [
      'entry_actor_id' => 'tavern_keeper',
      'objects' => [
        'actors' => [
          'generation_specs' => [
            [
              'actor_id' => 'tavern_keeper',
              'character_id' => 5605,
              'contact_id' => 'broker',
              'display_name' => 'Eldric',
              'role' => 'broker',
            ],
            [
              'actor_id' => 'npc_tavern_keeper',
              'character_id' => 5608,
              'contact_id' => 'keeper',
              'display_name' => 'Eldric',
              'role' => 'npc',
            ],
          ],
        ],
      ],
    ];
    $normalized = (new \ReflectionMethod($service, 'normalizeStorylineActorAliases'))->invoke($service, $payload);
    $this->assertSame('tavern_keeper', $normalized['entry_actor_id']);
    $this->assertSame(['tavern_keeper', 'npc_tavern_keeper'], array_column($normalized['objects']['actors']['generation_specs'], 'actor_id'));
    $this->assertSame([5605, 5608], array_column($normalized['objects']['actors']['generation_specs'], 'character_id'));
  }

  /**
   * Alias normalization fails if the actor library is unavailable.
   */
  public function testActorAliasNormalizationRequiresLibrary(): void {
    [$service] = $this->fixture();
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('storyline_actor_alias_library_unavailable');
    (new \ReflectionMethod($service, 'normalizeStorylineActorAliases'))->invoke($service, []);
  }

  /**
   * An incomplete linked item cannot disappear in a rounded hierarchy score.
   */
  public function testHierarchyDoesNotRoundIncompleteItemToFullCompletion(): void {
    [$service] = $this->fixture();
    $items = array_fill(0, 199, ['item_id' => 'item', 'purpose' => 'story']);
    $items[] = ['item_id' => 'unfinished'];
    $hierarchy = (new \ReflectionMethod($service, 'draftHierarchyStatus'))->invoke($service, [
      'payload' => ['objects' => ['items' => ['generation_specs' => $items]]],
    ]);

    $this->assertSame(99, $hierarchy['group_completion_percent']['items']);
    $this->assertSame(99, $hierarchy['completion_percent']);
  }

  public function testStorylineHierarchyPropagatesDungeonOwnerErrors(): void {
    $owner_finding = [
      'severity' => 'error',
      'code' => 'placement_overlap',
      'message' => 'Dungeon room placements overlap.',
      'route' => 'draft_command',
      'hex' => ['q' => 3, 'r' => -2],
    ];
    $owner_status = [
      'valid' => FALSE,
      'completion_percent' => 25,
      'findings' => [
        $owner_finding,
        ['severity' => 'warning', 'code' => 'district_building_no_street_access', 'message' => 'Building has no street access.'],
      ],
    ];
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('validateStorylineEndToEndContract')->willReturn([
      'valid' => TRUE,
      'errors' => [],
      'warnings' => [],
      'error_count' => 0,
      'warning_count' => 0,
      'analysis' => [],
      'stages' => [],
    ]);
    $manager->method('validateAuthoredRoomDungeonBindings')->with([])->willReturn([]);
    $dungeon_editor = $this->createMock(DungeonEditorService::class);
    $dungeon_editor->method('listDungeons')->willReturn([]);
    $dungeon_editor->method('listDrafts')->willReturn([]);
    $dungeon_editor->method('districtStartLocation')->willReturn([
      'dungeon_id' => 'district-central',
      'found' => TRUE,
      'source' => 'active_draft',
      'start_location' => [
        'world_id' => 'Forseti',
        'level_id' => 0,
        'district_id' => 'district-central',
        'tactical_hex_id' => '8e2a134892cba6f',
      ],
    ]);
    $service = new class(
      $this->createMock(Connection::class),
      $manager,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      $owner_status,
      $dungeon_editor,
    ) extends StorylineAuthoringDraftService {

      public function __construct(
        Connection $database,
        StorylineManagerService $storyline_manager,
        AccountProxyInterface $current_user,
        UuidInterface $uuid,
        TimeInterface $time,
        private array $owner_status,
        private DungeonEditorService $dungeon_editor,
      ) {
        parent::__construct($database, $storyline_manager, $current_user, $uuid, $time);
      }

      protected function dungeonEditorForValidation(): DungeonEditorService {
        return $this->dungeon_editor;
      }

      public function previewTemplateDefinition(string $draft_id): array {
        return [
          'template_id' => 'district-story',
          'metadata' => [],
          'asset_references' => [],
        ];
      }

      public function getDraft(string $draft_id): array {
        return [
          'draft_id' => $draft_id,
          'status' => 'editing',
          'payload' => [
            'entry_location_id' => 'district-central',
            'objects' => ['dungeons' => ['generation_specs' => [
              ['dungeon_id' => 'district-central'],
            ]]],
          ],
        ];
      }

      public function setOwnerStatus(array $status): void {
        $this->owner_status = $status;
      }

      protected function dungeonHierarchyStatus(string $dungeon_id): array {
        return $this->owner_status;
      }

    };

    $validation = $service->validateDraft('storyline-draft');
    $stage = array_values(array_filter(
      $validation['stages'],
      static fn(array $candidate): bool => ($candidate['stage'] ?? '') === 'district_room_validation',
    ))[0];
    $findings = $stage['findings'];
    $this->assertSame([
      $owner_finding + [
        'source_owner' => 'DungeonEditorService',
        'storyline_district_id' => 'district-central',
        'guidance_route' => 'dungeon_editor',
      ],
      [
        'severity' => 'error',
        'code' => 'storyline_district_invalid',
        'entity_type' => 'district',
        'entity_id' => 'district-central',
        'completion_percent' => 25,
        'message' => 'Primary district "district-central" is the required storyline site, but it is only 25% complete. Open it in the District Editor and finish its required authoring. Adjacent districts are optional links.',
        'route' => 'dungeon_editor',
      ],
    ], $findings);
    $this->assertFalse($stage['valid']);
    $this->assertSame('draft_command', $findings[0]['route']);
    $this->assertSame('dungeon_editor', $findings[1]['route']);

    $state = $service->summarizeDraftState(
      $service->getDraft('storyline-draft'),
      $validation,
    );
    $this->assertSame('storyline-draft-status-v1', $state['schema_version']);
    $this->assertSame($findings[0], $state['hierarchy']['findings'][0]);
    $this->assertSame('storyline_district_invalid', $state['hierarchy']['findings'][1]['code']);
    $state_stage_5 = array_values(array_filter(
      $state['stages'],
      static fn(array $row): bool => (int) ($row['stage'] ?? 0) === 5,
    ))[0];
    $this->assertSame('0%', $state_stage_5['metrics']['districts_published']);
    $this->assertSame('draft_changes_pending', $state['object_publication_attestation']);

    $service->setOwnerStatus([
      'valid' => FALSE,
      'completion_percent' => 100,
      'findings' => [$owner_finding],
    ]);
    $full_validation = $service->validateDraft('storyline-draft');
    $full_stage = array_values(array_filter(
      $full_validation['stages'],
      static fn(array $candidate): bool => ($candidate['stage'] ?? '') === 'district_room_validation',
    ))[0];
    $invalid = array_values(array_filter(
      $full_stage['findings'],
      static fn(array $candidate): bool => ($candidate['code'] ?? '') === 'storyline_district_invalid',
    ))[0];
    $this->assertSame(100, $invalid['completion_percent']);
    $this->assertStringContainsString('100% complete but not validation-clean', $invalid['message']);
    $this->assertStringNotContainsString('only 100%', $invalid['message']);
  }

  public function testStorylineValidationRequiresAnEntryLocation(): void {
    $service = $this->entryValidationService(
      ['objects' => ['dungeons' => ['generation_specs' => [['dungeon_id' => 'district-central']]]]],
      [],
    );
    foreach (['editing', 'publication'] as $profile) {
      $validation = $service->validateDraft('storyline-draft', $profile);
      $finding = $this->storylineValidationFinding($validation, 'storyline_entry_location_missing');
      $this->assertSame('error', $finding['severity']);
      $this->assertSame('draft_operation', $finding['route']);
      $this->assertStringContainsString('Entry location', $finding['message']);
      $this->assertStringContainsString('Campaign start location', $finding['message']);
      $this->assertFalse($validation['valid']);
    }
  }

  public function testBlankStorylineDoesNotReportAnEntryOrSceneError(): void {
    $service = $this->entryValidationService([], []);
    $validation = $service->validateDraft('storyline-draft', 'editing');
    $codes = array_column($validation['findings'] ?? [], 'code');

    $this->assertNotContains('storyline_entry_location_missing', $codes);
    $this->assertNotContains('scene_location_missing', $codes);
  }

  public function testStorylineValidationRejectsAnUnattachedEntryLocation(): void {
    $service = $this->entryValidationService([
      'entry_location_id' => 'missing-room',
      'objects' => [
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-central']]],
        'rooms' => ['generation_specs' => [['room_id' => 'tavern', 'dungeon_id' => 'district-central']]],
      ],
    ], []);
    $validation = $service->validateDraft('storyline-draft', 'editing');
    $finding = $this->storylineValidationFinding($validation, 'storyline_entry_location_invalid');
    $this->assertSame('error', $finding['severity']);
    $this->assertStringContainsString('missing-room', $finding['message']);
    $this->assertFalse($validation['valid']);
  }

  public function testStorylineValidationRequiresDistrictCampaignStartLocation(): void {
    $service = $this->entryValidationService([
      'entry_location_id' => 'tavern',
      'objects' => [
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-central']]],
        'rooms' => ['generation_specs' => [['room_id' => 'tavern', 'dungeon_id' => 'district-central']]],
      ],
    ], []);
    foreach (['editing', 'publication'] as $profile) {
      $validation = $service->validateDraft('storyline-draft', $profile);
      $finding = $this->storylineValidationFinding($validation, 'district_campaign_start_location_missing');
      $this->assertSame('error', $finding['severity']);
      $this->assertSame('dungeon_editor', $finding['route']);
      $this->assertSame('district', $finding['entity_type']);
      $this->assertSame('district-central', $finding['entity_id']);
      $this->assertStringContainsString('District Editor', $finding['message']);
      $this->assertStringContainsString('Campaign start location', $finding['message']);
      $this->assertFalse($validation['valid']);
    }
  }

  public function testStorylineValidationAcceptsAnEntryWithACampaignStartLocation(): void {
    $service = $this->entryValidationService([
      'entry_location_id' => 'tavern',
      'objects' => [
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-central']]],
        'rooms' => ['generation_specs' => [['room_id' => 'tavern', 'dungeon_id' => 'district-central']]],
      ],
    ], [
      'dungeon_id' => 'district-central',
      'found' => TRUE,
      'source' => 'active_draft',
      'start_location' => [
        'world_id' => 'Forseti',
        'level_id' => 0,
        'district_id' => 'district-central',
        'tactical_hex_id' => '8e2a134892cba6f',
      ],
    ]);
    $validation = $service->validateDraft('storyline-draft', 'publication');
    $codes = array_column($this->storylineValidationStage($validation)['findings'], 'code');
    $this->assertNotContains('storyline_entry_location_missing', $codes);
    $this->assertNotContains('storyline_entry_location_invalid', $codes);
    $this->assertNotContains('district_campaign_start_location_missing', $codes);
  }

  private function entryValidationService(array $payload, array $start_location): StorylineAuthoringDraftService {
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('validateStorylineEndToEndContract')->willReturn([
      'valid' => TRUE,
      'errors' => [],
      'warnings' => [],
      'error_count' => 0,
      'warning_count' => 0,
      'analysis' => [],
      'stages' => [],
    ]);
    $manager->method('validateAuthoredRoomDungeonBindings')->willReturn([]);
    $dungeon_editor = $this->createMock(DungeonEditorService::class);
    $dungeon_editor->method('listDungeons')->willReturn([]);
    $dungeon_editor->method('listDrafts')->willReturn([]);
    $dungeon_editor->method('districtStartLocation')->willReturn($start_location);
    return new class(
      $this->createMock(Connection::class),
      $manager,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      $payload,
      $dungeon_editor,
    ) extends StorylineAuthoringDraftService {

      public function __construct(
        Connection $database,
        StorylineManagerService $storyline_manager,
        AccountProxyInterface $current_user,
        UuidInterface $uuid,
        TimeInterface $time,
        private array $payload,
        private DungeonEditorService $dungeon_editor,
      ) {
        parent::__construct($database, $storyline_manager, $current_user, $uuid, $time);
      }

      protected function dungeonEditorForValidation(): DungeonEditorService {
        return $this->dungeon_editor;
      }

      public function previewTemplateDefinition(string $draft_id): array {
        return [
          'template_id' => 'entry-story',
          'metadata' => [],
          'asset_references' => [],
        ];
      }

      public function getDraft(string $draft_id): array {
        return [
          'draft_id' => $draft_id,
          'status' => 'editing',
          'payload' => $this->payload,
        ];
      }

      protected function dungeonHierarchyStatus(string $dungeon_id): array {
        return ['valid' => TRUE, 'completion_percent' => 100, 'findings' => [], 'rooms' => []];
      }

      protected function roomHierarchyStatus(string $room_id): array {
        return ['valid' => TRUE, 'completion_percent' => 100, 'findings' => []];
      }

    };
  }

  private function storylineValidationFinding(array $validation, string $code): array {
    $findings = array_values(array_filter(
      $this->storylineValidationStage($validation)['findings'],
      static fn(array $finding): bool => ($finding['code'] ?? '') === $code,
    ));
    $this->assertCount(1, $findings, 'Expected exactly one finding with code ' . $code);
    return $findings[0];
  }

  private function storylineValidationStage(array $validation): array {
    $stages = array_values(array_filter(
      $validation['stages'],
      static fn(array $stage): bool => ($stage['stage'] ?? '') === 'district_room_validation',
    ));
    $this->assertCount(1, $stages);
    return $stages[0];
  }

  /**
   * A published draft's authoring score is not object publication proof.
   */
  public function testDraftStatusSeparatesAuthoringFromObjectAttestation(): void {
    [$service] = $this->fixture();
    foreach (['editing', 'published'] as $status) {
      $validation = [
        'valid' => TRUE,
        'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
        'hierarchy' => ['dungeons' => [], 'unique_rooms' => [], 'rooms' => [], 'group_completion_percent' => ['actors' => 100, 'items' => 100]],
        'pending_publication' => [],
      ];
      $state = $service->summarizeDraftState(['status' => $status, 'payload' => []], $validation);
      $this->assertSame('authoring', $state['completion_scope']);
      $this->assertSame('draft_changes_pending', $state['object_publication_attestation']);
      $stage_8 = array_column($state['stages'], NULL, 'stage')[8];
      $this->assertSame(100, $stage_8['completion_percent']);
      $this->assertFalse($stage_8['metrics']['storyline_published']);
    }
    $published = $service->summarizeDraftState([
      'status' => 'published',
      'published_template_id' => 'storyline-published',
      'payload' => [],
    ], [
      'valid' => TRUE,
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
      'hierarchy' => ['dungeons' => [], 'unique_rooms' => [], 'rooms' => [], 'group_completion_percent' => ['actors' => 100, 'items' => 100]],
      'pending_publication' => [],
    ]);
    $this->assertSame('published', $published['object_publication_attestation']);
    $stage_8 = array_column($published['stages'], NULL, 'stage')[8];
    $this->assertSame(100, $stage_8['completion_percent']);
    $this->assertTrue($stage_8['metrics']['storyline_published']);
  }

  public function testActorStageUsesValidatedChildCompletion(): void {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchCol')->willReturn(['scout']);
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);
    $service = new StorylineAuthoringDraftService(
      $database,
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    );
    $actor = [
      'contact_id' => 'scout', 'actor_id' => 'scout',
      'role' => 'scout', 'display_name' => 'Original Scout',
      'character_id' => 77,
    ];
    $actor['character_sheet_spec_hash'] = StorylineAuthoringDraftService::actorSpecHash($actor);
    $draft = ['payload' => ['objects' => ['actors' => ['generation_specs' => [$actor]]]]];
    foreach ([88 => 97, 100 => 100] as $child_completion => $expected) {
      $state = $service->summarizeDraftState($draft, ['hierarchy' => [
        'valid' => $child_completion === 100,
        'completion_percent' => $child_completion,
        'group_completion_percent' => ['actors' => $child_completion],
      ]]);
      $stage = array_column($state['stages'], NULL, 'stage')[4];
      $this->assertSame($expected, $stage['completion_percent']);
      $this->assertSame($child_completion === 100, $stage['complete']);
      $this->assertSame($child_completion === 100 ? 4 : 3, $stage['complete_checks']);
    }
  }

  public function testDraftProjectionRefreshesLinkedActorSheetAncestry(): void {
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('getDraft')->with(5841)->willReturn([
      'revision' => 7,
      'payload' => [
        'name' => 'Gribbles Rindsworth',
        'class' => 'rogue',
        'ancestry' => 'goblin',
        'level' => 3,
        'alignment' => 'CN',
        'portrait_url' => '/files/gribbles.png',
      ],
    ]);
    $service = new StorylineAuthoringDraftService(
      $this->createMock(Connection::class),
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      NULL, NULL, NULL, NULL, NULL,
      $characters,
    );
    $project = new \ReflectionMethod($service, 'projectOwnership');
    $project->setAccessible(TRUE);
    $draft = $project->invoke($service, [
      'owner_uid' => 0,
      'status' => 'editing',
      'payload' => [
        'objects' => [
          'actors' => [
            'generation_specs' => [[
              'actor_id' => 'gribbles_rindsworth',
              'display_name' => 'Gribbles Rindsworth',
              'character_id' => 5841,
              'character_sheet_revision' => 5,
              'class' => 'rogue',
              'ancestry' => 'human',
              'level' => 3,
            ]],
          ],
        ],
      ],
    ]);
    $actor = $draft['payload']['objects']['actors']['generation_specs'][0];

    $this->assertSame('goblin', $actor['ancestry']);
    $this->assertSame(7, $actor['character_sheet_revision']);
    $this->assertSame(StorylineAuthoringDraftService::actorSpecHash($actor), $actor['character_sheet_spec_hash']);
  }

  public function testCreatureSheetProjectionOmitsUnsetOptionalTraits(): void {
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('getDraft')->with(77)->willReturn([
      'revision' => 1,
      'payload' => [
        'name' => 'Drain Swarm', 'class' => 'creature',
        'ancestry' => '', 'alignment' => '', 'level' => 2,
        'portrait_url' => '/files/swarm.png',
      ],
    ]);
    $service = new StorylineAuthoringDraftService(
      $this->createMock(Connection::class),
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      NULL, NULL, NULL, NULL, NULL, $characters,
    );
    $actor = [
      'contact_id' => 'swarm', 'actor_id' => 'swarm', 'role' => 'creature',
      'display_name' => 'Drain Swarm', 'character_id' => 77,
      'ancestry' => 'old-trait', 'alignment' => 'N',
    ];
    $method = new \ReflectionMethod($service, 'projectLinkedActorSheet');
    $method->invokeArgs($service, [&$actor]);

    $this->assertArrayNotHasKey('alignment', $actor);
    $this->assertArrayNotHasKey('ancestry', $actor);
    $this->assertSame('creature', $actor['class']);
    $schema = json_decode(file_get_contents(__DIR__ . '/../../../../config/schemas/storyline_authoring_draft.schema.json'), TRUE);
    $validator = new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator();
    $this->assertSame([], $validator->validate($schema['$defs']['actor'], $actor));
  }

  public function testDraftProjectionAdoptsCanonicalSheetWhenTemplateLinkIsMissing(): void {
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('getDraft')->with(5841)->willReturn([
      'revision' => 7,
      'payload' => [
        'name' => 'Gribbles Rindsworth',
        'class' => 'rogue',
        'ancestry' => 'goblin',
        'level' => 3,
        'alignment' => 'CN',
        'portrait_url' => '/files/gribbles.png',
      ],
    ]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('gribbles_rindsworth')->willReturn(['id' => 5841]);
    $service = new StorylineAuthoringDraftService(
      $this->createMock(Connection::class),
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      NULL, NULL, NULL, NULL, NULL,
      $characters,
      NULL,
      $mirror,
    );
    $project = new \ReflectionMethod($service, 'projectOwnership');
    $project->setAccessible(TRUE);
    $draft = $project->invoke($service, [
      'owner_uid' => 0,
      'status' => 'editing',
      'payload' => [
        'objects' => [
          'actors' => [
            'generation_specs' => [[
              'actor_id' => 'gribbles_rindsworth',
              'display_name' => 'Gribbles Rindsworth',
            ]],
          ],
        ],
      ],
    ]);
    $actor = $draft['payload']['objects']['actors']['generation_specs'][0];

    $this->assertSame(5841, $actor['character_id']);
    $this->assertSame(7, $actor['character_sheet_revision']);
    $this->assertSame('goblin', $actor['ancestry']);
  }

  public function testCreaturePlaceAffiliationsDoNotRequireInventedPersonalTies(): void {
    $service = new StorylineAuthoringDraftService(
      $this->createMock(Connection::class),
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    );
    $warnings = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'actorTieWarnings');
    $place = ['institution_id' => 'natural-place', 'domain' => 'place', 'name' => 'Natural Place'];
    $actor = static fn(string $id, string $role, array $affiliations): array => [
      'actor_id' => $id,
      'display_name' => ucfirst($id),
      'role' => $role,
      'affiliations' => $affiliations,
    ];
    $affiliation = [['institution_id' => 'natural-place', 'standing' => 'member']];
    $payload = ['objects' => [
      'institutions' => [$place],
      'actors' => ['generation_specs' => [
        $actor('swarm-one', 'creature', $affiliation),
        $actor('swarm-two', 'creature', $affiliation),
      ]],
    ]];
    $this->assertSame([], $warnings->invoke($service, $payload));

    $payload['objects']['actors']['generation_specs'][] = $actor('scout', 'contact', $affiliation);
    $payload['objects']['actors']['generation_specs'][] = $actor('untied', 'creature', []);
    $result = implode(' ', $warnings->invoke($service, $payload));
    $this->assertStringContainsString('Scout, Untied', $result);
    $this->assertStringNotContainsString('Swarm-one', $result);
    $payload['objects']['actors']['relationships'] = [['source_actor_id' => 'scout', 'target_actor_id' => 'untied']];
    $result = implode(' ', $warnings->invoke($service, $payload));
    $this->assertStringNotContainsString('no relationship', $result);
    $this->assertStringContainsString('no institution', $result);
  }

  /**
   * Institutions are stage 3: defined for a cast, peopled, and tied to it.
   */
  public function testInstitutionsStageFollowsTheCastsTies(): void {
    // 'veteran' was in the library before the draft, so it need not be tied.
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchCol')->willReturn(['veteran']);
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);
    $service = new StorylineAuthoringDraftService(
      $database,
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    );
    $actor = static fn(string $id, array $affiliations = []): array => [
      'contact_id' => $id, 'actor_id' => $id, 'role' => 'scout', 'display_name' => ucfirst($id),
    ] + ($affiliations === [] ? [] : ['affiliations' => $affiliations]);
    $state = static fn(array $actors, ?array $institutions): array => $service->summarizeDraftState(['payload' => ['objects' => [
      'actors' => ['generation_specs' => $actors],
    ] + ($institutions === NULL ? [] : ['institutions' => $institutions])]], []);
    $stage = static fn(array $state): array => array_column($state['stages'], NULL, 'stage')[3];
    $clan = ['institution_id' => 'institution_kin_blackroot-clan', 'domain' => 'family', 'name' => 'Blackroot Clan'];
    $guard = ['institution_id' => 'institution_state_town-guard', 'domain' => 'security', 'name' => 'Town Guard', 'stances' => [
      ['toward_institution_id' => $clan['institution_id'], 'attitude' => 'hostile'],
    ]];

    $none = $state([$actor('grubba'), $actor('nikka'), $actor('veteran')], NULL);
    $this->assertSame([
      'Identity and premise', 'Progression and conflict', 'Institutions', 'Actors and relationships',
      'Dungeons and rooms', 'Items and prerequisites', 'Composition and validation', 'Canonical review and creation',
    ], array_column($none['stages'], 'label'));
    $this->assertSame(['institutions' => 0, 'cast_tied' => '0/3', 'stances' => 0], $stage($none)['metrics']);
    $this->assertSame(1, $stage($none)['complete_checks']);
    $this->assertContains('At least one institution', $none['missing_content']);
    $this->assertContains('Every new cast member is tied to an institution', $none['missing_content']);
    $this->assertNotContains('Every institution has a cast member', $none['missing_content']);

    $partial = $state([$actor('grubba', [['institution_id' => $clan['institution_id'], 'standing' => 'leader']]), $actor('nikka'), $actor('veteran')], [$clan, $guard]);
    $this->assertSame(['institutions' => 2, 'cast_tied' => '1/3', 'stances' => 1], $stage($partial)['metrics']);
    $this->assertSame(2, $partial['counts']['institutions']);
    $this->assertSame(1, $stage($partial)['complete_checks'], 'The guard has no member and Nikka has no institution.');

    $tied = $state([
      $actor('grubba', [['institution_id' => $clan['institution_id'], 'standing' => 'leader']]),
      $actor('nikka', [['institution_id' => $guard['institution_id'], 'standing' => 'ally']]),
      $actor('veteran'),
    ], [$clan, $guard]);
    $this->assertTrue($stage($tied)['complete'], 'A library character need not be tied.');
    $this->assertSame('2/3', $stage($tied)['metrics']['cast_tied']);

    $this->assertTrue($stage($state([$actor('grubba')], NULL))['complete'], 'A cast of one needs no institution.');
  }

  /**
   * New storyline-wide choices are independent decisions.
   */
  public function testNewStorylineWideChoicesGetSeparateDecisions(): void {
    [$service] = $this->fixture();
    $append = static fn(string $label): array => [
      'type' => 'append',
      'path' => '/process_flow/branch_choices',
      'value' => [
        'source_task_id' => '',
        'label' => $label,
        'trigger' => ['type' => 'gm_decision', 'condition' => 'The condition holds.', 'source_id' => 'clan'],
        'effects' => ['summary' => 'The story turns.', 'actors' => [], 'environment' => [], 'storyline' => []],
        'terminal' => TRUE,
      ],
    ];
    $plan = $service->planDraftOperations('draft-1', 12, [$append('Clan lost'), $append('Captain killed')]);
    $choices = $plan['payload']['process_flow']['branch_choices'];
    $this->assertNotSame($choices[0]['decision_id'], $choices[1]['decision_id']);
  }

  /**
   * Stage routes advertise whether work steps or remediation should fix them.
   */
  public function testValidationStageRoutesExposeFixPathContract(): void {
    $routes = (new \ReflectionClass(StorylineAuthoringDraftService::class))
      ->getConstant('STAGE_FIX_ROUTES');
    $this->assertSame('draft_operation', $routes['schema']);
    $this->assertSame('draft_operation', $routes['questline_progression']);
    $this->assertSame('draft_operation', $routes['objective_control_chain']);
    $this->assertSame('draft_operation', $routes['task_contracts']);
    $this->assertSame('dungeon_editor', $routes['authored_room_district_bindings']);
    $this->assertSame('draft_operation', $routes['authored_questline_edges']);
  }

  /**
   * Publication writes one quest record per task, built from the task's rows.
   */
  public function testPublicationWritesEachTasksQuestRecordFromItsOwnRows(): void {
    $written = [];
    $quest_templates = $this->createMock(CanonicalQuestTemplateService::class);
    $quest_templates->method('saveStorylineQuestRecord')->willReturnCallback(static function (array $record) use (&$written): array {
      $written[] = $record;
      return ['template_id' => $record['template_id'], 'version' => $record['version'], 'source_hash' => str_repeat('a', 64), 'created' => TRUE];
    });
    $quest_templates->method('publishStorylineQuestVersion')
      ->willReturnCallback(static fn(string $id, string $version): array => [
        'template_id' => $id, 'version' => $version, 'source_hash' => str_repeat('a', 64),
      ]);
    $service = new StorylineAuthoringDraftService(
      $this->createMock(Connection::class),
      $this->createMock(StorylineManagerService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      NULL,
      $quest_templates,
      ObjectiveTypeTestFactory::service(),
    );
    $publish = new \ReflectionMethod($service, 'publishTaskQuestRecords');
    $publish->setAccessible(TRUE);
    $row = static fn(string $id, string $task): array => [
      'objective_id' => $id, 'task_id' => $task, 'type' => 'interact', 'target' => 'captain',
      'description' => 'Tell the captain.', 'next_step' => 'Speak with the captain.',
    ];
    $payload = ['process_flow' => [
      'tasks' => [['task_id' => 'report-in', 'chapter_id' => 'c', 'scene_id' => 's'], ['task_id' => 'debrief', 'chapter_id' => 'c', 'scene_id' => 's']],
      'objectives' => [$row('tell', 'report-in'), $row('listen', 'debrief'), $row('answer', 'debrief')],
    ]];
    $receipts = $publish->invoke($service, $payload, 'the-clans-blight');

    $this->assertSame([
      StorylineQuestRecordBuilder::scopedQuestId('the-clans-blight', 'report-in'),
      StorylineQuestRecordBuilder::scopedQuestId('the-clans-blight', 'debrief'),
    ], array_column($receipts, 'template_id'));
    $this->assertSame(['tell'], array_column($written[0]['objectives_schema'][0]['objectives'], 'objective_id'));
    $this->assertSame(['listen', 'answer'], array_column($written[1]['objectives_schema'][0]['objectives'], 'objective_id'));
    $this->assertSame('the-clans-blight', $written[1]['storyline_template_id']);

    // A task with no objective fails the publication; nothing is generated.
    $payload['process_flow']['tasks'][] = ['task_id' => 'no-objective'];
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('storyline_quest_record_objective_required:no-objective');
    $publish->invoke($service, $payload, 'the-clans-blight');
  }

  public function testPublicationPersistsQuestSourceCapturesAndReplaysLegacyReceipts(): void {
    [$service, $database] = $this->publicationReceiptFixture([
      'template_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in'),
      'version' => '1.0.0', 'source_hash' => str_repeat('a', 64), 'created' => TRUE,
    ]);
    $result = $service->publishDraft('draft-1', 1);
    $captures = [[
      'quest_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in'),
      'version' => '1.0.0',
    ]];
    $this->assertSame($captures, $result['publication_receipt']['quest_source_captures']);
    $this->assertSame($captures, $result['template']['template_data']['metadata']['quest_source_captures']);
    $saved = json_decode($database->query('SELECT publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($captures, $saved['quest_source_captures']);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {quest_writes}')->fetchField());
    $this->assertSame($saved, $service->publishDraft('draft-1', 1)['publication_receipt']);

    unset($saved['quest_source_captures']);
    $database->update('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'publication_receipt' => json_encode($saved, JSON_THROW_ON_ERROR),
    ])->execute();
    $replay = $service->publishDraft('draft-1', 1);
    $this->assertTrue($replay['idempotent_replay']);
    $this->assertSame($saved, $replay['publication_receipt']);
  }

  public function testPublicationRollsBackWhenQuestSourceReceiptIsIncomplete(): void {
    foreach ([
      ['template_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in'), 'created' => TRUE],
      ['template_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'other-quest'), 'version' => '1.0.0', 'source_hash' => str_repeat('a', 64), 'created' => TRUE],
      ['template_id' => StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in'), 'version' => '2.0.0', 'source_hash' => str_repeat('a', 64), 'created' => TRUE],
    ] as $receipt) {
      [$service, $database] = $this->publicationReceiptFixture($receipt);
      try {
        $service->publishDraft('draft-1', 1);
        $this->fail('A publication must not persist an incomplete or mismatched quest source capture.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_publication_quest_source_receipt_invalid', $exception->getMessage());
      }
      $row = $database->query('SELECT status, publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchAssoc();
      $this->assertSame('editing', $row['status']);
      $this->assertNull($row['publication_receipt']);
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {quest_writes}')->fetchField());
    }
  }

  public function testStandaloneQuestPublishRollsBackEarlierWrittenQuestRows(): void {
    [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $payload->payload['process_flow']['tasks'][] = [
      'task_id' => 'invalid-task', 'goal_text' => 'Invalid objective',
    ];
    $payload->payload['process_flow']['objectives'][] = [
      'task_id' => 'invalid-task', 'objective_id' => 'bad-objective', 'type' => 'dance',
      'target' => 'floor', 'description' => 'Dance.', 'next_step' => 'Dance.',
    ];
    try {
      $service->publishDraftQuestTemplates('draft-1', 1, ['report-in', 'invalid-task']);
      $this->fail('Expected invalid objective to abort standalone quest publication.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringStartsWith(
        'storyline_publication_quest_objective_invalid:invalid-task:',
        $exception->getMessage(),
      );
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
    $row = $database->query('SELECT status, publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchAssoc();
    $this->assertSame('editing', $row['status']);
    $this->assertNull($row['publication_receipt']);
  }

  public function testStandaloneQuestPublishRejectsInvalidTaskBindingsAndContractsBeforeWrites(): void {
    $cases = [
      'completion criteria' => static function (object $payload): void {
        $payload->payload['process_flow']['objectives'][0]['completion_criteria'] = [
          'kind' => 'count', 'metric' => '', 'description' => '', 'target_count' => 0,
        ];
      },
      'destination' => static function (object $payload): void {
        $payload->payload['process_flow']['objectives'][] = [
          'task_id' => 'report-in', 'objective_id' => 'escort', 'type' => 'escort',
          'destination' => 'missing-room', 'description' => 'Escort the captain.',
        ];
      },
      'dependency' => static function (object $payload): void {
        $payload->payload['process_flow']['tasks'][0]['unlocks_after'] = ['missing-task'];
      },
      'prerequisite' => static function (object $payload): void {
        $payload->payload['process_flow']['tasks'][0]['quest_metadata'] = [
          'prerequisites' => ['items' => [['item_id' => 'missing-item', 'quantity' => 1]]],
        ];
      },
      'giver' => static function (object $payload): void {
        $payload->payload['entry_actor_id'] = 'missing-giver';
      },
      'entry destination' => static function (object $payload): void {
        $payload->payload['entry_location_id'] = 'missing-room';
      },
      'reward' => static function (object $payload): void {
        $payload->payload['process_flow']['quest_defaults'] = [
          'rewards' => ['items' => [['item_id' => 'missing-item', 'quantity' => 1]]],
        ];
      },
    ];

    foreach ($cases as $contract => $mutate) {
      [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
      $mutate($payload);
      $failed = FALSE;
      try {
        $service->publishDraftQuestTemplates('draft-1', 1, ['report-in']);
      }
      catch (\DomainException | \InvalidArgumentException | \UnexpectedValueException) {
        $failed = TRUE;
      }
      $this->assertTrue($failed, sprintf('The invalid %s contract must abort publication.', $contract));

      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField(), $contract);
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField(), $contract);
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField(), $contract);
      $row = $database->query('SELECT status, publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchAssoc();
      $this->assertSame('editing', $row['status'], $contract);
      $this->assertNull($row['publication_receipt'], $contract);
    }
  }

  public function testPublicationCapturesRealTransactionalQuestSource(): void {
    [$service, $database] = $this->publicationReceiptFixture([], TRUE);
    $result = $service->publishDraft('draft-1', 1);
    $receipt = $result['publication_receipt'];
    $capture = $receipt['quest_source_captures'][0];
    $this->assertSame('1.0.1', $capture['version']);
    $this->assertSame([$capture], $result['template']['template_data']['metadata']['quest_source_captures']);
    $publication = (new \Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage($database))
      ->load('story', $receipt['publication_id']);
    $this->assertSame([$capture], $publication['template_data']['metadata']['quest_source_captures']);
    $this->assertSame('published-v1', $publication['template_data']['metadata']['quest_capture_contract']);
    $quest_authority = new CanonicalQuestTemplateService($database);
    $quest = $quest_authority->requirePublishedQuestTemplateRow($capture['quest_id'], $capture['version']);
    $this->assertSame('story', $quest['storyline_template_id']);
    $this->assertSame(StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in'), $quest['template_id']);
    $database->delete('dc_canonical_quests')->execute();
    $this->assertSame($quest, $quest_authority->requirePublishedQuestTemplateRow($capture['quest_id'], $capture['version']));
    $this->assertSame($receipt, $service->publishDraft('draft-1', 1)['publication_receipt']);
  }

  public function testPublicationRejectsProjectedQuestObjectiveViolations(): void {
    [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $payload->payload['process_flow']['objectives'][0]['type'] = 'dance';
    try {
      $service->publishDraft('draft-1', 1);
      $this->fail('Expected projected quest objective validation to reject publication.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringStartsWith('storyline_publication_quest_objective_invalid:report-in:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
    $status = $database->query('SELECT status FROM {dungeoncrawler_content_storyline_authoring_drafts} WHERE draft_id = :id', [':id' => 'draft-1'])->fetchField();
    $this->assertSame('editing', $status);
  }

  public function testPublicationCapturesActorVersionInTheSameTransaction(): void {
    $definition = [
      'template_id' => 'story', 'metadata' => [],
      'contacts' => [['entity_type' => 'campaign_npc', 'entity_id' => 'guide', 'display_name' => 'Guide']],
      'asset_references' => [['asset_type' => 'item', 'asset_id' => 'lantern']],
    ];
    foreach ([FALSE, TRUE] as $fail_save) {
      [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE, $fail_save, $definition);
      require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
      $database->schema()->createTable('dc_campaign_characters', dungeoncrawler_content_schema()['dc_campaign_characters']);
      $database->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
      $database->schema()->createTable('dungeoncrawler_content_registry', dungeoncrawler_content_schema()['dungeoncrawler_content_registry']);
      $database->schema()->createTable('dc_canonical_item_publications', dungeoncrawler_content_schema()['dc_canonical_item_publications']);
      $database->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => 'item', 'content_id' => 'lantern', 'version' => '1.0.0',
        'name' => 'Lantern', 'schema_data' => '{"description":"A light"}',
      ])->execute();
      $database->insert('dc_campaign_characters')->fields([
        'uuid' => 'guide-uuid', 'campaign_id' => 0, 'instance_id' => 'guide',
        'type' => 'npc', 'name' => 'Guide', 'status' => 1, 'lifecycle_state' => 'canonical_template',
        'character_data' => '{"canonical_actor_version":"1.0.0","backstory":"Original"}',
        'state_data' => '{}',
      ])->execute();
      $draft = $service->buildCampaignDraftSource([
        'draft_id' => '69c6ac1f-5a02-4c0d-baea-a357c233ca1c', 'revision' => 1,
        'payload' => $payload->payload,
      ]);
      $this->assertSame([['actor_id' => 'guide', 'version' => '1.0.0']], $draft['template_data']['metadata']['actor_source_captures']);
      $this->assertSame([['item_id' => 'lantern', 'version' => '1.0.0']], $draft['template_data']['metadata']['item_source_captures']);
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_actor_publications}')->fetchField());
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_item_publications}')->fetchField());
      if ($fail_save) {
        try {
          $service->publishDraft('draft-1', 1);
          $this->fail('A failed storyline publication must roll back actor capture.');
        }
        catch (\RuntimeException $exception) {
          $this->assertSame('template_save_failed', $exception->getMessage());
        }
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_actor_publications}')->fetchField());
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_item_publications}')->fetchField());
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
        $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
        $draft_row = $database->query('SELECT status, publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchAssoc();
        $this->assertSame('editing', $draft_row['status']);
        $this->assertNull($draft_row['publication_receipt']);
        continue;
      }
      $result = $service->publishDraft('draft-1', 1);
      $metadata = $result['template']['template_data']['metadata'];
      $this->assertSame('published-v1', $metadata['actor_capture_contract']);
      $this->assertSame([['actor_id' => 'guide', 'version' => '1.0.0']], $metadata['actor_source_captures']);
      $this->assertSame([['item_id' => 'lantern', 'version' => '1.0.0']], $metadata['item_source_captures']);
      $item = (new \Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage($database))->load('lantern', '1.0.0');
      $this->assertSame('{"description":"A light"}', $item['schema_data']);
      $stored = (new \Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage($database))->load('guide', '1.0.0');
      $this->assertSame('Original', json_decode($stored['character_data'], TRUE)['backstory']);
    }
  }

  /**
   * Unchanged quest content reuses the latest publication; changed content
   * publishes the next patch without modifying published rows.
   */
  public function testQuestPublicationReusesUnchangedSourceAndPatchesChanges(): void {
    [, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $authority = new CanonicalQuestTemplateService($database);
    $builder = new StorylineQuestRecordBuilder(ObjectiveTypeTestFactory::service());
    $task = $payload->payload['process_flow']['tasks'][0];
    $objectives = $payload->payload['process_flow']['objectives'];
    $record = $builder->questRecord($task, $objectives, $payload->payload, 'story');
    $publish = function (array $record) use ($authority, $database): array {
      $transaction = $database->startTransaction();
      try {
        $saved = $authority->saveStorylineQuestRecord($record);
        $published = $authority->publishStorylineQuestVersion(
          $record['template_id'], $saved['version'], 'story',
        );
        unset($transaction);
        return [$saved, $published];
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
    };

    [$first_saved, $first] = $publish($record);
    $this->assertTrue($first_saved['created']);
    $this->assertSame('1.0.1', $first['version']);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());

    [$second_saved, $second] = $publish($record);
    $this->assertFalse($second_saved['created']);
    $this->assertSame($first, $second);
    [$third_saved, $third] = $publish($record);
    $this->assertFalse($third_saved['created']);
    $this->assertSame($first, $third);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());

    $changed = $record;
    $changed['name'] = 'Speak with the captain now';
    [, $patched] = $publish($changed);
    $this->assertSame('1.0.2', $patched['version']);
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $load_source = static function (string $version) use ($database, $record): array {
      $encoded = $database->query(
        'SELECT s.source_data FROM {dc_canonical_quest_publications} p JOIN {dc_canonical_quest_source_versions} s ON s.source_hash = p.source_hash WHERE p.template_id = :id AND p.version = :version',
        [':id' => $record['template_id'], ':version' => $version],
      )->fetchField();
      return json_decode((string) $encoded, TRUE, 512, JSON_THROW_ON_ERROR)['source'];
    };
    $original_source = $load_source('1.0.1');
    $patched_source = $load_source('1.0.2');
    $this->assertSame('Speak with the captain', $original_source['name']);
    $this->assertSame('Speak with the captain now', $patched_source['name']);
    [, $repeat] = $publish($changed);
    $this->assertSame($patched, $repeat);
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
  }

  /**
   * Create-only quest writes return the complete existing source receipt.
   */
  public function testCreateOnlyQuestReceiptIsCompleteOnReplay(): void {
    [, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $authority = new CanonicalQuestTemplateService($database);
    $builder = new StorylineQuestRecordBuilder(ObjectiveTypeTestFactory::service());
    $record = $builder->questRecord(
      $payload->payload['process_flow']['tasks'][0],
      $payload->payload['process_flow']['objectives'],
      $payload->payload,
      'story',
    );
    $create = function () use ($authority, $record, $database): array {
      $transaction = $database->startTransaction();
      try {
        $receipt = $authority->saveStorylineQuestRecord($record, TRUE);
        unset($transaction);
        return $receipt;
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
    };
    $first = $create();
    $this->assertTrue($first['created']);
    $this->assertSame('1.0.0', $first['version']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first['source_hash']);
    $second = $create();
    $this->assertFalse($second['created']);
    $this->assertSame($first['template_id'], $second['template_id']);
    $this->assertSame($first['version'], $second['version']);
    $this->assertSame($first['source_hash'], $second['source_hash']);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());

    $transaction = $database->startTransaction();
    try {
      $saved = $authority->saveStorylineQuestRecord($record);
      $published = $authority->publishStorylineQuestVersion($record['template_id'], $saved['version'], 'story');
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    $third = $create();
    $this->assertFalse($third['created']);
    $this->assertSame($published['version'], $third['version']);
    $this->assertSame($published['source_hash'], $third['source_hash']);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
  }

  /**
   * Draft republish reuses the quest publication when nothing changed and
   * publishes a new patch when task objective content changes.
   */
  public function testDraftRepublishReusesUnchangedQuestAndPatchesEditedQuest(): void {
    [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $reset_draft = static function () use ($database): void {
      $database->update('dungeoncrawler_content_storyline_authoring_drafts')->fields([
        'status' => 'editing',
        'publication_receipt' => NULL,
        'published_template_id' => NULL,
        'published_at' => NULL,
        'revision' => 1,
      ])->execute();
    };
    $first = $service->publishDraft('draft-1', 1);
    $this->assertSame([['quest_id' => $scoped_id, 'version' => '1.0.1']],
      $first['publication_receipt']['quest_source_captures']);
    $publication_hash = $database->query(
      'SELECT source_hash FROM {dc_canonical_quest_publications} WHERE template_id = :id',
      [':id' => $scoped_id],
    )->fetchField();
    $reset_draft();
    $second = $service->publishDraft('draft-1', 1);
    $this->assertSame([['quest_id' => $scoped_id, 'version' => '1.0.1']],
      $second['publication_receipt']['quest_source_captures']);
    $this->assertSame($publication_hash, $database->query(
      'SELECT source_hash FROM {dc_canonical_quest_publications} WHERE template_id = :id',
      [':id' => $scoped_id],
    )->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());

    $payload->payload['process_flow']['objectives'][0]['description'] = 'Speak clearly.';
    $reset_draft();
    $third = $service->publishDraft('draft-1', 1);
    $this->assertSame([['quest_id' => $scoped_id, 'version' => '1.0.2']],
      $third['publication_receipt']['quest_source_captures']);
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $load_objective = static function (string $version) use ($database, $scoped_id): string {
      $encoded = $database->query(
        'SELECT s.source_data FROM {dc_canonical_quest_publications} p JOIN {dc_canonical_quest_source_versions} s ON s.source_hash = p.source_hash WHERE p.template_id = :id AND p.version = :version',
        [':id' => $scoped_id, ':version' => $version],
      )->fetchField();
      $source = json_decode((string) $encoded, TRUE, 512, JSON_THROW_ON_ERROR)['source'];
      $objectives = json_decode($source['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
      return $objectives[0]['objectives'][0]['description'];
    };
    $this->assertSame('Speak with the captain.', $load_objective('1.0.1'));
    $this->assertSame('Speak clearly.', $load_objective('1.0.2'));
  }

  /**
   * Prerequisites follow the quest instance's immutable source version.
   */
  public function testPublishedQuestVersionsKeepDistinctPrerequisites(): void {
    [, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $database->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY, campaign_id INTEGER, quest_id TEXT, source_template_id TEXT, template_version TEXT, quest_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, level INTEGER, character_data TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 7,
      'campaign_id' => 1,
      'instance_id' => 'player',
      'level' => 2,
      'character_data' => '{}',
    ])->execute();
    $authority = new CanonicalQuestTemplateService($database);
    $builder = new StorylineQuestRecordBuilder(ObjectiveTypeTestFactory::service());
    $task = $payload->payload['process_flow']['tasks'][0];
    $objectives = $payload->payload['process_flow']['objectives'];
    $record = $builder->questRecord($task, $objectives, $payload->payload, 'story');
    foreach ([1, 3] as $index => $level) {
      $record['prerequisites'] = ['level_min' => $level];
      $transaction = $database->startTransaction();
      $source = $authority->saveStorylineQuestRecord($record);
      $publication = $authority->publishStorylineQuestVersion(
        $record['template_id'], $source['version'], 'story',
      );
      unset($transaction);
      $database->insert('dc_campaign_quests')->fields([
        'id' => $index + 1,
        'campaign_id' => 1,
        'quest_id' => 'instance-' . $index,
        'source_template_id' => $record['template_id'],
        'template_version' => $publication['version'],
        'quest_data' => json_encode(['prerequisites' => $record['prerequisites']], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $validator = new QuestValidatorService($database, $logger_factory, $authority);
    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance-0', 7));
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Level 3+ required']],
      $validator->validatePrerequisites(1, 'instance-1', 7),
    );
    $database->update('dc_canonical_quests')->fields(['prerequisites' => '{"level_min":9}'])
      ->condition('template_id', $record['template_id'])->execute();
    $this->assertSame(['valid' => TRUE, 'missing' => []], $validator->validatePrerequisites(1, 'instance-0', 7));
    $this->assertSame(
      ['valid' => FALSE, 'missing' => ['Level 3+ required']],
      $validator->validatePrerequisites(1, 'instance-1', 7),
    );
  }

  /**
   * Campaigns keep the quest content from their selected draft revision.
   */
  public function testDraftQuestRevisionMaterializesWithoutPublishing(): void {
    [$drafts, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $draft = [
      'draft_id' => '69c6ac1f-5a02-4c0d-baea-a357c233ca1c',
      'revision' => 1,
      'payload' => $payload->payload,
    ];
    $first = $drafts->buildCampaignDraftSource($draft);
    $draft['revision'] = 2;
    $draft['payload']['process_flow']['tasks'][0]['goal_text'] = 'Meet the quartermaster';
    $draft['payload']['process_flow']['objectives'][0]['target'] = 'quartermaster';
    $second = $drafts->buildCampaignDraftSource($draft);
    $draft['revision'] = 3;
    $draft['payload']['process_flow']['tasks'][0]['task_id'] = 'gather_wine';
    $draft['payload']['process_flow']['objectives'][0]['task_id'] = 'gather_wine';
    $intro = $drafts->buildCampaignDraftSource($draft);
    $this->assertNotSame($first['version'], $second['version']);

    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    $database->schema()->createTable('dc_campaign_quests', $schema['dc_campaign_quests']);
    $database->schema()->createTable('dc_campaign_quest_progress', $schema['dc_campaign_quest_progress']);
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, template_id TEXT, storyline_data TEXT)');
    $report_in = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $gather_wine = StorylineQuestRecordBuilder::scopedQuestId('story', 'gather_wine');
    $first['template_data']['questline'] = ['primary_quest_id' => $report_in];
    $second['template_data']['questline'] = ['primary_quest_id' => $report_in];
    $second['template_data']['linked_quests'] = [$report_in => []];
    $intro['template_data']['questline'] = ['primary_quest_id' => $gather_wine];
    foreach (['first' => $first, 'second' => $second, 'intro-instance' => $intro, 'broker-instance' => $second] as $id => $source) {
      $database->insert('dc_campaign_storylines')->fields([
        'campaign_id' => 1,
        'storyline_id' => $id,
        'template_id' => 'story',
        'storyline_data' => json_encode($source['template_data'], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $authority = new CanonicalQuestTemplateService($database);
    $generator = new class(
      $database, $logger, $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class), ObjectiveTypeTestFactory::service(), NULL,
      $this->createMock(QuestDestinationValidatorService::class), NULL, NULL, NULL, $authority,
    ) extends QuestGeneratorService {

      protected function getDungeonDataForContext(int $campaign_id, array $context): array {
        return ['rooms' => []];
      }

    };
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lifecycle = new class($database, $lock, $this->createMock(QuestTrackerService::class), $logger) extends StorylineQuestLifecycleService {

      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {}

    };
    $manager = $this->createMock(StorylineManagerService::class);
    $storylines = new class(
      $database, $logger, NULL, $manager, $this->createMock(CampaignStateService::class),
      new TreasureByLevelService(), $this->createMock(UuidInterface::class), $lifecycle, NULL, $generator,
    ) extends StorylineGenerationService {

      protected function buildGenerationContext(int $campaign_id, array $request): array {
        return ['party_level' => 1];
      }

      public function bootstrapQuest(int $campaign_id, array $storyline): ?array {
        return $this->materializeBootstrapQuest($campaign_id, $storyline, []);
      }

    };
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(100);
    $container->set('datetime.time', $clock);
    \Drupal::setContainer($container);
    try {
      $quest_a = $storylines->bootstrapQuest(1, ['storyline_id' => 'first', 'storyline_data' => $first['template_data']]);
      $quest_b = $storylines->bootstrapQuest(1, ['storyline_id' => 'second', 'storyline_data' => $second['template_data']]);
      $intro_quest = $storylines->bootstrapQuest(1, ['storyline_id' => 'intro-instance', 'storyline_data' => $intro['template_data']]);
      $this->assertSame('intro-instance', $intro_quest['storyline_id']);
      $broker = new class($database, $logger->get('test'), $generator, $lifecycle) extends RoomChatService {

        public function __construct($database, $logger, $generator, $lifecycle) {
          $this->database = $database;
          $this->logger = $logger;
          $this->questGenerator = $generator;
          $this->storylineQuestLifecycleService = $lifecycle;
        }

        public function offer(): array {
          return $this->ensureBrokeredStorylineQuestRows(1, '', 7, [
            'storyline_id' => 'broker-instance', 'template_id' => 'story',
          ]);
        }

        protected function loadCharacterQuestLevel(int $campaign_id, int $character_id): int {
          return 1;
        }

        protected function resolveCampaignNpcIdForBrokeredContact(int $campaign_id, array $contact): ?int {
          return NULL;
        }

      };
      $brokered = $broker->offer();
      $this->assertCount(1, $brokered);
      $this->assertSame('broker-instance', $brokered[0]['storyline_id']);
      $this->assertSame($second['version'], $brokered[0]['template_version']);
      $this->assertSame('Meet the quartermaster', $brokered[0]['quest_name']);
      $this->assertSame('Speak with the captain', $quest_a['quest_name']);
      $this->assertSame('Meet the quartermaster', $quest_b['quest_name']);
      $this->assertSame($first['version'], $quest_a['template_version']);
      $this->assertSame($second['version'], $quest_b['template_version']);
      $this->assertSame('captain', json_decode($quest_a['generated_objectives'], TRUE)[0]['objectives'][0]['target']);
      $this->assertSame('quartermaster', json_decode($quest_b['generated_objectives'], TRUE)[0]['objectives'][0]['target']);
      $summary_a = $generator->buildQuestSummaryEntry($quest_a);
      $summary_b = $generator->buildQuestSummaryEntry($quest_b);
      $this->assertSame('captain', $summary_a['generated_objectives'][0]['objectives'][0]['target']);
      $this->assertSame('quartermaster', $summary_b['generated_objectives'][0]['objectives'][0]['target']);
      $this->assertSame('first', $generator->buildQuestSummaryEntry($summary_a)['storyline']['storyline_id']);
      $state = new QuestStateService(new QuestStateStore($database), $authority, $this->createMock(CampaignLifecycleService::class));
      $this->assertSame('Speak with the captain', $state->getState(1, $quest_a['quest_id'])['template']['name']);
      $this->assertSame('Meet the quartermaster', $state->getState(1, $quest_b['quest_id'])['template']['name']);
      $validator = new QuestValidatorService($database, $logger, $authority);
      $this->assertTrue($validator->validatePrerequisites(1, $quest_a['quest_id'], 7)['valid']);
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    }
    finally {
      $previous !== NULL ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * A draft's next task is generated from its captured revision on progress.
   */
  public function testDraftQuestProgressionUsesCapturedTaskSources(): void {
    [$drafts, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $payload->payload['process_flow']['tasks'][] = [
      'task_id' => 'find-guide',
      'goal_text' => 'Find the guide',
    ];
    $payload->payload['process_flow']['objectives'][] = [
      'task_id' => 'find-guide',
      'objective_id' => 'meet-guide',
      'type' => 'interact',
      'target' => 'guide',
      'description' => 'Meet the guide.',
      'next_step' => 'Meet the guide.',
    ];
    $source = $drafts->buildCampaignDraftSource([
      'draft_id' => '69c6ac1f-5a02-4c0d-baea-a357c233ca1c',
      'revision' => 1,
      'payload' => $payload->payload,
    ]);
    $report_in = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $find_guide = StorylineQuestRecordBuilder::scopedQuestId('story', 'find-guide');
    $data = $source['template_data'] + [
      'status' => 'active',
      'chapters' => [[
        'chapter_id' => 'chapter',
        'scenes' => [
          ['scene_id' => 'entry', 'quest_ids' => [$report_in]],
          ['scene_id' => 'ending', 'quest_ids' => [$find_guide]],
        ],
      ]],
      'linked_quests' => [
        $report_in => ['quest_id' => $report_in, 'status' => 'active'],
        $find_guide => ['quest_id' => $find_guide, 'status' => 'available'],
      ],
      'questline' => [
        'primary_quest_id' => $report_in,
        'ordered_quest_ids' => [$report_in, $find_guide],
        'quest_nodes' => [
          ['quest_id' => $report_in, 'chapter_id' => 'chapter', 'scene_id' => 'entry', 'unlocks_to' => [$find_guide]],
          ['quest_id' => $find_guide, 'chapter_id' => 'chapter', 'scene_id' => 'ending', 'unlocks_after' => [$report_in]],
        ],
      ],
    ];
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    foreach (['dc_campaign_quests', 'dc_campaign_quest_progress', 'dc_campaign_storylines', 'dc_campaign_storyline_log'] as $table) {
      $database->schema()->createTable($table, $schema[$table]);
    }
    $database->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 1,
      'storyline_id' => 'instance',
      'template_id' => 'story',
      'name' => 'Story',
      'status' => 'active',
      'current_chapter_id' => 'chapter',
      'current_scene_id' => 'entry',
      'activated_at' => 1,
      'storyline_data' => json_encode($data, JSON_THROW_ON_ERROR),
    ])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $authority = new CanonicalQuestTemplateService($database);
    $generator = new class(
      $database, $logger, $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class), ObjectiveTypeTestFactory::service(), NULL,
      $this->createMock(QuestDestinationValidatorService::class), NULL, NULL, NULL, $authority,
    ) extends QuestGeneratorService {

      protected function getDungeonDataForContext(int $campaign_id, array $context): array {
        return ['rooms' => []];
      }

    };
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lifecycle = new class($database, $lock, $this->createMock(QuestTrackerService::class), $logger) extends StorylineQuestLifecycleService {

      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {}

    };
    $manager = new class(
      $database, $logger, $this->createMock(UuidInterface::class),
      $this->createMock(CampaignStateService::class), $this->createMock(StateValidationService::class), $lifecycle,
    ) extends StorylineManagerService {

      public QuestGeneratorService $generator;

      protected function resolveQuestGeneratorService(): QuestGeneratorService {
        return $this->generator;
      }

      protected function buildStorylineQuestGenerationContext(array $storyline_data, array $storyline_row, array $quest_link, array $triggering_quest): array {
        return [];
      }

      protected function syncCampaignStorylineAssetLinks(int $campaign_id, string $storyline_id, array $asset_references): void {}

      public function synchronizeCampaignValidationIndexes(int $campaign_id, string $storyline_id): void {}

      public function validateRuntimeStorylineContract(array $storyline_data): array {
        return ['valid' => TRUE, 'errors' => []];
      }

      public function advance(): array {
        $row = $this->synchronizeStorylineProgress(
          $this->database->select('dc_campaign_storylines', 's')->fields('s')->execute()->fetchAssoc()
        );
        $this->materializeCurrentStorylineQuestTemplates(1, 'instance', 'quest_completed', NULL, [], $row);
        return $row;
      }

    };
    $manager->generator = $generator;
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(100);
    $container->set('datetime.time', $clock);
    \Drupal::setContainer($container);
    try {
      $first = $generator->generateQuestFromTemplate($report_in, 1, [
        'storyline_id' => 'instance',
        'quest_template_version' => $source['version'],
      ]);
      $first['status'] = 'completed';
      $lifecycle->ensureOfferedQuestFromTemplate(1, $report_in, static fn(): array => $first, NULL, NULL, $source['version'], 'instance');
      $advanced = $manager->advance();
      $this->assertSame('ending', $advanced['current_scene_id']);
      $next = $lifecycle->loadQuestByTemplate(1, $find_guide, $source['version'], 'instance');
      $this->assertSame('Find the guide', $next['quest_name']);
      $this->assertSame('guide', json_decode($next['generated_objectives'], TRUE)[0]['objectives'][0]['target']);
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    }
    finally {
      $previous !== NULL ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  /**
   * A published quest remains usable after a later storyline publication.
   */
  public function testPublishedQuestVersionSurvivesLaterPublicationAndBootstrap(): void {
    [$drafts, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $first = $drafts->publishDraft('draft-1', 1);
    $capture = $first['publication_receipt']['quest_source_captures'][0];
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-2',
      'owner_uid' => 1,
      'revision' => 1,
      'status' => 'editing',
    ])->execute();
    $payload->payload['process_flow']['tasks'][0]['goal_text'] = 'Meet the quartermaster';
    $payload->payload['process_flow']['objectives'][0]['target'] = 'quartermaster';
    $payload->payload['process_flow']['objectives'][0]['description'] = 'Speak with the quartermaster.';
    $second = $drafts->publishDraft('draft-2', 1);
    $next_capture = $second['publication_receipt']['quest_source_captures'][0];
    $this->assertNotSame($capture['version'], $next_capture['version']);

    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    $database->schema()->createTable('dc_campaign_quests', $schema['dc_campaign_quests']);
    $database->schema()->createTable('dc_campaign_quest_progress', $schema['dc_campaign_quest_progress']);
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, storyline_data TEXT, variables TEXT, status TEXT, current_chapter_id TEXT, current_scene_id TEXT, updated_at INTEGER, activated_at INTEGER, completed_at INTEGER, revision INTEGER DEFAULT 1)');
    $database->query('CREATE TABLE {dc_campaign_storyline_log} (campaign_id INTEGER, storyline_id TEXT, event_type TEXT, event_data TEXT, narrative_text TEXT, created_at INTEGER)');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $templates = new CanonicalQuestTemplateService($database);
    $generator = new class(
      $database, $logger_factory, $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class), ObjectiveTypeTestFactory::service(), NULL,
      $this->createMock(QuestDestinationValidatorService::class), NULL, NULL, NULL, $templates,
    ) extends QuestGeneratorService {

      /**
       * Spatial data is outside this quest-version test.
       */
      protected function getDungeonDataForContext(int $campaign_id, array $context): array {
        return ['rooms' => []];
      }

    };
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lifecycle = new class($database, $lock, $this->createMock(QuestTrackerService::class), $logger_factory) extends StorylineQuestLifecycleService {

      /**
       * Spatial realization is outside this quest-version test.
       */
      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {}

    };
    $manager = $this->createMock(StorylineManagerService::class);
    $storylines = new class(
      $database, $logger_factory, NULL, $manager, $this->createMock(CampaignStateService::class),
      new TreasureByLevelService(), $this->createMock(UuidInterface::class), $lifecycle, NULL, $generator,
    ) extends StorylineGenerationService {

      /**
       * Supplies the campaign context without spatial setup.
       */
      protected function buildGenerationContext(int $campaign_id, array $request): array {
        return ['party_level' => 1];
      }

      /**
       * Exercises the bootstrap materialization boundary.
       */
      public function bootstrapQuest(int $campaign_id, array $storyline): ?array {
        return $this->materializeBootstrapQuest($campaign_id, $storyline, []);
      }

    };
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(100);
    $container->set('datetime.time', $clock);
    \Drupal::setContainer($container);
    try {
      $report_in = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
      $definition = $first['template']['template_data'];
      $definition['questline'] = ['primary_quest_id' => $report_in];
      $next_definition = $second['template']['template_data'];
      $next_definition['questline'] = ['primary_quest_id' => $report_in];
      foreach (['campaign-story' => $definition, 'another-story' => $definition, 'other-story' => $next_definition] as $storyline_id => $data) {
        $database->insert('dc_campaign_storylines')->fields([
          'campaign_id' => 1,
          'storyline_id' => $storyline_id,
          'storyline_data' => json_encode($data, JSON_THROW_ON_ERROR),
        ])->execute();
      }
      $quest = $storylines->bootstrapQuest(1, ['storyline_id' => 'campaign-story', 'storyline_data' => $definition]);
      $this->assertSame($capture['version'], $quest['template_version']);
      $this->assertSame('Speak with the captain', $quest['quest_name']);
      $this->assertSame('campaign-story', $quest['storyline_id']);
      $objective = json_decode($quest['generated_objectives'], TRUE, 512, JSON_THROW_ON_ERROR)[0]['objectives'][0];
      $this->assertSame('captain', $objective['target']);
      $validator = new QuestValidatorService($database, $logger_factory, $templates);
      $this->assertTrue($validator->validatePrerequisites(1, $quest['quest_id'], 7)['valid']);
      $summary = $generator->buildQuestSummaryEntry($quest);
      $this->assertSame('captain', $summary['generated_objectives'][0]['objectives'][0]['target']);
      $state = (new QuestStateService(
        new QuestStateStore($database), $templates, $this->createMock(CampaignLifecycleService::class)
      ))
        ->getState(1, $quest['quest_id']);
      $this->assertSame($capture['version'], $state['template_version']);
      $this->assertSame('Speak with the captain', $state['template']['name']);
      $again = $storylines->bootstrapQuest(1, ['storyline_id' => 'campaign-story', 'storyline_data' => $definition]);
      $this->assertSame($quest['quest_id'], $again['quest_id']);
      $shared_version = $storylines->bootstrapQuest(1, [
        'storyline_id' => 'another-story',
        'storyline_data' => $definition,
      ]);
      $this->assertNotSame($quest['quest_id'], $shared_version['quest_id']);
      $this->assertSame($capture['version'], $shared_version['template_version']);
      $this->assertSame('another-story', $shared_version['storyline_id']);
      $this->assertSame('campaign-story', $lifecycle->loadQuestById(1, $quest['quest_id'])['storyline_id']);
      $lifecycle->promoteLeadRowsAndDetectTemplatePresence(1, $report_in);
      $this->assertSame('offered', $lifecycle->loadQuestById(1, $shared_version['quest_id'])['status']);
      $this->assertSame('offered', $lifecycle->loadQuestById(1, $quest['quest_id'])['status']);
      $next_quest = $storylines->bootstrapQuest(1, [
        'storyline_id' => 'other-story',
        'storyline_data' => $next_definition,
      ]);
      $this->assertNotSame($quest['quest_id'], $next_quest['quest_id']);
      $this->assertSame($next_capture['version'], $next_quest['template_version']);
      $this->assertSame('Meet the quartermaster', $next_quest['quest_name']);
      $this->assertSame(3, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_quests}')->fetchField());

      $definition['status'] = 'active';
      $definition['chapters'] = [
        [
          'chapter_id' => 'chapter',
          'scenes' => [['scene_id' => 'scene', 'quest_ids' => [$report_in]]],
        ],
      ];
      $definition['linked_quests'] = [$report_in => ['quest_id' => $report_in, 'status' => 'active']];
      $definition['questline'] = [
        'primary_quest_id' => $report_in,
        'ordered_quest_ids' => [$report_in],
        'quest_nodes' => [['quest_id' => $report_in, 'chapter_id' => 'chapter', 'scene_id' => 'scene']],
      ];
      $database->update('dc_campaign_storylines')->fields([
        'status' => 'active',
        'current_chapter_id' => 'chapter',
        'current_scene_id' => 'scene',
        'activated_at' => 1,
        'storyline_data' => json_encode($definition, JSON_THROW_ON_ERROR),
      ])->condition('campaign_id', 1)->condition('storyline_id', 'campaign-story')->execute();
      $progression = new class(
        $database, $logger_factory, $this->createMock(UuidInterface::class),
        $this->createMock(CampaignStateService::class), $this->createMock(StateValidationService::class), $lifecycle,
      ) extends StorylineManagerService {

        /**
         * Refreshes the persisted story through the progression owner.
         */
        public function refresh(): array {
          $row = $this->database->select('dc_campaign_storylines', 's')->fields('s')->execute()->fetchAssoc();
          return $this->synchronizeStorylineProgress($row);
        }

        /**
         * Spatial indexing is outside this quest-version test.
         */
        protected function syncCampaignStorylineAssetLinks(int $campaign_id, string $storyline_id, array $asset_references): void {}

        /**
         * Spatial indexing is outside this quest-version test.
         */
        public function synchronizeCampaignValidationIndexes(int $campaign_id, string $storyline_id): void {}

        /**
         * Storyline contract validation is covered separately.
         */
        public function validateRuntimeStorylineContract(array $storyline_data): array {
          return ['valid' => TRUE, 'errors' => []];
        }

      };
      $this->assertTrue($lifecycle->setQuestStatusByQuestId(1, $quest['quest_id'], 'completed', ['offered']));
      $this->assertSame('completed', $progression->refresh()['status']);
      $this->assertSame('offered', $lifecycle->loadQuestById(1, $next_quest['quest_id'])['status']);
      $this->assertSame('offered', $lifecycle->loadQuestById(1, $shared_version['quest_id'])['status']);
      $this->assertFalse($lifecycle->hasCompletedQuestForTemplate(1, $report_in, $capture['version'], 'another-story'));
      $database->insert('dc_campaign_storylines')->fields([
        'campaign_id' => 1,
        'storyline_id' => 'late-story',
        'storyline_data' => json_encode($definition, JSON_THROW_ON_ERROR),
      ])->execute();
      $late_quest = $storylines->bootstrapQuest(1, [
        'storyline_id' => 'late-story',
        'storyline_data' => $definition,
      ]);
      $this->assertNotSame($quest['quest_id'], $late_quest['quest_id']);
      $this->assertSame('late-story', $late_quest['storyline_id']);
      $this->assertSame('completed', $lifecycle->loadQuestById(1, $quest['quest_id'])['status']);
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
   * A failed publication must roll back the preceding quest write.
   */
  /**
   * A valid draft-owned quest publishes through the owner-aware writer.
   */
  public function testDraftOwnedQuestPublishesThroughOwnerAwareWriter(): void {
    [$service, $database] = $this->publicationReceiptFixture([], TRUE);
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $result = $service->publishDraft('draft-1', 1);
    $this->assertSame($scoped_id, $result['quest_records'][0]['template_id']);
    $this->assertSame('1.0.1', $result['quest_records'][0]['version']);
    $row = $database->select('dc_canonical_quests', 'q')
      ->fields('q', ['template_id', 'version', 'storyline_template_id'])
      ->condition('template_id', $scoped_id)
      ->execute()
      ->fetchAssoc();
    $this->assertSame([
      'template_id' => $scoped_id,
      'version' => '1.0.0',
      'storyline_template_id' => 'story',
    ], $row);
    $publication = $database->select('dc_canonical_quest_publications', 'p')
      ->fields('p', ['template_id', 'version'])
      ->execute()
      ->fetchAssoc();
    $this->assertSame(['template_id' => $scoped_id, 'version' => '1.0.1'], $publication);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
    $this->assertSame(
      '1.0.1',
      $result['publication_receipt']['quest_source_captures'][0]['version'],
    );
  }

  public function testPublicationFailureRollsBackQuestAndSnapshot(): void {
    [$service, $database] = $this->publicationReceiptFixture([], TRUE, TRUE);
    try {
      $service->publishDraft('draft-1', 1);
      $this->fail('A failed template save must fail publication.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('template_save_failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
    $this->assertSame('editing', $database->query('SELECT status FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchField());
  }

  public function testDraftQuestSourceCapturePreservesContentAndRejectsStaleOrUnlinkedSources(): void {
    [$drafts, $database] = $this->publicationReceiptFixture([], TRUE);
    $quests = new CanonicalQuestTemplateService($database);
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $quests->saveGeneratedQuestRecord([
      'template_id' => $scoped_id, 'version' => '1.0.0', 'storyline_template_id' => 'story',
      'name' => 'Original', 'description' => '', 'quest_type' => 'story', 'level_min' => 1, 'level_max' => 1,
      'tags' => [], 'prerequisites' => [], 'estimated_duration_minutes' => 1,
      'entry_point_actor_id' => NULL, 'entry_point_location_id' => NULL,
      'objectives_schema' => [['phase' => 1, 'objectives' => []]], 'rewards_schema' => [], 'story_impact' => [],
    ]);
    $database->delete('dc_canonical_quest_source_versions')->execute();
    $pin = $quests->describeStorylineQuestSource($scoped_id, '1.0.0');
    $receipt = $drafts->recordDraftQuestSource('draft-1', 1, 'report-in', '1.0.0', $pin['snapshot_hash']);
    $this->assertSame(['quest_id' => $scoped_id, 'version' => '1.0.0', 'source_hash' => $pin['snapshot_hash']], $receipt);
    $this->assertSame($receipt, $drafts->recordDraftQuestSource('draft-1', 2, 'report-in', '1.0.0', $pin['snapshot_hash']));
    $this->assertSame($pin, $quests->loadRecordedQuestSource($scoped_id, '1.0.0', $receipt['source_hash']));
    $this->assertSame('editing', $database->query('SELECT status FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchField());

    $database->delete('dc_canonical_quest_source_versions')->execute();
    $database->update('dc_canonical_quests')->fields(['name' => 'Changed'])->execute();
    foreach ([
      ['draft-1', 1, 'report-in', 'storyline_quest_source_revision_conflict:' . $scoped_id . ':1.0.0'],
      ['draft-1', 1, 'unlinked', 'storyline_draft_quest_template_task_unknown:unlinked'],
    ] as [$draft_id, $revision, $quest_id, $message]) {
      try {
        $drafts->recordDraftQuestSource($draft_id, $revision, $quest_id, '1.0.0', $pin['snapshot_hash']);
        $this->fail('Stale or unlinked quest sources must not be recorded.');
      }
      catch (\DomainException | \InvalidArgumentException $exception) {
        $this->assertSame($message, $exception->getMessage());
      }
      $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
    }
  }

  public function testDraftQuestSourceCaptureRequiresPublisherAndDraftOwner(): void {
    [$drafts, $database] = $this->publicationReceiptFixture([], TRUE);
    $current_user = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'currentUser');
    $viewer = $this->createMock(AccountProxyInterface::class);
    $viewer->method('hasPermission')->willReturn(FALSE);
    $current_user->setValue($drafts, $viewer);
    try {
      $drafts->recordDraftQuestSource('draft-1', 1, 'report-in', '1.0.0', str_repeat('a', 64));
      $this->fail('Source capture requires publishing permission.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_draft_publish_access_denied', $exception->getMessage());
    }
    $other = $this->createMock(AccountProxyInterface::class);
    $other->method('hasPermission')->willReturn(TRUE);
    $other->method('id')->willReturn(2);
    $current_user->setValue($drafts, $other);
    try {
      $drafts->recordDraftQuestSource('draft-1', 1, 'report-in', '1.0.0', str_repeat('a', 64));
      $this->fail('Source capture requires the draft owner.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_draft_not_owner', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_source_versions}')->fetchField());
  }

  /**
   * Composite child rows without IDs receive draft-scoped identities, including
   * children nested under a composite child, while preset IDs are kept.
   *
   * @covers ::prepareOperationIdentities
   */
  public function testCompositeAppendAllocatesNestedChildObjectiveIds(): void {
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'prepareOperationIdentities');
    $method->setAccessible(TRUE);
    $payload = ['process_flow' => ['objectives' => [[
      'objective_id' => 'draft-draft-1-objective-collect-glowing-rock',
    ]]]];
    $operations = [[
      'type' => 'append',
      'path' => '/process_flow/objectives',
      'value' => [
        'objective_id' => '',
        'task_id' => 'search-wreck',
        'type' => 'composite',
        'description' => 'Search the wreck',
        'children' => [
          ['objective_id' => '', 'type' => 'collect', 'item' => 'rock', 'required' => 1, 'description' => 'Collect Glowing Rock'],
          [
            'objective_id' => '',
            'type' => 'composite',
            'description' => 'Search the cabin',
            'children' => [
              ['objective_id' => '', 'type' => 'explore', 'location' => 'bunk', 'description' => 'Look under the bunk'],
              ['objective_id' => 'keep-existing', 'type' => 'explore', 'location' => 'deck', 'description' => 'Stand watch'],
            ],
          ],
        ],
      ],
    ], [
      'type' => 'append',
      'path' => '/process_flow/tasks',
      'value' => ['task_id' => '', 'goal_text' => 'Search the wreck'],
    ]];
    [$resolved, $allocated] = $method->invoke($service, 'draft-1', $payload, $operations);
    $value = $resolved[0]['value'];
    $this->assertSame('draft-draft-1-objective-search-the-wreck', $value['objective_id']);
    $this->assertSame('draft-draft-1-objective-collect-glowing-rock-2', $value['children'][0]['objective_id']);
    $this->assertSame('draft-draft-1-objective-search-the-cabin', $value['children'][1]['objective_id']);
    $this->assertSame('draft-draft-1-objective-look-under-the-bunk', $value['children'][1]['children'][0]['objective_id']);
    $this->assertSame('keep-existing', $value['children'][1]['children'][1]['objective_id']);
    $this->assertSame('draft-draft-1-task-search-the-wreck', $resolved[1]['value']['task_id']);
    $this->assertSame([
      ['operation_index' => 0, 'field' => 'objective_id', 'id' => 'draft-draft-1-objective-search-the-wreck'],
      ['operation_index' => 0, 'field' => 'children[0].objective_id', 'id' => 'draft-draft-1-objective-collect-glowing-rock-2'],
      ['operation_index' => 0, 'field' => 'children[1].objective_id', 'id' => 'draft-draft-1-objective-search-the-cabin'],
      ['operation_index' => 0, 'field' => 'children[1].children[0].objective_id', 'id' => 'draft-draft-1-objective-look-under-the-bunk'],
      ['operation_index' => 1, 'field' => 'task_id', 'id' => 'draft-draft-1-task-search-the-wreck'],
    ], $allocated);
  }

  /**
   * The authoring contract exposes composite children so GM tools can append
   * nested objectives against the same schema the validator enforces.
   */
  public function testAuthoringContractPublishesCompositeChildrenConstraint(): void {
    $contract = StorylineAuthoringDraftService::collectionAuthoringContract();
    $objective = $contract['/process_flow/objectives'];
    $this->assertContains('children', $objective['allowed_fields']);
    $this->assertSame([
      'type' => 'array',
      'description' => 'composite only. The nested child objective objects completed in any order; every child objective_id is owned only by this composite.',
      'items_schema_ref' => 'objective',
      'min_items' => 1,
    ], $objective['field_constraints']['children']);
  }

  /**
   * Publishing rejects child objective IDs owned by more than one composite,
   * before any canonical quest record is written.
   */
  public function testPublishRejectsCompositeChildIdsSharedAcrossRows(): void {
    [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $payload->payload['process_flow']['objectives'] = [
      [
        'task_id' => 'report-in', 'objective_id' => 'search-deck', 'type' => 'composite',
        'description' => 'Search the deck.', 'next_step' => 'Search the deck.',
        'children' => [[
          'objective_id' => 'shared-child', 'type' => 'collect', 'item' => 'rock',
          'description' => 'Collect the rock.', 'required' => 1,
        ]],
      ],
      [
        'task_id' => 'report-in', 'objective_id' => 'search-cabin', 'type' => 'composite',
        'description' => 'Search the cabin.', 'next_step' => 'Search the cabin.',
        'children' => [[
          'objective_id' => 'shared-child', 'type' => 'collect', 'item' => 'rock',
          'description' => 'Collect the rock.', 'required' => 1,
        ]],
      ],
    ];
    try {
      $service->publishDraftQuestTemplates('draft-1', 1, ['report-in']);
      $this->fail('Child IDs shared across composite rows must not publish.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('storyline_publication_quest_objective_invalid:report-in:', $exception->getMessage());
      $this->assertStringContainsString("Objective 'search-cabin' has duplicate child objective_id 'shared-child'.", $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
  }

  /**
   * Standalone task publishing returns scoped receipts and never claims the
   * storyline publication or changes the draft status.
   */
  public function testStandaloneQuestPublishCreatesAndReplaysScopedReceipts(): void {
    [$service, $database] = $this->publicationReceiptFixture([], TRUE);
    $scoped_id = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $first = $service->publishDraftQuestTemplates('draft-1', 1, ['report-in']);
    $this->assertCount(1, $first);
    $this->assertSame($scoped_id, $first[0]['template_id']);
    $this->assertSame('1.0.0', $first[0]['version']);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_storyline_versions}')->fetchField());
    $this->assertSame(
      ['status' => 'editing', 'publication_receipt' => NULL],
      $database->query('SELECT status, publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchAssoc(),
    );

    $replay = $service->publishDraftQuestTemplates('draft-1', 1, ['report-in']);
    $this->assertCount(1, $replay);
    $this->assertSame($scoped_id, $replay[0]['template_id']);
    $this->assertSame($first[0]['version'], $replay[0]['version']);
    $this->assertSame($first[0]['source_hash'], $replay[0]['source_hash']);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quests}')->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
  }

  /**
   * Unrelated storylines with the same raw task ID publish distinct canonical
   * quests and never collide on ownership or publication receipts.
   */
  public function testTwoStorylinesWithSameTaskIdPublishDistinctQuestRecords(): void {
    [$service, $database, $payload] = $this->publicationReceiptFixture([], TRUE);
    $first_scope = StorylineQuestRecordBuilder::scopedQuestId('story', 'report-in');
    $second_scope = StorylineQuestRecordBuilder::scopedQuestId('other-story', 'report-in');
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('prepareStorylineDefinition')->willReturnCallback(static fn(array $definition): array => $definition);
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'storylineManager'))
      ->setValue($service, $manager);
    $first = $service->publishDraftQuestTemplates('draft-1', 1, ['report-in']);
    $payload->payload['storyline_id'] = 'other-story';
    $second = $service->publishDraftQuestTemplates('draft-1', 1, ['report-in']);
    $this->assertSame($first_scope, $first[0]['template_id']);
    $this->assertSame($second_scope, $second[0]['template_id']);
    $this->assertNotSame($first_scope, $second_scope);
    $rows = $database->query(
      'SELECT template_id, storyline_template_id FROM {dc_canonical_quests} ORDER BY template_id',
    )->fetchAllKeyed();
    $this->assertSame([
      $second_scope => 'other-story',
      $first_scope => 'story',
    ], $rows);
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_owners}')->fetchField());
    $this->assertSame('story', $database->query(
      'SELECT storyline_template_id FROM {dc_canonical_quest_owners} WHERE template_id = :id',
      [':id' => $first_scope],
    )->fetchField());
    $this->assertSame('other-story', $database->query(
      'SELECT storyline_template_id FROM {dc_canonical_quest_owners} WHERE template_id = :id',
      [':id' => $second_scope],
    )->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_quest_publications}')->fetchField());
  }

  private function publicationReceiptFixture(array $quest_receipt, bool $real_writer = FALSE, bool $fail_save = FALSE, array $definition = []): array {
    $options = ['database' => ':memory:'];
    $database = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT PRIMARY KEY, owner_uid INTEGER, revision INTEGER, status TEXT, active_storyline_key TEXT, updated_at INTEGER, published_template_id TEXT, published_at INTEGER, publication_receipt TEXT)');
    $database->query('CREATE TABLE {quest_writes} (template_id TEXT NOT NULL)');
    $database->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT PRIMARY KEY, template_id TEXT NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-1', 'owner_uid' => 1, 'revision' => 1, 'status' => 'editing',
    ])->execute();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('prepareStorylineDefinition')->willReturn($definition ?: ['template_id' => 'story', 'metadata' => []]);
    $manager->method('saveTemplate')->willReturnCallback(static function (array $definition) use ($database, $fail_save): array {
      $publication_id = (new \Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage($database))
        ->recordPublished('story', $definition);
      if ($fail_save) {
        throw new \RuntimeException('template_save_failed');
      }
      return [
        'template_id' => 'story',
        'publication_id' => $publication_id,
        'template_data' => $definition,
      ];
    });
    $user = $this->createMock(AccountProxyInterface::class);
    $user->method('hasPermission')->willReturn(TRUE);
    $user->method('id')->willReturn(1);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(12345);
    if ($real_writer) {
      $database->query('CREATE TABLE {dc_canonical_quests} (
        id INTEGER PRIMARY KEY AUTOINCREMENT, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT,
        level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER,
        storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT,
        objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, gm_notes TEXT, created_at INTEGER, updated_at INTEGER,
        UNIQUE(template_id, version)
      )');
      $database->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
      $database->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
      $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
      $database->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY, family TEXT NOT NULL, definition_id TEXT NOT NULL)');
      $quest_templates = new CanonicalQuestTemplateService($database);
    }
    else {
      $quest_templates = $this->createMock(CanonicalQuestTemplateService::class);
      $quest_templates->method('saveStorylineQuestRecord')->willReturnCallback(static function (array $record) use ($database, $quest_receipt): array {
        $database->insert('quest_writes')->fields(['template_id' => $record['template_id']])->execute();
        return $quest_receipt;
      });
      $quest_templates->method('publishStorylineQuestVersion')
        ->willReturnCallback(static fn(string $id, string $version): array => [
          'template_id' => $id, 'version' => $version, 'source_hash' => str_repeat('a', 64),
        ]);
    }
    $payload_state = (object) ['payload' => [
      'storyline_id' => 'story', 'title' => 'Original story',
      'objects' => [
        'actors' => ['generation_specs' => [['actor_id' => 'captain']]],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
      'process_flow' => [
        'tasks' => [['task_id' => 'report-in', 'goal_text' => 'Speak with the captain']],
        'objectives' => [[
          'task_id' => 'report-in', 'objective_id' => 'speak', 'type' => 'interact', 'target' => 'captain',
          'description' => 'Speak with the captain.', 'next_step' => 'Speak with the captain.',
        ]],
      ],
    ]];
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([$database, $manager, $user, $this->createMock(UuidInterface::class), $time, NULL, $quest_templates, ObjectiveTypeTestFactory::service()])
      ->onlyMethods(['getDraft', 'validateDraft'])
      ->getMock();
    $service->method('validateDraft')->willReturn(['valid' => TRUE]);
    $service->method('getDraft')->willReturnCallback(static function (string $draft_id) use ($database, $payload_state): array {
      $row = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')
        ->fields('d')->condition('draft_id', $draft_id)->execute()->fetchAssoc();
      return [
        'draft_id' => $draft_id, 'revision' => (int) $row['revision'], 'owner_uid' => 1, 'status' => $row['status'],
        'payload' => $payload_state->payload, 'payload_hash' => 'draft-hash', 'published_template_id' => $row['published_template_id'],
        'publication_receipt' => $row['publication_receipt'] === NULL ? NULL : json_decode($row['publication_receipt'], TRUE, 512, JSON_THROW_ON_ERROR),
      ];
    });
    return [$service, $database, $payload_state];
  }

  /**
   * Constructs an identity-matched native operation.
   */
  private function patch(mixed $value): array {
    return [
      'type' => 'patch',
      'path' => '/objects/actors/generation_specs',
      'match' => ['field' => 'actor_id', 'value' => 'actor-first'],
      'value' => $value,
    ];
  }

  /**
   * Provides an original draft with sheet links and an actor relationship.
   */
  /**
   * A stale stored hierarchy refreshes and persists when child districts change.
   */
  public function testPersistedDraftStatusRefreshesStaleDistrictHierarchy(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT, owner_uid INTEGER, source_draft_id TEXT, source_revision INTEGER, source_template_id TEXT, revision INTEGER, status TEXT, active_storyline_key TEXT, draft_payload TEXT, payload_hash TEXT, last_validation_run TEXT, created_at INTEGER, updated_at INTEGER, published_template_id TEXT, published_at INTEGER, publication_receipt TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER)');
    $database->query('CREATE TABLE {users_field_data} (uid INTEGER, default_langcode INTEGER, name TEXT)');
    $payload = [
      'storyline_id' => 'district-story',
      'title' => 'District story',
      'objects' => [
        'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-central']]],
        'actors' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
    ];
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-1',
      'owner_uid' => 1,
      'revision' => 4,
      'status' => 'editing',
      'draft_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
      'payload_hash' => 'hash-4',
      'last_validation_run' => '',
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();
    $manager = $this->createMock(StorylineManagerService::class);
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $service = new class(
      $database,
      $manager,
      $account,
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
    ) extends StorylineAuthoringDraftService {

      public array $owner_status = [
        'valid' => FALSE,
        'completion_percent' => 80,
        'findings' => [],
      ];

      public int $validations = 0;

      public function getDraft(string $draft_id): array {
        return [
          'draft_id' => $draft_id,
          'revision' => 4,
          'status' => 'editing',
          'payload' => [
            'storyline_id' => 'district-story',
            'title' => 'District story',
            'objects' => [
              'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-central']]],
              'actors' => ['generation_specs' => []],
              'rooms' => ['generation_specs' => []],
              'items' => ['generation_specs' => []],
            ],
          ],
        ];
      }

      public function validateDraft(string $draft_id, string $profile = 'publication'): array {
        $this->validations++;
        $hierarchy = (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftHierarchyStatus'))
          ->invoke($this, $this->getDraft($draft_id));
        return [
          'valid' => TRUE,
          'profile' => $profile,
          'errors' => [],
          'warnings' => [],
          'error_count' => 0,
          'warning_count' => 0,
          'pending_publication' => [],
          'stages' => [],
          'analysis' => [],
          'hierarchy' => $hierarchy,
          'world' => [
            'valid' => TRUE,
            'placed' => TRUE,
            'canonical_mapping' => TRUE,
            'districts' => [],
          ],
          'definition' => [],
        ];
      }

      protected function dungeonHierarchyStatus(string $dungeon_id): array {
        return $this->owner_status;
      }

    };
    $stale_hierarchy = (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftHierarchyStatus'))
      ->invoke($service, $payload);
    $stale_validation = [
      'valid' => FALSE,
      'profile' => 'editing',
      'errors' => ['stale'],
      'warnings' => [],
      'error_count' => 1,
      'warning_count' => 0,
      'pending_publication' => [],
      'stages' => [],
      'analysis' => [],
      'hierarchy' => $stale_hierarchy,
      'world' => [],
      'definition' => [],
    ];
    $database->update('dungeoncrawler_content_storyline_authoring_drafts')
      ->fields(['last_validation_run' => json_encode([
        'revision' => 4,
        'profile' => 'editing',
        'payload_hash' => 'hash-4',
        'validated_at' => 1,
        'validation' => $stale_validation,
        'status' => [],
      ], JSON_THROW_ON_ERROR)])
      ->condition('draft_id', 'draft-1')
      ->execute();

    $service->owner_status = [
      'valid' => TRUE,
      'completion_percent' => 100,
      'findings' => [],
    ];
    $status = $service->persistedDraftStatus('draft-1');
    $stage = array_column($status['stages'], NULL, 'stage')[5];
    $this->assertSame(1, $service->validations);
    $this->assertSame(100, $stage['completion_percent']);
    $this->assertTrue($stage['complete']);
    $this->assertSame(5, $stage['complete_checks']);
    $stored = json_decode((string) $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')
      ->fields('d', ['last_validation_run'])->condition('draft_id', 'draft-1')->execute()->fetchField(), TRUE);
    $this->assertSame(100, $stored['validation']['hierarchy']['completion_percent']);
    $this->assertTrue($stored['validation']['hierarchy']['valid']);
    $this->assertSame(100, $stored['status']['stages'][4]['completion_percent']);
  }

  /**
   * Stored hierarchy comparison ignores validation run stamps.
   */
  public function testHierarchySnapshotComparisonIgnoresRunStamps(): void {
    [$service] = $this->fixture();
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'hierarchySnapshotMatches');
    $live = [
      'valid' => TRUE,
      'completion_percent' => 100,
      'dungeons' => [[
        'dungeon_id' => 'district-central',
        'completion_percent' => 100,
        'valid' => TRUE,
        'validated_at' => 200,
        'validation_revision' => 9,
      ]],
    ];
    $stored = $live;
    $stored['dungeons'][0]['validated_at'] = 100;
    $stored['dungeons'][0]['validation_revision'] = 4;
    $this->assertTrue($method->invoke($service, $stored, $live));
    $stored['dungeons'][0]['completion_percent'] = 80;
    $this->assertFalse($method->invoke($service, $stored, $live));
  }

  private function fixtureWithFlow(array $flow): array {
    [$service, $draft] = $this->fixture(static function (array $draft) use ($flow): array {
      $draft['payload']['process_flow'] = $flow + $draft['payload']['process_flow'];
      return $draft;
    });
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchCol')->willReturn([]);
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);
    $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database');
    $property->setAccessible(TRUE);
    $property->setValue($service, $database);
    foreach ([
      'draftValidator',
      'questTemplates',
      'definitions',
      'institutionLibrary',
      'characters',
      'warningReview',
      'actorMirror',
      'state',
      'imageValidation',
    ] as $optional) {
      $optional_property = new \ReflectionProperty(StorylineAuthoringDraftService::class, $optional);
      $optional_property->setAccessible(TRUE);
      if (!$optional_property->isInitialized($service)) {
        $optional_property->setValue($service, NULL);
      }
    }
    $objective_types = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'objectiveTypes');
    $objective_types->setAccessible(TRUE);
    $objective_types->setValue($service, ObjectiveTypeTestFactory::service());
    return [$service, $draft];
  }

  private function flowScene(): array {
    return [
      'scene_id' => 'scene-1',
      'chapter_id' => 'chapter-1',
      'order' => 1,
      'title' => 'Opening',
      'summary' => 'The village asks for help.',
    ];
  }

  private function flowTask(array $overrides = []): array {
    return $overrides + [
      'task_id' => 'task-1',
      'chapter_id' => 'chapter-1',
      'scene_id' => 'scene-1',
      'goal_text' => 'Collect the stones',
    ];
  }

  private function flowValidation(array $validation = []): array {
    return $validation + [
      'hierarchy' => ['valid' => TRUE, 'completion_percent' => 100, 'group_completion_percent' => []],
      'world' => ['valid' => TRUE, 'placed' => TRUE, 'canonical_mapping' => TRUE, 'districts' => []],
    ];
  }

  public function testStageTwoFlowFlagsTaskWithoutObjectivesAndDanglingUnlocks(): void {
    [$service, $draft] = $this->fixtureWithFlow([
      'chapters' => [['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1']],
      'scenes' => [$this->flowScene()],
      'tasks' => [$this->flowTask(['unlocks_after' => ['missing-task']])],
      'objectives' => [],
    ]);
    $state = $service->summarizeDraftState($draft, $this->flowValidation());
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[2];

    $this->assertTrue($checks['flow_scene_rows']['complete']);
    $this->assertTrue($checks['flow_task_rows']['complete']);
    $this->assertTrue($checks['flow_task_scene_links']['complete']);
    $this->assertFalse($checks['flow_tasks_have_objectives']['complete']);
    $this->assertSame('0/1', $checks['flow_tasks_have_objectives']['detail']);
    $this->assertFalse($checks['flow_task_unlocks']['complete']);
    $this->assertSame('0/1 resolved', $checks['flow_task_unlocks']['detail']);
    $this->assertSame(0, $stage['metrics']['tasks_with_objectives']);
  }

  public function testStageTwoFlowRejectsInvalidObjectivesAndDanglingObjectiveLinks(): void {
    [$service, $draft] = $this->fixtureWithFlow([
      'chapters' => [['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1']],
      'scenes' => [$this->flowScene()],
      'tasks' => [$this->flowTask()],
      'objectives' => [
        [
          'objective_id' => 'collect-rocks',
          'task_id' => 'task-1',
          'type' => 'collect',
          'item' => 'rock-item',
          'required' => '7',
          'description' => 'Collect seven rocks.',
        ],
        [
          'objective_id' => 'bad-collect',
          'task_id' => 'missing-task',
          'type' => 'collect',
          'item' => 'rock-item',
          'required' => 'seven',
          'description' => 'Collect the rocks.',
          'next_step' => 'Gather a rock.',
        ],
        [
          'objective_id' => 'kill-wolf',
          'task_id' => 'task-1',
          'type' => 'kill',
          'required' => '1',
          'description' => 'Drive off the wolf.',
          'next_step' => 'Strike the wolf.',
        ],
      ],
    ]);
    $state = $service->summarizeDraftState($draft, $this->flowValidation());
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[2];

    $this->assertFalse($checks['flow_objective_links']['complete']);
    $this->assertSame('2/3 linked', $checks['flow_objective_links']['detail']);
    $this->assertFalse($checks['flow_objective_contracts']['complete']);
    $this->assertSame('2/3 valid', $checks['flow_objective_contracts']['detail']);
    $this->assertFalse($checks['flow_objective_actions']['complete']);
    $this->assertSame('1/3 actionable', $checks['flow_objective_actions']['detail']);
    $this->assertSame(1, $stage['metrics']['unlinked_objectives']);
    $this->assertSame(1, $stage['metrics']['invalid_objectives']);
    $this->assertSame(1, $stage['metrics']['tasks_with_objectives']);
  }

  public function testStageTwoFlowValidCollectObjectiveAndChoicePass(): void {
    [$service, $draft] = $this->fixtureWithFlow([
      'chapters' => [['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1']],
      'scenes' => [$this->flowScene()],
      'tasks' => [$this->flowTask()],
      'objectives' => [[
        'objective_id' => 'collect-rocks',
        'task_id' => 'task-1',
        'type' => 'collect',
        'item' => 'rock-item',
        'required' => '7',
        'description' => 'Collect seven rocks.',
        'next_step' => 'Gather a rock.',
      ]],
      'branch_choices' => [[
        'decision_id' => 'decision-rocks',
        'choice_id' => 'choice-help',
        'label' => 'Help the village',
        'source_task_id' => '',
        'target_task_id' => '',
        'target_scene_id' => '',
        'terminal' => TRUE,
        'trigger' => [
          'type' => 'gm_decision',
          'condition' => 'The GM accepts the offer.',
          'source_id' => 'quest-1',
        ],
        'effects' => [
          'summary' => 'The quest begins.',
          'actors' => [],
          'environment' => [],
          'storyline' => [],
        ],
      ]],
    ]);
    $validation = ['stages' => [[
      'stage' => 'objective_playability',
      'valid' => TRUE,
      'error_count' => 0,
      'warning_count' => 0,
      'errors' => [],
      'warnings' => [],
      'findings' => [],
    ]]];
    $state = $service->summarizeDraftState($draft, $this->flowValidation($validation));
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[2];

    foreach ([
      'flow_scene_rows', 'flow_task_rows', 'flow_task_scene_links',
      'flow_tasks_have_objectives', 'flow_objective_links',
      'flow_objective_contracts', 'flow_objective_actions',
      'flow_choice_contracts', 'flow_validation',
    ] as $id) {
      $this->assertTrue($checks[$id]['complete'], $id);
    }
    $this->assertSame(1, $stage['metrics']['tasks_with_objectives']);
    $this->assertSame(0, $stage['metrics']['invalid_objectives']);
    $this->assertSame(0, $stage['metrics']['unlinked_objectives']);
    $this->assertSame(0, $stage['metrics']['flow_validation_errors']);
    $this->assertSame(0, $stage['metrics']['flow_validation_warnings']);
  }

  public function testStageTwoFlowRejectsMalformedBranchChoiceContracts(): void {
    $base = [
      'decision_id' => 'decision-1',
      'choice_id' => 'choice-1',
      'label' => 'Choose',
      'source_task_id' => 'task-1',
      'effects' => ['summary' => 'Something happens.', 'actors' => [], 'environment' => [], 'storyline' => []],
      'trigger' => ['type' => 'player_choice', 'condition' => 'The player agrees.', 'source_id' => 'task-1'],
    ];
    $choices = [
      ['decision_id' => 'd1', 'choice_id' => 'c1', 'label' => 'No trigger or effects', 'source_task_id' => 'task-1'],
      array_merge($base, ['trigger' => ['type' => 'bogus', 'condition' => 'x', 'source_id' => 'task-1']]),
      array_merge($base, ['trigger' => ['type' => 'actor_state', 'condition' => 'x', 'source_id' => 'task-1', 'when' => ['subject_type' => 'institution', 'subject_id' => 'inst-1', 'measure' => 'dead']]]),
      array_merge($base, ['trigger' => ['type' => 'actor_state', 'condition' => 'x', 'source_id' => 'task-1', 'when' => ['subject_type' => 'actor', 'subject_id' => 'actor-1', 'measure' => 'dead', 'at_least' => 0.5]]]),
      array_diff_key($base, ['source_task_id' => TRUE]),
      array_merge($base, ['target_scene_id' => 'missing-scene']),
      array_merge($base, ['trigger' => [
        'type' => 'objective_result',
        'condition' => 'Most of the watch is lost.',
        'source_id' => 'task-1',
        'when' => ['subject_type' => 'institution', 'subject_id' => 'inst-1', 'measure' => 'members_lost', 'at_least' => 0.5],
      ]]),
    ];
    [$service, $draft] = $this->fixtureWithFlow([
      'chapters' => [['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1']],
      'scenes' => [$this->flowScene()],
      'tasks' => [$this->flowTask()],
      'branch_choices' => $choices,
    ]);
    $state = $service->summarizeDraftState($draft, $this->flowValidation());
    $checks = array_column($state['checklist'], NULL, 'id');

    $this->assertFalse($checks['flow_choice_contracts']['complete']);
    $this->assertSame('1/7 complete', $checks['flow_choice_contracts']['detail']);
  }

  public function testStageTwoFlowDedupesProgressionFindingsAndCountsOpenWarnings(): void {
    [$service, $draft] = $this->fixtureWithFlow([
      'chapters' => [['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1']],
      'scenes' => [$this->flowScene()],
      'tasks' => [$this->flowTask()],
      'objectives' => [[
        'objective_id' => 'collect-rocks',
        'task_id' => 'task-1',
        'type' => 'collect',
        'item' => 'rock-item',
        'required' => '7',
        'description' => 'Collect seven rocks.',
        'next_step' => 'Gather a rock.',
      ]],
    ]);
    $validation = [
      'warnings' => ['Minor issue'],
      'stages' => [[
        'stage' => 'objective_playability',
        'error_count' => 2,
        'warning_count' => 2,
        'errors' => ['[DCV_OBJ_1] Missing next step', 'Missing next step'],
        'warnings' => ['Minor issue', '[DCV_W] Minor issue'],
        'findings' => [
          ['message' => 'Missing next step', 'severity' => 'error'],
          ['message' => 'Minor issue', 'severity' => 'warning'],
        ],
      ]],
    ];
    $state = $service->summarizeDraftState($draft, $this->flowValidation($validation));
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[2];

    $this->assertFalse($checks['flow_validation']['complete']);
    $this->assertSame('1 error(s), 1 open warning(s), 0 accepted', $checks['flow_validation']['detail']);
    $this->assertSame(1, $stage['metrics']['flow_validation_errors']);
    $this->assertSame(1, $stage['metrics']['flow_validation_warnings']);
  }

  public function testStageTwoFlowTreatsAcceptedProgressionWarningAsResolved(): void {
    [$service, $draft] = $this->fixtureWithFlow([
      'chapters' => [['chapter_id' => 'chapter-1', 'order' => 1, 'title' => 'Chapter 1']],
      'scenes' => [$this->flowScene()],
      'tasks' => [$this->flowTask()],
      'objectives' => [[
        'objective_id' => 'collect-rocks',
        'task_id' => 'task-1',
        'type' => 'collect',
        'item' => 'rock-item',
        'required' => '7',
        'description' => 'Collect seven rocks.',
        'next_step' => 'Gather a rock.',
      ]],
    ]);
    $validation = [
      'warnings' => ['Minor issue'],
      'stages' => [[
        'stage' => 'questline_progression',
        'error_count' => 0,
        'warning_count' => 1,
        'errors' => [],
        'warnings' => ['Minor issue'],
        'findings' => [],
      ]],
    ];
    $store = $this->createMock(KeyValueStoreInterface::class);
    $store->method('getAll')->willReturn([
      hash('sha256', json_encode(['message' => 'Minor issue'], JSON_THROW_ON_ERROR)) => ['uid' => 1],
    ]);
    $factory = $this->createMock(KeyValueFactoryInterface::class);
    $factory->method('get')->willReturn($store);
    $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'warningReview');
    $property->setAccessible(TRUE);
    $property->setValue($service, new EditorWarningReview($factory));
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')->willReturn('/warning-review');
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('url_generator', $url_generator);
    \Drupal::setContainer($container);

    try {
      $state = $service->summarizeDraftState($draft, $this->flowValidation($validation));
    }
    finally {
      $previous === NULL ? \Drupal::unsetContainer() : \Drupal::setContainer($previous);
    }
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[2];

    $this->assertTrue($checks['flow_validation']['complete']);
    $this->assertSame('0 error(s), 0 open warning(s), 1 accepted', $checks['flow_validation']['detail']);
    $this->assertSame(0, $stage['metrics']['flow_validation_errors']);
    $this->assertSame(0, $stage['metrics']['flow_validation_warnings']);
  }

  public function testInstitutionReferenceWarningsAreOpenDeferrableChecklistRows(): void {
    [$service, $draft] = $this->fixtureWithFlow([]);
    $validation = $this->institutionReferenceWarningValidation();
    $state = $this->summarizeWithOpenWarningReview($service, $draft, $validation);
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[7];
    $this->assertSame(0, $state['error_count']);
    $this->assertSame(6, $state['warning_count']);
    $this->assertSame(6, $state['open_warning_count']);
    $this->assertSame(0, $state['accepted_warning_count']);
    $this->assertSame(0.0, $state['warning_review_fraction']);
    $this->assertSame(0, $stage['metrics']['errors']);
    $this->assertSame(6, $stage['metrics']['warnings']);
    foreach ([
      'content_institution_seats' => 'Every institution has a seat reference',
      'content_institution_leaders' => 'Every institution has a leader reference',
    ] as $id => $label) {
      $this->assertSame($label, $checks[$id]['label']);
      $this->assertTrue($checks[$id]['deferrable']);
      $this->assertFalse($checks[$id]['complete']);
      $this->assertFalse($checks[$id]['deferred']);
      $this->assertContains($label, $state['missing_content']);
      $this->assertStringContainsString('Needed:', $checks[$id]['recommendation']);
      $this->assertStringContainsString('Recommendation:', $checks[$id]['recommendation']);
    }
    $this->assertStringContainsString('district or placed room', $checks['content_institution_seats']['recommendation']);
    $this->assertStringContainsString('cast member', $checks['content_institution_leaders']['recommendation']);
    $this->assertSame('0/4', $checks['content_institution_seats']['detail']);
    $this->assertSame('0/2', $checks['content_institution_leaders']['detail']);
  }

  public function testDeferringInstitutionReferenceChecksClosesTheirWarnings(): void {
    [$service, $draft] = $this->fixtureWithFlow([]);
    $draft['payload']['process_flow']['narrative_architecture']['deferred_checks'] = [
      'content_institution_seats',
      'content_institution_leaders',
    ];
    $validation = $this->institutionReferenceWarningValidation();
    $state = $this->summarizeWithOpenWarningReview($service, $draft, $validation);
    $checks = array_column($state['checklist'], NULL, 'id');
    $stage = array_column($state['stages'], NULL, 'stage')[7];
    $this->assertSame(0, $state['error_count']);
    $this->assertSame(6, $state['warning_count']);
    $this->assertSame(0, $state['open_warning_count']);
    $this->assertSame(6, $state['accepted_warning_count']);
    $this->assertSame(1.0, $state['warning_review_fraction']);
    $this->assertSame(100, $stage['completion_percent']);
    $this->assertSame(2, $state['deferred_checks']);
    foreach (['content_institution_seats', 'content_institution_leaders'] as $id) {
      $this->assertTrue($checks[$id]['complete']);
      $this->assertTrue($checks[$id]['deferred']);
      $this->assertSame('warning deferred', $checks[$id]['detail']);
      $this->assertNotContains($checks[$id]['label'], $state['missing_content']);
    }
  }

  private function institutionReferenceWarningValidation(): array {
    $findings = [];
    foreach ([
      'institution_kin_blackblack-clan',
      'institution_kin_bloodoath-clan',
      'institution_organization_pathfinder-society',
      'institution_kin_blackblack-chieftain-s-household',
    ] as $institution_id) {
      $findings[] = [
        'severity' => 'warning',
        'code' => 'institution_seat_missing',
        'message' => sprintf('Institution %s has no seat reference.', $institution_id),
        'path' => '/' . $institution_id . '/seat',
      ];
    }
    foreach ([
      'institution_place_blackroot-gathering-ground',
      'institution_place_absalom-watch-barracks',
    ] as $institution_id) {
      $findings[] = [
        'severity' => 'warning',
        'code' => 'institution_leader_missing',
        'message' => sprintf('Institution %s has no leader reference.', $institution_id),
        'path' => '/' . $institution_id . '/leader',
      ];
    }
    return $this->flowValidation([
      'valid' => TRUE,
      'error_count' => 0,
      'warning_count' => count($findings),
      'findings' => $findings,
      'warnings' => array_column($findings, 'message'),
      'stages' => [],
    ]);
  }

  private function summarizeWithOpenWarningReview(StorylineAuthoringDraftService $service, array $draft, array $validation): array {
    $store = $this->createMock(KeyValueStoreInterface::class);
    $store->method('getAll')->willReturn([]);
    $factory = $this->createMock(KeyValueFactoryInterface::class);
    $factory->method('get')->willReturn($store);
    $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'warningReview');
    $property->setAccessible(TRUE);
    $property->setValue($service, new EditorWarningReview($factory));
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')->willReturn('/warning-review');
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('url_generator', $url_generator);
    \Drupal::setContainer($container);

    try {
      return $service->summarizeDraftState($draft, $validation);
    }
    finally {
      $previous === NULL ? \Drupal::unsetContainer() : \Drupal::setContainer($previous);
    }
  }

  /**
   * A canonical institution ID is accepted when its canonical identity derives from the authored domain and name.
   */
  public function testInstitutionCanonicalCheckPassesStorylineDerivedIdentity(): void {
    [$service] = $this->fixture();
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->with('village-watch')->willReturn(NULL);
    $institution_id = 'institution_organization_village-watch';
    $hierarchy = $this->institutionHierarchy($service, $library, [
      'institution_id' => $institution_id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('pass', $checks['canon:institution:' . $institution_id]['state']);
    $this->assertSame('storyline_derived', $checks['canon:institution:' . $institution_id]['evidence']['canonical_source']);
    $this->assertSame('storyline_derived', $status['canonical_source']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
  }

  /**
   * A canonical institution ID backed by a normalized library row is reported as library-backed.
   */
  public function testInstitutionCanonicalCheckPassesLibraryBackedIdentity(): void {
    [$service] = $this->fixture();
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->with('village-watch')->willReturn(['status' => InstitutionLibraryService::STATUS_NORMALIZED]);
    $institution_id = 'institution_organization_village-watch';
    $library->method('describeStorylineInstitutionSources')->with([$institution_id])->willReturn([
      'roots' => [$institution_id],
      'sources' => [
        $institution_id => [
          'snapshot' => [
            'source' => [
              'librarySubjectId' => $institution_id,
              'canonicalSlug' => 'village-watch',
              'canonicalLabel' => 'Village Watch',
              'domain' => 'organization',
              'requestContext' => ['request_source' => 'library_import'],
            ],
          ],
        ],
      ],
    ]);
    $hierarchy = $this->institutionHierarchy($service, $library, [
      'institution_id' => $institution_id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('pass', $checks['canon:institution:' . $institution_id]['state']);
    $this->assertSame('library_backed', $status['canonical_source']);
    $this->assertTrue($status['valid']);
  }

  /**
   * A hand-authored institution ID that does not match its canonical identity fails.
   */
  public function testInstitutionCanonicalCheckFailsMismatchedIdentity(): void {
    [$service] = $this->fixture();
    $institution_id = 'institution_organization_guild-watch';
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $institution_id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $checks['canon:institution:' . $institution_id]['state']);
    $this->assertFalse($checks['canon:institution:' . $institution_id]['blocks_publish']);
    $this->assertStringContainsString('institution_organization_village-watch', $checks['canon:institution:' . $institution_id]['detail']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
    $this->assertContains('storyline_institution_canonical_invalid', array_column($hierarchy['findings'], 'code'));
  }

  /**
   * An invalid institution domain and name fails canonical validation without throwing.
   */
  public function testInstitutionCanonicalCheckFailsInvalidIdentity(): void {
    [$service] = $this->fixture();
    $institution_id = 'institution_planet_village-watch';
    $hierarchy = $this->institutionHierarchy($service, NULL, [
      'institution_id' => $institution_id,
      'domain' => 'planet',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $checks['canon:institution:' . $institution_id]['state']);
    $this->assertFalse($checks['canon:institution:' . $institution_id]['blocks_publish']);
    $this->assertStringContainsString('normalize', $checks['canon:institution:' . $institution_id]['detail']);
    $this->assertTrue($status['valid']);
  }

  /**
   * A referenced library institution that does not exist fails canonical validation.
   */
  public function testInstitutionCanonicalCheckFailsMissingReferencedLibraryRow(): void {
    [$service] = $this->fixture();
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->willReturn(NULL);
    $library->method('loadByReference')->with('institution_place_missing')->willReturn(NULL);
    $institution_id = 'institution_organization_village-watch';
    $hierarchy = $this->institutionHierarchy($service, $library, [
      'institution_id' => $institution_id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
      'parent_institution_id' => 'institution_place_missing',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $checks['canon:institution:' . $institution_id]['state']);
    $this->assertStringContainsString('institution_place_missing', $checks['canon:institution:' . $institution_id]['detail']);
    $this->assertTrue($status['valid']);
  }

  /**
   * A quarantined library row fails canonical validation even when its ID matches.
   */
  public function testInstitutionCanonicalCheckFailsQuarantinedLibraryRow(): void {
    [$service] = $this->fixture();
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->with('village-watch')->willReturn(['status' => 'quarantined']);
    $institution_id = 'institution_organization_village-watch';
    $hierarchy = $this->institutionHierarchy($service, $library, [
      'institution_id' => $institution_id,
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ]);
    $status = $hierarchy['institutions'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $checks['canon:institution:' . $institution_id]['state']);
    $this->assertStringContainsString('quarantined', $checks['canon:institution:' . $institution_id]['detail']);
    $this->assertTrue($status['valid']);
  }

  /**
   * A library-backed actor passes when version, recorded source, and sheet provenance resolve.
   */
  public function testActorCanonicalCheckPassesCanonicalActor(): void {
    [$service] = $this->fixture();
    $hash = str_repeat('a', 64);
    $snapshot = ['actor' => ['actor_id' => 'actor-first', 'version' => '1.0.0']];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->with('actor', 'actor-first')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->with('actor', 'actor-first')->willReturn([
      'family' => 'actor',
      'definition_id' => 'actor-first',
      'definition_version' => '1.0.0',
      'status' => 'active',
    ]);
    $definitions->method('describeStorylineActorDefinition')->with('actor-first')->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $definitions->method('describeRecordedStorylineActorDefinition')->with('actor-first', $hash)->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn([
      'id' => 42,
      'version' => 3,
      'character_data' => '{}',
    ]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('lastValidationStatus')->with(42)->willReturn([
      'valid' => TRUE,
      'completion_percent' => 100,
      'error_count' => 0,
      'warning_count' => 0,
      'validated_at' => 1700000000,
      'validation_revision' => 5,
    ]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, $characters, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('pass', $checks['canon:actor:actor-first']['state']);
    $this->assertSame('library_backed', $status['canonical_source']);
    $this->assertSame($hash, $checks['canon:actor:actor-first']['evidence']['snapshot_hash']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['valid']);
  }

  /**
   * A draft-local actor that is not yet canonicalized is reported as a non-blocking warning.
   */
  public function testActorCanonicalCheckWarnsDraftLocalActor(): void {
    [$service] = $this->fixture();
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('grubba')->willReturn(NULL);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->with('actor', 'grubba')->willReturn(FALSE);
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('lastValidationStatus')->with(42)->willReturn([
      'valid' => TRUE,
      'completion_percent' => 100,
      'error_count' => 0,
      'warning_count' => 0,
      'validated_at' => 1700000000,
      'validation_revision' => 5,
    ]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, $characters, [
      'actor_id' => 'grubba',
      'contact_id' => 'contact-grubba',
      'role' => 'innkeeper',
      'display_name' => 'Grubba',
      'character_id' => 42,
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('warn', $checks['canon:actor:grubba']['state']);
    $this->assertSame('draft_local', $status['canonical_source']);
    $this->assertFalse($checks['canon:actor:grubba']['blocks_publish']);
    $this->assertTrue($checks['canon:actor:grubba']['counts_toward_completion']);
    $this->assertSame(0, EditorDraftStatusProjection::checkPercent($status['validation_checks']));
    $this->assertSame(0, $status['completion_percent']);
    $this->assertSame(0, $hierarchy['group_completion_percent']['actors']);
    $this->assertSame(0, $hierarchy['completion_percent']);
    $this->assertNotContains('storyline_actor_canonical_invalid', array_column($hierarchy['findings'], 'code'));
  }

  /**
   * A quarantined canonical actor fails validation and blocks publication.
   */
  public function testActorCanonicalCheckFailsQuarantinedActor(): void {
    [$service] = $this->fixture();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->with('actor', 'actor-first')->willReturn(TRUE);
    $hierarchy = $this->actorHierarchy($service, NULL, $definitions, NULL, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $checks['canon:actor:actor-first']['state']);
    $this->assertTrue($checks['canon:actor:actor-first']['blocks_publish']);
    $this->assertStringContainsString('quarantined', $checks['canon:actor:actor-first']['detail']);
    $this->assertFalse($status['valid']);
    $this->assertContains('storyline_actor_canonical_invalid', array_column($hierarchy['findings'], 'code'));
  }

  /**
   * A retired canonical actor fails validation.
   */
  public function testActorCanonicalCheckFailsRetiredActor(): void {
    [$service] = $this->fixture();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->with('actor', 'actor-first')->willReturn([
      'status' => 'retired',
      'definition_version' => '1.0.0',
    ]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn(['id' => 42, 'version' => 1]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, NULL, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $checks['canon:actor:actor-first']['state']);
    $this->assertStringContainsString('retired', $checks['canon:actor:actor-first']['detail']);
    $this->assertFalse($status['valid']);
  }

  /**
   * A library actor version differing from the canonical current version fails validation.
   */
  public function testActorCanonicalCheckFailsVersionMismatch(): void {
    [$service] = $this->fixture();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('2.0.0');
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn(['id' => 42, 'version' => 1]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, NULL, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $checks['canon:actor:actor-first']['state']);
    $this->assertStringContainsString('version', $checks['canon:actor:actor-first']['detail']);
    $this->assertFalse($status['valid']);
  }

  /**
   * Missing recorded actor definition history is recorded and re-read automatically.
   */
  public function testActorCanonicalCheckRecordsMissingDefinitionHistory(): void {
    [$service] = $this->fixture();
    $hash = str_repeat('a', 64);
    $snapshot = ['actor' => ['actor_id' => 'actor-first']];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->with('actor', 'actor-first')->willReturn([
      'status' => 'active',
      'definition_version' => '1.0.0',
    ]);
    $definitions->method('describeStorylineActorDefinition')->with('actor-first')->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $reads = 0;
    $definitions->method('describeRecordedStorylineActorDefinition')->with('actor-first', $hash)
      ->willReturnCallback(function () use (&$reads, $snapshot, $hash): array {
        if ($reads++ === 0) {
          throw new \RuntimeException('storyline_actor_definition_history_missing:actor-first:' . $hash);
        }
        return ['snapshot' => $snapshot, 'snapshot_hash' => $hash];
      });
    $definitions->expects($this->once())
      ->method('recordCurrentStorylineActorDefinition')
      ->with('actor-first', $hash)
      ->willReturn(['snapshot' => $snapshot, 'snapshot_hash' => $hash]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn(['id' => 42, 'version' => 1]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, NULL, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame(2, $reads);
    $this->assertSame('pass', $checks['canon:actor:actor-first']['state']);
  }

  /**
   * A recorded source hash differing from the current canonical snapshot hash fails validation.
   */
  public function testActorCanonicalCheckFailsMismatchedRecordedSourceHash(): void {
    [$service] = $this->fixture();
    $hash = str_repeat('a', 64);
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->with('actor', 'actor-first')->willReturn([
      'status' => 'active',
      'definition_version' => '1.0.0',
    ]);
    $definitions->method('describeStorylineActorDefinition')->with('actor-first')->willReturn([
      'snapshot' => ['actor' => ['actor_id' => 'actor-first']],
      'snapshot_hash' => $hash,
    ]);
    $definitions->method('describeRecordedStorylineActorDefinition')->with('actor-first', $hash)->willReturn([
      'snapshot' => ['actor' => ['actor_id' => 'other']],
      'snapshot_hash' => str_repeat('b', 64),
    ]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn(['id' => 42, 'version' => 1]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, NULL, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $checks['canon:actor:actor-first']['state']);
    $this->assertStringContainsString('recorded source hash', $checks['canon:actor:actor-first']['detail']);
    $this->assertFalse($status['valid']);
  }

  /**
   * A sheet attachment whose character ID disagrees with the library actor fails provenance validation.
   */
  public function testActorCanonicalCheckFailsInvalidSheetProvenance(): void {
    [$service] = $this->fixture();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn(['id' => 42, 'version' => 1]);
    $hierarchy = $this->actorHierarchy($service, $mirror, $definitions, NULL, [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 99,
    ]);
    $status = $hierarchy['actors'][0];
    $checks = array_column($status['validation_checks'], NULL, 'check_id');

    $this->assertSame('fail', $checks['canon:actor:actor-first']['state']);
    $this->assertStringContainsString('provenance', $checks['canon:actor:actor-first']['detail']);
    $this->assertFalse($status['valid']);
  }

  public function testTaskObjectiveHierarchyPassesValidContract(): void {
    [$service] = $this->fixture();
    $hierarchy = $this->taskObjectiveHierarchy(
      $service,
      $this->activeTaskDefinitions(),
      $this->taskObjectiveFlow(),
      $this->taskObjectiveObjects(),
    );

    $objective = $hierarchy['objectives'][0];
    $objective_checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $this->assertSame('objective-rock', $objective['objective_id']);
    $this->assertSame('task-rock', $objective['task_id']);
    $this->assertSame('collect', $objective['type']);
    $this->assertSame(100, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame('library_backed', $objective['canonical_source']);
    $this->assertSame('pass', $objective_checks['canon:objective:objective-rock']['state']);
    $this->assertSame('pass', $objective_checks['canon:objective:objective-rock:item:item-rock']['state']);
    $this->assertSame('1.0.0', $objective_checks['canon:objective:objective-rock:item:item-rock']['evidence']['canonical_version']);
    $this->assertSame('active', $objective_checks['canon:objective:objective-rock:item:item-rock']['evidence']['lifecycle_status']);

    $task = $hierarchy['tasks'][0];
    $task_checks = array_column($task['validation_checks'], NULL, 'check_id');
    $this->assertSame('task-rock', $task['task_id']);
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);
    $this->assertSame('storyline_derived', $task['canonical_source']);
    $this->assertSame('pass', $task_checks['canon:task:task-rock']['state']);

    $canonical_findings = array_filter($hierarchy['findings'], static fn(array $finding): bool => in_array($finding['code'], ['storyline_objective_canonical_invalid', 'storyline_task_canonical_invalid'], TRUE));
    $this->assertSame([], array_values($canonical_findings));
  }

  public function testObjectiveCanonicalCheckFailsUnknownObjectiveType(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['objectives'][0]['type'] = 'teleport';
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $this->assertSame('fail', $checks['canon:objective:objective-rock']['state']);
    $this->assertTrue($checks['canon:objective:objective-rock']['blocks_publish']);
    $this->assertSame('objective_type_invalid', $checks['canon:objective:objective-rock']['finding_code']);
    $this->assertSame(0, $objective['completion_percent']);
    $this->assertFalse($objective['valid']);

    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid'));
    $this->assertCount(1, $findings);
    $this->assertSame('objective', $findings[0]['entity_type']);
    $this->assertSame('objective-rock', $findings[0]['entity_id']);
  }

  public function testObjectiveCanonicalCheckFailsMissingContractField(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    unset($flow['objectives'][0]['description']);
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $this->assertSame('fail', $checks['canon:objective:objective-rock']['state']);
    $this->assertSame('objective_contract_missing_field', $checks['canon:objective:objective-rock']['finding_code']);
    $this->assertSame('pass', $checks['canon:objective:objective-rock:item:item-rock']['state']);
    $this->assertSame(50, $objective['completion_percent']);
    $this->assertFalse($objective['valid']);
    $this->assertNotEmpty(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid'));
  }

  public function testObjectiveCanonicalCheckFailsOrphanedObjective(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['objectives'][0]['task_id'] = 'missing-task';
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $this->assertSame('fail', $checks['canon:objective:objective-rock']['state']);
    $this->assertSame('objective_orphan_task', $checks['canon:objective:objective-rock']['finding_code']);
    $this->assertFalse($objective['valid']);
    $this->assertNotEmpty(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid' && $finding['entity_id'] === 'objective-rock'));
  }

  public function testObjectiveTargetCheckWarnsWhenCanonicalDefinitionsUnavailable(): void {
    [$service] = $this->fixture();
    $hierarchy = $this->taskObjectiveHierarchy($service, NULL, $this->taskObjectiveFlow(), $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $target = $checks['canon:objective:objective-rock:item:item-rock'];
    $this->assertSame('pass', $checks['canon:objective:objective-rock']['state']);
    $this->assertSame('warn', $target['state']);
    $this->assertFalse($target['blocks_publish']);
    $this->assertTrue($target['counts_toward_completion']);
    $this->assertSame('canonical_definitions_unavailable', $target['evidence']['reason']);
    $this->assertSame(50, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame('draft_local', $objective['canonical_source']);
    $this->assertSame([], array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid')));
  }

  public function testObjectiveTargetCheckWarnsWhenItemDefinitionMissing(): void {
    [$service] = $this->fixture();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->willReturn(NULL);
    $definitions->method('definitionLifecycle')->willReturn(['status' => 'active']);
    $hierarchy = $this->taskObjectiveHierarchy($service, $definitions, $this->taskObjectiveFlow(), $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $target = $checks['canon:objective:objective-rock:item:item-rock'];
    $this->assertSame('warn', $target['state']);
    $this->assertFalse($target['blocks_publish']);
    $this->assertSame('definition_missing', $target['evidence']['reason']);
    $this->assertSame('draft_local', $objective['canonical_source']);
    $this->assertSame(50, $objective['completion_percent']);
    $this->assertTrue($objective['valid']);
  }

  public function testObjectiveTargetCheckFailsQuarantinedItem(): void {
    [$service] = $this->fixture();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(TRUE);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->willReturn(['status' => 'active']);
    $hierarchy = $this->taskObjectiveHierarchy($service, $definitions, $this->taskObjectiveFlow(), $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $target = $checks['canon:objective:objective-rock:item:item-rock'];
    $this->assertSame('fail', $target['state']);
    $this->assertTrue($target['blocks_publish']);
    $this->assertSame('definition_quarantined', $target['finding_code']);
    $this->assertSame('library_backed', $objective['canonical_source']);
    $this->assertFalse($objective['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid'));
    $this->assertCount(1, $findings);
    $this->assertStringContainsString('quarantined', $findings[0]['message']);
  }

  public function testObjectiveTargetCheckFailsRetiredItem(): void {
    [$service] = $this->fixture();
    $definitions = $this->activeTaskDefinitions('1.0.0', ['status' => 'retired']);
    $hierarchy = $this->taskObjectiveHierarchy($service, $definitions, $this->taskObjectiveFlow(), $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $target = $checks['canon:objective:objective-rock:item:item-rock'];
    $this->assertSame('fail', $target['state']);
    $this->assertTrue($target['blocks_publish']);
    $this->assertSame('definition_retired', $target['finding_code']);
    $this->assertFalse($objective['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid'));
    $this->assertCount(1, $findings);
    $this->assertStringContainsString('retired', $findings[0]['message']);
  }

  public function testTaskCanonicalCheckFailsApproachFinding(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['tasks'][0]['approaches'][0]['visibility'] = 'hidden';
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $this->taskObjectiveObjects());

    $task = $hierarchy['tasks'][0];
    $checks = array_column($task['validation_checks'], NULL, 'check_id');
    $this->assertSame('fail', $checks['canon:task:task-rock']['state']);
    $this->assertTrue($checks['canon:task:task-rock']['blocks_publish']);
    $this->assertSame('approach_visibility_invalid', $checks['canon:task:task-rock']['finding_code']);
    $this->assertSame(0, $task['completion_percent']);
    $this->assertFalse($task['valid']);
    $findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_task_canonical_invalid'));
    $this->assertCount(1, $findings);
    $this->assertSame('task', $findings[0]['entity_type']);
    $this->assertSame('task-rock', $findings[0]['entity_id']);
  }

  public function testTaskCanonicalChecksCoverMetadataTargets(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['tasks'][0]['quest_metadata'] = [
      'quest_type' => 'module_story',
      'level_min' => 1,
      'level_max' => 5,
      'estimated_duration_minutes' => 15,
      'tags' => ['rocks'],
      'rewards' => [
        'xp' => 10,
        'gold' => 5,
        'items' => [['item_id' => 'item-reward', 'quantity' => 1]],
      ],
      'story_impact' => [
        'world_state_changes' => [['actor_id' => 'actor-scout']],
      ],
      'prerequisites' => [
        'level_min' => 1,
        'level_max' => 5,
        'items' => [['item_id' => 'item-prep', 'quantity' => 1]],
      ],
      'gm_notes' => '',
    ];
    $objects = [
      'items' => [
        'generation_specs' => [
          ['item_id' => 'item-rock', 'quantity' => 10, 'purpose' => 'Quest item'],
          ['item_id' => 'item-prep', 'quantity' => 1, 'purpose' => 'Prerequisite item'],
          ['item_id' => 'item-reward', 'quantity' => 1, 'purpose' => 'Reward item'],
        ],
      ],
      'actors' => [
        'generation_specs' => [
          ['actor_id' => 'actor-scout', 'contact_id' => 'contact-scout', 'role' => 'scout', 'display_name' => 'Scout'],
        ],
      ],
    ];
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $objects);

    $task = $hierarchy['tasks'][0];
    $checks = array_column($task['validation_checks'], NULL, 'check_id');
    foreach ([
      'canon:task:task-rock',
      'canon:task:task-rock:item:item-prep',
      'canon:task:task-rock:item:item-reward',
      'canon:task:task-rock:actor:actor-scout',
    ] as $check_id) {
      $this->assertArrayHasKey($check_id, $checks);
      $this->assertSame('pass', $checks[$check_id]['state'], $check_id);
    }
    $this->assertSame('1.0.0', $checks['canon:task:task-rock:actor:actor-scout']['evidence']['canonical_version']);
    $this->assertSame('library_backed', $task['canonical_source']);
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);
    $this->assertSame([], array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_task_canonical_invalid')));
  }

  public function testTaskCanonicalCheckSkipsQuestMetadataDefaultWarning(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    unset($flow['tasks'][0]['quest_metadata']);
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $this->taskObjectiveObjects());

    $task = $hierarchy['tasks'][0];
    $checks = array_column($task['validation_checks'], NULL, 'check_id');
    $this->assertSame('pass', $checks['canon:task:task-rock']['state']);
    $this->assertSame('storyline_derived', $task['canonical_source']);
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($task['valid']);
    $this->assertSame([], array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_task_canonical_invalid')));
  }

  public function testStructureValidatorFailureFailsTaskAndObjectiveCanonicalChecks(): void {
    [$service] = $this->fixture();
    $validator = $this->createMock(QuestStructureValidatorService::class);
    $validator->method('validateDraft')->willThrowException(new \RuntimeException('validator exploded'));
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $this->taskObjectiveFlow(), $this->taskObjectiveObjects(), $validator);

    $objective = $hierarchy['objectives'][0];
    $objective_checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $this->assertSame('fail', $objective_checks['canon:objective:objective-rock']['state']);
    $this->assertTrue($objective_checks['canon:objective:objective-rock']['blocks_publish']);
    $this->assertSame('structure_validator_failed', $objective_checks['canon:objective:objective-rock']['finding_code']);
    $this->assertFalse($objective['valid']);

    $task = $hierarchy['tasks'][0];
    $task_checks = array_column($task['validation_checks'], NULL, 'check_id');
    $this->assertSame('fail', $task_checks['canon:task:task-rock']['state']);
    $this->assertSame('structure_validator_failed', $task_checks['canon:task:task-rock']['finding_code']);
    $this->assertSame(0, $task['completion_percent']);
    $this->assertFalse($task['valid']);

    $codes = array_column($hierarchy['findings'], 'code');
    $this->assertContains('storyline_objective_canonical_invalid', $codes);
    $this->assertContains('storyline_task_canonical_invalid', $codes);
    $objective_findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => $finding['code'] === 'storyline_objective_canonical_invalid'));
    $this->assertStringContainsString('validator exploded', $objective_findings[0]['message']);
  }

  public function testTaskObjectiveHierarchySupportsLegacyObjectiveCompletionCriteriaKey(): void {
    [$service] = $this->fixture();
    $flow = $this->taskObjectiveFlow();
    $flow['objective_completion_criteria'] = $flow['objectives'];
    unset($flow['objectives']);
    $hierarchy = $this->taskObjectiveHierarchy($service, $this->activeTaskDefinitions(), $flow, $this->taskObjectiveObjects());

    $objective = $hierarchy['objectives'][0];
    $checks = array_column($objective['validation_checks'], NULL, 'check_id');
    $this->assertSame('objective-rock', $objective['objective_id']);
    $this->assertSame('pass', $checks['canon:objective:objective-rock']['state']);
    $this->assertSame('pass', $checks['canon:objective:objective-rock:item:item-rock']['state']);
    $this->assertTrue($objective['valid']);
  }

  private function canonicalActorMocks(): array {
    $hash = str_repeat('a', 64);
    $snapshot = ['actor' => ['actor_id' => 'actor-first', 'version' => '1.0.0']];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->with('actor', 'actor-first')->willReturn(FALSE);
    $definitions->method('currentVersion')->with('actor', 'actor-first')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->with('actor', 'actor-first')->willReturn([
      'family' => 'actor',
      'definition_id' => 'actor-first',
      'definition_version' => '1.0.0',
      'status' => 'active',
    ]);
    $definitions->method('describeStorylineActorDefinition')->with('actor-first')->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $definitions->method('describeRecordedStorylineActorDefinition')->with('actor-first', $hash)->willReturn([
      'snapshot' => $snapshot,
      'snapshot_hash' => $hash,
    ]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->with('actor-first')->willReturn([
      'id' => 42,
      'version' => 3,
      'character_data' => '{}',
    ]);
    $mirror->method('definitionRecords')->with('actor-first')->willReturn([[
      'actor_id' => 'actor-first',
      'version' => '1.0.0',
    ]]);
    $characters = $this->createMock(CharacterCreationGmService::class);
    $characters->method('lastValidationStatus')->with(42)->willReturn([
      'valid' => TRUE,
      'completion_percent' => 100,
      'error_count' => 0,
      'warning_count' => 0,
      'validated_at' => 1700000000,
      'validation_revision' => 5,
    ]);
    return [$mirror, $definitions, $characters];
  }

  public function testPlacementPassesWhenTaskAndObjectiveTargetsResolve(): void {
    $service = $this->placementFixture();
    $hierarchy = $this->placementHierarchy($service, $this->placementFlow(), $this->placementWorld());
    $task = $hierarchy['tasks']['task-rock'] ?? $hierarchy['tasks'][0] ?? NULL;
    $objective = $hierarchy['objectives']['objective-rock'] ?? $hierarchy['objectives'][0] ?? NULL;
    $this->assertNotNull($task);
    $this->assertNotNull($objective);
    $task_check = $this->placementCheckById($task['validation_checks'], 'placement:task:task-rock');
    $objective_check = $this->placementCheckById($objective['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('pass', $task_check['state']);
    $this->assertSame("Task 'task-rock' resolves to scene 'scene-one' at an authored, reachable location.", $task_check['detail']);
    $this->assertSame('task_placement_facts', $task_check['source']);
    $this->assertTrue($task_check['counts_toward_completion']);
    $this->assertFalse($task_check['blocks_publish']);
    $this->assertArrayNotHasKey('canonical_source', $task_check['evidence']);
    $this->assertSame('pass', $objective_check['state']);
    $this->assertSame("Objective 'objective-rock' targets are instantiated and placed where task 'task-rock' can reach them.", $objective_check['detail']);
    $this->assertSame('objective_placement_facts', $objective_check['source']);
    $this->assertTrue($objective_check['counts_toward_completion']);
    $this->assertArrayNotHasKey('canonical_source', $objective_check['evidence']);
    $this->assertSame('item', $objective_check['evidence']['targets'][0]['family']);
    $this->assertSame('item-rock', $objective_check['evidence']['targets'][0]['id']);
    $this->assertSame(7, $objective_check['evidence']['targets'][0]['required_count']);
    $this->assertSame(7, $objective_check['evidence']['targets'][0]['placed_count']);
    $this->assertTrue($objective_check['evidence']['targets'][0]['placed']);
    $this->assertTrue($task['valid']);
    $this->assertSame(100, $task['completion_percent']);
    $this->assertTrue($objective['valid']);
    $this->assertSame(100, $objective['completion_percent']);
    $this->assertSame([], $hierarchy['findings']);
    $this->assertSame('pass', $hierarchy['task_placement']['task-rock']['state']);
    $this->assertSame('pass', $hierarchy['objective_placement']['objective-rock']['state']);
  }

  public function testPlacementWarnsWhenWorldAuthorsNoSpatialBindings(): void {
    $service = $this->placementFixture();
    $hierarchy = $this->placementHierarchy($service, $this->placementFlow(), $this->taskObjectiveObjects());
    $task_check = $this->placementCheckById($hierarchy['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $objective_check = $this->placementCheckById($hierarchy['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $task_prompt = "Task 'task-rock' has no authored rooms, districts, or target placement in this storyline. Mark it non-spatial with \"spatial\": false, or author the scene's room and target placement.";
    $objective_prompt = "Objective 'objective-rock' cannot resolve placement because this storyline authors no rooms, districts, or target placement. Mark its task non-spatial with \"spatial\": false, or author the scene and target placement.";
    $this->assertSame('warn', $task_check['state']);
    $this->assertSame($task_prompt, $task_check['detail']);
    $this->assertSame($task_prompt, $task_check['evidence']['creative_prompt']);
    $this->assertTrue($task_check['applicable']);
    $this->assertFalse($task_check['counts_toward_completion']);
    $this->assertFalse($task_check['blocks_publish']);
    $this->assertSame('creative', $task_check['resolution']);
    $this->assertSame('draft_operation', $task_check['route']);
    $this->assertSame('storyline_task_placement_invalid', $task_check['finding_code']);
    $this->assertSame('warn', $objective_check['state']);
    $this->assertSame($objective_prompt, $objective_check['detail']);
    $this->assertSame($objective_prompt, $objective_check['evidence']['creative_prompt']);
    $this->assertFalse($objective_check['counts_toward_completion']);
    $this->assertSame('creative', $objective_check['resolution']);
    $this->assertSame('storyline_objective_placement_invalid', $objective_check['finding_code']);
    $this->assertTrue($hierarchy['tasks'][0]['valid']);
    $this->assertSame(100, $hierarchy['tasks'][0]['completion_percent']);
    $this->assertTrue($hierarchy['objectives'][0]['valid']);
    $this->assertSame(100, $hierarchy['objectives'][0]['completion_percent']);
    $this->assertSame([], $hierarchy['findings']);
    $creative = [];
    foreach ($hierarchy['creative_findings'] as $finding) {
      $creative[($finding['entity_type'] ?? '') . ':' . ($finding['entity_id'] ?? '')] = $finding;
    }
    $this->assertSame('warning', $creative['task:task-rock']['severity']);
    $this->assertSame('storyline_task_placement_invalid', $creative['task:task-rock']['finding_code']);
    $this->assertSame('creative', $creative['task:task-rock']['resolution']);
    $this->assertSame($task_prompt, $creative['task:task-rock']['prompt']);
    $this->assertFalse($creative['task:task-rock']['blocks_publish']);
    $this->assertSame('warning', $creative['objective:objective-rock']['severity']);
    $this->assertSame('storyline_objective_placement_invalid', $creative['objective:objective-rock']['finding_code']);
    $this->assertSame($objective_prompt, $creative['objective:objective-rock']['prompt']);
  }

  public function testPlacementWaitsForCanonicalContractWhenTaskReferencesUnknownScene(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow(['scene_id' => 'missing-scene']);
    $hierarchy = $this->placementHierarchy($service, $flow, $this->placementWorld());
    $task_check = $this->placementCheckById($hierarchy['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $objective_check = $this->placementCheckById($hierarchy['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $task_check['state']);
    $this->assertSame('Task "task-rock" placement waits for its canonical contract to resolve.', $task_check['detail']);
    $this->assertFalse($task_check['applicable']);
    $this->assertFalse($task_check['counts_toward_completion']);
    $this->assertFalse($task_check['blocks_publish']);
    $this->assertNull($task_check['finding_code']);
    $this->assertArrayNotHasKey('canonical_source', $task_check['evidence']);
    $this->assertFalse($hierarchy['tasks'][0]['valid']);
    $this->assertSame(0, $hierarchy['tasks'][0]['completion_percent']);
    $task_findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => ($finding['entity_type'] ?? '') === 'task'));
    $this->assertCount(1, $task_findings);
    $this->assertSame('storyline_task_canonical_invalid', $task_findings[0]['code']);
    $this->assertSame('fail', $objective_check['state']);
    $this->assertSame("Objective 'objective-rock' is owned by task 'task-rock', whose scene 'missing-scene' is not authored.", $objective_check['detail']);
    $this->assertTrue($objective_check['blocks_publish']);
    $this->assertTrue($objective_check['counts_toward_completion']);
    $this->assertSame('automated', $objective_check['resolution']);
    $this->assertSame('draft_operation', $objective_check['route']);
    $this->assertSame('storyline_objective_placement_invalid', $objective_check['finding_code']);
    $this->assertFalse($hierarchy['objectives'][0]['valid']);
    $this->assertSame(67, $hierarchy['objectives'][0]['completion_percent']);
    $objective_findings = array_values(array_filter($hierarchy['findings'], static fn(array $finding): bool => ($finding['entity_type'] ?? '') === 'objective'));
    $this->assertCount(1, $objective_findings);
    $this->assertSame('error', $objective_findings[0]['severity']);
    $this->assertSame('storyline_objective_placement_invalid', $objective_findings[0]['code']);
    $this->assertSame('objective-rock', $objective_findings[0]['entity_id']);
    $this->assertSame('automated', $objective_findings[0]['resolution']);
    $this->assertSame(67, $objective_findings[0]['completion_percent']);
    $this->assertSame($objective_check['detail'], $objective_findings[0]['message']);
  }

  public function testPlacementWaitsForCanonicalContractWhenTaskReferencesUnknownChapter(): void {
    $service = $this->placementFixture();
    $hierarchy = $this->placementHierarchy($service, $this->placementFlow(['chapter_id' => 'missing-chapter']), $this->placementWorld());
    $task_check = $this->placementCheckById($hierarchy['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $objective_check = $this->placementCheckById($hierarchy['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $task_check['state']);
    $this->assertSame('Task "task-rock" placement waits for its canonical contract to resolve.', $task_check['detail']);
    $this->assertFalse($task_check['counts_toward_completion']);
    $this->assertFalse($hierarchy['tasks'][0]['valid']);
    $this->assertSame('fail', $objective_check['state']);
    $this->assertSame("Objective 'objective-rock' is owned by task 'task-rock', whose chapter 'missing-chapter' is not authored.", $objective_check['detail']);
  }

  public function testTaskPlacementFactsRejectUnknownSceneAndChapterWithoutCanonicalGate(): void {
    $service = $this->placementFixture();
    $context = $this->placementContextFor($service, $this->placementFlow(), $this->placementWorld());
    $missing_scene = (new \ReflectionMethod($service, 'taskPlacementFacts'))->invoke(
      $service,
      $this->placementFlow(['scene_id' => 'missing-scene'])['tasks'][0],
      $context,
      FALSE,
    );
    $this->assertSame('fail', $missing_scene['state']);
    $this->assertSame("Task 'task-rock' references scene 'missing-scene', which is not an authored scene of this storyline.", $missing_scene['detail']);
    $this->assertSame('automated', $missing_scene['resolution']);
    $this->assertSame([['code' => 'storyline_task_placement_invalid', 'message' => $missing_scene['detail']]], $missing_scene['issues']);
    $missing_chapter = (new \ReflectionMethod($service, 'taskPlacementFacts'))->invoke(
      $service,
      $this->placementFlow(['chapter_id' => 'missing-chapter'])['tasks'][0],
      $context,
      FALSE,
    );
    $this->assertSame('fail', $missing_chapter['state']);
    $this->assertSame("Task 'task-rock' references chapter 'missing-chapter', which is not an authored chapter of this storyline.", $missing_chapter['detail']);
    $missing_scene_id = (new \ReflectionMethod($service, 'taskPlacementFacts'))->invoke(
      $service,
      $this->placementFlow(['scene_id' => ''])['tasks'][0],
      $context,
      FALSE,
    );
    $this->assertSame('fail', $missing_scene_id['state']);
    $this->assertSame("Task 'task-rock' references scene '', which is not an authored scene of this storyline.", $missing_scene_id['detail']);
  }

  public function testPlacementFailsWhenSceneHasNoLocationOrIsUnreachable(): void {
    $service = $this->placementFixture();
    $world = $this->placementWorld();
    $world['rooms']['generation_specs'] = [
      ['room_id' => 'room-other', 'scene_id' => 'scene-other', 'name' => 'Room Other'],
    ];
    $world['items']['generation_specs'][0]['room_id'] = 'room-other';
    $world['items']['generation_specs'][0]['scene_id'] = 'scene-other';
    $unlocated = $this->placementHierarchy($service, $this->placementFlow(), $world);
    $task_check = $this->placementCheckById($unlocated['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $objective_check = $this->placementCheckById($unlocated['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('fail', $task_check['state']);
    $this->assertSame('Scene "Scene One" is not linked to a district. Link it to an existing district, or create a new district for it.', $task_check['detail']);
    $this->assertSame('fail', $objective_check['state']);
    $this->assertSame('Scene "Scene One" is not linked to a district. Link it to an existing district, or create a new district for it.', $objective_check['detail']);

    $two_scenes = $this->placementFlow(['scene_id' => 'scene-two']);
    $two_scenes['scenes'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 1,
      'title' => 'Scene Two',
      'summary' => 'Second scene.',
      'trigger' => ['type' => 'task_complete', 'task_id' => 'task-rock'],
    ];
    $world = $this->placementWorld();
    $world['rooms']['generation_specs'][] = ['room_id' => 'room-two', 'scene_id' => 'scene-two', 'name' => 'Room Two'];
    $world['items']['generation_specs'][0]['room_id'] = 'room-two';
    $world['items']['generation_specs'][0]['scene_id'] = 'scene-two';
    $unreachable = $this->placementHierarchy($service, $two_scenes, $world);
    $task_check = $this->placementCheckById($unreachable['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $objective_check = $this->placementCheckById($unreachable['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('fail', $task_check['state']);
    $this->assertSame("Scene 'scene-two' for task 'task-rock' has no progression path from the storyline entry.", $task_check['detail']);
    $this->assertSame('fail', $objective_check['state']);
    $this->assertSame("Objective 'objective-rock' is owned by task 'task-rock', whose scene 'scene-two' is unreachable from the storyline entry.", $objective_check['detail']);
  }

  public function testPlacementTreatsSceneUnlockedByTaskAsReachable(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow(['scene_id' => 'scene-one', 'unlocks_to' => ['task-two']]);
    $flow['scenes'][0]['order'] = 1;
    $flow['scenes'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 2,
      'title' => 'Scene Two',
      'summary' => 'Second scene.',
      'trigger' => ['type' => 'task_complete', 'task_id' => 'task-rock'],
    ];
    $task_two = $flow['tasks'][0];
    $task_two['task_id'] = 'task-two';
    $task_two['scene_id'] = 'scene-two';
    $task_two['unlocks_to'] = [];
    $task_two['approaches'][0]['approach_id'] = 'approach-search-two';
    $task_two['approaches'][0]['objective_ids'] = ['objective-two'];
    $flow['tasks'][] = $task_two;
    $flow['objectives'][] = [
      'objective_id' => 'objective-two',
      'task_id' => 'task-two',
      'type' => 'collect',
      'description' => 'Collect the rocks again.',
      'item' => 'item-rock',
      'required' => 7,
    ];
    $world = $this->placementWorld();
    $world['rooms']['generation_specs'][] = ['room_id' => 'room-two', 'scene_id' => 'scene-two', 'name' => 'Room Two'];
    $hierarchy = $this->placementHierarchy($service, $flow, $world);
    $this->assertCount(2, $hierarchy['tasks']);
    $this->assertCount(2, $hierarchy['objectives']);
    $task_one_check = $this->placementCheckById($hierarchy['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $task_two_check = $this->placementCheckById($hierarchy['tasks'][1]['validation_checks'], 'placement:task:task-two');
    $objective_two_check = $this->placementCheckById($hierarchy['objectives'][1]['validation_checks'], 'placement:objective:objective-two');
    $this->assertSame('pass', $task_one_check['state']);
    $this->assertSame('pass', $task_two_check['state']);
    $this->assertSame("Task 'task-two' resolves to scene 'scene-two' at an authored, reachable location.", $task_two_check['detail']);
    $this->assertSame('pass', $objective_two_check['state']);
    $placement_findings = array_filter($hierarchy['findings'], static fn(array $finding): bool => in_array($finding['code'] ?? '', ['storyline_task_placement_invalid', 'storyline_objective_placement_invalid'], TRUE));
    $this->assertSame([], array_values($placement_findings));
  }

  public function testObjectivePlacementFailsForUnplacedItemTargets(): void {
    $service = $this->placementFixture();

    $unplaced = $this->placementHierarchy($service, $this->placementFlow(), [
      'rooms' => ['generation_specs' => [['room_id' => 'room-one', 'scene_id' => 'scene-one', 'name' => 'Room One']], 'validation_criteria' => []],
      'items' => ['generation_specs' => [['item_id' => 'item-rock', 'quantity' => 7, 'purpose' => 'Quest item']], 'validation_criteria' => []],
    ]);
    $this->assertSame('pass', $this->placementCheckById($unplaced['tasks'][0]['validation_checks'], 'placement:task:task-rock')['state']);
    $check = $this->placementCheckById($unplaced['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('fail', $check['state']);
    $this->assertSame("Item 'item-rock' targeted by objective 'objective-rock' has no authored placement in a scene, room, or location.", $check['detail']);
    $this->assertSame(['family' => 'item', 'id' => 'item-rock', 'authored' => FALSE, 'resolved' => FALSE, 'placed' => FALSE, 'required_count' => 7, 'placed_count' => 0], $check['evidence']['targets'][0]);

    $world = $this->placementWorld();
    $world['rooms']['generation_specs'][] = ['room_id' => 'room-bad', 'scene_id' => 'scene-one', 'name' => 'Room Bad', 'dungeon_id' => 'missing-dungeon'];
    $world['items']['generation_specs'][0]['room_id'] = 'room-bad';
    $unresolved = $this->placementHierarchy($service, $this->placementFlow(), $world);
    $check = $this->placementCheckById($unresolved['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('fail', $check['state']);
    $this->assertSame("Item 'item-rock' targeted by objective 'objective-rock' is not placed in a reachable room or location.", $check['detail']);
    $this->assertTrue($check['evidence']['targets'][0]['authored']);
    $this->assertFalse($check['evidence']['targets'][0]['resolved']);
    $this->assertFalse($check['evidence']['targets'][0]['placed']);
    $this->assertSame(0, $check['evidence']['targets'][0]['placed_count']);

    $short = $this->placementWorld();
    $short['items']['generation_specs'][0]['quantity'] = 5;
    $count = $this->placementHierarchy($service, $this->placementFlow(), $short);
    $check = $this->placementCheckById($count['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $check['state']);
    $this->assertSame('Objective "objective-rock" placement waits for its canonical contract to resolve.', $check['detail']);
    $this->assertFalse($count['objectives'][0]['valid']);
    $objective_findings = array_values(array_filter($count['findings'], static fn(array $finding): bool => ($finding['entity_type'] ?? '') === 'objective'));
    $this->assertSame('storyline_objective_canonical_invalid', $objective_findings[0]['code']);

    $missing = $this->placementWorld();
    $missing['items'] = ['generation_specs' => [], 'validation_criteria' => []];
    $uninstantiated = $this->placementHierarchy($service, $this->placementFlow(), $missing);
    $check = $this->placementCheckById($uninstantiated['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $check['state']);
    $this->assertSame('Objective "objective-rock" placement waits for its canonical contract to resolve.', $check['detail']);
    $this->assertFalse($uninstantiated['objectives'][0]['valid']);
    $uninstantiated_findings = array_values(array_filter($uninstantiated['findings'], static fn(array $finding): bool => ($finding['entity_type'] ?? '') === 'objective'));
    $this->assertSame('storyline_objective_canonical_invalid', $uninstantiated_findings[0]['code']);
  }

  public function testObjectivePlacementFactsCoverUninstantiatedAndEmptyItemTargets(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow();
    $tasks_by_id = ['task-rock' => $flow['tasks'][0]];
    $missing = $this->placementWorld();
    $missing['items'] = ['generation_specs' => [], 'validation_criteria' => []];
    $context = $this->placementContextFor($service, $flow, $missing);
    $facts_method = new \ReflectionMethod($service, 'objectivePlacementFacts');
    $facts = $facts_method->invoke(
      $service,
      $flow['objectives'][0],
      $context,
      ['objective-rock' => $flow['objectives'][0]],
      $tasks_by_id,
      FALSE,
    );
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-rock' targets item 'item-rock', which is not instantiated in the storyline objects.", $facts['detail']);
    $this->assertSame([['family' => 'item', 'id' => 'item-rock', 'placed' => FALSE, 'required_count' => 7, 'placed_count' => 0]], $facts['targets']);

    $short = $this->placementWorld();
    $short['items']['generation_specs'][0]['quantity'] = 5;
    $context = $this->placementContextFor(
      $service,
      $flow,
      $short,
      ['item-rock' => ['spatial' => ['authored' => TRUE, 'resolved' => TRUE]]],
    );
    $facts = $facts_method->invoke(
      $service,
      $flow['objectives'][0],
      $context,
      ['objective-rock' => $flow['objectives'][0]],
      $tasks_by_id,
      FALSE,
    );
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-rock' requires 7 of item 'item-rock' but only 5 are placed.", $facts['detail']);
    $this->assertSame(5, $facts['targets'][0]['placed_count']);

    $empty_objective = $flow['objectives'][0];
    $empty_objective['item'] = '';
    $context = $this->placementContextFor($service, $flow, $this->placementWorld());
    $facts = $facts_method->invoke(
      $service,
      $empty_objective,
      $context,
      ['objective-rock' => $empty_objective],
      $tasks_by_id,
      FALSE,
    );
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-rock' has no item target.", $facts['detail']);
  }


  public function testObjectivePlacementPassesForPlacedActorLocationAndInstitutionTargets(): void {
    $service = $this->placementFixture();

    $actor_world = $this->placementWorld();
    $actor_world['actors'] = [
      'generation_specs' => [
        ['actor_id' => 'actor-scout', 'location_id' => 'room-one'],
      ],
    ];
    $actor_result = $this->placementHierarchy(
      $service,
      $this->placementFlow([], ['type' => 'kill', 'target' => 'actor-scout', 'item' => '']),
      $actor_world,
    );
    $actor_check = $this->placementCheckById($actor_result['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('pass', $actor_check['state']);
    $this->assertSame("Objective 'objective-rock' targets are instantiated and placed where task 'task-rock' can reach them.", $actor_check['detail']);
    $this->assertTrue($actor_result['objectives'][0]['valid']);
    $this->assertSame([['family' => 'actor', 'id' => 'actor-scout', 'location_id' => 'room-one', 'scene_id' => '', 'placed' => TRUE]], $actor_check['evidence']['targets']);

    $room_world = $this->placementWorld();
    $room_result = $this->placementHierarchy(
      $service,
      $this->placementFlow([], ['type' => 'explore', 'location' => 'room-one', 'item' => '']),
      $room_world,
    );
    $room_check = $this->placementCheckById($room_result['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('pass', $room_check['state']);
    $this->assertSame([['family' => 'location', 'id' => 'room-one', 'placed' => TRUE]], $room_check['evidence']['targets']);

    $district_world = $this->placementWorld();
    $district_world['dungeons'] = ['generation_specs' => [['dungeon_id' => 'district-one', 'name' => 'District One']]];
    $district_result = $this->placementHierarchy(
      $service,
      $this->placementFlow([], ['type' => 'explore', 'location' => 'district-one', 'item' => '']),
      $district_world,
    );
    $district_check = $this->placementCheckById($district_result['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('pass', $district_check['state']);

    $institution_world = $this->placementWorld();
    $institution_world['institutions'] = [
      ['institution_id' => 'institution-hall', 'domain' => 'civic', 'name' => 'Hall', 'seat_id' => 'room-one'],
    ];
    $institution_world['actors'] = [
      'generation_specs' => [
        ['actor_id' => 'institution-hall', 'location_id' => 'room-one'],
      ],
    ];
    $institution_result = $this->placementHierarchy(
      $service,
      $this->placementFlow([], ['type' => 'interact', 'target' => 'institution-hall', 'item' => '']),
      $institution_world,
    );
    $institution_check = $this->placementCheckById($institution_result['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('pass', $institution_check['state']);
    $this->assertSame([['family' => 'institution', 'id' => 'institution-hall', 'seat_id' => 'room-one', 'placed' => TRUE]], $institution_check['evidence']['targets']);
    $this->assertTrue($institution_result['objectives'][0]['valid']);
  }

  public function testObjectivePlacementReportsActorPlacementFailures(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow([], ['type' => 'kill', 'target' => 'actor-ghost', 'item' => '']);
    $flow['scenes'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 2,
      'title' => 'Scene Two',
      'summary' => 'Second scene.',
      'trigger' => ['type' => 'scene_complete'],
    ];
    $world = $this->placementWorld();
    $world['rooms']['generation_specs'][] = ['room_id' => 'room-bad', 'scene_id' => 'scene-one', 'name' => 'Room Bad', 'dungeon_id' => 'missing-dungeon'];
    $world['actors'] = [
      'generation_specs' => [
        ['actor_id' => 'actor-none'],
        ['actor_id' => 'actor-bad-location', 'location_id' => 'room-ghost'],
        ['actor_id' => 'actor-unreachable', 'location_id' => 'room-bad'],
        ['actor_id' => 'actor-unlocated-scene', 'scene_id' => 'scene-two'],
        ['actor_id' => 'actor-placed', 'location_id' => 'room-one'],
        ['actor_id' => 'actor-district', 'location_id' => 'district-one'],
      ],
    ];
    $world['dungeons'] = ['generation_specs' => [['dungeon_id' => 'district-one', 'name' => 'District One']]];

    $objective = $flow['objectives'][0];
    $facts = $this->objectivePlacementFactsFor($service, $objective, $flow, $world);
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-rock' targets actor 'actor-ghost', which is not instantiated in the storyline objects.", $facts['detail']);
    $this->assertSame([['family' => 'actor', 'id' => 'actor-ghost', 'placed' => FALSE]], $facts['targets']);

    $cases = [
      'actor-none' => "Actor 'actor-none' targeted by objective 'objective-rock' is not placed where the task can reach it (no location or scene is authored).",
      'actor-bad-location' => "Actor 'actor-bad-location' targeted by objective 'objective-rock' is not placed where the task can reach it (location 'room-ghost' is not an authored room or district).",
      'actor-unreachable' => "Actor 'actor-unreachable' targeted by objective 'objective-rock' is not placed where the task can reach it (room 'room-bad' is not reachable).",
      'actor-unlocated-scene' => "Actor 'actor-unlocated-scene' targeted by objective 'objective-rock' is not placed where the task can reach it (scene 'scene-two' is not a reachable, located scene).",
    ];
    foreach ($cases as $actor_id => $message) {
      $targeted = $flow['objectives'][0];
      $targeted['target'] = $actor_id;
      $facts = $this->objectivePlacementFactsFor($service, $targeted, $flow, $world);
      $this->assertSame('fail', $facts['state'], $actor_id);
      $this->assertSame($message, $facts['detail'], $actor_id);
    }

    foreach (['actor-placed' => 'room-one', 'actor-district' => 'district-one'] as $actor_id => $location_id) {
      $targeted = $flow['objectives'][0];
      $targeted['target'] = $actor_id;
      $facts = $this->objectivePlacementFactsFor($service, $targeted, $flow, $world);
      $this->assertSame('pass', $facts['state'], $actor_id);
      $this->assertTrue($facts['targets'][0]['placed'], $actor_id);
      $this->assertSame($location_id, $facts['targets'][0]['location_id'], $actor_id);
    }
  }

  public function testObjectivePlacementReportsLocationPlacementFailures(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow([], ['type' => 'explore', 'location' => 'district-ghost', 'item' => '']);
    $flow['scenes'][] = [
      'scene_id' => 'scene-two',
      'chapter_id' => 'chapter-one',
      'order' => 2,
      'title' => 'Scene Two',
      'summary' => 'Second scene.',
      'trigger' => ['type' => 'scene_complete'],
    ];
    $world = $this->placementWorld();
    $world['rooms']['generation_specs'][] = ['room_id' => 'room-bad', 'scene_id' => 'scene-one', 'name' => 'Room Bad', 'dungeon_id' => 'missing-dungeon'];
    $world['dungeons'] = ['generation_specs' => [['dungeon_id' => 'district-one', 'name' => 'District One']]];

    $cases = [
      'district-ghost' => "Location 'district-ghost' targeted by objective 'objective-rock' is not placed where the task can reach it (no authored room, district, or scene matches).",
      'room-bad' => "Location 'room-bad' targeted by objective 'objective-rock' is not placed where the task can reach it (room 'room-bad' is not reachable).",
      'scene-two' => "Location 'scene-two' targeted by objective 'objective-rock' is not placed where the task can reach it (scene 'scene-two' is not a reachable, located scene).",
    ];
    foreach ($cases as $location_id => $message) {
      $targeted = $flow['objectives'][0];
      $targeted['location'] = $location_id;
      $facts = $this->objectivePlacementFactsFor($service, $targeted, $flow, $world);
      $this->assertSame('fail', $facts['state'], $location_id);
      $this->assertSame($message, $facts['detail'], $location_id);
      $this->assertSame([['family' => 'location', 'id' => $location_id, 'placed' => FALSE]], $facts['targets'], $location_id);
    }

    foreach (['room-one', 'district-one'] as $location_id) {
      $targeted = $flow['objectives'][0];
      $targeted['location'] = $location_id;
      $facts = $this->objectivePlacementFactsFor($service, $targeted, $flow, $world);
      $this->assertSame('pass', $facts['state'], $location_id);
      $this->assertSame([['family' => 'location', 'id' => $location_id, 'placed' => TRUE]], $facts['targets'], $location_id);
    }

    $empty = $flow['objectives'][0];
    $empty['location'] = '';
    $facts = $this->objectivePlacementFactsFor($service, $empty, $flow, $world);
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-rock' has no location target.", $facts['detail']);
  }

  public function testObjectivePlacementReportsInstitutionPlacementFailures(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow([], ['type' => 'custom', 'item' => '', 'target' => '', 'target_institution_id' => 'institution-hall']);
    $world = $this->placementWorld();
    $world['rooms']['generation_specs'][] = ['room_id' => 'room-bad', 'scene_id' => 'scene-one', 'name' => 'Room Bad', 'dungeon_id' => 'missing-dungeon'];
    $world['dungeons'] = ['generation_specs' => [['dungeon_id' => 'district-one', 'name' => 'District One']]];

    $institutions = [
      'institution-hall' => ['institution_id' => 'institution-hall', 'seat_id' => 'room-one'],
      'institution-seatless' => ['institution_id' => 'institution-seatless', 'seat_id' => ''],
      'institution-bad-seat' => ['institution_id' => 'institution-bad-seat', 'seat_id' => 'room-bad'],
    ];
    $cases = [
      'institution-ghost' => "Institution 'institution-ghost' targeted by objective 'objective-rock' has no placed seat (institution is not authored).",
      'institution-seatless' => "Institution 'institution-seatless' targeted by objective 'objective-rock' has no placed seat (institution authors no seat placement).",
      'institution-bad-seat' => "Institution 'institution-bad-seat' targeted by objective 'objective-rock' has no placed seat (seat 'room-bad' is not a reachable room or district).",
    ];
    foreach ($cases as $institution_id => $message) {
      $targeted = $flow['objectives'][0];
      $targeted['target_institution_id'] = $institution_id;
      $facts = $this->objectivePlacementFactsFor(
        $service,
        $targeted,
        $flow,
        $world,
        [],
        [],
        $institutions,
      );
      $this->assertSame('warn', $facts['state'], $institution_id);
      $this->assertSame($message, $facts['detail'], $institution_id);
      $this->assertSame('automated', $facts['issues'][0]['resolution'] ?? NULL, $institution_id);
      $this->assertSame('storyline_objective_placement_invalid', $facts['issues'][0]['code'] ?? NULL, $institution_id);
      $this->assertSame($institution_id, $facts['targets'][0]['id'], $institution_id);
      $this->assertFalse($facts['targets'][0]['placed'], $institution_id);
    }

    $placed = $flow['objectives'][0];
    $placed['target_institution_id'] = 'institution-hall';
    $facts = $this->objectivePlacementFactsFor($service, $placed, $flow, $world, [], [], $institutions);
    $this->assertSame('pass', $facts['state']);
    $this->assertSame([['family' => 'institution', 'id' => 'institution-hall', 'seat_id' => 'room-one', 'placed' => TRUE]], $facts['targets']);

    $district = $flow['objectives'][0];
    $district['target_institution_id'] = 'institution-district';
    $facts = $this->objectivePlacementFactsFor(
      $service,
      $district,
      $flow,
      $world,
      [],
      [],
      ['institution-district' => ['institution_id' => 'institution-district', 'seat_id' => 'district-one']],
    );
    $this->assertSame('pass', $facts['state']);
    $this->assertTrue($facts['targets'][0]['placed']);
  }

  public function testObjectivePlacementEvaluatesCompositeChildren(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow();
    $world = $this->placementWorld();
    $item_flow = ['item-rock' => ['spatial' => ['authored' => TRUE, 'resolved' => TRUE]]];
    $child = [
      'objective_id' => 'objective-child-rock',
      'task_id' => 'task-rock',
      'type' => 'collect',
      'description' => 'Collect a rock.',
      'item' => 'item-rock',
      'required' => 1,
    ];
    $root = [
      'objective_id' => 'objective-root',
      'task_id' => 'task-rock',
      'type' => 'composite',
      'description' => 'Complete the composite.',
      'children' => ['objective-child-rock'],
    ];
    $objectives = [$root, $child];

    $facts = $this->objectivePlacementFactsFor($service, $root, $flow, $world, $objectives, $item_flow);
    $this->assertSame('pass', $facts['state']);
    $this->assertSame("Objective 'objective-root' targets are instantiated and placed where task 'task-rock' can reach them.", $facts['detail']);
    $this->assertSame('composite_child', $facts['targets'][0]['family']);
    $this->assertSame('objective-child-rock', $facts['targets'][0]['id']);
    $this->assertSame('pass', $facts['targets'][0]['state']);

    $empty = $root;
    $empty['children'] = [];
    $facts = $this->objectivePlacementFactsFor($service, $empty, $flow, $world, [$empty], $item_flow);
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-root' is composite but authors no child objectives.", $facts['detail']);

    $unknown = $root;
    $unknown['children'] = ['objective-missing'];
    $facts = $this->objectivePlacementFactsFor($service, $unknown, $flow, $world, [$unknown], $item_flow);
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-root' references child objective 'objective-missing', which is not authored.", $facts['detail']);

    $malformed = $root;
    $malformed['children'] = [42];
    $facts = $this->objectivePlacementFactsFor($service, $malformed, $flow, $world, [$malformed], $item_flow);
    $this->assertSame('fail', $facts['state']);
    $this->assertSame("Objective 'objective-root' has a malformed composite child objective.", $facts['detail']);

    $cycle = $root;
    $cycle['children'] = ['objective-root'];
    $facts = $this->objectivePlacementFactsFor($service, $cycle, $flow, $world, [$cycle], $item_flow);
    $this->assertSame('fail', $facts['state']);
    $this->assertStringContainsString("Objective 'objective-root' is part of a composite placement cycle.", $facts['detail']);

    $inline = $root;
    $inline['children'] = [[
      'type' => 'explore',
      'description' => 'Go nowhere.',
      'location' => 'district-ghost',
    ]];
    $facts = $this->objectivePlacementFactsFor($service, $inline, $flow, $world, [$inline], $item_flow);
    $this->assertSame('fail', $facts['state']);
    $this->assertStringContainsString("Composite child '#0' placement failed:", $facts['detail']);
    $this->assertStringContainsString('no authored room, district, or scene matches', $facts['detail']);
    $this->assertSame('fail', $facts['targets'][0]['state']);
  }

  public function testPlacementTreatsExplicitNonSpatialMarkersAsNotApplicable(): void {
    $service = $this->placementFixture();
    $task_markers = [
      [['spatial' => FALSE], 'Task is explicitly marked non-spatial (spatial: false). Excluded from placement completion.'],
      [['non_spatial' => TRUE], 'Task is explicitly marked non-spatial (non_spatial: true). Excluded from placement completion.'],
      [['is_global' => TRUE], 'Task is explicitly marked global (is_global: true). Excluded from placement completion.'],
      [['scope' => 'global'], 'Task is explicitly marked global (scope: global). Excluded from placement completion.'],
      [['scope' => 'abstract'], 'Task is explicitly marked abstract (scope: abstract). Excluded from placement completion.'],
    ];
    foreach ($task_markers as [$marker, $detail]) {
      $result = $this->placementHierarchy($service, $this->placementFlow($marker), $this->placementWorld());
      $task_check = $this->placementCheckById($result['tasks'][0]['validation_checks'], 'placement:task:task-rock');
      $this->assertSame('na', $task_check['state'], json_encode($marker));
      $this->assertSame($detail, $task_check['detail'], json_encode($marker));
      $this->assertFalse($task_check['applicable'], json_encode($marker));
      $this->assertFalse($task_check['counts_toward_completion'], json_encode($marker));
      $this->assertSame(100, $result['tasks'][0]['completion_percent'], json_encode($marker));
      $this->assertTrue($result['tasks'][0]['valid'], json_encode($marker));
      $objective_check = $this->placementCheckById($result['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
      $this->assertSame('na', $objective_check['state'], json_encode($marker));
      $this->assertStringContainsString('Excluded from placement completion.', $objective_check['detail'], json_encode($marker));
      $this->assertSame(100, $result['objectives'][0]['completion_percent'], json_encode($marker));
      $this->assertTrue($result['objectives'][0]['valid'], json_encode($marker));
      $placement_findings = array_values(array_filter($result['findings'], static fn(array $finding): bool => str_contains((string) ($finding['code'] ?? ''), '_placement_')));
      $this->assertSame([], $placement_findings, json_encode($marker));
      $creative_placement = array_values(array_filter($result['creative_findings'], static fn(array $finding): bool => str_contains((string) ($finding['code'] ?? ''), '_placement_')));
      $this->assertSame([], $creative_placement, json_encode($marker));
    }

    $objective_marked = $this->placementHierarchy($service, $this->placementFlow([], ['spatial' => FALSE]), $this->placementWorld());
    $objective_check = $this->placementCheckById($objective_marked['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $objective_check['state']);
    $this->assertSame('Objective is explicitly marked non-spatial (spatial: false). Excluded from placement completion.', $objective_check['detail']);

    $scene_flow = $this->placementFlow();
    $scene_flow['scenes'][0]['spatial'] = FALSE;
    $scene_marked = $this->placementHierarchy($service, $scene_flow, $this->placementWorld());
    $task_check = $this->placementCheckById($scene_marked['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $this->assertSame('na', $task_check['state']);
    $this->assertSame('Scene is explicitly marked non-spatial (spatial: false). Excluded from placement completion.', $task_check['detail']);
    $objective_check = $this->placementCheckById($scene_marked['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $objective_check['state']);
    $this->assertSame('Scene is explicitly marked non-spatial (spatial: false). Excluded from placement completion.', $objective_check['detail']);

    $chapter_flow = $this->placementFlow();
    $chapter_flow['chapters'][0]['spatial'] = FALSE;
    $chapter_marked = $this->placementHierarchy($service, $chapter_flow, $this->placementWorld());
    $task_check = $this->placementCheckById($chapter_marked['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $this->assertSame('na', $task_check['state']);
    $this->assertSame('Chapter is explicitly marked non-spatial (spatial: false). Excluded from placement completion.', $task_check['detail']);
    $objective_check = $this->placementCheckById($chapter_marked['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $objective_check['state']);
    $this->assertSame('Chapter is explicitly marked non-spatial (spatial: false). Excluded from placement completion.', $objective_check['detail']);
  }

  public function testPlacementWaitsForCanonicalContractAndReportsCanonicalFailureOnce(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow();
    $world = $this->placementWorld();

    $unavailable = $this->taskObjectiveHierarchy($service, NULL, $flow, $world + [
      'dungeons' => ['generation_specs' => []],
      'rooms' => ['generation_specs' => [], 'validation_criteria' => []],
      'items' => ['generation_specs' => [], 'validation_criteria' => []],
    ]);
    $task_check = $this->placementCheckById($unavailable['tasks'][0]['validation_checks'], 'placement:task:task-rock');
    $this->assertSame('na', $task_check['state']);
    $this->assertSame('Task "task-rock" placement waits for its canonical contract to resolve.', $task_check['detail']);
    $objective_check = $this->placementCheckById($unavailable['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $objective_check['state']);
    $this->assertSame('Objective "objective-rock" placement waits for its canonical contract to resolve.', $objective_check['detail']);

    $invalid = $this->placementHierarchy($service, $this->placementFlow([], ['description' => '']), $world);
    $objective_check = $this->placementCheckById($invalid['objectives'][0]['validation_checks'], 'placement:objective:objective-rock');
    $this->assertSame('na', $objective_check['state']);
    $this->assertSame('Objective "objective-rock" placement waits for its canonical contract to resolve.', $objective_check['detail']);
    $this->assertFalse($invalid['objectives'][0]['valid']);
    $canonical_findings = array_values(array_filter($invalid['findings'], static fn(array $finding): bool => ($finding['code'] ?? '') === 'storyline_objective_canonical_invalid'));
    $this->assertCount(1, $canonical_findings);

    $duplicate_flow = $this->placementFlow();
    $duplicate_flow['objectives'][] = $duplicate_flow['objectives'][0];
    $duplicate = $this->placementHierarchy($service, $duplicate_flow, $world);
    $placement_findings = array_values(array_filter($duplicate['findings'], static fn(array $finding): bool => ($finding['code'] ?? '') === 'storyline_objective_placement_invalid'));
    $this->assertCount(0, $placement_findings);
  }

  public function testObjectivePlacementUsesLocationIdWhenLocationFieldIsBlank(): void {
    $service = $this->placementFixture();
    $flow = $this->placementFlow([], [
      'type' => 'explore',
      'item' => '',
      'required' => 1,
      'location' => '',
      'location_id' => 'room-one',
    ]);
    $world = $this->placementWorld();
    $objective = $flow['objectives'][0];
    $facts = $this->objectivePlacementFactsFor($service, $objective, $flow, $world);
    $this->assertSame('pass', $facts['state']);
    $this->assertSame([['family' => 'location', 'id' => 'room-one', 'placed' => TRUE]], $facts['targets']);

    $objective['location_id'] = '';
    $empty = $this->objectivePlacementFactsFor($service, $objective, $flow, $world);
    $this->assertSame('fail', $empty['state']);
    $this->assertSame("Objective 'objective-rock' has no location target.", $empty['detail']);
  }

  private function objectivePlacementFactsFor(
    StorylineAuthoringDraftService $service,
    array $objective,
    array $process_flow,
    array $objects,
    array $objective_by_id = [],
    array $item_flow_items = [],
    array $institution_entries_by_id = [],
    array $dungeon_ids = [],
    bool $canonical_unavailable = FALSE,
    int $depth = 0,
    array $visited = [],
  ): array {
    $context = $this->placementContextFor(
      $service,
      $process_flow,
      $objects,
      $item_flow_items,
      $institution_entries_by_id,
      $dungeon_ids,
    );
    $tasks_by_id = [];
    foreach ((array) ($process_flow['tasks'] ?? []) as $task) {
      if (!is_array($task)) {
        continue;
      }
      $task_id = trim((string) ($task['task_id'] ?? ''));
      if ($task_id !== '' && !isset($tasks_by_id[$task_id])) {
        $tasks_by_id[$task_id] = $task;
      }
    }
    $objective_map = [];
    foreach ($objective_by_id as $row) {
      if (is_array($row)) {
        $row_id = trim((string) ($row['objective_id'] ?? ''));
        if ($row_id !== '' && !isset($objective_map[$row_id])) {
          $objective_map[$row_id] = $row;
        }
      }
    }
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    if ($objective_id !== '' && !isset($objective_map[$objective_id])) {
      $objective_map[$objective_id] = $objective;
    }
    return (new \ReflectionMethod($service, 'objectivePlacementFacts'))->invoke(
      $service,
      $objective,
      $context,
      $objective_map,
      $tasks_by_id,
      $canonical_unavailable,
      $depth,
      $visited,
    );
  }

  private function actorHierarchy(
    StorylineAuthoringDraftService $service,
    ?ActorDefinitionMirror $mirror,
    ?CanonicalDefinitionService $definitions,
    ?CharacterCreationGmService $characters,
    array $actor,
  ): array {
    foreach ([
      'actorMirror' => $mirror,
      'definitions' => $definitions,
      'characters' => $characters,
    ] as $name => $value) {
      $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, $name);
      $property->setAccessible(TRUE);
      $property->setValue($service, $value);
    }
    return (new \ReflectionMethod($service, 'draftHierarchyStatus'))->invoke($service, [
      'draft_id' => 'draft-1',
      'payload' => ['objects' => ['actors' => ['generation_specs' => [$actor]]]],
    ]);
  }

  private function institutionHierarchy(StorylineAuthoringDraftService $service, ?InstitutionLibraryService $library, array $institution): array {
    if ($library !== NULL) {
      $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'institutionLibrary');
      $property->setAccessible(TRUE);
      $property->setValue($service, $library);
    }
    return (new \ReflectionMethod($service, 'draftHierarchyStatus'))->invoke($service, [
      'draft_id' => 'draft-1',
      'payload' => ['objects' => ['institutions' => [$institution]]],
    ]);
  }

  private function activeTaskDefinitions(?string $version = '1.0.0', array $lifecycle = ['status' => 'active']): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->willReturn($version);
    $definitions->method('definitionLifecycle')->willReturn($lifecycle);
    return $definitions;
  }

  private function validatedItemDefinitions(array $item_payloads, array $stored_findings = [], bool $quarantined = FALSE): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn($quarantined);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->willReturn(['status' => 'active']);
    $definitions->method('definitionPayload')->willReturnCallback(
      static fn(string $family, string $id): ?array => $item_payloads[$id] ?? NULL,
    );
    $definitions->method('validateDefinition')->willReturn($stored_findings);
    return $definitions;
  }

  private function taskObjectiveFlow(): array {
    return [
      'chapters' => [
        ['chapter_id' => 'chapter-one', 'title' => 'Chapter One', 'order' => 1],
      ],
      'scenes' => [
        [
          'scene_id' => 'scene-one',
          'chapter_id' => 'chapter-one',
          'order' => 1,
          'title' => 'Scene One',
          'summary' => 'Opening scene.',
          'trigger' => ['type' => 'storyline_entry'],
        ],
      ],
      'tasks' => [
        [
          'task_id' => 'task-rock',
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-one',
          'status' => 'available',
          'goal_text' => 'Collect all 7 rocks.',
          'approaches' => [
            [
              'approach_id' => 'approach-search',
              'label' => 'Search',
              'visibility' => 'known',
              'outcome_label' => 'Found them.',
              'objective_ids' => ['objective-rock'],
            ],
          ],
          'quest_metadata' => [
            'quest_type' => 'module_story',
            'level_min' => 1,
            'level_max' => 5,
            'estimated_duration_minutes' => 15,
            'tags' => ['rocks'],
            'rewards' => ['xp' => 10, 'gold' => 5],
            'story_impact' => ['world_state_changes' => []],
            'prerequisites' => ['level_min' => 1, 'level_max' => 5],
            'gm_notes' => '',
          ],
        ],
      ],
      'objectives' => [
        [
          'objective_id' => 'objective-rock',
          'task_id' => 'task-rock',
          'type' => 'collect',
          'description' => 'Collect the rocks.',
          'item' => 'item-rock',
          'required' => 7,
        ],
      ],
      'branch_choices' => [],
      'conflicts' => [],
    ];
  }

  private function taskObjectiveObjects(): array {
    return [
      'items' => [
        'generation_specs' => [
          ['item_id' => 'item-rock', 'quantity' => 10, 'purpose' => 'Quest item'],
        ],
      ],
    ];
  }

  private function placementFixture(): StorylineAuthoringDraftService {
    [$service] = $this->fixture(NULL, NULL, ['dungeonHierarchyStatus', 'roomHierarchyStatus']);
    $service->method('dungeonHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'dungeon_id' => $id,
      'name' => 'District ' . $id,
      'valid' => TRUE,
      'completion_percent' => 100,
      'findings' => [],
    ]);
    $service->method('roomHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'room_id' => $id,
      'name' => 'Room ' . $id,
      'valid' => TRUE,
      'completion_percent' => 100,
      'findings' => [],
    ]);
    return $service;
  }

  private function placementHierarchy(
    StorylineAuthoringDraftService $service,
    array $process_flow,
    array $objects = [],
    ?CanonicalDefinitionService $definitions = NULL,
  ): array {
    return $this->taskObjectiveHierarchy(
      $service,
      $definitions ?? $this->activeTaskDefinitions(),
      $process_flow,
      $objects + [
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => [], 'validation_criteria' => []],
        'items' => ['generation_specs' => [], 'validation_criteria' => []],
      ],
    );
  }

  private function placementContextFor(
    StorylineAuthoringDraftService $service,
    array $process_flow,
    array $objects,
    array $item_flow_items = [],
    array $institution_entries_by_id = [],
    array $dungeon_ids = [],
  ): array {
    $payload = [
      'schema_version' => 'journal-model-v1',
      'process_flow' => $process_flow,
      'objects' => $objects,
    ];
    return (new \ReflectionMethod($service, 'placementContext'))->invoke(
      $service,
      $payload,
      $objects,
      $process_flow,
      array_values(array_filter((array) ($process_flow['tasks'] ?? []), 'is_array')),
      $item_flow_items,
      $institution_entries_by_id,
      $dungeon_ids,
    );
  }

  private function placementCheckById(array $checks, string $check_id): array {
    foreach ($checks as $check) {
      if (($check['check_id'] ?? '') === $check_id) {
        return $check;
      }
    }
    $this->fail('Missing check ' . $check_id);
  }

  private function placementFlow(array $task_overrides = [], ?array $objective_overrides = NULL): array {
    $flow = $this->taskObjectiveFlow();
    $flow['tasks'][0] = $task_overrides + $flow['tasks'][0];
    if ($objective_overrides !== NULL) {
      $flow['objectives'][0] = $objective_overrides + $flow['objectives'][0];
    }
    return $flow;
  }

  private function placementWorld(): array {
    return [
      'rooms' => [
        'generation_specs' => [
          ['room_id' => 'room-one', 'scene_id' => 'scene-one', 'name' => 'Room One'],
        ],
        'validation_criteria' => [],
      ],
      'items' => [
        'generation_specs' => [
          ['item_id' => 'item-rock', 'quantity' => 7, 'purpose' => 'Quest item', 'scene_id' => 'scene-one', 'room_id' => 'room-one'],
        ],
        'validation_criteria' => [],
      ],
    ];
  }

  private function taskObjectiveHierarchy(
    StorylineAuthoringDraftService $service,
    ?CanonicalDefinitionService $definitions,
    array $process_flow,
    array $objects = [],
    ?QuestStructureValidatorService $validator = NULL,
  ): array {
    foreach ([
      'definitions' => $definitions,
      'structureValidator' => $validator,
      'questDependencies' => NULL,
      'idIntegrity' => NULL,
    ] as $name => $value) {
      $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, $name);
      $property->setAccessible(TRUE);
      $property->setValue($service, $value);
    }
    return (new \ReflectionMethod($service, 'draftHierarchyStatus'))->invoke($service, [
      'draft_id' => 'draft-1',
      'payload' => [
        'schema_version' => 'journal-model-v1',
        'process_flow' => $process_flow,
        'objects' => $objects,
      ],
    ]);
  }

  private function entityFlowPayload(array $actors = [], array $institutions = [], array $flow = []): array {
    return [
      'schema_version' => 'journal-model-v1',
      'storyline_id' => 'original-story',
      'title' => 'Flow fixture',
      'description' => 'An authored flow fixture.',
      'process_flow' => $flow + [
        'chapters' => [],
        'scenes' => [],
        'tasks' => [],
        'objectives' => [],
        'conflicts' => [],
        'branch_choices' => [],
      ],
      'objects' => [
        'actors' => [
          'generation_specs' => $actors,
          'validation_criteria' => [],
          'relationships' => [],
        ],
        'institutions' => $institutions,
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => [], 'validation_criteria' => []],
        'items' => ['generation_specs' => [], 'validation_criteria' => []],
      ],
      'orchestration' => ['generation' => [], 'validation' => []],
    ];
  }

  private function entityFlowHierarchy(array $payload, ?array $canonical = NULL): array {
    [$service] = $this->fixture();
    if ($canonical !== NULL) {
      [$mirror, $definitions, $characters] = $canonical;
      foreach (['actorMirror' => $mirror, 'definitions' => $definitions, 'characters' => $characters] as $name => $value) {
        $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, $name);
        $property->setAccessible(TRUE);
        $property->setValue($service, $value);
      }
    }
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftHierarchyStatus');
    $method->setAccessible(TRUE);
    return $method->invoke($service, [
      'draft_id' => 'draft-1',
      'revision' => 12,
      'status' => 'editing',
      'payload' => $payload,
    ]);
  }

  public function testActorPlacementCatalogFallsBackToCanonicalPortrait(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, lifecycle_state TEXT, portrait TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 8105, 'campaign_id' => 0, 'instance_id' => 'blackroot-chieftain',
      'lifecycle_state' => 'canonical_template', 'portrait' => '/files/canonical.webp',
    ])->execute();
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([
        $database, $this->createMock(StorylineManagerService::class),
        $this->createMock(AccountProxyInterface::class), $this->createMock(UuidInterface::class),
        $this->createMock(TimeInterface::class),
      ])
      ->onlyMethods(['getDraftForViewing'])->getMock();
    $service->method('getDraftForViewing')->with('draft-1')->willReturn([
      'draft_id' => 'draft-1', 'revision' => 4,
      'payload' => ['objects' => ['actors' => ['generation_specs' => [[
        'actor_id' => 'blackroot-chieftain', 'display_name' => 'Blackroot Chieftain',
      ]]]]],
    ]);
    $catalog = $service->storylineActorPlacementCatalog('draft-1');
    $this->assertSame('/files/canonical.webp', $catalog['actors'][0]['portrait_url']);
    $this->assertSame('blackroot-chieftain', $catalog['actors'][0]['actor_id']);
    $this->assertSame('(Unplaced)', $catalog['actors'][0]['placement_label']);
  }

  public function testSetStorylineActorPortraitRejectsInvalidRequestsBeforeSaving(): void {
    [$service] = $this->fixture(NULL, NULL, ['saveDraft']);
    $service->expects($this->never())->method('saveDraft');
    foreach ([
      ['draft-1', '/files/portrait.webp', '', 'storyline_actor_portrait_payload_invalid'],
      ['draft-1', '', 'actor-first', 'storyline_actor_portrait_payload_invalid'],
    ] as [$draft_id, $portrait_url, $actor_id, $message]) {
      try {
        $service->setStorylineActorPortrait($draft_id, 12, $actor_id, $portrait_url);
        $this->fail('Expected invalid portrait payload exception.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame($message, $exception->getMessage());
      }
    }
    try {
      $service->setStorylineActorPortrait('draft-1', 12, 'missing-actor', '/files/portrait.webp');
      $this->fail('Expected missing actor exception.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('storyline_actor_not_found:missing-actor', $exception->getMessage());
    }
  }

  public function testSetStorylineActorPortraitRejectsNonEditableDraft(): void {
    [$service] = $this->fixture(static function (array $draft): array {
      $draft['status'] = 'published';
      return $draft;
    }, NULL, ['saveDraft']);
    $service->expects($this->never())->method('saveDraft');
    try {
      $service->setStorylineActorPortrait('draft-1', 12, 'actor-first', '/files/portrait.webp');
      $this->fail('Expected non-editable portrait exception.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_draft_not_editable', $exception->getMessage());
    }
  }

  public function testSetStorylineActorPortraitPersistsIntoDraftRevision(): void {
    [, $draft] = $this->fixture();
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT, owner_uid INTEGER, revision INTEGER, status TEXT, active_storyline_key TEXT, updated_at INTEGER, draft_payload TEXT, payload_hash TEXT, last_validation_run TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER, draft_payload TEXT, payload_hash TEXT, created_at INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, character_data TEXT)');
    $database->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => 'draft-1', 'owner_uid' => 1, 'revision' => 12, 'status' => 'editing',
      'updated_at' => 1, 'draft_payload' => json_encode($draft['payload'], JSON_THROW_ON_ERROR), 'payload_hash' => '',
    ])->execute();
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('registerStorylineInstitutions');
    $library->method('updateCharacterMemberships');
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([
        $database, $this->createMock(StorylineManagerService::class), $account,
        $this->createMock(UuidInterface::class), $time,
        NULL, NULL, NULL, NULL, $library, NULL, NULL, $this->createMock(ActorDefinitionMirror::class),
      ])
      ->onlyMethods(['getDraft', 'summarizeDraftStatus', 'persistedDraftStatus'])->getMock();
    $service->method('getDraft')->willReturnCallback(static function () use ($database): array {
      $row = $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')->fields('d')->execute()->fetchAssoc();
      $row['payload'] = json_decode($row['draft_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      return $row;
    });
    $service->method('summarizeDraftStatus')->willReturn([]);
    $service->method('persistedDraftStatus')->willReturn([]);

    $saved = $service->setStorylineActorPortrait('draft-1', 12, 'actor-first', '/files/portrait.webp');
    $this->assertSame('/files/portrait.webp', $saved['portrait_url']);
    $this->assertSame('actor-first', $saved['actor_id']);
    $this->assertSame(13, (int) $saved['draft']['revision']);
    $this->assertSame('/files/portrait.webp', $saved['draft']['payload']['objects']['actors']['generation_specs'][0]['portrait_url']);
    $stored = json_decode((string) $database->select('dungeoncrawler_content_storyline_authoring_drafts', 'd')
      ->fields('d', ['draft_payload'])->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('/files/portrait.webp', $stored['objects']['actors']['generation_specs'][0]['portrait_url']);
  }

  private function fixture(?callable $edit_draft = NULL, ?array $dependency_graphs = NULL, array $extra_mocked_methods = []): array {
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(array_merge(['getDraft', 'dependencyGraphsForSubject'], $extra_mocked_methods))
      ->getMock();
    $service->method('dependencyGraphsForSubject')->willReturnCallback(
      static function (string $kind, string $id) use ($dependency_graphs): array {
        if ($dependency_graphs === NULL) {
          return [];
        }
        return (array) ($dependency_graphs[$kind . ':' . $id] ?? $dependency_graphs[$id] ?? []);
      },
    );
    foreach ([
      'draftValidator',
      'questTemplates',
      'objectiveTypes',
      'definitions',
      'institutionLibrary',
      'characters',
      'warningReview',
      'actorMirror',
      'state',
      'imageValidation',
      'idIntegrity',
      'questDependencies',
    ] as $optional) {
      $property = new \ReflectionProperty(StorylineAuthoringDraftService::class, $optional);
      $property->setAccessible(TRUE);
      if (!$property->isInitialized($service)) {
        $property->setValue($service, NULL);
      }
    }
    $objective_types = new \ReflectionProperty(StorylineAuthoringDraftService::class, 'objectiveTypes');
    $objective_types->setAccessible(TRUE);
    $objective_types->setValue($service, ObjectiveTypeTestFactory::service());
    $architecture = (new \ReflectionMethod($service, 'emptyNarrativeArchitecture'))->invoke($service);
    $draft = [
      'draft_id' => 'draft-1',
      'revision' => 12,
      'status' => 'editing',
      'payload' => [
        'schema_version' => 'journal-model-v1',
        'storyline_id' => 'original-story',
        'title' => 'Original fixture',
        'description' => 'An original village adventure.',
        'premise' => 'Two scouts watch their village.',
        'process_flow' => [
          'chapters' => [],
          'scenes' => [],
          'tasks' => [],
          'objectives' => [],
          'conflicts' => [],
          'narrative_architecture' => $architecture,
        ],
        'objects' => [
          'actors' => [
            'generation_specs' => [
              [
                'contact_id' => 'contact-first',
                'actor_id' => 'actor-first',
                'role' => 'scout',
                'display_name' => 'Unnamed scout',
                'motivation' => 'Protect the village.',
                'dialogue' => 'The road is clear.',
                'knowledge' => 'Knows the watch paths.',
                'character_id' => 42,
                'character_sheet_revision' => 3,
              ],
              [
                'contact_id' => 'contact-second',
                'actor_id' => 'actor-second',
                'role' => 'scout',
                'display_name' => 'Second scout',
              ],
            ],
            'validation_criteria' => [],
            'relationships' => [
              [
                'source_actor_id' => 'actor-first',
                'target_actor_id' => 'actor-second',
                'attitude' => 'friendly',
                'bond' => 'ally',
                'notes' => 'They share the village watch.',
              ],
            ],
          ],
          'dungeons' => ['generation_specs' => []],
          'rooms' => ['generation_specs' => [], 'validation_criteria' => []],
          'items' => ['generation_specs' => [], 'validation_criteria' => []],
        ],
        'orchestration' => ['generation' => [], 'validation' => []],
      ],
    ];
    if ($edit_draft !== NULL) {
      $draft = $edit_draft($draft);
    }
    $service->method('getDraft')->with('draft-1')->willReturn($draft);
    return [$service, $draft];
  }

}
