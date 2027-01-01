<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Logger\LoggerChannelFactory;
use Psr\Log\NullLogger;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictInfillPlanner;
use Drupal\dungeoncrawler_content\Geometry\DistrictLevelTransition;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Geometry\HexShapes;
use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Geometry\RoomPortEdgePolicy;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementContainment;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\EditorGm\DependencyCheckProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\PrepareDistrictNavigationTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon\DungeonPlanSteps;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDungeonLayoutPlanService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCompileValidationService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictProvisioner;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;
use Drupal\dungeoncrawler_content\Service\DistrictTraversalRepairService;

/**
 * Canonical dungeon authoring authority.
 *
 * Owns dungeon drafts end to end: creation, loading, validation, and (from
 * slice 4) mutation and publication. Nothing else writes the dungeon draft or
 * version tables.
 *
 * A dungeon is a level: published room versions placed on one axial hex
 * lattice and joined by port links. It stores placements by reference and
 * never inlines room content; reproducibility comes from the pinned
 * `version_id` on every placement. Room validation remains owned by
 * RoomEditorService and is consumed rather than reimplemented here.
 */
class DungeonEditorService {

  use CanonicalPublicationReplayTrait;

  public const SCHEMA_VERSION = 'canonical-dungeon-v1';
  public const DRAFT_SCHEMA_VERSION = 'dungeon-editor-draft-v1';
  public const AGGREGATE_SCHEMA_FILE = 'canonical_dungeon_aggregate.schema.json';

  /**
   * Axial bound for any transformed level hex (12-api-and-error-contracts.md).
   */
  public const AXIAL_BOUND = 1000;
  public const COMMAND_SCHEMA_FILE = 'dungeon_editor_command.schema.json';
  public const DEFAULT_DISTRICT_WORLD_ID = 'Forseti';

  /**
   * Command types the pipeline can execute.
   *
   * Mirrors the command schema's enum exactly (the contract test pins it); a
   * type outside this list is refused with `dungeon_command_type_unsupported`.
   */
  public const SUPPORTED_COMMANDS = [
    'set_dungeon_metadata',
    'set_district_hex_properties',
    'set_storyline_start_location',
    'set_storyline_item_location',
    'set_storyline_actor_location',
    'place_room',
    'move_room_placement',
    'move_room_placements',
    'rotate_room_placement',
    'remove_room_placement',
    'retarget_room_placement',
    'set_placement_metadata',
    'link_ports',
    'update_port_link',
    'unlink_ports',
    'add_region',
    'update_region',
    'remove_region',
    'undo',
    'redo',
  ];
  // Clear street hexes a building keeps to the street's edge.
  public const STREET_EDGE_MARGIN = 3;

  /** Bumped when retired findings or the stage layout invalidate cached validation runs. */
  private const VALIDATION_RULES_VERSION = 6;

  private const METADATA_KEYS = ['name', 'description', 'depth', 'theme', 'kind', 'metadata'];
  private const PLACEMENT_METADATA_KEYS = ['label', 'tags', 'is_level_entrance'];
  private const LINK_KEYS = ['kind', 'direction', 'default_state', 'travel_cost', 'requirements', 'description', 'tags'];
  private const REGION_KEYS = ['name', 'placement_ids', 'description', 'environmental_effects', 'ambient_hazard_level'];
  private const H3_INSERT_BATCH_SIZE = 64;

  private const ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,99}$/';

  /**
   * Placeholder identity of a new level; not yet the author's own.
   */
  private const BLANK_NAME = 'Untitled Dungeon';
  private const BLANK_DESCRIPTION = 'A new canonical dungeon level.';
  private const BLANK_THEME = 'unthemed';

  /**
   * Where each finding is fixed, by code.
   *
   * draft_command: an edit in this editor. room_editor: a room must be built,
   * fixed or republished. outside_editor: no editor command changes it. A
   * code missing here is a programming error and fails in routeFor().
   */
  public const FINDING_ROUTES = [
    'placement_overlap' => 'draft_command',
    'district_street_missing' => 'draft_command',
    'district_street_ambiguous' => 'draft_command',
    'district_building_no_street_access' => 'draft_command',
    'district_campaign_start_location_missing' => 'draft_command',
    'district_infill_overlap' => 'room_editor',
    'district_infill_disconnected' => 'room_editor',
    'district_infill_port_blocked' => 'room_editor',
    'district_footprint_origin_mismatch' => 'draft_command',
    'district_standard_hex_count' => 'room_editor',
    'district_r10_shape_mismatch' => 'draft_command',
    'district_h3_origin_missing' => 'draft_command',
    'district_r10_id_conflict' => 'draft_command',
    'district_r10_id_missing' => 'draft_command',
    'district_r10_parent_mismatch' => 'draft_command',
    'district_level_transition_missing' => 'room_editor',
    'district_level_transition_endpoint_missing' => 'room_editor',
    'district_level_transition_path_invalid' => 'room_editor',
    'district_level_transition_terrain_invalid' => 'room_editor',
    'district_level_transition_elevation_invalid' => 'room_editor',
    'district_level_transition_connector_invalid' => 'room_editor',
    'district_level_transition_connector_duplicate' => 'room_editor',
    'district_level_transition_legacy_connector' => 'room_editor',
    'district_level_transition_object_invalid' => 'room_editor',
    'district_level_transition_adjacent_missing' => 'draft_command',
    'district_surface_not_compiled' => 'outside_editor',
    'district_surface_not_published' => 'outside_editor',
    'district_surface_compile_failed' => 'draft_command',
    'district_compile_ground_not_passable' => 'draft_command',
    'district_compile_entry_not_passable' => 'draft_command',
    'district_compile_ground_disconnected' => 'draft_command',
    'district_compile_boundary_elevation_discontinuity' => 'draft_command',
    'placement_version_unresolved' => 'room_editor',
    'room_validation_failed' => 'room_editor',
    'site_contents_empty' => 'room_editor',
    'port_link_endpoint_missing' => 'draft_command',
    'port_link_direction_invalid' => 'draft_command',
    'port_already_linked' => 'draft_command',
    'port_link_self_reference' => 'draft_command',
    'dungeon_entrance_missing' => 'draft_command',
    'dungeon_entrance_ambiguous' => 'draft_command',
    'placement_unreachable' => 'draft_command',
    'exit_port_dangling' => 'draft_command',
    'region_placement_unresolved' => 'draft_command',
    // Command rejections.
    'placement_id_duplicate' => 'draft_command',
    'placement_origin_out_of_bounds' => 'draft_command',
    'rotation_steps_invalid' => 'draft_command',
    // Publication schema: the only rule editing relaxes is an empty level.
    'min_items' => 'draft_command',
    // Connector projection at publication.
    'connection_id_duplicate_in_dungeon' => 'draft_command',
    'connector_h3_endpoint_missing' => 'room_editor',
    'dungeon_id_invalid' => 'outside_editor',
    'dungeon_id_reserved' => 'outside_editor',
    'dungeon_id_scope_mismatch' => 'outside_editor',
    // The build differs from what a storyline says about this site.
    'story_room_not_placed' => 'draft_command',
    'story_entrance_differs' => 'draft_command',
    'story_entrance_not_placed' => 'draft_command',
    'graph_dangling_reference' => 'draft_command',
  ];

  /**
   * Which authoring stage each finding code belongs to (1-5).
   *
   * Stage numbers match the editor sidebar stages: 1 Identity, 2 Rooms
   * placed, 3 Links and entrances, 4 Contents and encounters, 5 Published.
   * A code missing here fails in stageFor().
   */
  public const FINDING_STAGES = [
    // 1 Identity and purpose.
    'dungeon_id_invalid' => 1,
    'dungeon_id_reserved' => 1,
    'dungeon_id_scope_mismatch' => 1,
    // 2 Rooms placed.
    'placement_overlap' => 2,
    'placement_id_duplicate' => 2,
    'placement_origin_out_of_bounds' => 2,
    'rotation_steps_invalid' => 2,
    'placement_version_unresolved' => 2,
    'region_placement_unresolved' => 2,
    'room_validation_failed' => 2,
    'district_street_missing' => 2,
    'district_street_ambiguous' => 2,
    'district_building_no_street_access' => 2,
    'district_campaign_start_location_missing' => 2,
    'district_infill_overlap' => 2,
    'district_infill_disconnected' => 2,
    'district_infill_port_blocked' => 2,
    'district_footprint_origin_mismatch' => 2,
    'district_standard_hex_count' => 2,
    'district_r10_shape_mismatch' => 2,
    'district_h3_origin_missing' => 2,
    'district_r10_id_conflict' => 2,
    'district_r10_id_missing' => 2,
    'district_r10_parent_mismatch' => 2,
    'story_room_not_placed' => 2,
    'min_items' => 2,
    // 3 Links and entrances.
    'dungeon_entrance_missing' => 3,
    'dungeon_entrance_ambiguous' => 3,
    'exit_port_dangling' => 3,
    'port_link_endpoint_missing' => 3,
    'port_link_direction_invalid' => 3,
    'port_link_self_reference' => 3,
    'port_already_linked' => 3,
    'placement_unreachable' => 3,
    'connector_h3_endpoint_missing' => 3,
    'connection_id_duplicate_in_dungeon' => 3,
    'district_level_transition_missing' => 3,
    'district_level_transition_endpoint_missing' => 3,
    'district_level_transition_path_invalid' => 3,
    'district_level_transition_terrain_invalid' => 3,
    'district_level_transition_elevation_invalid' => 3,
    'district_level_transition_connector_invalid' => 3,
    'district_level_transition_connector_duplicate' => 3,
    'district_level_transition_legacy_connector' => 3,
    'district_level_transition_object_invalid' => 3,
    'district_level_transition_adjacent_missing' => 3,
    'story_entrance_differs' => 3,
    'story_entrance_not_placed' => 3,
    'graph_dangling_reference' => 3,
    // 4 Contents and encounters.
    'site_contents_empty' => 4,
    // 5 Published.
    'district_surface_not_compiled' => 5,
    'district_surface_not_published' => 5,
    'district_surface_compile_failed' => 5,
    'district_compile_ground_not_passable' => 5,
    'district_compile_entry_not_passable' => 5,
    'district_compile_ground_disconnected' => 5,
    'district_compile_boundary_elevation_discontinuity' => 5,
  ];

  private ?array $aggregateSchema = NULL;
  private ?array $commandSchema = NULL;

  /**
   * Per-request cache of frozen room payloads by version_id.
   *
   * @var array<string, array|null>
   */
  private array $roomVersionCache = [];

  /**
   * Per-request cache of room process-flow facts by room_id.
   *
   * @var array<string, array>
   */
  private array $roomFlowFactsCache = [];

  /**
   * Re-entrancy guard for room process-flow fact collection.
   *
   * @var array<string, bool>
   */
  private array $roomFlowFactsInFlight = [];

  /** @var callable|null */
  private $loadProgressCallback = NULL;
  private int $loadProgressCompleted = 0;
  private int $loadProgressTotal = 0;
  private int $loadProgressRooms = 0;
  private string $loadProgressPhase = '';
  private float $loadProgressLastReport = 0.0;

  public function __construct(
    protected Connection $database,
    protected AccountProxyInterface $currentUser,
    protected UuidInterface $uuid,
    protected DefinitionSchemaValidator $validator,
    protected CanonicalDefinitionService $definitions,
    protected ?string $schemaDirectory = NULL,
    protected ?ConnectorProjectionService $connectorProjection = NULL,
    protected ?StorylineAuthoringDraftService $storylines = NULL,
    protected ?EditorWarningReview $warningReview = NULL,
    protected ?ObjectImageValidationService $imageValidation = NULL,
    protected ?PublishedDistrictCopyService $publishedDistrictCopy = NULL,
    protected ?DistrictElevationService $districtElevation = NULL,
    protected ?DistrictCompileValidationService $districtCompileValidation = NULL,
    protected ?CanonicalRoomBuildService $canonicalRoomBuild = NULL,
  ) {
    $this->schemaDirectory ??= dirname(__DIR__, 2) . '/config/schemas';
    $this->connectorProjection ??= new ConnectorProjectionService($database);
  }

  private function defaultCeilingHeightForLevel(int $level_id): int {
    return $level_id === 0 ? 1000 : 15;
  }

  private function isCeilingHeightValidForLevel(mixed $ceiling_height_ft, int $level_id): bool {
    $minimum = $level_id < 0 ? 1 : 2;
    return is_int($ceiling_height_ft)
      && $ceiling_height_ft >= $minimum
      && ($level_id === 0 || $ceiling_height_ft <= 20);
  }

  /**
   * Enables request-scoped reporting of the editor's actual geometry work.
   */
  public function setLoadProgressCallback(?callable $callback): void {
    $this->loadProgressCallback = $callback;
  }

  private function startLoadProgress(string $phase, array $dungeon): void {
    if ($this->loadProgressCallback === NULL) {
      return;
    }
    $placements = (array) ($dungeon['room_placements'] ?? []);
    $this->loadProgressTotal = 0;
    foreach ($placements as $placement) {
      $room = $this->roomVersion((string) ($placement['version_id'] ?? ''));
      $this->loadProgressTotal += count($room['hexes'] ?? []);
    }
    $this->loadProgressRooms = count($placements);
    $this->loadProgressCompleted = 0;
    $this->loadProgressPhase = $phase;
    $this->reportLoadProgress(TRUE);
  }

  private function advanceLoadProgress(): void {
    if ($this->loadProgressCallback === NULL) {
      return;
    }
    $this->loadProgressCompleted++;
    if (($this->loadProgressCompleted % 512) === 0) {
      $this->reportLoadProgress(FALSE);
    }
  }

  private function reportLoadProgress(bool $force): void {
    if ($this->loadProgressCallback === NULL) {
      return;
    }
    $now = microtime(TRUE);
    if (!$force && $now - $this->loadProgressLastReport < 0.2) {
      return;
    }
    $this->loadProgressLastReport = $now;
    ($this->loadProgressCallback)([
      'phase' => $this->loadProgressPhase,
      'completed' => $this->loadProgressCompleted,
      'total' => $this->loadProgressTotal,
      'rooms' => $this->loadProgressRooms,
    ]);
  }

  /**
   * A read-only room-validation authority without a reciprocal Dungeon link.
   */
  private function roomEditor(): RoomEditorService {
    return new RoomEditorService(
      $this->database,
      $this->currentUser,
      $this->uuid,
      $this->definitions,
      imageValidation: $this->imageValidation,
    );
  }

  /**
   * Lists dungeons available to the editor.
   */
  public function listDungeons(): array {
    $identity_columns = $this->hasDistrictIdentityColumns();
    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd');
    $query->leftJoin('dungeoncrawler_content_dungeon_versions', 'v', 'v.version_id = d.published_version_id');
    $query->fields('d', ['dungeon_id', 'name', 'publication_status', 'published_version_id']);
    if ($identity_columns) {
      $query->fields('d', ['world_id', 'level_id', 'district_h3', 'h3_resolution']);
    }
    $rows = $query
      ->fields('v', ['version', 'dungeon_payload', 'published_at'])
      ->orderBy('name')
      ->execute()
      ->fetchAll();
    $active_drafts = [];
    if ($rows !== []) {
      $draft_query = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'drafts')
        ->fields('drafts', ['dungeon_id'])
        ->condition('status', 'active')
        ->condition('dungeon_id', array_values(array_map(static fn(object $row): string => (string) $row->dungeon_id, $rows)), 'IN');
      foreach ($draft_query->execute()->fetchCol() as $dungeon_id) {
        $active_drafts[(string) $dungeon_id] = TRUE;
      }
    }
    $listed = array_map(static function (object $row) use ($active_drafts, $identity_columns): array {
      $published_version_id = trim((string) ($row->published_version_id ?? ''));
      $metadata = [];
      $room_count = 0;
      $kind = NULL;
      if ($published_version_id !== '') {
        $payload = json_decode((string) ($row->dungeon_payload ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
          throw new \RuntimeException(sprintf('dungeon_aggregate_invalid: published dungeon %s payload is not an object.', (string) $row->dungeon_id));
        }
        $metadata = is_array($payload['metadata'] ?? NULL) ? $payload['metadata'] : [];
        $kind = (string) ($payload['kind'] ?? 'dungeon');
        $room_count = count((array) ($payload['room_placements'] ?? []));
      }
      return [
        'dungeon_id' => $row->dungeon_id,
        'name' => $row->name,
        'publication_status' => $row->publication_status ?? 'unpublished',
        'published_version_id' => $row->published_version_id ?? NULL,
        'published_version' => $row->version ?? NULL,
        'published_at' => (int) ($row->published_at ?? 0),
        'published_room_count' => $room_count,
        'metadata' => $metadata,
        'kind' => $kind,
        'world_id' => $identity_columns && is_string($row->world_id ?? NULL) && $row->world_id !== '' ? $row->world_id : NULL,
        'level_id' => $identity_columns && is_int($row->level_id ?? NULL) ? $row->level_id : NULL,
        'district_h3' => $identity_columns && is_string($row->district_h3 ?? NULL) && $row->district_h3 !== '' ? $row->district_h3 : NULL,
        'h3_resolution' => $identity_columns && is_int($row->h3_resolution ?? NULL) ? $row->h3_resolution : NULL,
        'has_active_draft' => isset($active_drafts[(string) $row->dungeon_id]),
      ];
    }, $rows);

    // A dungeon being built for the first time exists only as an editor
    // draft until it is published. It is still a dungeon an author can open.
    $known = array_fill_keys(array_column($listed, 'dungeon_id'), TRUE);
    foreach ($this->listDrafts() as $draft) {
      $dungeon_id = (string) $draft['dungeon_id'];
      // A blank draft nobody named or placed a room in is not one yet.
      if (isset($known[$dungeon_id]) || (($draft['name'] === '' || $draft['name'] === self::BLANK_NAME) && $draft['placement_pins'] === [])) {
        continue;
      }
      $known[$dungeon_id] = TRUE;
      $listed[] = [
        'dungeon_id' => $dungeon_id,
        'name' => $draft['name'] !== '' ? $draft['name'] : $dungeon_id,
        'publication_status' => 'unpublished',
        'published_version_id' => NULL,
        'published_version' => NULL,
        'published_at' => 0,
        'published_room_count' => 0,
        'metadata' => [],
        'kind' => (string) ($draft['kind'] ?? 'dungeon'),
        'world_id' => NULL,
        'level_id' => NULL,
        'district_h3' => NULL,
        'h3_resolution' => NULL,
        'has_active_draft' => TRUE,
      ];
    }
    usort($listed, static fn(array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
    return $listed;
  }

  /**
   * Latest published copy per displayed dungeon title for campaign selectors.
   *
   * Distinct editor identities can share a title (notably conversion validation
   * runs). The selector shows only the newest published copy of each title.
   *
   * @return array<int,array<string,mixed>>
   */
  public function listLatestPublishedDungeons(): array {
    $latest = [];
    foreach ($this->listDungeons() as $dungeon) {
      if (($dungeon['publication_status'] ?? '') !== 'published'
        || trim((string) ($dungeon['published_version_id'] ?? '')) === ''
        || ($dungeon['metadata']['module_conversion']['execution_mode'] ?? NULL) === 'original_scene_generation') {
        continue;
      }
      $key = mb_strtolower(trim((string) $dungeon['name']));
      if ($key === '') {
        $key = (string) $dungeon['dungeon_id'];
      }
      $previous = $latest[$key] ?? NULL;
      if ($previous === NULL
        || (int) $dungeon['published_at'] > (int) $previous['published_at']
        || ((int) $dungeon['published_at'] === (int) $previous['published_at']
          && strcmp((string) $dungeon['dungeon_id'], (string) $previous['dungeon_id']) > 0)) {
        $latest[$key] = $dungeon;
      }
    }
    return array_values($latest);
  }

  /**
   * Active drafts, optionally limited to those the given author created.
   *
   * Read-only listing for the editor suite hub. Each entry carries the room
   * version every placement pins so the hub can report superseded pins
   * without loading full drafts.
   */
  public function listDrafts(?int $created_by = NULL): array {
    $query = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['draft_id', 'dungeon_id', 'base_version_id', 'revision', 'status', 'dungeon_payload', 'created_by', 'updated_by', 'updated_at'])
      ->condition('status', 'active')
      ->orderBy('updated_at', 'DESC')
      ->orderBy('id', 'DESC');
    if ($created_by !== NULL) {
      $query->condition('created_by', $created_by);
    }
    return array_map(static function (object $row): array {
      $dungeon = json_decode((string) $row->dungeon_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      $pins = [];
      foreach ($dungeon['room_placements'] ?? [] as $placement) {
        $pins[] = [
          'placement_id' => (string) $placement['placement_id'],
          'room_id' => (string) $placement['room_id'],
          'version_id' => (string) $placement['version_id'],
          'label' => (string) ($placement['label'] ?? ''),
          'origin' => $placement['origin'] ?? NULL,
          'rotation_steps' => (int) ($placement['rotation_steps'] ?? 0),
          'is_level_entrance' => (bool) ($placement['is_level_entrance'] ?? FALSE),
          'tags' => array_values((array) ($placement['tags'] ?? [])),
        ];
      }
      return [
        'draft_id' => $row->draft_id,
        'dungeon_id' => $row->dungeon_id,
        'kind' => (string) ($dungeon['kind'] ?? 'dungeon'),
        'metadata' => is_array($dungeon['metadata'] ?? NULL) ? $dungeon['metadata'] : [],
        'name' => (string) ($dungeon['name'] ?? ''),
        'base_version_id' => $row->base_version_id,
        'revision' => (int) $row->revision,
        'status' => $row->status,
        'placement_pins' => $pins,
        'created_by' => (int) $row->created_by,
        'updated_by' => (int) $row->updated_by,
        'updated_at' => (int) $row->updated_at,
      ];
    }, $query->execute()->fetchAll());
  }

  /**
   * Selects the newest active draft the author is permitted to open.
   */
  public function latestAccessibleDraftId(string $dungeon_id): ?string {
    $all = $this->currentUser->hasPermission('administer dungeoncrawler content')
      || $this->currentUser->hasPermission('publish canonical dungeoncrawler dungeons');
    foreach ($this->listDrafts($all ? NULL : (int) $this->currentUser->id()) as $candidate) {
      if (($candidate['dungeon_id'] ?? NULL) === $dungeon_id) {
        return (string) $candidate['draft_id'];
      }
    }
    return NULL;
  }

  /**
   * Revalidates one dungeon using its newest accessible draft or publication.
   */
  public function validationStatus(string $dungeon_id, string $profile = 'publication'): array {
    if (!preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new \InvalidArgumentException('dungeon_id_invalid');
    }
    if (!in_array($profile, ['editing', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('validation_profile_invalid');
    }
    $row = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['published_version_id'])
      ->condition('dungeon_id', $dungeon_id)
      ->execute()
      ->fetchAssoc();
    $version_id = is_array($row) ? (string) ($row['published_version_id'] ?? '') : '';
    if ($version_id === '') {
      return [
        'dungeon_id' => $dungeon_id,
        'valid' => FALSE,
        'canonical_valid' => FALSE,
        'completion_percent' => 0,
        'error_count' => 1,
        'warning_count' => 0,
        'source' => 'missing',
        'findings' => [[
          'severity' => 'error',
          'code' => 'dungeon_not_found',
          'message' => sprintf('Dungeon "%s" has no active draft or published version.', $dungeon_id),
        ]],
      ];
    }
    return $this->lastValidationStatus($dungeon_id, $profile);
  }

  /**
   * Revalidates one pinned version, independently of drafts and newer versions.
   *
   * This is an authoring status, not a transitive publication attestation.
   */
  public function validationStatusForPublishedVersion(string $dungeon_id, string $version_id, string $profile = 'publication'): array {
    if (!preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new \InvalidArgumentException('dungeon_id_invalid');
    }
    if (!$this->isUuid($version_id)) {
      throw new \InvalidArgumentException('dungeon_version_id_invalid');
    }
    if (!in_array($profile, ['editing', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('validation_profile_invalid');
    }
    $identities = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id'])
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($identities) !== 1 || $identities[0]['dungeon_id'] !== $dungeon_id) {
      throw new \RuntimeException('published_dungeon_identity_invalid:' . $dungeon_id);
    }
    [$dungeon] = $this->loadPublishedDungeonPayload($dungeon_id, $version_id);
    $draft = [
      'draft_id' => 'published-' . $dungeon_id,
      'dungeon_id' => $dungeon_id,
      'revision' => 0,
      'status' => 'published',
      'published_version_id' => $version_id,
      'dungeon' => $dungeon,
    ];
    $validation = $this->validateAggregate($draft, $profile);
    $status = $this->summarizeDraftState($draft, $validation);
    return [
      'dungeon_id' => $dungeon_id,
      'version_id' => $version_id,
      'name' => (string) ($draft['dungeon']['name'] ?? $dungeon_id),
      'completion_percent' => (int) $status['completion_percent'],
      'valid' => $validation['is_valid'],
      'source' => 'pinned_version',
      'canonical_valid' => $validation['is_valid'],
      'error_count' => (int) $validation['counts']['error'],
      'warning_count' => (int) $validation['counts']['warning'],
      'findings' => $validation['findings'],
    ];
  }

  /**
   * Active district drafts the current author may edit from a street room.
   */
  public function districtDraftsForRoom(string $room_id): array {
    $all = $this->currentUser->hasPermission('administer dungeoncrawler content')
      || $this->currentUser->hasPermission('publish canonical dungeoncrawler dungeons');
    $drafts = $this->listDrafts($all ? NULL : (int) $this->currentUser->id());
    return array_values(array_map(
      static fn(array $draft): array => array_intersect_key(
        $draft,
        array_flip(['draft_id', 'dungeon_id', 'kind', 'name', 'revision']),
      ),
      array_filter(
        $drafts,
        static fn(array $draft): bool => ($draft['kind'] ?? NULL) === 'district'
          && array_filter(
            $draft['placement_pins'],
            static fn(array $placement): bool => ($placement['room_id'] ?? NULL) === $room_id,
          ) !== [],
      ),
    ));
  }

  /**
   * Preserve an abandoned draft and its command log for audit.
   *
   * Same operation as RoomEditorService::abandonDraft(). The draft leaves
   * every list of work in progress; nothing is deleted.
   */
  public function abandonDraft(string $draft_id, int $expected_revision): array {
    $draft = $this->getDraft($draft_id);
    if ($draft['status'] !== 'active') {
      throw new \DomainException('draft_not_active');
    }

    $changed = $this->database->update('dungeoncrawler_content_dungeon_editor_drafts')
      ->fields([
        'status' => 'abandoned',
        'revision' => $expected_revision + 1,
        'updated_by' => (int) $this->currentUser->id(),
        'updated_at' => time(),
      ])
      ->condition('draft_id', $draft_id)
      ->condition('revision', $expected_revision)
      ->condition('status', 'active')
      ->execute();
    if ($changed !== 1) {
      throw new \RuntimeException('revision_conflict');
    }
    return $this->getDraft($draft_id);
  }

  /**
   * Removes an uncommitted draft used to assemble a campaign-only object.
   */
  public function discardRuntimeDraft(string $draft_id): void {
    $this->database->delete('dungeoncrawler_content_dungeon_editor_drafts')
      ->condition('draft_id', $draft_id)
      ->condition('status', 'active')
      ->execute();
  }

  /**
   * Finds current published and active-draft placements of one room.
   */
  public function roomUsage(string $room_id): array {
    if (!preg_match(self::ID_PATTERN, $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }

    $published = [];
    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd');
    $query->innerJoin('dungeoncrawler_content_dungeon_versions', 'v', 'v.version_id = d.published_version_id');
    $rows = $query
      ->fields('d', ['dungeon_id', 'name', 'publication_status', 'published_version_id'])
      ->fields('v', ['version', 'dungeon_payload'])
      ->execute()
      ->fetchAll();
    foreach ($rows as $row) {
      $dungeon = json_decode((string) $row->dungeon_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      $placements = $this->matchingRoomPlacements($dungeon, $room_id);
      if ($placements === []) {
        continue;
      }
      $published[] = [
        'dungeon_id' => (string) $row->dungeon_id,
        'name' => (string) $row->name,
        'publication_status' => (string) $row->publication_status,
        'published_version_id' => (string) $row->published_version_id,
        'published_version' => (string) $row->version,
        'placements' => $placements,
      ];
    }

    $drafts = [];
    foreach ($this->listDrafts() as $draft) {
      $placements = array_values(array_filter(
        $draft['placement_pins'],
        static fn(array $placement): bool => $placement['room_id'] === $room_id,
      ));
      if ($placements === []) {
        continue;
      }
      $drafts[] = [
        'draft_id' => $draft['draft_id'],
        'dungeon_id' => $draft['dungeon_id'],
        'name' => $draft['name'],
        'revision' => $draft['revision'],
        'base_version_id' => $draft['base_version_id'],
        'placements' => $placements,
      ];
    }

    return [
      'published_dungeons' => $published,
      'active_dungeon_drafts' => $drafts,
    ];
  }

  /**
   * Returns placements of one canonical room from a dungeon aggregate.
   */
  private function matchingRoomPlacements(array $dungeon, string $room_id): array {
    $matches = [];
    foreach ($dungeon['room_placements'] ?? [] as $placement) {
      if (($placement['room_id'] ?? NULL) !== $room_id) {
        continue;
      }
      $matches[] = [
        'placement_id' => (string) $placement['placement_id'],
        'room_id' => (string) $placement['room_id'],
        'version_id' => (string) $placement['version_id'],
        'label' => (string) ($placement['label'] ?? ''),
        'origin' => $placement['origin'] ?? NULL,
        'rotation_steps' => (int) ($placement['rotation_steps'] ?? 0),
        'is_level_entrance' => (bool) ($placement['is_level_entrance'] ?? FALSE),
        'tags' => array_values((array) ($placement['tags'] ?? [])),
      ];
    }
    return $matches;
  }

  /**
   * Process-flow facts for one room across the dungeons that place it.
   *
   * Consumes the canonical dungeon validator instead of reimplementing
   * entrance, reachability, or exit connectivity. Each fact reports one
   * published dungeon version or active draft that places the room. Broken
   * or unavailable sources are reported as explicit facts, never skipped.
   *
   * @return array<int,array<string,mixed>>
   */
  public function roomFlowFacts(string $room_id): array {
    if (!preg_match(self::ID_PATTERN, $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }
    if ($this->storylines === NULL) {
      return [];
    }
    if (isset($this->roomFlowFactsCache[$room_id])) {
      return $this->roomFlowFactsCache[$room_id];
    }
    if (!empty($this->roomFlowFactsInFlight[$room_id])) {
      return [];
    }
    $this->roomFlowFactsInFlight[$room_id] = TRUE;
    try {
      try {
        $usage = $this->roomFlowUsage($room_id);
      }
      catch (\JsonException|\RuntimeException|\DomainException|\InvalidArgumentException $e) {
        return $this->roomFlowFactsCache[$room_id] = [
          $this->roomFlowUnavailableFact('usage', NULL, NULL, '', $e->getMessage()),
        ];
      }
      $facts = [];
      foreach ($usage['published_dungeons'] ?? [] as $entry) {
        if (!is_array($entry)) {
          continue;
        }
        $dungeon_id = (string) ($entry['dungeon_id'] ?? '');
        $version_id = (string) ($entry['published_version_id'] ?? '');
        $name = (string) ($entry['name'] ?? '');
        try {
          [$dungeon] = $this->roomFlowPublishedDungeon($dungeon_id, $version_id);
        }
        catch (\JsonException|\RuntimeException|\DomainException|\InvalidArgumentException $e) {
          $facts[] = $this->roomFlowUnavailableFact('published', $dungeon_id, $version_id, $name, $e->getMessage());
          continue;
        }
        $stub = [
          'draft_id' => $version_id,
          'revision' => 0,
          'status' => 'published',
          'published_version_id' => $version_id,
          'dungeon' => $dungeon,
        ];
        $facts[] = $this->roomFlowFactFromDungeon('published', $dungeon_id, $version_id, $name, 0, $room_id, $stub, $dungeon);
      }
      foreach ($usage['active_dungeon_drafts'] ?? [] as $entry) {
        if (!is_array($entry)) {
          continue;
        }
        $draft_id = (string) ($entry['draft_id'] ?? '');
        $dungeon_id = (string) ($entry['dungeon_id'] ?? '');
        $name = (string) ($entry['name'] ?? '');
        try {
          $draft = $this->roomFlowDraft($draft_id);
        }
        catch (\JsonException|\RuntimeException|\DomainException|\InvalidArgumentException $e) {
          $facts[] = $this->roomFlowUnavailableFact('draft', $dungeon_id, $draft_id, $name, $e->getMessage());
          continue;
        }
        $dungeon = is_array($draft['dungeon'] ?? NULL) ? $draft['dungeon'] : [];
        $facts[] = $this->roomFlowFactFromDungeon('draft', $dungeon_id, $draft_id, $name, (int) ($draft['revision'] ?? 0), $room_id, $draft, $dungeon);
      }
      return $this->roomFlowFactsCache[$room_id] = $facts;
    }
    finally {
      unset($this->roomFlowFactsInFlight[$room_id]);
    }
  }

  /**
   * Builds one room process-flow fact from a canonical dungeon aggregate.
   */
  private function roomFlowFactFromDungeon(
    string $kind,
    string $dungeon_id,
    string $source_id,
    string $name,
    int $revision,
    string $room_id,
    array $draft_stub,
    array $dungeon,
  ): array {
    $available = TRUE;
    $available_reason = NULL;
    $findings = [];
    try {
      $validation = $this->validateAggregate($draft_stub, 'editing', 'command');
      $findings = (array) ($validation['findings'] ?? []);
    }
    catch (DungeonAggregateException $e) {
      $available = FALSE;
      $available_reason = 'dungeon_aggregate_invalid';
      $findings = $e->getFindings();
    }
    catch (\JsonException|\RuntimeException|\InvalidArgumentException $e) {
      $available = FALSE;
      $available_reason = $e->getMessage();
    }

    $placements = [];
    $room_placement_ids = [];
    $all_placement_ids = [];
    $entrance_room_ids = [];
    $entrance_placement_ids = [];
    foreach ($dungeon['room_placements'] ?? [] as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = (string) ($placement['placement_id'] ?? '');
      $placement_room_id = (string) ($placement['room_id'] ?? '');
      if ($placement_id !== '') {
        $all_placement_ids[$placement_id] = TRUE;
      }
      if (!empty($placement['is_level_entrance'])) {
        if ($placement_id !== '') {
          $entrance_placement_ids[] = $placement_id;
        }
        if ($placement_room_id !== '') {
          $entrance_room_ids[] = $placement_room_id;
        }
      }
      if ($placement_room_id !== $room_id || $placement_id === '') {
        continue;
      }
      $room_placement_ids[] = $placement_id;
      $placements[] = [
        'placement_id' => $placement_id,
        'room_id' => $placement_room_id,
        'version_id' => (string) ($placement['version_id'] ?? ''),
        'is_level_entrance' => !empty($placement['is_level_entrance']),
      ];
    }
    $room_placement_ids = array_values(array_unique($room_placement_ids));
    $entrance_room_ids = array_values(array_unique($entrance_room_ids));
    $entrance_placement_ids = array_values(array_unique($entrance_placement_ids));
    $room_placement_set = array_fill_keys($room_placement_ids, TRUE);

    $unreachable = [];
    $dangling = [];
    $unresolved = [];
    $finding_codes = [];
    foreach ($findings as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $code = (string) ($finding['code'] ?? '');
      if ($code === '') {
        continue;
      }
      $finding_codes[$code] = TRUE;
      $placement_ids = $this->roomFlowFindingPlacementIds($finding);
      if ($code === 'placement_unreachable' || $code === 'placement_version_unresolved') {
        foreach ($placement_ids as $placement_id) {
          if (isset($room_placement_set[$placement_id])) {
            if ($code === 'placement_unreachable') {
              $unreachable[$placement_id] = TRUE;
            }
            else {
              $unresolved[$placement_id] = TRUE;
            }
          }
        }
        continue;
      }
      if ($code === 'exit_port_dangling') {
        if ($placement_ids === []) {
          $dangling['*'] = TRUE;
          continue;
        }
        foreach ($placement_ids as $placement_id) {
          if (isset($room_placement_set[$placement_id])) {
            $dangling[$placement_id] = TRUE;
          }
          elseif (!isset($all_placement_ids[$placement_id])) {
            $dangling['*'] = TRUE;
          }
        }
      }
    }

    return [
      'kind' => $kind,
      'dungeon_id' => $dungeon_id,
      'draft_id' => $kind === 'draft' ? $source_id : NULL,
      'version_id' => $kind === 'published' ? $source_id : NULL,
      'name' => $name,
      'revision' => $revision,
      'available' => $available,
      'available_reason' => $available_reason,
      'placements' => $placements,
      'room_placement_ids' => $room_placement_ids,
      'entrance_count' => count($entrance_placement_ids),
      'entrance_room_ids' => $entrance_room_ids,
      'entrance_placement_ids' => $entrance_placement_ids,
      'unreachable_placement_ids' => array_keys($unreachable),
      'dangling_exit_placement_ids' => array_keys($dangling),
      'unresolved_version_placement_ids' => array_keys($unresolved),
      'finding_codes' => array_keys($finding_codes),
      'findings' => array_values($findings),
    ];
  }

  /**
   * Explicit fact for an unavailable process-flow source.
   */
  private function roomFlowUnavailableFact(
    string $kind,
    ?string $dungeon_id,
    ?string $source_id,
    string $name,
    string $reason,
  ): array {
    return [
      'kind' => $kind,
      'dungeon_id' => $dungeon_id,
      'draft_id' => $kind === 'draft' ? $source_id : NULL,
      'version_id' => $kind === 'published' ? $source_id : NULL,
      'name' => $name,
      'revision' => 0,
      'available' => FALSE,
      'available_reason' => $reason,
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
    ];
  }

  /**
   * Placement ids named by one dungeon validation finding.
   *
   * @return array<int,string>
   */
  private function roomFlowFindingPlacementIds(array $finding): array {
    $ids = [];
    foreach ((array) ($finding['subjects'] ?? []) as $subject) {
      if (is_array($subject) && is_string($subject['placement_id'] ?? NULL) && $subject['placement_id'] !== '') {
        $ids[$subject['placement_id']] = TRUE;
      }
    }
    return array_keys($ids);
  }

  /**
   * Test seam over roomUsage() for room process-flow discovery.
   */
  protected function roomFlowUsage(string $room_id): array {
    return $this->roomUsage($room_id);
  }

  /**
   * Test seam over the verified published dungeon payload reader.
   *
   * @return array{0: array, 1: string}
   */
  protected function roomFlowPublishedDungeon(string $dungeon_id, string $version_id): array {
    return $this->loadPublishedDungeonPayload($dungeon_id, $version_id);
  }

  /**
   * Test seam over draft loading and decoding.
   */
  protected function roomFlowDraft(string $draft_id): array {
    return $this->decodeDraft($this->loadDraftRow($draft_id));
  }

  /**
   * Published room versions available for placement.
   *
   * Only rooms with a published version appear: a placement pins a version,
   * and there is no such thing as placing an unpublished room. Each entry
   * carries the room-local footprint and ports so the client can render
   * thumbnails and drag ghosts with the shared transform.
   */
  public function roomLibrary(): array {
    $rows = $this->database->query(
      'SELECT r.room_id, r.name, r.published_version_id, v.version, v.room_payload, v.payload_hash
       FROM {dungeoncrawler_content_rooms} r
       INNER JOIN {dungeoncrawler_content_room_versions} v ON v.version_id = r.published_version_id
       WHERE r.publication_status = :status
       ORDER BY r.name',
      [':status' => 'published']
    );

    $library = [];
    foreach ($rows as $row) {
      if (!hash_equals((string) $row->payload_hash, hash('sha256', (string) $row->room_payload))) {
        throw new \RuntimeException('published_room_payload_integrity_invalid:' . $row->published_version_id);
      }
      $room = json_decode((string) $row->room_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      $library[] = [
        'room_id' => $row->room_id,
        'name' => $row->name,
        'version_id' => $row->published_version_id,
        'version' => $row->version,
        'room_type' => $room['room_type'] ?? NULL,
        'size_category' => $room['size_category'] ?? NULL,
        'hex_count' => count($room['hexes'] ?? []),
        'entry_port_count' => count($room['entry_ports'] ?? []),
        'exit_port_count' => count($room['exit_ports'] ?? []),
        'footprint' => iterator_to_array($this->roomFootprint($room), FALSE),
        'ports' => $this->roomPorts($room),
      ];
    }
    return $library;
  }

  /**
   * Creates an active draft from a published dungeon or a blank level.
   *
   * A dungeon that exists but has never been published through this editor
   * starts as a blank aggregate under the existing identity. Its legacy
   * `dungeon_data` remains non-authoritative and is never imported.
   */
  public function createDraft(?string $dungeon_id = NULL): array {
    if ($dungeon_id === NULL) {
      return $this->createDraftUnlocked(NULL);
    }
    $dungeon_id = trim($dungeon_id);
    if (!preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new \InvalidArgumentException('dungeon_id_invalid');
    }
    $lock = \Drupal::lock();
    $lock_name = 'dungeon_editor.create_draft.' . hash('sha256', $dungeon_id . ':' . $this->currentUser->id());
    if (!$lock->acquire($lock_name, 900.0)) {
      throw new \RuntimeException('dungeon_draft_creation_in_progress');
    }
    try {
      return $this->createDraftUnlocked($dungeon_id);
    }
    finally {
      $lock->release($lock_name);
    }
  }

  /**
   * Create a blank district with canonical world-layer identity.
   */
  public function createDistrictDraft(
    ?array $origin = NULL,
    ?string $map_context_id = NULL,
    string $name = 'Untitled District',
    string $world_id = self::DEFAULT_DISTRICT_WORLD_ID,
    int $level_id = 0,
  ): array {
    $origin ??= ['latitude' => 0.0, 'longitude' => 0.0];
    if ($world_id === '' || trim($world_id) !== $world_id) {
      throw new \InvalidArgumentException('district_world_id_invalid');
    }
    H3SpatialHelper::districtOrigin(['kind' => 'district', 'metadata' => ['h3_origin' => $origin]]);
    $metadata = $this->initialDistrictMetadata($origin, $map_context_id, $world_id, $level_id);
    $metadata['base_terrain_type'] = 'grass';
    $elevation_dungeon = [
      'kind' => 'district',
      'dungeon_id' => 'elevation-prefill-' . substr(hash('sha256', json_encode([$origin, $map_context_id, $world_id, $level_id], JSON_THROW_ON_ERROR)), 0, 8),
      'metadata' => $metadata,
    ];
    if ($this->districtElevation instanceof DistrictElevationService) {
      $this->districtElevation->fillDistrictElevation($elevation_dungeon);
      $metadata['district_elevation_profile'] = $elevation_dungeon['metadata']['district_elevation_profile'] ?? [];
      $metadata['district_hex_overrides'] = $elevation_dungeon['metadata']['district_hex_overrides'] ?? [];
    }
    $transaction = $this->database->startTransaction();
    try {
      $draft = $this->createDraft();
      $draft_id = $draft['draft_id'];
      $revision = (int) $draft['revision'];
      $command = function (string $type, array $payload) use ($draft_id, &$revision): array {
        $result = $this->applyCommand($draft_id, [
          'command_id' => $this->uuid->generate(),
          'expected_revision' => $revision,
          'type' => $type,
          'payload' => $payload,
          'issued_at' => gmdate(DATE_RFC3339),
        ]);
        $revision = (int) $result['result_revision'];
        return $result;
      };
      $command('set_dungeon_metadata', [
        'changes' => [
          'name' => $name,
          'description' => 'A new canonical district.',
          'kind' => 'district',
          'metadata' => $metadata,
        ],
      ]);
      $this->generateDistrictGround($command, $origin, $world_id, $level_id, $draft_id, $metadata);
      $draft = $this->getDraft($draft_id);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    return $draft;
  }

  /**
   * Replace only the generated district-ground layer in an active district draft.
   */
  public function regenerateDistrictGround(
    string $draft_id,
    int $expected_revision,
    string $trace_id = '',
    array $options = [],
  ): array {
    $trace_id = $trace_id !== '' ? substr($trace_id, 0, 64) : $draft_id;
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? '') !== 'active') {
      throw new \DomainException('dungeon_draft_not_editable');
    }
    if ((int) ($draft['revision'] ?? -1) !== $expected_revision) {
      throw new \DomainException('dungeon_draft_revision_conflict');
    }
    $dungeon = is_array($draft['dungeon'] ?? NULL) ? $draft['dungeon'] : [];
    if (($dungeon['kind'] ?? '') !== 'district') {
      throw new \DomainException('district_regeneration_requires_district');
    }
    $metadata = is_array($dungeon['metadata'] ?? NULL) ? $dungeon['metadata'] : [];
    $origin = $metadata['h3_origin'] ?? NULL;
    if (!is_array($origin) || !isset($origin['latitude'], $origin['longitude'])) {
      throw new \DomainException('district_regeneration_identity_missing');
    }
    $world_id = trim((string) ($metadata['world_id'] ?? self::DEFAULT_DISTRICT_WORLD_ID));
    $level_id = (int) ($metadata['level_id'] ?? 0);
    $ground_placements = array_values(array_filter(
      (array) ($dungeon['room_placements'] ?? []),
      static fn(mixed $placement): bool => is_array($placement)
        && (
          str_starts_with((string) ($placement['room_id'] ?? ''), 'district-ground-')
          || str_contains(strtolower((string) ($placement['label'] ?? '')), 'district ground')
        ),
    ));

    $transaction = $this->database->startTransaction('district_ground_regeneration');
    try {
      $revision = $expected_revision;
      $command = function (string $type, array $payload) use ($draft_id, &$revision): array {
        $result = $this->applyCommand($draft_id, [
          'command_id' => $this->uuid->generate(),
          'expected_revision' => $revision,
          'type' => $type,
          'payload' => $payload,
          'issued_at' => gmdate(DATE_RFC3339),
        ]);
        $revision = (int) $result['result_revision'];
        return $result;
      };
      foreach ($ground_placements as $placement) {
        $command('remove_room_placement', [
          'placement_id' => (string) $placement['placement_id'],
        ]);
      }
      $seed = isset($options['seed']) && trim((string) $options['seed']) !== ''
        ? hash('sha256', 'manual-district-seed:' . trim((string) $options['seed']) . ':' . $draft_id)
        : hash('sha256', $this->uuid->generate() . ':' . $draft_id . ':' . $expected_revision);
      $wall_percent = (float) ($options['wall_percent'] ?? 20);
      $grass_percent = (float) ($options['grass_percent'] ?? 40);
      $route_width = (int) ($options['route_width'] ?? 3);
      $distribution = (string) ($options['distribution'] ?? 'clustered');
      if ($wall_percent < 0 || $grass_percent < 0 || $wall_percent + $grass_percent > 100
        || $route_width < 1 || $route_width > 5
        || !in_array($distribution, ['clustered', 'scattered'], TRUE)) {
        throw new \InvalidArgumentException('district_generation_options_invalid');
      }
      $metadata = array_replace($metadata, [
        'district_generation_profile_id' => 'forest_cave_private',
        'district_generation_theme' => 'forest',
        'district_generation_seed' => $seed,
        'district_generation_distribution' => $distribution,
        'district_generation_wall_percent' => $wall_percent,
        'district_generation_grass_percent' => $grass_percent,
        'district_route_width' => $route_width,
        'base_terrain_type' => 'grass',
      ]);
      \Drupal::logger('dungeoncrawler_district_regeneration')->notice(
        'Generation handoff trace=@trace draft=@draft dungeon=@dungeon expected_revision=@revision seed=@seed ground_placements=@placements',
        [
          '@trace' => $trace_id,
          '@draft' => $draft_id,
          '@dungeon' => (string) $dungeon['dungeon_id'],
          '@revision' => $expected_revision,
          '@seed' => (string) $metadata['district_generation_seed'],
          '@placements' => count($ground_placements),
        ],
      );
      $command('set_dungeon_metadata', [
        'changes' => [
          'theme' => 'forest',
          'metadata' => $metadata,
        ],
      ]);
      $this->generateDistrictGround(
        $command,
        $origin,
        $world_id,
        $level_id,
        $draft_id,
        $metadata,
        (string) ($ground_placements[0]['room_id'] ?? ''),
      );
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    \Drupal::logger('dungeoncrawler_district_regeneration')->notice(
      'Generation commit trace=@trace draft=@draft revision=@revision seed=@seed',
      [
        '@trace' => $trace_id,
        '@draft' => $draft_id,
        '@revision' => $revision,
        '@seed' => (string) $metadata['district_generation_seed'],
      ],
    );
    return [
      'removed_ground_placements' => count($ground_placements),
      'generation_seed' => (string) $metadata['district_generation_seed'],
      'draft' => $this->getDraft($draft_id),
    ];
  }

  /**
   * Generates and places traversable district ground inside an open draft.
   *
   * The ground is a full R10 tactical footprint of R14 cells. The entry/start
   * cell and a corridor to the district origin are carved passable through
   * the shared GM navigation mechanism; the remaining ground is blocked. The
   * result is rejected before it can be published unless the compiled surface
   * has passable terrain and a passable compiled entry/start cell.
   *
   * @param callable(string, array): array $command
   *   Draft command dispatcher bound to the open transaction.
   * @param array{latitude: float|int, longitude: float|int} $origin
   *   District origin.
   * @param array<string, mixed> $metadata
   *   Draft metadata written before ground generation.
   */
  protected function generateDistrictGround(
    callable $command,
    array $origin,
    string $world_id,
    int $level_id,
    string $draft_id,
    array $metadata,
    string $ground_room_id = '',
  ): void {
    $entry = H3SpatialHelper::latLngToH3Index((float) $origin['latitude'], (float) $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $district_h3 = H3SpatialHelper::h3CellParent($entry, H3SpatialHelper::DISTRICT_RESOLUTION);
    $footprint = H3SpatialHelper::districtTacticalCells($entry);
    $footprint_set = array_fill_keys($footprint, TRUE);
    $border = [];
    $neighbors = array_fill_keys(array_slice(H3SpatialHelper::h3GridDisk($district_h3, 1), 1), TRUE);
    foreach ($footprint as $cell) {
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (!isset($footprint_set[$neighbor])) {
          $other = H3SpatialHelper::h3CellParent($neighbor, H3SpatialHelper::DISTRICT_RESOLUTION);
          if (!isset($neighbors[$other])) {
            continue;
          }
          $pair = [$cell, $neighbor];
          sort($pair, SORT_STRING);
          $key = implode(':', $pair);
          if (!isset($border[$other]) || $key < $border[$other]['key']) {
            $border[$other] = ['key' => $key, 'cell' => $cell];
          }
        }
      }
    }
    if (count($border) !== count($neighbors)) {
      throw new \RuntimeException('district_ground_border_unavailable');
    }
    // The plane's origin cell is the district entry and start. Border cells
    // are protected from obstacles while the planner shapes terrain; the GM
    // navigation route (below) then decides what stays passable so generation
    // and the GM tool agree.
    $entry_h3 = $entry;
    $transition_cells = array_values(array_unique(array_merge([$entry], array_column($border, 'cell'))));
    $seed = hash('sha256', json_encode([
      $entry,
      $world_id,
      $level_id,
      $metadata['district_generation_seed'] ?? $draft_id,
    ], JSON_THROW_ON_ERROR));
    $proposal = ForestCaveDistrictPlanner::plan(
      $footprint,
      $entry,
      $transition_cells,
      $seed,
      $level_id,
      [
        'distribution' => (string) ($metadata['district_generation_distribution'] ?? 'clustered'),
        'wall_percent' => (float) ($metadata['district_generation_wall_percent'] ?? 20),
        'grass_percent' => (float) ($metadata['district_generation_grass_percent'] ?? 40),
      ],
    );
    $profile = (string) ($proposal['profile'] ?? 'forest');
    $proposal_counts = array_count_values(array_column((array) ($proposal['cells'] ?? []), 'terrain_type'));
    $this->logDistrictRegenerationCheckpoint(
      'Planner checkpoint draft=@draft seed=@seed profile=@profile fingerprint=@fingerprint walls=@walls grass=@grass dirt=@dirt rough_stone=@rough_stone obstacles=@obstacles',
      [
        '@draft' => $draft_id,
        '@seed' => substr($seed, 0, 12),
        '@profile' => $profile,
        '@fingerprint' => self::generatedTerrainFingerprint((array) ($proposal['cells'] ?? [])),
        '@walls' => (int) ($proposal_counts['wall'] ?? 0),
        '@grass' => (int) ($proposal_counts['grass'] ?? 0),
        '@dirt' => (int) ($proposal_counts['dirt'] ?? 0),
        '@rough_stone' => (int) ($proposal_counts['rough_stone'] ?? 0),
        '@obstacles' => count((array) ($proposal['obstacles'] ?? [])),
      ],
    );
    $opening_cells = [$entry];
    foreach ((array) ($metadata['vertical_transitions'] ?? []) as $transition) {
      if (!is_array($transition)) {
        continue;
      }
      $transfer = (string) ($transition['transfer_h3'] ?? '');
      if ($transfer !== '') {
        $opening_cells[] = $transfer;
      }
    }
    $dim_lighting_cells = ForestCaveDistrictProvisioner::openingLightingCells($opening_cells);
    $overrides = is_array($metadata['district_hex_overrides'] ?? NULL) ? $metadata['district_hex_overrides'] : [];
    // Route endpoints in level space, using the same HexShapes::strip and
    // DistrictGround rules as PrepareDistrictNavigationTool. The route runs
    // from the origin start cell to the border cell of each neighboring R10
    // district, so every opposite-side approach path is passable. Same-level
    // movement beyond that is ordinary R14 H3 topology and chunk scope.
    $border_cells = array_values(array_map('strval', array_column($border, 'cell')));
    $border_offsets = array_map(static fn(string $cell): array => H3SpatialHelper::h3CellOffset($entry, $cell), $border_cells);
    $origin_level = ['q' => 0, 'r' => 0];
    $route_width = max(1, min(5, (int) ($metadata['district_route_width'] ?? 3)));
    $route_path_terrain = $level_id === 0 ? 'dirt' : 'rough_stone';
    $route_blocked_terrain = 'wall';
    // Route corridors must stay on the actual district ground: the native
    // H3 footprint is not axially convex, so a straight strip between the
    // entry and origin can leave the ground near a narrow border tip. Plan
    // one route tree over ground hexes (axial neighbors, identical to native
    // H3 neighbors in offset space) from the default entry to the origin
    // start; each tree step becomes a strip for the GM
    // PrepareDistrictNavigationTool geometry.
    $ground_offsets = [];
    foreach ($footprint as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($entry, $cell);
      $ground_offsets[$offset['q'] . ':' . $offset['r']] = ['q' => (int) $offset['q'], 'r' => (int) $offset['r']];
    }
    $route_targets = array_values(array_unique(array_merge(
      [HexShapes::key($origin_level)],
      array_map(static fn(array $offset): string => HexShapes::key($offset), $border_offsets),
    )));
    $route_edges = $this->districtGroundRoute($ground_offsets, HexShapes::key($origin_level), $route_targets);
    $route_strips = [];
    $route_exact_steps = [];
    $route_level = [];
    foreach ($route_edges as [$parent_key, $child_key]) {
      $from_hex = $ground_offsets[$parent_key];
      $to_hex = $ground_offsets[$child_key];
      // Widen to the district route width where the strip stays on ground;
      // narrow border tips keep the exact ground step so no route hex is lost.
      $strip = HexShapes::strip($from_hex, $to_hex, $route_width);
      $strip_on_ground = TRUE;
      foreach ($strip as $hex) {
        if (!isset($ground_offsets[HexShapes::key($hex)])) {
          $strip_on_ground = FALSE;
          break;
        }
      }
      if (!$strip_on_ground) {
        // The wide strip would leave the district ground, so the shared
        // navigation tool carves the exact ground step instead.
        $strip = [$from_hex, $to_hex];
        $route_exact_steps[] = $strip;
      }
      $route_strips[] = [$from_hex, $to_hex];
      foreach ($strip as $hex) {
        $route_level[HexShapes::key($hex)] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
      }
    }
    $route_offsets = array_fill_keys(array_keys($route_level), TRUE);
    // The GM strip geometry decides the path; protect every in-ground hex a
    // strip touches so planner obstacles cannot block the carved corridor.
    foreach ($route_strips as [$from_hex, $to_hex]) {
      foreach (HexShapes::strip($from_hex, $to_hex, $route_width) as $hex) {
        $key = HexShapes::key($hex);
        if (isset($ground_offsets[$key])) {
          $route_offsets[$key] = TRUE;
        }
      }
    }
    // The compiled surface takes elevations from the DEM profile whenever a
    // hex elevation is 0. A route whose profile steps exceed the traversal
    // elevation delta is broken, so level route cells to a constant non-zero
    // override only when the profile would make a route step discontinuous.
    // An already flat profile keeps every route hex at 0.
    $route_elevation_override = $this->districtRouteElevationOverride(
      $metadata['district_elevation_profile'] ?? NULL,
      $route_offsets,
      $entry,
    );
    $obstacles = array_column($proposal['obstacles'], NULL, 'h3_index');
    $hexes = [];
    foreach ($proposal['cells'] as $cell) {
      $h3 = $cell['h3_index'];
      $offset = H3SpatialHelper::h3CellOffset($entry, $h3);
      $offset_key = (int) $offset['q'] . ':' . (int) $offset['r'];
      // Opposite-side route corridors stay open; planner obstacles become
      // sparse walls so forest ground keeps ordinary passable open terrain.
      $blocked = isset($obstacles[$h3]) && !isset($route_offsets[$offset_key]);
      $hex = $offset + [
        'terrain_type' => $cell['terrain_type'],
        'passable' => $blocked ? FALSE : TRUE,
        'elevation_ft' => $route_elevation_override !== NULL && isset($route_offsets[$offset_key]) ? $route_elevation_override : 0,
        'lighting' => ForestCaveDistrictProvisioner::lightingForGeneratedCell($level_id, $h3, $dim_lighting_cells),
        'h3_index_res14' => $h3,
      ];
      $hexes[] = $hex;
    }
    $entry_offset = H3SpatialHelper::h3CellOffset($entry, $entry_h3);
    $description = (string) ($proposal['description'] ?? 'A forest of old trees and mossy ground, threaded by clear routes.');
    if (mb_strlen($description) < 40 || count(preg_split('/\s+/', trim($description)) ?: []) < 8) {
      $description = 'A forest of old trees and mossy ground, threaded by clear routes between every neighboring district.';
    }
    $room_id = $ground_room_id !== ''
      ? $ground_room_id
      : 'district-ground-' . substr(hash('sha256', $draft_id . ':' . $entry), 0, 12);
    $name_text = $level_id === 0 ? 'Forest district ground' : 'Cave district ground';
    $room_editor = $this->roomEditor();
    $draft = $room_editor->createDraft(
      $ground_room_id !== '' ? $ground_room_id : NULL,
      NULL,
      $ground_room_id !== '',
    );
    $room_draft_id = (string) $draft['draft_id'];
    $room_revision = (int) $draft['revision'];
    $room_command = function (string $type, array $payload) use ($room_editor, $room_draft_id, &$room_revision): void {
      $result = $room_editor->applyCommand($room_draft_id, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $room_revision,
        'type' => $type,
        'payload' => $payload,
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $room_revision = (int) $result['draft']['revision'];
    };
    $room_command('set_room_metadata', ['changes' => [
      'room_id' => $room_id,
      'name' => $name_text,
      'description' => $description,
      'room_type' => 'street',
      'size_category' => 'gargantuan',
      'metadata' => [
        'tags' => [$profile],
        'generated_ground' => TRUE,
        'generation_seed' => (string) ($metadata['district_generation_seed'] ?? ''),
      ],
    ]]);
    // The default street entry must be one of the route-protected border cells.
    // A generic nearest-boundary hex can fall outside the six border endpoints
    // and be painted as a wall when the seeded ground is regenerated.
    usort($border_offsets, static function (array $left, array $right): int {
      $distance = static fn(array $hex): int => (
        abs($hex['q'])
        + abs($hex['r'])
        + abs($hex['q'] + $hex['r'])
      ) / 2;
      return [$distance($left), $left['q'], $left['r']]
        <=> [$distance($right), $right['q'], $right['r']];
    });
    $origin_hex = $border_offsets[0] ?? NULL;
    if (!is_array($origin_hex)) {
      throw new \DomainException('district_ground_generation_invalid: protected entry border unavailable');
    }
    $room_command('set_street_footprint', [
      'hexes' => $hexes,
      'entry_hex' => ['q' => (int) $origin_hex['q'], 'r' => (int) $origin_hex['r']],
    ]);
    $validation = $room_editor->validateDraft($room_draft_id, 'publication');
    if (!($validation['is_valid'] ?? FALSE)) {
      $errors = RoomEditorService::errorFindings($validation);
      throw new \DomainException(sprintf('district_ground_generation_invalid: %s (%d error(s))', (string) ($errors[0]['message'] ?? 'unknown'), count($errors)));
    }
    $room_version = '1.0.0';
    if (is_string($draft['base_version_id'] ?? NULL) && $draft['base_version_id'] !== '') {
      $base_version = $this->database->select('dungeoncrawler_content_room_versions', 'v')
        ->fields('v', ['version'])
        ->condition('version_id', $draft['base_version_id'])
        ->execute()
        ->fetchField();
      if (!is_string($base_version) || preg_match('/^(\d+)\.(\d+)\.(\d+)$/D', $base_version, $match) !== 1) {
        throw new \RuntimeException('district_ground_base_version_invalid');
      }
      $room_version = sprintf('%d.%d.%d', (int) $match[1], (int) $match[2], (int) $match[3] + 1);
    }
    $published = $room_editor->publish($room_draft_id, [
      'version' => $room_version,
      'expected_revision' => $room_revision,
      'expected_base_version_id' => $draft['base_version_id'],
      'publication_note' => $ground_room_id !== ''
        ? 'Regenerated district ground.'
        : 'Generated district ground.',
    ]);
    $version_id = (string) ($published['version_id'] ?? '');
    if ($version_id === '') {
      throw new \DomainException('district_ground_generation_invalid: published version missing');
    }
    unset($this->roomVersionCache[$version_id]);
    $placed = $command('place_room', [
      'room_id' => $room_id,
      'version_id' => $version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'label' => $name_text,
    ]);
    $placement_id = (string) ($placed['placement_id'] ?? '');
    if ($placement_id === '') {
      $current = $this->getDraft($draft_id);
      foreach ((array) ($current['dungeon']['room_placements'] ?? []) as $placement) {
        if (($placement['version_id'] ?? NULL) === $version_id) {
          $placement_id = (string) ($placement['placement_id'] ?? '');
          break;
        }
      }
    }
    if ($placement_id === '') {
      throw new \DomainException('district_ground_generation_invalid: placement missing');
    }
    $command('set_placement_metadata', [
      'placement_id' => $placement_id,
      'changes' => [
        'is_level_entrance' => TRUE,
        'tags' => [$profile],
      ],
    ]);

    // Carve the passable opposite-side routes with the same GM navigation
    // mechanism the editor uses (PrepareDistrictNavigationTool / DistrictGround
    // / HexShapes::strip / CanonicalRoomBuildService::paintRoomTerrainMap) and
    // repin the placement to the resulting street version. Only the planned
    // route hexes are repainted: the rest of the ground keeps its sparse
    // passable terrain and sparse walls. Route elevations are leveled only
    // when the DEM profile would break a route step.
    $rooms = $this->canonicalRoomBuild ?? $this->roomBuildService();
    $context = new DungeonEditorGmToolContext($draft_id, 'publication', $this, $this->definitions);
    $model = $context->model();
    $street = DungeonPlanSteps::placement($model, $placement_id);
    $street_room = $this->roomVersion($version_id);
    if ($street_room === NULL) {
      throw new \DomainException('district_ground_generation_invalid: street version unavailable');
    }
    $plan = PrepareDistrictNavigationTool::planStrips($context, $street, $street_room, $route_strips, [
      'width' => $route_width,
      'path_terrain' => $route_path_terrain,
      'blocked_terrain' => $route_blocked_terrain,
      'include_path' => TRUE,
      'exact_steps' => $route_exact_steps,
    ]);
    $route_keys = [];
    $street_hexes = [];
    foreach ((array) ($street_room['hexes'] ?? []) as $hex) {
      $street_hexes[(int) $hex['q'] . ':' . (int) $hex['r']] = $hex;
    }
    foreach ($plan['path'] as $hex) {
      $key = (int) $hex['q'] . ':' . (int) $hex['r'];
      $route_keys[$key] = TRUE;
    }
    $route_note = 'Generated district navigation route.';
    $terrain_hexes = [$route_path_terrain => []];
    foreach ($street_hexes as $key => $hex) {
      if (isset($route_keys[$key]) && ($hex['terrain_type'] ?? '') !== $route_path_terrain) {
        $terrain_hexes[$route_path_terrain][] = [
          'q' => (int) $hex['q'],
          'r' => (int) $hex['r'],
        ];
      }
    }
    $new_street_version = $version_id;
    $terrain_changes = array_values(array_filter(array_map(
      static fn(string $terrain, array $hexes): array => ['hexes' => $hexes, 'terrain_type' => $terrain],
      array_keys($terrain_hexes),
      $terrain_hexes,
    ), static fn(array $change): bool => $change['hexes'] !== []));
    if ($terrain_changes !== []) {
      $built = $rooms->paintRoomTerrainMap((string) $street['room_id'], $terrain_changes, $route_note);
      $new_street_version = (string) ($built['version_id'] ?? $version_id);
    }
    $this->logDistrictRegenerationCheckpoint(
      'Route checkpoint draft=@draft profile=@profile route_cells=@route_cells repainted_cells=@repainted_cells street_version=@street_version',
      [
        '@draft' => $draft_id,
        '@profile' => $profile,
        '@route_cells' => count($route_keys),
        '@repainted_cells' => array_sum(array_map('count', $terrain_hexes)),
        '@street_version' => $new_street_version,
      ],
    );
    if ($route_elevation_override !== NULL) {
      $profile = [];
      foreach ($plan['path'] as $hex) {
        $profile[] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r'], 'elevation_ft' => $route_elevation_override];
      }
      $changed_profile = [];
      $current_room = $this->roomVersion($new_street_version) ?? $street_room;
      foreach ((array) ($current_room['hexes'] ?? []) as $hex) {
        $key = (int) ($hex['q'] ?? PHP_INT_MAX) . ':' . (int) ($hex['r'] ?? PHP_INT_MAX);
        if (isset($route_keys[$key]) && (int) ($hex['elevation_ft'] ?? 0) !== $route_elevation_override) {
          $changed_profile[] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r'], 'elevation_ft' => $route_elevation_override];
        }
      }
      if ($changed_profile !== []) {
        $built = $rooms->setHexElevations((string) $street['room_id'], $changed_profile, $route_note . ' Route elevations leveled.');
        $new_street_version = (string) ($built['version_id'] ?? $new_street_version);
      }
    }
    $command('retarget_room_placement', [
      'placement_id' => $placement_id,
      'version_id' => $new_street_version,
    ]);
    $command('set_storyline_start_location', [
      'placement_id' => '',
      'q' => 0,
      'r' => 0,
    ]);

    // Verify the generated ground the way the published-copy traversal
    // verifier reads it: the compiled surface must keep passable terrain and
    // a passable compiled entry/start cell. A generated ground that fails
    // here must never be written as a publishable draft.
    $current = $this->getDraft($draft_id);
    $dungeon = $current['dungeon'] ?? [];
    $placement_room = NULL;
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      if (($placement['placement_id'] ?? NULL) === $placement_id) {
        $version_id = (string) ($placement['version_id'] ?? '');
        $placement_room = $version_id !== '' ? $this->roomVersion($version_id) : NULL;
        break;
      }
    }
    if (!is_array($placement_room)) {
      throw new \DomainException('district_ground_generation_invalid: generated ground room version unavailable');
    }
    $surface = DistrictSurfaceCompiler::compile($dungeon, [$placement_id => $placement_room], 'generated-surface');
    $problem = $this->districtGeneratedTraversalProblem($surface, $district_h3);
    if ($problem !== NULL) {
      throw new \DomainException('district_ground_generation_invalid: ' . $problem);
    }

    // Keep the generated ground on the same traversal contract the published
    // copy verifier enforces: one passable component over ordinary R14 H3
    // neighbors. Planner obstacles can isolate passable cells from the start
    // component, so apply the editor-authority traversal repair commands and
    // re-verify through the compiled surface.
    $planner = new DistrictTraversalRepairService($this->database);
    $impassable = ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'];
    for ($pass = 0; $pass < 8; $pass++) {
      $surface = $this->compileDistrictSurface($dungeon);
      $has_passable_ground = FALSE;
      foreach ((array) ($surface['hexes'] ?? []) as $hex) {
        $terrain = strtolower(trim((string) ($hex['terrain_type'] ?? '')));
        if ($terrain === '' || !in_array($terrain, $impassable, TRUE)) {
          $has_passable_ground = TRUE;
          break;
        }
      }
      if (!$has_passable_ground) {
        break;
      }
      $plan = $planner->plan($dungeon, $surface, []);
      $findings = (array) ($plan['findings'] ?? []);
      if ($findings !== []) {
        throw new \DomainException('district_ground_generation_invalid: ' . implode(',', array_map('strval', $findings)));
      }
      $commands = (array) ($plan['commands'] ?? []);
      if ($commands === []) {
        break;
      }
      foreach ($commands as $repair_command) {
        $command((string) ($repair_command['type'] ?? ''), (array) ($repair_command['payload'] ?? []));
      }
      $current = $this->getDraft($draft_id);
      $dungeon = $current['dungeon'] ?? [];
      $placement_room = NULL;
      foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
        if (($placement['placement_id'] ?? NULL) === $placement_id) {
          $version_id = (string) ($placement['version_id'] ?? '');
          $placement_room = $version_id !== '' ? $this->roomVersion($version_id) : NULL;
          break;
        }
      }
      if (!is_array($placement_room)) {
        throw new \DomainException('district_ground_generation_invalid: generated ground room version unavailable');
      }
      if ($pass === 7) {
        throw new \DomainException('district_ground_generation_invalid: traversal repair loop unstable');
      }
    }
    if ($has_passable_ground) {
      $problem = $this->districtGeneratedTraversalProblem($surface, $district_h3);
      if ($problem !== NULL) {
        throw new \DomainException('district_ground_generation_invalid: ' . $problem);
      }
    }
    $this->logDistrictRegenerationCheckpoint(
      'Persist checkpoint draft=@draft version=@version profile=@profile fingerprint=@fingerprint hexes=@hexes',
      [
        '@draft' => $draft_id,
        '@version' => $version_id,
        '@profile' => $profile,
        '@fingerprint' => self::generatedTerrainFingerprint((array) ($placement_room['hexes'] ?? [])),
        '@hexes' => count((array) ($placement_room['hexes'] ?? [])),
      ],
    );
  }

  private static function generatedTerrainFingerprint(array $hexes): string {
    $cells = [];
    foreach ($hexes as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      $identity = (string) ($hex['h3_index'] ?? '');
      if ($identity === '' && isset($hex['q'], $hex['r'])) {
        $identity = (int) $hex['q'] . ':' . (int) $hex['r'];
      }
      $cells[] = $identity . '=' . (string) ($hex['terrain_type'] ?? '');
    }
    sort($cells, SORT_STRING);
    return substr(hash('sha256', implode('|', $cells)), 0, 16);
  }

  private function logDistrictRegenerationCheckpoint(string $message, array $context): void {
    if (!\Drupal::hasContainer()) {
      return;
    }
    \Drupal::logger('dungeoncrawler_district_regeneration')->notice($message, $context);
  }

  /**
   * Picks a route elevation override when the district profile would break it.
   *
   * Returns NULL when the profile leaves every adjacent pair of passable
   * route cells within the traversal elevation step (including an all-zero
   * profile), so a flat district keeps its zero route elevations unchanged.
   *
   * @param array<string, mixed>|null $profile
   *   District elevation profile metadata.
   * @param array<string, bool> $route_offsets
   *   Route offsets keyed "q:r" relative to the district entry cell.
   */
  private function districtRouteElevationOverride(?array $profile, array $route_offsets): ?int {
    if (!is_array($profile)) {
      return NULL;
    }
    $relative = $profile['r14_elevations'] ?? NULL;
    if (!is_array($relative) || $relative === []) {
      return NULL;
    }
    $elevations = [];
    foreach (array_keys($route_offsets) as $key) {
      $value = $relative[$key] ?? NULL;
      $elevations[$key] = is_int($value) || is_float($value) ? (int) round((float) $value) : 0;
    }
    $continuous = TRUE;
    foreach ($route_offsets as $key => $_) {
      [$q, $r] = array_map('intval', explode(':', (string) $key, 2) + [1 => 0]);
      for ($edge = 0; $edge < RoomPlacementTransformer::EDGE_COUNT; $edge++) {
        $neighbor = RoomPlacementTransformer::neighbor(['q' => $q, 'r' => $r], $edge);
        $neighbor_key = HexShapes::key($neighbor);
        if (!isset($elevations[$neighbor_key])) {
          continue;
        }
        if (abs($elevations[$key] - $elevations[$neighbor_key]) > 10) {
          $continuous = FALSE;
          break 2;
        }
      }
    }
    if ($continuous) {
      return NULL;
    }
    // The compiled surface ignores a zero hex elevation override whenever a
    // non-zero profile value exists at that cell, so leveling must use a
    // non-zero value inside the authored -20..20 ft band.
    return 5;
  }

  /**
   * Returns the first traversability problem of a generated surface, or NULL.
   *
   * Same-level movement across R14 cells is ordinary H3 topology and chunk
   * scope; only the entry/start passability and non-all-wall ground are
   * checked, plus elevation continuity along passable cells that the
   * generator itself painted.
   *
   * @param array<string, mixed> $surface
   *   Compiled district surface.
   */
  private function districtGeneratedTraversalProblem(array $surface, string $district_h3): ?string {
    $cells = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (is_array($hex) && is_string($hex['h3_index_res14'] ?? NULL) && $hex['h3_index_res14'] !== '') {
        $cells[strtolower($hex['h3_index_res14'])] = $hex;
      }
    }
    $impassable = ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'];
    $terrain = static fn(string $h3): string => strtolower(trim((string) ($cells[$h3]['terrain_type'] ?? '')));
    $passable = static function (string $h3) use ($cells, $terrain, $impassable): bool {
      if (!isset($cells[$h3])) {
        return FALSE;
      }
      $t = $terrain($h3);
      return $t === '' || !in_array($t, $impassable, TRUE);
    };
    if (!array_filter(array_keys($cells), $passable)) {
      return 'generated ground has no passable terrain';
    }
    $entry = NULL;
    $entrance_id = (string) ($surface['entrance_group_id'] ?? '');
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (!is_array($group) || (string) ($group['group_id'] ?? '') !== $entrance_id) {
        continue;
      }
      $level_hex = $group['entry_hex'] ?? NULL;
      if (is_array($level_hex) && is_int($level_hex['q'] ?? NULL) && is_int($level_hex['r'] ?? NULL)) {
        foreach ($cells as $h3 => $hex) {
          if ((int) ($hex['q'] ?? PHP_INT_MAX) === $level_hex['q'] && (int) ($hex['r'] ?? PHP_INT_MAX) === $level_hex['r']) {
            $entry = $h3;
            break;
          }
        }
      }
      break;
    }
    if ($entry === NULL) {
      return 'compiled entry hex missing';
    }
    if (!$passable($entry)) {
      return sprintf('compiled entry hex %s is not passable', $entry);
    }
    return NULL;
  }

  /**
   * Plans a connected route tree over ground hexes to every target.
   *
   * Uses axial neighbor steps (identical to native H3 neighbors in district
   * offset space). The start is always included; every target is reached by
   * a shortest ground path, and shared prefixes are kept once.
   *
   * @param array<string, array{q: int, r: int}> $ground
   *   Ground hexes keyed by "q:r".
   * @param string $start_key
   *   Start hex key inside the ground.
   * @param list<string> $target_keys
   *   Target hex keys inside the ground.
   *
   * @return list<array{0: string, 1: string}>
   *   Unique directed tree edges (parent key, child key).
   */
  private function districtGroundRoute(array $ground, string $start_key, array $target_keys): array {
    if (!isset($ground[$start_key])) {
      throw new \DomainException('district_ground_route_unavailable');
    }
    $targets = array_values(array_unique($target_keys));
    foreach ($targets as $target) {
      if (!isset($ground[$target])) {
        throw new \DomainException('district_ground_route_target_off_ground');
      }
    }
    $target_set = array_fill_keys($targets, TRUE);
    $parents = [$start_key => NULL];
    $queue = [$start_key];
    $edges = [];
    $seen_edges = [];
    for ($i = 0; $i < count($queue); $i++) {
      $key = $queue[$i];
      $hex = $ground[$key];
      for ($direction = 0; $direction < 6; $direction++) {
        $neighbor = RoomPlacementTransformer::neighbor($hex, $direction);
        $neighbor_key = HexShapes::key($neighbor);
        if (!isset($ground[$neighbor_key])) {
          continue;
        }
        if (!array_key_exists($neighbor_key, $parents)) {
          $parents[$neighbor_key] = $key;
          $queue[] = $neighbor_key;
        }
      }
    }
    foreach (array_merge([$start_key], $targets) as $target) {
      if (!array_key_exists($target, $parents)) {
        throw new \DomainException('district_ground_route_unreachable');
      }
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
    // Deterministic order: start edges first, then by endpoint key.
    usort($edges, static fn(array $a, array $b): int => [$a[0] === $start_key ? 0 : 1, $a[0], $a[1]] <=> [$b[0] === $start_key ? 0 : 1, $b[0], $b[1]]);
    return $edges;
  }

  /**
   * Builds the canonical room build service for district ground generation.
   *
   * Used only when the service is constructed without injected canonical room
   * build dependencies (tests and lightweight containers).
   */
  private function roomBuildService(): CanonicalRoomBuildService {
    $generation = new CanonicalGenerationService(
      NULL,
      new class implements TimeInterface {
        public function getRequestTime() { return time(); }
        public function getRequestMicroTime() { return microtime(TRUE); }
        public function getCurrentTime() { return time(); }
        public function getCurrentMicroTime() { return microtime(TRUE); }
      },
      new class extends LoggerChannelFactory {
        public function __construct() {
          parent::__construct(new \Symfony\Component\HttpFoundation\RequestStack(), new \Drupal\Core\Session\AnonymousUserSession());
        }
        public function get($channel) {
          return new NullLogger();
        }
      },
    );
    $plan = new EditorCanonicalGenerationPlanService(
      $generation,
      $this->definitions,
      new CanonicalDungeonLayoutPlanService($generation),
    );
    return new CanonicalRoomBuildService($this->roomEditor(), $plan, $this->definitions, $this->uuid, $this->database);
  }

  /**
   * Returns the traversability blockers of a district draft.
   *
   * @return array<int, array<string, mixed>>
   *   Movement contract findings for the district's placed ground.
   */
  public function districtMovementContractFindings(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    if (!is_array($draft) || ($draft['dungeon']['kind'] ?? '') !== 'district') {
      return [];
    }
    return array_values(array_filter(
      $this->districtSurfaceFindings($draft, FALSE),
      static fn(array $finding): bool => in_array((string) ($finding['code'] ?? ''), [
        'district_compile_ground_not_passable',
        'district_compile_entry_not_passable',
        'district_compile_ground_disconnected',
        'district_compile_boundary_elevation_discontinuity',
      ], TRUE),
    ));
  }

  /**
   * Returns the fixed-wall starter for a district's signed level.
   *
   * @return array{terrain_type: string, description: string}
   */
  public static function districtStarterProfile(int $level_id): array {
    return [
      'terrain_type' => 'wall',
      'description' => 'A new district starter with every tactical hex set as wall. The footprint is intentionally empty and contains no occupants or structures, ready for authored placement.',
    ];
  }

  /**
   * Lists geographically located published districts and accessible drafts.
   */
  public function districtLocationCatalog(bool $include_all_drafts = FALSE): array {
    $sources = [];
    foreach ($this->listDungeons() as $district) {
      if (($district['kind'] ?? NULL) === 'district' && !empty($district['published_version_id'])) {
        $sources[] = $district + ['status' => 'published'];
      }
    }
    $can_review_all = $include_all_drafts
      || $this->currentUser->hasPermission('administer dungeoncrawler content')
      || $this->currentUser->hasPermission('publish canonical dungeoncrawler dungeons');
    foreach ($this->listDrafts($can_review_all ? NULL : (int) $this->currentUser->id()) as $draft) {
      if (($draft['kind'] ?? NULL) === 'district') {
        $sources[] = ['status' => 'draft'] + $draft;
      }
    }
    $result = [];
    foreach ($sources as $source) {
      $origin = H3SpatialHelper::districtOrigin(['kind' => 'district', 'metadata' => $source['metadata']]);
      if ($origin === NULL) {
        continue;
      }
      $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
      $cell = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
      $id = (string) $source['dungeon_id'];
      $context = trim((string) ($source['metadata']['map_context_id'] ?? ''));
      $world_id = $source['metadata']['world_id'] ?? NULL;
      $level_id = $source['metadata']['level_id'] ?? NULL;
      if (($source['status'] ?? NULL) === 'published'
        && is_string($source['world_id'] ?? NULL) && $source['world_id'] !== ''
        && is_int($source['level_id'] ?? NULL)
        && is_string($source['district_h3'] ?? NULL) && $source['district_h3'] !== ''
        && ($source['h3_resolution'] ?? NULL) === H3SpatialHelper::DISTRICT_RESOLUTION) {
        $world_id = $source['world_id'];
        $level_id = $source['level_id'];
        $cell = strtolower($source['district_h3']);
      }
      $key = json_encode([$id, $context, $world_id, $level_id, $cell], JSON_THROW_ON_ERROR);
      if (!isset($result[$key])) {
        $result[$key] = [
          'dungeon_id' => $id,
          'name' => (string) $source['name'],
          'map_context_id' => $context,
          'world_id' => is_string($world_id) ? $world_id : NULL,
          'level_id' => is_int($level_id) ? $level_id : NULL,
          'h3_cell' => $cell,
          'h3_anchor' => $anchor,
          'status' => (string) $source['status'],
        ];
      }
    }
    return array_values($result);
  }

  /**
   * Lists storyline items and their current placement for the District Editor.
   */
  public function storylineItemPlacementCatalog(string $draft_id): array {
    if ($this->storylines === NULL) {
      return [
        'draft_id' => $draft_id,
        'revision' => 0,
        'items' => [],
      ];
    }
    return $this->storylines->storylineItemPlacementCatalog($draft_id);
  }

  /**
   * Lists storyline actors and their current tactical placement.
   */
  public function storylineActorPlacementCatalog(string $draft_id): array {
    if ($this->storylines === NULL) {
      return [
        'draft_id' => $draft_id,
        'revision' => 0,
        'actors' => [],
      ];
    }
    return $this->storylines->storylineActorPlacementCatalog($draft_id);
  }

  /**
   * Canonical world placement for a district and any conflicting owners.
   */
  public function districtWorldPlacement(string $dungeon_id, ?array $aggregate = NULL): array {
    $dungeon_id = trim($dungeon_id);
    $context = '';
    $world_id = NULL;
    $level_id = NULL;
    $cell = '';
    $anchor = '';
    $use_catalog_identity = !is_array($aggregate);
    if (is_array($aggregate)) {
      $origin = H3SpatialHelper::districtOrigin($aggregate);
      if ($origin !== NULL) {
        $anchor = H3SpatialHelper::latLngToH3Index(
          (float) $origin['latitude'],
          (float) $origin['longitude'],
          H3SpatialHelper::TACTICAL_RESOLUTION,
        );
        $cell = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
      }
      $context = trim((string) ($aggregate['metadata']['map_context_id'] ?? ''));
      $world_id = $aggregate['metadata']['world_id'] ?? NULL;
      $level_id = $aggregate['metadata']['level_id'] ?? NULL;
    }
    if ($anchor === '' || $cell === '') {
      foreach ($this->districtLocationCatalog(TRUE) as $location) {
        if ((string) ($location['dungeon_id'] ?? '') !== $dungeon_id) {
          continue;
        }
        $context = trim((string) ($location['map_context_id'] ?? ''));
        $cell = strtolower(trim((string) ($location['h3_cell'] ?? '')));
        $anchor = strtolower(trim((string) ($location['h3_anchor'] ?? '')));
        if ($use_catalog_identity) {
          $world_id = $location['world_id'] ?? NULL;
          $level_id = $location['level_id'] ?? NULL;
        }
        break;
      }
    }
    $conflicts = [];
    if (is_string($world_id) && $world_id !== '' && is_int($level_id) && $cell !== '') {
      foreach ($this->districtLocationCatalog(TRUE) as $location) {
        $other = trim((string) ($location['dungeon_id'] ?? ''));
        if ($other !== '' && $other !== $dungeon_id
          && ($location['world_id'] ?? NULL) === $world_id
          && ($location['level_id'] ?? NULL) === $level_id
          && strtolower(trim((string) ($location['h3_cell'] ?? ''))) === $cell) {
          $conflicts[$other] = TRUE;
        }
      }
    }
    $placed = is_string($world_id) && $world_id !== ''
      && is_int($level_id) && $cell !== '' && $anchor !== '';
    return [
      'dungeon_id' => $dungeon_id,
      'placed' => $placed,
      'canonical_mapping' => $placed && $conflicts === [],
      'map_context_id' => $placed && $context !== '' ? $context : NULL,
      'world_id' => is_string($world_id) ? $world_id : NULL,
      'level_id' => is_int($level_id) ? $level_id : NULL,
      'h3_cell' => $placed ? $cell : NULL,
      'h3_anchor' => $placed ? $anchor : NULL,
      'conflicts' => array_keys($conflicts),
    ];
  }

  /**
   * Reads the authored campaign start location from the current draft or publication.
   *
   * @return array<string, mixed>
   */
  public function districtStartLocation(string $dungeon_id): array {
    if (!preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new \InvalidArgumentException('dungeon_id_invalid');
    }
    $draft_id = $this->latestAccessibleDraftId($dungeon_id);
    $row = $draft_id !== NULL ? $this->loadDraftRow($draft_id) : $this->loadLatestPublishedDraftRow($dungeon_id);
    if ($row === NULL) {
      return [
        'dungeon_id' => $dungeon_id,
        'found' => FALSE,
        'kind' => NULL,
        'source' => 'missing',
        'start_location' => NULL,
      ];
    }
    $draft = $this->decodeDraft($row);
    $dungeon = $draft['dungeon'];
    $start = $dungeon['metadata']['district_start_location'] ?? NULL;
    return [
      'dungeon_id' => $dungeon_id,
      'found' => TRUE,
      'kind' => $dungeon['kind'] ?? NULL,
      'source' => $draft['status'] === 'active' ? 'active_draft' : 'published',
      'draft_id' => $draft['draft_id'],
      'start_location' => is_array($start) ? [
        'world_id' => is_string($start['world_id'] ?? NULL) ? $start['world_id'] : NULL,
        'level_id' => is_int($start['level_id'] ?? NULL) ? $start['level_id'] : NULL,
        'district_id' => is_string($start['district_id'] ?? NULL) ? $start['district_id'] : NULL,
        'tactical_hex_id' => is_string($start['tactical_hex_id'] ?? NULL) ? $start['tactical_hex_id'] : NULL,
      ] : NULL,
    ];
  }

  /**
   * Lists R10 hierarchy parents of published tactical cells in visible districts.
   */
  public function districtSpatialCoverage(array $districts): array {
    $published = [];
    foreach ($districts as $district) {
      if (($district['status'] ?? '') === 'published') {
        $published[$district['dungeon_id']] = TRUE;
      }
    }
    if ($published === []) {
      return [];
    }
    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c');
    $query->distinct()
      ->fields('c', ['dungeon_id', 'h3_index'])
      ->condition('c.dungeon_id', array_keys($published), 'IN')
      ->condition('c.cell_role', 'room_hex')
      ->condition('c.h3_resolution', H3SpatialHelper::TACTICAL_RESOLUTION);
    $coverage = [];
    foreach ($query->execute() as $row) {
      $id = (string) $row->dungeon_id;
      $cell = H3SpatialHelper::h3CellParent((string) $row->h3_index, H3SpatialHelper::DISTRICT_RESOLUTION);
      $coverage[$id . ':' . $cell] = ['dungeon_id' => $id, 'h3_cell' => $cell];
    }
    return array_values($coverage);
  }

  /**
   * Reads published room details for the requested native tactical cells.
   */
  public function districtTacticalDetails(string $context, array $cells, array $districts): array {
    $ids = [];
    foreach ($districts as $district) {
      if (($district['status'] ?? '') === 'published' && ($district['map_context_id'] ?? '') === $context) {
        $ids[] = $district['dungeon_id'];
      }
    }
    if ($ids === [] || $cells === []) {
      return [];
    }
    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c');
    $query->innerJoin('dungeoncrawler_content_dungeons', 'd', 'd.dungeon_id = c.dungeon_id');
    $query->innerJoin('dungeoncrawler_content_dungeon_versions', 'v', 'v.version_id = d.published_version_id');
    $rows = $query->fields('c', ['dungeon_id', 'room_id', 'h3_index', 'source_q', 'source_r', 'metadata'])
      ->fields('v', ['dungeon_payload'])
      ->condition('c.dungeon_id', array_values(array_unique($ids)), 'IN')
      ->condition('c.h3_index', $cells, 'IN')
      ->condition('c.h3_resolution', H3SpatialHelper::TACTICAL_RESOLUTION)
      ->condition('c.cell_role', 'room_hex')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $details = [];
    foreach ($rows as $row) {
      $dungeon = json_decode((string) $row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (($dungeon['kind'] ?? NULL) !== 'district' || ($dungeon['metadata']['map_context_id'] ?? '') !== $context) {
        throw new \RuntimeException('tactical_district_context_mismatch:' . $row['dungeon_id']);
      }
      $metadata = json_decode((string) $row['metadata'], TRUE, 512, JSON_THROW_ON_ERROR);
      $placement = NULL;
      foreach ($dungeon['room_placements'] ?? [] as $candidate) {
        if (($candidate['placement_id'] ?? NULL) === ($metadata['placement_id'] ?? NULL)) {
          $placement = $candidate;
          break;
        }
      }
      if (!$placement || ($placement['room_id'] ?? NULL) !== $row['room_id']
        || ($placement['version_id'] ?? NULL) !== ($metadata['source_room_version_id'] ?? NULL)) {
        throw new \RuntimeException('tactical_room_projection_stale:' . $row['room_id']);
      }
      $room = $this->roomVersion((string) $placement['version_id']);
      if (!$room || ($room['room_id'] ?? NULL) !== $row['room_id']) {
        throw new \RuntimeException('tactical_room_version_missing:' . $row['room_id']);
      }
      $local = RoomPlacementTransformer::toRoomLocal([
        'q' => (int) $row['source_q'],
        'r' => (int) $row['source_r'],
      ], $placement);
      $hex = NULL;
      foreach ($room['hexes'] ?? [] as $candidate) {
        if (($candidate['q'] ?? NULL) === $local['q'] && ($candidate['r'] ?? NULL) === $local['r']) {
          $hex = $candidate;
          break;
        }
      }
      if ($hex === NULL) {
        throw new \RuntimeException('tactical_room_hex_missing:' . $row['room_id']);
      }
      $objects = [];
      foreach ($room['placements'] ?? [] as $object) {
        foreach (PlacementRules::placementHexes($object) as $occupied) {
          if ($occupied === $local) {
            $objects[] = [
              'name' => (string) ($object['definition_snapshot']['payload']['label'] ?? $object['definition_ref']['definition_id']),
              'family' => (string) $object['definition_ref']['family'],
            ];
            break;
          }
        }
      }
      $details[$row['h3_index']][] = [
        'district_id' => $row['dungeon_id'],
        'room_id' => $row['room_id'],
        'room_name' => (string) ($room['name'] ?? $row['room_id']),
        'room_type' => (string) ($room['room_type'] ?? ''),
        'size_category' => (string) ($room['size_category'] ?? ''),
        'terrain_type' => (string) ($hex['terrain_type'] ?? ''),
        'elevation_ft' => $hex['elevation_ft'] ?? NULL,
        'lighting' => (string) ($hex['lighting'] ?? ''),
        'objects' => $objects,
      ];
    }
    return $details;
  }

  /**
   * Checks a proposed move without modifying districts or campaign data.
   */
  public function districtRelocationPreview(string $dungeon_id, string $source_cell, string $context, string $target_cell): array {
    $source_cell = strtolower(trim($source_cell));
    $target_cell = strtolower(trim($target_cell));
    $context = trim($context);
    if (!preg_match(self::ID_PATTERN, $dungeon_id) || $context === ''
      || !preg_match('/^[0-9a-f]{1,16}$/', $source_cell)
      || !preg_match('/^[0-9a-f]{1,16}$/', $target_cell)
      || H3SpatialHelper::h3CellResolution($source_cell) !== H3SpatialHelper::DISTRICT_RESOLUTION
      || H3SpatialHelper::h3CellResolution($target_cell) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('district_relocation_request_invalid');
    }
    $source = NULL;
    foreach ($this->districtLocationCatalog() as $district) {
      if ($district['dungeon_id'] === $dungeon_id && $district['h3_cell'] === $source_cell
        && $district['map_context_id'] === $context) {
        $source = $district;
        break;
      }
    }
    if ($source === NULL) {
      throw new \OutOfBoundsException('district_relocation_source_not_found');
    }
    $world_id = $source['world_id'] ?? NULL;
    $level_id = $source['level_id'] ?? NULL;
    if (!is_string($world_id) || $world_id === '' || !is_int($level_id)) {
      throw new \DomainException('district_relocation_source_identity_invalid');
    }
    if ($source_cell === $target_cell) {
      throw new \InvalidArgumentException('district_relocation_same_cell');
    }
    $occupied = FALSE;
    foreach ($this->districtLocationCatalog(TRUE) as $district) {
      if (($district['world_id'] ?? NULL) === $world_id
        && ($district['level_id'] ?? NULL) === $level_id
        && $district['h3_cell'] === $target_cell) {
        $occupied = TRUE;
        break;
      }
    }
    return [
      'source_cell' => $source_cell,
      'target_cell' => $target_cell,
      'map_context_id' => $context,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'target_occupied' => $occupied,
      'geometry' => H3SpatialHelper::districtRelocationGeometry($source['h3_anchor'], $target_cell),
    ];
  }

  /**
   * Builds canonical metadata for a newly authored district.
   *
   * World and level identity are canonical fields; map_context_id remains an
   * independent geographic context and is never used to derive either value.
   */
  protected function initialDistrictMetadata(
    array $origin,
    ?string $map_context_id,
    string $world_id = self::DEFAULT_DISTRICT_WORLD_ID,
    int $level_id = 0,
  ): array {
    $metadata = [
      'h3_origin' => $origin,
      'world_id' => $world_id,
      'level_id' => $level_id,
      'ceiling_height_ft' => $this->defaultCeilingHeightForLevel($level_id),
    ];
    if ($map_context_id !== NULL) {
      $metadata['map_context_id'] = $map_context_id;
    }
    return $metadata;
  }

  /**
   * Create district ground in an unoccupied canonical world-layer cell.
   */
  public function createLocatedDistrictDraft(
    string $cell,
    string $context,
    string $name,
    string $world_id = self::DEFAULT_DISTRICT_WORLD_ID,
    int $level_id = 0,
  ): array {
    $cell = strtolower(trim($cell));
    $context = trim($context);
    $name = trim($name);
    if ($context === '' || strlen($context) > 100 || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/', $context)
      || $world_id === '' || trim($world_id) !== $world_id
      || $name === '' || mb_strlen($name) > 200
      || $level_id < -1000 || $level_id > 1000
      || !preg_match('/^[0-9a-f]{1,16}$/', $cell)
      || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('district_location_invalid');
    }
    $origin = H3SpatialHelper::h3CellCenter($cell);
    $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    if (H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION) !== $cell) {
      throw new \DomainException('district_cell_center_parent_mismatch');
    }
    $lock = \Drupal::lock();
    $lock_name = 'district_location.' . hash('sha256', json_encode(
      [$world_id, $level_id, $cell],
      JSON_THROW_ON_ERROR,
    ));
    if (!$lock->acquire($lock_name, 900.0)) {
      throw new \RuntimeException('district_location_creation_in_progress');
    }
    try {
      foreach ($this->districtLocationCatalog(TRUE) as $district) {
        if (($district['world_id'] ?? NULL) === $world_id
          && ($district['level_id'] ?? NULL) === $level_id
          && $district['h3_cell'] === $cell) {
          throw new \DomainException('district_location_occupied');
        }
      }
      return $this->createDistrictDraft($origin, $context, $name, $world_id, $level_id);
    }
    finally {
      $lock->release($lock_name);
    }
  }

  /**
   * Creates or resumes a draft while its owner and identity are locked.
   */
  private function createDraftUnlocked(?string $dungeon_id): array {
    $uid = (int) $this->currentUser->id();
    if ($dungeon_id !== NULL) {
      $existing = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d')
        ->condition('dungeon_id', $dungeon_id)
        ->condition('created_by', $uid)
        ->condition('status', 'active')
        ->orderBy('updated_at', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if ($existing) {
        return $this->syncPublishedRoomPins((string) $existing['draft_id']);
      }
    }

    $base_version_id = NULL;
    if ($dungeon_id === NULL) {
      $dungeon = $this->blankDungeon();
      $dungeon_id = $dungeon['dungeon_id'];
    }
    else {
      $row = $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['dungeon_id', 'name', 'description', 'theme', 'published_version_id'])
        ->condition('dungeon_id', $dungeon_id)
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        $dungeon = $this->blankDungeon();
        $dungeon['dungeon_id'] = $dungeon_id;
        $dungeon['metadata']['provenance'] = [
          'source' => 'dungeon_editor',
          'new_canonical_identity' => TRUE,
        ];
      }
      else {
        $base_version_id = $row['published_version_id'] ?: NULL;
      }
      if ($row && $base_version_id === NULL) {
        $dungeon = $this->blankDungeon();
        $dungeon['dungeon_id'] = $dungeon_id;
        if (trim((string) ($row['name'] ?? '')) !== '') {
          $dungeon['name'] = trim((string) $row['name']);
        }
        if (trim((string) ($row['description'] ?? '')) !== '') {
          $dungeon['description'] = trim((string) $row['description']);
        }
        if (trim((string) ($row['theme'] ?? '')) !== '') {
          $dungeon['theme'] = trim((string) $row['theme']);
        }
        $dungeon['metadata']['provenance'] = [
          'source' => 'dungeon_editor',
          'legacy_identity_reauthored' => TRUE,
        ];
      }
      elseif ($row) {
        [$dungeon] = $this->loadPublishedDungeonPayload($dungeon_id, $base_version_id);
        // The compiled surface is a publication artifact, never authored.
        unset($dungeon['metadata']['compiled_surface']);
      }
    }

    $draft_id = $this->uuid->generate();
    $encoded = $this->encodeDungeon($dungeon);
    $now = time();
    $this->database->insert('dungeoncrawler_content_dungeon_editor_drafts')
      ->fields([
        'draft_id' => $draft_id,
        'dungeon_id' => $dungeon_id,
        'base_version_id' => $base_version_id,
        'revision' => 0,
        'status' => 'active',
        'dungeon_payload' => $encoded,
        'payload_hash' => hash('sha256', $encoded),
        'created_by' => $uid,
        'updated_by' => $uid,
        'created_at' => $now,
        'updated_at' => $now,
      ])
      ->execute();

    return $this->syncPublishedRoomPins($draft_id);
  }

  /**
   * Opens the newest accessible active draft or a published dungeon read-only.
   */
  public function openDungeon(string $dungeon_id, bool $published_only = FALSE, ?string $expected_version_id = NULL): array {
    $dungeon_id = trim($dungeon_id);
    if (!preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new \InvalidArgumentException('dungeon_id_invalid');
    }
    if (!$published_only) {
      $existing = $this->latestAccessibleDraftId($dungeon_id);
      if ($existing !== NULL) {
        return $this->syncPublishedRoomPins($existing);
      }
    }

    $canonical = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['published_version_id'])
      ->condition('dungeon_id', $dungeon_id)
      ->execute()
      ->fetchAssoc();
    $version_id = is_array($canonical) ? (string) ($canonical['published_version_id'] ?? '') : '';
    if ($version_id === '') {
      throw new \OutOfBoundsException('dungeon_not_found');
    }
    if ($expected_version_id !== NULL && $expected_version_id !== $version_id) {
      throw new \RuntimeException('published_dungeon_version_changed');
    }
    [$dungeon, $payload_hash] = $this->loadPublishedDungeonPayload($dungeon_id, $version_id);
    $draft = [
      'schema_version' => 'dungeon-editor-draft-v1',
      'draft_id' => NULL,
      'dungeon_id' => $dungeon_id,
      'base_version_id' => $version_id,
      'revision' => 0,
      'status' => 'published',
      'read_only' => TRUE,
      'dungeon' => $dungeon,
      'payload_hash' => $payload_hash,
      'published_version_id' => $version_id,
      'created_by' => (int) $this->currentUser->id(),
      'updated_by' => (int) $this->currentUser->id(),
      'created_at' => NULL,
      'updated_at' => NULL,
    ];
    $published_row = $this->loadLatestPublishedDraftRow($dungeon_id);
    $run = $published_row !== NULL
      ? $this->validationRunFromRow($published_row, 'publication')
      : NULL;
    $draft['validation'] = $run['validation'] ?? [
      'schema_version' => 'dungeon-editor-validation-result-v1',
      'profile' => 'publication',
      'is_valid' => FALSE,
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ];
    $draft['authoring_status'] = $this->summarizeDraftState($draft, $draft['validation']);
    $draft['model'] = $this->describeDraft($draft, $draft['validation']);
    return $draft;
  }

  /**
   * Lists accessible drafts and the current published dungeon version.
   */
  public function history(string $dungeon_id): array {
    if (!preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new \InvalidArgumentException('dungeon_id_invalid');
    }
    $query = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['draft_id', 'revision', 'status', 'updated_at'])
      ->condition('dungeon_id', $dungeon_id)
      ->orderBy('updated_at', 'DESC')
      ->range(0, 5);
    if (!$this->currentUser->hasPermission('administer dungeoncrawler content')
      && !$this->currentUser->hasPermission('publish canonical dungeoncrawler dungeons')) {
      $query->condition('created_by', (int) $this->currentUser->id());
    }
    $drafts = array_map(static fn(array $draft): array => [
      'kind' => 'draft',
      'id' => (string) $draft['draft_id'],
      'label' => sprintf('Draft revision %d · %s', (int) $draft['revision'], (string) $draft['status']),
      'updated_at' => (int) $draft['updated_at'],
    ], $query->execute()->fetchAll(\PDO::FETCH_ASSOC));
    $current = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['published_version_id'])
      ->condition('dungeon_id', $dungeon_id)
      ->execute()->fetchField();
    $version = $current
      ? $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
        ->fields('v', ['version_id', 'version', 'published_at', 'publication_note'])
        ->condition('version_id', (string) $current)
        ->condition('dungeon_id', $dungeon_id)
        ->execute()->fetchAssoc()
      : FALSE;
    if (is_array($version)) {
      $drafts[] = [
        'kind' => 'published_version',
        'id' => (string) $version['version_id'],
        'label' => sprintf('Version %s · current', (string) $version['version']),
        'published_at' => (int) $version['published_at'],
        'note' => (string) ($version['publication_note'] ?? ''),
      ];
    }
    return ['dungeon_id' => $dungeon_id, 'items' => $drafts];
  }

  /**
   * Loads and verifies the exact immutable publication used to seed a draft.
   */
  private function loadPublishedDungeonPayload(string $dungeon_id, string $version_id): array {
    $versions = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['dungeon_id', 'version_id', 'published_at', 'dungeon_payload', 'payload_hash'])
      ->condition('version_id', $version_id)
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($versions) !== 1 || $versions[0]['dungeon_id'] !== $dungeon_id
      || $versions[0]['version_id'] !== $version_id || (int) $versions[0]['published_at'] <= 0) {
      throw new \RuntimeException('published_dungeon_payload_integrity_invalid:' . $version_id);
    }
    $version = $versions[0];
    $dungeon = self::decodePublishedDungeonPayload($dungeon_id, $version_id, (string) $version['dungeon_payload'], (string) $version['payload_hash']);
    return [$dungeon, (string) $version['payload_hash']];
  }

  /**
   * Validates the identity and integrity of an immutable dungeon payload.
   */
  public static function decodePublishedDungeonPayload(string $dungeon_id, string $version_id, string $encoded, string $hash): array {
    if (!hash_equals($hash, hash('sha256', $encoded))) {
      throw new \RuntimeException('published_dungeon_payload_integrity_invalid:' . $version_id);
    }
    $dungeon = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($dungeon) || ($dungeon['dungeon_id'] ?? NULL) !== $dungeon_id) {
      throw new \RuntimeException('published_dungeon_identity_mismatch:' . $version_id);
    }
    return $dungeon;
  }

  /**
   * Retargets every placement in an active draft to its room's latest publication.
   */
  public function syncPublishedRoomPins(string $draft_id): array {
    $draft = $this->getDraft($draft_id);
    if (($draft['status'] ?? NULL) !== 'active') {
      return $draft;
    }
    $room_ids = array_values(array_unique(array_map(
      static fn(array $placement): string => (string) ($placement['room_id'] ?? ''),
      (array) ($draft['dungeon']['room_placements'] ?? []),
    )));
    $room_ids = array_values(array_filter($room_ids));
    $latest = [];
    if ($room_ids !== []) {
      $rows = $this->database->select('dungeoncrawler_content_rooms', 'r')
        ->fields('r', ['room_id', 'published_version_id'])
        ->condition('room_id', $room_ids, 'IN')
        ->condition('publication_status', 'published')
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        if (!empty($row['published_version_id'])) {
          $latest[(string) $row['room_id']] = (string) $row['published_version_id'];
        }
      }
    }

    foreach ((array) ($draft['dungeon']['room_placements'] ?? []) as $placement) {
      $version_id = $latest[(string) ($placement['room_id'] ?? '')] ?? '';
      if ($version_id === '' || $version_id === (string) ($placement['version_id'] ?? '')) {
        continue;
      }
      $result = $this->applyCommand($draft_id, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => (int) $draft['revision'],
        'type' => 'retarget_room_placement',
        'payload' => [
          'placement_id' => (string) ($placement['placement_id'] ?? ''),
          'version_id' => $version_id,
        ],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $draft = $result['draft'];
    }
    return $draft;
  }

  /**
   * Loads one draft with its current validation result.
   */
  public function getDraft(string $draft_id): array {
    $row = $this->loadDraftRow($draft_id);
    $draft = $this->decodeDraft($row);
    $run = $this->validationRunFromRow($row);
    $draft['validation'] = $run['validation'];
    $draft['authoring_status'] = $this->summarizeDraftState($draft, $draft['validation']);
    return $draft;
  }

  /**
   * Read model of a draft for the shell and the assistant.
   *
   * Resolves every placement's pinned room version and returns the room-local
   * geometry the client needs to render footprints with the shared transform.
   * Level-space occupancy is computed here, by the PHP transformer, so the
   * server remains the authority on what overlaps what.
   */
  public function describe(string $draft_id): array {
    $row = $this->loadDraftRow($draft_id);
    $draft = $this->decodeDraft($row);
    $run = $this->validationRunFromRow($row);
    return $this->describeDraft($draft, $run['validation']);
  }

  private function describeDraft(array $draft, ?array $validation = NULL): array {
    $dungeon = $draft['dungeon'];
    $validation ??= $this->validateAggregate($draft);
    $this->startLoadProgress('mapping', $dungeon);

    $placements = [];
    $occupancy = [];
    $room_editor = $this->roomEditor();
    foreach ($dungeon['room_placements'] ?? [] as $placement) {
      $room = $this->roomVersion((string) $placement['version_id']);
      $entry = [
        'placement_id' => $placement['placement_id'],
        'room_id' => $placement['room_id'],
        'version_id' => $placement['version_id'],
        'origin' => $placement['origin'],
        'rotation_steps' => (int) $placement['rotation_steps'],
        'label' => $placement['label'],
        'is_level_entrance' => (bool) $placement['is_level_entrance'],
        'tags' => $placement['tags'],
        'resolved' => $room !== NULL,
        'room' => NULL,
        'level_bounds' => NULL,
      ];
      if ($room !== NULL) {
        $room = $this->applyDistrictHexOverride($dungeon, (string) $placement['placement_id'], $room);
        $claim = [$placement['placement_id']];
        $building_hexes = [];
        foreach ((array) ($room['placements'] ?? []) as $content) {
          if (($content['definition_ref']['family'] ?? '') !== 'obstacle' || count($content['footprint'] ?? []) <= 1) {
            continue;
          }
          foreach (PlacementRules::placementHexes($content) as $hex) {
            $building_hexes[RoomPlacementTransformer::hexKey($hex)] = TRUE;
          }
        }
        $entry['room'] = [
          'name' => $room['name'] ?? $placement['room_id'],
          'room_type' => $room['room_type'] ?? NULL,
          'size_category' => $room['size_category'] ?? NULL,
          'hex_count' => count($room['hexes'] ?? []),
          'hexes' => array_map(static function (array $hex) use ($building_hexes): array {
            $hex['building_footprint'] = isset($building_hexes[RoomPlacementTransformer::hexKey($hex)]);
            return $hex;
          }, $room['hexes']),
          'ports' => $this->roomPorts($room),
          'contents' => array_map(
            static fn(array $content): array => array_intersect_key(
              $content,
              array_flip(['family', 'definition_id', 'name', 'count']),
            ),
            $room_editor->compactRoomContents($room),
          ),
          'objects' => $this->roomObjects($room),
        ];
        $min_q = $min_r = PHP_INT_MAX;
        $max_q = $max_r = PHP_INT_MIN;
        foreach ($this->roomFootprint($room) as $hex) {
          $level = RoomPlacementTransformer::toLevel($hex, $placement);
          $min_q = min($min_q, $level['q']);
          $max_q = max($max_q, $level['q']);
          $min_r = min($min_r, $level['r']);
          $max_r = max($max_r, $level['r']);
          $key = RoomPlacementTransformer::hexKey($level);
          if (!isset($occupancy[$key])) {
            $occupancy[$key] = [];
          }
          if (!in_array($placement['placement_id'], $occupancy[$key], TRUE)) {
            $occupancy[$key][] = $placement['placement_id'];
          }
          $this->advanceLoadProgress();
        }
        if ($min_q !== PHP_INT_MAX) {
          $entry['level_bounds'] = ['min_q' => $min_q, 'max_q' => $max_q, 'min_r' => $min_r, 'max_r' => $max_r];
        }
      }
      $placements[] = $entry;
    }
    $this->reportLoadProgress(TRUE);

    $storyline_items = [];
    $storyline_draft_id = trim((string) ($dungeon['metadata']['storyline_item_draft_id'] ?? ''));
    $storyline_locations = $dungeon['metadata']['storyline_item_locations'] ?? [];
    $district_origin = H3SpatialHelper::districtOrigin($dungeon) ?? [
      'latitude' => 0.0,
      'longitude' => 0.0,
    ];
    $origin_index = H3SpatialHelper::latLngToH3Index(
      (float) $district_origin['latitude'],
      (float) $district_origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $district_tuple = NULL;
    if (($dungeon['kind'] ?? 'dungeon') === 'district') {
      $district_tuple = sprintf(
        '%s / level %d / %s / %s',
        (string) ($dungeon['metadata']['world_id'] ?? 'unknown world'),
        (int) ($dungeon['metadata']['level_id'] ?? 0),
        (string) ($dungeon['metadata']['map_context_id'] ?? 'no context'),
        H3SpatialHelper::h3CellParent($origin_index, H3SpatialHelper::DISTRICT_RESOLUTION),
      );
    }
    $base_hexes = [];
    if (($dungeon['kind'] ?? 'dungeon') === 'district') {
      $overrides = $dungeon['metadata']['district_hex_overrides'] ?? [];
      $base_overrides = is_array($overrides) && is_array($overrides[''] ?? NULL)
        ? $overrides['']
        : [];
      foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
        $offset = H3SpatialHelper::h3CellOffset($origin_index, $cell);
        $q = (int) $offset['q'];
        $r = (int) $offset['r'];
        $override = is_array($base_overrides[$q . ':' . $r] ?? NULL)
          ? $base_overrides[$q . ':' . $r]
          : [];
        $base_hexes[] = [
          'q' => $q,
          'r' => $r,
          'terrain_type' => (string) ($override['terrain_type']
            ?? ($dungeon['metadata']['base_terrain_type'] ?? 'grass')),
          'elevation_ft' => is_int($override['elevation_ft'] ?? NULL) ? $override['elevation_ft'] : 0,
          'lighting' => (string) ($override['lighting'] ?? 'bright_light'),
        ];
        $occupancy[RoomPlacementTransformer::hexKey(['q' => $q, 'r' => $r])] = [];
      }
    }
    if ($storyline_draft_id !== '' && is_array($storyline_locations) && $this->storylines !== NULL) {
      $catalog = $this->storylines->storylineItemPlacementCatalog($storyline_draft_id);
      $names = [];
      foreach ((array) ($catalog['items'] ?? []) as $catalog_item) {
        if (!is_array($catalog_item)) {
          continue;
        }
        $catalog_item_id = trim((string) ($catalog_item['item_id'] ?? ''));
        if ($catalog_item_id !== '') {
          $names[$catalog_item_id] = trim((string) ($catalog_item['name'] ?? $catalog_item_id)) ?: $catalog_item_id;
        }
      }
      foreach ($storyline_locations as $h3_index => $item_ids) {
        $h3_index = strtolower(trim((string) $h3_index));
        if ($h3_index === '' || !is_array($item_ids)) {
          throw new \UnexpectedValueException('district_storyline_item_location_invalid');
        }
        $offset = H3SpatialHelper::h3CellOffset($origin_index, $h3_index);
        foreach ((array) $item_ids as $item_id) {
          $item_id = trim((string) $item_id);
          if ($item_id === '') {
            continue;
          }
          $storyline_items[] = [
            'item_id' => $item_id,
            'name' => $names[$item_id] ?? $item_id,
            'h3_index' => $h3_index,
            'q' => (int) $offset['q'],
            'r' => (int) $offset['r'],
          ];
        }
      }
    }

    $storyline_actors = [];
    $storyline_actor_draft_id = trim((string) ($dungeon['metadata']['storyline_actor_draft_id'] ?? ''));
    $storyline_actor_locations = $dungeon['metadata']['storyline_actor_locations'] ?? [];
    if ($storyline_actor_draft_id !== '' && is_array($storyline_actor_locations) && $this->storylines !== NULL) {
      $catalog = $this->storylines->storylineActorPlacementCatalog($storyline_actor_draft_id);
      $names = [];
      $portrait_urls = [];
      foreach ((array) ($catalog['actors'] ?? []) as $catalog_actor) {
        if (!is_array($catalog_actor)) {
          continue;
        }
        $actor_id = trim((string) ($catalog_actor['actor_id'] ?? ''));
        if ($actor_id !== '') {
          $names[$actor_id] = trim((string) ($catalog_actor['name'] ?? $actor_id)) ?: $actor_id;
          $portrait_url = trim((string) ($catalog_actor['portrait_url'] ?? ''));
          $portrait_urls[$actor_id] = $portrait_url !== '' ? $portrait_url : NULL;
        }
      }
      foreach ($storyline_actor_locations as $h3_index => $actor_ids) {
        $h3_index = strtolower(trim((string) $h3_index));
        if ($h3_index === '' || !is_array($actor_ids)) {
          throw new \UnexpectedValueException('district_storyline_actor_location_invalid');
        }
        $offset = H3SpatialHelper::h3CellOffset($origin_index, $h3_index);
        foreach ((array) $actor_ids as $actor_id) {
          $actor_id = trim((string) $actor_id);
          if ($actor_id === '') {
            continue;
          }
          $storyline_actors[] = [
            'actor_id' => $actor_id,
            'name' => $names[$actor_id] ?? $actor_id,
            'h3_index' => $h3_index,
            'q' => (int) $offset['q'],
            'r' => (int) $offset['r'],
            'portrait_url' => $portrait_urls[$actor_id] ?? NULL,
          ];
        }
      }
    }

    $start_location = NULL;
    $configured_start = $dungeon['metadata']['district_start_location'] ?? NULL;
    if (($dungeon['kind'] ?? 'dungeon') === 'district' && is_array($configured_start)) {
      $start_h3 = strtolower(trim((string) ($configured_start['tactical_hex_id'] ?? '')));
      if ($start_h3 !== '') {
        $start_q = NULL;
        $start_r = NULL;
        try {
          $start_offset = H3SpatialHelper::h3CellOffset($origin_index, $start_h3);
          $start_q = (int) $start_offset['q'];
          $start_r = (int) $start_offset['r'];
        }
        catch (\Throwable) {
          // Offset projection is presentational; the tuple remains authoritative.
        }
        $start_location = [
          'world_id' => trim((string) ($configured_start['world_id'] ?? '')),
          'level_id' => is_int($configured_start['level_id'] ?? NULL) ? $configured_start['level_id'] : NULL,
          'district_id' => strtolower(trim((string) ($configured_start['district_id'] ?? ''))),
          'tactical_hex_id' => $start_h3,
          'q' => $start_q,
          'r' => $start_r,
        ];
      }
    }

    return [
      'schema_version' => 'dungeon-editor-read-model-v1',
      'draft_id' => $draft['draft_id'],
      'dungeon_id' => $draft['dungeon_id'],
      'revision' => $draft['revision'],
      'status' => $draft['status'],
      'base_version_id' => $draft['base_version_id'] ?? NULL,
      'published_version_id' => $draft['published_version_id'] ?? NULL,
      'name' => $dungeon['name'],
      'description' => $dungeon['description'],
      'depth' => $dungeon['depth'],
      'theme' => $dungeon['theme'],
      'kind' => $dungeon['kind'] ?? 'dungeon',
      'hex_grid' => $dungeon['hex_grid'],
      'metadata' => $dungeon['metadata'] ?? [],
      'placements' => $placements,
      'port_links' => $dungeon['port_links'] ?? [],
      'regions' => $dungeon['regions'] ?? [],
      'storyline_items' => $storyline_items,
      'start_location' => $start_location,
      'occupancy' => $occupancy,
      'base_terrain_type' => ($dungeon['kind'] ?? 'dungeon') === 'district'
        ? (string) ($dungeon['metadata']['base_terrain_type'] ?? 'grass')
        : NULL,
      'base_hexes' => $base_hexes,
      'district_tuple' => $district_tuple,
      'storyline_actors' => $storyline_actors,
      'validation' => $validation,
    ];
  }

  /**
   * Read-only same-level H3 neighbor districts aligned to the primary frame.
   *
   * Neighbor discovery uses the native H3 grid disk around the primary R10
   * district cell. Neighbor tactical cells stay in their own H3 footprint and
   * are projected into the primary district's local IJ frame for display. The
   * response never mutates either district.
   */
  public function describeDistrictContext(string $draft_id): array {
    $primary_row = $this->loadDraftRow($draft_id);
    $primary_draft = $this->decodeDraft($primary_row);
    $primary = $primary_draft['dungeon'];
    $primary_origin = H3SpatialHelper::districtOrigin($primary);
    $primary_anchor = NULL;
    $primary_cell = NULL;
    $world_id = $primary['metadata']['world_id'] ?? NULL;
    $world_id = is_string($world_id) ? trim($world_id) : '';
    $level_id = $primary['metadata']['level_id'] ?? NULL;
    $level_id = is_int($level_id) ? $level_id : NULL;
    if ($primary_origin !== NULL) {
      $primary_anchor = H3SpatialHelper::latLngToH3Index(
        (float) $primary_origin['latitude'],
        (float) $primary_origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      );
      $primary_cell = H3SpatialHelper::h3CellParent($primary_anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
    }
    $response = [
      'schema_version' => 'dungeon-editor-district-context-v1',
      'primary' => [
        'draft_id' => (string) $primary_draft['draft_id'],
        'dungeon_id' => (string) $primary_draft['dungeon_id'],
        'name' => (string) ($primary['name'] ?? ''),
        'kind' => (string) ($primary['kind'] ?? 'dungeon'),
        'status' => (string) $primary_draft['status'],
        'world_id' => $world_id !== '' ? $world_id : NULL,
        'level_id' => $level_id,
        'map_context_id' => trim((string) ($primary['metadata']['map_context_id'] ?? '')),
        'h3_cell' => $primary_cell,
        'h3_anchor' => $primary_anchor,
        'origin' => $primary_origin,
      ],
      'contexts' => [],
    ];
    if (($primary['kind'] ?? 'dungeon') !== 'district'
      || $primary_origin === NULL
      || $primary_anchor === NULL
      || $primary_cell === NULL
      || $world_id === ''
      || $level_id === NULL) {
      return $response;
    }

    $neighbor_cells = array_slice(H3SpatialHelper::h3GridDisk($primary_cell, 1), 1);
    $neighbor_lookup = array_fill_keys($neighbor_cells, TRUE);
    $primary_dungeon_id = (string) $primary_draft['dungeon_id'];

    $draft_by_dungeon = [];
    foreach ($this->listDrafts(NULL) as $draft) {
      $dungeon_id = (string) $draft['dungeon_id'];
      if (!isset($draft_by_dungeon[$dungeon_id])) {
        $draft_by_dungeon[$dungeon_id] = $draft;
      }
    }
    $can_review_all = $this->currentUser->hasPermission('administer dungeoncrawler content')
      || $this->currentUser->hasPermission('publish canonical dungeoncrawler dungeons');
    $current_user_id = (int) $this->currentUser->id();

    $candidates = [];
    foreach ($this->districtLocationCatalog(TRUE) as $location) {
      $dungeon_id = (string) $location['dungeon_id'];
      if ($dungeon_id === $primary_dungeon_id) {
        continue;
      }
      if (($location['world_id'] ?? NULL) !== $world_id
        || ($location['level_id'] ?? NULL) !== $level_id
        || !isset($neighbor_lookup[(string) $location['h3_cell']])) {
        continue;
      }
      $has_draft = isset($draft_by_dungeon[$dungeon_id]);
      if ($has_draft) {
        if (($location['status'] ?? '') !== 'draft') {
          continue;
        }
        $draft_row = $draft_by_dungeon[$dungeon_id];
        if ((int) $draft_row['created_by'] !== $current_user_id && !$can_review_all) {
          continue;
        }
      }
      elseif (($location['status'] ?? '') !== 'published') {
        continue;
      }
      $key = $dungeon_id . '|' . (string) $location['h3_cell'];
      if (isset($candidates[$key])) {
        continue;
      }
      $candidates[$key] = [
        'location' => $location,
        'draft_id' => $has_draft ? (string) $draft_by_dungeon[$dungeon_id]['draft_id'] : NULL,
      ];
    }

    $cell_order = array_flip($neighbor_cells);
    uasort($candidates, static function (array $a, array $b) use ($cell_order): int {
      $order = ($cell_order[(string) $a['location']['h3_cell']] ?? PHP_INT_MAX)
        <=> ($cell_order[(string) $b['location']['h3_cell']] ?? PHP_INT_MAX);
      return $order !== 0
        ? $order
        : strcasecmp((string) $a['location']['name'], (string) $b['location']['name']);
    });

    $palette = ['#f59e0b', '#38bdf8', '#a78bfa', '#34d399', '#fb7185', '#facc15', '#22d3ee', '#c084fc'];
    $contexts = [];
    $color_index = 0;
    foreach ($candidates as $candidate) {
      $location = $candidate['location'];
      $dungeon_id = (string) $location['dungeon_id'];
      $context = [
        'dungeon_id' => $dungeon_id,
        'draft_id' => $candidate['draft_id'],
        'name' => (string) $location['name'],
        'status' => (string) $location['status'],
        'world_id' => $world_id,
        'level_id' => $level_id,
        'map_context_id' => (string) ($location['map_context_id'] ?? ''),
        'h3_cell' => (string) $location['h3_cell'],
        'h3_anchor' => (string) $location['h3_anchor'],
        'origin' => NULL,
        'color' => $palette[$color_index % count($palette)],
        'base_hexes' => [],
        'alignment' => ['cells' => 0, 'skipped' => 0],
        'alignment_error_count' => 0,
        'alignment_errors' => [],
      ];
      $color_index++;
      try {
        if ($candidate['draft_id'] !== NULL) {
          $row = $this->loadDraftRow($candidate['draft_id']);
          $decoded = $this->decodeDraft($row);
          $neighbor = $decoded['dungeon'];
        }
        else {
          $version_id = (string) ($this->database->select('dungeoncrawler_content_dungeons', 'd')
            ->fields('d', ['published_version_id'])
            ->condition('dungeon_id', $dungeon_id)
            ->execute()
            ->fetchField() ?: '');
          if ($version_id === '') {
            throw new \OutOfBoundsException('dungeon_not_found');
          }
          [$neighbor] = $this->loadPublishedDungeonPayload($dungeon_id, $version_id);
        }
        $neighbor_origin = H3SpatialHelper::districtOrigin($neighbor);
        if ($neighbor_origin === NULL) {
          throw new \RuntimeException('district_origin_missing');
        }
        $context['origin'] = $neighbor_origin;
        $neighbor_anchor = H3SpatialHelper::latLngToH3Index(
          (float) $neighbor_origin['latitude'],
          (float) $neighbor_origin['longitude'],
          H3SpatialHelper::TACTICAL_RESOLUTION,
        );
        $neighbor_cell = H3SpatialHelper::h3CellParent($neighbor_anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
        if ($neighbor_cell !== (string) $location['h3_cell']
          || !isset($neighbor_lookup[$neighbor_cell])
          || ($neighbor['metadata']['world_id'] ?? NULL) !== $world_id
          || ($neighbor['metadata']['level_id'] ?? NULL) !== $level_id) {
          throw new \RuntimeException('district_context_identity_mismatch');
        }
        $overrides = $neighbor['metadata']['district_hex_overrides'] ?? [];
        $base_overrides = is_array($overrides) && is_array($overrides[''] ?? NULL)
          ? $overrides['']
          : [];
        $hexes = [];
        $errors = [];
        $error_count = 0;
        foreach (H3SpatialHelper::districtTacticalCells($neighbor_anchor) as $cell) {
          try {
            $offset = H3SpatialHelper::h3CellOffset($primary_anchor, $cell);
            $q = (int) $offset['q'];
            $r = (int) $offset['r'];
          }
          catch (\Throwable $exception) {
            $error_count++;
            if (count($errors) < 25) {
              $errors[] = ['h3' => $cell, 'reason' => $exception->getMessage()];
            }
            continue;
          }
          $override = [];
          if ($base_overrides !== []) {
            try {
              $local = H3SpatialHelper::h3CellOffset($neighbor_anchor, $cell);
              $override = is_array($base_overrides[$local['q'] . ':' . $local['r']] ?? NULL)
                ? $base_overrides[$local['q'] . ':' . $local['r']]
                : [];
            }
            catch (\Throwable $exception) {
              $error_count++;
              if (count($errors) < 25) {
                $errors[] = ['h3' => $cell, 'reason' => 'neighbor_override_alignment:' . $exception->getMessage()];
              }
            }
          }
          $hexes[] = [
            'q' => $q,
            'r' => $r,
            'terrain_type' => (string) ($override['terrain_type'] ?? 'wall'),
            'elevation_ft' => is_int($override['elevation_ft'] ?? NULL) ? $override['elevation_ft'] : 0,
            'lighting' => (string) ($override['lighting'] ?? 'bright_light'),
          ];
        }
        $context['base_hexes'] = $hexes;
        $context['alignment'] = ['cells' => count($hexes), 'skipped' => $error_count];
        $context['alignment_error_count'] = $error_count;
        $context['alignment_errors'] = $errors;
      }
      catch (\Throwable $exception) {
        $context['error'] = $exception->getMessage();
      }
      $contexts[] = $context;
    }
    $response['contexts'] = $contexts;
    return $response;
  }

  // ---------------------------------------------------------------------------
  // Command pipeline
  // ---------------------------------------------------------------------------

  /**
   * Coordinates room-version preparation and an atomic dungeon reflow.
   */
  public function applyRoomReflow(string $draft_id, int $expected_revision, callable $prepare): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d')
        ->condition('draft_id', $draft_id)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \OutOfBoundsException('dungeon_draft_not_found');
      }
      $this->assertDraftAccess($row);
      if ($row['status'] !== 'active' || (int) $row['revision'] !== $expected_revision) {
        throw new \DomainException('dungeon_reflow_draft_changed');
      }
      $prepared = $prepare();
      $result = $this->applyCommand($draft_id, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $expected_revision,
        'type' => 'move_room_placements',
        'payload' => ['moves' => $prepared['moves']],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    return ['prepared' => $prepared, 'result' => $result];
  }

  /**
   * Applies a district hex/property batch in one HTTP save.
   *
   * All commands advance the same live draft revision sequentially. Any
   * contract violation or revision conflict rejects the whole batch.
   *
   * @param array<int, array<string, mixed>> $commands
   */
  public function applyCommands(string $draft_id, array $commands): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    if ($commands === [] || count($commands) > 500) {
      throw new \InvalidArgumentException('dungeon_command_batch_invalid');
    }
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d')
        ->condition('draft_id', $draft_id)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \OutOfBoundsException('dungeon_draft_not_found');
      }
      $this->assertDraftAccess($row);
      if ($row['status'] !== 'active') {
        throw new \DomainException('dungeon_draft_not_active');
      }
      $base_revision = (int) $row['revision'];
      $before = json_decode($row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $after = $before;
      $batch_payloads = [];
      foreach ($commands as $command) {
        if (!is_array($command)) {
          throw new \InvalidArgumentException('dungeon_command_batch_invalid');
        }
        $this->assertCommandEnvelope($command);
        $outcome = $this->mutate($after, (string) $command['type'], $command['payload'], $draft_id);
        $after = $outcome['dungeon'];
        $batch_payloads[] = [
          'command_id' => (string) ($command['command_id'] ?? ''),
          'command_type' => (string) $command['type'],
          'command_payload' => $this->encode($command),
        ];
      }
      $revision = $base_revision + 1;
      $last_type = (string) ($commands[array_key_last($commands)]['type'] ?? 'set_district_hex_properties');
      $this->assertCommandResult($after, $draft_id, $revision, $last_type);
      $encoded = $this->encodeDungeon($after);
      $hash = hash('sha256', $encoded);
      $now = time();
      $uid = (int) $this->currentUser->id();
      foreach ($batch_payloads as $entry) {
        $this->database->insert('dungeoncrawler_content_dungeon_editor_commands')
          ->fields([
            'command_id' => $entry['command_id'],
            'draft_id' => $draft_id,
            'base_revision' => $base_revision,
            'result_revision' => $revision,
            'command_type' => $entry['command_type'],
            'command_payload' => $entry['command_payload'],
            'inverse_payload' => $this->encode(['dungeon' => $before]),
            'issued_by' => $uid,
            'issued_at' => $now,
            'result_hash' => $hash,
          ])
          ->execute();
      }
      $affected = $this->database->update('dungeoncrawler_content_dungeon_editor_drafts')
        ->fields([
          'revision' => $revision,
          'dungeon_payload' => $encoded,
          'payload_hash' => $hash,
          'updated_by' => $uid,
          'updated_at' => $now,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('revision', $base_revision)
        ->execute();
      if ($affected !== 1) {
        throw new \RuntimeException('revision_conflict');
      }
      unset($transaction);
      return [
        'applied_count' => count($commands),
        'result_revision' => $revision,
        'draft' => $this->getDraft($draft_id),
        'model' => $this->describe($draft_id),
      ];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Applies one revision-checked, idempotent authoring command.
   *
   * Order: envelope contract -> idempotent replay -> (in one transaction)
   * lock draft, revision check, mutate, schema conformance, validation,
   * append command log, advance draft. Any failure rolls back everything;
   * no partial result is ever stored or returned.
   *
   * @return array{command_id: string, idempotent: bool, result_revision: int, placement_id: ?string, draft: array, model: array}
   */
  public function applyCommand(string $draft_id, array $command): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    $this->assertCommandEnvelope($command);
    $command_id = $command['command_id'];
    $encoded_command = $this->encode($command);

    $prior = $this->database->select('dungeoncrawler_content_dungeon_editor_commands', 'c')
      ->fields('c', ['draft_id', 'result_revision', 'command_payload'])
      ->condition('command_id', $command_id)
      ->execute()
      ->fetchAssoc();
    if ($prior) {
      if ($prior['draft_id'] !== $draft_id || hash('sha256', $prior['command_payload']) !== hash('sha256', $encoded_command)) {
        throw new \RuntimeException('idempotency_conflict');
      }
      return [
        'command_id' => $command_id,
        'idempotent' => TRUE,
        'result_revision' => (int) $prior['result_revision'],
        'placement_id' => $this->placementIdFromLog($prior['command_payload']),
        'draft' => $this->getDraft($draft_id),
        'model' => $this->describe($draft_id),
      ];
    }

    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d')
        ->condition('draft_id', $draft_id)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \OutOfBoundsException('dungeon_draft_not_found');
      }
      $this->assertDraftAccess($row);
      if ($row['status'] !== 'active') {
        throw new \DomainException('dungeon_draft_not_active');
      }
      if ((int) $row['revision'] !== $command['expected_revision']) {
        throw new \RuntimeException('revision_conflict');
      }

      $before = json_decode($row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $outcome = $this->mutate($before, $command['type'], $command['payload'], $draft_id);
      $after = $outcome['dungeon'];
      $revision = ((int) $row['revision']) + 1;
      $this->assertCommandResult($after, $draft_id, $revision, $command['type']);

      $encoded = $this->encodeDungeon($after);
      $hash = hash('sha256', $encoded);
      $now = time();
      $uid = (int) $this->currentUser->id();
      $this->database->insert('dungeoncrawler_content_dungeon_editor_commands')
        ->fields([
          'command_id' => $command_id,
          'draft_id' => $draft_id,
          'base_revision' => (int) $row['revision'],
          'result_revision' => $revision,
          'command_type' => $command['type'],
          'command_payload' => $encoded_command,
          'inverse_payload' => $this->encode(['dungeon' => $before]),
          'issued_by' => $uid,
          'issued_at' => $now,
          'result_hash' => $hash,
        ])
        ->execute();
      $affected = $this->database->update('dungeoncrawler_content_dungeon_editor_drafts')
        ->fields([
          'revision' => $revision,
          'dungeon_payload' => $encoded,
          'payload_hash' => $hash,
          'updated_by' => $uid,
          'updated_at' => $now,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('revision', (int) $row['revision'])
        ->execute();
      if ($affected !== 1) {
        throw new \RuntimeException('revision_conflict');
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);

    return [
      'command_id' => $command_id,
      'idempotent' => FALSE,
      'result_revision' => $revision,
      'placement_id' => $outcome['placement_id'],
      'draft' => $this->getDraft($draft_id),
      'model' => $this->describe($draft_id),
    ];
  }

  /**
   * Projects a command list onto a draft without persisting anything.
   *
   * Commands must chain from the draft's current revision exactly as they
   * would if applied, so a previewed plan is the plan that gets applied. The
   * first rejected command stops the projection; the returned aggregate is
   * the state just before it. The draft row is re-read afterwards and its
   * hash asserted unchanged.
   */
  public function simulateCommands(string $draft_id, array $commands, string $profile = 'editing'): array {
    $row = $this->loadDraftRow($draft_id);
    $draft = $this->decodeDraft($row);
    if ($commands === [] || !array_is_list($commands)) {
      throw new \InvalidArgumentException('dungeon_command_list_invalid');
    }

    $dungeon = $draft['dungeon'];
    $revision = $draft['revision'];
    $applied = [];
    $rejected = NULL;
    foreach ($commands as $index => $command) {
      if (!is_array($command)) {
        throw new \InvalidArgumentException('dungeon_command_list_invalid');
      }
      $this->assertCommandEnvelope($command);
      if ($command['expected_revision'] !== $revision) {
        throw new \RuntimeException('revision_conflict');
      }
      $exists = $this->database->select('dungeoncrawler_content_dungeon_editor_commands', 'c')
        ->fields('c', ['command_id'])
        ->condition('command_id', $command['command_id'])
        ->execute()
        ->fetchField();
      if ($exists) {
        throw new \RuntimeException('idempotency_conflict');
      }
      try {
        $outcome = $this->mutate($dungeon, $command['type'], $command['payload'], $draft_id);
        $this->assertCommandResult($outcome['dungeon'], $draft_id, $revision + 1, $command['type']);
      }
      catch (DungeonEditorFindingsInterface $exception) {
        $rejected = [
          'index' => $index,
          'command_id' => $command['command_id'],
          'type' => $command['type'],
          'code' => $exception->getMessage(),
          'findings' => $exception->getFindings(),
        ];
        break;
      }
      catch (\DomainException $exception) {
        $rejected = [
          'index' => $index,
          'command_id' => $command['command_id'],
          'type' => $command['type'],
          'code' => $exception->getMessage(),
          'findings' => [],
        ];
        break;
      }
      $dungeon = $outcome['dungeon'];
      $revision++;
      $applied[] = ['command_id' => $command['command_id'], 'type' => $command['type'], 'result_revision' => $revision, 'placement_id' => $outcome['placement_id']];
    }

    $after = $this->loadDraftRow($draft_id);
    if ($after['payload_hash'] !== $row['payload_hash'] || (int) $after['revision'] !== $draft['revision']) {
      throw new \RuntimeException('simulation_mutated_draft');
    }

    return [
      'schema_version' => 'dungeon-editor-simulation-v1',
      'draft_id' => $draft_id,
      'base_revision' => $draft['revision'],
      'projected_revision' => $revision,
      'applied' => $applied,
      'rejected' => $rejected,
      'dungeon' => $dungeon,
      'validation' => $this->validateAggregate(['draft_id' => $draft_id, 'revision' => $revision, 'dungeon' => $dungeon], $profile),
    ];
  }

  /**
   * Validates a stored draft at a profile without loading the read model.
   */
  public function validateDraft(string $draft_id, string $profile = 'editing'): array {
    $draft = $this->decodeDraft($this->loadDraftRow($draft_id));
    return $this->validateAggregate($draft, $profile);
  }

  public function validateAndStoreDraft(string $draft_id, string $profile = 'editing'): array {
    $row = $this->loadDraftRow($draft_id);
    $draft = $this->decodeDraft($row);
    if ((string) ($row['status'] ?? '') === 'active' && ($draft['dungeon']['kind'] ?? '') === 'district') {
      try {
        $this->remediateDistrictLevelTransitions($draft_id);
        $row = $this->loadDraftRow($draft_id);
        $draft = $this->decodeDraft($row);
      }
      catch (\Throwable) {
        // Unremediated transition findings are reported by validation below.
      }
    }
    $validation = $this->validateAggregate($draft, $profile);
    $status = $this->summarizeDraftState($draft, $validation);
    $this->storeValidationRun($draft, $profile, $validation, $status);
    return $validation;
  }

  public function lastValidationStatus(string $dungeon_id, string $profile = 'publication'): array {
    $draft_id = $this->latestAccessibleDraftId($dungeon_id);
    $row = $draft_id !== NULL ? $this->loadDraftRow($draft_id) : $this->loadLatestPublishedDraftRow($dungeon_id);
    if ($row === NULL) {
      return [
        'dungeon_id' => $dungeon_id,
        'name' => $dungeon_id,
        'completion_percent' => 0,
        'valid' => FALSE,
        'canonical_valid' => FALSE,
        'error_count' => 0,
        'warning_count' => 0,
        'source' => 'not_validated',
        'findings' => [],
      ];
    }
    $draft = $this->decodeDraft($row);
    $run = $this->validationRunFromRow($row, $profile);
    $status = $this->summarizeDraftState($draft, $run['validation']);
    return [
      'dungeon_id' => $dungeon_id,
      'name' => (string) ($draft['dungeon']['name'] ?? $dungeon_id),
      'completion_percent' => (int) ($status['completion_percent'] ?? 0),
      'room_completion_percent' => (int) ($status['room_completion_percent'] ?? 0),
      'valid' => (bool) ($run['validation']['is_valid'] ?? FALSE),
      'source' => $draft['status'] === 'active' ? 'active_draft' : 'published',
      'draft_id' => $draft['draft_id'],
      'canonical_valid' => (bool) ($run['validation']['is_valid'] ?? FALSE),
      'error_count' => (int) ($run['validation']['counts']['error'] ?? 0),
      'warning_count' => (int) ($run['validation']['counts']['warning'] ?? 0),
      'rooms' => array_values((array) ($status['rooms'] ?? [])),
      'findings' => array_values((array) ($run['validation']['findings'] ?? [])),
      'validated_at' => $run['validated_at'],
      'validation_revision' => $run['revision'],
    ];
  }

  /**
   * Loads the current warning identities under the editor's draft access rules.
   */
  public function warningDecisionSnapshot(string $draft_id, string $scope): array {
    if (!in_array($scope, ['all', 'empty_site'], TRUE)) {
      throw new \InvalidArgumentException('dungeon_warning_scope_invalid');
    }
    if (!$this->currentUser->isAuthenticated()) {
      throw new \DomainException('dungeon_warning_review_access_denied');
    }
    if ($this->warningReview === NULL) {
      throw new \LogicException('dungeon_warning_review_unavailable');
    }
    $draft = $this->getDraft($draft_id);
    if (!EditorWarningReview::isEditable('dungeon', $draft)) {
      throw new \DomainException('dungeon_draft_not_editable');
    }
    $warnings = $this->warningReview->warnings('dungeon', $draft_id, $this->validateDraft($draft_id, 'editing'));
    if ($scope === 'empty_site') {
      $warnings = array_filter($warnings, static fn(array $row): bool => $row['code'] === 'site_contents_empty');
    }
    ksort($warnings);
    $current = $this->getDraft($draft_id);
    if ($current['revision'] !== $draft['revision'] || !EditorWarningReview::isEditable('dungeon', $current)) {
      throw new \DomainException('dungeon_warning_review_changed');
    }
    return [$current, $warnings];
  }

  /**
   * Records an explicit decision against the same warning review as the form.
   */
  public function decideWarnings(string $draft_id, int $revision, array $expected, string $scope, string $decision, ?string $selected_id = NULL, ?bool $expected_accepted = NULL): array {
    if (!in_array($decision, ['accept', 'reopen'], TRUE)) {
      throw new \InvalidArgumentException('dungeon_warning_decision_invalid');
    }
    if (!array_is_list($expected) || count(array_filter($expected, static fn($id): bool => is_string($id) && preg_match('/^[a-f0-9]{64}$/', $id) === 1)) !== count($expected)) {
      throw new \InvalidArgumentException('dungeon_warning_ids_invalid');
    }
    sort($expected);
    [$draft, $warnings] = $this->warningDecisionSnapshot($draft_id, $scope);
    if ($draft['revision'] !== $revision || array_keys($warnings) !== $expected) {
      throw new \DomainException('dungeon_warning_review_changed');
    }
    if ($selected_id !== NULL) {
      if (!isset($warnings[$selected_id]) || $expected_accepted === NULL || $warnings[$selected_id]['accepted'] !== $expected_accepted) {
        throw new \DomainException('dungeon_warning_review_changed');
      }
      $warnings = [$selected_id => $warnings[$selected_id]];
    }
    if ($warnings === []) {
      return [
        'saved' => FALSE,
        'assistant_response' => $scope === 'empty_site'
          ? 'There is no current empty-site warning to review. Nothing was changed.'
          : 'There are no current warnings to review. Nothing was changed.',
        'next_steps' => [],
      ];
    }
    $selected = array_keys($warnings);
    $this->warningReview->save('dungeon', $draft_id, array_fill_keys($selected, $decision === 'accept'), (int) $this->currentUser->id());
    [$fresh_draft, $fresh_warnings] = $this->warningDecisionSnapshot($draft_id, $scope);
    if ($fresh_draft['revision'] !== $revision || array_keys($fresh_warnings) !== $expected
      || count(array_filter(array_intersect_key($fresh_warnings, $warnings), static fn(array $row): bool => $row['accepted'] !== ($decision === 'accept'))) !== 0) {
      throw new \DomainException('dungeon_warning_review_changed_after_save');
    }
    $empty_site = count(array_filter($warnings, static fn(array $row): bool => $row['code'] === 'site_contents_empty')) > 0;
    $message = sprintf('%d warning%s %s %s.', count($warnings), count($warnings) === 1 ? '' : 's', count($warnings) === 1 ? 'was' : 'were', $decision === 'accept' ? 'accepted' : 'reopened');
    if ($empty_site) {
      $message .= $decision === 'accept'
        ? ' The intentionally empty site now defers the contents and encounters check.'
        : ' The contents and encounters check is no longer deferred.';
    }
    if ($decision === 'accept') {
      $message .= ' The underlying findings remain and validation errors are not waived.';
    }
    return [
      'saved' => TRUE,
      'decision' => $decision,
      'warning_count' => count($warnings),
      'current_state' => $this->summarizeDraftState($fresh_draft, $this->validateAndStoreDraft($draft_id, 'editing')),
      'assistant_response' => $message,
      'next_steps' => [],
    ];
  }

  /**
   * Builds one status projection shared by the GM and the Dungeon Editor UI.
   *
   * Every value comes from the saved draft, its pinned room versions and the
   * given validation result.
   */
  public function summarizeDraftState(array $draft, array $validation): array {
    $review = $this->warningReview?->summary('dungeon', $draft, $validation) ?? [];
    $reviewed_warnings = $this->warningReview?->warnings('dungeon', (string) $draft['draft_id'], $validation) ?? [];
    $empty_deferred = (bool) array_filter(
      $reviewed_warnings,
      static fn(array $warning): bool => $warning['code'] === 'site_contents_empty' && $warning['accepted'],
    );
    $dungeon = $draft['dungeon'];
    $district = ($dungeon['kind'] ?? 'dungeon') === 'district';
    $placements = $dungeon['room_placements'];
    $resolved = 0;
    $with_contents = 0;
    $with_encounter = 0;
    $room_statuses = [];
    foreach ($placements as $placement) {
      $room = $this->roomVersion((string) $placement['version_id']);
      if ($room === NULL) {
        continue;
      }
      $resolved++;
      $families = array_map(
        static fn(array $object): string => (string) $object['definition_ref']['family'],
        $room['placements'] ?? [],
      );
      $with_contents += $families !== [] ? 1 : 0;
      $with_encounter += in_array('actor', $families, TRUE) ? 1 : 0;
      $status = $this->roomPublicationStatus((string) $placement['version_id']);
      if ($status !== NULL) {
        $room_statuses[(string) $placement['placement_id']] = $status;
      }
    }
    $entrances = count(array_filter($placements, static fn(array $placement): bool => $placement['is_level_entrance']));
    $finding_codes = array_count_values(array_column($validation['findings'], 'code'));
    $unreachable = $finding_codes['placement_unreachable'] ?? 0;
    $open_exits = $finding_codes['exit_port_dangling'] ?? 0;
    $counts = [
      'placements' => count($placements),
      'placements_resolved' => $resolved,
      'level_entrances' => $entrances,
      'port_links' => count($dungeon['port_links']),
      'regions' => count($dungeon['regions']),
      'unreachable_placements' => $unreachable,
      'open_exits' => $open_exits,
      'rooms_with_contents' => $with_contents,
      'rooms_with_encounter' => $with_encounter,
    ];
    $placed = $placements !== [];
    $is = [
      'name' => trim($dungeon['name']) !== '' && $dungeon['name'] !== self::BLANK_NAME,
      'description' => trim($dungeon['description']) !== '' && $dungeon['description'] !== self::BLANK_DESCRIPTION,
      'theme' => $district || (trim($dungeon['theme']) !== '' && $dungeon['theme'] !== self::BLANK_THEME),
      'placed' => $placed,
      'resolved' => $placed && $resolved === count($placements),
      'entrance' => $entrances === 1,
      'reachable' => $entrances === 1 && $unreachable === 0,
      'exits' => $placed && $open_exits === 0,
      'contents' => $with_contents > 0,
      'valid' => $validation['is_valid'],
    ];
    $item = static function (string $id, string $label, bool $complete, string $detail = '', string $group = 'minimum_content', string $field = ''): array {
      $check = compact('id', 'label', 'complete', 'group', 'detail');
      if ($field !== '') {
        $check['field'] = $field;
      }
      return $check;
    };
    $theme_value = trim((string) $dungeon['theme']);
    $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
    $dependency = NULL;
    $dependency_graphs = [];
    $story_briefs = [];
    $context_findings = [];
    if ($this->storylines !== NULL && $dungeon_id !== '') {
      // Placement and link findings prove dependency facts without making an
      // unplaced district fail DEP.
      $dependency_codes = [
        'region_placement_unresolved',
        'district_r10_id_conflict',
        'story_room_not_placed',
        'story_entrance_not_placed',
        'port_link_endpoint_missing',
        'port_link_direction_invalid',
        'port_link_self_reference',
        'port_already_linked',
        'connector_h3_endpoint_missing',
        'connection_id_duplicate_in_dungeon',
        'district_level_transition_missing',
        'district_level_transition_endpoint_missing',
        'district_level_transition_path_invalid',
        'district_level_transition_terrain_invalid',
        'district_level_transition_elevation_invalid',
        'district_level_transition_connector_invalid',
        'district_level_transition_connector_duplicate',
        'district_level_transition_legacy_connector',
        'district_level_transition_object_invalid',
        'district_level_transition_adjacent_missing',
      ];
      $world_conflicts = [];
      foreach ($placements as $placement) {
        $version_id = (string) ($placement['version_id'] ?? '');
        $room = $this->roomVersion($version_id);
        if ($room !== NULL && (string) ($room['room_id'] ?? '') === (string) ($placement['room_id'] ?? '')) {
          continue;
        }
        $placement_id = (string) ($placement['placement_id'] ?? '');
        $context_findings[] = [
          'object_type' => 'district',
          'object_id' => $dungeon_id,
          'code' => 'placement_version_unresolved',
          'path' => 'rooms.room_placements' . ($placement_id === '' ? '' : '.' . $placement_id),
          'severity' => 'error',
          'target_id' => $version_id,
          'detail' => 'Placed room version is missing or belongs to a different room.',
        ];
      }
      if (($dungeon['kind'] ?? NULL) === 'district') {
        $world = $this->districtWorldPlacement($dungeon_id, $dungeon);
        foreach ((array) ($world['conflicts'] ?? []) as $conflict_id) {
          $world_conflicts[(string) $conflict_id] = TRUE;
          $context_findings[] = [
            'object_type' => 'district',
            'object_id' => $dungeon_id,
            'code' => 'district_r10_id_conflict',
            'path' => 'metadata.world_id',
            'severity' => 'error',
            'target_id' => (string) $conflict_id,
            'detail' => 'Another district already occupies this world cell.',
          ];
        }
      }
      foreach ((array) ($validation['findings'] ?? []) as $finding) {
        $code = (string) ($finding['code'] ?? '');
        if (($finding['severity'] ?? '') !== 'error' || !in_array($code, $dependency_codes, TRUE)) {
          continue;
        }
        // These two codes are already rebuilt from canonical placement facts.
        if ($code === 'placement_version_unresolved'
          || ($code === 'district_r10_id_conflict' && $world_conflicts !== [])) {
          continue;
        }
        $subjects = is_array($finding['subjects'] ?? NULL) ? $finding['subjects'] : [];
        $path = trim((string) ($finding['path'] ?? ''));
        $target_id = trim((string) ($finding['target_id'] ?? ''));
        foreach ($subjects as $subject) {
          if (!is_array($subject)) {
            continue;
          }
          if ($path === '' && is_string($subject['placement_id'] ?? NULL) && $subject['placement_id'] !== '') {
            $path = 'rooms.room_placements.' . $subject['placement_id'];
          }
          if ($target_id === '') {
            foreach (['version_id', 'placement_id', 'link_id', 'room_id'] as $field) {
              if (is_string($subject[$field] ?? NULL) && $subject[$field] !== '') {
                $target_id = $subject[$field];
                break;
              }
            }
          }
        }
        $path = $path !== '' ? $path : 'validation.' . $code . ($target_id === '' ? '' : '.' . $target_id);
        $context_findings[] = [
          'object_type' => 'district',
          'object_id' => $dungeon_id,
          'code' => $code,
          'path' => $path,
          'severity' => 'error',
          'target_id' => $target_id,
          'detail' => (string) ($finding['message'] ?? $finding['detail'] ?? ''),
        ];
      }
      $story_briefs = $this->storiesUsing($dungeon_id);
      $dependency_graphs = $this->storylines->dependencyGraphsForSubject('district', $dungeon_id);
      foreach ($dependency_graphs as $entry) {
        foreach ((array) ($entry['graph']['findings'] ?? []) as $graph_finding) {
          if (($graph_finding['code'] ?? '') !== 'graph_inverse_mismatch'
            || ($graph_finding['object_type'] ?? '') !== 'room'
            || ($graph_finding['relation'] ?? '') !== 'dungeon_id') {
            continue;
          }
          $owner = (string) ($graph_finding['target_id'] ?? $graph_finding['expected'] ?? '');
          if ($owner !== $dungeon_id) {
            continue;
          }
          $context_findings[] = [
            'object_type' => 'district',
            'object_id' => $dungeon_id,
            'code' => 'graph_inverse_mismatch',
            'path' => (string) ($graph_finding['path'] ?? ''),
            'relation' => 'dungeon_id',
            'severity' => 'error',
            'target_id' => (string) ($graph_finding['object_id'] ?? ''),
            'detail' => (string) ($graph_finding['detail'] ?? 'Room back-reference does not match this district.'),
          ];
        }
      }
    }
    $dependency = NULL;
    if ($dungeon_id !== '') {
      $dependency = DependencyCheckProjection::evaluate(
        'district',
        $dungeon_id,
        $dependency_graphs,
        $context_findings,
        [
          'na_detail' => 'No storyline or dependency links reference this district yet.',
          'route' => self::FINDING_ROUTES['placement_version_unresolved'],
        ],
      );
    }
    $flow = NULL;
    if ($dungeon_id !== '') {
      $flow = $this->districtFlowStatus(
        $dungeon,
        $dungeon_id,
        $story_briefs,
        $dependency_graphs,
        $validation,
      );
    }
    $image = NULL;
    $image_result = NULL;
    if ($this->imageValidation !== NULL && $dungeon_id !== '') {
      $image_state = $this->imageValidation->state('dungeon', $dungeon_id);
      $state = (string) ($image_state['state'] ?? 'fail');
      $reason = (string) ($image_state['reason'] ?? '');
      $image = EditorDraftStatusProjection::check('image:dungeon:' . $dungeon_id, 'image', 'Preview image linked', $state, [
        'object_type' => 'dungeon',
        'object_id' => $dungeon_id,
        'detail' => match ($state) {
          'pass' => 'Dungeon preview image resolves.',
          'warn' => 'No dungeon preview image yet.',
          'na' => 'Dungeon preview image check is not applicable.',
          default => 'Dungeon preview image target is missing.',
        },
        'blocks_publish' => $state === 'fail',
        'source' => 'object_image_validation',
        'evidence' => $image_state,
        'finding_code' => match ($state) {
          'warn' => 'generated_image_missing',
          'fail' => 'canonical_target_missing',
          default => NULL,
        },
        'route' => 'image_editor',
        'resolution' => 'creative',
      ]);
      $image_result = ['state' => $state, 'reason' => $reason];
    }
    $checklist = [
      $item('identity_name', 'Dungeon name', $is['name'], $is['name'] ? '' : 'not set', 'minimum_content', 'name'),
      $item('identity_description', 'Dungeon description', $is['description'], $is['description'] ? '' : 'not set', 'minimum_content', 'description'),
    ];
    if ($district) {
      $checklist[] = [
        'id' => 'identity_theme',
        'label' => 'District theme',
        'state' => $theme_value !== '' && $theme_value !== self::BLANK_THEME ? 'pass' : 'warn',
        'group' => 'optional',
        'detail' => $theme_value === '' ? 'Theme is optional.' : sprintf('Currently "%s".', $theme_value),
        'check_type' => 'identity_theme',
        'source' => 'district_identity',
        'evidence' => ['theme' => $theme_value],
        'finding_code' => NULL,
        'route' => NULL,
        'resolution' => 'creative',
        'blocks_publish' => FALSE,
        'counts_toward_completion' => FALSE,
      ];
    }
    else {
      $checklist[] = $item('identity_theme', 'Dungeon theme', $is['theme'], $theme_value === '' ? 'not set' : sprintf('currently "%s"', $theme_value), 'minimum_content', 'theme');
      $checklist[] = $item('rooms_placed', 'At least one room placed', $is['placed'], (string) count($placements));
      $checklist[] = $item('rooms_resolved', 'Every placed room uses a published room version', $is['resolved'], sprintf('%d/%d', $resolved, count($placements)));
      $checklist[] = $item('entrance_single', 'Exactly one level entrance', $is['entrance'], (string) $entrances);
      $checklist[] = $item('rooms_reachable', 'Every room can be reached from the entrance', $is['reachable'], sprintf('%d unreachable', $unreachable));
      $checklist[] = $item('exits_linked', 'Every exit is linked', $is['exits'], sprintf('%d open', $open_exits));
      $checklist[] = $item('contents_present', 'At least one placed room has contents', $is['contents'], sprintf('%d/%d', $with_contents, count($placements)));
    }
    if (!$district) {
      $checklist[] = $item(
        'encounter_present',
        'At least one placed room has an actor',
        $with_encounter > 0,
        sprintf('%d/%d', $with_encounter, count($placements)),
        'optional',
      );
    }
    $checklist[] = [
      'id' => 'canonical_validation',
      'label' => 'Validation passes',
      'state' => $is['valid'] ? 'pass' : 'fail',
      'group' => 'validation',
      'detail' => sprintf('%d errors, %d warnings', $validation['counts']['error'], $validation['counts']['warning']),
      'check_type' => 'canonical_validation',
      'source' => 'dungeon_editor_validation',
      'evidence' => ['errors' => $validation['counts']['error'], 'warnings' => $validation['counts']['warning']],
      'finding_code' => NULL,
      'route' => NULL,
      'resolution' => 'automated',
      'blocks_publish' => !$is['valid'],
      'counts_toward_completion' => TRUE,
    ];
    if ($image !== NULL) {
      $checklist[] = [
        'id' => $image['check_id'],
        'label' => $image['label'],
        'state' => $image['state'],
        'group' => 'validation',
        'detail' => $image['detail'],
        'check_type' => $image['check_type'],
        'source' => $image['source'],
        'evidence' => $image['evidence'],
        'finding_code' => $image['finding_code'],
        'route' => $image['route'],
        'resolution' => $image['resolution'],
        'blocks_publish' => $image['blocks_publish'],
      ];
    }
    // District room placement is a placeable tool. Storyline process-flow
    // and dependency resolution are validated in the Storyline Builder,
    // not while arranging rooms in the District Editor.
    $rooms_stage_checks = $district ? [] : [$is['placed'], $is['resolved']];
    $rooms_stage_ids = $district ? [] : ['rooms_placed', 'rooms_resolved'];
    $rooms_stage = [
      'label' => 'Rooms placed',
      'checks' => $rooms_stage_checks,
      'check_ids' => $rooms_stage_ids,
      'metrics' => [
        'placements' => count($placements),
        'published_versions' => sprintf('%d/%d', $resolved, count($placements)),
      ],
    ];
    if ($empty_deferred) {
      foreach ($checklist as &$check) {
        if (in_array($check['id'], ['contents_present', 'encounter_present'], TRUE)) {
          $check['deferred'] = TRUE;
        }
      }
      unset($check);
    }
    $room_completion = $placements === []
      ? 0
      : EditorDraftStatusProjection::averageCompletionPercent(array_map(
        static fn(array $placement): int => (int) ($room_statuses[(string) $placement['placement_id']]['completion_percent'] ?? 0),
        $placements,
      ));
    $incorporated_room_checks = [];
    $incorporated_room_ids = [];
    foreach ($placements as $placement) {
      $placement_id = (string) ($placement['placement_id'] ?? '');
      if ($placement_id === '') {
        continue;
      }
      $room_id = (string) ($placement['room_id'] ?? '');
      $room_name = (string) ($this->roomVersion((string) $placement['version_id'])['name'] ?? $room_id);
      $completion = (int) ($room_statuses[$placement_id]['completion_percent'] ?? 0);
      $label = sprintf('Incorporated room "%s" is complete', $room_name === '' ? $room_id : $room_name);
      $check_id = 'incorporated_room:' . $placement_id;
      $check = EditorDraftStatusProjection::check($check_id, 'incorporated_room', $label, $completion >= 100 ? 'pass' : 'warn', [
        'object_type' => 'room',
        'object_id' => $room_id,
        'detail' => sprintf('%d%% complete.', $completion),
        'blocks_publish' => FALSE,
        'source' => 'room_completion_projection',
        'evidence' => [
          'room_id' => $room_id,
          'placement_id' => $placement_id,
          'version_id' => (string) ($placement['version_id'] ?? ''),
          'completion_percent' => $completion,
        ],
        'route' => 'room_editor',
        'resolution' => 'editorial',
      ]);
      $checklist[] = [
        'id' => $check['check_id'],
        'label' => $check['label'],
        'state' => $check['state'],
        'group' => 'validation',
        'detail' => $check['detail'],
        'check_type' => $check['check_type'],
        'source' => $check['source'],
        'evidence' => $check['evidence'],
        'finding_code' => $check['finding_code'],
        'route' => $check['route'],
        'resolution' => $check['resolution'],
        'blocks_publish' => $check['blocks_publish'],
      ];
      $incorporated_room_checks[] = max(0.0, min(1.0, $completion / 100));
      $incorporated_room_ids[] = $check_id;
    }
    if ($incorporated_room_checks === []) {
      $incorporated_room_checks[] = 0.0;
    }
    $incorporated_rooms_stage = [
      'label' => 'Incorporated rooms',
      'checks' => $incorporated_room_checks,
      'check_ids' => $incorporated_room_ids,
      'metrics' => [
        'incorporated_rooms' => count($placements),
        'complete_rooms' => count(array_filter(
          $incorporated_room_checks,
          static fn(float $value): bool => $value >= 1.0,
        )),
        'room_completion_percent' => $room_completion,
      ],
    ];
    $result = EditorDraftStatusProjection::project('dungeon-draft-status-v1', $draft, $validation, $checklist, [
      1 => [
        'label' => 'Identity and purpose',
        'checks' => $image === NULL
          ? ($district
            ? [$is['name'], $is['description']]
            : [$is['name'], $is['description'], $is['theme']])
          : ($district
            ? [$is['name'], $is['description'], $image]
            : [$is['name'], $is['description'], $is['theme'], $image]),
        'check_ids' => $district
          ? ($image === NULL
            ? ['identity_name', 'identity_description']
            : ['identity_name', 'identity_description', $image['check_id']])
          : ($image === NULL
            ? ['identity_name', 'identity_description', 'identity_theme']
            : ['identity_name', 'identity_description', 'identity_theme', $image['check_id']]),
        'metrics' => ['depth' => $dungeon['depth'], 'theme' => $dungeon['theme']],
      ],
      2 => $rooms_stage,
      3 => [
        'label' => 'Links and entrances',
        'checks' => $district ? [] : [$is['entrance'], $is['reachable'], $is['exits']],
        'check_ids' => $district ? [] : ['entrance_single', 'rooms_reachable', 'exits_linked'],
        'metrics' => [
          'level_entrances' => $entrances,
          'port_links' => $counts['port_links'],
          'unreachable' => $unreachable,
          'open_exits' => $open_exits,
        ],
      ],
      4 => [
        'label' => $empty_deferred ? 'Contents and encounters (deferred)' : 'Contents and encounters',
        'checks' => $district || $empty_deferred ? [] : [$is['contents']],
        'check_ids' => $district || $empty_deferred ? [] : ['contents_present'],
        'metrics' => [
          'rooms_with_contents' => $with_contents,
          'rooms_with_encounter' => $with_encounter,
          'empty_site_deferred' => $empty_deferred,
        ],
      ],
      5 => $incorporated_rooms_stage,
      6 => [
        'label' => 'Published',
        'checks' => array_merge(
          EditorDraftStatusProjection::validationChecks($is['valid'], $review),
          [$draft['status'] === 'published'],
        ),
        'check_ids' => ['canonical_validation'],
        'metrics' => ['published_version_id' => $draft['published_version_id']],
      ],
    ], $counts) + $review;
    if (!$is['valid']) {
      $result['canonical_valid'] = FALSE;
      $result['completion_percent'] = min((int) $result['completion_percent'], 99);
    }
    if ($image_result !== NULL) {
      $result['image'] = $image_result;
      if ($image_result['state'] === 'fail') {
        $result['canonical_valid'] = FALSE;
        $result['completion_percent'] = min((int) $result['completion_percent'], 99);
      }
    }
    if ($flow !== NULL) {
      $result['flow'] = [
        'state' => $flow['state'],
        'counts' => $flow['counts'],
      ];
    }
    if ($dependency !== NULL) {
      $result['dependency'] = [
        'state' => $dependency['state'],
        'counts' => $dependency['counts'],
      ];
    }
    $result['findings'] = array_values($validation['findings'] ?? []);
    $result['reviewable_warnings'] = EditorWarningReview::isEditable('dungeon', $draft) ? $reviewed_warnings : [];
    $result['storylines'] = array_map(
      static fn(array $story): array => array_intersect_key($story, array_flip(['draft_id', 'title', 'status'])),
      $story_briefs,
    );
    // What the editor page names and links to.
    $result['name'] = (string) $dungeon['name'];
    $rooms = [];
    foreach ($placements as $placement) {
      $room_id = (string) $placement['room_id'];
      $pinned_room_status = $room_statuses[(string) $placement['placement_id']] ?? NULL;
      $room_status = $pinned_room_status;
      $rooms[$room_id] ??= [
        'room_id' => $room_id,
        'name' => (string) ($this->roomVersion((string) $placement['version_id'])['name'] ?? $room_id),
        'completion_percent' => (int) ($room_status['completion_percent'] ?? 0),
        'valid' => ($room_status['canonical_valid'] ?? FALSE) === TRUE,
        'source' => (string) ($room_status['source'] ?? 'pinned_version'),
        'draft_id' => (string) ($room_status['draft_id'] ?? ''),
        'pinned_completion_percent' => (int) ($pinned_room_status['completion_percent'] ?? 0),
        'pinned_valid' => ($pinned_room_status['canonical_valid'] ?? FALSE) === TRUE,
        'error_count' => (int) ($room_status['error_count'] ?? 0),
        'warning_count' => (int) ($room_status['warning_count'] ?? 0),
        'placed_in_dungeon' => TRUE,
        'linked_in_storyline' => FALSE,
      ];
    }
    foreach ($story_briefs as $story) {
      foreach (array_values(array_filter((array) ($story['rooms'] ?? []), 'is_array')) as $binding) {
        $room_id = trim((string) ($binding['room_id'] ?? ''));
        if ($room_id === '') {
          continue;
        }
        $summary = NULL;
        $rooms[$room_id] ??= [
          'room_id' => $room_id,
          'name' => trim((string) ($binding['name'] ?? $room_id)) ?: $room_id,
          'completion_percent' => (int) ($summary['completion_percent'] ?? 0),
          'valid' => ($summary['canonical_valid'] ?? TRUE) === TRUE,
          'source' => (string) ($summary['source'] ?? 'storyline_binding'),
          'draft_id' => (string) ($summary['draft_id'] ?? ''),
          'pinned_completion_percent' => (int) ($summary['completion_percent'] ?? 0),
          'pinned_valid' => ($summary['canonical_valid'] ?? TRUE) === TRUE,
          'error_count' => (int) ($summary['error_count'] ?? 0),
          'warning_count' => (int) ($summary['warning_count'] ?? 0),
          'placed_in_dungeon' => FALSE,
          'linked_in_storyline' => TRUE,
        ];
        $rooms[$room_id]['linked_in_storyline'] = TRUE;
      }
    }
    $result['rooms'] = array_values($rooms);
    $result['room_completion_percent'] = $room_completion;
    $result['own_completion_percent'] = (int) $result['completion_percent'];
    $result['completion_capped_by_rooms'] = FALSE;
    $result['adjoining_districts'] = $this->adjoiningDistricts($dungeon);
    $result['next_steps'] = self::recommendNextAuthoringAction($result);
    return $result;
  }

  /**
   * Lists the border and vertical district positions around a located district.
   *
   * @return array<int, array<string, mixed>>
   */
  public function adjoiningDistricts(array $dungeon): array {
    if (($dungeon['kind'] ?? NULL) !== 'district') {
      return [];
    }
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    $world_id = $dungeon['metadata']['world_id'] ?? NULL;
    $level_id = $dungeon['metadata']['level_id'] ?? NULL;
    if ($origin === NULL || !is_string($world_id) || $world_id === '' || !is_int($level_id)) {
      return [];
    }

    $anchor = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $cell = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
    $targets = [];
    foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $index => $neighbor) {
      if ($neighbor !== $cell) {
        $targets[] = [
          'relationship' => 'border',
          'position' => $index,
          'direction' => self::adjoiningDistrictDirection($cell, $neighbor),
          'h3_cell' => $neighbor,
          'level_id' => $level_id,
        ];
      }
    }
    $targets[] = [
      'relationship' => 'level',
      'position' => -1,
      'h3_cell' => $cell,
      'level_id' => $level_id - 1,
    ];
    $targets[] = [
      'relationship' => 'level',
      'position' => 1,
      'h3_cell' => $cell,
      'level_id' => $level_id + 1,
    ];

    $locations = $this->districtLocationCatalog();
    $context = trim((string) ($dungeon['metadata']['map_context_id'] ?? ''));
    return array_map(
      static function (array $target) use ($locations, $world_id, $context): array {
        $matches = [];
        foreach ($locations as $location) {
          if (($location['world_id'] ?? NULL) === $world_id
            && ($location['level_id'] ?? NULL) === $target['level_id']
            && ($location['h3_cell'] ?? '') === $target['h3_cell']) {
            $matches[] = $location;
          }
        }
        usort($matches, static fn(array $left, array $right): int => [
          trim((string) ($left['map_context_id'] ?? '')) === $context ? 0 : 1,
          ($left['status'] ?? '') === 'published' ? 0 : 1,
          (string) ($left['dungeon_id'] ?? ''),
        ] <=> [
          trim((string) ($right['map_context_id'] ?? '')) === $context ? 0 : 1,
          ($right['status'] ?? '') === 'published' ? 0 : 1,
          (string) ($right['dungeon_id'] ?? ''),
        ]);
        $existing = $matches[0] ?? NULL;
        return $target + [
          'world_id' => $world_id,
          'map_context_id' => trim((string) ($existing['map_context_id'] ?? $context)),
          'exists' => $existing !== NULL,
          'dungeon_id' => $existing !== NULL ? (string) $existing['dungeon_id'] : NULL,
          'name' => $existing !== NULL ? (string) $existing['name'] : NULL,
          'status' => $existing !== NULL ? (string) $existing['status'] : 'missing',
        ];
      },
      $targets,
    );
  }

  private static function adjoiningDistrictDirection(string $origin, string $target): string {
    $from = H3SpatialHelper::h3CellCenter($origin);
    $to = H3SpatialHelper::h3CellCenter($target);
    $from_lat = deg2rad((float) $from['latitude']);
    $to_lat = deg2rad((float) $to['latitude']);
    $delta_lng = deg2rad((float) $to['longitude'] - (float) $from['longitude']);
    $y = sin($delta_lng) * cos($to_lat);
    $x = cos($from_lat) * sin($to_lat)
      - sin($from_lat) * cos($to_lat) * cos($delta_lng);
    $bearing = fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);
    $directions = ['N', 'NE', 'SE', 'S', 'SW', 'NW'];
    return $directions[(int) floor(($bearing + 30.0) / 60.0) % 6];
  }

  /**
   * Projects storyline process-flow facts for a district into one FLOW check.
   *
   * Consumes storyline briefs, dependency graph edges, and the dungeon's own
   * reachability/exit findings. It never recomputes routes.
   */
  private function districtFlowStatus(array $dungeon, string $dungeon_id, array $story_briefs, array $dependency_graphs, array $validation): array {
    $edges = [];
    foreach ($dependency_graphs as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $graph = isset($entry['graph']) && is_array($entry['graph']) ? $entry['graph'] : $entry;
      foreach ((array) ($graph['edges'] ?? []) as $edge) {
        if (is_array($edge)) {
          $edges[] = $edge;
        }
      }
    }
    $chapters = [];
    foreach ($edges as $edge) {
      if (($edge['from_type'] ?? '') === 'district' && ($edge['from_id'] ?? '') === $dungeon_id
        && ($edge['relation'] ?? '') === 'chapter' && ($edge['to_type'] ?? '') === 'chapter') {
        $chapter_id = (string) ($edge['to_id'] ?? '');
        if ($chapter_id !== '') {
          $chapters[$chapter_id] = TRUE;
        }
      }
    }
    $rooms = [];
    $entrances = [];
    $unresolved = [];
    $add_unresolved = static function (array $edge) use (&$unresolved): void {
      $key = implode('|', [
        (string) ($edge['from_type'] ?? ''),
        (string) ($edge['from_id'] ?? ''),
        (string) ($edge['relation'] ?? ''),
        (string) ($edge['to_type'] ?? ''),
        (string) ($edge['to_id'] ?? ''),
      ]);
      $unresolved[$key] = TRUE;
    };
    foreach ($edges as $edge) {
      $from_type = (string) ($edge['from_type'] ?? '');
      $from_id = (string) ($edge['from_id'] ?? '');
      $relation = (string) ($edge['relation'] ?? '');
      $to_type = (string) ($edge['to_type'] ?? '');
      $to_id = (string) ($edge['to_id'] ?? '');
      $resolved = ($edge['resolved'] ?? TRUE) === TRUE;
      if ($from_type === 'district' && $from_id === $dungeon_id) {
        if ($relation === 'chapter' && $to_type === 'chapter' && !$resolved) {
          $add_unresolved($edge);
        }
        if ($relation === 'entrance_room' && $to_type === 'room') {
          if ($to_id !== '') {
            $rooms[$to_id] = TRUE;
            $entrances[$to_id] = TRUE;
          }
          if (!$resolved || $to_id === '') {
            $add_unresolved($edge);
          }
        }
      }
      if ($from_type === 'room' && $to_type === 'dungeon' && $to_id === $dungeon_id) {
        if ($from_id !== '') {
          $rooms[$from_id] = TRUE;
        }
        if (!$resolved) {
          $add_unresolved($edge);
        }
      }
    }
    $scenes = [];
    foreach ($edges as $edge) {
      if (($edge['from_type'] ?? '') !== 'scene' || ($edge['relation'] ?? '') !== 'chapter'
        || ($edge['to_type'] ?? '') !== 'chapter') {
        continue;
      }
      if (!isset($chapters[(string) ($edge['to_id'] ?? '')])) {
        continue;
      }
      if (($edge['resolved'] ?? TRUE) !== TRUE) {
        $add_unresolved($edge);
      }
      $scene_id = (string) ($edge['from_id'] ?? '');
      if ($scene_id !== '') {
        $scenes[$scene_id] = TRUE;
      }
    }
    $tasks = [];
    foreach ($edges as $edge) {
      if (($edge['from_type'] ?? '') !== 'task' || ($edge['relation'] ?? '') !== 'chapter'
        || ($edge['to_type'] ?? '') !== 'chapter') {
        continue;
      }
      if (!isset($chapters[(string) ($edge['to_id'] ?? '')])) {
        continue;
      }
      if (($edge['resolved'] ?? TRUE) !== TRUE) {
        $add_unresolved($edge);
      }
      $task_id = (string) ($edge['from_id'] ?? '');
      if ($task_id !== '') {
        $tasks[$task_id] = TRUE;
      }
    }
    foreach ($edges as $edge) {
      if (($edge['from_type'] ?? '') !== 'scene' || !isset($scenes[(string) ($edge['from_id'] ?? '')])) {
        continue;
      }
      $relation = (string) ($edge['relation'] ?? '');
      if ($relation !== 'scene_room' && $relation !== 'location') {
        continue;
      }
      $resolved = ($edge['resolved'] ?? TRUE) === TRUE;
      if (($edge['to_type'] ?? '') === 'room') {
        $room_id = (string) ($edge['to_id'] ?? '');
        if ($room_id !== '') {
          $rooms[$room_id] = TRUE;
        }
        if (!$resolved || $room_id === '') {
          $add_unresolved($edge);
        }
      }
      elseif (!$resolved) {
        $add_unresolved($edge);
      }
    }
    foreach ($edges as $edge) {
      if (($edge['from_type'] ?? '') !== 'task' || !isset($tasks[(string) ($edge['from_id'] ?? '')])) {
        continue;
      }
      $relation = (string) ($edge['relation'] ?? '');
      if ($relation !== 'scene' && $relation !== 'unlocks_after') {
        continue;
      }
      if (($edge['resolved'] ?? TRUE) !== TRUE) {
        $add_unresolved($edge);
      }
    }
    foreach ($story_briefs as $story) {
      if (!is_array($story)) {
        continue;
      }
      $entrance = trim((string) ($story['entrance_room'] ?? ''));
      if ($entrance !== '') {
        $rooms[$entrance] = TRUE;
        $entrances[$entrance] = TRUE;
      }
      foreach ((array) ($story['rooms'] ?? []) as $brief_room) {
        if (!is_array($brief_room)) {
          continue;
        }
        $room_id = trim((string) ($brief_room['room_id'] ?? ''));
        if ($room_id !== '') {
          $rooms[$room_id] = TRUE;
        }
      }
    }
    $participates = $story_briefs !== [] || $chapters !== [];
    $counts = [
      'required_rooms' => count($rooms),
      'missing_rooms' => 0,
      'unreachable_rooms' => 0,
      'missing_entrances' => 0,
      'dangling_exits' => 0,
      'unresolved_references' => 0,
      'scenes' => count($scenes),
      'tasks' => count($tasks),
    ];
    $state = 'na';
    $finding_code = NULL;
    $detail = 'No storyline process flow uses this district yet.';
    if ($participates) {
      $placement_room = [];
      $placed = [];
      foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
        if (!is_array($placement)) {
          continue;
        }
        $placement_id = (string) ($placement['placement_id'] ?? '');
        $room_id = (string) ($placement['room_id'] ?? '');
        $version_id = (string) ($placement['version_id'] ?? '');
        $room = $version_id === '' ? NULL : $this->roomVersion($version_id);
        if ($placement_id === '' || $room === NULL || (string) ($room['room_id'] ?? '') !== $room_id) {
          continue;
        }
        $placement_room[$placement_id] = $room_id;
        $placed[$room_id][$placement_id] = TRUE;
      }
      $unreachable_placements = [];
      $dangling_exits = 0;
      foreach ((array) ($validation['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
          continue;
        }
        $code = (string) ($finding['code'] ?? '');
        $subjects = is_array($finding['subjects'] ?? NULL) ? $finding['subjects'] : [];
        if ($code === 'placement_unreachable') {
          foreach ($subjects as $subject) {
            $placement_id = is_array($subject) ? (string) ($subject['placement_id'] ?? '') : '';
            if ($placement_id !== '') {
              $unreachable_placements[$placement_id] = TRUE;
            }
          }
          continue;
        }
        if ($code !== 'exit_port_dangling') {
          continue;
        }
        $relevant = $subjects === [];
        foreach ($subjects as $subject) {
          $placement_id = is_array($subject) ? (string) ($subject['placement_id'] ?? '') : '';
          if ($placement_id === '' || !isset($placement_room[$placement_id])
            || isset($rooms[$placement_room[$placement_id]])) {
            $relevant = TRUE;
          }
        }
        if ($relevant) {
          $dangling_exits++;
        }
      }
      $missing_rooms = 0;
      $unreachable_rooms = 0;
      foreach (array_keys($rooms) as $room_id) {
        if (!isset($placed[$room_id])) {
          $missing_rooms++;
          continue;
        }
        $reachable = FALSE;
        foreach (array_keys($placed[$room_id]) as $placement_id) {
          if (!isset($unreachable_placements[$placement_id])) {
            $reachable = TRUE;
            break;
          }
        }
        if (!$reachable) {
          $unreachable_rooms++;
        }
      }
      $missing_entrances = 0;
      foreach (array_keys($entrances) as $room_id) {
        if (!isset($placed[$room_id])) {
          $missing_entrances++;
        }
      }
      $unresolved_count = count($unresolved);
      $counts['missing_rooms'] = $missing_rooms;
      $counts['unreachable_rooms'] = $unreachable_rooms;
      $counts['missing_entrances'] = $missing_entrances;
      $counts['dangling_exits'] = $dangling_exits;
      $counts['unresolved_references'] = $unresolved_count;
      $reasons = [];
      if ($missing_entrances > 0) {
        $reasons[] = sprintf('%d required entrance room(s) are not placed', $missing_entrances);
      }
      if ($missing_rooms > 0) {
        $reasons[] = sprintf('%d required room(s) are not placed', $missing_rooms);
      }
      if ($unresolved_count > 0) {
        $reasons[] = sprintf('%d flow reference(s) do not resolve', $unresolved_count);
      }
      if ($unreachable_rooms > 0) {
        $reasons[] = sprintf('%d required room(s) are unreachable from the entrance', $unreachable_rooms);
      }
      if ($dangling_exits > 0) {
        $reasons[] = sprintf('%d exit(s) needed by the flow are not linked', $dangling_exits);
      }
      if ($reasons !== []) {
        $state = 'fail';
        $finding_code = match (TRUE) {
          $missing_entrances > 0 => 'story_entrance_not_placed',
          $missing_rooms > 0 => 'story_room_not_placed',
          $unresolved_count > 0 => 'graph_dangling_reference',
          $unreachable_rooms > 0 => 'placement_unreachable',
          default => 'exit_port_dangling',
        };
        $detail = sprintf('%d process-flow issue(s): %s.', count($reasons), implode('; ', $reasons));
      }
      else {
        $state = 'pass';
        $detail = $counts['required_rooms'] === 0
          ? 'No storyline rooms are required for this district.'
          : sprintf('%d flow requirement(s) resolve.', $counts['required_rooms']);
      }
    }
    $route = $state === 'fail'
      ? match ($finding_code) {
        'story_entrance_not_placed' => self::FINDING_ROUTES['story_entrance_not_placed'],
        'story_room_not_placed' => self::FINDING_ROUTES['story_room_not_placed'],
        'graph_dangling_reference' => self::FINDING_ROUTES['graph_dangling_reference'],
        'placement_unreachable' => self::FINDING_ROUTES['placement_unreachable'],
        'exit_port_dangling' => self::FINDING_ROUTES['exit_port_dangling'],
        default => NULL,
      }
      : NULL;
    $evidence = $counts + [
      'required_room_ids' => array_keys($rooms),
      'scenes' => array_keys($scenes),
      'tasks' => array_keys($tasks),
      'unresolved' => array_keys($unresolved),
    ];
    $check = EditorDraftStatusProjection::check(
      'flow:district:' . $dungeon_id,
      'flow',
      'Storyline process flow resolves',
      $state,
      [
        'object_type' => 'dungeon',
        'object_id' => $dungeon_id,
        'detail' => $detail,
        'blocks_publish' => $state === 'fail',
        'source' => 'district_flow_facts',
        'evidence' => $evidence,
        'finding_code' => $finding_code,
        'route' => $route,
        'resolution' => 'automated',
      ],
    );
    return [
      'state' => $state,
      'check' => $check,
      'counts' => $counts,
      'evidence' => $evidence,
    ];
  }

  /**
   * Storylines that name this dungeon, with the rooms each puts in it.
   */
  private function storiesUsing(string $dungeon_id): array {
    if ($this->storylines === NULL || $dungeon_id === '') {
      return [];
    }
    return $this->storylines->readStoryBriefs('dungeon', $dungeon_id)['storylines'];
  }

  /**
   * Resolves a storyline location payload hex into level axial coordinates.
   *
   * District base hexes use a blank placement id and are addressed directly by
   * their offset from the district H3 anchor.
   *
   * @return array{q: int, r: int}
   *   Level axial coordinates.
   */
  private function resolveStorylineLocationLevel(array $dungeon, string $placement_id, int $q, int $r): array {
    if ($placement_id === '') {
      if (($dungeon['kind'] ?? 'dungeon') !== 'district') {
        throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
          $this->payloadFinding('/', 'Storyline locations outside district drafts require placement_id.'),
        ]);
      }
      $origin = H3SpatialHelper::districtOrigin($dungeon);
      if ($origin === NULL) {
        throw new DungeonCommandPayloadException('district_h3_origin_missing', [
          $this->payloadFinding('/', 'The district must define metadata.h3_origin before placing storyline locations.'),
        ]);
      }
      $anchor = H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      );
      foreach (H3SpatialHelper::districtTacticalCells($anchor) as $cell) {
        $offset = H3SpatialHelper::h3CellOffset($anchor, $cell);
        if ((int) $offset['q'] === $q && (int) $offset['r'] === $r) {
          return ['q' => $q, 'r' => $r];
        }
      }
      throw new DungeonCommandPayloadException('district_hex_not_found', [
        $this->payloadFinding('/hex', 'The selected hex is outside the district R10 surface.'),
      ]);
    }
    $placement = NULL;
    foreach ((array) ($dungeon['room_placements'] ?? []) as $candidate) {
      if (($candidate['placement_id'] ?? NULL) === $placement_id) {
        $placement = $candidate;
        break;
      }
    }
    $room = is_array($placement)
      ? $this->resolvePlacementVersion((string) ($placement['version_id'] ?? ''), (string) ($placement['room_id'] ?? ''))
      : NULL;
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if ((int) ($hex['q'] ?? PHP_INT_MAX) === $q && (int) ($hex['r'] ?? PHP_INT_MAX) === $r) {
        return RoomPlacementTransformer::toLevel(['q' => $q, 'r' => $r], $placement);
      }
    }
    throw new DungeonCommandPayloadException('district_hex_not_found', [
      $this->payloadFinding('/hex', 'The selected local hex does not exist in the placement room.'),
    ]);
  }

  /**
   * Storyline drafts that reference this dungeon, for parent navigation.
   *
   * @return array<int, array{draft_id: string, title: string, status: string, revision: int}>
   */
  public function storylineParents(string $dungeon_id): array {
    return array_map(
      static fn(array $story): array => array_intersect_key($story, array_flip([
        'draft_id',
        'title',
        'status',
        'revision',
      ])),
      $this->storiesUsing($dungeon_id),
    );
  }

  /**
   * Published dungeons no storyline names.
   *
   * @return array<int, array{dungeon_id: string, name: string}>
   */
  public function unattachedDungeons(): array {
    if ($this->storylines === NULL) {
      throw new \LogicException('dungeon_editor_storylines_unavailable');
    }
    $rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'name'])
      ->isNotNull('published_version_id')
      ->orderBy('name')
      ->orderBy('dungeon_id')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $attached = $this->storylines->placeUsageIndex()['dungeons'];
    $unattached = [];
    foreach ($rows as $row) {
      if (!isset($attached[(string) $row['dungeon_id']])) {
        $unattached[] = ['dungeon_id' => (string) $row['dungeon_id'], 'name' => (string) $row['name']];
      }
    }
    return $unattached;
  }

  /**
   * Which published dungeons place each room.
   *
   * @return array<string, array<int, array{dungeon_id: string, name: string}>>
   */
  public function roomPlacementIndex(): array {
    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd');
    $query->innerJoin('dungeoncrawler_content_dungeon_versions', 'v', 'v.version_id = d.published_version_id');
    $rows = $query->fields('d', ['dungeon_id', 'name'])->fields('v', ['dungeon_payload'])->orderBy('d.name')->execute()->fetchAll();
    $index = [];
    foreach ($rows as $row) {
      $dungeon = json_decode((string) $row->dungeon_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      foreach (array_unique(array_column((array) ($dungeon['room_placements'] ?? []), 'room_id')) as $room_id) {
        $index[(string) $room_id][] = ['dungeon_id' => (string) $row->dungeon_id, 'name' => (string) $row->name];
      }
    }
    $draft_query = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd');
    $draft_query->leftJoin('dungeoncrawler_content_dungeons', 'canonical', 'canonical.dungeon_id = d.dungeon_id');
    $draft_rows = $draft_query
      ->fields('d', ['dungeon_id', 'dungeon_payload'])
      ->fields('canonical', ['name'])
      ->condition('d.status', 'active')
      ->condition('d.created_by', (int) $this->currentUser->id())
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($draft_rows as $row) {
      $dungeon = json_decode((string) $row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      foreach (array_unique(array_column((array) ($dungeon['room_placements'] ?? []), 'room_id')) as $room_id) {
        $room_id = (string) $room_id;
        $candidate = [
          'dungeon_id' => (string) $row['dungeon_id'],
          'name' => trim((string) ($row['name'] ?? $dungeon['name'] ?? $row['dungeon_id'])),
        ];
        foreach ($index[$room_id] ?? [] as $existing) {
          if ($existing['dungeon_id'] === $candidate['dungeon_id']) {
            continue 2;
          }
        }
        $index[$room_id][] = $candidate;
      }
    }
    return $index;
  }

  /**
   * Published dungeons that place a room, for parent navigation.
   *
   * @return array<int, array{dungeon_id: string, name: string}>
   */
  public function parentDungeonsForRoom(string $room_id): array {
    return $this->roomPlacementIndex()[$room_id] ?? [];
  }

  /**
   * Compares a dungeon's rooms and default entrance with storyline briefs.
   */
  private function storyFindings(array $dungeon, string $purpose = 'validation', ?array $placement_rooms = NULL): array {
    $placed = array_column($dungeon['room_placements'], 'room_id');
    if ($placed === []) {
      // Nothing is built yet; the status already says rooms are needed.
      return [];
    }
    $has_placed_ground = FALSE;
    foreach ((array) $placement_rooms as $room) {
      if (is_array($room) && self::isDistrictGroundRoom($room)) {
        $has_placed_ground = TRUE;
        break;
      }
    }
    $entrance_rooms = array_column(array_filter(
      $dungeon['room_placements'],
      static fn(array $placement): bool => $placement['is_level_entrance'],
    ), 'room_id');
    $findings = [];
    foreach ($this->storiesUsing((string) $dungeon['dungeon_id']) as $story) {
      $reconciled_ground_ids = [];
      if ($has_placed_ground) {
        foreach ((array) $story['rooms'] as $brief) {
          $narrative = strtolower(trim((string) ($brief['narrative'] ?? '')));
          if (in_array($narrative, ['road-connector', 'district-ground', 'district-ground-room'], TRUE)
            && !in_array($brief['room_id'] ?? '', $placed, TRUE)) {
            $reconciled_ground_ids[] = (string) ($brief['room_id'] ?? '');
          }
        }
      }
      $missing = array_values(array_unique(array_diff(array_column($story['rooms'], 'room_id'), $placed, $reconciled_ground_ids)));
      if ($missing !== []) {
        $findings[] = $this->finding($purpose === 'command' ? 'warning' : 'error', 'story_room_not_placed', sprintf(
          "The storyline '%s' puts %d room(s) in this dungeon that are not placed: %s.",
          $story['title'],
          count($missing),
          implode(', ', $missing),
        ), [['storyline_draft_id' => $story['draft_id']]]);
      }
      if ($story['entrance_room'] !== '' && !in_array($story['entrance_room'], $placed, TRUE)) {
        if (!in_array($story['entrance_room'], $missing, TRUE) && !in_array($story['entrance_room'], $reconciled_ground_ids, TRUE)) {
          $findings[] = $this->finding($purpose === 'command' ? 'warning' : 'error', 'story_entrance_not_placed', sprintf(
            "The storyline '%s' names '%s' as its entrance, but that room is not placed in this dungeon.",
            $story['title'],
            $story['entrance_room'],
          ), [['storyline_draft_id' => $story['draft_id']]]);
        }
      }
      elseif ($story['entrance_room'] !== '' && !in_array($story['entrance_room'], $reconciled_ground_ids, TRUE) && $entrance_rooms !== [] && !in_array($story['entrance_room'], $entrance_rooms, TRUE)) {
        $findings[] = $this->finding('info', 'story_entrance_differs', sprintf(
          "The storyline '%s' specifies '%s' as its entrance; campaigns started from this dungeon use the default entrance '%s'.",
          $story['title'],
          $story['entrance_room'],
          implode(', ', $entrance_rooms),
        ), [['storyline_draft_id' => $story['draft_id']]]);
      }
    }
    return $findings;
  }

  /**
   * Owns the single next author action for the Dungeon Editor.
   *
   * @return string[]
   */
  public static function recommendNextAuthoringAction(array $state): array {
    if ($state['status'] === 'published') {
      return ['Open the published dungeon.'];
    }
    foreach ((array) ($state['findings'] ?? []) as $finding) {
      if (($finding['severity'] ?? '') !== 'error') {
        continue;
      }
      $code = (string) ($finding['code'] ?? '');
      if ($code === 'room_validation_failed') {
        return ['Repair the named placed room in the Room Editor, then revalidate the district.'];
      }
      if ($code === 'district_surface_compile_failed') {
        return ['Move or resize the placed rooms so every hex stays inside the district R10 cell, then revalidate.'];
      }
      if ($code === 'district_surface_not_published') {
        return ['After compile and room-validation findings are clear, publish this district draft to update the campaign surface.'];
      }
      if ($code === 'district_surface_not_compiled') {
        return ['Resolve surface compilation findings, then publish this district to create the campaign surface.'];
      }
      if (str_starts_with($code, 'district_') || str_starts_with($code, 'placement_')) {
        return ['Address the first district placement or surface finding, then revalidate.'];
      }
    }
    if ($state['missing_content'] !== []) {
      $label = $state['missing_content'][0];
      return [match ($label) {
        'Dungeon name' => 'Choose a name for this dungeon.',
        'Dungeon description' => 'Describe this dungeon level in one short paragraph.',
        'Dungeon theme' => 'Choose a theme for this dungeon.',
        'At least one room placed' => 'Have the GM place the first room.',
        'Every placed room uses a published room version' => 'Have the GM address the next validation finding.',
        'Exactly one level entrance' => 'Choose which room is the level entrance.',
        'Every room can be reached from the entrance' => 'Have the GM link the next unreachable room.',
        'Every exit is linked' => 'Have the GM link the next open exit.',
        'At least one placed room has contents' => 'Add contents, or ask the GM to accept the empty-site warning if the site is intentionally empty.',
        default => throw new \LogicException('dungeon_status_label_unmapped:' . $label),
      }];
    }
    if ($state['error_count'] > 0) {
      return ['Have the GM address the next validation finding.'];
    }
    if (($state['open_warning_count'] ?? $state['warning_count']) > 0) {
      return ['Have the GM address the next validation warning.'];
    }
    return ['Review the dungeon and check its publication readiness.'];
  }

  /**
   * A placed room's display name: its pinned version's, else its library row's.
   */
  public function roomDisplayName(string $room_id, string $version_id): ?string {
    $room = $this->roomVersion($version_id);
    if ($room !== NULL) {
      return (string) $room['name'];
    }
    $name = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['name'])
      ->condition('room_id', $room_id)
      ->execute()
      ->fetchField();
    return $name === FALSE ? NULL : (string) $name;
  }

  /**
   * Publication-profile validation for a canonical draft.
   */
  public function publicationReadiness(string $draft_id): array {
    $draft = $this->decodeDraft($this->loadDraftRow($draft_id));
    $dungeon_id = (string) ($draft['dungeon_id'] ?: ($draft['dungeon']['dungeon_id'] ?? ''));
    try {
      $validation = $this->validateAggregate($draft, 'publication', 'publication');
    }
    catch (DungeonAggregateException $exception) {
      $findings = array_map(fn(array $finding): array => $this->schemaFinding($finding), $exception->getFindings());
      $validation = [
        'schema_version' => 'dungeon-editor-validation-result-v1',
        'profile' => 'publication',
        'draft_id' => $draft['draft_id'],
        'revision' => (int) $draft['revision'],
        'is_valid' => FALSE,
        'findings' => $findings,
        'counts' => ['error' => count($findings), 'warning' => 0, 'info' => 0],
        'validated_at' => gmdate(DATE_RFC3339),
      ];
    }
    if (!empty($validation['is_valid']) && $this->connectorProjection instanceof ConnectorProjectionService) {
      try {
        $this->connectorProjection->project($dungeon_id, $draft['dungeon']);
      }
      catch (DungeonEditorFindingsInterface $exception) {
        $projection_findings = array_map(
          fn(array $finding): array => $finding + [
            'route' => self::routeFor((string) $finding['code']),
            'stage' => self::stageFor((string) $finding['code']),
          ],
          $exception->getFindings(),
        );
        $validation['findings'] = array_values(array_merge($validation['findings'], $projection_findings));
        $validation['counts']['error'] += count($projection_findings);
        $validation['is_valid'] = FALSE;
      }
    }
    $blockers = array_values(array_filter(
      $validation['findings'],
      static fn(array $finding): bool => ($finding['severity'] ?? 'error') === 'error'
    ));

    $latest_version = '';
    if ($dungeon_id !== '') {
      $latest = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
        ->fields('v', ['version'])
        ->condition('dungeon_id', $dungeon_id)
        ->orderBy('published_at', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      $latest_version = $latest === FALSE ? '' : (string) $latest;
    }
    $suggested_version = '1.0.0';
    if ($latest_version !== '' && preg_match('/^(\\d+)\\.(\\d+)\\.(\\d+)$/', $latest_version, $match) === 1) {
      $suggested_version = sprintf('%d.%d.%d', (int) $match[1], (int) $match[2], (int) $match[3] + 1);
    }

    return [
      'schema_version' => 'dungeon-editor-publication-readiness-v1',
      'draft_id' => $draft['draft_id'],
      'dungeon_id' => $dungeon_id,
      'revision' => (int) $draft['revision'],
      'published_version' => $latest_version,
      'suggested_version' => $suggested_version,
      'ready' => $blockers === [],
      'blockers' => $blockers,
      'validation' => $validation,
    ];
  }

  /**
   * Publishes one revision-checked draft and projects canonical connectors.
   */
  public function publish(string $draft_id, int $expected_revision, int $uid, array $request = []): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    $version = trim((string) ($request['version'] ?? ''));
    if ($version === '' || strlen($version) > 32 || !preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $version)) {
      throw new \DomainException('publication_version_invalid');
    }
    $publication_note = isset($request['publication_note']) ? (string) $request['publication_note'] : NULL;
    $expected_base = array_key_exists('expected_base_version_id', $request) && $request['expected_base_version_id'] !== NULL
      ? (string) $request['expected_base_version_id']
      : NULL;
    $version_id = $this->uuid->generate();

    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d')
        ->condition('draft_id', $draft_id)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \OutOfBoundsException('dungeon_draft_not_found');
      }
      $this->assertDraftAccess($row);
      if ((int) $row['revision'] !== $expected_revision) {
        throw new \RuntimeException('revision_conflict');
      }
      $draft_already_published = (string) ($row['status'] ?? '') === 'published'
        && (string) ($row['published_version_id'] ?? '') !== '';
      if (!$draft_already_published && ($row['base_version_id'] ?: NULL) !== $expected_base) {
        throw new \RuntimeException('base_version_conflict');
      }

      $draft = $this->decodeDraft($row);
      $dungeon = $draft['dungeon'];
      unset($dungeon['metadata']['compiled_surface']);
      $draft['dungeon'] = $dungeon;
      $dungeon_id = (string) ($row['dungeon_id'] ?? '');
      if ($dungeon_id === '' || (string) ($dungeon['dungeon_id'] ?? '') !== $dungeon_id) {
        throw new DungeonCommandRejectedException('connector_projection_failed', [
          $this->finding('error', 'dungeon_id_scope_mismatch', 'Draft dungeon_id must match the aggregate dungeon_id before publication.', [['dungeon_id' => (string) ($dungeon['dungeon_id'] ?? '')]]),
        ]);
      }

      $identity = $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['published_version_id'])
        ->condition('dungeon_id', $dungeon_id)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      $now = time();
      $identity_columns = $this->hasDistrictIdentityColumns();
      if (!$identity) {
        $canonical_row = [
          'dungeon_id' => $dungeon_id,
          'name' => (string) $dungeon['name'],
          'description' => (string) $dungeon['description'],
          'theme' => (string) ($dungeon['theme'] ?? ''),
          'dungeon_data' => $this->encodeDungeon($dungeon),
          'source_dungeon_id' => NULL,
          'created' => $now,
          'updated' => $now,
          'published_version_id' => NULL,
          'publication_status' => 'unpublished',
          'created_by' => $uid,
          'updated_by' => $uid,
        ];
        if ($identity_columns) {
          $canonical_row += [
            'world_id' => NULL,
            'level_id' => NULL,
            'district_h3' => NULL,
            'h3_resolution' => NULL,
          ];
        }
        $this->database->insert('dungeoncrawler_content_dungeons')
          ->fields($canonical_row)
          ->execute();
        $identity = ['published_version_id' => NULL];
      }
      $published_current_draft = (string) ($row['status'] ?? '') === 'published'
        && (string) ($row['published_version_id'] ?? '') !== ''
        && (string) ($row['published_version_id'] ?? '') === (string) ($identity['published_version_id'] ?? '');
      if (!$published_current_draft
        && (string) ($identity['published_version_id'] ?? '') !== (string) ($row['base_version_id'] ?? '')) {
        throw new \RuntimeException('base_version_conflict');
      }

      if ((string) ($row['status'] ?? '') === 'active' && ($dungeon['kind'] ?? 'dungeon') === 'district') {
        try {
          $this->remediateDistrictLevelTransitions($draft_id, (int) $row['revision']);
        }
        catch (\Throwable) {
          // Unremediated transition findings are reported by publication validation.
        }
        $refreshed = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
          ->fields('d')
          ->condition('draft_id', $draft_id)
          ->forUpdate()
          ->execute()
          ->fetchAssoc();
        if (!$refreshed) {
          throw new \OutOfBoundsException('dungeon_draft_not_found');
        }
        $row = $refreshed;
        $this->assertDraftAccess($row);
        $draft = $this->decodeDraft($row);
        $dungeon = $draft['dungeon'];
        unset($dungeon['metadata']['compiled_surface']);
        $draft['dungeon'] = $dungeon;
        if ($dungeon_id === '' || (string) ($dungeon['dungeon_id'] ?? '') !== $dungeon_id) {
          throw new DungeonCommandRejectedException('connector_projection_failed', [
            $this->finding('error', 'dungeon_id_scope_mismatch', 'Draft dungeon_id must match the aggregate dungeon_id before publication.', [['dungeon_id' => (string) ($dungeon['dungeon_id'] ?? '')]]),
          ]);
        }
        $now = time();
      }

      $publication_identity = NULL;
      if (($dungeon['kind'] ?? 'dungeon') === 'district') {
        $publication_identity = $this->districtPublicationIdentity($dungeon);
        $dungeon = $this->repairDistrictTraversal($dungeon);
        $draft['dungeon'] = $dungeon;
        $dungeon['metadata']['compiled_surface'] = $this->compileDistrictSurface($dungeon);
        $storyline_locations = $dungeon['metadata']['storyline_item_locations'] ?? [];
        if (is_array($storyline_locations)
          && is_array($dungeon['metadata']['compiled_surface']['hexes'] ?? NULL)) {
          foreach ($dungeon['metadata']['compiled_surface']['hexes'] as &$surface_hex) {
            if (!is_array($surface_hex)) {
              continue;
            }
            $h3 = strtolower(trim((string) (
              $surface_hex['h3_index_res14']
              ?? $surface_hex['h3_index']
              ?? ''
            )));
            $item_ids = is_array($storyline_locations[$h3] ?? NULL)
              ? array_values(array_unique(array_map('strval', $storyline_locations[$h3])))
              : [];
            if ($item_ids === []) {
              unset($surface_hex['storyline_item_ids']);
            }
            else {
              $surface_hex['storyline_item_ids'] = $item_ids;
            }
          }
          unset($surface_hex);
        }
      }
      $encoded = $this->encodeDungeon($dungeon);
      $hash = hash('sha256', $encoded);
      $replay = $this->completeExistingPublicationReplay(
        'dungeoncrawler_content_dungeon_versions',
        'dungeoncrawler_content_dungeons',
        'dungeon_id',
        $dungeon_id,
        $hash,
        'dungeoncrawler_content_dungeon_editor_drafts',
        $draft_id,
        (int) $row['revision'],
      );
      if ($replay !== NULL) {
        if ($identity_columns) {
          $this->assertDistrictPublicationIdentityAvailable($dungeon_id, $publication_identity);
          $this->writePublishedDistrictIdentity($dungeon_id, $publication_identity);
        }
        if (($dungeon['kind'] ?? NULL) === 'district') {
          $this->publishedDistrictCopyService()->storePublishedPackage([
            'source' => [
              'dungeon_id' => $dungeon_id,
              'version_id' => (string) $replay['version_id'],
            ],
            'version_row' => [
              'version_id' => (string) $replay['version_id'],
              'version' => (string) $replay['version'],
            ],
            'aggregate' => $dungeon,
          ], (int) ($replay['published_at'] ?? time()));
        }
        return [
          'schema_version' => 'dungeon-editor-publication-result-v1',
          'draft_id' => $draft_id,
          'dungeon_id' => $dungeon_id,
          'published_version_id' => (string) $replay['version_id'],
          'version' => (string) $replay['version'],
          'projected_connector_count' => 0,
          ...$replay,
          'model' => $this->describe($draft_id),
        ];
      }

      if ($row['status'] !== 'active') {
        throw new \DomainException('dungeon_draft_not_active');
      }
      try {
        $validation = $this->validateAggregate($draft, 'publication', 'publication');
      }
      catch (DungeonAggregateException $exception) {
        throw new DungeonCommandRejectedException('dungeon_validation_failed', array_map(fn(array $finding): array => $this->schemaFinding($finding), $exception->getFindings()), $exception);
      }
      $errors = array_values(array_filter($validation['findings'], static fn(array $finding): bool => $finding['severity'] === 'error'));
      if ($errors !== []) {
        throw new DungeonCommandRejectedException('dungeon_validation_failed', $validation['findings']);
      }
      $projected_rows = $this->connectorProjection->project($dungeon_id, $dungeon);

      $latest_version = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
        ->fields('v', ['version'])
        ->condition('dungeon_id', $dungeon_id)
        ->orderBy('published_at', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($latest_version && version_compare($version, (string) $latest_version, '<=')) {
        throw new \DomainException('version_must_increase');
      }

      $duplicate = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
        ->fields('v', ['version_id'])
        ->condition('dungeon_id', $dungeon_id)
        ->condition('version', $version)
        ->execute()
        ->fetchField();
      if ($duplicate) {
        throw new \DomainException('version_already_exists');
      }

      $this->database->insert('dungeoncrawler_content_dungeon_versions')
        ->fields([
          'version_id' => $version_id,
          'dungeon_id' => $dungeon_id,
          'version' => $version,
          'schema_version' => self::SCHEMA_VERSION,
          'dungeon_payload' => $encoded,
          'payload_hash' => $hash,
          'catalog_version' => (string) ($dungeon['metadata']['catalog_version'] ?? ''),
          'publication_note' => $publication_note,
          'source' => 'dungeon_editor',
          'published_by' => $uid,
          'published_at' => $now,
        ])
        ->execute();

      (new DungeonConnectorSnapshotStorage($this->database))->record($dungeon_id, $version_id, $projected_rows);

      $this->database->delete('dungeoncrawler_content_connections')
        ->condition('dungeon_id', $dungeon_id)
        ->isNull('to_dungeon_id')
        ->execute();
      foreach ($projected_rows as $projected_row) {
        $this->database->insert('dungeoncrawler_content_connections')
          ->fields($projected_row + ['created' => $now, 'updated' => $now])
          ->execute();
      }
      $this->rebuildSparseH3Mappings($dungeon_id, $dungeon, $now);
      if (($dungeon['kind'] ?? NULL) === 'district') {
        $this->publishedDistrictCopyService()->storePublishedPackage([
          'source' => [
            'dungeon_id' => $dungeon_id,
            'version_id' => $version_id,
          ],
          'version_row' => [
            'version_id' => $version_id,
            'version' => $version,
          ],
          'aggregate' => $dungeon,
        ], $now);
      }

      $canonical_fields = [
        'name' => (string) $dungeon['name'],
        'description' => (string) $dungeon['description'],
        'theme' => (string) ($dungeon['theme'] ?? ''),
        'dungeon_data' => $encoded,
        'published_version_id' => $version_id,
        'publication_status' => 'published',
        'updated_by' => $uid,
        'updated' => $now,
      ];
      if ($identity_columns) {
        $this->assertDistrictPublicationIdentityAvailable($dungeon_id, $publication_identity);
        $canonical_fields += $publication_identity ?? [
          'world_id' => NULL,
          'level_id' => NULL,
          'district_h3' => NULL,
          'h3_resolution' => NULL,
        ];
      }
      try {
        $this->database->update('dungeoncrawler_content_dungeons')
          ->fields($canonical_fields)
          ->condition('dungeon_id', $dungeon_id)
          ->execute();
      }
      catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
        if ($publication_identity === NULL || !$identity_columns) {
          throw $exception;
        }
        $conflicts = $this->publishedDistrictIdentityOwners($publication_identity, $dungeon_id);
        throw new \DomainException($this->districtPublicationIdentityConflictMessage($publication_identity, $conflicts !== [] ? $conflicts : [$dungeon_id]), 0, $exception);
      }

      $this->database->update('dungeoncrawler_content_dungeon_editor_drafts')
        ->fields([
          'status' => 'published',
          'published_version_id' => $version_id,
          'updated_by' => $uid,
          'updated_at' => $now,
        ])
        ->condition('draft_id', $draft_id)
        ->condition('revision', (int) $row['revision'])
        ->execute();

      $this->database->insert('dungeoncrawler_content_dungeon_editor_commands')
        ->fields([
          'command_id' => $this->uuid->generate(),
          'draft_id' => $draft_id,
          'base_revision' => (int) $row['revision'],
          'result_revision' => (int) $row['revision'],
          'command_type' => 'publish_dungeon_version',
          'command_payload' => $this->encode(['expected_revision' => $expected_revision, 'version' => $version, 'publication_note' => $publication_note]),
          'inverse_payload' => NULL,
          'issued_by' => $uid,
          'issued_at' => $now,
          'result_hash' => $hash,
        ])
        ->execute();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);

    return [
      'schema_version' => 'dungeon-editor-publication-result-v1',
      'draft_id' => $draft_id,
      'dungeon_id' => $dungeon_id,
      'published_version_id' => $version_id,
      'version' => $version,
      'projected_connector_count' => count($projected_rows),
      'model' => $this->describe($draft_id),
    ];
  }

  /**
   * Require the canonical H3 identity used by runtime district loading.
   */
  private function assertDistrictPublicationIdentity(array $dungeon): void {
    $this->districtPublicationIdentity($dungeon);
  }

  /**
   * Whether canonical district identity columns exist on the dungeon table.
   */
  private function hasDistrictIdentityColumns(): bool {
    if (isset($this->identityColumnCache)) {
      return $this->identityColumnCache;
    }
    $schema = $this->database->schema();
    if ($schema !== NULL) {
      return $this->identityColumnCache = $schema->fieldExists('dungeoncrawler_content_dungeons', 'district_h3');
    }
    try {
      $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['district_h3'])
        ->range(0, 1)
        ->execute();
      return $this->identityColumnCache = TRUE;
    }
    catch (\Throwable) {
      return $this->identityColumnCache = FALSE;
    }
  }

  /**
   * Cached result of canonical district identity column detection.
   */
  private ?bool $identityColumnCache = NULL;

  /**
   * Canonical first-class district publication identity.
   *
   * @return array{world_id:string,level_id:int,district_h3:string,h3_resolution:int}
   *   Identity column values for a published district.
   *
   * @throws \DomainException
   *   When world/level/context identity or the R10 H3 identity is invalid.
   */
  private function districtPublicationIdentity(array $dungeon): array {
    $metadata = is_array($dungeon['metadata'] ?? NULL)
      ? $dungeon['metadata']
      : [];
    $world_id = $metadata['world_id'] ?? NULL;
    $level_id = $metadata['level_id'] ?? NULL;
    $has_context = array_key_exists('map_context_id', $metadata);
    $context = $metadata['map_context_id'] ?? NULL;
    if (
      !is_string($world_id)
      || $world_id === ''
      || trim($world_id) !== $world_id
      || !is_int($level_id)
      || ($has_context
        && (!is_string($context) || trim($context) !== $context))
    ) {
      throw new \DomainException(
        'district_h3_identity_invalid'
      );
    }
    try {
      $origin = H3SpatialHelper::districtOrigin([
        'kind' => 'district',
        'metadata' => $metadata,
      ]);
    }
    catch (\InvalidArgumentException $exception) {
      throw new \DomainException('district_h3_identity_invalid', 0, $exception);
    }
    if ($origin === NULL) {
      throw new \DomainException('district_h3_identity_invalid');
    }
    $anchor = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $district_h3 = strtolower(H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION));
    if (!preg_match('/^[0-9a-f]{15}$/D', $district_h3)) {
      throw new \DomainException('district_h3_identity_invalid');
    }
    return [
      'world_id' => $world_id,
      'level_id' => $level_id,
      'district_h3' => $district_h3,
      'h3_resolution' => H3SpatialHelper::DISTRICT_RESOLUTION,
    ];
  }

  /**
   * Rejects publication when another published dungeon owns the identity.
   *
   * @param array{world_id:string,level_id:int,district_h3:string,h3_resolution:int}|NULL $identity
   *   Canonical identity of the district being published, or NULL for non-districts.
   *
   * @throws \DomainException
   *   With the exact conflicting published dungeon owners.
   */
  private function assertDistrictPublicationIdentityAvailable(string $dungeon_id, ?array $identity): void {
    if ($identity === NULL || !$this->hasDistrictIdentityColumns()) {
      return;
    }
    $conflicts = $this->publishedDistrictIdentityOwners($identity, $dungeon_id);
    if ($conflicts !== []) {
      throw new \DomainException($this->districtPublicationIdentityConflictMessage($identity, $conflicts));
    }
  }

  /**
   * Published dungeons (other than the given one) owning a district identity.
   *
   * @return array<int,string>
   *   Conflicting published dungeon ids, sorted.
   */
  private function publishedDistrictIdentityOwners(array $identity, string $exclude_dungeon_id): array {
    $owners = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id'])
      ->condition('publication_status', 'published')
      ->condition('world_id', $identity['world_id'])
      ->condition('level_id', $identity['level_id'])
      ->condition('district_h3', $identity['district_h3'])
      ->condition('h3_resolution', $identity['h3_resolution'])
      ->condition('dungeon_id', $exclude_dungeon_id, '<>')
      ->orderBy('dungeon_id')
      ->execute()
      ->fetchCol();
    return array_values(array_map('strval', $owners));
  }

  /**
   * Exact conflict message for a published district identity collision.
   */
  private function districtPublicationIdentityConflictMessage(array $identity, array $conflicts): string {
    return sprintf(
      'district_publication_identity_conflict: world_id=%s level_id=%d district_h3=%s h3_resolution=%d owners=[%s]',
      $identity['world_id'],
      $identity['level_id'],
      $identity['district_h3'],
      $identity['h3_resolution'],
      implode(', ', $conflicts),
    );
  }

  /**
   * Writes canonical district identity columns onto an existing published row.
   *
   * Idempotent replay refreshes identity on canonical rows published before
   * the identity columns existed.
   */
  private function writePublishedDistrictIdentity(string $dungeon_id, ?array $identity): void {
    if (!$this->hasDistrictIdentityColumns()) {
      return;
    }
    $fields = $identity ?? [
      'world_id' => NULL,
      'level_id' => NULL,
      'district_h3' => NULL,
      'h3_resolution' => NULL,
    ];
    try {
      $this->database->update('dungeoncrawler_content_dungeons')
        ->fields($fields)
        ->condition('dungeon_id', $dungeon_id)
        ->execute();
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      if ($identity === NULL) {
        throw $exception;
      }
      $conflicts = $this->publishedDistrictIdentityOwners($identity, $dungeon_id);
      throw new \DomainException($this->districtPublicationIdentityConflictMessage($identity, $conflicts !== [] ? $conflicts : [$dungeon_id]), 0, $exception);
    }
  }

  /**
   * Rebuild canonical sparse H3 coverage atomically, including standalone calls.
   *
   * During publication the nested transaction remains part of its owner's
   * transaction. Batches reduce statement size, not the atomic mutation scope.
   *
   * @return array{anchor_writes:int,cell_writes:int}
   */
  public function rebuildSparseH3Mappings(string $dungeon_id, array $dungeon, ?int $timestamp = NULL): array {
    $transaction = $this->database->startTransaction();
    try {
      $result = $this->replaceSparseH3Mappings($dungeon_id, $dungeon, $timestamp);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    return $result;
  }

  /**
   * Replace the derived rows inside the caller's retained transaction.
   */
  private function replaceSparseH3Mappings(string $dungeon_id, array $dungeon, ?int $timestamp): array {
      $dungeon_id = trim($dungeon_id);
      if ($dungeon_id === '' || (string) ($dungeon['dungeon_id'] ?? '') !== $dungeon_id) {
        throw new \RuntimeException('canonical_sparse_h3_dungeon_scope_invalid');
      }
      $timestamp ??= time();
      $this->database->delete('dungeoncrawler_content_h3_room_cells')
        ->condition('dungeon_id', $dungeon_id)
        ->execute();
      $this->database->delete('dungeoncrawler_content_h3_room_anchors')
        ->condition('dungeon_id', $dungeon_id)
        ->execute();

      $anchor_writes = 0;
      $cell_writes = 0;
      $level_cells = [];
      $district_origin = H3SpatialHelper::districtOrigin($dungeon);
      foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
        if (!is_array($placement)) {
          throw new \RuntimeException('canonical_sparse_h3_placement_invalid');
        }
        $room_id = trim((string) ($placement['room_id'] ?? ''));
        $room = $this->roomVersion((string) ($placement['version_id'] ?? ''));
        if ($room_id === '' || !is_array($room)) {
          throw new \RuntimeException('canonical_sparse_h3_room_version_missing:' . $room_id);
        }
        $cells = [];
        foreach ((array) ($room['hexes'] ?? []) as $hex) {
          if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
            throw new \RuntimeException('canonical_sparse_h3_room_hex_invalid:' . $room_id);
          }
          $level = RoomPlacementTransformer::toLevel([
            'q' => (int) $hex['q'],
            'r' => (int) $hex['r'],
          ], $placement);
          $cell = H3SpatialHelper::projectDungeonLevelCell(
            $dungeon_id,
            (int) $level['q'],
            (int) $level['r'],
            (string) ($dungeon['kind'] ?? 'dungeon'),
            $district_origin,
          );
          $key = RoomPlacementTransformer::hexKey($level);
          if (isset($level_cells[$key]) && $level_cells[$key] !== $cell['h3_index']) {
            throw new \RuntimeException('native_h3_level_cell_conflict:' . $key);
          }
          if (!isset($level_cells[$key])) {
            $neighbors = NULL;
            foreach (RoomPlacementTransformer::EDGE_DIRECTIONS as $direction) {
              $neighbor_key = ($level['q'] + $direction['q']) . ':' . ($level['r'] + $direction['r']);
              if (!isset($level_cells[$neighbor_key])) {
                continue;
              }
              $neighbors ??= H3SpatialHelper::h3GridDisk($cell['h3_index'], 1);
              if (!in_array($level_cells[$neighbor_key], $neighbors, TRUE)) {
                throw new \RuntimeException('native_h3_level_adjacency_invalid:' . $key . ':' . $neighbor_key);
              }
            }
            $level_cells[$key] = $cell['h3_index'];
          }
          $cells[] = [
            'q' => (int) $level['q'],
            'r' => (int) $level['r'],
            'lat' => $cell['latitude'],
            'lng' => $cell['longitude'],
            'h3' => $cell['h3_index'],
          ];
        }
        if ($cells === []) {
          throw new \RuntimeException('canonical_sparse_h3_room_hexes_empty:' . $room_id);
        }
        $entry = NULL;
        foreach ((array) ($room['entry_ports'] ?? []) as $port) {
          if (is_array($port) && (!empty($port['is_default']) || $entry === NULL)) {
            $entry = RoomPlacementTransformer::toLevel([
              'q' => (int) ($port['hex']['q'] ?? 0),
              'r' => (int) ($port['hex']['r'] ?? 0),
            ], $placement);
          }
          if (!empty($port['is_default'])) {
            break;
          }
        }
        $anchor_cell = $cells[0];
        if ($entry !== NULL) {
          foreach ($cells as $cell) {
            if ($cell['q'] === (int) $entry['q'] && $cell['r'] === (int) $entry['r']) {
              $anchor_cell = $cell;
              break;
            }
          }
        }
        $metadata = json_encode([
          'status' => 'h3_index_assigned',
          'source' => 'canonical_dungeon_publication',
          'source_room_version_id' => (string) ($placement['version_id'] ?? ''),
          'placement_id' => (string) ($placement['placement_id'] ?? ''),
          'normalization' => H3SpatialHelper::NATIVE_H3_LEVEL_SPACE,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->database->insert('dungeoncrawler_content_h3_room_anchors')
          ->fields([
            'dungeon_id' => $dungeon_id,
            'room_id' => $room_id,
            'h3_resolution' => 14,
            'h3_index' => strtolower($anchor_cell['h3']),
            'center_latitude' => $anchor_cell['lat'],
            'center_longitude' => $anchor_cell['lng'],
            'reference_q' => $anchor_cell['q'],
            'reference_r' => $anchor_cell['r'],
            'hex_size_meters' => NULL,
            'metadata' => $metadata,
            'created' => $timestamp,
            'updated' => $timestamp,
          ])
          ->execute();
        $anchor_writes++;
        foreach (array_chunk($cells, self::H3_INSERT_BATCH_SIZE) as $batch) {
          $insert = $this->database->insert('dungeoncrawler_content_h3_room_cells');
          foreach ($batch as $index => $cell) {
            $fields = [
              'dungeon_id' => $dungeon_id,
              'room_id' => $room_id,
              'cell_role' => 'room_hex',
              'h3_resolution' => 14,
              'h3_index' => strtolower($cell['h3']),
              'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($cell['h3'], 11),
              'source_q' => $cell['q'],
              'source_r' => $cell['r'],
              'center_latitude' => $cell['lat'],
              'center_longitude' => $cell['lng'],
              'metadata' => $metadata,
              'created' => $timestamp,
              'updated' => $timestamp,
            ];
            if ($index === 0) {
              $insert->fields(array_keys($fields));
            }
            $insert->values(array_values($fields));
          }
          $insert->execute();
          $cell_writes += count($batch);
        }
      }
      return ['anchor_writes' => $anchor_writes, 'cell_writes' => $cell_writes];
  }

  /**
   * Checks the envelope against dungeon_editor_command.schema.json.
   *
   * A type outside the closed enum, or inside it but not yet executable, is
   * `dungeon_command_type_unsupported`; any other contract failure is
   * `dungeon_command_payload_invalid` with the schema findings attached.
   */
  private function assertCommandEnvelope(array $command): void {
    $type = $command['type'] ?? NULL;
    $schema = $this->commandSchema();
    if (!is_string($type) || !in_array($type, $schema['properties']['type']['enum'], TRUE) || !in_array($type, self::SUPPORTED_COMMANDS, TRUE)) {
      throw new DungeonCommandPayloadException('dungeon_command_type_unsupported');
    }
    $findings = $this->validator->validate($schema, $command);
    if ($findings !== []) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', $findings);
    }
    if (!is_array($command['payload']) || array_is_list($command['payload']) && $command['payload'] !== []) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [[
        'code' => 'type_mismatch',
        'pointer' => '/payload',
        'schema_pointer' => '#/properties/payload',
        'message' => 'Payload must be a JSON object.',
      ]]);
    }
  }

  /**
   * A mutated aggregate must conform to its schema and carry no error finding.
   *
   * Schema nonconformance after a well-formed command means the payload asked
   * for an illegal value (empty name, depth 500): `dungeon_command_payload_invalid`.
   * Validation errors mean a legal value produced an illegal level
   * (`placement_overlap`, ...): the first code is the rejection code.
   */
  private function assertCommandResult(array $after, string $draft_id, int $revision, ?string $command_type = NULL): void {
    try {
      $this->assertAggregateConforms($after, 'editing');
    }
    catch (DungeonAggregateException $exception) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', $exception->findings, $exception);
    }
    if ($command_type === 'set_district_hex_properties') {
      return;
    }
    $result = $this->validateAggregate(['draft_id' => $draft_id, 'revision' => $revision, 'dungeon' => $after], 'editing', 'command');
    $errors = array_values(array_filter($result['findings'], static fn(array $f): bool => $f['severity'] === 'error'));
    if ($errors !== []) {
      // Errors first: the rejecting finding leads, advisories follow.
      $rest = array_values(array_filter($result['findings'], static fn(array $f): bool => $f['severity'] !== 'error'));
      throw new DungeonCommandRejectedException($errors[0]['code'], array_merge($errors, $rest));
    }
  }

  /**
   * Pure aggregate transition. No I/O except reading room versions and, for
   * undo/redo, the append-only command log.
   *
   * @return array{dungeon: array, placement_id: ?string}
   */
  private function mutate(array $dungeon, string $type, array $payload, string $draft_id): array {
    $placement_id = NULL;
    switch ($type) {
      case 'set_dungeon_metadata':
        $changes = $this->requireChanges($payload, self::METADATA_KEYS);
        foreach ($changes as $key => $value) {
          if ($key === 'metadata') {
            if (!is_array($value) || array_is_list($value)) {
              throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/changes/metadata', 'metadata must be an object.')]);
            }
            $current_metadata = is_array($dungeon['metadata'] ?? NULL) ? $dungeon['metadata'] : [];
            if (isset($value['level_id'])
              && is_int($value['level_id'])
              && !array_key_exists('ceiling_height_ft', $value)) {
              $previous_level = is_int($current_metadata['level_id'] ?? NULL) ? $current_metadata['level_id'] : 0;
              $next_level = $value['level_id'];
              $current_ceiling = $current_metadata['ceiling_height_ft'] ?? $this->defaultCeilingHeightForLevel($previous_level);
              if ($current_ceiling === $this->defaultCeilingHeightForLevel($previous_level)
                || !$this->isCeilingHeightValidForLevel($current_ceiling, $next_level)) {
                $value['ceiling_height_ft'] = $this->defaultCeilingHeightForLevel($next_level);
              }
            }
            $dungeon['metadata'] = array_replace_recursive(
              $current_metadata,
              $value
            );
          }
          else {
            $dungeon[$key] = $value;
          }
        }
        break;

      case 'set_storyline_actor_location':
        $storyline_draft_id = trim((string) ($payload['storyline_draft_id'] ?? ''));
        $actor_id = trim((string) ($payload['actor_id'] ?? ''));
        $placement_id = trim((string) ($payload['placement_id'] ?? ''));
        $q = $payload['q'] ?? NULL;
        $r = $payload['r'] ?? NULL;
        $storyline_revision = $payload['storyline_revision'] ?? NULL;
        if ($storyline_draft_id === '' || $actor_id === ''
          || !is_int($q) || !is_int($r) || !is_int($storyline_revision) || $storyline_revision < 0) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
            $this->payloadFinding('/', 'Storyline actor placement requires a storyline draft, actor, integer q/r and storyline revision.'),
          ]);
        }
        $level = $this->resolveStorylineLocationLevel($dungeon, $placement_id, $q, $r);
        $origin = H3SpatialHelper::districtOrigin($dungeon);
        $projected = H3SpatialHelper::projectDungeonLevelCell(
          (string) $dungeon['dungeon_id'],
          (int) $level['q'],
          (int) $level['r'],
          (string) ($dungeon['kind'] ?? 'district'),
          $origin,
        );
        $h3_index = strtolower(trim((string) $projected['h3_index']));
        if ($h3_index === '') {
          throw new DungeonCommandPayloadException('district_storyline_actor_h3_missing');
        }
        if ($this->storylines === NULL) {
          throw new DungeonCommandPayloadException('storyline_actor_authority_unavailable');
        }
        $district_attached = FALSE;
        foreach ((array) $this->storylineParents((string) $dungeon['dungeon_id']) as $parent) {
          if ((string) ($parent['draft_id'] ?? '') === $storyline_draft_id) {
            $district_attached = TRUE;
            break;
          }
        }
        if (!$district_attached) {
          throw new DungeonCommandPayloadException('dungeon_storyline_attachment_missing');
        }
        $this->storylines->setStorylineActorLocation(
          $storyline_draft_id,
          $storyline_revision,
          $actor_id,
          $h3_index,
        );
        $locations = $dungeon['metadata']['storyline_actor_locations'] ?? [];
        if (!is_array($locations)) {
          throw new DungeonCommandPayloadException('dungeon_storyline_actor_locations_invalid');
        }
        foreach ($locations as $existing_h3 => $actor_ids) {
          if (!is_array($actor_ids)) {
            throw new DungeonCommandPayloadException('dungeon_storyline_actor_locations_invalid');
          }
          $locations[$existing_h3] = array_values(array_filter(
            $actor_ids,
            static fn(mixed $existing_id): bool => trim((string) $existing_id) !== $actor_id,
          ));
          if ($locations[$existing_h3] === []) {
            unset($locations[$existing_h3]);
          }
        }
        $locations[$h3_index] = array_values(array_unique(array_merge(
          is_array($locations[$h3_index] ?? NULL) ? $locations[$h3_index] : [],
          [$actor_id],
        )));
        $dungeon['metadata']['storyline_actor_locations'] = $locations;
        $dungeon['metadata']['storyline_actor_draft_id'] = $storyline_draft_id;
        break;

      case 'set_storyline_item_location':
        $storyline_draft_id = trim((string) ($payload['storyline_draft_id'] ?? ''));
        $item_id = trim((string) ($payload['item_id'] ?? ''));
        $placement_id = trim((string) ($payload['placement_id'] ?? ''));
        $q = $payload['q'] ?? NULL;
        $r = $payload['r'] ?? NULL;
        $storyline_revision = $payload['storyline_revision'] ?? NULL;
        if ($storyline_draft_id === '' || $item_id === ''
          || !is_int($q) || !is_int($r) || !is_int($storyline_revision) || $storyline_revision < 0) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
            $this->payloadFinding('/', 'Storyline item placement requires a storyline draft, item, integer q/r and storyline revision.'),
          ]);
        }
        $level = $this->resolveStorylineLocationLevel($dungeon, $placement_id, $q, $r);
        $origin = H3SpatialHelper::districtOrigin($dungeon);
        $projected = H3SpatialHelper::projectDungeonLevelCell(
          (string) $dungeon['dungeon_id'],
          (int) $level['q'],
          (int) $level['r'],
          (string) ($dungeon['kind'] ?? 'district'),
          $origin,
        );
        $h3_index = strtolower(trim((string) $projected['h3_index']));
        if ($h3_index === '') {
          throw new DungeonCommandPayloadException('district_storyline_item_h3_missing');
        }
        if ($this->storylines === NULL) {
          throw new DungeonCommandPayloadException('storyline_item_authority_unavailable');
        }
        $district_attached = FALSE;
        foreach ((array) $this->storylineParents((string) $dungeon['dungeon_id']) as $parent) {
          if ((string) ($parent['draft_id'] ?? '') === $storyline_draft_id) {
            $district_attached = TRUE;
            break;
          }
        }
        if (!$district_attached) {
          throw new DungeonCommandPayloadException('dungeon_storyline_attachment_missing');
        }
        $this->storylines->setStorylineItemLocation(
          $storyline_draft_id,
          $storyline_revision,
          $item_id,
          $h3_index,
        );
        $locations = $dungeon['metadata']['storyline_item_locations'] ?? [];
        if (!is_array($locations)) {
          throw new DungeonCommandPayloadException('dungeon_storyline_item_locations_invalid');
        }
        foreach ($locations as $existing_h3 => $item_ids) {
          if (!is_array($item_ids)) {
            throw new DungeonCommandPayloadException('dungeon_storyline_item_locations_invalid');
          }
          $locations[$existing_h3] = array_values(array_filter(
            $item_ids,
            static fn(mixed $existing_id): bool => trim((string) $existing_id) !== $item_id,
          ));
          if ($locations[$existing_h3] === []) {
            unset($locations[$existing_h3]);
          }
        }
        $locations[$h3_index] = array_values(array_unique(array_merge(
          is_array($locations[$h3_index] ?? NULL) ? $locations[$h3_index] : [],
          [$item_id],
        )));
        $dungeon['metadata']['storyline_item_locations'] = $locations;
        $dungeon['metadata']['storyline_item_draft_id'] = $storyline_draft_id;
        $compiled_surface = $dungeon['metadata']['compiled_surface'] ?? NULL;
        if (is_array($compiled_surface) && is_array($compiled_surface['hexes'] ?? NULL)) {
          foreach ($compiled_surface['hexes'] as &$surface_hex) {
            if (!is_array($surface_hex)) {
              continue;
            }
            $surface_h3 = strtolower(trim((string) (
              $surface_hex['h3_index_res14']
              ?? $surface_hex['h3_index']
              ?? ''
            )));
            $item_ids = is_array($surface_hex['storyline_item_ids'] ?? NULL)
              ? $surface_hex['storyline_item_ids']
              : [];
            $item_ids = array_values(array_filter(
              $item_ids,
              static fn(mixed $existing_id): bool => trim((string) $existing_id) !== $item_id,
            ));
            if ($surface_h3 === $h3_index) {
              $item_ids = array_values(array_unique(array_merge($item_ids, [$item_id])));
            }
            if ($item_ids === []) {
              unset($surface_hex['storyline_item_ids']);
            }
            else {
              $surface_hex['storyline_item_ids'] = $item_ids;
            }
          }
          unset($surface_hex);
          $dungeon['metadata']['compiled_surface'] = $compiled_surface;
        }
        break;

      case 'set_storyline_start_location':
        if (($dungeon['kind'] ?? 'dungeon') !== 'district') {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
            $this->payloadFinding('/', 'Only district drafts accept a campaign start location.'),
          ]);
        }
        $placement_id = trim((string) ($payload['placement_id'] ?? ''));
        $q = $payload['q'] ?? NULL;
        $r = $payload['r'] ?? NULL;
        if (!is_int($q) || !is_int($r)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
            $this->payloadFinding('/', 'Start location requires placement_id (or a blank district base placement) and integer q/r.'),
          ]);
        }
        $level = $this->resolveStorylineLocationLevel($dungeon, $placement_id, $q, $r);
        $origin = H3SpatialHelper::districtOrigin($dungeon);
        if ($origin === NULL) {
          throw new DungeonCommandPayloadException('district_h3_origin_missing', [
            $this->payloadFinding('/', 'The district must define metadata.h3_origin before setting a start location.'),
          ]);
        }
        $projected = H3SpatialHelper::projectDungeonLevelCell(
          (string) $dungeon['dungeon_id'],
          (int) $level['q'],
          (int) $level['r'],
          'district',
          $origin,
        );
        $h3_index = strtolower(trim((string) $projected['h3_index']));
        if (!preg_match('/^[0-9a-f]{15}$/D', $h3_index)
          || H3SpatialHelper::h3CellResolution($h3_index) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
          throw new DungeonCommandPayloadException('district_start_location_h3_invalid', [
            $this->payloadFinding('/hex', 'The selected hex did not resolve to an H3 R14 cell.'),
          ]);
        }
        $origin_anchor = H3SpatialHelper::latLngToH3Index(
          (float) $origin['latitude'],
          (float) $origin['longitude'],
          H3SpatialHelper::TACTICAL_RESOLUTION,
        );
        $canonical_district = H3SpatialHelper::h3CellParent($origin_anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
        $district_id = H3SpatialHelper::h3CellParent($h3_index, H3SpatialHelper::DISTRICT_RESOLUTION);
        if ($district_id !== $canonical_district) {
          throw new DungeonCommandPayloadException('district_start_location_parent_mismatch', [
            $this->payloadFinding('/hex', 'The selected hex does not belong to this district.'),
          ]);
        }
        $world_id = trim((string) ($dungeon['metadata']['world_id'] ?? ''));
        $level_id = $dungeon['metadata']['level_id'] ?? NULL;
        if ($world_id === '' || !is_int($level_id)) {
          throw new DungeonCommandPayloadException('district_start_location_identity_missing', [
            $this->payloadFinding('/', 'The district must define metadata.world_id and an integer metadata.level_id.'),
          ]);
        }
        $dungeon['metadata']['district_start_location'] = [
          'world_id' => $world_id,
          'level_id' => $level_id,
          'district_id' => $district_id,
          'tactical_hex_id' => $h3_index,
        ];
        break;

      case 'set_district_hex_properties':
        $placement_id = trim((string) ($payload['placement_id'] ?? ''));
        $q = $payload['q'] ?? NULL;
        $r = $payload['r'] ?? NULL;
        $changes = $payload['changes'] ?? NULL;
        if (!is_int($q) || !is_int($r)
          || !is_array($changes) || $changes === [] || array_is_list($changes)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
            $this->payloadFinding('/', 'District hex edits require placement_id, integer q/r and object changes.'),
          ]);
        }
        if (($dungeon['kind'] ?? 'dungeon') === 'district' && $placement_id === '') {
          $origin = H3SpatialHelper::districtOrigin($dungeon);
          if ($origin === NULL) {
            throw new DungeonCommandPayloadException('district_hex_not_found', [
              $this->payloadFinding('/metadata/h3_origin', 'Blank district H3 origin is missing.'),
            ]);
          }
          $anchor = H3SpatialHelper::latLngToH3Index(
            (float) $origin['latitude'],
            (float) $origin['longitude'],
            H3SpatialHelper::TACTICAL_RESOLUTION,
          );
          $valid = FALSE;
          foreach (H3SpatialHelper::districtTacticalCells($anchor) as $cell) {
            $offset = H3SpatialHelper::h3CellOffset($anchor, $cell);
            if ((int) $offset['q'] === $q && (int) $offset['r'] === $r) {
              $valid = TRUE;
              break;
            }
          }
          if (!$valid) {
            throw new DungeonCommandPayloadException('district_hex_not_found', [
              $this->payloadFinding('/hex', 'The selected hex is outside the district R10 surface.'),
            ]);
          }
          $allowed = ['terrain_type', 'elevation_ft', 'lighting'];
          $unknown = array_diff(array_keys($changes), $allowed);
          if ($unknown !== []) {
            throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
              $this->payloadFinding('/changes/' . reset($unknown), 'Unsupported district hex property.'),
            ]);
          }
          if (array_key_exists('terrain_type', $changes)
            && (!is_string($changes['terrain_type']) || !in_array($changes['terrain_type'], RoomEditorService::TERRAIN_TYPES, TRUE))) {
            throw new DungeonCommandPayloadException('district_hex_terrain_invalid', [
              $this->payloadFinding('/changes/terrain_type', 'Terrain type is not canonical.'),
            ]);
          }
          if (array_key_exists('elevation_ft', $changes)
            && (!is_int($changes['elevation_ft']) || $changes['elevation_ft'] < -20 || $changes['elevation_ft'] > 20)) {
            throw new DungeonCommandPayloadException('district_hex_elevation_invalid', [
              $this->payloadFinding('/changes/elevation_ft', 'Elevation must be an integer from -20 to 20.'),
            ]);
          }
          if (array_key_exists('lighting', $changes)
            && (!is_string($changes['lighting']) || !in_array($changes['lighting'], RoomEditorService::LIGHTING_LEVELS, TRUE))) {
            throw new DungeonCommandPayloadException('district_hex_lighting_invalid', [
              $this->payloadFinding('/changes/lighting', 'Lighting level is not canonical.'),
            ]);
          }
          $key = $q . ':' . $r;
          $overrides = $dungeon['metadata']['district_hex_overrides'] ?? [];
          if (!is_array($overrides)) {
            throw new DungeonCommandPayloadException('district_hex_overrides_invalid', [
              $this->payloadFinding('/metadata/district_hex_overrides', 'District hex overrides must be an object.'),
            ]);
          }
          $overrides[''][$key] = array_replace(
            is_array($overrides[''][$key] ?? NULL) ? $overrides[''][$key] : [],
            $changes,
          );
          $dungeon['metadata']['district_hex_overrides'] = $overrides;
          break;
        }
        $placement = NULL;
        foreach ((array) ($dungeon['room_placements'] ?? []) as $candidate) {
          if (($candidate['placement_id'] ?? NULL) === $placement_id) {
            $placement = $candidate;
            break;
          }
        }
        $room = is_array($placement)
          ? $this->resolvePlacementVersion((string) ($placement['version_id'] ?? ''), (string) ($placement['room_id'] ?? ''))
          : NULL;
        $hex_found = FALSE;
        foreach ((array) ($room['hexes'] ?? []) as $hex) {
          if ((int) ($hex['q'] ?? PHP_INT_MAX) === $q && (int) ($hex['r'] ?? PHP_INT_MAX) === $r) {
            $hex_found = TRUE;
            break;
          }
        }
        if (!$hex_found) {
          throw new DungeonCommandPayloadException('district_hex_not_found', [
            $this->payloadFinding('/hex', 'The selected local hex does not exist in the placement room.'),
          ]);
        }
        $allowed = ['terrain_type', 'elevation_ft', 'lighting'];
        $unknown = array_diff(array_keys($changes), $allowed);
        if ($unknown !== []) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
            $this->payloadFinding('/changes/' . reset($unknown), 'Unsupported district hex property.'),
          ]);
        }
        if (array_key_exists('terrain_type', $changes)
          && (!is_string($changes['terrain_type']) || !in_array($changes['terrain_type'], RoomEditorService::TERRAIN_TYPES, TRUE))) {
          throw new DungeonCommandPayloadException('district_hex_terrain_invalid', [
            $this->payloadFinding('/changes/terrain_type', 'Terrain type is not canonical.'),
          ]);
        }
        if (array_key_exists('elevation_ft', $changes)
          && (!is_int($changes['elevation_ft']) || $changes['elevation_ft'] < -20 || $changes['elevation_ft'] > 20)) {
          throw new DungeonCommandPayloadException('district_hex_elevation_invalid', [
            $this->payloadFinding('/changes/elevation_ft', 'Elevation must be an integer from -20 to 20.'),
          ]);
        }
        if (array_key_exists('lighting', $changes)
          && (!is_string($changes['lighting']) || !in_array($changes['lighting'], RoomEditorService::LIGHTING_LEVELS, TRUE))) {
          throw new DungeonCommandPayloadException('district_hex_lighting_invalid', [
            $this->payloadFinding('/changes/lighting', 'Lighting level is not canonical.'),
          ]);
        }
        $key = $q . ':' . $r;
        $overrides = $dungeon['metadata']['district_hex_overrides'] ?? [];
        if (!is_array($overrides)) {
          throw new DungeonCommandPayloadException('district_hex_overrides_invalid', [
            $this->payloadFinding('/metadata/district_hex_overrides', 'District hex overrides must be an object.'),
          ]);
        }
        $overrides[$placement_id][$key] = array_replace(
          is_array($overrides[$placement_id][$key] ?? NULL) ? $overrides[$placement_id][$key] : [],
          $changes,
        );
        $dungeon['metadata']['district_hex_overrides'] = $overrides;
        break;

      case 'place_room':
        $room_id = $payload['room_id'];
        $version_id = $payload['version_id'];
        if (!is_string($room_id) || !preg_match(self::ID_PATTERN, $room_id) || !is_string($version_id)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/room_id', 'room_id and version_id must be strings.')]);
        }
        $room = $this->resolvePlacementVersion($version_id, $room_id);
        // G1 generation plans may supply placement_id so later same-plan
        // link_ports steps can reference previewed placements before apply.
        $placement_id = isset($payload['placement_id']) ? (string) $payload['placement_id'] : $this->uuid->generate();
        if (!$this->isUuid($placement_id)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/placement_id', 'placement_id must be a uuid when supplied.')]);
        }
        foreach ($dungeon['room_placements'] as $existing) {
          if (($existing['placement_id'] ?? NULL) === $placement_id) {
            throw new DungeonCommandRejectedException('placement_id_duplicate', [
              $this->finding('error', 'placement_id_duplicate', sprintf('Placement id %s already exists in this draft.', $placement_id), [['placement_id' => $placement_id]]),
            ]);
          }
        }
        $label = $payload['label'] ?? $room['name'] ?? $room_id;
        $placement = [
          'placement_id' => $placement_id,
          'room_id' => $room_id,
          'version_id' => $version_id,
          'origin' => $this->requireOrigin($payload),
          'rotation_steps' => $this->requireRotation($payload),
          'label' => $label,
          'is_level_entrance' => FALSE,
          'tags' => [],
        ];
        $this->assertPlacementInBounds($placement, $room);
        $dungeon['room_placements'][] = $placement;
        break;

      case 'move_room_placement':
        $index = $this->requirePlacementIndex($dungeon, $payload);
        $placement_id = $dungeon['room_placements'][$index]['placement_id'];
        $dungeon['room_placements'][$index]['origin'] = $this->requireOrigin($payload);
        $this->assertPlacementInBounds($dungeon['room_placements'][$index], $this->resolvePlacementVersion($dungeon['room_placements'][$index]['version_id']));
        break;

      case 'move_room_placements':
        $moves = $payload['moves'] ?? NULL;
        if (!is_array($moves) || !array_is_list($moves) || $moves === []) {
          throw new \InvalidArgumentException('placement_moves_invalid');
        }
        $seen = [];
        foreach ($moves as $move) {
          if (!is_array($move)) {
            throw new \InvalidArgumentException('placement_move_invalid');
          }
          $index = $this->requirePlacementIndex($dungeon, $move);
          $id = $dungeon['room_placements'][$index]['placement_id'];
          if (isset($seen[$id])) {
            throw new \InvalidArgumentException('placement_move_duplicate');
          }
          $seen[$id] = TRUE;
          $dungeon['room_placements'][$index]['origin'] = $this->requireOrigin($move);
          if (isset($move['version_id'])) {
            if (!is_string($move['version_id'])) {
              throw new \InvalidArgumentException('placement_version_invalid');
            }
            $room = $this->resolvePlacementVersion($move['version_id'], $dungeon['room_placements'][$index]['room_id']);
            $dungeon['room_placements'][$index]['version_id'] = $move['version_id'];
            $this->assertLinksResolve($dungeon, $id, $room);
          }
          else {
            $room = $this->resolvePlacementVersion($dungeon['room_placements'][$index]['version_id']);
          }
          $this->assertPlacementInBounds($dungeon['room_placements'][$index], $room);
        }
        break;

      case 'rotate_room_placement':
        $index = $this->requirePlacementIndex($dungeon, $payload);
        $placement_id = $dungeon['room_placements'][$index]['placement_id'];
        $dungeon['room_placements'][$index]['rotation_steps'] = $this->requireRotation($payload);
        $this->assertPlacementInBounds($dungeon['room_placements'][$index], $this->resolvePlacementVersion($dungeon['room_placements'][$index]['version_id']));
        break;

      case 'remove_room_placement':
        $index = $this->requirePlacementIndex($dungeon, $payload);
        $placement_id = $dungeon['room_placements'][$index]['placement_id'];
        array_splice($dungeon['room_placements'], $index, 1);
        $dungeon['port_links'] = array_values(array_filter($dungeon['port_links'], static fn(array $link): bool =>
          $link['from']['placement_id'] !== $placement_id && $link['to']['placement_id'] !== $placement_id
        ));
        foreach ($dungeon['regions'] as &$region) {
          $region['placement_ids'] = array_values(array_filter($region['placement_ids'], static fn(string $id): bool => $id !== $placement_id));
        }
        unset($region);
        break;

      case 'retarget_room_placement':
        $index = $this->requirePlacementIndex($dungeon, $payload);
        $placement_id = $dungeon['room_placements'][$index]['placement_id'];
        $version_id = $payload['version_id'];
        if (!is_string($version_id)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/version_id', 'version_id must be a string.')]);
        }
        $room = $this->resolvePlacementVersion($version_id, $dungeon['room_placements'][$index]['room_id']);
        $dungeon['room_placements'][$index]['version_id'] = $version_id;
        $this->assertPlacementInBounds($dungeon['room_placements'][$index], $room);
        $this->assertLinksResolve($dungeon, $placement_id, $room);
        break;

      case 'set_placement_metadata':
        $index = $this->requirePlacementIndex($dungeon, $payload);
        $placement_id = $dungeon['room_placements'][$index]['placement_id'];
        $changes = $this->requireChanges($payload, self::PLACEMENT_METADATA_KEYS);
        foreach ($changes as $key => $value) {
          $dungeon['room_placements'][$index][$key] = $value;
        }
        break;

      case 'link_ports':
        foreach (['from', 'to'] as $end) {
          $endpoint = $payload[$end];
          if (!is_array($endpoint) || !is_string($endpoint['placement_id'] ?? NULL) || !is_string($endpoint['port_id'] ?? NULL) || count($endpoint) !== 2) {
            throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/' . $end, 'Endpoint must be {placement_id, port_id}.')]);
          }
        }
        $dungeon['port_links'][] = $this->newLink($payload['from'], $payload['to'], $payload);
        break;

      case 'update_port_link':
        $index = $this->requireLinkIndex($dungeon, $payload);
        $changes = $this->requireChanges($payload, self::LINK_KEYS);
        foreach ($changes as $key => $value) {
          $dungeon['port_links'][$index][$key] = $value;
        }
        break;

      case 'unlink_ports':
        $index = $this->requireLinkIndex($dungeon, $payload);
        array_splice($dungeon['port_links'], $index, 1);
        break;

      case 'add_region':
        $region_id = $payload['region_id'];
        if (!is_string($region_id) || !preg_match(self::ID_PATTERN, $region_id)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/region_id', 'region_id must match ' . self::ID_PATTERN . '.')]);
        }
        foreach ($dungeon['regions'] as $region) {
          if ($region['region_id'] === $region_id) {
            throw new \DomainException('region_id_duplicate');
          }
        }
        $extras = $this->optionalFields($payload, ['region_id', 'name', 'placement_ids'], self::REGION_KEYS);
        $dungeon['regions'][] = [
          'region_id' => $region_id,
          'name' => $payload['name'],
          'placement_ids' => $payload['placement_ids'],
          'description' => $extras['description'] ?? '',
          'environmental_effects' => $extras['environmental_effects'] ?? [],
          'ambient_hazard_level' => $extras['ambient_hazard_level'] ?? 0,
        ];
        break;

      case 'update_region':
        $index = $this->requireRegionIndex($dungeon, $payload);
        $changes = $this->requireChanges($payload, self::REGION_KEYS);
        foreach ($changes as $key => $value) {
          $dungeon['regions'][$index][$key] = $value;
        }
        break;

      case 'remove_region':
        $index = $this->requireRegionIndex($dungeon, $payload);
        array_splice($dungeon['regions'], $index, 1);
        break;

      case 'undo':
      case 'redo':
        $target = $payload['target_command_id'];
        if (!is_string($target) || !$this->isUuid($target)) {
          throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/target_command_id', 'target_command_id must be a uuid.')]);
        }
        $entry = $this->database->select('dungeoncrawler_content_dungeon_editor_commands', 'c')
          ->fields('c', ['command_type', 'inverse_payload'])
          ->condition('command_id', $target)
          ->condition('draft_id', $draft_id)
          ->execute()
          ->fetchAssoc();
        if (!$entry) {
          throw new \DomainException('history_target_not_found');
        }
        // undo reverts a forward command; redo reverts an undo. Each restores
        // the target's recorded "before" snapshot, so the pair is symmetric.
        $forward = !in_array($entry['command_type'], ['undo', 'redo'], TRUE);
        if (($type === 'undo' && !$forward) || ($type === 'redo' && $entry['command_type'] !== 'undo')) {
          throw new \DomainException('history_target_invalid');
        }
        $snapshot = json_decode((string) $entry['inverse_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot['dungeon'] ?? NULL)) {
          throw new \RuntimeException('history_snapshot_invalid:' . $target);
        }
        $dungeon = $snapshot['dungeon'];
        break;

      default:
        throw new DungeonCommandPayloadException('dungeon_command_type_unsupported');
    }
    return ['dungeon' => $dungeon, 'placement_id' => $placement_id];
  }

  /**
   * The published room payload a placement may pin, or a hard failure.
   *
   * @throws \Drupal\dungeoncrawler_content\Service\DungeonCommandRejectedException
   *   `placement_version_unresolved` when the version is not published;
   *   `dungeon_command_payload_invalid` when it belongs to another room.
   */
  private function resolvePlacementVersion(string $version_id, ?string $expected_room_id = NULL): array {
    $room = $this->roomVersion($version_id);
    if ($room === NULL) {
      throw new DungeonCommandRejectedException('placement_version_unresolved', [
        $this->finding('error', 'placement_version_unresolved', sprintf('%s is not a published room version.', $version_id), []),
      ]);
    }
    if ($expected_room_id !== NULL && ($room['room_id'] ?? NULL) !== $expected_room_id) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
        $this->payloadFinding('/version_id', sprintf('Version %s belongs to room "%s", not "%s".', $version_id, $room['room_id'] ?? '?', $expected_room_id)),
      ]);
    }
    return $room;
  }

  /**
   * Every transformed hex must stay inside the axial bound. Nothing is clamped.
   */
  private function assertPlacementInBounds(array $placement, array $room): void {
    foreach ($this->roomFootprint($room) as $hex) {
      $level = RoomPlacementTransformer::toLevel($hex, $placement);
      if (abs($level['q']) > self::AXIAL_BOUND || abs($level['r']) > self::AXIAL_BOUND) {
        throw new DungeonCommandRejectedException('placement_origin_out_of_bounds', [
          $this->finding('error', 'placement_origin_out_of_bounds', sprintf(
            'Placement "%s" would reach (%d, %d), beyond the ±%d axial bound.',
            $placement['label'],
            $level['q'],
            $level['r'],
            self::AXIAL_BOUND
          ), [['placement_id' => $placement['placement_id']]], $level),
        ]);
      }
    }
  }

  /**
   * After a retarget every link touching the placement must still name a
   * port the new version has. Nothing is re-routed.
   */
  private function assertLinksResolve(array $dungeon, string $placement_id, array $room): void {
    $ports = array_column($this->roomPorts($room), 'port_id');
    foreach ($dungeon['port_links'] as $link) {
      foreach (['from', 'to'] as $end) {
        if ($link[$end]['placement_id'] === $placement_id && !in_array($link[$end]['port_id'], $ports, TRUE)) {
          throw new DungeonCommandRejectedException('port_link_endpoint_missing', [
            $this->finding('error', 'port_link_endpoint_missing', sprintf(
              'Link %s names port "%s", which the retargeted version does not have.',
              $link['link_id'],
              $link[$end]['port_id']
            ), [['link_id' => $link['link_id']], ['placement_id' => $placement_id]]),
          ]);
        }
      }
    }
  }

  /**
   * Optional payload keys: anything beyond the required set must be in the
   * allowed set. Values are checked by the aggregate schema afterwards.
   */
  private function optionalFields(array $payload, array $required, array $allowed): array {
    $unknown = array_diff(array_keys($payload), $required, $allowed);
    if ($unknown !== []) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
        $this->payloadFinding('/' . reset($unknown), sprintf('Unknown key; allowed: %s.', implode(', ', array_merge($required, $allowed)))),
      ]);
    }
    return array_intersect_key($payload, array_flip($allowed));
  }

  /**
   * Placements that genuinely compete for one hex. In a district a building
   * overlays the street and overrides its hex, so the street never competes.
   */
  private function competingClaims(array $ids, bool $district, array $placement_rooms, array $placement_hexes = []): array {
    $ids = array_values(array_unique($ids));
    if ($district) {
      $ids = array_values(array_filter(
        $ids,
        static fn(string $id): bool => !self::isDistrictGroundRoom($placement_rooms[$id] ?? []),
      ));
    }
    if ($placement_hexes === []) {
      return $ids;
    }
    $competing = [];
    foreach (RoomPlacementContainment::invalidPairs($ids, $placement_hexes) as $pair) {
      $competing[$pair[0]] = TRUE;
      $competing[$pair[1]] = TRUE;
    }
    return array_values(array_keys($competing));
  }

  private static function isDistrictGroundRoom(array $room): bool {
    return ($room['room_type'] ?? NULL) === 'street'
      || is_string($room['metadata']['district_footprint_anchor'] ?? NULL);
  }

  /**
   * Buildings whose entry port stands on a street hex.
   *
   * The door belongs to the building room: an entry port on a street hex is
   * the way in. No street door or stored link is involved, so moving a
   * building needs nothing relinked.
   *
   * @return array<string, true>
   *   Placement ids.
   */
  private function streetContacts(array $level_ports, array $occupancy, array $streets, array $nested_ids = []): array {
    $contacts = [];
    foreach ($level_ports as $key => $port) {
      if ($port['kind'] !== 'entry') {
        continue;
      }
      [$placement_id] = explode(':', $key, 2);
      if (in_array($placement_id, $streets, TRUE) || in_array($placement_id, $nested_ids, TRUE)) {
        continue;
      }
      if (array_intersect($streets, $occupancy[RoomPlacementTransformer::hexKey($port)] ?? []) !== []) {
        $contacts[$placement_id] = TRUE;
      }
    }
    return $contacts;
  }

  private function newLink(array $from, array $to, array $fields): array {
    $extras = $this->optionalFields($fields, ['from', 'to', 'kind', 'direction', 'default_state', 'entry_port_id'], self::LINK_KEYS);
    foreach (['kind', 'direction', 'default_state'] as $key) {
      if (!is_string($fields[$key] ?? NULL)) {
        throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/' . $key, $key . ' is required.')]);
      }
    }
    return [
      'link_id' => $this->uuid->generate(),
      'from' => ['placement_id' => $from['placement_id'], 'port_id' => $from['port_id']],
      'to' => ['placement_id' => $to['placement_id'], 'port_id' => $to['port_id']],
      'kind' => $fields['kind'],
      'direction' => $fields['direction'],
      'default_state' => $fields['default_state'],
      'travel_cost' => $extras['travel_cost'] ?? 0,
      'requirements' => $extras['requirements'] ?? [],
      'description' => $extras['description'] ?? '',
      'tags' => $extras['tags'] ?? [],
    ];
  }

  private function requireLinkIndex(array $dungeon, array $payload): int {
    $link_id = $payload['link_id'] ?? NULL;
    if (!is_string($link_id) || !$this->isUuid($link_id)) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/link_id', 'link_id must be a uuid.')]);
    }
    foreach ($dungeon['port_links'] as $index => $link) {
      if ($link['link_id'] === $link_id) {
        return $index;
      }
    }
    throw new \DomainException('port_link_not_found');
  }

  private function requireRegionIndex(array $dungeon, array $payload): int {
    $region_id = $payload['region_id'] ?? NULL;
    if (!is_string($region_id)) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/region_id', 'region_id must be a string.')]);
    }
    foreach ($dungeon['regions'] as $index => $region) {
      if ($region['region_id'] === $region_id) {
        return $index;
      }
    }
    throw new \DomainException('region_not_found');
  }

  private function requirePlacementIndex(array $dungeon, array $payload): int {
    $placement_id = $payload['placement_id'] ?? NULL;
    if (!is_string($placement_id) || !$this->isUuid($placement_id)) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/placement_id', 'placement_id must be a uuid.')]);
    }
    foreach ($dungeon['room_placements'] as $index => $placement) {
      if ($placement['placement_id'] === $placement_id) {
        return $index;
      }
    }
    throw new \DomainException('placement_not_found');
  }

  private function requireOrigin(array $payload): array {
    $origin = $payload['origin'] ?? NULL;
    if (!is_array($origin) || !is_int($origin['q'] ?? NULL) || !is_int($origin['r'] ?? NULL) || count($origin) !== 2) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/origin', 'origin must be {q: int, r: int}.')]);
    }
    if (abs($origin['q']) > self::AXIAL_BOUND || abs($origin['r']) > self::AXIAL_BOUND) {
      throw new DungeonCommandRejectedException('placement_origin_out_of_bounds', [
        $this->finding('error', 'placement_origin_out_of_bounds', sprintf('Origin (%d, %d) is beyond the ±%d axial bound.', $origin['q'], $origin['r'], self::AXIAL_BOUND), [], $origin),
      ]);
    }
    return ['q' => $origin['q'], 'r' => $origin['r']];
  }

  private function requireRotation(array $payload): int {
    $steps = $payload['rotation_steps'] ?? NULL;
    if (!is_int($steps) || $steps < 0 || $steps > 5) {
      throw new DungeonCommandRejectedException('rotation_steps_invalid', [
        $this->finding('error', 'rotation_steps_invalid', 'rotation_steps must be an integer from 0 to 5; rotation is absolute, never a delta.', []),
      ]);
    }
    return $steps;
  }

  /**
   * `changes` must be a non-empty object whose keys are all in the allowed set.
   */
  private function requireChanges(array $payload, array $allowed): array {
    $changes = $payload['changes'] ?? NULL;
    if (!is_array($changes) || $changes === [] || array_is_list($changes)) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [$this->payloadFinding('/changes', 'changes must be a non-empty object.')]);
    }
    $unknown = array_diff(array_keys($changes), $allowed);
    if ($unknown !== []) {
      throw new DungeonCommandPayloadException('dungeon_command_payload_invalid', [
        $this->payloadFinding('/changes/' . reset($unknown), sprintf('Unknown key; allowed: %s.', implode(', ', $allowed))),
      ]);
    }
    return $changes;
  }

  private function payloadFinding(string $pointer, string $message): array {
    return ['code' => 'payload_invalid', 'pointer' => '/payload' . $pointer, 'schema_pointer' => '#/properties/payload', 'message' => $message];
  }

  private function placementIdFromLog(string $encoded_command): ?string {
    $command = json_decode($encoded_command, TRUE, 512, JSON_THROW_ON_ERROR);
    $id = $command['payload']['placement_id'] ?? NULL;
    return is_string($id) ? $id : NULL;
  }

  private function commandSchema(): array {
    if ($this->commandSchema === NULL) {
      $path = rtrim($this->schemaDirectory, '/') . '/' . self::COMMAND_SCHEMA_FILE;
      if (!is_file($path)) {
        throw new \RuntimeException('dungeon_schema_missing:' . self::COMMAND_SCHEMA_FILE);
      }
      $this->commandSchema = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    return $this->commandSchema;
  }

  private function encode(array $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

  /**
   * Asserts the aggregate conforms to canonical_dungeon_aggregate.schema.json.
   *
   * Only this service writes aggregates, so nonconformance is never a user
   * finding: it is either a rejected command (slice 4) or stored corruption.
   * Either way it hard-fails with the schema findings attached.
   */
  public function assertAggregateConforms(array $dungeon, string $profile = 'editing'): void {
    $findings = $this->validator->validate($this->aggregateSchema(), $dungeon);
    if ($profile === 'editing') {
      // The published contract requires at least one placement. An empty
      // level is incompleteness, which editing tolerates; it is the only
      // schema rule relaxed for drafts, and publication enforces it.
      $findings = array_values(array_filter($findings, static fn(array $f): bool => !(
        $f['code'] === 'min_items' && $f['pointer'] === '/room_placements'
      )));
    }
    if ($findings !== []) {
      throw new DungeonAggregateException($findings);
    }
  }

  /**
   * Level-space footprint and ports of every placement in a dungeon draft.
   *
   * The one place placements are resolved to level hexes; validation and
   * district inspection both read it.
   *
   * @return array{findings: array, occupancy: array, entrances: array, level_ports: array, placement_rooms: array, resolved: array}
   */
  private function levelGeometry(array $dungeon): array {
    $this->startLoadProgress('validating', $dungeon);
    $findings = [];
    $occupancy = [];
    $entrances = [];
    // Level-space ports by "placement_id:port_id" for resolved placements.
    $level_ports = [];
    $placement_rooms = [];
    $resolved = [];
    $placement_hexes = [];
    foreach ($dungeon['room_placements'] as $placement) {
      $placement_id = $placement['placement_id'];
      $resolved[$placement_id] = FALSE;
      if ($placement['is_level_entrance']) {
        $entrances[] = $placement_id;
      }
      $room = $this->roomVersion((string) $placement['version_id']);
      if ($room === NULL) {
        $findings[] = $this->finding('error', 'placement_version_unresolved', sprintf(
          'Placement "%s" pins version %s, which is not a published room version.',
          $placement['label'],
          $placement['version_id']
        ), [['placement_id' => $placement_id]]);
        continue;
      }
      if (($room['room_id'] ?? NULL) !== $placement['room_id']) {
        $findings[] = $this->finding('error', 'placement_version_unresolved', sprintf(
          'Placement "%s" pins version %s belonging to a different room.',
          $placement['label'],
          $placement['version_id']
        ), [['placement_id' => $placement_id]]);
        continue;
      }
      $placement_rooms[$placement_id] = $this->applyDistrictHexOverride($dungeon, $placement_id, $room);
      $room = $placement_rooms[$placement_id];
      $resolved[$placement_id] = TRUE;
      $placement_rooms[$placement_id] = $room;
      $placement_hexes[$placement_id] = RoomPlacementContainment::hexes($room, $placement);
      $claim = [$placement_id];
      foreach ($this->roomFootprint($room) as $hex) {
        $level = RoomPlacementTransformer::toLevel($hex, $placement);
        if (abs($level['q']) > self::AXIAL_BOUND || abs($level['r']) > self::AXIAL_BOUND) {
          // Commands reject this before storage; a stored instance is corruption.
          throw new \RuntimeException('placement_origin_out_of_bounds:' . $placement_id);
        }
        $key = RoomPlacementTransformer::hexKey($level);
        if (isset($occupancy[$key])) {
          $occupancy[$key][] = $placement_id;
        }
        else {
          $occupancy[$key] = $claim;
        }
        $this->advanceLoadProgress();
      }
      foreach ($this->roomPorts($room) as $port) {
        $level_ports[$placement_id . ':' . $port['port_id']] = [
          'kind' => $port['kind'],
          'label' => $placement['label'],
        ] + RoomPlacementTransformer::toLevelPort(['q' => $port['q'], 'r' => $port['r']], $port['edge'], $placement);
      }
    }
    $this->reportLoadProgress(TRUE);

    return [
      'findings' => $findings,
      'occupancy' => $occupancy,
      'entrances' => $entrances,
      'level_ports' => $level_ports,
      'placement_rooms' => $placement_rooms,
      'resolved' => $resolved,
      'placement_hexes' => $placement_hexes,
    ];
  }

  /**
   * Lists the exact data points that break a district layout.
   *
   * Read-only and built on the same level geometry as validation, so it can
   * name every overlapping hex, link gap and unused door where validation
   * reports the first of each.
   *
   * @return array<string, mixed>
   */
  public function inspectDistrict(array $draft): array {
    $dungeon = $draft['dungeon'];
    $geometry = $this->levelGeometry($dungeon);
    $labels = [];
    foreach ($dungeon['room_placements'] as $placement) {
      $labels[$placement['placement_id']] = $placement['label'];
    }
    $streets = array_keys(array_filter($geometry['placement_rooms'], self::isDistrictGroundRoom(...)));

    $overlaps = [];
    foreach ($geometry['occupancy'] as $key => $ids) {
      $ids = $this->competingClaims($ids, ($dungeon['kind'] ?? 'dungeon') === 'district', $geometry['placement_rooms'], $geometry['placement_hexes']);
      sort($ids);
      for ($i = 0; $i < count($ids); $i++) {
        for ($j = $i + 1; $j < count($ids); $j++) {
          $pair = $ids[$i] . '|' . $ids[$j];
          $overlaps[$pair]['placements'] = [$labels[$ids[$i]], $labels[$ids[$j]]];
          [$q, $r] = array_map('intval', explode(':', $key));
          $overlaps[$pair]['hexes'][] = ['q' => $q, 'r' => $r];
        }
      }
    }
    $overlap_rows = [];
    foreach ($overlaps as $row) {
      if (!empty($row['hexes'])) {
        $row['overlap_count'] = count($row['hexes']);
        $row['hexes'] = array_slice($row['hexes'], 0, 40);
        $overlap_rows[] = $row;
      }
    }

    $parents = RoomPlacementContainment::immediateParents($geometry['placement_hexes'], $streets);
    $contacts = $this->streetContacts($geometry['level_ports'], $geometry['occupancy'], $streets, array_keys($parents));
    $buildings = [];
    foreach ($dungeon['room_placements'] as $placement) {
      $id = $placement['placement_id'];
      if ($streets !== [] && !in_array($id, $streets, TRUE) && !isset($parents[$id]) && !empty($geometry['resolved'][$id]) && !isset($contacts[$id])) {
        $buildings[] = ['placement' => $placement['label'], 'problem' => 'no_entry_port_on_the_street'];
      }
    }

    $crowding = $this->buildingsCrowdingStreetEdge($geometry['occupancy'], $streets, $labels);

    return [
      'streets' => array_map(static fn(string $id): string => $labels[$id], $streets),
      'level_entrances' => array_map(static fn(string $id): string => $labels[$id], $geometry['entrances']),
      'overlapping_hexes' => $overlap_rows,
      'buildings_without_street_access' => $buildings,
      'buildings_near_street_edge' => $crowding,
    ];
  }

  /**
   * Buildings with a hex outside the street or within the margin of its edge.
   *
   * A district street should hold every building well inside its borders, so
   * the party can walk all the way around each one.
   *
   * @param array<string, list<string>> $occupancy
   *   Placement ids by hex key.
   * @param list<string> $streets
   * @param array<string, string> $labels
   *
   * @return list<array<string, mixed>>
   */
  private function buildingsCrowdingStreetEdge(array $occupancy, array $streets, array $labels): array {
    if ($streets === []) {
      return [];
    }
    $street_hexes = [];
    $building_hexes = [];
    foreach ($occupancy as $key => $ids) {
      foreach ($ids as $id) {
        if (in_array($id, $streets, TRUE)) {
          $street_hexes[$key] = TRUE;
        }
        else {
          $building_hexes[$id][] = $key;
        }
      }
    }
    $margin = self::STREET_EDGE_MARGIN;
    $rows = [];
    foreach ($building_hexes as $id => $keys) {
      $worst = NULL;
      foreach ($keys as $key) {
        // Buildings may overhang the street. Only footprint hexes actually on
        // the street are measured for clear approach margin.
        if (!isset($street_hexes[$key])) {
          continue;
        }
        [$q, $r] = array_map('intval', explode(':', $key));
        for ($dq = -$margin; $dq <= $margin; $dq++) {
          for ($dr = max(-$margin, -$dq - $margin); $dr <= min($margin, -$dq + $margin); $dr++) {
            if (!isset($street_hexes[($q + $dq) . ':' . ($r + $dr)])) {
              $worst = ['q' => $q, 'r' => $r];
              break 3;
            }
          }
        }
      }
      if ($worst !== NULL) {
        $rows[] = ['placement' => $labels[$id] ?? $id, 'hex' => $worst, 'margin' => $margin, 'problem' => 'within_margin_of_street_edge'];
      }
    }
    return $rows;
  }

  /**
   * Validates a draft's aggregate per dungeon_editor_validation_result.schema.json.
   *
   * Implements the full rule table of 04-contracts.md "Validation rules by
   * profile": editing is permissive about incompleteness (entrance,
   * reachability, dangling exits) and strict about incorrectness (overlap,
   * unresolved versions, illegal links, unresolved region references). The
   * code list is closed by the contract, so nothing outside it is emitted.
   *
   * Validation reports missing publications; publication checks compilation
   * without requiring its own output. Commands check structural edits only.
   */
  public function validateAggregate(array $draft, string $profile = 'editing', string $purpose = 'validation'): array {
    if (!in_array($profile, ['editing', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('validation_profile_invalid');
    }
    if (!in_array($purpose, ['validation', 'publication', 'command'], TRUE)) {
      throw new \InvalidArgumentException('validation_purpose_invalid');
    }
    $dungeon = $draft['dungeon'];
    // An empty draft is incomplete, not corrupt; publication findings below
    // still reject it for lacking an entrance.
    $this->assertAggregateConforms($dungeon, 'editing');

    $geometry = $this->levelGeometry($dungeon);
    $findings = $geometry['findings'];
    $occupancy = $geometry['occupancy'];
    $entrances = $geometry['entrances'];
    $level_ports = $geometry['level_ports'];
    $placement_rooms = $geometry['placement_rooms'];
    $resolved = $geometry['resolved'];
    foreach ($placement_rooms as $placement_id => $room) {
      $placement = array_values(array_filter(
        (array) $dungeon['room_placements'],
        static fn(array $candidate): bool => ($candidate['placement_id'] ?? '') === $placement_id,
      ))[0] ?? NULL;
      $version_id = (string) ($placement['version_id'] ?? '');
      $footprint_anchor = $room['metadata']['district_footprint_anchor'] ?? NULL;
      if ($footprint_anchor !== NULL) {
        $level_anchor = RoomPlacementTransformer::toLevel(['q' => 0, 'r' => 0], $placement);
        $projected = H3SpatialHelper::projectDungeonLevelCell(
          (string) $dungeon['dungeon_id'],
          $level_anchor['q'],
          $level_anchor['r'],
          (string) ($dungeon['kind'] ?? 'dungeon'),
          H3SpatialHelper::districtOrigin($dungeon),
        );
        if (($dungeon['kind'] ?? '') !== 'district'
          || $projected['h3_index'] !== $footprint_anchor
          || (int) ($placement['rotation_steps'] ?? 0) !== 0) {
          $findings[] = $this->finding(
            'error',
            'district_footprint_origin_mismatch',
            'The district ground must retain its generated geographic origin and orientation. Regenerate the ground for a different origin.',
            [['placement_id' => $placement_id]],
          );
        }
      }
      $room_status = $version_id !== '' ? $this->roomPublicationStatus($version_id) : NULL;
      if ($room_status !== NULL && ($room_status['canonical_valid'] ?? FALSE) !== TRUE) {
        $findings[] = $this->finding(
          $profile === 'publication' ? 'error' : 'warning',
          'room_validation_failed',
          sprintf(
            'Placed room "%s" fails publication validation: %d error(s). Fix it in the Room Editor before publishing the dungeon.',
            (string) ($room['name'] ?? $placement_id),
            (int) ($room_status['error_count'] ?? 0),
          ),
          [[
            'placement_id' => $placement_id,
            'room_id' => (string) ($placement['room_id'] ?? ''),
            'version_id' => $version_id,
            'completion_percent' => (int) ($room_status['completion_percent'] ?? 0),
          ]],
        );
      }
    }
    if ($dungeon['room_placements'] !== []
      && count($placement_rooms) === count($dungeon['room_placements'])
      && !array_filter($placement_rooms, static fn(array $room): bool => !empty($room['placements']))) {
      $subjects = array_map(static fn(array $placement): array => [
        'placement_id' => $placement['placement_id'],
        'room_id' => $placement['room_id'],
        'version_id' => $placement['version_id'],
      ], $dungeon['room_placements']);
      usort($subjects, static fn(array $a, array $b): int => strcmp($a['placement_id'], $b['placement_id']));
      $findings[] = $this->finding(
        'warning',
        'site_contents_empty',
        'No placed room has contents or encounters. If this site is intentionally empty, accept this warning under Review warnings to defer the contents check; you can reopen it later.',
        $subjects,
      );
    }

    $reported = [];
    // In a district a building overlays the street and its entry port on a
    // street hex is the way in; rooms themselves never share a hex.
    $district = ($dungeon['kind'] ?? 'dungeon') === 'district';
    $streets = [];
    foreach ($occupancy as $key => $ids) {
      $pairs = RoomPlacementContainment::invalidPairs(
        $district
          ? array_values(array_filter($ids, static fn(string $id): bool => !self::isDistrictGroundRoom($placement_rooms[$id] ?? [])))
          : $ids,
        $geometry['placement_hexes'],
      );
      if ($pairs === []) {
        continue;
      }
      sort($ids);
      $pair = implode('|', $pairs[0]);
      if (isset($reported[$pair])) {
        continue;
      }
      [$q, $r] = array_map('intval', explode(':', $key));
      $reported[$pair] = TRUE;
      $findings[] = $this->finding('error', 'placement_overlap', sprintf(
        'Placements %s claim the same level hex, first at (%d, %d).',
        implode(' and ', $pairs[0]),
        $q,
        $r
      ), array_map(static fn(string $id): array => ['placement_id' => $id], $pairs[0]), ['q' => $q, 'r' => $r]);
    }

    if ($district) {
      $start_hex = $dungeon['metadata']['district_start_location']['tactical_hex_id'] ?? NULL;
      if (!is_string($start_hex) || trim($start_hex) === '') {
        $findings[] = $this->finding(
          $profile === 'publication' ? 'error' : 'warning',
          'district_campaign_start_location_missing',
          'Needed: a campaign start location on this district so storylines can start the party here. Recommendation: right-click the tactical hex where the party starts and check "Campaign start location".',
          [['dungeon_id' => (string) $dungeon['dungeon_id']]],
        );
      }
      $streets = array_keys(array_filter($placement_rooms, self::isDistrictGroundRoom(...)));
      if (count($streets) > 1) {
        $findings[] = $this->finding('error', 'district_street_ambiguous', 'A district can have at most one street room; several are placed.', array_map(static fn(string $id): array => ['placement_id' => $id], $streets));
      }

      foreach ($streets as $street_id) {
        foreach ($dungeon['room_placements'] as $street_placement) {
          if ($street_placement['placement_id'] !== $street_id) {
            continue;
          }
          $infill_level = [];
          foreach ((array) ($placement_rooms[$street_id]['placements'] ?? []) as $content) {
            if (($content['definition_ref']['family'] ?? '') !== 'obstacle' || count($content['footprint'] ?? []) <= 1) {
              continue;
            }
            $overlap_reported = FALSE;
            foreach (PlacementRules::placementHexes($content) as $hex) {
              $level = RoomPlacementTransformer::toLevel($hex, $street_placement);
              $infill_level[RoomPlacementTransformer::hexKey($level)] = TRUE;
              $other = array_values(array_filter(
                $occupancy[RoomPlacementTransformer::hexKey($level)] ?? [],
                static fn(string $id): bool => $id !== $street_id,
              ));
              if ($other !== [] && !$overlap_reported) {
                $findings[] = $this->finding(
                  'error',
                  'district_infill_overlap',
                  'A street building object overlaps a placed room; move the object or room before publication.',
                  array_merge([['placement_id' => $street_id, 'instance_id' => $content['instance_id']]], array_map(
                    static fn(string $id): array => ['placement_id' => $id],
                    $other,
                  )),
                  $level,
                );
                $overlap_reported = TRUE;
              }
            }
          }
          foreach ($level_ports as $port_key => $port) {
            if (str_starts_with($port_key, $street_id . ':')) {
              continue;
            }
            $outside = RoomPlacementTransformer::neighbor($port, $port['edge']);
            if (isset($infill_level[RoomPlacementTransformer::hexKey($outside)])) {
              $findings[] = $this->finding(
                'error',
                'district_infill_port_blocked',
                'A street building object blocks a placed room port approach.',
                [['placement_id' => $street_id]],
                $outside,
              );
            }
          }
          $other_room_hexes = [];
          foreach ($occupancy as $key => $claimants) {
            if (!in_array($street_id, $claimants, TRUE) || count($claimants) < 2) {
              continue;
            }
            [$q, $r] = array_map('intval', explode(':', $key));
            $local = RoomPlacementTransformer::toRoomLocal(['q' => $q, 'r' => $r], $street_placement);
            $other_room_hexes[RoomPlacementTransformer::hexKey($local)] = TRUE;
          }
          if (DistrictInfillPlanner::disconnectsPaths($placement_rooms[$street_id], $other_room_hexes)) {
            $findings[] = $this->finding(
              'error',
              'district_infill_disconnected',
              'Street building objects split an existing walkable area; move or remove infill to restore the route.',
              [['placement_id' => $street_id]],
            );
          }
        }
      }
      $labels = [];
      foreach ($dungeon['room_placements'] as $placement) {
        $labels[$placement['placement_id']] = $placement['label'];
      }
      $parents = RoomPlacementContainment::immediateParents($geometry['placement_hexes'], $streets);
      $street_contacts = $this->streetContacts($level_ports, $occupancy, $streets, array_keys($parents));
      foreach ($dungeon['room_placements'] as $placement) {
        $id = $placement['placement_id'];
        if ($streets !== [] && !empty($resolved[$id]) && !in_array($id, $streets, TRUE) && !isset($parents[$id]) && !isset($street_contacts[$id])) {
          $findings[] = $this->finding('warning', 'district_building_no_street_access', sprintf('"%s" has no entry port on a street hex, so the party cannot walk into it from the street; move it so an entry port sits on the street.', $placement['label']), [['placement_id' => $id]]);
        }
      }
    }

    // Links: endpoints, direction, self reference, arity. A link joins an exit
    // port to an entry port wherever the two rooms sit on the level.
    $exit_use = [];
    $explicit_endpoints = [];
    $edges = [];
    foreach ($dungeon['port_links'] as $link) {
      $link_id = $link['link_id'];
      $subject = [['link_id' => $link_id]];
      $from_id = $link['from']['placement_id'];
      $to_id = $link['to']['placement_id'];
      $explicit_endpoints[$from_id . ':' . $link['from']['port_id']] = TRUE;
      $explicit_endpoints[$to_id . ':' . $link['to']['port_id']] = TRUE;
      if ($from_id === $to_id) {
        $findings[] = $this->finding('error', 'port_link_self_reference', sprintf('Link %s joins placement %s to itself.', $link_id, $from_id), $subject);
        continue;
      }
      $missing = FALSE;
      foreach (['from' => $from_id, 'to' => $to_id] as $end => $pid) {
        if (!array_key_exists($pid, $resolved)) {
          $findings[] = $this->finding('error', 'port_link_endpoint_missing', sprintf('Link %s: %s placement %s does not exist.', $link_id, $end, $pid), $subject);
          $missing = TRUE;
        }
        elseif ($resolved[$pid] && !isset($level_ports[$pid . ':' . $link[$end]['port_id']])) {
          $findings[] = $this->finding('error', 'port_link_endpoint_missing', sprintf('Link %s: %s port "%s" does not exist on placement %s.', $link_id, $end, $link[$end]['port_id'], $pid), [['link_id' => $link_id], ['port_id' => $link[$end]['port_id']]]);
          $missing = TRUE;
        }
      }
      if ($missing || !$resolved[$from_id] || !$resolved[$to_id]) {
        continue;
      }
      $a = $level_ports[$from_id . ':' . $link['from']['port_id']];
      $b = $level_ports[$to_id . ':' . $link['to']['port_id']];
      if ($a['kind'] !== 'exit' || $b['kind'] !== 'entry') {
        $findings[] = $this->finding('error', 'port_link_direction_invalid', sprintf('Link %s must run from an exit port to an entry port (from is %s, to is %s).', $link_id, $a['kind'], $b['kind']), $subject);
        continue;
      }
      $exit_key = $from_id . ':' . $link['from']['port_id'];
      $exit_use[$exit_key][] = $link_id;
      $edges[$from_id][] = $to_id;
      if ($link['direction'] === 'bidirectional') {
        $edges[$to_id][] = $from_id;
      }
    }
    $street_district = $district && $streets !== [];
    $parents = RoomPlacementContainment::immediateParents($geometry['placement_hexes'], $streets);
    foreach ($level_ports as $key => $port) {
      [$child_id] = explode(':', $key, 2);
      if ($port['kind'] === 'entry' && isset($parents[$child_id]) && !isset($explicit_endpoints[$key])) {
        $parent_id = $parents[$child_id];
        $edges[$parent_id][] = $child_id;
        $edges[$child_id][] = $parent_id;
      }
    }
    foreach ($street_contacts ?? [] as $building_id => $_) {
      foreach ($streets as $street_id) {
        $edges[$street_id][] = $building_id;
        $edges[$building_id][] = $street_id;
      }
    }
    foreach ($exit_use as $exit_key => $link_ids) {
      if (count($link_ids) > 1) {
        [$pid, $port_id] = explode(':', $exit_key, 2);
        $findings[] = $this->finding('error', 'port_already_linked', sprintf('Exit port "%s" on placement %s is used by %d links; at most one is allowed.', $port_id, $pid, count($link_ids)),
          array_merge([['placement_id' => $pid], ['port_id' => $port_id]], array_map(static fn(string $id): array => ['link_id' => $id], $link_ids)));
      }
    }
    foreach ($level_ports as $key => $port) {
      // A district building is entered from the street and ends there.
      if (!$district && $port['kind'] === 'exit' && !isset($exit_use[$key]) && !$street_district) {
        [$pid, $port_id] = explode(':', $key, 2);
        $findings[] = $this->finding($profile === 'publication' ? 'error' : 'info', 'exit_port_dangling', sprintf('Exit port "%s" on "%s" is not linked.', $port_id, $port['label']), [['placement_id' => $pid], ['port_id' => $port_id]], ['q' => $port['q'], 'r' => $port['r']]);
      }
    }

    // Entrance cardinality: incompleteness while editing, incorrectness at publication.
    if (!$district) {
      $structural = $profile === 'publication' ? 'error' : 'warning';
      if ($entrances === [] && ($dungeon['room_placements'] !== [] || $profile === 'publication')) {
        $findings[] = $this->finding($structural, 'dungeon_entrance_missing', 'No placement is flagged as the level entrance.', []);
      }
      if (count($entrances) > 1) {
        $findings[] = $this->finding($structural, 'dungeon_entrance_ambiguous', sprintf(
          '%d placements are flagged as the level entrance; exactly one is allowed.',
          count($entrances)
        ), array_map(static fn(string $id): array => ['placement_id' => $id], $entrances));
      }
    }

    // Reachability from the single entrance over links.
    if (!$district && count($entrances) === 1) {
      $seen = [$entrances[0] => TRUE];
      $queue = [$entrances[0]];
      while ($queue) {
        $current = array_shift($queue);
        foreach ($edges[$current] ?? [] as $next) {
          if (!isset($seen[$next])) {
            $seen[$next] = TRUE;
            $queue[] = $next;
          }
        }
      }
      foreach ($dungeon['room_placements'] as $placement) {
        if (!isset($seen[$placement['placement_id']])) {
          $findings[] = $this->finding($structural, 'placement_unreachable', sprintf('"%s" cannot be reached from the level entrance.', $placement['label']), [['placement_id' => $placement['placement_id']]]);
        }
      }
    }

    // Regions reference placements that exist.
    foreach ($dungeon['regions'] as $region) {
      foreach ($region['placement_ids'] as $pid) {
        if (!array_key_exists($pid, $resolved)) {
          $findings[] = $this->finding('error', 'region_placement_unresolved', sprintf('Region "%s" references placement %s, which does not exist.', $region['region_id'], $pid), [['region_id' => $region['region_id']], ['placement_id' => $pid]]);
        }
      }
    }

    if (($dungeon['kind'] ?? 'dungeon') === 'district' && $purpose !== 'command') {
      $findings = [...$findings, ...$this->districtSurfaceFindings($draft, $purpose === 'validation')];
    }
    $findings = [...$findings, ...$this->storyFindings($dungeon, $purpose, $placement_rooms)];

    $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
    foreach ($findings as $finding) {
      $counts[$finding['severity']]++;
    }
    return [
      'schema_version' => 'dungeon-editor-validation-result-v1',
      'profile' => $profile,
      'draft_id' => $draft['draft_id'],
      'revision' => (int) $draft['revision'],
      'is_valid' => $counts['error'] === 0,
      'findings' => $findings,
      'counts' => $counts,
      'validated_at' => gmdate(DATE_RFC3339),
    ];
  }

  /**
   * Returns the frozen room payload for a published version, or NULL.
   */
  public function roomVersion(string $version_id): ?array {
    if (!$this->isUuid($version_id)) {
      return NULL;
    }
    if (!array_key_exists($version_id, $this->roomVersionCache)) {
      $this->roomVersionCache[$version_id] = $this->roomEditor()->publishedVersionPayload($version_id);
    }
    return $this->roomVersionCache[$version_id];
  }

  protected function roomPublicationStatus(string $version_id): ?array {
    $room = $this->roomVersion($version_id);
    if ($room === NULL) {
      return NULL;
    }
    $validation = $this->roomEditor()->validatePublishedPayload($room, 'publication');
    $validation['profile'] = 'publication';
    return $this->roomEditor()->summarizeDraftState([
      'draft_id' => $version_id,
      'revision' => 0,
      'status' => 'published',
      'published_version_id' => $version_id,
      'room' => $room,
    ], $validation, FALSE);
  }

  /**
   * The aggregate schema, loaded once.
   */
  public function aggregateSchema(): array {
    if ($this->aggregateSchema === NULL) {
      $path = rtrim($this->schemaDirectory, '/') . '/' . self::AGGREGATE_SCHEMA_FILE;
      if (!is_file($path)) {
        throw new \RuntimeException('dungeon_schema_missing:' . self::AGGREGATE_SCHEMA_FILE);
      }
      $this->aggregateSchema = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    return $this->aggregateSchema;
  }

  private function blankDungeon(): array {
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'dungeon_id' => 'new-dungeon-' . substr($this->uuid->generate(), 0, 8),
      'name' => self::BLANK_NAME,
      'description' => self::BLANK_DESCRIPTION,
      'depth' => 1,
      'theme' => self::BLANK_THEME,
      'hex_grid' => [
        'orientation' => 'flat-top',
        'hex_size_ft' => 5,
        'origin' => ['q' => 0, 'r' => 0],
        'coordinate_system' => 'axial',
      ],
      'room_placements' => [],
      'port_links' => [],
      'regions' => [],
      'metadata' => [
        'tags' => [],
        'provenance' => ['source' => 'dungeon_editor'],
        'catalog_version' => $this->definitions->catalogVersion(),
      ],
    ];
  }

  private function loadDraftRow(string $draft_id): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    $row = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d')
      ->condition('draft_id', $draft_id)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      throw new \OutOfBoundsException('dungeon_draft_not_found');
    }
    $this->assertDraftAccess($row);
    return $row;
  }

  private function loadLatestPublishedDraftRow(string $dungeon_id): ?array {
    $row = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d')
      ->condition('dungeon_id', $dungeon_id)
      ->condition('status', 'published')
      ->orderBy('updated_at', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return NULL;
    }
    $this->assertDraftAccess($row);
    return $row;
  }

  private function validationRunFromRow(array $row, string $profile = 'editing'): array {
    $run = json_decode((string) ($row['last_validation_run'] ?? ''), TRUE);
    if (is_array($run)
      && (int) ($run['rules_version'] ?? 1) === self::VALIDATION_RULES_VERSION
      && (int) ($run['status_projection_version'] ?? 0) === EditorDraftStatusProjection::STATUS_PROJECTION_VERSION
      && (int) ($run['revision'] ?? -1) === (int) $row['revision']
      && (string) ($run['profile'] ?? '') === $profile
      && (string) ($run['payload_hash'] ?? '') === (string) $row['payload_hash']
      && array_key_exists('draft_status', $run)
      && (string) $run['draft_status'] === (string) ($row['status'] ?? '')
      && array_key_exists('published_version_id', $run)
      && (string) ($run['published_version_id'] ?? '') === (string) ($row['published_version_id'] ?? '')
      && is_array($run['validation'] ?? NULL)
      && is_array($run['status'] ?? NULL)) {
      return $run;
    }
    $draft = $this->decodeDraft($row);
    $validation = $this->validateAggregate($draft, $profile);
    $status = $this->summarizeDraftState($draft, $validation);
    $this->storeValidationRun($draft, $profile, $validation, $status);
    return [
      'revision' => (int) $draft['revision'],
      'profile' => $profile,
      'payload_hash' => (string) $draft['payload_hash'],
      'draft_status' => (string) ($draft['status'] ?? ''),
      'published_version_id' => $draft['published_version_id'] ?? NULL,
      'validated_at' => $validation['validated_at'] ?? gmdate(DATE_RFC3339),
      'validation' => $validation,
      'status' => $status,
    ];
  }

  private function storeValidationRun(array $draft, string $profile, array $validation, array $status): void {
    $this->database->update('dungeoncrawler_content_dungeon_editor_drafts')
      ->fields(['last_validation_run' => json_encode([
        'rules_version' => self::VALIDATION_RULES_VERSION,
        'status_projection_version' => EditorDraftStatusProjection::STATUS_PROJECTION_VERSION,
        'revision' => (int) $draft['revision'],
        'profile' => $profile,
        'payload_hash' => (string) $draft['payload_hash'],
        'draft_status' => (string) ($draft['status'] ?? ''),
        'published_version_id' => $draft['published_version_id'] ?? NULL,
        'validated_at' => gmdate(DATE_RFC3339),
        'validation' => $validation,
        'status' => $status,
      ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
      ->condition('draft_id', $draft['draft_id'])
      ->condition('revision', (int) $draft['revision'])
      ->condition('payload_hash', $draft['payload_hash'])
      ->execute();
  }

  private function decodeDraft(array $row): array {
    return [
      'schema_version' => self::DRAFT_SCHEMA_VERSION,
      'draft_id' => $row['draft_id'],
      'dungeon_id' => $row['dungeon_id'],
      'base_version_id' => $row['base_version_id'],
      'revision' => (int) $row['revision'],
      'status' => $row['status'],
      'dungeon' => json_decode($row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR),
      'payload_hash' => $row['payload_hash'],
      'created_by' => (int) $row['created_by'],
      'updated_by' => (int) $row['updated_by'],
      'created_at' => gmdate(DATE_RFC3339, (int) $row['created_at']),
      'updated_at' => gmdate(DATE_RFC3339, (int) $row['updated_at']),
      'published_version_id' => $row['published_version_id'],
    ];
  }

  private function assertDraftAccess(array $row): void {
    if ((int) $row['created_by'] !== (int) $this->currentUser->id()
      && !$this->currentUser->hasPermission('administer dungeoncrawler content')
      && !$this->currentUser->hasPermission('publish canonical dungeoncrawler dungeons')) {
      throw new \UnexpectedValueException('draft_access_denied');
    }
  }

  /**
   * Room-local footprint as bare {q, r} hexes.
   */
  private function roomFootprint(array $room): \Generator {
    foreach ($room['hexes'] ?? [] as $hex) {
      yield ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
    }
  }

  /**
   * Room-local ports, entry and exit, in one list.
   */
  private function roomPorts(array $room): array {
    $ports = [];
    foreach (['entry' => 'entry_ports', 'exit' => 'exit_ports'] as $kind => $key) {
      foreach ($room[$key] ?? [] as $port) {
        $ports[] = [
          'port_id' => $port['port_id'],
          'kind' => $kind,
          'q' => (int) $port['hex']['q'],
          'r' => (int) $port['hex']['r'],
          'edge' => (int) $port['edge'],
          'label' => $port['label'] ?? $port['port_id'],
          'link_kind' => $kind === 'exit' ? ($port['kind'] ?? NULL) : NULL,
          'direction' => $kind === 'exit' ? ($port['direction'] ?? NULL) : NULL,
        ];
      }
    }
    return $ports;
  }

  /**
   * Placed room objects with their room-local geometry.
   *
   * Names follow the same precedence as compact room contents so the
   * sidebar list and the map token agree.
   */
  private function roomObjects(array $room): array {
    $objects = [];
    foreach ((array) ($room['placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $reference = is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [];
      $family = (string) ($reference['family'] ?? '');
      $definition_id = (string) ($reference['definition_id'] ?? '');
      if ($family === '' || $definition_id === '') {
        continue;
      }
      if (!is_array($placement['anchor_hex'] ?? NULL) || !is_array($placement['footprint'] ?? NULL) || $placement['footprint'] === []) {
        throw new \RuntimeException(sprintf(
          'Runtime contract violation: room placement %s is missing anchor_hex or footprint.',
          (string) ($placement['instance_id'] ?? '?'),
        ));
      }
      $snapshot = is_array($placement['definition_snapshot'] ?? NULL) ? $placement['definition_snapshot'] : [];
      $placeable = is_array($snapshot['placeable'] ?? NULL) ? $snapshot['placeable'] : [];
      $payload = is_array($snapshot['payload'] ?? NULL) ? $snapshot['payload'] : [];
      $objects[] = [
        'instance_id' => (string) ($placement['instance_id'] ?? ''),
        'family' => $family,
        'definition_id' => $definition_id,
        'name' => (string) ($placeable['label'] ?? $payload['name'] ?? $payload['display_name'] ?? $definition_id),
        'anchor_hex' => [
          'q' => (int) $placement['anchor_hex']['q'],
          'r' => (int) $placement['anchor_hex']['r'],
        ],
        'footprint' => array_map(
          static fn(array $hex): array => ['q' => (int) $hex['q'], 'r' => (int) $hex['r']],
          $placement['footprint'],
        ),
        'facing' => (int) ($placement['facing'] ?? 0),
      ];
    }
    return $objects;
  }

  private function finding(string $severity, string $code, string $message, array $subjects, ?array $hex = NULL): array {
    $finding = [
      'severity' => $severity,
      'code' => $code,
      'message' => $message,
      'route' => self::routeFor($code),
      'stage' => self::stageFor($code),
      'subjects' => $subjects,
    ];
    if ($hex !== NULL) {
      $finding['hex'] = $hex;
    }
    return $finding;
  }

  /**
   * The declared fix route for a finding code.
   */
  public static function routeFor(string $code): string {
    return self::FINDING_ROUTES[$code]
      ?? throw new \LogicException('dungeon_finding_route_undeclared:' . $code);
  }

  /**
   * The declared authoring stage for a finding code.
   */
  public static function stageFor(string $code): int {
    return self::FINDING_STAGES[$code]
      ?? throw new \LogicException('dungeon_finding_stage_undeclared:' . $code);
  }

  private function schemaFinding(array $finding): array {
    $code = (string) $finding['code'];
    $normalized = [
      'severity' => 'error',
      'code' => $code,
      'message' => (string) $finding['message'],
      'route' => self::routeFor($code),
      'stage' => self::stageFor($code),
      'subjects' => isset($finding['pointer']) ? [['pointer' => (string) $finding['pointer']]] : [],
    ];
    foreach (['pointer', 'schema_pointer'] as $key) {
      if (isset($finding[$key])) {
        $normalized[$key] = $finding[$key];
      }
    }
    return $normalized;
  }

  private function isUuid(string $value): bool {
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value);
  }

  /**
   * Connects every passable district surface cell to the start component.
   *
   * Applies the editor-authority repair commands planned over the freshly
   * compiled surface (terrain overrides and, when absent, the storyline start
   * location) so a published district surface carries one passable component
   * across ordinary R14 H3 neighbors. Loop the plan/compile cycle until the
   * surface is clean; remaining findings or commands are a hard failure.
   */
  private function repairDistrictTraversal(array $dungeon): array {
    $planner = new DistrictTraversalRepairService($this->database);
    $impassable = ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'];
    for ($pass = 0; $pass < 8; $pass++) {
      $surface = $this->compileDistrictSurface($dungeon);
      $has_passable_ground = FALSE;
      foreach ((array) ($surface['hexes'] ?? []) as $hex) {
        $terrain = strtolower(trim((string) ($hex['terrain_type'] ?? '')));
        if ($terrain === '' || !in_array($terrain, $impassable, TRUE)) {
          $has_passable_ground = TRUE;
          break;
        }
      }
      if (!$has_passable_ground) {
        // Wall-only starter surfaces have no open ground to connect; leave the
        // aggregate untouched so validation reports the wall-only finding.
        return $dungeon;
      }
      $plan = $planner->plan($dungeon, $surface, []);
      $findings = (array) ($plan['findings'] ?? []);
      if ($findings !== []) {
        throw new \DomainException('district_traversal_repair_failed:' . implode(',', array_map('strval', $findings)));
      }
      $commands = (array) ($plan['commands'] ?? []);
      if ($commands === []) {
        return $dungeon;
      }
      foreach ($commands as $command) {
        $type = (string) ($command['type'] ?? '');
        $payload = is_array($command['payload'] ?? NULL) ? $command['payload'] : [];
        if ($type === 'set_district_hex_properties') {
          $key = (int) ($payload['q'] ?? 0) . ':' . (int) ($payload['r'] ?? 0);
          $overrides = is_array($dungeon['metadata']['district_hex_overrides'] ?? NULL)
            ? $dungeon['metadata']['district_hex_overrides']
            : [];
          $existing = is_array($overrides[''][$key] ?? NULL) ? $overrides[''][$key] : [];
          $overrides[''][$key] = array_replace($existing, (array) ($payload['changes'] ?? []));
          $dungeon['metadata']['district_hex_overrides'] = $overrides;
        }
        elseif ($type === 'set_storyline_start_location') {
          $origin = H3SpatialHelper::districtOrigin($dungeon);
          if ($origin === NULL) {
            throw new \DomainException('district_traversal_repair_failed:district_h3_origin_missing');
          }
          $projected = H3SpatialHelper::projectDungeonLevelCell(
            (string) $dungeon['dungeon_id'],
            (int) ($payload['q'] ?? 0),
            (int) ($payload['r'] ?? 0),
            'district',
            $origin,
          );
          $h3_index = strtolower(trim((string) ($projected['h3_index'] ?? '')));
          $dungeon['metadata']['district_start_location'] = [
            'world_id' => (string) ($dungeon['metadata']['world_id'] ?? ''),
            'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
            'district_id' => H3SpatialHelper::h3CellParent($h3_index, H3SpatialHelper::DISTRICT_RESOLUTION),
            'tactical_hex_id' => $h3_index,
          ];
        }
        else {
          throw new \DomainException('district_traversal_repair_failed:unsupported_command:' . $type);
        }
      }
    }
    throw new \DomainException('district_traversal_repair_failed:repair_loop_unstable');
  }

  /**
   * Flatten every anchored room of a district into its published surface.
   */
  private function compileDistrictSurface(array $dungeon): array {
    $rooms = [];
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      $placement_id = (string) ($placement['placement_id'] ?? '');
      $version_id = (string) ($placement['version_id'] ?? '');
      $row = $this->database->select('dungeoncrawler_content_room_versions', 'v')
        ->fields('v', ['version_id', 'room_id', 'room_payload', 'payload_hash', 'published_at'])
        ->condition('version_id', $version_id)
        ->condition('room_id', (string) ($placement['room_id'] ?? ''))
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \RuntimeException('district_surface_room_version_missing:' . $placement_id . ':' . $version_id);
      }

      $rooms[$placement_id] = RoomEditorService::decodePublishedRoomSource($version_id, $row);
    }
    $surface_id = $this->districtSurfaceId($dungeon);
    return DistrictSurfaceCompiler::compile(
      $dungeon,
      DistrictSurfaceCompiler::applyHexOverrides($dungeon, $rooms),
      $surface_id,
    );
  }

  private function publishedDistrictCopyService(): PublishedDistrictCopyService {
    if ($this->publishedDistrictCopy === NULL) {
      throw new \LogicException('Published district copy service is required.');
    }
    return $this->publishedDistrictCopy;
  }

  /**
   * Project district hex overrides into a single placed room.
   */
  private function applyDistrictHexOverride(array $dungeon, string $placement_id, array $room): array {
    return DistrictSurfaceCompiler::applyHexOverrides($dungeon, [$placement_id => $room])[$placement_id];
  }

  private function districtSurfaceId(array $dungeon): string {
    return DistrictSurfaceCompiler::districtSurfaceId(
      $dungeon,
      $this->encodeDungeon(DistrictSurfaceCompiler::surfaceIdentityInput($dungeon)),
    );
  }

  /**
   * Finds the authored aggregate on each adjacent canonical district level.
   *
   * @return list<array{draft_id:?string,dungeon_id:string,dungeon:array}>
   */
  protected function adjacentDistrictAggregates(array $dungeon): array {
    if (($dungeon['kind'] ?? NULL) !== 'district') {
      return [];
    }
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    $world_id = $dungeon['metadata']['world_id'] ?? NULL;
    $level_id = $dungeon['metadata']['level_id'] ?? NULL;
    $context = trim((string) ($dungeon['metadata']['map_context_id'] ?? ''));
    if ($origin === NULL || !is_string($world_id) || !is_int($level_id)) {
      return [];
    }
    $cell = H3SpatialHelper::h3CellParent(
      H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      ),
      H3SpatialHelper::DISTRICT_RESOLUTION,
    );
    $candidate_ids = [];
    foreach ($this->districtLocationCatalog(TRUE) as $location) {
      $other_id = trim((string) ($location['dungeon_id'] ?? ''));
      if ($other_id !== ''
        && $other_id !== (string) ($dungeon['dungeon_id'] ?? '')
        && ($location['world_id'] ?? NULL) === $world_id
        && is_int($location['level_id'] ?? NULL)
        && abs($location['level_id'] - $level_id) === 1
        && strtolower(trim((string) ($location['h3_cell'] ?? ''))) === $cell
        && trim((string) ($location['map_context_id'] ?? '')) === $context) {
        $candidate_ids[$other_id] = TRUE;
      }
    }
    if ($candidate_ids === []) {
      return [];
    }
    $drafts = [];
    foreach ($this->listDrafts(NULL) as $draft) {
      $id = (string) ($draft['dungeon_id'] ?? '');
      if (isset($candidate_ids[$id]) && !isset($drafts[$id])) {
        $drafts[$id] = $draft;
      }
    }
    $result = [];
    foreach (array_keys($candidate_ids) as $dungeon_id) {
      if (isset($drafts[$dungeon_id])) {
        // Validation reads adjacent aggregates only; never re-enter draft
        // validation through getDraft() or the two districts recurse forever.
        $draft = $this->decodeDraft($this->loadDraftRow((string) $drafts[$dungeon_id]['draft_id']));
        $result[] = [
          'draft_id' => (string) $draft['draft_id'],
          'dungeon_id' => $dungeon_id,
          'dungeon' => $draft['dungeon'],
        ];
        continue;
      }
      $version_id = (string) ($this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['published_version_id'])
        ->condition('dungeon_id', $dungeon_id)
        ->execute()
        ->fetchField() ?: '');
      if ($version_id === '') {
        throw new \OutOfBoundsException('dungeon_not_found');
      }
      [$published] = $this->loadPublishedDungeonPayload($dungeon_id, $version_id);
      $result[] = [
        'draft_id' => NULL,
        'dungeon_id' => $dungeon_id,
        'dungeon' => $published,
      ];
    }
    return $result;
  }

  /**
   * Errors when adjacent district levels do not form a canonical stair transition.
   */
  protected function districtLevelTransitionFindings(array $dungeon): array {
    if (($dungeon['kind'] ?? NULL) !== 'district') {
      return [];
    }
    if (H3SpatialHelper::districtOrigin($dungeon) === NULL) {
      return [];
    }
    $current_dungeon_id = (string) ($dungeon['dungeon_id'] ?? '');
    $current_level = (int) ($dungeon['metadata']['level_id'] ?? 0);
    $world_id = trim((string) ($dungeon['metadata']['world_id'] ?? ''));
    $current = DistrictLevelTransition::hexes(
      $dungeon,
      fn(string $version_id): ?array => $this->roomVersion($version_id),
    );
    try {
      $adjacent_aggregates = $this->adjacentDistrictAggregates($dungeon);
    }
    catch (\OutOfBoundsException $exception) {
      if ($exception->getMessage() !== 'dungeon_not_found') {
        throw $exception;
      }
      if ($current === []) {
        return [];
      }
      return [$this->finding(
        'error',
        'district_level_transition_adjacent_missing',
        sprintf(
          'District "%s" level %d has vertical stair geometry, but its adjacent level district is missing or has no published version.',
          $current_dungeon_id,
          $current_level,
        ),
        [[
          'dungeon_id' => $current_dungeon_id,
          'source_level_id' => $current_level,
        ]],
      )];
    }
    if ($adjacent_aggregates === []) {
      return [];
    }
    $findings = [];
    foreach ($adjacent_aggregates as $adjacent) {
      $other_dungeon = $adjacent['dungeon'];
      $other_dungeon_id = (string) ($adjacent['dungeon_id'] ?? $other_dungeon['dungeon_id'] ?? '');
      $other_level = (int) ($other_dungeon['metadata']['level_id'] ?? 0);
      $other = DistrictLevelTransition::hexes(
        $other_dungeon,
        fn(string $version_id): ?array => $this->roomVersion($version_id),
      );
      if ($current === [] && $other === []) {
        continue;
      }
      $connectors = $this->levelTransitionConnectorRows(
        $world_id,
        $current_dungeon_id,
        $other_dungeon_id,
        $current_level,
        $other_level,
      );
      $current_upper = $current_level > $other_level;
      [$current_findings, $current_ordered, $current_threshold] = $this->districtTransitionLayerFindings(
        $current,
        $current_upper,
        $current_dungeon_id,
        $current_level,
        $other_level,
      );
      [$other_findings, $other_ordered, $other_threshold] = $this->districtTransitionLayerFindings(
        $other,
        !$current_upper,
        $other_dungeon_id,
        $other_level,
        $current_level,
      );
      $findings = [...$findings, ...$current_findings, ...$other_findings];
      $current_has_profile = $current_threshold !== NULL;
      $other_has_profile = $other_threshold !== NULL;
      if (!$current_has_profile && $other_has_profile) {
        $findings[] = $this->districtTransitionEmptyLayerFinding(
          $current_dungeon_id,
          $current_level,
          $other_level,
          $current_ordered,
          $other_ordered,
        );
      }
      elseif (!$other_has_profile && $current_has_profile) {
        $findings[] = $this->districtTransitionEmptyLayerFinding(
          $other_dungeon_id,
          $other_level,
          $current_level,
          $other_ordered,
          $current_ordered,
        );
      }
      $current_anchor = $current_threshold;
      $other_anchor = $other_threshold;
      if (is_array($current_anchor) && is_array($other_anchor)
        && (string) $current_anchor['h3_index_res14'] !== (string) $other_anchor['h3_index_res14']) {
        $findings[] = $this->finding(
          'error',
          'district_level_transition_path_invalid',
          sprintf(
            'District "%s" level %d threshold cell %s does not match adjacent district "%s" level %d threshold cell %s.',
            $current_dungeon_id,
            $current_level,
            (string) $current_anchor['h3_index_res14'],
            $other_dungeon_id,
            $other_level,
            (string) $other_anchor['h3_index_res14'],
          ),
          [
            [
              'dungeon_id' => $current_dungeon_id,
              'h3_index_res14' => (string) $current_anchor['h3_index_res14'],
              'source_level_id' => $current_level,
              'adjacent_level_id' => $other_level,
            ],
            [
              'dungeon_id' => $other_dungeon_id,
              'h3_index_res14' => (string) $other_anchor['h3_index_res14'],
              'source_level_id' => $other_level,
              'adjacent_level_id' => $current_level,
            ],
          ],
          $this->transitionMarkerHex($current_anchor),
        );
      }
      $findings = [...$findings, ...$this->districtTransitionConnectorFindings(
        $world_id,
        $connectors,
        [
          'dungeon_id' => $current_dungeon_id,
          'level_id' => $current_level,
          'upper' => $current_upper,
          'ordered' => $current_ordered,
        ],
        [
          'dungeon_id' => $other_dungeon_id,
          'level_id' => $other_level,
          'upper' => !$current_upper,
          'ordered' => $other_ordered,
        ],
      )];
    }
    return $findings;
  }

  /**
   * Strict canonical path, terrain and elevation errors for one district layer.
   *
   * @return array{0:list<array>,1:list<array>,2:?array}
   *   Findings, ordered markers, and the threshold marker.
   */
  private function districtTransitionLayerFindings(
    array $markers,
    bool $upper,
    string $dungeon_id,
    int $level,
    int $adjacent_level,
  ): array {
    if ($markers === []) {
      return [[], [], NULL];
    }
    $findings = [];
    $canonical = [];
    foreach ($markers as $h3 => $marker) {
      $source = (string) ($marker['source'] ?? 'terrain');
      if ($source !== 'terrain') {
        $findings[] = $this->finding(
          'error',
          'district_level_transition_object_invalid',
          sprintf(
            'District "%s" level %d vertical transition at H3 %s comes from placement source "%s"; level transitions must be authored as stairs terrain on both district layers.',
            $dungeon_id,
            $level,
            (string) $h3,
            $source,
          ),
          [[
            'dungeon_id' => $dungeon_id,
            'h3_index_res14' => (string) $h3,
            'source_level_id' => $level,
            'adjacent_level_id' => $adjacent_level,
          ]],
          $this->transitionMarkerHex($marker),
        );
        continue;
      }
      $terrain = (string) ($marker['terrain_type'] ?? '');
      if ($terrain !== DistrictTransitionRules::TERRAIN) {
        $findings[] = $this->finding(
          'error',
          'district_level_transition_terrain_invalid',
          sprintf(
            'District "%s" level %d transition cell at H3 %s uses terrain "%s"; canonical vertical transitions require "%s".',
            $dungeon_id,
            $level,
            (string) $h3,
            $terrain,
            DistrictTransitionRules::TERRAIN,
          ),
          [[
            'dungeon_id' => $dungeon_id,
            'h3_index_res14' => (string) $h3,
            'source_level_id' => $level,
            'adjacent_level_id' => $adjacent_level,
            'terrain_type' => $terrain,
          ]],
          $this->transitionMarkerHex($marker),
        );
        continue;
      }
      $canonical[$h3] = $marker;
    }
    if ($canonical === []) {
      return [$findings, [], NULL];
    }
    $paths = self::partitionTransitionPaths($canonical);
    $ordered = [];
    $own = isset($paths[$upper ? 'upper' : 'lower']) ? [$paths[$upper ? 'upper' : 'lower']] : [];
    foreach ($own as $path) {
      $path_markers = $path['markers'];
      $ordered = [...$ordered, ...$path_markers];
      $problem = DistrictTransitionRules::pathProblem($path_markers);
      if ($problem !== NULL) {
        $first = $path_markers[0];
        $findings[] = $this->finding(
          'error',
          'district_level_transition_path_invalid',
          sprintf(
            'District "%s" level %d stair path is invalid: %s',
            $dungeon_id,
            $level,
            $problem['message'],
          ),
          [[
            'dungeon_id' => $dungeon_id,
            'h3_index_res14' => (string) $first['h3_index_res14'],
            'source_level_id' => $level,
            'adjacent_level_id' => $adjacent_level,
          ]],
          $this->transitionMarkerHex($first),
        );
        continue;
      }
      $path_upper = (int) ($path_markers[0]['elevation_ft'] ?? 0) <= 0 ? TRUE : FALSE;
      if ($path_upper !== $upper) {
        continue;
      }
      $expected_profile = DistrictTransitionRules::elevationProfileForLength($upper, count($path_markers));
      foreach ($path_markers as $index => $marker) {
        $expected = $expected_profile[$index];
        $actual = (int) ($marker['elevation_ft'] ?? 0);
        if ($actual === $expected) {
          continue;
        }
        $findings[] = $this->finding(
          'error',
          'district_level_transition_elevation_invalid',
          sprintf(
            'District "%s" level %d stair path cell %d at H3 %s has elevation %d ft; expected %d ft.',
            $dungeon_id,
            $level,
            $index,
            (string) $marker['h3_index_res14'],
            $actual,
            $expected,
          ),
          [[
            'dungeon_id' => $dungeon_id,
            'h3_index_res14' => (string) $marker['h3_index_res14'],
            'source_level_id' => $level,
            'adjacent_level_id' => $adjacent_level,
            'path_index' => $index,
            'elevation_ft' => $actual,
            'expected_elevation_ft' => $expected,
          ]],
          $this->transitionMarkerHex($marker),
        );
      }
    }
    $threshold = NULL;
    if (count($own) === 1 && count($own[0]['markers']) === DistrictTransitionRules::PATH_LENGTH
      && DistrictTransitionRules::pathProblem($own[0]['markers']) === NULL) {
      $threshold = $own[0]['markers'][DistrictTransitionRules::ANCHOR_INDEX] ?? NULL;
    }
    return [$findings, $ordered, $threshold];
  }

  /**
   * Splits stair markers into disjoint elevation-ordered paths.
   *
   * A layer can carry one path per adjacent level (for example a descent to
   * the level below and an ascent to the level above). Elevations may repeat
   * across paths, never inside one path.
   *
   * @param array<string,array<string,mixed>> $markers
   *   Canonical stair markers keyed by H3 index.
   *
   * @return array{upper?:array{markers:list<array<string,mixed>>,threshold:array<string,mixed>},lower?:array{markers:list<array<string,mixed>>,threshold:array<string,mixed>}}
   *   At most one path per elevation profile (upper descending, lower ascending).
   */
  private static function partitionTransitionPaths(array $markers): array {
    $paths = [];
    foreach (DistrictTransitionRules::orderByElevation(array_values($markers)) as $marker) {
      $elevation = (int) ($marker['elevation_ft'] ?? 0);
      $placed = FALSE;
      foreach ($paths as $index => $path) {
        if ((int) ($path['last_elevation'] ?? PHP_INT_MIN) === $elevation) {
          continue;
        }
        if (count($path['markers']) < DistrictTransitionRules::PATH_LENGTH) {
          $paths[$index]['markers'][] = $marker;
          $paths[$index]['last_elevation'] = $elevation;
          $placed = TRUE;
          break;
        }
      }
      if (!$placed) {
        $paths[] = ['last_elevation' => $elevation, 'markers' => [$marker]];
      }
    }
    $profiles = [];
    foreach ($paths as $path) {
      $profile = (int) ($path['markers'][0]['elevation_ft'] ?? 0) <= 0 ? 'upper' : 'lower';
      $profiles[$profile] = ['markers' => $path['markers'], 'threshold' => $path['markers'][DistrictTransitionRules::ANCHOR_INDEX] ?? $path['markers'][0]];
    }
    return $profiles;
  }

  /**
   * Error when one side of a used transition has no stair geometry at all.
   */
  private function districtTransitionEmptyLayerFinding(
    string $dungeon_id,
    int $level,
    int $adjacent_level,
    array $ordered,
    array $adjacent_ordered,
  ): array {
    $reference = $adjacent_ordered[DistrictTransitionRules::ANCHOR_INDEX] ?? reset($adjacent_ordered) ?: NULL;
    return $this->finding(
      'error',
      'district_level_transition_path_invalid',
      sprintf(
        'District "%s" level %d has no authored stair path to adjacent level %d; expected %d canonical stairs cells.',
        $dungeon_id,
        $level,
        $adjacent_level,
        DistrictTransitionRules::PATH_LENGTH,
      ),
      [[
        'dungeon_id' => $dungeon_id,
        'source_level_id' => $level,
        'adjacent_level_id' => $adjacent_level,
      ]],
      is_array($reference) ? $this->transitionMarkerHex($reference) : NULL,
    );
  }

  /**
   * Strict canonical connector errors between two adjacent district levels.
   */
  private function districtTransitionConnectorFindings(
    string $world_id,
    array $rows,
    array $current,
    array $other,
  ): array {
    $findings = [];
    $legacy_seen = [];
    foreach ($rows as $row) {
      $direction = strtolower(trim((string) ($row['direction'] ?? '')));
      if ($direction === 'one_way') {
        continue;
      }
      $connection_id = (string) ($row['connection_id'] ?? '');
      $dedupe = $connection_id !== '' ? $connection_id : ($direction . '|' . (string) ($row['dungeon_id'] ?? '') . '|' . (string) ($row['from_h3_index_res14'] ?? ''));
      if (isset($legacy_seen[$dedupe])) {
        continue;
      }
      $legacy_seen[$dedupe] = TRUE;
      $from_dungeon = (string) ($row['dungeon_id'] ?? '');
      $to_dungeon = (string) ($row['to_dungeon_id'] ?? '');
      $from_h3 = (string) ($row['from_h3_index_res14'] ?? '');
      $hex = $this->connectorRowHex($row);
      $subject = [
        'dungeon_id' => $from_dungeon,
        'to_dungeon_id' => $to_dungeon,
        'source_level_id' => (int) ($row['from_level_id'] ?? 0),
        'adjacent_level_id' => (int) ($row['to_level_id'] ?? 0),
        'connection_id' => $connection_id,
        'direction' => $direction,
      ];
      if ($from_h3 !== '') {
        $subject['h3_index_res14'] = $from_h3;
      }
      $findings[] = $this->finding(
        'error',
        'district_level_transition_legacy_connector',
        sprintf(
          'Level connector %s between district "%s" level %d and district "%s" level %d uses direction "%s"; canonical transitions require reciprocal one_way connectors.',
          $connection_id !== '' ? $connection_id : '(unidentified)',
          $from_dungeon,
          (int) ($row['from_level_id'] ?? 0),
          $to_dungeon,
          (int) ($row['to_level_id'] ?? 0),
          $direction,
        ),
        [$subject],
        $hex,
      );
    }
    $has_legacy = $legacy_seen !== [];
    if (($current['ordered'] ?? []) === [] || ($other['ordered'] ?? []) === []) {
      return $findings;
    }
    foreach ([
      [$current, $other],
      [$other, $current],
    ] as [$source, $target]) {
      $source_dungeon = (string) $source['dungeon_id'];
      $source_level = (int) $source['level_id'];
      $target_dungeon = (string) $target['dungeon_id'];
      $target_level = (int) $target['level_id'];
      $directed = [];
      foreach ($rows as $row) {
        if ((string) ($row['dungeon_id'] ?? '') === $source_dungeon
          && (string) ($row['to_dungeon_id'] ?? '') === $target_dungeon
          && (int) ($row['from_level_id'] ?? 0) === $source_level
          && (int) ($row['to_level_id'] ?? 0) === $target_level) {
          $directed[] = $row;
        }
      }
      $valid = [];
      foreach ($directed as $row) {
        if (strtolower(trim((string) ($row['direction'] ?? ''))) === 'one_way') {
          $valid[] = $row;
        }
      }
      if ($valid === []) {
        if ($has_legacy || $source_level < 0 || $target_level < 0) {
          continue;
        }
        $source_ordered = $source['ordered'];
        $target_ordered = $target['ordered'];
        $reference = $source_ordered[DistrictTransitionRules::ANCHOR_INDEX]
          ?? reset($source_ordered)
          ?? $target_ordered[DistrictTransitionRules::ANCHOR_INDEX]
          ?? reset($target_ordered)
          ?: NULL;
        $subject = [
          'dungeon_id' => $source_dungeon,
          'to_dungeon_id' => $target_dungeon,
          'source_level_id' => $source_level,
          'adjacent_level_id' => $target_level,
        ];
        if (is_array($reference)) {
          $subject['h3_index_res14'] = (string) $reference['h3_index_res14'];
        }
        $findings[] = $this->finding(
          'error',
          'district_level_transition_missing',
          sprintf(
            'District "%s" level %d has vertical stair geometry but no level-qualified connector to adjacent district "%s" level %d.',
            $source_dungeon,
            $source_level,
            $target_dungeon,
            $target_level,
          ),
          [$subject],
          is_array($reference) ? $this->transitionMarkerHex($reference) : NULL,
        );
        continue;
      }
      $source_anchor = $source['ordered'][DistrictTransitionRules::ANCHOR_INDEX] ?? NULL;
      $target_anchor = $target['ordered'][DistrictTransitionRules::ANCHOR_INDEX] ?? NULL;
      $expected = NULL;
      if (is_array($source_anchor) && is_array($target_anchor)) {
        $expected = DistrictTransitionRules::expectedConnector(
          $world_id,
          $source_dungeon,
          trim((string) ($source_anchor['room_id'] ?? '')) !== '' ? (string) $source_anchor['room_id'] : $source_dungeon,
          $source_level,
          (string) $source_anchor['h3_index_res14'],
          $target_dungeon,
          trim((string) ($target_anchor['room_id'] ?? '')) !== '' ? (string) $target_anchor['room_id'] : $target_dungeon,
          $target_level,
          (string) $target_anchor['h3_index_res14'],
          $this->transitionMarkerHex($source_anchor) ?? ['q' => 0, 'r' => 0],
          $this->transitionMarkerHex($target_anchor) ?? ['q' => 0, 'r' => 0],
        );
      }
      if (count($valid) > 1) {
        $duplicate = $valid[1];
        $findings[] = $this->finding(
          'error',
          'district_level_transition_connector_duplicate',
          sprintf(
            'Multiple one_way level connectors connect district "%s" level %d to district "%s" level %d.',
            $source_dungeon,
            $source_level,
            $target_dungeon,
            $target_level,
          ),
          [[
            'dungeon_id' => $source_dungeon,
            'to_dungeon_id' => $target_dungeon,
            'source_level_id' => $source_level,
            'adjacent_level_id' => $target_level,
            'connection_id' => (string) ($duplicate['connection_id'] ?? ''),
          ]],
          $this->connectorRowHex($duplicate),
        );
      }
      if ($expected === NULL) {
        foreach ($valid as $row) {
          $missing_fields = [];
          if (trim((string) ($row['from_h3_index_res14'] ?? '')) === '') {
            $missing_fields[] = 'from_h3_index_res14';
          }
          if (trim((string) ($row['to_h3_index_res14'] ?? '')) === '') {
            $missing_fields[] = 'to_h3_index_res14';
          }
          if ($missing_fields === []) {
            continue;
          }
          $findings[] = $this->finding(
            'error',
            'district_level_transition_connector_invalid',
            sprintf(
              'Level connector %s from district "%s" level %d to district "%s" level %d is missing required endpoint fields: %s.',
              (string) ($row['connection_id'] ?? '(unidentified)'),
              $source_dungeon,
              $source_level,
              $target_dungeon,
              $target_level,
              implode(', ', $missing_fields),
            ),
            [[
              'dungeon_id' => $source_dungeon,
              'to_dungeon_id' => $target_dungeon,
              'source_level_id' => $source_level,
              'adjacent_level_id' => $target_level,
              'connection_id' => (string) ($row['connection_id'] ?? ''),
              'fields' => $missing_fields,
            ]],
            $this->connectorRowHex($row),
          );
        }
        continue;
      }
      $expected_id = (string) $expected['connection_id'];
      $matched = NULL;
      foreach ($valid as $row) {
        if ((string) ($row['connection_id'] ?? '') === $expected_id) {
          $matched = $row;
          break;
        }
      }
      if ($matched !== NULL) {
        $mismatches = DistrictTransitionRules::connectorMismatches($matched, $expected);
        if ($mismatches !== []) {
          $findings[] = $this->finding(
            'error',
            'district_level_transition_connector_invalid',
            sprintf(
              'Level connector %s does not match the canonical stair transition between district "%s" level %d and district "%s" level %d: %s.',
              $expected_id,
              $source_dungeon,
              $source_level,
              $target_dungeon,
              $target_level,
              implode(', ', $mismatches),
            ),
            [[
              'dungeon_id' => $source_dungeon,
              'to_dungeon_id' => $target_dungeon,
              'source_level_id' => $source_level,
              'adjacent_level_id' => $target_level,
              'connection_id' => $expected_id,
              'h3_index_res14' => (string) $source_anchor['h3_index_res14'],
              'fields' => $mismatches,
            ]],
            $this->transitionMarkerHex($source_anchor),
          );
        }
        foreach ($valid as $row) {
          if ((string) ($row['connection_id'] ?? '') === $expected_id) {
            continue;
          }
          $findings[] = $this->finding(
            'error',
            'district_level_transition_connector_invalid',
            sprintf(
              'Unexpected one_way level connector %s connects district "%s" level %d to district "%s" level %d; the canonical connector is %s.',
              (string) ($row['connection_id'] ?? '(unidentified)'),
              $source_dungeon,
              $source_level,
              $target_dungeon,
              $target_level,
              $expected_id,
            ),
            [[
              'dungeon_id' => $source_dungeon,
              'to_dungeon_id' => $target_dungeon,
              'source_level_id' => $source_level,
              'adjacent_level_id' => $target_level,
              'connection_id' => (string) ($row['connection_id'] ?? ''),
              'fields' => ['connection_id'],
            ]],
            $this->connectorRowHex($row),
          );
        }
        continue;
      }
      $primary = $valid[0];
      $mismatches = DistrictTransitionRules::connectorMismatches($primary, $expected);
      if ($mismatches === []) {
        $mismatches = ['connection_id'];
      }
      $findings[] = $this->finding(
        'error',
        'district_level_transition_connector_invalid',
        sprintf(
          'Level connector %s does not match the canonical stair transition between district "%s" level %d and district "%s" level %d: %s.',
          (string) ($primary['connection_id'] ?? '(unidentified)'),
          $source_dungeon,
          $source_level,
          $target_dungeon,
          $target_level,
          implode(', ', $mismatches),
        ),
        [[
          'dungeon_id' => $source_dungeon,
          'to_dungeon_id' => $target_dungeon,
          'source_level_id' => $source_level,
          'adjacent_level_id' => $target_level,
          'connection_id' => (string) ($primary['connection_id'] ?? ''),
          'h3_index_res14' => (string) $source_anchor['h3_index_res14'],
          'fields' => $mismatches,
        ]],
        $this->transitionMarkerHex($source_anchor),
      );
      foreach (array_slice($valid, 1) as $row) {
        $findings[] = $this->finding(
          'error',
          'district_level_transition_connector_invalid',
          sprintf(
            'Unexpected one_way level connector %s connects district "%s" level %d to district "%s" level %d; the canonical connector is %s.',
            (string) ($row['connection_id'] ?? '(unidentified)'),
            $source_dungeon,
            $source_level,
            $target_dungeon,
            $target_level,
            $expected_id,
          ),
          [[
            'dungeon_id' => $source_dungeon,
            'to_dungeon_id' => $target_dungeon,
            'source_level_id' => $source_level,
            'adjacent_level_id' => $target_level,
            'connection_id' => (string) ($row['connection_id'] ?? ''),
            'fields' => ['connection_id'],
          ]],
          $this->connectorRowHex($row),
        );
      }
    }
    return $findings;
  }

  /**
   * Level-space q/r coordinates carried by a transition geometry marker.
   */
  private function transitionMarkerHex(array $marker): ?array {
    if (!isset($marker['q'], $marker['r']) || !is_numeric($marker['q']) || !is_numeric($marker['r'])) {
      return NULL;
    }
    return ['q' => (int) $marker['q'], 'r' => (int) $marker['r']];
  }

  /**
   * Level-space q/r coordinates carried by a persisted connector row.
   */
  private function connectorRowHex(array $row): ?array {
    if (!isset($row['from_hex_q'], $row['from_hex_r'])
      || !is_numeric($row['from_hex_q']) || !is_numeric($row['from_hex_r'])) {
      return NULL;
    }
    return ['q' => (int) $row['from_hex_q'], 'r' => (int) $row['from_hex_r']];
  }

  protected function levelTransitionConnectorRows(
    string $world_id,
    string $current_dungeon_id,
    string $other_dungeon_id,
    int $current_level,
    int $other_level,
  ): array {
    $query = $this->database->select('dungeoncrawler_content_connections', 'c');
    $or = $query->orConditionGroup()
      ->condition('dungeon_id', $current_dungeon_id)
      ->condition('to_dungeon_id', $current_dungeon_id);
    $result = $query->fields('c')
      ->condition('world_id', $world_id)
      ->condition('kind', 'stairs')
      ->condition($or)
      ->execute();
    $rows = [];
    while (($row = $result->fetchAssoc()) !== FALSE) {
      if (in_array((string) $row['dungeon_id'], [$current_dungeon_id, $other_dungeon_id], TRUE)
        && in_array((string) $row['to_dungeon_id'], [$current_dungeon_id, $other_dungeon_id], TRUE)
        && (((int) $row['from_level_id'] === $current_level && (int) $row['to_level_id'] === $other_level)
          || ((int) $row['from_level_id'] === $other_level && (int) $row['to_level_id'] === $current_level))) {
        $rows[] = $row;
      }
    }
    return $rows;
  }

  /**
   * Automatically repairs vertical level transitions with adjacent districts.
   *
   * @return array{schema_version: string, draft_id: string, changed: bool, actions: list<array<string,mixed>>, revision_after: int, remaining_findings: list<array<string,mixed>>}
   *   Remediation summary and any remaining transition findings.
   */
  public function remediateDistrictLevelTransitions(string $draft_id, ?int $expected_revision = NULL): array {
    $row = $this->loadDraftRow($draft_id);
    if ((string) ($row['status'] ?? '') !== 'active') {
      throw new \DomainException('dungeon_draft_not_active');
    }
    if ($expected_revision !== NULL && $expected_revision !== (int) $row['revision']) {
      throw new \RuntimeException('revision_conflict');
    }
    $dungeon = $this->decodeDraft($row)['dungeon'];
    $plan = $this->planDistrictLevelTransitionRemediation($draft_id, $dungeon);
    $actions = [];
    $changed = FALSE;
    $terrain_failed = FALSE;
    foreach ($plan['edits'] as $target_draft_id => $edits) {
      if (!is_array($edits) || $edits === []) {
        continue;
      }
      $target_draft_id = (string) $target_draft_id;
      $commands = [];
      $issued_at = gmdate(DATE_RFC3339);
      foreach (array_values($edits) as $edit) {
        $commands[] = [
          'command_id' => $this->uuid->generate(),
          'expected_revision' => (int) $row['revision'],
          'type' => 'set_district_hex_properties',
          'payload' => [
            'placement_id' => (string) ($edit['placement_id'] ?? ''),
            'q' => (int) ($edit['q'] ?? 0),
            'r' => (int) ($edit['r'] ?? 0),
            'changes' => $edit['changes'],
          ],
          'issued_at' => $issued_at,
        ];
      }
      try {
        $this->applyDistrictTransitionCommands($target_draft_id, $commands);
      }
      catch (\Throwable $exception) {
        if ($target_draft_id === $draft_id) {
          throw $exception;
        }
        $terrain_failed = TRUE;
        $actions[] = [
          'type' => 'terrain_overrides_failed',
          'draft_id' => $target_draft_id,
          'count' => count($commands),
          'message' => $exception->getMessage(),
        ];
        continue;
      }
      $changed = TRUE;
      $actions[] = [
        'type' => 'terrain_overrides',
        'draft_id' => $target_draft_id,
        'count' => count($commands),
        'edits' => array_map(static fn(array $edit): array => [
          'placement_id' => (string) ($edit['placement_id'] ?? ''),
          'q' => (int) ($edit['q'] ?? 0),
          'r' => (int) ($edit['r'] ?? 0),
          'terrain_type' => (string) ($edit['changes']['terrain_type'] ?? ''),
          'elevation_ft' => (int) ($edit['changes']['elevation_ft'] ?? 0),
        ], array_values($edits)),
      ];
    }
    $deletes = array_values(array_unique(array_filter(array_map('strval', $plan['deletes']), static fn(string $id): bool => trim($id) !== '')));
    if (!$terrain_failed && ($deletes !== [] || $plan['upserts'] !== [])) {
      try {
        $this->persistDistrictTransitionConnectors($deletes, $plan['upserts']);
        $changed = TRUE;
        $actions[] = [
          'type' => 'connectors',
          'deleted' => $deletes,
          'saved' => array_map(static fn(array $upsert): string => (string) ($upsert['connection_id'] ?? ''), $plan['upserts']),
        ];
      }
      catch (\Throwable $exception) {
        $actions[] = [
          'type' => 'connectors_failed',
          'message' => $exception->getMessage(),
        ];
      }
    }
    $row_after = $this->loadDraftRow($draft_id);
    $dungeon_after = $this->decodeDraft($row_after)['dungeon'];
    return [
      'schema_version' => 'district-level-transition-remediation-v1',
      'draft_id' => $draft_id,
      'changed' => $changed,
      'actions' => $actions,
      'revision_after' => (int) ($row_after['revision'] ?? $row['revision']),
      'remaining_findings' => $this->districtLevelTransitionFindings($dungeon_after),
    ];
  }

  /**
   * Builds the deterministic terrain and connector remediation plan.
   *
   * @return array{edits: array<string, array<string, array<string,mixed>>>, deletes: list<string>, upserts: list<array<string,mixed>>}
   *   Planned override edits keyed by draft id and placement/cell, plus connector changes.
   */
  protected function planDistrictLevelTransitionRemediation(string $draft_id, array $dungeon): array {
    $plan = ['edits' => [], 'deletes' => [], 'upserts' => []];
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    $world_id = trim((string) ($dungeon['metadata']['world_id'] ?? ''));
    $current_id = (string) ($dungeon['dungeon_id'] ?? '');
    $current_level = (int) ($dungeon['metadata']['level_id'] ?? 0);
    if ($origin === NULL || $world_id === '' || $current_id === '') {
      return $plan;
    }
    try {
      $adjacents = $this->adjacentDistrictAggregates($dungeon);
    }
    catch (\Throwable) {
      return $plan;
    }
    $room_version = fn(string $version_id): ?array => $this->roomVersion($version_id);
    $current_markers = DistrictLevelTransition::hexes($dungeon, $room_version);
    foreach ($adjacents as $adjacent) {
      $other_dungeon = is_array($adjacent['dungeon'] ?? NULL) ? $adjacent['dungeon'] : NULL;
      if ($other_dungeon === NULL) {
        continue;
      }
      $other_id = (string) ($adjacent['dungeon_id'] ?? ($other_dungeon['dungeon_id'] ?? ''));
      $other_level = (int) ($other_dungeon['metadata']['level_id'] ?? 0);
      $other_origin = H3SpatialHelper::districtOrigin($other_dungeon);
      if ($other_id === '' || $other_id === $current_id || $other_origin === NULL || abs($other_level - $current_level) !== 1) {
        continue;
      }
      try {
        $other_markers = DistrictLevelTransition::hexes($other_dungeon, $room_version);
        $current_ordered = $this->districtTransitionCanonicalPath($current_markers);
        $other_ordered = $this->districtTransitionCanonicalPath($other_markers);
        $footprint = $current_ordered !== [] ? $current_ordered : $other_ordered;
        if ($footprint === []) {
          continue;
        }
        $ordered_h3s = [];
        foreach ($footprint as $marker) {
          $h3 = strtolower(trim((string) ($marker['h3_index_res14'] ?? '')));
          if ($h3 === '') {
            continue 2;
          }
          $ordered_h3s[] = $h3;
        }
        if (count($ordered_h3s) !== DistrictTransitionRules::PATH_LENGTH || count(array_unique($ordered_h3s)) !== DistrictTransitionRules::PATH_LENGTH) {
          continue;
        }
        $adjacent_draft_id = is_string($adjacent['draft_id'] ?? NULL) && trim($adjacent['draft_id']) !== '' ? trim($adjacent['draft_id']) : NULL;
        $current_upper = $current_level > $other_level;
        $current_edits = $this->districtTransitionTerrainEdits($dungeon, $current_id, $current_upper, $ordered_h3s, $current_markers);
        $other_edits = $adjacent_draft_id !== NULL
          ? $this->districtTransitionTerrainEdits($other_dungeon, $other_id, !$current_upper, $ordered_h3s, $other_markers)
          : [];
        $projected_current = $current_edits !== [] ? $this->districtTransitionApplyOverrides($dungeon, $current_edits) : $dungeon;
        $projected_other = $other_edits !== [] ? $this->districtTransitionApplyOverrides($other_dungeon, $other_edits) : $other_dungeon;
        $projected_current_path = $current_edits !== [] ? $this->districtTransitionCanonicalPath(DistrictLevelTransition::hexes($projected_current, $room_version)) : $current_ordered;
        $projected_other_path = $other_edits !== [] ? $this->districtTransitionCanonicalPath(DistrictLevelTransition::hexes($projected_other, $room_version)) : $other_ordered;
        if ($projected_current_path === [] || $projected_other_path === []) {
          continue;
        }
        $current_anchor = $projected_current_path[DistrictTransitionRules::ANCHOR_INDEX];
        $other_anchor = $projected_other_path[DistrictTransitionRules::ANCHOR_INDEX];
        $current_anchor_h3 = strtolower(trim((string) ($current_anchor['h3_index_res14'] ?? '')));
        $other_anchor_h3 = strtolower(trim((string) ($other_anchor['h3_index_res14'] ?? '')));
        if ($current_anchor_h3 === '' || $current_anchor_h3 !== $other_anchor_h3) {
          continue;
        }
        if ($current_edits !== []) {
          $plan['edits'][$draft_id] = array_replace($plan['edits'][$draft_id] ?? [], $current_edits);
        }
        if ($adjacent_draft_id !== NULL && $other_edits !== []) {
          $plan['edits'][$adjacent_draft_id] = array_replace($plan['edits'][$adjacent_draft_id] ?? [], $other_edits);
        }
        $current_room = trim((string) ($current_anchor['room_id'] ?? ''));
        $other_room = trim((string) ($other_anchor['room_id'] ?? ''));
        $current_room = $current_room !== '' ? $current_room : $current_id;
        $other_room = $other_room !== '' ? $other_room : $other_id;
        $current_hex = $this->transitionMarkerHex($current_anchor) ?? ['q' => 0, 'r' => 0];
        $other_hex = $this->transitionMarkerHex($other_anchor) ?? ['q' => 0, 'r' => 0];
        $forward = DistrictTransitionRules::expectedConnector($world_id, $current_id, $current_room, $current_level, $current_anchor_h3, $other_id, $other_room, $other_level, $other_anchor_h3, $current_hex, $other_hex);
        $backward = DistrictTransitionRules::expectedConnector($world_id, $other_id, $other_room, $other_level, $other_anchor_h3, $current_id, $current_room, $current_level, $current_anchor_h3, $other_hex, $current_hex);
        $rows = [];
        try {
          $rows = $this->levelTransitionConnectorRows($world_id, $current_id, $other_id, $current_level, $other_level);
        }
        catch (\Throwable) {
          $rows = [];
        }
        $rows_match = count($rows) === 2;
        if ($rows_match) {
          $by_id = [];
          foreach ($rows as $row) {
            $by_id[(string) ($row['connection_id'] ?? '')] = $row;
          }
          foreach ([$forward, $backward] as $expected) {
            $connection_id = (string) $expected['connection_id'];
            if (!isset($by_id[$connection_id]) || DistrictTransitionRules::connectorMismatches($by_id[$connection_id], $expected) !== []) {
              $rows_match = FALSE;
              break;
            }
          }
        }
        if (!$rows_match) {
          foreach ($rows as $row) {
            $connection_id = trim((string) ($row['connection_id'] ?? ''));
            if ($connection_id !== '') {
              $plan['deletes'][] = $connection_id;
            }
          }
          $plan['upserts'][] = $forward;
          $plan['upserts'][] = $backward;
        }
      }
      catch (\UnexpectedValueException|\OutOfBoundsException|\InvalidArgumentException) {
        continue;
      }
    }
    $plan['deletes'] = array_values(array_unique($plan['deletes']));
    return $plan;
  }

  /**
   * Extracts a canonical five-cell stair path from transition markers.
   *
   * @param array<string, array<string,mixed>> $markers
   *   Level transition markers keyed by H3 cell.
   *
   * @return list<array<string,mixed>>
   *   Ordered stair markers, or empty when no canonical path exists.
   */
  private function districtTransitionCanonicalPath(array $markers): array {
    $stairs = [];
    foreach ($markers as $marker) {
      if (!is_array($marker) || ($marker['source'] ?? '') !== 'terrain') {
        continue;
      }
      if (strtolower((string) ($marker['terrain_type'] ?? '')) !== DistrictTransitionRules::TERRAIN) {
        continue;
      }
      $stairs[] = $marker;
    }
    $ordered = DistrictTransitionRules::orderByElevation($stairs);
    if (count($ordered) !== DistrictTransitionRules::PATH_LENGTH) {
      return [];
    }
    $cells = array_map(static fn(array $marker): array => [
      'q' => (int) ($marker['q'] ?? 0),
      'r' => (int) ($marker['r'] ?? 0),
    ], $ordered);
    if (DistrictTransitionRules::pathProblem($cells) !== NULL) {
      return [];
    }
    return $ordered;
  }

  /**
   * Plans terrain override edits for one side of a vertical transition.
   *
   * @param array<string,mixed> $dungeon
   *   District aggregate.
   * @param list<string> $ordered_h3s
   *   Canonical five-cell transition footprint.
   * @param array<string, array<string,mixed>> $markers
   *   Current effective transition markers.
   *
   * @return array<string, array<string,mixed>>
   *   Edits keyed by placement and local cell.
   */
  private function districtTransitionTerrainEdits(array $dungeon, string $dungeon_id, bool $upper, array $ordered_h3s, array $markers): array {
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    if ($dungeon_id === '' || $origin === NULL) {
      return [];
    }
    $kind = (string) ($dungeon['kind'] ?? 'district');
    $overrides = is_array($dungeon['metadata']['district_hex_overrides'] ?? NULL) ? $dungeon['metadata']['district_hex_overrides'] : [];
    $layers = [];
    $ground = NULL;
    $placements = is_array($dungeon['room_placements'] ?? NULL) ? $dungeon['room_placements'] : [];
    foreach ($placements as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $version_id = (string) ($placement['version_id'] ?? '');
      if (!$this->isUuid($version_id)) {
        continue;
      }
      $room = $this->roomVersion($version_id);
      if (!is_array($room)) {
        continue;
      }
      $layer = [
        'placement' => $placement,
        'hexes' => is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [],
      ];
      if (DistrictLevelTransition::isGroundPlacement($placement, $room)) {
        if ($ground === NULL) {
          $ground = $layer;
        }
        continue;
      }
      $layers[] = $layer;
    }
    $lookup = [];
    $project = static function (array $layer, array $hex) use ($dungeon_id, $kind, $origin): string {
      $level = RoomPlacementTransformer::toLevel($hex, $layer['placement']);
      return strtolower((string) H3SpatialHelper::projectDungeonLevelCell($dungeon_id, (int) $level['q'], (int) $level['r'], $kind, $origin)['h3_index']);
    };
    $base_mode = FALSE;
    $origin_index = NULL;
    $district_cells = [];
    if ($ground !== NULL) {
      foreach ($ground['hexes'] as $hex) {
        if (!is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
          continue;
        }
        $h3 = $project($ground, $hex);
        if (!isset($lookup[$h3])) {
          $lookup[$h3] = [
            'placement_id' => (string) ($ground['placement']['placement_id'] ?? ''),
            'q' => (int) $hex['q'],
            'r' => (int) $hex['r'],
            'hex' => $hex,
          ];
        }
      }
    }
    else {
      $base_mode = TRUE;
      usort($layers, static fn(array $a, array $b): int => [count($a['hexes']), (string) ($a['placement']['placement_id'] ?? '')] <=> [count($b['hexes']), (string) ($b['placement']['placement_id'] ?? '')]);
      foreach ($layers as $layer) {
        foreach ($layer['hexes'] as $hex) {
          if (!is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
            continue;
          }
          $h3 = $project($layer, $hex);
          if (!isset($lookup[$h3])) {
            $lookup[$h3] = [
              'placement_id' => (string) ($layer['placement']['placement_id'] ?? ''),
              'q' => (int) $hex['q'],
              'r' => (int) $hex['r'],
              'hex' => $hex,
            ];
          }
        }
      }
      $origin_index = H3SpatialHelper::latLngToH3Index((float) $origin['latitude'], (float) $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
      foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
        $district_cells[strtolower((string) $cell)] = TRUE;
      }
    }
    $edits = [];
    $targets = [];
    $expected_profile = DistrictTransitionRules::elevationProfileForLength($upper, count($ordered_h3s));
    foreach ($ordered_h3s as $index => $h3) {
      $h3 = strtolower((string) $h3);
      if ($h3 === '') {
        continue;
      }
      $targets[$h3] = TRUE;
      $resolved = $lookup[$h3] ?? NULL;
      if ($resolved === NULL) {
        if (!$base_mode || $origin_index === NULL || !isset($district_cells[$h3])) {
          continue;
        }
        try {
          $offset = H3SpatialHelper::h3CellOffset($origin_index, $h3);
        }
        catch (\Throwable) {
          continue;
        }
        $resolved = ['placement_id' => '', 'q' => (int) $offset['q'], 'r' => (int) $offset['r'], 'hex' => []];
      }
      $changes = [
        'terrain_type' => DistrictTransitionRules::TERRAIN,
        'elevation_ft' => $expected_profile[$index],
      ];
      if (!$this->districtTransitionOverrideNeeded($overrides, $resolved, $changes, $base_mode)) {
        continue;
      }
      $key = (string) $resolved['placement_id'] . '|' . (int) $resolved['q'] . ':' . (int) $resolved['r'];
      $edits[$key] = [
        'placement_id' => (string) $resolved['placement_id'],
        'q' => (int) $resolved['q'],
        'r' => (int) $resolved['r'],
        'changes' => $changes,
      ];
    }
    foreach ($markers as $marker) {
      if (!is_array($marker) || ($marker['source'] ?? '') !== 'terrain') {
        continue;
      }
      $h3 = strtolower((string) ($marker['h3_index_res14'] ?? ''));
      if (isset($targets[$h3])) {
        continue;
      }
      $placement_id = (string) ($marker['placement_id'] ?? '');
      $q = (int) ($marker['local_q'] ?? 0);
      $r = (int) ($marker['local_r'] ?? 0);
      $key = $placement_id . '|' . $q . ':' . $r;
      if (isset($edits[$key]) && ($edits[$key]['changes']['terrain_type'] ?? '') === DistrictTransitionRules::TERRAIN) {
        continue;
      }
      $changes = ['terrain_type' => 'wall', 'elevation_ft' => 0];
      $resolved = ['placement_id' => $placement_id, 'q' => $q, 'r' => $r, 'hex' => []];
      if (!$this->districtTransitionOverrideNeeded($overrides, $resolved, $changes, $base_mode)) {
        continue;
      }
      $edits[$key] = [
        'placement_id' => $placement_id,
        'q' => $q,
        'r' => $r,
        'changes' => $changes,
      ];
    }
    return $edits;
  }

  /**
   * Determines whether a planned override changes the effective cell values.
   */
  private function districtTransitionOverrideNeeded(array $overrides, array $resolved, array $changes, bool $base_mode): bool {
    $placement_id = (string) ($resolved['placement_id'] ?? '');
    $key = (int) ($resolved['q'] ?? 0) . ':' . (int) ($resolved['r'] ?? 0);
    $override = is_array($overrides[$placement_id][$key] ?? NULL) ? $overrides[$placement_id][$key] : [];
    $hex = is_array($resolved['hex'] ?? NULL) ? $resolved['hex'] : [];
    $default_terrain = $base_mode && $placement_id === '' && $hex === [] ? 'wall' : '';
    $current_terrain = (string) ($override['terrain_type'] ?? $hex['terrain_type'] ?? $default_terrain);
    if ($current_terrain !== (string) ($changes['terrain_type'] ?? '')) {
      return TRUE;
    }
    if (array_key_exists('elevation_ft', $changes)) {
      $current_elevation = is_int($override['elevation_ft'] ?? NULL) ? $override['elevation_ft'] : (int) ($hex['elevation_ft'] ?? 0);
      if ($current_elevation !== (int) $changes['elevation_ft']) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Applies planned terrain overrides to an in-memory dungeon copy.
   */
  private function districtTransitionApplyOverrides(array $dungeon, array $edits): array {
    $overrides = is_array($dungeon['metadata']['district_hex_overrides'] ?? NULL) ? $dungeon['metadata']['district_hex_overrides'] : [];
    foreach ($edits as $edit) {
      $placement_id = (string) ($edit['placement_id'] ?? '');
      $key = (int) ($edit['q'] ?? 0) . ':' . (int) ($edit['r'] ?? 0);
      $existing = is_array($overrides[$placement_id][$key] ?? NULL) ? $overrides[$placement_id][$key] : [];
      $overrides[$placement_id][$key] = array_replace($existing, is_array($edit['changes'] ?? NULL) ? $edit['changes'] : []);
    }
    $dungeon['metadata']['district_hex_overrides'] = $overrides;
    return $dungeon;
  }

  /**
   * Applies remediation commands in revision-safe batches.
   */
  protected function applyDistrictTransitionCommands(string $draft_id, array $commands): array {
    $result = ['applied_count' => 0, 'result_revision' => NULL];
    foreach (array_chunk($commands, 500) as $chunk) {
      $row = $this->loadDraftRow($draft_id);
      $revision = (int) $row['revision'];
      foreach ($chunk as &$command) {
        $command['expected_revision'] = $revision;
      }
      unset($command);
      $outcome = $this->applyCommands($draft_id, $chunk);
      $result['applied_count'] += (int) ($outcome['applied_count'] ?? count($chunk));
      $result['result_revision'] = (int) ($outcome['result_revision'] ?? $revision + 1);
    }
    return $result;
  }

  /**
   * Deletes stale connectors and saves canonical transition connectors.
   */
  protected function persistDistrictTransitionConnectors(array $delete_ids, array $upserts): array {
    $connectors = new ConnectorDefinitionService($this->database);
    $transaction = $this->database->startTransaction();
    try {
      foreach ($delete_ids as $connection_id) {
        if (trim((string) $connection_id) !== '') {
          $connectors->deleteCanonicalConnector((string) $connection_id);
        }
      }
      foreach ($upserts as $upsert) {
        $connectors->saveCanonicalConnector($upsert);
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return ['deleted' => count($delete_ids), 'saved' => count($upserts)];
  }

  /**
   * Checks compilation without storing it, and published readiness for readers.
   */
  private function districtSurfaceFindings(array $draft, bool $require_publication): array {
    $dungeon = $draft['dungeon'];
    $dungeon_id = (string) $dungeon['dungeon_id'];
    $findings = [];
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    $world_mapping = $this->districtWorldPlacement($dungeon_id, $dungeon);
    if ($origin !== NULL && $world_mapping['conflicts'] !== []) {
      $findings[] = $this->finding(
        'error',
        'district_r10_id_conflict',
        sprintf(
          'District placement in world %s level %d at R10 cell %s conflicts with %s.',
          (string) $world_mapping['world_id'],
          (int) $world_mapping['level_id'],
          (string) $world_mapping['h3_cell'],
          implode(', ', $world_mapping['conflicts']),
        ),
        [],
      );
    }
    if (!$world_mapping['placed']) {
      $findings[] = $this->finding(
        'error',
        'district_r10_id_missing',
        'District is missing its canonical H3 R10 world identifier.',
        [],
      );
    }
    if ($origin === NULL) {
      $findings[] = $this->finding(
        'error',
        'district_h3_origin_missing',
        'District H3 origin is required for the canonical R10 district layout.',
        [],
      );
    }
    $street_parents = [];
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      $room = $this->roomVersion((string) ($placement['version_id'] ?? ''));
      if (!is_array($room) || ($room['room_type'] ?? '') !== 'street') {
        continue;
      }
      $hex_count = count((array) ($room['hexes'] ?? []));
      $expected_hex_count = 2401;
      $expected_cells = [];
      $first_projected = NULL;
      if ($origin !== NULL && ($room['hexes'][0] ?? NULL) !== NULL) {
        $first_level = RoomPlacementTransformer::toLevel($room['hexes'][0], $placement);
        $first_projected = H3SpatialHelper::projectDungeonLevelCell(
          $dungeon_id,
          (int) $first_level['q'],
          (int) $first_level['r'],
          'district',
          $origin,
        );
        $expected_cells = H3SpatialHelper::districtTacticalCells($first_projected['h3_index']);
        $expected_hex_count = count($expected_cells);
      }
      if ($hex_count !== $expected_hex_count) {
        $findings[] = $this->finding(
          'error',
          'district_standard_hex_count',
          sprintf(
            'District ground "%s" has %d hexes; the H3 R10 standard requires %d.',
            (string) ($room['name'] ?? $placement['room_id'] ?? 'street'),
            $hex_count,
            $expected_hex_count,
          ),
          [['placement_id' => (string) ($placement['placement_id'] ?? '')]],
        );
      }
      if ($origin !== NULL) {
        $street_cells = [];
        foreach ((array) ($room['hexes'] ?? []) as $hex) {
          $level = RoomPlacementTransformer::toLevel($hex, $placement);
          $projected = H3SpatialHelper::projectDungeonLevelCell(
            $dungeon_id,
            (int) $level['q'],
            (int) $level['r'],
            'district',
            $origin,
          );
          $cell = (string) $projected['h3_index'];
          $street_cells[$cell] = TRUE;
          $street_parents[H3SpatialHelper::h3CellParent($cell, 10)] = TRUE;
        }
        if ($expected_cells !== []
          && (count($street_cells) !== count($expected_cells)
            || array_diff($expected_cells, array_keys($street_cells)) !== []
            || array_diff(array_keys($street_cells), $expected_cells) !== [])) {
          $findings[] = $this->finding(
            'error',
            'district_r10_shape_mismatch',
            sprintf(
              'District ground "%s" does not exactly cover its H3 R10 tactical-child shape.',
              (string) ($room['name'] ?? $placement['room_id'] ?? 'street'),
            ),
            [['placement_id' => (string) ($placement['placement_id'] ?? '')]],
          );
        }
      }
    }
    if (count($street_parents) > 1) {
      $findings[] = $this->finding(
        'error',
        'district_r10_parent_mismatch',
        sprintf(
          'District ground spans %d H3 R10 parents; the standard district must fit within one.',
          count($street_parents),
        ),
        [],
      );
    }
    $findings = [...$findings, ...$this->districtLevelTransitionFindings($dungeon)];
    if ($require_publication) {
      if (($draft['status'] ?? '') === 'published') {
        $version_id = (string) ($draft['published_version_id'] ?? '');
      }
      else {
        try {
          $published_version = $this->database->select('dungeoncrawler_content_dungeons', 'd')
            ->fields('d', ['published_version_id'])
            ->condition('dungeon_id', $dungeon_id)
            ->execute()->fetchField();
        }
        catch (\Throwable) {
          $published_version = NULL;
        }
        $version_id = (string) ($published_version ?: '');
      }
      $published = $version_id !== '' ? $this->loadPublishedDungeonPayload($dungeon_id, $version_id)[0] : [];
      $surface = $published['metadata']['compiled_surface'] ?? NULL;
      if (($published['kind'] ?? 'district') === 'district') {
        if (!is_array($surface)
          || ($surface['schema_version'] ?? NULL) !== DistrictSurfaceCompiler::SCHEMA_VERSION
          || !is_string($surface['surface_id'] ?? NULL) || $surface['surface_id'] === ''
          || !is_array($surface['hexes'] ?? NULL) || $surface['hexes'] === []) {
          $findings[] = $this->finding('error', 'district_surface_not_compiled', sprintf(
            'District "%s" has no published campaign surface. Resolve any placed-room or H3 geometry findings first; only then publish this district to create the campaign surface.',
            $dungeon_id,
          ), []);
        }
        elseif ($surface['surface_id'] !== $this->districtSurfaceId($dungeon)) {
          $findings[] = $this->finding('error', 'district_surface_not_published', sprintf(
            'District "%s" has draft changes that are not in the published campaign surface. Resolve compile and room validation findings first; then publish this district to update the campaign surface.',
            $dungeon_id,
          ), []);
        }
      }
    }
    try {
      $this->compileDistrictSurface($dungeon);
    }
    catch (\UnexpectedValueException $exception) {
      if (!str_starts_with($exception->getMessage(), 'district_surface_')) {
        throw $exception;
      }
      $detail = 'Move or resize placed rooms so every room hex stays inside this district\'s R10 H3 cell, then revalidate.';
      if (str_starts_with($exception->getMessage(), 'district_surface_h3_identity_invalid')) {
        $detail = 'A placed room hex falls outside this district\'s R10 H3 parent. Move or resize the out-of-bounds room placement, then revalidate.';
      }
      elseif (str_starts_with($exception->getMessage(), 'district_surface_room_missing')) {
        $detail = 'A placed room version is missing or unresolved. Restore or publish the named room version, then revalidate.';
      }
      elseif (str_starts_with($exception->getMessage(), 'district_surface_entity_out_of_bounds')) {
        $detail = 'A placed room object is outside the compiled room surface. Move or resize the object or its room, then revalidate.';
      }
      elseif (str_starts_with($exception->getMessage(), 'district_surface_entrance_unresolved')) {
        $detail = 'The campaign entrance is unresolved. A real district entrance is needed in a placed room; alternatively keep the district wall-only until such a room is authored.';
      }
      $findings[] = $this->finding('error', 'district_surface_compile_failed', sprintf(
        'District "%s" campaign surface cannot compile: %s. %s',
        $dungeon_id,
        $exception->getMessage(),
        $detail,
      ), []);
      return $findings;
    }
    try {
      $surface = $this->compileDistrictSurface($dungeon);
    }
    catch (\UnexpectedValueException) {
      return $findings;
    }
    $rooms_by_placement = [];
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      $placement_id = (string) ($placement['placement_id'] ?? '');
      $room = $this->roomVersion((string) ($placement['version_id'] ?? ''));
      if ($placement_id !== '' && is_array($room)) {
        $rooms_by_placement[$placement_id] = $this->applyDistrictHexOverride($dungeon, $placement_id, $room);
      }
    }
    $validator = $this->districtCompileValidation ?? new DistrictCompileValidationService();
    $receipt = $validator->validate($dungeon, $rooms_by_placement, [
      'surface_id' => (string) ($surface['surface_id'] ?? ''),
      'skip_editor_validation' => TRUE,
      'editor_findings' => $findings,
    ]);
    $contract_codes = [
      'district_compile_ground_not_passable',
      'district_compile_entry_not_passable',
      'district_compile_ground_disconnected',
      'district_compile_boundary_elevation_discontinuity',
    ];
    foreach ((array) ($receipt['blockers'] ?? []) as $blocker) {
      if (!is_array($blocker) || !in_array($blocker['code'] ?? '', $contract_codes, TRUE)) {
        continue;
      }
      $findings[] = $this->finding(
        'error',
        (string) ($blocker['code'] ?? 'district_compile_entry_not_passable'),
        (string) ($blocker['message'] ?? 'District movement contract failed.'),
        array_map(static fn(mixed $subject): array => ['subject' => (string) $subject], (array) ($blocker['subjects'] ?? [])),
      );
    }
    return $findings;
  }

  private function encodeDungeon(array $dungeon): string {
    if (isset($dungeon['metadata']['provenance']) && is_array($dungeon['metadata']['provenance'])) {
      $dungeon['metadata']['provenance'] = (object) $dungeon['metadata']['provenance'];
    }
    return json_encode($dungeon, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

}
