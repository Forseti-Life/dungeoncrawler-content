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
class AllEncompassingHungerExecutionTest extends UnitTestCase {

  public function testDamageCarriesDeathAndTimedTransferContract(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'wizard',
        'entity_ref' => '{"entity_id":"wizard"}',
      ], [
        'id' => 2,
        'entity_id' => 'living',
        'hp' => 20,
        'entity_ref' => '{"entity_id":"living","fortitude_save":0,"traits":["humanoid"]}',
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
      'wizard',
      ['living'],
      $this->spell(),
      2,
      15,
      0,
      1
    );
    $damage = $result['target_results'][0]['mutations'][0];

    $this->assertTrue($damage['source']['death_effect']);
    $this->assertTrue(
      $damage['source']['transfer_damage_as_temporary_hp_to_source']
    );
    $this->assertTrue(
      $damage['source']['transfer_only_if_target_dead']
    );
    $this->assertSame(
      10,
      $damage['source']['temporary_hp_duration_rounds']
    );
    $this->assertSame(6, $result['damage']);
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
      if (($record['content_id'] ?? '')
        === 'all_encompassing_hunger') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException(
      'All-Encompassing Hunger contract is unavailable.'
    );
  }

}
