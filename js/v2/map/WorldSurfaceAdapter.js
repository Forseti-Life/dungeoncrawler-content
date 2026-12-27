/**
 * @file Read-only map surface adapter for the world map.
 *
 * Converts a world overview read model (H3 storyline-density cells and
 * district markers) into a validated map-scene-v1 document. Mirrors
 * WorldMapSceneProjector + MapSceneAssembler semantics for the world_map
 * profile.
 */
import { MapSurfaceAdapter } from './MapSurfaceAdapter.js';
import { MapScene } from './MapScene.js';

export const WORLD_SURFACE_PROFILE = 'world_map';
export const WORLD_DEFAULT_HEX_SIZE = 32;
export const WORLD_DEFAULT_VIEWPORT = Object.freeze({ width: 800, height: 600 });

const LAYER_DEFINITIONS = Object.freeze([
  { id: 'source_art', label: 'Source Art', z_index: 5, surface_scope: 'world', interactive: false },
  { id: 'terrain', label: 'Terrain', z_index: 10, surface_scope: 'world', interactive: false },
  { id: 'district_cells', label: 'District Cells', z_index: 15, surface_scope: 'world', interactive: false },
  { id: 'objects', label: 'Objects', z_index: 20, surface_scope: 'world', interactive: true },
  { id: 'grid', label: 'Grid', z_index: 25, surface_scope: 'world', interactive: false },
  { id: 'labels', label: 'Labels', z_index: 30, surface_scope: 'world', interactive: true },
  { id: 'fog', label: 'Fog of War', z_index: 35, surface_scope: 'world', interactive: false },
  { id: 'tokens', label: 'Tokens', z_index: 40, surface_scope: 'world', interactive: true },
  { id: 'overlays', label: 'Overlays', z_index: 45, surface_scope: 'world', interactive: true },
  { id: 'hud', label: 'HUD', z_index: 50, surface_scope: 'screen', interactive: true },
]);

const WORLD_CAPABILITIES = Object.freeze({
  edit: false,
  overlays: true,
  fog_of_war: false,
  tokens: true,
  labels: true,
  source_art: false,
  measure: true,
  pan: true,
  zoom: true,
});

const SCENE_ID_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const H3_PATTERN = /^[0-9a-f]{15}$/;

