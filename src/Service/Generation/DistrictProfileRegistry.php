<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Canonical registry of district generation profiles.
 *
 * One first-class profile exists per canonical generation theme. Dungeon type
 * and layout algorithm are derived fields; legacy vocabulary constants and
 * resolver maps project their values from this registry.
 */
final class DistrictProfileRegistry {

  public const ALGORITHM_MINIMUM_HEX_GAP = 'minimum_hex_gap_v2';
  public const ALGORITHM_CITY_CENTER_CLUSTER = 'city_center_cluster_v1';

  public const DUNGEON_TYPE_GENERIC = 'generic';
  public const DUNGEON_TYPE_CITY = 'city';
  public const DUNGEON_TYPE_CAVERN = 'cavern';
  public const DUNGEON_TYPE_FORTRESS = 'fortress';
  public const DUNGEON_TYPE_UNDERWORLD = 'underworld';
  public const DUNGEON_TYPE_RUINS = 'ruins';
  public const DUNGEON_TYPE_OUTPOST = 'outpost';

  /**
   * Canonical district profile IDs, in generation-theme order.
   */
  public const PROFILE_IDS = [
    'dungeon',
    'cave',
    'underground',
    'crypt',
    'underdark',
    'demonic',
    'ruins',
    'mine',
    'sewer',
    'city',
    'fortress',
    'outpost',
    'forest',
  ];

  /**
   * Profiles with an executable generation path.
   *
   * Declared profiles remain visible as planned options, but only implemented
   * profiles may be selected by generation controls.
   */
  public const IMPLEMENTATION_STATUS = [
    'dungeon' => 'planned',
    'cave' => 'implemented',
    'underground' => 'planned',
    'crypt' => 'planned',
    'underdark' => 'planned',
    'demonic' => 'planned',
    'ruins' => 'planned',
    'mine' => 'planned',
    'sewer' => 'planned',
    'city' => 'planned',
    'fortress' => 'planned',
    'outpost' => 'planned',
    'forest' => 'implemented',
  ];

  public const DOWNWARD_OPENING_PROBABILITY_BY_PROFILE = [
    'dungeon' => 0,
    'cave' => 5,
    'underground' => 0,
    'crypt' => 0,
    'underdark' => 0,
    'demonic' => 0,
    'ruins' => 0,
    'mine' => 0,
    'sewer' => 0,
    'city' => 0,
    'fortress' => 0,
    'outpost' => 0,
    'forest' => 20,
  ];

  public const TRANSITION_PATH_MIN_LENGTH = 5;

  public const TRANSITION_PATH_MAX_LENGTH = 20;

  public static function downwardOpeningProbability(string $profile): int {
    $profile = self::canonicalize($profile);
    return self::DOWNWARD_OPENING_PROBABILITY_BY_PROFILE[$profile];
  }

  public static function profileForLevel(int $level): string {
    return $level === 0 ? 'forest' : 'cave';
  }

  /**
   * Non-canonical aliases accepted during profile resolution.
   */
  public const ALIASES = [
    'urban' => 'city',
    'metropolis' => 'city',
    'settlement' => 'city',
  ];

  /**
   * Derived dungeon type per canonical profile.
   */
  public const DUNGEON_TYPE_BY_PROFILE = [
    'dungeon' => self::DUNGEON_TYPE_GENERIC,
    'cave' => self::DUNGEON_TYPE_CAVERN,
    'underground' => self::DUNGEON_TYPE_CAVERN,
    'crypt' => self::DUNGEON_TYPE_UNDERWORLD,
    'underdark' => self::DUNGEON_TYPE_UNDERWORLD,
    'demonic' => self::DUNGEON_TYPE_UNDERWORLD,
    'ruins' => self::DUNGEON_TYPE_RUINS,
    'mine' => self::DUNGEON_TYPE_CAVERN,
    'sewer' => self::DUNGEON_TYPE_UNDERWORLD,
    'city' => self::DUNGEON_TYPE_CITY,
    'fortress' => self::DUNGEON_TYPE_FORTRESS,
    'outpost' => self::DUNGEON_TYPE_OUTPOST,
    'forest' => self::DUNGEON_TYPE_GENERIC,
  ];

