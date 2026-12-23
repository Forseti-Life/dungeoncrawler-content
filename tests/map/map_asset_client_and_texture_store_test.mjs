import test from 'node:test';
import assert from 'node:assert/strict';
import {
  ASSET_CONTEXTS,
  DEFAULT_ASSET_ENDPOINT,
  MapAssetClient,
} from '../../js/v2/map/MapAssetClient.js';
import {
  TERRAIN_STATUSES,
  TerrainTextureStore,
} from '../../js/v2/map/TerrainTextureStore.js';
import { availableAsset, makeResponse, missingAsset } from './fixtures.mjs';

function clientWith(handler, options = {}) {
  const calls = [];
  const client = new MapAssetClient({
    fetchImpl: async (url, init) => {
      calls.push({ url, init });
      return handler(url, init);
    },
    ...options,
  });
  return { client, calls };
}

test('asset client constructor validates options and defaults', () => {
  assert.throws(() => new MapAssetClient(null), /constructor options must be an object/);
  assert.throws(() => new MapAssetClient({ endpoint: '' }), /endpoint must be a non-empty string/);
  assert.throws(() => new MapAssetClient({ fetchImpl: 'x' }), /fetchImpl must be a function/);
  assert.throws(() => new MapAssetClient({ headers: [] }), /headers must be a plain object/);
  assert.throws(() => new MapAssetClient({ credentials: '' }), /credentials must be a non-empty string/);
  const client = new MapAssetClient();
  assert.equal(client.endpoint, DEFAULT_ASSET_ENDPOINT);
  assert.deepEqual([...ASSET_CONTEXTS], ['room', 'dungeon', 'district', 'world']);
});

test('asset client builds serialized URLs and validates query parameters', () => {
  const client = new MapAssetClient();
  assert.equal(
    client.buildUrl({ context: 'room', terrain_types: ['grass', 'stone'], object_refs: ['object:chair'], source_map: 'map-1' }),
    '/api/map/assets?context=room&terrain_types=grass%2Cstone&object_refs=object%3Achair&source_map=map-1',
  );
  assert.equal(client.buildUrl({ context: 'world' }), '/api/map/assets?context=world');
  const prefixed = new MapAssetClient({ endpoint: '/api/map/assets?debug=1' });
  assert.equal(prefixed.buildUrl({ context: 'world' }), '/api/map/assets?debug=1&context=world');
  assert.throws(() => client.buildUrl(null), /query must be an object/);
  assert.throws(() => client.buildUrl({ context: 'room', bogus: 1 }), /query\.bogus is not a supported parameter/);
  assert.throws(() => client.buildUrl({ context: 'galaxy' }), /query\.context "galaxy" must be one of room, dungeon, district, world/);
  assert.throws(() => client.buildUrl({ context: 'room', terrain_types: 'grass' }), /terrain_types must be an array of strings/);
  assert.throws(() => client.buildUrl({ context: 'room', terrain_types: [''] }), /terrain_types\[0\] must be a non-empty string/);
  assert.throws(() => client.buildUrl({ context: 'room', object_refs: [5] }), /object_refs\[0\] must be a non-empty string/);
  assert.throws(() => client.buildUrl({ context: 'room', source_map: '' }), /query\.source_map must be a non-empty string when provided/);
});

test('asset client issues GET requests with headers, credentials, and signal', async () => {
  const records = [availableAsset('terrain:grass', 'terrain')];
  const { client, calls } = clientWith(() => makeResponse({ body: { assets: records } }), {
    headers: { 'X-Custom': 'yes' },
    credentials: 'same-origin',
  });
  const signal = new AbortController().signal;
  const result = await client.fetchAssets({ context: 'room', terrain_types: ['grass'] }, { signal });
  assert.deepEqual(result, records);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, '/api/map/assets?context=room&terrain_types=grass');
  assert.equal(calls[0].init.method, 'GET');
  assert.equal(calls[0].init.credentials, 'same-origin');
  assert.equal(calls[0].init.signal, signal);
  assert.equal(calls[0].init.headers.Accept, 'application/json');
  assert.equal(calls[0].init.headers['X-Requested-With'], 'XMLHttpRequest');
  assert.equal(calls[0].init.headers['X-Custom'], 'yes');
  await assert.rejects(client.fetchAssets({ context: 'room' }, []), /requestOptions must be an object/);
});

