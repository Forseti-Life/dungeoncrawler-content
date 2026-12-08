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
class VanishingTracksExecutionTest extends UnitTestCase {

  public function testRankOneBindsSpellDcAndOneHourPolicy(): void {
    $result = $this->resolve(1, ['caster']);
    $mutation = $result['target_results'][0]['mutations'][0];

    $this->assertSame(3600, $mutation['duration']['seconds']);
    $this->assertSame(24, $mutation['value_payload']['spell_dc']);
    $this->assertSame(4, $mutation['value_payload']['status_bonus']);
  }

  public function testRankTwoExtendsDurationAndRankFourTargetsCreatures(): void {
    $rank_two = $this->resolve(2, ['caster']);
    $this->assertSame(
      28800,
      $rank_two['target_results'][0]['mutations'][0]['duration']['seconds']
    );

    $rank_four = $this->resolve(4, ['ally-one', 'ally-two']);
    $this->assertCount(2, $rank_four['target_results']);
    foreach ($rank_four['target_results'] as $target) {
      $this->assertSame(
        28800,
        $target['mutations'][0]['duration']['seconds']
      );
    }
  }

  /**
   * @param array<int, string> $targets
   *
   * @return array<string, mixed>
   */
  private function resolve(int $rank, array $targets): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally-one',
        'entity_ref' => '{"entity_id":"ally-one"}',
      ], [
        'id' => 3,
        'entity_id' => 'ally-two',
        'entity_ref' => '{"entity_id":"ally-two"}',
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
    $mutation = [
      'kind' => 'effect_instance_upsert',
      'target_scopes' => ['participant'],
      'definition_id' => 'spell-pass-without-trace',
      'duration' => ['type' => 'fixed_seconds', 'seconds' => 3600],
      'rank_overrides' => [[
        'minimum_rank' => 2,
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 28800],
      ]],
      'application_policy' => [
        'apply_to_source' => TRUE,
        'replace_target_definition' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'tracking_policy',
        'status_bonus' => 4,
        'bind_spell_dc' => TRUE,
      ],
    ];
    $area_mutation = $mutation;
    $area_mutation['minimum_cast_rank'] = 4;
    $area_mutation['application_policy'] = [
      'replace_target_definition' => TRUE,
    ];
    $area_mutation['duration'] = [
      'type' => 'fixed_seconds',
      'seconds' => 28800,
    ];
    unset($area_mutation['rank_overrides']);
    $mutation['maximum_cast_rank'] = 3;

    return $service->resolveBatch(
      9,
      'caster',
      $targets,
      [
        'id' => 'pass-without-trace',
        'name' => 'Pass Without Trace',
        'rank' => 1,
        'duration' => '1 hour',
        'mutations' => [$mutation, $area_mutation],
      ],
      $rank,
      24,
      0,
      2
    );
  }

}
