<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class CombatEffectModifierServiceTest extends UnitTestCase {

  public function testUsesScopedActiveInstancesAndTypedStacking(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([
      [
        'definition_id' => 'goading-feint',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => -2,
          'modifier_type' => 'circumstance',
          'against_entity_ref' => 'actor-1',
        ],
      ],
      [
        'definition_id' => 'other-penalty',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => -3,
          'modifier_type' => 'circumstance',
          'against_entity_ref' => 'actor-1',
        ],
      ],
      [
        'definition_id' => 'different-target',
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['attack'],
          'value' => -5,
          'modifier_type' => 'status',
          'against_entity_ref' => 'actor-2',
        ],
      ],
    ]);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $result = $service->resolve('enemy', 'attack', [
      'against_entity_ref' => 'actor-1',
      'weapon_type' => 'melee',
    ]);
    $this->assertSame(-3, $result['value']);
    $this->assertCount(1, $result['applied']);
    $this->assertCount(1, $result['ignored']);
  }

}
