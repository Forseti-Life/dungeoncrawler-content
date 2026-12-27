<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;

/**
 * Publishes a generated district draft through the dungeon editor (DG-025).
 *
 * Publication is a single atomic boundary. This adapter opens an outer
 * database transaction and, inside it, delegates to
 * DungeonEditorService::publish (which owns the draft status, canonical
 * dungeon/version rows, connector projection, sparse H3 mapping rebuild, and
 * copy package writes inside its own nested transaction/savepoint), counts the
 * rebuilt H3 mappings with read-only COUNT queries, and records the
 * publication child artifact on the generation receipt through
 * DistrictGenerationReceiptAdapter. If any step fails the whole transaction is
 * rolled back, so district, connectors, sparse H3 mappings, copy package, and
 * receipt commit or roll back together. The adapter performs no direct table
 * writes; it only controls the transaction boundary and issues read-only
 * queries. Receipt write failures are raised loudly with the published
 * identifiers.
 */
final class DistrictGenerationPublishAdapter {

  public const SCHEMA_VERSION = 'district-generation-publish-result-v1';
  public const PUBLICATION_ARTIFACT_TYPE = 'publication';
  public const PUBLICATION_RESULT_SCHEMA_VERSION = 'dungeon-editor-publication-result-v1';
  public const H3_ANCHOR_TABLE = 'dungeoncrawler_content_h3_room_anchors';
  public const H3_CELL_TABLE = 'dungeoncrawler_content_h3_room_cells';
  private const RECEIPT_TABLE = 'dungeoncrawler_content_district_generation_receipts';

  public function __construct(
    private readonly DungeonEditorService $editor,
    private readonly DistrictGenerationReceiptAdapter $receipts,
    private readonly Connection $database,
  ) {}

