/**
 * @file Read-only map surface adapter for the dungeon analysis canary.
 *
 * Converts a dungeon-analysis canvas room payload into a validated
 * map-scene-v1 document. Analysis renders with the gameplay_map profile and
 * explicit dungeon asset context on MapController.
 */
import { MapSurfaceAdapter } from './MapSurfaceAdapter.js';
import * as MapGeometry from './MapGeometry.js';

export const ANALYSIS_SURFACE_PROFILE = 'gameplay_map';
export const ANALYSIS_DEFAULT_HEX_SIZE = 22;
export const ANALYSIS_DEFAULT_VIEWPORT = Object.freeze({ width: 800, height: 600 });

const LAYER_DEFINITIONS = Object.freeze([
  { id: 'source_art', label: 'Source Art', z_index: 5, surface_scope: 'world', visible: false, interactive: false },
  { id: 'terrain', label: 'Terrain', z_index: 10, surface_scope: 'world', visible: true, interactive: false },
  { id: 'district_cells', label: 'District', z_index: 15, surface_scope: 'world', visible: false, interactive: false },
  { id: 'objects', label: 'Objects', z_index: 20, surface_scope: 'world', visible: true, interactive: true },
  { id: 'grid', label: 'Grid', z_index: 25, surface_scope: 'world', visible: true, interactive: false },
  { id: 'labels', label: 'Labels', z_index: 30, surface_scope: 'world', visible: true, interactive: false },
  { id: 'fog', label: 'Fog', z_index: 35, surface_scope: 'world', visible: false, interactive: false },
  { id: 'tokens', label: 'Tokens', z_index: 40, surface_scope: 'world', visible: true, interactive: true },
  { id: 'overlays', label: 'Overlays', z_index: 45, surface_scope: 'world', visible: true, interactive: false },
  { id: 'hud', label: 'HUD', z_index: 50, surface_scope: 'screen', visible: true, interactive: false },
]);

