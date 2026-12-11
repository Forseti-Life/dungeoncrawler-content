<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AreaResolverService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class AreaResolverServiceCubeTest extends UnitTestCase {

  public function testFiveFootCubeSelectsOnlyTheOriginHex(): void {
    $resolver = new AreaResolverService(new HexUtilityService());
    $origin_h3 = '8e754e64992d6df';
    $other_h3 = H3SpatialHelper::h3CellAtOffset($origin_h3, 1, 0);
    $ids = $resolver->resolveCube(
      ['h3_index_res14' => $origin_h3],
      5,
      [
        ['id' => 1, 'position_h3' => $origin_h3],
        ['id' => 2, 'position_h3' => $other_h3],
      ]
    );

    $this->assertSame([1], $ids);
  }

  public function testDoubleCubeSelectsOriginAndDirectionalNeighbor(): void {
    $resolver = new AreaResolverService(new HexUtilityService());
    $origin_h3 = '8e754e64992d6df';
    $neighbor_h3 = H3SpatialHelper::h3GridDisk($origin_h3, 1)[1];
    $far_h3 = H3SpatialHelper::h3GridDisk($origin_h3, 2)[1];
    $ids = $resolver->resolveDoubleCube(
      ['h3_index_res14' => $origin_h3],
      'E',
      [
        ['id' => 1, 'position_h3' => $origin_h3],
        ['id' => 2, 'position_h3' => $neighbor_h3],
        ['id' => 3, 'position_h3' => $far_h3],
      ]
    );

    $this->assertSame([1, 2], $ids);
  }

}
