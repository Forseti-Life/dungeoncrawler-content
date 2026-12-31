<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * Tests canonical H3 reciprocity between adjacent district levels.
 *
 * @group dungeoncrawler_content
 */
final class DistrictLevelTransitionValidationTest extends UnitTestCase {

  public function testMissingLowerStairsErrorBelongsToTheLowerLevel(): void {
    [$service, $cells] = $this->service(FALSE);

    $findings = $service->transitionFindings();

    $this->assertCount(1, $findings);
    $this->assertSame('district_level_transition_path_invalid', $findings[0]['code']);
    $this->assertSame('lower-district', $findings[0]['subjects'][0]['dungeon_id']);
    $this->assertSame(-1, $findings[0]['subjects'][0]['source_level_id']);
    $this->assertStringContainsString('expected 5 canonical stairs cells', $findings[0]['message']);
  }

  public function testUndergroundStairHexesDoNotRequireConnectors(): void {
    [$service] = $this->service(TRUE);
    $this->assertSame([], $service->transitionFindings());

    [$service] = $this->service(TRUE, FALSE, FALSE);
    $this->assertSame([], $service->transitionFindings());
  }

  public function testAboveGroundStairHexesRequireConnectorsInBothDirections(): void {
    [$service] = $this->service(TRUE, FALSE, FALSE, 0);
    $findings = $service->transitionFindings();
    $this->assertCount(2, $findings);
    $this->assertSame(
      ['district_level_transition_missing'],
      array_values(array_unique(array_column($findings, 'code'))),
    );
    foreach ($findings as $finding) {
      $this->assertStringContainsString('no level-qualified connector', $finding['message']);
    }
  }