  /**
   * Derived layout algorithm per dungeon type.
   */
  public const LAYOUT_ALGORITHM_BY_DUNGEON_TYPE = [
    self::DUNGEON_TYPE_GENERIC => self::ALGORITHM_MINIMUM_HEX_GAP,
    self::DUNGEON_TYPE_CITY => self::ALGORITHM_CITY_CENTER_CLUSTER,
    self::DUNGEON_TYPE_CAVERN => self::ALGORITHM_MINIMUM_HEX_GAP,
    self::DUNGEON_TYPE_FORTRESS => self::ALGORITHM_MINIMUM_HEX_GAP,
    self::DUNGEON_TYPE_UNDERWORLD => self::ALGORITHM_MINIMUM_HEX_GAP,
    self::DUNGEON_TYPE_RUINS => self::ALGORITHM_MINIMUM_HEX_GAP,
    self::DUNGEON_TYPE_OUTPOST => self::ALGORITHM_MINIMUM_HEX_GAP,
  ];

  /**
   * Legacy runtime terrain choices per profile.
   */
  public const TERRAIN_OPTIONS_BY_PROFILE = [
    'dungeon' => ['stone_floor', 'cobblestone', 'flagstone'],
    'cave' => ['dirt', 'stone_rough', 'gravel'],
    'underground' => ['dirt', 'stone_rough', 'mud'],
    'crypt' => ['stone_floor', 'flagstone', 'marble'],
    'underdark' => ['stone_rough', 'crystal', 'fungal'],
    'demonic' => ['obsidian', 'lava_rock', 'sulfur'],
    'ruins' => ['stone_rough', 'cobblestone', 'rubble', 'overgrown'],
    'mine' => ['stone_rough', 'gravel', 'ore_deposits'],
    'sewer' => ['mud', 'water_shallow', 'slime'],
    'city' => ['stone_floor'],
    'fortress' => ['stone_floor'],
    'outpost' => ['stone_floor'],
    'forest' => ['grass', 'dirt'],
  ];

  /**
   * Legacy theme-to-dungeon-type map, preserved in historical key order.
   */
  public const DUNGEON_TYPE_BY_THEME = [
    'urban' => self::DUNGEON_TYPE_CITY,
    'city' => self::DUNGEON_TYPE_CITY,
    'metropolis' => self::DUNGEON_TYPE_CITY,
    'settlement' => self::DUNGEON_TYPE_CITY,
    'cave' => self::DUNGEON_TYPE_CAVERN,
    'underground' => self::DUNGEON_TYPE_CAVERN,
    'crypt' => self::DUNGEON_TYPE_UNDERWORLD,
    'underdark' => self::DUNGEON_TYPE_UNDERWORLD,
    'demonic' => self::DUNGEON_TYPE_UNDERWORLD,
    'ruins' => self::DUNGEON_TYPE_RUINS,
    'fortress' => self::DUNGEON_TYPE_FORTRESS,
    'outpost' => self::DUNGEON_TYPE_OUTPOST,
    'mine' => self::DUNGEON_TYPE_CAVERN,
    'sewer' => self::DUNGEON_TYPE_UNDERWORLD,
    'forest' => self::DUNGEON_TYPE_GENERIC,
    'dungeon' => self::DUNGEON_TYPE_GENERIC,
  ];

  public const PROFILE_METADATA_REQUIRED_FIELDS = [
    'tags',
    'provenance',
    'catalog_version',
  ];

  public const PROFILE_METADATA_DEFAULTS = [
    'world_id' => 'Forseti',
    'level_id' => 0,
  ];

  public const CATALOG_VERSION_PATTERN = '/^[a-f0-9]{64}$/D';
  public const WORLD_ID_PATTERN = '/^\S(?:.*\S)?$/D';

  /**
   * Return canonical profile IDs.
   *
   * @return array<int, string>
   */
  public static function profileIds(): array {
    return self::PROFILE_IDS;
  }

  /**
   * Return all profile contracts keyed by canonical profile ID.
   *
   * @return array<string, array<string, mixed>>
   */
  public static function profiles(): array {
    $profiles = [];
    foreach (self::PROFILE_IDS as $profile_id) {
      $profiles[$profile_id] = self::buildProfile($profile_id);
    }
    return $profiles;
  }

  /**
   * Whether an identifier is a canonical profile ID or alias.
   */
  public static function has(string $identifier): bool {
    $normalized = self::normalizeIdentifier($identifier);
    return isset(self::DUNGEON_TYPE_BY_PROFILE[$normalized])
      || isset(self::ALIASES[$normalized]);
  }

