<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores immutable canonical storyline template snapshots.
 */
final class StorylinePublicationStorage {

  private const TABLE = 'dc_canonical_storyline_versions';

  public function __construct(private readonly Connection $database) {}

  public function record(string $template_id, array $definition): string {
    if ($template_id === '' || ($definition['template_id'] ?? NULL) !== $template_id) {
      throw new \InvalidArgumentException('storyline_publication_identity_mismatch:' . $template_id);
    }
    $encoded = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $id = hash('sha256', $encoded);
    $existing_rows = $this->database->select(self::TABLE, 'v')
      ->fields('v', ['publication_id', 'template_id', 'template_data'])
      ->condition('publication_id', $id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($existing_rows !== []) {
      $existing = $existing_rows[0];
      if (count($existing_rows) !== 1 || $existing['publication_id'] !== $id
        || $existing['template_id'] !== $template_id || $existing['template_data'] !== $encoded) {
        throw new \UnexpectedValueException('storyline_publication_integrity_invalid:' . $id);
      }
      return $id;
    }
    $this->database->insert(self::TABLE)->fields([
      'publication_id' => $id,
      'template_id' => $template_id,
      'template_data' => $encoded,
      'created_at' => time(),
    ])->execute();
    return $id;
  }

  public function recordVerified(string $template_id, array $definition, array $receipt): string {
    $authorship = $definition['metadata']['authorship'] ?? NULL;
    if (!is_array($authorship)
      || ($receipt['template_id'] ?? NULL) !== $template_id
      || !is_string($receipt['draft_id'] ?? NULL)
      || $receipt['draft_id'] === ''
      || !is_int($receipt['draft_revision'] ?? NULL)
      || $receipt['draft_revision'] < 1
      || ($authorship['draft_id'] ?? NULL) !== $receipt['draft_id']
      || ($authorship['draft_revision'] ?? NULL) !== ($receipt['draft_revision'] ?? NULL)
      || !is_string($receipt['canonical_template_hash'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_publication_provenance_invalid:' . $template_id);
    }
    $encoded = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (!hash_equals($receipt['canonical_template_hash'], hash('sha256', $encoded))) {
      throw new \UnexpectedValueException('storyline_publication_receipt_hash_mismatch:' . $template_id);
    }
    return $this->recordPublished($template_id, $definition);
  }

  /**
   * Attests content published by the canonical writer.
   */
  public function recordPublished(string $template_id, array $definition): string {
    $id = $this->record($template_id, $definition);
    $this->database->update(self::TABLE)
      ->fields(['is_publication' => 1])
      ->condition('publication_id', $id)
      ->condition('template_id', $template_id)
      ->execute();
    return $id;
  }

  public function load(string $template_id, string $publication_id): array {
    if ($template_id === '' || preg_match('/^[a-f0-9]{64}$/', $publication_id) !== 1) {
      throw new \InvalidArgumentException('storyline_publication_reference_invalid');
    }
    $rows = $this->database->select(self::TABLE, 'v')
      ->fields('v', ['publication_id', 'template_id', 'template_data', 'created_at', 'is_publication'])
      ->condition('publication_id', $publication_id)
      ->condition('template_id', $template_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \OutOfBoundsException('storyline_publication_not_found:' . $template_id . ':' . $publication_id);
    }
    if (count($rows) !== 1 || ($rows[0]['publication_id'] ?? NULL) !== $publication_id
      || ($rows[0]['template_id'] ?? NULL) !== $template_id) {
      throw new \UnexpectedValueException('storyline_publication_identity_mismatch:' . $publication_id);
    }
    $row = $rows[0];
    $encoded = (string) $row['template_data'];
    if (!hash_equals($publication_id, hash('sha256', $encoded))) {
      throw new \UnexpectedValueException('storyline_publication_integrity_invalid:' . $publication_id);
    }
    $definition = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($definition) || ($definition['template_id'] ?? NULL) !== $template_id) {
      throw new \UnexpectedValueException('storyline_publication_identity_mismatch:' . $publication_id);
    }
    return [
      'publication_id' => $publication_id,
      'template_id' => $template_id,
      'template_data' => $definition,
      'created_at' => (int) $row['created_at'],
      'is_publication' => (bool) $row['is_publication'],
    ];
  }

}
