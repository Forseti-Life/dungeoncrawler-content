<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\TargetEffectProjectionService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class TargetEffectProjectionServiceTest extends UnitTestCase {

  public function testProjectsObjectDamageAndHexOverlayFromOneLifecycleStore(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static fn(string $scope, string $id): array => $scope === 'object'
          ? [[
            'definition_id' => 'fire-damage',
            'value_payload' => [
              'kind' => 'damage',
              'components' => [[
                'amount' => 5,
                'damage_type' => 'fire',
              ]],
            ],
          ]]
          : [[
            'definition_id' => 'oil-fire',
            'source_id' => 'spell:oil-fire',
            'value_payload' => [
              'kind' => 'terrain_overlay',
              'overlay' => 'fire',
            ],
          ]]
      );
    $projection = new TargetEffectProjectionService($lifecycle);
    $object = $projection->project('object', 'door-1', [
      'hit_points' => [
        'current' => 10,
        'maximum' => 12,
        'broken_threshold' => 6,
      ],
    ]);
    $this->assertSame(5, $object['hit_points']['current']);
    $this->assertTrue($object['broken']);
    $hex = $projection->project('hex', '3:4', ['terrain_type' => 'stone']);
    $this->assertSame(
      'terrain_overlay',
      $hex['active_effects'][0]['kind']
    );
  }

}
