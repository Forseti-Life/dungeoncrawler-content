<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Data access layer for combat encounters and participants.
 *
 * Storage-backed implementation outline; logic intentionally minimal.
 */
class CombatEncounterStore {

  protected Connection $database;

  public function __construct(Connection $database) {
    $this->database = $database;
  }

  /**
   * Create a new encounter and insert participants.
   *
   * @param int|null $campaign_id
   * @param string|null $room_id
   * @param array $participants
   *   Array of participant rows keyed by field names.
   *
   * @return int Encounter ID.
   */
  public function createEncounter(?int $campaign_id, ?string $room_id, array $participants, ?string $map_id = NULL): int {
    if ($participants === []) {
      throw new \InvalidArgumentException('Cannot create encounter without participants.');
    }
    $map_id = trim((string) $map_id);
    if ($map_id === '' && $campaign_id !== NULL && $room_id !== NULL && trim($room_id) !== '') {
      $map_id = $this->resolveAuthoritativeMapId($campaign_id, trim($room_id));
    }
    $map_id = $map_id !== '' ? $map_id : NULL;

    $txn = $this->database->startTransaction();
    $now = time();

    try {
      $encounter_id = (int) $this->database->insert('combat_encounters')
        ->fields([
          'campaign_id' => $campaign_id,
          'room_id' => $room_id,
          'map_id' => $map_id,
          'status' => 'active',
          'current_round' => 1,
          'turn_index' => 0,
          'created' => $now,
          'updated' => $now,
        ])
        ->execute();

      foreach ($participants as $participant) {
        $participant = $this->normalizeParticipantRow($participant);
        $placement = $this->resolveParticipantPlacement($encounter_id, $participant);
        $this->database->insert('combat_participants')
          ->fields([
            'encounter_id' => $encounter_id,
            'entity_id' => $participant['entity_id'] ?? ($participant['id'] ?? 0),
            'entity_ref' => $participant['entity_ref'] ?? NULL,
            'name' => $participant['name'] ?? 'Entity',
            'team' => $participant['team'] ?? NULL,
            'status' => $participant['status'] ?? 'active',
            'initiative' => (int) ($participant['initiative'] ?? 0),
            'initiative_roll' => $participant['initiative_roll'] ?? NULL,
            'ac' => $participant['ac'] ?? NULL,
            'hp' => $participant['hp'] ?? NULL,
            'max_hp' => $participant['max_hp'] ?? NULL,
            'actions_remaining' => $participant['actions_remaining'] ?? 3,
            'attacks_this_turn' => $participant['attacks_this_turn'] ?? 0,
            'reaction_available' => isset($participant['reaction_available']) ? (int) $participant['reaction_available'] : 1,
            'position_h3' => $placement['position_h3'] ?? NULL,
            'position_world_id' => $placement['position_world_id'] ?? NULL,
            'position_level_id' => $placement['position_level_id'] ?? NULL,
            'is_defeated' => !empty($participant['is_defeated']) ? 1 : 0,
            'created' => $now,
            'updated' => $now,
          ])
          ->execute();
      }

      return $encounter_id;
    }
    catch (\Throwable $e) {
      $txn->rollBack();
      throw $e;
    }
  }

  /**
   * Derive the authoritative campaign map identity that owns a room.
   */
  protected function resolveAuthoritativeMapId(int $campaign_id, string $room_id): ?string {
    $direct = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (is_string($direct) && trim($direct) !== '') {
      return trim($direct);
    }

    $maps = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->execute();
    foreach ($maps as $map) {
      $payload = json_decode((string) ($map->dungeon_data ?? ''), TRUE);
      if (!is_array($payload)) {
        continue;
      }
      $room_ids = is_array($payload['room_ids'] ?? NULL) ? $payload['room_ids'] : [];
      if (in_array($room_id, $room_ids, TRUE) || array_key_exists($room_id, $room_ids)) {
        $map_id = trim((string) ($map->dungeon_id ?? ''));
        if ($map_id !== '') {
          return $map_id;
        }
      }
    }
    return NULL;
  }

