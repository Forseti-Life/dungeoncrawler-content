<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDungeonLayoutPlanService;
use Drupal\dungeoncrawler_content\Service\Generation\GenerationVocabulary;

/**
 * Compatibility wrapper for the former preview-only layout entry point.
 *
 * New callers and behavior belong in GenerateSiteTool / SiteGeneration.
 * Keep this class only for existing direct tool callers; do not expand it.
 */
final class GenerateDungeonLayoutTool implements EditorGmToolInterface {

  public function __construct(private readonly EditorCanonicalGenerationPlanService $generation) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'generate_dungeon_layout',
      EditorGmToolDefinition::FAMILY_PLANNING,
      'Generate one internally connected dungeon as a place_room/link_ports command_plan using published room versions only; this planner does not implement cross-district walking.',
      FALSE,
      'propose only; execution requires preview_command_plan/apply_dungeon_commands through DungeonEditorService',
      [
        EditorGmToolDefinition::argument('prompt', 'string', TRUE, 'Original dungeon request, 1..2000 chars.'),
        EditorGmToolDefinition::argument('theme', 'string', FALSE, 'Optional theme, 0..100 chars. Suggested values: ' . implode('|', GenerationVocabulary::GENERATION_THEMES) . '.'),
        EditorGmToolDefinition::argument('room_count', 'integer', FALSE, 'Number of room placements, 3..' . CanonicalDungeonLayoutPlanService::DUNGEON_MAX_PLACEMENTS . ', default 3.'),
        EditorGmToolDefinition::argument('level', 'integer', FALSE, 'Dungeon level -1..25, default 1.'),
        EditorGmToolDefinition::argument('link_kind', 'string', FALSE, 'hallway|archway|door|hatch|portcullis|secret_door|magical_barrier|collapsed|bridge|stairs|one_way_drop.'),
        EditorGmToolDefinition::argument('link_direction', 'string', FALSE, 'bidirectional|one_way.'),
        EditorGmToolDefinition::argument('default_state', 'string', FALSE, 'open|closed|locked|barred|trapped|triggered|destroyed.'),
        EditorGmToolDefinition::argument('seed', 'integer', FALSE, 'Optional deterministic seed 0..2147483647.'),
        EditorGmToolDefinition::argument('required_room_ids', 'array', FALSE, 'Published room IDs that must each appear exactly once; room_count must match the list length.'),
        EditorGmToolDefinition::argument('publication_ready', 'boolean', FALSE, 'When true, nonterminal rooms need one exit port and the final room must have no exit ports.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    return $this->generation->generateDungeonLayout($arguments, $context);
  }

}
