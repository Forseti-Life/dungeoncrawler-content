<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-018 receipt lifecycle adapter/facade.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationReceiptAdapterTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';
  private const R8 = '882a134d45fffff';

  private Connection $database;
  private DistrictGenerationReceiptAdapter $adapter;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_generation_receipts} (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $cache = new ElevationCacheRepository($this->database);
    $ledger = new ElevationJobLedger($this->database, $lock);
    $resolver = new class([self::R8 => $this->regionRow()]) extends GeographicRegionResolver {

      public function __construct(private array $rows) {
        parent::__construct(NULL);
      }

      public function resolveH8Regions(): array {
        return $this->rows;
      }

    };
    $coordinator = new DistrictGenerationCoordinator($resolver, $cache, $ledger);
    $repository = new DistrictGenerationReceiptRepository($this->database, $lock);
    $this->adapter = new DistrictGenerationReceiptAdapter($coordinator, $repository);
  }

  public function testPreviewReceiptLifecycleRecordsArtifactsReadinessAndLoads(): void {
    $request = $this->request();
    $created = $this->adapter->createPreviewReceipt($request);
    $this->assertTrue($created['created']);
    $this->assertSame(DistrictGenerationReceiptRepository::SCHEMA_VERSION, $created['receipt']['schema_version']);
    $this->assertSame('pending', $created['receipt']['readiness']['status']);
    $this->assertFalse($created['receipt']['readiness']['ready']);
    $this->assertSame(['elevation_pending'], $created['receipt']['readiness']['blockers']);
    $this->assertSame([], $created['receipt']['child_artifacts']);
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_district_generation_receipts'));

    $checksum = str_repeat('a', 64);
    $with_map = $this->adapter->recordChildArtifact($created, [
      'artifact_id' => 'district-map-0001',
      'artifact_type' => 'district_map',
      'artifact_version' => '1',
      'status' => 'ready',
      'uri' => 'public://generated/district-map-0001.json',
      'checksum' => $checksum,
    ]);
    $this->assertSame($created['request_hash'], $with_map['request_hash']);
    $this->assertCount(1, $with_map['receipt']['child_artifacts']);
    $this->assertSame('district-map-0001', $with_map['receipt']['child_artifacts'][0]['artifact_id']);

    $with_layout = $this->adapter->recordChildArtifact([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => strtoupper(self::R10),
    ], [
      'artifact_id' => 'district-layout-0001',
      'artifact_type' => 'district_layout',
      'artifact_version' => '1',
      'status' => 'pending',
    ]);
    $this->assertCount(2, $with_layout['receipt']['child_artifacts']);

    $resumed = $this->adapter->createPreviewReceipt($request);
    $this->assertFalse($resumed['created']);
    $this->assertSame($created['request_hash'], $resumed['request_hash']);
    $this->assertCount(2, $resumed['receipt']['child_artifacts']);
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_district_generation_receipts'));

    $readiness = [
      'status' => 'ready',
      'ready' => TRUE,
      'blockers' => [],
      'completed_at' => '2026-01-02T03:04:05Z',
    ];
    $ready = $this->adapter->updateReadiness($resumed, $readiness);
    ksort($readiness);
    $this->assertSame($readiness, $ready['receipt']['readiness']);
    $this->assertCount(2, $ready['receipt']['child_artifacts']);
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_district_generation_receipts'));

    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($loaded);
    $this->assertSame($ready['receipt_hash'], $loaded['receipt_hash']);
    $this->assertSame($ready['receipt'], $loaded['receipt']);
    $this->assertNull($this->adapter->load('8', 'Forseti', 0, self::R10));
    $this->assertNull($this->adapter->load(NULL, 'Forseti', 0, self::R10));

    try {
      $this->adapter->updateReadiness($loaded, [
        'status' => 'blocked',
        'ready' => FALSE,
        'blockers' => ['elevation_pending'],
      ]);
      $this->fail('Ready receipts must be terminal.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_ready_terminal', $exception->getMessage());
    }

    $this->assertSame(0, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_elevation_jobs'));
  }

  public function testPublicationReceiptPreservesOtherBlockers(): void {
    $receipt = $this->adapter->createPublicationReceipt($this->request());
    $this->assertSame(['elevation_pending', 'publication_pending'], $receipt['receipt']['readiness']['blockers']);
    try {
      $this->adapter->completePublicationReceipt($receipt);
      $this->fail('A publication artifact is required.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_publication_artifact_missing', $exception->getMessage());
    }
    $receipt = $this->adapter->recordChildArtifact($receipt, [
      'artifact_id' => 'version-1',
      'artifact_type' => 'publication',
      'artifact_version' => '1.0.0',
      'status' => 'ready',
    ]);
    $completed = $this->adapter->completePublicationReceipt($receipt);
    $this->assertSame(['elevation_pending'], $completed['receipt']['readiness']['blockers']);
    $this->assertFalse($completed['receipt']['readiness']['ready']);
  }

  public function testPublicationReceiptDoesNotBecomeReadyBeforeArtifact(): void {
    $center = H3SpatialHelper::h3CellCenter(self::R10);
    $entry = H3SpatialHelper::latLngToH3Index($center['latitude'], $center['longitude'], 14);
    $insert = $this->database->insert('dungeoncrawler_content_elevation_r14_lookup')
      ->fields(['h3_index_r14', 'elevation_meters', 'fetched_at']);
    foreach (H3SpatialHelper::districtTacticalCells($entry) as $h3) {
      $insert->values([$h3, 10.0, time()]);
    }
    $insert->execute();

    $receipt = $this->adapter->createPublicationReceipt($this->request());
    $this->assertSame(['publication_pending'], $receipt['receipt']['readiness']['blockers']);
    $this->assertFalse($receipt['receipt']['readiness']['ready']);
    $receipt = $this->adapter->recordChildArtifact($receipt, [
      'artifact_id' => 'version-1',
      'artifact_type' => 'publication',
      'artifact_version' => '1.0.0',
      'status' => 'ready',
    ]);
    $completed = $this->adapter->completePublicationReceipt($receipt);
    $this->assertSame('ready', $completed['receipt']['readiness']['status']);
    $this->assertTrue($completed['receipt']['readiness']['ready']);
  }

  public function testStateMutationsRequireExistingReceiptAndValidPayloads(): void {
    $identity = [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => self::R10,
    ];

    try {
      $this->adapter->updateReadiness($identity, [
        'status' => 'ready',
        'ready' => TRUE,
        'blockers' => [],
      ]);
      $this->fail('Unknown receipts must not be updated.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_not_found', $exception->getMessage());
    }

    $created = $this->adapter->createPreviewReceipt($this->request());

    try {
      $this->adapter->updateReadiness($created, [
        'status' => 'ready',
        'ready' => TRUE,
        'blockers' => ['elevation_pending'],
      ]);
      $this->fail('Ready readiness with blockers must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district_generation_receipt_state_invalid', $exception->getMessage());
    }

    try {
      $this->adapter->recordChildArtifact($created, ['artifact_type' => 'district_map']);
      $this->fail('Artifacts without an artifact_id must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district_generation_receipt_artifact_invalid', $exception->getMessage());
    }

    try {
      $this->adapter->recordChildArtifact(['world_id' => 'Forseti'], [
        'artifact_id' => 'district-map-0001',
        'artifact_type' => 'district_map',
        'artifact_version' => '1',
        'status' => 'ready',
      ]);
      $this->fail('Incomplete receipt identity must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('district_generation_receipt_identity_invalid', $exception->getMessage());
    }

    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($loaded);
    $this->assertSame($created['receipt_hash'], $loaded['receipt_hash']);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
    $this->assertSame('pending', $loaded['receipt']['readiness']['status']);
  }

  public function testAdapterSourceContainsNoCanonicalOrDistrictMutationCalls(): void {
    $reflection = new \ReflectionClass(DistrictGenerationReceiptAdapter::class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    $code = '';
    foreach (token_get_all($source) as $token) {
      if (is_array($token)) {
        if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE)) {
          continue;
        }
        $code .= $token[1];
      }
      else {
        $code .= $token;
      }
    }

    $forbidden = [
      'insert', 'update', 'delete', 'truncate', 'merge', 'upsert', 'select', 'query',
      'store', 'save', 'publish', 'createLocated', 'startTransaction', 'transaction',
      'commit', 'rollBack', 'acquire', 'release',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Adapter must not write canonical tables or publish districts.');
    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('EntityTypeManagerInterface', $code);
    $this->assertStringContainsString('->preview(', $code);
    $this->assertStringContainsString('->createOrResume(', $code);
    $this->assertStringContainsString('->recordChildArtifact(', $code);
    $this->assertStringContainsString('->updateState(', $code);
    $this->assertStringContainsString('->load(', $code);
  }

  private function request(array $overrides = []): array {
    return array_replace([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'city',
      'h3_r10' => self::R10,
      'source_scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
    ], $overrides);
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
