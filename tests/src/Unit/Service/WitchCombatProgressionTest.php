<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterProgressionRegistry;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\WitchRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group witch
 */
class WitchCombatProgressionTest extends UnitTestCase {

  public function testCanonicalWitchCatalogMapsAllFeatsToSharedEffects(): void {
    $payload = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4) . '/content/feats/witch-pf2e-approved.json'
      ),
      TRUE
    );
    $records = $payload['records'] ?? [];
    $this->assertCount(15, $records);
    $manager = new FeatEffectManager();
    foreach (array_column($records, 'content_id') as $id) {
      $effects = $manager->buildEffectState([
        'class' => 'witch',
        'subclass' => 'fate',
        'features' => ['feats' => [[
          'id' => $id,
          'feat_params' => [
            'hex_id' => 'nudge-fate',
            'spell_id' => 'augury',
          ],
        ]]],
      ]);
      $this->assertContains($id, $effects['applied_feats'], $id);
    }
  }

  public function testRuntimeOwnsPatronFamiliarHexAndLessonState(): void {
    $runtime = new WitchRuntimeService();
    $state = $runtime->selectPatron([
      'basicInfo' => ['class' => 'witch', 'level' => 6],
    ], 'fate');
    $this->assertSame('occult', $state['witch_state']['tradition']);
    $this->assertContains(
      'Occultism',
      $state['trained_skills']
    );
    $this->assertContains(
      'augury',
      $state['witch_state']['familiar']['spells']
    );
    $state = $runtime->addLesson(
      $state,
      'dreams',
      'veil-of-dreams',
      'sleep'
    );
    $this->assertSame(
      2,
      $state['resources']['focusPoints']['max']
    );
    $state = $runtime->castHex(
      $state,
      'nudge-fate',
      4,
      TRUE
    );
    $this->assertSame(
      2,
      $state['resources']['focusPoints']['current']
    );
    $this->expectException(\RuntimeException::class);
    $runtime->castHex($state, 'veil-of-dreams', 4, FALSE);
  }

  public function testFamiliarReplacementRetainsKnownSpells(): void {
    $runtime = new WitchRuntimeService();
    $state = $runtime->selectPatron([
      'basicInfo' => ['class' => 'witch', 'level' => 8],
    ], 'rune');
    $state = $runtime->learnSpells(
      $state,
      ['magic-missile', 'invisibility']
    );
    $state['witch_state']['familiar']['alive'] = FALSE;
    $state = $runtime->replaceFamiliar($state, 'Quill');
    $this->assertTrue($state['witch_state']['familiar']['alive']);
    $this->assertContains(
      'invisibility',
      $state['witch_state']['familiar']['spells']
    );
    $this->assertSame('Quill', $state['witch_state']['familiar']['name']);
  }

  public function testWitchProgressionExposesPatronCastingAndProficiencies(): void {
    $registry = new CharacterProgressionRegistry();
    $level2 = $registry->buildLevelPlan(
      'witch',
      2,
      ['subclass' => 'fate']
    );
    $this->assertSame(
      'occult',
      $level2['spellcasting_deltas']['tradition']
    );
    $this->assertEmpty($level2['subclass_branch_requirements']);
    $level11 = $registry->buildLevelPlan(
      'witch',
      11,
      ['subclass' => 'fate']
    );
    $this->assertContains(
      ['key' => 'spell_dc', 'rank' => 'master'],
      $level11['proficiency_deltas']
    );
  }

}
