<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\ConnectionRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\RoomRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\RuntimeBootstrapService;
use Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * @group dungeoncrawler_content
 */
class RuntimeBootstrapServiceTest extends UnitTestCase {

  public function testBootstrapNormalizesGameStateWithTheResolvedLocation(): void {
    foreach ([FALSE, TRUE] as $trusted_copy) {
      $sync = $this->createMock(CampaignCharacterRuntimeSyncService::class);
      $sync->method('syncActiveRoomPlayerEntities')
        ->willReturnCallback(static fn(array $payload): array => $payload);
      $sync->method('syncDistrictActorProjection')
        ->willReturnCallback(static fn(array $payload): array => $payload);
      $graph = $this->createMock(RuntimeGraphAssemblerService::class);
      $graph->method('buildRuntimeGraph')->willReturnCallback(static fn($campaign, $dungeon, $payload) => $payload);
      $persistence = $this->createMock(DungeonPayloadStatePersistenceService::class);
      $persistence->expects(self::once())->method('mutateStateByRowId')
        ->willReturnCallback(function ($campaign, $row, $mutator) use ($trusted_copy): bool {
          $payload = $mutator(['district' => ['hexes' => []]]);
          self::assertSame('district-a', $payload['game_state']['encounter_context']['room_id']);
          if ($trusted_copy) {
            self::assertSame([], $payload['district']['hexes']);
          }
          throw new \RuntimeException('persistence reached');
        });
      $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
      $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
      $service = $this->getMockBuilder(RuntimeBootstrapService::class)
        ->setConstructorArgs([
          $this->createMock(Connection::class),
          $sync,
          $persistence,
          $graph,
          $this->createMock(CampaignRuntimeStateStore::class),
          $this->createMock(RoomRuntimeStateStore::class),
          $this->createMock(ConnectionRuntimeStateStore::class),
          $logger_factory,
        ])
        ->onlyMethods(['loadCampaign', 'loadRuntimeCharacterRow', 'loadAuthoritativeDungeonRowForBootstrap'])
        ->getMock();
      $context = $trusted_copy ? ['source_kind' => 'published_district_copy'] : [];
      $service->method('loadCampaign')->willReturn([
        'campaign_data' => json_encode(['init' => ['phase' => 'structural_ready', 'context' => $context]]),
      ]);
      $service->method('loadRuntimeCharacterRow')->willReturn(['instance_id' => 'hero']);
      $payload = $trusted_copy
        ? [
          'district' => [
            'district_id' => 'district-a',
            'hexes' => [
              ['objects' => [['instance_id' => 'hero', 'state' => ['entity_type' => 'player_character']]]],
            ],
          ],
        ]
        : [
          'active_room_id' => 'district-a',
          'entities' => [
            [
              'instance_id' => 'hero',
              'entity_type' => 'player_character',
              'placement' => ['room_id' => 'district-a'],
            ],
          ],
        ];
      $service->method('loadAuthoritativeDungeonRowForBootstrap')->willReturn([
        'id' => 1,
        'dungeon_id' => 'district-a',
        'dungeon_data' => json_encode($payload),
      ]);
      try {
        $service->ensureRuntimeReady(9, 1);
        self::fail('Expected runtime bootstrap to reach persistence.');
      }
      catch (\RuntimeException $exception) {
        self::assertSame('persistence reached', $exception->getMessage());
      }
    }
  }

  public function testFreshRuntimeStateIsNotTreatedAsActiveCombat(): void {
    $service = $this->getMockBuilder(RuntimeBootstrapService::class)
      ->disableOriginalConstructor()->onlyMethods([])->getMock();
    $normalize = new \ReflectionMethod(RuntimeBootstrapService::class, 'normalizeGameState');
    $fresh = $normalize->invoke($service, [], 'entry');
    self::assertSame('encounter', $fresh['phase']);
    self::assertSame(['mode' => 'room_scene', 'room_id' => 'entry'], $fresh['encounter_context']);
    $combat = $normalize->invoke($service, [
      'game_state' => ['phase' => 'encounter', 'encounter_id' => 42, 'encounter_context' => ['mode' => 'combat']],
    ], 'entry');
    self::assertSame('combat', $combat['encounter_context']['mode']);
    self::assertSame(42, $combat['encounter_id']);
  }

