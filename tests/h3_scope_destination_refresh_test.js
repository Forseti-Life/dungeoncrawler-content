/**
 * @file
 * Focused tests for elevation level-change destination scope refresh.
 *
 * Run with:
 *   node tests/h3_scope_destination_refresh_test.js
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
const prepareDestinationSource = extractMethod(
  source,
  '_prepareCombatMovementDestinationRefresh({',
  'prepareCombatMovementDestinationRefresh',
);
const prepareCombatSource = extractMethod(
  source,
  '_prepareCombatMovementRefresh(context = {}) {',
  'prepareCombatMovementRefresh',
);
const scheduleCombatSource = extractMethod(
  source,
  '_scheduleCombatMovementRefresh(prepared, {',
  'scheduleCombatMovementRefresh',
);
const methods = new Function(`
  const _getEntityDisplayName = (entity) => String(entity?.name || '');
  ${setPendingSource}
  ${refreshSource}
  ${prepareDestinationSource}
  ${prepareCombatSource}
  ${scheduleCombatSource}
  return {
    setNativeScopeRefreshPending,
    refreshNativeScopeAfterMovement,
    prepareCombatMovementDestinationRefresh,
    prepareCombatMovementRefresh,
    scheduleCombatMovementRefresh,
  };
`)();

function makeShell(overrides = {}) {
  const events = [];
  const status = { textContent: '' };
  const calls = [];
  const shell = {
    _nativeScopeRefreshPending: false,
    _h3ScopeRefreshRunning: false,
    _nativeScopeDestroyed: false,
    _h3MovementSequence: 1,
    _h3ForceRefresh: false,
    _h3PendingDestinationScope: { map_id: 'D688', dungeon_level_id: 0 },
    _h3LatestActorPosition: { roomId: 'room-a', q: 1, r: 0 },
    mapVisualState: { map_meta: { h3_scope: { h3_chunk_res11: 'same-chunk', level_id: -1 } } },
    container: { querySelector: () => status },
    bus: { emit: (name, payload) => events.push({ name, payload }) },
    resolveActiveRoomId: () => 'room-a',
    getActiveRoomHex: () => ({ h3_chunk_res11: 'same-chunk' }),
    _hideHexContextMenu: () => {},
    _clearTargetPickSession: () => {},
    loadRuntimeStateBundle: async (query) => { calls.push(query); },
    ...overrides,
  };
  shell._setNativeScopeRefreshPending = methods.setNativeScopeRefreshPending;
  return { shell, events, status, calls };
}

async function run() {
  console.log('\n=== H3 scope destination refresh ===');

  {
    const originalInfo = console.info;
    console.info = () => {};
    try {
      const { shell, calls } = makeShell({
        loadRuntimeStateBundle: async (query) => {
          calls.push(query);
          // The accepted authoritative bundle applies the scope and reopens it.
          shell._setNativeScopeRefreshPending(false);
        },
      });
      await methods.refreshNativeScopeAfterMovement.call(shell);
      assert(calls.length === 1, 'level change bypasses same-chunk early return');
      assert(
        calls[0]?.map_id === 'D688' && calls[0]?.dungeon_level_id === 0,
        'refresh requests destination map and level',
      );
      assert(shell._h3PendingDestinationScope === null, 'destination scope clears after successful refresh');
      assert(shell._nativeScopeRefreshPending === false, 'pending pauses are cleared after success');
    } finally {
      console.info = originalInfo;
    }
  }

  {
    const originalInfo = console.info;
    const originalError = console.error;
    const originalWarn = console.warn;
    console.info = () => {};
    console.error = () => {};
    console.warn = () => {};
    try {
      const { shell, status, calls } = makeShell({
        loadRuntimeStateBundle: async (query) => {
          calls.push(query);
          throw new Error('network_unavailable');
        },
      });
      await methods.refreshNativeScopeAfterMovement.call(shell);
      assert(calls[0]?.map_id === 'D688', 'failed refresh still targets destination map');
      assert(shell._h3PendingDestinationScope === null, 'destination scope clears on failure');
      assert(shell._h3ForceRefresh === true, 'failure arms an authoritative retry');
      assert(shell._nativeScopeRefreshPending === true, 'failure keeps map actions paused');
      assert(status.textContent.includes('map actions are paused'), 'failure reports paused status');
      assert(shell._h3ScopeRefreshRunning === false, 'failure releases running guard');
    } finally {
      console.info = originalInfo;
      console.error = originalError;
      console.warn = originalWarn;
    }
  }

  {
    const originalInfo = console.info;
    console.info = () => {};
    try {
      const { shell, calls } = makeShell();
      shell._h3LatestActorPosition = { roomId: 'room-a', q: 1, r: 0 };
      await methods.refreshNativeScopeAfterMovement.call(shell);
      assert(calls.length === 1, 'destination refresh runs once');
      shell._h3PendingDestinationScope = { map_id: 'D688', dungeon_level_id: 0 };
      shell._h3ScopeRefreshRunning = true;
      await methods.refreshNativeScopeAfterMovement.call(shell);
      assert(shell._h3ScopeRefreshRerun === true, 'concurrent refresh request marks a rerun');
    } finally {
      console.info = originalInfo;
    }
  }

  {
    const originalInfo = console.info;
    console.info = () => {};
    try {
      const { shell, events, calls } = makeShell({
        mapVisualState: {
          map_meta: {
            h3_scope: {
              h3_chunk_res11: 'same-chunk',
              dungeon_id: 'dungeon-lower',
              world_id: 'Forseti',
              level_id: -1,
            },
          },
        },
        getActiveRoomHex: () => ({ h3_chunk_res11: 'same-chunk', hex_id: '8e2a134892ccb9f' }),
        resolveNavigationCapabilities: () => [{
          available: true,
          origin_hex: { q: 22, r: -3 },
          target_h3_index_res14: '8e2a134892ccb9f',
          target_level_id: 0,
          world_id: 'Forseti',
          dungeon_switch: { map_id: 'dungeon-upper' },
        }],
        resolveNavigationCapabilityAtHex: () => ({
          available: true,
          origin_hex: { q: 22, r: -3 },
          target_h3_index_res14: '8e2a134892ccb9f',
          target_level_id: 0,
          world_id: 'Forseti',
          dungeon_switch: { map_id: 'dungeon-upper' },
        }),
        resolveActiveRoomId: () => 'dungeon-lower',
        loadRuntimeStateBundle: async (query) => { calls.push(query); },
      });
      shell._setNativeScopeRefreshPending = methods.setNativeScopeRefreshPending;
      shell._refreshNativeScopeAfterMovement = methods.refreshNativeScopeAfterMovement;
      shell._prepareCombatMovementRefresh = methods.prepareCombatMovementRefresh;
      shell._scheduleCombatMovementRefresh = methods.scheduleCombatMovementRefresh;
      shell._prepareCombatMovementDestinationRefresh = methods.prepareCombatMovementDestinationRefresh;

      const response = {
        success: true,
        result: {
          placement: {
            h3_index_res14: '8e2a134892ccb9f',
            dungeon_id: 'dungeon-upper',
            room_id: 'dungeon-upper',
            world_id: 'Forseti',
            level_id: 0,
          },
        },
      };
      const prepared = shell._prepareCombatMovementRefresh({
        actionType: 'stride',
        targetQ: 22,
        targetR: -3,
        targetH3: '8e2a134892ccb9f',
        response,
        actorEntity: { name: 'Burasco' },
      });
      assert(Boolean(prepared), 'combat stride crossing elevation prepares destination scope');
      assert(
        shell._h3PendingDestinationScope?.map_id === 'dungeon-upper'
          && shell._h3PendingDestinationScope?.dungeon_level_id === 0,
        'combat stride queues destination map and level',
      );
      assert(shell._h3ForceRefresh === true, 'combat stride forces refresh');
      assert(
        events.some((event) => event.name === 'chat:system-message'
          && event.payload?.text?.includes('Burasco changed elevation')),
        'combat elevation change announces refresh',
      );
      shell._scheduleCombatMovementRefresh(prepared, { q: 22, r: -3 });
      await new Promise((resolve) => setImmediate(resolve));
      assert(
        calls.length === 1
          && calls[0]?.map_id === 'dungeon-upper'
          && calls[0]?.dungeon_level_id === 0,
        'combat destination refresh loads destination map and level',
      );
      assert(shell._h3PendingDestinationScope === null, 'combat destination scope clears after refresh');
    } finally {
      console.info = originalInfo;
    }
  }

  {
    const originalInfo = console.info;
    console.info = () => {};
    try {
      const { shell, events } = makeShell({
        mapVisualState: {
          map_meta: {
            h3_scope: {
              h3_chunk_res11: 'chunk-a',
              dungeon_id: 'dungeon-upper',
              world_id: 'Forseti',
              level_id: 0,
            },
          },
        },
        getActiveRoomHex: () => ({ h3_chunk_res11: 'chunk-b', hex_id: '8e2a134892c815f' }),
        resolveNavigationCapabilities: () => [],
        resolveNavigationCapabilityAtHex: () => null,
        resolveActiveRoomId: () => 'room-a',
      });
      shell._prepareCombatMovementRefresh = methods.prepareCombatMovementRefresh;
      shell._prepareCombatMovementDestinationRefresh = methods.prepareCombatMovementDestinationRefresh;
      const prepared = shell._prepareCombatMovementRefresh({
        actionType: 'stride',
        targetQ: 0,
        targetR: 2,
        targetH3: '8e2a134892c815f',
        response: {
          success: true,
          result: {
            placement: {
              h3_index_res14: '8e2a134892c815f',
              dungeon_id: 'dungeon-upper',
              room_id: 'room-a',
              world_id: 'Forseti',
              level_id: 0,
            },
          },
        },
        actorEntity: { name: 'Burasco' },
      });
      assert(prepared === null, 'same-layer combat stride does not queue a destination refresh');
      assert(shell._h3PendingDestinationScope?.dungeon_level_id === 0, 'same-layer stride leaves existing scope untouched');
      assert(!events.some((event) => event.name === 'chat:system-message'), 'same-layer stride emits no elevation notice');
    } finally {
      console.info = originalInfo;
    }
  }

  console.log(`\n${passed} passed, ${failed} failed`);
  if (failed > 0) {
    process.exitCode = 1;
  }
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
