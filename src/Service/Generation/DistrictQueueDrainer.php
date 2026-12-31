<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\DatabaseQueue;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerManagerInterface;

/**
 * Drains the district queue under the launcher script's exclusive lock.
 */
final class DistrictQueueDrainer {

  public const QUEUE_ID = 'dungeoncrawler_content.district';

  private const BUSY_RETRY_LIMIT = 12;

  public function __construct(
    private readonly Connection $database,
    private readonly DatabaseQueue $queue,
    private readonly QueueWorkerManagerInterface $workers,
  ) {}

  public function drain(): int {
    $queue = $this->queue;
    $worker = $this->workers->createInstance(self::QUEUE_ID);
    $this->database->update('queue')
      ->fields(['expire' => 0])
      ->condition('name', self::QUEUE_ID)
      ->condition('expire', 0, '<>')
      ->execute();
    $processed = 0;
    $busy_retries = 0;
    while ($item = $queue->claimItem(86400)) {
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
        $processed++;
        $busy_retries = 0;
      }
      catch (DelayedRequeueException $exception) {
        if (!$queue->releaseItem($item)) {
          throw new \RuntimeException('district_queue_release_failed:' . $item->item_id, 0, $exception);
        }
        if (++$busy_retries >= self::BUSY_RETRY_LIMIT) {
          throw new \RuntimeException('district_queue_item_busy:' . $item->item_id, 0, $exception);
        }
        sleep(5);
      }
      catch (\Throwable $exception) {
        if (!$queue->releaseItem($item)) {
          throw new \RuntimeException('district_queue_release_failed:' . $item->item_id, 0, $exception);
        }
        throw new \RuntimeException(
          'district_queue_item_failed:' . $item->item_id . ':' . $exception->getMessage(),
          0,
          $exception,
        );
      }
    }
    return $processed;
  }

}
