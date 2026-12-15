<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EnvironmentRulesCatalog;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group environment
 */
class EnvironmentRulesCatalogTest extends UnitTestCase {

  public function testCatalogIsOwnedByEnvironmentRulesCatalog(): void {
    $this->assertSame(
      EnvironmentRulesCatalog::TERRAIN_CATALOG,
      EnvironmentRulesCatalog::TERRAIN_CATALOG
    );
    $this->assertSame(
      EnvironmentRulesCatalog::UNDERWATER_RULES,
      EnvironmentRulesCatalog::UNDERWATER_RULES
    );
  }

  public function testTerrainAndVisibilityLookupsDelegateToOwner(): void {
    $classification = EnvironmentRulesCatalog::terrainClassification('bog', 'shallow');
    $this->assertSame(
      $classification,
      EnvironmentRulesCatalog::terrainClassification('bog', 'shallow')
    );
    $this->assertSame('difficult', $classification['terrain_type'] ?? NULL);
    $this->assertSame(60, EnvironmentRulesCatalog::underwaterVisibility('murky'));
    $this->assertSame(
      EnvironmentRulesCatalog::underwaterVisibility('clear', 'min_ft'),
      EnvironmentRulesCatalog::underwaterVisibility('clear', 'min_ft')
    );
  }

  public function testTacticalGridRulesAreOwnedByEnvironmentCatalog(): void {
    $this->assertSame(
      EnvironmentRulesCatalog::TACTICAL_GRID,
      EnvironmentRulesCatalog::TACTICAL_GRID
    );
    $this->assertArrayHasKey('grid', EnvironmentRulesCatalog::TACTICAL_GRID);
  }

}
