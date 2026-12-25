<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Core\Database\Query\ConditionInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\CampaignClockService;
use Drupal\dungeoncrawler_content\Service\CampaignNameGeneratorService;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\ModuleConversion\ModuleConversionReleaseService;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\QuestDestinationValidatorService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\RoomViewImageService;
use Drupal\dungeoncrawler_content\Service\ChatSessionManager;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\dungeoncrawler_content\Service\StorylineInstitutionRealizationService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests starter tavern seed alignment for campaign initialization.
 *
 * @group dungeoncrawler_content
 * @group campaign_init
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CampaignInitializationService
 */
class CampaignInitializationServiceTest extends UnitTestCase {

  public function testStartingStorylineMaterializesRelationshipsAndInstitutions(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $realization = $this->createMock(StorylineRealizationService::class);
    $realization->method('describeStorylineAssets')->willReturn(['items' => []]);
    $relationships = $this->createMock(\Drupal\dungeoncrawler_content\Service\RelationshipManagerService::class);
    $relationships->expects($this->once())->method('seedLibraryRelationships')->with(9);
    $relationships->expects($this->once())->method('seedStorylineContacts')
      ->with(9, $this->isType('array'), ['storyline_attachment' => TRUE]);
    $institutions = $this->createMock(StorylineInstitutionRealizationService::class);
    $institutions->expects($this->once())->method('realizeStorylineInstitutions')
      ->with(9, $this->isType('array'));
    foreach ([
      'database' => $database,
      'storylineRealization' => $realization,
      'relationshipManager' => $relationships,
      'storylineInstitutionRealization' => $institutions,
    ] as $property => $value) {
      (new \ReflectionProperty(CampaignInitializationService::class, $property))->setValue($service, $value);
    }
    (new \ReflectionMethod(CampaignInitializationService::class, 'realizeStartingStorylineObjects'))
      ->invoke($service, 9, ['storyline_id' => 'story', 'storyline_data' => []]);
  }

