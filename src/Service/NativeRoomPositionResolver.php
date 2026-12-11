<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;

/**
 * Resolves room-local positions against campaign-owned native H3 mappings.
 */
class NativeRoomPositionResolver {

  public function __construct(private readonly Connection $database) {}

  /**
   * Returns the r14 cell, or NULL for a non-native room.
   */
  public function resolve(int $campaign_id, string $room_id, ?int $q, ?int $r, ?string $dungeon_id = NULL): ?string {
    return $this->resolveWithDungeon($campaign_id, $room_id, $q, $r, $dungeon_id)['h3_index'] ?? NULL;
  }

  /**
   * Resolve presentation coordinates from the campaign actor's H3 cell.
   *
   * @param array<string>|null $dungeon_ids
   *   Restrict the lookup to the current map context, when known.
   *
   * @return array{h3_index: string, dungeon_id: string, room_id: string, q: int, r: int, level_q: int, level_r: int}
   *   Indexed location and its room-local presentation coordinates.
   */
  public function resolveH3(int $campaign_id, string $h3, ?array $dungeon_ids = NULL): array {
    $position = $this->findH3($campaign_id, $h3, $dungeon_ids);
    if ($position === NULL) {
      throw new \RuntimeException(sprintf('Campaign %d has no unique H3 location for %s.', $campaign_id, strtolower(trim($h3))));
    }
    return $position;
  }

  /**
   * Find an indexed cell in the supplied campaign districts, if one exists.
   *
   * @return array{h3_index:string,dungeon_id:string,room_id:string,q:int,r:int,level_q:int,level_r:int}|null
   *   The unique indexed location, or NULL when no matching floor is present.
   */
  public function findH3(int $campaign_id, string $h3, ?array $dungeon_ids = NULL): ?array {
    $h3 = strtolower(trim($h3));
    if ($campaign_id <= 0 || $h3 === '' || $dungeon_ids === []) {
      throw new \InvalidArgumentException('Native H3 position requires a campaign and cell.');
    }

    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c');
    $query->innerJoin('dc_campaign_maps', 'd', 'd.dungeon_id = c.dungeon_id');
    $query->fields('c', ['dungeon_id', 'room_id', 'source_q', 'source_r'])
      ->condition('d.campaign_id', $campaign_id)
      ->condition('c.h3_index', $h3)
      ->condition('c.h3_resolution', 14)
      ->condition('c.cell_role', 'room_hex');
    if ($dungeon_ids !== NULL) {
      $query->condition('c.dungeon_id', $dungeon_ids, 'IN');
    }
    $rows = $query->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    if (count($rows) !== 1) {
      throw new \RuntimeException(sprintf('Campaign %d has no unique H3 location for %s.', $campaign_id, $h3));
    }
    $row = $rows[0];
    $room_id = (string) $row['room_id'];
    $hexes = $this->nativeRoomHexes($campaign_id, $room_id);
    $matches = array_values(array_filter($hexes ?? [], static fn($hex): bool =>
      is_array($hex) && strtolower((string) ($hex['h3_index_res14'] ?? '')) === $h3
    ));
    if (count($matches) !== 1 || !is_int($matches[0]['q'] ?? NULL) || !is_int($matches[0]['r'] ?? NULL)) {
      throw new \RuntimeException(sprintf('Campaign %d H3 cell %s has no unique presentation coordinate.', $campaign_id, $h3));
    }
    return [
      'h3_index' => $h3,
      'dungeon_id' => (string) $row['dungeon_id'],
      'room_id' => $room_id,
      'q' => $matches[0]['q'],
      'r' => $matches[0]['r'],
      'level_q' => (int) $row['source_q'],
      'level_r' => (int) $row['source_r'],
    ];
  }

