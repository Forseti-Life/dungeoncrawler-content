<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests published placement connector authority.
 *
 * @group dungeoncrawler_content
 */
class ConnectorDefinitionPublishedPlacementTest extends UnitTestCase {

  /**
   * Tests that published placements do not revive legacy template exits.
   */
  public function testPublishedPlacementDoesNotSynthesizeTemplateExit(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(
      Connection::open($options), $options,
    );
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, layout_data TEXT, contents_data TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, name TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_connections} (dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT)');
    $db->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'tavern-placement',
      'name' => 'Tavern',
      'layout_data' => json_encode(['exits' => [['q' => 0, 'r' => -3, 'target_room_id' => 'old-streets-template']]], JSON_THROW_ON_ERROR),
      'contents_data' => json_encode(['_source' => ['kind' => 'published_dungeon']], JSON_THROW_ON_ERROR),
    ])->execute();
    $existing = [
      'district-entry' => [
        'connection_id' => 'district-entry',
        'from_room_id' => 'district-ground',
        'to_room_id' => 'tavern-placement',
        'direction' => 'bidirectional',
      ],
    ];
    $service = new ConnectorDefinitionService($db);
    $augment = new \ReflectionMethod($service, 'augmentCampaignConnectorRowsFromCampaignRoomExits');
    $this->assertSame($existing, $augment->invoke($service, 1, 'district', $existing));

    $db->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'other-room',
      'name' => 'Other Room',
      'layout_data' => json_encode(['exits' => [['q' => 1, 'r' => 0, 'target_room_id' => 'other-destination']]], JSON_THROW_ON_ERROR),
      'contents_data' => '{}',
    ])->execute();
    $result = $augment->invoke($service, 1, 'district', $existing);
    $this->assertSame($existing['district-entry'], $result['district-entry']);
    $this->assertArrayHasKey('district::other-room::other-destination::hallway', $result);
    $this->assertArrayNotHasKey('district::tavern-placement::old-streets-template::hallway', $result);
  }

}
