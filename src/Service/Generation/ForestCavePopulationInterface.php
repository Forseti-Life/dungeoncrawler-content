<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Actor-authority population for one generated campaign district.
 */
interface ForestCavePopulationInterface {

  /**
   * Persist the planned population and seeded target, or throw.
   *
   * $request contains campaign_id, world_id, level_id, district_h3, seed,
   * party_level and population_rule. $proposal is the complete
   * ForestCaveDistrictPlanner result; implementations must exclude its
   * protected_cells, obstacles and occupied cells. The runtime district and
   * all actor placements must already have authoritative H3 mappings.
   * Implementations must be idempotent on retry.
   */
  public function populate(array $request, string $runtime_district_id, array $proposal): void;

}
