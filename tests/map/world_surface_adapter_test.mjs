/**
 * Contract tests for js/v2/map/WorldSurfaceAdapter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  WORLD_DEFAULT_HEX_SIZE,
  WORLD_DEFAULT_VIEWPORT,
  WORLD_SURFACE_PROFILE,
  WorldSurfaceAdapter,
} from '../../js/v2/map/WorldSurfaceAdapter.js';
import { MapScene } from '../../js/v2/map/MapScene.js';

const H3_A = '8928308280fffff';
const H3_B = '8928308280ffff0';
const H3_C = '8928308280fffe1';

function hostElement(width = 800, height = 600) {
  return { getBoundingClientRect: () => ({ width, height }) };
}

function worldPayload(overrides = {}) {
  return {
    world_id: 'world-1',
    campaign_id: 7,
    resolutions: {
      14: {
        features: [
          {
            properties: {
              h3_index: H3_A,
              count: 3,
              center: { latitude: 10, longitude: 20 },
            },
          },
          {
            properties: {
              h3_index: H3_B,
              count: 0,
              center: { latitude: 11, longitude: 21 },
            },
          },
        ],
      },
    },
    districts: [
      {
        dungeon_id: 'district-alpha',
        name: 'Alpha',
        latitude: 12.5,
        longitude: 22.5,
      },
    ],
    ...overrides,
  };
}

function mountedAdapter(settings) {
  const adapter = new WorldSurfaceAdapter();
  adapter.mount(hostElement(), settings);
  return adapter;
}

function loadScene(settings) {
  return mountedAdapter(settings).loadScene();
}

test('builds a validated world_map scene with density and district markers', () => {
  const scene = loadScene({
    world: worldPayload(),
    revision: 4,
    hexSize: 40,
    viewportWidth: 1024,
    viewportHeight: 768,
  });

  assert.equal(scene.schema_version, 'map-scene-v1');
  assert.equal(scene.profile, WORLD_SURFACE_PROFILE);
  assert.equal(scene.revision, 4);
  assert.equal(scene.scene_id, 'world:world-1');
  assert.deepEqual(scene.surface_binding, {
    surface: 'world_map',
    context_id: 'world-1',
    campaign_id: 7,
  });
  assert.deepEqual(scene.coordinate_system, {
    domain: 'h3',
    orientation: 'pointy_top',
    hex_size: 40,
    width: null,
    height: null,
  });
  assert.deepEqual(scene.capabilities, {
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
  assert.deepEqual(scene.camera, {
    focus: null,
    center: null,
    zoom: 1,
    rotation_degrees: 0,
    fit_mode: 'manual',
    padding: 16,
    viewport_size: { width: 1024, height: 768 },
  });
  assert.deepEqual(scene.selection, {
    selected_cell_keys: [],
    selected_placement_ids: [],
    hovered_cell_key: null,
    hovered_placement_id: null,
  });
  assert.deepEqual(scene.assets, []);
  assert.deepEqual(scene.cells.map((cell) => cell.cell_key), [`h3:${H3_A}`, `h3:${H3_B}`].sort());
  assert.deepEqual(scene.cells[0], {
    cell_key: `h3:${scene.cells[0].cell_ref.h3}`,
    cell_ref: { domain: 'h3', h3: scene.cells[0].cell_ref.h3 },
    terrain_type: null,
    terrain_asset_key: null,
    source_asset_key: null,
    label: null,
    visible: true,
    tags: ['storyline_density'],
  });
  assert.deepEqual(scene.placements.map((placement) => placement.placement_id), [
    'marker:density:8928308280fffff',
    'marker:district:district-alpha',
  ]);
  assert.deepEqual(scene.placements[0], {
    placement_id: `marker:density:${H3_A}`,
    kind: 'marker',
    object_ref: null,
    cell_key: null,
    position: { x: 20, y: 10 },
    layer_id: 'overlays',
    asset_key: null,
    label: 'storylines:3',
    rotation_degrees: 0,
    scale: 1,
    z_order: 0,
    visible: true,
    interactive: false,
    hit_area: null,
  });
  assert.deepEqual(scene.placements[1].hit_area, { shape: 'circle', width: 24, height: 24 });
  assert.equal(scene.placements[1].interactive, true);
  assert.equal(scene.placements[1].position.x, 22.5);
  assert.equal(scene.placements[1].position.y, 12.5);
  assert.equal(scene.placements[1].label, 'Alpha');
  assert.equal(scene.placements[1].layer_id, 'overlays');

  const layersById = new Map(scene.layers.map((layer) => [layer.id, layer]));
  assert.deepEqual([...layersById.keys()], [
    'source_art', 'terrain', 'district_cells', 'objects', 'grid',
    'labels', 'fog', 'tokens', 'overlays', 'hud',
  ]);
  assert.equal(layersById.get('source_art').visible, false);
  assert.equal(layersById.get('fog').visible, false);
  assert.equal(layersById.get('district_cells').visible, true);
  assert.equal(layersById.get('overlays').visible, true);
  assert.ok(scene.layers.every((layer) => layer.asset_key === null));

  assert.doesNotThrow(() => new MapScene(scene));
});

test('skips invalid features, supports properties fallback, and dedupes cells', () => {
  const scene = loadScene({
    world: worldPayload({
      resolutions: {
        14: {
          features: [
            'not-a-feature',
            { properties: { h3_index: 'not-valid', count: 1 } },
            { properties: { h3_index: ` ${H3_A.toUpperCase()} `, count: 0, center: { latitude: 0, longitude: 0 } } },
            { h3_index: H3_B, count: 2, center: { latitude: 1, longitude: 2 } },
            { properties: { h3_index: H3_B, count: 0, center: { latitude: 9, longitude: 9 } } },
          ],
        },
      },
      districts: [],
    }),
  });

  assert.deepEqual(scene.cells.map((cell) => cell.cell_key), [`h3:${H3_A}`, `h3:${H3_B}`].sort());
  assert.deepEqual(scene.placements.map((placement) => placement.placement_id), [`marker:density:${H3_B}`]);
  assert.equal(scene.placements[0].label, 'storylines:2');
  assert.deepEqual(scene.placements[0].position, { x: 2, y: 1 });
  assert.deepEqual(scene.bounds, {
    min_x: -WORLD_DEFAULT_HEX_SIZE * 0.0001,
    min_y: -WORLD_DEFAULT_HEX_SIZE * 0.0001,
    max_x: 2 + WORLD_DEFAULT_HEX_SIZE * 0.0001,
    max_y: 1 + WORLD_DEFAULT_HEX_SIZE * 0.0001,
  });
  assert.doesNotThrow(() => new MapScene(scene));
});

test('density marker resolves center via callback before properties and caches it', () => {
  const calls = [];
  const scene = loadScene({
    world: worldPayload({
      districts: [],
      resolutions: {
        14: {
          features: [
            { properties: { h3_index: H3_A, count: 2, center: { latitude: 10, longitude: 20 } } },
            { properties: { h3_index: H3_B, count: 0, center: { latitude: 11, longitude: 21 } } },
          ],
        },
      },
    }),
    h3CellCenter: (h3) => {
      calls.push(h3);
      return { latitude: 5, longitude: 6 };
    },
  });

  assert.deepEqual(scene.placements[0].position, { x: 6, y: 5 });
  assert.deepEqual(scene.bounds, {
    min_x: 6 - WORLD_DEFAULT_HEX_SIZE * 0.0001,
    min_y: 5 - WORLD_DEFAULT_HEX_SIZE * 0.0001,
    max_x: 6 + WORLD_DEFAULT_HEX_SIZE * 0.0001,
    max_y: 5 + WORLD_DEFAULT_HEX_SIZE * 0.0001,
  });
  assert.deepEqual(calls.slice().sort(), [H3_A, H3_B].sort());
});

test('throws when H3 centers are missing or invalid', () => {
  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [],
        resolutions: {
          14: {
            features: [{ properties: { h3_index: H3_A, count: 1 } }],
          },
        },
      }),
    }),
    /WorldSurfaceAdapter: world_map_projection_h3_center_missing:8928308280fffff/,
  );

  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [],
        resolutions: {
          14: {
            features: [{ properties: { h3_index: H3_A, count: 0 } }],
          },
        },
      }),
    }),
    /WorldSurfaceAdapter: world_map_projection_h3_center_missing:8928308280fffff/,
  );

  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [],
        resolutions: {
          14: {
            features: [{
              properties: { h3_index: H3_A, count: 1, center: { latitude: 100, longitude: 20 } },
            }],
          },
        },
      }),
    }),
    /WorldSurfaceAdapter: world_map_projection_h3_center_invalid:8928308280fffff/,
  );

  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [],
        resolutions: {
          14: {
            features: [{ properties: { h3_index: H3_A, count: 1, center: { latitude: 'north', longitude: 2 } } }],
          },
        },
      }),
    }),
    /WorldSurfaceAdapter: world_map_projection_h3_center_invalid:8928308280fffff/,
  );

  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [],
        resolutions: {
          14: { features: [{ properties: { h3_index: H3_A, count: 1 } }] },
        },
      }),
      h3CellCenter: () => ({ latitude: 0 }),
    }),
    /WorldSurfaceAdapter: world_map_projection_h3_center_missing:8928308280fffff/,
  );
});

test('district markers use name fallback, skip empties, and validate coordinates', () => {
  const scene = loadScene({
    world: worldPayload({
      resolutions: {},
      districts: [
        'bad',
        { name: '   ', latitude: 1, longitude: 2 },
        { dungeon_id: 'dungeon-fallback', latitude: 3, longitude: 4 },
        { name: 'Named', dungeon_id: 'dungeon-named', latitude: '5.5', longitude: '6.5' },
      ],
    }),
  });

  assert.equal(scene.placements.length, 2);
  assert.equal(scene.placements[0].placement_id, 'marker:district:dungeon-fallback');
  assert.equal(scene.placements[0].label, 'dungeon-fallback');
  assert.equal(scene.placements[1].placement_id, 'marker:district:dungeon-named');
  assert.equal(scene.placements[1].label, 'Named');
  assert.deepEqual(scene.placements[1].position, { x: 6.5, y: 5.5 });

  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [{ name: 'Missing', latitude: 10 }],
      }),
    }),
    /WorldSurfaceAdapter: world_map_projection_district_coordinates_missing:Missing/,
  );

  assert.throws(
    () => loadScene({
      world: worldPayload({
        districts: [{ dungeon_id: 'broken', latitude: 'north', longitude: 10 }],
      }),
    }),
    /WorldSurfaceAdapter: world_map_projection_district_coordinates_invalid:broken/,
  );
});

test('sanitizes district placement ids and suffixes duplicates in insertion order', () => {
  const scene = loadScene({
    world: worldPayload({
      resolutions: {},
      districts: [
        { dungeon_id: 'dungeon/with spaces', name: 'First', latitude: 1, longitude: 1 },
        { dungeon_id: 'dungeon/with spaces', name: 'Second', latitude: 2, longitude: 2 },
        { name: 'No Id!', latitude: 3, longitude: 3 },
        { name: 'No Id!', latitude: 4, longitude: 4 },
      ],
    }),
  });

  assert.deepEqual(scene.placements.map((placement) => placement.placement_id), [
    'marker:district:No-Id-',
    'marker:district:No-Id--2',
    'marker:district:dungeon-with-spaces',
    'marker:district:dungeon-with-spaces-2',
  ]);
  assert.doesNotThrow(() => new MapScene(scene));
});

test('empty world yields default context, scene id, bounds, and revision', () => {
  const scene = loadScene({ world: {} });

  assert.equal(scene.scene_id, 'world:world');
  assert.equal(scene.surface_binding.context_id, 'world');
  assert.equal(scene.surface_binding.campaign_id, 0);
  assert.equal(scene.revision, 1);
  assert.deepEqual(scene.cells, []);
  assert.deepEqual(scene.placements, []);
  assert.deepEqual(scene.bounds, { min_x: 0, min_y: 0, max_x: 100, max_y: 100 });
  assert.doesNotThrow(() => new MapScene(scene));
});

test('explicit bounds are normalized and validated', () => {
  const scene = loadScene({
    world: worldPayload(),
    bounds: { min_x: -10, min_y: -20, max_x: 30, max_y: 40 },
  });

  assert.deepEqual(scene.bounds, { min_x: -10, min_y: -20, max_x: 30, max_y: 40 });
  assert.doesNotThrow(() => new MapScene(scene));

  assert.throws(
    () => loadScene({ world: worldPayload(), bounds: { min_x: 0, min_y: 0, max_x: 10 } }),
    /WorldSurfaceAdapter: settings.bounds.max_y must be a finite number/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), bounds: { min_x: 0, min_y: 0, max_x: 10, max_y: 10, extra: 1 } }),
    /WorldSurfaceAdapter: settings.bounds has unexpected key "extra"/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), bounds: { min_x: 10, min_y: 0, max_x: 5, max_y: 10 } }),
    /WorldSurfaceAdapter: settings.bounds requires min_x <= max_x and min_y <= max_y/,
  );
});

test('context, scene id, revision, and campaign overrides are validated', () => {
  const scene = loadScene({
    world: worldPayload(),
    contextId: '  custom-context  ',
    sceneId: 'world:custom-scene',
    revision: 0,
    campaignId: 0,
  });
  assert.equal(scene.scene_id, 'world:custom-scene');
  assert.equal(scene.surface_binding.context_id, 'custom-context');
  assert.equal(scene.revision, 1);
  assert.equal(scene.surface_binding.campaign_id, 0);
  assert.doesNotThrow(() => new MapScene(scene));

  assert.throws(
    () => loadScene({ world: worldPayload(), contextId: '   ' }),
    /WorldSurfaceAdapter: world_map_projection_context_missing/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload({ world_id: '  ' }) }),
    /WorldSurfaceAdapter: world_map_projection_context_missing/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), sceneId: 'invalid scene id' }),
    /WorldSurfaceAdapter: scene_id "invalid scene id" must match/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), revision: -1 }),
    /WorldSurfaceAdapter: settings.revision must be >= 0/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), revision: 2.5 }),
    /WorldSurfaceAdapter: settings.revision must be an integer/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), campaignId: -2 }),
    /WorldSurfaceAdapter: settings.campaignId must be >= 0/,
  );

  const clamped = loadScene({ world: worldPayload({ campaign_id: -5 }) });
  assert.equal(clamped.surface_binding.campaign_id, 0);
});

test('hex size and viewport settings are applied and validated', () => {
  const scene = loadScene({
    world: worldPayload(),
    hexSize: 48,
    viewportWidth: 320,
    viewportHeight: 240,
  });
  assert.equal(scene.coordinate_system.hex_size, 48);
  assert.deepEqual(scene.camera.viewport_size, { width: 320, height: 240 });
  assert.deepEqual(scene.bounds, {
    min_x: 20 - 48 * 0.0001,
    min_y: 10 - 48 * 0.0001,
    max_x: 21 + 48 * 0.0001,
    max_y: 11 + 48 * 0.0001,
  });

  assert.throws(
    () => loadScene({ world: worldPayload(), hexSize: 0.001 }),
    /WorldSurfaceAdapter: settings.hexSize must be >= 0.01/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), viewportWidth: 0 }),
    /WorldSurfaceAdapter: settings.viewportWidth must be a positive number/,
  );
  assert.throws(
    () => loadScene({ world: worldPayload(), h3CellCenter: 'nope' }),
    /WorldSurfaceAdapter: settings.h3CellCenter must be a function/,
  );
});

test('mount, teardown, and loadScene enforce lifecycle guards', () => {
  const adapter = new WorldSurfaceAdapter();
  assert.throws(
    () => adapter.loadScene(),
    /WorldSurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.teardown(),
    /WorldSurfaceAdapter: teardown\(\) called while not mounted/,
  );
  assert.throws(
    () => adapter.mount(null, { world: {} }),
    /WorldSurfaceAdapter: mount\(host, settings\) requires a host/,
  );
  assert.throws(
    () => adapter.mount({}, null),
    /WorldSurfaceAdapter: mount\(host, settings\) requires settings to be an object/,
  );
  assert.throws(
    () => adapter.mount({}, { world: null }),
    /WorldSurfaceAdapter: mount\(host, settings\) requires settings.world to be an object/,
  );

  adapter.mount(hostElement(), { world: [] });
  assert.equal(adapter.loadScene().scene_id, 'world:world');
  assert.throws(
    () => adapter.mount(hostElement(), { world: {} }),
    /WorldSurfaceAdapter: mount\(host, settings\) called while already mounted/,
  );
  adapter.teardown();
  assert.throws(
    () => adapter.loadScene(),
    /WorldSurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
  adapter.mount(hostElement(), { world: { world_id: 'again' } });
  assert.equal(adapter.loadScene().scene_id, 'world:again');
});

test('dispatchIntent always rejects with optional intent type context', () => {
  const adapter = mountedAdapter({ world: worldPayload() });
  assert.throws(
    () => adapter.dispatchIntent(),
    /WorldSurfaceAdapter: dispatchIntent\(intent\) is not supported for the world surface$/,
  );
  assert.throws(
    () => adapter.dispatchIntent({ type: 'pan', payload: {} }),
    /WorldSurfaceAdapter: dispatchIntent\(intent\) is not supported for the world surface \(intent "pan"\)$/,
  );
  assert.throws(
    () => adapter.dispatchIntent({ type: 42 }),
    /WorldSurfaceAdapter: dispatchIntent\(intent\) is not supported for the world surface$/,
  );
});

test('long district ids are truncated to the placement id limit', () => {
  const longId = `district-${'x'.repeat(260)}`;
  const scene = loadScene({
    world: worldPayload({
      resolutions: {},
      districts: [{ dungeon_id: longId, name: 'Long', latitude: 1, longitude: 1 }],
    }),
  });

  assert.equal(scene.placements.length, 1);
  assert.equal(scene.placements[0].placement_id.length, 200);
  assert.ok(scene.placements[0].placement_id.startsWith('marker:district:district-'));
  assert.doesNotThrow(() => new MapScene(scene));
});

test('default constants match the contract', () => {
  assert.equal(WORLD_SURFACE_PROFILE, 'world_map');
  assert.equal(WORLD_DEFAULT_HEX_SIZE, 32);
  assert.deepEqual(WORLD_DEFAULT_VIEWPORT, { width: 800, height: 600 });
});
