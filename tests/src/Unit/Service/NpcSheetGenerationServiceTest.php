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

      public function exposedBuildQueuedNpcSheetContract(string $content_id, array $seed_data): array {
        return $this->buildQueuedNpcSheetContract($content_id, $seed_data);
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

  public function testInsertOnlyNpcRegistryDoesNotOverwriteExistingDefinitions(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, version TEXT, updated INTEGER, created INTEGER, UNIQUE(content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, updated INTEGER, created INTEGER, UNIQUE(campaign_id, content_type, content_id))');
    $service = new class($db, $this->loggerFactory()) extends NpcSheetGenerationService {
      public function insertLibrary(string $name): void {
        $this->ensureNpcLibraryEntries(4, 'guide', ['name' => $name, 'role' => 'neutral', 'level' => 1], TRUE);
      }
    };
    $service->insertLibrary('Original');
    try {
      $service->insertLibrary('Replacement');
      $this->fail('Existing NPC definitions must not be overwritten.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
    }
    $this->assertSame('Original', $db->select('dungeoncrawler_content_registry', 'r')->fields('r', ['name'])->execute()->fetchField());
    $this->assertSame('Original', $db->select('dc_campaign_content_registry', 'r')->fields('r', ['name'])->execute()->fetchField());
  }

  public function testGeneratedSheetStillUpdatesUnboundActor(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, version TEXT, updated INTEGER, created INTEGER, UNIQUE(content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, updated INTEGER, created INTEGER, UNIQUE(campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, name TEXT, level INTEGER, ancestry TEXT, class TEXT, role TEXT, character_data TEXT, state_data TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, updated INTEGER, changed INTEGER)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 4, 'instance_id' => 'guide', 'character_data' => '{}',
      'state_data' => '{"content_id":"guide","_campaign_identity":{"explicit_clone":true}}',
    ])->execute();
    $service = new class($db, $this->loggerFactory()) extends NpcSheetGenerationService {
      public function persistForTest(array $sheet): void {
        $this->persistGeneratedSheet(4, 'guide', $sheet, ['instance_id' => 'guide']);
      }
    };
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

    $db->update('dc_campaign_characters')->fields(['source_character_id' => 12])->condition('id', 1)->execute();
    $sheet['name'] = 'Changed';
    try {
      $service->persistForTest($sheet);
      $this->fail('A generated sheet cannot replace a source-linked actor.');
    }
    catch (\DomainException $e) {
      $this->assertSame('campaign_actor_sheet_replacement_forbidden:guide', $e->getMessage());
    }
    $this->assertSame('Guide', $db->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name'])->condition('content_id', 'guide')->execute()->fetchField());
    $db->update('dc_campaign_characters')->fields([
      'source_character_id' => NULL,
      'state_data' => '{"content_id":"guard","_spawn":{"room_id":"room"}}',
    ])->condition('id', 1)->execute();
    try {
      $service->persistForTest($sheet);
      $this->fail('A generated sheet cannot replace a placed actor.');
    }
    catch (\DomainException $e) {
      $this->assertSame('campaign_actor_sheet_replacement_forbidden:guide', $e->getMessage());
    }
    $this->assertSame('Guide', $db->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name'])->condition('content_id', 'guide')->execute()->fetchField());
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
    $db->query('DROP TABLE {dc_campaign_content_registry}');
    $sheet['name'] = 'Changed';
    try {
      $service->persistForTest($sheet);
      $this->fail('A failed campaign registry write must roll back the library write.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('dc_campaign_content_registry', $e->getMessage());
    }
    $this->assertSame('Guide', $db->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name'])->condition('content_id', 'guide')->execute()->fetchField());
  }

  public function testWorkerRejectsSourceLinkedActorBeforeGeneration(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options),
      $options
    );
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, character_data TEXT, state_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY)');
    $db->query('CREATE TABLE {dc_npc_sheet_generation_jobs} (id INTEGER PRIMARY KEY, campaign_id INTEGER, content_id TEXT, status TEXT, attempts INTEGER, started INTEGER, finished INTEGER, updated INTEGER, error_message TEXT, payload_json TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 4, 'instance_id' => 'guide', 'source_character_id' => 12,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $db->insert('dc_npc_sheet_generation_jobs')->fields([
      'id' => 1, 'campaign_id' => 4, 'content_id' => 'guide', 'status' => 'pending', 'attempts' => 0,
      'updated' => 1, 'payload_json' => '{"schema_version":"npc-sheet-canonical-r7","campaign_id":4,"content_id":"guide","seed_data":{"instance_id":"guide"}}',
    ])->execute();
    $service = new class($db, $this->loggerFactory()) extends NpcSheetGenerationService {
      public bool $generated = FALSE;
      protected function generateNpcSheet(int $campaign_id, string $content_id, array $seed_data): array {
        $this->generated = TRUE;
        return [];
      }
    };
    $this->assertSame(['processed' => 1, 'completed' => 0, 'failed' => 1], $service->processPendingJobs());
    $this->assertFalse($service->generated);
    $job = $db->select('dc_npc_sheet_generation_jobs', 'j')->fields('j')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame('failed', $job['status']);
    $this->assertSame('campaign_actor_sheet_replacement_forbidden:guide', $job['error_message']);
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
   * @covers ::buildQueuedNpcSheetContract
   */
  public function testQueuedNpcSheetPlaceholderStillMatchesContract(): void {
    $sheet = $this->service->exposedBuildQueuedNpcSheetContract('queued_npc', [
      'name' => 'Queued NPC',
      'role' => 'contact',
      'class' => 'Expert',
    ]);

    $this->assertSame('queued', $sheet['generation_status']);
    $this->assertSame('ai_generated', $sheet['source']);
    $this->assertSame('queued_npc', $sheet['content_id']);
    $this->assertNotEmpty($sheet['abilities']);
    $this->assertNotEmpty($sheet['stats']);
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
