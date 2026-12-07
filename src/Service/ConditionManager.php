<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Condition Manager service - Manage combat conditions and effects.
 *
 * @see /docs/dungeoncrawler/issues/combat-engine-service.md (ConditionManager)
 * @see /docs/dungeoncrawler/issues/combat-database-schema.md (combat_conditions)
 */
class ConditionManager {

  protected $database;
  protected $numberGeneration;
  protected ?HPManager $hpManager;

  /**
   * Full PF2E condition catalog.
   *
   * Keys: condition slug. Values:
   *   - is_valued: bool — condition has a numeric severity value (e.g. frightened 2)
   *   - max_value: int — highest allowed value (0 for non-valued)
   *   - end_trigger: string — when the condition is removed/reduced
   *       'end_of_turn' = auto-decrements each end-of-turn via tickConditions()
   *       'save'        = removed on a successful save
   *       'action'      = removed by spending an action (e.g. Stand up)
   *       'rest'        = removed only on rest/sleep
   *       'recovery'    = special rule (dying recovery check)
   *       'persistent'  = persists until explicitly removed
   *   - effects: key-value of effect type → base modifier (value multiplied for valued conditions)
   */
  const CONDITIONS = [
    'blinded'      => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => ['flat_check_attacks' => TRUE]],
    'clumsy'       => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'end_of_turn', 'effects' => ['dex_checks' => -1, 'ac' => -1]],
    'concealed'    => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'confused'     => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'end_of_turn', 'effects' => []],
    'controlled'   => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => []],
    'dazzled'      => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => []],
    'deafened'     => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => []],
    'doomed'       => ['is_valued' => TRUE,  'max_value' => 3, 'end_trigger' => 'persistent',  'effects' => []],
    'drained'      => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'rest',        'effects' => ['max_hp_per_level' => -1]],
    'dying'        => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'recovery',    'effects' => ['cannot_act' => TRUE]],
    'encumbered'   => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'enfeebled'    => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'end_of_turn', 'effects' => ['str_checks' => -1, 'melee_attack' => -1]],
    'fascinated'   => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => []],
    'fatigued'     => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'rest',        'effects' => ['ac' => -1, 'saves' => -1]],
    'flat_footed'  => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => ['ac' => -2]],
    'fleeing'      => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'end_of_turn', 'effects' => []],
    'frightened'   => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'end_of_turn', 'effects' => ['checks' => -1, 'dcs' => -1]],
    'grabbed'      => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'action',      'effects' => ['cannot_move' => TRUE, 'flat_footed' => TRUE]],
    'hidden'       => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'immobilized'  => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => ['cannot_move' => TRUE]],
    'invisible'    => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'observed'     => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'paralyzed'    => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => ['cannot_act' => TRUE, 'flat_footed' => TRUE]],
    'petrified'    => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => ['cannot_act' => TRUE]],
    'persistent_damage' => ['is_valued' => TRUE, 'max_value' => 100, 'end_trigger' => 'save', 'effects' => []],
    'prone'        => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'action',      'effects' => ['ac' => -2, 'attack' => -2]],
    'quickened'    => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'end_of_turn', 'effects' => ['extra_action' => 1]],
    'adapt_self'   => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'duration',    'effects' => ['ignore_matching_environment' => TRUE]],
    'restrained'   => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'action',      'effects' => ['cannot_move' => TRUE, 'flat_footed' => TRUE]],
    'agitate'      => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'end_of_turn', 'effects' => ['requires_movement' => TRUE]],
    'sickened'     => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'save',        'effects' => ['checks' => -1, 'dcs' => -1]],
    'slowed'       => ['is_valued' => TRUE,  'max_value' => 3, 'end_trigger' => 'end_of_turn', 'effects' => []],
    'stunned'      => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'end_of_turn', 'effects' => []],
    'stupefied'    => ['is_valued' => TRUE,  'max_value' => 4, 'end_trigger' => 'end_of_turn', 'effects' => ['spell_dc' => -1, 'spell_attack' => -1]],
    // REQ 2168: unconscious applies −4 status penalty to AC, Perception, Reflex saves.
    'unconscious'  => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'save',        'effects' => ['cannot_act' => TRUE, 'flat_footed' => TRUE, 'blinded' => TRUE, 'status_penalty' => ['ac' => -4, 'perception' => -4, 'reflex_save' => -4]]],
    'undetected'   => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'unnoticed'    => ['is_valued' => FALSE, 'max_value' => 0, 'end_trigger' => 'persistent',  'effects' => []],
    'wounded'      => ['is_valued' => TRUE,  'max_value' => 3, 'end_trigger' => 'persistent',  'effects' => []],
  ];

  /**
   * Buffered condition-change descriptors awaiting drain into game events.
   *
   * ConditionManager has no access to $game_state/$dungeon_data (it operates
   * purely on participant_id/encounter_id), so it cannot log events itself.
   * Instead every real condition state change (add / value change / remove)
   * is queued here and later drained by GameEventLogger::logEvents() (which
   * holds an optional reference to this service) so that condition changes
   * are always logged to the action log/chat, regardless of which of the
   * ~40 call sites across the codebase triggered them.
   *
   * @see GameEventLogger::logEvents()
   * @see drainPendingConditionEvents()
   */
  protected array $pendingConditionEvents = [];

  public function __construct(Connection $database, NumberGenerationService $number_generation = NULL, ?HPManager $hp_manager = NULL) {
    $this->database = $database;
    $this->numberGeneration = $number_generation;
    $this->hpManager = $hp_manager;
  }

  /**
   * Resolve a participant's entity_id/display name for condition-event logging.
   *
   * @return array{entity_id: string, name: string}
   */
  protected function resolveParticipantDisplay(int $participant_id): array {
    if ($participant_id <= 0) {
      return ['entity_id' => '', 'name' => ''];
    }
    try {
      $row = $this->database->select('combat_participants', 'p')
        ->fields('p', ['entity_id', 'name'])
        ->condition('id', $participant_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
    }
    catch (\Throwable $e) {
      return ['entity_id' => '', 'name' => ''];
    }
    if (!is_array($row)) {
      return ['entity_id' => '', 'name' => ''];
    }
    return [
      'entity_id' => (string) ($row['entity_id'] ?? ''),
      'name' => trim((string) ($row['name'] ?? '')) !== '' ? (string) $row['name'] : (string) ($row['entity_id'] ?? 'Unknown'),
    ];
  }

  /**
   * Queue a condition-change descriptor to be drained into a game event.
   *
   * @param string $action
   *   One of: 'applied', 'updated', 'removed'.
   */
  protected function queueConditionEvent(
    string $action,
    int $participant_id,
    string $condition_type,
    ?int $value,
    $source,
    ?int $encounter_id
  ): void {
    $display = $this->resolveParticipantDisplay($participant_id);
    if ($display['entity_id'] === '') {
      // Nothing sensible to log without a resolvable actor — skip silently
      // rather than emit an event with no actor reference.
      return;
    }
    $this->pendingConditionEvents[] = [
      'action' => $action,
      'participant_id' => $participant_id,
      'entity_id' => $display['entity_id'],
      'name' => $display['name'],
      'condition_type' => $condition_type,
      'value' => $value,
      'source' => is_string($source) ? $source : json_encode($source),
      'encounter_id' => $encounter_id,
    ];
  }

  /**
   * Drain and clear all buffered condition-change events, converting each
   * into a GameEventLogger-compatible event array.
   *
   * @return array<int, array<string, mixed>>
   */
  public function drainPendingConditionEvents(): array {
    if ($this->pendingConditionEvents === []) {
      return [];
    }
    $pending = $this->pendingConditionEvents;
    $this->pendingConditionEvents = [];

    $events = [];
    foreach ($pending as $item) {
      $condition_label = str_replace('_', ' ', (string) $item['condition_type']);
      $value = $item['value'];
      $name = $item['name'] !== '' ? $item['name'] : $item['entity_id'];
      switch ($item['action']) {
        case 'removed':
          $narration = sprintf('%s is no longer %s.', $name, $condition_label);
          break;

        case 'updated':
          $narration = $value !== NULL
            ? sprintf('%s\'s %s increases to %d.', $name, $condition_label, $value)
            : sprintf('%s\'s %s is refreshed.', $name, $condition_label);
          break;

        case 'applied':
        default:
          $narration = $value !== NULL
            ? sprintf('%s becomes %s %d.', $name, $condition_label, $value)
            : sprintf('%s becomes %s.', $name, $condition_label);
          break;
      }

      $events[] = GameEventLogger::buildEvent(
        $item['action'] === 'removed' ? 'condition_removed' : 'condition_applied',
        'encounter',
        $item['entity_id'],
        [
          'condition_type' => $item['condition_type'],
          'value' => $item['value'],
          'change_type' => $item['action'],
          'source' => $item['source'],
          'encounter_id' => $item['encounter_id'],
          'participant_id' => $item['participant_id'],
        ],
        $narration,
        $item['entity_id']
      );
    }

    return $events;
  }

  /**
   * Apply condition to participant.
   *
   * Validates the condition type against the catalog.
   * For valued conditions already present: updates value (capped at max_value).
   * For non-valued conditions already present: no-op (idempotent).
   *
   * @return int|false Condition row ID on insert/update, FALSE on no-op, or throws on unknown type.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#applycondition
   */
  public function applyCondition($participant_id, $condition_type, $value, $duration, $source, $encounter_id) {
    $catalog_key = str_starts_with((string) $condition_type, 'persistent_damage_')
      ? 'persistent_damage'
      : $condition_type;
    if (!array_key_exists($catalog_key, self::CONDITIONS)) {
      throw new \InvalidArgumentException("Unknown condition type: '{$condition_type}'. Must be one of: " . implode(', ', array_keys(self::CONDITIONS)));
    }

    $catalog = self::CONDITIONS[$catalog_key];
    if ($condition_type === 'frightened') {
      $participant = $this->database->select('combat_participants', 'p')
        ->fields('p', ['entity_ref'])
        ->condition('id', (int) $participant_id)
        ->execute()
        ->fetchAssoc();
      $entity_ref = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
      $entity_ref = is_array($entity_ref) ? $entity_ref : [];
      $aura = $entity_ref['features']['featEffects']['feat_overrides']['aura-of-courage'] ?? NULL;
      if (is_array($aura)) {
        $value = max(0, (int) $value - (int) (
          $aura['self_value_reduction_on_gain'] ?? 0
        ));
        if ($value === 0) {
          return FALSE;
        }
      }
    }
    $now = time();
    [$duration_type, $duration_remaining] = $this->normalizeDuration($duration);
    $applied_at_round = $this->getCurrentRound($encounter_id);

    // Check for an existing active row.
    $existing = $this->database->select('combat_conditions', 'c')
      ->fields('c', ['id', 'value'])
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->condition('condition_type', $condition_type)
      ->isNull('removed_at_round')
      ->execute()
      ->fetchObject();

    if ($existing) {
      if (!$catalog['is_valued']) {
        // Non-valued: idempotent — already applied, do nothing.
        return FALSE;
      }
      // Valued: update to the higher value, capped at max.
      $new_value = min((int) $catalog['max_value'], (int) $existing->value + (int) $value);
      $this->database->update('combat_conditions')
        ->fields(['value' => $new_value, 'updated' => $now])
        ->condition('id', $existing->id)
        ->execute();
      if ($new_value !== (int) $existing->value) {
        $this->queueConditionEvent('updated', (int) $participant_id, $condition_type, $new_value, $source, $encounter_id !== NULL ? (int) $encounter_id : NULL);
      }
      return (int) $existing->id;
    }

    $insert_value = $catalog['is_valued']
      ? min((int) $catalog['max_value'], max(1, (int) $value))
      : NULL;

    $condition_id = (int) $this->database->insert('combat_conditions')
      ->fields([
        'participant_id'   => $participant_id,
        'encounter_id'     => $encounter_id,
        'condition_type'   => $condition_type,
        'value'            => $insert_value,
        'duration_type'    => $duration_type,
        'duration_remaining' => $duration_remaining,
        'source'           => is_string($source) ? $source : json_encode($source),
        'applied_at_round' => $applied_at_round,
        'removed_at_round' => NULL,
        'created'          => $now,
        'updated'          => $now,
      ])
      ->execute();
    $this->queueConditionEvent('applied', (int) $participant_id, $condition_type, $insert_value, $source, $encounter_id !== NULL ? (int) $encounter_id : NULL);
    return $condition_id;
  }

  /**
   * Set a valued condition to an exact value (non-additive).
   *
   * Creates the condition row if no active row exists.
   *
   * @return int|false
   *   Condition row ID on insert/update, FALSE if non-valued already present.
   */
  public function setConditionValueExact($participant_id, $condition_type, $value, $duration, $source, $encounter_id) {
    if (!array_key_exists($condition_type, self::CONDITIONS)) {
      throw new \InvalidArgumentException("Unknown condition type: '{$condition_type}'. Must be one of: " . implode(', ', array_keys(self::CONDITIONS)));
    }

    $catalog = self::CONDITIONS[$condition_type];
    $now = time();
    [$duration_type, $duration_remaining] = $this->normalizeDuration($duration);
    $applied_at_round = $this->getCurrentRound($encounter_id);

    $existing = $this->database->select('combat_conditions', 'c')
      ->fields('c', ['id', 'value'])
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->condition('condition_type', $condition_type)
      ->isNull('removed_at_round')
      ->execute()
      ->fetchObject();

    if (!$catalog['is_valued']) {
      if ($existing) {
        return FALSE;
      }
      $condition_id = (int) $this->database->insert('combat_conditions')
        ->fields([
          'participant_id'   => $participant_id,
          'encounter_id'     => $encounter_id,
          'condition_type'   => $condition_type,
          'value'            => NULL,
          'duration_type'    => $duration_type,
          'duration_remaining' => $duration_remaining,
          'source'           => is_string($source) ? $source : json_encode($source),
          'applied_at_round' => $applied_at_round,
          'removed_at_round' => NULL,
          'created'          => $now,
          'updated'          => $now,
        ])
        ->execute();
      $this->queueConditionEvent('applied', (int) $participant_id, $condition_type, NULL, $source, $encounter_id !== NULL ? (int) $encounter_id : NULL);
      return $condition_id;
    }

    $exact_value = min((int) $catalog['max_value'], max(1, (int) $value));
    if ($existing) {
      $this->database->update('combat_conditions')
        ->fields(['value' => $exact_value, 'updated' => $now])
        ->condition('id', $existing->id)
        ->execute();
      if ($exact_value !== (int) $existing->value) {
        $this->queueConditionEvent('updated', (int) $participant_id, $condition_type, $exact_value, $source, $encounter_id !== NULL ? (int) $encounter_id : NULL);
      }
      return (int) $existing->id;
    }

    $condition_id = (int) $this->database->insert('combat_conditions')
      ->fields([
        'participant_id'   => $participant_id,
        'encounter_id'     => $encounter_id,
        'condition_type'   => $condition_type,
        'value'            => $exact_value,
        'duration_type'    => $duration_type,
        'duration_remaining' => $duration_remaining,
        'source'           => is_string($source) ? $source : json_encode($source),
        'applied_at_round' => $applied_at_round,
        'removed_at_round' => NULL,
        'created'          => $now,
        'updated'          => $now,
      ])
      ->execute();
    $this->queueConditionEvent('applied', (int) $participant_id, $condition_type, $exact_value, $source, $encounter_id !== NULL ? (int) $encounter_id : NULL);
    return $condition_id;
  }

  /**
   * Remove condition (soft delete — sets removed_at_round).
   * Returns FALSE (no-op) if the condition does not exist on this participant.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#removecondition
   */
  public function removeCondition($participant_id, $condition_id, $encounter_id) {
    $now = time();
    $removed_at_round = $this->getCurrentRound($encounter_id);

    $condition_row = $this->database->select('combat_conditions', 'c')
      ->fields('c', ['condition_type', 'value', 'source'])
      ->condition('id', $condition_id)
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->isNull('removed_at_round')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    $count = $this->database->update('combat_conditions')
      ->fields([
        'removed_at_round' => $removed_at_round,
        'updated' => $now,
      ])
      ->condition('id', $condition_id)
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->isNull('removed_at_round')
      ->execute();

    if ($count > 0 && is_array($condition_row)) {
      $this->queueConditionEvent(
        'removed',
        (int) $participant_id,
        (string) $condition_row['condition_type'],
        isset($condition_row['value']) ? (int) $condition_row['value'] : NULL,
        $condition_row['source'] ?? 'condition_removed',
        $encounter_id !== NULL ? (int) $encounter_id : NULL
      );
      $this->removeLinkedConditions(
        (int) $participant_id,
        (int) $encounter_id,
        $condition_row['source'] ?? ''
      );
    }

    return $count > 0;
  }

  private function removeLinkedConditions(
    int $participant_id,
    int $encounter_id,
    mixed $encoded_source
  ): void {
    if (!is_string($encoded_source) || $encoded_source === '') {
      return;
    }
    $source = json_decode($encoded_source, TRUE);
    if (!is_array($source)) {
      return;
    }
    $group = trim((string) (
      $source['condition_link_group'] ?? ''
    ));
    $condition_types = array_values(array_filter(array_map(
      'strtolower',
      array_map(
        'strval',
        (array) ($source['ends_linked_conditions'] ?? [])
      )
    )));
    if ($group === '' || $condition_types === []) {
      return;
    }
    foreach ($this->getActiveConditions(
      $participant_id,
      $encounter_id
    ) as $active) {
      if (!in_array(
        strtolower((string) ($active['condition_type'] ?? '')),
        $condition_types,
        TRUE
      )) {
        continue;
      }
      $active_source = json_decode(
        (string) ($active['source'] ?? ''),
        TRUE
      );
      if (!is_array($active_source)
        || trim((string) (
          $active_source['condition_link_group'] ?? ''
        )) !== $group) {
        continue;
      }
      $this->removeCondition(
        $participant_id,
        (int) ($active['id'] ?? 0),
        $encounter_id
      );
    }
  }

  /**
   * Get all active (not-removed) conditions for a participant.
   *
   * @return array Associative array keyed by condition row ID.
   */
  /**
   * Returns TRUE if the participant has an active instance of $condition_type.
   *
   * @param int $participant_id
   * @param string $condition_type
   * @param int $encounter_id
   */
  public function hasCondition(int $participant_id, string $condition_type, int $encounter_id): bool {
    foreach ($this->getActiveConditions($participant_id, $encounter_id) as $row) {
      if ($row['condition_type'] === $condition_type) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the value of the first active instance of $condition_type, or NULL.
   *
   * @param int $participant_id
   * @param string $condition_type
   * @param int $encounter_id
   *
   * @return int|null
   */
  public function getConditionValue(int $participant_id, string $condition_type, int $encounter_id): ?int {
    foreach ($this->getActiveConditions($participant_id, $encounter_id) as $row) {
      if ($row['condition_type'] === $condition_type) {
        return (int) $row['value'];
      }
    }
    return NULL;
  }

  /**
   * Decrement the value of a valued condition by $amount.
   *
   * If the resulting value reaches 0 or below, the condition is removed.
   * No-op if the participant has no active instance of $condition_type.
   *
   * @param int $participant_id
   * @param string $condition_type
   * @param int $encounter_id
   * @param int $amount  How much to decrement (default 1).
   */
  public function decrementCondition(int $participant_id, string $condition_type, int $encounter_id, int $amount = 1): void {
    $now = time();
    $removed_at_round = $this->getCurrentRound($encounter_id);
    foreach ($this->getActiveConditions($participant_id, $encounter_id) as $row) {
      if ($row['condition_type'] !== $condition_type) {
        continue;
      }
      $new_value = (int) $row['value'] - $amount;
      if ($new_value <= 0) {
        $this->removeCondition(
          $participant_id,
          (int) $row['id'],
          $encounter_id
        );
      }
      else {
        $this->database->update('combat_conditions')
          ->fields(['value' => $new_value, 'updated' => $now])
          ->condition('id', $row['id'])
          ->execute();
        $this->queueConditionEvent('updated', $participant_id, $condition_type, $new_value, $row['source'] ?? 'condition_tick', $encounter_id);
      }
      break;
    }
  }

  public function getActiveConditions(int $participant_id, int $encounter_id): array {
    return $this->database->select('combat_conditions', 'c')
      ->fields('c')
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->isNull('removed_at_round')
      ->execute()
      ->fetchAllAssoc('id', \PDO::FETCH_ASSOC);
  }

  /**
   * Decrement valued end_of_turn conditions by 1 at end of a participant's turn.
   *
   * Frightened 2 → frightened 1 → removed. Slowed/stunned/clumsy/enfeebled/stupefied
   * and other 'end_of_turn' valued conditions all follow this rule.
   *
   * @param int $participant_id
   * @param int $encounter_id
   *
   * @return array List of ['condition_type' => string, 'old_value' => int, 'new_value' => int|'removed'] for each ticked condition.
   */
  public function tickConditions(int $participant_id, int $encounter_id): array {
    $conditions = $this->getActiveConditions($participant_id, $encounter_id);
    $now = time();
    $removed_at_round = $this->getCurrentRound($encounter_id);
    $ticked = [];

    foreach ($conditions as $row) {
      $type = $row['condition_type'];
      $catalog = self::CONDITIONS[$type] ?? NULL;

      if (!$catalog || !$catalog['is_valued'] || $catalog['end_trigger'] !== 'end_of_turn') {
        continue;
      }

      $old_value = (int) $row['value'];
      $new_value = $old_value - 1;

      if ($new_value <= 0) {
        // Remove the condition entirely.
        $this->database->update('combat_conditions')
          ->fields(['removed_at_round' => $removed_at_round, 'updated' => $now])
          ->condition('id', $row['id'])
          ->execute();
        $ticked[] = ['condition_type' => $type, 'old_value' => $old_value, 'new_value' => 'removed'];
      }
      else {
        $this->database->update('combat_conditions')
          ->fields(['value' => $new_value, 'updated' => $now])
          ->condition('id', $row['id'])
          ->execute();
        $ticked[] = ['condition_type' => $type, 'old_value' => $old_value, 'new_value' => $new_value];
      }
    }

    return $ticked;
  }

  /**
   * Process the dying/recovery rules at start of a dying participant's turn.
   *
   * PF2E rules:
   *   Roll 1d20 flat check against DC 10 (no modifiers).
   *   1          = critical failure → dying value +2
   *   2–9        = failure          → dying value +1
   *   10–19      = success          → dying value -1
   *   20         = critical success → dying value -2 (0 or below → remove dying)
   *   dying 4    = dead (regardless of doomed modifier — simplified)
   *
   * @param int $participant_id
   * @param int $encounter_id
   *
   * @return array [
   *   'roll'         => int (1–20),
   *   'outcome'      => 'critical_failure'|'failure'|'success'|'critical_success',
   *   'dying_before' => int,
   *   'dying_after'  => int,
   *   'dead'         => bool,
   *   'conscious'    => bool, TRUE only when HP > 0 after stabilization transition.
   * ]
   */
  public function processDying(int $participant_id, int $encounter_id): array {
    $conditions = $this->getActiveConditions($participant_id, $encounter_id);
    $dying_row = NULL;
    foreach ($conditions as $row) {
      if ($row['condition_type'] === 'dying') {
        $dying_row = $row;
        break;
      }
    }

    if (!$dying_row) {
      return ['error' => 'Participant does not have the dying condition.'];
    }

    $dying_before = (int) $dying_row['value'];
    $roll = $this->numberGeneration
      ? $this->numberGeneration->rollPathfinderDie(20, NULL, 'recovery')
      : mt_rand(1, 20);

    // REQ 2158: Recovery flat check DC = 10 + dying value (not hardcoded 10).
    $dc = 10 + $dying_before;

    // Standard PF2e degree-of-success for flat checks:
    // nat 20 OR roll ≥ dc+10 = crit success
    // roll ≥ dc = success
    // nat 1 OR roll ≤ dc-10 = crit failure
    // otherwise = failure
    if ($roll === 20 || $roll >= $dc + 10) {
      $outcome = 'critical_success';
      $delta = -2;
    }
    elseif ($roll >= $dc) {
      $outcome = 'success';
      $delta = -1;
    }
    elseif ($roll === 1 || $roll <= $dc - 10) {
      $outcome = 'critical_failure';
      $delta = +2;
    }
    else {
      $outcome = 'failure';
      $delta = +1;
    }

    $dying_after = max(0, $dying_before + $delta);
    $now = time();
    $current_round = $this->getCurrentRound($encounter_id);

    // REQ 2165/2166: doomed reduces the dying death threshold (dying 4 − doomed = death).
    $doomed_value = 0;
    foreach ($conditions as $row) {
      if ($row['condition_type'] === 'doomed') {
        $doomed_value = max($doomed_value, (int) ($row['value'] ?? 0));
      }
    }
    $death_threshold = max(1, 4 - $doomed_value);

    if ($dying_after <= 0) {
      // Participant stabilizes — remove dying and apply wounded +1 exactly once.
      $this->database->update('combat_conditions')
        ->fields(['removed_at_round' => $current_round, 'updated' => $now])
        ->condition('id', $dying_row['id'])
        ->execute();

      $current_wounded = 0;
      $active_unconscious = [];
      foreach ($conditions as $row) {
        if ($row['condition_type'] === 'wounded') {
          $current_wounded = max($current_wounded, (int) ($row['value'] ?? 0));
        }
        if ($row['condition_type'] === 'unconscious') {
          $active_unconscious[] = (int) $row['id'];
        }
      }
      $this->setConditionValueExact($participant_id, 'wounded', $current_wounded + 1, ['type' => 'persistent', 'remaining' => NULL], 'dying_recovery', $encounter_id);

      $participant = $this->database->select('combat_participants', 'p')
        ->fields('p', ['hp'])
        ->condition('id', $participant_id)
        ->execute()
        ->fetchAssoc() ?: [];
      $participant_hp = (int) ($participant['hp'] ?? 0);

      // At 0 HP, losing dying does not automatically restore consciousness.
      if ($participant_hp <= 0) {
        if (empty($active_unconscious)) {
          $this->applyCondition($participant_id, 'unconscious', 1, ['type' => 'encounter', 'remaining' => NULL], 'dying_recovery', $encounter_id);
        }
      }
      else {
        foreach ($active_unconscious as $condition_id) {
          $this->removeCondition($participant_id, $condition_id, $encounter_id);
        }
      }

      return [
        'roll' => $roll, 'outcome' => $outcome,
        'dying_before' => $dying_before, 'dying_after' => 0,
        'dead' => FALSE, 'conscious' => $participant_hp > 0,
      ];
    }

    if ($dying_after >= $death_threshold) {
      // Participant dies — remove dying, mark participant dead.
      $this->database->update('combat_conditions')
        ->fields(['removed_at_round' => $current_round, 'updated' => $now])
        ->condition('id', $dying_row['id'])
        ->execute();
      foreach ($conditions as $row) {
        if ($row['condition_type'] === 'unconscious') {
          $this->removeCondition($participant_id, (int) $row['id'], $encounter_id);
        }
      }
      // Mark participant as removed from encounter (dead).
      $this->database->update('combat_participants')
        ->fields([
          'status' => 'dead',
          'is_defeated' => 1,
          'updated' => $now,
        ])
        ->condition('id', $participant_id)
        ->execute();
      return [
        'roll' => $roll, 'outcome' => $outcome,
        'dying_before' => $dying_before, 'dying_after' => $dying_after,
        'dead' => TRUE, 'conscious' => FALSE,
      ];
    }

    // Update dying value.
    $this->database->update('combat_conditions')
      ->fields(['value' => $dying_after, 'updated' => $now])
      ->condition('id', $dying_row['id'])
      ->execute();

    return [
      'roll' => $roll, 'outcome' => $outcome,
      'dying_before' => $dying_before, 'dying_after' => $dying_after,
      'dead' => FALSE, 'conscious' => FALSE,
    ];
  }

  /**
   * Apply condition effects.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#applyconditioneffects
   */
  public function applyConditionEffects($participant, $condition_type, $value) {
    $value = (int) ($value ?? 1);
    $effects = [];

    switch ($condition_type) {
      case 'frightened':
        $penalty = -abs($value);
        $effects['checks'] = $penalty; // All checks
        $effects['dcs'] = $penalty; // All DCs including AC
        break;

      case 'clumsy':
        $penalty = -abs($value);
        $effects['dex_checks'] = $penalty;
        $effects['ac'] = $penalty;
        break;

      case 'enfeebled':
        $penalty = -abs($value);
        $effects['str_checks'] = $penalty;
        $effects['melee_attack'] = $penalty;
        break;

      case 'stupefied':
        $penalty = -abs($value);
        $effects['spell_dc'] = $penalty;
        $effects['spell_attack'] = $penalty;
        break;

      case 'flat_footed':
        $effects['ac'] = -2;
        break;

      case 'prone':
        $effects['ac'] = -2;
        $effects['attack'] = -2;
        break;

      default:
        break;
    }

    return $effects;
  }

  /**
   * Get condition modifiers.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#getconditionmodifiers
   */
  public function getConditionModifiers($participant_id, $stat_type, $encounter_id) {
    $conditions = $this->database->select('combat_conditions', 'c')
      ->fields('c')
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->condition('removed_at_round', NULL, 'IS')
      ->execute()
      ->fetchAllAssoc('id', \PDO::FETCH_ASSOC);

    $modifier = 0;
    foreach ($conditions as $condition) {
      $effects = $this->applyConditionEffects($condition, $condition['condition_type'], $condition['value']);
      foreach ($effects as $effect_type => $value) {
        if ($effect_type === $stat_type || $effect_type === 'all') {
          $modifier += $value;
        }

        if ($effect_type === 'checks' && in_array($stat_type, ['attack', 'melee_attack', 'ranged_attack', 'skill', 'perception', 'saving_throw'], TRUE)) {
          $modifier += $value;
        }

        if ($effect_type === 'dcs' && in_array($stat_type, ['ac', 'spell_dc', 'save_dc'], TRUE)) {
          $modifier += $value;
        }

        if ($stat_type === 'ac' && $effect_type === 'dex_checks') {
          $modifier += $value;
        }
      }
    }

    return $modifier;
  }

  /**
   * Process persistent damage.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#processpersistentdamage
   */
  public function processPersistentDamage($participant_id, $encounter_id) {
    // Query active persistent damage conditions.
    $conditions = $this->database->select('combat_conditions', 'c')
      ->fields('c')
      ->condition('participant_id', (int) $participant_id)
      ->condition('encounter_id', (int) $encounter_id)
      ->condition('removed_at_round', NULL, 'IS')
      ->condition('condition_type', 'persistent_damage%', 'LIKE')
      ->execute()
      ->fetchAllAssoc('id', \PDO::FETCH_ASSOC);

    if (empty($conditions)) {
      return [];
    }

    // Load current participant HP.
    $participant = $this->database->select('combat_participants', 'p')
      ->fields('p', ['id', 'hp', 'max_hp'])
      ->condition('id', (int) $participant_id)
      ->condition('encounter_id', (int) $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$participant) {
      return [];
    }

    $current_round = $this->getCurrentRound((int) $encounter_id);
    $hp_manager = $this->resolveHpManager();
    if (!$hp_manager) {
      return [[
        'error' => 'Persistent damage processing unavailable: hp_manager service missing.',
        'participant_id' => (int) $participant_id,
      ]];
    }
    $results = [];

    foreach ($conditions as $cond_id => $condition) {
      $damage_value = (int) ($condition['value'] ?? 0);
      $damage_expression = $condition['source'] ?? NULL;

      // Roll damage if source contains a dice expression, otherwise use value.
      if ($damage_expression && $this->numberGeneration && preg_match('/\d+d\d+/', $damage_expression)) {
        // Extract dice expression from source like "fire:2d6" or "2d6 fire".
        preg_match('/(\d+d\d+(?:\+\d+)?)/', $damage_expression, $dice_match);
        if (!empty($dice_match[1])) {
          $roll = $this->numberGeneration->rollExpression($dice_match[1]);
          $damage_value = (int) ($roll['total'] ?? $damage_value);
        }
      }

      $damage_type = 'persistent';
      if (preg_match('/^persistent_damage[_:\\-]?([a-z_]+)/i', (string) ($condition['condition_type'] ?? ''), $matches)) {
        $resolved = strtolower(trim((string) ($matches[1] ?? '')));
        if ($resolved !== '') {
          $damage_type = $resolved;
        }
      }
      $hp_before = (int) ($participant['hp'] ?? 0);
      $hp_resolution = $hp_manager->applyDamage(
        (int) $participant_id,
        $damage_value,
        $damage_type,
        'persistent_damage:' . (int) $cond_id,
        (int) $encounter_id
      );
      $new_hp = (int) ($hp_resolution['new_hp'] ?? $hp_before);

      // Log the damage.
      try {
        $this->database->insert('combat_actions')
          ->fields([
            'encounter_id' => (int) $encounter_id,
            'participant_id' => (int) $participant_id,
            'action_type' => 'persistent_damage',
            'target_id' => NULL,
            'payload' => json_encode([
              'condition_id' => (int) $cond_id,
              'condition_type' => $condition['condition_type'],
            ]),
            'result' => json_encode([
              'damage' => $damage_value,
              'hp_before' => $hp_before,
              'hp_after' => $new_hp,
            ]),
            'created' => time(),
          ])
          ->execute();
      }
      catch (\Throwable $e) {
        // Non-critical: log failure doesn't block processing.
      }

      // Roll flat check DC 15 to end the persistent damage.
      $flat_check_roll = $this->numberGeneration
        ? $this->numberGeneration->rollPathfinderDie(20, NULL, 'flat_check')
        : mt_rand(1, 20);
      $ended = $flat_check_roll >= 15;

      if ($ended) {
        $this->database->update('combat_conditions')
          ->fields(['removed_at_round' => $current_round])
          ->condition('id', (int) $cond_id)
          ->execute();
      }

      $results[] = [
        'condition_id' => (int) $cond_id,
        'condition_type' => $condition['condition_type'],
        'damage' => $damage_value,
        'hp_before' => $hp_before,
        'hp_after' => $new_hp,
        'flat_check_roll' => $flat_check_roll,
        'ended' => $ended,
        'new_status' => (string) ($hp_resolution['new_status'] ?? 'active'),
      ];

      // Update running HP for subsequent iterations.
      $participant['hp'] = $new_hp;
    }

    return $results;
  }

  /**
   * Process dying condition (compatibility wrapper).
   *
   * @deprecated Use processDying() directly.
   */
  public function processDyingCondition($participant_id, $constitution_modifier, $encounter_id) {
    return $this->processDying((int) $participant_id, (int) $encounter_id);
  }

  protected function getCurrentRound(int $encounter_id): int {
    $round = $this->database->select('combat_encounters', 'e')
      ->fields('e', ['current_round'])
      ->condition('id', $encounter_id)
      ->execute()
      ->fetchField();

    return $round !== FALSE ? (int) $round : 0;
  }

  protected function normalizeDuration($duration): array {
    if (is_array($duration)) {
      $type = $duration['type'] ?? ($duration['duration_type'] ?? NULL);
      $remaining = $duration['remaining'] ?? ($duration['duration'] ?? $duration['value'] ?? NULL);
      return [$type, $remaining !== NULL ? (int) $remaining : NULL];
    }

    if (is_string($duration)) {
      return [$duration, NULL];
    }

    if (is_numeric($duration)) {
      return [NULL, (int) $duration];
    }

    return [NULL, NULL];
  }

  /**
   * Get fortune/misfortune flags for a participant (req 2105-2107).
   *
   * Returns whether active conditions on the participant grant fortune or
   * misfortune. Callers pass these flags to rollFlatCheck() / rollSkillCheck()
   * / rollSavingThrow() options.
   *
   * @param int|string $participant_id
   * @param int|string $encounter_id
   *
   * @return array
   *   ['has_fortune' => bool, 'has_misfortune' => bool]
   */
  public function getFortuneFlags($participant_id, $encounter_id): array {
    $conditions = $this->database->select('combat_conditions', 'c')
      ->fields('c', ['condition_type'])
      ->condition('participant_id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->isNull('removed_at_round')
      ->execute()
      ->fetchCol();

    $types = array_map('strtolower', $conditions ?: []);
    return [
      'has_fortune'    => in_array('fortune', $types, TRUE),
      'has_misfortune' => in_array('misfortune', $types, TRUE),
    ];
  }

  protected function resolveHpManager(): ?HPManager {
    if ($this->hpManager instanceof HPManager) {
      return $this->hpManager;
    }

    try {
      $service = \Drupal::service('dungeoncrawler_content.hp_manager');
      if ($service instanceof HPManager) {
        $this->hpManager = $service;
        return $this->hpManager;
      }
    }
    catch (\Throwable $e) {
      return NULL;
    }

    return NULL;
  }

}
