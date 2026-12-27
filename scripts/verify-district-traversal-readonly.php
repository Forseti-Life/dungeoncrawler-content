<?php

/**
 * @file
 * Read-only production proof for editor-authority traversal repairs.
 *
 * Usage: drush php:script verify-district-traversal-readonly.php -- <dungeon_id>:<version_id> [...]
 *
 * For each published version this loads the stored copy package (or builds it
 * from the version payload when absent), then runs the copy service's own
 * read-only verification helpers (no campaign rows are written):
 *  - canonicalBorderIngresses() from the package cell index;
 *  - isPassableTerrain()/reachableTraversalCells() from the package entry;
 *  - canonical connections touching the source at the same world/level.
 */

use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Geometry\H3SpatialHelper;

$args = array_values(array_filter(array_map('strval', $extra ?? []), static fn(string $v): bool => $v !== ''));
if ($args === []) {
  fwrite(STDERR, "usage: verify-district-traversal-readonly.php -- <dungeon_id>:<version_id> [...]\n");
  exit(2);
}

/** @var \Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService $copy */
$copy = \Drupal::service('dungeoncrawler_content.published_district_copy');
$db = \Drupal::database();

$ref = new ReflectionClass(PublishedDistrictCopyService::class);
$mBorder = $ref->getMethod('canonicalBorderIngresses');
$mReach = $ref->getMethod('reachableTraversalCells');
$mPass = $ref->getMethod('isPassableTerrain');
$mCells = $ref->getMethod('traversalCells');
foreach ([$mBorder, $mReach, $mPass, $mCells] as $m) {
  $m->setAccessible(TRUE);
}

$out = [];
foreach ($args as $arg) {
  [$dungeon_id, $version_id] = array_pad(explode(':', $arg, 2), 2, '');
  $row = [
    'dungeon_id' => $dungeon_id,
    'version_id' => $version_id,
  ];
  $version = $db->select('dungeoncrawler_content_dungeon_versions', 'v')
    ->fields('v')
    ->condition('version_id', $version_id)
    ->execute()
    ->fetchAssoc();
  if (!$version || (string) ($version['dungeon_id'] ?? '') !== $dungeon_id) {
    $row['error'] = 'version_not_found';
    $out[] = $row;
    continue;
  }
  $row['version'] = (string) ($version['version'] ?? '');
  $row['payload_hash'] = (string) ($version['payload_hash'] ?? '');
  $row['status'] = (string) ($version['status'] ?? '');
  $payload = $version['dungeon_payload'] ?? NULL;
  $aggregate = is_string($payload) ? json_decode($payload, TRUE) : $payload;
  if (!is_array($aggregate)) {
    $row['error'] = 'payload_invalid';
    $out[] = $row;
  }
  $row['entry_h3_index_res14'] = strtolower((string) ($aggregate['metadata']['district_start_location']['tactical_hex_id'] ?? ''));
  $row['start_location'] = $aggregate['metadata']['district_start_location'] ?? NULL;

  // Package: prefer the stored copy package payload; else build from version.
  $pkg = NULL;
  $pkg_source = 'none';
  try {
    $source = $copy->loadPublishedSource(['dungeon_id' => $dungeon_id, 'version_id' => $version_id]);
    if (is_array($source)) {
      $pkg = $source;
      $pkg_source = 'stored';
    }
  }
  catch (\Throwable $e) {
    $row['load_source_error'] = $e->getMessage();
  }
  if (!is_array($pkg)) {
    try {
      $published = $copy->loadPublishedByTuple(
        (string) ($aggregate['metadata']['world_id'] ?? ''),
        (int) ($aggregate['metadata']['level_id'] ?? 0),
        (string) ($aggregate['metadata']['district_h3_index_res10'] ?? ''),
        10,
      );
      $pkg = $published;
      $pkg_source = 'tuple';
    }
    catch (\Throwable $e) {
      $row['load_tuple_error'] = $e->getMessage();
    }
  }
  $row['package_source'] = $pkg_source;
  if (is_array($pkg)) {
    $row['package_version_id'] = $pkg['source_version_id'] ?? ($pkg['version_id'] ?? NULL);
    $row['package_hash'] = $pkg['package_hash'] ?? NULL;
    $layout = $pkg['room_row']['layout_data'] ?? [];
    $district = $pkg['district'] ?? [];
    $cells = $mCells->invoke($copy, $layout, is_array($district) ? $district : []);
    $row['cell_count'] = count($cells);
    $entry = strtolower(trim((string) ($pkg['entry_h3_index_res14'] ?? '')));
    $row['package_entry_h3'] = $entry;
    if ($entry === '' || !isset($cells[$entry])) {
      $row['error'] = 'entry_missing_in_package_cells';
    }
    else {
      $row['entry_terrain'] = $cells[$entry]['terrain_type'] ?? NULL;
      $row['entry_passable'] = (bool) $mPass->invoke($copy, (string) ($cells[$entry]['terrain_type'] ?? ''));
      $reachable = $mReach->invoke($copy, $cells, $entry);
      $row['reachable_count'] = count($reachable);
      $borders = $mBorder->invoke($copy, 0, 'readonly', $cells);
      $row['border_ingresses'] = $borders;
      $row['border_unreachable'] = [];
      foreach ($borders as $ingress) {
        if (!isset($reachable[$ingress])) {
          $row['border_unreachable'][] = $ingress . ':' . (string) ($cells[$ingress]['terrain_type'] ?? 'missing') . '@' . (string) ($cells[$ingress]['elevation_ft'] ?? '?');
        }
      }
      // Canonical connections touching the source at the same world/level.
      $conn_unreachable = [];
      $conn_checked = 0;
      if ($db->schema()->tableExists('dungeoncrawler_content_connections')) {
        $world_id = (string) ($pkg['world_id'] ?? $aggregate['metadata']['world_id'] ?? '');
        $level_id = (int) ($pkg['level_id'] ?? $aggregate['metadata']['level_id'] ?? 0);
        $rows = $db->select('dungeoncrawler_content_connections', 'c')
          ->fields('c')
          ->condition('dungeon_id', $dungeon_id)
          ->condition('to_dungeon_id', NULL, 'IS NOT NULL')
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $c) {
          $direction = strtolower(trim((string) ($c['direction'] ?? 'bidirectional')));
          if ($direction !== '' && $direction !== 'bidirectional' && $direction !== 'one_way') {
            continue;
          }
          if ($world_id !== '' && trim((string) ($c['world_id'] ?? '')) !== '' && trim((string) $c['world_id']) !== $world_id) {
            continue;
          }
          $from_level = isset($c['from_level_id']) ? (int) $c['from_level_id'] : NULL;
          $to_level = isset($c['to_level_id']) ? (int) $c['to_level_id'] : NULL;
          if ($from_level !== NULL && $from_level !== $level_id) {
            continue;
          }
          if ($to_level !== NULL && $to_level !== $level_id) {
            continue;
          }
          $from_h3 = strtolower(trim((string) ($c['from_h3_index_res14'] ?? '')));
          if ($from_h3 === '') {
            continue;
          }
          $conn_checked++;
          if (isset($cells[$from_h3]) && !isset($reachable[$from_h3])) {
            $conn_unreachable[] = (string) $c['connection_id'] . ':' . $from_h3;
          }
        }
      }
      $row['connections_checked'] = $conn_checked;
      $row['connection_unreachable'] = $conn_unreachable;
      $row['verifier_pass'] = $row['entry_passable']
        && $row['border_unreachable'] === []
        && $conn_unreachable === [];
    }
  }
  $out[] = $row;
}

print json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
