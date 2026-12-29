<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\AuthoredDistrictCopyQueueWorker;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the authored district copy queue worker contract.
 */
#[Group('dungeoncrawler_content')]
final class AuthoredDistrictCopyQueueWorkerTest extends UnitTestCase {

  private function worker(NativeH3DistrictLoader $loader): AuthoredDistrictCopyQueueWorker {
    return new AuthoredDistrictCopyQueueWorker([], 'dungeoncrawler_content.authored_district_copy', [], $loader);
  }

  public function testRejectsMalformedItem(): void {
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->expects($this->never())->method('processQueuedJob');
    $this->expectException(\InvalidArgumentException::class);
    $this->worker($loader)->processItem(['kind' => 'other', 'request' => []]);
  }

  public function testRequeuesBusyJobDelayed(): void {
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->expects($this->once())->method('processQueuedJob')
      ->willThrowException(DistrictJobBusyException::fromToken(DistrictJobBusyException::LEDGER_TOKEN));
    $worker = $this->worker($loader);
    try {
      $worker->processItem(['kind' => AuthoredDistrictCopyQueueWorker::ITEM_KIND, 'request' => ['campaign_id' => 1]]);
      $this->fail('Expected DelayedRequeueException.');
    }
    catch (DelayedRequeueException $exception) {
      $this->assertSame(5, $exception->getDelay());
      $this->assertSame(DistrictJobBusyException::MESSAGE, $exception->getMessage());
    }
  }

  public function testPropagatesNonBusyFailure(): void {
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->expects($this->once())->method('processQueuedJob')
      ->willThrowException(new \RuntimeException('copy_failed'));
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('copy_failed');
    $this->worker($loader)->processItem(['kind' => AuthoredDistrictCopyQueueWorker::ITEM_KIND, 'request' => ['campaign_id' => 1]]);
  }

}
