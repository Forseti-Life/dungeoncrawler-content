<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDefinitionGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests richer NPC sheet psychology generation.
 *
 * @group dungeoncrawler_content
 * @group npc
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService
 */
class NpcSheetGenerationServiceTest extends UnitTestCase {

  protected NpcSheetGenerationService $service;
  protected LoggerChannelFactoryInterface $loggerFactory;
  protected StateValidationService $stateValidation;

  protected function setUp(): void {
    parent::setUp();

    $logger_factory = $this->loggerFactory();

    $state_validation = new StateValidationService($logger_factory);
    $this->loggerFactory = $logger_factory;
    $this->stateValidation = $state_validation;
    $this->service = new class($this->createMock(Connection::class), $logger_factory, NULL, NULL, $state_validation) extends NpcSheetGenerationService {
      public function exposedGenerateNpcSheet(int $campaign_id, string $content_id, array $seed_data): array {
        return $this->generateNpcSheet($campaign_id, $content_id, $seed_data);
      }

      public function exposedGenerateFallbackNpcSheet(int $campaign_id, string $content_id, array $seed_data): array {
        return $this->generateFallbackNpcSheet($campaign_id, $content_id, $seed_data);
      }

      public function exposedNormalizeGeneratedSheet(string $content_id, array $seed_data, array $sheet): array {
        return $this->normalizeGeneratedSheet($content_id, $seed_data, $sheet);
      }

      public function exposedNormalizeSeedData(int $campaign_id, string $content_id, array $seed_data): array {
        return $this->normalizeSeedData($campaign_id, $content_id, $seed_data);
      }
    };
  }

  private function loggerFactory(): LoggerChannelFactoryInterface {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return $logger_factory;
  }

