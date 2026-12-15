<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical runtime and persistence normalization for character documents.
 */
final class CharacterDocumentNormalizer {

  private const DEFAULT_ACTOR_GOALS = ['Gain XP', 'Gain Treasure'];

  public static function getLegacySelectedCantripIds(array $character_data): array {
    $cantrips = is_array($character_data['cantrips'] ?? NULL) ? $character_data['cantrips'] : [];
    return array_values(array_filter($cantrips, static fn($value): bool => is_string($value) && trim($value) !== ''));
  }

  public static function getLegacySelectedFirstLevelSpellIds(array $character_data): array {
    $first_level = is_array($character_data['spells_first'] ?? NULL) ? $character_data['spells_first'] : [];
    return array_values(array_filter($first_level, static fn($value): bool => is_string($value) && trim($value) !== ''));
  }

  public static function normalizeCharacterActions(mixed $actions): array {
    $payload = is_array($actions) ? $actions : [];
    $three_action = is_array($payload['threeActionEconomy'] ?? NULL)
      ? $payload['threeActionEconomy']
      : (is_array($payload['three_action_economy'] ?? NULL) ? $payload['three_action_economy'] : []);

    $actions_remaining = $three_action['actionsRemaining'] ?? $three_action['actions_remaining'] ?? 3;
    if (!is_numeric($actions_remaining)) {
      $actions_remaining = 3;
    }
    $actions_remaining = max(0, min(3, (int) $actions_remaining));

    $reaction_available = $three_action['reactionAvailable'] ?? $three_action['reaction_available'] ?? TRUE;
    $available_actions = $payload['availableActions'] ?? $payload['available_actions'] ?? [];
    if (!is_array($available_actions)) {
      $available_actions = [];
    }

    return [
      'threeActionEconomy' => [
        'actionsRemaining' => $actions_remaining,
        'reactionAvailable' => (bool) $reaction_available,
      ],
      'availableActions' => $available_actions,
    ];
  }

  public static function normalizeActorGoals(array|string|null $goals, string $motivations = ''): array {
    $items = [];
    if (is_array($goals)) {
      $items = $goals;
    }
    elseif (is_string($goals) && trim($goals) !== '') {
      $items = preg_split('/[;\n\r]+/', $goals) ?: [];
    }

    $combined = [];
    foreach ($items as $goal) {
      if (!is_string($goal)) {
        continue;
      }
      $trimmed = trim($goal);
      if ($trimmed !== '') {
        $combined[] = $trimmed;
      }
    }

    if (trim($motivations) !== '') {
      $motivated_items = preg_split('/[;\n\r]+/', $motivations) ?: [];
      foreach ($motivated_items as $motivated_item) {
        $trimmed = trim((string) $motivated_item);
        if ($trimmed !== '') {
          $combined[] = $trimmed;
        }
      }
    }

    foreach (self::DEFAULT_ACTOR_GOALS as $default_goal) {
      $combined[] = $default_goal;
    }

    $seen = [];
    $normalized = [];
    foreach ($combined as $goal) {
      $key = strtolower($goal);
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $normalized[] = $goal;
    }

    return $normalized;
  }

  public static function synchronizeCompatibilityMirrors(array $character_data): array {
    $features = is_array($character_data['features'] ?? NULL) ? $character_data['features'] : [];
    $features['ancestryFeatures'] = is_array($features['ancestryFeatures'] ?? NULL) ? $features['ancestryFeatures'] : [];
    $features['classFeatures'] = is_array($features['classFeatures'] ?? NULL) ? $features['classFeatures'] : [];
    $raw_feat_selections = [];
    if (array_key_exists('feat_selections', $character_data) && is_array($character_data['feat_selections'])) {
      $raw_feat_selections = $character_data['feat_selections'];
    }
    elseif (is_array($features['featSelections'] ?? NULL)) {
      $raw_feat_selections = $features['featSelections'];
    }
    $features['featSelections'] = self::normalizeFeatSelectionsForMirror($raw_feat_selections);

    $raw_feature_feats = (!empty($features['feats']) && is_array($features['feats']))
      ? $features['feats']
      : (is_array($character_data['feats'] ?? NULL) ? $character_data['feats'] : []);
    $normalized_feature_feats = self::normalizeFeatureEntriesForMirror($raw_feature_feats);
    $stored_feature_feats = self::buildStoredFeatRefsForMirror($normalized_feature_feats);
    $features['feats'] = $stored_feature_feats;
    $character_data['features'] = $features;
    $character_data['feats'] = $stored_feature_feats;
    $character_data['feat_selections'] = $features['featSelections'];

    $spells = is_array($character_data['spells'] ?? NULL) ? $character_data['spells'] : [];
    if ($spells !== []) {
      unset($character_data['cantrips'], $character_data['spells_first']);
    }
    elseif (!empty($character_data['cantrips']) || !empty($character_data['spells_first'])) {
      $character_data['cantrips'] = self::getLegacySelectedCantripIds($character_data);
      $character_data['spells_first'] = self::getLegacySelectedFirstLevelSpellIds($character_data);
    }

    return $character_data;
  }

