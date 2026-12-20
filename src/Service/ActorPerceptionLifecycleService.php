<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Applies perception-area lifecycle effects after actor origins change.
 *
 * The repository owns per-actor areas and event deliveries. This service adds
 * the campaign-level consequences: refreshing areas, mutating perception
 * state_change events, and starting idempotent encounters when an
 * encounter-capable NPC mutually senses a player actor.
 */
final class ActorPerceptionLifecycleService {

  public function __construct(
    private readonly ActorPerceptionRepository $perception,
    private readonly ?CombatEntryService $combatEntry = NULL,
    private readonly ?AggressionPolicyService $aggressionPolicy = NULL,
    private readonly ?CampaignRuntimeStateStore $runtimeState = NULL,
  ) {}

  /**
   * Recompute perception after one or more actors moved.
   *
   * @param int $campaign_id
   *   Campaign id.
   * @param array $context
   *   Optional context with 'moved_actor_ref', 'district_id', 'reason'.
   *
   * @return array
   *   Synchronization result with changed actor refs and activation outcomes.
   */
  public function handlePositionChanged(int $campaign_id, array $context = []): array {
    if ($campaign_id <= 0) {
      return ['changed' => [], 'areas' => [], 'activations' => [], 'encounters' => []];
    }
    try {
      $result = $this->perception->synchronizeCampaignPerception($campaign_id);
    }
    catch (\Throwable $e) {
      if (\Drupal::hasService('logger.factory')) {
        \Drupal::logger('dungeoncrawler_perception')->error('Perception sync failed for campaign @campaign: @message', [
          '@campaign' => $campaign_id,
          '@message' => $e->getMessage(),
        ]);
      }
      return ['changed' => [], 'areas' => [], 'activations' => [], 'encounters' => []];
    }
    $result['encounters'] = [];
    foreach ($result['activations'] ?? [] as $activation) {
      $outcome = $this->activateEncounter($activation, $context);
      if ($outcome !== NULL) {
        $result['encounters'][] = $outcome;
      }
    }
    return $result;
  }

  /**
   * Start an encounter for one detected NPC/player pair, idempotently.
   */
  private function activateEncounter(array $activation, array $context): ?array {
    $campaign_id = (int) ($activation['campaign_id'] ?? 0);
    $key = trim((string) ($activation['activation_key'] ?? ''));
    if ($campaign_id <= 0 || $key === '') {
      return NULL;
    }
    if ($this->perception->getActivationEvent($campaign_id, $key)) {
      return [
        'activation_key' => $key,
        'status' => 'duplicate',
      ];
    }
    $room_id = (string) ($activation['district_id'] ?? '');
    $npc_ref = (string) ($activation['npc_actor_ref'] ?? '');
    $player_ref = (string) ($activation['player_actor_ref'] ?? '');
    $npc = $this->perception->resolveActor($campaign_id, $npc_ref);
    $player = $this->perception->resolveActor($campaign_id, $player_ref);
    if (!is_array($npc) || !is_array($player) || $room_id === '') {
      return NULL;
    }
    $emitter = [
      'perception_type' => 'state_change',
      'source_type' => 'perception_activation',
      'source_id' => $key,
      'emitter_actor' => $npc,
      'channel' => 'perception',
      'delivery_scope' => 'direct',
      'explicit_targets' => [$npc_ref, $player_ref],
      'payload' => [
        'type' => 'npc_encounter_activation',
        'message' => sprintf('%s notices %s.', (string) ($activation['npc_name'] ?? 'An enemy'), (string) ($player['name'] ?? 'a target')),
        'activation_key' => $key,
        'npc_actor_ref' => $npc_ref,
        'player_actor_ref' => $player_ref,
        'district_id' => $room_id,
      ],
    ];
    $status = 'blocked';
    $reason = 'combat_entry_unavailable';
    if ($this->combatEntry !== NULL) {
      if ($this->hasBlockingEncounter($campaign_id, $room_id)) {
        $reason = 'active_encounter';
      }
      else {
        $district = $this->perception->getDistrict($campaign_id, $room_id);
        $policy = $this->evaluatePolicy($npc, $player, $activation);
        $room_meta = [
          'room_id' => $room_id,
          'district_id' => $room_id,
          'name' => (string) ($district['name'] ?? ''),
          'description' => (string) ($district['description'] ?? ''),
        ];
        $enemies = [[
          'actor_ref' => $npc_ref,
          'campaign_character_id' => $npc['id'] ?? NULL,
          'instance_id' => $npc['instance_id'] ?? $npc_ref,
          'name' => (string) ($npc['name'] ?? ''),
          'role' => (string) ($activation['npc_role'] ?? ''),
          'position_h3' => (string) ($activation['origin']['h3_index'] ?? ''),
          'position_world_id' => (string) ($activation['origin']['world_id'] ?? ''),
          'position_level_id' => (int) ($activation['origin']['level_id'] ?? 0),
        ]];
        $combat = [
          'source' => 'perception_activation',
          'reason' => (string) ($context['reason'] ?? 'perception_mutual_sensing'),
          'activation_key' => $key,
        ];
        try {
          $outcome = $this->combatEntry->requestCombatEntryFromCanonicalAction($campaign_id, $room_id, $room_meta, $combat, $enemies, $policy);
          $status = !empty($outcome['success']) ? 'entered' : 'failed';
          $reason = !empty($outcome['success']) ? 'encounter_started' : 'combat_entry_failed';
        }
        catch (\Throwable $e) {
          $status = 'failed';
          $reason = 'exception';
          if (\Drupal::hasService('logger.factory')) {
            \Drupal::logger('dungeoncrawler_perception')->error('NPC perception activation failed for @key: @message', [
              '@key' => $key,
              '@message' => $e->getMessage(),
            ]);
          }
        }
      }
    }
    $emitter['event_id'] = substr($key, 0, 64);
    $emitter['dedupe'] = TRUE;
    $emitter['payload']['status'] = $status;
    $emitter['payload']['reason'] = $reason;
    $this->perception->emitEvent($campaign_id, $emitter);
    return [
      'activation_key' => $key,
      'status' => $status,
      'reason' => $reason,
      'npc_actor_ref' => $npc_ref,
      'player_actor_ref' => $player_ref,
      'district_id' => $room_id,
    ];
  }

