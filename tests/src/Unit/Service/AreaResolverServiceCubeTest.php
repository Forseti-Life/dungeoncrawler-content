<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AreaResolverService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class AreaResolverServiceCubeTest extends UnitTestCase {

  public function testFiveFootCubeSelectsOnlyTheOriginHex(): void {
    $resolver = new AreaResolverService(new HexUtilityService());
    $ids = $resolver->resolveCube(
      ['q' => 2, 'r' => 3],
      5,
      [
        ['id' => 1, 'position_q' => 2, 'position_r' => 3],
        ['id' => 2, 'position_q' => 3, 'position_r' => 3],
      ]
    );

    $this->assertSame([1], $ids);
  }

  public function testDoubleCubeSelectsOriginAndDirectionalNeighbor(): void {
    $resolver = new AreaResolverService(new HexUtilityService());
    $ids = $resolver->resolveDoubleCube(
      ['q' => 2, 'r' => 3],
      'E',
      [
        ['id' => 1, 'position_q' => 2, 'position_r' => 3],
        ['id' => 2, 'position_q' => 3, 'position_r' => 3],
        ['id' => 3, 'position_q' => 2, 'position_r' => 4],
      ]
    );

    $this->assertSame([1, 2], $ids);
  }

}
