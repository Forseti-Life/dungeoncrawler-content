<?php

$database = \Drupal::database();

foreach ([
  'tpl_dungeon_absalom_city' => [
    'placement_id' => '598dda24-beaa-45eb-a1f2-0d9a8f32433c',
    'room_id' => 'new-room-911beefd',
    'version_id' => '44f16c62-f15f-4b59-be4f-d1e4867f4867',
  ],
  'tpl_dungeon_absalom_sewer_district' => [
    'placement_id' => 'f18e9fa4-130f-4336-9478-461a0c201bc5',
    'room_id' => 'new-room-4d791f53',
    'version_id' => '8b430356-b582-4dbe-9658-eb7d97c9c480',
  ],
] as $dungeon_id => $ground) {
  $row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
    ->fields('d', ['draft_id', 'revision', 'dungeon_payload'])
    ->condition('dungeon_id', $dungeon_id)
    ->condition('status', 'published')
    ->orderBy('revision', 'DESC')
    ->execute()
    ->fetchAssoc();
  if (!$row) {
    throw new \RuntimeException('absalom_ground_draft_missing:' . $dungeon_id);
  }
  $payload = json_decode((string) $row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  foreach ((array) ($payload['room_placements'] ?? []) as &$placement) {
    if ((string) ($placement['placement_id'] ?? '') === $ground['placement_id']) {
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

  $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $next = (int) $row['revision'] + 1;
  $database->update('dungeoncrawler_content_dungeon_editor_drafts')
    ->fields([
      'revision' => $next,
      'dungeon_payload' => $json,
      'payload_hash' => hash('sha256', $json),
      'updated_at' => time(),
    ])
    ->condition('draft_id', (string) $row['draft_id'])
    ->execute();

  echo json_encode([
    'dungeon_id' => $dungeon_id,
    'revision' => $next,
  ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
