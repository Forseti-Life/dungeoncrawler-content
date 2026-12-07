<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\BardRuntimeService;
use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group bard
 */
class BardCombatProgressionTest extends UnitTestCase {

  public function testCanonicalBardCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/bard-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(34, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'bard',
        'subclass' => 'maestro',
        'features' => ['feats' => [['id' => $id]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testRuntimeOwnsMuseCompositionAndSignatureState(): void {
    $runtime = new BardRuntimeService();
    $state = $runtime->selectMuse([
      'basicInfo' => ['class' => 'bard', 'level' => 7],
    ], 'enigma');
    $this->assertContains(
      'true strike',
      $state['bard_state']['repertoire']
    );
    $this->assertSame(
      'bardic-lore',
      $state['features']['feats'][0]['id']
    );
    $state = $runtime->addRepertoireSpell($state, 'invisibility');
    $state = $runtime->castComposition(
      $state,
      'inspire-courage',
      3,
      100,
      TRUE
    );
    $this->assertSame(
      'inspire-courage',
      $state['bard_state']['active_composition']['id']
    );
    $state = $runtime->selectSignatureSpell(
      $state,
      2,
      'invisibility'
    );
    $this->assertSame(
      'invisibility',
      $state['bard_state']['signature_spells']['2']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->selectMuse($state, 'maestro');
  }

  public function testCompositionExclusivityAndOnePerTurnAreEnforced(): void {
    $runtime = new BardRuntimeService();
    $state = $runtime->selectMuse([
      'basicInfo' => ['class' => 'bard', 'level' => 5],
    ], 'maestro');
    $state = $runtime->castComposition(
      $state,
      'inspire-courage',
      2,
      200,
      TRUE
    );
    $this->expectException(\RuntimeException::class);
    $runtime->castComposition(
      $state,
      'triple-time',
      2,
      200,
      TRUE
    );
  }

  public function testLingeringCompositionStoresExtendedAndEndedState(): void {
    $runtime = new BardRuntimeService();
    $state = $runtime->castComposition(
      [],
      'inspire-courage',
      2,
      200,
      TRUE,
      3
    );
    $this->assertSame(
      3,
      $state['bard_state']['active_composition']['duration_rounds']
    );

    $state = $runtime->castComposition(
      $state,
      'inspire-defense',
      3,
      260,
      TRUE,
      0
    );
    $this->assertNull($state['bard_state']['active_composition']);
    $this->assertSame(3, $state['bard_state']['composition_cast_round']);
  }

  public function testBardProgressionExposesMuseCastingAndMilestones(): void {
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan(
      'bard',
      2,
      ['subclass' => 'maestro']
    );
    $this->assertSame(
      'spontaneous',
      $level2['spellcasting_deltas']['casting_type']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'expert'],
      $registry->buildLevelPlan(
        'bard',
        7,
        ['subclass' => 'maestro']
      )['proficiency_deltas']
    );
    $level19 = $registry->buildLevelPlan(
      'bard',
      19,
      ['subclass' => 'maestro']
    );
    $this->assertContains(
      ['key' => 'spell_attack', 'rank' => 'legendary'],
      $level19['proficiency_deltas']
    );
  }

}
