<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores canonical item sources by identity and version.
 */
final class CanonicalItemVersionStorage {

  private const FIELDS = ['name', 'level', 'rarity', 'tags', 'schema_data'];

  public function __construct(private readonly Connection $database) {}

  /**
   * Writes an item while preserving its prior and resulting source versions.
   */
  public function writeCurrent(string $item_id, callable $write): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $exists = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['content_id'])
        ->condition('content_type', 'item')
        ->condition('content_id', $item_id)
        ->forUpdate()->execute()->fetchField() !== FALSE;
      if ($exists) {
        $this->capture($item_id);
      }
      $result = $write();
      if ($exists || $result) {
        $this->capture($item_id);
      }
      return $result;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Captures the current item within its caller's transaction.
   */
  public function capture(string $item_id): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('canonical_item_version_transaction_required');
    }
    $row = $this->currentSource($item_id, TRUE);
    $version = $row['version'];
    $source = array_intersect_key($row, array_flip(self::FIELDS));
    $encoded = json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $existing = $this->database->select('dc_canonical_item_publications', 'p')
      ->fields('p', ['source_data'])->condition('item_id', $item_id)->condition('version', $version)
      ->execute()->fetchField();
    if ($existing === FALSE) {
      $this->database->insert('dc_canonical_item_publications')->fields([
        'item_id' => $item_id,
        'version' => $version,
        'source_data' => $encoded,
      ])->execute();
    }
    else {
      $previous = json_decode((string) $existing, FALSE, 512, JSON_THROW_ON_ERROR);
      $current = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
      foreach (['tags', 'schema_data'] as $field) {
        if (is_string($previous->{$field} ?? NULL)) {
          $previous->{$field} = json_decode($previous->{$field}, FALSE, 512, JSON_THROW_ON_ERROR);
        }
        if (is_string($current->{$field} ?? NULL)) {
          $current->{$field} = json_decode($current->{$field}, FALSE, 512, JSON_THROW_ON_ERROR);
        }
      }
      if ($previous != $current) {
        throw new \DomainException('canonical_item_version_conflict:' . $item_id . ':' . $version);
      }
    }
    return ['item_id' => $item_id, 'version' => $version];
  }

  /**
   * Describes the current item version without changing storage.
   */
  public function describe(string $item_id): array {
    $row = $this->currentSource($item_id, FALSE);
    return ['item_id' => $item_id, 'version' => $row['version']];
  }

  /**
   * Loads the publication selected by the canonical item's current identity.
   */
  public function loadCurrent(string $item_id): array {
    $current = $this->describe($item_id);
    return ['version' => $current['version']] + $this->load($item_id, $current['version']);
  }

  private function currentSource(string $item_id, bool $lock): array {
    $query = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r')
      ->condition('content_type', 'item')
      ->condition('content_id', $item_id);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    if (!$row || $row['content_id'] !== $item_id) {
      throw new \OutOfBoundsException('canonical_item_source_missing:' . $item_id);
    }
    if (!is_string($row['version'] ?? NULL) || $row['version'] === '') {
      throw new \UnexpectedValueException('canonical_item_version_source_invalid:' . $item_id);
    }
    return $row;
  }

  /**
   * Loads the exact source identified by item and version.
   */
  public function load(string $item_id, string $version): array {
    $encoded = $this->database->select('dc_canonical_item_publications', 'p')
      ->fields('p', ['source_data'])->condition('item_id', $item_id)->condition('version', $version)
      ->execute()->fetchField();
    if ($encoded === FALSE) {
      throw new \OutOfBoundsException('canonical_item_version_not_found:' . $item_id . ':' . $version);
    }
    return json_decode((string) $encoded, TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
