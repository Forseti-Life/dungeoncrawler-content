<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\DruidRuntimeService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group druid
 */
class DruidCombatProgressionTest extends UnitTestCase {

  public function testCanonicalDruidCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/druid-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(41, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'druid',
        'subclass' => 'wild',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testRuntimeOwnsOrderFocusFreeWildShapeAndAnathemaState(): void {
    $runtime = new DruidRuntimeService();
    $state = $runtime->selectOrder([
      'basicInfo' => ['class' => 'druid', 'level' => 8],
    ], 'wild');
    $this->assertContains(
      'wild_shape',
      $state['druid_state']['order_spells']
    );
    $this->assertSame(
      1,
      $state['resources']['focusPoints']['max']
    );
    $state = $runtime->unlockForm($state, 'aerial');
    $state = $runtime->enterWildShape($state, 'aerial', 1000);
    $this->assertTrue(
      $state['druid_state']['wild_shape']['active']
    );
    $this->assertSame(
      4600,
      $state['druid_state']['wild_shape']['free_cast_available_at']
    );
    $state = $runtime->exitWildShape($state);
    $this->assertFalse(
      $state['druid_state']['wild_shape']['active']
    );
    $state = $runtime->setAnathemaSuspended($state, TRUE);
    $this->assertTrue($state['druid_state']['anathema_suspended']);
    $this->expectException(\RuntimeException::class);
    $runtime->selectOrder($state, 'leaf');
  }

  public function testOrderExplorerAndShapeFeatFormStateArePermanent(): void {
    $runtime = new DruidRuntimeService();
    $state = $runtime->selectOrder([
      'basicInfo' => ['class' => 'druid', 'level' => 12],
    ], 'leaf');
    $this->assertSame(
      2,
      $state['resources']['focusPoints']['max']
    );
    $state = $runtime->exploreOrder($state, 'storm');
    $this->assertContains(
      'storm',
      $state['druid_state']['explored_orders']
    );
    $state = $runtime->unlockForm($state, 'plant');
    $this->assertContains(
      'plant',
      $state['druid_state']['wild_shape']['forms']
    );
  }

  public function testDruidProgressionExposesOrderCastingAndProficiencyCadence(): void {
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan('druid', 2);
    $this->assertContains(
      'druid_order',
      array_column($level2['subclass_branch_requirements'], 'field')
    );
    $level9 = $registry->buildLevelPlan(
      'druid',
      9,
      ['subclass' => 'leaf']
    );
    $this->assertSame(
      'primal',
      $level9['spellcasting_deltas']['tradition']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'master'],
      $level9['proficiency_deltas']
    );
    $level15 = $registry->buildLevelPlan(
      'druid',
      15,
      ['subclass' => 'leaf']
    );
    $this->assertContains(
      ['key' => 'spell_attack', 'rank' => 'legendary'],
      $level15['proficiency_deltas']
    );
  }

}
