<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Reports missing generated assets without blocking validation.
 */
final class ObjectImageValidationService {

  public function __construct(
    private readonly GeneratedImageRepository $repository,
    private readonly ?Connection $database = NULL,
  ) {}

  /**
   * @return array<int, array<string, mixed>>
   */
  public function warnings(string $type, string $object_id, array $payload = []): array {
    $object_id = trim($object_id);
    if ($object_id === '') {
      return [];
    }
    [$table_name, $linked_object_id, $slot, $variant] = ObjectImageService::deterministicTarget(
      $type,
      $object_id,
      $payload,
    );
    $object_ids = $type === 'storyline' && $this->database !== NULL
      ? ObjectImageService::storylineLineageDraftIds($this->database, $linked_object_id)
      : [$linked_object_id];
    foreach ($object_ids as $candidate_id) {
      foreach ($this->repository->loadImagesForObject($table_name, $candidate_id, NULL, $slot, $variant) as $row) {
        if (trim((string) ($this->repository->resolveClientUrl($row) ?? '')) !== '') {
          return [];
        }
      }
    }
    return [[
      'severity' => 'warning',
      'code' => 'generated_image_missing',
      'message' => sprintf(
        'No generated image is linked to this %s. Publishing is allowed, but visual coverage is incomplete.',
        $type,
      ),
      'route' => 'image_editor',
      'path' => '/image',
      'context' => [
        'object_type' => $type,
        'object_id' => $object_id,
      ],
    ]];
  }

}
