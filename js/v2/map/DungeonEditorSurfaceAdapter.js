/**
 * @file Map surface adapter for the dungeon editor.
 *
 * Converts a dungeon editor draft read model into a validated map-scene-v1
 * document. This mirrors DungeonEditorMapSceneProjector + MapSceneAssembler
 * (dungeon_editor profile) on the PHP side: base hexes first-wins, room
 * placements transformed into level space via placementTransform.toLevel,
 * actors skipped (the dungeon_editor profile does not expose tokens), and all
 * placements emitted non-interactive because the surface is an editor preview.
 */
import { MapSurfaceAdapter } from './MapSurfaceAdapter.js';
import * as MapGeometry from './MapGeometry.js';
import '../editor/placementTransform.js';

export const DUNGEON_SURFACE_PROFILE = 'dungeon_editor';
export const DUNGEON_DEFAULT_HEX_SIZE = 32;
export const DUNGEON_DEFAULT_VIEWPORT = Object.freeze({ width: 800, height: 600 });

const DUNGEON_OBJECT_FAMILIES = Object.freeze(['item', 'obstacle', 'trap', 'hazard']);

const LAYER_DEFINITIONS = Object.freeze([
  { id: 'source_art', label: 'Source Art', z_index: 5, surface_scope: 'world', visible: false, interactive: false },
  { id: 'terrain', label: 'Terrain', z_index: 10, surface_scope: 'world', visible: true, interactive: false },
  { id: 'district_cells', label: 'District Cells', z_index: 15, surface_scope: 'world', visible: true, interactive: false },
  { id: 'objects', label: 'Objects', z_index: 20, surface_scope: 'world', visible: true, interactive: true },
  { id: 'grid', label: 'Grid', z_index: 25, surface_scope: 'world', visible: true, interactive: false },
  { id: 'labels', label: 'Labels', z_index: 30, surface_scope: 'world', visible: true, interactive: true },
  { id: 'fog', label: 'Fog of War', z_index: 35, surface_scope: 'world', visible: true, interactive: true },
  { id: 'tokens', label: 'Tokens', z_index: 40, surface_scope: 'world', visible: false, interactive: false },
  { id: 'overlays', label: 'Overlays', z_index: 45, surface_scope: 'world', visible: true, interactive: true },
  { id: 'hud', label: 'HUD', z_index: 50, surface_scope: 'screen', visible: true, interactive: true },
]);

const DUNGEON_CAPABILITIES = Object.freeze({
  edit: true,
  overlays: true,
  fog_of_war: true,
  tokens: false,
  labels: true,
  source_art: false,
  measure: true,
  pan: true,
  zoom: true,
});

const IDENTIFIER_PATTERN = /^[A-Za-z0-9][A-Za-z0-9:._-]*$/;
const SEED_ASSET_SOURCE = 'dungeon_scene_seed';

function fail(message) {
  throw new Error(`DungeonEditorSurfaceAdapter: ${message}`);
}

function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

function isArrayLike(value) {
  return Array.isArray(value) || isPlainObject(value);
}

function hasOwn(value, key) {
  return Boolean(value) && typeof value === 'object'
    && Object.prototype.hasOwnProperty.call(value, key);
}

function isSet(value, key) {
  return hasOwn(value, key) && value[key] !== undefined && value[key] !== null;
}

function phpString(value) {
  if (value === null || value === undefined) {
    return '';
  }
  if (typeof value === 'string') {
    return value;
  }
  if (typeof value === 'boolean') {
    return value ? '1' : '';
  }
  if (typeof value === 'number') {
    return Number.isFinite(value) ? String(value) : '';
  }
  return 'Array';
}

function phpIntCast(value) {
  if (typeof value === 'boolean') {
    return value ? 1 : 0;
  }
  if (typeof value === 'number') {
    return Number.isFinite(value) ? Math.trunc(value) : 0;
  }
  if (typeof value === 'string') {
    const match = value.match(/^\s*([+-]?[0-9]+)/);
    return match ? Number.parseInt(match[1], 10) : 0;
  }
  return 0;
}

