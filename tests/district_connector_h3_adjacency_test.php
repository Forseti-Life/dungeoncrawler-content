<?php

/**
 * @file
 * Audit live district edges; optionally repair derived H3 in their declared frame.
 *
 * Run with drush php:script. REPAIR_DISTRICT_H3=1 rebuilds derived rows;
 * APPLY_DISTRICT_H3=1 commits that repair. Otherwise all writes roll back.
 */

declare(strict_types=1);

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

$db = \Drupal::database();
$transaction = $db->startTransaction('district_connector_h3_audit');
try {
  $owner = \Drupal::service('dungeoncrawler_content.connector_definition_service');
  $copies = \Drupal::service('dungeoncrawler_content.published_district_copy');
  $rows = $db->select('dungeoncrawler_content_connections', 'c')->fields('c')
    ->isNotNull('to_dungeon_id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
  if ($rows === []) {
    throw new \RuntimeException('No published inter-district connectors to audit.');
  }
  $districts = [];
  foreach ($rows as $row) {
    $districts[$row['dungeon_id']] = TRUE;
    $districts[$row['to_dungeon_id']] = TRUE;
  }
  if (getenv('REPAIR_DISTRICT_H3') === '1') {
    foreach (array_keys($districts) as $district) {
      $package = $copies->loadPublishedSource(['kind' => 'published_dungeon', 'dungeon_id' => $district]);
      $published = $package['published'];
      $result = \Drupal::service('dungeoncrawler_content.dungeon_editor')
        ->rebuildSparseH3Mappings($district, $published['aggregate']);
      $copies->storePublishedPackage($published, time());
      printf("Rebuilt %s: %d native cells.\n", $district, $result['cell_writes']);
    }
  }
  foreach ($rows as $row) {
    $owner->assertInterDistrictH3Adjacency($row);
    foreach (['dungeon_id', 'to_dungeon_id'] as $field) {
      $package = $copies->loadPublishedSource(['kind' => 'published_dungeon', 'dungeon_id' => $row[$field]]);
      $cell = $field === 'dungeon_id' ? $row['from_h3_index_res14'] : $row['to_h3_index_res14'];
      if (!in_array($cell, array_column($package['room_row']['layout_data']['hexes'], 'h3_index_res14'), TRUE)) {
        throw new \RuntimeException("Copy package {$row[$field]} does not contain connector {$row['connection_id']}.");
      }
    }
    printf("PASS %s: %s -> %s; levels %d -> %d.\n", $row['connection_id'],
      $row['from_h3_index_res14'], $row['to_h3_index_res14'], $row['from_level_id'], $row['to_level_id']);
  }
  $fixture = $rows[0];
  $neighbors = array_values(array_filter(
    H3SpatialHelper::h3GridDisk($fixture['from_h3_index_res14'], 1),
    static fn(string $cell): bool => $cell !== $fixture['from_h3_index_res14'],
  ));
  $neighbor = $db->select('dungeoncrawler_content_h3_room_cells', 'h')
    ->fields('h', ['h3_index'])
    ->condition('dungeon_id', $fixture['to_dungeon_id'])
    ->condition('h3_index', $neighbors, 'IN')
    ->condition('cell_role', 'room_hex')
    ->range(0, 1)->execute()->fetchField();
  if (!is_string($neighbor)) {
    throw new \RuntimeException('The native-neighbor positive case requires a covered neighboring cell.');
  }
  $owner->assertInterDistrictH3Adjacency(array_replace($fixture, ['to_h3_index_res14' => $neighbor]));
  foreach ([
    ['to_h3_index_res14' => H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14)],
    ['to_level_id' => (int) $fixture['from_level_id'] - 3],
    ['world_id' => 'wrong-world'],
    ['kind' => 'hallway', 'to_level_id' => (int) $fixture['from_level_id']],
    ['kind' => 'hallway', 'to_level_id' => (int) $fixture['from_level_id'], 'to_h3_index_res14' => $neighbor],
  ] as $change) {
    try {
      $owner->assertInterDistrictH3Adjacency(array_replace($fixture, $change));
      throw new \LogicException('Invalid connector accepted.');
    }
    catch (\RuntimeException $expected) {
      // Expected contract rejection; no production mutation.
    }
  }
  printf("All %d inter-district connectors and negative adjacency cases passed.\n", count($rows));
  $campaign_transaction = $db->startTransaction('district_connector_campaign_trial');
  $switcher = \Drupal::service('account_switcher');
  $switcher->switchTo(\Drupal\user\Entity\User::load(1));
  try {
    foreach (['new-dungeon-fc96cdcf', 'tpl_dungeon_absalom_city'] as $district) {
      $campaign = \Drupal::service('dungeoncrawler_content.campaign_initialization')
        ->initializeCampaign(1, 'Native District Edge Gate', 'classic_dungeon', 'normal', [
          'kind' => 'published_dungeon', 'dungeon_id' => $district,
        ]);
      $resolver = new \Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver($db);
      foreach ($rows as $edge) {
        if ($edge['dungeon_id'] !== $district) {
          continue;
        }
        foreach ([
          [$edge['from_level_id'], $edge['from_h3_index_res14']],
          [$edge['to_level_id'], $edge['to_h3_index_res14']],
        ] as [$level, $cell]) {
          if (!is_array($resolver->findTuple($campaign, $edge['world_id'], (int) $level, $cell))) {
            throw new \RuntimeException("Campaign $campaign cannot resolve native connector endpoint $cell at level $level.");
          }
        }
      }
      printf("PASS campaign copy %s: both native connector endpoints resolve without relocation.\n", $district);
    }
  }
  finally {
    $campaign_transaction->rollBack();
    $switcher->switchBack();
  }
  if (getenv('REPAIR_DISTRICT_H3') === '1' && getenv('APPLY_DISTRICT_H3') === '1') {
    unset($transaction);
  }
  else {
    $transaction->rollBack();
  }
}
catch (\Throwable $exception) {
  if (isset($transaction)) {
    $transaction->rollBack();
  }
  throw $exception;
}
