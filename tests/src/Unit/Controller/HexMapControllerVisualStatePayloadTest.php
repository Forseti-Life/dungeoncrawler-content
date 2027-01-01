<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Controller\HexMapController;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\ActorStateService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\DungeonSnapshotRefresherService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\GraphVersionService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\ItemStateService;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\NavigationRuntimeService;
use Drupal\dungeoncrawler_content\Service\NavigationService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Support\H3ScopeBudget;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Unit tests for HexMapController visual-state payload projection.
 *
 * @group dungeoncrawler_content
 * @group hexmap
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Controller\HexMapController
 */
class HexMapControllerVisualStatePayloadTest extends UnitTestCase {

  public function testPublishedRoomDoesNotInjectTemplateNpcDuplicates(): void {
    foreach (['published_dungeon', 'published_room'] as $kind) {
      $controller = $this->getMockBuilder(HexMapController::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['loadRoomContentsData'])
        ->getMock();
      $controller->method('loadRoomContentsData')->willReturn([
        '_source' => ['kind' => $kind],
        'npcs' => [['content_id' => 'tavern_keeper', 'position' => ['q' => 1, 'r' => 0]]],
      ]);
      $payload = ['active_room_id' => 'room', 'entities' => []];
      foreach (['injectRoomBarkeepEntity', 'injectRoomNpcEntities'] as $method) {
        $result = (new \ReflectionMethod($controller, $method))->invoke($controller, $payload, ['campaign_id' => 7]);
        self::assertSame($payload, $result);
      }
    }
  }

