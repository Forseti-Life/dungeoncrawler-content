<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\AuthoredDistrictCopyQueueWorker;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCopyExecutorAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobExecutorDispatcher;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSourceScopeRouter;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * FLOW 1 discovery and materialization tests for NativeH3DistrictLoader.
 *
 * @group dungeoncrawler_content
 */
final class NativeH3DistrictLoaderTest extends UnitTestCase {

  private SqliteConnection $database;

  private int $clock = 1000;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new SqliteConnection(SqliteConnection::open($options), $options);
    $this->createSchema();
  }

  private function createSchema(): void {
    $db = $this->database;
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, world_id TEXT, level_id INTEGER, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, map_context_id TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude REAL, center_longitude REAL, reference_q INTEGER, reference_r INTEGER, hex_size_meters REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL, center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_copy_packages} (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT, dungeon_id TEXT, package_payload TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, district_h3 TEXT, h3_resolution INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT DEFAULT \'unpublished\', world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (dungeon_id TEXT, version_id TEXT, dungeon_payload TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_connections} (connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, default_state TEXT, description TEXT, travel_cost INTEGER, is_discovered_default INTEGER, trap_data TEXT, lock_data TEXT, requirements_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_connections} (campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, state TEXT, trap_data TEXT, lock_data TEXT, requirements_data TEXT, description TEXT, travel_cost INTEGER, is_discovered INTEGER, is_passable INTEGER, source_connection_id TEXT, created INTEGER, updated INTEGER)');
  }

  /**
   * Processes the pending authored-copy job for a district.
   */
  private function processPendingAuthoredCopy(NativeH3DistrictLoader $loader, int $campaign_id, string $world_id, int $level_id, string $district): bool {
    $row = $this->database->select('dungeoncrawler_content_district_jobs', 'j')
      ->fields('j', ['request_json'])
      ->condition('campaign_id', $campaign_id)
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('h3_r10', $district)
      ->condition('source_kind', DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY)
      ->condition('status', DistrictJobLedger::STATUS_PENDING)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return FALSE;
    }
    $request = json_decode((string) $row['request_json'], TRUE);
    $this->assertIsArray($request);
    $loader->processQueuedJob($request);
    return TRUE;
  }

  private function loader(?ConnectorDefinitionService $connectors = NULL, ?DistrictJobLedger $ledger = NULL, ?QueueFactory $queues = NULL): NativeH3DistrictLoader {
    $database = $this->database;
    $connectors = $connectors ?? new ConnectorDefinitionService($database);
    $copy = new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $connectors,
    );
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(function (): int {
      return $this->clock++;
    });
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->method('release')->willReturn(TRUE);
    $ledger ??= new DistrictJobLedger($database, $lock);
    $router = new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy());
    $adapter = new DistrictCopyExecutorAdapter(
      $router,
      $copy,
      $this->createMock(ForestCaveDistrictProvisionerInterface::class),
    );
    $dispatcher = new DistrictJobExecutorDispatcher($ledger, $router, $adapter);
    return new NativeH3DistrictLoader($database, $copy, $connectors, $time, $ledger, $dispatcher, $queues);
  }

  /**
   * Builds and stores a published copy package row and its dungeon pointer.
   *
   * @param array<int,array{q:int,r:int,h3:string}> $hexes
   *   Surface hexes; the first is the entry unless $entry is provided.
   *
   * @return array<string,mixed>
   *   Stored package payload.
   */
  public function testMaterializationVerificationGapBlocksAndNeverMarksReady(): void {
    $hex = ['q' => 0, 'r' => 0, 'h3' => H3SpatialHelper::latLngToH3Index(40.75, -75.0, 14)];
    $district = H3SpatialHelper::h3CellParent($hex['h3'], 10);
    $this->seedPackage('district-gap', 'version-gap', 'world-gap', 0, 'context-gap', [$hex]);
    // A campaign copy already exists under the runtime id without its
    // materialized district row, so verification reports a gap after writes.
    $package = new PublishedDistrictCopyService(
      $this->database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      new ConnectorDefinitionService($this->database),
    );
    $runtime = $package->runtimeDistrictId(['world_id' => 'world-gap', 'level_id' => 0, 'entry_h3_index_res14' => $hex['h3']], 3);
    $this->database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 3, 'dungeon_id' => $runtime, 'source_dungeon_id' => 'district-gap',
      'world_id' => 'world-gap', 'level_id' => 0, 'name' => 'District district-gap',
      'description' => '', 'theme' => 'authored', 'dungeon_data' => '{}', 'map_context_id' => 'context-gap',
      'created' => 1, 'updated' => 1,
    ])->execute();

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->method('release')->willReturn(TRUE);
    $ledger = new DistrictJobLedger($this->database, $lock);
    $loader = $this->loader(ledger: $ledger);
    $queued = $loader->load(3, 'world-gap', 0, 'context-gap', [$district])[$district];
    $this->assertSame('loading', $queued['state'], $queued['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 3, 'world-gap', 0, $district));
    $result = $loader->load(3, 'world-gap', 0, 'context-gap', [$district])[$district];
    $this->assertSame('blocked', $result['state'], $result['message']);
    $this->assertSame('district_not_committed:' . $runtime, $result['message']);
    $job = $ledger->status(3, 'world-gap', 0, $district);
    $this->assertNotNull($job);
    $this->assertSame(DistrictJobLedger::READINESS_BLOCKED, $job['readiness_status']);
    $this->assertSame($runtime, $job['receipt_ref']);
    $this->assertSame('district_not_committed:' . $runtime, $job['last_error']);
  }


  public function testPendingAuthoredCopyEnqueuesAndDrainRequeues(): void {
    $hex = ['q' => 0, 'r' => 0, 'h3' => H3SpatialHelper::latLngToH3Index(40.75, -75.0, 14)];
    $district = H3SpatialHelper::h3CellParent($hex['h3'], 10);
    $this->seedPackage('district-queue', 'version-queue', 'world-queue', 0, 'context-queue', [$hex]);
    $items = [];
    $queue = $this->createMock(QueueInterface::class);
    $queue->method('createItem')->willReturnCallback(function (array $item) use (&$items): int {
      $items[] = $item;
      return count($items);
    });
    $queues = $this->createMock(QueueFactory::class);
    $queues->method('get')->with(AuthoredDistrictCopyQueueWorker::QUEUE_ID)->willReturn($queue);
    $loader = $this->loader(queues: $queues);

    $first = $loader->load(4, 'world-queue', 0, 'context-queue', [$district])[$district];
    $this->assertSame('loading', $first['state'], $first['message']);
    $this->assertCount(1, $items);
    $this->assertSame(AuthoredDistrictCopyQueueWorker::ITEM_KIND, $items[0]['kind']);
    $this->assertSame($district, $items[0]['request']['h3_r10']);

    $second = $loader->load(4, 'world-queue', 0, 'context-queue', [$district])[$district];
    $this->assertSame('loading', $second['state'], $second['message']);
    $this->assertSame(1, $loader->drainPendingAuthoredCopies());
    $this->assertCount(2, $items);
    $this->assertSame($district, $items[1]['request']['h3_r10']);
    $this->assertSame('world-queue', $items[1]['request']['world_id']);
    $this->assertSame('version-queue', $items[1]['request']['source_version_id']);

    $this->assertTrue($this->processPendingAuthoredCopy($loader, 4, 'world-queue', 0, $district));
    $this->assertSame(0, $loader->drainPendingAuthoredCopies());
    $ready = $loader->load(4, 'world-queue', 0, 'context-queue', [$district])[$district];
    $this->assertSame('ready', $ready['state'], $ready['message']);
  }

  private function seedPackage(
    string $dungeon_id,
    string $version_id,
    string $world_id,
    int $level_id,
    string $context,
    array $hexes,
    ?string $entry = NULL,
    int $published_at = 10,
    bool $register_dungeon = TRUE,
    ?callable $mutate = NULL,
  ): array {
    $entry = $entry ?? $hexes[0]['h3'];
    $layout_hexes = [];
    foreach ($hexes as $hex) {
      $layout_hexes[] = [
        'q' => $hex['q'],
        'r' => $hex['r'],
        'h3_index_res14' => $hex['h3'],
        'terrain_type' => 'stone_floor',
        'objects' => [],
      ];
    }
    $payload = [
      'source_dungeon_id' => $dungeon_id,
      'source_version_id' => $version_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'map_context_id' => $context,
      'entry_h3_index_res14' => $entry,
      'name' => 'District ' . $dungeon_id,
      'description' => '',
      'theme' => 'authored',
      'schema_version' => PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION,
      'published' => [
        'source' => ['dungeon_id' => $dungeon_id],
        'aggregate' => ['kind' => 'district', 'room_placements' => []],
      ],
      'room_row' => [
        'name' => 'District ' . $dungeon_id,
        'description' => '',
        'environment_tags' => [],
        'layout_data' => [
          'name' => 'District ' . $dungeon_id,
          'description' => '',
          'metadata' => [],
          'hexes' => $layout_hexes,
        ],
        'contents_data' => [],
      ],
      'map_data' => ['hex_map' => []],
    ];
    if ($mutate !== NULL) {
      $payload = $mutate($payload);
    }
    $this->database->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => $version_id,
      'dungeon_id' => $dungeon_id,
      'package_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
      'world_id' => $world_id,
      'level_id' => $level_id,
      'map_context_id' => $context,
      'published_at' => $published_at,
    ])->execute();
    if ($register_dungeon) {
      $this->registerPublishedDungeon($dungeon_id, $version_id, $world_id, $level_id, $entry);
    }
    return $payload;
  }

  /**
   * Registers a canonical published dungeon row with H3 identity columns.
   */
  private function registerPublishedDungeon(string $dungeon_id, string $version_id, string $world_id, int $level_id, string $entry_h3): void {
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => $dungeon_id,
      'published_version_id' => $version_id,
      'publication_status' => 'published',
      'world_id' => $world_id,
      'level_id' => $level_id,
      'district_h3' => H3SpatialHelper::h3CellParent($entry_h3, 10),
      'h3_resolution' => 10,
    ])->execute();
  }

  /**
   * Returns two R14 cells in the same R10 district anchored at a location.
   *
   * @return array<int,array{q:int,r:int,h3:string}>
   *   Surface hexes.
   */
  private function hexSet(float $lat, float $lng): array {
    $entry = H3SpatialHelper::latLngToH3Index($lat, $lng, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    foreach (H3SpatialHelper::h3GridDisk($entry, 1) as $candidate) {
      if ($candidate !== $entry && H3SpatialHelper::h3CellParent($candidate, 10) === $district) {
        return [
          ['q' => 0, 'r' => 0, 'h3' => $entry],
          ['q' => 1, 'r' => 0, 'h3' => $candidate],
        ];
      }
    }
    $this->fail('Expected two R14 cells inside one R10 district.');
  }

  /**
   * Returns an R14 cell adjacent to $h3 in a different R10 district.
   */
  private function adjacentDistrictCell(string $h3): string {
    $district = H3SpatialHelper::h3CellParent($h3, 10);
    foreach (H3SpatialHelper::h3GridDisk($h3, 1) as $candidate) {
      if ($candidate !== $h3 && H3SpatialHelper::h3CellParent($candidate, 10) !== $district) {
        return $candidate;
      }
    }
    $this->fail('Expected an adjacent R14 cell in another R10 district.');
  }

  /**
   * Seeds a canonical connector row.
   *
   * @param array<string,mixed> $fields
   *   Column overrides.
   */
  private function seedConnector(string $id, array $fields): void {
    $this->database->insert('dungeoncrawler_content_connections')->fields($fields + [
      'connection_id' => $id,
      'direction' => 'bidirectional',
      'kind' => 'stairs',
      'default_state' => 'open',
      'description' => '',
      'travel_cost' => 0,
      'is_discovered_default' => 1,
      'trap_data' => NULL,
      'lock_data' => NULL,
      'requirements_data' => NULL,
      'to_dungeon_id' => '',
      'from_hex_q' => 0,
      'from_hex_r' => 0,
      'to_hex_q' => 0,
      'to_hex_r' => 0,
    ])->execute();
  }

  public function testDiscoversByPackageIdentityAndR10NotGlobalCellsOrConnections(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    $chunk11 = H3SpatialHelper::h3CellCenterIndex($hex[0]['h3'], 11);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex);
    // Packages that must be ignored for the requested identity.
    $this->seedPackage('other-world', 'version-w', 'world-b', 0, 'context-a', $this->hexSet(41.0, -75.0));
    $this->seedPackage('other-level', 'version-l', 'world-a', 1, 'context-a', $this->hexSet(42.0, -75.0));
    $this->seedPackage('other-context', 'version-c', 'world-a', 0, 'context-b', $this->hexSet(43.0, -75.0));
    // Global H3 cells and a canonical connection for a district with no package.
    $orphan = H3SpatialHelper::latLngToH3Index(44.0, -75.0, 14);
    $orphan_district = H3SpatialHelper::h3CellParent($orphan, 10);
    $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'orphan-source', 'room_id' => 'orphan-source', 'cell_role' => 'room_hex',
      'h3_resolution' => 14, 'h3_index' => $orphan,
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($orphan, 11),
      'source_q' => 0, 'source_r' => 0, 'metadata' => '{}', 'created' => 1, 'updated' => 1,
    ])->execute();
    $this->seedConnector('conn-orphan', [
      'dungeon_id' => 'orphan-source', 'to_dungeon_id' => 'district-a', 'world_id' => 'world-a',
      'from_level_id' => 0, 'to_level_id' => 0, 'from_room_id' => 'district-a',
      'to_room_id' => 'orphan-source', 'from_h3_index_res14' => $hex[0]['h3'],
      'to_h3_index_res14' => $orphan, 'kind' => 'door',
    ]);

    $loader = $this->loader();
    // An R11 chunk resolves to its R10 parent and is keyed by the requested chunk.
    $queued = $loader->load(1, 'world-a', 0, 'context-a', [$chunk11, $orphan_district]);
    $this->assertSame('loading', $queued[$chunk11]['state'], $queued[$chunk11]['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district));
    $result = $loader->load(1, 'world-a', 0, 'context-a', [$chunk11, $orphan_district]);

    $this->assertSame([$chunk11, $orphan_district], array_keys($result));
    $ready = $result[$chunk11];
    $this->assertSame(
      ['state', 'district_id', 'version', 'job_key', 'retryAfter', 'message', 'source_id', 'name', 'district_name', 'source_mode', 'canonical_source_kind', 'generation_path', 'canonical_source_reason', 'realized_rooms', 'realized_cells', 'realized_room_count', 'realized_cell_count', 'storyline_attachment_ids', 'storyline_attachment_labels', 'storyline_refs', 'source_version_id'],
      array_keys($ready),
    );
    $this->assertSame('canonical_existing', $ready['source_mode']);
    $this->assertSame([], $ready['storyline_refs']);
    $this->assertSame('ready', $ready['state'], $ready['message']);
    $this->assertSame($district, $ready['district_id']);
    $this->assertSame('version-a', $ready['version']);
    $this->assertSame($loader->jobKey(1, 'world-a', 0, 'context-a', $district), $ready['job_key']);
    $this->assertNull($ready['retryAfter']);
    $this->assertSame('District ready.', $ready['message']);

    $missing = $result[$orphan_district];
    $this->assertSame('missing', $missing['state']);
    $this->assertSame($orphan_district, $missing['district_id']);
    $this->assertNull($missing['version']);
    $this->assertNull($missing['retryAfter']);
    $this->assertSame($loader->jobKey(1, 'world-a', 0, 'context-a', $orphan_district), $missing['job_key']);
    $this->assertSame('No published district package matches this world, level, context, and district.', $missing['message']);

    // Global cells/connections never caused the orphan district to be copied.
    $maps = $this->database->query('SELECT source_dungeon_id, world_id, level_id, map_context_id FROM {dc_campaign_maps}')->fetchAll();
    $this->assertCount(1, $maps);
    $this->assertSame('district-a', $maps[0]->source_dungeon_id);
    $this->assertSame('world-a', $maps[0]->world_id);
    $this->assertSame(0, (int) $maps[0]->level_id);
    $this->assertSame('context-a', $maps[0]->map_context_id);
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_connections}')->fetchField());

    $this->assertNull($loader->loadJobState(1, 'world-a', 0, 'context-a', $orphan_district));
  }

  public function testMaterializesIdempotentlyWithReadyOnlyAfterAllRowsCommit(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex);
    $loader = $this->loader();

    $queued = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('loading', $queued['state'], $queued['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district));
    $first = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('ready', $first['state']);
    $this->assertSame('version-a', $first['version']);
    $this->assertNotNull($first['job_key']);
    $this->assertSame('District ready.', $first['message']);
    $job = $loader->loadJobState(1, 'world-a', 0, 'context-a', $district);
    $this->assertNotNull($job);
    $this->assertSame($job['job_key'], $loader->jobKey(1, 'world-a', 0, 'context-a', $district));
    $this->assertSame(DistrictJobLedger::STATUS_READY, $job['status']);
    $this->assertSame(DistrictJobLedger::READINESS_READY, $job['readiness_status']);
    $this->assertSame(DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY, $job['source_kind']);
    $this->assertSame('native_h3', $job['profile_id']);
    $this->assertNull($job['last_error']);

    $runtime = (string) $this->database->query('SELECT dungeon_id FROM {dc_campaign_maps}')->fetchField();
    $this->assertSame($runtime, $job['receipt_ref']);
    $this->assertSame(1, (int) $this->database->select('dc_campaign_maps', 'm')->condition('campaign_id', 1)->condition('dungeon_id', $runtime)->countQuery()->execute()->fetchField());
    foreach (['dc_campaign_districts', 'dc_campaign_district_states'] as $table) {
      $this->assertSame(1, (int) $this->database->select($table, 't')->condition('campaign_id', 1)->condition('room_id', $runtime)->countQuery()->execute()->fetchField(), $table);
    }
    $this->assertSame(1, (int) $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')->condition('dungeon_id', $runtime)->condition('room_id', $runtime)->condition('h3_resolution', 14)->condition('h3_index', $hex[0]['h3'])->countQuery()->execute()->fetchField());
    $cells = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')->fields('c', ['h3_index', 'h3_chunk_res11', 'cell_role'])->condition('dungeon_id', $runtime)->execute()->fetchAll();
    $this->assertCount(2, $cells);
    $actual = [];
    foreach ($cells as $cell) {
      $this->assertSame('room_hex', $cell->cell_role);
      $this->assertSame(H3SpatialHelper::h3CellCenterIndex($cell->h3_index, 11), $cell->h3_chunk_res11);
      $actual[$cell->h3_index] = TRUE;
    }
    $this->assertArrayHasKey($hex[0]['h3'], $actual);
    $this->assertArrayHasKey($hex[1]['h3'], $actual);

    $second = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame($first, $second);
    $this->assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());
    $this->assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_districts}')->fetchField());
    $this->assertSame(2, (int) $this->database->query('SELECT COUNT(*) FROM {dungeoncrawler_content_h3_room_cells}')->fetchField());
  }

  public function testFailsWhenMapIdentityDoesNotMatchCommittedCopy(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    $payload = $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex);
    $loader = $this->loader();
    $copy = new PublishedDistrictCopyService(
      $this->database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      new ConnectorDefinitionService($this->database),
    );
    $runtime = $copy->runtimeDistrictId($payload, 1);
    // A stale campaign district row under the runtime id with a different
    // world identity: the copy completes, then indexing validation blocks.
    $this->database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1, 'room_id' => $runtime, 'name' => 'stale',
      'description' => '', 'environment_tags' => '[]',
      'layout_data' => json_encode(['district_id' => $runtime]),
      'contents_data' => '{}', 'source_room_id' => '', 'created' => 1, 'updated' => 1,
    ])->execute();
    $queued = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('loading', $queued['state'], $queued['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district));
    $result = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('blocked', $result['state'], $result['message']);
    $this->assertSame(5, $result['retryAfter']);
    $this->assertSame('district_not_committed:' . $runtime, $result['message']);
    $job = $loader->loadJobState(1, 'world-a', 0, 'context-a', $district);
    $this->assertNotNull($job);
    $this->assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    $this->assertSame(DistrictJobLedger::READINESS_BLOCKED, $job['readiness_status']);
    $this->assertSame($runtime, $job['receipt_ref']);
    $this->assertSame('district_not_committed:' . $runtime, $job['last_error']);
  }

  public function testMaterializesAdjacentLevelStairsConnectorAndBlocksWhenNotCommitted(): void {
    $hex_a = ['q' => 0, 'r' => 0, 'h3' => H3SpatialHelper::latLngToH3Index(40.75, -75.0, 14)];
    $district_a = H3SpatialHelper::h3CellParent($hex_a['h3'], 10);
    $entry_b = $this->adjacentDistrictCell($hex_a['h3']);
    $district_b = H3SpatialHelper::h3CellParent($entry_b, 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', [$hex_a]);
    $this->seedPackage('district-b', 'version-b', 'world-a', 1, 'context-a', [['q' => 0, 'r' => 0, 'h3' => $entry_b]]);
    // Canonical connector endpoints come from published source room cells.
    foreach ([['district-a', $hex_a['h3']], ['district-b', $entry_b]] as [$source, $h3]) {
      $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => $source, 'room_id' => $source, 'cell_role' => 'room_hex',
        'h3_resolution' => 14, 'h3_index' => $h3,
        'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($h3, 11),
        'source_q' => 0, 'source_r' => 0, 'metadata' => '{}', 'created' => 1, 'updated' => 1,
      ])->execute();
    }
    $this->seedConnector('conn-stairs', [
      'dungeon_id' => 'district-a', 'to_dungeon_id' => 'district-b', 'world_id' => 'world-a',
      'from_level_id' => 0, 'to_level_id' => 1, 'from_room_id' => 'district-a',
      'to_room_id' => 'district-b', 'from_h3_index_res14' => $hex_a['h3'],
      'to_h3_index_res14' => $entry_b, 'kind' => 'stairs', 'description' => 'Stairs',
      'travel_cost' => 1, 'lock_data' => '{"locked":false}',
    ]);

    $loader = $this->loader();
    $queued = $loader->load(1, 'world-a', 0, 'context-a', [$district_a])[$district_a];
    $this->assertSame('loading', $queued['state'], $queued['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district_a));
    $result = $loader->load(1, 'world-a', 0, 'context-a', [$district_a])[$district_a];

    $this->assertSame('ready', $result['state'], $result['message']);

    $runtime_a = (string) $this->database->query("SELECT dungeon_id FROM {dc_campaign_maps} WHERE source_dungeon_id = 'district-a'")->fetchField();
    $runtime_b = (string) $this->database->query("SELECT dungeon_id FROM {dc_campaign_maps} WHERE source_dungeon_id = 'district-b'")->fetchField();
    $this->assertNotSame('', $runtime_a);
    $this->assertNotSame('', $runtime_b);
    $connector = $this->database->query("SELECT * FROM {dc_campaign_connections} WHERE connection_id = 'conn-stairs'")->fetchAll();
    $this->assertCount(1, $connector);
    $this->assertSame(1, (int) $connector[0]->campaign_id);
    $this->assertSame($runtime_a, $connector[0]->dungeon_id);
    $this->assertSame($runtime_b, $connector[0]->to_dungeon_id);
    $this->assertSame('stairs', $connector[0]->kind);
    $this->assertSame('world-a', $connector[0]->world_id);
    $this->assertSame(0, (int) $connector[0]->from_level_id);
    $this->assertSame(1, (int) $connector[0]->to_level_id);
    $this->assertSame($hex_a['h3'], $connector[0]->from_h3_index_res14);
    $this->assertSame($entry_b, $connector[0]->to_h3_index_res14);
    $this->assertSame('conn-stairs', $connector[0]->source_connection_id);
    // The adjacent level district becomes ready once its queued copy runs.
    $queued_b = $loader->load(1, 'world-a', 1, 'context-a', [$district_b])[$district_b];
    $this->assertSame('loading', $queued_b['state'], $queued_b['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 1, $district_b));
    $this->assertSame('ready', $loader->load(1, 'world-a', 1, 'context-a', [$district_b])[$district_b]['state']);

    // Re-running keeps one connector row and stays READY.
    $again = $loader->load(1, 'world-a', 0, 'context-a', [$district_a])[$district_a];
    $this->assertSame('ready', $again['state']);
    $this->assertSame(1, (int) $this->database->query("SELECT COUNT(*) FROM {dc_campaign_connections} WHERE connection_id = 'conn-stairs'")->fetchField());

    // A connector service that drops saves leaves the job blocked, not ready.
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->expects($this->atLeastOnce())->method('assertInterDistrictH3Adjacency');
    $connectors->method('saveCampaignConnector');
    $this->database->delete('dc_campaign_connections')->execute();
    $blocked_loader = $this->loader($connectors);
    $blocked = $blocked_loader->load(1, 'world-a', 0, 'context-a', [$district_a])[$district_a];
    $this->assertSame('blocked', $blocked['state']);
    $this->assertSame('connector_not_committed:conn-stairs', $blocked['message']);
    $this->assertNotNull($blocked['retryAfter']);
    $job = $blocked_loader->loadJobState(1, 'world-a', 0, 'context-a', $district_a);
    $this->assertNotNull($job);
    $this->assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    $this->assertSame(DistrictJobLedger::READINESS_BLOCKED, $job['readiness_status']);
    $this->assertSame('connector_not_committed:conn-stairs', $job['last_error']);
    $this->assertSame($runtime_a, $job['receipt_ref']);
    // Retrying with the connector service still dropping saves stays blocked
    // without re-dispatching the copy into the campaign.
    $still = $blocked_loader->load(1, 'world-a', 0, 'context-a', [$district_a])[$district_a];
    $this->assertSame('blocked', $still['state']);
    $this->assertSame('connector_not_committed:conn-stairs', $still['message']);
    $this->assertSame(0, (int) $this->database->query("SELECT COUNT(*) FROM {dc_campaign_connections} WHERE connection_id = 'conn-stairs'")->fetchField());
    $this->assertSame(1, (int) $this->database->query('SELECT attempts FROM {dungeoncrawler_content_district_jobs}')->fetchField());
    // Once a working connector service commits the connector, the blocked job
    // resumes to ready without re-dispatching the copy executor.
    $saved_connectors = [];
    $working = $this->createMock(ConnectorDefinitionService::class);
    $working->method('assertInterDistrictH3Adjacency');
    $database = $this->database;
    $working->method('saveCampaignConnector')->willReturnCallback(function (int $campaign_id, array $data) use (&$saved_connectors, $database): string {
      $saved_connectors[] = $data;
      $database->insert('dc_campaign_connections')->fields([
        'campaign_id' => $campaign_id,
        'connection_id' => $data['connection_id'],
        'dungeon_id' => $data['dungeon_id'],
        'to_dungeon_id' => $data['to_dungeon_id'],
        'world_id' => $data['world_id'],
        'from_level_id' => $data['from_level_id'],
        'to_level_id' => $data['to_level_id'],
        'kind' => $data['kind'],
        'direction' => $data['direction'],
        'state' => $data['state'],
        'is_passable' => 1,
        'source_connection_id' => $data['connection_id'],
        'created' => 1,
        'updated' => 1,
      ])->execute();
      return (string) $data['connection_id'];
    });
    $resumed = $this->loader($working)->load(1, 'world-a', 0, 'context-a', [$district_a])[$district_a];
    $this->assertSame('ready', $resumed['state'], $resumed['message']);
    $this->assertCount(1, $saved_connectors);
    $this->assertSame(1, (int) $this->database->query("SELECT COUNT(*) FROM {dc_campaign_connections} WHERE connection_id = 'conn-stairs'")->fetchField());
    $resumed_job = $this->loader($working)->loadJobState(1, 'world-a', 0, 'context-a', $district_a);
    $this->assertSame(DistrictJobLedger::STATUS_READY, $resumed_job['status']);
    $this->assertSame(DistrictJobLedger::READINESS_READY, $resumed_job['readiness_status']);
    $this->assertNull($resumed_job['last_error']);
    $this->assertSame($runtime_a, $resumed_job['receipt_ref']);
    $this->assertSame(1, (int) $this->database->query('SELECT attempts FROM {dungeoncrawler_content_district_jobs}')->fetchField());
  }

  public function testFailedWhenPublishedSourceOrCopyIsInvalid(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    // Package exists but no published source dungeon row matches it.
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex, NULL, 10, FALSE);
    $loader = $this->loader();
    $missing = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('missing', $missing['state']);
    $this->assertNull($missing['version']);
    $this->assertNull($missing['retryAfter']);
    $this->assertStringContainsString('No published district package', $missing['message']);
    $this->assertNull($loader->loadJobState(1, 'world-a', 0, 'context-a', $district));
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());

    // Publishing the dungeon row lets the next attempt copy and become ready.
    $this->registerPublishedDungeon('district-a', 'version-a', 'world-a', 0, $hex[0]['h3']);
    $queued = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('loading', $queued['state'], $queued['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district));
    $ok = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('ready', $ok['state'], $ok['message']);

    // A copy failure inside the transaction is reported as failed and rolled back.
    $hex_c = $this->hexSet(45.0, -75.0);
    $district_c = H3SpatialHelper::h3CellParent($hex_c[0]['h3'], 10);
    $this->seedPackage('district-c', 'version-c', 'world-a', 0, 'context-a', $hex_c, NULL, 10, TRUE, static function (array $payload): array {
      $payload['room_row']['layout_data']['hexes'][1]['h3_index_res14'] = $payload['room_row']['layout_data']['hexes'][0]['h3_index_res14'];
      return $payload;
    });
    $failed_queued = $loader->load(1, 'world-a', 0, 'context-a', [$district_c])[$district_c];
    $this->assertSame('loading', $failed_queued['state'], $failed_queued['message']);
    $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district_c));
    $failed_copy = $loader->load(1, 'world-a', 0, 'context-a', [$district_c])[$district_c];
    $this->assertSame('failed', $failed_copy['state'], $failed_copy['message']);
    $this->assertNull($failed_copy['retryAfter']);
    $this->assertSame('published_district_copy_h3_surface_invalid', $failed_copy['message']);
    $this->assertSame(1, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());
    $failed_job = $loader->loadJobState(1, 'world-a', 0, 'context-a', $district_c);
    $this->assertNotNull($failed_job);
    $this->assertSame(DistrictJobLedger::STATUS_FAILED, $failed_job['status']);
    $this->assertSame(DistrictJobLedger::READINESS_FAILED, $failed_job['readiness_status']);
    $this->assertSame('published_district_copy_h3_surface_invalid', $failed_job['last_error']);
    $this->assertNull($failed_job['receipt_ref']);
  }

  public function testMalformedPackageIdentityHardFails(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex, NULL, 10, TRUE, static function (array $payload): array {
      $payload['world_id'] = 'world-b';
      return $payload;
    });
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('payload identity does not match its canonical identity columns');
    $this->loader()->load(1, 'world-a', 0, 'context-a', [$district]);
  }

  public function testDuplicateDistrictPackagesAreBlockedPerDistrict(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex, NULL, 10);
    // A second current published canonical dungeon claimed the same R10.
    $this->seedPackage('district-b', 'version-b', 'world-a', 0, 'context-a', $hex, NULL, 20);
    $result = $this->loader()->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('blocked', $result['state']);
    $this->assertStringContainsString('Canonical district identity is conflicted for district ' . $district, $result['message']);
    $this->assertSame(5, $result['retryAfter']);
    $this->assertNull($result['version']);
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());
    $this->assertSame([], $this->database->query('SELECT job_key FROM {dungeoncrawler_content_district_jobs}')->fetchAll());
  }

  public function testMigrationBlockedCanonicalOwnerIsBlocked(): void {
    $hex = $this->hexSet(40.0, -75.0);
    $district = H3SpatialHelper::h3CellParent($hex[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hex);
    $this->database->update('dungeoncrawler_content_dungeons')
      ->fields(['publication_status' => 'migration_blocked'])
      ->condition('dungeon_id', 'district-a')
      ->execute();

    $result = $this->loader()->load(1, 'world-a', 0, 'context-a', [$district])[$district];
    $this->assertSame('blocked', $result['state']);
    $this->assertStringContainsString('identity migration is blocked', $result['message']);
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dc_campaign_maps}')->fetchField());
  }

  public function testInvalidInputsAndStateContract(): void {
    $loader = $this->loader();
    $r14 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $r9 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 9);
    $cases = [
      ['native_h3_district_loader_campaign_invalid', fn() => $loader->load(0, 'world-a', 0, 'context-a', [])],
      ['native_h3_district_loader_world_invalid', fn() => $loader->load(1, ' ', 0, 'context-a', [])],
      ['native_h3_district_loader_level_invalid', fn() => $loader->load(1, 'world-a', -1, 'context-a', [])],
      ['native_h3_district_loader_context_invalid', fn() => $loader->load(1, 'world-a', 0, '', [])],
      ['native_h3_district_loader_requested_chunk_invalid', fn() => $loader->load(1, 'world-a', 0, 'context-a', ['not-a-chunk'])],
      ['native_h3_district_loader_requested_chunk_invalid', fn() => $loader->load(1, 'world-a', 0, 'context-a', [$r9])],
    ];
    foreach ($cases as [$message, $call]) {
      try {
        $call();
        $this->fail('Expected InvalidArgumentException ' . $message);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame($message, $exception->getMessage());
      }
    }

    $this->assertSame([], $loader->load(1, 'world-a', 0, 'context-a', []));
    $district = H3SpatialHelper::h3CellParent($r14, 10);
    $chunk11 = H3SpatialHelper::h3CellCenterIndex($r14, 11);
    $this->assertSame([$district], $loader->requestedDistricts([$district, $chunk11]));
    $this->assertSame([], $loader->requestedDistricts([]));
    $this->assertSame('ready', $loader->contractState(NativeH3DistrictLoader::STATE_READY));
    $this->assertSame('blocked', $loader->contractState(NativeH3DistrictLoader::STATE_BLOCKED));
    $this->assertSame('failed', $loader->contractState(NativeH3DistrictLoader::STATE_FAILED));
    foreach ([
      NativeH3DistrictLoader::STATE_QUEUED,
      NativeH3DistrictLoader::STATE_COPYING,
      NativeH3DistrictLoader::STATE_INDEXED,
      NativeH3DistrictLoader::STATE_CONNECTORIZING,
    ] as $state) {
      $this->assertSame('loading', $loader->contractState($state));
    }
    $this->expectException(\InvalidArgumentException::class);
    $loader->contractState('bogus');
  }

  public function testEmitStateReturnsEachJobReadinessContractEntry(): void {
    $loader = $this->loader();
    $district = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $district = H3SpatialHelper::h3CellParent($district, 10);
    $expected_contract = [
      NativeH3DistrictLoader::STATE_QUEUED => 'loading',
      NativeH3DistrictLoader::STATE_COPYING => 'loading',
      NativeH3DistrictLoader::STATE_INDEXED => 'loading',
      NativeH3DistrictLoader::STATE_CONNECTORIZING => 'loading',
      NativeH3DistrictLoader::STATE_READY => 'ready',
      NativeH3DistrictLoader::STATE_BLOCKED => 'blocked',
      NativeH3DistrictLoader::STATE_FAILED => 'failed',
    ];
    foreach ($expected_contract as $state => $contract) {
      $record = $loader->emitState(7, 'world-a', 2, 'context-a', $district, $state, 'version-x', 'Message ' . $state);
      $this->assertSame(['state', 'district_id', 'version', 'job_key', 'retryAfter', 'message'], array_keys($record));
      $this->assertSame($contract, $record['state']);
      $this->assertSame($district, $record['district_id']);
      $this->assertSame('version-x', $record['version']);
      $this->assertSame($loader->jobKey(7, 'world-a', 2, 'context-a', $district), $record['job_key']);
      $this->assertSame('Message ' . $state, $record['message']);
      if (in_array($contract, ['loading', 'blocked'], TRUE)) {
        $this->assertNotNull($record['retryAfter']);
        $this->assertSame(5, $record['retryAfter']);
      }
      else {
        $this->assertNull($record['retryAfter']);
      }
      $this->assertNull($loader->loadJobState(7, 'world-a', 2, 'context-a', $district));
    }

    $r12 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 12);
    try {
      $loader->emitState(7, 'world-a', 2, 'context-a', $r12, NativeH3DistrictLoader::STATE_QUEUED, NULL, 'nope');
      $this->fail('Expected R12 district id to throw.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('native_h3_district_loader_district_id_invalid', $exception->getMessage());
    }
    try {
      $loader->emitState(7, 'world-a', 2, 'context-a', $district, 'bogus', NULL, 'nope');
      $this->fail('Expected invalid state to throw.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('native_h3_district_loader_state_invalid', $exception->getMessage());
    }
    try {
      $loader->emitState(7, 'world-a', 2, 'context-a', H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14), NativeH3DistrictLoader::STATE_QUEUED, NULL, 'nope');
      $this->fail('Expected R14 district id to throw.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('native_h3_district_loader_district_id_invalid', $exception->getMessage());
    }
  }

  /**
   * Seeds a canonical R14 room cell for an existing district source.
   */
  private function seedRoomCell(string $dungeon_id, string $h3): void {
    $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => $dungeon_id,
      'room_id' => $dungeon_id,
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'h3_index' => $h3,
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($h3, 11),
      'source_q' => 0,
      'source_r' => 0,
      'metadata' => '{}',
      'created' => 1,
      'updated' => 1,
    ])->execute();
  }

  /**
   * Seeds two adjacent-level districts plus a vertical connector and cells.
   *
   * @param array<string,mixed> $connector
   *   Connector column overrides.
   *
   * @return array{origin:string,target:string,origin_h3:string,target_h3:string}
   *   Seeded identities.
   */
  private function seedVerticalPair(array $connector = []): array {
    $hex_a = ['q' => 0, 'r' => 0, 'h3' => H3SpatialHelper::latLngToH3Index(40.75, -75.0, 14)];
    $origin = H3SpatialHelper::h3CellParent($hex_a['h3'], 10);
    $target_h3 = $this->adjacentDistrictCell($hex_a['h3']);
    $target = H3SpatialHelper::h3CellParent($target_h3, 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', [$hex_a]);
    $this->seedPackage('district-b', 'version-b', 'world-a', 1, 'context-a', [['q' => 0, 'r' => 0, 'h3' => $target_h3]]);
    $this->seedRoomCell('district-a', $hex_a['h3']);
    $this->seedRoomCell('district-b', $target_h3);
    $this->seedConnector('conn-stairs', $connector + [
      'dungeon_id' => 'district-a',
      'to_dungeon_id' => 'district-b',
      'world_id' => 'world-a',
      'from_level_id' => 0,
      'to_level_id' => 1,
      'from_room_id' => 'district-a',
      'to_room_id' => 'district-b',
      'from_h3_index_res14' => $hex_a['h3'],
      'to_h3_index_res14' => $target_h3,
      'kind' => 'stairs',
      'description' => 'Stairs',
      'travel_cost' => 1,
      'lock_data' => '{"locked":false}',
    ]);
    return ['origin' => $origin, 'target' => $target, 'origin_h3' => $hex_a['h3'], 'target_h3' => $target_h3];
  }

  public function testCanonicalDistrictByTupleReturnsPublishedIdentity(): void {
    $hexes = $this->hexSet(40.75, -75.0);
    $district = H3SpatialHelper::h3CellParent($hexes[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hexes);

    $loader = $this->loader();
    $identity = $loader->canonicalDistrictByTuple('world-a', 0, $district);
    $this->assertNotNull($identity);
    $this->assertSame('district-a', $identity['dungeon_id']);
    $this->assertSame('version-a', $identity['version_id']);
    $this->assertSame('world-a', $identity['world_id']);
    $this->assertSame(0, $identity['level_id']);
    $this->assertSame($district, $identity['district_h3']);
    $this->assertSame(10, $identity['h3_resolution']);
    $this->assertSame('context-a', $identity['map_context_id']);
    $this->assertSame($hexes[0]['h3'], $identity['entry_h3_index_res14']);
    $this->assertIsArray($identity['package']);
    $this->assertSame('district', $identity['package']['published']['aggregate']['kind']);

    // Wrong level, unknown world, and unknown district are absent.
    $this->assertNull($loader->canonicalDistrictByTuple('world-a', 1, $district));
    $this->assertNull($loader->canonicalDistrictByTuple('world-b', 0, $district));
    $this->assertNull($loader->canonicalDistrictByTuple('world-a', 0, H3SpatialHelper::h3CellParent($this->adjacentDistrictCell($hexes[0]['h3']), 10)));

    foreach ([
      fn() => $loader->canonicalDistrictByTuple('', 0, $district),
      fn() => $loader->canonicalDistrictByTuple('world-a', 0, $district, 11),
      fn() => $loader->canonicalDistrictByTuple('world-a', 0, $hexes[0]['h3']),
      fn() => $loader->canonicalDistrictByTuple('world-a', 0, 'not-a-cell'),
    ] as $index => $call) {
      try {
        $call();
        $this->fail('Expected invalid tuple to throw at case ' . $index);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringStartsWith('native_h3_district_loader_', $exception->getMessage());
      }
    }
  }

  public function testCanonicalTupleMustMatchPublishedEntryParent(): void {
    $entry = '8e2a134d4493a6f';
    $stale_anchor = '8e2a13489258007';
    $correct_district = H3SpatialHelper::h3CellParent($entry, 10);
    $stale_district = H3SpatialHelper::h3CellParent($stale_anchor, 10);
    $hexes = [['q' => -23, 'r' => 18, 'h3' => $entry]];

    $this->seedPackage('docks-stale', 'version-stale', 'Forseti', 0, 'absalom', $hexes, NULL, 10, FALSE);
    $this->registerPublishedDungeon('docks-stale', 'version-stale', 'Forseti', 0, $stale_anchor);
    $this->seedPackage('docks-corrected', 'version-corrected', 'Forseti', 0, 'absalom', $hexes);

    $loader = $this->loader();
    $correct = $loader->canonicalDistrictByTuple('Forseti', 0, $correct_district);
    $this->assertNotNull($correct);
    $this->assertSame('docks-corrected', $correct['dungeon_id']);
    $this->assertSame($correct['district_h3'], H3SpatialHelper::h3CellParent($correct['entry_h3_index_res14'], 10));
    $this->assertNotSame($correct_district, $stale_district);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Published district copy package version-stale payload identity does not match its canonical identity columns.');
    $loader->canonicalDistrictByTuple('Forseti', 0, $stale_district);
  }

  public function testCanonicalDistrictByTupleRejectsConflictAndBlockedMigration(): void {
    $hexes = $this->hexSet(40.75, -75.0);
    $district = H3SpatialHelper::h3CellParent($hexes[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hexes);
    $loader = $this->loader();

    // An unpublished row does not own the tuple.
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-draft',
      'published_version_id' => '',
      'publication_status' => 'unpublished',
      'world_id' => 'world-a',
      'level_id' => 5,
      'district_h3' => H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(41.0, -75.0, 14), 10),
      'h3_resolution' => 10,
    ])->execute();
    $this->assertNull($loader->canonicalDistrictByTuple('world-a', 5, H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(41.0, -75.0, 14), 10)));

    // Migration-blocked rows fail loudly instead of looking absent.
    $blocked_h3 = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(41.5, -75.0, 14), 10);
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-blocked',
      'published_version_id' => '',
      'publication_status' => 'migration_blocked',
      'world_id' => 'world-a',
      'level_id' => 2,
      'district_h3' => $blocked_h3,
      'h3_resolution' => 10,
    ])->execute();
    try {
      $loader->canonicalDistrictByTuple('world-a', 2, $blocked_h3);
      $this->fail('Expected blocked migration to throw.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('migration is blocked', $exception->getMessage());
    }

    // Two published owners for one world+level+R10 tuple is a conflict.
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-a-duplicate',
      'published_version_id' => 'version-a',
      'publication_status' => 'published',
      'world_id' => 'world-a',
      'level_id' => 0,
      'district_h3' => $district,
      'h3_resolution' => 10,
    ])->execute();
    try {
      $loader->canonicalDistrictByTuple('world-a', 0, $district);
      $this->fail('Expected conflicted tuple to throw.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('Canonical district identity is conflicted', $exception->getMessage());
      $this->assertStringContainsString('district-a', $exception->getMessage());
    }
    // A row at another resolution does not own the R10 tuple.
    $this->database->delete('dungeoncrawler_content_dungeons')->condition('dungeon_id', 'district-a-duplicate')->execute();
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-a-r11',
      'published_version_id' => 'version-a-r11',
      'publication_status' => 'published',
      'world_id' => 'world-a',
      'level_id' => 0,
      'district_h3' => $district,
      'h3_resolution' => 11,
    ])->execute();
    $identity = $loader->canonicalDistrictByTuple('world-a', 0, $district);
    $this->assertNotNull($identity);
    $this->assertSame('district-a', $identity['dungeon_id']);
  }

  public function testCanonicalDistrictByTupleRejectsMissingOrNonDistrictPackage(): void {
    $hexes = $this->hexSet(40.75, -75.0);
    $district = H3SpatialHelper::h3CellParent($hexes[0]['h3'], 10);
    $this->registerPublishedDungeon('district-ghost', 'version-ghost', 'world-a', 0, $hexes[0]['h3']);
    $loader = $this->loader();
    try {
      $loader->canonicalDistrictByTuple('world-a', 0, $district);
      $this->fail('Expected missing package to throw.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('district-ghost', $exception->getMessage());
    }

    $this->database->delete('dungeoncrawler_content_dungeons')->execute();
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hexes, NULL, 10, TRUE, function (array $payload): array {
      $payload['kind'] = 'settlement';
      return $payload;
    });
    try {
      $loader->canonicalDistrictByTuple('world-a', 0, $district);
      $this->fail('Expected non-district package to throw.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('missing or not a district', $exception->getMessage());
    }
  }

  public function testDiscoverIgnoresNonR10IdentityRows(): void {
    $hexes = $this->hexSet(40.75, -75.0);
    $district = H3SpatialHelper::h3CellParent($hexes[0]['h3'], 10);
    $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hexes);
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-a-r11',
      'published_version_id' => 'version-a',
      'publication_status' => 'published',
      'world_id' => 'world-a',
      'level_id' => 0,
      'district_h3' => $district,
      'h3_resolution' => 11,
    ])->execute();
    try {
      $loader = $this->loader();
      $queued = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
      $this->assertSame('loading', $queued['state'], $queued['message']);
      $this->assertTrue($this->processPendingAuthoredCopy($loader, 1, 'world-a', 0, $district));
      $entry = $loader->load(1, 'world-a', 0, 'context-a', [$district])[$district];
      $this->assertSame('ready', $entry['state'], $entry['message']);
      $this->assertSame('district-a', $entry['source_id']);
    }
    finally {
      $this->database->delete('dungeoncrawler_content_dungeons')->condition('dungeon_id', 'district-a-r11')->execute();
    }
  }

  public function testPackageIdentityValidationRejectsHexesAndCellsOutsideDistrict(): void {
    $hexes = $this->hexSet(40.75, -75.0);
    $district = H3SpatialHelper::h3CellParent($hexes[0]['h3'], 10);
    $outside = $this->adjacentDistrictCell($hexes[0]['h3']);
    $loader = $this->loader();

    $cases = [
      'surface hex outside' => [
        function (array $payload) use ($outside): array {
          $payload['room_row']['layout_data']['hexes'][1]['h3_index_res14'] = $outside;
          return $payload;
        },
        'contains a hex outside district ' . $district,
      ],
      'no surface hexes' => [
        function (array $payload): array {
          $payload['room_row']['layout_data']['hexes'] = [];
          return $payload;
        },
        'has no surface hexes for district ' . $district,
      ],
      'connector cell outside' => [
        function (array $payload) use ($outside): array {
          $payload['published']['connectors'][] = ['from_h3_index_res14' => $outside];
          return $payload;
        },
        'connectors:0.from_h3_index_res14 H3 cell ' . $outside . ' does not belong to district ' . $district,
      ],
      'room placement cell outside' => [
        function (array $payload) use ($outside): array {
          $payload['published']['aggregate']['room_placements'][] = ['h3_index_res14' => $outside];
          return $payload;
        },
        'room_placements:0.h3_index_res14 H3 cell ' . $outside . ' does not belong to district ' . $district,
      ],
      'layout group cell outside' => [
        function (array $payload) use ($outside): array {
          $payload['room_row']['layout_data']['groups'][] = ['cells' => [['h3_index_res14' => $outside]]];
          return $payload;
        },
        'layout:0.cells.0 H3 cell ' . $outside . ' does not belong to district ' . $district,
      ],
    ];
    foreach ($cases as $name => [$mutate, $expected]) {
      $this->database->delete('dungeoncrawler_content_dungeons')->execute();
      $this->database->delete('dungeoncrawler_content_district_copy_packages')->execute();
      $this->seedPackage('district-a', 'version-a', 'world-a', 0, 'context-a', $hexes, NULL, 10, TRUE, $mutate);
      try {
        $loader->canonicalDistrictByTuple('world-a', 0, $district);
        $this->fail('Expected package identity failure for ' . $name);
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString($expected, $exception->getMessage(), $name);
      }
      try {
        $loader->load(1, 'world-a', 0, 'context-a', [$district]);
        $this->fail('Expected discover identity failure for ' . $name);
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString($expected, $exception->getMessage(), $name);
      }
    }
  }

  public function testVerticalNeighborhoodEligibilityAcceptsTraversableVerticalTransition(): void {
    $seeded = $this->seedVerticalPair();
    $loader = $this->loader();
    $decision = $loader->verticalNeighborhoodEligibility(
      'world-a', 0, $seeded['origin'], 1, $seeded['target'], 'district-a', 'district-b',
    );
    $this->assertSame('eligible', $decision['status']);
    $this->assertSame('vertical_canonical_transition', $decision['reason']);
    $this->assertSame(['conn-stairs'], $decision['connection_ids']);

    // Without explicit source ids the canonical districts resolve the same way.
    $anonymous = $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['target']);
    $this->assertSame('eligible', $anonymous['status']);

    // One-way drops are vertical traversal too.
    $this->database->delete('dungeoncrawler_content_connections')->execute();
    $this->seedConnector('conn-drop', [
      'dungeon_id' => 'district-b', 'to_dungeon_id' => 'district-a', 'world_id' => 'world-a',
      'from_level_id' => 1, 'to_level_id' => 0, 'from_h3_index_res14' => $seeded['target_h3'],
      'to_h3_index_res14' => $seeded['origin_h3'], 'kind' => 'one_way_drop', 'direction' => 'one_way',
      'default_state' => 'open',
    ]);
    $drop = $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['target']);
    $this->assertSame('eligible', $drop['status']);
    $this->assertSame(['conn-drop'], $drop['connection_ids']);
  }

  public function testVerticalNeighborhoodEligibilityReturnsNotApplicableWithoutTraversableTransition(): void {
    $loader = $this->loader();
    $seeded = $this->seedVerticalPair();
    $args = ['world-a', 0, $seeded['origin'], 1, $seeded['target']];
    $this->assertSame('eligible', $loader->verticalNeighborhoodEligibility(...$args)['status']);

    // Destroyed, non-vertical, and mis-levelled connectors do not count.
    foreach ([
      'destroyed' => ['default_state' => 'destroyed'],
      'door kind' => ['kind' => 'door'],
      'level mismatch' => ['from_level_id' => 0, 'to_level_id' => 2],
      'direction unsupported' => ['direction' => 'reverse'],
    ] as $label => $override) {
      $this->database->delete('dungeoncrawler_content_connections')->execute();
      $this->seedConnector('conn-stairs', $override + [
        'dungeon_id' => 'district-a', 'to_dungeon_id' => 'district-b', 'world_id' => 'world-a',
        'from_level_id' => 0, 'to_level_id' => 1, 'from_h3_index_res14' => $seeded['origin_h3'],
        'to_h3_index_res14' => $seeded['target_h3'], 'kind' => 'stairs', 'default_state' => 'open',
      ]);
      $decision = $loader->verticalNeighborhoodEligibility(...$args);
      $this->assertSame('not_applicable', $decision['status'], $label);
      $this->assertSame('no_traversable_vertical_transition', $decision['reason'], $label);
    }

    // Missing canonical connector: no transition.
    $this->database->delete('dungeoncrawler_content_connections')->execute();
    $none = $loader->verticalNeighborhoodEligibility(...$args);
    $this->assertSame('not_applicable', $none['status']);
    $this->assertSame('no_traversable_vertical_transition', $none['reason']);

    // Missing room cell commit breaks traversability.
    $this->seedConnector('conn-stairs', [
      'dungeon_id' => 'district-a', 'to_dungeon_id' => 'district-b', 'world_id' => 'world-a',
      'from_level_id' => 0, 'to_level_id' => 1, 'from_h3_index_res14' => $seeded['origin_h3'],
      'to_h3_index_res14' => $seeded['target_h3'], 'kind' => 'stairs', 'default_state' => 'open',
    ]);
    $this->database->delete('dungeoncrawler_content_h3_room_cells')->condition('dungeon_id', 'district-b')->execute();
    $no_cell = $loader->verticalNeighborhoodEligibility(...$args);
    $this->assertSame('not_applicable', $no_cell['status']);
    $this->assertSame('no_traversable_vertical_transition', $no_cell['reason']);
    $this->seedRoomCell('district-b', $seeded['target_h3']);

    // Non-adjacent R14 endpoints are rejected even when both cells exist.
    $this->database->delete('dungeoncrawler_content_connections')->execute();
    $far = NULL;
    foreach (H3SpatialHelper::h3GridDisk($seeded['target_h3'], 2) as $candidate) {
      if (H3SpatialHelper::h3CellParent($candidate, 10) === $seeded['target']
        && $candidate !== $seeded['target_h3']
        && !in_array($candidate, H3SpatialHelper::h3GridDisk($seeded['origin_h3'], 1), TRUE)) {
        $far = $candidate;
        break;
      }
    }
    $this->assertNotNull($far, 'Expected a non-adjacent cell inside the target district.');
    $this->seedRoomCell('district-b', $far);
    $this->seedConnector('conn-stairs', [
      'dungeon_id' => 'district-a', 'to_dungeon_id' => 'district-b', 'world_id' => 'world-a',
      'from_level_id' => 0, 'to_level_id' => 1, 'from_h3_index_res14' => $seeded['origin_h3'],
      'to_h3_index_res14' => $far, 'kind' => 'stairs', 'default_state' => 'open',
    ]);
    $non_adjacent = $loader->verticalNeighborhoodEligibility(...$args);
    $this->assertSame('not_applicable', $non_adjacent['status']);
    $this->assertSame('no_traversable_vertical_transition', $non_adjacent['reason']);

    // Non-vertical tuples are not applicable.
    $this->assertSame('invalid_vertical_tuple', $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 2, $seeded['target'])['reason']);
    $this->assertSame('invalid_vertical_tuple', $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 0, $seeded['target'])['reason']);
    $this->assertSame('invalid_vertical_tuple', $loader->verticalNeighborhoodEligibility('', 0, $seeded['origin'], 1, $seeded['target'])['reason']);

    // Missing or mismatched canonical districts are not applicable.
    $this->assertSame('canonical_district_missing', $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['origin'])['reason']);
    $this->assertSame('origin_district_mismatch', $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['target'], 'district-z')['reason']);
    $this->assertSame('target_district_mismatch', $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['target'], 'district-a', 'district-z')['reason']);
  }

  public function testVerticalNeighborhoodEligibilityBlocksOnConflictedTupleAndReportsMissingTables(): void {
    $seeded = $this->seedVerticalPair();
    $loader = $this->loader();
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-b-duplicate',
      'published_version_id' => 'version-b',
      'publication_status' => 'published',
      'world_id' => 'world-a',
      'level_id' => 1,
      'district_h3' => $seeded['target'],
      'h3_resolution' => 10,
    ])->execute();
    $blocked = $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['target']);
    $this->assertSame('blocked', $blocked['status']);
    $this->assertStringContainsString('Canonical district identity is conflicted', $blocked['reason']);

    $this->database->delete('dungeoncrawler_content_dungeons')->condition('dungeon_id', 'district-b-duplicate')->execute();
    $this->database->delete('dungeoncrawler_content_connections')->execute();
    // Without a connector the same pair is not applicable.
    $none = $loader->verticalNeighborhoodEligibility('world-a', 0, $seeded['origin'], 1, $seeded['target']);
    $this->assertSame('not_applicable', $none['status']);
    $this->assertSame('no_traversable_vertical_transition', $none['reason']);
  }


  public function testProvenanceContractRequiresDistrictNameAndEmitsExplicitFields(): void {
    $package = [
      'source_dungeon_id' => 'district-x',
      'source_version_id' => 'version-x',
      'published' => [
        'aggregate' => [
          'kind' => 'district',
          'name' => 'East Reach',
          'metadata' => [
            'provenance' => ['source' => 'dungeon_editor'],
            'compiled_surface' => ['hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]],
          ],
          'room_placements' => [
            ['placement_id' => 'ground', 'room_id' => 'district-x'],
            ['placement_id' => 'upper', 'room_id' => 'room-u'],
          ],
        ],
      ],
    ];
    $loader = $this->loader();
    $provenance = $loader->provenanceForPackage($package, ['dungeon_id' => 'district-x', 'version_id' => 'version-x']);
    $this->assertSame('East Reach', $provenance['district_name']);
    $this->assertSame('generated', $provenance['canonical_source_kind']);
    $this->assertSame('district_editor', $provenance['generation_path']);
    $this->assertSame(2, $provenance['realized_room_count']);
    $this->assertSame(2, $provenance['realized_cell_count']);
    $this->assertSame([], $provenance['storyline_refs']);
    $this->assertNotSame('', $provenance['canonical_source_reason']);

    $package['published']['aggregate']['name'] = '';
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('native_h3_district_provenance_contract_error:district_name_missing');
    $loader->provenanceForPackage($package, ['dungeon_id' => 'district-x', 'version_id' => 'version-x']);
  }

  public function testCopyPackageIdentityValidationRejectsForeignEntryStartAndNonR14Cells(): void {
    $hexes = $this->hexSet(41.2, -75.3);
    $entry = $hexes[0]['h3'];
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $foreign_hexes = $this->hexSet(41.5, -75.6);
    $foreign_entry = $foreign_hexes[0]['h3'];
    $foreign_district = H3SpatialHelper::h3CellParent($foreign_entry, 10);
    $this->assertNotSame($district, $foreign_district);

    $with_start = function (array $payload) use ($district): array {
      $payload['start_location'] = [
        'world_id' => 'world-identity',
        'level_id' => 0,
        'district_id' => H3SpatialHelper::h3CellParent($payload['entry_h3_index_res14'], 10),
        'tactical_hex_id' => $payload['entry_h3_index_res14'],
      ];
      return $payload;
    };

    // Valid package with a matching start location resolves through the tuple.
    $this->seedPackage('ok-identity', 'ok-v', 'world-identity', 0, 'ctx-ok', $hexes, $entry, 10, TRUE, $with_start);
    $this->assertNotNull($this->loader()->canonicalDistrictByTuple('world-identity', 0, $district));

    $cases = [
      'entry H3 cell does not belong to district' => [fn(array $p) => array_merge($p, ['entry_h3_index_res14' => $foreign_entry]), $district],
      'start location does not belong' => [fn(array $p) => array_merge($with_start($p), ['start_location' => ['district_id' => '8a2a121498e7fff'] + $with_start($p)['start_location']]), $district],
      'start tactical cell does not belong' => [fn(array $p) => array_merge($with_start($p), ['start_location' => ['tactical_hex_id' => $foreign_entry] + $with_start($p)['start_location']]), $district],
      'invalid start location identity' => [fn(array $p) => array_merge($p, ['start_location' => 'not-an-array']), $district],
    ];
    $index = 0;
    foreach ($cases as $message => [$mutate, $tuple_district]) {
      $index++;
      $this->seedPackage('bad-identity-' . $index, 'bad-v-' . $index, 'world-identity', 0, 'ctx-' . $index, $hexes, $entry, 10 + $index, FALSE, $mutate);
      try {
        $this->loader()->canonicalDistrictByTuple('world-identity', 0, $tuple_district);
        $this->fail('Expected identity rejection: ' . $message);
      }
      catch (\RuntimeException $e) {
        $this->assertStringContainsString($message, $e->getMessage());
      }
    }
  }
}
