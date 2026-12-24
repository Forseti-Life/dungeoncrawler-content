/**
 * Contract tests for js/v2/map/RoomSurfaceAdapter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  ROOM_DEFAULT_HEX_SIZE,
  ROOM_SURFACE_PROFILE,
  RoomSurfaceAdapter,
} from '../../js/v2/map/RoomSurfaceAdapter.js';
import { MapScene } from '../../js/v2/map/MapScene.js';
import { MapController } from '../../js/v2/map/MapController.js';
import { MapAssetClient } from '../../js/v2/map/MapAssetClient.js';
import { availableAsset } from './fixtures.mjs';

function hostElement(width = 800, height = 600) {
  return { getBoundingClientRect: () => ({ width, height }) };
}

function roomPayload(overrides = {}) {
  return {
    room_id: 'room-1',
    name: 'Grassy Room',
    hexes: [
      { q: 0, r: 0, terrain_type: 'Grass', is_visible: true },
      { q: 1, r: 0, terrain_type: '', is_visible: true },
      { q: 2, r: 0, terrain_type: 'Snow', is_visible: false },
    ],
    placements: [
      {
        instance_id: 'inst-item-1',
        definition_ref: { family: 'item', definition_id: 'torch' },
        anchor_hex: { q: 0, r: 0 },
        facing: 1,
        label: 'Torch',
      },
      {
        instance_id: 'inst-obstacle 2',
        definition_ref: { family: 'obstacle', definition_id: 'boulder' },
        anchor_hex: { q: 1, r: 0 },
        facing: 5,
      },
      {
        instance_id: 'inst-actor-1',
        definition_ref: { family: 'actor', definition_id: 'goblin-scout' },
        anchor_hex: { q: 0, r: 0 },
        facing: 0,
        label: 'Goblin',
      },
    ],
    entry_ports: [
      { port_id: 'entry-1', hex: { q: 0, r: 0 }, edge: 0, label: 'Entry 1' },
      { port_id: 'entry-2', hex: { q: 1, r: 0 }, edge: 0, label: '  ' },
    ],
    exit_ports: [
      { port_id: 'exit-1', hex: { q: 2, r: 0 }, edge: 0, label: 'Stairs Down' },
    ],
    ...overrides,
  };
}

function mountSettings(overrides = {}) {
  return {
    canvasRoom: roomPayload(),
    ...overrides,
  };
}

function mountedAdapter(settings = mountSettings()) {
  const adapter = new RoomSurfaceAdapter();
  adapter.mount(hostElement(), settings);
  return adapter;
}

test('RoomSurfaceAdapter builds a valid flat-top room_editor scene', () => {
  const adapter = mountedAdapter();
  const raw = adapter.loadScene();
  const scene = new MapScene(raw);

  assert.equal(ROOM_SURFACE_PROFILE, 'room_editor');
  assert.equal(scene.profile, 'room_editor');
  assert.equal(scene.sceneId, 'room_editor:room-1');
  assert.equal(scene.surfaceBinding.surface, 'room_editor');
  assert.equal(scene.surfaceBinding.context_id, 'room-1');
  assert.equal(scene.surfaceBinding.campaign_id, 0);
  assert.equal(scene.revision, 1);
  assert.equal(scene.coordinateSystem.orientation, 'flat_top');
  assert.equal(scene.coordinateSystem.hex_size, ROOM_DEFAULT_HEX_SIZE);
  assert.equal(scene.capabilities.edit, true);
  assert.equal(scene.capabilities.tokens, false);
  assert.equal(scene.capabilities.source_art, false);
  assert.equal(scene.capabilities.fog_of_war, false);
  assert.equal(scene.layers.find((layer) => layer.id === 'tokens').visible, false);
  assert.equal(scene.camera.fit_mode, 'fit_bounds');
  assert.deepEqual(scene.camera.viewport_size, { width: 800, height: 600 });
  assert.equal(scene.camera.rotation_degrees, 0);
  assert.deepEqual(scene.bounds && Object.keys(scene.bounds).sort(), [
    'max_x', 'max_y', 'min_x', 'min_y',
  ]);
});

test('RoomSurfaceAdapter maps terrain, skips actors, and emits object and marker placements', () => {
  const adapter = mountedAdapter();
  const scene = new MapScene(adapter.loadScene());

  const cells = new Map(scene.cells.map((cell) => [cell.cell_key, cell]));
  assert.equal(cells.get('axial:0,0').terrain_type, 'grass');
  assert.equal(cells.get('axial:0,0').terrain_asset_key, 'terrain:grass');
  assert.equal(cells.get('axial:0,0').visible, true);
  assert.equal(cells.get('axial:1,0').terrain_type, null);
  assert.equal(cells.get('axial:1,0').terrain_asset_key, null);
  assert.equal(cells.get('axial:2,0').terrain_type, 'snow');
  assert.equal(cells.get('axial:2,0').visible, false);

  const placements = new Map(scene.placements.map((placement) => [placement.placement_id, placement]));
  assert.equal(placements.has('object:inst-actor-1'), false);
  assert.equal(scene.placements.length, 5);

  const item = placements.get('object:inst-item-1');
  assert.equal(item.kind, 'object');
  assert.equal(item.object_ref, 'item:torch');
  assert.equal(item.asset_key, 'object:item:torch');
  assert.equal(item.layer_id, 'objects');
  assert.equal(item.cell_key, 'axial:0,0');
  assert.equal(item.rotation_degrees, 60);
  assert.equal(item.label, 'Torch');
  assert.equal(item.interactive, true);
  assert.deepEqual(item.hit_area, {
    shape: 'circle',
    width: ROOM_DEFAULT_HEX_SIZE,
    height: ROOM_DEFAULT_HEX_SIZE,
  });

  const obstacle = placements.get('object:inst-obstacle-2');
  assert.equal(obstacle.rotation_degrees, 300);
  assert.equal(obstacle.label, null);

  const entryOne = placements.get('marker_entry:entry-1');
  assert.equal(entryOne.kind, 'marker');
  assert.equal(entryOne.layer_id, 'overlays');
  assert.equal(entryOne.object_ref, null);
  assert.equal(entryOne.asset_key, null);
  assert.equal(entryOne.cell_key, 'axial:0,0');
  assert.equal(entryOne.label, 'Entry 1');
  assert.equal(entryOne.interactive, false);
  assert.equal(entryOne.hit_area, null);
  assert.equal(entryOne.visible, true);

  const entryTwo = placements.get('marker_entry:entry-2');
  assert.equal(entryTwo.label, 'Entry port entry-2');

  const exit = placements.get('marker_exit:exit-1');
  assert.equal(exit.label, 'Stairs Down');
  assert.equal(exit.cell_key, 'axial:2,0');

  const assets = new Map(scene.assets.map((asset) => [asset.asset_key, asset]));
  assert.deepEqual(Array.from(assets.keys()), [
    'object:item:torch',
    'object:obstacle:boulder',
    'terrain:grass',
    'terrain:snow',
  ]);
  assert.equal(assets.get('terrain:grass').kind, 'terrain');
  assert.equal(assets.get('terrain:grass').status, 'missing');
  assert.equal(assets.get('terrain:grass').missing_reason, 'unset');
  assert.equal(assets.get('terrain:grass').variant, 'original');
  assert.equal(assets.get('terrain:grass').source, 'room_scene_seed');
  assert.equal(assets.has('token:actor:goblin-scout'), false);
});

test('RoomSurfaceAdapter handles empty rooms and explicit settings', () => {
  const adapter = mountedAdapter({
    sceneId: 'custom_room_scene',
    contextId: 'custom-context',
    campaignId: 42,
    revision: 7,
    viewportWidth: 640,
    viewportHeight: 480,
    canvasRoom: roomPayload({ hexes: [], placements: [], entry_ports: [], exit_ports: [] }),
  });
  const scene = new MapScene(adapter.loadScene());
  assert.equal(scene.sceneId, 'custom_room_scene');
  assert.equal(scene.surfaceBinding.context_id, 'custom-context');
  assert.equal(scene.surfaceBinding.campaign_id, 42);
  assert.equal(scene.revision, 7);
  assert.equal(scene.bounds, null);
  assert.equal(scene.camera.fit_mode, 'manual');
  assert.equal(scene.camera.zoom, 1);
  assert.deepEqual(scene.camera.viewport_size, { width: 640, height: 480 });
});

test('RoomSurfaceAdapter rejects invalid settings and inputs loudly', () => {
  const adapter = new RoomSurfaceAdapter();
  assert.throws(
    () => adapter.loadScene(),
    /RoomSurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.teardown(),
    /RoomSurfaceAdapter: teardown\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.mount(null, mountSettings()),
    /RoomSurfaceAdapter: mount\(host, settings\) requires a host/,
  );
  assert.throws(
    () => adapter.mount(hostElement(), {}),
    /RoomSurfaceAdapter: mount\(host, settings\) requires settings\.canvasRoom to be an object/,
  );
  assert.throws(
    () => adapter.mount(hostElement(), { canvasRoom: { room_id: 'room-1', hexes: 'nope' } }),
    /requires settings\.canvasRoom with a hexes array/,
  );

  const invalidTerrain = mountedAdapter(mountSettings({
    canvasRoom: roomPayload({
      hexes: [{ q: 0, r: 0, terrain_type: 'bad terrain!', is_visible: true }],
      placements: [],
    }),
  }));
  assert.throws(
    () => invalidTerrain.loadScene(),
    /hexes\[0\]\.terrain_type "bad terrain!" must be 1-64 characters/,
  );

  const duplicate = mountedAdapter(mountSettings({
    canvasRoom: roomPayload({
      hexes: [
        { q: 1, r: 2, terrain_type: 'grass', is_visible: true },
        { q: 1, r: 2, terrain_type: 'snow', is_visible: true },
      ],
      placements: [],
    }),
  }));
  assert.throws(
    () => duplicate.loadScene(),
    /hexes\[1\] duplicates cell "axial:1,2"/,
  );

  const unsupportedFamily = mountedAdapter(mountSettings({
    canvasRoom: roomPayload({
      placements: [{
        instance_id: 'inst-1',
        definition_ref: { family: 'feature', definition_id: 'altar' },
        anchor_hex: { q: 0, r: 0 },
      }],
    }),
  }));
  assert.throws(
    () => unsupportedFamily.loadScene(),
    /placements\[0\]\.definition_ref\.family "feature" is not supported/,
  );

  const unknownAnchor = mountedAdapter(mountSettings({
    canvasRoom: roomPayload({
      placements: [{
        instance_id: 'inst-1',
        definition_ref: { family: 'item', definition_id: 'torch' },
        anchor_hex: { q: 99, r: 99 },
      }],
    }),
  }));
  assert.throws(
    () => unknownAnchor.loadScene(),
    /placements\[0\]\.anchor_hex references unknown cell "axial:99,99"/,
  );

  const invalidDefinition = mountedAdapter(mountSettings({
    canvasRoom: roomPayload({
      placements: [{
        instance_id: 'inst-1',
        definition_ref: { family: 'item', definition_id: 'bad id!' },
        anchor_hex: { q: 0, r: 0 },
      }],
    }),
  }));
  assert.throws(
    () => invalidDefinition.loadScene(),
    /placements\[0\]\.definition_ref\.definition_id "bad id!" must be 1-191 characters/,
  );

  const orphanPort = mountedAdapter(mountSettings({
    canvasRoom: roomPayload({
      exit_ports: [{ port_id: 'exit-9', hex: { q: 50, r: 50 }, edge: 0, label: 'Nowhere' }],
    }),
  }));
  assert.throws(
    () => orphanPort.loadScene(),
    /exit_ports\[0\]\.hex references unknown cell "axial:50,50"/,
  );

  const active = mountedAdapter();
  assert.throws(
    () => active.dispatchIntent({ type: 'paint' }),
    /RoomSurfaceAdapter: dispatchIntent\(intent\) is not supported for the room editor surface \(intent "paint"\)/,
  );
  assert.throws(
    () => active.mount(hostElement(), mountSettings()),
    /RoomSurfaceAdapter: mount\(host, settings\) called while already mounted/,
  );
  active.teardown();
  assert.throws(
    () => active.teardown(),
    /RoomSurfaceAdapter: teardown\(\) requires mount\(host, settings\) first/,
  );
});

test('RoomSurfaceAdapter works through MapController refreshAssets', async () => {
  const host = hostElement(900, 500);
  const requested = [];
  const assetClient = new MapAssetClient({
    fetchImpl: async (url) => {
      requested.push(url);
      const parsed = new URL(url, 'http://localhost');
      const terrainTypes = (parsed.searchParams.get('terrain_types') || '').split(',').filter(Boolean);
      const objectRefs = (parsed.searchParams.get('object_refs') || '').split(',').filter(Boolean);
      const assets = [
        ...terrainTypes.map((terrain) => availableAsset(`terrain:${terrain}`, 'terrain', { variant: 'original' })),
        ...objectRefs.map((ref) => {
          const [targetType, objectId] = ref.split(':');
          return availableAsset(`object:${targetType}:${objectId}`, 'object', { variant: 'original' });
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
  const adapter = new RoomSurfaceAdapter();
  const controller = new MapController(adapter, { assetClient });
  await controller.init(host, mountSettings({
    viewportWidth: 900,
    viewportHeight: 500,
  }));

  const result = await controller.refreshAssets();
  assert.equal(result.query.context, 'room');
  assert.deepEqual(result.query.terrain_types, ['grass', 'snow']);
  assert.deepEqual(result.query.object_refs, [
    'item:torch',
    'obstacle:boulder',
  ]);
  assert.equal(result.unmatchedKeys.length, 0);
  assert.match(requested[0], /terrain_types=grass%2Csnow/);
  const textureMap = controller.getTextureStore().getTextureMap();
  assert.equal(textureMap.get('grass'), '/files/terrain-grass.webp');
  assert.equal(textureMap.get('snow'), '/files/terrain-snow.webp');

  const forwarded = [];
  const hexCanvas = {
    setTerrainTextures(textures) {
      forwarded.push(textures);
      return 'applied';
    },
  };
  assert.equal(controller.applyTerrainTextures(hexCanvas), 'applied');
  assert.equal(forwarded[0].get('grass'), '/files/terrain-grass.webp');

  await controller.dispose();
  assert.equal(controller.state, 'disposed');
});