  public function testEnqueueDoesNotResetRunningOrCompletedJobs(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options
    );
    $db->query('CREATE TABLE {dc_npc_sheet_generation_jobs} (
      id INTEGER PRIMARY KEY, campaign_id INTEGER, content_id TEXT, npc_name TEXT,
      status TEXT, attempts INTEGER, payload_json TEXT, error_message TEXT,
      started INTEGER, finished INTEGER, created INTEGER, updated INTEGER,
      UNIQUE(campaign_id, content_id)
    )');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, instance_id TEXT, type TEXT, source_character_id INTEGER, character_data TEXT, state_data TEXT)');
    foreach (['guide', 'other'] as $instance) {
      $db->insert('dc_campaign_characters')->fields([
        'uuid' => $instance, 'campaign_id' => 4, 'instance_id' => $instance, 'type' => 'npc',
        'character_data' => '{}', 'state_data' => '{}',
      ])->execute();
    }
    $service = new class($db, $this->loggerFactory()) extends NpcSheetGenerationService {
      public int $launches = 0;
      public function launchDetachedWorker(int $limit = 3): void {
        $this->launches++;
      }
    };
    $service->enqueueNpcSheetGeneration(4, 'guide', ['name' => 'Original'], FALSE);
    $initial = $db->select('dc_npc_sheet_generation_jobs', 'j')->fields('j')->execute()->fetchAssoc();
    $db->update('dc_npc_sheet_generation_jobs')->fields(['status' => 'running', 'attempts' => 1])
      ->condition('id', $initial['id'])->execute();
    $service->enqueueNpcSheetGeneration(4, 'guide', ['name' => 'Changed'], TRUE);
    $row = $db->select('dc_npc_sheet_generation_jobs', 'j')->fields('j')->execute()->fetchAssoc();
    $this->assertSame('running', $row['status']);
    $this->assertSame($initial['payload_json'], $row['payload_json']);
    $this->assertSame(0, $service->launches);

    $db->update('dc_npc_sheet_generation_jobs')->fields(['status' => 'failed', 'error_message' => 'error'])
      ->condition('id', $initial['id'])->execute();
    $service->enqueueNpcSheetGeneration(4, 'guide', ['name' => 'Changed'], TRUE);
    $row = $db->select('dc_npc_sheet_generation_jobs', 'j')->fields('j')->execute()->fetchAssoc();
    $this->assertSame('pending', $row['status']);
    $this->assertSame($initial['payload_json'], $row['payload_json']);
    $this->assertSame(1, (int) $row['attempts']);
    $this->assertSame(1, $service->launches);

    $db->update('dc_npc_sheet_generation_jobs')->fields(['status' => 'completed'])
      ->condition('id', $initial['id'])->execute();
    $service->enqueueNpcSheetGeneration(4, 'guide', ['name' => 'Changed'], TRUE);
    $this->assertSame('completed', $db->select('dc_npc_sheet_generation_jobs', 'j')
      ->fields('j', ['status'])->execute()->fetchField());
    $this->assertSame(1, $service->launches);

    $outer = $db->startTransaction();
    $service->enqueueNpcSheetGeneration(4, 'other', ['name' => 'Other'], TRUE);
    $this->assertSame(1, $service->launches);
    unset($outer);
    $this->assertSame(2, $service->launches);

    try {
      $service->enqueueNpcSheetGeneration(4, 'broken', ['name' => 'Broken'], TRUE);
      $this->fail('Generation requires a campaign actor.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('campaign_actor_sheet_target_missing:broken', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_npc_sheet_generation_jobs', 'j')
      ->condition('content_id', 'broken')->countQuery()->execute()->fetchField());
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'player', 'campaign_id' => 4, 'instance_id' => 'player', 'type' => 'pc',
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    try {
      $service->enqueueNpcSheetGeneration(4, 'player', ['name' => 'Player'], FALSE);
      $this->fail('An NPC sheet cannot be generated for a player actor.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('campaign_actor_sheet_target_not_npc:player', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_npc_sheet_generation_jobs', 'j')
      ->condition('content_id', 'player')->countQuery()->execute()->fetchField());
    $this->assertSame(2, $service->launches);
  }

  public function testGeneratedSheetStillUpdatesUnboundActor(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, version TEXT, updated INTEGER, created INTEGER, UNIQUE(content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, updated INTEGER, created INTEGER, UNIQUE(campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, uuid TEXT, campaign_id INTEGER, instance_id TEXT, type TEXT, source_character_id INTEGER, name TEXT, level INTEGER, ancestry TEXT, class TEXT, role TEXT, character_data TEXT, state_data TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, updated INTEGER, changed INTEGER)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1, 'uuid' => 'actor-uuid', 'campaign_id' => 4, 'instance_id' => 'guide', 'type' => 'npc', 'character_data' => '{}',
      'state_data' => '{"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
    ])->execute();
    $psychology = $this->createMock(\Drupal\dungeoncrawler_content\Service\NpcPsychologyService::class);
    $psychology->expects($this->never())->method('updateProfile');
    $profile_seed = [];
    $psychology->method('getOrCreateProfile')->willReturnCallback(static function (int $campaign, string $instance, array $seed) use (&$profile_seed): array {
      $profile_seed = $seed;
      return [];
    });
    $service = new class($db, $this->loggerFactory(), NULL, $psychology) extends NpcSheetGenerationService {
      public \Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor $processor;
      public \Drupal\Core\Session\AccountInterface $owner;
      public array $generatedSheet = [];
      public function persistForTest(array $sheet): void {
        $this->persistGeneratedSheet(4, 'guide', $sheet, ['instance_id' => 'guide']);
      }
      protected function generateNpcSheet(int $campaign_id, string $content_id, array $seed_data): array {
        $this->database->update('dc_campaign_characters')->fields([
          'name' => 'Edited during generation', 'hp_current' => 0,
          'character_data' => '{"name":"Edited during generation","motivations":"Protect the village"}',
          'state_data' => '{"resources":{"hitPoints":{"current":0}},"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
        ])->condition('id', 1)->execute();
        return $this->generatedSheet;
      }
      protected function actorCommandProcessor(): \Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor {
        return $this->processor;
      }
      protected function campaignOwner(int $campaign_id): \Drupal\Core\Session\AccountInterface {
        return $this->owner;
      }
    };
    $authorization = $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('command');
    $service->owner = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $service->owner->method('id')->willReturn(9);
    $service->processor = new \Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor(
      $db,
      new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator(),
      new \Drupal\dungeoncrawler_content\Service\ActorDocumentConverter($this->createMock(\Drupal\dungeoncrawler_content\Service\ActorCatalogService::class)),
      $this->stateValidation,
      $time,
      $uuid,
      $authorization,
    );
    $sheet = $this->service->exposedGenerateFallbackNpcSheet(4, 'guide', [
      'name' => 'Guide', 'role' => 'neutral',
    ]);
    $service->persistForTest($sheet);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame('Guide', $row['name']);
    $this->assertSame('Guide', json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR)['name']);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('guide', $state['content_id']);
    $this->assertTrue($state['_campaign_identity']['explicit_clone']);

    $unauthorized = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $unauthorized->method('id')->willReturn(10);
    try {
      $service->processor->completeGeneratedCampaignSheet(4, 'actor-uuid', [
        'character_data' => '{}', 'state_data' => '{}',
      ], $unauthorized);
      $this->fail('A principal without campaign management permission cannot update the actor.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('actor_not_found', $e->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['type' => 'pc'])->condition('id', 1)->execute();
    try {
      $service->processor->completeGeneratedCampaignSheet(4, 'actor-uuid', [
        'character_data' => '{}', 'state_data' => '{}',
      ], $service->owner);
      $this->fail('The actor authority must reject an NPC sheet for a player.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('actor_not_found', $e->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['type' => 'npc'])->condition('id', 1)->execute();
    $db->update('dc_campaign_characters')->fields(['source_character_id' => 12])->condition('id', 1)->execute();
    $sheet['name'] = 'Changed';
    $service->persistForTest($sheet);
    $this->assertSame(0, (int) $db->select('dc_campaign_content_registry', 'r')->countQuery()->execute()->fetchField());
    $db->update('dc_campaign_characters')->fields([
      'source_character_id' => NULL,
      'state_data' => '{"content_id":"guard","_spawn":{"room_id":"room"}}',
    ])->condition('id', 1)->execute();
    $service->persistForTest($sheet);
    $this->assertSame(0, (int) $db->select('dc_campaign_content_registry', 'r')->countQuery()->execute()->fetchField());
    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
    ])->condition('id', 1)->execute();
    $sheet['name'] = 'Guide';
    $sheet['canonical_actor_id'] = 'generated-source';
    $sheet['canonical_actor_version'] = '1.0.0';
    $service->persistForTest($sheet);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', 1)->execute()->fetchAssoc();
    $this->assertArrayNotHasKey('source_canonical_actor_id', json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertArrayNotHasKey('source_canonical_actor_id', json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR));
    $db->update('dc_campaign_characters')->fields([
      'name' => 'Edited guide', 'hp_current' => 0,
      'character_data' => '{"name":"Edited guide","basicInfo":{"name":"Edited guide"},"inventory":{"carried":[{"id":"keepsake"}]}}',
      'state_data' => '{"basicInfo":{"name":"Edited guide"},"resources":{"hitPoints":{"current":0}},"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
    ])->condition('id', 1)->execute();
    $db->query('DROP TABLE {dc_campaign_content_registry}');
    $sheet['name'] = 'Generated name';
    $service->persistForTest($sheet);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
    $character = json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Edited guide', $row['name']);
    $this->assertSame(0, (int) $row['hp_current']);
    $this->assertSame('Edited guide', $character['basicInfo']['name']);
    $this->assertSame('keepsake', $character['inventory']['carried'][0]['id']);
    $this->assertSame(0, $state['resources']['hitPoints']['current']);
    $this->assertArrayHasKey('abilities', $character);
    $this->assertSame('Edited guide', $profile_seed['display_name']);

    $db->query('CREATE TABLE {dc_npc_sheet_generation_jobs} (id INTEGER PRIMARY KEY, campaign_id INTEGER, content_id TEXT, npc_name TEXT, status TEXT, attempts INTEGER, payload_json TEXT, error_message TEXT, started INTEGER, finished INTEGER, created INTEGER, updated INTEGER, UNIQUE(campaign_id, content_id))');
    $service->generatedSheet = $sheet;
    $service->enqueueNpcSheetGeneration(4, 'guide', ['name' => 'Old name'], FALSE);
    $this->assertSame(['processed' => 1, 'completed' => 1, 'failed' => 0], $service->processPendingJobs());
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame('Edited during generation', $row['name']);
    $this->assertSame(0, (int) $row['hp_current']);
    $this->assertSame('Edited during generation', $profile_seed['display_name']);
    $this->assertSame('Protect the village', $profile_seed['motivations']);
  }

  /**
   * @covers ::generateFallbackNpcSheet
   */
  public function testFallbackNpcSheetIncludesRichPsychology(): void {
    $sheet = $this->service->exposedGenerateFallbackNpcSheet(63, 'campaign_63_npc_mira', [
      'name' => 'Mira Deep-Pockets',
      'role' => 'merchant',
      'class' => 'Expert',
      'occupation' => 'pawnbroker',
    ]);

    $this->assertArrayHasKey('psychology', $sheet);
    $this->assertSame('1.0.0', $sheet['schema_version'] ?? NULL);
    $this->assertNotEmpty($sheet['psychology']['inner_conflict'] ?? '');
    $this->assertNotEmpty($sheet['psychology']['coping_mechanism'] ?? '');
    $this->assertNotEmpty($sheet['psychology']['stress_response'] ?? '');
    $this->assertNotEmpty($sheet['motivations'] ?? '');
    $this->assertNotEmpty($sheet['fears'] ?? '');
    $this->assertNotEmpty($sheet['bonds'] ?? '');
  }

  /**
   * @covers ::normalizeGeneratedSheet
   */
  public function testNormalizeGeneratedSheetDerivesLegacyPsychologyStrings(): void {
    $normalized = $this->service->exposedNormalizeGeneratedSheet('npc_ref', [], [
      'name' => 'Eldric',
      'role' => 'ally',
      'class' => 'Wizard',
      'occupation' => 'scholar',
      'psychology' => [
        'inner_conflict' => 'He wants to guide others but resents being treated as infallible.',
        'coping_mechanism' => 'He intellectualizes his fear.',
        'stress_response' => 'He becomes terse and overexplains.',
        'insecurity' => 'Being seen as a fraud.',
        'secret' => 'He once abandoned an expedition partner.',
        'desire' => 'To protect the next generation of explorers.',
        'need' => 'To admit he cannot control every outcome.',
        'trigger' => 'Public failures in front of students.',
        'anchor' => 'His former apprentices and the archive they built together.',
      ],
    ]);

    $this->assertSame('To protect the next generation of explorers.; To admit he cannot control every outcome.', $normalized['motivations']);
    $this->assertStringContainsString('Being seen as a fraud.', $normalized['fears']);
    $this->assertSame('His former apprentices and the archive they built together.', $normalized['bonds']);
    $this->assertSame('He once abandoned an expedition partner.', $normalized['psychology']['secret']);
  }

  /**
   * @covers ::normalizeGeneratedSheet
   */
  public function testNormalizeGeneratedSheetRejectsContractViolations(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('NPC sheet contract violation');

    $this->service->exposedNormalizeGeneratedSheet('npc_ref', [], [
      'name' => 'Broken NPC',
      'role' => 'ally',
      'class' => 'Wizard',
      'occupation' => 'scholar',
      'skills' => [
        ['name' => 'Arcana', 'modifier' => 'high'],
      ],
    ]);
  }

  /**
   * @covers ::normalizeSeedData
   */
  public function testNormalizeSeedDataPreservesInstanceId(): void {
    $seed = $this->service->exposedNormalizeSeedData(63, 'room_1_shopkeeper', [
      'instance_id' => 'npc_instance_room_1_shopkeeper',
      'name' => 'Shopkeeper',
    ]);

    $this->assertSame('room_1_shopkeeper', $seed['content_id']);
    $this->assertSame('npc_instance_room_1_shopkeeper', $seed['instance_id']);
  }

  public function testGenerateNpcSheetUsesCanonicalActorDefinition(): void {
    $canonical = new CanonicalDefinitionGenerationService(
      new CanonicalGenerationService($this->ai([
        'actor_id' => 'nervous-warden',
        'version' => '1.0.0',
        'actor_type' => 'npc',
        'display_name' => 'Mara Cisternwatch',
        'source_module' => 'gen-evidence',
        'state_data' => [
          'name' => 'Mara Cisternwatch',
          'class' => 'informant',
          'level' => 2,
          'hp_current' => 28,
          'max_hp' => 28,
          'ac' => 17,
          'species' => 'human',
          'attitude' => 'friendly',
          'source_module' => 'gen-evidence',
          'description' => 'A nervous cistern warden with too many keys.',
          'conditions' => [],
        ],
      ]), $this->time(), $this->loggerFactory),
      $this->definitions()
    );
    $service = new class($this->createMock(Connection::class), $this->loggerFactory, NULL, NULL, $this->stateValidation, $canonical) extends NpcSheetGenerationService {
      public function exposedGenerateNpcSheet(int $campaign_id, string $content_id, array $seed_data): array {
        return $this->generateNpcSheet($campaign_id, $content_id, $seed_data);
      }
    };

    $sheet = $service->exposedGenerateNpcSheet(77, 'cistern-warden', [
      'name' => 'Cistern Warden',
      'level' => 2,
      'role' => 'informant',
      'attitude' => 'friendly',
    ]);

    $this->assertSame('runtime_generated_actor_proposal', $sheet['source']);
    $this->assertArrayNotHasKey('canonical_actor_id', $sheet);
    $this->assertArrayNotHasKey('canonical_actor_version', $sheet);
    $this->assertSame(2, $sheet['level']);
    $this->assertSame(2, $sheet['generated_actor_payload']['state_data']['level']);
    $this->assertSame('fixture-model', $sheet['generated_actor_payload']['metadata']['generated_by']['model']);
    $this->assertSame('fixture-provider', $sheet['generated_actor_payload']['metadata']['generated_by']['provider']);
  }

  public function testGenerateNpcSheetHardFailsWhenCanonicalServiceMissing(): void {
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('runtime_generation_failed');

    $this->service->exposedGenerateNpcSheet(77, 'missing-core', ['name' => 'Missing Core']);
  }

  private function definitions(): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('schemaForFamily')->with('actor')->willReturn(['title' => 'Actor', 'properties' => []]);
    $definitions->method('idProperty')->with('actor')->willReturn('actor_id');
    $definitions->method('nameProperty')->with('actor')->willReturn('display_name');
    $definitions->method('validateDefinition')->willReturn([]);
    $definitions->method('currentVersion')->willReturn(NULL);
    $definitions->expects($this->never())->method('saveDefinition');
    return $definitions;
  }

  private function ai(array $payload): object {
    return new class($payload) {
      public function __construct(private array $payload) {}

      public function invokeModelDirect(string $prompt, string $module, string $operation, array $metadata, array $options): array {
        return [
          'success' => TRUE,
          'response' => json_encode($this->payload, JSON_UNESCAPED_SLASHES),
          'model_id' => 'fixture-model',
          'provider' => 'fixture-provider',
          'finish_reason' => 'stop',
          'reasoning_tokens' => 0,
        ];
      }
    };
  }

  private function time(): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1788888888);
    return $time;
  }

}
