<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCompileValidationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Publishing the canonical Pickup Rocks shape repairs its entry component.
 *
 * Reproduces the canonical Rocks district: the hand-authored overrides leave
 * R14 mud cell 8e2a134892c8c2f (level 7:-6) outside the passable component of
 * the entry 8e2a134892cbb2f (level -18:14). The copy verifier and compile
 * traversability checker both reject that sheet; publish must repair it
 * through ordinary R14 H3 neighbors before compiling.
 */
#[Group('dungeoncrawler_content')]
final class DistrictTraversalPublishRepairTest extends UnitTestCase {

  private const DRAFT_ID = '33333333-3333-4333-8333-333333333333';
  private const DUNGEON_ID = 'new-dungeon-da55700f';
  private const ROOM_ID = 'district-ground-rocks';
  private const ROOM_VERSION_ID = '44444444-4444-4444-8444-444444444444';
  private const PLACEMENT_ID = '41d36cfc-97f8-4568-bc25-7a6e1af8aa66';
  private const ORIGIN_LAT = 39.955202710500274;
  private const ORIGIN_LNG = -75.1654752814796;
  private const START_H3 = '8e2a134892cbb2f';
  private const TARGET_H3 = '8e2a134892c8c2f';
  private const DISTRICT_H3 = '8a2a134892cffff';
  private const TARGET_Q = 7;
  private const TARGET_R = -6;
  private const MUD_LEVEL_KEYS = ['10:-5', '9:-5', '8:-5', '8:-6', '7:-6', '7:-4'];

  private Connection $database;
  private DungeonEditorService $editor;
  private PublishedDistrictCopyService $copy;

