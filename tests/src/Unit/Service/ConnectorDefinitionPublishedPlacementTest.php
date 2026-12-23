<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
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

  /**
   * Active draft base-override stairs authorize both district endpoints.
   */
  public function testActiveDraftBaseStairsAuthorizeInterDistrictTransition(): void {
    $db = $this->database();
    $seed = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $centre = H3SpatialHelper::h3CellCenter(
      H3SpatialHelper::h3CellParent($seed, H3SpatialHelper::DISTRICT_RESOLUTION)
    );
    $origin = ['latitude' => $centre['latitude'], 'longitude' => $centre['longitude']];
    $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $from = H3SpatialHelper::h3CellAtOffset($anchor, 0, 0);
    $to = null;
    foreach (H3SpatialHelper::h3GridDisk($from, 1) as $candidate) {
      if (strtolower($candidate) !== strtolower($from)) {
        $to = $candidate;
        break;
      }
    }
    $this->assertNotNull($to);
    $from_offset = H3SpatialHelper::h3CellOffset($anchor, $from);
    $to_offset = H3SpatialHelper::h3CellOffset($anchor, $to);
    $this->insertActiveDraft($db, 'upper-district', [
      'dungeon_id' => 'upper-district',
      'kind' => 'district',
      'metadata' => [
        'world_id' => 'Forseti',
        'level_id' => 1,
        'h3_origin' => $origin,
        'district_hex_overrides' => [
          '' => [
            $from_offset['q'] . ':' . $from_offset['r'] => ['terrain_type' => 'stairs', 'elevation_ft' => 0],
          ],
        ],
      ],
    ]);
    $this->insertActiveDraft($db, 'lower-district', [
      'dungeon_id' => 'lower-district',
      'kind' => 'district',
      'metadata' => [
        'world_id' => 'Forseti',
        'level_id' => 0,
        'h3_origin' => $origin,
        'district_hex_overrides' => [
          '' => [
            $to_offset['q'] . ':' . $to_offset['r'] => ['terrain_type' => 'stairs', 'elevation_ft' => 20],
          ],
        ],
      ],
    ]);

    $service = new ConnectorDefinitionService($db);
    $service->assertInterDistrictH3Adjacency([
      'connection_id' => 'stairs-down',
      'dungeon_id' => 'upper-district',
      'to_dungeon_id' => 'lower-district',
      'world_id' => 'Forseti',
      'from_level_id' => 1,
      'to_level_id' => 0,
      'from_h3_index_res14' => $from,
      'to_h3_index_res14' => $to,
      'kind' => 'stairs',
    ]);
  }

  /**
   * Non-stairs base overrides and malformed draft JSON never authorize endpoints.
   */
  public function testNonStairsOverrideAndMalformedDraftJsonDoNotAuthorizeEndpoints(): void {
    $db = $this->database();
    $seed = H3SpatialHelper::latLngToH3Index(64.75, -147.35, H3SpatialHelper::TACTICAL_RESOLUTION);
    $centre = H3SpatialHelper::h3CellCenter(
      H3SpatialHelper::h3CellParent($seed, H3SpatialHelper::DISTRICT_RESOLUTION)
    );
    $origin = ['latitude' => $centre['latitude'], 'longitude' => $centre['longitude']];
    $anchor = H3SpatialHelper::latLngToH3Index($origin['latitude'], $origin['longitude'], H3SpatialHelper::TACTICAL_RESOLUTION);
    $from = H3SpatialHelper::h3CellAtOffset($anchor, 0, 0);
    $to = null;
    foreach (H3SpatialHelper::h3GridDisk($from, 1) as $candidate) {
      if (strtolower($candidate) !== strtolower($from)) {
        $to = $candidate;
        break;
      }
    }
    $this->assertNotNull($to);
    $from_offset = H3SpatialHelper::h3CellOffset($anchor, $from);
    $to_offset = H3SpatialHelper::h3CellOffset($anchor, $to);
    $this->insertActiveDraft($db, 'upper-district', [
      'dungeon_id' => 'upper-district',
      'kind' => 'district',
      'metadata' => [
        'world_id' => 'Forseti',
        'level_id' => 1,
        'h3_origin' => $origin,
        'district_hex_overrides' => [
          '' => [
            $from_offset['q'] . ':' . $from_offset['r'] => ['terrain_type' => 'stairs'],
          ],
        ],
      ],
    ]);
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'dungeon_id' => 'lower-district',
      'status' => 'active',
      'dungeon_payload' => '{not-valid-json',
    ])->execute();
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'dungeon_id' => 'third-district',
      'status' => 'active',
      'dungeon_payload' => json_encode([
        'dungeon_id' => 'third-district',
        'kind' => 'district',
        'metadata' => [
          'world_id' => 'Forseti',
          'level_id' => 0,
          'h3_origin' => $origin,
          'district_hex_overrides' => [
            '' => [
              $to_offset['q'] . ':' . $to_offset['r'] => ['terrain_type' => 'wall'],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();

    $service = new ConnectorDefinitionService($db);
    try {
      $service->assertInterDistrictH3Adjacency([
        'connection_id' => 'stairs-into-malformed',
        'dungeon_id' => 'upper-district',
        'to_dungeon_id' => 'lower-district',
        'world_id' => 'Forseti',
        'from_level_id' => 1,
        'to_level_id' => 0,
        'from_h3_index_res14' => $from,
        'to_h3_index_res14' => $to,
        'kind' => 'stairs',
      ]);
      $this->fail('Malformed lower draft must not authorize an endpoint.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('is not in district lower-district', $exception->getMessage());
    }
    try {
      $service->assertInterDistrictH3Adjacency([
        'connection_id' => 'stairs-into-wall',
        'dungeon_id' => 'upper-district',
        'to_dungeon_id' => 'third-district',
        'world_id' => 'Forseti',
        'from_level_id' => 1,
        'to_level_id' => 0,
        'from_h3_index_res14' => $from,
        'to_h3_index_res14' => $to,
        'kind' => 'stairs',
      ]);
      $this->fail('Non-stairs override must not authorize an endpoint.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('is not in district third-district', $exception->getMessage());
    }
  }

  private function insertActiveDraft(Connection $db, string $dungeon_id, array $payload): void {
    $db->insert('dungeoncrawler_content_dungeon_editor_drafts')->fields([
      'dungeon_id' => $dungeon_id,
      'status' => 'active',
      'dungeon_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
    ])->execute();
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_editor_drafts} (dungeon_id TEXT, status TEXT, dungeon_payload TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_district_copy_packages} (dungeon_id TEXT, world_id TEXT, level_id INTEGER, published_at TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_payload TEXT)');
    return $db;
  }

}
