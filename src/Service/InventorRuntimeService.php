<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Inventor Innovation, Overdrive, and Unstable state.
 */
final class InventorRuntimeService {

  public const INNOVATIONS = ['construct', 'weapon', 'armor'];

  public function __construct(
    private readonly NumberGenerationService $numberGeneration = new NumberGenerationService()
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $innovation = strtolower(trim((string) (
      $character_data['inventor_state']['innovation']
      ?? $character_data['innovation']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($innovation !== '' && !in_array($innovation, self::INNOVATIONS, TRUE)) {
      throw new \RuntimeException(
        "Unsupported Inventor innovation '{$innovation}'."
      );
    }
    $character_data['inventor_state'] = array_replace_recursive([
      'innovation' => $innovation,
      'overdrive' => [
        'active' => FALSE,
        'damage_bonus' => 0,
        'expires_at' => 0,
      ],
      'innovation_profile' => [],
      'last_unstable_action' => NULL,
      'last_unstable_roll' => NULL,
      'last_unstable_damage' => 0,
    ], is_array($character_data['inventor_state'] ?? NULL)
      ? $character_data['inventor_state']
      : []);
    $profile = is_array(
      $character_data['inventor_state']['innovation_profile'] ?? NULL
    ) ? $character_data['inventor_state']['innovation_profile'] : [];
    if ($innovation !== '' && $profile !== []) {
      $level = $this->level($character_data);
      $profile['modifications'] = max(
        (int) ($profile['modifications'] ?? 1),
        $level >= 13 ? 3 : ($level >= 7 ? 2 : 1)
      );
      $character_data['inventor_state']['innovation_profile'] = $profile;
    }
    return $character_data;
  }

  /**
   * Select the permanent innovation.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectInnovation(
    array $character_data,
    string $innovation
  ): array {
    $innovation = strtolower(trim($innovation));
    if (!in_array($innovation, self::INNOVATIONS, TRUE)) {
      throw new \RuntimeException(
        "Unsupported Inventor innovation '{$innovation}'."
      );
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['inventor_state']['innovation'];
    if ($existing !== '' && $existing !== $innovation) {
      throw new \RuntimeException(
        "Inventor innovation '{$existing}' is permanent and cannot be changed to '{$innovation}'."
      );
    }
    $character_data['inventor_state']['innovation'] = $innovation;
    $character_data['inventor_state']['innovation_profile'] = [
      'type' => $innovation,
      'level' => $this->level($character_data),
      'modifications' => 1,
      'tool_sets' => [],
    ];
    $character_data['innovation'] = $innovation;
    $character_data['subclass'] = $innovation;
    $character_data['basicInfo']['subclass'] = $innovation;
    return $character_data;
  }

  /**
   * Resolve an Overdrive Crafting check.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function overdrive(
    array $character_data,
    int $crafting_modifier,
    ?int $forced_roll = NULL,
    ?int $now = NULL
  ): array {
    $character_data = $this->initialize($character_data);
    $roll = $forced_roll ?? $this->numberGeneration->rollPathfinderDie(20);
    $dc = 15 + $this->level($character_data);
    $total = $roll + $crafting_modifier;
    $degree = $this->degree($roll, $total, $dc);
    $bonus = match ($degree) {
      'critical_success' => 3,
      'success' => 2,
      default => 0,
    };
    $damage = 0;
    if ($degree === 'critical_failure') {
      $damage = $this->rollUnstableDamage($character_data);
      $character_data['inventor_state']['last_unstable_action'] = 'overdrive';
      $character_data['inventor_state']['last_unstable_roll'] = $roll;
      $character_data['inventor_state']['last_unstable_damage'] = $damage;
    }
    $character_data['inventor_state']['overdrive'] = [
      'active' => $bonus > 0,
      'damage_bonus' => $bonus,
      'expires_at' => $bonus > 0 ? ($now ?? time()) + 60 : 0,
    ];
    $character_data['inventor_state']['last_overdrive'] = [
      'roll' => $roll,
      'total' => $total,
      'dc' => $dc,
      'degree' => $degree,
      'damage_bonus' => $bonus,
      'self_damage' => $damage,
    ];
    return $character_data;
  }

  /**
   * Resolve any Unstable action and record its self-damage consequence.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{character_data:array<string,mixed>,damage:int,critical_failure:bool}
   */
  public function resolveUnstable(
    array $character_data,
    string $action,
    string $degree
  ): array {
    $character_data = $this->initialize($character_data);
    $critical_failure = strtolower($degree) === 'critical_failure';
    $damage = $critical_failure
      ? $this->rollUnstableDamage($character_data)
      : 0;
    $character_data['inventor_state']['last_unstable_action'] = $action;
    $character_data['inventor_state']['last_unstable_roll'] = strtolower($degree);
    $character_data['inventor_state']['last_unstable_damage'] = $damage;
    return [
      'character_data' => $character_data,
      'damage' => $damage,
      'critical_failure' => $critical_failure,
    ];
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function overdriveDamage(array $character_data, ?int $now = NULL): int {
    $character_data = $this->initialize($character_data);
    $overdrive = (array) $character_data['inventor_state']['overdrive'];
    if (empty($overdrive['active'])
      || (int) ($overdrive['expires_at'] ?? 0) <= ($now ?? time())) {
      return 0;
    }
    return (int) ($overdrive['damage_bonus'] ?? 0);
  }

  /**
   * Store tools inside the innovation.
   *
   * @param array<string, mixed> $character_data
   * @param array<int, string> $tools
   *
   * @return array<string, mixed>
   */
  public function attachBuiltInTools(
    array $character_data,
    array $tools,
    int $bulk = 0
  ): array {
    $character_data = $this->initialize($character_data);
    if (count($tools) > 2 || $bulk > 2) {
      throw new \RuntimeException(
        'Built-In Tools supports at most two tool sets totaling 2 Bulk.'
      );
    }
    $character_data['inventor_state']['innovation_profile']['tool_sets'] =
      array_values(array_unique(array_map('strval', $tools)));
    return $character_data;
  }

  /**
   * Repair a construct/innovation state packet.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{character_data:array<string,mixed>,healed:int}
   */
  public function haphazardRepair(
    array $character_data,
    int $maximum_hp,
    int $current_hp,
    string $degree
  ): array {
    $character_data = $this->initialize($character_data);
    $unstable = $this->resolveUnstable(
      $character_data,
      'haphazard-repair',
      $degree
    );
    $healed = in_array(
      strtolower($degree),
      ['success', 'critical_success'],
      TRUE
    ) ? max(1, $this->level($character_data) * 5)
      : 0;
    $healed = min($healed, max(0, $maximum_hp - $current_hp));
    $unstable['character_data']['inventor_state']['innovation_profile']['hp'] =
      min($maximum_hp, $current_hp + $healed);
    return [
      'character_data' => $unstable['character_data'],
      'healed' => $healed,
    ];
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function rollUnstableDamage(array $character_data): int {
    $level = $this->level($character_data);
    $dice = $level >= 19 ? 6 : ($level >= 15 ? 5 : ($level >= 11 ? 4
      : ($level >= 7 ? 3 : ($level >= 3 ? 2 : 1))));
    $damage = 0;
    for ($index = 0; $index < $dice; $index++) {
      $damage += $this->numberGeneration->rollPathfinderDie(6);
    }
    return $damage;
  }

  private function degree(int $roll, int $total, int $dc): string {
    $base = match (TRUE) {
      $total >= $dc + 10 => 'critical_success',
      $total >= $dc => 'success',
      $total <= $dc - 10 => 'critical_failure',
      default => 'failure',
    };
    if ($roll === 20) {
      return $base === 'critical_failure'
        ? 'failure'
        : ($base === 'success' ? 'critical_success' : $base);
    }
    if ($roll === 1) {
      return $base === 'critical_success'
        ? 'success'
        : ($base === 'success' ? 'failure' : 'critical_failure');
    }
    return $base;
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
