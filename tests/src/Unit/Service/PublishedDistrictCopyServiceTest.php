<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class PublishedDistrictCopyServiceTest extends UnitTestCase {

  public function testCopyIdentityIsScopedWithoutChangingNativeH3(): void {
    $service = new PublishedDistrictCopyService(
      $this->createMock(Connection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $entry = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $package = [
      'entry_h3_index_res14' => $entry,
      'world_id' => 'World A',
      'level_id' => 0,
      'source_dungeon_id' => 'district-a',
    ];
    $id = $service->runtimeDistrictId($package, 1);
    $this->assertSame($id, $service->runtimeDistrictId($package, 1));
    $this->assertStringStartsWith(H3SpatialHelper::h3CellParent($entry, 10) . ':', $id);
    $this->assertLessThanOrEqual(100, strlen($id));
    $this->assertNotSame($id, $service->runtimeDistrictId($package, 2));
    foreach ([
      ['level_id' => -1],
      ['world_id' => 'World B'],
      ['source_dungeon_id' => 'district-b'],
    ] as $change) {
      $this->assertNotSame($id, $service->runtimeDistrictId(array_replace($package, $change), 1));
    }
    $this->expectException(\InvalidArgumentException::class);
    $service->runtimeDistrictId($package, 0);
  }

}
