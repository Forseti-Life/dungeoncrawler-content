<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\DistrictElevationQueueWorker;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationProviderInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Covers the DG-010 district elevation queue worker contract.
 */
#[Group('dungeoncrawler_content')]
final class DistrictElevationQueueWorkerTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';
  private const R8 = '882a134d45fffff';

  private Connection $database;
  private ElevationCacheRepository $cache;
  private ElevationJobLedger $ledger;
  private DistrictGenerationReceiptRepository $receipts;
  private DistrictGenerationCoordinator $coordinator;
  private DistrictElevationService $elevation;
  private ElevationProviderInterface $provider;
  private QueueFactory $queues;
  private array $queueItems = [];

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_generation_receipts} (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');

    $this->cache = new ElevationCacheRepository($this->database);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new ElevationJobLedger($this->database, $lock);
    $this->receipts = new DistrictGenerationReceiptRepository($this->database, $lock);

    $region = [
      'h3_index_h8' => self::R8,
      'source_dataset' => 'canonical_geographic_region',
      'source_resolution' => 'h8',
      'source_priority' => 1,
      'region_code' => 'REG-882A134D45FFFFF',
      'region_name' => 'Pale Vale',
      'biome_name' => 'temperate_broadleaf',
      'realm_name' => 'Pale Vale',
      'environment_type' => 'forest',
      'color_rgb' => '#336633',
    ];
    $resolver = new class([self::R8 => $region]) extends GeographicRegionResolver {

      public function __construct(private array $rows) {
        parent::__construct(NULL);
      }

      public function resolveH8Regions(): array {
        return $this->rows;
      }

    };
    $this->coordinator = new DistrictGenerationCoordinator($resolver, $this->cache, $this->ledger, $this->receipts);

    $this->provider = new class implements ElevationProviderInterface {

      public int $calls = 0;

      public ?\Throwable $failure = NULL;

      public function source(): string {
        return 'fake';
      }

      public function datasetForPoint(float $latitude, float $longitude): string {
        return 'fake_dataset';
      }

      public function resolutionMeters(string $dataset): float {
        return 10.0;
      }

      public function fetchElevations(array $h3_indexes, string $dataset): array {
        $this->calls++;
        if ($this->failure !== NULL) {
          throw $this->failure;
        }
        $points = [];
        foreach ($h3_indexes as $h3_index) {
          $points[$h3_index] = new ElevationPointResult($h3_index, 42.5, 'fake', $dataset, 10.0, 'NAVD88');
        }
        return $points;
      }

    };

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $this->elevation = new DistrictElevationService(
      $this->database,
      $this->provider,
      $logger_factory,
      NULL,
      $this->cache,
    );

    $queue = $this->createMock(QueueInterface::class);
    $queue->method('createItem')->willReturnCallback(function ($item): int {
      $this->queueItems[] = $item;
      return count($this->queueItems);
    });
    $this->queues = $this->createMock(QueueFactory::class);
    $this->queues->method('get')->with(DistrictElevationQueueWorker::QUEUE_ID)->willReturn($queue);
  }

  public function testEnqueueRecordsLedgerJobAndQueuePayloadOnce(): void {
    $worker = $this->worker();
    $this->assertTrue($worker->enqueue($this->request(['ignored' => 'value'])));
    $this->assertFalse($worker->enqueue($this->request()));

    $job = $this->ledger->status(7, 'Forseti', 0, self::R10);
    $this->assertNotNull($job);
    $this->assertSame(ElevationJobLedger::STATUS_PENDING, $job['status']);
    $this->assertSame(0, (int) $job['attempts']);
    $this->assertCount(1, $this->queueItems);
    $this->assertSame([
      'kind' => DistrictElevationQueueWorker::ITEM_KIND,
      'request' => $this->request(),
    ], $this->queueItems[0]);

    try {
      $worker->enqueue($this->request(['campaign_id' => 0]));
      $this->fail('Invalid elevation identity must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('elevation_job_request_invalid', $exception->getMessage());
    }
    $this->assertCount(1, $this->queueItems);
  }

  public function testEnqueueFailureMarksLedgerJobFailed(): void {
    $queue = $this->createMock(QueueInterface::class);
    $queue->method('createItem')->willThrowException(new \RuntimeException('queue_unavailable'));
    $queues = $this->createMock(QueueFactory::class);
    $queues->method('get')->with(DistrictElevationQueueWorker::QUEUE_ID)->willReturn($queue);
    $worker = new DistrictElevationQueueWorker(
      [],
      'test',
      [],
      $queues,
      $this->ledger,
      $this->elevation,
      $this->coordinator,
      $this->receipts,
    );

    try {
      $worker->enqueue($this->request());
      $this->fail('Queue insertion failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('queue_unavailable', $exception->getMessage());
    }
    $job = $this->ledger->status(7, 'Forseti', 0, self::R10);
    $this->assertSame(ElevationJobLedger::STATUS_FAILED, $job['status']);
    $this->assertSame('queue_unavailable', $job['last_error']);
  }

  public function testProcessResolvesElevationAndRefreshesReceipt(): void {
    $created = $this->coordinator->createOrResume($this->previewRequest());
    $this->assertSame('pending', $created['receipt']['elevation_state']['status']);
    $this->assertFalse($created['receipt']['readiness']['ready']);

    $worker = $this->worker();
    $this->assertTrue($worker->enqueue($this->request()));
    $worker->processItem($this->queueItems[0]);

    $this->assertSame(25, $this->provider->calls);
    $this->assertSame(2401, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));
    $job = $this->ledger->status(7, 'Forseti', 0, self::R10);
    $this->assertSame(ElevationJobLedger::STATUS_READY, $job['status']);
    $this->assertSame(1, (int) $job['attempts']);
    $this->assertSame('district-elevation:' . self::R10, $job['result_ref']);
    $this->assertNull($job['last_error']);

    $receipt = $this->loadReceipt();
    $this->assertSame('ready', $receipt['elevation_state']['status']);
    $this->assertSame(2401, $receipt['elevation_state']['prefilled_cells']);
    $this->assertSame(2401, $receipt['elevation_state']['total_cells']);
    $this->assertSame('ready', $receipt['readiness']['status']);
    $this->assertTrue($receipt['readiness']['ready']);
    $this->assertSame([], $receipt['readiness']['blockers']);
    $this->assertSame('passed', $receipt['validation']['status']);
    $this->assertTrue($receipt['validation']['valid']);

    $worker->processItem($this->queueItems[0]);
    $this->assertSame(25, $this->provider->calls);
    $this->assertSame(1, (int) $this->ledger->status(7, 'Forseti', 0, self::R10)['attempts']);
  }

  public function testProviderFailureMarksJobAndReceiptFailed(): void {
    $this->coordinator->createOrResume($this->previewRequest());
    $this->provider->failure = new \RuntimeException(str_repeat('provider outage ', 100));
    $worker = $this->worker();
    $this->assertTrue($worker->enqueue($this->request()));

    try {
      $worker->processItem($this->queueItems[0]);
      $this->fail('Provider failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('provider outage ', $exception->getMessage());
    }

    $job = $this->ledger->status(7, 'Forseti', 0, self::R10);
    $this->assertSame(ElevationJobLedger::STATUS_FAILED, $job['status']);
    $this->assertSame(1, (int) $job['attempts']);
    $this->assertNull($job['result_ref']);
    $this->assertSame(1000, mb_strlen($job['last_error']));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));

    $receipt = $this->loadReceipt();
    $this->assertSame('failed', $receipt['elevation_state']['status']);
    $this->assertSame(0, $receipt['elevation_state']['prefilled_cells']);
    $this->assertSame(mb_substr(trim($job['last_error']), 0, 512), $receipt['elevation_state']['errors'][0]);
    $this->assertSame('failed', $receipt['readiness']['status']);
    $this->assertFalse($receipt['readiness']['ready']);
    $this->assertSame([DistrictGenerationCoordinator::BLOCKER_ELEVATION_FAILED], $receipt['readiness']['blockers']);
    $this->assertSame('retry_district_elevation', $receipt['readiness']['next_action']);

    $worker->processItem($this->queueItems[0]);
    $this->assertSame(1, $this->provider->calls);
    $this->assertSame(1, (int) $this->ledger->status(7, 'Forseti', 0, self::R10)['attempts']);
  }

  public function testUnclaimableQueueItemsAreHandledSafely(): void {
    $worker = $this->worker();
    foreach ([
      'invalid',
      ['kind' => 'other', 'request' => $this->request()],
      ['kind' => DistrictElevationQueueWorker::ITEM_KIND, 'request' => 'invalid'],
    ] as $payload) {
      try {
        $worker->processItem($payload);
        $this->fail('Invalid queue payload must fail.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('elevation_queue_item_invalid', $exception->getMessage());
      }
    }

    $worker->process($this->request());
    $this->assertSame(0, $this->provider->calls);

    $this->assertTrue($worker->enqueue($this->request()));
    $this->ledger->markRunning($this->request());
    $this->ledger->markReady($this->request(), 'result:existing');
    $worker->processItem($this->queueItems[0]);
    $this->assertSame(0, $this->provider->calls);
    $this->assertSame(1, (int) $this->ledger->status(7, 'Forseti', 0, self::R10)['attempts']);
  }

  public function testBusyClaimIsNotTreatedAsSkipped(): void {
    $worker = $this->worker();
    $this->assertTrue($worker->enqueue($this->request()));

    $busy_lock = $this->createMock(LockBackendInterface::class);
    $busy_lock->method('acquire')->willReturn(FALSE);
    $busy_ledger = new ElevationJobLedger($this->database, $busy_lock);
    $busy_worker = new DistrictElevationQueueWorker(
      [],
      'test',
      [],
      $this->queues,
      $busy_ledger,
      $this->elevation,
      $this->coordinator,
      $this->receipts,
    );
    try {
      $busy_worker->processItem($this->queueItems[0]);
      $this->fail('Busy claim must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('elevation_job_busy', $exception->getMessage());
    }
    $this->assertSame(0, $this->provider->calls);
    $this->assertSame(ElevationJobLedger::STATUS_PENDING, $this->ledger->status(7, 'Forseti', 0, self::R10)['status']);
  }

  public function testFactoryUsesRegisteredServices(): void {
    $container = new ContainerBuilder();
    $container->set('queue', $this->queues);
    $container->set('dungeoncrawler_content.elevation_job_ledger', $this->ledger);
    $container->set('dungeoncrawler_content.district_elevation', $this->elevation);
    $container->set('dungeoncrawler_content.district_generation_coordinator', $this->coordinator);
    $container->set('dungeoncrawler_content.district_generation_receipts', $this->receipts);
    $worker = DistrictElevationQueueWorker::create(
      $container,
      [],
      'dungeoncrawler_content.district_elevation',
      [],
    );
    $this->assertInstanceOf(DistrictElevationQueueWorker::class, $worker);
    $this->assertTrue($worker->enqueue($this->request()));
  }

  private function worker(): DistrictElevationQueueWorker {
    return new DistrictElevationQueueWorker(
      [],
      'test',
      [],
      $this->queues,
      $this->ledger,
      $this->elevation,
      $this->coordinator,
      $this->receipts,
    );
  }

  private function request(array $overrides = []): array {
    return array_replace([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => self::R10,
    ], $overrides);
  }

  private function previewRequest(array $overrides = []): array {
    return array_replace([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'city',
      'h3_r10' => self::R10,
      'source_scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
      'seed' => 12345,
      'map_context_id' => 'map_context_01',
    ], $overrides);
  }

  private function loadReceipt(): array {
    $wrapper = $this->receipts->load('7', 'Forseti', 0, self::R10);
    $this->assertNotNull($wrapper);
    return $wrapper['receipt'];
  }

  private function countRows(string $table): int {
    return (int) $this->database->select($table)->countQuery()->execute()->fetchField();
  }

}
