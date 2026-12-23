<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\ObjectImageValidationService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * Room Editor findings carry a route; the status reads only saved state.
 *
 * @group dungeoncrawler_content
 */
class RoomEditorStatusTest extends TestCase {

  public function testStoredSnapshotWithRetiredStageLayoutIsReplaced(): void {
    $captured = [];
    $update = $this->createMock(Update::class);
    $update->method('fields')->willReturnCallback(static function (array $fields) use (&$captured, $update) {
      $captured = $fields;
      return $update;
    });
    $update->method('condition')->willReturnSelf();
    $update->method('execute')->willReturn(1);
    $database = $this->createMock(Connection::class);
    $database->method('update')->willReturn($update);
    $service = $this->service($database);
    $draft = $this->draft([], 'published');
    $hash = str_repeat('b', 64);
    $stale = [
      'rules_version' => 2,
      'revision' => 7,
      'profile' => 'publication',
      'payload_hash' => $hash,
      'validated_at' => '2026-01-01T00:00:00+00:00',
      'validation' => [
        'profile' => 'publication',
        'is_valid' => TRUE,
        'findings' => [],
        'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
      ],
      'status' => [
        'stages' => [
          ['label' => 'Identity'],
          ['label' => 'Layout'],
          ['label' => 'Ports'],
          ['label' => 'Contents'],
          ['label' => 'Validation'],
          ['label' => 'Published'],
        ],
      ],
    ];
    $row = [
      'draft_id' => $draft['draft_id'],
      'room_id' => 'status_room',
      'base_version_id' => NULL,
      'revision' => 7,
      'status' => 'published',
      'room_payload' => json_encode($draft['room'], JSON_THROW_ON_ERROR),
      'payload_hash' => $hash,
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1767225600,
      'updated_at' => 1767225600,
      'published_version_id' => '22222222-2222-4222-8222-222222222222',
      'last_validation_run' => json_encode($stale, JSON_THROW_ON_ERROR),
    ];

    $method = new \ReflectionMethod($service, 'validationRunFromRow');
    $method->setAccessible(TRUE);
    $run = $method->invoke($service, $row, 'publication');

    $labels = array_column($run['status']['stages'], 'label');
    $this->assertSame([
      'Identity',
      'Layout',
      'Ports',
      'Contents',
      'Published',
    ], $labels);
    $stored = json_decode($captured['last_validation_run'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(3, $stored['rules_version']);
    $this->assertSame(2, $stored['status_projection_version']);
    $this->assertCount(5, $stored['status']['stages']);
  }

  public function testStoredSnapshotMissingProjectionVersionIsReplaced(): void {
    $captured = [];
    $update = $this->createMock(Update::class);
    $update->method('fields')->willReturnCallback(static function (array $fields) use (&$captured, $update) {
      $captured = $fields;
      return $update;
    });
    $update->method('condition')->willReturnSelf();
    $update->method('execute')->willReturn(1);
    $database = $this->createMock(Connection::class);
    $database->method('update')->willReturn($update);
    $service = $this->service($database);
    $draft = $this->draft([
      'name' => 'Status Chamber',
      'description' => 'An empty bare stone chamber with clear floor space and usable exits.',
    ], 'published');
    $draft['published_version_id'] = '22222222-2222-4222-8222-222222222222';
    $hash = str_repeat('d', 64);
    $stale = [
      'rules_version' => 3,
      'revision' => 7,
      'profile' => 'editing',
      'payload_hash' => $hash,
      'validated_at' => '2026-01-01T00:00:00+00:00',
      'validation' => [
        'profile' => 'editing',
        'is_valid' => TRUE,
        'findings' => [],
        'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
      ],
      'status' => ['stages' => []],
    ];
    $row = [
      'draft_id' => $draft['draft_id'],
      'room_id' => 'status_room',
      'base_version_id' => NULL,
      'revision' => 7,
      'status' => 'published',
      'room_payload' => json_encode($draft['room'], JSON_THROW_ON_ERROR),
      'payload_hash' => $hash,
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1767225600,
      'updated_at' => 1767225600,
      'published_version_id' => '22222222-2222-4222-8222-222222222222',
      'last_validation_run' => json_encode($stale, JSON_THROW_ON_ERROR),
    ];

    $method = new \ReflectionMethod($service, 'validationRunFromRow');
    $method->setAccessible(TRUE);
    $run = $method->invoke($service, $row, 'editing');

    $this->assertCount(5, $run['status']['stages']);
    $this->assertSame(100, $run['status']['completion_percent']);
    $stored = json_decode($captured['last_validation_run'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(3, $stored['rules_version']);
    $this->assertSame(2, $stored['status_projection_version']);
  }

  /**
   * Snow is valid both as room terrain and as terrain on individual hexes.
   */
  public function testSnowTerrainPassesRoomValidation(): void {
    $room = $this->draft([])['room'];
    $room['description'] = 'An empty snow-covered clearing with no structures or occupants.';
    $room['terrain']['type'] = 'snow';
    foreach ($room['hexes'] as &$hex) {
      $hex['terrain_type'] = 'snow';
    }
    unset($hex);

    $validation = $this->service()->validateAggregate($room, 'publication');
    $this->assertTrue($validation['is_valid'], json_encode($validation['findings']));
  }

  public function testDistrictFootprintKeepsExistingContentAndUsesR10(): void {
    $room = $this->draft([])['room'];
    $room['description'] = 'An empty snow-covered clearing with no structures or occupants.';
    $room['hexes'][0]['elevation_ft'] = 5;
    $result = (new \ReflectionMethod(RoomEditorService::class, 'mutate'))->invoke(
      $this->service(), $room, 'set_district_footprint',
      ['h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0], 'terrain_type' => 'snow'],
      '11111111-1111-4111-8111-111111111111',
    );
    $this->assertSame('district', $result['size_category']);
    $this->assertCount(2401, $result['hexes']);
    $anchor = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $this->assertSame($anchor, $result['metadata']['district_footprint_anchor']);
    $parent = H3SpatialHelper::h3CellParent($anchor, 10);
    foreach ($result['hexes'] as $hex) {
      $this->assertSame('snow', $hex['terrain_type']);
      $this->assertSame($parent, H3SpatialHelper::h3CellParent(H3SpatialHelper::h3CellAtOffset($anchor, $hex['q'], $hex['r']), 10));
      if ($hex['q'] === 0 && $hex['r'] === 0) {
        $this->assertSame(5, $hex['elevation_ft']);
      }
    }
    $validation = $this->service()->validateAggregate($result, 'publication');
    $this->assertTrue($validation['is_valid'], json_encode($validation['findings']));
  }

  public function testDistrictFootprintRejectsConflictingExistingH3(): void {
    $room = $this->draft([])['room'];
    $room['hexes'][0]['h3_index_res14'] = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_footprint_existing_h3_mismatch');
    (new \ReflectionMethod(RoomEditorService::class, 'mutate'))->invoke(
      $this->service(), $room, 'set_district_footprint',
      ['h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0], 'terrain_type' => 'snow'],
      '11111111-1111-4111-8111-111111111111',
    );
  }

  public function testDistrictFootprintRefusesToDiscardExistingHexes(): void {
    $room = $this->draft([])['room'];
    $room['hexes'][] = ['q' => 500, 'r' => 500, 'terrain_type' => 'dirt', 'elevation_ft' => 0];
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_footprint_existing_hex_outside');
    (new \ReflectionMethod(RoomEditorService::class, 'mutate'))->invoke(
      $this->service(), $room, 'set_district_footprint',
      ['h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0], 'terrain_type' => 'snow'],
      '11111111-1111-4111-8111-111111111111',
    );
  }


  /**
   * Newly projected room hexes use distinct native H3 cells.
   */
  public function testRoomProjectionUsesNativeH3Cells(): void {
    $room = $this->draft([])['room'];
    [$layout] = (new \ReflectionMethod(RoomEditorService::class, 'legacyProjection'))
      ->invoke($this->service(), $room);
    $first = $layout['hexes'][0]['h3_index_res14'];
    $second = $layout['hexes'][1]['h3_index_res14'];
    $this->assertNotSame($first, $second);
    $this->assertSame(1, H3SpatialHelper::h3GridDistance($first, $second));
  }

  public function testNewRoomUsesReusableDistrictSizedLocalFootprint(): void {
    $room = (new \ReflectionMethod(RoomEditorService::class, 'blankRoom'))
      ->invoke($this->service());

    $this->assertCount(2401, $room['hexes']);
    $this->assertArrayNotHasKey('h3_index', $room['hexes'][0]);
    $this->assertArrayNotHasKey('h3_index_res14', $room['hexes'][0]);
    $this->assertContains(
      $room['entry_ports'][0]['hex'],
      array_map(
        static fn(array $hex): array => ['q' => $hex['q'], 'r' => $hex['r']],
        $room['hexes'],
      ),
    );
  }

  public function testTrimToRoomKeepsAuthoredHexesAndAValidConnectedMinimum(): void {
    $room = [
      'hexes' => [],
      'entry_ports' => [[
        'port_id' => 'entry-1',
        'hex' => ['q' => -2, 'r' => 0],
      ]],
      'exit_ports' => [],
      'placements' => [],
    ];
    for ($q = -2; $q <= 2; $q++) {
      for ($r = max(-2, -$q - 2); $r <= min(2, -$q + 2); $r++) {
        $room['hexes'][] = [
          'q' => $q,
          'r' => $r,
          'terrain_type' => $q === 1 && $r === 0 ? 'water_shallow' : 'stone_floor',
          'elevation_ft' => 0,
          'lighting' => 'bright_light',
        ];
      }
    }

    $trimmed = (new \ReflectionMethod(RoomEditorService::class, 'trimRoomToAuthoredHexes'))
      ->invoke($this->service(), $room);
    $keys = array_map(
      static fn(array $hex): string => $hex['q'] . ':' . $hex['r'],
      $trimmed['hexes'],
    );

    $this->assertGreaterThanOrEqual(16, count($keys));
    $this->assertLessThan(count($room['hexes']), count($keys));
    $this->assertContains('1:0', $keys);
    $this->assertContains('-2:0', $keys);
  }

  public function testCompoundHexPropertiesUseNestedChanges(): void {
    $room = $this->draft([])['room'];
    $method = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $result = $method->invoke($this->service(), $room, 'set_hex_properties', [
      'hex' => ['q' => 0, 'r' => 0],
      'changes' => [
        'terrain_type' => 'water_shallow',
        'elevation_ft' => -10,
        'lighting' => 'dim_light',
      ],
    ], '11111111-1111-4111-8111-111111111111');

    $this->assertSame('water_shallow', $result['hexes'][0]['terrain_type']);
    $this->assertSame(-10, $result['hexes'][0]['elevation_ft']);
    $this->assertSame('dim_light', $result['hexes'][0]['lighting']);
  }

  public function testElevationCommandsEnforceTheVisualContractRange(): void {
    $room = $this->draft([])['room'];
    $mutate = new \ReflectionMethod(RoomEditorService::class, 'mutate');
    $service = $this->service();

    foreach ([-21, 21] as $elevation) {
      try {
        $mutate->invoke($service, $room, 'set_hex_elevation', [
          'hex' => ['q' => 0, 'r' => 0],
          'elevation_ft' => $elevation,
        ], '11111111-1111-4111-8111-111111111111');
        $this->fail('Out-of-range elevation should be rejected.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('hex_elevation_invalid', $exception->getMessage());
      }
    }

    foreach ([-20, 20] as $elevation) {
      $result = $mutate->invoke($service, $room, 'set_hex_elevation', [
        'hex' => ['q' => 0, 'r' => 0],
        'elevation_ft' => $elevation,
      ], '11111111-1111-4111-8111-111111111111');
      $this->assertSame($elevation, $result['hexes'][0]['elevation_ft']);
    }
  }

  private function service(?Connection $database = NULL): RoomEditorService {
    return new RoomEditorService(
      $database ?? $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(CanonicalDefinitionService::class),
    );
  }

  private function serviceWithStorylines(StorylineAuthoringDraftService $storylines): RoomEditorService {
    return new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(CanonicalDefinitionService::class),
      $storylines,
    );
  }

  private function serviceWithFlow(StorylineAuthoringDraftService $storylines, DungeonEditorService $dungeons): RoomEditorService {
    return new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(CanonicalDefinitionService::class),
      $storylines,
      $dungeons,
    );
  }

  private function serviceWithImage(GeneratedImageRepository $repository): RoomEditorService {
    $validation = new ObjectImageValidationService(
      $repository,
      new ObjectImageTargetResolver($this->createMock(Connection::class)),
    );
    return new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(CanonicalDefinitionService::class),
      imageValidation: $validation,
    );
  }

  private function draft(array $overrides, string $status = 'active'): array {
    return [
      'draft_id' => '11111111-1111-4111-8111-111111111111',
      'revision' => 7,
      'status' => $status,
      'published_version_id' => NULL,
      'room' => $overrides + [
        'schema_version' => 'canonical-room-v1',
        'room_id' => 'status_room',
        'name' => 'Untitled Room',
        'description' => 'A canonical chamber with clear floor space, an outward-facing entrance, usable exits, and room for context-appropriate contents.',
        'room_type' => 'chamber',
        'size_category' => 'small',
        'hexes' => [
          ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
          ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
        ],
        'terrain' => ['type' => 'stone_floor'],
        'lighting' => ['level' => 'bright_light', 'light_sources' => []],
        'entry_ports' => [[
          'port_id' => 'entry-1',
          'hex' => ['q' => 0, 'r' => 0],
          'edge' => 3,
          'label' => 'West door',
          'arrival_facing' => 0,
          'is_default' => TRUE,
          'tags' => [],
        ]],
        'exit_ports' => [],
        'placements' => [],
        'environmental_effects' => [],
        'gameplay_defaults' => ['safe_for_rest' => FALSE, 'visibility' => 'visible'],
        'metadata' => ['tags' => [], 'provenance' => ['source' => 'test']],
      ],
    ];
  }

  private function object(): array {
    return [
      'instance_id' => '22222222-2222-4222-8222-222222222222',
      'room_id' => 'status_room',
      'definition_ref' => ['family' => 'item', 'definition_id' => 'iron-brazier', 'version' => '1.0.0'],
      'anchor_hex' => ['q' => 5, 'r' => 5],
      'footprint' => [['q' => 0, 'r' => 0]],
      'facing' => 0,
      'elevation_ft' => 0,
      'overrides' => [],
    ];
  }

  public function testEveryFindingCarriesCodeSeverityMessageAndRoute(): void {
    // The mocked catalog holds no definition, so publication cannot find it.
    $validation = $this->service()->validateAggregate($this->draft(['placements' => [$this->object()]])['room'], 'publication');

    $routes = [];
    foreach ($validation['findings'] as $finding) {
      $this->assertContains($finding['severity'], ['error', 'warning']);
      $this->assertNotSame('', $finding['message']);
      $this->assertSame(RoomEditorService::FINDING_ROUTES[$finding['code']], $finding['route']);
      $routes[$finding['code']] = $finding['route'];
    }
    $this->assertSame([
      'placement_outside_room' => 'draft_command',
      'definition_not_found' => 'definition_editor',
    ], $routes);
    $this->assertFalse($validation['is_valid']);
    $this->assertSame(['error' => 2, 'warning' => 0, 'info' => 0], $validation['counts']);
    $this->assertSame($validation['findings'], RoomEditorService::errorFindings($validation));
  }

  public function testPublishedSnapshotAllowsRemovedHistoricalVersionWithoutLiveLookup(): void {
    $placement = $this->object();
    $placement['definition_snapshot'] = $this->snapshot();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->never())->method('definitionExists');
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );

    $validation = $service->validateAggregate(
      $this->draft(['placements' => [$placement]])['room'],
      'publication',
    );

    $this->assertNotContains('definition_not_found', array_column($validation['findings'], 'code'));
    $this->assertNotContains('definition_snapshot_invalid', array_column($validation['findings'], 'code'));
  }

  public function testActiveDraftActorPortraitUsesCurrentCanonicalSnapshot(): void {
    $placement = $this->object();
    $placement['anchor_hex'] = ['q' => 0, 'r' => 0];
    $placement['definition_ref'] = [
      'family' => 'actor',
      'definition_id' => 'guide',
      'version' => '1.0.1',
    ];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('placementSnapshot')->willReturn([
      'payload' => ['state_data' => ['portrait' => '/portrait.webp']],
    ]);
    $definitions->method('definitionExists')->willReturn(TRUE);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );

    $validation = $service->validateAggregate(
      $this->draft(['placements' => [$placement]])['room'],
      'publication',
    );

    $this->assertNotContains(
      'actor_placement_portrait_missing',
      array_column($validation['findings'], 'code'),
    );
  }

  public function testPublishedPayloadMarksUnavailableLegacySnapshot(): void {
    $validation = $this->service()->validatePublishedPayload(
      $this->draft(['placements' => [$this->object()]])['room'],
      'publication',
    );

    $this->assertFalse($validation['is_valid']);
    $this->assertContains('definition_snapshot_unavailable', array_column($validation['findings'], 'code'));
  }

  public function testPublishedLegacyRoomRemainsAuthoredWhileSnapshotValidityIsUnknown(): void {
    $placement = $this->object();
    $placement['anchor_hex'] = ['q' => 0, 'r' => 0];
    $draft = $this->draft([
      'name' => 'Legacy Cistern',
      'placements' => [$placement],
    ], 'published');
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('definitionExists')->willReturn(FALSE);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $validation = ['profile' => 'publication'] + $service->validatePublishedPayload($draft['room']);

    $status = $service->summarizeDraftState($draft, $validation, FALSE);

    $this->assertSame(90, $status['completion_percent']);
    $this->assertFalse($status['canonical_valid']);
    $this->assertContains('definition_snapshot_unavailable', array_column($validation['findings'], 'code'));
  }

  public function testCurrentBackfillCannotMasqueradeAsMissingHistoricalSnapshot(): void {
    $payload = ['item_id' => 'iron-brazier', 'name' => 'Iron Brazier'];
    $placement = $this->object();
    $placement['definition_snapshot'] = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'iron-brazier',
      'definition_version' => '1.0.1',
      'payload' => $payload,
      'placeable' => ['definition_version' => '1.0.1'],
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
      'legacy_backfilled_from_current' => TRUE,
    ];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->never())->method('definitionExists');
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );

