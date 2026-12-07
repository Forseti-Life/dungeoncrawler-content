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
class PhysicalBoostExecutionTest extends UnitTestCase {

  public function testSelectedPhysicalCheckIsBoundAndOneUse(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'wizard',
        'entity_ref' => '{"entity_id":"wizard"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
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
      'wizard',
      ['ally'],
      [
        'id' => 'physical_boost',
        'duration' => "until the end of the target's next turn",
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-physical-boost',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
          'application_policy' => [
            'replace_source_definition' => TRUE,
            'consume_on_use' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => [],
            'value' => 2,
            'modifier_type' => 'status',
            'runtime_bindings' => [
              'stats' => 'physical_boost_stats',
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      [
        'physical_boost_stats' => ['skill:athletics'],
      ]
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertSame(
      ['skill:athletics'],
      $mutation['value_payload']['stats']
    );
    $this->assertTrue(
      $mutation['application_policy']['consume_on_use']
    );
    $this->assertSame(2, $mutation['value_payload']['value']);
  }

  public function testMissingSelectedCheckFailsThroughCanonicalValidation(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'wizard',
        'entity_ref' => '{"entity_id":"wizard"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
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

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      "Spell 'physical_boost' requires runtime input 'physical_boost_stats'."
    );
    $service->resolveBatch(
      9,
      'wizard',
      ['ally'],
      [
        'id' => 'physical_boost',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-physical-boost',
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => [],
            'value' => 2,
            'modifier_type' => 'status',
            'runtime_bindings' => [
              'stats' => 'physical_boost_stats',
            ],
          ],
        ]],
      ],
      1,
      15,
      0,
      1
    );
  }

}
