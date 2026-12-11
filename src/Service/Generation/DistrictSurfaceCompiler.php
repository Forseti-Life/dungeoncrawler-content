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
    $placements = array_values(array_filter((array) ($dungeon['room_placements'] ?? []), 'is_array'));
    if ($placements === []) {
      throw new \UnexpectedValueException('district_surface_no_placements');
    }

    // Larger rooms first so smaller (inner) rooms overwrite them.
    $ordered = [];
    foreach ($placements as $index => $placement) {
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      $room = $rooms_by_placement[$placement_id] ?? NULL;
      if ($placement_id === '' || !is_array($room) || !is_array($room['hexes'] ?? NULL) || $room['hexes'] === []) {
        throw new \UnexpectedValueException('district_surface_room_missing:' . $placement_id);
      }
      $ordered[] = ['index' => $index, 'placement' => $placement, 'room' => $room];
    }
    usort($ordered, static fn(array $a, array $b): int =>
      [count($b['room']['hexes']), $a['index']] <=> [count($a['room']['hexes']), $b['index']]);

    $hexes = [];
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
          $hexes[$key] = $hex;
          $owner[$key] = $group_id;
        }
      }
      if ($district_ground !== NULL && $entry !== $district_ground) {
        continue;
      }
      $groups[$group_id] = [
        'group_id' => $group_id,
        'location_id' => (string) ($placement['room_id'] ?? ''),
        'label' => trim((string) ($placement['label'] ?? '')) !== '' ? (string) $placement['label'] : (string) ($room['name'] ?? ''),
        'name' => (string) ($room['name'] ?? ''),
        'description' => (string) ($room['description'] ?? ''),
        'room_type' => (string) ($room['room_type'] ?? 'room'),
        'tags' => array_values(array_map('strval', (array) ($room['metadata']['tags'] ?? []))),
        'is_level_entrance' => !empty($placement['is_level_entrance']),
        'entry_hex' => NULL,
      ];
    }

    $entities = [];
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
          // The placement is outside this district's standard 2401-hex ground.
          continue;
        }
        $entity['anchor_hex'] = $anchor;
        if (is_int($entity['facing'] ?? NULL) && $entity['facing'] >= 0 && $entity['facing'] <= 5) {
          $entity['facing'] = RoomPlacementTransformer::rotateEdge($entity['facing'], $steps);
        }
        if (is_array($entity['footprint'] ?? NULL)) {
          $entity['footprint'] = array_map(static fn(array $offset): array =>
            RoomPlacementTransformer::rotate((int) $offset['q'], (int) $offset['r'], $steps), $entity['footprint']);
        }
        $instance_id = (string) ($entity['instance_id'] ?? '');
        if ($instance_id === '') {
          throw new \UnexpectedValueException('district_surface_entity_instance_missing:' . $group_id);
        }
        if (isset($instance_ids[$instance_id])) {
          $entity['instance_id'] = self::derivedId($group_id, $instance_id);
        }
        $instance_ids[$entity['instance_id']] = TRUE;
        $entity['room_id'] = $surface_id;
        $entity['group_id'] = $group_id;
        $entities[] = $entity;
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
      if ($groups[$group_id]['room_type'] === 'street') {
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

    $district_id = (string) $dungeon['dungeon_id'];
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    foreach ($hexes as $key => $hex) {
      $cell = H3SpatialHelper::projectDungeonLevelCell($district_id, $hex['q'], $hex['r'], 'district', $origin);
      $hexes[$key]['h3_index_res14'] = $cell['h3_index'];
      $hexes[$key]['h3_index'] = $cell['h3_index'];
      $hexes[$key]['lat'] = $cell['latitude'];
      $hexes[$key]['lng'] = $cell['longitude'];
    }
    foreach ($entities as &$entity) {
      $key = RoomPlacementTransformer::hexKey($entity['anchor_hex']);
      $entity['anchor_hex']['h3_index_res14'] = $hexes[$key]['h3_index_res14'];
    }
    unset($entity);

    $base = $ordered[0]['room'];
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'surface_id' => $surface_id,
      'room_id' => (string) $dungeon['dungeon_id'],
      'name' => (string) ($dungeon['name'] ?? ''),
      'description' => (string) ($dungeon['description'] ?? ''),
      'room_type' => 'district',
      'size_category' => (string) ($base['size_category'] ?? 'gargantuan'),
      'hexes' => array_values($hexes),
      'terrain' => is_array($base['terrain'] ?? NULL) ? $base['terrain'] : [],
      'lighting' => is_array($base['lighting'] ?? NULL) ? $base['lighting'] : [],
      'environmental_effects' => is_array($base['environmental_effects'] ?? NULL) ? $base['environmental_effects'] : [],
      'gameplay_defaults' => is_array($base['gameplay_defaults'] ?? NULL) ? $base['gameplay_defaults'] : [],
      'entry_ports' => $entry_ports,
      'exit_ports' => $exit_ports,
      'placements' => $entities,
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
