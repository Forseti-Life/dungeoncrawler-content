<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\WizardRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group wizard
 */
class WizardCombatProgressionTest extends UnitTestCase {

  public function testCanonicalWizardCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/wizard-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(33, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'wizard',
        'subclass' => 'evocation',
        'arcane_thesis' => 'spell-blending',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testRuntimeOwnsSchoolThesisBondPreparationAndRecovery(): void {
    $runtime = new WizardRuntimeService();
    $state = $runtime->selectSchool([
      'basicInfo' => ['class' => 'wizard', 'level' => 5],
    ], 'evocation');
    $state = $runtime->selectThesis($state, 'spell-substitution');
    $state = $runtime->selectBond($state, 'bonded-item');
    $state = $runtime->prepare($state, ['1' => 2, '3' => 1]);
    $this->assertSame(
      'evocation-school-spell',
      $state['wizard_state']['school_focus_spell']
    );
    $this->assertSame(
      2,
      $state['wizard_state']['school_slots']['1']
    );
    $state = $runtime->drainBond($state, 3);
    $this->assertTrue($state['wizard_state']['bond_drained']);
    $this->assertSame(3, $state['wizard_state']['last_recovered_slot']);
    $this->expectException(\RuntimeException::class);
    $runtime->drainBond($state, 2);
  }

  public function testUniversalistAndImprovedFamiliarThesisProjectState(): void {
    $runtime = new WizardRuntimeService();
    $state = $runtime->selectSchool([
      'basicInfo' => ['class' => 'wizard', 'level' => 1],
    ], 'universalist');
    $this->assertSame(
      'hand-of-the-apprentice',
      $state['wizard_state']['school_focus_spell']
    );
    $state = $runtime->selectThesis(
      $state,
      'improved-familiar-attunement'
    );
    $this->assertSame('familiar', $state['wizard_state']['arcane_bond']);
    $this->assertSame(
      3,
      $state['wizard_state']['familiar_abilities']
    );
  }

  public function testWizardProgressionExposesBranchesCastingAndProficiencies(): void {
    $registry = new CharacterProgressionRegistry();
    $plan = $registry->buildLevelPlan('wizard', 2);
    $this->assertContains(
      'arcane_school',
      array_column($plan['subclass_branch_requirements'], 'field')
    );
    $this->assertContains(
      'arcane_thesis',
      array_column($plan['subclass_branch_requirements'], 'field')
    );
    $this->assertContains(
      'arcane_bond',
      array_column($plan['subclass_branch_requirements'], 'field')
    );
    $level5 = $registry->buildLevelPlan(
      'wizard',
      5,
      ['subclass' => 'evocation']
    );
    $this->assertSame(
      1,
      $level5['spellcasting_deltas']['school_slot_bonus']
    );
    $this->assertContains(
      ['key' => 'reflex', 'rank' => 'expert'],
      $level5['proficiency_deltas']
    );
    $level15 = $registry->buildLevelPlan(
      'wizard',
      15,
      ['subclass' => 'evocation']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'legendary'],
      $level15['proficiency_deltas']
    );
  }

}
