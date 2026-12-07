<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Writes campaign instances.
 */
final class CampaignInstanceStorage {

  public function __construct(
    private readonly Connection $database,
    private readonly string $table,
    private readonly ?string $timestampField = NULL,
  ) {}

  /**
   * Inserts a new instance.
   */
  public function insert(array $fields): void {
    $this->database->insert($this->table)->fields($fields)->execute();
  }

  /**
   * Updates a matching instance and reports whether its state changed.
   */
  public function update(array $identity, array $fields, array $conditions = []): ?array {
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select($this->table, 'i')->fields('i');
      foreach ($identity as $name => $value) {
        $query->condition($name, $value);
      }
      foreach ($conditions as $condition) {
        $query->condition(...$condition);
      }
      $row = $query->execute()->fetchAssoc();
      if ($row === FALSE) {
        return NULL;
      }
      $ignored = $this->timestampField === NULL ? [] : [$this->timestampField];
      if (!self::fieldsChangeRow($row, $fields, $ignored)) {
        return ['row' => $row, 'changed' => FALSE];
      }
      if ($this->timestampField !== NULL) {
        $fields[$this->timestampField] ??= time();
      }
      $update = $this->database->update($this->table)->fields($fields);
      foreach ($identity as $name => $value) {
        $update->condition($name, $value);
      }
      foreach ($conditions as $condition) {
        $update->condition(...$condition);
      }
      if ($update->execute() === 0) {
        return NULL;
      }
      return ['row' => array_replace($row, $fields), 'changed' => TRUE];
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Compares database scalar values without counting timestamp-only writes.
   */
  public static function fieldsChangeRow(array $row, array $fields, array $ignored = []): bool {
    foreach ($fields as $name => $value) {
      if (in_array($name, $ignored, TRUE)) {
        continue;
      }
      if (!array_key_exists($name, $row)) {
        throw new \InvalidArgumentException('campaign_instance_field_unknown:' . $name);
      }
      if ($value === NULL ? $row[$name] !== NULL : ($row[$name] === NULL || (string) $row[$name] !== (string) $value)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