  /**
   * Insert or refresh a participant by encounter and entity identity.
   */
  public function upsertParticipant(int $encounter_id, array $participant): int {
    if ($encounter_id <= 0) {
      throw new \InvalidArgumentException('Encounter participant requires an encounter id.');
    }
    $participant = $this->normalizeParticipantRow($participant);
    $entity_id = trim((string) ($participant['entity_id'] ?? $participant['id'] ?? ''));
    if ($entity_id === '') {
      throw new \InvalidArgumentException('Encounter participant requires an entity id.');
    }
    $existing = $this->database->select('combat_participants', 'p')
      ->fields('p', ['id'])
      ->condition('encounter_id', $encounter_id)
      ->condition('entity_id', $entity_id)
      ->forUpdate()
      ->execute()
      ->fetchField();
    $now = time();
    $placement = $this->resolveParticipantPlacement($encounter_id, $participant);
    $fields = [
      'entity_ref' => $participant['entity_ref'] ?? NULL,
      'name' => $participant['name'] ?? 'Entity',
      'team' => $participant['team'] ?? NULL,
      'status' => $participant['status'] ?? 'active',
      'initiative' => (int) ($participant['initiative'] ?? 0),
      'initiative_roll' => $participant['initiative_roll'] ?? NULL,
      'ac' => $participant['ac'] ?? NULL,
      'hp' => $participant['hp'] ?? NULL,
      'max_hp' => $participant['max_hp'] ?? NULL,
      'actions_remaining' => $participant['actions_remaining'] ?? 3,
      'attacks_this_turn' => $participant['attacks_this_turn'] ?? 0,
      'reaction_available' => isset($participant['reaction_available']) ? (int) $participant['reaction_available'] : 1,
      'position_h3' => $placement['position_h3'] ?? NULL,
      'position_world_id' => $placement['position_world_id'] ?? NULL,
      'position_level_id' => $placement['position_level_id'] ?? NULL,
      'is_defeated' => !empty($participant['is_defeated']) ? 1 : 0,
      'updated' => $now,
    ];
    if ($existing !== FALSE) {
      $participant_id = (int) $existing;
      $this->database->update('combat_participants')
        ->fields($fields)
        ->condition('id', $participant_id)
        ->execute();
    }
    else {
      $participant_id = (int) $this->database->insert('combat_participants')
        ->fields($fields + [
          'encounter_id' => $encounter_id,
          'entity_id' => $entity_id,
          'created' => $now,
        ])
        ->execute();
    }
    $this->database->update('combat_encounters')
      ->fields(['updated' => $now])
      ->condition('id', $encounter_id)
      ->execute();
    return $participant_id;
  }

  /**
   * Load encounter with participants.
   *
   * @param int $encounter_id
   * @return array|null
   */
  public function loadEncounter(int $encounter_id): ?array {
    $encounter = $this->database->select('combat_encounters', 'e')
      ->fields('e')
      ->condition('id', $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$encounter) {
      return NULL;
    }

    $participants = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    usort($participants, function (array $a, array $b): int {
      $init_diff = (int) ($b['initiative'] ?? 0) - (int) ($a['initiative'] ?? 0);
      if ($init_diff !== 0) {
        return $init_diff;
      }
      $perc_diff = $this->resolvePerceptionModifier($b) - $this->resolvePerceptionModifier($a);
      if ($perc_diff !== 0) {
        return $perc_diff;
      }
      return (int) ($a['id'] ?? 0) - (int) ($b['id'] ?? 0);
    });

    foreach ($participants as &$participant) {
      $participant_id = (int) ($participant['id'] ?? 0);
      $participant['conditions'] = $participant_id > 0
        ? array_values($this->listActiveConditions($participant_id))
        : [];
    }
    unset($participant);

    $encounter['participants'] = $participants;
    $encounter['encounter_id'] = $encounter['id'];
    return $encounter;
  }

