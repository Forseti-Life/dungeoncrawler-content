<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\GraphVersionService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService;
use PHPUnit\Framework\TestCase;

/**
 * Published room projection consumes embedded definition snapshots only.
 *
 * @group dungeoncrawler_content
 */
class CanonicalRoomProjectionSnapshotTest extends TestCase {

  public function testPublishedBuildingReachesRuntimeMovementAndVisualState(): void {
    $payload = ['movable' => FALSE, 'movement' => ['blocks_movement' => TRUE]];
    $snapshot = $this->snapshot($payload);
    $snapshot['family'] = $snapshot['placeable']['family'] = 'obstacle';
    $snapshot['definition_id'] = $snapshot['placeable']['definition_id'] = 'building';
    $entity = $this->entity($snapshot);
    $entity['definition_ref'] = ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'];
    $entity['facing'] = 1;
    $entity['footprint'] = [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]];
    $projection = new CanonicalRoomProjectionService();
    $contents = (new \ReflectionMethod($projection, 'buildCampaignRoomContents'))->invoke(
      $projection,
      ['placements' => [$entity]],
      ['placement_id' => 'placement-1', 'room_id' => 'street'],
      ['version_id' => 'version-1', 'version' => '1.0.0'],
      'published_room',
    );
    $hexes = [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor'],
      ['q' => 0, 'r' => 1, 'terrain_type' => 'stone_floor'],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor'],
    ];
    $assembler = new RuntimeGraphAssemblerService($this->createMock(Connection::class), $this->createMock(GraphVersionService::class));
    $room = (new \ReflectionMethod($assembler, 'buildRoomPayload'))->invoke($assembler, [
      'room_id' => 'street',
      'layout_data' => json_encode(['hexes' => $hexes], JSON_THROW_ON_ERROR),
      'contents_data' => json_encode($contents, JSON_THROW_ON_ERROR),
    ]);
    $dungeon = ['active_room_id' => 'street', 'rooms' => ['street' => $room]];
    $movement = new MovementResolverService(new HexUtilityService());
    $this->assertFalse($movement->isPassable(['q' => 0, 'r' => 1], $dungeon));
    $this->assertTrue($movement->isPassable(['q' => 1, 'r' => 0], $dungeon));
    $visual = (new MapVisualStateProjector())->project($dungeon);
    $this->assertSame([TRUE, TRUE, FALSE], array_column($visual['topology']['rooms']['street']['hexes'], 'building_footprint'));
  }

  public function testProjectsItemMetadataFromEmbeddedHistoricalSnapshot(): void {
    $payload = [
      'item_id' => 'ledger',
      'name' => 'Original Ledger',
      'item_type' => 'quest_item',
      'description' => 'The ledger exactly as published.',
      'quest_association' => ' old-quest ',
    ];
    $entity = $this->entity($this->snapshot($payload));
    $entity['footprint'] = [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]];
    $projection = new CanonicalRoomProjectionService();
    $method = new \ReflectionMethod($projection, 'buildCampaignRoomContents');

    $contents = $method->invoke(
      $projection,
      ['placements' => [$entity]],
      ['placement_id' => 'placement-1', 'room_id' => 'archive'],
      ['version_id' => 'version-1', 'version' => '1.0.0'],
      'published_room',
    );

    $this->assertSame('Original Ledger', $contents['items'][0]['name']);
    $this->assertSame('The ledger exactly as published.', $contents['items'][0]['description']);
    $this->assertSame('old-quest', $contents['items'][0]['quest_association']);
    $this->assertSame('published_room', $contents['_source']['kind']);
    $this->assertSame($entity['definition_snapshot'], $contents['items'][0]['definition_snapshot']);
    $this->assertSame($entity['footprint'], $contents['items'][0]['footprint']);
  }

  public function testLegacyPlacementWithoutExactSnapshotHardFails(): void {
    $projection = new CanonicalRoomProjectionService();
    $method = new \ReflectionMethod($projection, 'buildCampaignRoomContents');

    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('published_room_definition_snapshot_unavailable');

    $method->invoke(
      $projection,
      ['placements' => [$this->entity(NULL)]],
      ['placement_id' => 'placement-1', 'room_id' => 'legacy_archive'],
      ['version_id' => 'legacy-version', 'version' => '1.0.0'],
      'published_room',
    );
  }

  public function testInvalidItemQuestAssociationFailsInsteadOfBecomingAHint(): void {
    $this->expectExceptionMessage('room_item_quest_association_invalid');
    CanonicalRoomProjectionService::describeItemQuestAssociation(['quest_association' => ['quest']]);
  }

  private function entity(?array $snapshot): array {
    $entity = [
      'instance_id' => '22222222-2222-4222-8222-222222222222',
      'definition_ref' => [
        'family' => 'item',
        'definition_id' => 'ledger',
        'version' => '1.0.0',
      ],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'facing' => 0,
      'elevation_ft' => 0,
      'state_defaults' => [],
      'overrides' => [],
    ];
    if ($snapshot !== NULL) {
      $entity['definition_snapshot'] = $snapshot;
    }
    return $entity;
  }

  private function snapshot(array $payload): array {
    return [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'ledger',
      'definition_version' => '1.0.0',
      'payload' => $payload,
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'item',
        'definition_id' => 'ledger',
        'definition_version' => '1.0.0',
      ],
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
    ];
  }

}
