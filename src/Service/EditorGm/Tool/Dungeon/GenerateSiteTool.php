<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalDungeonLayoutPlanService;
use Drupal\dungeoncrawler_content\Service\Generation\GenerationVocabulary;

/**
 * Canonical site-generation entry point.
 *
 * Add new site behavior here or in its profile/content services. The legacy
 * GenerateDungeonLayoutTool and BuildSiteFromStoryBriefTool names are
 * compatibility adapters only.
 */
final class GenerateSiteTool implements EditorGmToolInterface {

  public function __construct(
    private readonly EditorCanonicalGenerationPlanService $generation,
    private readonly UuidInterface $uuid,
    private readonly ?BuildSiteFromStoryBriefTool $storyline = NULL,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'generate_site',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Generate and apply one site directly to the current district. Optional context adds required rooms, items and actor constraints; generation itself remains one flow.',
      TRUE,
      'GenerateSiteTool::execute',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current district draft revision.'),
        EditorGmToolDefinition::argument('profile_id', 'string', TRUE, 'Site generation profile.'),
        EditorGmToolDefinition::argument('prompt', 'string', FALSE, 'Optional site direction; required when no context supplies requirements.'),
        EditorGmToolDefinition::argument('room_count', 'integer', FALSE, 'Requested room count.'),
        EditorGmToolDefinition::argument('seed', 'integer', FALSE, 'Optional deterministic site seed.'),
        EditorGmToolDefinition::argument('context_source', 'string', FALSE, 'Optional context source, currently storyline.'),
        EditorGmToolDefinition::argument('context_id', 'string', FALSE, 'Optional context draft ID.'),
        EditorGmToolDefinition::argument('storyline_draft_id', 'string', FALSE, 'Compatibility alias for context_id.'),
        EditorGmToolDefinition::argument('level_openings', 'array', FALSE, 'Optional adjacent level openings.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $draft = $context->draft();
    $expected_revision = EditorGmToolContext::requireInt($arguments, 'expected_revision');
    if ($expected_revision !== (int) ($draft['revision'] ?? -1)) {
      throw new \DomainException('dungeon_draft_revision_conflict');
    }
    $profile_id = trim((string) ($arguments['profile_id'] ?? ''));
    if (!in_array($profile_id, GenerationVocabulary::GENERATION_THEMES, TRUE)) {
      throw new \InvalidArgumentException('site_generation_profile_invalid');
    }
    $context_id = trim((string) ($arguments['context_id'] ?? $arguments['storyline_draft_id'] ?? ''));
    $context_source = trim((string) ($arguments['context_source'] ?? ''));
    if ($context_id !== '' && ($context_source === '' || $context_source === 'storyline')) {
      if ($this->storyline === NULL) {
        throw new \LogicException('site_generation_context_unavailable:storyline');
      }
      $story_args = $arguments;
      unset($story_args['profile_id'], $story_args['context_source'], $story_args['context_id']);
      $story_args['theme'] = $profile_id;
      $story_args['storyline_draft_id'] = $context_id;
      $result = $this->storyline->execute($story_args, $context);
      $result['generator'] = 'generate_site';
      $result['profile_id'] = $profile_id;
      return $result;
    }
    if ($context_source !== '') {
      throw new \InvalidArgumentException('site_generation_context_source_unsupported:' . $context_source);
    }
    $prompt = trim((string) ($arguments['prompt'] ?? ''));
    if ($prompt === '') {
      throw new \InvalidArgumentException('site_generation_prompt_required_without_context');
    }
    $room_count = array_key_exists('room_count', $arguments)
      ? (int) $arguments['room_count']
      : 3;
    if ($room_count < 3 || $room_count > CanonicalDungeonLayoutPlanService::DUNGEON_MAX_PLACEMENTS) {
      throw new \InvalidArgumentException('site_generation_room_count_invalid');
    }
    $plan_args = [
      'prompt' => $prompt,
      'theme' => $profile_id,
      'room_count' => $room_count,
      'publication_ready' => TRUE,
    ];
    foreach (['seed'] as $field) {
      if (array_key_exists($field, $arguments)) {
        $plan_args[$field] = $arguments[$field];
      }
    }
    $plan = $this->generation->generateDungeonLayout($plan_args, $context);
    $revision = $expected_revision;
    $applied = [];
    foreach ((array) (($plan['command_plan']['steps'] ?? [])) as $step) {
      if (!is_array($step)) {
        throw new \RuntimeException('site_generation_command_invalid');
      }
      $result = $context->dungeonEditor->applyCommand($context->draftId, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $revision,
        'type' => (string) ($step['command_type'] ?? ''),
        'payload' => (array) ($step['payload'] ?? []),
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) ($result['draft']['revision'] ?? ($revision + 1));
      $applied[] = (string) ($step['command_type'] ?? '');
    }
    $validation = $context->dungeonEditor->validateDraft($context->draftId, 'publication');
    return [
      'generator' => 'generate_site',
      'state' => 'laid_out',
      'profile_id' => $profile_id,
      'revision' => $revision,
      'final_revision' => $revision,
      'placed_rooms' => $room_count,
      'applied_commands' => $applied,
      'selected_rooms' => $plan['selected_rooms'] ?? [],
      'is_valid' => (bool) ($validation['is_valid'] ?? FALSE),
      'counts' => $validation['counts'] ?? [],
      'next_step' => ($validation['is_valid'] ?? FALSE)
        ? 'The site is applied to the district draft. Review the map, then publish.'
        : 'The site is applied. Resolve the remaining validation findings before publishing.',
    ];
  }

}
