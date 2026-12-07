<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Stores canonical item sources by identity and version.
 */
final class CanonicalItemVersionStorage {

  private const FIELDS = ['name', 'level', 'rarity', 'tags', 'schema_data'];

  public function __construct(private readonly Connection $database) {}

  /**
   * Writes an item while preserving its prior and resulting source versions.
   */
  public function writeCurrent(string $item_id, callable $write): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $exists = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['content_id'])
        ->condition('content_type', 'item')
        ->condition('content_id', $item_id)
        ->forUpdate()->execute()->fetchField() !== FALSE;
      if ($exists) {
        $this->capture($item_id);
      }
      $result = $write();
      if ($exists || $result) {
        $this->synchronizeStoredIdentity($item_id);
        $this->capture($item_id);
      }
      return $result;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Completes missing item identity fields and rejects conflicting values.
   */
  public static function synchronizeIdentity(string $item_id, array $payload): array {
    if ($item_id === '' || trim($item_id) !== $item_id) {
      throw new \DomainException('canonical_item_identity_invalid:' . $item_id);
    }
    foreach (['content_id', 'item_id'] as $field) {
      if (array_key_exists($field, $payload) && $payload[$field] !== $item_id) {
        throw new \DomainException('canonical_item_identity_conflict:' . $item_id . ':' . $field);
      }
      $payload[$field] = $item_id;
    }
    return $payload;
  }

  /**
   * Ensures every current source has both IDs without changing other data.
   */
  public function synchronizeCurrentIdentities(): int {
    $transaction = $this->database->startTransaction();
    $updated = 0;
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['id', 'content_id', 'version', 'schema_data'])
        ->condition('content_type', 'item')
        ->orderBy('content_id')
        ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $id = (string) $row['content_id'];
        $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        if (!$payload instanceof \stdClass) {
          throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $id);
        }
        self::synchronizeIdentity($id, (array) $payload);
        if (property_exists($payload, 'content_id') && property_exists($payload, 'item_id')) {
          continue;
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/D', (string) $row['version'], $matches)) {
          throw new \DomainException('canonical_item_version_invalid:' . $id . ':' . $row['version']);
        }
        $version = $matches[1] . '.' . $matches[2] . '.' . ((int) ($matches[3] ?? 0) + 1);
        $this->writeCurrent($id, function () use ($row, $version): int {
          $changed = $this->database->update('dungeoncrawler_content_registry')
            ->fields(['version' => $version, 'updated' => time()])
            ->condition('id', $row['id'])
            ->condition('version', $row['version'])
            ->execute();
          if ($changed !== 1) {
            throw new \RuntimeException('canonical_item_version_conflict:' . $row['content_id']);
          }
          return $changed;
        });
        $updated++;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $updated;
  }

  /**
   * Removes item categories that exactly duplicate the current item type.
   */
  public function removeMatchingItemCategories(): int {
    $transaction = $this->database->startTransaction();
    $updated = 0;
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['id', 'content_id', 'version', 'schema_data'])
        ->condition('content_type', 'item')
        ->orderBy('content_id')
        ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $id = (string) $row['content_id'];
        $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        if (!$payload instanceof \stdClass) {
          throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $id);
        }
        if (!property_exists($payload, 'item_category')) {
          continue;
        }
        if (!is_string($payload->item_category)
          || $payload->item_category === ''
          || $payload->item_category !== ($payload->item_type ?? NULL)) {
          throw new \DomainException('canonical_item_category_conflict:' . $id);
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/D', (string) $row['version'], $matches)) {
          throw new \DomainException('canonical_item_version_invalid:' . $id . ':' . $row['version']);
        }
        $version = $matches[1] . '.' . $matches[2] . '.' . ((int) ($matches[3] ?? 0) + 1);
        unset($payload->item_category);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->writeCurrent($id, function () use ($row, $version, $encoded): int {
          $changed = $this->database->update('dungeoncrawler_content_registry')
            ->fields(['version' => $version, 'schema_data' => $encoded, 'updated' => time()])
            ->condition('id', $row['id'])
            ->condition('version', $row['version'])
            ->execute();
          if ($changed !== 1) {
            throw new \RuntimeException('canonical_item_version_conflict:' . $row['content_id']);
          }
          return $changed;
        });
        $updated++;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $updated;
  }

  /**
   * Fills missing types on quest-associated generated storyline items.
   */
  public function fillMissingStorylineQuestItemTypes(): int {
    $transaction = $this->database->startTransaction();
    $updated = 0;
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['id', 'content_id', 'version', 'schema_data'])
        ->condition('content_type', 'item')
        ->condition('source_file', 'storyline_generated')
        ->orderBy('content_id')
        ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $id = (string) $row['content_id'];
        $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        if (!$payload instanceof \stdClass) {
          throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $id);
        }
        if (property_exists($payload, 'item_type')) {
          continue;
        }
        if (!is_string($payload->quest_association ?? NULL) || trim($payload->quest_association) === '') {
          throw new \DomainException('canonical_storyline_item_type_unknown:' . $id);
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/D', (string) $row['version'], $matches)) {
          throw new \DomainException('canonical_item_version_invalid:' . $id . ':' . $row['version']);
        }
        $version = $matches[1] . '.' . $matches[2] . '.' . ((int) ($matches[3] ?? 0) + 1);
        $payload->item_type = 'quest_item';
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->writeCurrent($id, function () use ($row, $version, $encoded): int {
          $changed = $this->database->update('dungeoncrawler_content_registry')
            ->fields(['version' => $version, 'schema_data' => $encoded, 'updated' => time()])
            ->condition('id', $row['id'])
            ->condition('version', $row['version'])
            ->execute();
          if ($changed !== 1) {
            throw new \RuntimeException('canonical_item_version_conflict:' . $row['content_id']);
          }
          return $changed;
        });
        $updated++;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $updated;
  }

  /**
   * Sets the approved maximum level on the named storyline relic placeholders.
   */
  public function fillStorylineRelicLevels(): int {
    $ids = [];
    foreach (['catacomb-of-echoes', 'entry-dungeon', 'throne-of-ruin'] as $location) {
      foreach (['entrance', 'gauntlet', 'sanctum', 'lieutenant', 'boss'] as $role) {
        $ids[] = 'i-want-a-new-storyline-about-recovering-a-stolen-' . $location . '-' . $role . '-relic';
      }
    }

    $transaction = $this->database->startTransaction();
    $updated = 0;
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['id', 'content_id', 'level', 'version', 'schema_data'])
        ->condition('content_type', 'item')
        ->condition('source_file', 'storyline_generated')
        ->condition('content_id', $ids, 'IN')
        ->orderBy('content_id')
        ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $id = (string) $row['content_id'];
        $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        if (!$payload instanceof \stdClass) {
          throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $id);
        }
        if (property_exists($payload, 'level')) {
          continue;
        }
        if ($row['level'] !== NULL) {
          throw new \DomainException('canonical_item_level_conflict:' . $id);
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/D', (string) $row['version'], $matches)) {
          throw new \DomainException('canonical_item_version_invalid:' . $id . ':' . $row['version']);
        }
        $version = $matches[1] . '.' . $matches[2] . '.' . ((int) ($matches[3] ?? 0) + 1);
        $payload->level = 25;
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->writeCurrent($id, function () use ($row, $version, $encoded): int {
          $changed = $this->database->update('dungeoncrawler_content_registry')
            ->fields(['level' => 25, 'version' => $version, 'schema_data' => $encoded, 'updated' => time()])
            ->condition('id', $row['id'])
            ->condition('version', $row['version'])
            ->execute();
          if ($changed !== 1) {
            throw new \RuntimeException('canonical_item_version_conflict:' . $row['content_id']);
          }
          return $changed;
        });
        $updated++;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $updated;
  }

  /**
   * Normalizes known bundled armor and weapon statistic representations.
   */
  public function normalizeBundledEquipmentStats(): int {
    $files = [
      'breastplate' => 'items/breastplate.json',
      'chain_mail' => 'items/chain_mail.json',
      'chain_shirt' => 'items/chain_shirt.json',
      'hide_armor' => 'items/hide_armor.json',
      'leather' => 'items/leather_armor.json',
      'scale_mail' => 'items/scale_mail.json',
      'studded_leather_armor' => 'items/studded_leather_armor.json',
      'crossbow' => 'items/crossbow.json',
      'dagger' => 'items/dagger.json',
      'javelin' => 'items/javelin.json',
      'longbow' => 'items/longbow.json',
      'shortbow' => 'items/shortbow.json',
      'sling' => 'items/sling.json',
    ];
    $transaction = $this->database->startTransaction();
    $updated = 0;
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['id', 'content_id', 'source_file', 'version', 'schema_data'])
        ->condition('content_type', 'item')
        ->condition('content_id', array_keys($files), 'IN')
        ->orderBy('content_id')
        ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $id = (string) $row['content_id'];
        if ($row['source_file'] !== $files[$id]) {
          continue;
        }
        $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        if (!$payload instanceof \stdClass) {
          throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $id);
        }
        $changed = FALSE;
        $armor = $payload->armor_stats ?? NULL;
        if ($armor instanceof \stdClass && property_exists($armor, 'group')) {
          if (!is_string($armor->group) || $armor->group === ''
            || (property_exists($armor, 'armor_group') && $armor->armor_group !== $armor->group)) {
            throw new \DomainException('canonical_armor_group_conflict:' . $id);
          }
          $armor->armor_group = $armor->group;
          unset($armor->group);
          $changed = TRUE;
        }
        $weapon = $payload->weapon_stats ?? NULL;
        if ($weapon instanceof \stdClass) {
          if (is_string($weapon->range ?? NULL)) {
            if (!preg_match('/^([0-9]+) ft\.$/D', $weapon->range, $matches)) {
              throw new \DomainException('canonical_weapon_range_invalid:' . $id);
            }
            $weapon->range = (int) $matches[1];
            $changed = TRUE;
          }
          if (is_string($weapon->reload ?? NULL)) {
            if (!preg_match('/^[0-9]+$/D', $weapon->reload)) {
              throw new \DomainException('canonical_weapon_reload_invalid:' . $id);
            }
            $weapon->reload = (int) $weapon->reload;
            $changed = TRUE;
          }
        }
        if (!$changed) {
          continue;
        }
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/D', (string) $row['version'], $matches)) {
          throw new \DomainException('canonical_item_version_invalid:' . $id . ':' . $row['version']);
        }
        $version = $matches[1] . '.' . $matches[2] . '.' . ((int) ($matches[3] ?? 0) + 1);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->writeCurrent($id, function () use ($row, $version, $encoded): int {
          $changed = $this->database->update('dungeoncrawler_content_registry')
            ->fields(['version' => $version, 'schema_data' => $encoded, 'updated' => time()])
            ->condition('id', $row['id'])
            ->condition('version', $row['version'])
            ->execute();
          if ($changed !== 1) {
            throw new \RuntimeException('canonical_item_version_conflict:' . $row['content_id']);
          }
          return $changed;
        });
        $updated++;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $updated;
  }

  /**
   * Moves known bundled shield mechanics out of legacy armor statistics.
   */
  public function normalizeBundledShields(): int {
    $files = [
      'buckler' => 'items/buckler.json',
      'steel_shield' => 'items/steel_shield.json',
    ];
    $transaction = $this->database->startTransaction();
    $updated = 0;
    try {
      $rows = $this->database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r', ['id', 'content_id', 'source_file', 'version', 'schema_data'])
        ->condition('content_type', 'item')
        ->condition('content_id', array_keys($files), 'IN')
        ->orderBy('content_id')
        ->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        $id = (string) $row['content_id'];
        if ($row['source_file'] !== $files[$id]) {
          continue;
        }
        $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        if (!$payload instanceof \stdClass) {
          throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $id);
        }
        if (($payload->item_type ?? NULL) === 'shield') {
          continue;
        }
        $armor = $payload->armor_stats ?? NULL;
        if (($payload->item_type ?? NULL) !== 'armor'
          || !$armor instanceof \stdClass
          || ($armor->category ?? NULL) !== 'shield'
          || ($armor->group ?? NULL) !== 'shield'
          || property_exists($armor, 'armor_group')
          || property_exists($payload, 'shield_stats')) {
          throw new \DomainException('canonical_shield_source_conflict:' . $id);
        }
        $shield = new \stdClass();
        foreach (['ac_bonus', 'hardness', 'hp', 'bt', 'speed_penalty'] as $field) {
          if (!property_exists($armor, $field)) {
            throw new \DomainException('canonical_shield_stat_missing:' . $id . ':' . $field);
          }
          $shield->{$field} = $armor->{$field};
          unset($armor->{$field});
        }
        $armor->armor_group = $armor->group;
        unset($armor->group);
        $payload->item_type = 'shield';
        $payload->shield_stats = $shield;
        if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/D', (string) $row['version'], $matches)) {
          throw new \DomainException('canonical_item_version_invalid:' . $id . ':' . $row['version']);
        }
        $version = $matches[1] . '.' . $matches[2] . '.' . ((int) ($matches[3] ?? 0) + 1);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->writeCurrent($id, function () use ($row, $version, $encoded): int {
          $changed = $this->database->update('dungeoncrawler_content_registry')
            ->fields(['version' => $version, 'schema_data' => $encoded, 'updated' => time()])
            ->condition('id', $row['id'])
            ->condition('version', $row['version'])
            ->execute();
          if ($changed !== 1) {
            throw new \RuntimeException('canonical_item_version_conflict:' . $row['content_id']);
          }
          return $changed;
        });
        $updated++;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $updated;
  }

  /**
   * Enforces the same identity for all versioned canonical item writes.
   */
  private function synchronizeStoredIdentity(string $item_id): void {
    $row = $this->currentSource($item_id, TRUE);
    $payload = json_decode((string) $row['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    if (!$payload instanceof \stdClass) {
      throw new \UnexpectedValueException('canonical_item_payload_invalid:' . $item_id);
    }
    if (property_exists($payload, 'item_category')) {
      throw new \DomainException('canonical_item_category_unsupported:' . $item_id);
    }
    self::synchronizeIdentity($item_id, (array) $payload);
    if (property_exists($payload, 'content_id') && property_exists($payload, 'item_id')) {
      return;
    }
    $payload->content_id = $item_id;
    $payload->item_id = $item_id;
    $this->database->update('dungeoncrawler_content_registry')
      ->fields(['schema_data' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
      ->condition('content_type', 'item')
      ->condition('content_id', $item_id)
      ->execute();
  }

  /**
   * Captures the current item within its caller's transaction.
   */
  public function capture(string $item_id): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('canonical_item_version_transaction_required');
    }
    $row = $this->currentSource($item_id, TRUE);
    $version = $row['version'];
    $source = array_intersect_key($row, array_flip(self::FIELDS));
    $encoded = json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $existing = $this->database->select('dc_canonical_item_publications', 'p')
      ->fields('p', ['source_data'])->condition('item_id', $item_id)->condition('version', $version)
      ->execute()->fetchField();
    if ($existing === FALSE) {
      $this->database->insert('dc_canonical_item_publications')->fields([
        'item_id' => $item_id,
        'version' => $version,
        'source_data' => $encoded,
      ])->execute();
    }
    else {
      $previous = json_decode((string) $existing, FALSE, 512, JSON_THROW_ON_ERROR);
      $current = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
      foreach (['tags', 'schema_data'] as $field) {
        if (is_string($previous->{$field} ?? NULL)) {
          $previous->{$field} = json_decode($previous->{$field}, FALSE, 512, JSON_THROW_ON_ERROR);
        }
        if (is_string($current->{$field} ?? NULL)) {
          $current->{$field} = json_decode($current->{$field}, FALSE, 512, JSON_THROW_ON_ERROR);
        }
      }
      if ($previous != $current) {
        throw new \DomainException('canonical_item_version_conflict:' . $item_id . ':' . $version);
      }
    }
    return ['item_id' => $item_id, 'version' => $version];
  }

  /**
   * Describes the current item version without changing storage.
   */
  public function describe(string $item_id): array {
    $row = $this->currentSource($item_id, FALSE);
    return ['item_id' => $item_id, 'version' => $row['version']];
  }

  /**
   * Loads the publication selected by the canonical item's current identity.
   */
  public function loadCurrent(string $item_id): array {
    $current = $this->describe($item_id);
    return ['version' => $current['version']] + $this->load($item_id, $current['version']);
  }

  private function currentSource(string $item_id, bool $lock): array {
    $query = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r')
      ->condition('content_type', 'item')
      ->condition('content_id', $item_id);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    if (!$row || $row['content_id'] !== $item_id) {
      throw new \OutOfBoundsException('canonical_item_source_missing:' . $item_id);
    }
    if (!is_string($row['version'] ?? NULL) || $row['version'] === '') {
      throw new \UnexpectedValueException('canonical_item_version_source_invalid:' . $item_id);
    }
    return $row;
  }

  /**
   * Loads the exact source identified by item and version.
   */
  public function load(string $item_id, string $version): array {
    $encoded = $this->database->select('dc_canonical_item_publications', 'p')
      ->fields('p', ['source_data'])->condition('item_id', $item_id)->condition('version', $version)
      ->execute()->fetchField();
    if ($encoded === FALSE) {
      throw new \OutOfBoundsException('canonical_item_version_not_found:' . $item_id . ':' . $version);
    }
    return json_decode((string) $encoded, TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
