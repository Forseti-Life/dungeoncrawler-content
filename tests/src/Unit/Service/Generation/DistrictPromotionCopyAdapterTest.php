<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-026 campaign copy and promotion scope adapter.
 */
#[Group('dungeoncrawler_content')]
final class DistrictPromotionCopyAdapterTest extends UnitTestCase {

  public function testSharedPackageCopiesThroughPublishedDistrictCopyService(): void {
    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(new class {

      public function rollBack(): void {}

    });
    $entry = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $package = $this->package([
      'source_scope' => 'published',
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $package['source_dungeon_id'] = 'district-a';
    $package['source_version_id'] = 'version-a';
    $package['entry_h3_index_res14'] = $entry;
    $copies = $this->copies($database);
    $runtime_id = $copies->runtimeDistrictId($package, 7);

    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn(new class {

      public function fetchAll(): array {
        return [[
          'dungeon_id' => 'runtime-district',
          'source_dungeon_id' => 'district-a',
          'world_id' => 'Forseti',
          'level_id' => 0,
          'dungeon_data' => '{"district":{"source_version_id":"version-a"}}',
        ]];
      }

    });
    $database->expects(self::once())->method('select')->with('dc_campaign_maps', 'm')->willReturn($select);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $adapter = new DistrictPromotionCopyAdapter(new DistrictPromotionCopyPolicy(), $copies, $provisioner);

    $result = $adapter->copyIntoCampaign($package, 7, ['timestamp' => 100]);

    self::assertTrue($result['allowed']);
    self::assertSame(DistrictPromotionCopyAdapter::PATH_PUBLISHED_DISTRICT_COPY, $result['path']);
    self::assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_CANONICAL_COPY_ALLOWED, $result['decision']['reason']);
    self::assertSame($runtime_id, $result['result']['runtime_dungeon_id']);
    self::assertSame('version-a', $result['result']['source_version_id']);
    self::assertFalse($result['result']['copied']);
  }

  public function testPrivateCopyDeniesForeignCampaignAndProvisionsOwnerCampaign(): void {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('select');
    $database->expects(self::never())->method('startTransaction');
    $copies = $this->copies($database);
    $request = [
      'campaign_id' => 7,
      'world_id' => 'world',
      'level_id' => 0,
      'district_h3' => '8a2a134d4477fff',
      'seed' => 'seed',
      'source_scope' => DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE,
    ];
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::once())->method('provision')->with($request)->willReturn('runtime-private-7');
    $adapter = new DistrictPromotionCopyAdapter(new DistrictPromotionCopyPolicy(), $copies, $provisioner);
    $private = $this->package([
      'source_scope' => 'campaign_generated',
      'runtime_scope' => 'campaign_generated',
      'generated_campaign_id' => 7,
    ]);

    $denied = $adapter->copyIntoCampaign($private, 8, ['request' => $request]);

    self::assertFalse($denied['allowed']);
    self::assertNull($denied['path']);
    self::assertNull($denied['result']);
    self::assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH, $denied['decision']['reason']);

    $allowed = $adapter->copyIntoCampaign($private, 7, ['request' => $request]);

    self::assertTrue($allowed['allowed']);
    self::assertSame(DistrictPromotionCopyAdapter::PATH_FOREST_CAVE_DISTRICT_PROVISIONER, $allowed['path']);
    self::assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_OWNER_COPY_ALLOWED, $allowed['decision']['reason']);
    self::assertSame('runtime-private-7', $allowed['result']['runtime_dungeon_id']);
  }

  public function testPromotionRoutesWithoutPublishingAndScopeMappingIsClosed(): void {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('select');
    $database->expects(self::never())->method('startTransaction');
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $adapter = new DistrictPromotionCopyAdapter(new DistrictPromotionCopyPolicy(), $this->copies($database), $provisioner);
    $private = $this->receipt(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7, TRUE);

    $allowed = $adapter->promotionRoute($private, 7);

    self::assertTrue($allowed['allowed']);
    self::assertSame(DistrictPromotionCopyAdapter::PATH_PUBLISHED_DISTRICT_COPY, $allowed['path']);
    self::assertTrue($allowed['requires_publication']);
    self::assertNull($allowed['result']);
    self::assertSame(
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED,
      $allowed['decision']['resulting_scope'],
    );

    $denied = $adapter->promotionRoute($private, 8);
    self::assertFalse($denied['allowed']);
    self::assertNull($denied['path']);
    self::assertFalse($denied['requires_publication']);

    self::assertSame(
      DistrictPromotionCopyAdapter::PATH_PUBLISHED_DISTRICT_COPY,
      $adapter->pathForScope(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED),
    );
    self::assertSame(
      DistrictPromotionCopyAdapter::PATH_PUBLISHED_DISTRICT_COPY,
      $adapter->pathForScope(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED),
    );
    self::assertSame(
      DistrictPromotionCopyAdapter::PATH_FOREST_CAVE_DISTRICT_PROVISIONER,
      $adapter->pathForScope(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE),
    );
    $this->assertThrows(
      fn() => $adapter->pathForScope('unknown'),
      \InvalidArgumentException::class,
      'district_promotion_copy_scope_invalid',
    );

    $source = file_get_contents((string) (new \ReflectionClass(DistrictPromotionCopyAdapter::class))->getFileName());
    self::assertIsString($source);
    foreach (['storePublishedPackage', '->insert(', '->update(', '->delete(', '->merge(', '->upsert('] as $forbidden) {
      self::assertStringNotContainsString($forbidden, $source);
    }
  }

  private function copies(Connection $database): PublishedDistrictCopyService {
    return new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
  }

  private function package(array $options): array {
    $metadata = [];
    if ($options['generated_campaign_id'] !== NULL) {
      $metadata['generated_campaign_id'] = $options['generated_campaign_id'];
    }
    $room_row = [
      'contents_data' => [
        '_source' => [
          'kind' => 'published_district_copy',
          'canonical_scope' => $options['source_scope'],
        ],
      ],
    ];
    if ($options['runtime_scope'] !== NULL) {
      $room_row['layout_data'] = [
        'metadata' => [
          'campaign_source' => [
            'canonical_scope' => $options['runtime_scope'],
          ],
        ],
      ];
    }
    return [
      'schema_version' => PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'published' => [
        'aggregate' => [
          'kind' => 'district',
          'metadata' => $metadata,
        ],
      ],
      'room_row' => $room_row,
    ];
  }

  private function receipt(string $scope, ?int $campaign_id, bool $with_runtime_scope = FALSE): array {
    $metadata = [
      'provenance' => ['source_scope' => $scope],
      'tags' => ['scope:' . $scope],
    ];
    $document = [
      'schema_version' => DistrictGenerationCoordinator::RECEIPT_SCHEMA_VERSION,
      'district_id' => 'district-0001',
      'metadata' => $metadata,
    ];
    if ($campaign_id !== NULL) {
      $document['campaign_id'] = (string) $campaign_id;
    }
    if ($with_runtime_scope) {
      $document['metadata']['provenance']['runtime_scope'] = 'campaign_private';
    }
    return $document;
  }

  private function assertThrows(callable $callback, string $class, string $message): void {
    $thrown = NULL;
    try {
      $callback();
    }
    catch (\Throwable $exception) {
      $thrown = $exception;
    }
    self::assertInstanceOf($class, $thrown);
    self::assertSame($message, $thrown->getMessage());
  }

}
