<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\QuestDependencyProjectionService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestInstitutionDispositionMutationService;
use Drupal\dungeoncrawler_content\Service\QuestStructureValidatorService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\dungeoncrawler_content\Support\MultiSetCanonicalCatalog;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Isolated Rocks-shaped end-to-end acceptance flow for the quest subsystem.
 *
 * Covers authoring/dependency resolution, structure validation, publication,
 * campaign activation, journal visibility, and player completion against
 * throwaway SQLite databases only.
 */
#[\PHPUnit\Framework\Attributes\Group('dungeoncrawler_content')]
final class QuestRocksFlowAcceptanceTest extends UnitTestCase {

  private const DRAFT_ID = 'draft-11111111-1111-4111-8111-111111111111';
  private const TEMPLATE_ID = 'original-rocks-shaped-fixture';
  private const SCOPED_QUEST_ID = 'original-rocks-shaped-fixture-task-available-7efaaf85';
  private const ITEM_ID = 'draft-11111111-1111-4111-8111-111111111111-item-a-collectible-rock';
  private const OBJECTIVE_ID = 'draft-11111111-1111-4111-8111-111111111111-objective-collect-rocks';
  private const CHAPTER_ID = 'storyline-chapter';
  private const SCENE_ID = 'scene-collect-rocks';
  private const COLLECTIBLE_KEY = 'draft_11111111_1111_4111_8111_111111111111_item_a_collectible_rock';
  private const CANONICAL_COLLECTIBLE_ID = 'quest_collect_bd375120_3bd6fdf1_draft_11111111_1111_4111_8111_111111111111_item_a_collectible_rock';
  private const COLLECTIBLE_LABEL = 'Draft 11111111 1111 4111 8111 111111111111 Item A Collectible Rock';

