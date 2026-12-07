<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalRoomService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class RuntimeCanonicalRoomServiceTest extends UnitTestCase {

  public function testGeneratedRoomProjectsDirectlyIntoCampaign(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->never())->method('selectPublishedRoom');
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->once())->method('generateForRuntime')->willReturn([
      'room' => ['room_id' => 'runtime-room', 'metadata' => ['runtime_generated' => TRUE]],
      'version' => 'runtime',
      'runtime_room_id' => 'runtime-room',
    ]);
    $projection = $this->createMock(CanonicalRoomProjectionService::class);
    $projection->method('buildRuntimeRoom')->willReturn([
      'room_id' => 'runtime-room',
      '_layout_data' => [],
      '_contents_data' => [],
    ]);
    $projection->expects($this->once())->method('persistProjectedRoom')
      ->with(7, $this->isType('array'))
      ->willReturn(['room' => [
        'room_id' => 'runtime-room',
        'layout' => [],
      ]]);
    $service = new RuntimeCanonicalRoomService($resolver, $projection, $build);
    $room = $service->generateRoom([
      'campaign_id' => 7,
      'room_id' => 'runtime-room',
      'canonical_generation_wait' => TRUE,
      'seed' => 1,
    ]);
    $this->assertTrue($room['from_canonical_runtime']);
    $this->assertSame('runtime-runtime-room', $room['room_version_id']);
  }

}
