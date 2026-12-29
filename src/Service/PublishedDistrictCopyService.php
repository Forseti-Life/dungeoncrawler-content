<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueFactory;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictCompileValidationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Builds and copies trusted published-district campaign snapshots.
 */
final class PublishedDistrictCopyService {

  public const PACKAGE_SCHEMA_VERSION = 'published-district-copy-package-v1';
  public const QUEUE_ID = 'dungeoncrawler_content.adjacent_district_copy';
  public const MATERIALIZATION_CACHE_KEY = 'published_district_copy_cache';
  public const MATERIALIZATION_CACHE_SCHEMA_VERSION = 'published-district-copy-cache-v1';
  /** Tables that are campaign runtime state even when namespaced by dungeon id. */
  private const CAMPAIGN_H3_TABLES = [
    'dungeoncrawler_content_h3_room_anchors',
    'dungeoncrawler_content_h3_room_cells',
  ];
  private const CAMPAIGN_CONNECTION_TABLE = 'dc_campaign_connections';

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalRoomProjectionService $projection,
    private readonly QueueFactory $queueFactory,
    private readonly InventoryManagementService $inventory,
    private readonly ConnectorDefinitionService $connectors,
  ) {}

  /**
   * Campaign-owned storage identity for a world, level, and H3 district.
   */
  public function runtimeDistrictId(array $package, int $campaign_id): string {
    if ($campaign_id <= 0 || !is_string($package['world_id'] ?? NULL)
      || trim($package['world_id']) === '' || !is_int($package['level_id'] ?? NULL)) {
      throw new \InvalidArgumentException('published_district_copy_identity_requires_campaign_world_level');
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
    ], JSON_THROW_ON_ERROR);
    return strtolower($district_id) . ':' . hash('sha256', $namespace);
  }

  /**
   * Read committed campaign district elevations for adjacent canon surfaces.
   *
   * @param list<string> $district_h3s
   *   Adjacent R10 district identities to read.
   *
   * @return array<string,mixed>
   *   Canon surface identity and H14 elevation facts.
   */
  public function campaignDistrictSurfaceCanon(
    int $campaign_id,
    string $world_id,
    int $level_id,
    array $district_h3s,
  ): array {
    if ($campaign_id <= 0 || trim($world_id) === '') {
      throw new \InvalidArgumentException('published_district_copy_canon_identity_invalid');
    }
    $requested = [];
    foreach ($district_h3s as $district_h3) {
      $normalized = strtolower(trim((string) $district_h3));
      if (H3SpatialHelper::h3CellResolution($normalized) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
        throw new \InvalidArgumentException('published_district_copy_canon_h3_invalid:' . $normalized);
      }
      $requested[$normalized] = TRUE;
    }
    ksort($requested, SORT_STRING);
    $result = [
      'campaign_id' => $campaign_id,
      'world_id' => trim($world_id),
      'level_id' => $level_id,
      'districts' => [],
      'hexes' => [],
    ];
    if ($requested === []) {
      return $result;
    }

    $rows = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'world_id', 'level_id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('world_id', trim($world_id))
      ->condition('level_id', $level_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $matches = [];
    foreach ($rows as $row) {
      try {
        $payload = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $exception) {
        $runtime_hint = strtolower(trim((string) strstr((string) ($row['dungeon_id'] ?? ''), ':', TRUE)));
        if ($runtime_hint !== '' && isset($requested[$runtime_hint])) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $runtime_hint . ':payload_invalid', 0, $exception);
        }
        continue;
      }
      $district = is_array($payload['district'] ?? NULL) ? $payload['district'] : [];
      $hexes = is_array($district['hexes'] ?? NULL) ? $district['hexes'] : [];
      $parents = [];
      foreach ($hexes as $hex) {
        $h3 = is_array($hex) ? strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))) : '';
        if ($h3 === '') {
          continue;
        }
        try {
          $parents[H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION)] = TRUE;
        }
        catch (\Throwable $exception) {
          continue;
        }
      }
      $matching = array_values(array_intersect(array_keys($parents), array_keys($requested)));
      if ($matching === []) {
        $runtime_hint = strtolower(trim((string) strstr((string) ($row['dungeon_id'] ?? ''), ':', TRUE)));
        if ($runtime_hint !== '' && isset($requested[$runtime_hint])) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $runtime_hint . ':district_hexes_missing');
        }
        continue;
      }
      foreach ($matching as $district_h3) {
        $matches[$district_h3][] = ['row' => $row, 'district' => $district];
      }
    }

    ksort($matches, SORT_STRING);
    foreach ($matches as $district_h3 => $entries) {
      if (count($entries) !== 1) {
        throw new \RuntimeException('forest_cave_canon_identity_ambiguous:' . $district_h3);
      }
      $entry = $entries[0];
      $row = $entry['row'];
      $district = $entry['district'];
      $surface_hexes = is_array($district['hexes'] ?? NULL) ? $district['hexes'] : [];
      $indexed = [];
      foreach ($surface_hexes as $hex) {
        if (!is_array($hex)) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':hex_invalid');
        }
        $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? '')));
        if ($h3 === '' || H3SpatialHelper::h3CellResolution($h3) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':h14_invalid');
        }
        try {
          $parent = H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION);
        }
        catch (\Throwable $exception) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':h14_parent_invalid', 0, $exception);
        }
        if ($parent !== $district_h3 || isset($indexed[$h3])) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':h14_identity');
        }
        $elevation = $hex['elevation_ft'] ?? NULL;
        if (!is_int($elevation) || $elevation % 5 !== 0
          || $elevation < -20 || $elevation > 20) {
          throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':elevation_invalid:' . $h3);
        }
        $terrain = strtolower(trim((string) ($hex['terrain_type'] ?? '')));
        $passable = DistrictCompileValidationService::hexIsPassable($hex);
        $indexed[$h3] = [
          'district_r10' => $district_h3,
          'elevation_ft' => $elevation,
          'terrain_type' => $terrain,
          'passable' => $passable,
          'locked' => $terrain === 'stairs',
          'lock_kind' => $terrain === 'stairs' ? 'stairs' : NULL,
        ];
      }
      $first_h3 = array_key_first($indexed);
      if (!is_string($first_h3) || $first_h3 === '') {
        throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':hexes_empty');
      }
      $expected = count(H3SpatialHelper::districtTacticalCells($first_h3));
      if ($expected !== 2401 || count($indexed) !== $expected) {
        throw new \RuntimeException('forest_cave_canon_surface_invalid:' . $district_h3 . ':footprint_count');
      }
      ksort($indexed, SORT_STRING);
      $result['districts'][$district_h3] = [
        'runtime_dungeon_id' => (string) ($row['dungeon_id'] ?? ''),
        'source_dungeon_id' => (string) ($row['source_dungeon_id'] ?? ''),
        'surface_id' => (string) ($district['surface_id'] ?? $district['district_id'] ?? $row['dungeon_id'] ?? ''),
        'hex_count' => count($indexed),
      ];
      foreach ($indexed as $h3 => $hex) {
        $result['hexes'][$h3] = $hex;
      }
    }
    ksort($result['hexes'], SORT_STRING);
    return $result;
  }

  /**
   * Build the campaign copy package while publishing the trusted district.
   *
   * @return array<string,mixed>
   *   Trusted campaign copy payload.
   */
  public function buildPackage(array $published, bool $campaign_generated = FALSE): array {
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
    if ($campaign_generated && (!is_int($aggregate['metadata']['generated_campaign_id'] ?? NULL)
      || $aggregate['metadata']['generated_campaign_id'] <= 0)) {
      throw new \RuntimeException('generated_district_campaign_identity_missing');
    }
    $entrance_placements = array_values(array_filter(
      (array) ($aggregate['room_placements'] ?? []),
      static fn(mixed $placement): bool => is_array($placement) && !empty($placement['is_level_entrance']),
    ));
    $entrance_source = count($entrance_placements) === 1
      ? $entrance_placements[0]
      : [
          'placement_id' => $surface_id,
          'room_id' => $source_dungeon_id,
          'tags' => [],
        ];
    $identity = [
      'placement_id' => $surface_id,
      'room_id' => $source_dungeon_id,
      'version_id' => $source_version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
    ];
    $runtime = $surface;
    $runtime['room_id'] = $surface_id;
    $runtime['source_room_id'] = $source_dungeon_id;
    $runtime['district_id'] = $surface_id;
    $runtime['source_dungeon_id'] = $source_dungeon_id;
    $runtime['source_version_id'] = $source_version_id;
    $runtime['campaign_id'] = 0;
    $runtime['world_id'] = is_string($aggregate['metadata']['world_id'] ?? NULL)
      ? $aggregate['metadata']['world_id']
      : '';
    $runtime['level_id'] = is_int($aggregate['metadata']['level_id'] ?? NULL)
      ? $aggregate['metadata']['level_id']
      : 0;
    $runtime['metadata'] = is_array($surface['metadata'] ?? NULL) ? $surface['metadata'] : [];
    $runtime['metadata']['campaign_source']['h3_normalization'] = H3SpatialHelper::NATIVE_H3_LEVEL_SPACE;
    $entry_hex = $this->entryHex($surface);
    $start_location = $this->startLocation($aggregate, $entry_hex);
    $entry_hex = $this->entryHexForStartLocation($surface, $start_location);
    $runtime['metadata']['district_start_location'] = $start_location;
    $placement_room_ids = [];
    foreach ((array) ($aggregate['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      $placement_room_id = trim((string) ($placement['location_id'] ?? $placement['room_id'] ?? ''));
      if ($placement_id !== '' && $placement_room_id !== '') {
        $placement_room_ids[$placement_id] = $placement_room_id;
      }
    }
    $groups = [];
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (!is_array($group)) {
        continue;
      }
      $group_id = trim((string) ($group['group_id'] ?? ''));
      if (trim((string) ($group['location_id'] ?? '')) === '' && $group_id !== '') {
        $group['location_id'] = $placement_room_ids[$group_id] ?? $group_id;
      }
      $groups[] = $group;
    }
    $runtime['metadata']['district_surface'] = [
      'schema_version' => (string) ($surface['schema_version'] ?? ''),
      'entrance_group_id' => (string) ($surface['entrance_group_id'] ?? ''),
      'groups' => $groups,
    ];
    if ($campaign_generated) {
      $runtime['metadata']['campaign_source']['canonical_scope'] = 'campaign_generated';
    }
    $contents = [
      '_source' => [
        'kind' => 'published_district_copy',
        'canonical_scope' => $campaign_generated ? 'campaign_generated' : 'published',
      ],
    ];

    $map_data = [
      'schema_version' => '1.0.0',
      'source_schema_version' => (string) ($aggregate['schema_version'] ?? ''),
      'campaign_id' => 0,
      'dungeon_id' => $source_dungeon_id,
      'source_dungeon_id' => $source_dungeon_id,
      'source_version_id' => $source_version_id,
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
      'district' => $runtime,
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
      'start_location' => $start_location,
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
        'environment_tags' => array_values((array) ($runtime['metadata']['tags'] ?? [])),
        'layout_data' => $runtime,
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
    $fields = [
      'dungeon_id' => $package['source_dungeon_id'],
      'package_payload' => $encoded,
      'world_id' => $package['world_id'],
      'level_id' => $package['level_id'],
      'map_context_id' => $package['map_context_id'],
      'published_at' => $published_at,
    ];
    $identity = self::packageDistrictIdentity($package);
    if ($identity !== NULL) {
      $fields += $identity;
    }
    $this->database->merge('dungeoncrawler_content_district_copy_packages')
      ->keys(['version_id' => $package['source_version_id']])
      ->fields($fields)
      ->execute();
    return $package;
  }

  /**
   * Derives the canonical R10 identity of a district package from its entry.
   *
   * @return array{district_h3:string,h3_resolution:int}|NULL
   *   Canonical R10 tuple, or NULL when the entry H3 cell is not valid R14.
   */
  public static function packageDistrictIdentity(array $package): ?array {
    $entry = strtolower(trim((string) ($package['entry_h3_index_res14'] ?? '')));
    if ($entry === '' || H3SpatialHelper::h3CellResolution($entry) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      return NULL;
    }
    $district = strtolower(H3SpatialHelper::h3CellParent($entry, H3SpatialHelper::DISTRICT_RESOLUTION));
    if (!preg_match('/^[0-9a-f]{15}$/D', $district)) {
      return NULL;
    }
    return [
      'district_h3' => $district,
      'h3_resolution' => H3SpatialHelper::DISTRICT_RESOLUTION,
    ];
  }

  /**
   * Loads the single current published package owning a world/level/R10 tuple.
   *
   * @return array<string,mixed>|NULL
   *   Trusted package, or NULL when no published package owns the tuple.
   *
   * @throws \RuntimeException
   *   When more than one current package claims the tuple.
   */
  public function loadPublishedByTuple(string $world_id, int $level_id, string $district_h3, int $h3_resolution = H3SpatialHelper::DISTRICT_RESOLUTION): ?array {
    $world_id = trim($world_id);
    $district_h3 = strtolower(trim($district_h3));
    if ($world_id === '' || $h3_resolution !== H3SpatialHelper::DISTRICT_RESOLUTION
      || !preg_match('/^[0-9a-f]{15}$/D', $district_h3)) {
      throw new \InvalidArgumentException('published_district_tuple_invalid');
    }
    $rows = $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
      ->fields('p', ['version_id', 'dungeon_id'])
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->condition('district_h3', $district_h3)
      ->condition('h3_resolution', $h3_resolution)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    $owners = array_values(array_unique(array_map(static fn(array $row): string => (string) $row['dungeon_id'], $rows)));
    if (count($rows) > 1) {
      throw new \RuntimeException(sprintf('published_district_tuple_conflict: tuple owned by [%s].', implode(', ', $owners)));
    }
    return $this->loadPublishedSource([
      'dungeon_id' => (string) $rows[0]['dungeon_id'],
      'version_id' => (string) $rows[0]['version_id'],
    ]);
  }

  /**
   * Normalizes district room identity and surface group locations on a package.
   *
   * @param array<string,mixed> $package
   *   Stored trusted package payload.
   *
   * @return array<string,mixed>
   *   Normalized package payload.
   */
  public function normalizePackageIdentity(array $package): array {
    $placement_room_ids = $this->placementRoomIdsFromPackage($package);
    $source_dungeon_id = trim((string) ($package['source_dungeon_id'] ?? ''));
    if (is_array($package['start_location'] ?? NULL) && is_array($package['room_row']['layout_data'] ?? NULL)) {
      $entry_hex = $this->entryHexForStartLocation($package['room_row']['layout_data'], $package['start_location']);
      $package['entry_h3_index_res14'] = $entry_hex['h3_index_res14'];
      $package['entry_q'] = $entry_hex['q'];
      $package['entry_r'] = $entry_hex['r'];
    }
    if (is_array($package['room_row']['layout_data'] ?? NULL)) {
      $package['room_row']['layout_data'] = $this->normalizeDistrictRuntime(
        $package['room_row']['layout_data'],
        $placement_room_ids,
        $source_dungeon_id,
      );
    }
    if (is_array($package['map_data']['district'] ?? NULL)) {
      $package['map_data']['district'] = $this->normalizeDistrictRuntime(
        $package['map_data']['district'],
        $placement_room_ids,
        $source_dungeon_id,
      );
    }
    return $package;
  }

  /**
   * Normalizes a runtime district payload's room identity and group locations.
   *
   * @param array<string,mixed> $runtime
   *   Runtime district payload.
   * @param array<string,string> $placement_room_ids
   *   Placement ID to authored room ID map.
   *
   * @return array<string,mixed>
   *   Normalized runtime district payload.
   */
  public function normalizeDistrictRuntime(array $runtime, array $placement_room_ids = [], string $default_source_room_id = ''): array {
    $surface_id = trim((string) ($runtime['surface_id'] ?? ''));
    $district_id = trim((string) ($runtime['district_id'] ?? ''));
    $room_id = trim((string) ($runtime['room_id'] ?? ''));
    if ($room_id === '') {
      $room_id = $district_id !== '' ? $district_id : $surface_id;
    }
    if ($room_id !== '') {
      $runtime['room_id'] = $room_id;
    }
    $source_room_id = trim((string) ($runtime['source_room_id'] ?? $runtime['source_dungeon_id'] ?? ''));
    if ($source_room_id === '') {
      $source_room_id = $default_source_room_id;
    }
    if ($source_room_id !== '') {
      $runtime['source_room_id'] = $source_room_id;
    }
    if (is_array($runtime['metadata']['district_surface']['groups'] ?? NULL)) {
      $groups = [];
      foreach ($runtime['metadata']['district_surface']['groups'] as $group) {
        if (is_array($group)) {
          $group_id = trim((string) ($group['group_id'] ?? ''));
          if (trim((string) ($group['location_id'] ?? '')) === '' && $group_id !== '') {
            $group['location_id'] = $placement_room_ids[$group_id] ?? $group_id;
          }
        }
        $groups[] = $group;
      }
      $runtime['metadata']['district_surface']['groups'] = $groups;
    }
    return $runtime;
  }

  /**
   * Extracts placement ID to authored room ID mappings from a package.
   *
   * @param array<string,mixed> $package
   *   Stored trusted package payload.
   *
   * @return array<string,string>
   *   Placement ID to authored room ID map.
   */
  public function placementRoomIdsFromPackage(array $package): array {
    $map = [];
    foreach ((array) ($package['published']['aggregate']['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      $room_id = trim((string) ($placement['location_id'] ?? $placement['room_id'] ?? ''));
      if ($placement_id !== '' && $room_id !== '') {
        $map[$placement_id] = $room_id;
      }
    }
    return $map;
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
      return $this->normalizePackageIdentity($package);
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
   * @param callable(callable():array):array|null $transaction_runner
   *   Optional transaction runner that invokes the copy callback and commits
   *   the job ledger receipt in the same transaction.
   *
   * @return array<string,mixed>
   *   Copied campaign district identities.
   */
  public function copyIntoCampaign(int $campaign_id, string $runtime_dungeon_id, array $package, int $timestamp, ?array $generated_surface = NULL, ?callable $transaction_runner = NULL): array {
    $transaction = $this->database->startTransaction();
    try {
      $copy = function () use ($campaign_id, $runtime_dungeon_id, $package, $timestamp, $generated_surface): array {
        return $this->copyIntoCampaignTransaction($campaign_id, $runtime_dungeon_id, $package, $timestamp, $generated_surface);
      };
      return $transaction_runner !== NULL
        ? $transaction_runner($copy)
        : $copy();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Refresh an existing campaign copy's static surface from a trusted source.
   *
   * Campaign-owned actors, objects, progress, and fog remain untouched.
   */
  public function refreshCampaignCopy(int $campaign_id, array $source): array {
    $package = $this->loadPublishedSource($source);
      if (!is_array($package)) {
        throw new \RuntimeException('published_district_copy_package_unavailable');
      }
      $runtime_dungeon_id = $this->runtimeDistrictId($package, $campaign_id);
      if ($campaign_id <= 0 || $runtime_dungeon_id === '') {
        throw new \InvalidArgumentException('published_district_copy_target_invalid');
      }
      $source_dungeon_id = trim((string) ($package['source_dungeon_id'] ?? ''));
      if ($source_dungeon_id === '') {
        throw new \InvalidArgumentException('published_district_copy_source_invalid');
      }
      $published_surface = $package['room_row']['layout_data'] ?? NULL;
      $published_hexes = is_array($published_surface['hexes'] ?? NULL)
        ? $published_surface['hexes']
        : [];
      if ($published_hexes === []) {
        throw new \RuntimeException('published_district_copy_surface_missing');
      }

      $transaction = $this->database->startTransaction();
      try {
        $map_rows = $this->database->select('dc_campaign_maps', 'm')
          ->fields('m', ['id', 'source_dungeon_id', 'world_id', 'level_id', 'dungeon_data'])
          ->condition('campaign_id', $campaign_id)
          ->condition('dungeon_id', $runtime_dungeon_id)
          ->range(0, 2)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        if (count($map_rows) !== 1) {
          throw new \RuntimeException('campaign_district_copy_missing:' . $campaign_id . ':' . $runtime_dungeon_id);
        }
        $map = json_decode((string) $map_rows[0]['dungeon_data'], TRUE, 512, JSON_THROW_ON_ERROR);
        $existing_surface = is_array($map['district'] ?? NULL) ? $map['district'] : [];
        if ((string) $map_rows[0]['source_dungeon_id'] !== $source_dungeon_id
          || (string) $map_rows[0]['world_id'] !== (string) ($package['world_id'] ?? '')
          || (int) $map_rows[0]['level_id'] !== (int) ($package['level_id'] ?? 0)) {
          throw new \RuntimeException('campaign_district_copy_source_mismatch');
        }

        $published_by_h3 = [];
        foreach ($published_hexes as $hex) {
          $h3 = strtolower(trim((string) (
            $hex['h3_index_res14']
            ?? $hex['h3_index']
            ?? ''
          )));
          if ($h3 === '') {
            throw new \RuntimeException('published_district_copy_h3_missing');
          }
          $published_by_h3[$h3] = $hex;
        }
        $seen = [];
        $updated_hexes = 0;
        foreach ((array) ($existing_surface['hexes'] ?? []) as $index => $existing_hex) {
          $h3 = strtolower(trim((string) (
            $existing_hex['h3_index_res14']
            ?? $existing_hex['h3_index']
            ?? ''
          )));
          if (!isset($published_by_h3[$h3])) {
            throw new \RuntimeException('campaign_district_copy_surface_h3_mismatch:' . $h3);
          }
          $published_hex = $published_by_h3[$h3];
          foreach (['q', 'r', 'terrain_type', 'elevation_ft', 'lighting'] as $field) {
            if (array_key_exists($field, $published_hex)) {
              $existing_surface['hexes'][$index][$field] = $published_hex[$field];
            }
          }
          $seen[$h3] = TRUE;
          $updated_hexes++;
        }
        if (count($seen) !== count($published_by_h3)) {
          throw new \RuntimeException('campaign_district_copy_surface_count_mismatch');
        }
        $source_version_id = (string) ($package['source_version_id'] ?? '');
        $existing_surface['source_version_id'] = $source_version_id;
        $existing_surface['metadata'] = is_array($existing_surface['metadata'] ?? NULL)
          ? $existing_surface['metadata']
          : [];
        $existing_surface['metadata']['campaign_source'] = is_array(
          $existing_surface['metadata']['campaign_source'] ?? NULL
        ) ? $existing_surface['metadata']['campaign_source'] : [];
        $existing_surface['metadata']['campaign_source']['source_version_id'] = $source_version_id;
        $map['district'] = $existing_surface;
        $map['source_version_id'] = $source_version_id;

        $district_rows = $this->database->select('dc_campaign_districts', 'd')
          ->fields('d', ['id', 'layout_data'])
          ->condition('campaign_id', $campaign_id)
          ->condition('room_id', $runtime_dungeon_id)
          ->range(0, 2)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        if (count($district_rows) !== 1) {
          throw new \RuntimeException('campaign_district_layout_copy_missing');
        }
        $now = time();
        $this->database->update('dc_campaign_districts')
          ->fields([
            'layout_data' => json_encode(
              $existing_surface,
              JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'updated' => $now,
          ])
          ->condition('id', $district_rows[0]['id'])
          ->execute();
        $this->database->update('dc_campaign_maps')
          ->fields([
            'dungeon_data' => json_encode(
              $map,
              JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'updated' => $now,
          ])
          ->condition('id', $map_rows[0]['id'])
          ->execute();
        return [
          'campaign_id' => $campaign_id,
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'source_version_id' => $source_version_id,
          'updated_hexes' => $updated_hexes,
          'copied' => FALSE,
          'refreshed' => TRUE,
        ];
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
  }

  public function copyIntoCampaignTransaction(int $campaign_id, string $runtime_dungeon_id, array $package, int $timestamp, ?array $generated_surface): array {
    $entry_h3 = trim((string) ($package['entry_h3_index_res14'] ?? ''));
    if (!is_string($package['source_version_id'] ?? NULL) || trim((string) $package['source_version_id']) === '') {
      $package['source_version_id'] = $entry_h3 !== '' ? 'surface:' . $entry_h3 : '';
    }
    if (!is_array($package['room_row']['layout_data'] ?? NULL) || $package['room_row']['layout_data'] === []
      || !is_array($package['room_row']['contents_data'] ?? NULL)) {
      $package = $this->normalizePackageIdentity($package);
    }
    if (!is_string($package['source_version_id'] ?? NULL) || trim((string) $package['source_version_id']) === '') {
      $package['source_version_id'] = $entry_h3 !== '' ? 'surface:' . $entry_h3 : '';
    }
    if ($generated_surface !== NULL
      && (($package['published']['aggregate']['metadata']['generated_campaign_id'] ?? NULL) !== $campaign_id
        || ($package['published']['aggregate']['metadata']['compiled_surface'] ?? NULL) !== $generated_surface)) {
      throw new \RuntimeException('generated_district_campaign_scope_invalid');
    }
    if ($runtime_dungeon_id === '') {
      $runtime_dungeon_id = $this->runtimeDistrictId($package, $campaign_id);
    }
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('published_district_copy_target_invalid');
    }
    $source_dungeon_id = $package['source_dungeon_id'] ?? NULL;
    if (!is_string($source_dungeon_id) || trim($source_dungeon_id) === '') {
      throw new \InvalidArgumentException('published_district_copy_source_invalid');
    }
    $surface_id = $runtime_dungeon_id;
    $existing = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'world_id', 'level_id', 'dungeon_data'])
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
      [$existing_payload, $existing_district] = $this->decodeStoredMap($existing[0]);
      if ($existing[0]['source_dungeon_id'] !== $source_dungeon_id
        || $existing[0]['world_id'] !== $package['world_id']
        || (int) $existing[0]['level_id'] !== $package['level_id']) {
        throw new \RuntimeException(sprintf(
          'Campaign %d copied district %s does not match source %s world %s level %d.',
          $campaign_id, $runtime_dungeon_id, $source_dungeon_id,
          $package['world_id'], $package['level_id'],
        ));
      }
      $existing_version_id = trim((string) (
        $existing_district['source_version_id']
        ?? $existing_payload['source_version_id']
        ?? ''
      ));
      $package_version_id = (string) $package['source_version_id'];
      $cache = $existing_district['metadata']['campaign_source']['materialization'] ?? NULL;
      $package_hash = $this->packageMaterializationHash($package);
      $cache_valid = $this->materializationCacheMatches($cache, $campaign_id, $runtime_dungeon_id, $package_version_id, $package_hash);
      if ($cache_valid) {
        return $this->reuseResult($runtime_dungeon_id, $surface_id, $existing_version_id, $package_version_id, TRUE);
      }
      if (!is_array($cache)) {
        // Legacy copies created before persistent materialization markers exist:
        // keep the historical single-read reuse path untouched.
        return $this->reuseResult($runtime_dungeon_id, $surface_id, $existing_version_id, $package_version_id, FALSE);
      }
      // Cache marker exists but does not match this exact package/campaign identity:
      // verify stored materialization against the stored copy payload, then refresh.
      $verify_package = $package;
      if ($existing_version_id !== '' && $existing_version_id !== $package_version_id) {
        $verify_package['source_version_id'] = $existing_version_id;
      }
      $existing_version = $existing_version_id !== '' ? $existing_version_id : $package_version_id;
      try {
        $stored_payload = $this->decodeStoredMap(['dungeon_data' => json_encode($existing_payload)])[0] ?? [];
        if (is_array($stored_payload['district']['hexes'] ?? NULL)) {
          $verify_package['room_row']['layout_data']['hexes'] = $stored_payload['district']['hexes'];
        }
        $this->assertMaterializedDistrict($campaign_id, $runtime_dungeon_id, $verify_package, FALSE);
      }
      catch (\Throwable $exception) {
        return [
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'district_id' => $surface_id,
          'source_version_id' => $existing_version,
          'package_version_id' => $package_version_id,
          'cache_hit' => FALSE,
          'version_mismatch' => TRUE,
          'verified' => FALSE,
          'connectors' => [],
          'copied' => FALSE,
          'error' => 'materialization_stale:' . $exception->getMessage(),
        ];
      }
      $existing_district['metadata'] = is_array($existing_district['metadata'] ?? NULL) ? $existing_district['metadata'] : [];
      $existing_district['metadata']['campaign_source'] = is_array($existing_district['metadata']['campaign_source'] ?? NULL)
        ? $existing_district['metadata']['campaign_source'] : [];
      $existing_district['metadata']['campaign_source']['materialization'] = $this->materializationCachePayload(
        $campaign_id,
        $runtime_dungeon_id,
        $existing_version,
        $this->packageMaterializationHash($package),
        $existing_version,
      );
      $existing_payload['district'] = $existing_district;
      $this->database->update('dc_campaign_maps')
        ->fields(['dungeon_data' => json_encode($existing_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $runtime_dungeon_id)
        ->execute();
      return $this->reuseResult($runtime_dungeon_id, $surface_id, $existing_version_id, $package_version_id, TRUE);
    }
    $room_row = $package['room_row'];
    $district = $room_row['layout_data'];
    $contents = $room_row['contents_data'];
    $map_data = $package['map_data'];
    $map_data['campaign_id'] = $campaign_id;
    $map_data['dungeon_id'] = $runtime_dungeon_id;
    $map_data['level_id'] = $runtime_dungeon_id;
    $map_data['hex_map']['map_id'] = $runtime_dungeon_id;
    $district['district_id'] = $surface_id;
    $district['room_id'] = $surface_id;
    $district['source_room_id'] = $source_dungeon_id;
    $district['campaign_id'] = $campaign_id;
    $district['world_id'] = $package['world_id'];
    $district['level_id'] = $package['level_id'];
    $district['metadata'] = is_array($district['metadata'] ?? NULL) ? $district['metadata'] : [];
    $district['metadata']['campaign_source']['campaign_copy'] = TRUE;
    $district['metadata']['campaign_source']['source_version_id'] = (string) $package['source_version_id'];
    $district['source_version_id'] = (string) $package['source_version_id'];
    $actor_surface = $district;
    foreach ((array) ($district['hexes'] ?? []) as $index => $hex) {
      if (is_array($hex['objects'] ?? NULL)) {
        $district['hexes'][$index]['objects'] = array_values(array_filter(
          $hex['objects'],
          static fn($object): bool => !is_array($object) || ($object['definition_ref']['family'] ?? NULL) !== 'actor',
        ));
      }
    }
    $map_data['district'] = $district;
    // A campaign district row already keyed by the runtime id is retained for
    // post-copy verification rather than duplicating the campaign-local row.
    $prior_districts = $this->database->select('dc_campaign_districts', 'd')
      ->fields('d', ['room_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $surface_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $prior_states = $this->database->select('dc_campaign_district_states', 's')
      ->fields('s', ['room_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $surface_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($prior_districts === []) {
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
        'layout_data' => json_encode($district, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'contents_data' => json_encode($contents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'source_room_id' => '',
        'created' => $timestamp,
        'updated' => $timestamp,
      ])
      ->execute();
    }
    if ($prior_states === []) {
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
    }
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
    $this->copySurfaceH3Rows($runtime_dungeon_id, $surface_id, $package, $district, $generated_surface !== NULL, $timestamp);
    $this->projection->instantiateDistrictActors($campaign_id, $actor_surface);
    $this->inventory->initializeRoomItems($campaign_id, $surface_id, (array) ($contents['items'] ?? []), TRUE);
    $connectors = $this->materializeDistrictConnectors($campaign_id, $runtime_dungeon_id, $source_dungeon_id, $package, $timestamp);
    $this->assertMaterializedDistrict($campaign_id, $runtime_dungeon_id, $package, $generated_surface !== NULL, $connectors);
    $cache = $this->materializationCachePayload(
      $campaign_id,
      $runtime_dungeon_id,
      (string) $package['source_version_id'],
      $this->packageMaterializationHash($package),
      (string) $package['source_version_id'],
    );
    $district['metadata']['campaign_source']['materialization'] = $cache;
    $map_data['district'] = $district;
    $this->database->update('dc_campaign_maps')
      ->fields([
        'dungeon_data' => json_encode($map_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'updated' => $timestamp,
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_dungeon_id)
      ->execute();
    $this->database->update('dc_campaign_districts')
      ->fields([
        'layout_data' => json_encode($district, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'updated' => $timestamp,
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $surface_id)
      ->execute();

    return [
      'runtime_dungeon_id' => $runtime_dungeon_id,
      'district_id' => $surface_id,
      'district' => $district,
      'source_version_id' => (string) $package['source_version_id'],
      'package_version_id' => (string) $package['source_version_id'],
      'cache_hit' => FALSE,
      'version_mismatch' => FALSE,
      'verified' => TRUE,
      'connectors' => $connectors['connections'],
      'copied' => TRUE,
    ];
  }

  /**
   * Copy the H3 cells pinned in the district package.
   */
  private function copySurfaceH3Rows(string $runtime_id, string $room_id, array $package, array $surface, bool $generated, int $timestamp): void {
    $entry = (string) $package['entry_h3_index_res14'];
    $district_h3 = H3SpatialHelper::h3CellParent($entry, 10);
    $start = is_array($package['start_location'] ?? NULL) ? $package['start_location'] : NULL;
    $start_h3 = $start !== NULL ? strtolower(trim((string) ($start['tactical_hex_id'] ?? ''))) : '';
    if ($start !== NULL && ($start_h3 === ''
      || !preg_match('/^[0-9a-f]{15}$/D', $start_h3)
      || H3SpatialHelper::h3CellResolution($start_h3) !== 14
      || H3SpatialHelper::h3CellParent($start_h3, 10) !== $district_h3
      || strtolower(trim((string) ($start['district_id'] ?? ''))) !== $district_h3)) {
      throw new \RuntimeException('published_district_copy_start_location_invalid');
    }
    $expected = $generated ? array_fill_keys(H3SpatialHelper::districtTacticalCells($entry), TRUE) : NULL;
    $seen = [];
    $coordinates = [];
    $rows = [];
    $entry_hex = NULL;
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      $h3 = $hex['h3_index_res14'] ?? NULL;
      if (!is_string($h3) || !preg_match('/^[0-9a-f]{15}$/D', $h3)
        || H3SpatialHelper::h3CellResolution($h3) !== 14
        || H3SpatialHelper::h3CellParent($h3, 10) !== $district_h3
        || ($expected !== NULL && !isset($expected[$h3])) || isset($seen[$h3])
        || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)
        || isset($coordinates[$hex['q'] . ':' . $hex['r']])) {
        throw new \RuntimeException('published_district_copy_h3_surface_invalid');
      }
      $seen[$h3] = TRUE;
      $coordinates[$hex['q'] . ':' . $hex['r']] = TRUE;
      $point = H3SpatialHelper::h3CellCenter($h3);
      $rows[] = [
        'dungeon_id' => $runtime_id,
        'room_id' => $room_id,
        'cell_role' => 'room_hex',
        'h3_resolution' => 14,
        'h3_index' => $h3,
        'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($h3, 11),
        'source_q' => $hex['q'],
        'source_r' => $hex['r'],
        'center_latitude' => $point['latitude'],
        'center_longitude' => $point['longitude'],
        'metadata' => '{}',
        'created' => $timestamp,
        'updated' => $timestamp,
      ];
      if ($h3 === $entry) {
        $entry_hex = $hex + $point;
      }
    }
    if ($entry_hex === NULL || ($expected !== NULL && count($seen) !== count($expected))) {
      throw new \RuntimeException('published_district_copy_h3_footprint_invalid');
    }
    if ($start !== NULL && !isset($seen[$start_h3])) {
      throw new \RuntimeException('published_district_copy_start_location_invalid');
    }
    if (!$this->isCampaignTable($runtime_id)) {
      throw new \RuntimeException('published_district_copy_runtime_h3_not_campaign_local');
    }
    $this->database->insert('dungeoncrawler_content_h3_room_anchors')->fields([
      'dungeon_id' => $runtime_id,
      'room_id' => $room_id,
      'h3_resolution' => 14,
      'h3_index' => $entry,
      'center_latitude' => $entry_hex['latitude'],
      'center_longitude' => $entry_hex['longitude'],
      'reference_q' => $entry_hex['q'],
      'reference_r' => $entry_hex['r'],
      'hex_size_meters' => NULL,
      'metadata' => '{}',
      'created' => $timestamp,
      'updated' => $timestamp,
    ])->execute();
    foreach (array_chunk($rows, 50) as $chunk) {
      $insert = $this->database->insert('dungeoncrawler_content_h3_room_cells')->fields(array_keys($chunk[0]));
      foreach ($chunk as $row) {
        $insert->values(array_values($row));
      }
      $insert->execute();
    }
  }


  /**
   * True when a runtime id is campaign-owned rather than a canonical source id.
   */
  private function isCampaignTable(string $runtime_id): bool {
    if (!str_contains($runtime_id, ':')) {
      return FALSE;
    }
    $source_rows = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id'])
      ->condition('dungeon_id', $runtime_id)
      ->condition('source_dungeon_id', $runtime_id)
      ->range(0, 1)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    return $source_rows === [];
  }

  /**
   * Build the idempotent reuse result for an existing campaign copy.
   *
   * @return array<string,mixed>
   */
  private function reuseResult(string $runtime_id, string $surface_id, string $stored_version_id, string $package_version_id, bool $cache_hit): array {
    $version_id = $stored_version_id !== '' ? $stored_version_id : $package_version_id;
    $result = [
      'runtime_dungeon_id' => $runtime_id,
      'district_id' => $surface_id,
      'source_version_id' => $version_id,
      'package_version_id' => $package_version_id,
      'cache_hit' => $cache_hit,
      'version_mismatch' => $stored_version_id !== '' && $stored_version_id !== $package_version_id,
      'verified' => TRUE,
      'copied' => FALSE,
    ];
    if ($cache_hit) {
      $result['materialization_cache'] = 'hit';
    }
    return $result;
  }

  /**
   * Decode a stored campaign map payload and its embedded district surface.
   *
   * @return array{0:array<string,mixed>,1:array<string,mixed>}
   */
  private function decodeStoredMap(array $row): array {
    $payload = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
      throw new \RuntimeException('published_district_copy_map_payload_invalid');
    }
    $district = is_array($payload['district'] ?? NULL) ? $payload['district'] : [];
    return [$payload, $district];
  }

  /**
   * Stable hash of the source material that determines a campaign copy.
   */
  private function packageMaterializationHash(array $package): string {
    $relevant = [
      'source_dungeon_id' => (string) ($package['source_dungeon_id'] ?? ''),
      'source_version_id' => (string) ($package['source_version_id'] ?? ''),
      'world_id' => (string) ($package['world_id'] ?? ''),
      'level_id' => $package['level_id'] ?? NULL,
      'map_context_id' => (string) ($package['map_context_id'] ?? ''),
      'entry_h3_index_res14' => strtolower(trim((string) ($package['entry_h3_index_res14'] ?? ''))),
      'hexes' => (array) ($package['room_row']['layout_data']['hexes'] ?? []),
      'items' => (array) ($package['room_row']['contents_data']['items'] ?? []),
    ];
    return hash('sha256', json_encode($relevant, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  }

  /**
   * Campaign-local persistent materialization cache marker.
   *
   * @return array<string,mixed>
   */
  private function materializationCachePayload(
    int $campaign_id,
    string $runtime_id,
    string $package_version_id,
    string $package_hash,
    string $stored_version_id,
  ): array {
    return [
      'key' => self::MATERIALIZATION_CACHE_KEY,
      'schema_version' => self::MATERIALIZATION_CACHE_SCHEMA_VERSION,
      'campaign_id' => $campaign_id,
      'runtime_dungeon_id' => $runtime_id,
      'package_version_id' => $package_version_id,
      'source_version_id' => $stored_version_id,
      'package_hash' => $package_hash,
      'verified' => TRUE,
      'canonical' => FALSE,
    ];
  }

  /**
   * Whether a stored cache marker proves this exact package was materialized.
   */
  private function materializationCacheMatches(
    mixed $cache,
    int $campaign_id,
    string $runtime_id,
    string $package_version_id,
    string $package_hash,
  ): bool {
    return is_array($cache)
      && ($cache['key'] ?? NULL) === self::MATERIALIZATION_CACHE_KEY
      && ($cache['schema_version'] ?? NULL) === self::MATERIALIZATION_CACHE_SCHEMA_VERSION
      && ($cache['verified'] ?? NULL) === TRUE
      && ($cache['canonical'] ?? NULL) === FALSE
      && (int) ($cache['campaign_id'] ?? 0) === $campaign_id
      && ($cache['runtime_dungeon_id'] ?? NULL) === $runtime_id
      && ($cache['package_version_id'] ?? NULL) === $package_version_id
      && ($cache['package_hash'] ?? NULL) === $package_hash;
  }

  /**
   * Materialize direct inter-district connectors in the caller's transaction.
   *
   * @return array{connections:array<int,string>,districts:array<int,string>}
   */
  private function materializeDistrictConnectors(
    int $campaign_id,
    string $runtime_id,
    string $source_dungeon_id,
    array $package,
    int $timestamp,
  ): array {
    $connections = [];
    $districts = [$runtime_id => TRUE];
    // Campaign-local only: canonical source ids never own campaign H3 rows.
    if (!$this->isCampaignTable($runtime_id)) {
      return ['connections' => [], 'districts' => []];
    }
    $visited = [];
    $result = $this->materializeConnectorEdges(
      $campaign_id,
      $runtime_id,
      $source_dungeon_id,
      $package,
      $timestamp,
      $visited,
      $districts,
    );
    foreach ($result as $connection_id) {
      $connections[] = $connection_id;
    }
    return ['connections' => array_values(array_unique($connections)), 'districts' => array_keys($districts)];
  }

  /**
   * Walk canonical connectors touching a copied source, copying targets atomically.
   *
   * @param array<string,mixed> $rows_by_connection
   * @return array<int,string>
   */
  private function materializeConnectorEdges(
    int $campaign_id,
    string $runtime_id,
    string $source_dungeon_id,
    array $package,
    int $timestamp,
    array &$visited,
    array &$districts,
  ): array {
    if (isset($visited[$source_dungeon_id])) {
      return [];
    }
    $visited[$source_dungeon_id] = TRUE;
    $rows = $this->selectCanonicalConnectorRows('dungeon_id', $source_dungeon_id);
    $reverse = $this->selectCanonicalConnectorRows('to_dungeon_id', $source_dungeon_id);
    if ($rows === NULL && $reverse === NULL) {
      return [];
    }
    $candidates = [];
    foreach (array_merge((array) $rows, (array) $reverse) as $row) {
      $connection_id = trim((string) ($row['connection_id'] ?? ''));
      if ($connection_id === '') {
        continue;
      }
      $from_source = trim((string) ($row['dungeon_id'] ?? ''));
      $to_source = trim((string) ($row['to_dungeon_id'] ?? ''));
      if ($to_source === '') {
        continue;
      }
      $direction = strtolower(trim((string) ($row['direction'] ?? 'bidirectional')));
      if ($from_source === $source_dungeon_id) {
        $target_source = $to_source;
      }
      elseif ($to_source === $source_dungeon_id && $direction === 'bidirectional') {
        $target_source = $from_source;
      }
      else {
        continue;
      }
      if ($target_source === '' || $target_source === $source_dungeon_id) {
        continue;
      }
      // Only vertical stairs edges are materializable campaign connectors; a
      // canonical connector without a published district target (or a
      // horizontal edge) cannot authorize a campaign crossing.
      if ((string) ($row['kind'] ?? '') !== 'stairs') {
        continue;
      }
      $candidates[$from_source . ':' . $to_source . ':' . $connection_id] = [
        'row' => $row,
        'target_source' => $target_source,
      ];
    }
    $resolved = [];
    foreach ($candidates as $candidate) {
      $row = $candidate['row'];
      $connection_id = (string) $row['connection_id'];
      $target_source = $candidate['target_source'];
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
      $target_runtime_id = $target_runtime[0]['dungeon_id'] ?? NULL;
      if ($target_runtime_id === NULL) {
        $target_package = $this->loadPublishedSource([
          'kind' => 'published_dungeon',
          'dungeon_id' => $target_source,
        ]);
        if (!is_array($target_package)) {
          // Trusted graph loads ready scope rooms only: skip connectors whose
          // target is not a published district package.
          continue;
        }
        $target_copy = $this->copyIntoCampaignTransaction($campaign_id, '', $target_package, $timestamp, NULL);
        $target_runtime_id = (string) $target_copy['runtime_dungeon_id'];
      }
      $districts[$target_runtime_id] = TRUE;
      $from_source = trim((string) $row['dungeon_id']);
      $to_source = trim((string) $row['to_dungeon_id']);
      $this->connectors->assertInterDistrictH3Adjacency($row);
      if ($from_source === $source_dungeon_id) {
        $from_runtime = $runtime_id;
        $to_runtime = $target_runtime_id;
      }
      else {
        $from_runtime = $target_runtime_id;
        $to_runtime = $runtime_id;
      }
      $this->upsertCampaignConnection($campaign_id, $row, $connection_id, $from_runtime, $to_runtime, $timestamp);
      $resolved[] = $connection_id;
      $nested = $this->materializeConnectorEdges(
        $campaign_id,
        $target_runtime_id,
        $target_source,
        $package,
        $timestamp,
        $visited,
        $districts,
      );
      foreach ($nested as $nested_id) {
        $resolved[] = $nested_id;
      }
    }
    return array_values(array_unique($resolved));
  }

  /**
   * Select canonical connector rows touching a source district, or NULL if absent.
   *
   * @return array<int,array<string,mixed>>|NULL
   */
  private function selectCanonicalConnectorRows(string $field, string $source_dungeon_id): ?array {
    try {
      $rows = $this->database->select('dungeoncrawler_content_connections', 'c')
        ->fields('c')
        ->condition($field, $source_dungeon_id)
        ->range(0, 500)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) >= 500) {
        throw new \RuntimeException('campaign_connector_scan_limit_exceeded:' . $source_dungeon_id);
      }
      return $rows;
    }
    catch (\RuntimeException $exception) {
      if (str_contains($exception->getMessage(), 'campaign_connector_scan_limit_exceeded')) {
        throw $exception;
      }
      return NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Upsert one campaign-local connector row from a canonical connector row.
   */
  private function upsertCampaignConnection(
    int $campaign_id,
    array $row,
    string $connection_id,
    string $from_runtime_id,
    string $to_runtime_id,
    int $timestamp,
  ): void {
    if (!$this->isCampaignTable($from_runtime_id) || !$this->isCampaignTable($to_runtime_id)) {
      throw new \RuntimeException('campaign_connector_runtime_identity_not_campaign_local');
    }
    $fields = [
      'dungeon_id' => $from_runtime_id,
      'to_dungeon_id' => $to_runtime_id,
      'world_id' => $row['world_id'] ?? NULL,
      'from_level_id' => isset($row['from_level_id']) ? (int) $row['from_level_id'] : NULL,
      'to_level_id' => isset($row['to_level_id']) ? (int) $row['to_level_id'] : NULL,
      'from_room_id' => $from_runtime_id,
      'to_room_id' => $to_runtime_id,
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
      'updated' => $timestamp,
    ];
    $existing = $this->database->select(self::CAMPAIGN_CONNECTION_TABLE, 'c')
      ->fields('c', ['dungeon_id', 'to_dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('connection_id', $connection_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($existing) > 1) {
      throw new \RuntimeException('campaign_connector_ambiguous:' . $connection_id);
    }
    if (count($existing) === 1) {
      $this->database->update(self::CAMPAIGN_CONNECTION_TABLE)
        ->fields($fields)
        ->condition('campaign_id', $campaign_id)
        ->condition('connection_id', $connection_id)
        ->execute();
      return;
    }
    $this->database->insert(self::CAMPAIGN_CONNECTION_TABLE)
      ->fields($fields + [
        'campaign_id' => $campaign_id,
        'connection_id' => $connection_id,
        'created' => $timestamp,
      ])
      ->execute();
  }

  /**
   * Throw when a campaign district is not fully materialized and indexed.
   *
   * @param array{connections:array<int,string>,districts:array<int,string>}|NULL $connectors
   *   Expected connectors from the current materialization pass.
   */
  private function assertMaterializedDistrict(
    int $campaign_id,
    string $runtime_id,
    array $package,
    bool $generated,
    ?array $connectors = NULL,
  ): void {
    $detail = $this->firstMaterializationGap($campaign_id, $runtime_id, $package, $generated, $connectors);
    if ($detail !== NULL) {
      throw new \RuntimeException('published_district_copy_verification_failed:' . $detail, 0, new \RuntimeException($detail));
    }
  }

  /**
   * Return the first verification gap, or NULL when the copy is complete.
   */
  private function firstMaterializationGap(
    int $campaign_id,
    string $runtime_id,
    array $package,
    bool $generated,
    ?array $connectors = NULL,
  ): ?string {
    try {
      $this->verifyMaterializedDistrict($campaign_id, $runtime_id, $package, $generated, $connectors);
      return NULL;
    }
    catch (\Throwable $exception) {
      return $exception->getMessage();
    }
  }

  /**
   * Verify map, district, state, H3, actor/item, and connector materialization.
   */
  private function verifyMaterializedDistrict(
    int $campaign_id,
    string $runtime_id,
    array $package,
    bool $generated,
    ?array $connectors = NULL,
  ): void {
    $fail = static function (string $detail): never {
      throw new \RuntimeException($detail);
    };
    $maps = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'world_id', 'level_id', 'dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $runtime_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($maps) !== 1) {
      $fail('map_row_count');
    }
    $map = $maps[0];
    if ((string) $map['source_dungeon_id'] !== (string) $package['source_dungeon_id']
      || (string) $map['world_id'] !== (string) $package['world_id']
      || (int) $map['level_id'] !== (int) $package['level_id']) {
      $fail('map_source_mismatch');
    }
    [$payload, $map_district] = $this->decodeStoredMap($map);
    $stored_version = trim((string) ($map_district['source_version_id']
      ?? $map_district['metadata']['campaign_source']['source_version_id']
      ?? $payload['source_version_id']
      ?? ''));
    if ($stored_version !== (string) $package['source_version_id']) {
      $fail('map_version_mismatch');
    }
    $districts = $this->database->select('dc_campaign_districts', 'd')
      ->fields('d', ['room_id', 'layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $runtime_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($districts) !== 1) {
      $fail('district_row_count');
    }
    $layout = json_decode((string) $districts[0]['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $hexes = is_array($layout['hexes'] ?? NULL) ? $layout['hexes'] : [];
    $source_hexes = (array) ($package['room_row']['layout_data']['hexes'] ?? []);
    if (count($hexes) !== count($source_hexes)) {
      $fail('district_hex_count');
    }
    $seen_hex = [];
    foreach ($source_hexes as $index => $source_hex) {
      $h3 = strtolower(trim((string) ($source_hex['h3_index_res14'] ?? '')));
      if ($h3 === '' || ($hexes[$index]['h3_index_res14'] ?? NULL) !== $h3) {
        $fail('district_hex_mismatch');
      }
      $seen_hex[$h3] = TRUE;
      foreach ((array) ($hexes[$index]['objects'] ?? []) as $object) {
        if (is_array($object) && ($object['definition_ref']['family'] ?? NULL) === 'actor') {
          $fail('district_actor_not_instantiated');
        }
      }
    }
    $states = $this->database->select('dc_campaign_district_states', 's')
      ->fields('s', ['room_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $runtime_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($states) !== 1) {
      $fail('state_row_count');
    }
    $entry = strtolower(trim((string) $package['entry_h3_index_res14']));
    $anchors = $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a')
      ->fields('a', ['h3_index', 'room_id'])
      ->condition('dungeon_id', $runtime_id)
      ->condition('h3_resolution', 14)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($anchors) !== 1 || strtolower((string) $anchors[0]['h3_index']) !== $entry
      || (string) $anchors[0]['room_id'] !== $runtime_id) {
      $fail('h3_anchor_mismatch');
    }
    $cells = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index', 'h3_chunk_res11', 'room_id'])
      ->condition('dungeon_id', $runtime_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $expected_cells = $generated
      ? array_fill_keys(H3SpatialHelper::districtTacticalCells($entry), TRUE)
      : $seen_hex;
    $seen_cells = [];
    foreach ($cells as $cell) {
      $h3 = strtolower((string) $cell['h3_index']);
      if (isset($seen_cells[$h3])
        || (string) $cell['h3_chunk_res11'] !== H3SpatialHelper::h3CellCenterIndex($h3, 11)
        || (string) $cell['room_id'] !== $runtime_id
        || ($expected_cells !== NULL && !isset($expected_cells[$h3]))) {
        $fail('h3_cell_mismatch');
      }
      $seen_cells[$h3] = TRUE;
    }
    if (count($seen_cells) !== count($expected_cells)) {
      $fail('h3_cell_count');
    }
    if ($connectors !== NULL) {
      foreach ((array) ($connectors['connections'] ?? []) as $connection_id) {
        $rows = $this->database->select(self::CAMPAIGN_CONNECTION_TABLE, 'c')
          ->fields('c', ['connection_id', 'dungeon_id', 'to_dungeon_id'])
          ->condition('campaign_id', $campaign_id)
          ->condition('connection_id', (string) $connection_id)
          ->range(0, 2)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== 1
          || !$this->isCampaignTable((string) $rows[0]['dungeon_id'])
          || !$this->isCampaignTable((string) $rows[0]['to_dungeon_id'])
          || ((string) $rows[0]['dungeon_id'] !== $runtime_id
            && (string) $rows[0]['to_dungeon_id'] !== $runtime_id)) {
          $fail('connector_row_invalid:' . (string) $connection_id);
        }
      }
      foreach ((array) ($connectors['districts'] ?? []) as $district_runtime_id) {
        $other = $this->database->select('dc_campaign_districts', 'd')
          ->fields('d', ['room_id'])
          ->condition('campaign_id', $campaign_id)
          ->condition('room_id', (string) $district_runtime_id)
          ->range(0, 2)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        if (count($other) !== 1) {
          $fail('connector_district_missing:' . (string) $district_runtime_id);
        }
      }
    }
    $this->assertCopiedDistrictTraversal(
      $runtime_id,
      $layout,
      $entry,
      is_array($payload['district'] ?? NULL) ? $payload['district'] : [],
      $connectors,
    );
  }

  /**
   * Refuse to materialize a campaign district whose ordinary ground is broken.
   *
   * Package readiness verifies source/version identity, index completeness,
   * entry passability, one ordinary connected R14 H3 component of passable
   * cells holding the entry, and the explicit endpoints of vertical +/-1
   * transitions. Same-level districts are chunking-only: no special same-level
   * path or boundary-ingress rule is enforced, because ordinary H3 neighbor
   * traversal applies. A wall-only starter surface has no open ground and is
   * skipped.
   *
   * @param string $runtime_id
   *   Runtime campaign district ID.
   * @param array<string,mixed> $layout
   *   Stored campaign district layout (hexes with terrain/elevation).
   * @param string $entry_h3
   *   Entry/start R14 H3 index.
   * @param array<string,mixed> $map_district
   *   District embedded in the campaign map payload.
   * @param array<string,mixed>|null $connectors
   *   Connector materialization result for the district copy.
   */
  private function assertCopiedDistrictTraversal(
    string $runtime_id,
    array $layout,
    string $entry_h3,
    array $map_district,
    ?array $connectors = NULL,
  ): void {
    $cells = $this->traversalCells($layout, $map_district);
    if ($cells === [] || !isset($cells[$entry_h3])) {
      throw new \RuntimeException('published_district_copy_traversal_entry_missing:' . $runtime_id);
    }
    $passable = [];
    foreach ($cells as $h3 => $cell) {
      if (self::isPassableTerrain((string) ($cell['terrain_type'] ?? ''))) {
        $passable[$h3] = TRUE;
      }
    }
    if ($passable === []) {
      // Wall-only starter surfaces have no generated/open ground to validate.
      return;
    }
    if (!isset($passable[$entry_h3])) {
      throw new \RuntimeException('published_district_copy_traversal_entry_blocked:' . $runtime_id . ':' . $entry_h3);
    }
    $reachable = $this->reachableH3Cells($entry_h3, $passable);
    $unreachable = array_diff_key($passable, $reachable);
    if ($unreachable !== []) {
      ksort($unreachable);
      throw new \RuntimeException(sprintf(
        'published_district_copy_traversal_disconnected:%s:%s',
        $runtime_id,
        (string) array_key_first($unreachable),
      ));
    }
    $this->assertCopiedDistrictVerticalEndpoints($runtime_id, $layout, $map_district, $cells, $passable, $connectors);
  }

  /**
   * Ordinary R14 H3 neighbor traversal over the passable cell set.
   *
   * @param array<string,true> $passable
   *   Passable R14 cells keyed by lowercase H3 index.
   *
   * @return array<string,true>
   *   Passable cells reachable from the entry through H3 neighbors.
   */
  private function reachableH3Cells(string $entry_h3, array $passable): array {
    if (!isset($passable[$entry_h3])) {
      return [];
    }
    $reachable = [$entry_h3 => TRUE];
    $queue = [$entry_h3];
    for ($i = 0; $i < count($queue); $i++) {
      foreach (H3SpatialHelper::h3GridDisk($queue[$i], 1) as $neighbor) {
        $neighbor = strtolower((string) $neighbor);
        if (!isset($passable[$neighbor]) || isset($reachable[$neighbor])) {
          continue;
        }
        $reachable[$neighbor] = TRUE;
        $queue[] = $neighbor;
      }
    }
    return $reachable;
  }

  /**
   * Verifies explicit vertical +/-1 transition endpoints on the copied copy.
   *
   * Materialized vertical connectors touching this district must name their
   * from/to R14 endpoints, and each endpoint on this district must be a known
   * passable cell. Authored level transitions stored on the district layout
   * are checked the same way.
   *
   * @param array<string,mixed> $layout
   * @param array<string,mixed> $map_district
   * @param array<string,array<string,mixed>> $cells
   * @param array<string,true> $passable
   * @param array<string,mixed>|null $connectors
   */
  private function assertCopiedDistrictVerticalEndpoints(
    string $runtime_id,
    array $layout,
    array $map_district,
    array $cells,
    array $passable,
    ?array $connectors,
  ): void {
    $check = static function (string $h3, string $code) use ($runtime_id, $cells, $passable): void {
      if (!isset($cells[$h3])) {
        throw new \RuntimeException($code . '_missing:' . $runtime_id . ':' . $h3);
      }
      if (!isset($passable[$h3])) {
        throw new \RuntimeException($code . '_blocked:' . $runtime_id . ':' . $h3);
      }
    };
    foreach ((array) ($connectors['connections'] ?? []) as $connection_id) {
      $rows = $this->database->select(self::CAMPAIGN_CONNECTION_TABLE, 'c')
        ->fields('c', ['connection_id', 'dungeon_id', 'to_dungeon_id', 'from_h3_index_res14', 'to_h3_index_res14'])
        ->condition('connection_id', (string) $connection_id)
        ->range(0, 2)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($rows) !== 1) {
        continue;
      }
      $row = $rows[0];
      $endpoints = [];
      if ((string) $row['dungeon_id'] === $runtime_id) {
        $endpoints[] = (string) $row['from_h3_index_res14'];
      }
      if ((string) $row['to_dungeon_id'] === $runtime_id) {
        $endpoints[] = (string) $row['to_h3_index_res14'];
      }
      foreach ($endpoints as $h3) {
        $h3 = strtolower(trim($h3));
        if ($h3 === '') {
          throw new \RuntimeException('published_district_copy_vertical_endpoint_missing:' . $runtime_id . ':' . (string) $connection_id);
        }
        $check($h3, 'published_district_copy_vertical_endpoint');
      }
    }
    foreach ([$layout, $map_district, is_array($map_district['metadata'] ?? NULL) ? $map_district['metadata'] : []] as $source) {
      foreach (['level_transitions', 'vertical_transitions', 'district_transitions', 'transitions'] as $key) {
        foreach ((array) ($source[$key] ?? []) as $transition) {
          if (!is_array($transition)) {
            continue;
          }
          foreach (['from_h3', 'to_h3', 'from_h3_index_res14', 'to_h3_index_res14'] as $field) {
            $h3 = strtolower(trim((string) ($transition[$field] ?? '')));
            if ($h3 !== '') {
              $check($h3, 'published_district_copy_vertical_endpoint');
            }
          }
        }
      }
    }
  }

  /**
   * Build the terrain/elevation cell index used for traversal validation.
   *
   * @return array<string,array<string,mixed>>
   *   Keyed by lowercase H3 index.
   */
  private function traversalCells(array $layout, array $map_district): array {
    $cells = [];
    foreach (['hexes', 'cells', 'tiles'] as $key) {
      $rows = is_array($layout[$key] ?? NULL) ? $layout[$key] : (is_array($map_district[$key] ?? NULL) ? $map_district[$key] : []);
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        $h3 = strtolower(trim((string) ($row['h3_index_res14'] ?? $row['h3_index'] ?? '')));
        if ($h3 === '') {
          continue;
        }
        $cells[$h3] = $row + ($cells[$h3] ?? []);
      }
    }
    return $cells;
  }

  private static function isPassableTerrain(string $terrain_type): bool {
    $terrain_type = strtolower(trim($terrain_type));
    if ($terrain_type === '') {
      return TRUE;
    }
    return !in_array($terrain_type, ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'], TRUE);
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
    $visited = [];
    $this->materializeDistrictAdjacency($campaign_id, trim($source_dungeon_id), $visited);
    return count($visited);
  }

  /**
   * Recursively materialize connected district copies without queueing.
   *
   * @param array<string,bool> $visited
   *   Deterministic copy-item keys already materialized.
   */
  private function materializeDistrictAdjacency(
    int $campaign_id,
    string $source_dungeon_id,
    array &$visited,
  ): void {
    foreach ($this->buildAdjacentCopyItems($campaign_id, $source_dungeon_id) as $key => $item) {
      if (isset($visited[$key])) {
        continue;
      }
      $visited[$key] = TRUE;
      $this->processAdjacentDistrictCopy($item, FALSE);
      $target_source = trim((string) ($item['target_source_dungeon_id'] ?? ''));
      if ($target_source !== '') {
        $this->materializeDistrictAdjacency($campaign_id, $target_source, $visited);
      }
    }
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
  public function processAdjacentDistrictCopy(array $item, bool $queue_neighbors = TRUE): void {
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

    $this->connectors->assertInterDistrictH3Adjacency($row);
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
      $target_surface_id = (string) $target_copy['district_id'];
    }
    else {
      $target_runtime_dungeon_id = (string) $target_runtime[0]['dungeon_id'];
      $target_surface_id = $target_runtime_dungeon_id;
    }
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
    $existing_connection = $this->database->select(self::CAMPAIGN_CONNECTION_TABLE, 'c')
      ->fields('c', ['dungeon_id', 'to_dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('connection_id', $connection_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($existing_connection) > 1) {
      throw new \RuntimeException('campaign_connector_ambiguous:' . $connection_id);
    }
    if (count($existing_connection) === 1) {
      $this->database->update(self::CAMPAIGN_CONNECTION_TABLE)
        ->fields($connection_fields)
        ->condition('campaign_id', $campaign_id)
        ->condition('connection_id', $connection_id)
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
   * Resolve the compiled surface entrance H3 cell.
   *
   * @return array{q:int,r:int,h3_index_res14:string}
   *   Entrance coordinates and H3 identity.
   */
  private function entryHex(array $surface): array {
    $entrance_group_id = trim((string) ($surface['entrance_group_id'] ?? ''));
    if ($entrance_group_id === '' && $surface['groups'] === []) {
      foreach ((array) ($surface['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $h3 = trim((string) ($hex['h3_index_res14'] ?? ''));
        if ($h3 === '') {
          continue;
        }
        return [
          'q' => (int) ($hex['q'] ?? 0),
          'r' => (int) ($hex['r'] ?? 0),
          'h3_index_res14' => $h3,
        ];
      }
    }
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
   * Resolve the packaged entry hex from the configured start location.
   *
   * @param array{world_id:string,level_id:int,district_id:string,tactical_hex_id:string} $start_location
   *   Authoritative district start location tuple.
   *
   * @return array{q:int,r:int,h3_index_res14:string}
   *   Entry coordinates and H3 identity.
   */
  private function entryHexForStartLocation(array $surface, array $start_location): array {
    $start_h3 = strtolower(trim((string) ($start_location['tactical_hex_id'] ?? '')));
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
      if ($h3 !== '' && $h3 === $start_h3) {
        return [
          'q' => (int) ($hex['q'] ?? 0),
          'r' => (int) ($hex['r'] ?? 0),
          'h3_index_res14' => $h3,
        ];
      }
    }
    throw new \RuntimeException('published_district_copy_start_location_invalid');
  }

  /**
   * Resolve the authored district start location tuple.
   *
   * @return array{world_id:string,level_id:int,district_id:string,tactical_hex_id:string}
   *   World, level, R10 district H3, and R14 tactical hex tuple.
   */
  private function startLocation(array $aggregate, array $entry_hex): array {
    $entry_h3 = strtolower(trim((string) $entry_hex['h3_index_res14']));
    $district_id = H3SpatialHelper::h3CellParent($entry_h3, 10);
    $world_id = is_string($aggregate['metadata']['world_id'] ?? NULL) ? trim($aggregate['metadata']['world_id']) : '';
    $level_id = is_int($aggregate['metadata']['level_id'] ?? NULL) ? $aggregate['metadata']['level_id'] : 0;
    if (!array_key_exists('district_start_location', (array) ($aggregate['metadata'] ?? []))) {
      throw new \RuntimeException('published_district_copy_start_location_missing');
    }
    $configured = $aggregate['metadata']['district_start_location'];
    if (!is_array($configured)) {
      throw new \RuntimeException('published_district_copy_start_location_invalid');
    }
    $configured_world = is_string($configured['world_id'] ?? NULL) ? trim($configured['world_id']) : '';
    $configured_level = $configured['level_id'] ?? NULL;
    $configured_district = strtolower(trim((string) ($configured['district_id'] ?? '')));
    $configured_h3 = strtolower(trim((string) ($configured['tactical_hex_id'] ?? '')));
    $has_world = is_string($aggregate['metadata']['world_id'] ?? NULL) && $world_id !== '';
    $has_level = is_int($aggregate['metadata']['level_id'] ?? NULL);
    if (!preg_match('/^[0-9a-f]{15}$/D', $configured_h3)
      || H3SpatialHelper::h3CellResolution($configured_h3) !== 14
      || $configured_district !== $district_id
      || H3SpatialHelper::h3CellParent($configured_h3, 10) !== $district_id
      || !is_int($configured_level)
      || ($has_world && $configured_world !== $world_id)
      || ($has_level && $configured_level !== $level_id)) {
      throw new \RuntimeException('published_district_copy_start_location_invalid');
    }
    return [
      'world_id' => $configured_world,
      'level_id' => $configured_level,
      'district_id' => $configured_district,
      'tactical_hex_id' => $configured_h3,
    ];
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
