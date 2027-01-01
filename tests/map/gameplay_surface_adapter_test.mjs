/**
 * Contract tests for js/v2/map/GameplaySurfaceAdapter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  GAMEPLAY_DEFAULT_HEX_SIZE,
  GAMEPLAY_SURFACE_PROFILE,
  GameplaySurfaceAdapter,
} from '../../js/v2/map/GameplaySurfaceAdapter.js';
import { MapScene } from '../../js/v2/map/MapScene.js';
import { MapController } from '../../js/v2/map/MapController.js';
import { MapAssetClient } from '../../js/v2/map/MapAssetClient.js';
import { availableAsset } from './fixtures.mjs';

const H3_A = '8928308280fffff';
const H3_B = '8928308283fffff';

function hostElement(width = 800, height = 600) {
  return { getBoundingClientRect: () => ({ width, height }) };
}

function axialPayload(overrides = {}) {
  return {
    map_meta: {
      campaign_id: 4,
      map_id: 'level-1',
      active_room_id: 'room-1',
    },
    topology: {
      rooms: [{
        room_id: 'room-1',
        source_map: { url: 'public://map/room-1.png' },
        hexes: [{
          q: 0,
          r: 0,
          terrain_type: 'Grass',
          is_visible: true,
          objects: [
            { object_id: 'hero-1', category: 'actor' },
            { object_id: 'rope', category: 'item' },
          ],
        }],
      }],
    },
    ...overrides,
  };
}

function mountSettings(overrides = {}) {
  return {
    visualState: axialPayload(),
    ...overrides,
  };
}

function mountedAdapter(settings = mountSettings()) {
  const adapter = new GameplaySurfaceAdapter();
  adapter.mount(hostElement(), settings);
  return adapter;
}

test('GameplaySurfaceAdapter builds a valid flat-top gameplay_map axial scene', () => {
  const adapter = mountedAdapter();
  const raw = adapter.loadScene();
  const scene = new MapScene(raw);

  assert.equal(GAMEPLAY_SURFACE_PROFILE, 'gameplay_map');
  assert.equal(scene.profile, 'gameplay_map');
  assert.equal(scene.sceneId, 'gameplay:room-1');
  assert.equal(scene.surfaceBinding.surface, 'gameplay_map');
  assert.equal(scene.surfaceBinding.context_id, 'room-1');
  assert.equal(scene.surfaceBinding.campaign_id, 4);
  assert.equal(scene.revision, 1);
  assert.equal(scene.coordinateSystem.domain, 'axial');
  assert.equal(scene.coordinateSystem.orientation, 'flat_top');
  assert.equal(scene.coordinateSystem.hex_size, GAMEPLAY_DEFAULT_HEX_SIZE);
  assert.equal(scene.capabilities.edit, false);
  assert.equal(scene.capabilities.source_art, true);
  assert.equal(scene.capabilities.tokens, true);
  assert.equal(scene.capabilities.fog_of_war, true);
  assert.equal(scene.capabilities.labels, true);
  assert.equal(scene.capabilities.overlays, true);
  assert.equal(scene.camera.fit_mode, 'fit_bounds');
  assert.deepEqual(scene.camera.viewport_size, { width: 800, height: 600 });
  assert.equal(scene.camera.rotation_degrees, 0);
  assert.deepEqual(Object.keys(scene.bounds).sort(), ['max_x', 'max_y', 'min_x', 'min_y']);

  const sourceArt = scene.layers.find((layer) => layer.id === 'source_art');
  assert.equal(sourceArt.asset_key, 'source_map:room:room-1');
  assert.equal(sourceArt.visible, true);

  assert.equal(scene.cells.length, 1);
  assert.equal(scene.cells[0].cell_key, 'axial:0,0');
  assert.equal(scene.cells[0].terrain_type, 'grass');
  assert.equal(scene.cells[0].terrain_asset_key, 'terrain:grass');
  assert.equal(scene.cells[0].visible, true);

  const placements = new Map(scene.placements.map((placement) => [placement.placement_id, placement]));
  const token = placements.get('token:room-1:0:0:hero-1');
  assert.equal(token.kind, 'token');
  assert.equal(token.object_ref, 'actor:hero-1');
  assert.equal(token.asset_key, 'token:actor:hero-1');
  assert.equal(token.layer_id, 'tokens');
  assert.equal(token.cell_key, 'axial:0,0');
  assert.equal(token.interactive, false);
  assert.equal(token.hit_area, null);

  const item = placements.get('object:room-1:0:1:rope');
  assert.equal(item.kind, 'object');
  assert.equal(item.object_ref, 'item:rope');
  assert.equal(item.asset_key, 'object:item:rope');
  assert.equal(item.layer_id, 'objects');

  const assetKeys = scene.assets.map((asset) => asset.asset_key);
  assert.deepEqual(assetKeys, [
    'object:item:rope',
    'source_map:room:room-1',
    'terrain:grass',
    'token:actor:hero-1',
  ]);
  const sourceAsset = scene.assets.find((asset) => asset.asset_key === 'source_map:room:room-1');
  assert.equal(sourceAsset.variant, 'establishing');
  assert.equal(sourceAsset.status, 'missing');
  assert.equal(sourceAsset.missing_reason, 'unset');
});

test('GameplaySurfaceAdapter hides undiscovered cells in inactive rooms', () => {
  const adapter = mountedAdapter({
    visualState: {
      map_meta: { map_id: 'level-1', active_room_id: 'room-1' },
      topology: {
        rooms: [
          {
            room_id: 'room-1',
            hexes: [{ q: 0, r: 0, terrain_type: 'grass', is_visible: true }],
          },
          {
            room_id: 'room-2',
            hexes: [
              { q: 5, r: 0, terrain_type: 'snow', is_discovered: true },
              { q: 6, r: 0, is_visible: true },
            ],
          },
        ],
      },
    },
  });
  const scene = new MapScene(adapter.loadScene());
  const cells = new Map(scene.cells.map((cell) => [cell.cell_key, cell]));

  assert.equal(cells.get('axial:0,0').visible, true);
  assert.equal(cells.get('axial:0,0').terrain_type, 'grass');
  assert.equal(cells.get('axial:5,0').visible, true);
  assert.equal(cells.get('axial:5,0').terrain_type, 'snow');
  assert.equal(cells.get('axial:6,0').visible, false);
  assert.equal(cells.get('axial:6,0').terrain_type, null);
  assert.equal(scene.capabilities.source_art, false);
  const sourceArt = scene.layers.find((layer) => layer.id === 'source_art');
  assert.equal(sourceArt.asset_key, null);
  assert.equal(sourceArt.visible, false);
});

test('GameplaySurfaceAdapter renders the viewed layer without changing the active room', () => {
  const adapter = mountedAdapter({
    visualState: {
      map_meta: {
        map_id: 'level-0',
        active_room_id: 'room-0',
        h3_scope: { viewed_room_id: 'room--1' },
      },
      topology: {
        rooms: [
          {
            room_id: 'room-0',
            hexes: [{ q: 0, r: 0, terrain_type: 'grass', is_visible: true }],
          },
          {
            room_id: 'room--1',
            hexes: [{ q: 10, r: 0, terrain_type: 'rough_stone', is_visible: true }],
          },
        ],
      },
    },
  });
  const scene = new MapScene(adapter.loadScene());
  const cells = new Map(scene.cells.map((cell) => [cell.cell_key, cell]));

  assert.equal(cells.has('axial:0,0'), false);
  assert.equal(cells.get('axial:10,0').terrain_type, 'rough_stone');
  assert.match(scene.sceneId, /room--1/);
});

test('GameplaySurfaceAdapter builds an h3 district scene and skips invalid hexes', () => {
  const adapter = mountedAdapter({
    visualState: {
      map_meta: { campaign_id: 2, district_id: 'district-1' },
      topology: {
        hexes: [
          { h3_index_res14: H3_A.toUpperCase(), terrain_type: 'grass', is_visible: false },
          { h3_index_res14: 'not-an-h3' },
          { h3_index_res14: H3_A, terrain_type: 'snow' },
          { h3_index_res14: H3_B, terrain_type: 'snow' },
        ],
      },
    },
  });
  const scene = new MapScene(adapter.loadScene());

  assert.equal(scene.sceneId, 'gameplay:district:district-1');
  assert.equal(scene.coordinateSystem.domain, 'h3');
  assert.equal(scene.coordinateSystem.orientation, 'flat_top');
  assert.equal(scene.surfaceBinding.campaign_id, 2);
  assert.equal(scene.capabilities.source_art, false);
  assert.equal(scene.layers.find((layer) => layer.id === 'source_art').visible, false);
  assert.equal(scene.bounds, null);
  assert.equal(scene.camera.fit_mode, 'manual');
  assert.equal(scene.camera.center.x, 0);
  assert.equal(scene.camera.center.y, 0);
  assert.equal(scene.camera.zoom, 1);

  assert.equal(scene.cells.length, 2);
  const cells = new Map(scene.cells.map((cell) => [cell.cell_key, cell]));
  const first = cells.get(`h3:${H3_A}`);
  assert.equal(first.terrain_type, 'grass');
  assert.equal(first.terrain_asset_key, 'terrain:grass');
  assert.equal(first.visible, false);
  assert.equal(cells.get(`h3:${H3_B}`).terrain_type, 'snow');
  assert.deepEqual(
    scene.assets.map((asset) => asset.asset_key),
    ['terrain:grass', 'terrain:snow'],
  );
});

test('GameplaySurfaceAdapter disambiguates duplicate placement ids', () => {
  const adapter = mountedAdapter({
    visualState: {
      map_meta: { active_room_id: 'room-1' },
      topology: {
        rooms: [
          {
            room_id: 'room-1',
            hexes: [{ q: 0, r: 0, terrain_type: 'grass', objects: [{ object_id: 'rope', category: 'item' }] }],
          },
          {
            room_id: 'room-1',
            hexes: [{ q: 0, r: 0, terrain_type: 'grass', objects: [{ object_id: 'rope', category: 'item' }] }],
          },
        ],
      },
    },
  });
  const scene = new MapScene(adapter.loadScene());
  assert.equal(scene.placements.length, 2);
  const ids = scene.placements.map((placement) => placement.placement_id);
  assert.equal(ids[0], 'object:room-1:0:0:rope');
  assert.ok(ids[1].endsWith('-2'), `expected duplicate placement id to end with -2, got ${ids[1]}`);
});

test('GameplaySurfaceAdapter normalizes blank labels and supports settings overrides', () => {
  const adapter = mountedAdapter(mountSettings({
    visualState: axialPayload({
      map_meta: { campaign_id: 4, map_id: 'level-1', active_room_id: 'room-1' },
    }),
    sceneId: 'gameplay:custom',
    hexSize: 40,
    revision: 3,
    viewportWidth: 1000,
    viewportHeight: 500,
  }));
  const scene = new MapScene(adapter.loadScene());

  assert.equal(scene.sceneId, 'gameplay:custom');
  assert.equal(scene.revision, 3);
  assert.equal(scene.coordinateSystem.hex_size, 40);
  assert.deepEqual(scene.camera.viewport_size, { width: 1000, height: 500 });

  const blankLabel = mountedAdapter({
    visualState: {
      map_meta: { active_room_id: 'room-1' },
      topology: {
        rooms: [{
          room_id: 'room-1',
          hexes: [{
            q: 0,
            r: 0,
            objects: [{ object_id: 'rope', category: 'item', label: '   ' }],
          }],
        }],
      },
    },
  });
  const blankScene = new MapScene(blankLabel.loadScene());
  assert.equal(blankScene.placements[0].label, null);
});

test('GameplaySurfaceAdapter validates settings, lifecycle, and bounds', () => {
  assert.throws(
    () => new GameplaySurfaceAdapter().loadScene(),
    /GameplaySurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => new GameplaySurfaceAdapter().mount(null, mountSettings()),
    /GameplaySurfaceAdapter: mount\(host, settings\) requires a host/,
  );
  assert.throws(
    () => new GameplaySurfaceAdapter().mount(hostElement(), { visualState: 'nope' }),
    /GameplaySurfaceAdapter: mount\(host, settings\) requires settings\.visualState to be an object/,
  );
  assert.throws(
    () => new GameplaySurfaceAdapter().teardown(),
    /GameplaySurfaceAdapter: teardown\(\) called while not mounted/,
  );

  const active = mountedAdapter();
  assert.throws(
    () => active.mount(hostElement(), mountSettings()),
    /GameplaySurfaceAdapter: mount\(host, settings\) called while already mounted/,
  );
  assert.throws(
    () => active.dispatchIntent({ type: 'move' }),
    /GameplaySurfaceAdapter: dispatchIntent\(intent\) is not supported for the gameplay surface \(intent "move"\)/,
  );
  assert.throws(
    () => active.dispatchIntent({}),
    /GameplaySurfaceAdapter: dispatchIntent\(intent\) is not supported for the gameplay surface$/,
  );
  active.teardown();
  assert.throws(
    () => active.teardown(),
    /GameplaySurfaceAdapter: teardown\(\) called while not mounted/,
  );

  const badBounds = mountedAdapter({
    visualState: {
      map_meta: { district_id: 'district-1' },
      topology: { hexes: [{ h3_index_res14: H3_A, terrain_type: 'grass' }] },
    },
    bounds: { min_x: 10, min_y: 0, max_x: 1, max_y: 1 },
  });
  assert.throws(
    () => badBounds.loadScene(),
    /GameplaySurfaceAdapter: settings\.bounds requires min_x <= max_x and min_y <= max_y/,
  );
});

test('GameplaySurfaceAdapter works through MapController with an explicit assetContext', async () => {
  const host = hostElement(1024, 768);
  const requested = [];
  const assetClient = new MapAssetClient({
    fetchImpl: async (url) => {
      requested.push(url);
      const parsed = new URL(url, 'http://localhost');
      const terrainTypes = (parsed.searchParams.get('terrain_types') || '').split(',').filter(Boolean);
      const objectRefs = (parsed.searchParams.get('object_refs') || '').split(',').filter(Boolean);
      const assets = [
        ...terrainTypes.map((terrain) => availableAsset(`terrain:${terrain}`, 'terrain', { variant: 'original' })),
        availableAsset('source_map:room:room-1', 'source_map', { variant: 'establishing' }),
        ...objectRefs.map((ref) => {
          const [targetType, objectId] = ref.split(':');
          const kind = targetType === 'actor' ? 'token' : 'object';
          return availableAsset(`${kind}:${targetType}:${objectId}`, kind, { variant: 'original' });
        }),
      ];
      return {
        ok: true,
        status: 200,
        statusText: 'OK',
        async json() { return { assets }; },
        async text() { return JSON.stringify({ assets }); },
      };
    },
  });
  const adapter = new GameplaySurfaceAdapter();
  const controller = new MapController(adapter, { assetClient, assetContext: 'dungeon' });
  await controller.init(host, mountSettings({
    viewportWidth: 1024,
    viewportHeight: 768,
  }));

  const result = await controller.refreshAssets();
  assert.equal(result.query.context, 'dungeon');
  assert.deepEqual(result.query.terrain_types, ['grass']);
  assert.deepEqual(result.query.object_refs, ['actor:hero-1', 'item:rope']);
  assert.equal(result.unmatchedKeys.length, 0);
  assert.match(requested[0], /terrain_types=grass/);

  const textureMap = controller.getTextureStore().getTextureMap();
  assert.equal(textureMap.get('grass'), '/files/terrain-grass.webp');

  const applied = result.scene.assets.find((asset) => asset.asset_key === 'token:actor:hero-1');
  assert.equal(applied.status, 'available');
  assert.equal(applied.url, '/files/token-actor:hero-1.webp');
  const sourceApplied = result.scene.assets.find((asset) => asset.asset_key === 'source_map:room:room-1');
  assert.equal(sourceApplied.status, 'available');

  await controller.dispose();
  assert.equal(controller.state, 'disposed');
});
