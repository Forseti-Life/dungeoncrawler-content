/**
 * @file Canonical MapScene runtime wrapper and normalizer.
 *
 * Validates the required top-level map-scene-v1 shape, exposes immutable
 * snapshot accessors, and builds asset/cell/placement lookup maps. No DOM or
 * canvas dependencies.
 */

/** Canonical map-scene-v1 schema version string. */
export const MAP_SCENE_SCHEMA_VERSION = 'map-scene-v1';
/** Allowed MapScene profile values. */
export const MAP_PROFILES = Object.freeze([
  'gameplay_map',
  'room_editor',
  'dungeon_editor',
  'world_map',
]);
/** Canonical capability keys required on every scene. */
export const CAPABILITY_KEYS = Object.freeze([
  'edit',
  'overlays',
  'fog_of_war',
  'tokens',
  'labels',
  'source_art',
  'measure',
  'pan',
  'zoom',
]);
/** Allowed asset kinds. */
export const ASSET_KINDS = Object.freeze(['terrain', 'object', 'token', 'source_map', 'overlay']);
/** Allowed explicit asset statuses. */
export const ASSET_STATUSES = Object.freeze(['available', 'missing', 'not_applicable']);
/** Allowed missing_reason values for unavailable assets. */
export const MISSING_REASONS = Object.freeze([
  'unset',
  'file_missing',
  'permission_denied',
  'load_failed',
  'unsupported_type',
]);
/** Scene capability key governing each gated layer id. */
export const LAYER_CAPABILITY_BY_ID = Object.freeze({
  source_art: 'source_art',
  overlays: 'overlays',
  labels: 'labels',
  fog: 'fog_of_war',
  tokens: 'tokens',
});

/** Canonical layer order, back to front. */
export const LAYER_ORDER = Object.freeze([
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
]);
const LAYER_Z_INDEX = Object.freeze({
  source_art: 5,
  terrain: 10,
  district_cells: 15,
  objects: 20,
  grid: 25,
  labels: 30,
  fog: 35,
  tokens: 40,
  overlays: 45,
  hud: 50,
});
const LAYER_SCOPE = Object.freeze({
  source_art: 'world',
  terrain: 'world',
  district_cells: 'world',
  objects: 'world',
  grid: 'world',
  labels: 'world',
  fog: 'world',
  tokens: 'world',
  overlays: 'world',
  hud: 'screen',
});
const PLACEMENT_KINDS = Object.freeze(['object', 'token', 'label', 'marker']);
const PLACEMENT_KIND_LAYER = Object.freeze({
  object: 'objects',
  token: 'tokens',
  label: 'labels',
  marker: 'overlays',
});
const PLACEMENT_KIND_ASSET = Object.freeze({
  object: 'object',
  token: 'token',
  label: null,
  marker: 'overlay',
});
const PLACEMENT_KIND_CAPABILITY = Object.freeze({
  token: 'tokens',
  label: 'labels',
  marker: 'overlays',
});

const SCENE_ID_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const CELL_KEY_PATTERN = /^(axial:-?[0-9]+,-?[0-9]+|h3:[0-9a-f]{15})$/;
const OBJECT_ID_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const HASH_PATTERN = /^[0-9a-f]{64}$/;

const REQUIRED_TOP_LEVEL_KEYS = Object.freeze([
  'schema_version',
  'scene_id',
  'revision',
  'profile',
  'surface_binding',
  'coordinate_system',
  'capabilities',
  'bounds',
  'camera',
  'layers',
  'cells',
  'placements',
  'assets',
  'selection',
]);

const LAYER_KEYS = Object.freeze([
  'id',
  'label',
  'z_index',
  'surface_scope',
  'visible',
  'interactive',
  'asset_key',
]);

const CELL_KEYS = Object.freeze([
  'cell_key',
  'cell_ref',
  'terrain_type',
  'terrain_asset_key',
  'source_asset_key',
  'label',
  'visible',
  'tags',
]);

const PLACEMENT_KEYS = Object.freeze([
  'placement_id',
  'kind',
  'object_ref',
  'cell_key',
  'position',
  'layer_id',
  'asset_key',
  'label',
  'rotation_degrees',
  'scale',
  'z_order',
  'visible',
  'interactive',
  'hit_area',
]);

const CAMERA_KEYS = Object.freeze([
  'focus',
  'center',
  'zoom',
  'rotation_degrees',
  'fit_mode',
  'padding',
  'viewport_size',
]);

const SELECTION_KEYS = Object.freeze([
  'selected_cell_keys',
  'selected_placement_ids',
  'hovered_cell_key',
  'hovered_placement_id',
]);

const ASSET_KEYS = Object.freeze([
  'asset_key',
  'kind',
  'variant',
  'status',
  'url',
  'missing_reason',
  'source',
  'hash',
  'width',
  'height',
  'mime_type',
]);

