<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Handles campaign-scoped copies of library content.
 */
class CampaignContentService {

  /**
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\ContentRegistry
   */
  protected $contentRegistry;

  /**
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  public function __construct(Connection $database, ContentRegistry $content_registry, LoggerChannelFactoryInterface $logger_factory) {
    $this->database = $database;
    $this->contentRegistry = $content_registry;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
  }

  /**
   * Ensure a registry entry exists for this campaign; copy from library if missing.
   */
  public function ensureContent(int $campaign_id, string $content_type, string $content_id): ?array {
    if ($content_type === 'item') {
      $row = (new CampaignItemDefinitionStorage($this->database))->ensurePublished($campaign_id, $content_id);
      return CanonicalDefinitionService::decodeSnapshotRegistryPayload('item', $content_id, $row['schema_data']);
    }
    if (in_array($content_type, ['obstacle', 'trap', 'hazard'], TRUE)) {
      $row = (new CampaignPlaceableDefinitionStorage($this->database))
        ->ensurePublished($campaign_id, $content_type, $content_id);
      return CanonicalDefinitionService::decodeSnapshotRegistryPayload(
        $content_type,
        $content_id,
        (string) $row['schema_data']
      );
    }
    if (in_array($content_type, ['spell', 'feat', 'action', 'condition', 'effect'], TRUE)) {
      return $this->contentRegistry->getContent($content_type, $content_id);
    }
    $existing = $this->getCampaignContent($campaign_id, $content_type, $content_id);
    if ($existing !== NULL) {
      return $existing;
    }

    $library = $this->contentRegistry->getContent($content_type, $content_id);
    if ($library === NULL) {
      $this->logger->warning('Content not found in library: @type/@id', ['@type' => $content_type, '@id' => $content_id]);
      return NULL;
    }

    $this->database->merge('dc_campaign_content_registry')
      ->keys([
        'campaign_id' => $campaign_id,
        'content_type' => $content_type,
        'content_id' => $content_id,
      ])
      ->fields([
        'name' => $library['name'] ?? $content_id,
        'level' => $library['level'] ?? NULL,
        'rarity' => $library['rarity'] ?? NULL,
        'tags' => isset($library['tags']) ? json_encode($library['tags']) : NULL,
        'schema_data' => json_encode($library),
        'source_content_id' => $content_id,
        'updated' => time(),
      ])
      ->expression('created', 'COALESCE(created, :time)', [':time' => time()])
      ->execute();

    return $library;
  }

  /**
   * Fetch campaign-scoped registry data.
   */
  public function getCampaignContent(int $campaign_id, string $content_type, string $content_id): ?array {
    if (in_array($content_type, ['spell', 'feat', 'action', 'condition', 'effect'], TRUE)) {
      return $this->contentRegistry->getContent($content_type, $content_id);
    }
    $result = $this->database->select('dc_campaign_content_registry', 'c')
      ->fields('c', ['schema_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('content_type', $content_type)
      ->condition('content_id', $content_id)
      ->execute()
      ->fetchField();

    if ($result === FALSE) {
      return NULL;
    }

    $data = json_decode($result, TRUE);
    if (json_last_error() !== JSON_ERROR_NONE) {
      $this->logger->error('Invalid JSON in dc_campaign_content_registry for @type/@id', ['@type' => $content_type, '@id' => $content_id]);
      return NULL;
    }
    return $data;
  }

  /**
   * Read a shared canonical loot table.
   */
  public function ensureLootTable(int $campaign_id, string $table_id): ?array {
    return $this->getCampaignLootTable($campaign_id, $table_id);
  }

  /**
   * Fetch shared canonical loot table entries.
   */
  public function getCampaignLootTable(int $campaign_id, string $table_id): ?array {
    $result = $this->database->select('dungeoncrawler_content_loot_tables', 'l')
      ->fields('l', ['entries'])
      ->condition('table_id', $table_id)
      ->execute()
      ->fetchField();

    if ($result === FALSE) {
      return NULL;
    }
    $decoded = json_decode($result, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
      throw new \UnexpectedValueException('canonical_loot_table_entries_invalid:' . $table_id);
    }
    return $decoded;
  }

  /**
   * Read a shared canonical encounter template.
   */
  public function ensureEncounterTemplate(int $campaign_id, string $template_id): ?array {
    return $this->getCampaignEncounterTemplate($campaign_id, $template_id);
  }

  /**
   * Fetch shared canonical encounter template slots.
   */
  public function getCampaignEncounterTemplate(int $campaign_id, string $template_id): ?array {
    $result = $this->database->select('dungeoncrawler_content_encounter_templates', 't')
      ->fields('t', ['creature_slots'])
      ->condition('template_id', $template_id)
      ->execute()
      ->fetchField();

    if ($result === FALSE) {
      return NULL;
    }
    $decoded = json_decode($result, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
      throw new \UnexpectedValueException('canonical_encounter_template_slots_invalid:' . $template_id);
    }
    return $decoded;
  }

}
