<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use PHPUnit\Framework\TestCase;

/**
 * Published room projection consumes embedded definition snapshots only.
 *
 * @group dungeoncrawler_content
 */
class CanonicalRoomProjectionSnapshotTest extends TestCase {

  public function testProjectsItemMetadataFromEmbeddedHistoricalSnapshot(): void {
    $payload = [
      'item_id' => 'ledger',
      'name' => 'Original Ledger',
      'item_type' => 'quest_item',
      'description' => 'The ledger exactly as published.',
    ];
    $entity = $this->entity($this->snapshot($payload));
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
    $this->assertSame('published_room', $contents['_source']['kind']);
    $this->assertSame($entity['definition_snapshot'], $contents['items'][0]['definition_snapshot']);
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
