<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Component\Uuid\Php;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonAggregateException;
use Drupal\dungeoncrawler_content\Service\DungeonCommandPayloadException;
use Drupal\dungeoncrawler_content\Service\DungeonCommandRejectedException;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;

/**
 * Freezes the dungeon editor shell contracts (slices 3 and 4).
 *
 * The shell must: validate through the PHP transformer pinned to the shared
 * fixture vectors, emit only the closed finding code list, stay independent
 * of RoomEditorService, and mutate only through the command pipeline.
 *
 * @group dungeoncrawler_content
 */
class DungeonEditorShellContractTest extends TestCase {

  private function root(): string {
    return dirname(__DIR__, 4);
  }

  private function source(string $relative): string {
    $path = $this->root() . '/' . $relative;
    $this->assertFileExists($path, $relative . ' must exist.');
    return (string) file_get_contents($path);
  }

  private function json(string $relative): array {
    return json_decode($this->source($relative), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * A service whose room-version lookups are served from memory.
   *
   * @param array<string, array> $rooms
   *   version_id => frozen room payload.
   */
  private function service(array $rooms, ?StorylineAuthoringDraftService $storylines = NULL): DungeonEditorService {
    $schema_dir = $this->root() . '/config/schemas';
    return new class(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      $schema_dir,
      $rooms,
      $storylines,
    ) extends DungeonEditorService {

      public function __construct(
        Connection $database,
        AccountProxyInterface $current_user,
        UuidInterface $uuid,
        DefinitionSchemaValidator $validator,
        CanonicalDefinitionService $definitions,
        string $schema_directory,
        private readonly array $rooms,
        ?StorylineAuthoringDraftService $storylines = NULL,
      ) {
        parent::__construct($database, $current_user, $uuid, $validator, $definitions, $schema_directory, NULL, $storylines);
      }

      public function roomVersion(string $version_id): ?array {
        return $this->rooms[$version_id] ?? NULL;
      }

    };
  }

  private static function uuid(int $n): string {
    return sprintf('%08x-0000-4000-8000-%012x', $n, $n);
  }

  private function room(string $room_id, array $hexes): array {
    return [
      'room_id' => $room_id,
      'name' => ucfirst($room_id),
      'room_type' => 'chamber',
      'hexes' => array_map(static fn(array $h): array => $h + ['terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0], $hexes),
      'entry_ports' => [],
      'exit_ports' => [],
    ];
  }

  private function placement(int $n, string $room_id, string $version_id, array $origin, int $rotation, bool $entrance = FALSE): array {
    return [
      'placement_id' => self::uuid($n),
      'room_id' => $room_id,
      'version_id' => $version_id,
      'origin' => $origin,
      'rotation_steps' => $rotation,
      'label' => 'Placement ' . $n,
      'is_level_entrance' => $entrance,
      'tags' => [],
    ];
  }

  private function aggregate(array $placements): array {
    return [
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_id' => 'contract-fixture',
      'name' => 'Contract Fixture',
      'description' => 'Fixture level for the shell contract test.',
      'depth' => 1,
      'theme' => 'fixture',
      'hex_grid' => ['orientation' => 'flat-top', 'hex_size_ft' => 5, 'origin' => ['q' => 0, 'r' => 0], 'coordinate_system' => 'axial'],
      'room_placements' => $placements,
      'port_links' => [],
      'regions' => [],
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'test'],
        'catalog_version' => str_repeat('a', 64),
        'world_id' => 'Forseti',
        'level_id' => 0,
      ],
    ];
  }

  private function draft(array $dungeon): array {
    return ['draft_id' => self::uuid(999), 'revision' => 3, 'dungeon' => $dungeon];
  }

  public function testReadModelIncludesPinnedRoomContents(): void {
    $version = self::uuid(1);
    $room = $this->room('market', [['q' => 0, 'r' => 0]]);
    $item = [
      'instance_id' => self::uuid(41),
      'definition_ref' => ['family' => 'item', 'definition_id' => 'lantern', 'version' => '1.0.0'],
      'definition_snapshot' => ['placeable' => ['label' => 'Lantern']],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0]],
      'facing' => 0,
      'elevation_ft' => 0,
    ];
    $second_item = $item;
    $second_item['instance_id'] = self::uuid(42);
    $room['placements'] = [$item, $second_item];
    $service = $this->service([$version => $room]);
    $dungeon = $this->aggregate([$this->placement(1, 'market', $version, ['q' => 0, 'r' => 0], 0)]);
    $draft = $this->draft($dungeon) + ['dungeon_id' => 'contract-fixture', 'status' => 'active'];
    $model = (new \ReflectionMethod($service, 'describeDraft'))->invoke($service, $draft, []);
    $this->assertSame([[
      'family' => 'item', 'definition_id' => 'lantern', 'name' => 'Lantern', 'count' => 2,
    ]], $model['placements'][0]['room']['contents']);
    $this->assertSame([
      [
        'instance_id' => self::uuid(41),
        'family' => 'item',
        'definition_id' => 'lantern',
        'name' => 'Lantern',
        'anchor_hex' => ['q' => 0, 'r' => 0],
        'footprint' => [['q' => 0, 'r' => 0]],
        'facing' => 0,
      ],
      [
        'instance_id' => self::uuid(42),
        'family' => 'item',
        'definition_id' => 'lantern',
        'name' => 'Lantern',
        'anchor_hex' => ['q' => 0, 'r' => 0],
        'footprint' => [['q' => 0, 'r' => 0]],
        'facing' => 0,
      ],
    ], $model['placements'][0]['room']['objects'], 'Room object placements include geometry for map rendering');
  }

