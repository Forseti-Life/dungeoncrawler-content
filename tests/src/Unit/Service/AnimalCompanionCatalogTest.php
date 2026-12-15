<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AnimalCompanionService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group companions
 */
class AnimalCompanionCatalogTest extends UnitTestCase {

  public function testCatalogIsOwnedByAnimalCompanionService(): void {
    $this->assertNotEmpty(AnimalCompanionService::ANIMAL_COMPANIONS);
    $this->assertArrayHasKey(
      'bear',
      AnimalCompanionService::ANIMAL_COMPANIONS['species']
    );
    $this->assertNotEmpty(AnimalCompanionService::ANIMAL_CATALOG);
    $this->assertNotEmpty(AnimalCompanionService::ANIMAL_COMBAT_PANIC);
  }

}
