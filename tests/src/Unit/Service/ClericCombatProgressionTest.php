<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\ClericRuntimeService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartBTrait;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @group dungeoncrawler_content
 * @group cleric
 */
class ClericCombatProgressionTest extends UnitTestCase {

  public function testCanonicalClericCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/cleric-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(32, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'cleric',
        'features' => [
          'feats' => [[
            'id' => $id,
            'feat_params' => [
              'selected_domain' => 'healing',
              'initial_spell' => 'heal-soul',
            ],
          ]],
        ],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testRuntimeOwnsDoctrineFontDomainAndAnathemaState(): void {
    $runtime = new ClericRuntimeService();
    $state = $runtime->selectDoctrine([
      'basicInfo' => ['class' => 'cleric', 'level' => 5],
      'abilities' => ['charisma' => 16],
    ], 'warpriest');
    $this->assertSame(
      'expert',
      $state['class_proficiencies']['fortitude']
    );
    $state = $runtime->selectDeity(
      $state,
      'sarenrae',
      'Neutral Good',
      'heal',
      ['heal']
    );
    $this->assertSame(4, $state['cleric_state']['font_slots']['maximum']);
    $state = $runtime->grantDomain(
      $state,
      'sun',
      'dazzling-flash',
      'positive-luminance'
    );
    $this->assertContains(
      'dazzling-flash',
      $state['cleric_state']['focus_spells']
    );
    $this->assertSame(
      1,
      $state['resources']['focusPoints']['max']
    );
    $state = $runtime->spendFont($state, 'heal', 3);
    $this->assertSame(
      3,
      $state['cleric_state']['font_slots']['current']
    );
    $state = $runtime->setAnathemaSuspended($state, TRUE);
    $this->assertTrue($state['cleric_state']['anathema_suspended']);
    $this->expectException(\RuntimeException::class);
    $runtime->selectDoctrine($state, 'cloistered_cleric');
  }

  public function testDoctrineProgressionProjectsCorrectProficiencies(): void {
    $registry = new CharacterProgressionRegistry();
    $cloistered = $registry->buildLevelPlan(
      'cleric',
      3,
      ['subclass' => 'cloistered_cleric']
    );
    $this->assertContains(
      ['key' => 'spell_attack', 'rank' => 'expert'],
      $cloistered['proficiency_deltas']
    );
    $warpriest = $registry->buildLevelPlan(
      'cleric',
      7,
      ['subclass' => 'warpriest']
    );
    $this->assertContains(
      ['key' => 'favored_weapon', 'rank' => 'expert'],
      $warpriest['proficiency_deltas']
    );
    $level15 = $registry->buildLevelPlan(
      'cleric',
      15,
      ['subclass' => 'cloistered_cleric']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'legendary'],
      $level15['proficiency_deltas']
    );
  }

  public function testPreparedDivineCastingUsesCentralSpellTableAndFontShape(): void {
    $registry = new CharacterProgressionRegistry();
    $plan = $registry->buildLevelPlan(
      'cleric',
      5,
      ['subclass' => 'cloistered_cleric']
    );
    $this->assertSame('prepared', $plan['spellcasting_deltas']['casting_type']);
    $this->assertSame(
      'divine',
      $plan['spellcasting_deltas']['tradition']
    );
    $this->assertArrayHasKey(
      'third',
      $plan['spellcasting_deltas']['slots']
    );
  }

