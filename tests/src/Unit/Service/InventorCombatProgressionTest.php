<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ClassFeatEffects;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\InventorRuntimeService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group inventor
 */
class InventorCombatProgressionTest extends UnitTestCase {

  public function testCanonicalInventorCatalogMapsEveryFeatToOneSharedEffect(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/inventor-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(4, $records);
    $ids = array_column($records, 'content_id');
    $this->assertCount(4, array_unique($ids));
    $manager = new FeatEffectManager();
    foreach ($ids as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'inventor',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
      $this->assertArrayHasKey($id, ClassFeatEffects::EFFECTS, $id);
    }
  }

  public function testRuntimeOwnsPermanentInnovationAndOverdrive(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(6)->willReturn(4);
    $runtime = new InventorRuntimeService($numbers);
    $state = $runtime->selectInnovation([
      'basicInfo' => ['class' => 'inventor', 'level' => 7],
    ], 'weapon');
    $this->assertSame('weapon', $state['innovation']);
    $this->assertSame(
      'weapon',
      $state['inventor_state']['innovation_profile']['type']
    );
    $state = $runtime->overdrive($state, 8, 15, 1000);
    $this->assertSame(
      'success',
      $state['inventor_state']['last_overdrive']['degree']
    );
    $this->assertSame(2, $runtime->overdriveDamage($state, 1001));
    $this->assertSame(0, $runtime->overdriveDamage($state, 1061));

    $critical = $runtime->overdrive($state, 0, 1, 2000);
    $this->assertSame(
      12,
      $critical['inventor_state']['last_unstable_damage']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->selectInnovation($state, 'armor');
  }

  public function testBuiltInToolsAndUnstableRepairUseRuntimeState(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(6)->willReturn(3);
    $runtime = new InventorRuntimeService($numbers);
    $state = $runtime->selectInnovation([
      'basicInfo' => ['class' => 'inventor', 'level' => 3],
    ], 'construct');
    $state = $runtime->attachBuiltInTools(
      $state,
      ['repair kit', 'artisan tools'],
      2
    );
    $this->assertCount(
      2,
      $state['inventor_state']['innovation_profile']['tool_sets']
    );
    $repair = $runtime->haphazardRepair(
      $state,
      50,
      30,
      'success'
    );
    $this->assertSame(15, $repair['healed']);
    $this->assertSame(
      45,
      $repair['character_data']['inventor_state']['innovation_profile']['hp']
    );
    $failure = $runtime->resolveUnstable(
      $repair['character_data'],
      'explosive-leap',
      'critical_failure'
    );
    $this->assertSame(6, $failure['damage']);
  }

  public function testInventorProgressionExposesInnovationAndProficiencyCadence(): void {
    $registry = new \Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('inventor', 2);
    $branch = array_values(array_filter(
      $level2['subclass_branch_requirements'],
      static fn(array $row): bool =>
        ($row['canonical_field'] ?? '') === 'subclass'
    ));
    $this->assertCount(1, $branch);
    $this->assertContains('construct', $branch[0]['options']);
    $expected = [
      5 => ['key' => 'simple_weapons', 'rank' => 'expert'],
      11 => ['key' => 'medium_armor', 'rank' => 'expert'],
      13 => ['key' => 'simple_weapons', 'rank' => 'master'],
      15 => ['key' => 'medium_armor', 'rank' => 'master'],
    ];
    foreach ($expected as $level => $delta) {
      $plan = $registry->buildLevelPlan(
        'inventor',
        $level,
        ['subclass' => 'weapon']
      );
      $this->assertContains($delta, $plan['proficiency_deltas'], "level {$level}");
    }
  }

}
