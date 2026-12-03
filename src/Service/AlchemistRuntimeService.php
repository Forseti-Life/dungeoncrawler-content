<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Alchemist research field, formula, reagent, and infusion state.
 */
final class AlchemistRuntimeService {

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $field = strtolower(trim((string) (
      $character_data['alchemist_state']['research_field']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    $fields = CharacterRulesCatalog::CLASSES['alchemist']
      ['research_field']['options'];
    if ($field !== '' && !isset($fields[$field])) {
      throw new \RuntimeException(
        "Unsupported Alchemist research field '{$field}'."
      );
    }
    $character_data['alchemist_state'] = array_replace_recursive([
      'research_field' => $field,
      'formula_book' => [],
      'infused_reagents' => 0,
      'infused_items' => [],
      'perpetual_infusions' => [],
    ], is_array($character_data['alchemist_state'] ?? NULL)
      ? $character_data['alchemist_state']
      : []);
    return $character_data;
  }

  /**
   * Select a permanent research field.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectResearchField(
    array $character_data,
    string $field
  ): array {
    $character_data = $this->initialize($character_data);
    $field = strtolower(trim($field));
    if (!isset(CharacterRulesCatalog::CLASSES['alchemist']
      ['research_field']['options'][$field])) {
      throw new \RuntimeException(
        "Unsupported Alchemist research field '{$field}'."
      );
    }
    $existing = (string) (
      $character_data['alchemist_state']['research_field']
    );
    if ($existing !== '' && $existing !== $field) {
      throw new \RuntimeException(
        "Alchemist research field '{$existing}' cannot be changed to "
        . "'{$field}'."
      );
    }
    $character_data['alchemist_state']['research_field'] = $field;
    $character_data['subclass'] = $field;
    $character_data['basicInfo']['subclass'] = $field;
    $character_data['features']['feats'] = is_array(
      $character_data['features']['feats'] ?? NULL
    ) ? $character_data['features']['feats'] : [];
    if (!in_array(
      'alchemical-crafting',
      array_column($character_data['features']['feats'], 'id'),
      TRUE
    )) {
      $character_data['features']['feats'][] = [
        'id' => 'alchemical-crafting',
      ];
    }
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addFormula(array $character_data, string $formula): array {
    $character_data = $this->initialize($character_data);
    $formula = strtolower(trim($formula));
    if ($formula === '') {
      throw new \InvalidArgumentException(
        'An Alchemist formula ID is required.'
      );
    }
    $character_data['alchemist_state']['formula_book'] = array_values(
      array_unique(array_merge(
        (array) $character_data['alchemist_state']['formula_book'],
        [$formula]
      ))
    );
    return $character_data;
  }

  /**
   * Refresh infused reagents and clear expired infused items.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function dailyPreparations(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $level = (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    );
    $intelligence = (int) floor((((int) (
      $character_data['abilities']['intelligence'] ?? 10
    )) - 10) / 2);
    $character_data['alchemist_state']['infused_reagents'] = max(
      1,
      $level + $intelligence
    );
    $character_data['alchemist_state']['infused_items'] = [];
    return $character_data;
  }

  /**
   * Select two known perpetual infusion formulas at the supported levels.
   *
   * @param list<string> $formulas
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectPerpetualInfusions(
    array $character_data,
    array $formulas
  ): array {
    $character_data = $this->initialize($character_data);
    $level = (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    );
    if ($level < 7) {
      throw new \RuntimeException(
        'Perpetual Infusions unlock at Alchemist level 7.'
      );
    }
    $formulas = array_values(array_unique(array_map(
      static fn(mixed $formula): string => strtolower(trim((string) $formula)),
      $formulas
    )));
    if (count($formulas) !== 2 || in_array(
      '',
      $formulas,
      TRUE
    )) {
      throw new \InvalidArgumentException(
        'Select exactly two perpetual infusion formulas.'
      );
    }
    $missing = array_diff(
      $formulas,
      (array) $character_data['alchemist_state']['formula_book']
    );
    if ($missing !== []) {
      throw new \RuntimeException(
        'Perpetual infusion formulas must be in the formula book: '
        . implode(', ', $missing)
      );
    }
    $character_data['alchemist_state']['perpetual_infusions'] = $formulas;
    return $character_data;
  }

  /**
   * Create one or more items through Advanced or Quick Alchemy.
   *
   * @param list<array{id:string,level:int,signature?:bool,category?:string}> $items
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function createInfusedItems(
    array $character_data,
    array $items,
    string $activity = 'quick'
  ): array {
    $character_data = $this->initialize($character_data);
    $activity = strtolower(trim($activity));
    if (!in_array($activity, ['quick', 'advanced'], TRUE)) {
      throw new \InvalidArgumentException(
        "Unsupported Alchemy activity '{$activity}'."
      );
    }
    $level = (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    );
    $limit = $activity === 'advanced'
      ? count($items)
      : ($level >= 15 ? 3 : ($level >= 9 ? 2 : 1));
    if (count($items) < 1 || count($items) > $limit) {
      throw new \InvalidArgumentException(
        ucfirst($activity) . " Alchemy supports 1-{$limit} item batches "
        . 'at this level.'
      );
    }
    $remaining = (int) (
      $character_data['alchemist_state']['infused_reagents']
    );
    $formulas = (array) (
      $character_data['alchemist_state']['formula_book']
    );
    $perpetual = (array) (
      $character_data['alchemist_state']['perpetual_infusions']
    );
    $created = [];
    foreach ($items as $item) {
      $id = strtolower(trim((string) ($item['id'] ?? '')));
      $item_level = (int) ($item['level'] ?? 0);
      if (!in_array($id, $formulas, TRUE)) {
        throw new \RuntimeException(
          "Alchemical formula '{$id}' is not in the formula book."
        );
      }
      if ($item_level > $level) {
        throw new \RuntimeException(
          "Alchemical item '{$id}' exceeds Alchemist level {$level}."
        );
      }
      $free = $activity === 'quick' && in_array($id, $perpetual, TRUE);
      if (!$free && $remaining < 1) {
        throw new \RuntimeException(
          'No infused reagents remain for Alchemy.'
        );
      }
      if (!$free) {
        $remaining--;
      }
      $created[] = [
        'id' => $id,
        'quantity' => $activity === 'advanced'
          ? (!empty($item['signature']) ? 3 : 2)
          : 1,
        'expires' => $activity === 'quick' ? 'next_turn' : 'daily_prep',
      ];
    }
    $character_data['alchemist_state']['infused_reagents'] = $remaining;
    $character_data['alchemist_state']['infused_items'] = array_values(
      array_merge(
        (array) $character_data['alchemist_state']['infused_items'],
        $created
      )
    );
    return $character_data;
  }

}
