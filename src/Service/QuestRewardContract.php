<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Validates and normalizes concrete quest rewards.
 */
final class QuestRewardContract {

  public const DEFAULT_BASE_XP = 100;

  /**
   * Completes an authored replacement reward without changing explicit values.
   */
  public static function completeAuthoredReward(array $reward, array $previous = []): array {
    $completed = $reward + array_intersect_key($previous, array_flip(['xp', 'gold', 'items', 'reputation'])) + [
      'xp' => self::DEFAULT_BASE_XP,
      'gold' => 0,
      'items' => [],
    ];
    if (is_array($completed['items']) && array_is_list($completed['items'])) {
      foreach ($completed['items'] as &$item) {
        $item = self::authoredItem($item);
      }
      unset($item);
    }
    return $completed;
  }

  /**
   * Converts an authored item identifier to the concrete reward item shape.
   */
  public static function authoredItem(mixed $item): mixed {
    return is_string($item) && trim($item) !== ''
      ? ['item_id' => trim($item), 'quantity' => 1]
      : $item;
  }

  /**
   * Normalizes concrete item rewards.
   *
   * @return array<int, array<string, mixed>>
   *   Entries with item identity, quantity and source payload.
   */
  public static function normalizeItems(mixed $raw_items): array {
    if (!is_array($raw_items) || !array_is_list($raw_items)) {
      throw new \RuntimeException('Quest reward contract violation: items must be a list.');
    }

    $normalized = [];
    foreach ($raw_items as $item) {
      if (!is_array($item)) {
        throw new \RuntimeException('Quest reward contract violation: every reward item must be an object.');
      }

      $item_id = trim((string) ($item['item_id'] ?? ''));
      if ($item_id === '') {
        throw new \RuntimeException('Quest reward contract violation: reward item is missing item_id.');
      }

      $quantity = $item['quantity'] ?? 1;
      if (!is_int($quantity) || $quantity < 1) {
        throw new \RuntimeException(sprintf(
          'Quest reward contract violation: item %s has invalid quantity.',
          $item_id
        ));
      }

      $normalized[] = [
        'item_id' => $item_id,
        'quantity' => $quantity,
        'source' => $item,
      ];
    }

    return $normalized;
  }

  /**
   * Validates the concrete quest reward contract.
   *
   * @return array{xp:int,gold:int,items:array<int,array<string,mixed>>,reputation:array}
   *   Normalized rewards.
   */
  public static function validate(mixed $decoded_rewards, string $quest_id): array {
    if (!is_array($decoded_rewards)) {
      throw new \RuntimeException(sprintf(
        'Quest reward contract violation for %s: generated_rewards must decode to an object.',
        $quest_id
      ));
    }

    foreach (['xp', 'gold', 'items'] as $required_key) {
      if (!array_key_exists($required_key, $decoded_rewards)) {
        throw new \RuntimeException(sprintf(
          'Quest reward contract violation for %s: missing required key "%s".',
          $quest_id,
          $required_key
        ));
      }
    }

    $xp = $decoded_rewards['xp'];
    $gold = $decoded_rewards['gold'];
    if (!is_int($xp) || $xp < 0) {
      throw new \RuntimeException(sprintf(
        'Quest reward contract violation for %s: xp must be a non-negative integer.',
        $quest_id
      ));
    }
    if (!is_int($gold) || $gold < 0) {
      throw new \RuntimeException(sprintf(
        'Quest reward contract violation for %s: gold must be a non-negative integer.',
        $quest_id
      ));
    }

    $items = self::normalizeItems($decoded_rewards['items']);
    $reputation = $decoded_rewards['reputation'] ?? [];
    if (!is_array($reputation) || !array_is_list($reputation)) {
      throw new \RuntimeException(sprintf('Quest reward contract violation for %s: reputation must be a list of {institution, amount}.', $quest_id));
    }
    foreach ($reputation as $row) {
      if (!is_array($row) || array_diff(array_keys($row), ['institution', 'amount']) !== []
        || !is_string($row['institution'] ?? NULL) || trim($row['institution']) === ''
        || !is_int($row['amount'] ?? NULL) || $row['amount'] === 0) {
        throw new \RuntimeException(sprintf('Quest reward contract violation for %s: each reputation row is {institution: library institution, amount: non-zero integer}.', $quest_id));
      }
    }

    return [
      'xp' => $xp,
      'gold' => $gold,
      'items' => $items,
      'reputation' => $reputation,
    ];
  }

}
