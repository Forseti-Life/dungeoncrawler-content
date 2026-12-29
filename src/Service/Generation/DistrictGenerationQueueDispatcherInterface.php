<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Enqueues one newly-created district ledger job on its owning queue.
 */
interface DistrictGenerationQueueDispatcherInterface {

  /**
   * @param array<string, mixed> $job
   *   Newly-created DistrictJobLedger row.
   */
  public function enqueue(array $job): bool;

}
