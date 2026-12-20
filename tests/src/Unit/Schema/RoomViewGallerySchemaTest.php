<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use PHPUnit\Framework\TestCase;

/**
 * Locks room view gallery storage compatibility with runtime dungeon IDs.
 *
 * @group dungeoncrawler_content
 */
class RoomViewGallerySchemaTest extends TestCase {

  /**
   * Gallery dungeon IDs must fit the full runtime map dungeon IDs.
   */
  public function testGalleryDungeonIdFitsCampaignMapDungeonId(): void {
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema();
    $map_length = $schema['dc_campaign_maps']['fields']['dungeon_id']['length'];
    $gallery = $schema['dc_room_view_gallery']['fields']['dungeon_id'];

    $this->assertGreaterThanOrEqual($map_length, $gallery['length']);
    $this->assertGreaterThanOrEqual(100, $gallery['length']);
    $this->assertTrue(function_exists('dungeoncrawler_content_update_10298'));
  }

}
