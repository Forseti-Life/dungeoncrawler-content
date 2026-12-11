<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\RoomSceneEncounterCoordinator;
use Drupal\Tests\UnitTestCase;

/**
 * Covers authoritative room-scene encounter context.
 *
 * @group dungeoncrawler_content
 */
class RoomSceneEncounterCoordinatorTest extends UnitTestCase {

  public function testEncounterCreationReceivesActiveCampaignMapIdentity(): void {
    $captured_map_id = NULL;
    $game_state = [];
    $dungeon_data = [
      'dungeon_id' => 'district-level-zero',
      'active_room_id' => 'room',
    ];

    (new RoomSceneEncounterCoordinator())->startRoomSceneEncounter(
      'player',
      'room',
      $game_state,
      $dungeon_data,
      1,
      ['room_id' => 'room', 'name' => 'Room'],
      NULL,
      'missing-player',
      static fn(): array => ['player'],
      static function (): void {},
      static fn(): array => [['entity_id' => 'player']],
      static function (?int $campaign_id, string $room_id, array $participants, ?string $map_id) use (&$captured_map_id): int {
        $captured_map_id = $map_id;
        return 7;
      },
      static fn(): array => ['round' => 1],
      static function (): void {},
      static fn(): array => [],
      static fn(): array => [],
      static fn(): array => [],
    );

    $this->assertSame('district-level-zero', $captured_map_id);
    $this->assertSame(7, $game_state['encounter_id']);
  }

}
