<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores one editable placeable definition per campaign and identity.
 */
final class CampaignPlaceableDefinitionStorage {

  private const FAMILIES = [
    'obstacle' => 'obstacle_object',
    'trap' => 'trap',
    'hazard' => 'hazard',
  ];

  public function __construct(private readonly Connection $database) {}

  public function load(int $campaign_id, string $family, string $definition_id): ?array {
    $this->assertIdentity($campaign_id, $family, $definition_id);
    $row = $this->database->select('dc_campaign_content_registry', 'r')
      ->fields('r')
      ->condition('campaign_id', $campaign_id)
      ->condition('content_type', $family)
      ->condition('content_id', $definition_id)
      ->execute()->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  public function require(int $campaign_id, string $family, string $definition_id): array {
    $row = $this->load($campaign_id, $family, $definition_id);
    if ($row === NULL) {
      throw new \OutOfBoundsException('campaign_placeable_not_found:' . $campaign_id . ':' . $family . ':' . $definition_id);
    }
    return $row;
  }

  public function ensurePublished(int $campaign_id, string $family, string $definition_id): array {
    $this->assertIdentity($campaign_id, $family, $definition_id);
    $existing = $this->load($campaign_id, $family, $definition_id);
    if ($existing !== NULL) {
      return $existing;
    }
    $source = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['name', 'level', 'rarity', 'tags', 'schema_data', 'version'])
      ->condition('content_type', self::FAMILIES[$family])
      ->condition('content_id', $definition_id)
      ->execute()->fetchAssoc();
    if (!is_array($source) || !is_string($source['version'] ?? NULL) || $source['version'] === '') {
      throw new \OutOfBoundsException('published_placeable_not_found:' . $family . ':' . $definition_id);
    }
    $now = time();
    $this->database->merge('dc_campaign_content_registry')
      ->insertFields([
        'name' => $source['name'],
        'level' => $source['level'],
        'rarity' => $source['rarity'],
        'tags' => $source['tags'],
        'schema_data' => $source['schema_data'],
        'source_content_id' => $definition_id,
        'source_version' => $source['version'],
        'created' => $now,
        'updated' => $now,
      ])
      ->keys([
        'campaign_id' => $campaign_id,
        'content_type' => $family,
        'content_id' => $definition_id,
      ])
      ->execute();
    return $this->require($campaign_id, $family, $definition_id);
  }

  private function assertIdentity(int $campaign_id, string $family, string $definition_id): void {
    if ($campaign_id <= 0 || !isset(self::FAMILIES[$family])
      || $definition_id === '' || trim($definition_id) !== $definition_id) {
      throw new \InvalidArgumentException('campaign_placeable_identity_invalid:' . $campaign_id . ':' . $family . ':' . $definition_id);
    }
  }

}
