<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Bounded, explicitly configured generated district scheduling.
 *
 * This service is an integration component, not a campaign entrypoint. Its
 * caller must confirm a player has entered the ready district before invoking
 * enqueueNeighbors(). The worker must call process(), never enqueueNeighbors().
 */
final class ForestCaveDistrictQueue {

  public const ITEM_KIND = 'forest_cave_district_v1';
  public const QUEUE_ID = 'dungeoncrawler_content.forest_cave_district';
  public const POPULATION_RULE = 'party_level_1_5_seeded_0_75_to_5';
  private const TABLE = 'dc_forest_cave_district_jobs';

  public function __construct(
    private readonly Connection $database,
    private readonly QueueFactory $queues,
    private readonly LockBackendInterface $lock,
    private readonly ForestCaveDistrictProvisionerInterface $provisioner,
  ) {}

  /**
   * Schedule the first district with an explicit, immutable population policy.
   */
  public function enqueueInitial(int $campaign_id, string $world_id, string $district_h3, string $seed, int $party_level, string $population_rule): bool {
    return $this->enqueue($this->initialRequest($campaign_id, $world_id, $district_h3, $seed, $party_level, $population_rule));
  }

  /**
   * Provision the launch district synchronously, including actor population.
   */
  public function provisionInitial(int $campaign_id, string $world_id, string $district_h3, string $seed, int $party_level, string $population_rule): array {
    $request = $this->initialRequest($campaign_id, $world_id, $district_h3, $seed, $party_level, $population_rule);
    $this->enqueue($request);
    $this->process(['kind' => self::ITEM_KIND, 'request' => $request]);
    $status = $this->loadRequest($request);
    if ($status === NULL || $status['status'] !== 'ready' || empty($status['runtime_district_id'])) {
      throw new \RuntimeException('forest_cave_initial_district_not_ready');
    }
    return $status;
  }

  private function initialRequest(int $campaign_id, string $world_id, string $district_h3, string $seed, int $party_level, string $population_rule): array {
    $request = [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => 0,
      'district_h3' => $district_h3,
      'seed' => $seed,
      'party_level' => $party_level,
      'population_rule' => $population_rule,
    ];
    $this->validateRequest($request);
    return $request;
  }

  /**
   * Enqueue only native one-ring neighbors after a confirmed player entry.
   */
  public function enqueueNeighbors(int $campaign_id, string $world_id, int $level_id, string $entered_h3): int {
    if ($campaign_id <= 0 || $world_id === '' || trim($world_id) !== $world_id
      || !preg_match('/^[0-9a-f]{15}$/D', $entered_h3)
      || H3SpatialHelper::h3CellResolution($entered_h3) !== 14) {
      throw new \InvalidArgumentException('forest_cave_entry_identity_invalid');
    }
    $district_h3 = H3SpatialHelper::h3CellParent($entered_h3, 10);
    $source = $this->load($campaign_id, $world_id, $level_id, $district_h3);
    if ($source === NULL || $source['status'] !== 'ready') {
      throw new \RuntimeException('forest_cave_entered_district_not_ready');
    }
    $request = $this->requestFromRow($source);
    $count = 0;
    foreach (H3SpatialHelper::h3GridDisk($district_h3, 1) as $neighbor) {
      if ($neighbor === $district_h3) {
        continue;
      }
      $request['district_h3'] = $neighbor;
      $count += (int) $this->enqueue($request);
    }
    return $count;
  }

  /**
   * Record confirmed player movement, ignoring non-generated district cells.
   *
   * The caller must invoke this only after actor placement has been updated,
   * within the same transaction. Each distinct traversed district is handled
   * once; queued work never calls this method.
   *
   * @param list<string> $path
   *   Confirmed R14 cells in traversal order.
   */
  public function confirmedPlayerMovement(int $campaign_id, string $world_id, int $level_id, array $path): int {
    $visited = [];
    $queued = 0;
    foreach ($path as $cell) {
      if (!is_string($cell) || !preg_match('/^[0-9a-f]{15}$/D', $cell)
        || H3SpatialHelper::h3CellResolution($cell) !== 14) {
        throw new \InvalidArgumentException('forest_cave_entry_identity_invalid');
      }
      $district = H3SpatialHelper::h3CellParent($cell, 10);
      if (isset($visited[$district])) {
        continue;
      }
      $visited[$district] = TRUE;
      $status = $this->load($campaign_id, $world_id, $level_id, $district);
      if ($status !== NULL) {
        $queued += $this->enqueueNeighbors($campaign_id, $world_id, $level_id, $cell);
      }
    }
    return $queued;
  }

