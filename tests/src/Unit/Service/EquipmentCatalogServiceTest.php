<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EquipmentCatalogService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group equipment
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\EquipmentCatalogService
 */
class EquipmentCatalogServiceTest extends UnitTestCase {

  public function testStartingEquipmentIsOwnedByEquipmentCatalog(): void {
    $this->assertSame(
      ['longsword', 'dagger'],
      EquipmentCatalogService::STARTING_EQUIPMENT['fighter']['weapons'] ?? NULL
    );
  }

  public function testSpecialEquipmentRulesAreOwnedByEquipmentCatalog(): void {
    $this->assertNotEmpty(EquipmentCatalogService::BARDING_CATALOG);
    $this->assertNotEmpty(EquipmentCatalogService::RUNE_SYSTEM);
    $this->assertNotEmpty(EquipmentCatalogService::PRECIOUS_MATERIALS);
    $this->assertSame(200, EquipmentCatalogService::bardingPrice('leather-barding'));
    $this->assertSame(12000, EquipmentCatalogService::bardingPrice('chain-barding', 'Large'));
  }

  public function testCoreItemRulesAreOwnedByEquipmentCatalog(): void {
    $this->assertNotEmpty(EquipmentCatalogService::WEAPON_CATALOG);
    $this->assertNotEmpty(EquipmentCatalogService::MAGICAL_GEAR_CATALOG);
    $this->assertSame(50, EquipmentCatalogService::itemSellPrice(100));
    $this->assertSame(100, EquipmentCatalogService::itemSellPrice(100, 'coin'));
    $this->assertSame(0.5, EquipmentCatalogService::sizeItemScaling('small'));
    $this->assertTrue(EquipmentCatalogService::rarityRequiresAccess('rare'));
    $this->assertFalse(EquipmentCatalogService::rarityRequiresAccess('common'));
    $this->assertArrayHasKey('sword', EquipmentCatalogService::getWeaponGroupOptions());
  }

  public function testStarterLoadoutAssemblyIsOwnedByEquipmentCatalog(): void {
    $loadout = EquipmentCatalogService::buildQuickPlayEquipmentData('fighter', 14);
    $this->assertContains('longsword', EquipmentCatalogService::getDefaultEquipmentLoadoutIdsForClass('fighter'));
    $this->assertContains('longsword', $loadout['ids']);
    $this->assertSame('unencumbered', $loadout['inventory']['encumbrance']);
    $this->assertGreaterThanOrEqual(0, $loadout['gold']);
  }

  /**
   * @covers ::itemMatchesSourceBook
   */
  public function testItemMatchesSourceBookDefaultsMissingSourceToCrb(): void {
    $service = new EquipmentCatalogService();
    $method = new \ReflectionMethod($service, 'itemMatchesSourceBook');
    $method->setAccessible(TRUE);

    $this->assertTrue($method->invoke($service, ['id' => 'club'], 'crb'));
    $this->assertFalse($method->invoke($service, ['id' => 'club'], 'gng'));
    $this->assertTrue($method->invoke($service, ['id' => 'musket', 'source_book' => 'gng'], 'gng'));
  }

  /**
   * @covers ::getBySourceBook
   * @covers ::getByCriteria
   */
  public function testSourceBookFilteringMatchesAcrossPublicMethods(): void {
    $service = new EquipmentCatalogService();

    $this->assertSame(
      $service->getBySourceBook('gng'),
      $service->getByCriteria(NULL, 'gng')
    );
  }

  /**
   * @covers ::getByType
   * @covers ::getByCriteria
   */
  public function testCriteriaAllSourceLeavesTypeFilteringIntact(): void {
    $service = new EquipmentCatalogService();

    $this->assertSame(
      $service->getByType('weapon'),
      $service->getByCriteria('weapon', 'all')
    );
  }

}
