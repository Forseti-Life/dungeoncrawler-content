<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Generic lifecycle adapter for target scopes whose mutations are effects.
 */
final class ScopedEffectTargetAdapter implements EffectTargetAdapterInterface {

  /**
   * @param array<int, string> $capabilities
   */
  public function __construct(
    private readonly string $targetScope,
    private readonly array $capabilities,
    private readonly EffectInstanceService $effects
  ) {}

  public function scope(): string {
    return $this->targetScope;
  }

  public function capabilities(): array {
    return $this->capabilities;
  }

  public function applyMutation(
    array $target,
    array $mutation,
    array $context
  ): array {
    $kind = (string) $mutation['kind'];
    $source = is_array($context['source'] ?? NULL)
      ? $context['source']
      : ['scope' => 'actor', 'id' => (string) (
        $context['action_id'] ?? 'system'
      )];
    if ($kind === 'effect_instance_remove') {
      $definition_id = (string) (
        $mutation['definition_id']
        ?? $mutation['effect_name']
        ?? ''
      );
      return [
        'kind' => $kind,
        'expired' => $this->effects->expireTargetEffectDefinition(
          $this->targetScope,
          (string) $target['id'],
          $definition_id
        ),
      ];
    }
    $instance = $this->effects->upsertTargetEffectInstance(
      $target,
      $source,
      $mutation,
      $context
    );
    return [
      'kind' => $kind,
      'effect_instance' => $instance,
    ];
  }

}
