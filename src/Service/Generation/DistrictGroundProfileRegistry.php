<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Code-owned district-ground generation profiles.
 */
final class DistrictGroundProfileRegistry {

  /**
   * @return array<string, array<string, mixed>>
   */
  public static function profiles(): array {
    return [
      'forest' => [
        'profile_id' => 'forest',
        'implementation_status' => 'tested',
        'level_rule' => 'level_0',
        'planner' => ForestCaveDistrictPlanner::class . '::plan',
      ],
      'cave' => [
        'profile_id' => 'cave',
        'implementation_status' => 'tested',
        'level_rule' => 'nonzero_level',
        'planner' => ForestCaveDistrictPlanner::class . '::plan',
      ],
    ];
  }

  public static function profileForLevel(int $level_id): string {
    return $level_id === 0 ? 'forest' : 'cave';
  }

}