function entriesOf(value) {
  if (value === null || value === undefined || value === false) {
    return [];
  }
  if (Array.isArray(value)) {
    return value.map((entry, index) => [String(index), entry]);
  }
  if (isPlainObject(value)) {
    return Object.entries(value);
  }
  return [['0', value]];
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

function sanitizePlacementId(value, maxLength = 200) {
  const cleaned = String(value ?? '')
    .trim()
    .replace(/[^A-Za-z0-9:._-]+/g, '-')
    .replace(/^[^A-Za-z0-9]+/, '')
    .slice(0, maxLength)
    .replace(/[^A-Za-z0-9]+$/, '');
  return cleaned;
}

/** Mirrors DungeonEditorMapSceneProjector::safeId(). */
function safeId(value) {
  const id = phpString(value).replace(/[^A-Za-z0-9:._-]/g, '-');
  return id !== '' ? id : 'placement';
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

function resolveToLevel() {
  const transform = globalThis.DungeonCrawlerPlacementTransform;
  if (!transform || typeof transform.toLevel !== 'function') {
    fail('placement_transform_unavailable');
  }
  return transform.toLevel;
}

function applyTransform(toLevel, hex, transform) {
  try {
    const level = toLevel(hex, transform);
    return { q: phpIntCast(level.q), r: phpIntCast(level.r) };
  } catch (error) {
    fail(error instanceof Error ? error.message : String(error));
  }
  return null;
}

function buildSceneBounds(cellKeys, hexSize) {
  if (cellKeys.length === 0) {
    return null;
  }
  const rawBounds = MapGeometry.cellsBounds(cellKeys, hexSize, 'pointy_top');
  return {
    min_x: rawBounds.min_x,
    min_y: rawBounds.min_y,
    max_x: rawBounds.max_x,
    max_y: rawBounds.max_y,
  };
}

export class DungeonEditorSurfaceAdapter extends MapSurfaceAdapter {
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
    if (!isPlainObject(settings.canvasDungeon)) {
      fail('mount(host, settings) requires settings.canvasDungeon to be an object');
    }
    this._host = host;
    this._settings = { ...settings };
    this._mounted = true;
  }

  loadScene() {
    if (!this._mounted || !this._settings) {
      fail('loadScene() requires mount(host, settings) first');
    }
    const toLevel = resolveToLevel();
    const settings = this._settings;
    const canvasDungeon = settings.canvasDungeon;

    const draftId = phpString(canvasDungeon.draft_id).trim();
    const dungeonId = phpString(canvasDungeon.dungeon_id).trim();
    const rawContextId = draftId !== '' ? draftId : dungeonId;
    if (rawContextId === '') {
      fail('dungeon_editor_projection_context_missing');
    }
    const contextId = settings.contextId === undefined
      ? rawContextId
      : assertNonEmptyString(settings.contextId, 'settings.contextId');
    if (contextId.length > 200) {
      fail('settings.contextId must be at most 200 characters');
    }

    const hexSize = normalizePositiveNumber(
      settings.hexSize,
      DUNGEON_DEFAULT_HEX_SIZE,
      'settings.hexSize',
    );
    if (hexSize < 0.01) {
      fail('settings.hexSize must be >= 0.01');
    }
    const viewportWidth = normalizePositiveNumber(
      settings.viewportWidth,
      DUNGEON_DEFAULT_VIEWPORT.width,
      'settings.viewportWidth',
    );
    const viewportHeight = normalizePositiveNumber(
      settings.viewportHeight,
      DUNGEON_DEFAULT_VIEWPORT.height,
      'settings.viewportHeight',
    );
    const rawRevision = settings.revision === undefined
      ? phpIntCast(canvasDungeon.revision === undefined || canvasDungeon.revision === null
        ? 1
        : canvasDungeon.revision)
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

    const defaultSceneId = `dungeon_editor:${sanitizePlacementId(contextId, 180) || 'dungeon'}`;
    const sceneId = settings.sceneId === undefined
      ? defaultSceneId
      : assertNonEmptyString(settings.sceneId, 'settings.sceneId');
    if (sceneId.length > 200 || !IDENTIFIER_PATTERN.test(sceneId)) {
      fail('scene_id must be 1-200 characters matching the map scene id pattern');
    }

    const cells = new Map();
    const assetKinds = new Map();
    const addAsset = (assetKey, kind) => {
      if (assetKinds.has(assetKey) && assetKinds.get(assetKey) !== kind) {
        fail(`asset key "${assetKey}" is seeded with conflicting kinds`);
      }
      assetKinds.set(assetKey, kind);
    };
    const addCell = (q, r, rawTerrain, overwrite = false) => {
      const cellKey = MapGeometry.axialCellKey(q, r);
      if (cells.has(cellKey) && !overwrite) {
        return;
      }
      const terrainText = typeof rawTerrain === 'string' ? rawTerrain.trim() : '';
      let terrainType = null;
      let terrainAssetKey = null;
      if (terrainText !== '') {
        terrainType = terrainText.toLowerCase();
        if (terrainType.length > 191 || !IDENTIFIER_PATTERN.test(terrainType)) {
          fail(`map_asset_id_invalid:terrain_type:${terrainType}`);
        }
        terrainAssetKey = `terrain:${terrainType}`;
        if (terrainAssetKey.length > 200) {
          fail(`map_asset_key_too_long:${terrainAssetKey}`);
        }
        addAsset(terrainAssetKey, 'terrain');
      }
      cells.set(cellKey, {
        cell_key: cellKey,
        cell_ref: { domain: 'axial', axial: { q, r } },
        terrain_type: terrainType,
        terrain_asset_key: terrainAssetKey,
        source_asset_key: null,
        label: null,
        visible: true,
        tags: [],
      });
    };

    for (const [, hex] of entriesOf(canvasDungeon.base_hexes)) {
      if (!isArrayLike(hex) || !hasOwn(hex, 'q') || !hasOwn(hex, 'r')) {
        fail(`dungeon_editor_projection_base_hex_invalid:${contextId}`);
      }
      addCell(phpIntCast(hex.q), phpIntCast(hex.r), hex.terrain_type ?? null);
    }

    const rawPlacements = [];
    for (const [, rawPlacement] of entriesOf(canvasDungeon.placements)) {
      if (!isArrayLike(rawPlacement)) {
        continue;
      }
      const placementId = phpString(
        rawPlacement.placement_id === undefined || rawPlacement.placement_id === null
          ? ''
          : rawPlacement.placement_id,
      ).trim();
      if (placementId === '') {
        fail(`dungeon_editor_projection_placement_id_missing:${contextId}`);
      }
      const room = isArrayLike(rawPlacement.room) ? rawPlacement.room : null;
      if (room === null) {
        continue;
      }
      const rawOrigin = isArrayLike(rawPlacement.origin) ? rawPlacement.origin : {};
      if (!isSet(rawOrigin, 'q') || !isSet(rawOrigin, 'r')) {
        fail(`dungeon_editor_projection_origin_missing:${placementId}`);
      }
      const rawSteps = rawPlacement.rotation_steps === undefined
        || rawPlacement.rotation_steps === null
        ? 0
        : rawPlacement.rotation_steps;
      const transform = {
        origin: { q: phpIntCast(rawOrigin.q), r: phpIntCast(rawOrigin.r) },
        rotation_steps: phpIntCast(rawSteps),
      };
      const replacesBaseTerrain = room.room_type === 'street'
        || room.size_category === 'district';

      for (const [, hex] of entriesOf(room.hexes)) {
        if (!isArrayLike(hex) || !hasOwn(hex, 'q') || !hasOwn(hex, 'r')) {
          fail(`dungeon_editor_projection_hex_invalid:${placementId}`);
        }
        const level = applyTransform(
          toLevel,
          { q: phpIntCast(hex.q), r: phpIntCast(hex.r) },
          transform,
        );
        addCell(level.q, level.r, hex.terrain_type ?? null, replacesBaseTerrain);
      }

      for (const [index, port] of entriesOf(room.ports)) {
        if (!isArrayLike(port) || !isSet(port, 'q') || !isSet(port, 'r')) {
          continue;
        }
        const level = applyTransform(
          toLevel,
          { q: phpIntCast(port.q), r: phpIntCast(port.r) },
          transform,
        );
        const rawLabel = port.label !== undefined && port.label !== null
          ? port.label
          : (port.port_id !== undefined && port.port_id !== null ? port.port_id : '');
        const labelText = phpString(rawLabel).trim();
        if (labelText === '') {
          continue;
        }
        rawPlacements.push({
          placement_id: safeId(`label:${placementId}:port:${index}`),
          kind: 'label',
          object_ref: null,
          cell_key: MapGeometry.axialCellKey(level.q, level.r),
          position: null,
          layer_id: 'labels',
          asset_key: null,
          label: labelText.slice(0, 200),
          rotation_degrees: 0,
          scale: 1,
          z_order: 0,
          visible: true,
          interactive: false,
          hit_area: null,
        });
      }

      for (const [, object] of entriesOf(room.objects)) {
        if (!isArrayLike(object)) {
          continue;
        }
        const familyRaw = object.family === undefined || object.family === null ? '' : object.family;
        const family = phpString(familyRaw).toLowerCase();
        const definitionId = phpString(
          object.definition_id === undefined || object.definition_id === null
            ? ''
            : object.definition_id,
        ).trim();
        const instanceId = phpString(
          object.instance_id === undefined || object.instance_id === null
            ? ''
            : object.instance_id,
        ).trim();
        if (family === 'actor') {
          continue;
        }
        if (
          !DUNGEON_OBJECT_FAMILIES.includes(family)
          || definitionId === ''
          || instanceId === ''
        ) {
          fail(`dungeon_editor_projection_object_invalid:${placementId}:${instanceId}`);
        }
        const anchor = isArrayLike(object.anchor_hex) ? object.anchor_hex : null;
        if (anchor === null || !isSet(anchor, 'q') || !isSet(anchor, 'r')) {
          fail(`dungeon_editor_projection_object_anchor_missing:${instanceId}`);
        }
        const level = applyTransform(
          toLevel,
          { q: phpIntCast(anchor.q), r: phpIntCast(anchor.r) },
          transform,
        );
        if (definitionId.length > 191 || !IDENTIFIER_PATTERN.test(definitionId)) {
          fail(`map_asset_id_invalid:object_ref:${definitionId}`);
        }
        const objectRef = `${family}:${definitionId}`;
        const assetKey = `object:${family}:${definitionId}`;
        if (assetKey.length > 200) {
          fail(`map_asset_key_too_long:${assetKey}`);
        }
        addAsset(assetKey, 'object');
        const nameRaw = object.name === undefined || object.name === null ? '' : object.name;
        const name = phpString(nameRaw).trim();
        const facing = phpIntCast(
          object.facing === undefined || object.facing === null ? 0 : object.facing,
        );
        rawPlacements.push({
          placement_id: safeId(`object:${placementId}:${instanceId}`),
          kind: 'object',
          object_ref: objectRef,
          cell_key: MapGeometry.axialCellKey(level.q, level.r),
          position: null,
          layer_id: 'objects',
          asset_key: assetKey,
          label: name === '' ? null : name.slice(0, 200),
          rotation_degrees: (((facing % 6) + 6) % 6) * 60,
          scale: 1,
          z_order: 0,
          visible: true,
          interactive: false,
          hit_area: null,
        });
      }
    }

    for (const [index, item] of entriesOf(canvasDungeon.storyline_items)) {
      if (!isArrayLike(item) || !isSet(item, 'q') || !isSet(item, 'r')) {
        continue;
      }
      const rawName = item.name !== undefined && item.name !== null
        ? item.name
        : (item.item_id !== undefined && item.item_id !== null ? item.item_id : '');
      const name = phpString(rawName).trim();
      if (name === '') {
        continue;
      }
      const itemId = item.item_id === undefined || item.item_id === null
        ? ''
        : phpString(item.item_id);
      rawPlacements.push({
        placement_id: safeId(`label:storyline:${index}:${itemId}`),
        kind: 'label',
        object_ref: null,
        cell_key: MapGeometry.axialCellKey(phpIntCast(item.q), phpIntCast(item.r)),
        position: null,
        layer_id: 'labels',
        asset_key: null,
        label: name.slice(0, 200),
        rotation_degrees: 0,
        scale: 1,
        z_order: 0,
        visible: true,
        interactive: false,
        hit_area: null,
      });
    }

    const seenPlacementIds = new Set();
    const placements = rawPlacements.map((placement) => {
      const base = String(placement.placement_id);
      let id = base;
      let suffix = 2;
      while (seenPlacementIds.has(id)) {
        id = `${base}-${suffix}`;
        suffix += 1;
      }
      seenPlacementIds.add(id);
      if (id.length > 200 || !IDENTIFIER_PATTERN.test(id)) {
        fail(`dungeon_editor_projection_placement_id_invalid:${id}`);
      }
      return { ...placement, placement_id: id };
    });
    placements.sort((a, b) => compareStrings(a.placement_id, b.placement_id));

    const sortedCells = Array.from(cells.values())
      .sort((a, b) => compareStrings(a.cell_key, b.cell_key));

    const assetKeys = Array.from(assetKinds.keys()).sort(compareStrings);
    const assets = assetKeys.map((assetKey) => makeSeedAsset(assetKey, assetKinds.get(assetKey)));

    const bounds = buildSceneBounds(sortedCells.map((cell) => cell.cell_key), hexSize);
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
      profile: DUNGEON_SURFACE_PROFILE,
      surface_binding: {
        surface: DUNGEON_SURFACE_PROFILE,
        context_id: contextId,
        campaign_id: campaignId,
      },
      coordinate_system: {
        domain: 'axial',
        orientation: 'pointy_top',
        hex_size: hexSize,
        width: null,
        height: null,
      },
      capabilities: { ...DUNGEON_CAPABILITIES },
      bounds,
      camera,
      layers: buildLayers(),
      cells: sortedCells,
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
      `dispatchIntent(intent) is not supported for the dungeon editor surface`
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
