<?php

namespace Drupal\dungeoncrawler_content\Geometry;

/**
 * Shared containment rules for nested room placements.
 */
final class RoomPlacementContainment {

  /**
   * @return array<string, true>
   */
  public static function hexes(array $room, array $placement): array {
    $set = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !isset($hex['q'], $hex['r'])) {
        continue;
      }
      $set[self::key(RoomPlacementTransformer::toLevel($hex, $placement))] = TRUE;
    }
    return $set;
  }

  public static function key(array $hex): string {
    return (int) $hex['q'] . ':' . (int) $hex['r'];
  }

  public static function strictlyContains(array $outer, array $inner): bool {
    if (count($outer) <= count($inner) || $inner === []) {
      return FALSE;
    }
    return array_diff_key($inner, $outer) === [];
  }

  public static function nested(array $a, array $b): bool {
    return self::strictlyContains($a, $b) || self::strictlyContains($b, $a);
  }

  /**
   * Finds the smallest containing placement, excluding specified placements.
   *
   * @param array<string, array<string, true>> $footprints
   *   Transformed room footprints keyed by placement ID.
   * @param list<string> $excluded
   *   Placements that cannot be the containing room.
   */
  public static function immediateParent(array $footprints, string $child_id, array $excluded = []): ?string {
    $child = $footprints[$child_id] ?? [];
    if ($child === []) {
      return NULL;
    }
    $parent_id = NULL;
    $parent_size = PHP_INT_MAX;
    foreach ($footprints as $candidate_id => $candidate) {
      if ($candidate_id === $child_id || in_array($candidate_id, $excluded, TRUE) || count($candidate) >= $parent_size) {
        continue;
      }
      if (self::strictlyContains($candidate, $child)) {
        $parent_id = $candidate_id;
        $parent_size = count($candidate);
      }
    }
    return $parent_id;
  }

  /**
   * Finds the immediate non-excluded parent for every nested placement.
   *
   * @return array<string, string>
   *   Parent placement ID keyed by child placement ID.
   */
  public static function immediateParents(array $footprints, array $excluded = []): array {
    $parents = [];
    foreach ($footprints as $child_id => $_) {
      if (in_array($child_id, $excluded, TRUE)) {
        continue;
      }
      $parent = self::immediateParent($footprints, $child_id, $excluded);
      if ($parent !== NULL) {
        $parents[$child_id] = $parent;
      }
    }
    return $parents;
  }

  /**
   * Finds the innermost placement at a level hex, without authorizing movement.
   *
   * The caller must supply placements from one authorized level context.
   *
   * @param array<string, array<string, true>> $footprints
   *   Transformed room footprints keyed by placement ID.
   *
   * @throws \DomainException
   *   If overlapping placements cannot form one strict containment chain.
   */
  public static function innermostAtHex(array $footprints, array $hex): ?string {
    if (!isset($hex['q'], $hex['r']) || !is_int($hex['q']) || !is_int($hex['r'])) {
      throw new \InvalidArgumentException('Room ownership requires integer level q and r.');
    }
    $key = self::key($hex);
    $matches = [];
    foreach ($footprints as $id => $footprint) {
      if (isset($footprint[$key])) {
        $matches[$id] = $footprint;
      }
    }
    $ids = array_keys($matches);
    foreach ($ids as $i => $a) {
      for ($j = $i + 1, $count = count($ids); $j < $count; $j++) {
        $b = $ids[$j];
        if (!self::nested($matches[$a], $matches[$b])) {
          throw new \DomainException(sprintf('Ambiguous room ownership at level hex %s: placements %s and %s overlap without strict containment.', $key, $a, $b));
        }
      }
    }
    $innermost = NULL;
    $size = PHP_INT_MAX;
    foreach ($matches as $id => $footprint) {
      if (count($footprint) < $size) {
        $innermost = $id;
        $size = count($footprint);
      }
    }
    return $innermost;
  }

  /**
   * Invalid overlap pairs for one occupancy cell.
   *
   * @param list<string> $ids
   * @param array<string, array<string, true>> $footprints
   *
   * @return list<array{0: string, 1: string}>
   */
  public static function invalidPairs(array $ids, array $footprints): array {
    $ids = array_values(array_unique($ids));
    $pairs = [];
    for ($i = 0; $i < count($ids); $i++) {
      for ($j = $i + 1; $j < count($ids); $j++) {
        $a = $ids[$i];
        $b = $ids[$j];
        if (isset($footprints[$a], $footprints[$b]) && self::nested($footprints[$a], $footprints[$b])) {
          continue;
        }
        $pair = [$a, $b];
        sort($pair, SORT_STRING);
        $pairs[] = $pair;
      }
    }
    return $pairs;
  }

}
