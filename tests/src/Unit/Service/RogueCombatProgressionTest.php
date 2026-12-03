<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\RogueRuntimeService;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartCTrait;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group rogue
 */
class RogueCombatProgressionTest extends UnitTestCase {

  public function testCanonicalRogueCatalogMapsEveryFeatToOneSharedEffect(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/rogue-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(52, $records);
    $ids = array_column($records, 'content_id');
    $this->assertCount(52, array_unique($ids));
    $manager = new FeatEffectManager();
    foreach ($ids as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'rogue',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
    $this->assertArrayNotHasKey(
      'eldritch-trickster-racket',
      ClassFeatEffects::EFFECTS
    );
    $this->assertArrayNotHasKey(
      'mastermind-racket',
      ClassFeatEffects::EFFECTS
    );
  }

  public function testRogueRuntimeOwnsRacketSneakAttackAndDebilitationState(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(6)->willReturn(4);
    $runtime = new RogueRuntimeService($numbers);
    $state = $runtime->selectRacket([
      'basicInfo' => ['class' => 'rogue', 'level' => 11],
    ], 'thief');
    $weapon = [
      'type' => 'melee',
      'category' => 'martial',
      'traits' => ['finesse'],
    ];
    $this->assertTrue(
      $runtime->qualifiesForSneakAttack($state, $weapon)
    );
    $this->assertFalse(
      $runtime->qualifiesForSneakAttack(
        $state,
        ['type' => 'ranged', 'category' => 'simple', 'is_thrown' => TRUE]
      )
    );
    $ruffian = $runtime->selectRacket(
      $state,
      'ruffian'
    );
    $this->assertTrue(
      $runtime->qualifiesForSneakAttack(
        $ruffian,
        ['type' => 'ranged', 'category' => 'simple', 'is_thrown' => TRUE]
      )
    );
    $this->assertSame(
      6,
      $runtime->resolveThiefDamageModifier(
        $state,
        $weapon,
        1,
        6
      )
    );
    $this->assertSame(
      12,
      $runtime->resolveSneakAttack(
        $state,
        'enemy',
        $weapon,
        TRUE,
        FALSE
      )
    );
    $this->assertSame(
      0,
      $runtime->resolveSneakAttack(
        $state,
        'enemy',
        $weapon,
        FALSE,
        FALSE
      )
    );
    $this->assertSame(
      18,
      $runtime->resolveSneakAttack(
        $state,
        'construct',
        $weapon,
        TRUE,
        TRUE,
        TRUE
      )
    );

    $state = $runtime->applyDebilitation(
      $state,
      'enemy',
      [
        ['condition' => 'enfeebled', 'value' => 1],
        ['condition' => 'speed_penalty', 'value' => 10],
      ],
      4
    );
    $this->assertCount(
      1,
      $state['rogue_state']['debilitations']['enemy']
    );
    $state['features']['classFeatures'] = [['id' => 'double-debilitation']];
    $state = $runtime->applyDebilitation(
      $state,
      'enemy',
      [
        ['condition' => 'enfeebled', 'value' => 1],
        ['condition' => 'clumsy', 'value' => 1],
      ],
      5
    );
    $this->assertCount(
      2,
      $state['rogue_state']['debilitations']['enemy']
    );
  }

  public function testThiefRacketFeedsDexterityDamageIntoSharedStrikeWeapon(): void {
    $resolver = new class {
      use EncounterPhaseHandlerRouteExecutionCorePartCTrait {
        resolveStrikeWeapon as public resolveWeapon;
      }
      public array $state = [
        'basicInfo' => [
          'class' => 'rogue',
          'level' => 5,
          'subclass' => 'thief',
        ],
        'abilities' => ['strength' => 10, 'dexterity' => 18],
        'class_proficiencies' => [
          'martial_weapons' => 'expert',
          'unarmed' => 'expert',
        ],
        'rogue_state' => ['racket' => 'thief'],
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
      'rogue-runtime',
      [
        'weapon' => [
          'weapon_id' => 'shortsword',
          'traits_override' => ['finesse'],
        ],
      ],
      ['entities' => [['instance_id' => 'rogue-runtime']]],
      12
    );
    $this->assertSame('1d6+4', $weapon['damage_dice']);
  }

  public function testRogueProgressionExposesRacketAndEveryLevelSkillCadence(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('rogue', 2);
    $this->assertSame(
      1,
      count(array_filter(
        $level2['subclass_branch_requirements'],
        static fn(array $row): bool => ($row['canonical_field'] ?? '') === 'racket'
      ))
    );
    $this->assertSame(1, $level2['universal_track_overrides']['skill_increases']);
    $this->assertSame(
      1,
      count(array_filter(
        $level2['universal_track_overrides']['feat_slots'],
        static fn(array $slot): bool => $slot['slot_type'] === 'skill_feat'
      ))
    );
    $level3 = $registry->buildLevelPlan('rogue', 3, ['subclass' => 'thief']);
    $this->assertSame(1, $level3['universal_track_overrides']['skill_increases']);
    $this->assertContains(
      'skill_feat',
      array_column($level3['universal_track_overrides']['feat_slots'], 'slot_type')
    );
    $level13 = $registry->buildLevelPlan('rogue', 13, ['subclass' => 'thief']);
    $this->assertContains(
      ['key' => 'unarmed', 'rank' => 'master'],
      $level13['proficiency_deltas']
    );
    $level19 = $registry->buildLevelPlan('rogue', 19, ['subclass' => 'thief']);
    $this->assertContains(
      ['key' => 'class_dc', 'rank' => 'master'],
      $level19['proficiency_deltas']
    );
    for ($level = 2; $level <= 20; $level++) {
      $plan = $registry->buildLevelPlan('rogue', $level, [
        'subclass' => 'thief',
        'abilities' => ['constitution' => 12],
      ]);
      $this->assertSame(9, $plan['hp_bonus'], "level {$level}");
      $this->assertGreaterThanOrEqual(
        1,
        $plan['universal_track_overrides']['skill_increases'],
        "level {$level}"
      );
      $this->assertContains(
        'skill_feat',
        array_column(
          $plan['universal_track_overrides']['feat_slots'],
          'slot_type'
        ),
        "level {$level}"
      );
    }
  }

}
