<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Map;

/**
 * Builds and validates canonical map-scene-v1 documents.
 */
final class MapSceneAssembler {

  public const SCHEMA_VERSION = 'map-scene-v1';

  private const LAYER_LABELS = [
    'source_art' => 'Source Art',
    'terrain' => 'Terrain',
    'district_cells' => 'District Cells',
    'objects' => 'Objects',
    'grid' => 'Grid',
    'labels' => 'Labels',
    'fog' => 'Fog of War',
    'tokens' => 'Tokens',
    'overlays' => 'Overlays',
    'hud' => 'HUD',
  ];

  private const DEFAULT_CAPABILITIES = [
    'gameplay_map' => [
      'edit' => FALSE,
      'overlays' => TRUE,
      'fog_of_war' => TRUE,
      'tokens' => TRUE,
      'labels' => TRUE,
      'source_art' => TRUE,
      'measure' => TRUE,
      'pan' => TRUE,
      'zoom' => TRUE,
    ],
    'room_editor' => [
      'edit' => TRUE,
      'overlays' => TRUE,
      'fog_of_war' => TRUE,
      'tokens' => FALSE,
      'labels' => TRUE,
      'source_art' => TRUE,
      'measure' => TRUE,
      'pan' => TRUE,
      'zoom' => TRUE,
    ],
    'dungeon_editor' => [
      'edit' => TRUE,
      'overlays' => TRUE,
      'fog_of_war' => TRUE,
      'tokens' => FALSE,
      'labels' => TRUE,
      'source_art' => TRUE,
      'measure' => TRUE,
      'pan' => TRUE,
      'zoom' => TRUE,
    ],
    'world_map' => [
      'edit' => FALSE,
      'overlays' => TRUE,
      'fog_of_war' => FALSE,
      'tokens' => TRUE,
      'labels' => TRUE,
      'source_art' => FALSE,
      'measure' => TRUE,
      'pan' => TRUE,
      'zoom' => TRUE,
    ],
  ];

  private const PLACEMENT_KIND_LAYER = [
    'object' => 'objects',
    'token' => 'tokens',
    'label' => 'labels',
    'marker' => 'overlays',
  ];

  public function __construct(
    private readonly MapSceneValidator $validator,
  ) {}

