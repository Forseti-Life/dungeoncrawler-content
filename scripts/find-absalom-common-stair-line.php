<?php

$database = \Drupal::database();
$keys = [];
foreach (['absalom-city-district-streets', 'absalom-sewer-district-ground'] as $room_id) {
  $row = $database->select('dungeoncrawler_content_room_versions', 'v')
    ->fields('v', ['room_payload'])
    ->condition('room_id', $room_id)
    ->orderBy('published_at', 'DESC')
    ->execute()
    ->fetchAssoc();
  $payload = json_decode((string) $row['room_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
  $room_keys = [];
  foreach ((array) ($payload['hexes'] ?? []) as $hex) {
    $room_keys[(int) $hex['q'] . ':' . (int) $hex['r']] = TRUE;
  }
  $keys[$room_id] = $room_keys;
}

for ($r = -128; $r <= 128; $r++) {
  for ($q = -128; $q <= 128; $q++) {
    $city = $keys['absalom-city-district-streets'];
    $sewer = $keys['absalom-sewer-district-ground'];
    $match = TRUE;
    for ($i = 0; $i < 5; $i++) {
      $key = ($q + $i) . ':' . $r;
      if (!isset($city[$key]) || !isset($sewer[$key])) {
        $match = FALSE;
        break;
      }
    }
    if ($match) {
      echo json_encode(['q_start' => $q, 'r' => $r], JSON_UNESCAPED_SLASHES) . PHP_EOL;
      exit;
    }
  }
}

throw new \RuntimeException('absalom_common_stair_line_not_found');