  private function fixture(): array {
    $path = dirname(__DIR__, 4) . '/tests/fixtures/quest_subsystem/rocks-shaped.json';
    return json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function rocksPayload(): array {
    $payload = $this->fixture()['payload'];
    $payload['process_flow']['journal_entries'][0]['room_ids'] = [self::SCENE_ID];
    return $payload;
  }

  private function catalog(): MultiSetCanonicalCatalog {
    $objective = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/catalog/objective_types.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $reserved = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/catalog/reserved_ids.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    return new MultiSetCanonicalCatalog([
      CanonicalCatalogService::SET_OBJECTIVE_TYPES => [
        'entries' => $objective['entries'],
        'set_version' => '2.4.0',
        'schema_version' => (string) ($objective['schema_version'] ?? '1.0.0'),
        'label' => (string) ($objective['label'] ?? 'Objective types'),
        'source_hash' => str_repeat('a', 64),
      ],
      CanonicalCatalogService::SET_RESERVED_IDS => [
        'entries' => $reserved['entries'],
        'set_version' => '3.1.0',
        'schema_version' => (string) ($reserved['schema_version'] ?? '1.0.0'),
        'label' => (string) ($reserved['label'] ?? 'Reserved ids'),
        'source_hash' => str_repeat('b', 64),
      ],
    ]);
  }

  private function canonicalItemPayload(): array {
    return [
      'schema_version' => '1.0.0',
      'item_id' => self::ITEM_ID,
      'name' => 'River stone',
      'item_type' => 'collectible_item',
      'level' => 0,
      'rarity' => 'common',
      'description' => 'A smooth river stone.',
    ];
  }

  private function createAuthoringDatabase(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT, name TEXT, version TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    return $db;
  }

  private function createPublicationDatabase(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_storyline_authoring_drafts} (draft_id TEXT PRIMARY KEY, owner_uid INTEGER, source_draft_id TEXT, source_revision INTEGER, source_template_id TEXT, revision INTEGER, status TEXT, active_storyline_key TEXT, draft_payload TEXT, payload_hash TEXT, last_validation_run TEXT, created_at INTEGER, updated_at INTEGER, published_template_id TEXT, published_at INTEGER, publication_receipt TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_storyline_draft_revisions} (draft_id TEXT, revision INTEGER, owner_uid INTEGER)');
    $db->query('CREATE TABLE {users_field_data} (uid INTEGER, default_langcode INTEGER, name TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT, name TEXT, version TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY (item_id, version))');
    $db->query('CREATE TABLE {dc_canonical_storyline_versions} (publication_id TEXT PRIMARY KEY, template_id TEXT NOT NULL, template_data TEXT NOT NULL, created_at INTEGER NOT NULL, is_publication INTEGER NOT NULL DEFAULT 0)');
    $db->query('CREATE TABLE {dc_canonical_quests} (
      id INTEGER PRIMARY KEY AUTOINCREMENT, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT,
      level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER,
      storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT,
      objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, gm_notes TEXT, created_at INTEGER, updated_at INTEGER,
      UNIQUE(template_id, version)
    )');
    $db->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER PRIMARY KEY, family TEXT NOT NULL, definition_id TEXT NOT NULL)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, name TEXT, publication_status TEXT, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, version TEXT, dungeon_payload TEXT, published_at INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_id TEXT, dungeon_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, dungeon_payload TEXT, created_by INTEGER, updated_by INTEGER, updated_at INTEGER)');
    $db->insert('users_field_data')->fields(['uid' => 1, 'default_langcode' => 1, 'name' => 'gm'])->execute();
    return $db;
  }

  private function createCampaignDatabase(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_quests} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, quest_id TEXT, source_template_id TEXT, quest_name TEXT, quest_description TEXT, quest_type TEXT, quest_data TEXT, generated_objectives TEXT, objective_states TEXT, generated_rewards TEXT, template_version TEXT, status TEXT, giver_npc_id INTEGER, location_id TEXT, storyline_id TEXT, storyline_chapter_id TEXT, storyline_scene_id TEXT, parent_chain_id INTEGER, chain_position INTEGER, created_at INTEGER DEFAULT 0, available_at INTEGER, expires_at INTEGER, revision INTEGER NOT NULL DEFAULT 1, UNIQUE(campaign_id, quest_id))');
    $db->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, party_id INTEGER, objective_states TEXT, current_phase INTEGER, branch_choice TEXT, variables TEXT, started_at INTEGER, last_updated INTEGER, completed_at INTEGER, outcome TEXT)');
    $db->query('CREATE TABLE {dc_campaign_quest_log} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, quest_id TEXT, character_id INTEGER, event_type TEXT, event_data TEXT, narrative_text TEXT, timestamp INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, storyline_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, character_id INTEGER, uuid TEXT, instance_id TEXT, source_character_id INTEGER, state_data TEXT, type TEXT, role TEXT, is_active INTEGER)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER, UNIQUE (campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE (campaign_id, item_instance_id))');
    $db->query('CREATE TABLE {dc_campaign_log} (campaign_id INTEGER, log_type TEXT, message TEXT, context TEXT, encounter_instance_id TEXT, room_id TEXT, created INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'character_id' => 0,
      'uuid' => '11111111-1111-1111-1111-111111111111',
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => '{}',
      'type' => 'pc',
      'role' => 'player',
      'is_active' => 1,
    ])->execute();
    return $db;
  }

  public function testRocksShapedEndToEndFlow(): void {
    $fixture = $this->fixture();
    $payload = $this->rocksPayload();
    $draft_service_shell = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $migrate = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'migrateQuestModelPayload');
    $migrated = $migrate->invoke($draft_service_shell, $fixture['payload']);
    $mirrored = $migrated;
    $mirrored['process_flow']['journal_entries'] = $mirrored['process_flow']['scenes'];

    // Authoring: missing rock dependency resolves through create action once.
    $adb = $this->createAuthoringDatabase();
    $defs = new CanonicalDefinitionService($adb, new DefinitionSchemaValidator());
    $deps = new QuestDependencyProjectionService($defs);

    $missing_payload = $payload;
    $missing_payload['objects']['items']['generation_specs'] = [];
    $missing_projection = $deps->project($missing_payload);
    $this->assertSame('missing_definition', $missing_projection['requirements']['item:' . self::ITEM_ID]['state']);
    $this->assertSame('create_item', $missing_projection['item_dependencies'][self::ITEM_ID]['create_action']['action']);
    $missing_errors = array_values(array_filter(
      $missing_projection['findings'],
      static fn(array $finding): bool => $finding['code'] === 'objective_item_spec_missing'
    ));
    $this->assertCount(1, $missing_errors);
    $this->assertSame('error', $missing_errors[0]['severity']);

    $saved = $defs->saveDefinition('item', NULL, $this->canonicalItemPayload());
    $this->assertTrue($saved['created']);
    $this->assertSame('1.0.0', $saved['version']);
    $this->assertSame(self::ITEM_ID, $saved['definition_id']);

    // Repeating the create action must not duplicate the canonical item.
    $repeat_error = NULL;
    try {
      $defs->saveDefinition('item', NULL, $this->canonicalItemPayload());
    }
    catch (\InvalidArgumentException $exception) {
      $repeat_error = $exception->getMessage();
    }
    $this->assertSame('definition_exists', $repeat_error);
    $this->assertSame(1, (int) $adb->query("SELECT COUNT(*) FROM {dungeoncrawler_content_registry} WHERE content_type = 'item'")->fetchField());
    $this->assertSame(1, (int) $adb->query('SELECT COUNT(*) FROM {dc_canonical_item_publications}')->fetchField());

    $canonical_only = $deps->project($missing_payload);
    $canonical_requirement = $canonical_only['requirements']['item:' . self::ITEM_ID];
    $this->assertSame('canonical_realization', $canonical_requirement['state']);
    $this->assertSame('1.0.0', $canonical_requirement['canonical_version']);
    $this->assertFalse($canonical_requirement['draft_spec_present']);
    $this->assertSame(7, $canonical_requirement['required_count']);
    $this->assertSame(7, $canonical_requirement['runtime_instances_required']);
    $warning_codes = array_column($canonical_only['findings'], 'code');
    $this->assertContains('objective_item_quantity_unspecified', $warning_codes);
    $this->assertNotContains('objective_item_spec_missing', $warning_codes);

    $resolved_payload = $missing_payload;
    $resolved_payload['objects']['items']['generation_specs'] = $payload['objects']['items']['generation_specs'];
    $this->assertCount(1, $resolved_payload['objects']['items']['generation_specs']);
    $resolved = $deps->project($resolved_payload);
    $resolved_requirement = $resolved['requirements']['item:' . self::ITEM_ID];
    $this->assertTrue($resolved_requirement['draft_spec_present']);
    $this->assertSame('objects.items.generation_specs[0]', $resolved_requirement['draft_spec_path']);
    $this->assertSame('1.0.0', $resolved_requirement['canonical_version']);
    $resolved_errors = array_values(array_filter($resolved['findings'], static fn(array $finding): bool => $finding['severity'] === 'error'));
    $this->assertSame([], $resolved_errors);

    $migrated_projection = $deps->project($mirrored);
    $this->assertTrue($migrated_projection['requirements']['item:' . self::ITEM_ID]['draft_spec_present']);
    $this->assertSame('task-available', $migrated_projection['item_dependencies'][self::ITEM_ID]['required_by'][0]['task_id']);
    $this->assertSame('draft_spec_present', $migrated_projection['requirements']['scene:' . self::SCENE_ID]['state']);
    $migrated_errors = array_values(array_filter($migrated_projection['findings'], static fn(array $finding): bool => $finding['severity'] === 'error'));
    $this->assertSame([], $migrated_errors);

    // Structure validator agrees across editing and publication profiles.
    $catalog = $this->catalog();
    $objective_types = ObjectiveTypeTestFactory::service();
    $structure = new QuestStructureValidatorService($catalog, $objective_types, $defs, NULL, $deps);
    $structure_results = [];
    foreach (['editing', 'publication'] as $profile) {
      $candidate = $fixture;
      $candidate['payload'] = $mirrored;
      $structure_results[$profile] = $structure->validateDraft($candidate, $profile);
    }
    foreach ($structure_results as $result) {
      $this->assertFalse($result['valid']);
      $this->assertSame(1, $result['warning_count']);
      $this->assertSame(1, $result['error_count']);
      $this->assertSame(['objective_item_quantity_unspecified'], array_column($result['warnings'], 'code'));
      $this->assertSame(['quest_metadata_default_used'], array_column($result['errors'], 'code'));
      $this->assertSame(['task-available'], $result['playable_tasks']);
      $this->assertTrue($result['task_playability']['task-available']['playable']);
      $this->assertSame(100, $result['task_playability']['task-available']['completion_percent']);
      $this->assertSame(['quest_metadata_default_used'], $result['task_playability']['task-available']['missing']);
      $this->assertSame(100, $result['completeness_percent']);
      $this->assertSame('1.0.0', $result['bindings']['linked_sources']['items'][self::ITEM_ID]['current_version']);
    }
    $this->assertSame($structure_results['editing']['findings'], $structure_results['publication']['findings']);
    $this->assertSame($structure_results['editing']['task_playability'], $structure_results['publication']['task_playability']);

    // Publication database: draft, canonical item, real validation, then publish.
    $publish_payload = $payload;
    $publish_payload['process_flow']['quest_defaults'] = [
      'quest_type' => 'module_story',
      'level_min' => 1,
      'level_max' => 1,
      'estimated_duration_minutes' => 20,
      'rewards' => ['xp' => 60, 'gold' => 0, 'items' => []],
      'story_impact' => [
        'world_state_changes' => [],
        'faction_standing_changes' => [],
        'reputation_changes' => [],
      ],
    ];
    $pdb = $this->createPublicationDatabase();
    $pdb->insert('dungeoncrawler_content_storyline_authoring_drafts')->fields([
      'draft_id' => self::DRAFT_ID,
      'owner_uid' => 1,
      'revision' => 1,
      'status' => 'editing',
      'draft_payload' => json_encode($publish_payload, JSON_THROW_ON_ERROR),
      'payload_hash' => str_repeat('c', 64),
      'last_validation_run' => '',
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();
    $pdb->insert('dungeoncrawler_content_storyline_draft_revisions')->fields([
      'draft_id' => self::DRAFT_ID,
      'revision' => 1,
      'owner_uid' => 1,
    ])->execute();
    $pdefs = new CanonicalDefinitionService($pdb, new DefinitionSchemaValidator());
    $pdefs->saveDefinition('item', NULL, $this->canonicalItemPayload());
    $quest_templates = new CanonicalQuestTemplateService($pdb);

    $user = $this->createMock(AccountProxyInterface::class);
    $user->method('hasPermission')->willReturn(TRUE);
    $user->method('id')->willReturn(1);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(12345);
    $pdeps = new QuestDependencyProjectionService($pdefs);
    $pstructure = new QuestStructureValidatorService($catalog, $objective_types, $pdefs, NULL, $pdeps);

    $real_manager = $this->createMock(StorylineManagerService::class);
    $real_manager->method('prepareStorylineDefinition')->willReturnCallback(static fn(array $definition): array => $definition);
    $real_manager->method('validateStorylineEndToEndContract')->willReturn(['valid' => TRUE, 'errors' => [], 'warnings' => [], 'stages' => []]);
    $real_manager->method('validateAuthoredRoomDungeonBindings')->willReturn([]);
    $real_service = new StorylineAuthoringDraftService(
      $pdb,
      $real_manager,
      $user,
      $this->createMock(UuidInterface::class),
      $time,
      new DefinitionSchemaValidator(),
      $quest_templates,
      $objective_types,
      $pdefs,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      $pdeps,
      $pstructure
    );

    $draft_validation = [];
    foreach (['editing', 'publication'] as $profile) {
      $draft_validation[$profile] = $real_service->validateDraft(self::DRAFT_ID, $profile);
    }
    $expected_stages = [
      'authored_room_district_bindings',
      'actor_character_sheets',
      'district_room_validation',
      'world_placement',
      'authored_questline_edges',
      'storyline_image',
      'id_integrity',
    ];
    foreach ($draft_validation as $result) {
      $this->assertFalse($result['valid']);
      $this->assertGreaterThanOrEqual(1, $result['error_count']);
      $finding_codes = array_column($result['findings'], 'code');
      $this->assertContains('objective_item_quantity_unspecified', $finding_codes);
      $this->assertContains('warning', array_column($result['findings'], 'severity'));
      $this->assertContains('error', array_column($result['findings'], 'severity'));
      $this->assertSame($expected_stages, array_column($result['stages'], 'stage'));
      $this->assertSame(['task-available'], $result['playable_tasks']);
      $this->assertTrue($result['task_playability']['task-available']['playable']);
      $this->assertSame(100, $result['task_playability']['task-available']['completion_percent']);
      $this->assertSame(100, $result['completeness_percent']);
      $this->assertSame(1, $result['validation_bindings']['draft_revision']);
      $this->assertSame('1.0.0', $result['validation_bindings']['linked_sources']['items'][self::ITEM_ID]['current_version']);
    }
    $this->assertSame($draft_validation['editing']['findings'], $draft_validation['publication']['findings']);

    $publish_manager = $this->createMock(StorylineManagerService::class);
    $publish_manager->method('prepareStorylineDefinition')->willReturnCallback(static fn(array $definition): array => $definition);
    $publish_manager->method('saveTemplate')->willReturnCallback(static function (array $definition) use ($pdb): array {
      $publication_id = (new StorylinePublicationStorage($pdb))->recordPublished((string) $definition['template_id'], $definition);
      return ['template_id' => $definition['template_id'], 'publication_id' => $publication_id, 'template_data' => $definition];
    });
    $publish_service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->setConstructorArgs([
        $pdb,
        $publish_manager,
        $user,
        $this->createMock(UuidInterface::class),
        $time,
        NULL,
        $quest_templates,
        $objective_types,
        $pdefs,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        NULL,
        $pdeps,
        $pstructure,
      ])
      ->onlyMethods(['getDraft', 'validateDraft'])
      ->getMock();
    $load_draft_row = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'loadDraftRow');
    $draft_loader = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(StorylineAuthoringDraftService::class, 'database'))->setValue($draft_loader, $pdb);
    $publish_service->method('getDraft')->willReturnCallback(static fn(string $draft_id): array => $load_draft_row->invoke($draft_loader, $draft_id));
    $publish_service->method('validateDraft')->willReturnCallback(static function (string $draft_id, string $profile = 'publication') use ($load_draft_row, $draft_loader, $pstructure): array {
      $draft = $load_draft_row->invoke($draft_loader, $draft_id);
      $draft['payload']['process_flow']['journal_entries'] = $draft['payload']['process_flow']['scenes'];
      return $pstructure->validateDraft($draft, $profile);
    });

    $published = $publish_service->publishDraft(self::DRAFT_ID, 1);
    $this->assertSame(self::DRAFT_ID, $published['draft_id']);
    $this->assertSame(1, $published['revision']);
    $this->assertSame(self::TEMPLATE_ID, $published['template_id']);
    $this->assertSame(self::TEMPLATE_ID, $published['template']['template_id']);
    $publication_id = $published['template']['publication_id'];
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $publication_id);
    $this->assertCount(1, $published['quest_records']);
    $quest_record = $published['quest_records'][0];
    $this->assertSame(self::SCOPED_QUEST_ID, $quest_record['template_id']);
    $this->assertSame('1.0.1', $quest_record['version']);
    $this->assertTrue($quest_record['created']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $quest_record['source_hash']);

    $template_data = $published['template']['template_data'];
    $this->assertSame(self::TEMPLATE_ID, $template_data['template_id']);
    $this->assertSame('The Seven Stones', $template_data['name']);
    $builder_objective = $template_data['metadata']['storyline_builder']['objectives'][0];
    $this->assertSame(self::OBJECTIVE_ID, $builder_objective['objective_id']);
    $this->assertSame('task-available', $builder_objective['task_id']);
    $this->assertSame(self::ITEM_ID, $builder_objective['item']);
    $this->assertSame('7', (string) $builder_objective['required']);
    $this->assertSame(self::SCOPED_QUEST_ID, $template_data['metadata']['quest_id_map']['task-available']);
    $this->assertSame('published-v1', $template_data['metadata']['quest_capture_contract']);
    $this->assertSame('published-v1', $template_data['metadata']['actor_capture_contract']);
    $this->assertSame('published-v1', $template_data['metadata']['item_capture_contract']);
    $this->assertSame([['quest_id' => self::SCOPED_QUEST_ID, 'version' => '1.0.1']], $template_data['metadata']['quest_source_captures']);
    $this->assertSame([['item_id' => self::ITEM_ID, 'version' => '1.0.0']], $template_data['metadata']['item_source_captures']);
    $this->assertSame([self::SCOPED_QUEST_ID], $template_data['metadata']['draft_owned_quest_ids']);

    $receipt = $published['publication_receipt'];
    $this->assertSame(12345, $receipt['published_at']);
    $this->assertSame(1, $receipt['author_uid']);
    $this->assertSame(self::DRAFT_ID, $receipt['draft_id']);
    $this->assertSame(1, $receipt['draft_revision']);
    $this->assertSame(self::TEMPLATE_ID, $receipt['template_id']);
    $this->assertSame($publication_id, $receipt['publication_id']);
    $this->assertSame($publication_id, $receipt['canonical_template_hash']);
    $this->assertSame(str_repeat('c', 64), $receipt['draft_payload_hash']);
    $this->assertSame([['quest_id' => self::SCOPED_QUEST_ID, 'version' => '1.0.1']], $receipt['quest_source_captures']);

    $stored = (new StorylinePublicationStorage($pdb))->load(self::TEMPLATE_ID, $publication_id);
    $this->assertTrue($stored['is_publication']);
    $this->assertSame(self::TEMPLATE_ID, $stored['template_data']['template_id']);
    $this->assertSame($publication_id, $stored['publication_id']);

    $replay = $publish_service->publishDraft(self::DRAFT_ID, 1);
    $this->assertTrue($replay['idempotent_replay']);
    $this->assertSame($receipt, $replay['publication_receipt']);
    $this->assertArrayNotHasKey('template', $replay);
    $this->assertArrayNotHasKey('quest_records', $replay);

    $canonical_quests = $pdb->query('SELECT * FROM {dc_canonical_quests}')->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $canonical_quests);
    $canonical_quest = $canonical_quests[0];
    $this->assertSame(self::SCOPED_QUEST_ID, $canonical_quest['template_id']);
    $this->assertSame('1.0.0', $canonical_quest['version']);
    $this->assertSame('Collect all 7 rocks', $canonical_quest['name']);
    $this->assertSame('module_story', $canonical_quest['quest_type']);
    $this->assertSame(self::TEMPLATE_ID, $canonical_quest['storyline_template_id']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $canonical_quest['contract_hash']);
    $canonical_objectives = json_decode((string) $canonical_quest['objectives_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(self::OBJECTIVE_ID, $canonical_objectives[0]['objectives'][0]['objective_id']);
    $this->assertSame(self::ITEM_ID, $canonical_objectives[0]['objectives'][0]['item']);
    $this->assertSame('7', (string) $canonical_objectives[0]['objectives'][0]['target_count']);
    $this->assertSame(['xp' => 60, 'gold' => 0, 'items' => []], json_decode((string) $canonical_quest['rewards_schema'], TRUE, 512, JSON_THROW_ON_ERROR));

    $draft_row = $pdb->query('SELECT status, published_template_id, publication_receipt FROM {dungeoncrawler_content_storyline_authoring_drafts}')->fetchAssoc();
    $this->assertSame('published', $draft_row['status']);
    $this->assertSame(self::TEMPLATE_ID, $draft_row['published_template_id']);
    $this->assertSame($receipt, json_decode((string) $draft_row['publication_receipt'], TRUE, 512, JSON_THROW_ON_ERROR));

    // Campaign runtime: offer, activate, journal visibility, and completion.
    $db = $this->createCampaignDatabase();
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->method('release')->willReturn(TRUE);
    $validator = $this->createMock(QuestValidatorService::class);
    $validator->method('validatePrerequisites')->willReturn(['valid' => TRUE, 'errors' => [], 'missing' => []]);
    $standing = $this->createMock(QuestInstitutionDispositionMutationService::class);
    $persistence = $this->createMock(DungeonPayloadStatePersistenceService::class);

    $tracker = new class($db, $time, $logger, $validator, $persistence, $standing, $objective_types) extends QuestTrackerService {
      public function __construct($db, $time, $logger, $validator, $persistence, $standing, $ot) {
        $this->database = $db;
        $this->time = $time;
        $this->logger = $logger;
        $this->objectiveTypeService = $ot;
        $this->questValidatorService = $validator;
        $this->dungeonPayloadStatePersistence = $persistence;
        $this->questStanding = $standing;
        $this->storylineManager = NULL;
        $this->chatSessionManager = NULL;
        $this->characterStateService = NULL;
        $this->inventoryManagementService = NULL;
        $this->roomStateService = NULL;
      }
      protected function postQuestObjectiveCompletionNarratorNote(int $campaign_id, array $quest, string $objective_id, ?int $character_id, string $next_step = ''): string { return ''; }
      protected function postQuestCompletionNarratorNote(int $campaign_id, array $quest, ?int $character_id): string { return ''; }
      protected function beginQuestRewardGrant(int $campaign_id, string $quest_id, ?int $character_id): bool { return FALSE; }
      protected function partyCharacterRowIds(int $campaign_id): array { return []; }
      protected function notifyStorylineManager(int $campaign_id, string $quest_id, string $event_type, ?int $character_id, array $event_data = []): void {}
      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {}
      protected function transferTurnInCollectiblesForCompletedObjective(int $campaign_id, array $quest, array $objective_states, string $objective_id, ?int $character_id): void {}
      protected function transferQuestCompletionTurnInCollectibles(int $campaign_id, array $quest, array $objective_states, ?int $character_id): void {}
    };
    $lifecycle = new class($db, $lock, $tracker, $logger_factory) extends StorylineQuestLifecycleService {
      protected function ensureObjectiveDestinationRoomsMaterializedForQuestRow(int $campaign_id, ?array $quest_row): void {}
    };

    $quest_row = [
      'campaign_id' => 1,
      'quest_id' => self::SCOPED_QUEST_ID,
      'source_template_id' => self::TEMPLATE_ID,
      'quest_name' => $canonical_quest['name'],
      'quest_description' => $canonical_quest['description'],
      'quest_type' => $canonical_quest['quest_type'],
      'quest_data' => '{}',
      'generated_objectives' => $canonical_quest['objectives_schema'],
      'generated_rewards' => $canonical_quest['rewards_schema'],
      'template_version' => $quest_record['version'],
      'status' => 'offered',
      'location_id' => self::SCENE_ID,
      'storyline_id' => self::TEMPLATE_ID,
      'storyline_chapter_id' => self::CHAPTER_ID,
      'storyline_scene_id' => self::SCENE_ID,
      'created_at' => 12345,
    ];

    $gen_logger = $this->createMock(LoggerInterface::class);
    $gen_logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $gen_logger_factory->method('get')->willReturn($gen_logger);
    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn(['valid' => TRUE, 'errors' => []]);
    $generator = new class($db, $gen_logger_factory, $this->createMock(NumberGenerationService::class), $state_validation, $objective_types) extends QuestGeneratorService {
      public array $storyline_row = [];
      protected function loadCampaignStorylineRows(int $campaign_id): array { return $this->storyline_row ? [$this->storyline_row] : []; }
      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [[
          'storyline_id' => 'original-rocks-shaped-fixture',
          'quest_giver' => ['entity_id' => 'rock-requester', 'display_name' => 'Rock Requester'],
          'lead_location' => ['id' => 'scene-collect-rocks', 'label' => 'Opening scene'],
        ]];
      }
    };

    // Journal visibility before activation: nothing exists yet.
    $this->assertSame([], $generator->buildQuestManagementTree(1, [], [], self::SCENE_ID));

    $inserted = $lifecycle->ensureOfferedQuestFromTemplate(1, self::TEMPLATE_ID, static fn(): array => $quest_row, NULL, NULL, $quest_record['version'], self::TEMPLATE_ID);
    $this->assertTrue($inserted);
    $offered_row = $db->query('SELECT * FROM {dc_campaign_quests}')->fetchAssoc();
    $this->assertSame('offered', $offered_row['status']);
    $this->assertSame(self::SCOPED_QUEST_ID, $offered_row['quest_id']);

    $this->assertTrue($tracker->startQuest(1, self::SCOPED_QUEST_ID, 1));

    $active_quest = $db->query('SELECT * FROM {dc_campaign_quests}')->fetchAssoc();
    $this->assertSame('active', $active_quest['status']);
    $this->assertSame(self::SCOPED_QUEST_ID, $active_quest['quest_id']);
    $this->assertSame(self::TEMPLATE_ID, $active_quest['source_template_id']);
    $this->assertSame($quest_record['version'], $active_quest['template_version']);
    $this->assertSame('Collect all 7 rocks', $active_quest['quest_name']);
    $this->assertSame(self::SCENE_ID, $active_quest['location_id']);
    $this->assertSame(self::TEMPLATE_ID, $active_quest['storyline_id']);
    $this->assertSame(self::CHAPTER_ID, $active_quest['storyline_chapter_id']);
    $this->assertSame(self::SCENE_ID, $active_quest['storyline_scene_id']);

    $progress_rows = $db->query('SELECT * FROM {dc_campaign_quest_progress}')->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $progress_rows);
    $progress = $progress_rows[0];
    $this->assertSame(1, (int) $progress['campaign_id']);
    $this->assertSame(self::SCOPED_QUEST_ID, $progress['quest_id']);
    $this->assertSame(1, (int) $progress['character_id']);
    $this->assertNull($progress['party_id']);
    $this->assertSame(1, (int) $progress['current_phase']);
    $this->assertNull($progress['completed_at']);
    $this->assertNull($progress['outcome']);
    $progress_states = json_decode((string) $progress['objective_states'], TRUE, 512, JSON_THROW_ON_ERROR);
    $progress_objective = $progress_states[0]['objectives'][0];
    $this->assertSame(self::OBJECTIVE_ID, $progress_objective['objective_id']);
    $this->assertSame('collect', $progress_objective['type']);
    $this->assertSame(7, $progress_objective['target_count']);
    $this->assertSame(self::ITEM_ID, $progress_objective['item']);
    $this->assertTrue($progress_objective['revealed']);
    $this->assertFalse($progress_objective['completed']);

    $items = $db->query('SELECT * FROM {dc_campaign_item_instances} ORDER BY item_instance_id')->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(7, $items);
    $expected_seed = self::TEMPLATE_ID . '|' . self::OBJECTIVE_ID;
    $seed_hash = substr(hash('sha256', $expected_seed), 0, 16);
    $this->assertSame('16937018c7dd5e63', $seed_hash);
    foreach ($items as $index => $item) {
      $slot = $index + 1;
      $this->assertSame(sprintf('quest_item_1_%s_%02d', $seed_hash, $slot), $item['item_instance_id']);
      $this->assertSame(self::CANONICAL_COLLECTIBLE_ID, $item['item_id']);
      $this->assertSame('room', $item['location_type']);
      $this->assertSame(self::SCENE_ID, $item['location_ref']);
      $this->assertSame(1, (int) $item['quantity']);
      $this->assertSame('12345', (string) $item['created']);
      $this->assertSame('12345', (string) $item['updated']);
      $state = json_decode((string) $item['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(self::CANONICAL_COLLECTIBLE_ID, $state['id']);
      $this->assertSame(self::ITEM_ID, $state['content_id']);
      $this->assertSame(self::COLLECTIBLE_LABEL, $state['name']);
      $this->assertSame('quest_collectible_item', $state['type']);
      $this->assertSame('Collectible for Collect all 7 rocks.', $state['description']);
      $this->assertSame(self::TEMPLATE_ID, $state['quest_association']);
      $this->assertSame(self::OBJECTIVE_ID, $state['objective_id']);
      $this->assertSame(self::COLLECTIBLE_KEY, $state['collectible_identity']);
      $this->assertSame(self::COLLECTIBLE_KEY, $state['identity']);
      $this->assertSame(['collectible', 'quest_item'], $state['tags']);
      $this->assertSame([
        'source' => 'quest_start',
        'quest_id' => self::SCOPED_QUEST_ID,
        'quest_source' => self::TEMPLATE_ID,
        'objective_id' => self::OBJECTIVE_ID,
        'room_id' => self::SCENE_ID,
        'identity' => self::COLLECTIBLE_KEY,
        'shared' => FALSE,
      ], $state['_spawn']);
    }

    $registry_rows = $db->query('SELECT * FROM {dc_campaign_content_registry}')->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $registry_rows);
    $registry = $registry_rows[0];
    $this->assertSame('item', $registry['content_type']);
    $this->assertSame(self::CANONICAL_COLLECTIBLE_ID, $registry['content_id']);
    $this->assertSame(self::COLLECTIBLE_LABEL, $registry['name']);
    $this->assertSame(['collectible', 'quest_item'], json_decode((string) $registry['tags'], TRUE, 512, JSON_THROW_ON_ERROR));
    $schema = json_decode((string) $registry['schema_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('quest_collectible_item', $schema['item_type']);
    $this->assertSame(self::CANONICAL_COLLECTIBLE_ID, $schema['item_id']);
    $this->assertSame(self::TEMPLATE_ID, $schema['quest_association']);

    // Journal visibility after activation, derived from the published template.
    $storyline_chapters = [];
    $unlocked_chapters = [];
    $unlocked_scenes = [];
    foreach ($template_data['chapters'] as $chapter) {
      $unlocked_chapters[] = $chapter['chapter_id'];
      $scenes = [];
      foreach ($chapter['scenes'] as $scene) {
        $unlocked_scenes[] = $scene['scene_id'];
        $scenes[] = [
          'scene_id' => $scene['scene_id'],
          'name' => $scene['name'],
          'summary' => '',
          'gates' => $scene['gates'],
        ];
      }
      $storyline_chapters[] = [
        'chapter_id' => $chapter['chapter_id'],
        'name' => $chapter['name'],
        'summary' => '',
        'scenes' => $scenes,
      ];
    }
    $generator->storyline_row = [
      'storyline_id' => self::TEMPLATE_ID,
      'template_id' => self::TEMPLATE_ID,
      'name' => $template_data['name'],
      'status' => 'active',
      'priority' => 100,
      'current_chapter_id' => self::CHAPTER_ID,
      'current_scene_id' => self::SCENE_ID,
      'storyline_data' => [
        'storyline_type' => 'questline',
        'metadata' => ['goal' => $builder_objective['description']],
        'unlocked_chapter_ids' => $unlocked_chapters,
        'unlocked_scene_ids' => $unlocked_scenes,
        'chapters' => $storyline_chapters,
      ],
    ];
    $journal_entry = static fn(array $row, string $objective_states_json): array => [
      'quest_id' => $row['quest_id'],
      'quest_key' => $row['quest_id'],
      'source_template_id' => $row['source_template_id'],
      'quest_name' => $row['quest_name'],
      'title' => $row['quest_name'],
      'status' => $row['status'],
      'current_phase' => 1,
      'generated_objectives' => json_decode((string) $row['generated_objectives'], TRUE, 512, JSON_THROW_ON_ERROR),
      'objective_states' => json_decode($objective_states_json, TRUE, 512, JSON_THROW_ON_ERROR),
      'generated_rewards' => json_decode((string) $row['generated_rewards'], TRUE, 512, JSON_THROW_ON_ERROR),
      'quest_data' => json_decode((string) $row['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR),
      'location_id' => $row['location_id'],
      'storyline' => [
        'storyline_id' => $row['storyline_id'],
        'chapter_id' => $row['storyline_chapter_id'],
        'scene_id' => $row['storyline_scene_id'],
      ],
    ];

    $tree = $generator->buildQuestManagementTree(1, [$journal_entry($active_quest, (string) $progress['objective_states'])], [], self::SCENE_ID);
    $this->assertCount(1, $tree);
    $this->assertSame('rock-requester', $tree[0]['npc_id']);
    $this->assertSame('Rock Requester', $tree[0]['npc_name']);
    $this->assertSame('quest_giver', $tree[0]['role']);
    $this->assertSame(self::SCENE_ID, $tree[0]['location']['id']);
    $this->assertSame('Opening scene', $tree[0]['location']['label']);
    $this->assertCount(1, $tree[0]['storylines']);
    $storyline = $tree[0]['storylines'][0];
    $this->assertSame(self::TEMPLATE_ID, $storyline['storyline_id']);
    $this->assertSame('The Seven Stones', $storyline['name']);
    $this->assertSame('active', $storyline['status']);
    $this->assertSame(['Chapter 1'], array_column($storyline['chapters'], 'name'));
    $this->assertSame(['Opening scene'], array_column($storyline['chapters'][0]['scenes'], 'name'));
    $this->assertSame([['trigger_type' => 'storyline_entry', 'progression_gate' => 'Begin the storyline']], array_map(
      static fn(array $gate): array => ['trigger_type' => $gate['trigger_type'], 'progression_gate' => $gate['progression_gate']],
      $storyline['chapters'][0]['scenes'][0]['gates']
    ));
    $journal_quest = $storyline['quests'][0];
    $this->assertSame(self::SCOPED_QUEST_ID, $journal_quest['quest_id']);
    $this->assertSame('Collect all 7 rocks', $journal_quest['quest_name']);
    $this->assertSame('active', $journal_quest['status']);
    $this->assertSame(self::SCENE_ID, $journal_quest['location_id']);
    $this->assertSame('Opening scene', $journal_quest['location']['label']);
    $journal_objective = $journal_quest['objectives'][0];
    $this->assertSame(self::OBJECTIVE_ID, $journal_objective['objective_id']);
    $this->assertSame('collect', $journal_objective['type']);
    $this->assertSame('Collect all 7 rocks', $journal_objective['description']);
    $this->assertSame(self::ITEM_ID, $journal_objective['item']);
    $this->assertSame(7, $journal_objective['target_count']);
    $this->assertTrue($journal_objective['revealed']);
    $this->assertFalse($journal_objective['completed']);
    $this->assertSame('Hand the seven rocks to the requester.', $journal_objective['next_step']);

    // Player collects all seven rocks.
    $progress_result = $tracker->updateObjectiveProgress(1, self::SCOPED_QUEST_ID, self::OBJECTIVE_ID, 7, 1);
    $this->assertTrue($progress_result['success']);
    $this->assertTrue($progress_result['objective_completed']);
    $this->assertTrue($progress_result['phase_completed']);
    $this->assertTrue($progress_result['quest_completed']);
    $this->assertSame('completed', $progress_result['quest_status']);
    $this->assertSame([], $progress_result['narrator_notes']);
    $completed_objective = $progress_result['objective_states'][0]['objectives'][0];
    $this->assertTrue($completed_objective['completed']);
    $this->assertSame(7, $completed_objective['current']);
    $this->assertSame(self::ITEM_ID, $completed_objective['item']);

    $completed_quest = $db->query('SELECT * FROM {dc_campaign_quests}')->fetchAssoc();
    $this->assertSame('completed', $completed_quest['status']);
    $this->assertSame(self::SCOPED_QUEST_ID, $completed_quest['quest_id']);
    $completed_progress = $db->query('SELECT * FROM {dc_campaign_quest_progress}')->fetchAssoc();
    $this->assertSame('12345', (string) $completed_progress['completed_at']);
    $this->assertSame('success', $completed_progress['outcome']);
    $completed_states = json_decode((string) $completed_progress['objective_states'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($completed_states[0]['objectives'][0]['completed']);
    $this->assertSame(7, $completed_states[0]['objectives'][0]['current']);

    $completed_tree = $generator->buildQuestManagementTree(1, [$journal_entry($completed_quest, (string) $completed_progress['objective_states'])], [], self::SCENE_ID);
    $this->assertSame('completed', $completed_tree[0]['storylines'][0]['quests'][0]['status']);
    $this->assertTrue($completed_tree[0]['storylines'][0]['quests'][0]['objectives'][0]['completed']);
  }

}
