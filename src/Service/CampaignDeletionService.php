<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Deletes every directly campaign-scoped table row for a cutover deletion.
 */
final class CampaignDeletionService {

  private const CAMPAIGN_TABLES = [
    'combat_encounters',
    'dc_campaign_content_registry',
    'dc_campaign_loot_tables',
    'dc_campaign_encounter_templates',
    'dc_campaign_districts',
    'dc_campaign_maps',
    'dc_forest_cave_district_jobs',
    'dc_forest_cave_district_sources',
    'dc_forest_cave_population',
    'dc_campaign_runtime_state',
    'dc_campaign_actor_runtime_state',
    'dc_campaign_room_runtime_state',
    'dc_campaign_connection_runtime_state',
    'dc_campaign_connections',
    'dc_campaign_connection_states',
    'dc_campaign_members',
    'dc_campaign_discord',
    'dc_campaign_initialization_steps',
    'dc_campaign_characters',
    'dc_actor_history',
    'dc_actor_received_information',
    'dc_character_advancement',
    'dc_campaign_encounter_instances',
    'dc_campaign_district_states',
    'dc_campaign_item_instances',
    'dc_campaign_log',
    'dc_generated_image_links',
    'dungeoncrawler_content_image_prompt_cache',
    'dc_room_view_gallery',
    'dc_campaign_h3_projection_status',
    'dc_campaign_h3_projection_room_status',
    'dc_campaign_storylines',
    'dc_campaign_storyline_log',
    'dc_campaign_storyline_links',
    'dc_campaign_relationships',
    'dc_campaign_subject_registry',
    'dc_campaign_institution_backfill_review',
    'dc_campaign_quests',
    'dc_campaign_objective_refs',
    'dc_campaign_locations',
    'dc_campaign_quest_progress',
    'dc_campaign_quest_log',
    'dc_campaign_quest_rewards_claimed',
    'dc_campaign_quest_confirmations',
    'dc_campaign_settings',
    'dc_sessions',
    'dc_npc_sheet_generation_jobs',
    'dc_storyline_expansion_jobs',
    'dc_active_effects',
    'dc_effect_instances',
    'dc_room_turn_logs',
    'dc_aggression_events',
    'dc_aggression_state',
    'dc_disposition_events',
    'dc_disposition_state',
    'dc_relationship_attitude_events',
    'dc_relationship_attitude_state',
    'dc_stance_events',
    'dc_stance_state',
  ];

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
    $tables = [];
    foreach (self::CAMPAIGN_TABLES as $table) {
      $table = (string) $table;
      if (isset($excluded[$table]) || !$this->database->schema()->tableExists($table)
        || !$this->database->schema()->fieldExists($table, 'campaign_id')) {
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
