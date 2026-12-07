<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Validates the canonical action-to-effect mutation contracts.
 */
final class EffectMutationContractService {

  public const TARGET_SCOPES = [
    'actor',
    'participant',
    'item',
    'object',
    'hazard',
    'hex',
    'room',
    'zone',
  ];

  public const MUTATION_KINDS = [
    'damage',
    'heal',
    'revive',
    'temporary_hp',
    'condition_apply',
    'condition_adjust',
    'condition_remove',
    'persistent_damage',
    'affliction_apply',
    'area_save_attempt',
    'modifier_effect',
    'movement',
    'inspect',
    'communication_channel_open',
    'transient_item_spawn',
    'summon_creature_spawn',
    'actor_cache',
    'item_transfer',
    'item_disassemble',
    'gm_adjudication',
    'forced_movement',
    'resource_spend',
    'resource_gain',
    'focus_spend',
    'action_pool',
    'effect_instance_upsert',
    'effect_instance_remove',
    'class_resource_state',
    'durability',
    'broken_state',
    'item_condition',
    'object_state',
    'hazard_state',
    'terrain_overlay',
    'visibility',
    'cover',
    'light',
    'zone_create',
    'zone_update',
    'zone_remove',
  ];

  public const TARGET_CAPABILITIES = [
    'actor' => [
      'damageable',
      'healable',
      'conditionable',
      'effect_host',
      'movable',
      'inspectable',
      'resource_holder',
      'transient_item_holder',
    ],
    'participant' => [
      'damageable',
      'healable',
      'conditionable',
      'effect_host',
      'movable',
      'action_holder',
      'inspectable',
      'transient_item_holder',
      'summon_creature_holder',
    ],
    'item' => [
      'damageable',
      'conditionable',
      'effect_host',
      'durability',
      'broken_state',
      'movable',
    ],
    'object' => [
      'damageable',
      'conditionable',
      'effect_host',
      'durability',
      'broken_state',
      'stateful',
    ],
    'hazard' => [
      'damageable',
      'effect_host',
      'durability',
      'broken_state',
      'stateful',
    ],
    'hex' => [
      'effect_host',
      'terrain_overlay',
      'visibility',
      'cover',
      'light',
    ],
    'room' => [
      'effect_host',
      'stateful',
      'environment',
    ],
    'zone' => [
      'effect_host',
      'stateful',
      'area',
    ],
  ];

  public const MUTATION_CAPABILITIES = [
    'damage' => 'damageable',
    'heal' => 'healable',
    'revive' => 'healable',
    'temporary_hp' => 'healable',
    'condition_apply' => 'conditionable',
    'condition_adjust' => 'conditionable',
    'condition_remove' => 'conditionable',
    'persistent_damage' => 'conditionable',
    'affliction_apply' => 'conditionable',
    'area_save_attempt' => 'conditionable',
    'modifier_effect' => 'effect_host',
    'movement' => 'movable',
    'inspect' => 'inspectable',
    'communication_channel_open' => 'effect_host',
    'transient_item_spawn' => 'transient_item_holder',
    'summon_creature_holder',
    'summon_creature_spawn' => 'summon_creature_holder',
    'actor_cache' => 'action_holder',
    'item_transfer' => 'action_holder',
    'item_disassemble' => 'movable',
    'gm_adjudication' => '',
    'forced_movement' => 'movable',
    'resource_spend' => 'resource_holder',
    'resource_gain' => 'resource_holder',
    'focus_spend' => 'resource_holder',
    'action_pool' => 'action_holder',
    'effect_instance_upsert' => 'effect_host',
    'effect_instance_remove' => 'effect_host',
    'class_resource_state' => 'resource_holder',
    'durability' => 'durability',
    'broken_state' => 'broken_state',
    'item_condition' => 'conditionable',
    'object_state' => 'stateful',
    'hazard_state' => 'stateful',
    'terrain_overlay' => 'terrain_overlay',
    'visibility' => 'visibility',
    'cover' => 'cover',
    'light' => 'light',
    'zone_create' => 'area',
    'zone_update' => 'stateful',
    'zone_remove' => 'stateful',
  ];

