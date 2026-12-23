/**
 * Shared original fixtures for js/v2/map contract tests.
 */
import { LAYER_ORDER } from '../../js/v2/map/MapScene.js';

const LAYER_Z = {
  source_art: 5, terrain: 10, district_cells: 15, objects: 20, grid: 25,
  labels: 30, fog: 35, tokens: 40, overlays: 45, hud: 50,
};
const LABELS = {
  source_art: 'Source Art', terrain: 'Terrain', district_cells: 'District',
  objects: 'Objects', grid: 'Grid', labels: 'Labels', fog: 'Fog',
  tokens: 'Tokens', overlays: 'Overlays', hud: 'HUD',
};

export function availableAsset(assetKey, kind, overrides = {}) {
  return {
    asset_key: assetKey,
    kind,
    variant: null,
    status: 'available',
    url: `/files/${assetKey.replace(':', '-')}.webp`,
    missing_reason: null,
    source: 'generated',
    hash: 'a'.repeat(64),
    width: 128,
    height: 128,
    mime_type: 'image/webp',
    ...overrides,
  };
}

export function missingAsset(assetKey, kind, missingReason = 'file_missing') {
  return {
    asset_key: assetKey,
    kind,
    variant: null,
    status: 'missing',
    url: null,
    missing_reason: missingReason,
    source: 'generated',
    hash: null,
    width: null,
    height: null,
    mime_type: null,
  };
}

export function layerCapabilityEnabled(profile, id) {
  if (profile === 'room_editor' || profile === 'dungeon_editor') {
    return id !== 'tokens';
  }
  if (profile === 'gameplay_map') {
    return id !== 'source_art';
  }
  return true;
}

export function makeScene(overrides = {}) {
  const profile = overrides.profile || 'gameplay_map';
  const gatedIds = new Set(['source_art', 'overlays', 'labels', 'fog', 'tokens']);
  const capabilities = {
    edit: profile === 'room_editor' || profile === 'dungeon_editor',
    overlays: true,
    fog_of_war: true,
    tokens: !(profile === 'room_editor' || profile === 'dungeon_editor'),
    labels: true,
    source_art: profile !== 'gameplay_map',
    measure: true,
    pan: true,
    zoom: true,
    ...(overrides.capabilities || {}),
  };
  const assets = overrides.assets || [
    availableAsset('terrain:grass', 'terrain'),
    availableAsset('object:rock', 'object'),
  ];
  const layers = LAYER_ORDER.map((id) => {
    const cap = {
      source_art: 'source_art', overlays: 'overlays', labels: 'labels',
      fog: 'fog_of_war', tokens: 'tokens',
    }[id];
    const visible = cap ? capabilities[cap] === true : true;
    return {
      id,
      label: LABELS[id],
      z_index: LAYER_Z[id],
      surface_scope: id === 'hud' ? 'screen' : 'world',
      visible,
      interactive: id !== 'hud',
      asset_key: id === 'source_art' && capabilities.source_art
        ? 'source_map:keep'
        : null,
    };
  });
  if (!assets.some((a) => a.asset_key === 'source_map:keep')
    && capabilities.source_art === true) {
    assets.push(availableAsset('source_map:keep', 'source_map'));
  }
  const cells = overrides.cells || [{
    cell_key: 'axial:0,0',
    cell_ref: { domain: 'axial', axial: { q: 0, r: 0 } },
    terrain_type: 'grass',
    terrain_asset_key: 'terrain:grass',
    source_asset_key: null,
    label: null,
    visible: true,
    tags: [],
  }];
  const placements = overrides.placements || [{
    placement_id: 'obj-1',
    kind: 'object',
    object_ref: 'rock',
    cell_key: 'axial:0,0',
    position: null,
    layer_id: 'objects',
    asset_key: 'object:rock',
    label: null,
    rotation_degrees: 0,
    scale: 1,
    z_order: 0,
    visible: true,
    interactive: true,
    hit_area: { shape: 'circle', width: 32, height: 32 },
  }];
  const base = {
    schema_version: 'map-scene-v1',
    scene_id: 'scene:test-1',
    revision: 1,
    profile,
    surface_binding: {
      surface: profile,
      context_id: 'ctx-1',
      campaign_id: 7,
    },
    coordinate_system: {
      domain: 'axial',
      orientation: 'pointy_top',
      hex_size: 32,
      width: null,
      height: null,
    },
    capabilities,
    bounds: null,
    camera: {
      focus: null,
      center: { x: 0, y: 0 },
      zoom: 1,
      rotation_degrees: 0,
      fit_mode: 'manual',
      padding: 0,
      viewport_size: { width: 800, height: 600 },
    },
    layers,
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
  return { ...base, ...overrides, capabilities, assets, layers, cells, placements };
}

export function makeResponse({ ok = true, status = 200, statusText = 'OK', body = { assets: [] } } = {}) {
  return {
    ok,
    status,
    statusText,
    async json() { return body; },
    async text() { return JSON.stringify(body); },
  };
}
