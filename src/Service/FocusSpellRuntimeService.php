<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical runtime authority for focus-spell ownership and Focus Points.
 */
final class FocusSpellRuntimeService {

  public const MAX_FOCUS_POINTS = 3;

  /**
   * Normalize all focus spell state without losing class-owned projections.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $focus_state = is_array(
      $character_data['focus_state'] ?? NULL
    ) ? $character_data['focus_state'] : [];
    $known = array_values(array_unique(array_filter(array_merge(
      array_map(
        'strval',
        (array) ($focus_state['known_spells'] ?? [])
      ),
      $this->knownSpells($character_data)
    ))));
    $resources = is_array($character_data['resources'] ?? NULL)
      ? $character_data['resources']
      : [];
    $state_resources = is_array(
      $character_data['state']['resources'] ?? NULL
    ) ? $character_data['state']['resources'] : [];
    $focus = is_array($resources['focusPoints'] ?? NULL)
      ? $resources['focusPoints']
      : (is_array($state_resources['focusPoints'] ?? NULL)
        ? $state_resources['focusPoints']
        : $this->classPoolProjection($character_data));
    $max = min(
      self::MAX_FOCUS_POINTS,
      max(0, (int) ($focus['max'] ?? $focus['maximum'] ?? 0))
    );
    $current = max(
      0,
      min($max, (int) ($focus['current'] ?? $max))
    );
    $character_data['resources'] = $resources;
    $character_data['resources']['focusPoints'] = [
      'current' => $current,
      'max' => $max,
    ];
    $character_data['focus_state'] = array_replace_recursive([
      'known_spells' => [],
      'pool_sources' => [],
      'spent_since_refocus' => 0,
      'suspended' => FALSE,
      'suspension_reason' => NULL,
    ], $focus_state);
    $character_data['focus_state']['known_spells'] = $known;
    $character_data['spells'] = is_array(
      $character_data['spells'] ?? NULL
    ) ? $character_data['spells'] : [];
    $character_data['spells']['focus_spells'] = $known;
    $character_data['focus_spells'] = $known;
    return $this->syncClassPools($character_data);
  }

  /**
   * Grant one or more focus spells and optionally fund one pool source.
   *
   * @param array<string, mixed> $character_data
   * @param string[] $spell_ids
   *
   * @return array<string, mixed>
   */
  public function grant(
    array $character_data,
    array $spell_ids,
    string $owner,
    string $pool_source = '',
    bool $increase_pool = FALSE,
    bool $refill = TRUE
  ): array {
    $character_data = $this->initialize($character_data);
    $owner = strtolower(trim($owner));
    $spells = array_values(array_unique(array_filter(array_merge(
      (array) ($character_data['focus_state']['known_spells'] ?? []),
      array_map(
        static fn(mixed $spell): string =>
          strtolower(str_replace('_', '-', trim((string) $spell))),
        $spell_ids
      )
    ))));
    $character_data['focus_state']['known_spells'] = $spells;
    foreach ($spells as $spell_id) {
      if (!in_array(
        $spell_id,
        (array) ($character_data['spells']['focus_spells'] ?? []),
        TRUE
      )) {
        $character_data['spells']['focus_spells'][] = $spell_id;
      }
    }
    $pool_source = strtolower(trim($pool_source));
    if ($increase_pool && $pool_source !== '') {
      $sources = (array) (
        $character_data['focus_state']['pool_sources'] ?? []
      );
      if (empty($sources[$pool_source])) {
        $sources[$pool_source] = TRUE;
        $character_data['focus_state']['pool_sources'] = $sources;
        $max = min(
          self::MAX_FOCUS_POINTS,
          (int) ($character_data['resources']['focusPoints']['max'] ?? 0)
            + 1
        );
        $current = (int) (
          $character_data['resources']['focusPoints']['current'] ?? 0
        ) + 1;
        $character_data['resources']['focusPoints'] = [
          'current' => min($max, $refill ? $max : $current),
          'max' => $max,
        ];
      }
    }
    $character_data = $this->mirrorOwnerSpells(
      $character_data,
      $owner,
      $spell_ids
    );
    return $this->initialize($character_data);
  }

