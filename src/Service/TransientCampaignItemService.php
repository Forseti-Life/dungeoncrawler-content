<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Owns the lifecycle of campaign items created by temporary runtime effects.
 */
final class TransientCampaignItemService {

  public function __construct(
    private readonly Connection $database,
    private readonly InventoryManagementService $inventory,
  ) {}

  /**
   * Replaces any prior item from the same source and spawns one runtime item.
   */
  public function spawnFromMutation(
    array $mutation,
    string $owner_id,
    array $context,
  ): array {
    $campaign_id = (int) ($context['campaign_id'] ?? 0);
    $owner_id = trim($owner_id);
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    $item = is_array($payload['item'] ?? NULL)
      ? $payload['item']
      : [];
    $source_definition = trim((string) (
      $payload['source_definition']
      ?? $mutation['definition_id']
      ?? $context['action_id']
      ?? ''
    ));
    if ($campaign_id <= 0 || $owner_id === ''
      || trim((string) ($item['id'] ?? '')) === ''
      || trim((string) ($item['name'] ?? '')) === ''
      || $source_definition === '') {
      throw new \InvalidArgumentException(
        'Transient item spawn requires campaign, owner, source, and item identity.'
      );
    }

    $duration_seconds = $this->durationSeconds($mutation);
    if ($duration_seconds <= 0) {
      throw new \InvalidArgumentException(
        "Transient item source '{$source_definition}' requires a positive duration."
      );
    }

    $now = (int) ($context['now'] ?? time());
    $lifecycle = [
      'schema_version' => 'transient-campaign-item-v1',
      'source_definition' => strtolower($source_definition),
      'source_actor_id' => trim((string) (
        $payload['source_actor_id']
        ?? $context['source']['entity_ref']
        ?? $context['source']['id']
        ?? $owner_id
      )),
      'created_at' => $now,
      'expires_at' => $now + $duration_seconds,
      'uses' => 0,
      'max_uses' => max(0, (int) ($payload['max_uses'] ?? 0)),
      'consume_on_use' => !empty($payload['consume_on_use']),
      'usable_by' => strtolower(trim((string) (
        $payload['usable_by'] ?? 'owner'
      ))),
      'allowed_actions' => array_values(array_filter(array_map(
        static fn(mixed $value): string => strtolower(trim((string) $value)),
        (array) ($payload['allowed_actions'] ?? [])
      ))),
      'benefits' => is_array($payload['benefits'] ?? NULL)
        ? $payload['benefits']
        : [],
    ];
    $lifecycle_policy = $lifecycle['usable_by'];
    if (!in_array($lifecycle_policy, ['owner', 'source'], TRUE)) {
      throw new \InvalidArgumentException(
        "Transient item source '{$source_definition}' has unsupported usable_by policy '{$lifecycle_policy}'."
      );
    }

    $this->expireElapsed($campaign_id, $now);
    $transaction = $this->database->startTransaction();
    try {
      $replaced = $this->removeMatchingItems(
        $campaign_id,
        $lifecycle['source_definition'],
        $lifecycle['source_actor_id']
      );
      $item['transient_campaign_item'] = $lifecycle;
      $spawn = $this->inventory->addItemToInventory(
        $owner_id,
        'character',
        $item,
        'carried',
        1,
        $campaign_id
      );
      return [
        'kind' => (string) ($mutation['kind'] ?? 'transient_item_spawn'),
        'item_instance_id' => (string) ($spawn['item_instance_id'] ?? ''),
        'item_id' => (string) ($item['id'] ?? ''),
        'source_definition' => $lifecycle['source_definition'],
        'expires_at' => $lifecycle['expires_at'],
        'replaced_item_instance_ids' => $replaced,
      ];
    }
    catch (\Throwable $exception) {
      if (is_object($transaction) && method_exists($transaction, 'rollBack')) {
        $transaction->rollBack();
      }
      throw $exception;
    }
  }