test('asset client wraps network, HTTP, JSON, and shape failures', async () => {
  const noFetch = new MapAssetClient();
  const originalFetch = globalThis.fetch;
  globalThis.fetch = undefined;
  try {
    await assert.rejects(
      noFetch.fetchAssets({ context: 'room' }),
      /no fetch implementation available; provide options\.fetchImpl/,
    );
  } finally {
    globalThis.fetch = originalFetch;
  }

  const { client: networkClient } = clientWith(() => { throw new Error('boom'); });
  await assert.rejects(
    networkClient.fetchAssets({ context: 'room' }),
    /MapAssetClient: request to \/api\/map\/assets\?context=room failed: boom/,
  );

  const { client: invalidClient } = clientWith(() => null);
  await assert.rejects(
    invalidClient.fetchAssets({ context: 'room' }),
    /invalid response for \/api\/map\/assets\?context=room/,
  );

  const longBody = 'x'.repeat(600);
  const { client: longClient } = clientWith(() => ({
    ok: false, status: 500, statusText: 'Server Error', async text() { return longBody; },
  }));
  await assert.rejects(
    longClient.fetchAssets({ context: 'room' }),
    (error) => {
      const expected = `/api/map/assets?context=room`;
      assert.match(error.message, new RegExp(`GET ${expected.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')} returned HTTP 500 Server Error body: `));
      assert.ok(error.message.endsWith(`body: ${'x'.repeat(500)}...`));
      return true;
    },
  );

  const { client: shortClient } = clientWith(() => ({
    ok: false, status: 404, statusText: 'Not Found', async text() { return 'nope'; },
  }));
  await assert.rejects(shortClient.fetchAssets({ context: 'room' }), /HTTP 404 Not Found body: nope/);

  const { client: unreadableClient } = clientWith(() => ({
    ok: false, status: 502, statusText: 'Bad Gateway', async text() { throw new Error('gone'); },
  }));
  await assert.rejects(
    unreadableClient.fetchAssets({ context: 'room' }),
    /HTTP 502 Bad Gateway body: <unreadable response body: gone>/,
  );

  const { client: jsonClient } = clientWith(() => makeResponse({
    body: null,
  }));
  jsonClient._fetchImpl = async () => ({
    ok: true, status: 200, statusText: 'OK', async json() { throw new Error('bad'); },
  });
  await assert.rejects(
    jsonClient.fetchAssets({ context: 'room' }),
    /MapAssetClient: GET \/api\/map\/assets\?context=room returned invalid JSON: bad/,
  );

  const badShape = new MapAssetClient({ fetchImpl: async () => makeResponse({ body: { items: [] } }) });
  await assert.rejects(
    badShape.fetchAssets({ context: 'room' }),
    /response must be an array of asset records or an object with an "assets" array/,
  );

  const badRecord = new MapAssetClient({ fetchImpl: async () => makeResponse({ body: [availableAsset('terrain:grass', 'object')] }) });
  await assert.rejects(
    badRecord.fetchAssets({ context: 'room' }),
    /MapScene: response\.assets\[0\]\.asset_key must be prefixed with "object:"/,
  );
});

test('asset client accepts array payloads and terrain helper queries', async () => {
  const records = [missingAsset('terrain:bog', 'terrain')];
  const { client, calls } = clientWith(() => makeResponse({ body: records }));
  const result = await client.getTerrainAssets(['bog'], 'district');
  assert.deepEqual(result, records);
  assert.equal(calls[0].url, '/api/map/assets?context=district&terrain_types=bog');
});

function terrainScene(cells, assets) {
  return { cells, assets };
}

function cell(overrides) {
  return {
    cell_key: 'axial:0,0',
    terrain_type: 'grass',
    terrain_asset_key: 'terrain:grass',
    ...overrides,
  };
}

