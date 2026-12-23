<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;

/**
 * Grounded context for the dedicated Institution Editor GM surface.
 */
final class InstitutionEditorGmToolContext extends StorylineBuilderGmToolContext {

  public function __construct(
    string $draftId,
    string $validationProfile,
    StorylineAuthoringDraftService $drafts,
    CanonicalDefinitionService $definitions,
    public readonly string $institutionId,
  ) {
    parent::__construct($draftId, $validationProfile, $drafts, $definitions);
  }

  public function surfaceId(): string {
    return InstitutionEditorGmSurface::ID;
  }

  /**
   * Finds the scoped institution row in the current draft payload.
   */
  public function institution(): ?array {
    $draft = $this->draft();
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    foreach ((array) ($payload['objects']['institutions'] ?? []) as $candidate) {
      if (is_array($candidate) && (string) ($candidate['institution_id'] ?? '') === $this->institutionId) {
        return $candidate;
      }
    }
    return NULL;
  }

}
