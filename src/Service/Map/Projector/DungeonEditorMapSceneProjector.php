<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Map\Projector;

use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog;
use Drupal\dungeoncrawler_content\Service\Map\MapSceneAssembler;

/**
 * Projects dungeon/district editor read models into canonical map scenes.
 */
final class DungeonEditorMapSceneProjector {

  public function __construct(
    private readonly MapSceneAssembler $assembler,
    private readonly MapAssetCatalog $catalog,
  ) {}

  public function project(array $view, bool $allowed = TRUE): array {
    $draft_id = trim((string) ($view['draft_id'] ?? ''));
    $dungeon_id = trim((string) ($view['dungeon_id'] ?? ''));
    $context_id = $draft_id !== '' ? $draft_id : $dungeon_id;
    if ($context_id === '') {
      throw new \UnexpectedValueException('dungeon_editor_projection_context_missing');
    }
    $revision = max(1, (int) ($view['revision'] ?? 1));
    $assets = [];
    $cells = [];
    $placements = [];

    foreach ((array) ($view['base_hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !array_key_exists('q', $hex) || !array_key_exists('r', $hex)) {
        throw new \UnexpectedValueException('dungeon_editor_projection_base_hex_invalid:' . $context_id);
      }
      $this->addCell((int) $hex['q'], (int) $hex['r'], $hex['terrain_type'] ?? NULL, $cells, $assets, $allowed);
    }

    foreach ((array) ($view['placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      if ($placement_id === '') {
        throw new \UnexpectedValueException('dungeon_editor_projection_placement_id_missing:' . $context_id);
      }
      $room = is_array($placement['room'] ?? NULL) ? $placement['room'] : NULL;
      if ($room === NULL) {
        continue;
      }
      $transform = [
        'origin' => is_array($placement['origin'] ?? NULL) ? $placement['origin'] : [],
        'rotation_steps' => (int) ($placement['rotation_steps'] ?? 0),
      ];
      if (!isset($transform['origin']['q'], $transform['origin']['r'])) {
        throw new \UnexpectedValueException('dungeon_editor_projection_origin_missing:' . $placement_id);
      }
      $replaces_base_terrain = ($room['room_type'] ?? NULL) === 'street'
        || ($room['size_category'] ?? NULL) === 'district';
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!is_array($hex) || !array_key_exists('q', $hex) || !array_key_exists('r', $hex)) {
          throw new \UnexpectedValueException('dungeon_editor_projection_hex_invalid:' . $placement_id);
        }
        $level = RoomPlacementTransformer::toLevel($hex, $transform);
        $this->addCell(
          (int) $level['q'],
          (int) $level['r'],
          $hex['terrain_type'] ?? NULL,
          $cells,
          $assets,
          $allowed,
          $replaces_base_terrain,
        );
      }
      foreach ((array) ($room['ports'] ?? []) as $index => $port) {
        if (!is_array($port) || !isset($port['q'], $port['r'])) {
          continue;
        }
        $level = RoomPlacementTransformer::toLevel(['q' => (int) $port['q'], 'r' => (int) $port['r']], $transform);
        $port_label = trim((string) ($port['label'] ?? $port['port_id'] ?? ''));
        if ($port_label === '') {
          continue;
        }
        $label = mb_substr($port_label, 0, 200);
        $placements[] = [
          'placement_id' => $this->safeId('label:' . $placement_id . ':port:' . $index),
          'kind' => 'label',
          'cell_key' => 'axial:' . (int) $level['q'] . ',' . (int) $level['r'],
          'label' => $label,
          'interactive' => FALSE,
        ];
      }
      foreach ((array) ($room['objects'] ?? []) as $object) {
        if (!is_array($object)) {
          continue;
        }
        $family = strtolower((string) ($object['family'] ?? ''));
        $definition_id = trim((string) ($object['definition_id'] ?? ''));
        $instance_id = trim((string) ($object['instance_id'] ?? ''));
        if ($family === 'actor') {
          continue;
        }
        if (!in_array($family, ['item', 'obstacle', 'trap', 'hazard'], TRUE) || $definition_id === '' || $instance_id === '') {
          throw new \UnexpectedValueException('dungeon_editor_projection_object_invalid:' . $placement_id . ':' . $instance_id);
        }
        $anchor = is_array($object['anchor_hex'] ?? NULL) ? $object['anchor_hex'] : NULL;
        if ($anchor === NULL || !isset($anchor['q'], $anchor['r'])) {
          throw new \UnexpectedValueException('dungeon_editor_projection_object_anchor_missing:' . $instance_id);
        }
        $level = RoomPlacementTransformer::toLevel(['q' => (int) $anchor['q'], 'r' => (int) $anchor['r']], $transform);
        $object_ref = $family . ':' . $definition_id;
        $asset = $this->catalog->objectRef($object_ref, $allowed);
        $assets[$asset['asset_key']] = $asset;
        $name = trim((string) ($object['name'] ?? ''));
        $facing = (int) ($object['facing'] ?? 0);
        $placements[] = [
          'placement_id' => $this->safeId('object:' . $placement_id . ':' . $instance_id),
          'kind' => 'object',
          'object_ref' => $object_ref,
          'cell_key' => 'axial:' . (int) $level['q'] . ',' . (int) $level['r'],
          'asset_key' => $asset['asset_key'],
          'label' => $name !== '' ? mb_substr($name, 0, 200) : NULL,
          'rotation_degrees' => (float) (((($facing % 6) + 6) % 6) * 60),
          'interactive' => FALSE,
        ];
      }
    }

    foreach ((array) ($view['storyline_items'] ?? []) as $index => $item) {
      if (!is_array($item) || !isset($item['q'], $item['r'])) {
        continue;
      }
      $name = trim((string) ($item['name'] ?? $item['item_id'] ?? ''));
      if ($name === '') {
        continue;
      }
      $placements[] = [
        'placement_id' => $this->safeId('label:storyline:' . $index . ':' . (string) ($item['item_id'] ?? '')),
        'kind' => 'label',
        'cell_key' => 'axial:' . (int) $item['q'] . ',' . (int) $item['r'],
        'label' => mb_substr($name, 0, 200),
        'interactive' => FALSE,
      ];
    }

    return $this->assembler->assemble([
      'scene_id' => 'dungeon_editor:' . $context_id,
      'revision' => $revision,
      'profile' => 'dungeon_editor',
      'context_id' => $context_id,
      'campaign_id' => 0,
      'domain' => 'axial',
      'capabilities' => ['edit' => TRUE, 'tokens' => FALSE],
      'cells' => array_values($cells),
      'placements' => $this->uniquePlacements($placements),
      'assets' => array_values($assets),
    ]);
  }

