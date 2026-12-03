<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Geometry\DungeonReflowPlanner;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;

/**
 * Previews or atomically applies a compacted or expanded dungeon layout.
 */
final class ReflowDungeonTool implements EditorGmToolInterface {

  public function __construct(private readonly CanonicalRoomBuildService $rooms) {}

  /**
   * {@inheritdoc}
   */
  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'reflow_dungeon',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Preview or apply a compact or expanded dungeon layout. Keeps each room and its contents intact, preserves placement IDs, rotations, links and regions, and spaces separate rooms and district-ground objects by the requested number of clear hexes. A district ground is resized to a buffered shape and published as a new room version. Defaults to preview; apply=true requires the previewed draft revision. Refuses unsafe or stale work instead of partially applying it.',
      TRUE,
      'DungeonReflowPlanner, CanonicalRoomBuildService and DungeonEditorService',
      [
        EditorGmToolDefinition::argument('mode', 'string', TRUE, 'compact or expand.'),
        EditorGmToolDefinition::argument('gap', 'integer', FALSE, 'Minimum clear hexes between rooms and ground objects, default 3, range 0-20.'),
        EditorGmToolDefinition::argument('buffer', 'integer', FALSE, 'Clear hexes between district contents and ground edge, default 10, range 1-50.'),
        EditorGmToolDefinition::argument('apply', 'boolean', FALSE, 'False previews without writes; true applies atomically.'),
        EditorGmToolDefinition::argument('expected_revision', 'integer', FALSE, 'Required when apply is true; use the previewed revision.'),
      ],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $mode = EditorGmToolContext::requireString($arguments, 'mode');
    $gap = isset($arguments['gap']) ? EditorGmToolContext::requireInt($arguments, 'gap') : 3;
    $buffer = isset($arguments['buffer']) ? EditorGmToolContext::requireInt($arguments, 'buffer') : 10;
    $apply = $arguments['apply'] ?? FALSE;
    if (!is_bool($apply)) {
      throw new \InvalidArgumentException('dungeon_reflow_apply_invalid');
    }
    if (!$apply) {
      return $this->buildPreview($context, $mode, $gap, $buffer)['summary'];
    }
    $expected = EditorGmToolContext::requireInt($arguments, 'expected_revision');
    $outcome = $context->dungeonEditor->applyRoomReflow($context->draftId, $expected, function () use ($context, $mode, $gap, $buffer): array {
      $context->invalidate();
      $preview = $this->buildPreview($context, $mode, $gap, $buffer);
      $moves = $preview['plan']['moves'];
      if ($preview['street'] !== NULL) {
        $built = $this->rooms->reflowStreet(
          $preview['street']['room_id'],
          $preview['street']['version_id'],
          $preview['plan']['ground'],
          sprintf('Dungeon GM %s layout: %d clear hexes and %d edge buffer.', $mode, $gap, $buffer),
        );
        $moves[] = [
          'placement_id' => $preview['street']['placement_id'],
          'origin' => $preview['street']['origin'],
          'version_id' => $built['version_id'],
        ];
      }
      return [
        'moves' => $moves,
        'summary' => $preview['summary'],
      ];
    });
    $context->invalidate();
    $summary = $outcome['prepared']['summary'];
    $summary['applied'] = TRUE;
    $summary['result_revision'] = $outcome['result']['result_revision'];
    return $summary;
  }

  /**
   * Builds the same plan used by preview and execution.
   */
  private function buildPreview(DungeonEditorGmToolContext $context, string $mode, int $gap, int $buffer): array {
    $model = $context->model();
    $street = NULL;
    $ground = NULL;
    if (($model['kind'] ?? '') === 'district') {
      $streets = array_values(array_filter($model['placements'], static fn(array $p): bool => ($p['room']['room_type'] ?? '') === 'street'));
      if (count($streets) !== 1) {
        throw new \DomainException('dungeon_reflow_requires_one_street');
      }
      $street = $streets[0];
      $ground = $context->roomVersion($street['version_id']);
    }
    $plan = DungeonReflowPlanner::plan($model['placements'], $street, $ground, $mode, $gap, $buffer);
    $before = $ground === NULL ? NULL : count($ground['hexes']);
    $after = $ground === NULL ? NULL : count($plan['ground']['hexes']);
    if ($ground !== NULL && (($mode === 'compact' && $after >= $before) || ($mode === 'expand' && $after <= $before))) {
      throw new \DomainException('dungeon_reflow_area_not_changed_in_requested_direction');
    }
    return [
      'street' => $street,
      'plan' => $plan,
      'summary' => [
        'mode' => $mode,
        'draft_revision' => (int) $context->draft()['revision'],
        'gap' => $gap,
        'buffer' => $buffer,
        'centre' => $plan['centre'],
        'bounds' => $plan['bounds'],
        'room_moves' => $plan['moves'],
        'ground_object_moves' => $plan['object_moves'],
        'ground_hexes_before' => $before,
        'ground_hexes_after' => $after,
        'layout_hexes_before' => $plan['layout_hexes_before'] ?? NULL,
        'layout_hexes_after' => $plan['layout_hexes_after'] ?? NULL,
        'applied' => FALSE,
      ],
    ];
  }

}
