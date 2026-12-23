<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Map;

use Drupal\dungeoncrawler_content\Service\Map\Projector\WorldMapSceneProjector;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('dungeoncrawler_content')]
#[Group('map_scene')]
class WorldMapSceneProjectorTest extends UnitTestCase {

  use MapTestSupport;

  private function projector(): WorldMapSceneProjector {
    return new WorldMapSceneProjector($this->assembler($this));
  }

  public function testProjectsValidScene(): void {
    $h3 = H3SpatialHelper::latLngToH3Index(30.2674, -97.7435, 14);
    $scene = $this->projector()->project([
      'campaign_id' => 5,
      'resolutions' => ['14' => ['features' => [
        ['properties' => ['h3_index' => strtoupper($h3), 'count' => 3]],
        ['properties' => ['h3_index' => $h3, 'count' => 0]],
        ['properties' => ['h3_index' => 'bad']],
      ]]],
      'districts' => [
        ['dungeon_id' => 'dist-1', 'name' => 'Old Mill', 'latitude' => 30.1, 'longitude' => -97.9],
      ],
    ], ['context_id' => 'world-1', 'revision' => 2]);

    $this->assertSame([], $this->validator($this)->validateScene($scene)['errors']);
    $this->assertSame('world:world-1', $scene['scene_id']);
    $this->assertSame('world_map', $scene['profile']);
    $this->assertSame('h3', $scene['coordinate_system']['domain']);
    $this->assertSame(2, $scene['revision']);
    $this->assertFalse($scene['capabilities']['edit']);
    $this->assertTrue($scene['capabilities']['tokens']);
    $this->assertCount(1, $scene['cells']);
    $this->assertSame('h3:' . $h3, $scene['cells'][0]['cell_key']);
    $this->assertCount(2, $scene['placements']);
    $by_id = [];
    foreach ($scene['placements'] as $placement) {
      $by_id[$placement['placement_id']] = $placement;
    }
    $density = $by_id['marker:density:' . $h3];
    $this->assertSame('marker', $density['kind']);
    $this->assertSame('storylines:3', $density['label']);
    $this->assertFalse($density['interactive']);
    $district = $by_id['marker:district:dist-1'];
    $this->assertSame('marker:district:dist-1', $district['placement_id']);
    $this->assertSame('Old Mill', $district['label']);
    $this->assertTrue($district['interactive']);
    $this->assertSame(['x' => -97.9, 'y' => 30.1], $district['position']);
  }

  public function testMissingCoordinatesFailLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('world_map_projection_district_coordinates_missing:No Coordinates');
    $this->projector()->project([
      'districts' => [['name' => 'No Coordinates']],
    ], ['context_id' => 'world-1']);
  }

  public function testNonFiniteCoordinatesFailLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('world_map_projection_district_coordinates_invalid:Bad');
    $this->projector()->project([
      'districts' => [['name' => 'Bad', 'latitude' => NAN, 'longitude' => 0.0]],
    ], ['context_id' => 'world-1']);
  }

  public function testMissingContextFailsLoudly(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('world_map_projection_context_missing');
    $this->projector()->project(['world_id' => '']);
  }

}
