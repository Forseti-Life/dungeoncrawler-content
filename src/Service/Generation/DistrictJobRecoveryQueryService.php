<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;

/**
 * Read and recovery facade over district and elevation job ledgers.
 *
 * Exposes readiness projections, explicit retry of failed jobs only, and
 * stale pending requeueing without dispatching executors or mutating content.
 */
final class DistrictJobRecoveryQueryService {

  public const SCOPE_DISTRICT = 'district';
  public const SCOPE_ELEVATION = 'elevation';
  public const SCOPES = [
    self::SCOPE_DISTRICT,
    self::SCOPE_ELEVATION,
  ];

  public const PROJECTION_READY = 'ready';
  public const PROJECTION_PENDING = 'pending';
  public const PROJECTION_FAILED = 'failed';

  public const BLOCKER_DISTRICT_MISSING = 'district_job_missing';
  public const BLOCKER_DISTRICT_PENDING = 'district_job_pending';
  public const BLOCKER_DISTRICT_RUNNING = 'district_job_running';
  public const BLOCKER_DISTRICT_FAILED = 'district_job_failed';
  public const BLOCKER_ELEVATION_MISSING = 'elevation_job_missing';
  public const BLOCKER_ELEVATION_PENDING = 'elevation_job_pending';
  public const BLOCKER_ELEVATION_RUNNING = 'elevation_job_running';
  public const BLOCKER_ELEVATION_FAILED = 'elevation_job_failed';
  public const BLOCKER_DISTRICT_STATUS_INVALID = 'district_job_status_invalid';
  public const BLOCKER_ELEVATION_STATUS_INVALID = 'elevation_job_status_invalid';
  public const BLOCKER_DISTRICT_READINESS_STATUS_INVALID = 'district_job_readiness_status_invalid';

  private const DISTRICT_TABLE = 'dungeoncrawler_content_district_jobs';
  private const ELEVATION_TABLE = 'dungeoncrawler_content_elevation_jobs';

  public function __construct(
    private readonly DistrictJobLedger $districtJobs,
    private readonly ElevationJobLedger $elevationJobs,
    private readonly Connection $database,
  ) {}

  /**
   * Projects combined district and elevation job readiness without writes.
   *
   * @return array<string, mixed>
   *   Normalized readiness projection with status, ready flag, blockers,
   *   next_action, and per-ledger job projections.
   */
  public function readiness(int $campaign_id, string $world_id, int $level_id, string $h3_r10): array {
    $district_row = $this->districtJobs->status($campaign_id, $world_id, $level_id, $h3_r10);
    $elevation_row = $this->elevationJobs->status($campaign_id, $world_id, $level_id, $h3_r10);

    $district = $this->projectDistrict($district_row);
    $elevation = $this->projectElevation($elevation_row);
    $blockers = array_merge($district['blockers'], $elevation['blockers']);

    $integrity_valid = $district['integrity_valid'] && $elevation['integrity_valid'];

    if ($blockers === []) {
      $status = self::PROJECTION_READY;
      $next_action = NULL;
    }
    elseif (!$integrity_valid) {
      // Corrupt ledger rows are surfaced as explicit blockers, never masked
      // as pending work or retryable failures.
      $status = self::PROJECTION_FAILED;
      $next_action = 'inspect_ledger_integrity';
    }
    elseif (in_array(self::BLOCKER_DISTRICT_FAILED, $blockers, TRUE)
      || in_array(self::BLOCKER_ELEVATION_FAILED, $blockers, TRUE)) {
      $status = self::PROJECTION_FAILED;
      $next_action = $district['retryable'] && $elevation['retryable']
        ? 'retry_failed_jobs'
        : ($district['retryable'] ? 'retry_district_job' : 'retry_elevation_job');
    }
    else {
      $status = self::PROJECTION_PENDING;
      if ($district['present'] === FALSE) {
        $next_action = 'enqueue_district_job';
      }
      elseif ($district['retryable']) {
        $next_action = 'retry_district_job';
      }
      elseif ($elevation['present'] === FALSE) {
        $next_action = 'enqueue_elevation_job';
      }
      elseif ($elevation['retryable']) {
        $next_action = 'retry_elevation_job';
      }
      else {
        $next_action = 'await_job_completion';
      }
    }

    return [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'h3_r10' => $h3_r10,
      'status' => $status,
      'ready' => $status === self::PROJECTION_READY,
      'blockers' => $blockers,
      'next_action' => $next_action,
      'district_job' => $district,
      'elevation_job' => $elevation,
    ];
  }

  /**
   * Explicitly retries only a failed district job via its stored request.
   */
  public function retryDistrictFailed(array $request): bool {
    return $this->districtJobs->retryFailed($request);
  }

