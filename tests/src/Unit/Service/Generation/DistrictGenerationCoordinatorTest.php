<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationCacheRepository;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;
use Drupal\dungeoncrawler_content\Service\GeographicRegionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-016 read-only preview/read-model coordinator.
 */
#[Group('dungeoncrawler_content')]
final class DistrictGenerationCoordinatorTest extends UnitTestCase {

  private const R10 = '8a2a134d4477fff';
  private const R8 = '882a134d45fffff';
  private const ANCHOR = '8e2a134d4470007';
  private const SCHEMA_DIR = __DIR__ . '/../../../../../config/schemas';

  private Connection $database;
  private ElevationCacheRepository $cache;
  private ElevationJobLedger $ledger;
  private DistrictGenerationCoordinator $coordinator;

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
    $this->coordinator = $this->coordinatorWithRegions([self::R8 => $this->regionRow()]);
  }

  public function testReadyPreviewBuildsSchemaValidReceiptAndReadModelWithoutWrites(): void {
    $cells = H3SpatialHelper::districtTacticalCells(self::ANCHOR);
    $this->insertElevationCells($cells, 42.5, time() - 60);
    $this->readyElevationJob(7, 'Forseti', 0, self::R10, 'result:elevation:7');
    $before_cache = $this->countRows('dungeoncrawler_content_elevation_r14_lookup');
    $before_jobs = $this->countRows('dungeoncrawler_content_elevation_jobs');

    $request = $this->request([
      'campaign_id' => 7,
      'source_scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
      'seed' => 12345,
      'map_context_id' => 'map_context_01',
      'h3_r8' => self::R8,
    ]);
    $result = $this->coordinator->preview($request);
    $receipt = $result['receipt'];
    $preview = $result['preview'];

    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $receipt));
    $this->assertSame($receipt['readiness'], $preview['readiness']);
    $this->assertSame('ready', $receipt['readiness']['status']);
    $this->assertTrue($receipt['readiness']['ready']);
    $this->assertSame([], $receipt['readiness']['blockers']);
    $this->assertSame([], $preview['blockers']);
    $this->assertSame('district-generation-receipt-v1', $receipt['schema_version']);
    $this->assertSame('district-' . substr(hash('sha256', json_encode(['Forseti', 0, self::R10], JSON_THROW_ON_ERROR)), 0, 24), $receipt['district_id']);
    $this->assertSame('Forseti', $receipt['world_id']);
    $this->assertSame(0, $receipt['level_id']);
    $this->assertSame('city', $receipt['profile_id']);
    $this->assertSame(self::R8, $receipt['h3_r8']);
    $this->assertSame(self::R10, $receipt['h3_r10']);
    $this->assertSame('7', $receipt['campaign_id']);
    $this->assertSame([], $receipt['child_artifacts']);

    $this->assertSame('passed', $receipt['validation']['status']);
    $this->assertTrue($receipt['validation']['valid']);
    $this->assertSame([], $receipt['validation']['errors']);
    $this->assertSame(DistrictGenerationCoordinator::PREVIEW_VALIDATOR_VERSION, $receipt['validation']['validator_version']);

    $elevation = $receipt['elevation_state'];
    $this->assertSame('ready', $elevation['status']);
    $this->assertSame(2401, $elevation['prefilled_cells']);
    $this->assertSame(2401, $elevation['total_cells']);
    $this->assertSame(1.0, $elevation['confidence']);
    $this->assertSame('ned10m', $elevation['source_dataset']);
    $this->assertSame(10.0, $elevation['resolution_meters']);
    $this->assertSame('NAVD88', $elevation['vertical_datum']);
    $this->assertSame(42.5, $elevation['baseline_meters']);
    $this->assertSame(DistrictGenerationCoordinator::ELEVATION_PROFILE_SCHEMA_VERSION, $elevation['source_version']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $elevation['updated_at']);
    $this->assertSame(['fresh' => 2401, 'stale' => 0, 'missing' => 0, 'total' => 2401], $preview['elevation_cache_counts']);

    $this->assertSame($this->regionRow(), $preview['region']);
    $this->assertSame('city', $preview['profile_id']);
    $this->assertSame('city', $preview['profile']['canonical_theme']);
    $this->assertSame('city_center_cluster_v1', $preview['profile']['layout_algorithm']);
    $this->assertSame(12345, $preview['seed']);
    $this->assertSame([
      'district' => '12345:district',
      'region' => '12345:region',
      'layout' => '12345:layout',
      'dungeon' => '12345:dungeon',
      'population' => '12345:population',
    ], $receipt['seed_domains']);
    $this->assertSame($receipt['seed_domains'], $preview['seed_domains']);
    $this->assertSame(DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED, $preview['source_scope']);
    $this->assertSame(self::ANCHOR, $preview['h3_anchor_r14']);
    $this->assertSame(self::R8, $preview['h3_r8']);
    $this->assertSame(self::R10, $preview['h3_r10']);
    $this->assertSame(7, $preview['campaign_id']);
    $this->assertSame('ready', $preview['elevation_job']['status']);
    $this->assertSame('result:elevation:7', $preview['elevation_job']['result_ref']);

    $origin = H3SpatialHelper::h3CellCenter(self::R10);
    $this->assertEqualsWithDelta((float) $origin['latitude'], $preview['h3_origin']['latitude'], 1.0e-9);
    $this->assertEqualsWithDelta((float) $origin['longitude'], $preview['h3_origin']['longitude'], 1.0e-9);
    $this->assertSame([
      'world_id' => 'Forseti',
      'level_id' => 0,
      'h3_r8' => self::R8,
      'h3_r10' => self::R10,
      'h3_anchor_r14' => self::ANCHOR,
      'h3_origin' => $preview['h3_origin'],
      'map_context_id' => 'map_context_01',
    ], $preview['parent_layer']);

    $this->assertSame('resolver:canonical_geographic_region:h8:1', $receipt['source_versions']['geographic_region']);
    $this->assertSame('district-generation-receipt-v1', $receipt['source_versions']['district_generation_receipt']);
    $this->assertSame('district-elevation-profile-v1', $receipt['source_versions']['district_elevation_profile']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $receipt['source_versions']['district_profile_catalog']);
    $this->assertSame($this->ledger->requestHash($this->ledgerRequest(7, 'Forseti', 0, self::R10)), $receipt['source_versions']['elevation_job_request']);

    $this->assertSame([
      'generated',
      'district',
      'profile:city',
      'scope:shared_authored',
      'level:0',
    ], $receipt['metadata']['tags']);
    $this->assertSame($receipt['source_versions']['district_profile_catalog'], $receipt['metadata']['catalog_version']);
    $this->assertSame('Forseti', $receipt['metadata']['world_id']);
    $this->assertSame(0, $receipt['metadata']['level_id']);
    $this->assertSame(1000, $receipt['metadata']['ceiling_height_ft']);
    $this->assertSame('map_context_01', $receipt['metadata']['map_context_id']);
    $this->assertSame($preview['h3_origin'], $receipt['metadata']['h3_origin']);
    $this->assertSame(DistrictGenerationCoordinator::PREVIEW_VALIDATOR_VERSION, $receipt['metadata']['provenance']['coordinator']);
    $this->assertSame('shared_authored', $receipt['metadata']['provenance']['source_scope']);
    $this->assertSame('city', $receipt['metadata']['provenance']['profile_id']);
    $this->assertSame($this->regionRow(), $receipt['metadata']['provenance']['region']);
    $this->assertSame($preview['parent_layer'], $receipt['metadata']['provenance']['parent_layer']);
    $this->assertSame($preview['dungeon_decision'], $receipt['metadata']['provenance']['dungeon_decision']);
    $this->assertSame(12345, $receipt['metadata']['provenance']['seed']);
    $this->assertSame('ready', $receipt['metadata']['provenance']['elevation_job']['status']);
    $this->assertSame(self::R10, $receipt['metadata']['provenance']['h3_r10']);

    $this->assertSame($before_cache, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));
    $this->assertSame($before_jobs, $this->countRows('dungeoncrawler_content_elevation_jobs'));
  }

  public function testCrossProfileAliasesAndCanonicalContractsIntegrateWithReceiptReadModel(): void {
    $profiles = DistrictProfileRegistry::profiles();
    foreach ($profiles as $profile_id => $profile) {
      $request = $this->request(['profile' => $profile]);
      unset($request['profile_id']);
      $result = $this->coordinator->preview($request);
      $receipt = $result['receipt'];
      $preview = $result['preview'];

      $this->assertSame($profile_id, $receipt['profile_id']);
      $this->assertSame($profile_id, $preview['profile_id']);
      $this->assertSame($profile['dungeon_type'], $preview['profile']['dungeon_type']);
      $this->assertSame($profile['layout_algorithm'], $preview['profile']['layout_algorithm']);
      $this->assertSame($profile_id, $receipt['metadata']['provenance']['profile_id']);
      $this->assertSame($profile_id, $preview['metadata']['provenance']['profile_id']);
      $this->assertContains('profile:' . $profile_id, $receipt['metadata']['tags']);
      $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $receipt));
    }

    foreach (['urban', 'metropolis', 'settlement', ' CITY '] as $identifier) {
      $result = $this->coordinator->preview($this->request(['profile_id' => $identifier]));
      $this->assertSame('city', $result['receipt']['profile_id']);
      $this->assertSame('city', $result['preview']['profile']['canonical_theme']);
      $this->assertSame('city_center_cluster_v1', $result['preview']['profile']['layout_algorithm']);
    }
  }

  public function testPreviewIsDeterministicAndDerivesSeedAndIdentityFromRequest(): void {
    $request = $this->request(['campaign_id' => 8, 'source_scope' => 'shared_authored']);
    $first = $this->coordinator->preview($request);
    $second = $this->coordinator->preview($request);
    $this->assertSame($first, $second);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $first['receipt']));

    $expected_seed = (int) (hexdec(substr(hash('sha256', json_encode([
      'Forseti',
      0,
      self::R10,
      'city',
      'shared_authored',
      8,
    ], JSON_THROW_ON_ERROR)), 0, 8)) & 0x7FFFFFFF);
    $this->assertSame($expected_seed, $first['preview']['seed']);
    $this->assertSame($expected_seed . ':district', $first['receipt']['seed_domains']['district']);

    $forest = $this->coordinator->preview(array_replace($request, ['profile_id' => 'forest']));
    $this->assertNotSame($first['preview']['seed'], $forest['preview']['seed']);
    $this->assertSame($first['receipt']['district_id'], $forest['receipt']['district_id']);

    $level_one = $this->coordinator->preview(array_replace($request, ['level_id' => 1]));
    $this->assertNotSame($first['receipt']['district_id'], $level_one['receipt']['district_id']);
    $this->assertSame(15, $level_one['receipt']['metadata']['ceiling_height_ft']);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $level_one['receipt']));

    $level_negative = $this->coordinator->preview(array_replace($request, ['level_id' => -1]));
    $this->assertSame(15, $level_negative['receipt']['metadata']['ceiling_height_ft']);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $level_negative['receipt']));

    $origin = H3SpatialHelper::h3CellCenter(self::R10);
    $origin_only = $this->coordinator->preview([
      'campaign_id' => NULL,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'urban',
      'h3_origin' => $origin,
      'source_scope' => 'shared_authored',
    ]);
    $this->assertSame('city', $origin_only['receipt']['profile_id']);
    $this->assertSame(self::R10, $origin_only['receipt']['h3_r10']);
    $this->assertSame(self::R8, $origin_only['receipt']['h3_r8']);
    $this->assertSame(self::ANCHOR, $origin_only['preview']['h3_anchor_r14']);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $origin_only['receipt']));

    $uppercase = $this->coordinator->preview(array_replace($request, [
      'h3_r10' => strtoupper(self::R10),
      'h3_r8' => strtoupper(self::R8),
    ]));
    $this->assertSame(self::R10, $uppercase['receipt']['h3_r10']);
    $this->assertSame(self::R8, $uppercase['receipt']['h3_r8']);

    $zero_seed = $this->coordinator->preview(array_replace($request, ['seed' => 0]));
    $this->assertSame(0, $zero_seed['preview']['seed']);
    $this->assertSame('0:district', $zero_seed['receipt']['seed_domains']['district']);
    $max_seed = $this->coordinator->preview(array_replace($request, ['seed' => DistrictGenerationCoordinator::MAX_SEED]));
    $this->assertSame(DistrictGenerationCoordinator::MAX_SEED, $max_seed['preview']['seed']);
  }

  public function testMissingRegionProducesRegionBlockerAndUnresolvedSource(): void {
    $this->insertElevationCells(H3SpatialHelper::districtTacticalCells(self::ANCHOR), 12.0, time());
    $coordinator = $this->coordinatorWithRegions([]);

    $result = $coordinator->preview($this->request(['campaign_id' => 21, 'source_scope' => 'shared_authored']));
    $receipt = $result['receipt'];

    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $receipt));
    $this->assertNull($result['preview']['region']);
    $this->assertSame(['region_missing'], $result['preview']['blockers']);
    $this->assertSame(['region_missing'], $receipt['readiness']['blockers']);
    $this->assertSame('blocked', $receipt['readiness']['status']);
    $this->assertFalse($receipt['readiness']['ready']);
    $this->assertSame('create_geographic_region', $receipt['readiness']['next_action']);
    $this->assertSame('ready', $receipt['elevation_state']['status']);
    $this->assertSame('unresolved', $receipt['source_versions']['geographic_region']);
    $this->assertNull($receipt['metadata']['provenance']['region']);
    $this->assertNull($receipt['metadata']['provenance']['dungeon_decision']['evidence']['region_code']);
    $this->assertSame('passed', $receipt['validation']['status']);
  }

  public function testElevationPendingPartialAndFailedStatesDriveBlockers(): void {
    $cells = H3SpatialHelper::districtTacticalCells(self::ANCHOR);

    $pending = $this->coordinator->preview($this->request(['campaign_id' => 11, 'source_scope' => 'shared_authored']));
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $pending['receipt']));
    $this->assertSame('pending', $pending['receipt']['elevation_state']['status']);
    $this->assertSame(0, $pending['receipt']['elevation_state']['prefilled_cells']);
    $this->assertSame(2401, $pending['receipt']['elevation_state']['total_cells']);
    $this->assertSame(0.0, $pending['receipt']['elevation_state']['confidence']);
    $this->assertArrayNotHasKey('baseline_meters', $pending['receipt']['elevation_state']);
    $this->assertNull($pending['preview']['elevation_job']);
    $this->assertSame(['elevation_pending'], $pending['receipt']['readiness']['blockers']);
    $this->assertSame('pending', $pending['receipt']['readiness']['status']);
    $this->assertFalse($pending['receipt']['readiness']['ready']);
    $this->assertSame('fill_district_elevation', $pending['receipt']['readiness']['next_action']);
    $this->assertSame(['fresh' => 0, 'stale' => 0, 'missing' => 2401, 'total' => 2401], $pending['preview']['elevation_cache_counts']);

    $this->insertElevationCells([$cells[0]], 42.5, time() - 40 * 86400);
    $stale_pending = $this->coordinator->preview($this->request(['campaign_id' => 12, 'source_scope' => 'shared_authored']));
    $this->assertSame('pending', $stale_pending['receipt']['elevation_state']['status']);
    $this->assertSame(['fresh' => 0, 'stale' => 1, 'missing' => 2400, 'total' => 2401], $stale_pending['preview']['elevation_cache_counts']);
    $this->assertSame(['elevation_pending'], $stale_pending['receipt']['readiness']['blockers']);

    $this->database->truncate('dungeoncrawler_content_elevation_r14_lookup')->execute();
    $this->insertElevationCells(array_slice($cells, 0, 10), 42.5, time());
    $partial = $this->coordinator->preview($this->request(['campaign_id' => 13, 'source_scope' => 'shared_authored']));
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $partial['receipt']));
    $this->assertSame('partial', $partial['receipt']['elevation_state']['status']);
    $this->assertSame(10, $partial['receipt']['elevation_state']['prefilled_cells']);
    $this->assertSame(round(10 / 2401, 6), $partial['receipt']['elevation_state']['confidence']);
    $this->assertSame(42.5, $partial['receipt']['elevation_state']['baseline_meters']);
    $this->assertSame(['elevation_partial'], $partial['receipt']['readiness']['blockers']);
    $this->assertSame('pending', $partial['receipt']['readiness']['status']);
    $this->assertSame('fill_district_elevation', $partial['receipt']['readiness']['next_action']);
    $this->assertSame(['fresh' => 10, 'stale' => 0, 'missing' => 2391, 'total' => 2401], $partial['preview']['elevation_cache_counts']);

    $this->database->truncate('dungeoncrawler_content_elevation_r14_lookup')->execute();
    $failed_request = $this->ledgerRequest(14, 'Forseti', 0, self::R10);
    $this->ledger->enqueue($failed_request);
    $this->ledger->markRunning($failed_request);
    $this->ledger->markFailed($failed_request, str_repeat('e', 700));
    $job_before = $this->ledger->status(14, 'Forseti', 0, self::R10);
    $failed = $this->coordinator->preview($this->request(['campaign_id' => 14, 'source_scope' => 'shared_authored']));
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $failed['receipt']));
    $this->assertSame('failed', $failed['receipt']['elevation_state']['status']);
    $this->assertSame(str_repeat('e', 512), $failed['receipt']['elevation_state']['errors'][0]);
    $this->assertSame('failed', $failed['preview']['elevation_job']['status']);
    $this->assertSame(str_repeat('e', 512), $failed['preview']['elevation_job']['last_error']);
    $this->assertSame(['elevation_failed'], $failed['receipt']['readiness']['blockers']);
    $this->assertSame('failed', $failed['receipt']['readiness']['status']);
    $this->assertFalse($failed['receipt']['readiness']['ready']);
    $this->assertSame('retry_district_elevation', $failed['receipt']['readiness']['next_action']);
    $this->assertSame($job_before, $this->ledger->status(14, 'Forseti', 0, self::R10));
    $this->assertSame(1, $this->countRows('dungeoncrawler_content_elevation_jobs'));
    $this->assertSame(0, $this->countRows('dungeoncrawler_content_elevation_r14_lookup'));
  }

  public function testInvalidRequestsFailWithExplicitCodes(): void {
    $base = $this->request(['campaign_id' => 7, 'source_scope' => 'shared_authored']);
    $other_r10 = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14), 10);
    $other_r8 = H3SpatialHelper::h3CellParent($other_r10, 8);
    $other_origin = H3SpatialHelper::h3CellCenter($other_r10);

    $cases = [
      'profile required' => [array_replace($base, ['profile_id' => NULL]), 'district_generation_profile_required'],
      'profile blank' => [array_replace($base, ['profile_id' => '  ']), 'district_generation_profile_required'],
      'location required' => [array_replace($base, ['h3_r10' => NULL]), 'district_generation_location_required'],
      'r10 malformed' => [array_replace($base, ['h3_r10' => 'not-a-cell']), 'district_generation_h3_r10_invalid'],
      'r10 wrong resolution' => [array_replace($base, ['h3_r10' => self::R8]), 'district_generation_h3_r10_invalid'],
      'r8 malformed' => [array_replace($base, ['h3_r8' => 'bad']), 'district_generation_h3_r8_invalid'],
      'r8 mismatch' => [array_replace($base, ['h3_r8' => $other_r8 !== self::R8 ? $other_r8 : H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(40.1, -75.3, 14), 8)]), 'district_generation_h3_r8_mismatch'],
      'origin invalid' => [array_replace($base, ['h3_origin' => ['latitude' => 91, 'longitude' => 0]]), 'district_generation_h3_origin_invalid'],
      'origin type invalid' => [array_replace($base, ['h3_origin' => 'bad']), 'district_generation_h3_origin_invalid'],
      'world id blank' => [array_replace($base, ['world_id' => '   ']), 'district_generation_world_id_invalid'],
      'world id padded' => [array_replace($base, ['world_id' => ' Forseti ']), 'district_generation_world_id_invalid'],
      'level too high' => [array_replace($base, ['level_id' => 1001]), 'district_generation_level_id_invalid'],
      'level too low' => [array_replace($base, ['level_id' => -1001]), 'district_generation_level_id_invalid'],
      'level string' => [array_replace($base, ['level_id' => '0']), 'district_generation_level_id_invalid'],
      'campaign zero' => [array_replace($base, ['campaign_id' => 0]), 'district_generation_campaign_id_invalid'],
      'campaign string' => [array_replace($base, ['campaign_id' => '7']), 'district_generation_campaign_id_invalid'],
      'source scope invalid' => [array_replace($base, ['source_scope' => 'bogus']), 'district_generation_source_scope_invalid'],
      'campaign private needs campaign' => [array_replace($base, ['campaign_id' => NULL, 'source_scope' => 'campaign_private']), 'district_generation_campaign_private_requires_campaign_id'],
      'map context invalid' => [array_replace($base, ['map_context_id' => 'bad context']), 'district_generation_map_context_invalid'],
      'seed negative' => [array_replace($base, ['seed' => -1]), 'district_generation_seed_invalid'],
      'seed too high' => [array_replace($base, ['seed' => DistrictGenerationCoordinator::MAX_SEED + 1]), 'district_generation_seed_invalid'],
      'seed string' => [array_replace($base, ['seed' => '5']), 'district_generation_seed_invalid'],
    ];

    foreach ($cases as $name => [$request, $message]) {
      $this->assertPreviewThrows($request, \InvalidArgumentException::class, $message, $name);
    }

    $this->assertPreviewThrows(
      array_replace($base, ['h3_origin' => $other_origin]),
      \DomainException::class,
      'district_cell_center_parent_mismatch',
      'origin parent mismatch'
    );

    try {
      $this->coordinator->preview(array_replace($base, ['profile_id' => 'unknown-profile']));
      $this->fail('Unknown profile must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('Unknown district profile', $exception->getMessage());
    }
  }

  public function testSourceScopeAndDungeonDecisionReceiptAreExplicit(): void {
    $shared = $this->coordinator->preview($this->request(['campaign_id' => NULL, 'source_scope' => 'shared_authored']));
    $this->assertArrayNotHasKey('campaign_id', $shared['receipt']);
    $this->assertNull($shared['preview']['campaign_id']);
    $this->assertSame('shared_authored', $shared['preview']['source_scope']);
    $this->assertContains('scope:shared_authored', $shared['receipt']['metadata']['tags']);
    $this->assertSame('shared_authored', $shared['receipt']['metadata']['provenance']['source_scope']);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $shared['receipt']));

    $promoted = $this->coordinator->preview($this->request(['campaign_id' => NULL, 'source_scope' => 'promoted_generated']));
    $this->assertSame('promoted_generated', $promoted['preview']['source_scope']);
    $this->assertArrayNotHasKey('campaign_id', $promoted['receipt']);
    $this->assertContains('scope:promoted_generated', $promoted['receipt']['metadata']['tags']);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $promoted['receipt']));

    $private = $this->coordinator->preview($this->request(['campaign_id' => 3, 'source_scope' => 'campaign_private']));
    $this->assertSame('campaign_private', $private['preview']['source_scope']);
    $this->assertSame('3', $private['receipt']['campaign_id']);
    $this->assertContains('scope:campaign_private', $private['receipt']['metadata']['tags']);
    $this->assertSame([], $this->schemaErrors($this->receiptSchema(), $private['receipt']));

    $this->assertSame([
      'decision' => DistrictGenerationCoordinator::DUNGEON_DECISION_REQUIRED,
      'required' => TRUE,
      'basis' => DistrictGenerationCoordinator::DUNGEON_DECISION_BASIS,
      'profile_id' => 'city',
      'dungeon_type' => 'city',
      'layout_algorithm' => 'city_center_cluster_v1',
      'evidence' => [
        'profile_id' => 'city',
        'canonical_theme' => 'city',
        'dungeon_type' => 'city',
        'layout_algorithm' => 'city_center_cluster_v1',
        'source_scope' => 'shared_authored',
        'world_id' => 'Forseti',
        'level_id' => 0,
        'region_code' => 'REG-882A134D45FFFFF',
        'elevation_status' => 'pending',
        'model_prompt_used' => FALSE,
      ],
    ], $shared['preview']['dungeon_decision']);
    $this->assertSame($shared['preview']['dungeon_decision'], $shared['receipt']['metadata']['provenance']['dungeon_decision']);
  }

  public function testCoordinatorSourceContainsNoMutationOrDungeonCreationCalls(): void {
    $reflection = new \ReflectionClass(DistrictGenerationCoordinator::class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    $code = '';
    foreach (token_get_all($source) as $token) {
      if (is_array($token)) {
        if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE)) {
          continue;
        }
        $code .= $token[1];
      }
      else {
        $code .= $token;
      }
    }

    $forbidden = [
      'insert', 'update', 'delete', 'truncate', 'merge', 'upsert', 'select', 'query',
      'store', 'enqueue', 'markRunning', 'markReady', 'markFailed', 'retryFailed', 'recoverStale',
      'acquire', 'release', 'fillDistrictElevation', 'resolveElevations', 'fetchElevations',
      'save', 'publish', 'createLocated', 'startTransaction', 'transaction', 'commit', 'rollBack',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Coordinator must not call mutation or generation methods.');
    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('http_client', $code);
    $this->assertStringContainsString('->resolveH8Regions(', $code);
    $this->assertStringContainsString('->read(', $code);
    $this->assertStringContainsString('->classify(', $code);
    $this->assertStringContainsString('->status(', $code);
  }

  private function coordinatorWithRegions(array $rows): DistrictGenerationCoordinator {
    $resolver = new class($rows) extends GeographicRegionResolver {

      public function __construct(private array $rows) {
        parent::__construct(NULL);
      }

      public function resolveH8Regions(): array {
        return $this->rows;
      }

    };
    return new DistrictGenerationCoordinator($resolver, $this->cache, $this->ledger);
  }

  private function request(array $overrides = []): array {
    return array_replace([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'city',
      'h3_r10' => self::R10,
      'source_scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
    ], $overrides);
  }

  private function ledgerRequest(int $campaign_id, string $world_id, int $level_id, string $h3_r10): array {
    return [
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'district_h3' => $h3_r10,
    ];
  }

  private function readyElevationJob(int $campaign_id, string $world_id, int $level_id, string $h3_r10, string $result_ref): void {
    $request = $this->ledgerRequest($campaign_id, $world_id, $level_id, $h3_r10);
    $this->ledger->enqueue($request);
    $this->ledger->markRunning($request);
    $this->ledger->markReady($request, $result_ref);
  }

  private function regionRow(): array {
    return [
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
  }

  private function insertElevationCells(array $cells, float $elevation_meters, int $fetched_at): void {
    foreach (array_chunk($cells, 100) as $chunk) {
      $insert = $this->database->insert('dungeoncrawler_content_elevation_r14_lookup')->fields([
        'h3_index_r14',
        'elevation_meters',
        'dataset',
        'resolution_meters',
        'vertical_datum',
        'fetched_at',
      ]);
      foreach ($chunk as $cell) {
        $insert->values([
          'h3_index_r14' => $cell,
          'elevation_meters' => $elevation_meters,
          'dataset' => 'ned10m',
          'resolution_meters' => 10.0,
          'vertical_datum' => 'NAVD88',
          'fetched_at' => $fetched_at,
        ]);
      }
      $insert->execute();
    }
  }

  private function countRows(string $table): int {
    return (int) $this->database->select($table)->countQuery()->execute()->fetchField();
  }

  private function assertPreviewThrows(array $request, string $class, string $message, string $label): void {
    try {
      $this->coordinator->preview($request);
      $this->fail($label . ': expected ' . $class);
    }
    catch (\Throwable $exception) {
      $this->assertInstanceOf($class, $exception, $label);
      $this->assertSame($message, $exception->getMessage(), $label);
    }
  }

  private function receiptSchema(): array {
    $path = self::SCHEMA_DIR . '/district_generation_receipt.schema.json';
    $this->assertFileExists($path);
    $schema = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($schema);
    return $schema;
  }

  private function schemaErrors(array $root, mixed $value): array {
    return $this->schemaErrorsAt($root, $root, $value, '$', 0);
  }

  /**
   * Draft-07 subset validator mirroring the DG-002 contract test.
   */
  private function schemaErrorsAt(array $root, array $schema, mixed $value, string $path = '$', int $depth = 0): array {
    if ($depth > 32) {
      return [$path . ': schema nesting limit exceeded'];
    }
    if (isset($schema['$ref'])) {
      $ref = (string) $schema['$ref'];
      if (!str_starts_with($ref, '#/definitions/')) {
        return [$path . ': unsupported reference ' . $ref];
      }
      $name = substr($ref, strlen('#/definitions/'));
      $definition = $root['definitions'][$name] ?? NULL;
      if (!is_array($definition)) {
        return [$path . ': missing definition ' . $name];
      }
      return $this->schemaErrorsAt($root, $definition, $value, $path, $depth + 1);
    }

    $errors = [];
    if (isset($schema['type']) && !$this->matchesType($value, $schema['type'])) {
      return [$path . ': expected type ' . implode('|', (array) $schema['type'])];
    }
    if (array_key_exists('const', $schema) && $value !== $schema['const']) {
      $errors[] = $path . ': const mismatch';
    }
    if (isset($schema['enum']) && !in_array($value, $schema['enum'], TRUE)) {
      $errors[] = $path . ': value not in enum';
    }
    if (isset($schema['pattern']) && is_string($value)) {
      $pattern = '~' . str_replace('~', '\\~', (string) $schema['pattern']) . '~';
      if (preg_match($pattern, $value) !== 1) {
        $errors[] = $path . ': pattern mismatch';
      }
    }
    if (is_string($value)) {
      $length = mb_strlen($value);
      if (isset($schema['minLength']) && $length < $schema['minLength']) {
        $errors[] = $path . ': shorter than minLength';
      }
      if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
        $errors[] = $path . ': longer than maxLength';
      }
    }
    if (is_int($value) || is_float($value)) {
      if (isset($schema['minimum']) && $value < $schema['minimum']) {
        $errors[] = $path . ': below minimum';
      }
      if (isset($schema['maximum']) && $value > $schema['maximum']) {
        $errors[] = $path . ': above maximum';
      }
    }
    if (is_array($value) && array_is_list($value)) {
      if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
        $errors[] = $path . ': fewer than minItems';
      }
      if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
        $errors[] = $path . ': more than maxItems';
      }
      if (!empty($schema['uniqueItems'])) {
        $seen = [];
        foreach ($value as $item) {
          $key = serialize($item);
          if (isset($seen[$key])) {
            $errors[] = $path . ': duplicate items';
            break;
          }
          $seen[$key] = TRUE;
        }
      }
      if (isset($schema['items']) && is_array($schema['items'])) {
        foreach ($value as $index => $item) {
          $errors = array_merge(
            $errors,
            $this->schemaErrorsAt($root, $schema['items'], $item, $path . '[' . $index . ']', $depth + 1)
          );
        }
      }
    }
    if (is_array($value) && ($value === [] || !array_is_list($value))) {
      if (isset($schema['minProperties']) && count($value) < $schema['minProperties']) {
        $errors[] = $path . ': fewer than minProperties';
      }
      foreach ($schema['required'] ?? [] as $required) {
        if (!array_key_exists($required, $value)) {
          $errors[] = $path . ': missing required property ' . $required;
        }
      }
      $properties = $schema['properties'] ?? [];
      foreach ($value as $key => $item) {
        if (isset($properties[$key]) && is_array($properties[$key])) {
          $errors = array_merge(
            $errors,
            $this->schemaErrorsAt($root, $properties[$key], $item, $path . '.' . $key, $depth + 1)
          );
        }
        elseif (array_key_exists('additionalProperties', $schema)) {
          $additional = $schema['additionalProperties'];
          if ($additional === FALSE) {
            $errors[] = $path . ': unexpected property ' . $key;
          }
          elseif (is_array($additional)) {
            $errors = array_merge(
              $errors,
              $this->schemaErrorsAt($root, $additional, $item, $path . '.' . $key, $depth + 1)
            );
          }
        }
      }
    }
    foreach ($schema['allOf'] ?? [] as $subschema) {
      $errors = array_merge($errors, $this->schemaErrorsAt($root, $subschema, $value, $path, $depth + 1));
    }
    if (isset($schema['not']) && is_array($schema['not'])) {
      if ($this->schemaErrorsAt($root, $schema['not'], $value, $path, $depth + 1) === []) {
        $errors[] = $path . ': matched forbidden schema';
      }
    }
    if (isset($schema['if']) && is_array($schema['if'])) {
      if ($this->schemaErrorsAt($root, $schema['if'], $value, $path, $depth + 1) === []) {
        if (isset($schema['then']) && is_array($schema['then'])) {
          $errors = array_merge($errors, $this->schemaErrorsAt($root, $schema['then'], $value, $path, $depth + 1));
        }
      }
      elseif (isset($schema['else']) && is_array($schema['else'])) {
        $errors = array_merge($errors, $this->schemaErrorsAt($root, $schema['else'], $value, $path, $depth + 1));
      }
    }
    return $errors;
  }

  private function matchesType(mixed $value, string|array $types): bool {
    foreach ((array) $types as $type) {
      $matches = match ($type) {
        'string' => is_string($value),
        'integer' => is_int($value),
        'number' => is_int($value) || is_float($value),
        'boolean' => is_bool($value),
        'array' => is_array($value) && array_is_list($value),
        'object' => is_array($value) && ($value === [] || !array_is_list($value)),
        'null' => $value === NULL,
        default => FALSE,
      };
      if ($matches) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
