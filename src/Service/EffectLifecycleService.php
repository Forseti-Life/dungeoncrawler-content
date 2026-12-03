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

