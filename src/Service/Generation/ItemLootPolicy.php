<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-030 district/dungeon/room item loot policy.
 *
 * Maps a canonical district profile, dungeon decision receipt, room role, and
 * party level to an item count, rarity, category, and item-level policy. This
 * layer never generates items, rolls outcomes, touches storage, places loot,
 * renders UI, or persists anything.
 */
final class ItemLootPolicy {

  public const SCHEMA_VERSION = 'item-loot-policy-v1';
  public const BASIS = 'item_loot_policy_v1';

  public const MIN_PARTY_LEVEL = 1;
  public const MAX_PARTY_LEVEL = 20;
  public const MIN_ITEM_LEVEL = 0;
  public const MAX_ITEM_LEVEL = 25;
  public const ITEM_LEVEL_WINDOW = 2;

  /**
   * Canonical item types excluded from all room loot policies.
   */
  public const ALWAYS_EXCLUDED_ITEM_TYPES = [
    'quest_item',
    'vehicle',
  ];

  /**
   * Base minimum/maximum item counts per room role: [min, max].
   */
  private const ROLE_ITEM_COUNTS = [
    RoomRoleAllocator::ROLE_ENTRY => [0, 1],
    RoomRoleAllocator::ROLE_CONNECTOR => [0, 1],
    RoomRoleAllocator::ROLE_UTILITY => [0, 2],
    RoomRoleAllocator::ROLE_SERVICE => [0, 2],
    RoomRoleAllocator::ROLE_GOAL => [1, 2],
    RoomRoleAllocator::ROLE_LOOT => [2, 4],
    RoomRoleAllocator::ROLE_BOSS => [2, 4],
  ];

  /**
   * Base maximum rarity rank per room role, indexed into ITEM_RARITIES.
   */
  private const ROLE_RARITY_BASE_RANK = [
    RoomRoleAllocator::ROLE_ENTRY => 0,
    RoomRoleAllocator::ROLE_CONNECTOR => 0,
    RoomRoleAllocator::ROLE_UTILITY => 1,
    RoomRoleAllocator::ROLE_SERVICE => 1,
    RoomRoleAllocator::ROLE_GOAL => 2,
    RoomRoleAllocator::ROLE_LOOT => 2,
    RoomRoleAllocator::ROLE_BOSS => 3,
  ];

  /**
   * Profile rarity bias added to the role rarity rank ceiling.
   */
  private const PROFILE_RARITY_BIAS = [
    'dungeon' => 0,
    'cave' => 0,
    'underground' => 0,
    'crypt' => 1,
    'underdark' => 1,
    'demonic' => 1,
    'ruins' => 1,
    'mine' => 0,
    'sewer' => 0,
    'city' => 0,
    'fortress' => 0,
    'outpost' => 0,
    'forest' => 0,
  ];

  /**
   * Party-level rarity rank caps: [max party level, max rarity rank].
   */
  private const PARTY_LEVEL_RARITY_CAPS = [
    [2, 1],
    [6, 2],
    [12, 3],
    [20, 4],
  ];

  /**
   * Relative integer rarity weights by distance below the rarity ceiling.
   */
  private const RARITY_WEIGHT_BY_DISTANCE = [
    0 => 1,
    1 => 4,
    2 => 12,
    3 => 30,
    4 => 60,
  ];

