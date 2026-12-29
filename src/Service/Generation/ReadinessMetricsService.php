<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Read-only aggregation for forward-only district readiness.
 */
final class ReadinessMetricsService {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Build one operational readiness snapshot.
   *
   * @return array<string, mixed>
   */
  public function summary(
    int $cutover,
    int $window_seconds,
    ?string $origin_h3_r10 = NULL,
    int $level_id = 0,
  ): array {
    if ($cutover < 0 || $window_seconds <= 0) {
      throw new \InvalidArgumentException('readiness_metrics_window_invalid');
    }
    return [
      'cutover' => $cutover,
      'window_seconds' => $window_seconds,
      'districts' => $this->districtMetrics($cutover, $window_seconds, $origin_h3_r10, $level_id),
      'canonical' => $this->canonicalMetrics($cutover, $window_seconds),
      'images' => $this->imageMetrics($cutover, $window_seconds),
      'encounters' => $this->encounterMetrics($cutover, $window_seconds),
    ];
  }

  /**
   * @return array<string, mixed>
   */
  public function districtMetrics(
    int $cutover,
    int $window_seconds,
    ?string $origin_h3_r10 = NULL,
    int $level_id = 0,
  ): array {
    $table = 'dungeoncrawler_content_district_jobs';
    $result = [
      'available' => FALSE,
      'jobs' => 0,
      'statuses' => [],
      'queue_wait_ms' => NULL,
      'processing_ms' => NULL,
      'ring1_coverage' => NULL,
    ];
    if (!$this->database->schema()->tableExists($table)) {
      return $result;
    }
    $has_started = $this->database->schema()->fieldExists($table, 'started_at');
    $fields = ['status', 'h3_r10', 'level_id', 'created', 'updated'];
    if ($has_started) {
      $fields[] = 'started_at';
    }
    $since = max($cutover, $this->time->getCurrentTime() - $window_seconds);
    $rows = $this->database->select($table, 'j')->fields('j', $fields)
      ->condition('created', $since, '>=')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $statuses = [];
    $waits = [];
    $durations = [];
    foreach ($rows as $row) {
      $status = (string) ($row['status'] ?? '');
      $statuses[$status] = ($statuses[$status] ?? 0) + 1;
      if ($has_started && is_numeric($row['started_at'] ?? NULL)) {
        $waits[] = max(0, ((int) $row['started_at'] - (int) $row['created']) * 1000);
        if (in_array($status, [DistrictJobLedger::STATUS_READY, DistrictJobLedger::STATUS_FAILED], TRUE)
          && is_numeric($row['updated'] ?? NULL)) {
          $durations[] = max(0, ((int) $row['updated'] - (int) $row['started_at']) * 1000);
        }
      }
    }
    ksort($statuses, SORT_STRING);
    $result['available'] = TRUE;
    $result['jobs'] = count($rows);
    $result['statuses'] = $statuses;
    $result['queue_wait_ms'] = $this->durationSummary($waits);
    $result['processing_ms'] = $this->durationSummary($durations);
    if ($origin_h3_r10 !== NULL && $origin_h3_r10 !== '') {
      $ring = array_values(array_filter(
        H3SpatialHelper::h3GridDisk($origin_h3_r10, 1),
        static fn(string $cell): bool => $cell !== $origin_h3_r10,
      ));
      $ready = [];
      if ($ring !== []) {
        $ready = $this->database->select($table, 'j')
          ->fields('j', ['h3_r10'])
          ->condition('h3_r10', $ring, 'IN')
          ->condition('level_id', $level_id)
          ->condition('created', $cutover, '>=')
          ->condition('status', DistrictJobLedger::STATUS_READY)
          ->execute()->fetchCol();
      }
      $result['ring1_coverage'] = [
        'required' => count($ring),
        'ready' => count(array_unique($ready)),
        'ratio' => count($ring) === 0 ? NULL : round(count(array_unique($ready)) / count($ring), 4),
      ];
    }
    return $result;
  }

  /**
   * @return array<string, mixed>
   */
  public function canonicalMetrics(int $cutover, int $window_seconds): array {
    $result = [
      'available' => FALSE,
      'districts' => 0,
      'canonical_reused' => 0,
      'canonical_generated' => 0,
      'runtime_only' => 0,
      'model_calls' => 0,
      'image_calls' => 0,
      'reuse_rate' => NULL,
    ];
    $table = 'dc_forest_cave_population';
    if (!$this->database->schema()->tableExists($table)) {
      return $result;
    }
    $since = max($cutover, $this->time->getCurrentTime() - $window_seconds);
    $rows = $this->database->select($table, 'p')->fields('p', ['population_payload'])
      ->condition('created', $since, '>=')
      ->execute()->fetchCol();
    $result['available'] = TRUE;
    foreach ($rows as $json) {
      $snapshot = json_decode((string) $json, TRUE);
      if (!is_array($snapshot)) {
        continue;
      }
      $metrics = is_array($snapshot['metrics'] ?? NULL) ? $snapshot['metrics'] : [];
      $result['districts']++;
      $result['canonical_reused'] += (int) ($metrics['canonical_reused_count'] ?? 0);
      $result['canonical_generated'] += (int) ($metrics['canonical_generated_count'] ?? 0);
      $result['runtime_only'] += (int) ($metrics['runtime_only_count'] ?? 0);
      $result['model_calls'] += (int) ($metrics['model_calls'] ?? 0);
      $result['image_calls'] += (int) ($metrics['image_calls'] ?? 0);
    }
    $total = $result['canonical_reused'] + $result['canonical_generated'] + $result['runtime_only'];
    $result['reuse_rate'] = $total === 0 ? NULL : round($result['canonical_reused'] / $total, 4);
    return $result;
  }

