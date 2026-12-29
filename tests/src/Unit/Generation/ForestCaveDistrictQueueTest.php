<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Database\Connection as DatabaseConnection;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\AdjacentDistrictCopyQueueWorker;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\ForestCaveDistrictQueueWorker;
use Drupal\dungeoncrawler_content\Service\CampaignDeletionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationException;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[Group('dungeoncrawler_content')]
final class ForestCaveDistrictQueueTest extends UnitTestCase {

  private array $items = [];
  private Connection $database;
  private ForestCaveDistrictProvisionerInterface $provisioner;
  private ForestCaveDistrictQueue $service;
  private string $entry;
  private string $district;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $queue = $this->createMock(QueueInterface::class);
    $queue->method('createItem')->willReturnCallback(function ($item): int {
      $this->items[] = $item;
      return count($this->items);
    });
    $queues = $this->createMock(QueueFactory::class);
    $queues->method('get')->with(ForestCaveDistrictQueue::QUEUE_ID)->willReturn($queue);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->provisioner = $this->createMock(ForestCaveDistrictProvisionerInterface::class);
    $this->service = new ForestCaveDistrictQueue($this->database, $queues, $lock, $this->provisioner);
    $this->entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $this->district = H3SpatialHelper::h3CellParent($this->entry, 10);
  }

  public function testWorkerDoesNotExpandTheQueue(): void {
    $this->provisioner->expects($this->once())->method('provision')->willReturn('runtime-district');
    $this->provisioner->expects($this->once())->method('populate')->with(
      $this->callback(fn(array $request): bool => $request['party_level'] === 3 && $request['population_rule'] === ForestCaveDistrictQueue::POPULATION_RULE),
      'runtime-district',
    );
    $this->assertTrue($this->service->enqueueInitial(1, 'world', $this->district, 'seed', 3, ForestCaveDistrictQueue::POPULATION_RULE));
    $this->assertFalse($this->service->enqueueInitial(1, 'world', $this->district, 'seed', 3, ForestCaveDistrictQueue::POPULATION_RULE));
    $worker = new ForestCaveDistrictQueueWorker([], 'test', [], $this->copyService(), $this->service);
    $worker->processItem($this->items[0]);
    $this->assertCount(1, $this->items);
    $this->assertSame('ready', $this->service->status(1, 'world', 0, $this->district)['status']);
  }

  public function testPlannedPrefetchEnqueuesLedgerJobOnForestQueue(): void {
    $job = [
      'campaign_id' => 1,
      'world_id' => 'world',
      'level_id' => 0,
      'profile_id' => ForestCaveDistrictQueue::PROFILE_ID,
      'source_kind' => DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE,
      'h3_r10' => $this->district,
      'private_policy' => [
        'seed_text' => 'seed',
        'party_level' => 3,
        'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
        'vertical_rule' => ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER,
      ],
    ];
    $ledger = $this->serviceLedger();
    $ledger->enqueue($job);
    $row = $ledger->status(1, 'world', 0, $this->district);

    $this->assertTrue($this->service->enqueuePlanned($row));
    $this->assertCount(1, $this->items);
    $this->assertSame($this->district, $this->items[0]['request']['district_h3']);
  }

  public function testPopulationFailureIsNotReadyOrExpanded(): void {
    $this->database->query('CREATE TABLE {test_generated_district} (district_id TEXT)');
    $this->provisioner->method('provision')->willReturnCallback(function (): string {
      $this->database->insert('test_generated_district')->fields(['district_id' => 'runtime-district'])->execute();
      return 'runtime-district';
    });
    $this->provisioner->method('populate')->willThrowException(new \RuntimeException('population unavailable'));
    $this->service->enqueueInitial(2, 'world', $this->district, 'seed', 2, ForestCaveDistrictQueue::POPULATION_RULE);
    try {
      $this->service->process($this->items[0]);
      $this->fail('Population failure must propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('population unavailable', $exception->getMessage());
    }
    $state = $this->service->status(2, 'world', 0, $this->district);
    $this->assertSame('failed', $state['status']);
    $this->assertSame('population unavailable', $state['last_error']);
    $this->assertNull($state['runtime_district_id']);
    $this->assertSame(0, (int) $this->database->select('test_generated_district')->countQuery()->execute()->fetchField());
    $this->assertCount(1, $this->items);
  }

  public function testCanonicalFailureFindingsAndExplicitRetryPreservePolicy(): void {
    $calls = 0;
    $this->provisioner->method('provision')->willReturnCallback(static function () use (&$calls): string {
      if ($calls++ === 0) {
        throw new CanonicalGenerationException('generation_provider_failed', [[
          'code' => 'generation_provider_failed', 'pointer' => '/provider',
          'message' => 'Canonical provider unavailable for this generation request.', 'severity' => 'error',
        ]]);
      }
      return 'runtime';
    });
    $this->service->enqueueInitial(1, 'world', $this->district, 'same-seed', 3, ForestCaveDistrictQueue::POPULATION_RULE);
    try {
      $this->service->process($this->items[0]);
      $this->fail('Provider failure must propagate.');
    }
    catch (CanonicalGenerationException) {}
    $failed = $this->service->status(1, 'world', 0, $this->district);
    $diagnostic = json_decode($failed['last_error'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('failed', $failed['status']);
    $this->assertSame('generation_provider_failed', $diagnostic['code']);
    $this->assertSame('/provider', $diagnostic['findings'][0]['pointer']);
    $this->assertStringContainsString('Canonical provider unavailable', $diagnostic['findings'][0]['message']);
    $this->assertTrue($this->service->retryFailed(1, 'world', 0, $this->district));
    $this->assertSame($this->items[0], $this->items[1]);
    $pending = $this->service->status(1, 'world', 0, $this->district);
    $this->assertSame('pending', $pending['status']);
    $this->assertNull($pending['last_error']);
    try {
      $this->service->retryFailed(1, 'world', 0, $this->district);
      $this->fail('Pending jobs must not be retried.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('forest_cave_retry_requires_failed_status', $exception->getMessage());
    }
    $worker = new ForestCaveDistrictQueueWorker([], 'test', [], $this->copyService(), $this->service);
    $worker->processItem($this->items[1]);
    $this->assertSame('ready', $this->service->status(1, 'world', 0, $this->district)['status']);
    $this->expectExceptionMessage('forest_cave_retry_requires_failed_status');
    $this->service->retryFailed(1, 'world', 0, $this->district);
  }

  public function testCanonicalDiagnosticsAreBoundedValidJson(): void {
    $findings = array_fill(0, 20, ['code' => 'provider', 'pointer' => '/provider', 'message' => str_repeat('\"🌳', 1000), 'severity' => 'error']);
    $this->provisioner->method('provision')->willThrowException(new CanonicalGenerationException('generation_provider_failed', $findings));
    $this->service->enqueueInitial(1, 'world', $this->district, 'seed', 3, ForestCaveDistrictQueue::POPULATION_RULE);
    try {
      $this->service->process($this->items[0]);
      $this->fail('Generation must fail.');
    }
    catch (CanonicalGenerationException) {}
    $json = $this->service->status(1, 'world', 0, $this->district)['last_error'];
    $this->assertLessThanOrEqual(1000, strlen($json));
    $this->assertNotEmpty(json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR)['findings']);
  }

  public function testLayerLocksAcquireInSortedOrderAndReleaseOnContention(): void {
    $acquired = [];
    $released = [];
    $attempts = 0;
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback(
      static function (string $name) use (&$acquired, &$attempts): bool {
        $acquired[] = $name;
        return ++$attempts !== 2;
      },
    );
    $lock->method('release')->willReturnCallback(
      static function (string $name) use (&$released): void {
        $released[] = $name;
      },
    );
    $service = new ForestCaveDistrictQueue(
      $this->database,
      $this->createMock(QueueFactory::class),
      $lock,
      $this->createMock(ForestCaveDistrictProvisionerInterface::class),
    );
    $method = new \ReflectionMethod($service, 'acquireLayerLocks');
    $base = [
      'campaign_id' => 1,
      'world_id' => 'world',
      'district_h3' => $this->district,
    ];

    try {
      $method->invoke($service, [
        $base + ['level_id' => 2],
        $base + ['level_id' => -1],
        $base + ['level_id' => 0],
      ]);
      $this->fail('Layer lock contention must return busy.');
    }
    catch (\ReflectionException) {
      throw new \RuntimeException('Layer lock test invocation failed.');
    }
    catch (\RuntimeException $exception) {
      $this->assertTrue(DistrictJobBusyException::isBusy($exception));
    }

    $this->assertCount(2, $acquired);
    $this->assertSame([$acquired[0]], $released);
    $minus_one = 'forest_cave.layer.' . hash('sha256', json_encode([
      1, 'world', -1, $this->district,
    ], JSON_THROW_ON_ERROR));
    $zero = 'forest_cave.layer.' . hash('sha256', json_encode([
      1, 'world', 0, $this->district,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame([$minus_one, $zero], $acquired);
  }

  public function testRequiresExplicitPopulationConfiguration(): void {
    $this->expectExceptionMessage('forest_cave_district_request_invalid');
    $this->service->enqueueInitial(1, 'world', $this->district, 'seed', 0, '');
  }

  public function testWorkerFailsClosedWithoutProvisioner(): void {
    $worker = new AdjacentDistrictCopyQueueWorker([], 'test', [], $this->copyService());
    $this->expectExceptionMessage('forest_cave_district_provisioner_unavailable');
    $worker->processItem(['kind' => ForestCaveDistrictQueue::ITEM_KIND]);
  }

  public function testDedicatedWorkerFactoryReusesExistingDispatch(): void {
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.published_district_copy', $this->copyService());
    $container->set('dungeoncrawler_content.forest_cave_district_queue', $this->service);
    $worker = ForestCaveDistrictQueueWorker::create($container, [], ForestCaveDistrictQueue::QUEUE_ID, []);
    $this->assertInstanceOf(ForestCaveDistrictQueueWorker::class, $worker);
    $this->assertInstanceOf(AdjacentDistrictCopyQueueWorker::class, $worker);
    $this->provisioner->expects($this->once())->method('provision')->willReturn('runtime');
    $this->service->enqueueInitial(1, 'world', $this->district, 'seed', 3, ForestCaveDistrictQueue::POPULATION_RULE);
    $worker->processItem($this->items[0]);
    $this->assertSame('ready', $this->service->status(1, 'world', 0, $this->district)['status']);
    $this->assertCount(1, $this->items);
  }

  public function testPolicyConflictAndCampaignCleanup(): void {
    $this->service->enqueueInitial(3, 'world', $this->district, 'seed', 2, ForestCaveDistrictQueue::POPULATION_RULE);
    try {
      $this->service->enqueueInitial(3, 'world', $this->district, 'different', 2, ForestCaveDistrictQueue::POPULATION_RULE);
      $this->fail('A district policy must not change after it is queued.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('forest_cave_district_policy_conflict', $exception->getMessage());
    }
    (new CampaignDeletionService($this->database))->deleteCampaignRows(3);
    $this->assertNull($this->service->status(3, 'world', 0, $this->district));
    $this->service->process($this->items[0]);
  }

  public function testStalePendingJobIsRequeuedOnce(): void {
    $this->service->enqueueInitial(4, 'world', $this->district, 'seed', 2, ForestCaveDistrictQueue::POPULATION_RULE);
    $this->assertSame(0, $this->service->requeueStalePending());
    $this->database->update('dungeoncrawler_content_district_jobs')->fields(['updated' => time() - 901])->execute();
    $this->assertSame(1, $this->service->requeueStalePending());
    $this->assertSame(0, $this->service->requeueStalePending());
    $this->assertCount(2, $this->items);
    $this->assertSame($this->items[0], $this->items[1]);
  }

  public function testCombatPlacementDoesNotExpandDistrictQueue(): void {
    $this->provisioner->method('provision')->willReturn('runtime-district');
    $this->service->enqueueInitial(1, 'world', $this->district, 'seed', 2, ForestCaveDistrictQueue::POPULATION_RULE);
    $this->service->process($this->items[0]);
    $this->database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, type TEXT, state_data TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, updated INTEGER)');
    $this->database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, source_q INTEGER, source_r INTEGER, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT)');
    $this->database->insert('dc_campaign_maps')->fields(['campaign_id' => 1, 'dungeon_id' => 'map', 'world_id' => 'world', 'level_id' => 0])->execute();
    $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'map', 'room_id' => 'room', 'source_q' => 0, 'source_r' => 0,
      'h3_index' => $this->entry, 'h3_resolution' => 14, 'cell_role' => 'room_hex',
    ])->execute();
    foreach (['npc', 'pc'] as $index => $type) {
      $this->database->insert('dc_campaign_characters')->fields([
        'id' => $index + 1, 'campaign_id' => 1, 'instance_id' => $type, 'type' => $type,
        'state_data' => '{}', 'position_h3' => $this->entry, 'position_world_id' => 'world',
        'position_level_id' => 0, 'updated' => 1,
      ])->execute();
    }
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))->newInstanceWithoutConstructor();
    $sync = new \ReflectionMethod(EncounterActionExecutor::class, 'syncCampaignCharacterPlacement');
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $this->database);
    \Drupal::setContainer($container);
    try {
      $this->assertSame($this->entry, $sync->invoke($executor, 1, 'npc', $this->entry));
      $this->assertCount(1, $this->items);
      $this->assertSame($this->entry, $sync->invoke($executor, 1, 'pc', $this->entry));
      $this->assertCount(1, $this->items);
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  public function testPositiveVerticalPairIsProvisionedLinkedAndOrdered(): void {
    $campaign = $this->findCampaign(fn(int $c): bool => $this->selected($c, 1) && !$this->selected($c, 0) && !$this->selected($c, 2));
    $requests = [];
    $populated = [];
    $linked = [];
    $this->provisioner->expects($this->exactly(2))->method('provision')->willReturnCallback(function (array $request) use (&$requests): string {
      $requests[] = $request;
      return 'runtime:' . $request['level_id'];
    });
    $this->provisioner->expects($this->exactly(2))->method('populate')->willReturnCallback(function (array $request, string $runtime) use (&$populated): void {
      $populated[] = [$request['level_id'], $runtime];
    });
    $this->provisioner->expects($this->once())->method('linkStairs')->willReturnCallback(function (int $campaign_id, string $upper, string $lower) use (&$linked): void {
      $linked[] = [$campaign_id, $upper, $lower];
    });
    $this->service->enqueueInitial($campaign, 'world', $this->district, 'seed', 2, ForestCaveDistrictQueue::POPULATION_RULE);
    $this->service->process($this->items[0]);
    $this->assertSame([1, 0], array_column($requests, 'level_id'));
    $this->assertSame([[1, 'runtime:1'], [0, 'runtime:0']], $populated);
    $this->assertSame([[$campaign, 'runtime:1', 'runtime:0']], $linked);
    $this->assertSame('runtime:1', $this->service->status($campaign, 'world', 1, $this->district)['runtime_district_id']);
    $this->assertSame('ready', $this->service->status($campaign, 'world', 0, $this->district)['status']);
  }

  public function testExplicitPairedBelowRuleOverridesPlannerSelection(): void {
    $campaign = 901;
    $this->database->insert('dc_campaigns')->fields(['id' => $campaign])->execute();
    $levels = [];
    $this->provisioner->expects($this->exactly(2))->method('provision')
      ->willReturnCallback(function (array $request) use (&$levels): string {
        $levels[] = $request['level_id'];
        return 'runtime:' . $request['level_id'];
      });
    $this->provisioner->expects($this->exactly(2))->method('populate');
    $this->provisioner->expects($this->once())->method('linkStairs');

    $this->service->enqueueInitial(
      $campaign,
      'world',
      $this->district,
      'seed',
      1,
      ForestCaveDistrictQueue::POPULATION_RULE,
      ForestCaveDistrictQueue::VERTICAL_RULE_PAIRED_BELOW,
    );
    $this->service->process($this->items[0]);

    $this->assertSame([0, -1], $levels);
  }

  public function testDownwardVerticalPairIsProvisionedLinkedAndOrdered(): void {
    $campaign = $this->findCampaign(fn(int $c): bool => $this->selected($c, 0) && !$this->selected($c, 1) && !$this->selected($c, -1));
    $requests = [];
    $populated = [];
    $linked = [];
    $this->provisioner->expects($this->exactly(2))->method('provision')->willReturnCallback(function (array $request) use (&$requests): string {
      $requests[] = $request;
      return 'runtime:' . $request['level_id'];
    });
    $this->provisioner->expects($this->exactly(2))->method('populate')->willReturnCallback(function (array $request, string $runtime) use (&$populated): void {
      $populated[] = [$request['level_id'], $runtime];
    });
    $this->provisioner->expects($this->once())->method('linkStairs')->willReturnCallback(function (int $campaign_id, string $upper, string $lower) use (&$linked): void {
      $linked[] = [$campaign_id, $upper, $lower];
    });
    $this->service->enqueueInitial($campaign, 'world', $this->district, 'seed', 2, ForestCaveDistrictQueue::POPULATION_RULE);
    $this->service->process($this->items[0]);
    $this->assertSame([0, -1], array_column($requests, 'level_id'));
    $this->assertSame([[0, 'runtime:0'], [-1, 'runtime:-1']], $populated);
    $this->assertSame([[$campaign, 'runtime:0', 'runtime:-1']], $linked);
    $this->assertSame('ready', $this->service->status($campaign, 'world', 0, $this->district)['status']);
    $this->assertSame('runtime:-1', $this->service->status($campaign, 'world', -1, $this->district)['runtime_district_id']);
  }

  public function testPositiveLevelRequestProcessesUpwardCompanionAndSchedulesPositiveNeighbors(): void {
    $campaign = $this->findCampaign(fn(int $c): bool => $this->selected($c, 2) && !$this->selected($c, 1) && !$this->selected($c, 3));
    $request = [
      'campaign_id' => $campaign,
      'world_id' => 'world',
      'level_id' => 1,
      'district_h3' => $this->district,
      'seed' => 'seed',
      'party_level' => 2,
      'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
    ];
    $ledger_lock = $this->createMock(LockBackendInterface::class);
    $ledger_lock->method('acquire')->willReturn(TRUE);
    $ledger = new DistrictJobLedger($this->database, $ledger_lock);
    $this->database->query('CREATE TABLE IF NOT EXISTS {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $this->database->insert('dc_campaigns')->fields(['id' => $campaign])->execute();
    $ledger->enqueue([
      'campaign_id' => $campaign,
      'world_id' => 'world',
      'level_id' => 1,
      'profile_id' => 'forest_cave_private',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE,
      'h3_r10' => $this->district,
      'private_policy' => [
        'seed_text' => 'seed',
        'party_level' => 2,
        'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
      ],
    ]);
    $requests = [];
    $linked = [];
    $this->provisioner->expects($this->exactly(2))->method('provision')->willReturnCallback(function (array $layer) use (&$requests): string {
      $requests[] = $layer;
      return 'runtime:' . $layer['level_id'];
    });
    $this->provisioner->expects($this->exactly(2))->method('populate');
    $this->provisioner->expects($this->once())->method('linkStairs')->willReturnCallback(function (int $campaign_id, string $upper, string $lower) use (&$linked): void {
      $linked[] = [$campaign_id, $upper, $lower];
    });
    $this->service->process(['kind' => ForestCaveDistrictQueue::ITEM_KIND, 'request' => $request]);
    $this->assertSame([2, 1], array_column($requests, 'level_id'));
    $this->assertSame([[$campaign, 'runtime:2', 'runtime:1']], $linked);
    $this->assertSame('runtime:1', $this->service->status($campaign, 'world', 1, $this->district)['runtime_district_id']);
    $this->assertSame('runtime:2', $this->service->status($campaign, 'world', 2, $this->district)['runtime_district_id']);
    $this->assertNull($this->service->status($campaign, 'world', 3, $this->district));
    $this->assertCount(0, $this->items);
  }

  private function selected(int $campaign, int $level): bool {
    return ForestCaveDistrictPlanner::proposesDownward((string) $campaign, 'world', $this->district, $level);
  }

  private function serviceLedger(): DistrictJobLedger {
    return (new \ReflectionProperty(ForestCaveDistrictQueue::class, 'ledger'))->getValue($this->service);
  }

  private function findCampaign(callable $predicate): int {
    for ($campaign = 1; $campaign < 100000; $campaign++) {
      if ($predicate($campaign)) {
        return $campaign;
      }
    }
    $this->fail('Unable to find a deterministic campaign matching the vertical policy predicate.');
  }

  private function copyService(): PublishedDistrictCopyService {
    return new PublishedDistrictCopyService(
      $this->createMock(DatabaseConnection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
  }

}
