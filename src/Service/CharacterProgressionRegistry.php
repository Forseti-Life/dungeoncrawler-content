<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Normalizes class advancement data into a planner-friendly registry shape.
 */
class CharacterProgressionRegistry {

  /**
   * Build normalized advancement data for a class and target level.
   *
   * @throws \InvalidArgumentException
   */
  public function buildLevelPlan(string $class_name, int $level, array $character_data = []): array {
    $class_id = strtolower(trim($class_name));
    if ($class_id === '' || !isset(CharacterRulesCatalog::CLASSES[$class_id])) {
      throw new \InvalidArgumentException("Unsupported class '{$class_name}'", 400);
    }
    if ($level < 2 || $level > 20) {
      throw new \InvalidArgumentException("Unsupported target level '{$level}'", 400);
    }

    $class_data = CharacterRulesCatalog::CLASSES[$class_id];
    $legacy_advancement = CharacterManager::getClassAdvancement($class_id, $level);
    if ($class_id === 'cleric') {
      $cleric = new ClericRuntimeService();
      $cleric_data = $character_data;
      $cleric_data['cleric_state']['doctrine'] = strtolower((string) (
        $character_data['subclass']
        ?? $character_data['basicInfo']['subclass']
        ?? ''
      ));
      $legacy_advancement['proficiency_deltas'] = array_values(array_merge(
        (array) ($legacy_advancement['proficiency_deltas'] ?? []),
        $cleric->doctrineDeltas($cleric_data, $level)
      ));
    }
    $feat_slots = is_array($legacy_advancement['feat_slots'] ?? NULL)
      ? $legacy_advancement['feat_slots']
      : [];
    $skill_increases = (int) ($legacy_advancement['skill_increases'] ?? 0);
    $ability_boosts = (int) ($legacy_advancement['ability_boosts'] ?? 0);
    $hp_bonus = (int) ($legacy_advancement['hp_bonus'] ?? ($class_data['hp'] ?? 8));
    $constitution = (int) ($character_data['abilities']['constitution'] ?? $character_data['abilities']['con'] ?? 10);
    $hp_bonus += (int) floor(($constitution - 10) / 2);
    $spellcasting_deltas = $this->resolveSpellcastingDeltas($class_id, $level, $character_data);
    $branch_requirements = $this->resolveBranchRequirements(
      $class_data,
      $character_data,
      $level
    );
    $choice_slots = $this->buildChoiceSlots($feat_slots, $skill_increases, $ability_boosts);
    foreach ($branch_requirements as $requirement) {
      $choice_slots[] = [
        'type' => 'branch_choice',
        'branch_field' => (string) ($requirement['field'] ?? ''),
        'canonical_field' => (string) (
          $requirement['canonical_field'] ?? $requirement['field'] ?? ''
        ),
        'label' => (string) ($requirement['label'] ?? 'Select class branch'),
        'options' => array_values((array) ($requirement['options'] ?? [])),
        'option_details' => $this->resolveBranchOptionDetails(
          $class_id,
          $class_data,
          $requirement
        ),
        'resolved' => FALSE,
      ];
    }

    return [
      'class_id' => $class_id,
      'target_level' => $level,
      'family' => $this->resolveClassFamily($class_id, $spellcasting_deltas, $class_data),
      'hp_bonus' => $hp_bonus,
      'auto_grants' => array_values($legacy_advancement['auto_features'] ?? []),
      'choice_slots' => $choice_slots,
      'proficiency_deltas' => array_values($legacy_advancement['proficiency_deltas'] ?? []),
      'spellcasting_deltas' => $spellcasting_deltas,
      'focus_or_class_resource_deltas' => $this->resolveFocusDeltas(
        $spellcasting_deltas,
        $class_id,
        $level
      ),
      'subclass_branch_requirements' => $branch_requirements,
      'universal_track_overrides' => [
        'feat_slots' => $feat_slots,
        'skill_increases' => $skill_increases,
        'ability_boosts' => $ability_boosts,
      ],
      'raw_advancement' => $legacy_advancement,
    ];
  }

