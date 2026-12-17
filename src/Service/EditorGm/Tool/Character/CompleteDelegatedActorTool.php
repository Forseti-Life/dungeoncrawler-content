<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Character;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\EditorGm\CharacterCreationGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Completes an actor handed to the Character GM by another editor agent.
 */
final class CompleteDelegatedActorTool implements EditorGmToolInterface {

  public function __construct(
    private readonly CharacterPortraitGenerationService $portraitGeneration,
    private readonly ActorDefinitionMirror $actorDefinitions,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'complete_delegated_actor',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Complete one actor requested by another editor agent: save its authoritative character narrative, generate a canonical portrait, promote it to a canonical actor definition, and return the exact definition/version plus placement target.',
      TRUE,
      'CharacterCreationGmService + CharacterPortraitGenerationService + ActorDefinitionMirror',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current character draft revision.'),
        EditorGmToolDefinition::argument('actor_id', 'string', TRUE, 'Canonical actor definition ID reserved by the delegating agent.'),
        EditorGmToolDefinition::argument('updates', 'object', TRUE, 'Validated narrative character fields derived from the complete delegated context.'),
        EditorGmToolDefinition::argument('task', 'string', TRUE, 'Original actor and placement request.'),
        EditorGmToolDefinition::argument('placement_target', 'object', FALSE, 'Exact district room/hex target to return with the completed actor.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = CharacterCreationGmToolContext::of($context);
    $draft = $context->draft();
    $expected_revision = EditorGmToolContext::requireInt($arguments, 'expected_revision');
    $actor_id = EditorGmToolContext::requireString($arguments, 'actor_id');
    $task = EditorGmToolContext::requireString($arguments, 'task');
    $updates = EditorGmToolContext::requireArray($arguments, 'updates');
    $existing = $this->actorDefinitions->libraryRow($actor_id);
    $existing_portrait = trim((string) ($existing['portrait'] ?? ''));
    $existing_state = is_array($existing)
      ? json_decode((string) ($existing['character_data'] ?? ''), TRUE)
      : NULL;
    if (is_array($existing_state) && $existing_portrait !== ''
      && trim((string) ($existing_state['portrait'] ?? '')) !== '') {
      return [
        'actor_definition_id' => $actor_id,
        'actor_definition_version' => (string) ($existing_state['canonical_actor_version'] ?? '1.0.0'),
        'character_id' => (int) $draft['character_id'],
        'attachment' => ['status' => 'unchanged'],
        'portrait' => ['attempted' => FALSE, 'reason' => 'already_exists'],
        'placement_target' => is_array($arguments['placement_target'] ?? NULL)
          ? $arguments['placement_target']
          : NULL,
        'assistant_response' => 'The delegated canonical actor is already complete with a portrait.',
        'next_steps' => ['Place the canonical actor at the delegated room-local target.'],
        'tool' => 'complete_delegated_actor',
      ];
    }
    $payload = (array) ($draft['payload'] ?? []);
    $portrait_data = array_replace($payload, $updates);
    $portrait_data['portrait_generate'] = TRUE;
    $portrait_data['portrait_prompt'] = trim((string) ($updates['appearance'] ?? $task));
    $portrait = $this->portraitGeneration->generatePortrait(
      $portrait_data,
      (int) $draft['character_id'],
      (int) $this->currentUser->id(),
      NULL,
      [
        'generate' => TRUE,
        'campaign_context' => 'canonical_actor_generation',
        'user_prompt' => $portrait_data['portrait_prompt'],
      ],
    );
    $portrait_url = trim((string) ($portrait['storage']['url'] ?? ''));
    if ($portrait_url === '') {
      $portrait_url = $existing_portrait;
    }
    if ($portrait_url === '') {
      throw new \DomainException(
        'delegated_actor_portrait_required:' . (string) ($portrait['reason'] ?? 'unavailable'),
      );
    }
    $saved = $context->drafts->applyDraftUpdates(
      (int) $draft['character_id'],
      $expected_revision,
      $updates,
    );
    $context->invalidate();
    $attachment = $this->actorDefinitions->attachCharacterSheet(
      $actor_id,
      (int) $draft['character_id'],
      'encounter',
      [
        'tool' => 'complete_delegated_actor',
        'model' => 'character_gm',
        'provider' => (string) ($portrait['provider'] ?? 'dungeoncrawler'),
        'prompt_hash' => 'sha256:' . hash('sha256', $task),
        'seed' => (int) $draft['character_id'],
        'generated_at' => gmdate(DATE_RFC3339),
      ],
      $this->currentUser,
    );
    $actor = $this->actorDefinitions->libraryRow($actor_id);
    $state = is_array($actor)
      ? json_decode((string) ($actor['character_data'] ?? ''), TRUE)
      : NULL;
    $version = is_array($state) ? (string) ($state['canonical_actor_version'] ?? '1.0.0') : '1.0.0';
    return [
      'actor_definition_id' => $actor_id,
      'actor_definition_version' => $version,
      'character_id' => (int) $draft['character_id'],
      'character_result' => $saved,
      'portrait' => $portrait,
      'attachment' => $attachment,
      'placement_target' => is_array($arguments['placement_target'] ?? NULL)
        ? $arguments['placement_target']
        : NULL,
      'assistant_response' => sprintf(
        'Created and promoted %s as canonical actor %s version %s. The requested placement is ready for the Room Agent.',
        (string) ($updates['name'] ?? $draft['payload']['name'] ?? 'the actor'),
        $actor_id,
        $version,
      ),
      'next_steps' => ['Place the canonical actor at the delegated room-local target.'],
      'tool' => 'complete_delegated_actor',
    ];
  }

}