  /**
   * Uses one active transient item and applies its consumption policy.
   */
  public function use(
    string $item_instance_id,
    string $actor_id,
    int $campaign_id,
    string $action_id = '',
    ?int $now = NULL,
  ): array {
    $row = $this->loadRow($item_instance_id, $campaign_id);
    $state = ItemStateService::decodeStoredInstanceState($row);
    $lifecycle = $this->lifecycle($state, $item_instance_id);
    $now ??= time();

    if ((int) ($lifecycle['expires_at'] ?? 0) <= $now) {
      $this->removeRow($row, $campaign_id);
      throw new \InvalidArgumentException(
        "Transient item instance '{$item_instance_id}' has expired."
      );
    }

    $actor_id = trim($actor_id);
    $owner_id = trim((string) ($row['location_ref'] ?? ''));
    $allowed_actor = ($lifecycle['usable_by'] ?? 'owner') === 'source'
      ? trim((string) ($lifecycle['source_actor_id'] ?? ''))
      : $owner_id;
    if ($actor_id === ''
      || $actor_id !== $allowed_actor
      || $owner_id !== $actor_id) {
      throw new \InvalidArgumentException(
        "Transient item instance '{$item_instance_id}' is not usable by '{$actor_id}'."
      );
    }

    $allowed_actions = array_map(
      'strval',
      (array) ($lifecycle['allowed_actions'] ?? [])
    );
    $action_id = strtolower(trim($action_id));
    if ($allowed_actions !== [] && !in_array($action_id, $allowed_actions, TRUE)) {
      throw new \InvalidArgumentException(
        "Transient item instance '{$item_instance_id}' cannot be used for '{$action_id}'."
      );
    }

    $uses = (int) ($lifecycle['uses'] ?? 0);
    $max_uses = (int) ($lifecycle['max_uses'] ?? 0);
    if ($max_uses > 0 && $uses >= $max_uses) {
      throw new \InvalidArgumentException(
        "Transient item instance '{$item_instance_id}' has no uses remaining."
      );
    }

    $benefits = is_array($lifecycle['benefits'] ?? NULL)
      ? $lifecycle['benefits']
      : [];
    $next_uses = $uses + 1;
    if (!empty($lifecycle['consume_on_use']) || ($max_uses > 0 && $next_uses >= $max_uses)) {
      $this->inventory->consumeItemTransaction(
        ['owner_id' => $owner_id, 'owner_type' => 'character'],
        $item_instance_id,
        1,
        $campaign_id
      );
    }
    else {
      $lifecycle['uses'] = $next_uses;
      $state['transient_campaign_item'] = $lifecycle;
      $this->database->update('dc_campaign_item_instances')
        ->fields([
          'state_data' => json_encode($state, JSON_THROW_ON_ERROR),
          'updated' => $now,
        ])
        ->condition('campaign_id', $campaign_id)
        ->condition('item_instance_id', $item_instance_id)
        ->execute();
    }

    return [
      'item_instance_id' => $item_instance_id,
      'item_id' => (string) ($row['item_id'] ?? ''),
      'source_definition' => (string) ($lifecycle['source_definition'] ?? ''),
      'uses' => $next_uses,
      'consumed' => !empty($lifecycle['consume_on_use'])
        || ($max_uses > 0 && $next_uses >= $max_uses),
      'benefits' => $benefits,
    ];
  }

  /**
   * Expires elapsed transient campaign items.
   *
   * @return array<int, string>
   *   Expired item instance ids.
   */
  public function expireElapsed(?int $campaign_id = NULL, ?int $now = NULL): array {
    $query = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i');
    if ($campaign_id !== NULL) {
      $query->condition('campaign_id', $campaign_id);
    }
    $expired = [];
    foreach ($query->execute()->fetchAllAssoc('item_instance_id') as $row) {
      $row = (array) $row;
      $state = ItemStateService::decodeStoredInstanceState($row);
      $lifecycle = $state['transient_campaign_item'] ?? NULL;
      if (!is_array($lifecycle)
        || (int) ($lifecycle['expires_at'] ?? 0) > ($now ?? time())) {
        continue;
      }
      $expired[] = (string) $row['item_instance_id'];
      $this->removeRow($row, (int) $row['campaign_id']);
    }
    return $expired;
  }

