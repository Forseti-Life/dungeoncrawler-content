<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\ActiveEffectStoreService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImpactContractService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests generated storyline asset realization contracts.
 *
 * @group dungeoncrawler_content
 * @group storyline
 */
class StorylineRealizationServiceTest extends UnitTestCase {

  public function testGeneratedItemsCaptureSourcesWithoutOverwritingExistingItems(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, version TEXT, UNIQUE(content_type, content_id))');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'existing', 'name' => 'Original',
      'version' => '2.0', 'schema_data' => '{"name":"Original"}',
    ])->execute();
    $service = new class($db) extends StorylineRealizationService {
      public function createItem(string $id, array $item): void {
        $this->ensureGeneratedCanonicalItem($id, $item, ['name' => $item['name']], '[]');
      }
    };
    $service->createItem('existing', ['name' => 'Generated']);
    $service->createItem('new', ['name' => 'New item']);
    $service->createItem('new', ['name' => 'Different suggestion']);
    $versions = new CanonicalItemVersionStorage($db);
    $this->assertSame('Original', $versions->load('existing', '2.0')['name']);
    $this->assertSame('New item', $versions->load('new', '1.0')['name']);
    $this->assertSame('Original', $db->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name'])->condition('content_id', 'existing')->execute()->fetchField());
    $this->assertSame('New item', $db->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name'])->condition('content_id', 'new')->execute()->fetchField());
  }

  public function testGeneratedCampaignItemsReuseExistingDefinitionsAndInstances(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT, version TEXT, UNIQUE(content_type, content_id))');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, item_instance_id))');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'key', 'name' => 'Library key',
      'level' => 3, 'rarity' => 'rare', 'tags' => '[]',
      'schema_data' => '{"item_id":"key","name":"Library key","item_type":"artifact"}',
      'version' => '2.0',
    ])->execute();
    $service = new class($db) extends StorylineRealizationService {
      public function realizeItem(int $campaign_id, string $storyline_id, string $room_id, array $item, int $now, string $item_id = 'key'): void {
        $this->realizeGeneratedCampaignItem($campaign_id, $storyline_id, $room_id, $item_id, $item, $now);
      }
    };

    $service->realizeItem(1, 'story-one', 'hall', ['name' => 'Generated key'], 10);
    $copy = $db->select('dc_campaign_content_registry', 'r')->fields('r')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('Library key', $copy['name']);
    $this->assertSame('2.0', $copy['source_version']);
    $this->assertSame('{"item_id":"key","name":"Library key","item_type":"artifact"}', $copy['schema_data']);

    $db->update('dc_campaign_content_registry')->fields([
      'name' => 'Campaign key', 'schema_data' => '{"item_id":"key","name":"Campaign key"}', 'updated' => 11,
    ])->condition('campaign_id', 1)->execute();
    $db->update('dc_campaign_item_instances')->fields([
      'location_type' => 'carried', 'location_ref' => 'actor-1', 'quantity' => 0,
      'state_data' => '{"condition":"broken"}', 'updated' => 12,
    ])->condition('campaign_id', 1)->execute();
    $before_copy = $db->select('dc_campaign_content_registry', 'r')->fields('r')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $before_instance = $db->select('dc_campaign_item_instances', 'i')->fields('i')->condition('campaign_id', 1)->execute()->fetchAssoc();

    $service->realizeItem(1, 'story-two', 'hall', ['name' => 'Another key'], 20);
    $this->assertSame($before_copy, $db->select('dc_campaign_content_registry', 'r')->fields('r')->condition('campaign_id', 1)->execute()->fetchAssoc());
    $this->assertSame($before_instance, $db->select('dc_campaign_item_instances', 'i')->fields('i')->condition('campaign_id', 1)->execute()->fetchAssoc());

    $service->realizeItem(2, 'story-two', 'hall', ['name' => 'Another key'], 20);
    $this->assertSame('Library key', $db->select('dc_campaign_content_registry', 'r')->fields('r', ['name'])->condition('campaign_id', 2)->execute()->fetchField());
    $this->assertSame(1, (int) $db->select('dc_campaign_item_instances', 'i')->fields('i', ['quantity'])->condition('campaign_id', 2)->execute()->fetchField());

    $db->insert('dc_campaign_content_registry')->fields([
      'campaign_id' => 3, 'content_type' => 'item', 'content_id' => 'local',
      'name' => 'Local item', 'schema_data' => '{}',
    ])->execute();
    $service->realizeItem(3, 'story-three', 'hall', ['name' => 'Generated'], 30, 'local');
    $this->assertSame('Local item', $db->select('dc_campaign_content_registry', 'r')->fields('r', ['name'])->condition('campaign_id', 3)->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dungeoncrawler_content_registry', 'r')->condition('content_id', 'local')->countQuery()->execute()->fetchField());

    $db->getClientConnection()->exec("CREATE TRIGGER fail_item BEFORE INSERT ON dc_campaign_item_instances WHEN NEW.campaign_id = 4 BEGIN SELECT RAISE(ABORT, 'item insert failed'); END");
    try {
      $service->realizeItem(4, 'story-four', 'hall', ['name' => 'Generated'], 40);
      $this->fail('A failed item insert must roll back the campaign definition.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('item insert failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_content_registry', 'r')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
  }

  public function testActorSourceCaptureTracksRuntimeInputsInsteadOfMutableVersionLabels(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, type TEXT, status INTEGER, lifecycle_state TEXT, name TEXT, role TEXT, character_data TEXT, state_data TEXT, version INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42, 'campaign_id' => 0, 'instance_id' => 'actor', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Guide', 'role' => 'merchant',
      'character_data' => '{"sheet":"first"}', 'state_data' => '{"stats":{"currentHp":4}}', 'version' => 1,
    ])->execute();
    $service = new StorylineRealizationService($db);
    $first = $service->describeStorylineActorSource('actor');
    $this->assertSame('{"sheet":"first"}', $first['snapshot']['source']['character_data']);
    $this->assertSame('{"stats":{"currentHp":4}}', $first['snapshot']['source']['state_data']);
    $this->assertSame($first, $service->describeStorylineActorSource('actor'));
    $db->update('dc_campaign_characters')->fields(['character_data' => '{"sheet":"second"}'])->condition('id', 42)->execute();
    $second = $service->describeStorylineActorSource('actor');
    $this->assertNotSame($first['snapshot_hash'], $second['snapshot_hash']);
    $this->assertSame('{"sheet":"first"}', $first['snapshot']['source']['character_data']);
    $this->assertSame('{"sheet":"second"}', $second['snapshot']['source']['character_data']);
  }

  /**
   * Actor source history survives source edits and deletion.
   */
  public function testRecordedActorSourceSurvivesLibraryChanges(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $this->createActorSourceHistory($db);
    $first = $service->describeStorylineActorSource('actor');
    $this->assertSame($first, $service->recordCurrentStorylineActorSource('actor', $first['snapshot_hash']));
    $this->assertSame($first, $service->recordCurrentStorylineActorSource('actor', $first['snapshot_hash']));
    $db->update('dc_campaign_characters')->fields(['character_data' => '{"sheet":"changed"}'])->condition('id', 42)->execute();
    try {
      $service->recordCurrentStorylineActorSource('actor', $first['snapshot_hash']);
      $this->fail('A stale source hash must not capture a changed actor.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_source_revision_conflict:actor', $exception->getMessage());
    }
    $second = $service->describeStorylineActorSource('actor');
    $this->assertNotSame($first['snapshot_hash'], $second['snapshot_hash']);
    $service->recordCurrentStorylineActorSource('actor', $second['snapshot_hash']);
    $db->delete('dc_campaign_characters')->condition('id', 42)->execute();
    $this->assertSame($first, $service->describeRecordedStorylineActorSource('actor', $first['snapshot_hash']));
    $this->assertSame($second, $service->describeRecordedStorylineActorSource('actor', $second['snapshot_hash']));
  }

  /**
   * History rejects corrupt data and mismatched identities.
   */
  public function testRecordedActorSourceRejectsCorruptHistory(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $this->createActorSourceHistory($db);
    $pin = $service->describeStorylineActorSource('actor');
    $service->recordCurrentStorylineActorSource('actor', $pin['snapshot_hash']);
    try {
      $service->describeRecordedStorylineActorSource('other', $pin['snapshot_hash']);
      $this->fail('Actor identities must match the history row exactly.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_actor_source_history_invalid:other:', $exception->getMessage());
    }
    $db->update('dc_canonical_actor_source_versions')->fields(['source_data' => '{}'])->execute();
    try {
      $service->describeRecordedStorylineActorSource('actor', $pin['snapshot_hash']);
      $this->fail('Tampered actor history must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_actor_source_history_invalid:actor:', $exception->getMessage());
    }
  }

  /**
   * Capture requires storage, a current source and a valid reference.
   */
  public function testActorSourceHistoryFailsClosedForUnavailableInputs(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $pin = $service->describeStorylineActorSource('actor');
    try {
      $service->recordCurrentStorylineActorSource('actor', $pin['snapshot_hash']);
      $this->fail('Missing history storage must fail.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_source_history_unavailable', $exception->getMessage());
    }
    $this->createActorSourceHistory($db);
    try {
      $service->recordCurrentStorylineActorSource('actor', 'invalid');
      $this->fail('Invalid hashes must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_actor_source_history_reference_invalid', $exception->getMessage());
    }
    $db->delete('dc_campaign_characters')->condition('id', 42)->execute();
    try {
      $service->recordCurrentStorylineActorSource('actor', $pin['snapshot_hash']);
      $this->fail('A missing actor must not be captured.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('storyline_actor_source_missing:actor', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_source_versions}')->fetchField());
  }

  /**
   * A source changed during recording cannot leave a history row behind.
   */
  public function testActorSourceRecordingRollsBackOnSourceMutation(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $this->createActorSourceHistory($db);
    $pin = $service->describeStorylineActorSource('actor');
    $db->getClientConnection()->exec("CREATE TRIGGER alter_actor_source AFTER INSERT ON dc_canonical_actor_source_versions BEGIN UPDATE dc_campaign_characters SET character_data = '{\"sheet\":\"changed\"}' WHERE id = 42; END");
    try {
      $service->recordCurrentStorylineActorSource('actor', $pin['snapshot_hash']);
      $this->fail('A source changed during capture must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_actor_source_history_integrity_invalid:actor:', $exception->getMessage());
    }
    $this->assertSame('{"sheet":"first"}', $db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_source_versions}')->fetchField());
  }

  /**
   * Creates actor source history storage.
   */
  private function createActorSourceHistory(SqliteConnection $db): void {
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $db->schema()->createTable('dc_canonical_actor_source_versions', dungeoncrawler_content_schema()['dc_canonical_actor_source_versions']);
  }

  public function testActorSourceCaptureRejectsUnavailableLibraryActors(): void {
    $db = $this->buildActorDatabase(['id' => 42, 'campaign_id' => 0, 'instance_id' => 'actor', 'type' => 'npc', 'status' => 2]);
    $this->expectExceptionMessage('Storyline actor actor is not an available canonical NPC.');
    (new StorylineRealizationService($db))->describeStorylineActorSource('actor');
  }

  public function testActorSourceCaptureRejectsAmbiguousLibraryRows(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 43, 'campaign_id' => 0, 'instance_id' => 'actor', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Duplicate', 'state_data' => '{}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_source_ambiguous:actor');
    $service->describeStorylineActorSource('actor');
  }

  public function testActorSourceCaptureRejectsCollationEquivalentDifferentIdentity(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT COLLATE NOCASE, type TEXT, status INTEGER, lifecycle_state TEXT, state_data TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42, 'campaign_id' => 0, 'instance_id' => 'Actor', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'state_data' => '{}',
    ])->execute();
    $service = new StorylineRealizationService($db);
    $this->assertSame('Actor', $service->describeStorylineActorSource('Actor')['snapshot']['actor_id']);
    $this->expectExceptionMessage('storyline_actor_source_identity_mismatch:actor');
    $service->describeStorylineActorSource('actor');
  }

  public function testActorSourceCaptureRejectsLibraryStateWithRealizationMarker(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"storyline_actor_source_hash":"' . str_repeat('a', 64) . '"}',
    ])->condition('id', 42)->execute();
    $this->expectExceptionMessage('storyline_actor_library_source_binding_invalid:actor');
    $service->describeStorylineActorSource('actor');
  }

  /**
   * Capture and replay reject invalid and non-object state payloads.
   */
  public function testActorSourceRejectsInvalidStateOnCaptureAndReplay(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $valid = $service->describeStorylineActorSource('actor');
    foreach (['[]', '0', 'null', '{'] as $raw) {
      $db->update('dc_campaign_characters')->fields(['state_data' => $raw])->condition('id', 42)->execute();
      try {
        $service->describeStorylineActorSource('actor');
        $this->fail('Invalid actor source state must not be captured.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_source_state_invalid:actor', $exception->getMessage());
      }
      $pin = $valid;
      $pin['snapshot']['source']['state_data'] = $raw;
      $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
      try {
        $service->assertStorylineActorSourcePin('actor', $pin);
        $this->fail('Invalid actor source state must not be replayed.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_source_state_invalid:actor', $exception->getMessage());
      }
    }
    foreach ([NULL, ''] as $raw) {
      $db->update('dc_campaign_characters')->fields(['state_data' => $raw])->condition('id', 42)->execute();
      $pin = $service->describeStorylineActorSource('actor');
      $service->assertStorylineActorSourcePin('actor', $pin);
      $this->assertSame($raw, $pin['snapshot']['source']['state_data']);
    }
  }

  /**
   * Legacy realization must not import malformed state or a binding marker.
   */
  public function testUnpinnedActorRealizationRejectsInvalidLibraryState(): void {
    foreach ([
      '[]' => 'storyline_actor_source_state_invalid:actor',
      '{"storyline_actor_source_hash":"unverified"}' => 'storyline_actor_library_source_binding_invalid:actor',
    ] as $state => $expected) {
      [$service, $db, $storyline] = $this->pinnedActorFixture();
      $db->update('dc_campaign_characters')->fields(['state_data' => $state])->condition('id', 42)->execute();
      try {
        $service->realizeStorylineNpcs(1, $storyline);
        $this->fail('Invalid library state must not be copied to a runtime actor.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame($expected, $exception->getMessage());
      }
      $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1")->fetchField());
    }
  }

  /**
   * Actor character data must remain an object at capture and replay.
   */
  public function testActorSourceRejectsInvalidCharacterData(): void {
    foreach (['character_data', 'default_character_data'] as $field) {
      foreach (['[]', '0', 'null', '{'] as $raw) {
        [$service, $db, $storyline] = $this->pinnedActorFixture();
        $pin = $service->describeStorylineActorSource('actor');
        $db->update('dc_campaign_characters')->fields([$field => $raw])->condition('id', 42)->execute();
        foreach (['capture', 'replay', 'realization'] as $operation) {
          try {
            if ($operation === 'capture') {
              $service->describeStorylineActorSource('actor');
            }
            elseif ($operation === 'replay') {
              $pin['snapshot']['source'][$field] = $raw;
              $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
              $service->assertStorylineActorSourcePin('actor', $pin);
            }
            else {
              $service->realizeStorylineNpcs(1, $storyline);
            }
            $this->fail('Invalid actor character data must fail.');
          }
          catch (\UnexpectedValueException $exception) {
            $this->assertSame('storyline_actor_source_field_invalid:actor:' . $field, $exception->getMessage());
          }
        }
        $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1")->fetchField());
      }
    }
  }

  public function testActorSourceAcceptsLegacyAbsentCharacterData(): void {
    foreach (['character_data', 'default_character_data'] as $field) {
      foreach ([NULL, ''] as $raw) {
        [$service, $db, $storyline] = $this->pinnedActorFixture();
        $db->update('dc_campaign_characters')->fields([$field => $raw])->condition('id', 42)->execute();
        $pin = $service->describeStorylineActorSource('actor');
        $this->assertSame($raw, $pin['snapshot']['source'][$field]);
        $service->assertStorylineActorSourcePin('actor', $pin);
        unset($pin['snapshot']['source'][$field]);
        $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        $service->assertStorylineActorSourcePin('actor', $pin);
        $service->realizeStorylineNpcs(1, $storyline);
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
      }
    }
  }

  public function testActorRealizationRejectsCapturedLibraryStateWithRealizationMarker(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $pin = $service->describeStorylineActorSource('actor');
    $pin['snapshot']['source']['state_data'] = '{"storyline_actor_source_hash":"' . str_repeat('a', 64) . '"}';
    $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    $transaction = $db->startTransaction();
    $this->expectExceptionMessage('storyline_actor_library_source_binding_invalid:actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testActorRealizationRejectsCollationEquivalentRuntimeIdentity(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture(TRUE);
    $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'instance_id' => 'NPC_ACTOR', 'type' => 'npc',
      'state_data' => '{"content_id":"actor"}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_instance_identity_mismatch:npc_actor');
    $service->realizeStorylineNpcs(1, $storyline);
  }

  public function testActorRealizationRejectsAmbiguousRuntimeIdentity(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture(TRUE);
    foreach (['npc_actor', 'NPC_ACTOR'] as $instance_id) {
      $db->insert('dc_campaign_characters')->fields([
        'campaign_id' => 1, 'instance_id' => $instance_id, 'type' => 'npc',
        'state_data' => '{"content_id":"actor"}',
      ])->execute();
    }
    $this->expectExceptionMessage('storyline_actor_instance_ambiguous:npc_actor');
    $service->realizeStorylineNpcs(1, $storyline);
  }

  public function testPinnedActorRealizationUsesCapturedSourceAndChecksReuse(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $db->update('dc_campaign_characters')->fields([
      'character_data' => '{"sheet":"changed"}',
      'state_data' => '{"stats":{"currentHp":9}}',
    ])->condition('id', 42)->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]));
    $created = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->condition('instance_id', 'npc_actor')->execute()->fetchAssoc();
    $this->assertSame('{"sheet":"first"}', $created['character_data']);
    $state = json_decode($created['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(4, $state['stats']['currentHp']);
    $this->assertSame($pin['snapshot_hash'], $state['storyline_actor_source_hash']);
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]));
    $new_pin = $service->describeStorylineActorSource('actor');
    $this->expectExceptionMessage('storyline_actor_source_reuse_unverified:actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $new_pin]);
  }

  /**
   * Legacy realization cannot reuse a bound or marked actor without a pin.
   *
   * @dataProvider unpinnedActorReuseCases
   */
  public function testUnpinnedActorReuseRejectsBoundOrMarkedActor(string $condition): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    $actor = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    if ($condition === 'binding_only') {
      $state = json_decode($actor['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      unset($state['storyline_actor_source_hash']);
      $db->update('dc_campaign_characters')->fields([
        'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
      ])->condition('id', $actor['id'])->execute();
    }
    elseif ($condition === 'marker_only') {
      $db->delete('dc_storyline_actor_source_bindings')
        ->condition('campaign_character_id', $actor['id'])->execute();
    }
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $actor['id'])->execute()->fetchAssoc();
    try {
      $service->realizeStorylineNpcs(1, $storyline);
      $this->fail('Unpinned realization must not reuse a bound or marked actor.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_source_reuse_unverified:actor', $exception->getMessage());
    }
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $actor['id'])->execute()->fetchAssoc();
    $this->assertSame($before, $after);
  }

  /**
   * Binding and marker combinations that must reject unpinned reuse.
   */
  public static function unpinnedActorReuseCases(): array {
    return [['bound'], ['binding_only'], ['marker_only']];
  }

  /**
   * Unbound legacy actors can still be reused by unpinned storylines.
   */
  public function testUnpinnedActorReuseAllowsUnboundLegacyActor(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1,
      'instance_id' => 'npc_actor',
      'type' => 'npc',
      'state_data' => '{"content_id":"actor"}',
    ])->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline));
  }

  /**
   * Asset realization must preflight before writing room or item state.
   */
  public function testAssetRealizationRejectsBoundCampaignBeforeWrites(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    $this->assertSame(
      ['dungeons' => 0, 'rooms' => 0, 'items' => 0],
      $service->realizeStorylineAssets(2, []),
    );
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('storyline_actor_inventory_composition_unavailable:');
    $service->realizeStorylineAssets(1, []);
  }

  public function testFollowerCloneRejectsBoundAndStaleActorsWithoutChangingThem(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    foreach ([4, 5] as $campaign_id) {
      $db->insert('dc_campaigns')->fields(['id' => $campaign_id])->execute();
    }
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $bound = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 60, 'campaign_id' => 2, 'instance_id' => $bound['instance_id'], 'type' => 'npc',
      'state_data' => '{}', 'character_data' => '{"sheet":"follower"}',
    ])->execute();
    $source = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 60)->execute()->fetchAssoc();
    $clone = $this->followerClone($db);
    foreach ([[4, $bound], [1, $source]] as [$campaign_id, $row]) {
      try {
        $clone($campaign_id, $row);
        $this->fail('A bound actor must not be copied or replaced.');
      }
      catch (\DomainException $exception) {
        $this->assertStringStartsWith('storyline_follower_clone_binding_unsupported:', $exception->getMessage());
      }
    }
    $this->assertSame($bound, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $bound['id'])->execute()->fetchAssoc());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 4')->fetchField());

    $db->update('dc_campaign_characters')->fields(['state_data' => '{"storyline_actor_source_hash":"forged"}'])->condition('id', 60)->execute();
    try {
      $clone(5, $source);
      $this->fail('A stale source must not be copied.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_follower_clone_source_changed:60', $exception->getMessage());
    }
    $source = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 60)->execute()->fetchAssoc();
    try {
      $clone(5, $source);
      $this->fail('An unverified source marker must not be copied.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_follower_clone_binding_unsupported:60', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 5')->fetchField());
  }

  public function testFollowerCloneRejectsCollationEquivalentAndAmbiguousTargets(): void {
    [, $db] = $this->pinnedActorFixture(TRUE);
    $db->insert('dc_campaigns')->fields(['id' => 3])->execute();
    foreach ([[60, 2, 'follower'], [61, 3, 'FOLLOWER']] as [$id, $campaign, $instance]) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => $campaign, 'instance_id' => $instance,
        'name' => 'Before', 'state_data' => '{}',
      ])->execute();
    }
    $source = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 60)->execute()->fetchAssoc();
    $clone = $this->followerClone($db);
    try {
      $clone(3, $source);
      $this->fail('A differently spelled target must not be overwritten.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_follower_clone_target_identity_mismatch:follower', $exception->getMessage());
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 62, 'campaign_id' => 3, 'instance_id' => 'follower', 'name' => 'Other', 'state_data' => '{}',
    ])->execute();
    try {
      $clone(3, $source);
      $this->fail('An ambiguous target must not be overwritten.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_follower_clone_target_ambiguous:follower', $exception->getMessage());
    }
    $this->assertSame(['Before', 'Other'], $db->query('SELECT name FROM {dc_campaign_characters} WHERE campaign_id = 3 ORDER BY id')->fetchCol());
  }

  private function followerClone(SqliteConnection $db): \Closure {
    $resolver = new class(
      $db,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FollowerSubsystemService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class),
    ) extends \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService {
      public function cloneRow(int $campaign_id, array $row): int {
        $transaction = $this->database->startTransaction();
        try {
          return $this->upsertFollowerCloneRow($campaign_id, $row, 42, 123);
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
      }
    };
    return $resolver->cloneRow(...);
  }

  public function testRuntimeUpsertRejectsBoundTargetsAndSourceActors(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $bound = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 1)->execute()->fetchObject();
    $library = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 42)->execute()->fetchObject();
    $manager = $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class);
    $manager->method('resolveHotColumnsForRecord')->willThrowException(new \RuntimeException('hot_columns_called'));
    $followers = $this->createMock(\Drupal\dungeoncrawler_content\Service\FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')
      ->willReturnCallback(static fn(array $data): array => ['character_data' => $data]);
    $resolver = new \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService(
      $db,
      $manager,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $followers,
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class),
    );
    try {
      $resolver->upsertRuntimeRecord(1, $library, $library);
      $this->fail('A target campaign with a bound actor must not be changed.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $bound->id, $exception->getMessage());
    }
    try {
      $resolver->upsertRuntimeRecord(2, $bound, $library);
      $this->fail('A bound source actor must not be copied.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_runtime_actor_source_composition_unavailable:' . $bound->id, $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 2')->fetchField());
    $forged = clone $library;
    $forged->character_data = '{"storyline_actor_source_hash":"forged"}';
    try {
      $resolver->upsertRuntimeRecord(2, $forged, $forged);
      $this->fail('Character data must not inject a source marker into runtime state.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_binding_marker_write_forbidden', $exception->getMessage());
    }
    $this->expectExceptionMessage('hot_columns_called');
    $resolver->upsertRuntimeRecord(2, $library, $library);
  }

  public function testActorCommandsRejectBoundActorEvenWithoutMarker(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', $row['id'])->execute();
    $row['state_data'] = '{}';
    $db->query('CREATE TABLE {dc_actor_command_receipts} (principal_uid INTEGER, command_id TEXT, request_hash TEXT, receipt TEXT)');
    $converter = $this->createMock(\Drupal\dungeoncrawler_content\Service\ActorDocumentConverter::class);
    $converter->method('convertRow')->willThrowException(new \RuntimeException('converter_called'));
    $processor = new \Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor(
      $db,
      new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator(),
      $converter,
      $this->createMock(StateValidationService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(\Drupal\Component\Uuid\UuidInterface::class),
    );
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(1);
    $principal->method('hasPermission')->willReturn(TRUE);
    $command = [
      'contract_version' => 'actor-command-v1',
      'command_id' => '11111111-1111-4111-8111-111111111111',
      'target' => ['scope' => 'campaign_instance', 'actor_uuid' => $row['uuid'], 'campaign_id' => 1],
      'type' => 'actor.narrative.patch',
      'base_revision' => 0,
      'payload' => ['operations' => [['op' => 'set', 'path' => '/narrative/description', 'value' => 'Changed']]],
    ];
    foreach (['actor.narrative.patch', 'actor.build.apply_choices'] as $type) {
      $command['type'] = $type;
      if ($type === 'actor.build.apply_choices') {
        $command['payload'] = ['choices' => ['class' => 'fighter']];
      }
      foreach (['preview', 'execute'] as $operation) {
        $receipt = $processor->$operation($command, $principal);
        $this->assertFalse($receipt['committed']);
        $this->assertSame('storyline_actor_composition_unavailable', $receipt['code']);
      }
    }
    $this->assertSame($row, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $row['id'])->execute()->fetchAssoc());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_command_receipts}')->fetchField());

    $command['type'] = 'actor.narrative.patch';
    $command['payload'] = ['operations' => [['op' => 'set', 'path' => '/narrative/description', 'value' => 'Changed']]];
    $command['target'] = ['scope' => 'template', 'actor_uuid' => $db->select('dc_campaign_characters', 'c')->fields('c', ['uuid'])->condition('id', 42)->execute()->fetchField()];
    $this->expectExceptionMessage('converter_called');
    $processor->preview($command, $principal);
  }

  public function testPreparedActorReplacementRejectsBoundActorEvenWithoutMarker(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', $row['id'])->execute();
    $row['state_data'] = '{}';
    $converter = $this->createMock(\Drupal\dungeoncrawler_content\Service\ActorDocumentConverter::class);
    $converter->method('convertRow')->willThrowException(new \RuntimeException('converter_called'));
    $processor = new \Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor(
      $db,
      new \Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator(),
      $converter,
      $this->createMock(StateValidationService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(\Drupal\Component\Uuid\UuidInterface::class),
    );
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('hasPermission')->willReturn(TRUE);
    try {
      $processor->commitPrepared($row['uuid'], (int) $row['version'], 'actor.template.import', ['name' => 'Changed'], $principal);
      $this->fail('A prepared write must not replace a bound actor.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_prepared_replacement_forbidden:' . $row['id'], $exception->getMessage());
    }
    $this->assertSame($row, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $row['id'])->execute()->fetchAssoc());

    $library = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 42)->execute()->fetchAssoc();
    $this->expectExceptionMessage('converter_called');
    $processor->commitPrepared($library['uuid'], (int) $library['version'], 'actor.template.import', ['name' => 'Changed'], $principal);
  }

  public function testNpcWritesRejectBoundActorsAndKeepUnboundOperationsWorking(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $db->query('CREATE TABLE {dc_actor_history} (campaign_character_id INTEGER, actor_type TEXT)');
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $bound = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', $bound['id'])->execute();
    $bound['state_data'] = '{}';
    $db->insert('dc_actor_history')->fields(['campaign_character_id' => $bound['id'], 'actor_type' => 'npc'])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 60, 'campaign_id' => 1, 'instance_id' => 'unbound', 'type' => 'npc',
      'name' => 'Before', 'role' => 'neutral', 'state_data' => '{}', 'character_data' => '{}',
    ])->execute();
    $npcs = new class(
      $db,
      $this->createMock(\Drupal\Core\Session\AccountInterface::class),
      $this->createMock(NpcSheetGenerationService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FactionGenerationService::class),
    ) extends \Drupal\dungeoncrawler_content\Service\NpcService {
      protected function validateCampaignAccess(int $campaign_id): void {}
    };
    foreach (['update' => 'storyline_actor_npc_replacement_forbidden:', 'delete' => 'storyline_actor_npc_deletion_forbidden:'] as $action => $error) {
      try {
        if ($action === 'update') {
          $npcs->updateNpc(1, (int) $bound['id'], ['name' => 'Changed']);
        }
        else {
          $npcs->deleteNpc(1, (int) $bound['id']);
        }
        $this->fail('A bound NPC must not be replaced or deleted.');
      }
      catch (\DomainException $exception) {
        $this->assertSame($error . $bound['id'], $exception->getMessage());
      }
    }
    $this->assertSame($bound, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $bound['id'])->execute()->fetchAssoc());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_history}')->fetchField());
    $this->assertSame('Changed', $npcs->updateNpc(1, 60, ['name' => 'Changed'])['name']);
    $npcs->deleteNpc(1, 60);
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE id = 60')->fetchField());
  }

  public function testCampaignDespawnRejectsBoundOrAmbiguousEntities(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture(TRUE);
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $bound = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 1)->execute()->fetchAssoc();
    $db->update('dc_campaign_characters')->fields(['state_data' => '{}'])->condition('id', $bound['id'])->execute();
    $access = $this->createMock(\Drupal\dungeoncrawler_content\Access\CampaignAccessCheck::class);
    $access->method('access')->willReturn(\Drupal\Core\Access\AccessResult::allowed());
    $controller = new \Drupal\dungeoncrawler_content\Controller\CampaignEntityController(
      $db,
      $access,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\HazardService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore::class),
      $this->createMock(\Drupal\Core\Session\AccountInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\NativeHexMovementService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\RoomStateService::class),
    );
    $this->assertSame(409, $controller->despawnEntity(1, 'npc_actor')->getStatusCode());
    $this->assertSame(409, $controller->despawnEntity(1, 'NPC_ACTOR')->getStatusCode());
    $db->insert('dc_campaign_characters')->fields([
      'id' => 60, 'campaign_id' => 1, 'instance_id' => 'NPC_ACTOR', 'state_data' => '{}',
    ])->execute();
    $this->assertSame(409, $controller->despawnEntity(1, 'npc_actor')->getStatusCode());
    $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
    $db->delete('dc_campaign_characters')->condition('id', 60)->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 61, 'campaign_id' => 1, 'instance_id' => 'unbound', 'state_data' => '{}',
    ])->execute();
    $this->assertSame(200, $controller->despawnEntity(1, 'unbound')->getStatusCode());
    $this->assertSame(404, $controller->despawnEntity(1, 'unbound')->getStatusCode());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE id = :id', [':id' => $bound['id']])->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_actor_source_bindings}')->fetchField());
  }

  public function testCampaignMovementRejectsForgedActorSourceMarkers(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture(TRUE);
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 60, 'campaign_id' => 1, 'instance_id' => 'unbound', 'type' => 'npc', 'state_data' => '{}',
    ])->execute();
    $access = $this->createMock(\Drupal\dungeoncrawler_content\Access\CampaignAccessCheck::class);
    $access->method('access')->willReturn(\Drupal\Core\Access\AccessResult::allowed());
    $account = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $account->method('id')->willReturn('1');
    $account->method('hasPermission')->willReturn(TRUE);
    $controller = new \Drupal\dungeoncrawler_content\Controller\CampaignEntityController(
      $db,
      $access,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\HazardService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore::class),
      $account,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\NativeHexMovementService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\RoomStateService::class),
    );
    $request = static fn(array $state): \Symfony\Component\HttpFoundation\Request => new \Symfony\Component\HttpFoundation\Request(
      [], [], [], [], [], [], json_encode(['locationType' => 'dungeon', 'locationRef' => 'other', 'stateData' => $state], JSON_THROW_ON_ERROR),
    );
    foreach ([
      ['content_id' => 'different'],
      ['_spawn' => ['room_id' => 'forged']],
      ['_campaign_identity' => ['explicit_clone' => TRUE]],
      ['source_canonical_actor_id' => 'different'],
    ] as $identity_change) {
      $this->assertSame(409, $controller->moveEntity(1, 'npc_actor', $request($identity_change))->getStatusCode());
    }
    $forged = str_repeat('a', 64);
    $this->assertSame(500, $controller->moveEntity(1, 'npc_actor', $request(['storyline_actor_source_hash' => $forged]))->getStatusCode());
    $this->assertSame(500, $controller->moveEntity(1, 'unbound', $request(['storyline_actor_source_hash' => $forged]))->getStatusCode());
    $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 60')->fetchField());
    $this->assertSame(409, $controller->moveEntity(1, 'NPC_ACTOR', $request([]))->getStatusCode());
    $response = $controller->moveEntity(1, 'npc_actor', $request(['storyline_actor_source_hash' => $pin['snapshot_hash']]));
    $this->assertSame(200, $response->getStatusCode());
    $state = json_decode($db->query("SELECT state_data FROM {dc_campaign_characters} WHERE instance_id = 'npc_actor'")->fetchField(), TRUE);
    $this->assertSame($pin['snapshot_hash'], $state['storyline_actor_source_hash']);
    $spawn = new \Symfony\Component\HttpFoundation\Request([], [], [], [], [], [], json_encode([
      'type' => 'npc', 'instanceId' => 'forged', 'locationType' => 'dungeon', 'locationRef' => 'other',
      'stateData' => ['storyline_actor_source_hash' => $forged],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(400, $controller->spawnEntity(1, $spawn)->getStatusCode());
    $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_characters} WHERE instance_id = 'forged'")->fetchField());
  }

  public function testLibraryFollowerSynchronizationRollsBackAllWritesOnFailure(): void {
    [, $db] = $this->pinnedActorFixture();
    foreach ([60, 61] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => 0, 'instance_id' => 'follower-' . $id,
        'name' => 'Before', 'state_data' => '{}',
      ])->execute();
    }
    $followers = $this->createMock(\Drupal\dungeoncrawler_content\Service\FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')->willReturn([
      'updated' => TRUE, 'character_data' => ['sheet' => 'updated'],
    ]);
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $resolver = new class(
      $db,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $followers,
      $clock,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class),
    ) extends \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService {
      public bool $failSecond = TRUE;
      protected function extractFollowerCloneSignals(array $data): array {
        return ['instance_ids' => ['follower'], 'content_ids' => [], 'display_names' => [], 'roles' => []];
      }
      protected function loadSourceFollowerRowsForCanonicalLibraryClone(array $signals, int $owner_character_id): array {
        return [['id' => 60, 'campaign_id' => 0], ['id' => 61, 'campaign_id' => 0]];
      }
      protected function selectBestFollowerRowsAcrossCampaigns(array $rows, ?int $source_campaign_id = NULL): array {
        return $rows;
      }
      protected function upsertFollowerCloneRow(int $campaign_id, array $row, int $owner_id, int $now): int {
        $this->database->update('dc_campaign_characters')->fields(['name' => 'Changed'])
          ->condition('id', $row['id'])->execute();
        if ($this->failSecond && $row['id'] === 61) {
          throw new \RuntimeException('follower_clone_failed');
        }
        return $row['id'];
      }
    };
    try {
      $resolver->ensureCanonicalLibraryFollowerDataset(42);
      $this->fail('A failed follower clone must roll back the owner and earlier followers.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('follower_clone_failed', $exception->getMessage());
    }
    $this->assertSame('{"sheet":"first"}', $db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
    $this->assertSame(['Before', 'Before'], $db->query('SELECT name FROM {dc_campaign_characters} WHERE id IN (60, 61) ORDER BY id')->fetchCol());

    $resolver->failSecond = FALSE;
    $this->assertCount(2, $resolver->ensureCanonicalLibraryFollowerDataset(42));
    $this->assertSame(['Changed', 'Changed'], $db->query('SELECT name FROM {dc_campaign_characters} WHERE id IN (60, 61) ORDER BY id')->fetchCol());
    $this->assertSame(['sheet' => 'updated'], json_decode($db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField(), TRUE));
  }

  public function testLibraryFollowerSyncRejectsBoundSourceAndRollsBackOwner(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    unset($transaction);
    $bound_id = (int) $db->query('SELECT id FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField();
    $followers = $this->createMock(\Drupal\dungeoncrawler_content\Service\FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')->willReturn([
      'updated' => TRUE, 'character_data' => ['sheet' => 'updated'],
    ]);
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $resolver = new class(
      $db,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $followers,
      $clock,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class),
    ) extends \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService {
      public int $boundId;
      protected function extractFollowerCloneSignals(array $data): array {
        return ['instance_ids' => ['follower'], 'content_ids' => [], 'display_names' => [], 'roles' => []];
      }
      protected function loadSourceFollowerRowsForCanonicalLibraryClone(array $signals, int $owner_id): array {
        return $this->database->select('dc_campaign_characters', 'c')->fields('c')
          ->condition('id', $this->boundId)
          ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      }
      protected function selectBestFollowerRowsAcrossCampaigns(array $rows, ?int $source_campaign_id = NULL): array {
        return $rows;
      }
      protected function cloneCampaignCharacterPortraitLinks(int $source_campaign, int $source_id, int $target_campaign, int $target_id): void {}
    };
    $resolver->boundId = $bound_id;
    try {
      $resolver->ensureCanonicalLibraryFollowerDataset(42);
      $this->fail('A bound follower source must stop synchronization.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_follower_clone_binding_unsupported:' . $bound_id, $exception->getMessage());
    }
    $this->assertSame('{"sheet":"first"}', $db->query('SELECT character_data FROM {dc_campaign_characters} WHERE id = 42')->fetchField());
  }

  public function testCampaignRuntimeSelectionRollsBackWhenFollowerCloneFails(): void {
    [, $db] = $this->pinnedActorFixture();
    $db->update('dc_campaigns')->fields(['status' => 'before', 'changed' => 10])->condition('id', 1)->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 70, 'campaign_id' => 1, 'source_character_id' => 42, 'character_id' => 42,
      'instance_id' => 'pc-1-42', 'type' => 'pc', 'name' => 'Before',
      'state_data' => '{"campaignId":"1","instanceId":"pc-1-42"}', 'character_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 60, 'campaign_id' => 1, 'instance_id' => 'follower', 'name' => 'Before',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 72, 'campaign_id' => 2, 'uid' => 1, 'type' => 'pc',
      'instance_id' => 'pc-2-42', 'name' => 'Selected',
      'state_data' => '{}', 'character_data' => '{"sheet":"selected"}',
    ])->execute();
    $characters = $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class);
    $characters->method('resolveHotColumnsForRecord')->willReturn([
      'hp_current' => 1, 'hp_max' => 1, 'armor_class' => 10, 'experience_points' => 0,
    ]);
    $followers = $this->createMock(\Drupal\dungeoncrawler_content\Service\FollowerSubsystemService::class);
    $followers->method('backfillPersistedActorRecordsOnCharacterData')->willReturnCallback(
      static fn(array $data): array => ['character_data' => $data],
    );
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $resolver = new class(
      $db,
      $characters,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $followers,
      $clock,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class),
    ) extends \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService {
      public bool $failClone = TRUE;
      protected function resolveRuntimeLocationFields(int $campaign_id, ?array $existing, object $selected, array $context = []): array {
        return ['position_q' => 0, 'position_r' => 0, 'position_h3' => '', 'last_room_id' => '', 'location_type' => '', 'location_ref' => ''];
      }
      protected function cloneCampaignScopedFollowerDataset(int $source_campaign, int $source_owner, int $target_campaign, int $target_owner, int $owner): void {
        $this->database->update('dc_campaign_characters')->fields(['name' => 'Changed'])->condition('id', 60)->execute();
        if ($this->failClone) {
          throw new \RuntimeException('follower_clone_failed');
        }
      }
      protected function cloneCampaignCharacterPortraitLinks(int $source_campaign, int $source_id, int $target_campaign, int $target_id): void {}
    };
    $selected = (object) ['id' => 72, 'campaign_id' => 2, 'uid' => 1, 'name' => 'Selected', 'character_data' => '{"sheet":"selected"}'];
    $canonical = (object) ['id' => 42, 'campaign_id' => 0, 'uid' => 1, 'name' => 'Canonical', 'character_data' => '{}'];
    try {
      $resolver->upsertRuntimeRecord(1, $selected, $canonical);
      $this->fail('A failed follower clone must roll back campaign selection.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('follower_clone_failed', $exception->getMessage());
    }
    $this->assertSame('Before', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 70')->fetchField());
    $this->assertSame('Before', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 60')->fetchField());
    $this->assertSame('before', $db->query('SELECT status FROM {dc_campaigns} WHERE id = 1')->fetchField());

    $resolver->failClone = FALSE;
    $this->assertSame('Selected', $resolver->upsertRuntimeRecord(1, $selected, $canonical)['name']);
    $this->assertSame('Changed', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 60')->fetchField());
    $this->assertSame('ready', $db->query('SELECT status FROM {dc_campaigns} WHERE id = 1')->fetchField());
  }

  public function testCampaignSourceConversionRollsBackWhenLibraryFollowerSyncFails(): void {
    [, $db] = $this->pinnedActorFixture();
    $db->update('dc_campaign_characters')->fields(['level' => 1])->condition('id', 42)->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 70, 'campaign_id' => 1, 'source_character_id' => 42, 'character_id' => 42,
      'instance_id' => 'pc-1-42', 'name' => 'Guide', 'level' => 1,
      'character_data' => '{"name":"Guide","level":1}',
    ])->execute();
    $characters = $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class);
    $characters->method('canonicalizeCharacterData')->willReturn(['name' => 'Guide', 'level' => 1]);
    $characters->method('loadCharacter')->willReturn((object) ['id' => 42, 'campaign_id' => 0]);
    $resolver = new class(
      $db,
      $characters,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\InstitutionMembershipService::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\FollowerSubsystemService::class),
      $this->createMock(\Drupal\Component\Datetime\TimeInterface::class),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignMembershipService::class),
    ) extends \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService {
      public function loadRuntimeRecord(int $campaign_id, int $requested_id, ?int $canonical_id = NULL, array $fields = []): ?array {
        return $this->database->select('dc_campaign_characters', 'c')->fields('c')
          ->condition('id', 70)->execute()->fetchAssoc();
      }
      public function upsertRuntimeRecord(int $campaign_id, object $selected, object $canonical, array $context = []): ?array {
        $this->database->update('dc_campaign_characters')->fields(['name' => 'Changed'])->condition('id', 70)->execute();
        return ['id' => 70, 'instance_id' => 'pc-1-42'];
      }
      public function ensureCanonicalLibraryFollowerDataset(int $id, ?int $source_campaign_id = NULL): array {
        throw new \RuntimeException('follower_sync_failed');
      }
    };
    try {
      $resolver->ensureCanonicalSourceForCampaignCharacter(1, 70);
      $this->fail('A failed follower sync must roll back conversion.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('follower_sync_failed', $exception->getMessage());
    }
    $this->assertSame('Guide', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 70')->fetchField());
  }

  public function testWizardCanonicalSourceRollsBackWhenFollowerSyncFails(): void {
    [, $db] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 70, 'campaign_id' => 1, 'instance_id' => 'player', 'uid' => 1,
      'name' => 'Before', 'character_data' => '{"name":"Before"}',
    ])->execute();
    $characters = $this->createMock(\Drupal\dungeoncrawler_content\Service\CharacterManager::class);
    $characters->method('loadCharacter')->willReturnCallback(static function (int $id) use ($db): object {
      return (object) $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', $id)->execute()->fetchAssoc();
    });
    $characters->method('canonicalizeCharacterData')->willReturn(['name' => 'Before', 'level' => 1]);
    $characters->method('extractHotColumnsFromData')->willReturn([
      'hp_current' => 1, 'hp_max' => 1, 'armor_class' => 10, 'experience_points' => 0,
    ]);
    $resolver = $this->createMock(\Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService::class);
    $resolver->method('upsertRuntimeRecord')->willReturnCallback(static function () use ($db): array {
      $db->update('dc_campaign_characters')->fields(['name' => 'Changed'])->condition('id', 70)->execute();
      return ['id' => 70];
    });
    $resolver->method('ensureCanonicalLibraryFollowerDataset')->willThrowException(new \RuntimeException('follower_sync_failed'));
    $clock = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(123);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('library-uuid');
    $wizard = new \Drupal\dungeoncrawler_content\Service\CharacterWizardHardeningService(
      $characters, $db, $resolver, $clock, $uuid, $this->createMock(AccountProxyInterface::class),
    );
    try {
      $wizard->ensureCampaignCharacterHasCanonicalSource(70, 1);
      $this->fail('A failed follower sync must roll back wizard conversion.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('follower_sync_failed', $exception->getMessage());
    }
    $this->assertSame('Before', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 70')->fetchField());
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 0')->fetchField());
  }

  /**
   * A marker introduced after the seed read blocks bootstrap before insertion.
   */
  public function testInventoryBootstrapRechecksActorUnderTransaction(): void {
    [, $db] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 999,
      'campaign_id' => 1,
      'instance_id' => 'unbound',
      'type' => 'npc',
      'name' => 'Unbound',
      'state_data' => '{}',
    ])->execute();
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT)');
    $user = $this->createMock(AccountProxyInterface::class);
    $character = new class(
      $db,
      $user,
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {

      /**
       * Simulates an actor marker appearing after the seed is read.
       */
      public function getState(string $character_id, ?int $campaign_id = NULL, ?string $instance_id = NULL): array {
        $this->database->update('dc_campaign_characters')->fields([
          'state_data' => json_encode(['storyline_actor_source_hash' => str_repeat('a', 64)], JSON_THROW_ON_ERROR),
        ])->condition('id', $character_id)->execute();
        return ['inventory' => ['carried' => [['id' => 'torch', 'name' => 'Torch', 'type' => 'gear']]]];
      }

    };
    $inventory = new class($db, $user, $character) extends InventoryManagementService {

      /**
       * Exposes materialization for the test.
       */
      public function materializeTestInventory(): int {
        return $this->materializeCharacterInventoryInstancesFromState('999', 1);
      }

    };
    try {
      $character->assertStorylineInventoryCompositionReady('999', 1, TRUE);
      $this->fail('A locking guard requires a transaction.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_runtime_guard_transaction_required', $exception->getMessage());
    }
    try {
      $inventory->materializeTestInventory();
      $this->fail('The changed actor must not materialize inventory.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_hash_unverified:999', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertFalse($db->inTransaction());
  }

  /**
   * Currency writes must not erase a marker before checking the actor.
   *
   * @dataProvider markedCurrencyWrites
   */
  public function testMarkedActorBlocksCurrencyWrites(string $operation, int $marked_id): void {
    [, $db] = $this->pinnedActorFixture();
    foreach ([900, 901] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id,
        'campaign_id' => 1,
        'instance_id' => 'actor-' . $id,
        'type' => 'npc',
        'name' => 'Actor',
        'character_data' => '{"currency":{"gp":5}}',
        'state_data' => $id === $marked_id
          ? json_encode(['storyline_actor_source_hash' => str_repeat('a', 64)], JSON_THROW_ON_ERROR)
          : '{}',
      ])->execute();
    }
    $before = $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'character_data', 'state_data'])
      ->condition('id', [900, 901], 'IN')->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $user = $this->createMock(AccountProxyInterface::class);
    $character = new CharacterStateService(
      $db,
      $user,
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    );
    $inventory = new InventoryManagementService($db, $user, $character);
    try {
      if ($operation === 'purchase') {
        $inventory->purchaseItem('900', ['id' => 'torch', 'name' => 'Torch', 'type' => 'gear', 'price_gp' => 1], 'downtime', 1, 1);
      }
      else {
        $inventory->transferCurrencyTransaction(
          ['owner_id' => '900', 'owner_type' => 'character'],
          ['owner_id' => '901', 'owner_type' => 'character'],
          'gp', 1, 1,
        );
      }
      $this->fail('A marked actor must not be changed by a currency write.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_hash_unverified:' . $marked_id, $exception->getMessage());
    }
    $after = $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'character_data', 'state_data'])
      ->condition('id', [900, 901], 'IN')->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame($before, $after);
    $this->assertFalse($db->inTransaction());
  }

  /**
   * Marked source and destination actors, plus a marked purchaser.
   */
  public static function markedCurrencyWrites(): array {
    return [['purchase', 900], ['transfer', 900], ['transfer', 901]];
  }

  public function testPinnedActorEmptyDefaultsDoNotReadNewLibraryInventory(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $db->update('dc_campaign_characters')->fields([
      'default_character_data' => '{"inventory":{"carried":[{"id":"new-item","name":"New item"}]}}',
    ])->condition('id', 42)->execute();
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    $runtime = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();

    $user = $this->createMock(AccountProxyInterface::class);
    $character = new class(
      $db,
      $user,
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }
      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };
    $inventory = new InventoryManagementService($db, $user, $character);
    $state = $character->getState((string) $runtime['id'], 1);
    $this->assertSame([], $inventory->describeCharacterInventorySeed($state));
    foreach ([(string) $runtime['id'], '42'] as $reference) {
      try {
        $character->assertStorylineInventoryCompositionReady($reference, 1);
        $this->fail('A source-bound actor must not materialize uncomposed inventory.');
      }
      catch (\LogicException $exception) {
        $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
      }
    }
    try {
      $character->assertStorylineInventoryCompositionReady((string) $runtime['id'], 1, TRUE);
      $this->fail('A locked inventory guard must reject a bound actor.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    try {
      $inventory->getInventory((string) $runtime['id'], 'character', 1);
      $this->fail('A source-bound actor must not read inventory from current definitions.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    try {
      $inventory->addItemToInventory((string) $runtime['id'], 'character', [
        'id' => 'torch', 'name' => 'Torch', 'type' => 'gear',
      ], 'carried', 1, 1);
      $this->fail('A source-bound actor must not receive uncomposed items.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    $runtime_state = json_decode($runtime['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    unset($runtime_state['storyline_actor_source_hash']);
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($runtime_state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    try {
      $character->assertStorylineInventoryCompositionReady((string) $runtime['id'], 1);
      $this->fail('A missing state marker must not hide a durable actor binding.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['state_data' => $runtime['state_data']])
      ->condition('id', $runtime['id'])->execute();
    $runtime_state = json_decode($runtime['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $runtime_state['inventory'] = [
      'carried' => [['id' => 'torch', 'name' => 'Torch', 'type' => 'gear']],
    ];
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($runtime_state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    $materializer = new class($db, $user, $character) extends InventoryManagementService {

      /**
       * Exposes materialization for the test.
       */
      public function materializeTestInventory(string $id): int {
        return $this->materializeCharacterInventoryInstancesFromState($id, 1);
      }

    };
    try {
      $materializer->materializeTestInventory((string) $runtime['id']);
      $this->fail('A source-bound actor seed must not use current item definitions.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['state_data' => $runtime['state_data']])
      ->condition('id', $runtime['id'])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 999, 'campaign_id' => 1, 'instance_id' => 'unbound',
      'type' => 'npc', 'name' => 'Unbound', 'state_data' => '{}',
    ])->execute();
    $character->assertStorylineInventoryCompositionReady('999', 1);
    $character->assertStorylineInventoryCompositionReady('999', 1, TRUE);
    $this->addToAssertionCount(1);
    try {
      $inventory->removeItemFromInventory((string) $runtime['id'], 'character', 'item', 1, 1);
      $this->fail('A source-bound actor must not remove uncomposed items.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    try {
      $inventory->changeItemLocation((string) $runtime['id'], 'character', 'item', 'worn', 1);
      $this->fail('A source-bound actor must not change uncomposed items.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    foreach ([
      [(string) $runtime['id'], '999'],
      ['999', (string) $runtime['id']],
    ] as [$source, $destination]) {
      try {
        $inventory->transferItemTransaction(
          ['owner_id' => $source, 'owner_type' => 'character'],
          ['owner_id' => $destination, 'owner_type' => 'character'],
          'item', 1, 1,
        );
        $this->fail('Transfers involving a source-bound actor must fail before mutation.');
      }
      catch (\LogicException $exception) {
        $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
      }
    }
    try {
      $inventory->consumeItemTransaction(
        ['owner_id' => (string) $runtime['id'], 'owner_type' => 'character'],
        'item', 1, 1,
      );
      $this->fail('A source-bound actor must not consume uncomposed items.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    try {
      $inventory->validateTransferTransaction(
        ['owner_id' => '999', 'owner_type' => 'character'],
        ['owner_id' => (string) $runtime['id'], 'owner_type' => 'character'],
        'item', 1, 1,
      );
      $this->fail('Transfer validation must not hide an uncomposed source.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    try {
      $inventory->validateConsumeItemTransaction(
        ['owner_id' => (string) $runtime['id'], 'owner_type' => 'character'],
        'item', 1, 1,
      );
      $this->fail('Consume validation must not hide an uncomposed source.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:' . $runtime['id'], $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode(['storyline_actor_source_hash' => str_repeat('a', 64)], JSON_THROW_ON_ERROR),
    ])->condition('id', 999)->execute();
    try {
      $character->assertStorylineInventoryCompositionReady('999', 1);
      $this->fail('An orphaned source marker must not permit materialization.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_hash_unverified:999', $exception->getMessage());
    }
    $db->update('dc_campaign_characters')->fields(['state_data' => '[]'])
      ->condition('id', 999)->execute();
    try {
      $character->assertStorylineInventoryCompositionReady('999', 1);
      $this->fail('Invalid actor state must not permit materialization.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_inventory_state_invalid:999', $exception->getMessage());
    }
    try {
      $character->getState((string) $runtime['id'], 2);
      $this->fail('A bound actor must not be read in another campaign.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_actor_binding_scope_mismatch:' . $runtime['id'], $e->getMessage());
    }
    try {
      $character->setState((string) $runtime['id'], $state, NULL, 1, 'other-instance');
      $this->fail('A bound actor must not be written through another instance.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_actor_binding_scope_mismatch:' . $runtime['id'], $e->getMessage());
    }
    $by_source_id = $character->getState('42', 1);
    $this->assertSame([], $inventory->describeCharacterInventorySeed($by_source_id));
    $this->assertSame((string) $runtime['id'], $by_source_id['characterId']);
    $by_source_id['basicInfo']['name'] = 'Runtime only';
    $character->setState('42', $by_source_id, NULL, 1);
    $this->assertSame('{"sheet":"first"}', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['character_data'])->condition('id', 42)->execute()->fetchField());

    unset($state['storyline_actor_source_hash']);
    $saved = $character->setState((string) $runtime['id'], $state, NULL, 1);
    $this->assertSame($pin['snapshot_hash'], $saved['storyline_actor_source_hash']);
    $this->assertSame([], $inventory->describeCharacterInventorySeed($saved));

    $saved['storyline_actor_source_hash'] = str_repeat('a', 64);
    try {
      $character->setState((string) $runtime['id'], $saved, NULL, 1);
      $this->fail('Changing an actor source hash must fail.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertStringStartsWith('storyline_actor_source_hash_change_forbidden:', $e->getMessage());
    }

    $runtime = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $runtime['id'])->execute()->fetchAssoc();
    $character_data = json_decode($runtime['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('storyline_actor_source_hash', $character_data);
    $runtime_state = json_decode($runtime['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    unset($runtime_state['storyline_actor_source_hash']);
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($runtime_state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    $bound = $character->getState((string) $runtime['id'], 1);
    $this->assertSame([], $inventory->describeCharacterInventorySeed($bound));
    $bound = $character->setState((string) $runtime['id'], $bound, NULL, 1);
    $this->assertSame($pin['snapshot_hash'], $bound['storyline_actor_source_hash']);

    $other_id = $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'source_character_id' => 42, 'instance_id' => 'other-copy',
      'type' => 'npc', 'state_data' => '{}', 'character_data' => '{}',
    ])->execute();
    try {
      $character->getState('42', 1);
      $this->fail('An ambiguous source actor must not be hydrated.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_actor_source_runtime_ambiguous:42', $e->getMessage());
    }
    try {
      $character->setState('42', $bound, NULL, 1);
      $this->fail('An ambiguous source actor must not be written.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertSame('storyline_actor_source_runtime_ambiguous:42', $e->getMessage());
    }
    $explicit = $character->getState('42', 1, 'npc_actor');
    $this->assertSame((string) $runtime['id'], $explicit['characterId']);
    $this->assertSame((string) $runtime['id'], $character->setState('42', $explicit, NULL, 1, 'npc_actor')['characterId']);
    $db->delete('dc_campaign_characters')->condition('id', $other_id)->execute();

    $db->delete('dc_storyline_actor_source_bindings')
      ->condition('campaign_character_id', $runtime['id'])->execute();
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($runtime_state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    $legacy = $character->getState((string) $runtime['id'], 1);
    $this->assertSame([], $inventory->describeCharacterInventorySeed($legacy));
    $fresh_legacy_id = $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'source_character_id' => 42, 'instance_id' => 'fresh-legacy',
      'type' => 'npc', 'state_data' => '{}', 'character_data' => '{}',
    ])->execute();
    $fresh_legacy = $character->getState((string) $fresh_legacy_id, 1);
    $this->assertSame('new-item', $inventory->describeCharacterInventorySeed($fresh_legacy)[0]['item']['id']);
    $db->delete('dc_campaign_characters')->condition('id', $fresh_legacy_id)->execute();

    $legacy['storyline_actor_source_hash'] = $pin['snapshot_hash'];
    try {
      $character->setState((string) $runtime['id'], $legacy, NULL, 1);
      $this->fail('Adding an actor source hash through state replacement must fail.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertStringStartsWith('storyline_actor_source_hash_change_forbidden:', $e->getMessage());
    }

    $runtime_state['storyline_actor_source_hash'] = $pin['snapshot_hash'];
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($runtime_state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    try {
      $character->getState((string) $runtime['id'], 1);
      $this->fail('A state marker without a source binding must fail.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertStringStartsWith('storyline_actor_source_hash_unverified:', $e->getMessage());
    }

    $runtime_state['storyline_actor_source_hash'] = 'invalid';
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($runtime_state, JSON_THROW_ON_ERROR),
      'default_character_data' => '{"inventory":[]}',
    ])->condition('id', $runtime['id'])->execute();
    $this->expectExceptionMessage('storyline_actor_source_hash_invalid:');
    $character->getState((string) $runtime['id'], 1);
  }

  public function testPinnedActorReuseRequiresBindingNotMutableStateMarker(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    $runtime = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $state = json_decode($runtime['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    unset($state['storyline_actor_source_hash']);
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]));

    $state['storyline_actor_source_hash'] = str_repeat('a', 64);
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
      $this->fail('A conflicting runtime marker must fail.');
    }
    catch (\DomainException $e) {
      $this->assertSame('storyline_actor_source_reuse_unverified:actor', $e->getMessage());
    }

    $state['storyline_actor_source_hash'] = $pin['snapshot_hash'];
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    $db->delete('dc_storyline_actor_source_bindings')
      ->condition('campaign_character_id', $runtime['id'])->execute();
    $this->expectExceptionMessage('storyline_actor_source_reuse_unverified:actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testPinnedActorReuseRejectsChangedRuntimeIdentity(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    $db->update('dc_campaign_characters')->fields([
      'uuid' => '00000000-0000-0000-0000-000000000000',
    ])->condition('campaign_id', 1)->execute();
    $this->expectExceptionMessage('storyline_actor_binding_identity_invalid:');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testGeneratedSheetCannotReplaceBoundActorEvenWithoutStateMarker(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
    $runtime = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $state = json_decode($runtime['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    unset($state['storyline_actor_source_hash']);
    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
    ])->condition('id', $runtime['id'])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $sheet_service = new class($db, $logger) extends NpcSheetGenerationService {
      public function persistForTest(): void {
        $this->persistGeneratedSheet(1, 'actor', [], ['instance_id' => 'npc_actor']);
      }
    };
    try {
      $sheet_service->persistForTest();
      $this->fail('A generated sheet cannot replace a bound actor.');
    }
    catch (\DomainException $e) {
      $this->assertSame('storyline_actor_sheet_replacement_forbidden:npc_actor', $e->getMessage());
    }
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $runtime['id'])->execute()->fetchAssoc();
    $this->assertSame($runtime['character_data'], $after['character_data']);
    $this->assertSame($state, json_decode($after['state_data'], TRUE, 512, JSON_THROW_ON_ERROR));
  }

  public function testPinnedActorRealizationRejectsIncompleteAndTamperedInputsBeforeWriting(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], []);
      $this->fail('Missing actor pins must be rejected.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_pins_incomplete', $exception->getMessage());
    }
    $pin['snapshot']['source']['character_data'] = '{"sheet":"tampered"}';
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
      $this->fail('Tampered actor pins must be rejected.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_pin_integrity_invalid:actor', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
  }

  public function testPinnedActorRealizationRejectsIntegerToFloatTampering(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $pin['snapshot']['source']['hp_current'] = 1;
    $pin['snapshot_hash'] = hash('sha256', json_encode($pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    $pin['snapshot']['source']['hp_current'] = 1.0;
    $this->expectExceptionMessage('storyline_actor_source_pin_integrity_invalid:actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testPinnedActorRealizationValidatesDirectReferenceWithoutInventingRuntimeNpc(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 43, 'campaign_id' => 0, 'instance_id' => 'reference-only', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Reference only', 'state_data' => '{}',
    ])->execute();
    $storyline['storyline_data']['asset_references'] = [
      ['asset_type' => 'actor', 'asset_id' => 'reference-only'],
    ];
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
      $this->fail('A direct actor reference must be pinned.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_pins_incomplete', $exception->getMessage());
    }
    $pins = ['actor' => $pin, 'reference-only' => $service->describeStorylineActorSource('reference-only')];
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline, [], [], $pins));
    $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1 AND instance_id = 'npc_reference-only'")->fetchField());
  }

  public function testPinnedActorRealizationRejectsTamperedDirectReferenceBeforeWriting(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 43, 'campaign_id' => 0, 'instance_id' => 'reference-only', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Reference only', 'state_data' => '{}',
    ])->execute();
    $storyline['storyline_data']['asset_references'] = [
      ['asset_type' => 'actor', 'asset_id' => 'reference-only'],
    ];
    $transaction = $db->startTransaction();
    $pins = [
      'actor' => $service->describeStorylineActorSource('actor'),
      'reference-only' => $service->describeStorylineActorSource('reference-only'),
    ];
    $pins['reference-only']['snapshot']['source']['name'] = 'Tampered';
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], $pins);
      $this->fail('A tampered direct actor pin must be rejected.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_source_pin_integrity_invalid:reference-only', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
  }

  public function testPinnedActorRealizationRejectsSourceIdReassignedToAnotherActor(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $db->update('dc_campaign_characters')->fields(['instance_id' => 'different'])
      ->condition('id', 42)->execute();
    $this->expectExceptionMessage('storyline_actor_source_lineage_missing:actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testPinnedActorRealizationRejectsAmbiguousSourceLineage(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 43, 'campaign_id' => 0, 'instance_id' => 'actor', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Duplicate', 'state_data' => '{}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_source_ambiguous:actor');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testPinnedActorRealizationRejectsUnverifiedExplicitMapping(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('actor');
    $this->expectExceptionMessage('storyline_actor_source_mapping_unverified:actor');
    $service->realizeStorylineNpcs(1, $storyline, [
      'actor' => ['action' => 'map', 'runtime_instance_id' => 'someone-else'],
    ], [], ['actor' => $pin]);
  }

  public function testPinnedActorRealizationRequiresTransaction(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $pin = $service->describeStorylineActorSource('actor');
    $this->expectExceptionMessage('storyline_actor_source_transaction_required');
    $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
  }

  public function testPinnedActorRealizationRollsBackOnLaterConflict(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 43, 'campaign_id' => 0, 'instance_id' => 'other', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Other', 'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'instance_id' => 'npc_other', 'type' => 'pc',
      'state_data' => '{"content_id":"someone-else"}',
    ])->execute();
    $storyline['storyline_data']['contacts'][] = [
      'entity_type' => 'campaign_npc', 'entity_id' => 'other', 'display_name' => 'Other',
    ];
    $pins = [
      'actor' => $service->describeStorylineActorSource('actor'),
      'other' => $service->describeStorylineActorSource('other'),
    ];
    $transaction = $db->startTransaction();
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], $pins);
      $this->fail('A conflicting runtime actor must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('Storyline actor realization conflict', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1 AND instance_id = 'npc_actor'")->fetchField());
    $this->assertSame(1, (int) $db->query("SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1 AND instance_id = 'npc_other'")->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_actor_source_bindings}')->fetchField());
  }

  /**
   * @dataProvider invalidActorBindingInsertProvider
   */
  public function testPinnedActorRealizationRejectsUnpersistedOrAlteredBinding(string $trigger): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $pin = $service->describeStorylineActorSource('actor');
    $db->getClientConnection()->exec($trigger);
    $transaction = $db->startTransaction();
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
      $this->fail('An ignored or changed binding must not produce an actor.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_actor_binding_write_invalid:', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_actor_source_bindings}')->fetchField());
  }

  public static function invalidActorBindingInsertProvider(): array {
    return [
      'ignored' => ["CREATE TRIGGER ignore_actor_binding BEFORE INSERT ON dc_storyline_actor_source_bindings BEGIN SELECT RAISE(IGNORE); END"],
      'altered source' => ["CREATE TRIGGER alter_actor_binding AFTER INSERT ON dc_storyline_actor_source_bindings BEGIN UPDATE dc_storyline_actor_source_bindings SET source_hash = '" . str_repeat('a', 64) . "' WHERE campaign_character_id = NEW.campaign_character_id; END"],
      'altered owner' => ["CREATE TRIGGER alter_actor_binding AFTER INSERT ON dc_storyline_actor_source_bindings BEGIN UPDATE dc_storyline_actor_source_bindings SET actor_id = 'other' WHERE campaign_character_id = NEW.campaign_character_id; END"],
    ];
  }

  /**
   * @dataProvider invalidActorRealizationInsertProvider
   */
  public function testPinnedActorRealizationRejectsAlteredActorWrite(string $trigger): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $pin = $service->describeStorylineActorSource('actor');
    $db->getClientConnection()->exec($trigger);
    $transaction = $db->startTransaction();
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], ['actor' => $pin]);
      $this->fail('An ignored or changed actor must not be bound.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertStringStartsWith('storyline_actor_realization_write_invalid:', $exception->getMessage());
      $transaction->rollBack();
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_storyline_actor_source_bindings}')->fetchField());
  }

  public static function invalidActorRealizationInsertProvider(): array {
    return [
      'ignored' => ["CREATE TRIGGER ignore_runtime_actor BEFORE INSERT ON dc_campaign_characters WHEN NEW.campaign_id = 1 BEGIN SELECT RAISE(IGNORE); END"],
      'altered state' => ["CREATE TRIGGER alter_runtime_actor AFTER INSERT ON dc_campaign_characters WHEN NEW.campaign_id = 1 BEGIN UPDATE dc_campaign_characters SET state_data = '{}' WHERE id = NEW.id; END"],
      'altered sheet' => ["CREATE TRIGGER alter_runtime_actor AFTER INSERT ON dc_campaign_characters WHEN NEW.campaign_id = 1 BEGIN UPDATE dc_campaign_characters SET character_data = '{}' WHERE id = NEW.id; END"],
    ];
  }

  private function pinnedActorFixture(bool $case_insensitive = FALSE): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY, status TEXT, changed INTEGER)');
    $db->insert('dc_campaigns')->fields(['id' => 1])->execute();
    $db->query('CREATE TABLE {dc_campaign_characters} (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      uuid TEXT DEFAULT (lower(hex(randomblob(4)) || \'-\' || hex(randomblob(2)) || \'-\' || hex(randomblob(2)) || \'-\' || hex(randomblob(2)) || \'-\' || hex(randomblob(6)))),
      campaign_id INTEGER, character_id INTEGER, source_character_id INTEGER,
      instance_id TEXT' . ($case_insensitive ? ' COLLATE NOCASE' : '') . ', type TEXT, status INTEGER, lifecycle_state TEXT, name TEXT, role TEXT,
      level INTEGER, ancestry TEXT, class TEXT, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER,
      experience_points INTEGER, position_q INTEGER, position_r INTEGER, position_h3 TEXT, last_room_id TEXT,
      character_data TEXT, state_data TEXT, uid INTEGER, location_type TEXT, location_ref TEXT, is_active INTEGER,
      joined INTEGER, updated INTEGER, changed INTEGER, created INTEGER, version INTEGER,
      default_character_data TEXT, default_locations TEXT, portrait TEXT
    )');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (
      campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT UNIQUE, campaign_id INTEGER,
      instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT
    )');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 42, 'campaign_id' => 0, 'instance_id' => 'actor', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'library', 'name' => 'Guide', 'role' => 'neutral',
      'character_data' => '{"sheet":"first"}', 'state_data' => '{"stats":{"currentHp":4}}',
    ])->execute();
    $storyline = ['storyline_data' => ['contacts' => [[
      'entity_type' => 'campaign_npc', 'entity_id' => 'actor', 'display_name' => 'Guide',
    ]]]];
    $commands = $this->createMock(\Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor::class);
    $commands->method('createPrepared')->willReturnCallback(static function (string $type, array $fields) use ($db): array {
      if ($type !== 'actor.campaign.instantiate') {
        throw new \LogicException('unexpected_actor_command:' . $type);
      }
      $id = (int) $db->insert('dc_campaign_characters')->fields($fields + [
        'character_id' => (int) ($fields['source_character_id'] ?? 0),
        'uid' => 0, 'version' => 0, 'created' => time(), 'changed' => time(),
      ])->execute();
      return ['actor_row_id' => $id];
    });
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(1);
    return [new StorylineRealizationService($db, NULL, NULL, $commands, $principal), $db, $storyline];
  }

  public function testAuthoredAssetManifestResolvesReferencesRegardlessOfOrder(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $manifest = $service->describeStorylineAssets(['template_data' => [
      'metadata' => ['storyline_builder' => [], 'generated_outline' => ['entry_point' => []]],
      'asset_references' => [
        ['asset_type' => 'location', 'asset_id' => 'narrative-location'],
        ['asset_type' => 'room', 'asset_id' => 'room'],
        ['asset_type' => 'dungeon', 'asset_id' => 'first'],
        ['asset_type' => 'dungeon', 'asset_id' => 'second'],
        ['asset_type' => 'room', 'asset_id' => 'room', 'asset_role' => 'scene-room', 'link_data' => ['dungeon_id' => 'second']],
        ['asset_type' => 'room', 'asset_id' => 'room', 'asset_role' => 'scene-room'],
      ],
    ]]);
    $this->assertSame(['first', 'second'], array_column($manifest['dungeons'], 'dungeon_id'));
    $this->assertSame('second', $manifest['rooms'][0]['dungeon_id']);
    $this->assertSame(['room'], $manifest['dungeons'][1]['room_ids']);
    $this->assertSame([['location_id' => 'narrative-location']], $manifest['locations']);
  }

  public function testDistrictReferencesAndPrimaryEntryUsePublishedStorylineScopes(): void {
    $definition = [
      'metadata' => ['generated_outline' => ['entry_point' => ['primary_dungeon_id' => 'primary']]],
      'asset_references' => [['asset_type' => 'dungeon', 'asset_id' => 'primary']],
      'chapters' => [[
        'chapter_id' => 'chapter',
        'asset_references' => [['asset_type' => 'dungeon', 'asset_id' => 'chapter-district']],
        'scenes' => [['scene_id' => 'scene', 'asset_references' => [['asset_type' => 'dungeon', 'asset_id' => 'scene-district']]]],
      ]],
    ];
    $this->assertSame('primary', StorylineRealizationService::primaryEntryDungeonId($definition));
    $this->assertSame(
      ['primary', 'chapter-district', 'scene-district'],
      array_column(StorylineRealizationService::collectStorylineAssetReferences($definition, ['dungeon']), 'asset_id')
    );
    $manager = $this->getMockBuilder(\Drupal\dungeoncrawler_content\Service\StorylineManagerService::class)
      ->disableOriginalConstructor()->onlyMethods([])->getMock();
    $this->assertSame(['chapter-district', 'primary', 'scene-district'], $manager->extractReferencedDungeonIds($definition));
  }

  public function testAuthoredAssetManifestRejectsConflictingRoomBindings(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $this->expectExceptionMessage('room room is assigned to multiple dungeons (first and second)');
    $service->describeStorylineAssets(['template_data' => [
      'metadata' => ['storyline_builder' => []],
      'asset_references' => [
        ['asset_type' => 'dungeon', 'asset_id' => 'first'],
        ['asset_type' => 'dungeon', 'asset_id' => 'second'],
        ['asset_type' => 'room', 'asset_id' => 'room', 'asset_role' => 'one', 'link_data' => ['dungeon_id' => 'first']],
        ['asset_type' => 'room', 'asset_id' => 'room', 'asset_role' => 'two', 'link_data' => ['dungeon_id' => 'second']],
      ],
    ]]);
  }

  public function testDuplicateReferenceRejectsConflictingSiteIdentity(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $this->expectExceptionMessage('conflicting dungeon_id on reference room room');
    $service->describeStorylineAssets(['template_data' => [
      'metadata' => ['storyline_builder' => []],
      'asset_references' => [
        ['asset_type' => 'room', 'asset_id' => 'room', 'asset_role' => 'entry', 'link_data' => ['dungeon_id' => 'first']],
        ['asset_type' => 'room', 'asset_id' => 'room', 'asset_role' => 'entry', 'link_data' => ['dungeon_id' => 'second']],
      ],
    ]]);
  }

  public function testAuthoredRoomWithMultipleSitesRequiresAnExplicitBinding(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $this->expectExceptionMessage('room room cannot be assigned to exactly one declared dungeon');
    $service->describeStorylineAssets(['template_data' => [
      'metadata' => ['storyline_builder' => []],
      'asset_references' => [
        ['asset_type' => 'dungeon', 'asset_id' => 'first'],
        ['asset_type' => 'dungeon', 'asset_id' => 'second'],
        ['asset_type' => 'room', 'asset_id' => 'room'],
      ],
    ]]);
  }

  public function testGeneratedStorylineStillRequiresDungeonOutlines(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $this->expectExceptionMessage('generated_outline.dungeons is required');
    $service->describeStorylineAssets(['template_data' => [
      'metadata' => ['generated_outline' => ['entry_dungeon' => ['dungeon_id' => 'site']]],
    ]]);
  }

  public function testAssetManifestIncludesQuestReferencesAcrossStoryScopes(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $manifest = $service->describeStorylineAssets(['template_data' => [
      'metadata' => ['storyline_builder' => [], 'generated_outline' => ['entry_point' => ['primary_quest_id' => 'entry']]],
      'chapters' => [['quest_ids' => ['chapter'], 'scenes' => [['quest_ids' => ['scene', 'chapter']]]]],
      'questline' => [
        'primary_quest_id' => 'primary',
        'ordered_quest_ids' => ['ordered'],
        'quest_nodes' => [['quest_id' => 'node', 'unlocks_after' => ['previous'], 'unlocks_to' => ['next'], 'choices' => [['target_quest_id' => 'branch']]]],
        'storyline_choices' => [['target_quest_id' => 'global']],
      ],
    ]]);
    $this->assertSame(
      ['chapter', 'scene', 'primary', 'ordered', 'node', 'previous', 'next', 'global', 'branch', 'entry'],
      array_column($manifest['quests'], 'quest_id')
    );
  }

  public function testAssetManifestRecognizesDirectActorReferenceVariants(): void {
    $service = new StorylineRealizationService($this->createMock(Connection::class));
    $definition = [
      'metadata' => ['storyline_builder' => []],
      'asset_references' => [
        ['asset_type' => 'actor', 'asset_id' => 'first'],
        ['asset_type' => 'npc_template', 'asset_id' => 'second'],
      ],
    ];
    $manifest = $service->describeStorylineAssets($definition);
    $this->assertSame(['first', 'second'], array_column($manifest['actors'], 'entity_ref'));
    $this->assertSame([], $service->describeStorylineReferenceIdentities($definition));
  }

  public function testDirectNpcReferenceCreatesAndReusesCampaignActor(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $storyline = ['storyline_data' => [
      'asset_references' => [['asset_type' => 'actor', 'asset_id' => 'actor']],
    ]];
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline));
    $actor = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('npc_actor', $actor['instance_id']);
    $this->assertSame('Guide', $actor['name']);
    $this->assertSame(42, (int) $actor['source_character_id']);
    $state = json_decode($actor['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(4, $state['stats']['currentHp']);
    $state['stats']['currentHp'] = 1;
    $db->update('dc_campaign_characters')
      ->fields(['state_data' => json_encode($state, JSON_THROW_ON_ERROR)])
      ->condition('id', $actor['id'])->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline));
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
    $stored = $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = :id', [':id' => $actor['id']])->fetchField();
    $this->assertSame(1, json_decode($stored, TRUE, 512, JSON_THROW_ON_ERROR)['stats']['currentHp']);
  }

  public function testDirectReferenceDoesNotInventMissingActor(): void {
    [$service] = $this->pinnedActorFixture();
    $this->expectExceptionMessage('storyline_actor_source_missing:missing');
    $service->realizeStorylineNpcs(1, ['storyline_data' => [
      'asset_references' => [['asset_type' => 'actor', 'asset_id' => 'missing']],
    ]]);
  }

  public function testDirectReferenceReusesCampaignActorRegardlessOfType(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $db->update('dc_campaign_characters')->fields(['type' => 'pc'])->condition('id', 42)->execute();
    $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'instance_id' => 'npc_actor', 'type' => 'pc',
      'state_data' => '{"content_id":"actor","stats":{"currentHp":1}}',
    ])->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, ['storyline_data' => [
      'asset_references' => [['asset_type' => 'character', 'asset_id' => 'actor']],
    ]]));
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('pc', $row['type']);
    $this->assertSame('{"content_id":"actor","stats":{"currentHp":1}}', $row['state_data']);
  }

  public function testNewPlayerActorRetainsItsSourceType(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $db->update('dc_campaign_characters')->fields(['type' => 'pc'])->condition('id', 42)->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, ['storyline_data' => [
      'asset_references' => [['asset_type' => 'actor', 'asset_id' => 'actor']],
    ]]));
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('pc', $row['type']);
    $this->assertSame('campaign_runtime', $row['lifecycle_state']);
    $this->assertSame(42, (int) $row['source_character_id']);
  }

  public function testPublishedDirectReferenceReusesActorRegardlessOfType(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $db->query('CREATE TABLE {dc_canonical_actor_publications} (actor_id TEXT, version TEXT, source_data TEXT)');
    $db->insert('dc_canonical_actor_publications')->fields([
      'actor_id' => 'actor', 'version' => '1', 'source_data' => '{"type":"pc"}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'instance_id' => 'npc_actor', 'type' => 'npc',
      'state_data' => '{"content_id":"actor"}',
    ])->execute();
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, ['storyline_data' => [
      'metadata' => [
        'actor_capture_contract' => 'published-v1',
        'actor_source_captures' => [['actor_id' => 'actor', 'version' => '1']],
      ],
      'asset_references' => [['asset_type' => 'actor', 'asset_id' => 'actor']],
    ]]));
    $this->assertSame('npc', $db->query('SELECT type FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
  }

  public function testPublishedDirectNpcReferenceUsesCapturedVersion(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $db->query('CREATE TABLE {dc_canonical_actor_publications} (actor_id TEXT, version TEXT, source_data TEXT)');
    $db->insert('dc_canonical_actor_publications')->fields([
      'actor_id' => 'actor',
      'version' => '1',
      'source_data' => json_encode([
        'type' => 'npc', 'name' => 'Captured guide', 'state_data' => '{"stats":{"currentHp":7}}',
        'character_data' => '{"canonical_actor_version":"1"}',
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $storyline = ['storyline_data' => [
      'metadata' => [
        'actor_capture_contract' => 'published-v1',
        'actor_source_captures' => [['actor_id' => 'actor', 'version' => '1']],
      ],
      'asset_references' => [['asset_type' => 'npc', 'asset_id' => 'actor']],
    ]];
    $this->assertSame(['actor'], $service->realizeStorylineNpcs(1, $storyline));
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('Captured guide', $row['name']);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(7, $state['stats']['currentHp']);
    $this->assertArrayNotHasKey('source_canonical_actor_version', $state);
  }

  public function testDirectNpcLocationRequiresAndUsesRoomMapping(): void {
    [$service, $db] = $this->pinnedActorFixture();
    $storyline = ['storyline_data' => [
      'asset_references' => [[
        'asset_type' => 'npc', 'asset_id' => 'actor', 'link_data' => ['room_id' => 'source-room'],
      ]],
    ]];
    try {
      $service->realizeStorylineNpcs(1, $storyline);
      $this->fail('A new actor location must have a campaign room mapping.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_location_mapping_missing:actor:source-room', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
    $service->realizeStorylineNpcs(1, $storyline, [], ['source-room' => 'campaign-room']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('room', $row['location_type']);
    $this->assertSame('campaign-room', $row['location_ref']);
  }

  public function testContactUsesItsUniqueReferencedRoomWhenNoContactLocationIsSet(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $storyline['storyline_data']['asset_references'] = [
      ['asset_type' => 'actor', 'asset_id' => 'actor'],
      ['asset_type' => 'npc', 'asset_id' => 'actor', 'link_data' => ['room_id' => 'source-room']],
    ];
    $manifest = $service->describeStorylineAssets($storyline);
    $this->assertSame('source-room', $manifest['actors'][0]['canonical_location_id']);
    $this->assertSame('source-room', $manifest['actors'][0]['spec']['canonical_location_id']);
    $service->realizeStorylineNpcs(1, $storyline, [], ['source-room' => 'campaign-room']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 1)->execute()->fetchAssoc();
    $this->assertSame('room', $row['location_type']);
    $this->assertSame('campaign-room', $row['location_ref']);
  }

  public function testAttachmentContactRequiresRoomMappingBeforeCreatingActor(): void {
    [$service, $db, $storyline] = $this->pinnedActorFixture();
    $storyline['storyline_data']['asset_references'] = [
      ['asset_type' => 'actor', 'asset_id' => 'actor', 'link_data' => ['room_id' => 'source-room']],
    ];
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $transaction = $db->startTransaction();
    try {
      $service->realizeStorylineNpcs(1, $storyline, [], [], $principal);
      $this->fail('A new attachment actor cannot use an unmapped canonical room.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_location_mapping_missing:actor:source-room', $exception->getMessage());
    }
    $transaction->rollBack();
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 1')->fetchField());
  }

  public function testDirectActorWithMultipleReferencedRoomsDoesNotSelectFirst(): void {
    [$service] = $this->pinnedActorFixture();
    $storyline = ['storyline_data' => ['asset_references' => [
      ['asset_type' => 'actor', 'asset_id' => 'actor', 'link_data' => ['room_id' => 'first']],
      ['asset_type' => 'actor', 'asset_id' => 'actor', 'scene_id' => 'later', 'link_data' => ['room_id' => 'second']],
    ]]];
    $manifest = $service->describeStorylineAssets($storyline);
    $this->assertSame('', $manifest['actors'][0]['canonical_location_id']);
  }

  public function testMultipleReferencedRoomsDoNotInventActorPlacement(): void {
    [$service, , $storyline] = $this->pinnedActorFixture();
    $storyline['storyline_data']['asset_references'] = [
      ['asset_type' => 'actor', 'asset_id' => 'actor', 'link_data' => ['room_id' => 'first']],
      ['asset_type' => 'actor', 'asset_id' => 'actor', 'scene_id' => 'later', 'link_data' => ['room_id' => 'second']],
    ];
    $manifest = $service->describeStorylineAssets($storyline);
    $this->assertSame('', $manifest['actors'][0]['canonical_location_id']);
  }

  public function testContactLocationTakesPrecedenceOverReferencedRoom(): void {
    [$service, , $storyline] = $this->pinnedActorFixture();
    $storyline['storyline_data']['contacts'][0]['relationship_state']['runtime_materialization']['canonical_location_id'] = 'contact-room';
    $storyline['storyline_data']['asset_references'] = [
      ['asset_type' => 'actor', 'asset_id' => 'actor', 'link_data' => ['room_id' => 'other-room']],
    ];
    $manifest = $service->describeStorylineAssets($storyline);
    $this->assertSame('contact-room', $manifest['actors'][0]['canonical_location_id']);
  }

  public function testRealizationReusesExistingActorWithoutWritingIt(): void {
    $database = $this->buildActorDatabase([
      'id' => 42,
      'type' => 'npc',
      'instance_id' => 'npc_guide',
      'state_data' => json_encode(['content_id' => 'npc_guide', 'stats' => ['currentHp' => 3]]),
    ]);
    $database->expects($this->never())->method('insert');
    $database->expects($this->never())->method('update');

    $service = new StorylineRealizationService($database);
    $this->assertSame(['npc_guide'], $service->realizeStorylineNpcs(1, [
      'storyline_data' => ['contacts' => [[
        'entity_type' => 'campaign_npc',
        'entity_id' => 'npc_guide',
        'display_name' => 'Guide',
      ]]],
    ]));
  }

  public function testRealizationRejectsDifferentActorAtRuntimeIdentity(): void {
    $database = $this->buildActorDatabase([
      'id' => 42,
      'type' => 'npc',
      'instance_id' => 'npc_guide',
      'state_data' => json_encode(['content_id' => 'npc_someone_else']),
    ]);
    $database->expects($this->never())->method('insert');
    $database->expects($this->never())->method('update');
    $service = new StorylineRealizationService($database);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Storyline actor realization conflict');
    $service->realizeStorylineNpcs(1, [
      'storyline_data' => ['contacts' => [[
        'entity_type' => 'campaign_npc',
        'entity_id' => 'npc_guide',
        'display_name' => 'Guide',
      ]]],
    ]);
  }

  public function testRealizationPersistsRuntimeContactIdentity(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $database->insert('dc_campaigns')->fields(['id' => 1])->execute();
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, type TEXT, instance_id TEXT, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, storyline_data TEXT, template_version TEXT, revision INTEGER, updated_at INTEGER)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 42,
      'campaign_id' => 1,
      'type' => 'npc',
      'instance_id' => 'npc_guide',
      'state_data' => json_encode(['content_id' => 'npc_guide']),
    ])->execute();
    $storyline = [
      'storyline_id' => 'story-one',
      'storyline_data' => ['contacts' => [[
        'entity_type' => 'campaign_npc',
        'entity_id' => 'npc_guide',
        'display_name' => 'Guide',
        'introduces_to' => [],
      ]]],
    ];
    $database->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 1,
      'storyline_id' => 'story-one',
      'storyline_data' => json_encode($storyline['storyline_data'], JSON_THROW_ON_ERROR),
      'template_version' => '2.1.0',
      'revision' => 1,
      'updated_at' => 1,
    ])->execute();
    $service = new StorylineRealizationService($database);
    $service->realizeStorylineNpcs(1, $storyline);
    $written = $database->select('dc_campaign_storylines', 's')->fields('s')->execute()->fetchAssoc();
    $data = json_decode($written['storyline_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('npc_guide', $data['contacts'][0]['runtime_entity_id']);
    $this->assertSame(2, (int) $written['revision']);
    $this->assertSame('2.1.0', $written['template_version']);
    $service->realizeStorylineNpcs(1, $storyline);
    $this->assertSame(2, (int) $database->query('SELECT revision FROM {dc_campaign_storylines}')->fetchField());
  }

  private function buildActorDatabase(array $row): Connection {
    $database = $this->createMock(Connection::class);
    $database->method('inTransaction')->willReturn(TRUE);
    $schema = $this->createMock(\Drupal\Core\Database\Schema::class);
    $schema->method('tableExists')->willReturn(FALSE);
    $database->method('schema')->willReturn($schema);
    $database->method('select')->willReturnCallback(static fn(string $table) => new class($row, $table) {
      private ?int $campaignId = NULL;
      public function __construct(private array $row, private string $table) {}
      public function fields(string $alias, array $fields = []): static { return $this; }
      public function condition(string $field, mixed $value, ?string $operator = NULL): static {
        if ($field === 'campaign_id') {
          $this->campaignId = (int) $value;
        }
        return $this;
      }
      public function range(int $start, int $length): static { return $this; }
      public function forUpdate(): static { return $this; }
      public function execute(): static { return $this; }
      public function fetchField(): int { return 1; }
      public function fetchAll(int $mode): array {
        return $this->table === 'dc_campaign_characters'
          && $this->campaignId === (int) ($this->row['campaign_id'] ?? 1)
          && $this->row !== [] ? [$this->row] : [];
      }
    });
    return $database;
  }

  /**
   * Verifies generated storyline items are normalized to the canonical contract.
   */
  public function testBuildGeneratedItemContractReturnsCanonicalItemPayload(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $state_validation = new StateValidationService($logger_factory);

    $service = new class($this->createMock(Connection::class), NULL, $state_validation) extends StorylineRealizationService {
      public function exposeBuildGeneratedItemContract(string $content_id, array $item): array {
        return $this->buildGeneratedItemContract($content_id, $item);
      }
    };

    $item = $service->exposeBuildGeneratedItemContract('ashen-crown-fragment', [
      'name' => 'Ashen Crown Fragment',
      'description' => 'A glowing crown fragment generated from a storyline room.',
      'tags' => ['storyline', 'generated', 'boss'],
    ]);

    $this->assertSame('1.0.0', $item['schema_version']);
    $this->assertSame('ashen-crown-fragment', $item['item_id']);
    $this->assertSame('artifact', $item['item_type']);
    $this->assertSame('common', $item['rarity']);
    $this->assertSame(['storyline', 'generated', 'boss'], $item['traits']);
  }

  /**
   * Verifies canonical dungeon template payload uses strict entry_room + rooms[] ids contract.
   */
  public function testBuildCanonicalDungeonTemplateDataReturnsStrictContractShape(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeBuildCanonicalDungeonTemplateData(string $storyline_id, array $dungeon, array $rooms, int $generated_at): array {
        return $this->buildCanonicalDungeonTemplateData($storyline_id, $dungeon, $rooms, $generated_at);
      }
    };

    $payload = $service->exposeBuildCanonicalDungeonTemplateData(
      'storyline-onboarding',
      [
        'dungeon_id' => 'onboarding',
        'entrance_room_id' => 'briefing-room',
        'goal_alignment' => 'Tutorial onboarding',
      ],
      [
        ['room_id' => 'briefing-room'],
        ['room_id' => 'hallway'],
      ],
      1719763200
    );

    $this->assertSame('briefing-room', $payload['entry_room']);
    $this->assertSame(['briefing-room', 'hallway'], $payload['rooms']);
    $this->assertArrayNotHasKey('entrance_room_id', $payload);
  }

  /**
   * Verifies canonical dungeon template payload hard-fails when entry room is not in rooms[].
   */
  public function testBuildCanonicalDungeonTemplateDataRejectsMismatchedEntryRoom(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeBuildCanonicalDungeonTemplateData(string $storyline_id, array $dungeon, array $rooms, int $generated_at): array {
        return $this->buildCanonicalDungeonTemplateData($storyline_id, $dungeon, $rooms, $generated_at);
      }
    };

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("requires entry room 'briefing-room' to exist in rooms[]");
    $service->exposeBuildCanonicalDungeonTemplateData(
      'storyline-onboarding',
      [
        'dungeon_id' => 'onboarding',
        'entrance_room_id' => 'briefing-room',
      ],
      [
        ['room_id' => 'hallway'],
      ],
      1719763200
    );
  }

  /**
   * Verifies generic role-only room names are promoted to dungeon-qualified labels.
   */
  public function testResolveRoomDisplayNameQualifiesGenericRoleName(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeResolveRoomDisplayName(array $room, array $dungeon, string $room_id): string {
        return $this->resolveRoomDisplayName($room, $dungeon, $room_id);
      }
    };

    $name = $service->exposeResolveRoomDisplayName(
      [
        'name' => 'Gauntlet',
        'room_role' => 'gauntlet',
      ],
      [
        'dungeon_id' => 'i-want-a-new-storyline-about-recovering-a-stolen-catacomb-of-echoes',
        'name' => 'Catacomb of Echoes',
      ],
      'i-want-a-new-storyline-about-recovering-a-stolen-catacomb-of-echoes-room-2'
    );

    $this->assertSame('Catacomb of Echoes — Gauntlet', $name);
  }

  /**
   * Verifies role-only fallback names derived from noisy generated IDs are cleaned.
   */
  public function testResolveRoomDisplayNameCleansGeneratedDungeonIdentifierFallback(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeResolveRoomDisplayName(array $room, array $dungeon, string $room_id): string {
        return $this->resolveRoomDisplayName($room, $dungeon, $room_id);
      }
    };

    $name = $service->exposeResolveRoomDisplayName(
      [
        'name' => 'Entrance',
        'room_role' => 'entrance',
      ],
      [
        'dungeon_id' => 'i-want-a-new-storyline-about-recovering-a-stolen-necklace-entry-dungeon',
      ],
      'i-want-a-new-storyline-about-recovering-a-stolen-necklace-entry-dungeon-entrance'
    );

    $this->assertSame('Recovering A Stolen Necklace — Entrance', $name);
  }

  /**
   * Verifies storyline NPC realization accepts canonical contact references.
   */
  public function testBuildStorylineNpcSpecsUsesCanonicalNpcContacts(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeBuildStorylineNpcSpecs(array $storyline_data): array {
        return $this->buildStorylineNpcSpecs($storyline_data);
      }
    };

    $specs = $service->exposeBuildStorylineNpcSpecs([
      'contacts' => [
        [
          'entity_type' => 'campaign_npc',
          'entity_id' => 'npc_tavern_keeper',
          'display_name' => 'Eldric',
          'attitude' => 'friendly',
          'relationship_state' => [
            'runtime_materialization' => [
              'canonical_location_id' => 'tavern_entrance',
            ],
          ],
        ],
        [
          'entity_type' => 'npc_template',
          'entity_id' => 'mission-handler',
          'display_name' => 'Captain Bell',
          'attitude' => 'friendly',
        ],
        [
          'entity_type' => 'campaign_npc',
          'entity_id' => 'npc_quest_scholar',
          'display_name' => 'Scholar Aria',
          'attitude' => 'friendly',
        ],
      ],
      'metadata' => [
        'level_range' => '1-4',
        'generated_outline' => [],
      ],
    ]);

    $by_ref = [];
    foreach ($specs as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $by_ref[(string) ($spec['entity_ref'] ?? '')] = $spec;
    }

    $this->assertArrayHasKey('npc_tavern_keeper', $by_ref);
    $this->assertArrayHasKey('npc_quest_scholar', $by_ref);
    $this->assertArrayHasKey('mission-handler', $by_ref);
    $this->assertSame('tavern_entrance', $by_ref['npc_tavern_keeper']['canonical_location_id']);
  }

  /**
   * Verifies storyline NPC actor upserts inherit canonical room placement.
   */
  public function testBuildStorylineNpcActorFieldsUsesCanonicalRoomLocation(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeNormalizeStorylineNpcFields(int $campaign_id, array $spec): ?array {
        return $this->normalizeStorylineNpcFields($campaign_id, $spec);
      }

      public function exposeBuildStorylineNpcActorFields(int $campaign_id, string $instance_id, array $fields, array $existing = []): array {
        return $this->buildStorylineNpcActorFields($campaign_id, $instance_id, $fields, $existing);
      }
    };

    $normalized = $service->exposeNormalizeStorylineNpcFields(536, [
      'entity_ref' => 'ltba-grandmother',
      'name' => 'Grandmother',
      'role' => 'quest_giver',
      'attitude' => 'friendly',
      'canonical_location_id' => 'ltba-grandmas-house-parlor',
    ]);

    $this->assertIsArray($normalized);
    $upsert = $service->exposeBuildStorylineNpcActorFields(536, 'npc_ltba-grandmother', $normalized ?? [], [
      'location_type' => 'global',
      'location_ref' => '',
      'last_room_id' => '',
    ]);

    $this->assertSame('room', $upsert['location_type']);
    $this->assertSame('ltba-grandmas-house-parlor', $upsert['location_ref']);
    $this->assertSame('ltba-grandmas-house-parlor', $upsert['last_room_id']);
  }

  /**
   * Verifies runtime storyline contacts are rewritten to instantiated NPC ids.
   */
  public function testBuildRuntimeStorylineContactsAddsRuntimeEntityIds(): void {
    $service = new class($this->createMock(Connection::class)) extends StorylineRealizationService {
      public function exposeBuildRuntimeStorylineContacts(array $contacts): array {
        return $this->buildRuntimeStorylineContacts($contacts);
      }
    };

    $contacts = $service->exposeBuildRuntimeStorylineContacts([
      [
        'entity_type' => 'campaign_npc',
        'entity_id' => 'quest-contact',
        'display_name' => 'Quest Contact',
        'relationship_state' => [
          'storyline_attributes' => ['knows_secret' => TRUE],
        ],
        'introduces_to' => [
          [
            'entity_type' => 'campaign_npc',
            'entity_id' => 'storyline-broker',
            'display_name' => 'Broker',
          ],
        ],
      ],
    ]);

    $this->assertSame('npc_quest-contact', $contacts[0]['runtime_entity_id']);
    $this->assertSame('npc_storyline-broker', $contacts[0]['introduces_to'][0]['runtime_entity_id']);
    $this->assertSame(['knows_secret' => TRUE], $contacts[0]['relationship_state']['storyline_attributes']);
  }

}