  /**
   * Per-profile item-type weights using canonical item type identifiers.
   */
  private const PROFILE_CATEGORY_WEIGHTS = [
    'dungeon' => [
      'weapon' => 3,
      'armor' => 3,
      'shield' => 2,
      'consumable' => 4,
      'potion' => 2,
      'scroll' => 2,
      'worn_item' => 3,
      'held_item' => 2,
      'material' => 2,
      'adventuring_gear' => 4,
      'relic' => 2,
      'magic_item' => 2,
    ],
    'cave' => [
      'weapon' => 1,
      'armor' => 1,
      'shield' => 1,
      'consumable' => 3,
      'potion' => 2,
      'material' => 5,
      'adventuring_gear' => 4,
      'worn_item' => 1,
      'collectible_item' => 2,
      'magic_item' => 1,
    ],
    'underground' => [
      'weapon' => 2,
      'armor' => 2,
      'shield' => 2,
      'consumable' => 3,
      'potion' => 2,
      'material' => 4,
      'adventuring_gear' => 4,
      'held_item' => 2,
      'worn_item' => 2,
    ],
    'crypt' => [
      'weapon' => 2,
      'armor' => 2,
      'consumable' => 2,
      'potion' => 2,
      'scroll' => 3,
      'talisman' => 3,
      'worn_item' => 3,
      'relic' => 4,
      'magic_item' => 3,
      'collectible_item' => 2,
    ],
    'underdark' => [
      'weapon' => 3,
      'armor' => 2,
      'shield' => 2,
      'consumable' => 2,
      'potion' => 3,
      'scroll' => 2,
      'wand' => 2,
      'talisman' => 2,
      'worn_item' => 2,
      'material' => 2,
      'relic' => 3,
      'magic_item' => 4,
    ],
    'demonic' => [
      'weapon' => 4,
      'armor' => 2,
      'shield' => 2,
      'consumable' => 2,
      'scroll' => 2,
      'wand' => 2,
      'talisman' => 3,
      'relic' => 3,
      'artifact' => 2,
      'magic_item' => 4,
    ],
    'ruins' => [
      'weapon' => 2,
      'armor' => 2,
      'shield' => 2,
      'consumable' => 2,
      'scroll' => 2,
      'worn_item' => 3,
      'held_item' => 2,
      'material' => 3,
      'adventuring_gear' => 2,
      'relic' => 4,
      'collectible_item' => 3,
      'magic_item' => 2,
    ],
    'mine' => [
      'weapon' => 2,
      'armor' => 2,
      'shield' => 1,
      'consumable' => 2,
      'material' => 5,
      'adventuring_gear' => 4,
      'held_item' => 2,
    ],
    'sewer' => [
      'weapon' => 1,
      'armor' => 1,
      'consumable' => 3,
      'potion' => 2,
      'material' => 3,
      'adventuring_gear' => 4,
      'worn_item' => 1,
      'held_item' => 1,
    ],
    'city' => [
      'weapon' => 2,
      'armor' => 2,
      'shield' => 1,
      'consumable' => 3,
      'potion' => 2,
      'scroll' => 2,
      'worn_item' => 3,
      'held_item' => 3,
      'adventuring_gear' => 4,
      'material' => 1,
      'collectible_item' => 2,
    ],
    'fortress' => [
      'weapon' => 4,
      'armor' => 4,
      'shield' => 3,
      'consumable' => 3,
      'potion' => 2,
      'worn_item' => 1,
      'talisman' => 1,
      'adventuring_gear' => 2,
    ],
    'outpost' => [
      'weapon' => 3,
      'armor' => 3,
      'shield' => 2,
      'consumable' => 4,
      'potion' => 2,
      'held_item' => 2,
      'material' => 2,
      'adventuring_gear' => 4,
    ],
    'forest' => [
      'weapon' => 1,
      'armor' => 1,
      'consumable' => 4,
      'potion' => 3,
      'material' => 4,
      'adventuring_gear' => 4,
      'worn_item' => 2,
      'talisman' => 1,
      'collectible_item' => 2,
    ],
  ];

  /**
   * Per-role category weight multipliers applied to profile weights.
   */
  private const ROLE_CATEGORY_MULTIPLIERS = [
    RoomRoleAllocator::ROLE_ENTRY => [
      'consumable' => 2,
      'adventuring_gear' => 2,
      'material' => 2,
      'held_item' => 2,
    ],
    RoomRoleAllocator::ROLE_CONNECTOR => [
      'consumable' => 2,
      'adventuring_gear' => 2,
      'material' => 2,
    ],
    RoomRoleAllocator::ROLE_UTILITY => [
      'consumable' => 2,
      'potion' => 2,
      'material' => 2,
      'adventuring_gear' => 2,
      'held_item' => 2,
    ],
    RoomRoleAllocator::ROLE_SERVICE => [
      'consumable' => 2,
      'potion' => 2,
      'worn_item' => 2,
      'adventuring_gear' => 2,
      'material' => 2,
    ],
    RoomRoleAllocator::ROLE_GOAL => [
      'scroll' => 2,
      'talisman' => 2,
      'worn_item' => 2,
      'held_item' => 2,
      'relic' => 2,
      'magic_item' => 2,
      'collectible_item' => 2,
    ],
    RoomRoleAllocator::ROLE_LOOT => [
      'scroll' => 2,
      'talisman' => 2,
      'worn_item' => 2,
      'held_item' => 2,
      'relic' => 3,
      'magic_item' => 3,
      'collectible_item' => 3,
    ],
    RoomRoleAllocator::ROLE_BOSS => [
      'weapon' => 2,
      'armor' => 2,
      'shield' => 2,
      'wand' => 2,
      'talisman' => 2,
      'worn_item' => 2,
      'relic' => 3,
      'artifact' => 3,
      'magic_item' => 3,
    ],
  ];

