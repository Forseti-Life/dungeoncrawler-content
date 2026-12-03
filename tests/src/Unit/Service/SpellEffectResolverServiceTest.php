<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group reaction
 */
class SpellEffectResolverServiceTest extends TestCase {

  public function testForcedSuccessfulReflectionAppliesSpellPayloadToCaster(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'caster',
          'ac' => 14,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"caster"}',
        ],
        [
          'id' => 2,
          'entity_id' => 'defender',
          'ac' => 18,
          'hp' => 20,
          'entity_ref' => '{"entity_id":"defender"}',
        ],
      ],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->exactly(3))
      ->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $size): int => $size === 4 ? 4 : 1
      );
    $calculator = $this->createMock(CombatCalculator::class);
    $calculator->method('calculateDegreeOfSuccess')->willReturn('critical_failure');
    $conditions = $this->createMock(ConditionManager::class);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $conditions,
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, $calculator)
    );

    $result = $service->resolveBatch(
      44,
      'defender',
      ['caster'],
      [
        'id' => 'test-bolt',
        'name' => 'Test Bolt',
        'rank' => 1,
        'requires_attack_roll' => TRUE,
        'damage' => [[
          'formula' => '1d4',
          'type' => 'fire',
        ]],
      ],
      1,
      15,
      5,
      2,
      NULL,
      ['degree' => 'success', 'roll' => 1, 'total' => 6]
    );

    $this->assertSame(4, $result['damage']);
    $this->assertSame('caster', $result['target_results'][0]['target_id']);
    $this->assertSame('success', $result['target_results'][0]['degree']);

    $normal = $service->resolveBatch(
      44,
      'caster',
      ['defender'],
      [
        'id' => 'test-bolt',
        'name' => 'Test Bolt',
        'rank' => 1,
        'requires_attack_roll' => TRUE,
        'damage' => [[
          'formula' => '1d4',
          'type' => 'fire',
        ]],
      ],
      1,
      15,
      5,
      2
    );
    $this->assertSame(0, $normal['damage']);
    $this->assertSame('critical_failure', $normal['target_results'][0]['degree']);
    $this->assertSame(
      'damage',
      $result['effect_batch']['targets'][0]['mutations'][0]['kind']
    );
  }

  public function testBatchSupportsMixedNonParticipantSpellTargets(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollExpression')->willReturn(['total' => 8]);
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      55,
      'caster',
      [
        ['scope' => 'item', 'id' => 'item-1'],
        ['scope' => 'hex', 'id' => '3:4'],
      ],
      [
        'id' => 'mixed-effect',
        'name' => 'Mixed Effect',
        'rank' => 2,
        'damage' => [[
          'formula' => '1d8',
          'type' => 'fire',
        ]],
        'mutations' => [[
          'kind' => 'terrain_overlay',
          'overlay' => 'fire',
          'target_scopes' => ['hex'],
        ]],
      ],
      2,
      20,
      0,
      2
    );
    $this->assertSame('item', $result['effect_batch']['targets'][0]['target']['scope']);
    $this->assertSame(
      'damage',
      $result['effect_batch']['targets'][0]['mutations'][0]['kind']
    );
    $this->assertSame('hex', $result['effect_batch']['targets'][1]['target']['scope']);
    $this->assertSame(
      'terrain_overlay',
      $result['effect_batch']['targets'][1]['mutations'][0]['kind']
    );
  }

}
