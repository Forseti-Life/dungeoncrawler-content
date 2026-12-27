<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class DistrictGenerationReceiptRepositoryTest extends UnitTestCase {

  private Connection $database;
  private DistrictGenerationReceiptRepository $repository;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_generation_receipts} (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->repository = new DistrictGenerationReceiptRepository($this->database, $lock);
  }

  public function testCreateResumeAndImmutableRequestHash(): void {
    $request = $this->request();
    $reordered = $request;
    $reordered['seed_domains'] = array_reverse($reordered['seed_domains'], TRUE);
    $reordered['source_versions'] = array_reverse($reordered['source_versions'], TRUE);
    $reordered['metadata']['provenance'] = array_reverse($reordered['metadata']['provenance'], TRUE);

    $hash = $this->repository->requestHash($request);
    $this->assertSame($hash, $this->repository->requestHash($reordered));

    $created = $this->repository->create($request);
    $this->assertTrue($created['created']);
    $this->assertSame($hash, $created['request_hash']);
    $receipt = $created['receipt'];
    $this->assertSame(DistrictGenerationReceiptRepository::SCHEMA_VERSION, $receipt['schema_version']);
    $this->assertSame('pending', $receipt['elevation_state']['status']);
    $this->assertSame('pending', $receipt['validation']['status']);
    $this->assertFalse($receipt['validation']['valid']);
    $this->assertSame('pending', $receipt['readiness']['status']);
    $this->assertFalse($receipt['readiness']['ready']);
    $this->assertSame([], $receipt['child_artifacts']);

    $resumed = $this->repository->resume($reordered);
    $this->assertFalse($resumed['created']);
    $this->assertSame($hash, $resumed['request_hash']);
    $this->assertSame($created['receipt'], $resumed['receipt']);

    $again = $this->repository->createOrResume($request);
    $this->assertFalse($again['created']);
    $this->assertSame($hash, $again['request_hash']);
    $this->assertSame(1, (int) $this->database->select('dungeoncrawler_content_district_generation_receipts')->countQuery()->execute()->fetchField());

    $loaded = $this->repository->load('campaign-0001', 'Forseti', 0, '8a2a13b322a7fff');
    $this->assertNotNull($loaded);
    $this->assertSame($hash, $loaded['request_hash']);
    $this->assertNull($this->repository->load('campaign-0002', 'Forseti', 0, '8a2a13b322a7fff'));

    try {
      $this->repository->create($request);
      $this->fail('Duplicate create must fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_exists', $exception->getMessage());
    }

    $conflicting = $this->request();
    $conflicting['source_versions']['catalog'] = str_repeat('f', 64);
    $this->expectExceptionMessage('district_generation_receipt_request_conflict');
    $this->repository->resume($conflicting);
  }

  public function testUpdateStateChildArtifactsAndTerminalReady(): void {
    $request = $this->request();
    $created = $this->repository->create($request);
    $hash = $created['request_hash'];

    $updated = $this->repository->updateState($request, [
      'elevation_state' => [
        'status' => 'partial',
        'source_dataset' => 'usgs_3dep',
        'source_version' => '2026.1',
        'resolution_meters' => 10,
        'prefilled_cells' => 12,
        'total_cells' => 24,
        'confidence' => 0.5,
      ],
      'validation' => [
        'status' => 'passed',
        'valid' => TRUE,
        'errors' => [],
        'warnings' => ['sparse elevation coverage'],
        'validator_version' => 'district-validator-v1',
      ],
    ]);
    $this->assertSame('partial', $updated['receipt']['elevation_state']['status']);
    $this->assertSame('passed', $updated['receipt']['validation']['status']);
    $this->assertSame($hash, $updated['request_hash']);

    $checksum = str_repeat('a', 64);
    $with_artifact = $this->repository->recordChildArtifact($request, [
      'artifact_id' => 'district-artifact-1',
      'artifact_type' => 'district_map',
      'artifact_version' => '1',
      'status' => 'ready',
      'uri' => 'public://generated/district-0001.json',
      'checksum' => $checksum,
    ]);
    $this->assertCount(1, $with_artifact['receipt']['child_artifacts']);
    $with_artifact = $this->repository->recordChildArtifact($request, [
      'artifact_id' => 'district-artifact-1',
      'artifact_type' => 'district_map',
      'artifact_version' => '1',
      'status' => 'failed',
    ]);
    $this->assertSame('failed', $with_artifact['receipt']['child_artifacts'][0]['status']);

    // Passing the full persisted receipt as the request preserves the hash.
    $full_receipt_request = $with_artifact['receipt'];
    $this->assertSame($hash, $this->repository->requestHash($full_receipt_request));
    $ready = $this->repository->updateState($full_receipt_request, [
      'readiness' => [
        'status' => 'ready',
        'ready' => TRUE,
        'blockers' => [],
        'completed_at' => '2026-02-10T12:00:00+00:00',
      ],
    ]);
    $this->assertTrue($ready['receipt']['readiness']['ready']);
    $this->assertSame($hash, $ready['request_hash']);
    $this->assertSame('ready', $this->database->select('dungeoncrawler_content_district_generation_receipts')->fields('dungeoncrawler_content_district_generation_receipts', ['readiness_status'])->execute()->fetchField());

    try {
      $this->repository->updateState($request, [
        'elevation_state' => ['status' => 'ready'],
      ]);
      $this->fail('Ready receipts must be terminal.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_ready_terminal', $exception->getMessage());
    }
  }

  public function testConflictsAndInvalidInputsAreRejected(): void {
    $request = $this->request();
    $this->repository->create($request);

    $conflicting = $request;
    $conflicting['profile_id'] = 'desert';
    try {
      $this->repository->updateState($conflicting, ['elevation_state' => ['status' => 'ready']]);
      $this->fail('Immutable request mutation must be rejected.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_request_conflict', $exception->getMessage());
    }

    try {
      $this->repository->updateState($request, [
        'readiness' => ['status' => 'ready', 'ready' => TRUE, 'blockers' => ['validation']],
      ]);
      $this->fail('Ready readiness with blockers must be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district_generation_receipt_state_invalid', $exception->getMessage());
    }

    try {
      $this->repository->recordChildArtifact($request, [
        'artifact_id' => 'artifact-1',
        'artifact_type' => 'district_map',
        'artifact_version' => '1',
        'status' => 'ready',
        'checksum' => 'not-a-checksum',
      ]);
      $this->fail('Invalid artifact checksum must be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district_generation_receipt_state_invalid', $exception->getMessage());
    }

    try {
      $this->repository->updateState($request, ['metadata' => []]);
      $this->fail('Immutable state keys must be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district_generation_receipt_state_invalid', $exception->getMessage());
    }

    $bad = $this->request();
    $bad['h3_r10'] = '8a2a13b322a7ffff';
    try {
      $this->repository->createOrResume($bad);
      $this->fail('Malformed H3 cell must be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district_generation_receipt_request_invalid', $exception->getMessage());
    }

    try {
      $this->repository->resume($this->request(['campaign_id' => 'campaign-0002']));
      $this->fail('Unknown receipt must not resume.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_generation_receipt_not_found', $exception->getMessage());
    }
  }

  private function request(array $overrides = []): array {
    $request = [
      'schema_version' => DistrictGenerationReceiptRepository::SCHEMA_VERSION,
      'district_id' => 'district-0001',
      'campaign_id' => 'campaign-0001',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'forest',
      'h3_r8' => '8833e1d1e5fffff',
      'h3_r10' => '8a2a13b322a7fff',
      'seed_domains' => [
        'district' => str_repeat('1', 64),
        'layout' => str_repeat('2', 64),
        'terrain' => str_repeat('3', 64),
        'elevation' => str_repeat('4', 64),
        'population' => str_repeat('5', 64),
      ],
      'source_versions' => [
        'catalog' => str_repeat('b', 64),
        'koppen' => str_repeat('c', 64),
        'elevation' => str_repeat('d', 64),
      ],
      'metadata' => [
        'tags' => ['generated', 'district'],
        'provenance' => [
          'generator' => 'district-pipeline',
          'pipeline_version' => '1.0.0',
        ],
        'catalog_version' => str_repeat('a', 64),
        'map_context_id' => 'map-context-1',
        'world_id' => 'Forseti',
        'level_id' => 0,
        'ceiling_height_ft' => 12,
        'h3_origin' => [
          'latitude' => 64.1466,
          'longitude' => -21.9426,
        ],
      ],
    ];
    return array_replace($request, $overrides);
  }

}
