<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Geometry;

use Drupal\dungeoncrawler_content\Geometry\PlacementRules;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class PlacementRulesTest extends UnitTestCase {

  public function testRuntimeObstacleUsesCampaignDefinition(): void {
    $obstacle = [
      'instance_id' => 'door-1',
      'position' => ['q' => 2, 'r' => 3],
      'orientation' => 0,
      'campaign_definition' => [
        'movable' => FALSE,
        'movement' => ['blocks_movement' => TRUE],
        'category' => 'door',
      ],
    ];
    $this->assertSame(
      [['q' => 2, 'r' => 3]],
      PlacementRules::runtimeObstacleHexes($obstacle)['hexes']
    );
    $this->assertSame(['2:3'], array_keys(PlacementRules::movementBlockedHexes([$obstacle])));
  }

}