  /**
   * Process one item without recursively expanding the generated district.
   */
  public function process(array $item): void {
    if (($item['kind'] ?? NULL) !== self::ITEM_KIND || !is_array($item['request'] ?? NULL)) {
      throw new \InvalidArgumentException('forest_cave_queue_item_invalid');
    }
    $request = $item['request'];
    $this->validateRequest($request);
    $name = $this->lockName($request);
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('forest_cave_district_busy');
    }
    $vertical_lock = 'forest_cave.vertical.' . hash('sha256', json_encode([
      $request['campaign_id'], $request['world_id'], $request['district_h3'],
    ], JSON_THROW_ON_ERROR));
    if (!$this->lock->acquire($vertical_lock, 900.0)) {
      $this->lock->release($name);
      throw new \RuntimeException('forest_cave_district_busy');
    }
    try {
      $row = $this->loadRequest($request);
      if ($row === NULL) {
        $campaign_exists = $this->database->select('dc_campaigns', 'c')
          ->fields('c', ['id'])->condition('id', $request['campaign_id'])
          ->range(0, 1)->execute()->fetchField();
        if ($campaign_exists === FALSE) {
          return;
        }
        throw new \RuntimeException('forest_cave_queue_request_missing');
      }
      if ($this->requestFromRow($row) !== $request) {
        throw new \RuntimeException('forest_cave_queue_request_mismatch');
      }
      if ($row['status'] === 'ready' || $row['status'] === 'failed') {
        return;
      }
      if ($row['status'] !== 'pending') {
        throw new \RuntimeException('forest_cave_queue_status_invalid');
      }
      $transaction = $this->database->startTransaction();
      try {
        $component = $this->verticalComponent($request);
        $runtime_ids = [];
        foreach ($component as $part) {
          $existing = $this->loadRequest($part);
          if ($existing === NULL) {
            $this->database->insert(self::TABLE)->fields($part + [
              'job_key' => $this->jobKey($part['campaign_id'], $part['world_id'], $part['level_id'], $part['district_h3']),
              'status' => 'pending', 'runtime_district_id' => NULL, 'last_error' => NULL, 'updated' => time(),
            ])->execute();
          }
          elseif ($this->requestFromRow($existing) !== $part || !in_array($existing['status'], ['pending', 'ready'], TRUE)) {
            throw new \RuntimeException('forest_cave_stair_companion_conflict');
          }
          $runtime_id = $this->provisioner->provision($part);
          if ($runtime_id === '' || trim($runtime_id) !== $runtime_id) {
            throw new \RuntimeException('forest_cave_runtime_district_missing');
          }
          if ($existing !== NULL && $existing['status'] === 'ready'
            && ($existing['runtime_district_id'] ?? NULL) !== $runtime_id) {
            throw new \RuntimeException('forest_cave_stair_companion_conflict');
          }
          $runtime_ids[] = $runtime_id;
        }
        foreach ($component as $index => $part) {
          $this->provisioner->populate($part, $runtime_ids[$index]);
        }
        for ($i = 0; $i + 1 < count($component); $i++) {
          $this->provisioner->linkStairs($request['campaign_id'], $runtime_ids[$i], $runtime_ids[$i + 1]);
        }
        foreach ($component as $index => $part) {
          $this->updateJobStatus($part, [
            'status' => 'ready', 'runtime_district_id' => $runtime_ids[$index],
            'last_error' => NULL, 'updated' => time(),
          ]);
        }
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        $this->updateJobStatus($request, [
          'status' => 'failed',
          'runtime_district_id' => NULL,
          'last_error' => $this->failureDiagnostic($exception),
          'updated' => time(),
        ]);
        throw $exception;
      }
      unset($transaction);
    }
    finally {
      $this->lock->release($vertical_lock);
      $this->lock->release($name);
    }
  }

  /**
   * Return the finite connected component of selected vertical pairs.
   */
  private function verticalComponent(array $request): array {
    $campaign_id = (string) $request['campaign_id'];
    $world_id = $request['world_id'];
    $district_h3 = $request['district_h3'];
    $selected = static fn(int $upper_level): bool => ForestCaveDistrictPlanner::proposesDownward(
      $campaign_id, $world_id, $district_h3, $upper_level
    );
    $requested_level = $request['level_id'];
    $upper = $requested_level;
    while ($upper < PHP_INT_MAX && $selected($upper + 1)) {
      $upper++;
      if ($upper - $requested_level >= 32) {
        throw new \RuntimeException('forest_cave_stair_component_limit');
      }
    }
    $component = [];
    for ($level = $upper; ; $level--) {
      $part = $request;
      $part['level_id'] = $level;
      $component[] = $part;
      if ($level === PHP_INT_MIN || !$selected($level)) {
        break;
      }
      if (count($component) >= 32) {
        throw new \RuntimeException('forest_cave_stair_component_limit');
      }
    }
    return $component;
  }

  /**
   * Read explicit readiness for a campaign/world/level/district tuple.
   */
  public function status(int $campaign_id, string $world_id, int $level_id, string $district_h3): ?array {
    return $this->load($campaign_id, $world_id, $level_id, $district_h3);
  }

  /**
   * Explicitly retry only a failed job using its immutable saved request.
   */
  public function retryFailed(int $campaign_id, string $world_id, int $level_id, string $district_h3): bool {
    $row = $this->load($campaign_id, $world_id, $level_id, $district_h3);
    if ($row === NULL) {
      throw new \RuntimeException('forest_cave_retry_job_missing');
    }
    $request = $this->requestFromRow($row);
    $this->validateRequest($request);
    $name = $this->lockName($request);
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('forest_cave_district_busy');
    }
    try {
      $current = $this->loadRequest($request);
      if ($current === NULL || $current['status'] !== 'failed') {
        throw new \RuntimeException('forest_cave_retry_requires_failed_status');
      }
      $transaction = $this->database->startTransaction();
      try {
        $this->updateJobStatus($request, [
          'status' => 'pending', 'runtime_district_id' => NULL, 'last_error' => NULL, 'updated' => time(),
        ]);
        if (!$this->queues->get(self::QUEUE_ID)->createItem(['kind' => self::ITEM_KIND, 'request' => $request])) {
          throw new \RuntimeException('forest_cave_queue_insert_failed');
        }
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
      return TRUE;
    }
    finally {
      $this->lock->release($name);
    }
  }

  private function failureDiagnostic(\Throwable $exception): string {
    if (!$exception instanceof DungeonEditorFindingsInterface) {
      return mb_strcut($exception->getMessage(), 0, 1000, 'UTF-8');
    }
    $findings = [];
    foreach (array_slice($exception->getFindings(), 0, 5) as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $safe = [];
      foreach (['code' => 80, 'pointer' => 96, 'message' => 320, 'severity' => 16] as $field => $limit) {
        if (is_string($finding[$field] ?? NULL)) {
          $safe[$field] = mb_strcut($finding[$field], 0, $limit, 'UTF-8');
        }
      }
      $findings[] = $safe;
    }
    $diagnostic = ['code' => mb_strcut($exception->getMessage(), 0, 128, 'UTF-8'), 'findings' => $findings];
    do {
      $json = json_encode($diagnostic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      if (strlen($json) <= 1000) {
        return $json;
      }
      if (count($diagnostic['findings']) > 1) {
        array_pop($diagnostic['findings']);
      }
      elseif (isset($diagnostic['findings'][0]['message'])) {
        $diagnostic['findings'][0]['message'] = mb_strcut($diagnostic['findings'][0]['message'], 0, (int) (strlen($diagnostic['findings'][0]['message']) / 2), 'UTF-8');
        if ($diagnostic['findings'][0]['message'] === '') {
          unset($diagnostic['findings'][0]['message']);
        }
      }
      else {
        array_pop($diagnostic['findings']);
      }
    } while (TRUE);
  }

  /**
   * Recover pending jobs stranded between ledger insertion and queue insertion.
   */
  public function requeueStalePending(): int {
    $cutoff = time() - 900;
    $rows = $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('status', 'pending')->condition('updated', $cutoff, '<=')
      ->orderBy('updated')->range(0, 100)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $queued = 0;
    foreach ($rows as $row) {
      $request = $this->requestFromRow($row);
      $this->validateRequest($request);
      $name = $this->lockName($request);
      if (!$this->lock->acquire($name, 900.0)) {
        continue;
      }
      try {
        $current = $this->loadRequest($request);
        if ($current === NULL || $current['status'] !== 'pending' || (int) $current['updated'] > $cutoff) {
          continue;
        }
        try {
          if (!$this->queues->get(self::QUEUE_ID)
            ->createItem(['kind' => self::ITEM_KIND, 'request' => $request])) {
            throw new \RuntimeException('forest_cave_queue_insert_failed');
          }
          $this->updateJobStatus($request, ['updated' => time()]);
          $queued++;
        }
        catch (\Throwable $exception) {
          $this->updateJobStatus($request, [
            'status' => 'failed', 'last_error' => substr($exception->getMessage(), 0, 1000), 'updated' => time(),
          ]);
          throw $exception;
        }
      }
      finally {
        $this->lock->release($name);
      }
    }
    return $queued;
  }

  private function enqueue(array $request): bool {
    $this->validateRequest($request);
    $name = $this->lockName($request);
    if (!$this->lock->acquire($name, 900.0)) {
      throw new \RuntimeException('forest_cave_district_busy');
    }
    try {
      $row = $this->loadRequest($request);
      if ($row !== NULL) {
        if ($this->requestFromRow($row) !== $request) {
          throw new \RuntimeException('forest_cave_district_policy_conflict');
        }
        return FALSE;
      }
      $this->database->insert(self::TABLE)->fields($request + [
        'job_key' => $this->jobKey($request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3']),
        'status' => 'pending',
        'runtime_district_id' => NULL,
        'last_error' => NULL,
        'updated' => time(),
      ])->execute();
      try {
        $queued = $this->queues->get(self::QUEUE_ID)
          ->createItem(['kind' => self::ITEM_KIND, 'request' => $request]);
        if (!$queued) {
          throw new \RuntimeException('forest_cave_queue_insert_failed');
        }
      }
      catch (\Throwable $exception) {
        $this->updateJobStatus($request, [
          'status' => 'failed',
          'last_error' => substr($exception->getMessage(), 0, 1000),
          'updated' => time(),
        ]);
        throw $exception;
      }
      return TRUE;
    }
    finally {
      $this->lock->release($name);
    }
  }

  private function validateRequest(array $request): void {
    if (array_keys($request) !== ['campaign_id', 'world_id', 'level_id', 'district_h3', 'seed', 'party_level', 'population_rule']
      || !is_int($request['campaign_id']) || $request['campaign_id'] <= 0
      || !is_string($request['world_id']) || $request['world_id'] === '' || trim($request['world_id']) !== $request['world_id'] || strlen($request['world_id']) > 128
      || !is_int($request['level_id'])
      || !is_string($request['district_h3']) || !preg_match('/^[0-9a-f]{15}$/D', $request['district_h3'])
      || H3SpatialHelper::h3CellResolution($request['district_h3']) !== 10
      || !is_string($request['seed']) || $request['seed'] === '' || trim($request['seed']) !== $request['seed'] || strlen($request['seed']) > 256
      || !is_int($request['party_level']) || $request['party_level'] < 1 || $request['party_level'] > 30
      || $request['population_rule'] !== self::POPULATION_RULE) {
      throw new \InvalidArgumentException('forest_cave_district_request_invalid');
    }
  }

  private function requestFromRow(array $row): array {
    return [
      'campaign_id' => (int) $row['campaign_id'],
      'world_id' => (string) $row['world_id'],
      'level_id' => (int) $row['level_id'],
      'district_h3' => (string) $row['district_h3'],
      'seed' => (string) $row['seed'],
      'party_level' => (int) $row['party_level'],
      'population_rule' => (string) $row['population_rule'],
    ];
  }

  private function lockName(array $request): string {
    return 'forest_cave.' . $this->jobKey($request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3']);
  }

  private function jobKey(int $campaign_id, string $world_id, int $level_id, string $district_h3): string {
    return hash('sha256', json_encode([$campaign_id, $world_id, $level_id, $district_h3], JSON_THROW_ON_ERROR));
  }

  private function loadRequest(array $request): ?array {
    return $this->load($request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3']);
  }

  private function load(int $campaign_id, string $world_id, int $level_id, string $district_h3): ?array {
    $row = $this->database->select(self::TABLE, 'j')->fields('j')
      ->condition('job_key', $this->jobKey($campaign_id, $world_id, $level_id, $district_h3))
      ->execute()->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  private function updateJobStatus(array $request, array $fields): void {
    $this->database->update(self::TABLE)->fields($fields)
      ->condition('job_key', $this->jobKey($request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3']))->execute();
  }

}
