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

  public function testCampaignDistrictSurfaceCanonReadsMaterializedPassabilityAndCliffs(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, source_version_id TEXT, world_id TEXT, level_id INTEGER, dungeon_data TEXT)');
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district_r10 = H3SpatialHelper::h3CellParent($entry, 10);
    $hexes = [];
    $index = 0;
    $cliff_h3 = NULL;
    foreach (H3SpatialHelper::districtTacticalCells($entry) as $h3) {
      $offset = H3SpatialHelper::h3CellOffset($entry, $h3);
      $is_cliff = $index++ === 0;
      if ($is_cliff) {
        $cliff_h3 = $h3;
      }
      $hexes[] = [
        'h3_index_res14' => $h3,
        'q' => $offset['q'],
        'r' => $offset['r'],
        'terrain_type' => $is_cliff ? 'chasm' : 'dirt',
        'passable' => !$is_cliff,
        'elevation_ft' => $is_cliff ? -20 : 20,
      ];
    }
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 1559,
      'dungeon_id' => $district_r10 . ':runtime',
      'source_dungeon_id' => 'generated-source',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'dungeon_data' => json_encode([
        'district' => [
          'district_id' => $district_r10,
          'surface_id' => 'surface-1559',
          'hexes' => $hexes,
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $service = new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );

    $canon = $service->campaignDistrictSurfaceCanon(1559, 'Forseti', 0, [$district_r10]);

    self::assertSame(2401, $canon['districts'][$district_r10]['hex_count']);
    self::assertNotNull($cliff_h3);
    self::assertFalse($canon['hexes'][$cliff_h3]['passable']);
    self::assertSame('chasm', $canon['hexes'][$cliff_h3]['terrain_type']);
    self::assertSame(-20, $canon['hexes'][$cliff_h3]['elevation_ft']);
    self::assertSame([], $service->campaignDistrictSurfaceCanon(
      1559,
      'Forseti',
      1,
      [$district_r10],
    )['districts']);
  }

  public function testPublishedDistrictSurfaceCanonReadsOnlyCurrentPublishedSurface(): void {
    $database = $this->materializationDatabase();
    $service = $this->materializationService($database);
    $entry = H3SpatialHelper::latLngToH3Index(35.0, -80.0, 14);
    $district = H3SpatialHelper::h3CellParent($entry, 10);
    $hexes = [];
    foreach (H3SpatialHelper::districtTacticalCells($entry) as $h3) {
      $hexes[] = [
        'h3_index_res14' => $h3,
        'elevation_ft' => $h3 === $entry ? -5 : 0,
        'terrain_type' => $h3 === $entry ? 'stairs' : 'dirt',
        'passable' => TRUE,
      ];
    }
    $package = [
      'source_dungeon_id' => 'district-a',
      'source_version_id' => 'version-current',
      'published' => [
        'source' => ['dungeon_id' => 'district-a', 'version_id' => 'version-current'],
        'aggregate' => ['metadata' => ['compiled_surface' => [
          'surface_id' => 'surface-a',
          'hexes' => $hexes,
        ]]],
      ],
    ];
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-a', 'published_version_id' => 'version-current',
      'world_id' => 'Forseti', 'level_id' => 0, 'district_h3' => $district, 'h3_resolution' => 10,
    ])->execute();
    foreach (['version-old', 'version-current'] as $version) {
      $database->insert('dungeoncrawler_content_district_copy_packages')->fields([
        'version_id' => $version, 'dungeon_id' => 'district-a',
        'package_payload' => json_encode($package, JSON_THROW_ON_ERROR),
        'world_id' => 'Forseti', 'level_id' => 0, 'map_context_id' => 'context-a',
        'district_h3' => $district, 'h3_resolution' => 10, 'published_at' => 500,
      ])->execute();
    }

    $canon = $service->publishedDistrictSurfaceCanon('Forseti', 0, [$district]);
    self::assertSame('version-current', $canon['districts'][$district]['source_version_id']);
    self::assertCount(2401, $canon['hexes']);
    self::assertTrue($canon['hexes'][$entry]['locked']);
    self::assertSame(-5, $canon['hexes'][$entry]['elevation_ft']);
    self::assertSame([], $service->publishedDistrictSurfaceCanon('Forseti', 1, [$district])['districts']);

    array_pop($package['published']['aggregate']['metadata']['compiled_surface']['hexes']);
    $database->update('dungeoncrawler_content_district_copy_packages')
      ->fields(['package_payload' => json_encode($package, JSON_THROW_ON_ERROR)])
      ->condition('version_id', 'version-current')->execute();
    $this->expectExceptionMessage('forest_cave_canon_surface_invalid:' . $district . ':footprint_count');
    $service->publishedDistrictSurfaceCanon('Forseti', 0, [$district]);
  }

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
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, source_version_id TEXT, world_id TEXT, level_id INTEGER, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, map_context_id TEXT, created INTEGER, updated INTEGER)');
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
    $this->assertSame(strtolower($alternative), $configured_package['entry_h3_index_res14']);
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

  public function testNormalizePackageIdentityPinsEntryToConfiguredStartLocation(): void {
    $service = new PublishedDistrictCopyService(
      $this->createMock(Connection::class),
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $entry = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $cells = H3SpatialHelper::districtTacticalCells($entry);
    $start = strtolower($cells[0] === $entry ? $cells[1] : $cells[0]);
    $package = [
      'source_dungeon_id' => 'district-a',
      'entry_h3_index_res14' => strtolower($entry),
      'entry_q' => 0,
      'entry_r' => 0,
      'start_location' => [
        'world_id' => 'World A',
        'level_id' => 0,
        'district_id' => H3SpatialHelper::h3CellParent($entry, 10),
        'tactical_hex_id' => $start,
      ],
      'room_row' => [
        'layout_data' => [
          'surface_id' => 'surface',
          'hexes' => [
            ['q' => 0, 'r' => 0, 'h3_index_res14' => strtolower($entry)],
            ['q' => 2, 'r' => -1, 'h3_index_res14' => $start],
          ],
        ],
      ],
    ];

    $normalized = $service->normalizePackageIdentity($package);

    $this->assertSame($start, $normalized['entry_h3_index_res14']);
    $this->assertSame(2, $normalized['entry_q']);
    $this->assertSame(-1, $normalized['entry_r']);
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

  private function materializationDatabase(): SqliteConnection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, source_dungeon_id TEXT, source_version_id TEXT, world_id TEXT, level_id INTEGER, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, map_context_id TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude REAL, center_longitude REAL, reference_q INTEGER, reference_r INTEGER, hex_size_meters REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL, center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_connections} (connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, default_state TEXT, description TEXT, travel_cost INTEGER, is_discovered_default INTEGER, trap_data TEXT, lock_data TEXT, requirements_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_connections} (campaign_id INTEGER, connection_id TEXT, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, state TEXT, trap_data TEXT, lock_data TEXT, requirements_data TEXT, description TEXT, travel_cost INTEGER, is_discovered INTEGER, is_passable INTEGER, source_connection_id TEXT, created INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_district_copy_packages} (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT, dungeon_id TEXT, package_payload TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, district_h3 TEXT, h3_resolution INTEGER, published_at INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT, published_version_id TEXT, publication_status TEXT DEFAULT \'unpublished\', world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER)');
    return $database;
  }

  private function materializationService(SqliteConnection $database, ?ConnectorDefinitionService $connectors = NULL): PublishedDistrictCopyService {
    return new PublishedDistrictCopyService(
      $database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $connectors ?? $this->createMock(ConnectorDefinitionService::class),
    );
  }

  private function materializationPackage(string $source, string $world, int $level, string $h3, string $version = 'version-a'): array {
    return [
      'source_dungeon_id' => $source,
      'source_version_id' => $version,
      'world_id' => $world,
      'level_id' => $level,
      'map_context_id' => 'context-' . $source,
      'entry_h3_index_res14' => $h3,
      'name' => $source,
      'description' => '',
      'theme' => 'authored',
      'room_row' => [
        'name' => $source,
        'description' => '',
        'environment_tags' => [],
        'layout_data' => [
          'surface_id' => $source . '-surface',
          'district_id' => $source,
          'entrance_group_id' => '',
          'groups' => [],
          'hexes' => [[
            'q' => 0,
            'r' => 0,
            'h3_index_res14' => $h3,
            'terrain_type' => 'stone_floor',
            'objects' => [['instance_id' => 'guard', 'definition_ref' => ['family' => 'actor']]],
          ]],
        ],
        'contents_data' => ['items' => []],
      ],
      'map_data' => ['hex_map' => []],
    ];
  }

  public function testStorePublishedPackagePersistsR10TupleAndLookupResolvesUniqueOwner(): void {
    $database = $this->materializationDatabase();
    $h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $district = H3SpatialHelper::h3CellParent($h3, 10);
    $package = $this->materializationPackage('district-a', 'world-a', 0, $h3);
    $service = $this->materializationService($database);
    $stored = $service->storePublishedPackage([
      'source' => ['dungeon_id' => 'district-a', 'version_id' => 'version-a'],
      'version_row' => ['version_id' => 'version-a', 'version' => '1'],
      'aggregate' => [
        'kind' => 'district',
        'dungeon_id' => 'district-a',
        'name' => 'District A',
        'description' => '',
        'metadata' => [
          'world_id' => 'world-a',
          'level_id' => 0,
          'district_start_location' => [
            'world_id' => 'world-a',
            'level_id' => 0,
            'district_id' => $district,
            'tactical_hex_id' => $h3,
          ],
          'compiled_surface' => [
            'surface_id' => 'district-a-surface',
            'district_id' => 'district-a',
            'hexes' => [[
              'q' => 0,
              'r' => 0,
              'h3_index_res14' => $h3,
              'terrain_type' => 'stone_floor',
            ]],
            'groups' => [],
          ],
        ],
      ],
    ], 500);
    self::assertSame($district, $stored['entry_h3_index_res14'] === $h3 ? $district : '');
    $row = $database->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['district_h3', 'h3_resolution'])
      ->condition('version_id', 'version-a')->execute()->fetchAssoc();
    self::assertSame($district, $row['district_h3']);
    self::assertSame(10, (int) $row['h3_resolution']);
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-a', 'published_version_id' => 'version-a',
      'world_id' => 'world-a', 'level_id' => 0, 'district_h3' => $district, 'h3_resolution' => 10,
    ])->execute();
    $loaded = $service->loadPublishedByTuple('world-a', 0, $district);
    self::assertSame('district-a', $loaded['source_dungeon_id'] ?? NULL);
    self::assertNull($service->loadPublishedByTuple('world-a', 1, $district));
    $database->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => 'version-a-old', 'dungeon_id' => 'district-a',
      'package_payload' => json_encode($package, JSON_THROW_ON_ERROR),
      'world_id' => 'world-a', 'level_id' => 0, 'map_context_id' => 'context-district-a',
      'district_h3' => $district, 'h3_resolution' => 10, 'published_at' => 499,
    ])->execute();
    $loaded = $service->loadPublishedByTuple('world-a', 0, $district);
    self::assertSame('version-a', $loaded['published']['source']['version_id'] ?? NULL);
    $database->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => 'version-b', 'dungeon_id' => 'district-b',
      'package_payload' => json_encode($package + ['source_dungeon_id' => 'district-b'], JSON_THROW_ON_ERROR),
      'world_id' => 'world-a', 'level_id' => 0, 'map_context_id' => 'context-district-b',
      'district_h3' => $district, 'h3_resolution' => 10, 'published_at' => 501,
    ])->execute();
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-b', 'published_version_id' => 'version-b',
      'world_id' => 'world-a', 'level_id' => 0, 'district_h3' => $district, 'h3_resolution' => 10,
    ])->execute();
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('published_district_tuple_conflict: tuple owned by [district-a, district-b].');
    $service->loadPublishedByTuple('world-a', 0, $district);
  }

  public function testFreshCopyIsVerifiedMarkedAndIdempotentlyReused(): void {
    $database = $this->materializationDatabase();
    $h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $package = $this->materializationPackage('district-a', 'world-a', 0, $h3);
    $service = $this->materializationService($database);
    $first = $service->copyIntoCampaign(1, '', $package, 100);
    self::assertTrue($first['copied']);
    self::assertTrue($first['verified']);
    self::assertFalse($first['cache_hit']);
    self::assertSame('version-a', $first['package_version_id']);
    $map = json_decode((string) $database->select('dc_campaign_maps', 'm')->fields('m', ['dungeon_data'])
      ->condition('campaign_id', 1)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $marker = $map['district']['metadata']['campaign_source']['materialization'];
    self::assertTrue($marker['verified']);
    self::assertFalse($marker['canonical']);
    self::assertSame($first['runtime_dungeon_id'], $marker['runtime_dungeon_id']);
    foreach (['dc_campaign_maps', 'dc_campaign_districts', 'dc_campaign_district_states', 'dungeoncrawler_content_h3_room_anchors', 'dungeoncrawler_content_h3_room_cells'] as $table) {
      self::assertSame(1, (int) $database->select($table, 't')->countQuery()->execute()->fetchField(), $table);
    }

    $second = $service->copyIntoCampaign(1, '', $package, 200);
    self::assertFalse($second['copied']);
    self::assertTrue($second['cache_hit']);
    self::assertTrue($second['verified']);
    self::assertSame($first['runtime_dungeon_id'], $second['runtime_dungeon_id']);
    foreach (['dc_campaign_maps', 'dc_campaign_districts', 'dc_campaign_district_states', 'dungeoncrawler_content_h3_room_anchors', 'dungeoncrawler_content_h3_room_cells'] as $table) {
      self::assertSame(1, (int) $database->select($table, 't')->countQuery()->execute()->fetchField(), $table);
    }

    $other_campaign = $service->copyIntoCampaign(2, '', $package, 300);
    self::assertTrue($other_campaign['copied']);
    self::assertNotSame($first['runtime_dungeon_id'], $other_campaign['runtime_dungeon_id']);
    self::assertSame(1, (int) $database->select('dc_campaign_maps', 'm')->condition('campaign_id', 2)->countQuery()->execute()->fetchField());
  }

  public function testPersistentCampaignCacheHitSurvivesFreshServiceAndReportsHit(): void {
    $database = $this->materializationDatabase();
    $h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $package = $this->materializationPackage('district-a', 'world-a', 0, $h3);
    $first = $this->materializationService($database)->copyIntoCampaign(1, '', $package, 100);
    self::assertTrue($first['copied']);
    self::assertArrayNotHasKey('materialization_cache', $first);

    // A brand new service instance (no in-process state) resolves the hit
    // from the persisted campaign copy marker without writing rows.
    $fresh = $this->materializationService($database);
    $second = $fresh->copyIntoCampaign(1, '', $package, 200);
    self::assertFalse($second['copied']);
    self::assertTrue($second['cache_hit']);
    self::assertTrue($second['verified']);
    self::assertFalse($second['version_mismatch']);
    self::assertSame('hit', $second['materialization_cache']);
    self::assertSame($first['runtime_dungeon_id'], $second['runtime_dungeon_id']);
    foreach (['dc_campaign_maps', 'dc_campaign_districts', 'dc_campaign_district_states', 'dungeoncrawler_content_h3_room_anchors', 'dungeoncrawler_content_h3_room_cells'] as $table) {
      self::assertSame(1, (int) $database->select($table, 't')->countQuery()->execute()->fetchField(), $table);
    }
  }

  public function testMismatchedVersionReuseVerifiesStoredCopyWithoutWrites(): void {
    $database = $this->materializationDatabase();
    $h3 = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $service = $this->materializationService($database);
    $first = $service->copyIntoCampaign(1, '', $this->materializationPackage('district-a', 'world-a', 0, $h3), 100);
    $newer = $this->materializationPackage('district-a', 'world-a', 0, $h3, 'version-b');
    $reuse = $service->copyIntoCampaign(1, '', $newer, 200);
    self::assertFalse($reuse['copied']);
    self::assertTrue($reuse['version_mismatch']);
    self::assertTrue($reuse['verified']);
    self::assertSame('version-a', $reuse['source_version_id']);
    self::assertSame($first['runtime_dungeon_id'], $reuse['runtime_dungeon_id']);
    $marker = json_decode((string) $database->select('dc_campaign_maps', 'm')->fields('m', ['dungeon_data'])
      ->condition('campaign_id', 1)->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR)['district']['metadata']['campaign_source']['materialization'];
    self::assertSame('version-a', $marker['source_version_id']);

    // Corrupt the stored H3 indexing; the mismatched reuse must report failure, not ready.
    $database->update('dungeoncrawler_content_h3_room_cells')->fields(['h3_chunk_res11' => 'broken'])
      ->condition('dungeon_id', $first['runtime_dungeon_id'])->execute();
    $stale = $service->copyIntoCampaign(1, '', $newer, 300);
    self::assertFalse($stale['copied']);
    self::assertFalse($stale['verified']);
    self::assertTrue($stale['version_mismatch']);
    self::assertStringContainsString('materialization_stale', $stale['error']);
  }

  public function testCopyMaterializesOnlyRequestedDistrictAndIsIdempotent(): void {
    $database = $this->materializationDatabase();
    $a = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $b = H3SpatialHelper::latLngToH3Index(41.0, -75.0, 14);
    $package_a = $this->materializationPackage('district-a', 'world-a', 0, $a);
    $package_b = $this->materializationPackage('district-b', 'world-a', -1, $b);
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-b', 'published_version_id' => 'version-b', 'publication_status' => 'published',
      'world_id' => 'world-a', 'level_id' => -1,
    ])->execute();
    $database->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => 'version-b', 'dungeon_id' => 'district-b',
      'package_payload' => json_encode($package_b + ['published' => ['source' => ['dungeon_id' => 'district-b', 'version_id' => 'version-b']]], JSON_THROW_ON_ERROR),
      'world_id' => 'world-a', 'level_id' => -1, 'map_context_id' => 'context-district-b', 'published_at' => 1,
    ])->execute();
    $database->insert('dungeoncrawler_content_connections')->fields([
      'connection_id' => 'stairs-ab', 'dungeon_id' => 'district-a', 'to_dungeon_id' => 'district-b',
      'world_id' => 'world-a', 'from_level_id' => 0, 'to_level_id' => -1,
      'from_room_id' => 'district-a', 'to_room_id' => 'district-b',
      'from_h3_index_res14' => $a, 'to_h3_index_res14' => $b,
      'direction' => 'bidirectional', 'kind' => 'stairs', 'default_state' => 'open', 'travel_cost' => 2,
    ])->execute();
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->expects(self::never())->method('assertInterDistrictH3Adjacency');
    $service = $this->materializationService($database, $connectors);
    $copy = $service->copyIntoCampaign(1, '', $package_a, 100);
    self::assertTrue($copy['copied']);
    self::assertTrue($copy['verified']);
    self::assertSame([], $copy['connectors']);
    self::assertSame(1, (int) $database->select('dc_campaign_maps', 'm')->condition('campaign_id', 1)->countQuery()->execute()->fetchField());
    self::assertSame('district-a', $database->select('dc_campaign_maps', 'm')->fields('m', ['source_dungeon_id'])
      ->condition('campaign_id', 1)->execute()->fetchField());
    self::assertSame(0, (int) $database->select('dc_campaign_connections', 'c')->condition('campaign_id', 1)->countQuery()->execute()->fetchField());

    $again = $service->copyIntoCampaign(1, '', $package_a, 200);
    self::assertFalse($again['copied']);
    self::assertTrue($again['cache_hit']);
    self::assertSame(0, (int) $database->select('dc_campaign_connections', 'c')->condition('campaign_id', 1)->countQuery()->execute()->fetchField());
    self::assertSame(1, (int) $database->select('dc_campaign_maps', 'm')->condition('campaign_id', 1)->countQuery()->execute()->fetchField());
  }

  public function testConnectorFailureCannotAffectRequestedDistrictCopy(): void {
    $database = $this->materializationDatabase();
    $a = H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14);
    $b = H3SpatialHelper::latLngToH3Index(41.0, -75.0, 14);
    $database->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'district-b', 'published_version_id' => 'version-b', 'publication_status' => 'published',
      'world_id' => 'world-a', 'level_id' => -1,
    ])->execute();
    $database->insert('dungeoncrawler_content_district_copy_packages')->fields([
      'version_id' => 'version-b', 'dungeon_id' => 'district-b',
      'package_payload' => json_encode($this->materializationPackage('district-b', 'world-a', -1, $b) + ['published' => ['source' => ['dungeon_id' => 'district-b', 'version_id' => 'version-b']]], JSON_THROW_ON_ERROR),
      'world_id' => 'world-a', 'level_id' => -1, 'map_context_id' => 'context-district-b', 'published_at' => 1,
    ])->execute();
    $database->insert('dungeoncrawler_content_connections')->fields([
      'connection_id' => 'stairs-bad', 'dungeon_id' => 'district-a', 'to_dungeon_id' => 'district-b',
      'world_id' => 'world-a', 'from_level_id' => 0, 'to_level_id' => -1,
      'from_h3_index_res14' => $a, 'to_h3_index_res14' => $b,
      'direction' => 'bidirectional', 'kind' => 'stairs', 'default_state' => 'open',
    ])->execute();
    $connectors = $this->createMock(ConnectorDefinitionService::class);
    $connectors->expects(self::never())->method('assertInterDistrictH3Adjacency')
      ->willThrowException(new \RuntimeException('connector_not_adjacent'));
    $service = $this->materializationService($database, $connectors);
    $copy = $service->copyIntoCampaign(1, '', $this->materializationPackage('district-a', 'world-a', 0, $a), 100);
    self::assertTrue($copy['copied']);
    self::assertSame(1, (int) $database->select('dc_campaign_maps', 'm')->countQuery()->execute()->fetchField());
    self::assertSame(0, (int) $database->select('dc_campaign_connections', 'c')->countQuery()->execute()->fetchField());
  }

}
