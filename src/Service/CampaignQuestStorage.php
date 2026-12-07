<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Writes campaign quests and their scoped progress.
 */
final class CampaignQuestStorage {

  /**
   * Shared campaign instance writer.
   */
  private readonly CampaignInstanceStorage $instances;

  public function __construct(private readonly Connection $database) {
    $this->instances = new CampaignInstanceStorage($database, 'dc_campaign_quests');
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
    $result = $this->instances->update(['campaign_id' => $campaign_id, 'quest_id' => $quest_id], $fields, $conditions);
    return $result !== NULL && $result['changed'];
  }

  /**
   * Inserts scoped progress for an existing quest.
   */
  public function insertProgress(array $fields): void {
    $transaction = $this->database->startTransaction();
    try {
      $identity = ['campaign_id' => $fields['campaign_id'], 'quest_id' => $fields['quest_id']];
      $this->requireQuest($identity);
      $this->database->insert('dc_campaign_quest_progress')->fields($fields)->execute();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Updates matching progress scopes.
   */
  public function updateProgress(int $campaign_id, string $quest_id, array $fields, array $conditions = []): int {
    $transaction = $this->database->startTransaction();
    try {
      $identity = ['campaign_id' => $campaign_id, 'quest_id' => $quest_id];
      $this->requireQuest($identity);
      $query = $this->database->select('dc_campaign_quest_progress', 'p')->fields('p');
      foreach ($identity as $name => $value) {
        $query->condition($name, $value);
      }
      foreach ($conditions as $condition) {
        $query->condition(...$condition);
      }
      $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $changed = 0;
      foreach ($rows as $row) {
        $state_changed = CampaignInstanceStorage::fieldsChangeRow($row, $fields, ['last_updated']);
        if (!$state_changed && !CampaignInstanceStorage::fieldsChangeRow($row, $fields)) {
          continue;
        }
        $this->database->update('dc_campaign_quest_progress')->fields($fields)
          ->condition('id', $row['id'])->condition('campaign_id', $campaign_id)->condition('quest_id', $quest_id)
          ->execute();
        if ($state_changed) {
          $changed++;
        }
      }
      return $changed;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Requires the owning instance before touching its progress rows.
   */
  private function requireQuest(array $identity): void {
    if ($this->instances->update($identity, []) === NULL) {
      throw new \OutOfBoundsException(sprintf('campaign_quest_not_found:%d:%s', $identity['campaign_id'], $identity['quest_id']));
    }
  }

}
