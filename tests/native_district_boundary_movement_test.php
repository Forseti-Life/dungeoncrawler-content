<?php

/**
 * @file
 * Rollback-only native movement across two district namespaces without an edge.
 */

declare(strict_types=1);

use Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

$db = \Drupal::database();
$transaction = $db->startTransaction('native_district_boundary_move');
$switcher = \Drupal::service('account_switcher');
$switcher->switchTo(\Drupal\user\Entity\User::load(1));
try {
  $campaign = \Drupal::service('dungeoncrawler_content.campaign_initialization')
    ->initializeCampaign(1, 'Native Boundary Gate', 'classic_dungeon', 'normal', [
      'kind' => 'published_dungeon', 'dungeon_id' => 'new-dungeon-fc96cdcf',
    ]);
  $map = $db->select('dc_campaign_maps', 'm')->fields('m')
    ->condition('campaign_id', $campaign)->condition('level_id', 0)
    ->range(0, 1)->execute()->fetchAssoc();
  $room = $db->select('dc_campaign_districts', 'r')->fields('r')
    ->condition('campaign_id', $campaign)->condition('room_id', $map['dungeon_id'])
    ->execute()->fetchAssoc();
  $layout = json_decode($room['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
  $from = $layout['hexes'][0];
  $neighbors = H3SpatialHelper::h3GridDisk($from['h3_index_res14'], 1);
  $targets = array_values(array_filter($layout['hexes'], static fn(array $hex): bool =>
    $hex['h3_index_res14'] !== $from['h3_index_res14']
    && in_array($hex['h3_index_res14'], $neighbors, TRUE)));
  if ($targets === []) {
    throw new \RuntimeException('Boundary fixture requires a native neighboring cell.');
  }
  $to = $targets[0];
  $prepare = static function (array $hex): array {
    $hex['terrain_type'] = 'stone_floor';
    $hex['passable'] = TRUE;
    $hex['elevation_ft'] = 0;
    unset($hex['objects']);
    return $hex;
  };
  $from = $prepare($from);
  $to = $prepare($to);
  $target_id = 'boundary-fixture-' . $campaign;
  $target_cell = $db->select('dungeoncrawler_content_h3_room_cells', 'h')->fields('h')
    ->condition('dungeon_id', $map['dungeon_id'])->condition('h3_index', $to['h3_index_res14'])
    ->range(0, 1)->execute()->fetchAssoc();
  unset($target_cell['id']);
  $db->delete('dungeoncrawler_content_h3_room_cells')
    ->condition('dungeon_id', $map['dungeon_id'])
    ->condition('h3_index', $from['h3_index_res14'], '<>')->execute();
  $layout['hexes'] = [$from];
  $db->update('dc_campaign_districts')
    ->fields(['layout_data' => json_encode($layout, JSON_THROW_ON_ERROR), 'contents_data' => '{}'])
    ->condition('id', $room['id'])->execute();
  unset($map['id']);
  $map['dungeon_id'] = $target_id;
  $map['source_dungeon_id'] = $target_id;
  $map['map_context_id'] = 'different-context';
  $db->insert('dc_campaign_maps')->fields($map)->execute();
  unset($room['id']);
  $layout['hexes'] = [$to];
  $room['room_id'] = $target_id;
  $room['layout_data'] = json_encode($layout, JSON_THROW_ON_ERROR);
  $room['contents_data'] = '{}';
  $db->insert('dc_campaign_districts')->fields($room)->execute();
  $target_cell['dungeon_id'] = $target_id;
  $target_cell['room_id'] = $target_id;
  $db->insert('dungeoncrawler_content_h3_room_cells')->fields($target_cell)->execute();
  $db->delete('dc_campaign_connections')->condition('campaign_id', $campaign)->execute();
  $native = (new NativeRoomPositionResolver($db))->findTuple($campaign, 'Forseti', 0, $from['h3_index_res14']);
  if (!is_array($native)) {
    throw new \RuntimeException('Boundary source tuple missing.');
  }
  $actor = $native + [
    'id' => 1, 'instance_id' => 'boundary-gate', 'world_id' => 'Forseti', 'level_id' => 0,
  ];
  $route = \Drupal::service('dungeoncrawler_content.native_hex_movement')
    ->planMove($campaign, 'boundary-gate', $to['h3_index_res14'], 5, $actor);
  if (isset($route['error']) || ($route['destination']['dungeon_id'] ?? NULL) !== $target_id
    || ($route['destination']['level_id'] ?? NULL) !== 0
    || count($route['h3_path'] ?? []) !== 2) {
    throw new \RuntimeException('Native boundary crossing failed: ' . json_encode($route, JSON_THROW_ON_ERROR));
  }
  printf("PASS: neighboring H3 cells in different district/context namespaces are traversable without connectors.\n");
  foreach ([['world_id' => 'other-world'], ['level_id' => 1]] as $change) {
    $db->update('dc_campaign_maps')->fields($change)
      ->condition('campaign_id', $campaign)->condition('dungeon_id', $target_id)->execute();
    $route = \Drupal::service('dungeoncrawler_content.native_hex_movement')
      ->planMove($campaign, 'boundary-gate', $to['h3_index_res14'], 5, $actor);
    if (!isset($route['error'])) {
      throw new \RuntimeException('Horizontal movement crossed a different world or level.');
    }
    $db->update('dc_campaign_maps')->fields(['world_id' => 'Forseti', 'level_id' => 0])
      ->condition('campaign_id', $campaign)->condition('dungeon_id', $target_id)->execute();
  }
  $layout['hexes'][0]['passable'] = FALSE;
  $db->update('dc_campaign_districts')->fields(['layout_data' => json_encode($layout, JSON_THROW_ON_ERROR)])
    ->condition('campaign_id', $campaign)->condition('room_id', $target_id)->execute();
  $route = \Drupal::service('dungeoncrawler_content.native_hex_movement')
    ->planMove($campaign, 'boundary-gate', $to['h3_index_res14'], 5, $actor);
  if (!isset($route['error'])) {
    throw new \RuntimeException('District boundary movement ignored impassable terrain.');
  }
  printf("PASS: world/level isolation and terrain passability remain authoritative.\n");
}
finally {
  $transaction->rollBack();
  $switcher->switchBack();
}
