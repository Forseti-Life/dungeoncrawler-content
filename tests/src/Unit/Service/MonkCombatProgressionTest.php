<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartBTrait;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\MonkRuntimeService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 * @group monk
 */
class MonkCombatProgressionTest extends UnitTestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testCanonicalMonkCatalogMapsEveryFeatToOneSharedEffectContract(): void {
    $path = dirname(__DIR__, 4) . '/content/feats/monk-pf2e-approved.json';
    $payload = json_decode((string) file_get_contents($path), TRUE);
    $records = $payload['records'] ?? [];
    $this->assertCount(60, $records);
    $ids = array_column($records, 'content_id');
    $this->assertCount(60, array_unique($ids));

    $manager = new FeatEffectManager();
    foreach ($ids as $feat_id) {
      $effects = $manager->buildEffectState([
        'class' => 'monk',
        'features' => ['feats' => [['id' => $feat_id]]],
      ]);
      $this->assertContains($feat_id, $effects['applied_feats'], $feat_id);
      $this->assertArrayHasKey(
        $feat_id,
        ClassFeatEffects::EFFECTS,
        $feat_id . ' must use the shared class effect authority.'
      );
    }
    $this->assertArrayNotHasKey('gorilla-stance', ClassFeatEffects::EFFECTS);
    $this->assertArrayNotHasKey('stumbling-stance', ClassFeatEffects::EFFECTS);
  }

  public function testMonkKiAndPathToPerfectionStateIsCanonical(): void {
    $runtime = new MonkRuntimeService();
    $state = $runtime->initialize([
      'class' => 'monk',
      'level' => 1,
    ]);
    $this->assertSame(1, $state['monk_state']['focus_pool']['current']);
    $state = $runtime->grantKiSpell($state, 'ki-strike');
    $state = $runtime->spendFocusPoint($state, 'ki-strike');
    $state = $runtime->spendFocusPoint($state, 'ki-strike');
    $this->assertSame(0, $state['monk_state']['focus_pool']['current']);
    $state = $runtime->refocus($state, TRUE, FALSE);
    $this->assertSame(2, $state['monk_state']['focus_pool']['current']);

    $state = $runtime->selectSavePath($state, 'fortitude');
    $state = $runtime->selectSavePath($state, 'will');
    $state = $runtime->selectSavePath($state, 'fortitude', TRUE);
    $this->assertSame(
      ['fortitude', 'will'],
      $state['monk_state']['save_paths']
    );
    $this->assertSame(
      'fortitude',
      $state['monk_state']['legendary_save_path']
    );

    $this->expectException(\RuntimeException::class);
    $runtime->selectSavePath($state, 'reflex');
  }

  public function testMonkStanceWeaponProfilesFeedSharedStrikeResolver(): void {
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
      'basicInfo' => ['class' => 'monk', 'level' => 6],
      'abilities' => ['strength' => 16, 'dexterity' => 18],
      'class_proficiencies' => ['unarmed' => 'expert'],
      'stance_state' => [
        'active_stances' => [['stance_id' => 'tiger-stance']],
      ],
      'features' => ['classFeatures' => []],
    ];
    $weapon = $resolver->resolveWeapon(
      'monk-runtime',
      ['uses_unarmed' => TRUE, 'weapon' => []],
      ['entities' => [['instance_id' => 'monk-runtime']]],
      12
    );
    $this->assertSame('tiger-claw', $weapon['weapon_id']);
    $this->assertSame('1d8+3', $weapon['damage_dice']);
    $this->assertSame('slashing', $weapon['damage_type']);
    $this->assertTrue($weapon['is_agile']);
    $this->assertSame('tiger-stance', $weapon['stance_id']);

    $engine = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $ac = (new \ReflectionClass($engine))->getMethod('resolveMonkStanceArmorClass');
    $resistance = (new \ReflectionClass($engine))->getMethod('resolveMonkStanceResistance');
    $ironblood = [
      'level' => 16,
      'stance_state' => [
        'active_stances' => [['stance_id' => 'ironblood-stance']],
      ],
    ];
    $this->assertSame(4, $resistance->invoke($engine, $ironblood));
    $mountain = [
      'stance_state' => [
        'active_stances' => [['stance_id' => 'mountain-stance']],
      ],
    ];
    $this->assertSame(4, $ac->invoke($engine, $mountain));
  }

  public function testFlurryCombinesTwoSharedUnarmedStrikesIntoOneDamagePacket(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('flurry-of-blows')->willReturn([
      'id' => 'flurry-of-blows',
      'traits' => ['Flourish', 'Monk'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'monk-runtime', 'entity_ref' => '{}', 'attacks_this_turn' => 0],
        ['id' => 88, 'entity_id' => 'enemy', 'entity_ref' => '{}'],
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
        return ['target_results' => [['new_hp' => 6]], 'damage_packets' => []];
      }
    };
    $handler = new class($store, $effect_application) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public object $encounterActionExecutor
      ) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'monk', 'level' => 5],
          'features' => ['feats' => [['id' => 'flurry-of-blows']]],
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
          'damage' => 7,
          'damage_type' => 'bludgeoning',
        ];
      }
    };
    $game = [
      'turn' => ['actions_remaining' => 3, 'attacks_this_turn' => 0],
      'round' => 1,
    ];
    $dungeon = ['entities' => [['instance_id' => 'monk-runtime']]];
    $result = $handler->useFeat(
      'monk-runtime',
      [
        'feat_id' => 'flurry-of-blows',
        'encounter_id' => 44,
        'target_id' => 'enemy',
      ],
      $game,
      $dungeon,
      12
    );
    $this->assertCount(2, $result['result']['strikes']);
    $this->assertSame(14, $result['result']['combined_damage']);
    $this->assertSame(
      ['enemy' => ['bludgeoning' => 14]],
      $effect_application->batches[0][1]
    );
    $this->assertSame(2, $game['turn']['actions_remaining']);
  }

  public function testMonkProgressionPlansExposeKiPathsAndMilestones(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('monk', 2);
    $this->assertSame(10, $level2['hp_bonus']);
    $this->assertSame(
      1,
      $level2['focus_or_class_resource_deltas']['focus_pool_start']
    );
    $level7 = $registry->buildLevelPlan('monk', 7);
    $this->assertSame(
      'monk_save_path_1',
      $level7['subclass_branch_requirements'][0]['canonical_field']
    );
    $level11 = $registry->buildLevelPlan('monk', 11, [
      'monk_state' => ['save_paths' => ['fortitude']],
    ]);
    $this->assertSame(
      ['reflex', 'will'],
      $level11['subclass_branch_requirements'][0]['options']
    );
    $level13 = $registry->buildLevelPlan('monk', 13, [
      'monk_state' => ['save_paths' => ['fortitude', 'will']],
    ]);
    $this->assertContains(
      ['key' => 'unarmed', 'rank' => 'master'],
      $level13['proficiency_deltas']
    );
    $level15 = $registry->buildLevelPlan('monk', 15, [
      'monk_state' => ['save_paths' => ['fortitude', 'will']],
    ]);
    $this->assertSame(
      ['fortitude', 'will'],
      $level15['subclass_branch_requirements'][0]['options']
    );
  }

  public function testMonkAreaFeatsUseSharedTemplateWithoutRageDependency(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('dragon-roar')->willReturn([
      'id' => 'dragon-roar',
      'traits' => ['Auditory', 'Emotion', 'Fear', 'Mental'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'monk-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $executor = $this->createMock(EncounterActionExecutor::class);
    $executor->expects($this->once())
      ->method('processAreaFeat')
      ->with(
        44,
        'monk-runtime',
        $this->callback(static function (array $params): bool {
          return ($params['area_template']['shape'] ?? '') === 'emanation'
            && ($params['area_template']['size_ft'] ?? 0) === 15
            && ($params['save_type'] ?? '') === 'will';
        }),
        $this->anything(),
        $this->anything()
      )
      ->willReturn(['target_refs' => ['enemy'], 'mutations' => []]);
    $handler = new class($store, $executor) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public EncounterActionExecutor $encounterActionExecutor
      ) {}
      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => ['class' => 'monk', 'level' => 6],
          'stance_state' => [
            'active_stances' => [['stance_id' => 'dragon-stance']],
          ],
          'features' => ['feats' => [['id' => 'dragon-roar']]],
        ];
      }
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        return $encounter['participants'][0] ?? NULL;
      }
    };
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'monk-runtime']]];
    $result = $handler->useFeat(
      'monk-runtime',
      ['feat_id' => 'dragon-roar', 'encounter_id' => 44],
      $game,
      $dungeon,
      12
    );
    $this->assertSame(['enemy'], $result['result']['target_refs']);
    $this->assertSame(2, $game['turn']['actions_remaining']);
  }

  public function testMonkMovementUsesIncredibleMovementAndMountainPenalty(): void {
    $movement = new MovementResolverService(
      $this->createMock(\Drupal\dungeoncrawler_content\Service\HexUtilityService::class)
    );
    $base = [
      'speed' => 25,
      'entity_ref' => json_encode([
        'class' => 'monk',
        'level' => 11,
        'stance_state' => ['active_stances' => []],
      ]),
    ];
    $this->assertSame(45, $movement->getCreatureSpeed($base));
    $base['entity_ref'] = json_encode([
      'class' => 'monk',
      'level' => 11,
      'stance_state' => [
        'active_stances' => [['stance_id' => 'mountain-stance']],
      ],
    ]);
    $this->assertSame(40, $movement->getCreatureSpeed($base));
  }

  public function testMonkReactionStancesAndMovementTriggersUseSharedMatcher(): void {
    $reflection = new \ReflectionClass(ReactionHandler::class);
    $handler = $reflection->newInstanceWithoutConstructor();
    $match = $reflection->getMethod('featReactionTriggerMatches');
    $reactor = [
      'id' => 77,
      'position_q' => 0,
      'position_r' => 0,
      'entity_ref' => json_encode([
        'stance_state' => [
          'active_stances' => [['stance_id' => 'crane-stance']],
        ],
      ]),
    ];
    $encounter = ['participants' => [
      $reactor,
      ['id' => 9, 'position_q' => 1, 'position_r' => 0],
    ]];
    $this->assertTrue($match->invoke(
      $handler,
      [
        'id' => 'crane-flutter',
        'trigger' => 'targeted_by_visible_melee_attack',
        'requirements' => ['active_stance' => 'crane-stance'],
      ],
      ['type' => 'strike', 'target_id' => 77, 'degree' => 'success'],
      $reactor,
      9,
      $encounter
    ));
    $this->assertTrue($match->invoke(
      $handler,
      ['id' => 'stand-still', 'trigger' => 'enemy_within_reach_uses_move_or_leaves'],
      ['type' => 'move', 'target_id' => 0],
      $reactor,
      9,
      $encounter
    ));
  }

}
