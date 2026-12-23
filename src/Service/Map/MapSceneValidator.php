<?php

namespace Drupal\dungeoncrawler_content\Service\Map;

use Drupal\dungeoncrawler_content\Service\StateValidationService;

/**
 * Validates MapScene and MapScenePatch semantic invariants.
 *
 * The generic schema validator in StateValidationService enforces property
 * types, enums, patterns, numeric minimums, and required/additional property
 * rules. This validator layers cross-field invariants on top of that:
 * canonical layer order, reference integrity, profile/capability
 * consistency, explicit asset state rules, and patch operation legality.
 */
class MapSceneValidator {

  public const SCENE_SCHEMA_VERSION = 'map-scene-v1';
  public const PATCH_SCHEMA_VERSION = 'map-scene-patch-v1';

  /**
   * Canonical layer order, back to front.
   */
  public const LAYER_ORDER = [
    'source_art',
    'terrain',
    'district_cells',
    'objects',
    'grid',
    'labels',
    'fog',
    'tokens',
    'overlays',
    'hud',
  ];

  /**
   * Canonical z-index per layer.
   */
  public const LAYER_Z_INDEX = [
    'source_art' => 5,
    'terrain' => 10,
    'district_cells' => 15,
    'objects' => 20,
    'grid' => 25,
    'labels' => 30,
    'fog' => 35,
    'tokens' => 40,
    'overlays' => 45,
    'hud' => 50,
  ];

  /**
   * Canonical coordinate scope per layer.
   */
  public const LAYER_SCOPE = [
    'source_art' => 'world',
    'terrain' => 'world',
    'district_cells' => 'world',
    'objects' => 'world',
    'grid' => 'world',
    'labels' => 'world',
    'fog' => 'world',
    'tokens' => 'world',
    'overlays' => 'world',
    'hud' => 'screen',
  ];

  /**
   * Capability gating layer visibility.
   */
  private const LAYER_CAPABILITY = [
    'source_art' => 'source_art',
    'overlays' => 'overlays',
    'labels' => 'labels',
    'fog' => 'fog_of_war',
    'tokens' => 'tokens',
  ];

  /**
   * Surfaces allowed to edit a scene.
   */
  private const EDITOR_PROFILES = ['room_editor', 'dungeon_editor'];

  /**
   * Required placement layer per placement kind.
   */
  private const PLACEMENT_KIND_LAYER = [
    'object' => 'objects',
    'token' => 'tokens',
    'label' => 'labels',
    'marker' => 'overlays',
  ];

  /**
   * Required asset kind per placement kind, when an asset key is present.
   */
  private const PLACEMENT_KIND_ASSET = [
    'object' => 'object',
    'token' => 'token',
    'label' => NULL,
    'marker' => 'overlay',
  ];

  /**
   * Required payload fields per patch operation.
   */
  private const OP_REQUIRED_FIELDS = [
    'set_selection' => ['selection'],
    'set_camera' => ['camera'],
    'set_layer_visibility' => ['layer_id', 'visible'],
    'set_capabilities' => ['capabilities'],
    'set_asset' => ['asset'],
  ];

  /**
   * Allowed patch sources per operation.
   */
  private const OP_ALLOWED_SOURCES = [
    'set_selection' => ['interaction', 'surface'],
    'set_camera' => ['viewport', 'interaction', 'surface'],
    'set_layer_visibility' => ['interaction', 'surface'],
    'set_capabilities' => ['surface'],
    'set_asset' => ['asset_loader'],
  ];

  /**
   * Optional payload fields accepted on patch operations.
   */
  private const OP_OPTIONAL_FIELDS = [
    'set_selection' => [],
    'set_camera' => [],
    'set_layer_visibility' => [],
    'set_capabilities' => [],
    'set_asset' => [],
  ];

  /**
   * Constructs the validator.
   */
  public function __construct(protected StateValidationService $stateValidation) {}

  /**
   * Validates a MapScene document.
   *
   * @param array $scene
   *   Scene document to validate.
   *
   * @return array
   *   Validation result: ['valid' => bool, 'errors' => string[]].
   */
  public function validateScene(array $scene): array {
    $result = $this->stateValidation->validateRegisteredContract($scene, 'map_scene');
    $errors = $result['errors'] ?? [];

    $errors = array_merge($errors, $this->validateSceneInvariants($scene));

    return [
      'valid' => $errors === [],
      'errors' => array_values(array_unique($errors)),
    ];
  }

  /**
   * Validates a MapScenePatch against optional current scene context.
   *
   * @param array $patch
   *   Patch document to validate.
   * @param array|null $scene
   *   Current scene document the patch targets, when available.
   *
   * @return array
   *   Validation result: ['valid' => bool, 'errors' => string[]].
   */
  public function validatePatch(array $patch, ?array $scene = NULL): array {
    $result = $this->stateValidation->validateRegisteredContract($patch, 'map_scene_patch');
    $errors = $result['errors'] ?? [];

    $errors = array_merge($errors, $this->validatePatchInvariants($patch, $scene));

    return [
      'valid' => $errors === [],
      'errors' => array_values(array_unique($errors)),
    ];
  }

