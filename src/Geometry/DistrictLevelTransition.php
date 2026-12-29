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
    $markers = self::metadataTransitionMarkers($dungeon, $origin);
    $markers += self::effectiveTerrainMarkers($dungeon, $dungeon_id, $origin, $roomVersion);
    foreach ((array) ($dungeon['room_placements'] ?? []) as $placement) {
      $version_id = (string) ($placement['version_id'] ?? '');
      $room = $roomVersion($version_id);
      if (!is_array($room)) {
        continue;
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

  /**
   * @return array<string,array<string,mixed>>
   */
  private static function metadataTransitionMarkers(array $dungeon, array $origin): array {
    $transitions = $dungeon['metadata']['vertical_transitions'] ?? NULL;
    if (!is_array($transitions)) {
      return [];
    }
    $origin_h3 = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $markers = [];
    foreach ($transitions as $transition) {
      if (!is_array($transition) || !is_array($transition['path_h3'] ?? NULL)
        || !is_array($transition['elevations_ft'] ?? NULL)) {
        continue;
      }
      $path = array_values($transition['path_h3']);
      $elevations = array_values($transition['elevations_ft']);
      if (count($path) !== count($elevations)) {
        continue;
      }
      foreach ($path as $index => $h3) {
        if (!is_string($h3) || $h3 === '') {
          continue;
        }
        $offset = H3SpatialHelper::h3CellOffset($origin_h3, $h3);
        $markers[$h3] = [
          'h3_index_res14' => $h3,
          'q' => (int) $offset['q'],
          'r' => (int) $offset['r'],
          'local_q' => (int) $offset['q'],
          'local_r' => (int) $offset['r'],
          'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
          'source' => 'vertical_transition_metadata',
          'transition_id' => (string) ($transition['transition_id'] ?? ''),
          'transition_kind' => (string) ($transition['kind'] ?? 'elevation_transition'),
          'transition_index' => $index,
          'path_length' => count($path),
          'transfer_h3' => (string) ($transition['transfer_h3'] ?? ''),
          'to_level_id' => (int) ($transition['to_level_id'] ?? 0),
          'allowed_movement_modes' => array_values((array) ($transition['allowed_movement_modes'] ?? [])),
          'elevation_ft' => (int) ($elevations[$index] ?? 0),
        ];
      }
    }
    return $markers;
  }

  /**
   * @return array<string, array<string, mixed>>
   *   Effective stair terrain markers keyed by H3 R14 cell.
   */
  private static function effectiveTerrainMarkers(array $dungeon, string $dungeon_id, array $origin, callable $roomVersion): array {
    $markers = [];
    $entries = [];
    $ground = NULL;
    foreach ((array) ($dungeon['room_placements'] ?? []) as $index => $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $room = $roomVersion((string) ($placement['version_id'] ?? ''));
      if (!is_array($room)) {
        continue;
      }
      $entry = ['index' => $index, 'placement' => $placement, 'room' => $room];
      $entries[] = $entry;
      if ($ground === NULL && self::isGroundPlacement($placement, $room)) {
        $ground = $entry;
      }
    }
    if ($ground !== NULL) {
      foreach ((array) ($ground['room']['hexes'] ?? []) as $hex) {
        if (is_array($hex)) {
          self::addTerrainMarker($markers, $dungeon_id, $dungeon, $origin, $ground['placement'], $hex);
        }
      }
      return $markers;
    }
    self::addBaseTerrainMarkers($markers, $dungeon_id, $dungeon, $origin);
    usort($entries, static fn(array $a, array $b): int =>
      count((array) ($b['room']['hexes'] ?? [])) <=> count((array) ($a['room']['hexes'] ?? []))
      ?: ($a['index'] <=> $b['index']));
    foreach ($entries as $entry) {
      foreach ((array) ($entry['room']['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $level = RoomPlacementTransformer::toLevel($hex, $entry['placement']);
        $key = H3SpatialHelper::projectDungeonLevelCell(
          $dungeon_id,
          (int) $level['q'],
          (int) $level['r'],
          (string) ($dungeon['kind'] ?? 'district'),
          $origin,
        )['h3_index'];
        unset($markers[$key]);
        self::addTerrainMarker($markers, $dungeon_id, $dungeon, $origin, $entry['placement'], $hex);
      }
    }
    return $markers;
  }

  private static function addBaseTerrainMarkers(array &$markers, string $dungeon_id, array $dungeon, array $origin): void {
    $origin_index = H3SpatialHelper::latLngToH3Index(
      (float) $origin['latitude'],
      (float) $origin['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    $overrides = $dungeon['metadata']['district_hex_overrides'][''] ?? [];
    $overrides = is_array($overrides) ? $overrides : [];
    foreach (H3SpatialHelper::districtTacticalCells($origin_index) as $cell) {
      $level = H3SpatialHelper::h3CellOffset($origin_index, $cell);
      $key = (int) $level['q'] . ':' . (int) $level['r'];
      $override = is_array($overrides[$key] ?? NULL) ? $overrides[$key] : [];
      $terrain = (string) ($override['terrain_type'] ?? 'wall');
      if (!in_array($terrain, self::VERTICAL_TERRAINS, TRUE)) {
        continue;
      }
      $h3 = H3SpatialHelper::projectDungeonLevelCell(
        $dungeon_id,
        (int) $level['q'],
        (int) $level['r'],
        (string) ($dungeon['kind'] ?? 'district'),
        $origin,
      )['h3_index'];
      $markers[$h3] = [
        'h3_index_res14' => $h3,
        'q' => (int) $level['q'],
        'r' => (int) $level['r'],
        'local_q' => (int) $level['q'],
        'local_r' => (int) $level['r'],
        'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
        'placement_id' => '',
        'room_id' => $dungeon_id,
        'source' => 'terrain',
        'terrain_source' => 'base',
        'terrain_type' => $terrain,
        'elevation_ft' => is_int($override['elevation_ft'] ?? NULL) ? $override['elevation_ft'] : 0,
      ];
    }
  }

  private static function addTerrainMarker(
    array &$markers,
    string $dungeon_id,
    array $dungeon,
    array $origin,
    array $placement,
    array $hex,
  ): void {
    if (!is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
      return;
    }
    $overrides = $dungeon['metadata']['district_hex_overrides'][(string) ($placement['placement_id'] ?? '')] ?? [];
    $overrides = is_array($overrides) ? $overrides : [];
    $override = $overrides[(int) $hex['q'] . ':' . (int) $hex['r']] ?? [];
    $override = is_array($override) ? $override : [];
    $terrain = (string) ($override['terrain_type'] ?? $hex['terrain_type'] ?? '');
    if (!in_array($terrain, self::VERTICAL_TERRAINS, TRUE)) {
      return;
    }
    $elevation = is_int($override['elevation_ft'] ?? NULL)
      ? $override['elevation_ft']
      : (int) ($hex['elevation_ft'] ?? 0);
    $markers += self::marker($dungeon_id, $dungeon, $origin, $placement, [
      'q' => (int) $hex['q'],
      'r' => (int) $hex['r'],
    ], 'terrain', [
      'terrain_type' => $terrain,
      'elevation_ft' => $elevation,
    ]);
  }

  public static function isGroundPlacement(array $placement, array $room): bool {
    $hex_count = count((array) ($room['hexes'] ?? []));
    return strtolower((string) ($room['room_type'] ?? '')) === 'street'
      || str_contains(strtolower((string) ($room['room_id'] ?? '')), 'district-ground')
      || str_contains(strtolower((string) ($room['room_id'] ?? '')), 'district-streets')
      || (in_array($hex_count, [2001, 2401], TRUE) && !empty($placement['is_level_entrance']))
      || str_contains(strtolower((string) ($room['metadata']['purpose'] ?? '')), 'district ground');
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
      'local_q' => (int) ($room_hex['q'] ?? 0),
      'local_r' => (int) ($room_hex['r'] ?? 0),
      'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
      'placement_id' => (string) ($placement['placement_id'] ?? ''),
      'room_id' => (string) ($placement['room_id'] ?? ''),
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
