/**
 * Contract tests for js/v2/map/DungeonEditorSurfaceAdapter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  DUNGEON_DEFAULT_HEX_SIZE,
  DUNGEON_SURFACE_PROFILE,
  DungeonEditorSurfaceAdapter,
} from '../../js/v2/map/DungeonEditorSurfaceAdapter.js';
import { MapScene } from '../../js/v2/map/MapScene.js';

function hostElement(width = 800, height = 600) {
  return { getBoundingClientRect: () => ({ width, height }) };
}

function dungeonPayload(overrides = {}) {
  return {
    draft_id: 'draft-1',
    dungeon_id: 'dungeon-1',
    revision: 3,
    base_hexes: [
      { q: 0, r: 0, terrain_type: 'Grass' },
      { q: 1, r: 0, terrain_type: '   ' },
      { q: 0, r: 0, terrain_type: 'Snow' },
    ],
    placements: [
      {
        placement_id: 'room-a',
        origin: { q: 5, r: 2 },
        rotation_steps: 1,
        room: {
          hexes: [
            { q: 1, r: 0, terrain_type: 'Stone' },
            { q: 0, r: 1, terrain_type: 'stone' },
            { q: 1, r: 0, terrain_type: 'mud' },
          ],
          ports: [
            { q: 1, r: 0, label: 'Entry Gate' },
            { q: 0, r: 1, port_id: 'exit-1' },
            { q: 1, r: 0, label: '   ' },
            { q: 1, r: 0, label: '   ', port_id: 'ignored' },
          ],
          objects: [
            {
              family: 'item',
              definition_id: 'torch',
              instance_id: 'inst-1',
              anchor_hex: { q: 1, r: 0 },
              facing: 1,
              name: 'Torch',
            },
            {
              family: 'obstacle',
              definition_id: 'boulder',
              instance_id: 'inst-2',
              anchor_hex: { q: 0, r: 1 },
              facing: 7,
            },
            {
              family: 'actor',
              definition_id: 'goblin-scout',
              instance_id: 'inst-actor',
              anchor_hex: { q: 1, r: 0 },
              name: 'Goblin',
            },
          ],
        },
      },
      {
        placement_id: 'unplaced-room',
        origin: { q: 1, r: 1 },
        rotation_steps: 0,
      },
      'not-a-placement',
    ],
    storyline_items: [
      { item_id: 'item-1', name: 'Find the key', q: 0, r: 0 },
      { item_id: 'item-2', name: '   ', q: 1, r: 0 },
      { item_id: 'item-3', name: 'No coordinates' },
    ],
    ...overrides,
  };
}

function mountedAdapter(settings) {
  const adapter = new DungeonEditorSurfaceAdapter();
  adapter.mount(hostElement(), settings);
  return adapter;
}

function buildScene(settings) {
  return mountedAdapter(settings).loadScene();
}

test('DungeonEditorSurfaceAdapter builds a valid pointy-top dungeon_editor scene', () => {
  const raw = buildScene({ canvasDungeon: dungeonPayload() });
  const scene = new MapScene(raw);

  assert.equal(raw.schema_version, 'map-scene-v1');
  assert.equal(raw.scene_id, 'dungeon_editor:draft-1');
  assert.equal(raw.revision, 3);
  assert.equal(raw.profile, DUNGEON_SURFACE_PROFILE);
  assert.deepEqual(raw.surface_binding, {
    surface: 'dungeon_editor',
    context_id: 'draft-1',
    campaign_id: 0,
  });
  assert.deepEqual(raw.coordinate_system, {
    domain: 'axial',
    orientation: 'pointy_top',
    hex_size: DUNGEON_DEFAULT_HEX_SIZE,
    width: null,
    height: null,
  });
  assert.deepEqual(raw.capabilities, {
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
  assert.deepEqual(Object.keys(raw.bounds).sort(), ['max_x', 'max_y', 'min_x', 'min_y']);
  assert.equal(raw.camera.fit_mode, 'fit_bounds');
  assert.equal(raw.camera.padding, 0);
  assert.equal(raw.camera.rotation_degrees, 0);
  assert.equal(raw.camera.focus, null);
  assert.deepEqual(raw.camera.viewport_size, { width: 800, height: 600 });
  assert.deepEqual(raw.selection, {
    selected_cell_keys: [],
    selected_placement_ids: [],
    hovered_cell_key: null,
    hovered_placement_id: null,
  });
  assert.ok(scene);
});

test('DungeonEditorSurfaceAdapter emits first-wins base and room cells with seeded terrain', () => {
  const raw = buildScene({ canvasDungeon: dungeonPayload() });

  assert.deepEqual(raw.cells.map((cell) => cell.cell_key), [
    'axial:0,0',
    'axial:1,0',
    'axial:4,3',
    'axial:5,3',
  ]);
  const byKey = Object.fromEntries(raw.cells.map((cell) => [cell.cell_key, cell]));
  assert.deepEqual(byKey['axial:0,0'], {
    cell_key: 'axial:0,0',
    cell_ref: { domain: 'axial', axial: { q: 0, r: 0 } },
    terrain_type: 'grass',
    terrain_asset_key: 'terrain:grass',
    source_asset_key: null,
    label: null,
    visible: true,
    tags: [],
  });
  assert.equal(byKey['axial:1,0'].terrain_type, null);
  assert.equal(byKey['axial:1,0'].terrain_asset_key, null);
  assert.equal(byKey['axial:4,3'].terrain_type, 'stone');
  assert.equal(byKey['axial:4,3'].terrain_asset_key, 'terrain:stone');
  assert.equal(byKey['axial:5,3'].terrain_type, 'stone');
  for (const cell of raw.cells) {
    assert.equal(cell.visible, true);
  }

  assert.deepEqual(raw.assets.map((asset) => asset.asset_key), [
    'object:item:torch',
    'object:obstacle:boulder',
    'terrain:grass',
    'terrain:stone',
  ]);
  for (const asset of raw.assets) {
    assert.equal(asset.source, 'dungeon_scene_seed');
    assert.equal(asset.status, 'missing');
    assert.equal(asset.missing_reason, 'unset');
    assert.equal(asset.variant, 'original');
    assert.equal(asset.url, null);
    assert.equal(asset.hash, null);
    assert.equal(asset.width, null);
    assert.equal(asset.height, null);
    assert.equal(asset.mime_type, null);
  }
  assert.equal(raw.assets.find((a) => a.asset_key === 'terrain:grass').kind, 'terrain');
  assert.equal(raw.assets.find((a) => a.asset_key === 'object:item:torch').kind, 'object');
});

test('DungeonEditorSurfaceAdapter lets district ground override fallback walls', () => {
  const payload = dungeonPayload();
  payload.base_hexes = [{ q: 0, r: 0, terrain_type: 'wall' }];
  payload.placements = [{
    placement_id: 'ground',
    origin: { q: 0, r: 0 },
    rotation_steps: 0,
    room: {
      room_id: 'district-ground',
      room_type: 'street',
      size_category: 'district',
      hexes: [{ q: 0, r: 0, terrain_type: 'dirt' }],
      ports: [],
      objects: [],
    },
  }];
  const raw = buildScene({ canvasDungeon: payload });

  assert.equal(raw.cells.length, 1);
  assert.equal(raw.cells[0].terrain_type, 'dirt');
});

test('DungeonEditorSurfaceAdapter transforms placements and skips actors and empty story items', () => {
  const raw = buildScene({ canvasDungeon: dungeonPayload() });

  assert.deepEqual(raw.placements.map((placement) => placement.placement_id), [
    'label:room-a:port:0',
    'label:room-a:port:1',
    'label:storyline:0:item-1',
    'object:room-a:inst-1',
    'object:room-a:inst-2',
  ]);
  const byId = Object.fromEntries(raw.placements.map((p) => [p.placement_id, p]));

  assert.deepEqual(byId['label:room-a:port:0'], {
    placement_id: 'label:room-a:port:0',
    kind: 'label',
    object_ref: null,
    cell_key: 'axial:5,3',
    position: null,
    layer_id: 'labels',
    asset_key: null,
    label: 'Entry Gate',
    rotation_degrees: 0,
    scale: 1,
    z_order: 0,
    visible: true,
    interactive: false,
    hit_area: null,
  });
  assert.equal(byId['label:room-a:port:1'].cell_key, 'axial:4,3');
  assert.equal(byId['label:room-a:port:1'].label, 'exit-1');

  assert.equal(byId['label:storyline:0:item-1'].cell_key, 'axial:0,0');
  assert.equal(byId['label:storyline:0:item-1'].label, 'Find the key');
  assert.equal(byId['label:storyline:0:item-1'].layer_id, 'labels');

  assert.deepEqual(byId['object:room-a:inst-1'], {
    placement_id: 'object:room-a:inst-1',
    kind: 'object',
    object_ref: 'item:torch',
    cell_key: 'axial:5,3',
    position: null,
    layer_id: 'objects',
    asset_key: 'object:item:torch',
    label: 'Torch',
    rotation_degrees: 60,
    scale: 1,
    z_order: 0,
    visible: true,
    interactive: false,
    hit_area: null,
  });
  assert.equal(byId['object:room-a:inst-2'].cell_key, 'axial:4,3');
  assert.equal(byId['object:room-a:inst-2'].object_ref, 'obstacle:boulder');
  assert.equal(byId['object:room-a:inst-2'].label, null);
  assert.equal(byId['object:room-a:inst-2'].rotation_degrees, 60);

  for (const placement of raw.placements) {
    assert.equal(placement.interactive, false);
    assert.equal(placement.hit_area, null);
    assert.equal(placement.z_order, 0);
    assert.equal(placement.scale, 1);
    assert.equal(placement.position, null);
    assert.equal(placement.visible, true);
  }
  assert.ok(!raw.placements.some((p) => p.placement_id.includes('inst-actor')));
  assert.ok(!raw.placements.some((p) => p.placement_id.includes('item-2')));
});

test('DungeonEditorSurfaceAdapter layers follow dungeon_editor defaults', () => {
  const raw = buildScene({ canvasDungeon: dungeonPayload() });
  assert.deepEqual(
    raw.layers.map((layer) => [layer.id, layer.visible, layer.interactive, layer.asset_key]),
    [
      ['source_art', false, false, null],
      ['terrain', true, false, null],
      ['district_cells', true, false, null],
      ['objects', true, true, null],
      ['grid', true, false, null],
      ['labels', true, true, null],
      ['fog', true, true, null],
      ['tokens', false, false, null],
      ['overlays', true, true, null],
      ['hud', true, true, null],
    ],
  );
  assert.equal(raw.layers.find((layer) => layer.id === 'fog').label, 'Fog of War');
});

test('DungeonEditorSurfaceAdapter suffixes duplicate placement ids', () => {
  const payload = {
    draft_id: 'draft-dup',
    base_hexes: [],
    placements: [
      {
        placement_id: 'dup',
        origin: { q: 0, r: 0 },
        rotation_steps: 0,
        room: {
          objects: [
            {
              family: 'item',
              definition_id: 'torch',
              instance_id: 'inst-1',
              anchor_hex: { q: 0, r: 0 },
            },
          ],
        },
      },
      {
        placement_id: 'dup',
        origin: { q: 1, r: 0 },
        rotation_steps: 0,
        room: {
          objects: [
            {
              family: 'item',
              definition_id: 'torch',
              instance_id: 'inst-1',
              anchor_hex: { q: 0, r: 0 },
            },
          ],
        },
      },
    ],
  };
  const raw = buildScene({ canvasDungeon: payload });
  assert.deepEqual(raw.placements.map((p) => p.placement_id), [
    'object:dup:inst-1',
    'object:dup:inst-1-2',
  ]);
  assert.equal(raw.placements[0].cell_key, 'axial:0,0');
  assert.equal(raw.placements[1].cell_key, 'axial:1,0');
});

test('DungeonEditorSurfaceAdapter handles empty canvases and settings overrides', () => {
  const empty = buildScene({ canvasDungeon: { draft_id: 'draft-empty' } });
  assert.equal(empty.scene_id, 'dungeon_editor:draft-empty');
  assert.equal(empty.bounds, null);
  assert.deepEqual(empty.cells, []);
  assert.deepEqual(empty.placements, []);
  assert.deepEqual(empty.assets, []);
  assert.deepEqual(empty.camera, {
    focus: null,
    center: { x: 0, y: 0 },
    zoom: 1,
    rotation_degrees: 0,
    fit_mode: 'manual',
    padding: 0,
    viewport_size: { width: 800, height: 600 },
  });

  const fallback = buildScene({
    canvasDungeon: { dungeon_id: 'dungeon-9', revision: 0 },
    sceneId: 'custom:dungeon',
    contextId: 'custom-context',
    campaignId: 42,
    revision: 0,
    hexSize: 48,
    viewportWidth: 1024,
    viewportHeight: 768,
  });
  const fallbackScene = new MapScene(fallback);
  assert.ok(fallbackScene);
  assert.equal(fallback.surface_binding.context_id, 'custom-context');
  assert.equal(fallback.scene_id, 'custom:dungeon');
  assert.equal(fallback.surface_binding.campaign_id, 42);
  assert.equal(fallback.revision, 1);
  assert.equal(fallback.coordinate_system.hex_size, 48);
  assert.deepEqual(fallback.camera.viewport_size, { width: 1024, height: 768 });

  const dungeonFallback = buildScene({
    canvasDungeon: { dungeon_id: 'dungeon-9' },
  });
  assert.equal(dungeonFallback.surface_binding.context_id, 'dungeon-9');
  assert.equal(dungeonFallback.scene_id, 'dungeon_editor:dungeon-9');
});

test('DungeonEditorSurfaceAdapter reports projection errors', () => {
  assert.throws(
    () => buildScene({ canvasDungeon: { base_hexes: [] } }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_context_missing/,
  );
  assert.throws(
    () => buildScene({ canvasDungeon: { draft_id: 'd', base_hexes: [{ q: 0 }] } }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_base_hex_invalid:d/,
  );
  assert.throws(
    () => buildScene({ canvasDungeon: { draft_id: 'd', placements: [{ room: {} }] } }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_placement_id_missing:d/,
  );
  assert.throws(
    () => buildScene({
      canvasDungeon: { draft_id: 'd', placements: [{ placement_id: 'p', room: {} }] },
    }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_origin_missing:p/,
  );
  assert.throws(
    () => buildScene({
      canvasDungeon: {
        draft_id: 'd',
        placements: [
          { placement_id: 'p', origin: { q: 0, r: 0 }, room: { hexes: [{ r: 0 }] } },
        ],
      },
    }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_hex_invalid:p/,
  );
  assert.throws(
    () => buildScene({
      canvasDungeon: {
        draft_id: 'd',
        placements: [
          {
            placement_id: 'p',
            origin: { q: 0, r: 0 },
            room: {
              objects: [{ family: 'monster', definition_id: 'x', instance_id: 'i-1' }],
            },
          },
        ],
      },
    }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_object_invalid:p:i-1/,
  );
  assert.throws(
    () => buildScene({
      canvasDungeon: {
        draft_id: 'd',
        placements: [
          {
            placement_id: 'p',
            origin: { q: 0, r: 0 },
            room: {
              objects: [{ family: 'item', definition_id: 'torch', instance_id: 'i-2' }],
            },
          },
        ],
      },
    }),
    /DungeonEditorSurfaceAdapter: dungeon_editor_projection_object_anchor_missing:i-2/,
  );
  assert.throws(
    () => buildScene({
      canvasDungeon: {
        draft_id: 'd',
        placements: [
          {
            placement_id: 'p',
            origin: { q: 0, r: 0 },
            rotation_steps: 7,
            room: { hexes: [{ q: 0, r: 0 }] },
          },
        ],
      },
    }),
    /DungeonEditorSurfaceAdapter: placement_transform_rotation_out_of_range:7/,
  );
});

test('DungeonEditorSurfaceAdapter requires the shared placement transform', () => {
  const saved = globalThis.DungeonCrawlerPlacementTransform;
  try {
    globalThis.DungeonCrawlerPlacementTransform = undefined;
    assert.throws(
      () => buildScene({ canvasDungeon: { draft_id: 'd' } }),
      /DungeonEditorSurfaceAdapter: placement_transform_unavailable/,
    );
  } finally {
    globalThis.DungeonCrawlerPlacementTransform = saved;
  }
});

test('DungeonEditorSurfaceAdapter enforces mount lifecycle', () => {
  const adapter = new DungeonEditorSurfaceAdapter();
  assert.throws(
    () => adapter.loadScene(),
    /DungeonEditorSurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.teardown(),
    /DungeonEditorSurfaceAdapter: teardown\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.mount(null, { canvasDungeon: {} }),
    /DungeonEditorSurfaceAdapter: mount\(host, settings\) requires a host/,
  );
  assert.throws(
    () => adapter.mount(hostElement(), {}),
    /DungeonEditorSurfaceAdapter: mount\(host, settings\) requires settings\.canvasDungeon to be an object/,
  );
  adapter.mount(hostElement(), { canvasDungeon: { draft_id: 'd' } });
  assert.throws(
    () => adapter.mount(hostElement(), { canvasDungeon: { draft_id: 'd' } }),
    /DungeonEditorSurfaceAdapter: mount\(host, settings\) called while already mounted/,
  );
  assert.throws(
    () => adapter.dispatchIntent({ type: 'select_cell' }),
    /DungeonEditorSurfaceAdapter: dispatchIntent\(intent\) is not supported for the dungeon editor surface \(intent "select_cell"\)/,
  );
  adapter.teardown();
  assert.throws(
    () => adapter.loadScene(),
    /DungeonEditorSurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
});
