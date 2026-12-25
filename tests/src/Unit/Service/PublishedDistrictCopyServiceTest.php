<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class PublishedDistrictCopyServiceTest extends UnitTestCase {

  public function testNormalizeDistrictRuntimeBackfillsIdentityAndGroupLocations(): void {
    $service = new PublishedDistrictCopyService(
      $this->createMock(Connection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $runtime = $service->normalizeDistrictRuntime([
      'surface_id' => 'surface-1',
      'district_id' => 'district-runtime-1',
      'metadata' => ['district_surface' => ['groups' => [
        ['group_id' => 'placement-a'],
        ['group_id' => 'placement-b', 'location_id' => 'existing-room'],
      ]]],
    ], [
      'placement-a' => 'authored-room-a',
      'placement-b' => 'authored-room-b',
    ], 'new-dungeon-source-1');

    self::assertSame('district-runtime-1', $runtime['room_id']);
    self::assertSame('new-dungeon-source-1', $runtime['source_room_id']);
    self::assertSame('authored-room-a', $runtime['metadata']['district_surface']['groups'][0]['location_id']);
    self::assertSame('existing-room', $runtime['metadata']['district_surface']['groups'][1]['location_id']);
  }

  public function testExistingDistrictCopyRetainsItsPublishedSource(): void {
    $database = $this->createMock(Connection::class);
    $transaction = new class {
      public int $rollbacks = 0;

      public function rollBack(): void {
        $this->rollbacks++;
      }

    };
    $database->method('startTransaction')->willReturn($transaction);
    $database->expects(self::never())->method('delete');
    $database->expects(self::never())->method('insert');
    $entry = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $maps = $this->createMock(SelectInterface::class);
    $maps->method('fields')->willReturnSelf();
    $maps->method('condition')->willReturnSelf();
    $maps->method('range')->willReturnSelf();
    $maps->method('execute')->willReturn(new class {

      public function fetchAll(): array {
        return [[
          'source_dungeon_id' => 'district-a',
          'world_id' => 'world-a',
          'level_id' => 0,
          'dungeon_data' => '{"district":{"source_version_id":"version-a"}}',
        ]];
      }

    });
    $database->expects(self::once())->method('select')->with('dc_campaign_maps', 'm')->willReturn($maps);
    $service = new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $package = [
      'source_dungeon_id' => 'district-a',
      'source_version_id' => 'version-b',
      'world_id' => 'world-a',
      'level_id' => 0,
      'entry_h3_index_res14' => $entry,
      'room_row' => ['layout_data' => ['hexes' => [
        ['h3_index_res14' => $entry, 'q' => 3, 'r' => -2],
      ]]],
    ];
    $copy = $service->copyIntoCampaign(1, '', $package, 100);
    self::assertFalse($copy['copied']);
    self::assertSame('version-a', $copy['source_version_id']);
    self::assertArrayNotHasKey('canonical_graph_version', $copy);
    self::assertArrayNotHasKey('campaign_graph_version', $copy);
    self::assertSame(0, $transaction->rollbacks);
  }

  public function testCopyUsesPinnedH3AndRollsBackFailuresInsideOuterTransaction(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, world_id TEXT, level_id INTEGER, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, map_context_id TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude REAL, center_longitude REAL, reference_q INTEGER, reference_r INTEGER, hex_size_meters REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL, center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {test_outer_transaction} (value INTEGER)');
    $inventory = $this->createMock(InventoryManagementService::class);
    $inventory->expects(self::once())->method('initializeRoomItems');
    $projection = $this->createMock(CanonicalRoomProjectionService::class);
    $projection->expects(self::once())->method('instantiateDistrictActors')
      ->with(1, self::callback(static fn(array $district): bool =>
        ($district['hexes'][0]['objects'][0]['instance_id'] ?? NULL) === 'keeper-placement'));
    $service = new PublishedDistrictCopyService(
      $database,
      $projection,
      $this->createMock(QueueFactory::class),
      $inventory,
      $this->createMock(ConnectorDefinitionService::class),
    );
    $package = [
      'source_dungeon_id' => 'district-a',
      'source_version_id' => 'version-a',
      'world_id' => 'world-a',
      'level_id' => 0,
      'map_context_id' => 'context-a',
      'entry_h3_index_res14' => H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14),
      'name' => 'District A',
      'description' => '',
      'theme' => 'authored',
      'room_row' => [
        'name' => 'District A', 'description' => '', 'environment_tags' => [],
        'layout_data' => [], 'contents_data' => [],
      ],
      'map_data' => ['hex_map' => []],
    ];
    $outer = $database->startTransaction();
    $database->insert('test_outer_transaction')->fields(['value' => 1])->execute();
    try {
      $service->copyIntoCampaign(1, '', $package, 100);
      self::fail('A missing H3 entry must abort the district copy.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('published_district_copy_h3_footprint_invalid', $exception->getMessage());
    }
    foreach (['dc_campaign_maps', 'dc_campaign_districts', 'dc_campaign_district_states'] as $table) {
      self::assertSame(0, (int) $database->select($table, 't')->countQuery()->execute()->fetchField());
    }
    self::assertSame(1, (int) $database->select('test_outer_transaction', 't')->countQuery()->execute()->fetchField());
    $package['room_row']['layout_data']['hexes'] = [
      ['q' => 3, 'r' => -2, 'h3_index_res14' => $package['entry_h3_index_res14']],
      ['q' => 4, 'r' => -2, 'h3_index_res14' => H3SpatialHelper::latLngToH3Index(41.0, -75.0, 14)],
    ];
    try {
      $service->copyIntoCampaign(1, '', $package, 100);
      self::fail('A copied district must not contain cells from another H3 district.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('published_district_copy_h3_surface_invalid', $exception->getMessage());
    }
    $package['room_row']['layout_data']['hexes'] = [[
      'q' => 3,
      'r' => -2,
      'h3_index_res14' => $package['entry_h3_index_res14'],
      'objects' => [
        ['instance_id' => 'keeper-placement', 'definition_ref' => ['family' => 'actor']],
        ['instance_id' => 'wall', 'definition_ref' => ['family' => 'obstacle']],
      ],
    ]];
    $copy = $service->copyIntoCampaign(1, '', $package, 100);
    $cell = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index', 'source_q', 'source_r'])->condition('dungeon_id', $copy['runtime_dungeon_id'])
      ->execute()->fetchAssoc();
    self::assertSame($package['entry_h3_index_res14'], $cell['h3_index']);
    self::assertSame(3, (int) $cell['source_q']);
    self::assertSame(-2, (int) $cell['source_r']);
    $stored = json_decode($database->select('dc_campaign_districts', 'd')->fields('d', ['layout_data'])
      ->condition('campaign_id', 1)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertSame('wall', $stored['hexes'][0]['objects'][0]['instance_id']);
    self::assertCount(1, $stored['hexes'][0]['objects']);
    $outer->rollBack();
  }

  public function testBlankDistrictPackageUsesCompiledWallWithoutEntrancePlacement(): void {
    $service = new PublishedDistrictCopyService(
      $this->createMock(Connection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $surface = [
      'schema_version' => 'district-surface-v1',
      'surface_id' => 'blank-surface',
      'district_id' => 'district-a',
      'entrance_group_id' => '',
      'hexes' => [[
        'q' => 0,
        'r' => 0,
        'h3_index_res14' => $h3,
        'terrain_type' => 'wall',
        'objects' => [],
      ]],
      'groups' => [],
      'metadata' => ['tags' => ['district']],
    ];
    $published = [
      'source' => ['dungeon_id' => 'district-a', 'version_id' => 'version-a'],
      'version_row' => ['version' => '1.0.0'],
      'aggregate' => [
        'kind' => 'district',
        'dungeon_id' => 'district-a',
        'name' => 'District A',
        'description' => '',
        'schema_version' => '1.0.0',
        'depth' => 0,
        'room_placements' => [],
        'metadata' => [
          'world_id' => 'World A',
          'level_id' => -1,
          'compiled_surface' => $surface,
          'district_start_location' => [
            'world_id' => 'World A',
            'level_id' => -1,
            'district_id' => H3SpatialHelper::h3CellParent($h3, 10),
            'tactical_hex_id' => $h3,
          ],
        ],
      ],
    ];

    $package = $service->buildPackage($published);

    $this->assertSame('district-a', $package['source_dungeon_id']);
    $this->assertSame([], $package['published']['aggregate']['room_placements']);
    $this->assertSame($h3, $package['entry_h3_index_res14']);
  }

  public function testDistrictPackageUsesHexPayloadWithoutRuntimeRooms(): void {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('select');
    $service = new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $surface = [
      'schema_version' => 'district-surface-v1',
      'surface_id' => 'district-surface',
      'district_id' => 'district-a',
      'entrance_group_id' => 'ground',
      'hexes' => [[
        'q' => 0,
        'r' => 0,
        'h3_index_res14' => $h3,
        'objects' => [[
          'instance_id' => 'eldric',
          'definition_ref' => ['family' => 'actor', 'definition_id' => 'eldric'],
          'anchor' => TRUE,
        ]],
      ]],
      'groups' => [[
        'group_id' => 'ground',
        'entry_hex' => ['q' => 0, 'r' => 0],
      ]],
      'metadata' => ['tags' => ['district']],
    ];
    $published = [
      'source' => ['dungeon_id' => 'district-a', 'version_id' => 'version-a'],
      'version_row' => ['version' => '1.0.0'],
      'aggregate' => [
        'kind' => 'district',
        'dungeon_id' => 'district-a',
        'name' => 'District A',
        'description' => '',
        'schema_version' => '1.0.0',
        'depth' => 0,
        'metadata' => [
          'world_id' => 'World A',
          'level_id' => 0,
          'generated_campaign_id' => 1,
          'compiled_surface' => $surface,
          'district_start_location' => [
            'world_id' => 'World A',
            'level_id' => 0,
            'district_id' => H3SpatialHelper::h3CellParent($h3, 10),
            'tactical_hex_id' => $h3,
          ],
        ],
        'room_placements' => [[
          'placement_id' => 'surface',
          'room_id' => 'district-a',
          'is_level_entrance' => TRUE,
        ]],
      ],
    ];

    $package = $service->buildPackage($published, TRUE);

    $this->assertArrayNotHasKey('rooms', $package['map_data']);
    $this->assertArrayNotHasKey('entities', $package['map_data']);
    $this->assertArrayNotHasKey('active_room_id', $package['map_data']);
    $this->assertArrayNotHasKey('current_room_id', $package['map_data']);
    $this->assertSame('eldric', $package['map_data']['district']['hexes'][0]['objects'][0]['instance_id']);
    $published_package = $service->buildPackage($published);
    $this->assertSame($surface['hexes'], $published_package['room_row']['layout_data']['hexes']);
  }

  public function testDistrictPackageRequiresConfiguredStartLocation(): void {
    $service = new PublishedDistrictCopyService(
      $this->createMock(Connection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $entry = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $cells = H3SpatialHelper::districtTacticalCells($entry);
    $alternative = $cells[0] === $entry ? $cells[1] : $cells[0];
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $surface = [
      'schema_version' => 'district-surface-v1',
      'surface_id' => 'district-surface',
      'district_id' => 'district-a',
      'entrance_group_id' => 'ground',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'h3_index_res14' => $entry, 'objects' => []],
        ['q' => 1, 'r' => 0, 'h3_index_res14' => $alternative, 'objects' => []],
      ],
      'groups' => [[
        'group_id' => 'ground',
        'entry_hex' => ['q' => 0, 'r' => 0],
      ]],
      'metadata' => ['tags' => ['district']],
    ];
    $published = [
      'source' => ['dungeon_id' => 'district-a', 'version_id' => 'version-a'],
      'version_row' => ['version' => '1.0.0'],
      'aggregate' => [
        'kind' => 'district',
        'dungeon_id' => 'district-a',
        'name' => 'District A',
        'description' => '',
        'schema_version' => '1.0.0',
        'depth' => 0,
        'metadata' => [
          'world_id' => 'World A',
          'level_id' => -1,
          'compiled_surface' => $surface,
        ],
        'room_placements' => [[
          'placement_id' => 'surface',
          'room_id' => 'district-a',
          'is_level_entrance' => TRUE,
        ]],
      ],
    ];

    try {
      $service->buildPackage($published);
      $this->fail('Expected missing district start location to fail published copy.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('published_district_copy_start_location_missing', $exception->getMessage());
    }

    $configured = $published;
    $configured['aggregate']['metadata']['district_start_location'] = [
      'world_id' => 'World A',
      'level_id' => -1,
      'district_id' => $district,
      'tactical_hex_id' => $alternative,
    ];
    $configured_package = $service->buildPackage($configured);
    $this->assertSame($configured['aggregate']['metadata']['district_start_location'], $configured_package['start_location']);
    $this->assertSame($configured_package['start_location'], $configured_package['map_data']['district']['metadata']['district_start_location']);
  }

  public function testDistrictStartLocationRejectsHexOutsideSurface(): void {
    $database = $this->createMock(Connection::class);
    $database->expects(self::never())->method('insert');
    $service = new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $entry = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $cells = H3SpatialHelper::districtTacticalCells($entry);
    $outside = $cells[0] === $entry ? $cells[1] : $cells[0];
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $surface = [
      'entrance_group_id' => 'ground',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'h3_index_res14' => $entry],
      ],
      'groups' => [[
        'group_id' => 'ground',
        'entry_hex' => ['q' => 0, 'r' => 0],
      ]],
    ];
    $package = [
      'entry_h3_index_res14' => $entry,
      'start_location' => [
        'world_id' => 'World A',
        'level_id' => 0,
        'district_id' => $district,
        'tactical_hex_id' => $outside,
      ],
    ];
    $method = new \ReflectionMethod($service, 'copySurfaceH3Rows');
    $method->setAccessible(TRUE);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('published_district_copy_start_location_invalid');
    $method->invoke($service, 'runtime', 'room', $package, $surface, FALSE, 100);
  }

  public function testCopyIdentityIsScopedWithoutChangingNativeH3(): void {
    $service = new PublishedDistrictCopyService(
      $this->createMock(Connection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $entry = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $package = [
      'entry_h3_index_res14' => $entry,
      'world_id' => 'World A',
      'level_id' => 0,
      'source_dungeon_id' => 'district-a',
    ];
    $id = $service->runtimeDistrictId($package, 1);
    $this->assertSame($id, $service->runtimeDistrictId($package, 1));
    $this->assertStringStartsWith(H3SpatialHelper::h3CellParent($entry, 10) . ':', $id);
    $this->assertLessThanOrEqual(100, strlen($id));
    $this->assertNotSame($id, $service->runtimeDistrictId($package, 2));
    foreach ([
      ['level_id' => -1],
      ['world_id' => 'World B'],
    ] as $change) {
      $this->assertNotSame($id, $service->runtimeDistrictId(array_replace($package, $change), 1));
    }
    $this->assertSame($id, $service->runtimeDistrictId(array_replace($package, ['source_dungeon_id' => 'district-b']), 1));
    $this->expectException(\InvalidArgumentException::class);
    $service->runtimeDistrictId($package, 0);
  }

}
