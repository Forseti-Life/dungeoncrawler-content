<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Durable profile-neutral state machine for district generation jobs.
 *
 * Stores one job per destination district identity (campaign, world, level,
 * R10 cell). Immutable request material is hashed and persisted; lifecycle
 * status, readiness, receipt reference, error, attempts, and scheduling
 * urgency are mutated only through explicit locked transitions. Urgency is a
 * mutable scheduling hint and is intentionally excluded from the immutable
 * request hash. This service never dispatches executors or generates content.
 */
final class DistrictJobLedger {

  public const STATUS_PENDING = 'pending';
  public const STATUS_RUNNING = 'running';
  public const STATUS_READY = 'ready';
  public const STATUS_FAILED = 'failed';
  public const STATUSES = [
    self::STATUS_PENDING,
    self::STATUS_RUNNING,
    self::STATUS_READY,
    self::STATUS_FAILED,
  ];

  public const READINESS_PENDING = 'pending';
  public const READINESS_BLOCKED = 'blocked';
  public const READINESS_READY = 'ready';
  public const READINESS_FAILED = 'failed';
  public const READINESS_STATUSES = [
    self::READINESS_PENDING,
    self::READINESS_BLOCKED,
    self::READINESS_READY,
    self::READINESS_FAILED,
  ];

  public const SOURCE_KIND_AUTHORED_COPY = 'authored_copy';
  public const SOURCE_KIND_CAMPAIGN_PRIVATE = 'campaign_private';
  public const SOURCE_KIND_SHARED_GENERATED = 'shared_generated';
  public const SOURCE_KINDS = [
    self::SOURCE_KIND_AUTHORED_COPY,
    self::SOURCE_KIND_CAMPAIGN_PRIVATE,
    self::SOURCE_KIND_SHARED_GENERATED,
  ];

  public const STAGE_DISCOVER = 'discover';
  public const STAGE_QUEUED = 'queued';
  public const STAGE_COPYING = 'copying';
  public const STAGE_INDEXED = 'indexed';
  public const STAGE_CONNECTORIZING = 'connectorizing';
  public const STAGE_READY = 'ready';
  public const STAGES = [
    self::STAGE_DISCOVER,
    self::STAGE_QUEUED,
    self::STAGE_COPYING,
    self::STAGE_INDEXED,
    self::STAGE_CONNECTORIZING,
    self::STAGE_READY,
  ];

  public const URGENCY_LOW = 'low';
  public const URGENCY_NORMAL = 'normal';
  public const URGENCY_IMMEDIATE = 'immediate';
  public const URGENCIES = [
    self::URGENCY_LOW,
    self::URGENCY_NORMAL,
    self::URGENCY_IMMEDIATE,
  ];
  public const DEFAULT_URGENCY = self::URGENCY_NORMAL;

  public const MIN_LEVEL_ID = -1000;
  public const MAX_LEVEL_ID = 1000;
  public const MAX_SEED = 2147483647;
  public const STALE_AFTER_SECONDS = 900;