test('texture store starts empty and validates subscription', () => {
  const store = new TerrainTextureStore();
  assert.deepEqual([...TERRAIN_STATUSES], ['available', 'missing', 'loading']);
  assert.equal(store.getStates().size, 0);
  assert.deepEqual(store.getMissingStates(), []);
  assert.throws(() => store.subscribe('nope'), /listener must be a function/);
  assert.throws(() => store.getTextureUrl('grass'), /unknown terrain type "grass"/);
});

test('texture store syncFromScene derives available, missing, unset, and unsupported states', () => {
  const store = new TerrainTextureStore();
  const events = [];
  const unsubscribe = store.subscribe((event) => events.push(event));
  store.syncFromScene(terrainScene(
    [
      cell({ terrain_type: 'grass', terrain_asset_key: 'terrain:grass' }),
      cell({ cell_key: 'axial:1,0', terrain_type: 'bog', terrain_asset_key: 'terrain:bog' }),
      cell({ cell_key: 'axial:2,0', terrain_type: 'sand', terrain_asset_key: 'terrain:sand' }),
      cell({ cell_key: 'axial:3,0', terrain_type: 'web', terrain_asset_key: 'terrain:web' }),
    ],
    [
      availableAsset('terrain:grass', 'terrain'),
      missingAsset('terrain:bog', 'terrain', 'file_missing'),
      availableAsset('terrain:web', 'terrain', { status: 'not_applicable', url: null, missing_reason: null, hash: null, width: null, height: null, mime_type: null }),
    ],
  ));
  assert.equal(store.getState('grass').status, 'available');
  assert.equal(store.getState('grass').url, '/files/terrain-grass.webp');
  assert.equal(store.getState('bog').status, 'missing');
  assert.equal(store.getState('bog').missing_reason, 'file_missing');
  assert.equal(store.getState('bog').asset_status, 'missing');
  assert.match(store.getState('bog').detail, /file_missing/);
  assert.equal(store.getState('sand').missing_reason, 'unset');
  assert.match(store.getState('sand').detail, /no asset record for terrain asset_key "terrain:sand"/);
  assert.equal(store.getState('web').status, 'missing');
  assert.equal(store.getState('web').missing_reason, 'unsupported_type');
  assert.equal(store.getState('web').asset_status, 'not_applicable');
  assert.equal(store.getTextureUrl('grass'), '/files/terrain-grass.webp');
  assert.equal(store.getTextureUrl('bog'), null);
  assert.deepEqual(store.getTextureMap(), new Map([['grass', '/files/terrain-grass.webp']]));
  assert.equal(store.getMissingStates().length, 3);
  assert.equal(events.length, 4);
  assert.ok(events.every((event) => event.type === 'terrain:state' && event.previous === null));

  events.length = 0;
  store.syncFromScene(terrainScene(
    [
      cell({ terrain_type: 'grass', terrain_asset_key: 'terrain:grass' }),
      cell({ cell_key: 'axial:1,0', terrain_type: 'bog', terrain_asset_key: 'terrain:bog' }),
      cell({ cell_key: 'axial:2,0', terrain_type: 'sand', terrain_asset_key: 'terrain:sand' }),
      cell({ cell_key: 'axial:3,0', terrain_type: 'web', terrain_asset_key: 'terrain:web' }),
    ],
    [
      availableAsset('terrain:grass', 'terrain'),
      missingAsset('terrain:bog', 'terrain', 'file_missing'),
      availableAsset('terrain:web', 'terrain', { status: 'not_applicable', url: null, missing_reason: null, hash: null, width: null, height: null, mime_type: null }),
    ],
  ));
  assert.equal(events.length, 0);
  unsubscribe();
});

