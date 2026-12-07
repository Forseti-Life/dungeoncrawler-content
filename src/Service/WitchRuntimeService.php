<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Witch patron, familiar, prepared spell, and hex state.
 */
final class WitchRuntimeService {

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
    $patron = strtolower(trim((string) (
      $character_data['witch_state']['patron']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($patron !== ''
      && !isset(CharacterManager::WITCH_PATRONS[$patron])) {
      throw new \RuntimeException("Unsupported Witch patron '{$patron}'.");
    }
    $character_data['witch_state'] = array_replace_recursive([
      'patron' => $patron,
      'tradition' => '',
      'patron_skill' => '',
      'hex_cantrip' => NULL,
      'hexes' => [],
      'hex_cast_round' => 0,
      'familiar' => [
        'alive' => TRUE,
        'name' => '',
        'abilities' => [],
        'spells' => [],
      ],
    ], is_array($character_data['witch_state'] ?? NULL)
      ? $character_data['witch_state']
      : []);
    return $this->focus->initialize($character_data);
  }

  /**
   * Select permanent patron and grant its skill, hex, and familiar spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectPatron(
    array $character_data,
    string $patron
  ): array {
    $patron = strtolower(trim($patron));
    $definition = CharacterManager::WITCH_PATRONS[$patron] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException("Unsupported Witch patron '{$patron}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['witch_state']['patron'];
    if ($existing !== '' && $existing !== $patron) {
      throw new \RuntimeException(
        "Witch patron '{$existing}' cannot be changed to '{$patron}'."
      );
    }
    $character_data['witch_state']['patron'] = $patron;
    $character_data['witch_state']['tradition'] =
      (string) $definition['tradition'];
    $character_data['witch_state']['patron_skill'] =
      (string) $definition['patron_skill'];
    $character_data['witch_state']['hex_cantrip'] =
      (string) $definition['hex_cantrip'];
    $character_data['subclass'] = $patron;
    $character_data['basicInfo']['subclass'] = $patron;
    $character_data['trained_skills'] = array_values(array_unique(
      array_merge(
        (array) ($character_data['trained_skills'] ?? []),
        [(string) $definition['patron_skill']]
      )
    ));
    $spells = (array) (
      $character_data['witch_state']['familiar']['spells'] ?? []
    );
    $spells[] = (string) $definition['granted_spell'];
    $character_data['witch_state']['familiar']['spells'] =
      array_values(array_unique($spells));
    $character_data = $this->focus->grant(
      $character_data,
      [(string) $definition['hex_cantrip']],
      'focus',
      'witch:' . $patron,
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      1,
      'witch:base',
      TRUE
    );
  }

  /**
   * Add one hex and an associated familiar spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addLesson(
    array $character_data,
    string $lesson,
    string $hex,
    string $spell
  ): array {
    $character_data = $this->initialize($character_data);
    $lesson = strtolower(trim($lesson));
    $hex = strtolower(trim($hex));
    $spell = strtolower(trim($spell));
    if ($lesson === '' || $hex === '' || $spell === '') {
      throw new \InvalidArgumentException(
        'Witch lesson requires lesson, hex, and familiar spell.'
      );
    }
    $hexes = (array) $character_data['witch_state']['hexes'];
    $hexes[] = ['lesson' => $lesson, 'id' => $hex, 'spell' => $spell];
    $character_data['witch_state']['hexes'] = array_values($hexes);
    $spells = (array) (
      $character_data['witch_state']['familiar']['spells'] ?? []
    );
    $spells[] = $spell;
    $character_data['witch_state']['familiar']['spells'] =
      array_values(array_unique($spells));
    return $this->focus->grant(
      $character_data,
      [$hex],
      'focus',
      'witch:lesson:' . $lesson,
      TRUE,
      TRUE
    );
  }

  /**
   * Cast a hex, enforcing one hex per turn and focus cost.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function castHex(
    array $character_data,
    string $hex,
    int $round,
    bool $cantrip = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    if ((int) $character_data['witch_state']['hex_cast_round'] === $round) {
      throw new \RuntimeException(
        'Only one hex may be cast per turn.'
      );
    }
    if (!$cantrip) {
      $character_data = $this->focus->spend(
        $character_data,
        strtolower(trim($hex))
      )['state'];
    }
    $character_data['witch_state']['hex_cast_round'] = $round;
    $character_data['witch_state']['last_hex'] = strtolower(trim($hex));
    return $character_data;
  }

  /**
   * Replace a dead familiar while retaining the complete spell list.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function replaceFamiliar(
    array $character_data,
    string $name
  ): array {
    $character_data = $this->initialize($character_data);
    $spells = array_values((array) (
      $character_data['witch_state']['familiar']['spells'] ?? []
    ));
    $character_data['witch_state']['familiar'] = [
      'alive' => TRUE,
      'name' => trim($name),
      'abilities' => (array) (
        $character_data['witch_state']['familiar']['abilities'] ?? []
      ),
      'spells' => $spells,
    ];
    return $character_data;
  }

  /**
   * Learn spells into the familiar without replacing its repository.
   *
   * @param array<string, mixed> $character_data
   * @param array<int, string> $spell_ids
   *
   * @return array<string, mixed>
   */
  public function learnSpells(
    array $character_data,
    array $spell_ids
  ): array {
    $character_data = $this->initialize($character_data);
    $spells = array_merge(
      (array) (
        $character_data['witch_state']['familiar']['spells'] ?? []
      ),
      array_map('strtolower', array_map('strval', $spell_ids))
    );
    $character_data['witch_state']['familiar']['spells'] =
      array_values(array_unique(array_filter($spells)));
    return $character_data;
  }

}
