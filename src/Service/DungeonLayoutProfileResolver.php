<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;

/**
 * Resolves dungeon type/layout profile contracts for generation context.
 *
 * Compatibility facade over DistrictProfileRegistry.
 */
class DungeonLayoutProfileResolver {

  public const PLACEMENT_ALGORITHM_VERSION = DistrictProfileRegistry::ALGORITHM_MINIMUM_HEX_GAP;
  public const CITY_PLACEMENT_ALGORITHM_VERSION = DistrictProfileRegistry::ALGORITHM_CITY_CENTER_CLUSTER;

  public const DUNGEON_TYPE_GENERIC = DistrictProfileRegistry::DUNGEON_TYPE_GENERIC;
  public const DUNGEON_TYPE_CITY = DistrictProfileRegistry::DUNGEON_TYPE_CITY;
  public const DUNGEON_TYPE_CAVERN = DistrictProfileRegistry::DUNGEON_TYPE_CAVERN;
  public const DUNGEON_TYPE_FORTRESS = DistrictProfileRegistry::DUNGEON_TYPE_FORTRESS;
  public const DUNGEON_TYPE_UNDERWORLD = DistrictProfileRegistry::DUNGEON_TYPE_UNDERWORLD;
  public const DUNGEON_TYPE_RUINS = DistrictProfileRegistry::DUNGEON_TYPE_RUINS;
  public const DUNGEON_TYPE_OUTPOST = DistrictProfileRegistry::DUNGEON_TYPE_OUTPOST;

  public const SUPPORTED_DUNGEON_TYPES = [
    self::DUNGEON_TYPE_GENERIC,
    self::DUNGEON_TYPE_CITY,
    self::DUNGEON_TYPE_CAVERN,
    self::DUNGEON_TYPE_FORTRESS,
    self::DUNGEON_TYPE_UNDERWORLD,
    self::DUNGEON_TYPE_RUINS,
    self::DUNGEON_TYPE_OUTPOST,
  ];

  public const DUNGEON_LAYOUT_ALGORITHM_BY_TYPE = DistrictProfileRegistry::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE;

  public const DUNGEON_TYPE_BY_THEME = DistrictProfileRegistry::DUNGEON_TYPE_BY_THEME;

  /**
   * Validate optional layout context keys.
   */
  public function validateContext(array $context): void {
    $dungeon_type = strtolower(trim((string) ($context['dungeon_type'] ?? '')));
    $layout_algorithm = trim((string) ($context['layout_algorithm'] ?? ''));
    $theme_key = strtolower(trim((string) ($context['theme'] ?? '')));

    if ($dungeon_type !== '' && !in_array($dungeon_type, self::SUPPORTED_DUNGEON_TYPES, TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        "dungeon_type '%s' is unsupported; allowed values: %s",
        $dungeon_type,
        implode(', ', self::SUPPORTED_DUNGEON_TYPES)
      ));
    }

    if ($dungeon_type === '' && $theme_key !== '' && !DistrictProfileRegistry::has($theme_key)) {
      throw new \InvalidArgumentException(sprintf(
        "theme '%s' is unsupported for dungeon-type resolution; allowed values: %s",
        $theme_key,
        implode(', ', array_keys(DistrictProfileRegistry::DUNGEON_TYPE_BY_THEME))
      ));
    }

    if ($layout_algorithm !== '' && !in_array($layout_algorithm, $this->allowedLayoutAlgorithms(), TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        "layout_algorithm '%s' is unsupported; allowed values: %s",
        $layout_algorithm,
        implode(', ', $this->allowedLayoutAlgorithms())
      ));
    }

    if ($dungeon_type !== '' && $layout_algorithm !== '') {
      $expected_layout_algorithm = $this->expectedLayoutAlgorithmForDungeonType($dungeon_type);
      if ($layout_algorithm !== $expected_layout_algorithm) {
        throw new \InvalidArgumentException(sprintf(
          "layout_algorithm '%s' is invalid for dungeon_type '%s'; required value: %s",
          $layout_algorithm,
          $dungeon_type,
          $expected_layout_algorithm
        ));
      }
    }
  }

  /**
   * Resolve one canonical dungeon type + layout algorithm profile.
   *
   * @return array{dungeon_type:string,layout_algorithm:string}
   *   Canonical profile for generation.
   */
  public function resolveProfile(array $context): array {
    $requested_dungeon_type = strtolower(trim((string) ($context['dungeon_type'] ?? '')));
    if ($requested_dungeon_type === '') {
      $theme_key = strtolower(trim((string) ($context['theme'] ?? '')));
      if ($theme_key === '') {
        $requested_dungeon_type = self::DUNGEON_TYPE_GENERIC;
      }
      elseif (!DistrictProfileRegistry::has($theme_key)) {
        throw new \InvalidArgumentException(sprintf(
          "theme '%s' is unsupported for dungeon-type resolution; allowed values: %s",
          $theme_key,
          implode(', ', array_keys(DistrictProfileRegistry::DUNGEON_TYPE_BY_THEME))
        ));
      }
      else {
        $profile = DistrictProfileRegistry::profileForTheme($theme_key);
        $requested_dungeon_type = $profile['dungeon_type'];
      }
    }
    if (!in_array($requested_dungeon_type, self::SUPPORTED_DUNGEON_TYPES, TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        "Unsupported dungeon_type '%s'. Allowed values: %s",
        $requested_dungeon_type,
        implode(', ', self::SUPPORTED_DUNGEON_TYPES)
      ));
    }

    $expected_layout_algorithm = $this->expectedLayoutAlgorithmForDungeonType($requested_dungeon_type);
    $layout_algorithm = trim((string) ($context['layout_algorithm'] ?? ''));
    if ($layout_algorithm === '') {
      $layout_algorithm = $expected_layout_algorithm;
    }
    if (!in_array($layout_algorithm, $this->allowedLayoutAlgorithms(), TRUE)) {
      throw new \InvalidArgumentException(sprintf(
        "Unsupported layout_algorithm '%s'. Allowed values: %s",
        $layout_algorithm,
        implode(', ', $this->allowedLayoutAlgorithms())
      ));
    }
    if ($layout_algorithm !== $expected_layout_algorithm) {
      throw new \InvalidArgumentException(sprintf(
        "layout_algorithm '%s' is invalid for dungeon_type '%s'; required value: %s",
        $layout_algorithm,
        $requested_dungeon_type,
        $expected_layout_algorithm
      ));
    }

    return [
      'dungeon_type' => $requested_dungeon_type,
      'layout_algorithm' => $layout_algorithm,
    ];
  }

  /**
   * Resolve the required algorithm for one dungeon type.
   */
  protected function expectedLayoutAlgorithmForDungeonType(string $dungeon_type): string {
    $layout_algorithm = DistrictProfileRegistry::LAYOUT_ALGORITHM_BY_DUNGEON_TYPE[$dungeon_type] ?? '';
    if ($layout_algorithm === '') {
      throw new \InvalidArgumentException(sprintf(
        "No layout_algorithm mapping defined for dungeon_type '%s'.",
        $dungeon_type
      ));
    }
    return $layout_algorithm;
  }

  /**
   * Return distinct allowed layout algorithm values.
   *
   * @return array<int, string>
   *   Allowed algorithms.
   */
  protected function allowedLayoutAlgorithms(): array {
    return DistrictProfileRegistry::allowedLayoutAlgorithms();
  }

}
