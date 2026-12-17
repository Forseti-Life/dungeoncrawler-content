<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DistrictInstantiationService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Ensures one adjacent-level district exists and connects it to this district.
 */
final class EnsureAdjacentDistrictTransitionTool implements EditorGmToolInterface {

  public function __construct(
    private readonly DistrictInstantiationService $districts,
    private readonly StorylineAuthoringDraftService $storylines,
    private readonly CanonicalRoomBuildService $rooms,
    private readonly ConnectorDefinitionService $connectors,
    private readonly UuidInterface $uuid,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'ensure_adjacent_district_transition',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Ensure the selected adjacent signed level exists at the same H3 R10 cell, bind it to the current storyline draft when newly created, and write a paired five-cell stair transition between both district grounds.',
      TRUE,
      'DistrictInstantiationService::createAndAttach() + CreatePairedDistrictStairsTool',
      [
        EditorGmToolDefinition::argument('target_level_id', 'integer', TRUE, 'Adjacent signed level; must differ from the current level by exactly one.'),
        EditorGmToolDefinition::argument('name', 'string', FALSE, 'Name used only when the adjacent district must be created.'),
        EditorGmToolDefinition::argument('purpose', 'string', FALSE, 'Story purpose used only when the adjacent district must be created.'),
        EditorGmToolDefinition::argument('h3_cells', 'array', FALSE, 'Optional five contiguous H3 R14 cells; defaults to a centered north-south run.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $current = $context->dungeon();
    $current_level = (int) ($current['metadata']['level_id'] ?? PHP_INT_MIN);
    $target_level = EditorGmToolContext::requireInt($arguments, 'target_level_id');
    if ($current_level === PHP_INT_MIN || abs($current_level - $target_level) !== 1) {
      throw new \DomainException('adjacent_district_level_invalid');
    }
    $world_id = trim((string) ($current['metadata']['world_id'] ?? ''));
    $context_id = trim((string) ($current['metadata']['map_context_id'] ?? ''));
    $origin = is_array($current['metadata']['h3_origin'] ?? NULL)
      ? $current['metadata']['h3_origin']
      : [];
    if ($world_id === '' || $context_id === '' || !isset($origin['latitude'], $origin['longitude'])) {
      throw new \DomainException('adjacent_district_location_missing');
    }
    $anchor = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $cell = H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION);
    $matches = array_values(array_filter(
      $context->dungeonEditor->districtLocationCatalog(TRUE),
      static fn(array $district): bool => ($district['world_id'] ?? NULL) === $world_id
        && ($district['level_id'] ?? NULL) === $target_level
        && strtolower((string) ($district['h3_cell'] ?? '')) === $cell,
    ));
    if (count($matches) > 1) {
      throw new \DomainException('adjacent_district_ambiguous:' . $target_level);
    }

    $created = FALSE;
    if ($matches === []) {
      $parents = array_values(array_filter(
        $context->dungeonEditor->storylineParents((string) $current['dungeon_id']),
        static fn(array $storyline): bool => ($storyline['status'] ?? '') === 'editing',
      ));
      if (count($parents) !== 1) {
        throw new \DomainException('adjacent_district_storyline_context_invalid');
      }
      $storyline_id = (string) $parents[0]['draft_id'];
      $storyline = $this->storylines->getDraft($storyline_id);
      $flow = is_array($storyline['payload']['process_flow'] ?? NULL) ? $storyline['payload']['process_flow'] : [];
      $chapters = array_values(array_filter(is_array($flow['chapters'] ?? NULL) ? $flow['chapters'] : [], 'is_array'));
      $scene_rows = array_key_exists('scenes', $flow) && is_array($flow['scenes'])
        ? $flow['scenes']
        : (is_array($flow['journal_entries'] ?? NULL) ? $flow['journal_entries'] : []);
      $first_scene = is_array($scene_rows[0] ?? NULL) ? $scene_rows[0] : [];
      $chapter_id = trim((string) ($chapters[0]['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        $chapter_id = trim((string) ($first_scene['chapter_id'] ?? 'storyline-chapter'))
          ?: 'storyline-chapter';
      }
      $created_result = $this->districts->createAndAttach(
        $cell,
        $context_id,
        trim((string) ($arguments['name'] ?? ('Storyline Level ' . $target_level))),
        $world_id,
        $target_level,
        $storyline_id,
        (int) $storyline['revision'],
        $chapter_id,
        trim((string) ($arguments['purpose'] ?? ('District level ' . $target_level . ' linked to the storyline entry district.'))),
      );
      $other_draft_id = (string) ($created_result['district']['draft_id'] ?? '');
      $created = TRUE;
    }
    else {
      $other_draft_id = (string) ($context->dungeonEditor->latestAccessibleDraftId((string) $matches[0]['dungeon_id']) ?? '');
      if ($other_draft_id === '') {
        $other_draft_id = (string) ($context->dungeonEditor->createDraft((string) $matches[0]['dungeon_id'])['draft_id'] ?? '');
      }
    }
    if ($other_draft_id === '') {
      throw new \DomainException('adjacent_district_draft_missing');
    }

    $other_context = new DungeonEditorGmToolContext(
      $other_draft_id,
      $context->validationProfile,
      $context->dungeonEditor,
      $context->definitions,
    );
    $current_ground = $this->groundPlacement($context);
    $other_ground = $this->groundPlacement($other_context);
    $h3_cells = array_key_exists('h3_cells', $arguments)
      ? $arguments['h3_cells']
      : array_map(
        static fn(int $offset): string => H3SpatialHelper::h3CellAtOffset($anchor, 0, $offset),
        range(0, 4),
      );
    $paired = (new CreatePairedDistrictStairsTool($this->rooms, $this->connectors, $this->uuid))->execute([
      'other_district_draft_id' => $other_draft_id,
      'current_ground_placement_id' => $current_ground,
      'other_ground_placement_id' => $other_ground,
      'h3_cells' => $h3_cells,
    ], $context);
    return [
      'state' => 'adjacent_district_transition_ensured',
      'created' => $created,
      'other_district_draft_id' => $other_draft_id,
      'target_level_id' => $target_level,
      'paired_transition' => $paired,
    ];
  }

  private function groundPlacement(DungeonEditorGmToolContext $context): string {
    $grounds = array_values(array_filter(
      (array) ($context->model()['placements'] ?? []),
      fn(array $placement): bool => trim((string) ($context->roomVersion(
        (string) ($placement['version_id'] ?? '')
      )['metadata']['district_footprint_anchor'] ?? '')) !== '',
    ));
    if (count($grounds) !== 1) {
      throw new \DomainException('adjacent_district_ground_unresolved');
    }
    return (string) $grounds[0]['placement_id'];
  }
}
