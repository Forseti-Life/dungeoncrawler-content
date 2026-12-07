<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartBTrait;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\AnimalCompanionService;
use Drupal\dungeoncrawler_content\Service\RangerRuntimeService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 * @group ranger
 */
class RangerCombatProgressionTest extends UnitTestCase {

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  public function testCanonicalRangerCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/ranger-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(60, $records);
    $ids = array_column($records, 'content_id');
    $this->assertCount(60, array_unique($ids));
    $manager = new FeatEffectManager();
    foreach ($ids as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'ranger',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS);
    }
  }

  public function testRangerRuntimeOwnsPreyEdgeMapAndPrecisionState(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(8)->willReturn(5);
    $runtime = new RangerRuntimeService($numbers);
    $state = $runtime->selectEdge([
      'basicInfo' => ['class' => 'ranger', 'level' => 11],
    ], 'precision');
    $state = $runtime->huntPrey($state, ['enemy']);
    $this->assertTrue($runtime->isPrey($state, 'enemy'));
    $precision = $runtime->consumePrecisionHit($state, 'enemy', 3);
    $this->assertSame(10, $precision['damage']);
    $state = $runtime->sharePrey($precision['character_data'], 'ally');
    $this->assertSame(
      'enemy',
      $state['ranger_state']['shared_prey'][0]['target_id']
    );

    $flurry = $runtime->selectEdge([
      'basicInfo' => ['level' => 17],
    ], 'flurry');
    $flurry = $runtime->huntPrey($flurry, ['enemy']);
    $this->assertSame(
      -4,
      $runtime->resolveMapPenalty(
        $flurry,
        'enemy',
        3,
        ['is_agile' => FALSE, 'proficiency_rank' => 'master']
      )
    );
    $outwit = $runtime->selectEdge([
      'basicInfo' => ['level' => 17],
    ], 'outwit');
    $outwit = $runtime->huntPrey($outwit, ['enemy']);
    $projection = $runtime->outwitProjection(
      $outwit,
      'enemy',
      ['stealth' => 'master', 'deception' => 'expert']
    );
    $this->assertSame(4, $projection['skill_bonuses']['stealth']);
    $this->assertSame(2, $projection['armor_class']);
  }

  public function testHuntPreyAndWardenBoonPersistCanonicalState(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->willReturnCallback(
      static fn(string $id): array => ['id' => $id, 'traits' => ['Ranger']]
    );
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 77,
        'entity_id' => 'ranger-runtime',
        'entity_ref' => '{}',
      ]],
    ]);
    $handler = new class($store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public RangerRuntimeService $rangerRuntime;
      public array $state = [];
      public function __construct(public CombatEncounterStore $encounterStore) {
        $this->rangerRuntime = new RangerRuntimeService();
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
    $handler->state = [
      'basicInfo' => ['class' => 'ranger', 'level' => 14, 'subclass' => 'flurry'],
      'features' => [
        'classFeatures' => [['id' => 'hunt-prey'], ['id' => 'hunters-edge']],
        'feats' => [
          ['id' => 'double-prey'],
          ['id' => 'shared-prey'],
          ['id' => 'warden-s-boon'],
        ],
        'featEffects' => [
          'feat_overrides' => [
            'double-prey' => ['maximum_prey' => 2],
          ],
        ],
      ],
    ];
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'ranger-runtime']]];
    $hunt = $handler->useFeat(
      'ranger-runtime',
      [
        'feat_id' => 'hunt-prey',
        'encounter_id' => 44,
        'target_ids' => ['enemy-a', 'enemy-b'],
      ],
      $game,
      $dungeon,
      12
    );
    $this->assertSame(
      ['enemy-a', 'enemy-b'],
      $hunt['result']['ranger_state']['prey']
    );
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $share = $handler->useFeat(
      'ranger-runtime',
      [
        'feat_id' => 'warden-s-boon',
        'encounter_id' => 44,
        'target_id' => 'ally',
        'prey_target_id' => 'enemy-a',
      ],
      $game,
      $dungeon,
      12
    );
    $this->assertSame('ally', $share['result']['shared_prey'][0]['ally_id']);
  }

  public function testRangerProgressionExposesEdgeAndCanonicalMilestones(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $first = $registry->buildLevelPlan('ranger', 2);
    $this->assertSame(
      'subclass',
      $first['subclass_branch_requirements'][0]['canonical_field']
    );
    $level5 = $registry->buildLevelPlan(
      'ranger',
      5,
      ['subclass' => 'precision']
    );
    $this->assertContains(
      ['key' => 'martial_weapons', 'rank' => 'expert'],
      $level5['proficiency_deltas']
    );
    $level13 = $registry->buildLevelPlan(
      'ranger',
      13,
      ['subclass' => 'precision']
    );
    $this->assertContains(
      ['key' => 'unarmed', 'rank' => 'master'],
      $level13['proficiency_deltas']
    );
    $level19 = $registry->buildLevelPlan(
      'ranger',
      19,
      ['subclass' => 'precision']
    );
    $this->assertContains(
      ['key' => 'medium_armor', 'rank' => 'master'],
      $level19['proficiency_deltas']
    );
  }

  public function testTwinTakedownUsesSharedCompoundStrikeAndDamageConsumer(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('twin-takedown')->willReturn([
      'id' => 'twin-takedown',
      'traits' => ['Flourish', 'Ranger'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 77, 'entity_id' => 'ranger-runtime', 'entity_ref' => '{}', 'attacks_this_turn' => 0],
        ['id' => 88, 'entity_id' => 'prey', 'entity_ref' => '{}'],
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
          'basicInfo' => ['class' => 'ranger', 'level' => 4],
          'ranger_state' => ['edge' => 'flurry', 'prey' => ['prey']],
          'features' => [
            'feats' => [['id' => 'twin-takedown']],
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
          'damage' => 6,
          'damage_type' => 'slashing',
          'target_id' => $target_id,
        ];
      }
    };
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 2];
    $dungeon = ['entities' => [['instance_id' => 'ranger-runtime']]];
    $result = $handler->useFeat(
      'ranger-runtime',
      [
        'feat_id' => 'twin-takedown',
        'encounter_id' => 44,
        'target_id' => 'prey',
        'weapons' => [
          ['weapon_id' => 'shortsword'],
          ['weapon_id' => 'dagger'],
        ],
      ],
      $game,
      $dungeon,
      12
    );
    $this->assertSame(
      ['prey' => ['slashing' => 12]],
      $effect_application->batches[0][1]
    );
    $this->assertCount(2, $result['result']['strikes']);
    $this->assertSame(2, $game['turn']['actions_remaining']);
  }

  public function testRangerCompanionAdvancementAndPreyProjectionStayShared(): void {
    $service = new AnimalCompanionService(
      $this->createMock(\Drupal\Core\Database\Connection::class)
    );
    $stage = (new \ReflectionClass($service))->getMethod('resolveStage');
    $this->assertSame('mature', $stage->invoke($service, [
      'features' => ['feats' => [['id' => 'mature-animal-companion']]],
    ]));
    $this->assertSame('mature', $stage->invoke($service, [
      'features' => ['feats' => [['id' => 'specialized-companion']]],
    ]));
  }

  public function testCompanionEditingPreservesZeroHealth(): void {
    foreach ([0, NULL] as $current_hp) {
      $character = [
        'basicInfo' => ['level' => 1],
        'features' => ['feats' => [['id' => 'animal-companion']]],
      ];
      if ($current_hp !== NULL) {
        $character['animal_companion'] = ['species_id' => 'wolf', 'current_hp' => $current_hp];
      }
      $statement = $this->getMockBuilder(\stdClass::class)->addMethods(['fetchObject'])->getMock();
      $statement->method('fetchObject')->willReturn((object) ['character_data' => json_encode($character)]);
      $select = $this->getMockBuilder(\stdClass::class)->addMethods(['fields', 'condition', 'execute'])->getMock();
      $select->method('fields')->willReturnSelf();
      $select->method('condition')->willReturnSelf();
      $select->method('execute')->willReturn($statement);
      $persisted = [];
      $update = $this->getMockBuilder(\stdClass::class)->addMethods(['fields', 'condition', 'execute'])->getMock();
      $update->method('fields')->willReturnCallback(function (array $fields) use (&$persisted, $update) {
        $persisted = $fields;
        return $update;
      });
      $update->method('condition')->willReturnSelf();
      $database = $this->createMock(\Drupal\Core\Database\Connection::class);
      $database->method('select')->willReturn($select);
      $database->method('update')->willReturn($update);
      $service = new AnimalCompanionService($database);

      $result = $service->createCompanion('42', ['species_id' => 'wolf']);
      $stored = json_decode($persisted['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertTrue($result['success']);
      $this->assertSame($current_hp ?? $result['companion']['stats']['maxHp'], $result['companion']['stats']['currentHp']);
      $this->assertSame($result['companion']['stats']['currentHp'], $stored['animal_companion']['current_hp']);
    }
  }

}