  public function testRuntimeRehydrationRejectsNativePlayerRelocation(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 9,
      'room_id' => 'actual',
      'layout_data' => '{"metadata":{"campaign_source":{"h3_normalization":"native_h3_level_space"}},"hexes":[]}',
    ])->execute();
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, location_ref TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 9, 'location_ref' => 'actual',
      'position_q' => 2, 'position_r' => 3, 'position_h3' => 'cell',
    ])->execute();
    $sync = new class($database, $this->createMock(FollowerSubsystemService::class)) extends CampaignCharacterRuntimeSyncService {
      protected function loadActivePlayerRecords(int $campaign_id): array {
        return [[
          'id' => 1, 'instance_id' => 'hero', 'location_ref' => 'actual',
          'position_q' => 2, 'position_r' => 3, 'position_h3' => 'cell',
        ]];
      }
    };
    $graph = $this->createMock(RuntimeGraphAssemblerService::class);
    $graph->method('buildRuntimeGraph')->willReturnCallback(static fn($campaign, $dungeon, $payload) => $payload);
    $game = $this->createMock(CampaignRuntimeStateStore::class);
    $game->method('loadGameState')->willReturn(['active_room_id' => 'stale']);
    $rooms = $this->createMock(RoomRuntimeStateStore::class);
    $rooms->method('loadRoomStates')->willReturn([]);
    $persistence = $this->createMock(DungeonPayloadStatePersistenceService::class);
    $persistence->expects(self::never())->method('mutateStateByRowId');
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = $this->getMockBuilder(RuntimeBootstrapService::class)
      ->setConstructorArgs([
        $database, $sync, $persistence, $graph, $game, $rooms,
        $this->createMock(ConnectionRuntimeStateStore::class), $logger_factory,
      ])
      ->onlyMethods(['loadCampaign', 'loadRuntimeCharacterRow', 'loadAuthoritativeDungeonRowForBootstrap'])
      ->getMock();
    $service->method('loadCampaign')->willReturn(['campaign_data' => '{"init":{"phase":"runtime_ready"}}']);
    $service->method('loadRuntimeCharacterRow')->willReturn(['instance_id' => 'hero']);
    $service->method('loadAuthoritativeDungeonRowForBootstrap')->willReturn([
      'dungeon_id' => 'dungeon',
      'dungeon_data' => '{"active_room_id":"stale"}',
    ]);
    try {
      $service->ensureRuntimeReady(9, 1);
      self::fail('Runtime rehydration must not relocate a native player.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('native actor hero', $exception->getMessage());
      self::assertStringContainsString('actual', $exception->getMessage());
      self::assertStringContainsString('stale', $exception->getMessage());
    }
    $stored = $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['location_ref', 'position_q', 'position_r', 'position_h3'])
      ->condition('id', 1)->execute()->fetchAssoc();
    self::assertSame(['actual', 2, 3, 'cell'], [
      $stored['location_ref'], (int) $stored['position_q'], (int) $stored['position_r'], $stored['position_h3'],
    ]);
  }

  public function testRuntimeRehydrationProtectsNativePlacementWithoutChangingInitialization(): void {
    foreach (['runtime_ready' => TRUE, 'structural_ready' => FALSE] as $phase => $preserve) {
      $sync = $this->createMock(CampaignCharacterRuntimeSyncService::class);
      $sync->expects(self::once())
        ->method('syncActiveRoomPlayerEntities')
        ->with(self::anything(), 9, 'hero', [], $preserve)
        ->willThrowException(new \RuntimeException('sync reached'));
      $graph = $this->createMock(RuntimeGraphAssemblerService::class);
      $graph->method('buildRuntimeGraph')->willReturnCallback(static fn($campaign, $dungeon, $payload) => $payload);
      $game = $this->createMock(CampaignRuntimeStateStore::class);
      $game->method('loadGameState')->willReturn(['active_room_id' => 'stale']);
      $rooms = $this->createMock(RoomRuntimeStateStore::class);
      $rooms->method('loadRoomStates')->willReturn([]);
      $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
      $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
      $service = $this->getMockBuilder(RuntimeBootstrapService::class)
        ->setConstructorArgs([
          $this->createMock(Connection::class),
          $sync,
          $this->createMock(DungeonPayloadStatePersistenceService::class),
          $graph,
          $game,
          $rooms,
          $this->createMock(ConnectionRuntimeStateStore::class),
          $logger_factory,
        ])
        ->onlyMethods(['loadCampaign', 'loadRuntimeCharacterRow', 'loadAuthoritativeDungeonRowForBootstrap'])
        ->getMock();
      $service->method('loadCampaign')->willReturn(['campaign_data' => json_encode(['init' => ['phase' => $phase]])]);
      $service->method('loadRuntimeCharacterRow')->willReturn(['instance_id' => 'hero']);
      $service->method('loadAuthoritativeDungeonRowForBootstrap')->willReturn([
        'dungeon_id' => 'dungeon',
        'dungeon_data' => '{"active_room_id":"stale"}',
      ]);
      try {
        $service->ensureRuntimeReady(9, 1);
        self::fail('Expected runtime hydration to reach the sync service.');
      }
      catch (\RuntimeException $exception) {
        self::assertSame('sync reached', $exception->getMessage());
      }
    }
  }

}
