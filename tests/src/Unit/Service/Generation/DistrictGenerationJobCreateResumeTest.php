<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-017 create/resume generation job coordinator contract.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationJobCreateResumeTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';
  private const R8 = '882a134d45fffff';
  private const ANCHOR = '8e2a134d4470007';

  private Connection $database;
  private ElevationCacheRepository $cache;
  private ElevationJobLedger $ledger;
  private DistrictGenerationReceiptRepository $receipts;
  private DistrictGenerationCoordinator $coordinator;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_generation_receipts} (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');

    $this->cache = new ElevationCacheRepository($this->database);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new ElevationJobLedger($this->database, $lock);
    $this->receipts = new DistrictGenerationReceiptRepository($this->database, $lock);

    $region = [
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
    $resolver = new class([self::R8 => $region]) extends GeographicRegionResolver {

      public function __construct(private array $rows) {
        parent::__construct(NULL);
      }

      public function resolveH8Regions(): array {
        return $this->rows;
      }

    };
    $this->coordinator = new DistrictGenerationCoordinator($resolver, $this->cache, $this->ledger, $this->receipts);
  }

  public function testCreateCapturesReadinessTokensAndIdempotentReplayReusesReceipt(): void {
    $request = $this->request();
    $created = $this->coordinator->createOrResume($request);
    $receipt = $created['receipt'];

    $this->assertTrue($created['created']);
    $this->assertSame(1, $this->receiptCount());
    $this->assertSame('pending', $receipt['readiness']['status']);
    $this->assertFalse($receipt['readiness']['ready']);
    $this->assertSame([DistrictGenerationCoordinator::BLOCKER_ELEVATION_PENDING], $receipt['readiness']['blockers']);
    $this->assertSame('fill_district_elevation', $receipt['readiness']['next_action']);
    $this->assertSame('pending', $receipt['elevation_state']['status']);

    $tokens = $receipt['metadata']['provenance']['readiness_tokens'];
    $this->assertEquals([
      'profile_id' => 'city',
      'catalog_version' => $receipt['source_versions']['district_profile_catalog'],
      'dungeon_type' => 'city',
      'layout_algorithm' => 'city_center_cluster_v1',
    ], $tokens['profile']);
    $this->assertEquals([
      'h3_r8' => self::R8,
      'status' => 'resolved',
      'region_code' => 'REG-882A134D45FFFFF',
      'source_version' => 'resolver:canonical_geographic_region:h8:1',
    ], $tokens['region']);
    $this->assertEquals([
      'source_version' => DistrictGenerationCoordinator::ELEVATION_PROFILE_SCHEMA_VERSION,
      'job_request_hash' => NULL,
      'total_cells' => 2401,
    ], $tokens['elevation']);
    $this->assertEquals($tokens, $this->coordinator->readinessTokens($this->coordinator->preview($request)));

    $origin = H3SpatialHelper::h3CellCenter(self::R10);
    $equivalent = $this->request();
    unset($equivalent['h3_r10']);
    $equivalent['h3_origin'] = [
      'latitude' => (float) $origin['latitude'],
      'longitude' => (float) $origin['longitude'],
    ];
    $equivalent['profile_id'] = 'urban';
    $replayed = $this->coordinator->createOrResume($equivalent);

    $this->assertFalse($replayed['created']);
    $this->assertSame($created['receipt_key'], $replayed['receipt_key']);
    $this->assertSame($created['request_hash'], $replayed['request_hash']);
    $this->assertSame($created['receipt_hash'], $replayed['receipt_hash']);
    $this->assertSame($receipt, $replayed['receipt']);
    $this->assertSame(1, $this->receiptCount());
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_elevation_jobs'));
  }

  public function testConflictingPolicyFailsAndCreateResumeErrorsPropagate(): void {
    $request = $this->request();
    $this->coordinator->createOrResume($request);

    $conflicting = $this->request(['seed' => 54321]);
    try {
      $this->coordinator->createOrResume($conflicting);
      $this->fail('Conflicting seed policy must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_request_conflict', $exception->getMessage());
    }

    $profileConflict = $this->request(['profile_id' => 'forest']);
    try {
      $this->coordinator->resume($profileConflict);
      $this->fail('Conflicting profile policy must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_request_conflict', $exception->getMessage());
    }

    try {
      $this->coordinator->create($request);
      $this->fail('Duplicate create must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_exists', $exception->getMessage());
    }

    try {
      $this->coordinator->resume($this->request(['campaign_id' => 8]));
      $this->fail('Missing resume must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_not_found', $exception->getMessage());
    }

    $this->assertSame(1, $this->receiptCount());
  }

  public function testResumeReusesSameJobHashAcrossVolatileJobProgressAndReadyCapture(): void {
    $ledger_request = $this->ledgerRequest();
    $this->ledger->enqueue($ledger_request);
    $created = $this->coordinator->createOrResume($this->request());
    $receipt = $created['receipt'];

    $this->assertTrue($created['created']);
    $job_summary = $receipt['metadata']['provenance']['elevation_job'];
    $this->assertSame(['created', 'job_key'], array_keys($job_summary));
    $expected_hash = $this->ledger->requestHash($ledger_request);
    $this->assertSame($expected_hash, $receipt['source_versions']['elevation_job_request']);
    $this->assertSame($expected_hash, $receipt['metadata']['provenance']['readiness_tokens']['elevation']['job_request_hash']);
    $this->assertSame(
      $job_summary['job_key'],
      $this->ledger->status(7, 'Forseti', 0, self::R10)['job_key'] ?? NULL
    );

    $this->ledger->markRunning($ledger_request);
    $this->ledger->markReady($ledger_request, 'result:elevation:7');
    $resumed = $this->coordinator->createOrResume($this->request());

    $this->assertFalse($resumed['created']);
    $this->assertSame($created['request_hash'], $resumed['request_hash']);
    $this->assertSame($created['receipt_hash'], $resumed['receipt_hash']);
    $this->assertSame($receipt, $resumed['receipt']);
    $this->assertSame(1, $this->receiptCount());

    $cells = H3SpatialHelper::districtTacticalCells(self::ANCHOR);
    foreach (array_chunk($cells, 100) as $chunk) {
      $insert = $this->database->insert('dungeoncrawler_content_elevation_r14_lookup')->fields([
        'h3_index_r14',
        'elevation_meters',
        'dataset',
        'resolution_meters',
        'vertical_datum',
        'fetched_at',
      ]);
      foreach ($chunk as $cell) {
        $insert->values([
          'h3_index_r14' => $cell,
          'elevation_meters' => 42.5,
          'dataset' => 'ned10m',
          'resolution_meters' => 10.0,
          'vertical_datum' => 'NAVD88',
          'fetched_at' => time() - 60,
        ]);
      }
      $insert->execute();
    }

    $ready = $this->coordinator->createOrResume($this->request(['campaign_id' => 9]));
    $this->assertTrue($ready['created']);
    $this->assertSame('ready', $ready['receipt']['elevation_state']['status']);
    $this->assertSame('ready', $ready['receipt']['readiness']['status']);
    $this->assertTrue($ready['receipt']['readiness']['ready']);
    $this->assertSame([], $ready['receipt']['readiness']['blockers']);
    $this->assertSame(2401, $ready['receipt']['metadata']['provenance']['readiness_tokens']['elevation']['total_cells']);
    $this->assertNull($ready['receipt']['metadata']['provenance']['readiness_tokens']['elevation']['job_request_hash']);
    $this->assertSame(2, $this->receiptCount());
  }

  private function request(array $overrides = []): array {
    return array_replace([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'city',
      'h3_r10' => self::R10,
      'source_scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
      'seed' => 12345,
      'map_context_id' => 'map_context_01',
    ], $overrides);
  }

  private function ledgerRequest(): array {
    return [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => self::R10,
    ];
  }

  private function receiptCount(): int {
    return $this->countRows('dungeoncrawler_content_district_generation_receipts');
  }

  private function countRows(string $table): int {
    return (int) $this->database->select($table)->countQuery()->execute()->fetchField();
  }

}
