<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Access\CampaignAccessCheck;
use Drupal\dungeoncrawler_content\Controller\CampaignEntityController;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Service\HazardService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\GameEventLogger;
use Symfony\Component\HttpFoundation\Request;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPredictivePrefetchService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-038b post-move district prefetch hook wiring.
 */
#[Group('dungeoncrawler_content')]
final class CampaignEntityControllerDistrictPrefetchTest extends UnitTestCase {

  public function testPostCommitHookEnqueuesPrefetchForPcMovesOnly(): void {
    $source = file_get_contents(__DIR__ . '/../../../../src/Controller/CampaignEntityController.php');
    self::assertIsString($source);
    $commit = strpos($source, "unset(\$move_transaction);");
    $hook = strpos($source, '$this->enqueueDistrictPrefetchAfterConfirmedPcMove(');
    self::assertIsInt($commit);
    self::assertIsInt($hook);
    self::assertGreaterThan($commit, $hook);
    self::assertStringNotContainsString('confirmedPlayerMovement', $source);

    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $ledger = new DistrictJobLedger($database, $lock);
    $prefetch = new DistrictPredictivePrefetchService($ledger);


    $path_r14 = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $origin = H3SpatialHelper::h3CellParent($path_r14, 10);
    $source_request = [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'crypt_profile',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED,
      'h3_r10' => $origin,
    ];
    $ledger->enqueue($source_request);
    $ledger->markRunning($source_request);
    $ledger->markReady($source_request, 'receipt-ready');

    $ring1 = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($origin, 1),
      static fn(string $cell): bool => $cell !== $origin,
    ));
    self::assertNull($ledger->status(7, 'Forseti', 0, $ring1[0]));

    $controller = (new \ReflectionClass(CampaignEntityController::class))
      ->newInstanceWithoutConstructor();
    $property = new \ReflectionProperty(CampaignEntityController::class, 'districtPredictivePrefetch');
    $property->setValue($controller, $prefetch);
    $method = new \ReflectionMethod(CampaignEntityController::class, 'enqueueDistrictPrefetchAfterConfirmedPcMove');

    $logs = [];
    $movement_log = static function (string $level, string $message) use (&$logs): void {
      $logs[] = [$level, $message];
    };
    $native = ['world_id' => 'Forseti', 'level_id' => 0];
    $authoritative = ['world_id' => 'Forseti', 'level_id' => 0];

    $method->invoke($controller, 7, 'npc', $path_r14, $path_r14, [$path_r14], $native, $authoritative, $movement_log);
    self::assertNull($ledger->status(7, 'Forseti', 0, $ring1[0]));

    $method->invoke($controller, 7, 'pc', $path_r14, $path_r14, [$path_r14], $native, $authoritative, $movement_log);
    $ring_row = $ledger->status(7, 'Forseti', 0, $ring1[0]);
    self::assertNull($ring_row);

    $vertical_target = H3SpatialHelper::latLngToH3Index(35.1, -80.1, 14);
    $vertical_origin = H3SpatialHelper::h3CellParent($vertical_target, 10);
    $vertical_request = [
      'campaign_id' => 7,
      'world_id' => 'Forseti',
      'level_id' => 2,
      'profile_id' => 'crypt_profile',
      'source_kind' => DistrictJobLedger::SOURCE_KIND_SHARED_GENERATED,
      'h3_r10' => $vertical_origin,
    ];
    $ledger->enqueue($vertical_request);
    $ledger->markRunning($vertical_request);
    $ledger->markReady($vertical_request, 'receipt-vertical-ready');
    $vertical_ring = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($vertical_origin, 1),
      static fn(string $cell): bool => $cell !== $vertical_origin,
    ));
    self::assertNull($ledger->status(7, 'Forseti', 2, $vertical_ring[0]));
    $method->invoke(
      $controller,
      7,
      'pc',
      $path_r14,
      $vertical_target,
      [$path_r14, $vertical_target],
      ['world_id' => 'Forseti', 'level_id' => 2],
      ['world_id' => 'Forseti', 'level_id' => 0],
      $movement_log,
    );
    self::assertSame(
      DistrictJobLedger::STATUS_PENDING,
      $ledger->status(7, 'Forseti', 2, $vertical_ring[0])['status'],
    );
    self::assertSame([], $logs);
  }


  public function testPlannerMapsGameplayDependenciesWithoutScopePreflight(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, instance_id TEXT, type TEXT, uid INTEGER, character_id INTEGER, position_world_id TEXT, position_level_id INTEGER, position_h3 TEXT, state_data TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER)');
    $origin = strtolower(H3SpatialHelper::latLngToH3Index(29.65, -82.32, 14));
    $target = strtolower(H3SpatialHelper::latLngToH3Index(29.75, -82.42, 14));
    $database->insert('dc_campaign_characters')->fields([
      'campaign_id' => 7,
      'instance_id' => 'actor-1',
      'type' => 'pc',
      'uid' => 5,
      'character_id' => 11,
      'position_world_id' => 'floran',
      'position_level_id' => 2,
      'position_h3' => $origin,
      'state_data' => '{}',
      'updated' => 1,
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 7,
      'dungeon_id' => 'dungeon-home',
      'world_id' => 'floran',
      'level_id' => 2,
      'map_context_id' => 'context-a',
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'dungeon-home',
      'room_id' => 'room-home',
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'h3_index' => $origin,
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($origin, 11),
      'source_q' => 0,
      'source_r' => 0,
    ])->execute();

    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container->set('logger.factory', $logger_factory);
    \Drupal::setContainer($container);

    try {
      $account = $this->createMock(AccountInterface::class);
      $account->method('id')->willReturn(5);
      $account->method('hasPermission')->willReturn(TRUE);
      $access_check = $this->createMock(CampaignAccessCheck::class);
      $access_check->method('access')->willReturn(AccessResult::allowed());
      $runtime = $this->createMock(CampaignRuntimeStateStore::class);
      $runtime->method('loadGameState')->willReturn(['phase' => 'exploration']);
      $movement = $this->createMock(NativeHexMovementService::class);

      $controller = new CampaignEntityController(
        $database,
        $access_check,
        $this->createMock(CampaignAuthorizationService::class),
        $this->createMock(HazardService::class),
        $runtime,
        $account,
        $movement,
        $this->createMock(RoomStateService::class),
      );
      $scope_property = new \ReflectionProperty(CampaignEntityController::class, 'nativeScope');
      $cases = [
        'loading' => [202, 'district_loading', TRUE, 2],
        'generating' => [202, 'district_generating', TRUE, 2],
        'failed' => [202, 'district_failed', TRUE, NULL],
        'blocked' => [409, 'district_blocked', FALSE, NULL],
        'missing' => [404, 'district_missing', FALSE, NULL],
      ];
      foreach ($cases as $status => [$http, $code, $retryable, $retry_after]) {
        $envelope = [
          'status' => $status,
          'h3' => $target,
          'h3_r10' => H3SpatialHelper::h3CellParent($target, 10),
          'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($target, 11),
          'world_id' => 'floran',
          'level_id' => 2,
          'retryable' => $retryable,
          'retryAfter' => $retry_after,
          'message' => 'destination ' . $status,
        ];
        if (in_array($status, ['loading', 'generating'], TRUE)) {
          $envelope['retryCursor'] = ['h3' => $target, 'districtId' => $envelope['h3_r10'], 'retryAfter' => 2];
        }
        $scope = $this->createMock(NativeH3ScopeService::class);
        $scope->expects(self::never())->method('resolveTargetH3District');
        $scope->expects(self::never())->method('materializeTargetDistrict');
        $scope_property->setValue($controller, $scope);
        $movement = $this->createMock(NativeHexMovementService::class);
        $movement->expects(self::once())->method('planMove')->willReturn([
          'error' => 'destination ' . $status,
          'code' => $code,
          'retryable' => $retryable,
          'retryAfter' => $retry_after ?? ($status === 'failed' ? 2 : NULL),
          ...(in_array($status, ['loading', 'generating'], TRUE) ? ['retryCursor' => $envelope['retryCursor']] : []),
          'district' => $envelope,
        ]);
        (new \ReflectionProperty(CampaignEntityController::class, 'nativeMovement'))->setValue($controller, $movement);

        $request = Request::create(
          '/api/campaign/7/entity/actor-1/move',
          'POST',
          [],
          [],
          [],
          ['CONTENT_TYPE' => 'application/json'],
          json_encode(['moveId' => 'move-1', 'actorId' => 'actor-1', 'targetH3' => $target, 'path' => [$target]], JSON_THROW_ON_ERROR),
        );
        $response = $controller->moveEntity(7, 'actor-1', $request);
        self::assertSame($http, $response->getStatusCode(), $status);
        $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($payload['success'], $status);
        self::assertSame($code, $payload['code'], $status);
        self::assertSame($envelope, $payload['district'], $status);
        if (in_array($status, ['loading', 'generating'], TRUE)) {
          self::assertSame(2, $payload['retryAfter']);
          self::assertSame($envelope['retryCursor'], $payload['retryCursor']);
          self::assertSame('2', $response->headers->get('Retry-After'));
        }
        if ($status === 'failed') {
          self::assertSame(2, $payload['retryAfter']);
          self::assertSame('2', $response->headers->get('Retry-After'));
        }
        if (in_array($status, ['blocked', 'missing'], TRUE)) {
          self::assertNull($response->headers->get('Retry-After'));
        }
        if ($status !== 'loading') {
          self::assertSame('destination ' . $status, $payload['error'], $status);
        }
      }

      $ready_envelope = [
        'status' => 'ready',
        'h3' => $target,
        'h3_r10' => H3SpatialHelper::h3CellParent($target, 10),
        'world_id' => 'floran',
        'level_id' => 2,
        'retryable' => FALSE,
        'retryAfter' => NULL,
      ];
      $scope = $this->createMock(NativeH3ScopeService::class);
      $scope->expects(self::never())->method('resolveTargetH3District');
      $scope->expects(self::never())->method('materializeTargetDistrict');
      $scope_property->setValue($controller, $scope);
      $movement = $this->createMock(NativeHexMovementService::class);
      $movement->expects(self::once())->method('planMove')->willReturn([
        'error' => 'The destination hex is not available in the published gameplay scope.',
        'code' => 'destination_not_indexed',
      ]);
      (new \ReflectionProperty(CampaignEntityController::class, 'nativeMovement'))->setValue($controller, $movement);
      $request = Request::create(
        '/api/campaign/7/entity/actor-1/move',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode(['moveId' => 'move-2', 'actorId' => 'actor-1', 'targetH3' => $target, 'path' => [$target]], JSON_THROW_ON_ERROR),
      );
      $response = $controller->moveEntity(7, 'actor-1', $request);
      self::assertSame(422, $response->getStatusCode());
      self::assertSame('destination_not_indexed', json_decode((string) $response->getContent(), TRUE)['code']);
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

  public function testGenerateRequiresAcknowledgmentAndQueuesOnlyApprovedDestination(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    [$controller, $origin] = $this->buildMoveController($database, '', 'missing');
    $database->update('dc_campaign_characters')->fields(['position_level_id' => 0])->execute();
    $database->update('dc_campaign_maps')->fields(['level_id' => 0])->execute();
    $database->query('CREATE TABLE {dungeoncrawler_content_district_jobs} (job_key TEXT PRIMARY KEY, campaign_id INTEGER NOT NULL, world_id TEXT NOT NULL, level_id INTEGER NOT NULL, h3_r8 TEXT NOT NULL, h3_r10 TEXT NOT NULL, profile_id TEXT NOT NULL, source_kind TEXT NOT NULL, seed INTEGER NOT NULL, urgency TEXT NOT NULL, request_hash TEXT NOT NULL, request_json TEXT NOT NULL, status TEXT NOT NULL, readiness_status TEXT NOT NULL, stage TEXT, receipt_ref TEXT, last_error TEXT, attempts INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL)');
    $items = [];
    $queue = $this->createMock(\Drupal\Core\Queue\QueueInterface::class);
    $queue->method('createItem')->willReturnCallback(static function ($item) use (&$items): int { $items[] = $item; return count($items); });
    $queues = $this->createMock(\Drupal\Core\Queue\QueueFactory::class);
    $queues->method('get')->willReturn($queue);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $generator = new \Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue(
      $database, $queues, $lock,
      $this->createMock(\Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisionerInterface::class),
    );
    (new \ReflectionProperty(CampaignEntityController::class, 'forestCaveDistrictQueue'))->setValue($controller, $generator);
    $r10 = H3SpatialHelper::h3CellParent($origin, 10);
    $scope = $this->createMock(NativeH3ScopeService::class);
    $resolves = 0;
    $scope->method('resolveTargetH3DistrictForActor')->willReturnCallback(
      static function () use (&$resolves, $r10): array {
        $resolves++;
        return match ($resolves) {
          1 => ['status' => 'not_applicable'],
          2 => ['status' => 'missing', 'generation_required' => TRUE, 'h3_r10' => $r10],
          3 => ['status' => 'loading', 'h3_r10' => $r10, 'retryAfter' => 2],
          4 => [
            'status' => 'loading',
            'source_mode' => 'generated',
            'generation_path' => 'district_editor',
            'generation_required' => TRUE,
            'h3_r10' => $r10,
            'retryAfter' => 2,
          ],
          5 => throw new \Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException(\Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException::MESSAGE),
          6 => [
            'status' => 'failed',
            'source_mode' => 'generated',
            'generation_path' => 'forest_level0',
            'generation_required' => FALSE,
            'retryable' => TRUE,
            'h3_r10' => $r10,
            'retryAfter' => 2,
          ],
          7 => [
            'status' => 'loading',
            'source_mode' => 'generated',
            'generation_path' => 'forest_level0',
            'generation_required' => FALSE,
            'h3_r10' => $r10,
            'retryAfter' => 2,
          ],
          8 => [
            'status' => 'ready',
            'h3_r10' => $r10,
            'targetH3' => $r10,
          ],
          default => throw new \Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException(\Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException::MESSAGE),
        };
      },
    );
    (new \ReflectionProperty(CampaignEntityController::class, 'nativeScope'))->setValue($controller, $scope);
    $request = static fn(array $body): Request => Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    self::assertSame(400, $controller->generateDistrict($request(['targetH3' => $origin]), 7, 'actor-1')->getStatusCode());
    self::assertSame(400, $controller->generateDistrict($request(['targetH3' => $origin, 'acknowledge' => 'true']), 7, 'actor-1')->getStatusCode());
    self::assertSame(409, $controller->generateDistrict($request(['targetH3' => $origin, 'acknowledge' => TRUE]), 7, 'actor-1')->getStatusCode());
    self::assertCount(0, $items);
    $response = $controller->generateDistrict($request(['targetH3' => $r10, 'acknowledge' => TRUE]), 7, 'actor-1');
    self::assertSame(202, $response->getStatusCode());
    self::assertSame('loading', json_decode($response->getContent(), TRUE)['district']['status']);
    self::assertCount(1, $items);
    self::assertSame($r10, $items[0]['request']['district_h3']);
    self::assertSame(0, $items[0]['request']['level_id']);
    $repeat = $controller->generateDistrict($request(['targetH3' => $r10, 'acknowledge' => TRUE]), 7, 'actor-1');
    self::assertSame(202, $repeat->getStatusCode());
    self::assertTrue(json_decode($repeat->getContent(), TRUE)['queued'] ?? FALSE);
    self::assertCount(1, $items);
    $busy = $controller->generateDistrict($request(['targetH3' => $r10, 'acknowledge' => TRUE]), 7, 'actor-1');
    self::assertSame(202, $busy->getStatusCode());
    $busy_payload = json_decode($busy->getContent(), TRUE);
    self::assertTrue($busy_payload['success'] ?? FALSE);
    self::assertSame(\Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException::MESSAGE, $busy_payload['message'] ?? NULL);
    self::assertCount(1, $items);
    $database->update('dungeoncrawler_content_district_jobs')
      ->fields(['status' => 'failed', 'readiness_status' => 'failed', 'last_error' => 'generation failed'])
      ->condition('campaign_id', 7)
      ->condition('h3_r10', $r10)
      ->execute();
    $retry = $controller->generateDistrict($request(['targetH3' => $r10, 'acknowledge' => TRUE]), 7, 'actor-1');
    self::assertSame(202, $retry->getStatusCode());
    $retry_payload = json_decode($retry->getContent(), TRUE);
    self::assertTrue($retry_payload['retried'] ?? FALSE);
    self::assertSame('loading', $retry_payload['district']['status'] ?? NULL);
    self::assertCount(2, $items);
    $already_ready = $controller->generateDistrict($request(['targetH3' => $r10, 'acknowledge' => TRUE]), 7, 'actor-1');
    self::assertSame(202, $already_ready->getStatusCode());
    $already_ready_payload = json_decode($already_ready->getContent(), TRUE);
    self::assertTrue($already_ready_payload['success'] ?? FALSE);
    self::assertFalse($already_ready_payload['queued'] ?? TRUE);
    self::assertSame('ready', $already_ready_payload['district']['status'] ?? NULL);
    self::assertCount(2, $items);
  }

  private function buildMoveController(SqliteConnection $database, string $target, string $status): array {
    $origin = strtolower(H3SpatialHelper::latLngToH3Index(29.65, -82.32, 14));
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, instance_id TEXT, type TEXT, uid INTEGER, character_id INTEGER, position_world_id TEXT, position_level_id INTEGER, position_h3 TEXT, state_data TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_connections} (id INTEGER PRIMARY KEY AUTOINCREMENT, world_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, state TEXT, is_passable INTEGER)');
    $database->insert('dc_campaign_characters')->fields([
      'campaign_id' => 7,
      'instance_id' => 'actor-1',
      'type' => 'pc',
      'uid' => 5,
      'character_id' => 11,
      'position_world_id' => 'floran',
      'position_level_id' => 2,
      'position_h3' => $origin,
      'state_data' => '{}',
      'updated' => 1,
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 7,
      'dungeon_id' => 'dungeon-home',
      'world_id' => 'floran',
      'level_id' => 2,
      'map_context_id' => 'context-a',
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'dungeon-home',
      'room_id' => 'room-home',
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'h3_index' => $origin,
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($origin, 11),
      'source_q' => 0,
      'source_r' => 0,
    ])->execute();

    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('hasPermission')->willReturn(TRUE);
    $access_check = $this->createMock(CampaignAccessCheck::class);
    $access_check->method('access')->willReturn(AccessResult::allowed());
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn(['phase' => 'exploration']);
    $event_logger = $this->createMock(GameEventLogger::class);
    $event_logger->method('findCommittedEvent')->willReturn(NULL);
    $event_logger->method('logCommittedEvent')->willReturn([
      'id' => 1,
      'data' => ['state_revision' => 2],
    ]);
    $controller = new CampaignEntityController(
      $database,
      $access_check,
      $this->createMock(CampaignAuthorizationService::class),
      $this->createMock(HazardService::class),
      $runtime,
      $account,
      $this->createMock(NativeHexMovementService::class),
      $this->createMock(RoomStateService::class),
      gameEventLogger: $event_logger,
    );
    return [$controller, $origin];
  }

  public function testPlannerRetryableFailureReturnsAcceptedDependency(): void {
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container->set('logger.factory', $logger_factory);
    \Drupal::setContainer($container);
    try {
      $options = ['database' => ':memory:'];
      $database = new SqliteConnection(SqliteConnection::open($options), $options);
      $target = strtolower(H3SpatialHelper::latLngToH3Index(29.75, -82.42, 14));
      [$controller] = $this->buildMoveController($database, $target, 'ready');

      $events = [];
      $scope = $this->createMock(NativeH3ScopeService::class);
      $scope->expects(self::never())->method('resolveTargetH3District');
      $scope->expects(self::never())->method('materializeTargetDistrict');
      (new \ReflectionProperty(CampaignEntityController::class, 'nativeScope'))->setValue($controller, $scope);
      $movement = $this->createMock(NativeHexMovementService::class);
      $movement->expects(self::once())->method('planMove')->willReturnCallback(static function () use (&$events): array {
        $events[] = 'plan';
        return [
          'error' => 'The destination district is loading. Try this move again shortly.',
          'code' => 'district_loading',
          'retryable' => TRUE,
          'retryAfter' => 4,
          'retryCursor' => 'cursor-9',
          'district' => ['status' => 'loading', 'retryAfter' => 4],
        ];
      });
      (new \ReflectionProperty(CampaignEntityController::class, 'nativeMovement'))->setValue($controller, $movement);
      $request = Request::create(
        '/api/campaign/7/entity/actor-1/move', 'POST', [], [], [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode(['moveId' => 'move-p', 'actorId' => 'actor-1', 'targetH3' => $target, 'path' => [$target]], JSON_THROW_ON_ERROR),
      );
      $response = $controller->moveEntity(7, 'actor-1', $request);
      self::assertSame(['plan'], $events);
      self::assertSame(202, $response->getStatusCode());
      self::assertSame('4', $response->headers->get('Retry-After'));
      $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      self::assertSame('district_loading', $payload['code']);
      self::assertTrue($payload['retryable']);
      self::assertSame(4, $payload['retryAfter']);
      self::assertSame('cursor-9', $payload['retryCursor']);
      // Planner rejection must not persist a move or enqueue prefetch jobs.
      $row = $database->select('dc_campaign_characters', 'c')->fields('c', ['position_h3', 'updated'])->execute()->fetchAssoc();
      self::assertSame(1, (int) $row['updated']);
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

  public function testSuccessfulMoveReturnsDestinationMapIdentityForScopeRefresh(): void {
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container->set('logger.factory', $logger_factory);
    \Drupal::setContainer($container);
    try {
      $options = ['database' => ':memory:'];
      $database = new SqliteConnection(SqliteConnection::open($options), $options);
      [$controller, $origin] = $this->buildMoveController($database, '', 'ready');
      $target = strtolower(H3SpatialHelper::latLngToH3Index(29.66, -82.31, 14));
      $scope = $this->createMock(NativeH3ScopeService::class);
      $scope->expects(self::never())->method('resolveTargetH3District')->willReturn([
        'status' => 'loading',
        'h3' => $target,
        'h3_r10' => H3SpatialHelper::h3CellParent($target, 10),
        'world_id' => 'floran',
        'level_id' => 2,
      ]);
      $scope->expects(self::never())->method('materializeTargetDistrict');
      (new \ReflectionProperty(CampaignEntityController::class, 'nativeScope'))->setValue($controller, $scope);
      $movement = $this->createMock(NativeHexMovementService::class);
      $movement->method('planMove')->willReturn([
        'path' => [],
        'h3_path' => [['h3_index_res14' => $target]],
        'destination' => [
          'dungeon_id' => 'dungeon-neighbor',
          'room_id' => 'room-neighbor',
          'h3_index_res14' => $target,
          'world_id' => 'floran',
          'level_id' => 2,
          'passable' => TRUE,
        ],
        'stage_timings_ms' => [],
      ]);
      (new \ReflectionProperty(CampaignEntityController::class, 'nativeMovement'))->setValue($controller, $movement);
      $request = Request::create(
        '/api/campaign/7/entity/actor-1/move',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode(['moveId' => 'move-map', 'actorId' => 'actor-1', 'targetH3' => $target, 'path' => [$target]], JSON_THROW_ON_ERROR),
      );

      $response = $controller->moveEntity(7, 'actor-1', $request);
      $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      self::assertSame(200, $response->getStatusCode());
      self::assertSame('dungeon-neighbor', $payload['data']['mapId']);
      self::assertSame(H3SpatialHelper::h3CellParent($target, 10), $payload['data']['districtR10']);
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

  public function testMoveUsesPlannerForNotApplicableAndUnindexedTargets(): void {
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container->set('logger.factory', $logger_factory);
    \Drupal::setContainer($container);
    try {
      $options = ['database' => ':memory:'];
      $database = new SqliteConnection(SqliteConnection::open($options), $options);
      $target = strtolower(H3SpatialHelper::latLngToH3Index(29.75, -82.42, 14));
      [$controller] = $this->buildMoveController($database, $target, 'ready');
      $scope_property = new \ReflectionProperty(CampaignEntityController::class, 'nativeScope');
      foreach ([
        ['vertical' => FALSE, 'expected' => 'district_not_applicable'],
        ['vertical' => TRUE, 'expected' => 'district_not_applicable_vertical'],
      ] as $case) {
        $scope = $this->createMock(NativeH3ScopeService::class);
        $scope->expects(self::never())->method('resolveTargetH3District');
        $scope->expects(self::never())->method('materializeTargetDistrict');
        $scope_property->setValue($controller, $scope);
        $movement = $this->createMock(NativeHexMovementService::class);
        $movement->expects(self::once())->method('planMove')->willReturn([
          'error' => 'The destination is outside the active neighborhood.',
          'code' => $case['expected'],
          'retryable' => FALSE,
          'district' => [
            'status' => 'not_applicable',
            'vertical' => $case['vertical'],
            'is_vertical' => $case['vertical'],
          ],
        ]);
        (new \ReflectionProperty(CampaignEntityController::class, 'nativeMovement'))->setValue($controller, $movement);
        $request = Request::create(
          '/api/campaign/7/entity/actor-1/move', 'POST', [], [], [],
          ['CONTENT_TYPE' => 'application/json'],
          json_encode(['moveId' => 'move-na', 'actorId' => 'actor-1', 'targetH3' => $target, 'path' => [$target]], JSON_THROW_ON_ERROR),
        );
        $response = $controller->moveEntity(7, 'actor-1', $request);
        self::assertSame(409, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
        self::assertSame($case['expected'], $payload['code']);
        self::assertFalse($payload['retryable']);
      }

      $scope = $this->createMock(NativeH3ScopeService::class);
      $scope->expects(self::never())->method('resolveTargetH3District');
      $scope->expects(self::never())->method('materializeTargetDistrict');
      $scope_property->setValue($controller, $scope);
      $movement = $this->createMock(NativeHexMovementService::class);
      $movement->expects(self::once())->method('planMove')->willReturn(['error' => 'The destination hex is not available in the published gameplay scope.', 'code' => 'destination_not_indexed']);
      (new \ReflectionProperty(CampaignEntityController::class, 'nativeMovement'))->setValue($controller, $movement);
      $request = Request::create(
        '/api/campaign/7/entity/actor-1/move', 'POST', [], [], [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode(['moveId' => 'move-mf', 'actorId' => 'actor-1', 'targetH3' => $target, 'path' => [$target]], JSON_THROW_ON_ERROR),
      );
      $response = $controller->moveEntity(7, 'actor-1', $request);
      self::assertSame(422, $response->getStatusCode());
      self::assertSame('destination_not_indexed', json_decode((string) $response->getContent(), TRUE)['code']);
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

  public function testMoveTargetsNeverComeFromRequestUrlOtherThanActorIdentity(): void {
    $source = file_get_contents(__DIR__ . '/../../../../src/Controller/CampaignEntityController.php');
    self::assertIsString($source);
    // Actor identity is bound by the route parameter and must equal actorId.
    self::assertStringContainsString("trim((string) \$data['actorId']) !== \$instance_id", $source);
    // The request URL never selects the district/map: world, level and hex
    // come from the persisted actor row, not from request input.
    self::assertStringNotContainsString("\$request->query->get('dungeon", $source);
    self::assertStringNotContainsString("\$request->query->get('world", $source);
    self::assertStringNotContainsString("\$request->query->get('level", $source);
    self::assertStringNotContainsString("\$data['dungeonId']", $source);
    self::assertStringNotContainsString("\$data['worldId']", $source);
    self::assertStringNotContainsString("\$data['levelId']", $source);
    // Unexpected keys in the H3 move payload are rejected outright.
    self::assertStringContainsString("\$unexpected_keys = array_values(array_diff(array_keys(\$data), \$expected_keys));", $source);
  }
}
