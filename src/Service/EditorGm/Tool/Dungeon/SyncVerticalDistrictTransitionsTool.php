<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Applies confirmed vertical stair transitions between stacked districts.
 */
final class SyncVerticalDistrictTransitionsTool implements EditorGmToolInterface {

  public function __construct(
    private readonly VerticalDistrictOverlapService $service,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'sync_vertical_district_transitions',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'After explicit author confirmation, writes complementary stair profiles on both vertically stacked districts and publishes the two reciprocal one-way canonical level connectors.',
      TRUE,
      'CanonicalRoomBuildService + ConnectorDefinitionService::saveCanonicalConnectors()',
      [
        EditorGmToolDefinition::argument('other_district_draft_id', 'string', TRUE, 'Draft ID of the adjacent-level district in the same H3 column.'),
        EditorGmToolDefinition::argument('current_ground_placement_id', 'string', FALSE, 'Optional street/ground placement ID for the current district.'),
        EditorGmToolDefinition::argument('other_ground_placement_id', 'string', FALSE, 'Optional street/ground placement ID for the other district.'),
        EditorGmToolDefinition::argument('h3_cells', 'array', FALSE, 'Optional ordered five R14 H3 cells for the current district path.'),
        EditorGmToolDefinition::argument('other_h3_cells', 'array', FALSE, 'Optional ordered five R14 H3 cells for the other district path.'),
        EditorGmToolDefinition::argument('current_revision', 'integer', TRUE, 'Current district draft revision observed during preview.'),
        EditorGmToolDefinition::argument('other_revision', 'integer', TRUE, 'Other district draft revision observed during preview.'),
        EditorGmToolDefinition::argument('preview_hash', 'string', TRUE, 'Deterministic preview_hash from inspect_vertical_district_overlap.'),
        EditorGmToolDefinition::argument('confirmed', 'boolean', TRUE, 'Must be true after explicit author confirmation of the previewed transition.'),
      ]
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    return $this->service->sync($context, $arguments);
  }

}
