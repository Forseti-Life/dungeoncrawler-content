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
class AdmonishingRayExecutionTest extends UnitTestCase {

  /**
   * @dataProvider resultProvider
   */
  public function testSpellAttackDamageIsNonlethal(
    int $rank,
    string $degree,
    int $expected_damage
  ): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'ac' => 15,
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->with(6)->willReturn(3);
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
      $this->spell(),
      $rank,
      15,
      8,
      2,
      NULL,
      [
        'roll' => $degree === 'critical_success' ? 20 : 10,
        'total' => $degree === 'critical_success' ? 28 : 18,
        'degree' => $degree,
      ]
    );

    $mutation = $result['target_results'][0]['mutations'][0];
    $this->assertTrue($mutation['is_nonlethal']);
    $this->assertSame($expected_damage, $result['damage']);
    $this->assertSame(
      'bludgeoning',
      $mutation['components'][0]['damage_type']
    );
  }

  public static function resultProvider(): array {
    return [
      'success' => [1, 'success', 6],
      'critical success' => [1, 'critical_success', 12],
      'heightened' => [2, 'success', 12],
    ];
  }

  public function testContractUsesSixtyFootSingleTargetAttack(): void {
    $spell = $this->spell();
    $this->assertTrue($spell['requires_attack_roll']);
    $this->assertSame(60, $spell['range_ft']);
    $this->assertContains('nonlethal', $spell['traits']);
    $this->assertSame(
      1,
      $spell['target_selection_policy']['maximum']
    );
  }

  private function spell(): array {
    $document = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/intermediary/'
        . 'additional_authority_spells_intermediary.json'
      ),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    return $document['records'][0]['schema_data'];
  }

}
