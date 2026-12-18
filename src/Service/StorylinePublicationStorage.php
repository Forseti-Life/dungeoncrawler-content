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
    if ($template_id === '' || trim($template_id) !== $template_id || ($definition['template_id'] ?? NULL) !== $template_id) {
      throw new \InvalidArgumentException('storyline_publication_identity_mismatch:' . $template_id);
    }
    $encoded = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $id = hash('sha256', $encoded);
    $existing_rows = $this->database->select(self::TABLE, 'v')
      ->fields('v', ['publication_id', 'template_id', 'template_data', 'created_at', 'is_publication'])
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
      self::assertValidMetadata($existing, $id);
      return $id;
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->database->insert(self::TABLE)->fields([
        'publication_id' => $id,
        'template_id' => $template_id,
        'template_data' => $encoded,
        'created_at' => time(),
      ])->execute();
      $snapshot = $this->load($template_id, $id);
      if ($snapshot['is_publication']) {
        throw new \UnexpectedValueException('storyline_publication_unexpected_marker:' . $id);
      }
      return $id;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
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
    $transaction = $this->database->startTransaction();
    try {
      $id = $this->record($template_id, $definition);
      $this->database->update(self::TABLE)
        ->fields(['is_publication' => 1])
        ->condition('publication_id', $id)
        ->condition('template_id', $template_id)
        ->execute();
      $publication = $this->load($template_id, $id);
      if (!$publication['is_publication']) {
        throw new \UnexpectedValueException('storyline_publication_not_attested:' . $id);
      }
      return $id;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  public function load(string $template_id, string $publication_id, bool $preserve_json_types = FALSE): array {
    if ($template_id === '' || trim($template_id) !== $template_id || preg_match('/^[a-f0-9]{64}$/', $publication_id) !== 1) {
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
    self::assertValidMetadata($row, $publication_id);
    $encoded = (string) $row['template_data'];
    if (!hash_equals($publication_id, hash('sha256', $encoded))) {
      throw new \UnexpectedValueException('storyline_publication_integrity_invalid:' . $publication_id);
    }
    $definition = json_decode($encoded, $preserve_json_types ? FALSE : TRUE, 512, JSON_THROW_ON_ERROR);
    $identity = $preserve_json_types
      ? ($definition instanceof \stdClass ? ($definition->template_id ?? NULL) : NULL)
      : (is_array($definition) ? ($definition['template_id'] ?? NULL) : NULL);
    if ($identity !== $template_id) {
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

  /**
   * Loads a published storyline by its canonical version.
   *
   * Set $preserve_json_types to retain the distinction between JSON objects
   * and arrays in template_data.
   */
  public function loadVersion(string $template_id, string $version, bool $preserve_json_types = FALSE): array {
    $rows = $this->database->select(self::TABLE, 'v')
      ->fields('v', ['publication_id', 'template_data', 'created_at'])
      ->condition('template_id', $template_id)
      ->condition('is_publication', 1)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $match = NULL;
    foreach ($rows as $row) {
      $definition = json_decode((string) $row['template_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (($definition['metadata']['version'] ?? $definition['version'] ?? NULL) !== $version) {
        continue;
      }
      if ($match !== NULL) {
        throw new \UnexpectedValueException('storyline_publication_version_ambiguous:' . $template_id . ':' . $version);
      }
      $match = [
        'publication_id' => (string) $row['publication_id'],
        'template_id' => $template_id,
        'template_data' => $preserve_json_types
          ? json_decode((string) $row['template_data'], FALSE, 512, JSON_THROW_ON_ERROR)
          : $definition,
        'created_at' => (int) $row['created_at'],
        'is_publication' => TRUE,
      ];
    }
    if ($match === NULL) {
      throw new \OutOfBoundsException('storyline_publication_version_not_found:' . $template_id . ':' . $version);
    }
    $verified = $this->load($template_id, $match['publication_id'], $preserve_json_types);
    if (!$verified['is_publication']) {
      throw new \UnexpectedValueException('storyline_publication_not_attested:' . $verified['publication_id']);
    }
    $definition = $verified['template_data'];
    $actual = $preserve_json_types
      ? ($definition instanceof \stdClass ? ($definition->metadata->version ?? $definition->version ?? NULL) : NULL)
      : ($definition['metadata']['version'] ?? $definition['version'] ?? NULL);
    if ($actual !== $version) {
      throw new \UnexpectedValueException('storyline_publication_version_invalid:' . $template_id . ':' . $version);
    }
    $verified['version'] = $actual;
    return $verified;
  }

  /**
   * Loads the highest published version of a storyline.
   */
  public function loadLatestPublished(string $template_id): array {
    if ($template_id === '' || trim($template_id) !== $template_id) {
      throw new \InvalidArgumentException('storyline_publication_reference_invalid');
    }
    $rows = $this->database->select(self::TABLE, 'v')
      ->fields('v', ['publication_id', 'template_data', 'created_at'])
      ->condition('template_id', $template_id)
      ->condition('is_publication', 1)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $latest = NULL;
    $ambiguous = FALSE;
    foreach ($rows as $row) {
      $definition = json_decode((string) $row['template_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $version = $definition['metadata']['version'] ?? $definition['version'] ?? NULL;
      if (!is_array($definition) || ($definition['template_id'] ?? NULL) !== $template_id
        || !is_string($version) || trim($version) === '') {
        continue;
      }
      $comparison = $latest === NULL ? 1 : version_compare($version, $latest['version']);
      if ($comparison > 0) {
        $latest = [
          'publication_id' => (string) $row['publication_id'],
          'template_id' => $template_id,
          'template_data' => $definition,
          'version' => $version,
          'created_at' => (int) $row['created_at'],
          'is_publication' => TRUE,
        ];
        $ambiguous = FALSE;
      }
      elseif ($comparison === 0) {
        $ambiguous = TRUE;
      }
    }
    if ($latest === NULL) {
      throw new \OutOfBoundsException('storyline_publication_not_found:' . $template_id);
    }
    if ($ambiguous) {
      throw new \UnexpectedValueException('storyline_publication_version_ambiguous:' . $template_id . ':' . $latest['version']);
    }
    return $latest;
  }

  /**
   * Loads the highest published version after strict snapshot verification.
   *
   * Unlike loadLatestPublished(), this attests the chosen row through load() so
   * storage metadata, identity, and the content hash are verified before use.
   */
  public function loadLatestVerified(string $template_id, bool $preserve_json_types = FALSE): array {
    $latest = $this->loadLatestPublished($template_id);
    $verified = $this->load($template_id, $latest['publication_id'], $preserve_json_types);
    if (!$verified['is_publication']) {
      throw new \UnexpectedValueException('storyline_publication_not_attested:' . $verified['publication_id']);
    }
    $definition = $verified['template_data'];
    $version = $preserve_json_types
      ? ($definition instanceof \stdClass ? ($definition->metadata->version ?? $definition->version ?? NULL) : NULL)
      : ($definition['metadata']['version'] ?? $definition['version'] ?? NULL);
    if (!is_string($version) || trim($version) === '' || $version !== $latest['version']) {
      throw new \UnexpectedValueException('storyline_publication_version_invalid:' . $template_id . ':' . $latest['version']);
    }
    $verified['version'] = $version;
    return $verified;
  }

  /**
   * Requires valid storage metadata before trusting or replaying a snapshot.
   */
  private static function assertValidMetadata(array $row, string $publication_id): void {
    $created = $row['created_at'] ?? NULL;
    if ((!is_int($created) && (!is_string($created) || preg_match('/^[1-9][0-9]*$/D', $created) !== 1
      || (string) (int) $created !== $created))
      || (int) $created <= 0
      || !in_array($row['is_publication'] ?? NULL, [0, 1, '0', '1'], TRUE)) {
      throw new \UnexpectedValueException('storyline_publication_metadata_invalid:' . $publication_id);
    }
  }

}
