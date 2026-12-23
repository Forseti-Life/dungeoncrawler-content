<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Geometry\RoomPortEdgePolicy;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Authors matching five-cell stairs on adjacent district layers.
 */
final class CreatePairedDistrictStairsTool implements EditorGmToolInterface {

  public function __construct(
    private readonly CanonicalRoomBuildService $rooms,
    private readonly ConnectorDefinitionService $connectors,
    private readonly UuidInterface $uuid,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'create_paired_district_stairs',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Create matching five-hex stair runs on this district and one adjacent-level district. Supply five H3 R14 cells for the current district and, optionally, five differently mapped cells for the other district. Cells are ordered downhill and must be adjacent, in each district R10 cell, and clear ground. Publishes both stair-room versions and creates the two directional H3-to-H3 stair connectors used at the elevation thresholds.',
      TRUE,
      'CanonicalRoomBuildService::createSlopeSet() on both district ground rooms',
      [
        EditorGmToolDefinition::argument('other_district_draft_id', 'string', TRUE, 'Draft ID for the other district; the current District Editor draft is one endpoint.'),
        EditorGmToolDefinition::argument('current_ground_placement_id', 'string', FALSE, 'Optional legacy ground placement ID for a district with a room ground.'),
        EditorGmToolDefinition::argument('other_ground_placement_id', 'string', FALSE, 'Optional legacy ground placement ID for the other district ground.'),
        EditorGmToolDefinition::argument('h3_cells', 'array', TRUE, 'Exactly five distinct H3 R14 cell IDs, ordered from the higher-level landing down to the lower-level landing.'),
        EditorGmToolDefinition::argument('other_h3_cells', 'array', FALSE, 'Optional five H3 R14 cells on the other district, in corresponding order. Defaults to h3_cells only for an explicit same-H3 mapping.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $other_draft_id = EditorGmToolContext::requireString($arguments, 'other_district_draft_id');
    if ($context->draftId === NULL || $other_draft_id === $context->draftId) {
      throw new \InvalidArgumentException('paired_stair_distinct_district_drafts_required');
    }
    $other_context = new DungeonEditorGmToolContext(
      $other_draft_id,
      $context->validationProfile,
      $context->dungeonEditor,
      $context->definitions,
    );
    $current_dungeon = $context->dungeon();
    $other_dungeon = $other_context->dungeon();
    $current_level = $this->districtLevel($current_dungeon);
    $other_level = $this->districtLevel($other_dungeon);
    if (($current_dungeon['kind'] ?? NULL) !== 'district'
      || ($other_dungeon['kind'] ?? NULL) !== 'district'
      || ($current_dungeon['metadata']['world_id'] ?? NULL) !== ($other_dungeon['metadata']['world_id'] ?? NULL)
      || abs($current_level - $other_level) !== 1) {
      throw new \DomainException('paired_stair_district_identity_invalid');
    }

    $current_path = $this->requireH3Path($arguments, 'h3_cells');
    $other_path = array_key_exists('other_h3_cells', $arguments)
      ? $this->requireH3Path($arguments, 'other_h3_cells')
      : $current_path;
    $current_parent = $this->assertH3Path($current_path);
    $other_parent = $this->assertH3Path($other_path);
    if ($current_parent !== $other_parent) {
      throw new \DomainException('paired_stair_district_cell_mismatch');
    }

    $current_ground_id = trim((string) ($arguments['current_ground_placement_id'] ?? ''));
    $other_ground_id = trim((string) ($arguments['other_ground_placement_id'] ?? ''));
    $current = $this->prepareLayer($context, $current_ground_id, $current_path, $current_parent);
    $other = $this->prepareLayer($other_context, $other_ground_id, $other_path, $other_parent);
    if ($current_level > $other_level) {
      $upper = $current;
      $upper_context = $context;
      $lower = $other;
      $lower_context = $other_context;
    }
    else {
      $upper = $other;
      $upper_context = $other_context;
      $lower = $current;
      $lower_context = $context;
    }

    $upper_profile = $this->profile($upper['local_hexes'], 0, -5);
    $lower_profile = $this->profile($lower['local_hexes'], 20, -5);
    $upper_changed = !empty($upper['base'])
      ? $this->baseProfileNeedsChanges($upper_context, $upper_profile)
      : $this->profileNeedsChanges($upper['room'], $upper_profile, $upper['dungeon_id']);
    $lower_changed = !empty($lower['base'])
      ? $this->baseProfileNeedsChanges($lower_context, $lower_profile)
      : $this->profileNeedsChanges($lower['room'], $lower_profile, $lower['dungeon_id']);
    if (!empty($upper['base']) && !empty($lower['base'])) {
      $upper_result = $upper_changed
        ? $this->applyBaseProfile($upper_context, $upper, $upper_profile)
        : $this->unchangedProfileResult($upper);
      $lower_result = $lower_changed
        ? $this->applyBaseProfile($lower_context, $lower, $lower_profile)
        : $this->unchangedProfileResult($lower);
    }
    elseif (empty($upper['base']) && empty($lower['base'])) {
      if ($upper_changed || $lower_changed) {
        $built = $this->rooms->createPairedSlopeSets(
          $upper['room_id'],
          $upper_profile,
          $lower['room_id'],
          $lower_profile,
          'Paired five-foot stairs between adjacent world levels.',
        );
        $upper_result = $this->repinPlan($upper_context, $upper, $built['upper']);
        $lower_result = $this->repinPlan($lower_context, $lower, $built['lower']);
        $upper_result['applied_command_plan'] = $this->applyRepinPlan($upper_context, $upper_result);
        $lower_result['applied_command_plan'] = $this->applyRepinPlan($lower_context, $lower_result);
      }
      else {
        $upper_result = $this->unchangedProfileResult($upper);
        $lower_result = $this->unchangedProfileResult($lower);
      }
    }
    else {
      $upper_result = !empty($upper['base'])
        ? ($upper_changed
          ? $this->applyBaseProfile($upper_context, $upper, $upper_profile)
          : $this->unchangedProfileResult($upper))
        : $this->applyRoomProfile($upper_context, $upper, $upper_profile, $upper_changed);
      $lower_result = !empty($lower['base'])
        ? ($lower_changed
          ? $this->applyBaseProfile($lower_context, $lower, $lower_profile)
          : $this->unchangedProfileResult($lower))
        : $this->applyRoomProfile($lower_context, $lower, $lower_profile, $lower_changed);
    }
    $upper_context->invalidate();
    $lower_context->invalidate();
    $world_id = (string) ($upper_context->dungeon()['metadata']['world_id'] ?? '');
    $connector_ids = $this->connectors->saveCanonicalConnectors([
      $this->transitionConnector(
        $world_id,
        $upper,
        2,
        $lower,
        2,
      ),
      $this->transitionConnector(
        $world_id,
        $lower,
        2,
        $upper,
        2,
      ),
    ]);

    return [
      'state' => 'paired_stair_room_versions_created',
      'h3_cells' => $current_path,
      'other_h3_cells' => $other_path,
      'step_elevation_ft' => 5,
      'upper' => $upper_result,
      'lower' => $lower_result,
      'connector_ids' => $connector_ids,
      'next_step' => 'Validate both district drafts and their paired level transition.',
    ];
  }

  private function applyBaseProfile(
    DungeonEditorGmToolContext $context,
    array $layer,
    array $profile,
  ): array {
    $revision = (int) ($context->model()['revision'] ?? 0);
    $receipts = [];
    foreach ($profile as $point) {
      $receipt = $context->dungeonEditor->applyCommand($context->draftId, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $revision,
        'type' => 'set_district_hex_properties',
        'payload' => [
          'placement_id' => '',
          'q' => (int) $point['q'],
          'r' => (int) $point['r'],
          'changes' => [
            'terrain_type' => 'stairs',
            'elevation_ft' => (int) $point['elevation_ft'],
          ],
        ],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) $receipt['result_revision'];
      $receipts[] = [
        'command_type' => 'set_district_hex_properties',
        'result_revision' => $revision,
      ];
    }
    $context->invalidate();
    return [
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'room_id' => $layer['room_id'],
      'version_id' => '',
      'applied_command_plan' => [
        'applied_count' => count($receipts),
        'final_revision' => $revision,
        'receipts' => $receipts,
      ],
    ];
  }

  private function applyRepinPlan(DungeonEditorGmToolContext $context, array $result): array {
    $plan = is_array($result['command_plan'] ?? NULL) ? $result['command_plan'] : [];
    $steps = is_array($plan['steps'] ?? NULL) ? $plan['steps'] : [];
    if ($steps === []) {
      throw new \LogicException('paired_stair_repin_plan_empty');
    }
    $revision = (int) ($plan['base_revision'] ?? 0);
    $receipts = [];
    foreach ($steps as $step) {
      $receipt = $context->dungeonEditor->applyCommand($context->draftId, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $revision,
        'type' => (string) ($step['command_type'] ?? ''),
        'payload' => is_array($step['payload'] ?? NULL) ? $step['payload'] : [],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) $receipt['result_revision'];
      $receipts[] = [
        'command_type' => $step['command_type'],
        'result_revision' => $revision,
      ];
    }
    return [
      'applied_count' => count($receipts),
      'final_revision' => $revision,
      'receipts' => $receipts,
    ];
  }

  private function districtLevel(array $dungeon): int {
    $level = $dungeon['metadata']['level_id'] ?? NULL;
    if (!is_int($level)) {
      throw new \DomainException('paired_stair_level_id_missing');
    }
    return $level;
  }

  /**
   * @return list<string>
   */
  private function requireH3Path(array $arguments, string $key = 'h3_cells'): array {
    $path = $arguments[$key] ?? NULL;
    if (!is_array($path) || !array_is_list($path) || count($path) !== 5) {
      throw new \InvalidArgumentException('paired_stair_path_must_have_five_h3_cells');
    }
    $normalized = [];
    foreach ($path as $index => $cell) {
      if (!is_string($cell) || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
        throw new \InvalidArgumentException(sprintf('paired_stair_h3_cell_invalid:%d', $index));
      }
      $cell = strtolower(trim($cell));
      if (isset($normalized[$cell])) {
        throw new \InvalidArgumentException('paired_stair_path_duplicate_h3_cell');
      }
      $normalized[$cell] = $cell;
    }
    return array_values($normalized);
  }

  private function assertH3Path(array $path): string {
    $parent = H3SpatialHelper::h3CellParent($path[0], H3SpatialHelper::DISTRICT_RESOLUTION);
    foreach ($path as $index => $cell) {
      if (H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION) !== $parent) {
        throw new \InvalidArgumentException('paired_stair_path_must_stay_in_one_district_cell');
      }
      if ($index > 0
        && RoomPortEdgePolicy::hexDistance(
          H3SpatialHelper::h3CellOffset($path[0], $path[$index - 1]),
          H3SpatialHelper::h3CellOffset($path[0], $cell),
        ) !== 1) {
        throw new \InvalidArgumentException('paired_stair_path_must_be_contiguous');
      }
    }
    return $parent;
  }

  /**
   * Resolves the shared H3 path into one district's room-local coordinates.
   *
   * @return array<string, mixed>
   *   Room, placement, and ordered local coordinates for the ground surface.
   */
  private function prepareLayer(
    DungeonEditorGmToolContext $context,
    string $ground_placement_id,
    array $path,
    string $district_cell,
  ): array {
    $dungeon = $context->dungeon();
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    if ($origin === NULL
      || H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::DISTRICT_RESOLUTION,
      ) !== $district_cell) {
      throw new \DomainException('paired_stair_dungeon_cell_mismatch');
    }
    if ($ground_placement_id === '') {
      $anchor = H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      );
      $local_hexes = [];
      $level_hexes = [];
      foreach ($path as $cell) {
        $local = H3SpatialHelper::h3CellOffset($anchor, $cell);
        $local_hexes[] = $local;
        $level_hexes[] = $local;
      }
      return [
        'district_id' => (string) $dungeon['dungeon_id'],
        'dungeon_id' => (string) $dungeon['dungeon_id'],
        'level_id' => $this->districtLevel($dungeon),
        'base' => TRUE,
        'placement' => NULL,
        'room' => NULL,
        'room_id' => (string) $dungeon['dungeon_id'],
        'local_hexes' => $local_hexes,
        'level_hexes' => $level_hexes,
        'h3_cells' => $path,
      ];
    }
    $placement = DungeonPlanSteps::placement($context->model(), $ground_placement_id);
    if (empty($placement['resolved'])) {
      throw new \DomainException(sprintf('paired_stair_ground_unresolved:%s', $ground_placement_id));
    }
    $room = $context->roomVersion((string) $placement['version_id']);
    $anchor = $room['metadata']['district_footprint_anchor'] ?? NULL;
    if (!is_string($anchor)
      || H3SpatialHelper::h3CellResolution($anchor) !== H3SpatialHelper::TACTICAL_RESOLUTION
      || H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district_cell) {
      throw new \DomainException('paired_stair_ground_district_cell_mismatch');
    }

