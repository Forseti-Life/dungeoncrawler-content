<?php

$database = \Drupal::database();
$uid = (int) \Drupal::currentUser()->id();
$uuid = \Drupal::service('uuid');

$repins = [
  'tpl_dungeon_absalom_city' => [
    'placement_id' => '598dda24-beaa-45eb-a1f2-0d9a8f32433c',
    'room_id' => 'new-room-911beefd',
    'version_id' => 'e1ff7b2a-a53d-4b92-a1d1-7455fda2ed95',
  ],
  'tpl_dungeon_absalom_sewer_district' => [
    'placement_id' => 'f18e9fa4-130f-4336-9478-461a0c201bc5',
    'room_id' => 'new-room-4d791f53',
    'version_id' => '408dc8d0-db55-40db-b958-4d749e427137',
  ],
];

foreach ($repins as $dungeon_id => $ground) {
  $identity = $database->select('dungeoncrawler_content_dungeons', 'd')
    ->fields('d', ['published_version_id'])
    ->condition('dungeon_id', $dungeon_id)
    ->execute()
    ->fetchAssoc();
  $published_version_id = (string) ($identity['published_version_id'] ?? '');
  $version_row = $database->select('dungeoncrawler_content_dungeon_versions', 'v')
    ->fields('v', ['dungeon_payload'])
    ->condition('dungeon_id', $dungeon_id)
    ->condition('version_id', $published_version_id)
    ->execute()
    ->fetchAssoc();

  if (!$version_row) {
    $draft_row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['dungeon_payload'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('status', 'published')
      ->orderBy('revision', 'DESC')
      ->execute()
      ->fetchAssoc();
    if (!$draft_row) {
      throw new \RuntimeException('absalom_pin_source_missing:' . $dungeon_id);
    }
    $payload = json_decode((string) $draft_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  }
  else {
    $payload = json_decode((string) $version_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  }

  foreach ((array) ($payload['room_placements'] ?? []) as &$placement) {
    $legacy_room_id = $dungeon_id === 'tpl_dungeon_absalom_city'
      ? 'absalom-city-district-streets'
      : 'absalom-sewer-district-ground';
    if ((string) ($placement['placement_id'] ?? '') === $ground['placement_id']
      || (string) ($placement['room_id'] ?? '') === $legacy_room_id) {
      $placement['room_id'] = $ground['room_id'];
      $placement['version_id'] = $ground['version_id'];
      $placement['origin'] = ['q' => 0, 'r' => 0];
      $placement['label'] = 'District Ground';
    }
  }
  unset($placement);
  $payload['metadata']['h3_origin'] = [
    'latitude' => 30.267431469643753,
    'longitude' => -97.7435829145241,
  ];
  $payload['metadata']['world_id'] = 'Forseti';
  $payload['metadata']['level_id'] = $dungeon_id === 'tpl_dungeon_absalom_city' ? 0 : -1;
  $payload['metadata']['map_context_id'] = 'absalom';
  unset($payload['metadata']['compiled_surface']);

  $rooms_by_placement = [];
  foreach ((array) ($payload['room_placements'] ?? []) as $placement) {
    $placement_id = (string) ($placement['placement_id'] ?? '');
    $room_id = (string) ($placement['room_id'] ?? '');
    $room_version_id = (string) ($placement['version_id'] ?? '');
    $room_row = $database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['room_payload'])
      ->condition('room_id', $room_id)
      ->condition('version_id', $room_version_id)
      ->execute()
      ->fetchAssoc();
    if (!$room_row) {
      throw new \RuntimeException('absalom_room_pin_missing:' . $dungeon_id . ':' . $placement_id . ':' . $room_id . ':' . $room_version_id);
    }
    $rooms_by_placement[$placement_id] = json_decode((string) $room_row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  }

  $surface_seed = 'district-surface:' . $dungeon_id . ':';
  $surface_id = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::stableUuid($surface_seed . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  $payload['metadata']['compiled_surface'] = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::compile(
    $payload,
    $rooms_by_placement,
    $surface_id,
  );

  $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $payload_hash = hash('sha256', $json);
  $new_version_id = $uuid->generate();

  $database->update('dungeoncrawler_content_dungeons')
    ->fields([
      'dungeon_data' => $json,
      'published_version_id' => $new_version_id,
      'publication_status' => 'published',
      'updated' => time(),
      'updated_by' => $uid,
    ])
    ->condition('dungeon_id', $dungeon_id)
    ->execute();

  $database->insert('dungeoncrawler_content_dungeon_versions')
    ->fields([
      'version_id' => $new_version_id,
      'dungeon_id' => $dungeon_id,
      'version' => '1.7.0',
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_payload' => $json,
      'payload_hash' => $payload_hash,
      'catalog_version' => (string) ($payload['metadata']['catalog_version'] ?? $payload_hash),
      'publication_note' => 'Repaired exact room pins and compiled Absalom district surface.',
      'source' => 'dungeon_editor',
      'published_by' => $uid,
      'published_at' => time(),
    ])
    ->execute();

  echo json_encode([
    'dungeon_id' => $dungeon_id,
    'published_version_id' => $new_version_id,
    'surface_id' => $surface_id,
  ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