  /**
   * Update encounter core state (round/turn/status).
   *
   * @param int $encounter_id
   * @param array $fields
   * @return bool
   */
  public function updateEncounter(int $encounter_id, array $fields): bool {
    if (empty($fields)) {
      return TRUE;
    }

    $fields['updated'] = time();
    $count = $this->database->update('combat_encounters')
      ->fields($fields)
      ->condition('id', $encounter_id)
      ->execute();

    return $count > 0;
  }

  /**
   * Replace participants list (e.g., after initiative reorder).
   *
   * @param int $encounter_id
   * @param array $participants
   * @return bool
   */
  public function saveParticipants(int $encounter_id, array $participants): bool {
    $txn = $this->database->startTransaction();

    try {
      // Remove existing participants for this encounter.
      $this->database->delete('combat_participants')
        ->condition('encounter_id', $encounter_id)
        ->execute();

      $now = time();
      foreach ($participants as $participant) {
        $participant = $this->normalizeParticipantRow($participant);
        $placement = $this->resolveParticipantPlacement($encounter_id, $participant);
        $this->database->insert('combat_participants')
          ->fields([
            'encounter_id' => $encounter_id,
            'entity_id' => $participant['entity_id'] ?? ($participant['id'] ?? 0),
            'entity_ref' => $participant['entity_ref'] ?? NULL,
            'name' => $participant['name'] ?? 'Entity',
            'team' => $participant['team'] ?? NULL,
            'status' => $participant['status'] ?? 'active',
            'initiative' => (int) ($participant['initiative'] ?? 0),
            'initiative_roll' => $participant['initiative_roll'] ?? NULL,
            'ac' => $participant['ac'] ?? NULL,
            'hp' => $participant['hp'] ?? NULL,
            'max_hp' => $participant['max_hp'] ?? NULL,
            'actions_remaining' => $participant['actions_remaining'] ?? 3,
            'attacks_this_turn' => $participant['attacks_this_turn'] ?? 0,
            'reaction_available' => isset($participant['reaction_available']) ? (int) $participant['reaction_available'] : 1,
            'position_h3' => $placement['position_h3'] ?? NULL,
            'position_world_id' => $placement['position_world_id'] ?? NULL,
            'position_level_id' => $placement['position_level_id'] ?? NULL,
            'is_defeated' => !empty($participant['is_defeated']) ? 1 : 0,
            'created' => $now,
            'updated' => $now,
          ])
          ->execute();
      }

      // Bump encounter updated to signal a new version of state.
      $this->database->update('combat_encounters')
        ->fields([
          'updated' => time(),
        ])
        ->condition('id', $encounter_id)
        ->execute();

      return TRUE;
    }
    catch (\Throwable $e) {
      $txn->rollBack();
      throw $e;
    }
  }

  /**
   * Persist participant HP/defeated changes.
   *
   * @param int $participant_id
   * @param array $fields
   * @return bool
   */
  public function updateParticipant(int $participant_id, array $fields): bool {
    if (empty($fields)) {
      return TRUE;
    }
    if (array_key_exists('entity_ref', $fields)) {
      $fields['entity_ref'] = $this->normalizeEntityRef($fields['entity_ref']);
    }
    if (array_key_exists('position_h3', $fields)) {
      $participant = $this->database->select('combat_participants', 'p')
        ->fields('p')
        ->condition('id', $participant_id)
        ->range(0, 1)
        ->execute()->fetchAssoc();
      if (is_array($participant)) {
        $merged = array_merge($participant, $fields);
        $placement = $this->resolveParticipantPlacement((int) $participant['encounter_id'], $merged, $fields);
        foreach ($placement as $field => $value) {
          $fields[$field] = $value;
        }
      }
    }

    $fields['updated'] = time();
    $count = $this->database->update('combat_participants')
      ->fields($fields)
      ->condition('id', $participant_id)
      ->execute();

    return $count > 0;
  }

