<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectInstanceService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\EffectLifecycleService
 *
 * @group dungeoncrawler_content
 */
class EffectLifecycleServiceTest extends UnitTestCase {

  /**
   * @covers ::expireActorEffectsForTrigger
   */
  public function testExpireActorEffectsForTriggerDelegatesToInstanceStore(): void {
    $instance_service = $this->createMock(EffectInstanceService::class);
    $instance_service->expects($this->once())
      ->method('expirePersistentActorEffectsByTrigger')
      ->with('4754', 812, 'pc-812-1033', 'next_daily_preparations')
      ->willReturn([
        'expired_count' => 1,
        'expired_definition_ids' => ['mage_armor'],
        'expired_condition_codes' => ['mage_armor'],
      ]);

    $service = new EffectLifecycleService($instance_service);

    $result = $service->expireActorEffectsForTrigger('4754', 812, 'pc-812-1033', 'next_daily_preparations');

    $this->assertSame(1, $result['expired_count']);
    $this->assertSame(['mage_armor'], $result['expired_definition_ids']);
  }

  public function testTargetTriggerExpiryRemovesConditionProjection(): void {
    $instances = $this->createMock(EffectInstanceService::class);
    $instances->method('listActiveTargetEffectInstances')->willReturn([[
      'definition_id' => 'frightened',
      'metadata' => [
        'participant_id' => 9,
        'encounter_id' => 44,
      ],
    ]]);
    $instances->method('expireTargetEffectsByTrigger')->willReturn([
      'expired_count' => 1,
      'effect_instance_ids' => ['eff_1'],
      'definition_ids' => ['frightened'],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->willReturn([[
      'id' => 12,
      'condition_type' => 'frightened',
    ]]);
    $conditions->expects($this->once())
      ->method('removeCondition')
      ->with(9, 12, 44);
    $lifecycle = new EffectLifecycleService($instances, $conditions);
    $result = $lifecycle->expireTargetEffectsForTrigger(
      'participant',
      'enemy',
      'end_of_turn'
    );
    $this->assertSame(1, $result['expired_count']);
  }

}

