<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCopyExecutorAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSourceScopeRouter;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-026b router-route copy executor adapter.
 */
#[Group('dungeoncrawler_content')]
final class DistrictCopyExecutorAdapterTest extends UnitTestCase {

  public function testSharedPackageCopyRouteDispatchesToPublishedDistrictCopyService(): void {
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
    $adapter = $this->adapter($copies, $provisioner);

    $result = $adapter->execute($package, DistrictSourceScopeRouter::ACTION_COPY, 7, ['timestamp' => 100]);

    self::assertSame(DistrictCopyExecutorAdapter::SCHEMA_VERSION, $result['schema_version']);
    self::assertTrue($result['valid']);
    self::assertTrue($result['allowed']);
    self::assertSame([], $result['errors']);
    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL, $result['executor']);
    self::assertSame(DistrictCopyExecutorAdapter::PATH_PUBLISHED_DISTRICT_COPY, $result['path']);
    self::assertTrue($result['dispatched']);
    self::assertSame($runtime_id, $result['result']['runtime_dungeon_id']);
    self::assertSame('version-a', $result['result']['source_version_id']);
    self::assertFalse($result['result']['copied']);
    self::assertFalse($result['requires_publication']);
  }

  public function testPrivateCopyRouteDispatchesOnlyOwnerCampaignToProvisioner(): void {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('select');
    $database->expects(self::never())->method('startTransaction');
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
    $adapter = $this->adapter($this->copies($database), $provisioner);
    $private = $this->package([
      'source_scope' => 'campaign_generated',
      'runtime_scope' => 'campaign_generated',
      'generated_campaign_id' => 7,
    ]);

    $denied = $adapter->execute($private, DistrictSourceScopeRouter::ACTION_COPY, 8, ['request' => $request]);

    self::assertTrue($denied['valid']);
    self::assertFalse($denied['allowed']);
    self::assertNull($denied['path']);
    self::assertFalse($denied['dispatched']);
    self::assertNull($denied['result']);
    self::assertSame(
      DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH,
      $denied['reason'],
    );

    $allowed = $adapter->execute($private, DistrictSourceScopeRouter::ACTION_COPY, 7, ['request' => $request]);

    self::assertTrue($allowed['allowed']);
    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED, $allowed['executor']);
    self::assertSame(DistrictCopyExecutorAdapter::PATH_FOREST_CAVE_DISTRICT_PROVISIONER, $allowed['path']);
    self::assertTrue($allowed['dispatched']);
    self::assertSame('runtime-private-7', $allowed['result']['runtime_dungeon_id']);

    $this->assertThrowsMessage(
      fn() => $adapter->execute($private, DistrictSourceScopeRouter::ACTION_COPY, 7, []),
      \RuntimeException::class,
      'district_copy_private_request_required',
    );
  }

  public function testPromotePublishDeniedAndInvalidRoutesDoNotDispatchOrWrite(): void {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('select');
    $database->expects(self::never())->method('startTransaction');
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $adapter = $this->adapter($this->copies($database), $provisioner);

    $promotion = $adapter->execute(
      $this->receipt(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7),
      DistrictSourceScopeRouter::ACTION_PROMOTE,
      7,
    );
    self::assertTrue($promotion['allowed']);
    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_PROMOTED, $promotion['executor']);
    self::assertSame(DistrictCopyExecutorAdapter::PATH_PUBLISHED_DISTRICT_COPY, $promotion['path']);
    self::assertTrue($promotion['requires_publication']);
    self::assertFalse($promotion['dispatched']);
    self::assertNull($promotion['result']);

    $publish = $adapter->execute(
      $this->receipt(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL),
      DistrictSourceScopeRouter::ACTION_PUBLISH,
    );
    self::assertTrue($publish['allowed']);
    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL, $publish['executor']);
    self::assertNull($publish['path']);
    self::assertFalse($publish['dispatched']);
    self::assertNull($publish['result']);

    $invalid = $adapter->executeRoute([], []);
    self::assertFalse($invalid['valid']);
    self::assertFalse($invalid['allowed']);
    self::assertFalse($invalid['dispatched']);
    self::assertSame(['district_source_scope_route_invalid'], $invalid['errors']);

    $source = file_get_contents(
      (string) (new \ReflectionClass(DistrictCopyExecutorAdapter::class))->getFileName(),
    );
    self::assertIsString($source);
    foreach ([
      '->insert(', '->update(', '->delete(', '->truncate(', '->merge(', '->upsert(',
      '->select(', '->query(', '->startTransaction(', '->storePublishedPackage(',
    ] as $forbidden) {
      self::assertStringNotContainsString($forbidden, $source);
    }
    self::assertStringContainsString('DistrictSourceScopeRouter', $source);
    self::assertStringContainsString('->copyIntoCampaign(', $source);
    self::assertStringContainsString('->provision(', $source);
  }

  private function adapter(
    PublishedDistrictCopyService $copies,
    ForestCaveDistrictProvisionerInterface $provisioner,
  ): DistrictCopyExecutorAdapter {
    return new DistrictCopyExecutorAdapter(
      new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy()),
      $copies,
      $provisioner,
    );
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

  private function receipt(string $scope, ?int $campaign_id): array {
    $document = [
      'schema_version' => DistrictGenerationCoordinator::RECEIPT_SCHEMA_VERSION,
      'metadata' => [
        'provenance' => ['source_scope' => $scope],
        'tags' => ['scope:' . $scope],
      ],
    ];
    if ($campaign_id !== NULL) {
      $document['campaign_id'] = (string) $campaign_id;
    }
    return $document;
  }

  private function assertThrowsMessage(callable $callback, string $class, string $message): void {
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