  /**
   * Normalize participant rows before persistence.
   */
  protected function normalizeParticipantRow(array $participant): array {
    if (array_key_exists('entity_ref', $participant)) {
      $participant['entity_ref'] = $this->normalizeEntityRef($participant['entity_ref']);
    }
    $participant['status'] = (string) ($participant['status'] ?? 'active');
    return $participant;
  }

  /**
   * Resolve presentation coordinates or H3 back to the canonical placement tuple.
   *
   * @return array{position_h3:string,position_world_id:string,position_level_id:int}
   */
  protected function resolveParticipantPlacement(int $encounter_id, array $participant, array $explicit = []): array {
    $h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
    if ($h3 === '') {
      return [];
    }

    $encounter = $this->database->select('combat_encounters', 'e')
      ->fields('e', ['campaign_id', 'room_id', 'map_id'])
      ->condition('id', $encounter_id)
      ->range(0, 1)
      ->execute()->fetchAssoc();
    $campaign_id = is_array($encounter) ? (int) ($encounter['campaign_id'] ?? 0) : 0;
    $map_id = is_array($encounter) ? trim((string) ($encounter['map_id'] ?? '')) : '';
    if ($campaign_id <= 0) {
      throw new \RuntimeException(sprintf('Combat participant %s requires a campaign-owned encounter.', (string) ($participant['entity_id'] ?? '')));
    }
    if ($map_id === '') {
      throw new \RuntimeException(sprintf('Combat participant %s requires an authoritative encounter map.', (string) ($participant['entity_id'] ?? '')));
    }

    $resolver = new NativeRoomPositionResolver($this->database);
    $explicit_world = trim((string) ($explicit['position_world_id'] ?? ''));
    $explicit_level = isset($explicit['position_level_id']) && is_numeric($explicit['position_level_id'])
      ? (int) $explicit['position_level_id']
      : NULL;
    if ($explicit_world !== '' && $explicit_level !== NULL) {
      $layer_dungeons = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('world_id', $explicit_world)
        ->condition('level_id', $explicit_level)
        ->execute()
        ->fetchCol();
      $layer_dungeons = array_values(array_unique(array_filter(array_map(
        static fn ($value): string => trim((string) $value),
        $layer_dungeons
      ))));
      if ($layer_dungeons === []) {
        throw new \RuntimeException(sprintf(
          'Combat participant %s layer %s/%d has no campaign map.',
          (string) ($participant['entity_id'] ?? ''),
          $explicit_world,
          $explicit_level
        ));
      }
      $layer_native = $resolver->findH3($campaign_id, $h3, $layer_dungeons);
      if (!is_array($layer_native)) {
        throw new \RuntimeException(sprintf(
          'Combat participant %s has no canonical H3 placement on layer %s/%d.',
          (string) ($participant['entity_id'] ?? ''),
          $explicit_world,
          $explicit_level
        ));
      }
      return [
        'position_h3' => strtolower(trim((string) ($layer_native['h3_index'] ?? $h3))),
        'position_world_id' => $explicit_world,
        'position_level_id' => $explicit_level,
      ];
    }

    $native = $resolver->findH3($campaign_id, $h3, [$map_id]);
    if (!is_array($native)) {
      throw new \RuntimeException(sprintf('Combat participant %s has no canonical H3 placement.', (string) ($participant['entity_id'] ?? '')));
    }

    $h3 = strtolower(trim((string) ($native['h3_index'] ?? '')));
    $dungeon_id = trim((string) ($native['dungeon_id'] ?? $map_id));
    $map = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 1)
      ->execute()->fetchAssoc();
    if (!is_array($map) || trim((string) ($map['world_id'] ?? '')) === '') {
      throw new \RuntimeException(sprintf('Combat participant %s H3 %s has no world/level projection.', (string) ($participant['entity_id'] ?? ''), $h3));
    }

