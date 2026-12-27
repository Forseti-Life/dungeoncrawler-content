<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\EditorGm;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmSurface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmIntentParser;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\InspectDistrictGenerationTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\PreviewDistrictGenerationTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\RetryDistrictGenerationTool;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobRecoveryQueryService;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the Dungeon Editor GM generation tools against isolated job ledgers.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationGmToolsTest extends UnitTestCase {

  private const H3_R10 = '8a2a134d4477fff';

  private Connection $database;
  private DistrictGenerationCoordinator $coordinator;
  private DistrictJobLedger $districtJobs;
  private DistrictJobRecoveryQueryService $recovery;
  private DungeonEditorGmToolContext $context;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_r14_lookup} (h3_index_r14 TEXT PRIMARY KEY, elevation_meters REAL, dataset TEXT, resolution_meters REAL, vertical_datum TEXT, fetched_at INTEGER)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_elevation_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, district_h3 TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, result_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $elevationJobs = new ElevationJobLedger($this->database, $lock);
    $this->districtJobs = new DistrictJobLedger($this->database, $lock);
    $this->recovery = new DistrictJobRecoveryQueryService($this->districtJobs, $elevationJobs, $this->database);
    $resolver = new class extends GeographicRegionResolver {
      public function __construct() {
        parent::__construct(NULL);
      }

      public function resolveH8Regions(): array {
        return [];
      }
    };
    $this->coordinator = new DistrictGenerationCoordinator(
      $resolver,
      new ElevationCacheRepository($this->database),
      $elevationJobs,
    );
    $this->context = new DungeonEditorGmToolContext(
      'draft-id',
      'editing',
      $this->createMock(DungeonEditorService::class),
      $this->createMock(CanonicalDefinitionService::class),
    );
  }

  public function testSurfaceRegistersToolsAndPreviewAndInspectReturnPlainLanguage(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $parser = new EditorGmIntentParser(NULL, $logger_factory);
    $surface = new DungeonEditorGmSurface(
      $this->createMock(DungeonEditorService::class),
      $this->createMock(CanonicalDefinitionService::class),
      $parser,
      new Php(),
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      $this->coordinator,
      $this->recovery,
    );
    foreach (['inspect_district_generation', 'preview_district_generation', 'retry_district_generation'] as $name) {
      $this->assertTrue($surface->registry()->has($name));
    }

    $preview = (new PreviewDistrictGenerationTool($this->coordinator))->execute([
      'campaign_id' => 7,
      'profile_id' => 'city',
      'h3_r10' => self::H3_R10,
    ], $this->context);
    $this->assertSame(['message'], array_keys($preview));
    $this->assertStringContainsString('Preview only', $preview['message']);
    $this->assertStringContainsString('does not queue a job', $preview['message']);
    $this->assertStringNotContainsString('"receipt"', $preview['message']);
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dungeoncrawler_content_district_jobs}')->fetchField());
    $this->assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM {dungeoncrawler_content_elevation_jobs}')->fetchField());

    $inspection = (new InspectDistrictGenerationTool($this->recovery))->execute([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => self::H3_R10,
    ], $this->context);
    $this->assertSame(['message'], array_keys($inspection));
    $this->assertStringContainsString('District generation is still in progress', $inspection['message']);
    $this->assertStringContainsString('has not been queued', $inspection['message']);
  }

  public function testRetryUsesFailedJobsSavedRequestAndLeavesContentUnpublished(): void {
    $request = [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => self::H3_R10,
      'profile_id' => 'city',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE,
      'seed' => 1234,
    ];
    $this->districtJobs->createOrResume($request);
    $this->districtJobs->markRunning($request);
    $this->districtJobs->markFailed($request, 'A transient generation error.');

    $result = (new RetryDistrictGenerationTool($this->recovery))->execute([
      'scope' => DistrictJobRecoveryQueryService::SCOPE_DISTRICT,
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => self::H3_R10,
    ], $this->context);
    $this->assertSame(['message'], array_keys($result));
    $this->assertStringContainsString('queued for retry', $result['message']);
    $this->assertStringContainsString('did not create or publish', $result['message']);

    $readiness = $this->recovery->readiness(7, 'Forseti', 0, self::H3_R10);
    $this->assertSame(DistrictJobLedger::STATUS_PENDING, $readiness['district_job']['status']);
    $this->assertFalse($readiness['ready']);

    $not_failed = (new RetryDistrictGenerationTool($this->recovery))->execute([
      'scope' => DistrictJobRecoveryQueryService::SCOPE_DISTRICT,
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r10' => self::H3_R10,
    ], $this->context);
    $this->assertStringContainsString('is not failed', $not_failed['message']);
    $this->assertSame(DistrictJobLedger::STATUS_PENDING, $this->recovery->readiness(7, 'Forseti', 0, self::H3_R10)['district_job']['status']);
  }

}
