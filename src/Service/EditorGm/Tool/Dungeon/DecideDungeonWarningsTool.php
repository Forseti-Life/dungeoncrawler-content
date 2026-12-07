<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/** Records explicit decisions through the shared warning review authority. */
final class DecideDungeonWarningsTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'decide_dungeon_warnings',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Accept or reopen the explicitly requested current district warnings. An intentionally empty site can have its contents check deferred by accepting its empty-site warning. Never accept errors or make a decision without the author requesting it. For natural-language requests the server supplies current warning IDs and draft revision.',
      TRUE,
      'EditorWarningReview',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current district draft revision.'),
        EditorGmToolDefinition::argument('warning_ids', 'array', TRUE, 'Exact current warning IDs in the requested scope.'),
        EditorGmToolDefinition::argument('scope', 'string', TRUE, 'all or empty_site.'),
        EditorGmToolDefinition::argument('decision', 'string', TRUE, 'accept or reopen.'),
      ],
    );
  }

  public function prepare(DungeonEditorGmToolContext $context, string $scope, string $decision): array {
    [$draft, $warnings] = $context->dungeonEditor->warningDecisionSnapshot($context->draftId, $scope);
    return [
      'expected_revision' => (int) $draft['revision'],
      'warning_ids' => array_keys($warnings),
      'scope' => $scope,
      'decision' => $decision,
    ];
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $result = $context->dungeonEditor->decideWarnings(
      $context->draftId,
      EditorGmToolContext::requireInt($arguments, 'expected_revision'),
      EditorGmToolContext::requireArray($arguments, 'warning_ids'),
      EditorGmToolContext::requireString($arguments, 'scope'),
      EditorGmToolContext::requireString($arguments, 'decision'),
    );
    $context->invalidate();
    return $result;
  }

}
