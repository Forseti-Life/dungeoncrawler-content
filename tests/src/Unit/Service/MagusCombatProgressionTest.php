<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\MagusRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group magus
 */
class MagusCombatProgressionTest extends UnitTestCase {

  public function testCanonicalMagusCatalogMapsEveryFeatToOneSharedEffect(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/magus-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(2, $records);
    $ids = array_column($records, 'content_id');
    $this->assertCount(2, array_unique($ids));
    $manager = new FeatEffectManager();
    foreach ($ids as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'magus',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
    $this->assertSame(
      'active_defense',
      ClassFeatEffects::EFFECTS['raise-a-tome']['actions'][0]['activity']
    );
  }

  public function testRuntimeOwnsStudySpellstrikeAndCascadeState(): void {
    $runtime = new MagusRuntimeService();
    $state = $runtime->selectStudy([
      'basicInfo' => ['class' => 'magus', 'level' => 7],
    ], 'laughing-shadow');
    $this->assertSame(
      TRUE,
      $runtime->hybridStudyProjection($state)['darkvision']
    );
    $state = $runtime->rechargeSpellstrike($state, 'shocking-grasp', 2);
    $this->assertTrue(
      $state['magus_state']['spellstrike']['charged']
    );
    $strike = $runtime->useSpellstrike($state);
    $this->assertSame('shocking-grasp', $strike['spell_id']);
    $this->assertSame(2, $strike['spell_rank']);
    $this->assertFalse(
      $strike['character_data']['magus_state']['spellstrike']['charged']
    );
    $state = $runtime->enterArcaneCascade(
      $strike['character_data'],
      'electricity'
    );
    $this->assertSame(2, $runtime->cascadeDamage($state));
    $state = $runtime->exitArcaneCascade($state);
    $this->assertSame(0, $runtime->cascadeDamage($state));
    $this->expectException(\RuntimeException::class);
    $runtime->selectStudy($state, 'inexorable-iron');
  }

  public function testSharedResolverProjectsSpellstrikeAndArcaneFists(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public array $state = [
        'basicInfo' => [
          'class' => 'magus',
          'level' => 5,
          'subclass' => 'starlit-span',
        ],
        'abilities' => ['strength' => 10, 'dexterity' => 18],
        'class_proficiencies' => [
          'martial_weapons' => 'expert',
          'unarmed' => 'expert',
        ],
        'features' => [
          'classFeatures' => [],
          'featEffects' => [
            'feat_overrides' => [
              'arcane-fists' => ['fist_damage_die' => '1d6'],
            ],
          ],
        ],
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
    $fist = $resolver->resolveWeapon(
      'magus-runtime',
      ['uses_unarmed' => TRUE],
      ['entities' => [['instance_id' => 'magus-runtime']]],
      12
    );
    $this->assertSame('1d6', $fist['damage_dice']);
    $this->assertContains('arcane', $fist['traits']);

    $strike = $resolver->resolveWeapon(
      'magus-runtime',
      [
        'action_id' => 'spellstrike',
        'spellstrike_spell_id' => 'shocking-grasp',
        'spellstrike_spell_rank' => 2,
        'spellstrike_spell_damage' => 8,
        'weapon' => ['weapon_id' => 'longsword'],
      ],
      ['entities' => [['instance_id' => 'magus-runtime']]],
      12
    );
    $this->assertSame(2, $strike['action_cost']);
    $this->assertSame('shocking-grasp', $strike['spellstrike_spell_id']);
    $this->assertSame(8, $strike['spellstrike_spell_damage']);
  }

  public function testMagusProgressionExposesStudyCastingAndProficiencyCadence(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('magus', 2);
    $branch = array_values(array_filter(
      $level2['subclass_branch_requirements'],
      static fn(array $row): bool =>
        ($row['canonical_field'] ?? '') === 'subclass'
    ));
    $this->assertCount(1, $branch);
    $this->assertContains('starlit-span', $branch[0]['options']);
    $this->assertSame(
      2,
      $level2['spellcasting_deltas']['slots']['first'] ?? 0
    );
    $expected = [
      3 => ['key' => 'perception', 'rank' => 'expert'],
      5 => ['key' => 'martial_weapons', 'rank' => 'expert'],
      7 => ['key' => 'medium_armor', 'rank' => 'expert'],
      9 => ['key' => 'spell_attack', 'rank' => 'expert'],
      13 => ['key' => 'unarmored', 'rank' => 'master'],
      15 => ['key' => 'spell_dc', 'rank' => 'master'],
    ];
    foreach ($expected as $level => $delta) {
      $plan = $registry->buildLevelPlan(
        'magus',
        $level,
        ['subclass' => 'laughing-shadow']
      );
      $this->assertContains($delta, $plan['proficiency_deltas'], "level {$level}");
    }
  }

}