  private function hasBlockingEncounter(int $campaign_id, string $room_id): bool {
    if ($this->runtimeState === NULL) {
      return FALSE;
    }
    try {
      $state = $this->runtimeState->loadGameState($campaign_id);
    }
    catch (\Throwable) {
      return FALSE;
    }
    if (!is_array($state) || empty($state['encounter_id'])) {
      return FALSE;
    }
    $encounter_mode = strtolower(trim((string) ($state['encounter_context']['mode'] ?? '')));
    if ($encounter_mode === 'room_scene') {
      return FALSE;
    }
    $active_room = (string) ($state['encounter_context']['room_id'] ?? $state['active_room_id'] ?? '');
    return $active_room === '' || $active_room === $room_id;
  }

  private function evaluatePolicy(array $npc, array $player, array $activation): array {
    if ($this->aggressionPolicy === NULL) {
      return [
        'can_initiate_combat' => FALSE,
        'entry_authorized' => FALSE,
        'entry_blockers' => ['aggression_policy_unavailable'],
        'target_ids' => [],
        'reason' => 'aggression_policy_unavailable',
      ];
    }
    try {
      return $this->aggressionPolicy->evaluateAggressionState([
        'actor_id' => (string) ($npc['id'] ?? ''),
        'actor_type' => 'npc',
        'current_state' => $this->isHostileNpc($npc, $activation) ? DispositionAuthorityContract::LABEL_HOSTILE : 'calm',
        'actor_attitude' => $this->isHostileNpc($npc, $activation) ? DispositionAuthorityContract::LABEL_HOSTILE : 'indifferent',
        'relationship_attitude' => $this->isHostileNpc($npc, $activation) ? DispositionAuthorityContract::LABEL_HOSTILE : 'indifferent',
        'aggression_signal' => $this->isHostileNpc($npc, $activation) ? 'hostile' : 'none',
        'aggression_bias_score' => $this->isHostileNpc($npc, $activation) ? -40 : 0,
        'threat_level' => 'high',
        'explicit_attack_declared' => FALSE,
        'valid_target_ids' => [(string) ($player['id'] ?? '')],
      ]);
    }
    catch (\Throwable) {
      return [
        'can_initiate_combat' => FALSE,
        'entry_authorized' => FALSE,
        'entry_blockers' => ['policy_evaluation_failed'],
        'target_ids' => [],
        'reason' => 'policy_evaluation_failed',
      ];
    }
  }

  private function isHostileNpc(array $npc, array $activation): bool {
    $state = is_array($npc['state'] ?? NULL) ? $npc['state'] : [];
    $role = strtolower(trim((string) ($state['role'] ?? $npc['role'] ?? $activation['npc_role'] ?? '')));
    $attitude = strtolower(trim((string) ($state['attitude'] ?? $npc['attitude'] ?? '')));
    return in_array($role, ['encounter', 'hostile', 'enemy', 'combatant', 'monster'], TRUE)
      || in_array($attitude, [DispositionAuthorityContract::LABEL_HOSTILE, 'enemy', 'aggressive'], TRUE);
  }

}
