<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\Queue\DatabaseQueue;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictQueueDrainer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class DistrictQueueDrainerTest extends UnitTestCase {

  public function testDrainsClaimedItemsInOrder(): void {
    $queue = $this->createMock(DatabaseQueue::class);
    $first = (object) ['item_id' => 1, 'data' => 'first'];
    $second = (object) ['item_id' => 2, 'data' => 'second'];
    $queue->method('claimItem')->willReturnOnConsecutiveCalls($first, $second, FALSE);
    $events = [];
    $queue->method('deleteItem')->willReturnCallback(static function ($item) use (&$events): void {
      $events[] = 'delete:' . $item->item_id;
    });
    $worker = $this->createMock(QueueWorkerInterface::class);
    $worker->method('processItem')->willReturnCallback(static function ($data) use (&$events): void {
      $events[] = 'process:' . $data;
    });

    $this->assertSame(2, $this->drainer($queue, $worker)->drain());
    $this->assertSame(['process:first', 'delete:1', 'process:second', 'delete:2'], $events);
  }

  public function testFailureReleasesItemAndPropagatesError(): void {
    $queue = $this->createMock(DatabaseQueue::class);
    $item = (object) ['item_id' => 4, 'data' => 'broken'];
    $queue->method('claimItem')->willReturn($item);
    $queue->expects($this->once())->method('releaseItem')->with($item)->willReturn(TRUE);
    $queue->expects($this->never())->method('deleteItem');
    $worker = $this->createMock(QueueWorkerInterface::class);
    $worker->method('processItem')->willThrowException(new \RuntimeException('worker failed'));

    $this->expectExceptionMessage('district_queue_item_failed:4:worker failed');
    $this->drainer($queue, $worker)->drain();
  }

  public function testReleaseFailureIsExplicit(): void {
    $queue = $this->createMock(DatabaseQueue::class);
    $item = (object) ['item_id' => 5, 'data' => 'broken'];
    $queue->method('claimItem')->willReturn($item);
    $queue->method('releaseItem')->willReturn(FALSE);
    $worker = $this->createMock(QueueWorkerInterface::class);
    $worker->method('processItem')->willThrowException(new \RuntimeException('worker failed'));

    $this->expectExceptionMessage('district_queue_release_failed:5');
    $this->drainer($queue, $worker)->drain();
  }

  private function drainer(DatabaseQueue $queue, QueueWorkerInterface $worker): DistrictQueueDrainer {
    $update = $this->createMock(Update::class);
    $update->method('fields')->willReturnSelf();
    $update->method('condition')->willReturnSelf();
    $update->method('execute')->willReturn(1);
    $database = $this->createMock(Connection::class);
    $database->method('update')->willReturn($update);
    $workers = $this->createMock(QueueWorkerManagerInterface::class);
    $workers->method('createInstance')->willReturn($worker);
    return new DistrictQueueDrainer($database, $queue, $workers);
  }

}
