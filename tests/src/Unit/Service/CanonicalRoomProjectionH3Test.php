<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Connection as CoreConnection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Access\CampaignAccessCheck;
use Drupal\dungeoncrawler_content\Controller\CampaignEntityController;
use Drupal\dungeoncrawler_content\Controller\HexMapController;
use Drupal\dungeoncrawler_content\Plugin\QueueWorker\H3ProjectionHydrationQueueWorker;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CanonicalProjectionService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\ExitConnectorAuthorityService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\GraphVersionService;
use Drupal\dungeoncrawler_content\Service\HazardService;
use Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\MagicItemService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeHexMovementService;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tests published room H3 mapping under dungeon placement.
 *
 * @group dungeoncrawler_content
 */
final class CanonicalRoomProjectionH3Test extends UnitTestCase {

  private function districtCompilerFixture(): array {
    return [
      [
        'kind' => 'district',
        'dungeon_id' => 'compiler-fixture',
        'metadata' => ['h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0]],
        'room_placements' => [[
          'placement_id' => 'group',
          'room_id' => 'room',
          'origin' => ['q' => 0, 'r' => 0],
          'rotation_steps' => 1,
          'is_level_entrance' => TRUE,
        ]],
      ],
      [
        'name' => 'Room',
        'hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 0, 'r' => 1]],
        'entry_ports' => [['hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
        'placements' => [
          [
            'instance_id' => 'object',
            'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'object'],
            'anchor_hex' => ['q' => 0, 'r' => 0],
            'facing' => 0,
            'footprint' => [['q' => 1, 'r' => 0]],
          ],
          [
            'instance_id' => 'actor',
            'definition_ref' => ['family' => 'actor', 'definition_id' => 'actor'],
            'anchor_hex' => ['q' => 0, 'r' => 1],
          ],
        ],
      ],
    ];
  }

  public function testPlacedDistrictCompilerIncludesFullWallBase(): void {
    [$district, $room] = $this->districtCompilerFixture();
    $surface = DistrictSurfaceCompiler::compile($district, ['group' => $room], 'placed-surface');

    $this->assertCount(2401, $surface['hexes']);
  }

  public function testBlankDistrictCompilerReturnsWallSurface(): void {
    [$district] = $this->districtCompilerFixture();
    $district['room_placements'] = [];

    $surface = DistrictSurfaceCompiler::compile($district, [], 'blank-surface');

    $this->assertSame('blank-surface', $surface['surface_id']);
    $this->assertSame([], $surface['groups']);
    $this->assertSame('wall', $surface['terrain']['type']);
    $this->assertCount(2401, $surface['hexes']);
  }

  public function testDistrictCompilerConservesRotatedActorsAndFootprints(): void {
    [$district, $room] = $this->districtCompilerFixture();
    $surface = DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');
    $this->assertArrayNotHasKey('rooms', $surface);
    $this->assertArrayNotHasKey('placements', $surface);
    $anchors = [];
    $anchor_counts = [];
    $object_cells = [];
    $parents = [];
    $h3_cells = [];
    foreach ($surface['hexes'] as $hex) {
      $this->assertSame(14, H3SpatialHelper::h3CellResolution($hex['h3_index_res14']));
      foreach ($hex['objects'] as $object) {
        $h3_cells[] = $hex['h3_index_res14'];
        $parents[H3SpatialHelper::h3CellParent($hex['h3_index_res14'], 10)] = TRUE;
        if ($object['anchor']) {
          $anchors[$object['instance_id']] = $object;
          $anchor_counts[$object['instance_id']] = ($anchor_counts[$object['instance_id']] ?? 0) + 1;
          $this->assertSame($hex['h3_index_res14'], $object['anchor_hex']['h3_index_res14']);
        }
        if ($object['instance_id'] === 'object') {
          $object_cells[] = [$hex['q'], $hex['r'], $object['anchor']];
        }
      }
    }
    $this->assertCount(3, array_unique($h3_cells));
    $this->assertCount(1, $parents);
    $this->assertCount(2, $anchors);
    $this->assertSame(['object' => 1, 'actor' => 1], $anchor_counts);
    $this->assertSame(1, $anchors['object']['facing']);
    $this->assertSame([['q' => 0, 'r' => 1]], $anchors['object']['footprint']);
    $this->assertSame(-1, $anchors['actor']['anchor_hex']['q']);
    $this->assertSame(1, $anchors['actor']['anchor_hex']['r']);
    $this->assertContains([0, 0, TRUE], $object_cells);
    $this->assertContains([0, 1, FALSE], $object_cells);
  }

  public function testDistrictCompilerRejectsInvalidFootprintsAndDuplicatePlacements(): void {
    [$district, $room] = $this->districtCompilerFixture();
    foreach ([NULL, [['q' => 1]], [['q' => '1', 'r' => 0]], [['q' => 2, 'r' => 0]]] as $footprint) {
      $invalid = $room;
      $invalid['placements'][0]['footprint'] = $footprint;
      try {
        DistrictSurfaceCompiler::compile($district, ['group' => $invalid], 'surface');
        $this->fail('Invalid object footprint was accepted.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertStringContainsString('district_surface_entity_footprint_', $exception->getMessage());
      }
    }
    $district['room_placements'][] = $district['room_placements'][0];
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('district_surface_placement_duplicate:group');
    DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');
  }

  public function testDistrictCompilerRejectsHexesAcrossDistrictParents(): void {
    [$district, $room] = $this->districtCompilerFixture();
    $room['hexes'][] = ['q' => 40, 'r' => 0];
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('district_surface_h3_identity_invalid:compiler-fixture:');
    DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');
  }

  public function testDistrictCompilerRejectsMissingGeographicOrigin(): void {
    [$district, $room] = $this->districtCompilerFixture();
    unset($district['metadata']['h3_origin']);
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('district_surface_h3_origin_missing:compiler-fixture');
    DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');
  }

  public function testDistrictCompilerRejectsAnchorOutsideSurface(): void {
    [$district, $room] = $this->districtCompilerFixture();
    $room['placements'][0]['anchor_hex'] = ['q' => 3, 'r' => 0];
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('district_surface_entity_out_of_bounds:group:object');
    DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');
  }

  public function testDistrictSurfaceNeverExpandsBeyondStandardR10Ground(): void {
    $anchor = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $ground_hexes = [];
    foreach (H3SpatialHelper::districtTacticalCells($anchor) as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($anchor, $cell);
      $ground_hexes[] = $offset + [
        'terrain_type' => 'dirt',
        'elevation_ft' => 0,
        'lighting' => 'bright_light',
      ];
    }
    $district = [
      'kind' => 'district',
      'dungeon_id' => 'site',
      'metadata' => ['h3_origin' => ['latitude' => 0.0, 'longitude' => 0.0]],
      'room_placements' => [
        [
          'placement_id' => 'ground',
          'room_id' => 'district-ground',
          'origin' => ['q' => 0, 'r' => 0],
          'rotation_steps' => 0,
          'is_level_entrance' => TRUE,
        ],
        [
          'placement_id' => 'inner',
          'room_id' => 'large-inner-room',
          'origin' => ['q' => 0, 'r' => 0],
          'rotation_steps' => 0,
          'is_level_entrance' => FALSE,
        ],
      ],
    ];
    $inner_hexes = [];
    for ($q = -50; $q <= 49; $q++) {
      for ($r = -50; $r <= 49; $r++) {
        $inner_hexes[] = ['q' => $q, 'r' => $r];
      }
    }
    $surface = DistrictSurfaceCompiler::compile($district, [
      'ground' => [
        'name' => 'District Ground',
        'room_type' => 'street',
        'hexes' => $ground_hexes,
        'entry_ports' => [[
          'hex' => ['q' => 0, 'r' => 0],
          'edge' => 0,
          'is_default' => TRUE,
        ]],
      ],
      'inner' => [
        'name' => 'Large Inner Room',
        'room_type' => 'room',
        'hexes' => $inner_hexes,
        'entry_ports' => [],
      ],
    ], 'surface');

    $this->assertCount(2401, $surface['hexes']);
  }

  public function testPublishedDistrictActorHasFlattenedH3Location(): void {
    $district = [
      'kind' => 'district',
      'dungeon_id' => 'site',
      'metadata' => ['h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0]],
      'room_placements' => [[
        'placement_id' => 'group',
        'room_id' => 'room',
        'origin' => ['q' => 5, 'r' => -2],
        'rotation_steps' => 0,
        'is_level_entrance' => TRUE,
      ]],
    ];
    $room = [
      'name' => 'Room',
      'hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'entry_ports' => [['hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
      'placements' => [[
        'instance_id' => 'guide-placement',
        'definition_ref' => ['family' => 'actor', 'definition_id' => 'guide'],
        'anchor_hex' => ['q' => 1, 'r' => 0],
        'facing' => 0,
      ]],
    ];
    $surface = DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');
    $surface = json_decode(json_encode($surface, JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
    $expected = H3SpatialHelper::projectDungeonLevelCell('site', 6, -2, 'district', $district['metadata']['h3_origin']);
    $actor = NULL;
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      foreach ((array) ($hex['objects'] ?? []) as $object) {
        if (!empty($object['anchor']) && ($object['instance_id'] ?? '') === 'guide-placement') {
          $actor = $object;
          break 2;
        }
      }
    }
    $this->assertIsArray($actor);
    $this->assertSame('guide', $actor['definition_ref']['definition_id']);
    $this->assertSame(['q' => 6, 'r' => -2, 'h3_index_res14' => $expected['h3_index']], $actor['anchor_hex']);
    $hexes = array_column($surface['hexes'], NULL, 'h3_index_res14');
    $this->assertArrayHasKey($expected['h3_index'], $hexes);
  }

  public function testDistrictCompilerStoresObjectsOnHexesAndRejectsDuplicateInstances(): void {
    $district = [
      'kind' => 'district',
      'dungeon_id' => 'site',
      'metadata' => ['h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0]],
      'room_placements' => [[
        'placement_id' => 'group',
        'room_id' => 'room',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'is_level_entrance' => TRUE,
      ]],
    ];
    $room = [
      'name' => 'Room',
      'hexes' => [['q' => 0, 'r' => 0]],
      'entry_ports' => [['hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
      'placements' => [[
        'instance_id' => 'eldric',
        'definition_ref' => ['family' => 'actor', 'definition_id' => 'eldric'],
        'anchor_hex' => ['q' => 0, 'r' => 0],
        'facing' => 0,
      ]],
    ];
    $surface = DistrictSurfaceCompiler::compile($district, ['group' => $room], 'surface');

    $this->assertArrayNotHasKey('placements', $surface);
    $this->assertArrayNotHasKey('entities', $surface);
    $this->assertArrayHasKey('district_id', $surface);
    $this->assertSame('eldric', $surface['hexes'][0]['objects'][0]['instance_id']);
    $this->assertArrayNotHasKey('room_id', $surface['hexes'][0]['objects'][0]);

    $duplicate_room = $room;
    $duplicate_room['placements'][] = $duplicate_room['placements'][0];
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('district_surface_entity_instance_duplicate');
    DistrictSurfaceCompiler::compile($district, ['group' => $duplicate_room], 'surface');
  }

  /**
   * Stair terrain uses the same native tactical cells across district layers.
   */
  public function testNorthPoleStairHexesRetainH3IdentityAcrossDistrictOrigins(): void {
    $upper_origin = ['latitude' => 90.0, 'longitude' => 0.0];
    $lower_origin = ['latitude' => 89.9998615675076, 'longitude' => 96.38115555351274];
    $upper_hexes = [[0, 0], [1, 0], [2, 0]];
    $lower_hexes = [[-6, 4], [-5, 4], [-4, 4]];

    $upper_anchor = H3SpatialHelper::latLngToH3Index(90.0, 0.0, H3SpatialHelper::TACTICAL_RESOLUTION);
    $lower_anchor = H3SpatialHelper::latLngToH3Index(
      $lower_origin['latitude'],
      $lower_origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $this->assertSame(
      H3SpatialHelper::h3CellParent($upper_anchor, H3SpatialHelper::DISTRICT_RESOLUTION),
      H3SpatialHelper::h3CellParent($lower_anchor, H3SpatialHelper::DISTRICT_RESOLUTION),
    );

    foreach ($upper_hexes as $index => [$upper_q, $upper_r]) {
      [$lower_q, $lower_r] = $lower_hexes[$index];
      $upper_cell = H3SpatialHelper::projectDungeonLevelCell(
        'north-pole-upper',
        $upper_q,
        $upper_r,
        'district',
        $upper_origin,
      );
      $lower_cell = H3SpatialHelper::projectDungeonLevelCell(
        'north-pole-lower',
        $lower_q,
        $lower_r,
        'district',
        $lower_origin,
      );
      $this->assertSame($upper_cell['h3_index'], $lower_cell['h3_index']);
    }
  }

  /**
   * Native movement uses H3 positions across district-local frames.
   */
  public function testNativeMovementUsesRealScopeAcrossRoomHexes(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT)');
    $database->query("CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT, dungeon_data TEXT)");
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, type TEXT, is_active INTEGER, location_type TEXT, location_ref TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0)");
    $first = H3SpatialHelper::projectDungeonLevelCell('site', 0, 0);
    $second = H3SpatialHelper::projectDungeonLevelCell('site', 1, 0);
    $metadata = ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']];
    foreach (['room' => $first, 'neighbor' => $second] as $room_id => $cell) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 1,
        'room_id' => $room_id,
        'contents_data' => '{}',
        'layout_data' => json_encode([
          'metadata' => $metadata,
          'hexes' => [
            [
              'q' => 0,
              'r' => 0,
              'h3_index_res14' => $cell['h3_index'],
              'terrain_type' => 'stone_floor',
              'objects' => $room_id === 'neighbor'
                ? [['category' => 'door', 'passable' => FALSE]]
                : [],
            ],
          ],
        ], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $context = json_encode([
      'hex_map' => ['metadata' => ['canonical_metadata' => ['map_context_id' => 'world']]],
    ], JSON_THROW_ON_ERROR);
    foreach (['map' => $first, 'neighbor-map' => $second] as $map_id => $cell) {
      $database->insert('dc_campaign_maps')->fields([
        'campaign_id' => 1,
        'dungeon_id' => $map_id,
        'world_id' => 'world',
        'level_id' => 0,
        'map_context_id' => 'world',
        'dungeon_data' => $context,
      ])->execute();
      $this->insertCell($database, $map_id, 0, 0, $cell['h3_index'], $cell['latitude'], $cell['longitude']);
      $database->update('dungeoncrawler_content_h3_room_cells')->fields([
        'room_id' => $map_id === 'map' ? 'room' : 'neighbor',
        'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($cell['h3_index'], 11),
      ])->condition('h3_index', $cell['h3_index'])->execute();
    }
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'type' => 'pc',
      'is_active' => 1,
      'position_h3' => $first['h3_index'],
      'position_world_id' => 'world',
      'position_level_id' => 0,
    ])->execute();
    $positions = new NativeRoomPositionResolver($database);
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn(NULL);
    $scopes = new NativeH3ScopeService(
      $database, $this->createMock(CampaignAuthorizationService::class), $runtime,
      $this->createMock(EncounterStateService::class), $this->createMock(CanonicalProjectionService::class),
      $positions, $this->createMock(NativeH3DistrictLoader::class),
    );
    $movement = new NativeHexMovementService(
      $database, $positions, $scopes, new MovementResolverService(new HexUtilityService()),
    );
    $transaction = $database->startTransaction();
    $actor_position = $positions->resolveH3(1, $first['h3_index']) + [
      'id' => 1,
      'instance_id' => 'hero',
      'world_id' => '',
      'level_id' => 0,
    ];
    self::assertArrayHasKey('error', $movement->planMove(1, 'hero', $second['h3_index'], 5, $actor_position));
    $room = json_decode((string) $database->select('dc_campaign_districts', 'r')
      ->fields('r', ['layout_data'])->condition('room_id', 'neighbor')->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $room['hexes'][0]['objects'][0]['passable'] = TRUE;
    $database->update('dc_campaign_districts')->fields([
      'layout_data' => json_encode($room, JSON_THROW_ON_ERROR),
    ])->condition('room_id', 'neighbor')->execute();
    $result = $movement->planMove(1, 'hero', $second['h3_index'], 5, $actor_position);
    self::assertSame(5, $result['cost']);
    self::assertSame('neighbor', $result['destination']['room_id']);
    self::assertSame('neighbor-map', $result['destination']['dungeon_id']);
    self::assertSame(['q' => 0, 'r' => 0], $result['destination']['local_hex']);
    self::assertSame($second['h3_index'], $result['destination']['h3_index_res14']);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 2,
      'campaign_id' => 1,
      'instance_id' => 'other',
      'is_active' => 1,
      'location_type' => 'room',
      'location_ref' => 'neighbor',
      'position_world_id' => 'world',
      'position_level_id' => 0,
      'position_h3' => $second['h3_index'],
    ])->execute();
    self::assertArrayHasKey('error', $movement->planMove(1, 'hero', $second['h3_index'], 5, $actor_position));
    $transaction->rollBack();
    $room = json_decode((string) $database->select('dc_campaign_districts', 'r')
      ->fields('r', ['layout_data'])->condition('room_id', 'neighbor')->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertFalse($room['hexes'][0]['objects'][0]['passable']);
  }

  /**
   * A cached retired worker must not process or acknowledge old jobs.
   */
  public function testRetiredHydrationWorkerDoesNotProcessJobs(): void {
    $queue = $this->getMockBuilder(H3ProjectionQueueService::class)
      ->disableOriginalConstructor()->getMock();
    $queue->expects($this->never())->method('processQueuedHydrationItem');
    $worker = new H3ProjectionHydrationQueueWorker([], 'dungeoncrawler_content.h3_projection_hydration', [], $queue);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('H3 projection hydration queue worker is retired');
    $worker->processItem(['campaign_id' => 1]);
  }

  /**
   * Native cells are indexed by their actual center, not their H3 parent.
   */
  public function testChunkIndexUpdateBackfillsOnlyNativeMappings(): void {
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new Connection(Connection::open($options), $options);
    $schema = dungeoncrawler_content_schema()['dungeoncrawler_content_h3_room_cells'];
    unset(
      $schema['fields']['h3_chunk_res11'],
      $schema['indexes']['dungeon_chunk'],
      $schema['indexes']['dungeon_chunk_role_res'],
    );
    $database->schema()->createTable('dungeoncrawler_content_h3_room_cells', $schema);
    $fine = '8e754e64992bb67';
    $chunk = H3SpatialHelper::h3CellCenterIndex($fine, 11);
    $this->assertNotSame(H3SpatialHelper::h3CellParent($fine, 11), $chunk);
    for ($q = 0; $q < 201; $q++) {
      $this->insertCell($database, 'site', $q, 0, $fine, 0.0, 0.0);
    }
    $this->insertCell($database, 'other', 0, 0, $fine, 0.0, 0.0, ['normalization' => 'published_dungeon_level_space']);

    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $database);
    \Drupal::setContainer($container);
    try {
      $sandbox = [];
      dungeoncrawler_content_update_10263($sandbox);
      $this->assertLessThan(1, $sandbox['#finished']);
      dungeoncrawler_content_update_10263($sandbox);
      $this->assertSame(1, $sandbox['#finished']);
      $this->assertSame(201, (int) $database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->condition('h3_chunk_res11', $chunk)->countQuery()->execute()->fetchField());
      $this->assertNull($database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->fields('c', ['h3_chunk_res11'])->condition('dungeon_id', 'other')->execute()->fetchField());
      $this->assertTrue($database->schema()->indexExists('dungeoncrawler_content_h3_room_cells', 'dungeon_chunk'));
      $sandbox = [];
      dungeoncrawler_content_update_10263($sandbox);
      $this->assertSame(1, $sandbox['#finished']);
      dungeoncrawler_content_update_10265();
      $this->assertTrue($database->schema()->indexExists('dungeoncrawler_content_h3_room_cells', 'dungeon_chunk_role_res'));
      dungeoncrawler_content_update_10265();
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

  /**
   * Actor moves use the target campaign room's native H3 identity.
   */
  public function testNativeRoomMovesUpdateActorH3Atomically(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT)');
    $database->query("CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT, dungeon_data TEXT, updated INTEGER)");
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, type TEXT, character_id INTEGER, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, state_data TEXT, updated INTEGER, is_active INTEGER)");
    $first = H3SpatialHelper::projectDungeonLevelCell('site', 0, 0);
    $second = H3SpatialHelper::projectDungeonLevelCell('site', 1, 0);
    $outside = H3SpatialHelper::projectDungeonLevelCell('site', 2, 0);
    $layout = [
      'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => $first['h3_index']],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => $second['h3_index'],
          'objects' => [['category' => 'door', 'passable' => FALSE, 'blocks_movement' => TRUE]]],
        ['q' => 2, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => $outside['h3_index']],
      ],
    ];
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'room',
      'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'dungeon_id' => 'runtime',
      'dungeon_data' => '{"rooms":{"room":{"hexes":[{"q":1,"r":0,"terrain":"lava"}]}}}',
      'updated' => 1,
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'id' => 3,
      'campaign_id' => 1,
      'dungeon_id' => 'newer-district',
      'dungeon_data' => '{"rooms":[]}',
      'updated' => time() + 100000,
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'id' => 2,
      'campaign_id' => 2,
      'dungeon_id' => 'other',
      'dungeon_data' => '{"rooms":[]}',
      'updated' => 1,
    ])->execute();
    $this->insertCell($database, 'runtime', 0, 0, $first['h3_index'], $first['latitude'], $first['longitude']);
    $this->insertCell($database, 'runtime', 1, 0, $second['h3_index'], $second['latitude'], $second['longitude']);
    $this->insertCell($database, 'other', 2, 0, $outside['h3_index'], $outside['latitude'], $outside['longitude']);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'type' => 'pc',
      'character_id' => 1,
      'position_h3' => $first['h3_index'],
      'state_data' => '{}',
      'updated' => 1,
      'is_active' => 1,
    ])->execute();
    $access = $this->createMock(CampaignAccessCheck::class);
    $access->method('access')->willReturn(AccessResult::allowed());
    $user = $this->createMock(AccountInterface::class);
    $user->method('id')->willReturn('1');
    $user->method('hasPermission')->willReturn(TRUE);
    $scope = $this->createMock(NativeH3ScopeService::class);
    $scope->method('forResolvedActor')->willReturnCallback(static function () use ($database, $first, $second): array {
      $actor = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
      $origin = $actor['position_h3'];
      $first_offset = H3SpatialHelper::h3CellOffset($origin, $first['h3_index']);
      $second_offset = H3SpatialHelper::h3CellOffset($origin, $second['h3_index']);
      $cells = ['room' => [
        $first['h3_index'] => implode(':', [0, 0, $first_offset['q'], $first_offset['r']]),
        $second['h3_index'] => implode(':', [1, 0, $second_offset['q'], $second_offset['r']]),
      ]];
      $room_dungeons = ['room' => 'runtime'];
      if ($database->select('dc_campaign_districts', 'r')->condition('room_id', 'nested')->countQuery()->execute()->fetchField()) {
        $cells['nested'] = [
          $second['h3_index'] => implode(':', [1, 0, $second_offset['q'], $second_offset['r']]),
        ];
        $room_dungeons['nested'] = 'runtime';
      }
      return [
        'h3_index_res14' => $actor['position_h3'],
        'level_q' => $actor['position_h3'] === $first['h3_index'] ? 0 : 1,
        'level_r' => 0,
        'display_resolution' => 14,
        'cells_by_room' => $cells,
        'room_dungeons' => $room_dungeons,
      ];
    });
    $native_movement = new NativeHexMovementService(
      $database, new NativeRoomPositionResolver($database), $scope,
      new MovementResolverService(new HexUtilityService()),
    );
    $visible_nested = FALSE;
    $room_state = $this->createMock(RoomStateService::class);
    $room_state->method('getState')->willReturnCallback(static function (int $campaign, string $room_id) use (&$visible_nested, $second): array {
      return ['state' => [
        'visible_hex_ids' => $room_id === 'nested' && $visible_nested ? [$second['h3_index']] : [],
      ]];
    });
    $controller = new CampaignEntityController(
      $database, $access, $this->createMock(CampaignAuthorizationService::class),
      $this->createMock(HazardService::class), $this->createMock(CampaignRuntimeStateStore::class), $user, $native_movement, $room_state,
    );
    $move = static fn(array $state, ?string $target_h3 = NULL): Request => new Request([], [], [], [], [], [], json_encode(
      $target_h3 !== NULL
        ? ['targetH3' => $target_h3]
        : [
          'locationType' => 'room',
          'locationRef' => 'room',
          'stateData' => $state,
        ],
      JSON_THROW_ON_ERROR,
    ));
    $blocked = $controller->moveEntity(1, 'hero', $move([], $second['h3_index']));
    $this->assertSame(422, $blocked->getStatusCode(), $blocked->getContent());
    $this->assertSame(0, (int) $database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_q'])->condition('id', 1)->execute()->fetchField());
    $layout['hexes'][1]['objects'][0]['passable'] = TRUE;
    $layout['hexes'][1]['objects'][0]['blocks_movement'] = FALSE;
    $database->update('dc_campaign_districts')->fields(['layout_data' => json_encode($layout, JSON_THROW_ON_ERROR)])
      ->condition('campaign_id', 1)->condition('room_id', 'room')->execute();
    $response = $controller->moveEntity(1, 'hero', $move([], $second['h3_index']));
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $this->assertSame('terrain:lava', json_decode($response->getContent(), TRUE)['data']['hazardEvents'][0]['instance_id']);
    $this->assertSame('{"rooms":[]}', $database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_data'])->condition('id', 3)->execute()->fetchField());
    $actor = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame($second['h3_index'], $actor['position_h3']);
    $this->assertSame(1, (int) $actor['position_q']);
    $this->assertSame($second['h3_index'], json_decode($actor['state_data'], TRUE)['placement']['hex']['h3_index_res14']);

    foreach ([['q' => 2, 'r' => 0], ['q' => 99, 'r' => 0]] as $position) {
      $response = $controller->moveEntity(1, 'hero', $move(['placement' => ['room_id' => 'room', 'hex' => $position]]));
      $this->assertSame(400, $response->getStatusCode());
      $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
    }

    $response = $controller->moveEntity(1, 'hero', $move([], $first['h3_index']));
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $actor = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame($first['h3_index'], $actor['position_h3']);
    $this->assertSame(0, (int) $actor['position_q']);
    $state = json_decode($actor['state_data'], TRUE);
    $this->assertSame(0, $state['placement']['hex']['q']);

    foreach ([
      ['locationType' => 'room', 'locationRef' => 'room'],
      [
        'locationType' => 'room',
        'locationRef' => 'room',
        'stateData' => [
          'position' => ['h3_index_res14' => $second['h3_index']],
        ],
      ],
      ['room_id' => 'room', 'q' => 1],
    ] as $body) {
      $request = new Request([], [], [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
      $response = $controller->moveEntity(1, 'hero', $request);
      $this->assertSame(400, $response->getStatusCode());
      $this->assertStringContainsString('targetH3', $response->getContent());
      $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
    }

    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'nested',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => $second['h3_index']]],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $this->insertCell($database, 'runtime', 10, 0, $second['h3_index'], $second['latitude'], $second['longitude']);
    $database->update('dungeoncrawler_content_h3_room_cells')
      ->fields(['room_id' => 'nested', 'source_q' => 1])
      ->condition('dungeon_id', 'runtime')
      ->condition('source_q', 10)
      ->execute();
    $request = new Request([], [], [], [], [], [], json_encode([
      'locationType' => 'room',
      'locationRef' => 'nested',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(500, $controller->moveEntity(1, 'hero', $request)->getStatusCode());
    $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());

    $request = new Request([], [], [], [], [], [], json_encode([
      'locationType' => 'room',
      'locationRef' => 'nested',
      'stateData' => ['placement' => ['room_id' => 'nested', 'hex' => ['q' => 0, 'r' => 0]]],
    ], JSON_THROW_ON_ERROR));
    $response = $controller->moveEntity(1, 'hero', $request);
    $this->assertSame(422, $response->getStatusCode(), $response->getContent());
    $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
    $h3_request = new Request([], [], [], [], [], [], json_encode([
      'targetH3' => $second['h3_index'],
      'locationRef' => 'untrusted-room',
    ], JSON_THROW_ON_ERROR));
    $response = $controller->moveEntity(1, 'hero', $h3_request);
    $this->assertSame(422, $response->getStatusCode(), $response->getContent());
    $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
    $visible_nested = TRUE;
    $response = $controller->moveEntity(1, 'hero', $h3_request);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $actor = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame('nested', $actor['last_room_id']);
    $this->assertSame($second['h3_index'], $actor['position_h3']);
    $this->assertSame(0, (int) $actor['position_q']);
    $this->assertSame('nested', json_decode($response->getContent(), TRUE)['data']['locationRef']);
    $bad_request = new Request([], [], [], [], [], [], json_encode([
      'targetH3' => $first['h3_index'], 'stateData' => ['placement' => ['room_id' => 'room']],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(400, $controller->moveEntity(1, 'hero', $bad_request)->getStatusCode());
    $outside_request = new Request([], [], [], [], [], [], json_encode([
      'targetH3' => '8e754e64992d6df',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(422, $controller->moveEntity(1, 'hero', $outside_request)->getStatusCode());
    $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());

    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'legacy',
      'layout_data' => '{}',
    ])->execute();
    $database->update('dc_campaign_characters')->fields([
      'location_ref' => 'legacy',
      'last_room_id' => 'legacy',
      'position_h3' => '',
    ])->condition('id', 1)->execute();
    $request = new Request([], [], [], [], [], [], json_encode([
      'locationType' => 'room',
      'locationRef' => 'legacy',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(200, $controller->moveEntity(1, 'hero', $request)->getStatusCode());
  }

  /**
   * Combat movement updates native actor and encounter positions together.
   */
  public function testCombatStrideSynchronizesNativeH3AndRollsBackOnMissingMapping(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->query("CREATE TABLE {dc_campaign_maps} (id INTEGER, campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT)");
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, state_data TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, updated INTEGER)");
    $database->query('CREATE TABLE {combat_participants} (id INTEGER PRIMARY KEY, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER)');
    $first = H3SpatialHelper::projectDungeonLevelCell('site', 0, 0);
    $second = H3SpatialHelper::projectDungeonLevelCell('site', 1, 0);
    $outside = H3SpatialHelper::projectDungeonLevelCell('site', 2, 0);
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'room',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [
          ['q' => 0, 'r' => 0, 'h3_index_res14' => $first['h3_index']],
          ['q' => 1, 'r' => 0, 'h3_index_res14' => $second['h3_index']],
          ['q' => 2, 'r' => 0, 'h3_index_res14' => $outside['h3_index']],
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_campaign_maps')->fields(['id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'runtime'])->execute();
    $this->insertCell($database, 'runtime', 0, 0, $first['h3_index'], $first['latitude'], $first['longitude']);
    $this->insertCell($database, 'runtime', 1, 0, $second['h3_index'], $second['latitude'], $second['longitude']);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'position_h3' => $first['h3_index'],
      'state_data' => json_encode([
        'placement' => [
          'h3_index' => $first['h3_index'],
          'h3_index_res14' => $first['h3_index'],
          'hex' => ['q' => 0, 'r' => 0, 'h3_index' => $first['h3_index']],
        ],
        'position' => ['q' => 0, 'r' => 0, 'h3_index' => $first['h3_index']],
      ], JSON_THROW_ON_ERROR),
      'updated' => 1,
    ])->execute();
    $database->insert('combat_participants')->fields(['id' => 4, 'position_h3' => $first['h3_index']])->execute();
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn(['participants' => [['id' => 4, 'entity_id' => 'hero']]]);
    $store->method('updateParticipant')->willReturnCallback(static function (int $id, array $fields) use ($database): bool {
      $current = $database->select('combat_participants', 'p')->fields('p')->condition('id', $id)->execute()->fetchAssoc();
      if (is_array($current) && (int) $current['position_q'] === $fields['position_q'] && (int) $current['position_r'] === $fields['position_r']) {
        return FALSE;
      }
      return (bool) $database->update('combat_participants')->fields($fields)->condition('id', $id)->execute();
    });
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $executor = new EncounterActionExecutor(
      $store,
      $this->createMock(CombatEngine::class),
      $this->createMock(MagicItemService::class),
      $this->createMock(RoomChatService::class),
      $this->createMock(CharacterStateService::class),
      $this->createMock(SpellCatalogService::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(CombatCalculator::class),
      $this->createMock(CanonicalProjectionService::class),
      new CombatResolutionContractService(),
      $logger,
    );
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('database', $database);
    \Drupal::setContainer($container);
    try {
      $game = ['active_room_id' => 'room'];
      $dungeon = [
        'entities' => [[
          'instance_id' => 'hero',
          'placement' => [
            'room_id' => 'room',
            'h3_index_res14' => $first['h3_index'],
            'hex' => ['q' => 0, 'r' => 0],
          ],
        ],
        ],
      ];
      $result = $executor->processStride(1, 'hero', [
        'to_hex' => ['q' => 1, 'r' => 0],
        'is_forced' => TRUE,
      ], $game, $dungeon, 1);
      $this->assertTrue($result['stride']);
      $actor = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
      $this->assertSame($second['h3_index'], $actor['position_h3']);
      $state = json_decode($actor['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame($second['h3_index'], $state['placement']['hex']['h3_index']);
      $this->assertSame($second['h3_index'], $state['placement']['h3_index']);
      $this->assertSame($second['h3_index'], $state['placement']['h3_index_res14']);
      $this->assertSame($second['h3_index'], $state['position']['h3_index']);
      $this->assertSame($second['h3_index'], $dungeon['entities'][0]['placement']['hex']['h3_index_res14']);
      $this->assertSame($second['h3_index'], $dungeon['entities'][0]['placement']['h3_index_res14']);
      $this->assertContains(['entity' => 'hero', 'field' => 'placement.h3_index_res14', 'to' => $second['h3_index']], $result['mutations']);
      $participant = $database->select('combat_participants', 'p')->fields('p')->condition('id', 4)->execute()->fetchAssoc();
      $this->assertSame(1, (int) $participant['position_q']);
      $old_dungeon = $dungeon;
      try {
        $executor->processStride(1, 'hero', [
          'to_hex' => ['q' => 2, 'r' => 0],
          'is_forced' => TRUE,
        ], $game, $dungeon, 1);
        $this->fail('A missing campaign H3 mapping must fail movement.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('no unique authoritative H3 mapping', $exception->getMessage());
      }
      $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
      $this->assertSame($participant, $database->select('combat_participants', 'p')->fields('p')->condition('id', 4)->execute()->fetchAssoc());
      $this->assertSame($old_dungeon, $dungeon);

      $movement = $this->createMock(MovementResolverService::class);
      $movement->method('buildMovementScope')->willReturn([]);
      $movement->method('getCreatureSpeed')->willReturn(25);
      $movement->method('isPassable')->willReturn(TRUE);
      $movement->method('calculateMovementCost')->willReturn(['cost' => 5, 'new_diagonal_count' => 1]);
      (new \ReflectionProperty(EncounterActionExecutor::class, 'movementResolver'))->setValue($executor, $movement);
      $game['turn'] = ['movement_spent' => 2, 'diagonal_count' => 0];
      $before_game = $game;
      try {
        $executor->processStride(1, 'hero', ['to_hex' => ['q' => 2, 'r' => 0]], $game, $dungeon, 1);
        $this->fail('A normal stride must also reject a missing native mapping.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('no unique authoritative H3 mapping', $exception->getMessage());
      }
      $this->assertSame($before_game, $game);
      $this->assertSame($participant, $database->select('combat_participants', 'p')->fields('p')->condition('id', 4)->execute()->fetchAssoc());
      $result = $executor->processStride(1, 'hero', ['to_hex' => ['q' => 0, 'r' => 0]], $game, $dungeon, 1);
      $this->assertTrue($result['stride']);
      $this->assertSame(5, $game['turn']['movement_spent']);
      $this->assertSame($first['h3_index'], $database->select('dc_campaign_characters', 'c')->fields('c', ['position_h3'])->condition('id', 1)->execute()->fetchField());
      $result = $executor->processStride(1, 'hero', [
        'to_hex' => ['q' => 0, 'r' => 0],
        'is_forced' => TRUE,
      ], $game, $dungeon, 1);
      $this->assertTrue($result['stride']);
      $actor = $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
      $database->delete('combat_participants')->condition('id', 4)->execute();
      try {
        $executor->processStride(1, 'hero', [
          'to_hex' => ['q' => 1, 'r' => 0],
          'is_forced' => TRUE,
        ], $game, $dungeon, 1);
        $this->fail('A missing participant must fail movement.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('participant 4 position update failed', $exception->getMessage());
      }
      $this->assertSame($actor, $database->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc());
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

  public function testNativeScopeFollowsActorWithinExplicitMapContext(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->query("CREATE TABLE {dc_campaign_maps} (id INTEGER, campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT, dungeon_data TEXT, updated INTEGER)");
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, type TEXT, is_active INTEGER, location_type TEXT, location_ref TEXT, last_room_id TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0)");
    $context = static fn(string $id): string => json_encode([
      'hex_map' => ['metadata' => ['canonical_metadata' => ['map_context_id' => $id]]],
    ], JSON_THROW_ON_ERROR);
    // Give the context map an R10 origin distinct from the actor's actual map.
    foreach (['old' => 'world', 'actual' => 'world', 'unrelated' => 'different'] as $map => $group) {
      $database->insert('dc_campaign_maps')->fields([
        'id' => $map === 'old' ? 1 : ($map === 'actual' ? 2 : 3),
        'campaign_id' => 1, 'dungeon_id' => $map, 'world_id' => 'world', 'level_id' => 0,
        'map_context_id' => $group, 'dungeon_data' => $context($group), 'updated' => 1,
      ])->execute();
    }
    $old_origin = H3SpatialHelper::projectDungeonLevelCell('old-map', 400, 400, 'district');
    $this->insertCell($database, 'old', 400, 400, $old_origin['h3_index'], $old_origin['latitude'], $old_origin['longitude']);
    $cell = H3SpatialHelper::projectDungeonLevelCell('actual', 1, 0, 'district');
    $chunk = H3SpatialHelper::h3CellCenterIndex($cell['h3_index'], 11);
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1, 'room_id' => 'actor-room',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [['q' => 0, 'r' => 0, 'h3_index_res14' => $cell['h3_index']]],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $this->insertCell($database, 'actual', 1, 0, $cell['h3_index'], $cell['latitude'], $cell['longitude']);
    $database->update('dungeoncrawler_content_h3_room_cells')
      ->fields(['room_id' => 'actor-room', 'h3_chunk_res11' => $chunk])
      ->condition('dungeon_id', 'actual')->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 10, 'campaign_id' => 1, 'instance_id' => 'hero', 'type' => 'pc', 'is_active' => 1,
      'location_type' => 'room', 'location_ref' => 'actor-room', 'last_room_id' => 'actor-room',
      'position_q' => 0, 'position_r' => 0,
      'position_h3' => $cell['h3_index'], 'position_world_id' => 'world', 'position_level_id' => 0,
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('buildCampaignAccessContext')->willReturn(['current_mode' => 'player']);
    $authorization->method('listPlayablePrincipals')->willReturn([['character_id' => 10]]);
    $authorization->method('canPlayAsCharacter')->willReturn(TRUE);
    $scope = new NativeH3ScopeService(
      $database, $authorization, $this->createMock(CampaignRuntimeStateStore::class),
      $this->createMock(EncounterStateService::class), $this->createMock(CanonicalProjectionService::class),
      new NativeRoomPositionResolver($database), $this->createMock(NativeH3DistrictLoader::class),
    );
    $result = $scope->forActor(1, 'old', 10, 99, 14, NULL, TRUE);
    self::assertSame('actual', $result['dungeon_id']);
    self::assertSame('actor-room', $result['room_id']);
    self::assertSame($cell['h3_index'], $result['h3_index_res14']);
    $graph = $this->createMock(RuntimeGraphAssemblerService::class);
    $graph->expects(self::once())->method('buildRuntimeGraph')
      ->with(1, 'actual', self::anything(), self::callback(static fn(array $options): bool =>
        $options['active_room_id'] === 'actor-room' && $options['h3_scope']['dungeon_id'] === 'actual'))
      ->willReturn(['active_room_id' => 'actor-room']);
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(99);
    $controller = $this->getMockBuilder(HexMapController::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getLogger', 'currentUser', 'nativeH3ScopeService', 'normalizeDungeonPayload'])
      ->getMock();
    $controller->method('getLogger')->willReturn($this->createMock(LoggerInterface::class));
    $controller->method('currentUser')->willReturn($account);
    $controller->method('nativeH3ScopeService')->willReturn($scope);
    $controller->expects(self::once())->method('normalizeDungeonPayload')
      ->with(self::anything(), self::callback(static fn(array $context): bool =>
        $context['map_id'] === 'actual' && $context['room_id'] === 'actor-room'))
      ->willReturn(['active_room_id' => 'actor-room', 'rooms' => ['actor-room' => []]]);
    $requests = new RequestStack();
    $requests->push(Request::create('/api/map/visual-state?campaign_id=1&character_id=10'));
    (new \ReflectionProperty(HexMapController::class, 'database'))->setValue($controller, $database);
    (new \ReflectionProperty(HexMapController::class, 'requestStack'))->setValue($controller, $requests);
    (new \ReflectionProperty(HexMapController::class, 'runtimeGraphAssembler'))->setValue($controller, $graph);
    $payload = (new \ReflectionMethod($controller, 'loadDungeonPayload'))->invoke($controller, [
      'campaign_id' => 1, 'character_id' => 10, 'map_id' => 'old',
    ]);
    self::assertSame('actual', $payload['_native_h3_scope']['dungeon_id']);
    try {
      $scope->forActor(1, 'unrelated', 10, 99, 14, NULL, TRUE);
      self::fail('An unrelated map context must not follow the actor.');
    }
    catch (AccessDeniedHttpException $exception) {
      self::assertStringContainsString('requested map context', $exception->getMessage());
    }
    try {
      $scope->forActor(1, 'old', 10, 99);
      self::fail('Strict dungeon scope must remain strict.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('no unique authoritative H3 mapping', $exception->getMessage());
    }
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturn(['phase' => 'encounter', 'encounter_id' => 9]);
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('tryGetState')->willReturn([
      'campaign_id' => 1, 'map_id' => 'old', 'room_id' => 'actor-room', 'status' => 'active',
      'participants' => [['entity_id' => 'hero', 'position_q' => 0, 'position_r' => 0]],
    ]);
    $projection = $this->createMock(CanonicalProjectionService::class);
    $projection->method('findEncounterParticipantByEntityId')
      ->willReturn(['entity_id' => 'hero', 'position_q' => 0, 'position_r' => 0]);
    $combat_scope = new NativeH3ScopeService(
      $database, $authorization, $runtime, $encounters, $projection,
      new NativeRoomPositionResolver($database), $this->createMock(NativeH3DistrictLoader::class),
    );
    try {
      $combat_scope->forActor(1, 'old', 10, 99, 14, NULL, TRUE);
      self::fail('An encounter cannot silently change its map.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('outside encounter map', $exception->getMessage());
    }
  }

  /**
   * Scope follows authorized actor and live combat position within one map.
   */
  public function testNativeChunkScopeUsesAuthorizedActorAndCombatPosition(): void {
    [, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT)');
    $database->query("CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT, dungeon_data TEXT DEFAULT '{}')");
    $database->query("CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, type TEXT, is_active INTEGER, location_type TEXT, location_ref TEXT, last_room_id TEXT, position_q INTEGER, position_r INTEGER, position_h3 TEXT DEFAULT '', position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0)");
    $first = H3SpatialHelper::projectDungeonLevelCell('site', 0, 0);
    $origin = H3SpatialHelper::h3CellCenterIndex($first['h3_index'], 11);
    $nearby = H3SpatialHelper::r11ChunkAndNeighbors($origin);
    $neighbor_center = H3SpatialHelper::h3CellCenter($nearby[1]);
    $neighbor_cell = H3SpatialHelper::latLngToH3Index($neighbor_center['latitude'], $neighbor_center['longitude'], 14);
    $distant_candidates = array_values(array_diff(H3SpatialHelper::h3GridDisk($origin, 2), $nearby));
    $distant = array_values(array_filter($distant_candidates, static fn(string $chunk): bool => H3SpatialHelper::h3GridDistance($chunk, $nearby[1]) > 1))[0];
    $distant_center = H3SpatialHelper::h3CellCenter($distant);
    $distant_cell = H3SpatialHelper::latLngToH3Index($distant_center['latitude'], $distant_center['longitude'], 14);
    $this->assertSame($distant, H3SpatialHelper::h3CellCenterIndex($distant_cell, 11));
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 1, 'dungeon_id' => 'runtime', 'world_id' => 'world', 'level_id' => 0, 'map_context_id' => 'world'])->execute();
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 2, 'dungeon_id' => 'other', 'world_id' => 'world', 'level_id' => 0, 'map_context_id' => 'world'])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'room',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [
          ['q' => 0, 'r' => 0, 'h3_index_res14' => $first['h3_index']],
          ['q' => 1, 'r' => 0, 'h3_index_res14' => $distant_cell],
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'neighbor',
      'name' => 'Neighbor',
      'layout_data' => '{}',
      'contents_data' => '{}',
    ])->execute();
    $this->insertCell($database, 'runtime', 0, 0, $first['h3_index'], $first['latitude'], $first['longitude']);
    $this->insertCell($database, 'runtime', 1, 0, $distant_cell, $distant_center['latitude'], $distant_center['longitude']);
    $this->insertCell($database, 'runtime', 2, 0, $neighbor_cell, $neighbor_center['latitude'], $neighbor_center['longitude']);
    $database->update('dungeoncrawler_content_h3_room_cells')->fields(['room_id' => 'neighbor'])
      ->condition('dungeon_id', 'runtime')->condition('source_q', 2)->execute();
    $this->insertCell($database, 'other', 0, 0, $first['h3_index'], $first['latitude'], $first['longitude']);
    $database->update('dungeoncrawler_content_h3_room_cells')->fields(['room_id' => 'foreign'])
      ->condition('dungeon_id', 'other')->execute();
    foreach ([[$first['h3_index'], $origin], [$distant_cell, $distant], [$neighbor_cell, $nearby[1]]] as [$h3, $chunk]) {
      $database->update('dungeoncrawler_content_h3_room_cells')->fields(['h3_chunk_res11' => $chunk])
        ->condition('h3_index', $h3)->execute();
    }
    $database->insert('dc_campaign_characters')->fields([
      'id' => 10,
      'campaign_id' => 1,
      'instance_id' => 'hero',
      'type' => 'pc',
      'is_active' => 1,
      'location_type' => 'room',
      'location_ref' => 'room',
      'last_room_id' => 'room',
      'position_q' => 0,
      'position_r' => 0,
      'position_h3' => $first['h3_index'],
      'position_world_id' => 'world',
      'position_level_id' => 0,
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('buildCampaignAccessContext')->willReturn(['current_mode' => 'player']);
    $authorization->method('listPlayablePrincipals')->willReturn([['character_id' => 10]]);
    $authorization->method('canPlayAsCharacter')->willReturn(TRUE);
    $runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime->method('loadGameState')->willReturnCallback(static function (): ?array {
      static $calls = 0;
      return $calls++ === 0 ? NULL : ['phase' => 'encounter', 'encounter_id' => 9];
    });
    $encounters = $this->createMock(EncounterStateService::class);
    $encounter = [
      'campaign_id' => 1,
      'map_id' => 'runtime',
      'room_id' => 'room',
      'status' => 'active',
      'participants' => [['id' => 4, 'entity_id' => 'hero', 'position_q' => 1, 'position_r' => 0]],
    ];
    $encounters->method('tryGetState')->willReturnCallback(static function () use (&$encounter): array {
      return $encounter;
    });
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $projection = new CanonicalProjectionService($this->createMock(CombatEncounterStore::class), $this->createMock(CharacterStateService::class), $logger);
    $scope = new NativeH3ScopeService($database, $authorization, $runtime, $encounters, $projection, new NativeRoomPositionResolver($database), $this->createMock(\Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader::class));
    try {
      $scope->forActor(1, 'runtime', 11, 99);
      $this->fail('A different actor must not be used as the scope center.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertTrue(TRUE);
    }
    $initial = $scope->forActor(1, 'runtime', 10, 99);
    $this->assertSame($origin, $initial['h3_chunk_res11']);
    $this->assertSame([0, 0], [$initial['level_q'], $initial['level_r']]);
    $this->assertSame($nearby, $initial['chunks']);
    $this->assertArrayHasKey($first['h3_index'], $initial['cells_by_room']['room']);
    $this->assertArrayNotHasKey($distant_cell, $initial['cells_by_room']['room']);
    $this->assertArrayHasKey($neighbor_cell, $initial['cells_by_room']['neighbor']);
    $tactical_offset = H3SpatialHelper::h3CellOffset($first['h3_index'], $neighbor_cell);
    $this->assertSame([2, 0, $tactical_offset['q'], $tactical_offset['r']], NativeH3ScopeService::cellCoordinates($initial['cells_by_room']['neighbor'][$neighbor_cell]));
    $this->assertSame('runtime', $initial['room_dungeons']['neighbor']);
    $this->assertArrayNotHasKey('foreign', $initial['cells_by_room']);

    $district_runtime = $this->createMock(CampaignRuntimeStateStore::class);
    $district_runtime->method('loadGameState')->willReturn(NULL);
    $district_scope_service = new NativeH3ScopeService(
      $database,
      $authorization,
      $district_runtime,
      $encounters,
      $projection,
      new NativeRoomPositionResolver($database),
      $this->createMock(\Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader::class),
    );
    $district_scope = $district_scope_service->forActor(1, 'runtime', 10, 99, 9);
    $district_origin = H3SpatialHelper::h3CellParent($first['h3_index'], 9);
    $district_cell = H3SpatialHelper::h3CellParent($neighbor_cell, 9);
    $district_offset = H3SpatialHelper::h3CellOffset($district_origin, $district_cell);
    $this->assertSame(9, $district_scope['display_resolution']);
    $this->assertSame([2, 0, $district_offset['q'], $district_offset['r']], NativeH3ScopeService::cellCoordinates($district_scope['cells_by_room']['neighbor'][$neighbor_cell]));

    $combat = $scope->forActor(1, 'runtime', 10, 99);
    $this->assertSame($distant_cell, $combat['h3_index_res14']);
    $this->assertSame([1, 0], [$combat['level_q'], $combat['level_r']]);
    $this->assertSame($distant, $combat['h3_chunk_res11']);
    $this->assertArrayNotHasKey($first['h3_index'], $combat['cells_by_room']['room']);
    $this->assertArrayNotHasKey('neighbor', $combat['cells_by_room']);

    $database->update('dc_campaign_characters')->fields(['position_q' => 0.5])
      ->condition('campaign_id', 1)->condition('id', 10)->execute();
    try {
      $scope->forActor(1, 'runtime', 10, 99);
      $this->fail('A fractional actor position must not select a different cell.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('invalid room position', $exception->getMessage());
    }
    $database->update('dc_campaign_characters')->fields(['position_q' => 0])
      ->condition('campaign_id', 1)->condition('id', 10)->execute();

    foreach ([0.5, TRUE] as $invalid_coordinate) {
      $encounter['participants'][0]['position_r'] = $invalid_coordinate;
      try {
        $scope->forActor(1, 'runtime', 10, 99);
        $this->fail('An invalid combat position must not select a different cell.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('invalid combat map position', $exception->getMessage());
      }

      try {
        $scope->forActor(1, 'runtime', 10, 99, 12);
        $this->fail('Undesignated display resolutions must be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString('Unsupported H3 display resolution', $exception->getMessage());
      }
    }
    $encounter['participants'][0]['position_r'] = 0;

    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 2, 'dungeon_id' => 'runtime'])->execute();
    try {
      $scope->forActor(1, 'runtime', 10, 99);
      $this->fail('A dungeon ID shared across campaigns must be rejected.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('missing or ambiguous', $exception->getMessage());
    }
    $database->delete('dc_campaign_maps')->condition('campaign_id', 2)->condition('dungeon_id', 'runtime')->execute();

    $extra_chunk = H3SpatialHelper::r11ChunkAndNeighbors($distant)[1];
    $extra_center = H3SpatialHelper::h3CellCenter($extra_chunk);
    $extra_cell = H3SpatialHelper::latLngToH3Index($extra_center['latitude'], $extra_center['longitude'], 14);
    $this->insertCell($database, 'runtime', 10, 0, $extra_cell, $extra_center['latitude'], $extra_center['longitude']);
    $database->update('dungeoncrawler_content_h3_room_cells')
      ->fields(['room_id' => 'foreign', 'h3_chunk_res11' => $extra_chunk])
      ->condition('dungeon_id', 'runtime')->condition('h3_index', $extra_cell)->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 2,
      'room_id' => 'foreign',
      'layout_data' => '{}',
    ])->execute();
    try {
      $scope->forActor(1, 'runtime', 10, 99);
      $this->fail('A scoped mapping must not reference another campaign room.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('missing room authority', $exception->getMessage());
    }
    $database->update('dungeoncrawler_content_h3_room_cells')->fields(['room_id' => 'near'])
      ->condition('dungeon_id', 'runtime')->condition('h3_index', $extra_cell)->execute();
    foreach ([1, 2] as $copy) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 1,
        'room_id' => 'near',
        'layout_data' => '{}',
      ])->execute();
    }
    try {
      $scope->forActor(1, 'runtime', 10, 99);
      $this->fail('Duplicate campaign room authority must be rejected.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('ambiguous', $exception->getMessage());
    }
  }

  /**
   * Native graph scope retains both ends of in-scope boundary connectors.
   */
  public function testNativeGraphScopeLoadsScopedRoomsAndBoundaryEndpoints(): void {
    $a = '8e754e64992d6df';
    $b = H3SpatialHelper::h3CellAtOffset($a, 1, 0);
    $outside = H3SpatialHelper::h3CellAtOffset($a, 2, 0);
    $connections = [
      [
        'connection_id' => 'outbound',
        'dungeon_id' => 'map',
        'to_dungeon_id' => 'other-map',
        'from_room_id' => 'a',
        'to_room_id' => 'boundary-a',
        'from_h3_index_res14' => $a,
        'to_h3_index_res14' => $outside,
      ],
      [
        'connection_id' => 'inbound',
        'dungeon_id' => 'map',
        'from_room_id' => 'boundary-b',
        'to_room_id' => 'b',
        'from_h3_index_res14' => $outside,
        'to_h3_index_res14' => $b,
      ],
      [
        'connection_id' => 'far',
        'dungeon_id' => 'map',
        'from_room_id' => 'a',
        'to_room_id' => 'far',
        'from_h3_index_res14' => $outside,
        'to_h3_index_res14' => $b,
      ],
      [
        'connection_id' => 'outside',
        'dungeon_id' => 'map',
        'from_room_id' => 'b',
        'to_room_id' => 'not-loaded',
        'from_h3_index_res14' => $outside,
        'to_h3_index_res14' => $b,
      ],
      [
        'connection_id' => 'active-unscoped',
        'dungeon_id' => 'map',
        'from_room_id' => 'a',
        'to_room_id' => 'remote',
        'from_h3_index_res14' => $outside,
        'to_h3_index_res14' => $outside,
      ],
      [
        'connection_id' => 'neighbor-local',
        'dungeon_id' => 'other-map',
        'from_room_id' => 'b',
        'to_room_id' => 'boundary-b',
        'from_h3_index_res14' => $b,
        'to_h3_index_res14' => $outside,
      ],
    ];
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, name TEXT)');
    $database->query("CREATE TABLE {dc_campaign_connections} (campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT DEFAULT '', from_level_id INTEGER DEFAULT 0, to_level_id INTEGER DEFAULT 0, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, state TEXT, travel_cost INTEGER, is_discovered INTEGER, is_passable INTEGER, created INTEGER)");
    $room_cells = ['a' => $a, 'b' => $b, 'boundary-a' => $outside, 'boundary-b' => $outside, 'far' => $b];
    foreach ($room_cells as $id => $cell) {
      $hexes = [['q' => 0, 'r' => 0, 'h3_index_res14' => $cell]];
      if ($id === 'a') {
        $hexes[] = ['q' => 1, 'r' => 0, 'h3_index_res14' => $outside];
      }
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 1,
        'room_id' => $id,
        'name' => $id,
        'layout_data' => json_encode([
          'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
          'hexes' => $hexes,
        ], JSON_THROW_ON_ERROR),
        'contents_data' => '{}',
      ])->execute();
    }
    foreach ($connections as $index => $connection) {
      $database->insert('dc_campaign_connections')->fields($connection + [
        'campaign_id' => 1,
        'created' => $index,
        'is_discovered' => 1,
        'is_passable' => 1,
      ])->execute();
    }
    $graph = new RuntimeGraphAssemblerService($database, $this->createMock(GraphVersionService::class));
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('logger.factory', $logger);
    \Drupal::setContainer($container);
    try {
      $result = $graph->buildRuntimeGraph(1, 'map', [], [
        'active_room_id' => 'a',
        'room_scope_depth' => 1,
        'h3_scope' => ['cells_by_room' => ['a' => [$a => []], 'b' => [$b => []]]],
      ]);
      $loaded = $result['room_ids'];
      sort($loaded);
      $this->assertSame(['a', 'b', 'boundary-a', 'boundary-b'], $loaded);
      $this->assertSame(['outbound', 'inbound'], array_column($result['connections'], 'connection_id'));
      $this->assertNotContains('active-unscoped', array_column($result['connections'], 'connection_id'));
      $this->assertNotContains('not-loaded', $result['room_ids']);
      $controller = (new \ReflectionClass(HexMapController::class))->newInstanceWithoutConstructor();
      $linked = (new \ReflectionMethod($controller, 'ensureConnectionsHaveLinkedHexes'))->invoke(
        $controller,
        $result['rooms'],
        $result['connections'],
        'a',
      );
      $this->assertSame(['outbound', 'inbound'], array_column($linked, 'connection_id'));
      $this->assertSame(['q' => 0, 'r' => 0], $linked[0]['to_hex']);

      $composed = $graph->buildRuntimeGraph(1, 'map', [], [
        'active_room_id' => 'a',
        'h3_scope' => [
          'cells_by_room' => ['a' => [$a => []], 'b' => [$b => []]],
          'dungeon_ids' => ['map', 'other-map'],
        ],
      ]);
      $this->assertSame(['outbound', 'inbound', 'neighbor-local'], array_column($composed['connections'], 'connection_id'));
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

  /**
   * Projects the selected canonical placement, not current indexed rows.
   */
  public function testProjectionUsesPlacedDungeonCoordinates(): void {
    [$service, $database] = $this->fixture();
    $origin = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $placed_a = H3SpatialHelper::projectDungeonLevelCell('site', 5, -2, 'district');
    $placed_b = H3SpatialHelper::projectDungeonLevelCell('site', 5, -1, 'district');
    $this->insertCell($database, 'site', 5, -2, $origin, 1.0, 2.0);
    $room = [
      'hexes' => [
        ['q' => 0, 'r' => 0, 'h3_index' => $origin, 'lat' => 99.0, 'lng' => 99.0],
        ['q' => 1, 'r' => 0, 'h3_index_res14' => $origin],
      ],
    ];
    $placement = [
      'placement_id' => 'placed',
      'version_id' => 'version',
      'origin' => ['q' => 5, 'r' => -2],
      'rotation_steps' => 1,
    ];

    $result = (new \ReflectionMethod($service, 'withProjectedH3RoomHexes'))
      ->invoke($service, 'site', $room, $placement, 'district');

    $this->assertSame($placed_a['h3_index'], $result['hexes'][0]['h3_index']);
    $this->assertSame($placed_a['h3_index'], $result['hexes'][0]['h3_index_res14']);
    $this->assertSame($placed_a['latitude'], $result['hexes'][0]['lat']);
    $this->assertSame($placed_a['longitude'], $result['hexes'][0]['lng']);
    $this->assertSame($placed_b['h3_index'], $result['hexes'][1]['h3_index']);
    $this->assertSame($placed_b['latitude'], $result['hexes'][1]['lat']);
    $this->assertSame($placed_b['longitude'], $result['hexes'][1]['lng']);
  }

  public function testNativePositionResolvesRotatedRoomToIndexedLevelFrame(): void {
    [$service, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT)');
    $database->query("CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT, source_dungeon_id TEXT DEFAULT '')");
    $placement = [
      'placement_id' => 'placed',
      'room_id' => 'room',
      'version_id' => 'version',
      'origin' => ['q' => 5, 'r' => -2],
      'rotation_steps' => 1,
    ];
    $room = (new \ReflectionMethod($service, 'withProjectedH3RoomHexes'))
      ->invoke($service, 'site', [
        'hexes' => [['q' => -2, 'r' => 3], ['q' => 1, 'r' => 0]],
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
      ], $placement, 'district');
    $service->persistPublishedCampaignSparseH3Mappings(
      'runtime', [$service->buildPublishedCampaignSparseH3Room($placement, $room)], 42
    );
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 1, 'dungeon_id' => 'runtime', 'world_id' => 'world', 'level_id' => 0, 'map_context_id' => 'world', 'source_dungeon_id' => 'site'])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1, 'room_id' => 'placed',
      'layout_data' => json_encode($room, JSON_THROW_ON_ERROR),
    ])->execute();

    $positions = new NativeRoomPositionResolver($database);
    $cell = H3SpatialHelper::projectDungeonLevelCell('site', 5, -1, 'district')['h3_index'];
    $this->assertSame([
      'h3_index' => $cell,
      'dungeon_id' => 'runtime',
      'level_q' => 5,
      'level_r' => -1,
    ], $positions->resolveWithDungeon(1, 'placed', 1, 0));
    $this->assertSame($cell, $positions->resolve(1, 'placed', 1, 0, 'runtime'));
    $transform = ['origin' => ['q' => 5, 'r' => -2], 'rotation_steps' => 1];
    $this->assertSame($transform, $positions->resolveLevelPlacement(1, 'placed'));
    $room['metadata']['campaign_source']['level_placement'] = $transform;
    $room['hexes'] = [$room['hexes'][0]];
    $database->update('dc_campaign_districts')->fields(['layout_data' => json_encode($room, JSON_THROW_ON_ERROR)])
      ->condition('room_id', 'placed')->execute();
    $this->assertSame($transform, $positions->resolveLevelPlacement(1, 'placed'));
    unset($room['metadata']['campaign_source']['level_placement']);
    $database->update('dc_campaign_districts')->fields(['layout_data' => json_encode($room, JSON_THROW_ON_ERROR)])
      ->condition('room_id', 'placed')->execute();
    $this->expectExceptionMessage('insufficient mapped cells to recover its level orientation');
    $positions->resolveLevelPlacement(1, 'placed');
  }

  /**
   * Runtime mappings retain native provenance without a fixed metric size.
   */
  public function testNativePublishedCellsArePersistedForCampaign(): void {
    [$service, $database] = $this->fixture();
    $cell = H3SpatialHelper::projectDungeonLevelCell('site', 0, 0);
    $this->insertCell($database, 'site', 0, 0, $cell['h3_index'], $cell['latitude'], $cell['longitude']);
    $placement = [
      'placement_id' => 'placed',
      'room_id' => 'room',
      'version_id' => 'version',
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
    ];
    $room = (new \ReflectionMethod($service, 'withProjectedH3RoomHexes'))
      ->invoke($service, 'site', ['hexes' => [['q' => 0, 'r' => 0]]], $placement, 'dungeon');
    $sparse = $service->buildPublishedCampaignSparseH3Room($placement, $room);
    $service->persistPublishedCampaignSparseH3Mappings('runtime', [$sparse], 42);

    $anchor = $database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->fields('a')->condition('dungeon_id', 'runtime')->execute()->fetchAssoc();
    $row = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c')->condition('dungeon_id', 'runtime')->execute()->fetchAssoc();
    $this->assertSame($cell['h3_index'], $anchor['h3_index']);
    $this->assertSame($cell['h3_index'], $row['h3_index']);
    $this->assertSame(H3SpatialHelper::h3CellCenterIndex($cell['h3_index'], 11), $row['h3_chunk_res11']);
    $this->assertNull($anchor['hex_size_meters']);
    foreach ([$anchor, $row] as $mapping) {
      $metadata = json_decode($mapping['metadata'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('native_h3_level_space', $metadata['normalization']);
      $this->assertSame('canonical_room_placement', $metadata['h3_index_source']);
    }

    $queue = $this->getMockBuilder(H3ProjectionQueueService::class)
      ->disableOriginalConstructor()->getMock();
    (new \ReflectionProperty(H3ProjectionQueueService::class, 'database'))->setValue($queue, $database);
    (new \ReflectionMethod($queue, 'projectRoomCoverageFromCanonical'))
      ->invoke($queue, 'runtime', 'placed');
    $hydrated = $database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->fields('a')->condition('dungeon_id', 'runtime')->execute()->fetchAssoc();
    $this->assertNull($hydrated['hex_size_meters']);
    $this->assertSame($cell['h3_index'], $hydrated['h3_index']);
  }

  /**
   * Scope loading uses the campaign writer and preserves an existing instance.
   */
  public function testDistrictScopeUsesRealCampaignProjectionAndRollsBackFailure(): void {
    [$rooms, $database] = $this->fixture();
    $database->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $database->query("CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT DEFAULT '', level_id INTEGER DEFAULT 0, map_context_id TEXT, source_dungeon_id TEXT, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, created INTEGER, updated INTEGER, CHECK (dungeon_id != 'failure-runtime'))");
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, type TEXT, is_active INTEGER, location_type TEXT, location_ref TEXT, last_room_id TEXT, position_q INTEGER, position_r INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT, dungeon_payload TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_connections} (dungeon_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, name TEXT)');
    $database->query('CREATE TABLE {dc_campaign_connections} (campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, state TEXT, travel_cost INTEGER, is_discovered INTEGER, is_passable INTEGER, created INTEGER)');
    $database->insert('dc_campaigns')->fields(['id' => 1])->execute();

    $origin = H3SpatialHelper::projectDungeonLevelCell('current', 0, 0, 'district');
    $chunk = H3SpatialHelper::h3CellCenterIndex($origin['h3_index'], 11);
    $context = ['map_context_id' => 'synthetic-world'];
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 1, 'dungeon_id' => 'current-runtime',
      'dungeon_data' => json_encode(['hex_map' => ['metadata' => ['canonical_metadata' => $context]]], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1, 'room_id' => 'current-room',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => $origin['h3_index']]],
      ], JSON_THROW_ON_ERROR),
      'contents_data' => '{}',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 10, 'campaign_id' => 1, 'instance_id' => 'hero', 'type' => 'pc', 'is_active' => 1,
      'location_type' => 'room', 'location_ref' => 'current-room', 'last_room_id' => 'current-room',
      'position_q' => 0, 'position_r' => 0,
    ])->execute();
    $this->insertCell($database, 'current-runtime', 0, 0, $origin['h3_index'], $origin['latitude'], $origin['longitude']);
    $database->update('dungeoncrawler_content_h3_room_cells')
      ->fields(['room_id' => 'current-room', 'h3_chunk_res11' => $chunk])
      ->condition('dungeon_id', 'current-runtime')->execute();

    $sources = [];
    foreach (['neighbor' => 1, 'failure' => 2] as $id => $q) {
      $placement = ['placement_id' => $id . '-placement', 'room_id' => $id . '-room',
        'version_id' => $id . '-room-version', 'origin' => ['q' => $q, 'r' => 0], 'rotation_steps' => 0,
        'is_level_entrance' => TRUE];
      $aggregate = ['dungeon_id' => $id, 'kind' => 'district', 'name' => $id, 'description' => '',
        'metadata' => $context, 'room_placements' => [$placement]];
      $source_room = [
        'room_id' => $placement['room_id'],
        'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor']],
        'entry_ports' => [['port_id' => 'entry', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
      ];
      $aggregate['metadata']['compiled_surface'] = DistrictSurfaceCompiler::compile(
        $aggregate, [$placement['placement_id'] => $source_room], $placement['placement_id']
      );
      $sources[$id] = [
        'source' => ['kind' => 'published_dungeon', 'dungeon_id' => $id, 'version_id' => $id . '-version'],
        'aggregate' => $aggregate, 'entrance_placement' => $placement, 'version_row' => ['version' => '1.0.0'],
        'room_versions_by_placement' => [$placement['placement_id'] => [
          'room' => $source_room,
          'row' => ['version_id' => $placement['version_id'], 'version' => '1.0.0'],
        ]],
      ];
      $database->insert('dungeoncrawler_content_dungeons')->fields(['dungeon_id' => $id, 'published_version_id' => $id . '-version'])->execute();
      $database->insert('dungeoncrawler_content_dungeon_versions')->fields([
        'version_id' => $id . '-version', 'dungeon_payload' => json_encode($aggregate, JSON_THROW_ON_ERROR),
      ])->execute();
      $cell = H3SpatialHelper::projectDungeonLevelCell($id, $q, 0, 'district');
      $this->insertCell($database, $id, $q, 0, $cell['h3_index'], $cell['latitude'], $cell['longitude']);
      if ($id === 'neighbor') {
        $database->update('dungeoncrawler_content_h3_room_cells')->fields(['h3_chunk_res11' => $chunk])
          ->condition('dungeon_id', $id)->execute();
      }
    }

    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->exactly(4))->method('resolvePublishedDungeonSource')
      ->willReturnCallback(static fn(array $source): array => $sources[$source['dungeon_id']]);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnOnConsecutiveCalls('neighbor-runtime', 'failure-runtime');
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(42);
    $initialization = (new \ReflectionClass(CampaignInitializationService::class))->newInstanceWithoutConstructor();
    foreach ([
      'database' => $database, 'time' => $time, 'uuid' => $uuid,
      'runtimeCanonicalContentResolver' => $resolver, 'canonicalRoomProjection' => $rooms,
      'connectorDefinitionService' => $this->createMock(ExitConnectorAuthorityService::class),
    ] as $property => $value) {
      (new \ReflectionProperty(CampaignInitializationService::class, $property))->setValue($initialization, $value);
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('buildCampaignAccessContext')->willReturn(['current_mode' => 'player']);
    $authorization->method('listPlayablePrincipals')->willReturn([['character_id' => 10]]);
    $authorization->method('canPlayAsCharacter')->willReturn(TRUE);
    $scope = new NativeH3ScopeService(
      $database, $authorization, $this->createMock(CampaignRuntimeStateStore::class),
      $this->createMock(EncounterStateService::class), $this->createMock(CanonicalProjectionService::class),
      new NativeRoomPositionResolver($database),
      $this->createMock(NativeH3DistrictLoader::class),
    );
    $first = $scope->forActor(1, 'current-runtime', 10, 99);
    $this->assertSame([0, 0], [$first['level_q'], $first['level_r']]);
    $this->assertContains('neighbor-runtime', $first['dungeon_ids']);
    $this->assertArrayHasKey('neighbor-placement', $first['cells_by_room']);
    $neighbor_cell = H3SpatialHelper::projectDungeonLevelCell('neighbor', 1, 0, 'district')['h3_index'];
    $this->assertArrayHasKey($neighbor_cell, $first['cells_by_room']['neighbor-placement']);
    $runtime_data = json_decode($database->query("SELECT dungeon_data FROM {dc_campaign_maps} WHERE dungeon_id = 'neighbor-runtime'")->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($context['map_context_id'], $runtime_data['hex_map']['metadata']['canonical_metadata']['map_context_id']);
    $this->assertSame($chunk, $database->query("SELECT h3_chunk_res11 FROM {dungeoncrawler_content_h3_room_cells} WHERE dungeon_id = 'neighbor-runtime'")->fetchField());
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('logger.factory', $logger);
    \Drupal::setContainer($container);
    try {
      $graph = (new RuntimeGraphAssemblerService($database, $this->createMock(GraphVersionService::class)))
        ->buildRuntimeGraph(1, 'current-runtime', [], ['active_room_id' => 'current-room', 'h3_scope' => $first]);
      $this->assertContains('current-room', $graph['room_ids']);
      $this->assertContains('neighbor-placement', $graph['room_ids']);
      $movement = new MovementResolverService(new HexUtilityService());
      $movement_scope = $movement->buildNativeH3MovementScope($first, $graph['rooms']);
      $this->assertSame([
        'room_id' => 'neighbor-placement',
        'local_hex' => ['q' => 1, 'r' => 0],
        'passable' => TRUE,
        'h3_index_res14' => $neighbor_cell,
        'dungeon_id' => 'neighbor-runtime',
      ], $movement->resolveLevelMovementDestination(['q' => 1, 'r' => 0], $movement_scope));
      $from = ['q' => $first['level_q'], 'r' => $first['level_r']];
      $to = ['q' => 1, 'r' => 0];
      $this->assertSame(['cost' => 5, 'new_diagonal_count' => 0], $movement->calculateMovementPathCost(
        [$from, $to], $from, $to, $movement_scope, 5
      ));
      $movement_scope['indexed_owners']['1:0']['object_blocked'] = TRUE;
      $this->assertSame(['error' => 'Movement path is blocked.'], $movement->calculateMovementPathCost(
        [$from, $to], $from, $to, $movement_scope, 5
      ));
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
    $database->update('dc_campaign_district_states')->fields(['is_cleared' => 1])
      ->condition('room_id', 'neighbor-placement')->execute();
    $second = $scope->forActor(1, 'current-runtime', 10, 99);
    $this->assertSame($first['cells_by_room'], $second['cells_by_room']);
    $this->assertSame(1, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_maps} WHERE source_dungeon_id = 'neighbor'")->fetchField());
    $this->assertSame(1, (int) $database->query("SELECT is_cleared FROM {dc_campaign_district_states} WHERE room_id = 'neighbor-placement'")->fetchField());
    $this->assertSame('neighbor-runtime', $initialization->instantiateOrReusePublishedDungeonIntoCampaign(1, $sources['neighbor']['source']));
    try {
      $initialization->instantiatePublishedDungeonIntoCampaign(1, $sources['neighbor']['source'], 'duplicate-runtime');
      $this->fail('A direct projection must not replace the existing campaign room.');
    }
    catch (RuntimeGenerationException $exception) {
      $this->assertSame('campaign_source_placement_id_conflict', $exception->getMessage());
    }
    $this->assertSame(1, (int) $database->query("SELECT is_cleared FROM {dc_campaign_district_states} WHERE room_id = 'neighbor-placement'")->fetchField());

    $database->update('dungeoncrawler_content_h3_room_cells')->fields(['h3_chunk_res11' => $chunk])
      ->condition('dungeon_id', 'failure')->execute();
    try {
      $scope->forActor(1, 'current-runtime', 10, 99);
      $this->fail('A failed dungeon write must roll back district projection.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('CHECK constraint failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_districts} WHERE room_id = 'failure-placement'")->fetchField());
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_district_states} WHERE room_id = 'failure-placement'")->fetchField());
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_maps} WHERE dungeon_id = 'failure-runtime'")->fetchField());
    $this->assertSame(0, (int) $database->query("SELECT COUNT(*) FROM {dungeoncrawler_content_h3_room_anchors} WHERE dungeon_id = 'failure-runtime'")->fetchField());
    $this->assertSame(1, (int) $database->query("SELECT is_cleared FROM {dc_campaign_district_states} WHERE room_id = 'neighbor-placement'")->fetchField());
  }

  /**
   * A published room keeps native identity through campaign persistence.
   */
  public function testNativeIdentityReachesCampaignRoomVisualProjection(): void {
    [, $database] = $this->fixture();
    $inventory = new InventoryManagementService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(CharacterStateService::class)
    );
    $service = new CanonicalRoomProjectionService($database, NULL, $inventory);
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeons}
      (dungeon_id TEXT, published_version_id TEXT)');
    $database->query('CREATE TABLE {dc_campaign_districts}
      (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT,
       layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER,
       UNIQUE(campaign_id, room_id))');
    $database->query('CREATE TABLE {dc_campaign_district_states}
      (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT,
       last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_item_instances}
      (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT,
       location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_registry}
      (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER,
       rarity TEXT, tags TEXT, schema_data TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications}
      (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'test-item', 'version' => '1.0.0',
      'name' => 'Test object', 'level' => 1, 'rarity' => 'common',
      'tags' => '[]', 'schema_data' => '{"name":"Test object","type":"item"}',
    ])->execute();
    $database->insert('dc_canonical_item_publications')->fields([
      'item_id' => 'test-item', 'version' => '1.0.0',
      'source_data' => json_encode([
        'name' => 'Test object', 'level' => 1, 'rarity' => 'common',
        'tags' => '[]', 'schema_data' => '{"name":"Test object","type":"item"}',
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'site',
      'published_version_id' => 'current',
    ])->execute();
    $cell = H3SpatialHelper::projectDungeonLevelCell('site', 5, -2, 'district');
    $placement = [
      'placement_id' => 'placed',
      'room_id' => 'room',
      'version_id' => 'version',
      'origin' => ['q' => 5, 'r' => -2],
      'rotation_steps' => 1,
      'is_level_entrance' => TRUE,
    ];
    $item_payload = ['name' => 'Test object', 'type' => 'item'];
    $item_snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'test-item',
      'definition_version' => '1.0.0',
      'payload' => $item_payload,
      'payload_hash' => hash('sha256', json_encode($item_payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'item',
        'definition_id' => 'test-item',
        'definition_version' => '1.0.0',
        'label' => 'Test object',
      ],
    ];
    $published = [
      'source' => ['version_id' => 'current'],
      'aggregate' => ['dungeon_id' => 'site', 'kind' => 'district', 'room_placements' => [$placement]],
      'room_versions_by_placement' => [
        'placed' => [
          'room' => [
            'room_id' => 'room',
            'hexes' => [['q' => 0, 'r' => 0]],
            'entry_ports' => [['port_id' => 'door', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
            'placements' => [[
              'instance_id' => 'placed-item',
              'definition_ref' => ['family' => 'item', 'definition_id' => 'test-item', 'version' => '1.0.0'],
              'definition_snapshot' => $item_snapshot,
              'anchor_hex' => ['q' => 0, 'r' => 0],
              'state_defaults' => ['hidden' => TRUE],
            ]],
          ],
          'row' => ['version_id' => 'version', 'version' => '1.0.0'],
        ],
      ],
    ];
    $published['aggregate']['metadata']['compiled_surface'] = DistrictSurfaceCompiler::compile(
      $published['aggregate'], ['placed' => $published['room_versions_by_placement']['placed']['room']], 'placed'
    );
    $transaction = $database->startTransaction();
    $result = $service->instantiatePublishedDungeonCampaignRooms(1, $published, 42);
    $layout = json_decode($database->query('SELECT layout_data FROM {dc_campaign_districts}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('native_h3_level_space', $layout['metadata']['campaign_source']['h3_normalization']);
    $this->assertSame('native_h3_level_space', $result['rooms'][0]['metadata']['campaign_source']['h3_normalization']);
    $transform = ['origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0];
    $this->assertSame($transform, $layout['metadata']['campaign_source']['level_placement']);
    $this->assertSame($transform, $result['rooms'][0]['metadata']['campaign_source']['level_placement']);
    $this->assertSame(1, $layout['entry_points'][0]['edge']);
    $item = $database->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAssoc();
    $this->assertSame('placed', $item['location_ref']);
    $item_state = json_decode($item['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('placed-item', $item_state['_spawn']['placement_instance_id']);
    $this->assertArrayNotHasKey('source_item_version', $item_state);
    $this->assertTrue($item_state['hidden']);
    $visual = (new MapVisualStateProjector())->project([
      'active_room_id' => 'placed',
      'rooms' => $result['rooms'],
    ]);
    $this->assertSame($cell['h3_index'], $visual['topology']['rooms']['placed']['hexes'][0]['hex_id']);

    $contents = json_decode($database->query('SELECT contents_data FROM {dc_campaign_districts}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $room = $result['rooms'][0];
    $room['_layout_data'] = $layout;
    $room['_contents_data'] = $contents;
    $database->update('dc_campaign_district_states')
      ->fields(['is_cleared' => 1, 'fog_state' => '{"runtime_room_items_seeded":true,"discovered_hexes":["seen"]}'])
      ->condition('room_id', 'placed')->execute();
    $database->update('dc_campaign_item_instances')
      ->fields(['location_type' => 'carried', 'location_ref' => 'actor'])
      ->condition('item_instance_id', $item['item_instance_id'])->execute();
    $service->persistProjectedRoom(1, $room, 43);
    $state = $database->select('dc_campaign_district_states', 's')->fields('s')
      ->condition('room_id', 'placed')->execute()->fetchAssoc();
    $this->assertSame(1, (int) $state['is_cleared']);
    $this->assertSame(['runtime_room_items_seeded' => TRUE, 'discovered_hexes' => ['seen']], json_decode($state['fog_state'], TRUE));
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());

    $room['room_id'] = 'standalone';
    $room['_layout_data']['metadata']['campaign_source']['placement_id'] = 'standalone';
    $room['_contents_data']['_source']['placement_id'] = 'standalone';
    $service->persistProjectedRoom(1, $room, 44);
    $this->assertSame(1, (int) $database->query("SELECT COUNT(*) FROM {dc_campaign_item_instances} WHERE location_type = 'room' AND location_ref = 'standalone'")->fetchField());
    $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM {dc_campaign_item_instances}')->fetchField());
    unset($transaction);
  }

  /**
   * A different dungeon cannot supply a missing placed-room mapping.
   */
  public function testProvisioningRejectsAnotherDungeonsRoomMapping(): void {
    [$service, $database] = $this->fixture();
    $database->insert('dungeoncrawler_content_h3_room_anchors')->fields([
      'dungeon_id' => 'other',
      'room_id' => 'placed',
      'h3_resolution' => 14,
      'h3_index' => H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14),
    ])->execute();
    $queue = $this->getMockBuilder(H3ProjectionQueueService::class)
      ->disableOriginalConstructor()->getMock();
    (new \ReflectionProperty(H3ProjectionQueueService::class, 'database'))->setValue($queue, $database);
    try {
      (new \ReflectionMethod($queue, 'projectRoomCoverageFromCanonical'))
        ->invoke($queue, 'runtime', 'placed');
      $this->fail('Provisioning must not copy a mapping from a different dungeon.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('dungeon runtime room placed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->condition('dungeon_id', 'runtime')->countQuery()->execute()->fetchField());
  }

  /**
   * Builds isolated sparse mapping storage.
   */
  private function fixture(): array {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells}
      (id INTEGER PRIMARY KEY, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER,
       source_q INTEGER, source_r INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, center_latitude REAL,
       center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER,
       UNIQUE(dungeon_id, room_id, cell_role, h3_resolution, h3_index, source_q, source_r))');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors}
      (id INTEGER PRIMARY KEY, dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT,
       center_latitude REAL, center_longitude REAL, reference_q INTEGER,
       reference_r INTEGER, hex_size_meters REAL, metadata TEXT,
       created INTEGER, updated INTEGER, UNIQUE(dungeon_id, room_id))');
    return [new CanonicalRoomProjectionService($database), $database];
  }

  /**
   * Inserts one source room-cell row.
   */
  private function insertCell(Connection $database, string $dungeon, int $q, int $r, string $h3, float $lat, float $lng, ?array $metadata = NULL): void {
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => $dungeon,
      'room_id' => 'room',
      'cell_role' => 'room_hex',
      'h3_resolution' => 14,
      'source_q' => $q,
      'source_r' => $r,
      'h3_index' => $h3,
      'center_latitude' => $lat,
      'center_longitude' => $lng,
      'metadata' => json_encode($metadata ?? [
        'source' => 'canonical_dungeon_publication',
        'placement_id' => 'placed',
        'source_room_version_id' => 'version',
        'normalization' => 'native_h3_level_space',
      ]),
    ])->execute();
  }

}
