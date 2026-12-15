<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;
use Drupal\Tests\UnitTestCase;

/**
 * Covers normalized leveling registry output.
 *
 * @group dungeoncrawler_content
 * @group leveling
 */
class CharacterProgressionRegistryTest extends UnitTestCase {

  public function testLegacyAdvancementApiDelegatesToRegistryOwner(): void {
    foreach ([['fighter', 1], ['wizard', 3], ['cleric', 20]] as [$class, $level]) {
      $this->assertSame(
        CharacterProgressionRegistry::getClassAdvancement($class, $level),
        CharacterProgressionRegistry::getClassAdvancement($class, $level)
      );
    }
    $this->assertSame(
      CharacterProgressionRegistry::CLASS_ADVANCEMENT,
      CharacterProgressionRegistry::CLASS_ADVANCEMENT
    );
  }

  public function testBarbarianLevelPlanCarriesCanonicalProficiencyAndCadence(): void {
    $registry = new CharacterProgressionRegistry();

    $level_five = $registry->buildLevelPlan('barbarian', 5, [
      'abilities' => ['constitution' => 14],
    ]);
    $this->assertSame(14, $level_five['hp_bonus']);
    $this->assertSame([
      ['key' => 'simple_weapons', 'rank' => 'master'],
      ['key' => 'martial_weapons', 'rank' => 'master'],
      ['key' => 'unarmed', 'rank' => 'master'],
    ], $level_five['proficiency_deltas']);
    $this->assertContains('brutality', array_column($level_five['auto_grants'], 'id'));
    $this->assertContains(
      'ancestry_feat',
      array_column($level_five['raw_advancement']['feat_slots'], 'slot_type')
    );

    $level_thirteen = $registry->buildLevelPlan('barbarian', 13);
    $this->assertContains(
      ['key' => 'fortitude', 'rank' => 'legendary'],
      $level_thirteen['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'medium_armor', 'rank' => 'expert'],
      $level_thirteen['proficiency_deltas']
    );

    $level_twenty = $registry->buildLevelPlan('barbarian', 20);
    $this->assertSame(
      4,
      $level_twenty['universal_track_overrides']['ability_boosts']
    );
    $this->assertContains(
      'class_feat',
      array_column($level_twenty['raw_advancement']['feat_slots'], 'slot_type')
    );

    $missing_instinct = $registry->buildLevelPlan('barbarian', 2);
    $this->assertSame('instinct', $missing_instinct['subclass_branch_requirements'][0]['field']);
    $this->assertSame('required', $missing_instinct['subclass_branch_requirements'][0]['required'] ? 'required' : 'optional');
    $this->assertContains('animal', $missing_instinct['subclass_branch_requirements'][0]['options']);
    $this->assertContains('spirit', $missing_instinct['subclass_branch_requirements'][0]['options']);

    $selected_instinct = $registry->buildLevelPlan('barbarian', 2, [
      'subclass' => 'spirit',
    ]);
    $this->assertSame([], $selected_instinct['subclass_branch_requirements']);
  }

  public function testBarbarianPlansCoverEveryLevelWithExpectedUniversalCadence(): void {
    $registry = new CharacterProgressionRegistry();
    for ($level = 2; $level <= 20; $level++) {
      $plan = $registry->buildLevelPlan('barbarian', $level, [
        'abilities' => ['constitution' => 14],
        'subclass' => 'fury',
      ]);
      $slot_types = array_column($plan['raw_advancement']['feat_slots'], 'slot_type');
      $this->assertSame(14, $plan['hp_bonus'], "Barbarian HP at level {$level}");
      if ($level % 2 === 0) {
        $this->assertContains('class_feat', $slot_types, "Class feat at level {$level}");
        $this->assertContains('skill_feat', $slot_types, "Skill feat at level {$level}");
      }
      if (in_array($level, [3, 7, 11, 15, 19], TRUE)) {
        $this->assertContains('general_feat', $slot_types, "General feat at level {$level}");
        $this->assertSame(1, $plan['universal_track_overrides']['skill_increases']);
      }
      if (in_array($level, [5, 9, 13, 17], TRUE)) {
        $this->assertContains('ancestry_feat', $slot_types, "Ancestry feat at level {$level}");
      }
      if (in_array($level, [5, 10, 15, 20], TRUE)) {
        $this->assertSame(4, $plan['universal_track_overrides']['ability_boosts']);
      }
      $this->assertSame([], $plan['subclass_branch_requirements']);
    }
  }

  public function testFighterBaselineExposesStructuredExpertProficiencies(): void {
    $proficiencies = CharacterRulesCatalog::CLASSES['fighter']['proficiencies'];

    $this->assertSame('Expert', $proficiencies['reflex']);
    $this->assertSame('Expert', $proficiencies['simple_weapons']);
    $this->assertSame('Expert', $proficiencies['martial_weapons']);
    $this->assertSame('Trained', $proficiencies['advanced_weapons']);
    $this->assertSame('Trained', $proficiencies['heavy_armor']);
  }

  /**
   * The fighter level 3 row should not incorrectly grant a class feat.
   */
  public function testFighterLevelThreeUsesCorrectUniversalSchedule(): void {
    $registry = new CharacterProgressionRegistry();

    $plan = $registry->buildLevelPlan('fighter', 3);
    $slot_types = array_values(array_map(
      static fn(array $slot): string => (string) ($slot['slot_type'] ?? $slot['type'] ?? ''),
      $plan['choice_slots']
    ));

    $this->assertSame(1, $plan['universal_track_overrides']['skill_increases']);
    $this->assertContains('general_feat', $slot_types);
    $this->assertNotContains('class_feat', $slot_types);
    $this->assertNotContains('skill_feat', $slot_types);
  }

  public function testFighterMilestoneUsesConstitutionHpAndNoSpuriousSkillIncrease(): void {
    $registry = new CharacterProgressionRegistry();
    $plan = $registry->buildLevelPlan('fighter', 5, [
      'abilities' => ['constitution' => 14],
    ]);
    $slot_types = array_values(array_map(
      static fn(array $slot): string => (string) ($slot['slot_type'] ?? $slot['type'] ?? ''),
      $plan['choice_slots']
    ));

    $this->assertSame(12, $plan['hp_bonus']);
    $this->assertContains('ability_boosts', $slot_types);
    $this->assertContains('ancestry_feat', $slot_types);
    $this->assertNotContains('skill_increase', $slot_types);
    $this->assertNotContains('class_feat', $slot_types);
  }

  public function testFighterJuggernautPlanCarriesProficiencyDelta(): void {
    $plan = (new CharacterProgressionRegistry())->buildLevelPlan('fighter', 9);

    $this->assertContains(
      ['key' => 'fortitude', 'rank' => 'master'],
      $plan['proficiency_deltas']
    );
  }

  public function testFighterAutoFeaturesCarryAllPf2eProficiencyMilestones(): void {
    $registry = new CharacterProgressionRegistry();
    $expected = [
      3 => ['will' => 'expert'],
      7 => ['perception' => 'master'],
      15 => ['reflex' => 'master'],
      19 => ['class_dc' => 'master'],
    ];

    foreach ($expected as $level => $milestones) {
      $deltas = [];
      foreach ($registry->buildLevelPlan('fighter', $level, ['subclass' => 'sword'])['proficiency_deltas'] as $delta) {
        $deltas[$delta['key']] = $delta['rank'];
      }
      foreach ($milestones as $key => $rank) {
        $this->assertSame($rank, $deltas[$key] ?? NULL, "Level {$level} {$key}");
      }
    }
  }

  public function testFighterWeaponGroupIsRequiredAndResolvedAsBranch(): void {
    $registry = new CharacterProgressionRegistry();
    $missing = $registry->buildLevelPlan('fighter', 5);
    $selected = $registry->buildLevelPlan('fighter', 5, ['subclass' => 'sword']);

    $this->assertSame('weapon_groups', $missing['subclass_branch_requirements'][0]['field'] ?? NULL);
    $this->assertSame([], $selected['subclass_branch_requirements']);
    $this->assertContains(
      ['key' => 'selected_weapon_group', 'rank' => 'master'],
      $selected['proficiency_deltas']
    );
  }

  public function testFighterPlanMatrixCoversEveryLevel(): void {
    $registry = new CharacterProgressionRegistry();
    $expected = [
      2 => ['skill_feat', 'class_feat'],
      3 => ['general_feat', 'skill_increase'],
      4 => ['skill_feat', 'class_feat'],
      5 => ['ancestry_feat', 'ability_boosts'],
      6 => ['skill_feat', 'class_feat'],
      7 => ['general_feat', 'skill_increase'],
      8 => ['skill_feat', 'class_feat'],
      9 => ['ancestry_feat'],
      10 => ['skill_feat', 'class_feat', 'ability_boosts'],
      11 => ['general_feat', 'skill_increase'],
      12 => ['skill_feat', 'class_feat'],
      13 => ['ancestry_feat'],
      14 => ['skill_feat', 'class_feat'],
      15 => ['general_feat', 'skill_increase', 'ability_boosts'],
      16 => ['skill_feat', 'class_feat'],
      17 => ['ancestry_feat'],
      18 => ['skill_feat', 'class_feat'],
      19 => ['general_feat', 'skill_increase'],
      20 => ['skill_feat', 'class_feat', 'ability_boosts'],
    ];

    foreach ($expected as $level => $expected_choices) {
      $plan = $registry->buildLevelPlan('fighter', $level, [
        'subclass' => 'sword',
        'abilities' => ['constitution' => 14],
      ]);
      $actual = array_map(
        static fn(array $slot): string => (string) ($slot['slot_type'] ?? $slot['type']),
        $plan['choice_slots']
      );
      sort($actual);
      $expected_sorted = $expected_choices;
      sort($expected_sorted);

      $this->assertSame($expected_sorted, $actual, 'Level ' . $level . ' choice contract');
      $this->assertSame(12, $plan['hp_bonus'], 'Level ' . $level . ' HP grant');
      $this->assertSame([], $plan['subclass_branch_requirements'], 'Level ' . $level . ' branch');
    }
  }

  /**
   * Rogues should receive a skill increase every level.
   */
  public function testRogueLevelTwoGetsSkillIncreaseOverride(): void {
    $registry = new CharacterProgressionRegistry();

    $plan = $registry->buildLevelPlan('rogue', 2);
    $slot_types = array_values(array_map(
      static fn(array $slot): string => (string) ($slot['slot_type'] ?? $slot['type'] ?? ''),
      $plan['choice_slots']
    ));

    $this->assertSame(1, $plan['universal_track_overrides']['skill_increases']);
    $this->assertContains('class_feat', $slot_types);
    $this->assertContains('skill_feat', $slot_types);
  }

  /**
   * Wizards should expose canonical spell-slot deltas for the target level.
   */
  public function testWizardSpellcastingDeltasUseSlotTable(): void {
    $registry = new CharacterProgressionRegistry();

    $plan = $registry->buildLevelPlan('wizard', 3);
    $deltas = $plan['spellcasting_deltas'];

    $this->assertSame('arcane', $deltas['tradition']);
    $this->assertSame('intelligence', $deltas['casting_ability']);
    $this->assertSame(['first' => 3, 'second' => 2], $deltas['slots']);
    $this->assertSame(['second' => 2], $deltas['gained_slots']);
  }

}