  /**
   * Resolve an identifier to its canonical profile ID.
   */
  public static function canonicalize(string $identifier): string {
    $normalized = self::normalizeIdentifier($identifier);
    if (isset(self::DUNGEON_TYPE_BY_PROFILE[$normalized])) {
      return $normalized;
    }
    if (isset(self::ALIASES[$normalized])) {
      return self::ALIASES[$normalized];
    }
    throw new \InvalidArgumentException(sprintf(
      "Unknown district profile '%s'; allowed values: %s",
      $normalized,
      implode(', ', self::PROFILE_IDS)
    ));
  }

  /**
   * Resolve a canonical profile ID or alias to its profile contract.
   *
   * @return array<string, mixed>
   */
  public static function resolve(string $identifier): array {
    return self::buildProfile(self::canonicalize($identifier));
  }

  /**
   * Return one profile contract directly by canonical profile ID.
   *
   * @return array<string, mixed>
   */
  public static function getProfile(string $profile_id): array {
    return self::resolve($profile_id);
  }

  /**
   * Return aliases that resolve to a canonical profile ID.
   *
   * @return array<int, string>
   */
  public static function aliasesFor(string $profile_id): array {
    $canonical = self::canonicalize($profile_id);
    $aliases = [];
    foreach (self::ALIASES as $alias => $target) {
      if ($target === $canonical) {
        $aliases[] = $alias;
      }
    }
    return $aliases;
  }

  /**
   * Resolve a theme key (canonical or alias) to a profile, or NULL.
   *
   * @return array<string, mixed>|null
   */
  public static function profileForTheme(string $theme): ?array {
    $normalized = self::normalizeIdentifier($theme);
    if ($normalized === '' || !self::has($normalized)) {
      return NULL;
    }
    return self::resolve($normalized);
  }

  /**
   * Return runtime terrain choices for a profile identifier.
   *
   * @return array<int, string>
   */
  public static function terrainOptionsForProfile(string $identifier): array {
    $canonical = self::canonicalize($identifier);
    return self::TERRAIN_OPTIONS_BY_PROFILE[$canonical] ?? ['stone_floor'];
  }

  /**
   * Return distinct allowed layout algorithms.
   *
   * @return array<int, string>
   */
  public static function allowedLayoutAlgorithms(): array {
    return array_values(array_unique(array_values(self::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE)));
  }

  /**
   * Validate generation-profile metadata in PHP.
   *
   * The aggregate schema intentionally keeps metadata permissive; this method
   * enforces the known metadata fields documented by the schema contract.
   */
  public static function validateProfileMetadata(array $metadata): void {
    foreach (self::PROFILE_METADATA_REQUIRED_FIELDS as $field) {
      if (!array_key_exists($field, $metadata)) {
        throw new \InvalidArgumentException(sprintf(
          "metadata.%s is required.",
          $field
        ));
      }
    }

    $tags = $metadata['tags'];
    if (!is_array($tags)) {
      throw new \InvalidArgumentException('metadata.tags must be an array of strings.');
    }
    if (count($tags) > 50) {
      throw new \InvalidArgumentException('metadata.tags must contain at most 50 items.');
    }
    $seen = [];
    foreach ($tags as $tag) {
      if (!is_string($tag)) {
        throw new \InvalidArgumentException('metadata.tags must be an array of strings.');
      }
      if (isset($seen[$tag])) {
        throw new \InvalidArgumentException('metadata.tags items must be unique.');
      }
      $seen[$tag] = TRUE;
    }

    if (!is_array($metadata['provenance'])) {
      throw new \InvalidArgumentException('metadata.provenance must be an object.');
    }

    $catalog_version = $metadata['catalog_version'];
    if (!is_string($catalog_version) || !preg_match(self::CATALOG_VERSION_PATTERN, $catalog_version)) {
      throw new \InvalidArgumentException('metadata.catalog_version must be a 64-character lowercase hexadecimal string.');
    }

    if (array_key_exists('map_context_id', $metadata) && !is_string($metadata['map_context_id'])) {
      throw new \InvalidArgumentException('metadata.map_context_id must be a string.');
    }

    if (array_key_exists('world_id', $metadata)) {
      $world_id = $metadata['world_id'];
      if (!is_string($world_id) || !preg_match(self::WORLD_ID_PATTERN, $world_id)) {
        throw new \InvalidArgumentException('metadata.world_id must be a non-empty string without leading or trailing whitespace.');
      }
    }

    $level_id = self::PROFILE_METADATA_DEFAULTS['level_id'];
    if (array_key_exists('level_id', $metadata)) {
      if (!is_int($metadata['level_id'])) {
        throw new \InvalidArgumentException('metadata.level_id must be an integer.');
      }
      $level_id = $metadata['level_id'];
    }

    if (array_key_exists('ceiling_height_ft', $metadata)) {
      $ceiling_height_ft = $metadata['ceiling_height_ft'];
      if (!is_int($ceiling_height_ft) || $ceiling_height_ft < 1) {
        throw new \InvalidArgumentException('metadata.ceiling_height_ft must be a positive integer.');
      }
      if ($level_id === 0 && $ceiling_height_ft < 2) {
        throw new \InvalidArgumentException('metadata.ceiling_height_ft must be at least 2 for level 0.');
      }
      if ($level_id !== 0 && $ceiling_height_ft > 20) {
        throw new \InvalidArgumentException('metadata.ceiling_height_ft must be at most 20 for nonzero levels.');
      }
      if ($level_id > 0 && $ceiling_height_ft < 2) {
        throw new \InvalidArgumentException('metadata.ceiling_height_ft must be at least 2 for positive levels.');
      }
    }

    if (array_key_exists('h3_origin', $metadata)) {
      self::validateH3Origin($metadata['h3_origin']);
    }
  }

