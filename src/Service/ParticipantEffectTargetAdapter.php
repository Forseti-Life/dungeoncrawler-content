<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Applies canonical effect mutations to encounter participant state.
 */
final class ParticipantEffectTargetAdapter implements EffectTargetAdapterInterface {

  public function __construct(
    private readonly CombatEncounterStore $store,
    private readonly UnifiedDamageEngine $damageEngine,
    private readonly UnifiedStateEffectEngine $stateEngine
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
            (array) ($mutation['source'] ?? [
            'action_id' => (string) ($context['action_id'] ?? ''),
            ]),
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
