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
class ForcedQuietExecutionTest extends UnitTestCase {

  public function testSaveDegreeControlsRestrictionDurationAndImmunity(): void {
    $success = $this->resolve(15);
    $failure = $this->resolve(10);
    $critical = $this->resolve(1);

    $this->assertSame(
      'rounds',
      $success['restriction']['duration']['type']
    );
    $this->assertSame(
      1,
      $success['restriction']['duration']['remaining']
    );
    $this->assertSame(
      60,
      $failure['restriction']['duration']['seconds']
    );
    $this->assertSame(
      600,
      $critical['restriction']['duration']['seconds']
    );
    foreach ([$success, $failure, $critical] as $result) {
      $this->assertSame(
        86400,
        $result['immunity']['duration']['seconds']
      );
      $this->assertSame(
        24,
        $result['restriction']['value_payload']['perception_dc']
      );
      $this->assertSame(
        10,
        $result['restriction']['value_payload']['range_without_check_ft']
      );
    }
  }

  /**
   * @return array{
   *   restriction:array<string,mixed>,
   *   immunity:array<string,mixed>
   * }
   */
  private function resolve(int $roll): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'fortitude' => 9,
        'entity_ref' => '{"entity_id":"target","fortitude_save":9}',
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
    $mutation = [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-forced-quiet',
      'effect_name' => 'Forced Quiet',
      'application_policy' => [
        'replace_target_definition' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'speech_restriction',
        'range_without_check_ft' => 10,
        'bind_spell_dc' => TRUE,
        'use_spell_dc_for_perception' => TRUE,
      ],
    ];
    $success = $mutation + [
      'degree' => 'success',
      'duration' => ['type' => 'rounds', 'remaining' => 1],
    ];
    $failure = $mutation + [
      'degree' => 'failure',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
    ];
    $critical = $mutation + [
      'degree' => 'critical_failure',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
    ];
    $immunity = [
      'kind' => 'effect_instance_upsert',
      'degree' => 'automatic',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-forced-quiet-immunity',
      'duration' => [
        'type' => 'fixed_seconds',
        'seconds' => 86400,
      ],
      'value_payload' => [
        'kind' => 'temporary_immunity',
        'immunity_to' => 'forced-quiet',
      ],
    ];
    $result = $service->resolveBatch(
      9,
      'cleric',
      ['target'],
      [
        'id' => 'forced-quiet',
        'name' => 'Forced Quiet',
        'rank' => 1,
        'save_type' => 'fortitude',
        'effects' => ['outcomes' => [
          'Critical Success' => 'Unaffected.',
          'Success' => 'One round.',
          'Failure' => 'One minute.',
          'Critical Failure' => 'Ten minutes.',
        ]],
        'mutations' => [
          $success,
          $failure,
          $critical,
          $immunity,
        ],
      ],
      1,
      24,
      0,
      2
    );
    $mutations = $result['target_results'][0]['mutations'];
    $restrictions = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['definition_id'] ?? '') === 'spell-forced-quiet'
    ));
    $immunities = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['definition_id'] ?? '')
          === 'spell-forced-quiet-immunity'
    ));
    return [
      'restriction' => $restrictions[0],
      'immunity' => $immunities[0],
    ];
  }

}
