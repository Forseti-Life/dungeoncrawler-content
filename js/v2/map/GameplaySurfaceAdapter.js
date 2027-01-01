/**
 * @file Read-only map surface adapter for gameplay scenes.
 *
 * Converts a gameplay map payload (axial room stack or H3 district) into a
 * validated map-scene-v1 document. Mirrors GameplayMapSceneProjector +
 * MapSceneAssembler semantics for the gameplay_map profile.
 */
import { MapSurfaceAdapter } from './MapSurfaceAdapter.js';
import * as MapGeometry from './MapGeometry.js';

export const GAMEPLAY_SURFACE_PROFILE = 'gameplay_map';
export const GAMEPLAY_DEFAULT_HEX_SIZE = 30;
export const GAMEPLAY_DEFAULT_VIEWPORT = Object.freeze({ width: 800, height: 600 });

const LAYER_DEFINITIONS = Object.freeze([
  { id: 'source_art', label: 'Source Art', z_index: 5, surface_scope: 'world', interactive: false },
  { id: 'terrain', label: 'Terrain', z_index: 10, surface_scope: 'world', interactive: false },
  { id: 'district_cells', label: 'District Cells', z_index: 15, surface_scope: 'world', interactive: false },
  { id: 'objects', label: 'Objects', z_index: 20, surface_scope: 'world', interactive: true },
  { id: 'grid', label: 'Grid', z_index: 25, surface_scope: 'world', interactive: false },
  { id: 'labels', label: 'Labels', z_index: 30, surface_scope: 'world', interactive: true },
  { id: 'fog', label: 'Fog of War', z_index: 35, surface_scope: 'world', interactive: true },
  { id: 'tokens', label: 'Tokens', z_index: 40, surface_scope: 'world', interactive: true },
  { id: 'overlays', label: 'Overlays', z_index: 45, surface_scope: 'world', interactive: true },
  { id: 'hud', label: 'HUD', z_index: 50, surface_scope: 'screen', interactive: true },
]);

const IDENTIFIER_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const SCENE_ID_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const H3_PATTERN = /^[0-9a-f]{15}$/;
const CATALOG_TARGET_TYPES = Object.freeze([
  'room',
  'dungeon',
  'actor',
  'item',
  'obstacle',
  'trap',
  'hazard',
  'terrain',
  'institution',
  'storyline',
]);
const OBJECT_CATEGORIES = Object.freeze(['item', 'obstacle', 'trap', 'hazard', 'actor']);
const SEED_ASSET_SOURCE = 'gameplay_scene_seed';

