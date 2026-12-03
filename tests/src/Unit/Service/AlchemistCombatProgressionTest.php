<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AlchemistRuntimeService;
use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group alchemist
 */
class AlchemistCombatProgressionTest extends UnitTestCase {

  public function testCanonicalCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/alchemist-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(37, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'alchemist',
        'subclass' => 'bomber',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testResearchFieldIsPermanentAndGrantsAlchemy(): void {
    $runtime = new AlchemistRuntimeService();
    $state = $runtime->selectResearchField([
      'basicInfo' => ['class' => 'alchemist', 'level' => 1],
    ], 'bomber');
    $this->assertSame(
      'bomber',
      $state['alchemist_state']['research_field']
    );
    $this->assertContains(
      'alchemical-crafting',
      array_column($state['features']['feats'], 'id')
    );
    $this->expectException(\RuntimeException::class);
    $runtime->selectResearchField($state, 'chirurgeon');
  }

  public function testFormulaReagentAndPerpetualInfusionState(): void {
    $runtime = new AlchemistRuntimeService();
    $state = $runtime->selectResearchField([
      'basicInfo' => ['class' => 'alchemist', 'level' => 7],
      'abilities' => ['intelligence' => 18],
    ], 'bomber');
    $state = $runtime->addFormula($state, 'alchemists-fire');
    $state = $runtime->addFormula($state, 'bottled-lightning');
    $state = $runtime->selectPerpetualInfusions(
      $state,
      ['alchemists-fire', 'bottled-lightning']
    );
    $state = $runtime->dailyPreparations($state);
    $this->assertSame(
      11,
      $state['alchemist_state']['infused_reagents']
    );
    $state = $runtime->createInfusedItems(
      $state,
      [['id' => 'alchemists-fire', 'level' => 1]],
      'quick'
    );
    $this->assertSame(
      11,
      $state['alchemist_state']['infused_reagents']
    );
    $state = $runtime->createInfusedItems(
      $state,
      [['id' => 'bottled-lightning', 'level' => 1, 'signature' => TRUE]],
      'advanced'
    );
    $this->assertSame(
      3,
      $state['alchemist_state']['infused_items'][1]['quantity']
    );
    $this->assertSame(
      10,
      $state['alchemist_state']['infused_reagents']
    );
  }

  public function testAlchemyCapacityAndProgressionMilestones(): void {
    $runtime = new AlchemistRuntimeService();
    $state = $runtime->selectResearchField([
      'basicInfo' => ['class' => 'alchemist', 'level' => 15],
      'abilities' => ['intelligence' => 14],
    ], 'chirurgeon');
    foreach (['elixir-one', 'elixir-two', 'elixir-three'] as $formula) {
      $state = $runtime->addFormula($state, $formula);
    }
    $state = $runtime->dailyPreparations($state);
    $state = $runtime->createInfusedItems($state, [
      ['id' => 'elixir-one', 'level' => 6],
      ['id' => 'elixir-two', 'level' => 6],
      ['id' => 'elixir-three', 'level' => 6],
    ]);
    $this->assertCount(
      3,
      $state['alchemist_state']['infused_items']
    );
    $this->assertSame(
      14,
      $state['alchemist_state']['infused_reagents']
    );
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('alchemist', 2);
    $this->assertContains(
      'research_field',
      array_column($level2['choice_slots'], 'branch_field')
    );
    $this->assertContains(
      ['key' => 'simple_weapons', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'alchemist',
        7,
        ['subclass' => 'bomber']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'class_dc', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'alchemist',
        9,
        ['subclass' => 'bomber']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'reflex', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'alchemist',
        15,
        ['subclass' => 'bomber']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'class_dc', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'alchemist',
        17,
        ['subclass' => 'bomber']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'medium_armor', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'alchemist',
        19,
        ['subclass' => 'bomber']
      )['proficiency_deltas']
    );
  }

}
