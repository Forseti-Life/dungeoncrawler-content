<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Dispatches DG-036 district jobs to the existing DG-026b copy executor.
 *
 * The dispatcher selects the executor implied by the job source kind, claims
 * and completes the job only through DistrictJobLedger, and never mutates
 * storage directly. Campaign-private jobs are dispatched with a provisioner
 * request derived from the stored job identity and caller-supplied profile
 * inputs.
 */
final class DistrictJobExecutorDispatcher {

  public const SCHEMA_VERSION = 'district-job-executor-dispatch-v1';

  private const SOURCE_KIND_EXECUTORS = [
    DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY => DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL,
    DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE => DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED,
    DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED => DistrictSourceScopeRouter::EXECUTOR_PROMOTED,
  ];

  private const SOURCE_KIND_ALIASES = [
    'authored-copy' => DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY,
    'campaign-private' => DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE,
    'shared-generated' => DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED,
  ];

  private const MAX_ERROR_BYTES = 1000;
  private const MAX_RECEIPT_REF_BYTES = 100;

  public function __construct(
    private readonly DistrictJobLedger $ledger,
    private readonly DistrictSourceScopeRouter $router,
    private readonly DistrictCopyExecutorAdapter $executor,
  ) {}

  /**
   * Claims and dispatches one district job through its selected executor.
   *
   * @param array<string, mixed> $request
   *   Canonical DG-036 job request used to claim and update ledger state.
   * @param array<string, mixed> $document
   *   Source receipt/package document. Campaign-private jobs may omit it to
   *   use a receipt synthesized from the stored job identity.
   * @param array<string, mixed> $context
   *   Copy context (package, timestamp, generated_surface). Campaign-private
   *   jobs additionally accept party_level and population_rule, or a partial
   *   request whose identity fields must match the stored job.
   *
   * @return array<string, mixed>
   *   Dispatch result including selected executor, path, terminal ledger
   *   status, receipt reference, delegated result, and bounded error.
   */
  public function dispatch(array $request, array $document = [], array $context = []): array {
    $source_kind = $this->normalizeSourceKind($request['source_kind'] ?? NULL);
    $expected_executor = self::SOURCE_KIND_EXECUTORS[$source_kind];

    if (($context['already_running'] ?? FALSE) !== TRUE) {
      $this->ledger->markRunning($request);
    }
    $job = $this->storedJob($request);
    $executor_result = NULL;

    try {
      $document = $this->resolveDocument($job, $document, $context);
      $execution_context = $this->resolveContext($job, $context);
      $route = $this->router->route(
        $document,
        DistrictSourceScopeRouter::ACTION_COPY,
        (int) $job['campaign_id'],
      );

      if (!$route['valid']) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          NULL,
          $this->failureMessage($route, 'district_job_route_invalid'),
        );
      }
      if (!$route['allowed']) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          NULL,
          $this->failureMessage($route, 'district_job_route_denied'),
        );
      }
      if (($route['executor'] ?? NULL) !== $expected_executor) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          NULL,
          'district_job_executor_mismatch',
        );
      }

      $atomic_receipt = FALSE;
      $uses_copy_service = in_array($route['executor'] ?? NULL, [
        DistrictSourceScopeRouter::EXECUTOR_PROMOTED,
        DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL,
      ], TRUE);
      if ($uses_copy_service) {
        $execution_context['transaction_runner'] = $this->copyTransactionRunner($request, $context);
        $atomic_receipt = TRUE;
      }
      $executor_result = $this->executor->executeRoute($route, $document, $execution_context);
      if (!$executor_result['valid']) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          $executor_result,
          $this->failureMessage($executor_result, 'district_job_executor_invalid'),
        );
      }
      if (!$executor_result['allowed']) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          $executor_result,
          $this->failureMessage($executor_result, 'district_job_executor_denied'),
        );
      }
      if (($executor_result['dispatched'] ?? FALSE) !== TRUE) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          $executor_result,
          'district_job_executor_not_dispatched',
        );
      }

      $receipt_ref = $this->receiptRef($executor_result);
      if ($receipt_ref === NULL) {
        return $this->fail(
          $request,
          $job,
          $expected_executor,
          $executor_result,
          'district_job_receipt_missing',
        );
      }

      if (!$uses_copy_service || !$atomic_receipt) {
        if (($context['defer_ready'] ?? FALSE) === TRUE) {
          $this->ledger->markCopied($request, $receipt_ref);
        }
        else {
          $this->ledger->markReady($request, $receipt_ref);
        }
      }
      return $this->buildResult(
        $job,
        $expected_executor,
        $executor_result,
        DistrictJobLedger::STATUS_READY,
        $receipt_ref,
        NULL,
      );
    }
    catch (\Throwable $exception) {
      if (DistrictJobBusyException::isBusy($exception)) {
        try {
          $this->ledger->releaseClaim($request);
        }
        catch (\Throwable) {
          // Leave recovery to the stale-job sweeper if the release is busy.
        }
        throw $exception;
      }
      if (($context['throw_on_failure'] ?? FALSE) === TRUE) {
        throw $exception;
      }
      return $this->fail(
        $request,
        $job,
        $expected_executor,
        $executor_result,
        $this->exceptionMessage($exception),
      );
    }
  }

  /**
   * Builds the transaction runner that settles the ledger receipt atomically.
   *
   * The copy executor invokes the runner inside PublishedDistrictCopyService's
   * transaction. The runner runs the copy and commits the RUNNING/receipt (or
   * READY) ledger transition inside that same transaction. A failed copy
   * rolls back and records no receipt, allowing dispatch to settle FAILED.
   *
   * @param array<string, mixed> $request
   *   Canonical job request.
   * @param array<string, mixed> $context
   *   Dispatch context; defer_ready leaves the job RUNNING with a receipt.
   *
   * @return callable(callable():array):array
   *   Transaction runner.
   */
  private function copyTransactionRunner(array $request, array $context): callable {
    return function (callable $copy) use ($request, $context): array {
      $result = $copy();
      $receipt_ref = $this->receiptRef(['result' => $result]);
      if ($receipt_ref === NULL) {
        throw new \RuntimeException('district_job_receipt_missing');
      }
      try {
        if (($context['defer_ready'] ?? FALSE) === TRUE) {
          $this->ledger->markCopied($request, $receipt_ref);
        }
        else {
          $this->ledger->markReady($request, $receipt_ref);
        }
      }
      catch (\Throwable $exception) {
        if (DistrictJobBusyException::isBusy($exception)) {
          throw $exception instanceof DistrictJobBusyException
            ? $exception
            : DistrictJobBusyException::fromToken();
        }
        throw $exception;
      }
      return $result;
    };
  }

  /**
   * Returns the executor selected for a DG-036 source kind.
   */
  public function executorForSourceKind(string $source_kind): string {
    return self::SOURCE_KIND_EXECUTORS[$this->normalizeSourceKind($source_kind)];
  }

  /**
   * Normalizes a source kind or ledger alias to its canonical value.
   */
  private function normalizeSourceKind(mixed $source_kind): string {
    if (!is_string($source_kind)) {
      throw new \InvalidArgumentException('district_job_source_kind_invalid');
    }
    $normalized = strtolower(trim($source_kind));
    $normalized = self::SOURCE_KIND_ALIASES[$normalized] ?? $normalized;
    if (!isset(self::SOURCE_KIND_EXECUTORS[$normalized])) {
      throw new \InvalidArgumentException('district_job_source_kind_invalid');
    }
    return $normalized;
  }

  /**
   * Loads the canonical stored job row after the ledger claims it.
   *
   * @return array<string, mixed>
   *   Canonical ledger job state.
   */
  private function storedJob(array $request): array {
    $job = $this->ledger->status(
      (int) $request['campaign_id'],
      (string) $request['world_id'],
      (int) $request['level_id'],
      strtolower(trim((string) $request['h3_r10'])),
    );
    if ($job === NULL) {
      throw new \RuntimeException('district_job_missing');
    }
    return $job;
  }

  /**
   * Resolves the source document used for routing and execution.
   */
  private function resolveDocument(array $job, array $document, array $context): array {
    if ($document !== []) {
      return $document;
    }
    if ($job['source_kind'] === DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE) {
      $scope = DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE;
      return [
        'schema_version' => DistrictGenerationCoordinator::RECEIPT_SCHEMA_VERSION,
        'metadata' => [
          'provenance' => ['source_scope' => $scope],
          'tags' => ['scope:' . $scope],
        ],
        'campaign_id' => (string) $job['campaign_id'],
      ];
    }
    $package = $context['package'] ?? NULL;
    return is_array($package) ? $package : [];
  }

  /**
   * Builds the executor context, including the provisioner request for private jobs.
   */
  private function resolveContext(array $job, array $context): array {
    if ($job['source_kind'] !== DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE) {
      $context['verified_request'] = $this->verifiedRequest($job, $context);
      return $context;
    }

    $provided = $context['request'] ?? [];
    if (!is_array($provided) || ($provided !== [] && array_is_list($provided))) {
      throw new \InvalidArgumentException('district_job_private_request_invalid');
    }
    $identity = [
      'campaign_id' => (int) $job['campaign_id'],
      'world_id' => (string) $job['world_id'],
      'level_id' => (int) $job['level_id'],
      'district_h3' => (string) $job['h3_r10'],
    ];
    foreach ($identity as $key => $value) {
      if (array_key_exists($key, $provided) && $provided[$key] !== $value) {
        throw new \InvalidArgumentException('district_job_private_request_mismatch');
      }
    }

    $policy = [];
    $decoded = json_decode((string) ($job['request_json'] ?? ''), TRUE);
    if (is_array($decoded) && is_array($decoded['private_policy'] ?? NULL)) {
      $policy = $decoded['private_policy'];
    }
    $party_level = $provided['party_level'] ?? $context['party_level'] ?? ($policy['party_level'] ?? NULL);
    if (!is_int($party_level) || $party_level < 1 || $party_level > 30) {
      throw new \InvalidArgumentException('district_job_party_level_invalid');
    }
    $population_rule = $provided['population_rule']
      ?? $context['population_rule']
      ?? ($policy['population_rule'] ?? ForestCaveDistrictQueue::POPULATION_RULE);
    if ($population_rule !== ForestCaveDistrictQueue::POPULATION_RULE) {
      throw new \InvalidArgumentException('district_job_population_rule_invalid');
    }
    $vertical_rule = $provided['vertical_rule']
      ?? $context['vertical_rule']
      ?? ($policy['vertical_rule'] ?? ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER);
    if (!in_array($vertical_rule, [
      ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER,
      ForestCaveDistrictQueue::VERTICAL_RULE_PAIRED_BELOW,
    ], TRUE)) {
      throw new \InvalidArgumentException('district_job_vertical_rule_invalid');
    }
    $seed = array_key_exists('seed', $provided)
      ? $provided['seed']
      : (string) ($policy['seed_text'] ?? $job['seed']);
    if (!is_string($seed) || $seed === '' || trim($seed) !== $seed || strlen($seed) > 256) {
      throw new \InvalidArgumentException('district_job_private_request_invalid');
    }

    $context['request'] = [
      'campaign_id' => $identity['campaign_id'],
      'world_id' => $identity['world_id'],
      'level_id' => $identity['level_id'],
      'district_h3' => $identity['district_h3'],
      'seed' => $seed,
      'party_level' => $party_level,
      'population_rule' => $population_rule,
      'vertical_rule' => $vertical_rule,
    ];
    $context['verified_request'] = $this->verifiedRequest($job, $context);
    return $context;
  }

  /**
   * Returns the canonical ledger request the executor actually executes.
   *
   * A caller-supplied request must carry the stored job identity and, when a
   * source version is pinned in the ledger, that same one-time pin.
   */
  private function verifiedRequest(array $job, array $context): array {
    $stored = json_decode((string) ($job['request_json'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($stored)) {
      throw new \UnexpectedValueException('district_job_request_invalid');
    }
    $provided = $context['request'] ?? [];
    if ($provided !== [] && (!is_array($provided) || array_is_list($provided))) {
      throw new \InvalidArgumentException('district_job_request_invalid');
    }
    foreach (['campaign_id', 'world_id', 'level_id', 'h3_r10', 'profile_id', 'source_kind'] as $key) {
      if (array_key_exists($key, $provided) && $provided[$key] !== ($stored[$key] ?? NULL)) {
        throw new \InvalidArgumentException('district_job_request_mismatch');
      }
    }
    if (array_key_exists('source_version_id', $provided)
      && ($provided['source_version_id'] ?? NULL) !== ($stored['source_version_id'] ?? NULL)) {
      throw new \InvalidArgumentException('district_job_source_version_conflict');
    }
    return $stored;
  }

  /**
   * Extracts a bounded receipt reference from the delegated executor result.
   */
  private function receiptRef(array $executor_result): ?string {
    $result = $executor_result['result'] ?? NULL;
    if (!is_array($result)) {
      return NULL;
    }
    $runtime_id = $result['runtime_dungeon_id'] ?? NULL;
    if (!is_string($runtime_id)) {
      return NULL;
    }
    $runtime_id = trim($runtime_id);
    if ($runtime_id === '' || strlen($runtime_id) > self::MAX_RECEIPT_REF_BYTES) {
      return NULL;
    }
    return $runtime_id;
  }

  /**
   * Records a bounded execution failure through the ledger.
   */
  private function fail(
    array $request,
    array $job,
    string $expected_executor,
    ?array $executor_result,
    string $error,
  ): array {
    $error = $this->boundedError($error);
    $this->ledger->markFailed($request, $error);
    return $this->buildResult(
      $job,
      $expected_executor,
      $executor_result,
      DistrictJobLedger::STATUS_FAILED,
      NULL,
      $error,
    );
  }

  /**
   * Builds the dispatcher result document.
   */
  private function buildResult(
    array $job,
    string $expected_executor,
    ?array $executor_result,
    string $status,
    ?string $receipt_ref,
    ?string $error,
  ): array {
    $executor = is_string($executor_result['executor'] ?? NULL) ? $executor_result['executor'] : NULL;
    $path = is_string($executor_result['path'] ?? NULL) ? $executor_result['path'] : NULL;
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'source_kind' => (string) $job['source_kind'],
      'expected_executor' => $expected_executor,
      'executor' => $executor,
      'path' => $path,
      'dispatched' => (bool) ($executor_result['dispatched'] ?? FALSE),
      'status' => $status,
      'receipt_ref' => $receipt_ref,
      'error' => $error,
      'result' => $status === DistrictJobLedger::STATUS_READY
        ? ($executor_result['result'] ?? NULL)
        : NULL,
      'executor_result' => $executor_result,
      'job' => [
        'campaign_id' => (int) $job['campaign_id'],
        'world_id' => (string) $job['world_id'],
        'level_id' => (int) $job['level_id'],
        'h3_r10' => (string) $job['h3_r10'],
        'seed' => (int) $job['seed'],
      ],
    ];
  }

  /**
   * Picks the first concrete error or reason from a failed route/result.
   */
  private function failureMessage(array $document, string $fallback): string {
    foreach ((array) ($document['errors'] ?? []) as $error) {
      if (is_string($error) && trim($error) !== '') {
        return trim($error);
      }
    }
    $reason = $document['reason'] ?? NULL;
    if (is_string($reason) && trim($reason) !== '') {
      return trim($reason);
    }
    return $fallback;
  }

  /**
   * Formats an executor exception as a non-empty diagnostic.
   */
  private function exceptionMessage(\Throwable $exception): string {
    $message = trim($exception->getMessage());
    return $message !== '' ? $message : $exception::class;
  }

  /**
   * Bounds an error diagnostic to the ledger's error budget.
   */
  private function boundedError(string $error): string {
    $error = trim($error);
    if ($error === '') {
      $error = 'district_job_executor_failed';
    }
    return mb_strcut($error, 0, self::MAX_ERROR_BYTES, 'UTF-8');
  }

}