  /**
   * Validates MapScene cross-field invariants.
   *
   * @param array $scene
   *   Scene document.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateSceneInvariants(array $scene): array {
    $errors = [];

    if (($scene['schema_version'] ?? NULL) !== self::SCENE_SCHEMA_VERSION) {
      $errors[] = 'scene.schema_version: expected "' . self::SCENE_SCHEMA_VERSION . '".';
    }

    $profile = $scene['profile'] ?? NULL;
    $capabilities = isset($scene['capabilities']) && is_array($scene['capabilities']) ? $scene['capabilities'] : [];

    $errors = array_merge($errors, $this->validateCapabilities($capabilities, $profile, 'scene.capabilities'));
    $errors = array_merge($errors, $this->validateScenarioBindings($scene, $profile));
    $errors = array_merge($errors, $this->validateBounds($scene['bounds'] ?? NULL));
    $errors = array_merge($errors, $this->validateLayers($scene['layers'] ?? NULL, $capabilities));

    $asset_index = $this->indexAssets($scene['assets'] ?? NULL, $errors);
    $cell_index = $this->indexCells($scene['cells'] ?? NULL, $asset_index, $errors);
    $placement_index = $this->indexPlacements($scene['placements'] ?? NULL, $asset_index, $cell_index, $capabilities, $errors);

    $errors = array_merge($errors, $this->validateCamera($scene['camera'] ?? NULL, $scene['bounds'] ?? NULL, $cell_index));
    $errors = array_merge($errors, $this->validateSelection($scene['selection'] ?? NULL, $cell_index, $placement_index));

    return $errors;
  }

  /**
   * Validates profile and capability consistency.
   *
   * @param array $capabilities
   *   Capability flags.
   * @param string|null $profile
   *   Scene profile.
   * @param string $path
   *   Error path prefix.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateCapabilities(array $capabilities, ?string $profile, string $path): array {
    $errors = [];

    if (!in_array($profile, ['gameplay_map', 'room_editor', 'dungeon_editor', 'world_map'], TRUE)) {
      return $errors;
    }

    $is_editor = in_array($profile, self::EDITOR_PROFILES, TRUE);
    $edit = $capabilities['edit'] ?? NULL;
    if ($is_editor && $edit !== TRUE) {
      $errors[] = $path . '.edit: editor profiles require edit capability.';
    }
    if ($profile === 'gameplay_map' && $edit !== FALSE) {
      $errors[] = $path . '.edit: gameplay_map must not advertise edit capability.';
    }

    $tokens = $capabilities['tokens'] ?? NULL;
    if ($is_editor && $tokens !== FALSE) {
      $errors[] = $path . '.tokens: editor profiles must not advertise token layer capability.';
    }

    return $errors;
  }

  /**
   * Validates scene profile versus coordinate/surface binding declarations.
   *
   * @param array $scene
   *   Scene document.
   * @param string|null $profile
   *   Scene profile.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateScenarioBindings(array $scene, ?string $profile): array {
    $errors = [];

    $binding = $scene['surface_binding'] ?? NULL;
    if (!is_array($binding)) {
      return $errors;
    }

    $expected_domains = [
      'gameplay_map' => ['axial', 'h3'],
      'room_editor' => ['axial'],
      'dungeon_editor' => ['h3', 'axial'],
      'world_map' => ['h3'],
    ];
    $domain = $scene['coordinate_system']['domain'] ?? NULL;
    if ($profile !== NULL && $domain !== NULL && isset($expected_domains[$profile]) && !in_array($domain, $expected_domains[$profile], TRUE)) {
      $errors[] = 'scene.coordinate_system.domain: profile "' . $profile . '" does not support domain "' . $domain . '".';
    }

    $surface = $scene['surface_binding']['surface'] ?? NULL;
    if (is_string($surface) && $profile !== NULL && $surface !== $profile) {
      $errors[] = 'scene.surface_binding.surface: must equal scene.profile "' . $profile . '".';
    }

    return $errors;
  }

  /**
   * Validates scene bounds ordering and finiteness.
   *
   * @param mixed $bounds
   *   Bounds object or null.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateBounds(mixed $bounds): array {
    $errors = [];
    if ($bounds === NULL) {
      return $errors;
    }
    if (!is_array($bounds)) {
      return ['scene.bounds: must be an object or null.'];
    }
    foreach (['min_x', 'min_y', 'max_x', 'max_y'] as $key) {
      if (!array_key_exists($key, $bounds) || !is_numeric($bounds[$key]) || !is_finite((float) $bounds[$key])) {
        $errors[] = 'scene.bounds.' . $key . ': must be a finite number.';
      }
    }
    if ($errors === [] && ($bounds['min_x'] > $bounds['max_x'] || $bounds['min_y'] > $bounds['max_y'])) {
      $errors[] = 'scene.bounds: min values must be less than or equal to max values.';
    }
    return $errors;
  }

  /**
   * Validates canonical layer definitions.
   *
   * @param mixed $layers
   *   Layers list.
   * @param array $capabilities
   *   Capability flags.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateLayers(mixed $layers, array $capabilities): array {
    $errors = [];
    if (!is_array($layers)) {
      return ['scene.layers: must be an array.'];
    }

    $ids = array_values(array_map(
      static fn($layer) => is_array($layer) ? ($layer['id'] ?? NULL) : NULL,
      $layers
    ));

    if ($ids !== self::LAYER_ORDER) {
      $errors[] = 'scene.layers: must contain exactly the canonical layer order: ' . implode(', ', self::LAYER_ORDER) . '.';
    }

    $seen = [];
    foreach ($layers as $index => $layer) {
      if (!is_array($layer)) {
        continue;
      }
      $id = $layer['id'] ?? NULL;
      $path = 'scene.layers[' . $index . ']';
      if (!is_string($id) || !isset(self::LAYER_Z_INDEX[$id])) {
        $errors[] = $path . '.id: unknown layer id.';
        continue;
      }
      if (isset($seen[$id])) {
        $errors[] = $path . '.id: duplicate layer "' . $id . '".';
      }
      $seen[$id] = TRUE;

      if (($layer['z_index'] ?? NULL) !== self::LAYER_Z_INDEX[$id]) {
        $errors[] = $path . '.z_index: layer "' . $id . '" requires z_index ' . self::LAYER_Z_INDEX[$id] . '.';
      }
      if (($layer['surface_scope'] ?? NULL) !== self::LAYER_SCOPE[$id]) {
        $errors[] = $path . '.surface_scope: layer "' . $id . '" requires surface_scope "' . self::LAYER_SCOPE[$id] . '".';
      }

      $asset_key = $layer['asset_key'] ?? NULL;
      $capability_key = self::LAYER_CAPABILITY[$id] ?? NULL;

      if ($id === 'source_art') {
        if (($capabilities['source_art'] ?? FALSE) === TRUE && !is_string($asset_key)) {
          $errors[] = $path . '.asset_key: source_art capability requires a source_map asset_key.';
        }
        if (($capabilities['source_art'] ?? FALSE) === FALSE && $asset_key !== NULL) {
          $errors[] = $path . '.asset_key: source_art layer must not reference an asset when capability is false.';
        }
      }
      elseif ($id === 'overlays') {
        if (($capabilities['overlays'] ?? FALSE) === FALSE && $asset_key !== NULL) {
          $errors[] = $path . '.asset_key: overlays layer must not reference an asset when capability is false.';
        }
      }
      elseif ($asset_key !== NULL) {
        $errors[] = $path . '.asset_key: only source_art and overlays layers may reference an asset.';
      }

      if ($capability_key !== NULL && ($capabilities[$capability_key] ?? NULL) === FALSE && ($layer['visible'] ?? NULL) === TRUE) {
        $errors[] = $path . '.visible: layer "' . $id . '" cannot be visible when capability "' . $capability_key . '" is false.';
      }
    }

    return $errors;
  }

  /**
   * Indexes and validates assets.
   *
   * @param mixed $assets
   *   Assets list.
   * @param array $errors
   *   Error accumulator.
   *
   * @return array<string, array>
   *   Asset index keyed by asset_key.
   */
  private function indexAssets(mixed $assets, array &$errors): array {
    $index = [];
    if (!is_array($assets)) {
      $errors[] = 'scene.assets: must be an array.';
      return $index;
    }

    foreach ($assets as $position => $asset) {
      if (!is_array($asset)) {
        continue;
      }
      $path = 'scene.assets[' . $position . ']';
      $key = $asset['asset_key'] ?? NULL;
      if (!is_string($key) || $key === '') {
        $errors[] = $path . '.asset_key: must be a non-empty string.';
        continue;
      }
      if (isset($index[$key])) {
        $errors[] = $path . '.asset_key: duplicate asset "' . $key . '".';
      }
      else {
        $index[$key] = $asset;
      }
      $errors = array_merge($errors, $this->validateAssetSemantic($asset, $path));
    }

    return $index;
  }

