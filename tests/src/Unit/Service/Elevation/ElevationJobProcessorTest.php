<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Elevation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobProcessor;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationProviderInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
final class ElevationJobProcessorTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';

  private Connection $database;
  private ElevationCacheRepository $cache;
  private ElevationJobLedger $ledger;
  private ElevationProviderInterface $provider;
  private ElevationJobProcessor $processor;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');

    $this->cache = new ElevationCacheRepository($this->database);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new ElevationJobLedger($this->database, $lock);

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
    $this->processor = new ElevationJobProcessor($this->ledger, $this->cache, $this->provider);
  }

  public function testProcessOnceClaimsResolvesInBatchesAndSkipsRepeat(): void {
    $request = $this->request();
    $this->assertTrue($this->ledger->enqueue($request));
    $this->assertSame(ElevationJobLedger::STATUS_PENDING, $this->ledger->status(7, 'Forseti', 0, self::R10)['status']);

    $result = $this->processor->processOnce($request);
    $this->assertTrue($result['processed']);
    $this->assertSame(ElevationJobLedger::STATUS_READY, $result['status']);
    $this->assertSame('district-elevation:' . self::R10, $result['result_ref']);
    $this->assertSame(2401, $result['cells']);
    $this->assertSame(25, $this->provider->calls);
    $this->assertSame(2401, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));

    $job = $this->ledger->status(7, 'Forseti', 0, self::R10);
    $this->assertSame(ElevationJobLedger::STATUS_READY, $job['status']);
    $this->assertSame(1, (int) $job['attempts']);
    $this->assertSame('district-elevation:' . self::R10, $job['result_ref']);
    $this->assertNull($job['last_error']);

    $repeat = $this->processor->processOnce($request);
    $this->assertFalse($repeat['processed']);
    $this->assertSame(ElevationJobLedger::STATUS_READY, $repeat['status']);
    $this->assertSame(25, $this->provider->calls);
    $this->assertSame(2401, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));
    $this->assertSame(1, (int) $this->ledger->status(7, 'Forseti', 0, self::R10)['attempts']);
  }

  public function testProviderFailureMarksJobFailedBoundedAndSkipsRepeat(): void {
    $request = $this->request();
    $this->assertTrue($this->ledger->enqueue($request));
    $this->provider->failure = new \RuntimeException(str_repeat('provider outage ', 100));

    try {
      $this->processor->processOnce($request);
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

    $repeat = $this->processor->processOnce($request);
    $this->assertFalse($repeat['processed']);
    $this->assertSame(ElevationJobLedger::STATUS_FAILED, $repeat['status']);
    $this->assertSame(1, $this->provider->calls);
    $this->assertSame(1, (int) $this->ledger->status(7, 'Forseti', 0, self::R10)['attempts']);
  }

  public function testMissingJobIsSkippedWithoutProviderCalls(): void {
    $result = $this->processor->processOnce($this->request());
    $this->assertFalse($result['processed']);
    $this->assertNull($result['status']);
    $this->assertSame(0, $this->provider->calls);
  }

  private function request(): array {
    return [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => self::R10,
    ];
  }

  private function countRows(string $table): int {
    return (int) $this->database->select($table)->countQuery()->execute()->fetchField();
  }

}
