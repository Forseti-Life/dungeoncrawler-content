<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDungeonLayoutPlanService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\Generation\GenerationVocabulary;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;

/**
 * Builds the site a storyline specifies, from its story brief.
 *
 * Compatibility adapter: GenerateSiteTool is the canonical entry point.
 * Keep this class for existing callers; new site behavior belongs in the
 * generate_site orchestrator/profile services.
 *
 * Saved state is the cursor: each call builds the next rooms the brief names
 * that the room library lacks, within a time budget, and once every room
 * exists it lays them out and links them in this dungeon draft. Calling it
 * again continues where the last call stopped. It never publishes.
 */
final class BuildSiteFromStoryBriefTool implements EditorGmToolInterface {

  private const TIME_BUDGET_SECONDS = 60.0;
  private const MAX_ROOMS = CanonicalDungeonLayoutPlanService::DUNGEON_MAX_PLACEMENTS;

  public function __construct(
    private readonly StorylineAuthoringDraftService $storylines,
    private readonly CanonicalRoomBuildService $rooms,
    private readonly EditorCanonicalGenerationPlanService $generation,
    private readonly UuidInterface $uuid,
    private readonly ?EnsureAdjacentDistrictTransitionTool $vertical = NULL,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'build_site_from_story_brief',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Build this dungeon as the storyline that uses it specifies: create each room the story names that does not exist yet, then place and link the rooms in this draft. Works in steps; call it again to continue. Does not publish.',
      TRUE,
      'CanonicalRoomBuildService::build(); DungeonEditorService::applyCommand()',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current dungeon draft revision.'),
        EditorGmToolDefinition::argument('storyline_draft_id', 'string', FALSE, 'Which storyline to build for, when more than one names this dungeon.'),
        EditorGmToolDefinition::argument('theme', 'string', FALSE, 'Optional generation theme: ' . implode('|', GenerationVocabulary::GENERATION_THEMES) . '.'),
        EditorGmToolDefinition::argument('prompt', 'string', FALSE, 'Optional author direction appended to the storyline requirements.'),
        EditorGmToolDefinition::argument('seed', 'integer', FALSE, 'Optional deterministic site seed 0..2147483647.'),
        EditorGmToolDefinition::argument('room_count', 'integer', FALSE, 'Requested room count; must include every required story room.'),
        EditorGmToolDefinition::argument('link_kind', 'string', FALSE, 'Room link kind.'),
        EditorGmToolDefinition::argument('link_direction', 'string', FALSE, 'Room link direction.'),
        EditorGmToolDefinition::argument('default_state', 'string', FALSE, 'Room link default state.'),
        EditorGmToolDefinition::argument('level_openings', 'array', FALSE, 'Optional adjacent level openings to connect and materialize after layout: above and/or below. Each resolves or creates the adjacent signed-level district at the same H3 R10 cell and writes paired stair terrain and connectors.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $draft = $context->draft();
    if (EditorGmToolContext::requireInt($arguments, 'expected_revision') !== (int) $draft['revision']) {
      throw new \DomainException('dungeon_draft_revision_conflict');
    }
    $openings = $this->requestedLevelOpenings($arguments);
    if ($openings !== []) {
      if ($this->vertical === NULL) {
        throw new \LogicException('level_openings_require_adjacent_district_services');
      }
      if (!is_int($context->dungeon()['metadata']['level_id'] ?? NULL)) {
        throw new \DomainException('level_openings_require_district_level');
      }
    }
    $dungeon_id = (string) $context->dungeon()['dungeon_id'];
    $storyline_draft_id = $arguments['storyline_draft_id'] ?? NULL;
    if ($storyline_draft_id === NULL || $storyline_draft_id === '') {
      $storyline_draft_id = $context->selectedStorylineDraftId();
    }
    $story = $this->story($dungeon_id, $storyline_draft_id);
    $room_briefs = array_column($story['rooms'], NULL, 'room_id');
    // The site is a path from its entrance: the entrance comes first.
    $entrance = $story['entrance_room'];
    if ($entrance !== '' && isset($room_briefs[$entrance])) {
      $room_briefs = [$entrance => $room_briefs[$entrance]] + $room_briefs;
    }
    if ($room_briefs === []) {
      throw new \DomainException(sprintf("story_site_has_no_rooms: storyline '%s' names no rooms for '%s'.", $story['title'], $dungeon_id));
    }
    if (count($room_briefs) > self::MAX_ROOMS) {
      throw new \DomainException(sprintf(
        "story_site_too_large: storyline '%s' puts %d rooms in '%s'; one site can be laid out with at most %d. Split the site in the storyline.",
        $story['title'],
        count($room_briefs),
        $dungeon_id,
        self::MAX_ROOMS,
      ));
    }

    $library_by_id = array_column($context->roomLibrary(), NULL, 'room_id');
    $ground_ids = array_fill_keys(array_keys(array_filter(
      $room_briefs,
      fn(array $room): bool => $this->isDistrictGroundBrief($room, $library_by_id),
    )), TRUE);
    $site_briefs = array_diff_key($room_briefs, $ground_ids);
    if ($site_briefs === []) {
      $site_briefs = $room_briefs;
    }
    $site_ids = array_keys($site_briefs);
    $last_room_id = $this->terminalRoomId($site_ids, $library_by_id);

    $started = microtime(TRUE);
    $built = [];
    $waiting = [];
    foreach ($room_briefs as $room_id => $room) {
      if (isset($ground_ids[$room_id]) && $site_briefs !== $room_briefs) {
        continue;
      }
      if ($this->rooms->isPublished($room_id)) {
        continue;
      }
      if ($built !== [] && (microtime(TRUE) - $started) >= self::TIME_BUDGET_SECONDS) {
        $waiting[] = $room_id;
        continue;
      }
      $this->rooms->build($room_id, [
        'prompt' => mb_substr(implode(' ', array_filter([
          $room['narrative'],
          $room['scene'] !== '' ? 'Scene: ' . $room['scene'] . '. ' . $room['scene_summary'] : '',
          $room['tasks'] !== [] ? 'What happens here: ' . implode(' ', $room['tasks']) : '',
          $room['starting_cast'] !== [] ? 'Who starts here: ' . implode(', ', array_column($room['starting_cast'], 'name')) . '.' : '',
          'Site: ' . $story['purpose'],
        ])), 0, 2000),
        'min_hexes' => 16,
      ], $room_id === $last_room_id ? 0 : 1, sprintf("Built for the storyline '%s'.", $story['title']));
      $built[] = $room_id;
    }
    if ($built !== []) {
      // Newly published rooms change the library this turn's context cached.
      $context->invalidate();
    }
    $progress = [
      'storyline' => $story['title'],
      'dungeon_id' => $dungeon_id,
      'rooms_in_story' => count($room_briefs),
      'rooms_built_now' => $built,
      'rooms_waiting' => $waiting,
    ];
    if ($waiting !== []) {
      return $progress + [
        'state' => 'building_rooms',
        'next_step' => sprintf('%d of %d rooms still to build. Continue building the site.', count($waiting), count($room_briefs)),
      ];
    }

    $placements = (array) ($context->dungeon()['room_placements'] ?? []);
    $placed_ids = array_fill_keys(array_column($placements, 'room_id'), TRUE);
    $missing_ids = array_values(array_filter($site_ids, static fn(string $room_id): bool => !isset($placed_ids[$room_id])));
    $this->assertRoomsFormOnePath($site_ids, $context->roomLibrary(), $story['title']);
    if ($missing_ids === []) {
      $revision = (int) $draft['revision'];
      $opening_result = $this->ensureLevelOpenings($context, $story, $openings, $revision);
      $revision = $opening_result['final_revision'];
      $validation = $context->dungeonEditor->validateDraft($context->draftId, 'publication');
      return $progress + [
        'state' => 'laid_out',
        'revision' => $revision,
        'final_revision' => $revision,
        'placed_rooms' => count($site_ids),
        'is_valid' => $validation['is_valid'],
        'counts' => $validation['counts'],
        'next_step' => $validation['is_valid']
          ? 'Every room in the story is placed and passes publication checks. Review the layout, then publish.'
          : 'Every room in the story is placed. Address the validation findings before publishing.',
      ] + $this->openingResultField($opening_result);
    }

    $entrance_room = isset($site_briefs[$entrance]) ? $entrance : (string) reset($missing_ids);
    $author_direction = trim((string) ($arguments['prompt'] ?? ''));
    $requested_room_count = array_key_exists('room_count', $arguments)
      ? (int) $arguments['room_count']
      : count($missing_ids);
    if ($requested_room_count < count($missing_ids)) {
      throw new \InvalidArgumentException('storyline_room_count_below_requirements');
    }
    $layout_arguments = [
      'prompt' => mb_substr(sprintf(
        '%s Connect every room so each can be reached from the entrance. The level entrance is the room %s.%s',
        $story['purpose'],
        $entrance_room,
        $author_direction !== '' ? ' Author direction: ' . $author_direction : '',
      ), 0, 2000),
      'room_count' => $requested_room_count,
      'required_room_ids' => $missing_ids,
      'publication_ready' => TRUE,
    ];
    foreach (['seed', 'link_kind', 'link_direction', 'default_state'] as $field) {
      if (array_key_exists($field, $arguments)) {
        $layout_arguments[$field] = $arguments[$field];
      }
    }
    $theme = trim((string) ($arguments['theme'] ?? ''));
    if ($theme !== '') {
      $layout_arguments['theme'] = $theme;
    }
    $plan = $this->generation->generateDungeonLayout($layout_arguments, $context);
    $revision = (int) $draft['revision'];
    foreach ($plan['command_plan']['steps'] as $step) {
      $result = $context->dungeonEditor->applyCommand($context->draftId, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $revision,
        'type' => (string) $step['command_type'],
        'payload' => (array) $step['payload'],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) $result['draft']['revision'];
    }
    $opening_result = $this->ensureLevelOpenings($context, $story, $openings, $revision);
    $revision = $opening_result['final_revision'];
    $validation = $context->dungeonEditor->validateDraft($context->draftId, 'publication');
    return $progress + [
      'state' => 'laid_out',
      'revision' => $revision,
      'final_revision' => $revision,
      'selected_rooms' => $plan['selected_rooms'] ?? [],
      'placed_rooms' => count($site_ids),
      'is_valid' => $validation['is_valid'],
      'counts' => $validation['counts'],
      'next_step' => $validation['is_valid']
        ? 'The site is laid out and passes publication checks. Review it, then publish.'
        : 'The site is laid out. Address the validation findings before publishing.',
    ] + $this->openingResultField($opening_result);
  }

  /**
   * Normalizes requested adjacent level openings into signed level deltas.
   *
   * @return array<string, int>
   *   Keys are above/below, values are the signed level delta.
   */
  private function requestedLevelOpenings(array $arguments): array {
    $raw = $arguments['level_openings'] ?? [];
    if ($raw === NULL || $raw === '' || $raw === []) {
      return [];
    }
    if (is_string($raw)) {
      $raw = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
    }
    if (!is_array($raw)) {
      throw new \InvalidArgumentException('level_openings_must_be_an_array');
    }
    $aliases = ['above' => 'above', 'up' => 'above', 'below' => 'below', 'down' => 'below'];
    $deltas = ['above' => 1, 'below' => -1];
    $openings = [];
    foreach ($raw as $value) {
      if (!is_string($value)) {
        throw new \InvalidArgumentException('level_openings_must_be_strings');
      }
      $key = strtolower(trim($value));
      if (!isset($aliases[$key])) {
        throw new \DomainException('level_opening_invalid:' . $key);
      }
      $direction = $aliases[$key];
      $openings[$direction] = $deltas[$direction];
    }
    return $openings;
  }

  /**
   * Resolves or creates adjacent districts and materializes paired stairs.
   */
  private function ensureLevelOpenings(
    DungeonEditorGmToolContext $context,
    array $story,
    array $openings,
    int $revision,
  ): array {
    if ($openings === []) {
      return ['requested' => [], 'transitions' => [], 'final_revision' => $revision];
    }
    $current_level = (int) $context->dungeon()['metadata']['level_id'];
    $transitions = [];
    foreach ($openings as $direction => $delta) {
      $target_level = $current_level + $delta;
      $context->invalidate();
      $result = $this->vertical->execute([
        'target_level_id' => $target_level,
        'name' => sprintf('%s — %s level', $story['title'], ucfirst($direction)),
        'purpose' => sprintf('%s Adjacent level opening (%s) for %s.', $story['purpose'], $direction, $story['title']),
      ], $context);
      $paired = is_array($result['paired_transition'] ?? NULL) ? $result['paired_transition'] : [];
      $transitions[] = [
        'direction' => $direction,
        'target_level_id' => $target_level,
        'state' => (string) ($result['state'] ?? ''),
        'created' => (bool) ($result['created'] ?? FALSE),
        'other_district_draft_id' => (string) ($result['other_district_draft_id'] ?? ''),
        'connector_ids' => is_array($paired['connector_ids'] ?? NULL) ? $paired['connector_ids'] : [],
        'upper_final_revision' => $paired['upper']['applied_command_plan']['final_revision'] ?? NULL,
        'lower_final_revision' => $paired['lower']['applied_command_plan']['final_revision'] ?? NULL,
      ];
    }
    $context->invalidate();
    $fresh = $context->draft();
    return [
      'requested' => array_keys($openings),
      'transitions' => $transitions,
      'final_revision' => (int) ($fresh['revision'] ?? $revision),
    ];
  }

  /**
   * Adds the level_openings result only when openings were requested.
   */
  private function openingResultField(array $opening_result): array {
    if (($opening_result['requested'] ?? []) === []) {
      return [];
    }
    return ['level_openings' => [
      'requested' => $opening_result['requested'],
      'transitions' => $opening_result['transitions'],
    ]];
  }

  /**
   * District ground or a road connector is the site's base surface, not a room.
   */
  private function isDistrictGroundBrief(array $room, array $library_by_id): bool {
    $narrative = strtolower(trim((string) ($room['narrative'] ?? '')));
    if (in_array($narrative, ['road-connector', 'district-ground', 'district-ground-room'], TRUE)) {
      return TRUE;
    }
    $row = $library_by_id[$room['room_id'] ?? ''] ?? NULL;
    if (!is_array($row)) {
      return FALSE;
    }
    return ($row['size_category'] ?? NULL) === 'district'
      || ($row['room_type'] ?? NULL) === 'street'
      || is_string($row['metadata']['district_footprint_anchor'] ?? NULL);
  }

  /**
   * The room at the end of the path, when the library already knows it.
   */
  private function terminalRoomId(array $site_ids, array $library_by_id): ?string {
    foreach (array_reverse($site_ids) as $room_id) {
      $row = $library_by_id[$room_id] ?? NULL;
      if (is_array($row) && array_key_exists('exit_port_count', $row) && (int) $row['exit_port_count'] === 0) {
        return $room_id;
      }
    }
    return $site_ids === [] ? NULL : (string) end($site_ids);
  }

  /**
   * A site is laid out as one path: one end room, every other room passing on.
   *
   * @throws \DomainException
   *   `story_site_not_a_path`, naming each room that does not fit.
   */
  private function assertRoomsFormOnePath(array $room_ids, array $library, string $storyline): void {
    $exits = array_column($library, 'exit_port_count', 'room_id');
    $ends = [];
    $branching = [];
    foreach ($room_ids as $room_id) {
      $count = isset($exits[$room_id])
        ? (int) $exits[$room_id]
        : throw new \LogicException('story_site_room_not_in_library:' . $room_id);
      if ($count === 0) {
        $ends[] = $room_id;
      }
      elseif ($count > 1) {
        $branching[] = sprintf('%s (%d exits)', $room_id, $count);
      }
    }
    if (count($ends) === 1 && $branching === []) {
      return;
    }
    throw new \DomainException(sprintf(
      "story_site_not_a_path: the rooms of '%s' cannot be laid out as one path. A site needs exactly one room without an exit, the end, and every other room with exactly one exit. Rooms without an exit: %s. Rooms with more than one exit: %s. Publish a version of the room that fits in the Room Editor; rooms are shared, so check the other dungeons that place it first.",
      $storyline,
      $ends === [] ? 'none' : implode(', ', $ends),
      $branching === [] ? 'none' : implode(', ', $branching),
    ));
  }

  /**
   * The one storyline this build serves.
   */
  private function story(string $dungeon_id, mixed $storyline_draft_id): array {
    if ($dungeon_id === '') {
      throw new \DomainException('story_brief_requires_a_saved_dungeon');
    }
    $stories = $this->storylines->storyBriefs('dungeon', $dungeon_id)['storylines'];
    if ($storyline_draft_id !== NULL) {
      $stories = array_values(array_filter($stories, static fn(array $story): bool => $story['draft_id'] === $storyline_draft_id));
    }
    if (count($stories) !== 1) {
      throw new \DomainException(sprintf(
        "story_site_storyline_%s: '%s' is named by %d storyline draft(s)%s.",
        $stories === [] ? 'missing' : 'ambiguous',
        $dungeon_id,
        count($stories),
        $stories === [] ? '' : ': ' . implode('; ', array_map(static fn(array $story): string => $story['title'] . ' (' . $story['status'] . ', ' . $story['draft_id'] . ')', $stories)) . '. Name one with storyline_draft_id',
      ));
    }
    return $stories[0];
  }

}