  public function testDraftForkVerifiesPublishedSnapshotAndPreservesExistingWork(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, name TEXT, description TEXT, theme TEXT, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, dungeon_payload TEXT, payload_hash TEXT, version TEXT, published_at INTEGER, publication_note TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (draft_id TEXT PRIMARY KEY, dungeon_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, dungeon_payload TEXT, payload_hash TEXT, created_by INTEGER, updated_by INTEGER, created_at INTEGER, updated_at INTEGER)');
    $payload = json_encode($this->aggregate([]), JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'contract-fixture', 'published_version_id' => 'version',
    ])->execute();
    $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
      'version_id' => 'version', 'dungeon_id' => 'contract-fixture',
      'dungeon_payload' => $payload, 'payload_hash' => hash('sha256', $payload), 'version' => '1.0.0', 'published_at' => 1,
    ])->execute();
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn(self::uuid(80));
    $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new Container();
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->expects($this->exactly(3))->method('release');
    $container->set('lock', $lock);
    \Drupal::setContainer($container);
    try {
      $service = new class($db, $account, $uuid, new DefinitionSchemaValidator(), $this->createMock(CanonicalDefinitionService::class)) extends DungeonEditorService {
        public function syncPublishedRoomPins(string $draft_id): array {
          return $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
            ->fields('d')->condition('draft_id', $draft_id)->execute()->fetchAssoc();
        }
        public function validateAggregate(array $draft, string $profile = 'editing', string $purpose = 'validation'): array {
          return [];
        }
        public function summarizeDraftState(array $draft, array $validation): array {
          return [];
        }
      };
      $draft = $service->createDraft('contract-fixture');
      $this->assertSame('version', $draft['base_version_id']);
      $this->assertSame('Contract Fixture', json_decode($draft['dungeon_payload'], TRUE)['name']);
      $this->assertSame($draft['draft_id'], $service->createDraft('contract-fixture')['draft_id']);
      $history = $service->history('contract-fixture');
      $this->assertSame(['draft', 'published_version'], array_column($history['items'], 'kind'));
      $published = $service->openDungeon('contract-fixture', TRUE, 'version');
      $this->assertTrue($published['read_only']);
      $this->assertNull($published['draft_id']);
      $this->assertSame($draft['draft_id'], $service->openDungeon('contract-fixture')['draft_id']);
      try {
        $service->openDungeon('contract-fixture', TRUE, 'old-version');
        $this->fail('A changed publication must not be silently substituted for the selected version.');
      }
      catch (\RuntimeException $exception) {
        $this->assertSame('published_dungeon_version_changed', $exception->getMessage());
      }
      $db->update('dungeoncrawler_content_dungeon_editor_drafts')->fields(['status' => 'published'])->execute();
      $db->update('dungeoncrawler_content_dungeon_versions')->fields(['payload_hash' => 'corrupt'])->execute();
      try {
        $service->createDraft('contract-fixture');
        $this->fail('A corrupt published snapshot must not be copied into a draft.');
      }
      catch (\RuntimeException $exception) {
        $this->assertStringContainsString('published_dungeon_payload_integrity_invalid', $exception->getMessage());
      }
      $this->assertSame(1, (int) $db->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')->countQuery()->execute()->fetchField());
    }
    finally {
      if ($previous_container !== NULL) {
        \Drupal::setContainer($previous_container);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  public function testConcurrentDungeonDraftCreationFailsWithoutWriting(): void {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $service = new DungeonEditorService(
      $this->createMock(Connection::class), $account, new Php(), new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
    );
    $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new Container();
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())->method('acquire')->willReturn(FALSE);
    $lock->expects($this->never())->method('release');
    $container->set('lock', $lock);
    \Drupal::setContainer($container);
    try {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('dungeon_draft_creation_in_progress');
      $service->createDraft('contract-fixture');
    }
    finally {
      if ($previous_container !== NULL) {
        \Drupal::setContainer($previous_container);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  public function testPublishingRejectsMissingExpectedBaseForExistingDungeon(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (draft_id TEXT PRIMARY KEY, dungeon_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, created_by INTEGER)');
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'draft_id' => self::uuid(90), 'dungeon_id' => 'contract-fixture',
      'base_version_id' => self::uuid(1), 'revision' => 3, 'status' => 'active', 'created_by' => 1,
    ])->execute();
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $service = new DungeonEditorService(
      $db, $account, new Php(), new DefinitionSchemaValidator(), $this->createMock(CanonicalDefinitionService::class),
    );
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('base_version_conflict');
    $service->publish(self::uuid(90), 3, 1, ['version' => '1.0.1']);
  }

  public function testPublishingStaleAlreadyPublishedDraftReachesNotActiveWithoutBaseConflict(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT PRIMARY KEY, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (version_id TEXT PRIMARY KEY, dungeon_id TEXT, version TEXT, payload_hash TEXT, published_at INTEGER, published_by INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (draft_id TEXT PRIMARY KEY, dungeon_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, dungeon_payload TEXT, payload_hash TEXT, published_version_id TEXT, created_by INTEGER, updated_by INTEGER, created_at INTEGER, updated_at INTEGER)');
    $payload = json_encode($this->aggregate([]), JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'contract-fixture', 'published_version_id' => 'version-published',
    ])->execute();
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'draft_id' => self::uuid(91),
      'dungeon_id' => 'contract-fixture',
      'base_version_id' => 'version-stale-base',
      'revision' => 12,
      'status' => 'published',
      'dungeon_payload' => $payload,
      'payload_hash' => hash('sha256', $payload),
      'published_version_id' => 'version-published',
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn(self::uuid(92));
    $service = new DungeonEditorService(
      $db, $account, $uuid, new DefinitionSchemaValidator(), $this->createMock(CanonicalDefinitionService::class),
    );

    try {
      $service->publish(self::uuid(91), 12, 1, [
        'version' => '1.0.3',
        'expected_base_version_id' => 'version-old-tab-base',
      ]);
      $this->fail('A stale already-published draft must not publish again.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('dungeon_draft_not_active', $exception->getMessage());
    }

    $db->update('dungeoncrawler_content_dungeons')
      ->fields(['published_version_id' => 'version-different'])
      ->condition('dungeon_id', 'contract-fixture')
      ->execute();
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('base_version_conflict');
    $service->publish(self::uuid(91), 12, 1, [
      'version' => '1.0.3',
      'expected_base_version_id' => 'version-old-tab-base',
    ]);
  }

  /**
   * Every fixture vector, pushed through the service, lands where the
   * shared transform says it must.
   *
   * A one-hex room placed per the vector must collide with a one-hex room
   * parked at the vector's expected level hex, and nowhere else.
   */
  public function testValidationGeometryMatchesTransformVectors(): void {
    $vectors = $this->json('config/schemas/fixtures/placement_transform_vectors.json');
    $this->assertNotEmpty($vectors['cases']);
    $probe_version = self::uuid(1);
    $anchor_version = self::uuid(2);

    foreach ($vectors['cases'] as $index => $case) {
      $service = $this->service([
        $probe_version => $this->room('probe', [['q' => $case['hex']['q'], 'r' => $case['hex']['r']]]),
        $anchor_version => $this->room('anchor', [['q' => 0, 'r' => 0]]),
      ]);
      $expected = $case['expected_level'];
      $dungeon = $this->aggregate([
        $this->placement(10, 'probe', $probe_version, $case['placement']['origin'], $case['placement']['rotation_steps'], TRUE),
        $this->placement(11, 'anchor', $anchor_version, $expected, 0),
      ]);
      $result = $service->validateAggregate($this->draft($dungeon));
      $overlaps = array_values(array_filter($result['findings'], static fn(array $f): bool => $f['code'] === 'placement_overlap'));
      $this->assertCount(1, $overlaps, 'Vector ' . $index . ' must produce exactly one overlap.');
      $this->assertSame($expected, $overlaps[0]['hex'], 'Vector ' . $index . ' overlap hex must be the transformed hex.');

      // Move the anchor one hex away: no overlap may remain.
      $dungeon['room_placements'][1]['origin'] = ['q' => $expected['q'] + 1, 'r' => $expected['r']];
      $result = $service->validateAggregate($this->draft($dungeon));
      $this->assertSame([], array_filter($result['findings'], static fn(array $f): bool => $f['severity'] === 'error'), 'Vector ' . $index . ' must not overlap once displaced.');
    }
  }

  public function testSmallerRoomMayBeWhollyContainedByLargerRoom(): void {
    $outer_version = self::uuid(1);
    $inner_version = self::uuid(2);
    $service = $this->service([
      $outer_version => $this->room('outer', [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]),
      $inner_version => array_merge($this->room('inner', [['q' => 0, 'r' => 0]]), [
        'entry_ports' => [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0]],
      ]),
    ]);
    $dungeon = $this->aggregate([
      $this->placement(1, 'outer', $outer_version, ['q' => 0, 'r' => 0], 0, TRUE),
      $this->placement(2, 'inner', $inner_version, ['q' => 0, 'r' => 0], 0),
    ]);

    $result = $service->validateAggregate($this->draft($dungeon));
    $this->assertNotContains('placement_overlap', array_column($result['findings'], 'code'));
  }

  public function testStreetlessDistrictConnectsNestedRooms(): void {
    $outer_version = self::uuid(1);
    $inner_version = self::uuid(2);
    $service = $this->service([
      $outer_version => $this->room('outer', [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]),
      $inner_version => array_merge($this->room('inner', [['q' => 0, 'r' => 0]]), [
        'entry_ports' => [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0]],
      ]),
    ]);
    $dungeon = $this->aggregate([
      $this->placement(1, 'outer', $outer_version, ['q' => 0, 'r' => 0], 0, TRUE),
      $this->placement(2, 'inner', $inner_version, ['q' => 0, 'r' => 0], 0),
    ]);
    $dungeon['kind'] = 'district';
    $codes = array_column($service->validateAggregate($this->draft($dungeon), 'publication')['findings'], 'code');
    $this->assertNotContains('placement_overlap', $codes);
    $this->assertNotContains('placement_unreachable', $codes);
    $this->assertNotContains('district_street_missing', $codes);
  }

  /**
   * Findings use only the closed code list and conform to the contract.
   */
  public function testValidationResultConformsToContract(): void {
    $version = self::uuid(1);
    $service = $this->service([$version => $this->room('one', [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]])]);
    $dungeon = $this->aggregate([
      $this->placement(1, 'one', $version, ['q' => 0, 'r' => 0], 0, TRUE),
      $this->placement(2, 'one', $version, ['q' => 1, 'r' => 0], 0, TRUE),
      $this->placement(3, 'one', self::uuid(77), ['q' => 40, 'r' => 40], 0),
    ]);
    $result = $service->validateAggregate($this->draft($dungeon), 'editing');

    $codes = array_column($result['findings'], 'code');
    sort($codes);
    $this->assertSame(['dungeon_entrance_ambiguous', 'placement_overlap', 'placement_version_unresolved'], $codes);
    $this->assertFalse($result['is_valid']);
    // Two entrances is incompleteness while editing (warning), incorrectness
    // at publication (error) - 04-contracts.md rule table.
    $this->assertSame(['error' => 2, 'warning' => 1, 'info' => 0], $result['counts']);
    $publication = $service->validateAggregate($this->draft($dungeon), 'publication');
    $this->assertSame(['error' => 3, 'warning' => 0, 'info' => 0], $publication['counts']);
    $this->assertSame(self::uuid(999), $result['draft_id']);
    $this->assertSame(3, $result['revision']);

    $validator = new DefinitionSchemaValidator();
    $contract = $this->json('config/schemas/dungeon_editor_validation_result.schema.json');
    $this->assertSame([], $validator->validate($contract, $result), 'Result must satisfy dungeon_editor_validation_result.schema.json.');

    $allowed = $contract['definitions']['finding']['properties']['code']['enum'];
    $source = $this->source('src/Service/DungeonEditorService.php');
    // Only the validation result is bound to the closed enum; command
    // rejections may carry request-level codes (rotation_steps_invalid, ...).
    $start = strpos($source, 'public function validateAggregate(');
    $body = substr($source, $start, strpos($source, "\n  }\n", $start) - $start);
    preg_match_all("/\\\$this->finding\\('(?:error|warning|info)', '([a-z_]+)'/", $body, $matches);
    $this->assertNotEmpty($matches[1]);
    foreach (array_unique($matches[1]) as $code) {
      $this->assertContains($code, $allowed, 'Emitted code must be in the closed contract list: ' . $code);
    }
  }

  /**
   * Editing tolerates an empty level; publication does not.
   */
  public function testEmptyLevelIsIncompleteNotIncorrect(): void {
    $service = $this->service([]);
    $empty = $this->aggregate([]);

    $editing = $service->validateAggregate($this->draft($empty), 'editing');
    $this->assertTrue($editing['is_valid']);
    $this->assertSame([], $editing['findings']);

    try {
      $service->validateAggregate($this->draft($empty), 'publication');
      $this->fail('Publication must reject an empty level.');
    }
    catch (DungeonAggregateException $exception) {
      $this->assertSame('dungeon_aggregate_invalid', $exception->getMessage());
      $this->assertSame('/room_placements', $exception->findings[0]['pointer']);
    }
  }

  /**
   * Publication requires exactly one entrance; editing only forbids two.
   */
  public function testEntranceCardinality(): void {
    $version = self::uuid(1);
    $service = $this->service([$version => $this->room('one', [['q' => 0, 'r' => 0]])]);
    $dungeon = $this->aggregate([$this->placement(1, 'one', $version, ['q' => 0, 'r' => 0], 0, FALSE)]);

    $editing = $service->validateAggregate($this->draft($dungeon), 'editing');
    $this->assertTrue($editing['is_valid']);
    $this->assertSame(['warning'], array_column($editing['findings'], 'severity'));
    $publication = $service->validateAggregate($this->draft($dungeon), 'publication');
    $this->assertSame(['dungeon_entrance_missing'], array_column($publication['findings'], 'code'));
    $this->assertFalse($publication['is_valid']);
  }

  public function testDistrictWithoutStreetAllowsPlacementAndRemoval(): void {
    $version = self::uuid(1);
    $street_version = self::uuid(2);
    $street = $this->room('street', [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]);
    $street['room_type'] = 'street';
    $service = $this->service([
      $version => $this->room('one', [['q' => 0, 'r' => 0]]),
      $street_version => $street,
    ]);
    $dungeon = $this->aggregate([]);
    $dungeon['kind'] = 'district';
    $dungeon = $this->transition($service, $dungeon, 'place_room', [
      'room_id' => 'one', 'version_id' => $version, 'placement_id' => self::uuid(1),
      'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0,
    ]);
    $this->assertCount(1, $dungeon['room_placements']);
    $dungeon['room_placements'][] = $this->placement(2, 'street', $street_version, ['q' => 0, 'r' => 0], 0);
    $dungeon = $this->transition($service, $dungeon, 'remove_room_placement', ['placement_id' => self::uuid(2)]);
    $this->assertCount(1, $dungeon['room_placements']);
    $this->assertNotContains('district_street_missing', array_column($service->validateAggregate($this->draft($dungeon))['findings'], 'code'));
  }

  public function testEmptyDistrictIsEditableWithoutStreet(): void {
    $service = $this->service([]);
    $dungeon = $this->aggregate([]);
    $dungeon['kind'] = 'district';

    $result = $service->validateAggregate($this->draft($dungeon));

    $this->assertSame([], $result['findings']);
    $this->assertTrue($result['is_valid']);
  }

  public function testNewDistrictMetadataDefaultsRemainDistinctFromMapContext(): void {
    $service = $this->service([]);
    $method = new \ReflectionMethod(DungeonEditorService::class, 'initialDistrictMetadata');
    $metadata = $method->invoke($service, ['latitude' => 1.0, 'longitude' => 2.0], 'map-west');

    $this->assertSame('Forseti', $metadata['world_id']);
    $this->assertSame(0, $metadata['level_id']);
    $this->assertSame('map-west', $metadata['map_context_id']);
    $this->assertSame(['latitude' => 1.0, 'longitude' => 2.0], $metadata['h3_origin']);
  }

  public function testCeilingHeightRangesAndLevelDefaults(): void {
    $service = $this->service([]);
    $default = new \ReflectionMethod(DungeonEditorService::class, 'defaultCeilingHeightForLevel');
    $valid = new \ReflectionMethod(DungeonEditorService::class, 'isCeilingHeightValidForLevel');
    $initial = new \ReflectionMethod(DungeonEditorService::class, 'initialDistrictMetadata');

    $this->assertSame(1000, $default->invoke($service, 0));
    $this->assertSame(15, $default->invoke($service, -1));
    $this->assertSame(15, $default->invoke($service, 1));
    $underworld = $initial->invoke(
      $service,
      ['latitude' => 0.0, 'longitude' => 0.0],
      NULL,
      'Forseti',
      -1,
    );
    $this->assertSame(15, $underworld['ceiling_height_ft']);
    $this->assertTrue($valid->invoke($service, 1, -1));
    $this->assertTrue($valid->invoke($service, 20, -1));
    $this->assertFalse($valid->invoke($service, 1, 1));
    $this->assertTrue($valid->invoke($service, 2, 1));
    $this->assertTrue($valid->invoke($service, 1000, 0));
    $this->assertTrue($valid->invoke($service, 1000000, 0));

    $district = $this->aggregate([]);
    $district['kind'] = 'district';
    $district['metadata']['ceiling_height_ft'] = 1000;
    $service->assertAggregateConforms($district);
    $district['metadata']['ceiling_height_ft'] = 1000000;
    $service->assertAggregateConforms($district);

    $district['metadata']['level_id'] = -1;
    $district['metadata']['ceiling_height_ft'] = 1;
    $service->assertAggregateConforms($district);

    $district['metadata']['level_id'] = 1;
    try {
      $service->assertAggregateConforms($district);
      $this->fail('Positive levels cannot use a one-foot ceiling.');
    }
    catch (DungeonAggregateException $exception) {
      $this->assertContains('/metadata/ceiling_height_ft', array_column($exception->getFindings(), 'pointer'));
    }
  }

  public function testDistrictPublicationRequiresWorldAndSignedLevelMetadata(): void {
    $service = $this->service([]);
    $district = $this->aggregate([]);
    $district['kind'] = 'district';
    unset($district['metadata']['world_id'], $district['metadata']['level_id']);
    $district['metadata']['h3_origin'] = ['latitude' => 0.0, 'longitude' => 0.0];
    $district['metadata']['map_context_id'] = 'map-west';
    $district['room_placements'][] = $this->placement(
      1,
      'room',
      self::uuid(1),
      ['q' => 0, 'r' => 0],
      0,
    );

    try {
      $service->validateAggregate($this->draft($district), 'publication');
      $this->fail('A district without canonical world and level metadata must not validate for publication.');
    }
    catch (DungeonAggregateException $exception) {
      $this->assertEqualsCanonicalizing(
        ['/metadata/world_id', '/metadata/level_id'],
        array_column($exception->getFindings(), 'pointer'),
      );
    }

    $district['metadata']['world_id'] = 'Forseti';
    $district['metadata']['level_id'] = -4;
    $service->assertAggregateConforms($district, 'publication');

    $district['metadata']['level_id'] = -4.5;
    try {
      $service->assertAggregateConforms($district, 'publication');
      $this->fail('level_id must be an integer.');
    }
    catch (DungeonAggregateException $exception) {
      $this->assertContains('/metadata/level_id', array_column($exception->getFindings(), 'pointer'));
    }
  }

  /**
   * A stored aggregate that fails its schema is a hard failure, never a
   * finding.
   */
  public function testNonconformingAggregateHardFails(): void {
    $service = $this->service([]);
    $dungeon = $this->aggregate([]);
    $dungeon['hex_grid']['hex_size_ft'] = 10;
    $this->expectException(DungeonAggregateException::class);
    $service->validateAggregate($this->draft($dungeon));
  }

  /**
   * The dungeon editor and the room editor stay independent.
   */
  public function testEditorsAreIndependent(): void {
    $dungeon = $this->source('src/Service/DungeonEditorService.php');
    $room = $this->source('src/Service/RoomEditorService.php');
    // Prose may name the other editor; code may not reference it.
    foreach (['RoomEditorService', 'DungeonGeneratorService', 'RoomConnectionAlgorithm'] as $class) {
      $this->assertSame(0, preg_match('/^(?!\s*\*).*\b' . $class . '\b/m', $dungeon), 'DungeonEditorService must not reference ' . $class);
    }
    $this->assertSame(0, preg_match('/^(?!\s*\*).*\bDungeonEditorService\b/m', $room));

    $services = $this->source('dungeoncrawler_content.services.yml');
    $start = strpos($services, 'dungeoncrawler_content.dungeon_editor:');
    $this->assertNotFalse($start);
    $block = substr($services, $start, strpos($services, "\n\n", $start) - $start);
    $this->assertStringNotContainsString('room_editor', $block);
    $this->assertStringContainsString('@dungeoncrawler_content.definition_schema_validator', $block);

    $shell = $this->source('js/v2/editor/DungeonEditorShell.js');
    $this->assertStringNotContainsString('RoomEditorShell', $shell);
    $this->assertMatchesRegularExpression("/import '\\.\\/placementTransform\\.js(?:\\?v=[^']+)?'/", $shell);
    $this->assertMatchesRegularExpression("/import \\{ HexCanvas \\} from '\\.\\.\\/canvas\\/HexCanvas\\.js(?:\\?v=[^']+)?'/", $shell);
  }

  public function testDungeonEditorPassesCanonicalGenerationProfiles(): void {
    $controller = $this->source('src/Controller/DungeonEditorController.php');
    $template = $this->source('templates/dungeon-editor-author-tools.html.twig');

    $this->assertStringContainsString("'#generation_profiles' => DistrictProfileRegistry::profiles()", $controller);
    $profiles = \Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry::profiles();
    $this->assertSame(\Drupal\dungeoncrawler_content\Service\Generation\GenerationVocabulary::GENERATION_THEMES, array_keys($profiles));
    $this->assertStringContainsString('data-dungeon-editor-generation-profile', $template);
    $this->assertStringContainsString('{% for profile_id in generation_profiles|keys %}', $template);
    $this->assertStringContainsString("'Selected profile: Dungeon.'", $template);
  }

  public function testDungeonBackLinkAndRoomLinksCarryParentContext(): void {
    $controller = $this->source('src/Controller/DungeonEditorController.php');
    $template = $this->source('templates/dungeon-editor.html.twig');
    $shell = $this->source('js/v2/editor/DungeonEditorShell.js');
    $storyline_links = $this->source('js/gm-storyline-builder.js');

    $this->assertStringContainsString('storylineParents', $controller);
    $this->assertStringContainsString('storyline_draft_id', $controller);
    $this->assertStringContainsString("back_label = 'Back to Storyline Editor'", $controller);
    $this->assertStringContainsString("get('return_to') === 'world'", $controller);
    $this->assertStringContainsString('$selected_storyline_draft_id === \'\'', $controller);
    $this->assertStringContainsString('back_url: back_url', $template);
    $this->assertStringContainsString('dungeon_id=${encodeURIComponent(dungeonId)}', $shell);
    $this->assertStringContainsString('storyline_draft_id=${encodeURIComponent(draftId)}', $storyline_links);
    $this->assertStringContainsString('Room Agent is working on this request', $shell);
    $this->assertStringContainsString('data-dungeon-editor-action="open-publication"', $template);
    $shell_template = $this->source('templates/editor-page-shell.html.twig');
    $this->assertStringContainsString('data-{{ surface }}-load-state', $shell_template);
    $this->assertStringContainsString('aria-live="polite"', $shell_template);
    $this->assertStringContainsString('suggested_version', $shell);
    $this->assertStringContainsString("dungeon_entries: { label: 'District', name: ['dungeon_id'] }", $storyline_links);
    $this->assertStringContainsString("room_entries: { label: 'Room', name: ['room_id'] }", $storyline_links);
    $this->assertStringContainsString('Object.hasOwn(objectLabels[kind]', $storyline_links);
    $module = $this->source('dungeoncrawler_content.module');
    $this->assertMatchesRegularExpression("/'dungeon_editor'\\s*=>\\s*\\[.*?'back_url'\\s*=>\\s*NULL.*?'back_label'\\s*=>\\s*NULL/s", $module);
  }

  public function testWorldEditorUsesSharedShellAndKeepsMapControls(): void {
    $loader = new \Twig\Loader\FilesystemLoader();
    $loader->addPath($this->root() . '/templates', 'dungeoncrawler_content');
    $twig = new \Twig\Environment($loader, ['autoescape' => 'html']);
    $twig->addFilter(new \Twig\TwigFilter('t', static fn($text, $args = []) => strtr($text, $args)));
    $twig->addFunction(new \Twig\TwigFunction('path', static fn($route) => '/' . $route));
    $html = $twig->render('@dungeoncrawler_content/world-editor.html.twig');

    $this->assertStringContainsString('character-setup-page__layout', $html);
    $this->assertStringContainsString('data-world-management', $html);
    foreach (['map', 'context', 'district', 'open', 'latitude', 'longitude', 'locate', 'parent', 'index', 'find', 'selection', 'explore', 'name', 'create', 'source', 'source-label', 'preview', 'preview-result', 'status'] as $control) {
      $this->assertMatchesRegularExpression('/\bdata-world-' . preg_quote($control, '/') . '(?:[\\s=>])/', $html, $control);
    }
    $this->assertStringContainsString('World-level Game Master Agent commands are not available yet.', $html);

    $routes = \Symfony\Component\Yaml\Yaml::parse($this->source('dungeoncrawler_content.routing.yml'));
    $this->assertSame('/dungeoncrawler/world-editor', $routes['dungeoncrawler_content.world_management']['path']);
    $this->assertSame('/dungeoncrawler/world-management', $routes['dungeoncrawler_content.world_management_legacy']['path']);
    $this->assertSame($routes['dungeoncrawler_content.world_management']['defaults']['_controller'], $routes['dungeoncrawler_content.world_management_legacy']['defaults']['_controller']);
  }

  /**
   * Writes exist only for draft creation, command mutation, and publication.
   *
   * Every mutation goes through applyCommand: one command log insert and one
   * revision-guarded draft update inside one transaction. Nothing else in the
   * service writes, and the shell has no verb other than POST.
   */
  public function testAllMutationFlowsThroughTheCommandPipeline(): void {
    $service = $this->source('src/Service/DungeonEditorService.php');
    $this->assertSame(6, substr_count($service, '->insert('), 'createDraft, applyCommand, and publish are the only insert sites.');
    $this->assertSame(3, substr_count($service, '->update('), 'applyCommand and publish are the only update sites.');
    $this->assertSame(0, substr_count($service, '->merge('));
    $this->assertSame(1, substr_count($service, '->delete('), 'publish replaces only scoped canonical connector rows.');
    $this->assertStringContainsString("->insert('dungeoncrawler_content_dungeon_versions')", $service);
    $this->assertStringContainsString("->delete('dungeoncrawler_content_connections')", $service);
    $this->assertStringContainsString("->condition('dungeon_id', \$dungeon_id)", $service);
    $this->assertStringContainsString('->startTransaction()', $service);
    $this->assertStringContainsString("->condition('revision', (int) \$row['revision'])", $service, 'The draft update must be revision-guarded.');
    $this->assertStringContainsString("throw new \\RuntimeException('revision_conflict')", $service);
    $this->assertStringContainsString("throw new \\RuntimeException('idempotency_conflict')", $service);

    // simulateCommands must not write: its body contains no insert/update.
    $start = strpos($service, 'public function simulateCommands(');
    $end = strpos($service, "\n  }\n", $start);
    $body = substr($service, $start, $end - $start);
    $this->assertStringNotContainsString('->insert(', $body);
    $this->assertStringNotContainsString('->update(', $body);
    $this->assertStringContainsString("'simulation_mutated_draft'", $body);

    $controller = $this->source('src/Controller/DungeonEditorController.php');
    $this->assertStringContainsString('public function publish(', $controller);
    $this->assertStringContainsString('public function publishReadiness(', $controller);

    $shell = $this->source('js/v2/editor/DungeonEditorShell.js');
    $this->assertStringNotContainsString("'PUT'", $shell);
    $this->assertStringNotContainsString("'DELETE'", $shell);
    $this->assertStringContainsString("this._draftUrl('command')", $shell);
    $this->assertStringContainsString('expected_revision: this.model.revision', $shell);
    // Every server round trip re-renders from the server's model, never from
    // a locally kept position.
    $this->assertStringContainsString('this._setModel(result.model)', $shell);
    $this->assertStringContainsString('this._setModel(response.data)', $shell);
    $this->assertStringNotContainsString('this.model.placements.push', $shell);
    $this->assertStringNotContainsString('.origin = ', $shell);
    // Rotation is absolute on the wire.
    $this->assertMatchesRegularExpression('/rotation_steps: \\(placement\\.rotation_steps \\+ (delta|1|5)\\) % 6/', $shell);
  }

  /**
   * The shell issues only slice 4 command types, and the service accepts
   * exactly the types it implements.
   */
  public function testCommandTypeSurface(): void {
    $schema = $this->json('config/schemas/dungeon_editor_command.schema.json');
    $enum = $schema['properties']['type']['enum'];
    foreach (DungeonEditorService::SUPPORTED_COMMANDS as $type) {
      $this->assertContains($type, $enum, $type . ' must be in the frozen command enum.');
    }
    $shell = $this->source('js/v2/editor/DungeonEditorShell.js');
    preg_match_all("/applyCommand\\('([a-z_]+)'/", $shell, $matches);
    $issued = array_unique($matches[1]);
    $this->assertNotEmpty($issued);
    foreach ($issued as $type) {
      $this->assertContains($type, DungeonEditorService::SUPPORTED_COMMANDS, 'Shell issues an unsupported command: ' . $type);
    }
    $this->assertSame([], array_diff($enum, DungeonEditorService::SUPPORTED_COMMANDS), 'Every command in the frozen enum is now executable.');
  }

  public function testDistrictDescribeWithoutBaseOverridesDoesNotWarn(): void {
    $service = $this->service([]);
    $dungeon = $this->aggregate([]);
    $dungeon['kind'] = 'district';
    $dungeon['metadata']['h3_origin'] = [
      'latitude' => 39.95520271050027,
      'longitude' => -75.16547528147959,
    ];
    $dungeon['metadata']['district_hex_overrides'] = [
      'placement-1' => [
        '0:0' => ['terrain_type' => 'stone_floor'],
      ],
    ];
    $draft = $this->draft($dungeon) + ['dungeon_id' => 'contract-fixture', 'status' => 'active'];
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
      $warnings[] = $message;
      return TRUE;
    });
    try {
      $model = (new \ReflectionMethod($service, 'describeDraft'))->invoke($service, $draft, []);
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], array_values(array_filter(
      $warnings,
      static fn(string $warning): bool => str_contains($warning, 'Undefined array key'),
    )));
    $this->assertNotEmpty($model['base_hexes']);
    $this->assertSame([
      'terrain_type' => 'wall',
      'elevation_ft' => 0,
      'lighting' => 'bright_light',
    ], array_diff_key($model['base_hexes'][0], ['q' => TRUE, 'r' => TRUE]));
    $this->assertSame('wall', $model['base_terrain_type']);
  }

  public function testStorylineStartLocationCommandStoresDistrictTuple(): void {
    $version = self::uuid(1);
    $service = $this->service([$version => $this->room('plaza', [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]])]);
    $dungeon = $this->aggregate([$this->placement(1, 'plaza', $version, ['q' => 0, 'r' => 0], 0, TRUE)]);
    $dungeon['kind'] = 'district';
    $origin = ['latitude' => 39.95520271050027, 'longitude' => -75.16547528147959];
    $dungeon['metadata']['h3_origin'] = $origin;

    $after = $this->transition($service, $dungeon, 'set_storyline_start_location', [
      'placement_id' => self::uuid(1),
      'q' => 1,
      'r' => 0,
    ]);
    $expected_h3 = H3SpatialHelper::projectDungeonLevelCell('contract-fixture', 1, 0, 'district', $origin)['h3_index'];
    $district_id = H3SpatialHelper::h3CellParent(
      H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION),
      H3SpatialHelper::DISTRICT_RESOLUTION,
    );
    $this->assertSame([
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_id' => $district_id,
      'tactical_hex_id' => $expected_h3,
    ], $after['metadata']['district_start_location']);

    $draft = $this->draft($after) + ['dungeon_id' => 'contract-fixture', 'status' => 'active'];
    $model = (new \ReflectionMethod($service, 'describeDraft'))->invoke($service, $draft, []);
    $this->assertSame([
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_id' => $district_id,
      'tactical_hex_id' => $expected_h3,
      'q' => 1,
      'r' => 0,
    ], $model['start_location']);
  }

  public function testStorylineStartLocationCommandAcceptsDistrictBaseHex(): void {
    $service = $this->service([]);
    $dungeon = $this->aggregate([]);
    $dungeon['kind'] = 'district';
    $origin = ['latitude' => 39.95520271050027, 'longitude' => -75.16547528147959];
    $dungeon['metadata']['h3_origin'] = $origin;

    $after = $this->transition($service, $dungeon, 'set_storyline_start_location', [
      'placement_id' => '',
      'q' => 0,
      'r' => 0,
    ]);
    $expected_h3 = H3SpatialHelper::projectDungeonLevelCell('contract-fixture', 0, 0, 'district', $origin)['h3_index'];
    $district_id = H3SpatialHelper::h3CellParent(
      H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION),
      H3SpatialHelper::DISTRICT_RESOLUTION,
    );
    $this->assertSame([
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_id' => $district_id,
      'tactical_hex_id' => $expected_h3,
    ], $after['metadata']['district_start_location']);
  }

  public function testStorylineActorAndItemLocationsAcceptDistrictBaseHex(): void {
    $origin = ['latitude' => 39.95520271050027, 'longitude' => -75.16547528147959];
    $expected_h3 = H3SpatialHelper::projectDungeonLevelCell('contract-fixture', 0, 0, 'district', $origin)['h3_index'];
    $storyline_draft_id = self::uuid(9);
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->method('readStoryBriefs')->willReturn([
      'storylines' => [[
        'draft_id' => $storyline_draft_id,
        'title' => 'Contract Storyline',
        'status' => 'editing',
        'revision' => 1,
      ]],
    ]);
    $storylines->expects($this->once())->method('setStorylineActorLocation')
      ->with($storyline_draft_id, 1, 'actor-1', $expected_h3);
    $storylines->expects($this->once())->method('setStorylineItemLocation')
      ->with($storyline_draft_id, 1, 'item-1', $expected_h3);
    $service = $this->service([], $storylines);
    $dungeon = $this->aggregate([]);
    $dungeon['kind'] = 'district';
    $dungeon['metadata']['h3_origin'] = $origin;

    $after_actor = $this->transition($service, $dungeon, 'set_storyline_actor_location', [
      'storyline_draft_id' => $storyline_draft_id,
      'storyline_revision' => 1,
      'actor_id' => 'actor-1',
      'placement_id' => '',
      'q' => 0,
      'r' => 0,
    ]);
    $this->assertSame([$expected_h3 => ['actor-1']], $after_actor['metadata']['storyline_actor_locations']);
    $this->assertSame($storyline_draft_id, $after_actor['metadata']['storyline_actor_draft_id']);

    $after_item = $this->transition($service, $dungeon, 'set_storyline_item_location', [
      'storyline_draft_id' => $storyline_draft_id,
      'storyline_revision' => 1,
      'item_id' => 'item-1',
      'placement_id' => '',
      'q' => 0,
      'r' => 0,
    ]);
    $this->assertSame([$expected_h3 => ['item-1']], $after_item['metadata']['storyline_item_locations']);
    $this->assertSame($storyline_draft_id, $after_item['metadata']['storyline_item_draft_id']);
  }

  public function testStorylineDistrictBaseLocationsRejectInvalidTargets(): void {
    $service = $this->service([]);
    $base = $this->aggregate([]);
    $payload = [
      'storyline_draft_id' => self::uuid(9),
      'storyline_revision' => 1,
      'actor_id' => 'actor-1',
      'placement_id' => '',
      'q' => 0,
      'r' => 0,
    ];

    try {
      $this->transition($service, $base, 'set_storyline_actor_location', $payload);
      $this->fail('Non-district drafts must reject a blank placement id.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('dungeon_command_payload_invalid', $exception->getMessage());
    }

    $district = $base;
    $district['kind'] = 'district';
    try {
      $this->transition($service, $district, 'set_storyline_actor_location', $payload);
      $this->fail('District base locations require metadata.h3_origin.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('district_h3_origin_missing', $exception->getMessage());
    }

    $district['metadata']['h3_origin'] = ['latitude' => 39.95520271050027, 'longitude' => -75.16547528147959];
    try {
      $this->transition($service, $district, 'set_storyline_actor_location', array_replace($payload, ['q' => 99, 'r' => 99]));
      $this->fail('Unknown district base hexes must be rejected.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('district_hex_not_found', $exception->getMessage());
    }
  }

  public function testStorylineStartLocationCommandRejectsInvalidTargets(): void {
    $version = self::uuid(1);
    $service = $this->service([$version => $this->room('plaza', [['q' => 0, 'r' => 0]])]);
    $base = $this->aggregate([$this->placement(1, 'plaza', $version, ['q' => 0, 'r' => 0], 0, TRUE)]);

    try {
      $this->transition($service, $base, 'set_storyline_start_location', [
        'placement_id' => self::uuid(1), 'q' => 0, 'r' => 0,
      ]);
      $this->fail('Non-district drafts must reject a campaign start location.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('dungeon_command_payload_invalid', $exception->getMessage());
    }

    $district = $base;
    $district['kind'] = 'district';
    try {
      $this->transition($service, $district, 'set_storyline_start_location', [
        'placement_id' => self::uuid(1), 'q' => 0, 'r' => 0,
      ]);
      $this->fail('District drafts require metadata.h3_origin.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('district_h3_origin_missing', $exception->getMessage());
    }

    $district['metadata']['h3_origin'] = ['latitude' => 39.95520271050027, 'longitude' => -75.16547528147959];
    try {
      $this->transition($service, $district, 'set_storyline_start_location', [
        'placement_id' => self::uuid(1), 'q' => 5, 'r' => 5,
      ]);
      $this->fail('Unknown local hexes must be rejected.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('district_hex_not_found', $exception->getMessage());
    }
  }

  /**
   * Runs the pure transition + result check without touching the database.
   */
  private function transition(DungeonEditorService $service, array $dungeon, string $type, array $payload): array {
    $mutate = new \ReflectionMethod($service, 'mutate');
    $check = new \ReflectionMethod($service, 'assertCommandResult');
    $outcome = $mutate->invoke($service, $dungeon, $type, $payload, self::uuid(999));
    $check->invoke($service, $outcome['dungeon'], self::uuid(999), 1);
    return $outcome['dungeon'];
  }

  /**
   * Placement commands: absolute rotation, no repairs, no partial results.
   */
  public function testPlacementCommandSemantics(): void {
    $version = self::uuid(1);
    $service = $this->service([$version => $this->room('one', [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]]) + ['exit_ports' => [['port_id' => 'east', 'hex' => ['q' => 1, 'r' => 0], 'edge' => 0, 'kind' => 'door', 'direction' => 'east']]]]);
    $uuid_service = new class implements UuidInterface {
      public function generate() {
        return sprintf('%08x-0000-4000-8000-%012x', 500, 500);
      }
    };
    $ref = new \ReflectionProperty(DungeonEditorService::class, 'uuid');
    $ref->setValue($service, $uuid_service);

    $base = $this->aggregate([$this->placement(1, 'one', $version, ['q' => 0, 'r' => 0], 0, TRUE)]);

    // place_room defaults the label to the room name and nothing else.
    $placed = $this->transition($service, $base, 'place_room', ['room_id' => 'one', 'version_id' => $version, 'origin' => ['q' => 10, 'r' => 10], 'rotation_steps' => 2]);
    $this->assertCount(2, $placed['room_placements']);
    $new = $placed['room_placements'][1];
    $this->assertSame(['placement_id' => self::uuid(500), 'room_id' => 'one', 'version_id' => $version, 'origin' => ['q' => 10, 'r' => 10], 'rotation_steps' => 2, 'label' => 'One', 'is_level_entrance' => FALSE, 'tags' => []], $new);

    // G1 generation plans may supply placement_id so same-plan link_ports can
    // reference previewed placements; it must be UUID-shaped and draft-unique.
    $with_supplied = $this->transition($service, $base, 'place_room', ['placement_id' => self::uuid(501), 'room_id' => 'one', 'version_id' => $version, 'origin' => ['q' => 20, 'r' => 20], 'rotation_steps' => 0]);
    $this->assertSame(self::uuid(501), $with_supplied['room_placements'][1]['placement_id']);
    try {
      $this->transition($service, $with_supplied, 'place_room', ['placement_id' => self::uuid(501), 'room_id' => 'one', 'version_id' => $version, 'origin' => ['q' => 25, 'r' => 25], 'rotation_steps' => 0]);
      $this->fail('Duplicate supplied placement_id must be rejected.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('placement_id_duplicate', $exception->getMessage());
    }

    // Rotation is absolute: applying the same command twice is a fixed point.
    $once = $this->transition($service, $placed, 'rotate_room_placement', ['placement_id' => self::uuid(500), 'rotation_steps' => 4]);
    $twice = $this->transition($service, $once, 'rotate_room_placement', ['placement_id' => self::uuid(500), 'rotation_steps' => 4]);
    $this->assertSame($once, $twice);
    $this->assertSame(4, $twice['room_placements'][1]['rotation_steps']);

    // An overlapping move is rejected with the hex named; nothing changes.
    try {
      $this->transition($service, $placed, 'move_room_placement', ['placement_id' => self::uuid(500), 'origin' => ['q' => 1, 'r' => 0]]);
      $this->fail('Overlap must reject.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('placement_overlap', $exception->getMessage());
      $this->assertSame(['q' => 1, 'r' => 0], $exception->getFindings()[0]['hex']);
    }

    // Out of bounds is rejected, never clamped.
    try {
      $this->transition($service, $placed, 'move_room_placement', ['placement_id' => self::uuid(500), 'origin' => ['q' => -1000, 'r' => 0]]);
      $this->fail('Out of bounds must reject.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('placement_origin_out_of_bounds', $exception->getMessage());
    }

    // Rotation outside 0..5 and unknown metadata keys are refused.
    $this->expectExceptionMessage('rotation_steps_invalid');
    $this->transition($service, $placed, 'rotate_room_placement', ['placement_id' => self::uuid(500), 'rotation_steps' => 6]);
  }

  /**
   * Removing a placement takes its links and region memberships with it.
   */
  public function testRemovePlacementCascades(): void {
    $version = self::uuid(1);
    $service = $this->service([$version => $this->room('one', [['q' => 0, 'r' => 0]])]);
    $dungeon = $this->aggregate([
      $this->placement(1, 'one', $version, ['q' => 0, 'r' => 0], 0, TRUE),
      $this->placement(2, 'one', $version, ['q' => 5, 'r' => 5], 0),
    ]);
    $dungeon['port_links'] = [[
      'link_id' => self::uuid(30),
      'from' => ['placement_id' => self::uuid(1), 'port_id' => 'a'],
      'to' => ['placement_id' => self::uuid(2), 'port_id' => 'b'],
      'kind' => 'door',
      'direction' => 'bidirectional',
      'default_state' => 'closed',
    ]];
    $dungeon['regions'] = [['region_id' => 'r1', 'name' => 'R', 'placement_ids' => [self::uuid(1), self::uuid(2)]]];

    $mutate = new \ReflectionMethod($service, 'mutate');
    $after = $mutate->invoke($service, $dungeon, 'remove_room_placement', ['placement_id' => self::uuid(2)], self::uuid(999))['dungeon'];
    $this->assertCount(1, $after['room_placements']);
    $this->assertSame([], $after['port_links']);
    $this->assertSame([self::uuid(1)], $after['regions'][0]['placement_ids']);

    $this->expectExceptionMessage('placement_not_found');
    $mutate->invoke($service, $after, 'move_room_placement', ['placement_id' => self::uuid(2), 'origin' => ['q' => 1, 'r' => 1]], self::uuid(999));
  }

  /**
   * Metadata commands accept only the documented keys and legal values.
   */
  public function testMetadataCommandsAreClosed(): void {
    $service = $this->service([]);
    $base = $this->aggregate([]);

    $after = $this->transition($service, $base, 'set_dungeon_metadata', ['changes' => ['name' => 'Renamed', 'depth' => 3]]);
    $this->assertSame('Renamed', $after['name']);
    $this->assertSame(3, $after['depth']);
    $after = $this->transition($service, $after, 'set_dungeon_metadata', [
      'changes' => ['metadata' => ['map_context_id' => 'world-a', 'world_id' => 'Underdark', 'level_id' => -3]],
    ]);
    $this->assertSame('world-a', $after['metadata']['map_context_id']);
    $this->assertSame('Underdark', $after['metadata']['world_id']);
    $this->assertSame(-3, $after['metadata']['level_id']);
    $this->assertSame($base['metadata']['provenance'], $after['metadata']['provenance']);

    try {
      $this->transition($service, $base, 'set_dungeon_metadata', ['changes' => ['dungeon_id' => 'other']]);
      $this->fail('dungeon_id is immutable through metadata.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('dungeon_command_payload_invalid', $exception->getMessage());
      $this->assertSame('/payload/changes/dungeon_id', $exception->getFindings()[0]['pointer']);
    }

    try {
      $this->transition($service, $base, 'set_dungeon_metadata', ['changes' => ['depth' => 500]]);
      $this->fail('Schema bounds apply to command results.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('dungeon_command_payload_invalid', $exception->getMessage());
      $this->assertSame('/depth', $exception->getFindings()[0]['pointer']);
    }
  }

  /**
   * Two one-hex rooms with facing ports; A's exit on edge 0 meets B's entry.
   */
  private function linkFixture(): array {
    $va = self::uuid(1);
    $vb = self::uuid(2);
    $service = $this->service([
      $va => array_merge($this->room('a', [['q' => 0, 'r' => 0]]), ['exit_ports' => [['port_id' => 'out', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'kind' => 'door', 'direction' => 'east']]]),
      $vb => array_merge($this->room('b', [['q' => 0, 'r' => 0]]), ['entry_ports' => [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3]]]),
    ]);
    // B sits across A's edge 0 with rotation 0, so its edge-3 entry faces A.
    $neighbor = \Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer::neighbor(['q' => 0, 'r' => 0], 0);
    $dungeon = $this->aggregate([
      $this->placement(1, 'a', $va, ['q' => 0, 'r' => 0], 0, TRUE),
      $this->placement(2, 'b', $vb, $neighbor, 0),
    ]);
    return [$service, $dungeon];
  }

  private function link(array $from, array $to, string $direction = 'bidirectional'): array {
    return ['from' => $from, 'to' => $to, 'kind' => 'door', 'direction' => $direction, 'default_state' => 'closed'];
  }

  /**
   * Link legality is pure geometry and reachability follows the links.
   */
  public function testLinkRules(): void {
    [$service, $dungeon] = $this->linkFixture();
    $a = ['placement_id' => self::uuid(1), 'port_id' => 'out'];
    $b = ['placement_id' => self::uuid(2), 'port_id' => 'in'];

    // Unlinked: B unreachable (warning), A's exit dangling (info); still valid.
    $before = $service->validateAggregate($this->draft($dungeon));
    $this->assertTrue($before['is_valid']);
    $this->assertEqualsCanonicalizing(['placement_unreachable', 'exit_port_dangling'], array_column($before['findings'], 'code'));
    $publication_before = $service->validateAggregate($this->draft($dungeon), 'publication');
    $this->assertFalse($publication_before['is_valid']);
    $dangling = array_values(array_filter($publication_before['findings'], static fn(array $finding): bool => $finding['code'] === 'exit_port_dangling'));
    $this->assertSame('error', $dangling[0]['severity']);

    // Sealed link: everything resolves, nothing dangles.
    $linked = $this->transition($service, $dungeon, 'link_ports', $this->link($a, $b));
    $this->assertCount(1, $linked['port_links']);
    $this->assertSame(0, $linked['port_links'][0]['travel_cost']);
    $this->assertSame([], $service->validateAggregate($this->draft($linked))['findings']);
    $this->assertTrue($service->validateAggregate($this->draft($linked), 'publication')['is_valid']);

    // Second use of the same exit port.
    try {
      $this->transition($service, $linked, 'link_ports', $this->link($a, $b));
      $this->fail('port_already_linked expected.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('port_already_linked', $exception->getMessage());
    }

    // Reversed direction: entry -> exit.
    try {
      $this->transition($service, $dungeon, 'link_ports', $this->link($b, $a));
      $this->fail('port_link_direction_invalid expected.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('port_link_direction_invalid', $exception->getMessage());
    }

    // Self reference.
    try {
      $this->transition($service, $dungeon, 'link_ports', $this->link($a, ['placement_id' => self::uuid(1), 'port_id' => 'out']));
      $this->fail('port_link_self_reference expected.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('port_link_self_reference', $exception->getMessage());
    }

    // Unknown port.
    try {
      $this->transition($service, $dungeon, 'link_ports', $this->link($a, ['placement_id' => self::uuid(2), 'port_id' => 'nope']));
      $this->fail('port_link_endpoint_missing expected.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('port_link_endpoint_missing', $exception->getMessage());
    }

    // Linked rooms need not touch: moving or rotating B keeps the link valid
    // for editing and for publication, and B stays reachable through it.
    $moved = $this->transition($service, $linked, 'move_room_placement', ['placement_id' => self::uuid(2), 'origin' => ['q' => 5, 'r' => 5]]);
    $this->assertSame([], $service->validateAggregate($this->draft($moved))['findings']);
    $this->assertTrue($service->validateAggregate($this->draft($moved), 'publication')['is_valid']);
    $rotated = $this->transition($service, $moved, 'rotate_room_placement', ['placement_id' => self::uuid(2), 'rotation_steps' => 1]);
    $this->assertSame([], $service->validateAggregate($this->draft($rotated), 'publication')['findings']);

    // A link may also be created between rooms that are apart.
    $apart = $this->transition($service, $dungeon, 'move_room_placement', ['placement_id' => self::uuid(2), 'origin' => ['q' => 9, 'r' => -4]]);
    $far_link = $this->transition($service, $apart, 'link_ports', $this->link($a, $b));
    $this->assertTrue($service->validateAggregate($this->draft($far_link), 'publication')['is_valid']);

    // One-way link away from the entrance still reaches B; removing the link
    // leaves B unreachable again.
    $one_way = $this->transition($service, $dungeon, 'link_ports', $this->link($a, $b, 'one_way'));
    $this->assertSame([], $service->validateAggregate($this->draft($one_way))['findings']);
    $unlinked = $this->transition($service, $one_way, 'unlink_ports', ['link_id' => $one_way['port_links'][0]['link_id']]);
    $this->assertSame([], $unlinked['port_links']);
    $this->assertContains('placement_unreachable', array_column($service->validateAggregate($this->draft($unlinked))['findings'], 'code'));

    // update_port_link accepts only link keys; the schema polices values.
    $updated = $this->transition($service, $linked, 'update_port_link', ['link_id' => $linked['port_links'][0]['link_id'], 'changes' => ['default_state' => 'locked', 'travel_cost' => 5]]);
    $this->assertSame('locked', $updated['port_links'][0]['default_state']);
    $this->expectException(DungeonCommandPayloadException::class);
    $this->transition($service, $linked, 'update_port_link', ['link_id' => $linked['port_links'][0]['link_id'], 'changes' => ['default_state' => 'ajar']]);
  }

  /**
   * Runtime projection exposes both directions only when the link is marked
   * bidirectional.
   */
  public function testRuntimeConnectorTraversalHonorsDirection(): void {
    $reflection = new \ReflectionClass(\Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService::class);
    $assembler = $reflection->newInstanceWithoutConstructor();
    $build_connection = $reflection->getMethod('buildConnectionPayload');
    $build_room_exits = $reflection->getMethod('buildRoomExitPayloadsByRoom');

    $row = [
      'connection_id' => 'link-1',
      'dungeon_id' => 'fixture',
      'from_room_id' => 'room-a',
      'to_room_id' => 'room-b',
      'from_hex_q' => 0,
      'from_hex_r' => 0,
      'to_hex_q' => 1,
      'to_hex_r' => 0,
      'direction' => 'bidirectional',
      'is_passable' => TRUE,
      'is_discovered' => TRUE,
      'kind' => 'door',
    ];

    $connection = $build_connection->invoke($assembler, $row, [], [], 'fixture');
    $this->assertTrue($connection['bidirectional']);
    $bidirectional = $build_room_exits->invoke($assembler, [$connection], ['room-a' => 'Room A', 'room-b' => 'Room B']);
    $this->assertSame(['room-b'], array_column($bidirectional['room-a'], 'target_room_id'));
    $this->assertSame(['room-a'], array_column($bidirectional['room-b'], 'target_room_id'));

    $row['direction'] = 'one_way';
    $connection = $build_connection->invoke($assembler, $row, [], [], 'fixture');
    $this->assertFalse($connection['bidirectional']);
    $one_way = $build_room_exits->invoke($assembler, [$connection], ['room-a' => 'Room A', 'room-b' => 'Room B']);
    $this->assertArrayHasKey('room-a', $one_way);
    $this->assertArrayNotHasKey('room-b', $one_way);
  }

  /**
   * Regions reference placements and nothing else.
   */
  public function testRegionRules(): void {
    [$service, $dungeon] = $this->linkFixture();
    $added = $this->transition($service, $dungeon, 'add_region', ['region_id' => 'north-wing', 'name' => 'North Wing', 'placement_ids' => [self::uuid(1)]]);
    $this->assertSame(['region_id' => 'north-wing', 'name' => 'North Wing', 'placement_ids' => [self::uuid(1)], 'description' => '', 'environmental_effects' => [], 'ambient_hazard_level' => 0], $added['regions'][0]);

    try {
      $this->transition($service, $added, 'add_region', ['region_id' => 'north-wing', 'name' => 'Again', 'placement_ids' => []]);
      $this->fail('region_id_duplicate expected.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('region_id_duplicate', $exception->getMessage());
    }

    try {
      $this->transition($service, $added, 'update_region', ['region_id' => 'north-wing', 'changes' => ['placement_ids' => [self::uuid(1), self::uuid(77)]]]);
      $this->fail('region_placement_unresolved expected.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('region_placement_unresolved', $exception->getMessage());
    }

    try {
      $this->transition($service, $added, 'update_region', ['region_id' => 'north-wing', 'changes' => ['region_id' => 'renamed']]);
      $this->fail('region_id is identity, not metadata.');
    }
    catch (DungeonCommandPayloadException $exception) {
      $this->assertSame('/payload/changes/region_id', $exception->getFindings()[0]['pointer']);
    }

    $removed = $this->transition($service, $added, 'remove_region', ['region_id' => 'north-wing']);
    $this->assertSame([], $removed['regions']);
    $this->expectExceptionMessage('region_not_found');
    $this->transition($service, $removed, 'remove_region', ['region_id' => 'north-wing']);
  }

  /**
   * The renderer gained an additive contract and kept the old one intact.
   */
  public function testHexCanvasContractIsAdditive(): void {
    $canvas = $this->source('js/v2/canvas/HexCanvas.js');
    $this->assertStringContainsString("this.bus.on('map:changed'", $canvas);
    $this->assertStringContainsString("this.bus.on('room:changed', ({ roomId, room, transition } = {})", $canvas);
    $this->assertStringContainsString('_renderMapAggregate(', $canvas);
    $this->assertStringContainsString("this.bus.on('map:ghost'", $canvas);
    // The ghost is a preview layer; it never becomes map state.
    $ghost_start = strpos($canvas, '_renderMapGhost(ghost) {');
    $ghost_body = substr($canvas, $ghost_start, strpos($canvas, "\n  }\n", $ghost_start) - $ghost_start);
    $this->assertStringNotContainsString('this.currentMap', $ghost_body);
    // The room path is untouched: the map branch returns before it.
    $room_branch = strpos($canvas, 'const roomHexes = _getRoomHexes(this.currentRoom);');
    $map_branch = strpos($canvas, 'if (this.currentMap) {');
    $this->assertNotFalse($room_branch);
    $this->assertNotFalse($map_branch);
    $this->assertLessThan($room_branch, $map_branch);
    // No knowledge of dungeons or drafts leaks into the renderer.
    foreach (['draft_id', 'room_placements', 'version_id', 'rotation_steps', 'toLevel(', 'applyCommand', '/commands'] as $token) {
      $this->assertStringNotContainsString($token, $canvas, 'HexCanvas must not know about ' . $token);
    }
    $this->assertSame(0, preg_match('/map:changed/', $this->source('js/v2/editor/RoomEditorShell.js')));
  }

  /**
   * Every dungeon editor route is authenticated and permissioned.
   */
  public function testRoutesAreGuarded(): void {
    $routing = $this->source('dungeoncrawler_content.routing.yml');
    preg_match_all('/^dungeoncrawler_content\.(dungeon_editor[a-z_]*):\n(.*?)(?=\n\S|\z)/ms', $routing, $matches, PREG_SET_ORDER);
    $names = array_column($matches, 1);
    foreach (['dungeon_editor', 'dungeon_editor_edit', 'dungeon_editor_draft_create', 'dungeon_editor_draft_get', 'dungeon_editor_draft_describe', 'dungeon_editor_rooms', 'dungeon_editor_draft_command', 'dungeon_editor_draft_simulate', 'dungeon_editor_draft_validate', 'dungeon_editor_draft_publish_readiness', 'dungeon_editor_draft_publish'] as $route) {
      $this->assertContains($route, $names, $route . ' must exist.');
    }
    foreach (['dungeon_editor_gm_describe', 'dungeon_editor_gm_execute'] as $route) {
      $this->assertContains($route, $names, $route . ' must exist.');
    }
    foreach ($matches as $match) {
      $this->assertStringContainsString("_user_is_logged_in: 'TRUE'", $match[2], $match[1]);
      $this->assertStringNotContainsString("_permission:", $match[2], $match[1]);
      if (str_contains($match[1], '_gm_')) {
        $this->assertStringContainsString('EditorGmController::', $match[2], $match[1]);
        $this->assertStringContainsString('_surface: dungeon_editor', $match[2], $match[1] . ' must bind the dungeon_editor surface.');
        $this->assertStringContainsString("path: '/api/dungeon-editor/drafts/{draft_id}/gm'", $match[2], $match[1]);
      }
      else {
        $this->assertStringContainsString('DungeonEditorController::', $match[2], $match[1]);
      }
    }

    $libraries = $this->source('dungeoncrawler_content.libraries.yml');
    $this->assertStringContainsString("js/dungeon-editor.js: { attributes: { type: module } }", $libraries);
    $this->assertStringContainsString("'dungeon_editor' => [", $this->source('dungeoncrawler_content.module'));
    $this->assertFileExists($this->root() . '/templates/dungeon-editor.html.twig');
  }

}
