<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\SorcererRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group sorcerer
 */
class SorcererCombatProgressionTest extends UnitTestCase {

  public function testCanonicalSorcererCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/sorcerer-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(18, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'sorcerer',
        'subclass' => 'draconic',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testRuntimeOwnsBloodlineRepertoireSignatureAndBloodMagic(): void {
    $runtime = new SorcererRuntimeService();
    $state = $runtime->selectBloodline([
      'basicInfo' => ['class' => 'sorcerer', 'level' => 7],
    ], 'draconic');
    $this->assertSame(
      'arcane',
      $state['sorcerer_state']['tradition']
    );
    $this->assertContains(
      'dragon claws',
      $state['sorcerer_state']['bloodline_spells']
    );
    $state = $runtime->addRepertoireSpell($state, 'fireball');
    $state = $runtime->selectSignatureSpell($state, 3, 'fireball');
    $this->assertSame(
      'fireball',
      $state['sorcerer_state']['signature_spells']['3']
    );
    $state = $runtime->triggerBloodMagic($state, 4);
    $this->assertSame(
      4,
      $state['sorcerer_state']['blood_magic_used_round']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->triggerBloodMagic($state, 4);
  }

  public function testRepertoireSwapAndEvolutionAddKnownSpells(): void {
    $runtime = new SorcererRuntimeService();
    $state = $runtime->selectBloodline([
      'basicInfo' => ['class' => 'sorcerer', 'level' => 6],
    ], 'fey');
    $state = $runtime->addRepertoireSpell($state, 'old-spell');
    $state = $runtime->swapRepertoireSpell(
      $state,
      'old-spell',
      'new-spell'
    );
    $this->assertContains(
      'new-spell',
      $state['sorcerer_state']['repertoire']
    );
    $this->assertNotContains(
      'old-spell',
      $state['sorcerer_state']['repertoire']
    );
  }

  public function testSorcererProgressionExposesBloodlineTraditionAndMilestones(): void {
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan(
      'sorcerer',
      2,
      ['subclass' => 'angelic']
    );
    $this->assertSame(
      'divine',
      $level2['spellcasting_deltas']['tradition']
    );
    $level7 = $registry->buildLevelPlan(
      'sorcerer',
      7,
      ['subclass' => 'angelic']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'expert'],
      $level7['proficiency_deltas']
    );
    $level19 = $registry->buildLevelPlan(
      'sorcerer',
      19,
      ['subclass' => 'angelic']
    );
    $this->assertContains(
      ['key' => 'spell_attack', 'rank' => 'legendary'],
      $level19['proficiency_deltas']
    );
  }

}
