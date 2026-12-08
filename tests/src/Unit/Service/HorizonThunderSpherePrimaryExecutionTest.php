<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group spell_effect
 */
class HorizonThunderSpherePrimaryExecutionTest extends UnitTestCase {

  public function testPrimaryHitCriticalAndThreeActionFailure(): void {
    $hit = $this->resolve('success', 0.0);
    $critical = $this->resolve('critical_success', 0.0);
    $failure = $this->resolve('failure', 0.5);

    $this->assertSame(18, $hit['damage']);
    $this->assertSame(36, $critical['damage']);
    $this->assertSame(
      9,
      $failure['damage'],
      json_encode($failure['mutations'])
    );
    $this->assertTrue(array_filter(
      $critical['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['condition'] ?? '') === 'dazzled'
    ) !== []);
  }

  public function testRankTwoHeightensOnlyPrimaryDamageByTwoD6(): void {
    $result = $this->resolve('success', 0.0, 2);

    $this->assertSame(30, $result['damage']);
  }

  /**
   * @return array{damage:int,mutations:array<int,array<string,mixed>>}
   */
  private function resolve(
    string $degree,
    float $failure_multiplier,
    int $rank = 1
  ): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(static fn(int $sides): int => $sides);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'horizon-thunder-sphere',
        'name' => 'Horizon Thunder Sphere',
        'rank' => 1,
        'requires_attack_roll' => TRUE,
        'attack_failure_damage_multiplier' => $failure_multiplier,
        'heightened_scaling' => [[
          'label' => '+1',
          'type' => 'step',
          'step' => 1,
          'text' => 'The initial damage on a hit, as well as the burst damage, increase by 2d6.',
        ]],
        'damage' => [[
          'formula' => '3d6',
          'type' => 'electricity',
          'persistent' => FALSE,
        ], [
          'formula' => '2d6',
          'type' => 'electricity',
          'persistent' => FALSE,
          'burst_only' => TRUE,
        ]],
        'mutations' => [[
          'kind' => 'condition_apply',
          'degree' => 'critical_success',
          'target_scopes' => ['participant'],
          'condition' => 'dazzled',
          'value' => 0,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ]],
      ],
      $rank,
      20,
      8,
      2,
      NULL,
      [
        'roll' => 20,
        'total' => 30,
        'degree' => $degree,
      ]
    );

    return [
      'damage' => (int) $result['target_results'][0]['damage'],
      'mutations' => (array) (
        $result['target_results'][0]['mutations'] ?? []
      ),
    ];
  }

}