    $validation = $service->validateAggregate(
      $this->draft(['placements' => [$placement]])['room'],
      'publication',
    );

    $this->assertContains('definition_snapshot_invalid', array_column($validation['findings'], 'code'));
  }

  public function testEmbeddedSnapshotMustMatchItsReferenceAndPlaceableProjection(): void {
    $snapshot = $this->snapshot();
    $snapshot['placeable']['definition_version'] = '1.0.9';

    $this->assertFalse(CanonicalDefinitionService::placementSnapshotMatches(
      $snapshot,
      'item',
      'iron-brazier',
      '1.0.0',
    ));
  }

  public function testPublicationPreparationReturnsEmbeddedSnapshotWithoutMutatingDraft(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('currentVersion')->willReturn('1.0.0');
    $definitions->method('normalizeSemanticVersion')->willReturnArgument(0);
    $definitions->method('placementSnapshot')->willReturn($this->snapshot());
    $definitions->method('definitionExists')->willReturn(TRUE);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $draft = $this->draft(['placements' => [$this->object()]]);
    $method = new \ReflectionMethod($service, 'snapshotPlacementDefinitions');

    $prepared = $method->invoke($service, $draft['room']);

    $this->assertArrayNotHasKey('definition_snapshot', $draft['room']['placements'][0]);
    $this->assertArrayHasKey('definition_snapshot', $prepared['placements'][0]);
  }

  /**
   * Persisted room snapshots retain the types of their captured numbers.
   */
  public function testRoomEncodingPreservesSnapshotNumberTypes(): void {
    $room = $this->draft(['placements' => [$this->object()]])['room'];
    $room['placements'][0]['definition_snapshot'] = ['payload' => ['ratio' => 1.0, 'count' => 1]];
    $encoded = (new \ReflectionMethod(RoomEditorService::class, 'encodeRoom'))->invoke($this->service(), $room);
    $decoded = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    $payload = $decoded['placements'][0]['definition_snapshot']['payload'];
    $this->assertSame(1.0, $payload['ratio']);
    $this->assertSame(1, $payload['count']);
  }

  /**
   * New room publications capture actor defaults, including empty lists.
   */
  public function testPublicationFreezesActorQuestDefaults(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('placementSnapshot')->willReturn(['definition_version' => '1.0.0']);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $keeper = $this->object();
    $keeper['definition_ref'] = ['family' => 'actor', 'definition_id' => 'tavern_keeper', 'version' => '1.0.0'];
    $other = $keeper;
    $other['definition_ref']['definition_id'] = 'ordinary-actor';
    $room = $this->draft(['placements' => [$keeper, $other]])['room'];
    $prepared = (new \ReflectionMethod($service, 'snapshotPlacementDefinitions'))->invoke($service, $room);
    $this->assertSame('gather_wine', $prepared['placements'][0]['actor_quest_defaults_snapshot']['quests'][0]['quest_id']);
    $this->assertSame([], $prepared['placements'][1]['actor_quest_defaults_snapshot']['quests']);
    $this->assertArrayNotHasKey('actor_quest_defaults_snapshot', $room['placements'][0]);
  }

  /**
   * Room publication pins item sources and rejects changed definitions.
   */
  public function testRoomPublicationCapturesExactItemSource(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $database->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'iron-brazier',
      'version' => '1.0.0', 'name' => 'Iron Brazier', 'level' => 1,
      'rarity' => 'common', 'tags' => '[]', 'schema_data' => '{}',
    ])->execute();
    $snapshot = $this->snapshot();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('placementSnapshot')->willReturn($snapshot);
    $service = new RoomEditorService(
      $database,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions
    );
    $room = ['placements' => [[
      'definition_ref' => ['family' => 'item', 'definition_id' => 'iron-brazier', 'version' => '1.0.0'],
      'definition_snapshot' => $snapshot,
    ]]];
    $capture = new \ReflectionMethod($service, 'capturePublicationItemDefinitions');
    $transaction = $database->startTransaction();
    $capture->invoke($service, $room);
    unset($transaction);
    $this->assertSame('1.0.0', $database->query('SELECT version FROM {dc_canonical_item_publications}')->fetchField());

    $database->update('dungeoncrawler_content_registry')->fields(['name' => 'Changed Brazier'])->execute();
    $transaction = $database->startTransaction();
    try {
      $capture->invoke($service, $room);
      $this->fail('A changed item must not reuse its published version.');
    }
    catch (\DomainException $exception) {
      $transaction->rollBack();
      $this->assertSame('canonical_item_version_conflict:iron-brazier:1.0.0', $exception->getMessage());
    }
    unset($transaction);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_item_publications}')->fetchField());

    $database->update('dungeoncrawler_content_registry')->fields(['version' => '2.0.0'])->execute();
    $transaction = $database->startTransaction();
    try {
      $capture->invoke($service, $room);
      $this->fail('A changed item must not be published under the prior version.');
    }
    catch (\DomainException $exception) {
      $transaction->rollBack();
      $this->assertSame('room_item_definition_revision_conflict:iron-brazier', $exception->getMessage());
    }
    unset($transaction);
    $this->assertSame(1, (int) $database->query('SELECT COUNT(*) FROM {dc_canonical_item_publications}')->fetchField());
  }

  /**
   * Tests publication persistence and rollback for captured actor defaults.
   */
  public function testPublicationPersistsCapturedActorDefaults(): void {
    $keeper = $this->object();
    $keeper['definition_ref'] = ['family' => 'actor', 'definition_id' => 'tavern_keeper', 'version' => '1.0.0'];
    $keeper['anchor_hex'] = ['q' => 0, 'r' => 0];
    $keeper['state_defaults'] = [];
    $item = $this->object();
    $item['instance_id'] = '44444444-4444-4444-8444-444444444444';
    $item['anchor_hex'] = ['q' => 1, 'r' => 0];
    $item['state_defaults'] = [];
    $draft = $this->draft(['placements' => [$keeper, $item]]);
    foreach ($draft['room']['hexes'] as &$hex) {
      $hex['h3_index_res14'] = '8f28308280f18a4';
    }
    unset($hex);
    $encoded = json_encode($draft['room'], JSON_THROW_ON_ERROR);
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_room_editor_drafts} (draft_id TEXT, room_id TEXT, base_version_id TEXT, revision INTEGER, status TEXT, room_payload TEXT, payload_hash TEXT, created_by INTEGER, updated_by INTEGER, created_at INTEGER, updated_at INTEGER, published_version_id TEXT, active_owner_key TEXT, last_validation_run TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_id TEXT, version TEXT, schema_version TEXT, room_payload TEXT, payload_hash TEXT, catalog_version TEXT, publication_note TEXT, source TEXT, published_by INTEGER, published_at INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT PRIMARY KEY, source_room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, published_version_id TEXT, publication_status TEXT, created_by INTEGER, created INTEGER, updated_by INTEGER, updated INTEGER)');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT)');
    $db->query('CREATE TABLE {dc_canonical_item_publications} (item_id TEXT, version TEXT, source_data TEXT, PRIMARY KEY(item_id, version))');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'iron-brazier', 'version' => '1.0.0',
      'name' => 'Iron Brazier', 'level' => 1, 'rarity' => 'common',
      'tags' => '[]', 'schema_data' => '{"item_id":"iron-brazier","name":"Iron Brazier"}',
    ])->execute();
    $db->insert('dungeoncrawler_content_room_editor_drafts')->fields([
      'draft_id' => $draft['draft_id'],
      'room_id' => 'status_room',
      'revision' => 7,
      'status' => 'active',
      'room_payload' => $encoded,
      'payload_hash' => hash('sha256', $encoded),
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1,
      'updated_at' => 1,
    ])->execute();
    $payload = ['name' => 'Keeper', 'ratio' => 1.0];
    $snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'actor',
      'definition_id' => 'tavern_keeper',
      'definition_version' => '1.0.0',
      'payload' => $payload,
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'actor',
        'definition_id' => 'tavern_keeper',
        'definition_version' => '1.0.0',
      ],
    ];
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $allow_capture = TRUE;
    $definitions->method('currentVersion')->willReturnCallback(static function () use (&$allow_capture): string {
      if (!$allow_capture) {
        throw new \RuntimeException('current_definition_unavailable');
      }
      return '1.0.0';
    });
    $definitions->method('normalizeSemanticVersion')->willReturnArgument(0);
    $definitions->method('definitionExists')->willReturn(TRUE);
    $item_snapshot = $this->snapshot();
    $definitions->method('placementSnapshot')->willReturnCallback(
      static fn(string $family): array => $family === 'item' ? $item_snapshot : $snapshot
    );
    $definitions->method('catalogVersion')->willReturn('test');
    $fail_projection = TRUE;
    $definitions->method('isCreature')->willReturnCallback(static function () use (&$fail_projection): bool {
      if ($fail_projection) {
        throw new \RuntimeException('projection_failed');
      }
      return FALSE;
    });
    $user = $this->createMock(AccountProxyInterface::class);
    $user->method('id')->willReturn('1');
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('33333333-3333-4333-8333-333333333333');
    $service = new RoomEditorService($db, $user, $uuid, $definitions);
    $prepared = $service->preparePublication($draft['draft_id'], 7);
    $this->assertSame('gather_wine', $prepared['draft']['room']['placements'][0]['actor_quest_defaults_snapshot']['quests'][0]['quest_id']);
    $this->assertTrue($prepared['validation']['is_valid'], json_encode($prepared['validation']['findings']));
    $this->assertSame($encoded, $db->query('SELECT room_payload FROM {dungeoncrawler_content_room_editor_drafts}')->fetchField());

    $request = [
      'expected_revision' => 7,
      'expected_base_version_id' => NULL,
      'version' => '1.0.0',
    ];
    try {
      $service->publish($draft['draft_id'], $request);
      $this->fail('A failed projection must abort publication.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('projection_failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dungeoncrawler_content_room_versions}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dungeoncrawler_content_rooms}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_item_publications}')->fetchField());
    $this->assertSame('active', $db->query('SELECT status FROM {dungeoncrawler_content_room_editor_drafts}')->fetchField());
    $this->assertSame($encoded, $db->query('SELECT room_payload FROM {dungeoncrawler_content_room_editor_drafts}')->fetchField());

    $fail_projection = FALSE;
    $result = $service->publish($draft['draft_id'], $request);
    $version = $db->query('SELECT * FROM {dungeoncrawler_content_room_versions}')->fetchAssoc();
    $published = json_decode($version['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $legacy = json_decode($db->query('SELECT contents_data FROM {dungeoncrawler_content_rooms}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $snapshot = $published['placements'][0]['actor_quest_defaults_snapshot'];
    $this->assertSame('gather_wine', $snapshot['quests'][0]['quest_id']);
    $this->assertSame('1.0.0', $db->query('SELECT version FROM {dc_canonical_item_publications}')->fetchField());
    $this->assertSame(hash('sha256', $version['room_payload']), $version['payload_hash']);
    $this->assertSame($version['payload_hash'], $result['payload_hash']);
    $this->assertSame('placeable-object-snapshot-v1', $published['placements'][0]['definition_snapshot']['schema_version']);
    $this->assertSame(1.0, $published['placements'][0]['definition_snapshot']['payload']['ratio']);
    $this->assertSame($snapshot, $legacy['npcs'][0]['actor_quest_defaults_snapshot']);
    $this->assertSame($snapshot['quests'], $legacy['npcs'][0]['quests']);
    $this->assertSame(1.0, $legacy['npcs'][0]['definition_snapshot']['payload']['ratio']);
    $saved_draft = $db->query('SELECT status, published_version_id, room_payload FROM {dungeoncrawler_content_room_editor_drafts}')->fetchAssoc();
    $this->assertSame('published', $saved_draft['status']);
    $this->assertSame($result['version_id'], $saved_draft['published_version_id']);
    $this->assertSame($version['room_payload'], $saved_draft['room_payload']);

    $allow_capture = FALSE;
    $replay = $service->publish($draft['draft_id'], $request);
    $this->assertTrue($replay['idempotent_replay']);
    $this->assertSame($result['version_id'], $replay['version_id']);
    $db->update('dungeoncrawler_content_room_editor_drafts')->fields([
      'room_payload' => $saved_draft['room_payload'] . ' ',
    ])->execute();
    try {
      $service->publish($draft['draft_id'], $request);
      $this->fail('A corrupt published draft must not be replayed.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('published_room_draft_payload_integrity_invalid:', $exception->getMessage());
    }
    $db->update('dungeoncrawler_content_room_editor_drafts')->fields([
      'room_payload' => $saved_draft['room_payload'],
    ])->execute();
    $db->update('dungeoncrawler_content_room_versions')->fields([
      'room_payload' => $version['room_payload'] . ' ',
    ])->execute();
    try {
      $service->publish($draft['draft_id'], $request);
      $this->fail('A corrupt published version must not be replayed.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringStartsWith('published_room_payload_integrity_invalid:', $exception->getMessage());
    }
  }

  public function testLegacyPublicationProjectionPreservesFrozenEmptyActorDefaults(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isCreature')->willReturn(FALSE);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $keeper = $this->object();
    $keeper['definition_ref'] = ['family' => 'actor', 'definition_id' => 'tavern_keeper', 'version' => '1.0.0'];
    $keeper['state_defaults'] = [];
    $keeper['actor_quest_defaults_snapshot'] = [
      'schema_version' => 'actor-quest-defaults-v1', 'actor_id' => 'tavern_keeper', 'quests' => [],
    ];
    $room = $this->draft(['placements' => [$keeper]])['room'];
    foreach ($room['hexes'] as &$hex) {
      $hex['h3_index_res14'] = '8f28308280f18a4';
    }
    unset($hex);
    [, $contents] = (new \ReflectionMethod($service, 'legacyProjection'))->invoke($service, $room);
    $this->assertSame([], $contents['npcs'][0]['quests']);
    $this->assertSame($keeper['actor_quest_defaults_snapshot'], $contents['npcs'][0]['actor_quest_defaults_snapshot']);

    unset($room['placements'][0]['actor_quest_defaults_snapshot']);
    [, $contents] = (new \ReflectionMethod($service, 'legacyProjection'))->invoke($service, $room);
    $this->assertSame('gather_wine', $contents['npcs'][0]['quests'][0]['quest_id']);
    $this->assertArrayNotHasKey('actor_quest_defaults_snapshot', $contents['npcs'][0]);
  }

  public function testPublicationRefreshPreservesPlacementInstanceState(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->expects($this->atLeastOnce())->method('currentVersion')->willReturn('1.0.1');
    $definitions->expects($this->atLeastOnce())->method('normalizeSemanticVersion')->willReturnCallback(
      static fn(string $version): string => $version,
    );
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $room = $this->draft(['placements' => [$this->object()]])['room'];
    $room['placements'][0]['definition_snapshot'] = ['stale' => TRUE];
    $method = new \ReflectionMethod($service, 'refreshPlacementDefinitionRefs');

    $result = $method->invoke($service, $room);

    $this->assertSame('1.0.1', $result['room']['placements'][0]['definition_ref']['version'], json_encode($result));
    $this->assertSame($room['placements'][0]['instance_id'], $result['room']['placements'][0]['instance_id']);
    $this->assertSame($room['placements'][0]['anchor_hex'], $result['room']['placements'][0]['anchor_hex']);
    $this->assertSame($room['placements'][0]['facing'], $result['room']['placements'][0]['facing']);
    $this->assertSame($room['placements'][0]['overrides'], $result['room']['placements'][0]['overrides']);
    $this->assertArrayNotHasKey('definition_snapshot', $result['room']['placements'][0]);
    $this->assertSame('1.0.0', $result['changes'][0]['from_version']);
    $this->assertSame('1.0.1', $result['changes'][0]['to_version']);
  }

  public function testPublicationSnapshotsCurrentDefinitionWithoutRemovingPlacementState(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('placementSnapshot')->willReturn([
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'iron-brazier',
      'definition_version' => '1.0.1',
      'payload' => ['item_id' => 'iron-brazier', 'name' => 'Iron Brazier'],
      'placeable' => ['definition_version' => '1.0.1'],
      'payload_hash' => str_repeat('a', 64),
    ]);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $room = $this->draft(['placements' => [$this->object()]])['room'];
    $method = new \ReflectionMethod($service, 'snapshotPlacementDefinitions');

    $published = $method->invoke($service, $room);

    $this->assertSame('1.0.1', $published['placements'][0]['definition_ref']['version']);
    $this->assertSame('placeable-object-snapshot-v1', $published['placements'][0]['definition_snapshot']['schema_version']);
    $this->assertSame($room['placements'][0]['instance_id'], $published['placements'][0]['instance_id']);
    $this->assertSame($room['placements'][0]['anchor_hex'], $published['placements'][0]['anchor_hex']);
  }

  public function testAnUndeclaredFindingCodeThrows(): void {
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('room_finding_route_undeclared:rule_nobody_declared');
    RoomEditorService::finding('rule_nobody_declared', '/name', 'Unrouted.');
  }

  private function snapshot(): array {
    $payload = ['item_id' => 'iron-brazier', 'name' => 'Iron Brazier'];
    return [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'iron-brazier',
      'definition_version' => '1.0.0',
      'payload' => $payload,
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'item',
        'definition_id' => 'iron-brazier',
        'definition_version' => '1.0.0',
      ],
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
    ];
  }

  public function testOnlyStreetRoomsCanExceedTheRegularHexBudget(): void {
    $hexes = [];
    for ($i = 0; $i <= 10000; $i++) {
      $hexes[] = ['q' => $i % 100, 'r' => intdiv($i, 100), 'terrain_type' => 'stone_floor', 'elevation_ft' => 0];
    }
    $room = $this->draft(['hexes' => $hexes])['room'];
    $service = $this->service();

    $this->assertContains('room_hex_count_invalid', array_column($service->validateAggregate($room)['findings'], 'code'));
    $room['room_type'] = 'street';
    $this->assertNotContains('room_hex_count_invalid', array_column($service->validateAggregate($room)['findings'], 'code'));
  }

  public function testVagueDescriptionBlocksRoomValidation(): void {
    $validation = $this->service()->validateAggregate(
      $this->draft(['description' => 'A room.'])['room'],
    );

    $codes = array_column($validation['findings'], 'code');
    $this->assertContains('room_description_insufficient', $codes);
    $this->assertFalse($validation['is_valid']);
  }

  public function testUnexplainedEmptyRoomIsInvalid(): void {
    $room = $this->draft([])['room'];
    $validation = $this->service()->validateAggregate($room);

    $this->assertContains('room_empty_description_missing', array_column($validation['findings'], 'code'));

    $room['description'] .= ' It is an intentionally bare, empty chamber with no furnishings or contents.';
    $validation = $this->service()->validateAggregate($room);
    $this->assertNotContains('room_empty_description_missing', array_column($validation['findings'], 'code'));
  }

  public function testCeilingHeightIsCanonicalRoomMetadata(): void {
    $service = $this->service();
    $room = $this->draft([
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'test'],
        'ceiling_height_ft' => 35,
      ],
    ])['room'];

    $validation = $service->validateAggregate($room);
    $this->assertNotContains('room_ceiling_height_invalid', array_column($validation['findings'], 'code'));

    $room['metadata']['ceiling_height_ft'] = 0;
    $validation = $service->validateAggregate($room);
    $this->assertContains('room_ceiling_height_invalid', array_column($validation['findings'], 'code'));
  }

  public function testPublicationCanFastForwardOnlyWhenDraftAlreadyContainsUpstreamChanges(): void {
    $service = $this->service();
    $merge = new \ReflectionMethod($service, 'draftContainsPublishedChanges');
    $merge->setAccessible(TRUE);
    $base = $this->draft(['entry_ports' => [[
      'port_id' => 'entry-1',
      'hex' => ['q' => 0, 'r' => 0],
      'edge' => 0,
    ]]])['room'];
    $latest = $base;
    $latest['entry_ports'][0]['edge'] = 3;
    $draft = $latest;
    $draft['placements'] = [$this->object()];

    $this->assertTrue($merge->invoke($service, $base, $latest, $draft));
    $draft['entry_ports'][0]['edge'] = 0;
    $this->assertFalse($merge->invoke($service, $base, $latest, $draft));
  }

  public function testEmptyRoomFindingOffersFiveIdeasAndFiveCatalogMatches(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('catalog')->willReturnCallback(
      static fn(string $family): array => $family === 'item' ? [
        'definitions' => array_map(
          static fn(int $index): array => [
            'family' => 'item',
            'definition_id' => 'workshop-tool-' . $index,
            'version' => '1.0.0',
            'label' => 'Workshop Tool ' . $index,
            'category' => 'tool',
            'description' => 'A useful wheelwright bench tool.',
          ],
          range(1, 6),
        ),
      ] : ['definitions' => []],
    );
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $room = $this->draft([
      'name' => 'Cartwright Workshop',
      'description' => 'A stone chamber used by a wheelwright to assemble carts and wheels.',
    ])['room'];

    $validation = $service->validateAggregate($room);
    $finding = array_values(array_filter(
      $validation['findings'],
      static fn(array $item): bool => $item['code'] === 'room_empty_description_missing',
    ))[0];

    $this->assertCount(5, $finding['context']['recommended_features']);
    $this->assertCount(5, $finding['context']['catalog_matches']);
    $this->assertSame('Assembly workbench', $finding['context']['recommended_features'][0]['label']);
    $this->assertSame('item', $finding['context']['catalog_matches'][0]['family']);
    $this->assertNotSame('', $finding['context']['catalog_matches'][0]['why']);
  }

  public function testGeometryMustAgreeWithDeclaredScaleAndLinearShape(): void {
    $hexes = [];
    for ($q = 0; $q < 5; $q++) {
      for ($r = 0; $r < 5; $r++) {
        $hexes[] = [
          'q' => $q,
          'r' => $r,
          'terrain_type' => 'stone_floor',
          'elevation_ft' => 0,
        ];
      }
    }
    $service = $this->service();
    $room = $this->draft([
      'name' => 'North Hallway',
      'description' => 'A long, narrow hallway connecting the guard rooms through a single passage with stone walls.',
      'size_category' => 'gargantuan',
      'hexes' => $hexes,
    ])['room'];

    $codes = array_column($service->validateAggregate($room)['findings'], 'code');
    $this->assertContains('room_geometry_scale_mismatch', $codes);
    $this->assertContains('room_geometry_shape_mismatch', $codes);
  }

  public function testDistrictGroundUsesItsOwnScaleAndShapeContract(): void {
    $hexes = [];
    for ($q = -16; $q <= 16; $q++) {
      for ($r = max(-16, -$q - 16); $r <= min(16, -$q + 16); $r++) {
        $hexes[] = [
          'q' => $q,
          'r' => $r,
          'terrain_type' => 'dirt',
          'elevation_ft' => 0,
        ];
      }
    }
    $room = $this->draft([
      'name' => 'Sunken Cistern District Ground',
      'description' => 'Flooded district ground containing every room of the Sunken Cistern tutorial site.',
      'room_type' => 'street',
      'size_category' => 'gargantuan',
      'hexes' => $hexes,
      'metadata' => ['background' => ['url' => 'data:image/svg+xml,%3Csvg%3E%3C/svg%3E']],
    ])['room'];

    $codes = array_column($this->service()->validateAggregate($room, 'publication')['findings'], 'code');
    $this->assertNotContains('room_geometry_scale_mismatch', $codes);
    $this->assertNotContains('room_geometry_shape_mismatch', $codes);
    $this->assertNotContains('room_empty_description_missing', $codes);
    $this->assertNotContains('street_has_no_doors', $codes, 'District room entries connect implicitly to the street ground.');
  }

  public function testStreetRoomWithoutBackgroundIsNotAWarningOrError(): void {
    $room = $this->draft([
      'room_id' => 'street',
      'room_type' => 'street',
      'metadata' => [],
    ])['room'];
    $service = $this->service();

    foreach (['editing', 'publication'] as $profile) {
      $codes = array_column($service->validateAggregate($room, $profile)['findings'], 'code');
      $this->assertNotContains('street_background_missing', $codes);
      $this->assertNotContains('generated_image_missing', $codes);
    }

    $room['metadata']['background'] = ['url' => ''];
    $codes = array_column($service->validateAggregate($room)['findings'], 'code');
    $this->assertContains('room_background_invalid', $codes);
  }

  public function testStatusOfANewRoomStartsAtIdentity(): void {
    $service = $this->service();
    $draft = $this->draft(['description' => '']);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame('room-draft-status-v1', $status['schema_version']);
    $this->assertSame(7, $status['revision']);
    $this->assertSame(1, $status['current_stage']);
    // An empty room is not missing anything: placing objects is optional.
    $this->assertSame(['Room name', 'Room description'], $status['missing_content']);
    $this->assertSame([
      ['id' => 'identity_name', 'label' => 'Room name', 'detail' => ''],
      ['id' => 'identity_description', 'label' => 'Room description', 'detail' => ''],
    ], $status['stages'][0]['incomplete_checks']);
    $this->assertSame([0, 100, 100, 100, 0], array_column($status['stages'], 'completion_percent'));
    $this->assertSame(60, $status['completion_percent']);
    $this->assertSame(['Choose a name for this room.'], $status['next_steps']);
  }

  public function testStatusOfAFurnishedRoomWaitsOnItsValidationFinding(): void {
    $service = $this->service();
    $draft = $this->draft(['name' => 'Guard Post', 'description' => 'A cramped guard post where sentries watch the approach from behind a stone barricade and prepare patrol equipment.', 'placements' => [$this->object()]]);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame([], $status['missing_content']);
    $this->assertSame(5, $status['current_stage']);
    $this->assertSame(1, $status['error_count']);
    $this->assertFalse($status['canonical_valid']);
    $this->assertSame(5, $status['completed_checks']);
    $this->assertSame(6, $status['total_checks']);
    $this->assertSame(['Have the GM address the next validation finding.'], $status['next_steps']);
  }

  /**
   * The published projection files a creature-class actor under `creatures`.
   */
  public function testProjectionSplitsActorPlacementsByCreatureClass(): void {
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('isCreature')->willReturnMap([['blight-wolf', TRUE], ['gate-warden', FALSE]]);
    $service = new RoomEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $definitions,
    );
    $actor = static fn(string $instance_id, string $definition_id): array => [
      'instance_id' => $instance_id,
      'definition_ref' => ['family' => 'actor', 'definition_id' => $definition_id, 'version' => '1.0.0'],
      'state_defaults' => [],
    ];
    $room = $this->draft([
      'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => '8f28308280f18a4']],
      'placements' => [
        $actor('33333333-3333-4333-8333-333333333333', 'blight-wolf') + $this->object(),
        $actor('44444444-4444-4444-8444-444444444444', 'gate-warden') + $this->object(),
      ],
    ])['room'];

    [, $contents] = (new \ReflectionMethod($service, 'legacyProjection'))->invoke($service, $room);

    $this->assertSame(['blight-wolf'], array_column($contents['creatures'], 'content_id'));
    $this->assertSame(['gate-warden'], array_column($contents['npcs'], 'content_id'));
  }

  public function testStatusListsEachPlacedDefinitionOnceWithItsCount(): void {
    $service = $this->service();
    $actor = ['instance_id' => '33333333-3333-4333-8333-333333333333', 'definition_ref' => ['family' => 'actor', 'definition_id' => 'blight-wolf', 'version' => '1.0.0']] + $this->object();
    $second = ['instance_id' => '44444444-4444-4444-8444-444444444444'] + $this->object();
    $draft = $this->draft(['placements' => [$this->object(), $actor, $second]]);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    // The mocked library holds no names, so each is listed by its id.
    $this->assertSame([
      ['family' => 'actor', 'definition_id' => 'blight-wolf', 'name' => 'blight-wolf', 'category' => '', 'description' => '', 'count' => 1, 'error_count' => 1, 'warning_count' => 0, 'valid' => FALSE],
      ['family' => 'item', 'definition_id' => 'iron-brazier', 'name' => 'iron-brazier', 'category' => '', 'description' => '', 'count' => 2, 'error_count' => 2, 'warning_count' => 0, 'valid' => FALSE],
    ], $status['contents']);
  }

  public function testLinkedRoomDependencyPassAppearsInChecklistAndContentsStage(): void {
    $graphs = [[
      'draft_id' => 'story-1',
      'graph' => [
        'nodes' => [['type' => 'room', 'id' => 'status_room', 'key' => 'room:status_room']],
        'edges' => [[
          'from_type' => 'room',
          'from_id' => 'status_room',
          'relation' => 'dungeon',
          'to_type' => 'district',
          'to_id' => 'district-1',
          'path' => 'objects.rooms.generation_specs.status_room.dungeon_id',
          'resolved' => TRUE,
        ]],
        'findings' => [],
      ],
    ]];
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->expects($this->once())->method('dependencyGraphsForSubject')
      ->with('room', 'status_room')
      ->willReturn($graphs);
    $storylines->method('readStoryBriefs')->with('room', 'status_room')
      ->willReturn(['storylines' => []]);
    $service = $this->serviceWithStorylines($storylines);
    $draft = $this->draft([
      'name' => 'Guard Post',
      'description' => 'An empty guard post chamber with clear floor space, an outward-facing entrance, and no furnishings.',
    ]);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame('pass', $status['dependency']['state']);
    $this->assertSame([
      'references_checked' => 1,
      'unresolved' => 0,
      'findings' => 0,
    ], $status['dependency']['counts']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $this->assertArrayHasKey('dependency:room:status_room', $checks);
    $dependency = $checks['dependency:room:status_room'];
    $this->assertSame('dependency', $dependency['check_type']);
    $this->assertSame('pass', $dependency['state']);
    $this->assertSame('1 reference(s) resolve.', $dependency['detail']);
    $this->assertTrue($dependency['applicable']);
    $this->assertTrue($dependency['counts_toward_completion']);
    $this->assertFalse($dependency['blocks_publish']);
    $this->assertSame('dependency_graph', $dependency['source']);
    $checklist = array_column($status['checklist'], NULL, 'id');
    $this->assertSame('validation', $checklist['dependency:room:status_room']['group']);
    $this->assertSame('pass', $checklist['dependency:room:status_room']['state']);
    $this->assertTrue($checklist['dependency:room:status_room']['complete']);
    $contents = $status['stages'][3];
    $this->assertSame('Contents', $contents['label']);
    $this->assertSame(1, $contents['total_checks']);
    $this->assertSame(1, $contents['complete_checks']);
    $this->assertSame(100, $contents['completion_percent']);
    $this->assertTrue($contents['complete']);
    $this->assertSame([], $contents['incomplete_checks']);
    $this->assertSame(5, $status['current_stage']);
    $this->assertSame(90, $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
  }

  public function testLinkedRoomDependencyFailBlocksPublicationAndCapsCompletion(): void {
    $graphs = [[
      'draft_id' => 'story-1',
      'graph' => [
        'nodes' => [['type' => 'room', 'id' => 'status_room', 'key' => 'room:status_room']],
        'edges' => [[
          'from_type' => 'room',
          'from_id' => 'status_room',
          'relation' => 'dungeon',
          'to_type' => 'district',
          'to_id' => 'district-missing',
          'path' => 'objects.rooms.generation_specs.status_room.dungeon_id',
          'resolved' => FALSE,
        ]],
        'findings' => [[
          'object_type' => 'room',
          'object_id' => 'status_room',
          'code' => 'dependency_target_missing',
          'relation' => 'dungeon',
          'path' => 'objects.rooms.generation_specs.status_room.dungeon_id',
          'target_id' => 'district-missing',
          'detail' => 'Referenced district does not exist.',
        ]],
      ],
    ]];
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->expects($this->once())->method('dependencyGraphsForSubject')
      ->with('room', 'status_room')
      ->willReturn($graphs);
    $storylines->method('readStoryBriefs')->with('room', 'status_room')
      ->willReturn(['storylines' => []]);
    $service = $this->serviceWithStorylines($storylines);
    $draft = $this->draft(['name' => 'Guard Post']);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame('fail', $status['dependency']['state']);
    $this->assertSame(1, $status['dependency']['counts']['unresolved']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $dependency = $checks['dependency:room:status_room'];
    $this->assertSame('fail', $dependency['state']);
    $this->assertTrue($dependency['blocks_publish']);
    $this->assertSame('dependency_target_missing', $dependency['finding_code']);
    $this->assertSame('1 issue(s) across 1 reference(s): dependency_target_missing.', $dependency['detail']);
    $this->assertSame('definition_editor', $dependency['route']);
    $contents = $status['stages'][3];
    $this->assertSame(1, $contents['total_checks']);
    $this->assertSame(0, $contents['complete_checks']);
    $this->assertSame(0, $contents['completion_percent']);
    $this->assertFalse($contents['complete']);
    $this->assertSame([[
      'id' => 'dependency:room:status_room',
      'label' => 'Dependency links resolve',
      'detail' => '1 issue(s) across 1 reference(s): dependency_target_missing.',
    ]], $contents['incomplete_checks']);
    $this->assertSame(4, $status['current_stage']);
    $this->assertFalse($status['canonical_valid']);
    $this->assertLessThan(100, $status['completion_percent']);
  }

  public function testStandaloneRoomDependencyIsNotApplicableAndUncounted(): void {
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->expects($this->once())->method('dependencyGraphsForSubject')
      ->with('room', 'status_room')
      ->willReturn([]);
    $storylines->method('readStoryBriefs')->with('room', 'status_room')
      ->willReturn(['storylines' => []]);
    $service = $this->serviceWithStorylines($storylines);
    $draft = $this->draft([
      'name' => 'Guard Post',
      'description' => 'An empty guard post chamber with clear floor space, an outward-facing entrance, and no furnishings.',
    ]);
    $validation = ['profile' => 'editing'] + $service->validateAggregate($draft['room']);
    $baseline = $this->service()->summarizeDraftState($draft, $validation);

    $status = $service->summarizeDraftState($draft, $validation);

    $this->assertSame('na', $status['dependency']['state']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $dependency = $checks['dependency:room:status_room'];
    $this->assertSame('na', $dependency['state']);
    $this->assertSame('No storyline links this room yet.', $dependency['detail']);
    $this->assertFalse($dependency['applicable']);
    $this->assertFalse($dependency['counts_toward_completion']);
    $this->assertFalse($dependency['blocks_publish']);
    $flow = $checks['flow:room:status_room'];
    $this->assertSame('na', $flow['state']);
    $this->assertSame('No storyline process flow uses this room yet.', $flow['detail']);
    $this->assertFalse($flow['applicable']);
    $this->assertFalse($flow['counts_toward_completion']);
    $this->assertFalse($flow['blocks_publish']);
    $this->assertSame('na', $status['flow']['state']);
    $this->assertSame($baseline['completion_percent'], $status['completion_percent']);
    $this->assertSame($baseline['total_checks'], $status['total_checks']);
    $this->assertSame($baseline['deferred_checks'] + 2, $status['deferred_checks']);
    $contents = $status['stages'][3];
    $this->assertSame(0, $contents['total_checks']);
    $this->assertSame(0, $contents['complete_checks']);
    $this->assertSame(100, $contents['completion_percent']);
    $this->assertTrue($contents['complete']);
    $this->assertSame([], $contents['incomplete_checks']);
    $this->assertSame(5, $status['current_stage']);
  }

  public function testRoomFlowPassesWhenBoundSceneAndPlacementResolve(): void {
    $storylines = $this->flowStorylines();
    $dungeons = $this->flowDungeons([$this->flowFact()]);
    $service = $this->serviceWithFlow($storylines, $dungeons);
    $draft = $this->draft([
      'name' => 'Guard Post',
      'description' => 'An empty guard post chamber with clear floor space, an outward-facing entrance, and no furnishings.',
    ]);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame('pass', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['required_rooms']);
    $this->assertSame(1, $status['flow']['counts']['placements']);
    $this->assertSame(1, $status['flow']['counts']['scenes']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow = $checks['flow:room:status_room'];
    $this->assertSame('flow', $flow['check_type']);
    $this->assertSame('pass', $flow['state']);
    $this->assertSame('1 flow requirement(s) resolve.', $flow['detail']);
    $this->assertSame('room_flow_facts', $flow['source']);
    $this->assertTrue($flow['applicable']);
    $this->assertTrue($flow['counts_toward_completion']);
    $this->assertFalse($flow['blocks_publish']);
    $this->assertNull($flow['finding_code']);
    $this->assertNull($flow['route']);
    $this->assertNull($flow['resolution']);
    $contents = $status['stages'][3];
    $this->assertSame([], $contents['incomplete_checks']);
    $this->assertSame(2, $contents['total_checks']);
    $this->assertSame(2, $contents['complete_checks']);
    $this->assertTrue($status['canonical_valid']);
  }

  public function testRoomFlowFailsForUnreachablePlacement(): void {
    $storylines = $this->flowStorylines();
    $dungeons = $this->flowDungeons([$this->flowFact(['unreachable_placement_ids' => ['p1']])]);
    $service = $this->serviceWithFlow($storylines, $dungeons);
    $draft = $this->draft(['name' => 'Guard Post']);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame('fail', $status['flow']['state']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow = $checks['flow:room:status_room'];
    $this->assertSame('fail', $flow['state']);
    $this->assertTrue($flow['blocks_publish']);
    $this->assertSame('placement_unreachable', $flow['finding_code']);
    $this->assertSame('draft_command', $flow['route']);
    $this->assertSame('automated', $flow['resolution']);
    $this->assertSame('1 process-flow issue(s): the room placement is unreachable from the level entrance.', $flow['detail']);
    $this->assertFalse($status['canonical_valid']);
    $this->assertLessThan(100, $status['completion_percent']);
  }

  public function testRoomFlowFailsForUnresolvedSceneReference(): void {
    $storylines = $this->flowStorylines(FALSE);
    $dungeons = $this->flowDungeons([$this->flowFact()]);
    $service = $this->serviceWithFlow($storylines, $dungeons);
    $draft = $this->draft(['name' => 'Guard Post']);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow = $checks['flow:room:status_room'];
    $this->assertSame('fail', $flow['state']);
    $this->assertSame('room_scene_unknown', $flow['finding_code']);
    $this->assertSame('draft_command', $flow['route']);
    $this->assertSame('automated', $flow['resolution']);
    $this->assertSame(1, $status['flow']['counts']['unresolved_references']);
  }

  public function testRoomFlowFailsWhenDistrictSourceUnavailable(): void {
    $storylines = $this->flowStorylines();
    $dungeons = $this->flowDungeons([[
      'kind' => 'published',
      'dungeon_id' => 'dist-1',
      'draft_id' => NULL,
      'version_id' => 'ver-1',
      'name' => 'Crypt',
      'revision' => 0,
      'available' => FALSE,
      'available_reason' => 'dungeon_aggregate_invalid',
      'placements' => [],
      'room_placement_ids' => [],
      'entrance_count' => 0,
      'entrance_room_ids' => [],
      'entrance_placement_ids' => [],
      'unreachable_placement_ids' => [],
      'dangling_exit_placement_ids' => [],
      'unresolved_version_placement_ids' => [],
      'finding_codes' => [],
      'findings' => [],
    ]]);
    $service = $this->serviceWithFlow($storylines, $dungeons);
    $draft = $this->draft(['name' => 'Guard Post']);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame(1, $status['flow']['counts']['unavailable_sources']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow = $checks['flow:room:status_room'];
    $this->assertSame('fail', $flow['state']);
    $this->assertTrue($flow['blocks_publish']);
    $this->assertSame('graph_dangling_reference', $flow['finding_code']);
    $this->assertSame('draft_command', $flow['route']);
    $this->assertSame(
      '1 process-flow issue(s): 1 district flow source(s) are unavailable.',
      $flow['detail']
    );
    $this->assertSame(
      ['published district "Crypt" (dungeon_aggregate_invalid)'],
      $flow['evidence']['unavailable']
    );
  }

  public function testRoomFlowWithoutSceneBindingAsksCreativeQuestion(): void {
    $storylines = $this->flowStorylines(TRUE, []);
    $dungeons = $this->flowDungeons([$this->flowFact()]);
    $service = $this->serviceWithFlow($storylines, $dungeons);
    $draft = $this->draft([
      'name' => 'Guard Post',
      'description' => 'An empty guard post chamber with clear floor space, an outward-facing entrance, and no furnishings.',
    ]);

    $status = $service->summarizeDraftState($draft, ['profile' => 'editing'] + $service->validateAggregate($draft['room']));

    $this->assertSame('warn', $status['flow']['state']);
    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $flow = $checks['flow:room:status_room'];
    $this->assertSame('warn', $flow['state']);
    $this->assertFalse($flow['blocks_publish']);
    $this->assertSame('scene_location_missing', $flow['finding_code']);
    $this->assertSame('creative', $flow['resolution']);
    $this->assertSame('The storyline uses this room but no scene binds it yet.', $flow['detail']);
    $this->assertTrue($status['canonical_valid']);
    $contents = $status['stages'][3];
    $this->assertSame(1, $contents['total_checks']);
    $this->assertSame(0, $contents['complete_checks']);
    $this->assertSame(['flow:room:status_room'], array_column($contents['incomplete_checks'], 'id'));
    $this->assertLessThan(100, $status['completion_percent']);
  }

  private function flowStorylines(bool $scene_resolved = TRUE, ?array $edges = NULL): StorylineAuthoringDraftService {
    if ($edges === NULL) {
      $edges = [[
        'from_type' => 'room',
        'from_id' => 'status_room',
        'to_type' => 'scene',
        'to_id' => 'scene-1',
        'relation' => 'scene',
        'path' => 'objects.rooms.generation_specs.status_room.scene_id',
        'resolved' => $scene_resolved,
      ]];
    }
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->expects($this->once())->method('readStoryBriefs')
      ->with('room', 'status_room')
      ->willReturn(['storylines' => [[
        'draft_id' => 'story-1',
        'title' => 'Crypt story',
        'status' => 'active',
        'rooms' => [['room_id' => 'status_room', 'dungeon_id' => 'dist-1']],
      ]]]);
    $storylines->expects($this->once())->method('dependencyGraphsForSubject')
      ->with('room', 'status_room')
      ->willReturn([[
        'draft_id' => 'story-1',
        'graph' => ['nodes' => [], 'edges' => $edges, 'findings' => []],
      ]]);
    return $storylines;
  }

  private function flowDungeons(array $facts): DungeonEditorService {
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('roomUsage')->with('status_room')
      ->willReturn(['published_dungeons' => [], 'active_dungeon_drafts' => []]);
    $dungeons->method('roomFlowFacts')->with('status_room')->willReturn($facts);
    return $dungeons;
  }

  private function flowFact(array $overrides = []): array {
    return $overrides + [
      'kind' => 'published',
      'dungeon_id' => 'dist-1',
      'draft_id' => NULL,
      'version_id' => 'ver-1',
      'name' => 'Crypt',
      'revision' => 0,
      'available' => TRUE,
      'available_reason' => NULL,
      'placements' => [['placement_id' => 'p1', 'room_id' => 'status_room', 'version_id' => 'rv-1', 'is_level_entrance' => TRUE]],
      'room_placement_ids' => ['p1'],
      'entrance_count' => 1,
      'entrance_room_ids' => ['status_room'],
      'entrance_placement_ids' => ['p1'],
      'unreachable_placement_ids' => [],
      'dangling_exit_placement_ids' => [],
      'unresolved_version_placement_ids' => [],
      'finding_codes' => [],
      'findings' => [],
    ];
  }

  public function testRoomImageMissingWarnsWithoutBlockingPublish(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturn([]);
    $service = $this->serviceWithImage($repository);
    $draft = $this->draft([
      'name' => 'Guard Post',
      'description' => 'An empty guard post chamber with clear floor space, an outward-facing entrance, and no furnishings.',
    ]);
    $validation = ['profile' => 'editing'] + $service->validateAggregate($draft['room']);
    $baseline = $this->service()->summarizeDraftState($draft, $validation);
    $status = $service->summarizeDraftState($draft, $validation);

    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $image = $checks['image:room:status_room'];
    $this->assertSame('warn', $image['state']);
    $this->assertSame('image', $image['check_type']);
    $this->assertFalse($image['counts_toward_completion']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertSame('creative', $image['resolution']);
    $this->assertSame('image_editor', $image['route']);
    $this->assertSame('generated_image_missing', $image['finding_code']);
    $this->assertSame(['state' => 'warn', 'reason' => 'generated_image_missing'], $status['image']);
    $this->assertSame($baseline['deferred_checks'] + 1, $status['deferred_checks']);
    $this->assertSame($baseline['total_checks'], $status['total_checks']);
    $this->assertSame($baseline['completion_percent'], $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
  }

  public function testRoomImageLinkedPassesCompletionCheck(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')->willReturn([['file_uri' => 'public://room.png']]);
    $repository->method('resolveClientUrl')->willReturn('/sites/default/files/room.png');
    $service = $this->serviceWithImage($repository);
    $draft = $this->draft([
      'name' => 'Guard Post',
      'description' => 'An empty guard post chamber with clear floor space, an outward-facing entrance, and no furnishings.',
    ]);
    $validation = ['profile' => 'editing'] + $service->validateAggregate($draft['room']);
    $baseline = $this->service()->summarizeDraftState($draft, $validation);
    $status = $service->summarizeDraftState($draft, $validation);

    $checks = array_column($status['validation_checks'], NULL, 'check_id');
    $image = $checks['image:room:status_room'];
    $this->assertSame('pass', $image['state']);
    $this->assertSame('image', $image['check_type']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertSame(['state' => 'pass', 'reason' => ''], $status['image']);
    $this->assertSame($baseline['total_checks'] + 1, $status['total_checks']);
    $this->assertSame($baseline['completed_checks'] + 1, $status['completed_checks']);
    $this->assertSame($baseline['completion_percent'], $status['completion_percent']);
  }

  public function testRoomStatusWithoutRelationsOrStorylinesOmitsDependencyCheck(): void {
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->expects($this->never())->method('dependencyGraphsForSubject');
    $storylines->expects($this->never())->method('readStoryBriefs');
    $service = $this->serviceWithStorylines($storylines);
    $draft = $this->draft(['name' => 'Guard Post']);
    $validation = ['profile' => 'editing'] + $service->validateAggregate($draft['room']);
    $baseline = $this->service()->summarizeDraftState($draft, $validation, FALSE);

    $without_relations = $service->summarizeDraftState($draft, $validation, FALSE);
    $this->assertSame($baseline, $without_relations);
    $this->assertArrayNotHasKey('dependency', $without_relations);
    $this->assertArrayNotHasKey('flow', $without_relations);
    $this->assertNotContains(
      'dependency:room:status_room',
      array_column($without_relations['validation_checks'], 'check_id'),
    );
    $this->assertNotContains(
      'flow:room:status_room',
      array_column($without_relations['validation_checks'], 'check_id'),
    );

    $draft_without_storylines = $this->draft(['description' => '']);
    $without_storylines = $this->service()->summarizeDraftState(
      $draft_without_storylines,
      ['profile' => 'editing'] + $this->service()->validateAggregate($draft_without_storylines['room']),
    );
    $this->assertArrayNotHasKey('dependency', $without_storylines);
    $this->assertArrayNotHasKey('flow', $without_storylines);
    $this->assertNotContains(
      'flow:room:status_room',
      array_column($without_storylines['validation_checks'], 'check_id'),
    );
    $this->assertSame([0, 100, 100, 100, 0], array_column($without_storylines['stages'], 'completion_percent'));
    $this->assertSame(60, $without_storylines['completion_percent']);
  }

}
