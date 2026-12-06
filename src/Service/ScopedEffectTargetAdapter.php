<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\PoisonInspection;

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
    if ($kind === 'inspect'
      && strtolower((string) ($mutation['inspection_type'] ?? ''))
        === 'poison') {
      if (!array_filter([
        $target['state'] ?? NULL,
        $target['entity_ref'] ?? NULL,
        $target['schema_data'] ?? NULL,
        $target['metadata'] ?? NULL,
      ], static fn(mixed $value): bool => $value !== NULL)) {
        throw new \RuntimeException(sprintf(
          "Poison inspection requires canonical state for %s target '%s'.",
          $this->targetScope,
          (string) ($target['id'] ?? '')
        ));
      }
      return ['kind' => 'inspect'] + PoisonInspection::inspect(
        $target,
        !empty($mutation['include_details'])
      ) + [
        'target_id' => (string) ($target['id'] ?? ''),
        'target_scope' => $this->targetScope,
      ];
    }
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
