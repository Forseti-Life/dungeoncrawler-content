<?php

$database = \Drupal::database();
$uid = (int) \Drupal::currentUser()->id();
$uuid = \Drupal::service('uuid');

$districts = [
  'tpl_dungeon_absalom_city' => [
    'name' => 'Absalom City',
    'description' => 'Absalom City level 0 district surface.',
    'theme' => 'urban',
    'level_id' => 0,
    'placements' => [
      [
        'placement_id' => '598dda24-beaa-45eb-a1f2-0d9a8f32433c',
        'room_id' => 'new-room-911beefd',
        'version_id' => 'e1ff7b2a-a53d-4b92-a1d1-7455fda2ed95',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'Absalom City District Ground',
        'is_level_entrance' => FALSE,
        'tags' => [],
      ],
      [
        'placement_id' => '2cc95822-d3a3-491b-a40c-52bc8cb10d36',
        'room_id' => 'tavern_entrance',
        'version_id' => 'b56491a5-987e-4999-9b44-76253d1c90b6',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'The Gilded Tankard',
        'is_level_entrance' => TRUE,
        'tags' => [],
      ],
      [
        'placement_id' => 'ddc632d7-14ba-4a9a-8831-4238818003de',
        'room_id' => 'gilded_tankard_cellar_nook',
        'version_id' => 'c0b564d1-2239-4135-ae20-26224fe7dfb0',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'The Gilded Tankard Cellar Nook',
        'is_level_entrance' => FALSE,
        'tags' => [],
      ],
    ],
  ],
  'tpl_dungeon_absalom_sewer_district' => [
    'name' => 'Absalom Sewer District',
    'description' => 'Absalom Sewer District level -1 district surface.',
    'theme' => 'city',
    'level_id' => -1,
    'placements' => [
      [
        'placement_id' => 'f18e9fa4-130f-4336-9478-461a0c201bc5',
        'room_id' => 'new-room-4d791f53',
        'version_id' => '408dc8d0-db55-40db-b958-4d749e427137',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'Absalom Sewer District Ground',
        'is_level_entrance' => FALSE,
        'tags' => [],
      ],
      [
        'placement_id' => '313cf7c3-f353-41aa-98a4-770e35861616',
        'room_id' => 'tpl_room_absalom_sewers_cisterns',
        'version_id' => '62da91fd-359d-4269-8076-5144edb95faf',
        'origin' => ['q' => 0, 'r' => 0],
        'rotation_steps' => 0,
        'label' => 'The Sewers & Cisterns',
        'is_level_entrance' => TRUE,
        'tags' => [],
      ],
    ],
  ],
];

foreach ($districts as $dungeon_id => $district) {
  $rooms_by_placement = [];
  foreach ($district['placements'] as $placement) {
    $row = $database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['room_payload'])
      ->condition('room_id', (string) $placement['room_id'])
      ->condition('version_id', (string) $placement['version_id'])
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      throw new \RuntimeException('absalom_flat_room_missing:' . $placement['room_id'] . ':' . $placement['version_id']);
    }
    $rooms_by_placement[(string) $placement['placement_id']] = json_decode(
      (string) $row['room_payload'],
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
  }

  $payload = [
    'schema_version' => 'canonical-dungeon-v1',
    'dungeon_id' => $dungeon_id,
    'name' => $district['name'],
    'description' => $district['description'],
    'depth' => 1,
    'theme' => $district['theme'],
    'hex_grid' => [
      'orientation' => 'flat-top',
      'hex_size_ft' => 5,
      'origin' => ['q' => 0, 'r' => 0],
      'coordinate_system' => 'axial',
    ],
    'room_placements' => $district['placements'],
    'port_links' => [],
    'regions' => [],
    'metadata' => [
      'tags' => $district['level_id'] === 0
        ? ['absalom', 'city', 'flat_tactical_district']
        : ['absalom', 'sewer', 'flat_tactical_district'],
      'catalog_version' => hash('sha256', 'flat-tactical-district-v1'),
      'h3_origin' => [
        'latitude' => 30.267431469643753,
        'longitude' => -97.7435829145241,
      ],
      'world_id' => 'Forseti',
      'level_id' => $district['level_id'],
      'ceiling_height_ft' => $district['level_id'] === 0 ? 1000 : 15,
      'map_context_id' => 'absalom',
      'provenance' => [
        'source' => 'dungeon_editor',
        'flat_tactical_district' => TRUE,
      ],
    ],
    'kind' => 'district',
  ];

  $surface_seed = 'district-surface:' . $dungeon_id . ':flat-r10-v1';
  $surface_id = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::stableUuid($surface_seed);
  $payload['metadata']['compiled_surface'] = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::compile(
    $payload,
    $rooms_by_placement,
    $surface_id,
  );
  $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $payload_hash = hash('sha256', $json);
  $version_id = $uuid->generate();

  $database->update('dungeoncrawler_content_dungeons')
    ->fields([
      'name' => $district['name'],
      'description' => $district['description'],
      'theme' => $district['theme'],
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
      'version' => '1.13.0',
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_payload' => $json,
      'payload_hash' => $payload_hash,
      'catalog_version' => $surface_id,
      'publication_note' => 'Flat 2401-hex R10 tactical district surface.',
      'source' => 'dungeon_editor',
      'published_by' => $uid,
      'published_at' => time(),
    ])
    ->execute();

  $draft = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
    ->fields('d', ['draft_id', 'revision', 'dungeon_payload'])
    ->condition('dungeon_id', $dungeon_id)
    ->condition('status', 'published')
    ->orderBy('revision', 'DESC')
    ->execute()
    ->fetchAssoc();
  if ($draft) {
    $next = (int) $draft['revision'] + 1;
    $database->update('dungeoncrawler_content_dungeon_editor_drafts')
      ->fields([
        'revision' => $next,
        'dungeon_payload' => $json,
        'payload_hash' => $payload_hash,
        'published_version_id' => $version_id,
        'updated_at' => time(),
      ])
      ->condition('draft_id', (string) $draft['draft_id'])
      ->execute();
  }

  echo json_encode([
    'dungeon_id' => $dungeon_id,
    'surface_id' => $surface_id,
    'hex_count' => count($payload['metadata']['compiled_surface']['hexes']),
    'version_id' => $version_id,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
