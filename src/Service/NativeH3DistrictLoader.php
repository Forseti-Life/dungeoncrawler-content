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
    private readonly ConnectorDefinitionService $connectors,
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
    $source_result = $query->distinct()
      ->fields('d', ['dungeon_id'])
      ->isNotNull('d.published_version_id')
      ->condition('c.h3_chunk_res11', $chunks, 'IN')
      ->condition('c.cell_role', 'room_hex')
      ->condition('c.h3_resolution', 14)
      ->execute();
    $source_ids = [];
    while (($source_id = $source_result->fetchField()) !== FALSE) {
      $source_ids[] = (string) $source_id;
    }
    if ($source_ids === []) {
      return;
    }

    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd');
    $query->innerJoin('dungeoncrawler_content_dungeon_versions', 'v', 'v.version_id = d.published_version_id');
    $source_result = $query->fields('d', ['dungeon_id', 'published_version_id'])
      ->fields('v', ['dungeon_payload'])
      ->condition('d.dungeon_id', $source_ids, 'IN')
      ->orderBy('d.dungeon_id')
      ->execute();
    $sources = [];
    while (($source = $source_result->fetchAssoc()) !== FALSE) {
      $sources[] = $source;
    }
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
      $this->materializeCrossLayerConnectors($campaign_id, $world_id, $context);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  private function materializeCrossLayerConnectors(int $campaign_id, string $world_id, string $context): void {
    $connector_query = $this->database->select('dungeoncrawler_content_connections', 'c');
    $connector_result = $connector_query->fields('c')
      ->condition('world_id', $world_id)
      ->isNotNull('to_dungeon_id')
      ->execute();
    $rows = [];
    $source_ids = [];
    while (($row = $connector_result->fetchAssoc()) !== FALSE) {
      $rows[] = $row;
      $source_ids[(string) $row['dungeon_id']] = TRUE;
      $source_ids[(string) $row['to_dungeon_id']] = TRUE;
    }
    if ($rows === []) {
      return;
    }
    $map_result = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_id', 'source_dungeon_id', 'world_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('source_dungeon_id', array_keys($source_ids), 'IN')
      ->execute();
    $maps = [];
    while (($map = $map_result->fetchAssoc()) !== FALSE) {
      $maps[] = $map;
    }
    $runtime_by_source = [];
    foreach ($maps as $map) {
      $source_id = trim((string) ($map['source_dungeon_id'] ?? ''));
      if ($source_id === ''
        || ($map['world_id'] ?? NULL) !== $world_id) {
        continue;
      }
      $runtime_id = (string) $map['dungeon_id'];
      if (isset($runtime_by_source[$source_id]) && $runtime_by_source[$source_id] !== $runtime_id) {
        throw new \RuntimeException(sprintf('Campaign %d has ambiguous runtime map for source district %s.', $campaign_id, $source_id));
      }
      $runtime_by_source[$source_id] = $runtime_id;
    }
    if ($runtime_by_source === []) {
      return;
    }

    foreach ($rows as $row) {
      $from_source = trim((string) $row['dungeon_id']);
      $to_source = trim((string) $row['to_dungeon_id']);
      if (!isset($runtime_by_source[$from_source], $runtime_by_source[$to_source])) {
        continue;
      }
      $from_room = $this->runtimeRoomForSource(
        $campaign_id,
        $runtime_by_source[$from_source],
        (string) $row['from_room_id'],
      );
      $to_room = $this->runtimeRoomForSource(
        $campaign_id,
        $runtime_by_source[$to_source],
        (string) $row['to_room_id'],
      );
      if ($from_room === NULL || $to_room === NULL) {
        throw new \RuntimeException(sprintf(
          'Campaign %d cannot materialize level connector %s because an endpoint room is missing.',
          $campaign_id,
          (string) $row['connection_id'],
        ));
      }
      $this->connectors->saveCampaignConnector($campaign_id, [
        'connection_id' => (string) $row['connection_id'],
        'dungeon_id' => $runtime_by_source[$from_source],
        'to_dungeon_id' => $runtime_by_source[$to_source],
        'world_id' => (string) $row['world_id'],
        'from_level_id' => (int) $row['from_level_id'],
        'to_level_id' => (int) $row['to_level_id'],
        'from_room_id' => $from_room,
        'to_room_id' => $to_room,
        'from_hex_q' => (int) $row['from_hex_q'],
        'from_hex_r' => (int) $row['from_hex_r'],
        'to_hex_q' => (int) $row['to_hex_q'],
        'to_hex_r' => (int) $row['to_hex_r'],
        'from_h3_index_res14' => (string) $row['from_h3_index_res14'],
        'to_h3_index_res14' => (string) $row['to_h3_index_res14'],
        'direction' => (string) $row['direction'],
        'kind' => (string) $row['kind'],
        'state' => (string) $row['default_state'],
        'description' => (string) ($row['description'] ?? ''),
        'travel_cost' => (int) ($row['travel_cost'] ?? 0),
        'is_discovered_default' => (int) ($row['is_discovered_default'] ?? 1),
      ]);
    }
  }

  private function runtimeRoomForSource(
    int $campaign_id,
    string $runtime_dungeon_id,
    string $source_room_id,
  ): ?string {
    $query = $this->database->select('dc_campaign_districts', 'r');
    $query->innerJoin(
      'dungeoncrawler_content_h3_room_cells',
      'h',
      'h.room_id = r.room_id AND h.dungeon_id = :runtime_dungeon_id',
      [':runtime_dungeon_id' => $runtime_dungeon_id],
    );
    $result = $query->distinct()
      ->fields('r', ['room_id'])
      ->condition('r.campaign_id', $campaign_id)
      ->condition('r.source_room_id', $source_room_id)
      ->range(0, 2)
      ->execute();
    $rows = [];
    while (($room_id = $result->fetchField()) !== FALSE) {
      $rows[] = (string) $room_id;
    }
    if (count($rows) > 1) {
      throw new \RuntimeException(sprintf(
        'Campaign %d has ambiguous runtime room mapping for source room %s.',
        $campaign_id,
        $source_room_id,
      ));
    }
    return $rows === [] ? NULL : (string) $rows[0];
  }

}
