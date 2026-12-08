<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectInstanceService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\dungeoncrawler_content\Service\UnifiedStateEffectEngine;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group spell_effect
 */
class UnimpededStrideExecutionTest extends UnitTestCase {

  public function testCastBindsRankedEscapeAndSingleStrideMovement(): void {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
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
      'cleric',
      ['cleric'],
      [
        'id' => 'unimpeded-stride',
        'name' => 'Unimpeded Stride',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'condition_remove',
          'target_scopes' => ['participant'],
          'condition' => 'grabbed',
          'maximum_source_rank_formula' => 'cast_rank',
        ], [
          'kind' => 'condition_remove',
          'target_scopes' => ['participant'],
          'condition' => 'immobilized',
          'maximum_source_rank_formula' => 'cast_rank',
        ], [
          'kind' => 'movement',
          'target_scopes' => ['participant'],
          'movement_type' => 'land',
          'use_actor_speed_as_max_distance' => TRUE,
          'ignore_difficult_terrain' => TRUE,
          'ignore_speed_penalties' => TRUE,
        ]],
      ],
      3,
      15,
      0,
      1,
      NULL,
      NULL,
      ['destination_hex' => ['q' => 3, 'r' => -1]]
    );

    $mutations = $result['target_results'][0]['mutations'];
    $this->assertSame(3, $mutations[0]['maximum_source_rank']);
    $this->assertSame(3, $mutations[1]['maximum_source_rank']);
    $this->assertSame(
      ['q' => 3, 'r' => -1],
      $mutations[2]['to']
    );
    $this->assertTrue(
      $mutations[2]['ignore_difficult_terrain']
    );
    $this->assertTrue(
      $mutations[2]['ignore_speed_penalties']
    );
  }

  public function testRankBoundedRemovalRejectsHigherLevelEffect(): void {
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->willReturn([[
      'id' => 90,
      'condition_type' => 'immobilized',
    ]]);
    $conditions->expects($this->never())
      ->method('removeCondition');
    $effects = $this->createMock(EffectInstanceService::class);
    $effects->method('listActiveTargetEffectInstances')->willReturn([[
      'id' => 91,
      'definition_id' => 'immobilized',
      'value_payload' => [
        'source_is_magical' => TRUE,
        'source_rank' => 4,
      ],
    ]]);
    $effects->expects($this->never())
      ->method('cancelTargetEffectInstance');
    $engine = new UnifiedStateEffectEngine(
      new CombatResolutionContractService(),
      $conditions,
      $effects
    );

    $result = $engine->applyConditionMutation(
      22,
      [
        'kind' => 'condition_remove',
        'condition' => 'immobilized',
        'maximum_source_rank' => 3,
      ],
      [
        'encounter_id' => 9,
        'target' => [
          'scope' => 'participant',
          'id' => 'cleric',
          'participant_id' => 22,
        ],
      ]
    );

    $this->assertSame(0, $result['removed']);
  }

  public function testRankBoundedRemovalExpiresEligibleMagicalEffect(): void {
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->willReturn([[
      'id' => 90,
      'condition_type' => 'grabbed',
    ]]);
    $conditions->expects($this->once())
      ->method('removeCondition')
      ->with(22, 90, 9);
    $effects = $this->createMock(EffectInstanceService::class);
    $effects->method('listActiveTargetEffectInstances')->willReturn([[
      'id' => 91,
      'definition_id' => 'grabbed',
      'value_payload' => [
        'source_is_magical' => TRUE,
        'source_rank' => 3,
      ],
    ]]);
    $effects->expects($this->once())
      ->method('cancelTargetEffectInstance')
      ->with(91);
    $engine = new UnifiedStateEffectEngine(
      new CombatResolutionContractService(),
      $conditions,
      $effects
    );

    $result = $engine->applyConditionMutation(
      22,
      [
        'kind' => 'condition_remove',
        'condition' => 'grabbed',
        'maximum_source_rank' => 3,
      ],
      [
        'encounter_id' => 9,
        'target' => [
          'scope' => 'participant',
          'id' => 'cleric',
          'participant_id' => 22,
        ],
      ]
    );

    $this->assertSame(1, $result['removed']);
  }

}