  /**
   * Adjacent lookup reads sibling payloads without re-entering validation.
   */
  public function testAdjacentDistrictsDecodeActiveSiblingWithoutValidationRecursion(): void {
    $cell = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $parent = H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION);
    $origin = H3SpatialHelper::h3CellCenter($parent);
    $draft_id = '00000002-0000-4000-8000-000000000002';
    $current = $this->dungeon('lower-district', -1, $origin, 'lower-ground', 'lower-room', 'lower-version');
    $adjacent = $this->dungeon('upper-district', 0, $origin, 'upper-ground', 'upper-room', 'upper-version');
    $row = [
      'draft_id' => $draft_id,
      'dungeon_id' => 'upper-district',
      'base_version_id' => '',
      'revision' => 1,
      'status' => 'active',
      'dungeon_payload' => json_encode($adjacent, JSON_THROW_ON_ERROR),
      'payload_hash' => hash('sha256', json_encode($adjacent, JSON_THROW_ON_ERROR)),
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 0,
      'updated_at' => 0,
      'published_version_id' => '',
    ];
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn(new class($row) {
      public function __construct(private readonly array $row) {}
      public function fields(string $table_alias, array $fields = []): static {
        return $this;
      }
      public function condition(string $field, mixed $value, ?string $operator = NULL): static {
        return $this;
      }
      public function execute(): static {
        return $this;
      }
      public function fetchAssoc(): array {
        return $this->row;
      }
    });
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $account->method('hasPermission')->willReturn(FALSE);
    $catalog = [
      ['dungeon_id' => 'lower-district', 'world_id' => 'Forseti', 'level_id' => -1, 'h3_cell' => $parent],
      ['dungeon_id' => 'upper-district', 'world_id' => 'Forseti', 'level_id' => 0, 'h3_cell' => $parent],
    ];
    $drafts = [[
      'draft_id' => $draft_id,
      'dungeon_id' => 'upper-district',
      'kind' => 'district',
      'metadata' => $adjacent['metadata'],
      'name' => 'Upper District',
    ]];
    $service = new class(
      $database,
      $account,
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
      $catalog,
      $drafts,
    ) extends DungeonEditorService {

      public function __construct(
        Connection $database,
        AccountProxyInterface $account,
        Php $uuid,
        DefinitionSchemaValidator $validator,
        CanonicalDefinitionService $definitions,
        string $schema_directory,
        private readonly array $catalog,
        private readonly array $drafts,
      ) {
        parent::__construct($database, $account, $uuid, $validator, $definitions, $schema_directory);
      }

      public function districtLocationCatalog(bool $include_all_drafts = FALSE): array {
        return $this->catalog;
      }

      public function listDrafts(?int $created_by = NULL): array {
        return $this->drafts;
      }

      public function getDraft(string $draft_id): array {
        throw new \LogicException('adjacent lookup must not call getDraft');
      }

      public function openDungeon(string $dungeon_id, bool $published_only = FALSE, ?string $expected_version_id = NULL): array {
        throw new \LogicException('adjacent lookup must not call openDungeon');
      }

      public function adjacentFor(array $dungeon): array {
        return $this->adjacentDistrictAggregates($dungeon);
      }

    };
    $result = $service->adjacentFor($current);
    $this->assertCount(1, $result);
    $this->assertSame($draft_id, $result[0]['draft_id']);
    $this->assertSame('upper-district', $result[0]['dungeon_id']);
    $this->assertSame($adjacent, $result[0]['dungeon']);
  }

  public function testStairsAndTransportObjectsBothRequireReciprocalLevelEdges(): void {
    [$service] = $this->service(TRUE);
    $this->assertSame([], $service->transitionFindings());

    [$service] = $this->service(FALSE, TRUE);
    $findings = $service->transitionFindings();
    $this->assertCount(1, $findings);
    $this->assertSame('district_level_transition_object_invalid', $findings[0]['code']);
    $this->assertSame('upper-district', $findings[0]['subjects'][0]['dungeon_id']);
    $this->assertStringContainsString('comes from placement source "object"', $findings[0]['message']);
  }

  private function service(bool $current_has_stairs, bool $adjacent_has_ladder = FALSE, bool $include_connectors = TRUE, int $current_level = -1): array {
    $cell = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $parent = H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION);
    $origin = H3SpatialHelper::h3CellCenter($parent);
    $anchor = H3SpatialHelper::latLngToH3Index(
      $origin['latitude'],
      $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $cells = [];
    $hexes = [];
    for ($q = 0; $q < DistrictTransitionRules::PATH_LENGTH; $q++) {
      $h3 = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
      $cells[] = $h3;
      $hexes[] = H3SpatialHelper::h3CellOffset($anchor, $h3);
    }
    $current_room = $this->room('lower-room', $anchor, $hexes, $current_has_stairs ? 'stairs' : 'dirt', TRUE);
    $upper_room = $this->room('upper-room', $anchor, $hexes, 'stairs');
    if ($adjacent_has_ladder) {
      $upper_room = $this->room('upper-room', $anchor, $hexes, 'dirt');
      $upper_room['placements'] = [[
        'instance_id' => '00000001-0000-4000-8000-000000000001',
        'definition_ref' => ['family' => 'item', 'definition_id' => 'ladder', 'version' => '1.0.0'],
        'anchor_hex' => $hexes[0],
        'footprint' => [['q' => 0, 'r' => 0]],
        'facing' => 0,
        'elevation_ft' => 0,
      ]];
    }
    $current = $this->dungeon('lower-district', $current_level, $origin, 'lower-ground', 'lower-room', 'lower-version');
    $adjacent = $this->dungeon('upper-district', $current_level + 1, $origin, 'upper-ground', 'upper-room', 'upper-version');
    $anchor_hex = ['q' => 2, 'r' => 0];
    $anchor_cell = $cells[DistrictTransitionRules::ANCHOR_INDEX];
    $connectors = ($current_has_stairs && $include_connectors) ? [
      DistrictTransitionRules::expectedConnector(
        'Forseti',
        'lower-district',
        'lower-room',
        $current_level,
        $anchor_cell,
        'upper-district',
        'upper-room',
        $current_level + 1,
        $anchor_cell,
        $anchor_hex,
        $anchor_hex,
      ),
      DistrictTransitionRules::expectedConnector(
        'Forseti',
        'upper-district',
        'upper-room',
        $current_level + 1,
        $anchor_cell,
        'lower-district',
        'lower-room',
        $current_level,
        $anchor_cell,
        $anchor_hex,
        $anchor_hex,
      ),
    ] : [];
    $service = new class(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
      $current,
      $adjacent,
      $connectors,
      [
        'lower-version' => $current_room,
        'upper-version' => $upper_room,
      ],
    ) extends DungeonEditorService {

      public function __construct(
        Connection $database,
        AccountProxyInterface $account,
        Php $uuid,
        DefinitionSchemaValidator $validator,
        CanonicalDefinitionService $definitions,
        string $schema_directory,
        private readonly array $current,
        private readonly array $adjacent,
        private readonly array $connectors,
        private readonly array $rooms,
      ) {
        parent::__construct($database, $account, $uuid, $validator, $definitions, $schema_directory);
      }

      public function roomVersion(string $version_id): ?array {
        return $this->rooms[$version_id] ?? NULL;
      }

      protected function adjacentDistrictAggregates(array $dungeon): array {
        return [[
          'draft_id' => 'upper-draft',
          'dungeon_id' => 'upper-district',
          'dungeon' => $this->adjacent,
        ]];
      }

      protected function levelTransitionConnectorRows(
        string $world_id,
        string $current_dungeon_id,
        string $other_dungeon_id,
        int $current_level,
        int $other_level,
      ): array {
        return $this->connectors;
      }

      public function transitionFindings(): array {
        return $this->districtLevelTransitionFindings($this->current);
      }

    };
    return [$service, $cells];
  }

  private function room(string $room_id, string $anchor, array $hexes, string $terrain, bool $lower = FALSE): array {
    return [
      'room_id' => $room_id,
      'room_type' => 'street',
      'metadata' => ['district_footprint_anchor' => $anchor],
      'hexes' => array_map(static fn(array $hex, int $index): array => $hex + [
        'terrain_type' => $terrain,
        'elevation_ft' => $terrain === 'stairs' ? ($lower ? 20 - (5 * $index) : -5 * $index) : 0,
      ], $hexes, array_keys($hexes)),
      'entry_ports' => [],
      'exit_ports' => [],
      'placements' => [],
    ];
  }

  private function dungeon(string $id, int $level, array $origin, string $placement_id, string $room_id, string $version_id): array {
    return [
      'dungeon_id' => $id,
      'kind' => 'district',
      'metadata' => [
        'world_id' => 'Forseti',
        'level_id' => $level,
        'h3_origin' => $origin,
      ],
      'room_placements' => [[
        'placement_id' => $placement_id,
        'room_id' => $room_id,
        'version_id' => $version_id,
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
      ]],
    ];
  }

}
