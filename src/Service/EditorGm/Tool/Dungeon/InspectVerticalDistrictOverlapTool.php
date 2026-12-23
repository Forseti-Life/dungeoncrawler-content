<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Reports overlap and previews transitions for vertically stacked districts.
 */
final class InspectVerticalDistrictOverlapTool implements EditorGmToolInterface {

  public function __construct(
    private readonly VerticalDistrictOverlapService $service,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'inspect_vertical_district_overlap',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'Inspects two vertically stacked districts in the same H3 column and previews a five-cell stair transition with a deterministic preview_hash. Read-only.',
      FALSE,
      'VerticalDistrictOverlapService::inspect()',
      [
        EditorGmToolDefinition::argument('other_district_draft_id', 'string', TRUE, 'Draft ID of the adjacent-level district in the same H3 column.'),
        EditorGmToolDefinition::argument('current_ground_placement_id', 'string', FALSE, 'Optional street/ground placement ID for the current district. Auto-detected when omitted.'),
        EditorGmToolDefinition::argument('other_ground_placement_id', 'string', FALSE, 'Optional street/ground placement ID for the other district. Auto-detected when omitted.'),
        EditorGmToolDefinition::argument('h3_cells', 'array', FALSE, 'Optional ordered five R14 H3 cells for the current district path. Uses recommended_path when omitted.'),
        EditorGmToolDefinition::argument('other_h3_cells', 'array', FALSE, 'Optional ordered five R14 H3 cells for the other district path. Defaults to h3_cells.'),
      ]
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    return $this->service->inspect($context, $arguments);
  }

}
