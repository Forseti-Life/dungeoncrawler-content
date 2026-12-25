<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;

/**
 * Deletes every directly campaign-scoped table row for a cutover deletion.
 */
final class CampaignDeletionService {

  public function __construct(private readonly Connection $database) {}

  /**
   * Deletes one campaign's rows from all installed tables carrying campaign_id.
   *
   * @param array<int,string> $excluded_tables
   *   Tables whose deletion is owned by a separate preservation flow.
   */
  public function deleteCampaignRows(int $campaign_id, array $excluded_tables = []): int {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('campaign_deletion_identity_invalid');
    }
    $this->deleteCombatEncounterChildren([$campaign_id]);
    $deleted = 0;
    foreach ($this->campaignScopedTables($excluded_tables) as $table) {
      $deleted += (int) $this->database->delete($table)
        ->condition('campaign_id', $campaign_id)
        ->execute();
    }
    return $deleted;
  }

  /**
   * Deletes rows for several campaigns using the same table authority.
   */
  public function deleteCampaignRowsBulk(array $campaign_ids, array $excluded_tables = []): int {
    $campaign_ids = array_values(array_unique(array_filter(array_map('intval', $campaign_ids), static fn(int $id): bool => $id > 0)));
    if ($campaign_ids === []) {
      return 0;
    }
    $this->deleteCombatEncounterChildren($campaign_ids);
    $deleted = 0;
    foreach ($this->campaignScopedTables($excluded_tables) as $table) {
      $deleted += (int) $this->database->delete($table)
        ->condition('campaign_id', $campaign_ids, 'IN')
        ->execute();
    }
    return $deleted;
  }

  /**
   * @return array<int,string>
   */
  private function campaignScopedTables(array $excluded_tables): array {
    $excluded = array_fill_keys($excluded_tables, TRUE);
    $schema = $this->database->schema();
    $installed = $schema->findTables('%');
    if ($installed === [] && $this->database instanceof SqliteConnection) {
      $installed = $this->database->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchCol();
    }
    $tables = [];
    foreach ($installed as $table) {
      if (isset($excluded[$table]) || !$schema->tableExists($table)
        || !$schema->fieldExists($table, 'campaign_id')) {
        continue;
      }
      $tables[] = $table;
    }
    sort($tables, SORT_STRING);
    return $tables;
  }

  private function deleteCombatEncounterChildren(array $campaign_ids): void {
    $schema = $this->database->schema();
    if (!$schema->tableExists('combat_encounters') || !$schema->fieldExists('combat_encounters', 'id')
      || !$schema->fieldExists('combat_encounters', 'campaign_id')) {
      return;
    }
    $encounter_ids = array_values(array_map('intval', $this->database->select('combat_encounters', 'e')
      ->fields('e', ['id'])
      ->condition('campaign_id', $campaign_ids, 'IN')
      ->execute()
      ->fetchCol()));
    if ($encounter_ids === []) {
      return;
    }
    foreach (['combat_participants', 'combat_conditions', 'combat_actions', 'combat_damage_log', 'combat_afflictions'] as $table) {
      if ($schema->tableExists($table) && $schema->fieldExists($table, 'encounter_id')) {
        $this->database->delete($table)->condition('encounter_id', $encounter_ids, 'IN')->execute();
      }
    }
  }

}
