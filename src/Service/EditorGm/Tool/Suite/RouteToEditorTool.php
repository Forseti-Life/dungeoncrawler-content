<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService;

/**
 * Resolves the editor deep link for one subject so the assistant can route the author.
 */
final class RouteToEditorTool implements EditorGmToolInterface {

  public function __construct(private readonly EditorSuiteService $suite) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'route_to_editor',
      EditorGmToolDefinition::FAMILY_PLANNING,
      'Resolve the deep link into the editor that owns a room, district, definition family, or world-location selection so the author can be routed there.',
      FALSE,
      'EditorSuiteService::editorUrl()',
      [
        EditorGmToolDefinition::argument('kind', 'string', TRUE, 'room, dungeon, world, or definition_family.'),
        EditorGmToolDefinition::argument('id', 'string', FALSE, 'Subject id; omit for the editor landing page.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $kind = EditorGmToolContext::requireString($arguments, 'kind');
    $id = $arguments['id'] ?? '';
    if (!is_string($id)) {
      throw new \InvalidArgumentException('argument_invalid:id');
    }
    $route = $this->suite->editorUrl($kind, trim($id));
    $storyline_draft_id = $context instanceof DungeonEditorGmToolContext
      ? $context->selectedStorylineDraftId()
      : ($context->surfaceId() === 'storyline_builder' ? $context->draftId : NULL);
    if ($kind === 'world' && $storyline_draft_id !== NULL && $storyline_draft_id !== '') {
      $route .= (str_contains($route, '?') ? '&' : '?') . 'storyline_draft_id=' . rawurlencode($storyline_draft_id);
    }
    return ['kind' => $kind, 'id' => $id, 'route' => $route];
  }

}
