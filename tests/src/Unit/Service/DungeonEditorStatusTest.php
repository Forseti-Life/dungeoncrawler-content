<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\Php;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\dungeoncrawler_content\Controller\DungeonEditorController;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonAggregateException;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\ObjectImageValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Dungeon Editor findings carry a route; the status reads only saved state.
 *
 * @group dungeoncrawler_content
 */
class DungeonEditorStatusTest extends TestCase {

  private const VERSION = '00000001-0000-4000-8000-000000000001';

  public function testPageUsesSummaryOnlyDungeonCatalog(): void {
    $summary = [
      'dungeon_id' => 'district-a',
      'name' => 'District A',
      'publication_status' => 'published',
      'published_version_id' => 'version-a',
      'published_version' => '1.0.0',
      'has_active_draft' => TRUE,
    ];
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())->method('listDungeons')->willReturn([
      $summary + [
        'dungeon_payload' => str_repeat('large-payload', 1000),
        'metadata' => ['large-metadata' => str_repeat('x', 1000)],
      ],
    ]);
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('get')->willReturn('csrf-token');
    $urls = $this->createMock(UrlGeneratorInterface::class);
    $urls->method('generateFromRoute')->willReturnCallback(
      static fn(string $route, array $parameters = []): string => '/r/' . $route .
        ($parameters === [] ? '' : '/' . implode('/', $parameters)),
    );
    $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('url_generator', $urls);
    \Drupal::setContainer($container);

    try {
      $build = (new DungeonEditorController(
        $editor,
        $csrf,
        $this->createMock(CacheBackendInterface::class),
      ))->page(Request::create('/'));

      $this->assertSame([$summary], $build['#dungeons']);
      $this->assertSame(
        [$summary],
        $build['#attached']['drupalSettings']['dungeoncrawlerContent']['dungeonEditor']['dungeons'],
      );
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

  /**
   * Coordinate lookup returns the real R10 point cell and native boundaries.
   */
  public function testDistrictLocationUsesGeographicCellAndReportsHierarchy(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('districtLocationCatalog')->willReturn([]);
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );
    $response = $controller->districtLocations(Request::create('/', 'GET', [
      'latitude' => '40.0002',
      'longitude' => '-73.9',
    ]));
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertSame('8a2a13b322a7fff', $data['cell']);
    $this->assertSame('8a2a13b32217fff', $data['tactical_parent']);
    $this->assertCount(7, $data['geometry']);
    $this->assertSame($data['cell'], $data['geometry'][0]['h3_cell']);
    $this->assertSame(H3SpatialHelper::h3CellBoundary($data['cell']), $data['geometry'][0]['boundary']);
    $this->assertSame(H3SpatialHelper::h3CellCenter($data['cell']), $data['geometry'][0]['center']);
  }