  /**
   * Builds a validated canonical map scene from projector inputs.
   *
   * @param array<string, mixed> $spec
   *   Scene specification.
   *
   * @return array<string, mixed>
   */
  public function assemble(array $spec): array {
    $profile = (string) ($spec['profile'] ?? '');
    if (!in_array($profile, ['gameplay_map', 'room_editor', 'dungeon_editor', 'world_map'], TRUE)) {
      throw new \InvalidArgumentException('map_scene_profile_invalid:' . $profile);
    }

    $capabilities = ($spec['capabilities'] ?? []) + self::DEFAULT_CAPABILITIES[$profile];
    $source_map_key = $this->optionalString($spec['source_map_asset_key'] ?? NULL, 200);
    $overlays_key = $this->optionalString($spec['overlays_asset_key'] ?? NULL, 200);
    if ($capabilities['source_art'] === TRUE && $source_map_key === NULL) {
      $capabilities['source_art'] = FALSE;
    }
    if ($capabilities['overlays'] === FALSE) {
      $overlays_key = NULL;
    }

    $domain = (string) ($spec['domain'] ?? 'axial');
    $coordinate_system = [
      'domain' => $domain,
      'orientation' => (string) ($spec['orientation'] ?? 'pointy_top'),
      'hex_size' => (float) ($spec['hex_size'] ?? 32.0),
      'width' => isset($spec['width']) ? (int) $spec['width'] : NULL,
      'height' => isset($spec['height']) ? (int) $spec['height'] : NULL,
    ];

    $cells = [];
    foreach (($spec['cells'] ?? []) as $cell) {
      $cells[] = $this->normalizeCell($cell, $domain);
    }
    usort($cells, static fn(array $a, array $b) => strcmp($a['cell_key'], $b['cell_key']));

    $placements = [];
    foreach (($spec['placements'] ?? []) as $placement) {
      $placements[] = $this->normalizePlacement($placement);
    }
    usort($placements, static fn(array $a, array $b) => strcmp($a['placement_id'], $b['placement_id']));

    $assets = [];
    foreach (($spec['assets'] ?? []) as $asset) {
      if (!is_array($asset) || !isset($asset['asset_key'])) {
        throw new \InvalidArgumentException('map_scene_asset_invalid');
      }
      $assets[(string) $asset['asset_key']] = $this->normalizeAsset($asset);
    }
    ksort($assets);

    $visibility = ($spec['layer_visibility'] ?? []) + [
      'source_art' => $capabilities['source_art'] === TRUE,
      'terrain' => TRUE,
      'district_cells' => in_array($profile, ['dungeon_editor', 'world_map'], TRUE),
      'objects' => TRUE,
      'grid' => TRUE,
      'labels' => $capabilities['labels'] === TRUE,
      'fog' => $capabilities['fog_of_war'] === TRUE,
      'tokens' => $capabilities['tokens'] === TRUE,
      'overlays' => $capabilities['overlays'] === TRUE,
      'hud' => TRUE,
    ];
    $layers = $this->buildLayers($capabilities, $visibility, $source_map_key, $overlays_key);

    $camera = $this->buildCamera($spec['camera'] ?? [], $coordinate_system);
    $selection = $this->buildSelection($spec['selection'] ?? []);
    $bounds = $spec['bounds'] ?? $this->boundsFromCells($cells, $coordinate_system);

    $scene = [
      'schema_version' => self::SCHEMA_VERSION,
      'scene_id' => (string) ($spec['scene_id'] ?? ''),
      'revision' => (int) ($spec['revision'] ?? 1),
      'profile' => $profile,
      'surface_binding' => [
        'surface' => $profile,
        'context_id' => (string) ($spec['context_id'] ?? ''),
        'campaign_id' => (int) ($spec['campaign_id'] ?? 0),
      ],
      'coordinate_system' => $coordinate_system,
      'capabilities' => $capabilities,
      'bounds' => $bounds,
      'camera' => $camera,
      'layers' => $layers,
      'cells' => $cells,
      'placements' => $placements,
      'assets' => array_values($assets),
      'selection' => $selection,
    ];

    $result = $this->validator->validateScene($scene);
    $errors = $result['errors'] ?? [];
    if ($errors !== []) {
      throw new \UnexpectedValueException('map_scene_invalid: ' . implode(' | ', $errors));
    }
    return $scene;
  }

  /**
   * @param array<string, mixed> $cell
   *
   * @return array<string, mixed>
   */
  private function normalizeCell(array $cell, string $domain): array {
    $cell_key = (string) ($cell['cell_key'] ?? '');
    $cell_ref = $cell['cell_ref'] ?? NULL;
    if (!is_array($cell_ref)) {
      if ($domain === 'h3') {
        if (!str_starts_with($cell_key, 'h3:')) {
          throw new \InvalidArgumentException('map_scene_cell_key_invalid:' . $cell_key);
        }
        $cell_ref = ['domain' => 'h3', 'h3' => substr($cell_key, 3)];
      }
      else {
        if (!preg_match('/^axial:(-?[0-9]+),(-?[0-9]+)$/', $cell_key, $matches)) {
          throw new \InvalidArgumentException('map_scene_cell_key_invalid:' . $cell_key);
        }
        $cell_ref = [
          'domain' => 'axial',
          'axial' => ['q' => (int) $matches[1], 'r' => (int) $matches[2]],
        ];
      }
    }
    $tags = [];
    foreach (($cell['tags'] ?? []) as $tag) {
      $tag = (string) $tag;
      if (!in_array($tag, $tags, TRUE)) {
        $tags[] = $tag;
      }
    }
    return [
      'cell_key' => $cell_key,
      'cell_ref' => $cell_ref,
      'terrain_type' => $cell['terrain_type'] ?? NULL,
      'terrain_asset_key' => $cell['terrain_asset_key'] ?? NULL,
      'source_asset_key' => $cell['source_asset_key'] ?? NULL,
      'label' => $cell['label'] ?? NULL,
      'visible' => (bool) ($cell['visible'] ?? TRUE),
      'tags' => $tags,
    ];
  }

