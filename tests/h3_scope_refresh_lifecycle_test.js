/**
 * @file
 * Focused tests for the fail-closed native H3 scope refresh lifecycle.
 *
 * Run with:
 *   node tests/h3_scope_refresh_lifecycle_test.js
 */

const fs = require('fs');
const path = require('path');

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed += 1;
    console.log(`  ✓ ${message}`);
  } else {
    failed += 1;
    console.error(`  ✗ ${message}`);
  }
}

function extractMethod(source, anchor, name) {
  const start = source.indexOf(anchor);
  if (start < 0) {
    throw new Error(`Could not find method anchor: ${anchor}`);
  }
  let signatureDepth = 0;
  let signatureEnd = -1;
  for (let index = start; index < source.length; index += 1) {
    if (source[index] === '(') signatureDepth += 1;
    if (source[index] === ')') {
      signatureDepth -= 1;
      if (signatureDepth === 0) {
        signatureEnd = index;
        break;
      }
    }
  }
  const bodyStart = source.indexOf('{', signatureEnd + 1);
  let depth = 0;
  for (let index = bodyStart; index < source.length; index += 1) {
    if (source[index] === '{') depth += 1;
    if (source[index] === '}') {
      depth -= 1;
      if (depth === 0) {
        const header = source.slice(start, bodyStart).trim();
        const argsStart = header.indexOf('(');
        const argsEnd = header.lastIndexOf(')');
        const args = header.slice(argsStart + 1, argsEnd);
        const asyncPrefix = header.startsWith('async ') ? 'async ' : '';
        return `${asyncPrefix}function ${name}(${args}) ${source.slice(bodyStart, index + 1)}`;
      }
    }
  }
  throw new Error(`Could not find method end: ${anchor}`);
}

const source = fs.readFileSync(
  path.resolve(__dirname, '../js/v2/GameShell.js'),
  'utf8',
);
const setPendingSource = extractMethod(
  source,
  '_setNativeScopeRefreshPending(pending, message = \'\') {',
  'setNativeScopeRefreshPending',
);
const refreshSource = extractMethod(
  source,
  'async _refreshNativeScopeAfterMovement() {',
  'refreshNativeScopeAfterMovement',
);
const onMovementSource = extractMethod(
  source,
  '_onNativeActorMovement(entity, roomId, q, r) {',
  'onNativeActorMovement',
);
const targetPickSource = extractMethod(
  source,
  '_beginTargetPickSession({ actionKey = \'\', button = null, promptLabel = \'\' } = {}) {',
  'beginTargetPickSession',
);
const movementActionSource = extractMethod(
  source,
  'async _executeHexMovementAction(actionType, q, r, clickedHex = null) {',
  'executeHexMovementAction',
);
const applyRuntimeStateSource = extractMethod(
  source,
  'applyRuntimeStateBundle(bundle = {}) {',
  'applyRuntimeStateBundle',
);
const actorDropSource = extractMethod(
  source,
  'async handleMapActorDrop({ entity = null, sourceQ = 0, sourceR = 0, targetQ = 0, targetR = 0 } = {}) {',
  'handleMapActorDrop',
);
const methods = new Function(`
  ${setPendingSource}
  ${refreshSource}
  ${onMovementSource}
  ${targetPickSource}
  ${movementActionSource}
  ${applyRuntimeStateSource}
  ${actorDropSource}
  return {
    setNativeScopeRefreshPending,
    refreshNativeScopeAfterMovement,
    onNativeActorMovement,
    beginTargetPickSession,
    executeHexMovementAction,
    applyRuntimeStateBundle,
    handleMapActorDrop,
  };
`)();

console.log('\n=== H3 scope refresh lifecycle ===');

