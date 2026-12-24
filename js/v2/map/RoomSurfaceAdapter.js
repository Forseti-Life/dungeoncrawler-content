/**
 * @file Map surface adapter for the room editor.
 *
 * Converts a room editor room payload into a validated map-scene-v1 document.
 * Rooms render with the room_editor profile, edit capability enabled, and
 * actor placements skipped because the room_editor contract forbids tokens.
 */
import { MapSurfaceAdapter } from './MapSurfaceAdapter.js';
import * as MapGeometry from './MapGeometry.js';

export const ROOM_SURFACE_PROFILE = 'room_editor';
export const ROOM_DEFAULT_HEX_SIZE = 32;
export const ROOM_DEFAULT_VIEWPORT = Object.freeze({ width: 800, height: 600 });

const ROOM_OBJECT_FAMILIES = Object.freeze(['item', 'obstacle', 'trap', 'hazard']);

const LAYER_DEFINITIONS = Object.freeze([
  { id: 'source_art', label: 'Source Art', z_index: 5, surface_scope: 'world', visible: false, interactive: false },
  { id: 'terrain', label: 'Terrain', z_index: 10, surface_scope: 'world', visible: true, interactive: false },
  { id: 'district_cells', label: 'District', z_index: 15, surface_scope: 'world', visible: false, interactive: false },
  { id: 'objects', label: 'Objects', z_index: 20, surface_scope: 'world', visible: true, interactive: true },
  { id: 'grid', label: 'Grid', z_index: 25, surface_scope: 'world', visible: true, interactive: false },
  { id: 'labels', label: 'Labels', z_index: 30, surface_scope: 'world', visible: true, interactive: false },
  { id: 'fog', label: 'Fog', z_index: 35, surface_scope: 'world', visible: false, interactive: false },
  { id: 'tokens', label: 'Tokens', z_index: 40, surface_scope: 'world', visible: false, interactive: false },
  { id: 'overlays', label: 'Overlays', z_index: 45, surface_scope: 'world', visible: true, interactive: false },
  { id: 'hud', label: 'HUD', z_index: 50, surface_scope: 'screen', visible: true, interactive: false },
]);

const ROOM_CAPABILITIES = Object.freeze({
  edit: true,
  overlays: true,
  fog_of_war: false,
  tokens: false,
  labels: true,
  source_art: false,
  measure: true,
  pan: true,
  zoom: true,
});

const IDENTIFIER_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const TERRAIN_TYPE_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const SEED_ASSET_SOURCE = 'room_scene_seed';

function fail(message) {
  throw new Error(`RoomSurfaceAdapter: ${message}`);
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

function sanitizePlacementId(value, maxLength = 200) {
  return String(value ?? '')
    .trim()
    .replace(/[^A-Za-z0-9:._-]+/g, '-')
    .replace(/^[^A-Za-z0-9]+/, '')
    .slice(0, maxLength)
    .replace(/[^A-Za-z0-9]+$/, '');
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
    const terrainType = rawTerrain === '' ? null : rawTerrain;
    if (
      terrainType !== null
      && (terrainType.length > 64 || !TERRAIN_TYPE_PATTERN.test(terrainType))
    ) {
      fail(
        `${path}.terrain_type "${terrainType}" must be 1-64 characters matching `
        + `${IDENTIFIER_PATTERN} so it can be mapped to a terrain asset key`,
      );
    }

    return {
      q,
      r,
      cellKey,
      terrainType,
      visible: hex.is_visible !== false,
      path,
    };
  });
}