  /**
   * Resolve one H3 inside its authoritative world/layer tuple.
   */
  public function findTuple(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $h3,
  ): ?array {
    $h3 = strtolower(trim($h3));
    $world_id = trim($world_id);
    if ($campaign_id <= 0 || $world_id === '' || $h3 === '') {
      throw new \InvalidArgumentException('Native tuple position requires campaign, world, level, and H3.');
    }
    $maps = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('world_id', $world_id)
      ->condition('level_id', $level_id)
      ->execute()
      ->fetchCol();
    if ($maps === []) {
      return NULL;
    }
    $cells = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['dungeon_id', 'room_id', 'source_q', 'source_r'])
      ->condition('dungeon_id', array_values($maps), 'IN')
      ->condition('h3_index', $h3)
      ->condition('h3_resolution', 14)
      ->condition('cell_role', 'room_hex')
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($cells) !== 1) {
      return NULL;
    }
    $cell = $cells[0];
    $dungeon_id = (string) $cell['dungeon_id'];
    $room_id = (string) $cell['room_id'];
    return [
      'h3_index' => $h3,
      'dungeon_id' => $dungeon_id,
      'room_id' => $room_id,
      'q' => (int) $cell['source_q'],
      'r' => (int) $cell['source_r'],
      'level_q' => (int) $cell['source_q'],
      'level_r' => (int) $cell['source_r'],
    ];
  }

  /**
   * Returns campaign-owned room-local hexes, or NULL for a legacy/missing room.
   */
  public function nativeRoomHexes(int $campaign_id, string $room_id): ?array {
    $layout = $this->loadRoomLayout($campaign_id, $room_id);
    if ($layout === NULL || ($layout['metadata']['campaign_source']['h3_normalization'] ?? NULL) !== 'native_h3_level_space') {
      return NULL;
    }
    if (!is_array($layout['hexes'] ?? NULL)) {
      throw new \RuntimeException(sprintf('Campaign %d native room %s has no local hex layout.', $campaign_id, $room_id));
    }
    return $layout['hexes'];
  }

  /**
   * Resolve a native room's campaign-owned anchor in room-local coordinates.
   */
  public function resolveAnchorPosition(int $campaign_id, string $room_id): ?array {
    $hexes = $this->nativeRoomHexes($campaign_id, $room_id);
    if ($hexes === NULL) {
      return NULL;
    }
    $query = $this->database->select('dungeoncrawler_content_h3_room_anchors', 'a');
    $query->innerJoin('dc_campaign_maps', 'd', 'd.dungeon_id = a.dungeon_id');
    $anchors = $query->fields('a', ['dungeon_id', 'h3_index'])
      ->condition('d.campaign_id', $campaign_id)
      ->condition('a.room_id', $room_id)
      ->condition('a.h3_resolution', 14)
      ->range(0, 2)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($anchors) !== 1) {
      throw new \RuntimeException(sprintf('Campaign %d native room %s requires one owned H3 anchor.', $campaign_id, $room_id));
    }
    $h3 = strtolower(trim((string) $anchors[0]['h3_index']));
    $matches = array_values(array_filter($hexes, static fn($hex): bool =>
      is_array($hex) && is_string($hex['h3_index_res14'] ?? NULL)
      && strtolower($hex['h3_index_res14']) === $h3
    ));
    if (count($matches) !== 1 || !is_int($matches[0]['q'] ?? NULL) || !is_int($matches[0]['r'] ?? NULL)) {
      throw new \RuntimeException(sprintf('Campaign %d native room %s anchor %s has no unique local hex.', $campaign_id, $room_id, $h3));
    }
    $q = $matches[0]['q'];
    $r = $matches[0]['r'];
    $this->resolveWithDungeon($campaign_id, $room_id, $q, $r, (string) $anchors[0]['dungeon_id']);
    return ['q' => $q, 'r' => $r, 'h3_index_res14' => $h3];
  }

  /**
   * Resolve a native room's placement from its campaign-owned coordinates.
   *
   * @return array{origin: array{q: int, r: int}, rotation_steps: int}|null
   *   The room-to-level transform, or NULL for a legacy room.
   */
  public function resolveLevelPlacement(int $campaign_id, string $room_id): ?array {
    $layout = $this->loadRoomLayout($campaign_id, $room_id);
    if ($layout === NULL || ($layout['metadata']['campaign_source']['h3_normalization'] ?? NULL) !== 'native_h3_level_space') {
      return NULL;
    }
    $placement = $layout['metadata']['campaign_source']['level_placement'] ?? NULL;
    if (is_array($placement)) {
      return $placement;
    }
    $hexes = array_values((array) ($layout['hexes'] ?? []));
    if (count($hexes) < 2) {
      throw new \RuntimeException(sprintf('Campaign %d native room %s has insufficient mapped cells to recover its level orientation.', $campaign_id, $room_id));
    }
    $first = $hexes[0];
    $second = $hexes[1];
    $first_level = $this->resolveWithDungeon($campaign_id, $room_id, $first['q'], $first['r']);
    $second_level = $this->resolveWithDungeon($campaign_id, $room_id, $second['q'], $second['r'], $first_level['dungeon_id']);
    $local_q = $second['q'] - $first['q'];
    $local_r = $second['r'] - $first['r'];
    $level_q = $second_level['level_q'] - $first_level['level_q'];
    $level_r = $second_level['level_r'] - $first_level['level_r'];
    for ($steps = 0; $steps < RoomPlacementTransformer::EDGE_COUNT; $steps++) {
      $rotated = RoomPlacementTransformer::rotate($local_q, $local_r, $steps);
      if ($rotated['q'] === $level_q && $rotated['r'] === $level_r) {
        $origin_hex = RoomPlacementTransformer::rotate($first['q'], $first['r'], $steps);
        return [
          'origin' => ['q' => $first_level['level_q'] - $origin_hex['q'], 'r' => $first_level['level_r'] - $origin_hex['r']],
          'rotation_steps' => $steps,
        ];
      }
    }
    throw new \RuntimeException(sprintf('Campaign %d native room %s cannot recover its level orientation from owned mappings.', $campaign_id, $room_id));
  }

  /**
   * Returns the r14 cell and indexed level position, or NULL for a legacy room.
   *
   * @return array{h3_index: string, dungeon_id: string, level_q: int, level_r: int}|null
   */
  public function resolveWithDungeon(int $campaign_id, string $room_id, ?int $q, ?int $r, ?string $dungeon_id = NULL): ?array {
    $layout = $this->loadRoomLayout($campaign_id, $room_id);
    if ($layout === NULL) {
      if ($q === NULL && $r === NULL) {
        return NULL;
      }
      throw new \RuntimeException(sprintf('Campaign %d room %s is missing or ambiguous.', $campaign_id, $room_id));
    }
    if (($layout['metadata']['campaign_source']['h3_normalization'] ?? NULL) !== 'native_h3_level_space') {
      return NULL;
    }
    if ($q === NULL || $r === NULL) {
      throw new \InvalidArgumentException('Native room movement requires explicit integer q and r coordinates.');
    }

    $matches = [];
    foreach ((array) ($layout['hexes'] ?? []) as $hex) {
      if (is_array($hex) && ($hex['q'] ?? NULL) === $q && ($hex['r'] ?? NULL) === $r) {
        $matches[] = $hex;
      }
    }
    if (count($matches) !== 1 || !is_string($matches[0]['h3_index_res14'] ?? NULL)) {
      throw new \RuntimeException(sprintf('Native campaign room %s has no unique H3 cell at %d:%d.', $room_id, $q, $r));
    }
    $h3 = strtolower($matches[0]['h3_index_res14']);
    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c');
    $query->innerJoin('dc_campaign_maps', 'd', 'd.dungeon_id = c.dungeon_id');
    $query->fields('c', ['h3_index', 'dungeon_id', 'source_q', 'source_r'])
      ->condition('d.campaign_id', $campaign_id)
      ->condition('c.room_id', $room_id)
      ->condition('c.cell_role', 'room_hex')
      ->condition('c.h3_resolution', 14)
      ->condition('c.h3_index', $h3);
    if ($dungeon_id !== NULL) {
      if (trim($dungeon_id) === '') {
        throw new \InvalidArgumentException('Native H3 position requires a non-empty dungeon ID.');
      }
      $query->condition('c.dungeon_id', $dungeon_id);
    }
    $rows = $query
      ->range(0, 2)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) !== 1) {
      throw new \RuntimeException(sprintf('Native campaign room %s has no unique authoritative H3 mapping for %s.', $room_id, $h3));
    }
    return [
      'h3_index' => $h3,
      'dungeon_id' => (string) $rows[0]['dungeon_id'],
      'level_q' => (int) $rows[0]['source_q'],
      'level_r' => (int) $rows[0]['source_r'],
    ];
  }

  private function loadRoomLayout(int $campaign_id, string $room_id): ?array {
    $room_rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 2)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($room_rows === []) {
      return NULL;
    }
    if (count($room_rows) !== 1 || ($room_rows[0]['room_id'] ?? NULL) !== $room_id) {
      throw new \RuntimeException(sprintf('Campaign %d room %s is missing or ambiguous.', $campaign_id, $room_id));
    }
    $layout = json_decode((string) $room_rows[0]['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($layout)) {
      throw new \RuntimeException(sprintf('Campaign %d room %s layout is invalid.', $campaign_id, $room_id));
    }
    return $layout;
  }

}
