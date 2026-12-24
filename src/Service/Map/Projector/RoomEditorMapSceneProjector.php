<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Map\Projector;

use Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog;
use Drupal\dungeoncrawler_content\Service\Map\MapSceneAssembler;

/**
 * Projects room-editor room payloads into canonical map scenes.
 */
final class RoomEditorMapSceneProjector {

  public function __construct(
    private readonly MapSceneAssembler $assembler,
    private readonly MapAssetCatalog $catalog,
  ) {}

  public function project(array $view, bool $allowed = TRUE): array {
    $room = is_array($view['room'] ?? NULL) ? $view['room'] : $view;
    $room_id = (string) ($view['room_id'] ?? $room['room_id'] ?? '');
    if ($room_id === '') {
      throw new \UnexpectedValueException('room_editor_projection_room_id_missing');
    }
    $revision = (int) ($view['revision'] ?? 1);
    $assets = [];
    $cells = [];
    $placements = [];

    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !array_key_exists('q', $hex) || !array_key_exists('r', $hex)) {
        throw new \UnexpectedValueException('room_editor_projection_hex_invalid:' . $room_id);
      }
      $q = (int) $hex['q'];
      $r = (int) $hex['r'];
      $cell_key = 'axial:' . $q . ',' . $r;
      $terrain_type = isset($hex['terrain_type']) && is_string($hex['terrain_type']) && trim($hex['terrain_type']) !== '' ? MapAssetCatalog::normalizeTerrainType($hex['terrain_type']) : NULL;
      $terrain_asset_key = NULL;
      if ($terrain_type !== NULL) {
        $asset = $this->catalog->terrain($terrain_type, $allowed);
        $assets[$asset['asset_key']] = $asset;
        $terrain_asset_key = $asset['asset_key'];
      }
      $cells[] = [
        'cell_key' => $cell_key,
        'terrain_type' => $terrain_type,
        'terrain_asset_key' => $terrain_asset_key,
        'visible' => TRUE,
        'tags' => [],
      ];
    }

    foreach ((array) ($room['placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $reference = is_array($placement['definition_ref'] ?? NULL) ? $placement['definition_ref'] : [];
      $family = strtolower((string) ($reference['family'] ?? ''));
      if ($family === 'actor') {
        continue;
      }
      $instance_id = trim((string) ($placement['instance_id'] ?? ''));
      if ($instance_id === '') {
        throw new \UnexpectedValueException('room_editor_projection_placement_id_missing:' . $room_id);
      }
      $definition_id = trim((string) ($reference['definition_id'] ?? ''));
      if ($family === '' || $definition_id === '') {
        throw new \UnexpectedValueException('room_editor_projection_placement_definition_missing:' . $instance_id);
      }
      if (!in_array($family, ['item', 'obstacle', 'trap', 'hazard'], TRUE)) {
        throw new \UnexpectedValueException('room_editor_projection_placement_family_invalid:' . $family);
      }
      $anchor = is_array($placement['anchor_hex'] ?? NULL) ? $placement['anchor_hex'] : NULL;
      if ($anchor === NULL || !array_key_exists('q', $anchor) || !array_key_exists('r', $anchor)) {
        throw new \UnexpectedValueException('room_editor_projection_placement_anchor_missing:' . $instance_id);
      }
      $cell_key = 'axial:' . (int) $anchor['q'] . ',' . (int) $anchor['r'];
      $object_ref = $family . ':' . $definition_id;
      $asset = $this->catalog->objectRef($object_ref, $allowed);
      $assets[$asset['asset_key']] = $asset;
      $facing = (int) ($placement['facing'] ?? 0);
      $rotation = (float) (((($facing % 6) + 6) % 6) * 60);
      $label = $placement['label'] ?? NULL;
      if (!is_string($label) || $label === '') {
        $label = NULL;
      }
      $id = preg_replace('/[^A-Za-z0-9:._-]/', '-', 'object:' . $instance_id);
      $placements[] = [
        'placement_id' => $id,
        'kind' => 'object',
        'object_ref' => $object_ref,
        'cell_key' => $cell_key,
        'asset_key' => $asset['asset_key'],
        'label' => $label,
        'rotation_degrees' => $rotation,
        'interactive' => FALSE,
      ];
    }

    return $this->assembler->assemble([
      'scene_id' => 'room_editor:' . $room_id,
      'revision' => max(1, $revision),
      'profile' => 'room_editor',
      'context_id' => $room_id,
      'campaign_id' => 0,
      'domain' => 'axial',
      'orientation' => 'flat_top',
      'cells' => $cells,
      'placements' => $placements,
      'assets' => array_values($assets),
    ]);
  }

}