  /**
   * Publishes a draft and records the publication artifact on its receipt.
   *
   * @param array<string, mixed> $receipt
   *   Stored receipt wrapper, receipt document, or district identity array
   *   (campaign_id, world_id, level_id, h3_r10).
   * @param string $draft_id
   *   Dungeon editor draft identifier to publish.
   * @param int $expected_revision
   *   Draft revision the caller expects to publish.
   * @param int $uid
   *   User publishing the draft.
   * @param string $version
   *   Publication version (semver-like, e.g. 1.0.0).
   * @param array<string, mixed> $options
   *   Optional publication_note and expected_base_version_id.
   *
   * @return array<string, mixed>
   *   Publication result envelope including H3 counts, the recorded
   *   publication artifact, the editor publish result, and updated receipt.
   */
  public function publish(
    array $receipt,
    string $draft_id,
    int $expected_revision,
    int $uid,
    string $version,
    array $options = [],
  ): array {
    if (trim($version) === '') {
      throw new \InvalidArgumentException('district_generation_publish_version_invalid');
    }
    if ($expected_revision < 1) {
      throw new \InvalidArgumentException('district_generation_publish_revision_invalid');
    }
    $document = $this->resolveReceiptDocument($receipt);

    $publish_request = ['version' => $version];
    if (array_key_exists('publication_note', $options)) {
      if ($options['publication_note'] !== NULL && !is_string($options['publication_note'])) {
        throw new \InvalidArgumentException('district_generation_publish_request_invalid');
      }
      $publish_request['publication_note'] = $options['publication_note'];
    }
    if (array_key_exists('expected_base_version_id', $options) && $options['expected_base_version_id'] !== NULL) {
      if (!is_string($options['expected_base_version_id'])) {
        throw new \InvalidArgumentException('district_generation_publish_request_invalid');
      }
      $publish_request['expected_base_version_id'] = $options['expected_base_version_id'];
    }

    $transaction = $this->database->startTransaction();
    try {
      $result = $this->editor->publish($draft_id, $expected_revision, $uid, $publish_request);
      if (!is_array($result)
        || ($result['schema_version'] ?? NULL) !== self::PUBLICATION_RESULT_SCHEMA_VERSION) {
        throw new \RuntimeException('district_generation_publish_result_invalid:publication_result_schema');
      }
      foreach (['draft_id', 'dungeon_id', 'published_version_id', 'version'] as $key) {
        if (!isset($result[$key]) || !is_string($result[$key]) || $result[$key] === '') {
          throw new \RuntimeException('district_generation_publish_result_invalid:' . $key);
        }
      }
      if ($result['draft_id'] !== $draft_id) {
        throw new \RuntimeException('district_generation_publish_result_invalid:draft_id_mismatch');
      }

      $dungeon_id = $result['dungeon_id'];
      $published_version_id = $result['published_version_id'];
      $published_version = $result['version'];
      $h3 = $this->countPublishedH3Mappings($dungeon_id);
      $artifact = $this->publicationArtifact($result);

      try {
        $updated = $this->receipts->recordChildArtifact($document, $artifact);
      }
      catch (\Throwable $exception) {
        if ($exception->getMessage() === 'district_generation_receipt_ready_terminal') {
          throw $exception;
        }
        throw new \RuntimeException(sprintf(
          'district_generation_publication_artifact_persist_failed:dungeon_id=%s:published_version_id=%s:version=%s:%s',
          $dungeon_id,
          $published_version_id,
          $published_version,
          $exception->getMessage(),
        ), 0, $exception);
      }

      $envelope = [
        'schema_version' => self::SCHEMA_VERSION,
        'draft_id' => $draft_id,
        'dungeon_id' => $dungeon_id,
        'published_version_id' => $published_version_id,
        'version' => $published_version,
        'projected_connector_count' => (int) ($result['projected_connector_count'] ?? 0),
        'h3' => $h3,
        'publication_artifact' => $artifact,
        'publication' => $result,
        'receipt' => $updated,
      ];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    return $envelope;
  }

  /**
   * Counts published sparse H3 mappings for a dungeon with read-only queries.
   *
   * @return array{room_anchors:int,room_cells:int}
   *   Rows in the H3 room anchor and room cell tables for the dungeon.
   */
  public function countPublishedH3Mappings(string $dungeon_id): array {
    if ($dungeon_id === '') {
      throw new \InvalidArgumentException('district_generation_publish_dungeon_id_invalid');
    }
    return [
      'room_anchors' => (int) $this->database->select(self::H3_ANCHOR_TABLE, 'a')
        ->condition('a.dungeon_id', $dungeon_id)
        ->countQuery()
        ->execute()
        ->fetchField(),
      'room_cells' => (int) $this->database->select(self::H3_CELL_TABLE, 'c')
        ->condition('c.dungeon_id', $dungeon_id)
        ->countQuery()
        ->execute()
        ->fetchField(),
    ];
  }

  /**
   * Builds the publication child artifact from a confirmed publish result.
   *
   * @param array<string, mixed> $result
   *   Editor publication result.
   *
   * @return array<string, string>
   *   Child artifact conforming to district-generation-receipt-v1.
   */
  private function publicationArtifact(array $result): array {
    $identity = [
      'dungeon_id' => $result['dungeon_id'],
      'published_version_id' => $result['published_version_id'],
      'version' => $result['version'],
    ];
    return [
      'artifact_id' => $result['published_version_id'],
      'artifact_type' => self::PUBLICATION_ARTIFACT_TYPE,
      'artifact_version' => $result['version'],
      'status' => 'ready',
      'checksum' => hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Loads a stored receipt document by its embedded receipt_id.
   *
   * No repository/adaptor API indexes receipts by receipt_id, so this uses a
   * read-only query on the receipts table and returns the embedded document.
   *
   * @param string $receipt_id
   *   Receipt id stored inside the receipt JSON.
   *
   * @return array<string, mixed>
   *   Stored receipt document.
   */
  private function loadReceiptById(string $receipt_id): array {
    if (trim($receipt_id) === '') {
      throw new \InvalidArgumentException('district_generation_receipt_identity_invalid');
    }
    $rows = $this->database->select(self::RECEIPT_TABLE, 'r')
      ->fields('r', ['receipt_json'])
      ->execute()
      ->fetchAll();
    foreach ($rows as $row) {
      $json = is_array($row) ? ($row['receipt_json'] ?? NULL) : ($row->receipt_json ?? NULL);
      $decoded = is_string($json) ? json_decode($json, TRUE) : NULL;
      if (is_array($decoded) && ($decoded['receipt_id'] ?? NULL) === $receipt_id) {
        return $decoded;
      }
    }
    throw new \RuntimeException('district_generation_receipt_not_found');
  }

  /**
   * Resolves a stored receipt document from a wrapper, document, or identity.
   *
   * @param array<string, mixed> $receipt
   *   Stored receipt wrapper, receipt document, or district identity array.
   *
   * @return array<string, mixed>
   *   Stored receipt document.
   */
  private function resolveReceiptDocument(array $receipt): array {
    if (isset($receipt['receipt']) && is_array($receipt['receipt'])) {
      return $receipt['receipt'];
    }
    if (isset($receipt['schema_version']) && is_string($receipt['schema_version'])) {
      if (isset($receipt['receipt_id']) && is_string($receipt['receipt_id'])
        && $receipt['receipt_id'] !== '') {
        $stored = $this->loadReceiptById($receipt['receipt_id']);
        return $stored;
      }
      return $receipt;
    }
    if (!isset($receipt['world_id'], $receipt['level_id'], $receipt['h3_r10'])
      && isset($receipt['receipt_id']) && is_string($receipt['receipt_id'])) {
      return $this->loadReceiptById($receipt['receipt_id']);
    }
    if (!isset($receipt['world_id'], $receipt['level_id'], $receipt['h3_r10'])
      || !is_string($receipt['world_id'])
      || !is_int($receipt['level_id'])
      || !is_string($receipt['h3_r10'])) {
      throw new \InvalidArgumentException('district_generation_receipt_identity_invalid');
    }

    $campaign_id = NULL;
    if (array_key_exists('campaign_id', $receipt) && $receipt['campaign_id'] !== NULL) {
      $raw_campaign_id = $receipt['campaign_id'];
      if (is_int($raw_campaign_id) && $raw_campaign_id > 0) {
        $campaign_id = (string) $raw_campaign_id;
      }
      elseif (is_string($raw_campaign_id) && $raw_campaign_id !== '') {
        $campaign_id = $raw_campaign_id;
      }
      else {
        throw new \InvalidArgumentException('district_generation_receipt_identity_invalid');
      }
    }

    $loaded = $this->receipts->load(
      $campaign_id,
      $receipt['world_id'],
      $receipt['level_id'],
      strtolower(trim($receipt['h3_r10'])),
    );
    if ($loaded === NULL) {
      throw new \RuntimeException('district_generation_receipt_not_found');
    }
    return $loaded['receipt'];
  }

}