  private function addCell(
    int $q,
    int $r,
    mixed $terrain_value,
    array &$cells,
    array &$assets,
    bool $allowed,
    bool $overwrite = FALSE,
  ): void {
    $cell_key = 'axial:' . $q . ',' . $r;
    if (isset($cells[$cell_key]) && !$overwrite) {
      return;
    }
    $terrain_type = is_string($terrain_value) && trim($terrain_value) !== '' ? MapAssetCatalog::normalizeTerrainType($terrain_value) : NULL;
    $terrain_asset_key = NULL;
    if ($terrain_type !== NULL) {
      $asset = $this->catalog->terrain($terrain_type, $allowed);
      $assets[$asset['asset_key']] = $asset;
      $terrain_asset_key = $asset['asset_key'];
    }
    $cells[$cell_key] = [
      'cell_key' => $cell_key,
      'terrain_type' => $terrain_type,
      'terrain_asset_key' => $terrain_asset_key,
      'visible' => TRUE,
    ];
  }

  private function safeId(string $value): string {
    $id = preg_replace('/[^A-Za-z0-9:._-]/', '-', $value);
    return $id !== '' ? $id : 'placement';
  }

  private function uniquePlacements(array $placements): array {
    $seen = [];
    $unique = [];
    foreach ($placements as $placement) {
      $base = $placement['placement_id'];
      $id = $base;
      $n = 2;
      while (isset($seen[$id])) {
        $id = $base . '-' . $n++;
      }
      $seen[$id] = TRUE;
      $placement['placement_id'] = $id;
      $unique[] = $placement;
    }
    return $unique;
  }

}
