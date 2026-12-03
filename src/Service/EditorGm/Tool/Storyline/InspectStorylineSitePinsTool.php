<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\StorylineDungeonManifestService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;

/**
 * Inspects whether the draft's currently published sites can be pinned.
 */
final class InspectStorylineSitePinsTool implements EditorGmToolInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly StorylineDungeonManifestService $manifests,
    private readonly StorylineRealizationService $realization,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'inspect_storyline_site_pins',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'Inspect the current published versions of the draft\'s listed sites for exact dungeon, room, connector and placed-object pins, and report unresolved code-derived actor quests. This does not establish ownership or a complete storyline manifest.',
      FALSE,
      'StorylineDungeonManifestService::describeSet()',
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $draft = $context->draft();
    $specs = $draft['payload']['objects']['dungeons']['generation_specs'] ?? [];
    if (!is_array($specs) || !array_is_list($specs)) {
      throw new \UnexpectedValueException('storyline_site_pin_specs_invalid');
    }
    $ids = [];
    foreach ($specs as $spec) {
      if (!is_array($spec) || !is_string($spec['dungeon_id'] ?? NULL) || trim($spec['dungeon_id']) === '') {
        throw new \UnexpectedValueException('storyline_site_pin_id_invalid');
      }
      $ids[trim($spec['dungeon_id'])] = TRUE;
    }
    ksort($ids, SORT_STRING);
    $pins = [];
    $sites = [];
    foreach (array_keys($ids) as $id) {
      $row = $this->database->select('dungeoncrawler_content_dungeons', 'd')
        ->fields('d', ['published_version_id', 'publication_status'])
        ->condition('dungeon_id', $id)
        ->execute()
        ->fetchAssoc();
      $version = is_array($row) ? trim((string) ($row['published_version_id'] ?? '')) : '';
      if ($version === '' || ($row['publication_status'] ?? '') !== 'published') {
        $sites[] = ['dungeon_id' => $id, 'ready' => FALSE, 'issue' => 'The site has no published version.'];
        continue;
      }
      try {
        $manifest = $this->manifests->describe($id, $version);
      }
      catch (\OutOfBoundsException $exception) {
        if (!str_starts_with($exception->getMessage(), 'dungeon_connector_snapshot_missing:')) {
          throw $exception;
        }
        $sites[] = [
          'dungeon_id' => $id,
          'version_id' => $version,
          'ready' => FALSE,
          'issue' => 'This older site publication has no publication-time connector snapshot. A new site publication is required before it can be pinned.',
        ];
        continue;
      }
      $pins[] = ['dungeon_id' => $id, 'version_id' => $version];
      $sites[] = [
        'dungeon_id' => $id,
        'version_id' => $version,
        'ready' => TRUE,
        'room_placements' => count($manifest['rooms_by_placement']),
        'placed_definition_count' => array_sum(array_map('count', $manifest['placed_definitions'])),
        'unresolved_implicit_actor_quests' => $manifest['unresolved_implicit_actor_quests'],
        'snapshot_actor_quest_defaults' => $manifest['snapshot_actor_quest_defaults'],
        'unresolved_item_quest_associations' => $manifest['unresolved_item_quest_associations'],
      ];
    }
    $direct_comparison_checked = FALSE;
    $direct_compatible = NULL;
    $direct_issue = NULL;
    if ($pins !== []) {
      $set = $this->manifests->describeSet($pins);
      $assets = $this->realization->describeStorylineAssets(
        $context->drafts->previewTemplateDefinition($context->draftId)
      );
      $definitions = [];
      foreach ($assets['actors'] as $actor) {
        $definitions[] = $context->definitions->placementSnapshot('actor', $actor['entity_ref']);
      }
      foreach ($assets['items'] as $item) {
        $definitions[] = $context->definitions->placementSnapshot('item', $item['content_id']);
      }
      try {
        $this->manifests->assertDirectDefinitionCompatibility($set, $definitions);
        $direct_compatible = TRUE;
      }
      catch (\UnexpectedValueException $exception) {
        if (!str_starts_with($exception->getMessage(), 'storyline_direct_definition_site_conflict:')) {
          throw $exception;
        }
        [, $family, $id] = explode(':', $exception->getMessage(), 3);
        $direct_compatible = FALSE;
        $direct_issue = sprintf('The directly referenced %s "%s" differs from the version in a published site room.', $family, $id);
      }
      $direct_comparison_checked = TRUE;
    }
    if ((int) ($draft['revision'] ?? -1) !== (int) ($context->drafts->getDraft($context->draftId)['revision'] ?? -1)) {
      throw new \RuntimeException('storyline_site_pin_draft_revision_changed');
    }
    return [
      'sites' => $sites,
      'site_pins_ready' => count($pins) === count($ids),
      'direct_definition_comparison_checked' => $direct_comparison_checked,
      'direct_definition_sites_checked' => count($pins),
      'listed_site_count' => count($ids),
      'direct_definition_compatible' => $direct_compatible,
      'direct_definition_issue' => $direct_issue,
      'complete_storyline_manifest_available' => FALSE,
      'note' => 'Site readiness covers dungeon, room, connector and placed-definition snapshots only. Newer room publications can freeze actor quest default lists; older room defaults come from current code and remain unresolved, not pinned. Neither pins the quest records. Item quest associations are hints, not quest pins. This also compares ready sites with current directly referenced actors and items; it does not create pins, establish ownership, or validate the complete storyline manifest.',
    ];
  }

}
