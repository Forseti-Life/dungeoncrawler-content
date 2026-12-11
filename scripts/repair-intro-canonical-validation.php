<?php

$database = \Drupal::database();
$uuid = \Drupal::service('uuid');
$uid = (int) \Drupal::currentUser()->id();

$districts = [
  'tpl_dungeon_absalom_city' => [
    'name' => 'Absalom City',
    'description' => 'Absalom City level 0 district surface.',
    'theme' => 'urban',
    'level_id' => 0,
  ],
  'tpl_dungeon_absalom_sewer_district' => [
    'name' => 'Absalom Sewer District',
    'description' => 'Absalom Sewer District level -1 district surface.',
    'theme' => 'city',
    'level_id' => -1,
  ],
];

$room_ids = [
  'tpl_dungeon_absalom_city' => [
    '598dda24-beaa-45eb-a1f2-0d9a8f32433c' => ['room_id' => 'new-room-911beefd', 'version_id' => 'e1ff7b2a-a53d-4b92-a1d1-7455fda2ed95'],
    '2cc95822-d3a3-491b-a40c-52bc8cb10d36' => ['room_id' => 'tavern_entrance', 'version_id' => '26c13dc1-af8e-40de-a4c1-c669892b0ce2'],
    'ddc632d7-14ba-4a9a-8831-4238818003de' => ['room_id' => 'gilded_tankard_cellar_nook', 'version_id' => 'c0b564d1-2239-4135-ae20-26224fe7dfb0'],
  ],
  'tpl_dungeon_absalom_sewer_district' => [
    'f18e9fa4-130f-4336-9478-461a0c201bc5' => ['room_id' => 'new-room-4d791f53', 'version_id' => '408dc8d0-db55-40db-b958-4d749e427137'],
    '313cf7c3-f353-41aa-98a4-770e35861616' => ['room_id' => 'tpl_room_absalom_sewers_cisterns', 'version_id' => '0fa7cdcf-6f45-419d-8a7a-edba1780cede'],
  ],
];

foreach ($districts as $dungeon_id => $district) {
  $identity = $database->select('dungeoncrawler_content_dungeons', 'd')
    ->fields('d', ['dungeon_data', 'published_version_id'])
    ->condition('dungeon_id', $dungeon_id)
    ->execute()
    ->fetchAssoc();
  $payload = json_decode((string) ($identity['dungeon_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
  $payload['schema_version'] = 'canonical-dungeon-v1';
  $payload['dungeon_id'] = $dungeon_id;
  $payload['name'] = $district['name'];
  $payload['description'] = $district['description'];
  $payload['theme'] = $district['theme'];
  $payload['metadata'] = is_array($payload['metadata'] ?? NULL) ? $payload['metadata'] : [];
  $payload['metadata']['h3_origin'] = [
    'latitude' => 30.267431469643753,
    'longitude' => -97.7435829145241,
  ];
  $payload['metadata']['world_id'] = 'Forseti';
  $payload['metadata']['level_id'] = $district['level_id'];
  $payload['metadata']['map_context_id'] = 'absalom';
  unset($payload['metadata']['compiled_surface']);

  $rooms_by_placement = [];
  foreach ((array) ($payload['room_placements'] ?? []) as &$placement) {
    $placement_id = (string) ($placement['placement_id'] ?? '');
    if (!isset($room_ids[$dungeon_id][$placement_id])) {
      continue;
    }
    $room_id = $room_ids[$dungeon_id][$placement_id]['room_id'];
    $version_id = $room_ids[$dungeon_id][$placement_id]['version_id'];
    $placement['room_id'] = $room_id;
    $placement['version_id'] = $version_id;
    $room_row = $database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['room_payload'])
      ->condition('room_id', $room_id)
      ->condition('version_id', $version_id)
      ->execute()
      ->fetchAssoc();
    if (!$room_row) {
      throw new \RuntimeException('intro_canonical_room_pin_missing:' . $room_id . ':' . $version_id);
    }
    $rooms_by_placement[$placement_id] = json_decode((string) $room_row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  }
  unset($placement);

  $payload['port_links'] = [];
  if ($dungeon_id === 'tpl_dungeon_absalom_city') {
    $payload['port_links'][] = [
      'link_id' => $uuid->generate(),
      'from' => ['placement_id' => '2cc95822-d3a3-491b-a40c-52bc8cb10d36', 'port_id' => 'exit-1'],
      'to' => ['placement_id' => '598dda24-beaa-45eb-a1f2-0d9a8f32433c', 'port_id' => 'entry-1'],
      'kind' => 'hallway',
      'direction' => 'bidirectional',
      'default_state' => 'open',
      'travel_cost' => 0,
      'requirements' => [],
      'description' => 'Canonical Gilded Tankard ground link',
      'tags' => [],
    ];
  }
  else {
    $payload['port_links'][] = [
      'link_id' => $uuid->generate(),
      'from' => ['placement_id' => '313cf7c3-f353-41aa-98a4-770e35861616', 'port_id' => 'exit-1'],
      'to' => ['placement_id' => 'f18e9fa4-130f-4336-9478-461a0c201bc5', 'port_id' => 'entry-1'],
      'kind' => 'hallway',
      'direction' => 'bidirectional',
      'default_state' => 'open',
      'travel_cost' => 0,
      'requirements' => [],
      'description' => 'Canonical sewer ground link',
      'tags' => [],
    ];
  }

  $surface_seed = 'district-surface:' . $dungeon_id . ':';
  $surface_id = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::stableUuid(
    $surface_seed . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
  );
  $payload['metadata']['compiled_surface'] = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::compile(
    $payload,
    $rooms_by_placement,
    $surface_id,
  );

  $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $hash = hash('sha256', $json);
  $version_id = $uuid->generate();
  $database->update('dungeoncrawler_content_dungeons')
    ->fields([
      'dungeon_data' => $json,
      'published_version_id' => $version_id,
      'publication_status' => 'published',
      'updated' => time(),
      'updated_by' => $uid,
    ])
    ->condition('dungeon_id', $dungeon_id)
    ->execute();
  $database->insert('dungeoncrawler_content_dungeon_versions')
    ->fields([
      'version_id' => $version_id,
      'dungeon_id' => $dungeon_id,
      'version' => '1.7.6',
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_payload' => $json,
      'payload_hash' => $hash,
      'catalog_version' => (string) ($payload['metadata']['catalog_version'] ?? $hash),
      'publication_note' => 'Canonical introduction storyline district repair.',
      'source' => 'dungeon_editor',
      'published_by' => $uid,
      'published_at' => time(),
    ])
    ->execute();

  $database->update('dungeoncrawler_content_dungeon_editor_drafts')
    ->fields(['status' => 'archived'])
    ->condition('dungeon_id', $dungeon_id)
    ->condition('status', 'active')
    ->execute();

  echo json_encode(['dungeon_id' => $dungeon_id, 'published_version_id' => $version_id], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
