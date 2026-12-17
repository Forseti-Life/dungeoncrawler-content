<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;

/**
 * Immutable, versioned catalog sets backed by the canonical database.
 */
class CanonicalCatalogService {

  public const SET_OBJECTIVE_TYPES = 'objective_types';
  public const SET_RESERVED_IDS = 'reserved_ids';

  /**
   * Executable handlers per catalog set.
   */
  private const HANDLER_MAP = [
    self::SET_OBJECTIVE_TYPES => ['count', 'flag', 'all_children'],
    self::SET_RESERVED_IDS => ['reserved_identifier'],
  ];

  private const STATUSES = ['active', 'deprecated', 'retired'];

  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected ?CacheBackendInterface $cache = NULL,
    protected ?CacheTagsInvalidatorInterface $invalidator = NULL,
  ) {}

  /**
   * Returns metadata for the current published version of one set.
   */
  public function set(string $set_key): array {
    return $this->formatSetRow($this->currentSet($set_key));
  }

  /**
   * Returns metadata for one exact published version of a set.
   */
  public function setVersion(string $set_key, string $set_version): array {
    $this->assertSupportedSet($set_key);
    $row = $this->database->select('dc_canonical_catalog_sets', 's')
      ->fields('s')
      ->condition('set_key', $set_key)
      ->condition('set_version', $set_version)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      throw new \RuntimeException('canonical_catalog_set_version_missing:' . $set_key . ':' . $set_version);
    }
    return $this->formatSetRow($row);
  }

  /**
   * Returns active catalog entries for the current published version.
   */
  public function entries(string $set_key, bool $include_deprecated = FALSE): array {
    $set = $this->currentSet($set_key);
    return $this->entriesAtVersion($set_key, (string) $set['set_version'], $include_deprecated);
  }

  /**
   * Returns active catalog entries for one exact published version.
   */
  public function entriesForVersion(string $set_key, string $set_version, bool $include_deprecated = FALSE): array {
    $set = $this->setVersion($set_key, $set_version);
    return $this->entriesAtVersion($set_key, (string) $set['set_version'], $include_deprecated);
  }

  private function formatSetRow(array $row): array {
    return [
      'set_key' => (string) $row['set_key'],
      'set_version' => (string) $row['set_version'],
      'schema_version' => (string) $row['schema_version'],
      'label' => (string) $row['label'],
      'description' => $row['description'],
      'source_hash' => (string) $row['source_hash'],
      'published_at' => (int) $row['published_at'],
    ];
  }

  private function entriesAtVersion(string $set_key, string $set_version, bool $include_deprecated): array {
    $cid = 'canonical_catalog:' . $set_key . ':' . $set_version . ($include_deprecated ? ':d' : ':a');
    if ($this->cache) {
      $cached = $this->cache->get($cid);
      if ($cached !== FALSE) {
        return $cached->data;
      }
    }
    $statuses = $include_deprecated ? ['active', 'deprecated'] : ['active'];
    $rows = $this->database->select('dc_canonical_catalog_entries', 'e')
      ->fields('e')
      ->condition('set_key', $set_key)
      ->condition('set_version', $set_version)
      ->condition('status', $statuses, 'IN')
      ->orderBy('sort_order')
      ->orderBy('entry_key')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $entries = [];
    foreach ($rows as $row) {
      $entries[] = [
        'entry_key' => (string) $row['entry_key'],
        'label' => (string) $row['label'],
        'description' => $row['description'],
        'sort_order' => (int) $row['sort_order'],
        'status' => (string) $row['status'],
        'payload' => json_decode((string) $row['payload'], TRUE, 512, JSON_THROW_ON_ERROR),
        'published_at' => (int) $row['published_at'],
      ];
    }
    $this->cache?->set($cid, $entries, Cache::PERMANENT, ['canonical_catalog']);
    return $entries;
  }

  /**
   * Returns one entry from the current published version.
   */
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

  /**
   * Returns a required catalog entry or fails loudly.
   */
  public function assertEntry(string $set_key, string $entry_key, bool $include_deprecated = FALSE): array {
    $entry = $this->entry($set_key, $entry_key, $include_deprecated);
    if ($entry === NULL) {
      throw new \LogicException('canonical_catalog_entry_missing:' . $set_key . ':' . $entry_key);
    }
    return $entry;
  }

  /**
   * Returns every published set grouped by set key.
   */
  public function all(): array {
    $set_keys = $this->database->select('dc_canonical_catalog_sets', 's')
      ->fields('s', ['set_key'])
      ->condition('is_current', 1)
      ->orderBy('set_key')
      ->execute()
      ->fetchCol();
    $result = [];
    foreach ($set_keys as $set_key) {
      $result[$set_key] = [
        'set' => $this->currentSet($set_key),
        'entries' => $this->entries($set_key, TRUE),
      ];
    }
    return $result;
  }

  /**
   * Publishes a new immutable set version when entries changed.
   */
  public function publishSet(
    string $set_key,
    array $entries,
    AccountInterface $account,
    array $meta = [],
  ): array {
    $this->assertSupportedSet($set_key);
    $normalized = $this->normalizeEntries($set_key, $entries);
    $schema_version = (string) ($meta['schema_version'] ?? '');
    if ($schema_version === '') {
      throw new \InvalidArgumentException('canonical_catalog_schema_version_required:' . $set_key);
    }
    $label = (string) ($meta['label'] ?? $set_key);
    $description = isset($meta['description']) ? (string) $meta['description'] : NULL;
    $source_hash = hash('sha256', $this->canonicalJson($normalized));
    $current = $this->database->select('dc_canonical_catalog_sets', 's')
      ->fields('s')
      ->condition('set_key', $set_key)
      ->condition('is_current', 1)
      ->execute()
      ->fetchAssoc();
    if ($current && $current['source_hash'] === $source_hash
      && $current['schema_version'] === $schema_version
      && $current['label'] === $label) {
      return [
        'changed' => FALSE,
        'set_key' => $set_key,
        'set_version' => (string) $current['set_version'],
        'source_hash' => $source_hash,
      ];
    }
    $version = $current ? $this->nextVersion((string) $current['set_version']) : '1.0.0';
    $now = $this->time->getCurrentTime();
    $published_by = (string) $account->getAccountName();
    $transaction = $this->database->startTransaction();
    try {
      $this->database->update('dc_canonical_catalog_sets')
        ->fields(['is_current' => 0])
        ->condition('set_key', $set_key)
        ->condition('is_current', 1)
        ->execute();
      $this->database->insert('dc_canonical_catalog_sets')
        ->fields([
          'set_key' => $set_key,
          'set_version' => $version,
          'schema_version' => $schema_version,
          'label' => $label,
          'description' => $description,
          'source_hash' => $source_hash,
          'is_current' => 1,
          'published_at' => $now,
          'published_by' => $published_by,
        ])
        ->execute();
      foreach ($normalized as $entry) {
        $this->database->insert('dc_canonical_catalog_entries')
          ->fields([
            'set_key' => $set_key,
            'set_version' => $version,
            'entry_key' => $entry['entry_key'],
            'label' => $entry['label'],
            'description' => $entry['description'],
            'sort_order' => $entry['sort_order'],
            'status' => $entry['status'],
            'payload' => json_encode($entry['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            'published_at' => $now,
          ])
          ->execute();
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    $this->invalidator?->invalidateTags(['canonical_catalog']);
    return [
      'changed' => TRUE,
      'set_key' => $set_key,
      'set_version' => $version,
      'source_hash' => $source_hash,
    ];
  }

  /**
   * Reports added, changed, and removed entries against the current version.
   */
  public function diff(string $set_key, array $entries): array {
    $incoming = [];
    foreach ($this->normalizeEntries($set_key, $entries) as $entry) {
      $incoming[$entry['entry_key']] = $this->comparableEntry($entry);
    }
    $current = [];
    foreach ($this->entries($set_key, TRUE) as $entry) {
      $current[$entry['entry_key']] = $this->comparableEntry($entry);
    }
    $added = [];
    $changed = [];
    $removed = [];
    foreach ($incoming as $key => $entry) {
      if (!isset($current[$key])) {
        $added[] = $key;
      }
      elseif ($current[$key] !== $entry) {
        $changed[] = $key;
      }
    }
    foreach (array_keys($current) as $key) {
      if (!isset($incoming[$key])) {
        $removed[] = $key;
      }
    }
    return [
      'added' => array_values($added),
      'changed' => array_values($changed),
      'removed' => array_values($removed),
      'changed_any' => $added !== [] || $changed !== [] || $removed !== [],
    ];
  }

  /**
   * Imports a seed file from config/catalog into the current catalog.
   */
  public function importSeed(string $set_key, AccountInterface $account): array {
    $this->assertSupportedSet($set_key);
    if (!preg_match('/^[a-z0-9_]+$/', $set_key)) {
      throw new \InvalidArgumentException('canonical_catalog_set_key_invalid:' . $set_key);
    }
    $path = dirname(__DIR__, 2) . '/config/catalog/' . $set_key . '.json';
    if (!is_file($path)) {
      throw new \RuntimeException('canonical_catalog_seed_missing:' . $set_key);
    }
    $seed = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    if (($seed['set_key'] ?? NULL) !== $set_key || !is_array($seed['entries'] ?? NULL)) {
      throw new \InvalidArgumentException('canonical_catalog_seed_invalid:' . $set_key);
    }
    return $this->publishSet($set_key, $seed['entries'], $account, [
      'schema_version' => $seed['schema_version'] ?? '',
      'label' => $seed['label'] ?? $set_key,
      'description' => $seed['description'] ?? NULL,
    ]);
  }

  private function assertSupportedSet(string $set_key): void {
    if (!isset(self::HANDLER_MAP[$set_key])) {
      throw new \InvalidArgumentException('canonical_catalog_set_unknown:' . $set_key);
    }
  }

  private function currentSet(string $set_key): array {
    $this->assertSupportedSet($set_key);
    $row = $this->database->select('dc_canonical_catalog_sets', 's')
      ->fields('s')
      ->condition('set_key', $set_key)
      ->condition('is_current', 1)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      throw new \RuntimeException('canonical_catalog_set_missing:' . $set_key);
    }
    return $row;
  }

  private function normalizeEntries(string $set_key, array $entries): array {
    $this->assertSupportedSet($set_key);
    if ($entries === []) {
      throw new \InvalidArgumentException('canonical_catalog_entries_empty:' . $set_key);
    }
    $seen = [];
    $normalized = [];
    foreach ($entries as $index => $entry) {
      if (!is_array($entry)) {
        throw new \InvalidArgumentException('canonical_catalog_entry_invalid:' . $set_key . ':' . $index);
      }
      $entry_key = (string) ($entry['entry_key'] ?? '');
      if ($entry_key === '' || !preg_match('/^[a-z0-9][a-z0-9_]*$/', $entry_key)) {
        throw new \InvalidArgumentException('canonical_catalog_entry_key_invalid:' . $set_key . ':' . $entry_key);
      }
      if (isset($seen[$entry_key])) {
        throw new \InvalidArgumentException('canonical_catalog_entry_duplicate:' . $set_key . ':' . $entry_key);
      }
      $seen[$entry_key] = TRUE;
      $status = (string) ($entry['status'] ?? 'active');
      if (!in_array($status, self::STATUSES, TRUE)) {
        throw new \InvalidArgumentException('canonical_catalog_entry_status_invalid:' . $set_key . ':' . $entry_key);
      }
      $payload = $entry['payload'] ?? NULL;
      if (!is_array($payload) || $payload === []) {
        throw new \InvalidArgumentException('canonical_catalog_entry_payload_invalid:' . $set_key . ':' . $entry_key);
      }
      $handler = $payload['handler'] ?? NULL;
      if (!is_string($handler) || !in_array($handler, self::HANDLER_MAP[$set_key], TRUE)) {
        throw new \InvalidArgumentException('canonical_catalog_entry_handler_unknown:' . $set_key . ':' . $entry_key . ':' . (string) $handler);
      }
      $label = (string) ($entry['label'] ?? '');
      if ($label === '') {
        throw new \InvalidArgumentException('canonical_catalog_entry_label_missing:' . $set_key . ':' . $entry_key);
      }
      $normalized[] = [
        'entry_key' => $entry_key,
        'label' => $label,
        'description' => isset($entry['description']) ? (string) $entry['description'] : NULL,
        'sort_order' => (int) ($entry['sort_order'] ?? 0),
        'status' => $status,
        'payload' => $payload,
      ];
    }
    usort($normalized, static fn(array $a, array $b): int => [$a['sort_order'], $a['entry_key']] <=> [$b['sort_order'], $b['entry_key']]);
    return $normalized;
  }

  private function comparableEntry(array $entry): array {
    return [
      'entry_key' => (string) $entry['entry_key'],
      'label' => (string) $entry['label'],
      'description' => $entry['description'],
      'sort_order' => (int) $entry['sort_order'],
      'status' => (string) $entry['status'],
      'payload' => $this->canonicalize($entry['payload']),
    ];
  }

  private function canonicalize(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (array_is_list($value)) {
      return array_map(fn($item) => $this->canonicalize($item), $value);
    }
    ksort($value);
    $result = [];
    foreach ($value as $key => $item) {
      $result[$key] = $this->canonicalize($item);
    }
    return $result;
  }

  private function canonicalJson(mixed $value): string {
    return json_encode(
      $this->canonicalize($value),
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
    );
  }

  private function nextVersion(string $version): string {
    if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $matches)) {
      throw new \LogicException('canonical_catalog_version_invalid:' . $version);
    }
    return $matches[1] . '.' . $matches[2] . '.' . ((int) $matches[3] + 1);
  }

}
