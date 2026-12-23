<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\dungeoncrawler_content\Geometry\DistrictInfillPlanner;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Geometry\RoomPortEdgePolicy;
use Drupal\dungeoncrawler_content\Service\EditorGm\DependencyCheckProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Canonical room authoring authority for drafts, commands, and publication.
 */
class RoomEditorService {

  use CanonicalPublicationReplayTrait;


  public const TERRAIN_TYPES = [
    'stone_floor', 'rough_stone', 'smooth_stone', 'dirt', 'grass', 'mud', 'sand', 'snow',
    'water_shallow', 'water_deep', 'ice', 'lava', 'fungal_growth', 'bone',
    'crystal', 'metal_grate', 'wooden_floor', 'carpet', 'rubble', 'stairs',
    // Keep legacy labels valid for already-published room aggregates.
    'stairs_up', 'stairs_down', 'noplatform', 'open_air', 'void', 'wall', 'fence',
  ];

  private const FLOORLESS_TERRAINS = ['noplatform', 'open_air', 'void'];

  /**
   * Families an area shape may place; actors keep their own tools.
   */
  private const SHAPE_FAMILIES = ['obstacle', 'item'];

  private const MAX_BULK = 5000;
  public const MAX_STREET_HEXES = 50000;
  private const MAX_ROOM_HEXES = 10000;

  private const MAX_PLACEMENTS = 2500;

  public const LIGHTING_LEVELS = ['bright_light', 'dim_light', 'darkness', 'magical_darkness'];

  private const ROOM_TYPES = [
    'corridor', 'chamber', 'cavern', 'hall', 'shrine', 'vault', 'lair', 'nest',
    'workshop', 'library', 'prison', 'throne_room', 'armory', 'pantry', 'garden',
    'pool', 'mine', 'crypt', 'laboratory', 'barracks', 'marketplace', 'arena',
    'boss_chamber', 'entrance', 'exit', 'stairwell', 'crossroads', 'dead_end',
    'trap_room', 'puzzle_room', 'vault_room', 'safe_room', 'street',
  ];

  private const SIZE_CATEGORIES = ['tiny', 'small', 'medium', 'large', 'huge', 'gargantuan', 'district'];
  private const SIZE_HEX_RANGES = [
    'tiny' => [1, 12],
    'small' => [1, 24],
    'medium' => [1, 45],
    'large' => [7, 75],
    'huge' => [20, 120],
    'gargantuan' => [40, 500],
    'district' => [1, 10000],
  ];

  /**
   * Placeholder identity of a new room; not yet the author's own.
   */
  private const BLANK_NAME = 'Untitled Room';
  private const BLANK_DESCRIPTION = 'A new canonical room.';

  /** Bumped when retired findings or the stage layout invalidate cached validation runs. */
  private const VALIDATION_RULES_VERSION = 3;

  /**
   * Where each finding is fixed, by code.
   *
   * draft_command: an edit in this editor. definition_editor: a placed
   * object's definition is missing or invalid. A code missing here is a
   * programming error and fails in finding().
   */
  public const FINDING_ROUTES = [
    'required_field_missing' => 'draft_command',
    'unknown_room_field' => 'draft_command',
    'schema_version_invalid' => 'draft_command',
    'room_id_invalid' => 'draft_command',
    'room_name_invalid' => 'draft_command',
    'room_description_invalid' => 'draft_command',
    'room_description_insufficient' => 'draft_command',
    'room_geometry_scale_mismatch' => 'draft_command',
    'room_geometry_shape_mismatch' => 'draft_command',
    'room_empty_description_missing' => 'draft_command',
    'room_type_invalid' => 'draft_command',
    'size_category_invalid' => 'draft_command',
    'room_terrain_invalid' => 'draft_command',
    'room_lighting_invalid' => 'draft_command',
    'room_hex_count_invalid' => 'draft_command',
    'room_placement_count_invalid' => 'draft_command',
    'placement_gap_open' => 'draft_command',
    'room_entry_port_count_invalid' => 'draft_command',
    'room_exit_port_count_invalid' => 'draft_command',
    'hex_coordinate_invalid' => 'draft_command',
    'duplicate_hex' => 'draft_command',
    'terrain_type_invalid' => 'draft_command',
    'hex_elevation_invalid' => 'draft_command',
    'hex_lighting_invalid' => 'draft_command',
    'placement_outside_room' => 'draft_command',
    'placement_family_invalid' => 'draft_command',
    'placement_definition_ref_invalid' => 'draft_command',
    'placement_room_id_mismatch' => 'draft_command',
    'placement_facing_invalid' => 'draft_command',
    'placement_elevation_invalid' => 'draft_command',
    'placement_footprint_invalid' => 'draft_command',
    'placement_collision' => 'draft_command',
    'definition_snapshot_invalid' => 'definition_editor',
    'definition_snapshot_unavailable' => 'definition_editor',
    'actor_placement_portrait_missing' => 'definition_editor',
    'definition_not_found' => 'definition_editor',
    'environmental_effects_invalid' => 'draft_command',
    'metadata_tags_invalid' => 'draft_command',
    'gameplay_defaults_invalid' => 'draft_command',
    'instance_id_invalid' => 'draft_command',
    'instance_id_duplicate' => 'draft_command',
    'port_outside_room' => 'draft_command',
    'port_edge_not_boundary' => 'draft_command',
    'port_blocked_by_infill' => 'draft_command',
    'port_id_duplicate' => 'draft_command',
    'port_invalid' => 'draft_command',
    'default_entry_required' => 'draft_command',
    'room_has_no_placements' => 'draft_command',
    'room_background_invalid' => 'draft_command',
    'room_ceiling_height_invalid' => 'draft_command',
    'street_has_no_doors' => 'draft_command',
    'graph_dangling_reference' => 'draft_command',
    'graph_inverse_mismatch' => 'draft_command',
    'graph_duplicate_edge' => 'draft_command',
    'story_room_not_placed' => 'draft_command',
    'story_entrance_not_placed' => 'draft_command',
    'story_entrance_differs' => 'draft_command',
    'placement_unreachable' => 'draft_command',
    'exit_port_dangling' => 'draft_command',
    'dungeon_entrance_missing' => 'draft_command',
    'dungeon_entrance_ambiguous' => 'draft_command',
    'placement_version_unresolved' => 'draft_command',
    'room_scene_unknown' => 'draft_command',
    'scene_location_missing' => 'draft_command',
    // Raised by the GM tools around a draft, not by aggregate validation.
    'room_draft_required' => 'draft_command',
    'room_id_required' => 'draft_command',
    'draft_not_active' => 'draft_command',
  ];

  /**
   * Authoring stage each finding belongs to (1-5).
   */
  public const FINDING_STAGES = [
    1 => [
      'required_field_missing',
      'unknown_room_field',
      'schema_version_invalid',
      'room_id_invalid',
      'room_name_invalid',
      'room_description_invalid',
      'room_description_insufficient',
      'room_empty_description_missing',
      'room_type_invalid',
      'size_category_invalid',
      'room_terrain_invalid',
      'room_lighting_invalid',
      'room_ceiling_height_invalid',
      'environmental_effects_invalid',
      'metadata_tags_invalid',
      'gameplay_defaults_invalid',
      'room_draft_required',
      'room_id_required',
      'draft_not_active',
    ],
    2 => [
      'room_geometry_scale_mismatch',
      'room_geometry_shape_mismatch',
      'room_hex_count_invalid',
      'hex_coordinate_invalid',
      'duplicate_hex',
      'terrain_type_invalid',
      'hex_elevation_invalid',
      'hex_lighting_invalid',
      'placement_gap_open',
      'room_background_invalid',
      'street_has_no_doors',
    ],
    3 => [
      'room_entry_port_count_invalid',
      'room_exit_port_count_invalid',
      'port_outside_room',
      'port_edge_not_boundary',
      'port_blocked_by_infill',
      'port_id_duplicate',
      'port_invalid',
      'default_entry_required',
    ],
    4 => [
      'room_placement_count_invalid',
      'placement_outside_room',
      'placement_family_invalid',
      'placement_definition_ref_invalid',
      'placement_room_id_mismatch',
      'placement_facing_invalid',
      'placement_elevation_invalid',
      'placement_footprint_invalid',
      'placement_collision',
      'definition_snapshot_invalid',
      'definition_snapshot_unavailable',
      'actor_placement_portrait_missing',
      'definition_not_found',
      'instance_id_invalid',
      'instance_id_duplicate',
      'room_has_no_placements',
      'graph_dangling_reference',
      'graph_inverse_mismatch',
      'graph_duplicate_edge',
      'story_room_not_placed',
      'story_entrance_not_placed',
      'story_entrance_differs',
      'placement_unreachable',
      'exit_port_dangling',
      'dungeon_entrance_missing',
      'dungeon_entrance_ambiguous',
      'placement_version_unresolved',
      'room_scene_unknown',
      'scene_location_missing',
    ],
    5 => [
    ],
  ];

  /**
   * Returns the authoring stage a finding code belongs to.
   */
  public static function stageFor(string $code): int {
    foreach (self::FINDING_STAGES as $stage => $codes) {
      if (in_array($code, $codes, TRUE)) {
        return $stage;
      }
    }
    throw new \LogicException('room_finding_stage_undeclared:' . $code);
  }


  public function __construct(
    protected Connection $database,
    protected AccountProxyInterface $currentUser,
    protected UuidInterface $uuid,
    protected CanonicalDefinitionService $definitions,
    protected ?StorylineAuthoringDraftService $storylines = NULL,
    protected ?DungeonEditorService $dungeons = NULL,
    protected ?EditorWarningReview $warningReview = NULL,
    protected ?ObjectImageValidationService $imageValidation = NULL,
  ) {}

