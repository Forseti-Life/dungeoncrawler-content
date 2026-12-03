<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\Calculator;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartATrait;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartBTrait;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\AreaResolverService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\dungeoncrawler_content\Service\RageRuntimeService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\RulesEngine;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 * @group barbarian
 */
class BarbarianCombatProgressionTest extends UnitTestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testOwnedRageClassFeaturePersistsStateAndTemporaryHp(): void {
    $feat_library = $this->createMock(FeatLibraryService::class);
    $feat_library->method('getFeat')->with('rage')->willReturn([
      'id' => 'rage',
      'traits' => ['Concentrate', 'Emotion', 'Mental'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $feat_library);
    \Drupal::setContainer($container);

    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
        'temp_hp' => 2,
      ]],
    ]);
    $encounter_store->expects($this->once())->method('updateParticipant');
    $hp_manager = $this->createMock(HPManager::class);
    $hp_manager->expects($this->once())
      ->method('applyTemporaryHP')
      ->with(77, 8, 'barbarian-rage', 44)
      ->willReturn([
        'temp_hp_before' => 2,
        'temp_hp_after' => 8,
        'applied' => TRUE,
      ]);

    $handler = new class($encounter_store, $hp_manager) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public RageRuntimeService $rageRuntime;
      public array $persistedState = [];

      public function __construct(
        public CombatEncounterStore $encounterStore,
        public HPManager $hpManager
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => [
            'class' => 'barbarian',
            'level' => 5,
            'subclass' => 'dragon',
          ],
          'abilities' => ['constitution' => 16],
          'features' => [
            'classFeatures' => [
              ['id' => 'rage'],
              ['id' => 'instinct'],
            ],
            'feats' => [],
          ],
        ];
      }

      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->persistedState = $state;
      }

      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [[
      'instance_id' => 'barbarian-runtime',
      'state' => [],
    ]]];
    $response = $handler->useFeat(
      'barbarian-runtime',
      [
        'feat_id' => 'rage',
        'feat_name' => 'Rage',
        'encounter_id' => 44,
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($response['result']['rage_entered']);
    $this->assertSame('dragon', $response['result']['rage_state']['instinct']);
    $this->assertSame(8, $response['result']['rage_state']['temp_hp_granted']);
    $this->assertSame(2, $state['turn']['actions_remaining']);
    $this->assertTrue(!empty($handler->persistedState['rage_state']['active']));
  }

  public function testRageDamageAndInstinctScalingProjectIntoStrikeWeapon(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }

      public array $state = [
        'basicInfo' => ['level' => 15, 'class' => 'barbarian'],
        'abilities' => ['strength' => 18],
        'class_proficiencies' => ['martial_weapons' => 'master'],
        'rage_state' => ['active' => TRUE, 'instinct' => 'giant'],
      ];
      public RageRuntimeService $rageRuntime;

      public function __construct() {
        $this->rageRuntime = new RageRuntimeService();
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $weapon = $resolver->resolveWeapon(
      'barbarian-runtime',
      ['weapon' => ['weapon_id' => 'longsword', 'is_oversized' => TRUE]],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );

    $this->assertSame(18, $weapon['circumstance_damage_bonus']);
    $this->assertSame('1d8+4', $weapon['damage_dice']);

    $resolver->state['features']['featEffects']['feat_overrides']['raging-thrower'] = [
      'thrown_attacks_gain_rage_melee_damage_bonus' => TRUE,
    ];
    $thrown = $resolver->resolveWeapon(
      'barbarian-runtime',
      ['weapon' => ['weapon_id' => 'spear', 'is_oversized' => TRUE]],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );
    $this->assertSame(18, $thrown['circumstance_damage_bonus']);
  }

  public function testMomentOfClarityConsumesActionAndPermitsConcentrateThisTurn(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('moment-of-clarity')->willReturn([
      'id' => 'moment-of-clarity',
      'traits' => ['Concentrate', 'Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public array $persisted = [];
      public RageRuntimeService $rageRuntime;
      public function __construct(public CombatEncounterStore $encounterStore) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'barbarian', 'level' => 3],
          'encounter_round' => 4,
          'rage_state' => ['active' => TRUE, 'instinct' => 'fury'],
          'features' => ['feats' => [['id' => 'moment-of-clarity']]],
        ];
      }
      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->persisted = $state;
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 4];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'moment-of-clarity', 'encounter_id' => 44],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($result['result']['concentrate_permitted_while_raging']);
    $this->assertSame(2, $state['turn']['actions_remaining']);
    $this->assertSame(4, $handler->persisted['rage_state']['concentrate_permitted_round']);
  }

  public function testFuriousFinishProjectsMaxDamageAndRageEndingContract(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public RageRuntimeService $rageRuntime;
      public array $state = [
        'basicInfo' => ['level' => 2, 'class' => 'barbarian'],
        'abilities' => ['strength' => 16],
        'class_proficiencies' => ['martial_weapons' => 'trained'],
        'rage_state' => ['active' => TRUE, 'instinct' => 'fury'],
      ];
      public function __construct() {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $weapon = $resolver->resolveWeapon(
      'barbarian-runtime',
      ['feat_id' => 'furious-finish', 'weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );

    $this->assertTrue($weapon['maximize_weapon_damage_dice']);
    $this->assertContains('Rage', $weapon['action_traits']);

    $brutal_state = [
      'basicInfo' => ['level' => 18, 'class' => 'barbarian'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'legendary'],
      'rage_state' => ['active' => TRUE, 'instinct' => 'fury'],
      'features' => [
        'featEffects' => [
          'feat_overrides' => [
            'brutal-critical' => [
              'modifies' => 'strike',
              'critical_extra_weapon_damage_dice' => 1,
              'critical_persistent_damage' => [
                'condition' => 'persistent_damage_bleed',
                'weapon_damage_dice_multiplier' => 2,
              ],
            ],
          ],
        ],
      ],
    ];
    $resolver->state = $brutal_state;
    $critical = $resolver->resolveWeapon(
      'barbarian-runtime',
      ['weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );
    $this->assertSame(1, $critical['critical_extra_weapon_damage_dice']);
    $this->assertSame('persistent_damage_bleed', $critical['critical_persistent_damage']['condition']);
  }

  public function testNoPerceivedEnemyEndsRageAndRemovesRemainingTempHp(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'team' => 'player',
        'is_defeated' => FALSE,
        'entity_ref' => json_encode(['rage_state' => ['active' => TRUE]]),
        'encounter_id' => 44,
        'temp_hp' => 3,
      ]],
    ]);
    $hp_manager = $this->createMock(HPManager::class);
    $hp_manager->expects($this->once())
      ->method('replaceTemporaryHP')
      ->with(77, 0, 'barbarian-rage-expired', 44)
      ->willReturn(['temp_hp_before' => 3, 'temp_hp_after' => 0]);
    $handler = new class($encounter_store, $hp_manager) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        expireRageForEncounterActor as public expireRage;
      }
      public RageRuntimeService $rageRuntime;
      public array $persisted = [];
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public HPManager $hpManager
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'rage_state' => [
            'active' => TRUE,
            'temp_hp_before' => 0,
            'temp_hp_floor' => 3,
            'expires_at' => PHP_INT_MAX,
          ],
          'features' => ['classFeatures' => []],
        ];
      }
      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->persisted = $state;
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $participant = [
      'id' => 77,
      'entity_id' => 'barbarian-runtime',
      'team' => 'player',
      'encounter_id' => 44,
      'hp' => 10,
      'temp_hp' => 3,
      'entity_ref' => '{}',
    ];

    $result = $handler->expireRage(
      ['instance_id' => 'barbarian-runtime'],
      12,
      5,
      $participant
    );

    $this->assertFalse($result['rage_state']['active']);
    $this->assertSame(0, $result['rage_state']['temp_hp_after']);
    $this->assertFalse($handler->persisted['rage_state']['active']);
  }

  public function testWoundedRageAppliesCanonicalRageAfterDamageReaction(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
        'temp_hp' => 0,
        'encounter_id' => 44,
      ]],
    ]);
    $hp_manager = $this->createMock(HPManager::class);
    $hp_manager->expects($this->once())
      ->method('applyTemporaryHP')
      ->with(77, 5, 'wounded-rage', 44);
    $handler = new class($encounter_store, $hp_manager) {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        applyWoundedRageReaction as public applyReaction;
      }
      public RageRuntimeService $rageRuntime;
      public array $persisted = [];
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public HPManager $hpManager
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'barbarian', 'level' => 4, 'subclass' => 'fury'],
          'abilities' => ['constitution' => 12],
          'features' => ['classFeatures' => [['id' => 'rage']]],
        ];
      }
      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->persisted = $state;
      }
    };
    $game_state = ['encounter_id' => 44, 'round' => 2, 'campaign_id' => 12];
    $dungeon_data = ['entities' => [['instance_id' => 'barbarian-runtime']]];

    $handler->applyReaction(
      'barbarian-runtime',
      'window-wounded',
      $game_state,
      $dungeon_data,
      12
    );

    $this->assertTrue($handler->persisted['rage_state']['active']);
    $this->assertSame(5, $handler->persisted['rage_state']['temp_hp_granted']);
    $this->assertSame('fury', $handler->persisted['rage_state']['instinct']);
  }

  public function testRenewedVigorReplacesRageTemporaryHpThroughHpManager(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('renewed-vigor')->willReturn([
      'id' => 'renewed-vigor',
      'traits' => ['Concentrate', 'Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
        'temp_hp' => 2,
      ]],
    ]);
    $hp_manager = $this->createMock(HPManager::class);
    $hp_manager->expects($this->once())
      ->method('replaceTemporaryHP')
      ->with(77, 6, 'renewed-vigor', 44)
      ->willReturn(['temp_hp_before' => 2, 'temp_hp_after' => 6]);
    $handler = new class($encounter_store, $hp_manager) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public RageRuntimeService $rageRuntime;
      public array $persisted = [];
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public HPManager $hpManager
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'barbarian', 'level' => 9],
          'abilities' => ['constitution' => 14],
          'rage_state' => ['active' => TRUE, 'temp_hp_before' => 0],
          'features' => ['feats' => [['id' => 'renewed-vigor']]],
        ];
      }
      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->persisted = $state;
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'renewed-vigor', 'encounter_id' => 44],
      $state,
      $dungeon,
      12
    );

    $this->assertSame(6, $handler->persisted['rage_state']['temp_hp_floor']);
    $this->assertSame(2, $state['turn']['actions_remaining']);
    $this->assertSame(6, $result['result']['temporary_hp']['temp_hp_after']);
  }

  public function testBarbarianAreaTemplateUsesCanonicalAreaResolverTargetSet(): void {
    $resolver = $this->createMock(AreaResolverService::class);
    $resolver->expects($this->once())
      ->method('resolveCone')
      ->with(['q' => 0, 'r' => 0], 'E', 6, $this->anything())
      ->willReturn([12, 13]);
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $property = new \ReflectionProperty($executor, 'areaResolver');
    $property->setValue($executor, $resolver);
    $normalize = new \ReflectionMethod($executor, 'normalizeAreaTemplate');
    $normalize->setAccessible(TRUE);
    $resolve = new \ReflectionMethod($executor, 'resolveAreaTargetRefs');
    $resolve->setAccessible(TRUE);
    $template = $normalize->invoke($executor, [
      'direction' => 'E',
      'target_filter' => 'enemies',
    ], [
      'area' => ['shape' => 'cone', 'size_ft' => 30],
    ]);
    $refs = $resolve->invoke($executor, [
      'participants' => [
        ['id' => 11, 'entity_id' => 'ally', 'team' => 'player', 'position_q' => 1, 'position_r' => 0],
        ['id' => 12, 'entity_id' => 'enemy-a', 'team' => 'enemy', 'position_q' => 2, 'position_r' => 0],
        ['id' => 13, 'entity_id' => 'enemy-b', 'team' => 'enemy', 'position_q' => 3, 'position_r' => 0],
      ],
    ], [
      'position_q' => 0,
      'position_r' => 0,
      'team' => 'player',
    ], [], $template);

    $this->assertSame(['enemy-a', 'enemy-b'], $refs);
  }

  public function testTerrifyingHowlUsesAreaSaveAndConditionResolution(): void {
    $area = $this->createMock(AreaResolverService::class);
    $area->method('resolveEmanation')->willReturn([88, 99]);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'barbarian-runtime', 'team' => 'player', 'position_q' => 0, 'position_r' => 0, 'entity_ref' => '{"class_dc":17}'],
        ['id' => 88, 'entity_id' => 'enemy-a', 'team' => 'enemy', 'position_q' => 1, 'position_r' => 0],
        ['id' => 99, 'entity_id' => 'enemy-b', 'team' => 'enemy', 'position_q' => 2, 'position_r' => 0],
      ],
    ]);
    $spell_effect = $this->createMock(SpellEffectResolverService::class);
    $spell_effect->expects($this->once())
      ->method('resolve')
      ->with(
        44,
        'barbarian-runtime',
        $this->callback(function (array $targets): bool {
          return array_column($targets, 'scope') === ['participant', 'participant']
            && array_column($targets, 'id') === ['enemy-a', 'enemy-b'];
        }),
        $this->callback(function (array $spell): bool {
          return ($spell['save_type'] ?? '') === 'will'
            && ($spell['conditions_caused'][0] ?? '') === 'frightened'
            && ($spell['effects']['outcomes']['Failure'] ?? '') === 'frightened 1';
        }),
        10,
        17,
        0,
        1,
        NULL
      )
      ->willReturn(['target_results' => [], 'damage' => 0, 'mutations' => []]);
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $set = static function ($property, $value) use ($executor): void {
      $reflection = new \ReflectionProperty($executor, $property);
      $reflection->setValue($executor, $value);
    };
    $set('areaResolver', $area);
    $set(
      'effectAreaTargetResolver',
      new \Drupal\dungeoncrawler_content\Service\EffectAreaTargetResolverService(
        new AreaResolverService(
          new \Drupal\dungeoncrawler_content\Service\HexUtilityService()
        ),
        new \Drupal\dungeoncrawler_content\Service\EffectMutationContractService()
      )
    );
    $set('encounterStore', $store);
    $set('spellEffectResolver', $spell_effect);
    $state = [];

    $result = $executor->processAreaFeat(44, 'barbarian-runtime', [
      'feat_id' => 'terrifying-howl',
      'feat_name' => 'Terrifying Howl',
      'area_template' => [
        'shape' => 'emanation',
        'size_ft' => 30,
        'target_filter' => 'enemies',
      ],
      'save_type' => 'will',
      'conditions_caused' => ['frightened'],
      'outcomes' => [
        'Failure' => 'frightened 1',
        'Critical Failure' => 'frightened 2',
      ],
      'character_level' => 10,
      'class_dc' => 17,
      'action_cost' => 1,
    ], $state);

    $this->assertSame(
      ['enemy-a', 'enemy-b'],
      array_column($result['target_refs'], 'id')
    );
  }

  public function testDragonBreathDelegatesConeToCanonicalAreaEffectConsumer(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('dragon-s-rage-breath')->willReturn([
      'id' => 'dragon-s-rage-breath',
      'traits' => ['Concentrate', 'Evocation', 'Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->expects($this->once())
      ->method('processAreaFeat')
      ->with(
        44,
        'barbarian-runtime',
        $this->callback(function (array $params): bool {
          return ($params['area_template']['shape'] ?? '') === 'cone'
            && ($params['area_template']['size_ft'] ?? 0) === 30
            && ($params['damage_formula'] ?? '') === 'level_d6'
            && ($params['damage_type'] ?? '') === 'fire';
        }),
        $this->anything(),
        $this->anything()
      )
      ->willReturn(['target_refs' => ['enemy'], 'damage' => 12]);
    $handler = new class($encounter_store, $executor) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public EncounterActionExecutor $encounterActionExecutor
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }
      public RageRuntimeService $rageRuntime;
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'barbarian', 'level' => 8],
          'class_dc' => 18,
          'rage_state' => [
            'active' => TRUE,
            'instinct' => 'dragon',
            'dragon_damage_type' => 'fire',
          ],
          'features' => ['feats' => [['id' => 'dragon-s-rage-breath']]],
        ];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      [
        'feat_id' => 'dragon-s-rage-breath',
        'encounter_id' => 44,
        'area_shape' => 'cone',
        'direction' => 'E',
      ],
      $state,
      $dungeon,
      12
    );

    $this->assertSame(12, $result['result']['damage']);
    $this->assertSame(1, $state['turn']['actions_remaining']);
  }

  public function testBrutalBullyAddsStrengthDamageAfterSuccessfulManeuver(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [
        [
          'id' => 77,
          'entity_id' => 'barbarian-runtime',
          'entity_ref' => json_encode([
            'abilities' => ['strength' => 18],
            'rage_state' => ['active' => TRUE],
            'features' => [
              'featEffects' => [
                'feat_overrides' => ['brutal-bully' => ['condition' => 'while_raging']],
              ],
            ],
          ]),
        ],
        ['id' => 88, 'entity_id' => 'enemy', 'entity_ref' => '{}'],
      ],
    ]);
    $effect_application = new class {
      public function applyDamageBatch(
        int $encounter_id,
        string $source,
        array $damage_by_target,
        string $action_id
      ): array {
        return [
          'target_results' => [[
            'mutations' => [[
              'damage_results' => [['new_hp' => 6]],
            ]],
          ]],
        ];
      }
    };
    $handler = new class($encounter_store, $effect_application) {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        applyBrutalBullyDamage as public applyDamage;
      }
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public object $encounterActionExecutor
      ) {}
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
    };

    $result = $handler->applyDamage(44, 'barbarian-runtime', 'enemy', 'success');
    $this->assertSame(4, $result['damage']);
    $this->assertSame('bludgeoning', $result['damage_type']);
  }

  public function testFuriousBullyAddsCircumstanceAthleticsBonusOnlyWhileRaging(): void {
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => json_encode([
          'rage_state' => ['active' => TRUE],
          'features' => [
            'featEffects' => [
              'feat_overrides' => [
                'furious-bully' => [
                  'athletics_bonus' => 2,
                  'bonus_type' => 'circumstance',
                ],
              ],
            ],
          ],
        ]),
      ]],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        resolveFuriousBullyBonus as public resolveBonus;
      }
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $this->assertSame(2, $handler->resolveBonus(44, 'barbarian-runtime'));
  }

  public function testKnockbackDelegatesToSharedShoveAfterSuccessfulStrike(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('knockback')->willReturn([
      'id' => 'knockback',
      'traits' => ['Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        routeShoveIntentExecution as public shoveDirect;
      }
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'knockback']]]];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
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
        return ['result' => ['shoved' => TRUE, 'degree' => 'success']];
      }
    };
    $state = [
      'turn' => [
        'actions_remaining' => 3,
        'attacks_this_turn' => 1,
        'last_strike_successful' => TRUE,
      ],
      'round' => 1,
    ];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'knockback', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );
    $this->assertTrue($result['result']['shoved']);
  }

  public function testFuriousGrabDelegatesToSharedGrappleAfterSuccessfulStrike(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('furious-grab')->willReturn([
      'id' => 'furious-grab',
      'traits' => ['Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      use EncounterPhaseHandlerRouteExecutionCorePartATrait;
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'furious-grab']]]];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
      protected function routeGrappleIntentExecution(
        ?int $encounter_id,
        ?string $actor_id,
        ?string $target_id,
        array $params,
        array &$game_state
      ): array {
        return ['result' => ['grabbed' => TRUE, 'degree' => 'success']];
      }
    };
    $state = [
      'turn' => [
        'actions_remaining' => 3,
        'attacks_this_turn' => 1,
        'last_strike_successful' => TRUE,
      ],
      'round' => 1,
    ];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'furious-grab', 'encounter_id' => 44, 'target_id' => 'enemy'],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($result['result']['grabbed']);
  }

  public function testPredatorsPounceComposesMovementAndStrike(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('predator-s-pounce')->willReturn([
      'id' => 'predator-s-pounce',
      'traits' => ['Flourish', 'Open', 'Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
      ]],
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
        return [
          'basicInfo' => ['class' => 'barbarian', 'subclass' => 'animal'],
          'features' => ['feats' => [['id' => 'predator-s-pounce']]],
        ];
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
        ?int $campaign_id = NULL
      ): array {
        $this->moved = TRUE;
        return ['stride' => TRUE];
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
    $state = ['turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 0], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      [
        'feat_id' => 'predator-s-pounce',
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

    $resolver_state = [
      'basicInfo' => ['level' => 14, 'class' => 'barbarian', 'subclass' => 'giant'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'master'],
      'rage_state' => ['active' => TRUE, 'instinct' => 'giant'],
      'features' => [
        'featEffects' => [
          'feat_overrides' => [
            'giant-s-lunge' => [
              'modifies' => 'strike',
              'condition' => 'while_raging',
              'reach_bonus_ft' => 10,
              'requires_instinct' => 'giant',
            ],
          ],
        ],
      ],
    ];
    $reach_resolver = new class($resolver_state) {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public RageRuntimeService $rageRuntime;
      public function __construct(public array $state) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $lunging = $reach_resolver->resolveWeapon(
      'barbarian-runtime',
      ['weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );
    $this->assertSame(10, $lunging['reach_bonus_ft']);
  }

  public function testFuriousSprintUsesSharedStrideWithFiveTimesSpeed(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('furious-sprint')->willReturn([
      'id' => 'furious-sprint',
      'traits' => ['Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $handler = new class($encounter_store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public array $strideParams = [];
      public function __construct(public CombatEncounterStore $encounterStore) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return ['features' => ['feats' => [['id' => 'furious-sprint']]]];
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
        ?int $campaign_id = NULL
      ): array {
        $this->strideParams = $params;
        return ['stride' => TRUE];
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      [
        'feat_id' => 'furious-sprint',
        'encounter_id' => 44,
        'to_hex' => ['q' => 5, 'r' => 0],
      ],
      $state,
      $dungeon,
      12
    );
    $this->assertSame(5, $handler->strideParams['speed_multiplier']);
    $this->assertTrue($result['result']['stride']);
    $this->assertSame(1, $state['turn']['actions_remaining']);
  }

  public function testShakeItOffUsesConditionLifecycle(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('shake-it-off')->willReturn([
      'id' => 'shake-it-off',
      'traits' => ['Concentrate', 'Rage'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $encounter_store = $this->createMock(CombatEncounterStore::class);
    $encounter_store->method('loadEncounter')->willReturn([
      'participants' => [['id' => 77, 'entity_id' => 'barbarian-runtime']],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->with(77, 44)->willReturn([
      ['id' => 9, 'condition_type' => 'frightened', 'value' => 2],
    ]);
    $conditions->expects($this->once())
      ->method('decrementCondition')
      ->with(77, 'frightened', 44, 1);
    $handler = new class($encounter_store, $conditions) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public ConditionManager $conditionManager
      ) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'rage_state' => ['active' => TRUE],
          'features' => ['feats' => [['id' => 'shake-it-off']]],
        ];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $state = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'shake-it-off', 'encounter_id' => 44, 'condition' => 'frightened'],
      $state,
      $dungeon,
      12
    );

    $this->assertTrue($result['result']['recovered']);
    $this->assertSame(2, $state['turn']['actions_remaining']);
  }

  public function testHigherLevelRageStateActionsPersistCanonicalEffects(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->willReturnCallback(
      static fn(string $id): array => ['id' => $id, 'traits' => ['Rage']]
    );
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);

    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'barbarian-runtime',
        'entity_ref' => '{}',
        'team' => 'player',
      ]],
    ]);
    $handler = new class($store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public RageRuntimeService $rageRuntime;
      public array $state = [];
      public function __construct(public CombatEncounterStore $encounterStore) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->state = $state;
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $base = [
      'basicInfo' => ['class' => 'barbarian', 'level' => 16],
      'rage_state' => ['active' => TRUE, 'instinct' => 'spirit'],
    ];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];

    $handler->state = $base + [
      'features' => ['feats' => [['id' => 'spirits-interference']]],
    ];
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $interference = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'spirits-interference', 'encounter_id' => 44],
      $game,
      $dungeon,
      12
    );
    $this->assertTrue($interference['result']['spirits_interference']);

    $handler->state = [
      'basicInfo' => ['class' => 'barbarian', 'level' => 16],
      'rage_state' => ['active' => TRUE, 'instinct' => 'animal'],
      'features' => ['feats' => [['id' => 'animal-rage']]],
    ];
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $animal = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'animal-rage', 'encounter_id' => 44],
      $game,
      $dungeon,
      12
    );
    $this->assertSame('animal_form_rank_3', $animal['result']['battle_form']['form_reference']);

    $handler->state = [
      'basicInfo' => ['class' => 'barbarian', 'level' => 16],
      'rage_state' => ['active' => TRUE, 'instinct' => 'dragon'],
      'features' => [
        'feats' => [
          ['id' => 'dragon-transformation'],
          ['id' => 'dragon-s-rage-wings'],
        ],
      ],
    ];
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dragon = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'dragon-transformation', 'encounter_id' => 44],
      $game,
      $dungeon,
      12
    );
    $this->assertSame('dragon_form_rank_6', $dragon['result']['battle_form']['form_reference']);
    $this->assertSame('large', $dragon['result']['rage_state']['size_override']);

    $handler->state = [
      'basicInfo' => ['class' => 'barbarian', 'level' => 16],
      'rage_state' => ['active' => TRUE, 'instinct' => 'giant'],
      'features' => [
        'feats' => [['id' => 'giant-s-stature'], ['id' => 'titan-s-stature']],
        'featEffects' => [
          'feat_overrides' => [
            'titan-s-stature' => [
              'modifies' => 'giant-s-stature',
              'size_override' => 'huge',
              'clumsy_value' => 1,
            ],
          ],
        ],
      ],
    ];
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $titan = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'giant-s-stature', 'encounter_id' => 44],
      $game,
      $dungeon,
      12
    );
    $this->assertSame('huge', $titan['result']['size']);
  }

  public function testThrashAndCollateralThrashUseTargetedSaveConsumers(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->willReturn(['id' => 'thrash', 'traits' => ['Rage']]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);

    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'barbarian-runtime', 'entity_ref' => '{}'],
        ['id' => 88, 'entity_id' => 'enemy', 'entity_ref' => '{}'],
        ['id' => 99, 'entity_id' => 'adjacent-enemy', 'entity_ref' => '{}'],
      ],
    ]);
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getActiveConditions')->with(88, 44)->willReturn([
      ['condition_type' => 'grabbed'],
    ]);
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->expects($this->exactly(2))
      ->method('processTargetedSaveFeat')
      ->with(
        44,
        'barbarian-runtime',
        $this->logicalOr('enemy', 'adjacent-enemy'),
        $this->callback(static function (array $params): bool {
          return ($params['resolved_damage_formula'] ?? '') === '18'
            && in_array($params['save_type'] ?? '', ['basic_fortitude', 'basic_reflex'], TRUE);
        }),
        $this->anything()
      )
      ->willReturnOnConsecutiveCalls(
        ['target_id' => 'enemy', 'mutations' => []],
        ['target_id' => 'adjacent-enemy', 'mutations' => []]
      );
    $handler = new class($store, $executor, $conditions) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public RageRuntimeService $rageRuntime;
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public EncounterActionExecutor $encounterActionExecutor,
        public ConditionManager $conditionManager
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'barbarian', 'level' => 16],
          'abilities' => ['strength' => 18],
          'class_proficiencies' => ['unarmed' => 'expert'],
          'rage_state' => ['active' => TRUE, 'instinct' => 'fury'],
          'class_dc' => 27,
          'features' => [
            'feats' => [['id' => 'thrash'], ['id' => 'collateral-thrash']],
            'featEffects' => [
              'feat_overrides' => [
                'collateral-thrash' => [
                  'modifies' => 'thrash',
                  'secondary_target' => 'adjacent_foe',
                  'secondary_save' => 'basic_reflex',
                  'secondary_save_dc' => 'class_dc',
                ],
              ],
            ],
          ],
        ];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
    };
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'barbarian-runtime']]];
    $result = $handler->useFeat(
      'barbarian-runtime',
      [
        'feat_id' => 'thrash',
        'encounter_id' => 44,
        'target_id' => 'enemy',
        'secondary_target_id' => 'adjacent-enemy',
      ],
      $game,
      $dungeon,
      12
    );

    $this->assertSame('adjacent-enemy', $result['result']['collateral_result']['target_id']);
    $this->assertSame(2, $game['turn']['actions_remaining']);
  }

  public function testShareRageAndQuakingStompUseCanonicalTargetAndAreaPaths(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->willReturnCallback(
      static fn(string $id): array => ['id' => $id, 'traits' => ['Rage']]
    );
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);

    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'barbarian-runtime', 'team' => 'player', 'entity_ref' => '{}'],
        ['id' => 88, 'entity_id' => 'ally-runtime', 'team' => 'player', 'entity_ref' => '{}'],
      ],
    ]);
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->expects($this->once())
      ->method('processAreaFeat')
      ->with(
        44,
        'barbarian-runtime',
        $this->callback(static function (array $params): bool {
          return ($params['feat_id'] ?? '') === 'quaking-stomp'
            && ($params['area_template']['shape'] ?? '') === 'emanation'
            && ($params['area_template']['size_ft'] ?? 0) === 60;
        }),
        $this->anything(),
        $this->anything()
      )
      ->willReturn(['target_refs' => ['barbarian-runtime', 'ally-runtime'], 'mutations' => []]);
    $handler = new class($store, $executor) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public RageRuntimeService $rageRuntime;
      public array $states = [];
      public array $persisted = [];
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public EncounterActionExecutor $encounterActionExecutor
      ) {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return $entity_id === 'barbarian-runtime' ? 0 : 1;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->states[(string) ($entity['instance_id'] ?? '')] ?? NULL;
      }
      protected function persistCanonicalCharacterState(array $entity, int $campaign_id, array $state): void {
        $this->states[(string) $entity['instance_id']] = $state;
        $this->persisted[(string) $entity['instance_id']] = $state;
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
    };
    $handler->states = [
      'barbarian-runtime' => [
        'basicInfo' => ['class' => 'barbarian', 'level' => 20],
        'rage_state' => [
          'active' => TRUE,
          'instinct' => 'dragon',
          'expires_at' => time() + 60,
        ],
        'class_dc' => 40,
        'features' => [
          'feats' => [
            ['id' => 'share-rage'],
            ['id' => 'contagious-rage'],
            ['id' => 'quaking-stomp'],
          ],
          'featEffects' => [
            'feat_overrides' => [
              'contagious-rage' => [
                'modifies' => 'share-rage',
                'usage_limit' => 'unlimited_per_rage',
                'shared_benefits' => [
                  'instinct_ability',
                  'weapon_specialization_instinct_bonus',
                ],
              ],
            ],
          ],
        ],
      ],
      'ally-runtime' => ['id' => 'ally'],
    ];
    $dungeon = ['entities' => [
      ['instance_id' => 'barbarian-runtime'],
      ['instance_id' => 'ally-runtime'],
    ]];
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $shared = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'share-rage', 'encounter_id' => 44, 'target_id' => 'ally-runtime'],
      $game,
      $dungeon,
      12
    );
    $this->assertSame('dragon', $shared['result']['shared_rage']['instinct']);
    $this->assertSame(1, $shared['result']['rage_state']['share_rage_uses']);

    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $quake = $handler->useFeat(
      'barbarian-runtime',
      ['feat_id' => 'quaking-stomp', 'encounter_id' => 44],
      $game,
      $dungeon,
      12
    );
    $this->assertContains('ally-runtime', $quake['result']['target_refs']);
    $this->assertSame(2, $game['turn']['actions_remaining']);
  }

  public function testSpiritWrathAndTitanStatureFeedSharedStrikeProjection(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public RageRuntimeService $rageRuntime;
      public array $state = [];
      public function __construct() {
        $this->rageRuntime = new RageRuntimeService();
      }
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return $this->state;
      }
    };
    $resolver->state = [
      'basicInfo' => ['class' => 'barbarian', 'level' => 12, 'subclass' => 'spirit'],
      'abilities' => ['strength' => 18, 'constitution' => 16, 'dexterity' => 10],
      'class_proficiencies' => ['martial_weapons' => 'expert'],
      'rage_state' => ['active' => FALSE, 'instinct' => 'spirit', 'spirit_damage_type' => 'positive'],
      'features' => ['feats' => [['id' => 'spirit-s-wrath']]],
    ];
    $spirit = $resolver->resolveWeapon(
      'barbarian-runtime',
      ['feat_id' => 'spirit-s-wrath', 'weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );
    $this->assertSame('4d8+3', $spirit['damage_dice']);
    $this->assertSame('positive', $spirit['damage_type']);
    $this->assertSame(24, $spirit['range']);

    $resolver->state = [
      'basicInfo' => ['class' => 'barbarian', 'level' => 12, 'subclass' => 'giant'],
      'abilities' => ['strength' => 18],
      'class_proficiencies' => ['martial_weapons' => 'expert'],
      'rage_state' => ['active' => TRUE, 'instinct' => 'giant', 'size_override' => 'huge'],
    ];
    $titan = $resolver->resolveWeapon(
      'barbarian-runtime',
      ['weapon' => ['weapon_id' => 'longsword']],
      ['entities' => [['instance_id' => 'barbarian-runtime']]],
      12
    );
    $this->assertSame(10, $titan['reach_bonus_ft']);
  }

  public function testRecklessAbandonFeedsSharedAttackDefenseAndSaveConsumers(): void {
    $engine = (new \ReflectionClass(CombatEngine::class))->newInstanceWithoutConstructor();
    $ac = (new \ReflectionMethod($engine, 'resolveRageArmorClassPenalty'));
    $attack = (new \ReflectionMethod($engine, 'resolveRageTurnStartAttackBonus'));
    $entity_ref = [
      'rage_state' => [
        'active' => TRUE,
        'turn_start_states' => [
          'rage_turn_start' => [
            'attack_bonus' => 2,
            'armor_class_penalty' => -2,
            'saving_throw_penalty' => -1,
          ],
        ],
      ],
    ];
    $this->assertSame(-3, $ac->invoke($engine, $entity_ref));
    $this->assertSame(2, $attack->invoke($engine, $entity_ref));
  }

  public function testSpiritsInterferenceConsumesIncomingRangedFlatCheck(): void {
    $calculator = $this->createMock(Calculator::class);
    $calculator->expects($this->once())
      ->method('rollFlatCheck')
      ->with(5)
      ->willReturn(['roll' => 3, 'success' => FALSE]);
    $rules = new RulesEngine($this->createMock(Connection::class), $calculator);
    $result = $rules->validateAttack(
      ['is_defeated' => FALSE],
      [
        'is_defeated' => FALSE,
        'entity_ref' => json_encode([
          'rage_state' => [
            'active' => TRUE,
            'spirits_interference' => TRUE,
          ],
          'features' => [
            'featEffects' => [
              'feat_overrides' => [
                'spirits-interference' => ['flat_check_dc' => 5],
              ],
            ],
          ],
        ]),
      ],
      ['type' => 'ranged']
    );

    $this->assertFalse($result['is_valid']);
    $this->assertStringContainsString("Spirits' Interference", $result['reason']);
  }

  public function testVengefulStrikeExecutesSharedStrikeAgainstTriggeringEnemy(): void {
    $participant = [
      'id' => 77,
      'entity_id' => 'barbarian-runtime',
      'entity_ref' => json_encode([
        'abilities' => ['constitution' => 18],
        'rage_state' => [
          'active' => TRUE,
          'come_and_get_me' => TRUE,
          'come_and_get_me_attackers' => ['9' => TRUE],
        ],
        'features' => [
          'featEffects' => [
            'available_actions' => [
              'at_will' => [[
                'id' => 'vengeful-strike',
                'action_cost' => 'reaction',
                'activity' => 'melee_strike',
                'trigger' => 'creature_in_reach_succeeds_or_crits_against_you',
              ]],
            ],
          ],
        ],
      ]),
    ];
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')->willReturn($participant);
    $query = $this->createMock(SelectInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($query);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('updateParticipant');
    $store->expects($this->once())->method('logAction');
    $hp = $this->createMock(HPManager::class);
    $hp->expects($this->once())
      ->method('applyTemporaryHP')
      ->with(77, 4, 'come-and-get-me', 44)
      ->willReturn(['temp_hp_after' => 4]);
    $handler = $this->getMockBuilder(ReactionHandler::class)
      ->setConstructorArgs([
        $database,
        $this->createMock(CombatCalculator::class),
        $hp,
        $store,
        $this->createMock(NumberGenerationService::class),
        $this->createMock(ConditionManager::class),
      ])
      ->onlyMethods(['processAttackOfOpportunity'])
      ->getMock();
    $trigger = [
      'actor_id' => 9,
      'target_id' => 77,
      'degree' => 'success',
    ];
    $handler->expects($this->once())
      ->method('processAttackOfOpportunity')
      ->with(77, $trigger, 9, 44)
      ->willReturn(['degree' => 'success', 'damage' => 6]);

    $result = $handler->executeReaction(77, 'vengeful-strike', $trigger, 44);

    $this->assertSame('vengeful-strike', $result['type']);
    $this->assertSame(4, $result['temporary_hp']['temp_hp_after']);
  }

}