    $room_hexes = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (is_array($hex)) {
        $room_hexes[RoomPlacementTransformer::hexKey($hex)] = $hex;
      }
    }
    $local_hexes = [];
    $level_hexes = [];
    foreach ($path as $cell) {
      $local = H3SpatialHelper::h3CellOffset($anchor, $cell);
      $key = RoomPlacementTransformer::hexKey($local);
      if (!isset($room_hexes[$key])) {
        throw new \DomainException(sprintf('paired_stair_h3_cell_missing_from_ground:%s', $cell));
      }
      $local_hexes[] = $local;
      $level_hexes[] = RoomPlacementTransformer::toLevel($local, $placement);
    }
    $split = DistrictGround::split($context, $placement, $level_hexes, $room);
    if (count($split['paint']) !== count($path)) {
      throw new \DomainException('paired_stair_path_must_be_clear_district_ground');
    }
    return [
      'district_id' => (string) $dungeon['dungeon_id'],
      'dungeon_id' => (string) $dungeon['dungeon_id'],
      'level_id' => $this->districtLevel($dungeon),
      'placement' => $placement,
      'room' => $room,
      'room_id' => (string) $placement['room_id'],
      'local_hexes' => $local_hexes,
      'level_hexes' => $level_hexes,
      'h3_cells' => $path,
    ];
  }

  private function transitionConnector(
    string $world_id,
    array $from,
    int $from_index,
    array $to,
    int $to_index,
  ): array {
    $from_h3 = (string) $from['h3_cells'][$from_index];
    $to_h3 = (string) $to['h3_cells'][$to_index];
    return [
      'connection_id' => 'stair-level-' . substr(hash('sha256', implode('|', [
        $world_id,
        (string) $from['level_id'],
        $from_h3,
        (string) $to['level_id'],
        $to_h3,
      ])), 0, 32),
      'dungeon_id' => (string) $from['dungeon_id'],
      'to_dungeon_id' => (string) $to['dungeon_id'],
      'world_id' => $world_id,
      'from_level_id' => (int) $from['level_id'],
      'to_level_id' => (int) $to['level_id'],
      'from_room_id' => (string) $from['room_id'],
      'to_room_id' => (string) $to['room_id'],
      'from_hex' => (array) $from['level_hexes'][$from_index],
      'to_hex' => (array) $to['level_hexes'][$to_index],
      'from_h3_index_res14' => $from_h3,
      'to_h3_index_res14' => $to_h3,
      'kind' => 'stairs',
      'direction' => 'one_way',
      'default_state' => 'open',
      'is_discovered_default' => 1,
      'description' => sprintf(
        'Canonical level %d H3 %s to level %d H3 %s stair transition.',
        (int) $from['level_id'],
        $from_h3,
        (int) $to['level_id'],
        $to_h3,
      ),
    ];
  }

  /**
   * @param list<array{q: int, r: int}> $hexes
   * @return list<array{q: int, r: int, elevation_ft: int}>
   */
  private function profile(array $hexes, int $first_elevation, int $step): array {
    $profile = [];
    foreach ($hexes as $index => $hex) {
      $profile[] = $hex + ['elevation_ft' => $first_elevation + ($step * $index)];
    }
    return $profile;
  }

  private function baseProfileNeedsChanges(DungeonEditorGmToolContext $context, array $profile): bool {
    $hexes = [];
    foreach ((array) ($context->model()['base_hexes'] ?? []) as $hex) {
      if (is_array($hex) && isset($hex['q'], $hex['r'])) {
        $hexes[RoomPlacementTransformer::hexKey($hex)] = $hex;
      }
    }
    foreach ($profile as $point) {
      $hex = $hexes[RoomPlacementTransformer::hexKey($point)] ?? NULL;
      if (!is_array($hex)) {
        throw new \DomainException(sprintf('paired_stair_h3_cell_missing_from_ground:%s', (string) ($context->draftId ?? 'base')));
      }
      if (($hex['terrain_type'] ?? NULL) !== 'stairs'
        || ($hex['elevation_ft'] ?? 0) !== $point['elevation_ft']) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function applyRoomProfile(
    DungeonEditorGmToolContext $context,
    array $layer,
    array $profile,
    bool $changed,
  ): array {
    if (!$changed) {
      return $this->unchangedProfileResult($layer);
    }
    $built = $this->rooms->createSlopeSet(
      $layer['room_id'],
      $profile,
      'Paired five-foot stairs between adjacent world levels.',
    );
    $result = $this->repinPlan($context, $layer, $built);
    $result['applied_command_plan'] = $this->applyRepinPlan($context, $result);
    return $result;
  }

  private function profileNeedsChanges(array $room, array $profile, string $dungeon_id): bool {
    $hexes = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (is_array($hex)) {
        $hexes[RoomPlacementTransformer::hexKey($hex)] = $hex;
      }
    }
    foreach ($profile as $point) {
      $hex = $hexes[RoomPlacementTransformer::hexKey($point)] ?? NULL;
      if (!is_array($hex)) {
        throw new \DomainException(sprintf('paired_stair_h3_cell_missing_from_ground:%s', $dungeon_id));
      }
      if (($hex['terrain_type'] ?? NULL) !== 'stairs'
        || ($hex['elevation_ft'] ?? 0) !== $point['elevation_ft']) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function unchangedProfileResult(array $layer): array {
    return [
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'room_id' => $layer['room_id'],
      'version_id' => (string) ($layer['placement']['version_id'] ?? ''),
      'applied_command_plan' => [
        'applied_count' => 0,
        'final_revision' => (int) ($layer['placement']['draft_revision'] ?? 0),
        'receipts' => [],
      ],
    ];
  }

  private function repinPlan(
    DungeonEditorGmToolContext $context,
    array $layer,
    array $built,
  ): array {
    $version_id = (string) ($built['version_id'] ?? '');
    if ($version_id === '') {
      throw new \UnexpectedValueException('paired_stair_published_version_id_missing');
    }
    $step = DungeonPlanSteps::step(
      1,
      'retarget_room_placement',
      [
        'placement_id' => $layer['placement']['placement_id'],
        'version_id' => $version_id,
      ],
      sprintf('Repin district ground to paired stair version %s.', $version_id),
    );
    return [
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'room_id' => $layer['room_id'],
      'version_id' => $version_id,
      'command_plan' => DungeonPlanSteps::plan($context, [$step]),
    ];
  }

}
