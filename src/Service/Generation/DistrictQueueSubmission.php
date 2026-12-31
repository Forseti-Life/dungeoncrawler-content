<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueInterface;

/**
 * Submits district work to the shared FIFO and wakes its one-shot consumer.
 */
final class DistrictQueueSubmission {

  public function __construct(
    private readonly Connection $database,
    private readonly QueueInterface $queue,
    private readonly DistrictQueueLauncher $launcher,
  ) {}

  public function enqueue(array $item): void {
    $this->enqueueMany([$item]);
  }

  /**
   * Starts a one-shot drain for already committed queue work.
   */
  public function wake(): void {
    $this->launcher->launchAfterCommit();
  }

  /**
   * Atomically commits and schedules a list of queue items.
   */
  public function enqueueMany(array $items): void {
    if ($items === [] || !array_is_list($items)) {
      throw new \InvalidArgumentException('district_queue_items_invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      foreach ($items as $item) {
        if (!is_array($item) || $item === [] || array_is_list($item)) {
          throw new \InvalidArgumentException('district_queue_item_invalid');
        }
        if (!$this->queue->createItem($item)) {
          throw new \RuntimeException('district_queue_insert_failed');
        }
      }
      $this->launcher->launchAfterCommit();
      unset($transaction);
    }
    catch (\Throwable $exception) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $exception;
    }
  }

}
