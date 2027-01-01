<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CanonicalProjectionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests FLOW 2 scope streaming status and target-H3 district resolution.
 *
 * @group dungeoncrawler_content
 */
final class NativeH3ScopeStreamingApiTest extends UnitTestCase {

  private const CAMPAIGN = 7;
  private const WORLD = 'floran';
  private const LEVEL = 2;
  private const CONTEXT = 'context-a';

  private SqliteConnection $database;

  protected function setUp(): void {
    parent::setUp();
    $this->database = $this->databaseFixture();
  }

  public function testTargetWithoutCanonicalPackageIsMissing(): void {
    $target = $this->targetCell(0);
    $result = $this->scope()->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_MISSING, $result['status']);
    self::assertSame($target, $result['h3']);
    self::assertSame(H3SpatialHelper::h3CellParent($target, 10), $result['h3_r10']);
    self::assertSame(H3SpatialHelper::h3CellCenterIndex($target, 11), $result['h3_chunk_res11']);
    self::assertSame(self::WORLD, $result['world_id']);
    self::assertSame(self::LEVEL, $result['level_id']);
    self::assertTrue($result['generation_required']);
    self::assertFalse($result['generation_available']);
    self::assertSame('generated', $result['source_mode']);
    self::assertNull($result['provisional_cost']['amount']);
    self::assertArrayNotHasKey('retryCursor', $result);
    self::assertIsString($result['message']);
  }

  public function testMissingSurfaceRequiresApprovalWithoutEnqueue(): void {
    $target = $this->targetCell(0);
    $result = $this->scope(with_ledger: TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, 0, $target);
    self::assertSame('missing', $result['status']);
    self::assertTrue($result['generation_required']);
    self::assertTrue($result['generation_available']);
    self::assertSame('generated', $result['source_mode']);
    self::assertSame('forest_level0', $result['generation_path']);
    self::assertNull($result['provisional_cost']['amount']);
    self::assertSame(0, (int) $this->database->select('dungeoncrawler_content_district_jobs')->countQuery()->execute()->fetchField());
  }

  public function testApprovedQueueBecomesLoadingInExistingDiagnostics(): void {
    $target = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($target, 10);
    $queue = $this->createMock(\Drupal\Core\Queue\QueueInterface::class);
    $queue->expects(self::once())->method('createItem')->willReturn(1);
    $queues = $this->createMock(QueueFactory::class);
    $queues->method('get')->willReturn($queue);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $generator = new \Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue(
      $this->database, $queues, $lock,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface::class),
    );
    $generator->enqueueInitial(self::CAMPAIGN, self::WORLD, $r10, 'pickup-rocks:floran', 1,
      \Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue::POPULATION_RULE);
    $result = $this->scope(with_ledger: TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, 0, $r10);
    self::assertSame('loading', $result['status']);
    self::assertFalse($result['generation_required']);
    self::assertSame('generated', $result['source_mode']);
    self::assertSame('generating_canonical', $result['canonical_package_action']);
    self::assertSame($r10, $result['retryCursor']['districtId']);
  }

  public function testCanonicalPackageWithoutCampaignMapIsLoadingWithRetryCursor(): void {
    $target = $this->targetCell(0);
    $this->insertPackage('source-a', 'version-a', $target);
    $result = $this->scope()->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_LOADING, $result['status']);
    self::assertSame('source-a', $result['source_id']);
    self::assertSame('version-a', $result['source_version_id']);
    self::assertSame(2, $result['retryAfter']);
    self::assertTrue($result['retryable']);
    self::assertSame([
      'h3' => $target,
      'h3ChunkRes11' => H3SpatialHelper::h3CellCenterIndex($target, 11),
      'districtId' => H3SpatialHelper::h3CellParent($target, 10),
      'jobKey' => NULL,
      'sourceId' => 'source-a',
      'sourceVersionId' => 'version-a',
      'retryAfter' => 2,
    ], $result['retryCursor']);
  }

  public function testPendingAndRunningLedgerJobsAreLoading(): void {
    $target = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($target, 10);
    $this->insertPackage('source-a', 'version-a', $target);
    foreach ([DistrictJobLedger::STATUS_PENDING, DistrictJobLedger::STATUS_RUNNING] as $status) {
      $this->deleteJobs();
      $this->insertJob($r10, $status, DistrictJobLedger::READINESS_PENDING);
      $result = $this->scope(with_ledger: TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
      self::assertSame(NativeH3ScopeService::STREAM_STATUS_LOADING, $result['status'], $status);
      self::assertSame(hash('sha256', json_encode([self::CAMPAIGN, self::WORLD, self::LEVEL, $r10], JSON_THROW_ON_ERROR)), $result['job_key']);
      self::assertSame($result['job_key'], $result['retryCursor']['jobKey']);
      self::assertSame(2, $result['retryCursor']['retryAfter']);
    }
  }

  public function testFailedAndBlockedLedgerJobsSurfaceExplicitStatus(): void {
    $target = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($target, 10);
    $this->insertPackage('source-a', 'version-a', $target);

    $this->insertJob($r10, DistrictJobLedger::STATUS_FAILED, DistrictJobLedger::READINESS_FAILED, 'executor exploded');
    $failed = $this->scope(with_ledger: TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_FAILED, $failed['status']);
    self::assertTrue($failed['retryable']);
    self::assertSame('executor exploded', $failed['message']);

    $this->deleteJobs();
    $this->insertJob($r10, DistrictJobLedger::STATUS_PENDING, DistrictJobLedger::READINESS_BLOCKED, 'blocked reason');
    $blocked = $this->scope(with_ledger: TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_BLOCKED, $blocked['status']);
    self::assertFalse($blocked['retryable']);
    self::assertSame('blocked reason', $blocked['message']);
  }

  public function testReadyLedgerJobResolvesReadyThroughTheDistrictLoader(): void {
    $target = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($target, 10);
    $this->insertPackage('source-a', 'version-a', $target);
    $this->insertJob($r10, DistrictJobLedger::STATUS_READY, DistrictJobLedger::READINESS_READY);
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->expects(self::once())->method('loadCanonicalDistrict')->with(self::CAMPAIGN, self::WORLD, self::LEVEL, $r10)
      ->willReturn(['state' => 'loading', 'district_id' => $r10, 'version' => 'version-a', 'source_id' => 'source-a', 'job_key' => 'loader-job', 'retryAfter' => 2, 'message' => 'loading']);
    $result = $this->scope(with_ledger: TRUE, loader: $loader)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_READY, $result['status']);
    self::assertArrayNotHasKey('retryCursor', $result);
  }

  public function testTargetMaterializationUsesTheExistingDistrictLoader(): void {
    $target = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($target, 10);
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->expects(self::exactly(2))->method('loadCanonicalDistrict')->with(self::CAMPAIGN, self::WORLD, self::LEVEL, $r10)
      ->willReturn(['state' => 'ready', 'district_id' => $r10, 'version' => 'version-a', 'source_id' => 'source-a', 'job_key' => 'loader-job', 'retryAfter' => NULL, 'message' => 'ready']);
    $scope = $this->scope(loader: $loader);
    $scope->materializeTargetDistrict(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    $scope->materializeTargetDistrict(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
  }

  public function testScopeRefreshReportsPerR10AndPerChunkStreamingStatus(): void {
    $ready = $this->targetCell(0);
    $loading = $this->targetCell(10);
    $this->insertPackage('source-ready', 'version-ready', $ready);
    $this->insertPackage('source-loading', 'version-loading', $loading);
    $copies = $this->copyService();
    $runtime_ready = $copies->runtimeDistrictId($this->packagePayload('source-ready', 'version-ready', $ready), self::CAMPAIGN);
    $this->database->insert('dc_campaign_maps')->fields([
      'campaign_id' => self::CAMPAIGN,
      'source_dungeon_id' => $runtime_ready,
      'dungeon_id' => $runtime_ready,
      'dungeon_data' => '{}',
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'map_context_id' => self::CONTEXT,
    ])->execute();

    $chunk_ready = H3SpatialHelper::h3CellCenterIndex($ready, 11);
    $chunk_loading = H3SpatialHelper::h3CellCenterIndex($loading, 11);
    self::assertNotSame(H3SpatialHelper::h3CellParent($ready, 10), H3SpatialHelper::h3CellParent($loading, 10));

    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->method('load')->willReturn([
      $chunk_ready => [
        'state' => NativeH3ScopeService::STREAM_STATUS_READY,
        'district_id' => H3SpatialHelper::h3CellParent($ready, 10),
        'version' => 'version-ready',
        'source_id' => 'source-ready',
        'job_key' => 'ready-job',
        'retryAfter' => NULL,
        'message' => 'District ready.',
      ],
      $chunk_loading => [
        'state' => NativeH3ScopeService::STREAM_STATUS_LOADING,
        'district_id' => H3SpatialHelper::h3CellParent($loading, 10),
        'version' => 'version-loading',
        'source_id' => 'source-loading',
        'job_key' => 'loading-job',
        'retryAfter' => 2,
        'message' => 'District loading.',
      ],
    ]);
    $result = (new \ReflectionMethod(NativeH3ScopeService::class, 'refreshScopeStreamingStatus'))
      ->invoke($this->scope(FALSE, $loader), self::CAMPAIGN, self::WORLD, self::LEVEL, self::CONTEXT, [$chunk_ready, $chunk_loading]);

    $r10_ready = H3SpatialHelper::h3CellParent($ready, 10);
    $r10_loading = H3SpatialHelper::h3CellParent($loading, 10);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_READY, $result['districts'][$r10_ready]['status']);
    self::assertSame('source-ready', $result['districts'][$r10_ready]['source_id']);
    self::assertSame('version-ready', $result['districts'][$r10_ready]['source_version_id']);
    self::assertSame(NativeH3ScopeService::STREAM_STATUS_LOADING, $result['districts'][$r10_loading]['status']);
    self::assertSame(2, $result['districts'][$r10_loading]['retryAfter']);
    self::assertSame([$result['districts'][$r10_ready]], $result['chunks'][$chunk_ready]['districts']);
    self::assertSame($chunk_ready, $result['chunks'][$chunk_ready]['chunk']);
    self::assertSame([$result['districts'][$r10_loading]], $result['chunks'][$chunk_loading]['districts']);
    self::assertSame($r10_loading, $result['districts'][$r10_loading]['district_id']);
  }

  public function testHexMapControllerProjectsStreamingAndChunkStatus(): void {
    $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Controller/HexMapController.php');
    self::assertStringContainsString("'streaming_status' => TRUE", $source);
    self::assertStringContainsString("'chunk_status' => TRUE", $source);
    self::assertMatchesRegularExpression("/'streaming_status' => is_array\\(\\\$h3_scope\\['streaming_status'\\] \\?\\? NULL\\)/", $source);
    self::assertMatchesRegularExpression("/'chunk_status' => is_array\\(\\\$h3_scope\\['chunk_status'\\] \\?\\? NULL\\)/", $source);
    self::assertStringContainsString("'scope_mode' => (\$h3_scope['full_district'] ?? FALSE) ? 'district_ring' : 'chunk'", $source);
    self::assertStringContainsString("TRUE,\n      FALSE,\n      FALSE,\n    );", $source);
    self::assertStringContainsString('H3 scope @delivery origin=@origin mode=@mode', $source);
    self::assertStringContainsString("'@h14' => $h14_count", $source);
  }

  public function testResolvedMovementScopeIncludesAnOutOfNeighborhoodTargetChunk(): void {
    $source = $this->targetCell(0);
    $target = $this->targetCell(10);
    $this->database->insert('dc_campaign_maps')->fields([
      'campaign_id' => self::CAMPAIGN,
      'dungeon_id' => 'runtime-source',
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'map_context_id' => self::CONTEXT,
    ])->execute();
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn([]);
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->expects(self::never())->method('load');
    $scope = new NativeH3ScopeService(
      $this->database,
      $this->createMock(CampaignAuthorizationService::class),
      $runtime,
      $this->createMock(EncounterStateService::class),
      $this->createMock(CanonicalProjectionService::class, [], [], '', FALSE),
      new NativeRoomPositionResolver($this->database),
      $loader,
    );
    $result = $scope->forResolvedActor(self::CAMPAIGN, [
      'id' => 1,
      'instance_id' => 'actor-a',
      'h3_index' => $source,
      'dungeon_id' => 'runtime-source',
      'room_id' => 'room-a',
      'q' => 0,
      'r' => 0,
      'level_q' => 0,
      'level_r' => 0,
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
    ], additional_h3_cells: [$target], refresh_streaming: FALSE);

    self::assertNotContains(H3SpatialHelper::h3CellCenterIndex($target, 11), H3SpatialHelper::r11ChunkAndNeighbors(H3SpatialHelper::h3CellCenterIndex($source, 11)));
    self::assertContains(H3SpatialHelper::h3CellCenterIndex($target, 11), $result['chunks']);
  }

  public function testMovementPlannerAddsTheDestinationToItsFreshScope(): void {
    $movement = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/NativeHexMovementService.php');
    $scope = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Service/NativeH3ScopeService.php');
    self::assertStringContainsString('additional_h3_cells: [$target_h3]', $movement);
    self::assertStringContainsString('r11ChunkAndNeighbors(H3SpatialHelper::h3CellCenterIndex($additional_cell, 11))', $scope);
  }

  public function testDistrictMoveRetryResponsesExposeRetryAfterHeader(): void {
    $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Controller/CampaignEntityController.php');
    self::assertStringContainsString("['Retry-After' => (string) \$planner_retry_after]", $source);
    self::assertStringContainsString("['Retry-After' => (string) \$transition_retry_after]", $source);
  }

  public function testServicesWireOptionalStreamingDependencies(): void {
    $yaml = (string) file_get_contents(dirname(__DIR__, 4) . '/dungeoncrawler_content.services.yml');
    self::assertMatchesRegularExpression(
      "/dungeoncrawler_content\\.native_h3_scope:\\s+class: Drupal\\\\dungeoncrawler_content\\\\Service\\\\NativeH3ScopeService\\s+arguments:(?:\\s+- '@[^']+')+\\s+- '@\\?dungeoncrawler_content\\.district_jobs'\\s+- '@\\?dungeoncrawler_content\\.published_district_copy'/",
      $yaml,
    );
  }

  public function testScopeRefreshReportsAllFiveStatesAndSeedsOmittedChunks(): void {
    $cells = [
      NativeH3ScopeService::STREAM_STATUS_READY => $this->targetCell(0),
      NativeH3ScopeService::STREAM_STATUS_LOADING => $this->targetCell(10),
      NativeH3ScopeService::STREAM_STATUS_BLOCKED => $this->targetCell(11),
      NativeH3ScopeService::STREAM_STATUS_FAILED => $this->targetCell(12),
      NativeH3ScopeService::STREAM_STATUS_MISSING => $this->targetCell(13),
    ];
    $entries = [];
    foreach ($cells as $state => $cell) {
      $chunk = H3SpatialHelper::h3CellCenterIndex($cell, 11);
      $entries[$chunk] = [
        'state' => $state,
        'district_id' => H3SpatialHelper::h3CellParent($cell, 10),
        'version' => 'version-' . $state,
        'source_id' => 'source-' . $state,
        'job_key' => $state . '-job',
        'retryAfter' => in_array($state, ['loading', 'blocked'], TRUE) ? 5 : NULL,
        'message' => 'District ' . $state . '.',
      ];
    }
    $omitted_chunk = $this->targetCell(15);
    $omitted_chunk = H3SpatialHelper::h3CellCenterIndex($omitted_chunk, 11);
    self::assertArrayNotHasKey($omitted_chunk, $entries);
    $requested = array_values(array_keys($entries));
    $requested[] = $omitted_chunk;

    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->method('load')->willReturn($entries);
    $result = (new \ReflectionMethod(NativeH3ScopeService::class, 'refreshScopeStreamingStatus'))
      ->invoke($this->scope(FALSE, $loader), self::CAMPAIGN, self::WORLD, self::LEVEL, self::CONTEXT, $requested);

    foreach ($cells as $state => $cell) {
      $r10 = H3SpatialHelper::h3CellParent($cell, 10);
      $chunk = H3SpatialHelper::h3CellCenterIndex($cell, 11);
      $envelope = $result['districts'][$r10];
      self::assertSame($state, $envelope['status'], $state);
      self::assertSame($state . '-job', $envelope['job_key'], $state);
      self::assertSame('source-' . $state, $envelope['source_id'], $state);
      self::assertSame('version-' . $state, $envelope['source_version_id'], $state);
      self::assertSame('District ' . $state . '.', $envelope['message'], $state);
      self::assertSame(in_array($state, ['loading', 'failed'], TRUE), $envelope['retryable'], $state);
      if ($state === 'loading') {
        self::assertSame(5, $envelope['retryAfter']);
        self::assertSame([
          'h3_r10' => $r10,
          'district_id' => $r10,
          'source_id' => 'source-loading',
          'source_version_id' => 'version-loading',
          'job_key' => 'loading-job',
          'retryAfter' => 5,
          'retryable' => TRUE,
          'message' => 'District loading.',
          'status' => 'loading',
          'canonical_action' => 'load_existing_canonical',
          'stage' => NULL,
          'stages' => [
            ['stage' => 'discover', 'state' => 'completed'],
            ['stage' => 'queued', 'state' => 'current'],
            ['stage' => 'copying', 'state' => 'pending'],
            ['stage' => 'indexed', 'state' => 'pending'],
            ['stage' => 'connectorizing', 'state' => 'pending'],
            ['stage' => 'ready', 'state' => 'pending'],
          ],
          'canonical_package_action' => 'loading_existing_canonical',
          'scope_role' => 'ring',
          'blocking' => FALSE,
        ], $envelope);
      }
      else {
        self::assertNull($envelope['retryAfter'], $state);
      }
      self::assertSame(['chunk' => $chunk, 'districts' => [$envelope]], $result['chunks'][$chunk], $state);
    }
    self::assertSame(['chunk' => $omitted_chunk, 'districts' => []], $result['chunks'][$omitted_chunk]);
  }

  public function testScopeRefreshLedgerStateOverridesLoaderStateAndJobKey(): void {
    $blocked = $this->targetCell(0);
    $failed = $this->targetCell(10);
    $ready = $this->targetCell(11);
    $pending = $this->targetCell(12);
    $this->insertJob(H3SpatialHelper::h3CellParent($blocked, 10), DistrictJobLedger::STATUS_PENDING, DistrictJobLedger::READINESS_BLOCKED, 'ledger blocked');
    $this->insertJob(H3SpatialHelper::h3CellParent($failed, 10), DistrictJobLedger::STATUS_FAILED, DistrictJobLedger::READINESS_FAILED, 'ledger failed');
    $this->insertJob(H3SpatialHelper::h3CellParent($ready, 10), DistrictJobLedger::STATUS_READY, DistrictJobLedger::READINESS_READY);
    $this->insertJob(H3SpatialHelper::h3CellParent($pending, 10), DistrictJobLedger::STATUS_RUNNING, DistrictJobLedger::READINESS_PENDING);

    $entries = [];
    foreach ([$blocked, $failed, $ready, $pending] as $cell) {
      $entries[H3SpatialHelper::h3CellCenterIndex($cell, 11)] = [
        'state' => NativeH3ScopeService::STREAM_STATUS_LOADING,
        'district_id' => H3SpatialHelper::h3CellParent($cell, 10),
        'version' => 'loader-version',
        'source_id' => 'loader-source',
        'job_key' => 'loader-job',
        'retryAfter' => 5,
        'message' => 'loader message',
      ];
    }
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->method('load')->willReturn($entries);
    $result = (new \ReflectionMethod(NativeH3ScopeService::class, 'refreshScopeStreamingStatus'))
      ->invoke($this->scope(TRUE, $loader), self::CAMPAIGN, self::WORLD, self::LEVEL, self::CONTEXT, array_keys($entries));

    $ledger_key = static fn(string $cell): string => hash('sha256', json_encode([self::CAMPAIGN, self::WORLD, self::LEVEL, H3SpatialHelper::h3CellParent($cell, 10)], JSON_THROW_ON_ERROR));
    $by = static fn(string $cell): array => $result['districts'][H3SpatialHelper::h3CellParent($cell, 10)];

    $blocked_envelope = $by($blocked);
    self::assertSame('blocked', $blocked_envelope['status']);
    self::assertSame($ledger_key($blocked), $blocked_envelope['job_key']);
    self::assertSame('ledger blocked', $blocked_envelope['message']);
    self::assertFalse($blocked_envelope['retryable']);
    self::assertNull($blocked_envelope['retryAfter']);
    self::assertSame('loader-source', $blocked_envelope['source_id']);
    self::assertSame('loader-version', $blocked_envelope['source_version_id']);

    $failed_envelope = $by($failed);
    self::assertSame('failed', $failed_envelope['status']);
    self::assertSame($ledger_key($failed), $failed_envelope['job_key']);
    self::assertSame('ledger failed', $failed_envelope['message']);
    self::assertTrue($failed_envelope['retryable']);
    self::assertNull($failed_envelope['retryAfter']);

    $ready_envelope = $by($ready);
    self::assertSame('ready', $ready_envelope['status']);
    self::assertSame($ledger_key($ready), $ready_envelope['job_key']);
    self::assertFalse($ready_envelope['retryable']);
    self::assertNull($ready_envelope['retryAfter']);

    $pending_envelope = $by($pending);
    self::assertSame('loading', $pending_envelope['status']);
    self::assertSame($ledger_key($pending), $pending_envelope['job_key']);
    self::assertSame('loader message', $pending_envelope['message']);
    self::assertTrue($pending_envelope['retryable']);
    self::assertSame(2, $pending_envelope['retryAfter']);
  }

  public function testTargetOutsideRenderScopeClassifiesEveryStateByLedger(): void {
    $target = $this->targetCell(10);
    $r10 = H3SpatialHelper::h3CellParent($target, 10);
    self::assertNotSame(
      H3SpatialHelper::h3CellParent($this->targetCell(0), 10),
      $r10,
      'Target district is outside the rendered scope district.',
    );
    self::assertSame([], $this->database->select('dc_campaign_maps', 'm')->fields('m', ['id'])->execute()->fetchAll(), 'No campaign map is rendered for the out-of-scope target.');

    $missing = $this->scope(TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame('missing', $missing['status']);
    self::assertSame('No canonical district package exists for the destination.', $missing['message']);
    self::assertArrayNotHasKey('retryCursor', $missing);

    $this->insertPackage('source-a', 'version-a', $target);
    $loading = $this->scope(TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
    self::assertSame('loading', $loading['status']);
    self::assertSame($r10, $loading['retryCursor']['districtId']);
    self::assertSame(H3SpatialHelper::h3CellCenterIndex($target, 11), $loading['retryCursor']['h3ChunkRes11']);
    self::assertSame(2, $loading['retryCursor']['retryAfter']);

    $expectations = [
      [DistrictJobLedger::STATUS_RUNNING, DistrictJobLedger::READINESS_PENDING, 'loading', 'ledger running', TRUE, 2],
      [DistrictJobLedger::STATUS_PENDING, DistrictJobLedger::READINESS_BLOCKED, 'blocked', 'ledger blocked', FALSE, NULL],
      [DistrictJobLedger::STATUS_FAILED, DistrictJobLedger::READINESS_FAILED, 'failed', 'ledger failed', TRUE, NULL],
      [DistrictJobLedger::STATUS_READY, DistrictJobLedger::READINESS_READY, 'ready', NULL, FALSE, NULL],
    ];
    foreach ($expectations as [$job_status, $readiness, $expected, $message, $retryable, $retry_after]) {
      $this->deleteJobs();
      $this->insertJob($r10, $job_status, $readiness, $message);
      $result = $this->scope(TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $target);
      self::assertSame($expected, $result['status'], $job_status);
      self::assertSame($message, $result['message'], $job_status);
      self::assertSame($retryable, $result['retryable'], $job_status);
      self::assertSame($retry_after, $result['retryAfter'], $job_status);
      self::assertSame($target, $result['h3']);
      self::assertSame($r10, $result['h3_r10']);
      if ($expected === 'loading') {
        self::assertSame($result['job_key'], $result['retryCursor']['jobKey']);
        self::assertArrayHasKey('retryCursor', $result);
      }
      else {
        self::assertArrayNotHasKey('retryCursor', $result);
      }
    }
    self::assertSame('ready', $result['status'], 'The ready out-of-scope target is resolved through the ledger-backed loader.');
  }


  public function testReachableVerticalDistrictsRequirePassableAdjacentStairs(): void {
    $r10 = H3SpatialHelper::h3CellParent($this->targetCell(0), 10);
    $cell = $this->targetCell(0);
    $this->insertConnection('conn-up', 'dungeon-a', 'dungeon-up', self::LEVEL, self::LEVEL + 1, $cell, $cell, 'bidirectional', 'stairs', 'open', 1);
    $this->insertConnection('conn-down', 'dungeon-a', 'dungeon-down', self::LEVEL, self::LEVEL - 1, $cell, $cell, 'bidirectional', 'stairs', 'open', 1);
    $this->insertConnection('conn-destroyed', 'dungeon-a', 'dungeon-x', self::LEVEL, self::LEVEL + 1, $cell, $cell, 'bidirectional', 'stairs', 'destroyed', 1);
    $this->insertConnection('conn-blocked', 'dungeon-a', 'dungeon-y', self::LEVEL, self::LEVEL + 1, $cell, $cell, 'bidirectional', 'stairs', 'open', 0);
    $this->insertConnection('conn-jump', 'dungeon-a', 'dungeon-z', self::LEVEL, self::LEVEL + 2, $cell, $cell, 'bidirectional', 'stairs', 'open', 1);
    $this->insertConnection('conn-other-world', 'dungeon-a', 'dungeon-w', self::LEVEL + 5, self::LEVEL + 6, $cell, $cell, 'bidirectional', 'stairs', 'open', 1, 'elsewhere');

    $this->insertConnection('conn-other-level', 'dungeon-a', 'dungeon-q', self::LEVEL + 1, self::LEVEL + 2, $cell, $cell, 'bidirectional', 'stairs', 'open', 1);

    $reachable = $this->scope()->reachableVerticalDistricts($r10, self::WORLD, self::LEVEL);
    self::assertSame(['dungeon-up'], $reachable['up']);
    self::assertSame(['dungeon-down'], $reachable['down']);
    self::assertSame([$r10 => self::LEVEL + 1], $reachable['up_districts']);
    self::assertSame([$r10 => self::LEVEL - 1], $reachable['down_districts']);
    self::assertSame(['dungeon-a' => self::LEVEL], $reachable['origin_dungeon_ids']);

    $one_way = $this->scope()->reachableVerticalDistricts($r10, self::WORLD, self::LEVEL + 1);
    self::assertSame(['dungeon-q'], array_values(array_intersect($one_way['up'], ['dungeon-q'])));
    self::assertNotContains('dungeon-down', $one_way['down']);
    self::assertNotContains('dungeon-up', $one_way['down']);
    self::assertNotContains('dungeon-down', $one_way['up']);
    self::assertNotContains('dungeon-x', $one_way['up']);
    self::assertNotContains('dungeon-y', $one_way['up']);
    self::assertNotContains('dungeon-z', $one_way['up']);
    self::assertSame(self::LEVEL + 1, $one_way['origin_dungeon_ids']['dungeon-a']);

    $this->insertConnection('conn-one-way', 'dungeon-a', 'dungeon-oneway', self::LEVEL, self::LEVEL + 1, $cell, $cell, 'one_way', 'stairs', 'open', 1);
    $forward = $this->scope()->reachableVerticalDistricts($r10, self::WORLD, self::LEVEL);
    self::assertContains('dungeon-up', $forward['up']);
    self::assertContains('dungeon-oneway', $forward['up']);
    self::assertNotContains('dungeon-q', $forward['up']);
    $reverse = $this->scope()->reachableVerticalDistricts($r10, self::WORLD, self::LEVEL + 1);
    self::assertContains('dungeon-q', $reverse['up']);
    self::assertNotContains('dungeon-oneway', $reverse['down']);
    self::assertNotContains('dungeon-up', $reverse['down']);
  }

  public function testResolvedScopeLoadsFullNeighborhoodAndExcludesPlusTwo(): void {
    $source = $this->targetCell(0);
    $origin_r10 = H3SpatialHelper::h3CellParent($source, 10);
    $disk = H3SpatialHelper::h3GridDisk($origin_r10, 2);
    $neighbor_index = NULL;
    $plus_two_index = NULL;
    $neighbor = NULL;
    $plus_two = NULL;
    foreach ($disk as $cell) {
      $reduced = H3SpatialHelper::h3CellParent($cell, 10);
      if ($plus_two === NULL && !in_array($reduced, H3SpatialHelper::h3GridDisk($origin_r10, 1), TRUE)) {
        $plus_two = strtolower(H3SpatialHelper::h3CellCenterIndex($cell, 14));
      }
      if ($neighbor === NULL && $reduced !== $origin_r10 && in_array($reduced, H3SpatialHelper::h3GridDisk($origin_r10, 1), TRUE)) {
        $neighbor = strtolower(H3SpatialHelper::h3CellCenterIndex($cell, 14));
      }
    }
    self::assertNotNull($neighbor);
    self::assertNotNull($plus_two);
    self::assertNotSame($origin_r10, H3SpatialHelper::h3CellParent($neighbor, 10));
    self::assertNotSame($origin_r10, H3SpatialHelper::h3CellParent($plus_two, 10));

    $this->insertMap('dungeon-origin', 'source-origin', $origin_r10);
    $this->insertMap('dungeon-neighbor', 'source-neighbor', H3SpatialHelper::h3CellParent($neighbor, 10));
    $this->insertMap('dungeon-plus-two', 'source-plus-two', H3SpatialHelper::h3CellParent($plus_two, 10));
    $this->insertMap('dungeon-vertical', 'source-vertical', $origin_r10, self::LEVEL + 1);
    $this->insertMap('dungeon-unreachable', 'source-unreachable', $origin_r10, self::LEVEL - 1);
    $this->insertCanonical('source-origin', $origin_r10, self::LEVEL);
    $this->insertCanonical('source-neighbor', H3SpatialHelper::h3CellParent($neighbor, 10), self::LEVEL);
    $this->insertCanonical('source-plus-two', H3SpatialHelper::h3CellParent($plus_two, 10), self::LEVEL);
    $this->insertCanonical('source-vertical', $origin_r10, self::LEVEL + 1);
    $this->insertCanonical('source-unreachable', $origin_r10, self::LEVEL - 1);

    $this->insertConnection('conn-up', 'dungeon-origin', 'dungeon-vertical', self::LEVEL, self::LEVEL + 1, $source, $source, 'one_way', 'stairs', 'open', 1);

    $scope = $this->scope();
    $method = new \ReflectionMethod($scope, 'scopedDungeonIds');
    $method->setAccessible(TRUE);
    $map = $this->database->select('dc_campaign_maps', 'm')->fields('m')->condition('dungeon_id', 'dungeon-origin')->execute()->fetchAssoc();
    $scoped = $method->invoke($scope, self::CAMPAIGN, 'dungeon-origin', $map, [], $origin_r10);
    self::assertSame(['dungeon-origin', 'dungeon-neighbor'], $scoped['current']);
    self::assertNotContains('dungeon-plus-two', $scoped['current']);
    self::assertSame([self::LEVEL + 1 => ['dungeon-vertical']], $scoped['adjacent']);
    self::assertSame([self::LEVEL + 1 => ['dungeon-vertical' => $origin_r10]], $scoped['adjacent_districts']);

    $vertical_r10 = H3SpatialHelper::h3CellParent($this->targetCell(5), 10);
    self::assertNotSame($origin_r10, $vertical_r10);
    $this->insertMap('dungeon-vertical-near', 'source-vertical-near', $vertical_r10, self::LEVEL + 1);
    $this->insertCanonical('source-vertical-near', $vertical_r10, self::LEVEL + 1);
    $this->insertConnection('conn-near', 'dungeon-vertical-near', 'dungeon-origin', self::LEVEL + 1, self::LEVEL, $this->targetCell(5), $this->targetCell(5), 'bidirectional', 'stairs', 'open', 1);
    foreach (['room-origin', 'room-neighbor', 'room-plus-two', 'room-vertical', 'room-vertical-near', 'room-unreachable', 'room-dungeon-vertical'] as $ready_room) {
      $this->insertCampaignRoom($ready_room);
    }
    $this->insertCampaignRoom('room-dungeon-origin');
    $this->insertCampaignRoom('room-dungeon-neighbor');

    $result = $this->resolvedScope($source, 'dungeon-origin', full_district: TRUE);
    self::assertContains('dungeon-origin', $result['dungeon_ids']);
    self::assertContains('dungeon-neighbor', $result['dungeon_ids']);
    self::assertNotContains('dungeon-plus-two', $result['dungeon_ids']);
    self::assertSame([self::LEVEL + 1 => ['dungeon-vertical']], $result['adjacent_dungeon_ids']);
    self::assertSame([self::LEVEL + 1 => ['dungeon-vertical' => $origin_r10]], $result['adjacent_dungeon_districts']);
    $neighbor_r10 = H3SpatialHelper::h3CellParent($neighbor, 10);
    $plus_two_r10 = H3SpatialHelper::h3CellParent($plus_two, 10);
    $this->insertRoomCell('dungeon-origin', 'room-origin', $origin_r10);
    $this->insertRoomCell('dungeon-neighbor', 'room-neighbor', $neighbor);
    $this->insertRoomCell('dungeon-plus-two', 'room-plus-two', $plus_two);
    // full_district loads every geometry in the active same-level
    // neighborhood districts and excludes the +2 district.
    $full = $this->resolvedScope($source, 'dungeon-origin', full_district: TRUE);
    $full_cells = [];
    foreach ($full['cells_by_room'] as $room_cells) {
      foreach (array_keys($room_cells) as $cell) {
        $full_cells[] = strtolower($cell);
      }
    }
    self::assertContains($this->roomCell('room-origin'), $full_cells);
    self::assertContains($this->roomCell('room-neighbor'), $full_cells);
    self::assertNotContains($this->roomCell('room-plus-two'), $full_cells);
    self::assertArrayHasKey('room-neighbor', $full['room_dungeons']);
    self::assertArrayNotHasKey('room-plus-two', $full['room_dungeons']);
  }

  public function testTargetOutsideNeighborhoodIsNotApplicable(): void {
    $source = $this->targetCell(0);
    $origin_r10 = H3SpatialHelper::h3CellParent($source, 10);
    $plus_two = NULL;
    foreach (H3SpatialHelper::h3GridDisk($origin_r10, 3) as $cell) {
      if (!in_array($cell, H3SpatialHelper::h3GridDisk($origin_r10, 1), TRUE)) {
        $plus_two = strtolower(H3SpatialHelper::h3CellCenterIndex($cell, 14));
        break;
      }
    }
    self::assertNotNull($plus_two);
    $result = $this->scope(TRUE)->resolveTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, $plus_two, $source);
    self::assertSame('not_applicable', $result['status']);
    self::assertFalse($result['retryable']);
    self::assertNull($result['retryAfter']);
    self::assertSame('The destination is outside the active neighborhood.', $result['message']);
    self::assertArrayNotHasKey('retryCursor', $result);
    self::assertArrayNotHasKey('vertical', $result);
    self::assertSame(H3SpatialHelper::h3CellParent($plus_two, 10), $result['h3_r10']);
    self::assertSame($plus_two, $result['h3']);
    self::assertSame('not_applicable', $result['source_mode']);
    self::assertSame('not_applicable', $result['canonical_action']);
    self::assertSame([], $result['storyline_refs']);
    self::assertNull($result['district_name']);
    self::assertNull($result['canonical_source_kind']);
    self::assertSame(0, $result['realized_room_count']);
    self::assertSame(0, $result['realized_cell_count']);
    self::assertSame('pending', $result['stages'][0]['state']);
    $this->insertPackage('source-far', 'version-far', $plus_two);
    $fresh = $this->scope(TRUE)->resolveTargetH3District(self::CAMPAIGN, self::WORLD, self::LEVEL, $plus_two);
    self::assertContains($fresh['status'], ['loading', 'ready']);
    self::assertSame('load_existing_canonical', $fresh['canonical_action']);
    self::assertArrayNotHasKey('district_name', $fresh);

    $neighbor = $this->neighborCell($source);
    $this->insertPackage('source-a', 'version-a', $neighbor);
    $loading = $this->scope(TRUE)->resolveTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, $neighbor, $source);
    self::assertSame('loading', $loading['status']);
    self::assertTrue($loading['retryable']);
    self::assertSame(2, $loading['retryAfter']);
  }

  public function testVerticalTargetClassificationRespectsReachability(): void {
    $source = $this->targetCell(0);
    $target = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($source, 10);

    $unreachable = $this->scope(TRUE)->resolveVerticalTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, self::LEVEL + 1, $target, $source);
    self::assertSame('not_applicable', $unreachable['status']);
    self::assertTrue($unreachable['vertical']);
    self::assertTrue($unreachable['is_vertical']);
    self::assertFalse($unreachable['retryable']);
    self::assertNull($unreachable['retryAfter']);

    $this->insertPackage('source-up', 'version-up', $target);
    $this->database->update('dungeoncrawler_content_dungeons')
      ->fields(['level_id' => self::LEVEL + 1, 'dungeon_id' => 'source-up'])
      ->condition('dungeon_id', 'source-up')
      ->execute();
    $this->insertConnection('conn-up', 'dungeon-origin', 'dungeon-up', self::LEVEL, self::LEVEL + 1, $source, $target, 'bidirectional', 'stairs', 'open', 1);

    $loading = $this->scope(TRUE)->resolveVerticalTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, self::LEVEL + 1, $target, $source);
    self::assertSame('loading', $loading['status']);
    self::assertSame($r10, $loading['h3_r10']);
    self::assertSame(2, $loading['retryAfter']);

    $wrong_level = $this->scope(TRUE)->resolveVerticalTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, self::LEVEL + 2, $target, $source);
    self::assertSame('not_applicable', $wrong_level['status']);
    self::assertTrue($wrong_level['vertical']);

    $off_r10 = $this->targetCell(10);
    $off_neighborhood = $this->scope(TRUE)->resolveVerticalTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, self::LEVEL + 1, $off_r10, $source);
    self::assertSame('not_applicable', $off_neighborhood['status']);
    self::assertTrue($off_neighborhood['vertical']);
  }

  public function testVerticalReachabilityRequiresCanonicalTraversableTransition(): void {
    $source = $this->targetCell(0);
    $target = $this->targetCell(0);
    $this->insertPackage('source-up', 'version-up', $target);
    $this->database->update('dungeoncrawler_content_dungeons')
      ->fields(['level_id' => self::LEVEL + 1, 'dungeon_id' => 'source-up'])
      ->condition('dungeon_id', 'source-up')
      ->execute();
    $this->insertConnection('conn-up', 'dungeon-origin', 'dungeon-up', self::LEVEL, self::LEVEL + 1, $source, $target, 'bidirectional', 'stairs', 'open', 1);

    $not_applicable = $this->verticalStatus($source, $target, 'not_applicable');
    $eligible = $this->verticalStatus($source, $target, 'eligible');
    $blocked = $this->verticalStatus($source, $target, 'blocked');

    self::assertSame('not_applicable', $not_applicable['status']);
    self::assertTrue($not_applicable['vertical']);
    self::assertFalse($not_applicable['retryable']);
    self::assertSame('loading', $eligible['status']);
    self::assertSame('not_applicable', $blocked['status']);
    self::assertTrue($blocked['vertical']);
  }

  private function verticalStatus(string $source, string $target, string $status): array {
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->method('verticalNeighborhoodEligibility')->willReturn(['status' => $status, 'reasons' => [$status]]);
    $loader->method('loadCanonicalDistrict')->willReturnCallback(function (int $campaign_id, string $world_id, int $level_id, string $district_id): array {
      return ['state' => 'loading', 'district_id' => $district_id, 'version' => 'version-up', 'source_id' => 'source-up', 'job_key' => NULL, 'retryAfter' => 2, 'message' => 'loading'];
    });
    return $this->scope(TRUE, $loader)->resolveVerticalTargetH3DistrictForActor(self::CAMPAIGN, self::WORLD, self::LEVEL, self::LEVEL + 1, $target, $source);
  }

  private function resolvedScope(string $source, string $dungeon_id, bool $full_district): array {
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn([]);
    $scope = new NativeH3ScopeService(
      $this->database,
      $this->createMock(CampaignAuthorizationService::class),
      $runtime,
      $this->createMock(EncounterStateService::class),
      $this->createMock(CanonicalProjectionService::class, [], [], '', FALSE),
      new NativeRoomPositionResolver($this->database),
      $this->createMock(NativeH3DistrictLoader::class),
    );
    return $scope->forResolvedActor(self::CAMPAIGN, [
      'id' => 1,
      'instance_id' => 'actor-a',
      'h3_index' => $source,
      'dungeon_id' => $dungeon_id,
      'room_id' => 'room-a',
      'q' => 0,
      'r' => 0,
      'level_q' => 0,
      'level_r' => 0,
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
    ], full_district: $full_district);
  }

  private function insertMap(string $dungeon_id, string $source_dungeon_id, string $r10, int $level = self::LEVEL): void {
    $this->database->insert('dc_campaign_maps')->fields([
      'campaign_id' => self::CAMPAIGN,
      'dungeon_id' => $dungeon_id,
      'source_dungeon_id' => $source_dungeon_id,
      'world_id' => self::WORLD,
      'level_id' => $level,
      'map_context_id' => self::CONTEXT,
    ])->execute();
    $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => $dungeon_id,
      'room_id' => 'room-' . $dungeon_id,
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'h3_index' => $this->targetCell(0),
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($this->targetCell(0), 11),
      'source_q' => 0,
      'source_r' => 0,
    ])->execute();
  }

  private function insertCampaignRoom(string $room_id): void {
    $this->database->insert('dc_campaign_districts')->fields([
      'campaign_id' => self::CAMPAIGN,
      'room_id' => $room_id,
      'name' => $room_id,
      'description' => '',
      'environment_tags' => '[]',
      'layout_data' => '{}',
      'contents_data' => '{}',
      'source_room_id' => $room_id,
    ])->execute();
  }

  private function insertCanonical(string $source_dungeon_id, string $r10, int $level): void {
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => $source_dungeon_id,
      'published_version_id' => 'version-' . $source_dungeon_id,
      'publication_status' => 'published',
      'world_id' => self::WORLD,
      'level_id' => $level,
      'district_h3' => $r10,
      'h3_resolution' => 10,
    ])->execute();
  }

  private function insertConnection(
    string $connection_id,
    string $from_dungeon,
    string $to_dungeon,
    int $from_level,
    int $to_level,
    string $from_h3,
    string $to_h3,
    string $direction,
    string $kind,
    string $state,
    int $passable,
    string $world_id = self::WORLD,
  ): void {
    $this->database->insert('dc_campaign_connections')->fields([
      'campaign_id' => self::CAMPAIGN,
      'connection_id' => $connection_id,
      'dungeon_id' => $from_dungeon,
      'to_dungeon_id' => $to_dungeon,
      'world_id' => $world_id,
      'from_level_id' => $from_level,
      'to_level_id' => $to_level,
      'from_room_id' => 'room-from',
      'to_room_id' => 'room-to',
      'from_h3_index_res14' => $from_h3,
      'to_h3_index_res14' => $to_h3,
      'direction' => $direction,
      'kind' => $kind,
      'state' => $state,
      'is_passable' => $passable,
    ])->execute();
  }

  private function scope(bool $with_ledger = FALSE, ?NativeH3DistrictLoader $loader = NULL): NativeH3ScopeService {
    if ($loader === NULL) {
      $loader = $this->createMock(NativeH3DistrictLoader::class);
      $loader->method('loadCanonicalDistrict')->willReturnCallback(function (int $campaign_id, string $world_id, int $level_id, string $district_id): array {
        $rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
          ->fields('d', ['dungeon_id', 'published_version_id', 'publication_status'])
          ->condition('world_id', $world_id)
          ->condition('level_id', $level_id)
          ->condition('district_h3', $district_id)
          ->execute()->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows === []) {
          return ['state' => 'missing', 'district_id' => $district_id, 'version' => NULL, 'source_id' => NULL, 'job_key' => NULL, 'retryAfter' => NULL, 'message' => 'missing'];
        }
        if (count($rows) > 1 || ($rows[0]['publication_status'] ?? '') === 'migration_blocked') {
          return ['state' => 'blocked', 'district_id' => $district_id, 'version' => NULL, 'source_id' => NULL, 'job_key' => NULL, 'retryAfter' => 5, 'message' => 'blocked'];
        }
        return ['state' => 'loading', 'district_id' => $district_id, 'version' => $rows[0]['published_version_id'], 'source_id' => $rows[0]['dungeon_id'], 'job_key' => NULL, 'retryAfter' => 2, 'message' => 'loading'];
      });
    }
    return new NativeH3ScopeService(
      $this->database,
      $this->createMock(CampaignAuthorizationService::class),
      $this->createMock(CampaignRuntimeStateStore::class),
      $this->createMock(EncounterStateService::class),
      $this->createMock(CanonicalProjectionService::class, [], [], '', FALSE),
      new NativeRoomPositionResolver($this->database),
      $loader,
      $with_ledger ? new DistrictJobLedger($this->database, $this->createMock(LockBackendInterface::class)) : NULL,
      $this->copyService(),
    );
  }

  private function copyService(): PublishedDistrictCopyService {
    return new PublishedDistrictCopyService(
      $this->database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
  }

  private function neighborCell(string $source): string {
    $origin = H3SpatialHelper::h3CellParent($source, 10);
    foreach (H3SpatialHelper::h3GridDisk($origin, 1) as $cell) {
      if ($cell !== $origin) {
        return strtolower(H3SpatialHelper::h3CellCenterIndex($cell, 14));
      }
    }
    self::fail('Missing neighbor cell');
  }

  private function targetCell(int $offset): string {
    $base = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(29.65, -82.32, 10), 10);
    foreach (H3SpatialHelper::h3GridDisk($base, 3) as $index => $cell) {
      if ($index === $offset) {
        return strtolower(H3SpatialHelper::h3CellCenterIndex($cell, 14));
      }
    }
    self::fail('Missing grid disk cell ' . $offset);
  }

  private function packagePayload(string $source_id, string $version_id, string $cell): array {
    $cell = strtolower($cell);
    $r10 = H3SpatialHelper::h3CellParent($cell, 10);
    $children = array_values(H3SpatialHelper::districtTacticalCells($cell));
    sort($children);
    $hexes = [];
    $q = 0;
    foreach ($children as $child) {
      $hexes[] = ['h3_index_res14' => $child, 'q' => $q++, 'r' => 0];
    }
    return [
      'schema_version' => PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION,
      'source_dungeon_id' => $source_id,
      'source_version_id' => $version_id,
      'district_id' => $r10,
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'map_context_id' => self::CONTEXT,
      'name' => 'District ' . $source_id,
      'description' => 'Streaming test district ' . $source_id,
      'theme' => 'crypt',
      'entry_h3_index_res14' => $cell,
      'published' => [
        'aggregate' => ['metadata' => []],
      ],
      'room_row' => [
        'name' => 'District ' . $source_id,
        'description' => 'Streaming test district ' . $source_id,
        'environment_tags' => ['dungeon'],
        'contents_data' => ['items' => [], 'objects' => []],
        'layout_data' => [
          'hexes' => $hexes,
          'metadata' => [],
        ],
      ],
      'map_data' => [
        'name' => 'District ' . $source_id,
        'description' => 'Streaming test district ' . $source_id,
        'theme' => 'crypt',
        'hex_map' => [],
        'district' => [],
      ],
    ];
  }

  private function roomCell(string $room_id): string {
    return strtolower((string) $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index'])
      ->condition('room_id', $room_id)
      ->execute()->fetchField());
  }

  private function insertRoomCell(string $dungeon_id, string $room_id, string $cell): void {
    $h3_index = $cell;
    if (strlen($h3_index) === 15) {
      $h3_index = H3SpatialHelper::h3CellCenterIndex($cell, 14);
    }
    $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => $dungeon_id,
      'room_id' => $room_id,
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'h3_index' => strtolower($h3_index),
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($h3_index, 11),
      'source_q' => 0,
      'source_r' => 0,
    ])->execute();
  }

  private function insertPackage(string $source_id, string $version_id, string $cell): void {
    $this->database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => $source_id,
      'published_version_id' => $version_id,
      'publication_status' => 'published',
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'district_h3' => H3SpatialHelper::h3CellParent($cell, 10),
      'h3_resolution' => 10,
    ])->execute();
    $this->database->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => $version_id,
      'dungeon_id' => $source_id,
      'package_payload' => json_encode([
        'schema_version' => PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION,
      ], JSON_THROW_ON_ERROR),
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'district_h3' => H3SpatialHelper::h3CellParent($cell, 10),
      'h3_resolution' => 10,
      'published_at' => 1,
    ])->execute();
  }

  public function testResolvedScopeLoadsSevenR10DistrictsAndConnectedUpperDistrict(): void {
    $source = $this->targetCell(0);
    $origin_r10 = H3SpatialHelper::h3CellParent($source, 10);
    $disk = H3SpatialHelper::h3GridDisk($origin_r10, 1);
    self::assertCount(7, $disk);
    $ring = H3SpatialHelper::h3GridDisk($origin_r10, 2);
    $plus_two = [];
    foreach ($ring as $cell) {
      if (!in_array($cell, $disk, TRUE)) {
        $plus_two[] = $cell;
      }

    }
    self::assertCount(12, $plus_two);

    $expected_dungeons = [];
    $expected_rooms = [];
    $expected_cells = [];
    foreach ($disk as $index => $r10) {
      $dungeon_id = 'dungeon-' . $index;
      $room_id = 'room-d-' . $index;
      $expected_dungeons[] = $dungeon_id;
      $expected_cells[$dungeon_id] = strtolower(H3SpatialHelper::h3CellCenterIndex($r10, 14));
      // The origin district carries the full R14 district cells.
      if ($index === 0) {
        foreach (H3SpatialHelper::districtTacticalCells($expected_cells[$dungeon_id]) as $k => $child) {
          $this->insertRoomCell($dungeon_id, $room_id, (string) $child);
          $expected_rooms[$room_id] = $dungeon_id;
        }
      }
      else {
        $this->insertMap($dungeon_id, 'source-' . $index, $r10);
        $this->database->update('dungeoncrawler_content_h3_room_cells')
          ->fields([
            'room_id' => $room_id,
            'h3_index' => $expected_cells[$dungeon_id],
            'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($expected_cells[$dungeon_id], 11),
          ])
          ->condition('dungeon_id', $dungeon_id)
          ->execute();
        $expected_rooms[$room_id] = $dungeon_id;
      }
      $this->insertCanonical('source-' . $index, $r10, self::LEVEL);
      $this->insertCampaignRoom($room_id);
      if ($index === 0) {
        $this->insertMap($dungeon_id, 'source-' . $index, $r10);
        $this->database->update('dungeoncrawler_content_h3_room_cells')
          ->fields(['room_id' => $room_id])
          ->condition('dungeon_id', $dungeon_id)
          ->condition('h3_index', $expected_cells[$dungeon_id])
          ->execute();
      }
    }

    $plus_two_dungeon = 'dungeon-plus-two';
    $plus_two_r10 = $plus_two[0];
    $plus_two_cell = strtolower(H3SpatialHelper::h3CellCenterIndex($plus_two_r10, 14));
    $this->insertMap($plus_two_dungeon, 'source-plus-two', $plus_two_r10);
    $this->database->update('dungeoncrawler_content_h3_room_cells')
      ->fields([
        'room_id' => 'room-plus-two',
        'h3_index' => $plus_two_cell,
        'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($plus_two_cell, 11),
      ])
      ->condition('dungeon_id', $plus_two_dungeon)
      ->execute();
    $this->insertCanonical('source-plus-two', $plus_two_r10, self::LEVEL);
    $this->insertCampaignRoom('room-plus-two');

    $vertical_r10 = H3SpatialHelper::h3CellParent($source, 10);
    $this->insertMap('dungeon-vertical', 'source-vertical', $vertical_r10, self::LEVEL + 1);
    $this->insertCanonical('source-vertical', $vertical_r10, self::LEVEL + 1);
    $this->insertConnection('conn-up', 'dungeon-' . array_search($origin_r10, $disk, TRUE), 'dungeon-vertical', self::LEVEL, self::LEVEL + 1, $source, $source, 'bidirectional', 'stairs', 'open', 1, self::WORLD);
    $this->insertCampaignRoom('room-dungeon-vertical');

    $origin_dungeon = 'dungeon-' . array_search($origin_r10, $disk, TRUE);
    $result = $this->resolvedScope($source, $origin_dungeon, full_district: TRUE);

    self::assertEqualsCanonicalizing($expected_dungeons, $result['dungeon_ids']);
    self::assertCount(7, $result['dungeon_ids']);
    self::assertNotContains($plus_two_dungeon, $result['dungeon_ids']);
    self::assertEqualsCanonicalizing($disk, $result['district_r10s']);
    self::assertTrue($result['full_district']);
    self::assertSame($origin_r10, $result['district_r10']);
    self::assertSame([self::LEVEL + 1 => ['dungeon-vertical']], $result['adjacent_dungeon_ids']);
    self::assertSame([self::LEVEL + 1 => ['dungeon-vertical' => $vertical_r10]], $result['adjacent_dungeon_districts']);

    self::assertEqualsCanonicalizing(array_keys($expected_rooms), array_keys($result['room_dungeons']));
    self::assertArrayNotHasKey('room-plus-two', $result['room_dungeons']);
    foreach ($expected_rooms as $room_id => $dungeon_id) {
      self::assertSame($dungeon_id, $result['room_dungeons'][$room_id]);
      self::assertArrayHasKey($room_id, $result['cells_by_room']);
    }
    self::assertArrayNotHasKey('room-dungeon-vertical', $result['room_dungeons']);
    self::assertArrayNotHasKey('room-dungeon-vertical', $result['cells_by_room']);
    // Full R14 cells for the origin district are materialized.
    self::assertSame(
      count(H3SpatialHelper::districtTacticalCells($this->roomCell('room-d-' . array_search($origin_r10, $disk, TRUE)))),
      count($result['cells_by_room']['room-d-' . array_search($origin_r10, $disk, TRUE)]),
    );
    foreach ($disk as $index => $district_r10) {
      if ($district_r10 === $origin_r10) {
        continue;
      }
      self::assertArrayHasKey('room-d-' . $index, $result['cells_by_room']);
    }
    // Every scoped room belongs to a scoped district (no +2 rooms).
    $plus_two_cells = array_map('strtolower', array_keys($result['cells_by_room']['room-plus-two'] ?? []));
    self::assertSame([], $plus_two_cells);
  }

  public function testCanonicalScopeManifestIsReadOnlyAndComplete(): void {
    $actor_h3 = $this->targetCell(0);
    $origin = H3SpatialHelper::h3CellParent($actor_h3, 10);
    $ring = H3SpatialHelper::h3GridDisk($origin, 1);
    foreach ($ring as $index => $district) {
      $this->insertPackage('source-' . $index, 'version-' . $index, H3SpatialHelper::h3CellCenterIndex($district, 14));
    }
    $this->insertPackage('source-below', 'version-below', H3SpatialHelper::h3CellCenterIndex($ring[0], 14));
    $this->database->update('dungeoncrawler_content_dungeons')
      ->fields(['level_id' => self::LEVEL - 1])
      ->condition('dungeon_id', 'source-below')
      ->execute();

    $manifest = $this->scope()->canonicalScopeManifest(self::CAMPAIGN, [
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'h3_index' => $actor_h3,
    ]);

    self::assertSame('canonical-scope-manifest-v1', $manifest['manifest_schema_version']);
    self::assertCount(8, $manifest['districts']);
    self::assertCount(7, array_filter($manifest['districts'], static fn(array $row): bool => $row['active']));
    self::assertCount(1, array_filter($manifest['districts'], static fn(array $row): bool => !$row['active']));
    self::assertSame(16807, $manifest['active_r14_count']);
    self::assertSame(19208, $manifest['cached_r14_count']);
    foreach ($manifest['districts'] as $district) {
      self::assertSame(2401, $district['expected_r14_count']);
      self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $district['projection_key']);
    }
    self::assertSame(0, (int) $this->database->select('dungeoncrawler_content_district_jobs')
      ->countQuery()->execute()->fetchField());
  }

  public function testResolvedScopeFailsClosedWhenScopedRoomAuthorityIsMissing(): void {
    $source = $this->targetCell(0);
    $origin_r10 = H3SpatialHelper::h3CellParent($source, 10);
    $this->insertMap('dungeon-origin', 'source-origin', $origin_r10);
    $this->insertCanonical('source-origin', $origin_r10, self::LEVEL);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('missing room authority');
    $this->resolvedScope($source, 'dungeon-origin', full_district: TRUE);
  }

  public function testEnvelopeEmitsProvenanceSourceModeStageProgressAndNotApplicable(): void {
    $cell = $this->targetCell(0);
    $r10 = H3SpatialHelper::h3CellParent($cell, 10);
    $chunk = H3SpatialHelper::h3CellCenterIndex($cell, 11);
    $base = [
      'state' => NativeH3ScopeService::STREAM_STATUS_LOADING,
      'district_id' => $r10,
      'version' => 'version-a',
      'source_id' => 'dungeon-a',
      'job_key' => 'job-a',
      'retryAfter' => 2,
      'message' => 'Working.',
    ];
    $cases = [
      'generated' => [
        'provenance' => [
          'name' => 'South Vale',
          'district_name' => 'South Vale',
          'source_mode' => 'generated',
          'canonical_source_kind' => 'generated',
          'generation_path' => 'forest_cave_generator',
          'canonical_source_reason' => 'Canonical package was generated by the campaign district generator.',
          'realized_rooms' => 3,
          'realized_cells' => 9,
          'realized_room_count' => 3,
          'realized_cell_count' => 9,
          'storyline_refs' => [],
          'storyline_attachment_ids' => [],
          'storyline_attachment_labels' => [],
        ],
        'action' => 'generate_canonical',
        'mode' => 'generated',
      ],
      'authored' => [
        'provenance' => [
          'name' => 'North Vault',
          'district_name' => 'North Vault',
          'source_mode' => 'authored_storyline',
          'canonical_source_kind' => 'authored_storyline',
          'generation_path' => 'storyline_attachment',
          'canonical_source_reason' => 'Canonical package carries storyline authoring provenance.',
          'realized_rooms' => 2,
          'realized_cells' => 7,
          'realized_room_count' => 2,
          'realized_cell_count' => 7,
          'storyline_attachment_ids' => ['draft-7'],
          'storyline_attachment_labels' => [],
          'storyline_refs' => ['draft-7'],
        ],
        'action' => 'load_existing_canonical',
        'mode' => 'authored_storyline',
      ],
      'canonical' => [
        'provenance' => [
          'name' => 'Old Keep',
          'district_name' => 'Old Keep',
          'source_mode' => 'canonical_existing',
          'canonical_source_kind' => 'canonical_existing',
          'generation_path' => NULL,
          'canonical_source_reason' => 'Canonical package already existed before this campaign requested it.',
          'realized_rooms' => 1,
          'realized_cells' => 4,
          'realized_room_count' => 1,
          'realized_cell_count' => 4,
          'storyline_refs' => [],
          'storyline_attachment_ids' => [],
          'storyline_attachment_labels' => [],
        ],
        'action' => 'load_existing_canonical',
        'mode' => 'canonical_existing',
      ],
    ];
    foreach ($cases as $label => $case) {
      $this->deleteJobs();
      $this->insertJob($r10, DistrictJobLedger::STATUS_RUNNING, DistrictJobLedger::READINESS_PENDING, NULL, DistrictJobLedger::STAGE_COPYING);
      $entries = [$chunk => $base + $case['provenance']];
      $loader = $this->createMock(NativeH3DistrictLoader::class);
      $loader->method('load')->willReturn($entries);
      $result = (new \ReflectionMethod(NativeH3ScopeService::class, 'refreshScopeStreamingStatus'))
        ->invoke($this->scope(TRUE, $loader), self::CAMPAIGN, self::WORLD, self::LEVEL, self::CONTEXT, [$chunk], $r10, $cell);
      $envelope = $result['districts'][$r10];
      self::assertSame('origin', $envelope['scope_role'], $label);
      self::assertTrue($envelope['blocking'], $label);
      self::assertSame($case['mode'], $envelope['source_mode'], $label);
      self::assertSame($case['action'], $envelope['canonical_action'], $label);
      self::assertSame(
        $label === 'generated' ? 'generating_canonical' : 'loading_existing_canonical',
        $envelope['canonical_package_action'],
        $label,
      );
      self::assertSame($case['provenance']['name'], $envelope['name'], $label);
      self::assertSame($case['provenance']['district_name'], $envelope['district_name'], $label);
      self::assertSame($case['provenance']['canonical_source_kind'], $envelope['canonical_source_kind'], $label);
      self::assertArrayHasKey('generation_path', $envelope, $label);
      self::assertSame($case['provenance']['realized_rooms'], $envelope['realized_rooms'], $label);
      self::assertSame($case['provenance']['realized_cells'], $envelope['realized_cells'], $label);
      self::assertSame($case['provenance']['realized_room_count'], $envelope['realized_room_count'], $label);
      self::assertSame($case['provenance']['realized_cell_count'], $envelope['realized_cell_count'], $label);
      self::assertArrayHasKey('storyline_refs', $envelope, $label);
      self::assertSame($label === 'authored' ? ['draft-7'] : [], $envelope['storyline_refs'], $label);
      self::assertSame(DistrictJobLedger::STAGE_COPYING, $envelope['stage'], $label);
      self::assertSame([
        ['stage' => 'discover', 'state' => 'completed'],
        ['stage' => 'queued', 'state' => 'completed'],
        ['stage' => 'copying', 'state' => 'current'],
        ['stage' => 'indexed', 'state' => 'pending'],
        ['stage' => 'connectorizing', 'state' => 'pending'],
        ['stage' => 'ready', 'state' => 'pending'],
      ], $envelope['stages'], $label);
    }

    $this->deleteJobs();
    $this->insertJob($r10, DistrictJobLedger::STATUS_READY, DistrictJobLedger::READINESS_READY, NULL, DistrictJobLedger::STAGE_READY);
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->method('load')->willReturn([$chunk => $base + $cases['generated']['provenance']]);
    $result = (new \ReflectionMethod(NativeH3ScopeService::class, 'refreshScopeStreamingStatus'))
      ->invoke($this->scope(TRUE, $loader), self::CAMPAIGN, self::WORLD, self::LEVEL, self::CONTEXT, [$chunk]);
    $ready = $result['districts'][$r10];
    self::assertSame('ready', $ready['status']);
    self::assertSame('load_existing_canonical', $ready['canonical_action'], 'Ready generated district is loading the already-generated canonical package.');
    self::assertSame(array_fill_keys(DistrictJobLedger::STAGES, 'completed'), array_column($ready['stages'], 'state', 'stage'));
  }

  public function testRingFailureEnvelopeIsNonBlocking(): void {
    $origin_cell = $this->targetCell(0);
    $origin_r10 = H3SpatialHelper::h3CellParent($origin_cell, 10);
    $ring_r10 = H3SpatialHelper::h3GridDisk($origin_r10, 1)[1];
    $ring_cell = H3SpatialHelper::h3CellCenterIndex($ring_r10, 14);
    $origin_chunk = H3SpatialHelper::h3CellCenterIndex($origin_cell, 11);
    $ring_chunk = H3SpatialHelper::h3CellCenterIndex($ring_cell, 11);
    $loader = $this->createMock(NativeH3DistrictLoader::class);
    $loader->method('load')->willReturn([
      $origin_chunk => ['state' => 'ready', 'district_id' => $origin_r10],
      $ring_chunk => [
        'state' => 'failed',
        'district_id' => $ring_r10,
        'message' => 'neighbor failed',
        'retryable' => TRUE,
      ],
    ]);

    $result = (new \ReflectionMethod(NativeH3ScopeService::class, 'refreshScopeStreamingStatus'))
      ->invoke(
        $this->scope(FALSE, $loader),
        self::CAMPAIGN,
        self::WORLD,
        self::LEVEL,
        self::CONTEXT,
        [$origin_chunk, $ring_chunk],
        $origin_r10,
        $origin_cell,
      );

    self::assertSame('origin', $result['districts'][$origin_r10]['scope_role']);
    self::assertTrue($result['districts'][$origin_r10]['blocking']);
    self::assertSame('ring', $result['districts'][$ring_r10]['scope_role']);
    self::assertFalse($result['districts'][$ring_r10]['blocking']);
    self::assertSame('failed', $result['districts'][$ring_r10]['status']);
  }

  private function insertJob(string $r10, string $status, string $readiness, ?string $error = NULL, ?string $stage = NULL): void {
    $job_key = hash('sha256', json_encode([self::CAMPAIGN, self::WORLD, self::LEVEL, $r10], JSON_THROW_ON_ERROR));
    $this->database->insert('dungeoncrawler_content_district_jobs')->fields([
      'job_key' => $job_key,
      'campaign_id' => self::CAMPAIGN,
      'world_id' => self::WORLD,
      'level_id' => self::LEVEL,
      'h3_r8' => H3SpatialHelper::h3CellParent($r10, 8),
      'h3_r10' => $r10,
      'profile_id' => 'test-profile',
      'source_kind' => 'shared_generated',
      'seed' => 1,
      'urgency' => 'normal',
      'request_hash' => str_repeat('a', 64),
      'request_json' => '{}',
      'status' => $status,
      'readiness_status' => $readiness,
      'stage' => $stage,
      'last_error' => $error,
      'attempts' => 0,
      'created' => 1,
      'updated' => 2,
    ])->execute();
  }

  private function deleteJobs(): void {
    $this->database->delete('dungeoncrawler_content_district_jobs')->execute();
  }

  private function databaseFixture(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT, world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_copy_packages} (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT, dungeon_id TEXT, package_payload TEXT, world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)');
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, dungeon_id TEXT, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, source_dungeon_id TEXT, source_version_id TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_districts} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_district_states} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude REAL, center_longitude REAL, reference_q INTEGER, reference_r INTEGER, hex_size_meters REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL, center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_connections} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, state TEXT, is_passable INTEGER, created INTEGER, updated INTEGER)');
    return $db;
  }

}