function fail(path, message) {
  throw new Error(`MapScene: ${path} ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function assertPlainObject(value, path) {
  if (!isPlainObject(value)) {
    fail(path, 'must be an object');
  }
}

function assertExactKeys(value, expectedKeys, path) {
  const actualKeys = Object.keys(value);
  const expectedSet = new Set(expectedKeys);
  for (const key of actualKeys) {
    if (!expectedSet.has(key)) {
      fail(`${path}.${key}`, 'is not an allowed field');
    }
  }
  for (const key of expectedKeys) {
    if (!Object.prototype.hasOwnProperty.call(value, key)) {
      fail(`${path}.${key}`, 'is required');
    }
  }
}

function assertBoolean(value, path) {
  if (typeof value !== 'boolean') {
    fail(path, `must be a boolean, got ${typeof value}`);
  }
}

function assertFiniteNumber(value, path) {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    fail(path, `must be a finite number, got ${String(value)}`);
  }
}

function assertInteger(value, path, min = null) {
  if (!Number.isInteger(value)) {
    fail(path, `must be an integer, got ${String(value)}`);
  }
  if (min !== null && value < min) {
    fail(path, `must be >= ${min}, got ${value}`);
  }
}

function assertNullableInteger(value, path, min = null) {
  if (value === null) {
    return;
  }
  assertInteger(value, path, min);
}

function assertNonEmptyString(value, path, maxLength = null) {
  if (typeof value !== 'string' || value.length === 0) {
    fail(path, 'must be a non-empty string');
  }
  if (maxLength !== null && value.length > maxLength) {
    fail(path, `must be at most ${maxLength} characters`);
  }
}

function assertNullableString(value, path, maxLength = null) {
  if (value === null) {
    return;
  }
  if (typeof value !== 'string') {
    fail(path, `must be a string or null, got ${typeof value}`);
  }
  if (maxLength !== null && value.length > maxLength) {
    fail(path, `must be at most ${maxLength} characters`);
  }
}

function assertNullableMinString(value, path, minLength, maxLength = null) {
  if (value === null) {
    return;
  }
  if (typeof value !== 'string') {
    fail(path, `must be a string or null, got ${typeof value}`);
  }
  if (value.length < minLength) {
    fail(path, `must be at least ${minLength} characters`);
  }
  if (maxLength !== null && value.length > maxLength) {
    fail(path, `must be at most ${maxLength} characters`);
  }
}

function assertPoint(value, path) {
  assertPlainObject(value, path);
  assertExactKeys(value, ['x', 'y'], path);
  assertFiniteNumber(value.x, `${path}.x`);
  assertFiniteNumber(value.y, `${path}.y`);
}

function assertHitArea(value, path) {
  if (value === null) {
    return;
  }
  assertPlainObject(value, path);
  assertExactKeys(value, ['shape', 'width', 'height'], path);
  if (!['circle', 'rect', 'hex'].includes(value.shape)) {
    fail(`${path}.shape`, 'must be "circle", "rect", or "hex"');
  }
  assertFiniteNumber(value.width, `${path}.width`);
  assertFiniteNumber(value.height, `${path}.height`);
  if (value.width < 0 || value.height < 0) {
    fail(path, 'width and height must be >= 0');
  }
}

function assertCellRef(cell, path) {
  const ref = cell.cell_ref;
  assertPlainObject(ref, `${path}.cell_ref`);
  if (ref.domain === 'axial') {
    assertExactKeys(ref, ['domain', 'axial'], `${path}.cell_ref`);
    assertPlainObject(ref.axial, `${path}.cell_ref.axial`);
    assertExactKeys(ref.axial, ['q', 'r'], `${path}.cell_ref.axial`);
    assertInteger(ref.axial.q, `${path}.cell_ref.axial.q`);
    assertInteger(ref.axial.r, `${path}.cell_ref.axial.r`);
    const expected = `axial:${ref.axial.q},${ref.axial.r}`;
    if (cell.cell_key !== expected) {
      fail(`${path}.cell_key`, `must equal "${expected}"`);
    }
    return;
  }
  if (ref.domain === 'h3') {
    assertExactKeys(ref, ['domain', 'h3'], `${path}.cell_ref`);
    assertNonEmptyString(ref.h3, `${path}.cell_ref.h3`, 15);
    if (!/^[0-9a-f]{15}$/.test(ref.h3)) {
      fail(`${path}.cell_ref.h3`, 'must be a 15-character lowercase hex h3 index');
    }
    const expected = `h3:${ref.h3}`;
    if (cell.cell_key !== expected) {
      fail(`${path}.cell_key`, `must equal "${expected}"`);
    }
    return;
  }
  fail(`${path}.cell_ref.domain`, 'must be "axial" or "h3"');
}

function assertPlacementSemantic(placement, assetIndex, cellIndex, capabilities, path) {
  const expectedLayer = PLACEMENT_KIND_LAYER[placement.kind];
  if (placement.layer_id !== expectedLayer) {
    fail(`${path}.layer_id`, `placement kind "${placement.kind}" must use layer "${expectedLayer}"`);
  }
  const capabilityKey = PLACEMENT_KIND_CAPABILITY[placement.kind] ?? null;
  if (capabilityKey !== null && capabilities[capabilityKey] !== true) {
    fail(`${path}.kind`, `placement kind "${placement.kind}" requires capability "${capabilityKey}"`);
  }
  if (placement.cell_key === null && placement.position === null) {
    fail(path, 'placement requires cell_key or position');
  }
  if (placement.cell_key !== null && !cellIndex.has(placement.cell_key)) {
    fail(`${path}.cell_key`, `references unknown cell "${placement.cell_key}"`);
  }
  const requiresObjectRef = placement.kind === 'object' || placement.kind === 'token';
  if (requiresObjectRef && placement.object_ref === null) {
    fail(`${path}.object_ref`, `kind "${placement.kind}" requires object_ref`);
  }
  if (!requiresObjectRef && placement.object_ref !== null) {
    fail(`${path}.object_ref`, `kind "${placement.kind}" must not include object_ref`);
  }
  const requiredAssetKind = PLACEMENT_KIND_ASSET[placement.kind] ?? null;
  if (requiredAssetKind === null && placement.asset_key !== null) {
    fail(`${path}.asset_key`, `kind "${placement.kind}" must not include asset_key`);
  }
  if (placement.kind !== 'marker' && requiredAssetKind !== null && placement.asset_key === null) {
    fail(`${path}.asset_key`, `kind "${placement.kind}" requires asset_key`);
  }
  if (placement.asset_key !== null) {
    const asset = assetIndex.get(placement.asset_key);
    if (!asset) {
      fail(`${path}.asset_key`, `references unknown asset "${placement.asset_key}"`);
    }
    if (requiredAssetKind !== null && asset.kind !== requiredAssetKind) {
      fail(`${path}.asset_key`, `asset "${placement.asset_key}" must have kind "${requiredAssetKind}"`);
    }
  }
  if (placement.kind === 'label' && (placement.label === null || placement.label.trim() === '')) {
    fail(`${path}.label`, 'label placements require a non-empty label');
  }
  if (placement.label !== null && placement.label.trim() === '') {
    fail(`${path}.label`, 'must not be an empty string');
  }
  if (placement.interactive === true) {
    if (placement.hit_area === null) {
      fail(`${path}.hit_area`, 'interactive placements require hit_area');
    }
    if (placement.hit_area.width <= 0 || placement.hit_area.height <= 0) {
      fail(`${path}.hit_area`, 'width and height must be positive for interactive placements');
    }
  } else if (placement.hit_area !== null) {
    fail(`${path}.hit_area`, 'non-interactive placements must have null hit_area');
  }
}

/**
 * Validate a capabilities object against the map-scene-v1 contract.
 *
 * @param {object} capabilities
 * @param {string} profile
 * @param {string} [path='capabilities']
 * @returns {void}
 */
export function validateCapabilities(capabilities, profile, path = 'capabilities') {
  assertPlainObject(capabilities, path);
  assertExactKeys(capabilities, CAPABILITY_KEYS, path);
  for (const key of CAPABILITY_KEYS) {
    assertBoolean(capabilities[key], `${path}.${key}`);
  }
  if ((profile === 'room_editor' || profile === 'dungeon_editor') && capabilities.edit !== true) {
    fail(path, `profile "${profile}" requires edit=true`);
  }
  if ((profile === 'room_editor' || profile === 'dungeon_editor') && capabilities.tokens !== false) {
    fail(path, `profile "${profile}" requires tokens=false`);
  }
  if (profile === 'gameplay_map' && capabilities.edit !== false) {
    fail(path, 'profile "gameplay_map" requires edit=false');
  }
}

/**
 * Validate an asset catalog record against the map-scene-v1 asset contract.
 *
 * @param {object} asset
 * @param {string} [path='asset']
 * @returns {void}
 */
export function validateAssetRecord(asset, path = 'asset') {
  assertPlainObject(asset, path);
  assertExactKeys(asset, ASSET_KEYS, path);
  assertNonEmptyString(asset.asset_key, `${path}.asset_key`, 200);
  if (asset.asset_key.length < 3) {
    fail(`${path}.asset_key`, 'must be at least 3 characters');
  }
  if (!ASSET_KINDS.includes(asset.kind)) {
    fail(`${path}.kind`, `must be one of ${ASSET_KINDS.join(', ')}`);
  }
  if (!asset.asset_key.startsWith(`${asset.kind}:`)) {
    fail(`${path}.asset_key`, `must be prefixed with "${asset.kind}:" for kind "${asset.kind}"`);
  }
  assertNullableString(asset.variant, `${path}.variant`, 80);
  if (!ASSET_STATUSES.includes(asset.status)) {
    fail(`${path}.status`, `must be one of ${ASSET_STATUSES.join(', ')}`);
  }
  assertNullableString(asset.source, `${path}.source`, 60);
  if (asset.source === '') {
    fail(`${path}.source`, 'must not be empty when not null');
  }
  assertNullableString(asset.url, `${path}.url`, 1000);
  if (asset.url === '') {
    fail(`${path}.url`, 'must not be empty when not null');
  }
  if (asset.missing_reason !== null && !MISSING_REASONS.includes(asset.missing_reason)) {
    fail(`${path}.missing_reason`, `must be one of ${MISSING_REASONS.join(', ')} or null`);
  }
  if (asset.hash !== null) {
    if (typeof asset.hash !== 'string' || !HASH_PATTERN.test(asset.hash)) {
      fail(`${path}.hash`, 'must be a 64-character lowercase hex sha256 or null');
    }
  }
  assertNullableInteger(asset.width, `${path}.width`, 1);
  assertNullableInteger(asset.height, `${path}.height`, 1);
  assertNullableString(asset.mime_type, `${path}.mime_type`, 80);
  if (asset.mime_type === '') {
    fail(`${path}.mime_type`, 'must not be empty when not null');
  }
  if (asset.status === 'available') {
    if (asset.url === null) {
      fail(`${path}.url`, 'must be set when status is available');
    }
    if (asset.missing_reason !== null) {
      fail(`${path}.missing_reason`, 'must be null when status is available');
    }
    if (asset.mime_type === null) {
      fail(`${path}.mime_type`, 'must be set when status is available');
    }
    if (asset.width === null || asset.height === null) {
      fail(`${path}.width/height`, 'must be set when status is available');
    }
  } else if (asset.status === 'missing') {
    if (asset.url !== null) {
      fail(`${path}.url`, 'must be null when status is missing');
    }
    if (asset.missing_reason === null) {
      fail(`${path}.missing_reason`, 'must be set when status is missing');
    }
    if (asset.width !== null || asset.height !== null || asset.mime_type !== null || asset.hash !== null) {
      fail(`${path}.width/height/mime_type/hash`, 'must be null when status is missing');
    }
  } else if (asset.status === 'not_applicable') {
    if (
      asset.url !== null
      || asset.missing_reason !== null
      || asset.width !== null
      || asset.height !== null
      || asset.mime_type !== null
      || asset.hash !== null
    ) {
      fail(
        `${path}.url/missing_reason/width/height/mime_type/hash`,
        'must be null when status is not_applicable',
      );
    }
  }
}

/**
 * Validate a camera object.
 *
 * @param {object} camera
 * @param {{bounds?: object|null, cellKeys?: Set<string>}} [context={}]
 * @param {string} [path='camera']
 * @returns {void}
 */
export function validateCamera(camera, context = {}, path = 'camera') {
  assertPlainObject(camera, path);
  assertExactKeys(camera, CAMERA_KEYS, path);
  if (camera.focus !== null) {
    assertNonEmptyString(camera.focus, `${path}.focus`, 200);
    if (!CELL_KEY_PATTERN.test(camera.focus)) {
      fail(`${path}.focus`, `has invalid cell key "${camera.focus}"`);
    }
    if (context.cellKeys && !context.cellKeys.has(camera.focus)) {
      fail(`${path}.focus`, `references unknown cell "${camera.focus}"`);
    }
  }
  if (camera.center !== null) {
    assertPlainObject(camera.center, `${path}.center`);
    assertExactKeys(camera.center, ['x', 'y'], `${path}.center`);
    assertFiniteNumber(camera.center.x, `${path}.center.x`);
    assertFiniteNumber(camera.center.y, `${path}.center.y`);
  }
  assertFiniteNumber(camera.zoom, `${path}.zoom`);
  if (camera.zoom < 0.01 || camera.zoom > 100) {
    fail(`${path}.zoom`, `must be between 0.01 and 100, got ${camera.zoom}`);
  }
  assertFiniteNumber(camera.rotation_degrees, `${path}.rotation_degrees`);
  if (camera.rotation_degrees < -360 || camera.rotation_degrees > 360) {
    fail(`${path}.rotation_degrees`, `must be between -360 and 360, got ${camera.rotation_degrees}`);
  }
  if (!['manual', 'fit_bounds', 'fit_cells', 'fit_active_cell'].includes(camera.fit_mode)) {
    fail(`${path}.fit_mode`, `has unsupported value "${String(camera.fit_mode)}"`);
  }
  assertFiniteNumber(camera.padding, `${path}.padding`);
  if (camera.padding < 0 || camera.padding > 512) {
    fail(`${path}.padding`, `must be between 0 and 512, got ${camera.padding}`);
  }
  assertPlainObject(camera.viewport_size, `${path}.viewport_size`);
  assertExactKeys(camera.viewport_size, ['width', 'height'], `${path}.viewport_size`);
  assertFiniteNumber(camera.viewport_size.width, `${path}.viewport_size.width`);
  assertFiniteNumber(camera.viewport_size.height, `${path}.viewport_size.height`);
  if (camera.viewport_size.width < 0 || camera.viewport_size.height < 0) {
    fail(`${path}.viewport_size`, 'width and height must be >= 0');
  }
  if (camera.fit_mode === 'fit_bounds' && (context.bounds === null || context.bounds === undefined)) {
    fail(`${path}.fit_mode`, 'fit_bounds requires scene bounds');
  }
  if (camera.fit_mode === 'fit_active_cell' && camera.focus === null) {
    fail(`${path}.fit_mode`, 'fit_active_cell requires camera focus');
  }
}

/**
 * Validate a selection object against known cells/placements.
 *
 * @param {object} selection
 * @param {{cellIndex?: Map<string, object>, placementIndex?: Map<string, object>}} [context={}]
 * @param {string} [path='selection']
 * @returns {void}
 */
export function validateSelection(selection, context = {}, path = 'selection') {
  assertPlainObject(selection, path);
  assertExactKeys(selection, SELECTION_KEYS, path);
  if (!Array.isArray(selection.selected_cell_keys)) {
    fail(`${path}.selected_cell_keys`, 'must be an array');
  }
  if (selection.selected_cell_keys.length > 1000) {
    fail(`${path}.selected_cell_keys`, 'must contain at most 1000 items');
  }
  if (!Array.isArray(selection.selected_placement_ids)) {
    fail(`${path}.selected_placement_ids`, 'must be an array');
  }
  if (selection.selected_placement_ids.length > 1000) {
    fail(`${path}.selected_placement_ids`, 'must contain at most 1000 items');
  }
  const seenCells = new Set();
  for (let i = 0; i < selection.selected_cell_keys.length; i += 1) {
    const key = selection.selected_cell_keys[i];
    const itemPath = `${path}.selected_cell_keys[${i}]`;
    assertNonEmptyString(key, itemPath, 200);
    if (!CELL_KEY_PATTERN.test(key)) {
      fail(itemPath, `has invalid cell key "${key}"`);
    }
    if (seenCells.has(key)) {
      fail(itemPath, `duplicates cell "${key}"`);
    }
    seenCells.add(key);
    if (context.cellIndex && !context.cellIndex.has(key)) {
      fail(itemPath, `references unknown cell "${key}"`);
    }
  }
  const seenPlacements = new Set();
  for (let i = 0; i < selection.selected_placement_ids.length; i += 1) {
    const id = selection.selected_placement_ids[i];
    const itemPath = `${path}.selected_placement_ids[${i}]`;
    assertNonEmptyString(id, itemPath, 200);
    if (!OBJECT_ID_PATTERN.test(id)) {
      fail(itemPath, `has invalid placement id "${id}"`);
    }
    if (seenPlacements.has(id)) {
      fail(itemPath, `duplicates placement "${id}"`);
    }
    seenPlacements.add(id);
    if (context.placementIndex && !context.placementIndex.has(id)) {
      fail(itemPath, `references unknown placement "${id}"`);
    }
  }
  if (selection.hovered_cell_key !== null) {
    assertNonEmptyString(selection.hovered_cell_key, `${path}.hovered_cell_key`, 200);
    if (!CELL_KEY_PATTERN.test(selection.hovered_cell_key)) {
      fail(`${path}.hovered_cell_key`, `has invalid cell key "${selection.hovered_cell_key}"`);
    }
    if (context.cellIndex && !context.cellIndex.has(selection.hovered_cell_key)) {
      fail(`${path}.hovered_cell_key`, `references unknown cell "${selection.hovered_cell_key}"`);
    }
  }
  if (selection.hovered_placement_id !== null) {
    assertNonEmptyString(selection.hovered_placement_id, `${path}.hovered_placement_id`, 200);
    if (!OBJECT_ID_PATTERN.test(selection.hovered_placement_id)) {
      fail(`${path}.hovered_placement_id`, `has invalid placement id "${selection.hovered_placement_id}"`);
    }
    if (context.placementIndex && !context.placementIndex.has(selection.hovered_placement_id)) {
      fail(`${path}.hovered_placement_id`, `references unknown placement "${selection.hovered_placement_id}"`);
    }
  }
}

function deepClone(value, path = 'scene') {
  if (value === null || typeof value !== 'object') {
    if (typeof value === 'function' || typeof value === 'symbol' || typeof value === 'undefined') {
      fail(path, `contains non-serializable value of type ${typeof value}`);
    }
    return value;
  }
  if (Array.isArray(value)) {
    return value.map((item, index) => deepClone(item, `${path}[${index}]`));
  }
  const clone = {};
  for (const [key, item] of Object.entries(value)) {
    clone[key] = deepClone(item, `${path}.${key}`);
  }
  return clone;
}

function deepFreeze(value) {
  if (value === null || typeof value !== 'object') {
    return value;
  }
  if (Array.isArray(value)) {
    for (const item of value) {
      deepFreeze(item);
    }
  } else {
    for (const key of Object.keys(value)) {
      deepFreeze(value[key]);
    }
  }
  return Object.freeze(value);
}

function buildIndex(items, keyField, label) {
  const index = new Map();
  for (let i = 0; i < items.length; i += 1) {
    const item = items[i];
    const itemPath = `${label}[${i}]`;
    assertPlainObject(item, itemPath);
    const key = item[keyField];
    assertNonEmptyString(key, `${itemPath}.${keyField}`, 200);
    if (index.has(key)) {
      fail(`${itemPath}.${keyField}`, `duplicates key "${key}"`);
    }
    index.set(key, item);
  }
  return index;
}

function validateSceneShape(scene) {
  assertPlainObject(scene, 'scene');
  assertExactKeys(scene, REQUIRED_TOP_LEVEL_KEYS, 'scene');
  if (scene.schema_version !== MAP_SCENE_SCHEMA_VERSION) {
    fail('scene.schema_version', `must be "${MAP_SCENE_SCHEMA_VERSION}", got "${String(scene.schema_version)}"`);
  }
  if (typeof scene.scene_id !== 'string' || scene.scene_id.length < 1 || scene.scene_id.length > 200) {
    fail('scene.scene_id', 'must be a 1-200 character string');
  }
  if (!SCENE_ID_PATTERN.test(scene.scene_id)) {
    fail('scene.scene_id', `has invalid format "${scene.scene_id}"`);
  }
  assertInteger(scene.revision, 'scene.revision', 0);
  if (!MAP_PROFILES.includes(scene.profile)) {
    fail('scene.profile', `must be one of ${MAP_PROFILES.join(', ')}`);
  }

  assertPlainObject(scene.surface_binding, 'scene.surface_binding');
  assertExactKeys(scene.surface_binding, ['surface', 'context_id', 'campaign_id'], 'scene.surface_binding');
  if (!MAP_PROFILES.includes(scene.surface_binding.surface)) {
    fail('scene.surface_binding.surface', `must be one of ${MAP_PROFILES.join(', ')}`);
  }
  if (scene.surface_binding.surface !== scene.profile) {
    fail(
      'scene.surface_binding.surface',
      `must match scene.profile "${scene.profile}", got "${scene.surface_binding.surface}"`,
    );
  }
  assertNonEmptyString(scene.surface_binding.context_id, 'scene.surface_binding.context_id', 200);
  assertInteger(scene.surface_binding.campaign_id, 'scene.surface_binding.campaign_id', 0);

  assertPlainObject(scene.coordinate_system, 'scene.coordinate_system');
  assertExactKeys(
    scene.coordinate_system,
    ['domain', 'orientation', 'hex_size', 'width', 'height'],
    'scene.coordinate_system',
  );
  if (!['axial', 'h3'].includes(scene.coordinate_system.domain)) {
    fail('scene.coordinate_system.domain', 'must be "axial" or "h3"');
  }
  if (!['pointy_top', 'flat_top'].includes(scene.coordinate_system.orientation)) {
    fail('scene.coordinate_system.orientation', 'must be "pointy_top" or "flat_top"');
  }
  assertFiniteNumber(scene.coordinate_system.hex_size, 'scene.coordinate_system.hex_size');
  if (scene.coordinate_system.hex_size < 0.01) {
    fail('scene.coordinate_system.hex_size', 'must be >= 0.01');
  }
  assertNullableInteger(scene.coordinate_system.width, 'scene.coordinate_system.width', 0);
  assertNullableInteger(scene.coordinate_system.height, 'scene.coordinate_system.height', 0);

  validateCapabilities(scene.capabilities, scene.profile, 'scene.capabilities');

  if (scene.bounds !== null) {
    assertPlainObject(scene.bounds, 'scene.bounds');
    assertExactKeys(scene.bounds, ['min_x', 'min_y', 'max_x', 'max_y'], 'scene.bounds');
    for (const key of ['min_x', 'min_y', 'max_x', 'max_y']) {
      assertFiniteNumber(scene.bounds[key], `scene.bounds.${key}`);
    }
    if (scene.bounds.min_x > scene.bounds.max_x || scene.bounds.min_y > scene.bounds.max_y) {
      fail('scene.bounds', 'must satisfy min_x <= max_x and min_y <= max_y');
    }
  }

  const profileDomains = {
    gameplay_map: ['axial', 'h3'],
    room_editor: ['axial'],
    dungeon_editor: ['h3', 'axial'],
    world_map: ['h3'],
  };
  if (!profileDomains[scene.profile].includes(scene.coordinate_system.domain)) {
    fail(
      'scene.coordinate_system.domain',
      `profile "${scene.profile}" does not support domain "${scene.coordinate_system.domain}"`,
    );
  }

  if (!Array.isArray(scene.layers) || scene.layers.length !== 10) {
    fail('scene.layers', 'must be an array of exactly 10 canonical layers');
  }
  const layerIds = scene.layers.map((layer) => (isPlainObject(layer) ? layer.id : null));
  if (layerIds.some((id, index) => id !== LAYER_ORDER[index])) {
    fail('scene.layers', `must contain exactly the canonical layer order: ${LAYER_ORDER.join(', ')}`);
  }
  for (let i = 0; i < scene.layers.length; i += 1) {
    const layerPath = `scene.layers[${i}]`;
    const layer = scene.layers[i];
    assertPlainObject(layer, layerPath);
    assertExactKeys(layer, LAYER_KEYS, layerPath);
    assertNonEmptyString(layer.id, `${layerPath}.id`, 60);
    assertNonEmptyString(layer.label, `${layerPath}.label`, 60);
    assertInteger(layer.z_index, `${layerPath}.z_index`, 0);
    if (layer.z_index !== LAYER_Z_INDEX[layer.id]) {
      fail(`${layerPath}.z_index`, `layer "${layer.id}" requires z_index ${LAYER_Z_INDEX[layer.id]}`);
    }
    if (!['world', 'screen'].includes(layer.surface_scope)) {
      fail(`${layerPath}.surface_scope`, 'must be "world" or "screen"');
    }
    if (layer.surface_scope !== LAYER_SCOPE[layer.id]) {
      fail(
        `${layerPath}.surface_scope`,
        `layer "${layer.id}" requires surface_scope "${LAYER_SCOPE[layer.id]}"`,
      );
    }
    assertBoolean(layer.visible, `${layerPath}.visible`);
    assertBoolean(layer.interactive, `${layerPath}.interactive`);
    assertNullableMinString(layer.asset_key, `${layerPath}.asset_key`, 3, 200);
    if (layer.id === 'source_art') {
      if (scene.capabilities.source_art === true && layer.asset_key === null) {
        fail(`${layerPath}.asset_key`, 'source_art capability requires a source_map asset_key');
      }
      if (scene.capabilities.source_art === false && layer.asset_key !== null) {
        fail(`${layerPath}.asset_key`, 'source_art layer must not reference an asset when capability is false');
      }
    } else if (layer.id === 'overlays') {
      if (scene.capabilities.overlays === false && layer.asset_key !== null) {
        fail(`${layerPath}.asset_key`, 'overlays layer must not reference an asset when capability is false');
      }
    } else if (layer.asset_key !== null) {
      fail(`${layerPath}.asset_key`, 'only source_art and overlays layers may reference an asset');
    }
    const capabilityKey = LAYER_CAPABILITY_BY_ID[layer.id] ?? null;
    if (capabilityKey !== null && scene.capabilities[capabilityKey] === false && layer.visible === true) {
      fail(
        `${layerPath}.visible`,
        `layer "${layer.id}" cannot be visible when capability "${capabilityKey}" is false`,
      );
    }
  }

  if (!Array.isArray(scene.cells)) {
    fail('scene.cells', 'must be an array');
  }
  if (!Array.isArray(scene.placements)) {
    fail('scene.placements', 'must be an array');
  }
  if (!Array.isArray(scene.assets)) {
    fail('scene.assets', 'must be an array');
  }

  const assetIndex = buildIndex(scene.assets, 'asset_key', 'scene.assets');
  for (let i = 0; i < scene.assets.length; i += 1) {
    validateAssetRecord(scene.assets[i], `scene.assets[${i}]`);
  }

  const cellIndex = buildIndex(scene.cells, 'cell_key', 'scene.cells');
  for (let i = 0; i < scene.cells.length; i += 1) {
    const cell = scene.cells[i];
    const cellPath = `scene.cells[${i}]`;
    assertExactKeys(cell, CELL_KEYS, cellPath);
    if (!CELL_KEY_PATTERN.test(cell.cell_key)) {
      fail(`${cellPath}.cell_key`, `has invalid cell key "${cell.cell_key}"`);
    }
    assertCellRef(cell, cellPath);
    assertNullableMinString(cell.terrain_type, `${cellPath}.terrain_type`, 1, 64);
    assertNullableMinString(cell.terrain_asset_key, `${cellPath}.terrain_asset_key`, 3, 200);
    assertNullableMinString(cell.source_asset_key, `${cellPath}.source_asset_key`, 3, 200);
    assertNullableString(cell.label, `${cellPath}.label`, 120);
    assertBoolean(cell.visible, `${cellPath}.visible`);
    if (!Array.isArray(cell.tags) || cell.tags.length > 16) {
      fail(`${cellPath}.tags`, 'must be an array of at most 16 items');
    }
    const seenTags = new Set();
    for (let j = 0; j < cell.tags.length; j += 1) {
      const tag = cell.tags[j];
      assertNonEmptyString(tag, `${cellPath}.tags[${j}]`, 40);
      if (seenTags.has(tag)) {
        fail(`${cellPath}.tags[${j}]`, `duplicates tag "${tag}"`);
      }
      seenTags.add(tag);
    }
    if ((cell.terrain_type === null) !== (cell.terrain_asset_key === null)) {
      fail(cellPath, 'terrain_type and terrain_asset_key must either both be set or both be null');
    }
    if (cell.terrain_asset_key !== null) {
      const asset = assetIndex.get(cell.terrain_asset_key);
      if (!asset) {
        fail(`${cellPath}.terrain_asset_key`, `references unknown asset "${cell.terrain_asset_key}"`);
      }
      if (asset.kind !== 'terrain') {
        fail(`${cellPath}.terrain_asset_key`, `asset "${cell.terrain_asset_key}" must have kind "terrain"`);
      }
      if (asset.status === 'not_applicable') {
        fail(`${cellPath}.terrain_asset_key`, 'terrain cell cannot reference a not_applicable asset');
      }
    }
    if (cell.source_asset_key !== null) {
      const asset = assetIndex.get(cell.source_asset_key);
      if (!asset) {
        fail(`${cellPath}.source_asset_key`, `references unknown asset "${cell.source_asset_key}"`);
      }
      if (asset.kind !== 'source_map') {
        fail(`${cellPath}.source_asset_key`, `asset "${cell.source_asset_key}" must have kind "source_map"`);
      }
      if (asset.status === 'not_applicable') {
        fail(`${cellPath}.source_asset_key`, 'cell cannot reference a not_applicable asset');
      }
    }
  }

  const placementIndex = buildIndex(scene.placements, 'placement_id', 'scene.placements');
  for (let i = 0; i < scene.placements.length; i += 1) {
    const placement = scene.placements[i];
    const placementPath = `scene.placements[${i}]`;
    assertExactKeys(placement, PLACEMENT_KEYS, placementPath);
    if (!OBJECT_ID_PATTERN.test(placement.placement_id) || placement.placement_id.length > 200) {
      fail(`${placementPath}.placement_id`, `has invalid placement id "${placement.placement_id}"`);
    }
    if (!PLACEMENT_KINDS.includes(placement.kind)) {
      fail(`${placementPath}.kind`, 'must be "object", "token", "label", or "marker"');
    }
    assertNullableMinString(placement.object_ref, `${placementPath}.object_ref`, 1, 200);
    if (placement.cell_key !== null) {
      assertNonEmptyString(placement.cell_key, `${placementPath}.cell_key`, 200);
      if (!CELL_KEY_PATTERN.test(placement.cell_key)) {
        fail(`${placementPath}.cell_key`, `has invalid cell key "${placement.cell_key}"`);
      }
    }
    if (placement.position !== null) {
      assertPoint(placement.position, `${placementPath}.position`);
    }
    if (!LAYER_ORDER.includes(placement.layer_id)) {
      fail(`${placementPath}.layer_id`, `must be one of ${LAYER_ORDER.join(', ')}`);
    }
    assertNullableMinString(placement.asset_key, `${placementPath}.asset_key`, 3, 200);
    assertNullableString(placement.label, `${placementPath}.label`, 200);
    assertFiniteNumber(placement.rotation_degrees, `${placementPath}.rotation_degrees`);
    if (placement.rotation_degrees < -360 || placement.rotation_degrees > 360) {
      fail(`${placementPath}.rotation_degrees`, 'must be between -360 and 360');
    }
    assertFiniteNumber(placement.scale, `${placementPath}.scale`);
    if (placement.scale < 0.01 || placement.scale > 100) {
      fail(`${placementPath}.scale`, 'must be between 0.01 and 100');
    }
    assertInteger(placement.z_order, `${placementPath}.z_order`, 0);
    if (placement.z_order > 10000) {
      fail(`${placementPath}.z_order`, 'must be <= 10000');
    }
    assertBoolean(placement.visible, `${placementPath}.visible`);
    assertBoolean(placement.interactive, `${placementPath}.interactive`);
    assertHitArea(placement.hit_area, `${placementPath}.hit_area`);
    assertPlacementSemantic(placement, assetIndex, cellIndex, scene.capabilities, placementPath);
  }

  validateCamera(scene.camera, { bounds: scene.bounds, cellKeys: new Set(cellIndex.keys()) }, 'scene.camera');
  validateSelection(scene.selection, { cellIndex, placementIndex }, 'scene.selection');

  return { assetIndex, cellIndex, placementIndex };
}

/**
 * Immutable MapScene snapshot wrapper.
 */
export class MapScene {
  /**
   * @param {object} scene Raw map-scene-v1 document.
   */
  constructor(scene) {
    validateSceneShape(scene);
    const frozen = deepFreeze(deepClone(scene));
    this._scene = frozen;
    this._assetsByKey = new Map(frozen.assets.map((asset) => [asset.asset_key, asset]));
    this._cellsByKey = new Map(frozen.cells.map((cell) => [cell.cell_key, cell]));
    this._placementsById = new Map(frozen.placements.map((placement) => [placement.placement_id, placement]));
    this._layersById = new Map(frozen.layers.map((layer) => [layer.id, layer]));
  }

  /** @returns {Readonly<object>} Frozen scene snapshot. */
  get scene() {
    return this._scene;
  }

  /** @returns {string} */
  get schemaVersion() {
    return this._scene.schema_version;
  }

  /** @returns {string} */
  get sceneId() {
    return this._scene.scene_id;
  }

  /** @returns {number} */
  get revision() {
    return this._scene.revision;
  }

  /** @returns {string} */
  get profile() {
    return this._scene.profile;
  }

  /** @returns {Readonly<object>} */
  get surfaceBinding() {
    return this._scene.surface_binding;
  }

  /** @returns {Readonly<object>} */
  get coordinateSystem() {
    return this._scene.coordinate_system;
  }

  /** @returns {Readonly<object>} */
  get capabilities() {
    return this._scene.capabilities;
  }

  /** @returns {Readonly<object>|null} */
  get bounds() {
    return this._scene.bounds;
  }

  /** @returns {Readonly<object>} */
  get camera() {
    return this._scene.camera;
  }

  /** @returns {ReadonlyArray<object>} */
  get layers() {
    return this._scene.layers;
  }

  /** @returns {ReadonlyArray<object>} */
  get cells() {
    return this._scene.cells;
  }

  /** @returns {ReadonlyArray<object>} */
  get placements() {
    return this._scene.placements;
  }

  /** @returns {ReadonlyArray<object>} */
  get assets() {
    return this._scene.assets;
  }

  /** @returns {Readonly<object>} */
  get selection() {
    return this._scene.selection;
  }

  /** @returns {Map<string, Readonly<object>>} Read-only asset_key index. */
  get assetsByKey() {
    return this._assetsByKey;
  }

  /** @returns {Map<string, Readonly<object>>} Read-only cell_key index. */
  get cellsByKey() {
    return this._cellsByKey;
  }

  /** @returns {Map<string, Readonly<object>>} Read-only placement_id index. */
  get placementsById() {
    return this._placementsById;
  }

  /** @returns {Map<string, Readonly<object>>} Read-only layer id index. */
  get layersById() {
    return this._layersById;
  }

  /**
   * @param {string} assetKey
   * @returns {Readonly<object>|undefined}
   */
  getAsset(assetKey) {
    return this._assetsByKey.get(assetKey);
  }

  /**
   * @param {string} cellKey
   * @returns {Readonly<object>|undefined}
   */
  getCell(cellKey) {
    return this._cellsByKey.get(cellKey);
  }

  /**
   * @param {string} placementId
   * @returns {Readonly<object>|undefined}
   */
  getPlacement(placementId) {
    return this._placementsById.get(placementId);
  }

  /**
   * @param {string} layerId
   * @returns {Readonly<object>|undefined}
   */
  getLayer(layerId) {
    return this._layersById.get(layerId);
  }

  /** @returns {Readonly<object>} Frozen JSON-serializable scene document. */
  toJSON() {
    return this._scene;
  }
}