  /**
   * Finds an active item from one source that the actor may use.
   */
  public function findUsable(
    string $actor_id,
    string $source_definition,
    int $campaign_id,
    ?string $action_id = NULL,
  ): ?array {
    $actor_id = trim($actor_id);
    $source_definition = strtolower(trim($source_definition));
    $this->expireElapsed($campaign_id);
    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchAllAssoc('item_instance_id');
    foreach ($rows as $row) {
      $row = (array) $row;
      $state = ItemStateService::decodeStoredInstanceState($row);
      $lifecycle = $state['transient_campaign_item'] ?? NULL;
      if (!is_array($lifecycle)
        || strtolower((string) ($lifecycle['source_definition'] ?? ''))
          !== $source_definition) {
        continue;
      }
      $allowed_actor = ($lifecycle['usable_by'] ?? 'owner') === 'source'
        ? (string) ($lifecycle['source_actor_id'] ?? '')
        : (string) ($row['location_ref'] ?? '');
      $allowed_actions = array_map(
        'strval',
        (array) ($lifecycle['allowed_actions'] ?? [])
      );
      if ($allowed_actor !== $actor_id
        || (string) ($row['location_ref'] ?? '') !== $actor_id
        || ($action_id !== NULL
          && $allowed_actions !== []
          && !in_array(strtolower($action_id), $allowed_actions, TRUE))) {
        continue;
      }
      return [
        'item_instance_id' => (string) ($row['item_instance_id'] ?? ''),
        'item_id' => (string) ($row['item_id'] ?? ''),
        'state' => $state,
        'lifecycle' => $lifecycle,
      ];
    }
    return NULL;
  }

  private function durationSeconds(array $mutation): int {
    $duration = is_array($mutation['duration'] ?? NULL)
      ? $mutation['duration']
      : [];
    $seconds = (int) ($duration['seconds'] ?? 0);
    if (strtolower((string) ($duration['type'] ?? '')) === 'fixed_seconds'
      && $seconds > 0) {
      return $seconds;
    }
    return 0;
  }

  /**
   * @return array<int, string>
   */
  private function removeMatchingItems(
    int $campaign_id,
    string $source_definition,
    string $source_actor_id,
  ): array {
    $removed = [];
    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchAllAssoc('item_instance_id');
    foreach ($rows as $row) {
      $row = (array) $row;
      $state = ItemStateService::decodeStoredInstanceState($row);
      $lifecycle = $state['transient_campaign_item'] ?? NULL;
      if (!is_array($lifecycle)
        || strtolower((string) ($lifecycle['source_definition'] ?? ''))
          !== $source_definition
        || (string) ($lifecycle['source_actor_id'] ?? '') !== $source_actor_id) {
        continue;
      }
      $removed[] = (string) $row['item_instance_id'];
      $this->removeRow($row, $campaign_id);
    }
    return $removed;
  }

  private function removeRow(array $row, int $campaign_id): void {
    $item_instance_id = trim((string) ($row['item_instance_id'] ?? ''));
    $owner_id = trim((string) ($row['location_ref'] ?? ''));
    if ($item_instance_id === '' || $owner_id === '') {
      throw new \RuntimeException('Transient item row has no canonical identity.');
    }
    $owner_type = match (strtolower((string) ($row['location_type'] ?? ''))) {
      'container' => 'container',
      'room' => 'room',
      default => 'character',
    };
    $this->inventory->removeItemFromInventory(
      $owner_id,
      $owner_type,
      $item_instance_id,
      (int) ($row['quantity'] ?? 1),
      $campaign_id
    );
  }

  private function loadRow(string $item_instance_id, int $campaign_id): array {
    $row = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('campaign_id', $campaign_id)
      ->condition('item_instance_id', $item_instance_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \InvalidArgumentException(
        "Transient item instance '{$item_instance_id}' was not found."
      );
    }
    return $row;
  }

  private function lifecycle(array $state, string $item_instance_id): array {
    $lifecycle = $state['transient_campaign_item'] ?? NULL;
    if (!is_array($lifecycle)) {
      throw new \InvalidArgumentException(
        "Item instance '{$item_instance_id}' is not transient campaign state."
      );
    }
    return $lifecycle;
  }

}
