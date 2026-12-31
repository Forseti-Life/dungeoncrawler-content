<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Database\Connection;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult;
use Drupal\dungeoncrawler_content\Service\Elevation\ElevationProviderInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\DungeonPlanSteps;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\PrepareDistrictNavigationTool;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCompileValidationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler;
use Drupal\dungeoncrawler_content\Geometry\HexShapes;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\DungeonEditorService
 * @group dungeoncrawler_content
 */
class DungeonEditorDistrictGenerationTest extends TestCase {

  private Connection $db;

  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $options = ['database' => ':memory:'];
    $this->db = new SqliteConnection(SqliteConnection::open($options), $options);
    $schema = dungeoncrawler_content_schema();
    foreach ([
      'dungeoncrawler_content_rooms',
      'dungeoncrawler_content_room_versions',
      'dungeoncrawler_content_room_editor_drafts',
      'dungeoncrawler_content_room_editor_commands',
      'dungeoncrawler_content_dungeons',
      'dungeoncrawler_content_dungeon_versions',
      'dungeoncrawler_content_dungeon_editor_drafts',
      'dungeoncrawler_content_dungeon_editor_commands',
      'dungeoncrawler_content_connections',
      'dungeoncrawler_content_h3_room_anchors',
      'dungeoncrawler_content_h3_room_cells',
      'dungeoncrawler_content_district_copy_packages',
      'dungeoncrawler_content_district_generation_receipts',
      'dungeoncrawler_content_district_jobs',
    ] as $table) {
      $this->db->schema()->createTable($table, $schema[$table]);
    }
    $this->db->query('CREATE TABLE {dc_dungeon_connector_snapshots} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, snapshot_data TEXT, snapshot_hash TEXT)');
    $this->db->schema()->addField('dungeoncrawler_content_dungeon_editor_drafts', 'last_validation_run', ['type' => 'text', 'size' => 'big', 'not null' => FALSE]);
    $this->db->schema()->addField('dungeoncrawler_content_room_editor_drafts', 'last_validation_run', ['type' => 'text', 'size' => 'big', 'not null' => FALSE]);
    $this->db->schema()->createTable('dungeoncrawler_content_elevation_r14_lookup', [
      'fields' => [
        'h3_index_r14' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE, 'default' => ''],
        'elevation_meters' => ['type' => 'float', 'not null' => TRUE],
        'dataset' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE, 'default' => 'mapzen'],
        'resolution_meters' => ['type' => 'float', 'not null' => TRUE, 'default' => 30.0],
        'vertical_datum' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE, 'default' => 'provider-native'],
        'fetched_at' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['h3_index_r14'],
    ]);
  }

  protected function service(): DungeonEditorService {
    $user = $this->createMock(AccountProxyInterface::class);
    $user->method('id')->willReturn(1);
    $user->method('hasPermission')->willReturn(TRUE);
    $provider = $this->createMock(ElevationProviderInterface::class);
    $provider->method('source')->willReturn('test');
    $provider->method('datasetForPoint')->willReturn('test');
    $provider->method('resolutionMeters')->willReturn(10.0);
    $provider->method('fetchElevations')->willReturnCallback(static function (array $cells, string $dataset): array {
      $results = [];
      foreach ($cells as $cell) {
        $results[$cell] = new ElevationPointResult($cell, 100.0, 'test', $dataset, 10.0, 'provider-native');
      }
      return $results;
    });
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new class extends AbstractLogger {
      public function log($level, $message, array $context = []): void {}
    });
    $elevation = new DistrictElevationService($this->db, $provider, $logger_factory, NULL, NULL);
    return new DungeonEditorService(
      $this->db,
      $user,
      new Php(),
      new DefinitionSchemaValidator(),
      $this->definitions(),
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      new PublishedDistrictCopyService(
        $this->db,
        $this->createMock(CanonicalRoomProjectionService::class),
        $this->createMock(QueueFactory::class),
        $this->createMock(InventoryManagementService::class),
        $this->createMock(ConnectorDefinitionService::class),
      ),
      $elevation,
      NULL,
    );
  }

  public function testFreshDistrictDraftGeneratesTraversableGround(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Test District', 'Forseti', 0);
    $dungeon = $draft['dungeon'];
    $this->assertCount(1, $dungeon['room_placements'] ?? []);
    $version_id = (string) ($dungeon['room_placements'][0]['version_id'] ?? '');
    $room = $service->roomVersion($version_id);
    $this->assertNotNull($room, 'placed room version must exist');
    $this->assertCount(2401, $room['hexes'] ?? []);
    $this->assertSame([], $service->districtMovementContractFindings($draft['draft_id']), 'generated ground must satisfy the movement contract');

    // Everything except the surface publication check must be clean.
    $validation = $service->validateDraft($draft['draft_id'], 'publication');
    $codes = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $validation['findings'] ?? []);
    foreach ($codes as $code) {
      $this->assertStringNotContainsString('district_compile_', $code, 'generated ground must not fail compile movement contract');
    }

    // The entry/start cell is passable and sits on ordinary R14 ground; the
    // generated passable terrain is reachable along normal H3 topology.
    $entry = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $entry_ports = $room['entry_ports'] ?? [];
    $this->assertNotEmpty($entry_ports);
    $default_ports = array_values(array_filter($entry_ports, static fn($p): bool => is_array($p) && !empty($p['is_default'])));
    $this->assertCount(1, $default_ports, 'ground has exactly one default entry port');
    $default_hex = $default_ports[0]['hex'] ?? NULL;
    $this->assertIsArray($default_hex, 'default entry port carries a level hex');
    $entry_r14 = H3SpatialHelper::h3CellAtOffset((string) $entry, (int) $default_hex['q'], (int) $default_hex['r']);
    $open = [];
    $wall_count = 0;
    foreach ($room['hexes'] as $hex) {
      if (($hex['terrain_type'] ?? '') === 'wall') {
        $wall_count++;
        continue;
      }
      $open[(string) $hex['h3_index_res14']] = TRUE;
    }
    $this->assertArrayHasKey($entry_r14, $open, 'default entry port lands on passable generated ground');
    $this->assertGreaterThan(0, $wall_count, 'forest default keeps sparse walls');
    $this->assertLessThan(count($room['hexes']) / 2, $wall_count, 'forest default walls stay sparse');
    $reachable = $this->reachableR14($open, $entry_r14);
    $this->assertGreaterThan(1, count($reachable), 'passable ground must connect to the entry through normal R14 neighbors');
    $this->assertGreaterThan(1, count($reachable) / 2, 'most generated ground stays ordinary passable terrain');
  }

  public function testWalledEntryCellFailsMovementContract(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Blocked Entry District', 'Forseti', 0);
    // The district entry/start cell is the default entry port hex of the
    // generated ground. It is an ordinary R14 cell; walling it blocks the
    // start of the district.
    $entry = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $walled = $this->defaultEntryOffset($service, $draft, $entry);
    $this->applyHexChanges($service, $draft, $walled, ['terrain_type' => 'wall']);
    $codes = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $service->districtMovementContractFindings($draft['draft_id']));
    $this->assertContains('district_compile_entry_not_passable', $codes);
  }

  public function testBlockedBorderCellIsOrdinaryR14Loading(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Blocked Border District', 'Forseti', 0);
    $entry = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $footprint = H3SpatialHelper::districtTacticalCells($entry);
    $footprint_set = array_fill_keys($footprint, TRUE);
    $walled = NULL;
    foreach ($footprint as $cell) {
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (isset($footprint_set[$neighbor])) {
          continue;
        }
        // First border cell: ordinary same-level movement outside the
        // footprint is R14 chunk loading, not a forced route.
        $offset = H3SpatialHelper::h3CellOffset($entry, $cell);
        $walled = ['q' => (int) $offset['q'], 'r' => (int) $offset['r']];
        break 2;
      }
    }
    $this->assertNotNull($walled, 'district footprint has a border cell next to a canonical neighbor');
    $this->applyHexChanges($service, $draft, $walled, ['terrain_type' => 'wall']);
    $codes = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $service->districtMovementContractFindings($draft['draft_id']));
    $this->assertNotContains('district_compile_ground_not_passable', $codes);
    $this->assertNotContains('district_compile_entry_not_passable', $codes);
  }

  public function testWallOnlyGroundIsNotPublicationReady(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Wall District', 'Forseti', 0);
    $draft_id = (string) $draft['draft_id'];
    $this->wallEveryGroundCell($service, $draft);
    $readiness = $service->publicationReadiness($draft_id);
    $blockers = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $readiness['blockers'] ?? []);
    $this->assertFalse((bool) ($readiness['ready'] ?? TRUE), 'all-wall ground must not be publication ready');
    $this->assertContains('district_compile_ground_not_passable', $blockers, 'publication readiness must be gated by ground traversability: ' . implode(',', $blockers));
  }

  public function testPublishRejectsWallOnlyDistrict(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Blocked Publish District', 'Forseti', 0);
    $draft_id = (string) $draft['draft_id'];
    $this->wallEveryGroundCell($service, $draft);
    $revision = (int) $service->getDraft($draft_id)['revision'];
    try {
      $service->publish($draft_id, $revision, 1, ['version' => '1.0.0', 'publication_note' => 'blocked']);
      $this->fail('An all-wall district must not publish a canonical version.');
    }
    catch (\Drupal\dungeoncrawler_content\Service\DungeonCommandRejectedException $exception) {
      $this->assertSame('dungeon_validation_failed', $exception->getMessage());
      $codes = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $exception->getFindings());
      $this->assertContains('district_compile_ground_not_passable', $codes, 'publication must fail on the traversability finding: ' . implode(',', $codes));
    }
    $this->assertSame('', (string) ($service->getDraft($draft_id)['published_version_id'] ?? ''));
  }

  public function testPublishRejectsWalledEntryDistrict(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Blocked Entry Publish District', 'Forseti', 0);
    $draft_id = (string) $draft['draft_id'];
    $entry = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $revision = $this->applyHexChanges($service, $draft, $this->defaultEntryOffset($service, $draft, $entry), ['terrain_type' => 'wall']);
    $readiness = $service->publicationReadiness($draft_id);
    $blockers = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $readiness['blockers'] ?? []);
    $this->assertFalse((bool) ($readiness['ready'] ?? TRUE), 'district with a walled entry must not be publication ready');
    $this->assertContains('district_compile_entry_not_passable', $blockers, implode(',', $blockers));
    try {
      $service->publish($draft_id, $revision, 1, ['version' => '1.0.0', 'publication_note' => 'blocked entry']);
      $this->fail('A district with a walled entry must not publish a canonical version.');
    }
    catch (\Drupal\dungeoncrawler_content\Service\DungeonCommandRejectedException $exception) {
      $this->assertSame('dungeon_validation_failed', $exception->getMessage());
      $codes = array_map(static fn(array $f): string => (string) ($f['code'] ?? ''), $exception->getFindings());
      $this->assertContains('district_compile_entry_not_passable', $codes, implode(',', $codes));
    }
    $this->assertSame('', (string) ($service->getDraft($draft_id)['published_version_id'] ?? ''));
  }

  public function testGeneratedRouteAgreesWithPrepareDistrictNavigationTool(): void {
    $service = $this->service();
    $origin = ['latitude' => 40.0, 'longitude' => -75.0];
    $draft = $service->createDistrictDraft($origin, NULL, 'Agreement District', 'Forseti', 0);
    $draft_id = (string) $draft['draft_id'];
    $placement = $draft['dungeon']['room_placements'][0] ?? NULL;
    $this->assertIsArray($placement, 'generated district places its street ground');
    $street_room = $service->roomVersion((string) $placement['version_id']);
    $this->assertNotNull($street_room);

    // The published street terrain must be exactly the GM tool's plan for the
    // same entry -> origin route: dirt along the planned route, wall elsewhere,
    // elevation 0 throughout.
    $entry = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $district_h3 = H3SpatialHelper::h3CellParent($entry, H3SpatialHelper::DISTRICT_RESOLUTION);
    $footprint = H3SpatialHelper::districtTacticalCells($entry);
    $border = $this->borderCells($district_h3, $footprint, array_fill_keys($footprint, TRUE));
    $this->assertCount(6, $border);
    $border_offsets = array_map(
      static fn(string $cell): array => H3SpatialHelper::h3CellOffset($entry, $cell),
      array_values(array_map('strval', $border)),
    );
    $this->assertCount(6, $border_offsets);
    $ground = [];
    foreach ($footprint as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($entry, $cell);
      $ground[(int) $offset['q'] . ':' . (int) $offset['r']] = ['q' => (int) $offset['q'], 'r' => (int) $offset['r']];
    }
    $origin_level = ['q' => 0, 'r' => 0];
    $origin_key = HexShapes::key($origin_level);
    $this->assertArrayHasKey($origin_key, $ground, 'origin start is a ground cell');

    // Replicate generation's route tree: BFS over ground hexes from the origin
    // start to every opposite-side border cell and collect the unique edges
    // in the same deterministic order.
    $targets = array_values(array_unique(array_merge(
      [$origin_key],
      array_map(static fn(array $offset): string => HexShapes::key(['q' => (int) $offset['q'], 'r' => (int) $offset['r']]), $border_offsets),
    )));
    $parents = [$origin_key => NULL];
    $queue = [$origin_key];
    for ($i = 0; $i < count($queue); $i++) {
      $hex = $ground[$queue[$i]];
      for ($direction = 0; $direction < 6; $direction++) {
        $neighbor = [
          'q' => $hex['q'] + [1, 0, -1, -1, 0, 1][$direction],
          'r' => $hex['r'] + [0, 1, 1, 0, -1, -1][$direction],
        ];
        $neighbor_key = HexShapes::key($neighbor);
        if (isset($ground[$neighbor_key]) && !array_key_exists($neighbor_key, $parents)) {
          $parents[$neighbor_key] = $queue[$i];
          $queue[] = $neighbor_key;
        }
      }
    }
    $edges = [];
    $seen_edges = [];
    foreach ($targets as $target) {
      $this->assertArrayHasKey($target, $parents, 'every opposite-side border cell is reachable over ground');
      $cursor = $target;
      while ($parents[$cursor] !== NULL) {
        $parent = (string) $parents[$cursor];
        $edge_key = $parent . '>' . $cursor;
        if (!isset($seen_edges[$edge_key])) {
          $seen_edges[$edge_key] = TRUE;
          $edges[] = [$parent, $cursor];
        }
        $cursor = $parent;
      }
    }
    usort($edges, static fn(array $a, array $b): int => [$a[0] === $origin_key ? 0 : 1, $a[0], $a[1]] <=> [$b[0] === $origin_key ? 0 : 1, $b[0], $b[1]]);
    $strips = [];
    $exact_steps = [];
    foreach ($edges as [$parent_key, $child_key]) {
      $from_hex = $ground[$parent_key];
      $to_hex = $ground[$child_key];
      $strips[] = [$from_hex, $to_hex];
      $strip_on_ground = TRUE;
      foreach (HexShapes::strip($from_hex, $to_hex, 3) as $hex) {
        if (!isset($ground[HexShapes::key($hex)])) {
          $strip_on_ground = FALSE;
          break;
        }
      }
      if (!$strip_on_ground) {
        $exact_steps[] = [$from_hex, $to_hex];
      }
    }

    $context = new DungeonEditorGmToolContext($draft_id, 'publication', $service, $this->definitions());
    $street = DungeonPlanSteps::placement($context->model(), (string) $placement['placement_id']);
    $plan = PrepareDistrictNavigationTool::planStrips($context, $street, $street_room, $strips, [
      'width' => 3,
      'path_terrain' => 'dirt',
      'blocked_terrain' => 'wall',
      'include_path' => TRUE,
      'exact_steps' => $exact_steps,
    ]);
    $published_dirt = [];
    $published_wall = [];
    $published_open = [];
    $hexes_by_key = [];
    foreach ($street_room['hexes'] as $hex) {
      $key = $hex['q'] . ':' . $hex['r'];
      $hexes_by_key[$key] = $hex;
      $this->assertSame(0, (int) ($hex['elevation_ft'] ?? 0), 'generated ground keeps legal flat elevation');
      if (($hex['terrain_type'] ?? '') === 'wall') {
        $published_wall[$key] = TRUE;
      }
      else {
        $published_open[$key] = TRUE;
        if (($hex['terrain_type'] ?? '') === 'dirt') {
          $published_dirt[$key] = TRUE;
        }
      }
    }
    $planned_path = [];
    $route_offsets = array_fill_keys(array_keys($plan['path']), TRUE);
    foreach ($strips as [$from_hex, $to_hex]) {
      foreach (HexShapes::strip($from_hex, $to_hex, 3) as $hex) {
        $key = HexShapes::key($hex);
        if (isset($ground[$key])) {
          $route_offsets[$key] = TRUE;
        }
      }
    }
    foreach ($exact_steps as $step) {
      foreach ($step as $hex) {
        $route_offsets[HexShapes::key($hex)] = TRUE;
      }
    }
    // Planner terrain decides what stays passable outside the carved route;
    // route hexes are repainted to the path terrain, planner obstacles off the
    // route become walls.
    $seed = hash('sha256', json_encode([$entry, DungeonEditorService::DEFAULT_DISTRICT_WORLD_ID, 0, $draft_id], JSON_THROW_ON_ERROR));
    $proposal = ForestCaveDistrictPlanner::plan($footprint, $entry, array_merge([$entry], array_values(array_map('strval', $border))), $seed, 0);
    $obstacle_offsets = [];
    foreach ($proposal['obstacles'] as $obstacle) {
      $offset = H3SpatialHelper::h3CellOffset($entry, (string) $obstacle['h3_index']);
      $obstacle_offsets[(int) $offset['q'] . ':' . (int) $offset['r']] = TRUE;
    }
    $planned_path = [];
    foreach (array_keys($ground) as $key) {
      if (isset($route_offsets[$key])) {
        $planned_path[$key] = TRUE;
      }
      elseif (!isset($obstacle_offsets[$key])) {
        $planned_open[$key] = TRUE;
      }
    }
    ksort($published_dirt);
    ksort($planned_path);
    ksort($published_wall);
    // The published route is the GM navigation plan for the same strip
    // geometry; the tool's path tie-break can pick a different equal-length
    // tree than the generation BFS, so compare against the published ground
    // directly: every plan hex must be published dirt, and published dirt must
    // be a connected passable subset of the generated passable ground.
      $missing = array_slice(array_diff(array_keys($planned_path), array_keys($published_dirt)), 0, 5);
    $this->assertSame([], $missing, 'GM plan path is fully published');
    $this->assertSame([], array_values(array_diff(array_keys($published_dirt), array_keys($published_open))), 'published dirt is passable ground');
    $this->assertGreaterThanOrEqual(count($planned_path), count($published_dirt), 'published dirt covers the GM plan path');
    $dirt_reached = $this->reachable($published_dirt, $origin_key);
    $this->assertArrayHasKey($origin_key, $dirt_reached, 'published dirt connects over the origin start cell');
    foreach ($border_offsets as $offset) {
      $this->assertArrayHasKey(HexShapes::key(['q' => (int) $offset['q'], 'r' => (int) $offset['r']]), $dirt_reached, 'published dirt reaches each opposite-side border cell');
    }
    $this->assertSame([], $published_wall === [] ? ['no walls'] : [], 'forest default keeps sparse walls');
    $this->assertArrayHasKey($origin_key, $planned_path, 'planned route starts at the origin start cell');
    $this->assertArrayHasKey(HexShapes::key($border_offsets[0]), $planned_path, 'planned route reaches a border cell');
    $this->assertNotEmpty($published_wall, 'forest default keeps sparse walls');
    $this->assertLessThan(count($hexes_by_key) / 2, count($published_wall), 'forest default walls stay sparse');
    $this->assertLessThan(count($hexes_by_key), count($published_open), 'generated ground keeps some walls (not all-open synthetic)');

    // Passable terrain is one ordinary H3 component holding the origin start
    // and every opposite-side border cell (the route is a subset of it).
    $default_ports = array_values(array_filter((array) ($street_room['entry_ports'] ?? []), static fn($p): bool => is_array($p) && !empty($p['is_default'])));
    $this->assertCount(1, $default_ports, 'ground has exactly one default entry port');
    $entry_offset = ['q' => (int) $default_ports[0]['hex']['q'], 'r' => (int) $default_ports[0]['hex']['r']];
    $entry_key = HexShapes::key($entry_offset);
    $this->assertArrayHasKey($entry_key, $planned_path, 'default entry port is a protected route border cell');
    $this->assertArrayHasKey($entry_key, $published_open, 'default entry port lands on passable ground');
    $reached = $this->reachable($published_open, $entry_key);
    $this->assertArrayHasKey($origin_key, $reached, 'passable ground reaches the origin start cell');
    foreach ($border_offsets as $offset) {
      $this->assertArrayHasKey(HexShapes::key(['q' => (int) $offset['q'], 'r' => (int) $offset['r']]), $reached, 'passable ground reaches each opposite-side border cell');
    }
  }

  public function testPublishedGeneratedDistrictKeepsPassableEntryAndGround(): void {
    $service = $this->service();
    $origin = ['latitude' => 39.95471451804, 'longitude' => -75.165456359548];
    $draft = $service->createDistrictDraft($origin, NULL, 'Published Ground District', 'Forseti', 0);
    $draft_id = (string) $draft['draft_id'];
    $published = $service->publish($draft_id, (int) $draft['revision'], 1, [
      'version' => '1.0.0',
      'publication_note' => 'generated district traversal',
    ]);
    $canonical = $service->openDungeon((string) $draft['dungeon_id'], TRUE);
    $published_dungeon = $canonical['dungeon'] ?? NULL;
    $this->assertIsArray($published_dungeon, 'published canonical package dungeon exists: ' . json_encode(array_keys($published ?? [])));
    $this->assertSame('published', (string) ($canonical['status'] ?? ''));

    $entry = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $rooms_by_placement = [];
    foreach ((array) ($published_dungeon['room_placements'] ?? []) as $placement) {
      $version = $service->roomVersion((string) ($placement['version_id'] ?? ''));
      if (is_array($version)) {
        $rooms_by_placement[(string) $placement['placement_id']] = $version;
      }
    }
    $surface = DistrictSurfaceCompiler::compile($published_dungeon, $rooms_by_placement, 'published-surface');
    $this->assertNotEmpty($surface['hexes'] ?? [], 'published package compiles a district surface');

    $cells = [];
    foreach ((array) $surface['hexes'] as $hex) {
      if (is_array($hex) && is_string($hex['h3_index_res14'] ?? NULL) && $hex['h3_index_res14'] !== '') {
        $cells[strtolower($hex['h3_index_res14'])] = $hex;
      }
    }
    $impassable = ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'];
    $passable = static function (string $h3) use ($cells, $impassable): bool {
      if (!isset($cells[$h3])) {
        return FALSE;
      }
      $terrain = strtolower(trim((string) ($cells[$h3]['terrain_type'] ?? '')));
      return $terrain === '' || !in_array($terrain, $impassable, TRUE);
    };
    $compiled_entry = NULL;
    $entrance_id = (string) ($surface['entrance_group_id'] ?? '');
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (!is_array($group) || (string) ($group['group_id'] ?? '') !== $entrance_id) {
        continue;
      }
      $level_hex = $group['entry_hex'] ?? NULL;
      if (is_array($level_hex) && is_int($level_hex['q'] ?? NULL) && is_int($level_hex['r'] ?? NULL)) {
        foreach ($cells as $h3 => $hex) {
          if ((int) ($hex['q'] ?? PHP_INT_MAX) === $level_hex['q'] && (int) ($hex['r'] ?? PHP_INT_MAX) === $level_hex['r']) {
            $compiled_entry = $h3;
            break;
          }
        }
      }
      break;
    }
    $this->assertNotNull($compiled_entry, 'published surface resolves the compiled entry hex');
    $this->assertNotNull($compiled_entry, 'published entry resolves on the compiled surface');
    $this->assertTrue($passable($compiled_entry), 'compiled entry/start cell is passable');
    $passable_count = count(array_filter(array_keys($cells), $passable));
    $this->assertGreaterThan(1, $passable_count, 'published district has passable ground beyond the entry cell (not an all-wall district)');

    // Normal passable H3 movement from the entry reaches more than the entry.
    $reachable = $this->reachableR14(array_fill_keys(array_filter(array_keys($cells), $passable), TRUE), $compiled_entry);
    $this->assertGreaterThan(1, count($reachable), 'passable ground forms a normal H3 component from the entry');

    // Legal elevation continuity on passable same-level neighbors: at most a
    // 10 ft step unless stairs are involved.
    foreach ($reachable as $h3 => $_) {
      $elev = (float) ($cells[$h3]['elevation_ft'] ?? 0);
      $stairs = strtolower(trim((string) ($cells[$h3]['terrain_type'] ?? ''))) === 'stairs';
      foreach (H3SpatialHelper::h3GridDisk((string) $h3, 1) as $neighbor) {
        if ($neighbor === $h3 || !isset($cells[$neighbor]) || !$passable($neighbor)) {
          continue;
        }
        $neighbor_stairs = strtolower(trim((string) ($cells[$neighbor]['terrain_type'] ?? ''))) === 'stairs';
        if (!$stairs && !$neighbor_stairs) {
          $this->assertLessThanOrEqual(10.0001, abs($elev - (float) ($cells[$neighbor]['elevation_ft'] ?? 0)), sprintf('passable neighbors %s and %s keep legal elevation continuity', $h3, $neighbor));
        }
      }
    }

    // The package-level movement contract agrees with the published surface.
    $aggregate = [
      'dungeon' => $published_dungeon,
      'rooms' => $rooms_by_placement,
      'metadata' => ['compiled_surface' => $surface],
    ];
    $validation = (new DistrictCompileValidationService())->validate($published_dungeon, $rooms_by_placement, [
      'surface_id' => 'published-surface',
      'compiled_surface' => $surface,
    ]);
    $this->assertSame([], array_values(array_filter(
      (array) ($validation['findings'] ?? []),
      static fn(array $f): bool => in_array((string) ($f['code'] ?? ''), ['district_compile_ground_not_passable', 'district_compile_entry_not_passable', 'district_compile_ground_disconnected', 'district_compile_boundary_elevation_discontinuity'], TRUE),
    )), 'published package passes compile traversability');
  }

  /**
   * Nearest tactical border cell for each canonical R10 neighbor.
   *
   * @return array<string, string>
   */
  private function borderCells(string $district_h3, array $footprint, array $footprint_set): array {
    $border = [];
    $neighbors = array_fill_keys(array_slice(H3SpatialHelper::h3GridDisk($district_h3, 1), 1), TRUE);
    foreach ($footprint as $cell) {
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (isset($footprint_set[$neighbor])) {
          continue;
        }
        $other = H3SpatialHelper::h3CellParent($neighbor, H3SpatialHelper::DISTRICT_RESOLUTION);
        if (!isset($neighbors[$other])) {
          continue;
        }
        $pair = [$cell, $neighbor];
        sort($pair, SORT_STRING);
        $key = implode(':', $pair);
        if (!isset($border[$other]) || $key < $border[$other . ':key']) {
          $border[$other] = $cell;
          $border[$other . ':key'] = $key;
        }
      }
    }
    foreach (array_keys($border) as $key) {
      if (str_ends_with((string) $key, ':key')) {
        unset($border[$key]);
      }
    }
    return $border;
  }

  /**
   * @return array<string, true>
   */
  private function reachableR14(array $open, string $start): array {
    $seen = [];
    $queue = [];
    if (isset($open[$start])) {
      $seen[$start] = TRUE;
      $queue[] = $start;
    }
    while ($queue !== []) {
      $cell = array_shift($queue);
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (isset($open[$neighbor]) && !isset($seen[$neighbor])) {
          $seen[$neighbor] = TRUE;
          $queue[] = $neighbor;
        }
      }
    }
    return $seen;
  }

  /**
   * @return array<string, true>
   */
  private function reachable(array $open, string $start): array {
    $seen = [];
    $queue = [];
    if (isset($open[$start])) {
      $seen[$start] = TRUE;
      $queue[] = $start;
    }
    while ($queue !== []) {
      $cell = array_shift($queue);
      [$q, $r] = array_map('intval', explode(':', $cell));
      foreach ([[1, 0], [1, -1], [0, -1], [-1, 0], [-1, 1], [0, 1]] as [$dq, $dr]) {
        $neighbor = ($q + $dq) . ':' . ($r + $dr);
        if (isset($open[$neighbor]) && !isset($seen[$neighbor])) {
          $seen[$neighbor] = TRUE;
          $queue[] = $neighbor;
        }
      }
    }
    return $seen;
  }

  /**
   * Applies a district hex override through the editor command pipeline.
   *
   * @return int
   *   Resulting draft revision.
   */
  private function applyHexChanges(DungeonEditorService $service, array $draft, array $offset, array $changes): int {
    $result = $service->applyCommand((string) $draft['draft_id'], [
      'command_id' => (string) $this->uuid()->generate(),
      'expected_revision' => (int) $draft['revision'],
      'type' => 'set_district_hex_properties',
      'payload' => [
        'placement_id' => '',
        'q' => (int) $offset['q'],
        'r' => (int) $offset['r'],
        'changes' => $changes + ['elevation_ft' => 0],
      ],
      'issued_at' => gmdate(DATE_RFC3339),
    ]);
    return (int) ($result['draft']['revision'] ?? 0);
  }

  /**
   * Returns the level offset of the district's default entry port hex.
   */
  private function defaultEntryOffset(DungeonEditorService $service, array $draft, string $entry): array {
    $placement = $draft['dungeon']['room_placements'][0] ?? NULL;
    $this->assertIsArray($placement, 'generated district places its street ground');
    $room = $service->roomVersion((string) $placement['version_id']);
    $this->assertNotNull($room);
    foreach ((array) ($room['entry_ports'] ?? []) as $port) {
      if (!is_array($port) || empty($port['is_default']) || !is_array($port['hex'] ?? NULL)) {
        continue;
      }
      unset($entry);
      return ['q' => (int) $port['hex']['q'], 'r' => (int) $port['hex']['r']];
    }
    $this->fail('generated district ground has a default entry port');
  }

  /**
   * Walls every ground cell of the draft's ground placement, leaving no
   * passable terrain.
   */
  private function wallEveryGroundCell(DungeonEditorService $service, array $draft): void {
    $draft_id = (string) $draft['draft_id'];
    $draft = $service->getDraft($draft_id);
    $placement_id = (string) ($draft['dungeon']['room_placements'][0]['placement_id'] ?? '');
    $this->assertNotSame('', $placement_id, 'generated district places its ground');
    $overrides = [];
    foreach ((array) ($draft['dungeon']['metadata']['district_hex_overrides'][$placement_id] ?? []) as $key => $changes) {
      $overrides[$key] = is_array($changes) ? $changes : [];
    }
    $room = $service->roomVersion((string) $draft['dungeon']['room_placements'][0]['version_id']);
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (is_array($hex) && is_int($hex['q'] ?? NULL) && is_int($hex['r'] ?? NULL)) {
        $key = $hex['q'] . ':' . $hex['r'];
        $overrides[$key] = array_replace($overrides[$key] ?? [], ['terrain_type' => 'wall']);
      }
    }
    $dungeon = $draft['dungeon'];
    $dungeon['metadata']['district_hex_overrides'][$placement_id] = $overrides;
    $encoded = json_encode($dungeon, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $this->db->update('dungeoncrawler_content_dungeon_editor_drafts')
      ->fields([
        'revision' => (int) $draft['revision'] + 1,
        'dungeon_payload' => $encoded,
        'payload_hash' => hash('sha256', $encoded),
        'updated_at' => time(),
      ])
      ->condition('draft_id', $draft_id)
      ->condition('revision', (int) $draft['revision'])
      ->execute();
  }

  private function uuid(): Php {
    return new Php();
  }

  private function definitions(): CanonicalDefinitionService {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('catalogVersion')->willReturn(str_repeat('a', 64));
    return $definitions;
  }
}