test('texture store rejects malformed terrain cells and conflicting bindings', () => {
  const store = new TerrainTextureStore();
  assert.throws(() => store.syncFromScene(null), /syncFromScene requires a MapScene or scene object with cells and assets arrays/);
  assert.throws(
    () => store.syncFromScene(terrainScene([cell({ terrain_type: null, terrain_asset_key: 'terrain:grass' })], [])),
    /scene\.cells\[0\] has terrain_asset_key without terrain_type/,
  );
  assert.throws(
    () => store.syncFromScene(terrainScene([cell({ terrain_asset_key: null })], [])),
    /terrain "grass" is missing terrain_asset_key/,
  );
  assert.throws(
    () => store.syncFromScene(terrainScene([
      cell({ terrain_type: 'grass', terrain_asset_key: 'terrain:grass' }),
      cell({ cell_key: 'axial:1,0', terrain_type: 'grass', terrain_asset_key: 'terrain:grass-2' }),
    ], [])),
    /terrain type "grass" is bound to conflicting asset keys "terrain:grass" and "terrain:grass-2"/,
  );
  assert.throws(
    () => store.syncFromScene(terrainScene([
      cell({ terrain_type: 'grass', terrain_asset_key: 'object:rock' }),
    ], [availableAsset('object:rock', 'object')])),
    /references asset "object:rock" of kind "object", expected "terrain"/,
  );
  assert.doesNotThrow(() => store.syncFromScene(terrainScene([
    cell({ terrain_type: null, terrain_asset_key: null }),
  ], [])));
});

test('texture store emits removals, retains loading, updates assets, and tracks failures', () => {
  const store = new TerrainTextureStore();
  const events = [];
  store.subscribe((event) => events.push(event));
  store.syncFromScene(terrainScene([
    cell({ terrain_type: 'grass', terrain_asset_key: 'terrain:grass' }),
    cell({ cell_key: 'axial:1,0', terrain_type: 'mud', terrain_asset_key: 'terrain:mud' }),
  ], [
    availableAsset('terrain:grass', 'terrain'),
    availableAsset('terrain:mud', 'terrain'),
  ]));

  events.length = 0;
  store.beginLoading(['grass']);
  assert.equal(store.getState('grass').status, 'loading');
  assert.equal(store.getState('grass').asset_key, 'terrain:grass');
  assert.equal(store.getState('grass').detail, 'reloading from /files/terrain-grass.webp');
  assert.equal(events.length, 1);
  assert.equal(events[0].previous.status, 'available');
  assert.throws(() => store.beginLoading('lava'), /cannot mark unknown terrain type "lava" as loading/);

  events.length = 0;
  store.syncFromScene(terrainScene([
    cell({ terrain_type: 'grass', terrain_asset_key: 'terrain:grass' }),
    cell({ cell_key: 'axial:1,0', terrain_type: 'mud', terrain_asset_key: 'terrain:mud' }),
  ], [
    availableAsset('terrain:grass', 'terrain'),
    availableAsset('terrain:mud', 'terrain'),
  ]));
  assert.equal(store.getState('grass').status, 'loading');
  assert.equal(events.length, 0);

  store.reportLoadFailure('grass', 'load_failed', 'texture request failed with HTTP 404');
  assert.equal(store.getState('grass').status, 'missing');
  assert.equal(store.getState('grass').missing_reason, 'load_failed');
  assert.equal(store.getState('grass').detail, 'texture request failed with HTTP 404');
  assert.throws(() => store.reportLoadFailure('grass', 'unset'), /must be one of/);
  assert.throws(() => store.reportLoadFailure('grass', 'bogus'), /must be one of/);
  assert.throws(() => store.reportLoadFailure('lava'), /cannot record failure for unknown terrain type "lava"/);

  const updated = availableAsset('terrain:mud', 'terrain', { url: '/files/new-mud.webp' });
  store.updateAsset(updated);
  assert.equal(store.getState('mud').url, '/files/new-mud.webp');
  store.updateAsset(availableAsset('terrain:unknown', 'terrain'));
  assert.throws(() => store.updateAsset({}), /updateAsset requires an asset record with asset_key/);

  events.length = 0;
  store.syncFromScene(terrainScene([
    cell({ terrain_type: 'grass', terrain_asset_key: 'terrain:grass' }),
  ], [availableAsset('terrain:grass', 'terrain')]));
  assert.equal(store.getState('mud'), undefined);
  assert.equal(events.filter((event) => event.type === 'terrain:removed').length, 1);
});
