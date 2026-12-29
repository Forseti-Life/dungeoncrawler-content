<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;

/**
 * Fills canonical actor and portrait coverage outside district generation.
 */
final class CanonicalActorCoverageService {

  public function __construct(
    private readonly Connection $database,
    private readonly ActorCandidateResolver $candidates,
    private readonly CanonicalDefinitionGenerationService $generation,
    private readonly CharacterPortraitGenerationService $portraits,
  ) {}

  /**
   * Resolve or publish one eligible canonical actor and its portrait.
   *
   * @return array<string, mixed>
   */
  public function ensure(array $request, int $owner_uid): array {
    $receipt = $this->candidates->resolve($request);
    if (($receipt['status'] ?? NULL) === ActorCandidateResolver::STATUS_CANONICAL) {
      return [
        'status' => 'reused',
        'candidate_receipt' => $receipt,
        'model_calls' => 0,
      ];
    }
    $fallback = $receipt['fallback_generation'] ?? NULL;
    if (!is_array($fallback) || empty($fallback['required'])) {
      throw new \DomainException('canonical_actor_coverage_request_invalid');
    }
    $generated = $this->generation->generateRuntimeDefinitionAndSave(
      'actor',
      (array) ($fallback['arguments'] ?? []),
      $owner_uid,
    );
    $actor_id = (string) ($generated['definition_id'] ?? $generated['payload']['actor_id'] ?? '');
    $prompt = trim((string) ($fallback['arguments']['prompt'] ?? ''));
    if ($actor_id === '' || $prompt === '') {
      throw new \RuntimeException('canonical_actor_coverage_generated_identity_invalid');
    }
    $actor = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'state_data', 'character_data'])
      ->condition('campaign_id', 0)
      ->condition('instance_id', $actor_id)
      ->condition('lifecycle_state', 'canonical_template')
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($actor) !== 1) {
      throw new \RuntimeException('canonical_actor_coverage_template_missing:' . $actor_id);
    }
    $character = json_decode((string) ($actor[0]['character_data'] ?? '{}'), TRUE);
    $state = json_decode((string) ($actor[0]['state_data'] ?? '{}'), TRUE);
    if (!is_array($character) || !is_array($state)) {
      throw new \RuntimeException('canonical_actor_coverage_template_invalid:' . $actor_id);
    }
    $portrait_data = array_replace($state, $character);
    $portrait_data['portrait_generate'] = TRUE;
    $portrait_data['portrait_prompt'] = $prompt;
    $image = $this->portraits->generatePortrait(
      $portrait_data,
      (int) $actor[0]['id'],
      $owner_uid,
      NULL,
      [
        'generate' => TRUE,
        'campaign_context' => 'canonical_actor_coverage',
        'user_prompt' => $prompt,
        'force_regenerate' => TRUE,
      ],
    );
    if (trim((string) ($image['storage']['url'] ?? '')) === '') {
      throw new \RuntimeException('canonical_actor_portrait_required:' . $actor_id);
    }
    $resolved = $this->candidates->resolve($request);
    if (($resolved['status'] ?? NULL) !== ActorCandidateResolver::STATUS_CANONICAL) {
      throw new \RuntimeException('canonical_actor_coverage_not_selectable:' . $actor_id);
    }
    return [
      'status' => 'generated',
      'definition' => $generated,
      'portrait' => $image,
      'candidate_receipt' => $resolved,
      'model_calls' => 2,
    ];
  }

}
