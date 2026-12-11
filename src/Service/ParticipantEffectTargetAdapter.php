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
    private readonly ?AfflictionManager $afflictions = NULL,
    private readonly ?MovementResolverService $movement = NULL,
    private readonly ?EffectLifecycleService $effectLifecycle = NULL,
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

  private function resolveH3PresentationHex(array $dungeon_data, string $h3): array {
    if ($h3 === '') {
      throw new \RuntimeException('Movement mutation requires a canonical source H3 position.');
    }
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        if (strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))) === $h3) {
          $q = $hex['q'] ?? NULL;
          $r = $hex['r'] ?? NULL;
          if (is_numeric($q) && is_numeric($r)) {
            return ['q' => (int) $q, 'r' => (int) $r];
          }
        }
      }
    }
    throw new \RuntimeException(sprintf('Movement mutation H3 %s is not present in dungeon geometry.', $h3));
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
    if ($kind === 'area_save_attempt') {
      $payload = is_array($mutation['value_payload'] ?? NULL)
        ? $mutation['value_payload']
        : [];
      $definition_id = trim((string) (
        $payload['aura_definition_id'] ?? ''
      ));
      $degree = trim((string) ($mutation['resolved_degree'] ?? ''));
      if ($definition_id === '' || $degree === '') {
        throw new \InvalidArgumentException(
          'Area save attempt requires an aura definition and resolved degree.'
        );
      }
      $encounter = $this->store->loadEncounter($encounter_id);
      $participant = is_array($encounter)
        ? array_values(array_filter(
          (array) ($encounter['participants'] ?? []),
          static fn(array $row): bool =>
            (int) ($row['id'] ?? 0) === $participant_id
        ))[0] ?? NULL
        : NULL;
      if (!is_array($participant)) {
        throw new \RuntimeException(
          'Area save target participant is unavailable.'
        );
      }
      $entity = json_decode(
        (string) ($participant['entity_ref'] ?? '{}'),
        TRUE
      );
      $entity = is_array($entity) ? $entity : [];
      $entity['area_save_attempts'] = is_array(
        $entity['area_save_attempts'] ?? NULL
      ) ? $entity['area_save_attempts'] : [];
      $entity['area_save_attempts'][$definition_id] = [
        'degree' => $degree,
      ];
      $this->store->updateParticipant(
        $participant_id,
        ['entity_ref' => $entity]
      );
      return [
        'kind' => $kind,
        'definition_id' => $definition_id,
        'degree' => $degree,
      ];
    }
    if ($kind === 'affliction_apply') {
      if ($this->afflictions === NULL) {
        throw new \RuntimeException(
          'Affliction mutations require AfflictionManager.'
        );
      }
      $payload = is_array($mutation['value_payload'] ?? NULL)
        ? $mutation['value_payload']
        : [];
      $payload['target_entity_ref'] = trim((string) (
        $target['entity_ref'] ?? $target['entity_id'] ?? $target['id'] ?? ''
      ));
      return [
        'kind' => $kind,
        'result' => $this->afflictions->applyResolvedAffliction(
          $participant_id,
          $payload,
          $encounter_id,
          (string) ($mutation['degree'] ?? 'automatic')
        ),
      ];
    }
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
      if (str_starts_with(
        strtolower((string) ($damage_source['action_id'] ?? '')),
        'spell:'
      )
        && !in_array(
          'spell',
          array_map(
            'strtolower',
            array_map(
              'strval',
              (array) ($damage_source['damage_categories'] ?? [])
            )
          ),
          TRUE
        )) {
        $damage_source['damage_categories'] = array_values(array_merge(
          (array) ($damage_source['damage_categories'] ?? []),
          ['spell']
        ));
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
            ['damage_categories' => array_values(array_unique(
              array_merge(
                (array) ($damage_source['damage_categories'] ?? []),
                (array) (
                  $component['damage_categories']
                  ?? $component['categories']
                  ?? []
                )
              )
            ))]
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
    if ($kind === 'condition_adjust') {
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
      $result = $this->stateEngine->applyConditionMutation(
        $participant_id,
        $mutation,
        $context
      );
      if ($this->effectLifecycle !== NULL) {
        $result['cancelled_delayed_effects'] =
          $this->effectLifecycle
            ->cancelPendingTargetEffectsForConditionRemoved(
              'participant',
              (string) ($target['id'] ?? $participant_id),
              $name
            );
      }
      return $result;
    }
    if (in_array($kind, ['movement', 'forced_movement'], TRUE)) {
      $position = is_array($mutation['to'] ?? NULL)
        ? $mutation['to']
        : [];
      $target_h3 = strtolower(trim((string) (
        $position['target_h3']
        ?? $position['h3_index_res14']
        ?? $position['h3_index']
        ?? ''
      )));
      if ($target_h3 === '') {
        throw new \InvalidArgumentException(
          "{$kind} mutation requires to.targetH3."
        );
      }
      if ($this->movement !== NULL
        && (
          is_numeric($mutation['max_distance_ft'] ?? NULL)
          || !empty($mutation['use_actor_speed_as_max_distance'])
        )) {
        $encounter = $this->store->loadEncounter($encounter_id);
        $participant = NULL;
        foreach ((array) ($encounter['participants'] ?? []) as $candidate) {
          if (is_array($candidate)
            && (int) ($candidate['id'] ?? 0) === $participant_id) {
            $participant = $candidate;
            break;
          }
        }
        if (!is_array($participant)) {
          throw new \RuntimeException(
            "Movement target participant {$participant_id} is unavailable."
          );
        }
        $source_h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
        $dungeon = is_array($context['runtime_context']['dungeon_data'] ?? NULL)
          ? $context['runtime_context']['dungeon_data']
          : [];
        $source_position = $this->resolveH3PresentationHex($dungeon, $source_h3);
        $target_position = $this->resolveH3PresentationHex($dungeon, $target_h3);
        $dungeon = is_array(
          $context['runtime_context']['dungeon_data'] ?? NULL
        ) ? $context['runtime_context']['dungeon_data'] : [];
        if ($dungeon === []) {
          throw new \InvalidArgumentException(
            'Validated movement requires dungeon geometry.'
          );
        }
        $scope = $this->movement->buildMovementScope($dungeon);
        $scope['participant'] = $participant;
        if (!empty($mutation['ignore_difficult_terrain'])) {
          $scope['ignore_difficult_terrain'] = TRUE;
        }
        if (!$this->movement->isPassable($target_position, $scope)) {
          throw new \InvalidArgumentException(
            'Movement destination is outside the active room or impassable.'
          );
        }
        $cost = $this->movement->calculateMovementCost(
          $source_position,
          $target_position,
          $scope,
          0,
          (string) ($mutation['movement_type'] ?? 'land')
        );
        $maximum_distance = (int) ($mutation['max_distance_ft'] ?? 0);
        if (!empty($mutation['use_actor_speed_as_max_distance'])) {
          $maximum_distance = $this->movement->getCreatureSpeed(
            $participant,
            (string) ($mutation['movement_type'] ?? 'land'),
            !empty($mutation['ignore_speed_penalties'])
          );
        }
        if ((int) ($cost['cost'] ?? 0) > $maximum_distance) {
          throw new \InvalidArgumentException(
            'Movement destination exceeds the declared range.'
          );
        }
      }
      $this->store->updateParticipant($participant_id, [
        'position_h3' => $target_h3,
      ]);
      return ['kind' => $kind, 'to' => ['target_h3' => $target_h3]];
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
