<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ChampionRuntimeService;
use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartBTrait;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\AnimalCompanionService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 * @group champion
 */
class ChampionCombatProgressionTest extends UnitTestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testCanonicalChampionCatalogCoversAllApprovedFeatsThroughSharedEffects(): void {
    $path = dirname(__DIR__, 4) . '/content/feats/champion-pf2e-approved.json';
    $payload = json_decode((string) file_get_contents($path), TRUE);
    $records = $payload['records'] ?? [];
    $this->assertCount(50, $records);
    $ids = array_map(static fn(array $record): string => $record['content_id'], $records);
    $this->assertCount(50, array_unique($ids));

    $manager = new FeatEffectManager();
    foreach ($ids as $feat_id) {
      $effects = $manager->buildEffectState([
        'class' => 'champion',
        'features' => ['feats' => [['id' => $feat_id]]],
      ]);
      $this->assertContains($feat_id, $effects['applied_feats'], $feat_id);
      $this->assertArrayNotHasKey('todo', $effects, $feat_id);
    }
    $this->assertArrayNotHasKey(
      'attack-of-opportunity',
      ClassFeatEffects::EFFECTS,
      'The shared Fighter reaction remains the single AoO authority.'
    );
  }

  public function testChampionRuntimeValidatesCauseAlignmentFocusCodeAndAllies(): void {
    $runtime = new ChampionRuntimeService();
    $state = $runtime->initialize([
      'class' => 'champion',
      'level' => 10,
      'subclass' => 'paladin',
      'deity' => 'Iomedae',
      'alignment' => 'Lawful Good',
    ]);
    $this->assertSame('retributive-strike', $state['champion_state']['reaction_id']);
    $this->assertSame(1, $state['champion_state']['focus_pool']['current']);
    $this->assertSame(12, $state['champion_state']['reaction_resistance']);

    $state = $runtime->selectDivineAlly($state, 'shield');
    $state = $runtime->grantDevotionSpell($state, 'litany-against-wrath');
    $state = $runtime->spendFocusPoint($state, 'lay-on-hands');
    $state = $runtime->spendFocusPoint($state, 'litany-against-wrath');
    $this->assertSame(0, $state['champion_state']['focus_pool']['current']);
    $state = $runtime->refocus($state, TRUE);
    $this->assertSame(2, $state['champion_state']['focus_pool']['current']);

    $state = $runtime->violateCode($state, 'deliberately harmed an innocent');
    $this->assertTrue($runtime->isSuspended($state));
    $state = $runtime->atone($state);
    $this->assertFalse($runtime->isSuspended($state));
    $this->assertSame(['shield'], $state['champion_state']['divine_allies']);

    $this->expectException(\RuntimeException::class);
    $runtime->initialize([
      'class' => 'champion',
      'subclass' => 'paladin',
      'alignment' => 'Chaotic Good',
    ]);
  }

  public function testChampionReactionsUseOneCauseSelectedRuntimeContract(): void {
    $runtime = new ChampionRuntimeService();
    $paladin = $runtime->initialize([
      'level' => 5,
      'subclass' => 'paladin',
    ]);
    $result = $runtime->resolveReaction($paladin, [
      'damage' => 20,
      'actor_entity_id' => 'enemy',
      'enemy_in_reach' => TRUE,
    ]);
    $this->assertSame(7, $result['ally_damage_prevented']);
    $this->assertTrue($result['strike_allowed']);

    $redeemer = $runtime->initialize([
      'level' => 8,
      'subclass' => 'redeemer',
    ]);
    $redemption = $runtime->resolveReaction($redeemer, [
      'damage' => 9,
      'weight_of_guilt' => TRUE,
    ]);
    $this->assertSame('stupefied', $redemption['enemy_conditions'][0]['condition']);
    $this->assertSame(2, $redemption['enemy_conditions'][0]['value']);

    $liberator = $runtime->initialize([
      'level' => 4,
      'subclass' => 'liberator',
    ]);
    $freedom = $runtime->resolveReaction($liberator, [
      'damage' => 3,
      'ally_grabbed_or_restrained' => TRUE,
    ]);
    $this->assertTrue($freedom['free_escape_attempt']);
    $this->assertTrue($freedom['free_step']);
  }

  public function testRedeemerReactionHealsAllyAndAppliesSharedCondition(): void {
    $origin_h3 = '8e754e64992d6df';
    $player_h3 = H3SpatialHelper::h3CellAtOffset($origin_h3, 1, 0);
    $enemy_h3 = H3SpatialHelper::h3CellAtOffset($origin_h3, 2, 0);
    $database = $this->createMock(\Drupal\Core\Database\Connection::class);
    $calculator = $this->createMock(CombatCalculator::class);
    $number = $this->createMock(NumberGenerationService::class);
    $conditions = $this->createMock(ConditionManager::class);
    $hp = $this->createMock(HPManager::class);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'team' => 'player', 'position_h3' => $origin_h3],
        ['id' => 88, 'team' => 'player', 'position_h3' => $player_h3],
        ['id' => 9, 'team' => 'enemy', 'position_h3' => $enemy_h3],
      ],
    ]);
    $runtime = new ChampionRuntimeService();
    $state = $runtime->initialize([
      'level' => 7,
      'subclass' => 'redeemer',
    ]);
    $reactor = [
      'id' => 77,
      'team' => 'player',
      'entity_ref' => json_encode($state),
      'position_h3' => $origin_h3,
    ];
    $handler = new class(
      $database,
      $calculator,
      $hp,
      $store,
      $number,
      $conditions
    ) extends ReactionHandler {
      protected function applyReactionHealingBatch(
        int $source_participant_id,
        int $target_participant_id,
        int $encounter_id,
        int $amount,
        string $action_id
      ): array {
        return ['healing_applied' => $amount, 'new_hp' => 20];
      }
      protected function applyReactionMutationBatch(
        int $source_participant_id,
        int $target_participant_id,
        int $encounter_id,
        array $mutations,
        string $action_id
      ): array {
        return ['target_results' => [['mutations' => []]]];
      }
    };
    $method = (new \ReflectionClass($handler))->getMethod('processChampionReaction');

    $result = $method->invoke(
      $handler,
      $reactor,
      [
        'actor_id' => 9,
        'actor_entity_id' => 'enemy',
        'target_id' => 88,
        'damage' => 9,
      ],
      44
    );

    $this->assertSame(9, $result['ally_damage_prevented']);
    $this->assertSame('glimpse-of-redemption', $result['reaction_id']);
  }

  public function testLayOnHandsConsumesFocusAndUsesSharedHealingConsumer(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('lay-on-hands')->willReturn([
      'id' => 'lay-on-hands',
      'traits' => ['Healing'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);

    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'champion-runtime', 'entity_ref' => '{}'],
        ['id' => 88, 'entity_id' => 'ally', 'entity_ref' => '{}'],
      ],
    ]);
    $store->expects($this->once())->method('updateParticipant');
    $hp = $this->createMock(HPManager::class);
    $conditions = $this->createMock(ConditionManager::class);
    $effect_application = new class {
      public function applyParticipantMutationBatch(
        int $encounter_id,
        string $source,
        array $targets,
        string $action_id
      ): array {
        return ['target_results' => [[
          'mutations' => [[
            'kind' => 'heal',
            'healing_result' => [
              'healing_applied' => 18,
              'new_hp' => 30,
            ],
          ]],
        ]]];
      }
    };

    $handler = new class($store, $hp, $conditions, $effect_application) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }

      public ChampionRuntimeService $championRuntime;

      public function __construct(
        public CombatEncounterStore $encounterStore,
        public HPManager $hpManager,
        public ConditionManager $conditionManager,
        public object $encounterActionExecutor
      ) {
        $this->championRuntime = new ChampionRuntimeService();
      }

      protected function findDungeonEntityIndexByInstanceId(array $dungeon_data, string $entity_id): ?int {
        return 0;
      }

      protected function loadCanonicalCharacterState(array $entity, int $campaign_id): ?array {
        return [
          'basicInfo' => [
            'class' => 'champion',
            'level' => 5,
            'subclass' => 'paladin',
          ],
          'subclass' => 'paladin',
          'deity' => 'Iomedae',
          'alignment' => 'Lawful Good',
          'features' => [
            'classFeatures' => [['id' => 'lay-on-hands']],
          ],
        ];
      }

      public array $persisted = [];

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
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'champion-runtime']]];
    $result = $handler->useFeat(
      'champion-runtime',
      [
        'feat_id' => 'lay-on-hands',
        'encounter_id' => 44,
        'target_id' => 'ally',
      ],
      $game,
      $dungeon,
      12
    );

    $this->assertSame(18, $result['result']['lay_on_hands']['healing_applied']);
    $this->assertSame(0, $result['result']['champion_state']['focus_pool']['current']);
    $this->assertSame(2, $game['turn']['actions_remaining']);
  }

  public function testChampionProgressionPlansExposeCauseAllyFocusAndMilestones(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('champion', 2, ['subclass' => 'redeemer']);
    $this->assertSame(10, $level2['hp_bonus']);
    $this->assertSame(1, $level2['focus_or_class_resource_deltas']['focus_pool_start']);
    $this->assertSame([], $level2['subclass_branch_requirements']);

    $level3 = $registry->buildLevelPlan('champion', 3, ['subclass' => 'redeemer']);
    $this->assertSame(
      'divine_ally',
      $level3['subclass_branch_requirements'][0]['canonical_field']
    );
    $level5 = $registry->buildLevelPlan('champion', 5, ['subclass' => 'redeemer']);
    $this->assertContains(
      ['key' => 'simple_weapons', 'rank' => 'expert'],
      $level5['proficiency_deltas']
    );
    $level17 = $registry->buildLevelPlan(
      'champion',
      17,
      ['subclass' => 'redeemer', 'divine_ally' => 'shield']
    );
    $this->assertContains(
      ['key' => 'heavy_armor', 'rank' => 'legendary'],
      $level17['proficiency_deltas']
    );
    $level19 = $registry->buildLevelPlan(
      'champion',
      19,
      ['subclass' => 'redeemer', 'divine_ally' => 'shield']
    );
    $this->assertContains(
      'heros-defiance',
      array_column($level19['auto_grants'], 'id')
    );
    for ($level = 2; $level <= 20; $level++) {
      $plan = $registry->buildLevelPlan('champion', $level, [
        'subclass' => 'redeemer',
        'divine_ally' => 'shield',
        'abilities' => ['constitution' => 14],
      ]);
      $this->assertSame(12, $plan['hp_bonus'], "level {$level}");
    }
  }

  public function testChampionAuraShieldAndMovementConsumersResolveSharedEffects(): void {
    $origin_h3 = '8e754e64992d6df';
    $ally_h3 = H3SpatialHelper::h3CellAtOffset($origin_h3, 1, 0);
    $engine = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $resolve_aura = (new \ReflectionClass($engine))
      ->getMethod('resolveChampionAuraResistance');
    $target = [
      'id' => 88,
      'team' => 'player',
      'position_h3' => $ally_h3,
    ];
    $ally = [
      'id' => 77,
      'team' => 'player',
      'position_h3' => $origin_h3,
      'entity_ref' => json_encode([
        'features' => [
          'featEffects' => [
            'feat_overrides' => [
              'aura-of-life' => ['resistance' => ['negative' => 5]],
            ],
          ],
        ],
      ]),
    ];
    $this->assertSame(
      5,
      $resolve_aura->invoke($engine, $target, [], [$ally], 'negative')
    );

    $reaction = (new \ReflectionClass(ReactionHandler::class))
      ->newInstanceWithoutConstructor();
    $resolve_shield = (new \ReflectionClass($reaction))
      ->getMethod('resolveShieldStats');
    $shield = $resolve_shield->invoke($reaction, [
      'entity_ref' => json_encode([
        'champion_state' => ['divine_allies' => ['shield']],
        'shield' => ['hardness' => 5, 'hp' => 20, 'bt' => 10],
        'features' => [
          'featEffects' => [
            'feat_overrides' => ['shield-paragon' => ['always_raised' => TRUE]],
          ],
        ],
      ]),
    ]);
    $this->assertSame(7, $shield['hardness']);
    $this->assertSame(60, $shield['hp']);
    $this->assertSame(30, $shield['bt']);
  }

  public function testCelestialMountAndFormUseExistingCompanionAndMovementAuthorities(): void {
    $companion = new AnimalCompanionService(
      $this->createMock(\Drupal\Core\Database\Connection::class)
    );
    $resolve_stage = (new \ReflectionClass($companion))
      ->getMethod('resolveStage');
    $stage = $resolve_stage->invoke($companion, [
      'features' => [
        'feats' => [
          ['id' => 'loyal-warhorse'],
          ['id' => 'imposing-destrier'],
          ['id' => 'auspicious-mount'],
          ['id' => 'celestial-mount'],
        ],
      ],
    ]);
    $this->assertSame('mature', $stage);

    $movement = new MovementResolverService(
      $this->createMock(\Drupal\dungeoncrawler_content\Service\HexUtilityService::class)
    );
    $speed = $movement->getCreatureSpeed([
      'speed' => 25,
      'entity_ref' => json_encode([
        'features' => [
          'featEffects' => [
            'feat_overrides' => [
              'celestial-form' => ['fly_speed_equals_speed' => TRUE],
            ],
          ],
        ],
      ]),
    ], 'fly');
    $this->assertSame(25, $speed);
  }

}
