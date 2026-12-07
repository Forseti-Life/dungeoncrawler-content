<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group initiative
 */
class AnticipatePerilExecutionTest extends UnitTestCase {

  public function testRankedOneUseInitiativeModifierIsMaterialized(): void {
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
    $number = new NumberGenerationService();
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
      5,
      15,
      0,
      2
    );
    $mutation = $result['target_results'][0]['mutations'][0];

    $this->assertSame(['initiative'], $mutation['value_payload']['stats']);
    $this->assertSame(3, $mutation['value_payload']['value']);
    $this->assertTrue(
      $mutation['application_policy']['consume_on_use']
    );
  }

  public function testInitiativeRollConsumesAnticipatePerilBonus(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturn([[
        'id' => 9,
        'definition_id' => 'spell-anticipate-peril',
        'application_policy' => ['consume_on_use' => TRUE],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => ['initiative'],
          'value' => 2,
          'modifier_type' => 'status',
        ],
      ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(9)
      ->willReturn(['consumed' => TRUE]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->with(20)->willReturn(10);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $store = $this->createMock(CombatEncounterStore::class);
    $encounter = [
      'id' => 4,
      'participants' => [[
        'id' => 1,
        'entity_id' => 'hero',
        'team' => 'players',
        'entity_ref' => json_encode([
          'entity_id' => 'hero',
          'perception_modifier' => 1,
        ], JSON_THROW_ON_ERROR),
      ]],
    ];
    $store->method('loadEncounter')->willReturn($encounter);
    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(
        1,
        [
          'initiative' => 13,
          'initiative_roll' => 10,
        ]
      );
    $store->method('updateEncounter')->willReturn(TRUE);
    $engine = new class() extends CombatEngine {
      public function __construct() {}
      public function startRound(
        $encounter_id,
        $round_number
      ) {
        return [];
      }
    };
    foreach ([
      'store' => $store,
      'numberGeneration' => $number,
      'combatEffectModifier' => $effects,
    ] as $property => $value) {
      (new \ReflectionProperty(
        CombatEngine::class,
        $property
      ))->setValue($engine, $value);
    }

    $engine->startEncounter(4, []);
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
      if (($record['content_id'] ?? '') === 'anticipate_peril') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException(
      'Anticipate Peril contract is unavailable.'
    );
  }

}
