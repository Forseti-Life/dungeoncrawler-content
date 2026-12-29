<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCopyExecutorAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobExecutorDispatcher;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSourceScopeRouter;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers DG-037 district job executor dispatch.
 */
#[Group('dungeoncrawler_content')]
final class DistrictJobExecutorDispatcherTest extends UnitTestCase {

  private SqliteConnection $database;
  private DistrictJobLedger $ledger;
  private string $district;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new SqliteConnection(SqliteConnection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new DistrictJobLedger($this->database, $lock);
    $this->district = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
  }

  public function testAuthoredCopyDispatchesPublishedExecutorAndStoresReceipt(): void {
    $request = $this->request(7, DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $package = $this->publishedPackage('published', 'district-a', 'version-a');
    $copies = $this->copies($package);
    $runtime_id = $copies->runtimeDistrictId($package, 7);
    $dispatcher = $this->dispatcher($copies, $provisioner);

    $result = $dispatcher->dispatch($request, $package, ['timestamp' => 100]);

    self::assertSame(DistrictJobExecutorDispatcher::SCHEMA_VERSION, $result['schema_version']);
    self::assertSame(DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY, $result['source_kind']);
    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL, $result['expected_executor']);
    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL, $result['executor']);
    self::assertSame(DistrictCopyExecutorAdapter::PATH_PUBLISHED_DISTRICT_COPY, $result['path']);
    self::assertTrue($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_READY, $result['status']);
    self::assertSame($runtime_id, $result['receipt_ref']);
    self::assertNull($result['error']);
    self::assertSame($runtime_id, $result['result']['runtime_dungeon_id']);
    self::assertFalse($result['result']['copied']);
    self::assertSame(7, $result['job']['campaign_id']);

