<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationPublishAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves DG-025 publication is one atomic boundary around the real editor.
 *
 * Drives the real DungeonEditorService::publish() on sqlite through the
 * adapter and asserts that district, connectors, sparse H3 mappings, copy
 * package, draft/command rows and the receipt child artifact all commit or
 * all roll back together.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationPublishAtomicityTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';
  private const R8 = '882a134d45fffff';
  private const DRAFT_ID = '11111111-1111-4111-8111-111111111111';
  private const DUNGEON_ID = 'dungeon-district-0001';
  private const ROOM_VERSION_ID = '22222222-2222-4222-8222-222222222222';
  private const PLACEMENT_ID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

  private Connection $database;
  private DistrictGenerationReceiptAdapter $receipts;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:', 'prefix' => ''];
    $this->database = new Connection(Connection::open($options), $options);
    $this->createSchema();

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $resolver = new class([self::R8 => $this->regionRow()]) extends GeographicRegionResolver {

      public function __construct(private array $rows) {
        parent::__construct(NULL);
      }

      public function resolveH8Regions(): array {
        return $this->rows;
      }

    };
    $coordinator = new DistrictGenerationCoordinator(
      $resolver,
      new ElevationCacheRepository($this->database),
      new ElevationJobLedger($this->database, $lock),
    );
    $this->receipts = new DistrictGenerationReceiptAdapter(
      $coordinator,
      new DistrictGenerationReceiptRepository($this->database, $lock),
    );
  }

  public function testPublishCommitsDistrictConnectorsH3CopyPackageAndReceiptAtomically(): void {
    $created = $this->receipts->createPreviewReceipt($this->request());
    $publish = $this->publishAdapter();

    $result = $publish->publish($created, self::DRAFT_ID, 1, 11, '1.0.0');

    $version_id = $result['published_version_id'];
    $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $version_id);
    $this->assertSame(self::DUNGEON_ID, $result['dungeon_id']);
    $this->assertSame('1.0.0', $result['version']);
    $this->assertSame(0, $result['projected_connector_count']);
    $this->assertSame(['room_anchors' => 1, 'room_cells' => 2], $result['h3']);

    $this->assertSame(1, $this->countRows('dungeoncrawler_content_dungeons'));
    $dungeon = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'publication_status', 'published_version_id', 'world_id', 'level_id', 'district_h3', 'h3_resolution'])
      ->execute()
      ->fetchAssoc();
    $this->assertSame(self::DUNGEON_ID, $dungeon['dungeon_id']);
    $this->assertSame($version_id, $dungeon['published_version_id']);
    $this->assertSame('published', $dungeon['publication_status']);
    $this->assertSame('Forseti', $dungeon['world_id']);
    $this->assertSame(0, (int) $dungeon['level_id']);
    $expected_r10 = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14), 10);
    $this->assertSame($expected_r10, $dungeon['district_h3']);
    $this->assertSame(10, (int) $dungeon['h3_resolution']);

    $this->assertSame(1, $this->countRows('dungeoncrawler_content_dungeon_versions'));
    $this->assertSame($version_id, $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['version_id'])
      ->execute()
      ->fetchField());
    $this->assertSame(1, $this->countRows('dc_dungeon_connector_snapshots'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_connections'));
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_h3_room_anchors'));
    $this->assertSame(2, $this->countRows('dungeoncrawler_content_h3_room_cells'));
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_district_copy_packages'));
    $this->assertSame($version_id, $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['version_id'])
      ->execute()
      ->fetchField());
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_dungeon_editor_commands'));

    $draft = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['status', 'published_version_id'])
      ->condition('draft_id', self::DRAFT_ID)
      ->execute()
      ->fetchAssoc();
    $this->assertSame('published', $draft['status']);
    $this->assertSame($version_id, $draft['published_version_id']);

    $loaded = $this->receipts->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($loaded);
    $this->assertCount(1, $loaded['receipt']['child_artifacts']);
    $artifact = $loaded['receipt']['child_artifacts'][0];
    $this->assertSame($version_id, $artifact['artifact_id']);
    $this->assertSame('publication', $artifact['artifact_type']);
    $this->assertSame('1.0.0', $artifact['artifact_version']);
    $this->assertSame('ready', $artifact['status']);
    $this->assertEquals($artifact, $result['publication_artifact']);
    $this->assertSame($loaded['receipt_hash'], $result['receipt']['receipt_hash']);
  }

  /**
   * @group identity
   */
  public function testPublishedDistrictIdentityConflictIsRejectedWithExactOwners(): void {
    $created = $this->receipts->createPreviewReceipt($this->request());
    $expected_r10 = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14), 10);
    $existing_version = '00000000-0000-4000-8000-000000000009';
    $this->database->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => $existing_version,
      'dungeon_id' => 'existing-district',
      'version' => '1.0.0',
      'schema_version' => '1',
      'dungeon_payload' => '[]',
      'published_at' => 1,
    ])->execute();
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'existing-district',
      'name' => 'Existing District',
      'dungeon_data' => '{"dungeon_id":"existing-district","kind":"district","name":"Existing District","rooms":[],"connections":[]}',
      'published_version_id' => $existing_version,
      'publication_status' => 'published',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => $expected_r10,
      'h3_resolution' => 10,
    ])->execute();

    $publish = $this->publishAdapter();
    try {
      $publish->publish($created, self::DRAFT_ID, 1, 11, '1.0.0');
      $this->fail('Published district identity conflicts must be rejected.');
    }
    catch (\DomainException $exception) {
      $this->assertSame(
        sprintf('district_publication_identity_conflict: world_id=Forseti level_id=0 district_h3=%s h3_resolution=10 owners=[existing-district]', $expected_r10),
        $exception->getMessage(),
      );
    }

    $row = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['publication_status', 'published_version_id', 'world_id', 'level_id', 'district_h3', 'h3_resolution'])
      ->condition('dungeon_id', self::DUNGEON_ID)
      ->execute()
      ->fetchAssoc();
    $this->assertNotSame('published', $row['publication_status'] ?? '');
    $this->assertNull($row['world_id'] ?? NULL);
    $this->assertNull($row['district_h3'] ?? NULL);
    $this->assertNull($row['h3_resolution'] ?? NULL);
    $this->assertLessThanOrEqual(2, $this->countRows('dungeoncrawler_content_dungeons'));
  }

  public function testReceiptArtifactWriteFailureRollsBackEveryPublishedTable(): void {
    $created = $this->receipts->createPreviewReceipt($this->request());
    $before = $this->receiptRow();
    $this->database->getClientConnection()->exec("CREATE TRIGGER fail_receipt_artifact BEFORE UPDATE ON dungeoncrawler_content_district_generation_receipts BEGIN SELECT RAISE(ABORT, 'receipt_write_boom'); END");

    $publish = $this->publishAdapter();
    try {
      $publish->publish($created, self::DRAFT_ID, 1, 11, '1.0.0');
      $this->fail('Receipt artifact write failure must be loud.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('district_generation_publication_artifact_persist_failed:', $exception->getMessage());
      $this->assertStringContainsString('receipt_write_boom', $exception->getPrevious()?->getMessage() ?? '');
    }

    $this->assertPublishedStateAbsent();
    $this->assertSame($before, $this->receiptRow());
    $loaded = $this->receipts->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($loaded);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
    $this->assertSame($created['receipt_hash'], $loaded['receipt_hash']);
  }

  public function testCopyPackageFailureRollsBackEditorAndReceiptTransaction(): void {
    $created = $this->receipts->createPreviewReceipt($this->request());
    $this->database->getClientConnection()->exec("CREATE TRIGGER fail_copy_package BEFORE INSERT ON dungeoncrawler_content_district_copy_packages BEGIN SELECT RAISE(ABORT, 'copy_package_boom'); END");

    $publish = $this->publishAdapter();
    try {
      $publish->publish($created, self::DRAFT_ID, 1, 11, '1.0.0');
      $this->fail('Copy package failure must abort publication.');
    }
    catch (\Throwable $exception) {
      $this->assertStringContainsString('copy_package_boom', $exception->getMessage());
    }

    $this->assertPublishedStateAbsent();
    $loaded = $this->receipts->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($loaded);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
    $this->assertSame($created['receipt_hash'], $loaded['receipt_hash']);
  }

  public function testReadyTerminalReceiptRollsBackPublishedDistrict(): void {
    $created = $this->receipts->createPreviewReceipt($this->request());
    $this->receipts->updateReadiness($created, ['status' => 'ready', 'ready' => TRUE, 'blockers' => []]);
    $before = $this->receiptRow();

    $publish = $this->publishAdapter();
    try {
      $publish->publish(['campaign_id' => '7', 'world_id' => 'Forseti', 'level_id' => 0, 'h3_r10' => self::R10], self::DRAFT_ID, 1, 11, '1.0.0');
      $this->fail('Ready receipt must be terminal.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_ready_terminal', $exception->getMessage());
    }

    $this->assertPublishedStateAbsent();
    $this->assertSame($before, $this->receiptRow());
  }

  public function testRevisionConflictRollsBackWithoutPartialWrites(): void {
    // The real editor inserts the aggregate row before validating the draft;
    // a failure later in publish() must roll that early insert back too.
    $created = $this->receipts->createPreviewReceipt($this->request());
    $before = $this->receiptRow();
    $publish = $this->publishAdapter();
    try {
      $publish->publish($created, self::DRAFT_ID, 99, 11, '1.0.0');
      $this->fail('Stale revision must be rejected.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('revision_conflict', $exception->getMessage());
    }
    $this->assertPublishedStateAbsent();
    $this->assertSame($before, $this->receiptRow());
  }

  public function testEditorFailureAfterEarlyWritesRollsBackAggregateRow(): void {
    // A district whose room placement version is missing fails at surface
    // compilation, after publish() has already inserted the aggregate row.
    $created = $this->receipts->createPreviewReceipt($this->request());
    $before = $this->receiptRow();
    $this->database->delete('dungeoncrawler_content_room_versions')
      ->condition('version_id', self::ROOM_VERSION_ID)
      ->execute();

    $publish = $this->publishAdapter();
    try {
      $publish->publish($created, self::DRAFT_ID, 1, 11, '1.0.0');
      $this->fail('Missing room version must abort publication.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('district_surface_room_version_missing:', $exception->getMessage());
    }

    $this->assertPublishedStateAbsent();
    $this->assertSame($before, $this->receiptRow());
    $loaded = $this->receipts->load('7', 'Forseti', 0, self::R10);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
  }

  private function assertPublishedStateAbsent(): void {
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_dungeons'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_dungeon_versions'));
    $this->assertSame(0, $this->countRows('dc_dungeon_connector_snapshots'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_connections'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_h3_room_anchors'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_h3_room_cells'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_district_copy_packages'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_dungeon_editor_commands'));

    $draft = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['status', 'published_version_id', 'revision'])
      ->condition('draft_id', self::DRAFT_ID)
      ->execute()
      ->fetchAssoc();
    $this->assertSame('active', $draft['status']);
    $this->assertNull($draft['published_version_id']);
    $this->assertSame(1, (int) $draft['revision']);
  }

  private function receiptRow(): array {
    return $this->database->select('dungeoncrawler_content_district_generation_receipts', 'r')
      ->fields('r')
      ->condition('h3_r10', self::R10)
      ->execute()
      ->fetchAssoc();
  }

  private function publishAdapter(): DistrictGenerationPublishAdapter {
    $copy = new PublishedDistrictCopyService(
      $this->database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(11);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('hasPermission')->willReturn(TRUE);
    $editor = new class(
      $this->database,
      $account,
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 5) . '/config/schemas',
      $this->room(),
      $copy,
    ) extends DungeonEditorService {

      public function __construct($db, $account, $uuid, $validator, $definitions, $schema, private readonly array $room, PublishedDistrictCopyService $copy) {
        parent::__construct($db, $account, $uuid, $validator, $definitions, $schema, NULL, NULL, NULL, NULL, $copy);
      }

      public function roomVersion(string $version_id): ?array {
        return $this->room;
      }

      protected function roomPublicationStatus(string $version_id): ?array {
        return ['canonical_valid' => TRUE, 'completion_percent' => 100, 'error_count' => 0];
      }

      protected function planDistrictLevelTransitionRemediation(string $draft_id, array $dungeon): array {
        return ['edits' => [], 'deletes' => [], 'upserts' => []];
      }

    };
    return new DistrictGenerationPublishAdapter($editor, $this->receipts, $this->database);
  }

  private function room(): array {
    return [
      'room_id' => 'hall',
      'name' => 'Hall',
      'room_type' => 'chamber',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0],
      ],
      'entry_ports' => [
        ['port_id' => 'entry', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE],
      ],
      'exit_ports' => [],
      'placements' => [],
    ];
  }

  private function createSchema(): void {
    $db = $this->database;
    $db->query('CREATE TABLE dungeoncrawler_content_elevation_r14_lookup (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_elevation_jobs (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $db->query('CREATE TABLE dungeoncrawler_content_district_generation_receipts (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeons (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT UNIQUE, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, source_dungeon_id TEXT, created INTEGER, updated INTEGER, published_version_id TEXT, publication_status TEXT, created_by INTEGER, updated_by INTEGER, world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER, UNIQUE(world_id, level_id, district_h3, h3_resolution))');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeon_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT UNIQUE, dungeon_id TEXT, version TEXT, schema_version TEXT, dungeon_payload TEXT, last_validation_run TEXT, payload_hash TEXT, catalog_version TEXT, publication_note TEXT, source TEXT, published_by INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE dc_dungeon_connector_snapshots (version_id TEXT PRIMARY KEY, dungeon_id TEXT, snapshot_data TEXT, snapshot_hash TEXT)');
    $db->query('CREATE TABLE dungeoncrawler_content_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id TEXT UNIQUE, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, default_state TEXT, trap_data TEXT, lock_data TEXT, requirements_data TEXT, description TEXT, travel_cost FLOAT, is_discovered_default INTEGER, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_h3_room_anchors (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude FLOAT, center_longitude FLOAT, reference_q INTEGER, reference_r INTEGER, hex_size_meters FLOAT, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_h3_room_cells (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude FLOAT, center_longitude FLOAT, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_district_copy_packages (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT UNIQUE, dungeon_id TEXT, package_payload TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, district_h3 TEXT, h3_resolution INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeon_editor_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_id TEXT UNIQUE, dungeon_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, dungeon_payload TEXT, payload_hash TEXT, created_by INTEGER, updated_by INTEGER, created_at INTEGER, updated_at INTEGER, published_version_id TEXT, last_validation_run TEXT)');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeon_editor_commands (id INTEGER PRIMARY KEY AUTOINCREMENT, command_id TEXT UNIQUE, draft_id TEXT, base_revision INTEGER, result_revision INTEGER, command_type TEXT, command_payload TEXT, inverse_payload TEXT, issued_by INTEGER, issued_at INTEGER, result_hash TEXT)');
    $db->query('CREATE TABLE dungeoncrawler_content_room_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT UNIQUE, room_id TEXT, room_payload TEXT, payload_hash TEXT, published_at INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_editor_warning_reviews (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_id TEXT, code TEXT, revision INTEGER, accepted_by INTEGER, accepted_at INTEGER)');

    $dungeon = [
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_id' => self::DUNGEON_ID,
      'name' => 'Validation District',
      'description' => 'Focused compile validation fixture.',
      'depth' => 1,
      'theme' => 'snow',
      'kind' => 'district',
      'hex_grid' => ['orientation' => 'flat-top', 'hex_size_ft' => 5, 'origin' => ['q' => 0, 'r' => 0], 'coordinate_system' => 'axial'],
      'room_placements' => [[
        'placement_id' => self::PLACEMENT_ID,
        'room_id' => 'hall',
        'version_id' => self::ROOM_VERSION_ID,
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'Hall',
        'is_level_entrance' => TRUE,
        'tags' => [],
      ]],
      'port_links' => [],
      'regions' => [],
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'test'],
        'catalog_version' => str_repeat('a', 64),
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0],
        'district_start_location' => [
          'world_id' => 'Forseti',
          'level_id' => 0,
          'district_id' => H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14), 10),
          'tactical_hex_id' => H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14),
        ],
      ],
    ];
    $encoded_dungeon = json_encode($dungeon, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'draft_id' => self::DRAFT_ID,
      'dungeon_id' => self::DUNGEON_ID,
      'base_version_id' => NULL,
      'revision' => 1,
      'status' => 'active',
      'dungeon_payload' => $encoded_dungeon,
      'payload_hash' => hash('sha256', $encoded_dungeon),
      'created_by' => 11,
      'updated_by' => 11,
      'created_at' => time(),
      'updated_at' => time(),
      'published_version_id' => NULL,
    ])->execute();
    $this->acceptEmptySiteWarning();

    $encoded_room = json_encode($this->room(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => self::ROOM_VERSION_ID,
      'room_id' => 'hall',
      'room_payload' => $encoded_room,
      'payload_hash' => hash('sha256', $encoded_room),
      'published_at' => time(),
    ])->execute();
  }

  private function acceptEmptySiteWarning(): void {
    $this->database->insert('dungeoncrawler_content_editor_warning_reviews')->fields([
      'draft_id' => self::DRAFT_ID,
      'code' => 'site_contents_empty',
      'revision' => 1,
      'accepted_by' => 11,
      'accepted_at' => time(),
    ])->execute();
  }

  private function request(): array {
    return [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'city',
      'h3_r10' => self::R10,
      'source_scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
    ];
  }

  private function regionRow(): array {
    return [
      'h3_index_h8' => self::R8,
      'source_dataset' => 'canonical_geographic_region',
      'source_resolution' => 'h8',
      'source_priority' => 1,
      'region_code' => 'REG-882A134D45FFFFF',
      'region_name' => 'Pale Vale',
      'biome_name' => 'temperate_broadleaf',
      'realm_name' => 'Pale Vale',
      'environment_type' => 'forest',
      'color_rgb' => '#336633',
    ];
  }

  private function countRows(string $table): int {
    return (int) $this->database->select($table)->countQuery()->execute()->fetchField();
  }

}
