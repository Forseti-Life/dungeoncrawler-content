<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Compiles declarative spell data into the common action-resolution request.
 */
final class SpellDefinitionCompilerService {

  public function __construct(
    private readonly EffectMutationContractService $contract
  ) {}

  /**
   * @param array<string, mixed> $spell
   * @param array<string, mixed> $source
   * @param array<int, array<string, mixed>> $targets
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function compile(
    array $spell,
    array $source,
    array $targets,
    array $context = []
  ): array {
    $spell_id = strtolower(trim((string) ($spell['id'] ?? '')));
    if ($spell_id === '') {
      throw new \InvalidArgumentException(
        'Spell effect compilation requires an id.'
      );
    }
    $area = trim((string) ($spell['area'] ?? ''));
    if (strtolower($area) === 'none') {
      $area = '';
    }
    $targeting_mode = $area !== ''
      ? 'area'
      : (($spell['targets'] ?? '') === 'self'
        || $this->spawnsTransientItem($spell)
        ? 'self'
        : (count($targets) > 1 ? 'explicit_multi' : 'single'));
    $selection_policy = $this->materializeTargetSelectionPolicy(
      is_array(
      $spell['target_selection_policy'] ?? NULL
    ) ? $spell['target_selection_policy'] : [
      'mode' => (string) (
        $spell['target_selection_mode'] ?? 'automatic'
      ),
    ],
      (int) ($context['cast_rank'] ?? 1)
    );
    $maximum_targets = (int) (
      $selection_policy['maximum'] ?? 0
    );
    if ($maximum_targets > 0 && count($targets) > $maximum_targets) {
      throw new \InvalidArgumentException(
        "Spell '{$spell_id}' supports at most "
        . $maximum_targets . ' targets.'
      );
    }
    $requires_attack = !empty($spell['requires_attack_roll']);
    $save_type = trim((string) (
      $spell['save_type'] ?? $spell['save'] ?? ''
    ));
    $check_kind = $requires_attack
      ? 'attack'
      : ($save_type !== '' && $save_type !== 'none'
        ? 'save'
        : 'automatic');
    $validated_targets = array_values(array_map(
      fn(array $target): array => $this->contract->validateTargetRef($target),
      $targets
    ));
    $range = $this->materializeRange(
      $spell,
      (int) ($context['cast_rank'] ?? 1)
    );
    return $this->contract->validateActionRequest([
      'action_id' => 'spell:' . $spell_id,
      'source' => $source,
      'targeting' => [
        'mode' => $targeting_mode,
        'targets' => $validated_targets,
        'area' => $area !== '' ? $area : NULL,
        'selection_policy' => $selection_policy,
        'range' => $range,
      ],
      'check_plan' => [
        'kind' => $check_kind,
        'save_type' => $save_type,
        'dc' => $context['spell_dc'] ?? NULL,
        'attack_modifier' => $context['spell_attack_modifier'] ?? NULL,
      ],
      'roll_plan' => [
        'damage' => (string) (
          $spell['damage_roll_policy'] ?? 'shared_if_area'
        ),
        'check' => $requires_attack ? 'per_target' : 'per_target',
        'forced_attack_result' => $context['attack_result_override'] ?? NULL,
      ],
      'effect_spec' => [
        'damage' => (array) ($spell['damage'] ?? []),
        'healing' => $spell['healing'] ?? NULL,
        'conditions_caused' => (array) (
          $spell['conditions_caused'] ?? []
        ),
        'outcomes' => (array) ($spell['effects']['outcomes'] ?? []),
        'duration' => $spell['duration'] ?? NULL,
        'mutations' => (array) ($spell['mutations'] ?? []),
        'handler' => $spell['effect_handler'] ?? NULL,
        'heightening' => (array) (
          $spell['heightened_scaling'] ?? $spell['heightened'] ?? []
        ),
      ],
      'application_policy' => [
        'atomic' => TRUE,
        'ordered' => TRUE,
        'aggregate_damage' => TRUE,
      ],
      'context' => $context,
    ]);
  }

  private function spawnsTransientItem(array $spell): bool {
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)
        && in_array(
          strtolower((string) ($mutation['kind'] ?? '')),
          ['transient_item_spawn', 'summon_creature_spawn'],
          TRUE
        )
        && empty(
          is_array($mutation['value_payload'] ?? NULL)
            ? $mutation['value_payload']['grant_to_target']
            : FALSE
        )) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Apply rank overrides to the target-selection policy.
   *
   * @param array<string, mixed> $selection_policy
   *
   * @return array<string, mixed>
   */
  private function materializeTargetSelectionPolicy(
    array $selection_policy,
    int $cast_rank
  ): array {
    foreach ((array) (
      $selection_policy['rank_overrides'] ?? []
    ) as $override) {
      if (!is_array($override)
        || $cast_rank < (int) ($override['minimum_rank'] ?? 0)) {
        continue;
      }
      foreach (['minimum', 'maximum', 'completion_policy', 'unlimited'] as $field) {
        if (array_key_exists($field, $override)) {
          $selection_policy[$field] = $override[$field];
        }
      }
    }
    unset($selection_policy['rank_overrides']);
    return $selection_policy;
  }

  private function materializeRange(array $spell, int $cast_rank): ?string {
    $range = is_scalar($spell['range'] ?? NULL)
      ? trim((string) $spell['range'])
      : NULL;
    foreach ((array) ($spell['range_rank_overrides'] ?? []) as $override) {
      if (!is_array($override)
        || $cast_rank < (int) ($override['minimum_rank'] ?? 0)) {
        continue;
      }
      if (is_scalar($override['range'] ?? NULL)) {
        $range = trim((string) $override['range']);
      }
      elseif (is_numeric($override['range_ft'] ?? NULL)) {
        $range = ((int) $override['range_ft']) . ' feet';
      }
    }
    return $range === '' || strtolower((string) $range) === 'none'
      ? NULL
      : $range;
  }

}
