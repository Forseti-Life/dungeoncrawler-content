<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;

/** Generates an explicitly requested image for a room in the current story. */
final class GenerateStorylineRoomImageTool implements EditorGmToolInterface {

  public function __construct(
    private readonly ObjectImageService $images,
    private readonly AccountProxyInterface $account,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'generate_storyline_room_image',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Generate and attach one original room image only when the author explicitly requests image generation. Never generate images merely to clear warnings; do not overwrite an existing image.',
      TRUE,
      'ObjectImageService::generate()',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current storyline revision.'),
        EditorGmToolDefinition::argument('room_id', 'string', TRUE, 'Room ID linked to this storyline.'),
        EditorGmToolDefinition::argument('prompt', 'string', TRUE, 'Original, non-infringing visual description for the requested image.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    if (!$this->account->hasPermission('edit canonical dungeoncrawler rooms')) {
      throw new \DomainException('room_image_access_denied');
    }
    $draft = $context->draft();
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    if ((int) $draft['revision'] !== EditorGmToolContext::requireInt($arguments, 'expected_revision')) {
      throw new \DomainException('storyline_draft_revision_conflict');
    }
    $room_id = EditorGmToolContext::requireString($arguments, 'room_id');
    $prompt = EditorGmToolContext::requireString($arguments, 'prompt');
    $rooms = (array) ($draft['payload']['objects']['rooms']['generation_specs'] ?? []);
    if (!in_array($room_id, array_column(array_filter($rooms, 'is_array'), 'room_id'), TRUE)) {
      throw new \InvalidArgumentException('room_not_in_storyline');
    }
    if ($this->images->versions('room', $room_id) !== []) {
      throw new \DomainException('room_image_already_exists');
    }
    $stored = $this->images->generate('room', $room_id, $prompt, (int) $this->account->id());
    if (empty($stored['stored'])) {
      throw new \RuntimeException('room_image_generation_failed:' . ($stored['reason'] ?? 'unknown') . ':' . ($stored['message'] ?? ''));
    }
    $context->invalidate();
    $status = $context->drafts->persistedDraftStatus($context->draftId);
    $context->invalidate();
    return [
      'room_id' => $room_id,
      'versions' => $stored['versions'],
      'current_state' => $status,
      'assistant_response' => 'The room image was generated and attached. Storyline status was refreshed.',
    ];
  }

}
