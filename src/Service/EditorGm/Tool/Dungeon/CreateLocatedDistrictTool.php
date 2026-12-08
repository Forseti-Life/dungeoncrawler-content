<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DistrictInstantiationService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Claims an unoccupied canonical world-layer cell and attaches its district.
 */
final class CreateLocatedDistrictTool implements EditorGmToolInterface {

  public function __construct(
    private readonly DistrictInstantiationService $districts,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'create_located_district',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Create a standard district draft in an unoccupied canonical world + signed level + H3 R10 cell, then attach it to the specified chapter of an editable storyline draft. The district footprint remains the fixed canonical R10/R14 size. Does not publish the district or storyline.',
      TRUE,
      'DungeonEditorService::createLocatedDistrictDraft() + StorylineAuthoringDraftService::applyDraftOperations()',
      [
        EditorGmToolDefinition::argument('world_id', 'string', TRUE, 'Canonical world identity.'),
        EditorGmToolDefinition::argument('level_id', 'integer', TRUE, 'Signed level within the world; for example -2, -1, 0, or 1.'),
        EditorGmToolDefinition::argument('h3_cell', 'string', TRUE, 'Unoccupied canonical H3 resolution-10 district cell, not a display-only R9 aggregate.'),
        EditorGmToolDefinition::argument('map_context_id', 'string', TRUE, 'Geographic map context for the district.'),
        EditorGmToolDefinition::argument('name', 'string', TRUE, 'District name.'),
        EditorGmToolDefinition::argument('storyline_draft_id', 'string', TRUE, 'Editable storyline draft that will own this district reference.'),
        EditorGmToolDefinition::argument('expected_storyline_revision', 'integer', TRUE, 'Current storyline draft revision.'),
        EditorGmToolDefinition::argument('chapter_id', 'string', TRUE, 'Existing chapter to bind the district to.'),
        EditorGmToolDefinition::argument('purpose', 'string', TRUE, 'Story purpose for this district.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    DungeonEditorGmToolContext::of($context);
    $result = $this->districts->createAndAttach(
      EditorGmToolContext::requireString($arguments, 'h3_cell'),
      EditorGmToolContext::requireString($arguments, 'map_context_id'),
      EditorGmToolContext::requireString($arguments, 'name'),
      EditorGmToolContext::requireString($arguments, 'world_id'),
      EditorGmToolContext::requireInt($arguments, 'level_id'),
      EditorGmToolContext::requireString($arguments, 'storyline_draft_id'),
      EditorGmToolContext::requireInt($arguments, 'expected_storyline_revision'),
      EditorGmToolContext::requireString($arguments, 'chapter_id'),
      EditorGmToolContext::requireString($arguments, 'purpose'),
    );
    $district = $result['district'];
    $storyline = $result['storyline'];
    return [
      'state' => 'district_draft_created_and_attached',
      'district' => [
        'dungeon_id' => $district['dungeon_id'],
        'draft_id' => (string) ($district['draft_id'] ?? ''),
        'name' => $district['dungeon']['name'] ?? (string) ($arguments['name'] ?? ''),
        'world_id' => $district['world_id'],
        'level_id' => $district['level_id'],
        'h3_cell' => $district['h3_cell'],
        'map_context_id' => $district['map_context_id'],
        'published' => $district['published'],
      ],
      'storyline' => [
        'draft_id' => $storyline['draft_id'],
        'chapter_id' => $storyline['chapter_id'],
        'result_revision' => $storyline['result_revision'],
        'operation_id' => $storyline['operation_id'],
        'published' => $storyline['published'],
      ],
      'next_step' => 'Review the district draft, build its rooms, then validate and publish it when ready.',
    ];
  }

}
