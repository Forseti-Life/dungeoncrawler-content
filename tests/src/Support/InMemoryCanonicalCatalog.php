<?php

namespace Drupal\Tests\dungeoncrawler_content\Support;

use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;

/**
 * Read-only catalog stub for isolated objective service tests.
 */
final class InMemoryCanonicalCatalog extends CanonicalCatalogService {

  public function __construct(
    private array $stubEntries,
    private array $stubSet,
  ) {}

  public function set(string $set_key): array {
    return $this->stubSet;
  }

  public function entries(string $set_key, bool $include_deprecated = FALSE): array {
    $statuses = $include_deprecated ? ['active', 'deprecated'] : ['active'];
    return array_values(array_filter(
      $this->stubEntries,
      static fn(array $entry): bool => in_array($entry['status'], $statuses, TRUE),
    ));
  }

  public function all(): array {
    return [
      $this->stubSet['set_key'] => [
        'set' => $this->stubSet,
        'entries' => $this->entries($this->stubSet['set_key'], TRUE),
      ],
    ];
  }

  public function diff(string $set_key, array $entries): array {
    return ['added' => [], 'changed' => [], 'removed' => [], 'changed_any' => FALSE];
  }

}
