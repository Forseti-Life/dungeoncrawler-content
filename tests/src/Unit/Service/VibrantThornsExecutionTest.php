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
class VibrantThornsExecutionTest extends UnitTestCase {

  public function testRankMaterializesFlatAndVitalityBoostFormulas(): void {
    $rank_one = $this->resolve(1)['target_results'][0]['mutations'][0];
    $rank_four = $this->resolve(4)['target_results'][0]['mutations'][0];

    $this->assertSame('1', $rank_one['value_payload']['formula']);
    $this->assertSame(
      '1d6',
      $rank_one['value_payload']['boosted_formula']
    );
    $this->assertSame('4', $rank_four['value_payload']['formula']);
    $this->assertSame(
      '4d6',
      $rank_four['value_payload']['boosted_formula']
    );
    $this->assertSame(
      'piercing',
      $rank_four['value_payload']['damage_type']
    );
  }

  /**
   * @return array<string, mixed>
   */
  private function resolve(int $rank): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ]],
    ]);
    $number = new NumberGenerationService();
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    return $service->resolveBatch(
      9,
      'cleric',
      ['cleric'],
      [
        'id' => 'vibrant-thorns',
        'name' => 'Vibrant Thorns',
        'rank' => 1,
        'duration' => '1 minute',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-vibrant-thorns',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'contact_damage_policy',
            'damage_type' => 'piercing',
            'formula_pattern' => 'cast_rank_flat',
            'boosted_formula_pattern' => 'cast_rank_d6',
            'boost_expires_round' => 0,
          ],
        ]],
      ],
      $rank,
      15,
      0,
      1
    );
  }

}