  private const TABLE = 'dungeoncrawler_content_district_jobs';
  private const MAX_ERROR_BYTES = 1000;
  private const MAX_RECEIPT_REF_BYTES = 100;
  private const REQUEST_FIELDS = [
    'campaign_id',
    'world_id',
    'level_id',
    'profile_id',
    'profile',
    'source_kind',
    'h3_r10',
    'h3_r8',
    'seed',
    'urgency',
    'source_version_id',
    'private_policy',
  ];
  private const PRIVATE_POLICY_FIELDS = ['party_level', 'population_rule', 'seed_text', 'vertical_rule'];
  private const SOURCE_KIND_ALIASES = [
    'authored-copy' => self::SOURCE_KIND_AUTHORED_COPY,
    'campaign-private' => self::SOURCE_KIND_CAMPAIGN_PRIVATE,
    'shared-generated' => self::SOURCE_KIND_SHARED_GENERATED,
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Inserts a pending job, or resumes an identical existing request.
   *
   * @return bool
   *   TRUE when a new job row was inserted; FALSE for an identical existing
   *   job. Urgency on an existing job is updated to the requested value.
   */
  public function enqueue(array $request): bool {
    return $this->createOrResume($request)['created'];
  }

  /**
   * Creates a pending job or resumes the matching existing job.
   *
   * @return array{job: array<string, mixed>, created: bool}
   *   Stored job row and whether it was newly created.
   */
  public function createOrResume(array $request): array {
    $material = $this->requestMaterial($request);
    $canonical = $material['canonical'];
    $job_key = $this->jobKey($canonical);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $existing = $this->loadByKey($job_key);
      if ($existing !== NULL) {
        $existing = $this->pinMissingSourceVersion($existing, $canonical, $material);
        $this->assertRequestMatches($existing, $material['hash'], $material['json']);
        if ((string) $existing['urgency'] !== $material['urgency']) {
          $this->database->update(self::TABLE)
            ->fields(['urgency' => $material['urgency']])
            ->condition('job_key', $job_key)
            ->execute();
          $existing = $this->loadByKey($job_key) ?? $existing;
        }
        return ['job' => $existing, 'created' => FALSE];
      }
      $now = time();
      $this->database->insert(self::TABLE)->fields([
        'job_key' => $job_key,
        'campaign_id' => $canonical['campaign_id'],
        'world_id' => $canonical['world_id'],
        'level_id' => $canonical['level_id'],
        'h3_r8' => $canonical['h3_r8'],
        'h3_r10' => $canonical['h3_r10'],
        'profile_id' => $canonical['profile_id'],
        'source_kind' => $canonical['source_kind'],
        'seed' => $canonical['seed'],
        'urgency' => $material['urgency'],
        'request_hash' => $material['hash'],
        'request_json' => $material['json'],
        'status' => self::STATUS_PENDING,
        'readiness_status' => self::READINESS_PENDING,
        'stage' => self::STAGE_QUEUED,
        'receipt_ref' => NULL,
        'last_error' => NULL,
        'attempts' => 0,
        'created' => $now,
        'updated' => $now,
      ])->execute();
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \UnexpectedValueException('district_job_integrity_invalid:insert');
      }
      return ['job' => $row, 'created' => TRUE];
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Returns the stored job row for a destination district identity.
   */
  /**
   * Lists stale pending or running jobs ordered by last update.
   *
   * @return list<array<string,mixed>>
   *   Journal rows eligible for requeue by the owning queue.
   */
  public function staleJobs(int $stale_after = self::STALE_AFTER_SECONDS, int $limit = 100, ?string $source_kind = NULL): array {
    if ($stale_after < 1 || $limit < 1) {
      throw new \InvalidArgumentException('district_job_stale_config_invalid');
    }
    if ($source_kind !== NULL) {
      $source_kind = $this->resolveSourceKind($source_kind);
    }
    $limit = min($limit, 100);
    $cutoff = time() - $stale_after;
    $query = $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('status', [self::STATUS_PENDING, self::STATUS_RUNNING], 'IN')
      ->condition('updated', $cutoff, '<=')
      ->orderBy('updated')
      ->range(0, $limit);
    if ($source_kind !== NULL) {
      $query->condition('source_kind', $source_kind);
    }
    return $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Lists pending jobs for a source kind, oldest first.
   *
   * @return list<array<string,mixed>>
   *   Pending journal rows owned by a queue worker.
   */
  public function pendingJobsBySourceKind(string $source_kind, int $limit = 100): array {
    $source_kind = $this->resolveSourceKind($source_kind);
    if ($limit < 1) {
      throw new \InvalidArgumentException('district_job_stale_config_invalid');
    }
    $limit = min($limit, 100);
    return $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('status', self::STATUS_PENDING)
      ->condition('source_kind', $source_kind)
      ->orderBy('updated')
      ->range(0, $limit)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Marks a stale pending job as failed after its queue entry could not be re-inserted.
   */
  /**
   * Marks a stale pending job as re-queued by refreshing its timestamp.
   */
  public function requeuedStalePending(array $request): void {
    $material = $this->requestMaterial($request);
    $this->mutate($material, [self::STATUS_PENDING], self::STATUS_PENDING, [
      'readiness_status' => self::READINESS_PENDING,
    ]);
  }

  public function failStalePending(string $job_key, string $last_error): void {
    if ($last_error === '' || trim($last_error) === '') {
      throw new \InvalidArgumentException('district_job_error_invalid');
    }
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL || $row['status'] !== self::STATUS_PENDING) {
        return;
      }
      $this->database->update(self::TABLE)->fields([
        'status' => self::STATUS_FAILED,
        'readiness_status' => self::READINESS_FAILED,
        'last_error' => mb_strcut($last_error, 0, self::MAX_ERROR_BYTES, 'UTF-8'),
        'updated' => time(),
      ])
        ->condition('job_key', $job_key)
        ->condition('status', self::STATUS_PENDING)
        ->execute();
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Removes a running job created and claimed by a failed component attempt.
   *
   * Only receiptless running rows with a single claim are discarded; any other
   * state is left for explicit retry.
   */
  public function deleteClaimed(array $request): bool {
    $material = $this->requestMaterial($request);
    $existing = $this->status($material['canonical']['campaign_id'], $material['canonical']['world_id'], $material['canonical']['level_id'], $material['canonical']['h3_r10']);
    if ($existing === NULL) {
      return FALSE;
    }
    $this->assertRequestMatches($existing, $material['hash'], $material['json']);
    if ($existing['status'] !== self::STATUS_RUNNING || ($existing['receipt_ref'] ?? NULL) !== NULL
      || (int) ($existing['attempts'] ?? 0) > 1) {
      return FALSE;
    }
    return (int) $this->database->delete(self::TABLE)
      ->condition('job_key', $existing['job_key'])
      ->condition('status', self::STATUS_RUNNING)
      ->execute() === 1;
  }

  /**
   * Returns a busy-claimed running job to pending without counting an attempt.
   *
   * Used when lock contention aborts a worker claim before any copy work ran,
   * so the job stays queued instead of being failed or lost.
   */
  public function releaseClaim(array $request): bool {
    $material = $this->requestMaterial($request);
    $existing = $this->status($material['canonical']['campaign_id'], $material['canonical']['world_id'], $material['canonical']['level_id'], $material['canonical']['h3_r10']);
    if ($existing === NULL) {
      return FALSE;
    }
    $this->assertRequestMatches($existing, $material['hash'], $material['json']);
    if ($existing['status'] !== self::STATUS_RUNNING || ($existing['receipt_ref'] ?? NULL) !== NULL) {
      return FALSE;
    }
    $attempts = max(0, (int) ($existing['attempts'] ?? 0) - 1);
    $fields = [
      'status' => self::STATUS_PENDING,
      'readiness_status' => self::READINESS_PENDING,
      'stage' => self::STAGE_QUEUED,
      'attempts' => $attempts,
      'updated' => time(),
    ];
    $this->clearStartedAt($fields);
    $updated = $this->database->update(self::TABLE)->fields($fields)
      ->condition('job_key', $existing['job_key'])
      ->condition('status', self::STATUS_RUNNING)
      ->execute();
    return (int) $updated === 1;
  }

  public function status(int $campaign_id, string $world_id, int $level_id, string $h3_r10): ?array {
    $this->assertCampaignId($campaign_id);
    $this->assertWorldId($world_id);
    $this->assertLevelId($level_id);
    $h3_r10 = $this->normalizeH3R10($h3_r10);
    return $this->loadByKey($this->identityKey($campaign_id, $world_id, $level_id, $h3_r10));
  }

  /**
   * Returns the immutable SHA-256 hash for normalized request material.
   *
   * Urgency is excluded because it is mutable scheduling metadata.
   */
  public function requestHash(array $request): string {
    return $this->requestMaterial($request)['hash'];
  }

  /**
   * Updates mutable scheduling urgency on an existing job.
   */
  public function updateUrgency(array $request, string $urgency): void {
    $material = $this->requestMaterial($request);
    $urgency = $this->normalizeUrgency($urgency);
    $job_key = $this->jobKey($material['canonical']);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_job_missing');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      if ((string) $row['urgency'] !== $urgency) {
        $this->database->update(self::TABLE)
          ->fields(['urgency' => $urgency])
          ->condition('job_key', $job_key)
          ->execute();
      }
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Transitions a pending job to running and increments attempts.
   */
  public function markRunning(array $request): void {
    $material = $this->requestMaterial($request);
    $fields = [
      'readiness_status' => self::READINESS_PENDING,
      'stage' => self::STAGE_COPYING,
      'receipt_ref' => NULL,
      'last_error' => NULL,
    ];
    if ($this->supportsStartedAt()) {
      $fields['started_at'] = time();
    }
    $this->mutate($material, [self::STATUS_PENDING], self::STATUS_RUNNING, $fields, TRUE);
  }

  /**
   * Records the furthest completed materialization stage on an active job.
   *
   * The stage is monotonic while a job is in flight and is cleared when the
   * job is queued again for a fresh attempt.
   */
  public function markStage(array $request, string $stage): void {
    if (!in_array($stage, self::STAGES, TRUE)) {
      throw new \InvalidArgumentException('district_job_stage_invalid');
    }
    $material = $this->requestMaterial($request);
    $job_key = $this->jobKey($material['canonical']);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_job_missing');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      $current = (string) ($row['stage'] ?? '');
      $current_index = array_search($current, self::STAGES, TRUE);
      $next_index = array_search($stage, self::STAGES, TRUE);
      if ($current_index !== FALSE && $next_index !== FALSE && $next_index < $current_index) {
        return;
      }
      $this->database->update(self::TABLE)
        ->fields(['stage' => $stage, 'updated' => time()])
        ->condition('job_key', $job_key)
        ->execute();
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Commits the work then moves the job to RUNNING with its receipt.
   *
   * Callers invoke this inside the copy transaction so both the copy and the
   * receipt settlement commit or roll back together. A failed copy throws
   * before the receipt transition, leaving the job PENDING with no receipt.
   *
   * @param callable():mixed $work
   *   Work executed inside the same transaction as the receipt settlement.
   */
  public function commitWithReceipt(array $request, string $receipt_ref, callable $work): mixed {
    $receipt_ref = trim($receipt_ref);
    if ($receipt_ref === '' || strlen($receipt_ref) > 100) {
      throw new \InvalidArgumentException('district_job_receipt_invalid');
    }
    $result = $work();
    $this->markCopied($request, $receipt_ref);
    return $result;
  }

  public function markCopied(array $request, string $receipt_ref): void {
    if ($receipt_ref === '' || trim($receipt_ref) !== $receipt_ref
      || strlen($receipt_ref) > self::MAX_RECEIPT_REF_BYTES) {
      throw new \InvalidArgumentException('district_job_receipt_invalid');
    }
    $material = $this->requestMaterial($request);
    $job_key = $this->jobKey($material['canonical']);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_job_missing');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      if ((string) $row['status'] === self::STATUS_RUNNING
        && $row['receipt_ref'] === $receipt_ref
        && $row['readiness_status'] === self::READINESS_PENDING) {
        return;
      }
      if ((string) $row['status'] !== self::STATUS_RUNNING) {
        throw new \RuntimeException('district_job_transition_invalid');
      }
      $updated = $this->database->update(self::TABLE)->fields([
        'readiness_status' => self::READINESS_PENDING,
        'receipt_ref' => $receipt_ref,
        'last_error' => NULL,
        'updated' => time(),
      ])
        ->condition('job_key', $job_key)
        ->condition('status', self::STATUS_RUNNING)
        ->execute();
      if ((int) $updated !== 1) {
        throw new \RuntimeException('district_job_transition_invalid');
      }
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Transitions a running or blocked-failed job to ready with a durable receipt.
   */
  public function markReady(array $request, string $receipt_ref): void {
    if ($receipt_ref === '' || trim($receipt_ref) !== $receipt_ref
      || strlen($receipt_ref) > self::MAX_RECEIPT_REF_BYTES) {
      throw new \InvalidArgumentException('district_job_receipt_invalid');
    }
    $material = $this->requestMaterial($request);
    $this->mutate($material, [self::STATUS_RUNNING, self::STATUS_FAILED], self::STATUS_READY, [
      'readiness_status' => self::READINESS_READY,
      'stage' => self::STAGE_READY,
      'receipt_ref' => $receipt_ref,
      'last_error' => NULL,
    ]);
  }

  /**
   * Transitions a pending or running job to failed with a bounded diagnostic.
   */
  public function markFailed(array $request, string $last_error): void {
    if ($last_error === '' || trim($last_error) === '') {
      throw new \InvalidArgumentException('district_job_error_invalid');
    }
    $bounded = mb_strcut($last_error, 0, self::MAX_ERROR_BYTES, 'UTF-8');
    $material = $this->requestMaterial($request);
    $this->mutate($material, [self::STATUS_PENDING, self::STATUS_RUNNING], self::STATUS_FAILED, [
      'readiness_status' => self::READINESS_FAILED,
      'receipt_ref' => NULL,
      'last_error' => $bounded,
    ]);
  }

  /**
   * Requeues a failed blocked job for a fresh dispatch attempt.
   */
  public function retryBlocked(array $request): bool {
    $material = $this->requestMaterial($request);
    $job_key = $this->jobKey($material['canonical']);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_job_missing');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      if ($row['status'] !== self::STATUS_FAILED || $row['readiness_status'] !== self::READINESS_BLOCKED) {
        throw new \RuntimeException('district_job_retry_requires_blocked_status');
      }
      $fields = [
        'status' => self::STATUS_PENDING,
        'stage' => self::STAGE_QUEUED,
        'readiness_status' => self::READINESS_PENDING,
        'receipt_ref' => NULL,
        'last_error' => NULL,
        'updated' => time(),
      ];
      $this->clearStartedAt($fields);
      $updated = $this->database->update(self::TABLE)->fields($fields)
        ->condition('job_key', $job_key)
        ->condition('status', self::STATUS_FAILED)
        ->condition('readiness_status', self::READINESS_BLOCKED)
        ->execute();
      if ((int) $updated !== 1) {
        throw new \RuntimeException('district_job_transition_invalid');
      }
      return TRUE;
    }
    finally {
      $this->lock->release($name);
    }
  }

  public function markBlocked(array $request, string $last_error): void {
    if ($last_error === '' || trim($last_error) === '') {
      throw new \InvalidArgumentException('district_job_error_invalid');
    }
    $bounded = mb_strcut($last_error, 0, self::MAX_ERROR_BYTES, 'UTF-8');
    $material = $this->requestMaterial($request);
    $current = $this->status((int) $material['canonical']['campaign_id'], $material['canonical']['world_id'], (int) $material['canonical']['level_id'], $material['canonical']['h3_r10']);
    if ($current !== NULL && $current['status'] === self::STATUS_FAILED && $current['readiness_status'] === self::READINESS_BLOCKED) {
      if ($current['last_error'] === $bounded) {
        return;
      }
      if ($current['receipt_ref'] === NULL) {
        $this->markReadyBlocked($request, $last_error);
        return;
      }
    }
    $this->mutate($material, [self::STATUS_RUNNING], self::STATUS_FAILED, [
      'readiness_status' => self::READINESS_BLOCKED,
      'last_error' => $bounded,
    ]);
  }

  /**
   * Records a post-copy readiness failure on a ready job.
   *
   * The durable copy receipt is retained so a repeated load can re-validate
   * post-conditions without re-dispatching the copy executor.
   */
  public function markReadyBlocked(array $request, string $last_error): void {
    if ($last_error === '' || trim($last_error) === '') {
      throw new \InvalidArgumentException('district_job_error_invalid');
    }
    $bounded = mb_strcut($last_error, 0, self::MAX_ERROR_BYTES, 'UTF-8');
    $material = $this->requestMaterial($request);
    $current = $this->status((int) $material['canonical']['campaign_id'], $material['canonical']['world_id'], (int) $material['canonical']['level_id'], $material['canonical']['h3_r10']);
    if ($current !== NULL && $current['status'] === self::STATUS_FAILED && $current['readiness_status'] === self::READINESS_BLOCKED) {
      if ($current['last_error'] === $bounded) {
        return;
      }
      $this->mutate($material, [self::STATUS_FAILED], self::STATUS_FAILED, [
        'readiness_status' => self::READINESS_BLOCKED,
        'last_error' => $bounded,
        'receipt_ref' => $current['receipt_ref'],
      ]);
      return;
    }
    if ($current !== NULL && $current['status'] === self::STATUS_FAILED) {
      $this->mutate($material, [self::STATUS_FAILED], self::STATUS_FAILED, [
        'readiness_status' => self::READINESS_BLOCKED,
        'last_error' => $bounded,
        'receipt_ref' => $current['receipt_ref'],
      ]);
      return;
    }
    $this->mutate($material, [self::STATUS_READY, self::STATUS_RUNNING, self::STATUS_PENDING], self::STATUS_FAILED, [
      'readiness_status' => self::READINESS_BLOCKED,
      'last_error' => $bounded,
    ]);
  }

  /**
   * Records a post-copy terminal failure on a ready job while keeping receipt.
   */
  public function markReadyFailed(array $request, string $last_error): void {
    if ($last_error === '' || trim($last_error) === '') {
      throw new \InvalidArgumentException('district_job_error_invalid');
    }
    $bounded = mb_strcut($last_error, 0, self::MAX_ERROR_BYTES, 'UTF-8');
    $material = $this->requestMaterial($request);
    $current = $this->status((int) $material['canonical']['campaign_id'], $material['canonical']['world_id'], (int) $material['canonical']['level_id'], $material['canonical']['h3_r10']);
    if ($current !== NULL && $current['status'] === self::STATUS_FAILED && $current['readiness_status'] === self::READINESS_FAILED && $current['last_error'] === $bounded) {
      return;
    }
    $this->mutate($material, [self::STATUS_READY, self::STATUS_RUNNING, self::STATUS_PENDING, self::STATUS_FAILED], self::STATUS_FAILED, [
      'readiness_status' => self::READINESS_FAILED,
      'last_error' => $bounded,
    ]);
  }

  /**
   * Explicitly retries only a failed job using its immutable stored request.
   */
  public function retryFailed(array $request): bool {
    $material = $this->requestMaterial($request);
    $job_key = $this->jobKey($material['canonical']);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_job_missing');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      if ($row['status'] !== self::STATUS_FAILED) {
        throw new \RuntimeException('district_job_retry_requires_failed_status');
      }
      $fields = [
        'status' => self::STATUS_PENDING,
        'readiness_status' => self::READINESS_PENDING,
        'stage' => self::STAGE_QUEUED,
        'receipt_ref' => NULL,
        'last_error' => NULL,
        'updated' => time(),
      ];
      $this->clearStartedAt($fields);
      $updated = $this->database->update(self::TABLE)->fields($fields)
        ->condition('job_key', $job_key)
        ->condition('status', self::STATUS_FAILED)
        ->execute();
      if ((int) $updated !== 1) {
        throw new \RuntimeException('district_job_transition_invalid');
      }
      return TRUE;
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Recovers bounded stale pending and running jobs once per lease window.
   */
  public function recoverStale(int $stale_after = self::STALE_AFTER_SECONDS, int $limit = 100): int {
    if ($stale_after < 1 || $limit < 1) {
      throw new \InvalidArgumentException('district_job_stale_config_invalid');
    }
    $limit = min($limit, 100);
    $cutoff = time() - $stale_after;
    $rows = $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('status', [self::STATUS_PENDING, self::STATUS_RUNNING], 'IN')
      ->condition('updated', $cutoff, '<=')
      ->orderBy('updated')
      ->range(0, $limit)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $recovered = 0;
    foreach ($rows as $row) {
      $job_key = (string) $row['job_key'];
      $name = $this->lockName($job_key);
      if (!$this->lock->acquire($name, 900.0)) {
        continue;
      }
      try {
        $current = $this->loadByKey($job_key);
        if ($current === NULL
          || !in_array($current['status'], [self::STATUS_PENDING, self::STATUS_RUNNING], TRUE)
          || (int) $current['updated'] > $cutoff) {
          continue;
        }
        $fields = ['updated' => time()];
        if ($current['status'] === self::STATUS_RUNNING) {
          $fields['status'] = self::STATUS_PENDING;
          $fields['readiness_status'] = self::READINESS_PENDING;
          $fields['receipt_ref'] = NULL;
          $fields['last_error'] = NULL;
          $this->clearStartedAt($fields);
        }
        $this->database->update(self::TABLE)->fields($fields)
          ->condition('job_key', $job_key)
          ->condition('status', $current['status'])
          ->condition('updated', $cutoff, '<=')
          ->execute();
        $recovered++;
      }
      finally {
        $this->lock->release($name);
      }
    }
    return $recovered;
  }

  /**
   * Applies a locked state mutation after verifying immutable request material.
   */
  private function mutate(array $material, array $from, string $to, array $fields, bool $increment_attempts = FALSE): void {
    $job_key = $this->jobKey($material['canonical']);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw DistrictJobBusyException::fromToken();
    }

    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('district_job_missing');
      }
      $this->assertRequestMatches($row, $material['hash'], $material['json']);
      if (!in_array($row['status'], $from, TRUE)) {
        throw new \RuntimeException('district_job_transition_invalid');
      }
      $update = $fields + ['status' => $to, 'updated' => time()];
      if ($increment_attempts) {
        $update['attempts'] = (int) $row['attempts'] + 1;
      }
      $updated = $this->database->update(self::TABLE)->fields($update)
        ->condition('job_key', $job_key)
        ->condition('status', $from, 'IN')
        ->execute();
      if ((int) $updated !== 1) {
        throw new \RuntimeException('district_job_transition_invalid');
      }
    }
    finally {
      $this->lock->release($name);
    }
  }

  private function supportsStartedAt(): bool {
    return $this->database->schema()->tableExists(self::TABLE)
      && $this->database->schema()->fieldExists(self::TABLE, 'started_at');
  }

  private function clearStartedAt(array &$fields): void {
    if ($this->supportsStartedAt()) {
      $fields['started_at'] = NULL;
    }
  }

  /**
   * Normalizes and validates a request into immutable material and urgency.
   *
   * @return array{canonical: array<string, mixed>, json: string, hash: string, urgency: string}
   *   Canonical immutable request, its JSON encoding, SHA-256 hash, and
   *   normalized mutable urgency.
   */
  private function requestMaterial(array $request): array {
    if ($request === [] || array_is_list($request)) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    foreach (array_keys($request) as $key) {
      if (!in_array($key, self::REQUEST_FIELDS, TRUE)) {
        throw new \InvalidArgumentException('district_job_request_invalid');
      }
    }

    $campaign_id = $this->assertCampaignId($request['campaign_id'] ?? NULL);
    $world_id = $this->assertWorldId($request['world_id'] ?? NULL);
    $level_id = $this->assertLevelId($request['level_id'] ?? NULL);
    $profile_id = $this->resolveProfileId($request);
    $source_kind = $this->resolveSourceKind($request['source_kind'] ?? NULL);
    $h3_r10 = $this->normalizeH3R10($request['h3_r10'] ?? NULL);
    $h3_r8 = $this->resolveH3R8($request, $h3_r10);
    $seed = $this->resolveSeed($request, $campaign_id, $world_id, $level_id, $h3_r10, $profile_id, $source_kind);
    $urgency = array_key_exists('urgency', $request) && $request['urgency'] !== NULL
      ? $this->normalizeUrgency($request['urgency'])
      : self::DEFAULT_URGENCY;
    $source_version_id = $this->resolveSourceVersionId($request);
    $private_policy = $this->resolvePrivatePolicy($request, $source_kind);

    $canonical_fields = [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'profile_id' => $profile_id,
      'source_kind' => $source_kind,
      'h3_r10' => $h3_r10,
      'h3_r8' => $h3_r8,
      'seed' => $seed,
    ];
    if ($source_version_id !== NULL) {
      $canonical_fields['source_version_id'] = $source_version_id;
    }
    if ($private_policy !== NULL) {
      $canonical_fields['private_policy'] = $private_policy;
    }
    $canonical = $this->canonicalize($canonical_fields);
    if (!is_array($canonical) || array_is_list($canonical)) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    try {
      $json = json_encode(
        $canonical,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
      );
    }
    catch (\JsonException $exception) {
      throw new \InvalidArgumentException('district_job_request_invalid', 0, $exception);
    }
    return [
      'canonical' => $canonical,
      'json' => $json,
      'hash' => hash('sha256', $json),
      'urgency' => $urgency,
    ];
  }

  private function assertCampaignId(mixed $raw): int {
    if (!is_int($raw) || $raw <= 0) {
      throw new \InvalidArgumentException('district_job_campaign_id_invalid');
    }
    return $raw;
  }

  private function assertWorldId(mixed $raw): string {
    if (!is_string($raw) || $raw === '' || trim($raw) !== $raw || strlen($raw) > 128
      || !mb_check_encoding($raw, 'UTF-8')) {
      throw new \InvalidArgumentException('district_job_world_id_invalid');
    }
    return $raw;
  }

  private function assertLevelId(mixed $raw): int {
    if (!is_int($raw) || $raw < self::MIN_LEVEL_ID || $raw > self::MAX_LEVEL_ID) {
      throw new \InvalidArgumentException('district_job_level_id_invalid');
    }
    return $raw;
  }

  private function resolveProfileId(array $request): string {
    $has_id = array_key_exists('profile_id', $request) && $request['profile_id'] !== NULL;
    $has_alias = array_key_exists('profile', $request) && $request['profile'] !== NULL;
    if (!$has_id && !$has_alias) {
      throw new \InvalidArgumentException('district_job_profile_invalid');
    }
    $profile_id = $has_id ? $this->normalizeProfileId($request['profile_id']) : NULL;
    if ($has_alias) {
      $alias = $this->normalizeProfileId($request['profile']);
      if ($profile_id !== NULL && $profile_id !== $alias) {
        throw new \InvalidArgumentException('district_job_profile_invalid');
      }
      $profile_id = $alias;
    }
    return (string) $profile_id;
  }

  private function normalizeProfileId(mixed $raw): string {
    if (!is_string($raw)) {
      throw new \InvalidArgumentException('district_job_profile_invalid');
    }
    $value = trim($raw);
    if ($value === '' || strlen($value) > 255 || !mb_check_encoding($value, 'UTF-8')) {
      throw new \InvalidArgumentException('district_job_profile_invalid');
    }
    return $value;
  }

  private function resolveSourceKind(mixed $raw): string {
    if (!is_string($raw)) {
      throw new \InvalidArgumentException('district_job_source_kind_invalid');
    }
    $value = strtolower(trim($raw));
    $value = self::SOURCE_KIND_ALIASES[$value] ?? $value;
    if (!in_array($value, self::SOURCE_KINDS, TRUE)) {
      throw new \InvalidArgumentException('district_job_source_kind_invalid');
    }
    return $value;
  }

  private function normalizeH3R10(mixed $raw): string {
    if (!is_string($raw) || trim($raw) === '') {
      throw new \InvalidArgumentException('district_job_h3_r10_invalid');
    }
    $value = strtolower(trim($raw));
    if (!preg_match('/^[0-9a-f]{15}$/D', $value)
      || H3SpatialHelper::h3CellResolution($value) !== 10) {
      throw new \InvalidArgumentException('district_job_h3_r10_invalid');
    }
    return $value;
  }

  private function resolveH3R8(array $request, string $h3_r10): string {
    $expected = H3SpatialHelper::h3CellParent($h3_r10, 8);
    if (!array_key_exists('h3_r8', $request) || $request['h3_r8'] === NULL) {
      return $expected;
    }
    $raw = $request['h3_r8'];
    if (!is_string($raw) || trim($raw) === '') {
      throw new \InvalidArgumentException('district_job_h3_r8_invalid');
    }
    $value = strtolower(trim($raw));
    if (!preg_match('/^[0-9a-f]{15}$/D', $value)
      || H3SpatialHelper::h3CellResolution($value) !== 8) {
      throw new \InvalidArgumentException('district_job_h3_r8_invalid');
    }
    if ($value !== $expected) {
      throw new \InvalidArgumentException('district_job_h3_r8_mismatch');
    }
    return $value;
  }

  private function resolveSeed(array $request, int $campaign_id, string $world_id, int $level_id, string $h3_r10, string $profile_id, string $source_kind): int {
    if (array_key_exists('seed', $request) && $request['seed'] !== NULL) {
      $raw = $request['seed'];
      if (!is_int($raw) || $raw < 0 || $raw > self::MAX_SEED) {
        throw new \InvalidArgumentException('district_job_seed_invalid');
      }
      return $raw;
    }
    try {
      $material = json_encode([
        $campaign_id,
        $world_id,
        $level_id,
        $h3_r10,
        $profile_id,
        $source_kind,
      ], JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \InvalidArgumentException('district_job_request_invalid', 0, $exception);
    }
    return (int) (hexdec(substr(hash('sha256', $material), 0, 8)) & 0x7FFFFFFF);
  }

  /**
   * Resolves the optional published source version pinned to the request.
   *
   * Older requests without the field keep their canonical hash unchanged.
   */
  private function resolveSourceVersionId(array $request): ?string {
    if (!array_key_exists('source_version_id', $request) || $request['source_version_id'] === NULL) {
      return NULL;
    }
    $raw = $request['source_version_id'];
    if (!is_string($raw)) {
      throw new \InvalidArgumentException('district_job_source_version_id_invalid');
    }
    $value = trim($raw);
    if ($value === '' || strlen($value) > 100 || !mb_check_encoding($value, 'UTF-8')) {
      throw new \InvalidArgumentException('district_job_source_version_id_invalid');
    }
    return $value;
  }

  /**
   * Validates the optional campaign-private population policy carried on a job.
   *
   * Jobs without a policy keep the exact canonical shape used by published
   * copies and prefetch; the policy participates in the request hash when set.
   */
  private function resolvePrivatePolicy(array $request, string $source_kind): ?array {
    if (!array_key_exists('private_policy', $request) || $request['private_policy'] === NULL) {
      return NULL;
    }
    $policy = $request['private_policy'];
    if ($source_kind !== self::SOURCE_KIND_CAMPAIGN_PRIVATE
      || !is_array($policy) || array_is_list($policy)) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    $requested = array_keys($policy);
    sort($requested);
    $legacy_fields = array_values(array_filter(
      self::PRIVATE_POLICY_FIELDS,
      static fn(string $field): bool => $field !== 'vertical_rule',
    ));
    sort($legacy_fields);
    if ($requested !== self::PRIVATE_POLICY_FIELDS && $requested !== $legacy_fields) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    $seed_text = $policy['seed_text'];
    $party_level = $policy['party_level'];
    $population_rule = $policy['population_rule'];
    $vertical_rule = $policy['vertical_rule'] ?? 'planner';
    if (!is_string($seed_text) || $seed_text === '' || trim($seed_text) !== $seed_text || strlen($seed_text) > 256
      || !is_int($party_level) || $party_level < 1 || $party_level > 30
      || $population_rule !== 'party_level_1_5_seeded_0_75_to_5'
      || !in_array($vertical_rule, ['planner', 'paired_below'], TRUE)) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    return [
      'seed_text' => $seed_text,
      'party_level' => $party_level,
      'population_rule' => $population_rule,
      'vertical_rule' => $vertical_rule,
    ];
  }

  private function normalizeUrgency(mixed $raw): string {
    if (!is_string($raw)) {
      throw new \InvalidArgumentException('district_job_urgency_invalid');
    }
    $value = strtolower(trim($raw));
    if (!in_array($value, self::URGENCIES, TRUE)) {
      throw new \InvalidArgumentException('district_job_urgency_invalid');
    }
    return $value;
  }

  private function canonicalize(mixed $value): mixed {
    if (is_array($value)) {
      if (!array_is_list($value)) {
        ksort($value, SORT_STRING);
      }
      $canonical = [];
      foreach ($value as $key => $item) {
        $canonical[$key] = $this->canonicalize($item);
      }
      return $canonical;
    }
    if (is_object($value) || is_resource($value)) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    if ($value === NULL || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
      return $value;
    }
    throw new \InvalidArgumentException('district_job_request_invalid');
  }

  private function assertRequestMatches(array $row, string $hash, string $json): void {
    if (!is_string($row['request_hash'] ?? NULL)
      || !hash_equals($row['request_hash'], $hash)
      || ($row['request_json'] ?? NULL) !== $json) {
      throw new \RuntimeException('district_job_request_conflict');
    }
  }

  /**
   * Enrich a never-executed prefetch request with an authoritative source pin.
   *
   * Prefetch may enqueue identity-only authored-copy work before canonical
   * lookup identifies the exact published version. That pending request remains
   * mutable until the first execution; executed or terminal jobs retain their
   * immutable request contract.
   */
  private function pinMissingSourceVersion(array $existing, array $canonical, array $material): array {
    if (($canonical['source_kind'] ?? NULL) !== self::SOURCE_KIND_AUTHORED_COPY
      || !isset($canonical['source_version_id'])
      || (string) ($existing['status'] ?? '') !== self::STATUS_PENDING
      || (int) ($existing['attempts'] ?? 0) !== 0
      || trim((string) ($existing['receipt_ref'] ?? '')) !== '') {
      return $existing;
    }
    $stored = json_decode((string) ($existing['request_json'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($stored) || array_key_exists('source_version_id', $stored)) {
      return $existing;
    }
    $unpinned = $canonical;
    unset($unpinned['source_version_id']);
    if ($this->canonicalize($unpinned) !== $this->canonicalize($stored)) {
      return $existing;
    }
    $this->database->update(self::TABLE)
      ->fields([
        'request_hash' => $material['hash'],
        'request_json' => $material['json'],
        'updated' => time(),
      ])
      ->condition('job_key', $existing['job_key'])
      ->condition('status', self::STATUS_PENDING)
      ->condition('attempts', 0)
      ->condition('request_hash', $existing['request_hash'])
      ->execute();
    return $this->loadByKey((string) $existing['job_key']) ?? $existing;
  }

  private function loadByKey(string $job_key): ?array {
    $row = $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('job_key', $job_key)
      ->range(0, 1)
      ->execute()->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  private function lockName(string $job_key): string {
    return 'district_job.' . $job_key;
  }

  private function jobKey(array $canonical): string {
    return $this->identityKey(
      (int) $canonical['campaign_id'],
      (string) $canonical['world_id'],
      (int) $canonical['level_id'],
      (string) $canonical['h3_r10'],
    );
  }

  private function identityKey(int $campaign_id, string $world_id, int $level_id, string $h3_r10): string {
    return hash('sha256', json_encode([$campaign_id, $world_id, $level_id, $h3_r10], JSON_THROW_ON_ERROR));
  }

}
