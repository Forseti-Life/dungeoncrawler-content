/**
 * @file
 * Contract checks for navigation transition sequencing.
 *
 * Run with:
 *   node tests/navigation_transition_sequencing_contract_test.js
 */

const fs = require('fs');
const path = require('path');

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed++;
    console.log(`  ✓ ${message}`);
  } else {
    failed++;
    console.error(`  ✗ ${message}`);
  }
}

const source = fs.readFileSync(
  path.resolve(__dirname, '../js/v2/systems/NavigationSystem.js'),
  'utf8'
);

console.log('\n=== Navigation transition sequencing contract ===');

const receiptSetActiveRoomIndex = source.indexOf('hexmap.setActiveRoom(targetRoomId);');
const receiptEmitIndex = source.indexOf("source: 'navigation-receipt'");
assert(
  receiptSetActiveRoomIndex !== -1
    && receiptEmitIndex !== -1
    && receiptSetActiveRoomIndex < receiptEmitIndex,
  'authoritative navigation receipt emits capabilities after active-room switch'
);

const fallbackSetActiveRoomIndex = source.indexOf("phase: 'navigation-authoritative'");
const fallbackEmitIndex = source.indexOf("source: 'transition-result-fallback'");
assert(
  fallbackSetActiveRoomIndex !== -1
    && fallbackEmitIndex !== -1
    && fallbackSetActiveRoomIndex < fallbackEmitIndex,
  'fallback navigation result emits capabilities after active-room synchronization'
);

console.log(`\nPassed: ${passed}`);
console.log(`Failed: ${failed}`);

if (failed > 0) {
  process.exit(1);
}