function fail(message) {
  throw new Error(`WorldSurfaceAdapter: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isPhpArrayLike(value) {
  return Array.isArray(value) || isPlainObject(value);
}

function phpString(value) {
  if (value === null || value === undefined) {
    return '';
  }
  if (typeof value === 'string') {
    return value;
  }
  if (typeof value === 'number' || typeof value === 'boolean') {
    return String(value);
  }
  return '';
}

function entriesOf(value) {
  if (Array.isArray(value)) {
    return value.map((entry, index) => [String(index), entry]);
  }
  if (isPlainObject(value)) {
    return Object.entries(value);
  }
  return [];
}

function assertNonEmptyString(value, path) {
  if (typeof value !== 'string' || value.trim() === '') {
    fail(`${path} must be a non-empty string`);
  }
  return value.trim();
}

function assertFiniteInteger(value, path) {
  if (typeof value !== 'number' || !Number.isFinite(value) || !Number.isInteger(value)) {
    fail(`${path} must be an integer`);
  }
  return value;
}

function normalizePositiveNumber(value, fallback, path) {
  if (value === undefined || value === null) {
    return fallback;
  }
  if (typeof value !== 'number' || !Number.isFinite(value) || value <= 0) {
    fail(`${path} must be a positive number`);
  }
  return value;
}

function phpIntCast(value) {
  if (typeof value === 'number' && Number.isFinite(value)) {
    return Math.trunc(value);
  }
  if (typeof value === 'string') {
    const trimmed = value.trim();
    if (trimmed !== '' && Number.isFinite(Number(trimmed))) {
      return Math.trunc(Number(trimmed));
    }
  }
  return 0;
}

function phpFloat(value) {
  if (typeof value === 'number') {
    return value;
  }
  if (typeof value === 'string' && value.trim() !== '') {
    return Number(value.trim());
  }
  return Number.NaN;
}

function compareStrings(a, b) {
  if (a < b) {
    return -1;
  }
  if (a > b) {
    return 1;
  }
  return 0;
}

function safeId(value) {
  const sanitized = phpString(value).replace(/[^A-Za-z0-9:._-]/g, '-');
  return sanitized === '' ? 'marker' : sanitized;
}

function normalizeBounds(value, path) {
  if (!isPlainObject(value)) {
    fail(`${path} must be an object with min_x, min_y, max_x, max_y`);
  }
  const keys = ['min_x', 'min_y', 'max_x', 'max_y'];
  for (const key of Object.keys(value)) {
    if (!keys.includes(key)) {
      fail(`${path} has unexpected key "${key}"`);
    }
  }
  for (const key of keys) {
    if (typeof value[key] !== 'number' || !Number.isFinite(value[key])) {
      fail(`${path}.${key} must be a finite number`);
    }
  }
  if (value.min_x > value.max_x || value.min_y > value.max_y) {
    fail(`${path} requires min_x <= max_x and min_y <= max_y`);
  }
  return {
    min_x: value.min_x,
    min_y: value.min_y,
    max_x: value.max_x,
    max_y: value.max_y,
  };
}

function buildLayers() {
  const visibility = {
    source_art: false,
    terrain: true,
    district_cells: true,
    objects: true,
    grid: true,
    labels: true,
    fog: false,
    tokens: true,
    overlays: true,
    hud: true,
  };
  return LAYER_DEFINITIONS.map((definition) => ({
    ...definition,
    visible: visibility[definition.id],
    asset_key: null,
  }));
}

function buildScene(settings) {
  const world = settings.world;
  const worldObject = isPhpArrayLike(world) ? world : {};

  const rawContextId = settings.contextId ?? worldObject.world_id ?? 'world';
  const contextId = phpString(rawContextId).trim();
  if (contextId === '') {
    fail('world_map_projection_context_missing');
  }
  if (contextId.length > 200) {
    fail('context_id must be at most 200 characters');
  }

  const defaultSceneId = `world:${contextId}`;
  const sceneId = settings.sceneId === undefined
    ? defaultSceneId
    : assertNonEmptyString(settings.sceneId, 'settings.sceneId');
  if (sceneId.length > 200) {
    fail('scene_id must be at most 200 characters');
  }
  if (!SCENE_ID_PATTERN.test(sceneId)) {
    fail(`scene_id "${sceneId}" must match [A-Za-z0-9][A-Za-z0-9:._-]*`);
  }

  const revisionRaw = settings.revision === undefined
    ? 1
    : assertFiniteInteger(settings.revision, 'settings.revision');
  if (revisionRaw < 0) {
    fail('settings.revision must be >= 0');
  }
  const revision = Math.max(1, revisionRaw);

  let campaignId;
  if (settings.campaignId === undefined || settings.campaignId === null) {
    campaignId = Math.max(0, phpIntCast(worldObject.campaign_id ?? 0));
  } else {
    campaignId = assertFiniteInteger(settings.campaignId, 'settings.campaignId');
    if (campaignId < 0) {
      fail('settings.campaignId must be >= 0');
    }
  }

  const hexSize = normalizePositiveNumber(
    settings.hexSize,
    WORLD_DEFAULT_HEX_SIZE,
    'settings.hexSize',
  );
  if (hexSize < 0.01) {
    fail('settings.hexSize must be >= 0.01');
  }
  const viewportWidth = normalizePositiveNumber(
    settings.viewportWidth,
    WORLD_DEFAULT_VIEWPORT.width,
    'settings.viewportWidth',
  );
  const viewportHeight = normalizePositiveNumber(
    settings.viewportHeight,
    WORLD_DEFAULT_VIEWPORT.height,
    'settings.viewportHeight',
  );

  const centerResolver = settings.h3CellCenter;
  if (centerResolver !== undefined && centerResolver !== null && typeof centerResolver !== 'function') {
    fail('settings.h3CellCenter must be a function');
  }

  const centerCache = new Map();
  const featureCenterSources = new Map();

  const readCenterCandidate = (candidate, h3) => {
    if (!isPhpArrayLike(candidate)) {
      fail(`world_map_projection_h3_center_missing:${h3}`);
    }
    const hasLatitude = candidate.latitude !== undefined && candidate.latitude !== null
      && candidate.latitude !== '';
    const hasLongitude = candidate.longitude !== undefined && candidate.longitude !== null
      && candidate.longitude !== '';
    if (!hasLatitude || !hasLongitude) {
      fail(`world_map_projection_h3_center_missing:${h3}`);
    }
    const latitude = phpFloat(candidate.latitude);
    const longitude = phpFloat(candidate.longitude);
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)
      || latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) {
      fail(`world_map_projection_h3_center_invalid:${h3}`);
    }
    return { latitude, longitude };
  };

  const resolveCenter = (h3, properties = null) => {
    if (centerCache.has(h3)) {
      return centerCache.get(h3);
    }
    let center;
    if (typeof centerResolver === 'function') {
      center = readCenterCandidate(centerResolver(h3), h3);
    } else if (properties !== null && isPhpArrayLike(properties.center)) {
      center = readCenterCandidate(properties.center, h3);
    } else if (featureCenterSources.has(h3)) {
      center = readCenterCandidate(featureCenterSources.get(h3), h3);
    } else {
      fail(`world_map_projection_h3_center_missing:${h3}`);
    }
    centerCache.set(h3, center);
    return center;
  };

  const cells = new Map();
  const placements = [];
  const seenPlacementIds = new Set();

  const addPlacement = (placement) => {
    const base = placement.placement_id.slice(0, 200);
    let candidate = base;
    if (seenPlacementIds.has(candidate)) {
      let suffix = 2;
      do {
        const suffixText = `-${suffix}`;
        candidate = `${base.slice(0, 200 - suffixText.length)}${suffixText}`;
        suffix += 1;
      } while (seenPlacementIds.has(candidate));
    }
    seenPlacementIds.add(candidate);
    placements.push({ ...placement, placement_id: candidate });
  };

  const resolutions = isPhpArrayLike(worldObject.resolutions) ? worldObject.resolutions : null;
  const resolution14 = resolutions === null
    ? null
    : (resolutions['14'] ?? resolutions[14] ?? null);
  const features = isPhpArrayLike(resolution14) ? (resolution14.features ?? []) : [];
  for (const [, feature] of entriesOf(features)) {
    if (!isPhpArrayLike(feature)) {
      continue;
    }
    const properties = isPhpArrayLike(feature.properties ?? null) ? feature.properties : feature;
    const h3 = phpString(properties.h3_index ?? '').trim().toLowerCase();
    if (!H3_PATTERN.test(h3)) {
      continue;
    }
    const cellKey = `h3:${h3}`;
    if (!cells.has(cellKey)) {
      cells.set(cellKey, {
        cell_key: cellKey,
        cell_ref: { domain: 'h3', h3 },
        terrain_type: null,
        terrain_asset_key: null,
        source_asset_key: null,
        label: null,
        visible: true,
        tags: ['storyline_density'],
      });
    }
    if (isPhpArrayLike(properties.center) && !featureCenterSources.has(h3)) {
      featureCenterSources.set(h3, properties.center);
    }
    const count = phpIntCast(properties.count ?? 0);
    if (count <= 0) {
      continue;
    }
    const center = resolveCenter(h3, properties);
    addPlacement({
      placement_id: `marker:density:${h3}`,
      kind: 'marker',
      object_ref: null,
      cell_key: null,
      position: { x: center.longitude, y: center.latitude },
      layer_id: 'overlays',
      asset_key: null,
      label: (`storylines:${count}`).slice(0, 200),
      rotation_degrees: 0,
      scale: 1,
      z_order: 0,
      visible: true,
      interactive: false,
      hit_area: null,
    });
  }

  const districts = worldObject.districts ?? [];
  for (const [, district] of entriesOf(districts)) {
    if (!isPhpArrayLike(district)) {
      continue;
    }
    const name = phpString(district.name ?? district.dungeon_id ?? '').trim();
    if (name === '') {
      continue;
    }
    if (district.latitude === undefined || district.latitude === null
      || district.longitude === undefined || district.longitude === null) {
      fail(`world_map_projection_district_coordinates_missing:${name}`);
    }
    const latitude = phpFloat(district.latitude);
    const longitude = phpFloat(district.longitude);
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
      fail(`world_map_projection_district_coordinates_invalid:${name}`);
    }
    const identifierSource = district.dungeon_id ?? name;
    addPlacement({
      placement_id: safeId(`marker:district:${phpString(identifierSource)}`),
      kind: 'marker',
      object_ref: null,
      cell_key: null,
      position: { x: longitude, y: latitude },
      layer_id: 'overlays',
      asset_key: null,
      label: name.slice(0, 200),
      rotation_degrees: 0,
      scale: 1,
      z_order: 0,
      visible: true,
      interactive: true,
      hit_area: { shape: 'circle', width: 24, height: 24 },
    });
  }

  const sortedCells = [...cells.values()].sort((a, b) => compareStrings(a.cell_key, b.cell_key));
  const sortedPlacements = [...placements].sort((a, b) => compareStrings(a.placement_id, b.placement_id));

  let bounds;
  if (settings.bounds !== undefined && settings.bounds !== null) {
    bounds = normalizeBounds(settings.bounds, 'settings.bounds');
  } else if (sortedCells.length === 0) {
    bounds = { min_x: 0, min_y: 0, max_x: 100, max_y: 100 };
  } else {
    let minX = Number.POSITIVE_INFINITY;
    let minY = Number.POSITIVE_INFINITY;
    let maxX = Number.NEGATIVE_INFINITY;
    let maxY = Number.NEGATIVE_INFINITY;
    for (const cell of sortedCells) {
      const h3 = cell.cell_ref.h3;
      const center = resolveCenter(h3, null);
      minX = Math.min(minX, center.longitude);
      maxX = Math.max(maxX, center.longitude);
      minY = Math.min(minY, center.latitude);
      maxY = Math.max(maxY, center.latitude);
    }
    const padding = hexSize * 0.0001;
    bounds = {
      min_x: minX - padding,
      min_y: minY - padding,
      max_x: maxX + padding,
      max_y: maxY + padding,
    };
  }
  const cameraCenter = {
    x: (bounds.min_x + bounds.max_x) / 2,
    y: (bounds.min_y + bounds.max_y) / 2,
  };

  return {
    schema_version: 'map-scene-v1',
    scene_id: sceneId,
    revision,
    profile: WORLD_SURFACE_PROFILE,
    surface_binding: {
      surface: WORLD_SURFACE_PROFILE,
      context_id: contextId,
      campaign_id: campaignId,
    },
    coordinate_system: {
      domain: 'h3',
      orientation: 'pointy_top',
      hex_size: hexSize,
      width: null,
      height: null,
    },
    capabilities: { ...WORLD_CAPABILITIES },
    bounds,
    camera: {
      focus: null,
      center: cameraCenter,
      zoom: 1,
      rotation_degrees: 0,
      fit_mode: 'manual',
      padding: 16,
      viewport_size: { width: viewportWidth, height: viewportHeight },
    },
    layers: buildLayers(),
    cells: sortedCells,
    placements: sortedPlacements,
    assets: [],
    selection: {
      selected_cell_keys: [],
      selected_placement_ids: [],
      hovered_cell_key: null,
      hovered_placement_id: null,
    },
  };
}

export class WorldSurfaceAdapter extends MapSurfaceAdapter {
  constructor() {
    super();
    this._mounted = false;
    this._host = null;
    this._settings = null;
  }

  mount(host, settings) {
    if (!host) {
      fail('mount(host, settings) requires a host');
    }
    if (this._mounted) {
      fail('mount(host, settings) called while already mounted');
    }
    if (!isPlainObject(settings)) {
      fail('mount(host, settings) requires settings to be an object');
    }
    if (!isPhpArrayLike(settings.world)) {
      fail('mount(host, settings) requires settings.world to be an object');
    }
    this._host = host;
    this._settings = { ...settings };
    this._mounted = true;
  }

  loadScene() {
    if (!this._mounted || !this._settings) {
      fail('loadScene() requires mount(host, settings) first');
    }
    const scene = buildScene(this._settings);
    new MapScene(scene);
    return scene;
  }

  dispatchIntent(intent) {
    const suffix = isPlainObject(intent) && typeof intent.type === 'string'
      ? ` (intent "${intent.type}")`
      : '';
    fail(`dispatchIntent(intent) is not supported for the world surface${suffix}`);
  }

  teardown() {
    if (!this._mounted) {
      fail('teardown() called while not mounted');
    }
    this._mounted = false;
    this._host = null;
    this._settings = null;
  }
}
