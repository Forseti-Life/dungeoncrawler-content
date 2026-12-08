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
class TentacularLimbsExecutionTest extends UnitTestCase {

  public function testReachPolicyMaterializesForBaseAndHeightenedRanks(): void {
    $base = $this->resolve(1)['target_results'][0]['mutations'][0];
    $heightened = $this->resolve(5)['target_results'][0]['mutations'][0];

    $this->assertSame(
      'reach_policy',
      $base['value_payload']['kind']
    );
    $this->assertSame(
      10,
      $base['value_payload']['unarmed_reach_ft']
    );
    $this->assertSame(
      10,
      $base['value_payload']['touch_spell_reach_ft']
    );
    $this->assertSame(
      20,
      $base['value_payload']['extended_touch_spell_reach_ft']
    );
    $this->assertSame(
      40,
      $heightened['value_payload']['extended_touch_spell_reach_ft']
    );
    $this->assertTrue(
      $base['value_payload']['weapon_attacks_excluded']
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
        'entity_id' => 'sorcerer',
        'entity_ref' => '{"entity_id":"sorcerer"}',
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
      'sorcerer',
      ['sorcerer'],
      [
        'id' => 'tentacular-limbs',
        'name' => 'Tentacular Limbs',
        'rank' => 1,
        'spell_type' => 'focus',
        'duration' => '1 minute',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-tentacular-limbs',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'application_policy' => [
            'replace_source_definition' => TRUE,
            'apply_to_source' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'reach_policy',
            'unarmed_reach_ft' => 10,
            'touch_spell_reach_ft' => 10,
            'ranked_reach_scaling' => [
              'base_reach_ft' => 20,
              'every_ranks' => 2,
              'additional_reach_ft' => 10,
            ],
            'weapon_attacks_excluded' => TRUE,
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
