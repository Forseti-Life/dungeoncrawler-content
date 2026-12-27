<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-021 room-role allocator.
 *
 * Allocates room roles for a requested profile and room count from a DG-020
 * decision receipt. Allocation is deterministic for a given seed and never
 * calls a model, mutates storage, or emits generated room definitions.
 */
final class RoomRoleAllocator {

  public const SCHEMA_VERSION = 'room-role-allocation-v1';
  public const BASIS = 'room_role_allocator_v1';

  public const ROLE_ENTRY = 'entry';
  public const ROLE_CONNECTOR = 'connector';
  public const ROLE_GOAL = 'goal';
  public const ROLE_UTILITY = 'utility';
  public const ROLE_BOSS = 'boss';
  public const ROLE_LOOT = 'loot';
  public const ROLE_SERVICE = 'service';

  /**
   * All roles in canonical output order.
   */
  public const ROLES = [
    self::ROLE_ENTRY,
    self::ROLE_CONNECTOR,
    self::ROLE_GOAL,
    self::ROLE_UTILITY,
    self::ROLE_BOSS,
    self::ROLE_LOOT,
    self::ROLE_SERVICE,
  ];

  public const MIN_ROOM_COUNT = 3;
  public const MAX_ROOM_COUNT = 30;
  public const MIN_SEED = 0;
  public const MAX_SEED = 2147483647;

  /**
   * Roles considered before weighted extras once minimums are satisfied.
   */
  private const PRESENCE_ORDER = [
    self::ROLE_CONNECTOR,
    self::ROLE_UTILITY,
    self::ROLE_LOOT,
    self::ROLE_SERVICE,
    self::ROLE_BOSS,
  ];