function normalizeObjectPlacement(rawPlacement, index, cellKeys, hexSize) {
  const path = `settings.canvasRoom.placements[${index}]`;
  const reference = isPlainObject(rawPlacement.definition_ref)
    ? rawPlacement.definition_ref
    : {};
  const family = typeof reference.family === 'string'
    ? reference.family.trim().toLowerCase()
    : '';
  if (family === 'actor') {
    return null;
  }
  if (!ROOM_OBJECT_FAMILIES.includes(family)) {
    fail(
      `${path}.definition_ref.family "${family}" is not supported `
      + `(expected one of ${ROOM_OBJECT_FAMILIES.join(', ')})`,
    );
  }
  const instanceId = assertNonEmptyString(rawPlacement.instance_id, `${path}.instance_id`);
  const definitionId = assertNonEmptyString(
    reference.definition_id,
    `${path}.definition_ref.definition_id`,
  );
  if (definitionId.length > 191 || !IDENTIFIER_PATTERN.test(definitionId)) {
    fail(
      `${path}.definition_ref.definition_id "${definitionId}" must be 1-191 characters matching `
      + `the map asset id pattern`,
    );
  }
  const anchor = rawPlacement.anchor_hex;
  if (!isPlainObject(anchor)) {
    fail(`${path}.anchor_hex must be an object with q and r`);
  }
  const q = assertFiniteInteger(anchor.q, `${path}.anchor_hex.q`);
  const r = assertFiniteInteger(anchor.r, `${path}.anchor_hex.r`);
  const cellKey = MapGeometry.axialCellKey(q, r);
  if (!cellKeys.has(cellKey)) {
    fail(`${path}.anchor_hex references unknown cell "${cellKey}"`);
  }
  const facing = rawPlacement.facing === undefined || rawPlacement.facing === null
    ? 0
    : assertFiniteInteger(rawPlacement.facing, `${path}.facing`);
  const rotation = (((facing % 6) + 6) % 6) * 60;

  const objectRef = `${family}:${definitionId}`;
  if (objectRef.length > 200) {
    fail(`${path} generated object_ref "${objectRef}" is longer than 200 characters`);
  }
  const assetKey = `object:${family}:${definitionId}`;
  if (assetKey.length > 200) {
    fail(`${path} generated asset key "${assetKey}" is longer than 200 characters`);
  }
  const placementId = sanitizePlacementId(`object:${instanceId}`);
  if (placementId === '' || !IDENTIFIER_PATTERN.test(placementId)) {
    fail(`${path} generated placement id from instance_id "${instanceId}" is not valid`);
  }

  const rawLabel = typeof rawPlacement.label === 'string' ? rawPlacement.label.trim() : '';
  if (rawLabel.length > 200) {
    fail(`${path}.label must be at most 200 characters`);
  }

  return {
    placement_id: placementId,
    kind: 'object',
    object_ref: objectRef,
    cell_key: cellKey,
    position: null,
    layer_id: 'objects',
    asset_key: assetKey,
    label: rawLabel === '' ? null : rawLabel,
    rotation_degrees: rotation,
    scale: 1,
    visible: true,
    interactive: true,
    hit_area: { shape: 'circle', width: hexSize, height: hexSize },
    assetKind: 'object',
    assetKeyForSeed: assetKey,
  };
}

