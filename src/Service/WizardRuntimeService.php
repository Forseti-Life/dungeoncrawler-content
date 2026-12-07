<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Wizard school, thesis, bond, and prepared spellbook state.
 */
final class WizardRuntimeService {

  public const SCHOOLS = [
    'abjuration',
    'conjuration',
    'divination',
    'enchantment',
    'evocation',
    'illusion',
    'necromancy',
    'transmutation',
    'universalist',
  ];

  public const THESES = [
    'spell-blending',
    'spell-substitution',
    'improved-familiar-attunement',
    'experimental-spellshaping',
    'staff-nexus',
  ];

  public const BONDS = ['bonded-item', 'familiar'];

  public function __construct(
    private readonly FocusSpellRuntimeService $focus =
      new FocusSpellRuntimeService()
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $state = is_array($character_data['wizard_state'] ?? NULL)
      ? $character_data['wizard_state']
      : [];
    $school = strtolower(trim((string) (
      $state['school']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($school !== '' && !in_array($school, self::SCHOOLS, TRUE)) {
      throw new \RuntimeException("Unsupported Wizard school '{$school}'.");
    }
    $thesis = strtolower(trim((string) (
      $state['arcane_thesis']
      ?? $character_data['arcane_thesis']
      ?? ''
    )));
    if ($thesis !== '' && !in_array($thesis, self::THESES, TRUE)) {
      throw new \RuntimeException("Unsupported Arcane Thesis '{$thesis}'.");
    }
    $bond = strtolower(trim((string) (
      $state['arcane_bond'] ?? $character_data['arcane_bond'] ?? ''
    )));
    if ($bond !== '' && !in_array($bond, self::BONDS, TRUE)) {
      throw new \RuntimeException("Unsupported arcane bond '{$bond}'.");
    }
    $character_data['wizard_state'] = array_replace_recursive([
      'school' => $school,
      'arcane_thesis' => $thesis,
      'arcane_bond' => $bond,
      'bond_drained' => FALSE,
      'school_focus_spell' => NULL,
      'school_slots' => [],
      'spellbook' => [],
      'spell_substitution_available_at' => 0,
    ], $state);
    return $this->focus->initialize($character_data);
  }

  /**
   * Select permanent Arcane School.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectSchool(array $character_data, string $school): array {
    $school = strtolower(trim($school));
    if (!in_array($school, self::SCHOOLS, TRUE)) {
      throw new \RuntimeException("Unsupported Wizard school '{$school}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['wizard_state']['school'];
    if ($existing !== '' && $existing !== $school) {
      throw new \RuntimeException(
        "Wizard school '{$existing}' cannot be changed to '{$school}'."
      );
    }
    $character_data['wizard_state']['school'] = $school;
    $character_data['subclass'] = $school;
    $character_data['basicInfo']['subclass'] = $school;
    $focus_spell =
      $school === 'universalist'
        ? 'hand-of-the-apprentice'
        : $school . '-school-spell';
    $character_data['wizard_state']['school_focus_spell'] = $focus_spell;
    $character_data = $this->focus->grant(
      $character_data,
      [$focus_spell],
      'wizard',
      'wizard:school:' . $school,
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      1,
      'wizard:base',
      TRUE
    );
  }

  /**
   * Select permanent Arcane Thesis.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectThesis(array $character_data, string $thesis): array {
    $thesis = strtolower(trim($thesis));
    if (!in_array($thesis, self::THESES, TRUE)) {
      throw new \RuntimeException("Unsupported Arcane Thesis '{$thesis}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['wizard_state']['arcane_thesis'];
    if ($existing !== '' && $existing !== $thesis) {
      throw new \RuntimeException(
        "Arcane Thesis '{$existing}' cannot be changed to '{$thesis}'."
      );
    }
    $character_data['wizard_state']['arcane_thesis'] = $thesis;
    $character_data['arcane_thesis'] = $thesis;
    if ($thesis === 'improved-familiar-attunement') {
      $character_data = $this->selectBond($character_data, 'familiar');
      $character_data['wizard_state']['familiar_abilities'] = 3;
    }
    return $character_data;
  }

  /**
   * Select or derive the arcane bond.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectBond(array $character_data, string $bond): array {
    $bond = strtolower(trim($bond));
    if (!in_array($bond, self::BONDS, TRUE)) {
      throw new \RuntimeException("Unsupported arcane bond '{$bond}'.");
    }
    $character_data = $this->initialize($character_data);
    $character_data['wizard_state']['arcane_bond'] = $bond;
    $character_data['arcane_bond'] = $bond;
    return $character_data;
  }

  /**
   * Resolve school/focus spell slot metadata after daily preparations.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, int> $rank_slots
   *
   * @return array<string, mixed>
   */
  public function prepare(
    array $character_data,
    array $rank_slots
  ): array {
    $character_data = $this->initialize($character_data);
    $school = (string) $character_data['wizard_state']['school'];
    if ($school === '') {
      throw new \RuntimeException(
        'Wizard school must be selected before preparation.'
      );
    }
    $character_data['wizard_state']['school_slots'] = array_map(
      static fn(mixed $count): int => max(0, (int) $count),
      $rank_slots
    );
    if ($school === 'universalist') {
      $character_data['wizard_state']['flexible_spell_slot'] = [
        'used' => FALSE,
        'rank' => 0,
      ];
    }
    $character_data['wizard_state']['bond_drained'] = FALSE;
    return $character_data;
  }

  /**
   * Drain Bonded Item once per day.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function drainBond(array $character_data, int $rank): array {
    $character_data = $this->initialize($character_data);
    if (empty($character_data['wizard_state']['arcane_bond'])) {
      throw new \RuntimeException('Drain Bond requires an arcane bond.');
    }
    if (!empty($character_data['wizard_state']['bond_drained'])) {
      throw new \RuntimeException(
        'Arcane bond has already been drained today.'
      );
    }
    $character_data['wizard_state']['bond_drained'] = TRUE;
    $character_data['wizard_state']['last_recovered_slot'] = max(1, $rank);
    return $character_data;
  }

  /**
   * Replace one prepared spell with another from the spellbook.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function substituteSpell(
    array $character_data,
    string $spell_id,
    int $rank,
    int $now
  ): array {
    $character_data = $this->initialize($character_data);
    if (($character_data['wizard_state']['arcane_thesis'] ?? '')
      !== 'spell-substitution') {
      throw new \RuntimeException(
        'Spell Substitution requires the Spell Substitution thesis.'
      );
    }
    if ((int) (
      $character_data['wizard_state']['spell_substitution_available_at'] ?? 0
    ) > $now) {
      throw new \RuntimeException(
        'Spell Substitution is not available yet.'
      );
    }
    $book = array_map(
      'strtolower',
      (array) ($character_data['wizard_state']['spellbook'] ?? [])
    );
    if (!in_array(strtolower(trim($spell_id)), $book, TRUE)) {
      throw new \RuntimeException(
        "Spell '{$spell_id}' is not in the Wizard spellbook."
      );
    }
    $character_data['wizard_state']['last_substituted_spell'] = [
      'spell_id' => strtolower(trim($spell_id)),
      'rank' => max(1, $rank),
      'at' => $now,
    ];
    $character_data['wizard_state']['spell_substitution_available_at'] =
      $now + 600;
    return $character_data;
  }

}
