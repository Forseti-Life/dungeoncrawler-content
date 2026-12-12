<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler dungeons')) {
    throw new \RuntimeException('absalom_paired_stairs_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $database = \Drupal::database();
  $transaction = $database->startTransaction();

  $city_row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
    ->fields('d', ['dungeon_payload'])
    ->condition('dungeon_id', 'tpl_dungeon_absalom_city')
    ->condition('status', 'published')
    ->orderBy('revision', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchAssoc();
  if (!is_array($city_row)) {
    throw new \RuntimeException('absalom_city_published_district_missing');
  }
  $city = json_decode((string) $city_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  $origin = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::districtOrigin($city);
  if ($origin === NULL) {
    throw new \RuntimeException('absalom_city_h3_origin_missing');
  }
  $anchor = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::latLngToH3Index(
    (float) $origin['latitude'],
    (float) $origin['longitude'],
    14,
  );
  $q_start = 13;
  $r = -31;
  $h3_cells = [];
  $upper_profile = [];
  $lower_profile = [];
  for ($i = 0; $i < 5; $i++) {
    $q = $q_start + $i;
    $h3_cells[] = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellAtOffset($anchor, $q, $r);
    $upper_profile[] = ['q' => $q, 'r' => $r, 'elevation_ft' => 0 - (5 * $i)];
    $lower_profile[] = ['q' => $q, 'r' => $r, 'elevation_ft' => 20 - (5 * $i)];
  }

  $builder = \Drupal::service('dungeoncrawler_content.canonical_room_build');
  $paired = $builder->createPairedSlopeSets(
    'new-room-911beefd',
    $upper_profile,
    'new-room-4d791f53',
    $lower_profile,
    'Paired outside staircase between Absalom level 0 and sewer level -1.',
  );
  $upper_version = (string) $paired['upper']['version_id'];
  $lower_version = (string) $paired['lower']['version_id'];

  foreach ([
    'tpl_dungeon_absalom_city' => ['placement_id' => '598dda24-beaa-45eb-a1f2-0d9a8f32433c', 'version_id' => $upper_version],
    'tpl_dungeon_absalom_sewer_district' => ['placement_id' => 'f18e9fa4-130f-4336-9478-461a0c201bc5', 'version_id' => $lower_version],
  ] as $dungeon_id => $retarget) {
    $draft_row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['draft_id', 'revision', 'dungeon_payload'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('status', 'published')
      ->orderBy('revision', 'DESC')
      ->execute()
      ->fetchAssoc();
    if (!$draft_row) {
      throw new \RuntimeException('absalom_paired_stair_draft_missing:' . $dungeon_id);
    }
    $payload = json_decode((string) $draft_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($payload['room_placements'] as &$placement) {
      if (($placement['placement_id'] ?? '') === $retarget['placement_id']) {
        $placement['version_id'] = $retarget['version_id'];
      }
    }
    unset($placement);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $next = (int) $draft_row['revision'] + 1;
    $database->update('dungeoncrawler_content_dungeon_editor_drafts')
      ->fields([
        'revision' => $next,
        'dungeon_payload' => $json,
        'payload_hash' => hash('sha256', $json),
        'updated_at' => time(),
      ])
      ->condition('draft_id', (string) $draft_row['draft_id'])
      ->execute();
  }

  $connectors = \Drupal::service('dungeoncrawler_content.connector_definition_service');
  $connection_ids = $connectors->saveCanonicalConnectors([
    [
      'connection_id' => 'absalom-gilded-tankard-down',
      'dungeon_id' => 'tpl_dungeon_absalom_city',
      'to_dungeon_id' => 'tpl_dungeon_absalom_sewer_district',
      'world_id' => 'Forseti',
      'from_level_id' => 0,
      'to_level_id' => -1,
      'from_room_id' => 'new-room-911beefd',
      'to_room_id' => 'new-room-4d791f53',
      'from_hex' => ['q' => 15, 'r' => -31],
      'to_hex' => ['q' => 15, 'r' => -31],
      'from_h3_index_res14' => $h3_cells[2],
      'to_h3_index_res14' => $h3_cells[2],
      'kind' => 'stairs',
      'direction' => 'one_way',
      'default_state' => 'open',
      'is_discovered_default' => 1,
      'description' => 'Gilded Tankard outside staircase down to the Absalom sewer district.',
    ],
    [
      'connection_id' => 'absalom-gilded-tankard-up',
      'dungeon_id' => 'tpl_dungeon_absalom_sewer_district',
      'to_dungeon_id' => 'tpl_dungeon_absalom_city',
      'world_id' => 'Forseti',
      'from_level_id' => -1,
      'to_level_id' => 0,
      'from_room_id' => 'new-room-4d791f53',
      'to_room_id' => 'new-room-911beefd',
      'from_hex' => ['q' => 15, 'r' => -31],
      'to_hex' => ['q' => 15, 'r' => -31],
      'from_h3_index_res14' => $h3_cells[2],
      'to_h3_index_res14' => $h3_cells[2],
      'kind' => 'stairs',
      'direction' => 'one_way',
      'default_state' => 'open',
      'is_discovered_default' => 1,
      'description' => 'Absalom sewer staircase up to the Gilded Tankard outside street.',
    ],
  ]);

  echo json_encode([
    'anchor' => $anchor,
    'h3_cells' => $h3_cells,
    'upper_version' => $upper_version,
    'lower_version' => $lower_version,
    'connection_ids' => $connection_ids,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
catch (\Throwable $exception) {
  if ($transaction !== NULL) {
    $transaction->rollBack();
  }
  throw $exception;
}
finally {
  \Drupal::currentUser()->setAccount($account);
}
