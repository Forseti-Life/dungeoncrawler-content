<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\LocationPresenceService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\SensoryPerceptionService;
use Drupal\Tests\UnitTestCase;

/**
 * Covers arrival objective matching and district perception scope.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class LocationPresenceServiceTest extends UnitTestCase {

  private function presence(): object {
    return new class(
      $this->createMock(Connection::class),
      $this->createMock(QuestTrackerService::class),
      new SensoryPerceptionService(),
    ) extends LocationPresenceService {
      public function exposedMatches(array $objectives, array $targets): array {
        return $this->collectArrivalMatches($objectives, array_fill_keys($targets, TRUE));
      }
    };
  }

  public function testArrivalMatchesNestedLocationButNotSearchClues(): void {
    $matches = $this->presence()->exposedMatches([
      [
        'objective_id' => 'escort_parent',
        'type' => 'escort',
        'children' => [
          ['objective_id' => 'reach_safehouse', 'type' => 'explore', 'location' => 'safehouse'],
        ],
      ],
      ['objective_id' => 'wrong_room', 'type' => 'explore', 'location' => 'watchtower'],
      ['objective_id' => 'investigate_safehouse', 'type' => 'investigate', 'target' => 'safehouse'],
      [
        'objective_id' => 'search_safehouse',
        'type' => 'explore',
        'location' => 'safehouse',
        'search_narration' => 'A note is hidden under the floorboard.',
      ],
    ], ['safehouse']);

    $this->assertSame(['reach_safehouse', 'investigate_safehouse'], $matches);
  }

  public function testPerceptionScopeStopsAtWallsAndResolvesDistrictGroups(): void {
    // A street row (q 0..3, r 0) and a walled room (q 0..3, r 1) whose only
    // opening is at q 3.
    $hexes = [];
    for ($q = 0; $q <= 3; $q++) {
      $hexes[] = ['q' => $q, 'r' => 0, 'group_id' => 'street'];
      $hexes[] = ['q' => $q, 'r' => 1, 'group_id' => 'nook'];
    }
    $obstacle = static fn (string $category, bool $movable, int $q, int $r): array => [
      'instance_id' => "$category-$q-$r",
      'position' => ['q' => $q, 'r' => $r],
      'orientation' => 0,
      'footprint' => [['q' => 0, 'r' => 0]],
      'definition_snapshot' => ['payload' => ['category' => $category, 'movable' => $movable, 'movement' => ['blocks_movement' => TRUE]]],
    ];
    $wall = static fn (int $q, int $r): array => $obstacle('wall', FALSE, $q, $r);
    $room = [
      'room_id' => 'surface-1',
      'source_room_id' => 'tpl_city',
      'hexes' => $hexes,
      // A fixed bar counter in the street blocks movement but not sight.
      'obstacles' => [$wall(1, 1), $wall(2, 1), $obstacle('bar', FALSE, 1, 0)],
      'metadata' => ['district_surface' => ['groups' => [
        ['group_id' => 'street', 'location_id' => 'street_ground'],
        ['group_id' => 'nook', 'location_id' => 'cellar_nook'],
      ]]],
    ];
    $perception = new SensoryPerceptionService();

    $near = $perception->perceptionScope(['position' => ['q' => 0, 'r' => 1]], $room, 5);
    $this->assertEqualsCanonicalizing(['surface-1', 'tpl_city', 'street_ground', 'cellar_nook'], $near['location_ids']);
    $this->assertNotContains('3:1', $near['hex_keys']);

    // 2:0 is only reachable through the bar counter hex 1:0.
    $past_counter = $perception->perceptionScope(['position' => ['q' => 0, 'r' => 1]], $room, 10);
    $this->assertContains('2:0', $past_counter['hex_keys']);

    $standing = $perception->standingLocationIds(['position' => ['q' => 0, 'r' => 1]], $room);
    $this->assertEqualsCanonicalizing(['surface-1', 'tpl_city', 'cellar_nook'], $standing);

    // Walls at q 1..2 block the direct line; 15 ft around them is too short.
    $inside = $perception->perceptionScope(['position' => ['q' => 0, 'r' => 1]], $room, 15);
    $this->assertNotContains('3:1', $inside['hex_keys']);
  }

  public function testDistrictSurfaceFallsBackToDistrictIdentityAndGroupId(): void {
    $room = [
      'district_id' => 'district-runtime-1',
      'source_dungeon_id' => 'new-dungeon-source-1',
      'hexes' => [
        ['q' => 0, 'r' => 0, 'group_id' => 'street'],
        ['q' => 1, 'r' => 0, 'group_id' => 'nook'],
      ],
      'metadata' => ['district_surface' => ['groups' => [
        ['group_id' => 'street'],
        ['group_id' => 'nook'],
      ]]],
    ];
    $perception = new SensoryPerceptionService();

    $standing = $perception->standingLocationIds(['position' => ['q' => 0, 'r' => 0]], $room);
    $this->assertSame(
      ['district-runtime-1', 'new-dungeon-source-1', 'street'],
      $standing
    );

    $scope = $perception->perceptionScope(['position' => ['q' => 0, 'r' => 0]], $room, 5);
    $this->assertContains('district-runtime-1', $scope['location_ids']);
    $this->assertContains('new-dungeon-source-1', $scope['location_ids']);
    $this->assertContains('nook', $scope['location_ids']);
  }

}
