<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AreaResolverService;
use Drupal\dungeoncrawler_content\Service\EffectAreaTargetResolverService;
use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class EffectAreaTargetResolverServiceTest extends UnitTestCase {

  public function testResolvesMixedParticipantItemObjectHazardAndHexTargets(): void {
    $resolver = new EffectAreaTargetResolverService(
      new AreaResolverService(new HexUtilityService()),
      new EffectMutationContractService()
    );
    $targets = $resolver->resolve([
      'participants' => [[
        'id' => 4,
        'entity_id' => 'enemy',
        'position_q' => 1,
        'position_r' => 0,
      ]],
    ], [
      'items' => [[
        'item_instance_id' => 'item-1',
        'position' => ['q' => 1, 'r' => 0],
      ]],
      'objects' => [[
        'instance_id' => 'door-1',
        'position_q' => 0,
        'position_r' => 1,
      ]],
      'hazards' => [[
        'instance_id' => 'trap-1',
        'position_q' => 2,
        'position_r' => 0,
      ]],
      'hexes' => [[
        'id' => '1:1',
        'q' => 1,
        'r' => 1,
      ]],
    ], [
      'position_q' => 0,
      'position_r' => 0,
    ], [
      'shape' => 'burst',
      'size_ft' => 10,
    ]);

    $this->assertSame(
      ['participant', 'item', 'object', 'hazard', 'hex'],
      array_column($targets, 'scope')
    );
  }

}