const ANALYSIS_CAPABILITIES = Object.freeze({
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

// Synthetic object categories produced by dungeon-analysis.js. Exit and
// feature entries become label markers because MapAssetCatalog has no
// backend target type for them.
const SYNTHETIC_OBJECT_RULES = Object.freeze({
  hazard: Object.freeze({ kind: 'object', target_type: 'hazard' }),
  item: Object.freeze({ kind: 'object', target_type: 'item' }),
  obstacle: Object.freeze({ kind: 'object', target_type: 'obstacle' }),
  npc: Object.freeze({ kind: 'token', target_type: 'actor' }),
  exit: Object.freeze({ kind: 'marker', target_type: null }),
  feature: Object.freeze({ kind: 'marker', target_type: null }),
});

const IDENTIFIER_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const TERRAIN_TYPE_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const SEED_ASSET_SOURCE = 'analysis_scene_seed';

function fail(message) {
  throw new Error(`AnalysisMapSurfaceAdapter: ${message}`);
}

function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

function sanitizeToken(value, fallback, maxLength = 80) {
  const raw = String(value ?? '').trim();
  const cleaned = raw
    .replace(/[^A-Za-z0-9._-]+/g, '_')
    .replace(/^[^A-Za-z0-9]+/, '')
    .slice(0, maxLength)
    .replace(/[^A-Za-z0-9]+$/, '');
  return cleaned || fallback;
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
    fail(`${path} must be a finite number > 0`);
  }
  return value;
}

function makeSeedAsset(assetKey, kind) {
  return {
    asset_key: assetKey,
    kind,
    variant: 'original',
    status: 'missing',
    url: null,
    missing_reason: 'unset',
    source: SEED_ASSET_SOURCE,
    hash: null,
    width: null,
    height: null,
    mime_type: null,
  };
}

function buildLayers() {
  return LAYER_DEFINITIONS.map((definition) => ({
    ...definition,
    asset_key: null,
  }));
}

function normalizeHexes(rawHexes) {
  if (!Array.isArray(rawHexes)) {
    fail('settings.canvasRoom.hexes must be an array');
  }
  const seen = new Set();
  return rawHexes.map((hex, index) => {
    const path = `settings.canvasRoom.hexes[${index}]`;
    if (!isPlainObject(hex)) {
      fail(`${path} must be an object`);
    }
    const q = assertFiniteInteger(hex.q, `${path}.q`);
    const r = assertFiniteInteger(hex.r, `${path}.r`);
    const cellKey = MapGeometry.axialCellKey(q, r);
    if (seen.has(cellKey)) {
      fail(`${path} duplicates cell "${cellKey}"`);
    }
    seen.add(cellKey);

    const rawTerrain = typeof hex.terrain_type === 'string' ? hex.terrain_type.trim().toLowerCase() : '';
    const terrainType = rawTerrain === '' ? 'unknown' : rawTerrain;
    if (terrainType.length > 64 || !TERRAIN_TYPE_PATTERN.test(terrainType)) {
      fail(
        `${path}.terrain_type "${terrainType}" must be 1-64 characters matching `
        + `${IDENTIFIER_PATTERN} so it can be mapped to a terrain asset key`,
      );
    }

    const rawObjects = hex.objects === undefined ? [] : hex.objects;
    if (!Array.isArray(rawObjects)) {
      fail(`${path}.objects must be an array when provided`);
    }

    return {
      q,
      r,
      cellKey,
      terrainType,
      visible: hex.is_visible !== false,
      path,
      rawObjects,
    };
  });
}

function buildObjectEntry(rawObject, hex, objectIndex) {
  const path = `${hex.path}.objects[${objectIndex}]`;
  if (!isPlainObject(rawObject)) {
    fail(`${path} must be an object`);
  }
  const category = typeof rawObject.category === 'string'
    ? rawObject.category.trim().toLowerCase()
    : '';
  const rule = SYNTHETIC_OBJECT_RULES[category];
  if (!rule) {
    fail(
      `${path}.category "${category}" is not in the analysis synthetic object vocabulary `
      + `(${Object.keys(SYNTHETIC_OBJECT_RULES).join(', ')})`,
    );
  }
  const rawLabel = typeof rawObject.label === 'string' ? rawObject.label.trim() : '';
  const objectId = `cell_${hex.q}_${hex.r}_${objectIndex}_${category}`;
  if (objectId.length > 191 || !IDENTIFIER_PATTERN.test(objectId)) {
    fail(`${path} generated object id "${objectId}" is not a valid map asset id`);
  }
  if (rule.kind === 'marker') {
    if (rawLabel === '') {
      fail(`${path}.label must be a non-empty string for "${category}" marker objects`);
    }
    if (rawLabel.length > 200) {
      fail(`${path}.label must be at most 200 characters`);
    }
    return {
      kind: 'marker',
      placementId: `marker_${objectId}`,
      objectRef: null,
      assetKey: null,
      label: rawLabel,
      hitArea: null,
      interactive: false,
      assetKind: null,
      hex,
      zOrder: objectIndex,
    };
  }
  if (rawLabel.length > 200) {
    fail(`${path}.label must be at most 200 characters`);
  }
  const assetKey = `${rule.kind}:${rule.target_type}:${objectId}`;
  if (assetKey.length > 200) {
    fail(`${path} generated asset key "${assetKey}" is longer than 200 characters`);
  }
  return {
    kind: rule.kind,
    placementId: `${rule.kind}_${objectId}`,
    objectRef: `${rule.target_type}:${objectId}`,
    assetKey,
    label: rawLabel === '' ? null : rawLabel,
    hitArea: { shape: 'circle', width: 22, height: 22 },
    interactive: true,
    assetKind: rule.kind,
    hex,
    zOrder: objectIndex,
  };
}

function buildSceneBounds(cells, hexSize) {
  const cellKeys = cells.map((cell) => cell.cell_key);
  if (cellKeys.length === 0) {
    return null;
  }
  const rawBounds = MapGeometry.cellsBounds(cellKeys, hexSize, 'flat_top');
  return {
    min_x: rawBounds.min_x,
    min_y: rawBounds.min_y,
    max_x: rawBounds.max_x,
    max_y: rawBounds.max_y,
  };
}

export class AnalysisMapSurfaceAdapter extends MapSurfaceAdapter {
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
    const canvasRoom = settings.canvasRoom;
    if (!isPlainObject(canvasRoom)) {
      fail('mount(host, settings) requires settings.canvasRoom to be an object');
    }
    if (!Array.isArray(canvasRoom.hexes)) {
      fail('mount(host, settings) requires settings.canvasRoom with a hexes array');
    }
    this._host = host;
    this._settings = { ...settings };
    this._mounted = true;
  }

  loadScene() {
    if (!this._mounted || !this._settings) {
      fail('loadScene() requires mount(host, settings) first');
    }
    const settings = this._settings;
    const canvasRoom = settings.canvasRoom;
    const rawHexes = canvasRoom.hexes;
    const hexes = normalizeHexes(rawHexes);

    const hexSize = normalizePositiveNumber(
      settings.hexSize,
      ANALYSIS_DEFAULT_HEX_SIZE,
      'settings.hexSize',
    );
    if (hexSize < 0.01) {
      fail('settings.hexSize must be >= 0.01');
    }
    const viewportWidth = normalizePositiveNumber(
      settings.viewportWidth,
      ANALYSIS_DEFAULT_VIEWPORT.width,
      'settings.viewportWidth',
    );
    const viewportHeight = normalizePositiveNumber(
      settings.viewportHeight,
      ANALYSIS_DEFAULT_VIEWPORT.height,
      'settings.viewportHeight',
    );
    const revision = settings.revision === undefined
      ? 1
      : assertFiniteInteger(settings.revision, 'settings.revision');
    if (revision < 0) {
      fail('settings.revision must be >= 0');
    }
    const campaignId = settings.campaignId === undefined
      ? 0
      : assertFiniteInteger(settings.campaignId, 'settings.campaignId');
    if (campaignId < 0) {
      fail('settings.campaignId must be >= 0');
    }

    const roomId = assertNonEmptyString(canvasRoom.room_id, 'settings.canvasRoom.room_id');
    if (roomId.length > 200) {
      fail('settings.canvasRoom.room_id must be at most 200 characters');
    }
    const dungeonId = String(settings.dungeonId ?? '').trim();
    const sceneTokenDungeon = sanitizeToken(dungeonId || roomId, 'dungeon', 60);
    const sceneTokenRoom = sanitizeToken(roomId, 'room', 80);
    const sceneId = settings.sceneId === undefined
      ? `analysis_${sceneTokenDungeon}_${sceneTokenRoom}`
      : assertNonEmptyString(settings.sceneId, 'settings.sceneId');
    if (sceneId.length > 200) {
      fail('scene_id must be at most 200 characters');
    }
    const contextId = settings.contextId === undefined
      ? roomId
      : assertNonEmptyString(settings.contextId, 'settings.contextId');
    if (contextId.length > 200) {
      fail('settings.contextId must be at most 200 characters');
    }

    const cells = [];
    const placements = [];
    const assetKinds = new Map();
    const addAsset = (assetKey, kind) => {
      if (assetKinds.has(assetKey) && assetKinds.get(assetKey) !== kind) {
        fail(`asset key "${assetKey}" is seeded with conflicting kinds`);
      }
      assetKinds.set(assetKey, kind);
    };

    for (const hex of hexes) {
      const terrainAssetKey = `terrain:${hex.terrainType}`;
      if (terrainAssetKey.length > 200) {
        fail(`${hex.path}.terrain_type produces an asset key longer than 200 characters`);
      }
      addAsset(terrainAssetKey, 'terrain');
      cells.push({
        cell_key: hex.cellKey,
        cell_ref: { domain: 'axial', axial: { q: hex.q, r: hex.r } },
        terrain_type: hex.terrainType,
        terrain_asset_key: terrainAssetKey,
        source_asset_key: null,
        label: null,
        visible: hex.visible,
        tags: [],
      });

      for (let objectIndex = 0; objectIndex < hex.rawObjects.length; objectIndex += 1) {
        const entry = buildObjectEntry(hex.rawObjects[objectIndex], hex, objectIndex);
        const placementHex = entry.hex;
        const hitArea = entry.hitArea === null
          ? null
          : { shape: entry.hitArea.shape, width: hexSize, height: hexSize };
        if (entry.assetKey !== null) {
          addAsset(entry.assetKey, entry.assetKind);
        }
        placements.push({
          placement_id: entry.placementId,
          kind: entry.kind,
          object_ref: entry.objectRef,
          cell_key: placementHex.cellKey,
          position: null,
          layer_id: entry.kind === 'token' ? 'tokens' : entry.kind === 'marker' ? 'overlays' : 'objects',
          asset_key: entry.assetKey,
          label: entry.label,
          rotation_degrees: 0,
          scale: 1,
          z_order: entry.zOrder,
          visible: placementHex.visible,
          interactive: entry.interactive,
          hit_area: hitArea,
        });
      }
    }

    const assetKeys = Array.from(assetKinds.keys()).sort();
    const assets = assetKeys.map((assetKey) => makeSeedAsset(assetKey, assetKinds.get(assetKey)));

    const bounds = buildSceneBounds(cells, hexSize);
    let camera;
    if (bounds === null) {
      camera = {
        focus: null,
        center: { x: 0, y: 0 },
        zoom: 1,
        rotation_degrees: 0,
        fit_mode: 'manual',
        padding: 0,
        viewport_size: { width: viewportWidth, height: viewportHeight },
      };
    } else {
      const fitted = MapGeometry.fitBounds(bounds, viewportWidth, viewportHeight, 0);
      camera = {
        focus: null,
        center: fitted.center,
        zoom: fitted.zoom,
        rotation_degrees: 0,
        fit_mode: 'fit_bounds',
        padding: 0,
        viewport_size: { width: viewportWidth, height: viewportHeight },
      };
    }

    return {
      schema_version: 'map-scene-v1',
      scene_id: sceneId,
      revision,
      profile: ANALYSIS_SURFACE_PROFILE,
      surface_binding: {
        surface: ANALYSIS_SURFACE_PROFILE,
        context_id: contextId,
        campaign_id: campaignId,
      },
      coordinate_system: {
        domain: 'axial',
        orientation: 'flat_top',
        hex_size: hexSize,
        width: null,
        height: null,
      },
      capabilities: { ...ANALYSIS_CAPABILITIES },
      bounds,
      camera,
      layers: buildLayers(),
      cells,
      placements,
      assets,
      selection: {
        selected_cell_keys: [],
        selected_placement_ids: [],
        hovered_cell_key: null,
        hovered_placement_id: null,
      },
    };
  }

  dispatchIntent(intent) {
    const intentType = intent && typeof intent === 'object' ? intent.type : undefined;
    fail(
      `dispatchIntent(intent) is not supported for the read-only analysis surface`
      + `${intentType ? ` (intent "${String(intentType)}")` : ''}`,
    );
  }

  teardown() {
    if (!this._mounted) {
      fail('teardown() requires mount(host, settings) first');
    }
    this._mounted = false;
    this._host = null;
    this._settings = null;
  }
}