  /**
   * Validates explicit asset state semantics and identity.
   *
   * @param array $asset
   *   Asset document.
   * @param string $path
   *   Error path prefix.
   *
   * @return string[]
   *   Error messages.
   */
  public function validateAssetSemantic(array $asset, string $path = 'asset'): array {
    $errors = [];
    $key = $asset['asset_key'] ?? NULL;
    $kind = $asset['kind'] ?? NULL;
    $status = $asset['status'] ?? NULL;
    $url = $asset['url'] ?? NULL;
    $reason = $asset['missing_reason'] ?? NULL;
    $width = $asset['width'] ?? NULL;
    $height = $asset['height'] ?? NULL;
    $mime_type = $asset['mime_type'] ?? NULL;
    $hash = $asset['hash'] ?? NULL;

    if (is_string($key) && is_string($kind) && !str_starts_with($key, $kind . ':')) {
      $errors[] = $path . '.asset_key: must be prefixed with "' . $kind . ':".';
    }

    if (!in_array($status, ['available', 'missing', 'not_applicable'], TRUE)) {
      return $errors;
    }

    if ($status === 'available') {
      if (!is_string($url) || $url === '') {
        $errors[] = $path . '.url: available assets require a non-empty URL.';
      }
      if ($reason !== NULL) {
        $errors[] = $path . '.missing_reason: available assets must have null missing_reason.';
      }
      if (!is_string($mime_type) || $mime_type === '') {
        $errors[] = $path . '.mime_type: available assets require a MIME type.';
      }
      if (!is_int($width) || $width <= 0 || !is_int($height) || $height <= 0) {
        $errors[] = $path . ': available assets require positive integer width and height.';
      }
    }
    elseif ($status === 'missing') {
      if ($url !== NULL) {
        $errors[] = $path . '.url: missing assets must have null url.';
      }
      if (!is_string($reason) || $reason === '') {
        $errors[] = $path . '.missing_reason: missing assets require an explicit missing_reason.';
      }
      if ($width !== NULL || $height !== NULL) {
        $errors[] = $path . ': missing assets must have null width and height.';
      }
      if ($mime_type !== NULL) {
        $errors[] = $path . '.mime_type: missing assets must have null mime_type.';
      }
      if ($hash !== NULL) {
        $errors[] = $path . '.hash: missing assets must have null hash.';
      }
    }
    elseif ($status === 'not_applicable') {
      if ($url !== NULL || $reason !== NULL || $width !== NULL || $height !== NULL || $mime_type !== NULL || $hash !== NULL) {
        $errors[] = $path . ': not_applicable assets must have null url, missing_reason, width, height, mime_type, and hash.';
      }
    }

    return $errors;
  }

