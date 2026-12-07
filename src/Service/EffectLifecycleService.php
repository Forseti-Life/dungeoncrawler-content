<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Trigger-driven lifecycle orchestration for canonical effect instances.
 */
class EffectLifecycleService {

  protected EffectInstanceService $effectInstanceService;
  protected ?ConditionManager $conditionManager;

  public function __construct(
    EffectInstanceService $effect_instance_service,
    ?ConditionManager $condition_manager = NULL
  ) {
    $this->effectInstanceService = $effect_instance_service;
    $this->conditionManager = $condition_manager;
  }

  /**
   * Expires actor-scoped effects for a lifecycle trigger.
   *
   * @return array{expired_count:int,expired_definition_ids:array<int,string>,expired_condition_codes:array<int,string>}
   */
  public function expireActorEffectsForTrigger(
    string $character_id,
    ?int $campaign_id,
    ?string $instance_id,
    string $trigger,
  ): array {
    return $this->effectInstanceService->expirePersistentActorEffectsByTrigger(
      $character_id,
      $campaign_id,
      $instance_id,
      $trigger
    );
  }

  /**
   * Expire effects on any canonical target scope for one trigger.
   */
  public function expireTargetEffectsForTrigger(
    string $scope,
    string $target_id,
    string $trigger
  ): array {
    $effects = $this->effectInstanceService->listActiveTargetEffectInstances(
      $scope,
      $target_id
    );
    $result = $this->effectInstanceService->expireTargetEffectsByTrigger(
      $scope,
      $target_id,
      $trigger
    );
    $this->removeExpiredConditionProjections($effects, $result['definition_ids']);
    return $result;
  }

  public function expireSourceEffectsForTrigger(
    string $source_id,
    string $trigger
  ): array {
    return $this->effectInstanceService
      ->expireSourceTargetEffectsByTrigger(
        $source_id,
        $trigger
      );
  }

  /**
   * Expire all absolute-time target effects in one clock tick.
   */
  public function expireElapsedTargetEffects(?int $now = NULL): int {
    return $this->effectInstanceService->expireElapsedTargetEffects(
      $now ?? time()
    );
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  public function activeTargetEffects(
    string $scope,
    string $target_id
  ): array {
    return $this->effectInstanceService
      ->listActiveTargetEffectInstances($scope, $target_id);
  }

  /**
   * @return array<int, array<string,mixed>>
   */
  public function activeTargetEffectsByPayloadKind(
    string $payload_kind
  ): array {
    return $this->effectInstanceService
      ->listActiveTargetEffectsByPayloadKind($payload_kind);
  }

  /**
   * Consume one use of a target effect and materialize follow-up state.
   *
   * @return array{expired:int,follow_ups:array<int,array<string,mixed>>}
   */
  public function consumeTargetEffect(int $instance_id): array {
    return $this->effectInstanceService->consumeTargetEffectInstance(
      $instance_id
    );
  }

  public function grantTargetEffect(
    array $target,
    array $source,
    array $mutation,
    array $context
  ): array {
    return $this->effectInstanceService->upsertTargetEffectInstance(
      $target,
      $source,
      $mutation,
      $context
    );
  }

  public function incrementTargetEffectPayloadNumber(
    string $scope,
    string $target_id,
    string $definition_id,
    string $payload_key,
    float $increment,
    ?float $maximum = NULL
  ): array {
    return $this->effectInstanceService
      ->incrementTargetEffectPayloadNumber(
        $scope,
        $target_id,
        $definition_id,
        $payload_key,
        $increment,
        $maximum
      );
  }

  public function setTargetEffectPayloadNumber(
    string $scope,
    string $target_id,
    string $definition_id,
    string $payload_key,
    float $value
  ): array {
    return $this->effectInstanceService
      ->setTargetEffectPayloadNumber(
        $scope,
        $target_id,
        $definition_id,
        $payload_key,
        $value
      );
  }

  public function recordTargetEffectPayloadUse(
    int $instance_id,
    string $payload_key,
    string $value
  ): array {
    return $this->effectInstanceService
      ->appendTargetEffectPayloadListValue(
        $instance_id,
        $payload_key,
        $value
      );
  }

  public function hasActiveTargetEffectDefinition(
    string $scope,
    string $target_id,
    string $definition_id
  ): bool {
    $definition_id = strtolower(trim($definition_id));
    foreach ($this->activeTargetEffects($scope, $target_id) as $instance) {
      if (strtolower((string) ($instance['definition_id'] ?? ''))
        === $definition_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function expireTargetEffectDefinition(
    string $scope,
    string $target_id,
    string $definition_id
  ): int {
    return $this->effectInstanceService->expireTargetEffectDefinition(
      $scope,
      $target_id,
      $definition_id
    );
  }

  /**
   * Advance round/turn-scoped duration policies for one target.
   */
  public function advanceTargetDurations(
    string $scope,
    string $target_id,
    string $event
  ): array {
    $result = $this->effectInstanceService->advanceTargetEffectDurations(
      $scope,
      $target_id,
      $event
    );
    if ($result['expired'] > 0) {
      $this->removeExpiredConditionProjections(
        array_map(
          static function (string $definition_id) use ($scope, $target_id, $result): array {
            return [
              'definition_id' => $definition_id,
              'metadata' => [
                'participant_id' => $result['expired_participant_ids'][0] ?? 0,
              ],
            ];
          },
          $result['expired_definition_ids']
        ),
        $result['expired_definition_ids']
      );
    }
    return $result;
  }

  /**
   * Keep the encounter condition table as a derived projection.
   */
  private function removeExpiredConditionProjections(
    array $instances,
    array $definition_ids
  ): void {
    if ($this->conditionManager === NULL || $definition_ids === []) {
      return;
    }
    $definitions = array_fill_keys(
      array_map('strtolower', $definition_ids),
      TRUE
    );
    foreach ($instances as $instance) {
      $definition_id = strtolower((string) (
        $instance['definition_id'] ?? ''
      ));
      $participant_id = (int) (
        $instance['metadata']['participant_id']
        ?? 0
      );
      if (!isset($definitions[$definition_id]) || $participant_id <= 0) {
        continue;
      }
      foreach ($this->conditionManager->getActiveConditions(
        $participant_id,
        (int) ($instance['metadata']['encounter_id'] ?? 0)
      ) as $condition) {
        if (strtolower((string) ($condition['condition_type'] ?? ''))
          !== $definition_id) {
          continue;
        }
        $this->conditionManager->removeCondition(
          $participant_id,
          (int) ($condition['id'] ?? 0),
          (int) ($instance['metadata']['encounter_id'] ?? 0)
        );
      }
    }
  }

}

