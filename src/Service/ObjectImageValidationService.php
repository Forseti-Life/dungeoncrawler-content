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
    private readonly ObjectImageTargetResolver $targets,
    private readonly ?Connection $database = NULL,
  ) {}

  /**
   * Reports whether a linked image resolves for the object's canonical target.
   *
   * @return array{state: string, reason: string}
   *   state is pass, warn, or na.
   */
  public function state(string $type, string $object_id, array $payload = []): array {
    $object_id = trim($object_id);
    $type = strtolower(trim($type));
    if ($object_id === '') {
      throw new \InvalidArgumentException('object_image_target_invalid:' . $type);
    }
    try {
      $target = $this->targets->resolve($type, $object_id, $payload);
    }
    catch (\OutOfBoundsException $exception) {
      return ['state' => 'fail', 'reason' => 'canonical_target_missing'];
    }
    [$table_name, $linked_object_id, $slot, $variant] = $target;
    $object_ids = $type === 'storyline' && $this->database !== NULL
      ? ObjectImageService::storylineLineageDraftIds($this->database, $linked_object_id)
      : [$linked_object_id];
    foreach ($object_ids as $candidate_id) {
      foreach ($this->repository->loadImagesForObject($table_name, $candidate_id, NULL, $slot, $variant) as $row) {
        if (trim((string) ($this->repository->resolveClientUrl($row) ?? '')) !== '') {
          return ['state' => 'pass', 'reason' => ''];
        }
      }
    }
    return ['state' => 'warn', 'reason' => 'generated_image_missing'];
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  public function warnings(string $type, string $object_id, array $payload = []): array {
    $object_id = trim($object_id);
    if ($object_id === '') {
      return [];
    }
    $state = $this->state($type, $object_id, $payload);
    if ($state['state'] !== 'warn') {
      return [];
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
