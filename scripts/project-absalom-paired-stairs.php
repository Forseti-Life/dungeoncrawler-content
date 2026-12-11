<?php

$database = \Drupal::database();
$uuid = \Drupal::service('uuid');
$uid = (int) \Drupal::currentUser()->id();

foreach ([
  'tpl_dungeon_absalom_city',
  'tpl_dungeon_absalom_sewer_district',
] as $dungeon_id) {
  $draft_row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
    ->fields('d', ['draft_id', 'revision', 'dungeon_payload'])
    ->condition('dungeon_id', $dungeon_id)
    ->condition('status', 'published')
    ->orderBy('revision', 'DESC')
    ->execute()
    ->fetchAssoc();
  if (!$draft_row) {
    throw new \RuntimeException('absalom_canonical_draft_missing:' . $dungeon_id);
  }
  $payload = json_decode((string) $draft_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  $payload_json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $payload_hash = hash('sha256', $payload_json);
  $version_id = $uuid->generate();

  $database->update('dungeoncrawler_content_dungeons')
    ->fields([
      'name' => (string) ($payload['name'] ?? $dungeon_id),
      'description' => (string) ($payload['description'] ?? ''),
      'theme' => (string) ($payload['theme'] ?? 'urban'),
      'dungeon_data' => $payload_json,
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
      'version' => '1.5.0',
      'schema_version' => 'canonical-dungeon-v1',
      'dungeon_payload' => $payload_json,
      'payload_hash' => $payload_hash,
      'catalog_version' => (string) ($payload['metadata']['catalog_version'] ?? $payload_hash),
      'publication_note' => 'Gilded Tankard outside staircase paired across Absalom levels 0 and -1.',
      'source' => 'dungeon_editor',
      'published_by' => $uid,
      'published_at' => time(),
    ])
    ->execute();

  echo json_encode([
    'dungeon_id' => $dungeon_id,
    'version_id' => $version_id,
  ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
