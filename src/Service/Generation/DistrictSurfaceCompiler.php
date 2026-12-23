<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Compiles a district's anchored rooms into one canonical district surface.
 *
 * Rooms are editing constructs. At publication every room placement of a
 * district is flattened into H3 locations so campaigns load one surface and
 * never see rooms. Each hex and placed object keeps a group id (the placement
 * that authored it) purely as grouping metadata.
 */
final class DistrictSurfaceCompiler {

  public const SCHEMA_VERSION = 'district-surface-v1';

  /**
   * Compile the surface.
   *
   * @param array $dungeon
   *   District aggregate (kind=district).
   * @param array<string,array> $rooms_by_placement
   *   Published room payload keyed by placement_id.
   * @param string $surface_id
   *   Stable runtime id for the compiled surface.
   *
   * @return array<string,mixed>
   *   Published surface payload with H3 locations and level coordinates.
   */
  public static function compile(array $dungeon, array $rooms_by_placement, string $surface_id): array {
    if (($dungeon['kind'] ?? NULL) !== 'district') {
      throw new \InvalidArgumentException('district_surface_requires_district');
    }
    $surface_id = trim($surface_id);
    if ($surface_id === '') {
      throw new \InvalidArgumentException('district_surface_id_blank');
    }
    $district_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
    if ($district_id === '') {
      throw new \InvalidArgumentException('district_surface_district_id_blank');
    }
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    if ($origin === NULL) {
      throw new \UnexpectedValueException('district_surface_h3_origin_missing:' . $district_id);
    }
    $placements = array_values(array_filter((array) ($dungeon['room_placements'] ?? []), 'is_array'));
    if ($placements === []) {
      $origin_index = H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      );
      $hexes = [];
      $base_overrides = is_array($dungeon['metadata']['district_hex_overrides'][''] ?? NULL)
        ? $dungeon['metadata']['district_hex_overrides']['']
        : [];
      foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
        $offset = H3SpatialHelper::h3CellOffset($origin_index, $cell);
        $key = (int) $offset['q'] . ':' . (int) $offset['r'];
        $override = is_array($base_overrides[$key] ?? NULL) ? $base_overrides[$key] : [];
        $projected = H3SpatialHelper::projectDungeonLevelCell(
          $district_id,
          (int) $offset['q'],
          (int) $offset['r'],
          'district',
          $origin,
        );
        $hexes[RoomPlacementTransformer::hexKey(['q' => (int) $offset['q'], 'r' => (int) $offset['r']])] = [
          'q' => (int) $offset['q'],
          'r' => (int) $offset['r'],
          'terrain_type' => (string) ($override['terrain_type'] ?? 'wall'),
          'elevation_ft' => is_int($override['elevation_ft'] ?? NULL) ? $override['elevation_ft'] : 0,
          'lighting' => (string) ($override['lighting'] ?? 'bright_light'),
          'h3_index_res14' => $projected['h3_index'],
          'h3_index' => $projected['h3_index'],
          'lat' => $projected['latitude'],
          'lng' => $projected['longitude'],
          'objects' => [],
        ];
      }
      return [
        'schema_version' => self::SCHEMA_VERSION,
        'surface_id' => $surface_id,
        'district_id' => $district_id,
        'name' => (string) ($dungeon['name'] ?? ''),
        'description' => (string) ($dungeon['description'] ?? ''),
        'size_category' => 'gargantuan',
        'hexes' => array_values($hexes),
        'terrain' => ['type' => 'wall'],
        'lighting' => ['level' => 'bright_light', 'light_sources' => []],
        'environmental_effects' => [],
        'gameplay_defaults' => [],
        'entry_ports' => [],
        'exit_ports' => [],
        'groups' => [],
        'entrance_group_id' => '',
        'metadata' => [
          'tags' => ['district'],
          'provenance' => ['source' => 'district_surface_compiler'],
        ],
      ];
    }

    $origin_index = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $hexes = [];
    $base_overrides = is_array($dungeon['metadata']['district_hex_overrides'][''] ?? NULL)
      ? $dungeon['metadata']['district_hex_overrides']['']
      : [];
    foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
      $offset = H3SpatialHelper::h3CellOffset($origin_index, $cell);
      $key = (int) $offset['q'] . ':' . (int) $offset['r'];
      $override = is_array($base_overrides[$key] ?? NULL) ? $base_overrides[$key] : [];
      $projected = H3SpatialHelper::projectDungeonLevelCell(
        $district_id,
        (int) $offset['q'],
        (int) $offset['r'],
        'district',
        $origin,
      );
      $hexes[RoomPlacementTransformer::hexKey(['q' => (int) $offset['q'], 'r' => (int) $offset['r']])] = [
        'q' => (int) $offset['q'],
        'r' => (int) $offset['r'],
        'terrain_type' => (string) ($override['terrain_type'] ?? 'wall'),
        'elevation_ft' => is_int($override['elevation_ft'] ?? NULL) ? $override['elevation_ft'] : 0,
        'lighting' => (string) ($override['lighting'] ?? 'bright_light'),
        'h3_index_res14' => $projected['h3_index'],
        'h3_index' => $projected['h3_index'],
        'lat' => $projected['latitude'],
        'lng' => $projected['longitude'],
        'objects' => [],
      ];
    }

    // Larger rooms first so smaller (inner) rooms overwrite them.
    $ordered = [];
    $placement_ids = [];
    foreach ($placements as $index => $placement) {
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      $room = $rooms_by_placement[$placement_id] ?? NULL;
      if ($placement_id === '' || !is_array($room) || !is_array($room['hexes'] ?? NULL) || $room['hexes'] === []) {
        throw new \UnexpectedValueException('district_surface_room_missing:' . $placement_id);
      }
      if (isset($placement_ids[$placement_id])) {
        throw new \UnexpectedValueException('district_surface_placement_duplicate:' . $placement_id);
      }
      $placement_ids[$placement_id] = TRUE;
      $ordered[] = ['index' => $index, 'placement' => $placement, 'room' => $room];
    }
    usort($ordered, static fn(array $a, array $b): int =>
      [count($b['room']['hexes']), $a['index']] <=> [count($a['room']['hexes']), $b['index']]);

    $owner = [];
    $groups = [];
    $district_ground = NULL;
    foreach ($ordered as $entry) {
      $room = $entry['room'];
      $room_type = strtolower(trim((string) ($room['room_type'] ?? '')));
      $hex_count = count((array) ($room['hexes'] ?? []));
      $is_ground = $room_type === 'street'
        || (str_contains(strtolower((string) ($room['room_id'] ?? '')), 'district-ground'))
        || (str_contains(strtolower((string) ($room['room_id'] ?? '')), 'district-streets'))
        || (in_array($hex_count, [2001, 2401], TRUE)
          && !empty($entry['placement']['is_level_entrance']))
        || (str_contains(strtolower((string) ($room['metadata']['purpose'] ?? '')), 'district ground'));
      if ($is_ground) {
        if ($district_ground !== NULL) {
          throw new \UnexpectedValueException('district_surface_multiple_ground_placements');
        }
        $district_ground = $entry;
      }
    }
    if ($district_ground === NULL) {
      $district_ground = NULL;
    }
    if ($district_ground !== NULL) {
      $ground_count = count((array) ($district_ground['room']['hexes'] ?? []));
      if (!in_array($ground_count, [2001, 2401], TRUE)) {
        throw new \UnexpectedValueException('district_surface_ground_hex_count_invalid:' . $ground_count);
      }
    }

    foreach ($ordered as $entry) {
      $placement = $entry['placement'];
      $room = $entry['room'];
      $group_id = (string) $placement['placement_id'];
      if ($district_ground === NULL || $entry === $district_ground) {
        foreach ($room['hexes'] as $hex) {
          if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
            throw new \UnexpectedValueException('district_surface_hex_invalid:' . $group_id);
          }
          $level = RoomPlacementTransformer::toLevel($hex, $placement);
          $key = RoomPlacementTransformer::hexKey($level);
          unset($hex['h3_index'], $hex['h3_index_res14'], $hex['lat'], $hex['lng']);
          $hex['q'] = $level['q'];
          $hex['r'] = $level['r'];
          $hex['group_id'] = $group_id;
          $hex['objects'] = is_array($hex['objects'] ?? NULL) ? array_values(array_filter($hex['objects'], 'is_array')) : [];
          $hexes[$key] = $hex;
          $owner[$key] = $group_id;
        }
      }
      if ($district_ground !== NULL && $entry !== $district_ground) {
        continue;
      }
      $location_id = trim((string) ($placement['location_id'] ?? ''));
      if ($location_id === '') {
        $location_id = trim((string) ($room['location_id'] ?? ''));
      }
      if ($location_id === '') {
        $location_id = trim((string) ($room['room_id'] ?? $placement['room_id'] ?? ''));
      }
      if ($location_id === '') {
        $location_id = $group_id;
      }
      $groups[$group_id] = [
        'group_id' => $group_id,
        'location_id' => $location_id,
        'label' => trim((string) ($placement['label'] ?? '')) !== '' ? (string) $placement['label'] : (string) ($room['name'] ?? ''),
        'name' => (string) ($room['name'] ?? ''),
        'description' => (string) ($room['description'] ?? ''),
        'tags' => array_values(array_map('strval', (array) ($room['metadata']['tags'] ?? []))),
        'is_level_entrance' => !empty($placement['is_level_entrance']),
        'entry_hex' => NULL,
      ];
    }

    $objects = [];
    $instance_ids = [];
    $entry_ports = [];
    $exit_ports = [];
    foreach ($ordered as $entry) {
      $placement = $entry['placement'];
      $room = $entry['room'];
      $group_id = (string) $placement['placement_id'];
      $steps = (int) $placement['rotation_steps'];

      foreach ((array) ($room['placements'] ?? []) as $entity) {
        if (!is_array($entity) || !is_array($entity['anchor_hex'] ?? NULL)) {
          throw new \UnexpectedValueException('district_surface_entity_invalid:' . $group_id);
        }
        $anchor = RoomPlacementTransformer::toLevel($entity['anchor_hex'], $placement);
        $anchor_key = RoomPlacementTransformer::hexKey($anchor);
        if (!isset($hexes[$anchor_key])) {
          throw new \UnexpectedValueException(
              'district_surface_entity_out_of_bounds:' . $group_id . ':' . (string) ($entity['instance_id'] ?? 'unknown')
          );
        }
        $entity['anchor_hex'] = $anchor;
        if (is_int($entity['facing'] ?? NULL) && $entity['facing'] >= 0 && $entity['facing'] <= 5) {
          $entity['facing'] = RoomPlacementTransformer::rotateEdge($entity['facing'], $steps);
        }
        if (array_key_exists('footprint', $entity)) {
          if (!is_array($entity['footprint'])) {
            throw new \UnexpectedValueException('district_surface_entity_footprint_invalid:' . (string) ($entity['instance_id'] ?? ''));
          }
          foreach ($entity['footprint'] as &$offset) {
            if (!is_array($offset) || !is_int($offset['q'] ?? NULL) || !is_int($offset['r'] ?? NULL)) {
              throw new \UnexpectedValueException('district_surface_entity_footprint_invalid:' . (string) ($entity['instance_id'] ?? ''));
            }
            $offset = RoomPlacementTransformer::rotate($offset['q'], $offset['r'], $steps);
          }
          unset($offset);
        }
        $instance_id = (string) ($entity['instance_id'] ?? '');
        if ($instance_id === '') {
          throw new \UnexpectedValueException('district_surface_entity_instance_missing:' . $group_id);
        }
        if (isset($instance_ids[$instance_id])) {
          throw new \UnexpectedValueException(
          'district_surface_entity_instance_duplicate:' . $group_id . ':' . $instance_id
          );
        }
        $instance_ids[$instance_id] = TRUE;
        unset($entity['room_id']);
        $entity['group_id'] = $group_id;
        $objects[] = $entity;
      }

      if ($district_ground !== NULL && $entry !== $district_ground) {
        continue;
      }

      foreach ((array) ($room['entry_ports'] ?? []) as $port) {
        $level_port = self::levelPort($port, $placement, $owner, $group_id);
        if ($level_port === NULL) {
          continue;
        }
        if (!empty($port['is_default']) && $groups[$group_id]['entry_hex'] === NULL) {
          $groups[$group_id]['entry_hex'] = ['q' => $level_port['hex']['q'], 'r' => $level_port['hex']['r']];
        }
        $level_port['is_default'] = !empty($port['is_default']) && $groups[$group_id]['is_level_entrance'];
        $entry_ports[] = $level_port;
      }
      if (strtolower((string) ($room['room_type'] ?? '')) === 'street') {
        foreach ((array) ($room['exit_ports'] ?? []) as $port) {
          $level_port = self::levelPort($port, $placement, $owner, $group_id);
          if ($level_port !== NULL) {
            $exit_ports[] = $level_port;
          }
        }
      }
    }

    $entrance = array_values(array_filter($groups, static fn(array $group): bool => $group['is_level_entrance']));
    if (count($entrance) !== 1 || $entrance[0]['entry_hex'] === NULL) {
      throw new \UnexpectedValueException('district_surface_entrance_unresolved');
    }
    foreach ($groups as $group_id => $group) {
      if ($group['entry_hex'] === NULL) {
        foreach ($hexes as $key => $hex) {
          if (isset($owner[$key]) && $owner[$key] === $group_id) {
            $groups[$group_id]['entry_hex'] = ['q' => $hex['q'], 'r' => $hex['r']];
            break;
          }
        }
      }
    }
    foreach ($groups as $group_id => $group) {
      if ($group['entry_hex'] === NULL) {
        throw new \UnexpectedValueException('district_surface_group_fully_covered:' . $group_id);
      }
    }

    $district_h3 = NULL;
    $seen_h3 = [];
    foreach ($hexes as $key => $hex) {
      $cell = H3SpatialHelper::projectDungeonLevelCell($district_id, $hex['q'], $hex['r'], 'district', $origin);
      $h3 = $cell['h3_index'];
      $parent = H3SpatialHelper::h3CellParent($h3, H3SpatialHelper::DISTRICT_RESOLUTION);
      if (isset($seen_h3[$h3]) || ($district_h3 !== NULL && $parent !== $district_h3)) {
        throw new \UnexpectedValueException('district_surface_h3_identity_invalid:' . $district_id . ':' . $h3);
      }
      $seen_h3[$h3] = TRUE;
      $district_h3 = $parent;
      $hexes[$key]['h3_index_res14'] = $cell['h3_index'];
      $hexes[$key]['h3_index'] = $cell['h3_index'];
      $hexes[$key]['lat'] = $cell['latitude'];
      $hexes[$key]['lng'] = $cell['longitude'];
    }
    foreach ($objects as &$object) {
      $anchor_key = RoomPlacementTransformer::hexKey($object['anchor_hex']);
      if (!isset($hexes[$anchor_key])) {
        throw new \UnexpectedValueException(
          'district_surface_entity_anchor_missing:' . (string) ($object['group_id'] ?? '') . ':' . (string) ($object['instance_id'] ?? '')
        );
      }
      $object['anchor_hex']['h3_index_res14'] = $hexes[$anchor_key]['h3_index_res14'];

      $occupied_keys = [$anchor_key];
      $object['footprint'] = is_array($object['footprint'] ?? NULL) ? $object['footprint'] : [];
      foreach ((array) $object['footprint'] as $offset) {
        if (!is_array($offset)) {
          throw new \UnexpectedValueException(
            'district_surface_entity_footprint_invalid:' . (string) ($object['instance_id'] ?? '')
          );
        }
        $footprint = [
          'q' => (int) $object['anchor_hex']['q'] + (int) ($offset['q'] ?? 0),
          'r' => (int) $object['anchor_hex']['r'] + (int) ($offset['r'] ?? 0),
        ];
        $footprint_key = RoomPlacementTransformer::hexKey($footprint);
        if (!isset($hexes[$footprint_key])) {
          throw new \UnexpectedValueException(
            'district_surface_entity_footprint_out_of_bounds:' . (string) ($object['instance_id'] ?? '')
          );
        }
        $occupied_keys[] = $footprint_key;
      }
      $occupied_keys = array_values(array_unique($occupied_keys));

      foreach ($occupied_keys as $occupied_key) {
        $hex_object = $object;
        $hex_object['anchor'] = $occupied_key === $anchor_key;
        $hexes[$occupied_key]['objects'][] = $hex_object;
      }
    }
    unset($object);

    $base = $ordered[0]['room'];
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'surface_id' => $surface_id,
      'district_id' => $district_id,
      'name' => (string) ($dungeon['name'] ?? ''),
      'description' => (string) ($dungeon['description'] ?? ''),
      'size_category' => (string) ($base['size_category'] ?? 'gargantuan'),
      'hexes' => array_values($hexes),
      'terrain' => is_array($base['terrain'] ?? NULL) ? $base['terrain'] : [],
      'lighting' => is_array($base['lighting'] ?? NULL) ? $base['lighting'] : [],
      'environmental_effects' => is_array($base['environmental_effects'] ?? NULL) ? $base['environmental_effects'] : [],
      'gameplay_defaults' => is_array($base['gameplay_defaults'] ?? NULL) ? $base['gameplay_defaults'] : [],
      'entry_ports' => $entry_ports,
      'exit_ports' => $exit_ports,
      'groups' => array_values($groups),
      'entrance_group_id' => $entrance[0]['group_id'],
      'metadata' => [
        'tags' => array_values(array_unique(array_merge(['district'], array_map('strval', (array) ($base['metadata']['tags'] ?? []))))),
        'provenance' => ['source' => 'district_surface_compiler'],
      ],
    ];
  }

  /**
   * Group id owning a level hex in a compiled surface, or NULL.
   */
  public static function groupAt(array $surface, int $q, int $r): ?array {
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (($hex['q'] ?? NULL) === $q && ($hex['r'] ?? NULL) === $r) {
        foreach ((array) ($surface['groups'] ?? []) as $group) {
          if ($group['group_id'] === ($hex['group_id'] ?? NULL)) {
            return $group;
          }
        }
      }
    }
    return NULL;
  }

  private static function levelPort(array $port, array $placement, array $owner, string $group_id): ?array {
    if (!is_array($port['hex'] ?? NULL) || !is_int($port['edge'] ?? NULL)) {
      throw new \UnexpectedValueException('district_surface_port_invalid:' . $group_id);
    }
    $level = RoomPlacementTransformer::toLevelPort($port['hex'], $port['edge'], $placement);
    if (($owner[RoomPlacementTransformer::hexKey($level)] ?? NULL) !== $group_id) {
      return NULL;
    }
    $port['port_id'] = $group_id . ':' . (string) ($port['port_id'] ?? '');
    $port['hex'] = ['q' => $level['q'], 'r' => $level['r']];
    $port['edge'] = $level['edge'];
    if (is_int($port['arrival_facing'] ?? NULL)) {
      $port['arrival_facing'] = RoomPlacementTransformer::rotateEdge($port['arrival_facing'], (int) $placement['rotation_steps']);
    }
    $port['group_id'] = $group_id;
    return $port;
  }

  private static function derivedId(string $group_id, string $instance_id): string {
    return self::stableUuid($group_id . ':' . $instance_id);
  }

  /**
   * Deterministic name-based UUID for compiled identities.
   */
  public static function stableUuid(string $seed): string {
    $h = hash('sha256', $seed);
    $variant = dechex(8 + (hexdec($h[16]) & 3));
    return sprintf('%s-%s-5%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), $variant, substr($h, 17, 3), substr($h, 20, 12));
  }

}
