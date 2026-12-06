<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AttackModifierResolverService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandler;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SensoryPerceptionService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class SharedCheckEffectConsumerTest extends UnitTestCase {

  public function testStrikeConsumesCanonicalAttackCheckBonus(): void {
    $lifecycle = $this->oneUseLifecycle('attack');
    $modifiers = $this->modifiers($lifecycle);
    $resolver = new AttackModifierResolverService(
      NULL,
      NULL,
      $modifiers
    );

    $result = $resolver->resolveStrikeContext(
      ['entity_id' => 'attacker'],
      ['entity_id' => 'defender'],
      ['type' => 'melee', 'damage_type' => 'slashing'],
      7
    );

    $this->assertSame(1, $result['attack_bonus_adjustment']);
  }

  public function testSkillIntentConsumesCanonicalSkillCheckBonus(): void {
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $handler,
      'combatEffectModifier'
    ))->setValue(
      $handler,
      $this->modifiers($this->oneUseLifecycle('skill'))
    );
    (new \ReflectionProperty(
      $handler,
      'combatResolutionContractService'
    ))->setValue($handler, new CombatResolutionContractService());
    $method = new \ReflectionMethod(
      $handler,
      'routeSkillIntentExecution'
    );
    $method->setAccessible(TRUE);
    $state = [
      'turn' => ['actions_remaining' => 3],
      'initiative_order' => [[
        'entity_id' => 'actor',
        'name' => 'Actor',
      ]],
    ];
    $dungeon = [];

    $result = $method->invokeArgs(
      $handler,
      [
        'actor',
        [
          'skill_name' => 'Athletics',
          'skill_bonus' => 4,
          'action_cost' => 1,
        ],
        &$state,
        &$dungeon,
      ]
    );

    $this->assertSame(5, $result['result']['skill_bonus']);
  }

  public function testSearchConsumesCanonicalPerceptionBonus(): void {
    $handler = (new \ReflectionClass(
      ExplorationPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $handler,
      'combatEffectModifier'
    ))->setValue(
      $handler,
      $this->modifiers($this->oneUseLifecycle('perception'))
    );
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->willReturn(1);
    (new \ReflectionProperty(
      $handler,
      'numberGenerationService'
    ))->setValue($handler, $numbers);
    $state = [];
    $dungeon = [
      'active_room_id' => 'room',
      'rooms' => [[
        'room_id' => 'room',
        'gameplay_state' => ['search_dc' => 30],
      ]],
      'entities' => [[
        'entity_instance_id' => 'actor',
        'state' => [
          'metadata' => [
            'stats' => ['perception' => 2],
          ],
        ],
      ]],
    ];

    $result = $handler->processSearch(
      'actor',
      [
        'search_mode' => 'passive',
        'perception_bonus' => 2,
      ],
      $state,
      $dungeon,
      0
    );

    $this->assertSame(2, $result['total']);
  }

  public function testUnmaintainedSustainedSpellEndsAndExpiresEffects(): void {
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->expects($this->once())
      ->method('dismissCanonicalSpellEffects')
      ->with($this->arrayHasKey('effect_definition_ids'))
      ->willReturn([
        'participant:ally' => [
          'spell-discern-secrets' => 1,
        ],
      ]);
    (new \ReflectionProperty(
      $handler,
      'encounterActionExecutor'
    ))->setValue($handler, $executor);
    $method = new \ReflectionMethod(
      $handler,
      'expireUnsustainedSpellEffects'
    );
    $method->setAccessible(TRUE);
    $state = [
      'round' => 2,
      'spells' => [
        'sustained' => [
          'caster' => [
            'discern_secrets' => [
              'start_round' => 1,
              'last_sustained_round' => NULL,
              'target_set' => [[
                'scope' => 'participant',
                'id' => 'ally',
              ]],
              'effect_definition_ids' => [
                'spell-discern-secrets',
              ],
            ],
          ],
        ],
      ],
    ];

    $expired = $method->invokeArgs(
      $handler,
      ['caster', &$state]
    );

    $this->assertCount(1, $expired);
    $this->assertSame('not_sustained', $expired[0]['reason']);
    $this->assertSame(
      [],
      $state['spells']['sustained']['caster']
    );
  }

  public function testSeekConsumesCanonicalPerceptionBonus(): void {
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $handler,
      'combatEffectModifier'
    ))->setValue(
      $handler,
      $this->modifiers($this->oneUseLifecycle('perception'))
    );
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->willReturn(10);
    (new \ReflectionProperty(
      $handler,
      'numberGenerationService'
    ))->setValue($handler, $numbers);
    (new \ReflectionProperty(
      $handler,
      'combatCalculator'
    ))->setValue($handler, new CombatCalculator());
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'actor',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'position_q' => 1,
        'position_r' => 0,
      ]],
    ]);
    (new \ReflectionProperty(
      $handler,
      'encounterStore'
    ))->setValue($handler, $store);
    (new \ReflectionProperty(
      $handler,
      'sensoryPerception'
    ))->setValue($handler, new SensoryPerceptionService());
    $method = new \ReflectionMethod(
      $handler,
      'processSeek'
    );
    $method->setAccessible(TRUE);
    $state = [];

    $result = $method->invokeArgs(
      $handler,
      [
        7,
        'actor',
        [
          'perception_bonus' => 2,
          'target_ids' => ['target'],
          'stealth_dcs' => ['target' => 13],
          'sense' => 'vision',
        ],
        &$state,
      ]
    );

    $this->assertSame(
      'success',
      $result['results']['target']['degree']
    );
  }

  public function testSneakRollsOnlyForTriggeredObserversAndAppliesTenFootPenalty(): void {
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'actor',
        'position_q' => 0,
        'position_r' => 0,
        'armor_category' => 'no_armor',
      ], [
        'id' => 2,
        'entity_id' => 'observer',
        'position_q' => 10,
        'position_r' => 0,
      ]],
    ]);
    (new \ReflectionProperty(
      $handler,
      'encounterStore'
    ))->setValue($handler, $store);
    (new \ReflectionProperty(
      $handler,
      'sensoryPerception'
    ))->setValue($handler, new SensoryPerceptionService());
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->once())
      ->method('rollPathfinderDie')
      ->with(20)
      ->willReturn(15);
    (new \ReflectionProperty(
      $handler,
      'numberGenerationService'
    ))->setValue($handler, $number);
    (new \ReflectionProperty(
      $handler,
      'combatCalculator'
    ))->setValue($handler, new CombatCalculator());
    (new \ReflectionProperty(
      $handler,
      'combatResolutionContractService'
    ))->setValue($handler, new CombatResolutionContractService());
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->expects($this->once())
      ->method('processStride')
      ->with(
        7,
        'actor',
        $this->callback(static fn(array $params): bool =>
          (int) ($params['max_distance_ft_override'] ?? 0) === 15
          && $params['to_hex'] === ['q' => 3, 'r' => 0]
        ),
        $this->isType('array'),
        $this->isType('array'),
        42
      )
      ->willReturn([
        'success' => TRUE,
        'mutations' => [[
          'entity_id' => 'actor',
          'type' => 'movement',
        ]],
      ]);
    (new \ReflectionProperty(
      $handler,
      'encounterActionExecutor'
    ))->setValue($handler, $executor);
    $state = [
      'encounter_id' => 7,
      'turn' => ['actions_remaining' => 2],
      'visibility' => [
        'observer' => ['actor' => 'hidden'],
      ],
    ];
    $dungeon = [];
    $method = new \ReflectionMethod(
      $handler,
      'routeSneakIntentExecution'
    );
    $method->setAccessible(TRUE);

    $result = $method->invokeArgs($handler, [
      'actor',
      [
        'observer_ids' => ['observer'],
        'observer_contexts' => [
          'observer' => ['line_of_sight' => TRUE],
        ],
        'perception_dcs' => ['observer' => 14],
        'to_hex' => ['q' => 3, 'r' => 0],
        'speed' => 25,
        'ends_in_cover' => TRUE,
        'stealth_bonus' => 0,
      ],
      &$state,
      &$dungeon,
      42,
    ]);

    $this->assertSame(15, $result['result']['movement_allowance_ft']);
    $this->assertSame(10, $result['result']['movement_penalty_ft']);
    $this->assertSame(
      'success',
      $result['result']['sneak_results']['observer']['degree']
    );
  }

  public function testSneakDoesNotRollWithoutLineOrMovementPerceptionTrigger(): void {
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'actor',
        'position_q' => 0,
        'position_r' => 0,
        'silenced' => TRUE,
        'armor_category' => 'no_armor',
      ], [
        'id' => 2,
        'entity_id' => 'observer',
        'position_q' => 10,
        'position_r' => 0,
      ]],
    ]);
    (new \ReflectionProperty(
      $handler,
      'encounterStore'
    ))->setValue($handler, $store);
    (new \ReflectionProperty(
      $handler,
      'sensoryPerception'
    ))->setValue($handler, new SensoryPerceptionService());
    $number = $this->createMock(NumberGenerationService::class);
    $number->expects($this->never())->method('rollPathfinderDie');
    (new \ReflectionProperty(
      $handler,
      'numberGenerationService'
    ))->setValue($handler, $number);
    (new \ReflectionProperty(
      $handler,
      'combatCalculator'
    ))->setValue($handler, new CombatCalculator());
    (new \ReflectionProperty(
      $handler,
      'combatResolutionContractService'
    ))->setValue($handler, new CombatResolutionContractService());
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->method('processStride')->willReturn([
      'success' => TRUE,
      'mutations' => [],
    ]);
    (new \ReflectionProperty(
      $handler,
      'encounterActionExecutor'
    ))->setValue($handler, $executor);
    $state = [
      'encounter_id' => 7,
      'turn' => ['actions_remaining' => 2],
      'visibility' => [
        'observer' => ['actor' => 'hidden'],
      ],
    ];
    $dungeon = [];
    $method = new \ReflectionMethod(
      $handler,
      'routeSneakIntentExecution'
    );
    $method->setAccessible(TRUE);

    $result = $method->invokeArgs($handler, [
      'actor',
      [
        'observer_ids' => ['observer'],
        'observer_contexts' => [
          'observer' => ['line_of_sight' => FALSE],
        ],
        'to_hex' => ['q' => 3, 'r' => 0],
        'speed' => 25,
        'ends_in_cover' => TRUE,
      ],
      &$state,
      &$dungeon,
      42,
    ]);

    $this->assertSame(
      'no_perception_trigger',
      $result['result']['sneak_results']['observer']['reason']
    );
    $this->assertSame(
      'hidden',
      $result['result']['sneak_results']['observer']['visibility']
    );
  }

  public function testUpliftingOvertureUsesPreparedAidFailureUpgrade(): void {
    $handler = $this->aidHandler(8, 1);
    $state = [
      'turn' => [
        'reaction_available' => TRUE,
      ],
    ];
    $method = new \ReflectionMethod(
      $handler,
      'processAid'
    );
    $method->setAccessible(TRUE);

    $result = $method->invokeArgs(
      $handler,
      [
        'caster',
        'ally',
        [
          'skill_bonus' => 8,
          'proficiency_rank' => 1,
        ],
        &$state,
      ]
    );

    $this->assertSame('success', $result['degree']);
    $this->assertSame(1, $result['aid_bonus']);
    $this->assertFalse(
      $state['turn']['reaction_available']
    );
  }

  public function testUpliftingOvertureLegendaryPreparationAutoCrits(): void {
    $handler = $this->aidHandler(0, 4);
    $state = [
      'turn' => [
        'reaction_available' => TRUE,
      ],
    ];
    $method = new \ReflectionMethod(
      $handler,
      'processAid'
    );
    $method->setAccessible(TRUE);

    $result = $method->invokeArgs(
      $handler,
      [
        'caster',
        'ally',
        [
          'skill_bonus' => 0,
          'proficiency_rank' => 4,
        ],
        &$state,
      ]
    );

    $this->assertSame('critical_success', $result['degree']);
    $this->assertSame(4, $result['aid_bonus']);
  }

  public function testSongOfStrengthFeedsAthleticsCheckAndDefenseDc(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 51,
      'definition_id' => 'spell-song-of-strength-athletics',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['athletics'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ], [
      'id' => 52,
      'definition_id' => 'spell-song-of-strength-athletics-dc',
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => ['skill:athletics_dc'],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $handler,
      'combatEffectModifier'
    ))->setValue(
      $handler,
      $this->modifiers($lifecycle)
    );
    $check = new \ReflectionMethod(
      $handler,
      'resolveSharedSkillCheckBonus'
    );
    $dc = new \ReflectionMethod(
      $handler,
      'resolveSharedSkillDcBonus'
    );
    $check->setAccessible(TRUE);
    $dc->setAccessible(TRUE);

    $this->assertSame(
      1,
      $check->invoke($handler, 'caster', 'athletics')
    );
    $this->assertSame(
      1,
      $dc->invoke($handler, 'defender', 'athletics', 'caster')
    );
  }

  public function testConditionFloorRestoresFrightenedBeforeAuraExpiry(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 53,
      'definition_id' => 'spell-dirge-of-doom',
      'value_payload' => [
        'kind' => 'condition_floor',
        'condition' => 'frightened',
        'minimum' => 1,
      ],
    ]]);
    $condition_manager = $this->createMock(
      \Drupal\dungeoncrawler_content\Service\ConditionManager::class
    );
    $condition_manager->method('getConditionValue')
      ->willReturn(0);
    $condition_manager->expects($this->once())
      ->method('applyCondition')
      ->with(2, 'frightened', 1);
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $handler,
      'combatEffectModifier'
    ))->setValue($handler, $this->modifiers($lifecycle));
    (new \ReflectionProperty(
      $handler,
      'conditionManager'
    ))->setValue($handler, $condition_manager);
    $method = new \ReflectionMethod(
      $handler,
      'applyActiveConditionFloors'
    );
    $method->setAccessible(TRUE);

    $method->invoke($handler, 2, 'defender', 9);
  }

  private function oneUseLifecycle(
    string $stat
  ): EffectLifecycleService {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 41,
      'definition_id' => 'spell-guidance-bonus',
      'application_policy' => [
        'consume_on_use' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'modifier_effect',
        'stats' => [$stat],
        'value' => 1,
        'modifier_type' => 'status',
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(41)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    return $lifecycle;
  }

  private function modifiers(
    EffectLifecycleService $lifecycle
  ): CombatEffectModifierService {
    return new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
  }

  private function aidHandler(
    int $roll,
    int $proficiency_rank
  ): EncounterPhaseHandler {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')->willReturn([[
      'id' => 42,
      'source_id' => 'caster',
      'definition_id' => 'spell-uplifting-overture',
      'application_policy' => [
        'consume_on_use' => TRUE,
      ],
      'value_payload' => [
        'kind' => 'aid_preparation',
        'skill' => 'skill',
        'failure_becomes_success' => TRUE,
        'legendary_critical_success' => TRUE,
      ],
    ]]);
    $lifecycle->expects($this->once())
      ->method('consumeTargetEffect')
      ->with(42)
      ->willReturn(['expired' => 1, 'follow_ups' => []]);
    $modifier = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->willReturn($roll);
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(
      $handler,
      'combatEffectModifier'
    ))->setValue($handler, $modifier);
    (new \ReflectionProperty(
      $handler,
      'numberGenerationService'
    ))->setValue($handler, $numbers);
    (new \ReflectionProperty(
      $handler,
      'combatCalculator'
    ))->setValue($handler, new CombatCalculator());
    return $handler;
  }

}
