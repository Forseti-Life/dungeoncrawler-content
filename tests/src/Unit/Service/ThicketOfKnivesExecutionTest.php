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
class ThicketOfKnivesExecutionTest extends UnitTestCase {

  public function testSpellGrantsDeceptionAndUntrainedFeintPolicies(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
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

    $result = $service->resolveBatch(
      9,
      'caster',
      ['caster'],
      [
        'id' => 'thicket-of-knives',
        'name' => 'Thicket of Knives',
        'rank' => 1,
        'duration' => '1 minute',
        'mutations' => [[
          'kind' => 'modifier_effect',
          'target_scopes' => ['participant'],
          'definition_id' =>
            'spell-thicket-of-knives-deception',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => ['skill:deception'],
            'value' => 2,
            'modifier_type' => 'status',
          ],
        ], [
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-thicket-of-knives-feint',
          'duration' => [
            'type' => 'fixed_seconds',
            'seconds' => 60,
          ],
          'value_payload' => [
            'kind' => 'action_policy',
            'action_ids' => ['feint'],
            'allow_untrained' => TRUE,
            'untrained_proficiency_bonus' => 'level',
          ],
        ]],
      ],
      1,
      15,
      0,
      2
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(
      ['skill:deception'],
      $mutations[0]['value_payload']['stats']
    );
    $this->assertSame(2, $mutations[0]['value_payload']['value']);
    $this->assertTrue(
      $mutations[1]['value_payload']['allow_untrained']
    );
    $this->assertSame(
      'level',
      $mutations[1]['value_payload']
        ['untrained_proficiency_bonus']
    );
  }

}