  /**
   * @param array<string, mixed> $placement
   *
   * @return array<string, mixed>
   */
  private function normalizePlacement(array $placement): array {
    $kind = (string) ($placement['kind'] ?? '');
    if (!isset(self::PLACEMENT_KIND_LAYER[$kind])) {
      throw new \InvalidArgumentException('map_scene_placement_kind_invalid:' . $kind);
    }
    return [
      'placement_id' => (string) ($placement['placement_id'] ?? ''),
      'kind' => $kind,
      'object_ref' => $placement['object_ref'] ?? NULL,
      'cell_key' => $placement['cell_key'] ?? NULL,
      'position' => $placement['position'] ?? NULL,
      'layer_id' => (string) ($placement['layer_id'] ?? self::PLACEMENT_KIND_LAYER[$kind]),
      'asset_key' => $placement['asset_key'] ?? NULL,
      'label' => $placement['label'] ?? NULL,
      'rotation_degrees' => (float) ($placement['rotation_degrees'] ?? 0.0),
      'scale' => (float) ($placement['scale'] ?? 1.0),
      'z_order' => (int) ($placement['z_order'] ?? 0),
      'visible' => (bool) ($placement['visible'] ?? TRUE),
      'interactive' => (bool) ($placement['interactive'] ?? FALSE),
      'hit_area' => $placement['hit_area'] ?? NULL,
    ];
  }

