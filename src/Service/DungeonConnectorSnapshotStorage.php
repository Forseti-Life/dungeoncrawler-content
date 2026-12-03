<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores the connector projection created with a dungeon publication.
 */
final class DungeonConnectorSnapshotStorage {

  private const TABLE = 'dc_dungeon_connector_snapshots';

  public function __construct(private readonly Connection $database) {}

  /**
   * Records the exact projected rows in the dungeon publication transaction.
   */
  public function record(string $dungeon_id, string $version_id, array $rows): void {
    $payload_hash = $this->publishedPayloadHash($dungeon_id, $version_id);
    $this->assertRows($dungeon_id, $rows);
    $data = json_encode([
      'dungeon_id' => $dungeon_id,
      'version_id' => $version_id,
      'dungeon_payload_hash' => $payload_hash,
      'connectors' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $this->database->insert(self::TABLE)->fields([
      'version_id' => $version_id,
      'dungeon_id' => $dungeon_id,
      'snapshot_data' => $data,
      'snapshot_hash' => hash('sha256', $data),
    ])->execute();
  }

  /**
   * Loads a verified projection; missing legacy snapshots are not inferred.
   */
  public function load(string $dungeon_id, string $version_id): array {
    $payload_hash = $this->publishedPayloadHash($dungeon_id, $version_id);
    $rows = $this->database->select(self::TABLE, 's')
      ->fields('s', ['dungeon_id', 'version_id', 'snapshot_data', 'snapshot_hash'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('version_id', $version_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('dungeon_connector_snapshot_missing:' . $dungeon_id . ':' . $version_id);
    }
    if (count($rows) !== 1 || ($rows[0]['dungeon_id'] ?? NULL) !== $dungeon_id
      || ($rows[0]['version_id'] ?? NULL) !== $version_id) {
      throw new \UnexpectedValueException('dungeon_connector_snapshot_identity_invalid:' . $version_id);
    }
    $row = $rows[0];
    $data = (string) $row['snapshot_data'];
    if (!hash_equals((string) $row['snapshot_hash'], hash('sha256', $data))) {
      throw new \UnexpectedValueException('dungeon_connector_snapshot_integrity_invalid:' . $version_id);
    }
    $snapshot = json_decode($data, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($snapshot)
      || ($snapshot['dungeon_id'] ?? NULL) !== $dungeon_id
      || ($snapshot['version_id'] ?? NULL) !== $version_id
      || ($snapshot['dungeon_payload_hash'] ?? NULL) !== $payload_hash
      || !is_array($snapshot['connectors'] ?? NULL)) {
      throw new \UnexpectedValueException('dungeon_connector_snapshot_identity_invalid:' . $version_id);
    }
    $this->assertRows($dungeon_id, $snapshot['connectors']);
    return $snapshot['connectors'];
  }

  private function publishedPayloadHash(string $dungeon_id, string $version_id): string {
    if ($dungeon_id === '' || $version_id === '') {
      throw new \InvalidArgumentException('dungeon_connector_snapshot_reference_invalid');
    }
    $rows = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['dungeon_id', 'version_id', 'dungeon_payload', 'payload_hash', 'published_at'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('version_id', $version_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('dungeon_connector_snapshot_publication_missing:' . $dungeon_id . ':' . $version_id);
    }
    if (count($rows) !== 1 || ($rows[0]['dungeon_id'] ?? NULL) !== $dungeon_id
      || ($rows[0]['version_id'] ?? NULL) !== $version_id) {
      throw new \UnexpectedValueException('dungeon_connector_snapshot_publication_identity_invalid:' . $dungeon_id . ':' . $version_id);
    }
    $row = $rows[0];
    if ((int) $row['published_at'] <= 0) {
      throw new \OutOfBoundsException('dungeon_connector_snapshot_publication_missing:' . $dungeon_id . ':' . $version_id);
    }
    $payload = (string) $row['dungeon_payload'];
    $hash = (string) $row['payload_hash'];
    DungeonEditorService::decodePublishedDungeonPayload($dungeon_id, $version_id, $payload, $hash);
    return $hash;
  }

  private function assertRows(string $dungeon_id, array $rows): void {
    if (!array_is_list($rows)) {
      throw new \UnexpectedValueException('dungeon_connector_snapshot_rows_invalid:' . $dungeon_id);
    }
    $ids = [];
    foreach ($rows as $row) {
      if (!is_array($row)
        || ($row['dungeon_id'] ?? NULL) !== $dungeon_id
        || !is_string($row['connection_id'] ?? NULL)
        || $row['connection_id'] === ''
        || isset($ids[$row['connection_id']])) {
        throw new \UnexpectedValueException('dungeon_connector_snapshot_rows_invalid:' . $dungeon_id);
      }
      $ids[$row['connection_id']] = TRUE;
    }
  }

}