  /**
   * Explicitly retries only a failed elevation job via its stored request.
   */
  public function retryElevationFailed(array $request): bool {
    return $this->elevationJobs->retryFailed($request);
  }

  /**
   * Dispatches explicit failed-only retry to one ledger scope.
   */
  public function retryFailed(string $scope, array $request): bool {
    return match ($scope) {
      self::SCOPE_DISTRICT => $this->retryDistrictFailed($request),
      self::SCOPE_ELEVATION => $this->retryElevationFailed($request),
      default => throw new \InvalidArgumentException('district_job_recovery_scope_invalid'),
    };
  }

  /**
   * Retries a failed job by identity using its immutable saved request.
   *
   * @throws \RuntimeException
   *   When the job is missing, its saved request is invalid, or it is not failed.
   */
  public function retryFailedForIdentity(
    string $scope,
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $h3_r10,
  ): bool {
    $row = match ($scope) {
      self::SCOPE_DISTRICT => $this->districtJobs->status($campaign_id, $world_id, $level_id, $h3_r10),
      self::SCOPE_ELEVATION => $this->elevationJobs->status($campaign_id, $world_id, $level_id, $h3_r10),
      default => throw new \InvalidArgumentException('district_job_recovery_scope_invalid'),
    };
    if ($row === NULL) {
      throw new \RuntimeException($scope . '_job_missing');
    }

    try {
      $request = json_decode((string) ($row['request_json'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \RuntimeException($scope . '_job_request_conflict', 0, $exception);
    }
    if (!is_array($request) || array_is_list($request)) {
      throw new \RuntimeException($scope . '_job_request_conflict');
    }
    return $this->retryFailed($scope, $request);
  }

  /**
   * Counts stale pending jobs without mutating either ledger.
   *
   * @param int $stale_after
   *   Minimum age in seconds since the last update.
   * @param string|null $scope
   *   Optional scope filter; NULL counts both ledgers.
   *
   * @return int
   *   Number of pending jobs updated at or before the stale cutoff.
   */
  public function stalePendingCount(
    int $stale_after = DistrictJobLedger::STALE_AFTER_SECONDS,
    ?string $scope = NULL,
  ): int {
    if ($stale_after < 1) {
      throw new \InvalidArgumentException('district_job_recovery_stale_config_invalid');
    }
    if ($scope !== NULL && !in_array($scope, self::SCOPES, TRUE)) {
      throw new \InvalidArgumentException('district_job_recovery_scope_invalid');
    }
    $cutoff = time() - $stale_after;
    $count = 0;
    if ($scope === NULL || $scope === self::SCOPE_DISTRICT) {
      $count += $this->countStalePending(self::DISTRICT_TABLE, $cutoff);
    }
    if ($scope === NULL || $scope === self::SCOPE_ELEVATION) {
      $count += $this->countStalePending(self::ELEVATION_TABLE, $cutoff);
    }
    return $count;
  }

  private function countStalePending(string $table, int $cutoff): int {
    return (int) $this->database->select($table, 'j')
      ->condition('status', DistrictJobLedger::STATUS_PENDING)
      ->condition('updated', $cutoff, '<=')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Requeues stale pending jobs in both ledgers.
   *
   * @return array{district:int,elevation:int}
   *   Recovered counts per ledger.
   */
  public function requeueStalePending(
    int $stale_after = DistrictJobLedger::STALE_AFTER_SECONDS,
    int $limit = 100,
  ): array {
    return [
      self::SCOPE_DISTRICT => $this->requeueStaleDistrictPending($stale_after, $limit),
      self::SCOPE_ELEVATION => $this->requeueStaleElevationPending($stale_after, $limit),
    ];
  }

  /**
   * Requeues stale pending and running district jobs.
   */
  public function requeueStaleDistrictPending(
    int $stale_after = DistrictJobLedger::STALE_AFTER_SECONDS,
    int $limit = 100,
  ): int {
    return $this->districtJobs->recoverStale($stale_after, $limit);
  }

  /**
   * Requeues stale pending and running elevation jobs.
   */
  public function requeueStaleElevationPending(
    int $stale_after = ElevationJobLedger::STALE_AFTER_SECONDS,
    int $limit = 100,
  ): int {
    return $this->elevationJobs->recoverStale($stale_after, $limit);
  }

  /**
   * Requeues stale pending jobs for one ledger scope.
   */
  public function requeueStalePendingForScope(
    string $scope,
    int $stale_after = DistrictJobLedger::STALE_AFTER_SECONDS,
    int $limit = 100,
  ): int {
    return match ($scope) {
      self::SCOPE_DISTRICT => $this->requeueStaleDistrictPending($stale_after, $limit),
      self::SCOPE_ELEVATION => $this->requeueStaleElevationPending($stale_after, $limit),
      default => throw new \InvalidArgumentException('district_job_recovery_scope_invalid'),
    };
  }

  /**
   * @return array<string, mixed>
   */
  private function projectDistrict(?array $row): array {
    $status = $row === NULL ? NULL : $row['status'];
    $readiness_status = $row === NULL ? NULL : $row['readiness_status'];
    $blockers = match ($status) {
      NULL => [self::BLOCKER_DISTRICT_MISSING],
      DistrictJobLedger::STATUS_PENDING => [self::BLOCKER_DISTRICT_PENDING],
      DistrictJobLedger::STATUS_RUNNING => [self::BLOCKER_DISTRICT_RUNNING],
      DistrictJobLedger::STATUS_FAILED => [self::BLOCKER_DISTRICT_FAILED],
      DistrictJobLedger::STATUS_READY => [],
      default => [self::BLOCKER_DISTRICT_STATUS_INVALID],
    };
    $integrity_valid = $row === NULL || in_array($status, DistrictJobLedger::STATUSES, TRUE);
    if ($integrity_valid
      && $row !== NULL
      && !in_array($readiness_status, DistrictJobLedger::READINESS_STATUSES, TRUE)) {
      $integrity_valid = FALSE;
      $blockers[] = self::BLOCKER_DISTRICT_READINESS_STATUS_INVALID;
    }
    if ($status === DistrictJobLedger::STATUS_READY
      && $integrity_valid
      && !in_array($readiness_status, [DistrictJobLedger::READINESS_READY, DistrictJobLedger::READINESS_BLOCKED], TRUE)) {
      $integrity_valid = FALSE;
      $blockers[] = self::BLOCKER_DISTRICT_READINESS_STATUS_INVALID;
    }
    if ($status === DistrictJobLedger::STATUS_READY
      && $integrity_valid
      && (!is_string($row['receipt_ref'] ?? NULL) || $row['receipt_ref'] === '')) {
      $integrity_valid = FALSE;
      $blockers[] = self::BLOCKER_DISTRICT_READINESS_STATUS_INVALID;
    }
    if ($status === DistrictJobLedger::STATUS_FAILED
      && $integrity_valid
      && (!is_string($row['last_error'] ?? NULL) || trim($row['last_error']) === '')) {
      $integrity_valid = FALSE;
    }
    return [
      'present' => $row !== NULL,
      'status' => $status,
      'readiness_status' => $readiness_status,
      'integrity_valid' => $integrity_valid,
      'ready' => $integrity_valid && $status === DistrictJobLedger::STATUS_READY,
      'retryable' => $integrity_valid && $status === DistrictJobLedger::STATUS_FAILED,
      'receipt_ref' => $row === NULL ? NULL : ($row['receipt_ref'] ?? NULL),
      'last_error' => $row === NULL ? NULL : ($row['last_error'] ?? NULL),
      'attempts' => $row === NULL ? 0 : (int) ($row['attempts'] ?? 0),
      'updated' => $row === NULL ? NULL : (int) ($row['updated'] ?? 0),
      'blockers' => $blockers,
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function projectElevation(?array $row): array {
    $status = $row === NULL ? NULL : $row['status'];
    $blockers = match ($status) {
      NULL => [self::BLOCKER_ELEVATION_MISSING],
      ElevationJobLedger::STATUS_PENDING => [self::BLOCKER_ELEVATION_PENDING],
      ElevationJobLedger::STATUS_RUNNING => [self::BLOCKER_ELEVATION_RUNNING],
      ElevationJobLedger::STATUS_FAILED => [self::BLOCKER_ELEVATION_FAILED],
      ElevationJobLedger::STATUS_READY => [],
      default => [self::BLOCKER_ELEVATION_STATUS_INVALID],
    };
    $integrity_valid = $row === NULL || in_array($status, DistrictJobLedger::STATUSES, TRUE);
    if ($status === ElevationJobLedger::STATUS_FAILED
      && $integrity_valid
      && (!is_string($row['last_error'] ?? NULL) || trim($row['last_error']) === '')) {
      $integrity_valid = FALSE;
    }
    return [
      'present' => $row !== NULL,
      'status' => $status,
      'integrity_valid' => $integrity_valid,
      'ready' => $integrity_valid && $status === ElevationJobLedger::STATUS_READY,
      'retryable' => $integrity_valid && $status === ElevationJobLedger::STATUS_FAILED,
      'result_ref' => $row === NULL ? NULL : ($row['result_ref'] ?? NULL),
      'last_error' => $row === NULL ? NULL : ($row['last_error'] ?? NULL),
      'attempts' => $row === NULL ? 0 : (int) ($row['attempts'] ?? 0),
      'updated' => $row === NULL ? NULL : (int) ($row['updated'] ?? 0),
      'blockers' => $blockers,
    ];
  }

}
