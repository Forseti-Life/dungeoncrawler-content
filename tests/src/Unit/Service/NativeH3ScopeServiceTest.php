<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CanonicalProjectionService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NativeH3ScopeService;
use Drupal\dungeoncrawler_content\Service\NativeH3DistrictLoader;
use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Support\H3ScopeBudget;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

#[CoversClass(NativeH3ScopeService::class)]
#[Group('dungeoncrawler_content')]
final class NativeH3ScopeServiceTest extends UnitTestCase {

  public function testNewCharacterAnchorUsesCampaignOwnedRoomLocalCoordinates(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $position = (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, NULL, (object) [], [
        'room_explicit' => TRUE,
        'room_id' => 'room',
      ]);

    self::assertSame(0, $position['position_q']);
    self::assertSame(-3, $position['position_r']);
    self::assertSame('8e754e64b8ae8df', $position['position_h3']);
    self::assertSame('room', $position['location_ref']);
  }

  public function testNewCharacterStartsAtPrimaryWaypointAndExistingPositionIsPreserved(): void {
    $database = $this->createNativeAnchorDatabase();
    $cell = H3SpatialHelper::h3CellAtOffset('8e754e64b8ae8df', 1, 0);
    $layout = json_decode($database->select('dc_campaign_districts', 'r')->fields('r', ['layout_data'])
      ->condition('campaign_id', 7)->condition('room_id', 'room')->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $layout['hexes'][] = ['q' => 1, 'r' => -3, 'h3_index_res14' => $cell];
    $database->update('dc_campaign_districts')->fields([
      'layout_data' => json_encode($layout, JSON_THROW_ON_ERROR),
      'contents_data' => json_encode(['entities' => [[
        'definition_ref' => ['family' => 'obstacle', 'definition_id' => 'arrival_waypoint'],
        'anchor_hex' => ['q' => 1, 'r' => -3],
        'overrides' => ['primary_campaign_start' => TRUE],
      ]]], JSON_THROW_ON_ERROR),
    ])->condition('campaign_id', 7)->condition('room_id', 'room')->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district', 'room_id' => 'room', 'h3_index' => $cell,
      'h3_resolution' => 14, 'cell_role' => 'room_hex', 'source_q' => -517, 'source_r' => -770,
    ])->execute();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $method = new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields');
    $context = ['room_explicit' => TRUE, 'room_id' => 'room'];
    $position = $method->invoke($resolver, 7, NULL, (object) [], $context);
    self::assertSame([1, -3, $cell], [$position['position_q'], $position['position_r'], $position['position_h3']]);
    $position = $method->invoke($resolver, 7, [
      'position_q' => 0, 'position_r' => 0, 'position_h3' => '',
      'last_room_id' => 'room', 'location_ref' => 'room',
    ], (object) []);
    self::assertSame([1, -3, $cell], [$position['position_q'], $position['position_r'], $position['position_h3']]);
    $position = $method->invoke($resolver, 7, NULL, (object) [], $context + [
      'start_q_explicit' => TRUE, 'start_r_explicit' => TRUE, 'start_q' => 0, 'start_r' => -3,
    ]);
    self::assertSame([0, -3, '8e754e64b8ae8df'], [$position['position_q'], $position['position_r'], $position['position_h3']]);
    $position = $method->invoke($resolver, 7, [
      'position_q' => 0, 'position_r' => -3, 'position_h3' => '8e754e64b8ae8df',
      'last_room_id' => 'room', 'location_ref' => 'room',
    ], (object) []);
    self::assertSame([0, -3, '8e754e64b8ae8df'], [$position['position_q'], $position['position_r'], $position['position_h3']]);
  }

  public function testNativeAnchorRequiresOwnedSparseCell(): void {
    $database = $this->createNativeAnchorDatabase();
    $database->delete('dungeoncrawler_content_h3_room_cells')
      ->condition('dungeon_id', 'district')
      ->execute();
    $this->expectExceptionMessage('no unique authoritative H3 mapping');
    (new NativeRoomPositionResolver($database))->resolveAnchorPosition(7, 'room');
  }

  public function testNewCharacterRejectsMalformedNativeRoomContents(): void {
    $database = $this->createNativeAnchorDatabase();
    $database->update('dc_campaign_districts')
      ->fields(['contents_data' => '{}'])
      ->condition('campaign_id', 7)->condition('room_id', 'room')->execute();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $this->expectExceptionMessage('Campaign 7 room room contents are invalid.');
    (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, NULL, (object) [], [
        'room_explicit' => TRUE,
        'room_id' => 'room',
      ]);
  }

  public function testUnplacedExistingCharacterUsesLocalNativeAnchor(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $position = (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, [
        'position_q' => 0,
        'position_r' => 0,
        'position_h3' => '',
        'last_room_id' => 'room',
        'location_ref' => 'room',
      ], (object) []);

    self::assertSame(0, $position['position_q']);
    self::assertSame(-3, $position['position_r']);
    self::assertSame('8e754e64b8ae8df', $position['position_h3']);
  }

  public function testExplicitNativeLaunchCoordinatesResolveInRoomFrame(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $position = (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, NULL, (object) ['position_h3' => '8e754e64b8ae00f'], [
        'room_explicit' => TRUE,
        'room_id' => 'room',
        'start_q_explicit' => TRUE,
        'start_r_explicit' => TRUE,
        'start_q' => 0,
        'start_r' => -3,
      ]);

    self::assertSame('8e754e64b8ae8df', $position['position_h3']);
    self::assertSame(0, $position['position_q']);
    self::assertSame(-3, $position['position_r']);
  }

  public function testExistingPlacedCharacterRetainsPosition(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $position = (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, [
        'position_q' => 3,
        'position_r' => 2,
        'position_h3' => '8e754e64b8ae00f',
        'last_room_id' => 'room',
        'location_ref' => 'room',
      ], (object) []);

    self::assertSame(3, $position['position_q']);
    self::assertSame(2, $position['position_r']);
    self::assertSame('8e754e64b8ae00f', $position['position_h3']);
  }

  public function testPlacedCharacterMissingH3FailsInsteadOfMoving(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $this->expectExceptionMessage('Campaign 7 character 5 has no authoritative H3 position');
    (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, [
        'id' => 5,
        'source_character_id' => 6,
        'position_q' => 0,
        'position_r' => 0,
        'position_h3' => '',
        'last_room_id' => 'room',
        'location_ref' => 'room',
      ], (object) []);
  }

  public function testUnlinkedCharacterWithCoordinatesMissingH3Fails(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $this->expectExceptionMessage('Campaign 7 character 5 has no authoritative H3 position');
    (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, [
        'id' => 5,
        'source_character_id' => NULL,
        'position_q' => 3,
        'position_r' => 2,
        'position_h3' => '',
        'last_room_id' => 'room',
        'location_ref' => 'room',
      ], (object) []);
  }

  public function testInvalidExplicitNativePlacementFails(): void {
    $database = $this->createNativeAnchorDatabase();
    $resolver = (new \ReflectionClass(CampaignCharacterRuntimeResolverService::class))
      ->newInstanceWithoutConstructor();
    (new \ReflectionProperty($resolver, 'database'))->setValue($resolver, $database);
    $this->expectExceptionMessage('no unique H3 cell at -518:-770');
    (new \ReflectionMethod($resolver, 'resolveRuntimeLocationFields'))
      ->invoke($resolver, 7, NULL, (object) [], [
        'room_explicit' => TRUE,
        'room_id' => 'room',
        'start_q_explicit' => TRUE,
        'start_r_explicit' => TRUE,
        'start_q' => -518,
        'start_r' => -770,
      ]);
  }

  private function createNativeAnchorDatabase(): SqliteConnection {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, layout_data TEXT, contents_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_resolution INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT, source_q INTEGER, source_r INTEGER)');
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 8, 'dungeon_id' => 'foreign'])->execute();
    $database->insert('dc_campaign_maps')->fields(['campaign_id' => 7, 'dungeon_id' => 'district'])->execute();
    $database->insert('dc_campaign_districts')->fields([
      'campaign_id' => 7,
      'room_id' => 'room',
      'layout_data' => json_encode([
        'metadata' => ['campaign_source' => ['h3_normalization' => 'native_h3_level_space']],
        'hexes' => [['q' => 0, 'r' => -3, 'h3_index_res14' => '8e754e64b8ae8df']],
      ], JSON_THROW_ON_ERROR),
      'contents_data' => '{"entities":[]}',
    ])->execute();
    foreach (['foreign' => '8e754e64b8ae00f', 'district' => '8e754e64b8ae8df'] as $dungeon => $h3) {
      $database->insert('dungeoncrawler_content_h3_room_anchors')->fields([
        'dungeon_id' => $dungeon, 'room_id' => 'room', 'h3_index' => $h3, 'h3_resolution' => 14,
      ])->execute();
    }
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district', 'room_id' => 'room', 'h3_index' => '8e754e64b8ae8df',
      'h3_resolution' => 14, 'cell_role' => 'room_hex', 'source_q' => -518, 'source_r' => -770,
    ])->execute();
    return $database;
  }

  public function testIndexRowsAboveScopeBudgetFailWithoutReturningPartialScope(): void {
    $service = $this->createScopeService(
      H3ScopeBudget::MAX_GEOMETRIES + 1,
      json_encode(['normalization' => H3SpatialHelper::NATIVE_H3_LEVEL_SPACE], JSON_THROW_ON_ERROR),
    );

    $this->expectException(\OutOfRangeException::class);
    $this->expectExceptionMessage('H3 spatial scope exceeds its work budget.');
    $service->forActor(7, 'district', 8, 9);
  }

  public function testOnlyCurrentAndAdjacentR11CellsAreReturned(): void {
    $metadata = json_encode(['normalization' => H3SpatialHelper::NATIVE_H3_LEVEL_SPACE], JSON_THROW_ON_ERROR);
    $actor_cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $actor_chunk = H3SpatialHelper::h3CellCenterIndex($actor_cell, 11);
    $chunks = H3SpatialHelper::r11ChunkAndNeighbors($actor_chunk);
    $neighbor_cell = H3SpatialHelper::h3CellCenterIndex($chunks[1], 14);
    $outside_cell = H3SpatialHelper::h3CellAtOffset($actor_cell, 120, 0);
    $outside_chunk = H3SpatialHelper::h3CellCenterIndex($outside_cell, 11);
    self::assertNotContains($outside_chunk, $chunks);

    $service = $this->createScopeService(0, $metadata, [$actor_cell, $neighbor_cell, $outside_cell]);
    $scope = $service->forActor(7, 'district', 8, 9);

    self::assertIsArray($scope);
    self::assertContains($actor_cell, array_keys($scope['cells_by_room']['room']));
    self::assertContains($neighbor_cell, array_keys($scope['cells_by_room']['room']));
    self::assertNotContains($outside_cell, array_keys($scope['cells_by_room']['room']));
  }

  public function testScopeRejectsAnIncorrectIndexedChunk(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $chunk = H3SpatialHelper::h3CellCenterIndex($cell, 11);
    $wrong_chunk = H3SpatialHelper::r11ChunkAndNeighbors($chunk)[1];
    $service = $this->createScopeService(0, '{}', [$cell], 1, NULL, [], 'pc', $wrong_chunk);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('has an invalid chunk for H3 cell');
    $service->forActor(7, 'district', 8, 9);
  }

  public function testRoomAuthorityRowsAboveBudgetFailWithoutReturningPartialScope(): void {
    $service = $this->createScopeService(
      1,
      json_encode(['normalization' => H3SpatialHelper::NATIVE_H3_LEVEL_SPACE], JSON_THROW_ON_ERROR),
      [],
      H3ScopeBudget::MAX_BINDINGS + 1,
    );

    $this->expectException(\OutOfRangeException::class);
    $this->expectExceptionMessage('H3 spatial scope exceeds its work budget.');
    $service->forActor(7, 'district', 8, 9);
  }

  public function testScopeComposesOnlyCampaignDistrictsInTheAuthoredContext(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $chunk = H3SpatialHelper::h3CellCenterIndex($cell, 11);
    $neighbor = H3SpatialHelper::h3CellCenterIndex(H3SpatialHelper::r11ChunkAndNeighbors($chunk)[1], 14);
    $outside_neighbor = H3SpatialHelper::h3CellAtOffset($cell, 120, 0);
    $other = H3SpatialHelper::latLngToH3Index(45.0, 45.0, 14);
    $service = $this->createScopeService(0, '{}', [$cell], 1, 'world-a', [
      ['id' => 'same', 'campaign' => 7, 'context' => 'world-a', 'cell' => $neighbor, 'extra_cells' => [$outside_neighbor]],
      ['id' => 'different-world', 'campaign' => 7, 'context' => 'world-a', 'world_id' => 'world-b', 'cell' => $neighbor],
      ['id' => 'different-level', 'campaign' => 7, 'context' => 'world-a', 'level_id' => -1, 'cell' => $neighbor],
      ['id' => 'different-context', 'campaign' => 7, 'context' => 'world-b', 'cell' => $neighbor],
      ['id' => 'foreign', 'campaign' => 8, 'context' => 'world-a', 'cell' => $neighbor],
      ['id' => 'far', 'campaign' => 7, 'context' => 'world-a', 'cell' => $other],
    ]);
    $scope = $service->forActor(7, 'district', 8, 9);
    self::assertEqualsCanonicalizing(['district', 'same'], $scope['dungeon_ids']);
    self::assertArrayHasKey('same-room', $scope['cells_by_room']);
    self::assertSame('district', $scope['room_dungeons']['room']);
    self::assertSame('same', $scope['room_dungeons']['same-room']);
    self::assertSame([-1 => ['different-level']], $scope['adjacent_dungeon_ids']);
    self::assertArrayNotHasKey($outside_neighbor, $scope['cells_by_room']['same-room']);
    self::assertArrayNotHasKey('different-world-room', $scope['cells_by_room']);
    self::assertArrayNotHasKey('different-level-room', $scope['cells_by_room']);
    self::assertArrayNotHasKey('different-context-room', $scope['cells_by_room']);
    self::assertArrayNotHasKey('foreign-room', $scope['cells_by_room']);
    self::assertArrayNotHasKey('far-room', $scope['cells_by_room']);
  }

  public function testScopeLoadsOnlyImmediateAdjacentLayers(): void {
    $method = new \ReflectionMethod(NativeH3ScopeService::class, 'adjacentLayerLevels');
    self::assertSame([-1, 0, 1], $method->invoke(NULL, 0));
    self::assertSame([-2, -1, 0], $method->invoke(NULL, -1));
    self::assertSame([PHP_INT_MAX - 1, PHP_INT_MAX], $method->invoke(NULL, PHP_INT_MAX));
  }

  public function testScopeWithoutAuthoredContextDoesNotJoinNearbyDistricts(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $service = $this->createScopeService(0, '{}', [$cell], 1, NULL, [
      ['id' => 'nearby', 'campaign' => 7, 'context' => 'world-a', 'cell' => $cell],
    ]);
    $scope = $service->forActor(7, 'district', 8, 9);
    self::assertSame(['district'], $scope['dungeon_ids']);
    self::assertArrayNotHasKey('nearby-room', $scope['cells_by_room']);
  }

  public function testAuthorizedInternalScopeCanCenterOnNonPlayerActor(): void {
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $service = $this->createScopeService(0, '{}', [$cell], 1, NULL, [], 'npc');
    $scope = $service->forAuthorizedActor(7, 'district', 8);
    self::assertSame('actor-instance', $scope['actor_instance_id']);
    self::assertSame(4, $scope['level_q']);
    self::assertSame(-3, $scope['level_r']);
    self::assertArrayHasKey($cell, $scope['cells_by_room']['room']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('has no authoritative room position');
    $service->forActor(7, 'district', 8, 9);
  }

  /**
   * Builds a scope service with optional extra H3 cells in the indexed table.
   *
   * @param array<int, string> $additional_cells
   *   Native H3 cells to insert alongside the actor's current cell.
   */
  private function createScopeService(
    int $row_count,
    string $metadata,
    array $additional_cells = [],
    int $room_authority_row_count = 1,
    ?string $context = NULL,
    array $additional_dungeons = [],
    string $actor_type = 'pc',
    ?string $indexed_chunk_override = NULL,
    ?NativeH3DistrictLoader $district_loader = NULL,
  ): NativeH3ScopeService {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT)');
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, location_type TEXT, location_ref TEXT, last_room_id TEXT, position_q INTEGER, position_r INTEGER, is_active INTEGER, type TEXT)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (id INTEGER PRIMARY KEY, dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, cell_role TEXT, h3_resolution INTEGER, metadata TEXT)');
    $canonical_metadata = [
      'world_id' => 'world-a',
      'level_id' => 0,
    ];
    if ($context !== NULL) {
      $canonical_metadata['map_context_id'] = $context;
    }
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 7,
      'dungeon_id' => 'district',
      'dungeon_data' => json_encode(['hex_map' => ['metadata' => ['canonical_metadata' => $canonical_metadata]]], JSON_THROW_ON_ERROR),
      'world_id' => $canonical_metadata['world_id'],
      'level_id' => $canonical_metadata['level_id'],
      'map_context_id' => $context,
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 8,
      'campaign_id' => 7,
      'instance_id' => 'actor-instance',
      'location_type' => 'room',
      'location_ref' => 'room',
      'last_room_id' => 'room',
      'position_q' => 0,
      'position_r' => 0,
      'is_active' => 1,
      'type' => $actor_type,
    ])->execute();
    for ($index = 0; $index < $room_authority_row_count; $index++) {
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => 7,
        'room_id' => 'room',
      ])->execute();
    }

    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $indexed_cells = array_merge(array_fill(0, $row_count, $cell), $additional_cells);
    foreach ($indexed_cells as $index => $indexed_cell) {
      $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
        'dungeon_id' => 'district',
        'room_id' => 'room',
        'h3_index' => $indexed_cell,
        'h3_chunk_res11' => $indexed_chunk_override ?? H3SpatialHelper::h3CellCenterIndex($indexed_cell, 11),
        'source_q' => $index,
        'source_r' => 0,
        'cell_role' => 'room_hex',
        'h3_resolution' => 14,
        'metadata' => $metadata,
      ])->execute();
    }
    foreach ($additional_dungeons as $district) {
      $database->insert('dc_campaign_maps')->fields([
        'campaign_id' => $district['campaign'],
        'dungeon_id' => $district['id'],
        'dungeon_data' => json_encode(['hex_map' => ['metadata' => ['canonical_metadata' => [
          'world_id' => $district['world_id'] ?? 'world-a',
          'level_id' => $district['level_id'] ?? 0,
          'map_context_id' => $district['context'],
        ]]]], JSON_THROW_ON_ERROR),
        'world_id' => $district['world_id'] ?? 'world-a',
        'level_id' => $district['level_id'] ?? 0,
        'map_context_id' => $district['context'],
      ])->execute();
      $database->insert('dc_campaign_districts')->fields([
        'campaign_id' => $district['campaign'],
        'room_id' => $district['id'] . '-room',
      ])->execute();
      foreach (array_merge([$district['cell']], $district['extra_cells'] ?? []) as $district_cell) {
        $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
          'dungeon_id' => $district['id'],
          'room_id' => $district['id'] . '-room',
          'h3_index' => $district_cell,
          'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($district_cell, 11),
          'source_q' => 0,
          'source_r' => 0,
          'cell_role' => 'room_hex',
          'h3_resolution' => 14,
          'metadata' => $metadata,
        ])->execute();
      }
    }

    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('buildCampaignAccessContext')->willReturn(['current_mode' => 'player']);
    $authorization->method('listPlayablePrincipals')->willReturn([['character_id' => 8]]);
    $authorization->method('canPlayAsCharacter')->willReturn(TRUE);
    $runtime_state = $this->createMock(CampaignRuntimeStateStore::class);
    $runtime_state->method('loadGameState')->willReturn(NULL);
    $positions = $this->createMock(NativeRoomPositionResolver::class);
    $positions->method('resolveWithDungeon')->willReturn([
      'h3_index' => $cell,
      'dungeon_id' => 'district',
      'level_q' => 4,
      'level_r' => -3,
    ]);

    $service = new NativeH3ScopeService(
      $database,
      $authorization,
      $runtime_state,
      $this->createMock(EncounterStateService::class),
      $this->createMock(CanonicalProjectionService::class),
      $positions,
      $district_loader ?? $this->createMock(NativeH3DistrictLoader::class),
    );
    return $service;
  }

}