  /**
   * @param array<string, mixed> $asset
   *
   * @return array<string, mixed>
   */
  private function normalizeAsset(array $asset): array {
    $record = [
      'asset_key' => (string) $asset['asset_key'],
      'kind' => (string) ($asset['kind'] ?? ''),
      'variant' => $asset['variant'] ?? NULL,
      'status' => (string) ($asset['status'] ?? ''),
      'url' => $asset['url'] ?? NULL,
      'missing_reason' => $asset['missing_reason'] ?? NULL,
      'source' => $asset['source'] ?? NULL,
      'hash' => $asset['hash'] ?? NULL,
      'width' => isset($asset['width']) ? (int) $asset['width'] : NULL,
      'height' => isset($asset['height']) ? (int) $asset['height'] : NULL,
      'mime_type' => $asset['mime_type'] ?? NULL,
    ];
    $errors = $this->validator->validateAssetSemantic($record, 'asset:' . $record['asset_key']);
    if ($errors !== []) {
      throw new \UnexpectedValueException('map_scene_asset_invalid: ' . implode(' | ', $errors));
    }
    return $record;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function buildLayers(array $capabilities, array $visibility, ?string $source_map_key, ?string $overlays_key): array {
    $interactive = [
      'source_art' => FALSE,
      'terrain' => FALSE,
      'district_cells' => FALSE,
      'objects' => TRUE,
      'grid' => FALSE,
      'labels' => $capabilities['labels'] === TRUE,
      'fog' => $capabilities['fog_of_war'] === TRUE,
      'tokens' => $capabilities['tokens'] === TRUE,
      'overlays' => $capabilities['overlays'] === TRUE,
      'hud' => TRUE,
    ];
    $asset_keys = [
      'source_art' => $capabilities['source_art'] === TRUE ? $source_map_key : NULL,
      'overlays' => $overlays_key,
    ];
    $layers = [];
    foreach (MapSceneValidator::LAYER_ORDER as $id) {
      $layers[] = [
        'id' => $id,
        'label' => self::LAYER_LABELS[$id],
        'z_index' => MapSceneValidator::LAYER_Z_INDEX[$id],
        'surface_scope' => MapSceneValidator::LAYER_SCOPE[$id],
        'visible' => (bool) ($visibility[$id] ?? FALSE),
        'interactive' => $interactive[$id],
        'asset_key' => $asset_keys[$id] ?? NULL,
      ];
    }
    return $layers;
  }

  /**
   * @return array<string, mixed>
   */
  private function buildCamera(array $camera, array $coordinate_system): array {
    $width = $coordinate_system['width'];
    $height = $coordinate_system['height'];
    $viewport = $camera['viewport_size'] ?? ['width' => $width ?? 800, 'height' => $height ?? 600];
    return [
      'focus' => $camera['focus'] ?? NULL,
      'center' => $camera['center'] ?? NULL,
      'zoom' => (float) ($camera['zoom'] ?? 1.0),
      'rotation_degrees' => (float) ($camera['rotation_degrees'] ?? 0.0),
      'fit_mode' => (string) ($camera['fit_mode'] ?? 'manual'),
      'padding' => (float) ($camera['padding'] ?? 16.0),
      'viewport_size' => [
        'width' => (float) ($viewport['width'] ?? 800.0),
        'height' => (float) ($viewport['height'] ?? 600.0),
      ],
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function buildSelection(array $selection): array {
    return [
      'selected_cell_keys' => array_values($selection['selected_cell_keys'] ?? []),
      'selected_placement_ids' => array_values($selection['selected_placement_ids'] ?? []),
      'hovered_cell_key' => $selection['hovered_cell_key'] ?? NULL,
      'hovered_placement_id' => $selection['hovered_placement_id'] ?? NULL,
    ];
  }

  /**
   * @return array<string, float>
   */
  private function boundsFromCells(array $cells, array $coordinate_system): array {
    if ($cells === []) {
      return ['min_x' => 0.0, 'min_y' => 0.0, 'max_x' => 100.0, 'max_y' => 100.0];
    }
    if ($coordinate_system['domain'] === 'h3') {
      $xs = [];
      $ys = [];
      foreach ($cells as $cell) {
        $h3 = (string) ($cell['cell_ref']['h3'] ?? '');
        if ($h3 === '') {
          throw new \UnexpectedValueException('map_scene_cell_ref_h3_missing');
        }
        $center = \Drupal\dungeoncrawler_content\Support\H3SpatialHelper::h3CellCenter($h3);
        $xs[] = (float) $center['longitude'];
        $ys[] = (float) $center['latitude'];
      }
      $pad = (float) $coordinate_system['hex_size'] * 0.0001;
      return [
        'min_x' => min($xs) - $pad,
        'min_y' => min($ys) - $pad,
        'max_x' => max($xs) + $pad,
        'max_y' => max($ys) + $pad,
      ];
    }
    if ($coordinate_system['domain'] !== 'axial') {
      throw new \UnexpectedValueException('map_scene_bounds_required_for_h3');
    }
    $size = (float) $coordinate_system['hex_size'];
    $xs = [];
    $ys = [];
    foreach ($cells as $cell) {
      $axial = $cell['cell_ref']['axial'] ?? NULL;
      if (!is_array($axial)) {
        throw new \UnexpectedValueException('map_scene_cell_ref_axial_missing');
      }
      $q = (float) ($axial['q'] ?? 0);
      $r = (float) ($axial['r'] ?? 0);
      $xs[] = $size * sqrt(3.0) * ($q + ($r / 2.0));
      $ys[] = $size * 1.5 * $r;
    }
    $pad = $size;
    return [
      'min_x' => min($xs) - $pad,
      'min_y' => min($ys) - $pad,
      'max_x' => max($xs) + $pad,
      'max_y' => max($ys) + $pad,
    ];
  }

  private function optionalString(mixed $value, int $max_length): ?string {
    if ($value === NULL) {
      return NULL;
    }
    if (!is_string($value) || $value === '' || strlen($value) > $max_length) {
      throw new \InvalidArgumentException('map_scene_string_invalid');
    }
    return $value;
  }

}
