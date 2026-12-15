<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards room API route contracts for scoped room identifiers.
 *
 * @group dungeoncrawler_content
 */
class RoomApiRouteContractTest extends UnitTestCase {

  public function testRoomApiRoutesAcceptScopedRoomIdentifiers(): void {
    $module_root = dirname(__DIR__, 4);
    $routes = Yaml::parseFile($module_root . '/dungeoncrawler_content.routing.yml');

    $expected_requirement = '[A-Za-z0-9:_-]+';
    foreach ([
      'dungeoncrawler_content.api.room_view_image_get',
      'dungeoncrawler_content.api.room_chat_get',
      'dungeoncrawler_content.api.room_chat_post',
      'dungeoncrawler_content.api.room_chat_entry_acknowledgement',
      'dungeoncrawler_content.api.room_chat_player_suggestion',
      'dungeoncrawler_content.api.merchant_context',
      'dungeoncrawler_content.api.merchant_search',
      'dungeoncrawler_content.api.merchant_panel_transaction',
      'dungeoncrawler_content.api.merchant_chat_transaction',
      'dungeoncrawler_content.api.room_channels_get',
      'dungeoncrawler_content.api.room_channels_open',
      'dungeoncrawler_content.api.room_channels_close',
    ] as $route_name) {
      $this->assertArrayHasKey($route_name, $routes);
      $this->assertSame(
        $expected_requirement,
        $routes[$route_name]['requirements']['room_id'] ?? NULL,
        sprintf('Route %s must accept scoped room IDs (map:scope).', $route_name)
      );
    }
  }
}