  /**
   * Lists canonical rooms available for editing.
   */
  public function listRooms(): array {
    return array_map(static fn(object $row): array => [
      'room_id' => $row->room_id,
      'name' => $row->name,
      'publication_status' => $row->publication_status ?? 'unpublished',
      'published_version_id' => $row->published_version_id ?? NULL,
    ], $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'name', 'publication_status', 'published_version_id'])
      ->orderBy('name')
      ->execute()
      ->fetchAll());
  }

  /**
   * Published dungeons that place this room.
   *
   * @return array<int, array{dungeon_id: string, name: string}>
   */
  public function parentDungeons(string $room_id): array {
    return $this->dungeons?->parentDungeonsForRoom($room_id) ?? [];
  }

  public function parentDungeonDraft(string $room_id): array {
    if ($this->dungeons === NULL) {
      throw new \LogicException('room_dungeon_parent_authority_unavailable');
    }

    $parents = $this->parentDungeons($room_id);
    if (count($parents) !== 1) {
      throw new \DomainException('district_navigation_parent_ambiguous');
    }
    return $this->dungeons->createDraft((string) $parents[0]['dungeon_id']);
  }

  /**
   * Reads a district draft for a room-scoped infill preview.
   */
  public function describeDistrictDraft(string $draft_id): array {
    if ($this->dungeons === NULL) {
      throw new \LogicException('room_dungeon_parent_authority_unavailable');
    }
    return $this->dungeons->describe($draft_id);
  }

  /**
   * Active drafts, optionally limited to those the given author created.
   *
   * A read-only listing for the editor suite hub. Each entry carries the
   * decoded room name so the hub can label a resume link without loading the
   * full draft; an undecodable payload throws rather than yielding a blank.
   */
  public function listDrafts(?int $created_by = NULL): array {
    $query = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d', ['draft_id', 'room_id', 'base_version_id', 'revision', 'status', 'room_payload', 'created_by', 'updated_by', 'updated_at'])
      ->condition('status', 'active')
      ->orderBy('updated_at', 'DESC')
      ->orderBy('id', 'DESC');
    if ($created_by !== NULL) {
      $query->condition('created_by', $created_by);
    }
    return array_map(static function (object $row): array {
      $room = json_decode((string) $row->room_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      return [
        'draft_id' => $row->draft_id,
        'room_id' => $row->room_id,
        'name' => (string) ($room['name'] ?? ''),
        'base_version_id' => $row->base_version_id,
        'revision' => (int) $row->revision,
        'status' => $row->status,
        'created_by' => (int) $row->created_by,
        'updated_by' => (int) $row->updated_by,
        'updated_at' => (int) $row->updated_at,
      ];
    }, $query->execute()->fetchAll());
  }

  /**
   * Creates an active draft from a canonical room or a blank room.
   *
   * A dedicated draft from the published version is for callers that will
   * publish it immediately without including any pending author edits.
   */
  public function createDraft(?string $room_id = NULL, ?string $name = NULL, bool $from_published_version = FALSE): array {
    $uid = (int) $this->currentUser->id();
    $room_id = $room_id !== NULL ? trim($room_id) : NULL;
    if ($name !== NULL && (trim($name) === '' || mb_strlen($name) > 200)) {
      throw new \InvalidArgumentException('new_room_name_invalid');
    }
    if ($room_id !== NULL && !preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }

    if ($room_id !== NULL && !$from_published_version) {
      $existing = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
        ->fields('d')
        ->condition('room_id', $room_id)
        ->condition('created_by', $uid)
        ->condition('status', 'active')
        ->orderBy('updated_at', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if ($existing) {
        return $this->decodeDraft($existing);
      }
    }

    $base_version_id = NULL;
    $row = NULL;
    if ($room_id !== NULL) {
      $row = $this->database->select('dungeoncrawler_content_rooms', 'r')
        ->fields('r')
        ->condition('room_id', $room_id)
        ->execute()
        ->fetchAssoc();
    }
    if ($room_id === NULL || $row === FALSE || $row === NULL) {
      if ($room_id !== NULL && $name === NULL) {
        throw new \OutOfBoundsException('room_not_found');
      }
      $room = $this->blankRoom();
      if ($room_id !== NULL) {
        $room['room_id'] = $room_id;
      }
      if ($name !== NULL) {
        $room['name'] = trim($name);
      }
    }
    else {
      if ($name !== NULL) {
        throw new \InvalidArgumentException('existing_room_name_invalid');
      }
      $base_version_id = $row['published_version_id'] ?? NULL;
      $published_room = $this->loadPublishedPayload($base_version_id);
      if ($from_published_version && $published_room === NULL) {
        throw new \DomainException('canonical_room_not_published:' . $room_id);
      }
      $room = $published_room ?? $this->normalizeLegacyRoom($row);
    }

    $draft_id = $this->uuid->generate();
    $encoded = $this->encodeRoom($room);
    $now = time();
    try {
      $this->database->insert('dungeoncrawler_content_room_editor_drafts')
        ->fields([
          'draft_id' => $draft_id,
          'room_id' => $room_id,
          'base_version_id' => $base_version_id,
          'revision' => 0,
          'status' => 'active',
          'room_payload' => $encoded,
          'payload_hash' => hash('sha256', $encoded),
          'created_by' => $uid,
          'updated_by' => $uid,
          'created_at' => $now,
          'updated_at' => $now,
          'active_owner_key' => $room_id === NULL || $from_published_version ? NULL : $room_id . ':' . $uid,
        ])
        ->execute();
    }
    catch (\Drupal\Core\Database\IntegrityConstraintViolationException $exception) {
      if ($from_published_version) {
        throw $exception;
      }
      $existing = $room_id === NULL ? NULL : $this->activeOwnedDraft($room_id, $uid);
      if ($existing === NULL) {
        throw $exception;
      }
      return $this->decodeDraft($existing);
    }

    return $this->getDraft($draft_id);
  }

  /**
   * Opens an existing draft or a published room without creating a draft.
   */
  public function openRoom(string $room_id, ?string $version_id = NULL): array {
    $room_id = trim($room_id);
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }
    if ($version_id === NULL) {
      $draft_id = $this->latestAccessibleDraftId($room_id);
      if ($draft_id !== NULL) {
        return $this->getDraft($draft_id);
      }
    }
    $row = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r')
      ->condition('room_id', $room_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \OutOfBoundsException('room_not_found');
    }
    $published_version_id = $version_id ?? (string) ($row['published_version_id'] ?? '');
    $room = $this->loadPublishedPayload($published_version_id);
    if ($version_id !== NULL && $room === NULL) {
      throw new \OutOfBoundsException('room_version_not_found');
    }
    if ($room !== NULL && (string) ($room['room_id'] ?? '') !== $room_id) {
      throw new \RuntimeException('room_version_identity_mismatch');
    }
    if ($room === NULL) {
      $room = $this->normalizeLegacyRoom($row);
    }
    $published_draft_row = $this->loadLatestPublishedDraftRow($room_id);
    $published_run = $published_draft_row !== NULL
      ? $this->validationRunFromRow($published_draft_row, 'publication')
      : NULL;
    $validation = $published_run['validation'] ?? [
      'schema_version' => 'room-editor-validation-result-v1',
      'profile' => 'editing',
      'draft_id' => NULL,
      'revision' => 0,
      'is_valid' => FALSE,
      'findings' => [],
      'counts' => ['error' => 0, 'warning' => 0, 'info' => 0],
    ];
    $published_draft = [
      'draft_id' => '',
      'room_id' => $room_id,
      'base_version_id' => $published_version_id,
      'revision' => 0,
      'status' => 'published',
      'published_version_id' => $published_version_id,
      'room' => $room,
    ];
    $authoring_status = $this->summarizeDraftState($published_draft, $validation, FALSE);
    return [
      'schema_version' => 'room-editor-view-v1',
      'draft_id' => NULL,
      'room_id' => $room_id,
      'base_version_id' => $published_version_id,
      'revision' => 0,
      'status' => 'published',
      'read_only' => TRUE,
      'room' => $room,
      'payload_hash' => hash('sha256', $this->encodeRoom($room)),
      'published_version_id' => $published_version_id,
      'validation' => $validation,
      'authoring_status' => $authoring_status,
      'district_drafts' => ($room['room_type'] ?? NULL) === 'street'
        ? ($this->dungeons?->districtDraftsForRoom($room_id) ?? [])
        : [],
    ];
  }

  /**
   * Loads one draft visible to the current author or an administrator.
   */
  public function getDraft(string $draft_id): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    $row = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d')
      ->condition('draft_id', $draft_id)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      throw new \OutOfBoundsException('draft_not_found');
    }
    $this->assertDraftAccess($row);
    $draft = $this->decodeDraft($row);
    $draft['district_drafts'] = ($draft['room']['room_type'] ?? NULL) === 'street'
      ? ($this->dungeons?->districtDraftsForRoom((string) $draft['room_id']) ?? [])
      : [];
    $run = $this->validationRunFromRow($row);
    $draft['validation'] = $run['validation'];
    $draft['authoring_status'] = $this->summarizeDraftState($draft, $run['validation'], FALSE);
    return $draft;
  }

  public function listAccessibleDrafts(): array {
    $all = $this->currentUser->hasPermission('administer dungeoncrawler content')
      || $this->currentUser->hasPermission('publish canonical dungeoncrawler rooms');
    return $this->listDrafts($all ? NULL : (int) $this->currentUser->id());
  }

  /**
   * Selects the newest active draft the author is permitted to open.
   */
  public function latestAccessibleDraftId(string $room_id): ?string {
    foreach ($this->listAccessibleDrafts() as $candidate) {
      if (($candidate['room_id'] ?? NULL) === $room_id) {
        return (string) $candidate['draft_id'];
      }
    }
    return NULL;
  }

  /**
   * Revalidates one room using its newest accessible draft or publication.
   */
  public function validationStatus(string $room_id, string $profile = 'publication'): array {
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }
    if (!in_array($profile, ['editing', 'preview', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('validation_profile_invalid');
    }
    $draft_id = $this->latestAccessibleDraftId($room_id);
    if ($draft_id !== NULL) {
      $draft = $this->getDraft($draft_id);
      $validation = $this->validateAndStoreDraft($draft_id, $profile);
      $status = $this->summarizeDraftState($draft, $validation, FALSE);
      return [
        'room_id' => $room_id,
        'name' => (string) ($draft['room']['name'] ?? $room_id),
        'completion_percent' => (int) $status['completion_percent'],
        'valid' => $validation['is_valid'],
        'source' => 'active_draft',
        'draft_id' => $draft_id,
        'canonical_valid' => $validation['is_valid'],
        'error_count' => (int) $validation['counts']['error'],
        'warning_count' => (int) $validation['counts']['warning'],
        'findings' => $validation['findings'],
      ];
    }
    $room = $this->publishedRoom($room_id);
    if ($room === NULL) {
      return [
        'room_id' => $room_id,
        'valid' => FALSE,
        'canonical_valid' => FALSE,
        'completion_percent' => 0,
        'error_count' => 1,
        'warning_count' => 0,
        'source' => 'missing',
        'findings' => [[
          'severity' => 'error',
          'code' => 'room_not_found',
          'message' => sprintf('Room "%s" has no active draft or published version.', $room_id),
        ]],
      ];
    }
    $validation = ['profile' => $profile] + $this->validatePublishedPayload($room, $profile);
    $status = $this->summarizeDraftState([
      'draft_id' => 'published-' . $room_id,
      'room_id' => $room_id,
      'revision' => 0,
      'status' => 'published',
      'published_version_id' => 'published',
      'room' => $room,
    ], $validation, FALSE);
    $published_row = $this->loadLatestPublishedDraftRow($room_id);
    if ($published_row !== NULL) {
      $this->storeValidationRun($this->decodeDraft($published_row), $profile, $validation, $status);
    }
    return [
      'room_id' => $room_id,
      'name' => (string) ($room['name'] ?? $room_id),
      'completion_percent' => (int) $status['completion_percent'],
      'valid' => $validation['is_valid'],
      'source' => 'published',
      'canonical_valid' => $validation['is_valid'],
      'error_count' => (int) $validation['counts']['error'],
      'warning_count' => (int) $validation['counts']['warning'],
      'findings' => $validation['findings'],
    ];
  }

  /**
   * Revalidates one immutable room version without resolving newer publications.
   */
  public function validationStatusForPublishedVersion(
    string $room_id,
    string $version_id,
    string $profile = 'publication',
  ): array {
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }
    if (!$this->isUuid($version_id)) {
      throw new \InvalidArgumentException('room_version_id_invalid');
    }
    if (!in_array($profile, ['editing', 'preview', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('validation_profile_invalid');
    }
    $room = $this->loadPublishedPayload($version_id);
    if ($room === NULL) {
      throw new \OutOfBoundsException('room_version_not_found');
    }
    if ((string) ($room['room_id'] ?? '') !== $room_id) {
      throw new \RuntimeException('room_version_identity_mismatch');
    }
    $validation = ['profile' => $profile] + $this->validatePublishedPayload($room, $profile);
    $status = $this->summarizeDraftState([
      'draft_id' => $version_id,
      'room_id' => $room_id,
      'revision' => 0,
      'status' => 'published',
      'published_version_id' => $version_id,
      'room' => $room,
    ], $validation, FALSE);
    return [
      'room_id' => $room_id,
      'version_id' => $version_id,
      'name' => (string) ($room['name'] ?? $room_id),
      'completion_percent' => (int) $status['completion_percent'],
      'valid' => $validation['is_valid'],
      'source' => 'pinned_version',
      'draft_id' => '',
      'canonical_valid' => $validation['is_valid'],
      'error_count' => (int) $validation['counts']['error'],
      'warning_count' => (int) $validation['counts']['warning'],
      'findings' => $validation['findings'],
    ];
  }

  /**
   * Refreshes stale placement references once through the native command authority.
   */
  public function preparePublication(string $draft_id, int $expected_revision): array {
    $draft = $this->getDraft($draft_id);
    if ((int) $draft['revision'] !== $expected_revision) {
      throw new \RuntimeException('revision_conflict');
    }
    $refresh = $this->refreshPlacementDefinitionRefs($draft['room']);
    $draft['room'] = $this->snapshotPlacementDefinitions($refresh['room']);
    $validation = [
      'profile' => 'publication',
      'draft_id' => $draft_id,
      'revision' => (int) $draft['revision'],
    ] + $this->validateAggregate($draft['room'], 'publication');
    return [
      'draft' => $draft,
      'changes' => $refresh['changes'],
      'changed' => $refresh['changes'] !== [],
      'validation' => $validation,
    ];
  }

  /**
   * @return array{room: array, changes: array<int, array<string, string>>}
   */
  private function refreshPlacementDefinitionRefs(array $room, array $instance_ids = []): array {
    $changes = [];
    $selected = $instance_ids === [] ? NULL : array_fill_keys($instance_ids, TRUE);
    if (!isset($room['placements']) || !is_array($room['placements'])) {
      $room['placements'] = [];
    }
    foreach ($room['placements'] as &$placement) {
      if ($selected !== NULL && !isset($selected[(string) ($placement['instance_id'] ?? '')])) {
        continue;
      }
      $ref = is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [];
      $family = (string) ($ref['family'] ?? '');
      $definition_id = (string) ($ref['definition_id'] ?? '');
      $current = $this->definitions->currentVersion($family, $definition_id);
      if ($current === NULL || $this->definitions->normalizeSemanticVersion($current)
        === $this->definitions->normalizeSemanticVersion((string) ($ref['version'] ?? ''))) {
        continue;
      }
      $changes[] = [
        'instance_id' => (string) ($placement['instance_id'] ?? ''),
        'family' => $family,
        'definition_id' => $definition_id,
        'from_version' => (string) ($ref['version'] ?? ''),
        'to_version' => $current,
      ];
      $candidate = $placement;
      $candidate['definition_ref']['version'] = $current;
      $candidate['footprint'] = $this->definitionFootprint($candidate['definition_ref']);
      unset($candidate['definition_snapshot']);
      $this->assertPlacementFits($room, $candidate, (string) $candidate['instance_id']);
      $placement = $candidate;
    }
    unset($placement);
    return ['room' => $room, 'changes' => $changes];
  }

  /**
   * Preserve an abandoned draft and its command log for audit.
   */
  public function abandonDraft(string $draft_id, int $expected_revision): array {
    $draft = $this->getDraft($draft_id);
    if ($draft['status'] !== 'active') {
      throw new \DomainException('draft_not_active');
    }

    $changed = $this->database->update('dungeoncrawler_content_room_editor_drafts')
      ->fields([
        'status' => 'abandoned',
        'active_owner_key' => NULL,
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
    $this->database->delete('dungeoncrawler_content_room_editor_drafts')
      ->condition('draft_id', $draft_id)
      ->condition('status', 'active')
      ->execute();
  }

  /**
   * Command history is intentionally not persisted.
   */
  public function commandHistory(string $draft_id, int $limit = 50, ?int $before_revision = NULL): array {
    $draft = $this->getDraft($draft_id);
    if ($limit < 1 || $limit > 100 || ($before_revision !== NULL && $before_revision < 1)) {
      throw new \InvalidArgumentException('history_bounds_invalid');
    }
    return [
      'draft_id' => $draft_id,
      'revision' => $draft['revision'],
      'commands' => [],
      'next_before_revision' => NULL,
      'persistence' => 'disabled',
    ];
  }

  /**
   * Applies a revision-checked authoring command.
   */
  public function applyCommand(string $draft_id, array $command): array {
    $command_id = (string) ($command['command_id'] ?? '');
    if (!$this->isUuid($command_id)) {
      throw new \InvalidArgumentException('command_id_invalid');
    }
    if (!isset($command['expected_revision']) || !is_int($command['expected_revision'])) {
      throw new \InvalidArgumentException('expected_revision_required');
    }
    $type = (string) ($command['type'] ?? '');
    $payload = $command['payload'] ?? NULL;
    if (!is_array($payload)) {
      throw new \InvalidArgumentException('command_payload_invalid');
    }

    if (in_array($type, ['undo', 'redo'], TRUE)) {
      throw new \DomainException('room_command_history_disabled');
    }

    $transaction = $this->database->startTransaction();
    try {
      $row = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
        ->fields('d')
        ->condition('draft_id', $draft_id)
        ->execute()
        ->fetchAssoc();
      if (!$row) {
        throw new \OutOfBoundsException('draft_not_found');
      }
      $this->assertDraftAccess($row);
      if ($row['status'] !== 'active') {
        throw new \DomainException('draft_not_active');
      }
      if ((int) $row['revision'] !== $command['expected_revision']) {
        throw new \RuntimeException('revision_conflict');
      }

      $before = json_decode($row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $after = $this->mutate($before, $type, $payload, $draft_id);
      if ($type !== 'restore_published_base') {
        $this->assertNoIntroducedValidationErrors($before, $after);
      }
      $encoded = $this->encodeRoom($after);
      $hash = hash('sha256', $encoded);
      $revision = ((int) $row['revision']) + 1;

      $affected = $this->database->update('dungeoncrawler_content_room_editor_drafts')
        ->fields([
          'room_id' => $after['room_id'] ?: NULL,
          'revision' => $revision,
          'room_payload' => $encoded,
          'payload_hash' => $hash,
          'updated_by' => (int) $this->currentUser->id(),
          'updated_at' => time(),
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

    return [
      'command_id' => $command_id,
      'draft' => $this->getDraft($draft_id),
      'idempotent' => FALSE,
    ];
  }

  /**
   * Validates a draft for editing or publication.
   */
  public function validateDraft(string $draft_id, string $profile = 'editing'): array {
    $draft = $this->getDraft($draft_id);
    $validation = [
      'schema_version' => 'room-editor-validation-result-v1',
      'profile' => $profile,
      'draft_id' => $draft_id,
      'revision' => $draft['revision'],
    ] + $this->validateAggregate($draft['room'], $profile) + [
      'validated_at' => gmdate(DATE_RFC3339),
    ];
    return $validation;
  }

  public function validateAndStoreDraft(string $draft_id, string $profile = 'editing'): array {
    $draft = $this->getDraft($draft_id);
    $validation = $this->validateDraft($draft_id, $profile);
    $this->storeValidationRun($draft, $profile, $validation, $this->summarizeDraftState($draft, $validation, FALSE));
    return $validation;
  }

  public function lastValidationStatus(string $room_id, string $profile = 'publication'): array {
    $draft_id = $this->latestAccessibleDraftId($room_id);
    $row = $draft_id !== NULL ? $this->loadDraftRow($draft_id) : $this->loadLatestPublishedDraftRow($room_id);
    if ($row === NULL) {
      return [
        'room_id' => $room_id,
        'name' => $room_id,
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
    $status = $this->summarizeDraftState($draft, $run['validation'], FALSE);
    return [
      'room_id' => $room_id,
      'name' => (string) ($draft['room']['name'] ?? $room_id),
      'completion_percent' => (int) ($status['completion_percent'] ?? 0),
      'valid' => (bool) ($run['validation']['is_valid'] ?? FALSE),
      'source' => $draft['status'] === 'active' ? 'active_draft' : 'published',
      'draft_id' => $draft['draft_id'],
      'canonical_valid' => (bool) ($run['validation']['is_valid'] ?? FALSE),
      'error_count' => (int) ($run['validation']['counts']['error'] ?? 0),
      'warning_count' => (int) ($run['validation']['counts']['warning'] ?? 0),
      'findings' => array_values((array) ($run['validation']['findings'] ?? [])),
      'validated_at' => $run['validated_at'],
      'validation_revision' => $run['revision'],
    ];
  }

  /**
   * Projects storyline process-flow facts and district topology into one check.
   *
   * @param string $room_id
   *   The room id.
   * @param array<int, array<string, mixed>> $storylines
   *   Story briefs whose generation specs bind this room.
   * @param array<int, array<string, mixed>> $dependency_graphs
   *   Dependency graph entries that include this room.
   * @param array<int, array<string, mixed>> $flow_facts
   *   District flow facts produced by DungeonEditorService::roomFlowFacts().
   */
  private function roomFlowStatus(string $room_id, array $storylines, array $dependency_graphs, array $flow_facts): array {
    $briefs = array_values(array_filter($storylines, 'is_array'));
    $flow_relations = ['scene', 'chapter', 'scene_room', 'location', 'target_room'];
    $brief_dungeons = [];
    foreach ($briefs as $brief) {
      foreach ((array) ($brief['rooms'] ?? []) as $brief_room) {
        if (!is_array($brief_room) || (string) ($brief_room['room_id'] ?? '') !== $room_id) {
          continue;
        }
        $dungeon_id = trim((string) ($brief_room['dungeon_id'] ?? ''));
        if ($dungeon_id !== '') {
          $brief_dungeons[$dungeon_id] = TRUE;
        }
      }
    }

    $edges = [];
    $duplicate_edge = FALSE;
    foreach ($dependency_graphs as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $graph = is_array($entry['graph'] ?? NULL) ? $entry['graph'] : $entry;
      foreach ((array) ($graph['edges'] ?? []) as $edge) {
        if (is_array($edge)) {
          $edges[] = $edge;
        }
      }
      foreach ((array) ($graph['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
          continue;
        }
        if ((string) ($finding['object_type'] ?? '') === 'room'
          && (string) ($finding['object_id'] ?? '') === $room_id
          && in_array((string) ($finding['relation'] ?? ''), $flow_relations, TRUE)
          && (string) ($finding['code'] ?? '') === 'graph_duplicate_edge') {
          $duplicate_edge = TRUE;
        }
      }
    }

    $scenes = [];
    $tasks = [];
    $objectives = [];
    $room_chapters = [];
    $scene_chapters = [];
    $unresolved = [];
    $scene_reference_unresolved = FALSE;
    $participates = $briefs !== [];
    $add_unresolved = static function (array $edge, string $source) use (&$unresolved): void {
      $from_type = (string) ($edge['from_type'] ?? $source);
      $from_id = (string) ($edge['from_id'] ?? '');
      $relation = (string) ($edge['relation'] ?? '');
      $to_type = (string) ($edge['to_type'] ?? '');
      $to_id = (string) ($edge['to_id'] ?? '');
      $key = implode('|', [$from_type, $from_id, $relation, $to_type, $to_id]);
      $unresolved[$key] = [
        'from_type' => $from_type,
        'from_id' => $from_id,
        'relation' => $relation,
        'to_type' => $to_type,
        'to_id' => $to_id,
      ];
    };

    foreach ($edges as $edge) {
      $from_type = (string) ($edge['from_type'] ?? '');
      $from_id = (string) ($edge['from_id'] ?? '');
      $to_type = (string) ($edge['to_type'] ?? '');
      $to_id = (string) ($edge['to_id'] ?? '');
      $relation = (string) ($edge['relation'] ?? '');
      $resolved = ($edge['resolved'] ?? FALSE) === TRUE;
      $is_room_edge = $from_type === 'room' && $from_id === $room_id && in_array($relation, $flow_relations, TRUE);
      $is_inbound_room = $to_type === 'room' && $to_id === $room_id
        && in_array($from_type, ['scene', 'task', 'objective', 'actor'], TRUE)
        && in_array($relation, $flow_relations, TRUE);
      if (!$is_room_edge && !$is_inbound_room) {
        continue;
      }
      $participates = TRUE;
      if ($is_room_edge && $relation === 'scene') {
        $scenes[$to_id] = TRUE;
        if (!$resolved) {
          $scene_reference_unresolved = TRUE;
          $add_unresolved($edge, 'room');
        }
        continue;
      }
      if ($is_room_edge && $relation === 'chapter') {
        if ($resolved) {
          $room_chapters[$to_id] = TRUE;
        }
        else {
          $add_unresolved($edge, 'room');
        }
        continue;
      }
      if ($is_inbound_room) {
        if ($from_type === 'scene') {
          if ($from_id !== '') {
            $scenes[$from_id] = TRUE;
          }
          if (!$resolved) {
            $scene_reference_unresolved = TRUE;
            $add_unresolved($edge, 'scene');
          }
        }
        elseif ($from_type === 'task') {
          $tasks[$from_id] = TRUE;
          if (!$resolved) {
            $add_unresolved($edge, 'task');
          }
        }
        elseif ($from_type === 'objective') {
          $objectives[$from_id] = TRUE;
          if (!$resolved) {
            $add_unresolved($edge, 'objective');
          }
        }
        elseif (!$resolved) {
          $add_unresolved($edge, 'actor');
        }
      }
    }

    $chapter_mismatch = FALSE;
    foreach ($edges as $edge) {
      $from_type = (string) ($edge['from_type'] ?? '');
      $from_id = (string) ($edge['from_id'] ?? '');
      if ($from_type !== 'scene' || !isset($scenes[$from_id]) || (string) ($edge['relation'] ?? '') !== 'chapter') {
        continue;
      }
      $to_id = (string) ($edge['to_id'] ?? '');
      if (($edge['resolved'] ?? FALSE) !== TRUE) {
        $add_unresolved($edge, 'scene');
        continue;
      }
      $scene_chapters[$from_id][$to_id] = TRUE;
      if ($room_chapters !== [] && !isset($room_chapters[$to_id])) {
        $chapter_mismatch = TRUE;
      }
    }

    $counts = [
      'required_rooms' => 1,
      'missing_rooms' => 0,
      'unreachable_rooms' => 0,
      'missing_entrances' => 0,
      'ambiguous_entrances' => 0,
      'dangling_exits' => 0,
      'unresolved_versions' => 0,
      'unavailable_sources' => 0,
      'unresolved_references' => 0,
      'scenes' => count($scenes),
      'tasks' => count($tasks),
      'objectives' => count($objectives),
      'placements' => 0,
    ];
    $dungeons = [];
    $unavailable = [];
    $has_code = static fn(array $codes, string $code): bool => isset($codes[$code]) || in_array($code, $codes, TRUE);

    if ($participates) {
      foreach ($flow_facts as $fact) {
        if (!is_array($fact)) {
          continue;
        }
        $kind = (string) ($fact['kind'] ?? '');
        $dungeon_id = (string) ($fact['dungeon_id'] ?? '');
        $fact_id = $kind === 'published'
          ? (string) ($fact['version_id'] ?? '')
          : (string) ($fact['draft_id'] ?? '');
        $source_key = $dungeon_id !== '' ? $dungeon_id : $fact_id;
        if ($source_key !== '') {
          $dungeons[$source_key] = TRUE;
        }
        if (($fact['available'] ?? FALSE) !== TRUE) {
          $counts['unavailable_sources']++;
          $reason = trim((string) ($fact['available_reason'] ?? ''));
          $label = match ($kind) {
            'published' => 'published district',
            'draft' => 'active district draft',
            default => 'district usage',
          };
          $name = trim((string) ($fact['name'] ?? ''));
          $unavailable[] = $label . ($name !== '' ? ' "' . $name . '"' : '') . ($reason !== '' ? ' (' . $reason . ')' : '');
          continue;
        }
        $placement_ids = [];
        foreach ((array) ($fact['room_placement_ids'] ?? []) as $placement_id) {
          if (is_string($placement_id) && $placement_id !== '') {
            $placement_ids[] = $placement_id;
          }
        }
        $placement_ids = array_values(array_unique($placement_ids));
        if ($placement_ids === []) {
          $counts['missing_rooms'] = 1;
          continue;
        }
        $counts['placements'] += count($placement_ids);
        $unreachable = array_values(array_intersect((array) ($fact['unreachable_placement_ids'] ?? []), $placement_ids));
        if ($unreachable !== []) {
          $counts['unreachable_rooms'] = 1;
        }
        if (array_intersect((array) ($fact['unresolved_version_placement_ids'] ?? []), $placement_ids) !== []) {
          $counts['unresolved_versions'] = 1;
        }
        $dangling = (array) ($fact['dangling_exit_placement_ids'] ?? []);
        if (in_array('*', $dangling, TRUE) || array_intersect($dangling, $placement_ids) !== []) {
          $counts['dangling_exits'] = 1;
        }
        $codes = (array) ($fact['finding_codes'] ?? []);
        $entrance_count = (int) ($fact['entrance_count'] ?? 0);
        if ($entrance_count === 0 || $has_code($codes, 'dungeon_entrance_missing')) {
          $counts['missing_entrances'] = 1;
        }
        if ($entrance_count > 1 || $has_code($codes, 'dungeon_entrance_ambiguous')) {
          $counts['ambiguous_entrances'] = 1;
        }
      }
      if ($brief_dungeons !== []) {
        $covered = array_intersect_key($brief_dungeons, $dungeons);
        if (count($covered) < count($brief_dungeons)) {
          $counts['missing_rooms'] = 1;
        }
      }
      elseif ($dungeons === [] && $flow_facts === []) {
        $counts['missing_rooms'] = 1;
      }
    }
    $counts['unresolved_references'] = count($unresolved);
    $evidence = $counts + [
      'required_room_ids' => [$room_id],
      'dungeons' => array_keys($dungeons),
      'scenes' => array_keys($scenes),
      'tasks' => array_keys($tasks),
      'objectives' => array_keys($objectives),
      'unresolved' => array_keys($unresolved),
      'unavailable' => $unavailable,
    ];

    $state = 'na';
    $finding_code = NULL;
    $resolution = NULL;
    $detail = 'No storyline process flow uses this room yet.';
    if ($participates) {
      $reasons = [];
      if ($counts['missing_entrances'] > 0) {
        $reasons[] = 'the district has no level entrance';
      }
      if ($counts['ambiguous_entrances'] > 0) {
        $reasons[] = 'the district has more than one level entrance';
      }
      if ($counts['missing_rooms'] > 0) {
        $reasons[] = 'the room is not placed in a district used by the storyline';
      }
      if ($unresolved !== []) {
        $reasons[] = sprintf('%d unresolved flow reference(s)', count($unresolved));
      }
      if ($chapter_mismatch) {
        $reasons[] = 'the room chapter does not match its scene chapter';
      }
      if ($duplicate_edge) {
        $reasons[] = 'a flow reference is duplicated';
      }
      if ($counts['unreachable_rooms'] > 0) {
        $reasons[] = 'the room placement is unreachable from the level entrance';
      }
      if ($counts['dangling_exits'] > 0) {
        $reasons[] = 'a room exit is not linked';
      }
      if ($counts['unresolved_versions'] > 0) {
        $reasons[] = 'a room placement version does not resolve';
      }
      if ($counts['unavailable_sources'] > 0) {
        $reasons[] = sprintf('%d district flow source(s) are unavailable', $counts['unavailable_sources']);
      }
      if ($reasons !== []) {
        $state = 'fail';
        $finding_code = match (TRUE) {
          $counts['missing_entrances'] > 0 => 'dungeon_entrance_missing',
          $counts['ambiguous_entrances'] > 0 => 'dungeon_entrance_ambiguous',
          $counts['missing_rooms'] > 0 => 'story_room_not_placed',
          $scene_reference_unresolved => 'room_scene_unknown',
          $unresolved !== [] => 'graph_dangling_reference',
          $chapter_mismatch => 'graph_inverse_mismatch',
          $duplicate_edge => 'graph_duplicate_edge',
          $counts['unreachable_rooms'] > 0 => 'placement_unreachable',
          $counts['dangling_exits'] > 0 => 'exit_port_dangling',
          $counts['unresolved_versions'] > 0 => 'placement_version_unresolved',
          $counts['unavailable_sources'] > 0 => 'graph_dangling_reference',
          default => 'story_room_not_placed',
        };
        $resolution = 'automated';
        $detail = sprintf('%d process-flow issue(s): %s.', count($reasons), implode('; ', $reasons));
      }
      elseif ($scenes === []) {
        $state = 'warn';
        $finding_code = 'scene_location_missing';
        $resolution = 'creative';
        $detail = 'The storyline uses this room but no scene binds it yet.';
      }
      else {
        $state = 'pass';
        $detail = sprintf('%d flow requirement(s) resolve.', $counts['required_rooms']);
      }
    }

    $check = EditorDraftStatusProjection::check(
      'flow:room:' . $room_id,
      'flow',
      'Storyline process flow resolves',
      $state,
      [
        'object_type' => 'room',
        'object_id' => $room_id,
        'detail' => $detail,
        'blocks_publish' => $state === 'fail',
        'counts_toward_completion' => $state !== 'na',
        'source' => 'room_flow_facts',
        'evidence' => $evidence,
        'finding_code' => $finding_code,
        'route' => $finding_code !== NULL ? (self::FINDING_ROUTES[$finding_code] ?? NULL) : NULL,
        'resolution' => $resolution,
      ],
    );
    return [
      'state' => $state,
      'counts' => $counts,
      'check' => $check,
    ];
  }

  /**
   * Builds one status projection shared by the GM and the Room Editor UI.
   *
   * Every value comes from the saved draft and the given validation result.
   */
  public function summarizeDraftState(array $draft, array $validation, bool $include_relations = TRUE): array {
    $review = $this->warningReview?->summary('room', $draft, $validation) ?? [];
    $room = $draft['room'];
    // Room drafts may predate the aggregate contract. A field validation
    // reports as missing or malformed holds nothing to count.
    $list = static fn(string $key): array => is_array($room[$key] ?? NULL) ? $room[$key] : [];
    $text = static fn(string $key): string => is_string($room[$key] ?? NULL) ? trim($room[$key]) : '';
    $default_entries = count(array_filter($list('entry_ports'), static fn($port): bool => is_array($port) && !empty($port['is_default'])));
    $counts = [
      'hexes' => count($list('hexes')),
      'entry_ports' => count($list('entry_ports')),
      'default_entry_ports' => $default_entries,
      'exit_ports' => count($list('exit_ports')),
      'placements' => count($list('placements')),
    ];
    $is = [
      'name' => $text('name') !== '' && $text('name') !== self::BLANK_NAME,
      'description' => $text('description') !== '' && $text('description') !== self::BLANK_DESCRIPTION,
      'hexes' => $counts['hexes'] > 0,
      'entry' => $counts['entry_ports'] > 0,
      'default_entry' => $default_entries === 1,
      'contents' => $counts['placements'] > 0,
      'valid' => $validation['is_valid'],
    ];
    $item = static fn(string $id, string $label, bool $complete, string $detail = '', string $group = 'minimum_content'): array
      => compact('id', 'label', 'complete', 'group', 'detail');
    $room_id = $text('room_id');
    $dependency = NULL;
    $flow = NULL;
    $briefs = [];
    $usage = NULL;
    if ($include_relations && $this->dungeons !== NULL && $room_id !== '') {
      $usage = $this->dungeons->roomUsage($room_id);
    }
    if ($include_relations && $this->storylines !== NULL && $room_id !== '') {
      $briefs = $this->storylines->readStoryBriefs('room', $room_id)['storylines'];
      $graphs = $this->storylines->dependencyGraphsForSubject('room', $room_id);
      $flow_facts = $this->dungeons !== NULL ? $this->dungeons->roomFlowFacts($room_id) : [];
      $flow = $this->roomFlowStatus($room_id, $briefs, $graphs, $flow_facts);
      $context_findings = [];
      foreach ((array) ($validation['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
          continue;
        }
        $severity = (string) ($finding['severity'] ?? 'error');
        $code = (string) ($finding['code'] ?? '');
        $path = (string) ($finding['path'] ?? '');
        if ($severity !== 'error'
          || !in_array($code, ['definition_not_found', 'definition_snapshot_unavailable', 'definition_snapshot_invalid'], TRUE)
          || !str_starts_with($path, '/placements/')) {
          continue;
        }
        $mapped = [
          'object_type' => 'room',
          'object_id' => $room_id,
          'code' => $code,
          'path' => $path,
          'severity' => 'error',
          'detail' => (string) ($finding['message'] ?? ''),
        ];
        $target_id = $finding['target_id'] ?? $finding['context']['definition_id'] ?? NULL;
        if (is_string($target_id) && $target_id !== '') {
          $mapped['target_id'] = $target_id;
        }
        $context_findings[] = $mapped;
      }
      $dependency = DependencyCheckProjection::evaluate(
        'room',
        $room_id,
        $graphs,
        $context_findings,
        [
          'na_detail' => 'No storyline links this room yet.',
          'route' => self::FINDING_ROUTES['definition_not_found'],
        ],
      );
    }
    $image = NULL;
    $image_result = NULL;
    if ($this->imageValidation !== NULL && $room_id !== '') {
      $image_state = $this->imageValidation->state('room', $room_id);
      $state = (string) ($image_state['state'] ?? 'fail');
      $reason = (string) ($image_state['reason'] ?? '');
      $image = EditorDraftStatusProjection::check(
        'image:room:' . $room_id,
        'image',
        'Room image linked',
        $state,
        [
          'object_type' => 'room',
          'object_id' => $room_id,
          'detail' => match ($state) {
            'pass' => 'Room image resolves.',
            'warn' => 'No room image yet.',
            'na' => 'Room image check is not applicable.',
            default => 'Room image target is missing.',
          },
          'blocks_publish' => $state === 'fail',
          'counts_toward_completion' => $state !== 'warn',
          'source' => 'object_image_validation',
          'evidence' => $image_state,
          'finding_code' => match ($state) {
            'warn' => 'generated_image_missing',
            'fail' => 'canonical_target_missing',
            default => NULL,
          },
          'route' => 'image_editor',
          'resolution' => 'creative',
        ],
      );
      $image_result = ['state' => $state, 'reason' => $reason];
    }
    $checklist = [
      $item('identity_name', 'Room name', $is['name']),
      $item('identity_description', 'Room description', $is['description']),
      $item('layout_hexes', 'At least one floor hex', $is['hexes'], (string) $counts['hexes']),
      $item('ports_entry', 'At least one entrance', $is['entry'], (string) $counts['entry_ports']),
      $item('ports_default_entry', 'Exactly one default entrance', $is['default_entry'], (string) $default_entries),
      $item('canonical_validation', 'Validation passes', $is['valid'], sprintf('%d errors, %d warnings', $validation['counts']['error'], $validation['counts']['warning']), 'validation'),
    ];
    if ($image !== NULL) {
      $checklist[] = [
        'id' => $image['check_id'],
        'label' => $image['label'],
        'state' => $image['state'],
        'group' => 'validation',
        'detail' => $image['detail'],
        'check_type' => $image['check_type'],
        'counts_toward_completion' => $image['counts_toward_completion'],
        'source' => $image['source'],
        'evidence' => $image['evidence'],
        'finding_code' => $image['finding_code'],
        'route' => $image['route'],
        'resolution' => $image['resolution'],
        'blocks_publish' => $image['blocks_publish'],
      ];
    }
    if ($flow !== NULL) {
      $flow_check = $flow['check'];
      $checklist[] = [
        'id' => $flow_check['check_id'],
        'label' => $flow_check['label'],
        'state' => $flow_check['state'],
        'group' => 'validation',
        'detail' => $flow_check['detail'],
        'check_type' => $flow_check['check_type'],
        'source' => $flow_check['source'],
        'evidence' => $flow_check['evidence'],
        'finding_code' => $flow_check['finding_code'],
        'route' => $flow_check['route'],
        'resolution' => $flow_check['resolution'],
        'blocks_publish' => $flow_check['blocks_publish'],
      ];
    }
    if ($dependency !== NULL) {
      $dependency_check = $dependency['check'];
      $checklist[] = [
        'id' => $dependency_check['check_id'],
        'label' => $dependency_check['label'],
        'state' => $dependency_check['state'],
        'group' => 'validation',
        'detail' => $dependency_check['detail'],
        'check_type' => $dependency_check['check_type'],
        'source' => $dependency_check['source'],
        'evidence' => $dependency_check['evidence'],
        'finding_code' => $dependency_check['finding_code'],
        'route' => $dependency_check['route'],
        'resolution' => $dependency_check['resolution'],
        'blocks_publish' => $dependency_check['blocks_publish'],
      ];
    }
    $contents_checks = [];
    foreach ([$flow, $dependency] as $relation) {
      if ($relation !== NULL) {
        $contents_checks[] = $relation['check'];
      }
    }
    $contents_stage = [
      'label' => 'Contents',
      'checks' => $contents_checks,
      'metrics' => ['placements' => $counts['placements']],
    ];
    if ($contents_checks !== []) {
      $contents_stage['check_ids'] = array_column($contents_checks, 'check_id');
    }
    $result = EditorDraftStatusProjection::project('room-draft-status-v1', $draft, $validation, $checklist, [
      1 => [
        'label' => 'Identity',
        'checks' => $image === NULL
          ? [$is['name'], $is['description']]
          : [$is['name'], $is['description'], $image],
        'check_ids' => $image === NULL
          ? ['identity_name', 'identity_description']
          : ['identity_name', 'identity_description', $image['check_id']],
        'metrics' => ['room_type' => $text('room_type'), 'size_category' => $text('size_category')],
      ],
      2 => [
        'label' => 'Layout',
        'checks' => [$is['hexes']],
        'check_ids' => ['layout_hexes'],
        'metrics' => ['hexes' => $counts['hexes']],
      ],
      3 => [
        'label' => 'Ports',
        'checks' => [$is['entry'], $is['default_entry']],
        'check_ids' => ['ports_entry', 'ports_default_entry'],
        'metrics' => ['entry_ports' => $counts['entry_ports'], 'default_entry_ports' => $default_entries, 'exit_ports' => $counts['exit_ports']],
      ],
      4 => $contents_stage,
      5 => [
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
    if ($flow !== NULL) {
      $result['flow'] = [
        'state' => $flow['state'],
        'counts' => $flow['counts'],
      ];
      if ($flow['state'] === 'fail') {
        $result['canonical_valid'] = FALSE;
        $result['completion_percent'] = min((int) $result['completion_percent'], 99);
      }
    }
    if ($dependency !== NULL) {
      $result['dependency'] = [
        'state' => $dependency['state'],
        'counts' => $dependency['counts'],
      ];
      if ($dependency['state'] === 'fail') {
        $result['canonical_valid'] = FALSE;
        $result['completion_percent'] = min((int) $result['completion_percent'], 99);
      }
    }
    if ($image_result !== NULL) {
      $result['image'] = $image_result;
      if ($image_result['state'] === 'fail') {
        $result['canonical_valid'] = FALSE;
        $result['completion_percent'] = min((int) $result['completion_percent'], 99);
      }
    }
    $result['findings'] = array_values((array) ($validation['findings'] ?? []));
    $result['reviewable_warnings'] = EditorWarningReview::isEditable('room', $draft)
      ? ($this->warningReview?->warnings('room', (string) $draft['draft_id'], $validation) ?? [])
      : [];
    if (!$include_relations) {
      $result['name'] = $text('name');
      $result['next_steps'] = [];
      $result['contents'] = $this->compactRoomContents($room, $validation);
      return $result;
    }

    $result['storylines'] = $this->storylines === NULL || $room_id === '' ? [] : array_map(
      static fn(array $story): array => array_intersect_key($story, array_flip(['draft_id', 'title', 'status'])),
      $briefs,
    );
    // What the editor page names and links to.
    $result['name'] = $text('name');
    $result['dungeons'] = [];
    if ($usage !== NULL) {
      foreach (array_merge($usage['published_dungeons'], $usage['active_dungeon_drafts']) as $dungeon) {
        $result['dungeons'][(string) $dungeon['dungeon_id']] = ['dungeon_id' => (string) $dungeon['dungeon_id'], 'name' => (string) $dungeon['name']];
      }
      $result['dungeons'] = array_values($result['dungeons']);
    }
    // Each definition placed in the room, once, with how many times it appears.
    $contents = [];
    foreach ($list('placements') as $placement) {
      $family = is_array($placement) ? ($placement['definition_ref']['family'] ?? NULL) : NULL;
      $definition_id = is_array($placement) ? ($placement['definition_ref']['definition_id'] ?? NULL) : NULL;
      if (!is_string($family) || !is_string($definition_id) || !in_array($family, CanonicalDefinitionService::FAMILIES, TRUE)) {
        continue;
      }
      $key = $family . ':' . $definition_id;
      if (!isset($contents[$key])) {
        $entry = $this->definitions->catalogEntry($family, $definition_id);
        $contents[$key] = [
          'family' => $family,
          'definition_id' => $definition_id,
          // An id the library does not hold is listed by id; validation reports it.
          'name' => (string) ($entry['label'] ?? $definition_id),
          'category' => (string) ($entry['category'] ?? ''),
          'description' => (string) ($entry['description'] ?? ''),
          'count' => 0,
        ];
      }
      $contents[$key]['count']++;
    }
    usort($contents, static fn(array $a, array $b): int => [$a['family'], $a['name']] <=> [$b['family'], $b['name']]);
    $finding_status = $this->roomContentsValidationStatus($room, $validation);
    foreach ($contents as &$content) {
      $status = $finding_status[$content['family'] . ':' . $content['definition_id']] ?? [
        'error_count' => 0,
        'warning_count' => 0,
      ];
      $content += [
        'error_count' => $status['error_count'],
        'warning_count' => $status['warning_count'],
        'valid' => $status['error_count'] === 0,
      ];
    }
    unset($content);
    $result['contents'] = $contents;
    $result['furnishing_recommendations'] = $this->furnishingRecommendations($room);
    $result['next_steps'] = self::recommendNextAuthoringAction($result);
    return $result;
  }

  /**
   * Summarizes placed definitions, optionally including validation findings.
   */
  public function compactRoomContents(array $room, ?array $validation = NULL): array {
    $finding_status = $validation === NULL ? [] : $this->roomContentsValidationStatus($room, $validation);
    $contents = [];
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
      $key = $family . ':' . $definition_id;
      $snapshot = is_array($placement['definition_snapshot'] ?? NULL) ? $placement['definition_snapshot'] : [];
      $placeable = is_array($snapshot['placeable'] ?? NULL) ? $snapshot['placeable'] : [];
      $payload = is_array($snapshot['payload'] ?? NULL) ? $snapshot['payload'] : [];
      $status = $finding_status[$key] ?? ['error_count' => 0, 'warning_count' => 0];
      $contents[$key] ??= [
        'family' => $family,
        'definition_id' => $definition_id,
        'name' => (string) ($placeable['label'] ?? $payload['name'] ?? $payload['display_name'] ?? $definition_id),
        'category' => (string) ($placeable['category'] ?? $payload['item_type'] ?? $payload['actor_type'] ?? $family),
        'description' => (string) ($placeable['description'] ?? $payload['description'] ?? ''),
        'count' => 0,
      ] + ($validation === NULL ? [] : [
        'error_count' => $status['error_count'],
        'warning_count' => $status['warning_count'],
        'valid' => $status['error_count'] === 0,
      ]);
      $contents[$key]['count']++;
    }
    return array_values($contents);
  }

  private function roomContentsValidationStatus(array $room, array $validation): array {
    $status = [];
    foreach ((array) ($room['placements'] ?? []) as $index => $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $reference = is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [];
      $key = (string) ($reference['family'] ?? '') . ':' . (string) ($reference['definition_id'] ?? '');
      $status[$key] ??= ['error_count' => 0, 'warning_count' => 0];
      foreach ((array) ($validation['findings'] ?? []) as $finding) {
        if (!preg_match('#^/placements/' . $index . '(?:/|$)#', (string) ($finding['path'] ?? ''))) {
          continue;
        }
        $status[$key][($finding['severity'] ?? '') === 'warning' ? 'warning_count' : 'error_count']++;
      }
    }
    return $status;
  }

  /**
   * Validates an immutable published payload without inventing legacy history.
   */
  public function validatePublishedPayload(array $room, string $profile = 'publication'): array {
    return $this->withHistoricalSnapshotFindings($this->validateAggregate($room, $profile), $room);
  }

  /**
   * Owns the single next author action for the Room Editor.
   *
   * @return string[]
   */
  public static function recommendNextAuthoringAction(array $state): array {
    if ($state['status'] === 'published') {
      return ['Open the published room.'];
    }
    if ($state['missing_content'] !== []) {
      $label = $state['missing_content'][0];
      return [match ($label) {
        'Room name' => 'Choose a name for this room.',
        'Room description' => 'Describe this room in one short paragraph.',
        'At least one floor hex' => 'Have the GM lay out the room floor.',
        'At least one entrance' => 'Have the GM add an entrance.',
        'Exactly one default entrance' => 'Choose which entrance is the default.',
        default => throw new \LogicException('room_status_label_unmapped:' . $label),
      }];
    }
    if ($state['error_count'] > 0) {
      return ['Have the GM address the next validation finding.'];
    }
    if (($state['open_warning_count'] ?? $state['warning_count']) > 0) {
      return ['Have the GM address the next validation warning.'];
    }
    if ($state['furnishing_recommendations'] !== []) {
      $labels = array_column(array_slice($state['furnishing_recommendations'], 0, 3), 'label');
      return [sprintf(
        'Before publication, have the GM review the room-fleshing recommendations and place or dismiss: %s.',
        implode(', ', array_filter($labels)),
      )];
    }
    return ['Review the room and check its publication readiness.'];
  }

  /**
   * Supplies actionable furnishing choices whenever validation sees no content.
   *
   * @return array{recommended_features: array, catalog_matches: array}
   */
  public function emptyRoomRecommendations(array $room, ?array $catalog_matches = NULL): array {
    return [
      'recommended_features' => $this->recommendedEmptyRoomFeatures($room),
      'catalog_matches' => array_slice(
        $catalog_matches ?? $this->furnishingRecommendations($room),
        0,
        5,
      ),
    ];
  }

  public function furnishingRecommendations(array $room): array {
    if ($this->definitions === NULL) {
      return [];
    }
    $placements = array_values(array_filter((array) ($room['placements'] ?? []), 'is_array'));
    $placed = [];
    foreach ($placements as $placement) {
      $family = (string) ($placement['definition_ref']['family'] ?? '');
      $id = (string) ($placement['definition_ref']['definition_id'] ?? '');
      if ($family !== '' && $id !== '') {
        $placed[$family . ':' . $id] = TRUE;
      }
    }
    $text = mb_strtolower(trim(
      (string) ($room['name'] ?? '')
      . ' '
      . (string) ($room['description'] ?? '')
      . ' '
      . (string) ($room['room_type'] ?? ''),
    ));
    $tokens = array_values(array_unique(array_filter(
      preg_split('/[^a-z0-9]+/u', $text) ?: [],
      static fn(string $token): bool => strlen($token) >= 4
        && !in_array($token, [
          'room', 'this', 'that', 'with', 'from', 'their', 'there', 'where', 'into',
          'chamber', 'hall', 'floor', 'entrance', 'exit', 'large', 'small', 'medium',
          'bright', 'light', 'stone', 'space', 'inside', 'standing', 'through',
          'rows', 'wait', 'like', 'ordered', 'future', 'hangs', 'pale', 'used',
          'makes', 'made', 'make', 'have', 'hold', 'held', 'sometimes', 'called',
          'which', 'would', 'could', 'also', 'only', 'more', 'than', 'main',
        ], TRUE),
    )));
    $semantic_groups = [
      'wheelwright' => ['wheel', 'wagon', 'cart', 'axle', 'rim', 'timber', 'tool', 'workbench'],
      'cartwright' => ['wheel', 'wagon', 'cart', 'axle', 'rim', 'timber', 'tool', 'workbench'],
      'smith' => ['forge', 'anvil', 'hammer', 'metal', 'tool', 'iron'],
      'tavern' => ['table', 'stool', 'bar', 'bottle', 'barrel', 'tankard', 'hearth'],
      'kitchen' => ['table', 'stove', 'barrel', 'pot', 'pan', 'shelf', 'crate'],
      'library' => ['book', 'shelf', 'desk', 'scroll', 'lectern'],
      'workshop' => ['bench', 'tool', 'rack', 'work', 'timber', 'parts'],
    ];
    foreach ($semantic_groups as $trigger => $related) {
      if (str_contains($text, $trigger)) {
        $tokens = array_values(array_unique(array_merge($tokens, $related)));
      }
    }
    $catalog = [];
    foreach (CanonicalDefinitionService::FAMILIES as $family) {
      $offset = 0;
      do {
        $page = $this->definitions->catalog($family, '', 250, $offset);
        $definitions = array_values(array_filter((array) ($page['definitions'] ?? []), 'is_array'));
        $catalog = array_merge($catalog, $definitions);
        $offset += count($definitions);
      } while ($definitions !== [] && $offset < (int) ($page['total'] ?? $offset));
    }
    $candidates = [];
    $fallback = [];
    foreach (CanonicalDefinitionService::FAMILIES as $family) {
      foreach ($catalog as $entry) {
        if ((string) ($entry['family'] ?? '') !== $family) {
          continue;
        }
        $key = $family . ':' . (string) ($entry['definition_id'] ?? '');
        if (isset($placed[$key]) || trim((string) ($entry['definition_id'] ?? '')) === '') {
          continue;
        }
        $haystack = mb_strtolower(implode(' ', array_filter([
          (string) ($entry['label'] ?? ''),
          (string) ($entry['category'] ?? ''),
          (string) ($entry['description'] ?? ''),
          (string) ($entry['definition_id'] ?? ''),
        ])));
        $haystack_tokens = array_values(array_filter(
          preg_split('/[^a-z0-9]+/u', $haystack) ?: [],
          static fn(string $token): bool => strlen($token) >= 4,
        ));
        $score = count(array_filter(
          $tokens,
          static function (string $token) use ($haystack_tokens): bool {
            $stem = rtrim($token, 's');
            foreach ($haystack_tokens as $candidate) {
              if ($candidate === $token || rtrim($candidate, 's') === $stem) {
                return TRUE;
              }
            }
            return FALSE;
          },
        ));
        $fallback_score = preg_match(
          '/\b(table|chair|bench|rack|shelf|crate|barrel|chest|lantern|brazier|candle)\b/u',
          mb_strtolower((string) ($entry['label'] ?? $entry['definition_id'] ?? '')),
        );
        $minimum_score = $family === 'actor' ? 3 : 1;
        if ($score >= $minimum_score) {
          if ($family === 'actor'
            && preg_match('/\b(guard|worker|merchant|craftsperson|smith|keeper|owner|patron)\b/u', $text) !== 1) {
            continue;
          }
          $candidates[] = $entry + ['recommendation_score' => $score];
        }
        elseif ($fallback_score === 1 && $family !== 'actor') {
          $fallback[] = $entry + ['recommendation_score' => 0];
        }
      }
    }
    usort($candidates, static fn(array $a, array $b): int =>
      [$b['recommendation_score'], $a['label']] <=> [$a['recommendation_score'], $b['label']]);
    usort($fallback, static fn(array $a, array $b): int =>
      [$a['label'], $a['family'], $a['definition_id']] <=> [$b['label'], $b['family'], $b['definition_id']]);
    $selected = [];
    foreach (array_merge($candidates, $fallback) as $entry) {
      $key = (string) $entry['family'] . ':' . (string) $entry['definition_id'];
      if (isset($selected[$key])) {
        continue;
      }
      $selected[$key] = $entry;
      if (count($selected) === 5) {
        break;
      }
    }
    if ($selected === []) {
      return [];
    }
    $selected = array_values($selected);
    $anchors = $this->recommendedPlacementHexes($room, count($selected));
    return array_values(array_map(
      static fn(array $entry, int $index): array => [
        'family' => (string) $entry['family'],
        'definition_id' => (string) $entry['definition_id'],
        'version' => (string) ($entry['version'] ?? ''),
        'label' => (string) ($entry['label'] ?? $entry['definition_id']),
        'category' => (string) ($entry['category'] ?? ''),
        'why' => sprintf(
          'Matches the room name, description, or type: %s.',
          (string) ($entry['description'] ?: $entry['category'] ?: $entry['family']),
        ),
        'anchor_hex' => $anchors[$index] ?? NULL,
      ],
      $selected,
      array_keys($selected),
    ));
  }

  private function recommendedEmptyRoomFeatures(array $room): array {
    $text = mb_strtolower(implode(' ', array_filter([
      (string) ($room['name'] ?? ''),
      (string) ($room['description'] ?? ''),
      (string) ($room['room_type'] ?? ''),
    ])));
    $sets = [
      ['triggers' => ['wheelwright', 'cartwright'], 'features' => [
        'Assembly workbench' => 'Gives the room a clear wheel- and frame-building purpose.',
        'Hanging and bench hand tools' => 'Shows active craft use without inventing a catalog object.',
        'Wheel or axle storage' => 'Adds the large components implied by cart construction.',
        'Timber and metal stock' => 'Provides raw materials and unfinished work around the shop.',
        'Finished cart frame or fallen wheel' => 'Creates a focal object and makes recent work visible.',
      ]],
      ['triggers' => ['smith', 'forge', 'armory'], 'features' => [
        'Forge or brazier' => 'Establishes the heat and working center of the room.',
        'Anvil or workbench' => 'Provides the primary durable work surface.',
        'Hammers and tongs' => 'Signals the tools used at the station.',
        'Metal stock or scrap' => 'Shows materials in progress and supplies the room with texture.',
        'Quenching vessel or rack' => 'Completes the workflow and provides a secondary furnishing.',
      ]],
      ['triggers' => ['tavern', 'inn', 'taproom'], 'features' => [
        'Serving bar' => "Defines the room's main service point.",
        'Tables and seating' => 'Creates social clusters and navigation choices.',
        'Drink storage' => 'Makes barrels, bottles, or crates visibly serve the room.',
        'Hearth or lighting' => 'Provides warmth and a recognizable visual anchor.',
        'Staff or patron activity area' => 'Leaves a purposeful place for occupants.',
      ]],
      ['triggers' => ['library', 'archive', 'study'], 'features' => [
        'Book shelving' => "Establishes the room's storage and subject matter.",
        'Reading table or desk' => 'Creates the primary activity surface.',
        'Lamp or candlelight' => 'Provides a practical light source for study.',
        'Scroll or document rack' => 'Adds a distinct secondary storage form.',
        'Lectern or display stand' => 'Creates a focal point for a significant work.',
      ]],
      ['triggers' => ['kitchen', 'pantry'], 'features' => [
        'Preparation table' => 'Defines the central working surface.',
        'Stove, hearth, or oven' => 'Provides the heat source and main room anchor.',
        'Food or supply storage' => 'Makes sacks, crates, and shelves purposeful.',
        'Pots and cooking tools' => "Shows the room's active use.",
        'Wash basin or waste container' => 'Completes the practical workflow.',
      ]],
    ];
    foreach ($sets as $set) {
      foreach ($set['triggers'] as $trigger) {
        if (str_contains($text, $trigger)) {
          return array_map(
            static fn(string $why, string $label): array => ['label' => $label, 'why' => $why],
            $set['features'],
            array_keys($set['features']),
          );
        }
      }
    }
    $generic = [
      'Primary activity surface' => 'Give the room one clear table, bench, altar, desk, or counter.',
      'Purpose-built storage' => 'Add shelves, a chest, rack, crate, or other storage fitting the room.',
      'Practical hand tool or implement' => 'Use one object that demonstrates what someone does here.',
      'Light source' => 'Add a lamp, brazier, candles, or another grounded light source.',
      'Distinctive focal object' => "Choose one memorable item that supports the room's story or danger.",
    ];
    return array_map(
      static fn(string $why, string $label): array => ['label' => $label, 'why' => $why],
      $generic,
      array_keys($generic),
    );
  }

  private function recommendedPlacementHexes(array $room, int $count): array {
    $hexes = array_values(array_filter((array) ($room['hexes'] ?? []), 'is_array'));
    if ($hexes === [] || $count <= 0) {
      return [];
    }
    $occupied = [];
    foreach ((array) ($room['placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $hex = $placement['anchor_hex'] ?? NULL;
      if (is_array($hex)) {
        $occupied[(int) ($hex['q'] ?? 0) . ':' . (int) ($hex['r'] ?? 0)] = TRUE;
      }
    }
    $available = array_values(array_filter(
      $hexes,
      static fn(array $hex): bool => !isset($occupied[(int) ($hex['q'] ?? 0) . ':' . (int) ($hex['r'] ?? 0)]),
    ));
    if ($available === []) {
      $available = $hexes;
    }
    $center_q = array_sum(array_column($available, 'q')) / count($available);
    $center_r = array_sum(array_column($available, 'r')) / count($available);
    usort($available, static fn(array $a, array $b): int =>
      (abs((int) $a['q'] - $center_q) + abs((int) $a['r'] - $center_r))
      <=> (abs((int) $b['q'] - $center_q) + abs((int) $b['r'] - $center_r)));
    $step = max(1, intdiv(count($available), $count));
    $anchors = [];
    for ($index = 0; $index < $count; $index++) {
      $hex = $available[min(($index * $step), count($available) - 1)];
      $anchors[] = ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
    }
    return $anchors;
  }

  /**
   * Publishes an immutable version and updates canonical materialized columns.
   */
  public function publish(string $draft_id, array $request): array {
    if (!isset($request['expected_revision']) || !is_int($request['expected_revision'])) {
      throw new \InvalidArgumentException('expected_revision_required');
    }
    $version = (string) ($request['version'] ?? '');
    if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
      throw new \InvalidArgumentException('version_invalid');
    }
    $draft = $this->getDraft($draft_id);
    if ((int) $draft['revision'] !== $request['expected_revision']) {
      throw new \RuntimeException('revision_conflict');
    }
    $expected_base = $request['expected_base_version_id'] ?? NULL;
    if ($expected_base !== $draft['base_version_id']) {
      throw new \RuntimeException('base_version_conflict');
    }
    if ($draft['status'] === 'published') {
      $stored = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
        ->fields('d', ['room_payload', 'payload_hash', 'revision', 'status', 'published_version_id'])
        ->condition('draft_id', $draft_id)
        ->execute()->fetchAssoc();
      if (!is_array($stored) || (int) $stored['revision'] !== (int) $draft['revision']
        || $stored['status'] !== 'published' || $stored['published_version_id'] !== $draft['published_version_id']) {
        throw new \RuntimeException('revision_conflict');
      }
      $payload = (string) $stored['room_payload'];
      $hash = hash('sha256', $payload);
      if (!hash_equals((string) $stored['payload_hash'], $hash)) {
        throw new \RuntimeException('published_room_draft_payload_integrity_invalid:' . $draft_id);
      }
      $published_room = $this->loadPublishedPayload((string) $draft['published_version_id']);
      if (($published_room['room_id'] ?? NULL) !== $draft['room_id']) {
        throw new \RuntimeException('published_room_draft_identity_mismatch:' . $draft_id);
      }
      $replay = $this->completeExistingPublicationReplay(
        'dungeoncrawler_content_room_versions',
        'dungeoncrawler_content_rooms',
        'room_id',
        (string) $draft['room_id'],
        $hash,
        'dungeoncrawler_content_room_editor_drafts',
        $draft_id,
        (int) $draft['revision'],
      );
      if ($replay === NULL) {
        throw new \DomainException('draft_not_active');
      }
      return ['room_id' => $draft['room_id'], 'payload_hash' => $hash] + $replay;
    }
    $preparation = $this->preparePublication($draft_id, (int) $request['expected_revision']);
    $draft = $preparation['draft'];
    if (empty($preparation['validation']['is_valid'])) {
      throw new \DomainException('publication_validation_failed');
    }
    $room = $draft['room'];
    // Gaps are working notes of the draft; a published room carries none.
    unset($room['metadata']['placement_gaps']);
    $this->assertStarterFixedDataContract($room);
    $room_id = (string) $room['room_id'];
    if ($room_id === '') {
      throw new \DomainException('room_id_required');
    }
    $encoded = $this->encodeRoom($room);
    $hash = hash('sha256', $encoded);
    $replay = $this->completeExistingPublicationReplay(
      'dungeoncrawler_content_room_versions',
      'dungeoncrawler_content_rooms',
      'room_id',
      $room_id,
      $hash,
      'dungeoncrawler_content_room_editor_drafts',
      $draft_id,
      (int) $draft['revision'],
      [
        'room_payload' => $encoded,
        'payload_hash' => $hash,
        'active_owner_key' => NULL,
      ],
    );
    if ($replay !== NULL) {
      return [
        'room_id' => $room_id,
        'payload_hash' => $hash,
        ...$replay,
      ];
    }
    if ($draft['status'] !== 'active') {
      throw new \DomainException('draft_not_active');
    }
    $validation = [
      'profile' => 'publication',
      'draft_id' => $draft_id,
      'revision' => (int) $draft['revision'],
    ] + $this->validateAggregate($room, 'publication');
    if (!$validation['is_valid']) {
      throw new \DomainException('publication_validation_failed');
    }
    $version_id = $this->uuid->generate();
    $rebased_from_version_id = NULL;
    $transaction = $this->database->startTransaction();
    try {
      $current = $this->database->select('dungeoncrawler_content_rooms', 'r')
        ->fields('r', ['published_version_id'])
        ->condition('room_id', $room_id)
        ->execute()
        ->fetchField();
      $current_base = $current ?: NULL;
      if ($current_base !== $draft['base_version_id']) {
        $previous_base = $this->loadPublishedPayload((string) ($draft['base_version_id'] ?? ''));
        $current_published = $this->loadPublishedPayload((string) ($current_base ?? ''));
        if ($previous_base === NULL
          || $current_published === NULL
          || !$this->draftContainsPublishedChanges($previous_base, $current_published, $room)) {
          throw new \RuntimeException('base_version_conflict');
        }
        $rebased_from_version_id = $draft['base_version_id'];
      }
      $latest_version = $this->database->select('dungeoncrawler_content_room_versions', 'v')
        ->fields('v', ['version'])
        ->condition('room_id', $room_id)
        ->orderBy('published_at', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($latest_version && version_compare($version, (string) $latest_version, '<=')) {
        throw new \DomainException('version_must_increase');
      }
      $duplicate = $this->database->select('dungeoncrawler_content_room_versions', 'v')
        ->fields('v', ['version_id'])
        ->condition('room_id', $room_id)
        ->condition('version', $version)
        ->execute()
        ->fetchField();
      if ($duplicate) {
        throw new \DomainException('version_already_exists');
      }

      $this->capturePublicationItemDefinitions($room);
      $this->database->insert('dungeoncrawler_content_room_versions')
        ->fields([
          'version_id' => $version_id,
          'room_id' => $room_id,
          'version' => $version,
          'schema_version' => 'canonical-room-v1',
          'room_payload' => $encoded,
          'payload_hash' => $hash,
          'catalog_version' => $this->definitions->catalogVersion(),
          'publication_note' => trim((string) ($request['publication_note'] ?? '')),
          'source' => 'room_editor',
          'published_by' => (int) $this->currentUser->id(),
          'published_at' => time(),
        ])
        ->execute();

      [$layout, $contents] = $this->legacyProjection($room);
      $canonical_fields = [
        'name' => $room['name'],
        'description' => $room['description'],
        'environment_tags' => $this->encode($room['metadata']['tags'] ?? []),
        'layout_data' => $this->encode($layout),
        'contents_data' => $this->encode($contents),
        'published_version_id' => $version_id,
        'publication_status' => 'published',
        'updated_by' => (int) $this->currentUser->id(),
        'updated' => time(),
      ];
      $this->database->merge('dungeoncrawler_content_rooms')
        ->key('room_id', $room_id)
        ->fields($canonical_fields)
        ->insertFields($canonical_fields + [
          'room_id' => $room_id,
          'source_room_id' => NULL,
          'created_by' => (int) $this->currentUser->id(),
          'created' => time(),
        ])
        ->execute();
      $affected = $this->database->update('dungeoncrawler_content_room_editor_drafts')
        ->fields([
          'status' => 'published',
          'published_version_id' => $version_id,
          'active_owner_key' => NULL,
          'room_payload' => $encoded,
          'payload_hash' => $hash,
          'updated_at' => time(),
        ])
        ->condition('draft_id', $draft_id)
        ->condition('revision', (int) $draft['revision'])
        ->condition('status', 'active')
        ->execute();
      if ($affected !== 1) {
        throw new \RuntimeException('revision_conflict');
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }

    return [
      'room_id' => $room_id,
      'version_id' => $version_id,
      'version' => $version,
      'payload_hash' => $hash,
      'published_at' => gmdate(DATE_RFC3339),
      'published_by' => (int) $this->currentUser->id(),
      'publication_preparation' => [
        'changed' => $preparation['changed'],
        'changes' => $preparation['changes'],
        'revision' => (int) $preparation['draft']['revision'],
        'valid' => (bool) $preparation['validation']['is_valid'],
        'error_count' => (int) $preparation['validation']['counts']['error'],
        'warning_count' => (int) $preparation['validation']['counts']['warning'],
      ],
      'base_version_id' => $rebased_from_version_id === NULL
        ? $draft['base_version_id']
        : $current_base,
      'rebased_from_version_id' => $rebased_from_version_id,
    ];
  }

  /**
   * Capture item sources atomically with the room that pins them.
   */
  private function capturePublicationItemDefinitions(array $room): void {
    $versions = new CanonicalItemVersionStorage($this->database);
    foreach ((array) ($room['placements'] ?? []) as $placement) {
      $reference = $placement['definition_ref'] ?? [];
      if (($reference['family'] ?? NULL) !== 'item') {
        continue;
      }
      $item_id = (string) ($reference['definition_id'] ?? '');
      $captured = $versions->capture($item_id);
      if ($captured['version'] !== ($reference['version'] ?? NULL)
        || $this->definitions->placementSnapshot('item', $item_id) !== ($placement['definition_snapshot'] ?? NULL)) {
        throw new \DomainException('room_item_definition_revision_conflict:' . $item_id);
      }
    }
  }

  /**
   * Freezes current canonical definitions into one publication payload.
   */
  private function snapshotPlacementDefinitions(array $room): array {
    if (!isset($room['placements']) || !is_array($room['placements'])) {
      $room['placements'] = [];
    }
    foreach ($room['placements'] as &$placement) {
      $family = (string) ($placement['definition_ref']['family'] ?? '');
      $definition_id = (string) ($placement['definition_ref']['definition_id'] ?? '');
      $snapshot = $this->definitions->placementSnapshot($family, $definition_id);
      if ($family === 'obstacle' && ($snapshot['placeable']['footprint'] ?? NULL) !== ($placement['footprint'] ?? NULL)) {
        throw new \DomainException('placement_footprint_stale');
      }
      $placement['definition_ref']['version'] = (string) $snapshot['definition_version'];
      $placement['definition_snapshot'] = $snapshot;
      if ($family === 'actor') {
        $placement['actor_quest_defaults_snapshot'] = CanonicalRoomProjectionService::snapshotActorQuestDefaults($definition_id);
      }
      else {
        unset($placement['actor_quest_defaults_snapshot']);
      }
    }
    unset($placement);
    return $room;
  }

  private function withHistoricalSnapshotFindings(array $validation, array $room): array {
    $findings = [];
    $unavailable = [];
    foreach ((array) ($room['placements'] ?? []) as $index => $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $reference = is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [];
      $snapshot = is_array($placement['definition_snapshot'] ?? NULL) ? $placement['definition_snapshot'] : [];
      if (CanonicalDefinitionService::placementSnapshotMatches(
        $snapshot,
        (string) ($reference['family'] ?? ''),
        (string) ($reference['definition_id'] ?? ''),
        (string) ($reference['version'] ?? ''),
      )) {
        continue;
      }
      $findings[] = $this->finding(
        'definition_snapshot_unavailable',
        "/placements/{$index}/definition_snapshot",
        'Historical definition payload is unavailable; this legacy placement cannot be reconstructed exactly.',
      );
      $unavailable[(int) $index] = TRUE;
    }
    if ($findings === []) {
      return $validation;
    }
    $existing = array_values(array_filter(
      (array) ($validation['findings'] ?? []),
      static function (array $finding) use ($unavailable): bool {
        if (($finding['code'] ?? NULL) !== 'definition_not_found'
          || !preg_match('#^/placements/(\d+)/definition_ref$#', (string) ($finding['path'] ?? ''), $matches)) {
          return TRUE;
        }
        return !isset($unavailable[(int) $matches[1]]);
      },
    ));
    $validation['findings'] = array_merge($existing, $findings);
    $validation['counts'] = array_merge(
      (array) ($validation['counts'] ?? ['error' => 0, 'warning' => 0, 'info' => 0]),
      ['error' => count(array_filter(
        $validation['findings'],
        static fn(array $finding): bool => $finding['severity'] === 'error',
      ))],
    );
    $validation['is_valid'] = FALSE;
    return $validation;
  }

  private function activeOwnedDraft(string $room_id, int $uid): ?array {
    $row = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d')
      ->condition('room_id', $room_id)
      ->condition('created_by', $uid)
      ->condition('status', 'active')
      ->orderBy('updated_at', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * Checks that every upstream published change is already present in a draft.
   *
   * Unchanged data and unrelated draft additions are ignored. A changed,
   * removed, or absent upstream value without an exact draft match is a
   * conflict and publication remains blocked.
   */
  private function draftContainsPublishedChanges(mixed $base, mixed $latest, mixed $draft, string $path = ''): bool {
    if ($base === $latest) {
      return TRUE;
    }
    if (is_array($base) && is_array($latest) && !array_is_list($base) && !array_is_list($latest)) {
      if (!is_array($draft) || array_is_list($draft)) {
        return FALSE;
      }
      $keys = array_values(array_unique(array_merge(array_keys($base), array_keys($latest))));
      foreach ($keys as $key) {
        $base_has = array_key_exists($key, $base);
        $latest_has = array_key_exists($key, $latest);
        $draft_has = array_key_exists($key, $draft);
        if ($base_has && !$latest_has) {
          if ($draft_has) {
            return FALSE;
          }
          continue;
        }
        if (!$latest_has) {
          continue;
        }
        if (!$draft_has || !$this->draftContainsPublishedChanges(
          $base_has ? $base[$key] : NULL,
          $latest[$key],
          $draft[$key],
          $path . '/' . $key,
        )) {
          return FALSE;
        }
      }
      return TRUE;
    }
    if (is_array($base) && is_array($latest)
      && array_is_list($base) && array_is_list($latest)
      && is_array($draft) && array_is_list($draft)) {
      $identity = $this->roomListIdentityResolver($path);
      if ($identity === NULL) {
        return $draft === $latest;
      }
      $base_by_id = $this->indexRoomList($base, $identity);
      $latest_by_id = $this->indexRoomList($latest, $identity);
      $draft_by_id = $this->indexRoomList($draft, $identity);
      if ($base_by_id === NULL || $latest_by_id === NULL || $draft_by_id === NULL) {
        return FALSE;
      }
      foreach ($base_by_id as $id => $item) {
        if (!isset($latest_by_id[$id]) && isset($draft_by_id[$id])) {
          return FALSE;
        }
      }
      foreach ($latest_by_id as $id => $item) {
        if (!isset($draft_by_id[$id])
          || !$this->draftContainsPublishedChanges(
            $base_by_id[$id] ?? NULL,
            $item,
            $draft_by_id[$id],
            $path . '/*',
          )) {
          return FALSE;
        }
      }
      return TRUE;
    }
    return $draft === $latest;
  }

  private function roomListIdentityResolver(string $path): ?callable {
    $bucket = basename($path);
    return match ($bucket) {
      'placements' => static fn(array $item): ?string => is_string($item['instance_id'] ?? NULL)
        ? $item['instance_id']
        : NULL,
      'entry_ports', 'exit_ports' => static fn(array $item): ?string => is_string($item['port_id'] ?? NULL)
        ? $item['port_id']
        : NULL,
      'hexes' => static fn(array $item): ?string => is_int($item['q'] ?? NULL) && is_int($item['r'] ?? NULL)
        ? $item['q'] . ':' . $item['r']
        : NULL,
      'light_sources', 'environmental_effects' => static fn(array $item): ?string => is_string($item['id'] ?? NULL)
        ? $item['id']
        : NULL,
      default => NULL,
    };
  }

  private function indexRoomList(array $items, callable $identity): ?array {
    $indexed = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        return NULL;
      }
      $id = $identity($item);
      if ($id === NULL || $id === '' || isset($indexed[$id])) {
        return NULL;
      }
      $indexed[$id] = $item;
    }
    return $indexed;
  }


  /**
   * Mutates the aggregate for one command.
   */
  private function mutate(array $room, string $type, array $payload, string $draft_id): array {
    switch ($type) {
      case 'set_room_metadata':
        $changes = $payload['changes'] ?? [];
        if (!is_array($changes)) {
          throw new \InvalidArgumentException('metadata_changes_invalid');
        }
        foreach (['room_id', 'name', 'description', 'room_type', 'size_category'] as $field) {
          if (array_key_exists($field, $changes)) {
            $room[$field] = $changes[$field];
          }
        }
        if (array_key_exists('metadata', $changes)) {
          if (!is_array($changes['metadata']) || array_is_list($changes['metadata'])) {
            throw new \InvalidArgumentException('metadata_invalid');
          }
          $room['metadata'] = array_replace_recursive(
            is_array($room['metadata'] ?? NULL) ? $room['metadata'] : [],
            $changes['metadata']
          );
        }
        if (array_key_exists('terrain', $changes)) {
          $terrain = $changes['terrain'];
          if (!is_array($terrain) || array_is_list($terrain)) {
            throw new \InvalidArgumentException('room_terrain_metadata_invalid');
          }
          $room['terrain'] = array_replace_recursive(
            is_array($room['terrain'] ?? NULL) ? $room['terrain'] : [],
            $terrain,
          );
        }
        if (array_key_exists('lighting', $changes)) {
          $lighting = $changes['lighting'];
          if (!is_array($lighting) || array_is_list($lighting)) {
            throw new \InvalidArgumentException('room_lighting_metadata_invalid');
          }
          $room['lighting'] = array_replace_recursive(
            is_array($room['lighting'] ?? NULL) ? $room['lighting'] : [],
            $lighting,
          );
        }
        if (array_key_exists('gameplay_defaults', $changes)) {
          $defaults = $changes['gameplay_defaults'];
          if (!is_array($defaults) || array_is_list($defaults)) {
            throw new \InvalidArgumentException('room_gameplay_defaults_invalid');
          }
          $room['gameplay_defaults'] = array_replace_recursive(
            is_array($room['gameplay_defaults'] ?? NULL) ? $room['gameplay_defaults'] : [],
            $defaults,
          );
        }
        if (array_key_exists('room_id', $changes)) {
          foreach ($room['placements'] as &$placement) {
            $placement['room_id'] = (string) $room['room_id'];
          }
          unset($placement);
        }
        break;

      case 'restore_published_base':
        $version_id = trim((string) ($payload['version_id'] ?? ''));
        if ($version_id === '') {
          throw new \InvalidArgumentException('room_base_version_id_required');
        }
        $published = $this->loadPublishedPayload($version_id);
        if ($published === NULL || (string) ($published['room_id'] ?? '') !== (string) ($room['room_id'] ?? '')) {
          throw new \DomainException('room_base_version_invalid');
        }
        $room = $published;
        break;

      case 'add_hex':
        $hex = $this->normalizeHex($payload['hex'] ?? []);
        if ($this->findHexIndex($room, $hex['q'], $hex['r']) !== NULL) {
          throw new \DomainException('hex_already_exists');
        }
        $room['hexes'][] = $hex;
        break;

      case 'trim_to_room':
        $room = $this->trimRoomToAuthoredHexes($room);
        break;

      case 'set_district_footprint':
        $origin = $payload['h3_origin'] ?? NULL;
        $terrain = $payload['terrain_type'] ?? NULL;
        if (!is_array($origin)
          || (!is_int($origin['latitude'] ?? NULL) && !is_float($origin['latitude'] ?? NULL))
          || (!is_int($origin['longitude'] ?? NULL) && !is_float($origin['longitude'] ?? NULL))
          || !is_string($terrain) || !in_array($terrain, self::TERRAIN_TYPES, TRUE)
          || count($room['entry_ports']) !== 1 || $room['exit_ports'] !== []) {
          throw new \InvalidArgumentException('district_footprint_invalid');
        }
        $anchor = H3SpatialHelper::latLngToH3Index((float) $origin['latitude'], (float) $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
        $hexes = [];
        $previous_hexes = [];
        foreach ($room['hexes'] as $hex) {
          $previous_hexes[$hex['q'] . ':' . $hex['r']] = $hex;
        }
        foreach (H3SpatialHelper::districtTacticalCells($anchor) as $cell) {
          $offset = H3SpatialHelper::h3CellOffset($anchor, $cell);
          $key = $offset['q'] . ':' . $offset['r'];
          $hex = $previous_hexes[$key] ?? ($offset + ['elevation_ft' => 0, 'lighting' => 'bright_light']);
          if (isset($hex['h3_index_res14']) && $hex['h3_index_res14'] !== $cell) {
            throw new \DomainException('district_footprint_existing_h3_mismatch');
          }
          $hex['terrain_type'] = $terrain;
          $hexes[] = $hex;
          unset($previous_hexes[$key]);
        }
        if ($previous_hexes !== []) {
          throw new \DomainException('district_footprint_existing_hex_outside');
        }
        $room['hexes'] = $hexes;
        $room['size_category'] = 'district';
        $room['metadata']['district_footprint_anchor'] = $anchor;
        $room['terrain']['type'] = $terrain;
        $target = RoomPortEdgePolicy::target($room, $room['entry_ports'][0]);
        $room['entry_ports'][0]['hex'] = $target['hex'];
        $room['entry_ports'][0]['edge'] = $target['edge'];
        $room['entry_ports'][0]['arrival_facing'] = ($target['edge'] + 3) % 6;
        break;

      case 'set_street_footprint':
        $hexes = $payload['hexes'] ?? NULL;
        $entry = $payload['entry_hex'] ?? NULL;
        if (isset($payload['reflow'])) {
          $reflow = $payload['reflow'];
          if ($room['room_type'] !== 'street' || !is_array($hexes) || !array_is_list($hexes)
            || $hexes === [] || count($hexes) > self::MAX_STREET_HEXES || !is_array($reflow)
            || !is_array($reflow['objects'] ?? NULL) || !array_is_list($reflow['objects'])
            || !is_array($reflow['ports'] ?? NULL) || !array_is_list($reflow['ports'])) {
            throw new \InvalidArgumentException('street_reflow_invalid');
          }
          $object_moves = [];
          foreach ($reflow['objects'] as $move) {
            $id = $move['instance_id'] ?? NULL;
            $anchor = $move['anchor_hex'] ?? NULL;
            if (!is_string($id) || isset($object_moves[$id]) || !is_array($anchor)
              || !is_int($anchor['q'] ?? NULL) || !is_int($anchor['r'] ?? NULL)) {
              throw new \InvalidArgumentException('street_reflow_object_invalid');
            }
            $object_moves[$id] = ['q' => $anchor['q'], 'r' => $anchor['r']];
          }
          foreach ($room['placements'] as &$placement) {
            $id = $placement['instance_id'];
            if (!isset($object_moves[$id])) {
              throw new \DomainException('street_reflow_object_missing');
            }
            $placement['anchor_hex'] = $object_moves[$id];
            unset($object_moves[$id]);
          }
          unset($placement);
          if ($object_moves !== []) {
            throw new \DomainException('street_reflow_object_unknown');
          }
          $port_moves = [];
          foreach ($reflow['ports'] as $move) {
            $bucket = $move['bucket'] ?? NULL;
            $id = $move['port_id'] ?? NULL;
            if (!in_array($bucket, ['entry_ports', 'exit_ports'], TRUE) || !is_string($id)
              || isset($port_moves[$bucket][$id]) || !is_array($move['hex'] ?? NULL)
              || !is_int($move['hex']['q'] ?? NULL) || !is_int($move['hex']['r'] ?? NULL)
              || !is_int($move['edge'] ?? NULL) || $move['edge'] < 0 || $move['edge'] > 5) {
              throw new \InvalidArgumentException('street_reflow_port_invalid');
            }
            $port_moves[$bucket][$id] = $move;
          }
          foreach (['entry_ports' => TRUE, 'exit_ports' => FALSE] as $bucket => $is_entry) {
            foreach ($room[$bucket] as &$port) {
              $move = $port_moves[$bucket][$port['port_id']] ?? NULL;
              if ($move === NULL) {
                throw new \DomainException('street_reflow_port_missing');
              }
              $port['hex'] = $move['hex'];
              $port['edge'] = $move['edge'];
              $port = $this->normalizePort($port, $is_entry);
              unset($port_moves[$bucket][$port['port_id']]);
            }
            unset($port);
            if (!empty($port_moves[$bucket])) {
              throw new \DomainException('street_reflow_port_unknown');
            }
          }
          $room['hexes'] = array_map(fn(mixed $hex): array => $this->normalizeHex($hex), $hexes);
          break;
        }
        if ($room['room_type'] !== 'street' || !is_array($hexes) || !array_is_list($hexes)
          || $hexes === [] || count($hexes) > self::MAX_STREET_HEXES
          || !is_array($entry) || !is_int($entry['q'] ?? NULL) || !is_int($entry['r'] ?? NULL)
          || $room['placements'] !== [] || $room['exit_ports'] !== []
          || !in_array(array_column($room['entry_ports'], 'port_id'), [['entry-1'], ['street-entry']], TRUE)) {
          throw new \InvalidArgumentException('street_footprint_requires_unplaced_street_with_seed_entry');
        }
        $room['hexes'] = array_map(fn(mixed $hex): array => $this->normalizeHex($hex), $hexes);
        $edges = RoomPortEdgePolicy::openEdges($room, $entry);
        if ($this->findHexIndex($room, $entry['q'], $entry['r']) === NULL || $edges === []) {
          throw new \DomainException('street_footprint_entry_not_on_boundary');
        }
        $edge = RoomPortEdgePolicy::farthestOpenEdgeFromCentroid($room, $entry, $edges);
        $room['entry_ports'] = [[
          'port_id' => 'street-entry',
          'hex' => ['q' => $entry['q'], 'r' => $entry['r']],
          'edge' => $edge,
          'label' => 'Street entrance',
          'arrival_facing' => $edge,
          'is_default' => TRUE,
          'tags' => [],
        ]];
        break;

      case 'remove_hex':
      case 'remove_hexes':
        $hexes = $type === 'remove_hex' ? [$payload['hex'] ?? []] : ($payload['hexes'] ?? NULL);
        if (!is_array($hexes) || !array_is_list($hexes) || $hexes === [] || count($hexes) > 5000) {
          throw new \InvalidArgumentException('hexes_list_invalid');
        }
        $targets = [];
        foreach ($hexes as $hex) {
          if ($type === 'remove_hexes'
            && (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL))) {
            throw new \InvalidArgumentException('hex_coordinate_invalid');
          }
          $q = (int) ($hex['q'] ?? PHP_INT_MAX);
          $r = (int) ($hex['r'] ?? PHP_INT_MAX);
          $key = $q . ':' . $r;
          if (isset($targets[$key])) {
            throw new \DomainException('hex_duplicate');
          }
          $targets[$key] = TRUE;
        }
        $found = [];
        foreach ($room['hexes'] as $hex) {
          if (!is_array($hex)) {
            continue;
          }
          $key = (int) ($hex['q'] ?? PHP_INT_MAX) . ':' . (int) ($hex['r'] ?? PHP_INT_MAX);
          if (isset($targets[$key])) {
            $found[$key] = TRUE;
          }
        }
        if (count($found) !== count($targets)) {
          throw new \DomainException('hex_not_found');
        }
        foreach ($room['placements'] as $placement) {
          foreach (PlacementRules::placementHexes($placement) as $hex) {
            if (isset($targets[$hex['q'] . ':' . $hex['r']])) {
              throw new \DomainException('hex_has_placements');
            }
          }
        }
        foreach (['entry_ports', 'exit_ports'] as $bucket) {
          foreach ($room[$bucket] as $port) {
            $hex = $port['hex'] ?? [];
            if (isset($targets[($hex['q'] ?? '') . ':' . ($hex['r'] ?? '')])) {
              throw new \DomainException('hex_has_ports');
            }
          }
        }
        $remaining = [];
        $pending = $targets;
        foreach ($room['hexes'] as $hex) {
          $key = is_array($hex) ? (int) ($hex['q'] ?? PHP_INT_MAX) . ':' . (int) ($hex['r'] ?? PHP_INT_MAX) : '';
          if (isset($pending[$key])) {
            unset($pending[$key]);
            continue;
          }
          $remaining[] = $hex;
        }
        $room['hexes'] = $remaining;
        break;

      case 'set_hexes_terrain':
        $hexes = $payload['hexes'] ?? NULL;
        if (!is_array($hexes) || $hexes === [] || !array_is_list($hexes) || count($hexes) > 5000) {
          throw new \InvalidArgumentException('hexes_list_invalid');
        }
        $terrain = (string) ($payload['terrain_type'] ?? '');
        if (!in_array($terrain, self::TERRAIN_TYPES, TRUE)) {
          throw new \InvalidArgumentException('terrain_type_invalid');
        }
        foreach ($hexes as $hex) {
          $index = $this->findHexIndex($room, (int) ($hex['q'] ?? PHP_INT_MAX), (int) ($hex['r'] ?? PHP_INT_MAX));
          if ($index === NULL) {
            throw new \DomainException('hex_not_found');
          }
          $room['hexes'][$index]['terrain_type'] = $terrain;
          if (in_array($terrain, self::FLOORLESS_TERRAINS, TRUE)) {
            unset($room['hexes'][$index]['floor_bottom_elevation_ft']);
          }
          else {
            $room['hexes'][$index]['floor_bottom_elevation_ft'] ??= $room['hexes'][$index]['elevation_ft'];
          }
        }
        break;

      case 'set_hex_terrain':
      case 'set_hex_elevation':
      case 'set_hex_properties':
        $q = (int) ($payload['hex']['q'] ?? PHP_INT_MAX);
        $r = (int) ($payload['hex']['r'] ?? PHP_INT_MAX);
        $index = $this->findHexIndex($room, $q, $r);
        if ($index === NULL) {
          throw new \DomainException('hex_not_found');
        }
        $previous_elevation = $room['hexes'][$index]['elevation_ft'] ?? 0;
        $previous_bottom = $room['hexes'][$index]['floor_bottom_elevation_ft'] ?? NULL;
        $room['hexes'][$index] = $this->mergeHexFixedData($room['hexes'][$index], $payload['hex']);
        if ($type === 'set_hex_terrain') {
          $room['hexes'][$index]['terrain_type'] = (string) ($payload['terrain_type'] ?? '');
          if (in_array($room['hexes'][$index]['terrain_type'], self::FLOORLESS_TERRAINS, TRUE)) {
            unset($room['hexes'][$index]['floor_bottom_elevation_ft']);
          }
          else {
            $room['hexes'][$index]['floor_bottom_elevation_ft'] ??= $room['hexes'][$index]['elevation_ft'];
          }
        }
        elseif ($type === 'set_hex_elevation') {
          if (!isset($payload['elevation_ft'])
            || !is_int($payload['elevation_ft'])
            || $payload['elevation_ft'] < -20
            || $payload['elevation_ft'] > 20) {
            throw new \InvalidArgumentException('hex_elevation_invalid');
          }
          if (array_key_exists('floor_bottom_elevation_ft', $payload)
            && (!is_int($payload['floor_bottom_elevation_ft'])
              || $payload['floor_bottom_elevation_ft'] < -20
              || $payload['floor_bottom_elevation_ft'] > 20)) {
            throw new \InvalidArgumentException('hex_floor_bottom_elevation_invalid');
          }
          $room['hexes'][$index]['elevation_ft'] = $payload['elevation_ft'];
          if (!in_array($room['hexes'][$index]['terrain_type'], self::FLOORLESS_TERRAINS, TRUE)) {
            if (array_key_exists('floor_bottom_elevation_ft', $payload)) {
              $room['hexes'][$index]['floor_bottom_elevation_ft'] = $payload['floor_bottom_elevation_ft'];
            }
            elseif (is_int($previous_bottom)) {
              $room['hexes'][$index]['floor_bottom_elevation_ft'] = $payload['elevation_ft'] - ($previous_elevation - $previous_bottom);
            }
            else {
              $room['hexes'][$index]['floor_bottom_elevation_ft'] = $payload['elevation_ft'];
            }
            if (!is_int($room['hexes'][$index]['floor_bottom_elevation_ft'])
              || $room['hexes'][$index]['floor_bottom_elevation_ft'] < -20
              || $room['hexes'][$index]['floor_bottom_elevation_ft'] > 20) {
              throw new \InvalidArgumentException('hex_floor_bottom_elevation_invalid');
            }
          }
        }
        else {
          $changes = $payload['changes'] ?? NULL;
          if (!is_array($changes) || $changes === [] || array_is_list($changes)) {
            throw new \InvalidArgumentException('hex_properties_invalid');
          }
          $unknown = array_diff(array_keys($changes), ['terrain_type', 'elevation_ft', 'lighting']);
          if ($unknown !== []) {
            throw new \InvalidArgumentException('hex_property_unsupported:' . reset($unknown));
          }
          if (array_key_exists('terrain_type', $changes)) {
            if (!is_string($changes['terrain_type']) || !in_array($changes['terrain_type'], self::TERRAIN_TYPES, TRUE)) {
              throw new \InvalidArgumentException('terrain_type_invalid');
            }
            $room['hexes'][$index]['terrain_type'] = $changes['terrain_type'];
            if (in_array($changes['terrain_type'], self::FLOORLESS_TERRAINS, TRUE)) {
              unset($room['hexes'][$index]['floor_bottom_elevation_ft']);
            }
          }
          if (array_key_exists('elevation_ft', $changes)) {
            if (!is_int($changes['elevation_ft']) || $changes['elevation_ft'] < -20 || $changes['elevation_ft'] > 20) {
              throw new \InvalidArgumentException('hex_elevation_invalid');
            }
            $room['hexes'][$index]['elevation_ft'] = $changes['elevation_ft'];
            if (!in_array($room['hexes'][$index]['terrain_type'], self::FLOORLESS_TERRAINS, TRUE)) {
              $room['hexes'][$index]['floor_bottom_elevation_ft'] = $changes['elevation_ft'];
            }
            else {
              unset($room['hexes'][$index]['floor_bottom_elevation_ft']);
            }
          }
          if (array_key_exists('lighting', $changes)) {
            if (!is_string($changes['lighting']) || !in_array($changes['lighting'], self::LIGHTING_LEVELS, TRUE)) {
              throw new \InvalidArgumentException('hex_lighting_invalid');
            }
            $room['hexes'][$index]['lighting'] = $changes['lighting'];
          }
        }
        break;

      case 'place_object':
        $definition = $payload['definition_ref'] ?? [];
        if (!is_array($definition) || !in_array($definition['family'] ?? NULL, CanonicalDefinitionService::FAMILIES, TRUE)) {
          throw new \InvalidArgumentException('definition_ref_invalid');
        }
        $this->definitions->assertDefinitionSelectable((string) $definition['family'], (string) ($definition['definition_id'] ?? ''));
        if (!$this->definitions->definitionExists(
          (string) $definition['family'],
          (string) ($definition['definition_id'] ?? ''),
          (string) ($definition['version'] ?? '1.0.0')
        )) {
          throw new \DomainException('definition_not_found');
        }
        $anchor = $payload['anchor_hex'] ?? [];
        $q = (int) ($anchor['q'] ?? PHP_INT_MAX);
        $r = (int) ($anchor['r'] ?? PHP_INT_MAX);
        if ($this->findHexIndex($room, $q, $r) === NULL) {
          throw new \DomainException('placement_outside_room');
        }
        $family = (string) $definition['family'];
        $instance_id = (string) ($payload['instance_id'] ?? $this->uuid->generate());
        if (!$this->isUuid($instance_id)) {
          throw new \InvalidArgumentException('instance_id_invalid');
        }
        if ($this->findPlacementIndex($room, $instance_id) !== NULL) {
          throw new \DomainException('instance_id_already_exists');
        }
        $placement_elevation = $payload['elevation_ft'] ?? 0;
        if (!is_int($placement_elevation) || $placement_elevation < -20 || $placement_elevation > 20) {
          throw new \InvalidArgumentException('placement_elevation_invalid');
        }
        $candidate = [
          'schema_version' => 'room-placement-v1',
          'instance_id' => $instance_id,
          'definition_ref' => [
            'family' => $family,
            'definition_id' => (string) ($definition['definition_id'] ?? ''),
            'version' => (string) ($definition['version'] ?? '1.0.0'),
          ],
          'room_id' => (string) $room['room_id'],
          'anchor_hex' => ['q' => $q, 'r' => $r],
          'footprint' => $this->definitionFootprint($definition),
          'facing' => max(0, min(5, (int) ($payload['facing'] ?? 0))),
          'elevation_ft' => $placement_elevation,
          'state_defaults' => [],
          'overrides' => is_array($payload['overrides'] ?? NULL) ? $payload['overrides'] : [],
        ];
        $this->assertPlacementFits($room, $candidate);
        $room['placements'][] = $candidate;
        break;

      case 'move_object':
      case 'rotate_object':
      case 'update_object_overrides':
        $index = $this->findPlacementIndex($room, (string) ($payload['instance_id'] ?? ''));
        if ($index === NULL) {
          throw new \DomainException('placement_not_found');
        }
        if ($type === 'move_object') {
          $anchor = $payload['anchor_hex'] ?? [];
          $q = (int) ($anchor['q'] ?? PHP_INT_MAX);
          $r = (int) ($anchor['r'] ?? PHP_INT_MAX);
          if ($this->findHexIndex($room, $q, $r) === NULL) {
            throw new \DomainException('placement_outside_room');
          }
          $candidate = $room['placements'][$index];
          $candidate['anchor_hex'] = ['q' => $q, 'r' => $r];
          $this->assertPlacementFits($room, $candidate, (string) $candidate['instance_id']);
          $room['placements'][$index] = $candidate;
        }
        elseif ($type === 'rotate_object') {
          $candidate = $room['placements'][$index];
          $candidate['facing'] = max(0, min(5, (int) ($payload['facing'] ?? 0)));
          $this->assertPlacementFits($room, $candidate, (string) $candidate['instance_id']);
          $room['placements'][$index] = $candidate;
        }
        else {
          if (!is_array($payload['overrides'] ?? NULL)) {
            throw new \InvalidArgumentException('overrides_invalid');
          }
          $room['placements'][$index]['overrides'] = $payload['overrides'];
        }
        break;

      case 'repin_definition_refs':
        $selected = array_values(array_filter((array) ($payload['instance_ids'] ?? []), 'is_string'));
        $refresh = $this->refreshPlacementDefinitionRefs($room, $selected);
        $room = $refresh['room'];
        break;

      case 'duplicate_object':
        $index = $this->findPlacementIndex($room, (string) ($payload['instance_id'] ?? ''));
        if ($index === NULL) {
          throw new \DomainException('placement_not_found');
        }
        $copy = $room['placements'][$index];
        $this->definitions->assertDefinitionSelectable($copy['definition_ref']['family'], $copy['definition_ref']['definition_id']);
        $new_instance_id = (string) ($payload['new_instance_id'] ?? $this->uuid->generate());
        if (!$this->isUuid($new_instance_id)) {
          throw new \InvalidArgumentException('instance_id_invalid');
        }
        if ($this->findPlacementIndex($room, $new_instance_id) !== NULL) {
          throw new \DomainException('instance_id_already_exists');
        }
        $copy['instance_id'] = $new_instance_id;
        $copy['anchor_hex'] = [
          'q' => (int) ($payload['anchor_hex']['q'] ?? $copy['anchor_hex']['q']),
          'r' => (int) ($payload['anchor_hex']['r'] ?? $copy['anchor_hex']['r']),
        ];
        if ($this->findHexIndex($room, $copy['anchor_hex']['q'], $copy['anchor_hex']['r']) === NULL) {
          throw new \DomainException('placement_outside_room');
        }
        $this->assertPlacementFits($room, $copy);
        $room['placements'][] = $copy;
        break;

      case 'remove_object':
        $index = $this->findPlacementIndex($room, (string) ($payload['instance_id'] ?? ''));
        if ($index === NULL) {
          throw new \DomainException('placement_not_found');
        }
        array_splice($room['placements'], $index, 1);
        break;

      case 'place_objects_bulk':
        $this->placeObjectsBulk($room, $payload);
        break;

      case 'move_objects_bulk':
        $this->moveObjectsBulk($room, $payload);
        break;

      case 'remove_objects_bulk':
        $ids = $this->bulkIds($payload['instance_ids'] ?? NULL, 'instance_ids_invalid');
        foreach ($ids as $instance_id) {
          if ($this->findPlacementIndex($room, $instance_id) === NULL) {
            throw new \DomainException('placement_not_found');
          }
        }
        $room['placements'] = array_values(array_filter(
          $room['placements'],
          static fn(array $placement): bool => !in_array($placement['instance_id'] ?? NULL, $ids, TRUE)
        ));
        break;

      case 'replace_objects_bulk':
        $ids = $this->bulkIds($payload['instance_ids'] ?? NULL, 'instance_ids_invalid');
        $definition = $this->bulkDefinition($payload['definition_ref'] ?? NULL);
        foreach ($ids as $instance_id) {
          $index = $this->findPlacementIndex($room, $instance_id);
          if ($index === NULL) {
            throw new \DomainException('placement_not_found');
          }
          if (!in_array($room['placements'][$index]['definition_ref']['family'] ?? NULL, self::SHAPE_FAMILIES, TRUE)) {
            throw new \DomainException('bulk_family_invalid');
          }
          if ($room['placements'][$index]['definition_ref'] !== $definition) {
            $candidate = $room['placements'][$index];
            $candidate['definition_ref'] = $definition;
            $candidate['footprint'] = $this->definitionFootprint($definition);
            unset($candidate['definition_snapshot']);
            $this->assertPlacementFits($room, $candidate, $instance_id);
            $room['placements'][$index] = $candidate;
          }
        }
        break;

      case 'dismiss_placement_gaps':
        $ids = $this->bulkIds($payload['gap_ids'] ?? NULL, 'gap_ids_invalid');
        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '') {
          throw new \InvalidArgumentException('gap_dismiss_reason_required');
        }
        $known = array_column((array) ($room['metadata']['placement_gaps'] ?? []), 'gap_id');
        foreach ($ids as $gap_id) {
          if (!in_array($gap_id, $known, TRUE)) {
            throw new \DomainException('placement_gap_not_found');
          }
        }
        foreach ($room['metadata']['placement_gaps'] as &$gap) {
          if (in_array($gap['gap_id'], $ids, TRUE)) {
            $gap['status'] = 'dismissed';
            $gap['dismissed_reason'] = $reason;
          }
        }
        unset($gap);
        break;

      case 'add_entry_port':
      case 'add_exit_port':
        $bucket = $type === 'add_entry_port' ? 'entry_ports' : 'exit_ports';
        $port = $payload['port'] ?? NULL;
        if (!is_array($port)) {
          throw new \InvalidArgumentException('port_invalid');
        }
        $port = $this->normalizePort($port, $type === 'add_entry_port');
        foreach ($room[$bucket] as $existing) {
          if (($existing['port_id'] ?? NULL) === $port['port_id']) {
            throw new \DomainException('port_already_exists');
          }
        }
        if ($this->findHexIndex($room, (int) ($port['hex']['q'] ?? PHP_INT_MAX), (int) ($port['hex']['r'] ?? PHP_INT_MAX)) === NULL) {
          throw new \DomainException('port_outside_room');
        }
        $room[$bucket][] = $port;
        break;

      case 'update_entry_port':
      case 'update_exit_port':
      case 'remove_entry_port':
      case 'remove_exit_port':
        $is_entry = str_contains($type, 'entry');
        $bucket = $is_entry ? 'entry_ports' : 'exit_ports';
        $port_id = (string) ($payload['port_id'] ?? '');
        $port_index = NULL;
        foreach ($room[$bucket] as $index => $port) {
          if (($port['port_id'] ?? NULL) === $port_id) {
            $port_index = $index;
            break;
          }
        }
        if ($port_index === NULL) {
          throw new \DomainException('port_not_found');
        }
        if (str_starts_with($type, 'remove_')) {
          if ($is_entry && !empty($room[$bucket][$port_index]['is_default'])) {
            throw new \DomainException('default_entry_cannot_be_removed');
          }
          array_splice($room[$bucket], $port_index, 1);
        }
        else {
          $changes = $payload['changes'] ?? NULL;
          if (!is_array($changes)) {
            throw new \InvalidArgumentException('port_changes_invalid');
          }
          $allowed = $is_entry
            ? ['hex', 'edge', 'label', 'arrival_facing', 'is_default', 'tags']
            : ['hex', 'edge', 'label', 'kind', 'direction', 'default_state', 'destination_hint', 'linked_placement_id', 'requirements', 'tags'];
          foreach ($allowed as $field) {
            if (array_key_exists($field, $changes)) {
              $room[$bucket][$port_index][$field] = $changes[$field];
            }
          }
          $room[$bucket][$port_index] = $this->normalizePort($room[$bucket][$port_index], $is_entry);
          $port_hex = $room[$bucket][$port_index]['hex'];
          if ($this->findHexIndex($room, $port_hex['q'], $port_hex['r']) === NULL) {
            throw new \DomainException('port_outside_room');
          }
          if ($is_entry && !empty($changes['is_default'])) {
            foreach ($room[$bucket] as $index => &$entry) {
              $entry['is_default'] = $index === $port_index;
            }
            unset($entry);
          }
        }
        break;

      case 'undo':
      case 'redo':
        throw new \DomainException('room_command_history_disabled');

      default:
        throw new \InvalidArgumentException('command_type_unsupported');
    }

    return $room;
  }

  /**
   * Performs deterministic aggregate checks.
   */
  /**
   * Validate an aggregate independently of draft persistence.
   */
  public function validateAggregate(array $room, string $profile = 'editing'): array {
    $errors = [];
    $warnings = [];
    $required_fields = [
      'schema_version', 'room_id', 'name', 'description', 'room_type', 'size_category',
      'hexes', 'terrain', 'lighting', 'entry_ports', 'exit_ports', 'placements',
      'environmental_effects', 'gameplay_defaults', 'metadata',
    ];
    foreach ($required_fields as $field) {
      if (!array_key_exists($field, $room)) {
        $errors[] = $this->finding('required_field_missing', '/' . $field, "Missing required field: {$field}.");
      }
    }
    $unknown_fields = array_diff(array_keys($room), $required_fields);
    foreach ($unknown_fields as $field) {
      $errors[] = $this->finding('unknown_room_field', '/' . $field, "Unknown room field: {$field}.");
    }
    if (($room['schema_version'] ?? NULL) !== 'canonical-room-v1') {
      $errors[] = $this->finding('schema_version_invalid', '/schema_version', 'Room schema version must be canonical-room-v1.');
    }
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', (string) ($room['room_id'] ?? ''))) {
      $errors[] = $this->finding('room_id_invalid', '/room_id', 'Room ID must be a canonical lowercase slug.');
    }
    if (!is_string($room['name'] ?? NULL) || mb_strlen($room['name']) < 1 || mb_strlen($room['name']) > 200) {
      $errors[] = $this->finding('room_name_invalid', '/name', 'Room name must contain 1 through 200 characters.');
    }
    if (!is_string($room['description'] ?? NULL) || mb_strlen($room['description']) < 1 || mb_strlen($room['description']) > 2000) {
      $errors[] = $this->finding('room_description_invalid', '/description', 'Room description must contain 1 through 2000 characters.');
    }
    if (!in_array($room['room_type'] ?? NULL, self::ROOM_TYPES, TRUE)) {
      $errors[] = $this->finding('room_type_invalid', '/room_type', 'Room type is not canonical.');
    }
    if (!in_array($room['size_category'] ?? NULL, self::SIZE_CATEGORIES, TRUE)) {
      $errors[] = $this->finding('size_category_invalid', '/size_category', 'Room size category is not canonical.');
    }
    if (!is_array($room['terrain'] ?? NULL) || !in_array($room['terrain']['type'] ?? NULL, self::TERRAIN_TYPES, TRUE)) {
      $errors[] = $this->finding('room_terrain_invalid', '/terrain/type', 'Room terrain default is not canonical.');
    }
    if (!is_array($room['lighting'] ?? NULL)
      || !in_array($room['lighting']['level'] ?? NULL, self::LIGHTING_LEVELS, TRUE)
      || !is_array($room['lighting']['light_sources'] ?? NULL)
      || count($room['lighting']['light_sources'] ?? []) > 20) {
      $errors[] = $this->finding('room_lighting_invalid', '/lighting', 'Room lighting must use a canonical level and at most 20 sources.');
    }
    $hexes = is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [];
    $max_hexes = ($room['room_type'] ?? NULL) === 'street' ? self::MAX_STREET_HEXES : self::MAX_ROOM_HEXES;
    if (count($hexes) < 1 || count($hexes) > $max_hexes) {
      $errors[] = $this->finding('room_hex_count_invalid', '/hexes', sprintf('This room type requires 1 through %d hexes.', $max_hexes));
    }
    $description = is_string($room['description'] ?? NULL) ? trim((string) $room['description']) : '';
    $description_words = $description === '' ? [] : (preg_split('/\s+/u', $description) ?: []);
    if (
      $description === self::BLANK_DESCRIPTION
      || mb_strlen($description) < 40
      || count($description_words) < 8
    ) {
      $errors[] = $this->finding(
        'room_description_insufficient',
        '/description',
        'Room description is too vague for layout review. Describe purpose, atmosphere, key features, occupants, and how the space is used in at least 8 words.',
      );
    }
    $size_category = (string) ($room['size_category'] ?? '');
    $size_range = self::SIZE_HEX_RANGES[$size_category] ?? NULL;
    $is_street = ($room['room_type'] ?? NULL) === 'street';
    if (
      !$is_street
      &&
      $size_range !== NULL
      && (count($hexes) < $size_range[0] || count($hexes) > $size_range[1])
    ) {
      $errors[] = $this->finding(
        'room_geometry_scale_mismatch',
        '/hexes',
        sprintf(
          'Room geometry has %d hexes, which is inconsistent with size category "%s". Expected approximately %d through %d hexes, or choose a more accurate category.',
          count($hexes),
          $size_category,
          $size_range[0],
          $size_range[1],
        ),
      );
    }
    $room_text = mb_strtolower(trim(
      (string) ($room['name'] ?? '') . ' ' . $description . ' ' . (string) ($room['room_type'] ?? ''),
    ));
    $wants_linear = !$is_street
      && preg_match('/\b(corridor|hallway|passage|tunnel|street|alley|bridge)\b/u', $room_text) === 1;
    if ($wants_linear && count($hexes) >= 7) {
      $qs = array_values(array_map(static fn(array $hex): int => (int) ($hex['q'] ?? 0), array_filter($hexes, 'is_array')));
      $rs = array_values(array_map(static fn(array $hex): int => (int) ($hex['r'] ?? 0), array_filter($hexes, 'is_array')));
      if ($qs !== [] && $rs !== []) {
        $span_q = max($qs) - min($qs);
        $span_r = max($rs) - min($rs);
        $longest = max($span_q, $span_r, 1);
        $shortest = max(min($span_q, $span_r), 1);
        if (($longest / $shortest) < 1.6) {
          $errors[] = $this->finding(
            'room_geometry_shape_mismatch',
            '/hexes',
            'Room name, description, or type implies a corridor/street-like space, but the footprint is not meaningfully longer than it is wide.',
          );
        }
      }
    }
    if (count((array) ($room['placements'] ?? [])) > self::MAX_PLACEMENTS) {
      $errors[] = $this->finding('room_placement_count_invalid', '/placements', 'Rooms support at most ' . self::MAX_PLACEMENTS . ' placements.');
    }
    if (
      !$is_street
      &&
      count((array) ($room['placements'] ?? [])) === 0
      && preg_match('/\b(empty|bare|unfurnished|no (?:objects|contents|furnishings)|without (?:objects|contents|furnishings))\b/iu', $description) !== 1
    ) {
      $errors[] = $this->finding(
        'room_empty_description_missing',
        '/description',
        'The room has no placements, but its description does not state that it is empty, bare, or unfurnished. Add that intent explicitly or place appropriate contents.',
        'error',
        $this->emptyRoomRecommendations($room),
      );
    }
    if (count((array) ($room['entry_ports'] ?? [])) > 20) {
      $errors[] = $this->finding('room_entry_port_count_invalid', '/entry_ports', 'Rooms support at most 20 entry ports.');
    }
    if (count((array) ($room['exit_ports'] ?? [])) > 50) {
      $errors[] = $this->finding('room_exit_port_count_invalid', '/exit_ports', 'Rooms support at most 50 exit ports.');
    }
    $coordinates = [];
    foreach ($hexes as $index => $hex) {
      if (!is_array($hex)
        || !is_int($hex['q'] ?? NULL)
        || !is_int($hex['r'] ?? NULL)
        || $hex['q'] < -1000
        || $hex['q'] > 1000
        || $hex['r'] < -1000
        || $hex['r'] > 1000) {
        $errors[] = $this->finding('hex_coordinate_invalid', "/hexes/{$index}", 'Hex coordinates must be integers from -1000 through 1000.');
        continue;
      }
      $key = ($hex['q'] ?? '') . ':' . ($hex['r'] ?? '');
      if (isset($coordinates[$key])) {
        $errors[] = $this->finding('duplicate_hex', "/hexes/{$index}", "Duplicate room hex {$key}.");
      }
      $coordinates[$key] = TRUE;
      if (!in_array($hex['terrain_type'] ?? NULL, self::TERRAIN_TYPES, TRUE)) {
        $errors[] = $this->finding('terrain_type_invalid', "/hexes/{$index}/terrain_type", 'Hex terrain type is not canonical.');
      }
      if (!is_int($hex['elevation_ft'] ?? NULL) || $hex['elevation_ft'] < -20 || $hex['elevation_ft'] > 20) {
        $errors[] = $this->finding('hex_elevation_invalid', "/hexes/{$index}/elevation_ft", 'Hex elevation must be an integer from -20 through 20 feet.');
      }
      if (isset($hex['lighting']) && !in_array($hex['lighting'], self::LIGHTING_LEVELS, TRUE)) {
        $errors[] = $this->finding('hex_lighting_invalid', "/hexes/{$index}/lighting", 'Hex lighting is not canonical.');
      }
    }
    $solid_occupancy = [];
    $infill_occupancy = [];
    foreach ((array) ($room['placements'] ?? []) as $index => $placement) {
      $key = ($placement['anchor_hex']['q'] ?? '') . ':' . ($placement['anchor_hex']['r'] ?? '');
      if (!isset($coordinates[$key])) {
        $errors[] = $this->finding('placement_outside_room', "/placements/{$index}/anchor_hex", 'Placement anchor is outside the room.');
      }
      if (!in_array($placement['definition_ref']['family'] ?? NULL, CanonicalDefinitionService::FAMILIES, TRUE)) {
        $errors[] = $this->finding('placement_family_invalid', "/placements/{$index}/definition_ref/family", 'Placement family is not canonical.');
      }
      if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', (string) ($placement['definition_ref']['definition_id'] ?? ''))
        || !preg_match('/^\d+\.\d+\.\d+$/', (string) ($placement['definition_ref']['version'] ?? ''))) {
        $errors[] = $this->finding('placement_definition_ref_invalid', "/placements/{$index}/definition_ref", 'Placement definition reference must use a canonical ID and semantic version.');
      }
      if (($placement['room_id'] ?? NULL) !== ($room['room_id'] ?? NULL)) {
        $errors[] = $this->finding('placement_room_id_mismatch', "/placements/{$index}/room_id", 'Placement room ID must match its aggregate.');
      }
      if (!is_int($placement['facing'] ?? NULL) || $placement['facing'] < 0 || $placement['facing'] > 5) {
        $errors[] = $this->finding('placement_facing_invalid', "/placements/{$index}/facing", 'Placement facing must be an integer from 0 through 5.');
      }
      if (!is_int($placement['elevation_ft'] ?? NULL) || $placement['elevation_ft'] < -20 || $placement['elevation_ft'] > 20) {
        $errors[] = $this->finding('placement_elevation_invalid', "/placements/{$index}/elevation_ft", 'Placement elevation must be an integer from -20 through 20 feet.');
      }
      if (!is_array($placement['footprint'] ?? NULL)
        || count($placement['footprint'] ?? []) < 1
        || count($placement['footprint'] ?? []) > 500) {
        $errors[] = $this->finding('placement_footprint_invalid', "/placements/{$index}/footprint", 'Placement footprint must contain 1 through 500 coordinates.');
      }
      $family = (string) ($placement['definition_ref']['family'] ?? '');
      $footprint = $placement['footprint'] ?? NULL;
      $anchor = $placement['anchor_hex'] ?? NULL;
      if (is_array($footprint)
        && is_array($anchor)
        && is_int($anchor['q'] ?? NULL)
        && is_int($anchor['r'] ?? NULL)
        && is_int($placement['facing'] ?? NULL)
        && $placement['facing'] >= 0
        && $placement['facing'] <= 5
        && array_reduce($footprint, static fn(bool $valid, $hex): bool => $valid && is_array($hex) && is_int($hex['q'] ?? NULL) && is_int($hex['r'] ?? NULL), TRUE)) {
        foreach (PlacementRules::placementHexes($placement) as $hex) {
          $hex_key = $hex['q'] . ':' . $hex['r'];
          if (!isset($coordinates[$hex_key]) && $hex_key !== $key) {
            $errors[] = $this->finding('placement_outside_room', "/placements/{$index}/footprint", 'Placement footprint extends outside the room.');
          }
          if (in_array($family, ['actor', 'obstacle'], TRUE)) {
            if (isset($solid_occupancy[$hex_key])) {
              $errors[] = $this->finding('placement_collision', "/placements/{$index}/footprint", 'Solid placements cannot share a room hex.');
            }
            $solid_occupancy[$hex_key] = TRUE;
            if ($family === 'obstacle' && count($footprint) > 1) {
              $infill_occupancy[$hex_key] = TRUE;
            }
          }
        }
      }
      $definition_id = (string) ($placement['definition_ref']['definition_id'] ?? '');
      $definition_version = (string) ($placement['definition_ref']['version'] ?? '');
      $snapshot = is_array($placement['definition_snapshot'] ?? NULL)
        ? $placement['definition_snapshot']
        : NULL;
      $portrait_snapshot = $snapshot;
      if ($profile === 'publication' && $family === 'actor' && $portrait_snapshot === NULL) {
        try {
          $portrait_snapshot = $this->definitions->placementSnapshot('actor', $definition_id);
        }
        catch (\OutOfBoundsException) {
          $portrait_snapshot = NULL;
        }
      }
      $snapshot_matches = $snapshot !== NULL && CanonicalDefinitionService::placementSnapshotMatches(
        $snapshot,
        $family,
        $definition_id,
        $definition_version,
      );
      if ($snapshot !== NULL && !$snapshot_matches) {
        $errors[] = $this->finding(
          'definition_snapshot_invalid',
          "/placements/{$index}/definition_snapshot",
          'Embedded placement definition snapshot does not match its immutable reference.',
        );
      }
      if ($profile === 'publication'
        && $family === 'actor'
        && $portrait_snapshot !== NULL
        && trim((string) (
          $portrait_snapshot['payload']['state_data']['portrait'] ?? ''
        )) === '') {
        $errors[] = $this->finding(
          'actor_placement_portrait_missing',
          "/placements/{$index}/definition_snapshot/payload/state_data/portrait",
          'Published actor placements require a canonical portrait.',
        );
      }
      elseif ($profile === 'publication'
        && !$snapshot_matches
        && !$this->definitions->definitionExists($family, $definition_id, $definition_version)) {
        $errors[] = $this->finding(
          'definition_not_found',
          "/placements/{$index}/definition_ref",
          'Pinned placement definition is not available from canonical authority.',
        );
      }
    }
    if (!is_array($room['environmental_effects'] ?? NULL) || count($room['environmental_effects'] ?? []) > 20) {
      $errors[] = $this->finding('environmental_effects_invalid', '/environmental_effects', 'Rooms support at most 20 environmental effects.');
    }
    $tags = $room['metadata']['tags'] ?? NULL;
    if (!is_array($tags)
      || array_filter($tags, static fn($tag): bool => !is_string($tag)) !== []
      || count($tags) > 50
      || count(array_unique($tags)) !== count($tags)) {
      $errors[] = $this->finding('metadata_tags_invalid', '/metadata/tags', 'Room tags must be unique and contain at most 50 values.');
    }
    $ceiling_height = $room['metadata']['ceiling_height_ft'] ?? NULL;
    if ($ceiling_height !== NULL
      && (!is_int($ceiling_height) || $ceiling_height < 1 || $ceiling_height > 200)) {
      $errors[] = $this->finding(
        'room_ceiling_height_invalid',
        '/metadata/ceiling_height_ft',
        'Room ceiling height must be an integer from 1 through 200 feet.',
      );
    }
    if (!is_bool($room['gameplay_defaults']['safe_for_rest'] ?? NULL)
      || !in_array($room['gameplay_defaults']['visibility'] ?? NULL, ['visible', 'hidden'], TRUE)) {
      $errors[] = $this->finding('gameplay_defaults_invalid', '/gameplay_defaults', 'Gameplay defaults must define rest safety and canonical visibility.');
    }
    $instance_ids = [];
    foreach ((array) ($room['placements'] ?? []) as $index => $placement) {
      $instance_id = (string) ($placement['instance_id'] ?? '');
      if (!$this->isUuid($instance_id)) {
        $errors[] = $this->finding('instance_id_invalid', "/placements/{$index}/instance_id", 'Placement instance ID must be a UUID.');
      }
      if (isset($instance_ids[$instance_id])) {
        $errors[] = $this->finding('instance_id_duplicate', "/placements/{$index}/instance_id", 'Placement instance IDs must be unique.');
      }
      $instance_ids[$instance_id] = TRUE;
    }
    foreach (['entry_ports' => TRUE, 'exit_ports' => FALSE] as $bucket => $is_entry) {
      $port_ids = [];
      foreach ((array) ($room[$bucket] ?? []) as $index => $port) {
        try {
          $normalized_port = $this->normalizePort($port, $is_entry);
          $key = $normalized_port['hex']['q'] . ':' . $normalized_port['hex']['r'];
          $outside = RoomPlacementTransformer::neighbor($normalized_port['hex'], $normalized_port['edge']);
          if (isset($infill_occupancy[$key]) || isset($infill_occupancy[$outside['q'] . ':' . $outside['r']])) {
            $errors[] = $this->finding('port_blocked_by_infill', "/{$bucket}/{$index}/hex", 'A building footprint blocks this port or its approach.');
          }
          if (!isset($coordinates[$key])) {
            $errors[] = $this->finding('port_outside_room', "/{$bucket}/{$index}/hex", 'Port anchor is outside the room.');
          }
          else {
            // A port is a doorway through the room boundary. The hex on the
            // far side of its declared edge must therefore lie outside the
            // footprint; otherwise the edge points into the room and the
            // dungeon-level port transform would seal it against a wall.
            // A street's doors may stand anywhere on it: a building placed
            // over the street overrides the hexes it covers.
            $street_door = $bucket === 'exit_ports' && ($room['room_type'] ?? NULL) === 'street';
            if (!$street_door && isset($coordinates[$outside['q'] . ':' . $outside['r']])) {
              $errors[] = $this->finding(
                'port_edge_not_boundary',
                "/{$bucket}/{$index}/edge",
                'Port edge must face out of the room: the neighbouring hex across this edge is inside the footprint.',
                'error',
                ['hex' => $normalized_port['hex'], 'edge' => $normalized_port['edge'], 'blocked_by' => $outside]
              );
            }
          }
          if (isset($port_ids[$normalized_port['port_id']])) {
            $errors[] = $this->finding('port_id_duplicate', "/{$bucket}/{$index}/port_id", 'Port IDs must be unique within their family.');
          }
          $port_ids[$normalized_port['port_id']] = TRUE;
        }
        catch (\InvalidArgumentException) {
          $errors[] = $this->finding('port_invalid', "/{$bucket}/{$index}", 'Port is missing required or valid fields.');
        }
      }
    }
    $open_gaps = [];
    foreach ((array) ($room['metadata']['placement_gaps'] ?? []) as $gap) {
      if (($gap['status'] ?? 'open') === 'open') {
        $open_gaps[(string) $gap['operation_id']][] = $gap;
      }
    }
    foreach ($open_gaps as $operation_id => $gaps) {
      $finding = $this->finding(
        'placement_gap_open',
        '/metadata/placement_gaps',
        sprintf('%d placement%s skipped by "%s" and still open.', count($gaps), count($gaps) === 1 ? '' : 's', $gaps[0]['operation']),
        $profile === 'publication' ? 'error' : 'warning',
        ['operation_id' => $operation_id, 'operation' => $gaps[0]['operation'], 'gap_count' => count($gaps), 'reasons' => array_values(array_unique(array_column($gaps, 'reason')))]
      );
      if ($profile === 'publication') {
        $errors[] = $finding;
      }
      else {
        $warnings[] = $finding;
      }
    }
    $defaults = array_filter((array) ($room['entry_ports'] ?? []), static fn(array $port): bool => !empty($port['is_default']));
    $background = $room['metadata']['background'] ?? NULL;
    if ($background !== NULL && (!is_array($background)
      || !is_string($background['url'] ?? NULL) || trim($background['url']) === ''
      || (isset($background['width']) && (!is_int($background['width']) || $background['width'] < 1))
      || (isset($background['height']) && (!is_int($background['height']) || $background['height'] < 1)))) {
      $errors[] = $this->finding('room_background_invalid', '/metadata/background', 'Room background must have a url and, when given, positive integer width and height.');
    }
    if ($profile === 'publication' && count($defaults) !== 1) {
      $errors[] = $this->finding('default_entry_required', '/entry_ports', 'Published rooms require exactly one default entry.');
    }
    if ($profile === 'publication' && ($room['placements'] ?? []) === []) {
      $warnings[] = $this->finding(
        'room_has_no_placements',
        '/placements',
        'Room has no placeable objects.',
        'warning',
        $this->emptyRoomRecommendations($room),
      );
    }
    return self::validationResult(array_merge($errors, $warnings));
  }

  /**
   * The validation result shape shared with the Dungeon Editor.
   *
   * @return array{is_valid: bool, findings: array, counts: array{error: int, warning: int, info: int}}
   */
  public static function validationResult(array $findings): array {
    $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
    foreach ($findings as $finding) {
      $counts[$finding['severity']]++;
    }
    return [
      'is_valid' => $counts['error'] === 0,
      'findings' => array_values($findings),
      'counts' => $counts,
    ];
  }

  /**
   * The error findings of a validation result.
   */
  public static function errorFindings(array $validation): array {
    return array_values(array_filter(
      $validation['findings'],
      static fn(array $finding): bool => $finding['severity'] === 'error',
    ));
  }

  /**
   * Builds one finding; its route comes from FINDING_ROUTES.
   */
  public static function finding(string $code, string $path, string $message, string $severity = 'error', array $context = []): array {
    return [
      'severity' => $severity,
      'code' => $code,
      'message' => $message,
      'route' => self::FINDING_ROUTES[$code]
        ?? throw new \LogicException('room_finding_route_undeclared:' . $code),
      'stage' => self::stageFor($code),
      'path' => $path,
      'context' => $context,
    ];
  }

  private function blankRoom(): array {
    $anchor = H3SpatialHelper::latLngToH3Index(0.0, 0.0, H3SpatialHelper::TACTICAL_RESOLUTION);
    $hexes = [];
    foreach (H3SpatialHelper::districtTacticalCells($anchor) as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($anchor, $cell);
      $hexes[] = [
        'q' => (int) $offset['q'],
        'r' => (int) $offset['r'],
        'terrain_type' => 'stone_floor',
        'elevation_ft' => 0,
        'lighting' => 'bright_light',
      ];
    }

    usort($hexes, static fn(array $a, array $b): int => [$a['q'], $a['r']] <=> [$b['q'], $b['r']]);
    $entry_hex = $hexes[0];
    return [
      'schema_version' => 'canonical-room-v1',
      'room_id' => 'new-room-' . substr($this->uuid->generate(), 0, 8),
      'name' => self::BLANK_NAME,
      'description' => self::BLANK_DESCRIPTION,
      'room_type' => 'chamber',
      'size_category' => 'gargantuan',
      'hexes' => $hexes,
      'terrain' => ['type' => 'stone_floor'],
      'lighting' => ['level' => 'bright_light', 'light_sources' => []],
      'entry_ports' => [[
        'port_id' => 'entry-1',
        'hex' => ['q' => $entry_hex['q'], 'r' => $entry_hex['r']],
        'edge' => 3,
        'label' => 'Default entry',
        'arrival_facing' => 0,
        'is_default' => TRUE,
        'tags' => [],
      ]],
      'exit_ports' => [],
      'placements' => [],
      'environmental_effects' => [],
      'gameplay_defaults' => ['safe_for_rest' => FALSE, 'visibility' => 'visible'],
      'metadata' => ['tags' => [], 'provenance' => ['source' => 'room_editor']],
    ];
  }

  /**
   * Removes untouched template ground while retaining a valid, connected room.
   */
  private function trimRoomToAuthoredHexes(array $room): array {
    $all = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (is_array($hex) && is_int($hex['q'] ?? NULL) && is_int($hex['r'] ?? NULL)) {
        $all[RoomPlacementTransformer::hexKey($hex)] = $hex;
      }
    }
    if ($all === []) {
      throw new \DomainException('room_trim_no_hexes');
    }
    $keep = [];
    $mark = static function (array $hex) use (&$keep): void {
      $keep[RoomPlacementTransformer::hexKey($hex)] = TRUE;
    };
    foreach ($all as $key => $hex) {
      if (($hex['terrain_type'] ?? 'stone_floor') !== 'stone_floor'
        || (int) ($hex['elevation_ft'] ?? 0) !== 0
        || ($hex['lighting'] ?? 'bright_light') !== 'bright_light') {
        $keep[$key] = TRUE;
      }
    }
    foreach (array_merge((array) ($room['entry_ports'] ?? []), (array) ($room['exit_ports'] ?? [])) as $port) {
      if (is_array($port['hex'] ?? NULL)) {
        $mark($port['hex']);
      }
    }
    foreach ((array) ($room['placements'] ?? []) as $placement) {
      foreach (PlacementRules::placementHexes($placement) as $hex) {
        $mark($hex);
      }
    }
    if ($keep === []) {
      $mark(reset($all));
    }

    $connected = [array_key_first($keep) => TRUE];
    foreach (array_keys($keep) as $target) {
      if (isset($connected[$target])) {
        continue;
      }
      $path = $this->shortestRoomHexPath($target, $connected, $all);
      if ($path === []) {
        throw new \DomainException('room_trim_disconnected:' . $target);
      }
      foreach ($path as $key) {
        $connected[$key] = TRUE;
        $keep[$key] = TRUE;
      }
    }

    $queue = new \SplQueue();
    $seen = $keep;
    foreach (array_keys($keep) as $key) {
      $queue->enqueue($key);
    }
    while (count($keep) < 16 && !$queue->isEmpty()) {
      $key = $queue->dequeue();
      $hex = $all[$key] ?? NULL;
      if (!is_array($hex)) {
        continue;
      }
      for ($edge = 0; $edge < RoomPlacementTransformer::EDGE_COUNT; $edge++) {
        $neighbor = RoomPlacementTransformer::neighbor($hex, $edge);
        $neighbor_key = RoomPlacementTransformer::hexKey($neighbor);
        if (!isset($all[$neighbor_key]) || isset($seen[$neighbor_key])) {
          continue;
        }
        $seen[$neighbor_key] = TRUE;
        $keep[$neighbor_key] = TRUE;
        $queue->enqueue($neighbor_key);
        if (count($keep) >= 16) {
          break;
        }
      }
    }
    $room['hexes'] = array_values(array_filter(
      (array) ($room['hexes'] ?? []),
      static fn(array $hex): bool => isset($keep[RoomPlacementTransformer::hexKey($hex)]),
    ));
    return $room;
  }

  /**
   * @return list<string>
   */
  private function shortestRoomHexPath(string $target, array $connected, array $all): array {
    $queue = new \SplQueue();
    $queue->enqueue($target);
    $previous = [$target => NULL];
    $found = NULL;
    while (!$queue->isEmpty()) {
      $key = $queue->dequeue();
      if (isset($connected[$key])) {
        $found = $key;
        break;
      }
      $hex = $all[$key] ?? NULL;
      if (!is_array($hex)) {
        continue;
      }
      for ($edge = 0; $edge < RoomPlacementTransformer::EDGE_COUNT; $edge++) {
        $next = RoomPlacementTransformer::hexKey(RoomPlacementTransformer::neighbor($hex, $edge));
        if (!isset($all[$next]) || array_key_exists($next, $previous)) {
          continue;
        }
        $previous[$next] = $key;
        $queue->enqueue($next);
      }
    }
    if ($found === NULL) {
      return [];
    }
    $path = [];
    for ($key = $target; $key !== NULL; $key = $previous[$key]) {
      $path[] = $key;
      if ($key === $found) {
        break;
      }
    }
    return array_reverse($path);
  }

  private function normalizeLegacyRoom(array $row): array {
    if (!function_exists('_dungeoncrawler_content_room_editor_legacy_aggregate')) {
      require_once DRUPAL_ROOT . '/' . \Drupal::service('extension.list.module')->getPath('dungeoncrawler_content') . '/dungeoncrawler_content.install';
    }
    return _dungeoncrawler_content_room_editor_legacy_aggregate($row);
  }

  /**
   * Projects an ordered command list against a draft without persisting it.
   *
   * Simulation reuses the same mutation and validation code as applyCommand(),
   * so a previewed plan cannot diverge from what execution would actually do.
   * Nothing is written: no revision bump, no command log entry, no draft row
   * update.
   */
  public function simulateCommands(string $draft_id, array $commands, string $profile = 'editing'): array {
    if ($commands === []) {
      throw new \InvalidArgumentException('command_plan_empty');
    }
    $draft = $this->getDraft($draft_id);
    if ($draft['status'] !== 'active') {
      throw new \DomainException('draft_not_active');
    }

    $room = $draft['room'];
    $steps = [];
    foreach (array_values($commands) as $index => $command) {
      $step = $index + 1;
      if (!is_array($command)) {
        throw new \InvalidArgumentException(sprintf('command_step_invalid:%d', $step));
      }
      $type = (string) ($command['type'] ?? '');
      if ($type === '') {
        throw new \InvalidArgumentException(sprintf('command_step_type_required:%d', $step));
      }
      $payload = $command['payload'] ?? NULL;
      if (!is_array($payload)) {
        throw new \InvalidArgumentException(sprintf('command_step_payload_invalid:%d', $step));
      }
      try {
        $candidate = $this->mutate($room, $type, $payload, $draft_id);
        $this->assertNoIntroducedValidationErrors($room, $candidate);
        $room = $candidate;
        $steps[] = ['step' => $step, 'command_type' => $type, 'applies' => TRUE, 'error' => NULL];
      }
      catch (\Throwable $exception) {
        $steps[] = [
          'step' => $step,
          'command_type' => $type,
          'applies' => FALSE,
          'error' => $exception->getMessage(),
        ];
        break;
      }
    }

    $blocked = array_values(array_filter($steps, static fn(array $s): bool => !$s['applies']));
    $validation = $blocked === [] ? $this->validateAggregate($room, $profile) : self::validationResult([]);

    return [
      'draft_id' => $draft_id,
      'base_revision' => (int) $draft['revision'],
      'projected_revision' => (int) $draft['revision'] + count(array_filter($steps, static fn(array $s): bool => $s['applies'])),
      'applies_cleanly' => $blocked === [],
      'steps' => $steps,
      'projected_room' => $room,
      'validation' => ['profile' => $profile, 'is_valid' => $blocked === [] && $validation['is_valid']] + $validation,
    ];
  }

  /**
   * Rejects a command only when its result introduces new validation errors.
   */
  private function assertNoIntroducedValidationErrors(array $before, array $after): void {
    $introduced = $this->introducedValidationErrors($before, $after);
    if ($introduced !== []) {
      throw new RoomCommandRejectedException((string) $introduced[0]['code'], $introduced);
    }
  }

  /**
   * Validation errors in $after not already present in $before.
   *
   * Error identity is the public editor contract tuple: code plus path. The
   * complete validation result still reports every finding to readers; this
   * method only controls whether one mutation is allowed to proceed.
   */
  private function introducedValidationErrors(array $before, array $after): array {
    $existing = [];
    foreach (self::errorFindings($this->validateAggregate($before)) as $error) {
      $existing[$this->validationErrorKey($error)] = TRUE;
    }

    $introduced = [];
    foreach (self::errorFindings($this->validateAggregate($after)) as $error) {
      if (!isset($existing[$this->validationErrorKey($error)])) {
        $introduced[] = $error;
      }
    }
    return $introduced;
  }

  private function validationErrorKey(array $error): string {
    return (string) ($error['code'] ?? '') . "\n" . (string) ($error['path'] ?? '');
  }

  /**
   * Returns the currently published canonical aggregate for one room.
   */
  public function publishedRoom(string $room_id): ?array {
    $version_id = $this->publishedRoomVersionId($room_id);
    if ($version_id === NULL) {
      return NULL;
    }
    $room = $this->loadPublishedPayload($version_id);
    if ($room === NULL || ($room['room_id'] ?? NULL) !== $room_id) {
      throw new \RuntimeException('published_room_version_mismatch:' . $room_id);
    }
    return $room;
  }

  public function publishedRoomVersionId(string $room_id): ?string {
    if ($room_id === '') {
      throw new \InvalidArgumentException('room_id_required');
    }
    $rows = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'published_version_id'])
      ->condition('room_id', $room_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    if (count($rows) !== 1 || $rows[0]['room_id'] !== $room_id) {
      throw new \RuntimeException('published_room_identity_invalid:' . $room_id);
    }
    $version_id = $rows[0]['published_version_id'];
    if ($version_id === NULL || $version_id === '') {
      return NULL;
    }
    return (string) $version_id;
  }

  /**
   * Loads one immutable published room revision for exact draft restoration.
   */
  public function publishedVersionPayload(string $version_id): ?array {
    return $this->loadPublishedPayload($version_id);
  }

  public function history(string $room_id): array {
    $room_id = trim($room_id);
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $room_id)) {
      throw new \InvalidArgumentException('room_id_invalid');
    }
    $draft_query = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d', ['draft_id', 'revision', 'status', 'updated_at'])
      ->condition('room_id', $room_id)
      ->orderBy('updated_at', 'DESC')
      ->range(0, 5);
    if (!$this->currentUser->hasPermission('administer dungeoncrawler content')
      && !$this->currentUser->hasPermission('publish canonical dungeoncrawler rooms')) {
      $draft_query->condition('created_by', (int) $this->currentUser->id());
    }
    $drafts = array_map(
      static fn(array $draft): array => [
        'kind' => 'draft',
        'id' => (string) $draft['draft_id'],
        'label' => sprintf('Draft revision %d · %s', (int) $draft['revision'], (string) $draft['status']),
        'updated_at' => (int) $draft['updated_at'],
      ],
      $draft_query->execute()->fetchAll(\PDO::FETCH_ASSOC),
    );
    $current = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['published_version_id'])
      ->condition('room_id', $room_id)
      ->execute()
      ->fetchField();
    $version = $current
      ? $this->database->select('dungeoncrawler_content_room_versions', 'v')
        ->fields('v', ['version_id', 'version', 'published_at', 'publication_note'])
        ->condition('version_id', (string) $current)
        ->condition('room_id', $room_id)
        ->execute()
        ->fetchAssoc()
      : FALSE;
    return [
      'room_id' => $room_id,
      'items' => array_merge($drafts, is_array($version) ? [[
          'kind' => 'published_version',
          'id' => (string) $version['version_id'],
          'label' => sprintf('Version %s · current', (string) $version['version']),
          'published_at' => (int) $version['published_at'],
          'note' => (string) ($version['publication_note'] ?? ''),
        ]] : []),
    ];
  }

  /**
   * Returns the published version string of a room, or NULL when unpublished.
   */
  public function publishedVersion(string $room_id): ?string {
    $query = $this->database->select('dungeoncrawler_content_rooms', 'r');
    $query->innerJoin('dungeoncrawler_content_room_versions', 'v', 'v.version_id = r.published_version_id');
    $query->fields('v', ['version']);
    $query->condition('r.room_id', $room_id);
    $version = $query->execute()->fetchField();
    return $version ? (string) $version : NULL;
  }

  private function loadPublishedPayload(?string $version_id): ?array {
    if (!$version_id) {
      return NULL;
    }
    $rows = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['version_id', 'room_id', 'published_at', 'room_payload', 'payload_hash'])
      ->condition('version_id', $version_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    if (count($rows) !== 1) {
      throw new \RuntimeException('published_room_version_identity_invalid:' . $version_id);
    }
    return self::decodePublishedRoomSource($version_id, $rows[0]);
  }

  /**
   * Validates a published-room row; callers must establish its provenance.
   */
  public static function decodePublishedRoomSource(string $version_id, array $row): array {
    if ($version_id === '' || ($row['version_id'] ?? NULL) !== $version_id
      || (int) ($row['published_at'] ?? 0) <= 0
      || !is_string($row['room_id'] ?? NULL) || $row['room_id'] === ''
      || !is_string($row['room_payload'] ?? NULL) || !is_string($row['payload_hash'] ?? NULL)) {
      throw new \RuntimeException('published_room_version_identity_invalid:' . $version_id);
    }
    $payload = (string) $row['room_payload'];
    if (!hash_equals((string) $row['payload_hash'], hash('sha256', $payload))) {
      throw new \RuntimeException('published_room_payload_integrity_invalid:' . $version_id);
    }
    $room = json_decode($payload, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($room) || ($room['room_id'] ?? NULL) !== $row['room_id']) {
      throw new \RuntimeException('published_room_identity_mismatch:' . $version_id);
    }
    return $room;
  }

  private function decodeDraft(array $row): array {
    return [
      'schema_version' => 'room-editor-draft-v1',
      'draft_id' => $row['draft_id'],
      'room_id' => $row['room_id'],
      'base_version_id' => $row['base_version_id'],
      'revision' => (int) $row['revision'],
      'status' => $row['status'],
      'room' => json_decode($row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR),
      'payload_hash' => $row['payload_hash'],
      'created_by' => (int) $row['created_by'],
      'updated_by' => (int) $row['updated_by'],
      'created_at' => gmdate(DATE_RFC3339, (int) $row['created_at']),
      'updated_at' => gmdate(DATE_RFC3339, (int) $row['updated_at']),
      'published_version_id' => $row['published_version_id'],
    ];
  }

  private function loadLatestPublishedDraftRow(string $room_id): ?array {
    $row = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d')
      ->condition('room_id', $room_id)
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

  private function loadDraftRow(string $draft_id): array {
    if (!$this->isUuid($draft_id)) {
      throw new \InvalidArgumentException('draft_id_invalid');
    }
    $row = $this->database->select('dungeoncrawler_content_room_editor_drafts', 'd')
      ->fields('d')
      ->condition('draft_id', $draft_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \OutOfBoundsException('draft_not_found');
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
      && is_array($run['validation'] ?? NULL)
      && is_array($run['status'] ?? NULL)) {
      return $run;
    }
    $draft = $this->decodeDraft($row);
    $validation = [
      'schema_version' => 'room-editor-validation-result-v1',
      'profile' => $profile,
      'draft_id' => $draft['draft_id'],
      'revision' => (int) $draft['revision'],
    ] + $this->validateAggregate($draft['room'], $profile) + [
      'validated_at' => gmdate(DATE_RFC3339),
    ];
    $status = $this->summarizeDraftState($draft, $validation, FALSE);
    $this->storeValidationRun($draft, $profile, $validation, $status);
    return [
      'revision' => (int) $draft['revision'],
      'profile' => $profile,
      'payload_hash' => (string) $draft['payload_hash'],
      'validated_at' => $validation['validated_at'],
      'validation' => $validation,
      'status' => $status,
    ];
  }

  private function storeValidationRun(array $draft, string $profile, array $validation, array $status): void {
    $this->database->update('dungeoncrawler_content_room_editor_drafts')
      ->fields(['last_validation_run' => json_encode([
        'rules_version' => self::VALIDATION_RULES_VERSION,
        'status_projection_version' => EditorDraftStatusProjection::STATUS_PROJECTION_VERSION,
        'revision' => (int) $draft['revision'],
        'profile' => $profile,
        'payload_hash' => (string) $draft['payload_hash'],
        'validated_at' => gmdate(DATE_RFC3339),
        'validation' => $validation,
        'status' => $status,
      ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
      ->condition('draft_id', $draft['draft_id'])
      ->condition('revision', (int) $draft['revision'])
      ->condition('payload_hash', $draft['payload_hash'])
      ->execute();
  }

  private function assertDraftAccess(array $row): void {
    if ((int) $row['created_by'] !== (int) $this->currentUser->id()
      && !$this->currentUser->hasPermission('administer dungeoncrawler content')
      && !$this->currentUser->hasPermission('publish canonical dungeoncrawler rooms')) {
      throw new \UnexpectedValueException('draft_access_denied');
    }
  }

  private function normalizeHex(mixed $hex): array {
    if (!is_array($hex) || !isset($hex['q'], $hex['r'])) {
      throw new \InvalidArgumentException('hex_invalid');
    }
    $elevation = $hex['elevation_ft'] ?? 0;
    if (!is_int($elevation) || $elevation < -20 || $elevation > 20) {
      throw new \InvalidArgumentException('hex_elevation_invalid');
    }
    $normalized = [
      'q' => max(-1000, min(1000, (int) $hex['q'])),
      'r' => max(-1000, min(1000, (int) $hex['r'])),
      'terrain_type' => (string) ($hex['terrain_type'] ?? 'stone_floor'),
      'elevation_ft' => $elevation,
      'lighting' => (string) ($hex['lighting'] ?? 'bright_light'),
    ];
    foreach ([
      'h3_index_res14',
      'h3_index',
      'lat',
      'lng',
      'is_entry',
      'is_discovered',
      'is_visible',
      'movement_cost',
      'elevation',
      'objects',
      'metadata',
    ] as $field) {
      if (array_key_exists($field, $hex)) {
        $normalized[$field] = $hex[$field];
      }
    }
    return $normalized;
  }

  private function mergeHexFixedData(array $hex, mixed $source): array {
    if (!is_array($source)) {
      throw new \InvalidArgumentException('hex_invalid');
    }
    foreach ([
      'h3_index_res14',
      'h3_index',
      'lat',
      'lng',
      'is_entry',
      'is_discovered',
      'is_visible',
      'movement_cost',
      'elevation',
      'lighting',
      'objects',
      'metadata',
    ] as $field) {
      if (array_key_exists($field, $source)) {
        $hex[$field] = $source[$field];
      }
    }
    return $hex;
  }

  /**
   * Enforce hard starter-room fixed-data invariants at publication.
   */
  private function assertStarterFixedDataContract(array $room): void {
    $room_id = trim((string) ($room['room_id'] ?? ''));
    if ($room_id !== 'tavern_entrance' && $room_id !== 'tpl_room_absalom_streets') {
      return;
    }

    $hexes = is_array($room['hexes'] ?? NULL) ? $room['hexes'] : [];
    foreach ($hexes as $index => $hex) {
      if (!is_array($hex)) {
        throw new \DomainException('starter_room_hex_invalid');
      }
      $h3 = trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''));
      if ($h3 === '') {
        throw new \DomainException('starter_room_h3_required');
      }
    }

    if ($room_id === 'tavern_entrance') {
      $exit_ports = is_array($room['exit_ports'] ?? NULL) ? $room['exit_ports'] : [];
      $has_absalom_streets_exit = FALSE;
      foreach ($exit_ports as $port) {
        if (!is_array($port)) {
          continue;
        }
        if (trim((string) ($port['destination_hint'] ?? '')) === 'tpl_room_absalom_streets') {
          $has_absalom_streets_exit = TRUE;
          break;
        }
      }
      if (!$has_absalom_streets_exit) {
        throw new \DomainException('starter_room_exit_target_required');
      }
    }
  }

  private function normalizePort(array $port, bool $is_entry): array {
    $required = $is_entry
      ? ['port_id', 'hex', 'edge', 'label', 'arrival_facing', 'is_default', 'tags']
      : ['port_id', 'hex', 'edge', 'label', 'kind', 'direction', 'default_state', 'destination_hint', 'linked_placement_id', 'requirements', 'tags'];
    foreach ($required as $field) {
      if (!array_key_exists($field, $port)) {
        throw new \InvalidArgumentException('port_invalid');
      }
    }
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', (string) $port['port_id'])
      || !is_array($port['hex'])
      || !isset($port['hex']['q'], $port['hex']['r'])
      || !is_int($port['hex']['q'])
      || !is_int($port['hex']['r'])
      || $port['hex']['q'] < -1000
      || $port['hex']['q'] > 1000
      || $port['hex']['r'] < -1000
      || $port['hex']['r'] > 1000
      || !is_string($port['label'])
      || trim($port['label']) === ''
      || mb_strlen(trim($port['label'])) > 200
      || !is_array($port['tags'])
      || array_filter($port['tags'], static fn($tag): bool => !is_string($tag)) !== []
      || count(array_unique($port['tags'])) !== count($port['tags'])
      || !is_int($port['edge'])
      || $port['edge'] < 0
      || $port['edge'] > 5) {
      throw new \InvalidArgumentException('port_invalid');
    }
    $port['hex'] = ['q' => $port['hex']['q'], 'r' => $port['hex']['r']];
    $port['label'] = trim($port['label']);
    $port['tags'] = array_values($port['tags']);
    if ($is_entry) {
      if (!is_int($port['arrival_facing'])
        || $port['arrival_facing'] < 0
        || $port['arrival_facing'] > 5
        || !is_bool($port['is_default'])) {
        throw new \InvalidArgumentException('port_invalid');
      }
    }
    elseif (!in_array($port['kind'], ['hallway', 'archway', 'door', 'hatch', 'portcullis', 'secret_door', 'magical_barrier', 'collapsed', 'bridge', 'stairs', 'one_way_drop'], TRUE)
      || !in_array($port['direction'], ['bidirectional', 'one_way'], TRUE)
      || !in_array($port['default_state'], ['open', 'closed', 'locked', 'barred', 'trapped', 'triggered', 'destroyed'], TRUE)
      || !is_array($port['requirements'])
      || (!is_null($port['destination_hint']) && !is_string($port['destination_hint']))
      || (is_string($port['destination_hint']) && mb_strlen($port['destination_hint']) > 200)
      || (!is_null($port['linked_placement_id']) && (!is_string($port['linked_placement_id']) || !$this->isUuid($port['linked_placement_id'])))) {
      throw new \InvalidArgumentException('port_invalid');
    }
    return $port;
  }

  /**
   * @return list<string>
   */
  private function bulkIds(mixed $ids, string $error): array {
    if (!is_array($ids) || $ids === [] || !array_is_list($ids) || count($ids) > self::MAX_BULK) {
      throw new \InvalidArgumentException($error);
    }
    foreach ($ids as $id) {
      if (!is_string($id) || $id === '') {
        throw new \InvalidArgumentException($error);
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * Validates a definition a shape may place and returns its normal form.
   */
  private function bulkDefinition(mixed $definition): array {
    if (!is_array($definition) || !in_array($definition['family'] ?? NULL, self::SHAPE_FAMILIES, TRUE)) {
      throw new \InvalidArgumentException('bulk_family_invalid');
    }
    $family = (string) $definition['family'];
    $id = (string) ($definition['definition_id'] ?? '');
    $version = (string) ($definition['version'] ?? '1.0.0');
    $this->definitions->assertDefinitionSelectable($family, $id);
    if (!$this->definitions->definitionExists($family, $id, $version)) {
      throw new \DomainException('definition_not_found');
    }
    return ['family' => $family, 'definition_id' => $id, 'version' => $version];
  }

  /**
   * Records, updates or clears one gap on the draft.
   *
   * A gap an item already carries is updated in place on failure and removed
   * on success, so retrying never duplicates it.
   */
  private function settleGap(array &$room, array $item, string $operation, string $operation_id, ?array $refusal, array $facts): void {
    $gaps = array_values((array) ($room['metadata']['placement_gaps'] ?? []));
    $gap_id = isset($item['gap_id']) ? (string) $item['gap_id'] : NULL;
    $position = NULL;
    if ($gap_id !== NULL) {
      foreach ($gaps as $i => $gap) {
        if (($gap['gap_id'] ?? NULL) === $gap_id && ($gap['status'] ?? 'open') === 'open') {
          $position = $i;
        }
      }
      if ($position === NULL) {
        throw new \DomainException('placement_gap_not_found');
      }
    }
    if ($refusal === NULL) {
      if ($position !== NULL) {
        array_splice($gaps, $position, 1);
      }
    }
    else {
      $row = [
        'gap_id' => $gap_id ?? $this->uuid->generate(),
        'operation' => $operation,
        'operation_id' => $operation_id,
        'status' => 'open',
        'reason' => $refusal['reason'],
        'blocker' => $refusal['blocker'],
      ] + $facts;
      if ($position !== NULL) {
        $row['operation'] = $gaps[$position]['operation'];
        $row['operation_id'] = $gaps[$position]['operation_id'];
        $gaps[$position] = $row;
      }
      else {
        $gaps[] = $row;
      }
    }
    if ($gaps === [] && !isset($room['metadata']['placement_gaps'])) {
      return;
    }
    $room['metadata']['placement_gaps'] = $gaps;
  }

  private function bulkOperation(array $payload): array {
    $operation = (string) ($payload['operation'] ?? 'place_objects');
    if (!preg_match('/^[a-z][a-z0-9_]{0,39}$/', $operation)) {
      throw new \InvalidArgumentException('operation_invalid');
    }
    $operation_id = (string) ($payload['operation_id'] ?? $this->uuid->generate());
    if (!$this->isUuid($operation_id)) {
      throw new \InvalidArgumentException('operation_id_invalid');
    }
    return [$operation, $operation_id];
  }

  private function bulkItems(array $payload): array {
    $items = $payload['items'] ?? NULL;
    if (!is_array($items) || $items === [] || !array_is_list($items) || count($items) > self::MAX_BULK) {
      throw new \InvalidArgumentException('bulk_items_invalid');
    }
    return $items;
  }

  /**
   * Places many obstacles or items; a hex that cannot take one is skipped and
   * recorded as a gap instead of stopping the command.
   */
  private function placeObjectsBulk(array &$room, array $payload): void {
    $district = NULL;
    if (isset($payload['district_draft_id'])) {
      if (!is_string($payload['district_draft_id']) || !is_int($payload['district_revision'] ?? NULL)) {
        throw new \InvalidArgumentException('district_infill_revision_invalid');
      }
      $locked = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
        ->fields('d', ['revision', 'status'])
        ->condition('draft_id', $payload['district_draft_id'])
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!$locked || $locked['status'] !== 'active' || (int) $locked['revision'] !== $payload['district_revision']) {
        throw new \DomainException('district_infill_draft_changed');
      }
      $district = $this->describeDistrictDraft($payload['district_draft_id']);
      if (($district['revision'] ?? NULL) !== $payload['district_revision']) {
        throw new \DomainException('district_infill_draft_changed');
      }
    }
    [$operation, $operation_id] = $this->bulkOperation($payload);
    $items = $this->bulkItems($payload);
    $terrain = PlacementRules::terrainByHex($room);
    $clear = PlacementRules::keptClear($room, $payload);
    $occupied = PlacementRules::solidOccupancy($room);
    $definitions = [];
    $footprints = [];
    if ($district !== NULL) {
      $infill_definitions = [];
      $infill_items = [];
      foreach ($items as $item) {
        if (!is_array($item) || !is_int($item['anchor_hex']['q'] ?? NULL) || !is_int($item['anchor_hex']['r'] ?? NULL)) {
          throw new \InvalidArgumentException('bulk_item_invalid');
        }
        $raw_ref = $item['definition_ref'] ?? NULL;
        $cache_key = is_array($raw_ref) ? json_encode($raw_ref) : '';
        $definitions[$cache_key] ??= $this->bulkDefinition($raw_ref);
        $ref = $definitions[$cache_key];
        if ($ref['family'] !== 'obstacle') {
          throw new \InvalidArgumentException('district_infill_requires_obstacles');
        }
        $key = $ref['family'] . ':' . $ref['definition_id'] . ':' . $ref['version'];
        $footprints[$cache_key] ??= $this->definitionFootprint($ref);
        $infill_definitions[$key] ??= ['footprint' => $footprints[$cache_key]];
        $infill_items[] = [
          'definition_ref' => $ref,
          'anchor_hex' => $item['anchor_hex'],
          'facing' => max(0, min(5, (int) ($item['facing'] ?? 0))),
        ];
      }
      $preview = DistrictInfillPlanner::plan($room, $district, $infill_items, $infill_definitions, (array) ($payload['keep_clear'] ?? []));
      if ($preview['rejected'] !== []) {
        throw new \DomainException('district_infill_plan_refused:' . $preview['rejected'][0]['refusal']['reason']);
      }
    }
    foreach ($items as $item) {
      if (!is_array($item) || !isset($item['anchor_hex']['q'], $item['anchor_hex']['r']) || !is_int($item['anchor_hex']['q']) || !is_int($item['anchor_hex']['r'])) {
        throw new \InvalidArgumentException('bulk_item_invalid');
      }
      $ref = $item['definition_ref'] ?? NULL;
      $cache_key = is_array($ref) ? json_encode($ref) : '';
      $definitions[$cache_key] ??= $this->bulkDefinition($ref);
      $footprints[$cache_key] ??= $this->definitionFootprint($definitions[$cache_key]);
      $family = $definitions[$cache_key]['family'];
      $q = $item['anchor_hex']['q'];
      $r = $item['anchor_hex']['r'];
      $facing = max(0, min(5, (int) ($item['facing'] ?? 0)));
      $elevation = $item['elevation_ft'] ?? 0;
      if (!is_int($elevation) || $elevation < -20 || $elevation > 20) {
        throw new \InvalidArgumentException('bulk_item_elevation_invalid');
      }
      $candidate = [
        'definition_ref' => $definitions[$cache_key],
        'anchor_hex' => ['q' => $q, 'r' => $r],
        'footprint' => $footprints[$cache_key],
        'facing' => $facing,
      ];
      $refusal = PlacementRules::placementRefusal($terrain, $clear, $occupied, $candidate);
      if ($refusal === NULL) {
        $instance_id = (string) ($item['instance_id'] ?? $this->uuid->generate());
        if (!$this->isUuid($instance_id)) {
          throw new \InvalidArgumentException('instance_id_invalid');
        }
        if ($this->findPlacementIndex($room, $instance_id) !== NULL) {
          throw new \DomainException('instance_id_already_exists');
        }
        $room['placements'][] = [
          'schema_version' => 'room-placement-v1',
          'instance_id' => $instance_id,
          'definition_ref' => $definitions[$cache_key],
          'room_id' => (string) $room['room_id'],
          'anchor_hex' => ['q' => $q, 'r' => $r],
          'footprint' => $candidate['footprint'],
          'facing' => $facing,
          'elevation_ft' => $elevation,
          'state_defaults' => [],
          'overrides' => is_array($item['overrides'] ?? NULL) ? $item['overrides'] : [],
        ];
        if ($family === 'obstacle') {
          foreach (PlacementRules::placementHexes($candidate) as $hex) {
            $occupied[$hex['q'] . ':' . $hex['r']] = $instance_id;
          }
        }
      }
      $this->settleGap($room, $item, $operation, $operation_id, $refusal, [
        'hex' => ['q' => $q, 'r' => $r],
        'definition_ref' => $definitions[$cache_key],
        'facing' => $facing,
      ]);
    }
  }

  /**
   * Moves many placements; one whose target is refused stays where it is and
   * the refusal is recorded as a gap.
   */
  private function moveObjectsBulk(array &$room, array $payload): void {
    [$operation, $operation_id] = $this->bulkOperation($payload);
    $items = $this->bulkItems($payload);
    $moving = [];
    foreach ($items as $item) {
      $id = (string) ($item['instance_id'] ?? '');
      if ($this->findPlacementIndex($room, $id) === NULL) {
        throw new \DomainException('placement_not_found');
      }
      if (in_array($id, $moving, TRUE)) {
        throw new \InvalidArgumentException('bulk_item_invalid');
      }
      $moving[] = $id;
    }
    $terrain = PlacementRules::terrainByHex($room);
    $clear = PlacementRules::keptClear($room, $payload);
    $static_occupied = PlacementRules::solidOccupancy($room, $moving);
    $candidates = [];
    foreach ($items as $item) {
      if (!isset($item['anchor_hex']['q'], $item['anchor_hex']['r']) || !is_int($item['anchor_hex']['q']) || !is_int($item['anchor_hex']['r'])) {
        throw new \InvalidArgumentException('bulk_item_invalid');
      }
      if (isset($item['facing']) && (!is_int($item['facing']) || $item['facing'] < 0 || $item['facing'] > 5)) {
        throw new \InvalidArgumentException('bulk_item_invalid');
      }
      $index = $this->findPlacementIndex($room, (string) $item['instance_id']);
      $candidate = $room['placements'][$index];
      $candidate['anchor_hex'] = $item['anchor_hex'];
      if (isset($item['facing'])) {
        $candidate['facing'] = $item['facing'];
      }
      $candidates[] = ['index' => $index, 'placement' => $candidate];
    }

    // Rejected moves stay at their original positions. Recheck accepted
    // moves until a rejection cannot cause another original position to
    // block a previously accepted destination.
    $refusals = [];
    do {
      $changed = FALSE;
      $occupied = $static_occupied;
      foreach ($refusals as $i => $refusal) {
        $original = $room['placements'][$candidates[$i]['index']];
        if (in_array($original['definition_ref']['family'] ?? '', ['actor', 'obstacle'], TRUE)) {
          foreach (PlacementRules::placementHexes($original) as $hex) {
            $occupied[$hex['q'] . ':' . $hex['r']] = (string) $original['instance_id'];
          }
        }
      }
      foreach ($candidates as $i => $candidate) {
        if (isset($refusals[$i])) {
          continue;
        }
        $placement = $candidate['placement'];
        $refusal = PlacementRules::placementRefusal($terrain, $clear, $occupied, $placement);
        if ($refusal !== NULL) {
          $refusals[$i] = $refusal;
          $changed = TRUE;
          continue;
        }
        if (in_array($placement['definition_ref']['family'] ?? '', ['actor', 'obstacle'], TRUE)) {
          foreach (PlacementRules::placementHexes($placement) as $hex) {
            $occupied[$hex['q'] . ':' . $hex['r']] = (string) $placement['instance_id'];
          }
        }
      }
    } while ($changed);

    foreach ($items as $i => $item) {
      $index = $candidates[$i]['index'];
      $refusal = $refusals[$i] ?? NULL;
      if ($refusal === NULL) {
        $room['placements'][$index] = $candidates[$i]['placement'];
      }
      $this->settleGap($room, $item, $operation, $operation_id, $refusal, [
        'hex' => $item['anchor_hex'],
        'instance_id' => (string) $item['instance_id'],
        'definition_ref' => $room['placements'][$index]['definition_ref'],
        'facing' => (int) ($room['placements'][$index]['facing'] ?? 0),
      ]);
    }
  }

  private function findHexIndex(array $room, int $q, int $r): ?int {
    foreach ((array) ($room['hexes'] ?? []) as $index => $hex) {
      if ((int) ($hex['q'] ?? PHP_INT_MAX) === $q && (int) ($hex['r'] ?? PHP_INT_MAX) === $r) {
        return $index;
      }
    }
    return NULL;
  }

  private function findPlacementIndex(array $room, string $instance_id): ?int {
    foreach ((array) ($room['placements'] ?? []) as $index => $placement) {
      if (($placement['instance_id'] ?? NULL) === $instance_id) {
        return $index;
      }
    }
    return NULL;
  }

  private function assertPlacementFits(array $room, array $placement, ?string $ignored_instance_id = NULL): void {
    $coordinates = PlacementRules::terrainByHex($room);
    $occupied = PlacementRules::solidOccupancy($room, $ignored_instance_id === NULL ? [] : [$ignored_instance_id]);
    $family = (string) ($placement['definition_ref']['family'] ?? '');
    $clear = count($placement['footprint']) > 1 ? PlacementRules::keptClear($room, []) : [];
    foreach (PlacementRules::placementHexes($placement) as $hex) {
      $key = $hex['q'] . ':' . $hex['r'];
      if (!isset($coordinates[$key])) {
        throw new \DomainException('placement_outside_room');
      }
      if (in_array($family, ['actor', 'obstacle'], TRUE) && isset($occupied[$key])) {
        throw new \DomainException('placement_collision');
      }
      if (isset($clear[$key])) {
        throw new \DomainException('hex_kept_clear');
      }
      if (count($placement['footprint']) > 1 && in_array($coordinates[$key], PlacementRules::BLOCKING_TERRAIN, TRUE)) {
        throw new \DomainException('hex_blocked_by_terrain');
      }
    }
  }

  private function definitionFootprint(array $definition): array {
    if (($definition['family'] ?? '') !== 'obstacle') {
      return [['q' => 0, 'r' => 0]];
    }
    $entry = $this->definitions->catalogEntry('obstacle', (string) $definition['definition_id']);
    if ($entry === NULL || (string) $entry['definition_version'] !== (string) $definition['version']) {
      throw new \DomainException('definition_not_found');
    }
    return $entry['footprint'];
  }




  private function isUuid(string $value): bool {
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value);
  }


  private function legacyProjection(array $room): array {
    $entry_points = array_map(static fn(array $port): array => [
      'q' => (int) $port['hex']['q'],
      'r' => (int) $port['hex']['r'],
      'edge' => (int) $port['edge'],
      'label' => (string) $port['label'],
      'arrival_facing' => (int) $port['arrival_facing'],
      'is_default' => (bool) $port['is_default'],
    ], $room['entry_ports']);
    $exit_points = array_map(static fn(array $port): array => [
      'q' => (int) $port['hex']['q'],
      'r' => (int) $port['hex']['r'],
      'edge' => (int) $port['edge'],
      'label' => (string) $port['label'],
      'kind' => (string) $port['kind'],
      'direction' => (string) $port['direction'],
      'default_state' => (string) $port['default_state'],
      'target_room_id' => $port['destination_hint'],
    ], $room['exit_ports']);
    $room_id = (string) ($room['room_id'] ?? 'room');
    $hexes = [];
    foreach ($room['hexes'] as $hex) {
      if (is_array($hex) && is_numeric($hex['q'] ?? NULL) && is_numeric($hex['r'] ?? NULL)) {
        $existing_h3 = trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''));
        if ($existing_h3 === '') {
          $existing_h3 = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::projectDungeonLevelCell(
            $room_id,
            (int) $hex['q'],
            (int) $hex['r'],
          )['h3_index'];
        }
        $hex['h3_index'] = strtolower($existing_h3);
        $hex['h3_index_res14'] = strtolower($existing_h3);
      }
      $hexes[] = $hex;
    }
    $layout = [
      'hexes' => $hexes,
      'entry_points' => $entry_points,
      'exit_points' => $exit_points,
      'exits' => $exit_points,
      'shape' => $room['metadata']['shape'] ?? 'custom',
      'room_type' => $room['room_type'],
      'size_category' => $room['size_category'],
    ];
    $contents = [
      'entities' => $room['placements'],
      'npcs' => [],
      'creatures' => [],
      'items' => [],
      'obstacles' => [],
      'traps' => [],
      'hazards' => [],
      'interactables' => [],
    ];
    foreach ($room['placements'] as $placement) {
      $family = $placement['definition_ref']['family'];
      $definition_id = (string) ($placement['definition_ref']['definition_id'] ?? '');
      if ($family !== 'actor' && array_key_exists('actor_quest_defaults_snapshot', $placement)) {
        throw new \UnexpectedValueException('room_actor_quest_defaults_family_invalid:' . $definition_id);
      }
      $bucket = match ($family) {
        'actor' => $this->definitions->isCreature($definition_id) ? 'creatures' : 'npcs',
        'item' => 'items',
        'obstacle' => 'obstacles',
        'trap' => 'traps',
        'hazard' => 'hazards',
      };
      $entry = [
        'instance_id' => $placement['instance_id'],
        'content_id' => $definition_id,
        'version' => $placement['definition_ref']['version'],
        'position' => $placement['anchor_hex'],
        'orientation' => $placement['facing'],
        'footprint' => $placement['footprint'],
        'elevation_ft' => $placement['elevation_ft'],
        'state_defaults' => $placement['state_defaults'],
        'overrides' => $placement['overrides'],
      ];
      if (isset($placement['definition_snapshot'])) {
        $entry['definition_snapshot'] = $placement['definition_snapshot'];
      }
      if ($family === 'item' && $definition_id !== '') {
        $entry = $this->hydrateProjectedItemPlacement($entry, $definition_id);
      }
      elseif ($family === 'actor' && $definition_id !== '') {
        $entry = CanonicalRoomProjectionService::projectActorQuestDefaults($entry, $definition_id, $placement);
      }
      $contents[$bucket][] = $entry;
    }
    return [$layout, $contents];
  }

  /**
   * Hydrate projected item placements from canonical registry metadata.
   */
  private function hydrateProjectedItemPlacement(array $entry, string $definition_id): array {
    $row = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name', 'tags', 'schema_data'])
      ->condition('content_type', 'item')
      ->condition('content_id', $definition_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return $entry;
    }
    $schema_data = json_decode((string) ($row['schema_data'] ?? '{}'), TRUE);
    if (!is_array($schema_data)) {
      $schema_data = [];
    }
    $tags = json_decode((string) ($row['tags'] ?? '[]'), TRUE);
    if (!is_array($tags)) {
      $tags = is_array($schema_data['tags'] ?? NULL) ? $schema_data['tags'] : [];
    }
    $quest_association = trim((string) ($schema_data['quest_association'] ?? ''));
    if ($quest_association !== '' && !in_array($quest_association, $tags, TRUE)) {
      $tags[] = $quest_association;
    }
    $item_type = trim((string) ($schema_data['item_type'] ?? $schema_data['type'] ?? ''));
    if ($item_type === 'collectible_item' && !in_array('collectible', $tags, TRUE)) {
      $tags[] = 'collectible';
    }
    $entry['name'] = trim((string) ($row['name'] ?? $schema_data['name'] ?? $definition_id));
    if ($item_type !== '') {
      $entry['type'] = $item_type;
    }
    if (trim((string) ($schema_data['description'] ?? '')) !== '') {
      $entry['description'] = trim((string) $schema_data['description']);
    }
    if ($quest_association !== '') {
      $entry['quest_association'] = $quest_association;
    }
    if ($tags !== []) {
      $entry['tags'] = array_values(array_unique(array_filter(array_map('strval', $tags))));
    }
    return $entry;
  }

  private function encode(mixed $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
  }

  /**
   * Preserve object-shaped contract fields when their PHP arrays are empty.
   */
  private function encodeRoom(array $room): string {
    return $this->encode($this->canonicalizeRoomJsonObjects($room));
  }

  private function canonicalizeRoomJsonObjects(array $room): array {
    if (isset($room['metadata']['provenance']) && is_array($room['metadata']['provenance'])) {
      $room['metadata']['provenance'] = (object) $room['metadata']['provenance'];
    }
    foreach ((array) ($room['lighting']['light_sources'] ?? []) as $index => $item) {
      if (is_array($item)) {
        $room['lighting']['light_sources'][$index] = (object) $item;
      }
    }
    foreach ((array) ($room['environmental_effects'] ?? []) as $index => $item) {
      if (is_array($item)) {
        $room['environmental_effects'][$index] = (object) $item;
      }
    }
    foreach ((array) ($room['hexes'] ?? []) as $index => $hex) {
      if (isset($hex['metadata']) && is_array($hex['metadata'])) {
        $room['hexes'][$index]['metadata'] = (object) $hex['metadata'];
      }
    }
    foreach ((array) ($room['placements'] ?? []) as $index => $placement) {
      foreach (['state_defaults', 'overrides'] as $field) {
        if (isset($placement[$field]) && is_array($placement[$field])) {
          $room['placements'][$index][$field] = (object) $placement[$field];
        }
      }
    }
    foreach ((array) ($room['exit_ports'] ?? []) as $port_index => $port) {
      foreach ((array) ($port['requirements'] ?? []) as $requirement_index => $requirement) {
        if (is_array($requirement)) {
          $room['exit_ports'][$port_index]['requirements'][$requirement_index] = (object) $requirement;
        }
      }
    }
    return $room;
  }

}