  /**
   * Indexes and validates cells.
   *
   * @param mixed $cells
   *   Cells list.
   * @param array $asset_index
   *   Asset index.
   * @param array $errors
   *   Error accumulator.
   *
   * @return array<string, array>
   *   Cell index keyed by cell_key.
   */
  private function indexCells(mixed $cells, array $asset_index, array &$errors): array {
    $index = [];
    if (!is_array($cells)) {
      $errors[] = 'scene.cells: must be an array.';
      return $index;
    }

    foreach ($cells as $position => $cell) {
      if (!is_array($cell)) {
        continue;
      }
      $path = 'scene.cells[' . $position . ']';
      $key = $cell['cell_key'] ?? NULL;
      if (!is_string($key)) {
        continue;
      }
      if (isset($index[$key])) {
        $errors[] = $path . '.cell_key: duplicate cell "' . $key . '".';
      }
      else {
        $index[$key] = $cell;
      }

      $errors = array_merge($errors, $this->validateCellKeyAgainstRef($cell, $path));
      $errors = array_merge($errors, $this->validateCellAssets($cell, $asset_index, $path));
    }

    return $index;
  }

  /**
   * Validates cell_ref and cell_key agreement.
   *
   * @param array $cell
   *   Cell document.
   * @param string $path
   *   Error path prefix.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateCellKeyAgainstRef(array $cell, string $path): array {
    $errors = [];
    $key = $cell['cell_key'] ?? NULL;
    $ref = $cell['cell_ref'] ?? NULL;
    if (!is_string($key) || !is_array($ref)) {
      return $errors;
    }

    $domain = $ref['domain'] ?? NULL;
    $axial = $ref['axial'] ?? NULL;
    $h3 = $ref['h3'] ?? NULL;

    if ($domain === 'axial') {
      if (!is_array($axial) || !array_key_exists('q', $axial) || !array_key_exists('r', $axial)) {
        $errors[] = $path . '.cell_ref: axial domain requires axial coordinates.';
        return $errors;
      }
      if (array_key_exists('h3', $ref)) {
        $errors[] = $path . '.cell_ref: axial domain must not include h3.';
      }
      $expected = 'axial:' . $axial['q'] . ',' . $axial['r'];
      if ($key !== $expected) {
        $errors[] = $path . '.cell_key: must equal "' . $expected . '".';
      }
    }
    elseif ($domain === 'h3') {
      if (!is_string($h3)) {
        $errors[] = $path . '.cell_ref: h3 domain requires an h3 index.';
        return $errors;
      }
      if (array_key_exists('axial', $ref)) {
        $errors[] = $path . '.cell_ref: h3 domain must not include axial.';
      }
      $expected = 'h3:' . $h3;
      if ($key !== $expected) {
        $errors[] = $path . '.cell_key: must equal "' . $expected . '".';
      }
    }
    else {
      $errors[] = $path . '.cell_ref.domain: must be "axial" or "h3".';
    }

    return $errors;
  }

  /**
   * Validates cell terrain and source art asset references.
   *
   * @param array $cell
   *   Cell document.
   * @param array $asset_index
   *   Asset index.
   * @param string $path
   *   Error path prefix.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateCellAssets(array $cell, array $asset_index, string $path): array {
    $errors = [];
    $terrain_type = $cell['terrain_type'] ?? NULL;
    $terrain_asset = $cell['terrain_asset_key'] ?? NULL;

    if (($terrain_type === NULL) !== ($terrain_asset === NULL)) {
      $errors[] = $path . ': terrain_type and terrain_asset_key must either both be set or both be null.';
    }
    if (is_string($terrain_type) && is_string($terrain_asset)) {
      if (!isset($asset_index[$terrain_asset])) {
        $errors[] = $path . '.terrain_asset_key: unknown asset "' . $terrain_asset . '".';
      }
      else {
        $asset = $asset_index[$terrain_asset];
        if (($asset['kind'] ?? NULL) !== 'terrain') {
          $errors[] = $path . '.terrain_asset_key: asset "' . $terrain_asset . '" must have kind "terrain".';
        }
        if (($asset['status'] ?? NULL) === 'not_applicable') {
          $errors[] = $path . '.terrain_asset_key: terrain cell cannot reference a not_applicable asset.';
        }
      }
    }
    elseif (is_string($terrain_asset)) {
      $errors[] = $path . '.terrain_asset_key: requires terrain_type.';
    }
    elseif (is_string($terrain_type)) {
      $errors[] = $path . '.terrain_type: requires terrain_asset_key.';
    }

    $source_asset = $cell['source_asset_key'] ?? NULL;
    if (is_string($source_asset)) {
      if (!isset($asset_index[$source_asset])) {
        $errors[] = $path . '.source_asset_key: unknown asset "' . $source_asset . '".';
      }
      else {
        $asset = $asset_index[$source_asset];
        if (($asset['kind'] ?? NULL) !== 'source_map') {
          $errors[] = $path . '.source_asset_key: asset "' . $source_asset . '" must have kind "source_map".';
        }
        if (($asset['status'] ?? NULL) === 'not_applicable') {
          $errors[] = $path . '.source_asset_key: cell cannot reference a not_applicable asset.';
        }
      }
    }

    return $errors;
  }

  /**
   * Indexes and validates placements.
   *
   * @param mixed $placements
   *   Placements list.
   * @param array $asset_index
   *   Asset index.
   * @param array $cell_index
   *   Cell index.
   * @param array $capabilities
   *   Capability flags.
   * @param array $errors
   *   Error accumulator.
   *
   * @return array<string, array>
   *   Placement index keyed by placement_id.
   */
  private function indexPlacements(mixed $placements, array $asset_index, array $cell_index, array $capabilities, array &$errors): array {
    $index = [];
    if (!is_array($placements)) {
      $errors[] = 'scene.placements: must be an array.';
      return $index;
    }

    foreach ($placements as $position => $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $path = 'scene.placements[' . $position . ']';
      $id = $placement['placement_id'] ?? NULL;
      if (!is_string($id)) {
        continue;
      }
      if (isset($index[$id])) {
        $errors[] = $path . '.placement_id: duplicate placement "' . $id . '".';
      }
      else {
        $index[$id] = $placement;
      }

      $errors = array_merge($errors, $this->validatePlacementSemantic($placement, $asset_index, $cell_index, $capabilities, $path));
    }

    return $index;
  }

