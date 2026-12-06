<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\PoisonInspection;

/**
 * Applies canonical effect mutations to encounter participant state.
 */
final class ParticipantEffectTargetAdapter implements EffectTargetAdapterInterface {

  public function __construct(
    private readonly CombatEncounterStore $store,
    private readonly UnifiedDamageEngine $damageEngine,
    private readonly UnifiedStateEffectEngine $stateEngine,
    private readonly ?RoomChatService $roomChat = NULL,
    private readonly ?TransientCampaignItemService $transientItems = NULL,
    private readonly ?SummonedCreatureService $summonedCreatures = NULL,
    private readonly ?CachedActorPlacementService $cachedActors = NULL,
    private readonly ?InventoryManagementService $inventory = NULL,
  ) {}

  public function scope(): string {
    return 'participant';
  }

  public function capabilities(): array {
    return [
      'damageable',
      'healable',
      'conditionable',
      'effect_host',
      'movable',
      'action_holder',
      'inspectable',
      'transient_item_holder',
      'summon_creature_holder',
    ];
  }

  public function applyMutation(
    array $target,
    array $mutation,
    array $context
  ): array {
    $participant_id = (int) (
      $target['participant_id'] ?? $target['id'] ?? 0
    );
    if ($participant_id <= 0) {
      throw new \RuntimeException(
        "Participant target '{$target['id']}' has no participant id."
      );
    }
    $encounter_id = (int) ($context['encounter_id'] ?? 0);
    if ($encounter_id <= 0) {
      throw new \RuntimeException(
        'Participant effect application requires an encounter id.'
      );
    }
    $context['target'] = $target;
    $kind = (string) $mutation['kind'];
    if ($kind === 'inspect'
      && strtolower((string) ($mutation['inspection_type'] ?? ''))
        === 'poison') {
      $entity = json_decode(
        (string) ($target['entity_ref'] ?? '{}'),
        TRUE
      );
      $inspection = PoisonInspection::inspect([
        'target' => $target,
        'entity' => is_array($entity) ? $entity : [],
      ], !empty($mutation['include_details']));
      return ['kind' => 'inspect'] + $inspection + [
        'participant_id' => $participant_id,
        'entity_ref' => (string) (
          $target['entity_ref'] ?? $target['entity_id'] ?? ''
        ),
      ];
    }
    if ($kind === 'item_transfer') {
      if ($this->inventory === NULL) {
        throw new \RuntimeException(
          'Item transfer mutations require InventoryManagementService.'
        );
      }
      $payload = is_array($mutation['value_payload'] ?? NULL)
        ? $mutation['value_payload']
        : [];
      $source_actor_id = trim((string) (
        $context['source']['entity_ref']
        ?? $context['source']['id']
        ?? ''
      ));
      $recipient_id = trim((string) (
        $target['entity_ref'] ?? $target['id'] ?? ''
      ));
      $item_instance_id = trim((string) (
        $payload['item_instance_id'] ?? ''
      ));
      if ($source_actor_id === '' || $recipient_id === ''
        || $item_instance_id === '') {
        throw new \InvalidArgumentException(
          'Item transfer requires source actor, recipient, and held item.'
        );
      }
      $result = $this->inventory->transferItemTransaction(
        [
          'owner_id' => $source_actor_id,
          'owner_type' => 'character',
        ],
        [
          'owner_id' => $recipient_id,
          'owner_type' => 'character',
          'location_type' => 'carried',
        ],
        $item_instance_id,
        1,
        isset($context['campaign_id'])
          ? (int) $context['campaign_id']
          : NULL
      );
      return [
        'kind' => $kind,
        'transfer_result' => $result,
        'recipient_placement' => in_array(
          strtolower((string) (
            $payload['recipient_has_free_hand'] ?? ''
          )),
          ['1', 'true', 'yes'],
          TRUE
        ) ? 'hand' : 'at_feet',
      ];
    }
    if ($kind === 'actor_cache') {
      if ($this->cachedActors === NULL) {
        throw new \RuntimeException(
          'Actor cache mutations require CachedActorPlacementService.'
        );
      }
      return $this->cachedActors->cache(
        (int) ($context['campaign_id'] ?? 0),
        (int) ($context['encounter_id'] ?? 0),
        (string) (
          $context['source']['entity_ref']
          ?? $context['source']['id']
          ?? ''
        ),
        (string) ($target['entity_ref'] ?? $target['id'] ?? ''),
        (string) (
          $mutation['source_definition']
          ?? $context['action_id']
          ?? ''
        )
      );
    }
    if ($kind === 'summon_creature_spawn') {
      if ($this->summonedCreatures === NULL) {
        throw new \RuntimeException(
          'Creature summon mutations require SummonedCreatureService.'
        );
      }
      $source_id = trim((string) (
        $context['source']['entity_ref']
        ?? $context['source']['id']
        ?? ''
      ));
      $target_id = trim((string) (
        $target['entity_ref'] ?? $target['id'] ?? ''
      ));
      if ($source_id === '' || $source_id !== $target_id) {
        throw new \InvalidArgumentException(
          'Creature summon mutations must target their source actor.'
        );
      }
      return $this->summonedCreatures->spawnFromMutation(
        $mutation,
        $source_id,
        $target,
        $context
      );
    }
    if ($kind === 'transient_item_spawn') {
      if ($this->transientItems === NULL) {
        throw new \RuntimeException(
          'Transient item mutations require TransientCampaignItemService.'
        );
      }
      $source_id = trim((string) (
        $context['source']['entity_ref']
        ?? $context['source']['id']
        ?? ''
      ));
      $target_id = trim((string) (
        $target['entity_ref'] ?? $target['id'] ?? ''
      ));
      if ($source_id === ''
        || ($source_id !== $target_id
          && empty(
            is_array($mutation['value_payload'] ?? NULL)
              ? $mutation['value_payload']['grant_to_target']
              : FALSE
          ))) {
        throw new \InvalidArgumentException(
          'Transient item mutations must target their source actor unless explicitly granting to a target.'
        );
      }
      return $this->transientItems->spawnFromMutation(
        $mutation,
        $target_id,
        $context
      );
    }
    if ($kind === 'communication_channel_open') {
      if ($this->roomChat === NULL) {
        throw new \RuntimeException(
          'Communication channel mutations require RoomChatService.'
        );
      }
      $campaign_id = (int) ($context['campaign_id'] ?? 0);
      $room_id = trim((string) ($context['room_id'] ?? ''));
      if ($campaign_id <= 0 || $room_id === '') {
        throw new \InvalidArgumentException(
          'Communication channel mutation requires campaign and room ids.'
        );
      }
      $source_id = trim((string) (
        $context['source']['id'] ?? ''
      ));
      $target_id = trim((string) (
        $target['entity_ref'] ?? $target['id'] ?? ''
      ));
      $ability = strtolower(trim((string) (
        $mutation['source_ability'] ?? 'message'
      )));
      $channel_key = 'spell:' . $ability . ':' . $target_id;
      $result = $this->roomChat->openChannel(
        $campaign_id,
        $room_id,
        $channel_key,
        $source_id,
        $target_id,
        (string) ($mutation['target_name'] ?? $target_id),
        $ability,
        (array) ($mutation['channel_metadata'] ?? [])
      );
      if (empty($result['success'])) {
        throw new \RuntimeException(sprintf(
          'Communication channel open failed: %s',
          (string) ($result['error'] ?? 'unknown error')
        ));
      }
      return [
        'kind' => $kind,
        'channel' => $result['channel'] ?? NULL,
      ];
    }
    if (in_array(
      $kind,
      [
        'modifier_effect',
        'effect_instance_upsert',
        'effect_instance_remove',
      ],
      TRUE
    )) {
      return $this->stateEngine->applyTargetEffectMutation(
        $target,
        $mutation,
        $context
      );
    }
    if ($kind === 'damage') {
      $results = [];
      $damage_source = is_array($mutation['source'] ?? NULL)
        ? $mutation['source']
        : [
          'action_id' => (string) ($context['action_id'] ?? ''),
        ];
      if (!isset($damage_source['entity_ref'])
        && !isset($damage_source['actor_id'])
        && !isset($damage_source['attacker'])) {
        $damage_source['actor_id'] = (string) (
          $context['source']['id']
          ?? $context['source']['entity_ref']
          ?? ''
        );
      }
      foreach ((array) ($mutation['components'] ?? []) as $component) {
        $amount = (int) ($component['amount'] ?? 0);
        if ($amount === 0) {
          continue;
        }
        $results[] = $this->damageEngine->applyDamageMutation(
          $participant_id,
          $amount,
          (string) ($component['damage_type'] ?? 'physical'),
          array_replace(
            $damage_source,
            ['damage_categories' => (array) (
              $component['damage_categories']
              ?? $component['categories']
              ?? []
            )]
          ),
          $encounter_id,
          !empty($mutation['is_nonlethal']),
          !empty($mutation['is_critical'])
        );
      }
      return [
        'kind' => $kind,
        'damage_results' => $results,
      ];
    }
    if ($kind === 'heal') {
      $result = $this->damageEngine->applyHealingMutation(
        $participant_id,
        (int) ($mutation['amount'] ?? 0),
        (array) ($mutation['source'] ?? []),
        $encounter_id
      );
      return ['kind' => $kind, 'healing_result' => $result];
    }
    if ($kind === 'temporary_hp') {
      $result = $this->damageEngine->applyTemporaryHpMutation(
        $participant_id,
        (int) ($mutation['amount'] ?? 0),
        (array) ($mutation['source'] ?? []),
        $encounter_id
      );
      return [
        'kind' => $kind,
        'temporary_hp_result' => $result,
      ];
    }
    if ($kind === 'revive') {
      if (!$this->damageEngine->canRevive()) {
        throw new \RuntimeException(
          'Unified HP service cannot revive participants.'
        );
      }
      $result = $this->damageEngine->applyReviveMutation(
        $participant_id,
        (int) ($mutation['amount'] ?? 1),
        (int) ($mutation['dying_value'] ?? 0),
        (string) ($mutation['source_id'] ?? 'effect'),
        $encounter_id
      );
      return ['kind' => $kind, 'revive_result' => $result];
    }
    if (in_array($kind, ['condition_apply', 'persistent_damage'], TRUE)) {
      $name = (string) (
        $mutation['condition']
        ?? $mutation['effect_name']
        ?? ''
      );
      if ($kind === 'persistent_damage') {
        $name = 'persistent_damage_' . strtolower((string) (
          $mutation['damage_type'] ?? 'physical'
        ));
      }
      if ($name === '') {
        throw new \InvalidArgumentException(
          "{$kind} mutation requires a condition/effect name."
        );
      }
      $mutation['condition'] = $name;
      return $this->stateEngine->applyConditionMutation(
        $participant_id,
        $mutation,
        $context
      );
    }
    if ($kind === 'condition_remove') {
      $name = (string) ($mutation['condition'] ?? '');
      if ($name === '') {
        throw new \InvalidArgumentException(
          'condition_remove mutation requires a condition.'
        );
      }
      return $this->stateEngine->applyConditionMutation(
        $participant_id,
        $mutation,
        $context
      );
    }
    if (in_array($kind, ['movement', 'forced_movement'], TRUE)) {
      $position = is_array($mutation['to'] ?? NULL)
        ? $mutation['to']
        : [];
      if (!array_key_exists('q', $position)
        || !array_key_exists('r', $position)) {
        throw new \InvalidArgumentException(
          "{$kind} mutation requires to.q and to.r."
        );
      }
      $this->store->updateParticipant($participant_id, [
        'position_q' => (int) $position['q'],
        'position_r' => (int) $position['r'],
      ]);
      return ['kind' => $kind, 'to' => $position];
    }
    if ($kind === 'action_pool') {
      $this->store->updateParticipant($participant_id, [
        'actions_remaining' => max(
          0,
          (int) ($mutation['value'] ?? 0)
        ),
      ]);
      return [
        'kind' => $kind,
        'actions_remaining' => max(0, (int) ($mutation['value'] ?? 0)),
      ];
    }
    throw new \RuntimeException(
      "Participant target adapter has no implementation for '{$kind}'."
    );
  }

}
