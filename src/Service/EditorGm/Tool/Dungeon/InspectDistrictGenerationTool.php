<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobRecoveryQueryService;

/**
 * Reports generation readiness for one world-layer district.
 */
final class InspectDistrictGenerationTool implements EditorGmToolInterface {

  public function __construct(private readonly DistrictJobRecoveryQueryService $recovery) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'inspect_district_generation',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'Read the current district and elevation job readiness without changing either job or any content.',
      FALSE,
      'DistrictJobRecoveryQueryService::readiness()',
      [
        EditorGmToolDefinition::argument('campaign_id', 'integer', TRUE, 'Campaign owning the district job.'),
        EditorGmToolDefinition::argument('world_id', 'string', TRUE, 'World containing the district.'),
        EditorGmToolDefinition::argument('level_id', 'integer', TRUE, 'World layer containing the district.'),
        EditorGmToolDefinition::argument('h3_r10', 'string', TRUE, 'H3 resolution-10 district cell.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    DungeonEditorGmToolContext::of($context);
    $campaign_id = EditorGmToolContext::requireInt($arguments, 'campaign_id');
    $world_id = EditorGmToolContext::requireString($arguments, 'world_id');
    $level_id = EditorGmToolContext::requireInt($arguments, 'level_id');
    $h3_r10 = EditorGmToolContext::requireString($arguments, 'h3_r10');

    $readiness = $this->recovery->readiness($campaign_id, $world_id, $level_id, $h3_r10);
    return ['message' => DistrictGenerationToolMessage::readiness($readiness)];
  }

}