  /**
   * Resolve full labels and descriptions for one class branch choice.
   *
   * @param array<string,mixed> $class_data
   * @param array<string,mixed> $requirement
   *
   * @return array<string,array{id:string,name:string,description:string}>
   */
  private function resolveBranchOptionDetails(
    string $class_id,
    array $class_data,
    array $requirement
  ): array {
    $field = strtolower((string) (
      $requirement['field'] ?? $requirement['canonical_field'] ?? ''
    ));
    $source = NULL;
    foreach ([
      $field,
      $class_id === 'wizard' && $field === 'arcane_school'
        ? 'arcane_school'
        : '',
      $class_id === 'druid' && $field === 'druid_order'
        ? 'order'
        : '',
    ] as $key) {
      if ($key !== '' && isset($class_data[$key])) {
        $source = $class_data[$key];
        break;
      }
    }
    if (!is_array($source) && $field === 'weapon_groups') {
      $source = ['options' => CharacterManager::getWeaponGroupOptions()];
    }
    $raw_options = is_array($source['options'] ?? NULL)
      ? $source['options']
      : (
        is_array($source['orders'] ?? NULL)
          ? $source['orders']
          : (
            is_array($source['schools'] ?? NULL)
              ? $source['schools']
              : []
          )
      );
    $details = [];
    foreach ((array) ($requirement['options'] ?? []) as $option) {
      $id = (string) $option;
      $definition = $raw_options[$id] ?? NULL;
      if (is_array($definition)) {
        $details[$id] = [
          'id' => $id,
          'name' => (string) (
            $definition['name'] ?? ucfirst(str_replace('-', ' ', $id))
          ),
          'description' => (string) (
            $definition['description']
            ?? $definition['note']
            ?? $definition['benefit']
            ?? ''
          ),
        ];
      }
      else {
        $details[$id] = [
          'id' => $id,
          'name' => is_string($definition)
            ? $definition
            : ucfirst(str_replace('-', ' ', $id)),
          'description' => '',
        ];
      }
    }
    return $details;
  }

  /**
   * Add full option metadata to persisted branch choices created before it
   * was part of the progression contract.
   *
   * @param array<int,array<string,mixed>> $choice_slots
   *
   * @return array<int,array<string,mixed>>
   */
  public function hydrateBranchChoiceDetails(
    string $class_id,
    array $choice_slots
  ): array {
    $class_id = strtolower(trim($class_id));
    $class_data = CharacterRulesCatalog::CLASSES[$class_id] ?? [];
    foreach ($choice_slots as &$choice) {
      if (($choice['type'] ?? '') !== 'branch_choice'
        || !empty($choice['option_details'])) {
        continue;
      }
      $choice['option_details'] = $this->resolveBranchOptionDetails(
        $class_id,
        $class_data,
        $choice
      );
    }
    unset($choice);
    return $choice_slots;
  }

  /**
   * Build the choice slot list for a target level.
   */
  private function buildChoiceSlots(array $feat_slots, int $skill_increases, int $ability_boosts): array {
    $slots = [];

    if ($ability_boosts > 0) {
      $slots[] = [
        'type' => 'ability_boosts',
        'count' => $ability_boosts,
        'label' => "Choose {$ability_boosts} ability boosts",
        'resolved' => FALSE,
      ];
    }

    for ($i = 0; $i < $skill_increases; $i++) {
      $slots[] = [
        'type' => 'skill_increase',
        'label' => 'Raise one skill proficiency rank by one step',
        'resolved' => FALSE,
      ];
    }

    foreach ($feat_slots as $slot) {
      $slots[] = [
        'type' => 'feat_choice',
        'slot_type' => $slot['slot_type'],
        'label' => $slot['label'],
        'resolved' => FALSE,
      ];
    }

    return $slots;
  }

