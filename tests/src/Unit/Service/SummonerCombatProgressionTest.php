<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\SummonerRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group summoner
 */
class SummonerCombatProgressionTest extends UnitTestCase {

  public function testCanonicalSummonerCatalogMapsEveryFeatToOneSharedEffect(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/summoner-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(4, $records);
    $ids = array_column($records, 'content_id');
    $manager = new FeatEffectManager();
    foreach ($ids as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'summoner',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
  }

  public function testRuntimeOwnsEidolonManifestEvolutionAndActTogether(): void {
    $runtime = new SummonerRuntimeService();
    $state = $runtime->selectEidolon([
      'basicInfo' => [
        'class' => 'summoner',
        'level' => 8,
        'alignment' => 'Good',
      ],
    ], 'angel');
    $this->assertSame(
      'divine',
      $state['som_state']['eidolon']['tradition']
    );
    $state = $runtime->addEvolution($state, 'divine-smite');
    $this->assertContains(
      'divine-smite',
      array_column($state['som_state']['eidolon']['evolutions'], 'id')
    );
    $state = $runtime->dismiss($state);
    $this->assertTrue($state['som_state']['eidolon']['dismissed']);
    $state = $runtime->manifest($state, TRUE);
    $this->assertTrue($state['som_state']['eidolon']['manifested']);
    $this->assertTrue($state['som_state']['eidolon']['melded']);
    $together = $runtime->actTogether(
      ['action_id' => 'cast-spell'],
      ['action_id' => 'strike']
    );
    $this->assertSame(1, $together['action_cost']);
    $this->assertSame(
      ['eidolon', 'summoner'],
      $together['execution_order']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->selectEidolon($state, 'dragon');
  }

  public function testRuntimeProjectsExpandedSensesAndUnfetterState(): void {
    $runtime = new SummonerRuntimeService();
    $state = $runtime->selectEidolon([
      'basicInfo' => ['class' => 'summoner', 'level' => 5],
    ], 'dragon');
    $state = $runtime->expandSenses($state);
    $state = $runtime->unfetter($state, 4);
    $this->assertContains(
      'scent',
      $state['som_state']['eidolon']['senses']
    );
    $this->assertSame(
      4,
      $state['som_state']['eidolon']['unfettered_round']
    );
  }

  public function testSummonerProgressionExposesEidolonTraditionAndMilestones(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan(
      'summoner',
      2,
      ['subclass' => 'dragon']
    );
    $this->assertSame(
      'arcane',
      $level2['spellcasting_deltas']['tradition']
    );
    $expected = [
      5 => ['key' => 'unarmed', 'rank' => 'expert'],
      9 => ['key' => 'perception', 'rank' => 'expert'],
      11 => ['key' => 'spell_attack', 'rank' => 'expert'],
      13 => ['key' => 'medium_armor', 'rank' => 'expert'],
    ];
    foreach ($expected as $level => $delta) {
      $plan = $registry->buildLevelPlan(
        'summoner',
        $level,
        ['subclass' => 'dragon']
      );
      $this->assertContains($delta, $plan['proficiency_deltas'], "level {$level}");
    }
  }

}
