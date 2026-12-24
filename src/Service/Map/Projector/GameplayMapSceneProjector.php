<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Map\Projector;

use Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog;
use Drupal\dungeoncrawler_content\Service\Map\MapSceneAssembler;

/**
 * Projects gameplay visual-state payloads into canonical map scenes.
 */
final class GameplayMapSceneProjector {

  public function __construct(
    private readonly MapSceneAssembler $assembler,
    private readonly MapAssetCatalog $catalog,
  ) {}

  public function project(array $visual_state, array $options = []): array {
    $allowed = (bool) ($options['allowed'] ?? TRUE);
    $map_meta = (array) ($visual_state['map_meta'] ?? []);
    $campaign_id = (int) ($map_meta['campaign_id'] ?? 0);
    $map_id = (string) ($map_meta['map_id'] ?? $map_meta['dungeon_level_id'] ?? '');
    $district_id = (string) ($map_meta['district_id'] ?? '');
    $is_district = $district_id !== '';

    $assets = [];
    $cells = [];
    $placements = [];
    $source_map_asset = NULL;

    if ($is_district) {
      $domain = 'h3';
      $context_id = $district_id;
      $hexes = (array) ($visual_state['topology']['hexes'] ?? $visual_state['topology']['district']['hexes'] ?? []);
      foreach ($hexes as $index => $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $h3 = strtolower((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? $hex['hex_id'] ?? ''));
        if ($h3 === '' || !preg_match('/^[0-9a-f]{15}$/', $h3)) {
          continue;
        }
        $cell_key = 'h3:' . $h3;
        $terrain_type = isset($hex['terrain_type']) && is_string($hex['terrain_type']) && trim($hex['terrain_type']) !== '' ? MapAssetCatalog::normalizeTerrainType($hex['terrain_type']) : NULL;
        $terrain_asset_key = NULL;
        if ($terrain_type !== NULL) {
          $asset = $this->catalog->terrain($terrain_type, $allowed);
          $assets[$asset['asset_key']] = $asset;
          $terrain_asset_key = $asset['asset_key'];
        }
        if (!isset($cells[$cell_key])) {
          $cells[$cell_key] = [
            'cell_key' => $cell_key,
            'terrain_type' => $terrain_type,
            'terrain_asset_key' => $terrain_asset_key,
            'visible' => (bool) ($hex['is_visible'] ?? TRUE),
          ];
        }
        $this->collectObjects((array) ($hex['objects'] ?? []), $cell_key, 'district', $index, $placements, $assets, $allowed);
      }
    }
    else {
      $domain = 'axial';
      $active_room_id = (string) ($map_meta['active_room_id'] ?? '');
      $rooms = (array) ($visual_state['topology']['rooms'] ?? []);
      $context_id = $active_room_id !== '' ? $active_room_id : (string) ($rooms[0]['room_id'] ?? $map_id);
      foreach ($rooms as $room) {
        if (!is_array($room)) {
          continue;
        }
        $room_id = (string) ($room['room_id'] ?? '');
        $room_active = $active_room_id === '' || $room_id === $active_room_id;
        foreach ((array) ($room['hexes'] ?? []) as $index => $hex) {
          if (!is_array($hex) || !isset($hex['q'], $hex['r']) || !is_numeric($hex['q']) || !is_numeric($hex['r'])) {
            continue;
          }
          $cell_key = 'axial:' . (int) $hex['q'] . ',' . (int) $hex['r'];
          $terrain_type = isset($hex['terrain_type']) && is_string($hex['terrain_type']) && trim($hex['terrain_type']) !== '' ? MapAssetCatalog::normalizeTerrainType($hex['terrain_type']) : NULL;
          $terrain_asset_key = NULL;
          if ($terrain_type !== NULL) {
            $asset = $this->catalog->terrain($terrain_type, $allowed);
            $assets[$asset['asset_key']] = $asset;
            $terrain_asset_key = $asset['asset_key'];
          }
          if (!isset($cells[$cell_key])) {
            $cells[$cell_key] = [
              'cell_key' => $cell_key,
              'terrain_type' => $terrain_type,
              'terrain_asset_key' => $terrain_asset_key,
              'visible' => $room_active ? (bool) ($hex['is_visible'] ?? TRUE) : (bool) ($hex['is_discovered'] ?? FALSE),
            ];
          }
          $this->collectObjects((array) ($hex['objects'] ?? []), $cell_key, $room_id, $index, $placements, $assets, $allowed);
        }
        if ($room_active && is_array($room['source_map'] ?? NULL) && $room_id !== '') {
          $source_key = MapAssetCatalog::sourceMapKey('room', $room_id);
          $source_asset = $this->catalog->sourceMap('room:' . $room_id, $allowed);
          $assets[$source_key] = $source_asset;
          $source_map_asset = $source_key;
        }
      }
    }

    $placements = $this->uniquePlacements($placements);
    return $this->assembler->assemble([
      'scene_id' => 'gameplay:' . ($is_district ? 'district:' . $district_id : $context_id),
      'profile' => 'gameplay_map',
      'context_id' => $context_id,
      'campaign_id' => $campaign_id,
      'domain' => $domain,
      'source_map_asset_key' => $source_map_asset,
      'capabilities' => ['edit' => FALSE, 'tokens' => TRUE],
      'cells' => array_values($cells),
      'placements' => $placements,
      'assets' => array_values($assets),
      'bounds' => $options['bounds'] ?? NULL,
    ]);
  }

  private function collectObjects(array $objects, string $cell_key, string $scope, int $hex_index, array &$placements, array &$assets, bool $allowed): void {
    foreach ($objects as $object_index => $object) {
      if (!is_array($object)) {
        continue;
      }
      $object_id = trim((string) ($object['object_id'] ?? $object['object_instance_id'] ?? ''));
      if ($object_id === '') {
        continue;
      }
      $category = strtolower((string) ($object['category'] ?? 'item'));
      $target_type = in_array($category, ['item', 'obstacle', 'trap', 'hazard', 'actor'], TRUE) ? $category : 'item';
      $reference = (string) ($object['object_ref'] ?? ($target_type . ':' . $object_id));
      if (!str_contains($reference, ':')) {
        $reference = $target_type . ':' . $object_id;
      }
      $asset = $this->catalog->objectRef($reference, $allowed);
      $assets[$asset['asset_key']] = $asset;
      $kind = $target_type === 'actor' ? 'token' : 'object';
      $placement_id = $kind . ':' . $scope . ':' . $hex_index . ':' . $object_index . ':' . $object_id;
      $placement_id = preg_replace('/[^A-Za-z0-9:._-]/', '-', $placement_id);
      $placements[] = [
        'placement_id' => $placement_id,
        'kind' => $kind,
        'object_ref' => $reference,
        'cell_key' => $cell_key,
        'asset_key' => $asset['asset_key'],
        'label' => isset($object['label']) && is_string($object['label']) ? $object['label'] : NULL,
        'interactive' => FALSE,
      ];
    }
  }

  private function uniquePlacements(array $placements): array {
    $seen = [];
    foreach ($placements as $placement) {
      $id = $placement['placement_id'];
      $base = $id;
      $n = 2;
      while (isset($seen[$id])) {
        $id = $base . '-' . $n++;
      }
      $seen[$id] = TRUE;
      $placement['placement_id'] = $id;
      $unique[] = $placement;
    }
    return $unique ?? [];
  }

}
