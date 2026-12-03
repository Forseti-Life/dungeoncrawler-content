<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Applies typed effect mutations to one canonical target scope.
 */
interface EffectTargetAdapterInterface {

  /**
   * The target scope owned by this adapter.
   */
  public function scope(): string;

  /**
   * Target capabilities advertised by this adapter.
   *
   * @return array<int, string>
   */
  public function capabilities(): array;

  /**
   * Apply a validated mutation to a target.
   *
   * @param array<string, mixed> $target
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function applyMutation(
    array $target,
    array $mutation,
    array $context
  ): array;

}
