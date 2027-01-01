<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Code-owned site/dungeon generation profiles.
 *
 * All profiles currently use the executable generic site pipeline. They remain
 * untested until each profile is signed off independently.
 */
final class SiteGenerationProfileRegistry {

  /**
   * @return array<string, array<string, mixed>>
   */
  public static function profiles(): array {
    $profiles = [];
    foreach (DistrictProfileRegistry::profiles() as $profile_id => $profile) {
      $profile['implementation_status'] = 'untested';
      $profile['generator'] = CanonicalDungeonLayoutPlanService::class . '::generateDungeonLayoutPlan';
      $profiles[$profile_id] = $profile;
    }
    return $profiles;
  }

}
