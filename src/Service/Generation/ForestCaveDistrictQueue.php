<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobExecutorDispatcher;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Bounded, explicitly configured generated district scheduling.
 *
 * This service is an integration component, not a campaign entrypoint. The
 * predictive prefetch planner schedules neighboring work; workers only call
 * process().
 */
final class ForestCaveDistrictQueue {

  public const ITEM_KIND = 'forest_cave_district_v1';
  public const QUEUE_ID = 'dungeoncrawler_content.forest_cave_district';
  public const POPULATION_RULE = 'party_level_1_5_seeded_0_75_to_5';
  public const VERTICAL_RULE_PLANNER = 'planner';
  public const VERTICAL_RULE_PAIRED_BELOW = 'paired_below';
  public const PROFILE_ID = 'forest_cave_private';

  private readonly DistrictJobLedger $ledger;
  private readonly DistrictJobExecutorDispatcher $dispatcher;

  public function __construct(
    private readonly Connection $database,
    private readonly QueueFactory $queues,
    private readonly LockBackendInterface $lock,
    private readonly ForestCaveDistrictProvisionerInterface $provisioner,
    ?DistrictJobLedger $ledger = NULL,
    ?DistrictJobExecutorDispatcher $dispatcher = NULL,
    private readonly ?DistrictQueueSubmission $queueSubmission = NULL,
  ) {
    $this->ledger = $ledger ?? new DistrictJobLedger($database, $lock);
    $this->dispatcher = $dispatcher ?? new DistrictJobExecutorDispatcher(
      $this->ledger,
      $router = new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy()),
      new DistrictCopyExecutorAdapter($router, NULL, $provisioner),
    );
  }

  /**
   * Schedule the first district with an explicit, immutable population policy.
   */
  public function enqueueInitial(
    int $campaign_id,
    string $world_id,
    string $district_h3,
    string $seed,
    int $party_level,
    string $population_rule,
    string $vertical_rule = self::VERTICAL_RULE_PLANNER,
  ): bool {
    return $this->enqueue($this->initialRequest(
      $campaign_id,
      $world_id,
      $district_h3,
      $seed,
      $party_level,
      $population_rule,
      $vertical_rule,
    ));
  }

  /**
   * Enqueue one queue item for a newly-created prefetch ledger row.
   */
  public function enqueuePlanned(array $job): bool {
    $request = $this->requestFromPlannedJob($job);
    $this->validateRequest($request);
    $ledger_request = $this->ledgerRequest($request);
    $existing = $this->ledger->status(
      $request['campaign_id'],
      $request['world_id'],
      $request['level_id'],
      $request['district_h3'],
    );
    if ($existing === NULL || $this->requestFromLedgerRow($existing) !== $request) {
      throw new \RuntimeException('forest_cave_district_plan_conflict');
    }
    try {
      $this->submit(['kind' => self::ITEM_KIND, 'request' => $request]);
    }
    catch (\Throwable $exception) {
      $this->ledger->markFailed($ledger_request, substr($exception->getMessage(), 0, 1000));
      throw $exception;
    }
    return TRUE;
  }

  /**
   * Provision the launch district synchronously, including actor population.
   */
  public function provisionInitial(
    int $campaign_id,
    string $world_id,
    string $district_h3,
    string $seed,
    int $party_level,
    string $population_rule,
    string $vertical_rule = self::VERTICAL_RULE_PLANNER,
  ): array {
    $request = $this->initialRequest(
      $campaign_id,
      $world_id,
      $district_h3,
      $seed,
      $party_level,
      $population_rule,
      $vertical_rule,
    );
    $this->ensurePending($request);
    $this->process(['kind' => self::ITEM_KIND, 'request' => $request]);
    $status = $this->loadRequest($request);
    if ($status === NULL || $status['status'] !== 'ready' || empty($status['runtime_district_id'])) {
      throw new \RuntimeException('forest_cave_initial_district_not_ready');
    }
    return $status;
  }

  private function initialRequest(
    int $campaign_id,
    string $world_id,
    string $district_h3,
    string $seed,
    int $party_level,
    string $population_rule,
    string $vertical_rule,
  ): array {
    $request = [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => 0,
      'district_h3' => $district_h3,
      'seed' => $seed,
      'party_level' => $party_level,
      'population_rule' => $population_rule,
      'vertical_rule' => $vertical_rule,
    ];
    $this->validateRequest($request);
    return $request;
  }

  /**
   * Process one item without recursively expanding the generated district.
   *
   * The district job ledger owns job state; this queue only sequences the
   * vertical component and provisions each part through the shared copy
   * executor. A job becomes ready only after provisioning, population, and
   * stair linking all verify inside the component transaction.
   */
  public function process(array $item): void {
    if (($item['kind'] ?? NULL) !== self::ITEM_KIND || !is_array($item['request'] ?? NULL)) {
      throw new \InvalidArgumentException('forest_cave_queue_item_invalid');
    }
    $request = $this->normalizeRequest($item['request']);
    $this->validateRequest($request);
    $vertical_lock = 'forest_cave.vertical.' . hash('sha256', json_encode([
      $request['campaign_id'], $request['world_id'], $request['district_h3'],
    ], JSON_THROW_ON_ERROR));
    if (!$this->lock->acquire($vertical_lock, 900.0)) {
      throw DistrictJobBusyException::fromToken(DistrictJobBusyException::QUEUE_TOKEN);
    }
    $layer_locks = [];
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
      if (in_array($row['status'], ['ready', 'failed', 'running'], TRUE)) {
        return;
      }
      if ($row['status'] !== 'pending') {
        throw new \RuntimeException('forest_cave_queue_status_invalid');
      }
      $component = $this->verticalComponent($request);
      $layer_locks = $this->acquireLayerLocks($component);
      $created = [];
      foreach ($component as $part) {
        if ($this->claimPart($part)) {
          $created[$part['level_id']] = $part;
        }
      }
      try {
        $packages = [];
        foreach ($component as $part) {
          $packages[$part['level_id']] = $this->provisioner->ensureCanonical($part);
        }
      }
      catch (\Throwable $exception) {
        if (DistrictJobBusyException::isBusy($exception)) {
          $this->releaseBusyComponent($component, $created);
          throw $exception instanceof DistrictJobBusyException
            ? $exception
            : DistrictJobBusyException::fromToken(DistrictJobBusyException::QUEUE_TOKEN);
        }
        foreach ($created as $part) {
          $this->discardCreatedPart($part, $request);
        }
        foreach ($component as $part) {
          $this->failPart($part, $exception);
        }
        throw $exception;
      }
      $transaction = $this->database->startTransaction();
      try {
        $runtime_ids = [];
        foreach ($component as $part) {
          $ledger_request = $this->ledgerRequest($part);
          $dispatch = $this->dispatcher->dispatch($ledger_request, [], [
            'defer_ready' => TRUE,
            'already_running' => TRUE,
            'throw_on_failure' => TRUE,
          ]);
          if (($dispatch['status'] ?? NULL) !== DistrictJobLedger::STATUS_READY) {
            $error = trim((string) ($dispatch['error'] ?? ''));
            throw new \RuntimeException($error !== '' ? $error : 'district_job_failed');
          }
          $runtime_id = trim((string) ($dispatch['receipt_ref'] ?? ''));
          if ($runtime_id === '') {
            throw new \RuntimeException('forest_cave_runtime_district_missing');
          }
          $runtime_ids[] = $runtime_id;
          $this->provisioner->ensureCampaignSourceManifest(
            $part,
            $packages[$part['level_id']],
          );
        }
        foreach ($component as $index => $part) {
          $this->provisioner->populate($part, $runtime_ids[$index]);
        }
        for ($i = 0; $i + 1 < count($component); $i++) {
          $this->provisioner->linkStairs($request['campaign_id'], $runtime_ids[$i], $runtime_ids[$i + 1]);
        }
        foreach ($component as $index => $part) {
          $this->ledger->markReady($this->ledgerRequest($part), $runtime_ids[$index]);
        }
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        if (DistrictJobBusyException::isBusy($exception)) {
          $this->releaseBusyComponent($component, $created);
          throw $exception instanceof DistrictJobBusyException
            ? $exception
            : DistrictJobBusyException::fromToken();
        }
        foreach ($created as $part) {
          $this->discardCreatedPart($part, $request);
        }
        foreach ($component as $part) {
          $this->failPart($part, $exception);
        }
        throw $exception;
      }
      unset($transaction);
    }
    finally {
      foreach (array_reverse($layer_locks) as $layer_lock) {
        $this->lock->release($layer_lock);
      }
      $this->lock->release($vertical_lock);
    }
  }

  /**
   * Moves a pending ledger job to running, creating the companion if needed.
   *
   * @return bool
   *   TRUE when this call created the ledger row.
   */
  private function claimPart(array $part): bool {
    $ledger_request = $this->ledgerRequest($part);
    $status = $this->ledger->status($part['campaign_id'], $part['world_id'], $part['level_id'], $part['district_h3']);
    if ($status !== NULL) {
      $existing = $this->rowFromLedger($status);
      if ($existing === NULL || $this->requestFromRow($existing) !== $part) {
        throw new \RuntimeException('forest_cave_stair_companion_conflict');
      }
      if ($status['status'] === DistrictJobLedger::STATUS_READY) {
        return FALSE;
      }
      if ($status['status'] !== DistrictJobLedger::STATUS_PENDING) {
        throw new \RuntimeException('forest_cave_stair_companion_conflict');
      }
      try {
        $this->ledger->markRunning($ledger_request);
      }
      catch (DistrictJobBusyException $exception) {
        throw $exception;
      }
      catch (\RuntimeException $exception) {
        throw new \RuntimeException($exception->getMessage() === 'district_job_transition_invalid'
          ? 'forest_cave_stair_companion_conflict'
          : $exception->getMessage());
      }
      return FALSE;
    }
    try {
      $this->ledger->enqueue($ledger_request);
      $this->ledger->markRunning($ledger_request);
    }
    catch (DistrictJobBusyException $exception) {
      throw $exception;
    }
    catch (\InvalidArgumentException | \RuntimeException $exception) {
      throw new \RuntimeException($exception->getMessage() === 'district_job_request_conflict'
        ? 'forest_cave_stair_companion_conflict'
        : $exception->getMessage());
    }
    return TRUE;
  }

  /**
   * Restores the requested-only failure contract for newly claimed companions.
   *
   * A companion row created solely for this attempt is removed so a failed
   * vertical component leaves only the explicitly requested job recorded.
   */
  private function discardCreatedPart(array $part, array $requested): void {
    if ($part['level_id'] === $requested['level_id']) {
      return;
    }
    try {
      if ($this->ledger->deleteClaimed($this->ledgerRequest($part))) {
        return;
      }
    }
    catch (\Throwable) {
      // Fall through to explicit failure recording.
    }
    $this->failPart($part, new \RuntimeException('forest_cave_component_rolled_back'));
  }

  /**
   * Releases claimed rows after transient lock contention.
   *
   * Companion rows created solely for this attempt are removed; the requested
   * row and any surviving claims return to pending so the worker retries.
   */
  private function releaseBusyComponent(array $component, array $created): void {
    foreach ($component as $part) {
      $ledger_request = $this->ledgerRequest($part);
      if (isset($created[$part['level_id']])) {
        try {
          if ($this->ledger->deleteClaimed($ledger_request)) {
            continue;
          }
        }
        catch (\Throwable) {
          // Fall through to releasing the claim.
        }
      }
      try {
        $this->ledger->releaseClaim($ledger_request);
      }
      catch (\Throwable) {
        // Stale recovery revisits rows that could not be released.
      }
    }
  }

  /**
   * Records the failure diagnostic on a claimed part without masking the error.
   */
  private function failPart(array $part, \Throwable $exception): void {
    $ledger_request = $this->ledgerRequest($part);
    try {
      $status = $this->ledger->status($part['campaign_id'], $part['world_id'], $part['level_id'], $part['district_h3']);
      if ($status === NULL || $status['status'] !== DistrictJobLedger::STATUS_RUNNING) {
        return;
      }
      $this->ledger->markFailed($ledger_request, $this->failureDiagnostic($exception));
    }
    catch (\Throwable) {
      // The original failure is the diagnostic of record.
    }
  }

  /**
   * Return the finite connected component of selected vertical pairs.
   */
  private function verticalComponent(array $request): array {
    $campaign_id = (string) $request['campaign_id'];
    $world_id = $request['world_id'];
    $district_h3 = $request['district_h3'];
    $selected = $request['vertical_rule'] === self::VERTICAL_RULE_PAIRED_BELOW
      ? static fn(int $upper_level): bool => $upper_level === 0
      : static fn(int $upper_level): bool => ForestCaveDistrictPlanner::proposesDownward(
        $campaign_id,
        $world_id,
        $district_h3,
        $upper_level,
        DistrictProfileRegistry::profileForLevel($upper_level),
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
   * @param list<array<string,mixed>> $component
   *
   * @return list<string>
   */
  private function acquireLayerLocks(array $component): array {
    $levels = [];
    foreach ($component as $part) {
      $levels[(int) $part['level_id']] = TRUE;
    }
    ksort($levels, SORT_NUMERIC);
    $acquired = [];
    foreach (array_keys($levels) as $level_id) {
      $name = 'forest_cave.layer.' . hash('sha256', json_encode([
        $component[0]['campaign_id'],
        $component[0]['world_id'],
        $level_id,
        $component[0]['district_h3'],
      ], JSON_THROW_ON_ERROR));
      if (!$this->lock->acquire($name, 900.0)) {
        foreach (array_reverse($acquired) as $acquired_name) {
          $this->lock->release($acquired_name);
        }
        throw DistrictJobBusyException::fromToken(DistrictJobBusyException::QUEUE_TOKEN);
      }
      $acquired[] = $name;
    }
    return $acquired;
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
    $current = $this->ledger->status($campaign_id, $world_id, $level_id, $district_h3);
    if ($current === NULL || $current['status'] !== DistrictJobLedger::STATUS_FAILED) {
      throw new \RuntimeException('forest_cave_retry_requires_failed_status');
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->ledger->retryFailed($this->ledgerRequest($request));
      $this->submit(['kind' => self::ITEM_KIND, 'request' => $request]);
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return TRUE;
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
    $queued = 0;
    foreach ($this->ledger->staleJobs(DistrictJobLedger::STALE_AFTER_SECONDS, 100, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE) as $row) {
      $request = $this->requestFromLedgerRow($row);
      if ($request === NULL) {
        continue;
      }
      $name = $this->lockName($request);
      if (!$this->lock->acquire($name, 900.0)) {
        continue;
      }
      try {
        $current = $this->ledger->status($request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3']);
        if ($current === NULL || $current['status'] !== DistrictJobLedger::STATUS_PENDING
          || (int) $current['updated'] > time() - DistrictJobLedger::STALE_AFTER_SECONDS) {
          continue;
        }
        $transaction = $this->database->startTransaction();
        try {
          $this->submit(['kind' => self::ITEM_KIND, 'request' => $request]);
          $this->ledger->requeuedStalePending($this->ledgerRequest($request));
          unset($transaction);
          $queued++;
        }
        catch (\Throwable $exception) {
          $transaction->rollBack();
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
    return $this->insertRequest($request, TRUE);
  }

  /**
   * Creates the ledger row for work that is being processed by its caller.
   */
  private function ensurePending(array $request): void {
    $this->insertRequest($request, FALSE);
  }

  private function insertRequest(array $request, bool $dispatch): bool {
    $request = $this->normalizeRequest($request);
    $this->validateRequest($request);
    $ledger_request = $this->ledgerRequest($request);
    $existing = $this->ledger->status($request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3']);
    if ($existing !== NULL) {
      if ($this->rowFromLedger($existing) === NULL || $this->requestFromLedgerRow($existing) !== $request) {
        throw new \RuntimeException('forest_cave_district_policy_conflict');
      }
      return FALSE;
    }
    $transaction = $this->database->startTransaction();
    try {
      try {
        $this->ledger->enqueue($ledger_request);
      }
      catch (DistrictJobBusyException $exception) {
        throw $exception;
      }
      catch (\RuntimeException $exception) {
        throw new \RuntimeException($exception->getMessage() === 'district_job_request_conflict'
          ? 'forest_cave_district_policy_conflict'
          : $exception->getMessage(), 0, $exception);
      }
      if ($dispatch) {
        $this->submit(['kind' => self::ITEM_KIND, 'request' => $request]);
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return TRUE;
  }

  private function submit(array $item): void {
    if ($this->queueSubmission !== NULL) {
      $this->queueSubmission->enqueue($item);
      return;
    }
    if (!$this->queues->get(self::QUEUE_ID)->createItem($item)) {
      throw new \RuntimeException('forest_cave_queue_insert_failed');
    }
  }

  private function validateRequest(array $request): void {
    if (array_keys($request) !== ['campaign_id', 'world_id', 'level_id', 'district_h3', 'seed', 'party_level', 'population_rule', 'vertical_rule']
      || !is_int($request['campaign_id']) || $request['campaign_id'] <= 0
      || !is_string($request['world_id']) || $request['world_id'] === '' || trim($request['world_id']) !== $request['world_id'] || strlen($request['world_id']) > 128
      || !is_int($request['level_id'])
      || !is_string($request['district_h3']) || !preg_match('/^[0-9a-f]{15}$/D', $request['district_h3'])
      || H3SpatialHelper::h3CellResolution($request['district_h3']) !== 10
      || !is_string($request['seed']) || $request['seed'] === '' || trim($request['seed']) !== $request['seed'] || strlen($request['seed']) > 256
      || !is_int($request['party_level']) || $request['party_level'] < 1 || $request['party_level'] > 30
      || $request['population_rule'] !== self::POPULATION_RULE
      || !in_array($request['vertical_rule'], [self::VERTICAL_RULE_PLANNER, self::VERTICAL_RULE_PAIRED_BELOW], TRUE)) {
      throw new \InvalidArgumentException('forest_cave_district_request_invalid');
    }
  }

  private function normalizeRequest(array $request): array {
    if (!array_key_exists('vertical_rule', $request)) {
      $request['vertical_rule'] = self::VERTICAL_RULE_PLANNER;
    }
    return $request;
  }

  /**
   * Builds the canonical ledger request for a queue request.
   */
  private function ledgerRequest(array $request): array {
    return [
      'campaign_id' => $request['campaign_id'],
      'world_id' => $request['world_id'],
      'level_id' => $request['level_id'],
      'profile_id' => self::PROFILE_ID,
      'source_kind' => DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE,
      'h3_r10' => $request['district_h3'],
      'private_policy' => [
        'seed_text' => $request['seed'],
        'party_level' => $request['party_level'],
        'population_rule' => $request['population_rule'],
        'vertical_rule' => $request['vertical_rule'],
      ],
    ];
  }

  /**
   * Maps a ledger row to the queue status shape.
   */
  private function rowFromLedger(array $row): ?array {
    $status = $this->statusFromLedger($row);
    if ($status === []) {
      return NULL;
    }
    return $this->requestFromLedgerRow($row) + $status;
  }

  /**
   * Returns only the request fields for a ledger row.
   */
  private function requestFromLedgerRow(array $row): array {
    $decoded = json_decode((string) ($row['request_json'] ?? ''), TRUE);
    $policy = is_array($decoded['private_policy'] ?? NULL) ? $decoded['private_policy'] : [];
    return [
      'campaign_id' => (int) ($row['campaign_id'] ?? 0),
      'world_id' => (string) ($row['world_id'] ?? ''),
      'level_id' => (int) ($row['level_id'] ?? 0),
      'district_h3' => (string) ($row['h3_r10'] ?? ''),
      'seed' => (string) ($policy['seed_text'] ?? ''),
      'party_level' => (int) ($policy['party_level'] ?? 0),
      'population_rule' => (string) ($policy['population_rule'] ?? ''),
      'vertical_rule' => (string) ($policy['vertical_rule'] ?? self::VERTICAL_RULE_PLANNER),
    ];
  }

  /**
   * Maps a ledger row to the queue status fields.
   */
  private function statusFromLedger(array $row): array {
    $status = match ($row['status'] ?? NULL) {
      DistrictJobLedger::STATUS_PENDING => 'pending',
      DistrictJobLedger::STATUS_RUNNING => 'running',
      DistrictJobLedger::STATUS_READY => 'ready',
      DistrictJobLedger::STATUS_FAILED => 'failed',
      default => NULL,
    };
    if ($status === NULL) {
      return [];
    }
    return [
      'status' => $status,
      'runtime_district_id' => $row['receipt_ref'] ?? NULL,
      'last_error' => $row['last_error'] ?? NULL,
      'job_key' => (string) $row['job_key'],
      'updated' => (int) $row['updated'],
    ];
  }

  private function requestFromRow(array $row): array {
    return array_intersect_key($row, array_flip([
      'campaign_id', 'world_id', 'level_id', 'district_h3', 'seed', 'party_level', 'population_rule', 'vertical_rule',
    ]));
  }

  private function requestFromPlannedJob(array $job): array {
    $policy = json_decode((string) ($job['request_json'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    $private_policy = is_array($policy['private_policy'] ?? NULL) ? $policy['private_policy'] : [];
    return [
      'campaign_id' => (int) ($job['campaign_id'] ?? 0),
      'world_id' => (string) ($job['world_id'] ?? ''),
      'level_id' => (int) ($job['level_id'] ?? 0),
      'district_h3' => (string) ($job['h3_r10'] ?? ''),
      'seed' => (string) ($private_policy['seed_text'] ?? ''),
      'party_level' => (int) ($private_policy['party_level'] ?? 0),
      'population_rule' => (string) ($private_policy['population_rule'] ?? ''),
      'vertical_rule' => (string) ($private_policy['vertical_rule'] ?? self::VERTICAL_RULE_PLANNER),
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
    $status = $this->ledger->status($campaign_id, $world_id, $level_id, $district_h3);
    return $status === NULL ? NULL : $this->rowFromLedger($status);
  }

}
