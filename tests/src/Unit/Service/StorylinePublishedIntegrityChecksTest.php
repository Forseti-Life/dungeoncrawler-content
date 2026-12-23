<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;

/**
 * Integration tests for published-integrity storyline checks.
 *
 * @group dungeoncrawler_content
 */
final class StorylinePublishedIntegrityChecksTest extends UnitTestCase {

  private const TEMPLATE_ID = 'story';

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT COLLATE NOCASE PRIMARY KEY, template_id TEXT COLLATE NOCASE NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $database->query('CREATE TABLE {dc_canonical_actor_publications} (actor_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (actor_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY (template_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $database->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY AUTOINCREMENT, family TEXT, definition_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_definition_lifecycle} (family TEXT, definition_id TEXT, status TEXT)');
    $database->query('CREATE TABLE {dc_campaign_characters} (campaign_id INTEGER, instance_id TEXT, lifecycle_state TEXT, type TEXT, name TEXT, character_data TEXT, status INTEGER, created INTEGER)');
    return $database;
  }

  private function seedItem(Connection $database, string $item_id = 'item-rock', string $version = '1.0.0', string $name = 'Rock'): void {
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item',
      'content_id' => $item_id,
      'version' => $version,
      'name' => $name,
      'level' => 1,
      'rarity' => 'common',
      'tags' => '["quest"]',
      'schema_data' => '{"detail":{},"amount":1}',
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => $item_id,
      'version' => $version,
      'source_data' => json_encode([
        'name' => $name,
        'level' => 1,
        'rarity' => 'common',
        'tags' => '["quest"]',
        'schema_data' => '{"detail":{},"amount":1}',
      ], JSON_THROW_ON_ERROR),
    ])->execute();
  }

  private function seedActor(Connection $database, string $actor_id = 'actor-first', string $version = '1.0.0'): void {
    $database->insert('dc_campaign_characters')->fields([
      'campaign_id' => 0,
      'instance_id' => $actor_id,
      'lifecycle_state' => 'canonical_template',
      'type' => 'npc',
      'name' => 'Scout',
      'character_data' => json_encode(['canonical_actor_version' => $version], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_canonical_actor_publications')->fields([
      'actor_id' => $actor_id,
      'version' => $version,
      'source_data' => json_encode([
        'name' => 'Scout',
        'character_data' => json_encode(['canonical_actor_version' => $version], JSON_THROW_ON_ERROR),
      ], JSON_THROW_ON_ERROR),
    ])->execute();
  }

  private function seedQuest(Connection $database, string $quest_id, string $version = '1.0.0'): void {
    $hash = hash('sha256', $quest_id . '@' . $version);
    $database->insert('dc_canonical_quest_publications')->fields([
      'template_id' => $quest_id,
      'version' => $version,
      'source_hash' => $hash,
    ])->execute();
    $database->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => $hash,
      'template_id' => $quest_id,
      'version' => $version,
      'source_data' => json_encode([
        'source' => ['template_id' => $quest_id, 'version' => $version],
      ], JSON_THROW_ON_ERROR),
      'captured_at' => time(),
    ])->execute();
  }

  private function questId(): string {
    return StorylineQuestRecordBuilder::scopedQuestId(self::TEMPLATE_ID, 'task-rock');
  }

  /**
   * @return array<string, mixed>
   */
  private function snapshot(): array {
    $quest_id = $this->questId();
    return [
      'template_id' => self::TEMPLATE_ID,
      'metadata' => [
        'version' => '1.0.0',
        'quest_id_map' => ['task-rock' => $quest_id],
        'generated_outline' => [
          'dungeons' => [['rooms' => [['item_ids' => ['item-rock']]]]],
        ],
        'storyline_builder' => [
          'objectives' => [[
            'objective_id' => 'objective-rock',
            'task_id' => 'task-rock',
            'type' => 'collect',
            'item' => 'item-rock',
            'item_id' => 'item-rock',
            'scene_id' => 'scene-one',
          ]],
          'institutions' => [[
            'institution_id' => 'institution_organization_village-watch',
            'domain' => 'organization',
            'name' => 'Village Watch',
            'description' => 'Keeps the village roads safe.',
            'leader_actor_id' => 'actor-first',
            'member_actor_ids' => ['actor-first'],
            'seat_id' => 'room-seat',
          ]],
        ],
        'item_source_captures' => [['item_id' => 'item-rock', 'version' => '1.0.0']],
        'actor_source_captures' => [['actor_id' => 'actor-first', 'version' => '1.0.0']],
        'quest_source_captures' => [['quest_id' => $quest_id, 'version' => '1.0.0']],
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-one',
        'scenes' => [[
          'scene_id' => 'scene-one',
          'asset_references' => [
            ['asset_type' => 'item', 'asset_id' => 'item-rock', 'link_data' => []],
            ['asset_type' => 'npc', 'asset_id' => 'actor-first', 'link_data' => []],
            ['asset_type' => 'room', 'asset_id' => 'room-seat', 'link_data' => []],
          ],
        ]],
      ]],
      'contacts' => [[
        'entity_id' => 'actor-first',
        'relationship_state' => [
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-one',
          'location_id' => 'room-seat',
          'runtime_materialization' => [
            'canonical_actor_id' => 'actor-first',
            'canonical_location_id' => 'room-seat',
          ],
        ],
      ]],
      'questline' => [
        'quest_nodes' => [[
          'quest_id' => $quest_id,
          'chapter_id' => 'chapter-one',
          'scene_id' => 'scene-one',
          'status' => 'available',
        ]],
      ],
    ];
  }

  private function seededDatabase(): Connection {
    $database = $this->database();
    $this->seedItem($database);
    $this->seedActor($database);
    $this->seedQuest($database, $this->questId());
    return $database;
  }

  private function publish(Connection $database, array $snapshot): void {
    $snapshot['template_id'] = self::TEMPLATE_ID;
    $snapshot['metadata']['version'] = '1.0.0';
    (new StorylinePublicationStorage($database))->recordPublished(self::TEMPLATE_ID, $snapshot);
  }

  private function service(?Connection $database = NULL): StorylineAuthoringDraftService {
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getDraft', 'dependencyGraphsForSubject', 'roomHierarchyStatus', 'dungeonHierarchyStatus'])
      ->getMock();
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
      'structureValidator',
    ] as $name) {
      $this->setProperty($service, $name, NULL);
    }
    $service->method('getDraft')->with('draft-1')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 12,
      'status' => 'editing',
      'payload' => [],
    ]);
    $service->method('dependencyGraphsForSubject')->willReturn([]);
    $service->method('roomHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'room_id' => $id,
      'name' => $id,
      'valid' => TRUE,
      'completion_percent' => 100,
      'validation_checks' => [],
      'findings' => [],
    ]);
    $service->method('dungeonHierarchyStatus')->willReturnCallback(static fn(string $id): array => [
      'dungeon_id' => $id,
      'name' => $id,
      'valid' => TRUE,
      'completion_percent' => 100,
      'validation_checks' => [],
      'findings' => [],
    ]);
    $this->setProperty($service, 'objectiveTypes', ObjectiveTypeTestFactory::service());
    $validator = $this->createMock(QuestStructureValidatorService::class);
    $validator->method('validateDraft')->willReturn([
      'profile' => 'editing',
      'valid' => TRUE,
      'errors' => [],
      'warnings' => [],
      'findings' => [],
      'error_count' => 0,
      'warning_count' => 0,
      'bindings' => [],
      'playable_tasks' => [],
      'task_playability' => [],
      'completeness_percent' => 100,
    ]);
    $this->setProperty($service, 'structureValidator', $validator);
    if ($database !== NULL) {
      $this->setProperty($service, 'database', $database);
    }
    return $service;
  }

  private function setProperty(object $object, string $property, mixed $value): void {
    $reflection = new \ReflectionProperty(StorylineAuthoringDraftService::class, $property);
    $reflection->setAccessible(TRUE);
    $reflection->setValue($object, $value);
  }

  /**
   * @param array<string, mixed> $payload
   * @param array<string, mixed> $draft_extra
   * @return array<string, mixed>
   */
  private function hierarchy(StorylineAuthoringDraftService $service, array $payload, array $draft_extra = []): array {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'draftHierarchyStatus');
    $method->setAccessible(TRUE);
    return $method->invoke($service, $draft_extra + [
      'draft_id' => 'draft-1',
      'revision' => 12,
      'status' => 'editing',
      'payload' => $payload,
    ]);
  }

  /**
   * @param array<string, mixed> $institutions
   * @param array<string, mixed> $draft_extra
   * @return array<string, mixed>
   */
  private function institutionHierarchy(StorylineAuthoringDraftService $service, array $institutions, array $draft_extra = []): array {
    return $this->hierarchy($service, [
      'schema_version' => 'journal-model-v1',
      'objects' => [
        'institutions' => $institutions,
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
    ], $draft_extra);
  }

  /**
   * @param array<string, mixed> $process_flow
   * @param array<string, mixed> $objects
   * @return array<string, mixed>
   */
  private function payload(array $process_flow = [], array $objects = []): array {
    return [
      'schema_version' => 'journal-model-v1',
      'storyline_id' => 'original-story',
      'title' => 'Publication fixture',
      'description' => 'An authored publication fixture.',
      'process_flow' => $process_flow + [
        'chapters' => [],
        'scenes' => [],
        'tasks' => [],
        'objectives' => [],
        'conflicts' => [],
        'branch_choices' => [],
      ],
      'objects' => $objects + [
        'actors' => ['generation_specs' => [], 'validation_criteria' => [], 'relationships' => []],
        'institutions' => [],
        'dungeons' => ['generation_specs' => []],
        'rooms' => ['generation_specs' => []],
        'items' => ['generation_specs' => []],
      ],
      'orchestration' => [],
    ];
  }

  /**
   * @return array<string, mixed>
   */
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

  /**
   * @return array<string, mixed>
   */
  private function taskObjectiveObjects(): array {
    return [
      'items' => [
        'generation_specs' => [
          ['item_id' => 'item-rock', 'quantity' => 10, 'purpose' => 'Quest item'],
        ],
      ],
    ];
  }

  private function activeTaskDefinitions(): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isQuarantined')->willReturn(FALSE);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->method('definitionLifecycle')->willReturn([
      'family' => 'item',
      'definition_id' => 'item-rock',
      'definition_version' => '1.0.0',
      'status' => 'active',
    ]);
    return $definitions;
  }

  /**
   * @return array<string, mixed>
   */
  private function actorSpec(): array {
    return [
      'actor_id' => 'actor-first',
      'contact_id' => 'contact-first',
      'role' => 'scout',
      'display_name' => 'Scout',
      'character_id' => 42,
      'location_id' => 'room-seat',
    ];
  }

  /**
   * @return array{ActorDefinitionMirror, CanonicalDefinitionService, CharacterCreationGmService}
   */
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

  private function normalizedInstitutionLibrary(string $institution_id): InstitutionLibraryService {
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadRow')->with('village-watch')->willReturn([
      'id' => 7,
      'status' => InstitutionLibraryService::STATUS_NORMALIZED,
    ]);
    $library->method('loadByReference')->with($institution_id)->willReturn([
      'canonicalSlug' => 'village-watch',
      'librarySubjectId' => $institution_id,
    ]);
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
              'requestContext' => ['request_source' => 'storyline_authoring'],
            ],
          ],
        ],
      ],
    ]);
    return $library;
  }

  /**
   * @return array<string, mixed>
   */
  private function institutionRow(): array {
    return [
      'institution_id' => 'institution_organization_village-watch',
      'domain' => 'organization',
      'name' => 'Village Watch',
      'description' => 'Keeps the village roads safe.',
    ];
  }

  public function testUnpublishedDraftMakesPublishedChecksNotApplicable(): void {
    $database = $this->seededDatabase();
    $service = $this->service($database);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());
    $hierarchy = $this->hierarchy($service, $this->payload($this->taskObjectiveFlow(), $this->taskObjectiveObjects()));
    $this->assertTrue($hierarchy['valid'], json_encode($hierarchy['findings']));
    $this->assertSame([], $hierarchy['findings']);

    $item = $hierarchy['items'][0];
    $this->assertTrue($item['valid']);
    $this->assertSame(100, $item['completion_percent']);
    $this->assertPublishedCheck($item['validation_checks'], 'item', 'item-rock', 'na');

    $objective = $hierarchy['objectives'][0];
    $this->assertTrue($objective['valid']);
    $this->assertPublishedCheck($objective['validation_checks'], 'objective', 'objective-rock', 'na');

    $task = $hierarchy['tasks'][0];
    $this->assertTrue($task['valid']);
    $this->assertPublishedCheck($task['validation_checks'], 'task', 'task-rock', 'na');
  }

  public function testPublishedSnapshotPassesTaskItemAndObjectiveChecks(): void {
    $database = $this->seededDatabase();
    $this->publish($database, $this->snapshot());
    $service = $this->service($database);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());
    $hierarchy = $this->hierarchy($service, $this->payload($this->taskObjectiveFlow(), $this->taskObjectiveObjects()), [
      'published_template_id' => self::TEMPLATE_ID,
    ]);
    $this->assertTrue($hierarchy['valid'], json_encode($hierarchy['findings']));
    $this->assertSame([], $hierarchy['findings']);

    $item = $hierarchy['items'][0];
    $this->assertTrue($item['valid']);
    $this->assertSame(100, $item['completion_percent']);
    $this->assertPublishedCheck($item['validation_checks'], 'item', 'item-rock', 'pass');

    $objective = $hierarchy['objectives'][0];
    $this->assertTrue($objective['valid']);
    $this->assertPublishedCheck($objective['validation_checks'], 'objective', 'objective-rock', 'pass');

    $task = $hierarchy['tasks'][0];
    $this->assertTrue($task['valid']);
    $this->assertPublishedCheck($task['validation_checks'], 'task', 'task-rock', 'pass');
  }

  public function testQuarantinedPublishedItemFailsItemPublishedIntegrity(): void {
    $database = $this->seededDatabase();
    $this->publish($database, $this->snapshot());
    $database->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'family' => 'item',
      'definition_id' => 'item-rock',
    ])->execute();
    $service = $this->service($database);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());
    $hierarchy = $this->hierarchy($service, $this->payload($this->taskObjectiveFlow(), $this->taskObjectiveObjects()), [
      'published_template_id' => self::TEMPLATE_ID,
    ]);
    $this->assertFalse($hierarchy['valid']);
    $item = $hierarchy['items'][0];
    $this->assertFalse($item['valid']);
    $this->assertSame(0, $item['completion_percent']);
    $check = $this->assertPublishedCheck($item['validation_checks'], 'item', 'item-rock', 'fail');
    $this->assertSame('pub_item_quarantined', $check['finding_code']);
    $finding = $this->finding($hierarchy['findings'], 'storyline_item_published_invalid', 'item', 'item-rock');
    $this->assertSame('automated', $finding['resolution']);
  }

  public function testPublishedActorIntactThenBrokenSheetFailsActorPublishedIntegrity(): void {
    $database = $this->seededDatabase();
    $payload = $this->payload([], [
      'actors' => [
        'generation_specs' => [$this->actorSpec()],
        'validation_criteria' => [],
        'relationships' => [],
      ],
      'rooms' => [
        'generation_specs' => [['room_id' => 'room-seat']],
      ],
    ]);
    $this->publish($database, $this->snapshot());
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $service = $this->service($database);
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);
    $hierarchy = $this->hierarchy($service, $payload, ['published_template_id' => self::TEMPLATE_ID]);
    $this->assertTrue($hierarchy['valid'], json_encode($hierarchy['findings']));
    $actor = $hierarchy['actors'][0];
    $this->assertTrue($actor['valid']);
    $this->assertPublishedCheck($actor['validation_checks'], 'actor', 'actor-first', 'pass');

    $database->delete('dc_canonical_actor_publications')
      ->condition('actor_id', 'actor-first')
      ->execute();
    [$mirror, $definitions, $characters] = $this->canonicalActorMocks();
    $service = $this->service($database);
    $this->setProperty($service, 'actorMirror', $mirror);
    $this->setProperty($service, 'definitions', $definitions);
    $this->setProperty($service, 'characters', $characters);
    $hierarchy = $this->hierarchy($service, $payload, ['published_template_id' => self::TEMPLATE_ID]);
    $this->assertFalse($hierarchy['valid']);
    $actor = $hierarchy['actors'][0];
    $this->assertFalse($actor['valid']);
    $this->assertSame('storyline_actor_published_invalid', $actor['code']);
    $check = $this->assertPublishedCheck($actor['validation_checks'], 'actor', 'actor-first', 'fail');
    $this->assertSame('pub_actor_pin_invalid', $check['finding_code']);
    $finding = $this->finding($hierarchy['findings'], 'storyline_actor_published_invalid', 'actor', 'actor-first');
    $this->assertArrayNotHasKey('resolution', $finding);
  }

  public function testPublishedInstitutionIntactThenMissingLeaderWarnsInstitutionPublishedIntegrity(): void {
    $database = $this->seededDatabase();
    $institution_id = 'institution_organization_village-watch';
    $this->publish($database, $this->snapshot());
    $service = $this->service($database);
    $this->setProperty($service, 'institutionLibrary', $this->normalizedInstitutionLibrary($institution_id));
    $hierarchy = $this->institutionHierarchy($service, [$this->institutionRow()], ['published_template_id' => self::TEMPLATE_ID]);
    $this->assertTrue($hierarchy['valid'], json_encode($hierarchy['findings']));
    $institution = $hierarchy['institutions'][0];
    $this->assertTrue($institution['valid']);
    $this->assertPublishedCheck($institution['validation_checks'], 'institution', $institution_id, 'pass');

    $broken_database = $this->seededDatabase();
    $snapshot = $this->snapshot();
    $snapshot['metadata']['storyline_builder']['institutions'][0]['leader_actor_id'] = 'actor-ghost';
    $this->publish($broken_database, $snapshot);
    $service = $this->service($broken_database);
    $this->setProperty($service, 'institutionLibrary', $this->normalizedInstitutionLibrary($institution_id));
    $hierarchy = $this->institutionHierarchy($service, [$this->institutionRow()], ['published_template_id' => self::TEMPLATE_ID]);
    $this->assertTrue($hierarchy['valid'], json_encode($hierarchy['findings']));
    $institution = $hierarchy['institutions'][0];
    $this->assertTrue($institution['valid']);
    $check = $this->assertPublishedCheck($institution['validation_checks'], 'institution', $institution_id, 'warn');
    $this->assertSame('pub_institution_leader_missing', $check['finding_code']);
    $this->assertSame('automated', $check['resolution']);
    $this->assertSame([], $hierarchy['findings']);
  }

  public function testMissingQuestPinFailsTaskPublishedIntegrity(): void {
    $database = $this->seededDatabase();
    $this->publish($database, $this->snapshot());
    $database->delete('dc_canonical_quest_publications')
      ->condition('template_id', $this->questId())
      ->execute();
    $service = $this->service($database);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());
    $hierarchy = $this->hierarchy($service, $this->payload($this->taskObjectiveFlow(), $this->taskObjectiveObjects()), [
      'published_template_id' => self::TEMPLATE_ID,
    ]);
    $this->assertFalse($hierarchy['valid']);
    $task = $hierarchy['tasks'][0];
    $this->assertFalse($task['valid']);
    $check = $this->assertPublishedCheck($task['validation_checks'], 'task', 'task-rock', 'fail');
    $this->assertSame('pub_task_pin_invalid', $check['finding_code']);
    $finding = $this->finding($hierarchy['findings'], 'storyline_task_published_invalid', 'task', 'task-rock');
    $this->assertSame('automated', $finding['resolution']);
    $objective = $hierarchy['objectives'][0];
    $this->assertPublishedCheck($objective['validation_checks'], 'objective', 'objective-rock', 'pass');
  }

  public function testMissingPublishedObjectiveFailsObjectivePublishedIntegrity(): void {
    $database = $this->seededDatabase();
    $snapshot = $this->snapshot();
    unset($snapshot['metadata']['storyline_builder']['objectives']);
    $this->publish($database, $snapshot);
    $service = $this->service($database);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());
    $hierarchy = $this->hierarchy($service, $this->payload($this->taskObjectiveFlow(), $this->taskObjectiveObjects()), [
      'published_template_id' => self::TEMPLATE_ID,
    ]);
    $this->assertFalse($hierarchy['valid']);
    $objective = $hierarchy['objectives'][0];
    $this->assertFalse($objective['valid']);
    $check = $this->assertPublishedCheck($objective['validation_checks'], 'objective', 'objective-rock', 'fail');
    $this->assertSame('pub_objective_missing', $check['finding_code']);
    $finding = $this->finding($hierarchy['findings'], 'storyline_objective_published_invalid', 'objective', 'objective-rock');
    $this->assertSame('automated', $finding['resolution']);
  }

  public function testCorruptPublishedSnapshotFailsEveryApplicableCheck(): void {
    $database = $this->seededDatabase();
    $snapshot = $this->snapshot();
    $this->publish($database, $snapshot);
    $corrupt = $snapshot;
    $corrupt['template_id'] = self::TEMPLATE_ID;
    $corrupt['metadata']['version'] = '1.0.0';
    $corrupt['metadata']['tampered'] = TRUE;
    $database->update('dc_canonical_storyline_versions')
      ->fields(['template_data' => json_encode($corrupt, JSON_THROW_ON_ERROR)])
      ->condition('template_id', self::TEMPLATE_ID)
      ->execute();
    $service = $this->service($database);
    $this->setProperty($service, 'definitions', $this->activeTaskDefinitions());
    $hierarchy = $this->hierarchy($service, $this->payload($this->taskObjectiveFlow(), $this->taskObjectiveObjects()), [
      'published_template_id' => self::TEMPLATE_ID,
    ]);
    $this->assertFalse($hierarchy['valid']);
    foreach ([
      ['item', $hierarchy['items'][0]['validation_checks']],
      ['objective', $hierarchy['objectives'][0]['validation_checks']],
      ['task', $hierarchy['tasks'][0]['validation_checks']],
    ] as [$type, $checks]) {
      $check = $this->assertPublishedCheck($checks, $type, $type === 'item' ? 'item-rock' : ($type === 'task' ? 'task-rock' : 'objective-rock'), 'fail');
      $this->assertSame('pub_snapshot_invalid', $check['finding_code']);
    }
    $this->finding($hierarchy['findings'], 'storyline_item_published_invalid', 'item', 'item-rock');
    $this->finding($hierarchy['findings'], 'storyline_objective_published_invalid', 'objective', 'objective-rock');
    $this->finding($hierarchy['findings'], 'storyline_task_published_invalid', 'task', 'task-rock');
  }

  /**
   * @param array<int, array<string, mixed>> $checks
   * @return array<string, mixed>
   */
  private function assertPublishedCheck(array $checks, string $type, string $object_id, string $state): array {
    $matched = NULL;
    foreach ($checks as $check) {
      if (($check['check_id'] ?? NULL) === 'pub:' . $type . ':' . $object_id) {
        $matched = $check;
        break;
      }
    }
    $this->assertNotNull($matched, 'Missing PUB check for ' . $type . ':' . $object_id);
    $this->assertSame($state, $matched['state']);
    $this->assertSame($type, $matched['object_type']);
    $this->assertSame($object_id, $matched['object_id']);
    $this->assertSame('pub', $matched['check_type']);
    $this->assertSame('publication_snapshot', $matched['source']);
    $this->assertSame($state === 'fail', $matched['blocks_publish']);
    $this->assertSame(in_array($state, ['pass', 'fail'], TRUE), $matched['counts_toward_completion']);
    $this->assertSame($state === 'na' ? NULL : 'automated', $matched['resolution']);
    if ($state === 'na') {
      $this->assertSame('unpublished', $matched['evidence']['reason'] ?? NULL);
    }
    if (in_array($state, ['fail', 'warn'], TRUE)) {
      $this->assertNotNull($matched['finding_code']);
    }
    return $matched;
  }

  /**
   * @param array<int, array<string, mixed>> $findings
   * @return array<string, mixed>
   */
  private function finding(array $findings, string $code, string $entity_type, string $entity_id): array {
    foreach ($findings as $finding) {
      if (($finding['code'] ?? NULL) === $code
        && ($finding['entity_type'] ?? NULL) === $entity_type
        && ($finding['entity_id'] ?? NULL) === $entity_id) {
        return $finding;
      }
    }
    $this->fail('Missing finding ' . $code . ' for ' . $entity_type . ':' . $entity_id . ' in ' . json_encode($findings));
  }

}
