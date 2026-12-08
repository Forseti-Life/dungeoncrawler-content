<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Shared state/effect packet seam for condition/effect lifecycle convergence.
 */
class UnifiedStateEffectEngine {

  protected CombatResolutionContractService $combatResolutionContractService;

  public function __construct(
    CombatResolutionContractService $combat_resolution_contract_service,
    protected ?ConditionManager $conditionManager = NULL,
    protected ?EffectInstanceService $effectInstances = NULL,
    protected ?CombatEffectModifierService $combatEffectModifier = NULL
  ) {
    $this->combatResolutionContractService = $combat_resolution_contract_service;
  }

  /**
   * Apply one resolved condition/effect mutation.
   *
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $context
   */
  public function applyConditionMutation(
    int $participant_id,
    array $mutation,
    array $context
  ): array {
    if ($this->conditionManager === NULL) {
      throw new \RuntimeException(
        'Unified state application requires ConditionManager.'
      );
    }
    $kind = (string) ($mutation['kind'] ?? '');
    $condition = (string) (
      $mutation['condition'] ?? $mutation['effect_name'] ?? ''
    );
    if ($condition === '') {
      throw new \InvalidArgumentException(
        "State mutation '{$kind}' requires a condition/effect name."
      );
    }
    $encounter_id = (int) ($context['encounter_id'] ?? 0);
    $target = is_array($context['target'] ?? NULL)
      ? $context['target']
      : [
        'scope' => 'participant',
        'id' => (string) $participant_id,
        'participant_id' => $participant_id,
      ];
    if ($kind === 'condition_remove') {
      $removed = 0;
      $maximum_source_rank = is_numeric(
        $mutation['maximum_source_rank'] ?? NULL
      ) ? (int) $mutation['maximum_source_rank'] : NULL;
      $eligible_effects = [];
      if ($maximum_source_rank !== NULL
        && $this->effectInstances !== NULL) {
        foreach ($this->effectInstances->listActiveTargetEffectInstances(
          'participant',
          (string) $target['id']
        ) as $instance) {
          if (strtolower((string) (
            $instance['definition_id'] ?? ''
          )) !== strtolower($condition)
            || empty(
              $instance['value_payload']['source_is_magical']
            )
            || !is_numeric(
              $instance['value_payload']['source_rank'] ?? NULL
            )
            || (int) $instance['value_payload']['source_rank']
              > $maximum_source_rank) {
            continue;
          }
          $eligible_effects[] = $instance;
        }
        if ($eligible_effects === []) {
          return [
            'kind' => $kind,
            'condition' => $condition,
            'removed' => 0,
          ];
        }
      }
      foreach ($this->conditionManager->getActiveConditions(
        $participant_id,
        $encounter_id
      ) as $active) {
        if (strtolower((string) ($active['condition_type'] ?? ''))
          !== strtolower($condition)) {
          continue;
        }
        $this->conditionManager->removeCondition(
          $participant_id,
          (int) ($active['id'] ?? 0),
          $encounter_id
        );
        foreach ($eligible_effects as $instance) {
          $this->effectInstances?->cancelTargetEffectInstance(
            (int) ($instance['id'] ?? 0)
          );
        }
        $removed++;
      }
      if ($this->effectInstances !== NULL
        && $maximum_source_rank === NULL) {
        $this->effectInstances->expireTargetEffectDefinition(
          'participant',
          (string) $target['id'],
          $condition
        );
      }
      return [
        'kind' => $kind,
        'condition' => $condition,
        'removed' => $removed,
      ];
    }

    $value = isset($mutation['amount'])
      ? (int) $mutation['amount']
      : (int) ($mutation['value'] ?? 0);
    if ($kind === 'condition_adjust') {
      $current = (int) $this->conditionManager->getConditionValue(
        $participant_id,
        $condition,
        $encounter_id
      );
      $adjusted = max(0, $current + $value);
      if ($adjusted === 0) {
        $removed = 0;
        foreach ($this->conditionManager->getActiveConditions(
          $participant_id,
          $encounter_id
        ) as $active) {
          if (strtolower((string) (
            $active['condition_type'] ?? ''
          )) !== strtolower($condition)) {
            continue;
          }
          $this->conditionManager->removeCondition(
            $participant_id,
            (int) ($active['id'] ?? 0),
            $encounter_id
          );
          $removed++;
        }
        return [
          'kind' => $kind,
          'condition' => $condition,
          'before' => $current,
          'value' => 0,
          'removed' => $removed,
        ];
      }
      $this->conditionManager->setConditionValueExact(
        $participant_id,
        $condition,
        $adjusted,
        $mutation['duration'] ?? NULL,
        $mutation['source'] ?? ($context['action_id'] ?? 'effect'),
        $encounter_id
      );
      return [
        'kind' => $kind,
        'condition' => $condition,
        'before' => $current,
        'value' => $adjusted,
      ];
    }
    $condition_adjustment = NULL;
    if ($this->combatEffectModifier !== NULL
      && $kind === 'condition_apply') {
      $target_ref = (string) (
        $target['entity_ref'] ?? $target['id'] ?? $participant_id
      );
      $condition_adjustment = $this->combatEffectModifier
        ->resolveIncomingCondition(
          $target_ref,
          $condition,
          $value,
          strtolower((string) (
            $mutation['resolved_degree']
            ?? $mutation['degree']
            ?? ''
          ))
        );
      $value = (int) $condition_adjustment['value'];
    }
    if (!empty($mutation['replace_value'])) {
      $this->conditionManager->setConditionValueExact(
        $participant_id,
        $condition,
        $value,
        $mutation['duration'] ?? NULL,
        $mutation['source'] ?? ($context['action_id'] ?? 'effect'),
        $encounter_id
      );
    }
    else {
      $this->conditionManager->applyCondition(
        $participant_id,
        $condition,
        $value,
        $mutation['duration'] ?? NULL,
        $mutation['source'] ?? ($context['action_id'] ?? 'effect'),
        $encounter_id
      );
    }
    if ($this->effectInstances !== NULL) {
      $this->effectInstances->upsertTargetEffectInstance(
        $target,
        (array) ($context['source'] ?? [
          'scope' => 'participant',
          'id' => (string) ($context['action_id'] ?? 'system'),
        ]),
        $mutation + [
          'definition_id' => $condition,
          'condition' => $condition,
          'value' => $value,
        ],
        $context
      );
    }
    return [
      'kind' => $kind,
      'condition' => $condition,
      'value' => $value,
      'incoming_condition_adjustment' => $condition_adjustment,
    ];
  }

