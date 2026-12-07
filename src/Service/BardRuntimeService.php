<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Bard muse, composition, signature-spell, and repertoire state.
 */
final class BardRuntimeService {

  public const MUSES = ['enigma', 'maestro', 'polymath'];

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
    $muse = strtolower(trim((string) (
      $character_data['bard_state']['muse']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($muse !== '' && !in_array($muse, self::MUSES, TRUE)) {
      throw new \RuntimeException("Unsupported Bard muse '{$muse}'.");
    }
    $character_data['bard_state'] = array_replace_recursive([
      'muse' => $muse,
      'active_composition' => NULL,
      'composition_cast_round' => 0,
      'signature_spells' => [],
      'repertoire' => [],
    ], is_array($character_data['bard_state'] ?? NULL)
      ? $character_data['bard_state']
      : []);
    return $this->focus->initialize($character_data);
  }

  /**
   * Select permanent Muse and grant its feat/spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectMuse(array $character_data, string $muse): array {
    $muse = strtolower(trim($muse));
    $definition = CharacterRulesCatalog::CLASSES['bard']['muse']['options'][$muse]
      ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException("Unsupported Bard muse '{$muse}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['bard_state']['muse'];
    if ($existing !== '' && $existing !== $muse) {
      throw new \RuntimeException(
        "Bard muse '{$existing}' cannot be changed to '{$muse}'."
      );
    }
    $character_data['bard_state']['muse'] = $muse;
    $character_data['subclass'] = $muse;
    $character_data['basicInfo']['subclass'] = $muse;
    $character_data['features']['feats'] = is_array(
      $character_data['features']['feats'] ?? NULL
    ) ? $character_data['features']['feats'] : [];
    $ids = array_column($character_data['features']['feats'], 'id');
    $bonus_feat = strtolower(str_replace(
      ' ',
      '-',
      (string) ($definition['bonus_feat'] ?? '')
    ));
    if ($bonus_feat !== '' && !in_array($bonus_feat, $ids, TRUE)) {
      $character_data['features']['feats'][] = [
        'id' => $bonus_feat,
        'name' => (string) $definition['bonus_feat'],
        'slot_type' => 'muse',
        'gained_at_level' => 1,
      ];
    }
    $character_data = $this->addRepertoireSpell(
      $character_data,
      (string) $definition['bonus_spell']
    );
    $character_data = $this->focus->grant(
      $character_data,
      ['counter-performance'],
      'bard',
      'bard:composition:counter-performance',
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      1,
      'bard:base',
      TRUE
    );
  }

  /**
   * Add a spell to the known repertoire.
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
      throw new \InvalidArgumentException('Bard repertoire spell is required.');
    }
    $character_data['bard_state']['repertoire'] = array_values(
      array_unique(array_merge(
        (array) $character_data['bard_state']['repertoire'],
        [$spell_id]
      ))
    );
    return $character_data;
  }

  /**
   * Enter one composition and enforce composition exclusivity.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function castComposition(
    array $character_data,
    string $composition,
    int $round,
    int $now,
    bool $cantrip = FALSE,
    int $duration_rounds = 1
  ): array {
    $character_data = $this->initialize($character_data);
    if ((int) $character_data['bard_state']['composition_cast_round']
      === $round) {
      throw new \RuntimeException(
        'Only one composition may be cast per turn.'
      );
    }
    if (!$cantrip) {
      $character_data = $this->focus->spend(
        $character_data,
        strtolower(trim($composition))
      )['state'];
    }
    $character_data['bard_state']['active_composition'] = $duration_rounds <= 0
      ? NULL
      : [
        'id' => strtolower(trim($composition)),
        'started_at' => $now,
        'round' => $round,
        'duration_rounds' => $duration_rounds,
      ];
    $character_data['bard_state']['composition_cast_round'] = $round;
    return $character_data;
  }

  /**
   * Designate a signature spell for a rank.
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
      (array) $character_data['bard_state']['repertoire'],
      TRUE
    )) {
      throw new \RuntimeException(
        "Signature spell '{$spell_id}' must be in the Bard repertoire."
      );
    }
    $character_data['bard_state']['signature_spells'][(string) max(1, $rank)] =
      $spell_id;
    return $character_data;
  }

}
