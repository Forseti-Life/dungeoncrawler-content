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
    $targeting_mode = !empty($spell['area'])
      ? 'area'
      : (($spell['targets'] ?? '') === 'self'
        ? 'self'
        : (count($targets) > 1 ? 'explicit_multi' : 'single'));
    $selection_policy = is_array(
      $spell['target_selection_policy'] ?? NULL
    ) ? $spell['target_selection_policy'] : [
      'mode' => (string) (
        $spell['target_selection_mode'] ?? 'automatic'
      ),
    ];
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
    return $this->contract->validateActionRequest([
      'action_id' => 'spell:' . $spell_id,
      'source' => $source,
      'targeting' => [
        'mode' => $targeting_mode,
        'targets' => $validated_targets,
        'area' => $spell['area'] ?? NULL,
        'selection_policy' => $selection_policy,
        'range' => $spell['range'] ?? NULL,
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

}
