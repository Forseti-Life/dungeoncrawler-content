<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\GunslingerRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group gunslinger
 */
class GunslingerCombatProgressionTest extends UnitTestCase {

  public function testCanonicalGunslingerCatalogMapsEveryFeatToOneSharedEffect(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/gunslinger-pf2e-approved.json'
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
        'class' => 'gunslinger',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
  }

  public function testRuntimeOwnsWayReloadSingularExpertiseAndCrackShot(): void {
    $runtime = new GunslingerRuntimeService();
    $state = $runtime->selectWay([
      'basicInfo' => ['class' => 'gunslinger', 'level' => 5],
    ], 'drifter');
    $this->assertSame('drifter', $state['subclass']);
    $this->assertSame('master', $runtime->singularExpertiseRank($state));
    $this->assertContains('sword-and-pistol', array_column(
      $state['features']['feats'],
      'id'
    ));
    $state['features']['featEffects']['feat_overrides']['crossbow-crack-shot'] = [
      'next_strike_precision_damage_per_die' => 1,
    ];
    $state = $runtime->reload(
      $state,
      ['weapon_id' => 'crossbow', 'group' => 'crossbow'],
      3
    );
    $this->assertTrue(
      $runtime->isLoaded(
        $state,
        ['weapon_id' => 'crossbow', 'group' => 'crossbow']
      )
    );
    $shot = $runtime->fire(
      $state,
      ['weapon_id' => 'crossbow', 'group' => 'crossbow']
    );
    $this->assertSame(10, $shot['range_bonus']);
    $this->assertSame(1, $shot['precision_per_die']);
    $this->assertFalse($runtime->isLoaded(
      $shot['character_data'],
      ['weapon_id' => 'crossbow', 'group' => 'crossbow']
    ));
    $this->expectException(\RuntimeException::class);
    $runtime->selectWay($state, 'sniper');
  }

  public function testDualWeaponReloadFeatControlsFreeHandRequirement(): void {
    $runtime = new GunslingerRuntimeService();
    $state = [
      'basicInfo' => ['class' => 'gunslinger', 'level' => 1],
      'features' => ['featEffects' => ['feat_overrides' => [
        'dual-weapon-reload-gunslinger' => [
          'reload_one_handed_ranged_without_free_hand_when_dual_wielding' => TRUE,
        ],
      ]]],
    ];
    $state = $runtime->reload(
      $state,
      ['weapon_id' => 'flintlock-pistol', 'group' => 'firearm'],
      2,
      FALSE
    );
    $this->assertTrue(
      $runtime->isLoaded(
        $state,
        ['weapon_id' => 'flintlock-pistol', 'group' => 'firearm']
      )
    );
    unset($state['features']['featEffects']['feat_overrides']);
    $this->expectException(\RuntimeException::class);
    $runtime->reload(
      $state,
      ['weapon_id' => 'flintlock-pistol', 'group' => 'firearm'],
      3,
      FALSE
    );
  }

  public function testSharedStrikeResolverUsesFirearmGroupAndCoverFireChoice(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public array $state = [
        'basicInfo' => [
          'class' => 'gunslinger',
          'level' => 5,
          'subclass' => 'pistolero',
        ],
        'abilities' => ['strength' => 10, 'dexterity' => 18],
        'class_proficiencies' => ['martial_weapons' => 'expert'],
        'weapon_group_proficiencies' => ['firearm' => 'master'],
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
    $weapon = $resolver->resolveWeapon(
      'gunslinger-runtime',
      [
        'action_id' => 'cover-fire',
        'cover_fire_choice' => 'duck',
        'weapon' => ['weapon_id' => 'flintlock-pistol'],
      ],
      ['entities' => [['instance_id' => 'gunslinger-runtime']]],
      12
    );
    $this->assertSame('firearm', $weapon['group']);
    $this->assertSame('master', $weapon['proficiency_rank']);
    $this->assertTrue($weapon['cover_fire_target_ducks']);
  }

  public function testGunslingerProgressionExposesWayAndProficiencyCadence(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('gunslinger', 2);
    $branch = array_values(array_filter(
      $level2['subclass_branch_requirements'],
      static fn(array $row): bool =>
        ($row['canonical_field'] ?? '') === 'subclass'
    ));
    $this->assertCount(1, $branch);
    $this->assertContains('drifter', $branch[0]['options']);

    $expected = [
      3 => ['key' => 'will', 'rank' => 'expert'],
      5 => ['key' => 'weapon_group:firearm', 'rank' => 'master'],
      7 => ['key' => 'perception', 'rank' => 'master'],
      11 => ['key' => 'medium_armor', 'rank' => 'expert'],
      13 => ['key' => 'weapon_group:crossbow', 'rank' => 'legendary'],
      15 => ['key' => 'reflex', 'rank' => 'master'],
    ];
    foreach ($expected as $level => $delta) {
      $plan = $registry->buildLevelPlan(
        'gunslinger',
        $level,
        ['subclass' => 'sniper']
      );
      $this->assertContains($delta, $plan['proficiency_deltas'], "level {$level}");
    }
  }

}