  /**
   * Polar cell lookup returns native geometry and the actual neighbors.
   */
  public function testDistrictLocationReturnsPolarGeometry(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('districtLocationCatalog')->willReturn([]);
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );
    $response = $controller->districtLocations(Request::create('/', 'GET', ['cell' => '8a0326233ab7fff']));
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertSame(H3SpatialHelper::h3GridDisk($data['cell'], 1), array_column($data['geometry'], 'h3_cell'));
    $this->assertCount(6, $data['neighbors']);
  }

  public function testWorldLocationUsesRequestedResolutionAndScopesTacticalDetail(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $districts = [['dungeon_id' => 'north', 'status' => 'published', 'map_context_id' => 'world']];
    $editor->method('districtLocationCatalog')->willReturn($districts);
    $editor->expects($this->once())->method('districtTacticalDetails')
      ->with('world', $this->callback(static fn(array $cells): bool => count($cells) >= 6), $districts)
      ->willReturn(['test-cell' => [['terrain_type' => 'snow']]]);
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );
    $response = $controller->districtLocations(Request::create('/', 'GET', [
      'latitude' => '90', 'longitude' => '0', 'resolution' => '14', 'context' => 'world',
    ]));
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertSame(14, $data['resolution']);
    $this->assertSame(14, H3SpatialHelper::h3CellResolution($data['cell']));
    $this->assertSame('snow', $data['tactical_details']['test-cell'][0]['terrain_type']);
  }

  public function testWorldLocationRejectsWrongResolutionCell(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('districtLocationCatalog')->willReturn([]);
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );
    $response = $controller->districtLocations(Request::create('/', 'GET', [
      'cell' => '8a0326233ab7fff', 'resolution' => '9',
    ]));
    $this->assertSame(400, $response->getStatusCode());
    foreach (['11', '12', '13', '15'] as $resolution) {
      $response = $controller->districtLocations(Request::create('/', 'GET', ['resolution' => $resolution]));
      $this->assertSame(400, $response->getStatusCode());
    }
  }

  public function testWorldLocationGroupsDistrictsByNativeHierarchy(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('districtLocationCatalog')->willReturn([
      ['dungeon_id' => 'north', 'name' => 'North', 'map_context_id' => 'world', 'h3_cell' => '8a0326233ab7fff'],
      ['dungeon_id' => 'neighbor', 'name' => 'Neighbor', 'map_context_id' => 'world', 'h3_cell' => '8a032623314ffff'],
    ]);
    $editor->expects($this->never())->method('districtTacticalDetails');
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );
    foreach ([0, 7, 9, 10] as $resolution) {
      $response = $controller->districtLocations(Request::create('/', 'GET', [
        'latitude' => '90', 'longitude' => '0', 'resolution' => (string) $resolution,
      ]));
      $this->assertSame(200, $response->getStatusCode());
      $data = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
      $this->assertSame(H3SpatialHelper::h3CellParent('8a0326233ab7fff', $resolution), $data['district_groups'][0]['h3_cell']);
      $this->assertSame(H3SpatialHelper::h3CellParent('8a032623314ffff', $resolution), $data['district_groups'][1]['h3_cell']);
      $this->assertSame([], $data['tactical_details']);
    }
  }

  public function testWorldLocationFiltersVisibleMapByCanonicalWorldAndSignedLevel(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->method('districtLocationCatalog')->willReturn([
      ['dungeon_id' => 'underworld-lower', 'name' => 'Lower', 'status' => 'published', 'map_context_id' => 'map', 'world_id' => 'Underdark', 'level_id' => -2, 'h3_cell' => '8a0326233ab7fff'],
      ['dungeon_id' => 'underworld-baseline', 'name' => 'Baseline', 'status' => 'published', 'map_context_id' => 'map', 'world_id' => 'Underdark', 'level_id' => 0, 'h3_cell' => '8a0326233ab7fff'],
      ['dungeon_id' => 'surface', 'name' => 'Surface', 'status' => 'published', 'map_context_id' => 'map', 'world_id' => 'Forseti', 'level_id' => -2, 'h3_cell' => '8a0326233ab7fff'],
    ]);
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );

    $response = $controller->districtLocations(Request::create('/', 'GET', [
      'cell' => '8a0326233ab7fff',
      'world_id' => 'Underdark',
      'level_id' => '-2',
    ]));
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertCount(3, $data['districts']);
    $this->assertSame(['underworld-lower'], array_column($data['district_groups'], 'dungeon_id'));

    $invalid = $controller->districtLocations(Request::create('/', 'GET', [
      'cell' => '8a0326233ab7fff',
      'world_id' => 'Underdark',
    ]));
    $this->assertSame(400, $invalid->getStatusCode());
  }

  public function testWorldOverviewIncludesNonAdjacentLinkedDistrictsAndTheirNeighbors(): void {
    $editor = $this->createMock(DungeonEditorService::class);
    $near = '8a0326233ab7fff';
    $far = '8a0326206c07fff';
    $draft_cell = H3SpatialHelper::latLngToH3Index(0, 0, 10);
    $editor->method('districtLocationCatalog')->willReturn([
      ['dungeon_id' => 'near', 'name' => 'Near', 'status' => 'published', 'map_context_id' => 'world', 'h3_cell' => $near],
      ['dungeon_id' => 'far', 'name' => 'Far', 'status' => 'published', 'map_context_id' => 'world', 'h3_cell' => $far],
      ['dungeon_id' => 'far', 'name' => 'Far draft', 'status' => 'draft', 'map_context_id' => 'world', 'h3_cell' => $draft_cell],
    ]);
    $controller = new DungeonEditorController(
      $editor,
      $this->createMock(CsrfTokenGenerator::class),
      $this->createMock(CacheBackendInterface::class),
    );
    $response = $controller->districtLocations(Request::create('/', 'GET', [
      'cell' => $near, 'context' => 'world', 'overview' => 'near,far',
    ]));
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $geometry = array_column($data['geometry'], 'h3_cell');
    foreach (H3SpatialHelper::h3GridDisk($far, 1) as $cell) {
      $this->assertContains($cell, $geometry);
    }
    $this->assertNotContains($draft_cell, $geometry);
    $this->assertCount(count(array_unique($geometry)), $geometry);
  }

  /**
   * Native child positions preserve the North Pole anchor's local footprint.
   */
  public function testDistrictRelocationGeometryUsesCorrespondingChild(): void {
    $source = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $target = '8a032623314ffff';
    $geometry = H3SpatialHelper::districtRelocationGeometry($source, $target);
    $this->assertTrue($geometry['same_offsets']);
    $this->assertSame(2401, $geometry['source_count']);
    $this->assertSame(0, $geometry['source_only']);
    $this->assertSame($target, H3SpatialHelper::h3CellParent($geometry['target_anchor'], 10));
    $this->assertSame($geometry['target_anchor'], H3SpatialHelper::latLngToH3Index($geometry['target_origin']['latitude'], $geometry['target_origin']['longitude'], 14));
    $this->assertNotSame(H3SpatialHelper::h3CellCenterIndex($target, 14), $geometry['target_anchor']);
  }

  /**
   * Pentagon footprints cannot be silently treated as full hexagon footprints.
   */
  public function testDistrictRelocationGeometryRejectsDifferentFootprintSizes(): void {
    $source = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $geometry = H3SpatialHelper::districtRelocationGeometry($source, '8a0800000007fff');
    $this->assertFalse($geometry['same_offsets']);
    $this->assertSame(2401, $geometry['source_count']);
    $this->assertSame(2001, $geometry['target_count']);
    $this->assertNull($geometry['target_anchor']);
  }

  /**
   * Preview includes occupancy from drafts hidden from the current user.
   */
  public function testDistrictRelocationPreviewChecksOccupancyAcrossMapContexts(): void {
    $source_anchor = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $source_cell = H3SpatialHelper::h3CellParent($source_anchor, 10);
    $target = '8a032623314ffff';
    $source = [
      'dungeon_id' => 'north',
      'h3_cell' => $source_cell,
      'h3_anchor' => $source_anchor,
      'map_context_id' => 'world',
      'world_id' => 'Underdark',
      'level_id' => -2,
    ];
    $service = $this->createPartialMock(DungeonEditorService::class, ['districtLocationCatalog']);
    $service->method('districtLocationCatalog')->willReturnCallback(static fn(bool $all = FALSE): array => $all
      ? [$source, ['h3_cell' => $target, 'map_context_id' => 'other-map', 'world_id' => 'Underdark', 'level_id' => -2]]
      : [$source]);
    $result = $service->districtRelocationPreview('north', $source_cell, 'world', $target);
    $this->assertTrue($result['target_occupied']);
    $this->assertSame('Underdark', $result['world_id']);
    $this->assertSame(-2, $result['level_id']);
    $this->assertTrue($result['geometry']['same_offsets']);
  }

  public function testDistrictRelocationPreviewIgnoresOtherWorldAndLevelOccupants(): void {
    $source_anchor = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $source_cell = H3SpatialHelper::h3CellParent($source_anchor, 10);
    $target = '8a032623314ffff';
    $source = [
      'dungeon_id' => 'north',
      'h3_cell' => $source_cell,
      'h3_anchor' => $source_anchor,
      'map_context_id' => 'world',
      'world_id' => 'Underdark',
      'level_id' => -2,
    ];
    $service = $this->createPartialMock(DungeonEditorService::class, ['districtLocationCatalog']);
    $service->method('districtLocationCatalog')->willReturnCallback(static fn(bool $all = FALSE): array => $all
      ? [$source, [
        'h3_cell' => $target,
        'map_context_id' => 'world',
        'world_id' => 'Forseti',
        'level_id' => -2,
      ]]
      : [$source]);

    $result = $service->districtRelocationPreview('north', $source_cell, 'world', $target);
    $this->assertFalse($result['target_occupied']);
    $this->assertSame('Underdark', $result['world_id']);
    $this->assertSame(-2, $result['level_id']);
  }

  /**
   * Preview cannot inspect a source that is not in the accessible catalog.
   */
  public function testDistrictRelocationPreviewRejectsInaccessibleSource(): void {
    $service = $this->createPartialMock(DungeonEditorService::class, ['districtLocationCatalog']);
    $service->method('districtLocationCatalog')->willReturn([]);
    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('district_relocation_source_not_found');
    $service->districtRelocationPreview('north', '8a0326233ab7fff', 'world', '8a032623314ffff');
  }

  public function testDistrictHexOverridesProjectBackIntoSingleAndBatchSelections(): void {
    $room = [
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'wall', 'elevation_ft' => 0, 'lighting' => 'bright_light'],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'wall', 'elevation_ft' => 0, 'lighting' => 'dim_light'],
      ],
    ];
    $dungeon = [
      'metadata' => [
        'district_hex_overrides' => [
          'placement-1' => [
            '0:0' => ['terrain_type' => 'stone_floor'],
            '1:0' => ['terrain_type' => 'dirt', 'elevation_ft' => -3, 'lighting' => 'bright_light'],
          ],
        ],
      ],
    ];

    $projected = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::applyHexOverrides($dungeon, ['placement-1' => $room])['placement-1'];
    $this->assertSame('stone_floor', $projected['hexes'][0]['terrain_type']);
    $this->assertSame('dirt', $projected['hexes'][1]['terrain_type']);
    $this->assertSame(-3, $projected['hexes'][1]['elevation_ft']);
    $this->assertSame('bright_light', $projected['hexes'][1]['lighting']);
    $this->assertSame('wall', $room['hexes'][0]['terrain_type']);
  }

  /**
   * A service whose room-version lookups are served from memory.
   */
  private function service(
    array $rooms,
    array $districts = [],
    ?Connection $database = NULL,
    ?StorylineAuthoringDraftService $storylines = NULL,
    ?ObjectImageValidationService $imageValidation = NULL,
  ): DungeonEditorService {
    return new class(
      $database ?? $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
      $rooms,
      $districts,
      $storylines,
      $imageValidation,
    ) extends DungeonEditorService {

      public function __construct(
        Connection $database,
        AccountProxyInterface $current_user,
        UuidInterface $uuid,
        DefinitionSchemaValidator $validator,
        CanonicalDefinitionService $definitions,
        string $schema_directory,
        private readonly array $rooms,
        private readonly array $districts,
        ?StorylineAuthoringDraftService $storylines,
        ?ObjectImageValidationService $imageValidation,
      ) {
        parent::__construct($database, $current_user, $uuid, $validator, $definitions, $schema_directory, NULL, $storylines, NULL, $imageValidation);
      }

      public function roomVersion(string $version_id): ?array {
        return $this->rooms[$version_id] ?? NULL;
      }

      public function districtLocationCatalog(bool $include_all_drafts = FALSE): array {
        return $this->districts;
      }

      protected function roomPublicationStatus(string $version_id): ?array {
        $room = $this->roomVersion($version_id);
        return $room === NULL ? NULL : [
          'canonical_valid' => !array_key_exists('test_valid', $room) || $room['test_valid'] === TRUE,
          'completion_percent' => (int) ($room['test_completion'] ?? 100),
          'error_count' => !array_key_exists('test_valid', $room) || $room['test_valid'] === TRUE ? 0 : 1,
        ];
      }

    };
  }

  private function storylineService(array $briefs, array $graphs = []): StorylineAuthoringDraftService {
    $stories = $this->createMock(StorylineAuthoringDraftService::class);
    $stories->method('readStoryBriefs')->willReturn(['storylines' => $briefs]);
    $stories->method('dependencyGraphsForSubject')->willReturn($graphs);
    return $stories;
  }

  private function storylineBrief(array $room_ids, string $entrance_room): array {
    return [
      'draft_id' => self::uuid(77),
      'title' => 'Crypt story',
      'status' => 'active',
      'entrance_room' => $entrance_room,
      'rooms' => array_map(static fn(string $room_id): array => ['room_id' => $room_id], $room_ids),
    ];
  }

  private function serviceWithImage(GeneratedImageRepository $repository, array $rooms = []): DungeonEditorService {
    $validation = new ObjectImageValidationService(
      $repository,
      new ObjectImageTargetResolver($this->createMock(Connection::class)),
    );
    return $this->service($rooms, [], NULL, NULL, $validation);
  }

  private function cleanValidation(): array {
    return [
      'profile' => 'editing',
      'is_valid' => TRUE,
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ];
  }

  private function validationCheck(array $status, string $check_id): array {
    $rows = array_values(array_filter(
      $status['validation_checks'],
      static fn(array $row): bool => $row['check_id'] === $check_id,
    ));
    $this->assertCount(1, $rows, $check_id);
    return $rows[0];
  }

  private static function uuid(int $n): string {
    return sprintf('%08x-0000-4000-8000-%012x', $n, $n);
  }

  private function room(array $placements): array {
    return [
      'room_id' => 'crypt',
      'name' => 'Crypt',
      'room_type' => 'chamber',
      'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0]],
      'entry_ports' => [],
      'exit_ports' => [],
      'placements' => $placements,
    ];
  }

  private function placement(int $n, string $version_id, int $q, bool $entrance): array {
    return [
      'placement_id' => self::uuid($n),
      'room_id' => 'crypt',
      'version_id' => $version_id,
      'origin' => ['q' => $q, 'r' => 0],
      'rotation_steps' => 0,
      'label' => 'Place ' . $n,
      'is_level_entrance' => $entrance,
      'tags' => [],
    ];
  }

  private function draft(array $identity, array $placements, string $status = 'active'): array {
    return [
      'draft_id' => self::uuid(999),
      'revision' => 4,
      'status' => $status,
      'published_version_id' => NULL,
      'dungeon' => $identity + [
        'schema_version' => 'canonical-dungeon-v1',
        'dungeon_id' => 'status-fixture',
        'depth' => 1,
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
      ],
    ];
  }

  public function testBlankDistrictCanBeReviewedButNotPublished(): void {
    $service = $this->service([]);
    $draft = $this->draft([
      'name' => 'North',
      'description' => 'A blank district.',
      'theme' => 'snow',
      'kind' => 'district',
    ], []);
    $validation = $service->validateAggregate($draft, 'publication');
    $this->assertFalse($validation['is_valid']);
    $this->assertContains('dungeon_entrance_missing', array_column($validation['findings'], 'code'));
  }

  public function testDistrictCampaignStartLocationIsRequiredForPublication(): void {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchField')->willReturn('');
    $statement->method('fetchAssoc')->willReturn([]);
    $statement->method('fetchAll')->willReturn([]);
    $query = $this->createMock(SelectInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('orderBy')->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($query);
    $service = $this->service([], [], $database);
    $draft = $this->draft([
      'name' => 'North',
      'description' => 'A district.',
      'theme' => 'snow',
      'kind' => 'district',
    ], []);
    $editing = $service->validateAggregate($draft, 'editing');
    $editing_finding = array_values(array_filter(
      $editing['findings'],
      static fn(array $finding): bool => ($finding['code'] ?? '') === 'district_campaign_start_location_missing',
    ));
    $this->assertCount(1, $editing_finding);
    $this->assertSame('warning', $editing_finding[0]['severity']);
    $this->assertSame('draft_command', $editing_finding[0]['route']);
    $this->assertSame(2, $editing_finding[0]['stage']);

    $publication = $service->validateAggregate($draft, 'publication');
    $publication_finding = array_values(array_filter(
      $publication['findings'],
      static fn(array $finding): bool => ($finding['code'] ?? '') === 'district_campaign_start_location_missing',
    ));
    $this->assertCount(1, $publication_finding);
    $this->assertSame('error', $publication_finding[0]['severity']);
    $this->assertStringContainsString('Campaign start location', $publication_finding[0]['message']);

    $draft['dungeon']['metadata']['district_start_location'] = [
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_id' => 'status-fixture',
      'tactical_hex_id' => '8e2a134892cba6f',
    ];
    $configured = $service->validateAggregate($draft, 'publication');
    $this->assertNotContains('district_campaign_start_location_missing', array_column($configured['findings'], 'code'));
  }

  public function testDistrictFootprintRejectsChangedOriginOrRotation(): void {
    $room = $this->room([]);
    $room['metadata']['district_footprint_anchor'] = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $service = $this->service([self::VERSION => $room]);
    $placement = $this->placement(1, self::VERSION, 0, TRUE);
    $draft = $this->draft([
      'name' => 'North',
      'description' => 'A district at the pole.',
      'theme' => 'snow',
      'kind' => 'district',
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'test'],
        'catalog_version' => str_repeat('a', 64),
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0],
      ],
    ], [$placement]);
    $codes = array_column($service->validateAggregate($draft, 'publication')['findings'], 'code');
    $this->assertNotContains('district_footprint_origin_mismatch', $codes);
    $draft['dungeon']['metadata']['h3_origin']['latitude'] = 0.0;
    $codes = array_column($service->validateAggregate($draft, 'publication')['findings'], 'code');
    $this->assertContains('district_footprint_origin_mismatch', $codes);
    $draft['dungeon']['metadata']['h3_origin']['latitude'] = 90.0;
    $draft['dungeon']['room_placements'][0]['rotation_steps'] = 1;
    $codes = array_column($service->validateAggregate($draft, 'publication')['findings'], 'code');
    $this->assertContains('district_footprint_origin_mismatch', $codes);
  }

  /**
   * Catalogs locations in their authored context without exposing drafts.
   */
  public function testDistrictCatalogUsesAuthoredWorldAndRestrictsDrafts(): void {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(42);
    $account->method('hasPermission')->willReturn(FALSE);
    $service = new class(
      $this->createMock(Connection::class),
      $account,
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
    ) extends DungeonEditorService {
      /**
       * The requested draft owner.
       */
      public ?int $requestedAuthor = NULL;

      /**
       * {@inheritdoc}
       */
      public function listDungeons(): array {
        return [
          [
            'dungeon_id' => 'pole',
            'name' => 'Pole',
            'kind' => 'district',
            'published_version_id' => 'published',
            'metadata' => [
              'h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0],
              'map_context_id' => 'world',
              'world_id' => 'Underdark',
              'level_id' => -2,
            ],
          ],
          [
            'dungeon_id' => 'other',
            'name' => 'Dungeon',
            'kind' => 'dungeon',
            'published_version_id' => 'published',
            'metadata' => [],
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function listDrafts(?int $created_by = NULL): array {
        $this->requestedAuthor = $created_by;
        return [
          [
            'dungeon_id' => 'draft',
            'name' => 'Draft',
            'kind' => 'district',
            'status' => 'active',
            'metadata' => [
              'h3_origin' => ['latitude' => 0.0, 'longitude' => 0.0],
              'map_context_id' => 'other-world',
              'world_id' => 'Forseti',
              'level_id' => 0,
            ],
          ],
        ];
      }

    };
    $catalog = $service->districtLocationCatalog();
    $this->assertSame(42, $service->requestedAuthor);
    $this->assertCount(2, $catalog);
    $this->assertSame('world', $catalog[0]['map_context_id']);
    $this->assertSame('Underdark', $catalog[0]['world_id']);
    $this->assertSame(-2, $catalog[0]['level_id']);
    $anchor = H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14);
    $this->assertSame(H3SpatialHelper::h3CellParent($anchor, 10), $catalog[0]['h3_cell']);
    $this->assertSame('other-world', $catalog[1]['map_context_id']);
    $this->assertSame('draft', $catalog[1]['status']);
  }

  public function testDistrictWorldPlacementReportsLayerAndConflictsAcrossMapContexts(): void {
    $cell = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14), 10);
    $catalog = [
      ['dungeon_id' => 'same-layer', 'map_context_id' => 'map-a', 'world_id' => 'Underdark', 'level_id' => -2, 'h3_cell' => $cell],
      ['dungeon_id' => 'other-world', 'map_context_id' => 'map-a', 'world_id' => 'Forseti', 'level_id' => -2, 'h3_cell' => $cell],
      ['dungeon_id' => 'other-level', 'map_context_id' => 'map-a', 'world_id' => 'Underdark', 'level_id' => -1, 'h3_cell' => $cell],
      ['dungeon_id' => 'other-context', 'map_context_id' => 'map-b', 'world_id' => 'Underdark', 'level_id' => -2, 'h3_cell' => $cell],
    ];
    $service = $this->createPartialMock(DungeonEditorService::class, ['districtLocationCatalog']);
    $service->method('districtLocationCatalog')->willReturn($catalog);
    $aggregate = [
      'kind' => 'district',
      'metadata' => [
        'h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0],
        'map_context_id' => 'map-a',
        'world_id' => 'Underdark',
        'level_id' => -2,
      ],
    ];

    $placement = $service->districtWorldPlacement('candidate', $aggregate);
    $this->assertSame('map-a', $placement['map_context_id']);
    $this->assertSame('Underdark', $placement['world_id']);
    $this->assertSame(-2, $placement['level_id']);
    $this->assertSame(['same-layer', 'other-context'], $placement['conflicts']);
  }

  public function testDistrictWorldPlacementWithoutMapContextStillUsesWorldLayerIdentity(): void {
    $cell = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14), 10);
    $service = $this->createPartialMock(DungeonEditorService::class, ['districtLocationCatalog']);
    $service->method('districtLocationCatalog')->willReturn([]);
    $placement = $service->districtWorldPlacement('ungrouped', [
      'kind' => 'district',
      'metadata' => [
        'h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0],
        'world_id' => 'Underdark',
        'level_id' => -2,
      ],
    ]);

    $this->assertSame($cell, $placement['h3_cell']);
    $this->assertNull($placement['map_context_id']);
    $this->assertTrue($placement['placed']);
    $this->assertTrue($placement['canonical_mapping']);
  }

  /**
   * A district is anchored by an R10 cell, not a tactical cell.
   */
  public function testLocatedDistrictRejectsNonDistrictResolution(): void {
    $service = $this->service([]);
    $cell = H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('district_location_invalid');
    $service->createLocatedDistrictDraft($cell, 'world', 'District');
  }

  public function testDistrictStarterUsesWallAtEveryLevel(): void {
    $this->assertSame([
      'terrain_type' => 'wall',
      'description' => 'A new district starter with every tactical hex set as wall. The footprint is intentionally empty and contains no occupants or structures, ready for authored placement.',
    ], DungeonEditorService::districtStarterProfile(0));
    $this->assertSame([
      'terrain_type' => 'wall',
      'description' => 'A new district starter with every tactical hex set as wall. The footprint is intentionally empty and contains no occupants or structures, ready for authored placement.',
    ], DungeonEditorService::districtStarterProfile(-1));
  }

  public function testDistrictNextActionDifferentiatesCompileAndPublishFindings(): void {
    $this->assertSame([
      'Move or resize the placed rooms so every hex stays inside the district R10 cell, then revalidate.',
    ], DungeonEditorService::recommendNextAuthoringAction([
      'status' => 'active',
      'missing_content' => [],
      'error_count' => 1,
      'findings' => [[
        'severity' => 'error',
        'code' => 'district_surface_compile_failed',
      ]],
    ]));
    $this->assertSame([
      'After compile and room-validation findings are clear, publish this district draft to update the campaign surface.',
    ], DungeonEditorService::recommendNextAuthoringAction([
      'status' => 'active',
      'missing_content' => [],
      'error_count' => 1,
      'findings' => [[
        'severity' => 'error',
        'code' => 'district_surface_not_published',
      ]],
    ]));
  }

  public function testAdjoiningDistrictPrefersExactContextThenCanonicalTuple(): void {
    $origin = ['latitude' => 90.0, 'longitude' => 0.0];
    $anchor = H3SpatialHelper::latLngToH3Index(90.0, 0.0, H3SpatialHelper::TACTICAL_RESOLUTION);
    $cell = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
    $service = $this->service([], [
      [
        'dungeon_id' => 'wrong-context',
        'name' => 'Wrong context',
        'status' => 'published',
        'world_id' => 'Forseti',
        'level_id' => -2,
        'map_context_id' => 'other-context',
        'h3_cell' => $cell,
      ],
      [
        'dungeon_id' => 'exact-context',
        'name' => 'Exact context',
        'status' => 'published',
        'world_id' => 'Forseti',
        'level_id' => -2,
        'map_context_id' => 'absalom',
        'h3_cell' => $cell,
      ],
    ]);
    $rows = $service->adjoiningDistricts([
      'dungeon_id' => 'source',
      'kind' => 'district',
      'metadata' => [
        'h3_origin' => $origin,
        'world_id' => 'Forseti',
        'level_id' => -1,
        'map_context_id' => 'absalom',
      ],
    ]);
    $lower = array_values(array_filter(
      $rows,
      static fn(array $row): bool => ($row['relationship'] ?? '') === 'level'
        && ($row['level_id'] ?? NULL) === -2,
    ));
    $this->assertCount(1, $lower);
    $this->assertTrue($lower[0]['exists']);
    $this->assertSame('exact-context', $lower[0]['dungeon_id']);
    $fallback = $this->service([], [
      [
        'dungeon_id' => 'generated-canonical',
        'name' => 'Forest district',
        'status' => 'published',
        'world_id' => 'Forseti',
        'level_id' => -2,
        'map_context_id' => 'generated-1559',
        'h3_cell' => $cell,
      ],
    ]);
    $fallback_lower = array_values(array_filter(
      $fallback->adjoiningDistricts([
        'dungeon_id' => 'source',
        'kind' => 'district',
        'metadata' => [
          'h3_origin' => $origin,
          'world_id' => 'Forseti',
          'level_id' => -1,
          'map_context_id' => 'absalom',
        ],
      ]),
      static fn(array $row): bool => ($row['relationship'] ?? '') === 'level'
        && ($row['level_id'] ?? NULL) === -2,
    ));
    $this->assertSame('generated-canonical', $fallback_lower[0]['dungeon_id']);
    $this->assertSame('Forest district', $fallback_lower[0]['name']);
    $this->assertSame('generated-1559', $fallback_lower[0]['map_context_id']);
    $border_directions = array_values(array_unique(array_column(array_values(array_filter(
      $rows,
      static fn(array $row): bool => ($row['relationship'] ?? '') === 'border',
    )), 'direction')));
    sort($border_directions);
    $this->assertSame(['N', 'NE', 'NW', 'S', 'SE', 'SW'], $border_directions);
  }

  public function testLocatedDistrictEndpointPassesCanonicalLayerIdentity(): void {
    $cell = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14), 10);
    $editor = $this->createMock(DungeonEditorService::class);
    $editor->expects($this->once())
      ->method('createLocatedDistrictDraft')
      ->with($cell, 'map-a', 'District', 'Underdark', -3)
      ->willReturn(['dungeon' => ['dungeon_id' => 'district']]);
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('validate')->willReturn(TRUE);
    $controller = new DungeonEditorController($editor, $csrf, $this->createMock(CacheBackendInterface::class));
    $request = Request::create(
      '/',
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'valid'],
      json_encode([
        'kind' => 'district',
        'h3_cell' => $cell,
        'map_context_id' => 'map-a',
        'world_id' => 'Underdark',
        'level_id' => -3,
        'name' => 'District',
      ], JSON_THROW_ON_ERROR),
    );

    $response = $controller->createDraft($request);
    $this->assertSame(201, $response->getStatusCode());
  }

  /**
   * A cell is occupied only within the same map context, world and level.
   */
  public function testLocatedDistrictOccupancyIsScopedByContextWorldAndLevel(): void {
    $cell = H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(90.0, 0.0, 14), 10);
    $service = new class(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
      $cell,
    ) extends DungeonEditorService {

      /**
       * Creates the catalog fixture.
       */
      public function __construct(Connection $db, AccountProxyInterface $user, UuidInterface $uuid, DefinitionSchemaValidator $validator, CanonicalDefinitionService $definitions, string $schemas, private readonly string $cell) {
        parent::__construct($db, $user, $uuid, $validator, $definitions, $schemas);
      }

      /**
       * {@inheritdoc}
       */
      public function districtLocationCatalog(bool $include_all_drafts = FALSE): array {
        return [[
          'h3_cell' => $this->cell,
          'map_context_id' => 'world',
          'world_id' => 'Forseti',
          'level_id' => 0,
        ]];
      }

      /**
       * {@inheritdoc}
       */
      public function createDistrictDraft(
        ?array $origin = NULL,
        ?string $map_context_id = NULL,
        string $name = 'Untitled District',
        string $world_id = self::DEFAULT_DISTRICT_WORLD_ID,
        int $level_id = 0,
      ): array {
        return [
          'origin' => $origin,
          'context' => $map_context_id,
          'name' => $name,
          'world_id' => $world_id,
          'level_id' => $level_id,
        ];
      }

    };
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->exactly(4))->method('acquire')->willReturn(TRUE);
    $lock->expects($this->exactly(4))->method('release');
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('lock', $lock);
    \Drupal::setContainer($container);
    try {
      try {
        $service->createLocatedDistrictDraft($cell, 'world', 'Duplicate');
        $this->fail('An occupied canonical world-layer cell must be rejected.');
      }
      catch (\DomainException $error) {
        $this->assertSame('district_location_occupied', $error->getMessage());
      }
      $other_world = $service->createLocatedDistrictDraft($cell, 'world', 'Other World', 'OtherWorld', 0);
      $other_level = $service->createLocatedDistrictDraft($cell, 'world', 'Other Level', 'Forseti', -1);
      $this->assertSame('OtherWorld', $other_world['world_id']);
      $this->assertSame(0, $other_world['level_id']);
      $this->assertSame('Forseti', $other_level['world_id']);
      $this->assertSame(-1, $other_level['level_id']);
      try {
        $service->createLocatedDistrictDraft($cell, 'other-world', 'Other Context');
        $this->fail('Changing map context must not bypass canonical world-layer cell uniqueness.');
      }
      catch (\DomainException $error) {
        $this->assertSame('district_location_occupied', $error->getMessage());
      }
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

  public function testBulkMoveSwapsPlacementsWithoutChangingTheirIdentity(): void {
    $service = $this->service([self::VERSION => $this->room([])]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
      $this->placement(2, self::VERSION, 5, FALSE),
    ]);
    $mutate = new \ReflectionMethod(DungeonEditorService::class, 'mutate');
    $result = $mutate->invoke($service, $draft['dungeon'], 'move_room_placements', [
      'moves' => [
        ['placement_id' => self::uuid(1), 'origin' => ['q' => 5, 'r' => 0]],
        ['placement_id' => self::uuid(2), 'origin' => ['q' => 0, 'r' => 0]],
      ],
    ], $draft['draft_id']);
    $placements = $result['dungeon']['room_placements'];
    $this->assertSame([5, 0], array_column(array_column($placements, 'origin'), 'q'));
    $this->assertSame([self::uuid(1), self::uuid(2)], array_column($placements, 'placement_id'));
    $this->assertNotContains('placement_overlap', array_column($service->validateAggregate([
      'draft_id' => $draft['draft_id'], 'revision' => 5, 'dungeon' => $result['dungeon'],
    ])['findings'], 'code'));
  }

  public function testDistrictFootprintRoomIsAnUnderlayNotACompetingPlacement(): void {
    $method = new \ReflectionMethod(DungeonEditorService::class, 'isDistrictGroundRoom');
    $this->assertTrue($method->invoke(NULL, [
      'room_type' => 'street',
      'metadata' => [],
    ]));
    $this->assertTrue($method->invoke(NULL, [
      'room_type' => 'entrance',
      'metadata' => ['district_footprint_anchor' => '8e2a134892c8007'],
    ]));
    $this->assertFalse($method->invoke(NULL, [
      'room_type' => 'chamber',
      'metadata' => [],
    ]));
  }

  public function testBulkMoveRejectsDuplicatePlacementIds(): void {
    $service = $this->service([self::VERSION => $this->room([])]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ]);
    $move = ['placement_id' => self::uuid(1), 'origin' => ['q' => 5, 'r' => 0]];
    $this->expectExceptionMessage('placement_move_duplicate');
    (new \ReflectionMethod(DungeonEditorService::class, 'mutate'))->invoke(
      $service, $draft['dungeon'], 'move_room_placements', ['moves' => [$move, $move]], $draft['draft_id'],
    );
  }

  public function testEveryFindingCarriesCodeSeverityMessageAndRoute(): void {
    $service = $this->service([self::VERSION => $this->room([])]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, FALSE),
      $this->placement(2, self::VERSION, 0, FALSE),
      $this->placement(3, self::uuid(77), 5, FALSE),
    ]);

    $validation = $service->validateAggregate($draft);

    $routes = [];
    foreach ($validation['findings'] as $finding) {
      $this->assertContains($finding['severity'], ['error', 'warning', 'info']);
      $this->assertNotSame('', $finding['message']);
      $this->assertSame(DungeonEditorService::FINDING_ROUTES[$finding['code']], $finding['route']);
      $routes[$finding['code']] = $finding['route'];
    }
    $this->assertSame([
      'placement_version_unresolved' => 'room_editor',
      'placement_overlap' => 'draft_command',
      'dungeon_entrance_missing' => 'draft_command',
    ], $routes);
    $this->assertSame(['error' => 2, 'warning' => 1, 'info' => 0], $validation['counts']);
  }

  /**
   * A published room version must belong to the placement's named room.
   */
  public function testPlacementWithWrongRoomVersionFailsValidation(): void {
    $service = $this->service([self::VERSION => $this->room([])]);
    $placement = $this->placement(1, self::VERSION, 0, TRUE);
    $placement['room_id'] = 'another-room';
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [$placement]);
    $validation = $service->validateAggregate($draft, 'publication');
    $this->assertFalse($validation['is_valid']);
    $finding = array_values(array_filter($validation['findings'], static fn(array $item): bool => $item['code'] === 'placement_version_unresolved'));
    $this->assertCount(1, $finding);
    $this->assertStringContainsString('different room', $finding[0]['message']);
  }

  public function testDistrictPublicationRequiresCanonicalH3Identity(): void {
    $method = new \ReflectionMethod(
      DungeonEditorService::class,
      'assertDistrictPublicationIdentity'
    );
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('district_h3_identity_invalid');
    $method->invoke($this->service([]), [
      'kind' => 'district',
      'metadata' => ['map_context_id' => 'northpole'],
    ]);
  }

  public function testDistrictCatalogPrefersPublishedIdentityColumnsOverPayloadMetadata(): void {
    $service = new class(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
    ) extends DungeonEditorService {

      public function listDungeons(): array {
        return [
          [
            'dungeon_id' => 'canonicalized',
            'name' => 'Canonicalized',
            'kind' => 'district',
            'published_version_id' => 'published',
            'world_id' => 'Forseti',
            'level_id' => 3,
            'district_h3' => '8a2a1340a9b7fff',
            'h3_resolution' => 10,
            'metadata' => [
              'h3_origin' => ['latitude' => 90.0, 'longitude' => 0.0],
              'map_context_id' => 'world',
              'world_id' => 'LegacyWorld',
              'level_id' => 99,
            ],
          ],
        ];
      }

      public function listDrafts(?int $created_by = NULL): array {
        return [];
      }

    };
    $catalog = $service->districtLocationCatalog();
    $this->assertCount(1, $catalog);
    $this->assertSame('Forseti', $catalog[0]['world_id']);
    $this->assertSame(3, $catalog[0]['level_id']);
    $this->assertSame('8a2a1340a9b7fff', $catalog[0]['h3_cell']);
  }

  public function testDistrictPublicationIdentityDerivesCanonicalColumns(): void {
    $method = new \ReflectionMethod(DungeonEditorService::class, 'districtPublicationIdentity');
    $identity = $method->invoke($this->service([]), [
      'kind' => 'district',
      'metadata' => [
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_origin' => ['latitude' => 40.0, 'longitude' => -75.0],
      ],
    ]);
    $expected = strtolower(H3SpatialHelper::h3CellParent(H3SpatialHelper::latLngToH3Index(40.0, -75.0, 14), 10));
    $this->assertSame([
      'world_id' => 'Forseti',
      'level_id' => 0,
      'district_h3' => $expected,
      'h3_resolution' => 10,
    ], $identity);
  }

  public function testStorylineEntranceCanDifferFromDungeonDefaultButMustBePlaced(): void {
    $stories = $this->createMock(StorylineAuthoringDraftService::class);
    $stories->method('readStoryBriefs')->willReturn(['storylines' => [
      ['draft_id' => 'same', 'title' => 'Default', 'entrance_room' => 'tavern', 'rooms' => []],
      ['draft_id' => 'other', 'title' => 'Street story', 'entrance_room' => 'street', 'rooms' => []],
      ['draft_id' => 'missing', 'title' => 'Missing entrance', 'entrance_room' => 'gate', 'rooms' => []],
      ['draft_id' => 'listed', 'title' => 'Missing listed room', 'entrance_room' => 'tower', 'rooms' => [['room_id' => 'tower'], ['room_id' => 'tower']]],
    ]]);
    $service = new DungeonEditorService(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      NULL,
      NULL,
      $stories,
    );
    $dungeon = ['dungeon_id' => 'city', 'room_placements' => [
      ['room_id' => 'tavern', 'is_level_entrance' => TRUE],
      ['room_id' => 'street', 'is_level_entrance' => FALSE],
    ]];
    $findings = (new \ReflectionMethod(DungeonEditorService::class, 'storyFindings'))->invoke($service, $dungeon);
    $this->assertSame(
      ['story_entrance_differs', 'story_entrance_not_placed', 'story_room_not_placed'],
      array_column($findings, 'code'),
    );
    $this->assertSame(['info', 'warning', 'warning'], array_column($findings, 'severity'));
    $this->assertStringContainsString('campaigns started from this dungeon use the default entrance', $findings[0]['message']);
    $this->assertSame('draft_command', $findings[1]['route']);
    $this->assertStringContainsString('puts 1 room(s) in this dungeon that are not placed: tower.', $findings[2]['message']);
  }

  public function testLoadProgressCountsActualHexesAcrossRoomPlacements(): void {
    $room = $this->room([]);
    $room['hexes'][] = ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0];
    $service = $this->service([self::VERSION => $room]);
    $events = [];
    $service->setLoadProgressCallback(static function (array $progress) use (&$events): void {
      $events[] = $progress;
    });
    $geometry = new \ReflectionMethod(DungeonEditorService::class, 'levelGeometry');
    $geometry->invoke($service, ['room_placements' => [
      $this->placement(1, self::VERSION, 0, TRUE),
      $this->placement(2, self::VERSION, 5, FALSE),
      $this->placement(3, self::uuid(77), 10, FALSE),
    ]]);
    $this->assertSame(['phase' => 'validating', 'completed' => 0, 'total' => 4, 'rooms' => 3], $events[0]);
    $this->assertSame(['phase' => 'validating', 'completed' => 4, 'total' => 4, 'rooms' => 3], end($events));
  }

  private function districtDraft(string $kind, string $street_type = 'street', bool $on_street = TRUE): array {
    $hex = static fn(int $q): array => ['q' => $q, 'r' => 0, 'terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0];
    $street = ['room_id' => 'street', 'name' => 'Street', 'room_type' => $street_type, 'metadata' => [],
      'hexes' => [$hex(0), $hex(1), $hex(2)], 'entry_ports' => [],
      'exit_ports' => []];
    $house = ['room_id' => 'house', 'name' => 'House', 'room_type' => 'chamber', 'metadata' => [],
      'hexes' => [$hex(0), $hex(1)], 'exit_ports' => [],
      'entry_ports' => [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3]]];
    $v_street = self::uuid(101);
    $v_house = self::uuid(102);
    $service = $this->service([$v_street => $street, $v_house => $house]);
    $placements = [
      ['room_id' => 'street', 'version_id' => $v_street, 'origin' => ['q' => 0, 'r' => 0]] + $this->placement(1, $v_street, 0, TRUE),
      ['origin' => ['q' => $on_street ? 2 : 4, 'r' => 0], 'room_id' => 'house'] + $this->placement(2, $v_house, 2, FALSE),
    ];
    $draft = $this->draft(['name' => 'Town', 'description' => 'A town.', 'theme' => 'town', 'kind' => $kind], $placements);
    $draft['dungeon']['room_placements'][1]['origin'] = ['q' => $on_street ? 2 : 4, 'r' => 0];
    return [$service, $draft];
  }

  public function testBuildingEntryOnAStreetHexIsTheWayIn(): void {
    [$service, $draft] = $this->districtDraft('district');
    $codes = array_column($service->validateAggregate($draft, 'editing', 'command')['findings'], 'code');
    $this->assertNotContains('placement_overlap', $codes);
    $this->assertNotContains('district_building_no_street_access', $codes);
    $this->assertNotContains('placement_unreachable', $codes);
    $this->assertNotContains('district_street_background_missing', $codes);
    $this->assertNotContains('district_building_near_street_edge', $codes);
    $this->assertNotContains('generated_image_missing', $codes);

    [$service, $draft] = $this->districtDraft('district', 'street', FALSE);
    $found = array_values(array_filter($service->validateAggregate($draft, 'editing', 'command')['findings'], static fn(array $f): bool => $f['code'] === 'district_building_no_street_access'));
    $this->assertSame('warning', $found[0]['severity'], 'a moved building is never rejected');
  }

  public function testDistrictInfillValidationChecksWholeFootprintAndRoutes(): void {
    $street = $this->room([]);
    $street['room_id'] = 'street';
    $street['room_type'] = 'street';
    $street['metadata'] = [];
    $street['hexes'] = [];
    for ($q = 0; $q <= 6; $q++) {
      $street['hexes'][] = ['q' => $q, 'r' => 0, 'terrain_type' => 'stone_floor', 'lighting' => 'bright_light', 'elevation_ft' => 0];
    }
    $street['placements'] = [[
      'instance_id' => self::uuid(500),
      'definition_ref' => ['family' => 'obstacle'],
      'anchor_hex' => ['q' => 1, 'r' => 0],
      'facing' => 0,
      'footprint' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]],
    ]];
    $house = $this->room([]);
    $house['entry_ports'] = [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 3]];
    $street_version = self::uuid(101);
    $house_version = self::uuid(102);
    $placements = [
      ['room_id' => 'street'] + $this->placement(1, $street_version, 0, TRUE),
      $this->placement(2, $house_version, 5, FALSE),
    ];
    $draft = $this->draft(['name' => 'Town', 'description' => 'A town.', 'theme' => 'town', 'kind' => 'district'], $placements);
    $service = $this->service([$street_version => $street, $house_version => $house]);
    $codes = array_column($service->validateAggregate($draft, 'publication')['findings'], 'code');
    $this->assertContains('district_infill_disconnected', $codes);
    $this->assertNotContains('district_infill_port_blocked', $codes);

    $street['placements'][0]['anchor_hex']['q'] = 4;
    $service = $this->service([$street_version => $street, $house_version => $house]);
    $codes = array_column($service->validateAggregate($draft, 'publication')['findings'], 'code');
    $this->assertContains('district_infill_overlap', $codes);
    $this->assertContains('district_infill_port_blocked', $codes);
  }

  public function testInspectDistrictNamesTheBrokenDataPoints(): void {
    [$service, $draft] = $this->districtDraft('district');
    $report = $service->inspectDistrict($draft);
    $this->assertSame([], $report['overlapping_hexes'], 'a building overlays the street');
    $this->assertSame([], $report['buildings_without_street_access']);

    [$service, $draft] = $this->districtDraft('district', 'street', FALSE);
    $report = $service->inspectDistrict($draft);
    $this->assertSame('no_entry_port_on_the_street', $report['buildings_without_street_access'][0]['problem']);
  }

  public function testDistrictWithoutStreetUsesNormalConnectivity(): void {
    [$service, $draft] = $this->districtDraft('district', 'chamber');
    $codes = array_column($service->validateAggregate($draft, 'publication')['findings'], 'code');
    $this->assertNotContains('district_street_missing', $codes);
    $this->assertNotContains('district_building_no_street_access', $codes);
    $this->assertContains('placement_unreachable', $codes);
    $this->assertSame([], $service->inspectDistrict($draft)['buildings_without_street_access']);
  }

  public function testNestedDistrictReachabilityFollowsEntriesAndExplicitDirection(): void {
    $street = $this->room([]);
    $street['room_id'] = 'street';
    $street['room_type'] = 'street';
    $street['hexes'][] = ['q' => 1, 'r' => 0];
    $street['hexes'][] = ['q' => 2, 'r' => 0];
    $outer = $this->room([]);
    $outer['room_id'] = 'outer';
    $outer['hexes'][] = ['q' => 1, 'r' => 0];
    $outer['entry_ports'] = [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0]];
    $outer['exit_ports'] = [['port_id' => 'out', 'hex' => ['q' => 1, 'r' => 0], 'edge' => 0]];
    $inner = $this->room([]);
    $inner['room_id'] = 'inner';
    $inner['entry_ports'] = [['port_id' => 'in', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0]];
    $placements = [
      ['room_id' => 'street'] + $this->placement(1, self::uuid(101), 0, TRUE),
      ['room_id' => 'outer'] + $this->placement(2, self::uuid(102), 0, FALSE),
      ['room_id' => 'inner'] + $this->placement(3, self::uuid(103), 0, FALSE),
    ];
    $draft = $this->draft(['name' => 'Town', 'description' => 'A town.', 'theme' => 'town', 'kind' => 'district'], $placements);
    $service = $this->service([self::uuid(101) => $street, self::uuid(102) => $outer, self::uuid(103) => $inner]);
    $codes = array_column($service->validateAggregate($draft)['findings'], 'code');
    $this->assertNotContains('placement_unreachable', $codes);
    $this->assertNotContains('district_building_no_street_access', $codes);
    $this->assertSame([], $service->inspectDistrict($draft)['buildings_without_street_access']);

    $inner_without_entry = $inner;
    $inner_without_entry['entry_ports'] = [];
    $without_entry = $this->service([self::uuid(101) => $street, self::uuid(102) => $outer, self::uuid(103) => $inner_without_entry]);
    $codes = array_column($without_entry->validateAggregate($draft)['findings'], 'code');
    $this->assertContains('placement_unreachable', $codes);

    $draft['dungeon']['room_placements'][0]['is_level_entrance'] = FALSE;
    $draft['dungeon']['room_placements'][2]['is_level_entrance'] = TRUE;
    $draft['dungeon']['port_links'][] = [
      'link_id' => self::uuid(200),
      'from' => ['placement_id' => self::uuid(2), 'port_id' => 'out'],
      'to' => ['placement_id' => self::uuid(3), 'port_id' => 'in'],
      'kind' => 'door', 'direction' => 'one_way', 'default_state' => 'locked',
      'travel_cost' => 0, 'requirements' => [], 'description' => '', 'tags' => [],
    ];
    $unreachable = array_values(array_filter(
      $service->validateAggregate($draft)['findings'],
      static fn(array $finding): bool => $finding['code'] === 'placement_unreachable',
    ));
    $this->assertCount(2, $unreachable);
  }

  public function testEveryContractCodeHasADeclaredRouteAndAnUndeclaredCodeThrows(): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/dungeon_editor_validation_result.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($schema['definitions']['finding']['properties']['code']['enum'] as $code) {
      $this->assertContains(DungeonEditorService::routeFor($code), $schema['definitions']['finding']['properties']['route']['enum']);
    }

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('dungeon_finding_route_undeclared:rule_nobody_declared');
    DungeonEditorService::routeFor('rule_nobody_declared');
  }

  public function testEveryContractCodeHasADeclaredAuthoringStage(): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/dungeon_editor_validation_result.schema.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $stage_schema = $schema['definitions']['finding']['properties']['stage'];
    foreach ($schema['definitions']['finding']['properties']['code']['enum'] as $code) {
      $stage = DungeonEditorService::stageFor($code);
      $this->assertGreaterThanOrEqual($stage_schema['minimum'], $stage, $code);
      $this->assertLessThanOrEqual(5, $stage, $code);
      $this->assertLessThanOrEqual($stage_schema['maximum'], $stage, $code);
    }
    $this->assertSame(2, DungeonEditorService::stageFor('district_street_missing'));
    $this->assertSame(2, DungeonEditorService::stageFor('district_building_no_street_access'));
    $this->assertSame(2, DungeonEditorService::stageFor('district_r10_shape_mismatch'));
    $this->assertSame(3, DungeonEditorService::stageFor('district_level_transition_missing'));
    $this->assertSame(3, DungeonEditorService::stageFor('district_level_transition_endpoint_missing'));
    $this->assertSame(5, DungeonEditorService::stageFor('district_surface_not_published'));

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('dungeon_finding_stage_undeclared:rule_nobody_declared');
    DungeonEditorService::stageFor('rule_nobody_declared');
  }

  public function testStatusOfANewLevelStartsAtIdentity(): void {
    $service = $this->service([]);
    $draft = $this->draft(['name' => 'Untitled Dungeon', 'description' => 'A new canonical dungeon level.', 'theme' => 'unthemed'], []);

    $status = $service->summarizeDraftState($draft, $service->validateAggregate($draft));

    $this->assertSame('dungeon-draft-status-v1', $status['schema_version']);
    $this->assertSame(4, $status['revision']);
    $this->assertSame(1, $status['current_stage']);
    $this->assertSame(1, $status['completed_checks']);
    $this->assertSame(11, $status['total_checks']);
    $this->assertSame([
      'Dungeon name',
      'Dungeon description',
      'Dungeon theme',
      'At least one room placed',
      'Every placed room uses a published room version',
      'Exactly one level entrance',
      'Every room can be reached from the entrance',
      'Every exit is linked',
      'At least one placed room has contents',
    ], $status['missing_content']);
    $this->assertSame([0, 0, 0, 0, 0, 50], array_column($status['stages'], 'completion_percent'));
    $this->assertSame(8, $status['completion_percent']);
    $this->assertSame(0, $status['room_completion_percent']);
    $this->assertSame(8, $status['own_completion_percent']);
    $this->assertFalse($status['completion_capped_by_rooms']);
    $this->assertSame(['Choose a name for this dungeon.'], $status['next_steps']);
  }

  public function testIncompleteChecksAreListedUnderTheirStage(): void {
    $service = $this->service([]);
    $draft = $this->draft(['name' => 'Cinder Vault', 'description' => 'A scorched vault.', 'theme' => 'unthemed'], []);

    $status = $service->summarizeDraftState($draft, $service->validateAggregate($draft));

    $identity = $status['stages'][0];
    $this->assertSame(2, $identity['complete_checks']);
    $this->assertSame(3, $identity['total_checks']);
    $this->assertSame([
      ['id' => 'identity_theme', 'label' => 'Dungeon theme', 'detail' => 'currently "unthemed"', 'field' => 'theme'],
    ], $identity['incomplete_checks']);
    $this->assertSame(0, $status['error_count']);
    $this->assertSame(0, $status['warning_count']);
    $this->assertContains('At least one room placed', array_column($status['stages'][1]['incomplete_checks'], 'label'));
    $this->assertSame([], $status['stages'][4]['incomplete_checks']);
  }

  public function testDistrictStatusListsBorderAndVerticalNeighbors(): void {
    $origin = ['latitude' => 0.0, 'longitude' => 0.0];
    $anchor = H3SpatialHelper::latLngToH3Index(
      $origin['latitude'],
      $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $cell = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
    $neighbors = array_values(array_filter(
      H3SpatialHelper::h3GridDisk($cell, 1),
      static fn(string $neighbor): bool => $neighbor !== $cell,
    ));
    $service = $this->service([], [
      [
        'dungeon_id' => 'east',
        'name' => 'East District',
        'status' => 'draft',
        'map_context_id' => 'absalom',
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_cell' => $neighbors[0],
      ],
      [
        'dungeon_id' => 'below',
        'name' => 'Below District',
        'status' => 'published',
        'map_context_id' => 'absalom',
        'world_id' => 'Forseti',
        'level_id' => -1,
        'h3_cell' => $cell,
      ],
    ]);
    $draft = $this->draft([
      'name' => 'Center',
      'description' => 'The center district.',
      'theme' => 'city',
      'kind' => 'district',
    ], []);
    $draft['dungeon']['metadata']['h3_origin'] = $origin;
    $draft['dungeon']['metadata']['map_context_id'] = 'absalom';

    $status = $service->summarizeDraftState($draft, [
      'profile' => 'editing',
      'is_valid' => TRUE,
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);

    $this->assertCount(count($neighbors) + 2, $status['adjoining_districts']);
    $border = array_values(array_filter(
      $status['adjoining_districts'],
      static fn(array $row): bool => $row['h3_cell'] === $neighbors[0] && $row['level_id'] === 0,
    ))[0];
    $below = array_values(array_filter(
      $status['adjoining_districts'],
      static fn(array $row): bool => $row['h3_cell'] === $cell && $row['level_id'] === -1,
    ))[0];
    $above = array_values(array_filter(
      $status['adjoining_districts'],
      static fn(array $row): bool => $row['h3_cell'] === $cell && $row['level_id'] === 1,
    ))[0];
    $this->assertSame('east', $border['dungeon_id']);
    $this->assertTrue($border['exists']);
    $this->assertSame('below', $below['dungeon_id']);
    $this->assertTrue($below['exists']);
    $this->assertNull($above['dungeon_id']);
    $this->assertFalse($above['exists']);
    $this->assertSame('missing', $above['status']);
  }

  public function testStatusOfABuiltLevelReachesPublication(): void {
    $object = ['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']];
    $service = $this->service([self::VERSION => $this->room([$object])]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ]);

    $status = $service->summarizeDraftState($draft, $service->validateAggregate($draft));

    $this->assertSame([], $status['missing_content']);
    $this->assertSame(6, $status['current_stage']);
    $this->assertSame(92, $status['completion_percent']);
    $this->assertSame(100, $status['room_completion_percent']);
    $this->assertSame(92, $status['own_completion_percent']);
    $this->assertFalse($status['completion_capped_by_rooms']);
    $this->assertSame(12, $status['completed_checks']);
    $this->assertSame([], $status['stages'][0]['incomplete_checks']);
    $this->assertSame(1, $status['counts']['rooms_with_encounter']);
    $this->assertSame(0, $status['error_count']);
    $this->assertSame(['Review the dungeon and check its publication readiness.'], $status['next_steps']);
  }

  public function testDistrictDependencyPassesWhenStorylineGraphResolves(): void {
    $stories = $this->createMock(StorylineAuthoringDraftService::class);
    $stories->method('readStoryBriefs')->willReturn(['storylines' => []]);
    $stories->expects($this->once())
      ->method('dependencyGraphsForSubject')
      ->with('district', 'status-fixture')
      ->willReturn([[
        'draft_id' => self::uuid(77),
        'graph' => [
          'edges' => [[
            'from_type' => 'district',
            'from_id' => 'status-fixture',
            'relation' => 'entrance_room',
            'to_type' => 'room',
            'to_id' => 'crypt',
            'path' => 'objects.dungeons.generation_specs.status-fixture.entrance_room',
            'resolved' => TRUE,
          ]],
          'findings' => [],
        ],
      ]]);
    $object = [
      'definition_ref' => [
        'family' => 'actor',
        'definition_id' => 'skeleton',
        'version' => '1.0.0',
      ],
    ];
    $service = $this->service(
      [self::VERSION => $this->room([$object])],
      [],
      NULL,
      $stories,
    );
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame([
      'state' => 'pass',
      'counts' => ['references_checked' => 1, 'unresolved' => 0, 'findings' => 0],
    ], $status['dependency']);
    $row = $this->validationCheck($status, 'dependency:district:status-fixture');
    $this->assertSame('dependency', $row['check_type']);
    $this->assertSame('Dependency links resolve', $row['label']);
    $this->assertSame('pass', $row['state']);
    $this->assertTrue($row['applicable']);
    $this->assertFalse($row['blocks_publish']);
    $this->assertTrue($row['counts_toward_completion']);
    $this->assertSame('dependency_graph', $row['source']);
    $this->assertSame(1, $row['evidence']['references_checked']);
    $this->assertSame(0, $row['evidence']['unresolved']);
    $this->assertSame(13, $status['completed_checks']);
    $this->assertSame(13, $status['total_checks']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
    $this->assertSame(3, $status['stages'][1]['total_checks']);
    $this->assertSame(3, $status['stages'][1]['complete_checks']);
    $this->assertSame(100, $status['stages'][1]['completion_percent']);
  }

  public function testDistrictDependencyFailsOnDanglingEntranceRoom(): void {
    $stories = $this->createMock(StorylineAuthoringDraftService::class);
    $stories->method('readStoryBriefs')->willReturn(['storylines' => []]);
    $stories->expects($this->once())
      ->method('dependencyGraphsForSubject')
      ->with('district', 'status-fixture')
      ->willReturn([[
        'draft_id' => self::uuid(77),
        'graph' => [
          'edges' => [[
            'from_type' => 'district',
            'from_id' => 'status-fixture',
            'relation' => 'entrance_room',
            'to_type' => 'room',
            'to_id' => 'missing-room',
            'path' => 'objects.dungeons.generation_specs.status-fixture.entrance_room',
            'resolved' => FALSE,
          ]],
          'findings' => [[
            'object_type' => 'district',
            'object_id' => 'status-fixture',
            'code' => 'graph_dangling_reference',
            'path' => 'objects.dungeons.generation_specs.status-fixture.entrance_room',
            'relation' => 'entrance_room',
            'target_id' => 'missing-room',
            'detail' => 'The entrance references a room that no longer exists.',
          ]],
        ],
      ]]);
    $object = [
      'definition_ref' => [
        'family' => 'actor',
        'definition_id' => 'skeleton',
        'version' => '1.0.0',
      ],
    ];
    $service = $this->service(
      [self::VERSION => $this->room([$object])],
      [],
      NULL,
      $stories,
    );
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame([
      'state' => 'fail',
      'counts' => ['references_checked' => 1, 'unresolved' => 1, 'findings' => 1],
    ], $status['dependency']);
    $this->assertNotContains(
      'dependency:district:status-fixture',
      array_column($status['checklist'] ?? [], 'id'),
    );
    $this->assertTrue($status['canonical_valid']);
    $this->assertSame([], $status['missing_content']);

    $mismatch = $this->createMock(StorylineAuthoringDraftService::class);
    $mismatch->method('readStoryBriefs')->willReturn(['storylines' => []]);
    $mismatch->expects($this->once())
      ->method('dependencyGraphsForSubject')
      ->with('district', 'status-fixture')
      ->willReturn([[
        'draft_id' => self::uuid(78),
        'graph' => [
          'edges' => [[
            'from_type' => 'district',
            'from_id' => 'status-fixture',
            'relation' => 'entrance_room',
            'to_type' => 'room',
            'to_id' => 'crypt',
            'path' => 'objects.dungeons.generation_specs.status-fixture.entrance_room',
            'resolved' => TRUE,
          ]],
          'findings' => [[
            'code' => 'graph_inverse_mismatch',
            'object_type' => 'room',
            'object_id' => 'crypt',
            'relation' => 'dungeon_id',
            'path' => 'objects.rooms.generation_specs.crypt.dungeon_id',
            'target_id' => 'status-fixture',
            'expected' => 'status-fixture',
            'actual' => 'other-district',
            'detail' => 'Room dungeon back-reference does not match the owning district.',
          ]],
        ],
      ]]);
    $mismatch_service = $this->service(
      [self::VERSION => $this->room([$object])],
      [],
      NULL,
      $mismatch,
    );

    $mismatch_status = $mismatch_service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame('fail', $mismatch_status['dependency']['state']);
    $this->assertSame([
      'references_checked' => 1,
      'unresolved' => 0,
      'findings' => 1,
    ], $mismatch_status['dependency']['counts']);
    $this->assertNotContains(
      'dependency:district:status-fixture',
      array_column($mismatch_status['checklist'] ?? [], 'id'),
    );
    $this->assertTrue($mismatch_status['canonical_valid']);

    $unplaced = $this->createMock(StorylineAuthoringDraftService::class);
    $unplaced->method('readStoryBriefs')->willReturn(['storylines' => []]);
    $unplaced->expects($this->once())
      ->method('dependencyGraphsForSubject')
      ->with('district', 'status-fixture')
      ->willReturn([]);
    $unplaced_service = $this->service(
      [self::VERSION => $this->room([$object])],
      [],
      NULL,
      $unplaced,
    );
    $mismatched_room = $this->placement(1, self::VERSION, 0, TRUE);
    $mismatched_room['room_id'] = 'vault';
    $unplaced_draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'],
      [$mismatched_room],
    );
    $unplaced_validation = $this->cleanValidation();
    $unplaced_validation['findings'] = [[
      'severity' => 'error',
      'code' => 'placement_version_unresolved',
      'message' => 'The pinned room version is unavailable.',
      'subjects' => [['placement_id' => self::uuid(1)]],
    ]];

    $unplaced_status = $unplaced_service->summarizeDraftState($unplaced_draft, $unplaced_validation);

    $this->assertSame('fail', $unplaced_status['dependency']['state']);
    $this->assertSame([
      'references_checked' => 0,
      'unresolved' => 0,
      'findings' => 1,
    ], $unplaced_status['dependency']['counts']);
    $this->assertNotContains(
      'dependency:district:status-fixture',
      array_column($unplaced_status['checklist'] ?? [], 'id'),
    );
  }

  public function testStandaloneDistrictDependencyIsNaAndPreservesTotals(): void {
    $stories = $this->createMock(StorylineAuthoringDraftService::class);
    $stories->method('readStoryBriefs')->willReturn(['storylines' => []]);
    $stories->expects($this->exactly(2))
      ->method('dependencyGraphsForSubject')
      ->with('district', 'status-fixture')
      ->willReturn([]);
    $object = [
      'definition_ref' => [
        'family' => 'actor',
        'definition_id' => 'skeleton',
        'version' => '1.0.0',
      ],
    ];
    $service = $this->service(
      [self::VERSION => $this->room([$object])],
      [],
      NULL,
      $stories,
    );

    $empty = $service->summarizeDraftState(
      $this->draft(
        [
          'name' => 'Untitled Dungeon',
          'description' => 'A new canonical dungeon level.',
          'theme' => 'unthemed',
          'kind' => 'district',
        ],
        [],
      ),
      $this->cleanValidation(),
    );
    $this->assertSame([
      'state' => 'na',
      'counts' => ['references_checked' => 0, 'unresolved' => 0, 'findings' => 0],
    ], $empty['dependency']);
    $empty_row = $this->validationCheck($empty, 'dependency:district:status-fixture');
    $this->assertSame('na', $empty_row['state']);
    $this->assertFalse($empty_row['applicable']);
    $this->assertFalse($empty_row['blocks_publish']);
    $this->assertFalse($empty_row['counts_toward_completion']);
    $flow_row = $this->validationCheck($empty, 'flow:district:status-fixture');
    $this->assertSame('na', $flow_row['state']);
    $this->assertSame('No storyline process flow uses this district yet.', $flow_row['detail']);
    $this->assertFalse($flow_row['blocks_publish']);
    $this->assertSame(1, $empty['completed_checks']);
    $this->assertSame(11, $empty['total_checks']);
    $this->assertSame(2, $empty['deferred_checks']);
    $this->assertSame(0, $empty['completion_percent']);
    $this->assertSame([0, 0, 0, 0, 0, 0], array_column($empty['stages'], 'completion_percent'));
    $this->assertSame(2, $empty['stages'][1]['total_checks']);
    $this->assertCount(9, $empty['missing_content']);

    $built = $service->summarizeDraftState(
      $this->draft(
        [
          'name' => 'Barrow',
          'description' => 'A barrow.',
          'theme' => 'undead',
          'kind' => 'district',
        ],
        [$this->placement(1, self::VERSION, 0, TRUE)],
      ),
      $this->cleanValidation(),
    );
    $this->assertSame('na', $built['dependency']['state']);
    $built_row = $this->validationCheck($built, 'dependency:district:status-fixture');
    $this->assertFalse($built_row['applicable']);
    $this->assertFalse($built_row['blocks_publish']);
    $this->assertSame('na', $built['flow']['state']);
    $this->assertSame(12, $built['completed_checks']);
    $this->assertSame(12, $built['total_checks']);
    $this->assertSame(2, $built['deferred_checks']);
    $this->assertSame(100, $built['completion_percent']);
    $this->assertTrue($built['canonical_valid']);
    $this->assertSame([], $built['missing_content']);
    $this->assertSame(2, $built['stages'][1]['total_checks']);
    $this->assertSame([100, 100, 100, 100, 100, 0], array_column($built['stages'], 'completion_percent'));
    $this->assertSame(6, $built['current_stage']);
  }

  public function testDistrictFlowPassesWhenStoryRoomsArePlaced(): void {
    $stories = $this->storylineService([$this->storylineBrief(['crypt'], 'crypt')]);
    $object = [
      'definition_ref' => [
        'family' => 'actor',
        'definition_id' => 'skeleton',
        'version' => '1.0.0',
      ],
    ];
    $service = $this->service([self::VERSION => $this->room([$object])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame('pass', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['required_rooms']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('flow', $row['check_type']);
    $this->assertSame('Storyline process flow resolves', $row['label']);
    $this->assertSame('pass', $row['state']);
    $this->assertTrue($row['applicable']);
    $this->assertFalse($row['blocks_publish']);
    $this->assertSame('district_flow_facts', $row['source']);
    $this->assertSame('automated', $row['resolution']);
    $this->assertSame('1 flow requirement(s) resolve.', $row['detail']);
    $this->assertSame(13, $status['completed_checks']);
    $this->assertSame(13, $status['total_checks']);
    $this->assertSame(1, $status['deferred_checks']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
    $this->assertSame(3, $status['stages'][1]['total_checks']);
    $this->assertSame(3, $status['stages'][1]['complete_checks']);
  }

  public function testDistrictFlowPassesWhenStorylineNamesNoRooms(): void {
    $stories = $this->storylineService([$this->storylineBrief([], '')]);
    $object = [
      'definition_ref' => [
        'family' => 'actor',
        'definition_id' => 'skeleton',
        'version' => '1.0.0',
      ],
    ];
    $service = $this->service([self::VERSION => $this->room([$object])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame('pass', $status['flow']['state']);
    $this->assertSame(0, $status['flow']['counts']['required_rooms']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('pass', $row['state']);
    $this->assertTrue($row['applicable']);
    $this->assertFalse($row['blocks_publish']);
    $this->assertNull($row['finding_code']);
    $this->assertSame('No storyline rooms are required for this district.', $row['detail']);
    $this->assertSame(100, $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
    $this->assertSame(3, $status['stages'][1]['total_checks']);
    $this->assertSame(3, $status['stages'][1]['complete_checks']);
  }

  public function testDistrictFlowFailsWhenRequiredStoryRoomIsMissing(): void {
    $stories = $this->storylineService([$this->storylineBrief(['crypt', 'tower'], 'crypt')]);
    $service = $this->service([self::VERSION => $this->room([])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame('fail', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['missing_rooms']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('fail', $row['state']);
    $this->assertTrue($row['blocks_publish']);
    $this->assertSame('story_room_not_placed', $row['finding_code']);
    $this->assertSame('draft_command', $row['route']);
    $this->assertStringContainsString('1 required room(s) are not placed', $row['detail']);
    $this->assertFalse($status['canonical_valid']);
    $this->assertLessThanOrEqual(99, $status['completion_percent']);
  }

  public function testDistrictFlowFailsWhenStoryRoomIsUnreachable(): void {
    $stories = $this->storylineService([$this->storylineBrief(['crypt'], 'crypt')]);
    $service = $this->service([self::VERSION => $this->room([])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );
    $validation = $this->cleanValidation();
    $validation['is_valid'] = FALSE;
    $validation['findings'][] = [
      'code' => 'placement_unreachable',
      'severity' => 'error',
      'message' => 'The crypt cannot be reached from the entrance.',
      'subjects' => [['placement_id' => self::uuid(1)]],
    ];

    $status = $service->summarizeDraftState($draft, $validation);

    $this->assertSame('fail', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['unreachable_rooms']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('placement_unreachable', $row['finding_code']);
    $this->assertSame('draft_command', $row['route']);
    $this->assertStringContainsString('1 required room(s) are unreachable', $row['detail']);
    $this->assertTrue($row['blocks_publish']);
  }

  public function testDistrictFlowFailsWhenStoryEntranceIsNotPlaced(): void {
    $stories = $this->storylineService([$this->storylineBrief(['crypt'], 'gate')]);
    $service = $this->service([self::VERSION => $this->room([])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame('fail', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['missing_entrances']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('story_entrance_not_placed', $row['finding_code']);
    $this->assertSame('draft_command', $row['route']);
    $this->assertStringContainsString('1 required entrance room(s) are not placed', $row['detail']);
  }

  public function testDistrictFlowFailsWhenRequiredExitIsDangling(): void {
    $stories = $this->storylineService([$this->storylineBrief(['crypt'], 'crypt')]);
    $service = $this->service([self::VERSION => $this->room([])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );
    $validation = $this->cleanValidation();
    $validation['is_valid'] = FALSE;
    $validation['findings'][] = [
      'code' => 'exit_port_dangling',
      'severity' => 'error',
      'message' => 'An exit port has no matching link.',
      'subjects' => [['placement_id' => self::uuid(1)]],
    ];

    $status = $service->summarizeDraftState($draft, $validation);

    $this->assertSame('fail', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['dangling_exits']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('exit_port_dangling', $row['finding_code']);
    $this->assertSame('draft_command', $row['route']);
    $this->assertStringContainsString('1 exit(s) needed by the flow are not linked', $row['detail']);
  }

  public function testDistrictFlowFailsOnDanglingFlowGraphReference(): void {
    $graphs = [[
      'draft_id' => self::uuid(77),
      'graph' => [
        'edges' => [[
          'from_type' => 'room',
          'from_id' => 'crypt',
          'relation' => 'dungeon',
          'to_type' => 'dungeon',
          'to_id' => 'status-fixture',
          'path' => 'objects.rooms.generation_specs.crypt.dungeon_id',
          'resolved' => FALSE,
        ]],
        'findings' => [],
      ],
    ]];
    $stories = $this->storylineService([$this->storylineBrief(['crypt'], 'crypt')], $graphs);
    $service = $this->service([self::VERSION => $this->room([])], [], NULL, $stories);
    $draft = $this->draft(
      ['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead', 'kind' => 'district'],
      [$this->placement(1, self::VERSION, 0, TRUE)],
    );

    $status = $service->summarizeDraftState($draft, $this->cleanValidation());

    $this->assertSame('fail', $status['flow']['state']);
    $this->assertSame(1, $status['flow']['counts']['unresolved_references']);
    $row = $this->validationCheck($status, 'flow:district:status-fixture');
    $this->assertSame('graph_dangling_reference', $row['finding_code']);
    $this->assertSame('draft_command', $row['route']);
    $this->assertStringContainsString('1 flow reference(s) do not resolve', $row['detail']);
  }


  private function flowService(
    ?\Closure $usage = NULL,
    ?\Closure $published = NULL,
    ?\Closure $draft = NULL,
    ?\Closure $validate = NULL,
    bool $storylines = TRUE,
  ): DungeonEditorService {
    $storyline_service = $storylines ? $this->createMock(StorylineAuthoringDraftService::class) : NULL;
    return new class(
      $this->createMock(Connection::class),
      $this->createMock(AccountProxyInterface::class),
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
      $storyline_service,
      $usage,
      $published,
      $draft,
      $validate,
    ) extends DungeonEditorService {

      public array $flowSeamCalls = ['usage' => 0, 'published' => 0, 'draft' => 0];

      public function __construct(
        Connection $database,
        AccountProxyInterface $current_user,
        UuidInterface $uuid,
        DefinitionSchemaValidator $validator,
        CanonicalDefinitionService $definitions,
        string $schema_directory,
        ?StorylineAuthoringDraftService $storylines,
        private readonly ?\Closure $flow_usage,
        private readonly ?\Closure $flow_published,
        private readonly ?\Closure $flow_draft,
        private readonly ?\Closure $flow_validate,
      ) {
        parent::__construct($database, $current_user, $uuid, $validator, $definitions, $schema_directory, NULL, $storylines);
      }

      protected function roomFlowUsage(string $room_id): array {
        $this->flowSeamCalls['usage']++;
        return ($this->flow_usage)($room_id);
      }

      protected function roomFlowPublishedDungeon(string $dungeon_id, string $version_id): array {
        $this->flowSeamCalls['published']++;
        return ($this->flow_published)($dungeon_id, $version_id);
      }

      protected function roomFlowDraft(string $draft_id): array {
        $this->flowSeamCalls['draft']++;
        return ($this->flow_draft)($draft_id);
      }

      public function validateAggregate(array $draft, string $profile = 'editing', string $purpose = 'validation'): array {
        if ($this->flow_validate !== NULL) {
          return ($this->flow_validate)($draft, $profile, $purpose);
        }
        return [
          'profile' => $profile,
          'is_valid' => TRUE,
          'findings' => [],
          'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
        ];
      }

    };
  }

  public function testRoomFlowFactsRejectsInvalidRoomIdAndStandaloneService(): void {
    $standalone = $this->flowService(storylines: FALSE);
    $this->assertSame([], $standalone->roomFlowFacts('crypt'));

    try {
      $standalone->roomFlowFacts('Crypt Room');
      $this->fail('Expected room_id_invalid.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('room_id_invalid', $e->getMessage());
    }
  }

  public function testRoomFlowFactsReportsPublishedAndDraftPlacementsAndCaches(): void {
    $published_dungeon = [
      'room_placements' => [
        $this->placement(1, self::VERSION, 0, TRUE),
        ['placement_id' => self::uuid(2), 'room_id' => 'other', 'version_id' => self::VERSION, 'is_level_entrance' => FALSE],
      ],
    ];
    $draft_dungeon = [
      'room_placements' => [
        $this->placement(3, self::VERSION, 0, FALSE),
        ['placement_id' => self::uuid(4), 'room_id' => 'other', 'version_id' => self::VERSION, 'is_level_entrance' => FALSE],
      ],
    ];
    $service = $this->flowService(
      usage: static fn(string $room_id): array => [
        'published_dungeons' => [[
          'dungeon_id' => 'district-1',
          'name' => 'Barrow',
          'published_version_id' => 'version-1',
        ]],
        'active_dungeon_drafts' => [[
          'draft_id' => 'draft-1',
          'dungeon_id' => 'district-1',
          'name' => 'Barrow draft',
        ]],
      ],
      published: static fn(string $dungeon_id, string $version_id): array => [$published_dungeon],
      draft: static fn(string $draft_id): array => [
        'draft_id' => 'draft-1',
        'revision' => 7,
        'dungeon' => $draft_dungeon,
      ],
    );

    $facts = $service->roomFlowFacts('crypt');
    $again = $service->roomFlowFacts('crypt');

    $this->assertSame($facts, $again);
    $this->assertCount(2, $facts);
    $this->assertSame(['usage' => 1, 'published' => 1, 'draft' => 1], $service->flowSeamCalls);
    $this->assertSame([
      'kind' => 'published',
      'dungeon_id' => 'district-1',
      'draft_id' => NULL,
      'version_id' => 'version-1',
      'name' => 'Barrow',
      'revision' => 0,
      'available' => TRUE,
      'available_reason' => NULL,
      'placements' => [[
        'placement_id' => self::uuid(1),
        'room_id' => 'crypt',
        'version_id' => self::VERSION,
        'is_level_entrance' => TRUE,
      ]],
      'room_placement_ids' => [self::uuid(1)],
      'entrance_count' => 1,
      'entrance_room_ids' => ['crypt'],
      'entrance_placement_ids' => [self::uuid(1)],
      'unreachable_placement_ids' => [],
      'dangling_exit_placement_ids' => [],
      'unresolved_version_placement_ids' => [],
      'finding_codes' => [],
      'findings' => [],
    ], $facts[0]);
    $this->assertSame('draft', $facts[1]['kind']);
    $this->assertSame('draft-1', $facts[1]['draft_id']);
    $this->assertNull($facts[1]['version_id']);
    $this->assertSame(7, $facts[1]['revision']);
    $this->assertSame([self::uuid(3)], $facts[1]['room_placement_ids']);
    $this->assertSame(0, $facts[1]['entrance_count']);
    $this->assertSame([], $facts[1]['entrance_room_ids']);
  }

  public function testRoomFlowFactsAttributesFindingsOnlyToThisRoom(): void {
    $published_dungeon = [
      'room_placements' => [
        $this->placement(1, self::VERSION, 0, TRUE),
        ['placement_id' => self::uuid(2), 'room_id' => 'other', 'version_id' => self::VERSION, 'is_level_entrance' => FALSE],
      ],
    ];
    $findings = [
      ['code' => 'placement_unreachable', 'subjects' => [['placement_id' => self::uuid(1)], ['placement_id' => self::uuid(2)]]],
      ['code' => 'placement_version_unresolved', 'subjects' => [['placement_id' => self::uuid(1)]]],
      ['code' => 'exit_port_dangling', 'subjects' => [['placement_id' => self::uuid(1)], ['placement_id' => self::uuid(2)]]],
      ['code' => 'exit_port_dangling', 'subjects' => []],
      ['code' => 'placement_overlap', 'subjects' => [['placement_id' => self::uuid(2)]]],
    ];
    $service = $this->flowService(
      usage: static fn(string $room_id): array => [
        'published_dungeons' => [[
          'dungeon_id' => 'district-1',
          'name' => 'Barrow',
          'published_version_id' => 'version-1',
        ]],
        'active_dungeon_drafts' => [],
      ],
      published: static fn(string $dungeon_id, string $version_id): array => [$published_dungeon],
      draft: static fn(string $draft_id): array => [],
      validate: static fn(array $draft, string $profile, string $purpose): array => [
        'profile' => $profile,
        'is_valid' => FALSE,
        'findings' => $findings,
        'counts' => ['error' => count($findings), 'warning' => 0, 'info' => 0],
      ],
    );

    $facts = $service->roomFlowFacts('crypt');

    $this->assertCount(1, $facts);
    $this->assertTrue($facts[0]['available']);
    $this->assertSame([self::uuid(1)], $facts[0]['unreachable_placement_ids']);
    $this->assertSame([self::uuid(1)], $facts[0]['unresolved_version_placement_ids']);
    $this->assertSame([self::uuid(1), '*'], $facts[0]['dangling_exit_placement_ids']);
    $this->assertSame([
      'placement_unreachable',
      'placement_version_unresolved',
      'exit_port_dangling',
      'placement_overlap',
    ], $facts[0]['finding_codes']);
    $this->assertSame($findings, $facts[0]['findings']);
  }

  public function testRoomFlowFactsReportsUnavailablePublishedDraftAndUsageSources(): void {
    $service = $this->flowService(
      usage: static fn(string $room_id): array => [
        'published_dungeons' => [[
          'dungeon_id' => 'district-1',
          'name' => 'Barrow',
          'published_version_id' => 'version-missing',
        ]],
        'active_dungeon_drafts' => [[
          'draft_id' => 'draft-missing',
          'dungeon_id' => 'district-1',
          'name' => 'Barrow draft',
        ]],
      ],
      published: static function (string $dungeon_id, string $version_id): array {
        throw new \RuntimeException('published_payload_missing');
      },
      draft: static function (string $draft_id): array {
        throw new \DomainException('draft_decode_failed');
      },
    );

    $facts = $service->roomFlowFacts('crypt');

    $this->assertCount(2, $facts);
    $this->assertSame([
      'kind' => 'published',
      'dungeon_id' => 'district-1',
      'draft_id' => NULL,
      'version_id' => 'version-missing',
      'name' => 'Barrow',
      'revision' => 0,
      'available' => FALSE,
      'available_reason' => 'published_payload_missing',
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
    ], $facts[0]);
    $this->assertSame('draft', $facts[1]['kind']);
    $this->assertSame('draft-missing', $facts[1]['draft_id']);
    $this->assertNull($facts[1]['version_id']);
    $this->assertFalse($facts[1]['available']);
    $this->assertSame('draft_decode_failed', $facts[1]['available_reason']);

    $usage_error = $this->flowService(
      usage: static function (string $room_id): array {
        throw new \JsonException('usage_unqueryable');
      },
    );
    $usage_facts = $usage_error->roomFlowFacts('crypt');
    $this->assertCount(1, $usage_facts);
    $this->assertSame('usage', $usage_facts[0]['kind']);
    $this->assertNull($usage_facts[0]['dungeon_id']);
    $this->assertFalse($usage_facts[0]['available']);
    $this->assertSame('usage_unqueryable', $usage_facts[0]['available_reason']);
  }

  public function testRoomFlowFactsReportsAggregateInvalidSource(): void {
    $published_dungeon = [
      'room_placements' => [$this->placement(1, self::VERSION, 0, TRUE)],
    ];
    $service = $this->flowService(
      usage: static fn(string $room_id): array => [
        'published_dungeons' => [[
          'dungeon_id' => 'district-1',
          'name' => 'Barrow',
          'published_version_id' => 'version-1',
        ]],
        'active_dungeon_drafts' => [],
      ],
      published: static fn(string $dungeon_id, string $version_id): array => [$published_dungeon],
      draft: static fn(string $draft_id): array => [],
      validate: static function (array $draft, string $profile, string $purpose): array {
        throw new DungeonAggregateException([
          ['code' => 'placement_unreachable', 'subjects' => [['placement_id' => self::uuid(1)]]],
        ]);
      },
    );

    $facts = $service->roomFlowFacts('crypt');

    $this->assertCount(1, $facts);
    $this->assertFalse($facts[0]['available']);
    $this->assertSame('dungeon_aggregate_invalid', $facts[0]['available_reason']);
    $this->assertSame([self::uuid(1)], $facts[0]['unreachable_placement_ids']);
    $this->assertSame(['placement_unreachable'], $facts[0]['finding_codes']);
  }

  public function testRoomFlowFactsGuardsAgainstReentrantCalculation(): void {
    $inner = NULL;
    $service = NULL;
    $service = $this->flowService(
      usage: function (string $room_id) use (&$service, &$inner): array {
        $inner = $service->roomFlowFacts('crypt');
        return ['published_dungeons' => [], 'active_dungeon_drafts' => []];
      },
    );

    $facts = $service->roomFlowFacts('crypt');

    $this->assertSame([], $facts);
    $this->assertSame([], $inner);
    $this->assertSame(['usage' => 1, 'published' => 0, 'draft' => 0], $service->flowSeamCalls);
  }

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
    $object = ['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']];
    $service = $this->service([self::VERSION => $this->room([$object])], [], $database);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ], 'published');
    $draft['dungeon']['kind'] = 'dungeon';
    $draft['dungeon']['metadata']['tags'] = [];
    $hash = str_repeat('b', 64);
    $stale = [
      'rules_version' => 2,
      'revision' => 4,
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
          ['label' => 'Identity and purpose'],
          ['label' => 'Rooms placed'],
          ['label' => 'Links and entrances'],
          ['label' => 'Contents and encounters'],
          ['label' => 'Incorporated rooms'],
          ['label' => 'Published'],
        ],
      ],
    ];
    $row = [
      'draft_id' => $draft['draft_id'],
      'dungeon_id' => 'status-fixture',
      'base_version_id' => NULL,
      'revision' => 4,
      'status' => 'published',
      'dungeon_payload' => json_encode($draft['dungeon'], JSON_THROW_ON_ERROR),
      'payload_hash' => $hash,
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1767225600,
      'updated_at' => 1767225600,
      'published_version_id' => self::uuid(77),
      'last_validation_run' => json_encode($stale, JSON_THROW_ON_ERROR),
    ];

    $method = new \ReflectionMethod($service, 'validationRunFromRow');
    $method->setAccessible(TRUE);
    $run = $method->invoke($service, $row, 'publication');

    $labels = array_column($run['status']['stages'], 'label');
    $this->assertSame([
      'Identity and purpose',
      'Rooms placed',
      'Links and entrances',
      'Contents and encounters',
      'Incorporated rooms',
      'Published',
    ], $labels);
    $stored = json_decode($captured['last_validation_run'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(6, $stored['rules_version']);
    $this->assertSame(2, $stored['status_projection_version']);
    $this->assertCount(6, $stored['status']['stages']);
  }

  public function testStoredSnapshotIsReplacedWhenDraftPublicationStateChanges(): void {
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
    $object = ['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']];
    $service = $this->service([self::VERSION => $this->room([$object])], [], $database);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ], 'published');
    $draft['dungeon']['kind'] = 'dungeon';
    $draft['dungeon']['metadata']['tags'] = [];
    $draft['published_version_id'] = self::uuid(77);
    $hash = str_repeat('c', 64);
    $stale = [
      'rules_version' => 4,
      'revision' => 4,
      'profile' => 'editing',
      'payload_hash' => $hash,
      'draft_status' => 'active',
      'published_version_id' => self::uuid(76),
      'validated_at' => '2026-01-01T00:00:00+00:00',
      'validation' => [
        'profile' => 'editing',
        'is_valid' => FALSE,
        'findings' => [[
          'code' => 'district_surface_not_published',
          'severity' => 'error',
          'message' => 'Stale pre-publish error.',
          'stage' => 5,
        ]],
        'counts' => ['error' => 1, 'warning' => 0, 'info' => 0],
      ],
      'status' => [
        'stages' => [],
      ],
    ];
    $row = [
      'draft_id' => $draft['draft_id'],
      'dungeon_id' => 'status-fixture',
      'base_version_id' => NULL,
      'revision' => 4,
      'status' => 'published',
      'dungeon_payload' => json_encode($draft['dungeon'], JSON_THROW_ON_ERROR),
      'payload_hash' => $hash,
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1767225600,
      'updated_at' => 1767225600,
      'published_version_id' => self::uuid(77),
      'last_validation_run' => json_encode($stale, JSON_THROW_ON_ERROR),
    ];

    $method = new \ReflectionMethod($service, 'validationRunFromRow');
    $method->setAccessible(TRUE);
    $run = $method->invoke($service, $row, 'editing');

    $codes = array_column($run['validation']['findings'], 'code');
    $this->assertNotContains('district_surface_not_published', $codes);
    $stored = json_decode($captured['last_validation_run'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('published', $stored['draft_status']);
    $this->assertSame(self::uuid(77), $stored['published_version_id']);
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
    $object = ['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']];
    $service = $this->service([self::VERSION => $this->room([$object])], [], $database);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ], 'published');
    $draft['dungeon']['kind'] = 'dungeon';
    $draft['dungeon']['metadata']['tags'] = [];
    $draft['published_version_id'] = self::uuid(77);
    $hash = str_repeat('e', 64);
    $stale = [
      'rules_version' => 5,
      'revision' => 4,
      'profile' => 'editing',
      'payload_hash' => $hash,
      'draft_status' => 'published',
      'published_version_id' => self::uuid(77),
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
      'dungeon_id' => 'status-fixture',
      'base_version_id' => NULL,
      'revision' => 4,
      'status' => 'published',
      'dungeon_payload' => json_encode($draft['dungeon'], JSON_THROW_ON_ERROR),
      'payload_hash' => $hash,
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 1767225600,
      'updated_at' => 1767225600,
      'published_version_id' => self::uuid(77),
      'last_validation_run' => json_encode($stale, JSON_THROW_ON_ERROR),
    ];

    $method = new \ReflectionMethod($service, 'validationRunFromRow');
    $method->setAccessible(TRUE);
    $run = $method->invoke($service, $row, 'editing');

    $this->assertCount(6, $run['status']['stages']);
    $this->assertSame(100, $run['status']['completion_percent']);
    $stored = json_decode($captured['last_validation_run'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(6, $stored['rules_version']);
    $this->assertSame(2, $stored['status_projection_version']);
  }

  public function testDistrictSurfaceIdentityIgnoresStorylineItemOverlay(): void {
    $service = $this->service([]);
    $draft = $this->draft(['kind' => 'district'], []);
    $method = new \ReflectionMethod($service, 'districtSurfaceId');
    $method->setAccessible(TRUE);
    $baseline = $method->invoke($service, $draft['dungeon']);

    $overlay = $draft['dungeon'];
    $overlay['metadata']['storyline_item_locations'] = ['892a107289bffff' => ['rock']];
    $overlay['metadata']['storyline_item_draft_id'] = self::uuid(101);
    $overlay['metadata']['compiled_surface'] = [
      'surface_id' => 'stale-surface-id',
      'hexes' => [['h3_index_res14' => '892a107289bffff', 'storyline_item_ids' => ['rock']]],
    ];
    $this->assertSame($baseline, $method->invoke($service, $overlay));

    $overlay['metadata']['storyline_item_locations']['892a107289bffff'][] = 'rock-1';
    $this->assertSame($baseline, $method->invoke($service, $overlay));

    $geometry = $draft['dungeon'];
    $geometry['metadata']['district_hex_overrides'] = [
      self::uuid(1) => ['892a107289bffff' => ['terrain_type' => 'water']],
    ];
    $this->assertNotSame($baseline, $method->invoke($service, $geometry));
    $placement_id = self::uuid(1);
    $projected_fence = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::applyHexOverrides(
      [
        'metadata' => [
          'district_hex_overrides' => [
            $placement_id => [
              '0:0' => ['terrain_type' => 'fence'],
            ],
          ],
        ],
      ],
      [$placement_id => ['hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'dirt']]]],
    )[$placement_id];
    $this->assertSame('fence', $projected_fence['hexes'][0]['terrain_type']);
  }

  public function testDungeonCompletionTracksIncorporatedRoomStage(): void {
    $room = $this->room([['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']]]);
    $room['test_completion'] = 90;
    $service = $this->service([self::VERSION => $room]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ]);

    $status = $service->summarizeDraftState($draft, $service->validateAggregate($draft));

    $this->assertSame(90, $status['room_completion_percent']);
    $this->assertSame(90, $status['completion_percent']);
    $this->assertSame(90, $status['stages'][4]['completion_percent']);
    $this->assertFalse($status['completion_capped_by_rooms']);
    $this->assertSame($status['completion_percent'], $status['own_completion_percent']);
  }

  /**
   * One incomplete room cannot be rounded away by its siblings.
   */
  public function testDungeonRoomCompletionDoesNotRoundUpIncompleteRoom(): void {
    $rooms = [];
    $placements = [];
    for ($i = 1; $i <= 4; $i++) {
      $version = self::uuid($i);
      $rooms[$version] = $this->room([]);
      $rooms[$version]['room_id'] = 'room-' . $i;
      $rooms[$version]['test_completion'] = $i === 1 ? 99 : 100;
      $placements[] = $this->placement($i, $version, $i * 3, $i === 1);
      $placements[$i - 1]['room_id'] = 'room-' . $i;
    }
    $service = $this->service($rooms);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], $placements);
    $status = $service->summarizeDraftState($draft, [
      'profile' => 'publication',
      'is_valid' => TRUE,
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);

    $this->assertSame(99, $status['room_completion_percent']);
    $this->assertSame(99, $status['stages'][4]['completion_percent']);
    $this->assertLessThan(100, $status['completion_percent']);
  }

  /**
   * Each placement's pinned version contributes, even for the same room.
   */
  public function testDungeonCompletionChecksEveryVersionOfRepeatedRoom(): void {
    $older = $this->room([]);
    $older['test_completion'] = 80;
    $service = $this->service([self::VERSION => $this->room([]), self::uuid(2) => $older]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
      $this->placement(2, self::uuid(2), 3, FALSE),
    ]);
    $status = $service->summarizeDraftState($draft, [
      'profile' => 'publication',
      'is_valid' => TRUE,
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ]);

    $this->assertSame(90, $status['room_completion_percent']);
    $this->assertSame(90, $status['stages'][4]['completion_percent']);
    $this->assertLessThanOrEqual(90, $status['completion_percent']);
  }

  public function testDungeonValidationFailsWhenAnyPinnedRoomFails(): void {
    $room = $this->room([]);
    $room['test_valid'] = FALSE;
    $room['test_completion'] = 80;
    $service = $this->service([self::VERSION => $room]);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ]);

    $editing = $service->validateAggregate($draft);
    $validation = $service->validateAggregate($draft, 'publication');

    $editing_finding = array_values(array_filter(
      $editing['findings'],
      static fn(array $finding): bool => $finding['code'] === 'room_validation_failed',
    ))[0] ?? NULL;
    $this->assertSame('warning', $editing_finding['severity']);
    $this->assertTrue($editing['is_valid']);
    $this->assertContains('room_validation_failed', array_column($validation['findings'], 'code'));
    $this->assertFalse($validation['is_valid']);
  }

  public function testHierarchicalCompletionUsesTheChildCeiling(): void {
    $this->assertSame(90, EditorDraftStatusProjection::cappedByChildCompletion(98, 90));
    $this->assertSame(72, EditorDraftStatusProjection::cappedByChildCompletion(72, 90));
  }

  /**
   * Rounding cannot make an incomplete component look fully complete.
   */
  public function testCompletionAverageDoesNotRoundIncompleteComponentsToOneHundred(): void {
    $this->assertSame(99, EditorDraftStatusProjection::averageCompletionPercent([100, 100, 100, 99]));
    $this->assertSame(100, EditorDraftStatusProjection::averageCompletionPercent([100, 100]));
    $this->assertSame(90, EditorDraftStatusProjection::averageCompletionPercent([80, 100]));
    $stages = [
      ['stage' => 1, 'completion_percent' => 99],
      ['stage' => 2, 'completion_percent' => 100],
      ['stage' => 3, 'completion_percent' => 100],
      ['stage' => 4, 'completion_percent' => 100],
      ['stage' => 5, 'completion_percent' => 100],
      ['stage' => 6, 'completion_percent' => 100],
      ['stage' => 7, 'completion_percent' => 100],
      ['stage' => 8, 'completion_percent' => 100],
    ];
    $this->assertSame(99, EditorDraftStatusProjection::authoringCompletionPercent($stages, 8));
  }

  /**
   * Publication validation failures must reduce authoring completion.
   */
  public function testAuthoringCompletionIncludesPublicationStage(): void {
    $stages = [
      ['stage' => 1, 'completion_percent' => 100],
      ['stage' => 2, 'completion_percent' => 100],
      ['stage' => 3, 'completion_percent' => 100],
      ['stage' => 4, 'completion_percent' => 100],
      ['stage' => 5, 'completion_percent' => 100],
      ['stage' => 6, 'completion_percent' => 50],
    ];
    $this->assertSame(92, EditorDraftStatusProjection::authoringCompletionPercent($stages, 6));
    $this->assertSame(100, EditorDraftStatusProjection::authoringCompletionPercent([
      ['stage' => 1, 'completion_percent' => 100],
      ['stage' => 6, 'completion_percent' => 100],
    ], 6));
  }

  public function testPublicationAttestationIsBinary(): void {
    $this->assertSame('draft_changes_pending', EditorDraftStatusProjection::publicationAttestation([
      'status' => 'active',
      'published_version_id' => NULL,
    ]));
    $this->assertSame('published', EditorDraftStatusProjection::publicationAttestation([
      'status' => 'published',
      'published_version_id' => 'version-1',
    ]));
  }

  /**
   * Nine fixed storyline tabs total to a 900-point authoring score.
   */
  public function testEightStageCompletionPercentUsesThe800PointTotal(): void {
    $stages = [
      ['stage' => 1, 'completion_percent' => 100],
      ['stage' => 2, 'completion_percent' => 63],
      ['stage' => 3, 'completion_percent' => 100],
      ['stage' => 4, 'completion_percent' => 75],
      ['stage' => 5, 'completion_percent' => 50],
      ['stage' => 6, 'completion_percent' => 0],
      ['stage' => 7, 'completion_percent' => 0],
      ['stage' => 8, 'completion_percent' => 0],
    ];
    $this->assertSame(49, EditorDraftStatusProjection::eightStageCompletionPercent($stages));
  }

  public function testDungeonIMGMissingPreviewImageWarnsWithoutBlockingPublish(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dungeoncrawler_content_dungeons', 'status-fixture', NULL, 'preview', 'original')
      ->willReturn([]);
    $object = ['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']];
    $rooms = [self::VERSION => $this->room([$object])];
    $service = $this->serviceWithImage($repository, $rooms);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ]);
    $validation = $this->cleanValidation();
    $baseline = $this->service($rooms)->summarizeDraftState($draft, $validation);
    $status = $service->summarizeDraftState($draft, $validation);

    $image = $this->validationCheck($status, 'image:dungeon:status-fixture');
    $this->assertSame('warn', $image['state']);
    $this->assertSame('image', $image['check_type']);
    $this->assertTrue($image['applicable']);
    $this->assertTrue($image['counts_toward_completion']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertSame('creative', $image['resolution']);
    $this->assertSame('image_editor', $image['route']);
    $this->assertSame('generated_image_missing', $image['finding_code']);
    $this->assertSame(['state' => 'warn', 'reason' => 'generated_image_missing'], $status['image']);
    $this->assertSame($baseline['total_checks'] + 1, $status['total_checks']);
    $this->assertSame($baseline['completed_checks'], $status['completed_checks']);
    $this->assertLessThan($baseline['completion_percent'], $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
    $this->assertContains('image:dungeon:status-fixture', array_column($status['stages'][0]['incomplete_checks'], 'id'));
  }

  public function testDungeonIMGPreviewLinkedPassesWithoutCompletionLoss(): void {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dungeoncrawler_content_dungeons', 'status-fixture', NULL, 'preview', 'original')
      ->willReturn([['file_uri' => 'public://dungeon.png']]);
    $repository->expects($this->once())
      ->method('resolveClientUrl')
      ->willReturn('/sites/default/files/dungeon.png');
    $object = ['definition_ref' => ['family' => 'actor', 'definition_id' => 'skeleton', 'version' => '1.0.0']];
    $rooms = [self::VERSION => $this->room([$object])];
    $service = $this->serviceWithImage($repository, $rooms);
    $draft = $this->draft(['name' => 'Barrow', 'description' => 'A barrow.', 'theme' => 'undead'], [
      $this->placement(1, self::VERSION, 0, TRUE),
    ]);
    $validation = $this->cleanValidation();
    $baseline = $this->service($rooms)->summarizeDraftState($draft, $validation);
    $status = $service->summarizeDraftState($draft, $validation);

    $image = $this->validationCheck($status, 'image:dungeon:status-fixture');
    $this->assertSame('pass', $image['state']);
    $this->assertSame('image', $image['check_type']);
    $this->assertFalse($image['blocks_publish']);
    $this->assertSame(['state' => 'pass', 'reason' => ''], $status['image']);
    $this->assertSame($baseline['total_checks'] + 1, $status['total_checks']);
    $this->assertSame($baseline['completed_checks'] + 1, $status['completed_checks']);
    $this->assertSame(92, $status['completion_percent']);
    $this->assertTrue($status['canonical_valid']);
    $this->assertSame($baseline['stages'][0]['total_checks'] + 1, $status['stages'][0]['total_checks']);
    $this->assertSame([], $status['stages'][0]['incomplete_checks']);
  }


  public function testEditorConflictResponsesUsePlainEnglishAnd409(): void {
    $cases = [
      'dungeon_draft_not_active' => 'already been published',
      'base_version_conflict' => 'changed since this draft was based on',
      'revision_conflict' => 'changed in another session or tab',
    ];
    foreach ($cases as $code => $expected_message) {
      $editor = $this->createMock(DungeonEditorService::class);
      $editor->method('syncPublishedRoomPins')->willReturn([]);
      $editor->method('describe')->willThrowException(new \RuntimeException($code));
      $controller = new DungeonEditorController(
        $editor,
        $this->createMock(CsrfTokenGenerator::class),
        $this->createMock(CacheBackendInterface::class),
      );
      $response = $controller->describe(self::VERSION, Request::create('/'));
      $payload = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(409, $response->getStatusCode(), $code);
      $this->assertSame($code, $payload['error']['code']);
      $this->assertStringContainsString($expected_message, $payload['error']['message'], $code);
      $this->assertSame($code, $response->headers->get('X-Dungeon-Editor-Error-Code'));
    }
  }

}
