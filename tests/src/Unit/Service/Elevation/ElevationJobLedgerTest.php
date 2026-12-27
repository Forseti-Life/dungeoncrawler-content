<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Elevation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class ElevationJobLedgerTest extends UnitTestCase {

  private Connection $database;
  private ElevationJobLedger $ledger;
  private string $district;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new ElevationJobLedger($this->database, $lock);
    $this->district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
  }

  public function testEnqueueIsIdempotentWithImmutableRequestHash(): void {
    $first = $this->request(1, ['provider' => ['dataset' => 'mapzen', 'radius' => 2]]);
    $reordered = $this->request(1, ['provider' => ['radius' => 2, 'dataset' => 'mapzen']]);
    $hash = $this->ledger->requestHash($first);

    $this->assertSame($hash, $this->ledger->requestHash($reordered));
    $this->assertTrue($this->ledger->enqueue($first));
    $this->assertFalse($this->ledger->enqueue($reordered));
    $state = $this->ledger->status(1, 'world', 0, $this->district);
    $this->assertSame('pending', $state['status']);
    $this->assertSame($hash, $state['request_hash']);
    $this->assertSame(0, (int) $state['attempts']);
    $this->assertSame(1, (int) $this->database->select('dungeoncrawler_content_elevation_jobs')->countQuery()->execute()->fetchField());

    $this->expectExceptionMessage('elevation_job_request_conflict');
    $this->ledger->enqueue($this->request(1, ['provider' => ['dataset' => 'ned10m', 'radius' => 2]]));
  }

  public function testStateTransitionsFailureBoundingAndExplicitRetry(): void {
    $request = $this->request(1);
    $this->ledger->enqueue($request);
    $this->ledger->markRunning($request);
    $this->assertSame('running', $this->ledger->status(1, 'world', 0, $this->district)['status']);
    $this->assertSame(1, (int) $this->ledger->status(1, 'world', 0, $this->district)['attempts']);

    $this->ledger->markReady($request, 'result:elevation:1');
    $state = $this->ledger->status(1, 'world', 0, $this->district);
    $this->assertSame('ready', $state['status']);
    $this->assertSame('result:elevation:1', $state['result_ref']);
    $this->assertNull($state['last_error']);
    try {
      $this->ledger->retryFailed($request);
      $this->fail('Ready jobs must not be retried.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('elevation_job_retry_requires_failed_status', $exception->getMessage());
    }
    try {
      $this->ledger->markFailed($request, 'late failure');
      $this->fail('Terminal ready jobs must not fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('elevation_job_transition_invalid', $exception->getMessage());
    }

    $failed_request = $this->request(2);
    $this->ledger->enqueue($failed_request);
    $this->ledger->markRunning($failed_request);
    $this->ledger->markFailed($failed_request, str_repeat('x', 1500));
    $state = $this->ledger->status(2, 'world', 0, $this->district);
    $this->assertSame('failed', $state['status']);
    $this->assertNull($state['result_ref']);
    $this->assertSame(1000, strlen($state['last_error']));
    try {
      $this->ledger->markRunning($failed_request);
      $this->fail('Failed jobs require explicit retry.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('elevation_job_transition_invalid', $exception->getMessage());
    }

    $this->assertTrue($this->ledger->retryFailed($failed_request));
    $state = $this->ledger->status(2, 'world', 0, $this->district);
    $this->assertSame('pending', $state['status']);
    $this->assertNull($state['last_error']);
    $this->assertSame(1, (int) $state['attempts']);
    $this->ledger->markRunning($failed_request);
    $this->assertSame(2, (int) $this->ledger->status(2, 'world', 0, $this->district)['attempts']);

    $pending_fail = $this->request(3);
    $this->ledger->enqueue($pending_fail);
    $this->ledger->markFailed($pending_fail, 'provider unavailable');
    $this->assertSame('failed', $this->ledger->status(3, 'world', 0, $this->district)['status']);

    $pending_ready = $this->request(4);
    $this->ledger->enqueue($pending_ready);
    try {
      $this->ledger->markReady($pending_ready, 'too-early');
      $this->fail('Pending jobs must be claimed before becoming ready.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('elevation_job_transition_invalid', $exception->getMessage());
    }
  }

  public function testRecoverStaleReclaimsPendingAndRunningOnce(): void {
    $running = $this->request(1);
    $pending = $this->request(2);
    $fresh = $this->request(3);
    $this->ledger->enqueue($running);
    $this->ledger->markRunning($running);
    $this->ledger->enqueue($pending);
    $this->ledger->enqueue($fresh);
    $fresh_updated = (int) $this->ledger->status(3, 'world', 0, $this->district)['updated'];
    $old = time() - 1000;
    $this->database->update('dungeoncrawler_content_elevation_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', [1, 2], 'IN')
      ->execute();

    $this->assertSame(2, $this->ledger->recoverStale(900, 100));
    $recovered = $this->ledger->status(1, 'world', 0, $this->district);
    $this->assertSame('pending', $recovered['status']);
    $this->assertSame(1, (int) $recovered['attempts']);
    $this->assertNull($recovered['last_error']);
    $this->assertGreaterThan($old, (int) $recovered['updated']);
    $this->assertSame('pending', $this->ledger->status(2, 'world', 0, $this->district)['status']);
    $this->assertSame($fresh_updated, (int) $this->ledger->status(3, 'world', 0, $this->district)['updated']);
    $this->assertSame(0, $this->ledger->recoverStale(900, 100));
  }

  public function testInvalidRequestsAreRejected(): void {
    $invalid = $this->request(1);
    $invalid['district_h3'] = 'not-h3';
    $this->expectExceptionMessage('elevation_job_request_invalid');
    $this->ledger->enqueue($invalid);
  }

  private function request(int $campaign_id, array $extra = []): array {
    return [
      'campaign_id' => $campaign_id,
      'world_id' => 'world',
      'level_id' => 0,
      'district_h3' => $this->district,
    ] + $extra;
  }

}
