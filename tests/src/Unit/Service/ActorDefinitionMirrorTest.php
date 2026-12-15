<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\Tests\UnitTestCase;

/**
 * Covers native character-to-canonical actor projection.
 *
 * @group dungeoncrawler_content
 */
class ActorDefinitionMirrorTest extends UnitTestCase {

  public function testCanonicalStateDropsNativeAliasesAndProficiencyMetadata(): void {
    $mirror = (new \ReflectionClass(ActorDefinitionMirror::class))
      ->newInstanceWithoutConstructor();
    $characters = $this->createMock(CharacterRepository::class);
    $characters->method('extractHotColumnsFromData')->willReturn([
      'experience_points' => 0,
      'hp_current' => 10,
      'hp_max' => 10,
      'armor_class' => 10,
    ]);
    (new \ReflectionProperty($mirror, 'characterRepository'))->setValue($mirror, $characters);
    $project = new \ReflectionMethod($mirror, 'definitionState');
    $project->setAccessible(TRUE);

    $state = $project->invoke($mirror, [
      'schema_version' => 'character-state-v1',
      'name' => 'Pikkik',
      'class' => 'investigator',
      'level' => 1,
      'experience_points' => 0,
      'conditions' => [],
      'abilities' => [
        'strength' => 10,
        'str' => 10,
        'dexterity' => 12,
        'dex' => 12,
        'constitution' => 10,
        'con' => 10,
        'intelligence' => 16,
        'int' => 16,
        'wisdom' => 14,
        'wis' => 14,
        'charisma' => 14,
        'cha' => 14,
      ],
      'skills' => [[
        'name' => 'Acrobatics',
        'modifier' => 3,
        'proficiency' => 'expert',
      ]],
      'spells' => [
        'tradition' => 'arcane',
        'cantrips' => ['detect-magic'],
        'first_level' => ['magic-missile'],
        'slots' => ['first' => 2],
      ],
    ]);

    self::assertSame(
      ['strength', 'dexterity', 'constitution', 'intelligence', 'wisdom', 'charisma'],
      array_keys($state['abilities']),
    );
    self::assertSame(
      [['name' => 'Acrobatics', 'modifier' => 3]],
      $state['skills'],
    );
    self::assertSame(
      ['detect-magic', 'magic-missile'],
      $state['spells'],
    );
  }

  public function testCanonicalStateNormalizesNativeAbilityScoreObjects(): void {
    $mirror = (new \ReflectionClass(ActorDefinitionMirror::class))
      ->newInstanceWithoutConstructor();
    $characters = $this->createMock(CharacterRepository::class);
    $characters->method('extractHotColumnsFromData')->willReturn([
      'experience_points' => 0,
      'hp_current' => 10,
      'hp_max' => 10,
      'armor_class' => 10,
    ]);
    (new \ReflectionProperty($mirror, 'characterRepository'))->setValue($mirror, $characters);
    $project = new \ReflectionMethod($mirror, 'definitionState');
    $project->setAccessible(TRUE);

    $state = $project->invoke($mirror, [
      'schema_version' => 'character-state-v1',
      'name' => 'Marta',
      'class' => 'investigator',
      'level' => 2,
      'conditions' => [],
      'ability_scores' => [
        'strength' => ['score' => 12, 'modifier' => 1],
        'dexterity' => ['score' => 16, 'modifier' => 3],
        'constitution' => ['score' => 12, 'modifier' => 1],
        'intelligence' => ['score' => 16, 'modifier' => 3],
        'wisdom' => ['score' => 12, 'modifier' => 1],
        'charisma' => ['score' => 10, 'modifier' => 0],
      ],
    ]);

    self::assertSame([
      'strength' => 12,
      'dexterity' => 16,
      'constitution' => 12,
      'intelligence' => 16,
      'wisdom' => 12,
      'charisma' => 10,
    ], $state['abilities']);
  }

}
