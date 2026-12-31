<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationQueueDispatcherInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPredictivePrefetchService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers DG-038 H3 R10 predictive prefetch planning and ledger reconciliation.
 */
#[Group('dungeoncrawler_content')]
final class DistrictPredictivePrefetchServiceTest extends UnitTestCase {

  private SqliteConnection $database;
  private DistrictJobLedger $ledger;
  private DistrictPredictivePrefetchService $prefetch;
  private string $origin;
  private string $pathR14;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:'];
    $this->database = new SqliteConnection(SqliteConnection::open($options), $options);
    $this->database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $this->ledger = new DistrictJobLedger($this->database, $lock);
    $this->prefetch = new DistrictPredictivePrefetchService($this->ledger);
    $this->pathR14 = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $this->origin = H3SpatialHelper::h3CellParent($this->pathR14, 10);
  }

  public function testPlanClassifiesTiersAndActionsDeterministically(): void {
    $disk1 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 1),
      fn(string $cell): bool => $cell !== $this->origin,
    ));
    $disk1_set = array_flip($disk1);
    $disk2 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 2),
      fn(string $cell): bool => $cell !== $this->origin && !isset($disk1_set[$cell]),
    ));
    $disk2_set = array_flip($disk2);
    $far = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 3),
      fn(string $cell): bool => $cell !== $this->origin && !isset($disk1_set[$cell]) && !isset($disk2_set[$cell]),
    ));
    $required = $disk1[0];
    $ready = $disk1[1];
    $pending_ring2 = $disk2[0];
    $cold = $far[0];

    $plan = $this->prefetch->plan($this->origin, 2, [$required], [
      $ready => ['status' => DistrictJobLedger::STATUS_READY],
      $pending_ring2 => ['status' => DistrictJobLedger::STATUS_PENDING],
      $cold => ['status' => DistrictJobLedger::STATUS_PENDING],
    ]);

    self::assertSame(DistrictPredictivePrefetchService::PLAN_SCHEMA, $plan['schema']);
    self::assertSame($this->origin, $plan['origin_h3_r10']);
    self::assertSame(2, $plan['rings']);
    self::assertSame([$required, $this->origin], array_values($plan['required_h3_r10']));
    self::assertSame([
      'total' => 20,
      DistrictPredictivePrefetchService::TIER_READY_REQUIRED => 2,
      DistrictPredictivePrefetchService::TIER_IMMEDIATE => 5,
      DistrictPredictivePrefetchService::TIER_PREDICTIVE => 12,
      DistrictPredictivePrefetchService::TIER_COLD => 1,
    ], $plan['counts']);

    $entries = $this->entriesByCell($plan['entries']);
    self::assertSame(DistrictPredictivePrefetchService::TIER_READY_REQUIRED, $entries[$this->origin]['tier']);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_ENQUEUE, $entries[$this->origin]['action']);
    self::assertSame(DistrictJobLedger::URGENCY_IMMEDIATE, $entries[$this->origin]['urgency']);

    self::assertSame(DistrictPredictivePrefetchService::TIER_READY_REQUIRED, $entries[$required]['tier']);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_ENQUEUE, $entries[$required]['action']);

    self::assertSame(DistrictPredictivePrefetchService::TIER_IMMEDIATE, $entries[$ready]['tier']);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_SKIP, $entries[$ready]['action']);
    self::assertTrue($entries[$ready]['ready']);

    self::assertSame(DistrictPredictivePrefetchService::TIER_PREDICTIVE, $entries[$pending_ring2]['tier']);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_ENQUEUE, $entries[$pending_ring2]['action']);
    self::assertTrue($entries[$pending_ring2]['existing']);
    self::assertSame(DistrictJobLedger::URGENCY_NORMAL, $entries[$pending_ring2]['urgency']);

    self::assertSame(DistrictPredictivePrefetchService::TIER_COLD, $entries[$cold]['tier']);
    self::assertSame(NULL, $entries[$cold]['ring']);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_UPDATE_URGENCY, $entries[$cold]['action']);
    self::assertSame(DistrictJobLedger::URGENCY_LOW, $entries[$cold]['urgency']);
  }

  public function testPrefetchAfterMovementDoesNotGenerateUnapprovedSurfaceDistricts(): void {
    $source = $this->request($this->origin);
    $this->ledger->enqueue($source);
    $this->ledger->markRunning($source);
    $this->ledger->markReady($source, 'receipt-ready');
    $source_row = $this->ledger->status(7, 'Forseti', 0, $this->origin);

    $result = $this->prefetch->prefetchAfterMovement(7, 'Forseti', 0, [$this->pathR14], 2);

    self::assertSame('planned', $result['status']);
    self::assertNull($result['blocker']);
    self::assertSame($this->origin, $result['current_h3_r10']);
    self::assertSame([
      'total' => 19,
      DistrictPredictivePrefetchService::TIER_READY_REQUIRED => 1,
      DistrictPredictivePrefetchService::TIER_IMMEDIATE => 6,
      DistrictPredictivePrefetchService::TIER_PREDICTIVE => 12,
      DistrictPredictivePrefetchService::TIER_COLD => 0,
    ], $result['counts']);
    self::assertSame(19, $result['skipped']);
    self::assertSame(0, $result['created']);
    self::assertSame(0, $result['updated']);

    $ring1 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 1),
      fn(string $cell): bool => $cell !== $this->origin,
    ));
    $ring2 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 2),
      fn(string $cell): bool => !in_array($cell, $ring1, TRUE) && $cell !== $this->origin,
    ));
    self::assertNull($this->ledger->status(7, 'Forseti', 0, $ring1[0]));
    self::assertNull($this->ledger->status(7, 'Forseti', 0, $ring2[0]));

    $origin_row = $this->ledger->status(7, 'Forseti', 0, $this->origin);
    self::assertSame(DistrictJobLedger::STATUS_READY, $origin_row['status']);
    self::assertSame(DistrictJobLedger::URGENCY_NORMAL, $origin_row['urgency']);

    $ring2_set = array_flip(array_merge($ring1, $ring2, [$this->origin]));
    $far = NULL;
    foreach (H3SpatialHelper::h3GridDisk($this->origin, 3) as $cell) {
      if (!isset($ring2_set[$cell])) {
        $far = $cell;
        break;
      }
    }
    self::assertNotNull($far);
    self::assertNull($this->ledger->status(7, 'Forseti', 0, $far));
  }

  public function testPrefetchAfterMovementBlocksWithoutWritesWhenOriginNotReady(): void {
    $this->ledger->enqueue($this->request($this->origin));

    $result = $this->prefetch->prefetchAfterMovement(7, 'Forseti', 0, [$this->pathR14], 2);

    self::assertSame('blocked', $result['status']);
    self::assertSame(DistrictPredictivePrefetchService::BLOCKER_SOURCE_NOT_READY, $result['blocker']);
    self::assertNull($result['plan']);
    self::assertSame(0, $result['processed']);
    self::assertSame(0, $result['created']);
    self::assertSame(0, $result['updated']);
    self::assertSame(0, $result['skipped']);
    $ring1 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 1),
      fn(string $cell): bool => $cell !== $this->origin,
    ));
    self::assertNull($this->ledger->status(7, 'Forseti', 0, $ring1[0]));
  }

  public function testForestPrefetchCreatesAndDispatchesTwoRingJobs(): void {
    $dispatcher = $this->createMock(DistrictGenerationQueueDispatcherInterface::class);
    $dispatcher->expects($this->exactly(18))->method('enqueue')
      ->with($this->callback(static fn(array $job): bool =>
        ($job['source_kind'] ?? NULL) === DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE
        && ($job['profile_id'] ?? NULL) === 'forest_cave_private'
      ))
      ->willReturn(TRUE);
    $this->prefetch = new DistrictPredictivePrefetchService($this->ledger, $dispatcher, $this->database);
    $source = $this->request($this->origin, [
      'profile_id' => 'forest_cave_private',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE,
      'private_policy' => [
        'seed_text' => 'seed',
        'party_level' => 1,
        'population_rule' => 'party_level_1_5_seeded_0_75_to_5',
        'vertical_rule' => 'planner',
      ],
    ]);
    $this->ledger->enqueue($source);
    $this->ledger->markRunning($source);
    $this->ledger->markReady($source, 'receipt-ready');

    $result = $this->prefetch->prefetchAfterMovement(
      7,
      'Forseti',
      0,
      [$this->pathR14],
      2,
    );

    self::assertSame(18, $result['created']);
    self::assertSame(1, $result['skipped']);
    self::assertNotNull($this->ledger->status(7, 'Forseti', 0, $this->ring1()[0]));
  }

  public function testEnqueuePlanReconcilesExistingRowsAndNeverCreatesMissingCold(): void {
    $source = $this->request($this->origin);
    $this->ledger->enqueue($source);
    $this->ledger->markRunning($source);
    $this->ledger->markReady($source, 'receipt-ready');

    $ring1 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 1),
      fn(string $cell): bool => $cell !== $this->origin,
    ));
    $ring2 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 2),
      fn(string $cell): bool => !in_array($cell, $ring1, TRUE) && $cell !== $this->origin,
    ));
    $ring2_set = array_flip(array_merge($ring1, $ring2, [$this->origin]));
    $far = [];
    foreach (H3SpatialHelper::h3GridDisk($this->origin, 3) as $cell) {
      if (!isset($ring2_set[$cell])) {
        $far[] = $cell;
        if (count($far) === 2) {
          break;
        }
      }
    }

    $existing_ring1 = $this->request($ring1[0], [
      'seed' => 4321,
      'urgency' => DistrictJobLedger::URGENCY_LOW,
    ]);
    $this->ledger->enqueue($existing_ring1);
    $existing_cold = $this->request($far[0], [
      'seed' => 8765,
      'urgency' => DistrictJobLedger::URGENCY_NORMAL,
    ]);
    $this->ledger->enqueue($existing_cold);

    $plan = $this->prefetch->plan($this->origin, 2, [], [
      $ring1[0] => $this->ledger->status(7, 'Forseti', 0, $ring1[0]),
      $far[0] => $this->ledger->status(7, 'Forseti', 0, $far[0]),
      $far[1] => NULL,
    ]);
    $entries = $this->entriesByCell($plan['entries']);
    self::assertArrayNotHasKey($far[1], $entries);

    $result = $this->prefetch->enqueuePlan($plan, [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED,
    ]);

    self::assertSame(0, $result['created']);
    self::assertSame(2, $result['updated']);
    self::assertSame(18, $result['skipped']);

    $updated_ring1 = $this->ledger->status(7, 'Forseti', 0, $ring1[0]);
    self::assertSame(DistrictJobLedger::URGENCY_IMMEDIATE, $updated_ring1['urgency']);
    self::assertSame(4321, (int) $updated_ring1['seed']);

    $updated_cold = $this->ledger->status(7, 'Forseti', 0, $far[0]);
    self::assertSame(DistrictJobLedger::URGENCY_LOW, $updated_cold['urgency']);
    self::assertSame(8765, (int) $updated_cold['seed']);
    self::assertNull($this->ledger->status(7, 'Forseti', 0, $far[1]));

    $created_ring2 = $this->ledger->status(7, 'Forseti', 0, $ring2[0]);
    self::assertNull($created_ring2);
  }

  public function testPinnedAuthoredCopyReadyRowResumesAndUpdatesUrgencyWithoutConflict(): void {
    $pinned = [
      'source_kind' => DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY,
      'source_version_id' => 'pub-version-42',
      'urgency' => DistrictJobLedger::URGENCY_LOW,
    ];
    $request = $this->request($this->origin, $pinned);
    $this->ledger->enqueue($request);
    $this->ledger->markRunning($request);
    $this->ledger->markReady($request, 'receipt-ready');
    $ready_row = $this->ledger->status(7, 'Forseti', 0, $this->origin);
    self::assertSame(DistrictJobLedger::STATUS_READY, $ready_row['status']);

    $far_cell = $this->farCell();
    $plan = $this->prefetch->plan($this->origin, 1, [], [$far_cell => 'pending']);
    $entries = $this->entriesByCell($plan['entries']);
    self::assertSame(DistrictPredictivePrefetchService::TIER_COLD, $entries[$far_cell]['tier']);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_UPDATE_URGENCY, $entries[$far_cell]['action']);

    // Seed the same pinned request at the far cold cell, untouched by the plan
    // read above (existing map is read-only).
    $far_request = $this->request($far_cell, $pinned);
    $this->ledger->enqueue($far_request);
    $far_row = $this->ledger->status(7, 'Forseti', 0, $far_cell);
    $plan = $this->prefetch->plan($this->origin, 1, [], [$far_cell => $far_row]);
    self::assertSame(DistrictPredictivePrefetchService::ACTION_UPDATE_URGENCY, $this->entriesByCell($plan['entries'])[$far_cell]['action']);

    $result = $this->prefetch->enqueuePlan($plan, $this->baseRequest());

    self::assertSame(0, $result['created']);
    self::assertSame(1, $result['updated']);
    $after = $this->ledger->status(7, 'Forseti', 0, $far_cell);
    self::assertSame(DistrictJobLedger::URGENCY_LOW, $after['urgency']);
    // Reconstruction retains the exact immutable source pin, so the hash is unchanged.
    self::assertSame($far_row['request_hash'], $after['request_hash']);
    self::assertSame($far_row['request_json'], $after['request_json']);
    self::assertSame(DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY, json_decode($after['request_json'], TRUE)['source_kind']);
    self::assertSame('pub-version-42', json_decode($after['request_json'], TRUE)['source_version_id']);

    // Pinned pending row in prefetch rings: resumed (recreated) without conflict.
    $pending_cell = $this->ring1()[0];
    $pending_request = $this->request($pending_cell, [
      'source_kind' => DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY,
      'source_version_id' => 'pub-version-99',
      'urgency' => DistrictJobLedger::URGENCY_LOW,
    ]);
    $this->ledger->enqueue($pending_request);
    $pending_row = $this->ledger->status(7, 'Forseti', 0, $pending_cell);
    $recreate = $this->prefetch->enqueuePlan(
      $this->prefetch->plan($this->origin, 1, [], []),
      $this->baseRequest(),
    );

    self::assertSame(0, $recreate['created']);
    self::assertSame(1, $recreate['updated']);
    $pending_after = $this->ledger->status(7, 'Forseti', 0, $pending_cell);
    self::assertSame(DistrictJobLedger::URGENCY_IMMEDIATE, $pending_after['urgency']);
    self::assertSame($pending_row['request_hash'], $pending_after['request_hash']);
    self::assertSame($pending_row['request_json'], $pending_after['request_json']);
    self::assertSame('pub-version-99', json_decode($pending_after['request_json'], TRUE)['source_version_id']);
  }

  public function testMalformedRequestJsonHardFailsOnReconciliation(): void {
    $request = $this->request($this->origin, [
      'source_kind' => DistrictJobLedger::SOURCE_KIND_AUTHORED_COPY,
      'source_version_id' => 'pub-version-42',
    ]);
    $this->ledger->enqueue($request);
    $row = $this->ledger->status(7, 'Forseti', 0, $this->origin);
    $this->database->update('dungeoncrawler_content_district_jobs')
      ->fields(['request_json' => '{"broken":'])
      ->condition('job_key', $row['job_key'])
      ->execute();
    $corrupt = $this->ledger->status(7, 'Forseti', 0, $this->origin);

    $this->expectException(\UnexpectedValueException::class);
    $this->prefetch->enqueuePlan(
      $this->prefetch->plan($this->origin, 1, [], [$this->origin => $corrupt]),
      $this->baseRequest(),
    );
  }

  /**
   * @return array<string, mixed>
   */
  private function baseRequest(): array {
    return [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED,
    ];
  }

  private function farCell(): string {
    $near = array_flip(array_merge(
      [$this->origin],
      H3SpatialHelper::h3GridDisk($this->origin, 1),
      H3SpatialHelper::h3GridDisk($this->origin, 2),
    ));
    foreach (H3SpatialHelper::h3GridDisk($this->origin, 3) as $cell) {
      if (!isset($near[$cell])) {
        return $cell;
      }
    }
    throw new \RuntimeException('far_cell_missing');
  }

  /**
   * @return list<string>
   */
  private function ring1(): array {
    return array_values(array_filter(
      H3SpatialHelper::h3GridDisk($this->origin, 1),
      fn(string $cell): bool => $cell !== $this->origin,
    ));
  }

  /**
   * @param array<string, mixed> $extra
   *
   * @return array<string, mixed>
   */
  private function request(string $cell, array $extra = []): array {
    return array_replace([
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED,
      'h3_r10' => $cell,
    ], $extra);
  }

  /**
   * @param list<array<string, mixed>> $entries
   *
   * @return array<string, array<string, mixed>>
   */
  private function entriesByCell(array $entries): array {
    $indexed = [];
    foreach ($entries as $entry) {
      $indexed[$entry['h3_r10']] = $entry;
    }
    return $indexed;
  }

}
