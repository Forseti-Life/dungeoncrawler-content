<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Support;

use Drupal\dungeoncrawler_content\Service\CanonicalCatalogService;

/**
 * Multi-set in-memory catalog implementing the CanonicalCatalogService reader contract.
 *
 * Each set is keyed by its set_key and may provide entries, set_version,
 * schema_version, label, description, source_hash, and published_at.
 */
final class MultiSetCanonicalCatalog extends CanonicalCatalogService {

  /**
   * Normalized sets keyed by set_key.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $sets = [];

  /**
   * Constructs the catalog from set-keyed definitions.
   *
   * @param array<string, array<string, mixed>> $sets
   *   Set definitions keyed by set_key.
   */
  public function __construct(array $sets) {
    foreach ($sets as $set_key => $config) {
      if (!is_string($set_key) || $set_key === '') {
        throw new \InvalidArgumentException('canonical_catalog_set_key_invalid:' . (string) $set_key);
      }
      if (!is_array($config)) {
        throw new \InvalidArgumentException('canonical_catalog_set_invalid:' . $set_key);
      }
      $published_at = (int) ($config['published_at'] ?? 1);
      $entries = [];
      foreach ((array) ($config['entries'] ?? []) as $entry) {
        if (!is_array($entry)) {
          continue;
        }
        $entries[] = [
          'entry_key' => (string) ($entry['entry_key'] ?? ''),
          'label' => (string) ($entry['label'] ?? ''),
          'description' => $entry['description'] ?? NULL,
          'sort_order' => (int) ($entry['sort_order'] ?? 0),
          'status' => (string) ($entry['status'] ?? 'active'),
          'payload' => $entry['payload'] ?? [],
          'published_at' => (int) ($entry['published_at'] ?? $published_at),
        ];
      }
      usort($entries, static fn(array $a, array $b): int => [$a['sort_order'], $a['entry_key']] <=> [$b['sort_order'], $b['entry_key']]);
      $this->sets[$set_key] = [
        'set' => [
          'set_key' => $set_key,
          'set_version' => (string) ($config['set_version'] ?? '1.0.0'),
          'schema_version' => (string) ($config['schema_version'] ?? '1.0.0'),
          'label' => (string) ($config['label'] ?? $set_key),
          'description' => $config['description'] ?? NULL,
          'source_hash' => (string) ($config['source_hash'] ?? str_repeat('0', 64)),
          'published_at' => $published_at,
        ],
        'entries' => $entries,
      ];
    }
  }

  /**
   * Mutates set metadata in place to model catalog republication in tests.
   *
   * @param array<string, mixed> $changes
   *   Metadata keys such as set_version or source_hash to replace.
   */
  public function mutateSet(string $set_key, array $changes): void {
    $current = $this->requireSet($set_key);
    foreach ($changes as $key => $value) {
      if ($key === 'entries') {
        continue;
      }
      $current['set'][$key] = $value;
    }
    $this->sets[$set_key] = $current;
  }

  public function set(string $set_key): array {
    return $this->requireSet($set_key)['set'];
  }

  public function entries(string $set_key, bool $include_deprecated = FALSE): array {
    $statuses = $include_deprecated ? ['active', 'deprecated'] : ['active'];
    return array_values(array_filter(
      $this->requireSet($set_key)['entries'],
      static fn(array $entry): bool => in_array($entry['status'], $statuses, TRUE),
    ));
  }

  public function entry(string $set_key, string $entry_key, bool $include_deprecated = FALSE): ?array {
    foreach ($this->entries($set_key, $include_deprecated) as $entry) {
      if ($entry['entry_key'] === $entry_key) {
        return $entry;
      }
    }
    return NULL;
  }

  public function hasEntry(string $set_key, string $entry_key, bool $include_deprecated = FALSE): bool {
    return $this->entry($set_key, $entry_key, $include_deprecated) !== NULL;
  }

  public function assertEntry(string $set_key, string $entry_key, bool $include_deprecated = FALSE): array {
    $entry = $this->entry($set_key, $entry_key, $include_deprecated);
    if ($entry === NULL) {
      throw new \LogicException('canonical_catalog_entry_missing:' . $set_key . ':' . $entry_key);
    }
    return $entry;
  }

  public function all(): array {
    $set_keys = array_keys($this->sets);
    sort($set_keys, SORT_STRING);
    $result = [];
    foreach ($set_keys as $set_key) {
      $result[$set_key] = [
        'set' => $this->set($set_key),
        'entries' => $this->entries($set_key, TRUE),
      ];
    }
    return $result;
  }

  /**
   * Returns a normalized set definition or fails like the runtime service.
   *
   * @return array<string, mixed>
   */
  private function requireSet(string $set_key): array {
    if (!isset($this->sets[$set_key])) {
      throw new \RuntimeException('canonical_catalog_set_missing:' . $set_key);
    }
    return $this->sets[$set_key];
  }

}
