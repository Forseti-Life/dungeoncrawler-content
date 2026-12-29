<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class DistrictJobLedgerTest extends UnitTestCase {

  private Connection $database;
  private DistrictJobLedger $ledger;
  private string $district;
  private string $parent;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, started_at INTEGER, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new DistrictJobLedger($this->database, $lock);
    $this->district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
    $this->parent = H3SpatialHelper::h3CellParent($this->district, 8);
  }

  public function testProfileNeutralSchemaFieldsRequestIdentityAndUrgency(): void {
    $request = $this->request(1);
    $alias_request = $this->request(1, [
      'profile' => 'crypt_profile',
      'profile_id' => NULL,
      'urgency' => 'immediate',
      'h3_r8' => $this->parent,
    ]);

    $hash = $this->ledger->requestHash($request);
    $this->assertSame($hash, $this->ledger->requestHash($alias_request));
    $this->assertTrue($this->ledger->enqueue($request));
    $this->assertFalse($this->ledger->enqueue($alias_request));
    $this->assertSame(1, (int) $this->database->select('dungeoncrawler_content_district_jobs')->countQuery()->execute()->fetchField());

    $state = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertNotNull($state);
    $this->assertSame('campaign_private', $state['source_kind']);
    $this->assertSame('crypt_profile', $state['profile_id']);
    $this->assertSame($this->district, $state['h3_r10']);
    $this->assertSame($this->parent, $state['h3_r8']);
    $this->assertGreaterThanOrEqual(0, (int) $state['seed']);
    $this->assertLessThanOrEqual(DistrictJobLedger::MAX_SEED, (int) $state['seed']);
    $this->assertSame('immediate', $state['urgency']);
    $this->assertSame('pending', $state['status']);
    $this->assertSame('pending', $state['readiness_status']);
    $this->assertNull($state['receipt_ref']);
    $this->assertNull($state['last_error']);
    $this->assertNull($state['started_at']);
    $this->assertSame(0, (int) $state['attempts']);
    $this->assertSame($hash, $state['request_hash']);
    $this->assertStringNotContainsString('"urgency"', $state['request_json']);

    $this->ledger->updateUrgency($request, 'low');
    $this->assertSame('low', $this->ledger->status(1, 'Forseti', 0, $this->district)['urgency']);

    $this->expectExceptionMessage('district_job_request_conflict');
    $this->ledger->enqueue($this->request(1, ['seed' => (int) $state['seed'] + 1]));
  }

  public function testInvalidRequestsAreRejected(): void {
    $cases = [
      'district_job_source_kind_invalid' => $this->request(1, ['source_kind' => 'unknown']),
      'district_job_seed_invalid' => $this->request(1, ['seed' => -1]),
      'district_job_h3_r8_mismatch' => $this->request(1, ['h3_r8' => H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(40.7128, -74.0060, 14), 8)]),
      'district_job_urgency_invalid' => $this->request(1, ['urgency' => 'someday']),
    ];
    foreach ($cases as $message => $request) {
      try {
        $this->ledger->enqueue($request);
        $this->fail('Expected invalid district job request rejection: ' . $message);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame($message, $exception->getMessage());
      }
    }
    $this->assertSame(0, (int) $this->database->select('dungeoncrawler_content_district_jobs')->countQuery()->execute()->fetchField());
  }

  public function testStateTransitionsFailureBoundingReceiptAndExplicitRetry(): void {
    $request = $this->request(1);
    $this->ledger->enqueue($request);
    $this->ledger->markRunning($request);
    $state = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertSame('running', $state['status']);
    $this->assertSame(1, (int) $state['attempts']);
    $this->assertGreaterThanOrEqual((int) $state['created'], (int) $state['started_at']);

    $this->assertInvalidReceipt('district_job_receipt_invalid', $request, '');
    $this->ledger->markReady($request, 'receipt:district:1');
    $state = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertSame('ready', $state['status']);
    $this->assertSame('ready', $state['readiness_status']);
    $this->assertSame('receipt:district:1', $state['receipt_ref']);
    $this->assertNull($state['last_error']);
    try {
      $this->ledger->retryFailed($request);
      $this->fail('Ready jobs must not be retried.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_job_retry_requires_failed_status', $exception->getMessage());
    }
    try {
      $this->ledger->markFailed($request, 'late failure');
      $this->fail('Terminal ready jobs must not fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_job_transition_invalid', $exception->getMessage());
    }

    $failed_request = $this->request(2);
    $this->ledger->enqueue($failed_request);
    $this->ledger->markRunning($failed_request);
    $this->ledger->markFailed($failed_request, str_repeat('x', 1500));
    $state = $this->ledger->status(2, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $state['status']);
    $this->assertSame('failed', $state['readiness_status']);
    $this->assertNull($state['receipt_ref']);
    $this->assertSame(1000, strlen($state['last_error']));
    try {
      $this->ledger->markRunning($failed_request);
      $this->fail('Failed jobs require explicit retry.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_job_transition_invalid', $exception->getMessage());
    }

    $this->assertTrue($this->ledger->retryFailed($failed_request));
    $state = $this->ledger->status(2, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $state['status']);
    $this->assertSame('pending', $state['readiness_status']);
    $this->assertNull($state['receipt_ref']);
    $this->assertNull($state['last_error']);
    $this->assertNull($state['started_at']);
    $this->assertSame(1, (int) $state['attempts']);
    $this->ledger->markRunning($failed_request);
    $this->assertSame(2, (int) $this->ledger->status(2, 'Forseti', 0, $this->district)['attempts']);
    $this->assertNotNull($this->ledger->status(2, 'Forseti', 0, $this->district)['started_at']);

    $pending_fail = $this->request(3, ['source_kind' => 'shared-generated']);
    $this->ledger->enqueue($pending_fail);
    $this->ledger->markFailed($pending_fail, 'profile unavailable');
    $state = $this->ledger->status(3, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $state['status']);
    $this->assertSame('shared_generated', $state['source_kind']);
    $this->assertSame('profile unavailable', $state['last_error']);

    $pending_ready = $this->request(4, ['source_kind' => 'authored_copy']);
    $this->ledger->enqueue($pending_ready);
    try {
      $this->ledger->markReady($pending_ready, 'too-early');
      $this->fail('Pending jobs must be claimed before becoming ready.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_job_transition_invalid', $exception->getMessage());
    }
  }

  public function testPinnedSourceVersionAndBlockedTransitions(): void {
    $legacy = $this->request(1, ['source_kind' => 'authored_copy']);
    $pinned = $this->request(1, ['source_kind' => 'authored_copy', 'source_version_id' => 'v-published-1']);
    $other = $this->request(1, ['source_kind' => 'authored_copy', 'source_version_id' => 'v-published-2']);
    $this->assertSame($this->ledger->requestHash($legacy), $this->ledger->requestHash($this->request(1, ['source_kind' => 'authored_copy', 'source_version_id' => NULL])));
    $this->assertNotSame($this->ledger->requestHash($legacy), $this->ledger->requestHash($pinned));
    $this->assertNotSame($this->ledger->requestHash($pinned), $this->ledger->requestHash($other));
    foreach ([1.5, '', '   ', str_repeat('x', 101)] as $invalid) {
      try {
        $this->ledger->requestHash($this->request(1, ['source_version_id' => $invalid]));
        $this->fail('Invalid source_version_id must be rejected.');
      }

      catch (\InvalidArgumentException $exception) {
        $this->assertSame('district_job_source_version_id_invalid', $exception->getMessage());
      }
    }

    $this->ledger->enqueue($pinned);
    $this->ledger->markRunning($pinned);
    $this->ledger->markReady($pinned, 'receipt:district:1');
    $this->ledger->markReadyBlocked($pinned, 'connector uncommitted');
    $state = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $state['status']);
    $this->assertSame('blocked', $state['readiness_status']);
    $this->assertSame('receipt:district:1', $state['receipt_ref']);
    $this->assertSame('connector uncommitted', $state['last_error']);
    // Re-recording the identical block is idempotent.
    $this->ledger->markReadyBlocked($pinned, 'connector uncommitted');
    $this->assertSame(1, (int) $this->ledger->status(1, 'Forseti', 0, $this->district)['attempts']);

    $this->ledger->retryBlocked($pinned);
    $state = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $state['status']);
    $this->assertSame('pending', $state['readiness_status']);
    $this->assertNull($state['receipt_ref']);
    $this->assertNull($state['last_error']);
    $this->assertSame(1, (int) $state['attempts']);

    $this->ledger->markRunning($pinned);
    $this->ledger->markReadyFailed($pinned, 'index incomplete');
    $state = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $state['status']);
    $this->assertSame('failed', $state['readiness_status']);
    $this->assertSame('index incomplete', $state['last_error']);
    $this->ledger->markReadyFailed($pinned, 'index incomplete');

    // A blocked job confirmed by re-validation returns to ready without a new attempt.
    $blocked_ready = $this->request(2, ['source_kind' => 'authored_copy']);
    $this->ledger->enqueue($blocked_ready);
    $this->ledger->markRunning($blocked_ready);
    $this->ledger->markReady($blocked_ready, 'receipt:district:2');
    $this->ledger->markReadyBlocked($blocked_ready, 'connector uncommitted');
    $this->ledger->markReady($blocked_ready, 'receipt:district:2');
    $state = $this->ledger->status(2, 'Forseti', 0, $this->district);
    $this->assertSame('ready', $state['status']);
    $this->assertSame('ready', $state['readiness_status']);
    $this->assertSame('receipt:district:2', $state['receipt_ref']);
    $this->assertNull($state['last_error']);
    $this->assertSame(1, (int) $state['attempts']);
  }

  public function testPendingPrefetchRequestCanBePinnedToCanonicalSourceVersion(): void {
    $legacy = $this->request(7, ['source_kind' => 'authored_copy']);
    $pinned = $this->request(7, [
      'source_kind' => 'authored_copy',
      'source_version_id' => 'v-published-7',
    ]);
    $this->assertTrue($this->ledger->createOrResume($legacy)['created']);

    $resumed = $this->ledger->createOrResume($pinned);
    $this->assertFalse($resumed['created']);
    $this->assertSame('pending', $resumed['job']['status']);
    $this->assertSame(0, (int) $resumed['job']['attempts']);
    $stored = json_decode((string) $resumed['job']['request_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('v-published-7', $stored['source_version_id']);
    $this->assertSame($this->ledger->requestHash($pinned), $resumed['job']['request_hash']);

    $other = $this->request(7, [
      'source_kind' => 'authored_copy',
      'source_version_id' => 'v-published-other',
    ]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('district_job_request_conflict');
    $this->ledger->createOrResume($other);
  }

  public function testRecoverStaleReclaimsPendingAndRunningOnce(): void {
    $running = $this->request(1);
    $pending = $this->request(2);
    $fresh = $this->request(3);
    $this->ledger->enqueue($running);
    $this->ledger->markRunning($running);
    $this->ledger->enqueue($pending);
    $this->ledger->enqueue($fresh);
    $fresh_updated = (int) $this->ledger->status(3, 'Forseti', 0, $this->district)['updated'];
    $old = time() - 1000;
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', [1, 2], 'IN')
      ->execute();

    $this->assertSame(2, $this->ledger->recoverStale(900, 100));
    $recovered = $this->ledger->status(1, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $recovered['status']);
    $this->assertSame('pending', $recovered['readiness_status']);
    $this->assertSame(1, (int) $recovered['attempts']);
    $this->assertNull($recovered['receipt_ref']);
    $this->assertNull($recovered['last_error']);
    $this->assertGreaterThan($old, (int) $recovered['updated']);
    $touched = $this->ledger->status(2, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $touched['status']);
    $this->assertGreaterThan($old, (int) $touched['updated']);
    $this->assertSame($fresh_updated, (int) $this->ledger->status(3, 'Forseti', 0, $this->district)['updated']);
    $this->assertSame(0, $this->ledger->recoverStale(900, 100));
  }

  private function assertInvalidReceipt(string $message, array $request, string $receipt): void {
    try {
      $this->ledger->markReady($request, $receipt);
      $this->fail('Expected invalid receipt rejection: ' . $message);
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame($message, $exception->getMessage());
    }
  }

  private function request(int $campaign_id, array $extra = []): array {
    return array_replace([
      'campaign_id' => $campaign_id,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => 'campaign_private',
      'h3_r10' => $this->district,
    ], $extra);
  }

}