  /**
   * Spellcasting at the target level, read from SpellcastingTables.
   */
  private function resolveSpellcastingDeltas(string $class_id, int $level, array $character_data): array {
    if ($class_id === 'champion') {
      return [
        'casting_ability' => 'charisma',
        'casting_type' => 'focus',
        'focus_pool_start' => 1,
      ];
    }
    if ($class_id === 'monk') {
      return [
        'casting_ability' => 'wisdom',
        'casting_type' => 'focus',
        'focus_pool_start' => 1,
      ];
    }
    if (!SpellcastingTables::isCaster($class_id)) {
      return [];
    }
    $caster = SpellcastingTables::forClass($class_id);
    $subclass = strtolower(trim((string) ($character_data['subclass'] ?? $character_data['basicInfo']['subclass'] ?? '')));
    $tradition = (string) ($caster['tradition'] ?? '');
    if ($class_id === 'summoner' && $subclass !== '') {
      $tradition = (string) (
        CharacterManager::EIDOLONS['types'][$subclass]['tradition'] ?? ''
      );
    }
    if ($class_id === 'sorcerer' && $subclass !== '') {
      $tradition = (string) (
        CharacterManager::SORCERER_BLOODLINES[$subclass]['tradition'] ?? ''
      );
    }
    if ($class_id === 'witch' && $subclass !== '') {
      $tradition = (string) (
        CharacterManager::WITCH_PATRONS[$subclass]['tradition'] ?? ''
      );
    }
    $current = SpellcastingTables::slots($class_id, $level, $subclass);
    $previous = SpellcastingTables::slots($class_id, $level - 1, $subclass);
    $cantrips = $current['cantrips'];
    unset($current['cantrips'], $previous['cantrips']);
    $current_slots = $this->normalizeSpellSlotMap($current);
    $previous_slots = $this->normalizeSpellSlotMap($previous);
    $gained_slots = [];
    foreach ($current_slots + array_fill_keys(array_keys($previous_slots), 0) as $slot_key => $count) {
      if ($count !== ($previous_slots[$slot_key] ?? 0)) {
        $gained_slots[$slot_key] = $count - ($previous_slots[$slot_key] ?? 0);
      }
    }

    return array_filter([
      'tradition' => $tradition,
      'casting_ability' => CharacterManager::getClassSpellcastingAbility($class_id),
      'casting_type' => $caster['casting'],
      'slots' => $current_slots,
      'gained_slots' => $gained_slots,
      'cantrips' => $cantrips,
      'focus_pool_start' => $caster['focus_pool_start'] ?? NULL,
      'spellbook_size_delta' => $caster['known_from'] === 'spellbook' ? $caster['spells_added_per_level'] : NULL,
      'school_slot_bonus' => $class_id === 'wizard'
        && strtolower($subclass) !== 'universalist'
        && $subclass !== ''
        ? 1
        : NULL,
    ], static fn($value): bool => $value !== NULL && $value !== [] && $value !== '');
  }

  /**
   * Convert class slot tables into canonical sheet slot keys.
   */
  private function normalizeSpellSlotMap(array $slot_map): array {
    $normalized = [];
    foreach ($slot_map as $rank => $count) {
      $normalized[$this->normalizeSpellSlotKey((string) $rank)] = (int) $count;
    }
    ksort($normalized, SORT_NATURAL);
    return $normalized;
  }

  /**
   * Normalize rank labels like 1 / 1st / first to the sheet slot keys.
   */
  private function normalizeSpellSlotKey(string $rank): string {
    $normalized = strtolower(trim($rank));
    return match ($normalized) {
      '1', '1st', 'first' => 'first',
      '2', '2nd', 'second' => 'second',
      '3', '3rd', 'third' => 'third',
      '4', '4th', 'fourth' => 'fourth',
      '5', '5th', 'fifth' => 'fifth',
      '6', '6th', 'sixth' => 'sixth',
      '7', '7th', 'seventh' => 'seventh',
      '8', '8th', 'eighth' => 'eighth',
      '9', '9th', 'ninth' => 'ninth',
      '10', '10th', 'tenth' => 'tenth',
      default => throw new \InvalidArgumentException('spell_rank_unknown:' . $rank),
    };
  }

