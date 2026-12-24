/**
 * Wiring tests for DungeonEditorShell terrain texture sync through shared map services.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DungeonEditorShell } from '../../js/v2/editor/DungeonEditorShell.js';
import { MapAssetClient } from '../../js/v2/map/MapAssetClient.js';
import { MapController } from '../../js/v2/map/MapController.js?v=20261225-dungeon-map-v2-1';
import { availableAsset, missingAsset } from './fixtures.mjs';

function modelPayload() {
  return {
    draft_id: 'draft-map-wiring',
    revision: 4,
    campaign_id: 9,
    base_hexes: [],
    placements: [
      {
        placement_id: 'placement-room',
        origin: { q: 0, r: 0 },
        rotation_steps: 0,
        room: {
          hexes: [
            { q: 0, r: 0, terrain_type: 'Grass' },
            { q: 1, r: 0, terrain_type: 'Snow' },
          ],
          ports: [],
          objects: [],
        },
      },
    ],
  };
}

function makeShell(handler) {
  const requests = [];
  const textures = [];
  const client = new MapAssetClient({
    fetchImpl: async (url) => {
      requests.push(String(url));
      const body = await handler(String(url));
      return new Response(JSON.stringify(body), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    },
  });
  const shell = Object.create(DungeonEditorShell.prototype);
  shell.model = modelPayload();
  shell.draft = { revision: 4, campaign_id: 9 };
  shell._mapSyncSerial = 0;
  shell._mapAssetClient = client;
  shell._dom = { canvasContainer: { clientWidth: 640, clientHeight: 480 } };
  shell.hexCanvas = {
    config: { hexSize: 24 },
    setTerrainTextures: (map) => {
      textures.push(map);
      return Promise.resolve();
    },
  };
  return { shell, requests, textures };
}

test('DungeonEditorShell loads dungeon terrain textures through MapController', async () => {
  const { shell, requests, textures } = makeShell(async () => ({
    assets: [
      availableAsset('terrain:grass', 'terrain', { variant: 'original', url: '/files/grass.webp' }),
      { ...missingAsset('terrain:snow', 'terrain', 'unset'), variant: 'original' },
    ],
  }));

  await shell._loadTerrainTextures();

  assert.ok(shell.mapController instanceof MapController);
  assert.equal(shell.mapController.state, 'initialized');
  assert.equal(requests.length, 1);
  const url = new URL(requests[0], 'https://example.test');
  assert.equal(url.pathname, '/api/map/assets');
  assert.equal(url.searchParams.get('context'), 'dungeon');
  assert.equal(url.searchParams.get('terrain_types'), 'grass,snow');

  assert.equal(textures.length, 1);
  assert.deepEqual(Array.from(textures[0].entries()), [['grass', '/files/grass.webp']]);

  const controller = shell.mapController;
  await controller.dispose();
});

test('DungeonEditorShell replaces the controller on resync and disposes the previous one', async () => {
  const { shell, requests } = makeShell(async () => ({
    assets: [availableAsset('terrain:grass', 'terrain', { variant: 'original' })],
  }));

  await shell._loadTerrainTextures();
  const first = shell.mapController;
  assert.equal(first.state, 'initialized');

  await shell._loadTerrainTextures();
  const second = shell.mapController;
  assert.notEqual(second, first);
  assert.equal(first.state, 'disposed');
  assert.equal(second.state, 'initialized');
  assert.equal(requests.length, 2);

  await second.dispose();
});

test('DungeonEditorShell keeps the canvas unchanged when the asset request fails', async () => {
  const warnings = [];
  const originalWarn = console.warn;
  console.warn = (...args) => warnings.push(args);
  const client = new MapAssetClient({
    fetchImpl: async () => new Response('server error', { status: 500 }),
  });
  const shell = Object.create(DungeonEditorShell.prototype);
  shell.model = modelPayload();
  shell.draft = { revision: 4, campaign_id: 9 };
  shell._mapSyncSerial = 0;
  shell._mapAssetClient = client;
  shell._dom = { canvasContainer: { clientWidth: 640, clientHeight: 480 } };
  const textures = [];
  shell.hexCanvas = {
    config: { hexSize: 24 },
    setTerrainTextures: (map) => {
      textures.push(map);
      return Promise.resolve();
    },
  };

  try {
    await shell._loadTerrainTextures();
  }
  finally {
    console.warn = originalWarn;
  }

  assert.equal(textures.length, 1);
  assert.equal(textures[0].size, 0);
  assert.ok(warnings.some((args) => String(args[0]).includes('map asset refresh failed')));
  await shell.mapController.dispose();
});

test('DungeonEditorShell destroys the map controller with the shell', () => {
  const originalWindow = globalThis.window;
  const originalDocument = globalThis.document;
  globalThis.window = { removeEventListener() {} };
  globalThis.document = { removeEventListener() {} };
  const disposed = [];
  const hexDestroyed = [];
  let busDestroyed = false;
  const shell = Object.create(DungeonEditorShell.prototype);
  shell._dom = { canvasContainer: { removeEventListener() {} } };
  shell._mapSyncSerial = 0;
  shell._mapAssetClient = {};
  shell.mapController = {
    dispose() {
      disposed.push(true);
      return Promise.resolve();
    },
  };
  shell.hexCanvas = {
    clearMovementBandOverlay() {},
    destroy() {
      hexDestroyed.push(true);
    },
  };
  shell.bus = {
    destroy() {
      busDestroyed = true;
    },
  };

  try {
    shell.destroy();
  }
  finally {
    globalThis.window = originalWindow;
    globalThis.document = originalDocument;
  }

  assert.equal(disposed.length, 1);
  assert.equal(shell.mapController, null);
  assert.equal(shell._mapAssetClient, null);
  assert.ok(shell._mapSyncSerial >= 1);
  assert.equal(hexDestroyed.length, 1);
  assert.equal(busDestroyed, true);
});

test('DungeonEditorShell source is wired to shared map services', () => {
  const source = readFileSync(new URL('../../js/v2/editor/DungeonEditorShell.js', import.meta.url), 'utf8');

  assert.match(source, /from '\.\.\/map\/MapAssetClient\.js\?v=20261225-dungeon-map-v2-1'/);
  assert.match(source, /from '\.\.\/map\/MapController\.js\?v=20261225-dungeon-map-v2-1'/);
  assert.match(source, /from '\.\.\/map\/DungeonEditorSurfaceAdapter\.js\?v=20261225-dungeon-map-v2-1'/);

  assert.match(source, /this\.mapController = null;/);
  assert.match(source, /this\._mapSyncSerial = 0;/);
  assert.match(source, /async _loadTerrainTextures\(\)/);
  assert.match(source, /async _syncMapTerrainScene\(\)/);
  assert.match(source, /canvasDungeon: model/);
  assert.match(source, /new DungeonEditorSurfaceAdapter\(\)/);
  assert.match(source, /new MapController\(adapter, \{ assetClient: this\._mapAssetClient \}\)/);

  assert.ok(source.includes("[DungeonEditor] map scene dispose failed"));
  assert.ok(source.includes("[DungeonEditor] map scene initialization failed"));
  assert.ok(source.includes("[DungeonEditor] terrain texture sync failed"));
  assert.ok(source.includes("[DungeonEditor] map asset refresh failed"));
  assert.ok(source.includes("[DungeonEditor] stale map controller dispose failed"));

  const emitMapStart = source.indexOf('_emitMap() {');
  assert.ok(emitMapStart > 0);
  const emitMapEnd = source.indexOf('\n  _', emitMapStart + 1);
  assert.ok(emitMapEnd > emitMapStart);
  assert.ok(source.slice(emitMapStart, emitMapEnd).includes('_loadTerrainTextures()'));
});
