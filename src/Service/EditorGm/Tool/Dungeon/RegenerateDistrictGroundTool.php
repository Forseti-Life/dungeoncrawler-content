<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Regenerates the immutable forest-ground layer in an active district draft.
 */
final class RegenerateDistrictGroundTool implements EditorGmToolInterface {

  public function __construct(private readonly DungeonEditorService $dungeonEditor) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'regenerate_district_ground',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Replace the current generated district-ground room with a fresh forest-profile ground layer. Authored rooms and their placements are retained.',
      TRUE,
      'DungeonEditorService::regenerateDistrictGround()',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current district draft revision.'),
        EditorGmToolDefinition::argument('trace_id', 'string', FALSE, 'Client correlation ID for regeneration trace logs.'),
        EditorGmToolDefinition::argument('seed', 'integer', FALSE, 'Optional deterministic district seed.'),
        EditorGmToolDefinition::argument('distribution', 'string', FALSE, 'Terrain distribution: clustered|scattered.'),
        EditorGmToolDefinition::argument('wall_percent', 'integer', FALSE, 'Generated wall percentage, 0..100.'),
        EditorGmToolDefinition::argument('grass_percent', 'integer', FALSE, 'Generated grass percentage, 0..100.'),
        EditorGmToolDefinition::argument('route_width', 'integer', FALSE, 'Protected route width, 1..5.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $trace_id = trim((string) ($arguments['trace_id'] ?? ''));
    $trace_id = $trace_id !== '' ? substr($trace_id, 0, 64) : (string) $context->draftId;
    $expected_revision = EditorGmToolContext::requireInt($arguments, 'expected_revision');
    $logger = \Drupal::logger('dungeoncrawler_district_regeneration');
    $logger->notice('Regeneration tool start trace=@trace draft=@draft expected_revision=@revision', [
      '@trace' => $trace_id,
      '@draft' => $context->draftId,
      '@revision' => $expected_revision,
    ]);
    try {
      $result = $this->dungeonEditor->regenerateDistrictGround(
        $context->draftId,
        $expected_revision,
        $trace_id,
        array_intersect_key($arguments, array_flip([
          'seed',
          'distribution',
          'wall_percent',
          'grass_percent',
          'route_width',
        ])),
      );
      $draft = $result['draft'];
      $logger->notice(
        'Regeneration tool committed trace=@trace draft=@draft revision=@revision seed=@seed removed=@removed',
        [
          '@trace' => $trace_id,
          '@draft' => $context->draftId,
          '@revision' => (int) $draft['revision'],
          '@seed' => (string) $result['generation_seed'],
          '@removed' => (int) $result['removed_ground_placements'],
        ],
      );
      return [
        'state' => 'district_ground_regenerated',
        'trace_id' => $trace_id,
        'removed_ground_placements' => (int) $result['removed_ground_placements'],
        'generation_seed' => (string) $result['generation_seed'],
        'revision' => (int) $draft['revision'],
        'next_step' => 'Review the regenerated ground, then validate and publish the district.',
      ];
    }
    catch (\Throwable $exception) {
      $logger->error('Regeneration tool failed trace=@trace draft=@draft error=@error', [
        '@trace' => $trace_id,
        '@draft' => $context->draftId,
        '@error' => $exception->getMessage(),
      ]);
      throw $exception;
    }
  }

}
