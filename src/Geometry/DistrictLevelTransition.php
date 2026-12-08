<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Geometry;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Canonical H3 cells that allow movement to an adjacent district level.
 */
final class DistrictLevelTransition {

  private const VERTICAL_TERRAINS = ['stairs', 'stairs_up', 'stairs_down'];

  private const VERTICAL_PORT_KINDS = ['stairs', 'one_way_drop'];

  private const VERTICAL_SEMANTICS = [
    'stairs',
    'stair',
    'staircase',
    'ladder',
    'rope',
    'shaft',
    'portal',
    'elevator',
    'vertical_transition',
    'level_transition',
    'interlevel_transition',
    'inter_level_transition',
    'allows_level_movement',
    'allows_movement_between_levels',
  ];

  /**
   * @return array<string, array<string, mixed>>
   *   Transition marker data keyed by H3 R14 cell.
   */
  public static function hexes(array $dungeon, callable $roomVersion): array {
    if (($dungeon['kind'] ?? NULL) !== 'district') {
      return [];
    }
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    if ($origin === NULL) {
      return [];
    }
    $dungeon_id = (string) ($dungeon['dungeon_id'] ?? '');
    $markers = [];
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      $version_id = (string) ($placement['version_id'] ?? '');
      $room = $roomVersion($version_id);
      if (!is_array($room)) {
        throw new \RuntimeException('district_level_transition_room_unresolved:' . $version_id);
      }
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!in_array((string) ($hex['terrain_type'] ?? ''), self::VERTICAL_TERRAINS, TRUE)) {
          continue;
        }
        $markers += self::marker($dungeon_id, $dungeon, $origin, $placement, $hex, 'terrain', [
          'terrain_type' => (string) $hex['terrain_type'],
          'elevation_ft' => (int) ($hex['elevation_ft'] ?? 0),
        ]);
      }
      foreach ((array) ($room['exit_ports'] ?? []) as $port) {
        if (!in_array((string) ($port['kind'] ?? ''), self::VERTICAL_PORT_KINDS, TRUE)) {
          continue;
        }
        $hex = $port['hex'] ?? NULL;
        if (!is_array($hex)) {
          continue;
        }
        $markers += self::marker($dungeon_id, $dungeon, $origin, $placement, $hex, 'port', [
          'terrain_type' => 'stairs',
          'elevation_ft' => self::hexElevation($room, $hex),
          'port_id' => (string) ($port['port_id'] ?? ''),
        ]);
      }
      foreach ((array) ($room['placements'] ?? []) as $object) {
        if (!self::objectAllowsLevelMovement($object)) {
          continue;
        }
        foreach (PlacementRules::placementHexes($object) as $hex) {
          $markers += self::marker($dungeon_id, $dungeon, $origin, $placement, $hex, 'object', [
            'terrain_type' => 'stairs',
            'elevation_ft' => (int) ($object['elevation_ft'] ?? self::hexElevation($room, $hex)),
            'instance_id' => (string) ($object['instance_id'] ?? ''),
          ]);
        }
      }
    }
    return $markers;
  }

  private static function marker(
    string $dungeon_id,
    array $dungeon,
    array $origin,
    array $placement,
    array $room_hex,
    string $source,
    array $details,
  ): array {
    $level = RoomPlacementTransformer::toLevel($room_hex, $placement);
    $h3 = H3SpatialHelper::projectDungeonLevelCell(
      $dungeon_id,
      (int) $level['q'],
      (int) $level['r'],
      (string) ($dungeon['kind'] ?? 'district'),
      $origin,
    )['h3_index'];
    return [$h3 => [
      'h3_index_res14' => $h3,
      'q' => (int) $level['q'],
      'r' => (int) $level['r'],
      'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
      'source' => $source,
    ] + $details];
  }

  private static function objectAllowsLevelMovement(array $object): bool {
    $snapshot = is_array($object['definition_snapshot'] ?? NULL) ? $object['definition_snapshot'] : [];
    $placeable = is_array($snapshot['placeable'] ?? NULL) ? $snapshot['placeable'] : [];
    $payload = is_array($snapshot['payload'] ?? NULL) ? $snapshot['payload'] : [];
    $values = [$object, $placeable, $payload];
    foreach ($values as $value) {
      foreach (['allows_level_movement', 'allows_movement_between_levels', 'vertical_transition', 'level_transition'] as $key) {
        if (($value[$key] ?? FALSE) === TRUE) {
          return TRUE;
        }
      }
      $semantics = array_merge(
        (array) ($value['tags'] ?? []),
        (array) ($value['traits'] ?? []),
        isset($value['category']) ? [(string) $value['category']] : [],
        isset($value['definition_id']) ? [(string) $value['definition_id']] : [],
        isset($object['definition_ref']['definition_id']) ? [(string) $object['definition_ref']['definition_id']] : [],
      );
      foreach ($semantics as $semantic) {
        if (is_string($semantic)
          && in_array(strtolower(trim($semantic)), self::VERTICAL_SEMANTICS, TRUE)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  private static function hexElevation(array $room, array $coordinate): int {
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if ((int) ($hex['q'] ?? PHP_INT_MIN) === (int) ($coordinate['q'] ?? PHP_INT_MAX)
        && (int) ($hex['r'] ?? PHP_INT_MIN) === (int) ($coordinate['r'] ?? PHP_INT_MAX)) {
        return (int) ($hex['elevation_ft'] ?? 0);
      }
    }
    return 0;
  }

}
