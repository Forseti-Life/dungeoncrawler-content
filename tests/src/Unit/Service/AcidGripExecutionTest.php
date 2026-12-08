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
class AcidGripExecutionTest extends UnitTestCase {

  public function testHitAndCriticalKeepPersistentDamageUnchanged(): void {
    $hit = $this->resolve(2, 'success');
    $critical = $this->resolve(2, 'critical_success');

    $this->assertSame(24, $hit['damage']);
    $this->assertSame(6, $hit['persistent']['amount']);
    $this->assertSame(48, $critical['damage']);
    $this->assertSame(6, $critical['persistent']['amount']);
  }

  public function testRankFourAddsTwoD8AndOneD6Persistent(): void {
    $rank_four = $this->resolve(4, 'success');

    $this->assertSame(40, $rank_four['damage']);
    $this->assertSame(12, $rank_four['persistent']['amount']);
  }

  /**
   * @return array{damage:int,persistent:array<string,mixed>}
   */
  private function resolve(int $rank, string $attack_degree): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides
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
      'caster',
      ['target'],
      [
        'id' => 'acid-arrow',
        'name' => 'Acid Arrow',
        'rank' => 2,
        'requires_attack_roll' => TRUE,
        'heightened_scaling' => [[
          'label' => '+2',
          'type' => 'step',
          'step' => 2,
          'text' => 'The initial damage increases by 2d8, and the persistent acid damage increases by 1d6.',
        ]],
        'damage' => [[
          'formula' => '3d8',
          'type' => 'acid',
          'persistent' => FALSE,
        ], [
          'formula' => '1d6',
          'type' => 'acid',
          'persistent' => TRUE,
        ]],
      ],
      $rank,
      20,
      8,
      2,
      NULL,
      [
        'roll' => 20,
        'total' => 30,
        'degree' => $attack_degree,
      ]
    );
    $persistent = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'persistent_damage'
    ))[0];

    return [
      'damage' => (int) $result['target_results'][0]['damage'],
      'persistent' => $persistent,
    ];
  }

}
