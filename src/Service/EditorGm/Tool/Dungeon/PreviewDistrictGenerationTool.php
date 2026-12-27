<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;

/**
 * Previews district generation without scheduling or writing a job.
 */
final class PreviewDistrictGenerationTool implements EditorGmToolInterface {

  public function __construct(private readonly DistrictGenerationCoordinator $coordinator) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'preview_district_generation',
      EditorGmToolDefinition::FAMILY_PLANNING,
      'Preview the district profile, location, region, elevation and readiness. This is read-only and does not create or publish a district.',
      FALSE,
      'DistrictGenerationCoordinator::preview()',
      [
        EditorGmToolDefinition::argument('h3_r10', 'string', FALSE, 'H3 resolution-10 district cell; provide this or h3_origin.'),
        EditorGmToolDefinition::argument('h3_origin', 'object', FALSE, 'Map origin with latitude and longitude; provide this or h3_r10.'),
        EditorGmToolDefinition::argument('profile_id', 'string', TRUE, 'District generation profile or profile alias.'),
        EditorGmToolDefinition::argument('world_id', 'string', FALSE, 'Optional world name.'),
        EditorGmToolDefinition::argument('level_id', 'integer', FALSE, 'Optional world layer.'),
        EditorGmToolDefinition::argument('campaign_id', 'integer', FALSE, 'Optional owning campaign.'),
        EditorGmToolDefinition::argument('source_scope', 'string', FALSE, 'Optional content scope.'),
        EditorGmToolDefinition::argument('map_context_id', 'string', FALSE, 'Optional map context identifier.'),
        EditorGmToolDefinition::argument('seed', 'integer', FALSE, 'Optional deterministic generation seed.'),
        EditorGmToolDefinition::argument('h3_r8', 'string', FALSE, 'Optional expected H3 resolution-8 parent cell.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    DungeonEditorGmToolContext::of($context);
    $result = $this->coordinator->preview($arguments);
    return ['message' => DistrictGenerationToolMessage::preview((array) ($result['preview'] ?? []))];
  }

}
