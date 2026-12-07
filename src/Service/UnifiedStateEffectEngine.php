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
    protected ?EffectInstanceService $effectInstances = NULL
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
        $removed++;
      }
      if ($this->effectInstances !== NULL) {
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
