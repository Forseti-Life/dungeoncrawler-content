<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartATrait;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartBTrait;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\ReactionWindowService;
use Drupal\dungeoncrawler_content\Service\UnifiedReactionEngine;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies Fighter structured proficiency and specialization in strike setup.
 *
 * @group dungeoncrawler_content
 * @group leveling
 */
class FighterCombatProgressionTest extends UnitTestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testStrikeUsesStoredFighterRankAndWeaponSpecialization(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      public array $state = [];

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $resolver->state = [
      'basicInfo' => ['level' => 7, 'class' => 'fighter'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'master'],
      'features' => [
        'classFeatures' => [['id' => 'weapon-specialization']],
      ],
    ];

    $weapon = $resolver->resolveWeapon(
      'fighter-runtime',
      ['weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );

    $this->assertSame('master', $weapon['proficiency_rank'] ?? NULL);
    $this->assertSame(17, $weapon['attack_bonus']);
    $this->assertSame(3, $weapon['weapon_specialization_damage']);
    $this->assertSame('1d8+7', $weapon['damage_dice']);
  }

  public function testGreaterWeaponSpecializationUsesFullRankDamage(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      public array $state = [];

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $resolver->state = [
      'basicInfo' => ['level' => 19, 'class' => 'fighter'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'legendary'],
      'features' => [
        'classFeatures' => [
          ['id' => 'weapon-specialization'],
          ['id' => 'greater-weapon-specialization'],
        ],
      ],
    ];

    $weapon = $resolver->resolveWeapon(
      'fighter-runtime',
      ['weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'fighter-runtime']]],
      12
    );

    $this->assertSame(8, $weapon['weapon_specialization_damage']);
    $this->assertSame('1d8+12', $weapon['damage_dice']);
  }

  public function testPowerAttackBuildsPressAndFlourishContractFields(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      public array $state = [];

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $resolver->state = [
      'basicInfo' => ['level' => 10, 'class' => 'fighter'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'master'],
      'features' => ['classFeatures' => [['id' => 'weapon-specialization']]],
    ];

    $weapon = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'power-attack', 'weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'fighter-runtime']]],
      12
    );

    $this->assertSame(2, $weapon['action_cost']);
    $this->assertSame(2, $weapon['map_attack_count']);
    $this->assertContains('Flourish', $weapon['action_traits']);
    $this->assertSame('3d8+7', $weapon['damage_dice']);
  }

  public function testExactingStrikeBuildsPressMapContractFields(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      public array $state = [];

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $resolver->state = [
      'basicInfo' => ['level' => 5, 'class' => 'fighter'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'expert'],
    ];

    $weapon = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'exacting-strike', 'weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'fighter-runtime']]],
      12
    );

    $this->assertContains('Press', $weapon['action_traits']);
    $this->assertSame(2, $weapon['map_attack_count']);
    $this->assertTrue($weapon['on_failure_do_not_increase_map']);
  }

  public function testPointBlankStanceChangesResolvedRangedStrikeFields(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['level' => 1, 'class' => 'fighter'],
          'abilities' => ['strength' => 16, 'dexterity' => 14],
          'class_proficiencies' => ['martial_weapons' => 'expert'],
          'stance_state' => [
            'active_stances' => [[
              'stance_id' => 'point-blank-shot',
              'entered_round' => 1,
            ]],
          ],
        ];
      }
    };
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];

    $longbow = $resolver->resolveWeapon(
      'fighter-runtime',
      [
        'weapon' => ['weapon_id' => 'longbow'],
        'target_distance_ft' => 20,
      ],
      $dungeon,
      12
    );
    $shortbow = $resolver->resolveWeapon(
      'fighter-runtime',
      [
        'weapon' => ['weapon_id' => 'shortbow'],
        'target_distance_ft' => 60,
      ],
      $dungeon,
      12
    );

    $this->assertSame(0, $longbow['circumstance_attack_penalty']);
    $this->assertTrue($longbow['point_blank_ignored_volley_penalty']);
    $this->assertSame('1d6+2', $shortbow['damage_dice']);
    $this->assertTrue($shortbow['point_blank_shot_active']);
  }

  public function testSnaggingStrikeRequiresTwoHandMeleeWeapon(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['level' => 1, 'class' => 'fighter'],
          'abilities' => ['strength' => 16],
          'class_proficiencies' => ['simple_weapons' => 'expert'],
        ];
      }
    };
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];

    $valid = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'snagging-strike', 'weapon' => ['weapon_id' => 'staff']],
      $dungeon,
      12
    );
    $invalid = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'snagging-strike', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );

    $this->assertSame('staff', $valid['weapon_id']);
    $this->assertStringContainsString('two-hand', $invalid['error']);
  }

  public function testReactiveStrikeRequiresExplicitRuntimeFeature(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('hasReactiveStrike');

    $explicit = ['entity_ref' => json_encode([
      'class' => 'fighter',
      'features' => [
        'classFeatures' => [['id' => 'reactive-strike']],
      ],
    ])];
    $implicit = ['entity_ref' => json_encode(['class' => 'fighter'])];

    $this->assertTrue($method->invoke($service, $explicit));
    $this->assertFalse($method->invoke($service, $implicit));
  }

  public function testReactiveStrikeTriggerContractIncludesRangedAndExcludesConcentrate(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('resolveReactiveStrikeTriggers');

    $this->assertSame(
      ['manipulate'],
      $method->invoke($service, ['type' => 'interact'], ['manipulate'])
    );
    $this->assertSame(
      ['move'],
      $method->invoke($service, ['type' => 'stride'], ['move'])
    );
    $this->assertSame(
      ['ranged_attack'],
      $method->invoke(
        $service,
        ['type' => 'strike', 'attack_type' => 'ranged'],
        []
      )
    );
    $this->assertSame(
      [],
      $method->invoke($service, ['type' => 'seek'], ['concentrate'])
    );
  }

  public function testReactiveShieldMatchesAHitBeforeFinalDamage(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('featReactionTriggerMatches');
    $reactor = [
      'id' => 7,
      'entity_ref' => json_encode([
        'shield' => ['ac_bonus' => 2, 'hardness' => 5, 'hp' => 20, 'bt' => 10],
      ]),
    ];

    $this->assertTrue($method->invoke(
      $service,
      [
        'id' => 'reactive-shield',
        'trigger' => 'enemy_hits_with_melee_strike',
      ],
      [
        'type' => 'strike',
        'attack_type' => 'melee',
        'target_id' => 7,
        'degree' => 'success',
      ],
      $reactor,
      9,
      ['participants' => []]
    ));
  }

  public function testReactiveShieldRecomputesCriticalAndNormalHitDamage(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('resolveIncomingAttackDefenseAdjustment');

    $normal = $method->invoke($service, [
      'degree' => 'success',
      'total' => 15,
      'target_ac' => 14,
      'roll' => 10,
      'damage' => 8,
    ], 2);
    $critical = $method->invoke($service, [
      'degree' => 'critical_success',
      'total' => 24,
      'target_ac' => 14,
      'roll' => 15,
      'damage' => 10,
    ], 2);

    $this->assertSame('failure', $normal['adjusted_degree']);
    $this->assertSame(8, $normal['damage_restored']);
    $this->assertSame('success', $critical['adjusted_degree']);
    $this->assertSame(5, $critical['damage_restored']);
  }

  public function testDirectShieldBlockUsesCanonicalReactionDamage(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 10,
        'entity_id' => 'fighter-runtime',
        'entity_ref' => json_encode([
          'shield_raised' => TRUE,
          'shield' => ['ac_bonus' => 2, 'hardness' => 5, 'hp' => 20, 'bt' => 10],
          'features' => [
            'classFeatures' => [['id' => 'shield-block']],
          ],
        ]),
      ]],
    ]);
    $reaction_handler = $this->createMock(ReactionHandler::class);
    $reaction_handler->expects($this->once())
      ->method('executeReaction')
      ->with(
        10,
        'shield_block',
        $this->callback(static fn(array $trigger): bool =>
          (int) ($trigger['incoming_damage'] ?? 0) === 12
          && (string) ($trigger['damage_type'] ?? '') === 'physical'
        ),
        44
      )
      ->willReturn([
        'type' => 'shield_block',
        'damage_blocked' => 5,
        'damage_to_participant' => 7,
        'damage_to_shield' => 7,
        'shield_broke' => FALSE,
      ]);
    $contracts = $this->createMock(CombatResolutionContractService::class);
    $contracts->method('buildCombatExecutionRequest')->willReturn([
      'schema_version' => CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
    ]);
    $contracts->method('buildResolutionEnvelope')->willReturn([
      'schema_version' => CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
    ]);
    $reaction_engine = $this->createMock(UnifiedReactionEngine::class);
    $reaction_engine->method('buildReactionResolutionPacket')->willReturn([
      'schema_version' => 'reaction-resolution-v1',
    ]);
    $reaction_window = new ReactionWindowService(
      NULL,
      $reaction_handler
    );
    $handler = new class($encounter_store, $reaction_window, $contracts, $reaction_engine) {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        routeShieldBlockIntentExecution as public useShieldBlock;
      }

      public function __construct(
        public CombatEncounterStore $encounterStore,
        public ReactionWindowService $reactionWindow,
        public CombatResolutionContractService $combatResolutionContractService,
        public UnifiedReactionEngine $unifiedReactionEngine,
      ) {}

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }

      protected function findHeldShield(array $entity_data): ?array {
        return $entity_data['shield'] ?? NULL;
      }
    };
    $state = ['turn' => ['reaction_available' => TRUE], 'round' => 1];

    $result = $handler->useShieldBlock(
      44,
      'fighter-runtime',
      'attacker',
      ['incoming_damage' => 12, 'damage_type' => 'physical'],
      $state
    );

    $this->assertSame(7, $result['result']['entity_damage']);
    $this->assertSame(7, $result['result']['shield_damage']);
    $this->assertFalse($state['turn']['reaction_available']);
  }

  public function testReactionHandlerConsumesCanonicalFeatReactionActions(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $participant = ['entity_ref' => json_encode([
      'features' => [
        'featEffects' => [
          'available_actions' => [
            'at_will' => [
              [
                'id' => 'dueling-riposte',
                'action_cost' => 'reaction',
                'activity' => 'strike_or_disarm',
                'trigger' => 'creature_in_reach_critically_fails_melee_strike_against_you',
              ],
              ['id' => 'power-attack', 'action_cost' => 2],
            ],
          ],
        ],
      ],
    ])];

    $reactions = $service->resolveFeatReactionActions($participant);

    $this->assertCount(1, $reactions);
    $this->assertSame('dueling-riposte', $reactions[0]['id']);
  }

  public function testReactionHandlerMatchesRiposteAndDeflectionContracts(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('featReactionTriggerMatches');
    $reactor = [
      'id' => 7,
      'name' => 'Fighter',
      'team' => 'party',
      'position_h3' => '8e754e64992d6df',
      'entity_ref' => json_encode([
        'active_defense_bonuses' => [['source' => 'dueling-parry']],
      ]),
    ];
    $encounter = ['participants' => [
      $reactor,
      ['id' => 8, 'name' => 'Ally', 'team' => 'party', 'position_h3' => '8e754e64992d6df'],
      ['id' => 9, 'name' => 'Foe', 'team' => 'enemy', 'position_h3' => '8e754e64992d6df'],
    ]];

    $riposte = [
      'id' => 'dueling-riposte',
      'trigger' => 'creature_in_reach_critically_fails_melee_strike_against_you',
    ];
    $this->assertTrue($method->invoke(
      $service,
      $riposte,
      ['target_id' => 7, 'degree' => 'critical_failure'],
      $reactor,
      9,
      $encounter
    ));

    $deflection = [
      'id' => 'guardian-s-deflection',
      'trigger' => 'ally_in_reach_hit_by_attack',
    ];
    $this->assertTrue($method->invoke(
      $service,
      $deflection,
      ['target_id' => 8, 'degree' => 'success'],
      $reactor,
      9,
      $encounter
    ));

    $reflection = [
      'id' => 'mirror-shield',
      'trigger' => 'opponent_critically_fails_spell_attack_vs_your_ac',
    ];
    $reactor['entity_ref'] = json_encode(['shield_raised' => TRUE]);
    $this->assertTrue($method->invoke(
      $service,
      $reflection,
      [
        'type' => 'spell_attack',
        'target_id' => 7,
        'degree' => 'critical_failure',
      ],
      $reactor,
      9,
      $encounter
    ));

    $no_escape = [
      'id' => 'no-escape',
      'trigger' => 'adjacent_enemy_moves_away',
    ];
    $this->assertTrue($method->invoke(
      $service,
      $no_escape,
      ['type' => 'move', 'target_id' => 9, 'degree' => 'success'],
      $reactor,
      9,
      $encounter
    ));
    $wounded_rage = [
      'id' => 'wounded-rage',
      'trigger' => 'you_take_damage',
    ];
    $this->assertTrue($method->invoke(
      $service,
      $wounded_rage,
      ['type' => 'damage', 'target_id' => 7, 'degree' => 'success'],
      $reactor,
      9,
      $encounter
    ));
    $cleave = [
      'id' => 'cleave',
      'trigger' => 'you_kill_or_critically_hit_a_foe',
    ];
    $this->assertTrue($method->invoke(
      $service,
      $cleave,
      ['type' => 'strike', 'target_id' => 9, 'degree' => 'critical_success'],
      $reactor,
      7,
      $encounter
    ));
    $reactor['entity_ref'] = json_encode([
      'rage_state' => ['active' => TRUE, 'come_and_get_me' => TRUE],
    ]);
    $vengeful = [
      'id' => 'vengeful-strike',
      'trigger' => 'creature_in_reach_succeeds_or_crits_against_you',
    ];
    $this->assertTrue($method->invoke(
      $service,
      $vengeful,
      ['type' => 'strike', 'target_id' => 7, 'degree' => 'success'],
      $reactor,
      9,
      $encounter
    ));
  }

  public function testReadyRejectsPressAction(): void {
    $handler = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        routeReadyIntentExecution as public readyAction;
      }
    };
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 0]];

    $response = $handler->readyAction(
      'fighter-runtime',
      ['ready_action' => 'exacting-strike', 'ready_trigger' => 'A foe moves.'],
      $state
    );

    $this->assertSame(
      'Press actions cannot be Readied.',
      $response['abort_response']['result']['error'] ?? NULL
    );
    $this->assertSame(3, $state['turn']['actions_remaining']);
  }

  public function testGenericFeatRouteEnforcesPressBeforeFirstAttack(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('test-press')->willReturn([
      'id' => 'test-press',
      'traits' => ['Press'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $handler = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'test-press']]]];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 0], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];

    $response = $handler->useFeat(
      'fighter-runtime',
      ['feat_id' => 'test-press'],
      $state,
      $dungeon,
      12
    );

    $this->assertSame(
      'Press actions require a prior attack this turn.',
      $response['abort_response']['result']['error'] ?? NULL
    );
    $this->assertSame(3, $state['turn']['actions_remaining']);
  }

  public function testPowerAttackRoutesOwnedFeatThroughStrikeExecutor(): void {
    $handler = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'features' => [
            'feats' => [['id' => 'power-attack']],
          ],
        ];
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return [
          'strike' => TRUE,
          'feat_id' => $params['feat_id'] ?? NULL,
          'target_id' => $target_id,
        ];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];

    $response = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'power-attack',
        'encounter_id' => 44,
        'target_id' => 'enemy',
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($response['result']['strike'] ?? FALSE);
    $this->assertSame('power-attack', $response['result']['feat_id']);
    $this->assertSame(1, $state['turn']['actions_remaining']);
  }

  public function testSnaggingStrikeAppliesFlatFootedAfterDamagingStrike(): void {
    $condition_manager = $this->createMock(ConditionManager::class);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [['id' => 99, 'entity_id' => 'enemy']],
    ]);

    $effect_application = new class {
      public array $batches = [];
      public function applyParticipantMutationBatch(
        int $encounter_id,
        string $source,
        array $targets,
        string $action_id
      ): array {
        $this->batches[] = $targets;
        return ['target_results' => []];
      }
    };
    $handler = new class(
      $condition_manager,
      $encounter_store,
      $effect_application
    ) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public function __construct(
        public ConditionManager $conditionManager,
        public CombatEncounterStore $encounterStore,
        public object $encounterActionExecutor,
      ) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'features' => [
            'feats' => [['id' => 'snagging-strike']],
          ],
        ];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $entity_id === 'enemy' ? ['id' => 99, 'entity_id' => 'enemy'] : NULL;
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return [
          'strike' => TRUE,
          'degree' => 'success',
          'damage' => 5,
          'feat_id' => $params['feat_id'] ?? NULL,
        ];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'snagging-strike',
        'encounter_id' => 44,
        'target_id' => 'enemy',
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($response['result']['strike'] ?? FALSE);
    $this->assertSame(
      'flat_footed',
      $effect_application->batches[0][0]['mutations'][0]['condition']
    );
    $this->assertSame(2, $state['turn']['actions_remaining']);
  }

  public function testCombatGrabRoutesThroughSharedStrikeConditionConsumer(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('combat-grab')->willReturn([
      'id' => 'combat-grab',
      'traits' => ['Press'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);

    $condition_manager = $this->createMock(ConditionManager::class);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}'],
        ['id' => 99, 'entity_id' => 'enemy'],
      ],
    ]);

    $effect_application = new class {
      public array $batches = [];
      public function applyParticipantMutationBatch(
        int $encounter_id,
        string $source,
        array $targets,
        string $action_id
      ): array {
        $this->batches[] = $targets;
        return ['target_results' => []];
      }
    };
    $handler = new class(
      $condition_manager,
      $encounter_store,
      $effect_application
    ) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public function __construct(
        public ConditionManager $conditionManager,
        public CombatEncounterStore $encounterStore,
        public object $encounterActionExecutor,
      ) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'combat-grab']]]];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return [
          'strike' => TRUE,
          'degree' => 'success',
          'damage' => 4,
          'feat_id' => $params['feat_id'] ?? NULL,
        ];
      }
    };
    $state = [
      'turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 1],
      'round' => 1,
    ];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      ['feat_id' => 'combat-grab', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($response['result']['strike'] ?? FALSE);
    $this->assertSame('grabbed', $response['result']['shared_effects'][0]['condition'] ?? NULL);
    $this->assertSame(
      'grabbed',
      $effect_application->batches[0][0]['mutations'][0]['condition']
    );
    $this->assertSame(2, $state['turn']['actions_remaining']);
  }

  public function testPositioningAssaultReusesShoveWithStrikeDegreeWithoutExtraAction(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('positioning-assault')->willReturn([
      'id' => 'positioning-assault',
      'traits' => ['Flourish'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}'],
        ['id' => 99, 'entity_id' => 'enemy'],
      ],
    ]);

    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public array $shoveParams = [];

      public function __construct(public CombatEncounterStore $encounterStore) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'positioning-assault']]]];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return ['strike' => TRUE, 'degree' => 'critical_success', 'damage' => 8];
      }

      protected function routeShoveIntentExecution(
        ?int $encounter_id,
        ?string $actor_id,
        ?string $target_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        int $campaign_id
      ): array {
        $this->shoveParams = $params;
        return ['result' => ['degree' => $params['forced_degree'], 'push_ft' => $params['push_critical_ft']]];
      }
    };
    $state = [
      'turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 0],
      'round' => 1,
    ];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      ['feat_id' => 'positioning-assault', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );

    $this->assertSame('critical_success', $handler->shoveParams['forced_degree']);
    $this->assertTrue($handler->shoveParams['does_not_consume_action']);
    $this->assertSame(5, $handler->shoveParams['push_critical_ft']);
    $this->assertSame(1, $state['turn']['actions_remaining']);
    $this->assertSame('critical_success', $response['result']['followup_result']['result']['degree']);
  }

  public function testImprovedKnockdownMergesIntoCanonicalKnockdownAction(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        resolveClassFeatAction as public action;
      }
    };
    $state = [
      'features' => [
        'featEffects' => [
          'feat_overrides' => [
            'improved-knockdown' => [
              'modifies' => 'knockdown',
              'action_cost' => 1,
              'followup_forced_degree' => 'critical_success',
              'followup_consumes_action' => FALSE,
            ],
          ],
        ],
      ],
    ];

    $action = $resolver->action('knockdown', $state);

    $this->assertSame(1, $action['action_cost']);
    $this->assertSame('critical_success', $action['followup_forced_degree']);
    $this->assertFalse($action['followup_consumes_action']);
  }

  public function testPowerfulShoveUsesSharedSizeAndStrengthCollisionRules(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        isShoveSizeAllowed as public sizeAllowed;
        resolveShoveCollisionDamage as public collisionDamage;
      }
    };
    $medium_actor = ['entity_ref' => json_encode([
      'size' => 'medium',
      'abilities' => ['strength' => 18],
    ])];

    $this->assertTrue($resolver->sizeAllowed(
      $medium_actor,
      ['entity_ref' => json_encode(['size' => 'huge'])],
      2
    ));
    $this->assertFalse($resolver->sizeAllowed(
      $medium_actor,
      ['entity_ref' => json_encode(['size' => 'gargantuan'])],
      2
    ));
    $this->assertSame(4, $resolver->collisionDamage($medium_actor));
  }

  public function testSharedStrikeDamageContractsProjectDamageModesAndScaling(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      public array $state = [
        'basicInfo' => ['level' => 12, 'class' => 'fighter'],
        'abilities' => ['strength' => 16],
      ];

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];

    $advantageous = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'advantageous-assault', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame(1, $advantageous['circumstance_damage_bonus']);
    $this->assertSame('weapon_dice_count', $advantageous['on_failure_damage_mode']);

    $certain = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'certain-strike', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame('fixed_addends', $certain['on_failure_damage_mode']);

    $brutal = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'brutal-finish', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame('2d8+3', $brutal['damage_dice']);
    $this->assertSame('one_weapon_die', $brutal['on_failure_damage_mode']);
    $this->assertTrue($brutal['ends_turn']);

    $resolver->state['basicInfo']['level'] = 18;
    $legendary = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'brutal-finish', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame('3d8+3', $legendary['damage_dice']);

    $aim = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'incredible-aim', 'weapon' => ['weapon_id' => 'longbow']],
      $dungeon,
      12
    );
    $normal = $resolver->resolveWeapon(
      'fighter-runtime',
      ['weapon' => ['weapon_id' => 'longbow']],
      $dungeon,
      12
    );
    $this->assertTrue($aim['ignore_concealed']);
    $this->assertSame(2, $aim['attack_bonus'] - $normal['attack_bonus']);

    $ricochet = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'incredible-ricochet', 'weapon' => ['weapon_id' => 'longbow']],
      $dungeon,
      12
    );
    $this->assertTrue($ricochet['ignore_concealed']);
    $this->assertTrue($ricochet['ignore_cover']);

    $lunge = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'lunge', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame(5, $lunge['reach_bonus_ft']);

    $dual = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'dual-handed-assault', 'weapon' => ['weapon_id' => 'staff']],
      $dungeon,
      12
    );
    $this->assertStringStartsWith('1d8', $dual['damage_dice']);
    $this->assertSame(1, $dual['circumstance_damage_bonus']);

    $resolver->state['features']['featEffects']['feat_overrides'] = [
      'furious-focus' => ['modifies' => 'power-attack', 'map_attack_count' => 1],
      'agile-grace' => ['modifies' => 'strike', 'agile_map_penalties' => [1 => 0, 2 => -3, 3 => -6]],
      'savage-critical' => [
        'modifies' => 'strike',
        'natural_19_critical_on_success' => TRUE,
        'requires_proficiency_rank' => 'legendary',
      ],
    ];
    $focused = $resolver->resolveWeapon(
      'fighter-runtime',
      ['feat_id' => 'power-attack', 'weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame(1, $focused['map_attack_count']);
    $this->assertSame(-3, $focused['agile_map_penalties'][2]);
    $this->assertTrue($focused['natural_19_critical_on_success']);
    $resolver->state['features']['featEffects']['feat_overrides']['fearsome-brute'] = [
      'modifies' => 'strike',
      'frightened_damage_multiplier' => 2,
      'frightened_damage_multiplier_master_intimidation' => 3,
    ];
    $resolver->state['skills'] = ['Intimidation' => 'master'];
    $fearsome = $resolver->resolveWeapon(
      'fighter-runtime',
      ['weapon' => ['weapon_id' => 'longsword']],
      $dungeon,
      12
    );
    $this->assertSame(3, $fearsome['frightened_damage_multiplier']);
  }

  public function testIncredibleRicochetRequiresPriorTargetAttackThisTurn(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('incredible-ricochet')->willReturn([
      'id' => 'incredible-ricochet',
      'traits' => ['Press', 'Concentrate'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}']],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'incredible-ricochet']]]];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return ['strike' => TRUE, 'degree' => 'success'];
      }
    };
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 1], 'round' => 1];
    $blocked = $handler->useFeat(
      'fighter-runtime',
      ['feat_id' => 'incredible-ricochet', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );
    $this->assertStringContainsString('earlier this turn', $blocked['abort_response']['result']['error'] ?? '');

    $state['turn']['attacked_target_ids'] = ['enemy'];
    $allowed = $handler->useFeat(
      'fighter-runtime',
      ['feat_id' => 'incredible-ricochet', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );
    $this->assertTrue($allowed['result']['strike'] ?? FALSE);
    $this->assertSame(2, $state['turn']['actions_remaining']);
  }

  public function testDoubleShotExecutesCompoundStrikeAtSharedMapAndActionCost(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('double-shot')->willReturn([
      'id' => 'double-shot',
      'traits' => ['Flourish'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}', 'attacks_this_turn' => 1],
      ],
    ]);

    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public array $strikeParams = [];

      public function __construct(public CombatEncounterStore $encounterStore) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'double-shot']]]];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        $this->strikeParams[] = $params;
        return ['strike' => TRUE, 'target_id' => $target_id, 'degree' => 'success'];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 1], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'double-shot',
        'encounter_id' => 44,
        'target_ids' => ['enemy-a', 'enemy-b'],
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertCount(2, $response['result']['strikes']);
    $this->assertCount(2, $handler->strikeParams);
    $this->assertSame(-2, $handler->strikeParams[0]['attack_bonus_adjustment']);
    $this->assertSame(2, $handler->strikeParams[0]['weapon']['map_attack_number']);
    $this->assertFalse($handler->strikeParams[0]['suppress_action_trait_policy']);
    $this->assertTrue($handler->strikeParams[1]['suppress_action_trait_policy']);
    $this->assertSame(1, $state['turn']['actions_remaining']);
  }

  public function testImpossibleVolleyReusesOneCompoundDamageRoll(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('impossible-volley')->willReturn([
      'id' => 'impossible-volley',
      'traits' => ['Flourish', 'Open'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}', 'attacks_this_turn' => 0],
        ['id' => 88, 'entity_id' => 'enemy-a'],
        ['id' => 99, 'entity_id' => 'enemy-b'],
      ],
    ]);
    $effect_application = new class {
      public array $batches = [];
      public function applyDamageBatch(
        int $encounter_id,
        string $source,
        array $damage_by_target,
        string $action_id
      ): array {
        $this->batches[] = [$source, $damage_by_target, $action_id];
        return ['target_results' => array_keys($damage_by_target), 'damage_packets' => []];
      }
    };
    $handler = new class($encounter_store, $effect_application) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public array $strikes = [];
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public object $encounterActionExecutor,
      ) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'impossible-volley']]]];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        $this->strikes[] = $params;
        $roll = $params['forced_damage_roll'] ?? ['rolls' => [6], 'subtotal' => 6, 'modifier' => 0];
        return [
          'strike' => TRUE,
          'target_id' => $target_id,
          'degree' => 'success',
          'damage' => 6,
          'damage_type' => 'piercing',
          'damage_roll' => $roll,
        ];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 0], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'impossible-volley',
        'encounter_id' => 44,
        'target_ids' => ['enemy-a', 'enemy-b'],
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertCount(2, $response['result']['strikes']);
    $this->assertSame(['rolls' => [6], 'subtotal' => 6, 'modifier' => 0], $response['result']['damage_roll']);
    $this->assertArrayNotHasKey('forced_damage_roll', $handler->strikes[0]);
    $this->assertSame([6], $handler->strikes[1]['forced_damage_roll']['rolls']);
    $this->assertCount(1, $effect_application->batches);
    $this->assertSame(0, $state['turn']['actions_remaining']);
  }

  public function testAssistingShotStoresOneNextAttackBonusOnTarget(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('assisting-shot')->willReturn([
      'id' => 'assisting-shot',
      'traits' => ['Press'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}'],
        ['id' => 99, 'entity_id' => 'enemy', 'entity_ref' => '{}'],
      ],
    ]);
    $encounter_store->expects($this->once())
      ->method('updateParticipant')
      ->with(99, $this->callback(function (array $fields): bool {
        $data = json_decode((string) ($fields['entity_ref'] ?? '{}'), TRUE);
        return (int) ($data['temporary_attack_bonuses'][0]['bonus'] ?? 0) === 2
          && (string) ($data['temporary_attack_bonuses'][0]['source_actor_id'] ?? '') === 'fighter-runtime';
      }));

    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public function __construct(public CombatEncounterStore $encounterStore) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'assisting-shot']]]];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return ['strike' => TRUE, 'degree' => 'critical_success', 'damage' => 4];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 1], 'round' => 4];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      ['feat_id' => 'assisting-shot', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );

    $this->assertSame('next_attack_bonus', $response['result']['shared_effects'][0]['effect'] ?? NULL);
    $this->assertSame(2, $state['turn']['actions_remaining']);
  }

  public function testTwinParryStoresDynamicActiveDefenseBonus(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->expects($this->once())
      ->method('updateParticipant')
      ->with(77, $this->callback(function (array $fields): bool {
        $data = json_decode((string) ($fields['entity_ref'] ?? '{}'), TRUE);
        return (int) ($data['active_defense_bonuses'][0]['bonus'] ?? 0) === 2;
      }));
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        applySharedActiveDefenseEffect as public applyDefense;
      }
      public function __construct(public CombatEncounterStore $encounterStore) {}
    };
    $handler->applyDefense(
      [
        'id' => 'twin-parry',
        'activity' => 'active_defense',
        'defense_bonus' => 1,
        'parry_weapon_defense_bonus' => 2,
        'defense_bonus_type' => 'circumstance',
        'duration' => 'until_start_of_next_turn',
      ],
      ['id' => 77, 'entity_ref' => '{}'],
      ['has_parry_weapon' => TRUE],
      ['round' => 4]
    );
  }

  public function testSpringAttackComposesMovementAndStrikeWithoutPerFeatBranch(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('spring-attack')->willReturn([
      'id' => 'spring-attack',
      'traits' => ['Press'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'fighter-runtime', 'entity_ref' => '{}'],
      ],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public bool $moved = FALSE;
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'spring-attack']]]];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
      protected function processStride(
        int $encounter_id,
        string $actor_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        ?int $campaign_id = NULL
      ): array {
        $this->moved = TRUE;
        return ['stride' => TRUE, 'mutations' => []];
      }
      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return ['strike' => TRUE, 'degree' => 'success', 'target_id' => $target_id];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 1], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $result = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'spring-attack',
        'encounter_id' => 44,
        'target_id' => 'enemy',
        'movement_steps' => [['to_hex' => ['q' => 1, 'r' => 0]]],
      ],
      $state,
      $dungeon,
      12
    );
    $this->assertTrue($handler->moved);
    $this->assertTrue($result['result']['strike_result']['strike']);
    $this->assertSame(2, $state['turn']['actions_remaining']);
  }

  public function testRevealingStabAndFellingStrikeUseSharedTargetStateMutation(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 99,
        'entity_id' => 'enemy',
        'entity_ref' => json_encode(['airborne' => TRUE, 'detection_states' => ['fighter-runtime' => 'hidden']]),
      ]],
    ]);
    $encounter_store->expects($this->exactly(2))
      ->method('updateParticipant');
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        applySharedStrikeTargetState as public applyState;
      }
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return ($encounter['participants'][0]['entity_id'] ?? '') === $entity_id
          ? $encounter['participants'][0]
          : NULL;
      }
    };
    $handler->applyState(
      ['id' => 'revealing-stab', 'on_success_target_state' => [
        'lodged_weapon' => TRUE,
        'force_observed' => TRUE,
        'removal_interact_actions' => 2,
      ]],
      ['degree' => 'success'],
      'enemy',
      'fighter-runtime',
      44
    );
    $handler->applyState(
      ['id' => 'felling-strike', 'on_success_target_state' => [
        'requires_airborne' => TRUE,
        'forced_fall_distance_ft' => 120,
        'fall_damage' => FALSE,
      ], 'on_critical_success_target_state' => [
        'disable_flight' => TRUE,
        'duration' => 'until_end_of_source_next_turn',
      ]],
      ['degree' => 'critical_success'],
      'enemy',
      'fighter-runtime',
      44
    );
  }

  public function testDoubleSliceExecutesBothWeaponsAtSharedMap(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 10, 'entity_id' => 'fighter-runtime', 'attacks_this_turn' => 1],
        ['id' => 11, 'entity_id' => 'enemy'],
      ],
    ]);
    $effect_application = new class {
      public array $batches = [];
      public function applyDamageBatch(
        int $encounter_id,
        string $source,
        array $damage_by_target,
        string $action_id
      ): array {
        $this->batches[] = [$source, $damage_by_target, $action_id];
        return ['target_results' => [['new_hp' => 8]], 'damage_packets' => []];
      }
    };
    $handler = new class($encounter_store, $effect_application) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public array $strike_weapons = [];

      public function __construct(
        public CombatEncounterStore $encounterStore,
        public object $encounterActionExecutor,
      ) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'double-slice']]]];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        $this->strike_weapons[] = $params['weapon'];
        return [
          'strike' => TRUE,
          'degree' => 'success',
          'damage' => count($this->strike_weapons) === 1 ? 5 : 7,
          'damage_type' => 'slashing',
        ];
      }

      protected function syncEncounterParticipantTurnResources(?int $encounter_id, array $game_state): void {}
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'fighter-runtime']]];
    $response = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'double-slice',
        'encounter_id' => 44,
        'target_id' => 'enemy',
        'weapon' => ['weapon_id' => 'shortsword'],
        'secondary_weapon' => ['weapon_id' => 'dagger'],
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertCount(2, $handler->strike_weapons);
    $this->assertSame(
      ['enemy' => ['slashing' => 12]],
      $effect_application->batches[0][1]
    );
    $this->assertSame(2, $handler->strike_weapons[0]['map_attack_number']);
    $this->assertSame(2, $handler->strike_weapons[1]['map_attack_number']);
    $this->assertSame(12, $response['result']['combined_damage']);
    $this->assertSame(1, $state['turn']['actions_remaining']);
  }

  public function testReactiveShieldUsesReactionWithoutSpendingAction(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 10,
        'entity_id' => 'fighter-runtime',
        'entity_ref' => json_encode([
          'shield' => ['ac_bonus' => 2, 'hardness' => 5, 'broken' => FALSE],
        ]),
      ]],
    ]);
    $encounter_store->expects($this->once())
      ->method('updateParticipant')
      ->with(10, $this->callback(static function (array $fields): bool {
        $entity = json_decode((string) ($fields['entity_ref'] ?? ''), TRUE);
        return !empty($entity['shield_raised']) && (int) ($entity['shield_raised_ac_bonus'] ?? 0) === 2;
      }));
    $contracts = $this->createMock(CombatResolutionContractService::class);
    $contracts->method('buildCombatExecutionRequest')->willReturn([
      'schema_version' => 'combat-execution-request-v1',
      'action' => 'raise_shield',
    ]);
    $contracts->method('buildResolutionEnvelope')->willReturn([
      'schema_version' => 'combat-resolution-envelope-v1',
    ]);
    $handler = new class($encounter_store, $contracts) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeRaiseShieldIntentExecution as public raiseShield;
      }

      public function __construct(
        public CombatEncounterStore $encounterStore,
        public CombatResolutionContractService $combatResolutionContractService,
      ) {}

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }

      protected function findHeldShield(array $entity_data): ?array {
        return $entity_data['shield'] ?? NULL;
      }
    };
    $state = [
      'turn' => ['actions_remaining' => 3, 'reaction_available' => TRUE],
      'round' => 1,
    ];

    $response = $handler->raiseShield(
      44,
      'fighter-runtime',
      ['uses_reaction' => TRUE],
      $state
    );

    $this->assertTrue($response['result']['shield_raised'] ?? FALSE);
    $this->assertFalse($state['turn']['reaction_available']);
    $this->assertSame(3, $state['turn']['actions_remaining']);
  }

  public function testSuddenChargeExecutesTwoStepsThenStrike(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 10,
        'entity_id' => 'fighter-runtime',
        'position_h3' => '8e754e64992d6df',
      ]],
    ]);
    $movement = $this->createMock(MovementResolverService::class);
    $movement->method('buildMovementScope')->willReturn([]);
    $movement->method('getCreatureSpeed')->willReturn(25);
    $movement->method('isPassable')->willReturn(TRUE);
    $movement->method('calculateMovementCost')->willReturn([
      'cost' => 20,
      'new_diagonal_count' => 0,
    ]);
    $handler = new class($encounter_store, $movement) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public array $steps = [];

      public function __construct(
        public CombatEncounterStore $encounterStore,
        public ?MovementResolverService $movementResolver,
      ) {}

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'sudden-charge']]]];
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }

      protected function processStride(
        int $encounter_id,
        string $actor_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        int $campaign_id
      ): array {
        $this->steps[] = $params['to_hex'];
        return ['stride' => TRUE, 'mutations' => []];
      }

      protected function processStrike(
        int $encounter_id,
        string $actor_id,
        string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data = [],
        ?int $campaign_id = NULL
      ): array {
        return ['strike' => TRUE, 'degree' => 'success', 'damage' => 4];
      }

      protected function syncEncounterParticipantTurnResources(?int $encounter_id, array $game_state): void {}
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = [
      'entities' => [['instance_id' => 'fighter-runtime']],
      'rooms' => [[
        'hexes' => [[
          'h3_index_res14' => '8e754e64992d6df',
          'q' => 0,
          'r' => 0,
        ]],
      ]],
    ];

    $response = $handler->useFeat(
      'fighter-runtime',
      [
        'feat_id' => 'sudden-charge',
        'encounter_id' => 44,
        'target_id' => 'enemy',
        'weapon' => ['weapon_id' => 'longsword'],
        'movement_steps' => [
          ['to_hex' => ['q' => 1, 'r' => 0]],
          ['to_hex' => ['q' => 2, 'r' => 0]],
        ],
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertCount(2, $handler->steps);
    $this->assertTrue($response['result']['strike']['strike'] ?? FALSE);
    $this->assertSame(1, $state['turn']['actions_remaining']);
  }

}