  /**
   * Native scope uses the authorized actor and rejects another requested room.
   */
  public function testNativeLaunchScopeUsesActorAuthority(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, type TEXT, is_active INTEGER, location_type TEXT, location_ref TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT, source_q INTEGER, source_r INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 8,
      'campaign_id' => 7,
      'type' => 'pc',
      'is_active' => 1,
      'location_type' => 'room',
      'location_ref' => 'room',
      'position_h3' => '8e754e64b8ae8df',
      'position_world_id' => 'world-a',
      'position_level_id' => 0,
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 7,
      'dungeon_id' => 'map',
      'world_id' => 'world-a',
      'level_id' => 0,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'map',
      'room_id' => 'room',
      'h3_index' => '8e754e64b8ae8df',
      'h3_resolution' => 14,
      'cell_role' => 'room_hex',
      'source_q' => 2,
      'source_r' => 3,
    ])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 7,
      'room_id' => 'room',
      'layout_data' => '{"metadata":{"campaign_source":{"h3_normalization":"native_h3_level_space"}}}',
    ])->execute();
    $scope = ['room_id' => 'room', 'q' => 2, 'r' => 3];
    $scope_service = $this->createMock(NativeH3ScopeService::class);
    $scope_service->expects($this->exactly(2))->method('forActor')
      ->with(7, 'map', 8, 9, 14, $this->isInstanceOf(H3ScopeBudget::class), TRUE, FALSE, FALSE)
      ->willReturn($scope);
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(9);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['currentUser', 'nativeH3ScopeService'])
      ->getMock();
    $controller->method('currentUser')->willReturn($account);
    $controller->method('nativeH3ScopeService')->willReturn($scope_service);
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    $method = new \ReflectionMethod($controller, 'resolveNativeLaunchScope');
    $this->assertSame($scope, $method->invoke($controller, 7, 'map', 8, 'room', ''));
    $this->expectException(AccessDeniedHttpException::class);
    $method->invoke($controller, 7, 'map', 8, 'other-room', 'other-room');
  }

  public function testOversizedNativeVisualStateReturnsBudgetFailureWithoutPartialPayload(): void {
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['buildLaunchContextFromRequest', 'buildHexmapStateBundle', 'buildVisualStatePayload'])
      ->getMock();
    $controller->method('buildLaunchContextFromRequest')->willReturn([
      'campaign_id' => 7,
      'map_id' => 'district',
    ]);
    $controller->method('buildHexmapStateBundle')->willReturn([
      'launch_context' => ['campaign_id' => 7, 'map_id' => 'district'],
    ]);
    $controller->method('buildVisualStatePayload')->willReturn([
      'success' => TRUE,
      'map_visual_state' => ['map_meta' => ['h3_scope' => ['h3_chunk_res11' => 'chunk']]],
      'oversized_map_data' => str_repeat('<', intdiv(H3ScopeBudget::MAX_OUTPUT_BYTES, 2)),
    ]);

    $response = $controller->visualState();
    $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);

    $this->assertSame(422, $response->getStatusCode());
    $this->assertSame('h3_scope_budget_exceeded', $payload['error']);
    $this->assertArrayNotHasKey('map_visual_state', $payload);
  }

  /**
   * Only actor scope metadata, not internal indexed cells, reaches the client.
   */
  public function testBootstrapOmitsInternalH3Cells(): void {
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($controller, 'buildClientBootstrapMapVisualState');
    $result = $method->invoke($controller, [
      'map_meta' => [
        'active_room_id' => 'room',
        'h3_scope' => [
          'h3_index_res14' => 'fine',
          'dungeon_id' => 'dungeon-a',
          'room_id' => 'room',
          'world_id' => 'world-a',
          'level_id' => -1,
          'h3_chunk_res11' => 'chunk',
          'chunks' => ['chunk'],
          'display_resolution' => 9,
          'cells_by_room' => ['secret-room' => ['secret-cell']],
        ],
      ],
      'topology' => ['rooms' => ['room' => ['room_id' => 'room']]],
    ]);
    $this->assertSame([
      'h3_index_res14' => 'fine',
      'dungeon_id' => 'dungeon-a',
      'room_id' => 'room',
      'world_id' => 'world-a',
      'level_id' => -1,
      'h3_chunk_res11' => 'chunk',
      'chunks' => ['chunk'],
      'display_resolution' => 9,
    ], $result['map_meta']['h3_scope']);
  }

  /**
   * Native bootstrap preserves neighboring rooms while trimming boundaries.
   */
  public function testNativeBootstrapPreservesScopedRoomsAndActors(): void {
    $cell_a = '8e754e64992d6df';
    $cell_b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($cell_a, 1, 0);
    $cell_outside = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($cell_a, 2, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $visual_method = new \ReflectionMethod($controller, 'buildClientBootstrapMapVisualState');
    $visual = $visual_method->invoke($controller, [
      'map_meta' => [
        'active_room_id' => 'active',
        'h3_scope' => ['h3_index_res14' => $cell_a, 'h3_chunk_res11' => 'chunk', 'chunks' => ['chunk']],
      ],
      'topology' => [
        'rooms' => [
          'active' => ['room_id' => 'active', 'metadata' => $marker, 'hexes' => [['hex_id' => $cell_a]]],
          'neighbor' => ['room_id' => 'neighbor', 'metadata' => $marker, 'hexes' => [['hex_id' => $cell_b]]],
          'boundary' => ['room_id' => 'boundary', 'metadata' => $marker, 'hexes' => []],
          'outside' => ['room_id' => 'outside', 'metadata' => $marker, 'hexes' => []],
        ],
        'connections' => [
          ['connection_id' => 'in-scope', 'from_room_id' => 'active', 'to_room_id' => 'boundary', 'from_hex_id' => $cell_a, 'to_hex_id' => $cell_outside],
          ['connection_id' => 'out-of-scope', 'from_room_id' => 'active', 'to_room_id' => 'outside', 'from_hex_id' => $cell_outside, 'to_hex_id' => $cell_outside],
        ],
      ],
      'visibility' => [
        'discovered_room_ids' => ['active', 'neighbor', 'boundary'],
        'visible_hex_ids_by_room' => ['active' => [$cell_a], 'neighbor' => [$cell_b]],
        'room_states' => ['active' => ['explored' => TRUE], 'neighbor' => ['explored' => TRUE]],
      ],
      'occupants' => [
        'party' => [
          ['occupant_id' => 'actor-a', 'room_id' => 'active'],
          ['occupant_id' => 'actor-b', 'room_id' => 'neighbor'],
        ],
        'entities' => [
          ['occupant_id' => 'actor-boundary', 'room_id' => 'boundary'],
        ],
      ],
      'actor_roster' => [
        'entries' => [
          ['runtime_instance_id' => 'actor-a', 'room_id' => 'active'],
          ['runtime_instance_id' => 'actor-b', 'room_id' => 'neighbor'],
          ['runtime_instance_id' => 'actor-boundary', 'room_id' => 'boundary'],
        ],
      ],
      'presentation' => ['object_definitions' => []],
    ]);

    $this->assertSame(['active', 'neighbor', 'boundary'], array_keys($visual['topology']['rooms']));
    $this->assertSame([$cell_b], array_column($visual['topology']['rooms']['neighbor']['hexes'], 'hex_id'));
    $this->assertArrayNotHasKey('hexes', $visual['topology']['rooms']['boundary']);
    $this->assertSame(['in-scope'], array_column($visual['topology']['connections'], 'connection_id'));
    $this->assertSame(['actor-a', 'actor-b'], array_column($visual['occupants']['party'], 'occupant_id'));
    $this->assertSame(['actor-a', 'actor-b'], array_column($visual['actor_roster']['entries'], 'runtime_instance_id'));

    $dungeon_method = new \ReflectionMethod($controller, 'buildClientBootstrapDungeonPayload');
    $dungeon = $dungeon_method->invoke($controller, [
      'active_room_id' => 'active',
      'rooms' => [
        'active' => ['room_id' => 'active', 'metadata' => $marker, 'hexes' => [['h3_index_res14' => $cell_a]]],
        'neighbor' => ['room_id' => 'neighbor', 'metadata' => $marker, 'hexes' => [['h3_index_res14' => $cell_b]]],
        'boundary' => ['room_id' => 'boundary', 'metadata' => $marker, 'hexes' => []],
      ],
      'connections' => [
        ['connection_id' => 'in-scope', 'from_room_id' => 'active', 'to_room_id' => 'boundary', 'from_h3_index_res14' => $cell_a, 'to_h3_index_res14' => $cell_outside],
      ],
      'entities' => [
        ['instance_id' => 'actor-a', 'placement' => ['room_id' => 'active']],
        ['instance_id' => 'actor-b', 'placement' => ['room_id' => 'neighbor']],
        ['instance_id' => 'actor-boundary', 'placement' => ['room_id' => 'boundary']],
      ],
    ]);
    $this->assertSame(['actor-a', 'actor-b'], array_column($dungeon['entities'], 'instance_id'));
    $this->assertSame(['in-scope'], array_column($dungeon['connections'], 'connection_id'));
  }

  /**
   * Chunk annotations come from the scoped room's indexed native cells.
   */
  public function testNativeChunkAnnotationsUseScopedRoomAndCell(): void {
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($controller, 'annotateNativeH3Chunks');
    $cell = '8e754e64992d6df';
    $state = [
      'topology' => [
        'rooms' => [
          'room' => ['hexes' => [['hex_id' => $cell], ['hex_id' => 'cell-b']]],
          'other' => ['hexes' => [['hex_id' => $cell]]],
        ],
      ],
    ];
    $scope = ['display_resolution' => 14, 'cells_by_room' => ['room' => [$cell => '12:-7:3:-4']]];
    $result = $method->invoke($controller, $state, $scope);
    $this->assertSame(H3SpatialHelper::h3CellCenterIndex($cell, 11), $result['topology']['rooms']['room']['hexes'][0]['h3_chunk_res11']);
    $this->assertSame(H3SpatialHelper::h3CellParent($cell, 9), $result['topology']['rooms']['room']['hexes'][0]['h3_index_res9']);
    $this->assertSame(12, $result['topology']['rooms']['room']['hexes'][0]['level_q']);
    $this->assertSame(-7, $result['topology']['rooms']['room']['hexes'][0]['level_r']);
    $this->assertSame(3, $result['topology']['rooms']['room']['hexes'][0]['h3_tactical_q']);
    $this->assertSame(-4, $result['topology']['rooms']['room']['hexes'][0]['h3_tactical_r']);
    $scope['display_resolution'] = 9;
    $scope['cells_by_room']['room'][$cell] = '12:-7:2:-1';
    $district = $method->invoke($controller, $state, $scope);
    $this->assertSame(2, $district['topology']['rooms']['room']['hexes'][0]['h3_local_q']);
    $this->assertSame(-1, $district['topology']['rooms']['room']['hexes'][0]['h3_local_r']);
    $this->assertArrayNotHasKey('h3_tactical_q', $district['topology']['rooms']['room']['hexes'][0]);
    $this->assertArrayNotHasKey('h3_chunk_res11', $result['topology']['rooms']['room']['hexes'][1]);
    $this->assertArrayNotHasKey('h3_chunk_res11', $result['topology']['rooms']['other']['hexes'][0]);
  }

  /**
   * Native visibility uses campaign room state rather than a stale snapshot.
   */
  public function testNativeMapUsesCanonicalRoomVisibility(): void {
    $room_state = $this->createMock(RoomStateService::class);
    $room_state->expects($this->exactly(2))->method('getState')
      ->willReturnCallback(static fn(int $campaign_id, string $room_id): array => [
        'state' => ['visible_hex_ids' => ['current-' . $room_id]],
      ]);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['nativeRoomStateService'])
      ->getMock();
    $controller->method('nativeRoomStateService')->willReturn($room_state);
    $result = (new \ReflectionMethod($controller, 'applyNativeRoomState'))->invoke($controller, [
      'active_room_id' => 'room',
      'rooms' => [
        'room' => ['state' => ['visible_hex_ids' => ['stale']], 'gameplay_state' => ['visible_hex_ids' => ['stale']]],
        'neighbor' => ['state' => ['visible_hex_ids' => ['stale']], 'gameplay_state' => ['visible_hex_ids' => ['stale']]],
      ],
    ], 7, ['cells_by_room' => ['room' => ['cell-a' => []], 'neighbor' => ['cell-b' => []]]]);
    $this->assertSame(['visible_hex_ids' => ['current-room']], $result['rooms']['room']['gameplay_state']);
    $this->assertSame(['visible_hex_ids' => ['current-neighbor']], $result['rooms']['neighbor']['gameplay_state']);
    $this->assertSame($result['rooms']['room']['gameplay_state'], $result['rooms']['room']['state']);
    $this->assertSame($result['rooms']['neighbor']['gameplay_state'], $result['rooms']['neighbor']['state']);
  }

  /**
   * Only visible neighboring rooms need item instances for the map.
   */
  public function testNativeMapProjectsItemsOnlyInVisibleNeighborRooms(): void {
    $room_state = $this->createMock(RoomStateService::class);
    $room_state->method('getState')->willReturnCallback(static fn(int $campaign_id, string $room_id): array => [
      'state' => ['visible_hex_ids' => $room_id === 'visible' ? ['visible-cell'] : []],
      'room' => ['contents' => ['items' => [['content_id' => 'item']]]],
    ]);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['nativeRoomStateService', 'injectRoomItemsFromContents'])
      ->getMock();
    $controller->method('nativeRoomStateService')->willReturn($room_state);
    $controller->expects($this->once())->method('injectRoomItemsFromContents')
      ->with($this->anything(), 7, 'visible', 'visible', $this->anything())
      ->willReturnCallback(static fn(array $payload): array => $payload);
    $payload = [
      'active_room_id' => 'active',
      'rooms' => ['active' => [], 'visible' => [], 'hidden' => []],
    ];
    $scope = ['cells_by_room' => ['active' => [], 'visible' => [], 'hidden' => []]];
    $result = (new \ReflectionMethod($controller, 'applyNativeRoomState'))->invoke($controller, $payload, 7, $scope);
    $this->assertSame([], $result['rooms']['hidden']['state']['visible_hex_ids']);
    $this->assertSame(['visible-cell'], $result['rooms']['visible']['state']['visible_hex_ids']);
  }

  /**
   * Native raw and visual entities share the room-state detection rules.
   */
  public function testNativeMapFiltersUndetectedEntitiesBeforeProjection(): void {
    $room_state = $this->getMockBuilder(RoomStateService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getState'])
      ->getMock();
    $room_state->method('getState')->willReturn(['state' => []]);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['nativeRoomStateService'])
      ->getMock();
    $controller->method('nativeRoomStateService')->willReturn($room_state);
    $entities = [];
    foreach ([
      'hidden' => ['hidden' => TRUE],
      'metadata-hidden' => ['metadata' => ['hidden' => TRUE]],
      'revealed' => ['hidden' => TRUE, 'detected' => TRUE],
      'ordinary' => [],
      'trap' => [],
      'detected-trap' => ['detected' => TRUE],
    ] as $id => $state) {
      $entities[] = [
        'entity_type' => str_contains($id, 'trap') ? 'trap' : 'npc',
        'instance_id' => $id,
        'placement' => ['room_id' => 'room', 'hex' => ['q' => 0, 'r' => 0]],
        'state' => $state,
      ];
    }
    $payload = (new \ReflectionMethod($controller, 'applyNativeRoomState'))->invoke($controller, [
      'active_room_id' => 'room',
      'rooms' => ['room' => [
        'room_id' => 'room',
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => '8e754e64992d6df']],
      ]],
      'entities' => $entities,
    ], 7);
    $expected = ['revealed', 'ordinary', 'detected-trap'];
    $this->assertSame($expected, array_column($payload['entities'], 'instance_id'));
    $bootstrap = (new \ReflectionMethod($controller, 'buildClientBootstrapDungeonPayload'))->invoke($controller, $payload);
    $this->assertSame($expected, array_column($bootstrap['entities'], 'instance_id'));
    $visual = (new MapVisualStateProjector())->project($payload);
    $this->assertSame($expected, array_column($visual['occupants']['entities'], 'occupant_id'));
    $this->assertEqualsCanonicalizing($expected, array_column($visual['actor_roster']['entries'], 'runtime_instance_id'));
  }

  /**
   * Native cells, occupants, capabilities and anchors unload outside scope.
   */
  public function testNativePayloadUsesExactIndexedCellScope(): void {
    $cell_a = '8e754e64992d6df';
    $cell_b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($cell_a, 1, 0);
    $cell_c = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($cell_a, 2, 0);
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($controller, 'applyNativeH3CellScope');
    $payload = [
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
          'gameplay_state' => ['visible_hex_ids' => [$cell_a]],
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_a],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => $cell_b],
            ['q' => 2, 'r' => 0, 'h3_index_res14' => $cell_c],
          ],
          'interactables' => [
            ['id' => 'inside', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_a]],
            ['id' => 'fogged', 'hex' => ['q' => 1, 'r' => 0, 'h3_index_res14' => $cell_b]],
            ['id' => 'outside', 'hex' => ['q' => 2, 'r' => 0, 'h3_index_res14' => $cell_c]],
            ['id' => 'room-feature'],
            'room description',
          ],
        ],
        'boundary' => [
          'room_id' => 'boundary',
          'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_b]],
          'interactables' => [['id' => 'room-feature'], 'boundary description'],
        ],
      ],
      'entities' => [
        ['instance_id' => 'inside', 'placement' => ['room_id' => 'room', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_a]]],
        ['instance_id' => 'fogged', 'placement' => ['room_id' => 'room', 'hex' => ['q' => 1, 'r' => 0, 'h3_index_res14' => $cell_b]]],
        ['instance_id' => 'outside', 'placement' => ['room_id' => 'room', 'hex' => ['q' => 2, 'r' => 0, 'h3_index_res14' => $cell_c]]],
        ['instance_id' => 'boundary', 'placement' => ['room_id' => 'boundary', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_b]]],
        ['instance_id' => 'room-only', 'placement' => ['room_id' => 'room']],
        ['instance_id' => 'boundary-room-only', 'placement' => ['room_id' => 'boundary']],
        ['instance_id' => 'other-room', 'placement' => ['room_id' => 'other', 'hex' => ['q' => 0, 'r' => 0]]],
      ],
      'navigation_capabilities' => [
        ['connection_id' => 'inside', 'origin_room_id' => 'room', 'origin_hex' => ['q' => 0, 'r' => 0]],
        ['connection_id' => 'outside', 'origin_room_id' => 'room', 'origin_hex' => ['q' => 1, 'r' => 0]],
        ['connection_id' => 'other-room', 'origin_room_id' => 'other', 'origin_hex' => ['q' => 0, 'r' => 0]],
      ],
      'connections' => [
        ['connection_id' => 'visible-boundary', 'from_room_id' => 'room', 'to_room_id' => 'boundary', 'from_h3_index_res14' => $cell_a, 'to_h3_index_res14' => $cell_b],
        ['connection_id' => 'fogged-boundary', 'from_room_id' => 'room', 'to_room_id' => 'boundary', 'from_h3_index_res14' => $cell_b, 'to_h3_index_res14' => $cell_c],
      ],
    ];
    $scope = ['cells_by_room' => ['room' => [
      $cell_a => ['h3_chunk_res11' => 'chunk'],
      $cell_b => ['h3_chunk_res11' => 'chunk'],
    ]]];
    $result = $method->invoke($controller, $payload, $scope);
    $this->assertSame([$cell_a], array_column($result['rooms']['room']['hexes'], 'h3_index_res14'));
    $this->assertSame([], $result['rooms']['boundary']['hexes']);
    $interactable_ids = array_map(static fn(array $i): string => (string) ($i['id'] ?? $i['object_id']), array_values(array_filter($result['rooms']['room']['interactables'], 'is_array')));
    $this->assertSame(['inside', 'room-feature'], $interactable_ids);
    $this->assertSame('room description', $result['rooms']['room']['interactables'][2]);
    $this->assertSame([], $result['rooms']['boundary']['interactables']);
    // Native scope retains entities in scoped rooms (including non-visible cells); Fog of war and
    // per-entity visibility are enforced downstream when projecting occupants.
    $this->assertSame(['inside', 'fogged', 'outside', 'boundary', 'room-only', 'boundary-room-only'], array_column($result['entities'], 'instance_id'));
    $this->assertSame(['inside'], array_column($result['navigation_capabilities'], 'connection_id'));
    $this->assertSame(['visible-boundary'], array_column($result['connections'], 'connection_id'));
  }

  public function testNativePayloadDoesNotExposeUnseenNeighborContents(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = [
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a', 'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => ['', ' ']],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $a]],
        ],
        'b' => [
          'room_id' => 'b', 'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => []],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $b]],
          'interactables' => [['id' => 'hidden-lever', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $b]]],
        ],
      ],
      'entities' => [[
        'instance_id' => 'hidden-actor',
        'placement' => ['room_id' => 'b', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $b]],
      ]],
    ];
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $result = (new \ReflectionMethod($controller, 'applyNativeH3CellScope'))->invoke(
      $controller, $payload, ['cells_by_room' => ['a' => [$a => []], 'b' => [$b => []]]]
    );
    $this->assertSame([$a], array_column($result['rooms']['a']['hexes'], 'h3_index_res14'));
    $this->assertSame([], $result['rooms']['b']['hexes']);
    $this->assertSame([], $result['rooms']['b']['interactables']);
    $this->assertSame(['hidden-actor'], array_column($result['entities'], 'instance_id'));
  }

  public function testFullDistrictScopeKeepsUnseenNeighborR14Geometry(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = [
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a', 'metadata' => $marker,
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $a]],
        ],
        'b' => [
          'room_id' => 'b', 'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => []],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $b]],
          'interactables' => [['id' => 'hidden-lever', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $b]]],
        ],
      ],
    ];
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $result = (new \ReflectionMethod($controller, 'applyNativeH3CellScope'))->invoke(
      $controller,
      $payload,
      [
        'full_district' => TRUE,
        'cells_by_room' => [
          'a' => [$a => []],
          'b' => [$b => []],
        ],
      ],
    );
    $this->assertSame([$b], array_column($result['rooms']['b']['hexes'], 'h3_index_res14'));
    $this->assertSame([], $result['rooms']['b']['interactables']);
  }

  public function testCanonicalClientProjectionKeepsStableImmutableContent(): void {
    $h3 = '8e754e64992d6df';
    $package = [
      'source_dungeon_id' => 'district',
      'source_version_id' => 'version-1',
      'world_id' => 'world',
      'level_id' => 0,
      'surface_id' => 'surface',
      'entry_h3_index_res14' => $h3,
      'name' => 'Canonical district',
      'description' => 'Complete authored metadata.',
      'theme' => 'forest',
      'room_row' => [
        'layout_data' => [
          'metadata' => ['authored' => TRUE],
          'hexes' => [[
            'q' => 0,
            'r' => 0,
            'h3_index_res14' => $h3,
            'terrain_type' => 'forest',
            'passable' => TRUE,
          ]],
        ],
        'contents_data' => [
          'items' => [['definition_ref' => ['definition_id' => 'tree']]],
        ],
      ],
      'published' => [
        'aggregate' => ['metadata' => ['canonical' => TRUE]],
      ],
    ];

    $projection = (new MapVisualStateProjector())->projectCanonicalClientSurface($package);

    self::assertSame('canonical-client-projection-v1', $projection['schema_version']);
    self::assertSame($h3, $projection['layout']['hexes'][0]['h3_index_res14']);
    $anchor = H3SpatialHelper::h3CellCenterIndex(H3SpatialHelper::h3CellParent($h3, 10), 14);
    $expected = H3SpatialHelper::h3CellOffset($anchor, $h3);
    self::assertSame((int) $expected['q'], $projection['layout']['hexes'][0]['canonical_q']);
    self::assertSame((int) $expected['r'], $projection['layout']['hexes'][0]['canonical_r']);
    self::assertTrue($projection['metadata']['authored']);
    self::assertSame('tree', $projection['contents']['items'][0]['definition_ref']['definition_id']);
    self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $projection['projection_sha256']);
  }

  public function testMutableVisualStateStripsStaticHexGeometryOnly(): void {
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($controller, 'stripImmutableVisualGeometry');
    $result = $method->invoke($controller, [
      'topology' => [
        'rooms' => [
          'room-a' => [
            'room_id' => 'room-a',
            'name' => 'Room A',
            'hexes' => [['hex_id' => 'static-h3']],
            'gameplay_state' => ['visible_hex_ids' => ['static-h3']],
          ],
        ],
      ],
      'map_meta' => ['h3_scope' => ['r14_hex_count' => 2401]],
      'occupants' => ['entities' => [['instance_id' => 'mutable-actor']]],
    ]);

    self::assertSame([], $result['topology']['rooms']['room-a']['hexes']);
    self::assertSame('Room A', $result['topology']['rooms']['room-a']['name']);
    self::assertSame(['visible_hex_ids' => ['static-h3']], $result['topology']['rooms']['room-a']['gameplay_state']);
    self::assertSame('mutable-actor', $result['occupants']['entities'][0]['instance_id']);
  }

  /**
   * Legacy visibility IDs map to scoped native cells before filtering.
   */
  public function testNativePayloadMapsLegacyVisibilityIds(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $c = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $payload = [
      'active_room_id' => 'room',
      'rooms' => [
        'room' => [
          'room_id' => 'room',
          'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
          'gameplay_state' => ['visible_hex_ids' => ['AUTHORED', 'ROOM:1:0', $c]],
          'hexes' => [
            ['q' => 0, 'r' => 0, 'hex_id' => 'authored', 'h3_index_res14' => $a],
            ['q' => 1, 'r' => 0, 'h3_index_res14' => $b],
            ['q' => 2, 'r' => 0, 'h3_index_res14' => $c],
          ],
        ],
      ],
    ];
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $result = (new \ReflectionMethod($controller, 'applyNativeH3CellScope'))->invoke(
      $controller, $payload, ['cells_by_room' => ['room' => [$a => [], $b => []]]]
    );
    $this->assertSame([$a, $b], array_column($result['rooms']['room']['hexes'], 'h3_index_res14'));
  }

  public function testNativeVisualBootstrapKeepsVisibleScopedNeighbor(): void {
    $a = '8e754e64992d6df';
    $b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = [
      'active_room_id' => 'a',
      'rooms' => [
        'a' => [
          'room_id' => 'a', 'metadata' => $marker,
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $a]],
        ],
        'b' => [
          'room_id' => 'b', 'metadata' => $marker,
          'gameplay_state' => ['visible_hex_ids' => [$b]],
          'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $b]],
        ],
      ],
      'entities' => [[
        'entity_type' => 'npc', 'instance_id' => 'neighbor-actor',
        'placement' => ['room_id' => 'b', 'hex' => ['q' => 0, 'r' => 0, 'h3_index_res14' => $b]],
      ]],
    ];
    $scope = ['display_resolution' => 14, 'cells_by_room' => [
      'a' => [$a => '3:4:0:0'],
      'b' => [$b => '3:4:1:0'],
    ]];
    $visual = (new MapVisualStateProjector())->project($payload, [], [], $scope);
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $visual = (new \ReflectionMethod($controller, 'annotateNativeH3Chunks'))->invoke($controller, $visual, $scope);
    $visual['map_meta']['h3_scope'] = ['h3_index_res14' => $a];
    $bootstrap = (new \ReflectionMethod($controller, 'buildClientBootstrapMapVisualState'))->invoke($controller, $visual);
    $this->assertSame([$b], array_column($bootstrap['topology']['rooms']['b']['hexes'], 'hex_id'));
    $this->assertSame(3, $bootstrap['topology']['rooms']['b']['hexes'][0]['level_q']);
    $this->assertSame(1, $bootstrap['topology']['rooms']['b']['hexes'][0]['h3_tactical_q']);
    $this->assertSame(0, $bootstrap['topology']['rooms']['b']['hexes'][0]['h3_tactical_r']);
    $this->assertSame(H3SpatialHelper::h3CellCenterIndex($b, 11), $bootstrap['topology']['rooms']['b']['hexes'][0]['h3_chunk_res11']);
    $this->assertSame(['neighbor-actor'], array_column($bootstrap['occupants']['entities'], 'occupant_id'));
  }

  /**
   * Native map assembly keeps actor authority and does not expand old rooms.
   */
  public function testNativeMapAssemblyUsesActorScopeBeforeGraphBuild(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (id INTEGER, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $database->insert('dc_campaign_maps')->fields([
      'id' => 1,
      'campaign_id' => 7,
      'dungeon_id' => 'map',
      'dungeon_data' => '{"active_room_id":"room","rooms":[{"room_id":"room","hexes":[{"q":0,"r":0}],"chat":{"messages":["hello"]},"gameplay_state":{"explored":true}}]}',
      'updated' => 1,
    ])->execute();
    $scope = [
      'dungeon_id' => 'map',
      'room_id' => 'room',
      'q' => 2,
      'r' => 3,
      'h3_index_res14' => 'fine',
      'h3_chunk_res11' => 'chunk',
      'chunks' => ['chunk'],
      'cells_by_room' => ['room' => ['fine' => ['level_q' => 2, 'level_r' => 3]]],
    ];
    $graph = $this->createMock(RuntimeGraphAssemblerService::class);
    $graph->expects($this->once())->method('buildRuntimeGraph')
      ->with(7, 'map', $this->callback(static fn(array $payload): bool =>
        $payload['rooms'] === [[
          'room_id' => 'room',
          'chat' => ['messages' => ['hello']],
          'gameplay_state' => ['explored' => TRUE],
        ]]), $this->callback(static fn(array $options): bool =>
        $options['active_room_id'] === 'room' && $options['h3_scope'] === $scope))
      ->willReturn(['active_room_id' => 'room']);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'getLogger',
        'resolveNativeLaunchScope',
        'normalizeDungeonPayload',
        'eagerlyInstantiateCanonicalRoomNeighborhood',
      ])
      ->getMock();
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    $controller->expects($this->once())->method('resolveNativeLaunchScope')
      ->with(7, 'map', 8, 'room', '')->willReturn($scope);
    $controller->expects($this->never())->method('eagerlyInstantiateCanonicalRoomNeighborhood');
    $controller->expects($this->once())->method('normalizeDungeonPayload')
      ->with($this->anything(), $this->callback(static fn(array $context): bool =>
        $context['start_q'] === 2 && $context['start_r'] === 3
        && ($context['_h3_snapshot_metadata']['rooms'][0]['room_id'] ?? NULL) === 'room'))
      ->willReturn(['active_room_id' => 'room', 'rooms' => ['room' => []]]);
    $requests = new RequestStack();
    $requests->push(Request::create('/api/map/visual-state?campaign_id=7&character_id=8&start_q=99&start_r=99'));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    (new \ReflectionProperty(HexMapController::class, 'requestStack'))->setValue($controller, $requests);
    (new \ReflectionProperty(HexMapController::class, 'runtimeGraphAssembler'))->setValue($controller, $graph);
    $result = (new \ReflectionMethod($controller, 'loadDungeonPayload'))->invoke($controller, [
      'campaign_id' => 7,
      'character_id' => 8,
      'map_id' => 'map',
      'room_id' => 'room',
      'start_q' => 99,
      'start_r' => 99,
    ]);
    $this->assertSame($scope, $result['_native_h3_scope']);
  }

  public function testNativeLaunchRetriesSnapshotChangesDuringScopeAssembly(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (id INTEGER, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $database->insert('dc_campaign_maps')->fields([
      'id' => 1, 'campaign_id' => 7, 'dungeon_id' => 'map',
      'dungeon_data' => '{"active_room_id":"room"}', 'updated' => 1,
    ])->execute();
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getLogger', 'resolveNativeLaunchScope'])
      ->getMock();
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    $controller->expects($this->exactly(3))->method('resolveNativeLaunchScope')->willReturnCallback(static function () use ($database): array {
      $database->update('dc_campaign_maps')->fields(['dungeon_data' => json_encode(['active_room_id' => uniqid('room-', TRUE)])])
        ->condition('id', 1)->execute();
      return [];
    });
    $requests = new RequestStack();
    $requests->push(Request::create('/hexmap?campaign_id=7&character_id=8'));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    (new \ReflectionProperty(HexMapController::class, 'requestStack'))->setValue($controller, $requests);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Campaign dungeon snapshot changed during repeated map scope assembly.');
    (new \ReflectionMethod($controller, 'loadDungeonPayload'))->invoke($controller, [
      'campaign_id' => 7, 'character_id' => 8, 'map_id' => 'map', 'room_id' => 'room',
    ]);
  }

  public function testCompactSnapshotPreservesGraphVersionAndRoomState(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_connections} (campaign_id INTEGER, dungeon_id TEXT, to_dungeon_id TEXT, connection_id TEXT, from_room_id TEXT, to_room_id TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_connections} (dungeon_id TEXT, connection_id TEXT, updated INTEGER)');
    $snapshot = ['active_room_id' => 'a', 'rooms' => [
      ['room_id' => 'a', 'hexes' => [['q' => 0, 'r' => 0]], 'gameplay_state' => ['explored' => TRUE], 'chat' => ['messages' => ['hello']]],
      ['room_id' => 'b', 'hexes' => [['q' => 1, 'r' => 0]], 'conversation_state' => ['turn' => 2]],
    ]];
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 7, 'dungeon_id' => 'map', 'dungeon_data' => json_encode($snapshot, JSON_THROW_ON_ERROR),
    ])->execute();
    foreach (['a', 'b', 'other'] as $room) {
      $database->insert('dc_campaign_districts')->fields(['campaign_id' => 7, 'room_id' => $room, 'updated' => 1])->execute();
      $database->insert('dungeoncrawler_content_rooms')->fields(['room_id' => $room, 'updated' => 1])->execute();
    }
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $compact = (new \ReflectionMethod($controller, 'compactNativeSnapshotRooms'))->invoke($controller, $snapshot);
    $versions = new GraphVersionService($database);
    $this->assertSame($versions->buildVersionMetadata(7, 'map'), $versions->buildVersionMetadata(7, 'map', $compact));
    $this->assertSame(['explored' => TRUE], $compact['rooms'][0]['gameplay_state']);
    $this->assertSame(['messages' => ['hello']], $compact['rooms'][0]['chat']);
    $this->assertSame(['turn' => 2], $compact['rooms'][1]['conversation_state']);
    $this->assertArrayNotHasKey('hexes', $compact['rooms'][0]);
  }

  public function testNativeMapAssemblyUsesActorsDungeonAfterDistrictCrossing(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (id INTEGER, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    foreach (['old-map' => 'old-room', 'actor-map' => 'actor-room'] as $map => $room) {
      $database->insert('dc_campaign_maps')->fields([
        'id' => $map === 'old-map' ? 1 : 2,
        'campaign_id' => 7,
        'dungeon_id' => $map,
        'dungeon_data' => json_encode(['dungeon_id' => $map, 'active_room_id' => $room], JSON_THROW_ON_ERROR),
        'updated' => 1,
      ])->execute();
    }
    $scope = ['dungeon_id' => 'actor-map', 'room_id' => 'actor-room', 'q' => 2, 'r' => 3, 'cells_by_room' => []];
    $graph = $this->createMock(RuntimeGraphAssemblerService::class);
    $graph->expects(self::once())->method('buildRuntimeGraph')
      ->with(7, 'actor-map', self::callback(static fn(array $payload): bool => $payload['dungeon_id'] === 'actor-map'),
        self::callback(static fn(array $options): bool => $options['active_room_id'] === 'actor-room'))
      ->willReturn(['active_room_id' => 'actor-room']);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getLogger', 'resolveNativeLaunchScope', 'normalizeDungeonPayload'])
      ->getMock();
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    $controller->method('resolveNativeLaunchScope')->willReturn($scope);
    $controller->expects(self::once())->method('normalizeDungeonPayload')
      ->with(self::anything(), self::callback(static fn(array $context): bool =>
        $context['map_id'] === 'actor-map' && $context['room_id'] === 'actor-room'))
      ->willReturn(['active_room_id' => 'actor-room', 'rooms' => ['actor-room' => []]]);
    $requests = new RequestStack();
    $requests->push(Request::create('/api/map/visual-state?campaign_id=7&character_id=8'));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    (new \ReflectionProperty(HexMapController::class, 'requestStack'))->setValue($controller, $requests);
    (new \ReflectionProperty(HexMapController::class, 'runtimeGraphAssembler'))->setValue($controller, $graph);
    $result = (new \ReflectionMethod($controller, 'loadDungeonPayload'))->invoke($controller, [
      'campaign_id' => 7, 'character_id' => 8, 'map_id' => 'old-map',
    ]);
    self::assertSame($scope, $result['_native_h3_scope']);
  }

  /**
   * Unauthorized launch requests cannot materialize campaign actors.
   */
  public function testCampaignAccessPrecedesLaunchHydration(): void {
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'assertCampaignAccess',
        'hydrateLaunchContextFromCampaignCharacter',
        'ensureLaunchRuntimeCharacter',
      ])
      ->getMock();
    $requests = new RequestStack();
    $requests->push(Request::create('/api/map/visual-state?campaign_id=7&character_id=8&room_id=room'));
    (new \ReflectionProperty(HexMapController::class, 'requestStack'))->setValue($controller, $requests);
    $controller->expects($this->once())->method('assertCampaignAccess')
      ->willThrowException(new AccessDeniedHttpException('Campaign access denied.'));
    $controller->expects($this->never())->method('hydrateLaunchContextFromCampaignCharacter');
    $controller->expects($this->never())->method('ensureLaunchRuntimeCharacter');

    $this->expectException(AccessDeniedHttpException::class);
    (new \ReflectionMethod($controller, 'buildLaunchContextFromRequest'))->invoke($controller);
  }

  /**
   * Authorized requests retain their explicit placement flags and admin mode.
   */
  public function testAuthorizedLaunchHydratesAfterAccessCheck(): void {
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'assertCampaignAccess',
        'hydrateLaunchContextFromCampaignCharacter',
        'ensureLaunchRuntimeCharacter',
      ])
      ->getMock();
    $requests = new RequestStack();
    $requests->push(Request::create('/hexmap?campaign_id=7&character_id=8&room_id=room&start_q=2'));
    (new \ReflectionProperty(HexMapController::class, 'requestStack'))->setValue($controller, $requests);
    $steps = [];
    $controller->method('assertCampaignAccess')->willReturnCallback(static function (array $context, bool $is_admin) use (&$steps): void {
      $steps[] = ['access', $context['campaign_id'], $is_admin];
    });
    $controller->method('hydrateLaunchContextFromCampaignCharacter')->willReturnCallback(static function (array $context, bool $room, bool $q, bool $r) use (&$steps): array {
      $steps[] = ['hydrate', $room, $q, $r];
      return $context;
    });
    $controller->method('ensureLaunchRuntimeCharacter')->willReturnCallback(static function (array $context, bool $room, bool $q, bool $r) use (&$steps): array {
      $steps[] = ['ensure', $room, $q, $r];
      return $context;
    });
    $result = (new \ReflectionMethod($controller, 'buildLaunchContextFromRequest'))->invoke($controller, TRUE);
    $this->assertSame([
      ['access', 7, TRUE],
      ['hydrate', TRUE, TRUE, FALSE],
      ['ensure', TRUE, TRUE, FALSE],
    ], $steps);
    $this->assertSame(8, $result['character_id']);
  }

  /**
   * Level-space connector cells resolve to their room-local display offsets.
   */
  public function testNativeConnectorEndpointsUseTheirH3Cells(): void {
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($controller, 'ensureConnectionsHaveLinkedHexes');
    $cell_a = '8e754e64992d6df';
    $cell_b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($cell_a, 1, 0);
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $rooms = [
      ['room_id' => 'a', 'metadata' => $marker, 'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_a]]],
      ['room_id' => 'b', 'metadata' => $marker, 'hexes' => [['q' => 1, 'r' => 0, 'h3_index_res14' => $cell_b]]],
    ];
    $connection = [
      'from_room_id' => 'a',
      'to_room_id' => 'b',
      'from_hex' => ['q' => 5, 'r' => -2],
      'to_hex' => ['q' => 6, 'r' => -2],
      'from_h3_index_res14' => $cell_a,
      'to_h3_index_res14' => $cell_b,
    ];
    $result = $method->invoke($controller, $rooms, [$connection], 'a');
    $this->assertSame(['q' => 0, 'r' => 0], $result[0]['from_hex']);
    $this->assertSame(['q' => 1, 'r' => 0], $result[0]['to_hex']);

    $connection['from_h3_index_res14'] = $cell_b;
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('native H3 endpoint');
    $method->invoke($controller, $rooms, [$connection], 'a');
  }

  /**
   * @dataProvider roomItemOperations
   */
  public function testRoomItemOperationsRejectUncomposedActors(string $operation): void {
    [$controller, $database] = $this->roomItemFixture();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'state_data' => '{"storyline_actor_source_hash":"unverified"}',
    ])->execute();
    try {
      if ($operation === 'seed') {
        (new \ReflectionMethod($controller, 'ensureRoomItemInstancesSeeded'))
          ->invoke($controller, 1, 'room', ['items' => [['content_id' => 'item']]]);
      }
      else {
        (new \ReflectionMethod($controller, 'injectRoomTemplateItemEntities'))
          ->invoke($controller, ['active_room_id' => 'room'], ['campaign_id' => 1]);
      }
      $this->fail('Room item access must not bypass source composition.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertSame('{}', $database->query('SELECT fog_state FROM {dc_campaign_district_states}')->fetchField());
  }

  public static function roomItemOperations(): array {
    return [['seed'], ['projection']];
  }

  public function testUnmarkedEmptyRoomItemInventoryIsNotRestored(): void {
    [$controller, $database] = $this->roomItemFixture();
    try {
      (new \ReflectionMethod($controller, 'ensureRoomItemInstancesSeeded'))
        ->invoke($controller, 1, 'room', ['items' => [['content_id' => 'item']]]);
      $this->fail('An ambiguous legacy inventory must not be seeded.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('initialization history is unknown', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertSame('{}', $database->query('SELECT fog_state FROM {dc_campaign_district_states}')->fetchField());
  }

  public function testUnmarkedRoomRetainsExistingItems(): void {
    [$controller, $database] = $this->roomItemFixture();
    $database->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1,
      'item_instance_id' => 'existing',
      'item_id' => 'item',
      'location_type' => 'room',
      'location_ref' => 'room',
      'quantity' => 1,
      'state_data' => '{}',
    ])->execute();
    (new \ReflectionMethod($controller, 'ensureRoomItemInstancesSeeded'))
      ->invoke($controller, 1, 'room', ['items' => [['content_id' => 'item']]]);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $fog = json_decode($database->query('SELECT fog_state FROM {dc_campaign_district_states}')->fetchField(), TRUE);
    $this->assertTrue($fog['runtime_room_items_seeded']);
    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'character'])
      ->condition('item_instance_id', 'existing')->execute();
    (new \ReflectionMethod($controller, 'ensureRoomItemInstancesSeeded'))
      ->invoke($controller, 1, 'room', ['items' => [['content_id' => 'item']]]);
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_item_instances} WHERE location_type = 'room'")->fetchField());
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
  }

  public function testRoomItemInitializationKeepsDistinctPlacementsAndDoesNotRestoreCollectedItems(): void {
    [, $database] = $this->roomItemFixture();
    $database->insert('dc_campaign_district_states')->fields([
      'campaign_id' => 1, 'room_id' => 'other', 'fog_state' => '{}',
    ])->execute();
    $inventory = $this->roomInventory($database);
    $snapshot = $this->itemSnapshot('1.0.0', []);
    $items = [
      ['content_id' => 'item', 'instance_id' => 'placement-a', 'version' => '1.0.0', 'definition_snapshot' => $snapshot, 'position' => ['q' => 0, 'r' => 0]],
      ['content_id' => 'item', 'instance_id' => 'placement-b', 'version' => '1.0.0', 'definition_snapshot' => $snapshot, 'position' => ['q' => 1, 'r' => 0]],
    ];
    $inventory->initializeRoomItems(1, 'room', $items, TRUE);
    $inventory->initializeRoomItems(1, 'other', [$items[0]], TRUE);
    $rows = $database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['item_instance_id', 'location_ref', 'state_data'])
      ->orderBy('item_instance_id')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(3, $rows);
    $this->assertCount(3, array_unique(array_column($rows, 'item_instance_id')));
    $room_rows = array_values(array_filter($rows, static fn(array $row): bool => $row['location_ref'] === 'room'));
    $placements = array_map(static fn(array $row): array => json_decode($row['state_data'], TRUE), $room_rows);
    $this->assertEqualsCanonicalizing(['placement-a', 'placement-b'], array_column(array_column($placements, '_spawn'), 'placement_instance_id'));
    $this->assertArrayNotHasKey('source_item_version', $placements[0]);
    $this->assertSame('1.0.0', $database->select('dc_canonical_item_publications', 'p')
      ->fields('p', ['version'])->condition('item_id', 'item')->execute()->fetchField());

    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'character'])
      ->condition('item_instance_id', $room_rows[0]['item_instance_id'])
      ->execute();
    $inventory->initializeRoomItems(1, 'room', $items);
    $this->assertSame(3, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertSame('carried', $database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['location_type'])->condition('item_instance_id', $room_rows[0]['item_instance_id'])
      ->execute()->fetchField());
  }

  public function testRoomItemInitializationIgnoresOldPlacementVersion(): void {
    [, $database] = $this->roomItemFixture();
    $this->roomInventory($database)->initializeRoomItems(1, 'room', [[
      'content_id' => 'item',
      'version' => 'older-missing',
      'definition_snapshot' => $this->itemSnapshot('older-missing', ['name' => 'Old']),
    ]], TRUE);
    $state = json_decode($database->query('SELECT state_data FROM {dc_campaign_item_instances}')->fetchField(), TRUE);
    $this->assertArrayNotHasKey('source_item_version', $state);
    $current = (new \Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage($database))->loadCurrent('item');
    $this->assertSame('1.0.0', $current['version']);
    $this->assertSame('Item', $current['name']);
  }

  public function testRoomItemInitializationRejectsUnpublishedRegistryItem(): void {
    [, $database] = $this->roomItemFixture();
    $database->update('dungeoncrawler_content_registry')->fields(['version' => ''])->condition('content_id', 'item')->execute();
    try {
      $this->roomInventory($database)->initializeRoomItems(1, 'room', [[
        'content_id' => 'item',
        'version' => '1.0.0',
        'definition_snapshot' => $this->itemSnapshot('1.0.0', ['name' => 'different']),
      ]], TRUE);
      $this->fail('An unpublished registry item must not create room items.');
    }
    catch (\OutOfBoundsException $exception) {
      $this->assertSame('published_item_not_found:item', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    $this->assertSame('{}', $database->query('SELECT fog_state FROM {dc_campaign_district_states}')->fetchField());
  }

  public function testRoomItemProjectionKeepsEachPlacedInstance(): void {
    $items = [
      ['content_id' => 'item', 'instance_id' => 'first', 'position' => ['q' => 0, 'r' => 0]],
      ['content_id' => 'item', 'instance_id' => 'second', 'position' => ['q' => 1, 'r' => 0]],
    ];
    [$controller, $database] = $this->roomItemFixture(['items' => $items]);
    $this->roomInventory($database)->initializeRoomItems(1, 'room', $items, TRUE);
    $method = new \ReflectionMethod($controller, 'injectRoomTemplateItemEntities');
    $payload = ['active_room_id' => 'room', 'entities' => []];
    $result = $method->invoke($controller, $payload, ['campaign_id' => 1]);
    $this->assertCount(2, $result['entities']);
    $this->assertSame([0, 1], array_column(array_column(array_column($result['entities'], 'placement'), 'hex'), 'q'));
    $ids = array_map(static fn(array $entity): string => $entity['state']['metadata']['item_instance_id'], $result['entities']);
    $this->assertCount(2, array_unique($ids));
    $this->assertCount(2, array_unique(array_column($result['entities'], 'instance_id')));

    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'character'])
      ->condition('item_instance_id', $ids[0])
      ->execute();
    $result = $method->invoke($controller, $result, ['campaign_id' => 1]);
    $this->assertCount(1, $result['entities']);
    $this->assertSame($ids[1], $result['entities'][0]['state']['metadata']['item_instance_id']);
    $this->assertSame(1, $result['entities'][0]['placement']['hex']['q']);
  }

  public function testScopedNeighborItemsUseCurrentStateWithoutRoomWrites(): void {
    [, $database] = $this->roomItemFixture();
    $database->insert('dc_campaign_district_states')->fields([
      'campaign_id' => 1, 'room_id' => 'neighbor', 'fog_state' => '{}',
    ])->execute();
    $items = [
      ['content_id' => 'visible', 'instance_id' => 'visible-placement', 'position' => ['q' => 0, 'r' => 0]],
      ['content_id' => 'collected', 'instance_id' => 'collected-placement', 'position' => ['q' => 0, 'r' => 0]],
      ['content_id' => 'hidden', 'instance_id' => 'hidden-placement', 'position' => ['q' => 0, 'r' => 0], 'state_defaults' => ['hidden' => TRUE]],
      ['content_id' => 'consumed', 'instance_id' => 'consumed-placement', 'position' => ['q' => 0, 'r' => 0], 'state_defaults' => ['consumed' => TRUE]],
    ];
    $this->roomInventory($database)->initializeRoomItems(1, 'neighbor', $items, TRUE);
    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'character'])
      ->condition('item_id', 'collected')->execute();
    $before = $database->query("SELECT fog_state FROM {dc_campaign_district_states} WHERE room_id = 'neighbor'")->fetchField();
    $cell_a = '8e754e64992d6df';
    $cell_b = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($cell_a, 1, 0);
    $room_state = $this->createMock(RoomStateService::class);
    $room_state->method('getState')->willReturnCallback(static fn(int $campaign_id, string $room_id): array => [
      'state' => ['visible_hex_ids' => [$room_id === 'neighbor' ? $cell_b : $cell_a]],
      'room' => ['contents' => ['items' => $room_id === 'neighbor' ? $items : []]],
    ]);
    $controller = $this->getMockBuilder(HexMapController::class)->disableOriginalConstructor()
      ->onlyMethods(['nativeRoomStateService', 'itemState'])->getMock();
    $controller->method('nativeRoomStateService')->willReturn($room_state);
    $controller->method('itemState')->willReturn($this->roomItemState($database));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    $scope = ['display_resolution' => 14, 'cells_by_room' => ['room' => [$cell_a => '0:0:0:0'], 'neighbor' => [$cell_b => '0:0:0:0']]];
    $marker = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    $payload = (new \ReflectionMethod($controller, 'applyNativeRoomState'))->invoke($controller, [
      'active_room_id' => 'room',
      'rooms' => [
        'room' => ['room_id' => 'room', 'metadata' => $marker, 'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_a]]],
        'neighbor' => ['room_id' => 'neighbor', 'metadata' => $marker, 'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $cell_b]]],
      ],
      'entities' => [],
    ], 1, $scope);
    $this->assertSame(['visible'], array_column(array_column($payload['entities'], 'entity_ref'), 'content_id'));
    $entity = $payload['entities'][0];
    $entity['placement']['hex']['h3_index_res14'] = $cell_b;
    $payload['entities'] = [$entity];
    $projected = (new MapVisualStateProjector())->project($payload, [], [], $scope);
    $this->assertSame(['visible'], array_column($projected['occupants']['entities'], 'content_id'));
    $this->assertSame($before, $database->query("SELECT fog_state FROM {dc_campaign_district_states} WHERE room_id = 'neighbor'")->fetchField());
    $this->assertSame(4, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
  }

  /**
   * Seeded rooms do not restore collected items from their templates.
   */
  public function testCollectedRoomItemsAreNotReintroducedFromTemplates(): void {
    [$controller, $database] = $this->roomItemFixture([
      'items' => [['content_id' => 'item', 'position' => ['q' => 0, 'r' => 0]]],
    ]);
    $payload = ['active_room_id' => 'room', 'entities' => []];
    $method = new \ReflectionMethod($controller, 'injectRoomTemplateItemEntities');
    $this->roomInventory($database)->initializeRoomItems(1, 'room', [
      ['content_id' => 'item', 'position' => ['q' => 0, 'r' => 0]],
    ], TRUE);
    $this->assertCount(1, $method->invoke($controller, $payload, ['campaign_id' => 1])['entities']);
    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'character'])
      ->condition('campaign_id', 1)
      ->condition('location_ref', 'room')
      ->execute();
    $result = $method->invoke($controller, $payload, ['campaign_id' => 1]);
    $this->assertSame([], $result['entities']);
    $stale_payload = [
      'active_room_id' => 'room',
      'entities' => [
        [
          'entity_type' => 'item',
          'instance_id' => 'template-item-room-item',
          'entity_ref' => ['content_id' => 'item'],
          'placement' => ['room_id' => 'room', 'hex' => ['q' => 0, 'r' => 0]],
          'state' => ['metadata' => ['spawn_policy' => 'fixed_template', 'item_instance_id' => 'old-item']],
        ],
        [
          'entity_type' => 'npc',
          'instance_id' => 'other-entity',
          'entity_ref' => ['content_id' => 'other'],
          'placement' => ['room_id' => 'room', 'hex' => ['q' => 0, 'r' => 0]],
          'state' => ['metadata' => ['spawn_policy' => 'fixed_template']],
        ],
      ],
    ];
    $result = $method->invoke($controller, $stale_payload, ['campaign_id' => 1]);
    $this->assertSame(['other-entity'], array_column($result['entities'], 'instance_id'));
    $result = $method->invoke($controller, ['active_room_id' => 'map-room', 'entities' => []], ['campaign_id' => 1]);
    $this->assertSame([], $result['entities']);
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_item_instances} WHERE location_type = 'room'")->fetchField());
    $database->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1,
      'item_instance_id' => 'new-item',
      'item_id' => 'item',
      'location_type' => 'room',
      'location_ref' => 'room',
      'quantity' => 1,
      'state_data' => '{}',
    ])->execute();
    $result = $method->invoke($controller, $stale_payload, ['campaign_id' => 1]);
    $this->assertSame('new-item', $result['entities'][1]['state']['metadata']['item_instance_id']);
  }

  /**
   * A later room load keeps an item that left the room out of the map.
   */
  public function testRoomItemLoadPreservesCollectedStateAcrossRequests(): void {
    [, $database] = $this->roomItemFixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, contents_data TEXT, updated INTEGER)');
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'room',
      'contents_data' => json_encode([
        'items' => [['content_id' => 'item', 'position' => ['q' => 0, 'r' => 0]]],
      ]),
    ])->execute();
    $inventory = $this->roomInventory($database);
    $inventory->initializeRoomItems(1, 'room', [
      ['content_id' => 'item', 'position' => ['q' => 0, 'r' => 0]],
    ], TRUE);
    $item_state = $this->roomItemState($database);
    $new_controller = function () use ($database, $inventory, $item_state): HexMapController {
      $controller = $this->getMockBuilder(HexMapController::class)
        ->disableOriginalConstructor()
        ->onlyMethods([
          'resolveDbRoomSlug',
          'backfillMissingRoomNpcContracts',
          'normalizeRoomNpcContentIdContracts',
          'getLogger',
          'inventoryManagement',
          'itemState',
        ])
        ->getMock();
      $controller->method('resolveDbRoomSlug')->willReturn('room');
      $controller->method('backfillMissingRoomNpcContracts')->willReturnCallback(
        static fn(int $campaign_id, string $room_id, array $contents): array => [
          'contents_data' => $contents,
          'changed' => FALSE,
        ]
      );
      $controller->method('normalizeRoomNpcContentIdContracts')->willReturnCallback(
        static fn(array $contents, string $room_id): array => ['contents_data' => $contents, 'changed' => FALSE]
      );
      $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
      $controller->method('inventoryManagement')->willReturn($inventory);
      $controller->method('itemState')->willReturn($item_state);
      (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
      return $controller;
    };
    $method = new \ReflectionMethod(HexMapController::class, 'injectRoomTemplateItemEntities');
    $payload = ['active_room_id' => 'room', 'entities' => []];
    $result = $method->invoke($new_controller(), $payload, ['campaign_id' => 1]);
    $this->assertCount(1, $result['entities']);
    $item_id = $result['entities'][0]['state']['metadata']['item_instance_id'];
    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'character'])
      ->condition('campaign_id', 1)
      ->condition('item_instance_id', $item_id)
      ->execute();
    $result = $method->invoke($new_controller(), $payload, ['campaign_id' => 1]);
    $this->assertSame([], $result['entities']);
    $this->assertSame('carried', $database->query('SELECT location_type FROM {dc_campaign_item_instances}')->fetchField());
  }

  private function roomItemFixture(array $contents = ['items' => [['content_id' => 'item']]]): array {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, fog_state TEXT, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER)');
    $this->createItemVersionFixture($database);
    $database->insert('dc_campaign_district_states')->fields([
      'campaign_id' => 1, 'room_id' => 'room', 'fog_state' => '{}',
    ])->execute();
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['loadRoomContentsData', 'resolveDbRoomSlug', 'inventoryManagement', 'itemState'])
      ->getMock();
    $controller->method('loadRoomContentsData')->willReturn($contents);
    $controller->method('resolveDbRoomSlug')->willReturn('room');
    $controller->method('inventoryManagement')->willReturn($this->roomInventory($database));
    $controller->method('itemState')->willReturn($this->roomItemState($database));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    return [$controller, $database];
  }

  private function roomInventory(Connection $database): InventoryManagementService {
    return new InventoryManagementService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CharacterStateService::class)
    );
  }

  private function createItemVersionFixture(Connection $database): void {
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    foreach (['item', 'visible', 'collected', 'hidden', 'consumed'] as $item_id) {
      $database->insert('dungeoncrawler_content_registry')->fields([
        'content_type' => 'item',
        'content_id' => $item_id,
        'version' => '1.0.0',
        'name' => 'Item',
        'level' => 1,
        'rarity' => 'common',
        'tags' => '[]',
        'schema_data' => '{}',
      ])->execute();
      $database->insert('dc_canonical_item_publications')->fields([
        'item_id' => $item_id,
        'version' => '1.0.0',
        'source_data' => json_encode([
          'name' => 'Item', 'level' => 1, 'rarity' => 'common',
          'tags' => '[]', 'schema_data' => '{}',
        ], JSON_THROW_ON_ERROR),
      ])->execute();
    }
  }

  private function itemSnapshot(string $version, array $payload): array {
    return [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'item',
      'definition_version' => $version,
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'item',
        'definition_id' => 'item',
        'definition_version' => $version,
        'label' => 'Item',
      ],
    ];
  }

  private function roomItemState(Connection $database): ItemStateService {
    $service = $this->createMock(ItemStateService::class);
    $service->method('getRoomStates')->willReturnCallback(static function (int $campaign_id, string $room_id) use ($database): array {
      $rows = $database->select('dc_campaign_item_instances', 'i')->fields('i')
        ->condition('campaign_id', $campaign_id)
        ->condition('location_type', 'room')
        ->condition('location_ref', $room_id)
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      return array_map(static function (array $row): array {
        $state = json_decode((string) $row['state_data'], TRUE) ?: [];
        return [
          'item_instance_id' => $row['item_instance_id'],
          'item_id' => $row['item_id'],
          'state' => $state,
          'flags' => ['hidden' => !empty($state['hidden']), 'consumed' => !empty($state['consumed']) || (int) $row['quantity'] <= 0],
        ];
      }, $rows);
    });
    return $service;
  }

  public function testCanonicalSourceSceneSurvivesRuntimeNormalization(): void {
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'ensureRoomsHaveAtLeastOneExit',
        'ensureConnectionsHaveLinkedHexes',
        'loadAuthoritativeSparseH3Payload',
        'reconcilePlacementSurfaceWithAuthoritativeH3',
        'getLogger',
      ])
      ->getMock();
    $controller->method('ensureRoomsHaveAtLeastOneExit')->willReturn([]);
    $controller->method('ensureConnectionsHaveLinkedHexes')->willReturn([]);
    $controller->method('loadAuthoritativeSparseH3Payload')->willReturn(['anchors' => [], 'cells' => []]);
    $controller->method('reconcilePlacementSurfaceWithAuthoritativeH3')->willReturn([]);
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));

    $source_scene = [
      'conversion_state' => 'original_gameplay_generated_map_staged',
      'width_px' => 5000, 'height_px' => 5000,
      'map_assets' => [
        'background' => ['url' => '/map.png', 'license_notice_url' => '/map.LICENSE.txt', 'width' => 500, 'height' => 500],
        'tiles' => [],
      ],
    ];
    $method = new \ReflectionMethod($controller, 'normalizeDungeonPayload');
    $normalized = $method->invoke($controller, [
      'rooms' => [[
        'room_id' => 'room-a',
        'hexes' => [
          ['q' => 0, 'r' => 0, 'h3_index_res14' => '8e754e64992d6df'],
          ['q' => '1', 'r' => '-1', 'h3_index_res14' => '8e754e64992d6d7'],
        ],
        'metadata' => [
          'module_conversion' => ['source_scene' => $source_scene],
          'campaign_source' => ['h3_normalization' => 'native_h3_level_space'],
          'unrelated_private_data' => 'not for projection',
        ],
      ]],
      'hex_map' => ['map_id' => 'test-map'],
    ], ['campaign_id' => 0, 'room_id' => 'room-a']);
    $this->assertSame([
      'module_conversion' => ['source_scene' => $source_scene],
      'campaign_source' => ['h3_normalization' => 'native_h3_level_space'],
    ], $normalized['rooms']['room-a']['metadata']);
    $this->assertSame(1, $normalized['rooms']['room-a']['hexes'][1]['q']);
    $this->assertSame(-1, $normalized['rooms']['room-a']['hexes'][1]['r']);
    $projected = (new MapVisualStateProjector())->project($normalized);
    $this->assertSame('8e754e64992d6df', $projected['topology']['rooms']['room-a']['hexes'][0]['hex_id']);
    $bootstrap = (new \ReflectionMethod($controller, 'buildClientBootstrapMapVisualState'))->invoke($controller, $projected);
    $this->assertSame('/map.png', $bootstrap['topology']['rooms']['room-a']['source_map']['background_url']);
    $this->assertArrayNotHasKey('unrelated_private_data', $bootstrap['topology']['rooms']['room-a']);
  }

  /**
   * Native hex doors project once, including when a synthetic copy exists.
   */
  public function testNativeDoorProjectsOnceWithItsHexStateAndIdentity(): void {
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'ensureConnectionsHaveLinkedHexes',
        'loadAuthoritativeSparseH3Payload',
        'reconcilePlacementSurfaceWithAuthoritativeH3',
        'getLogger',
      ])
      ->getMock();
    $controller->method('ensureConnectionsHaveLinkedHexes')->willReturn([]);
    $controller->method('loadAuthoritativeSparseH3Payload')->willReturn(['anchors' => [], 'cells' => []]);
    $controller->method('reconcilePlacementSurfaceWithAuthoritativeH3')->willReturn([]);
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    $normalize = new \ReflectionMethod($controller, 'normalizeDungeonPayload');

    foreach ([FALSE, TRUE] as $passable) {
      foreach ([FALSE, TRUE] as $legacy_entity) {
        $normalized = $normalize->invoke($controller, [
          'rooms' => [
            [
              'room_id' => 'room',
              'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
              'hexes' => [
                [
                  'q' => 0,
                  'r' => 0,
                  'h3_index_res14' => '8e754e64992d6df',
                  'objects' => [
                    [
                      'object_id' => 'door',
                      'object_instance_id' => 'door-instance',
                      'category' => 'door',
                      'passable' => $passable,
                      'blocks_movement' => !$passable,
                    ],
                  ],
                ],
              ],
            ],
          ],
          'entities' => $legacy_entity ? [
            [
              'entity_type' => 'obstacle',
              'instance_id' => 'setting-room-door-0-0',
              'entity_ref' => ['content_id' => 'door'],
              'placement' => ['room_id' => 'room', 'hex' => ['q' => 0, 'r' => 0]],
              'state' => ['metadata' => ['setting_state' => TRUE, 'passable' => !$passable]],
            ],
          ] : [],
          'hex_map' => ['map_id' => 'map'],
        ], ['campaign_id' => 0, 'room_id' => 'room']);
        $visual = (new MapVisualStateProjector())->project($normalized);
        $objects = $visual['topology']['rooms']['room']['hexes'][0]['objects'];
        $this->assertCount(1, $objects);
        $this->assertSame('door-instance', $objects[0]['object_instance_id']);
        $this->assertSame('door', $objects[0]['category']);
        $this->assertSame($passable, $objects[0]['passable']);
        $this->assertSame(!$passable, $objects[0]['blocks_movement']);
        $this->assertSame('8e754e64992d6df', $objects[0]['placement']['hex_id']);
      }
    }
    $normalized['rooms']['room']['hexes'][0]['objects'][] = [
      'object_id' => 'door',
      'object_instance_id' => 'another-door',
      'category' => 'door',
      'passable' => FALSE,
    ];
    $normalized = $normalize->invoke($controller, $normalized, ['campaign_id' => 0, 'room_id' => 'room']);
    $objects = (new MapVisualStateProjector())->project($normalized)['topology']['rooms']['room']['hexes'][0]['objects'];
    $this->assertSame(['door-instance', 'another-door'], array_column($objects, 'object_instance_id'));
  }

  /**
   * Campaign interactables survive graph assembly and native map projection.
   */
  public function testNativeInteractablesSurviveRuntimeAssembly(): void {
    $graph = new RuntimeGraphAssemblerService(
      $this->createMock(Connection::class),
      $this->createMock(GraphVersionService::class),
    );
    $room = (new \ReflectionMethod($graph, 'buildRoomPayload'))->invoke($graph, [
      'room_id' => 'room',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => '8e754e64992d6df']],
      ], JSON_THROW_ON_ERROR),
      'contents_data' => json_encode([
        'interactables' => [
          ['id' => 'lever', 'hex' => ['q' => 0, 'r' => 0]],
          ['id' => 'room-feature'],
        ],
      ], JSON_THROW_ON_ERROR),
    ]);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'ensureConnectionsHaveLinkedHexes',
        'loadAuthoritativeSparseH3Payload',
        'reconcilePlacementSurfaceWithAuthoritativeH3',
        'getLogger',
      ])
      ->getMock();
    $controller->method('ensureConnectionsHaveLinkedHexes')->willReturn([]);
    $controller->method('loadAuthoritativeSparseH3Payload')->willReturn(['anchors' => [], 'cells' => []]);
    $controller->method('reconcilePlacementSurfaceWithAuthoritativeH3')->willReturn([]);
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    $normalized = (new \ReflectionMethod($controller, 'normalizeDungeonPayload'))->invoke($controller, [
      'rooms' => [$room],
      'hex_map' => ['map_id' => 'map'],
    ], ['campaign_id' => 0, 'room_id' => 'room']);
    $visual = (new MapVisualStateProjector())->project($normalized);
    $bootstrap = (new \ReflectionMethod($controller, 'buildClientBootstrapMapVisualState'))->invoke($controller, $visual);
    $interactables = $bootstrap['topology']['rooms']['room']['interactables'];
    $this->assertSame(['q' => 0, 'r' => 0, 'hex_id' => '8e754e64992d6df'], $interactables[0]['position']);
    $this->assertNull($interactables[1]['position']);
  }

  public function testSparseH3LookupStreamsCellsAndRejectsAnEmptyIndex(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude REAL, center_longitude REAL, reference_q INTEGER, reference_r INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL, center_longitude REAL)');
    $database->insert('dungeoncrawler_content_h3_room_anchors')->fields([
      'dungeon_id' => 'map', 'room_id' => 'room', 'h3_resolution' => 14,
      'h3_index' => 'anchor', 'reference_q' => 3, 'reference_r' => -2,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'map', 'room_id' => 'room', 'cell_role' => 'room_hex',
      'h3_resolution' => 14, 'h3_index' => 'cell', 'source_q' => 4, 'source_r' => -2,
      'center_latitude' => 1.25, 'center_longitude' => 2.5,
    ])->execute();
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getLogger'])
      ->getMock();
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    $lookup = new \ReflectionMethod($controller, 'loadAuthoritativeSparseH3Payload');
    $result = $lookup->invoke($controller, 'map', ['room']);
    $this->assertSame(14, $result['resolution']);
    $this->assertSame('anchor', $result['anchors'][0]['h3_index']);
    $this->assertSame([
      'room_id' => 'room', 'role' => 'room_hex', 'q' => 4, 'r' => -2,
      'h3_resolution' => 14, 'h3_index' => 'cell',
      'center_latitude' => 1.25, 'center_longitude' => 2.5,
    ], $result['cells'][0]);

    $database->delete('dungeoncrawler_content_h3_room_cells')->execute();
    $this->expectExceptionMessage('no sparse room-cell rows found');
    $lookup->invoke($controller, 'map', ['room']);
  }

  public function testBootstrapPreservesActiveRoomSourceMapOnly(): void {
    $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($controller, 'buildClientBootstrapMapVisualState');
    $result = $method->invoke($controller, [
      'map_meta' => ['active_room_id' => 'room-a'],
      'topology' => [
        'rooms' => [
          'room-a' => ['room_id' => 'room-a', 'source_map' => ['background_url' => '/map-a.webp']],
          'room-b' => ['room_id' => 'room-b', 'source_map' => ['background_url' => '/map-b.webp']],
        ],
        'connections' => [['from_room_id' => 'room-a', 'to_room_id' => 'room-b']],
      ],
    ]);
    $this->assertSame('/map-a.webp', $result['topology']['rooms']['room-a']['source_map']['background_url']);
    $this->assertArrayNotHasKey('source_map', $result['topology']['rooms']['room-b']);
  }

  protected function buildController(): HexMapController {
    $controller = $this->getMockBuilder(HexMapController::class)
      ->setConstructorArgs([
        $this->createMock(RequestStack::class),
        $this->createMock(Connection::class),
        $this->createMock(CampaignAuthorizationService::class),
        $this->createMock(CampaignCharacterRuntimeResolverService::class),
        $this->createMock(CampaignCharacterRuntimeSyncService::class),
        $this->createMock(QuestTrackerService::class),
        $this->createMock(QuestGeneratorService::class),
        $this->createMock(GeneratedImageRepository::class),
        $this->createMock(MapVisualStateProjector::class),
        $this->createMock(DungeonSnapshotRefresherService::class),
        $this->createMock(GraphVersionService::class),
        $this->createMock(NavigationRuntimeService::class),
        $this->createMock(NavigationService::class),
        $this->createMock(StorylineManagerService::class),
        $this->createMock(RelationshipManagerService::class),
        $this->createMock(RuntimeGraphAssemblerService::class),
        $this->createMock(StateValidationService::class),
        $this->createMock(ActorStateService::class),
      ])
      ->onlyMethods(['buildCampaignAccessBootstrap'])
      ->getMock();
    $controller->method('buildCampaignAccessBootstrap')->willReturn([]);
    return $controller;
  }

  /**
   * @covers ::buildVisualStatePayload
   */
  public function testBuildVisualStatePayloadMapsCanonicalFields(): void {
    $controller = $this->buildController();
    $method = new \ReflectionMethod($controller, 'buildVisualStatePayload');
    $method->setAccessible(TRUE);

    $launch_context = [
      'campaign_id' => 21,
      'character_id' => 9,
      'room_id' => 'tavern_entrance',
    ];
    $hexmap_state = [
      'dungeon_payload' => ['rooms' => [['room_id' => 'tavern_entrance']]],
      'map_visual_state' => ['map_meta' => ['active_room_id' => 'tavern_entrance']],
      'launch_character' => ['name' => 'Alyssa'],
      'quest_summary' => [['id' => 'q-1']],
      'storyline_contacts' => [['id' => 'eldric']],
      'campaign_title' => 'Campaign 21',
    ];

    $payload = $method->invoke($controller, $launch_context, $hexmap_state);

    $this->assertTrue($payload['success']);
    $this->assertSame($launch_context, $payload['launch_context']);
    $this->assertSame('1.0.0', $payload['dungeon_payload']['schema_version']);
    $this->assertSame([], (array) $payload['dungeon_payload']['rooms']);
    $this->assertSame('tavern_entrance', $payload['map_visual_state']['map_meta']['active_room_id']);
    $this->assertSame($hexmap_state['launch_character'], $payload['launch_character']);
    $this->assertSame($hexmap_state['quest_summary'], $payload['quest_summary']);
    $this->assertSame($hexmap_state['storyline_contacts'], $payload['storyline_contacts']);
    $this->assertSame('Campaign 21', $payload['campaign_title']);
  }

}
