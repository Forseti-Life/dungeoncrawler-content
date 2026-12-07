<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Oracle mystery, revelation, curse, and repertoire state.
 */
final class OracleRuntimeService {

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
    $mystery = strtolower(trim((string) (
      $character_data['oracle_state']['mystery']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($mystery !== ''
      && !isset(CharacterManager::ORACLE_MYSTERIES[$mystery])) {
      throw new \RuntimeException(
        "Unsupported Oracle mystery '{$mystery}'."
      );
    }
    $character_data['oracle_state'] = array_replace_recursive([
      'mystery' => $mystery,
      'curse_stage' => 'basic',
      'revelations' => [],
      'repertoire' => [],
      'signature_spells' => [],
      'curse_suspended' => FALSE,
    ], is_array($character_data['oracle_state'] ?? NULL)
      ? $character_data['oracle_state']
      : []);
    return $character_data;
  }

  /**
   * Select permanent mystery and grant its initial revelation.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectMystery(
    array $character_data,
    string $mystery,
    ?string $domain_spell = NULL
  ): array {
    $mystery = strtolower(trim($mystery));
    $definition = CharacterManager::ORACLE_MYSTERIES[$mystery] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException(
        "Unsupported Oracle mystery '{$mystery}'."
      );
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['oracle_state']['mystery'];
    if ($existing !== '' && $existing !== $mystery) {
      throw new \RuntimeException(
        "Oracle mystery '{$existing}' cannot be changed to '{$mystery}'."
      );
    }
    $character_data['oracle_state']['mystery'] = $mystery;
    $character_data['subclass'] = $mystery;
    $character_data['basicInfo']['subclass'] = $mystery;
    $initial = strtolower((string) (
      $definition['initial_revelation']['id'] ?? ''
    ));
    $character_data['oracle_state']['revelations'] =
      array_values(array_unique(array_filter(array_merge(
        (array) $character_data['oracle_state']['revelations'],
        [$initial, strtolower(trim((string) $domain_spell))]
      ))));
    $character_data = $this->focus->grant(
      $character_data,
      array_filter([
        $initial,
        strtolower(trim((string) $domain_spell)),
      ]),
      'oracle',
      'oracle:' . $mystery,
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      2,
      'oracle:' . $mystery,
      TRUE
    );
  }

  /**
   * Grant the mystery revelation unlocked by a feature or level milestone.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function grantMysteryRevelation(
    array $character_data,
    string $tier
  ): array {
    $character_data = $this->initialize($character_data);
    $mystery = (string) $character_data['oracle_state']['mystery'];
    $definition = CharacterManager::ORACLE_MYSTERIES[$mystery] ?? NULL;
    $tier = strtolower(trim($tier));
    $key = match ($tier) {
      'initial', 'advanced', 'greater' => $tier . '_revelation',
      default => throw new \InvalidArgumentException(
        "Unsupported Oracle revelation tier '{$tier}'."
      ),
    };
    if (!is_array($definition)) {
      throw new \RuntimeException(
        "Oracle mystery '{$mystery}' is not selected."
      );
    }
    $revelation = strtolower((string) ($definition[$key]['id'] ?? ''));
    if ($revelation === '') {
      throw new \RuntimeException(
        "Oracle mystery '{$mystery}' has no {$tier} revelation."
      );
    }
    return $this->focus->grant(
      $character_data,
      [$revelation],
      'oracle',
      'oracle:' . $revelation,
      FALSE,
      TRUE
    );
  }

  /**
   * Advance curse when casting a Cursebound revelation.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function castRevelation(
    array $character_data,
    string $revelation
  ): array {
    $character_data = $this->initialize($character_data);
    $revelation = strtolower(trim($revelation));
    $character_data = $this->focus->spend(
      $character_data,
      $revelation
    )['state'];
    $stage = (string) $character_data['oracle_state']['curse_stage'];
    $stages = $this->curseStages($character_data);
    $index = array_search($stage, $stages, TRUE);
    if ($index === FALSE || $stage === 'overwhelmed') {
      throw new \RuntimeException(
        'Oracle cannot cast revelations while overwhelmed.'
      );
    }
    $character_data['oracle_state']['curse_stage'] =
      $stages[$index + 1];
    return $character_data;
  }

  /**
   * Refocus: restore one Focus Point and reduce moderate/overwhelmed to minor.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function refocus(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data = $this->focus->refocus($character_data, 1);
    if (in_array(
      $character_data['oracle_state']['curse_stage'],
      ['moderate', 'major', 'extreme', 'overwhelmed'],
      TRUE
    )) {
      $character_data['oracle_state']['curse_stage'] = 'minor';
    }
    return $character_data;
  }

  /**
   * Daily preparation resets curse to basic.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function dailyReset(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['oracle_state']['curse_stage'] = 'basic';
    return $this->focus->restore($character_data);
  }

  /**
   * Select a repertoire spell for Oracle signature spell heightening.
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
      (array) $character_data['oracle_state']['repertoire'],
      TRUE
    )) {
      throw new \RuntimeException(
        "Oracle signature spell '{$spell_id}' is not in the repertoire."
      );
    }
    $character_data['oracle_state']['signature_spells'][(string) max(
      1,
      $rank
    )] = $spell_id;
    return $character_data;
  }

  /**
   * Add a signature repertoire spell.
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
    if ($spell_id !== '') {
      $character_data['oracle_state']['repertoire'] =
        array_values(array_unique(array_merge(
          (array) $character_data['oracle_state']['repertoire'],
          [$spell_id]
        )));
    }
    return $character_data;
  }

  /**
   * Curse states available at the character's current level.
   *
   * @param array<string, mixed> $character_data
   *
   * @return list<string>
   */
  private function curseStages(array $character_data): array {
    $level = (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    );
    $stages = ['basic', 'minor', 'moderate'];
    if ($level >= 11) {
      $stages[] = 'major';
    }
    if ($level >= 15) {
      $stages[] = 'extreme';
    }
    $stages[] = 'overwhelmed';
    return $stages;
  }

}
