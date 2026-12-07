<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores one editable item definition per campaign and content identity.
 */
final class CampaignItemDefinitionStorage {

  public function __construct(private readonly Connection $database) {}

  /**
   * Finds an existing campaign item definition.
   */
  public function load(int $campaign_id, string $item_id): ?array {
    $row = $this->database->select('dc_campaign_content_registry', 'r')
      ->fields('r')
      ->condition('campaign_id', $campaign_id)
      ->condition('content_type', 'item')
      ->condition('content_id', $item_id)
      ->execute()->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * Requires the campaign-owned definition used by a runtime item.
   */
  public function require(int $campaign_id, string $item_id): array {
    $this->assertIdentity($campaign_id, $item_id);
    $row = $this->load($campaign_id, $item_id);
    if ($row === NULL) {
      throw new \OutOfBoundsException('campaign_item_not_found:' . $campaign_id . ':' . $item_id);
    }
    return $row;
  }

  /**
   * Copies the current published registry item unless the campaign has one.
   */
  public function ensurePublished(int $campaign_id, string $item_id): array {
    $this->assertIdentity($campaign_id, $item_id);
    $existing = $this->load($campaign_id, $item_id);
    if ($existing !== NULL) {
      return $existing;
    }

    // The current definition registry is the published canonical library;
    // historical capture rows alone do not attest publication.
    $source = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name', 'level', 'rarity', 'tags', 'schema_data', 'version', 'source_file'])
      ->condition('content_type', 'item')
      ->condition('content_id', $item_id)
      ->execute()->fetchAssoc();
    if (!is_array($source) || !is_string($source['version'] ?? NULL) || $source['version'] === '') {
      throw new \OutOfBoundsException('published_item_not_found:' . $item_id);
    }

    return $this->insertIfAbsent($campaign_id, $item_id, [
      'name' => $source['name'],
      'level' => $source['level'],
      'rarity' => $source['rarity'],
      'tags' => $source['tags'],
      'schema_data' => $source['schema_data'],
      'source_content_id' => $item_id,
      'source_version' => $source['version'],
    ]);
  }

  /**
   * Stores a campaign-generated definition without publishing it.
   */
  public function ensureGenerated(int $campaign_id, string $item_id, array $definition): array {
    $this->assertIdentity($campaign_id, $item_id);
    $existing = $this->load($campaign_id, $item_id);
    if ($existing !== NULL) {
      return $existing;
    }
    return $this->insertIfAbsent($campaign_id, $item_id, [
      'name' => (string) $definition['name'],
      'level' => $definition['level'] ?? NULL,
      'rarity' => $definition['rarity'] ?? NULL,
      'tags' => json_encode($definition['tags'] ?? $definition['traits'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'schema_data' => json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'source_content_id' => NULL,
      'source_version' => NULL,
    ]);
  }

  private function insertIfAbsent(int $campaign_id, string $item_id, array $fields): array {
    $now = time();
    $this->database->merge('dc_campaign_content_registry')
      ->insertFields($fields + ['created' => $now, 'updated' => $now])
      ->keys(['campaign_id' => $campaign_id, 'content_type' => 'item', 'content_id' => $item_id])
      ->execute();
    $row = $this->load($campaign_id, $item_id);
    if ($row === NULL) {
      throw new \RuntimeException('campaign_item_insert_failed:' . $campaign_id . ':' . $item_id);
    }
    return $row;
  }

  private function assertIdentity(int $campaign_id, string $item_id): void {
    if ($campaign_id <= 0 || $item_id === '' || trim($item_id) !== $item_id) {
      throw new \InvalidArgumentException('campaign_item_identity_invalid:' . $campaign_id . ':' . $item_id);
    }
  }

}