  /**
   * Establish a class's initial pool without resetting a larger grant.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function ensurePool(
    array $character_data,
    int $minimum,
    string $pool_source = 'class',
    bool $refill = TRUE
  ): array {
    $character_data = $this->initialize($character_data);
    $minimum = min(self::MAX_FOCUS_POINTS, max(0, $minimum));
    $sources = (array) (
      $character_data['focus_state']['pool_sources'] ?? []
    );
    $source = strtolower(trim($pool_source));
    $maximum = min(
      self::MAX_FOCUS_POINTS,
      max(
        $minimum,
        (int) ($character_data['resources']['focusPoints']['max'] ?? 0)
      )
    );
    $current = (int) (
      $character_data['resources']['focusPoints']['current'] ?? 0
    );
    $character_data['resources']['focusPoints'] = [
      'current' => $refill ? $maximum : min($maximum, $current),
      'max' => $maximum,
    ];
    if ($source !== '') {
      $sources[$source] = TRUE;
      $character_data['focus_state']['pool_sources'] = $sources;
    }
    return $this->syncClassPools($character_data);
  }

  /**
   * Whether a spell is canonically owned by the actor.
   */
  public function knowsSpell(array $character_data, string $spell_id): bool {
    $spell_id = strtolower(str_replace(
      '_',
      '-',
      trim($spell_id)
    ));
    return in_array(
      $spell_id,
      $this->knownSpells($character_data),
      TRUE
    );
  }

