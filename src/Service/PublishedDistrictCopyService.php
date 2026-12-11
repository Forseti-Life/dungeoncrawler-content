<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Builds and copies trusted published-district campaign snapshots.
 */
final class PublishedDistrictCopyService {

  public const PACKAGE_SCHEMA_VERSION = 'published-district-copy-package-v1';

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalRoomProjectionService $projection,
  ) {}

  /**
   * Build the campaign copy package while publishing the trusted district.
   *
   * @return array<string,mixed>
   *   Trusted campaign copy payload.
   */
  public function buildPackage(array $published): array {
    $aggregate = is_array($published['aggregate'] ?? NULL)
      ? $published['aggregate']
      : [];
    if (($aggregate['kind'] ?? NULL) !== 'district') {
      throw new \InvalidArgumentException('published_district_copy_requires_district');
    }
    $surface = is_array($aggregate['metadata']['compiled_surface'] ?? NULL)
      ? $aggregate['metadata']['compiled_surface']
      : [];
    $surface_id = trim((string) ($surface['surface_id'] ?? ''));
    $source_dungeon_id = trim((string) ($published['source']['dungeon_id'] ?? $aggregate['dungeon_id'] ?? ''));
    $source_version_id = trim((string) ($published['source']['version_id'] ?? $published['version_row']['version_id'] ?? ''));
    if ($source_dungeon_id === '' || $source_version_id === '' || $surface_id === '') {
      throw new \RuntimeException('published_district_copy_package_identity_invalid');
    }
    $surface = $this->withCanonicalH3($source_dungeon_id, $surface);

    $entrance_placements = array_values(array_filter(
      (array) ($aggregate['room_placements'] ?? []),
      static fn(mixed $placement): bool => is_array($placement) && !empty($placement['is_level_entrance']),
    ));
    if (count($entrance_placements) !== 1) {
      throw new \RuntimeException('published_district_copy_entrance_invalid:' . $source_dungeon_id);
    }
    $entrance_source = $entrance_placements[0];
    $identity = [
      'placement_id' => $surface_id,
      'room_id' => $source_dungeon_id,
      'version_id' => $source_version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
    ];
    $runtime = $this->projection->buildRuntimeRoom([
      'room_id' => $source_dungeon_id,
      'room_version_id' => $source_version_id,
      'room_payload' => $surface,
      'row' => [
        'room_id' => $source_dungeon_id,
        'version_id' => $source_version_id,
        'version' => (string) ($published['version_row']['version'] ?? ''),
      ],
    ], [
      'runtime_room_id' => $surface_id,
      'placement' => $identity,
      'source_kind' => 'published_dungeon',
    ]);
    $layout = is_array($runtime['_layout_data'] ?? NULL) ? $runtime['_layout_data'] : [];
    $contents = is_array($runtime['_contents_data'] ?? NULL) ? $runtime['_contents_data'] : [];
    if ($layout === [] || $contents === []) {
      throw new \RuntimeException('published_district_copy_projection_invalid:' . $source_dungeon_id);
    }
    $contents['_source']['kind'] = 'published_district_copy';
    $layout['metadata']['campaign_source']['h3_normalization'] = H3SpatialHelper::NATIVE_H3_LEVEL_SPACE;
    $layout['metadata']['district_surface'] = [
      'schema_version' => (string) ($surface['schema_version'] ?? ''),
      'entrance_group_id' => (string) ($surface['entrance_group_id'] ?? ''),
      'groups' => array_values((array) ($surface['groups'] ?? [])),
    ];
    unset($runtime['_layout_data'], $runtime['_contents_data'], $runtime['_environment_tags']);
    $runtime['metadata'] = $layout['metadata'];
    $runtime['entities'] = $this->staticEntities($contents, $surface_id);

    $entry_hex = $this->entryHex($surface);
    $map_data = [
      'schema_version' => '1.0.0',
      'source_schema_version' => (string) ($aggregate['schema_version'] ?? ''),
      'campaign_id' => 0,
      'dungeon_id' => $source_dungeon_id,
      'source_dungeon_id' => $source_dungeon_id,
      'source_version_id' => $source_version_id,
      'active_room_id' => $surface_id,
      'current_room_id' => $surface_id,
      'level_id' => $source_dungeon_id,
      'depth' => (int) ($aggregate['depth'] ?? 0),
      'theme' => $this->theme($aggregate),
      'custom_theme' => $this->theme($aggregate),
      'name' => (string) ($aggregate['name'] ?? ''),
      'flavor_text' => (string) ($aggregate['description'] ?? ''),
      'is_persistent' => TRUE,
      'hex_map' => [
        'map_id' => $source_dungeon_id,
        'name' => (string) ($aggregate['name'] ?? ''),
        'hex_size_ft' => 5,
        'orientation' => 'flat-top',
        'connections' => [],
        'regions' => [],
        'metadata' => [
          'generated_by' => 'published_district_copy',
          'source_dungeon_id' => $source_dungeon_id,
          'source_version_id' => $source_version_id,
          'source_version' => (string) ($published['version_row']['version'] ?? ''),
          'is_finalized' => TRUE,
          'canonical_metadata' => is_array($aggregate['metadata'] ?? NULL) ? $aggregate['metadata'] : [],
        ],
      ],
      'rooms' => [$runtime],
      'entities' => $runtime['entities'],
      'connections' => [],
    ];

    return [
      'schema_version' => self::PACKAGE_SCHEMA_VERSION,
      'source_dungeon_id' => $source_dungeon_id,
      'source_version_id' => $source_version_id,
      'source_version' => (string) ($published['version_row']['version'] ?? ''),
      'surface_id' => $surface_id,
      'entry_h3_index_res14' => $entry_hex['h3_index_res14'],
      'entry_q' => $entry_hex['q'],
      'entry_r' => $entry_hex['r'],
      'name' => (string) ($aggregate['name'] ?? ''),
      'description' => (string) ($aggregate['description'] ?? ''),
      'theme' => $this->theme($aggregate),
      'world_id' => is_string($aggregate['metadata']['world_id'] ?? NULL) ? $aggregate['metadata']['world_id'] : NULL,
      'level_id' => is_int($aggregate['metadata']['level_id'] ?? NULL) ? $aggregate['metadata']['level_id'] : NULL,
      'map_context_id' => is_string($aggregate['metadata']['map_context_id'] ?? NULL) ? $aggregate['metadata']['map_context_id'] : NULL,
      'published' => [
        'source' => (array) ($published['source'] ?? []),
        'version_row' => [
          'version_id' => $source_version_id,
          'version' => (string) ($published['version_row']['version'] ?? ''),
        ],
        'aggregate' => $aggregate,
        'entrance_placement' => [
          'placement_id' => $surface_id,
          'room_id' => (string) ($entrance_source['room_id'] ?? $source_dungeon_id),
          'tags' => array_values((array) ($entrance_source['tags'] ?? [])),
        ],
      ],
      'room_row' => [
        'room_id' => $surface_id,
        'name' => (string) ($runtime['name'] ?? $surface_id),
        'description' => (string) ($runtime['description'] ?? ''),
        'environment_tags' => array_values((array) ($runtime['_environment_tags'] ?? $layout['metadata']['tags'] ?? [])),
        'layout_data' => $layout,
        'contents_data' => $contents,
        'source_room_id' => $source_dungeon_id,
      ],
      'map_data' => $map_data,
    ];
  }

  /**
   * Store the package beside the immutable published version.
   *
   * @return array<string,mixed>
   *   Stored trusted campaign copy payload.
   */
  public function storePublishedPackage(array $published, int $published_at): array {
    $package = $this->buildPackage($published);
    $encoded = json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $this->database->merge('dungeoncrawler_content_district_copy_packages')
      ->keys(['version_id' => $package['source_version_id']])
      ->fields([
        'dungeon_id' => $package['source_dungeon_id'],
        'package_payload' => $encoded,
        'world_id' => $package['world_id'],
        'level_id' => $package['level_id'],
        'map_context_id' => $package['map_context_id'],
        'published_at' => $published_at,
      ])
      ->execute();
    return $package;
  }

  /**
   * Load a trusted package, or indicate that the source is not a district.
   *
   * @return array<string,mixed>|null
   *   Trusted package, or NULL for a non-district source.
   */
  public function loadPublishedSource(array $source): ?array {
    $dungeon_id = trim((string) ($source['dungeon_id'] ?? ''));
    $requested_version = trim((string) ($source['version_id'] ?? ''));
    if ($dungeon_id === '') {
      return NULL;
    }
    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['published_version_id'])
      ->condition('dungeon_id', $dungeon_id);
    $row = $query->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($row) !== 1) {
      return NULL;
    }
    $version_id = $requested_version !== ''
      ? $requested_version
      : trim((string) ($row[0]['published_version_id'] ?? ''));
    if ($version_id === '' || ($requested_version === '' && $version_id !== trim((string) $row[0]['published_version_id']))) {
      return NULL;
    }
    $package_row = $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['package_payload'])
      ->condition('version_id', $version_id)
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($package_row) === 1) {
      $package = json_decode((string) $package_row[0]['package_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $published = $package['published'];
      $published['source'] = array_replace($published['source'], $source);
      $published['source']['version_id'] = $version_id;
      $package['published'] = $published;
      return $package;
    }

    $version = $this->database->select('dungeoncrawler_content_dungeon_versions', 'v')
      ->fields('v', ['dungeon_payload'])
      ->condition('dungeon_id', $dungeon_id)
      ->condition('version_id', $version_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($version) !== 1) {
      throw new \RuntimeException('published_district_copy_source_missing:' . $dungeon_id);
    }
    $payload = json_decode((string) $version[0]['dungeon_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (($payload['kind'] ?? NULL) !== 'district') {
      return NULL;
    }
    throw new \RuntimeException('published_district_copy_package_missing:' . $version_id);
  }

  /**
   * Directly copy one trusted district package into a campaign.
   *
   * @return array<string,mixed>
   *   Copied campaign district identities.
   */
  public function copyIntoCampaign(int $campaign_id, string $runtime_dungeon_id, array $package, int $timestamp): array {
    $runtime_dungeon_id = trim($runtime_dungeon_id);
    if ($campaign_id <= 0 || $runtime_dungeon_id === '') {
      throw new \InvalidArgumentException('published_district_copy_target_invalid');
    }
    $source_dungeon_id = (string) $package['source_dungeon_id'];
    $surface_id = (string) $package['surface_id'];
    $room_row = $package['room_row'];
    $layout = $room_row['layout_data'];
    $contents = $room_row['contents_data'];
    $map_data = $package['map_data'];
    $map_data['campaign_id'] = $campaign_id;
    $map_data['dungeon_id'] = $runtime_dungeon_id;
    $map_data['level_id'] = $runtime_dungeon_id;
    $map_data['hex_map']['map_id'] = $runtime_dungeon_id;
    $room = is_array($map_data['rooms'][0] ?? NULL) ? $map_data['rooms'][0] : [];
    if ($room === [] || (string) ($room['room_id'] ?? '') !== $surface_id) {
      throw new \RuntimeException('published_district_copy_room_invalid:' . $source_dungeon_id);
    }
    $room['metadata']['campaign_source']['campaign_copy'] = TRUE;
    $room['metadata']['campaign_source']['source_version_id'] = (string) $package['source_version_id'];
    $map_data['rooms'] = [$room];
    $this->database->insert('dc_campaign_districts')
      ->fields([
        'campaign_id' => $campaign_id,
        'room_id' => $surface_id,
        'name' => (string) $room_row['name'],
        'description' => (string) $room_row['description'],
        'environment_tags' => json_encode(
          array_values((array) $room_row['environment_tags']),
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ),
        'layout_data' => json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'contents_data' => json_encode($contents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'source_room_id' => (string) $room_row['source_room_id'],
        'created' => $timestamp,
        'updated' => $timestamp,
      ])
      ->execute();
    $this->database->insert('dc_campaign_district_states')
      ->fields([
        'campaign_id' => $campaign_id,
        'room_id' => $surface_id,
        'is_cleared' => 0,
        'fog_state' => json_encode([
          'visibility' => 'initial',
          'discovered_hexes' => [],
          'source_kind' => 'published_district_copy',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'last_visited' => $timestamp,
        'updated' => $timestamp,
      ])
      ->execute();
    $this->database->insert('dc_campaign_maps')
      ->fields([
        'campaign_id' => $campaign_id,
        'dungeon_id' => $runtime_dungeon_id,
        'name' => (string) $package['name'],
        'description' => (string) $package['description'],
        'theme' => (string) $package['theme'],
        'dungeon_data' => json_encode($map_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'source_dungeon_id' => $source_dungeon_id,
        'world_id' => $package['world_id'],
        'level_id' => $package['level_id'],
        'map_context_id' => $package['map_context_id'],
        'created' => $timestamp,
        'updated' => $timestamp,
      ])
      ->execute();
    $this->copyH3Rows(
      $source_dungeon_id,
      $runtime_dungeon_id,
      $surface_id,
      (string) $package['entry_h3_index_res14'],
      $timestamp,
    );

    return [
      'runtime_dungeon_id' => $runtime_dungeon_id,
      'active_room_id' => $surface_id,
      'room' => $room,
      'rooms' => [$room],
      'rooms_by_placement_id' => array_fill_keys(
        array_column((array) ($package['published']['aggregate']['room_placements'] ?? []), 'placement_id'),
        $room,
      ),
      'launch_slice_room_ids' => [$surface_id],
      'canonical_graph_version' => (string) $package['source_version_id'],
      'campaign_graph_version' => 'campaign-copy:' . $runtime_dungeon_id,
    ];
  }

  /**
   * Copy canonical H3 rows into one campaign dungeon namespace.
   */
  private function copyH3Rows(
    string $source_dungeon_id,
    string $runtime_dungeon_id,
    string $surface_id,
    string $entry_h3,
    int $timestamp,
  ): void {
    $this->database->query(
      'INSERT INTO {dungeoncrawler_content_h3_room_anchors}
        (dungeon_id, room_id, h3_resolution, h3_index, center_latitude, center_longitude, reference_q, reference_r, hex_size_meters, metadata, created, updated)
       SELECT :runtime_dungeon, :surface_id, h3_resolution, h3_index, center_latitude, center_longitude, source_q, source_r, NULL, metadata, :created, :updated
       FROM {dungeoncrawler_content_h3_room_cells}
       WHERE dungeon_id = :source_dungeon
         AND h3_index = :entry_h3
         AND cell_role = :cell_role
         AND h3_resolution = :resolution
       ORDER BY id ASC
       LIMIT 1',
      [
        ':runtime_dungeon' => $runtime_dungeon_id,
        ':surface_id' => $surface_id,
        ':source_dungeon' => $source_dungeon_id,
        ':entry_h3' => $entry_h3,
        ':cell_role' => 'room_hex',
        ':resolution' => 14,
        ':created' => $timestamp,
        ':updated' => $timestamp,
      ],
    );
    $anchor_count = (int) $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->condition('room_id', $surface_id)
      ->condition('h3_index', $entry_h3)
      ->countQuery()
      ->execute()
      ->fetchField();
    if ($anchor_count !== 1) {
      throw new \RuntimeException('published_district_copy_h3_entry_missing:' . $source_dungeon_id);
    }
    $this->database->query(
      'INSERT INTO {dungeoncrawler_content_h3_room_cells}
        (dungeon_id, room_id, cell_role, h3_resolution, h3_index, h3_chunk_res11, source_q, source_r, center_latitude, center_longitude, metadata, created, updated)
       SELECT :runtime_dungeon, :surface_id, cell_role, h3_resolution, h3_index,
              MIN(h3_chunk_res11), source_q, source_r,
              MIN(center_latitude), MIN(center_longitude), MIN(metadata), :created, :updated
       FROM {dungeoncrawler_content_h3_room_cells}
       WHERE dungeon_id = :source_dungeon
         AND cell_role = :cell_role
         AND h3_resolution = :resolution
       GROUP BY cell_role, h3_resolution, h3_index, source_q, source_r',
      [
        ':runtime_dungeon' => $runtime_dungeon_id,
        ':surface_id' => $surface_id,
        ':source_dungeon' => $source_dungeon_id,
        ':cell_role' => 'room_hex',
        ':resolution' => 14,
        ':created' => $timestamp,
        ':updated' => $timestamp,
      ],
    );
    $inserted = (int) $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->condition('room_id', $surface_id)
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', 14)
      ->countQuery()
      ->execute()
      ->fetchField();
    if ($inserted <= 0) {
      throw new \RuntimeException('published_district_copy_h3_rows_missing:' . $source_dungeon_id);
    }
  }

  /**
   * Build static district actor entities.
   *
   * @return array<int,array<string,mixed>>
   *   Static entities embedded in the trusted campaign baseline.
   */
  private function staticEntities(array $contents, string $room_id): array {
    $entities = [];
    foreach (['npcs', 'creatures'] as $bucket) {
      foreach ((array) ($contents[$bucket] ?? []) as $entry) {
        if (!is_array($entry)) {
          continue;
        }
        $snapshot = is_array($entry['definition_snapshot']['payload'] ?? NULL)
          ? $entry['definition_snapshot']['payload']
          : [];
        $state = is_array($snapshot['state_data'] ?? NULL) ? $snapshot['state_data'] : [];
        $position = is_array($entry['position'] ?? NULL) ? $entry['position'] : [];
        $content_id = trim((string) ($entry['content_id'] ?? ''));
        $name = trim((string) ($snapshot['display_name'] ?? $state['name'] ?? $content_id));
        $role = trim((string) ($state['role'] ?? ($bucket === 'creatures' ? 'enemy' : 'npc')));
        $instance_id = trim((string) ($entry['instance_id'] ?? ''));
        if ($content_id === '' || $instance_id === '') {
          throw new \RuntimeException('published_district_copy_actor_placement_invalid');
        }
        $entities[] = [
          'entity_type' => 'npc',
          'instance_id' => $instance_id,
          'entity_instance_id' => $instance_id,
          'entity_ref' => [
            'content_type' => 'npc',
            'content_id' => $content_id,
          ],
          'placement' => [
            'room_id' => $room_id,
            'hex' => [
              'q' => (int) ($position['q'] ?? 0),
              'r' => (int) ($position['r'] ?? 0),
              'h3_index_res14' => (string) ($position['h3_index_res14'] ?? ''),
            ],
            'h3_index_res14' => (string) ($position['h3_index_res14'] ?? ''),
            'orientation' => (int) ($entry['orientation'] ?? 0),
          ],
          'state' => [
            'active' => TRUE,
            'metadata' => [
              'display_name' => $name,
              'name' => $name,
              'role' => $role,
              'team' => $bucket === 'creatures' ? 'enemy' : 'neutral',
              'portrait_url' => (string) ($state['portrait'] ?? ''),
              'setting_state' => TRUE,
              'spawn_policy' => 'published_district_copy',
              'source_character_id' => 0,
            ],
            'character_data' => $state,
          ],
        ];
      }
    }
    return $entities;
  }

  /**
   * Resolve the compiled surface entrance H3 cell.
   *
   * @return array{q:int,r:int,h3_index_res14:string}
   *   Entrance coordinates and H3 identity.
   */
  private function entryHex(array $surface): array {
    $entrance_group_id = trim((string) ($surface['entrance_group_id'] ?? ''));
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (!is_array($group) || (string) ($group['group_id'] ?? '') !== $entrance_group_id) {
        continue;
      }

      $entry = is_array($group['entry_hex'] ?? NULL) ? $group['entry_hex'] : [];
      foreach ((array) ($surface['hexes'] ?? []) as $hex) {
        if (!is_array($hex)
          || (int) ($hex['q'] ?? -999999) !== (int) ($entry['q'] ?? -999998)
          || (int) ($hex['r'] ?? -999999) !== (int) ($entry['r'] ?? -999998)) {
          continue;
        }
        $h3 = trim((string) ($hex['h3_index_res14'] ?? ''));
        if ($h3 === '') {
          break;
        }
        return [
          'q' => (int) $hex['q'],
          'r' => (int) $hex['r'],
          'h3_index_res14' => $h3,
        ];
      }
      break;
    }
    throw new \RuntimeException('published_district_copy_entry_hex_invalid');
  }

  /**
   * Attach publication-time canonical H3 values to an older compiled surface.
   *
   * @return array<string,mixed>
   *   Surface with canonical H3 values.
   */
  private function withCanonicalH3(string $source_dungeon_id, array $surface): array {
    $rows = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['source_q', 'source_r', 'h3_index', 'center_latitude', 'center_longitude'])
      ->condition('dungeon_id', $source_dungeon_id)
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', 14)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $by_coordinate = [];
    foreach ($rows as $row) {
      $key = (int) $row['source_q'] . ':' . (int) $row['source_r'];
      $by_coordinate[$key] ??= $row;
    }
    foreach ((array) ($surface['hexes'] ?? []) as $index => $hex) {
      if (!is_array($hex)) {
        continue;
      }
      $mapped = $by_coordinate[(int) ($hex['q'] ?? 0) . ':' . (int) ($hex['r'] ?? 0)] ?? NULL;
      if (!is_array($mapped)) {
        continue;
      }
      $surface['hexes'][$index]['h3_index_res14'] = strtolower(trim((string) $mapped['h3_index']));
      $surface['hexes'][$index]['h3_index'] = strtolower(trim((string) $mapped['h3_index']));
      $surface['hexes'][$index]['lat'] = $mapped['center_latitude'];
      $surface['hexes'][$index]['lng'] = $mapped['center_longitude'];
    }
    foreach ((array) ($surface['placements'] ?? []) as $index => $placement) {
      if (!is_array($placement) || !is_array($placement['anchor_hex'] ?? NULL)) {
        continue;
      }
      $mapped = $by_coordinate[(int) ($placement['anchor_hex']['q'] ?? 0) . ':' . (int) ($placement['anchor_hex']['r'] ?? 0)] ?? NULL;
      if (is_array($mapped)) {
        $surface['placements'][$index]['anchor_hex']['h3_index_res14'] = strtolower(trim((string) $mapped['h3_index']));
      }
    }
    return $surface;
  }

  /**
   * Resolve the published district campaign theme.
   *
   * @return string
   *   Campaign theme.
   */
  private function theme(array $aggregate): string {
    $theme = trim((string) ($aggregate['metadata']['theme'] ?? ''));
    return $theme !== '' ? $theme : 'authored';
  }

}
