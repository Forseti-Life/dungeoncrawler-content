<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandler;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group spell_effect
 */
class AgitateExecutionTest extends UnitTestCase {

  /**
   * @dataProvider saveProvider
   */
  public function testWillDegreeControlsConditionDuration(
    int $roll,
    string $degree,
    int $rounds
  ): void {
    $result = $this->resolver($roll)->resolveBatch(
      9,
      'caster',
      ['target'],
      $this->spell(),
      2,
      15,
      0,
      2
    );
    $condition = array_values(array_filter(
      $result['target_results'][0]['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ))[0];

    $this->assertSame($degree, $result['target_results'][0]['degree']);
    $this->assertSame($rounds, $condition['value']);
    $this->assertSame(2, $condition['value_payload']['cast_rank']);
  }

  public static function saveProvider(): array {
    return [
      'success' => [15, 'success', 1],
      'failure' => [10, 'failure', 2],
      'critical failure' => [1, 'critical_failure', 4],
    ];
  }

  public function testNoQualifyingMoveDealsScaledNonlethalDamage(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'definition_id' => 'spell:agitate',
      'value_payload' => [
        'kind' => 'end_turn_movement_requirement',
        'movement_actions' => ['stride', 'fly', 'swim'],
        'damage_formula' => '2d8',
        'damage_type' => 'mental',
        'nonlethal' => TRUE,
        'base_rank' => 1,
        'heightened_step_ranks' => 1,
        'heightened_dice' => 2,
        'cast_rank' => 2,
        'source_action_id' => 'spell:agitate',
      ],
    ]]);
    $numbers = new NumberGenerationService();
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService($numbers, new CombatCalculator())
    );
    $hp = $this->createMock(HPManager::class);
    $hp->expects($this->once())
      ->method('applyDamage')
      ->with(
        5,
        $this->greaterThanOrEqual(4),
        'mental',
        $this->isType('array'),
        9,
        TRUE,
        FALSE
      )
      ->willReturn(['final_damage' => 4]);
    $roller = $this->createMock(NumberGenerationService::class);
    $roller->expects($this->exactly(4))
      ->method('rollPathfinderDie')
      ->with(8)
      ->willReturn(2);
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      EncounterPhaseHandler::class,
      'combatEffectModifier'
    ))->setValue($handler, $effects);
    (new \ReflectionProperty(
      EncounterPhaseHandler::class,
      'hpManager'
    ))->setValue($handler, $hp);
    (new \ReflectionProperty(
      EncounterPhaseHandler::class,
      'numberGenerationService'
    ))->setValue($handler, $roller);
    $method = new \ReflectionMethod(
      EncounterPhaseHandler::class,
      'applyEndTurnMovementRequirements'
    );

    $game_state = ['turn' => ['movement_actions' => []]];
    $first = [
      5,
      'target',
      9,
      &$game_state,
    ];
    $results = $method->invokeArgs($handler, $first);
    $this->assertCount(1, $results);

    $game_state['turn']['movement_actions']['target'] = [
      'stride' => TRUE,
    ];
    $second = [
      5,
      'target',
      9,
      &$game_state,
    ];
    $this->assertSame([], $method->invokeArgs($handler, $second));
  }

  private function resolver(int $roll): SpellEffectResolverService {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target","will_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn($roll);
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
      if (($record['content_id'] ?? '') === 'agitate') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException('Agitate contract is unavailable.');
  }

}
