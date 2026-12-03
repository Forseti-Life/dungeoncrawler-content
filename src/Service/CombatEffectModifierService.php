<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Projects canonical active effect instances into combat-stat modifiers.
 */
final class CombatEffectModifierService {

  public function __construct(
    private readonly EffectLifecycleService $effects,
    private readonly EffectRollModifierService $rollModifiers
  ) {}

  /**
   * @param array<string, mixed> $context
   *
   * @return array{
   *   value:int,
   *   applied:array<int,array<string,mixed>>,
   *   ignored:array<int,array<string,mixed>>
   * }
   */
  public function resolve(
    string $target_entity_ref,
    string $stat,
    array $context = []
  ): array {
    $modifiers = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (($payload['kind'] ?? '') !== 'modifier_effect') {
        continue;
      }
      $stats = array_map(
        'strval',
        (array) ($payload['stats'] ?? [$payload['stat'] ?? ''])
      );
      $matches_stat = in_array($stat, $stats, TRUE)
        || ($stat === 'attack' && in_array(
          strtolower((string) ($context['weapon_type'] ?? '')) . '_attack',
          $stats,
          TRUE
        ));
      if (!$matches_stat) {
        continue;
      }
      $against = trim((string) ($payload['against_entity_ref'] ?? ''));
      if ($against !== '' && $against !== (string) (
        $context['against_entity_ref'] ?? ''
      )) {
        continue;
      }
      $weapon_type = strtolower((string) (
        $payload['weapon_type'] ?? ''
      ));
      if ($weapon_type !== '' && $weapon_type !== strtolower((string) (
        $context['weapon_type'] ?? ''
      ))) {
        continue;
      }
      $modifiers[] = [
        'source' => (string) (
          $instance['definition_id'] ?? 'active-effect'
        ),
        'type' => (string) ($payload['modifier_type'] ?? 'untyped'),
        'value' => (int) ($payload['value'] ?? 0),
      ];
    }
    return $this->rollModifiers->applyModifiers(0, $modifiers);
  }

}