  /**
   * Spend one Focus Point for an entitled focus spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{state:array<string,mixed>,remaining:int,maximum:int}
   */
  public function spend(
    array $character_data,
    string $spell_id
  ): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(str_replace(
      '_',
      '-',
      trim($spell_id)
    ));
    $known = $this->knownSpells($character_data);
    if ($known !== []
      && !in_array($spell_id, $known, TRUE)) {
      throw new \RuntimeException(
        "Focus spell '{$spell_id}' is not known."
      );
    }
    return $this->spendPoint($character_data);
  }

  /**
   * Spend one Focus Point for a focus-powered non-spell effect.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{state:array<string,mixed>,remaining:int,maximum:int}
   */
  public function spendPoint(array $character_data): array {
    $character_data = $this->initialize($character_data);
    if (!empty($character_data['focus_state']['suspended'])) {
      throw new \RuntimeException(
        (string) (
          $character_data['focus_state']['suspension_reason']
          ?? 'Focus Points are currently suspended.'
        )
      );
    }
    $current = (int) (
      $character_data['resources']['focusPoints']['current'] ?? 0
    );
    $maximum = (int) (
      $character_data['resources']['focusPoints']['max'] ?? 0
    );
    if ($current <= 0) {
      throw new \InvalidArgumentException('No focus points remaining');
    }
    $character_data['resources']['focusPoints'] = [
      'current' => $current - 1,
      'max' => $maximum,
    ];
    $character_data['focus_state']['spent_since_refocus'] =
      (int) (
        $character_data['focus_state']['spent_since_refocus'] ?? 0
      ) + 1;
    $character_data = $this->syncClassPools($character_data);
    return [
      'state' => $character_data,
      'remaining' => $current - 1,
      'maximum' => $maximum,
    ];
  }

  /**
   * Recover Focus Points and clear spend accounting.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function refocus(array $character_data, int $amount = 1): array {
    $character_data = $this->initialize($character_data);
    $maximum = (int) (
      $character_data['resources']['focusPoints']['max'] ?? 0
    );
    $current = (int) (
      $character_data['resources']['focusPoints']['current'] ?? 0
    );
    $character_data['resources']['focusPoints'] = [
      'current' => min($maximum, $current + max(0, $amount)),
      'max' => $maximum,
    ];
    $character_data['focus_state']['spent_since_refocus'] = 0;
    return $this->syncClassPools($character_data);
  }

  /**
   * Fully restore the Focus Point pool.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function restore(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $maximum = (int) (
      $character_data['resources']['focusPoints']['max'] ?? 0
    );
    $character_data['resources']['focusPoints'] = [
      'current' => $maximum,
      'max' => $maximum,
    ];
    $character_data['focus_state']['spent_since_refocus'] = 0;
    return $this->syncClassPools($character_data);
  }

  /**
   * Reconcile an execution projection with an already-authorized spend.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function reconcileRemaining(
    array $character_data,
    int $remaining
  ): array {
    $character_data = $this->initialize($character_data);
    $maximum = (int) (
      $character_data['resources']['focusPoints']['max'] ?? 0
    );
    if ($maximum <= 0) {
      $maximum = max(0, $remaining);
    }
    $character_data['resources']['focusPoints'] = [
      'current' => min($maximum, max(0, $remaining)),
      'max' => $maximum,
    ];
    return $this->syncClassPools($character_data);
  }

  /**
   * Restore an exact saved pool snapshot during a transactional rollback.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function restorePool(
    array $character_data,
    int $current,
    int $maximum
  ): array {
    $character_data = $this->initialize($character_data);
    $maximum = min(self::MAX_FOCUS_POINTS, max(0, $maximum));
    $character_data['resources']['focusPoints'] = [
      'current' => min($maximum, max(0, $current)),
      'max' => $maximum,
    ];
    return $this->syncClassPools($character_data);
  }

  public function effectiveRank(int $character_level): int {
    return max(1, min(10, (int) ceil(
      max(1, min(20, $character_level)) / 2
    )));
  }

  public function poolSize(array $character_data): int {
    $explicit = $character_data['resources']['focusPoints']['max']
      ?? $character_data['focus_pool_size']
      ?? $character_data['stats']['focus_pool_size']
      ?? NULL;
    if (is_numeric($explicit)) {
      return min(self::MAX_FOCUS_POINTS, max(0, (int) $explicit));
    }
    return min(
      self::MAX_FOCUS_POINTS,
      count((array) ($character_data['focus_sources'] ?? []))
    );
  }

  /**
   * Suspend or resume all focus-powered effects.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function suspend(
    array $character_data,
    bool $suspended,
    string $reason = ''
  ): array {
    $character_data = $this->initialize($character_data);
    if ($suspended
      && empty($character_data['focus_state']['suspended'])) {
      $character_data['focus_state']['pool_before_suspension'] =
        $character_data['resources']['focusPoints'];
      $character_data['resources']['focusPoints'] = [
        'current' => 0,
        'max' => 0,
      ];
    }
    elseif (!$suspended
      && !empty($character_data['focus_state']['suspended'])
      && is_array(
        $character_data['focus_state']['pool_before_suspension'] ?? NULL
      )) {
      $character_data['resources']['focusPoints'] =
        $character_data['focus_state']['pool_before_suspension'];
      unset(
        $character_data['focus_state']['pool_before_suspension']
      );
    }
    $character_data['focus_state']['suspended'] = $suspended;
    $character_data['focus_state']['suspension_reason'] =
      $suspended ? $reason : NULL;
    return $this->syncClassPools($character_data);
  }

  /**
   * @return string[]
   */
  public function spellIds(array $character_data): array {
    return $this->knownSpells($character_data);
  }

  /**
   * Collect known focus spells from all class-owned projections.
   *
   * @param array<string, mixed> $character_data
   *
   * @return string[]
   */
  private function knownSpells(array $character_data): array {
    $sources = [
      $character_data['focus_spells'] ?? NULL,
      $character_data['spells']['focus_spells'] ?? NULL,
      $character_data['cleric_state']['focus_spells'] ?? NULL,
      $character_data['champion_state']['devotion_spells'] ?? NULL,
      $character_data['monk_state']['ki_spells'] ?? NULL,
      $character_data['oracle_state']['revelations'] ?? NULL,
      $character_data['witch_state']['hex_cantrip'] ?? NULL,
      array_map(
        static fn(mixed $hex): mixed =>
          is_array($hex) ? ($hex['id'] ?? NULL) : NULL,
        (array) ($character_data['witch_state']['hexes'] ?? [])
      ),
      $character_data['druid_state']['order_spells'] ?? NULL,
      $character_data['sorcerer_state']['bloodline_spells'] ?? NULL,
      $character_data['som_state']['focus_spells'] ?? NULL,
      $character_data['wizard_state']['school_focus_spell'] ?? NULL,
      $character_data['wizard_state']['focus_spells'] ?? NULL,
      $character_data['bard_state']['focus_spells'] ?? NULL,
    ];
    $spells = [];
    foreach ($sources as $source) {
      foreach ((array) $source as $spell) {
        if (!is_scalar($spell)) {
          continue;
        }
        $spell = strtolower(str_replace(
          '_',
          '-',
          trim((string) $spell)
        ));
        if ($spell !== '') {
          $spells[] = $spell;
        }
      }
    }
    return array_values(array_unique($spells));
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array{current:int,max:int}
   */
  private function classPoolProjection(array $character_data): array {
    foreach ([
      $character_data['champion_state']['focus_pool'] ?? NULL,
      $character_data['monk_state']['focus_pool'] ?? NULL,
    ] as $pool) {
      if (!is_array($pool)) {
        continue;
      }
      return [
        'current' => (int) (
          $pool['current'] ?? $pool['minimum'] ?? 0
        ),
        'max' => (int) (
          $pool['maximum'] ?? $pool['max'] ?? 0
        ),
      ];
    }
    return ['current' => 0, 'max' => 0];
  }

  /**
   * Mirror owner spell projections without changing class state structure.
   *
   * @param array<string, mixed> $character_data
   * @param string[] $spell_ids
   *
   * @return array<string, mixed>
   */
  private function mirrorOwnerSpells(
    array $character_data,
    string $owner,
    array $spell_ids
  ): array {
    $owner = strtolower(trim($owner));
    $spell_ids = array_values(array_map(
      static fn(mixed $spell): string =>
        strtolower(str_replace('_', '-', trim((string) $spell))),
      $spell_ids
    ));
    $paths = match ($owner) {
      'cleric' => ['cleric_state', 'focus_spells'],
      'champion' => ['champion_state', 'devotion_spells'],
      'monk' => ['monk_state', 'ki_spells'],
      'oracle' => ['oracle_state', 'revelations'],
      'druid' => ['druid_state', 'order_spells'],
      'sorcerer' => ['sorcerer_state', 'bloodline_spells'],
      'summoner' => ['som_state', 'focus_spells'],
      'wizard' => ['wizard_state', 'focus_spells'],
      'bard' => ['bard_state', 'focus_spells'],
      default => NULL,
    };
    if (is_array($paths)) {
      $character_data[$paths[0]] = is_array(
        $character_data[$paths[0]] ?? NULL
      ) ? $character_data[$paths[0]] : [];
      $character_data[$paths[0]][$paths[1]] = array_values(
        array_unique(array_merge(
          (array) ($character_data[$paths[0]][$paths[1]] ?? []),
          $spell_ids
        ))
      );
    }
    elseif ($owner === 'witch') {
      $character_data['witch_state'] = is_array(
        $character_data['witch_state'] ?? NULL
      ) ? $character_data['witch_state'] : [];
      $character_data['witch_state']['familiar'] = is_array(
        $character_data['witch_state']['familiar'] ?? NULL
      ) ? $character_data['witch_state']['familiar'] : [];
      $character_data['witch_state']['familiar']['spells'] =
        array_values(array_unique(array_merge(
          (array) (
            $character_data['witch_state']['familiar']['spells'] ?? []
          ),
          $spell_ids
        )));
    }
    return $character_data;
  }

  /**
   * Keep legacy class pool projections synchronized with the canonical pool.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function syncClassPools(array $character_data): array {
    $current = (int) (
      $character_data['resources']['focusPoints']['current'] ?? 0
    );
    $maximum = (int) (
      $character_data['resources']['focusPoints']['max'] ?? 0
    );
    if (is_array($character_data['champion_state']['focus_pool'] ?? NULL)) {
      $character_data['champion_state']['focus_pool'] = [
        'current' => $current,
        'maximum' => $maximum,
      ];
      $character_data['champion_state']['focus_points_spent_since_refocus']
        = (int) (
          $character_data['focus_state']['spent_since_refocus'] ?? 0
        );
    }
    if (is_array($character_data['monk_state']['focus_pool'] ?? NULL)) {
      $character_data['monk_state']['focus_pool'] = [
        'current' => $current,
        'maximum' => $maximum,
      ];
      $character_data['monk_state']['focus_points_spent_since_refocus']
        = (int) (
          $character_data['focus_state']['spent_since_refocus'] ?? 0
        );
    }
    if (is_array(
      $character_data['state']['resources']['focusPoints'] ?? NULL
    )) {
      $character_data['state']['resources']['focusPoints'] = [
        'current' => $current,
        'max' => $maximum,
      ];
      $character_data['state']['focus_points'] = [
        'current' => $current,
        'max' => $maximum,
      ];
      $character_data['focus_points'] = $current;
    }
    return $character_data;
  }

}
