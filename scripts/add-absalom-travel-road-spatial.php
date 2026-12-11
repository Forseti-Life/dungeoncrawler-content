<?php

$account = \Drupal::currentUser()->getAccount();
$transaction = NULL;

try {
  $uid = (int) getenv('INTRO_STORYLINE_UID');
  $editor = \Drupal\user\Entity\User::load($uid);
  if (!$editor || !$editor->hasPermission('edit canonical dungeoncrawler dungeons')) {
    throw new \RuntimeException('absalom_stair_authorized_editor_required');
  }
  \Drupal::currentUser()->setAccount($editor);

  $database = \Drupal::database();
  $transaction = $database->startTransaction();
  $uuid = \Drupal::service('uuid');
  $room_editor = \Drupal::service('dungeoncrawler_content.room_editor');

  $latitude = 30.2672;
  $longitude = -97.7431;
  $anchor = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::latLngToH3Index($latitude, $longitude, 14);
  $origin = [
    'latitude' => $latitude,
    'longitude' => $longitude,
  ];

  $room_anchor_versions = [];
  foreach ([['room_id' => 'absalom-city-district-streets', 'name' => 'Absalom City District Streets'], ['room_id' => 'absalom-sewer-district-ground', 'name' => 'Absalom Sewer District Ground']] as $room_spec) {
    $draft = $room_editor->createDraft((string) $room_spec['room_id'], NULL, TRUE);
    $draft_id = (string) $draft['draft_id'];
    $revision = (int) $draft['revision'];
    $base = (string) $draft['base_version_id'];
    $command = [
      'command_id' => $uuid->generate(),
      'expected_revision' => $revision,
      'type' => 'set_room_metadata',
      'payload' => [
        'changes' => [
          'metadata' => [
            'district_footprint_anchor' => $anchor,
            'district_world_id' => 'Forseti',
          ],
        ],
      ],
      'issued_at' => gmdate(DATE_RFC3339),
    ];
    $result = $room_editor->applyCommand($draft_id, $command);
    $revision = (int) ($result['draft']['revision'] ?? $revision + 1);
    $published = $room_editor->publish($draft_id, [
      'expected_revision' => $revision,
      'expected_base_version_id' => $base,
      'version' => '1.4.0',
    ]);
    $room_anchor_versions[$room_spec['room_id']] = (string) $published['published_version_id'];
  }

  $district_ids = [
    'tpl_dungeon_absalom_city' => 0,
    'tpl_dungeon_absalom_sewer_district' => -1,
  ];
  foreach ($district_ids as $dungeon_id => $level_id) {
    $draft_row = $database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['draft_id', 'revision', 'dungeon_payload'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('status', 'published')
      ->orderBy('revision', 'DESC')
      ->execute()
      ->fetchAssoc();
    if (!$draft_row) {
      throw new \RuntimeException('absalom_district_draft_missing:' . $dungeon_id);
    }
    $payload = json_decode((string) $draft_row['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $payload['metadata']['h3_origin'] = $origin;
    $payload['metadata']['world_id'] = 'Forseti';
    $payload['metadata']['level_id'] = $level_id;
    $payload['metadata']['map_context_id'] = 'absalom';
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
      ->condition('revision', (int) $draft_row['revision'])
      ->execute();
  }

  echo json_encode([
    'anchor' => $anchor,
    'room_anchor_versions' => $room_anchor_versions,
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