  public const SELECTION_MODES = [
    'automatic',
    'all',
    'choose_any',
    'choose_up_to',
    'choose_exactly',
  ];

  /**
   * @param array<string, mixed> $request
   *
   * @return array<string, mixed>
   */
  public function validateActionRequest(array $request): array {
    $action_id = $this->requiredString($request, 'action_id');
    $source = $this->validateTargetRef(
      is_array($request['source'] ?? NULL) ? $request['source'] : []
    );
    $targeting = is_array($request['targeting'] ?? NULL)
      ? $request['targeting']
      : [];
    $mode = $this->requiredString($targeting, 'mode');
    $allowed_modes = [
      'single',
      'explicit_multi',
      'area',
      'self',
      'none',
    ];
    if (!in_array($mode, $allowed_modes, TRUE)) {
      throw new \InvalidArgumentException(
        "Action '{$action_id}' has unsupported targeting mode '{$mode}'."
      );
    }
    $request['action_id'] = $action_id;
    $request['source'] = $source;
    $request['targeting'] = $targeting;
    $request['targeting']['mode'] = $mode;
    $request['check_plan'] = is_array($request['check_plan'] ?? NULL)
      ? $request['check_plan']
      : [];
    $request['roll_plan'] = is_array($request['roll_plan'] ?? NULL)
      ? $request['roll_plan']
      : [];
    $request['effect_spec'] = is_array($request['effect_spec'] ?? NULL)
      ? $request['effect_spec']
      : [];
    $request['application_policy'] = array_replace([
      'atomic' => TRUE,
      'ordered' => TRUE,
      'aggregate_damage' => TRUE,
    ], is_array($request['application_policy'] ?? NULL)
      ? $request['application_policy']
      : []);
    return $request;
  }

  /**
   * @param array<string, mixed> $target
   *
   * @return array<string, mixed>
   */
  public function validateTargetRef(array $target): array {
    $scope = strtolower(trim((string) ($target['scope'] ?? '')));
    if (!in_array($scope, self::TARGET_SCOPES, TRUE)) {
      throw new \InvalidArgumentException(
        "Unsupported effect target scope '{$scope}'."
      );
    }
    $id = trim((string) ($target['id'] ?? ''));
    if ($id === '') {
      throw new \InvalidArgumentException(
        "Effect target scope '{$scope}' requires an id."
      );
    }
    $declared = array_values(array_unique(array_map(
      static fn(mixed $value): string => strtolower(trim((string) $value)),
      (array) ($target['capabilities'] ?? [])
    )));
    $capabilities = $declared !== []
      ? array_values(array_intersect(
          $declared,
          self::TARGET_CAPABILITIES[$scope]
        ))
      : self::TARGET_CAPABILITIES[$scope];
    if ($declared !== [] && count($capabilities) !== count($declared)) {
      $unknown = array_values(array_diff(
        $declared,
        self::TARGET_CAPABILITIES[$scope]
      ));
      throw new \InvalidArgumentException(
        "Target '{$scope}:{$id}' declares unsupported capabilities: "
        . implode(', ', $unknown)
      );
    }
    $target['scope'] = $scope;
    $target['id'] = $id;
    $target['capabilities'] = $capabilities;
    return $target;
  }