  /**
   * Validates placement semantics.
   *
   * @param array $placement
   *   Placement document.
   * @param array $asset_index
   *   Asset index.
   * @param array $cell_index
   *   Cell index.
   * @param array $capabilities
   *   Capability flags.
   * @param string $path
   *   Error path prefix.
   *
   * @return string[]
   *   Error messages.
   */
  private function validatePlacementSemantic(array $placement, array $asset_index, array $cell_index, array $capabilities, string $path): array {
    $errors = [];
    $kind = $placement['kind'] ?? NULL;
    $layer = $placement['layer_id'] ?? NULL;
    $asset_key = $placement['asset_key'] ?? NULL;
    $object_ref = $placement['object_ref'] ?? NULL;
    $cell_key = $placement['cell_key'] ?? NULL;
    $position = $placement['position'] ?? NULL;
    $label = $placement['label'] ?? NULL;

    if (!in_array($kind, ['object', 'token', 'label', 'marker'], TRUE)) {
      return $errors;
    }

    $expected_layer = self::PLACEMENT_KIND_LAYER[$kind];
    if ($layer !== $expected_layer) {
      $errors[] = $path . '.layer_id: placement kind "' . $kind . '" must use layer "' . $expected_layer . '".';
    }

    $capability_key = [
      'token' => 'tokens',
      'label' => 'labels',
      'marker' => 'overlays',
    ][$kind] ?? NULL;
    if ($capability_key !== NULL && ($capabilities[$capability_key] ?? NULL) !== TRUE) {
      $errors[] = $path . '.kind: placement kind "' . $kind . '" requires capability "' . $capability_key . '".';
    }

    if ($cell_key === NULL && $position === NULL) {
      $errors[] = $path . ': placement requires cell_key or position.';
    }
    if (is_string($cell_key) && !isset($cell_index[$cell_key])) {
      $errors[] = $path . '.cell_key: unknown cell "' . $cell_key . '".';
    }
    if (is_array($position)) {
      foreach (['x', 'y'] as $axis) {
        if (!array_key_exists($axis, $position) || !is_numeric($position[$axis]) || !is_finite((float) $position[$axis])) {
          $errors[] = $path . '.position.' . $axis . ': must be a finite number.';
        }
      }
    }

    $requires_object_ref = in_array($kind, ['object', 'token'], TRUE);
    if ($requires_object_ref && (!is_string($object_ref) || $object_ref === '')) {
      $errors[] = $path . '.object_ref: kind "' . $kind . '" requires object_ref.';
    }
    if (!$requires_object_ref && $object_ref !== NULL) {
      $errors[] = $path . '.object_ref: kind "' . $kind . '" must not include object_ref.';
    }

    $required_asset_kind = self::PLACEMENT_KIND_ASSET[$kind] ?? NULL;
    if ($required_asset_kind === NULL) {
      if ($asset_key !== NULL) {
        $errors[] = $path . '.asset_key: kind "' . $kind . '" must not include asset_key.';
      }
    }
    elseif ($kind !== 'marker' && !is_string($asset_key)) {
      $errors[] = $path . '.asset_key: kind "' . $kind . '" requires asset_key.';
    }
    if (is_string($asset_key)) {
      if (!isset($asset_index[$asset_key])) {
        $errors[] = $path . '.asset_key: unknown asset "' . $asset_key . '".';
      }
      else {
        $asset = $asset_index[$asset_key];
        if ($required_asset_kind !== NULL && ($asset['kind'] ?? NULL) !== $required_asset_kind) {
          $errors[] = $path . '.asset_key: asset "' . $asset_key . '" must have kind "' . $required_asset_kind . '".';
        }
      }
    }

    if ($kind === 'label' && (!is_string($label) || trim($label) === '')) {
      $errors[] = $path . '.label: label placements require a non-empty label.';
    }
    if (is_string($label) && trim($label) === '') {
      $errors[] = $path . '.label: must not be an empty string.';
    }

    $interactive = $placement['interactive'] ?? NULL;
    $hit_area = $placement['hit_area'] ?? NULL;
    if ($interactive === TRUE) {
      if (!is_array($hit_area)) {
        $errors[] = $path . '.hit_area: interactive placements require hit_area.';
      }
      else {
        if (($hit_area['width'] ?? 0) <= 0 || ($hit_area['height'] ?? 0) <= 0) {
          $errors[] = $path . '.hit_area: width and height must be positive for interactive placements.';
        }
      }
    }
    elseif ($interactive === FALSE && $hit_area !== NULL) {
      $errors[] = $path . '.hit_area: non-interactive placements must have null hit_area.';
    }

    return $errors;
  }

