<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;

/**
 * Grounded context for the dedicated Item Editor GM surface.
 */
final class ItemEditorGmToolContext extends DefinitionEditorGmToolContext {

  public function __construct(
    string $validationProfile,
    CanonicalDefinitionService $definitions,
    ?string $definitionId = NULL,
  ) {
    parent::__construct($validationProfile, $definitions, 'item', $definitionId);
  }

  public function surfaceId(): string {
    return ItemEditorGmSurface::ID;
  }

  public function scopedFamily(array $arguments = []): string {
    if (isset($arguments['family'])) {
      $family = self::requireString($arguments, 'family');
      if ($family !== 'item') {
        throw new \InvalidArgumentException('editor_gm_definition_scope_invalid:family');
      }
    }
    return 'item';
  }

}
