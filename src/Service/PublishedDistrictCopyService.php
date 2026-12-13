<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Builds and copies trusted published-district campaign snapshots.
 */
final class PublishedDistrictCopyService {

  public const PACKAGE_SCHEMA_VERSION = 'published-district-copy-package-v1';
  public const QUEUE_ID = 'dungeoncrawler_content.adjacent_district_copy';

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalRoomProjectionService $projection,
    private readonly QueueFactory $queueFactory,
    private readonly InventoryManagementService $inventory,
  ) {}

  /**
   * Campaign-owned storage identity; native H3 remains world/level qualified.
   */
  public function runtimeDistrictId(array $package, int $campaign_id): string {
    if ($campaign_id <= 0 || !is_string($package['world_id'] ?? NULL)
      || trim($package['world_id']) === '' || !is_int($package['level_id'] ?? NULL)
      || !is_string($package['source_dungeon_id'] ?? NULL)
      || trim($package['source_dungeon_id']) === '') {
      throw new \InvalidArgumentException('published_district_copy_identity_requires_campaign_world_level_source');
    }
    $entry_h3 = strtolower(trim((string) ($package['entry_h3_index_res14'] ?? '')));
    if ($entry_h3 === '') {
      throw new \RuntimeException('published_district_copy_entry_h3_invalid');
    }
    $district_id = H3SpatialHelper::h3CellParent($entry_h3, 10);
    if ($district_id === '') {
      throw new \RuntimeException('published_district_copy_district_h3_invalid');
    }
    $namespace = json_encode([
      $campaign_id,
      $package['world_id'],
      $package['level_id'],
      $package['source_dungeon_id'],
    ], JSON_THROW_ON_ERROR);
    return strtolower($district_id) . ':' . hash('sha256', $namespace);
  }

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
    $runtime_dungeon_id = $this->runtimeDistrictId($package, $campaign_id);
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('published_district_copy_target_invalid');
    }
    $source_dungeon_id = (string) $package['source_dungeon_id'];
    $surface_id = $runtime_dungeon_id;
    $existing = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($existing) > 1) {
      throw new \RuntimeException(sprintf(
        'Campaign %d has ambiguous district H3 identity %s.',
        $campaign_id,
        $runtime_dungeon_id,
      ));
    }
    if (count($existing) === 1) {
      if ($existing[0]['source_dungeon_id'] !== $source_dungeon_id
        || $existing[0]['world_id'] !== $package['world_id']
        || (int) $existing[0]['level_id'] !== $package['level_id']) {
        throw new \RuntimeException(sprintf(
          'Campaign %d copied district %s does not match source %s world %s level %d.',
          $campaign_id, $runtime_dungeon_id, $source_dungeon_id,
          $package['world_id'], $package['level_id'],
        ));
      }
      $h3_count = (int) $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
        ->condition('dungeon_id', $runtime_dungeon_id)
        ->condition('room_id', $surface_id)
        ->countQuery()->execute()->fetchField();
      $anchor_count = (int) $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')
        ->condition('dungeon_id', $runtime_dungeon_id)
        ->condition('room_id', $surface_id)
        ->countQuery()->execute()->fetchField();
      if ($h3_count > 0 && $anchor_count === 1) {
        return [
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'active_room_id' => $surface_id,
          'room' => array_replace(
            is_array($package['map_data']['rooms'][0] ?? NULL) ? $package['map_data']['rooms'][0] : [],
            ['room_id' => $surface_id],
          ),
          'rooms' => [],
          'rooms_by_placement_id' => [],
          'copied' => FALSE,
        ];
      }
      $this->database->delete('dungeoncrawler_content_h3_room_cells')
        ->condition('dungeon_id', $runtime_dungeon_id)->execute();
      $this->database->delete('dungeoncrawler_content_h3_room_anchors')
        ->condition('dungeon_id', $runtime_dungeon_id)->execute();
      $this->database->delete('dc_campaign_district_states')
        ->condition('campaign_id', $campaign_id)->condition('room_id', $surface_id)->execute();
      $this->database->delete('dc_campaign_districts')
        ->condition('campaign_id', $campaign_id)->condition('room_id', $surface_id)->execute();
      $this->database->delete('dc_campaign_maps')
        ->condition('campaign_id', $campaign_id)->condition('dungeon_id', $runtime_dungeon_id)->execute();
    }
    $room_row = $package['room_row'];
    $layout = $room_row['layout_data'];
    $contents = $room_row['contents_data'];
    $map_data = $package['map_data'];
    $map_data['campaign_id'] = $campaign_id;
    $map_data['dungeon_id'] = $runtime_dungeon_id;
    $map_data['level_id'] = $runtime_dungeon_id;
    $map_data['hex_map']['map_id'] = $runtime_dungeon_id;
    $room = is_array($map_data['rooms'][0] ?? NULL) ? $map_data['rooms'][0] : [];
    if ($room === [] || (string) ($room['room_id'] ?? '') !== (string) $package['surface_id']) {
      throw new \RuntimeException('published_district_copy_room_invalid:' . $source_dungeon_id);
    }
    $room['room_id'] = $surface_id;
    $room['metadata']['campaign_source']['campaign_copy'] = TRUE;
    $room['metadata']['campaign_source']['source_version_id'] = (string) $package['source_version_id'];
    $map_data['rooms'] = [$room];
    $map_data['active_room_id'] = $surface_id;
    $map_data['current_room_id'] = $surface_id;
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
    $this->inventory->initializeRoomItems($campaign_id, $surface_id, (array) ($contents['items'] ?? []), TRUE);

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
   * Queue every district directly connected to a copied campaign district.
   *
   * @return int
   *   Number of queued items.
   */
  public function queueAdjacentDistrictCopies(
    int $campaign_id,
    string $source_dungeon_id,
  ): int {
    $queued = $this->buildAdjacentCopyItems($campaign_id, $source_dungeon_id);
    $queue = $this->queueFactory->get(self::QUEUE_ID);
    foreach ($queued as $item) {
      $queue->createItem($item);
    }
    return count($queued);
  }

  /**
   * Materialize directly connected districts before campaign play begins.
   *
   * @return int
   *   Number of adjacent districts materialized or confirmed.
   */
  public function materializeAdjacentDistrictCopies(
    int $campaign_id,
    string $source_dungeon_id,
  ): int {
    $items = $this->buildAdjacentCopyItems($campaign_id, $source_dungeon_id);
    foreach ($items as $item) {
      $this->processAdjacentDistrictCopy($item);
    }
    return count($items);
  }

  /**
   * Build one deterministic adjacent-copy item per connected district.
   *
   * @return array<string,array<string,mixed>>
   */
  private function buildAdjacentCopyItems(
    int $campaign_id,
    string $source_dungeon_id,
  ): array {
    if ($campaign_id <= 0 || trim($source_dungeon_id) === '') {
      return [];
    }
    $source_dungeon_id = trim($source_dungeon_id);
    $source_maps = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'world_id', 'level_id', 'map_context_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('source_dungeon_id', $source_dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($source_maps) !== 1) {
      throw new \RuntimeException(sprintf(
        'Campaign %d requires one copied source district %s before adjacency preloading.',
        $campaign_id,
        $source_dungeon_id,
      ));
    }
    $source_map = $source_maps[0];
    $source_package_rows = $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['package_payload', 'world_id', 'level_id', 'map_context_id'])
      ->condition('dungeon_id', $source_dungeon_id)
      ->orderBy('published_at', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $adjacent_source_ids = [];
    $tuple_mode = FALSE;
    if (count($source_package_rows) === 1) {
      $source_package = json_decode((string) $source_package_rows[0]['package_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $tuple_mode = ($source_package['world_id'] ?? NULL) === $source_map['world_id']
        && ($source_package['level_id'] ?? NULL) === (int) $source_map['level_id']
        && ($source_package['map_context_id'] ?? NULL) === $source_map['map_context_id'];
      if ($tuple_mode) {
        $source_world = trim((string) (
          $source_map['world_id'] ?? $source_package_rows[0]['world_id'] ?? ''
        ));
        $source_context = trim((string) (
          $source_map['map_context_id'] ?? $source_package_rows[0]['map_context_id'] ?? ''
        ));
        $source_level = (int) ($source_map['level_id'] ?? $source_package_rows[0]['level_id'] ?? 0);
        if ($source_world !== '' && $source_context !== '') {
          $adjacent_levels = $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
            ->fields('p', ['dungeon_id', 'package_payload'])
            ->condition('world_id', $source_world)
            ->condition('map_context_id', $source_context)
            ->condition('level_id', [$source_level - 1, $source_level + 1], 'IN')
            ->orderBy('published_at', 'DESC')
            ->execute()
            ->fetchAll(\PDO::FETCH_ASSOC);
          foreach ($adjacent_levels as $adjacent_level) {
            $target_source_id = trim((string) ($adjacent_level['dungeon_id'] ?? ''));
            if ($target_source_id === '' || $target_source_id === $source_dungeon_id) {
              continue;
            }
            $adjacent_package = json_decode(
              (string) ($adjacent_level['package_payload'] ?? ''),
              TRUE,
              512,
              JSON_THROW_ON_ERROR,
            );
            $adjacent_source_ids[$target_source_id] = $this->runtimeDistrictId($adjacent_package, $campaign_id);
          }
        }
      }
    }
    $rows = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c', [
        'connection_id',
        'dungeon_id',
        'to_dungeon_id',
        'direction',
        'world_id',
        'from_level_id',
        'to_level_id',
        'from_h3_index_res14',
        'to_h3_index_res14',
      ])
      ->condition('to_dungeon_id', NULL, 'IS NOT NULL')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $queued = [];
    foreach ($rows as $row) {
      $from_source = trim((string) ($row['dungeon_id'] ?? ''));
      $to_source = trim((string) ($row['to_dungeon_id'] ?? ''));
      if ($from_source === $source_dungeon_id) {
        if ($tuple_mode && !isset($adjacent_source_ids[$to_source])) {
          continue;
        }
        $queued[$from_source . ':' . $to_source . ':' . (string) $row['connection_id']] = [
          'campaign_id' => $campaign_id,
          'copied_source_dungeon_id' => $source_dungeon_id,
          'target_source_dungeon_id' => $to_source,
          'connection_id' => (string) $row['connection_id'],
        ];
      }
      elseif ($to_source === $source_dungeon_id
        && strtolower(trim((string) ($row['direction'] ?? 'bidirectional'))) === 'bidirectional') {
        if ($tuple_mode && !isset($adjacent_source_ids[$from_source])) {
          continue;
        }
        $queued[$from_source . ':' . $to_source . ':' . (string) $row['connection_id']] = [
          'campaign_id' => $campaign_id,
          'copied_source_dungeon_id' => $source_dungeon_id,
          'target_source_dungeon_id' => $from_source,
          'connection_id' => (string) $row['connection_id'],
        ];
      }
    }
    return $queued;
  }

  /**
   * Queue connected districts using a campaign runtime dungeon identity.
   *
   * @return int
   *   Number of queued items.
   */
  public function queueAdjacentDistrictCopiesForRuntime(
    int $campaign_id,
    string $runtime_dungeon_id,
  ): int {
    $runtime_dungeon_id = trim($runtime_dungeon_id);
    $rows = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['source_dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || trim((string) $rows[0]['source_dungeon_id']) === '') {
      throw new \RuntimeException(sprintf(
        'Campaign %d runtime district %s has no unique published source.',
        $campaign_id,
        $runtime_dungeon_id,
      ));
    }
    return $this->queueAdjacentDistrictCopies(
      $campaign_id,
      (string) $rows[0]['source_dungeon_id'],
    );
  }

  /**
   * Process one queued adjacent district copy.
   */
  public function processAdjacentDistrictCopy(array $item): void {
    $campaign_id = (int) ($item['campaign_id'] ?? 0);
    $copied_source = trim((string) ($item['copied_source_dungeon_id'] ?? ''));
    $target_source = trim((string) ($item['target_source_dungeon_id'] ?? ''));
    $connection_id = trim((string) ($item['connection_id'] ?? ''));
    if ($campaign_id <= 0 || $copied_source === '' || $target_source === '' || $connection_id === '') {
      throw new \InvalidArgumentException('Adjacent district copy queue payload is invalid.');
    }
    $connector = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('connection_id', $connection_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($connector) !== 1) {
      throw new \RuntimeException(sprintf(
        'Adjacent district copy connector %s is missing or ambiguous.',
        $connection_id,
      ));
    }
    $row = $connector[0];
    $from_source = trim((string) $row['dungeon_id']);
    $to_source = trim((string) $row['to_dungeon_id']);
    if (
      !in_array($copied_source, [$from_source, $to_source], TRUE)
      || !in_array($target_source, [$from_source, $to_source], TRUE)
      || $copied_source === $target_source
    ) {
      throw new \RuntimeException(sprintf(
        'Adjacent district copy connector %s does not match queued source identities.',
        $connection_id,
      ));
    }

    $target_runtime = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('source_dungeon_id', $target_source)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($target_runtime) > 1) {
      throw new \RuntimeException(sprintf(
        'Campaign %d has multiple copied districts for source %s.',
        $campaign_id,
        $target_source,
      ));
    }
    $target_package = $this->loadPublishedSource([
      'kind' => 'published_dungeon',
      'dungeon_id' => $target_source,
    ]);
    if (!is_array($target_package)) {
      throw new \RuntimeException('published_district_copy_target_not_district:' . $target_source);
    }
    if ($target_runtime === []) {
      $target_copy = $this->copyIntoCampaign(
        $campaign_id,
        '',
        $target_package,
        time(),
      );
      $target_runtime_dungeon_id = (string) $target_copy['runtime_dungeon_id'];
      $target_surface_id = (string) $target_copy['active_room_id'];
    }
    else {
      $target_runtime_dungeon_id = (string) $target_runtime[0]['dungeon_id'];
      $target_surface_id = $target_runtime_dungeon_id;
    }
    $this->alignCopiedDistrictH3Frame(
      $campaign_id,
      $target_runtime_dungeon_id,
      $target_surface_id,
      strtolower(trim((string) ($row['from_h3_index_res14'] ?? ''))),
      strtolower(trim((string) ($row['to_h3_index_res14'] ?? ''))),
      $from_source !== $copied_source,
    );

    $copied = $this->copiedDistrictForSource($campaign_id, $copied_source);
    $from_is_copied = $copied_source === $from_source;
    $from_runtime_dungeon_id = $from_is_copied
      ? $copied['runtime_dungeon_id']
      : $target_runtime_dungeon_id;
    $to_runtime_dungeon_id = $from_is_copied
      ? $target_runtime_dungeon_id
      : $copied['runtime_dungeon_id'];
    $from_surface_id = $from_is_copied
      ? $copied['surface_id']
      : $target_surface_id;
    $to_surface_id = $from_is_copied
      ? $target_surface_id
      : $copied['surface_id'];
    $now = time();
    $connection_fields = [
        'dungeon_id' => $from_runtime_dungeon_id,
        'to_dungeon_id' => $to_runtime_dungeon_id,
        'world_id' => $row['world_id'] ?? NULL,
        'from_level_id' => isset($row['from_level_id']) ? (int) $row['from_level_id'] : NULL,
        'to_level_id' => isset($row['to_level_id']) ? (int) $row['to_level_id'] : NULL,
        'from_room_id' => $from_surface_id,
        'to_room_id' => $to_surface_id,
        'from_hex_q' => isset($row['from_hex_q']) ? (int) $row['from_hex_q'] : NULL,
        'from_hex_r' => isset($row['from_hex_r']) ? (int) $row['from_hex_r'] : NULL,
        'to_hex_q' => isset($row['to_hex_q']) ? (int) $row['to_hex_q'] : NULL,
        'to_hex_r' => isset($row['to_hex_r']) ? (int) $row['to_hex_r'] : NULL,
        'from_h3_index_res14' => strtolower(trim((string) ($row['from_h3_index_res14'] ?? ''))),
        'to_h3_index_res14' => strtolower(trim((string) ($row['to_h3_index_res14'] ?? ''))),
        'direction' => (string) ($row['direction'] ?? 'bidirectional'),
        'kind' => (string) ($row['kind'] ?? 'stairs'),
        'state' => (string) ($row['state'] ?? $row['default_state'] ?? 'open'),
        'trap_data' => $row['trap_data'] ?? NULL,
        'lock_data' => $row['lock_data'] ?? NULL,
        'requirements_data' => $row['requirements_data'] ?? NULL,
        'description' => (string) ($row['description'] ?? ''),
        'travel_cost' => (int) ($row['travel_cost'] ?? 0),
        'is_discovered' => 1,
        'is_passable' => 1,
        'source_connection_id' => $connection_id,
        'updated' => $now,
      ];
    $existing_connection_id = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c', ['id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('connection_id', $connection_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($existing_connection_id !== FALSE) {
      $this->database->update('dc_campaign_connections')
        ->fields($connection_fields)
        ->condition('id', (int) $existing_connection_id)
        ->execute();
    }
    else {
      $this->database->insert('dc_campaign_connections')
        ->fields($connection_fields + [
          'campaign_id' => $campaign_id,
          'connection_id' => $connection_id,
          'created' => $now,
        ])
        ->execute();
    }
    $this->queueAdjacentDistrictCopies($campaign_id, $target_source);
  }

  /**
   * Normalize a copied adjacent district into the current world's H3 frame.
   */
  private function alignCopiedDistrictH3Frame(
    int $campaign_id,
    string $target_dungeon_id,
    string $target_surface_id,
    string $from_h3,
    string $to_h3,
    bool $reverse,
  ): void {
    if ($from_h3 === '' || $to_h3 === '') {
      return;
    }
    $source_anchor = $reverse ? $to_h3 : $from_h3;
    $target_anchor = $reverse ? $from_h3 : $to_h3;
    $rows = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['id', 'h3_index', 'source_q', 'source_r'])
      ->condition('dungeon_id', $target_dungeon_id)
      ->condition('room_id', $target_surface_id)
      ->condition('h3_resolution', 14)
      ->condition('cell_role', 'room_hex')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $normalized_by_coordinate = [];
    foreach ($rows as $row) {
      $old_h3 = strtolower((string) $row['h3_index']);
      $offset = H3SpatialHelper::h3CellOffset($target_anchor, $old_h3);
      $new_h3 = H3SpatialHelper::h3CellAtOffset($source_anchor, $offset['q'], $offset['r']);
      $normalized_by_coordinate[(int) $row['source_q'] . ':' . (int) $row['source_r']] = $new_h3;
      if ($new_h3 === $old_h3) {
        continue;
      }
      $this->database->update('dungeoncrawler_content_h3_room_cells')
        ->fields([
          'h3_index' => $new_h3,
          'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($new_h3, 11),
        ])
        ->condition('id', (int) $row['id'])
        ->execute();
    }
    $this->database->update('dungeoncrawler_content_h3_room_anchors')
      ->fields(['h3_index' => $source_anchor])
      ->condition('dungeon_id', $target_dungeon_id)
      ->condition('room_id', $target_surface_id)
      ->execute();

    $district = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['id', 'layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $target_surface_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($district)) {
      $layout = json_decode((string) $district['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      foreach ((array) ($layout['hexes'] ?? []) as $index => $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $new_h3 = $normalized_by_coordinate[(int) ($hex['q'] ?? 0) . ':' . (int) ($hex['r'] ?? 0)] ?? NULL;
        if (!is_string($new_h3) || $new_h3 === '') {
          continue;
        }
        $layout['hexes'][$index]['h3_index_res14'] = $new_h3;
        if (array_key_exists('h3_index', $hex)) {
          $layout['hexes'][$index]['h3_index'] = $new_h3;
        }
      }
      $this->database->update('dc_campaign_districts')
        ->fields(['layout_data' => json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
        ->condition('id', (int) $district['id'])
        ->execute();
    }
    $map = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $target_dungeon_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($map)) {
      $map_data = json_decode((string) $map['dungeon_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      foreach ((array) ($map_data['rooms'] ?? []) as $room_index => $map_room) {
        foreach ((array) ($map_room['hexes'] ?? []) as $hex_index => $map_hex) {
          if (!is_array($map_hex)) {
            continue;
          }
          $new_h3 = $normalized_by_coordinate[(int) ($map_hex['q'] ?? 0) . ':' . (int) ($map_hex['r'] ?? 0)] ?? NULL;
          if (!is_string($new_h3) || $new_h3 === '') {
            continue;
          }
          $map_data['rooms'][$room_index]['hexes'][$hex_index]['h3_index_res14'] = $new_h3;
          if (array_key_exists('h3_index', $map_hex)) {
            $map_data['rooms'][$room_index]['hexes'][$hex_index]['h3_index'] = $new_h3;
          }
        }
      }
      $this->database->update('dc_campaign_maps')
        ->fields(['dungeon_data' => json_encode($map_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
        ->condition('id', (int) $map['id'])
        ->execute();
    }
  }

  /**
   * Resolve one campaign runtime district copied from a canonical source.
   *
   * @return array{runtime_dungeon_id:string,surface_id:string}
   */
  private function copiedDistrictForSource(int $campaign_id, string $source_dungeon_id): array {
    $rows = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('source_dungeon_id', $source_dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) !== 1) {
      throw new \RuntimeException(sprintf(
        'Campaign %d requires one copied district for source %s; found %d.',
        $campaign_id,
        $source_dungeon_id,
        count($rows),
      ));
    }
    return [
      'runtime_dungeon_id' => (string) $rows[0]['dungeon_id'],
      'surface_id' => (string) $rows[0]['dungeon_id'],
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
    $this->database->delete('dungeoncrawler_content_h3_room_anchors')
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->condition('room_id', $surface_id)
      ->execute();
    $this->database->delete('dungeoncrawler_content_h3_room_cells')
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->condition('room_id', $surface_id)
      ->execute();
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