  /**
   * @return array<string, mixed>
   */
  public function imageMetrics(int $cutover, int $window_seconds): array {
    $since = max($cutover, $this->time->getCurrentTime() - $window_seconds);
    $result = [
      'jobs_available' => FALSE,
      'job_states' => [],
      'queue_wait_ms' => NULL,
      'provider_ms' => NULL,
      'completed_images' => 0,
      'duplicate_job_keys' => 0,
    ];
    $jobs_table = 'dungeoncrawler_content_canonical_image_jobs';
    if ($this->database->schema()->tableExists($jobs_table)) {
      $rows = $this->database->select($jobs_table, 'j')
        ->fields('j', ['job_key', 'status', 'queued_at', 'started_at', 'completed_at'])
        ->condition('queued_at', $since, '>=')
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $waits = [];
      $durations = [];
      $states = [];
      $keys = [];
      foreach ($rows as $row) {
        $state = (string) ($row['status'] ?? '');
        $states[$state] = ($states[$state] ?? 0) + 1;
        $key = (string) ($row['job_key'] ?? '');
        if ($key !== '') {
          $keys[$key] = ($keys[$key] ?? 0) + 1;
        }
        if (is_numeric($row['started_at'] ?? NULL)) {
          $waits[] = max(0, ((int) $row['started_at'] - (int) $row['queued_at']) * 1000);
          if (is_numeric($row['completed_at'] ?? NULL)) {
            $durations[] = max(0, ((int) $row['completed_at'] - (int) $row['started_at']) * 1000);
          }
        }
      }
      ksort($states, SORT_STRING);
      $result['jobs_available'] = TRUE;
      $result['job_states'] = $states;
      $result['queue_wait_ms'] = $this->durationSummary($waits);
      $result['provider_ms'] = $this->durationSummary($durations);
      $result['duplicate_job_keys'] = count(array_filter($keys, static fn(int $count): bool => $count > 1));
    }
    if ($this->database->schema()->tableExists('dc_generated_images')) {
      $result['completed_images'] = (int) $this->database->select('dc_generated_images', 'i')
        ->condition('created', $since, '>=')
        ->condition('status', 'ready')
        ->countQuery()->execute()->fetchField();
    }
    return $result;
  }

  /**
   * @return array<string, mixed>
   */
  public function encounterMetrics(int $cutover, int $window_seconds): array {
    $table = 'ai_conversation_api_usage';
    $result = [
      'available' => FALSE,
      'attempts' => 0,
      'requests' => 0,
      'turns' => 0,
      'calls_per_turn' => NULL,
      'tokens' => ['input' => 0, 'output' => 0],
      'latency_ms' => NULL,
      'estimated_cost' => NULL,
    ];
    if (!$this->database->schema()->tableExists($table)) {
      return $result;
    }
    $since = max($cutover, $this->time->getCurrentTime() - $window_seconds);
    $fields = ['operation', 'timestamp', 'context_data'];
    foreach (['input_tokens', 'output_tokens', 'duration_ms', 'estimated_cost'] as $field) {
      if ($this->database->schema()->fieldExists($table, $field)) {
        $fields[] = $field;
      }
    }
    $rows = $this->database->select($table, 'u')->fields('u', $fields)
      ->condition('module', 'dungeoncrawler_content')
      ->condition('operation', 'encounter_npc_recommendation')
      ->condition('timestamp', $since, '>=')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $requests = [];
    $turns = [];
    $durations = [];
    $cost = 0.0;
    $has_cost = FALSE;
    foreach ($rows as $row) {
      $context = json_decode((string) ($row['context_data'] ?? ''), TRUE);
      $context = is_array($context) ? $context : [];
      $request_id = trim((string) ($context['request_id'] ?? ''));
      if ($request_id !== '') {
        $requests[$request_id] = TRUE;
      }
      $turn_key = implode(':', [
        (string) ($context['campaign_id'] ?? ''),
        (string) ($context['encounter_id'] ?? ''),
        (string) ($context['current_actor_entity_ref'] ?? ''),
        (string) ($context['current_round'] ?? ''),
      ]);
      if (trim($turn_key, ':') !== '') {
        $turns[$turn_key] = ($turns[$turn_key] ?? 0) + 1;
      }
      $result['tokens']['input'] += (int) ($row['input_tokens'] ?? 0);
      $result['tokens']['output'] += (int) ($row['output_tokens'] ?? 0);
      if (is_numeric($row['duration_ms'] ?? NULL)) {
        $durations[] = (int) $row['duration_ms'];
      }
      if (is_numeric($row['estimated_cost'] ?? NULL) && (float) $row['estimated_cost'] > 0) {
        $has_cost = TRUE;
        $cost += (float) $row['estimated_cost'];
      }
    }
    $result['available'] = TRUE;
    $result['attempts'] = count($rows);
    $result['requests'] = count($requests);
    $result['turns'] = count($turns);
    $result['calls_per_turn'] = $turns === [] ? NULL : round(count($rows) / count($turns), 4);
    $result['latency_ms'] = $this->durationSummary($durations);
    $result['estimated_cost'] = $has_cost ? round($cost, 6) : NULL;
    return $result;
  }

  /**
   * @return array{count:int,p50:?int,p95:?int,max:?int}|null
   */
  private function durationSummary(array $durations): ?array {
    if ($durations === []) {
      return NULL;
    }
    $durations = array_values(array_map('intval', $durations));
    sort($durations, SORT_NUMERIC);
    return [
      'count' => count($durations),
      'p50' => $durations[(int) floor((count($durations) - 1) * 0.50)],
      'p95' => $durations[(int) floor((count($durations) - 1) * 0.95)],
      'max' => max($durations),
    ];
  }

}
