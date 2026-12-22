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
   * @return array<string,mixed>
   *   Copied campaign district identities.
   */
  public function copyIntoCampaign(int $campaign_id, string $runtime_dungeon_id, array $package, int $timestamp, ?array $generated_surface = NULL): array {
    $transaction = $this->database->startTransaction();
    try {
      return $this->copyIntoCampaignTransaction($campaign_id, $runtime_dungeon_id, $package, $timestamp, $generated_surface);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  private function copyIntoCampaignTransaction(int $campaign_id, string $runtime_dungeon_id, array $package, int $timestamp, ?array $generated_surface): array {
    if ($generated_surface !== NULL
      && (($package['published']['aggregate']['metadata']['generated_campaign_id'] ?? NULL) !== $campaign_id
        || ($package['published']['aggregate']['metadata']['compiled_surface'] ?? NULL) !== $generated_surface)) {
      throw new \RuntimeException('generated_district_campaign_scope_invalid');
    }
    $runtime_dungeon_id = $this->runtimeDistrictId($package, $campaign_id);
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
      $existing_payload = json_decode((string) ($existing[0]['dungeon_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      if ($existing[0]['source_dungeon_id'] !== $source_dungeon_id
        || $existing[0]['world_id'] !== $package['world_id']
        || (int) $existing[0]['level_id'] !== $package['level_id']) {
        throw new \RuntimeException(sprintf(
          'Campaign %d copied district %s does not match source %s world %s level %d.',
          $campaign_id, $runtime_dungeon_id, $source_dungeon_id,
          $package['world_id'], $package['level_id'],
        ));
      }
      $existing_version_id = trim((string) ($existing_payload['district']['source_version_id'] ?? ''));
      return [
        'runtime_dungeon_id' => $runtime_dungeon_id,
        'district_id' => $surface_id,
        'source_version_id' => $existing_version_id !== '' ? $existing_version_id : (string) $package['source_version_id'],
        'copied' => FALSE,
      ];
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
    $this->copySurfaceH3Rows($runtime_dungeon_id, $surface_id, $package, $district, $generated_surface !== NULL, $timestamp);
    $this->projection->instantiateDistrictActors($campaign_id, $actor_surface);
    $this->inventory->initializeRoomItems($campaign_id, $surface_id, (array) ($contents['items'] ?? []), TRUE);

    return [
      'runtime_dungeon_id' => $runtime_dungeon_id,
      'district_id' => $surface_id,
      'district' => $district,
      'source_version_id' => (string) $package['source_version_id'],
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
    if ($queue_neighbors) {
      $this->queueAdjacentDistrictCopies($campaign_id, $target_source);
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
   * Resolve the district start location tuple, defaulting to the entry hex.
   *
   * @return array{world_id:string,level_id:int,district_id:string,tactical_hex_id:string}
   *   World, level, R10 district H3, and R14 tactical hex tuple.
   */
  private function startLocation(array $aggregate, array $entry_hex): array {
    $entry_h3 = strtolower(trim((string) $entry_hex['h3_index_res14']));
    $district_id = H3SpatialHelper::h3CellParent($entry_h3, 10);
    $world_id = is_string($aggregate['metadata']['world_id'] ?? NULL) ? trim($aggregate['metadata']['world_id']) : '';
    $level_id = is_int($aggregate['metadata']['level_id'] ?? NULL) ? $aggregate['metadata']['level_id'] : 0;
    $configured = $aggregate['metadata']['district_start_location'] ?? NULL;
    if ($configured !== NULL) {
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
    return [
      'world_id' => $world_id,
      'level_id' => $level_id,
      'district_id' => $district_id,
      'tactical_hex_id' => $entry_h3,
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