  /**
   * Resolve a coarse class family for rollout/reporting.
   */
  private function resolveClassFamily(string $class_id, array $spellcasting_deltas, array $class_data): string {
    if (in_array($class_id, ['champion', 'monk'], TRUE)) {
      return 'resource-martial';
    }
    if ($spellcasting_deltas !== []) {
      $casting_type = (string) ($spellcasting_deltas['casting_type'] ?? '');
      if ($casting_type === 'prepared') {
        return 'prepared-caster';
      }
      if ($casting_type === 'spontaneous') {
        return 'spontaneous-caster';
      }
      return 'caster';
    }

    if ($class_id === 'rogue' || $class_id === 'investigator') {
      return 'skill-specialist';
    }

    return !empty($class_data['familiar']) ? 'resource-specialist' : 'martial';
  }

  /**
   * Surface focus pool/resource deltas separately from spell slots.
   */
  private function resolveFocusDeltas(
    array $spellcasting_deltas,
    string $class_id = '',
    int $level = 0
  ): array {
    if (empty($spellcasting_deltas['focus_pool_start'])) {
      if ($class_id === 'champion' && $level === 2) {
        return ['focus_pool_start' => 1];
      }
      return [];
    }

    return [
      'focus_pool_start' => (int) $spellcasting_deltas['focus_pool_start'],
    ];
  }

