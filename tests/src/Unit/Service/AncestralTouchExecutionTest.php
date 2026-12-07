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
class AncestralTouchExecutionTest extends UnitTestCase {

  /**
   * @dataProvider outcomeProvider
   */
  public function testWillOutcomeControlsDamageAndFrightened(
    int $roll,
    int $damage,
    ?int $frightened
  ): void {
    $result = $this->resolver($roll)->resolveBatch(
      9,
      'oracle',
      ['target'],
      $this->spell(),
      1,
      15,
      0,
      1
    );

    $this->assertSame($damage, $result['damage']);
    $conditions = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ));
    if ($frightened === NULL) {
      $this->assertSame([], $conditions);
    }
    else {
      $this->assertSame('frightened', $conditions[0]['condition']);
      $this->assertSame($frightened, $conditions[0]['value']);
    }
  }

  public static function outcomeProvider(): array {
    return [
      'critical success' => [20, 0, NULL],
      'success' => [15, 2, NULL],
      'failure' => [10, 4, 1],
      'critical failure' => [1, 8, 2],
    ];
  }

  private function resolver(int $roll): SpellEffectResolverService {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'oracle',
        'entity_ref' => '{"entity_id":"oracle"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target","will_save":0,"traits":["humanoid"]}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? $roll : 2
      );
    return new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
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
      if (($record['content_id'] ?? '') === 'ancestral_touch') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException('Ancestral Touch contract is unavailable.');
  }

}
