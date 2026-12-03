<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\dungeoncrawler_content\Service\SwashbucklerRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group swashbuckler
 */
class SwashbucklerCombatProgressionTest extends UnitTestCase {

  public function testCanonicalSwashbucklerCatalogMapsEveryFeatToOneSharedEffect(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/swashbuckler-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(7, $records);
    $ids = array_column($records, 'content_id');
    $this->assertCount(7, array_unique($ids));
    $manager = new FeatEffectManager();
    foreach ($ids as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'swashbuckler',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
    $this->assertSame(
      'active_defense',
      ClassFeatEffects::EFFECTS['dueling-parry-swashbuckler']['actions'][0]['activity']
    );
    $this->assertSame(
      'demoralize',
      ClassFeatEffects::EFFECTS['you-re-next-swashbuckler']['actions'][0]['activity']
    );
    $this->assertSame(
      2,
      ClassFeatEffects::EFFECTS['buckler-expertise']['override']['ac_bonus']
    );
    $this->assertSame(
      'end_of_your_next_turn',
      ClassFeatEffects::EFFECTS['disarming-flair']['override']['success_duration']
    );
    $this->assertSame(
      2,
      ClassFeatEffects::EFFECTS['goading-feint']['override']['success']['target_attack_penalty_against_you']
    );
    $this->assertSame(
      'wit',
      ClassFeatEffects::EFFECTS['one-for-all']['actions'][0]['grants_panache_for_style']
    );
  }

  public function testRuntimeOwnsStylePanachePreciseStrikeAndFinisherState(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(6)->willReturn(4);
    $runtime = new SwashbucklerRuntimeService($numbers);
    $state = $runtime->selectStyle([
      'basicInfo' => ['class' => 'swashbuckler', 'level' => 5],
    ], 'wit');
    $this->assertSame('wit', $state['subclass']);
    $this->assertContains('Diplomacy', $state['trained_skills']);
    $this->assertContains('bon-mot', array_column($state['features']['feats'], 'id'));

    $state = $runtime->earnPanache($state, 'Bon Mot', 'critical_success');
    $this->assertTrue($runtime->hasPanache($state));
    $this->assertSame(1, $runtime->panacheCheckBonus($state, 'bon-mot'));
    $this->assertSame(3, $runtime->preciseStrikeFlat($state));
    $this->assertSame(3, $runtime->preciseStrikeFinisherDice($state));
    $this->assertSame(1, $runtime->confidentFinisherFailureDamage($state));
    $state = $runtime->beginFinisher(
      $state,
      ['type' => 'melee', 'traits' => ['finesse']],
      4
    );
    $this->assertFalse($runtime->hasPanache($state));
    $this->assertTrue($runtime->attackLocked($state, 4));
    $this->assertFalse($runtime->attackLocked($state, 5));
    $this->assertSame(12, $runtime->rollPreciseStrikeFinisher($state));

    $this->expectException(\RuntimeException::class);
    $runtime->selectStyle($state, 'fencer');
  }

  public function testRuntimeProjectsSpeedRiposteAndExemplaryStyleEffects(): void {
    $runtime = new SwashbucklerRuntimeService();
    $state = $runtime->selectStyle([
      'basicInfo' => ['class' => 'swashbuckler', 'level' => 1],
    ], 'fencer');
    $this->assertSame(0, $runtime->movementBonus($state));
    $state = $runtime->earnPanache($state, 'feint');
    $this->assertSame(5, $runtime->movementBonus($state));
    $this->assertFalse(
      $runtime->canUseOpportuneRiposte($state, 'critical_failure', TRUE)
    );
    $this->assertSame([], $runtime->exemplaryFinisherEffect($state));

    $state['basicInfo']['level'] = 19;
    $this->assertSame(30, $runtime->movementBonus($state));
    $this->assertTrue(
      $runtime->canUseOpportuneRiposte($state, 'critical_failure', TRUE)
    );
    $this->assertSame(
      ['type' => 'flat_footed', 'duration' => 'until_your_next_turn'],
      $runtime->exemplaryFinisherEffect($state)
    );
    $state = $runtime->endEncounter($state);
    $this->assertSame(15, $runtime->movementBonus($state));
    $movement = new MovementResolverService(
      $this->createMock(HexUtilityService::class)
    );
    $this->assertSame(
      40,
      $movement->getCreatureSpeed([
        'speed' => 25,
        'entity_ref' => json_encode($state),
      ])
    );
  }

  public function testSharedStrikeResolverProjectsPreciseStrikeAndFinisher(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public array $state = [
        'basicInfo' => [
          'class' => 'swashbuckler',
          'level' => 5,
          'subclass' => 'fencer',
        ],
        'abilities' => ['strength' => 10, 'dexterity' => 18],
        'class_proficiencies' => [
          'martial_weapons' => 'expert',
          'unarmed' => 'expert',
        ],
        'swashbuckler_state' => [
          'style' => 'fencer',
          'panache' => TRUE,
        ],
        'features' => ['classFeatures' => []],
      ];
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
        return $this->state;
      }
    };
    $dungeon = ['entities' => [['instance_id' => 'swash-runtime']]];
    $weapon = $resolver->resolveWeapon(
      'swash-runtime',
      ['weapon' => ['weapon_id' => 'rapier', 'traits_override' => ['finesse']]],
      $dungeon,
      12
    );
    $this->assertSame(3, $weapon['swashbuckler_precise_strike_flat']);

    $finisher = $resolver->resolveWeapon(
      'swash-runtime',
      [
        'action_id' => 'confident-finisher',
        'weapon' => ['weapon_id' => 'rapier', 'traits_override' => ['finesse']],
      ],
      $dungeon,
      12
    );
    $this->assertSame(3, $finisher['swashbuckler_precise_strike_finisher_dice']);
    $this->assertSame(1, $finisher['confident_finisher_failure_damage']);
    $this->assertContains('Finisher', $finisher['action_traits']);
  }

  public function testSwashbucklerProgressionExposesStyleAndProficiencyCadence(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('swashbuckler', 2);
    $this->assertSame(
      1,
      count(array_filter(
        $level2['subclass_branch_requirements'],
        static fn(array $row): bool =>
          ($row['canonical_field'] ?? '') === 'style'
      ))
    );
    $expected = [
      3 => ['key' => 'fortitude', 'rank' => 'expert'],
      5 => ['key' => 'martial_weapons', 'rank' => 'expert'],
      7 => ['key' => 'light_armor', 'rank' => 'expert'],
      9 => ['key' => 'reflex', 'rank' => 'master'],
      11 => ['key' => 'perception', 'rank' => 'master'],
      13 => ['key' => 'unarmored', 'rank' => 'master'],
      17 => ['key' => 'will', 'rank' => 'master'],
    ];
    foreach ($expected as $level => $delta) {
      $plan = $registry->buildLevelPlan(
        'swashbuckler',
        $level,
        ['subclass' => 'fencer']
      );
      $this->assertContains($delta, $plan['proficiency_deltas'], "level {$level}");
    }
    for ($level = 2; $level <= 20; $level++) {
      $plan = $registry->buildLevelPlan('swashbuckler', $level, [
        'subclass' => 'fencer',
        'abilities' => ['constitution' => 12],
      ]);
      $this->assertSame(11, $plan['hp_bonus'], "level {$level}");
    }
  }

}
