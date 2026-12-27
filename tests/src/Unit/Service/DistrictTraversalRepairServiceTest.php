<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\DistrictTraversalRepairService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class DistrictTraversalRepairServiceTest extends UnitTestCase {

  public function testRepairsOnlyDisconnectedPassableComponent(): void {
    $entry = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $disk = H3SpatialHelper::h3GridDisk($entry, 1);
    $bridge = array_values(array_filter($disk, static fn(string $h3): bool => $h3 !== $entry))[0];
    $island = array_values(array_filter(H3SpatialHelper::h3GridDisk($bridge, 1), static fn(string $h3): bool => !in_array($h3, $disk, TRUE)))[0];
    $hexes = [
      ['h3_index_res14' => $entry, 'q' => 0, 'r' => 0, 'terrain_type' => 'dirt', 'elevation_ft' => 0],
      ['h3_index_res14' => $bridge, 'q' => 1, 'r' => 0, 'terrain_type' => 'wall', 'elevation_ft' => 0],
      ['h3_index_res14' => $island, 'q' => 2, 'r' => 0, 'terrain_type' => 'dirt', 'elevation_ft' => 100],
    ];
    $surface = ['hexes' => $hexes, 'groups' => [], 'entrance_group_id' => ''];
    $aggregate = ['kind' => 'district', 'metadata' => [
      'h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0],
      'district_start_location' => ['tactical_hex_id' => $entry],
    ]];
    $database = $this->createMock(Connection::class);
    $planner = new DistrictTraversalRepairService($database);
    $verifier = new PublishedDistrictCopyService($database, $this->createMock(CanonicalRoomProjectionService::class), $this->createMock(QueueFactory::class), $this->createMock(InventoryManagementService::class), $this->createMock(ConnectorDefinitionService::class));
    $verify = new \ReflectionMethod($verifier, 'assertCopiedDistrictTraversal');
    try {
      $verify->invoke($verifier, 'old', $surface, $entry, []);
      self::fail('Disconnected old surface must fail verification.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('published_district_copy_traversal_disconnected:', $exception->getMessage());
    }
    $plan = $planner->plan($aggregate, $surface);
    self::assertSame([], $plan['findings']);
    self::assertCount(1, $plan['commands']);
    self::assertSame(['terrain_type' => 'dirt'], $plan['commands'][0]['payload']['changes']);
    self::assertSame(1, $plan['commands'][0]['payload']['q']);
    $repaired = $surface;
    foreach ($repaired['hexes'] as &$hex) {
      $payload = $plan['commands'][0]['payload'];
      if ($hex['q'] === $payload['q'] && $hex['r'] === $payload['r']) {
        $hex = array_replace($hex, $payload['changes']);
      }
    }
    unset($hex);
    $verify->invoke($verifier, 'new', $repaired, $entry, []);
    self::assertSame('wall', $surface['hexes'][1]['terrain_type']);
    self::assertSame([], $planner->plan($aggregate, $repaired)['commands']);
  }

}
