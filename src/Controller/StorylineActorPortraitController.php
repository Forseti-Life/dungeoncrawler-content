<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Generates a storyline actor portrait through the character image authority.
 */
final class StorylineActorPortraitController extends ControllerBase {

  public function __construct(
    private readonly StorylineAuthoringDraftService $drafts,
    private readonly CharacterRepository $characters,
    private readonly CharacterPortraitGenerationService $portraits,
    private readonly AccountProxyInterface $account,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('dungeoncrawler_content.storyline_authoring_drafts'),
      $container->get('dungeoncrawler_content.character_repository'),
      $container->get('dungeoncrawler_content.character_portrait_generator'),
      $container->get('current_user'),
    );
  }

  public function generate(string $draft_id, string $actor_id): JsonResponse {
    $draft = $this->drafts->getDraftForViewing($draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      return new JsonResponse([
        'error' => [
          'code' => 'storyline_draft_not_editable',
          'message' => 'Open the current editable storyline draft before generating an actor portrait.',
        ],
      ], 409);
    }
    $actor = NULL;
    foreach ((array) ($draft['payload']['objects']['actors']['generation_specs'] ?? []) as $candidate) {
      if (is_array($candidate) && (string) ($candidate['actor_id'] ?? '') === $actor_id) {
        $actor = $candidate;
        break;
      }
    }
    if ($actor === NULL || (int) ($actor['character_id'] ?? 0) <= 0) {
      throw new NotFoundHttpException('storyline_actor_sheet_not_found');
    }

    $character_id = (int) $actor['character_id'];
    $record = $this->characters->loadCharacter($character_id);
    if (!$record) {
      throw new NotFoundHttpException('character_not_found');
    }
    if (!$this->characters->isOwner($record)
      && !$this->account->hasPermission('administer site configuration')) {
      throw new AccessDeniedHttpException('character_portrait_access_denied');
    }

    $character_data = $this->characters->getCharacterData($record);
    $result = $this->portraits->generatePortrait(
      $character_data,
      $character_id,
      (int) $this->account->id(),
      NULL,
      [
        'generate' => TRUE,
        'force_regenerate' => TRUE,
        'replace_existing' => TRUE,
        'user_prompt' => (string) ($character_data['portrait_prompt'] ?? ''),
      ],
    );
    if (empty($result['storage']['stored'])) {
      $reason = (string) ($result['storage']['reason'] ?? $result['reason'] ?? 'portrait_generation_failed');
      $provider_message = trim((string) (
        $result['storage']['message']
        ?? $result['result']['message']
        ?? ''
      ));
      return new JsonResponse([
        'error' => [
          'code' => $reason,
          'message' => $provider_message !== ''
            ? sprintf('Portrait was not stored (%s). %s', $reason, $provider_message)
            : sprintf('Portrait was not stored (%s).', $reason),
        ],
      ], 503);
    }

    $portrait_url = trim((string) ($result['storage']['url'] ?? ''));
    if ($portrait_url === '') {
      return new JsonResponse([
        'error' => [
          'code' => 'portrait_url_missing',
          'message' => 'Portrait was stored without a usable image URL.',
        ],
      ], 503);
    }
    try {
      $saved = $this->drafts->setStorylineActorPortrait(
        $draft_id,
        (int) ($draft['revision'] ?? 0),
        $actor_id,
        $portrait_url,
      );
    }
    catch (\DomainException $exception) {
      return new JsonResponse([
        'error' => [
          'code' => $exception->getMessage() !== '' ? $exception->getMessage() : 'storyline_draft_not_editable',
          'message' => 'The storyline draft changed and is no longer editable.',
        ],
      ], 409);
    }
    return new JsonResponse([
      'data' => [
        'actor_id' => $actor_id,
        'character_id' => $character_id,
        'portrait_url' => $portrait_url,
        'draft_revision' => (int) ($saved['draft']['revision'] ?? 0),
        'draft_status' => $saved['draft']['status'] ?? NULL,
      ],
    ]);
  }

}
