<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterQuickPlayBuilder;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_quick_play
 */
class CharacterQuickPlayBuilderTest extends UnitTestCase {

  public function testBuilderProducesDeterministicRuleSelections(): void {
    $builder = new CharacterQuickPlayBuilder();

    $this->assertSame('strength', $builder->selectQuickPlayClassKeyAbility('fighter'));
    $this->assertSame('wisdom', $builder->getQuickPlayAbilityPriorities('cleric')[0]);
    $this->assertSame(
      ['Athletics', 'Medicine', 'Acrobatics'],
      $builder->selectQuickPlaySkills(
        'fighter',
        'acolyte',
        ['strength' => 3, 'dexterity' => 2, 'intelligence' => 0]
      )
    );
  }

  public function testBuilderOwnsPresentationNormalization(): void {
    $builder = new CharacterQuickPlayBuilder();

    $this->assertSame('LG', $builder->normalizeAlignmentCode('Lawful Good'));
    $this->assertSame('warhammer', $builder->normalizeAbilityLabel('Warhammer'));
    $this->assertStringContainsString(
      'human',
      $builder->buildQuickPlayAppearance('Human', 'fighter', 0)
    );
  }

}
