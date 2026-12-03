<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\OracleRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group oracle
 */
class OracleCombatProgressionTest extends UnitTestCase {

  public function testCanonicalOracleCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/oracle-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(3, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'oracle',
        'subclass' => 'battle',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testMysteryGrantsRevelationsFocusAndSignatureState(): void {
    $runtime = new OracleRuntimeService();
    $state = $runtime->selectMystery([
      'basicInfo' => ['class' => 'oracle', 'level' => 7],
    ], 'battle', 'battle-domain');
    $this->assertSame('battle', $state['subclass']);
    $this->assertContains(
      'battlefield-persistence',
      $state['oracle_state']['revelations']
    );
    $this->assertContains(
      'battle-domain',
      $state['oracle_state']['revelations']
    );
    $this->assertSame(
      ['current' => 2, 'max' => 2],
      $state['resources']['focusPoints']
    );
    $state = $runtime->grantMysteryRevelation($state, 'advanced');
    $this->assertContains(
      'weapon-surge',
      $state['oracle_state']['revelations']
    );
    $state = $runtime->addRepertoireSpell($state, 'heal');
    $state = $runtime->selectSignatureSpell($state, 2, 'heal');
    $this->assertSame(
      'heal',
      $state['oracle_state']['signature_spells']['2']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->selectMystery($state, 'flames');
  }

  public function testCurseStagesUnlockAtMajorAndExtremeMilestones(): void {
    $runtime = new OracleRuntimeService();
    $state = $runtime->selectMystery([
      'basicInfo' => ['class' => 'oracle', 'level' => 10],
    ], 'cosmos');
    $state = $runtime->castRevelation($state, 'spray-of-stars');
    $this->assertSame('minor', $state['oracle_state']['curse_stage']);
    $state = $runtime->castRevelation($state, 'spray-of-stars');
    $this->assertSame('moderate', $state['oracle_state']['curse_stage']);
    $state = $runtime->refocus($state);
    $this->assertSame('minor', $state['oracle_state']['curse_stage']);
    $state = $runtime->dailyReset($state);
    $this->assertSame('basic', $state['oracle_state']['curse_stage']);
    $this->assertSame(2, $state['resources']['focusPoints']['current']);

    $state['basicInfo']['level'] = 11;
    $state['resources']['focusPoints'] = ['current' => 3, 'max' => 3];
    $state['oracle_state']['curse_stage'] = 'moderate';
    $state = $runtime->castRevelation($state, 'spray-of-stars');
    $this->assertSame('major', $state['oracle_state']['curse_stage']);

    $state['basicInfo']['level'] = 15;
    $state['resources']['focusPoints'] = ['current' => 2, 'max' => 2];
    $state = $runtime->castRevelation($state, 'spray-of-stars');
    $this->assertSame('extreme', $state['oracle_state']['curse_stage']);
  }

  public function testOracleProgressionExposesCastingBranchAndMilestones(): void {
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('oracle', 2);
    $this->assertSame(
      'mystery',
      $level2['subclass_branch_requirements'][0]['field']
    );
    $this->assertSame(
      2,
      $level2['focus_or_class_resource_deltas']['focus_pool_start']
    );
    $level5 = $registry->buildLevelPlan(
      'oracle',
      5,
      ['subclass' => 'battle']
    );
    $this->assertContains(
      ['key' => 'reflex', 'rank' => 'expert'],
      $level5['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'simple_weapons', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'oracle',
        7,
        ['subclass' => 'battle']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'perception', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'oracle',
        9,
        ['subclass' => 'battle']
      )['proficiency_deltas']
    );
    $level11 = $registry->buildLevelPlan(
      'oracle',
      11,
      ['subclass' => 'battle']
    );
    $this->assertContains('oracle-major-curse', array_column(
      $level11['auto_grants'],
      'id'
    ));
    $level15 = $registry->buildLevelPlan(
      'oracle',
      15,
      ['subclass' => 'battle']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'master'],
      $level15['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'medium_armor', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'oracle',
        13,
        ['subclass' => 'battle']
      )['proficiency_deltas']
    );
    $this->assertContains(
      ['key' => 'will', 'rank' => 'master'],
      $registry->buildLevelPlan(
        'oracle',
        17,
        ['subclass' => 'battle']
      )['proficiency_deltas']
    );
    $level19 = $registry->buildLevelPlan(
      'oracle',
      19,
      ['subclass' => 'battle']
    );
    $this->assertContains(
      ['key' => 'spell_attack', 'rank' => 'legendary'],
      $level19['proficiency_deltas']
    );
  }

}
