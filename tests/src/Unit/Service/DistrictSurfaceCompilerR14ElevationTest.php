<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the pure R14 elevation merge helper.
 *
 * @group dungeoncrawler_content
 */
final class DistrictSurfaceCompilerR14ElevationTest extends UnitTestCase {

  public function testR14GroundNormalizesToFiveFootStepsWithinMovementRange(): void {
    $hexes = [
      ['q' => 0, 'r' => 0],
      ['q' => 1, 'r' => 0],
      ['q' => 2, 'r' => 0],
      ['q' => 3, 'r' => 0],
      ['q' => 4, 'r' => 0],
      ['q' => 5, 'r' => 0],
    ];
    $r14 = [
      '0:0' => -100.0,
      '1:0' => -12.0,
      '2:0' => 2.0,
      '3:0' => 12.0,
      '4:0' => 7.0,
      '5:0' => 100.0,
    ];
    $merged = DistrictSurfaceCompiler::mergeR14Elevation($hexes, $r14);
    $this->assertSame([-20, -10, 0, 10, 5, 20], array_column($merged, 'elevation_ft'));
  }

  public function testPrecedenceChainFromGroundToPlacedOverride(): void {
    $hexes = [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'grass'],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'grass'],
      ['q' => 2, 'r' => 0, 'terrain_type' => 'grass'],
      ['q' => 3, 'r' => 0, 'terrain_type' => 'grass'],
    ];
    $r14 = ['0:0' => 10, '1:0' => 10, '2:0' => 10, '3:0' => 10];
    $base = [
      '0:0' => ['elevation_ft' => 15],
      '1:0' => ['elevation_ft' => 15],
      '2:0' => ['elevation_ft' => 15],
      '3:0' => ['elevation_ft' => 15],
    ];
    $merged = DistrictSurfaceCompiler::mergeR14Elevation(
      $hexes,
      $r14,
      $base,
      ['1:0' => ['elevation_ft' => 15], '2:0' => ['elevation_ft' => 15], '3:0' => ['elevation_ft' => 15]],
    );
    $this->assertSame([15, 15, 15, 15], array_column($merged, 'elevation_ft'));

    $hexes[1]['elevation_ft'] = -5;
    $hexes[2]['elevation_ft'] = -5;
    $hexes[3]['elevation_ft'] = -5;
    $merged = DistrictSurfaceCompiler::mergeR14Elevation(
      $hexes,
      $r14,
      $base,
      ['2:0' => ['elevation_ft' => 20], '3:0' => ['elevation_ft' => 20]],
    );
    $this->assertSame([15, -5, 20, 20], array_column($merged, 'elevation_ft'));
  }

  public function testBaseOverrideZeroIsIntentionalOverDem(): void {
    $merged = DistrictSurfaceCompiler::mergeR14Elevation(
      [['q' => 0, 'r' => 0]],
      ['0:0' => 15],
      ['0:0' => ['elevation_ft' => 0]],
    );
    $this->assertSame(0, $merged[0]['elevation_ft']);
  }

  public function testStairsZeroIsExplicitButPlainZeroFallsBackToGround(): void {
    $hexes = [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'stairs', 'elevation_ft' => 0],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0],
      ['q' => 2, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 15],
    ];
    $merged = DistrictSurfaceCompiler::mergeR14Elevation(
      $hexes,
      ['0:0' => 10, '1:0' => -10, '2:0' => -10],
      ['0:0' => ['elevation_ft' => 20]],
    );
    $this->assertSame([0, -10, 15], array_column($merged, 'elevation_ft'));
  }

  public function testInvalidValuesAreIgnoredAndOtherFieldsPreserved(): void {
    $hexes = [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'grass', 'note' => 'keep'],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'grass'],
      ['q' => 'x', 'r' => 0],
    ];
    $merged = DistrictSurfaceCompiler::mergeR14Elevation(
      $hexes,
      ['0:0' => 'not-a-number', '1:0' => 20],
      ['0:0' => ['elevation_ft' => '15'], '1:0' => ['elevation_ft' => 1.5]],
      ['1:0' => ['elevation_ft' => '20']],
    );
    $this->assertSame(0, $merged[0]['elevation_ft']);
    $this->assertSame('grass', $merged[0]['terrain_type']);
    $this->assertSame('keep', $merged[0]['note']);
    $this->assertSame(20, $merged[1]['elevation_ft']);
    $this->assertSame(['q' => 'x', 'r' => 0], $merged[2]);
    $this->assertSame($hexes, [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'grass', 'note' => 'keep'],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'grass'],
      ['q' => 'x', 'r' => 0],
    ]);
  }

  public function testKeysAndInputsArePreservedWithoutMutation(): void {
    $hexes = [
      'a' => ['q' => 0, 'r' => 0, 'elevation_ft' => 0, 'objects' => []],
      'b' => ['q' => 1, 'r' => 0, 'elevation_ft' => 0, 'objects' => []],
    ];
    $r14 = ['0:0' => -5];
    $base = ['0:0' => ['elevation_ft' => 5]];
    $placed = ['1:0' => ['elevation_ft' => -15]];
    $first = DistrictSurfaceCompiler::mergeR14Elevation($hexes, $r14, $base, $placed);
    $second = DistrictSurfaceCompiler::mergeR14Elevation($hexes, $r14, $base, $placed);
    $this->assertSame(['a', 'b'], array_keys($first));
    $this->assertSame(5, $first['a']['elevation_ft']);
    $this->assertSame(-15, $first['b']['elevation_ft']);
    $this->assertSame(0, $hexes['a']['elevation_ft']);
    $this->assertSame($first, $second);
  }

  public function testCompilePlacedRoomPreservesBaseElevationAndHighestLayerWins(): void {
    $district = [
      'kind' => 'district',
      'dungeon_id' => 'site',
      'metadata' => [
        'h3_origin' => ['latitude' => 0.0, 'longitude' => 0.0],
        'district_hex_overrides' => [
          '' => [
            '0:0' => ['elevation_ft' => 15],
            '1:0' => ['elevation_ft' => -10],
            '2:0' => ['elevation_ft' => 10],
            '3:0' => ['elevation_ft' => 10],
          ],
          'room' => ['0:0' => ['elevation_ft' => 20]],
        ],
      ],
      'room_placements' => [[
        'placement_id' => 'room',
        'room_id' => 'room-template',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'is_level_entrance' => TRUE,
      ]],
    ];
    $room = [
      'name' => 'Room',
      'room_type' => 'room',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0],
        ['q' => 1, 'r' => 0, 'terrain_type' => 'stairs', 'elevation_ft' => 0],
        ['q' => 2, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => -5],
        ['q' => 3, 'r' => 0, 'terrain_type' => 'grass', 'elevation_ft' => 0],
      ],
      'entry_ports' => [[
        'hex' => ['q' => 0, 'r' => 0],
        'edge' => 0,
        'is_default' => TRUE,
      ]],
    ];
    $surface = DistrictSurfaceCompiler::compile($district, ['room' => $room], 'surface');
    $elevations = [];
    foreach ($surface['hexes'] as $hex) {
      $elevations[$hex['q'] . ':' . $hex['r']] = $hex['elevation_ft'];
    }
    $this->assertSame(20, $elevations['0:0']);
    $this->assertSame(0, $elevations['1:0']);
    $this->assertSame(-5, $elevations['2:0']);
    $this->assertSame(10, $elevations['3:0']);
  }

}
