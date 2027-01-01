/**
 * @file
 * Regression coverage for GameShell interaction-state helpers.
 *
 * Run with:
 *   node tests/hexmap_v2_interaction_state_test.js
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

class TestBus {
  constructor() {
    this.handlers = new Map();
    this.events = [];
  }

  on(name, handler) {
    if (!this.handlers.has(name)) {
      this.handlers.set(name, []);
    }
    this.handlers.get(name).push(handler);
    return () => {
      const next = (this.handlers.get(name) || []).filter((candidate) => candidate !== handler);
      this.handlers.set(name, next);
    };
  }

  emit(name, payload) {
    this.events.push({ name, payload });
    (this.handlers.get(name) || []).forEach((handler) => handler(payload));
  }
}

function extractMethodSource(source, methodSignature) {
  const start = source.indexOf(methodSignature);
  if (start === -1) {
    throw new Error(`Could not find method: ${methodSignature}`);
  }

  let braceStart = -1;
  let parenDepth = 0;
  for (let index = start; index < source.length; index++) {
    const char = source[index];
    if (char === '(') {
      parenDepth++;
    } else if (char === ')') {
      parenDepth = Math.max(0, parenDepth - 1);
    } else if (char === '{' && parenDepth === 0) {
      braceStart = index;
      break;
    }
  }

  if (braceStart === -1) {
    throw new Error(`Could not find method body: ${methodSignature}`);
  }

  let depth = 0;
  for (let index = braceStart; index < source.length; index++) {
    const char = source[index];
    if (char === '{') {
      depth++;
    } else if (char === '}') {
      depth--;
      if (depth === 0) {
        return source.slice(start, index + 1);
      }
    }
  }

  throw new Error(`Could not extract method: ${methodSignature}`);
}

function extractNamedFunctionSource(source, functionName) {
  const signature = `function ${functionName}(`;
  const start = source.indexOf(signature);
  if (start === -1) {
    throw new Error(`Could not find function: ${functionName}`);
  }

  let braceStart = -1;
  let parenDepth = 0;
  for (let index = start; index < source.length; index++) {
    const char = source[index];
    if (char === '(') {
      parenDepth++;
    } else if (char === ')') {
      parenDepth = Math.max(0, parenDepth - 1);
    } else if (char === '{' && parenDepth === 0) {
      braceStart = index;
      break;
    }
  }

  if (braceStart === -1) {
    throw new Error(`Could not find function body: ${functionName}`);
  }

  let depth = 0;
  for (let index = braceStart; index < source.length; index++) {
    const char = source[index];
    if (char === '{') {
      depth++;
    } else if (char === '}') {
      depth--;
      if (depth === 0) {
        return source.slice(start, index + 1);
      }
    }
  }

  throw new Error(`Could not extract function: ${functionName}`);
}

const source = require('./helpers/js-source.js').readGameShellSource();
const bindInteractionSource = extractMethodSource(source, '  _bindInteractionEvents() {')
  .replace('  _bindInteractionEvents() {', 'function _bindInteractionEvents() {');
const toggleHexDoorSource = extractMethodSource(source, '  async toggleHexDoorObject(door) {')
  .replace('  async toggleHexDoorObject(door) {', 'async function toggleHexDoorObject(door) {');
const performCombatActionSource = extractMethodSource(source, '  async performCombatAction(options = {}) {')
  .replace('  async performCombatAction(options = {}) {', 'async function performCombatAction(options = {}) {');
const moveEntityWithinRoomSource = extractMethodSource(source, '  async moveEntityWithinRoom(entity, roomId, q, r) {')
  .replace('  async moveEntityWithinRoom(entity, roomId, q, r) {', 'async function moveEntityWithinRoom(entity, roomId, q, r) {');
const setSelectedHexSource = extractMethodSource(source, '  setSelectedHex(q, r, options = {}) {')
  .replace('  setSelectedHex(q, r, options = {}) {', 'function setSelectedHex(q, r, options = {}) {');
const resolveTerrainKeySource = extractMethodSource(source, '  resolveTerrainKey(obstacleProfile, inActiveRoom) {')
  .replace('  resolveTerrainKey(obstacleProfile, inActiveRoom) {', 'function resolveTerrainKey(obstacleProfile, inActiveRoom) {');
const describePassabilitySource = extractMethodSource(source, '  describePassability(obstacleProfile, inActiveRoom) {')
  .replace('  describePassability(obstacleProfile, inActiveRoom) {', 'function describePassability(obstacleProfile, inActiveRoom) {');
const describeEntitiesAtHexSource = extractMethodSource(source, '  describeEntitiesAtHex(q, r) {')
  .replace('  describeEntitiesAtHex(q, r) {', 'function describeEntitiesAtHex(q, r) {');
const getObjectLabelAtHexSource = extractMethodSource(source, '  getObjectLabelAtHex(q, r) {')
  .replace('  getObjectLabelAtHex(q, r) {', 'function getObjectLabelAtHex(q, r) {');
const getObjectIdAtHexSource = extractMethodSource(source, '  getObjectIdAtHex(q, r) {')
  .replace('  getObjectIdAtHex(q, r) {', 'function getObjectIdAtHex(q, r) {');
const describeObjectsAtHexSource = extractMethodSource(source, '  describeObjectsAtHex(hex, q, r) {')
  .replace('  describeObjectsAtHex(hex, q, r) {', 'function describeObjectsAtHex(hex, q, r) {');
const describeConnectionAtHexSource = extractMethodSource(source, '  describeConnectionAtHex(q, r) {')
  .replace('  describeConnectionAtHex(q, r) {', 'function describeConnectionAtHex(q, r) {');
const getHexDetailSource = extractMethodSource(source, '  getHexDetail(q, r) {')
  .replace('  getHexDetail(q, r) {', 'function getHexDetail(q, r) {');
const setActiveRoomSource = extractMethodSource(source, '  setActiveRoom(roomId, options = {}) {')
  .replace('  setActiveRoom(roomId, options = {}) {', 'function setActiveRoom(roomId, options = {}) {');
const syncPartyOccupantsSource = extractMethodSource(source, '  _synchronizePartyOccupantsToRoom(roomId) {')
  .replace('  _synchronizePartyOccupantsToRoom(roomId) {', 'function _synchronizePartyOccupantsToRoom(roomId) {');
const emitCanonicalRoomChangedSource = extractMethodSource(source, '  _emitCanonicalRoomChanged({')
  .replace('  _emitCanonicalRoomChanged({', 'function _emitCanonicalRoomChanged({');
const getStateValueSource = extractMethodSource(source, '  _getStateValue(key) {')
  .replace('  _getStateValue(key) {', 'function _getStateValue(key) {');
const resolveActiveRoomIdSource = extractMethodSource(source, '  resolveActiveRoomId() {')
  .replace('  resolveActiveRoomId() {', 'function resolveActiveRoomId() {');
const buildRoomSubtitleSource = extractNamedFunctionSource(source, '_buildRoomSubtitle');
const isPlainObjectSource = extractNamedFunctionSource(source, '_isPlainObject');
const hasMeaningfulValueSource = extractNamedFunctionSource(source, '_hasMeaningfulValue');
const mergeRoomMetadataSource = extractNamedFunctionSource(source, '_mergeRoomMetadata');
const getEntityDisplayNameSource = extractNamedFunctionSource(source, '_getEntityDisplayName');

const factory = new Function(`
function _buildRoomConnections(roomId, mapVisualState) {
  return [{ roomId, marker: mapVisualState?.marker || null }];
}
${isPlainObjectSource}
${hasMeaningfulValueSource}
${buildRoomSubtitleSource}
${mergeRoomMetadataSource}
${getEntityDisplayNameSource}
${bindInteractionSource}
${toggleHexDoorSource}
${performCombatActionSource}
${moveEntityWithinRoomSource}
${setSelectedHexSource}
${resolveTerrainKeySource}
${describePassabilitySource}
${describeEntitiesAtHexSource}
${getObjectLabelAtHexSource}
${getObjectIdAtHexSource}
${describeObjectsAtHexSource}
${describeConnectionAtHexSource}
${getHexDetailSource}
${syncPartyOccupantsSource}
${emitCanonicalRoomChangedSource}
${setActiveRoomSource}
${getStateValueSource}
${resolveActiveRoomIdSource}
return { _bindInteractionEvents, toggleHexDoorObject, performCombatAction, moveEntityWithinRoom, setSelectedHex, resolveTerrainKey, describePassability, describeEntitiesAtHex, getObjectLabelAtHex, getObjectIdAtHex, describeObjectsAtHex, describeConnectionAtHex, getHexDetail, setActiveRoom, _emitCanonicalRoomChanged, _synchronizePartyOccupantsToRoom, _getStateValue, resolveActiveRoomId };
`);

const { _bindInteractionEvents, toggleHexDoorObject, performCombatAction, moveEntityWithinRoom, setSelectedHex, resolveTerrainKey, describePassability, describeEntitiesAtHex, getObjectLabelAtHex, getObjectIdAtHex, describeObjectsAtHex, describeConnectionAtHex, getHexDetail, setActiveRoom, _emitCanonicalRoomChanged, _synchronizePartyOccupantsToRoom, _getStateValue, resolveActiveRoomId } = factory();

console.log('\n=== Hexmap V2 interaction state ===');

{
  const bus = new TestBus();
  const door = { category: 'door', object_instance_id: 'door-1', passable: false };
  let clickedDoor = null;
  const shell = {
    bus,
    _busUnsubs: [],
    _hideHexContextMenu() {},
    getEntitiesAtHex() { return []; },
    getActiveRoomHex() { return { objects: [door] }; },
    toggleHexDoorObject(value) { clickedDoor = value; },
    isLiveCombatEncounterActive() { return false; },
    _movePlayerToHex() {},
  };
  _bindInteractionEvents.call(shell);
  bus.emit('hex:clicked', { q: 1, r: 2, button: 0 });
  assert(clickedDoor === door, 'clicking a door hex toggles the placed object');
  clickedDoor = null;
  const neighborDoor = { category: 'door', object_instance_id: 'neighbor-door', passable: false };
  const neighborHex = { h3_scope_passive: true, is_visible: true, objects: [neighborDoor] };
  bus.emit('hex:door-clicked', { button: 0, roomHex: neighborHex });
  assert(clickedDoor === neighborDoor, 'clicking a visible neighboring door uses its own object identity');
  clickedDoor = null;
  shell._nativeScopeRefreshPending = true;
  bus.emit('hex:door-clicked', { button: 0, roomHex: neighborHex });
  assert(clickedDoor === neighborDoor, 'a visible neighboring door remains interactive while another scope loads');
  clickedDoor = null;
  shell._nativeScopeRefreshPending = false;
  shell._targetPickSession = {};
  bus.emit('hex:door-clicked', { button: 0, roomHex: neighborHex });
  shell._targetPickSession = null;
  bus.emit('hex:door-clicked', { button: 0, roomHex: { ...neighborHex, is_visible: false } });
  assert(clickedDoor === null, 'neighboring doors are ignored during refresh, target selection, or when hidden');
  bus.emit('hex:clicked', { q: 1, r: 2, button: 0, roomHex: { objects: [neighborDoor] } });
  assert(clickedDoor === neighborDoor, 'a visible door in an overlapping hex keeps its own placement');
}

{
  const bus = new TestBus();
  const state = {};
  const shell = {
    bus,
    _hideHexContextMenu() {},
    _busUnsubs: [],
    _setStateValue(key, value) {
      state[key] = value;
    },
    getHexDetail(q, r) {
      return { q, r };
    },
    tryTransitionAtHex() {
      throw new Error('Clicking a hex must not transition rooms.');
    },
    getEntitiesAtHex() {
      return [];
    },
    isLiveCombatEncounterActive() {
      return false;
    },
    _movePlayerToHex() {},
    deselectEntity() {
      state.selectedEntity = null;
    },
    setSelectedHex,
  };

  _bindInteractionEvents.call(shell);
  bus.emit('hex:clicked', { q: 4, r: 5, button: 0, entities: [] });

  const detailEvents = bus.events.filter((event) => event.name === 'hex:details');
  assert(detailEvents.length === 1, 'click selection emits hex-details exactly once');
  assert(state.selectedHex?.q === 4 && state.selectedHex?.r === 5, 'click selection persists selected-hex state');
}

{
  const bus = new TestBus();
  const state = {
    selectedEntity: { id: 'entity-2' },
  };
  const makeEntity = (id, name, entityType, team) => ({
    id,
    dcEntityType: entityType,
    getComponent(componentName) {
      if (componentName === 'IdentityComponent') {
        return { name, entityType };
      }
      if (componentName === 'CombatComponent') {
        return { team };
      }
      return null;
    },
  });

  const shell = {
    bus,
    _hideHexContextMenu() {},
    _busUnsubs: [],
    _setStateValue(key, value) {
      state[key] = value;
    },
    _getStateValue(key) {
      return state[key];
    },
    getHexDetail(q, r) {
      return { q, r };
    },
    tryTransitionAtHex() {
      return false;
    },
    getEntitiesAtHex() {
      return [];
    },
    deselectEntity() {
      state.selectedEntity = null;
    },
    selectEntity() {},
    setSelectedHex,
    isLiveCombatEncounterActive() { return false; },
    _movePlayerToHex() {},
  };

  _bindInteractionEvents.call(shell);
  bus.emit('hex:clicked', {
    q: 1,
    r: 1,
    button: 0,
    entities: [
      makeEntity('entity-1', 'Guard', 'npc', 'enemy'),
      makeEntity('entity-2', 'Scout', 'npc', 'ally'),
    ],
  });

  const contentsEvent = bus.events.find((event) => event.name === 'hex:contents');
  assert(contentsEvent?.payload?.occupants?.[0]?.name === 'Guard', 'hex contents exposes occupant names using the status-panel contract');
  assert(contentsEvent?.payload?.occupants?.[0]?.typeLabel === 'npc', 'hex contents exposes occupant type labels using the status-panel contract');
  assert(contentsEvent?.payload?.occupants?.[0]?.teamLabel === 'enemy', 'hex contents exposes occupant team labels using the status-panel contract');
  assert(contentsEvent?.payload?.occupants?.[1]?.isSelected === true, 'hex contents marks the currently selected occupant');
}

{
  const bus = new TestBus();
  const state = {};
  const shell = {
    bus,
    _hideHexContextMenu() {},
    _setStateValue(key, value) {
      state[key] = value;
    },
    getHexDetail(q, r) {
      return { q, r };
    },
  };

  setSelectedHex.call(shell, 8, 9, { emitDetails: false });
  const detailEvents = bus.events.filter((event) => event.name === 'hex:details');
  assert(detailEvents.length === 0, 'setSelectedHex can suppress detail emission when callers already emit details');
  assert(state.selectedHex?.q === 8 && state.selectedHex?.r === 9, 'setSelectedHex still stores selected coordinates when detail emission is suppressed');
}

{
  const shell = {
    resolveTerrainKey,
    describePassability,
    describeEntitiesAtHex,
    getObjectLabelAtHex,
    getObjectIdAtHex,
    describeObjectsAtHex,
    describeConnectionAtHex,
    getActiveRoomHex() {
      return {
        terrain: 'stone',
        lighting: 'dim',
        elevation_ft: 5,
        objects: [{ label: 'Crate' }, { object_id: 'door_arch' }],
      };
    },
    getActiveRoomData() {
      return { name: 'Hallway', terrain: { type: 'stone' }, lighting: 'dim' };
    },
    getEntitiesAtHex() {
      return [{
        getComponent(name) {
          if (name === 'IdentityComponent') {
            return { name: 'Guard' };
          }
          if (name === 'CombatComponent') {
            return { team: 'enemy' };
          }
          return null;
        },
      }];
    },
    getObstacleMobilityAtHex() {
      return { passable: false };
    },
    resolveActiveRoomId() {
      return 'hallway';
    },
    getVisualConnections() {
      return [{
        type: 'door',
        from_room_id: 'hallway',
        from_hex_id: 'hallway:1:2',
        to_room_id: 'north_room',
        to_hex_id: 'north_room:0:1',
        is_passable: false,
        is_discovered: true,
      }];
    },
    getConnectionHex(connection, side) {
      const hexId = side === 'to' ? connection.to_hex_id : connection.from_hex_id;
      const [roomId, q, r] = hexId.split(':');
      return { room_id: roomId, q: Number(q), r: Number(r) };
    },
    getConnectionRoomId(connection, side) {
      return side === 'to' ? connection.to_room_id : connection.from_room_id;
    },
    hasVisualOccupants() {
      return false;
    },
  };

  const detail = getHexDetail.call(shell, 1, 2);
  assert(Array.isArray(detail.entities) && detail.entities[0] === 'Guard (enemy)', 'hex detail exposes entity labels instead of raw entity objects');
  assert(Array.isArray(detail.objects) && detail.objects.join(', ') === 'Crate, door arch, Guard', 'hex detail exposes legacy object labels instead of raw object records');
  assert(detail.connection === 'door -> north_room (blocked, discovered)', 'hex detail formats legacy connection status for status-panel rendering');
  assert(detail.terrain === 'stone_floor (stone)', 'hex detail exposes legacy terrain labels instead of raw terrain keys');
  assert(detail.passability === 'Impassable (fixed)', 'hex detail exposes legacy passability language');
}

{
  const bus = new TestBus();
  const calls = [];
  const shell = {
    bus,
    _hideHexContextMenu() {},
    _emitCanonicalRoomChanged,
    _synchronizePartyOccupantsToRoom,
    _nextRoomTransitionId: () => 'transition-test-1',
    getActiveRoomActorRoster: () => [],
    _loadChatHistory() {},
    _loadRoomView() {},
    _clearRoomViewRetry() {},
    mapVisualState: {
      marker: 'test-connection',
      occupants: {
        party: [
          { occupant_id: 'pc-1', room_id: 'old_room', placement: { q: 0, r: 0 }, state: { hidden: false } },
          { occupant_id: 'pc-2', room_id: 'old_room', placement: { q: 1, r: 0 }, state: { hidden: false } },
        ],
      },
    },
    prefetchConnectedRoomContext() {
      calls.push(['prefetch']);
    },
    getVisualRooms() {
      return {
        target_room: {
          name: 'Target Room',
          image_url: '/room.png',
          terrain: { type: 'stone_floor' },
          lighting: 'dim',
          size_category: 'large',
        },
      };
    },
    getVisualOccupants() {
      return [
        { room_id: 'target_room', label: 'Merchant' },
        { room_id: 'other_room', label: 'Other' },
      ];
    },
    isVisualOccupantVisible(occupant) {
      return occupant.label === 'Merchant';
    },
    _setStateValue(key, value) {
      calls.push(['state', key, value]);
    },
    _syncActiveRoomEntities(roomId) {
      calls.push(['sync', roomId]);
    },
  };

  setActiveRoom.call(shell, 'target_room');

  const roomChanged = bus.events.find((event) => event.name === 'room:changed');
  const occupantsChanged = bus.events.find((event) => event.name === 'room:occupants-changed');
  assert(calls.some((call) => call[0] === 'sync' && call[1] === 'target_room'), 'setActiveRoom re-syncs active-room entities during transitions');
  assert(Array.isArray(roomChanged?.payload?.connections) && roomChanged.payload.connections.length === 1, 'setActiveRoom emits room-change payloads with canonical connections');
  assert(roomChanged?.payload?.room?.subtitle === 'stone floor | Lighting: dim | large', 'setActiveRoom emits legacy room subtitle metadata for room-transition surfaces');
  assert(Array.isArray(occupantsChanged?.payload?.occupants) && occupantsChanged.payload.occupants.length === 1, 'setActiveRoom re-broadcasts visible occupants for room-driven panels');
  assert(shell.mapVisualState.occupants.party.every((occupant) => occupant.room_id === 'target_room'), 'setActiveRoom rewrites party occupants to the destination room for room-cast consistency');
  assert(calls.some((call) => call[0] === 'prefetch'), 'setActiveRoom prefetches connected-room context during transitions');
}

{
  const shell = {
    state: { activeRoomId: 'state_room' },
    activeRoomId: null,
    mapVisualState: {
      map_meta: { active_room_id: 'visual_room' },
      topology: { rooms: { visual_room: {} } },
    },
    launchContext: { room_id: 'launch_room' },
    resolveActiveRoomId,
    _getStateValue,
  };

  const roomId = _getStateValue.call(shell, 'activeRoomId');
  assert(roomId === 'visual_room', 'state manager activeRoomId lookup resolves via authoritative map_meta without recursive overflow');
}

async function testDoorAction() {
  const bus = new TestBus();
  const calls = [];
  let rejected = false;
  const shell = {
    bus,
    dungeonData: { map_id: 'map-1' },
    gameCoordinator: {
      phaseManager: { stateVersion: 4 },
      api: {
        async sendAction(...args) {
          calls.push(args);
          if (rejected) throw { payload: { success: false, error: 'The door is not within reach.' } };
          return { success: true };
        },
      },
      applyAuthoritativeUpdate() {},
    },
    findLaunchPlayerEntity: () => ({ id: 'actor-1' }),
    resolveLaunchCharacterRuntimeContext: () => ({ instanceId: 'actor-1', characterId: 7 }),
    resolveCampaignId: () => 42,
    _getStateValue: () => null,
    guardGameplayMutation: () => false,
    canUseServerCombatApi: () => true,
    getEntityInstanceRef: () => null,
    loadRuntimeStateBundle: async (query) => calls.push(query),
    performCombatAction,
  };
  const door = {
    object_instance_id: 'door-1',
    passable: false,
    placement: { room_id: 'room-1', hex_id: 'cell-1', q: 1, r: 2 },
  };
  await toggleHexDoorObject.call(shell, door);
  assert(calls[0][0] === 'interact' && calls[0][1] === 'actor-1'
    && calls[0][2].interaction_type === 'open_door'
    && calls[0][2].door_hex_id === 'cell-1' && calls[0][3].target === 'door-1',
  'closed door click sends its hex and object identity to the action API');
  assert(calls[1].display_resolution === 14 && !shell._doorInteractionPending,
    'successful door interaction refreshes the map and releases the pending state');

  rejected = true;
  door.passable = true;
  await toggleHexDoorObject.call(shell, door);
  assert(calls[2][2].interaction_type === 'close_door' && calls.length === 3,
    'open door submits close and rejected actions do not refresh');
  assert(bus.events.at(-1)?.payload?.text === 'The door is not within reach.' && !shell._doorInteractionPending,
    'door rejection exposes the server reason and permits retry');
}

async function testAuthoritativeMovementPlacement() {
  const previousFetch = global.fetch;
  const bus = new TestBus();
  const calls = [];
  const entity = { id: 'hero', placement: { h3Index: '8e754e64992d6d0' } };
  const shell = {
    bus,
    resolveCampaignId: () => 42,
    getEntityInstanceRef: () => 'hero',
    getEntityH3: () => '8e754e64992d6d0',
    getEntityCharacterId: () => 7,
    resolveLaunchCharacterStateId: () => 7,
    findLaunchPlayerEntity: () => entity,
    canResyncCoordinatorForSelectedEntity: () => true,
    _setMovementPlanningFeedback() {},
    _syncSharedH14LevelButton() {},
    _buildClientMovementPath: (_entity, _q, _r, h3) => ({
      path: [h3],
      pathSteps: null,
    }),
    applyLocalEntityPlacement: (...args) => calls.push(args),
    _onNativeActorMovement: (...args) => calls.push(['scope-refresh', ...args]),
    _refreshNativeScopeAfterMovement: async () => calls.push(['authoritative-refresh']),
    syncCoordinatorStateFromServer: async (room) => calls.push(room),
    dungeonData: { map_id: 'dungeon-1' },
    mapVisualState: { map_meta: { h3_scope: { dungeon_id: 'dungeon-1' } } },
  };
  try {
    const startH3 = '8e754e64992d6d0';
    const targetH3 = '8e754e64992d6df';
    shell.canvas = {
      app: {
        findHexByCoords: () => ({
          roomHexData: { hex_id: targetH3, room_id: 'actual', q: 4, r: -1, is_visible: true },
        }),
        findHexByH3: (h3) => String(h3).startsWith('8e2aac') ? null : ({
          roomHexData: {
            hex_id: h3,
            room_id: 'actual',
            q: h3 === targetH3 ? 4 : 3,
            r: h3 === targetH3 ? -1 : 0,
          },
        }),
      },
    };
    global.fetch = async (url, options) => {
      const body = JSON.parse(options.body);
      return { ok: true, status: 200, json: async () => ({
        success: true,
        data: {
          moveId: body.moveId,
          actorId: 'hero',
          requestedTargetH3: targetH3,
          worldId: 'Forseti',
          levelId: 0,
          targetH3,
          path: [targetH3],
        },
      }) };
    };
    const result = await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2);
    const acceptedPlacement = calls.find((call) => (
      call[1] === 'actual' && call[2] === 4 && call[3] === -1 && call[4] === targetH3
    ));
    assert(result && Boolean(acceptedPlacement),
      'movement waits for the accepted H3 path before applying client-rendered coordinates');

    let requestBody = null;
    shell.resolveActiveRoomId = () => 'requested';
    let renderedHex = { hex_id: '8E754E64992D6DF', is_visible: true, h3_scope_passive: true };
    shell.canvas.app.findHexByCoords = () => ({ roomHexData: renderedHex });
    global.fetch = async (url, options) => {
      requestBody = JSON.parse(options.body);
      return { ok: true, json: async () => ({
        success: true,
        data: {
          moveId: requestBody.moveId,
          actorId: 'hero',
          requestedTargetH3: targetH3,
          worldId: 'Forseti',
          levelId: 0,
          targetH3,
          path: [targetH3],
        },
      }) };
    };
    assert(await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2),
      'visible neighboring native movement succeeds');
    assert.deepEqual(
      { actorId: requestBody.actorId, targetH3: requestBody.targetH3, path: requestBody.path },
      { actorId: 'hero', targetH3, path: [targetH3] },
      'native movement sends actor identity and the exact client route',
    );

    const unloadedTargetH3 = '8e2aacb258e659f';
    global.fetch = async (url, options) => {
      const body = JSON.parse(options.body);
      return { ok: true, status: 200, json: async () => ({
        success: true,
        data: {
          moveId: body.moveId,
          actorId: 'hero',
          requestedTargetH3: body.targetH3,
          worldId: 'Forseti',
          levelId: 0,
          targetH3: unloadedTargetH3,
          path: [body.targetH3, unloadedTargetH3],
        },
      }) };
    };
    assert(await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2)
      && shell._h3ForceRefresh
      && calls.some((call) => call[0] === 'authoritative-refresh'),
      'accepted layer transitions refresh from authoritative state when the final H3 is not rendered');
    shell._h3ScopeMapSwitchPending = false;
    shell._clearH3ScopePoll = () => {};
    shell._isH3ScopeLoading = () => false;
    shell.loadRuntimeStateBundle = async () => {
      const error = new Error('Runtime state request was superseded by a newer request.');
      error.code = 'runtime_state_superseded';
      throw error;
    };
    global.fetch = async (url, options) => {
      const body = JSON.parse(options.body);
      return { ok: true, status: 200, json: async () => ({
        success: true,
        data: {
          moveId: body.moveId,
          actorId: 'hero',
          requestedTargetH3: body.targetH3,
          worldId: 'Forseti',
          levelId: 0,
          targetH3,
          mapId: 'dungeon-2',
          path: [targetH3],
        },
      }) };
    };
    assert(await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2),
      'accepted cross-map movement is not turned into a failed move by a superseded visual refresh');
    shell.canResyncCoordinatorForSelectedEntity = () => false;
    await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2);
    const callsBeforeHidden = calls.length;
    requestBody = null;
    renderedHex = { hex_id: '8e754e64992d6df', is_visible: false };
    assert(!(await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2))
      && requestBody === null && calls.length === callsBeforeHidden,
    'hidden native cells cannot be submitted for movement');

    renderedHex = { hex_id: targetH3, is_visible: true };
    shell.mapVisualState = { map_meta: { h3_scope: { dungeon_id: 'dungeon-1' } } };
    global.fetch = async () => ({ ok: false, status: 422, json: async () => ({
      success: false, code: 'occupied', error: 'That destination is occupied.',
    }) });
    const rejected = await moveEntityWithinRoom.call(shell, entity, 'requested', 1, 2);
    assert(!rejected && calls.length === callsBeforeHidden
      && bus.events.at(-1)?.payload?.text.includes('That destination is occupied'),
      'rejected movement is surfaced without pre-applying client placement');
  } finally {
    global.fetch = previousFetch;
  }
}

testDoorAction().then(testAuthoritativeMovementPlacement).then(() => {
  console.log(`\nPassed: ${passed}`);
  console.log(`Failed: ${failed}`);
  if (failed > 0) process.exitCode = 1;
}).catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
