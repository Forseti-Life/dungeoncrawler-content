/**
 * Wiring tests for RoomEditorShell terrain texture sync through shared map services.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { RoomEditorShell } from '../../js/v2/editor/RoomEditorShell.js';
import { MapAssetClient } from '../../js/v2/map/MapAssetClient.js';
import { MapController } from '../../js/v2/map/MapController.js?v=20261225-room-map-v2-1';
import { availableAsset, missingAsset } from './fixtures.mjs';

function roomPayload() {
  return {
    room_id: 'room-map-wiring',
    hexes: [
      { q: 0, r: 0, terrain_type: 'Grass', is_visible: true },
      { q: 1, r: 0, terrain_type: 'Snow', is_visible: false },
    ],
    placements: [],
    entry_ports: [],
    exit_ports: [],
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
  const shell = Object.create(RoomEditorShell.prototype);
  shell.draft = { revision: 4, campaign_id: 9, room: roomPayload() };
  shell._mapSyncSerial = 0;
  shell._mapAssetClient = client;
  shell._dom = { canvasContainer: { clientWidth: 640, clientHeight: 480 } };
  shell.hexCanvas = {
    config: { hexSize: 36 },
    setTerrainTextures: (map) => {
      textures.push(map);
      return Promise.resolve();
    },
  };
  return { shell, requests, textures };
}

test('RoomEditorShell loads room terrain textures through MapController', async () => {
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
  assert.equal(url.searchParams.get('context'), 'room');
  assert.equal(url.searchParams.get('terrain_types'), 'grass,snow');

  assert.equal(textures.length, 1);
  assert.deepEqual(Array.from(textures[0].entries()), [['grass', '/files/grass.webp']]);

  const controller = shell.mapController;
  await controller.dispose();
});

test('RoomEditorShell replaces the controller on resync and disposes the previous one', async () => {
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

test('RoomEditorShell keeps the canvas unchanged when the asset request fails', async () => {
  const warnings = [];
  const originalWarn = console.warn;
  console.warn = (...args) => warnings.push(args);
  const client = new MapAssetClient({
    fetchImpl: async () => new Response('server error', { status: 500 }),
  });
  const shell = Object.create(RoomEditorShell.prototype);
  shell.draft = { revision: 1, room: roomPayload() };
  shell._mapSyncSerial = 0;
  shell._mapAssetClient = client;
  shell._dom = { canvasContainer: { clientWidth: 640, clientHeight: 480 } };
  const textures = [];
  shell.hexCanvas = {
    config: { hexSize: 32 },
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
