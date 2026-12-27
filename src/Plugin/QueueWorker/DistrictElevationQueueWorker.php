<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Resolves cached R14 elevation for one queued district job.
 *
 * @QueueWorker(
 *   id = "dungeoncrawler_content.district_elevation",
 *   title = @Translation("Dungeoncrawler district elevation jobs"),
 *   cron = {"time" = 30}
 * )
 */
final class DistrictElevationQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public const QUEUE_ID = 'dungeoncrawler_content.district_elevation';
  public const ITEM_KIND = 'district_elevation_job_v1';

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly QueueFactory $queues,
    private readonly ElevationJobLedger $ledger,
    private readonly DistrictElevationService $elevation,
    private readonly DistrictGenerationCoordinator $coordinator,
    private readonly DistrictGenerationReceiptRepository $receipts,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): self {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('queue'),
      $container->get('dungeoncrawler_content.elevation_job_ledger'),
      $container->get('dungeoncrawler_content.district_elevation'),
      $container->get('dungeoncrawler_content.district_generation_coordinator'),
      $container->get('dungeoncrawler_content.district_generation_receipts'),
    );
  }

  /**
   * Enqueue one elevation job after recording it in the job ledger.
   *
   * Returns FALSE when the identical job is already recorded. A queue insert
   * failure marks the newly recorded job failed before rethrowing.
   */
  public function enqueue(array $request): bool {
    $request = $this->normalizeRequest($request);
    $inserted = $this->ledger->enqueue($request);
    if (!$inserted) {
      return FALSE;
    }

    try {
      $created = $this->queues->get(self::QUEUE_ID)->createItem([
        'kind' => self::ITEM_KIND,
        'request' => $request,
      ]);
      if (!$created) {
        throw new \RuntimeException('elevation_job_queue_insert_failed');
      }
    }
    catch (\Throwable $exception) {
      try {
        $this->ledger->markFailed($request, $this->failureDiagnostic($exception));
      }
      catch (\Throwable) {
        // Preserve the original queue insertion failure.
      }
      throw $exception;
    }

    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data)
      || ($data['kind'] ?? NULL) !== self::ITEM_KIND
      || !is_array($data['request'] ?? NULL)) {
      throw new \InvalidArgumentException('elevation_queue_item_invalid');
    }
    $this->process($this->normalizeRequest($data['request']));
  }

  /**
   * Claim and resolve one district elevation job.
   */
  public function process(array $request): void {
    $request = $this->normalizeRequest($request);
    try {
      $this->ledger->markRunning($request);
    }
    catch (\RuntimeException $exception) {
      $code = $exception->getMessage();
      if ($code === 'elevation_job_missing' || $code === 'elevation_job_transition_invalid') {
        if ($code === 'elevation_job_transition_invalid') {
          $this->syncTerminalReceipt($request);
        }
        return;
      }
      throw $exception;
    }

    try {
      $identity = $this->coordinator->resolveIdentity(['h3_r10' => $request['district_h3']]);
      $cells = H3SpatialHelper::districtTacticalCells($identity['h3_anchor_r14']);
      $values = $this->elevation->resolveElevations($cells);
      if (count($values) !== count($cells)) {
        throw new \RuntimeException('district_elevation_incomplete');
      }
      $this->ledger->markReady($request, 'district-elevation:' . $request['district_h3']);
    }
    catch (\Throwable $exception) {
      try {
        $this->ledger->markFailed($request, $this->failureDiagnostic($exception));
      }
      catch (\Throwable) {
        // Preserve the original resolution failure.
      }
      $this->syncReceipt($request);
      throw $exception;
    }

    $this->syncReceipt($request);
  }

  /**
   * Sync receipt state after a skipped claim when the job already finished.
   */
  private function syncTerminalReceipt(array $request): void {
    try {
      $job = $this->ledger->status(
        (int) $request['campaign_id'],
        (string) $request['world_id'],
        (int) $request['level_id'],
        (string) $request['district_h3'],
      );
    }
    catch (\Throwable) {
      return;
    }
    if ($job !== NULL && in_array($job['status'] ?? NULL, [
      ElevationJobLedger::STATUS_READY,
      ElevationJobLedger::STATUS_FAILED,
    ], TRUE)) {
      $this->syncReceipt($request);
    }
  }

  /**
   * Best-effort preflight refresh of the district generation receipt.
   */
  private function syncReceipt(array $request): void {
    try {
      $wrapper = $this->receipts->load(
        (string) $request['campaign_id'],
        (string) $request['world_id'],
        (int) $request['level_id'],
        (string) $request['district_h3'],
      );
      if ($wrapper === NULL || !is_array($wrapper['receipt'] ?? NULL)) {
        return;
      }
      $receipt = $wrapper['receipt'];
      if (($receipt['readiness']['ready'] ?? FALSE) === TRUE) {
        return;
      }
      $preview_request = $this->previewRequestFromReceipt($receipt);
      if ($preview_request === NULL) {
        return;
      }
      $fresh = $this->coordinator->preview($preview_request)['receipt'] ?? NULL;
      if (!is_array($fresh)) {
        return;
      }
      $state = [];
      foreach (['elevation_state', 'readiness', 'validation'] as $key) {
        if (array_key_exists($key, $fresh)) {
          $state[$key] = $fresh[$key];
        }
      }
      if ($state !== []) {
        $this->receipts->updateState($receipt, $state);
      }
    }
    catch (\Throwable) {
      // The job ledger remains authoritative if receipt sync cannot complete.
    }
  }

  /**
   * Rebuild the immutable preview request from a stored receipt.
   */
  private function previewRequestFromReceipt(array $receipt): ?array {
    $campaign = $receipt['campaign_id'] ?? NULL;
    if (is_string($campaign) && preg_match('/^[1-9][0-9]*$/D', $campaign)) {
      $campaign_id = (int) $campaign;
    }
    elseif (is_int($campaign) && $campaign > 0) {
      $campaign_id = $campaign;
    }
    else {
      return NULL;
    }

    foreach (['world_id', 'profile_id', 'h3_r10'] as $key) {
      if (!is_string($receipt[$key] ?? NULL) || $receipt[$key] === '') {
        return NULL;
      }
    }
    if (!is_int($receipt['level_id'] ?? NULL)) {
      return NULL;
    }
    $metadata = $receipt['metadata'] ?? NULL;
    $provenance = is_array($metadata) && is_array($metadata['provenance'] ?? NULL)
      ? $metadata['provenance']
      : NULL;
    if ($provenance === NULL) {
      return NULL;
    }
    $source_scope = $provenance['source_scope'] ?? NULL;
    $seed = $provenance['seed'] ?? NULL;
    if (!is_string($source_scope) || $source_scope === '' || !is_int($seed)) {
      return NULL;
    }

    $request = [
      'campaign_id' => $campaign_id,
      'world_id' => $receipt['world_id'],
      'level_id' => $receipt['level_id'],
      'profile_id' => $receipt['profile_id'],
      'h3_r10' => $receipt['h3_r10'],
      'source_scope' => $source_scope,
      'seed' => $seed,
    ];
    if (is_string($metadata['map_context_id'] ?? NULL) && $metadata['map_context_id'] !== '') {
      $request['map_context_id'] = $metadata['map_context_id'];
    }
    return $request;
  }

  private function normalizeRequest(array $request): array {
    $normalized = [];
    foreach (['campaign_id', 'world_id', 'level_id', 'district_h3'] as $key) {
      if (array_key_exists($key, $request)) {
        $normalized[$key] = $request[$key];
      }
    }
    return $normalized;
  }

  private function failureDiagnostic(\Throwable $exception): string {
    $message = trim($exception->getMessage());
    if ($message === '') {
      $message = $exception::class;
    }
    $diagnostic = trim(mb_strcut($message, 0, 1000, 'UTF-8'));
    return $diagnostic === '' ? 'district_elevation_failed' : $diagnostic;
  }

}