  /**
   * Validates camera semantics against bounds and cell set.
   *
   * @param mixed $camera
   *   Camera document.
   * @param mixed $bounds
   *   Scene bounds.
   * @param array $cell_index
   *   Cell index.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateCamera(mixed $camera, mixed $bounds, array $cell_index): array {
    $errors = [];
    if (!is_array($camera)) {
      return ['scene.camera: must be an object.'];
    }

    $focus = $camera['focus'] ?? NULL;
    if (is_string($focus) && !isset($cell_index[$focus])) {
      $errors[] = 'scene.camera.focus: unknown cell "' . $focus . '".';
    }

    $fit_mode = $camera['fit_mode'] ?? NULL;
    if ($fit_mode === 'fit_bounds' && $bounds === NULL) {
      $errors[] = 'scene.camera.fit_mode: fit_bounds requires scene bounds.';
    }
    if ($fit_mode === 'fit_active_cell' && $focus === NULL) {
      $errors[] = 'scene.camera.fit_mode: fit_active_cell requires camera focus.';
    }

    if (isset($camera['center']) && is_array($camera['center'])) {
      foreach (['x', 'y'] as $axis) {
        if (!array_key_exists($axis, $camera['center']) || !is_numeric($camera['center'][$axis]) || !is_finite((float) $camera['center'][$axis])) {
          $errors[] = 'scene.camera.center.' . $axis . ': must be a finite number.';
        }
      }
    }

    return $errors;
  }

  /**
   * Validates selection references.
   *
   * @param mixed $selection
   *   Selection object.
   * @param array $cell_index
   *   Cell index.
   * @param array $placement_index
   *   Placement index.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateSelection(mixed $selection, array $cell_index, array $placement_index): array {
    $errors = [];
    if (!is_array($selection)) {
      return ['scene.selection: must be an object.'];
    }

    foreach ((['selected_cell_keys' => $cell_index, 'selected_placement_ids' => $placement_index]) as $field => $index) {
      $values = $selection[$field] ?? [];
      if (!is_array($values)) {
        continue;
      }
      foreach ($values as $position => $value) {
        if (!is_string($value) || !isset($index[$value])) {
          $errors[] = 'scene.selection.' . $field . '[' . $position . ']: unknown reference "' . (string) $value . '".';
        }
      }
    }

    $hovered_cell = $selection['hovered_cell_key'] ?? NULL;
    if (is_string($hovered_cell) && !isset($cell_index[$hovered_cell])) {
      $errors[] = 'scene.selection.hovered_cell_key: unknown cell "' . $hovered_cell . '".';
    }
    $hovered_placement = $selection['hovered_placement_id'] ?? NULL;
    if (is_string($hovered_placement) && !isset($placement_index[$hovered_placement])) {
      $errors[] = 'scene.selection.hovered_placement_id: unknown placement "' . $hovered_placement . '".';
    }

    return $errors;
  }

  /**
   * Validates patch cross-field invariants.
   *
   * @param array $patch
   *   Patch document.
   * @param array|null $scene
   *   Current scene context.
   *
   * @return string[]
   *   Error messages.
   */
  private function validatePatchInvariants(array $patch, ?array $scene): array {
    $errors = [];

    if (($patch['schema_version'] ?? NULL) !== self::PATCH_SCHEMA_VERSION) {
      $errors[] = 'patch.schema_version: expected "' . self::PATCH_SCHEMA_VERSION . '".';
    }

    $scene_id = $patch['scene_id'] ?? NULL;
    if (is_array($scene) && is_string($scene_id) && is_string($scene['scene_id'] ?? NULL) && $scene_id !== $scene['scene_id']) {
      $errors[] = 'patch.scene_id: does not match target scene_id.';
    }

    $base_revision = $patch['base_revision'] ?? NULL;
    if (is_array($scene) && is_int($base_revision) && is_int($scene['revision'] ?? NULL) && $base_revision !== $scene['revision']) {
      $errors[] = 'patch.base_revision: must equal current scene revision ' . $scene['revision'] . '.';
    }

    $source = $patch['source'] ?? NULL;
    $operations = $patch['operations'] ?? NULL;
    if (!is_array($operations)) {
      return $errors;
    }

    $cell_index = [];
    if (is_array($scene)) {
      foreach (($scene['cells'] ?? []) as $cell) {
        if (is_array($cell) && is_string($cell['cell_key'] ?? NULL)) {
          $cell_index[$cell['cell_key']] = $cell;
        }
      }
    }

    $seen_targets = [];
    foreach ($operations as $position => $operation) {
      if (!is_array($operation)) {
        continue;
      }
      $path = 'patch.operations[' . $position . ']';
      $op = $operation['op'] ?? NULL;
      if (!is_string($op) || !isset(self::OP_REQUIRED_FIELDS[$op])) {
        $errors[] = $path . '.op: unknown operation.';
        continue;
      }

      $allowed_sources = self::OP_ALLOWED_SOURCES[$op] ?? [];
      if (is_string($source) && !in_array($source, $allowed_sources, TRUE)) {
        $errors[] = $path . '.op: operation "' . $op . '" is not allowed from source "' . $source . '".';
      }

      $required = self::OP_REQUIRED_FIELDS[$op];
      $allowed_payload = array_merge($required, self::OP_OPTIONAL_FIELDS[$op]);
      $present_payload = array_values(array_diff(
        array_keys($operation),
        ['op']
      ));
      foreach ($required as $field) {
        if (!array_key_exists($field, $operation)) {
          $errors[] = $path . '.' . $field . ': required for operation "' . $op . '".';
        }
      }
      foreach ($present_payload as $field) {
        if (!in_array($field, $allowed_payload, TRUE)) {
          $errors[] = $path . '.' . $field . ': not allowed for operation "' . $op . '".';
        }
      }

      $target_key = match ($op) {
        'set_layer_visibility' => $op . ':' . (string) ($operation['layer_id'] ?? ''),
        'set_asset' => $op . ':asset:' . (string) ($operation['asset']['asset_key'] ?? ''),
        default => $op,
      };
      if (isset($seen_targets[$target_key])) {
        $errors[] = $path . ': duplicate operation targeting "' . $target_key . '" within one patch.';
      }
      $seen_targets[$target_key] = TRUE;

      $errors = array_merge($errors, $this->validateOperationSemantic($operation, $op, $scene, $cell_index, $path));
    }

    return $errors;
  }

