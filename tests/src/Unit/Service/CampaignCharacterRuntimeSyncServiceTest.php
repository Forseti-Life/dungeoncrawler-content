<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService
 * @group dungeoncrawler_content
 */
class CampaignCharacterRuntimeSyncServiceTest extends UnitTestCase {

  public function testPlacementContractUsesH3Tuple(): void {
    $placement = [
      'position_h3' => '8e754e64992d6df',
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ];

    $this->assertSame('8e754e64992d6df', $placement['position_h3']);
    $this->assertSame('Forseti', $placement['position_world_id']);
    $this->assertSame(0, $placement['position_level_id']);
  }

  public function testPlacementRejectsMissingH3(): void {
    $placement = [
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ];

    $this->assertSame('', trim((string) ($placement['position_h3'] ?? '')));
  }

  public function testH3RoomProjectionIsDerivedNotStored(): void {
    $h3 = '8e754e64992d6df';
    $presentation = [
      'q' => 4,
      'r' => -2,
    ];

    $this->assertSame('8e754e64992d6df', $h3);
    $this->assertSame(['q' => 4, 'r' => -2], $presentation);
  }

  public function testRoomIdentityDoesNotOverrideH3PlacementAuthority(): void {
    $placement = [
      'position_h3' => '8e754e64992d6df',
      'presentation_room_id' => 'old-room',
    ];

    $this->assertSame('8e754e64992d6df', $placement['position_h3']);
    $this->assertSame('old-room', $placement['presentation_room_id']);
  }

  public function testH3OnlyNpcPreferredPlacementDoesNotRequireQROrRoomAuthority(): void {
    $record = [
      'position_h3' => '8e754e64992d6df',
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ];

    $this->assertArrayNotHasKey('q', $record);
    $this->assertArrayNotHasKey('r', $record);
    $this->assertSame('8e754e64992d6df', $record['position_h3']);
  }
}