function normalizePortMarkers(ports, family, cellKeys) {
  if (ports === undefined || ports === null) {
    return [];
  }
  if (!Array.isArray(ports)) {
    fail(`settings.canvasRoom.${family}_ports must be an array when provided`);
  }
  return ports.map((port, index) => {
    const path = `settings.canvasRoom.${family}_ports[${index}]`;
    if (!isPlainObject(port)) {
      fail(`${path} must be an object`);
    }
    const portId = assertNonEmptyString(port.port_id, `${path}.port_id`);
    const hex = port.hex;
    if (!isPlainObject(hex)) {
      fail(`${path}.hex must be an object with q and r`);
    }
    const q = assertFiniteInteger(hex.q, `${path}.hex.q`);
    const r = assertFiniteInteger(hex.r, `${path}.hex.r`);
    const cellKey = MapGeometry.axialCellKey(q, r);
    if (!cellKeys.has(cellKey)) {
      fail(`${path}.hex references unknown cell "${cellKey}"`);
    }
    const fallbackLabel = family === 'entry'
      ? `Entry port ${portId}`
      : `Exit port ${portId}`;
    const rawLabel = typeof port.label === 'string' ? port.label.trim() : '';
    const label = rawLabel === '' ? fallbackLabel : rawLabel;
    if (label.length > 200) {
      fail(`${path}.label must be at most 200 characters`);
    }
    const placementId = sanitizePlacementId(`marker_${family}:${portId}`);
    if (placementId === '' || !IDENTIFIER_PATTERN.test(placementId)) {
      fail(`${path}.port_id "${portId}" does not produce a valid marker placement id`);
    }
    return {
      placement_id: placementId,
      kind: 'marker',
      object_ref: null,
      cell_key: cellKey,
      position: null,
      layer_id: 'overlays',
      asset_key: null,
      label,
      rotation_degrees: 0,
      scale: 1,
      visible: true,
      interactive: false,
      hit_area: null,
      assetKind: null,
      assetKeyForSeed: null,
    };
  });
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

export class RoomSurfaceAdapter extends MapSurfaceAdapter {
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
    const hexes = normalizeHexes(canvasRoom.hexes);
    const cellKeys = new Set(hexes.map((hex) => hex.cellKey));

    const hexSize = normalizePositiveNumber(
      settings.hexSize,
      ROOM_DEFAULT_HEX_SIZE,
      'settings.hexSize',
    );
    if (hexSize < 0.01) {
      fail('settings.hexSize must be >= 0.01');
    }
    const viewportWidth = normalizePositiveNumber(
      settings.viewportWidth,
      ROOM_DEFAULT_VIEWPORT.width,
      'settings.viewportWidth',
    );
    const viewportHeight = normalizePositiveNumber(
      settings.viewportHeight,
      ROOM_DEFAULT_VIEWPORT.height,
      'settings.viewportHeight',
    );
    const rawRevision = settings.revision === undefined
      ? 1
      : assertFiniteInteger(settings.revision, 'settings.revision');
    if (rawRevision < 0) {
      fail('settings.revision must be >= 0');
    }
    const revision = Math.max(1, rawRevision);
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
    const defaultSceneId = `room_editor:${sanitizePlacementId(roomId, 180) || 'room'}`;
    const sceneId = settings.sceneId === undefined
      ? defaultSceneId
      : assertNonEmptyString(settings.sceneId, 'settings.sceneId');
    if (sceneId.length > 200 || !IDENTIFIER_PATTERN.test(sceneId)) {
      fail('scene_id must be 1-200 characters matching the map scene id pattern');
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
      let terrainType = hex.terrainType;
      let terrainAssetKey = null;
      if (terrainType !== null) {
        terrainAssetKey = `terrain:${terrainType}`;
        if (terrainAssetKey.length > 200) {
          fail(`${hex.path}.terrain_type produces an asset key longer than 200 characters`);
        }
        addAsset(terrainAssetKey, 'terrain');
      }
      cells.push({
        cell_key: hex.cellKey,
        cell_ref: { domain: 'axial', axial: { q: hex.q, r: hex.r } },
        terrain_type: terrainType,
        terrain_asset_key: terrainAssetKey,
        source_asset_key: null,
        label: null,
        visible: hex.visible,
        tags: [],
      });
    }

    const rawPlacements = canvasRoom.placements === undefined ? [] : canvasRoom.placements;
    if (!Array.isArray(rawPlacements)) {
      fail('settings.canvasRoom.placements must be an array when provided');
    }
    const objectEntries = [];
    for (let index = 0; index < rawPlacements.length; index += 1) {
      const rawPlacement = rawPlacements[index];
      if (!isPlainObject(rawPlacement)) {
        continue;
      }
      const entry = normalizeObjectPlacement(rawPlacement, index, cellKeys, hexSize);
      if (entry === null) {
        continue;
      }
      objectEntries.push(entry);
    }
    const portEntries = [
      ...normalizePortMarkers(canvasRoom.entry_ports, 'entry', cellKeys),
      ...normalizePortMarkers(canvasRoom.exit_ports, 'exit', cellKeys),
    ];

    for (const entry of [...objectEntries, ...portEntries]) {
      if (entry.assetKeyForSeed !== null) {
        addAsset(entry.assetKeyForSeed, entry.assetKind);
      }
      placements.push({
        placement_id: entry.placement_id,
        kind: entry.kind,
        object_ref: entry.object_ref,
        cell_key: entry.cell_key,
        position: entry.position,
        layer_id: entry.layer_id,
        asset_key: entry.asset_key,
        label: entry.label,
        rotation_degrees: entry.rotation_degrees,
        scale: entry.scale,
        z_order: placements.length,
        visible: entry.visible,
        interactive: entry.interactive,
        hit_area: entry.hit_area,
      });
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
      profile: ROOM_SURFACE_PROFILE,
      surface_binding: {
        surface: ROOM_SURFACE_PROFILE,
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
      capabilities: { ...ROOM_CAPABILITIES },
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
      `dispatchIntent(intent) is not supported for the room editor surface`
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
