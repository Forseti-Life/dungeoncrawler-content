<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StanceEventStoreService;
use Drupal\dungeoncrawler_content\Service\StanceRuntimeService;
use Drupal\dungeoncrawler_content\Service\StanceStateStoreService;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group fighter
 */
class StanceRuntimeServiceTest extends TestCase {

  private function service(): StanceRuntimeService {
    return new StanceRuntimeService(
      $this->createMock(StanceEventStoreService::class),
      $this->createMock(StanceStateStoreService::class),
    );
  }

  public function testEnteringAnotherStanceInSameRoundIsRejected(): void {
    $service = $this->service();
    $state = $service->enterStance([], 'point-blank-shot', 1, ['round' => 4]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('same round');
    $service->enterStance($state, 'other-stance', 1, ['round' => 4]);
  }

  public function testSwitchingStanceNextRoundReplacesPrevious(): void {
    $service = $this->service();
    $state = $service->enterStance([], 'point-blank-shot', 1, ['round' => 4]);
    $state = $service->enterStance($state, 'other-stance', 1, ['round' => 5]);

    $active = $state['stance_state']['active_stances'] ?? [];
    $this->assertCount(1, $active);
    $this->assertSame('other-stance', $active[0]['stance_id']);
  }

}