  /**
   * Validates one patch operation's payload semantics.
   *
   * @param array $operation
   *   Operation payload.
   * @param string $op
   *   Operation name.
   * @param array|null $scene
   *   Current scene context.
   * @param array $cell_index
   *   Scene cell index.
   * @param string $path
   *   Error path prefix.
   *
   * @return string[]
   *   Error messages.
   */
  private function validateOperationSemantic(array $operation, string $op, ?array $scene, array $cell_index, string $path): array {
    $errors = [];

    if ($op === 'set_selection' && is_array($operation['selection'] ?? NULL)) {
      $selection = $operation['selection'];
      foreach (($selection['selected_cell_keys'] ?? []) as $position => $key) {
        if (is_array($scene) && is_string($key) && !isset($cell_index[$key])) {
          $errors[] = $path . '.selection.selected_cell_keys[' . $position . ']: unknown cell "' . $key . '".';
        }
      }
      $placement_index = [];
      if (is_array($scene)) {
        foreach (($scene['placements'] ?? []) as $placement) {
          if (is_array($placement) && is_string($placement['placement_id'] ?? NULL)) {
            $placement_index[$placement['placement_id']] = $placement;
          }
        }
      }
      foreach (($selection['selected_placement_ids'] ?? []) as $position => $id) {
        if (is_array($scene) && is_string($id) && !isset($placement_index[$id])) {
          $errors[] = $path . '.selection.selected_placement_ids[' . $position . ']: unknown placement "' . $id . '".';
        }
      }
      $hovered_cell = $selection['hovered_cell_key'] ?? NULL;
      if (is_array($scene) && is_string($hovered_cell) && !isset($cell_index[$hovered_cell])) {
        $errors[] = $path . '.selection.hovered_cell_key: unknown cell "' . $hovered_cell . '".';
      }
      $hovered_placement = $selection['hovered_placement_id'] ?? NULL;
      if (is_array($scene) && is_string($hovered_placement) && !isset($placement_index[$hovered_placement])) {
        $errors[] = $path . '.selection.hovered_placement_id: unknown placement "' . $hovered_placement . '".';
      }
    }

    if ($op === 'set_camera' && is_array($operation['camera'] ?? NULL)) {
      $camera = $operation['camera'];
      $focus = $camera['focus'] ?? NULL;
      if (is_array($scene) && is_string($focus) && !isset($cell_index[$focus])) {
        $errors[] = $path . '.camera.focus: unknown cell "' . $focus . '".';
      }
      if (($camera['fit_mode'] ?? NULL) === 'fit_bounds' && is_array($scene) && ($scene['bounds'] ?? NULL) === NULL) {
        $errors[] = $path . '.camera.fit_mode: fit_bounds requires scene bounds.';
      }
      if (($camera['fit_mode'] ?? NULL) === 'fit_active_cell' && $focus === NULL) {
        $errors[] = $path . '.camera.fit_mode: fit_active_cell requires camera focus.';
      }
    }

    if ($op === 'set_layer_visibility' && is_array($scene)) {
      $layer_id = $operation['layer_id'] ?? NULL;
      $layer_lookup = [];
      foreach (($scene['layers'] ?? []) as $layer) {
        if (is_array($layer) && is_string($layer['id'] ?? NULL)) {
          $layer_lookup[$layer['id']] = $layer;
        }
      }
      if (is_string($layer_id) && !isset($layer_lookup[$layer_id])) {
        $errors[] = $path . '.layer_id: unknown layer "' . $layer_id . '".';
      }
      elseif (is_string($layer_id) && ($operation['visible'] ?? NULL) === TRUE) {
        $capability_key = self::LAYER_CAPABILITY[$layer_id] ?? NULL;
        $capabilities = is_array($scene['capabilities'] ?? NULL) ? $scene['capabilities'] : [];
        if ($capability_key !== NULL && ($capabilities[$capability_key] ?? NULL) !== TRUE) {
          $errors[] = $path . '.visible: layer "' . $layer_id . '" cannot be visible when capability "' . $capability_key . '" is false.';
        }
      }
    }

    if ($op === 'set_capabilities' && is_array($operation['capabilities'] ?? NULL)) {
      $profile = is_array($scene) ? ($scene['profile'] ?? NULL) : NULL;
      $errors = array_merge($errors, $this->validateCapabilities($operation['capabilities'], $profile, $path . '.capabilities'));
      if (is_array($scene)) {
        $capabilities = $operation['capabilities'];
        $layers = is_array($scene['layers'] ?? NULL) ? $scene['layers'] : [];
        foreach ($layers as $layer) {
          if (!is_array($layer) || !is_string($layer['id'] ?? NULL)) {
            continue;
          }
          $layer_id = $layer['id'];
          $capability_key = self::LAYER_CAPABILITY[$layer_id] ?? NULL;
          if ($capability_key !== NULL && ($layer['visible'] ?? NULL) === TRUE && ($capabilities[$capability_key] ?? NULL) !== TRUE) {
            $errors[] = $path . '.capabilities: disables "' . $capability_key . '" while layer "' . $layer_id . '" is visible.';
          }
          $asset_key = $layer['asset_key'] ?? NULL;
          if ($layer_id === 'source_art') {
            if (($capabilities['source_art'] ?? NULL) === TRUE && !is_string($asset_key)) {
              $errors[] = $path . '.capabilities: source_art capability requires a source_map asset_key.';
            }
            if (($capabilities['source_art'] ?? NULL) === FALSE && $asset_key !== NULL) {
              $errors[] = $path . '.capabilities: source_art layer must not reference an asset when capability is false.';
            }
          }
          elseif ($layer_id === 'overlays' && ($capabilities['overlays'] ?? NULL) === FALSE && $asset_key !== NULL) {
            $errors[] = $path . '.capabilities: overlays layer must not reference an asset when capability is false.';
          }
        }
      }
    }

    if ($op === 'set_asset' && is_array($operation['asset'] ?? NULL)) {
      $asset = $operation['asset'];
      $errors = array_merge($errors, $this->validateAssetSemantic($asset, $path . '.asset'));
      if (is_array($scene)) {
        $existing = NULL;
        foreach (($scene['assets'] ?? []) as $candidate) {
          if (is_array($candidate) && ($candidate['asset_key'] ?? NULL) === ($asset['asset_key'] ?? NULL)) {
            $existing = $candidate;
            break;
          }
        }
        if ($existing === NULL) {
          $errors[] = $path . '.asset.asset_key: unknown asset "' . (string) ($asset['asset_key'] ?? '') . '".';
        }
        else {
          if (($existing['kind'] ?? NULL) !== ($asset['kind'] ?? NULL)) {
            $errors[] = $path . '.asset.kind: cannot change asset kind.';
          }
          if (($existing['variant'] ?? NULL) !== ($asset['variant'] ?? NULL)) {
            $errors[] = $path . '.asset.variant: cannot change asset variant.';
          }
        }
      }
    }

    return $errors;
  }

}