  public function testStarterNpcHydrationPreservesFrozenEmptyQuestDefaults(): void {
    [$service, $database] = $this->starterQuestFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'hydrateStarterNpcSeedFromCanonicalRegistry');
    $npc = [
      'content_id' => 'tavern_keeper',
      'name' => 'Keeper',
      'quests' => [],
      'actor_quest_defaults_snapshot' => [
        'schema_version' => 'actor-quest-defaults-v1',
        'actor_id' => 'tavern_keeper',
        'quests' => [],
      ],
    ];
    $this->assertSame([], $method->invoke($service, $npc, 'tavern_keeper')['quests']);
    unset($npc['actor_quest_defaults_snapshot']);
    $this->assertSame(CanonicalRoomProjectionService::describeActorQuestDefaults('tavern_keeper'), $method->invoke($service, $npc, 'tavern_keeper')['quests']);
  }

  public function testStarterNpcHydrationRejectsAlteredFrozenQuestDefaults(): void {
    [$service, $database] = $this->starterQuestFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $npc = [
      'content_id' => 'tavern_keeper',
      'name' => 'Keeper',
      'quests' => [['quest_id' => 'changed']],
      'actor_quest_defaults_snapshot' => [
        'schema_version' => 'actor-quest-defaults-v1',
        'actor_id' => 'tavern_keeper',
        'quests' => [],
      ],
    ];
    $this->expectExceptionMessage('room_actor_quest_defaults_projection_mismatch:tavern_keeper');
    (new \ReflectionMethod(CampaignInitializationService::class, 'hydrateStarterNpcSeedFromCanonicalRegistry'))
      ->invoke($service, $npc, 'tavern_keeper');
  }

  public function testStarterNpcHydrationPreservesAliasedActorDefaults(): void {
    [$service, $database] = $this->starterQuestFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, schema_data TEXT)');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'npc', 'content_id' => 'tavern_keeper', 'name' => 'Keeper', 'schema_data' => '{}',
    ])->execute();
    $snapshot = CanonicalRoomProjectionService::snapshotActorQuestDefaults('npc_tavern_keeper');
    $this->assertSame([], $snapshot['quests']);
    $payload = ['name' => 'Keeper'];
    $placement = [
      'instance_id' => 'keeper',
      'definition_ref' => ['family' => 'actor', 'definition_id' => 'npc_tavern_keeper', 'version' => '1.0.0'],
      'definition_snapshot' => [
        'schema_version' => 'placeable-object-snapshot-v1',
        'family' => 'actor', 'definition_id' => 'npc_tavern_keeper', 'definition_version' => '1.0.0',
        'payload' => $payload,
        'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        'placeable' => ['schema_version' => 'placeable-object-v1', 'family' => 'actor', 'definition_id' => 'npc_tavern_keeper', 'definition_version' => '1.0.0'],
      ],
      'actor_quest_defaults_snapshot' => $snapshot,
    ];
    $projection = new CanonicalRoomProjectionService();
    $contents = (new \ReflectionMethod($projection, 'buildCampaignRoomContents'))->invoke(
      $projection,
      ['placements' => [$placement]],
      ['placement_id' => 'placement', 'room_id' => 'room'],
      ['version_id' => 'version', 'version' => '1.0.0'],
      'published_room',
    );
    $hydrated = (new \ReflectionMethod(CampaignInitializationService::class, 'hydrateStarterNpcSeedFromCanonicalRegistry'))
      ->invoke($service, $contents['npcs'][0], 'tavern_keeper');
    $this->assertSame(CanonicalRoomProjectionService::describeActorQuestDefaults('tavern_keeper'), $hydrated['quests']);
  }

  public function testCampaignInitializationDoesNotOverwriteExistingCanonicalQuest(): void {
    [$service, $database] = $this->starterQuestFixture();
    $database->insert('dc_canonical_quests')->fields([
      'template_id' => 'gather_wine', 'version' => '1.0.0', 'name' => 'Authored version',
      'storyline_template_id' => 'owner',
    ])->execute();
    (new \ReflectionMethod(CampaignInitializationService::class, 'ensureQuestTemplatesLoaded'))
      ->invoke($service, ['gather_wine']);
    $row = $database->query("SELECT * FROM {dc_canonical_quests} WHERE template_id = 'gather_wine'")->fetchAssoc();
    $this->assertSame('Authored version', $row['name']);
    $this->assertSame('owner', $row['storyline_template_id']);
  }

  public function testMissingStarterQuestUsesCanonicalCreateOnlyWriter(): void {
    [$service, $database] = $this->starterQuestFixture();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'ensureCanonicalQuestTemplateExists');
    $method->invoke($service, 'gather_wine');
    $row = $database->query("SELECT * FROM {dc_canonical_quests} WHERE template_id = 'gather_wine'")->fetchAssoc();
    $this->assertSame('Collect {item_name} from the Tavern', $row['name']);
    $this->assertNull($row['storyline_template_id']);
    $database->update('dc_canonical_quests')->fields(['name' => 'Preserved'])->condition('template_id', 'gather_wine')->execute();
    $method->invoke($service, 'gather_wine');
    $this->assertSame('Preserved', $database->query("SELECT name FROM {dc_canonical_quests} WHERE template_id = 'gather_wine'")->fetchField());
  }

  public function testStartingStorylineRealizesActorsWithCampaignOwnerPrincipal(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY, uid INTEGER)');
    $database->insert('dc_campaigns')->fields(['id' => 9, 'uid' => 7])->execute();

    $owner = $this->createMock(AccountInterface::class);
    $owner->method('id')->willReturn(7);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(7)->willReturn($owner);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('user')->willReturn($storage);
    $container = new \Drupal\Core\DependencyInjection\ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $entity_type_repository = $this->createMock(\Drupal\Core\Entity\EntityTypeRepositoryInterface::class);
    $entity_type_repository->method('getEntityTypeFromClass')->willReturn('user');
    $container->set('entity_type.repository', $entity_type_repository);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);

    try {
      $storyline = ['storyline_id' => 'story', 'metadata' => []];
      $manager = $this->createMock(StorylineManagerService::class);
      $manager->method('getLatestPublishedTemplate')->with('storyline')->willReturn(['template_data' => ['metadata' => []]]);
      $manager->method('isTemplateArchived')->willReturn(FALSE);
      $manager->method('instantiateStorylineTemplate')->willReturn($storyline);
      $manager->expects($this->once())->method('realizeCampaignStorylineActors')
        ->with(9, $storyline, ['district' => 'runtime'], $owner)
        ->willReturn($storyline);
      $manager->method('recordCampaignAttachment')->willReturn($storyline);
      $manager->method('activateCampaignStoryline')->willReturn($storyline);
      $realization = $this->createMock(StorylineRealizationService::class);
      $realization->method('describeStorylineAssets')->willReturn([]);

      $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
      foreach (['database' => $database, 'storylineManager' => $manager, 'storylineRealization' => $realization, 'relationshipManager' => NULL, 'storylineInstitutionRealization' => NULL] as $name => $value) {
        $property = new \ReflectionProperty(CampaignInitializationService::class, $name);
        $property->setValue($service, $value);
      }
      $method = new \ReflectionMethod(CampaignInitializationService::class, 'activateStartingStoryline');
      $method->invoke($service, 9, 'storyline', 'source', 'runtime', ['district' => 'runtime'], ['tactical_hex_id' => '8e2a134892cba6f']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  private function starterQuestFixture(): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_canonical_quests} (id INTEGER PRIMARY KEY AUTOINCREMENT, template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, level_min INTEGER, level_max INTEGER, tags TEXT, prerequisites TEXT, estimated_duration_minutes INTEGER, storyline_template_id TEXT, entry_point_actor_id TEXT, entry_point_location_id TEXT, contract_hash TEXT, objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, gm_notes TEXT, created_at INTEGER, updated_at INTEGER, UNIQUE(template_id, version))');
    $database->query('CREATE TABLE {dc_canonical_quest_owners} (template_id TEXT PRIMARY KEY, lock_marker INTEGER NOT NULL DEFAULT 0, initialized INTEGER NOT NULL DEFAULT 0, storyline_template_id TEXT)');
    $database->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $module_list = $this->createMock(ModuleExtensionList::class);
    $module_list->method('getPath')->willReturn(dirname(__DIR__, 4));
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    foreach ([
      'database' => $database,
      'moduleList' => $module_list,
      'canonicalQuestTemplateService' => new CanonicalQuestTemplateService($database),
      'logger' => $this->createMock(LoggerChannelInterface::class),
    ] as $name => $value) {
      (new \ReflectionProperty(CampaignInitializationService::class, $name))->setValue($service, $value);
    }
    return [$service, $database];
  }

  /**
   * @covers ::loadStarterRoomSeed
   */
  public function testLoadStarterRoomSeedUsesCanonicalGildedTankardMetadata(): void {
    $select = $this->createMock(SelectInterface::class);
    $condition_group = $this->createMock(ConditionInterface::class);
    $result = new class() {
      public function fetchAssoc(): array {
        return [
          'room_id' => 'tavern_entrance',
          'source_room_id' => 'tavern_entrance',
          'name' => 'The Gilded Tankard',
          'description' => 'Eldric keeps watch while Marta the Scholar studies nearby.',
          'environment_tags' => json_encode(['indoor', 'tavern']),
          'layout_data' => json_encode(['shape' => 'seed']),
          'contents_data' => json_encode([
            'items' => [
              ['item_id' => 'wine-1'],
            ],
            'npcs' => [],
          ]),
        ];
      }
    };

    $condition_group->method('condition')->willReturnSelf();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('orderBy')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('orConditionGroup')->willReturn($condition_group);
    $select->method('execute')->willReturn($result);

    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);

    $module_list = $this->createMock(ModuleExtensionList::class);
    $module_list->method('getPath')->with('dungeoncrawler_content')
      ->willReturn('/path/that/does/not/exist');

    $service = new CampaignInitializationService(
      $database,
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      $this->buildLoggerFactory(),
      $module_list,
      $this->createMock(QuestGeneratorService::class),
      $this->createMock(CampaignNameGeneratorService::class),
      $this->createMock(CampaignClockService::class),
      $this->createMock(StorylineQuestLifecycleService::class),
      $this->createMock(ChatSessionManager::class),
      $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(RoomViewImageService::class),
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      $this->createMock(ConfigFactoryInterface::class),
    );

    $method = new \ReflectionMethod(CampaignInitializationService::class, 'loadStarterRoomSeed');
    $method->setAccessible(TRUE);
    $room = $method->invoke($service, [
      'source_room_id' => 'tavern_entrance',
      'runtime_room_id' => 'tavern_entrance',
      'room_tags_default' => ['indoor', 'tavern'],
      'theme' => 'classic_dungeon',
    ]);

    $this->assertIsArray($room);
    $this->assertSame('tavern_entrance', $room['room_id']);
    $this->assertSame('tavern_entrance', $room['runtime_room_id']);
    $this->assertSame('The Gilded Tankard', $room['name']);
    $this->assertStringContainsString('Eldric', $room['description']);
    $this->assertStringContainsString('Marta the Scholar', $room['description']);
    $this->assertIsArray($room['contents_data'] ?? NULL);
    $this->assertNotEmpty($room['contents_data']['items'] ?? []);
  }

  /**
   * @covers ::buildStarterRoomIntroMessage
   */
  public function testBuildStarterRoomIntroMessageUsesRoomDescriptionWhenProvided(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'buildStarterRoomIntroMessage');
    $method->setAccessible(TRUE);

    $message = $method->invoke(
      $service,
      'The Gilded Tankard',
      'Warm light and low voices fill the tavern.'
    );

    $this->assertStringStartsWith('The Gilded Tankard', $message);
    $this->assertStringContainsString('Warm light and low voices fill the tavern.', $message);
  }

  /**
   * @covers ::buildStarterRoomIntroMessage
   */
  public function testBuildStarterRoomIntroMessageFallsBackToRoomArrivalTextWhenDescriptionMissing(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'buildStarterRoomIntroMessage');
    $method->setAccessible(TRUE);

    $message = $method->invoke($service, 'The Gilded Tankard', '');

    $this->assertStringContainsString('You arrive at The Gilded Tankard. The adventure begins...', $message);
  }

  /**
   * @dataProvider invalidCampaignSourceProvider
   * @covers ::normalizeCampaignSource
   */
  public function testNormalizeCampaignSourceHardFailsInvalidContracts(?array $source): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'normalizeCampaignSource');
    $method->setAccessible(TRUE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('campaign_source_invalid');
    $method->invoke($service, $source, 'classic_dungeon');
  }

  /**
   * Invalid source fixtures.
   */
  public static function invalidCampaignSourceProvider(): array {
    return [
      'unknown kind' => [['kind' => 'legacy']],
      'missing dungeon id' => [['kind' => 'published_dungeon', 'version_id' => '11111111-1111-4111-8111-111111111111']],
      'missing module release id' => [['kind' => 'module_release']],
      'blank theme' => [['kind' => 'theme', 'theme' => '']],
    ];
  }

  public function testPublishedDungeonWithoutVersionResolvesCurrentPublishedContract(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'normalizeCampaignSource');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'kind' => 'published_dungeon',
      'dungeon_id' => 'd2_fixture',
    ], 'classic_dungeon');

    $this->assertSame('published_dungeon', $normalized['kind']);
    $this->assertSame('d2_fixture', $normalized['dungeon_id']);
    $this->assertArrayNotHasKey('version_id', $normalized);
  }

  public function testClassicStarterUsesCurrentPublishedDistrict(): void {
    [$service, $database] = $this->starterQuestFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, published_version_id TEXT)');
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'tpl_dungeon_absalom_city',
      'published_version_id' => 'published-version',
    ])->execute();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'normalizeCampaignSource');
    $expected = [
      'kind' => 'published_dungeon',
      'dungeon_id' => 'tpl_dungeon_absalom_city',
      'version_id' => 'published-version',
    ];
    $this->assertSame($expected, $method->invoke($service, NULL, 'classic_dungeon'));
    $this->assertSame($expected, $method->invoke($service, ['kind' => 'theme', 'theme' => 'classic_dungeon'], 'classic_dungeon'));
  }

  public function testClassicStarterRequiresPublishedDistrict(): void {
    [$service, $database] = $this->starterQuestFixture();
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, published_version_id TEXT)');
    $this->expectExceptionMessage('starter district tpl_dungeon_absalom_city has no published version');
    (new \ReflectionMethod(CampaignInitializationService::class, 'normalizeCampaignSource'))
      ->invoke($service, NULL, 'classic_dungeon');
  }

  /**
   * @covers ::normalizeCampaignSource
   */
  public function testNormalizeCampaignSourceResolvesModuleReleaseToPinnedPublishedDungeonSource(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $release_service = $this->createMock(ModuleConversionReleaseService::class);
    $release_service->expects($this->once())
      ->method('resolveCampaignSource')
      ->with('11111111-1111-4111-8111-111111111111')
      ->willReturn([
        'release_id' => '11111111-1111-4111-8111-111111111111',
        'module_id' => 'fixture-module',
        'module_title' => 'Fixture Module',
        'module_version' => '1.0.0',
        'archive_sha256' => str_repeat('a', 64),
        'dungeon_id' => 'fixture_dungeon',
        'version_id' => '22222222-2222-4222-8222-222222222222',
      ]);
    $property = new \ReflectionProperty(CampaignInitializationService::class, 'moduleConversionReleaseService');
    $property->setAccessible(TRUE);
    $property->setValue($service, $release_service);
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'normalizeCampaignSource');
    $method->setAccessible(TRUE);

    $normalized = $method->invoke($service, [
      'kind' => 'module_release',
      'release_id' => '11111111-1111-4111-8111-111111111111',
    ], 'classic_dungeon');

    $this->assertSame('published_dungeon', $normalized['kind']);
    $this->assertSame('fixture_dungeon', $normalized['dungeon_id']);
    $this->assertSame('22222222-2222-4222-8222-222222222222', $normalized['version_id']);
    $this->assertSame('11111111-1111-4111-8111-111111111111', $normalized['module_release_id']);
    $this->assertSame('fixture-module', $normalized['module_id']);
    $this->assertSame('1.0.0', $normalized['module_version']);
    $this->assertSame(str_repeat('a', 64), $normalized['module_archive_sha256']);
  }

  /**
   * @covers ::resolvePublishedModuleQuest
   */
  public function testPublishedModuleQuestRequiresVerifiedReleaseAndExplicitReference(): void {
    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('select');
    $service = $this->questResolutionService($database);
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'resolvePublishedModuleQuest');
    $method->setAccessible(TRUE);
    $published = $this->moduleQuestFixture();

    $published['source'] = ['dungeon_id' => 'dungeon', 'version_id' => 'version'];
    $this->assertNull($method->invoke($service, $published));

    $published = $this->moduleQuestFixture();
    unset($published['aggregate']['metadata']['module_conversion']['quest_template_id']);
    $this->assertNull($method->invoke($service, $published));
  }

  /**
   * @covers ::resolvePublishedModuleQuest
   * @covers ::collectPublishedModuleQuestObjectives
   */
  public function testPublishedModuleQuestValidatesCanonicalSceneBinding(): void {
    $service = $this->questResolutionService($this->canonicalQuestDatabase([
      'template_id' => 'island-authored',
      'version' => '1.0.0',
      'objectives_schema' => json_encode([
        ['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          self::actionableObjective('find_clue', 'placement-b'),
        ]],
      ]),
    ]));
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'resolvePublishedModuleQuest');
    $method->setAccessible(TRUE);
    $this->assertSame(['template_id' => 'island-authored'], $method->invoke($service, $this->moduleQuestFixture()));
  }

  /**
   * @covers ::resolvePublishedModuleQuest
   * @covers ::collectPublishedModuleQuestObjectives
   */
  public function testNestedActionableObjectivesCoverEveryPinnedScene(): void {
    $service = $this->questResolutionService($this->canonicalQuestDatabase([
      'template_id' => 'island-authored',
      'version' => '1.0.0',
      'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [[
        'objective_id' => 'explore_both',
        'type' => 'composite',
        'description' => 'Explore both scenes.',
        'next_step' => 'Complete both explorations.',
        'completion_criteria' => ['kind' => 'all_children', 'metric' => 'children_completed', 'description' => 'Complete both scenes.'],
        'children' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          self::actionableObjective('find_clue', 'placement-b'),
        ],
      ]]]]),
    ]));
    $this->assertSame(
      ['template_id' => 'island-authored'],
      (new \ReflectionMethod(CampaignInitializationService::class, 'resolvePublishedModuleQuest'))
        ->invoke($service, $this->moduleQuestFixture())
    );
  }

  /**
   * @dataProvider invalidModuleQuestProvider
   * @covers ::resolvePublishedModuleQuest
   * @covers ::collectPublishedModuleQuestObjectives
   */
  public function testPublishedModuleQuestRejectsInvalidBinding(array $changes, ?array $template): void {
    $service = $this->questResolutionService($this->canonicalQuestDatabase($template));
    $published = $this->moduleQuestFixture();
    foreach ($changes as $key => $value) {
      $published['aggregate']['metadata']['module_conversion'][$key] = $value;
    }
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'resolvePublishedModuleQuest');
    $method->setAccessible(TRUE);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('campaign_source_module_quest_invalid');
    $method->invoke($service, $published);
  }

  public static function invalidModuleQuestProvider(): array {
    $matching = [
      'template_id' => 'island-authored',
      'version' => '1.0.0',
      'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
        self::actionableObjective('enter_lair', 'placement-a'),
        self::actionableObjective('find_clue', 'placement-b'),
      ]]]),
    ];
    $valid = [
      'template_id' => 'island-authored',
      'version' => '1.0.0',
      'objectives_schema' => '{"phases":"malformed"}',
    ];
    return [
      'empty reference' => [['quest_template_id' => ''], NULL],
      'missing canonical row' => [[], NULL],
      'ambiguous template versions' => [[], [$matching, $matching]],
      'invalid canonical schema' => [[], $valid],
      'second destination not pinned' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => '[{"phase":1,"objectives":[{"objective_id":"enter_lair","destination_id":"placement-a"},{"objective_id":"find_clue","location_id":"source-room-id"}]}]',
      ]],
      'human scene alias masks pinned id' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          [...self::actionableObjective('find_clue', 'placement-b'), 'location' => 'scene-alias'],
        ]]]),
      ]],
      'different pinned location and location id' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          [...self::actionableObjective('find_clue', 'placement-b'), 'location' => 'placement-a'],
        ]]]),
      ]],
      'explore missing required location' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          array_diff_key(self::actionableObjective('find_clue', 'placement-b'), ['location' => TRUE]),
        ]]]),
      ]],
      'location without location id' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          [...array_diff_key(self::actionableObjective('find_clue', 'placement-b'), ['location_id' => TRUE]), 'type' => 'interact', 'destination_id' => 'placement-b'],
        ]]]),
      ]],
      'objective without scene destination' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => '[{"phase":1,"objectives":[{"objective_id":"enter_lair"}]}]',
      ]],
      'unexpected scene override' => [['scene_objectives' => []], NULL],
      'unplaced destination' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => '[{"phase":1,"objectives":[{"objective_id":"enter_lair","destination_id":"elsewhere"}]}]',
      ]],
      'duplicate objective' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => '[{"phase":1,"objectives":[{"objective_id":"enter_lair","destination_id":"placement-a"},{"objective_id":"enter_lair","location_id":"placement-b"}]}]',
      ]],
      'uncovered pinned scene' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
        ]]]),
      ]],
      'nonactionable scene destination' => [[], [
        'template_id' => 'island-authored',
        'version' => '1.0.0',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
          self::actionableObjective('enter_lair', 'placement-a'),
          [
            'objective_id' => 'narrative_only',
            'type' => 'group',
            'location_id' => 'placement-b',
            'description' => 'Review lair narrative.',
            'next_step' => 'Complete nested objective.',
            'completion_criteria' => ['kind' => 'all_children', 'metric' => 'children_completed', 'description' => 'Complete nested objective.'],
            'children' => [self::actionableObjective('nested_lair', 'placement-a')],
          ],
        ]]]),
      ]],
    ];
  }

  /**
   * @covers ::resolvePublishedModuleQuest
   */
  public function testPublishedModuleQuestRejectsQuarantinedCanonicalTemplate(): void {
    $template = [
      'template_id' => 'island-authored',
      'version' => '1.0.0',
      'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [
        self::actionableObjective('enter_lair', 'placement-a'),
        self::actionableObjective('find_clue', 'placement-b'),
      ]]]),
    ];
    $service = $this->questResolutionService($this->canonicalQuestDatabase($template));
    $authority = $this->createMock(CanonicalQuestTemplateService::class);
    $authority->expects($this->once())->method('requireCanonicalQuestTemplateRef')
      ->with('island-authored', '1.0.0')
      ->willThrowException(new \OutOfBoundsException('quest_template_quarantined:island-authored'));
    (new \ReflectionProperty(CampaignInitializationService::class, 'canonicalQuestTemplateService'))->setValue($service, $authority);
    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('quest_template_quarantined:island-authored');
    (new \ReflectionMethod(CampaignInitializationService::class, 'resolvePublishedModuleQuest'))
      ->invoke($service, $this->moduleQuestFixture());
  }

  private static function actionableObjective(string $id, string $location): array {
    return [
      'objective_id' => $id,
      'type' => 'explore',
      'description' => 'Explore ' . $location,
      'location_id' => $location,
      'location' => $location,
      'next_step' => 'Explore ' . $location,
      'completion_criteria' => ['kind' => 'flag', 'metric' => 'discovered', 'description' => 'Discover the scene.'],
    ];
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\QuestDestinationValidatorService::validateQuestDestination
   */
  public function testPinnedPlacementUuidIsAcceptedAsRuntimeQuestLocation(): void {
    $placement_id = '22222222-2222-4222-8222-222222222222';
    $validator = new QuestDestinationValidatorService();
    $validator->validateQuestDestination(
      ['location_id' => $placement_id],
      ['rooms' => [['room_id' => $placement_id, 'name' => 'Published scene']]]
    );
    $this->addToAssertionCount(1);
  }

  /**
   * @covers ::seedPublishedModuleQuest
   */
  public function testPublishedModuleQuestUsesGeneratorAndLifecycleWithoutCustomInsert(): void {
    $service = $this->questResolutionService($this->createMock(Connection::class));
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->expects($this->once())->method('generateQuestFromTemplate')
      ->with('island-authored', 42, [
        'party_level' => 1,
        'difficulty' => 'severe',
        'location' => 'placement-a',
        'dungeon_id' => 'runtime-dungeon',
        'initial_status' => 'offered',
      ])
      ->willReturn(['quest_id' => 'quest-42', 'source_template_id' => 'island-authored']);
    $lifecycle = $this->createMock(StorylineQuestLifecycleService::class);
    $lifecycle->expects($this->once())->method('ensureOfferedQuestFromTemplate')
      ->with(42, 'island-authored', $this->callback(static function (callable $factory): bool {
        return $factory() === ['quest_id' => 'quest-42', 'source_template_id' => 'island-authored'];
      }))
      ->willReturn(TRUE);
    (new \ReflectionProperty(CampaignInitializationService::class, 'questGenerator'))->setValue($service, $generator);
    (new \ReflectionProperty(CampaignInitializationService::class, 'storylineQuestLifecycleService'))->setValue($service, $lifecycle);
    (new \ReflectionMethod(CampaignInitializationService::class, 'seedPublishedModuleQuest'))
      ->invoke($service, 42, 'island-authored', 'hard', 'placement-a', 'runtime-dungeon');
  }

  /**
   * @covers ::seedPublishedModuleQuest
   */
  public function testPublishedModuleQuestDoesNotSuppressGenerationFailure(): void {
    $service = $this->questResolutionService($this->createMock(Connection::class));
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->method('generateQuestFromTemplate')
      ->willThrowException(new \RuntimeException('canonical destination not materialized'));
    $lifecycle = $this->createMock(StorylineQuestLifecycleService::class);
    $lifecycle->method('ensureOfferedQuestFromTemplate')
      ->willReturnCallback(static function (int $campaign_id, string $template_id, callable $factory): bool {
        $factory();
        return TRUE;
      });
    (new \ReflectionProperty(CampaignInitializationService::class, 'questGenerator'))->setValue($service, $generator);
    (new \ReflectionProperty(CampaignInitializationService::class, 'storylineQuestLifecycleService'))->setValue($service, $lifecycle);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('canonical destination not materialized');
    (new \ReflectionMethod(CampaignInitializationService::class, 'seedPublishedModuleQuest'))
      ->invoke($service, 42, 'island-authored', 'normal', 'placement-a', 'runtime-dungeon');
  }

  private function questResolutionService(Connection $database): CampaignInitializationService {
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(CampaignInitializationService::class, 'database'))->setValue($service, $database);
    $authority = $this->createMock(CanonicalQuestTemplateService::class);
    $authority->method('requireCanonicalQuestTemplateRef')
      ->willReturnCallback(static fn(string $id, ?string $version): array => [
        'template_id' => $id,
        'version' => $version,
        'name' => 'Authored scene quest',
        'quest_type' => 'module_story',
        'source_table' => 'dc_canonical_quests',
      ]);
    (new \ReflectionProperty(CampaignInitializationService::class, 'canonicalQuestTemplateService'))->setValue($service, $authority);
    return $service;
  }

  private function canonicalQuestDatabase(?array $template): Connection {
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->with(0, 2)->willReturnSelf();
    $select->method('execute')->willReturn(new class($template) {
      public function __construct(private ?array $template) {}
      public function fetchAll(int $fetch_style): array {
        return $this->template === NULL ? [] : (array_is_list($this->template) ? $this->template : [$this->template]);
      }
    });
    $database = $this->createMock(Connection::class);
    $database->method('select')->with('dc_canonical_quests', 'q')->willReturn($select);
    return $database;
  }

  private function moduleQuestFixture(): array {
    return [
      'source' => ['module_release_id' => 'verified-release', 'dungeon_id' => 'dungeon', 'version_id' => 'version'],
      'aggregate' => [
        'room_placements' => [
          ['placement_id' => 'placement-a'],
          ['placement_id' => 'placement-b'],
        ],
        'metadata' => ['module_conversion' => [
          'execution_mode' => 'original_scene_generation',
          'quest_template_id' => 'island-authored',
        ]],
      ],
    ];
  }

  /**
   * @covers ::buildPublishedDungeonCampaignProfile
   */
  public function testPublishedDungeonProfilePinsFallbackLiteralsAndEntrancePlacement(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'buildPublishedDungeonCampaignProfile');
    $method->setAccessible(TRUE);

    $profile = $method->invoke($service, [
      'source' => [
        'dungeon_id' => 'd2_fixture',
        'version_id' => '11111111-1111-4111-8111-111111111111',
      ],
      'version_row' => ['version' => '1.0.0'],
      'aggregate' => [
        'name' => 'D-2 Fixture',
        'description' => 'Fixture dungeon.',
        'metadata' => ['tags' => ['d2-fixture']],
      ],
      'entrance_placement' => [
        'placement_id' => '22222222-2222-4222-8222-222222222222',
        'room_id' => 'd2_fixture_room_a',
        'tags' => ['entrance'],
      ],
    ], 'runtime-dungeon-id');

    $this->assertSame('published-dungeon-v1', $profile['content_profile_id']);
    $this->assertSame('22222222-2222-4222-8222-222222222222', $profile['launch_policy']['default_active_room_id']);
    $this->assertSame('runtime-dungeon-id', $profile['launch_policy']['default_active_dungeon_id']);
    $this->assertSame('campaign_profile', $profile['narrative_hub_policy']['fallback_mode']);
    $this->assertSame('campaign_profile_only', $profile['launch_policy']['runtime_fallback_mode']);
    $this->assertNull($profile['narrative_hub_policy']['primary_contact_actor_id']);
  }

  /**
   * @covers ::buildPublishedDungeonCampaignProfile
   */
  public function testPublishedDungeonProfileIncludesStartLocationTuple(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'buildPublishedDungeonCampaignProfile');
    $method->setAccessible(TRUE);
    $entry_parent = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellParent('8e2a134892cba6f', 10);

    $start_location = [
      'world_id' => 'Forseti',
      'level_id' => -1,
      'district_id' => $entry_parent,
      'tactical_hex_id' => '8e2a134892cba6f',
    ];
    $published = [
      'source' => ['dungeon_id' => 'district-a', 'version_id' => 'version-a'],
      'version_row' => ['version' => '1.0.0'],
      'aggregate' => [
        'kind' => 'district',
        'name' => 'District A',
        'description' => '',
        'metadata' => [
          'world_id' => 'Forseti',
          'level_id' => -1,
          'tags' => [],
          'district_start_location' => $start_location,
        ],
      ],
      'entrance_placement' => [
        'placement_id' => 'placement-a',
        'room_id' => 'district-a',
        'tags' => [],
      ],
    ];

    $profile = $method->invoke($service, $published, 'runtime-a');
    $this->assertSame($start_location, $profile['launch_policy']['start_location']);

    $missing = $published;
    unset($missing['aggregate']['metadata']['district_start_location']);
    try {
      $method->invoke($service, $missing, 'runtime-a');
      $this->fail('Expected missing district start location to fail profile build.');
    }
    catch (\ReflectionException $exception) {
      throw $exception;
    }
    catch (\Throwable $exception) {
      $this->assertStringContainsString('campaign_published_start_location_missing', $exception->getMessage());
    }

    $without_world = $published;
    $without_world['aggregate']['kind'] = 'dungeon';
    unset($without_world['aggregate']['metadata']['district_start_location']);
    $profile = $method->invoke($service, $without_world, 'runtime-a');
    $this->assertArrayNotHasKey('start_location', $profile['launch_policy']);
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService::buildRuntimeRoom
   */
  public function testPublishedDungeonRoomInstantiationPreservesMetadataInsideLayoutData(): void {
    $service = new CanonicalRoomProjectionService();
    $room = $this->publishedRoomFixture();
    $placement = [
      'placement_id' => '22222222-2222-4222-8222-222222222222',
      'room_id' => 'd2_fixture_room_a',
      'version_id' => '11111111-1111-4111-8111-111111111111',
    ];
    $version_row = [
      'room_id' => 'd2_fixture_room_a',
      'version_id' => '11111111-1111-4111-8111-111111111111',
      'version' => '1.0.0',
    ];

    $runtime = $service->buildRuntimeRoom([
      'room_id' => 'd2_fixture_room_a',
      'room_version_id' => '11111111-1111-4111-8111-111111111111',
      'room_payload' => $room,
      'row' => $version_row,
    ], [
      'runtime_room_id' => '22222222-2222-4222-8222-222222222222',
      'placement' => $placement,
      'source_kind' => 'published_dungeon',
    ]);
    $layout = $runtime['_layout_data'];
    $contents = $runtime['_contents_data'];
    $decoded_layout = json_decode(json_encode($layout, JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
    $decoded_contents = json_decode(json_encode($contents, JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);

    $this->assertSame('D-2 Room A', $decoded_layout['metadata']['module_source']['licence_notice']);
    $this->assertSame('d2_fixture_room_a', $decoded_layout['metadata']['campaign_source']['source_room_id']);
    $this->assertSame('11111111-1111-4111-8111-111111111111', $decoded_contents['_source']['room_version_id']);
  }

  /**
   * @covers \Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService::buildPublishedCampaignSparseH3Room
   */
  public function testPublishedDungeonSparseH3MappingsUseTransformedLevelSpace(): void {
    $service = new CanonicalRoomProjectionService();

    $room = $this->publishedRoomFixture();
    $room['hexes'] = [
      ['q' => 0, 'r' => 0, 'h3_index_res14' => '8f0000000000001'],
      ['q' => 1, 'r' => 0, 'h3_index_res14' => '8f0000000000002'],
    ];
    $room['entry_ports'][0]['hex'] = ['q' => 0, 'r' => 0];
    $placement = [
      'placement_id' => '22222222-2222-4222-8222-222222222222',
      'room_id' => 'd2_fixture_room_a',
      'version_id' => '11111111-1111-4111-8111-111111111111',
      'origin' => ['q' => 5, 'r' => -2],
      'rotation_steps' => 0,
    ];

    $sparse_room = $service->buildPublishedCampaignSparseH3Room($placement, $room);

    $this->assertSame('22222222-2222-4222-8222-222222222222', $sparse_room['room_id']);
    $this->assertSame(['q' => 5, 'r' => -2, 'h3_index_res14' => '8f0000000000001', 'lat' => NULL, 'lng' => NULL], $sparse_room['anchor']);
    $this->assertSame(5, $sparse_room['hexes'][0]['q']);
    $this->assertSame(-2, $sparse_room['hexes'][0]['r']);
    $this->assertSame(6, $sparse_room['hexes'][1]['q']);
    $this->assertSame(-2, $sparse_room['hexes'][1]['r']);
  }

  /**
   * @covers ::buildPublishedDungeonCampaignConnectorPayload
   * @covers ::resolveConnectorEndpointPlacement
   */
  public function testPublishedDungeonConnectorRemapsByTransformedFootprintAndProjectsH3(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'buildPublishedDungeonCampaignConnectorPayload');
    $method->setAccessible(TRUE);

    $payload = $method->invoke($service, 'runtime-dungeon-id', [
      'connection_id' => '33333333-3333-4333-8333-333333333333',
      'from_room_id' => 'd2_fixture_room_a',
      'to_room_id' => 'd2_fixture_room_b',
      'from_hex_q' => 1,
      'from_hex_r' => 0,
      'to_hex_q' => 2,
      'to_hex_r' => 0,
      'from_h3_index_res14' => '8f0000000000001',
      'to_h3_index_res14' => '8f0000000000002',
      'kind' => 'door',
      'direction' => 'bidirectional',
      'default_state' => 'open',
      'requirements_data' => '[]',
    ], [
      'd2_fixture_room_a' => ['1:0' => ['22222222-2222-4222-8222-222222222222']],
      'd2_fixture_room_b' => ['2:0' => ['44444444-4444-4444-8444-444444444444']],
    ], 'canonical-site', 'district');

    $this->assertSame('runtime-dungeon-id', $payload['dungeon_id']);
    $this->assertSame('22222222-2222-4222-8222-222222222222', $payload['from_room_id']);
    $this->assertSame('44444444-4444-4444-8444-444444444444', $payload['to_room_id']);
    $this->assertSame(\Drupal\dungeoncrawler_content\Support\H3SpatialHelper::projectDungeonLevelCell('canonical-site', 1, 0, 'district')['h3_index'], $payload['from_h3_index_res14']);
    $this->assertSame(\Drupal\dungeoncrawler_content\Support\H3SpatialHelper::projectDungeonLevelCell('canonical-site', 2, 0, 'district')['h3_index'], $payload['to_h3_index_res14']);
  }

  public function testPublishedDistrictConnectorUsesPolarOrigin(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    $payload = (new \ReflectionMethod($service, 'buildPublishedDungeonCampaignConnectorPayload'))->invoke(
      $service, 'runtime', [
        'connection_id' => 'connection',
        'from_room_id' => 'a',
        'to_room_id' => 'b',
        'from_hex_q' => 0,
        'from_hex_r' => 0,
        'to_hex_q' => 1,
        'to_hex_r' => 0,
        'kind' => 'door',
        'direction' => 'bidirectional',
        'default_state' => 'open',
        'requirements_data' => '[]',
      ], [
        'a' => ['0:0' => ['placement-a']],
        'b' => ['1:0' => ['placement-b']],
      ], 'site', 'district', ['latitude' => 90, 'longitude' => 0],
    );
    $origin = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::latLngToH3Index(90, 0, 14);
    $this->assertSame($origin, $payload['from_h3_index_res14']);
    $this->assertSame(1, \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3GridDistance($origin, $payload['to_h3_index_res14']));
  }

  /**
   * @covers ::buildPublishedDungeonCampaignConnectorPayload
   */
  public function testPublishedDungeonConnectorHardFailsUnresolvableEndpoint(): void {
    $service = (new \ReflectionClass(CampaignInitializationService::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(CampaignInitializationService::class, 'buildPublishedDungeonCampaignConnectorPayload');
    $method->setAccessible(TRUE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('campaign_source_connector_unresolvable');
    $method->invoke($service, 'runtime-dungeon-id', [
      'connection_id' => '33333333-3333-4333-8333-333333333333',
      'from_room_id' => 'd2_fixture_room_a',
      'to_room_id' => 'd2_fixture_room_b',
      'from_hex_q' => 1,
      'from_hex_r' => 0,
      'to_hex_q' => 2,
      'to_hex_r' => 0,
      'from_h3_index_res14' => '8f0000000000001',
      'to_h3_index_res14' => '8f0000000000002',
    ], [], 'canonical-site', 'district');
  }

  /**
   * Published room fixture.
   */
  private function publishedRoomFixture(): array {
    return [
      'room_id' => 'd2_fixture_room_a',
      'name' => 'D-2 Room A',
      'description' => 'Fixture room.',
      'room_type' => 'chamber',
      'size_category' => 'small',
      'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'h3_index_res14' => '8f0000000000001']],
      'terrain' => ['type' => 'stone_floor'],
      'lighting' => ['level' => 'bright_light', 'light_sources' => []],
      'entry_ports' => [[
        'port_id' => 'entry_a',
        'hex' => ['q' => 0, 'r' => 0],
        'edge' => 3,
        'label' => 'Entry',
        'arrival_facing' => 0,
        'is_default' => TRUE,
        'tags' => [],
      ]],
      'exit_ports' => [[
        'port_id' => 'exit_a',
        'hex' => ['q' => 0, 'r' => 0],
        'edge' => 0,
        'label' => 'Exit',
        'kind' => 'door',
        'direction' => 'bidirectional',
        'default_state' => 'open',
        'destination_hint' => NULL,
        'linked_placement_id' => NULL,
        'requirements' => [],
        'tags' => [],
      ]],
      'placements' => [],
      'environmental_effects' => [],
      'gameplay_defaults' => ['safe_for_rest' => FALSE, 'visibility' => 'visible'],
      'metadata' => [
        'tags' => ['d2-fixture'],
        'provenance' => ['author' => 'unit'],
        'module_source' => ['licence_notice' => 'D-2 Room A'],
      ],
    ];
  }

  /**
   * Builds a logger factory mock returning a channel mock.
   */
  private function buildLoggerFactory(): LoggerChannelFactoryInterface {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($logger);
    return $factory;
  }

}
