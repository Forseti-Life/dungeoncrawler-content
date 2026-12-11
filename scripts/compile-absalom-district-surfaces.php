<?php

$database = \Drupal::database();
$uid = (int) \Drupal::currentUser()->id();
$uuid = \Drupal::service('uuid');

foreach (['tpl_dungeon_absalom_city', 'tpl_dungeon_absalom_sewer_district'] as $dungeon_id) {
  $draft_row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
    ->fields('d', ['draft_id', 'revision', 'dungeon_payload'])
    ->condition('dungeon_id', $dungeon_id)
    ->condition('status', 'published')
    ->orderBy('revision', 'DESC')
    ->execute()
    ->fetchAssoc();
  if (!$draft_row) {
    throw new \RuntimeException('absalom_surface_draft_missing:' . $dungeon_id);
  }
  $payload = json_decode((string) $draft_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);

  $rooms_by_placement = [];
  foreach ((array) ($payload['room_placements'] ?? []) as $placement) {
    $placement_id = (string) ($placement['placement_id'] ?? '');
    $version_id = (string) ($placement['version_id'] ?? '');
    $row = $database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['room_payload'])
      ->condition('version_id', $version_id)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      throw new \RuntimeException('absalom_surface_room_version_missing:' . $placement_id . ':' . $version_id);
    }
    $rooms_by_placement[$placement_id] = json_decode((string) $row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  }

  $payload_without_surface = $payload;
  unset($payload_without_surface['metadata']['compiled_surface']);
  $surface_seed = 'district-surface:' . $dungeon_id . ':' . json_encode($payload_without_surface, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $surface_id = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::stableUuid($surface_seed);
  $surface = \Drupal\dungeoncrawler_content\Service\Generation\DistrictSurfaceCompiler::compile(
    $payload,
    $rooms_by_placement,
    $surface_id,
  );
  $payload['metadata']['compiled_surface'] = $surface;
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

  $version_id = $uuid->generate();
  $database->update('dungeoncrawler_content_dungeons')
    ->fields([
      'name' => (string) ($payload['name'] ?? $dungeon_id),
      'description' => (string) ($payload['description'] ?? ''),
      'theme' => (string) ($payload['theme'] ?? 'urban'),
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
      'version' => '1.6.0',
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_payload' => $json,
      'payload_hash' => hash('sha256', $json),
      'catalog_version' => (string) ($payload['metadata']['catalog_version'] ?? hash('sha256', $json)),
      'publication_note' => 'Compiled Absalom district surface for campaign generation.',
      'source' => 'dungeon_editor',
      'published_by' => $uid,
      'published_at' => time(),
    ])
    ->execute();

  echo json_encode([
    'dungeon_id' => $dungeon_id,
    'surface_id' => $surface_id,
    'hex_count' => count($surface['hexes']),
    'version_id' => $version_id,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
