/**
 * Contract tests for js/v2/map/MapController.js and
 * js/v2/map/MapSurfaceAdapter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { MapController } from '../../js/v2/map/MapController.js';
import { MapSurfaceAdapter } from '../../js/v2/map/MapSurfaceAdapter.js';
import { MapAssetClient } from '../../js/v2/map/MapAssetClient.js';
// Cache-busted URL yields a distinct class identity, mirroring shell imports.
import { MapAssetClient as VersionedMapAssetClient } from '../../js/v2/map/MapAssetClient.js?v=identity-test';
import { availableAsset, makeResponse, makeScene, missingAsset } from './fixtures.mjs';

class FakeAdapter extends MapSurfaceAdapter {
  constructor(rawScene = makeScene(), options = {}) {
    super();
    this.rawScene = rawScene;
    this.options = options;
    this.calls = [];
  }

  async mount(host, settings) {
    this.calls.push(['mount', host, settings]);
    if (this.options.mountError) {
      throw this.options.mountError;
    }
  }

  async loadScene() {
    this.calls.push(['loadScene']);
    if (this.options.loadError) {
      throw this.options.loadError;
    }
    return this.rawScene;
  }

  async dispatchIntent(intent) {
    this.calls.push(['dispatchIntent', intent]);
    return intent;
  }

  async teardown() {
    this.calls.push(['teardown']);
    if (this.options.teardownError) {
      throw this.options.teardownError;
    }
  }
}

class EmptyAdapter extends MapSurfaceAdapter {}

function hostElement(width = 640, height = 480) {
  return { getBoundingClientRect: () => ({ width, height }) };
}

function sceneWith(overrides = {}) {
  return makeScene(overrides);
}

function assetClientWith(handler) {
  return new MapAssetClient({ fetchImpl: handler });
}

test('MapSurfaceAdapter enforces abstract base and explicit overrides', () => {
  assert.throws(
    () => new MapSurfaceAdapter(),
    /MapSurfaceAdapter: abstract base class cannot be instantiated directly; extend MapSurfaceAdapter/,
  );
  const adapter = new EmptyAdapter();
  assert.throws(
    () => adapter.mount({}, {}),
    /EmptyAdapter: mount\(host, settings\) is not implemented; subclasses must override the lifecycle method explicitly/,
  );
  assert.throws(
    () => adapter.loadScene(),
    /EmptyAdapter: loadScene\(\) is not implemented; subclasses must override the lifecycle method explicitly/,
  );
  assert.throws(
    () => adapter.dispatchIntent({}),
    /EmptyAdapter: dispatchIntent\(intent\) is not implemented; subclasses must override the lifecycle method explicitly/,
  );
  assert.throws(
    () => adapter.teardown(),
    /EmptyAdapter: teardown\(\) is not implemented; subclasses must override the lifecycle method explicitly/,
  );
});

test('MapController constructor validates dependencies and options', async () => {
  const adapter = new FakeAdapter();
  assert.throws(
    () => new MapController({}),
    /MapController: adapter must be an instance of MapSurfaceAdapter/,
  );
  assert.throws(
    () => new MapController(adapter, null),
    /MapController: constructor options must be an object/,
  );
  assert.throws(
    () => new MapController(adapter, { assetClient: {} }),
    /MapController: options\.assetClient must be a MapAssetClient instance/,
  );
  assert.throws(
    () => new MapController(adapter, { textureStore: {} }),
    /MapController: options\.textureStore must be a TerrainTextureStore instance/,
  );
  assert.throws(
    () => new MapController(adapter, { assetContext: 'bogus' }),
    /options\.assetContext "bogus" must be one of room, dungeon, district, world/,
  );
  assert.throws(
    () => new MapController(adapter, {
      assetContext: 'room',
      resolveAssetContext: () => 'room',
    }),
    /options\.assetContext and options\.resolveAssetContext cannot both be set/,
  );
  assert.throws(
    () => new MapController(adapter, { resolveAssetContext: 'room' }),
    /options\.resolveAssetContext must be a function/,
  );
  assert.throws(
    () => new MapController(adapter, { sourceMap: '' }),
    /options\.sourceMap must be a non-empty string when provided/,
  );
  assert.throws(
    () => new MapController(adapter, {
      sourceMap: 'keep',
      resolveSourceMap: () => null,
    }),
    /options\.sourceMap and options\.resolveSourceMap cannot both be set/,
  );
  assert.throws(
    () => new MapController(adapter, { resolveTerrainTypes: [] }),
    /options\.resolveTerrainTypes must be a function/,
  );
  assert.throws(
    () => new MapController(adapter, { resolveObjectRefs: [] }),
    /options\.resolveObjectRefs must be a function/,
  );
  assert.throws(
    () => new MapController(adapter, { getViewportSize: 5 }),
    /options\.getViewportSize must be a function/,
  );
  assert.throws(
    () => new MapController(adapter, { h3ToAxial: 5 }),
    /options\.h3ToAxial must be a function/,
  );
  assert.throws(
    () => new MapController(adapter, { axialToH3: 5 }),
    /options\.axialToH3 must be a function/,
  );
  assert.throws(
    () => new MapController(adapter, { wheelSensitivity: 0 }),
    /options\.wheelSensitivity must be a finite number > 0/,
  );

  const controller = new MapController(adapter);
  assert.equal(controller.state, 'idle');
  assert.equal(controller.getAdapter(), adapter);
  assert.throws(
    () => controller.getStore(),
    /MapController: getStore\(\) requires init\(\) first/,
  );
  assert.throws(
    () => controller.getScene(),
    /MapController: getScene\(\) requires init\(\) first/,
  );
  await assert.rejects(
    () => controller.refreshAssets(),
    /MapController: refreshAssets\(\) requires init\(\) first/,
  );
  assert.throws(
    () => controller.applyTerrainTextures({}),
    /MapController: applyTerrainTextures\(\) requires init\(\) first/,
  );
  await assert.rejects(
    () => controller.dispose(),
    /MapController: dispose\(\) requires init\(\) first/,
  );
});

test('MapController accepts cache-busted MapAssetClient module instances', async () => {
  const requests = [];
  const client = new VersionedMapAssetClient({
    fetchImpl: async (url) => {
      requests.push(String(url));
      return makeResponse({ body: { assets: [] } });
    },
  });
  assert.equal(client instanceof MapAssetClient, false);

  const controller = new MapController(new FakeAdapter(), {
    assetClient: client,
    assetContext: 'room',
  });
  await controller.init(hostElement(300, 200));
  const result = await controller.refreshAssets();
  assert.equal(requests.length, 1);
  assert.equal(result.query.context, 'room');
  assert.equal(controller.getAssetClient(), client);
  await controller.dispose();
});

test('MapController owns an optional scene canvas and disposes it', async () => {
  const calls = [];
  const canvas = {
    app: { screen: { width: 300, height: 200 } },
    init() { calls.push('init'); },
    setScene({ scene }) { calls.push(['setScene', scene.sceneId]); },
    setViewport(camera, size) { calls.push(['setViewport', camera.zoom, size]); },
    setWorldPosition() {},
    setWorldScale() {},
    setWorldRotation() {},
    destroy() { calls.push('destroy'); },
  };
  const bus = { on() { return () => {}; }, emit() {} };
  const controller = new MapController(new FakeAdapter(), {
    assetContext: 'room',
    canvasBus: bus,
    canvasOptions: { hexSize: 24 },
    canvasFactory(host, receivedBus, options) {
      calls.push(['factory', host, receivedBus, options]);
      return canvas;
    },
  });
  const host = hostElement(300, 200);
  await controller.init(host, { mode: 'view' });
  assert.equal(controller.getCanvas(), canvas);
  assert.deepEqual(calls[0], ['factory', host, bus, { hexSize: 24 }]);
  assert.deepEqual(calls[1], ['setScene', 'scene:test-1']);
  await controller.dispose();
  assert.equal(calls.at(-1), 'destroy');
});

test('init mounts adapter, loads scene, wires modules, and rolls back failures', async () => {
  const adapter = new FakeAdapter();
  const controller = new MapController(adapter, { assetContext: 'room' });
  const host = hostElement(300, 200);
  await assert.rejects(
    () => controller.init(null),
    /MapController: init\(host, settings\) requires a host/,
  );
  await assert.rejects(
    () => controller.init(host, null),
    /MapController: init\(host, settings\) settings must be an object/,
  );

  const scene = await controller.init(host, { mode: 'view' });
  assert.equal(controller.state, 'initialized');
  assert.equal(scene.sceneId, 'scene:test-1');
  assert.equal(adapter.calls[0][0], 'mount');
  assert.equal(adapter.calls[0][1], host);
  assert.deepEqual(adapter.calls[0][2], { mode: 'view' });
  assert.equal(adapter.calls[1][0], 'loadScene');
  assert.equal(controller.getScene(), scene);
  assert.equal(controller.getStore().scene, scene);
  assert.deepEqual(controller.getViewport().getViewportSize(), { width: 300, height: 200 });
  assert.equal(controller.getGeometry().axialCellKey(0, 0), 'axial:0,0');
  assert.equal(controller.getInteraction().store, controller.getStore());

  const textureState = controller.getTextureStore().getState('grass');
  assert.equal(textureState.status, 'available');
  assert.equal(textureState.url, '/files/terrain-grass.webp');

  await assert.rejects(
    () => controller.init(host),
    /MapController: init\(\) called more than once/,
  );

  const mountFailure = new Error('mount exploded');
  const failedAdapter = new FakeAdapter(makeScene(), { mountError: mountFailure });
  const failedController = new MapController(failedAdapter, { assetContext: 'room' });
  await assert.rejects(() => failedController.init(host), /mount exploded/);
  assert.equal(failedController.state, 'idle');
  assert.equal(failedAdapter.calls.some(([name]) => name === 'teardown'), false);

  const badAdapter = new FakeAdapter({ invalid: true });
  const badController = new MapController(badAdapter, { assetContext: 'room' });
  await assert.rejects(() => badController.init(host), /MapScene:/);
  assert.equal(badController.state, 'idle');
  assert.equal(badAdapter.calls.some(([name]) => name === 'teardown'), true);

  const loadFailure = new Error('load exploded');
  const loadAdapter = new FakeAdapter(makeScene(), { loadError: loadFailure });
  const loadController = new MapController(loadAdapter, { assetContext: 'room' });
  await assert.rejects(() => loadController.init(host), /load exploded/);
  assert.equal(loadAdapter.calls.some(([name]) => name === 'teardown'), true);

  await controller.dispose();
  assert.equal(controller.state, 'disposed');
  assert.equal(adapter.calls.at(-1)[0], 'teardown');
  await assert.rejects(
    () => controller.init(host),
    /MapController: init\(\) called after dispose\(\)/,
  );
  await assert.rejects(
    () => controller.dispose(),
    /MapController: dispose\(\) called more than once/,
  );
});

test('dispose wraps adapter teardown failures after marking controller disposed', async () => {
  const adapter = new FakeAdapter(makeScene(), {
    teardownError: new Error('socket closed'),
  });
  const controller = new MapController(adapter, { assetContext: 'room' });
  await controller.init(hostElement());
  await assert.rejects(
    () => controller.dispose(),
    /MapController: adapter teardown failed: socket closed/,
  );
  assert.equal(controller.state, 'disposed');
  assert.throws(
    () => controller.getStore(),
    /MapController: getStore\(\) called after dispose\(\)/,
  );
});

test('refreshAssets builds query, applies known records, and reports unmatched keys', async () => {
  let capturedUrl = null;
  const updatedGrass = availableAsset('terrain:grass', 'terrain', {
    url: '/files/updated-grass.webp',
  });
  const unknown = availableAsset('object:statue', 'object');
  const client = assetClientWith(async (url) => {
    capturedUrl = url;
    return makeResponse({
      ok: true,
      status: 200,
      statusText: 'OK',
      body: { assets: [updatedGrass, unknown] },
    });
  });
  const adapter = new FakeAdapter(sceneWith());
  const controller = new MapController(adapter, {
    assetClient: client,
    assetContext: 'district',
    sourceMap: 'keep-1',
  });
  await controller.init(hostElement());

  const beforeRevision = controller.getStore().revision;
  const result = await controller.refreshAssets();
  assert.match(capturedUrl, /\/api\/map\/assets\?/);
  assert.match(capturedUrl, /context=district/);
  assert.match(capturedUrl, /terrain_types=grass/);
  assert.match(capturedUrl, /object_refs=rock/);
  assert.match(capturedUrl, /source_map=keep-1/);
  assert.deepEqual(result.query, {
    context: 'district',
    terrain_types: ['grass'],
    object_refs: ['rock'],
    source_map: 'keep-1',
  });
  assert.deepEqual(result.appliedKeys, ['terrain:grass']);
  assert.deepEqual(result.unmatchedKeys, ['object:statue']);
  assert.equal(result.revision, beforeRevision + 1);
  assert.equal(controller.getStore().scene.getAsset('terrain:grass').url, '/files/updated-grass.webp');
  assert.equal(
    controller.getTextureStore().getState('grass').url,
    '/files/updated-grass.webp',
  );

  await assert.rejects(
    () => controller.refreshAssets('nope'),
    /MapController: refreshAssets requestOptions must be an object/,
  );
});

test('refreshAssets rejects missing/invalid context and unbound terrain types', async () => {
  const gameplayAdapter = new FakeAdapter(sceneWith());
  const gameplay = new MapController(gameplayAdapter);
  await gameplay.init(hostElement());
  await assert.rejects(
    () => gameplay.refreshAssets(),
    /MapController: refreshAssets\(\) requires options\.assetContext or options\.resolveAssetContext for profile "gameplay_map"/,
  );

  const invalidContext = new MapController(new FakeAdapter(sceneWith()), {
    resolveAssetContext: () => 'moon',
  });
  await invalidContext.init(hostElement());
  await assert.rejects(
    () => invalidContext.refreshAssets(),
    /MapController: resolved asset context "moon" must be one of room, dungeon, district, world/,
  );

  const unbound = new MapController(new FakeAdapter(sceneWith()), {
    assetContext: 'room',
    resolveTerrainTypes: () => ['lava'],
  });
  await unbound.init(hostElement());
  await assert.rejects(
    () => unbound.refreshAssets(),
    /MapController: terrain type "lava" is not bound to any cell or terrain asset in the current scene/,
  );

  const badResolver = new MapController(new FakeAdapter(sceneWith()), {
    assetContext: 'room',
    resolveTerrainTypes: () => ['grass', ''],
  });
  await badResolver.init(hostElement());
  await assert.rejects(
    () => badResolver.refreshAssets(),
    /MapController: resolveTerrainTypes\(scene\) result\[1\] must be a non-empty string/,
  );

  const dynamic = new MapController(new FakeAdapter(sceneWith()), {
    resolveAssetContext: () => 'room',
    resolveTerrainTypes: () => ['grass'],
    resolveObjectRefs: () => ['rock'],
    resolveSourceMap: () => 'dynamic-map',
    assetClient: assetClientWith(async () => makeResponse({
      ok: true,
      status: 200,
      statusText: 'OK',
      body: { assets: [] },
    })),
  });
  await dynamic.init(hostElement());
  const result = await dynamic.refreshAssets();
  assert.equal(result.query.context, 'room');
  assert.equal(result.query.source_map, 'dynamic-map');
  assert.deepEqual(result.appliedKeys, []);
  const state = dynamic.getTextureStore().getState('grass');
  assert.equal(state.status, 'missing');
  assert.equal(state.missing_reason, 'load_failed');
  assert.equal(
    state.detail,
    'asset catalog response did not resolve this terrain asset',
  );
});

test('refreshAssets marks terrain load failures on HTTP errors and duplicates', async () => {
  const httpClient = assetClientWith(async () => makeResponse({
    ok: false,
    status: 503,
    statusText: 'Service Unavailable',
    body: 'down',
  }));
  const httpController = new MapController(new FakeAdapter(sceneWith()), {
    assetClient: httpClient,
    assetContext: 'room',
  });
  await httpController.init(hostElement());
  await assert.rejects(
    () => httpController.refreshAssets(),
    /MapAssetClient: GET .* returned HTTP 503 Service Unavailable body: "down"/,
  );
  const httpState = httpController.getTextureStore().getState('grass');
  assert.equal(httpState.status, 'missing');
  assert.equal(httpState.missing_reason, 'load_failed');
  assert.match(httpState.detail, /asset refresh failed: MapAssetClient: GET/);

  const duplicate = availableAsset('terrain:grass', 'terrain');
  const dupClient = assetClientWith(async () => makeResponse({
    ok: true,
    status: 200,
    statusText: 'OK',
    body: { assets: [duplicate, duplicate] },
  }));
  const dupController = new MapController(new FakeAdapter(sceneWith()), {
    assetClient: dupClient,
    assetContext: 'room',
  });
  await dupController.init(hostElement());
  await assert.rejects(
    () => dupController.refreshAssets(),
    /MapController: asset catalog returned duplicate record for asset_key "terrain:grass"/,
  );
  const dupState = dupController.getTextureStore().getState('grass');
  assert.equal(dupState.status, 'missing');
  assert.equal(dupState.missing_reason, 'load_failed');
});

test('refreshAssets marks stale overlapping requests without mutating scene', async () => {
  const pending = [];
  let calls = 0;
  const client = assetClientWith((url, init) => new Promise((resolve) => {
    calls += 1;
    pending.push({ resolve, init });
  }));
  const controller = new MapController(new FakeAdapter(sceneWith()), {
    assetClient: client,
    assetContext: 'room',
  });
  await controller.init(hostElement());

  const first = controller.refreshAssets();
  const second = controller.refreshAssets();
  assert.equal(calls, 2);

  pending[1].resolve(makeResponse({
    ok: true,
    status: 200,
    statusText: 'OK',
    body: {
      assets: [availableAsset('terrain:grass', 'terrain', { url: '/files/second.webp' })],
    },
  }));
  const secondResult = await second;
  assert.equal(secondResult.stale, undefined);
  assert.deepEqual(secondResult.appliedKeys, ['terrain:grass']);

  pending[0].resolve(makeResponse({
    ok: true,
    status: 200,
    statusText: 'OK',
    body: {
      assets: [availableAsset('terrain:grass', 'terrain', { url: '/files/first.webp' })],
    },
  }));
  const firstResult = await first;
  assert.equal(firstResult.stale, true);
  assert.deepEqual(firstResult.appliedKeys, []);
  assert.equal(
    controller.getStore().scene.getAsset('terrain:grass').url,
    '/files/second.webp',
  );
});

test('applyTerrainTextures forwards available terrain textures to HexCanvas', async () => {
  const client = assetClientWith(async () => makeResponse({
    ok: true,
    status: 200,
    statusText: 'OK',
    body: {
      assets: [missingAsset('terrain:grass', 'terrain')],
    },
  }));
  const controller = new MapController(new FakeAdapter(sceneWith()), {
    assetClient: client,
    assetContext: 'room',
  });
  await controller.init(hostElement());

  let forwarded = null;
  const canvas = {
    setTerrainTextures(map) {
      forwarded = map;
      return 'applied';
    },
  };
  assert.equal(controller.applyTerrainTextures(canvas), 'applied');
  assert.ok(forwarded instanceof Map);
  assert.equal(forwarded.get('grass'), '/files/terrain-grass.webp');

  await controller.refreshAssets();
  assert.equal(controller.applyTerrainTextures(canvas), 'applied');
  assert.equal(forwarded.has('grass'), false);

  assert.throws(
    () => controller.applyTerrainTextures({}),
    /MapController: applyTerrainTextures requires a HexCanvas with setTerrainTextures\(\)/,
  );
});
