<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictLevelTransition;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Repairs the missing side of a canonical inter-level district transition.
 */
final class RepairDistrictLevelTransitionTool implements EditorGmToolInterface {

  public function __construct(
    private readonly CanonicalRoomBuildService $rooms,
    private readonly UuidInterface $uuid,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'repair_district_level_transition',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Repair district_level_transition_missing findings on the current level. Supply the adjacent district ID and the ordered shared H3 R14 cells from the validation findings. The tool verifies the adjacent canonical stairs or level-transition object, publishes the current ground as stairs with complementary 5-foot elevations, and returns the normal repin plan. It never edits the adjacent level.',
      TRUE,
      'CanonicalRoomBuildService::createLevelTransitionSet()',
      [
        EditorGmToolDefinition::argument('other_district_id', 'string', TRUE, 'Adjacent district ID from the validation finding.'),
        EditorGmToolDefinition::argument('h3_cells', 'array', TRUE, 'One or more ordered shared H3 R14 cell IDs from the validation findings.'),
        EditorGmToolDefinition::argument('ground_placement_id', 'string', FALSE, 'Current district ground placement; omitted when there is exactly one street room.'),
        EditorGmToolDefinition::argument('reason', 'string', FALSE, 'Publication note.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $dungeon = $context->dungeon();
    $other_id = EditorGmToolContext::requireString($arguments, 'other_district_id');
    $other_draft_id = $context->dungeonEditor->latestAccessibleDraftId($other_id);
    $other_dungeon = $other_draft_id !== NULL
      ? $context->dungeonEditor->getDraft($other_draft_id)['dungeon']
      : $context->dungeonEditor->openDungeon($other_id, TRUE)['dungeon'];
    $current_level = $this->levelId($dungeon);
    $other_level = $this->levelId($other_dungeon);
    if (($dungeon['kind'] ?? NULL) !== 'district'
      || ($other_dungeon['kind'] ?? NULL) !== 'district'
      || ($dungeon['metadata']['world_id'] ?? NULL) !== ($other_dungeon['metadata']['world_id'] ?? NULL)
      || abs($current_level - $other_level) !== 1) {
      throw new \DomainException('district_level_transition_identity_invalid');
    }

    $cells = $this->orderedH3Cells($arguments['h3_cells'] ?? NULL);
    $other_transitions = DistrictLevelTransition::hexes(
      $other_dungeon,
      fn(string $version_id): ?array => $context->dungeonEditor->roomVersion($version_id),
    );
    $current_transitions = DistrictLevelTransition::hexes(
      $dungeon,
      fn(string $version_id): ?array => $context->dungeonEditor->roomVersion($version_id),
    );
    $ground = $this->groundPlacement($context, $arguments['ground_placement_id'] ?? NULL);
    $room = $context->roomVersion((string) $ground['version_id']);
    $anchor = $room['metadata']['district_footprint_anchor'] ?? NULL;
    if (!is_string($anchor) || H3SpatialHelper::h3CellResolution($anchor) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      throw new \DomainException('district_level_transition_ground_anchor_invalid');
    }

    $level_hexes = [];
    $profile = [];
    foreach ($cells as $cell) {
      if (!isset($other_transitions[$cell])) {
        throw new \DomainException('district_level_transition_reference_missing:' . $cell);
      }
      if (isset($current_transitions[$cell])) {
        throw new \DomainException('district_level_transition_already_present:' . $cell);
      }
      $local = H3SpatialHelper::h3CellOffset($anchor, $cell);
      $level = RoomPlacementTransformer::toLevel($local, $ground);
      $level_hexes[] = $level;
      $profile[] = $local + [
        'elevation_ft' => (int) $other_transitions[$cell]['elevation_ft']
          + ($current_level < $other_level ? 20 : -20),
      ];
    }
    $split = DistrictGround::split($context, $ground, $level_hexes, $room);
    if (count($split['paint']) !== count($level_hexes)) {
      throw new \DomainException('district_level_transition_not_clear_ground');
    }
    $note = isset($arguments['reason']) ? trim((string) $arguments['reason']) : '';
    $built = $this->rooms->createLevelTransitionSet(
      (string) $ground['room_id'],
      $profile,
      $note !== '' ? $note : 'Repaired canonical stairs for the adjacent district level.',
    );
    $result = DistrictGround::result(
      $context,
      $ground,
      $built,
      ['skipped_under_rooms' => 0, 'skipped_off_ground' => 0],
      sprintf('%d canonical transition hexes repaired for level %d', count($profile), $current_level),
    );
    $applied = (new ApplyDungeonCommandsTool($this->uuid))->execute([
      'expected_revision' => (int) ($result['command_plan']['base_revision'] ?? 0),
      'commands' => array_map(
        static fn(array $step): array => [
          'type' => (string) $step['command_type'],
          'payload' => (array) ($step['payload'] ?? []),
        ],
        (array) $result['command_plan']['steps'],
      ),
    ], $context);
    return $result + $applied + [
      'repair_applied' => TRUE,
      'validated_after_repair' => (bool) ($context->validation()['is_valid'] ?? FALSE),
    ];
  }

  private function levelId(array $dungeon): int {
    $level = $dungeon['metadata']['level_id'] ?? NULL;
    if (!is_int($level)) {
      throw new \DomainException('district_level_transition_level_missing');
    }
    return $level;
  }

  private function orderedH3Cells(mixed $raw): array {
    if (!is_array($raw) || !array_is_list($raw) || count($raw) < 1 || count($raw) > 100) {
      throw new \InvalidArgumentException('district_level_transition_h3_cells_invalid');
    }
    $seen = [];
    foreach ($raw as $index => $cell) {
      if (!is_string($cell)
        || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::TACTICAL_RESOLUTION
        || isset($seen[$cell])) {
        throw new \InvalidArgumentException('district_level_transition_h3_cell_invalid:' . $index);
      }
      $seen[$cell] = TRUE;
    }
    return array_keys($seen);
  }

  private function groundPlacement(DungeonEditorGmToolContext $context, mixed $placement_id): array {
    if (is_string($placement_id) && trim($placement_id) !== '') {
      return DungeonPlanSteps::placement($context->model(), $placement_id);
    }
    $streets = array_values(array_filter(
      (array) ($context->model()['placements'] ?? []),
      fn(array $placement): bool => ($context->roomVersion((string) $placement['version_id'])['room_type'] ?? '') === 'street',
    ));
    if (count($streets) !== 1) {
      throw new \DomainException('district_level_transition_ground_unresolved');
    }
    return $streets[0];
  }

}
