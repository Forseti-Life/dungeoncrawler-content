<?php

/**
 * @file
 * Backfills trusted campaign copy packages for published districts.
 */

declare(strict_types=1);

use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;

$database = \Drupal::database();
$copies = \Drupal::service('dungeoncrawler_content.published_district_copy');
if (!$copies instanceof PublishedDistrictCopyService) {
  throw new \RuntimeException('Published district copy services are unavailable.');
}

$query = $database->select('dungeoncrawler_content_dungeons', 'd');
$query->innerJoin(
  'dungeoncrawler_content_dungeon_versions',
  'v',
  'v.version_id = d.published_version_id',
);
$rows = $query
  ->fields('d', ['dungeon_id', 'published_version_id'])
  ->fields('v', ['version', 'dungeon_payload', 'published_at'])
  ->isNotNull('published_version_id')
  ->orderBy('d.dungeon_id')
  ->execute()
  ->fetchAll(\PDO::FETCH_ASSOC);
$written = 0;
foreach ($rows as $row) {
  $aggregate = json_decode(
    (string) ($row['dungeon_payload'] ?? ''),
    TRUE,
    512,
    JSON_THROW_ON_ERROR,
  );
  if (($aggregate['kind'] ?? NULL) !== 'district') {
    continue;
  }
  $published = [
    'source' => [
      'kind' => 'published_dungeon',
      'dungeon_id' => (string) $row['dungeon_id'],
      'version_id' => (string) $row['published_version_id'],
    ],
    'version_row' => [
      'version_id' => (string) $row['published_version_id'],
      'version' => (string) $row['version'],
      'published_at' => (int) $row['published_at'],
    ],
    'aggregate' => $aggregate,
  ];
  $copies->storePublishedPackage(
    $published,
    (int) $row['published_at'],
  );
  $written++;
  printf("Prepared trusted copy package for %s at %s\n",
    (string) $row['dungeon_id'],
    (string) $row['published_version_id'],
  );
}
printf("Prepared %d district copy package(s).\n", $written);
