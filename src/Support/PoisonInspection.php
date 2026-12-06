<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Support;

final class PoisonInspection {

  /**
   * Inspect canonical target state without mutating it.
   *
   * @return array{poisonous:bool,poison_types:array<int,string>}
   */
  public static function inspect(
    mixed $state,
    bool $include_details
  ): array {
    $types = [];
    self::collectPoisonTypes($state, $types);
    $types = array_values(array_unique(array_filter($types)));
    return [
      'poisonous' => $types !== [],
      'poison_types' => $include_details ? $types : [],
    ];
  }

  /**
   * @param array<int,string> $types
   */
  private static function collectPoisonTypes(
    mixed $value,
    array &$types
  ): void {
    if (!is_array($value)) {
      return;
    }
    foreach ($value as $key => $child) {
      $normalized_key = strtolower(trim((string) preg_replace(
        '/[^a-z0-9]+/',
        '_',
        (string) $key
      ), '_'));
      if (in_array($normalized_key, [
        'name',
        'id',
        'item_id',
        'content_id',
        'condition',
        'condition_type',
        'damage_type',
        'poison_type',
        'trait',
      ], TRUE) && is_string($child)) {
        $label = strtolower(trim($child));
        if ($normalized_key === 'poison_type'
          || str_contains($label, 'poison')
          || str_contains($label, 'venom')) {
          $types[] = $label;
        }
      }
      if (in_array($normalized_key, [
        'poison',
        'poisoned',
        'poisons',
        'poison_types',
        'venom',
        'venomous',
      ], TRUE)) {
        if (is_bool($child) && $child) {
          $types[] = $normalized_key === 'venomous'
            ? 'venomous'
            : 'poison';
        }
        elseif (is_string($child) && trim($child) !== '') {
          $types[] = strtolower(trim($child));
        }
        elseif (is_array($child) && $child !== []) {
          foreach ($child as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
              $types[] = strtolower(trim($entry));
            }
            elseif (is_array($entry)) {
              self::collectPoisonTypes($entry, $types);
            }
          }
        }
      }
      if ($normalized_key === 'traits' && is_array($child)) {
        foreach ($child as $trait) {
          $label = strtolower(trim((string) $trait));
          if (str_contains($label, 'poison') || str_contains($label, 'venom')) {
            $types[] = $label;
          }
        }
      }
      if (is_array($child)) {
        self::collectPoisonTypes($child, $types);
      }
    }
  }

}
