<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Loads authored neighboring districts into a campaign on first encounter.
 */
class NativeH3DistrictLoader {

  public function __construct(
    private readonly Connection $database,
    private readonly CampaignInitializationService $initialization,
  ) {}

  /**
   * Instantiates matching published districts intersecting the requested chunks.
   */
  public function load(int $campaign_id, string $context, array $chunks): void {
    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c');
    $query->innerJoin('dungeoncrawler_content_dungeons', 'd', 'd.dungeon_id = c.dungeon_id');
    $source_ids = $query->distinct()
      ->fields('d', ['dungeon_id'])
      ->isNotNull('d.published_version_id')
      ->condition('c.h3_chunk_res11', $chunks, 'IN')
      ->condition('c.cell_role', 'room_hex')
      ->condition('c.h3_resolution', 14)
      ->execute()->fetchCol();
    if ($source_ids === []) {
      return;
    }

    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd');
    $query->innerJoin('dungeoncrawler_content_dungeon_versions', 'v', 'v.version_id = d.published_version_id');
    $sources = $query->fields('d', ['dungeon_id', 'published_version_id'])
      ->fields('v', ['dungeon_payload'])
      ->condition('d.dungeon_id', $source_ids, 'IN')
      ->orderBy('d.dungeon_id')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $selected = [];
    foreach ($sources as $source) {
      $aggregate = json_decode((string) $source['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (($aggregate['kind'] ?? 'dungeon') === 'district'
        && ($aggregate['metadata']['map_context_id'] ?? NULL) === $context) {
        $selected[] = $source;
      }
    }
    if ($selected === []) {
      return;
    }

    $transaction = $this->database->startTransaction();
    try {
      $campaign = $this->database->select('dc_campaigns', 'c')
        ->fields('c', ['id'])
        ->condition('id', $campaign_id)
        ->forUpdate()
        ->execute()->fetchField();
      if ($campaign === FALSE) {
        throw new \RuntimeException(sprintf('Campaign %d is missing while loading districts.', $campaign_id));
      }
      foreach ($selected as $source) {
        $current = $this->database->select('dungeoncrawler_content_dungeons', 'd')
          ->fields('d', ['published_version_id'])
          ->condition('dungeon_id', $source['dungeon_id'])
          ->forUpdate()->execute()->fetchField();
        if ($current !== $source['published_version_id']) {
          throw new \RuntimeException(sprintf('District %s publication changed during scope loading.', $source['dungeon_id']));
        }
        $this->initialization->instantiateOrReusePublishedDistrictIntoCampaign($campaign_id, [
          'kind' => 'published_dungeon',
          'dungeon_id' => $source['dungeon_id'],
        ]);
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

}
