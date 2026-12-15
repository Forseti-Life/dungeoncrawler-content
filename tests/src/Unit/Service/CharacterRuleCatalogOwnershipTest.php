<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;
use Drupal\dungeoncrawler_content\Service\MulticlassArchetypeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_rules
 */
class CharacterRuleCatalogOwnershipTest extends UnitTestCase {

  public function testArchetypeCatalogsAreOwnedByMulticlassService(): void {
    $this->assertArrayHasKey('fighter-dedication', MulticlassArchetypeService::MULTICLASS_ARCHETYPES);
    $this->assertArrayHasKey('acrobat', MulticlassArchetypeService::ARCHETYPES);
    $catalog = (new MulticlassArchetypeService())->getArchetypeCatalog();
    $this->assertArrayHasKey('fighter-dedication', $catalog);
    $this->assertArrayHasKey('acrobat', $catalog);
  }

  public function testHeritageReactionsAreOwnedByCharacterRulesCatalog(): void {
    $this->assertArrayHasKey(
      'call-on-ancient-blood',
      CharacterRulesCatalog::HERITAGE_REACTIONS
    );
  }

  public function testSubclassBranchesAreOwnedByCharacterRulesCatalog(): void {
    $this->assertArrayHasKey('wizard', CharacterRulesCatalog::CLASS_TRADITIONS);
    $this->assertNotEmpty(CharacterRulesCatalog::SORCERER_BLOODLINES);
    $this->assertNotEmpty(CharacterRulesCatalog::WITCH_PATRONS);
    $this->assertArrayHasKey('universalist', CharacterRulesCatalog::ARCANE_SCHOOLS);
  }

  public function testSupplementalAncestryRulesAreOwnedByCharacterRulesCatalog(): void {
    $this->assertNotEmpty(CharacterRulesCatalog::KOBOLD_DRACONIC_EXEMPLAR_TABLE);
    $this->assertArrayHasKey('aasimar', CharacterRulesCatalog::VERSATILE_HERITAGES);
  }

  public function testAncestryAndWeaponCalculationsAreOwnedByCharacterRulesCatalog(): void {
    $this->assertSame('Human', CharacterRulesCatalog::getAncestryBoostConfig('human')['canonical']);
    $this->assertContains('Dwarf', CharacterRulesCatalog::getAncestryTraits('dwarf'));
    $this->assertSame(
      'advanced_choice',
      CharacterRulesCatalog::resolveWeaponProficiencyGrant(['class' => 'ranger'])['mode']
    );
    $this->assertSame(10, CharacterRulesCatalog::getClassHP('fighter'));
  }

}