  /**
   * Per-profile role ranges: role => [min, max, weight].
   *
   * Minimum totals are 3; maximum totals are 30 for every canonical profile.
   */
  private const PROFILE_POLICIES = [
    'dungeon' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 13, 4],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 2],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 4, 1],
    ],
    'cave' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 14, 5],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 1],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 3, 1],
    ],
    'underground' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 14, 4],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 2],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 4, 1],
      self::ROLE_SERVICE => [0, 4, 2],
    ],
    'crypt' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 13, 3],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 2],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 4, 2],
    ],
    'underdark' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 14, 4],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 2],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 3, 1],
    ],
    'demonic' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 13, 3],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 2],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 6, 3],
      self::ROLE_SERVICE => [0, 3, 1],
    ],
    'ruins' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 13, 4],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 6, 2],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 3, 1],
    ],
    'mine' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 14, 5],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 5, 1],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 3, 1],
    ],
    'sewer' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 14, 4],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 4, 1],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 4, 1],
      self::ROLE_SERVICE => [0, 5, 3],
    ],
    'city' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 10, 2],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 6, 2],
      self::ROLE_BOSS => [0, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [1, 6, 4],
    ],
    'fortress' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 10, 2],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 7, 3],
      self::ROLE_BOSS => [1, 1, 1],
      self::ROLE_LOOT => [0, 4, 1],
      self::ROLE_SERVICE => [0, 6, 3],
    ],
    'outpost' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [0, 12, 3],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [1, 5, 2],
      self::ROLE_BOSS => [0, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 5, 2],
    ],
    'forest' => [
      self::ROLE_ENTRY => [1, 1, 1],
      self::ROLE_CONNECTOR => [1, 15, 6],
      self::ROLE_GOAL => [1, 1, 1],
      self::ROLE_UTILITY => [0, 4, 1],
      self::ROLE_BOSS => [0, 1, 1],
      self::ROLE_LOOT => [0, 5, 2],
      self::ROLE_SERVICE => [0, 3, 1],
    ],
  ];

  /**
   * Allocate deterministic room roles for a profile and room count.
   *
   * @param array<string, mixed> $input
   *   Accepts profile_id|theme|profile, room_count, decision_receipt|decision,
   *   and optional seed.
   *
   * @return array<string, mixed>
   *   Allocation receipt with rooms, role counts, and effective role ranges.
   */
  public function allocate(array $input): array {
    [$profile_id, $profile] = $this->resolveProfile($input);
    $room_count = $this->resolveRoomCount($input);
    $seed = $this->resolveSeed($input);
    $receipt = $this->resolveDecisionReceipt($input, $profile_id);

    $decision = $receipt['decision'];
    $ranges = self::PROFILE_POLICIES[$profile_id];
    if ($decision === DungeonRequiredDecisionPolicy::DECISION_REQUIRED) {
      $ranges[self::ROLE_BOSS][0] = max($ranges[self::ROLE_BOSS][0], 1);
    }

    $minimum_total = 0;
    $maximum_total = 0;
    foreach ($ranges as $range) {
      $minimum_total += $range[0];
      $maximum_total += $range[1];
    }
    if ($room_count < $minimum_total || $room_count > $maximum_total) {
      throw new \InvalidArgumentException(sprintf(
        "room_count %d is outside the allowed range %d..%d for profile '%s'.",
        $room_count,
        $minimum_total,
        $maximum_total,
        $profile_id
      ));
    }

    $counts = array_fill_keys(self::ROLES, 0);
    foreach ($ranges as $role => $range) {
      $counts[$role] = $range[0];
    }
    $allocated = array_sum($counts);

    foreach (self::PRESENCE_ORDER as $role) {
      if ($allocated >= $room_count) {
        break;
      }
      if ($counts[$role] === 0 && $ranges[$role][1] > 0) {
        $counts[$role] = 1;
        $allocated++;
      }
    }

    $step = 0;
    while ($allocated < $room_count) {
      $role = $this->pickWeightedRole($profile_id, $seed, $step, $counts, $ranges);
      $counts[$role]++;
      $allocated++;
      $step++;
    }

    foreach ($counts as $role => $count) {
      if ($count < $ranges[$role][0] || $count > $ranges[$role][1]) {
        throw new \LogicException(sprintf(
          "Allocated %d '%s' rooms outside profile '%s' range %d..%d.",
          $count,
          $role,
          $profile_id,
          $ranges[$role][0],
          $ranges[$role][1]
        ));
      }
    }

    $role_sequence = $this->buildSequence($profile_id, $seed, $counts);
    $rooms = [];
    foreach ($role_sequence as $index => $role) {
      $rooms[] = [
        'index' => $index,
        'role' => $role,
      ];
    }

    $role_ranges = [];
    foreach ($ranges as $role => $range) {
      $role_ranges[$role] = [
        'min' => $range[0],
        'max' => $range[1],
      ];
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'profile_id' => $profile_id,
      'dungeon_type' => $profile['dungeon_type'],
      'layout_algorithm' => $profile['layout_algorithm'],
      'room_count' => $room_count,
      'seed' => $seed,
      'decision' => $decision,
      'decision_schema_version' => DungeonRequiredDecisionPolicy::SCHEMA_VERSION,
      'role_ranges' => $role_ranges,
      'role_counts' => $counts,
      'rooms' => $rooms,
      'evidence' => [
        'profile_id' => $profile_id,
        'dungeon_type' => $profile['dungeon_type'],
        'layout_algorithm' => $profile['layout_algorithm'],
        'room_count' => $room_count,
        'seed' => $seed,
        'decision' => $decision,
        'decision_profile_match' => TRUE,
        'decision_source' => 'dungeon_required_decision_policy_receipt',
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
      ],
    ];
  }

  /**
   * Resolve profile input and canonical profile contract.
   *
   * @return array{0: string, 1: array<string, mixed>}
   */
  private function resolveProfile(array $input): array {
    $raw = $input['profile_id'] ?? $input['theme'] ?? $input['profile'] ?? NULL;
    if (is_array($raw)) {
      $raw = $raw['profile_id'] ?? $raw['canonical_theme'] ?? $raw['theme'] ?? NULL;
    }
    if (!is_string($raw) || trim($raw) === '') {
      throw new \InvalidArgumentException('RoomRoleAllocator requires a non-empty profile_id, theme, or profile.');
    }
    $profile = DistrictProfileRegistry::resolve($raw);
    return [$profile['profile_id'], $profile];
  }

  /**
   * Validate and normalize room_count.
   */
  private function resolveRoomCount(array $input): int {
    if (!array_key_exists('room_count', $input)) {
      throw new \InvalidArgumentException('room_count is required.');
    }
    $value = $input['room_count'];
    if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
      $value = (int) $value;
    }
    if (!is_int($value) || $value < self::MIN_ROOM_COUNT || $value > self::MAX_ROOM_COUNT) {
      throw new \InvalidArgumentException(sprintf(
        'room_count must be an integer between %d and %d.',
        self::MIN_ROOM_COUNT,
        self::MAX_ROOM_COUNT
      ));
    }
    return $value;
  }

  /**
   * Validate and normalize optional seed.
   */
  private function resolveSeed(array $input): int {
    $value = $input['seed'] ?? 0;
    if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
      $value = (int) $value;
    }
    if (!is_int($value) || $value < self::MIN_SEED || $value > self::MAX_SEED) {
      throw new \InvalidArgumentException(sprintf(
        'seed must be an integer between %d and %d.',
        self::MIN_SEED,
        self::MAX_SEED
      ));
    }
    return $value;
  }

  /**
   * Validate the DG-020 decision receipt against the requested profile.
   *
   * @return array{decision: string}
   */
  private function resolveDecisionReceipt(array $input, string $profile_id): array {
    $raw = array_key_exists('decision_receipt', $input)
      ? $input['decision_receipt']
      : ($input['decision'] ?? NULL);
    if ($raw === NULL) {
      throw new \InvalidArgumentException('decision_receipt is required.');
    }
    if (is_string($raw)) {
      $raw = ['decision' => $raw];
    }
    if (!is_array($raw)) {
      throw new \InvalidArgumentException('decision_receipt must be a receipt array or decision string.');
    }

    $decision = $raw['decision'] ?? NULL;
    $allowed = [
      DungeonRequiredDecisionPolicy::DECISION_REQUIRED,
      DungeonRequiredDecisionPolicy::DECISION_OPTIONAL,
      DungeonRequiredDecisionPolicy::DECISION_NONE,
    ];
    if (!is_string($decision) || !in_array($decision, $allowed, TRUE)) {
      throw new \InvalidArgumentException('decision_receipt.decision must be required, optional, or none.');
    }

    if (array_key_exists('schema_version', $raw)
      && $raw['schema_version'] !== DungeonRequiredDecisionPolicy::SCHEMA_VERSION) {
      throw new \InvalidArgumentException(sprintf(
        "decision_receipt.schema_version must be '%s'.",
        DungeonRequiredDecisionPolicy::SCHEMA_VERSION
      ));
    }

    if (array_key_exists('profile_id', $raw)) {
      if (!is_string($raw['profile_id']) || trim($raw['profile_id']) === '') {
        throw new \InvalidArgumentException('decision_receipt.profile_id must be a non-empty string.');
      }
      $receipt_profile = DistrictProfileRegistry::canonicalize($raw['profile_id']);
      if ($receipt_profile !== $profile_id) {
        throw new \InvalidArgumentException(sprintf(
          "decision_receipt.profile_id '%s' does not match requested profile '%s'.",
          $receipt_profile,
          $profile_id
        ));
      }
    }

    if (array_key_exists('required', $raw)) {
      if (!is_bool($raw['required'])) {
        throw new \InvalidArgumentException('decision_receipt.required must be a boolean.');
      }
      $expected_required = $decision === DungeonRequiredDecisionPolicy::DECISION_REQUIRED;
      if ($raw['required'] !== $expected_required) {
        throw new \InvalidArgumentException('decision_receipt.required conflicts with decision_receipt.decision.');
      }
    }

    if ($decision === DungeonRequiredDecisionPolicy::DECISION_NONE) {
      throw new \InvalidArgumentException('Cannot allocate room roles when decision_receipt.decision is none.');
    }

    return ['decision' => $decision];
  }

  /**
   * Pick one role by deterministic weighted selection over remaining capacity.
   *
   * @param array<string, int> $counts
   * @param array<string, array{0: int, 1: int, 2: int}> $ranges
   */
  private function pickWeightedRole(string $profile_id, int $seed, int $step, array $counts, array $ranges): string {
    $total_weight = 0;
    foreach (self::ROLES as $role) {
      if ($counts[$role] < $ranges[$role][1]) {
        $total_weight += $ranges[$role][2];
      }
    }
    if ($total_weight <= 0) {
      throw new \LogicException('No room-role capacity remains.');
    }

    $digest = hash('sha256', sprintf('%s|%s|%d|%d', self::BASIS, $profile_id, $seed, $step));
    $bucket = ((int) hexdec(substr($digest, 0, 12))) % $total_weight;
    foreach (self::ROLES as $role) {
      if ($counts[$role] >= $ranges[$role][1]) {
        continue;
      }
      $weight = $ranges[$role][2];
      if ($bucket < $weight) {
        return $role;
      }
      $bucket -= $weight;
    }
    throw new \LogicException('Weighted room-role selection failed.');
  }

  /**
   * Build entry-first, goal-last sequence with a deterministic middle order.
   *
   * @param array<string, int> $counts
   *
   * @return array<int, string>
   */
  private function buildSequence(string $profile_id, int $seed, array $counts): array {
    $middle_counts = $counts;
    $middle_counts[self::ROLE_ENTRY]--;
    $middle_counts[self::ROLE_GOAL]--;

    $reserve_boss = 0;
    if ($middle_counts[self::ROLE_BOSS] > 0) {
      $middle_counts[self::ROLE_BOSS]--;
      $reserve_boss = 1;
    }

    $tokens = [];
    $ordinal = 0;
    foreach (self::ROLES as $role) {
      for ($i = 0; $i < $middle_counts[$role]; $i++) {
        $tokens[] = [
          'role' => $role,
          'ordinal' => $ordinal,
          'sort_key' => hash('sha256', sprintf(
            '%s|order|%s|%d|%d|%s',
            self::BASIS,
            $profile_id,
            $seed,
            $ordinal,
            $role
          )),
        ];
        $ordinal++;
      }
    }

    usort($tokens, static function (array $a, array $b): int {
      $comparison = $a['sort_key'] <=> $b['sort_key'];
      return $comparison !== 0 ? $comparison : $a['ordinal'] <=> $b['ordinal'];
    });

    $sequence = [self::ROLE_ENTRY];
    foreach ($tokens as $token) {
      $sequence[] = $token['role'];
    }
    if ($reserve_boss === 1) {
      $sequence[] = self::ROLE_BOSS;
    }
    $sequence[] = self::ROLE_GOAL;

    return $sequence;
  }

}