function fail(message) {
  throw new Error(`GameplaySurfaceAdapter: ${message}`);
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

function compareStrings(a, b) {
  if (a < b) {
    return -1;
  }
  if (a > b) {
    return 1;
  }
  return 0;
}

function parseTerrainType(value) {
  if (typeof value !== 'string') {
    return null;
  }
  const trimmed = value.trim();
  if (trimmed === '') {
    return null;
  }
  return trimmed.toLowerCase();
}

function requireCatalogId(value, field) {
  const trimmed = String(value).trim();
  if (trimmed === '' || trimmed.length > 191 || !IDENTIFIER_PATTERN.test(trimmed)) {
    fail(`invalid ${field} "${value}"`);
  }
  return trimmed;
}

function parseObjectRef(objectRef) {
  const trimmed = phpString(objectRef).trim();
  const colon = trimmed.indexOf(':');
  if (trimmed === '' || colon <= 0) {
    fail(`invalid object_ref "${objectRef}"`);
  }
  const targetType = trimmed.slice(0, colon).trim().toLowerCase();
  if (!CATALOG_TARGET_TYPES.includes(targetType)) {
    fail(`invalid object_ref target type "${targetType}" in "${objectRef}"`);
  }
  const objectId = requireCatalogId(trimmed.slice(colon + 1), 'object_ref id');
  return { targetType, objectId };
}

function assertAssetKey(assetKey, kind) {
  if (assetKey.length < 3 || assetKey.length > 200) {
    fail(`asset key "${assetKey}" must be 3-200 characters`);
  }
  if (!assetKey.startsWith(`${kind}:`)) {
    fail(`asset key "${assetKey}" must start with "${kind}:"`);
  }
}

function makeSeedAsset(assetKey, kind) {
  assertAssetKey(assetKey, kind);
  let variant = 'original';
  if (kind === 'source_map' && assetKey.startsWith('source_map:room:')) {
    variant = 'establishing';
  }
  return {
    asset_key: assetKey,
    kind,
    variant,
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

function sanitizePlacementId(raw) {
  let sanitized = raw.replace(/[^A-Za-z0-9:._-]/g, '-');
  sanitized = sanitized.replace(/^[^A-Za-z0-9]+/, '');
  if (sanitized.length > 200) {
    sanitized = sanitized.slice(0, 200);
  }
  return sanitized;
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

function buildLayers(capabilities, sourceMapKey) {
  const visibility = {
    source_art: capabilities.source_art,
    terrain: true,
    district_cells: false,
    objects: true,
    grid: true,
    labels: capabilities.labels,
    fog: capabilities.fog_of_war,
    tokens: capabilities.tokens,
    overlays: capabilities.overlays,
    hud: true,
  };
  return LAYER_DEFINITIONS.map((definition) => {
    let assetKey = null;
    if (definition.id === 'source_art' && capabilities.source_art) {
      assetKey = sourceMapKey;
    }
    return {
      id: definition.id,
      label: definition.label,
      z_index: definition.z_index,
      surface_scope: definition.surface_scope,
      visible: Boolean(visibility[definition.id]),
      interactive: definition.interactive,
      asset_key: assetKey,
    };
  });
}

function buildScene(settings) {
  const visualState = settings.visualState;
  if (!isPhpArrayLike(visualState)) {
    fail('mount(host, settings) requires settings.visualState to be an object');
  }
  const mapMeta = isPlainObject(visualState.map_meta) ? visualState.map_meta : {};
  const topology = isPlainObject(visualState.topology) ? visualState.topology : {};

  const hexSize = normalizePositiveNumber(
    settings.hexSize,
    GAMEPLAY_DEFAULT_HEX_SIZE,
    'settings.hexSize',
  );
  if (hexSize < 0.01) {
    fail('settings.hexSize must be >= 0.01');
  }
  const viewportWidth = normalizePositiveNumber(
    settings.viewportWidth,
    GAMEPLAY_DEFAULT_VIEWPORT.width,
    'settings.viewportWidth',
  );
  const viewportHeight = normalizePositiveNumber(
    settings.viewportHeight,
    GAMEPLAY_DEFAULT_VIEWPORT.height,
    'settings.viewportHeight',
  );
  const revision = settings.revision === undefined
    ? 1
    : assertFiniteInteger(settings.revision, 'settings.revision');
  if (revision < 0) {
    fail('settings.revision must be >= 0');
  }
  const campaignIdRaw = settings.campaignId === undefined
    ? phpIntCast(mapMeta.campaign_id ?? 0)
    : assertFiniteInteger(settings.campaignId, 'settings.campaignId');
  if (campaignIdRaw < 0) {
    fail('campaign_id must be >= 0');
  }
  const campaignId = campaignIdRaw;

  const districtId = phpString(mapMeta.district_id ?? '');
  const isDistrict = districtId !== '';
  const mapId = phpString(mapMeta.map_id ?? mapMeta.dungeon_level_id ?? '');
  const activeRoomId = phpString(mapMeta.active_room_id ?? '');
  const viewedRoomId = phpString(mapMeta.h3_scope?.viewed_room_id ?? mapMeta.viewed_room_id ?? '');
  const renderRoomId = viewedRoomId || activeRoomId;

  const assetKinds = new Map();
  const addAsset = (assetKey, kind) => {
    assertAssetKey(assetKey, kind);
    if (!assetKinds.has(assetKey)) {
      assetKinds.set(assetKey, kind);
    }
  };
  const addTerrainAsset = (terrainType) => {
    const normalized = requireCatalogId(terrainType, 'terrain_type');
    const assetKey = `terrain:${normalized}`;
    addAsset(assetKey, 'terrain');
    return assetKey;
  };

  const cells = new Map();
  const placements = [];
  const placementSeen = new Map();
  let sourceMapAsset = null;

  const addPlacement = (placement) => {
    const base = sanitizePlacementId(placement.placement_id);
    if (base === '' || !IDENTIFIER_PATTERN.test(base)) {
      fail(`cannot derive a valid placement_id from "${placement.placement_id}"`);
    }
    let candidate = base;
    if (placementSeen.has(candidate)) {
      let suffix = (placementSeen.get(base) ?? 1) + 1;
      candidate = `${base.slice(0, 200 - String(suffix).length - 1)}-${suffix}`;
      while (placementSeen.has(candidate)) {
        suffix += 1;
        if (suffix > 100000) {
          fail(`unable to derive a unique placement_id for "${base}"`);
        }
        candidate = `${base.slice(0, 200 - String(suffix).length - 1)}-${suffix}`;
      }
      placementSeen.set(base, suffix);
    } else {
      placementSeen.set(base, 1);
    }
    placementSeen.set(candidate, 1);
    placements.push({ ...placement, placement_id: candidate });
  };

  const collectObjects = (rawObjects, cellKey, scope, hexIndex) => {
    const entries = entriesOf(rawObjects);
    for (const [objectIndex, object] of entries) {
      if (!isPlainObject(object)) {
        continue;
      }
      const objectId = phpString(object.object_id ?? object.object_instance_id ?? '').trim();
      if (objectId === '') {
        continue;
      }
      const category = phpString(object.category ?? 'item').toLowerCase();
      const targetType = OBJECT_CATEGORIES.includes(category) ? category : 'item';
      let reference = phpString(object.object_ref ?? `${targetType}:${objectId}`);
      if (!reference.includes(':')) {
        reference = `${targetType}:${objectId}`;
      }
      const parsed = parseObjectRef(reference);
      const kind = targetType === 'actor' ? 'token' : 'object';
      const assetKind = parsed.targetType === 'actor' ? 'token' : 'object';
      const assetKey = `${assetKind}:${parsed.targetType}:${parsed.objectId}`;
      addAsset(assetKey, assetKind);

      let label = null;
      if (object.label !== undefined && object.label !== null) {
        label = phpString(object.label);
        if (label.trim() === '') {
          label = null;
        } else if (label.length > 200) {
          fail(`object label for "${objectId}" must be at most 200 characters`);
        }
      }

      addPlacement({
        placement_id: `${kind}:${scope}:${hexIndex}:${objectIndex}:${objectId}`,
        kind,
        object_ref: reference,
        cell_key: cellKey,
        position: null,
        layer_id: kind === 'token' ? 'tokens' : 'objects',
        asset_key: assetKey,
        label,
        rotation_degrees: 0,
        scale: 1,
        z_order: placements.length,
        visible: true,
        interactive: false,
        hit_area: null,
      });
    }
  };

  let domain = 'axial';
  let contextId = '';

  if (isDistrict) {
    domain = 'h3';
    contextId = districtId;
    const rawHexes = topology.hexes ?? (isPhpArrayLike(topology.district) ? topology.district.hexes : null) ?? [];
    for (const [hexIndex, hex] of entriesOf(rawHexes)) {
      if (!isPlainObject(hex)) {
        continue;
      }
      const h3Raw = phpString(hex.h3_index_res14 ?? hex.h3_index ?? hex.hex_id ?? '').toLowerCase();
      if (!H3_PATTERN.test(h3Raw)) {
        continue;
      }
      const cellKey = `h3:${h3Raw}`;
      const terrainType = parseTerrainType(hex.terrain_type);
      let terrainAssetKey = null;
      if (terrainType !== null) {
        terrainAssetKey = addTerrainAsset(terrainType);
      }
      if (!cells.has(cellKey)) {
        cells.set(cellKey, {
          cell_key: cellKey,
          cell_ref: { domain: 'h3', h3: h3Raw },
          terrain_type: terrainType,
          terrain_asset_key: terrainAssetKey,
          source_asset_key: null,
          label: null,
          visible: Boolean(hex.is_visible ?? true),
          tags: [],
        });
      }
      collectObjects(hex.objects, cellKey, 'district', hexIndex);
    }
  } else {
    domain = 'axial';
    const roomContainer = topology.rooms;
    const roomEntries = entriesOf(roomContainer);
    const roomsAreList = Array.isArray(roomContainer);
    const roomIdOf = (room, roomKey) => {
      if (room.room_id !== undefined && room.room_id !== null) {
        return phpString(room.room_id);
      }
      return roomsAreList ? '' : phpString(roomKey);
    };
    let firstRoomId = null;
    if (roomEntries.length > 0 && isPlainObject(roomEntries[0][1])) {
      firstRoomId = roomIdOf(roomEntries[0][1], roomEntries[0][0]);
    }
    contextId = renderRoomId !== '' ? renderRoomId : (firstRoomId ?? mapId);
    for (const [roomKey, room] of roomEntries) {
      if (!isPlainObject(room)) {
        continue;
      }
      const roomId = roomIdOf(room, roomKey);
      if (viewedRoomId !== '' && roomId !== viewedRoomId) {
        continue;
      }
      const roomActive = renderRoomId === '' || roomId === renderRoomId;
      for (const [hexIndex, hex] of entriesOf(room.hexes)) {
        if (!isPlainObject(hex)) {
          continue;
        }
        const rawQ = hex.q;
        const rawR = hex.r;
        if (rawQ === undefined || rawQ === null || rawR === undefined || rawR === null) {
          continue;
        }
        const qNum = typeof rawQ === 'number' ? rawQ : Number(String(rawQ).trim());
        const rNum = typeof rawR === 'number' ? rawR : Number(String(rawR).trim());
        if (!Number.isFinite(qNum) || !Number.isFinite(rNum)
          || !Number.isInteger(qNum) || !Number.isInteger(rNum)) {
          continue;
        }
        if ((typeof rawQ === 'string' && rawQ.trim() === '')
          || (typeof rawR === 'string' && rawR.trim() === '')) {
          continue;
        }
        const q = Math.trunc(qNum);
        const r = Math.trunc(rNum);
        const cellKey = `axial:${q},${r}`;
        const terrainType = parseTerrainType(hex.terrain_type);
        let terrainAssetKey = null;
        if (terrainType !== null) {
          terrainAssetKey = addTerrainAsset(terrainType);
        }
        if (!cells.has(cellKey)) {
          const visible = roomActive
            ? Boolean(hex.is_visible ?? true)
            : Boolean(hex.is_discovered ?? false);
          cells.set(cellKey, {
            cell_key: cellKey,
            cell_ref: { domain: 'axial', axial: { q, r } },
            terrain_type: terrainType,
            terrain_asset_key: terrainAssetKey,
            source_asset_key: null,
            label: null,
            visible,
            tags: [],
          });
        }
        collectObjects(hex.objects, cellKey, roomId, hexIndex);
      }
      if (roomActive && isPhpArrayLike(room.source_map ?? null) && roomId !== '') {
        const validRoomId = requireCatalogId(roomId, 'room_id');
        const sourceKey = `source_map:room:${validRoomId}`;
        addAsset(sourceKey, 'source_map');
        sourceMapAsset = sourceKey;
      }
    }
  }

  if (contextId === '') {
    fail('context_id could not be resolved from visual_state');
  }
  if (contextId.length > 200) {
    fail('context_id must be at most 200 characters');
  }
  if (districtId.length > 200 && isDistrict) {
    fail('district_id must be at most 200 characters');
  }

  const defaultSceneId = isDistrict
    ? `gameplay:district:${districtId}`
    : `gameplay:${contextId}`;
  const sceneId = settings.sceneId === undefined
    ? defaultSceneId
    : assertNonEmptyString(settings.sceneId, 'settings.sceneId');
  if (sceneId.length > 200) {
    fail('scene_id must be at most 200 characters');
  }
  if (!SCENE_ID_PATTERN.test(sceneId)) {
    fail(`scene_id "${sceneId}" must match [A-Za-z0-9][A-Za-z0-9:._-]*`);
  }
  const finalContextId = settings.contextId === undefined
    ? contextId
    : assertNonEmptyString(settings.contextId, 'settings.contextId');
  if (finalContextId.length > 200) {
    fail('settings.contextId must be at most 200 characters');
  }

  const sortedCells = [...cells.values()].sort((a, b) => compareStrings(a.cell_key, b.cell_key));
  const sortedPlacements = [...placements].sort((a, b) => compareStrings(a.placement_id, b.placement_id));
  const assets = [...assetKinds.entries()]
    .sort((a, b) => compareStrings(a[0], b[0]))
    .map(([assetKey, kind]) => makeSeedAsset(assetKey, kind));

  const capabilities = {
    edit: false,
    overlays: true,
    fog_of_war: true,
    tokens: true,
    labels: true,
    source_art: sourceMapAsset !== null,
    measure: true,
    pan: true,
    zoom: true,
  };
  const layers = buildLayers(capabilities, sourceMapAsset);

  let bounds = null;
  if (settings.bounds !== undefined && settings.bounds !== null) {
    bounds = normalizeBounds(settings.bounds, 'settings.bounds');
  } else if (domain === 'axial' && sortedCells.length > 0) {
    const rawBounds = MapGeometry.cellsBounds(
      sortedCells.map((cell) => cell.cell_key),
      hexSize,
      'flat_top',
    );
    bounds = {
      min_x: rawBounds.min_x,
      min_y: rawBounds.min_y,
      max_x: rawBounds.max_x,
      max_y: rawBounds.max_y,
    };
  }

  let camera;
  if (bounds !== null) {
    const fit = MapGeometry.fitBounds(bounds, viewportWidth, viewportHeight, 0);
    camera = {
      focus: null,
      center: { x: fit.center.x, y: fit.center.y },
      zoom: fit.zoom,
      rotation_degrees: 0,
      fit_mode: 'fit_bounds',
      padding: 0,
      viewport_size: { width: viewportWidth, height: viewportHeight },
    };
  } else {
    camera = {
      focus: null,
      center: { x: 0, y: 0 },
      zoom: 1,
      rotation_degrees: 0,
      fit_mode: 'manual',
      padding: 0,
      viewport_size: { width: viewportWidth, height: viewportHeight },
    };
  }

  return {
    schema_version: 'map-scene-v1',
    scene_id: sceneId,
    revision,
    profile: GAMEPLAY_SURFACE_PROFILE,
    surface_binding: {
      surface: GAMEPLAY_SURFACE_PROFILE,
      context_id: finalContextId,
      campaign_id: campaignId,
    },
    coordinate_system: {
      domain,
      orientation: 'flat_top',
      hex_size: hexSize,
      width: null,
      height: null,
    },
    capabilities,
    bounds,
    camera,
    layers,
    cells: sortedCells,
    placements: sortedPlacements,
    assets,
    selection: {
      selected_cell_keys: [],
      selected_placement_ids: [],
      hovered_cell_key: null,
      hovered_placement_id: null,
    },
  };
}

export class GameplaySurfaceAdapter extends MapSurfaceAdapter {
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
    if (!isPhpArrayLike(settings.visualState)) {
      fail('mount(host, settings) requires settings.visualState to be an object');
    }
    this._host = host;
    this._settings = { ...settings };
    this._mounted = true;
  }

  loadScene() {
    if (!this._mounted || !this._settings) {
      fail('loadScene() requires mount(host, settings) first');
    }
    return buildScene(this._settings);
  }

  dispatchIntent(intent) {
    const intentType = isPlainObject(intent) && typeof intent.type === 'string'
      ? ` (intent "${intent.type}")`
      : '';
    fail(`dispatchIntent(intent) is not supported for the gameplay surface${intentType}`);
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
