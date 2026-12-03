<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Owns the one target adapter for each canonical effect scope.
 */
final class EffectTargetAdapterRegistryService {

  /**
   * @var array<string, \Drupal\dungeoncrawler_content\Service\EffectTargetAdapterInterface>
   */
  private array $adapters = [];

  /**
   * @param array<int, \Drupal\dungeoncrawler_content\Service\EffectTargetAdapterInterface> $adapters
   */
  public function __construct(array $adapters = []) {
    foreach ($adapters as $adapter) {
      $this->register($adapter);
    }
  }

  public function register(EffectTargetAdapterInterface $adapter): void {
    $scope = strtolower(trim($adapter->scope()));
    if ($scope === '' || isset($this->adapters[$scope])) {
      throw new \RuntimeException(
        "Effect target adapter scope '{$scope}' is missing or duplicated."
      );
    }
    $this->adapters[$scope] = $adapter;
  }

  public function forScope(string $scope): EffectTargetAdapterInterface {
    $scope = strtolower(trim($scope));
    if (!isset($this->adapters[$scope])) {
      throw new \RuntimeException(
        "No effect target adapter is registered for scope '{$scope}'."
      );
    }
    return $this->adapters[$scope];
  }

  /**
   * @param array<string, mixed> $batch
   *
   * @throws \RuntimeException
   */
  public function assertBatchCoverage(array $batch): void {
    foreach ((array) ($batch['targets'] ?? []) as $resolved) {
      $scope = strtolower((string) (
        $resolved['target']['scope'] ?? ''
      ));
      $adapter = $this->forScope($scope);
      foreach ((array) ($resolved['mutations'] ?? []) as $mutation) {
        $kind = strtolower((string) ($mutation['kind'] ?? ''));
        $required = EffectMutationContractService::MUTATION_CAPABILITIES[$kind]
          ?? '';
        if ($required !== '' && !in_array(
          $required,
          $adapter->capabilities(),
          TRUE
        )) {
          throw new \RuntimeException(
            "Target adapter '{$scope}' cannot apply mutation '{$kind}' "
            . "because capability '{$required}' is unavailable."
          );
        }
      }
    }
  }

}
