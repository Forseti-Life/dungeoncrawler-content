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
class ThunderousStrikeExecutionTest extends UnitTestCase {

  public function testCriticalFailureDoublesSonicDamageAndKnocksProne(): void {
    $result = $this->resolve(1, 1);
    $target = $result['target_results'][0];

    $this->assertSame('critical_failure', $target['degree']);
    $this->assertSame(4, $target['damage']);
    $condition = array_values(array_filter(
      $target['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ))[0];
    $this->assertSame('prone', $condition['condition']);
  }

  public function testRankTwoAddsOneSonicDamage(): void {
    $result = $this->resolve(2, 1);

    $this->assertSame(6, $result['target_results'][0]['damage']);
  }

  /**
   * @return array<string, mixed>
   */
  private function resolve(int $rank, int $roll): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'magus',
        'entity_ref' => '{"entity_id":"magus"}',
      ], [
        'id' => 2,
        'entity_id' => 'foe',
        'fortitude' => 0,
        'entity_ref' => '{"entity_id":"foe","fortitude_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->with(20)->willReturn($roll);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    return $service->resolveBatch(
      9,
      'magus',
      ['foe'],
      [
        'id' => 'thunderous-strike',
        'name' => 'Thunderous Strike',
        'rank' => 1,
        'save_type' => 'basic_fortitude',
        'area' => '15-foot cone',
        'heightened_scaling' => [[
          'label' => '+1',
          'type' => 'step',
          'step' => 1,
          'text' => 'The damage increases by 1.',
        ]],
        'damage' => [[
          'formula' => '2',
          'type' => 'sonic',
          'persistent' => FALSE,
        ]],
        'effects' => ['outcomes' => [
          'Critical Success' =>
            'The creature takes no sonic damage.',
          'Success' => 'The creature takes half sonic damage.',
          'Failure' => 'The creature takes full sonic damage.',
          'Critical Failure' =>
            'The creature takes double sonic damage and is prone.',
        ]],
        'mutations' => [[
          'kind' => 'condition_apply',
          'degree' => 'critical_failure',
          'target_scopes' => ['participant'],
          'condition' => 'prone',
          'value' => 0,
          'duration' => ['type' => 'until_removed'],
        ]],
      ],
      $rank,
      15,
      0,
      1
    );
  }

}
