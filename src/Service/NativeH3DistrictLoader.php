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
  public function load(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $context,
    array $chunks,
  ): void {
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
      if (($aggregate['kind'] ?? 'dungeon') !== 'district') {
        continue;
      }
      $metadata = $aggregate['metadata'] ?? NULL;
      if (!is_array($metadata)) {
        continue;
      }
      $source_context = $metadata['map_context_id'] ?? '';
      if ($source_context === '') {
        continue;
      }
      if (!is_string($source_context)
        || trim($source_context) !== $source_context
        || !is_string($metadata['world_id'] ?? NULL)
        || trim($metadata['world_id']) === ''
        || trim($metadata['world_id']) !== $metadata['world_id']
        || !is_int($metadata['level_id'] ?? NULL)) {
        throw new \RuntimeException(sprintf('Published district %s has an invalid canonical H3 world, level, or map context identity.', $source['dungeon_id']));
      }
      if ($metadata['world_id'] === $world_id
        && $metadata['level_id'] === $level_id
        && $source_context === $context) {
        $selected[] = $source;
      }
    }
    if ($selected === []) {
      return;
    }

    $transaction = $this->database->startTransaction();
    try {
      foreach ($selected as $source) {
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