  /**
   * Apply or remove a non-condition active effect instance.
   *
   * @param array<string, mixed> $target
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function applyTargetEffectMutation(
    array $target,
    array $mutation,
    array $context
  ): array {
    if ($this->effectInstances === NULL) {
      throw new \RuntimeException(
        'Unified target effect application requires EffectInstanceService.'
      );
    }
    $kind = (string) ($mutation['kind'] ?? '');
    $definition_id = (string) (
      $mutation['definition_id']
      ?? $mutation['effect_name']
      ?? $mutation['kind']
      ?? ''
    );
    if ($kind === 'effect_instance_remove') {
      return [
        'kind' => $kind,
        'expired' => $this->effectInstances
          ->expireTargetEffectDefinition(
            (string) $target['scope'],
            (string) $target['id'],
            $definition_id
          ),
      ];
    }
    return [
      'kind' => $kind,
      'stock_phrases' => array_values(array_map(
        'strval',
        (array) (
          $mutation['value_payload']['stock_phrases'] ?? []
        )
      )),
      'effect_instance' => $this->effectInstances
        ->upsertTargetEffectInstance(
          $target,
          (array) ($context['source'] ?? []),
          $mutation,
          $context
        ),
    ];
  }

  /**
   * @param array<string, mixed> $metadata
   *
   * @return array<string, mixed>
   */
  public function buildStateEffectChangePacket(
    string $actor_entity_ref,
    string $target_entity_ref,
    string $effect_kind,
    string $effect_name,
    string $change_type,
    ?int $value = NULL,
    array $metadata = []
  ): array {
    return $this->combatResolutionContractService->buildStateEffectChangePacket(
      $actor_entity_ref,
      $target_entity_ref,
      $effect_kind,
      $effect_name,
      $change_type,
      $value,
      $metadata
    );
  }

}
