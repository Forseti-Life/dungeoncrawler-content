<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Actor-authority population for one generated campaign district.
 */
interface DistrictPopulationInterface {

  /**
   * Persist the planned population and seeded target, or throw.
   *
   * $request contains campaign_id, world_id, level_id, district_h3, seed,
   * party_level and population_rule. $proposal is the district layout, with
   * its profile, cells, protected cells and obstacles. Implementations must
   * exclude protected, blocked and occupied cells. The runtime district and
   * all actor placements must already have authoritative H3 mappings.
   * Implementations must be idempotent on retry.
   */
  public function populate(array $request, string $runtime_district_id, array $proposal): void;

}

class_alias(DistrictPopulationInterface::class, __NAMESPACE__ . '\ForestCavePopulationInterface', FALSE);