    return [
      'position_h3' => $h3,
      'position_world_id' => (string) $map['world_id'],
      'position_level_id' => (int) $map['level_id'],
    ];
  }

  /**
   * Normalize entity_ref payloads to the stored string format.
   */
  protected function normalizeEntityRef($entity_ref): ?string {
    if ($entity_ref === NULL || $entity_ref === '') {
      return NULL;
    }
    if (is_array($entity_ref)) {
      return json_encode($entity_ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    if (is_object($entity_ref)) {
      return json_encode($entity_ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    return (string) $entity_ref;
  }

  /**
   * Resolve the stored perception modifier used for initiative tie-breaks.
   */
  protected function resolvePerceptionModifier(array $participant): int {
    $entity_ref = $participant['entity_ref'] ?? NULL;
    if (!is_string($entity_ref) || $entity_ref === '') {
      return 0;
    }

    $decoded = json_decode($entity_ref, TRUE);
    if (!is_array($decoded)) {
      return 0;
    }

    return (int) ($decoded['perception_modifier'] ?? 0);
  }

  /**
   * Insert a condition row.
   *
   * @param array $condition
   * @return int condition_id
   */
  public function addCondition(array $condition): int {
    $now = time();
    return (int) $this->database->insert('combat_conditions')
      ->fields([
        'participant_id' => $condition['participant_id'],
        'encounter_id' => $condition['encounter_id'],
        'condition_type' => $condition['condition_type'],
        'value' => $condition['value'] ?? NULL,
        'duration_type' => $condition['duration_type'] ?? NULL,
        'duration_remaining' => $condition['duration_remaining'] ?? NULL,
        'source' => $condition['source'] ?? NULL,
        'applied_at_round' => $condition['applied_at_round'] ?? 0,
        'removed_at_round' => $condition['removed_at_round'] ?? NULL,
        'created' => $now,
        'updated' => $now,
      ])
      ->execute();
  }

  /**
   * Remove/mark condition as ended.
   *
   * @param int $condition_id
   * @param int|null $removed_at_round
   * @return bool
   */
  public function removeCondition(int $condition_id, ?int $removed_at_round = NULL): bool {
    $count = $this->database->update('combat_conditions')
      ->fields([
        'removed_at_round' => $removed_at_round,
        'updated' => time(),
      ])
      ->condition('id', $condition_id)
      ->execute();

    return $count > 0;
  }

  /**
   * List active conditions for a participant.
   *
   * @param int $participant_id
   * @return array
   */
  public function listActiveConditions(int $participant_id): array {
    return $this->database->select('combat_conditions', 'c')
      ->fields('c')
      ->condition('participant_id', $participant_id)
      ->isNull('removed_at_round')
      ->execute()
      ->fetchAllAssoc('id', \PDO::FETCH_ASSOC) ?: [];
  }

  /**
   * Log an action entry.
   *
   * @param array $action_row
   * @return int action_id
   */
  public function logAction(array $action_row): int {
    $now = time();
    return (int) $this->database->insert('combat_actions')
      ->fields([
        'encounter_id' => $action_row['encounter_id'],
        'participant_id' => $action_row['participant_id'],
        'action_type' => $action_row['action_type'],
        'target_id' => $action_row['target_id'] ?? NULL,
        'payload' => $action_row['payload'] ?? NULL,
        'result' => $action_row['result'] ?? NULL,
        'created' => $now,
      ])
      ->execute();
  }

  /**
   * Log a damage event.
   *
   * @param array $damage_row
   * @return int damage_id
   */
  public function logDamage(array $damage_row): int {
    $now = time();
    return (int) $this->database->insert('combat_damage_log')
      ->fields([
        'encounter_id' => $damage_row['encounter_id'],
        'participant_id' => $damage_row['participant_id'],
        'amount' => $damage_row['amount'],
        'damage_type' => $damage_row['damage_type'] ?? NULL,
        'source' => $damage_row['source'] ?? NULL,
        'hp_before' => $damage_row['hp_before'] ?? NULL,
        'hp_after' => $damage_row['hp_after'] ?? NULL,
        'created' => $now,
      ])
      ->execute();
  }

}
