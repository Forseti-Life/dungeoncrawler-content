<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Database\Connection as CoreConnection;
use Drupal\Core\Lock\NullLockBackend;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\dungeoncrawler_content\Controller\WorldController;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationReceiptRepository;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobRecoveryQueryService;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class WorldControllerReadinessTest extends UnitTestCase {

  public function testReadinessProjectionNormalizesStatusesAndCollapsesCampaigns(): void {
    $controller = $this->controller();
    $cell = '8928308280fffff';

    $payload = $controller->buildReadiness(array_merge([
      $this->row(11, $cell, 'ready', 'ready', ['receipt_ref' => 'receipt:district:11', 'updated' => 300]),
      $this->row(12, $cell, 'pending', 'pending', ['updated' => 100]),
      $this->row(26, $cell, 'ready', 'ready', ['receipt_ref' => 'receipt:district:26']),
      $this->row(31, $cell, 'pending', 'pending', ['world_id' => '']),
      $this->row(32, $cell, 'pending', 'pending', ['h3_r10' => '']),
    ], [
      // Reuse the same cell with separate level ids so each precedence branch
      // is observable without depending on campaign ordering.
      $this->row(41, $cell, 'pending', 'ready', ['level_id' => 1]),
      $this->row(42, $cell, 'running', 'blocked', ['level_id' => 2]),
      $this->row(43, $cell, 'failed', 'ready', ['level_id' => 3, 'last_error' => 'provider unavailable', 'attempts' => 2]),
      $this->row(44, $cell, 'ready', 'failed', ['level_id' => 4, 'last_error' => 'receipt mismatch']),
      $this->row(45, $cell, 'pending', 'blocked', ['level_id' => 5]),
      $this->row(46, $cell, 'ready', 'ready', ['level_id' => 6, 'receipt_ref' => 'receipt:district:46']),
    ]));

    $this->assertSame(['pending', 'running', 'ready', 'failed', 'blocked'], $payload['statuses']);
    $this->assertSame('Pending', $payload['status_labels']['pending']);
    $this->assertSame('Blocked', $payload['status_labels']['blocked']);
    $this->assertSame(
      ['pending' => 2, 'running' => 1, 'ready' => 1, 'failed' => 2, 'blocked' => 1],
      $payload['counts'],
    );
    $this->assertCount(7, $payload['entries']);

    $by_level = [];
    foreach ($payload['entries'] as $entry) {
      $by_level[$entry['level_id']] = $entry;
    }

    $level_zero = $by_level[0];
    $this->assertSame('pending', $level_zero['status']);
    $this->assertFalse($level_zero['ready']);
    $this->assertFalse($level_zero['retryable']);
    $this->assertSame(3, $level_zero['job_count']);
    $this->assertSame(['12', '11', '26'], array_column($level_zero['campaigns'], 'campaign_id'));

    $this->assertSame('pending', $by_level[1]['status']);
    $this->assertSame('running', $by_level[2]['status']);
    $this->assertSame('failed', $by_level[3]['status']);
    $this->assertTrue($by_level[3]['retryable']);
    $this->assertSame('provider unavailable', $by_level[3]['last_error']);
    $this->assertSame(2, $by_level[3]['attempts']);
    $this->assertSame('failed', $by_level[4]['status']);
    $this->assertSame('receipt mismatch', $by_level[4]['last_error']);
    $this->assertSame('blocked', $by_level[5]['status']);
    $this->assertSame('ready', $by_level[6]['status']);
    $this->assertTrue($by_level[6]['ready']);
    $this->assertSame('receipt:district:46', $by_level[6]['receipt_ref']);
  }

  public function testDensityPayloadAttachesDatabaseReadinessAndToleratesMissingTable(): void {
    $database = $this->database();
    $latitude = 30.2672;
    $longitude = -97.7431;
    $cell = H3SpatialHelper::latLngToH3Index($latitude, $longitude, 10);
    $database->insert('dungeoncrawler_content_district_jobs')->fields([
      'job_key' => 'district:Forseti:0:' . $cell . ':1',
      'campaign_id' => 1,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r8' => H3SpatialHelper::h3CellParent($cell, 8),
      'h3_r10' => $cell,
      'profile_id' => 'default',
      'source_kind' => 'test',
      'seed' => 1,
      'urgency' => 'normal',
      'request_hash' => str_repeat('a', 64),
      'request_json' => '{}',
      'status' => 'failed',
      'readiness_status' => 'pending',
      'receipt_ref' => NULL,
      'last_error' => 'provider unavailable',
      'attempts' => 2,
      'created' => 500,
      'updated' => 500,
    ])->execute();

    $district = [
      'dungeon_id' => 'district-a',
      'publication_status' => 'published',
      'dungeon_data' => json_encode([
        'kind' => 'district',
        'metadata' => [
          'h3_origin' => ['latitude' => $latitude, 'longitude' => $longitude],
          'world_id' => 'Forseti',
          'level_id' => 0,
        ],
      ], JSON_THROW_ON_ERROR),
    ];

    $payload = $this->controller($database)->buildDensity([], [$district]);

    $this->assertSame(['pending' => 0, 'running' => 0, 'ready' => 0, 'failed' => 1, 'blocked' => 0], $payload['district_readiness']['counts']);
    $this->assertCount(1, $payload['district_readiness']['entries']);
    $entry = $payload['district_readiness']['entries'][0];
    $this->assertSame($cell, $entry['h3_r10']);
    $this->assertSame('failed', $entry['status']);
    $this->assertTrue($entry['retryable']);
    $this->assertSame('provider unavailable', $entry['last_error']);

    $this->assertSame($cell, $payload['district_index']['district-a']['h3_r10']);
    $this->assertSame('failed', $payload['district_index']['district-a']['readiness']['status']);
    $this->assertSame('failed', $payload['district_markers'][0]['readiness']['status']);
    $this->assertSame($cell, $payload['district_markers'][0]['h3_r10']);

    $without_database = $this->controller()->buildDensity([], []);
    $this->assertSame(['pending' => 0, 'running' => 0, 'ready' => 0, 'failed' => 0, 'blocked' => 0], $without_database['district_readiness']['counts']);
    $this->assertSame([], $without_database['district_readiness']['entries']);
  }

  public function testInspectReadModelAndRetryOnlyFailedDistrictJob(): void {
    $database = $this->database();
    $lock = new NullLockBackend();
    $district_jobs = new DistrictJobLedger($database, $lock);
    $elevation_jobs = new ElevationJobLedger($database, $lock);
    $recovery = new DistrictJobRecoveryQueryService($district_jobs, $elevation_jobs, $database);
    $receipts = new DistrictGenerationReceiptRepository($database, $lock);
    $queue_backend = $this->createMock(QueueInterface::class);
    $queue_backend->expects($this->exactly(2))->method('createItem')->willReturn(1);
    $queue_factory = $this->createMock(QueueFactory::class);
    $queue_factory->method('get')->with(ForestCaveDistrictQueue::QUEUE_ID)->willReturn($queue_backend);
    $forest_queue = new ForestCaveDistrictQueue(
      $database,
      $queue_factory,
      $lock,
      $this->createMock(ForestCaveDistrictProvisionerInterface::class),
    );
    $controller = new class(
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(CsrfTokenGenerator::class),
      $database,
      NULL,
      $recovery,
      $district_jobs,
      $elevation_jobs,
      $receipts,
      $forest_queue,
    ) extends WorldController {
      public function inspect(array $identity): array {
        return $this->inspectDistrictJobIdentity($identity);
      }

      public function retry(array $identity, ?string $scope = NULL): array {
        return $this->retryFailedDistrictJobIdentity($identity, $scope);
      }
    };

    $cell = H3SpatialHelper::latLngToH3Index(30.2672, -97.7431, 10);
    $this->assertTrue($forest_queue->enqueueInitial(
      7,
      'Forseti',
      $cell,
      'seed',
      1,
      ForestCaveDistrictQueue::POPULATION_RULE,
    ));
    $request = json_decode(
      (string) $database->select('dungeoncrawler_content_district_jobs', 'j')
        ->fields('j', ['request_json'])
        ->condition('campaign_id', 7)
        ->condition('h3_r10', $cell)
        ->execute()
        ->fetchField(),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $district_jobs->markRunning($request);
    $district_jobs->markFailed($request, 'provider unavailable');

    $identity = [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => $cell,
    ];
    $inspected = $controller->inspect($identity);
    $this->assertSame('failed', $inspected['readiness']['status']);
    $this->assertSame('failed', $inspected['readiness']['district_job']['status']);
    $this->assertTrue($inspected['readiness']['district_job']['retryable']);
    $this->assertSame('provider unavailable', $inspected['readiness']['district_job']['last_error']);
    $this->assertNull($inspected['receipt']);

    $retried = $controller->retry($identity, 'failed');
    $this->assertSame(['district'], $retried['retried']);
    $this->assertSame('pending', $retried['readiness']['district_job']['status']);
    $this->assertFalse($retried['readiness']['district_job']['retryable']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('district_job_retry_requires_failed_status');
    $controller->retry($identity, 'failed');
  }

  private function controller(?CoreConnection $database = NULL): WorldController {
    return new class(
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(CsrfTokenGenerator::class),
      $database,
    ) extends WorldController {
      public function buildDensity(array $storylines, array $districts): array {
        return $this->buildStorylineDensityPayload($storylines, $districts);
      }

      public function buildReadiness(array $rows): array {
        return $this->buildDistrictReadinessPayload($rows);
      }
    };
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $database->query('CREATE TABLE {dungeoncrawler_content_district_generation_receipts} (receipt_key TEXT PRIMARY KEY, campaign_id TEXT, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_id TEXT NOT NULL, profile_id TEXT NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, receipt_hash TEXT NOT NULL, receipt_json TEXT NOT NULL, readiness_status TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    return $database;
  }

  private function row(int $campaign_id, string $cell, string $status, string $readiness_status, array $overrides = []): array {
    return array_replace([
      'campaign_id' => $campaign_id,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => $cell,
      'status' => $status,
      'readiness_status' => $readiness_status,
      'receipt_ref' => NULL,
      'last_error' => NULL,
      'attempts' => 0,
      'updated' => 100,
    ], $overrides);
  }

}