  protected function setUp(): void {
    parent::setUp();
    $options = ['database' => ':memory:', 'prefix' => ''];
    $this->database = new Connection(Connection::open($options), $options);
    $this->createSchema();

    $copy = new PublishedDistrictCopyService(
      $this->database,
      $this->createMock(CanonicalRoomProjectionService::class),
      $this->createMock(QueueFactory::class),
      $this->createMock(InventoryManagementService::class),
      $this->createMock(ConnectorDefinitionService::class),
    );
    $this->copy = $copy;
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(11);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('hasPermission')->willReturn(TRUE);
    $this->editor = new class(
      $this->database,
      $account,
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 5) . '/config/schemas',
      $copy,
    ) extends DungeonEditorService {

      public function __construct($db, $account, $uuid, $validator, $definitions, $schema, PublishedDistrictCopyService $copy) {
        parent::__construct($db, $account, $uuid, $validator, $definitions, $schema, NULL, NULL, NULL, NULL, $copy);
      }

      protected function roomPublicationStatus(string $version_id): ?array {
        return ['canonical_valid' => TRUE, 'completion_percent' => 100, 'error_count' => 0];
      }

      protected function planDistrictLevelTransitionRemediation(string $draft_id, array $dungeon): array {
        return ['edits' => [], 'deletes' => [], 'upserts' => []];
      }

    };
  }

  public function testRawRocksSurfaceIsDisconnectedAtCanonicalMudCell(): void {
    $raw = $this->rawRocksSurface();
    $surface = $raw['surface'];
    $counts = [];
    foreach ($surface['hexes'] as $hex) {
      $terrain = (string) $hex['terrain_type'];
      $counts[$terrain] = ($counts[$terrain] ?? 0) + 1;
    }
    $this->assertSame(2388, $counts['wall'] ?? 0);
    $this->assertSame(6, $counts['mud'] ?? 0);
    $this->assertSame(7, $counts['smooth_stone'] ?? 0);

    try {
      $this->assertCopiedTraversal($surface);
      $this->fail('Expected the raw Rocks surface to be reported disconnected.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame(
        sprintf('published_district_copy_traversal_disconnected:%s:%s', self::DUNGEON_ID, self::TARGET_H3),
        $exception->getMessage(),
      );
    }

    // DistrictCompileValidationService::validate() re-applies the level-wide
    // override sheet (applyHexOverrides), which would paint the wall mask back
    // to smooth_stone; validate the authored raw surface without that sheet.
    $raw_dungeon = $this->rawDungeon();
    unset($raw_dungeon['metadata']['district_hex_overrides']['']);
    $receipt = (new DistrictCompileValidationService())->validate(
      $raw_dungeon,
      $raw['rooms'],
      [
        'surface_id' => (string) $surface['surface_id'],
        'skip_editor_validation' => TRUE,
        'editor_findings' => [],
      ],
    );
    $blockers = array_values(array_filter(
      (array) ($receipt['blockers'] ?? []),
      static fn(array $blocker): bool => ($blocker['code'] ?? NULL) === 'district_compile_ground_disconnected',
    ));
    $this->assertNotSame([], $blockers);
    $subjects = (array) ($blockers[0]['subjects'] ?? []);
    $this->assertSame([self::DUNGEON_ID, self::START_H3], array_slice($subjects, 0, 2));
    $this->assertNotSame('', (string) ($subjects[2] ?? ''));
  }

  public function testPublishRepairsRocksTraversalAndCopyVerifierPasses(): void {
    $result = $this->editor->publish(self::DRAFT_ID, 1, 11, [
      'version' => '1.0.0',
      'publication_note' => 'Repair Rocks traversal.',
    ]);

    $this->assertSame(self::DUNGEON_ID, $result['dungeon_id']);
    $this->assertSame('published', $result['publication_status'] ?? $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['publication_status'])
      ->condition('dungeon_id', self::DUNGEON_ID)
      ->execute()
      ->fetchField());

    $package = $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['package_payload'])
      ->execute()
      ->fetchField();
    $this->assertIsString($package);
    $payload = json_decode($package, TRUE, 512, JSON_THROW_ON_ERROR);
    $layout = $payload['map_data']['district'];
    $this->assertSame(self::START_H3, $payload['entry_h3_index_res14']);
    $this->assertCopiedTraversal($layout);

    $cells = [];
    foreach ($layout['hexes'] as $hex) {
      $cells[strtolower((string) $hex['h3_index_res14'])] = $hex;
    }
    $this->assertSame(self::TARGET_H3, strtolower((string) ($cells[self::TARGET_H3]['h3_index_res14'] ?? '')));
    $this->assertSame(self::TARGET_Q, (int) $cells[self::TARGET_H3]['q']);
    $this->assertSame(self::TARGET_R, (int) $cells[self::TARGET_H3]['r']);
    $this->assertSame('mud', $cells[self::TARGET_H3]['terrain_type']);

    $version_id = (string) $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['version_id'])
      ->execute()
      ->fetchField();
    $encoded = (string) $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['dungeon_payload'])
      ->condition('version_id', $version_id)
      ->execute()
      ->fetchField();
    $published = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    // The repair writes its carved route cells into the district ground layer
    // (district_hex_overrides['']) while the authored mud and placement
    // overrides stay in the placement sheet; the published package surface
    // must expose the authored mud cell inside the entry component.
    $overrides = is_array($published['metadata']['district_hex_overrides'][''] ?? NULL)
      ? $published['metadata']['district_hex_overrides']['']
      : [];
    $repaired_level_hexes = 0;
    foreach ($overrides as $override) {
      if (is_array($override) && $this->isPassable((string) ($override['terrain_type'] ?? ''))) {
        $repaired_level_hexes++;
      }
    }
    $this->assertGreaterThan(0, $repaired_level_hexes, 'The published level override sheet must carry the repaired passable cells.');

    $entry = self::START_H3;
    $passable = [];
    foreach ($cells as $h3 => $cell) {
      if ($this->isPassable((string) $cell['terrain_type'])) {
        $passable[$h3] = TRUE;
      }
    }
    $reachable = $this->reachable($entry, $passable);
    $this->assertArrayHasKey(self::TARGET_H3, $reachable);

    $touched = 0;
    foreach (H3SpatialHelper::h3GridDisk(self::TARGET_H3, 1) as $neighbor) {
      $neighbor = strtolower((string) $neighbor);
      if (isset($cells[$neighbor]) && isset($passable[$neighbor])) {
        $this->assertArrayHasKey($neighbor, $reachable);
        $touched++;
      }
    }
    $this->assertGreaterThan(0, $touched);
  }

  private function isPassable(string $terrain): bool {
    $method = new \ReflectionMethod(PublishedDistrictCopyService::class, 'isPassableTerrain');
    return (bool) $method->invoke(NULL, $terrain);
  }

  private function reachable(string $entry, array $passable): array {
    $method = new \ReflectionMethod(PublishedDistrictCopyService::class, 'reachableH3Cells');
    return (array) $method->invoke($this->copy, $entry, $passable);
  }

  private function rawDungeon(): array {
    $encoded = (string) $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['dungeon_payload'])
      ->condition('draft_id', self::DRAFT_ID)
      ->execute()
      ->fetchField();
    return json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function rawRocksSurface(): array {
    $dungeon = $this->rawDungeon();
    $row = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['version_id', 'room_id', 'room_payload', 'payload_hash', 'published_at'])
      ->condition('version_id', self::ROOM_VERSION_ID)
      ->execute()
      ->fetchAssoc();
    $room = RoomEditorService::decodePublishedRoomSource(self::ROOM_VERSION_ID, $row);
    $surface = DistrictSurfaceCompiler::compile(
      $dungeon,
      [self::PLACEMENT_ID => $room],
      DistrictSurfaceCompiler::stableUuid('district-surface:' . self::DUNGEON_ID . ':' . json_encode($dungeon)),
    );
    return ['surface' => $surface, 'rooms' => [self::PLACEMENT_ID => $room]];
  }

  private function assertCopiedTraversal(array $layout): void {
    $verify = new \ReflectionMethod($this->copy, 'assertCopiedDistrictTraversal');
    $verify->invoke($this->copy, self::DUNGEON_ID, $layout, self::START_H3, ['metadata' => ['level_id' => 0]], NULL);
  }

  /**
   * Canonical Rocks reachable passable component from the default entry
   * hex -23:18 (243 cells, all smooth_stone except the stairs run).
   */

  /**
   * Authored ground room hexes: the canonical 2401-cell tactical grid.
   * Only the Rocks reachable component and the six mud cells are authored
   * passable; every other tactical hex is a wall, as in the published Rocks
   * surface (2152 wall cells against 243 reachable passable cells plus the
   * six isolated mud cells).
   */
  private function groundHexes(): array {
    $origin_index = H3SpatialHelper::latLngToH3Index(self::ORIGIN_LAT, self::ORIGIN_LNG, H3SpatialHelper::TACTICAL_RESOLUTION);
    $hexes = [];
    foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($origin_index, $cell);
      $hexes[] = [
        'q' => (int) $offset['q'],
        'r' => (int) $offset['r'],
        'terrain_type' => 'wall',
        'lighting' => 'bright_light',
      ];
    }
    return $hexes;
  }

  private function groundRoomHexes(): array {
    $origin_index = H3SpatialHelper::latLngToH3Index(self::ORIGIN_LAT, self::ORIGIN_LNG, H3SpatialHelper::TACTICAL_RESOLUTION);
    $overrides = $this->rocksOverrides();
    $level = $overrides[''];
    $place = $overrides[self::PLACEMENT_ID];
    // Ground room authored as the level-wide override sheet's visible surface,
    // except every non-mud cell beyond the entry's immediate ring is wall so
    // the raw surface shows the authored mud cells as an isolated passable
    // pocket outside the entry's component.
    $entry_ring = array_fill_keys(array_map('strtolower', H3SpatialHelper::h3GridDisk(self::START_H3, 1)), TRUE);
    $entry_cell = strtolower(self::START_H3);
    $hexes = [];
    foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($origin_index, $cell);
      $key = (int) $offset['q'] . ':' . (int) $offset['r'];
      $terrain = (string) ($level[$key]['terrain_type'] ?? 'wall');
      $elevation = is_int($level[$key]['elevation_ft'] ?? NULL) ? $level[$key]['elevation_ft'] : 0;
      $lighting = (string) ($level[$key]['lighting'] ?? 'bright_light');
      if (isset($place[$key])) {
        $terrain = (string) ($place[$key]['terrain_type'] ?? $terrain);
        $elevation = is_int($place[$key]['elevation_ft'] ?? NULL) ? $place[$key]['elevation_ft'] : $elevation;
        $lighting = (string) ($place[$key]['lighting'] ?? $lighting);
      }
      if (!in_array($key, self::MUD_LEVEL_KEYS, TRUE) && !isset($entry_ring[$cell]) && $cell !== $entry_cell) {
        $terrain = 'wall';
      }
      $hexes[] = ['q' => (int) $offset['q'], 'r' => (int) $offset['r'], 'terrain_type' => $terrain, 'elevation_ft' => $elevation, 'lighting' => $lighting];
    }
    return $hexes;
  }

  private function groundRoom(): array {
    return [
      'room_id' => self::ROOM_ID,
      'name' => 'District Ground',
      'room_type' => 'street',
      'description' => 'A new district starter with every tactical hex set as wall.',
      'hexes' => $this->groundRoomHexes(),
      'entry_ports' => [
        ['port_id' => 'entry-1', 'hex' => ['q' => -18, 'r' => 14], 'edge' => 2, 'label' => 'Default entry', 'arrival_facing' => 5, 'is_default' => TRUE, 'tags' => []],
      ],
      'exit_ports' => [],
      'placements' => [],
      'metadata' => ['tags' => []],
    ];
  }

  /**
   * Canonical Rocks override sheets: the level-wide sheet is the ordinary
   * district terrain basis (every tactical hex set to the base ground
   * terrain, except the six mud cells, plus the authored stairs run), with
   * the ground placement's authored mud overrides on top.
   */
  private function rocksOverrides(): array {
    $origin_index = H3SpatialHelper::latLngToH3Index(self::ORIGIN_LAT, self::ORIGIN_LNG, H3SpatialHelper::TACTICAL_RESOLUTION);
    $sheet = [];
    foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($origin_index, $cell);
      $key = (int) $offset['q'] . ':' . (int) $offset['r'];
      if (in_array($key, self::MUD_LEVEL_KEYS, TRUE)) {
        continue;
      }
      $sheet[$key] = ['terrain_type' => 'smooth_stone'];
    }
    foreach (['0:0' => 0, '0:1' => -5, '0:2' => -10, '0:3' => -15, '0:4' => -20] as $key => $elevation) {
      $sheet[$key] = ['terrain_type' => 'stairs', 'elevation_ft' => $elevation];
    }
    return ['' => $sheet, self::PLACEMENT_ID => $this->rocksPlacementOverrides()];
  }

  private function rocksPlacementOverrides(): array {
    return json_decode('{"13:1":{"elevation_ft":-3},"14:1":{"elevation_ft":-6},"15:1":{"elevation_ft":-10},"16:1":{"elevation_ft":-10},"17:1":{"elevation_ft":-3},"11:1":{"terrain_type":"smooth_stone","elevation_ft":1,"lighting":"bright_light"},"10:-5":{"terrain_type":"mud","elevation_ft":0,"lighting":"bright_light"},"9:-5":{"terrain_type":"mud","elevation_ft":0,"lighting":"bright_light"},"8:-5":{"terrain_type":"mud","elevation_ft":0,"lighting":"bright_light"},"7:-4":{"terrain_type":"mud","elevation_ft":0,"lighting":"bright_light"},"1:3":{"terrain_type":"smooth_stone","elevation_ft":20,"lighting":"bright_light"},"8:-6":{"terrain_type":"mud","elevation_ft":0,"lighting":"bright_light"},"7:-6":{"terrain_type":"mud","elevation_ft":0,"lighting":"bright_light"}}', TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function rocksPayload(): array {
    $origin = ['latitude' => self::ORIGIN_LAT, 'longitude' => self::ORIGIN_LNG];
    return [
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_id' => self::DUNGEON_ID,
      'name' => 'Pickup Rocks',
      'description' => 'Pickup Rocks district fixture.',
      'depth' => 1,
      'theme' => 'forest',
      'kind' => 'district',
      'hex_grid' => ['orientation' => 'flat-top', 'hex_size_ft' => 5, 'origin' => ['q' => 0, 'r' => 0], 'coordinate_system' => 'axial'],
      'room_placements' => [[
        'placement_id' => self::PLACEMENT_ID,
        'room_id' => self::ROOM_ID,
        'version_id' => self::ROOM_VERSION_ID,
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'District Ground',
        'is_level_entrance' => TRUE,
        'tags' => [],
      ]],
      'port_links' => [],
      'regions' => [],
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'test'],
        'catalog_version' => str_repeat('a', 64),
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_origin' => $origin,
        'district_start_location' => [
          'world_id' => 'Forseti',
          'level_id' => 0,
          'district_id' => self::DISTRICT_H3,
          'tactical_hex_id' => self::START_H3,
        ],
        'district_hex_overrides' => $this->rocksOverrides(),
      ],
    ];
  }

  private function createSchema(): void {
    $db = $this->database;
    $db->query('CREATE TABLE dungeoncrawler_content_dungeons (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT UNIQUE, name TEXT, description TEXT, theme TEXT, dungeon_data TEXT, source_dungeon_id TEXT, created INTEGER, updated INTEGER, published_version_id TEXT, publication_status TEXT, created_by INTEGER, updated_by INTEGER, world_id TEXT, level_id INTEGER, district_h3 TEXT, h3_resolution INTEGER, UNIQUE(world_id, level_id, district_h3, h3_resolution))');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeon_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT UNIQUE, dungeon_id TEXT, version TEXT, schema_version TEXT, dungeon_payload TEXT, last_validation_run TEXT, payload_hash TEXT, catalog_version TEXT, publication_note TEXT, source TEXT, published_by INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE dc_dungeon_connector_snapshots (version_id TEXT PRIMARY KEY, dungeon_id TEXT, snapshot_data TEXT, snapshot_hash TEXT)');
    $db->query('CREATE TABLE dungeoncrawler_content_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id TEXT UNIQUE, dungeon_id TEXT, to_dungeon_id TEXT, world_id TEXT, from_level_id INTEGER, to_level_id INTEGER, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT, direction TEXT, kind TEXT, default_state TEXT, trap_data TEXT, lock_data TEXT, requirements_data TEXT, description TEXT, travel_cost FLOAT, is_discovered_default INTEGER, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_h3_room_anchors (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, h3_resolution INTEGER, h3_index TEXT, center_latitude FLOAT, center_longitude FLOAT, reference_q INTEGER, reference_r INTEGER, hex_size_meters FLOAT, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_h3_room_cells (id INTEGER PRIMARY KEY AUTOINCREMENT, dungeon_id TEXT, room_id TEXT, cell_role TEXT, h3_resolution INTEGER, h3_index TEXT, h3_chunk_res11 TEXT, source_q INTEGER, source_r INTEGER, center_latitude FLOAT, center_longitude FLOAT, metadata TEXT, created INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_district_copy_packages (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT UNIQUE, dungeon_id TEXT, package_payload TEXT, world_id TEXT, level_id INTEGER, map_context_id TEXT, district_h3 TEXT, h3_resolution INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeon_editor_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_id TEXT UNIQUE, dungeon_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, dungeon_payload TEXT, payload_hash TEXT, created_by INTEGER, updated_by INTEGER, created_at INTEGER, updated_at INTEGER, published_version_id TEXT, last_validation_run TEXT)');
    $db->query('CREATE TABLE dungeoncrawler_content_dungeon_editor_commands (id INTEGER PRIMARY KEY AUTOINCREMENT, command_id TEXT UNIQUE, draft_id TEXT, base_revision INTEGER, result_revision INTEGER, command_type TEXT, command_payload TEXT, inverse_payload TEXT, issued_by INTEGER, issued_at INTEGER, result_hash TEXT)');
    $db->query('CREATE TABLE dungeoncrawler_content_room_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, version_id TEXT UNIQUE, room_id TEXT, room_payload TEXT, payload_hash TEXT, published_at INTEGER)');
    $db->query('CREATE TABLE dungeoncrawler_content_editor_warning_reviews (id INTEGER PRIMARY KEY AUTOINCREMENT, draft_id TEXT, code TEXT, revision INTEGER, accepted_by INTEGER, accepted_at INTEGER)');

    $dungeon = $this->rocksPayload();
    $encoded_dungeon = json_encode($dungeon, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'draft_id' => self::DRAFT_ID,
      'dungeon_id' => self::DUNGEON_ID,
      'base_version_id' => NULL,
      'revision' => 1,
      'status' => 'active',
      'dungeon_payload' => $encoded_dungeon,
      'payload_hash' => hash('sha256', $encoded_dungeon),
      'created_by' => 11,
      'updated_by' => 11,
      'created_at' => time(),
      'updated_at' => time(),
      'published_version_id' => NULL,
    ])->execute();
    $db->insert('dungeoncrawler_content_editor_warning_reviews')->fields([
      'draft_id' => self::DRAFT_ID,
      'code' => 'site_contents_empty',
      'revision' => 1,
      'accepted_by' => 11,
      'accepted_at' => time(),
    ])->execute();

    $room = $this->groundRoom();
    $encoded_room = json_encode($room, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => self::ROOM_VERSION_ID,
      'room_id' => self::ROOM_ID,
      'room_payload' => $encoded_room,
      'payload_hash' => hash('sha256', $encoded_room),
      'published_at' => time(),
    ])->execute();
  }

}
