<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Resolves the immutable primary portrait for one canonical actor definition.
 */
final class CanonicalActorPortraitService {

  public function __construct(
    private readonly Connection $database,
    private readonly GeneratedImageRepository $images,
  ) {}

  public function resolve(string $actor_id): ?string {
    if (trim($actor_id) === '') {
      return NULL;
    }
    try {
      [$table, $object_id, $slot, $variant] = ObjectImageTargetResolver::actorPortraitTarget(
        $this->database,
        $actor_id,
      );
    }
    catch (\OutOfBoundsException) {
      return NULL;
    }
    $rows = $this->images->loadImagesForObject(
      $table,
      $object_id,
      NULL,
      $slot,
      $variant,
    );
    if ($rows === []) {
      return NULL;
    }
    $url = $this->images->resolveClientUrl($rows[0]);
    return is_string($url) && trim($url) !== '' ? trim($url) : NULL;
  }

}
