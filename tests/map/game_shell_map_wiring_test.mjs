/**
 * Wiring tests for GameShell terrain texture sync through shared map services.
 */
import test from 'node:test';
import assert from 'node:assert/strict';

// Minimal browser globals used by GameShell at call time.
globalThis.window = globalThis.window || {
  addEventListener() {},
  removeEventListener() {},
  dispatchEvent() {},
  clearTimeout() {},
};
globalThis.document = globalThis.document || {
  getElementById() { return null; },
  querySelector() { return null; },
  removeEventListener() {},
  createElement() {
    return {
      classList: { toggle() {}, add() {} },
      dataset: {},
      style: {},
      setAttribute() {},
      querySelectorAll() { return []; },
    };
  },
};
globalThis.CustomEvent = globalThis.CustomEvent || class CustomEvent {
  constructor(type, init) { this.type = type; this.detail = init && init.detail; }
};

const STAMP = '20261225-gameplay-map-v2-1';
const { GameShell } = await import(`../../js/v2/GameShell.js?v=${STAMP}`);
const { MapController } = await import(`../../js/v2/map/MapController.js?v=${STAMP}`);
const { MapAssetClient } = await import(`../../js/v2/map/MapAssetClient.js?v=${STAMP}`);
const { availableAsset, missingAsset } = await import('./fixtures.mjs');

const H3_A = '8928308280fffff';
const H3_B = '8928308283fffff';

function axialPayload({ terrainTypes = ['Grass', 'Snow'] } = {}) {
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
        hexes: [
          {
            q: 0,
            r: 0,
            terrain_type: terrainTypes[0],
            is_visible: true,
            objects: [
              { object_id: 'hero-1', category: 'actor' },
              { object_id: 'rope', category: 'item' },
            ],
          },
          {
            q: 1,
            r: 0,
            terrain_type: terrainTypes[1],
            is_visible: false,
            objects: [],
          },
        ],
      }],
    },
  };
}

function districtPayload() {
  return {
    map_meta: {
      campaign_id: 4,
      district_id: 'district-1',
    },
    topology: {
      hexes: [
        { h3_index_res14: H3_A, terrain_type: 'Grass', is_visible: true },
        { h3_index_res14: H3_B, terrain_type: 'Snow', is_visible: false },
      ],
    },
  };
}

function makeResponse(body) {
  return {
    ok: true,
    status: 200,
    statusText: 'OK',
    async json() { return body; },
    async text() { return JSON.stringify(body); },
  };
}

function makeShell({ handler, visualState = axialPayload(), hexSize = 30 } = {}) {
  const requests = [];
  const textures = [];
  const client = new MapAssetClient({
    fetchImpl: async (url) => {
      requests.push(String(url));
      const body = await handler(String(url));
      return makeResponse(body);
    },
  });
  const host = { clientWidth: 640, clientHeight: 480 };
  const shell = Object.create(GameShell.prototype);
  shell.container = {
    querySelector: (selector) => (selector === '[data-hexmap-canvas]' ? host : null),
  };
  shell.canvas = {
    app: {
      config: { hexSize },
      container: null,
      setTerrainTextures: (map) => {
        textures.push(map);
        return Promise.resolve();
      },
      destroy() {},
    },
    input: { destroy() {} },
    fog: { destroy() {} },
    tokens: { destroy() {} },
  };
  shell.mapVisualState = visualState;
  shell.launchContext = { campaign_id: 4 };
  shell.mapController = null;
  shell._mapAssetClient = client;
  shell._gameplayMapSyncSerial = 0;
  shell._lastGameplayMapSyncKey = '';
  return { shell, requests, textures, host };
}

function defaultAssetsResponse() {
  return {
    assets: [
      availableAsset('terrain:grass', 'terrain', { variant: 'original', url: '/files/grass.webp' }),
      { ...missingAsset('terrain:snow', 'terrain', 'unset'), variant: 'original' },
      availableAsset('source_map:room:room-1', 'source_map', { variant: 'establishing' }),
      availableAsset('token:actor:hero-1', 'token', { variant: 'original' }),
      availableAsset('object:item:rope', 'object', { variant: 'original' }),
    ],
  };
}

test('GameShell loads room terrain textures through MapController', async () => {
  const { shell, requests, textures } = makeShell({
    handler: async () => defaultAssetsResponse(),
  });

  await shell._syncGameplayMapScene();

  assert.ok(shell.mapController instanceof MapController);
  assert.equal(shell.mapController.state, 'initialized');
  assert.equal(requests.length, 1);
  const url = new URL(requests[0], 'https://example.test');
  assert.equal(url.pathname, '/api/map/assets');
  assert.equal(url.searchParams.get('context'), 'room');
  assert.equal(url.searchParams.get('terrain_types'), 'grass,snow');
  assert.equal(url.searchParams.get('object_refs'), 'actor:hero-1,item:rope');
  assert.equal(url.searchParams.get('source_map'), 'source_map:room:room-1');
  assert.equal(textures.length, 1);
  assert.deepEqual(Array.from(textures[0].entries()), [['grass', '/files/grass.webp']]);

  await shell.mapController.dispose();
});

