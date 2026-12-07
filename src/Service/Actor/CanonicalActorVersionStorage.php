<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Actor;

use Drupal\Core\Database\Connection;

/**
 * Stores portable canonical actor sources by identity and definition version.
 */
final class CanonicalActorVersionStorage {

  private const TABLE = 'dc_canonical_actor_publications';

  private const SOURCE_FIELDS = [
    'type', 'name', 'level', 'ancestry', 'class', 'hp_current', 'hp_max',
    'armor_class', 'experience_points', 'character_data', 'state_data',
    'default_character_data', 'default_locations', 'portrait', 'role',
  ];

  public function __construct(private readonly Connection $database) {}

  /**
   * Records a canonical row as part of the transaction that owns its write.
   */
  public function record(array $row): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('canonical_actor_version_transaction_required');
    }
    $actor_id = (string) ($row['instance_id'] ?? '');
    $data = json_decode((string) ($row['character_data'] ?? ''), FALSE, 512, JSON_THROW_ON_ERROR);
    $version = $data instanceof \stdClass ? ($data->canonical_actor_version ?? NULL) : NULL;
    if ((int) ($row['campaign_id'] ?? -1) !== 0
      || ($row['lifecycle_state'] ?? NULL) !== 'canonical_template'
      || $actor_id === '' || !is_string($version) || $version === '') {
      throw new \UnexpectedValueException('canonical_actor_version_source_invalid:' . $actor_id);
    }
    $source = array_intersect_key($row, array_flip(self::SOURCE_FIELDS));
    if (isset($source['character_data'])) {
      $character_data = json_decode((string) $source['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (is_array($character_data)) {
        unset($character_data['_archive_meta']);
        $source['character_data'] = json_encode(
          $character_data,
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
      }
    }
    $encoded = json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $existing = $this->database->select(self::TABLE, 'p')
      ->fields('p', ['source_data'])->condition('actor_id', $actor_id)->condition('version', $version)
      ->execute()->fetchField();
    if ($existing === FALSE) {
      $this->database->insert(self::TABLE)->fields([
        'actor_id' => $actor_id,
        'version' => $version,
        'source_data' => $encoded,
      ])->execute();
    }
    else {
      $existing_source = json_decode((string) $existing, TRUE, 512, JSON_THROW_ON_ERROR);
      if (is_array($existing_source)) {
        $existing_character = json_decode((string) ($existing_source['character_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
        if (is_array($existing_character)) {
          unset($existing_character['_archive_meta']);
          $existing_source['character_data'] = json_encode(
            $existing_character,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
          );
        }
      }
      if ($existing_source != $source) {
        throw new \DomainException('canonical_actor_version_conflict:' . $actor_id . ':' . $version);
      }
    }
    return ['actor_id' => $actor_id, 'version' => $version];
  }

  /**
   * Captures the current source, rejecting changes under an existing version.
   */
  public function capture(array $row): array {
    return $this->record($row);
  }

  /**
   * Loads the source selected by a canonical identity and version.
   */
  public function load(string $actor_id, string $version): array {
    $encoded = $this->database->select(self::TABLE, 'p')
      ->fields('p', ['source_data'])->condition('actor_id', $actor_id)->condition('version', $version)
      ->execute()->fetchField();
    if ($encoded === FALSE) {
      throw new \OutOfBoundsException('canonical_actor_version_not_found:' . $actor_id . ':' . $version);
    }
    return json_decode((string) $encoded, TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
