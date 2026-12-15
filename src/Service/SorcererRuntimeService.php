<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Sorcerer bloodline, repertoire, blood magic, and focus state.
 */
final class SorcererRuntimeService {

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
    $bloodline = strtolower(trim((string) (
      $character_data['sorcerer_state']['bloodline']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($bloodline !== ''
      && !isset(CharacterRulesCatalog::SORCERER_BLOODLINES[$bloodline])) {
      throw new \RuntimeException(
        "Unsupported Sorcerer bloodline '{$bloodline}'."
      );
    }
    $character_data['sorcerer_state'] = array_replace_recursive([
      'bloodline' => $bloodline,
      'tradition' => '',
      'repertoire' => [],
      'signature_spells' => [],
      'bloodline_spells' => [],
      'blood_magic_used_round' => 0,
    ], is_array($character_data['sorcerer_state'] ?? NULL)
      ? $character_data['sorcerer_state']
      : []);
    return $this->focus->initialize($character_data);
  }

  /**
   * Select permanent bloodline and seed tradition/granted spells.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectBloodline(
    array $character_data,
    string $bloodline
  ): array {
    $bloodline = strtolower(trim($bloodline));
    $definition = CharacterRulesCatalog::SORCERER_BLOODLINES[$bloodline] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException(
        "Unsupported Sorcerer bloodline '{$bloodline}'."
      );
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['sorcerer_state']['bloodline'];
    if ($existing !== '' && $existing !== $bloodline) {
      throw new \RuntimeException(
        "Sorcerer bloodline '{$existing}' cannot be changed to '{$bloodline}'."
      );
    }
    $character_data['sorcerer_state']['bloodline'] = $bloodline;
    $character_data['sorcerer_state']['tradition'] =
      (string) $definition['tradition'];
    $character_data['subclass'] = $bloodline;
    $character_data['basicInfo']['subclass'] = $bloodline;
    $granted = (array) ($definition['granted_spells'] ?? []);
    $level = $this->level($character_data);
    $highest_rank = max(0, (int) ceil($level / 2));
    foreach ($granted as $rank => $spell) {
      if ((int) $rank <= $highest_rank) {
        $character_data = $this->addRepertoireSpell(
          $character_data,
          (string) $spell
        );
      }
    }
    $character_data['sorcerer_state']['bloodline_spells'] =
      (array) ($definition['bloodline_spells'] ?? []);
    $character_data = $this->focus->grant(
      $character_data,
      (array) ($definition['bloodline_spells'] ?? []),
      'sorcerer',
      'sorcerer:bloodline:' . $bloodline,
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      1,
      'sorcerer:base',
      TRUE
    );
  }

  /**
   * Add a spell to the fixed repertoire.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addRepertoireSpell(
    array $character_data,
    string $spell_id
  ): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(trim($spell_id));
    if ($spell_id === '') {
      throw new \InvalidArgumentException(
        'Sorcerer repertoire spell is required.'
      );
    }
    $character_data['sorcerer_state']['repertoire'] = array_values(
      array_unique(array_merge(
        (array) $character_data['sorcerer_state']['repertoire'],
        [$spell_id]
      ))
    );
    return $character_data;
  }

  /**
   * Replace an old known spell at level-up.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function swapRepertoireSpell(
    array $character_data,
    string $old_spell,
    string $new_spell
  ): array {
    $character_data = $this->initialize($character_data);
    $repertoire = array_map(
      'strtolower',
      (array) $character_data['sorcerer_state']['repertoire']
    );
    $old_spell = strtolower(trim($old_spell));
    $index = array_search($old_spell, $repertoire, TRUE);
    if ($index === FALSE) {
      throw new \RuntimeException(
        "Spell '{$old_spell}' is not in the Sorcerer repertoire."
      );
    }
    $repertoire[$index] = strtolower(trim($new_spell));
    $character_data['sorcerer_state']['repertoire'] =
      array_values(array_unique($repertoire));
    return $character_data;
  }

  /**
   * Trigger blood magic once per round.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function triggerBloodMagic(
    array $character_data,
    int $round
  ): array {
    $character_data = $this->initialize($character_data);
    $bloodline = (string) $character_data['sorcerer_state']['bloodline'];
    $definition = CharacterRulesCatalog::SORCERER_BLOODLINES[$bloodline] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException('Bloodline is required for blood magic.');
    }
    if ((int) (
      $character_data['sorcerer_state']['blood_magic_used_round'] ?? 0
    ) === $round) {
      throw new \RuntimeException('Blood magic already triggered this round.');
    }
    $character_data['sorcerer_state']['blood_magic_used_round'] = $round;
    $character_data['sorcerer_state']['active_blood_magic'] = [
      'bloodline' => $bloodline,
      'description' => (string) ($definition['blood_magic'] ?? ''),
      'expires_round' => $round + 1,
    ];
    return $character_data;
  }

  /**
   * Select a signature spell per rank.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectSignatureSpell(
    array $character_data,
    int $rank,
    string $spell_id
  ): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(trim($spell_id));
    if (!in_array(
      $spell_id,
      (array) $character_data['sorcerer_state']['repertoire'],
      TRUE
    )) {
      throw new \RuntimeException(
        "Signature spell '{$spell_id}' must be in the Sorcerer repertoire."
      );
    }
    $character_data['sorcerer_state']['signature_spells'][(string) max(
      1,
      $rank
    )] = $spell_id;
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function level(array $character_data): int {
    return max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
  }

}