test('GameShell uses the district asset context without a source_map query', async () => {
  const { shell, requests, textures } = makeShell({
    visualState: districtPayload(),
    handler: async () => ({
      assets: [
        availableAsset('terrain:grass', 'terrain', { variant: 'original', url: '/files/district-grass.webp' }),
        { ...missingAsset('terrain:snow', 'terrain', 'unset'), variant: 'original' },
      ],
    }),
  });

  await shell._syncGameplayMapScene();

  assert.equal(requests.length, 1);
  const url = new URL(requests[0], 'https://example.test');
  assert.equal(url.searchParams.get('context'), 'district');
  assert.equal(url.searchParams.get('terrain_types'), 'grass,snow');
  assert.equal(url.searchParams.get('source_map'), null);
  assert.equal(url.searchParams.get('object_refs'), null);
  assert.equal(textures.length, 1);
  assert.deepEqual(
    Array.from(textures[0].entries()),
    [['grass', '/files/district-grass.webp']],
  );

  await shell.mapController.dispose();
});

test('GameShell skips identical scene syncs and replaces controllers on change', async () => {
  const { shell, requests } = makeShell({
    handler: async () => defaultAssetsResponse(),
  });

  await shell._syncGameplayMapScene();
  const first = shell.mapController;
  assert.equal(first.state, 'initialized');
  assert.equal(requests.length, 1);

  await shell._syncGameplayMapScene();
  assert.equal(shell.mapController, first);
  assert.equal(requests.length, 1);

  shell.mapVisualState = axialPayload({ terrainTypes: ['Grass', 'Mud'] });
  await shell._syncGameplayMapScene();
  const second = shell.mapController;
  assert.notEqual(second, first);
  assert.equal(first.state, 'disposed');
  assert.equal(second.state, 'initialized');
  assert.equal(requests.length, 2);

  await second.dispose();
});

test('GameShell destroy disposes the initialized map controller', async () => {
  const { shell } = makeShell({
    handler: async () => defaultAssetsResponse(),
  });
  shell._domUnsubs = [];
  shell._busUnsubs = [];
  shell.panels = {};
  shell.systems = {};
  shell._currentOccupants = [];
  shell._merchantRequestTokens = new Map();
  shell._hexContextMenuEl = null;
  shell.targetPickController = null;

  await shell._syncGameplayMapScene();
  const controller = shell.mapController;
  assert.equal(controller.state, 'initialized');

  shell.destroy();
  await new Promise((resolve) => setTimeout(resolve, 0));

  assert.equal(controller.state, 'disposed');
  assert.equal(shell.mapController, null);
  assert.equal(shell._mapAssetClient, null);
  assert.equal(shell._lastGameplayMapSyncKey, '');
});

test('GameShell keeps the canvas unchanged when the asset request fails', async () => {
  const warnings = [];
  const originalWarn = console.warn;
  console.warn = (...args) => warnings.push(args);
  const client = new MapAssetClient({
    fetchImpl: async () => new Response('server error', { status: 500 }),
  });
  const host = { clientWidth: 640, clientHeight: 480 };
  const shell = Object.create(GameShell.prototype);
  shell.container = {
    querySelector: (selector) => (selector === '[data-hexmap-canvas]' ? host : null),
  };
  const textures = [];
  shell.canvas = {
    app: {
      config: { hexSize: 32 },
      container: null,
      setTerrainTextures: (map) => {
        textures.push(map);
        return Promise.resolve();
      },
    },
  };
  shell.mapVisualState = axialPayload();
  shell.launchContext = { campaign_id: 4 };
  shell.mapController = null;
  shell._mapAssetClient = client;
  shell._gameplayMapSyncSerial = 0;
  shell._lastGameplayMapSyncKey = '';

  try {
    await shell._syncGameplayMapScene();
  }
  finally {
    console.warn = originalWarn;
  }

  assert.equal(textures.length, 1);
  assert.equal(textures[0].size, 0);
  assert.ok(warnings.some((args) => String(args[0]).includes('map asset refresh failed')));
  await shell.mapController.dispose();
});

test('GameShell does not start a map scene for an empty visual state', async () => {
  const warnings = [];
  const originalWarn = console.warn;
  console.warn = (...args) => warnings.push(args);
  const { shell, requests, textures } = makeShell({
    visualState: {},
    handler: async () => defaultAssetsResponse(),
  });

  try {
    await shell._syncGameplayMapScene();
  }
  finally {
    console.warn = originalWarn;
  }

  assert.equal(shell.mapController, null);
  assert.equal(requests.length, 0);
  assert.equal(textures.length, 0);
  assert.equal(shell._lastGameplayMapSyncKey, '');
  assert.equal(warnings.length, 0);
});
