<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Applies canonical mutations to one campaign item instance.
 */
final class ItemEffectTargetAdapter implements EffectTargetAdapterInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly EffectInstanceService $effects,
  ) {}

  public function scope(): string {
    return 'item';
  }

  public function capabilities(): array {
    return [
      'damageable',
      'conditionable',
      'effect_host',
      'durability',
      'broken_state',
    ];
  }

  public function applyMutation(
    array $target,
    array $mutation,
    array $context
  ): array {
    if (in_array(
      (string) $mutation['kind'],
      ['modifier_effect', 'effect_instance_upsert', 'effect_instance_remove'],
      TRUE
    )) {
      if ((string) $mutation['kind'] === 'effect_instance_remove') {
        return [
          'kind' => 'effect_instance_remove',
          'expired' => $this->effects->expireTargetEffectDefinition(
            'item',
            (string) $target['id'],
            (string) ($mutation['definition_id']
              ?? $mutation['effect_name']
              ?? '')
          ),
        ];
      }
      return [
        'kind' => (string) $mutation['kind'],
        'effect_instance' => $this->effects->upsertTargetEffectInstance(
          $target,
          (array) ($context['source'] ?? []),
          $mutation,
          $context
        ),
      ];
    }

    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('item_instance_id', (string) $target['id']);
    if (isset($context['campaign_id'])) {
      $query->condition('campaign_id', (int) $context['campaign_id']);
    }
    $row = $query->range(0, 1)->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(
        "Item effect target '{$target['id']}' was not found."
      );
    }
    $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
    $state = is_array($state) ? $state : [];
    $kind = (string) $mutation['kind'];

    if ($kind === 'damage') {
      $hp = $state['hit_points']['current'] ?? $state['hp'] ?? NULL;
      $broken_threshold = (int) (
        $state['hit_points']['broken_threshold']
        ?? $state['broken_threshold']
        ?? 0
      );
      if (!is_numeric($hp)) {
        throw new \RuntimeException(
          "Item '{$target['id']}' has no canonical hit-point state."
        );
      }
      $incoming = 0;
      $hardness = (int) ($state['hardness'] ?? 0);
      foreach ((array) ($mutation['components'] ?? []) as $component) {
        $incoming += max(
          0,
          (int) ($component['amount'] ?? 0) - $hardness
        );
      }
      $new_hp = max(0, (int) $hp - $incoming);
      $broken = $new_hp <= $broken_threshold && $new_hp > 0;
      if (is_array($state['hit_points'] ?? NULL)) {
        $state['hit_points']['current'] = $new_hp;
      }
      else {
        $state['hp'] = $new_hp;
      }
      $state['broken'] = $broken;
      $state['destroyed'] = $new_hp === 0;
    }
    elseif ($kind === 'durability') {
      $delta = (int) ($mutation['amount'] ?? 0);
      if (is_array($state['hit_points'] ?? NULL)) {
        $state['hit_points']['current'] = max(
          0,
          min(
            (int) ($state['hit_points']['maximum']
              ?? $state['hit_points']['current']
              ?? 0),
            (int) ($state['hit_points']['current'] ?? 0) + $delta
          )
        );
      }
      else {
        $state['hp'] = max(0, (int) ($state['hp'] ?? 0) + $delta);
      }
    }
    elseif ($kind === 'broken_state') {
      $state['broken'] = (bool) ($mutation['broken'] ?? TRUE);
    }
    elseif ($kind === 'item_condition') {
      $condition = trim((string) ($mutation['condition'] ?? ''));
      if ($condition === '') {
        throw new \InvalidArgumentException(
          'item_condition mutation requires a condition.'
        );
      }
      $conditions = (array) ($state['conditions'] ?? []);
      if (!empty($mutation['remove'])) {
        $conditions = array_values(array_filter(
          $conditions,
          static fn(mixed $value): bool => (string) $value !== $condition
        ));
      }
      elseif (!in_array($condition, $conditions, TRUE)) {
        $conditions[] = $condition;
      }
      $state['conditions'] = $conditions;
    }
    else {
      throw new \RuntimeException(
        "Item target adapter has no implementation for '{$kind}'."
      );
    }

    $this->database->update('dc_campaign_item_instances')
      ->fields([
        'state_data' => json_encode(
          $state,
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ),
        'updated' => time(),
      ])
      ->condition('id', (int) $row['id'])
      ->execute();
    return [
      'kind' => $kind,
      'item_instance_id' => (string) $target['id'],
      'state' => $state,
    ];
  }

}
