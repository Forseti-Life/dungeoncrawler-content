<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobRecoveryQueryService;

/**
 * Explicitly retries one failed district or elevation generation job.
 */
final class RetryDistrictGenerationTool implements EditorGmToolInterface {

  public function __construct(private readonly DistrictJobRecoveryQueryService $recovery) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'retry_district_generation',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Retry one failed district or elevation job using its saved request. This cannot retry pending or running jobs and does not publish content.',
      TRUE,
      'DistrictJobRecoveryQueryService::retryFailed()',
      [
        EditorGmToolDefinition::argument('scope', 'string', TRUE, 'Job type to retry: district or elevation.'),
        EditorGmToolDefinition::argument('campaign_id', 'integer', TRUE, 'Campaign owning the district job.'),
        EditorGmToolDefinition::argument('world_id', 'string', TRUE, 'World containing the district.'),
        EditorGmToolDefinition::argument('level_id', 'integer', TRUE, 'World layer containing the district.'),
        EditorGmToolDefinition::argument('h3_r10', 'string', TRUE, 'H3 resolution-10 district cell.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    DungeonEditorGmToolContext::of($context);
    $scope = EditorGmToolContext::requireString($arguments, 'scope');
    if (!in_array($scope, DistrictJobRecoveryQueryService::SCOPES, TRUE)) {
      throw new \InvalidArgumentException('district_generation_retry_scope_invalid');
    }
    $campaign_id = EditorGmToolContext::requireInt($arguments, 'campaign_id');
    $world_id = EditorGmToolContext::requireString($arguments, 'world_id');
    $level_id = EditorGmToolContext::requireInt($arguments, 'level_id');
    $h3_r10 = EditorGmToolContext::requireString($arguments, 'h3_r10');

    try {
      $retried = $this->recovery->retryFailedForIdentity($scope, $campaign_id, $world_id, $level_id, $h3_r10);
    }
    catch (\RuntimeException $exception) {
      return ['message' => DistrictGenerationToolMessage::retryFailure($scope, $exception->getMessage())];
    }

    $label = $scope === DistrictJobRecoveryQueryService::SCOPE_DISTRICT ? 'district' : 'elevation';
    return [
      'message' => $retried
        ? sprintf('The failed %s job has been queued for retry using its saved request. This did not create or publish a district.', $label)
        : sprintf('The failed %s job was not queued for retry. Inspect generation readiness before trying again.', $label),
    ];
  }

}