  /**
   * Resolve item count, rarity, category, and item-level policy for a room.
   *
   * Input contract:
   * - profile_id|theme|profile: canonical profile ID or registry alias.
   * - decision_receipt|dungeon_decision|decision: DG-020 receipt array or
   *   decision string (required, optional, or none).
   * - room_role|role: DG-021 canonical room role.
   * - party_level: integer 1..20.
   *
   * @param array<string, mixed> $input
   *   Policy inputs documented above.
   *
   * @return array<string, mixed>
   *   Pure policy receipt with item count, item level, rarity, and category
   *   policy plus evidence. Weights are relative integers, not random rolls.
   */
  public function evaluate(array $input): array {
    [$profile_id, $profile, $requested_profile] = $this->resolveProfile($input);
    $decision = $this->resolveDecisionReceipt($input, $profile_id);
    $room_role = $this->resolveRoomRole($input);
    $party_level = $this->resolvePartyLevel($input);

    [$count_min, $count_max] = $this->resolveItemCounts($room_role, $decision);
    $rarity_cap_rank = $this->resolveRarityCapRank($profile_id, $room_role, $party_level, $decision);
    $allowed_rarities = array_slice(GenerationVocabulary::ITEM_RARITIES, 0, $rarity_cap_rank + 1);
    $max_rarity = $allowed_rarities[count($allowed_rarities) - 1];
    $rarity_weights = $this->buildRarityWeights($rarity_cap_rank);
    $category_weights = $this->buildCategoryWeights($profile_id, $room_role);

    $item_level_min = max(self::MIN_ITEM_LEVEL, $party_level - self::ITEM_LEVEL_WINDOW);
    $item_level_max = min(self::MAX_ITEM_LEVEL, $party_level + self::ITEM_LEVEL_WINDOW);

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'profile_id' => $profile_id,
      'dungeon_type' => (string) $profile['dungeon_type'],
      'layout_algorithm' => (string) $profile['layout_algorithm'],
      'decision' => $decision,
      'decision_schema_version' => DungeonRequiredDecisionPolicy::SCHEMA_VERSION,
      'room_role' => $room_role,
      'party_level' => $party_level,
      'item_count' => [
        'min' => $count_min,
        'max' => $count_max,
      ],
      'item_level' => [
        'min' => $item_level_min,
        'max' => $item_level_max,
      ],
      'rarity_policy' => [
        'max_rarity' => $max_rarity,
        'allowed' => $allowed_rarities,
        'weights' => $rarity_weights,
      ],
      'category_policy' => [
        'allowed_types' => array_keys($category_weights),
        'weights' => $category_weights,
        'excluded_types' => self::ALWAYS_EXCLUDED_ITEM_TYPES,
      ],
      'evidence' => [
        'profile_id' => $profile_id,
        'requested_profile' => $requested_profile,
        'canonical_theme' => (string) $profile['canonical_theme'],
        'dungeon_type' => (string) $profile['dungeon_type'],
        'layout_algorithm' => (string) $profile['layout_algorithm'],
        'decision' => $decision,
        'decision_source' => 'dungeon_required_decision_policy_receipt',
        'room_role' => $room_role,
        'party_level' => $party_level,
        'rarity_cap_rank' => $rarity_cap_rank,
        'rarity_cap' => $max_rarity,
        'profile_rarity_bias' => self::PROFILE_RARITY_BIAS[$profile_id],
        'item_level_window' => self::ITEM_LEVEL_WINDOW,
        'always_excluded_item_types' => self::ALWAYS_EXCLUDED_ITEM_TYPES,
        'model_prompt_used' => FALSE,
        'mutation_performed' => FALSE,
      ],
    ];
  }

  /**
   * Resolve profile input and canonical profile contract.
   *
   * @return array{0: string, 1: array<string, mixed>, 2: string}
   */
  private function resolveProfile(array $input): array {
    $raw = $input['profile_id'] ?? $input['theme'] ?? $input['profile'] ?? NULL;
    if (is_array($raw)) {
      $raw = $raw['profile_id'] ?? $raw['canonical_theme'] ?? $raw['theme'] ?? NULL;
    }
    if (!is_string($raw) || trim($raw) === '') {
      throw new \InvalidArgumentException('ItemLootPolicy requires a non-empty profile_id, theme, or profile.');
    }
    $requested = trim($raw);
    $profile = DistrictProfileRegistry::resolve($requested);
    return [(string) $profile['profile_id'], $profile, $requested];
  }

  /**
   * Validate the DG-020 decision receipt against the requested profile.
   */
  private function resolveDecisionReceipt(array $input, string $profile_id): string {
    $raw = NULL;
    foreach (['decision_receipt', 'dungeon_decision', 'decision'] as $key) {
      if (array_key_exists($key, $input) && $input[$key] !== NULL) {
        $raw = $input[$key];
        break;
      }
    }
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
      throw new \InvalidArgumentException('Cannot resolve item loot policy when decision_receipt.decision is none.');
    }

    return $decision;
  }

  /**
   * Validate and normalize room_role.
   */
  private function resolveRoomRole(array $input): string {
    $raw = $input['room_role'] ?? $input['role'] ?? NULL;
    if (!is_string($raw) || trim($raw) === '') {
      throw new \InvalidArgumentException('room_role is required.');
    }
    $role = strtolower(trim($raw));
    if (!in_array($role, RoomRoleAllocator::ROLES, TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        'room_role must be one of: %s.',
        implode(', ', RoomRoleAllocator::ROLES)
      ));
    }
    return $role;
  }

  /**
   * Validate and normalize party_level.
   */
  private function resolvePartyLevel(array $input): int {
    if (!array_key_exists('party_level', $input)) {
      throw new \InvalidArgumentException('party_level is required.');
    }
    $value = $input['party_level'];
    if (is_string($value) && preg_match('/^\d+$/D', trim($value)) === 1) {
      $value = (int) trim($value);
    }
    if (!is_int($value) || $value < self::MIN_PARTY_LEVEL || $value > self::MAX_PARTY_LEVEL) {
      throw new \InvalidArgumentException(sprintf(
        'party_level must be an integer between %d and %d.',
        self::MIN_PARTY_LEVEL,
        self::MAX_PARTY_LEVEL
      ));
    }
    return $value;
  }

  /**
   * Resolve item count bounds for the room role and dungeon decision.
   *
   * @return array{0: int, 1: int}
   */
  private function resolveItemCounts(string $room_role, string $decision): array {
    [$min, $max] = self::ROLE_ITEM_COUNTS[$room_role];
    if ($decision === DungeonRequiredDecisionPolicy::DECISION_OPTIONAL) {
      $min = max(0, $min - 1);
      $max = max($min, $max - 1);
    }
    return [$min, $max];
  }

  /**
   * Resolve the maximum rarity rank for profile, role, level, and decision.
   */
  private function resolveRarityCapRank(string $profile_id, string $room_role, int $party_level, string $decision): int {
    $party_cap = count(GenerationVocabulary::ITEM_RARITIES) - 1;
    foreach (self::PARTY_LEVEL_RARITY_CAPS as [$max_level, $cap]) {
      if ($party_level <= $max_level) {
        $party_cap = $cap;
        break;
      }
    }
    $rank = min(
      $party_cap,
      self::ROLE_RARITY_BASE_RANK[$room_role] + self::PROFILE_RARITY_BIAS[$profile_id]
    );
    if ($decision === DungeonRequiredDecisionPolicy::DECISION_OPTIONAL) {
      $rank = max(0, $rank - 1);
    }
    return $rank;
  }

  /**
   * Build deterministic relative rarity weights for the allowed rarities.
   *
   * @return array<string, int>
   */
  private function buildRarityWeights(int $rarity_cap_rank): array {
    $weights = [];
    for ($rank = 0; $rank <= $rarity_cap_rank; $rank++) {
      $rarity = GenerationVocabulary::ITEM_RARITIES[$rank];
      $weights[$rarity] = self::RARITY_WEIGHT_BY_DISTANCE[$rarity_cap_rank - $rank];
    }
    return $weights;
  }

  /**
   * Build deterministic category weights in canonical item type order.
   *
   * @return array<string, int>
   */
  private function buildCategoryWeights(string $profile_id, string $room_role): array {
    $profile_weights = self::PROFILE_CATEGORY_WEIGHTS[$profile_id];
    $multipliers = self::ROLE_CATEGORY_MULTIPLIERS[$room_role];
    $weights = [];
    foreach (GenerationVocabulary::ITEM_TYPES as $item_type) {
      if (in_array($item_type, self::ALWAYS_EXCLUDED_ITEM_TYPES, TRUE)) {
        continue;
      }
      $base = $profile_weights[$item_type] ?? 0;
      if ($base <= 0) {
        continue;
      }
      $weight = $base * ($multipliers[$item_type] ?? 1);
      if ($weight > 0) {
        $weights[$item_type] = $weight;
      }
    }
    if ($weights === []) {
      throw new \LogicException(sprintf(
        "No category policy weights resolved for profile '%s' and role '%s'.",
        $profile_id,
        $room_role
      ));
    }
    return $weights;
  }

}
