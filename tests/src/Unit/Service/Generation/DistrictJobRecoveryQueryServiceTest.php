<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobRecoveryQueryService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class DistrictJobRecoveryQueryServiceTest extends UnitTestCase {

  private Connection $database;
  private DistrictJobLedger $districtLedger;
  private ElevationJobLedger $elevationLedger;
  private DistrictJobRecoveryQueryService $service;
  private string $district;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->districtLedger = new DistrictJobLedger($this->database, $lock);
    $this->elevationLedger = new ElevationJobLedger($this->database, $lock);
    $this->service = new DistrictJobRecoveryQueryService($this->districtLedger, $this->elevationLedger, $this->database);
    $this->district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
  }

  public function testReadinessProjectionTracksBothLedgers(): void {
    $missing = $this->service->readiness(1, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $missing['status']);
    $this->assertFalse($missing['ready']);
    $this->assertSame(['district_job_missing', 'elevation_job_missing'], $missing['blockers']);
    $this->assertSame('enqueue_district_job', $missing['next_action']);

    $district_request = $this->districtRequest(1);
    $elevation_request = $this->elevationRequest(1);
    $this->districtLedger->enqueue($district_request);
    $this->elevationLedger->enqueue($elevation_request);
    $pending = $this->service->readiness(1, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $pending['status']);
    $this->assertSame(['district_job_pending', 'elevation_job_pending'], $pending['blockers']);
    $this->assertSame('await_job_completion', $pending['next_action']);

    $this->districtLedger->markRunning($district_request);
    $running = $this->service->readiness(1, 'Forseti', 0, $this->district);
    $this->assertSame(['district_job_running', 'elevation_job_pending'], $running['blockers']);

    $this->districtLedger->markReady($district_request, 'receipt:district:1');
    $this->elevationLedger->markRunning($elevation_request);
    $this->elevationLedger->markReady($elevation_request, 'result:elevation:1');
    $ready = $this->service->readiness(1, 'Forseti', 0, $this->district);
    $this->assertSame('ready', $ready['status']);
    $this->assertTrue($ready['ready']);
    $this->assertSame([], $ready['blockers']);
    $this->assertNull($ready['next_action']);
    $this->assertSame('receipt:district:1', $ready['district_job']['receipt_ref']);
    $this->assertSame('result:elevation:1', $ready['elevation_job']['result_ref']);
  }

  public function testExplicitRetryOnlyAcceptsFailedJobs(): void {
    $district_request = $this->districtRequest(2);
    $elevation_request = $this->elevationRequest(2);
    $this->districtLedger->enqueue($district_request);
    $this->districtLedger->markRunning($district_request);
    $this->districtLedger->markReady($district_request, 'receipt:district:2');
    $this->elevationLedger->enqueue($elevation_request);
    $this->elevationLedger->markRunning($elevation_request);
    $this->elevationLedger->markFailed($elevation_request, 'provider unavailable');

    $failed = $this->service->readiness(2, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $failed['status']);
    $this->assertFalse($failed['ready']);
    $this->assertSame(['elevation_job_failed'], $failed['blockers']);
    $this->assertSame('retry_elevation_job', $failed['next_action']);
    $this->assertFalse($failed['district_job']['retryable']);
    $this->assertTrue($failed['elevation_job']['retryable']);

    try {
      $this->service->retryDistrictFailed($district_request);
      $this->fail('Ready district jobs must not be retried.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('district_job_retry_requires_failed_status', $exception->getMessage());
    }
    $this->assertTrue($this->service->retryFailed(DistrictJobRecoveryQueryService::SCOPE_ELEVATION, $elevation_request));
    $retried = $this->service->readiness(2, 'Forseti', 0, $this->district);
    $this->assertSame('pending', $retried['status']);
    $this->assertSame('pending', $retried['elevation_job']['status']);
    $this->assertSame(1, $retried['elevation_job']['attempts']);

    $both_failed_district = $this->districtRequest(3);
    $both_failed_elevation = $this->elevationRequest(3);
    $this->districtLedger->enqueue($both_failed_district);
    $this->districtLedger->markFailed($both_failed_district, 'district failed');
    $this->elevationLedger->enqueue($both_failed_elevation);
    $this->elevationLedger->markFailed($both_failed_elevation, 'elevation failed');
    $both_failed = $this->service->readiness(3, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $both_failed['status']);
    $this->assertSame(['district_job_failed', 'elevation_job_failed'], $both_failed['blockers']);
    $this->assertSame('retry_failed_jobs', $both_failed['next_action']);
    $this->assertTrue($this->service->retryFailed(DistrictJobRecoveryQueryService::SCOPE_DISTRICT, $both_failed_district));
    $this->assertTrue($this->service->retryFailed(DistrictJobRecoveryQueryService::SCOPE_ELEVATION, $both_failed_elevation));

    $this->expectExceptionMessage('district_job_recovery_scope_invalid');
    $this->service->retryFailed('unknown', $district_request);
  }

  public function testRequeueStalePendingAcrossLedgersOnce(): void {
    $district_request = $this->districtRequest(4);
    $elevation_request = $this->elevationRequest(4);
    $this->districtLedger->enqueue($district_request);
    $this->elevationLedger->enqueue($elevation_request);
    $old = time() - 1000;
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', 4)
      ->execute();
    $this->database->update('dungeoncrawler_content_elevation_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', 4)
      ->execute();

    $this->assertSame(
      ['district' => 1, 'elevation' => 1],
      $this->service->requeueStalePending(900, 100),
    );
    $this->assertSame(
      ['district' => 0, 'elevation' => 0],
      $this->service->requeueStalePending(900, 100),
    );

    $fresh = $this->districtRequest(5);
    $this->districtLedger->enqueue($fresh);
    $fresh_updated = (int) $this->districtLedger->status(5, 'Forseti', 0, $this->district)['updated'];
    $this->assertSame(0, $this->service->requeueStalePendingForScope(DistrictJobRecoveryQueryService::SCOPE_DISTRICT, 900, 100));
    $this->assertSame($fresh_updated, (int) $this->districtLedger->status(5, 'Forseti', 0, $this->district)['updated']);

    $this->expectExceptionMessage('district_job_recovery_scope_invalid');
    $this->service->requeueStalePendingForScope('unknown', 900, 100);
  }

  public function testStalePendingCountIsReadOnlyAndScoped(): void {
    $stale_district = $this->districtRequest(6);
    $stale_elevation = $this->elevationRequest(6);
    $this->districtLedger->enqueue($stale_district);
    $this->elevationLedger->enqueue($stale_elevation);
    $old = time() - 1000;
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', 6)
      ->execute();
    $this->database->update('dungeoncrawler_content_elevation_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', 6)
      ->execute();

    $this->assertSame(2, $this->service->stalePendingCount());
    $this->assertSame(1, $this->service->stalePendingCount(DistrictJobLedger::STALE_AFTER_SECONDS, DistrictJobRecoveryQueryService::SCOPE_DISTRICT));
    $this->assertSame(1, $this->service->stalePendingCount(DistrictJobLedger::STALE_AFTER_SECONDS, DistrictJobRecoveryQueryService::SCOPE_ELEVATION));
    $this->assertSame('pending', $this->districtLedger->status(6, 'Forseti', 0, $this->district)['status']);
    $this->assertSame('pending', $this->elevationLedger->status(6, 'Forseti', 0, $this->district)['status']);

    $fresh_district = $this->districtRequest(7);
    $fresh_elevation = $this->elevationRequest(7);
    $this->districtLedger->enqueue($fresh_district);
    $this->elevationLedger->enqueue($fresh_elevation);
    $this->assertSame(2, $this->service->stalePendingCount());

    $stale_running = $this->districtRequest(8);
    $this->districtLedger->enqueue($stale_running);
    $this->districtLedger->markRunning($stale_running);
    $stale_failed = $this->elevationRequest(8);
    $this->elevationLedger->enqueue($stale_failed);
    $this->elevationLedger->markFailed($stale_failed, 'provider unavailable');
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', 8)
      ->execute();
    $this->database->update('dungeoncrawler_content_elevation_jobs')
      ->fields(['updated' => $old])
      ->condition('campaign_id', 8)
      ->execute();
    $this->assertSame(2, $this->service->stalePendingCount());

    try {
      $this->service->stalePendingCount(0);
      $this->fail('Non-positive stale window must be rejected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('district_job_recovery_stale_config_invalid', $exception->getMessage());
    }
    $this->expectExceptionMessage('district_job_recovery_scope_invalid');
    $this->service->stalePendingCount(DistrictJobLedger::STALE_AFTER_SECONDS, 'unknown');
  }

  public function testReadinessRefusesToMaskInvalidLedgerStatus(): void {
    $district_request = $this->districtRequest(9);
    $this->districtLedger->enqueue($district_request);
    $this->districtLedger->markRunning($district_request);
    $this->districtLedger->markReady($district_request, 'receipt:district:9');
    $elevation_request = $this->elevationRequest(9);
    $this->elevationLedger->enqueue($elevation_request);
    $this->elevationLedger->markRunning($elevation_request);
    $this->elevationLedger->markReady($elevation_request, 'result:elevation:9');

    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['status' => 'completed'])
      ->condition('campaign_id', 9)
      ->execute();

    $corrupt = $this->service->readiness(9, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $corrupt['status']);
    $this->assertFalse($corrupt['ready']);
    $this->assertSame(['district_job_status_invalid'], $corrupt['blockers']);
    $this->assertSame('inspect_ledger_integrity', $corrupt['next_action']);
    $this->assertFalse($corrupt['district_job']['ready']);
    $this->assertFalse($corrupt['district_job']['retryable']);
    $this->assertFalse($corrupt['district_job']['integrity_valid']);
    $this->assertTrue($corrupt['elevation_job']['integrity_valid']);
  }

  public function testReadinessExposesInvalidElevationStatusAndReadinessStatus(): void {
    $district_request = $this->districtRequest(10);
    $this->districtLedger->enqueue($district_request);
    $this->districtLedger->markRunning($district_request);
    $this->districtLedger->markReady($district_request, 'receipt:district:10');
    $elevation_request = $this->elevationRequest(10);
    $this->elevationLedger->enqueue($elevation_request);
    $this->elevationLedger->markRunning($elevation_request);
    $this->elevationLedger->markFailed($elevation_request, 'provider unavailable');

    $this->database->update('dungeoncrawler_content_elevation_jobs')
      ->fields(['status' => 'cancelled'])
      ->condition('campaign_id', 10)
      ->execute();
    $invalid_elevation = $this->service->readiness(10, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $invalid_elevation['status']);
    $this->assertSame(['elevation_job_status_invalid'], $invalid_elevation['blockers']);
    $this->assertSame('inspect_ledger_integrity', $invalid_elevation['next_action']);
    $this->assertFalse($invalid_elevation['elevation_job']['retryable']);
    $this->assertFalse($invalid_elevation['elevation_job']['integrity_valid']);

    $district_request_11 = $this->districtRequest(11);
    $this->districtLedger->enqueue($district_request_11);
    $this->districtLedger->markRunning($district_request_11);
    $this->districtLedger->markReady($district_request_11, 'receipt:district:11');
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['readiness_status' => 'blocked'])
      ->condition('campaign_id', 11)
      ->execute();
    $elevation_request_11 = $this->elevationRequest(11);
    $this->elevationLedger->enqueue($elevation_request_11);
    $this->elevationLedger->markRunning($elevation_request_11);
    $this->elevationLedger->markReady($elevation_request_11, 'result:elevation:11');

    $blocked_projection = $this->service->readiness(11, 'Forseti', 0, $this->district);
    $this->assertTrue($blocked_projection['ready']);
    $this->assertSame([], $blocked_projection['blockers']);
    $this->assertSame('blocked', $blocked_projection['district_job']['readiness_status']);
    $this->assertTrue($blocked_projection['district_job']['integrity_valid']);
    $this->assertTrue($blocked_projection['district_job']['ready']);

    $district_request_12 = $this->districtRequest(12);
    $this->districtLedger->enqueue($district_request_12);
    $this->districtLedger->markRunning($district_request_12);
    $this->districtLedger->markReady($district_request_12, 'receipt:district:12');
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['readiness_status' => 'corrupt'])
      ->condition('campaign_id', 12)
      ->execute();
    $elevation_request_12 = $this->elevationRequest(12);
    $this->elevationLedger->enqueue($elevation_request_12);
    $this->elevationLedger->markRunning($elevation_request_12);
    $this->elevationLedger->markReady($elevation_request_12, 'result:elevation:12');

    $invalid_readiness = $this->service->readiness(12, 'Forseti', 0, $this->district);
    $this->assertSame('failed', $invalid_readiness['status']);
    $this->assertFalse($invalid_readiness['ready']);
    $this->assertSame(['district_job_readiness_status_invalid'], $invalid_readiness['blockers']);
    $this->assertSame('inspect_ledger_integrity', $invalid_readiness['next_action']);
    $this->assertFalse($invalid_readiness['district_job']['ready']);
  }

  private function districtRequest(int $campaign_id): array {
    return [
      'campaign_id' => $campaign_id,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => 'campaign_private',
      'h3_r10' => $this->district,
    ];
  }

  private function elevationRequest(int $campaign_id): array {
    return [
      'campaign_id' => $campaign_id,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => $this->district,
    ];
  }

}
