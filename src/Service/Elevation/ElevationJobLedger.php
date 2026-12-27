<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Durable state machine for elevation jobs keyed by immutable request hashes.
 */
final class ElevationJobLedger {

  public const STATUS_PENDING = 'pending';
  public const STATUS_RUNNING = 'running';
  public const STATUS_READY = 'ready';
  public const STATUS_FAILED = 'failed';
  public const STALE_AFTER_SECONDS = 900;
  private const TABLE = 'dungeoncrawler_content_elevation_jobs';

  public function __construct(
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Insert a pending job, or return FALSE for an identical existing request.
   */
  public function enqueue(array $request): bool {
    [$canonical, $json, $hash] = $this->requestMaterial($request);
    $job_key = $this->jobKey($canonical);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('elevation_job_busy');
    }
    try {
      $existing = $this->loadByKey($job_key);
      if ($existing !== NULL) {
        $this->assertRequestMatches($existing, $hash, $json);
        return FALSE;
      }
      $now = time();
      $this->database->insert(self::TABLE)->fields([
        'job_key' => $job_key,
        'campaign_id' => $canonical['campaign_id'],
        'world_id' => $canonical['world_id'],
        'level_id' => $canonical['level_id'],
        'district_h3' => $canonical['district_h3'],
        'request_hash' => $hash,
        'request_json' => $json,
        'status' => self::STATUS_PENDING,
        'result_ref' => NULL,
        'last_error' => NULL,
        'attempts' => 0,
        'created' => $now,
        'updated' => $now,
      ])->execute();
      return TRUE;
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Return the stored elevation job row for a district identity.
   */
  public function status(int $campaign_id, string $world_id, int $level_id, string $district_h3): ?array {
    return $this->loadByKey($this->identityKey($campaign_id, $world_id, $level_id, $district_h3));
  }

  /**
   * Return the immutable SHA-256 hash for a normalized request.
   */
  public function requestHash(array $request): string {
    return $this->requestMaterial($request)[2];
  }

  /**
   * Transition a pending job to running and increment its attempt count.
   */
  public function markRunning(array $request): void {
    [$canonical, $json, $hash] = $this->requestMaterial($request);
    $this->mutate($canonical, $json, $hash, [self::STATUS_PENDING], self::STATUS_RUNNING, [
      'result_ref' => NULL,
      'last_error' => NULL,
    ], TRUE);
  }

  /**
   * Transition a running job to ready with a durable result reference.
   */
  public function markReady(array $request, string $result_ref): void {
    if ($result_ref === '' || trim($result_ref) !== $result_ref || strlen($result_ref) > 100) {
      throw new \InvalidArgumentException('elevation_job_result_invalid');
    }
    [$canonical, $json, $hash] = $this->requestMaterial($request);
    $this->mutate($canonical, $json, $hash, [self::STATUS_RUNNING], self::STATUS_READY, [
      'result_ref' => $result_ref,
      'last_error' => NULL,
    ]);
  }

  /**
   * Transition a pending or running job to failed with a bounded diagnostic.
   */
  public function markFailed(array $request, string $last_error): void {
    if ($last_error === '') {
      throw new \InvalidArgumentException('elevation_job_error_invalid');
    }
    $bounded = mb_strcut($last_error, 0, 1000, 'UTF-8');
    [$canonical, $json, $hash] = $this->requestMaterial($request);
    $this->mutate($canonical, $json, $hash, [self::STATUS_PENDING, self::STATUS_RUNNING], self::STATUS_FAILED, [
      'result_ref' => NULL,
      'last_error' => $bounded,
    ]);
  }

  /**
   * Explicitly retry only a failed job using its immutable stored request.
   */
  public function retryFailed(array $request): bool {
    [$canonical, $json, $hash] = $this->requestMaterial($request);
    $job_key = $this->jobKey($canonical);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('elevation_job_busy');
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('elevation_job_missing');
      }
      $this->assertRequestMatches($row, $hash, $json);
      if ($row['status'] !== self::STATUS_FAILED) {
        throw new \RuntimeException('elevation_job_retry_requires_failed_status');
      }
      $this->database->update(self::TABLE)->fields([
        'status' => self::STATUS_PENDING,
        'result_ref' => NULL,
        'last_error' => NULL,
        'updated' => time(),
      ])->condition('job_key', $job_key)->condition('status', self::STATUS_FAILED)->execute();
      return TRUE;
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Recover bounded stale pending and running jobs once per lease window.
   */
  public function recoverStale(int $stale_after = self::STALE_AFTER_SECONDS, int $limit = 100): int {
    if ($stale_after < 1 || $limit < 1) {
      throw new \InvalidArgumentException('elevation_job_stale_config_invalid');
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
          $fields['result_ref'] = NULL;
          $fields['last_error'] = NULL;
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

  private function mutate(array $request, string $json, string $hash, array $from, string $to, array $fields, bool $increment_attempts = FALSE): void {
    $job_key = $this->jobKey($request);
    $name = $this->lockName($job_key);
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('elevation_job_busy');
    }
    try {
      $row = $this->loadByKey($job_key);
      if ($row === NULL) {
        throw new \RuntimeException('elevation_job_missing');
      }
      $this->assertRequestMatches($row, $hash, $json);
      if (!in_array($row['status'], $from, TRUE)) {
        throw new \RuntimeException('elevation_job_transition_invalid');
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
        throw new \RuntimeException('elevation_job_transition_invalid');
      }
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * @return array{0: array<string,mixed>, 1: string, 2: string}
   */
  private function requestMaterial(array $request): array {
    $this->validateIdentity($request);
    $canonical = $this->canonicalize($request);
    if (!is_array($canonical) || array_is_list($canonical)) {
      throw new \InvalidArgumentException('elevation_job_request_invalid');
    }
    try {
      $json = json_encode(
        $canonical,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
      );
    }
    catch (\JsonException $exception) {
      throw new \InvalidArgumentException('elevation_job_request_invalid', 0, $exception);
    }
    return [$canonical, $json, hash('sha256', $json)];
  }

  private function validateIdentity(array $request): void {
    if (!is_int($request['campaign_id'] ?? NULL) || $request['campaign_id'] <= 0
      || !is_string($request['world_id'] ?? NULL) || $request['world_id'] === ''
      || trim($request['world_id']) !== $request['world_id'] || strlen($request['world_id']) > 128
      || !is_int($request['level_id'] ?? NULL)
      || !is_string($request['district_h3'] ?? NULL)
      || !preg_match('/^[0-9a-f]{15}$/D', $request['district_h3'])
      || H3SpatialHelper::h3CellResolution($request['district_h3']) !== 10) {
      throw new \InvalidArgumentException('elevation_job_request_invalid');
    }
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
      throw new \InvalidArgumentException('elevation_job_request_invalid');
    }
    if ($value === NULL || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
      return $value;
    }
    throw new \InvalidArgumentException('elevation_job_request_invalid');
  }

  private function assertRequestMatches(array $row, string $hash, string $json): void {
    if (!is_string($row['request_hash'] ?? NULL)
      || !hash_equals($row['request_hash'], $hash)
      || ($row['request_json'] ?? NULL) !== $json) {
      throw new \RuntimeException('elevation_job_request_conflict');
    }
  }

  private function loadByKey(string $job_key): ?array {
    $row = $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('job_key', $job_key)
      ->range(0, 1)
      ->execute()->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  private function lockName(string $job_key): string {
    return 'elevation_job.' . $job_key;
  }

  private function jobKey(array $request): string {
    return $this->identityKey(
      $request['campaign_id'],
      $request['world_id'],
      $request['level_id'],
      $request['district_h3'],
    );
  }

  private function identityKey(int $campaign_id, string $world_id, int $level_id, string $district_h3): string {
    return hash('sha256', json_encode([$campaign_id, $world_id, $level_id, $district_h3], JSON_THROW_ON_ERROR));
  }

}
