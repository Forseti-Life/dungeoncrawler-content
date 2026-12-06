<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Campaign-scoped runtime state persistence lane.
 */
class CampaignRuntimeStateStore {

  public function __construct(
    protected readonly Connection $database,
  ) {}

  /**
   * Load persisted runtime game_state for a campaign.
   *
   * @return array<string,mixed>|null
   *   Decoded runtime state, or NULL when no state row exists.
   */
  public function loadGameState(int $campaign_id): ?array {
    if ($campaign_id <= 0 || !$this->database->schema()->tableExists('dc_campaign_runtime_state')) {
      return NULL;
    }

    $row = $this->database->select('dc_campaign_runtime_state', 's')
      ->fields('s', ['game_state', 'active_room_id'])
      ->condition('campaign_id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!is_array($row)) {
      return NULL;
    }

    $decoded = json_decode((string) ($row['game_state'] ?? '{}'), TRUE);
    if (!is_array($decoded)) {
      throw new \RuntimeException(sprintf(
        'Campaign runtime state store contract violation: campaign %d game_state payload is invalid JSON.',
        $campaign_id
      ));
    }

    $active_room_id = trim((string) ($row['active_room_id'] ?? ''));
    if ($active_room_id !== '' && trim((string) ($decoded['active_room_id'] ?? '')) === '') {
      $decoded['active_room_id'] = $active_room_id;
    }

    return $decoded;
  }

  /**
   * Synchronize a free room-scene move with the active participant state.
   *
   * The caller must hold the character movement transaction open.
   */
  public function synchronizeRoomScenePosition(int $campaign_id, string $actor_id, string $room_id, int $q, int $r): void {
    $row = $this->database->select('dc_campaign_runtime_state', 's')
      ->fields('s', ['game_state', 'state_version', 'active_room_id'])
      ->condition('campaign_id', $campaign_id)
      ->forUpdate()
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return;
    }
    $state = json_decode((string) $row['game_state'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($state)) {
      throw new \RuntimeException(sprintf('Campaign %d runtime state is not an object.', $campaign_id));
    }
    if (($state['phase'] ?? '') !== 'encounter') {
      return;
    }
    $order = $state['initiative_order'] ?? NULL;
    $room_scene = ($state['encounter_context']['mode'] ?? '') === 'room_scene';
    if (!$room_scene) {
      foreach ((array) $order as $participant) {
        if (is_array($participant) && ($participant['entity_id'] ?? NULL) === $actor_id && empty($participant['is_defeated'])) {
          throw new \RuntimeException('This actor is an active combatant and must move through the encounter.');
        }
      }
      return;
    }
    if (!is_array($order)) {
      throw new \RuntimeException(sprintf('Campaign %d room scene has no initiative order.', $campaign_id));
    }
    $matches = [];
    foreach ($order as $index => $participant) {
      if (is_array($participant) && ($participant['entity_id'] ?? NULL) === $actor_id) {
        $matches[] = $index;
      }
    }
    if ($matches === []) {
      return;
    }
    $active_room = (string) ($state['active_room_id'] ?? $row['active_room_id'] ?? '');
    if ($active_room !== $room_id) {
      throw new \RuntimeException('Moving between districts requires a room-scene transition, which is not yet available.');
    }
    $encounter_id = (int) ($state['encounter_id'] ?? 0);
    if (count($matches) !== 1 || $encounter_id <= 0) {
      throw new \RuntimeException(sprintf('Campaign %d room-scene actor %s has an ambiguous encounter position.', $campaign_id, $actor_id));
    }
    $participants = $this->database->select('combat_participants', 'p')
      ->fields('p', ['id'])
      ->condition('encounter_id', $encounter_id)
      ->condition('entity_id', $actor_id)
      ->forUpdate()
      ->execute()
      ->fetchCol();
    if (count($participants) !== 1) {
      throw new \RuntimeException(sprintf('Campaign %d room-scene actor %s has no unique encounter participant.', $campaign_id, $actor_id));
    }
    $this->database->update('combat_participants')
      ->fields(['position_q' => $q, 'position_r' => $r, 'updated' => time()])
      ->condition('id', $participants[0])
      ->execute();
    $state['initiative_order'][$matches[0]]['position_q'] = $q;
    $state['initiative_order'][$matches[0]]['position_r'] = $r;
    $state['state_version'] = (int) $row['state_version'] + 1;
    $this->database->update('dc_campaign_runtime_state')
      ->fields([
        'game_state' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'state_version' => $state['state_version'],
        'updated' => time(),
      ])
      ->condition('campaign_id', $campaign_id)
      ->execute();
  }

  /**
   * Persist runtime game_state for a campaign.
   */
  public function persistGameState(int $campaign_id, array $game_state, ?string $active_room_id = NULL): bool {
    if ($campaign_id <= 0 || !$this->database->schema()->tableExists('dc_campaign_runtime_state')) {
      return FALSE;
    }

    $encoded = json_encode($game_state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || $encoded === '') {
      throw new \RuntimeException(sprintf(
        'Campaign runtime state store contract violation: failed to encode game_state for campaign %d.',
        $campaign_id
      ));
    }

    $resolved_active_room_id = trim((string) (
      $active_room_id
      ?? ($game_state['active_room_id'] ?? NULL)
      ?? ($game_state['encounter_context']['room_id'] ?? '')
    ));
    if ($resolved_active_room_id === '') {
      $resolved_active_room_id = NULL;
    }

    $incoming_state_version = max(1, (int) ($game_state['state_version'] ?? 1));
    $existing_row = $this->database->select('dc_campaign_runtime_state', 's')
      ->fields('s', ['state_version', 'active_room_id'])
      ->condition('campaign_id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($existing_row)) {
      $existing_state_version = max(1, (int) ($existing_row['state_version'] ?? 1));
      $existing_active_room_id = trim((string) ($existing_row['active_room_id'] ?? ''));
      if ($incoming_state_version < $existing_state_version) {
        throw new \RuntimeException(sprintf(
          'Campaign runtime state store contract violation: refusing stale downgrade for campaign %d (incoming version=%d, persisted version=%d).',
          $campaign_id,
          $incoming_state_version,
          $existing_state_version
        ));
      }
      if (
        $incoming_state_version === $existing_state_version
        && $existing_active_room_id !== ''
        && $resolved_active_room_id !== NULL
        && $existing_active_room_id !== $resolved_active_room_id
      ) {
        throw new \RuntimeException(sprintf(
          'Campaign runtime state store contract violation: refusing conflicting same-version room rewrite for campaign %d (version=%d, persisted room=%s, incoming room=%s).',
          $campaign_id,
          $incoming_state_version,
          $existing_active_room_id,
          $resolved_active_room_id
        ));
      }
    }

    $now = time();
    $this->database->merge('dc_campaign_runtime_state')
      ->keys(['campaign_id' => $campaign_id])
      ->fields([
        'game_state' => $encoded,
        'state_version' => $incoming_state_version,
        'active_room_id' => $resolved_active_room_id,
        'updated' => $now,
      ])
      ->insertFields([
        'campaign_id' => $campaign_id,
        'game_state' => $encoded,
        'state_version' => $incoming_state_version,
        'active_room_id' => $resolved_active_room_id,
        'created' => $now,
        'updated' => $now,
      ])
      ->execute();

    return TRUE;
  }

}
