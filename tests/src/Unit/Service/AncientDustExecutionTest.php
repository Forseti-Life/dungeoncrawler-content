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
class AncientDustExecutionTest extends UnitTestCase {

  /**
   * @dataProvider degreeProvider
   */
  public function testSaveDegreeControlsInitialAndPersistentDamage(
    int $roll,
    int $expected_initial,
    ?int $expected_persistent
  ): void {
    $result = $this->resolve($roll, 1);

    $this->assertSame($expected_initial, $result['damage']);
    $persistent = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'persistent_damage'
    ));
    if ($expected_persistent === NULL) {
      $this->assertSame([], $persistent);
    }
    else {
      $this->assertSame(
        $expected_persistent,
        $persistent[0]['amount']
      );
    }
  }

  public static function degreeProvider(): array {
    return [
      'critical success' => [20, 0, NULL],
      'success' => [15, 2, NULL],
      'failure' => [10, 4, 1],
      'critical failure' => [1, 8, 2],
    ];
  }

  public function testRankThreeAddsInitialAndPersistentHeightening(): void {
    $result = $this->resolve(10, 3);
    $persistent = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'persistent_damage'
    ));

    $this->assertSame(6, $result['damage']);
    $this->assertSame(2, $persistent[0]['amount']);
  }

  private function resolve(int $roll, int $rank): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target","fortitude_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? $roll : 2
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
      $this->spell(),
      $rank,
      15,
      0,
      2,
      4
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
    foreach ((array) ($document['records'] ?? []) as $record) {
      if (($record['content_id'] ?? '') === 'ancient_dust') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException('Ancient Dust contract is unavailable.');
  }

}