  public static function normalizePersistentCharacterPayload(array $character_data): array {
    $character_data = self::synchronizeCompatibilityMirrors($character_data);

    $inventory = is_array($character_data['inventory'] ?? NULL) ? $character_data['inventory'] : [];
    $has_currency_payload = $inventory !== []
      || is_array($character_data['currency'] ?? NULL)
      || array_key_exists('gold', $character_data);
    if ($has_currency_payload) {
      $inventory['currency'] = DowntimeEconomyRules::normalizeCurrencyDenominations(
        is_array($inventory['currency'] ?? NULL)
          ? $inventory['currency']
          : (is_array($character_data['currency'] ?? NULL) ? $character_data['currency'] : []),
        isset($character_data['gold']) ? (float) $character_data['gold'] : NULL
      );
      $character_data['inventory'] = $inventory;
      $character_data['gold'] = DowntimeEconomyRules::currencyDenominationsToGoldValue($inventory['currency']);
    }

    if (!empty($character_data['spells']) && is_array($character_data['spells'])) {
      $normalized_spellcasting = SpellCatalogService::normalizeSpellcastingResources(
        $character_data['spells'],
        is_array($character_data['resources'] ?? NULL) ? $character_data['resources'] : [],
        (string) ($character_data['basicInfo']['class'] ?? $character_data['class'] ?? '')
      );
      $character_data['spells'] = $normalized_spellcasting['spells'];
      $character_data['resources'] = $normalized_spellcasting['resources'];
    }

    $character_data['actions'] = self::normalizeCharacterActions($character_data['actions'] ?? NULL);
    $character_data['goals'] = self::normalizeActorGoals(
      $character_data['goals'] ?? [],
      (string) ($character_data['motivations'] ?? '')
    );

    return $character_data;
  }

  public static function normalizeFeatureEntriesForMirror(array $entries): array {
    $normalized = [];
    foreach ($entries as $entry) {
      if (is_string($entry) && trim($entry) !== '') {
        $normalized[] = [
          'id' => self::normalizeFeatureIdentifierForMirror($entry),
          'name' => self::humanizeFeatureIdentifierForMirror($entry),
          'description' => '',
        ];
        continue;
      }

      if (!is_array($entry)) {
        continue;
      }

      $id = trim((string) ($entry['id'] ?? $entry['name'] ?? ''));
      $name = trim((string) ($entry['name'] ?? $entry['label'] ?? $id));
      if ($id === '' && $name === '') {
        continue;
      }

      $normalized[] = $entry + [
        'id' => $id !== '' ? self::normalizeFeatureIdentifierForMirror($id) : self::normalizeFeatureIdentifierForMirror($name),
        'name' => $name !== '' ? $name : self::humanizeFeatureIdentifierForMirror($id),
        'description' => trim((string) ($entry['description'] ?? $entry['benefit'] ?? $entry['desc'] ?? '')),
      ];
    }

    return self::dedupeFeatureEntriesForMirror($normalized);
  }

  public static function normalizeFeatSelectionsForMirror(array $selections): array {
    $normalized = [];
    foreach ($selections as $key => $selection) {
      if (!is_array($selection)) {
        continue;
      }

      $selection_key = is_string($key) ? trim($key) : '';
      if ($selection_key === '') {
        $selection_key = trim((string) ($selection['feat_id'] ?? $selection['id'] ?? $selection['feat'] ?? ''));
      }
      $selection_key = self::normalizeFeatureIdentifierForMirror($selection_key);
      if ($selection_key === '') {
        continue;
      }

      $normalized[$selection_key] = $selection;
    }

    return $normalized;
  }

  public static function currencyDenominationsToCopper(array $currency): int {
    return DowntimeEconomyRules::currencyDenominationsToCopper($currency);
  }

  public static function copperToCurrencyDenominations(int $total_cp): array {
    return DowntimeEconomyRules::copperToCurrencyDenominations($total_cp);
  }

  public static function buildStoredFeatRefsForMirror(array $entries): array {
    $stored = [];
    foreach ($entries as $entry) {
      if (!is_array($entry)) {
        continue;
      }

      $id = trim((string) ($entry['id'] ?? ''));
      if ($id === '') {
        continue;
      }

      $stored_entry = [
        'id' => self::normalizeFeatureIdentifierForMirror($id),
        'name' => trim((string) ($entry['name'] ?? self::humanizeFeatureIdentifierForMirror($id))),
      ];

      foreach (['slot_type', 'source_book', 'status', 'implementation', 'review', 'note'] as $key) {
        if (isset($entry[$key]) && is_string($entry[$key]) && trim($entry[$key]) !== '') {
          $stored_entry[$key] = trim((string) $entry[$key]);
        }
      }

      if (isset($entry['feat_params']) && is_array($entry['feat_params']) && $entry['feat_params'] !== []) {
        $stored_entry['feat_params'] = $entry['feat_params'];
      }

      $stored[] = $stored_entry;
    }

    return $stored;
  }

  public static function dedupeFeatureEntriesForMirror(array $entries): array {
    $deduped = [];
    foreach ($entries as $entry) {
      $key = self::normalizeFeatureIdentifierForMirror((string) ($entry['id'] ?? $entry['name'] ?? ''));
      if ($key === '' || isset($deduped[$key])) {
        continue;
      }
      $deduped[$key] = $entry;
    }

    return array_values($deduped);
  }

  public static function normalizeFeatureIdentifierForMirror(string $value): string {
    $normalized = strtolower(trim($value));
    $normalized = str_replace('_', '-', $normalized);
    $normalized = preg_replace('/[^a-z0-9\-]+/', '-', $normalized) ?? $normalized;
    $normalized = preg_replace('/-+/', '-', $normalized) ?? $normalized;
    return trim($normalized, '-');
  }

  public static function humanizeFeatureIdentifierForMirror(string $value): string {
    $normalized = self::normalizeFeatureIdentifierForMirror($value);
    return ucwords(str_replace('-', ' ', $normalized));
  }
}
