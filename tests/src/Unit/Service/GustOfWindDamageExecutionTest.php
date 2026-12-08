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
class GustOfWindDamageExecutionTest extends UnitTestCase {

  public function testCriticalFailureOwnsTheBludgeoningDamage(): void {
    $critical = $this->resolve(1);
    $failure = $this->resolve(10);

    $this->assertSame(12, $critical['target_results'][0]['damage']);
    $this->assertSame(0, $failure['target_results'][0]['damage']);
  }

  /**
   * @return array<string,mixed>
   */
  private function resolve(int $roll): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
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
        static fn(int $sides): int => $sides === 20 ? $roll : $sides
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );

    return $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'gust-of-wind',
        'name' => 'Gust Of Wind',
        'rank' => 1,
        'save_type' => 'fortitude',
        'damage' => [[
          'formula' => '2d6',
          'type' => 'bludgeoning',
          'persistent' => FALSE,
          'degrees' => ['critical_failure'],
        ]],
        'effects' => ['outcomes' => [
          'Critical Success' => 'Unaffected.',
          'Success' => 'Cannot move against the wind.',
          'Failure' => 'Knocked prone.',
          'Critical Failure' =>
            'Pushed 30 feet, knocked prone, and takes damage.',
        ]],
        'mutations' => [],
      ],
      1,
      15,
      0,
      2
    );
  }

}
