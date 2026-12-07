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
class TrueStrikeExecutionTest extends UnitTestCase {

  public function testTrueStrikeMaterializesOneUseAttackFortunePolicy(): void {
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
        'id' => 'true-strike',
        'duration' => 'until the end of your turn',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-true-strike',
          'effect_name' => 'True Strike',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
          'application_policy' => [
            'replace_source_definition' => TRUE,
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'roll_fortune_effect',
            'grants_fortune' => TRUE,
            'check_kinds' => ['attack'],
            'ignore_circumstance_attack_penalties' => TRUE,
            'ignore_concealed_hidden_flat_checks' => TRUE,
            'uses' => 1,
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertTrue($mutation['application_policy']['consume_on_use']);
    $this->assertTrue($mutation['value_payload']['grants_fortune']);
    $this->assertSame(
      ['attack'],
      $mutation['value_payload']['check_kinds']
    );
    $this->assertTrue(
      $mutation['value_payload']['ignore_circumstance_attack_penalties']
    );
    $this->assertTrue(
      $mutation['value_payload']['ignore_concealed_hidden_flat_checks']
    );
  }

}
