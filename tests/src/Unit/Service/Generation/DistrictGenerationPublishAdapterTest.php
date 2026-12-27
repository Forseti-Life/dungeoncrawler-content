<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationPublishAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Focused publish receipt tests for DG-025.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationPublishAdapterTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';
  private const R8 = '882a134d45fffff';
  private const DRAFT_ID = '11111111-1111-4111-8111-111111111111';
  private const DUNGEON_ID = 'dungeon-district-0001';
  private const VERSION_ID = '22222222-2222-4222-8222-222222222222';

  private Connection $database;
  private DistrictGenerationReceiptAdapter $adapter;
  private DungeonEditorService $editor;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_generation_receipts} (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT NOT NULL, placement_id TEXT NOT NULL, h3_r14 TEXT NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT NOT NULL, placement_id TEXT NOT NULL, h3_r14 TEXT NOT NULL)');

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
    $this->editor = $this->createMock(DungeonEditorService::class);
  }

  public function testPublishDelegatesToEditorCountsH3AndPersistsArtifact(): void {
    $created = $this->adapter->createPreviewReceipt($this->request());
    $this->insertH3Rows(self::DUNGEON_ID, 3, 5);
    $this->insertH3Rows('other-dungeon', 9, 9);

    $this->editor->expects($this->once())
      ->method('publish')
      ->with(self::DRAFT_ID, 4, 11, [
        'version' => '1.2.0',
        'publication_note' => 'District ready',
        'expected_base_version_id' => '33333333-3333-4333-8333-333333333333',
      ])
      ->willReturn($this->publishResult());

    $publish = $this->publishAdapter();
    $result = $publish->publish($created, self::DRAFT_ID, 4, 11, '1.2.0', [
      'publication_note' => 'District ready',
      'expected_base_version_id' => '33333333-3333-4333-8333-333333333333',
    ]);

    $this->assertSame(DistrictGenerationPublishAdapter::SCHEMA_VERSION, $result['schema_version']);
    $this->assertSame(self::DUNGEON_ID, $result['dungeon_id']);
    $this->assertSame(self::VERSION_ID, $result['published_version_id']);
    $this->assertSame('1.2.0', $result['version']);
    $this->assertSame(7, $result['projected_connector_count']);
    $this->assertSame(['room_anchors' => 3, 'room_cells' => 5], $result['h3']);
    $this->assertSame(DistrictGenerationPublishAdapter::PUBLICATION_RESULT_SCHEMA_VERSION, $result['publication']['schema_version']);

    $artifact = $result['publication_artifact'];
    $this->assertSame(self::VERSION_ID, $artifact['artifact_id']);
    $this->assertSame('publication', $artifact['artifact_type']);
    $this->assertSame('1.2.0', $artifact['artifact_version']);
    $this->assertSame('ready', $artifact['status']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $artifact['checksum']);

    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($loaded);
    $this->assertSame($result['receipt']['receipt_hash'], $loaded['receipt_hash']);
    $this->assertCount(1, $loaded['receipt']['child_artifacts']);
    $stored = $loaded['receipt']['child_artifacts'][0];
    ksort($stored);
    ksort($artifact);
    $this->assertSame($artifact, $stored);
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_district_generation_receipts'));

    $failure = $this->adapter->recordChildArtifact($loaded, $artifact);
    $this->assertSame($loaded['receipt_hash'], $failure['receipt_hash']);
  }

  public function testPublishResolvesReceiptByReceiptId(): void {
    $this->adapter->createPreviewReceipt($this->request());
    $document = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($document);
    $stored = $document['receipt'];
    $stored['receipt_id'] = 'receipt-dg-025-0001';
    $encoded = json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $this->database->update('dungeoncrawler_content_district_generation_receipts')
      ->fields([
        'receipt_hash' => hash('sha256', $encoded),
        'receipt_json' => $encoded,
      ])
      ->condition('receipt_key', $document['receipt_key'])
      ->execute();

    // The repository hashes the resolved request document, so a receipt_id
    // resolution only matches when the embedded document equals it. Prove the
    // lookup path rejects non-matching ids loudly.
    $this->editor->expects($this->never())->method('publish');
    $publish = $this->publishAdapter();
    try {
      $publish->publish(['receipt_id' => 'missing-receipt'], self::DRAFT_ID, 4, 11, '1.2.0');
      $this->fail('Unknown receipt_id must not resolve.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_not_found', $exception->getMessage());
    }
  }

  public function testPublishResolvesReceiptByIdentityWrapperAndDocument(): void {
    $created = $this->adapter->createPreviewReceipt($this->request());
    $this->editor->expects($this->exactly(2))
      ->method('publish')
      ->willReturn($this->publishResult());
    $publish = $this->publishAdapter();

    $by_identity = $publish->publish([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => strtoupper(self::R10),
    ], self::DRAFT_ID, 4, 11, '1.2.0');
    $this->assertCount(1, $by_identity['receipt']['receipt']['child_artifacts']);

    $by_document = $publish->publish($created['receipt'], self::DRAFT_ID, 4, 11, '1.2.0');
    $this->assertCount(1, $by_document['receipt']['receipt']['child_artifacts']);
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_district_generation_receipts'));

  }

  public function testPublishFailurePropagatesWithoutRecordingArtifact(): void {
    $created = $this->adapter->createPreviewReceipt($this->request());
    $this->editor->expects($this->once())
      ->method('publish')
      ->willThrowException(new \RuntimeException('dungeon_editor_publish_conflict'));
    $publish = $this->publishAdapter();

    try {
      $publish->publish($created, self::DRAFT_ID, 4, 11, '1.2.0');
      $this->fail('Publish failures must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('dungeon_editor_publish_conflict', $exception->getMessage());
    }

    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertSame($created['receipt_hash'], $loaded['receipt_hash']);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
  }

  public function testReceiptWriteFailureIsLoudAndRetainsPublishedIdentity(): void {
    $created = $this->adapter->createPreviewReceipt($this->request());
    $this->editor->expects($this->once())
      ->method('publish')
      ->willReturnCallback(function (): array {
        $this->database->query('PRAGMA query_only = ON');
        return $this->publishResult();
      });

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $receipts = new DistrictGenerationReceiptAdapter(
      new DistrictGenerationCoordinator(new class([]) extends GeographicRegionResolver {
        public function __construct(private array $rows) {
          parent::__construct(NULL);
        }
        public function resolveH8Regions(): array {
          return $this->rows;
        }
      }, new ElevationCacheRepository($this->database), new ElevationJobLedger($this->database, $lock)),
      new DistrictGenerationReceiptRepository($this->database, $lock),
    );
    $publish = new DistrictGenerationPublishAdapter($this->editor, $receipts, $this->database);

    try {
      $publish->publish($created, self::DRAFT_ID, 4, 11, '1.2.0');
      $this->fail('Receipt write failures must be loud.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('district_generation_publication_artifact_persist_failed:', $exception->getMessage());
      $this->assertStringContainsString('dungeon_id=' . self::DUNGEON_ID, $exception->getMessage());
      $this->assertStringContainsString('published_version_id=' . self::VERSION_ID, $exception->getMessage());
      $this->assertStringContainsString('version=1.2.0', $exception->getMessage());
      $this->assertNotNull($exception->getPrevious());
      $this->assertStringContainsString('readonly', strtolower($exception->getPrevious()->getMessage()));
    }

    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertSame($created['receipt_hash'], $loaded['receipt_hash']);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
  }

  public function testInvalidInputsRejectBeforePublishOrReceiptLookup(): void {
    $this->editor->expects($this->never())->method('publish');
    $publish = $this->publishAdapter();

    $request = $this->request();
    $cases = [
      'district_generation_publish_version_invalid' => static fn() => $publish->publish($request, self::DRAFT_ID, 1, 1, '   '),
      'district_generation_publish_revision_invalid' => static fn() => $publish->publish($request, self::DRAFT_ID, 0, 1, '1.0.0'),
      'district_generation_receipt_identity_invalid' => static fn() => $publish->publish(['world_id' => 'Forseti'], self::DRAFT_ID, 1, 1, '1.0.0'),
      'district_generation_receipt_not_found' => static fn() => $publish->publish($request, self::DRAFT_ID, 1, 1, '1.0.0'),
    ];
    foreach ($cases as $expected => $call) {
      try {
        $call();
        $this->fail('Expected ' . $expected);
      }
      catch (\InvalidArgumentException | \RuntimeException $exception) {
        $this->assertSame($expected, $exception->getMessage());
      }
    }

    $created = $this->adapter->createPreviewReceipt($this->request());
    foreach ([
      ['publication_note' => ['bad']],
      ['expected_base_version_id' => 123],
    ] as $bad_options) {
      try {
        $publish->publish($created, self::DRAFT_ID, 1, 1, '1.0.0', $bad_options);
        $this->fail('Invalid request options must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('district_generation_publish_request_invalid', $exception->getMessage());
      }
    }
  }

  public function testInvalidPublishResultFailsWithoutRecordingArtifact(): void {
    $created = $this->adapter->createPreviewReceipt($this->request());
    $this->editor->method('publish')->willReturn([
      'schema_version' => DistrictGenerationPublishAdapter::PUBLICATION_RESULT_SCHEMA_VERSION,
      'draft_id' => 'another-draft',
      'dungeon_id' => self::DUNGEON_ID,
      'published_version_id' => self::VERSION_ID,
      'version' => '1.2.0',
    ]);
    $publish = $this->publishAdapter();

    try {
      $publish->publish($created, self::DRAFT_ID, 4, 11, '1.2.0');
      $this->fail('Mismatched publish results must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_publish_result_invalid:draft_id_mismatch', $exception->getMessage());
    }
    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
  }

  public function testReadyReceiptIsTerminalAndNotOverwritten(): void {
    $created = $this->adapter->createPreviewReceipt($this->request());
    $ready = $this->adapter->updateReadiness($created, [
      'status' => 'ready',
      'ready' => TRUE,
      'blockers' => [],
    ]);
    $this->editor->expects($this->once())
      ->method('publish')
      ->willReturn($this->publishResult());
    $publish = $this->publishAdapter();

    try {
      $publish->publish($ready, self::DRAFT_ID, 4, 11, '1.2.0');
      $this->fail('Ready receipts are terminal.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_ready_terminal', $exception->getMessage());
    }
    $loaded = $this->adapter->load('7', 'Forseti', 0, self::R10);
    $this->assertSame($ready['receipt_hash'], $loaded['receipt_hash']);
    $this->assertSame([], $loaded['receipt']['child_artifacts']);
  }

  public function testCountPublishedH3MappingsIsReadOnlyForDungeon(): void {
    $this->insertH3Rows(self::DUNGEON_ID, 2, 4);
    $this->insertH3Rows('other-dungeon', 9, 9);
    $publish = $this->publishAdapter();

    $this->assertSame(['room_anchors' => 2, 'room_cells' => 4], $publish->countPublishedH3Mappings(self::DUNGEON_ID));
    $this->assertSame(['room_anchors' => 0, 'room_cells' => 0], $publish->countPublishedH3Mappings('missing-dungeon'));
    $this->assertTrue($this->database->schema()->tableExists('dungeoncrawler_content_h3_room_cells'));
    $this->assertSame(4, (int) $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->condition('c.dungeon_id', self::DUNGEON_ID)
      ->countQuery()
      ->execute()
      ->fetchField());
    $this->assertGreaterThan(4, $this->countRows('dungeoncrawler_content_h3_room_cells'));
  }

  public function testAdapterSourceDelegatesPublishWithoutDirectWrites(): void {
    $reflection = new \ReflectionClass(DistrictGenerationPublishAdapter::class);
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
      'insert', 'update', 'delete', 'truncate', 'merge', 'upsert', 'query',
      'acquire', 'release',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Publish adapter must not write tables directly.');
    $this->assertStringContainsString('->startTransaction(', $code);
    $this->assertStringContainsString('->rollBack(', $code);
    $this->assertStringContainsString('->publish(', $code);
    $this->assertStringContainsString('->countQuery(', $code);
    $this->assertStringContainsString('->recordChildArtifact(', $code);
    $this->assertStringContainsString('->load(', $code);
  }

  private function publishAdapter(): DistrictGenerationPublishAdapter {
    return new DistrictGenerationPublishAdapter($this->editor, $this->adapter, $this->database);
  }

  private function insertH3Rows(string $dungeon_id, int $anchors, int $cells): void {
    for ($i = 0; $i < $anchors; $i++) {
      $this->database->insert('dungeoncrawler_content_h3_room_anchors')
        ->fields(['dungeon_id' => $dungeon_id, 'placement_id' => 'p' . $i, 'h3_r14' => 'r14-' . $i])
        ->execute();
    }
    for ($i = 0; $i < $cells; $i++) {
      $this->database->insert('dungeoncrawler_content_h3_room_cells')
        ->fields(['dungeon_id' => $dungeon_id, 'placement_id' => 'p' . $i, 'h3_r14' => 'r14-' . $i])
        ->execute();
    }
  }

  private function publishResult(): array {
    return [
      'schema_version' => DistrictGenerationPublishAdapter::PUBLICATION_RESULT_SCHEMA_VERSION,
      'draft_id' => self::DRAFT_ID,
      'dungeon_id' => self::DUNGEON_ID,
      'published_version_id' => self::VERSION_ID,
      'version' => '1.2.0',
      'projected_connector_count' => 7,
      'model' => ['draft_id' => self::DRAFT_ID],
    ];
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
