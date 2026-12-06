<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Writes campaign quests and their scoped progress under one instance revision.
 */
final class CampaignQuestStorage {

  /**
   * Shared campaign instance revision writer.
   */
  private readonly CampaignInstanceRevisionStorage $instances;

  public function __construct(private readonly Connection $database) {
    $this->instances = new CampaignInstanceRevisionStorage($database, 'dc_campaign_quests');
  }

  /**
   * Inserts a quest without changing its canonical source version.
   */
  public function insertQuest(array $fields): void {
    $this->instances->insert($fields);
  }

  /**
   * Updates a quest when it matches the optional transition conditions.
   */
  public function updateQuest(int $campaign_id, string $quest_id, array $fields, array $conditions = []): bool {
    $result = $this->instances->update(['campaign_id' => $campaign_id, 'quest_id' => $quest_id], $fields, FALSE, $conditions);
    return $result !== NULL && $result['changed'];
  }

  /**
   * Inserts scoped progress and advances the owning quest revision.
   */
  public function insertProgress(array $fields): void {
    $transaction = $this->database->startTransaction();
    try {
      $identity = ['campaign_id' => $fields['campaign_id'], 'quest_id' => $fields['quest_id']];
      $this->lockQuest($identity);
      $this->database->insert('dc_campaign_quest_progress')->fields($fields)->execute();
      $this->instances->update($identity, [], TRUE);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Updates matching progress scopes and advances the owning quest once.
   */
  public function updateProgress(int $campaign_id, string $quest_id, array $fields, array $conditions = []): int {
    $transaction = $this->database->startTransaction();
    try {
      $identity = ['campaign_id' => $campaign_id, 'quest_id' => $quest_id];
      $this->lockQuest($identity);
      $query = $this->database->select('dc_campaign_quest_progress', 'p')->fields('p');
      foreach ($identity as $name => $value) {
        $query->condition($name, $value);
      }
      foreach ($conditions as $condition) {
        $query->condition(...$condition);
      }
      $rows = $query->forUpdate()->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $changed = 0;
      foreach ($rows as $row) {
        $state_changed = CampaignInstanceRevisionStorage::fieldsChangeRow($row, $fields, ['last_updated']);
        if (!$state_changed && !CampaignInstanceRevisionStorage::fieldsChangeRow($row, $fields)) {
          continue;
        }
        $this->database->update('dc_campaign_quest_progress')->fields($fields)
          ->condition('id', $row['id'])->condition('campaign_id', $campaign_id)->condition('quest_id', $quest_id)
          ->execute();
        if ($state_changed) {
          $changed++;
        }
      }
      if ($changed > 0) {
        $this->instances->update($identity, [], TRUE);
      }
      return $changed;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Locks the owning instance before touching its progress rows.
   */
  private function lockQuest(array $identity): void {
    if ($this->instances->update($identity, []) === NULL) {
      throw new \OutOfBoundsException(sprintf('campaign_quest_not_found:%d:%s', $identity['campaign_id'], $identity['quest_id']));
    }
  }

}
