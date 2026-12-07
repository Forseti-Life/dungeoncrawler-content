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
class SchadenfreudeExecutionTest extends UnitTestCase {

  public function testSuccessAppliesOneRoundDistractionPenalty(): void {
    $mutations = $this->resolve(15)['target_results'][0]['mutations'];
    $modifier = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'modifier_effect'
    ))[0];

    $this->assertSame(
      ['perception', 'will_save'],
      $modifier['value_payload']['stats']
    );
    $this->assertSame(-1, $modifier['value_payload']['value']);
    $this->assertSame(
      'status',
      $modifier['value_payload']['modifier_type']
    );
    $this->assertSame(1, $modifier['duration']['remaining']);
  }

  public function testFailureAppliesStupefiedOne(): void {
    $mutations = $this->resolve(10)['target_results'][0]['mutations'];
    $conditions = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ));

    $this->assertCount(1, $conditions);
    $this->assertSame('stupefied', $conditions[0]['condition']);
    $this->assertSame(1, $conditions[0]['value']);
  }

  public function testCriticalFailureAppliesStupefiedTwoAndStunnedOne(): void {
    $mutations = $this->resolve(1)['target_results'][0]['mutations'];
    $conditions = [];
    foreach ($mutations as $mutation) {
      if (($mutation['kind'] ?? '') === 'condition_apply') {
        $conditions[$mutation['condition']] = $mutation['value'];
      }
    }

    $this->assertSame(2, $conditions['stupefied']);
    $this->assertSame(1, $conditions['stunned']);
  }

  /**
   * @return array<string, mixed>
   */
  private function resolve(int $roll): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'foe',
        'will' => 0,
        'entity_ref' => '{"entity_id":"foe","will_save":0}',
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
      'caster',
      ['foe'],
      [
        'id' => 'schadenfreude',
        'name' => 'Schadenfreude',
        'rank' => 1,
        'save_type' => 'will',
        'cast_actions' => 'reaction',
        'effects' => ['outcomes' => [
          'Critical Success' => 'The creature is unaffected.',
          'Success' => 'The creature is distracted.',
          'Failure' => 'The creature is stupefied 1.',
          'Critical Failure' =>
            'The creature is stupefied 2 and stunned 1.',
        ]],
        'mutations' => [[
          'kind' => 'modifier_effect',
          'degree' => 'success',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-schadenfreude-distraction',
          'effect_name' => 'Schadenfreude distraction',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['perception', 'will_save'],
            'value' => -1,
            'modifier_type' => 'status',
          ],
        ], [
          'kind' => 'condition_apply',
          'degree' => 'failure',
          'target_scopes' => ['participant'],
          'condition' => 'stupefied',
          'value' => 1,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'degree' => 'critical_failure',
          'target_scopes' => ['participant'],
          'condition' => 'stupefied',
          'value' => 2,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ], [
          'kind' => 'condition_apply',
          'degree' => 'critical_failure',
          'target_scopes' => ['participant'],
          'condition' => 'stunned',
          'value' => 1,
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ]],
      ],
      1,
      15,
      0,
      0
    );
  }

}
