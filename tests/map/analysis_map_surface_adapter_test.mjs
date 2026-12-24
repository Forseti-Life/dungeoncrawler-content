/**
 * Contract tests for js/v2/map/AnalysisMapSurfaceAdapter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  ANALYSIS_DEFAULT_HEX_SIZE,
  AnalysisMapSurfaceAdapter,
} from '../../js/v2/map/AnalysisMapSurfaceAdapter.js';
import { MapScene } from '../../js/v2/map/MapScene.js';
import { MapController } from '../../js/v2/map/MapController.js';
import { MapAssetClient } from '../../js/v2/map/MapAssetClient.js';
import { availableAsset } from './fixtures.mjs';

function hostElement(width = 800, height = 600) {
  return { getBoundingClientRect: () => ({ width, height }) };
}

function analysisRoom(overrides = {}) {
  return {
    room_id: 'analysis_test-dungeon_room-1',
    name: 'Test Dungeon (Dungeon Analysis Map)',
    subtitle: 'H3 11 • 2 rooms',
    hexes: [
      {
        q: 0,
        r: 0,
        hex_id: 'test-dungeon:room-1:11:0:0',
        terrain_type: 'Grass',
        is_visible: true,
        objects: [
          { category: 'hazard', label: 'Lava vent' },
          { category: 'item', label: 'Relic' },
          {
            category: 'npc',
            label: 'Goblin scout',
            passable: true,
            blocks_movement: false,
          },
          {
            category: 'obstacle',
            label: 'Blocking obstacle',
            passable: false,
            blocks_movement: true,
          },
          { category: 'exit', label: 'Exit' },
          { category: 'feature', label: 'Feature' },
        ],
      },
      {
        q: 1,
        r: 0,
        hex_id: 'test-dungeon:room-1:11:1:0',
        terrain_type: 'unknown',
        is_visible: false,
        objects: [],
      },
    ],
    ...overrides,
  };
}

function mountSettings(overrides = {}) {
  return {
    canvasRoom: analysisRoom(),
    dungeonId: 'test-dungeon',
    ...overrides,
  };
}

function mountedAdapter(settings = mountSettings()) {
  const adapter = new AnalysisMapSurfaceAdapter();
  adapter.mount(hostElement(), settings);
  return adapter;
}

test('AnalysisMapSurfaceAdapter builds a valid flat-top gameplay_map scene', () => {
  const adapter = mountedAdapter();
  const raw = adapter.loadScene();
  const scene = new MapScene(raw);

  assert.equal(scene.profile, 'gameplay_map');
  assert.equal(scene.sceneId, 'analysis_test-dungeon_analysis_test-dungeon_room-1');
  assert.equal(scene.surfaceBinding.context_id, 'analysis_test-dungeon_room-1');
  assert.equal(scene.surfaceBinding.campaign_id, 0);
  assert.equal(scene.coordinateSystem.orientation, 'flat_top');
  assert.equal(scene.coordinateSystem.hex_size, ANALYSIS_DEFAULT_HEX_SIZE);
  assert.equal(scene.capabilities.edit, false);
  assert.equal(scene.capabilities.source_art, false);
  assert.equal(scene.capabilities.tokens, true);
  assert.equal(scene.capabilities.overlays, true);
  assert.equal(scene.cells.length, 2);
  assert.equal(scene.placements.length, 6);
  assert.equal(scene.assets.length, 6);
  assert.equal(scene.camera.fit_mode, 'fit_bounds');
  assert.deepEqual(scene.camera.viewport_size, { width: 800, height: 600 });
  assert.equal(scene.camera.rotation_degrees, 0);
  assert.deepEqual(scene.bounds && Object.keys(scene.bounds).sort(), [
    'max_x', 'max_y', 'min_x', 'min_y',
  ]);
});

test('AnalysisMapSurfaceAdapter lowercases terrain types and maps objects', () => {
  const adapter = mountedAdapter();
  const scene = adapter.loadScene();
  const first = scene.cells[0];
  const second = scene.cells[1];
  assert.equal(first.terrain_type, 'grass');
  assert.equal(first.terrain_asset_key, 'terrain:grass');
  assert.equal(second.terrain_type, 'unknown');
  assert.equal(second.terrain_asset_key, 'terrain:unknown');
  assert.equal(first.visible, true);
  assert.equal(second.visible, false);

  const byKind = new Map(scene.placements.map((placement) => [placement.placement_id, placement]));
  const hazard = byKind.get('object_cell_0_0_0_hazard');
  assert.equal(hazard.kind, 'object');
  assert.equal(hazard.object_ref, 'hazard:cell_0_0_0_hazard');
  assert.equal(hazard.asset_key, 'object:hazard:cell_0_0_0_hazard');
  assert.equal(hazard.layer_id, 'objects');
  assert.equal(hazard.interactive, true);
  assert.deepEqual(hazard.hit_area, {
    shape: 'circle',
    width: ANALYSIS_DEFAULT_HEX_SIZE,
    height: ANALYSIS_DEFAULT_HEX_SIZE,
  });

  const npc = byKind.get('token_cell_0_0_2_npc');
  assert.equal(npc.kind, 'token');
  assert.equal(npc.object_ref, 'actor:cell_0_0_2_npc');
  assert.equal(npc.asset_key, 'token:actor:cell_0_0_2_npc');
  assert.equal(npc.layer_id, 'tokens');

  const exitMarker = byKind.get('marker_cell_0_0_4_exit');
  assert.equal(exitMarker.kind, 'marker');
  assert.equal(exitMarker.object_ref, null);
  assert.equal(exitMarker.asset_key, null);
  assert.equal(exitMarker.layer_id, 'overlays');
  assert.equal(exitMarker.label, 'Exit');
  assert.equal(exitMarker.interactive, false);
  assert.equal(exitMarker.hit_area, null);
  assert.equal(exitMarker.visible, true);

  const assets = new Map(scene.assets.map((asset) => [asset.asset_key, asset]));
  assert.equal(assets.get('terrain:grass').kind, 'terrain');
  assert.equal(assets.get('terrain:grass').status, 'missing');
  assert.equal(assets.get('terrain:grass').missing_reason, 'unset');
  assert.equal(assets.get('object:hazard:cell_0_0_0_hazard').kind, 'object');
  assert.equal(assets.get('token:actor:cell_0_0_2_npc').kind, 'token');
  assert.equal(assets.has('object:exit:cell_0_0_4_exit'), false);
});

test('AnalysisMapSurfaceAdapter handles empty rooms and explicit settings', () => {
  const adapter = mountedAdapter({
    sceneId: 'custom_scene',
    contextId: 'custom-context',
    campaignId: 42,
    revision: 7,
    viewportWidth: 640,
    viewportHeight: 480,
    canvasRoom: analysisRoom({ hexes: [] }),
  });
  const scene = new MapScene(adapter.loadScene());
  assert.equal(scene.sceneId, 'custom_scene');
  assert.equal(scene.surfaceBinding.context_id, 'custom-context');
  assert.equal(scene.surfaceBinding.campaign_id, 42);
  assert.equal(scene.revision, 7);
  assert.equal(scene.bounds, null);
  assert.equal(scene.camera.fit_mode, 'manual');
  assert.equal(scene.camera.zoom, 1);
  assert.deepEqual(scene.camera.viewport_size, { width: 640, height: 480 });
});

test('AnalysisMapSurfaceAdapter rejects invalid settings and inputs loudly', () => {
  const adapter = new AnalysisMapSurfaceAdapter();
  assert.throws(
    () => adapter.loadScene(),
    /AnalysisMapSurfaceAdapter: loadScene\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.teardown(),
    /AnalysisMapSurfaceAdapter: teardown\(\) requires mount\(host, settings\) first/,
  );
  assert.throws(
    () => adapter.mount(null, mountSettings()),
    /AnalysisMapSurfaceAdapter: mount\(host, settings\) requires a host/,
  );
  assert.throws(
    () => adapter.mount(hostElement(), {}),
    /AnalysisMapSurfaceAdapter: mount\(host, settings\) requires settings\.canvasRoom to be an object/,
  );
  assert.throws(
    () => adapter.mount(hostElement(), { canvasRoom: { room_id: 'r', hexes: 'nope' } }),
    /requires settings\.canvasRoom with a hexes array/,
  );

  const invalidTerrain = mountedAdapter(mountSettings({
    canvasRoom: analysisRoom({
      hexes: [{ q: 0, r: 0, terrain_type: 'bad terrain!', objects: [] }],
    }),
  }));
  assert.throws(
    () => invalidTerrain.loadScene(),
    /hexes\[0\]\.terrain_type "bad terrain!" must be 1-64 characters/,
  );

  const unknownCategory = mountedAdapter(mountSettings({
    canvasRoom: analysisRoom({
      hexes: [{ q: 0, r: 0, terrain_type: 'grass', objects: [{ category: 'portal', label: 'X' }] }],
    }),
  }));
  assert.throws(
    () => unknownCategory.loadScene(),
    /objects\[0\]\.category "portal" is not in the analysis synthetic object vocabulary/,
  );

  const blankMarker = mountedAdapter(mountSettings({
    canvasRoom: analysisRoom({
      hexes: [{ q: 0, r: 0, terrain_type: 'grass', objects: [{ category: 'feature', label: '  ' }] }],
    }),
  }));
  assert.throws(
    () => blankMarker.loadScene(),
    /objects\[0\]\.label must be a non-empty string for "feature" marker objects/,
  );

  const duplicate = mountedAdapter(mountSettings({
    canvasRoom: analysisRoom({
      hexes: [
        { q: 1, r: 2, terrain_type: 'grass', objects: [] },
        { q: 1, r: 2, terrain_type: 'snow', objects: [] },
      ],
    }),
  }));
  assert.throws(
    () => duplicate.loadScene(),
    /hexes\[1\] duplicates cell "axial:1,2"/,
  );

  const active = mountedAdapter();
  assert.throws(
    () => active.dispatchIntent({ type: 'paint' }),
    /AnalysisMapSurfaceAdapter: dispatchIntent\(intent\) is not supported for the read-only analysis surface \(intent "paint"\)/,
  );
  assert.throws(
    () => active.mount(hostElement(), mountSettings()),
    /AnalysisMapSurfaceAdapter: mount\(host, settings\) called while already mounted/,
  );
  active.teardown();
  assert.throws(
    () => active.teardown(),
    /AnalysisMapSurfaceAdapter: teardown\(\) requires mount\(host, settings\) first/,
  );
});

test('AnalysisMapSurfaceAdapter works through MapController refreshAssets', async () => {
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
  const adapter = new AnalysisMapSurfaceAdapter();
  const controller = new MapController(adapter, {
    assetContext: 'dungeon',
    assetClient,
  });
  await controller.init(host, mountSettings({
    viewportWidth: 900,
    viewportHeight: 500,
  }));

  const result = await controller.refreshAssets();
  assert.equal(result.query.context, 'dungeon');
  assert.deepEqual(result.query.terrain_types, ['grass', 'unknown']);
  assert.deepEqual(result.query.object_refs, [
    'actor:cell_0_0_2_npc',
    'hazard:cell_0_0_0_hazard',
    'item:cell_0_0_1_item',
    'obstacle:cell_0_0_3_obstacle',
  ]);
  assert.equal(result.unmatchedKeys.length, 0);
  assert.match(requested[0], /terrain_types=grass%2Cunknown/);
  const textureMap = controller.getTextureStore().getTextureMap();
  assert.equal(textureMap.get('grass'), '/files/terrain-grass.webp');
  assert.equal(textureMap.get('unknown'), '/files/terrain-unknown.webp');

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