async function testLaunchActorAuthority() {
  const shellSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/GameShell.js'), 'utf8');
  const start = shellSource.indexOf('  persistLaunchLocationContext(roomId,');
  const end = shellSource.indexOf('\n  /**\n   * Re-emit', start);
  if (start < 0 || end < 0) throw new Error('Location persistence method not found.');
  const method = new Function(`return ({${shellSource.slice(start, end)}}).persistLaunchLocationContext;`)();
  const calls = [];
  const actor = { instanceId: 'player', instance_id: 'player' };
  const startH3 = '8e754e64992d6d0';
  const targetH3 = '8e754e64992d6df';
  const shell = {
    launchCharacter: actor,
    characterData: actor,
    dungeonData: {
      map_id: 'dungeon-1',
      entities: [
        { instance_id: 'player', placement: { h3_index_res14: startH3 } },
        { instance_id: 'party-member', placement: { h3_index_res14: startH3 } },
      ],
    },
    mapVisualState: { map_meta: { h3_scope: { dungeon_id: 'dungeon-1' } } },
    canvas: { app: { findHexByCoords: () => ({ roomHexData: { hex_id: targetH3, is_visible: true } }) } },
    _resolveEntityForAuthoritativeRef: () => null,
    getEntityH3: (entity) => entity?.placement?.h3_index_res14 || '',
    resolveCampaignId: () => 1,
    resolveActiveRoomId: () => 'room',
    updateLaunchLocationContext: (...args) => calls.push(['location', ...args]),
    buildRuntimeBundleQueryForRoom: (room, options) => ({ room, ...options }),
    loadRuntimeStateBundle: async (query) => calls.push(['hydrate', query]),
    bus: { emit: (...args) => calls.push(['message', ...args]) },
  };
  const oldFetch = global.fetch;
  global.fetch = async (url, options) => {
    const request = JSON.parse(options.body);
    calls.push(['fetch', url]);
    return {
      ok: true,
      json: async () => ({
        success: true,
        data: {
          moveId: request.moveId,
          actorId: request.actorId,
          requestedTargetH3: request.targetH3,
          targetH3: request.targetH3,
          path: [request.targetH3],
        },
      }),
    };
  };
  try {
    await method.call(shell, 'room', 1, 0, 'party-member');
    assert(shell.launchCharacter === actor, 'other party moves do not replace the selected actor');
    assert(!calls.some((entry) => entry[0] === 'location' || entry[0] === 'hydrate'),
      'other party moves do not recenter or refresh the selected actor map');
    calls.length = 0;
    await method.call(shell, 'room', 2, 0, 'player');
    assert(calls.some((entry) => entry[0] === 'location' && entry[2] === 2),
      'the selected actor position updates after its move succeeds');
    assert(!calls.some((entry) => entry[0] === 'hydrate'),
      'individual actor saves do not race a party-wide map refresh');
    calls.length = 0;
    await method.call(shell, 'room', null, 0, 'player');
    assert(!calls.some((entry) => entry[0] === 'fetch' || entry[0] === 'location'),
      'missing coordinates cannot silently become the origin');
    assert(calls.some((entry) => entry[0] === 'message'),
      'missing coordinates are reported to the player');
    calls.length = 0;
    global.fetch = async () => ({
      ok: false,
      status: 409,
      json: async () => ({ success: false, error: 'Actor moved.' }),
    });
    const oldWarn = console.warn;
    console.warn = () => {};
    try {
      await method.call(shell, 'room', 3, 0, 'player');
    } finally {
      console.warn = oldWarn;
    }
    assert(!calls.some((entry) => entry[0] === 'location' || entry[0] === 'hydrate'),
      'a rejected move does not update or refresh the actor map');
    assert(calls.some((entry) => entry[0] === 'message'),
      'a rejected move is visible to the player');

    const partyStart = source.indexOf('  async _persistPartyLocationAfterTransition(');
    const partyEnd = source.indexOf('\n\n}', partyStart);
    if (partyStart < 0 || partyEnd < 0) throw new Error('Party persistence method not found.');
    const partyMethod = new Function(`return ({${source.slice(partyStart, partyEnd)}})._persistPartyLocationAfterTransition;`)();
    const pending = [];
    const party = [
      { instance_id: 'player', entity_type: 'player', placement: { room_id: 'old' } },
      { instance_id: 'ally', entity_type: 'player', placement: { room_id: 'old' } },
    ];
    const hexmap = {
      dungeonData: { entities: party },
      persistLaunchLocationContext: () => new Promise((resolve) => pending.push(resolve)),
    };
    const transition = partyMethod.call({ _appendChatLine: () => {} }, hexmap, 'room', { q: 0, r: 0 });
    assert(party.every((entity) => entity.placement.room_id === 'old'),
      'party placement is not projected before server confirmation');
    pending[0](true);
    await Promise.resolve();
    pending[1](false);
    assert(await transition, 'party transition reports that persistence was attempted');
    assert(party[0].placement.room_id === 'room' && party[1].placement.room_id === 'old',
      'only confirmed party positions are applied locally');
    assert(source.includes('await this._persistPartyLocationAfterTransition(')
      && source.includes('partyPositionsAttempted\n          || !Array.isArray(fallbackNavigationCapabilities)'),
    'navigation awaits party saves before authoritative map hydration');

    const loadStart = shellSource.indexOf('  async loadRuntimeStateBundle(query = {})');
    const loadEnd = shellSource.indexOf('\n  applyRuntimeStateBundle(', loadStart);
    if (loadStart < 0 || loadEnd < 0) throw new Error('Runtime bundle loader not found.');
    const load = new Function(`return ({${shellSource.slice(loadStart, loadEnd)}}).loadRuntimeStateBundle;`)();
    let requestedUrl = '';
    global.fetch = async (url) => {
      requestedUrl = url;
      return { ok: true, json: async () => ({ success: true }) };
    };
    const loader = {
      launchContext: { character_id: 8 },
      resolveCampaignId: () => 1,
      applyRuntimeStateBundle: () => {},
      bus: { emit: () => {} },
      canonicalScopeResolver: {
        resolveActiveScope: async () => ({
          manifest: { manifest_version: 'manifest', active_r14_count: 0, cached_r14_count: 0, districts: [] },
          activeProjections: {},
          cachedProjections: {},
        }),
        mergeBundle: (bundle) => bundle,
      },
    };
    await load.call(loader, { room_id: 'room' });
    const authoritativeParams = new URL(requestedUrl, 'http://localhost').searchParams;
    assert(!authoritativeParams.has('start_q') && !authoritativeParams.has('start_r'),
      'runtime hydration can use the server actor position without invented coordinates');
    for (const levelId of [-1, 0]) {
      await load.call(loader, { map_id: 'adjacent', dungeon_level_id: levelId });
      assert(new URL(requestedUrl, 'http://localhost').searchParams.get('dungeon_level_id') === String(levelId),
        `runtime hydration preserves destination level ${levelId}`);
    }
    await load.call(loader, { room_id: 'room', start_q: 0, start_r: -2 });
    const explicitParams = new URL(requestedUrl, 'http://localhost').searchParams;
    assert(!explicitParams.has('start_q') && !explicitParams.has('start_r'),
      'runtime hydration never treats legacy integer coordinates as authority');
    loader.mapVisualState = { map_meta: { h3_scope: { display_resolution: 9 } } };
    global.fetch = async (url) => {
      requestedUrl = url;
      const requestedResolution = new URL(url, 'http://localhost').searchParams.get('display_resolution');
      return {
        ok: true,
        json: async () => ({
          success: true,
          map_visual_state: { map_meta: { h3_scope: { display_resolution: Number(requestedResolution) } } },
        }),
      };
    };
    await load.call(loader, { room_id: 'room' });
    assert(new URL(requestedUrl, 'http://localhost').searchParams.get('display_resolution') === '9',
      'runtime hydration preserves the server-accepted H3 resolution');
    await load.call(loader, { room_id: 'room', display_resolution: 14 });
    assert(new URL(requestedUrl, 'http://localhost').searchParams.get('display_resolution') === '14',
      'explicit resolution changes are sent to the server for acceptance');
    assert(source.includes('delete runtimeBundleQuery.start_q;')
      && source.includes('delete runtimeBundleQuery.start_r;'),
    'post-transition hydration requests the authoritative actor position');

    const manifestRequests = [];
    const conflictFetchUrls = [];
    loader.canonicalScopeResolver.resolveActiveScope = async (query) => {
      manifestRequests.push(query);
      return {
        manifest: {
          manifest_version: query.force_manifest === true ? 'manifest-fresh' : 'manifest-stale',
          active_r14_count: 0,
          cached_r14_count: 0,
          districts: [],
        },
        activeProjections: {},
        cachedProjections: {},
      };
    };
    global.fetch = async (url) => {
      conflictFetchUrls.push(url);
      if (conflictFetchUrls.length === 1) {
        return {
          ok: false,
          status: 409,
          json: async () => ({ success: false, error: 'scope_manifest_changed' }),
        };
      }
      return { ok: true, status: 200, json: async () => ({ success: true, room: 'fresh' }) };
    };
    await load.call(loader, { room_id: 'room' });
    assert(conflictFetchUrls.length === 2
      && manifestRequests.some((request) => request.force_manifest === true)
      && new URL(conflictFetchUrls[0], 'http://localhost').searchParams.get('manifest_version') === 'manifest-stale'
      && new URL(conflictFetchUrls[1], 'http://localhost').searchParams.get('manifest_version') === 'manifest-fresh',
    'manifest change retries hydration once with a freshly resolved canonical scope');
    manifestRequests.length = 0;
    global.fetch = async (url) => {
      conflictFetchUrls.push(url);
      return { ok: true, status: 200, json: async () => ({ success: true, room: 'fresh' }) };
    };
    await load.call(loader, { room_id: 'room', refresh_manifest: true });
    assert(manifestRequests[0]?.force_manifest === true,
      'movement refresh resolves the manifest before visual-state hydration');

    delete loader.mapVisualState;
    const responses = [];
    const applied = [];
    const events = [];
    loader.applyRuntimeStateBundle = (bundle) => applied.push(bundle.room);
    loader.bus.emit = (name, data) => events.push([name, data.requestId]);
    global.fetch = () => new Promise((resolve) => responses.push(resolve));
    const oldRequest = load.call(loader, { room_id: 'old' });
    const newRequest = load.call(loader, { room_id: 'new' });
    await Promise.resolve();
    await Promise.resolve();
    responses[1]({ ok: true, json: async () => ({ success: true, room: 'new' }) });
    await newRequest;
    responses[0]({ ok: true, json: async () => ({ success: true, room: 'old' }) });
    let staleError = null;
    try {
      await oldRequest;
    } catch (error) {
      staleError = error;
    }
    assert(applied.length === 1 && applied[0] === 'new',
      'an older response cannot overwrite a newer runtime state');
    assert(staleError?.code === 'runtime_state_superseded',
      'superseded runtime requests fail explicitly');
    const starts = events.filter(([name]) => name === 'game:backend-request-start');
    const ends = events.filter(([name]) => name === 'game:backend-request-end');
    assert(starts.length === 2 && starts[0][1] !== starts[1][1]
      && ends.length === 2 && starts.every(([, id]) => ends.some(([, endId]) => id === endId)),
    'overlapping requests have unique and balanced wait indicators');

    const refreshStart = shellSource.indexOf('  _onNativeActorMovement(entity,');
    const refreshEnd = shellSource.indexOf('\n  _resolveEntityForAuthoritativeRef(', refreshStart);
    if (refreshStart < 0 || refreshEnd < 0) throw new Error('Native scope refresh methods not found.');
    const refreshSource = shellSource.slice(refreshStart, refreshEnd)
      .replace('\n  }\n\n  _prepareCombatMovementDestinationRefresh', '\n  },\n\n  _prepareCombatMovementDestinationRefresh')
      .replace('\n  }\n\n  _prepareCombatMovementRefresh', '\n  },\n\n  _prepareCombatMovementRefresh')
      .replace('\n  }\n\n  _scheduleCombatMovementRefresh', '\n  },\n\n  _scheduleCombatMovementRefresh')
      .replace('\n  }\n\n  _setNativeScopeRefreshPending', '\n  },\n\n  _setNativeScopeRefreshPending')
      .replace('\n  }\n\n  async', '\n  },\n\n  async');
    const refreshMethods = new Function(`return ({${refreshSource}});`)();
    const actorEntity = { characterId: 8, instanceId: 'player' };
    const pendingRefreshes = [];
    const refreshUrls = [];
    const refreshedChunks = [];
    const messages = [];
    const nativeShell = {
      ...refreshMethods,
      loadRuntimeStateBundle: load,
      canonicalScopeResolver: {
        resolveActiveScope: async () => ({
          manifest: { manifest_version: 'manifest', active_r14_count: 0, cached_r14_count: 0, districts: [] },
          activeProjections: {},
          cachedProjections: {},
        }),
        mergeBundle: (bundle) => bundle,
      },
      launchContext: { character_id: 8, map_id: 'map' },
      launchCharacter: { instance_id: 'player' },
      dungeonData: { map_id: 'map' },
      mapVisualState: { map_meta: { h3_scope: { h3_chunk_res11: 'a' } } },
      resolveCampaignId: () => 1,
      resolveLaunchCharacterStateId: () => 8,
      resolveActiveRoomId: () => 'room',
      getEntityCharacterId: (entity) => entity.characterId,
      getEntityInstanceRef: (entity) => entity.instanceId,
      getActiveRoomHex: (q) => ({ h3_chunk_res11: q === 0 ? 'a' : q < 3 ? 'b' : null }),
      applyRuntimeStateBundle: (bundle) => {
        refreshedChunks.push(bundle.chunk);
        nativeShell.mapVisualState.map_meta.h3_scope.h3_chunk_res11 = bundle.chunk;
      },
      bus: { emit: (name, data) => messages.push([name, data]) },
      container: { querySelector: () => ({ textContent: '' }) },
      _setStateValue() {},
      _hideHexContextMenu() {},
      _clearTargetPickSession() {},
    };
    global.fetch = (url) => new Promise((resolve) => {
      refreshUrls.push(url);
      pendingRefreshes.push(resolve);
    });
    const tick = () => new Promise((resolve) => setImmediate(resolve));
    nativeShell._onNativeActorMovement(actorEntity, 'room', 0, 0);
    nativeShell._onNativeActorMovement({ characterId: 9, instanceId: 'other' }, 'room', 1, 0);
    await tick();
    assert(pendingRefreshes.length === 0, 'same-chunk and other actor moves do not reload the native map');
    nativeShell._onNativeActorMovement(actorEntity, 'room', 1, 0);
    nativeShell._onNativeActorMovement(actorEntity, 'room', 2, 0);
    await tick();
    assert(pendingRefreshes.length === 1, 'overlapping movement coalesces the in-flight chunk refresh');
    pendingRefreshes[0]({ ok: true, json: async () => ({ success: true, chunk: 'b' }) });
    for (let index = 0; index < 4 && pendingRefreshes.length < 2; index++) await tick();
    assert(refreshedChunks.length === 0 && pendingRefreshes.length === 2,
      `movement during hydration discards the stale snapshot and requests a fresh one (pending=${pendingRefreshes.length})`);
    pendingRefreshes[1]({ ok: true, json: async () => ({ success: true, chunk: 'b' }) });
    for (let index = 0; index < 4; index++) await tick();
    assert(refreshedChunks.join(',') === 'b', 'the latest actor-centered chunk is applied once');
    nativeShell._onNativeActorMovement(actorEntity, 'room', 3, 0);
    await tick();
    assert(pendingRefreshes.length === 3, 'an unknown destination chunk triggers authoritative refresh');
    const oldError = console.error;
    console.error = () => {};
    try {
      pendingRefreshes[2]({
        ok: false,
        status: 503,
        headers: { get: () => null },
        json: async () => ({ success: false, error: 'unavailable' }),
      });
      await tick();
    } finally {
      console.error = oldError;
    }
    assert(messages.some(([name, data]) => name === 'chat:system-message' && data.kind === 'error'),
      'failed native scope refresh is reported to the player');
    nativeShell.mapVisualState.topology = { rooms: { 'loaded-neighbor': {} } };
    const pendingBeforeLoadedRoomMove = pendingRefreshes.length;
    nativeShell._onNativeActorMovement(actorEntity, 'loaded-neighbor', 1, 0);
    await tick();
    assert(pendingRefreshes.length === pendingBeforeLoadedRoomMove,
      'movement into a room already in the active R14 envelope does not reload the map');
    nativeShell._onNativeActorMovement(actorEntity, 'next-room', 1, 0);
    await tick();
    assert(pendingRefreshes.length === 4
      && !new URL(refreshUrls[3], 'http://localhost').searchParams.has('room_id'),
    'authoritative actor movement into another room reloads without trusting a client room');
    pendingRefreshes[3]({ ok: true, json: async () => ({ success: true, chunk: 'c' }) });
    await tick();
    assert(refreshedChunks.join(',') === 'b,c', 'cross-room movement applies the server scope');
    nativeShell.mapVisualState.map_meta.h3_scope.h3_chunk_res11 = 'a';
    const unrelatedLoad = nativeShell.loadRuntimeStateBundle({ map_id: 'map' });
    await tick();
    nativeShell._onNativeActorMovement(actorEntity, 'room', 0, 0);
    pendingRefreshes[4]({ ok: true, json: async () => ({ success: true, chunk: 'old' }) });
    let movementError = null;
    try {
      await unrelatedLoad;
    } catch (error) {
      movementError = error;
    }
    assert(movementError?.code === 'h3_actor_moved_during_hydration'
      && refreshedChunks.join(',') === 'b,c',
    'any in-flight native bundle is rejected if the actor moved, even within one chunk');
  } finally {
    global.fetch = oldFetch;
  }
  if (failed > 0) process.exitCode = 1;
}

testLaunchActorAuthority().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
