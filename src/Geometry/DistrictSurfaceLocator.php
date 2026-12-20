<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Geometry;

/**
 * Resolves which authored location a runtime room hex belongs to.
 *
 * A district surface is one campaign room compiled from many authored rooms;
 * every hex carries the group_id of the room placement it came from and the
 * surface metadata maps each group to its authored location_id. Any other
 * room is a single location identified by its own room ids.
 */
final class DistrictSurfaceLocator {

  /**
   * Identifiers of the room as a whole (runtime and source ids).
   *
   * @return array<int, string>
   */
  public static function roomLocationIds(array $room): array {
    $ids = [];
    $fields = ['room_id', 'source_room_id'];
    if (self::isDistrictSurface($room)) {
      $fields = array_merge($fields, ['district_id', 'source_dungeon_id']);
    }
    foreach ($fields as $field) {
      $id = trim((string) ($room[$field] ?? ''));
      if ($id !== '') {
        $ids[] = $id;
      }
    }
    if ($ids === []) {
      throw new \InvalidArgumentException('Room location lookup requires a room_id.');
    }
    return array_values(array_unique($ids));
  }

  /**
   * Whether the room is a compiled district surface.
   */
  public static function isDistrictSurface(array $room): bool {
    return is_array($room['metadata']['district_surface'] ?? NULL);
  }

  /**
   * Hex key => authored location_id for every hex of a district surface.
   *
   * @return array<string, string>
   *   Empty for rooms that are not district surfaces.
   */
  public static function hexLocationMap(array $room): array {
    if (!self::isDistrictSurface($room)) {
      return [];
    }
    $room_id = (string) ($room['room_id'] ?? '');
    $group_locations = [];
    foreach ((array) ($room['metadata']['district_surface']['groups'] ?? []) as $group) {
      $group_id = trim((string) ($group['group_id'] ?? ''));
      $location_id = trim((string) ($group['location_id'] ?? ''));
      if ($location_id === '' && $group_id !== '') {
        $location_id = $group_id;
      }
      if ($group_id === '' || $location_id === '') {
        throw new \UnexpectedValueException(sprintf('District surface %s has a group without group_id/location_id.', $room_id));
      }
      $group_locations[$group_id] = $location_id;
    }
    $map = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      $group_id = trim((string) ($hex['group_id'] ?? ''));
      if (!isset($group_locations[$group_id])) {
        throw new \UnexpectedValueException(sprintf('District surface %s hex %s:%s has unknown group "%s".', $room_id, $hex['q'] ?? '?', $hex['r'] ?? '?', $group_id));
      }
      $map[RoomPlacementTransformer::hexKey($hex)] = $group_locations[$group_id];
    }
    return $map;
  }

  /**
   * Location ids for a set of hexes: the room ids plus their surface groups.
   *
   * @param array $room
   *   Runtime room.
   * @param array<int, string> $hex_keys
   *   "q:r" keys inside the room.
   *
   * @return array<int, string>
   */
  public static function locationIdsForHexKeys(array $room, array $hex_keys): array {
    $ids = self::roomLocationIds($room);
    $map = self::hexLocationMap($room);
    if ($map !== []) {
      foreach ($hex_keys as $key) {
        if (!isset($map[$key])) {
          throw new \UnexpectedValueException(sprintf('Hex %s is outside district surface %s.', $key, (string) $room['room_id']));
        }
        $ids[] = $map[$key];
      }
    }
    return array_values(array_unique($ids));
  }

}
