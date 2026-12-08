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

  public function testDelayedEffectActivatesAfterRequiredConditionContinues(): void {
    $pending = [[
      'id' => 77,
      'definition_id' => 'spell-sweet-dream-benefit',
      'created' => 100,
      'metadata' => [
        'activation_pending' => TRUE,
        'activation_started_at' => 100,
        'participant_id' => 9,
        'encounter_id' => 44,
      ],
      'application_policy' => [
        'activation_delay' => [
          'seconds' => 60,
          'requires_target_conditions' => ['unconscious'],
        ],
      ],
    ]];
    $activated = $pending[0];
    $activated['metadata']['activation_pending'] = FALSE;
    $activated['metadata']['activated_at'] = 160;
    $instances = $this->createMock(EffectInstanceService::class);
    $instances->method('listActiveTargetEffectInstances')
      ->willReturn($pending);
    $instances->expects($this->once())
      ->method('activateTargetEffectInstance')
      ->with(77, 160)
      ->willReturn($activated);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->willReturn([[
      'condition_type' => 'unconscious',
    ]]);

    $lifecycle = new EffectLifecycleService($instances, $conditions);
    $result = $lifecycle->activeTargetEffects(
      'participant',
      'sleeper',
      160
    );

    $this->assertCount(1, $result);
    $this->assertFalse(
      $result[0]['metadata']['activation_pending']
    );
  }

  public function testDelayedEffectCancelsWhenRequiredConditionBreaks(): void {
    $instances = $this->createMock(EffectInstanceService::class);
    $instances->method('listActiveTargetEffectInstances')->willReturn([[
      'id' => 78,
      'definition_id' => 'spell-sweet-dream-benefit',
      'created' => 100,
      'metadata' => [
        'activation_pending' => TRUE,
        'activation_started_at' => 100,
        'participant_id' => 9,
        'encounter_id' => 44,
      ],
      'application_policy' => [
        'activation_delay' => [
          'seconds' => 60,
          'requires_target_conditions' => ['unconscious'],
        ],
      ],
    ]]);
    $instances->expects($this->once())
      ->method('cancelTargetEffectInstance')
      ->with(78);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->willReturn([]);

    $lifecycle = new EffectLifecycleService($instances, $conditions);
    $result = $lifecycle->activeTargetEffects(
      'participant',
      'sleeper',
      130
    );

    $this->assertSame([], $result);
  }

  public function testConditionRemovalCancelsContinuityDependentEffect(): void {
    $instances = $this->createMock(EffectInstanceService::class);
    $instances->method('listActiveTargetEffectInstances')->willReturn([[
      'id' => 79,
      'metadata' => ['activation_pending' => TRUE],
      'application_policy' => [
        'activation_delay' => [
          'seconds' => 60,
          'requires_target_conditions' => ['unconscious'],
        ],
      ],
    ]]);
    $instances->expects($this->once())
      ->method('cancelTargetEffectInstance')
      ->with(79);

    $lifecycle = new EffectLifecycleService($instances);
    $this->assertSame(
      1,
      $lifecycle->cancelPendingTargetEffectsForConditionRemoved(
        'participant',
        'sleeper',
        'unconscious'
      )
    );
  }

  public function testRecreatedConditionDoesNotPreserveDelayContinuity(): void {
    $instances = $this->createMock(EffectInstanceService::class);
    $instances->method('listActiveTargetEffectInstances')->willReturn([[
      'id' => 80,
      'definition_id' => 'spell-sweet-dream-benefit',
      'created' => 100,
      'metadata' => [
        'activation_pending' => TRUE,
        'activation_started_at' => 100,
        'participant_id' => 9,
        'encounter_id' => 44,
      ],
      'application_policy' => [
        'activation_delay' => [
          'seconds' => 60,
          'requires_target_conditions' => ['unconscious'],
        ],
      ],
    ]]);
    $instances->expects($this->once())
      ->method('cancelTargetEffectInstance')
      ->with(80);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->willReturn([[
      'condition_type' => 'unconscious',
      'created' => 120,
    ]]);

    $lifecycle = new EffectLifecycleService($instances, $conditions);
    $this->assertSame(
      [],
      $lifecycle->activeTargetEffects('participant', 'sleeper', 130)
    );
  }

}

