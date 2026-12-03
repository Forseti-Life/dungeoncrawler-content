<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Investigator methodology, lead, and stratagem state.
 */
final class InvestigatorRuntimeService {

  public function __construct(
    private readonly ?NumberGenerationService $numbers = NULL
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $methodology = strtolower(trim((string) (
      $character_data['investigator_state']['methodology']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    $options = CharacterRulesCatalog::CLASSES['investigator']
      ['methodology']['options'];
    if ($methodology !== '' && !isset($options[$methodology])) {
      throw new \RuntimeException(
        "Unsupported Investigator methodology '{$methodology}'."
      );
    }
    $character_data['investigator_state'] = array_replace_recursive([
      'methodology' => $methodology,
      'active_leads' => [],
      'stratagem' => NULL,
      'versatile_vials' => 0,
      'temporary_skill' => NULL,
    ], is_array($character_data['investigator_state'] ?? NULL)
      ? $character_data['investigator_state']
      : []);
    return $character_data;
  }

  /**
   * Select a permanent methodology and apply its fixed grants.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectMethodology(
    array $character_data,
    string $methodology,
    string $intelligence_skill = ''
  ): array {
    $character_data = $this->initialize($character_data);
    $methodology = strtolower(trim($methodology));
    $definition = CharacterRulesCatalog::CLASSES['investigator']
      ['methodology']['options'][$methodology] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException(
        "Unsupported Investigator methodology '{$methodology}'."
      );
    }
    $existing = (string) $character_data['investigator_state']['methodology'];
    if ($existing !== '' && $existing !== $methodology) {
      throw new \RuntimeException(
        "Investigator methodology '{$existing}' cannot be changed to "
        . "'{$methodology}'."
      );
    }
    $character_data['investigator_state']['methodology'] = $methodology;
    $character_data['subclass'] = $methodology;
    $character_data['basicInfo']['subclass'] = $methodology;
    $skill = (string) (
      $definition['auto_grants']['skill_proficiency'] ?? ''
    );
    if ($methodology === 'empiricism') {
      $skill = trim($intelligence_skill);
      if (!in_array(strtolower($skill), [
        'arcana', 'crafting', 'medicine', 'occultism', 'society',
      ], TRUE)) {
        throw new \InvalidArgumentException(
          'Empiricism requires an Intelligence-based skill selection.'
        );
      }
    }
    if ($skill !== '') {
      $character_data['trained_skills'] = array_values(array_unique(
        array_merge(
          (array) ($character_data['trained_skills'] ?? []),
          [$skill]
        )
      ));
    }
    $grants = (array) ($definition['auto_grants'] ?? []);
    $feats = (array) (
      $grants['feats'] ?? (
        isset($grants['feat']) ? [$grants['feat']] : []
      )
    );
    $character_data['features']['feats'] = is_array(
      $character_data['features']['feats'] ?? NULL
    ) ? $character_data['features']['feats'] : [];
    foreach ($feats as $feat) {
      $id = strtolower(trim((string) $feat));
      $id = str_replace([' ', "'"], ['-', ''], $id);
      if ($id !== '' && !in_array(
        $id,
        array_column($character_data['features']['feats'], 'id'),
        TRUE
      )) {
        $character_data['features']['feats'][] = ['id' => $id];
      }
    }
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function pursueLead(array $character_data, string $target): array {
    $character_data = $this->initialize($character_data);
    $target = trim($target);
    if ($target === '') {
      throw new \InvalidArgumentException(
        'Pursue a Lead requires a target.'
      );
    }
    $leads = array_values(array_filter(
      (array) $character_data['investigator_state']['active_leads'],
      static fn(mixed $lead): bool => (string) $lead !== $target
    ));
    $leads[] = $target;
    $character_data['investigator_state']['active_leads'] = array_slice(
      $leads,
      -2
    );
    return $character_data;
  }

  /**
   * Store a Devise a Stratagem d20 result for one turn.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function deviseStratagem(
    array $character_data,
    string $target,
    int $roll,
    int $turn
  ): array {
    $character_data = $this->initialize($character_data);
    if ($roll < 1 || $roll > 20) {
      throw new \InvalidArgumentException(
        "Devise a Stratagem roll '{$roll}' is outside 1-20."
      );
    }
    if ((int) (
      $character_data['investigator_state']['stratagem']['turn'] ?? 0
    ) === $turn) {
      throw new \RuntimeException(
        'Devise a Stratagem can be used only once per turn.'
      );
    }
    $character_data['investigator_state']['stratagem'] = [
      'target' => $target,
      'roll' => $roll,
      'turn' => $turn,
      'consumed' => FALSE,
    ];
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function stratagemActionCost(
    array $character_data,
    string $target
  ): int {
    $character_data = $this->initialize($character_data);
    return in_array(
      $target,
      (array) $character_data['investigator_state']['active_leads'],
      TRUE
    ) || $character_data['investigator_state']['methodology'] === 'empiricism'
      ? 0
      : 1;
  }

  /**
   * Roll Strategic Strike precision damage for a valid stored stratagem.
   *
   * @param array<string, mixed> $character_data
   */
  public function resolveStrategicStrike(
    array $character_data,
    string $target,
    int $turn
  ): int {
    $character_data = $this->initialize($character_data);
    $stratagem = (array) (
      $character_data['investigator_state']['stratagem'] ?? []
    );
    if (($stratagem['target'] ?? '') !== $target
      || (int) ($stratagem['turn'] ?? 0) !== $turn
      || !empty($stratagem['consumed'])) {
      return 0;
    }
    $level = (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    );
    $dice = 1 + intdiv(max(0, $level - 1), 4);
    $damage = 0;
    for ($i = 0; $i < $dice; $i++) {
      $damage += $this->numbers !== NULL
        ? $this->numbers->rollPathfinderDie(6)
        : random_int(1, 6);
    }
    return $damage;
  }

  /**
   * Set daily versatile vials from Intelligence modifier.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function dailyPreparations(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['investigator_state']['versatile_vials'] =
      $character_data['investigator_state']['methodology']
      === 'alchemical-sciences'
      ? max(0, (int) floor((((int) (
          $character_data['abilities']['intelligence'] ?? 10
        )) - 10) / 2))
      : 0;
    return $character_data;
  }

}
