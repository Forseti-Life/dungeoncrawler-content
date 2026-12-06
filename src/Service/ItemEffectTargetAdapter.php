<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\PoisonInspection;

use Drupal\Core\Database\Connection;

/**
 * Applies canonical mutations to one campaign item instance.
 */
final class ItemEffectTargetAdapter implements EffectTargetAdapterInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly EffectInstanceService $effects,
    private readonly ?DismantledItemService $dismantledItems = NULL,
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
      'movable',
      'inspectable',
    ];
  }

  public function applyMutation(
    array $target,
    array $mutation,
    array $context
  ): array {
    $effect_mutation = in_array(
      (string) $mutation['kind'],
      ['modifier_effect', 'effect_instance_upsert', 'effect_instance_remove'],
      TRUE
    );
    // Effect mutations identify items without a campaign-scoped lookup.
    $campaign_id = !$effect_mutation && isset($context['campaign_id'])
      ? (int) $context['campaign_id'] : NULL;
    $transaction = $this->database->startTransaction();
    try {
      (new StorylineActorSourceBindingStorage($this->database))
        ->assertCampaignInventoryCompositionReady($campaign_id, TRUE);
      return $this->applyGuardedMutation($target, $mutation, $context, $effect_mutation);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Applies an item mutation while its composition guard is held.
   */
  private function applyGuardedMutation(array $target, array $mutation, array $context, bool $effect_mutation): array {
    if ($effect_mutation) {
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
    $row = $query->range(0, 1)->forUpdate()->execute()->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(
        "Item effect target '{$target['id']}' was not found."
      );
    }
    $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
    $state = is_array($state) ? $state : [];
    $kind = (string) $mutation['kind'];
    if ($kind === 'item_disassemble') {
      if ($this->dismantledItems === NULL) {
        throw new \RuntimeException(
          'Item disassembly requires DismantledItemService.'
        );
      }
      return $this->dismantledItems->dismantle(
        (int) ($context['campaign_id'] ?? 0),
        (string) (
          $context['source']['entity_ref']
          ?? $context['source']['id']
          ?? ''
        ),
        (string) ($target['id'] ?? ''),
        (string) (
          $mutation['source_definition']
          ?? $context['action_id']
          ?? ''
        )
      );
    }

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
    elseif ($kind === 'movement') {
      if (!in_array(
        strtolower((string) ($row['location_type'] ?? '')),
        ['room', 'world'],
        TRUE
      )) {
        throw new \RuntimeException(
          "Item '{$target['id']}' is not an unattended room item."
        );
      }
      $definition_payload = $this->resolveItemDefinitionPayload(
        $row,
        $state
      );
      $raw_bulk = $state['bulk']
        ?? $state['inventory_metadata']['bulk']
        ?? $state['definition']['bulk']
        ?? $definition_payload['bulk']
        ?? NULL;
      $bulk = $this->normalizeBulk($raw_bulk);
      if ($bulk === NULL) {
        throw new \RuntimeException(
          "Item '{$target['id']}' has no canonical Bulk value."
        );
      }
      $maximum_bulk = (float) ($mutation['max_bulk'] ?? 0);
      if ((float) $bulk > $maximum_bulk) {
        throw new \InvalidArgumentException(sprintf(
          "Item '%s' Bulk exceeds this movement effect's limit.",
          $target['id']
        ));
      }
      $to = is_array($mutation['to'] ?? NULL)
        ? $mutation['to']
        : [];
      if (!is_numeric($to['q'] ?? NULL)
        || !is_numeric($to['r'] ?? NULL)) {
        throw new \InvalidArgumentException(
          'Item movement requires destination q and r coordinates.'
        );
      }
      $placement = is_array($state['placement'] ?? NULL)
        ? $state['placement']
        : [];
      $from = is_array($placement['hex'] ?? NULL)
        ? $placement['hex']
        : [];
      if (!is_numeric($from['q'] ?? NULL)
        || !is_numeric($from['r'] ?? NULL)) {
        throw new \RuntimeException(
          "Item '{$target['id']}' has no campaign placement."
        );
      }
      $dq = (int) $to['q'] - (int) $from['q'];
      $dr = (int) $to['r'] - (int) $from['r'];
      $distance_hexes = max(abs($dq), abs($dr), abs($dq + $dr));
      $maximum_distance_ft = (int) (
        $mutation['max_distance_ft'] ?? 0
      );
      if ($distance_hexes * 5 > $maximum_distance_ft) {
        throw new \InvalidArgumentException(sprintf(
          "Item '%s' destination exceeds the movement limit of %d feet.",
          $target['id'],
          $maximum_distance_ft
        ));
      }
      $state['placement'] = $placement;
      $state['placement']['hex'] = [
        'q' => (int) $to['q'],
        'r' => (int) $to['r'],
      ];
      $room_id = trim((string) (
        $mutation['room_id'] ?? $state['placement']['room_id'] ?? ''
      ));
      $current_room = trim((string) ($row['location_ref'] ?? ''));
      if ($room_id !== ''
        && $current_room !== ''
        && $room_id !== $current_room) {
        throw new \InvalidArgumentException(
          'Item movement cannot transfer an item between rooms.'
        );
      }
      if ($room_id !== '') {
        $state['placement']['room_id'] = $room_id;
      }
    }
    elseif ($kind === 'inspect') {
      $schema_data = $this->resolveItemDefinitionPayload($row, $state);
      if ($schema_data === [] || !is_array($schema_data)) {
        throw new \RuntimeException(sprintf(
          "Item '%s' has no canonical definition payload for inspection.",
          $target['id']
        ));
      }
      if (strtolower((string) ($mutation['inspection_type'] ?? ''))
        === 'poison') {
        return ['kind' => 'inspect'] + PoisonInspection::inspect([
          'schema_data' => $schema_data,
          'state' => $state,
        ], !empty($mutation['include_details'])) + [
          'item_instance_id' => (string) $target['id'],
          'item_id' => (string) ($row['item_id'] ?? ''),
        ];
      }
      $magic_stats = is_array($schema_data['magic_stats'] ?? NULL)
        ? $schema_data['magic_stats']
        : [];
      $magical = array_key_exists('magical', $schema_data)
        ? (bool) $schema_data['magical']
        : (array_key_exists('magical', $state)
          ? (bool) $state['magical']
          : $magic_stats !== []);
      $school = trim((string) (
        $schema_data['school']
        ?? $magic_stats['school']
        ?? $state['magic_school']
        ?? ''
      ));
      if ($magical && $school === '') {
        throw new \RuntimeException(sprintf(
          "Magical item '%s' has no canonical school for Read Aura.",
          $target['id']
        ));
      }
      return [
        'kind' => 'inspect',
        'item_instance_id' => (string) $target['id'],
        'item_id' => (string) ($row['item_id'] ?? ''),
        'magical' => $magical,
        'school' => $magical ? $school : NULL,
      ];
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

  /**
   * Resolve the current published item definition used by an instance.
   *
   * @param array<string, mixed> $row
   * @param array<string, mixed> $state
   *
   * @return array<string, mixed>
   */
  private function resolveItemDefinitionPayload(
    array $row,
    array $state
  ): array {
    if (is_array($state['transient_campaign_item'] ?? NULL) && is_array($state['definition_payload'] ?? NULL)) {
      return $state['definition_payload'];
    }
    $published = (new CanonicalItemVersionStorage($this->database))
      ->loadCurrent((string) ($row['item_id'] ?? ''));
    return $this->decodeDefinitionPayload(
      (string) $published['schema_data'],
      (string) ($row['item_instance_id'] ?? '')
    );
  }

  /**
   * @return array<string, mixed>
   */
  private function decodeDefinitionPayload(
    string $encoded,
    string $instance_id
  ): array {
    $payload = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
      throw new \UnexpectedValueException(
        'item_definition_payload_invalid:' . $instance_id
      );
    }
    return $payload;
  }

  private function normalizeBulk(mixed $bulk): ?float {
    if (is_numeric($bulk)) {
      return (float) $bulk;
    }
    $token = strtolower(trim((string) $bulk));
    return match ($token) {
      'l', 'light' => 0.1,
      'n', 'negligible' => 0.0,
      '' => NULL,
      default => throw new \UnexpectedValueException(
        "Unsupported item Bulk value '{$bulk}'."
      ),
    };
  }

}