  public function testFontAugmentsFlowThroughCentralSpellMutationBatch(): void {
    $encounter = $this->createMock(EncounterStateService::class);
    $encounter->method('getState')->willReturn([
      'participants' => [
        [
          'id' => 1,
          'entity_id' => 'cleric',
          'entity_ref' => json_encode([
            'entity_id' => 'cleric',
            'basicInfo' => ['class' => 'cleric', 'level' => 6],
            'features' => ['featEffects' => [
              'feat_overrides' => [
                'healing-hands' => ['enabled' => TRUE],
                'communal-healing' => ['enabled' => TRUE],
                'holy-castigation' => ['enabled' => TRUE],
              ],
            ]],
          ]),
        ],
        [
          'id' => 2,
          'entity_id' => 'ally',
          'entity_ref' => '{"entity_id":"ally","traits":["living"]}',
          'hp' => 5,
        ],
      ],
    ]);
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->willReturn(4);
    $calculator = new CombatCalculator();
    $resolver = new SpellEffectResolverService(
      $encounter,
      $numbers,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($numbers, $calculator)
    );
    $batch = $resolver->resolveBatch(
      44,
      'cleric',
      ['ally'],
      [
        'id' => 'heal',
        'name' => 'Heal',
        'rank' => 2,
        'damage' => [],
        'description' => 'Restores 2d8 hit points.',
      ],
      2,
      20,
      0,
      1
    );
    $this->assertCount(2, $batch['target_results']);
    $this->assertCount(2, $batch['effect_batch']['targets']);
    $target_mutations = $batch['effect_batch']['targets'][0]['mutations'];
    $this->assertContains(
      'healing-hands',
      array_column(array_column($target_mutations, 'source'), 'action_id')
    );
    $source_mutations = $batch['effect_batch']['targets'][1]['mutations'];
    $this->assertSame(
      'communal-healing',
      $source_mutations[0]['source']['action_id']
    );
  }

  public function testChannelSmiteUsesFontSlotAndSharedDamageBatch(): void {
    $library = $this->createMock(FeatLibraryService::class);
    $library->method('getFeat')->with('channel-smite')->willReturn([
      'id' => 'channel-smite',
      'traits' => ['Divine', 'Cleric'],
    ]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.feat_library', $library);
    \Drupal::setContainer($container);
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->willReturn(4);
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 1, 'entity_id' => 'cleric'],
        ['id' => 2, 'entity_id' => 'enemy'],
      ],
    ]);
    $damage = new class {
      public array $batches = [];
      public function applyDamageBatch(
        int $encounter_id,
        string $source,
        array $damage_by_target,
        string $action_id
      ): array {
        $this->batches[] = [$source, $damage_by_target, $action_id];
        return ['target_results' => [], 'damage_packets' => []];
      }
    };
    $handler = new class($numbers, $damage, $store) {
      use EncounterPhaseHandlerRouteExecutionCorePartBTrait {
        routeFeatIntentExecution as public useFeat;
      }
      public array $persisted = [];
      public function __construct(
        public NumberGenerationService $numberGenerationService,
        public object $encounterActionExecutor,
        public CombatEncounterStore $encounterStore
      ) {
        $this->combatCalculator = new CombatCalculator();
      }
      protected function findDungeonEntityIndexByInstanceId(
        array $dungeon_data,
        string $entity_id
      ): ?int {
        return 0;
      }
      protected function loadCanonicalCharacterState(
        array $entity,
        int $campaign_id
      ): ?array {
        return [
          'basicInfo' => ['class' => 'cleric', 'level' => 6],
          'cleric_state' => [
            'divine_font' => 'harm',
            'font_slots' => [
              'current' => 2,
              'maximum' => 2,
              'spell' => 'harm',
            ],
          ],
          'features' => ['feats' => [['id' => 'channel-smite']]],
        ];
      }
      protected function persistCanonicalCharacterState(
        array $entity,
        int $campaign_id,
        array $state
      ): void {
        $this->persisted = $state;
      }
      protected function findEncounterParticipantByEntityId(
        array $encounter,
        string $entity_id
      ): ?array {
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
        return ['degree' => 'success', 'damage' => 4, 'strike' => TRUE];
      }
    };
    $game = ['turn' => ['actions_remaining' => 3], 'round' => 1];
    $dungeon = ['entities' => [['instance_id' => 'cleric']]];
    $result = $handler->useFeat(
      'cleric',
      [
        'feat_id' => 'channel-smite',
        'encounter_id' => 44,
        'target_id' => 'enemy',
        'font_spell' => 'harm',
        'font_spell_rank' => 2,
      ],
      $game,
      $dungeon,
      12
    );
    $this->assertSame(
      ['enemy' => ['void' => 8]],
      $damage->batches[0][1]
    );
    $this->assertSame(
      1,
      $handler->persisted['cleric_state']['font_slots']['current']
    );
    $this->assertSame(1, $game['turn']['actions_remaining']);
  }

}
