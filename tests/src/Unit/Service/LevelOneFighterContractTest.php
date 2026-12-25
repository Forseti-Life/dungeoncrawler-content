<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterBuilder;
use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group fighter
 * @group character_rules
 */
class LevelOneFighterContractTest extends UnitTestCase {

  private const EXPECTED_PROFICIENCIES = [
    'perception' => 'Expert',
    'fortitude' => 'Expert',
    'reflex' => 'Expert',
    'will' => 'Trained',
    'class_dc' => 'Trained',
    'simple_weapons' => 'Expert',
    'martial_weapons' => 'Expert',
    'advanced_weapons' => 'Trained',
    'unarmed' => 'Expert',
    'unarmored' => 'Trained',
    'light_armor' => 'Trained',
    'medium_armor' => 'Trained',
    'heavy_armor' => 'Trained',
  ];

  public function testCatalogOwnsCompleteLevelOneFighterContract(): void {
    $fighter = CharacterRulesCatalog::CLASSES['fighter'];

    $this->assertSame(self::EXPECTED_PROFICIENCIES, $fighter['proficiencies']);
    $this->assertSame(
      ['acrobatics', 'athletics'],
      $fighter['skill_choice']['options'] ?? NULL
    );
    $this->assertSame(3, $fighter['trained_skills']);
    $this->assertSame('Strength or Dexterity', $fighter['key_ability']);
  }

  public function testBuilderProjectsCompleteLevelOneFighterState(): void {
    $document = (new CharacterBuilder())->buildCharacterJson(
      'Contract Fighter',
      'Human',
      'fighter'
    );
    $character = $document['character'];

    $this->assertSame(18, $character['hit_points']['max']);
    $this->assertSame(
      self::EXPECTED_PROFICIENCIES,
      $character['class']['proficiencies']
    );
    $this->assertSame(
      ['reactive-strike', 'shield-block'],
      array_column($character['class']['class_features'], 'id')
    );
  }

  public function testInitialProficienciesCannotRegressBelowClassBaseline(): void {
    $proficiencies = CharacterRulesCatalog::mergeInitialClassProficiencies(
      'fighter',
      [
        'perception' => 'trained',
        'reflex' => 'legendary',
      ]
    );

    $this->assertSame('Expert', $proficiencies['perception']);
    $this->assertSame('legendary', $proficiencies['reflex']);
  }

  public function testFighterDoesNotConsumeLegacyReactionFeatureAsAnAlias(): void {
    $effects = (new FeatEffectManager())->buildEffectState([
      'class' => 'fighter',
      'features' => [
        'classFeatures' => [['id' => 'attack-of-opportunity']],
      ],
    ]);

    $this->assertNotContains(
      'attack-of-opportunity',
      $effects['applied_feats']
    );
  }

  public function testLevelOneFighterFeatRosterIsComplete(): void {
    $feat_ids = array_values(array_map(
      static fn(array $feat): string => (string) ($feat['id'] ?? ''),
      array_filter(
        CharacterRulesCatalog::getClassFeats('fighter'),
        static fn(array $feat): bool => (int) ($feat['level'] ?? 0) === 1
      )
    ));

    $this->assertSame([
      'double-slice',
      'exacting-strike',
      'point-blank-shot',
      'power-attack',
      'reactive-shield',
      'snagging-strike',
      'sudden-charge',
    ], $feat_ids);
  }

  public function testFixtureRepresentsCurrentRules(): void {
    $fixture_path = __DIR__ . '/../../../fixtures/characters/level_1_fighter.json';
    $fixture = json_decode(
      (string) file_get_contents($fixture_path),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );

    $this->assertSame(21, $fixture['calculated_stats']['max_hp']);
    $this->assertSame(19, $fixture['calculated_stats']['armor_class']);
    $this->assertSame(
      array_map('strtolower', self::EXPECTED_PROFICIENCIES),
      array_map('strtolower', $fixture['class_proficiencies'])
    );
    $this->assertContains(
      $fixture['class_skill_choice'],
      ['acrobatics', 'athletics']
    );
    $this->assertCount(3, $fixture['additional_trained_skills']);
    $this->assertSame(
      ['reactive-strike', 'shield-block'],
      array_column($fixture['class_features'], 'id')
    );
  }

}
