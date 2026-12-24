<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonCommandRejectedException;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * Tests automatic remediation of district level transitions.
 *
 * @group dungeoncrawler_content
 */
final class DistrictLevelTransitionRemediationTest extends UnitTestCase {

  private const LOWER_DRAFT = '0000000a-0000-4000-8000-000000000001';
  private const UPPER_DRAFT = '0000000a-0000-4000-8000-000000000002';
  private const LOWER_VERSION = '0000000b-0000-4000-8000-000000000001';
  private const UPPER_VERSION = '0000000b-0000-4000-8000-000000000002';

  public function testRemediationFixesTerrainStrayCellsAndConnectors(): void {
    $state = $this->state([
      'lower_canonical' => FALSE,
      'lower_stray' => TRUE,
      'upper_canonical' => TRUE,
      'connectors' => 'legacy',
      'unrelated_connector' => TRUE,
    ]);
    $service = $this->service($state);

    $result = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);

    $this->assertTrue($result['changed']);
    $this->assertSame('district-level-transition-remediation-v1', $result['schema_version']);
    $this->assertSame([], $result['remaining_findings']);
    $this->assertSame(2, $result['revision_after']);
    $this->assertSame(['terrain_overrides', 'connectors'], array_column($result['actions'], 'type'));
    $this->assertSame(self::LOWER_DRAFT, $result['actions'][0]['draft_id']);
    $this->assertSame(6, $result['actions'][0]['count']);

    $lower = json_decode($state->rows[self::LOWER_DRAFT]['dungeon_payload'], TRUE);
    $overrides = $lower['metadata']['district_hex_overrides']['lower-ground'];
    $expected_lower = DistrictTransitionRules::elevationProfile(FALSE);
    for ($q = 0; $q < DistrictTransitionRules::PATH_LENGTH; $q++) {
      $this->assertSame('stairs', $overrides["$q:0"]['terrain_type']);
      $this->assertSame($expected_lower[$q], $overrides["$q:0"]['elevation_ft']);
    }
    $this->assertSame('wall', $overrides['5:0']['terrain_type']);
    $this->assertSame(0, $overrides['5:0']['elevation_ft']);

    $upper = json_decode($state->rows[self::UPPER_DRAFT]['dungeon_payload'], TRUE);
    $this->assertArrayNotHasKey('district_hex_overrides', $upper['metadata']);
    $this->assertSame(1, $state->rows[self::UPPER_DRAFT]['revision']);

