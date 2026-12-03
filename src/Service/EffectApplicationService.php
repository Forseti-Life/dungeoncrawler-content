<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Authoritative application seam for resolved effect mutation batches.
 */
final class EffectApplicationService {

  public function __construct(
    private readonly Connection $database,
    private readonly EffectMutationContractService $contract,
    private readonly EffectTargetAdapterRegistryService $adapters,
    private readonly CombatResolutionContractService $resolutionContract
  ) {}

  /**
   * Validate and apply one resolved batch through registered target adapters.
   *
   * @param array<string, mixed> $batch
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function apply(array $batch, array $context): array {
    $batch = $this->contract->validateResolvedBatch($batch);
    $this->adapters->assertBatchCoverage($batch);
    $transaction = $this->database->startTransaction();
    $target_results = [];
    $damage_packets = [];
    $state_packets = [];

    try {
      foreach ($batch['targets'] as $resolved_target) {
        $target = $resolved_target['target'];
        $adapter = $this->adapters->forScope($target['scope']);
        $mutation_results = [];
        foreach ((array) $resolved_target['mutations'] as $mutation) {
          $result = $adapter->applyMutation(
            $target,
            $mutation,
            $context + ['action_id' => (string) $batch['action_id']]
          );
          $mutation_results[] = $result;
          $packets = $this->buildPackets($batch, $target, $mutation, $result);
          $damage_packets = array_merge(
            $damage_packets,
            $packets['damage_packets']
          );
          $state_packets = array_merge(
            $state_packets,
            $packets['state_packets']
          );
        }
        $target_results[] = [
          'target' => $target,
          'mutations' => $mutation_results,
          'check' => $resolved_target['check'] ?? NULL,
          'degree' => $resolved_target['degree'] ?? 'automatic',
          'rolls' => $resolved_target['rolls'] ?? [],
        ];
      }
    }
    catch (\Throwable $exception) {
      if (is_object($transaction) && method_exists($transaction, 'rollBack')) {
        $transaction->rollBack();
      }
      throw $exception;
    }

    return [
      'contract_version' => 'effect-application-v1',
      'action_id' => (string) $batch['action_id'],
      'source' => $batch['source'],
      'target_results' => $target_results,
      'damage_packets' => $damage_packets,
      'state_effect_packets' => $state_packets,
      'context' => [
        'encounter_id' => $context['encounter_id'] ?? NULL,
        'campaign_id' => $context['campaign_id'] ?? NULL,
      ],
    ];
  }

  /**
   * @param array<string, mixed> $batch
   * @param array<string, mixed> $target
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $result
   *
   * @return array{
   *   damage_packets: array<int, array<string, mixed>>,
   *   state_packets: array<int, array<string, mixed>>
   * }
   */
  private function buildPackets(
    array $batch,
    array $target,
    array $mutation,
    array $result
  ): array {
    $source_ref = (string) (
      $batch['source']['entity_ref']
      ?? $batch['source']['id']
      ?? ''
    );
    $target_ref = (string) (
      $target['entity_ref'] ?? $target['id'] ?? ''
    );
    $damage_packets = [];
    $state_packets = [];
    if ($mutation['kind'] === 'damage') {
      foreach ((array) ($mutation['components'] ?? []) as $component) {
        $amount = (int) ($component['amount'] ?? 0);
        if ($amount <= 0) {
          continue;
        }
        $damage_packets[] =
          $this->resolutionContract->buildDamageApplicationPacket(
            $source_ref,
            $target_ref,
            (string) ($mutation['delivery'] ?? 'effect'),
            $amount,
            (string) ($component['damage_type'] ?? 'physical'),
            array_map(
              'strval',
              (array) ($component['traits'] ?? [])
            ),
            [
              'action_id' => (string) $batch['action_id'],
              'target_scope' => (string) $target['scope'],
              'mutation_result' => $result,
            ]
          );
      }
    }
    else {
      $state_packets[] =
        $this->resolutionContract->buildStateEffectChangePacket(
          $source_ref,
          $target_ref,
          (string) ($mutation['effect_kind'] ?? $target['scope']),
          (string) (
            $mutation['effect_name']
            ?? $mutation['condition']
            ?? $mutation['kind']
          ),
          (string) ($mutation['change_type'] ?? 'apply'),
          isset($mutation['value'])
            ? (int) $mutation['value']
            : NULL,
          [
            'action_id' => (string) $batch['action_id'],
            'target_scope' => (string) $target['scope'],
            'mutation_result' => $result,
          ]
        );
    }
    return [
      'damage_packets' => $damage_packets,
      'state_packets' => $state_packets,
    ];
  }

}