    $job = $this->ledger->status(7, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_READY, $job['status']);
    self::assertSame(DistrictJobLedger::READINESS_READY, $job['readiness_status']);
    self::assertSame($runtime_id, $job['receipt_ref']);
    self::assertSame(1, (int) $job['attempts']);
  }

  public function testSharedGeneratedDispatchesPromotedExecutorAndStoresReceipt(): void {
    $request = $this->request(8, DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $package = $this->publishedPackage(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, 'district-b', 'version-b');
    $copies = $this->copies($package);
    $runtime_id = $copies->runtimeDistrictId($package, 8);
    $dispatcher = $this->dispatcher($copies, $provisioner);

    $result = $dispatcher->dispatch($request, $package, ['timestamp' => 100]);

    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_PROMOTED, $result['executor']);
    self::assertSame(DistrictCopyExecutorAdapter::PATH_PUBLISHED_DISTRICT_COPY, $result['path']);
    self::assertTrue($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_READY, $result['status']);
    self::assertSame($runtime_id, $result['receipt_ref']);
    self::assertNull($result['error']);

    $job = $this->ledger->status(8, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_READY, $job['status']);
    self::assertSame($runtime_id, $job['receipt_ref']);
  }

  public function testCampaignPrivateDispatchesProvisionerWithStoredIdentityAndProfileContext(): void {
    $request = $this->request(9, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE);
    $this->ledger->enqueue($request);
    $expected = [
      'campaign_id' => 9,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => $this->district,
      'seed' => '1234',
      'party_level' => 3,
      'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
      'vertical_rule' => ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER,
    ];
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::once())->method('provision')->with($expected)->willReturn('runtime-private-9');
    $adapter = new DistrictCopyExecutorAdapter(
      new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy()),
      $this->copiesWithoutWrites(),
      $provisioner,
    );
    $dispatcher = new DistrictJobExecutorDispatcher(
      $this->ledger,
      new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy()),
      $adapter,
    );
    $private = $this->privatePackage(9);

    $result = $dispatcher->dispatch($request, $private, ['party_level' => 3]);

    self::assertSame(DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED, $result['executor']);
    self::assertSame(DistrictCopyExecutorAdapter::PATH_FOREST_CAVE_DISTRICT_PROVISIONER, $result['path']);
    self::assertTrue($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_READY, $result['status']);
    self::assertSame('runtime-private-9', $result['receipt_ref']);
    self::assertNull($result['error']);
    self::assertSame('runtime-private-9', $result['result']['runtime_dungeon_id']);

    $job = $this->ledger->status(9, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_READY, $job['status']);
    self::assertSame('runtime-private-9', $job['receipt_ref']);
    self::assertNull($job['last_error']);
  }

  public function testDeniedRouteMarksJobFailedWithBoundedReason(): void {
    $request = $this->request(10, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $dispatcher = $this->dispatcher($this->copiesWithoutWrites(), $provisioner);
    $wrong_owner = $this->privatePackage(99);

    $result = $dispatcher->dispatch($request, $wrong_owner, ['party_level' => 3]);

    self::assertFalse($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $result['status']);
    self::assertNull($result['receipt_ref']);
    self::assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH, $result['error']);
    self::assertNull($result['result']);

    $job = $this->ledger->status(10, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertSame(DistrictJobLedger::READINESS_FAILED, $job['readiness_status']);
    self::assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH, $job['last_error']);
    self::assertNull($job['receipt_ref']);
    self::assertSame(1, (int) $job['attempts']);
  }

  public function testExecutorExceptionMarksJobFailedAndPropagatesDiagnostic(): void {
    $request = $this->request(11, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::once())->method('provision')->willThrowException(new \RuntimeException('provisioner exploded'));
    $dispatcher = $this->dispatcher($this->copiesWithoutWrites(), $provisioner);

    $result = $dispatcher->dispatch($request, $this->privatePackage(11), ['party_level' => 2]);

    self::assertSame(DistrictJobLedger::STATUS_FAILED, $result['status']);
    self::assertSame('provisioner exploded', $result['error']);
    self::assertNull($result['receipt_ref']);

    $job = $this->ledger->status(11, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertSame('provisioner exploded', $job['last_error']);
    self::assertNull($job['receipt_ref']);
  }

  public function testInvalidSourceKindAndMissingPartyLevelDoNotDispatch(): void {
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $dispatcher = $this->dispatcher($this->copiesWithoutWrites(), $provisioner);

    $invalid = $this->request(12, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE, ['source_kind' => 'unknown']);
    $this->assertThrowsMessage(
      fn() => $dispatcher->dispatch($invalid, [], ['party_level' => 1]),
      \InvalidArgumentException::class,
      'district_job_source_kind_invalid',
    );
    self::assertSame(0, (int) $this->database->select('dungeoncrawler_content_district_jobs')->countQuery()->execute()->fetchField());

    $request = $this->request(13, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE);
    $this->ledger->enqueue($request);
    $result = $dispatcher->dispatch($request, $this->privatePackage(13), []);

    self::assertFalse($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $result['status']);
    self::assertSame('district_job_party_level_invalid', $result['error']);
    $job = $this->ledger->status(13, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertSame('district_job_party_level_invalid', $job['last_error']);
  }

  public function testDeferredReadyStoresReceiptButLeavesJobRunningUntilVerified(): void {
    $request = $this->request(14, DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $package = $this->publishedPackage('published', 'district-defer', 'version-defer');
    $copies = $this->copies($package);
    $runtime_id = $copies->runtimeDistrictId($package, 14);
    $dispatcher = $this->dispatcher($copies, $provisioner);

    $result = $dispatcher->dispatch($request, $package, ['timestamp' => 100, 'defer_ready' => TRUE]);

    self::assertTrue($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_READY, $result['status']);
    self::assertSame($runtime_id, $result['receipt_ref']);

    $job = $this->ledger->status(14, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_RUNNING, $job['status']);
    self::assertSame(DistrictJobLedger::READINESS_PENDING, $job['readiness_status']);
    self::assertSame($runtime_id, $job['receipt_ref']);
    self::assertSame(1, (int) $job['attempts']);

    // Re-recording the same receipt on the still-running job is idempotent.
    $this->ledger->markCopied($request, $runtime_id);
    self::assertSame(1, (int) $this->ledger->status(14, 'Forseti', 0, $this->district)['attempts']);

    $this->ledger->markReady($request, $runtime_id);
    $job = $this->ledger->status(14, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_READY, $job['status']);
    self::assertSame(DistrictJobLedger::READINESS_READY, $job['readiness_status']);
    self::assertSame($runtime_id, $job['receipt_ref']);
    self::assertSame(1, (int) $job['attempts']);
  }

  public function testExecutorResultWithoutRuntimeIdentityFailsWithReceiptMissing(): void {
    $request = $this->request(15, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::once())->method('provision')->willReturn('');
    $dispatcher = $this->dispatcher($this->copiesWithoutWrites(), $provisioner);

    $result = $dispatcher->dispatch($request, $this->privatePackage(15), ['party_level' => 1]);

    self::assertTrue($result['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $result['status']);
    self::assertNull($result['receipt_ref']);
    self::assertSame('district_job_receipt_missing', $result['error']);
    $job = $this->ledger->status(15, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertNull($job['receipt_ref']);
  }

  public function testMismatchedExecutorAndSourcePinConflictFailWithoutCopying(): void {
    $request = $this->request(16, DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::never())->method('provision');
    $dispatcher = $this->dispatcher($this->copiesWithoutWrites(), $provisioner);

    // Authored-copy jobs route to the shared canonical executor; a private
    // package only routes to campaign-private generation, so dispatch stops.
    $mismatch = $dispatcher->dispatch($request, $this->privatePackage(16), ['party_level' => 1]);
    self::assertFalse($mismatch['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $mismatch['status']);
    self::assertSame('district_job_executor_mismatch', $mismatch['error']);
    self::assertNull($mismatch['receipt_ref']);
    $job = $this->ledger->status(16, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertNull($job['receipt_ref']);

    $pinned = $this->request(17, DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY, ['source_version_id' => 'v-pin']);
    $this->ledger->enqueue($pinned);
    $package = $this->publishedPackage('published', 'district-pin', 'v-pin');
    $conflict = $dispatcher->dispatch($pinned, $package, [
      'timestamp' => 100,
      'request' => array_replace($pinned, ['source_version_id' => 'v-conflict']),
    ]);
    self::assertFalse($conflict['dispatched']);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $conflict['status']);
    self::assertSame('district_job_source_version_conflict', $conflict['error']);
    self::assertNull($conflict['receipt_ref']);
    $job = $this->ledger->status(17, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertNull($job['receipt_ref']);
  }

  public function testThrowOnFailureRethrowsExecutorException(): void {
    $request = $this->request(18, DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE);
    $this->ledger->enqueue($request);
    $provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $provisioner->expects(self::once())->method('provision')->willThrowException(new \RuntimeException('provisioner exploded'));
    $dispatcher = $this->dispatcher($this->copiesWithoutWrites(), $provisioner);

    $thrown = NULL;
    try {
      $dispatcher->dispatch($request, $this->privatePackage(18), ['party_level' => 1, 'throw_on_failure' => TRUE]);
    }
    catch (\RuntimeException $exception) {
      $thrown = $exception;
    }
    self::assertNotNull($thrown);
    self::assertSame('provisioner exploded', $thrown->getMessage());
    $job = $this->ledger->status(18, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_RUNNING, $job['status']);
    self::assertNull($job['receipt_ref']);
  }

  public function testSourceContractKeepsStateAndExecutionInExistingOwners(): void {
    $source = (string) file_get_contents(dirname(__DIR__, 5) . '/src/Service/Generation/DistrictJobExecutorDispatcher.php');
    foreach ([
      '->markRunning(',
      '->markReady(',
      '->markFailed(',
      '->executeRoute(',
    ] as $token) {
      self::assertStringContainsString($token, $source);
    }
    foreach ([
      '->insert(',
      '->update(',
      '->delete(',
      '->select(',
      '->query(',
      'startTransaction(',
    ] as $token) {
      self::assertStringNotContainsString($token, $source);
    }
  }

  public function testCopyCommitSettlesReceiptInsideTheCopyTransaction(): void {
    $request = $this->request(12, DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY);
    $this->ledger->enqueue($request);
    $package = $this->publishedPackage('published', 'district-atomic', 'version-atomic');
    $copies = $this->copies($package);
    $runtime_id = $copies->runtimeDistrictId($package, 12);
    $dispatcher = $this->dispatcher($copies, $this->createMock(ForestCaveDistrictProvisionerInterface::class));
    $result = $dispatcher->dispatch($request, $package, ['timestamp' => 100, 'defer_ready' => TRUE]);

    self::assertTrue($result['dispatched']);
    self::assertSame($runtime_id, $result['receipt_ref']);
    $job = $this->ledger->status(12, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_RUNNING, $job['status']);
    self::assertSame($runtime_id, $job['receipt_ref']);
  }

  public function testCopyCommitRollsBackLedgerReceiptWhenCopyThrows(): void {
    $request = $this->request(11, DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY);
    $this->ledger->enqueue($request);
    $package = $this->publishedPackage('published', 'district-rollback', 'version-rollback');
    $database = $this->createMock(Connection::class);
    $database->expects(self::once())->method('startTransaction')->willReturn(new class {
      public function rollBack(): void {}
    });
    $database->expects(self::never())->method('insert');
    $database->expects(self::never())->method('update');
    $copies = $this->copiesService($database);
    $dispatcher = $this->dispatcher($copies, $this->createMock(ForestCaveDistrictProvisionerInterface::class));
    $result = $dispatcher->dispatch($request, $package, ['timestamp' => 100, 'defer_ready' => TRUE]);

    self::assertSame(DistrictJobLedger::STATUS_FAILED, $result['status']);
    self::assertNull($result['receipt_ref']);
    self::assertNotNull($result['error']);
    $job = $this->ledger->status(11, 'Forseti', 0, $this->district);
    self::assertSame(DistrictJobLedger::STATUS_FAILED, $job['status']);
    self::assertNull($job['receipt_ref']);
  }

  private function dispatcher(
    PublishedDistrictCopyService $copies,
    ForestCaveDistrictProvisionerInterface $provisioner,
  ): DistrictJobExecutorDispatcher {
    $router = new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy());
    return new DistrictJobExecutorDispatcher(
      $this->ledger,
      $router,
      new DistrictCopyExecutorAdapter($router, $copies, $provisioner),
    );
  }

  private function copies(array $package): PublishedDistrictCopyService {
    $source_dungeon_id = (string) $package['source_dungeon_id'];
    $source_version_id = (string) $package['source_version_id'];
    $select = $this->createMock(SelectInterface::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('range')->willReturnSelf();
    $select->method('execute')->willReturn(new class($source_dungeon_id, $source_version_id) {
      public function __construct(
        private readonly string $source_dungeon_id,
        private readonly string $source_version_id,
      ) {}

      public function fetchAll(): array {
        return [[
          'dungeon_id' => 'runtime-district',
          'source_dungeon_id' => $this->source_dungeon_id,
          'world_id' => 'Forseti',
          'level_id' => 0,
          'dungeon_data' => '{"district":{"source_version_id":"' . $this->source_version_id . '"}}',
        ]];
      }

    });
    $database = $this->createMock(Connection::class);
    $database->expects(self::once())->method('select')->with('dc_campaign_maps', 'm')->willReturn($select);
    $database->method('startTransaction')->willReturn(new class {

      public function rollBack(): void {}

    });
    return $this->copiesService($database);
  }

  private function copiesWithoutWrites(): PublishedDistrictCopyService {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('select');
    $database->expects(self::never())->method('startTransaction');
    return $this->copiesService($database);
  }

  private function copiesService(Connection $database): PublishedDistrictCopyService {
    return new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
  }

  private function request(int $campaign_id, string $source_kind, array $extra = []): array {
    return array_replace([
      'campaign_id' => $campaign_id,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => $source_kind,
      'h3_r10' => $this->district,
      'seed' => 1234,
    ], $extra);
  }

  private function publishedPackage(string $scope, string $source_dungeon_id, string $source_version_id): array {
    return array_replace($this->package($scope, NULL), [
      'source_dungeon_id' => $source_dungeon_id,
      'source_version_id' => $source_version_id,
      'entry_h3_index_res14' => H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14),
    ]);
  }

  private function privatePackage(int $campaign_id): array {
    return $this->package('campaign_generated', $campaign_id);
  }

  private function package(string $scope, ?int $generated_campaign_id): array {
    $metadata = [];
    if ($generated_campaign_id !== NULL) {
      $metadata['generated_campaign_id'] = $generated_campaign_id;
    }
    $room_row = [
      'contents_data' => [
        '_source' => [
          'kind' => 'published_district_copy',
          'canonical_scope' => $scope,
        ],
      ],
    ];
    if ($scope === 'campaign_generated') {
      $room_row['layout_data'] = [
        'metadata' => [
          'campaign_source' => [
            'canonical_scope' => $scope,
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
