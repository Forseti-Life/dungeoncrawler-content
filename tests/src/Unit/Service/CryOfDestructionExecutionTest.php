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
class CryOfDestructionExecutionTest extends UnitTestCase {

  public function testPriorEnemyDamageUpgradesD8sToD12s(): void {
    $normal = $this->resolve(1, FALSE);
    $empowered = $this->resolve(1, TRUE);
    $heightened = $this->resolve(2, TRUE);

    $this->assertSame(8, $normal);
    $this->assertSame(12, $empowered);
    $this->assertSame(24, $heightened);
  }

  public function testUnattendedObjectUsesSameSonicFormula(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(static fn(int $sides): int => $sides);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'cleric',
      [['scope' => 'object', 'id' => 'crate']],
      $this->contract(),
      2,
      20,
      0,
      2,
      NULL,
      NULL,
      ['actor_dealt_enemy_damage_this_turn' => TRUE]
    );
    $mutation = $result['target_results'][0]['mutations'][0];

    $this->assertSame('damage', $mutation['kind']);
    $this->assertSame(24, $mutation['components'][0]['amount']);
    $this->assertSame('sonic', $mutation['components'][0]['damage_type']);
  }

  private function resolve(int $rank, bool $empowered): int {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'fortitude' => 0,
        'entity_ref' => '{"entity_id":"target","fortitude_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 10 : $sides
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'cleric',
      ['target'],
      $this->contract(),
      $rank,
      15,
      0,
      2,
      NULL,
      NULL,
      ['actor_dealt_enemy_damage_this_turn' => $empowered]
    );

    return (int) $result['target_results'][0]['damage'];
  }

  /**
   * @return array<string,mixed>
   */
  private function contract(): array {
    return [
      'id' => 'cry-of-destruction',
      'name' => 'Cry of Destruction',
      'rank' => 1,
      'save_type' => 'basic_fortitude',
      'upgrade_damage_dice_after_enemy_damage' => TRUE,
      'heightened_scaling' => [[
        'label' => '+1',
        'type' => 'step',
        'step' => 1,
        'text' => 'The damage increases by 1d8.',
      ]],
      'damage' => [[
        'formula' => '1d8',
        'type' => 'sonic',
        'persistent' => FALSE,
      ]],
      'mutations' => [[
        'kind' => 'damage',
        'target_scopes' => ['item', 'object'],
        'damage_formula' => '1d8',
        'damage_type' => 'sonic',
        'delivery' => 'spell',
      ]],
    ];
  }

}