  /**
   * @param array<string, mixed> $session
   *
   * @return array<string, mixed>
   */
  public function validateSelectionSession(array $session): array {
    $session_id = $this->requiredString($session, 'selection_id');
    $action_id = $this->requiredString($session, 'action_id');
    $policy = is_array($session['selection_policy'] ?? NULL)
      ? $session['selection_policy']
      : [];
    $mode = strtolower(trim((string) ($policy['mode'] ?? '')));
    if (!in_array($mode, self::SELECTION_MODES, TRUE)) {
      throw new \InvalidArgumentException(
        "Target selection '{$session_id}' has unsupported mode '{$mode}'."
      );
    }
    $minimum = max(0, (int) ($policy['minimum'] ?? 0));
    $maximum = (int) ($policy['maximum'] ?? 0);
    if ($maximum > 0 && $maximum < $minimum) {
      throw new \InvalidArgumentException(
        "Target selection '{$session_id}' has a maximum below its minimum."
      );
    }
    $allowed_scopes = array_values(array_unique(array_map(
      'strtolower',
      array_map('strval', (array) ($policy['allowed_scopes'] ?? []))
    )));
    foreach ($allowed_scopes as $scope) {
      if (!in_array($scope, self::TARGET_SCOPES, TRUE)) {
        throw new \InvalidArgumentException(
          "Target selection '{$session_id}' allows unsupported scope '{$scope}'."
        );
      }
    }
    $candidates = [];
    foreach ((array) ($session['candidate_targets'] ?? []) as $candidate) {
      if (!is_array($candidate)) {
        throw new \InvalidArgumentException(
          "Target selection '{$session_id}' contains a non-object candidate."
        );
      }
      $candidate = $this->validateTargetRef($candidate);
      if ($allowed_scopes !== []
        && !in_array($candidate['scope'], $allowed_scopes, TRUE)) {
        $candidate['selectable'] = FALSE;
        $candidate['reason'] = 'scope_not_allowed';
      }
      $candidates[] = $candidate;
    }
    $session['selection_id'] = $session_id;
    $session['action_id'] = $action_id;
    $session['status'] = strtolower(trim((string) (
      $session['status'] ?? 'awaiting_target_selection'
    )));
    $session['candidate_targets'] = $candidates;
    $session['selection_policy'] = $policy + [
      'mode' => $mode,
      'minimum' => $minimum,
      'maximum' => $maximum,
      'allowed_scopes' => $allowed_scopes,
    ];
    $session['revision'] = max(1, (int) ($session['revision'] ?? 1));
    return $session;
  }

  /**
   * @param array<string, mixed> $selection
   * @param array<string, mixed> $session
   *
   * @return array<int, array<string, mixed>>
   */
  public function validateSelectionConfirmation(
    array $selection,
    array $session
  ): array {
    $session = $this->validateSelectionSession($session);
    if ((string) ($selection['selection_id'] ?? '') !== $session['selection_id']) {
      throw new \InvalidArgumentException(
        'Target selection confirmation does not match the active selection.'
      );
    }
    if ((int) ($selection['revision'] ?? 0) !== (int) $session['revision']) {
      throw new \RuntimeException(
        'Target selection changed; preview must be refreshed before confirmation.'
      );
    }
    if (($session['status'] ?? '') !== 'awaiting_target_selection') {
      throw new \RuntimeException(
        "Target selection '{$session['selection_id']}' is not active."
      );
    }
    $candidate_map = [];
    foreach ($session['candidate_targets'] as $candidate) {
      if (empty($candidate['selectable'])) {
        continue;
      }
      $candidate_map[$candidate['scope'] . ':' . $candidate['id']] =
        $candidate;
    }
    $confirmed = [];
    $seen = [];
    foreach ((array) ($selection['targets'] ?? []) as $target) {
      if (!is_array($target)) {
        throw new \InvalidArgumentException(
          'Target selection confirmation contains a non-object target.'
        );
      }
      $scope = strtolower(trim((string) ($target['scope'] ?? '')));
      $id = trim((string) ($target['id'] ?? ''));
      $key = $scope . ':' . $id;
      if (!isset($candidate_map[$key])) {
        throw new \RuntimeException(
          "Target '{$key}' is not a legal selection candidate."
        );
      }
      if (!isset($seen[$key])) {
        $confirmed[] = $candidate_map[$key];
        $seen[$key] = TRUE;
      }
    }
    $policy = (array) $session['selection_policy'];
    $minimum = (int) ($policy['minimum'] ?? 0);
    $maximum = (int) ($policy['maximum'] ?? 0);
    if (count($confirmed) < $minimum) {
      throw new \InvalidArgumentException(
        "Target selection requires at least {$minimum} target(s)."
      );
    }
    if ($maximum > 0 && count($confirmed) > $maximum) {
      throw new \InvalidArgumentException(
        "Target selection permits at most {$maximum} target(s)."
      );
    }
    if (($policy['mode'] ?? '') === 'choose_exactly'
      && count($confirmed) !== $maximum) {
      throw new \InvalidArgumentException(
        "Target selection requires exactly {$maximum} target(s)."
      );
    }
    return $confirmed;
  }

