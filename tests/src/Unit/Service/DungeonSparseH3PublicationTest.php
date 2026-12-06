<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\ConnectorProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class DungeonSparseH3PublicationTest extends UnitTestCase {

  public function testBatchedReplacementPreservesTransformedCellsAndOtherDungeons(): void {
    [$editor, $database, $dungeon] = $this->fixture();

    $result = $editor->rebuildSparseH3Mappings('site', $dungeon, 42);

    $this->assertSame(['anchor_writes' => 1, 'cell_writes' => 130], $result);
    $rows = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c')->condition('dungeon_id', 'site')->orderBy('source_r')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(130, $rows);
    $this->assertSame(5, (int) $rows[0]['source_q']);
    $this->assertSame(-2, (int) $rows[0]['source_r']);
    $this->assertSame(127, (int) $rows[129]['source_r']);
    $point = H3SpatialHelper::projectDungeonLevelCell('site', 5, 127);
    $this->assertSame(
      $point['h3_index'],
      $rows[129]['h3_index'],
    );
    $this->assertSame(H3SpatialHelper::h3CellCenterIndex($point['h3_index'], 11), $rows[129]['h3_chunk_res11']);
    $this->assertCount(130, array_unique(array_column($rows, 'h3_index')));
    $this->assertSame(1, H3SpatialHelper::h3GridDistance($rows[128]['h3_index'], $rows[129]['h3_index']));
    $this->assertSame(42, (int) $rows[129]['updated']);
    $this->assertSame(1, $this->countRows($database, 'other'));
    $anchor = $database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->fields('a')->condition('dungeon_id', 'site')->execute()->fetchAssoc();
    $this->assertSame(5, (int) $anchor['reference_q']);
    $this->assertSame(-2, (int) $anchor['reference_r']);
    $this->assertNull($anchor['hex_size_meters']);
    $this->assertSame('native_h3_level_space', json_decode($anchor['metadata'], TRUE)['normalization']);
  }

  public function testDenseCellSetIsFullyIndexedAcrossInsertBatches(): void {
    $hexes = [];
    for ($q = 0; $q < 140; $q++) {
      for ($r = 0; $r < 140; $r++) {
        $hexes[] = ['q' => $q, 'r' => $r];
        if (count($hexes) === 19455) {
          break 2;
        }
      }
    }
    [$editor, $database, $dungeon] = $this->fixture(FALSE, $hexes);

    $result = $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
    $rows = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c')->condition('dungeon_id', 'site')->execute()->fetchAll(\PDO::FETCH_ASSOC);

    $this->assertSame(19455, $result['cell_writes']);
    $this->assertCount(19455, $rows);
    $this->assertCount(19455, array_unique(array_column($rows, 'h3_index')));
  }

  /**
   * Connectors use the same placed-cell H3 projection as sparse publication.
   */
  public function testConnectorEndpointsMatchPublishedPlacedCells(): void {
    [$editor, $database, $dungeon] = $this->fixture();
    $dungeon['kind'] = 'district';
    $dungeon['metadata']['h3_origin'] = ['latitude' => 90, 'longitude' => 0];
    $database->query('CREATE TABLE {dungeoncrawler_content_connections}
      (connection_id TEXT, dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT,
       from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER,
       from_h3_index_res14 TEXT, to_h3_index_res14 TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_room_versions}
      (version_id TEXT, room_payload TEXT, payload_hash TEXT)');
    $room = json_encode([
      'hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
      'entry_ports' => [['port_id' => 'entry', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0]],
      'exit_ports' => [['port_id' => 'exit', 'hex' => ['q' => 1, 'r' => 0], 'edge' => 0]],
    ], JSON_THROW_ON_ERROR);
    $database->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => 'room-version',
      'room_payload' => $room,
      'payload_hash' => hash('sha256', $room),
    ])->execute();
    $dungeon['port_links'] = [
      [
        'link_id' => 'fixture-link',
        'from' => ['placement_id' => 'placed-room', 'port_id' => 'exit'],
        'to' => ['placement_id' => 'placed-room', 'port_id' => 'entry'],
      ],
    ];

    $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
    $connector = (new ConnectorProjectionService($database))->project('site', $dungeon)[0];
    foreach (['from', 'to'] as $side) {
      $cell_h3 = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->fields('c', ['h3_index'])
        ->condition('dungeon_id', 'site')
        ->condition('room_id', 'room')
        ->condition('source_q', $connector[$side . '_hex_q'])
        ->condition('source_r', $connector[$side . '_hex_r'])
        ->execute()->fetchField();
      $this->assertSame($cell_h3, $connector[$side . '_h3_index_res14']);
    }
  }

  /**
   * Districts use the same native cells for the same level coordinates.
   */
  public function testDistrictPublicationUsesSharedNativeCells(): void {
    [$editor, $database, $dungeon] = $this->fixture(FALSE, [
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      ['q' => 2, 'r' => 0],
    ]);
    $dungeon['kind'] = 'district';
    $dungeon['room_placements'][0]['origin'] = ['q' => 0, 'r' => 0];
    $dungeon['room_placements'][0]['rotation_steps'] = 0;
    $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
    $cells = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index', 'source_q', 'source_r', 'center_latitude', 'center_longitude'])
      ->condition('dungeon_id', 'site')->orderBy('source_r')->orderBy('source_q')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(3, array_unique(array_column($cells, 'h3_index')));
    $cell = $cells[0];
    $shared = H3SpatialHelper::projectDungeonLevelCell('another-district', 0, 0, 'district');
    $this->assertSame($cell['h3_index'], $shared['h3_index']);
    $this->assertSame(
      $cell['h3_index'],
      H3SpatialHelper::latLngToH3Index((float) $cell['center_latitude'], (float) $cell['center_longitude'], 14),
    );
    $this->assertSame(1, H3SpatialHelper::h3GridDistance($cells[0]['h3_index'], $cells[1]['h3_index']));
    $this->assertSame(
      H3SpatialHelper::h3CellParent($cells[0]['h3_index'], 9),
      H3SpatialHelper::h3CellParent($cells[2]['h3_index'], 9),
    );
  }

  public function testPolarDistrictPublicationAndRuntimeProjectionUseTheSameCells(): void {
    $hexes = [];
    foreach ([[0, 0], [1, 0], [1, -1], [0, -1], [-1, 0], [-1, 1], [0, 1]] as [$q, $r]) {
      $hexes[] = ['q' => $q, 'r' => $r];
    }
    [$editor, $database, $dungeon] = $this->fixture(FALSE, $hexes);
    $dungeon['kind'] = 'district';
    $dungeon['metadata']['h3_origin'] = ['latitude' => 90, 'longitude' => 0];
    $dungeon['room_placements'][0]['origin'] = ['q' => 0, 'r' => 0];
    $dungeon['room_placements'][0]['rotation_steps'] = 0;
    $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
    $cells = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index', 'source_q', 'source_r'])
      ->condition('dungeon_id', 'site')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $origin = H3SpatialHelper::latLngToH3Index(90, 0, 14);
    $this->assertCount(7, array_unique(array_column($cells, 'h3_index')));
    $projection = (new \ReflectionClass(CanonicalRoomProjectionService::class))->newInstanceWithoutConstructor();
    $room = (new \ReflectionMethod($projection, 'withProjectedH3RoomHexes'))->invoke(
      $projection, 'site', ['hexes' => $hexes], $dungeon['room_placements'][0],
      'district', H3SpatialHelper::districtOrigin($dungeon),
    );
    $expected = array_column($room['hexes'], 'h3_index_res14');
    $this->assertSame($origin, $expected[0]);
    $this->assertEqualsCanonicalizing($expected, array_column($cells, 'h3_index'));
    foreach (array_slice($expected, 1) as $cell) {
      $this->assertSame(1, H3SpatialHelper::h3GridDistance($origin, $cell));
    }
  }

  public function testInvalidDistrictOriginFailsBeforeReplacingExistingCells(): void {
    [$editor, $database, $dungeon] = $this->fixture();
    $dungeon['kind'] = 'district';
    $dungeon['metadata']['h3_origin'] = ['latitude' => 91, 'longitude' => 0];
    try {
      $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
      $this->fail('Invalid district origin must reject publication.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringContainsString('district origin', $exception->getMessage());
    }
    $this->assertOldIndex($database);
  }

  public function testDistrictPublicationAllowsCellsAcrossR9Parents(): void {
    [$editor, $database, $dungeon] = $this->fixture(FALSE, [
      ['q' => 0, 'r' => 0],
      ['q' => 0, 'r' => 9],
    ]);
    $dungeon['kind'] = 'district';
    $dungeon['room_placements'][0]['origin'] = ['q' => 0, 'r' => 0];
    $dungeon['room_placements'][0]['rotation_steps'] = 0;

    $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
    $cells = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index'])->condition('dungeon_id', 'site')
      ->execute()->fetchCol();
    $this->assertCount(2, $cells);
    $this->assertNotSame(
      H3SpatialHelper::h3CellParent($cells[0], 9),
      H3SpatialHelper::h3CellParent($cells[1], 9),
    );
  }

  public function testLaterRoomFailureRestoresPriorIndex(): void {
    [$editor, $database, $dungeon] = $this->fixture();
    $dungeon['room_placements'][] = $dungeon['room_placements'][0];
    $dungeon['room_placements'][1]['room_id'] = 'missing-room';
    $dungeon['room_placements'][1]['version_id'] = 'missing';

    try {
      $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
      $this->fail('Invalid later rooms must reject the entire replacement.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('canonical_sparse_h3_room_version_missing:missing-room', $exception->getMessage());
    }

    $this->assertOldIndex($database);
  }

  public function testBatchWriteFailureRestoresPriorIndex(): void {
    [$editor, $database, $dungeon] = $this->fixture(TRUE);
    try {
      $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
      $this->fail('A failed later insert batch must reject the replacement.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
    }
    $this->assertOldIndex($database);
  }

  public function testRebuildParticipatesInOuterPublicationTransaction(): void {
    [$editor, $database, $dungeon] = $this->fixture();
    $transaction = $database->startTransaction();
    $editor->rebuildSparseH3Mappings('site', $dungeon, 42);
    $this->assertSame(130, $this->countRows($database, 'site'));
    $transaction->rollBack();
    $this->assertOldIndex($database);
  }

  private function assertOldIndex(Connection $database): void {
    $this->assertSame(1, $this->countRows($database, 'site'));
    $row = $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c')->condition('dungeon_id', 'site')->execute()->fetchAssoc();
    $this->assertSame('old-room', $row['room_id']);
    $anchor = $database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->fields('a')->condition('dungeon_id', 'site')->execute()->fetchAssoc();
    $this->assertSame('old-room', $anchor['room_id']);
    $this->assertSame(1, $this->countRows($database, 'other'));
  }

  private function countRows(Connection $database, string $dungeon_id): int {
    return (int) $database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->condition('dungeon_id', $dungeon_id)->countQuery()->execute()->fetchField();
  }

  private function fixture(bool $duplicate_cell = FALSE, ?array $hexes = NULL): array {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells}
      (dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER,
       h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude REAL,
       center_longitude REAL, metadata TEXT, created INTEGER, updated INTEGER,
       UNIQUE(dungeon_id, room_id, cell_role, h3_resolution, source_q, source_r))');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_anchors}
      (dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT,
       center_latitude REAL, center_longitude REAL, reference_q INTEGER,
       reference_r INTEGER, hex_size_meters REAL, metadata TEXT,
       created INTEGER, updated INTEGER)');
    foreach (['site', 'other'] as $dungeon_id) {
      foreach (['cells', 'anchors'] as $suffix) {
        $database->insert('dungeoncrawler_content_h3_room_' . $suffix)
          ->fields(['dungeon_id' => $dungeon_id, 'room_id' => 'old-room'])->execute();
      }
    }
    $editor = $this->getMockBuilder(DungeonEditorService::class)
      ->disableOriginalConstructor()->onlyMethods(['roomVersion'])->getMock();
    (new \ReflectionProperty(DungeonEditorService::class, 'database'))->setValue($editor, $database);
    $hexes ??= [];
    if ($hexes === []) {
      for ($q = 0; $q < 130; $q++) {
        $hexes[] = ['q' => $q, 'r' => 0];
      }
    }
    if ($duplicate_cell) {
      $hexes[] = $hexes[0];
    }
    $editor->method('roomVersion')->willReturnCallback(static fn(string $id): ?array => $id === 'room-version'
      ? ['hexes' => $hexes, 'entry_ports' => [['hex' => ['q' => 0, 'r' => 0], 'is_default' => TRUE]]]
      : NULL);
    $dungeon = ['dungeon_id' => 'site', 'room_placements' => [[
      'placement_id' => 'placed-room', 'room_id' => 'room', 'version_id' => 'room-version',
      'origin' => ['q' => 5, 'r' => -2], 'rotation_steps' => 1,
    ]]];
    return [$editor, $database, $dungeon];
  }

}
