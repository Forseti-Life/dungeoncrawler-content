<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Magus hybrid study, Spellstrike, and Arcane Cascade state.
 */
final class MagusRuntimeService {

  public const HYBRID_STUDIES = [
    'inexorable-iron',
    'laughing-shadow',
    'sparkling-targe',
    'starlit-span',
    'twisting-tree',
  ];

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $study = strtolower(trim((string) (
      $character_data['magus_state']['hybrid_study']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($study !== '' && !in_array($study, self::HYBRID_STUDIES, TRUE)) {
      throw new \RuntimeException(
        "Unsupported Magus hybrid study '{$study}'."
      );
    }
    $character_data['magus_state'] = array_replace_recursive([
      'hybrid_study' => $study,
      'spellstrike' => [
        'charged' => FALSE,
        'spell_id' => NULL,
        'spell_rank' => 0,
      ],
      'arcane_cascade' => [
        'active' => FALSE,
      ],
    ], is_array($character_data['magus_state'] ?? NULL)
      ? $character_data['magus_state']
      : []);
    return $character_data;
  }

  /**
   * Select the permanent hybrid study.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectStudy(array $character_data, string $study): array {
    $study = strtolower(trim($study));
    if (!in_array($study, self::HYBRID_STUDIES, TRUE)) {
      throw new \RuntimeException(
        "Unsupported Magus hybrid study '{$study}'."
      );
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['magus_state']['hybrid_study'];
    if ($existing !== '' && $existing !== $study) {
      throw new \RuntimeException(
        "Magus hybrid study '{$existing}' is permanent and cannot be changed to '{$study}'."
      );
    }
    $character_data['magus_state']['hybrid_study'] = $study;
    $character_data['subclass'] = $study;
    $character_data['basicInfo']['subclass'] = $study;
    return $character_data;
  }

  /**
   * Charge Spellstrike with a spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function rechargeSpellstrike(
    array $character_data,
    string $spell_id,
    int $spell_rank
  ): array {
    $spell_id = strtolower(trim($spell_id));
    if ($spell_id === '' || $spell_rank < 0) {
      throw new \InvalidArgumentException(
        'Spellstrike recharge requires a valid spell and rank.'
      );
    }
    $character_data = $this->initialize($character_data);
    $character_data['magus_state']['spellstrike'] = [
      'charged' => TRUE,
      'spell_id' => $spell_id,
      'spell_rank' => $spell_rank,
    ];
    return $character_data;
  }

  /**
   * Consume a charged Spellstrike.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{character_data:array<string,mixed>,spell_id:string,spell_rank:int}
   */
  public function useSpellstrike(array $character_data): array {
    $character_data = $this->initialize($character_data);
    if (empty($character_data['magus_state']['spellstrike']['charged'])) {
      throw new \RuntimeException('Spellstrike must be charged before use.');
    }
    $spell_id = (string) (
      $character_data['magus_state']['spellstrike']['spell_id'] ?? ''
    );
    $spell_rank = (int) (
      $character_data['magus_state']['spellstrike']['spell_rank'] ?? 0
    );
    $character_data['magus_state']['spellstrike'] = [
      'charged' => FALSE,
      'spell_id' => NULL,
      'spell_rank' => 0,
    ];
    return [
      'character_data' => $character_data,
      'spell_id' => $spell_id,
      'spell_rank' => $spell_rank,
    ];
  }

  /**
   * Enter Arcane Cascade.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function enterArcaneCascade(
    array $character_data,
    string $damage_type
  ): array {
    $character_data = $this->initialize($character_data);
    $character_data['magus_state']['arcane_cascade'] = [
      'active' => TRUE,
      'damage_type' => strtolower(trim($damage_type)),
    ];
    return $character_data;
  }

  /**
   * Exit Arcane Cascade.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function exitArcaneCascade(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['magus_state']['arcane_cascade'] = [
      'active' => FALSE,
    ];
    return $character_data;
  }

  /**
   * Arcane Cascade adds one damage, two at level 7, three at level 15.
   *
   * @param array<string, mixed> $character_data
   */
  public function cascadeDamage(array $character_data): int {
    $character_data = $this->initialize($character_data);
    if (empty($character_data['magus_state']['arcane_cascade']['active'])) {
      return 0;
    }
    $level = $this->level($character_data);
    return $level >= 15 ? 3 : ($level >= 7 ? 2 : 1);
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function hybridStudyProjection(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $study = (string) $character_data['magus_state']['hybrid_study'];
    return match ($study) {
      'inexorable-iron' => ['post_spellstrike_resistance' => 5],
      'laughing-shadow' => [
        'spellstrike_step' => TRUE,
        'darkvision' => TRUE,
      ],
      'sparkling-targe' => [
        'shield_block_resistance' => 5,
      ],
      'starlit-span' => [
        'ranged_spellstrike' => TRUE,
      ],
      'twisting-tree' => [
        'staff_reach' => TRUE,
        'staff_trip' => TRUE,
      ],
      default => [],
    };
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
