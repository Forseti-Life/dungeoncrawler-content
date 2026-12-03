<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\InvestigatorRuntimeService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group investigator
 */
class InvestigatorCombatProgressionTest extends UnitTestCase {

  public function testCanonicalCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/feats/investigator-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(6, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'investigator',
        'subclass' => 'empiricism',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
  }

  public function testMethodologyIsPermanentAndAppliesItsGrants(): void {
    $runtime = new InvestigatorRuntimeService();
    $state = $runtime->selectMethodology([
      'basicInfo' => ['class' => 'investigator', 'level' => 1],
    ], 'forensic-medicine');
    $this->assertSame(
      'forensic-medicine',
      $state['investigator_state']['methodology']
    );
    $this->assertContains('Medicine', $state['trained_skills']);
    $this->assertContains(
      'battle-medicine',
      array_column($state['features']['feats'], 'id')
    );
    $this->expectException(\RuntimeException::class);
    $runtime->selectMethodology($state, 'interrogation');
  }

  public function testLeadCapAndStratagemTurnStateAreEnforced(): void {
    $runtime = new InvestigatorRuntimeService();
    $state = $runtime->selectMethodology([
      'basicInfo' => ['class' => 'investigator', 'level' => 5],
    ], 'alchemical-sciences');
    $state = $runtime->pursueLead($state, 'first');
    $state = $runtime->pursueLead($state, 'second');
    $state = $runtime->pursueLead($state, 'third');
    $this->assertSame(
      ['second', 'third'],
      $state['investigator_state']['active_leads']
    );
    $this->assertSame(0, $runtime->stratagemActionCost($state, 'third'));
    $state = $runtime->deviseStratagem($state, 'third', 19, 4);
    $this->assertSame(
      19,
      $state['investigator_state']['stratagem']['roll']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->deviseStratagem($state, 'third', 8, 4);
  }

  public function testStrategicStrikeDailyVialsAndProgressionMilestones(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(6)->willReturn(4);
    $runtime = new InvestigatorRuntimeService($numbers);
    $state = $runtime->selectMethodology([
      'basicInfo' => ['class' => 'investigator', 'level' => 13],
      'abilities' => ['intelligence' => 18],
    ], 'alchemical-sciences');
    $state = $runtime->dailyPreparations($state);
    $this->assertSame(
      4,
      $state['investigator_state']['versatile_vials']
    );
    $state = $runtime->deviseStratagem($state, 'foe', 12, 2);
    $this->assertSame(
      16,
      $runtime->resolveStrategicStrike($state, 'foe', 2)
    );
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('investigator', 2);
    $this->assertSame(
      'methodology',
      $level2['subclass_branch_requirements'][0]['field']
    );
    $this->assertContains(
      ['key' => 'martial_weapons', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'investigator',
        5,
        ['subclass' => 'alchemical-sciences']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'perception', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'investigator',
        7,
        ['subclass' => 'alchemical-sciences']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'reflex', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'investigator',
        17,
        ['subclass' => 'alchemical-sciences']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'will', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'investigator',
        19,
        ['subclass' => 'alchemical-sciences']
      )['proficiency_deltas']
    );
  }

}