  /**
   * @param array<string, mixed> $batch
   *
   * @return array<string, mixed>
   */
  public function validateResolvedBatch(array $batch): array {
    $this->requiredString($batch, 'action_id');
    $batch['source'] = $this->validateTargetRef(
      is_array($batch['source'] ?? NULL) ? $batch['source'] : []
    );
    $batch['targets'] = array_values(array_map(
      fn(mixed $target): array => $this->validateResolvedTarget(
        is_array($target) ? $target : []
      ),
      (array) ($batch['targets'] ?? [])
    ));
    if ($batch['targets'] === []) {
      throw new \InvalidArgumentException(
        "Resolved action '{$batch['action_id']}' contains no targets."
      );
    }
    $batch['contract_version'] = (string) (
      $batch['contract_version'] ?? 'effect-batch-v1'
    );
    return $batch;
  }

  /**
   * @param array<string, mixed> $target
   *
   * @return array<string, mixed>
   */
  public function validateResolvedTarget(array $target): array {
    $target_ref = $this->validateTargetRef(
      is_array($target['target'] ?? NULL) ? $target['target'] : []
    );
    $mutations = [];
    foreach ((array) ($target['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)) {
        throw new \InvalidArgumentException(
          'Resolved effect target contains a non-object mutation.'
        );
      }
      $mutations[] = $this->validateMutation($target_ref, $mutation);
    }
    $target['target'] = $target_ref;
    $target['mutations'] = $mutations;
    return $target;
  }

  /**
   * @param array<string, mixed> $target
   * @param array<string, mixed> $mutation
   *
   * @return array<string, mixed>
   */
  public function validateMutation(array $target, array $mutation): array {
    $target = $this->validateTargetRef($target);
    $kind = strtolower(trim((string) ($mutation['kind'] ?? '')));
    if (!in_array($kind, self::MUTATION_KINDS, TRUE)) {
      throw new \InvalidArgumentException(
        "Unsupported effect mutation kind '{$kind}'."
      );
    }
    $required_capability = self::MUTATION_CAPABILITIES[$kind] ?? '';
    if ($required_capability !== ''
      && !in_array(
        $required_capability,
        (array) $target['capabilities'],
        TRUE
      )) {
      throw new \RuntimeException(
        "Mutation '{$kind}' is not supported by target "
        . "{$target['scope']}:{$target['id']}."
      );
    }
    if ($kind === 'damage') {
      $components = (array) ($mutation['components'] ?? []);
      if ($components === []) {
        throw new \InvalidArgumentException(
          'Damage mutation requires at least one component.'
        );
      }
      foreach ($components as $component) {
        if (!is_array($component)
          || (int) ($component['amount'] ?? 0) < 0
          || trim((string) ($component['damage_type'] ?? '')) === '') {
          throw new \InvalidArgumentException(
            'Damage component requires a non-negative amount and damage type.'
          );
        }
      }
    }
    if (in_array($kind, ['heal', 'temporary_hp', 'durability'], TRUE)
      && (int) ($mutation['amount'] ?? 0) < 0) {
      throw new \InvalidArgumentException(
        "Mutation '{$kind}' requires a non-negative amount."
      );
    }
    $mutation['kind'] = $kind;
    return $mutation;
  }

  /**
   * @param array<string, mixed> $payload
   */
  private function requiredString(array $payload, string $key): string {
    $value = trim((string) ($payload[$key] ?? ''));
    if ($value === '') {
      throw new \InvalidArgumentException(
        "Required effect contract field '{$key}' is missing."
      );
    }
    return $value;
  }

}