    $ids = array_column($state->connectors, 'connection_id');
    $this->assertContains('unrelated-conn', $ids);
    $this->assertNotContains('legacy-lower', $ids);
    $this->assertNotContains('legacy-upper', $ids);
    $this->assertCount(3, $ids);
    $this->assertCount(1, $state->applied);
    $this->assertSame(self::LOWER_DRAFT, $state->applied[0]['draft_id']);
    $this->assertCount(6, $state->applied[0]['commands']);
    $direction = [];
    foreach ($state->connectors as $connector) {
      if (in_array($connector['connection_id'], ['unrelated-conn'], TRUE)) {
        continue;
      }
      $direction[] = $connector['from_level_id'] . '->' . $connector['to_level_id'] . ':' . $connector['direction'];
    }
    sort($direction);
    $this->assertSame(['-1->0:one_way', '0->-1:one_way'], $direction);
  }

  public function testRemediationIsIdempotentAfterCanonicalSync(): void {
    $state = $this->state([
      'lower_canonical' => FALSE,
      'upper_canonical' => TRUE,
      'connectors' => 'legacy',
    ]);
    $service = $this->service($state);
    $first = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);
    $this->assertTrue($first['changed']);
    $this->assertSame([], $first['remaining_findings']);

    $applied = count($state->applied);
    $persisted = count($state->persisted);
    $second = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT, $first['revision_after']);

    $this->assertFalse($second['changed']);
    $this->assertSame([], $second['actions']);
    $this->assertSame($first['revision_after'], $second['revision_after']);
    $this->assertSame([], $second['remaining_findings']);
    $this->assertCount($applied, $state->applied);
    $this->assertCount($persisted, $state->persisted);
  }

  public function testRemediationFixesMissingDraftWhenAdjacentIsPublishedOnly(): void {
    $state = $this->state([
      'lower_canonical' => FALSE,
      'upper_canonical' => TRUE,
      'connectors' => 'missing',
    ]);
    $upper_dungeon = json_decode($state->rows[self::UPPER_DRAFT]['dungeon_payload'], TRUE);
    unset($state->rows[self::UPPER_DRAFT], $state->draft_for_dungeon['upper-district']);
    $state->published_dungeons['upper-district'] = $upper_dungeon;
    $service = $this->service($state);

    $result = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);

    $this->assertTrue($result['changed']);
    $this->assertSame([], $result['remaining_findings']);
    $this->assertSame(['terrain_overrides', 'connectors'], array_column($result['actions'], 'type'));
    $this->assertSame(self::LOWER_DRAFT, $result['actions'][0]['draft_id']);
    $this->assertSame(5, $result['actions'][0]['count']);
    $this->assertCount(1, $state->applied);
    $this->assertSame(self::LOWER_DRAFT, $state->applied[0]['draft_id']);
    $this->assertCount(2, $state->persisted[0]['upserts']);
  }

  public function testRemediationLeavesNonFixableFindingsWhenBothPathsAreMissing(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'lower_stray' => TRUE,
      'upper_canonical' => FALSE,
      'connectors' => 'missing',
    ]);
    $service = $this->service($state);

    $result = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);

    $this->assertFalse($result['changed']);
    $this->assertSame([], $result['actions']);
    $this->assertSame(1, $result['revision_after']);
    $this->assertSame([], $state->applied);
    $this->assertSame([], $state->persisted);
    $this->assertNotSame([], $result['remaining_findings']);
    $this->assertContains(
      'district_level_transition_path_invalid',
      array_column($result['remaining_findings'], 'code'),
    );
  }

  public function testRemediationLeavesAnchorMismatchFindingWhenTargetCellsDiffer(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
      'upper_offset_r' => 1,
      'connectors' => 'missing',
    ]);
    $service = $this->service($state);

    $result = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);

    $this->assertFalse($result['changed']);
    $this->assertSame([], $result['actions']);
    $this->assertSame([], $state->applied);
    $this->assertSame([], $state->persisted);
    $this->assertContains(
      'district_level_transition_path_invalid',
      array_column($result['remaining_findings'], 'code'),
    );
  }

  public function testRemediationReportsAdjacentTerrainFailureAndKeepsGoing(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => FALSE,
      'connectors' => 'missing',
    ]);
    $state->fail_apply = [self::UPPER_DRAFT => 'apply_boom'];
    $service = $this->service($state);

    $result = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);

    $this->assertSame(['terrain_overrides_failed'], array_column($result['actions'], 'type'));
    $this->assertSame(self::UPPER_DRAFT, $result['actions'][0]['draft_id']);
    $this->assertSame(5, $result['actions'][0]['count']);
    $this->assertSame('apply_boom', $result['actions'][0]['message']);
    $this->assertNotSame([], $result['remaining_findings']);
    $this->assertContains(
      'district_level_transition_path_invalid',
      array_column($result['remaining_findings'], 'code'),
    );
    $upper = json_decode($state->rows[self::UPPER_DRAFT]['dungeon_payload'], TRUE);
    $this->assertArrayNotHasKey('district_hex_overrides', $upper['metadata']);
  }

  public function testRemediationReportsConnectorPersistFailureWithoutLosingTerrainFixes(): void {
    $state = $this->state([
      'lower_canonical' => FALSE,
      'upper_canonical' => TRUE,
      'connectors' => 'legacy',
    ]);
    $state->fail_persist = 'persist_boom';
    $service = $this->service($state);

    $result = $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);

    $this->assertTrue($result['changed']);
    $this->assertSame(['terrain_overrides', 'connectors_failed'], array_column($result['actions'], 'type'));
    $this->assertSame('persist_boom', $result['actions'][1]['message']);
    $lower = json_decode($state->rows[self::LOWER_DRAFT]['dungeon_payload'], TRUE);
    $this->assertSame('stairs', $lower['metadata']['district_hex_overrides']['lower-ground']['0:0']['terrain_type']);
    $this->assertNotSame([], $result['remaining_findings']);
    $this->assertContains(
      'district_level_transition_legacy_connector',
      array_column($result['remaining_findings'], 'code'),
    );
  }

  public function testRemediationRejectsInactiveAndStaleRevisions(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
    ]);
    $service = $this->service($state);

    try {
      $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT, 99);
      $this->fail('Expected stale revision conflict.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('revision_conflict', $exception->getMessage());
    }

    $state->rows[self::LOWER_DRAFT]['status'] = 'published';
    try {
      $service->remediateDistrictLevelTransitions(self::LOWER_DRAFT);
      $this->fail('Expected inactive draft rejection.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('dungeon_draft_not_active', $exception->getMessage());
    }
    $this->assertSame([], $state->applied);
    $this->assertSame([], $state->persisted);
  }

  public function testValidateAndStoreDraftRemediatesAndValidatesRefreshedRevision(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
    ]);
    $service = $this->service($state);
    $service->fake_remediation = TRUE;
    $service->on_remediate = static function (string $draft_id) use ($state): void {
      $state->rows[$draft_id]['revision'] = 2;
    };

    $service->validateAndStoreDraft(self::LOWER_DRAFT);

    $this->assertSame([[self::LOWER_DRAFT, NULL]], $service->remediation_calls);
    $this->assertSame([2], $service->validate_revisions);
    $this->assertSame(1, $state->update_count);
  }

  public function testValidateAndStoreDraftSkipsRemediationForNonActiveOrNonDistrictDrafts(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
    ]);
    $service = $this->service($state);
    $state->rows[self::LOWER_DRAFT]['status'] = 'published';
    $service->validateAndStoreDraft(self::LOWER_DRAFT);
    $this->assertSame([], $service->remediation_calls);
    $this->assertSame([1], $service->validate_revisions);

    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
      'kind' => 'dungeon',
    ]);
    $service = $this->service($state);
    $service->validateAndStoreDraft(self::LOWER_DRAFT);
    $this->assertSame([], $service->remediation_calls);
    $this->assertSame([1], $service->validate_revisions);
  }

  public function testValidateAndStoreDraftSwallowsRemediationFailure(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
    ]);
    $service = $this->service($state);
    $service->fail_remediation = TRUE;

    $service->validateAndStoreDraft(self::LOWER_DRAFT);

    $this->assertSame([[self::LOWER_DRAFT, NULL]], $service->remediation_calls);
    $this->assertSame([1], $service->validate_revisions);
    $this->assertSame(1, $state->update_count);
  }

  public function testPublishRejectsRevisionConflictBeforeRemediation(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
    ]);
    $state->rows[self::LOWER_DRAFT]['revision'] = 2;
    $service = $this->service($state);

    try {
      $service->publish(self::LOWER_DRAFT, 1, 1, ['version' => '1.0.0']);
      $this->fail('Expected revision conflict.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('revision_conflict', $exception->getMessage());
    }
    $this->assertSame([], $service->remediation_calls);
    $this->assertSame(1, $state->rollbacks);
  }

  public function testPublishRemediatesThenRechecksDungeonScope(): void {
    $state = $this->state([
      'lower_canonical' => TRUE,
      'upper_canonical' => TRUE,
    ]);
    $service = $this->service($state);
    $service->fake_remediation = TRUE;
    $service->on_remediate = static function (string $draft_id) use ($state): void {
      $row = &$state->rows[$draft_id];
      $payload = json_decode($row['dungeon_payload'], TRUE);
      $payload['dungeon_id'] = 'scope-other';
      $row['dungeon_payload'] = json_encode($payload, JSON_THROW_ON_ERROR);
      $row['revision'] = 2;
    };

    try {
      $service->publish(self::LOWER_DRAFT, 1, 1, ['version' => '1.0.0']);
      $this->fail('Expected publication scope rejection.');
    }
    catch (DungeonCommandRejectedException $exception) {
      $this->assertSame('connector_projection_failed', $exception->getMessage());
      $findings = $exception->getFindings();
      $this->assertSame('dungeon_id_scope_mismatch', $findings[0]['code']);
      $this->assertSame('scope-other', $findings[0]['subjects'][0]['dungeon_id']);
    }
    $this->assertSame([[self::LOWER_DRAFT, 1]], $service->remediation_calls);
    $this->assertSame(2, $state->draft_select_count);
    $this->assertSame(1, $state->rollbacks);
  }

  private function service(\stdClass $state): DistrictTransitionRemediationTestService {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(1);
    $account->method('hasPermission')->willReturn(FALSE);
    return new DistrictTransitionRemediationTestService(
      $this->database($state),
      $account,
      new Php(),
      new DefinitionSchemaValidator(),
      $this->createMock(CanonicalDefinitionService::class),
      dirname(__DIR__, 4) . '/config/schemas',
      $state,
    );
  }

  private function database(\stdClass $state): Connection {
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback(
      static fn(string $table, ?string $alias = NULL): DistrictTransitionFakeSelect => new DistrictTransitionFakeSelect(
        $table,
        static function (string $table, array $conditions) use ($state): array|false {
          if ($table === 'dungeoncrawler_content_dungeon_editor_drafts') {
            $state->draft_select_count++;
            $draft_id = (string) ($conditions['draft_id'] ?? '');
            return $state->rows[$draft_id] ?? FALSE;
          }
          if ($table === 'dungeoncrawler_content_dungeons') {
            $dungeon_id = (string) ($conditions['dungeon_id'] ?? '');
            return ['published_version_id' => $state->dungeon_published_versions[$dungeon_id] ?? NULL];
          }
          throw new \RuntimeException('Unexpected select table: ' . $table);
        },
      ),
    );
    $database->method('update')->willReturnCallback(
      static function (string $table, array $options = []) use ($state): DistrictTransitionFakeUpdate {
        $state->update_count++;
        return new DistrictTransitionFakeUpdate();
      },
    );
    $database->method('startTransaction')->willReturnCallback(
      static fn(): DistrictTransitionFakeTransaction => new DistrictTransitionFakeTransaction($state),
    );
    return $database;
  }

  private function state(array $options = []): \stdClass {
    $lower_canonical = (bool) ($options['lower_canonical'] ?? TRUE);
    $upper_canonical = (bool) ($options['upper_canonical'] ?? TRUE);
    $lower_stray = (bool) ($options['lower_stray'] ?? FALSE);
    $upper_offset_r = (int) ($options['upper_offset_r'] ?? 0);
    $kind = (string) ($options['kind'] ?? 'district');
    $cell = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $parent = H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION);
    $origin = H3SpatialHelper::h3CellCenter($parent);
    $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $cells = [];
    for ($q = 0; $q < DistrictTransitionRules::PATH_LENGTH; $q++) {
      $cells[] = H3SpatialHelper::h3CellAtOffset($anchor, $q, 0);
    }
    $lower_room = $this->room(
      'lower-room',
      $anchor,
      $lower_canonical ? 'stairs' : 'dirt',
      TRUE,
      $lower_stray,
      0,
      0,
    );
    $upper_room = $this->room(
      'upper-room',
      $anchor,
      $upper_canonical ? 'stairs' : 'dirt',
      FALSE,
      FALSE,
      0,
      $upper_offset_r,
    );
    $lower = $this->dungeon('lower-district', -1, $origin, 'lower-ground', 'lower-room', self::LOWER_VERSION, $kind);
    $upper = $this->dungeon('upper-district', 0, $origin, 'upper-ground', 'upper-room', self::UPPER_VERSION, $kind);

    $state = new \stdClass();
    $state->cells = $cells;
    $state->rooms = [
      self::LOWER_VERSION => $lower_room,
      self::UPPER_VERSION => $upper_room,
    ];
    $state->rows = [
      self::LOWER_DRAFT => $this->row(self::LOWER_DRAFT, 'lower-district', $lower),
      self::UPPER_DRAFT => $this->row(self::UPPER_DRAFT, 'upper-district', $upper),
    ];
    $state->draft_for_dungeon = [
      'lower-district' => self::LOWER_DRAFT,
      'upper-district' => self::UPPER_DRAFT,
    ];
    $state->published_dungeons = [];
    $state->dungeon_published_versions = [];
    $state->applied = [];
    $state->persisted = [];
    $state->fail_apply = [];
    $state->fail_persist = NULL;
    $state->draft_select_count = 0;
    $state->update_count = 0;
    $state->rollbacks = 0;

    $canonical = $this->canonicalConnectors($cells[DistrictTransitionRules::ANCHOR_INDEX], ['q' => 2, 'r' => 0]);
    $mode = (string) ($options['connectors'] ?? 'canonical');
    $state->connectors = match ($mode) {
      'missing' => [],
      'legacy' => array_map(static function (array $row): array {
        $row['connection_id'] = str_starts_with((string) $row['from_level_id'], '-') ? 'legacy-lower' : 'legacy-upper';
        $row['direction'] = 'bidirectional';
        return $row;
      }, $canonical),
      'extra' => array_merge($canonical, [array_replace($canonical[0], ['connection_id' => 'extra-row'])]),
      default => $canonical,
    };
    if (!empty($options['unrelated_connector'])) {
      $state->connectors[] = [
        'connection_id' => 'unrelated-conn',
        'world_id' => 'Forseti',
        'dungeon_id' => 'unrelated-a',
        'to_dungeon_id' => 'unrelated-b',
      ];
    }
    return $state;
  }

  private function canonicalConnectors(string $anchor_cell, array $anchor_hex): array {
    return [
      DistrictTransitionRules::expectedConnector(
        'Forseti',
        'lower-district',
        'lower-room',
        -1,
        $anchor_cell,
        'upper-district',
        'upper-room',
        0,
        $anchor_cell,
        $anchor_hex,
        $anchor_hex,
      ),
      DistrictTransitionRules::expectedConnector(
        'Forseti',
        'upper-district',
        'upper-room',
        0,
        $anchor_cell,
        'lower-district',
        'lower-room',
        -1,
        $anchor_cell,
        $anchor_hex,
        $anchor_hex,
      ),
    ];
  }

  private function row(string $draft_id, string $dungeon_id, array $dungeon): array {
    $payload = json_encode($dungeon, JSON_THROW_ON_ERROR);
    return [
      'draft_id' => $draft_id,
      'dungeon_id' => $dungeon_id,
      'base_version_id' => '',
      'revision' => 1,
      'status' => 'active',
      'dungeon_payload' => $payload,
      'payload_hash' => hash('sha256', $payload),
      'created_by' => 1,
      'updated_by' => 1,
      'created_at' => 0,
      'updated_at' => 0,
      'published_version_id' => '',
    ];
  }

  private function room(string $room_id, string $anchor, string $terrain, bool $lower, bool $stray, int $offset_q, int $offset_r): array {
    $hexes = [];
    $count = DistrictTransitionRules::PATH_LENGTH + ($stray ? 1 : 0);
    for ($index = 0; $index < $count; $index++) {
      $cell = H3SpatialHelper::h3CellAtOffset($anchor, $index + $offset_q, $offset_r);
      $hex = H3SpatialHelper::h3CellOffset($anchor, $cell);
      $cell_terrain = $index >= DistrictTransitionRules::PATH_LENGTH ? 'stairs' : $terrain;
      $hexes[] = $hex + [
        'terrain_type' => $cell_terrain,
        'elevation_ft' => $cell_terrain === 'stairs' ? ($lower ? 20 - (5 * $index) : -5 * $index) : 0,
      ];
    }
    return [
      'room_id' => $room_id,
      'room_type' => 'street',
      'metadata' => ['district_footprint_anchor' => $anchor],
      'hexes' => $hexes,
      'entry_ports' => [],
      'exit_ports' => [],
      'placements' => [],
    ];
  }

  private function dungeon(string $id, int $level, array $origin, string $placement_id, string $room_id, string $version_id, string $kind): array {
    return [
      'dungeon_id' => $id,
      'kind' => $kind,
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

final class DistrictTransitionFakeSelect {

  private array $conditions = [];

  public function __construct(
    private readonly string $table,
    private readonly \Closure $resolver,
  ) {}

  public function fields(string $table_alias, array $fields = []): static {
    return $this;
  }

  public function condition(string $field, mixed $value, ?string $operator = NULL): static {
    $this->conditions[$field] = $value;
    return $this;
  }

  public function forUpdate(): static {
    return $this;
  }

  public function execute(): static {
    return $this;
  }

  public function fetchAssoc(): array|false {
    return ($this->resolver)($this->table, $this->conditions);
  }

}

final class DistrictTransitionFakeUpdate {

  public function fields(array $fields = []): static {
    return $this;
  }

  public function condition(string $field, mixed $value, ?string $operator = NULL): static {
    return $this;
  }

  public function execute(): int {
    return 1;
  }

}

final class DistrictTransitionFakeTransaction {

  public function __construct(private readonly \stdClass $state) {}

  public function rollBack(): bool {
    $this->state->rollbacks++;
    return TRUE;
  }

}

final class DistrictTransitionRemediationTestService extends DungeonEditorService {

  public array $remediation_calls = [];
  public array $validate_revisions = [];
  public bool $fail_remediation = FALSE;
  public bool $fake_remediation = FALSE;
  public ?\Closure $on_remediate = NULL;

  public function __construct(
    Connection $database,
    AccountProxyInterface $account,
    Php $uuid,
    DefinitionSchemaValidator $validator,
    CanonicalDefinitionService $definitions,
    string $schema_directory,
    public \stdClass $state,
  ) {
    parent::__construct($database, $account, $uuid, $validator, $definitions, $schema_directory);
  }

  public function roomVersion(string $version_id): ?array {
    return $this->state->rooms[$version_id] ?? NULL;
  }

  public function remediateDistrictLevelTransitions(string $draft_id, ?int $expected_revision = NULL): array {
    $this->remediation_calls[] = [$draft_id, $expected_revision];
    if ($this->fail_remediation) {
      throw new \RuntimeException('remediation_failed');
    }
    if ($this->fake_remediation) {
      if ($this->on_remediate !== NULL) {
        ($this->on_remediate)($draft_id, $expected_revision);
      }
      return [
        'schema_version' => 'district-level-transition-remediation-v1',
        'draft_id' => $draft_id,
        'changed' => TRUE,
        'actions' => [],
        'revision_after' => (int) ($this->state->rows[$draft_id]['revision'] ?? 1),
        'remaining_findings' => [],
      ];
    }
    return parent::remediateDistrictLevelTransitions($draft_id, $expected_revision);
  }

  public function validateAggregate(array $draft, string $profile = 'editing', string $purpose = 'validation'): array {
    $this->validate_revisions[] = (int) ($draft['revision'] ?? 0);
    return [
      'validated_at' => gmdate(DATE_RFC3339),
      'profile' => $profile,
      'purpose' => $purpose,
      'findings' => [],
    ];
  }

  public function summarizeDraftState(array $draft, array $validation): array {
    return ['completion_percent' => 100];
  }

  protected function adjacentDistrictAggregates(array $dungeon): array {
    $current_id = (string) ($dungeon['dungeon_id'] ?? '');
    $other_id = $current_id === 'lower-district' ? 'upper-district' : 'lower-district';
    $draft_id = (string) ($this->state->draft_for_dungeon[$other_id] ?? '');
    if ($draft_id !== '' && isset($this->state->rows[$draft_id])) {
      return [[
        'draft_id' => $draft_id,
        'dungeon_id' => $other_id,
        'dungeon' => json_decode((string) $this->state->rows[$draft_id]['dungeon_payload'], TRUE),
      ]];
    }
    if (isset($this->state->published_dungeons[$other_id])) {
      return [[
        'draft_id' => '',
        'dungeon_id' => $other_id,
        'dungeon' => $this->state->published_dungeons[$other_id],
      ]];
    }
    return [];
  }

  protected function levelTransitionConnectorRows(
    string $world_id,
    string $current_dungeon_id,
    string $other_dungeon_id,
    int $current_level,
    int $other_level,
  ): array {
    return array_values(array_filter(
      $this->state->connectors,
      static fn(array $row): bool => ($row['connection_id'] ?? '') !== 'unrelated-conn'
        && (string) ($row['world_id'] ?? '') === $world_id,
    ));
  }

  protected function applyDistrictTransitionCommands(string $draft_id, array $commands): array {
    if (isset($this->state->fail_apply[$draft_id])) {
      throw new \RuntimeException((string) $this->state->fail_apply[$draft_id]);
    }
    $this->state->applied[] = ['draft_id' => $draft_id, 'commands' => $commands];
    $row = &$this->state->rows[$draft_id];
    $payload = json_decode((string) $row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($commands as $command) {
      if (($command['type'] ?? '') !== 'set_district_hex_properties' || (int) ($command['expected_revision'] ?? -1) !== (int) $row['revision']) {
        throw new \RuntimeException('invalid_test_command');
      }
      $command_payload = $command['payload'];
      $placement_id = (string) ($command_payload['placement_id'] ?? '');
      $key = (int) ($command_payload['q'] ?? 0) . ':' . (int) ($command_payload['r'] ?? 0);
      $existing = is_array($payload['metadata']['district_hex_overrides'][$placement_id][$key] ?? NULL)
        ? $payload['metadata']['district_hex_overrides'][$placement_id][$key]
        : [];
      $payload['metadata']['district_hex_overrides'][$placement_id][$key] = array_replace($existing, $command_payload['changes']);
    }
    $row['revision'] = (int) $row['revision'] + 1;
    $row['dungeon_payload'] = json_encode($payload, JSON_THROW_ON_ERROR);
    $row['payload_hash'] = hash('sha256', $row['dungeon_payload']);
    return ['applied_count' => count($commands), 'result_revision' => (int) $row['revision']];
  }

  protected function persistDistrictTransitionConnectors(array $delete_ids, array $upserts): array {
    if ($this->state->fail_persist !== NULL) {
      throw new \RuntimeException((string) $this->state->fail_persist);
    }
    $this->state->persisted[] = ['deletes' => $delete_ids, 'upserts' => $upserts];
    $rows = [];
    foreach ($this->state->connectors as $connector) {
      $rows[(string) $connector['connection_id']] = $connector;
    }
    foreach ($delete_ids as $delete_id) {
      unset($rows[(string) $delete_id]);
    }
    foreach ($upserts as $upsert) {
      $rows[(string) $upsert['connection_id']] = $upsert;
    }
    $this->state->connectors = array_values($rows);
    return ['deleted' => count($delete_ids), 'saved' => count($upserts)];
  }

}