async function run() {
  const events = [];
  const status = { textContent: '' };
  const shell = {
    _nativeScopeRefreshPending: false,
    _h3ScopeRefreshRunning: false,
    _nativeScopeDestroyed: false,
    _h3MovementSequence: 1,
    _h3LatestActorPosition: { roomId: 'room-a', q: 1, r: 0 },
    mapVisualState: { map_meta: { h3_scope: { h3_chunk_res11: 'old-chunk' } } },
    container: { querySelector: () => status },
    bus: { emit: (name, payload) => events.push({ name, payload }) },
    resolveActiveRoomId: () => 'room-a',
    getActiveRoomHex: () => ({ h3_chunk_res11: 'new-chunk' }),
    _setStateValue: (key, value) => events.push({ name: 'state-updated', key, value }),
    _hideHexContextMenu: () => events.push({ name: 'context-menu-hidden' }),
    _clearTargetPickSession: (reason) => events.push({ name: 'target-pick-cleared', reason }),
    loadRuntimeStateBundle: async () => {
      throw new Error('network_unavailable');
    },
  };
  shell._setNativeScopeRefreshPending = methods.setNativeScopeRefreshPending;

  const originalConsoleError = console.error;
  console.error = () => {};
  try {
    await methods.refreshNativeScopeAfterMovement.call(shell);
  } finally {
    console.error = originalConsoleError;
  }

  assert(shell._nativeScopeRefreshPending, 'failed refresh keeps the map scope non-actionable');
  assert(
    events.some((event) => event.name === 'room:entities-changed' && event.payload.entities.length === 0),
    'cross-chunk refresh removes stale token presentation',
  );
  assert(events.some((event) => event.name === 'target-pick-cleared'), 'cross-chunk refresh cancels target picking');
  assert(
    events.some((event) => event.name === 'state-updated' && event.key === 'selectedHex' && event.value === null),
    'cross-chunk refresh clears the prior hex selection',
  );
  assert(
    status.textContent.includes('map actions are paused'),
    'failed refresh leaves an explicit map-action status',
  );
  assert(shell._h3ScopeRefreshRunning === false, 'failed refresh releases the refresh-running guard');
  assert(
    await methods.executeHexMovementAction.call(shell, 'stride', 2, 0) === undefined,
    'map movement does not submit while the native scope is stale',
  );
  methods.beginTargetPickSession.call(shell, { actionKey: 'attack' });
  assert(
    !events.some((event) => event.name === 'target-pick-started'),
    'target selection cannot begin while the native scope is stale',
  );
  assert(
    await methods.handleMapActorDrop.call(shell, { targetQ: 2, targetR: 0 }) === false,
    'drag movement is rejected while the native scope is stale',
  );

  const pendingEvents = events.filter((event) => event.name === 'map:scope-refresh-pending');
  assert(
    pendingEvents.length === 1 && pendingEvents[0].payload.pending === true,
    'crossing emits one pending transition until an accepted scope arrives',
  );

  methods.setNativeScopeRefreshPending.call(shell, false);
  assert(!shell._nativeScopeRefreshPending, 'accepted-scope transition clears pending state');
  assert(
    events.filter((event) => event.name === 'map:scope-refresh-pending').at(-1)?.payload.pending === false,
    'clearing pending state notifies the map renderer',
  );

  let retryAttempts = 0;
  const retryShell = {
    _nativeScopeRefreshPending: false,
    _h3ScopeRefreshRunning: false,
    _nativeScopeDestroyed: false,
    _h3MovementSequence: 1,
    _h3LatestActorPosition: { roomId: 'room-a', q: 1, r: 0 },
    mapVisualState: { map_meta: { h3_scope: { h3_chunk_res11: 'old-chunk' } } },
    container: { querySelector: () => ({ textContent: '' }) },
    bus: { emit() {} },
    resolveActiveRoomId: () => 'room-a',
    getActiveRoomHex: () => ({ h3_chunk_res11: 'new-chunk' }),
    _setStateValue() {},
    _hideHexContextMenu() {},
    _clearTargetPickSession() {},
  };
  retryShell._setNativeScopeRefreshPending = methods.setNativeScopeRefreshPending;
  retryShell.loadRuntimeStateBundle = async () => {
    retryAttempts += 1;
    if (retryAttempts === 1) {
      retryShell._h3MovementSequence += 1;
      retryShell._h3LatestActorPosition = { roomId: 'room-a', q: 2, r: 0 };
      throw new Error('network_unavailable_after_new_movement');
    }
    retryShell._setNativeScopeRefreshPending(false);
  };
  const originalRetryConsoleError = console.error;
  console.error = () => {};
  try {
    await methods.refreshNativeScopeAfterMovement.call(retryShell);
  } finally {
    console.error = originalRetryConsoleError;
  }
  assert(retryAttempts === 2, 'movement during a failed request retries scope for the latest actor position');
  assert(!retryShell._nativeScopeRefreshPending, 'latest-position retry restores an accepted scope');

  let secondaryRefreshes = 0;
  const secondaryShell = {
    _nativeScopeRefreshPending: false,
    _h3ScopeRefreshRunning: false,
    _h3MovementSequence: 0,
    mapVisualState: { map_meta: { h3_scope: { h3_chunk_res11: 'same-chunk' } } },
    launchCharacter: { instance_id: 'player' },
    resolveLaunchCharacterStateId: () => 1,
    getEntityCharacterId: () => 2,
    getEntityInstanceRef: () => 'follower',
    findLaunchPlayerEntity: () => ({ getComponent: () => ({ q: 0, r: 0 }) }),
    resolveActiveRoomId: () => 'room-a',
    getActiveRoomHex: () => ({ h3_chunk_res11: 'same-chunk' }),
    container: { querySelector: () => ({ textContent: '' }) },
    bus: { emit() {} },
    _setStateValue() {},
    _hideHexContextMenu() {},
    _clearTargetPickSession() {},
    loadRuntimeStateBundle: async () => { secondaryRefreshes += 1; },
  };
  secondaryShell._setNativeScopeRefreshPending = methods.setNativeScopeRefreshPending;
  secondaryShell._refreshNativeScopeAfterMovement = methods.refreshNativeScopeAfterMovement;
  methods.onNativeActorMovement.call(secondaryShell, {}, 'room-b', 4, 3);
  assert(secondaryRefreshes === 1 && secondaryShell._nativeScopeRefreshPending,
    'a non-player actor crossing rooms refreshes player-centered presentation even in the same chunk');
  await Promise.resolve();

  let playerRefreshes = 0;
  const playerShell = {
    ...secondaryShell,
    _nativeScopeRefreshPending: false,
    _h3ScopeRefreshRunning: false,
    _h3MovementSequence: 1,
    _h3LatestActorPosition: { roomId: 'room-b', q: 4, r: 3 },
    _h3ForceRefresh: false,
    loadRuntimeStateBundle: async () => { playerRefreshes += 1; },
  };
  await methods.refreshNativeScopeAfterMovement.call(playerShell);
  assert(playerRefreshes === 1 && playerShell._nativeScopeRefreshPending,
    'the player crossing rooms refreshes even when both rooms share a chunk');

  const acceptedEvents = [];
  let coordinatorSyncCalls = 0;
  let chatReloads = 0;
  let roomViewReloads = 0;
  const acceptedShell = {
    _nativeScopeRefreshPending: true,
    launchContext: {},
    dungeonData: {},
    mapVisualState: {},
    launchCharacter: {},
    activeRoomId: 'room-a',
    panels: {},
    bus: { emit: (name, payload) => acceptedEvents.push({ name, payload }) },
    _setNativeScopeRefreshPending: methods.setNativeScopeRefreshPending,
    _syncActiveRoomAuthorityFromRuntimePayload() {},
    _emitInitialRoomState() {},
    _syncActiveRoomEntities() {},
    _loadChatHistory() {
      chatReloads += 1;
    },
    _loadRoomView() {
      roomViewReloads += 1;
    },
    resolveActiveRoomId: () => 'room-a',
    syncCoordinatorStateFromServer() {
      coordinatorSyncCalls += 1;
    },
  };
  methods.applyRuntimeStateBundle.call(acceptedShell, {
    map_visual_state: { map_meta: { h3_scope: { display_resolution: 14 } } },
  });
  assert(
    acceptedShell.mapVisualState.map_meta.h3_scope.display_resolution === 14,
    'accepted authoritative map snapshot is applied before reopening the scope',
  );
  assert(!acceptedShell._nativeScopeRefreshPending, 'accepted native scope re-enables map actions');
  assert(coordinatorSyncCalls === 0,
    'applying an already-loaded map bundle does not issue a duplicate coordinator hydration');
  assert(chatReloads === 0 && roomViewReloads === 0,
    'same-room map refresh retains the in-memory transcript and room view');
  assert(
    acceptedEvents.filter((event) => event.name === 'map:scope-refresh-pending').at(-1)?.payload.pending === false,
    'accepted native scope notifies the canvas to restore rendering',
  );

  console.log(`\nPassed: ${passed}`);
  console.log(`Failed: ${failed}`);
  if (failed > 0) {
    process.exitCode = 1;
  }
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