  /**
   * Apply metadata defaults and validate the resulting generation metadata.
   *
   * @return array<string, mixed>
   */
  public static function normalizeProfileMetadata(array $metadata): array {
    $level_id = array_key_exists('level_id', $metadata) ? $metadata['level_id'] : self::PROFILE_METADATA_DEFAULTS['level_id'];
    $defaults = [
      'world_id' => self::PROFILE_METADATA_DEFAULTS['world_id'],
      'level_id' => self::PROFILE_METADATA_DEFAULTS['level_id'],
      'ceiling_height_ft' => $level_id === 0 ? 1000 : 15,
    ];
    $normalized = array_merge($defaults, $metadata);
    self::validateProfileMetadata($normalized);
    return $normalized;
  }

  /**
   * Build one profile contract.
   *
   * @return array<string, mixed>
   */
  private static function buildProfile(string $profile_id): array {
    $dungeon_type = self::DUNGEON_TYPE_BY_PROFILE[$profile_id];
    return [
      'profile_id' => $profile_id,
      'canonical_theme' => $profile_id,
      'dungeon_type' => $dungeon_type,
      'layout_algorithm' => self::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE[$dungeon_type],
      'aliases' => self::aliasesFor($profile_id),
      'terrain_options' => self::TERRAIN_OPTIONS_BY_PROFILE[$profile_id] ?? ['stone_floor'],
      'implementation_status' => self::IMPLEMENTATION_STATUS[$profile_id],
    ];
  }

  /**
   * Normalize a profile/theme identifier.
   */
  private static function normalizeIdentifier(string $identifier): string {
    return strtolower(trim($identifier));
  }

  /**
   * Validate an h3_origin object.
   */
  private static function validateH3Origin(mixed $origin): void {
    if (!is_array($origin) || array_is_list($origin)) {
      throw new \InvalidArgumentException('metadata.h3_origin must be an object with latitude and longitude.');
    }
    foreach (array_keys($origin) as $key) {
      if (!in_array($key, ['latitude', 'longitude'], TRUE)) {
        throw new \InvalidArgumentException(sprintf("metadata.h3_origin contains unsupported property '%s'.", $key));
      }
    }
    foreach (['latitude', 'longitude'] as $coordinate) {
      if (!array_key_exists($coordinate, $origin)) {
        throw new \InvalidArgumentException(sprintf('metadata.h3_origin.%s is required.', $coordinate));
      }
      $value = $origin[$coordinate];
      if ((!is_int($value) && !is_float($value)) || is_bool($value)) {
        throw new \InvalidArgumentException(sprintf('metadata.h3_origin.%s must be a number.', $coordinate));
      }
    }
    if ($origin['latitude'] < -90 || $origin['latitude'] > 90) {
      throw new \InvalidArgumentException('metadata.h3_origin.latitude must be between -90 and 90.');
    }
    if ($origin['longitude'] < -180 || $origin['longitude'] > 180) {
      throw new \InvalidArgumentException('metadata.h3_origin.longitude must be between -180 and 180.');
    }
  }

}