  /**
   * Report unresolved subclass branch requirements.
   */
  private function resolveBranchRequirements(
    array $class_data,
    array $character_data,
    int $level = 0
  ): array {
    $class_name = strtolower((string) ($class_data['id'] ?? ''));
    $current = strtolower(trim((string) ($character_data['subclass'] ?? $character_data['basicInfo']['subclass'] ?? '')));
    if (isset($class_data['hunters_edge']['options']) && $current === '') {
      return [[
        'field' => 'hunters_edge',
        'label' => "Hunter's Edge",
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys($class_data['hunters_edge']['options']),
      ]];
    }
    if ($class_name === 'sorcerer' && $current === '') {
      return [[
        'field' => 'bloodline',
        'label' => 'Bloodline',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(CharacterManager::SORCERER_BLOODLINES),
      ]];
    }
    if ($class_name === 'oracle' && $current === '') {
      return [[
        'field' => 'mystery',
        'label' => 'Mystery',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => (array) $class_data['mystery']['options'],
      ]];
    }
    if (isset($class_data['path_to_perfection']) && in_array($level, [7, 11, 15], TRUE)) {
      $paths = array_map(
        'strtolower',
        (array) (
          $character_data['monk_state']['save_paths']
          ?? $character_data['save_paths']
          ?? []
        )
      );
      $options = array_values(array_diff(
        array_map('strtolower', (array) $class_data['path_to_perfection']['options']),
        $level === 11 ? $paths : []
      ));
      $field = 'monk_save_path_' . ($level === 7 ? '1' : ($level === 11 ? '2' : 'legendary'));
      if ($level === 15) {
        $options = $paths;
      }
      return [[
        'field' => $field,
        'label' => $level === 15 ? 'Legendary Path to Perfection' : 'Path to Perfection',
        'required' => TRUE,
        'canonical_field' => $field,
        'options' => $options,
      ]];
    }
    if (isset($class_data['deity_and_cause']['causes']) && $current === '') {
      return [[
        'field' => 'causes',
        'label' => 'Champion cause',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys($class_data['deity_and_cause']['causes']),
      ]];
    }
    if (isset($class_data['subclass']['options']) && $current === '') {
      $selection = $class_data['subclass'];
      $options = (array) $selection['options'];
      return [[
        'field' => 'subclass',
        'label' => (string) ($selection['label'] ?? 'Class path'),
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_is_list($options)
          ? array_values(array_filter(array_map(
              static fn(mixed $option): string => is_array($option)
                ? (string) ($option['id'] ?? '')
                : (string) $option,
              $options
            )))
          : array_keys($options),
      ]];
    }
    $selected_ally = strtolower(trim((string) (
      $character_data['divine_ally']
      ?? $character_data['champion_state']['divine_allies'][0]
      ?? ''
    )));
    if ($level === 3 && isset($class_data['divine_ally']['options']) && $selected_ally === '') {
      return [[
        'field' => 'divine_ally',
        'label' => 'Divine Ally',
        'required' => TRUE,
        'canonical_field' => 'divine_ally',
        'options' => array_keys($class_data['divine_ally']['options']),
      ]];
    }
    $branch_fields = [
      'instincts' => 'instinct',
      'instinct' => 'instinct',
      'causes' => 'cause',
      'rackets' => 'racket',
      'racket' => 'racket',
      'muses' => 'muse',
      'orders' => 'order',
      'mysteries' => 'mystery',
      'bloodlines' => 'bloodline',
      'arcane_theses' => 'arcane thesis',
      'patrons' => 'patron',
      'methodologies' => 'methodology',
      'style' => 'style',
      'styles' => 'style',
      'edges' => 'hunter edge',
    ];
    if (isset($class_data['doctrine']['options']) && $current === '') {
      return [[
        'field' => 'doctrine',
        'label' => 'Doctrine',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys($class_data['doctrine']['options']),
      ]];
    }
    if ($class_name === 'wizard') {
      $thesis = strtolower((string) (
        $character_data['arcane_thesis']
        ?? $character_data['wizard_state']['arcane_thesis']
        ?? ''
      ));
      $bond = strtolower((string) (
        $character_data['arcane_bond']
        ?? $character_data['wizard_state']['arcane_bond']
        ?? ''
      ));
      $requirements = [];
      if ($current === '') {
        $requirements[] = [
          'field' => 'arcane_school',
          'label' => 'Arcane School',
          'required' => TRUE,
          'canonical_field' => 'subclass',
          'options' => array_merge(
            (array) $class_data['arcane_school']['schools'],
            ['universalist']
          ),
        ];
      }
      if ($thesis === '') {
        $requirements[] = [
          'field' => 'arcane_thesis',
          'label' => 'Arcane Thesis',
          'required' => TRUE,
          'canonical_field' => 'arcane_thesis',
          'options' => array_keys(
            (array) $class_data['arcane_thesis']['options']
          ),
        ];
      }
      if ($bond === '') {
        $requirements[] = [
          'field' => 'arcane_bond',
          'label' => 'Arcane Bond',
          'required' => TRUE,
          'canonical_field' => 'arcane_bond',
          'options' => array_keys(
            (array) $class_data['arcane_bond']['options']
          ),
        ];
      }
      return $requirements;
    }
    if ($class_name === 'druid' && $current === '') {
      return [[
        'field' => 'druid_order',
        'label' => 'Druidic Order',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(
          (array) $class_data['order']['orders']
        ),
      ]];
    }
    if ($class_name === 'witch' && $current === '') {
      return [[
        'field' => 'patron',
        'label' => 'Patron',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(CharacterManager::WITCH_PATRONS),
      ]];
    }
    if ($class_name === 'bard' && $current === '') {
      return [[
        'field' => 'muse',
        'label' => 'Muse',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(
          (array) $class_data['muse']['options']
        ),
      ]];
    }
    if ($class_name === 'investigator' && $current === '') {
      return [[
        'field' => 'methodology',
        'label' => 'Methodology',
        'required' => TRUE,
        'canonical_field' => 'methodology',
        'options' => array_keys(
          (array) $class_data['methodology']['options']
        ),
      ]];
    }
    if ($class_name === 'alchemist' && $current === '') {
      return [[
        'field' => 'research_field',
        'label' => 'Research Field',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(
          (array) $class_data['research_field']['options']
        ),
      ]];
    }

    foreach ($branch_fields as $field => $label) {
      if (!empty($class_data[$field]) && $current === '') {
        $selection = $class_data[$field];
        $options = is_array($selection['options'] ?? NULL)
          ? $selection['options']
          : [];
        return [[
          'field' => $field,
          'label' => ucfirst($label),
          'required' => TRUE,
          'canonical_field' => $field === 'instinct' ? 'instinct' : $field,
          'options' => array_keys($options),
        ]];
      }
    }
    if (!empty($class_data['weapon_groups']) && !array_key_exists($current, CharacterManager::getWeaponGroupOptions())) {
      return [[
        'field' => 'weapon_groups',
        'label' => 'Weapon group',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(CharacterManager::getWeaponGroupOptions()),
      ]];
    }

    return [];
  }

}
