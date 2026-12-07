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
class AcidicBurstExecutionTest extends UnitTestCase {

  /**
   * @dataProvider damageProvider
   */
  public function testBasicReflexAndRankHeightening(
    int $rank,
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
        'hp' => 20,
        'entity_ref' => '{"entity_id":"target","reflex_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides === 20 ? 9 : 3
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
      $this->spell(),
      $rank,
      15,
      0,
      2
    );

    $target = $result['target_results'][0];
    $this->assertSame('failure', $target['degree']);
    $this->assertSame($expected_damage, $result['damage']);
    $this->assertSame(
      'acid',
      $target['mutations'][0]['components'][0]['damage_type']
    );
  }

  public static function damageProvider(): array {
    return [
      'rank 1' => [1, 6],
      'rank 2' => [2, 12],
    ];
  }

  public function testContractUsesOriginCenteredFiveFootEmanation(): void {
    $spell = $this->spell();

    $this->assertSame('self_area', $spell['targeting']);
    $this->assertFalse($spell['include_origin']);
    $this->assertSame('basic_reflex', $spell['save_type']);
    $this->assertSame('emanation', $spell['area_options'][0]['shape']);
    $this->assertSame(5, $spell['area_options'][0]['size_ft']);
  }

  private function spell(): array {
    $document = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/intermediary/'
        . 'divine_mysteries_spells_intermediary.json'
      ),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    return $document['records'][0]['schema_data'];
  }

}
