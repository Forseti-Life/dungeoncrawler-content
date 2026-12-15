/**
 * @file
 * Lightweight regressions for canonical map_visual_state bootstrap helpers.
 *
 * Run with:
 *   node tests/hexmap_visual_state_bootstrap_test.js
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

function extractFunctionExpressionSource(source, anchor, functionName) {
  const start = source.indexOf(anchor);
  if (start === -1) {
    const methodMatch = source.match(new RegExp(`(?:^|\\n)\\s*(?:async\\s+)?${functionName}\\s*\\(`));
    if (!methodMatch) {
      throw new Error(`Could not find v2 method: ${functionName}`);
    }
    const methodStart = methodMatch.index + methodMatch[0].lastIndexOf(functionName);
    return extractMethodSource(source, functionName, functionName, methodStart);
  }

  const functionStart = source.indexOf('function', start);
  if (functionStart === -1) {
    throw new Error(`Could not parse function expression: ${anchor}`);
  }

  let braceStart = -1;
  let parenDepth = 0;
  for (let index = functionStart; index < source.length; index++) {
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
    throw new Error(`Could not find function body for: ${anchor}`);
  }

  const header = source.slice(start, braceStart).trim();
  let depth = 0;
  for (let index = braceStart; index < source.length; index++) {
    const char = source[index];
    if (char === '{') {
      depth++;
    } else if (char === '}') {
      depth--;
      if (depth === 0) {
        const body = source.slice(braceStart + 1, index);
        const normalizedHeader = header
          .replace(/^[^:]+:\s*/, '')
          .replace(/^async function\s*/, `async function ${functionName}`)
          .replace(/^function\s*/, `function ${functionName}`);
        return `${normalizedHeader} {${body}}`;
      }
    }
  }

  throw new Error(`Could not find closing brace for function expression: ${anchor}`);
}

function extractMethodSource(source, anchor, functionName, startAt = -1) {
  const start = startAt >= 0 ? startAt : source.indexOf(anchor);
  if (start === -1) {
    throw new Error(`Could not find method anchor: ${anchor}`);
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
    throw new Error(`Could not find method body for: ${anchor}`);
  }

  const header = source.slice(start, braceStart).trim();
  const argsStart = header.indexOf('(');
  const argsEnd = header.lastIndexOf(')');
  if (argsStart === -1 || argsEnd === -1 || argsEnd < argsStart) {
    throw new Error(`Could not parse method signature: ${anchor}`);
  }

  const args = header.slice(argsStart + 1, argsEnd);
  const asyncPrefix = header.startsWith('async ') || source.slice(Math.max(0, start - 6), start) === 'async ' ? 'async ' : '';

  let depth = 0;
  for (let index = braceStart; index < source.length; index++) {
    const char = source[index];
    if (char === '{') {
      depth++;
    } else if (char === '}') {
      depth--;
      if (depth === 0) {
        const body = source.slice(braceStart + 1, index);
        return `${asyncPrefix}function ${functionName}(${args}) {${body}}`;
      }
    }
  }

  throw new Error(`Could not find closing brace for method: ${anchor}`);
}

function extractExportedFunctions(source) {
  const functions = [];
  const pattern = /export function ([A-Za-z0-9_]+)\s*\(/g;
  let match;
  while ((match = pattern.exec(source)) !== null) {
    const start = match.index;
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
    let depth = 0;
    for (let index = braceStart; index < source.length; index++) {
      if (source[index] === '{') depth++;
      if (source[index] === '}') {
        depth--;
        if (depth === 0) {
          functions.push(source.slice(start, index + 1).replace(/^export /, ''));
          pattern.lastIndex = index + 1;
          break;
        }
      }
    }
  }
  return functions.join('\n');
}

const projectionHelpersPath = path.resolve(__dirname, '../js/v2/shell/GameShellProjectionHelpers.js');
const projectionHelpersSource = fs.readFileSync(projectionHelpersPath, 'utf8');
const projectionFunctionsSource = extractExportedFunctions(projectionHelpersSource);
const chatPanelSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/panels/ChatPanel.js'), 'utf8');
const source = [
  '../js/v2/GameShell.js',
  '../js/v2/panels/PortraitPanel.js',
  '../js/v2/panels/RoomViewPanel.js',
  '../js/v2/panels/MerchantPanel.js',
  '../js/v2/systems/NavigationSystem.js',
  '../js/v2/shell/GameShellProjectionHelpers.js',
].map((file) => fs.readFileSync(path.resolve(__dirname, file), 'utf8')).join('\n');
const getVisualRoomsSource = extractFunctionExpressionSource(source, 'getVisualRooms: function () {', 'getVisualRooms');
const getPresentationObjectDefinitionsSource = extractFunctionExpressionSource(source, 'getPresentationObjectDefinitions: function () {', 'getPresentationObjectDefinitions');
const hasVisualOccupantsSource = extractFunctionExpressionSource(source, 'hasVisualOccupants: function () {', 'hasVisualOccupants');
const getVisualOccupantsSource = extractFunctionExpressionSource(source, 'getVisualOccupants: function () {', 'getVisualOccupants');
const isVisualOccupantVisibleSource = extractFunctionExpressionSource(source, 'isVisualOccupantVisible: function (occupant) {', 'isVisualOccupantVisible');
const getVisualConnectionsSource = extractFunctionExpressionSource(source, 'getVisualConnections: function () {', 'getVisualConnections');
const parseVisualHexIdSource = extractFunctionExpressionSource(source, 'parseVisualHexId: function (hexId) {', 'parseVisualHexId');
const getConnectionRoomIdSource = extractFunctionExpressionSource(source, 'getConnectionRoomId: function (connection, side) {', 'getConnectionRoomId');
const getConnectionHexSource = extractFunctionExpressionSource(source, 'getConnectionHex: function (connection, side) {', 'getConnectionHex');
const getEntitiesAtHexSource = extractFunctionExpressionSource(source, 'getEntitiesAtHex: function (q, r) {', 'getEntitiesAtHex');
const resolveActiveRoomIdSource = extractFunctionExpressionSource(source, 'resolveActiveRoomId: function () {', 'resolveActiveRoomId');
const getActiveRoomDataSource = extractFunctionExpressionSource(source, 'getActiveRoomData: function () {', 'getActiveRoomData');
const getActiveRoomHexSource = extractFunctionExpressionSource(source, 'getActiveRoomHex: function (q, r) {', 'getActiveRoomHex');
const buildActiveRoomOccupantSummarySource = extractFunctionExpressionSource(source, 'buildActiveRoomOccupantSummary: function () {', 'buildActiveRoomOccupantSummary');
const getObjectDefinitionSource = extractFunctionExpressionSource(source, 'getObjectDefinition: function (contentId) {', 'getObjectDefinition');
const buildObstacleMobilityProfileSource = extractFunctionExpressionSource(source, 'buildObstacleMobilityProfile: function (objectDefinition, metadata = {}, contentId = \'\') {', 'buildObstacleMobilityProfile');
const describeEntitiesAtHexSource = extractFunctionExpressionSource(source, 'describeEntitiesAtHex: function (q, r) {', 'describeEntitiesAtHex');
const describeConnectionAtHexSource = extractFunctionExpressionSource(source, 'describeConnectionAtHex: function (q, r) {', 'describeConnectionAtHex');
const getObjectLabelAtHexSource = extractFunctionExpressionSource(source, 'getObjectLabelAtHex: function (q, r) {', 'getObjectLabelAtHex');
const getObjectIdAtHexSource = extractFunctionExpressionSource(source, 'getObjectIdAtHex: function (q, r) {', 'getObjectIdAtHex');
const getObstacleMobilityAtHexSource = extractFunctionExpressionSource(source, 'getObstacleMobilityAtHex: function (q, r) {', 'getObstacleMobilityAtHex');
const resolveNavigationCapabilitiesSource = extractFunctionExpressionSource(source, 'resolveNavigationCapabilities: function (roomId) {', 'resolveNavigationCapabilities');
const loadRoomPortraitsPanelSource = extractMethodSource(source, 'loadRoomPortraitsPanel(roomId = null) {', 'loadRoomPortraitsPanel');
const buildRoomPortraitEntriesSource = extractMethodSource(source, 'buildRoomPortraitEntries(roomId = null) {', 'buildRoomPortraitEntries');
const buildRoomMerchantEntriesSource = extractMethodSource(source, 'buildRoomMerchantEntries(roomId = null) {', 'buildRoomMerchantEntries');
const buildMerchantEntriesFromOccupantsSource = extractMethodSource(source, '_buildMerchantEntriesFromOccupants(roomId, occupants = []) {', '_buildMerchantEntriesFromOccupants');
const executeDirectNavigateSource = extractMethodSource(source, 'async executeDirectNavigate(button) {', 'executeDirectNavigate');
const prefetchConnectedRoomContextSource = extractMethodSource(chatPanelSource, 'prefetchConnectedRoomContext(limit = 2) {', 'prefetchConnectedRoomContext');
const findLaunchPlayerEntitySource = extractFunctionExpressionSource(source, 'findLaunchPlayerEntity: function () {', 'findLaunchPlayerEntity');

const factory = new Function(`
${projectionFunctionsSource}
${getVisualRoomsSource}
${getPresentationObjectDefinitionsSource}
${hasVisualOccupantsSource}
${getVisualOccupantsSource}
${isVisualOccupantVisibleSource}
${getVisualConnectionsSource}
${parseVisualHexIdSource}
${getConnectionRoomIdSource}
${getConnectionHexSource}
${getEntitiesAtHexSource}
${resolveActiveRoomIdSource}
${getActiveRoomDataSource}
${getActiveRoomHexSource}
${buildActiveRoomOccupantSummarySource}
${getObjectDefinitionSource}
${buildObstacleMobilityProfileSource}
${describeEntitiesAtHexSource}
${describeConnectionAtHexSource}
${getObjectLabelAtHexSource}
${getObjectIdAtHexSource}
${getObstacleMobilityAtHexSource}
${resolveNavigationCapabilitiesSource}
${loadRoomPortraitsPanelSource}
${buildRoomPortraitEntriesSource}
${buildRoomMerchantEntriesSource}
${buildMerchantEntriesFromOccupantsSource}
${executeDirectNavigateSource}
${prefetchConnectedRoomContextSource}
${findLaunchPlayerEntitySource}
return {
  getVisualRooms,
  getPresentationObjectDefinitions,
  hasVisualOccupants,
  getVisualOccupants,
  isVisualOccupantVisible,
  getVisualConnections,
  parseVisualHexId,
  getConnectionRoomId,
  getConnectionHex,
  getEntitiesAtHex,
  resolveActiveRoomId,
  getActiveRoomData,
  getActiveRoomHex,
  buildActiveRoomOccupantSummary,
  getObjectDefinition,
  buildObstacleMobilityProfile,
  describeEntitiesAtHex,
  describeConnectionAtHex,
  getObjectLabelAtHex,
  getObjectIdAtHex,
  getObstacleMobilityAtHex,
  resolveNavigationCapabilities,
  loadRoomPortraitsPanel,
  buildRoomPortraitEntries,
  buildRoomMerchantEntries,
  _buildMerchantEntriesFromOccupants,
  executeDirectNavigate,
  prefetchConnectedRoomContext,
  findLaunchPlayerEntity
};
`);

const methods = factory();

console.log('\n=== Hexmap canonical visual-state bootstrap ===');

{
  const makeEntity = (label, payload, q, r) => ({
    label,
    dcStatePayload: payload,
    dcCharacterId: payload?.state?.metadata?.campaign_character_id || 0,
    getComponent(name) {
      if (name === 'PositionComponent') {
        return { q, r };
      }
      if (name === 'CombatComponent') {
        return null;
      }
      return null;
    },
  });
  const npc = makeEntity('Marta', {
    entity_type: 'npc',
    state: { metadata: { team: 'neutral', campaign_character_id: 415 } },
  }, 3, 0);
  const pc = makeEntity('Burasco', {
    entity_type: 'player_character',
    state: { metadata: { team: 'player', campaign_character_id: 417 } },
  }, 0, 0);
  const context = {
    launchContext: { start_q: 0, start_r: 0 },
    resolveLaunchCharacterStateId: () => 417,
    entityManager: {
      getEntitiesWith(...components) {
        assert(components.length === 1 && components[0] === 'PositionComponent', 'Launch-player lookup does not require combat components');
        return [npc, pc];
      },
    },
  };

  assert(methods.findLaunchPlayerEntity.call(context) === pc, 'Launch-player lookup finds social-room player entities without CombatComponent');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      occupants: {
        party: [
          {
            room_id: 'visual-room',
            occupant_type: 'player_character',
            label: 'Keith',
          },
        ],
        entities: [
          {
            room_id: 'visual-room',
            occupant_type: 'npc',
            label: 'Hidden Guard',
            visible: false,
            state: { hidden: true },
          },
          {
            room_id: 'visual-room',
            occupant_type: 'npc',
            label: 'Town Guard',
          },
          {
            room_id: 'visual-room',
            occupant_type: 'creature',
            label: 'Wolf',
          },
        ],
      },
    },
    dungeonData: {
      entities: [
        {
          entity_type: 'npc',
          placement: { room_id: 'visual-room', hex: { q: 1, r: 1 } },
          state: { metadata: { display_name: 'Legacy Guard' } },
          entity_ref: { content_id: 'legacy_guard' },
        },
      ],
    },
  };

  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);

  const summary = methods.buildActiveRoomOccupantSummary.call(context);

  assert(summary === 'Party present: Keith. NPCs present: Town Guard. Other creatures present: Wolf', 'Active room occupant summary prefers canonical visual occupants over payload entities');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      occupants: {
        entities: [
          {
            room_id: 'visual-room',
            occupant_type: 'npc',
            label: 'Hidden Guard',
            visible: false,
            state: { hidden: true },
          },
        ],
      },
    },
    dungeonData: {
      entities: [
        {
          entity_type: 'npc',
          placement: { room_id: 'visual-room', hex: { q: 1, r: 1 } },
          state: { metadata: { display_name: 'Legacy Guard' } },
          entity_ref: { content_id: 'legacy_guard' },
        },
      ],
    },
  };

  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);

  const summary = methods.buildActiveRoomOccupantSummary.call(context);

  assert(summary === '', 'Active room occupant summary only reflects canonical visible occupants');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      occupants: {
        entities: [
          {
            room_id: 'visual-room',
            occupant_type: 'npc',
            label: 'Detected Sneak',
            visible: true,
            state: { hidden: true, detected: true },
          },
          {
            room_id: 'visual-room',
            occupant_type: 'npc',
            label: 'Still Hidden',
            visible: false,
            state: { hidden: true },
          },
        ],
      },
    },
    dungeonData: {
      navigation_capabilities: [
        {
          connection_id: 'door-a-b',
          origin_room_id: 'visual-room',
          target_room_id: 'next-room',
          target_room_name: 'Next Room',
          target_h3_index_res14: '8c2a100d2b4ffff',
          world_id: 'world-1',
          target_level_id: 1,
          type: 'door',
          available: true,
          blocked_reason: null,
          is_discovered: true,
          is_passable: true,
          origin_hex: { q: 2, r: 3 },
          target_hex: { q: 7, r: 8 },
        },
      ],
    },
  };

  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);

  const summary = methods.buildActiveRoomOccupantSummary.call(context);

  assert(summary === 'NPCs present: Detected Sneak', 'Active room occupant summary shows detected hidden occupants but suppresses undetected hidden occupants');
}

{
  const context = {
    mapVisualState: {
      map_meta: { active_room_id: 'visual-room' },
      topology: {
        rooms: {
          'visual-room': { room_id: 'visual-room', name: 'Visual Room', hexes: [] },
        },
      },
    },
    dungeonData: {
      active_room_id: 'legacy-room',
      rooms: {
        'legacy-room': { room_id: 'legacy-room', name: 'Legacy Room', hexes: [] },
      },
    },
    launchContext: { room_id: 'launch-room' },
    stateManager: {
      get(key) {
        return key === 'activeRoomId' ? null : undefined;
      },
    },
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const roomId = methods.resolveActiveRoomId.call(context);
  const room = methods.getActiveRoomData.call(context);

  assert(roomId === 'visual-room', 'Active room resolution prefers canonical map_visual_state');
  assert(room?.name === 'Visual Room', 'Active room data prefers canonical visual room payload');
}

{
  const context = {
    mapVisualState: {},
    _missingNavigationExitsWarnings: new Set(),
    dungeonData: {
      active_room_id: 'legacy-room',
      rooms: {
        'legacy-room': { room_id: 'legacy-room', name: 'Legacy Room', hexes: [] },
      },
    },
    launchContext: {},
    stateManager: {
      get() {
        return null;
      },
    },
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const roomId = methods.resolveActiveRoomId.call(context);
  const room = methods.getActiveRoomData.call(context);

  assert(roomId === null, 'Active room resolution ignores legacy payload room ids when canonical topology is absent');
  assert(room === null, 'Active room data does not fall back to legacy payload rooms');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      topology: {
        rooms: {
          'visual-room': {
            room_id: 'visual-room',
            name: 'Visual Room',
            hexes: [
              {
                q: 5,
                r: 6,
                objects: [
                  {
                    object_id: 'brazier',
                  },
                ],
              },
            ],
          },
        },
      },
      presentation: {
        object_definitions: {
          brazier: {
            object_id: 'brazier',
            label: 'Bronze Brazier',
          },
        },
      },
    },
    dungeonData: {},
    entityManager: null,
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getActiveRoomData = methods.getActiveRoomData.bind(context);
  context.getActiveRoomHex = methods.getActiveRoomHex.bind(context);
  context.getPresentationObjectDefinitions = methods.getPresentationObjectDefinitions.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);
  context.getEntitiesAtHex = () => [];

  const label = methods.getObjectLabelAtHex.call(context, 5, 6);
  const objectId = methods.getObjectIdAtHex.call(context, 5, 6);

  assert(label === 'Bronze Brazier', 'Object labels prefer canonical room hex objects and presentation definitions');
  assert(objectId === 'brazier', 'Object ids resolve from canonical room hex objects before payload fallback');
}

{
  const context = {
    activeRoomId: 'visual-room',
    stateManager: { get() { return null; } },
    launchContext: {},
    dungeonData: {
      entities: [
        {
          entity_type: 'npc',
          placement: { room_id: 'visual-room', hex: { q: 5, r: 6 } },
          state: { metadata: { display_name: 'Legacy Guard' } },
          entity_ref: { content_id: 'legacy_guard' },
        },
      ],
    },
    entityManager: null,
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getActiveRoomData = methods.getActiveRoomData.bind(context);
  context.getActiveRoomHex = methods.getActiveRoomHex.bind(context);
  context.getPresentationObjectDefinitions = methods.getPresentationObjectDefinitions.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);
  context.getEntitiesAtHex = () => [];

  const label = methods.getObjectLabelAtHex.call(context, 5, 6);
  const objectId = methods.getObjectIdAtHex.call(context, 5, 6);

  assert(label === null, 'Object labels do not treat payload NPC occupants as obstacle objects');
  assert(objectId === null, 'Object ids do not consult payload entities when canonical room objects are absent');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      topology: {
        rooms: {
          'visual-room': {
            room_id: 'visual-room',
            name: 'Visual Room',
            hexes: [
              {
                q: 8,
                r: 1,
                objects: [
                  {
                    object_id: 'stone_wall',
                    category: 'obstacle',
                  },
                ],
              },
            ],
          },
        },
      },
      presentation: {
        object_definitions: {
          stone_wall: {
            object_id: 'stone_wall',
            category: 'obstacle',
            movement: {
              passable: false,
              blocks_movement: true,
            },
          },
        },
      },
    },
    dungeonData: {
      navigation_capabilities: [
        {
          connection_id: 'door-a-b',
          origin_room_id: 'visual-room',
          target_room_id: 'next-room',
          target_room_name: 'Next Room',
          target_h3_index_res14: '8c2a100d2b4ffff',
          world_id: 'world-1',
          target_level_id: 1,
          type: 'door',
          available: true,
          blocked_reason: null,
          is_discovered: true,
          is_passable: true,
          origin_hex: { q: 2, r: 3 },
          target_hex: { q: 7, r: 8 },
        },
      ],
    },
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getActiveRoomData = methods.getActiveRoomData.bind(context);
  context.getActiveRoomHex = methods.getActiveRoomHex.bind(context);
  context.getPresentationObjectDefinitions = methods.getPresentationObjectDefinitions.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);
  context.buildObstacleMobilityProfile = methods.buildObstacleMobilityProfile.bind(context);

  const profile = methods.getObstacleMobilityAtHex.call(context, 8, 1);

  assert(profile?.passable === false && profile?.movable === false, 'Obstacle mobility falls back to canonical room objects and presentation movement data');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      topology: {
        rooms: {
          'visual-room': {
            room_id: 'visual-room',
            name: 'Visual Room',
            hexes: [
              {
                q: 1,
                r: 2,
                objects: [
                  {
                    object_id: 'statue',
                    type: 'statue',
                    blocks_movement: true,
                  },
                ],
              },
            ],
          },
        },
      },
      presentation: {
        object_definitions: {
          statue: {
            object_id: 'statue',
            label: 'Stone Statue',
          },
        },
      },
    },
    dungeonData: {},
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getActiveRoomData = methods.getActiveRoomData.bind(context);
  context.getActiveRoomHex = methods.getActiveRoomHex.bind(context);
  context.getPresentationObjectDefinitions = methods.getPresentationObjectDefinitions.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);
  context.buildObstacleMobilityProfile = methods.buildObstacleMobilityProfile.bind(context);

  const profile = methods.getObstacleMobilityAtHex.call(context, 1, 2);

  assert(profile?.passable === false, 'Obstacle mobility respects inline canonical room-object blocking flags');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {},
    dungeonData: {
      entities: [
        {
          entity_type: 'obstacle',
          placement: { room_id: 'visual-room', hex: { q: 8, r: 1 } },
          entity_ref: { content_id: 'legacy-wall' },
          state: { metadata: { is_wall: true } },
        },
      ],
    },
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getActiveRoomData = methods.getActiveRoomData.bind(context);
  context.getActiveRoomHex = methods.getActiveRoomHex.bind(context);
  context.getPresentationObjectDefinitions = methods.getPresentationObjectDefinitions.bind(context);
  context.getObjectDefinition = methods.getObjectDefinition.bind(context);
  context.buildObstacleMobilityProfile = methods.buildObstacleMobilityProfile.bind(context);

  const profile = methods.getObstacleMobilityAtHex.call(context, 8, 1);

  assert(profile === null, 'Obstacle mobility does not fall back to legacy payload obstacles when canonical room objects are absent');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      topology: {
        connections: [
          {
            connection_id: 'door-a-b',
            from_room_id: 'visual-room',
            to_room_id: 'next-room',
            from_hex_id: 'visual-room:2:3',
            to_hex_id: 'next-room:0:0',
            type: 'door',
            is_passable: true,
            is_discovered: true,
          },
        ],
      },
    },
  };

  context.getVisualConnections = methods.getVisualConnections.bind(context);
  context.parseVisualHexId = methods.parseVisualHexId.bind(context);
  context.getConnectionRoomId = methods.getConnectionRoomId.bind(context);
  context.getConnectionHex = methods.getConnectionHex.bind(context);
  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const description = methods.describeConnectionAtHex.call(context, 2, 3);
  assert(description === 'door -> next-room (passable, discovered)', 'Connection hover details resolve from canonical visual hex ids');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      topology: {
        rooms: {
          'visual-room': { room_id: 'visual-room', name: 'Visual Room', entry_hex: { q: 2, r: 3 } },
          'next-room': { room_id: 'next-room', name: 'Next Room', entry_hex: { q: 7, r: 8 } },
        },
        connections: [
          {
            connection_id: 'door-a-b',
            from_room_id: 'visual-room',
            to_room_id: 'next-room',
            from_hex_id: 'visual-room:2:3',
            to_hex_id: 'next-room:7:8',
            type: 'door',
            is_passable: true,
            is_discovered: true,
          },
        ],
      },
    },
    dungeonData: {
      navigation_capabilities: [
        {
          connection_id: 'door-a-b',
          origin_room_id: 'visual-room',
          target_room_id: 'next-room',
          target_room_name: 'Next Room',
          target_h3_index_res14: '8c2a100d2b4ffff',
          world_id: 'world-1',
          target_level_id: 1,
          type: 'door',
          available: true,
          blocked_reason: null,
          is_discovered: true,
          is_passable: true,
          origin_hex: { q: 2, r: 3 },
          target_hex: { q: 7, r: 8 },
        },
      ],
    },
  };

  context.getVisualRooms = methods.getVisualRooms.bind(context);
  context.getVisualConnections = methods.getVisualConnections.bind(context);
  context.parseVisualHexId = methods.parseVisualHexId.bind(context);
  context.getConnectionRoomId = methods.getConnectionRoomId.bind(context);
  context.getConnectionHex = methods.getConnectionHex.bind(context);
  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const capabilities = methods.resolveNavigationCapabilities.call(context);

  assert(capabilities.length === 1, 'Navigation capabilities are sourced from campaign navigation service payload');
  assert(capabilities[0]?.target_room_id === 'next-room', 'Navigation capability keeps the authoritative target room');
  assert(capabilities[0]?.origin_hex?.q === 2 && capabilities[0]?.target_hex?.r === 8, 'Navigation capability keeps authoritative endpoint hex coordinates');
}

{
  const context = {
    activeRoomId: 'stale-room',
    mapVisualState: {
      map_meta: { active_room_id: 'visual-room' },
      topology: { rooms: { 'visual-room': { room_id: 'visual-room', name: 'Visual Room' } } },
    },
    dungeonData: {
      navigation_capabilities: [
        {
          connection_id: 'door-a-b',
          origin_room_id: 'visual-room',
          target_room_id: 'next-room',
          target_room_name: 'Next Room',
          target_h3_index_res14: '8c2a100d2b4ffff',
          world_id: 'world-1',
          target_level_id: 1,
          type: 'door',
          available: true,
          blocked_reason: null,
          is_discovered: true,
          is_passable: true,
          origin_hex: { q: 2, r: 3 },
          target_hex: { q: 7, r: 8 },
        },
      ],
    },
  };

  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);
  context.getConnectionHex = methods.getConnectionHex.bind(context);

  const capabilities = methods.resolveNavigationCapabilities.call(context);

  assert(capabilities.length === 1, 'Navigation capabilities use the authoritative active room from canonical visual state');
  assert(capabilities[0]?.origin_room_id === 'visual-room', 'Navigation capability filtering honors authoritative server room identity over stale local room state');
}

{
  const context = {
    activeRoomId: 'legacy-room',
    mapVisualState: {},
    _missingNavigationExitsWarnings: new Set(),
    dungeonData: {
      connections: [
        {
          connection_id: 'legacy-door',
          from_room: 'legacy-room',
          to_room: 'legacy-next',
          from_hex: { q: 4, r: 5 },
          to_hex: { q: 6, r: 7 },
          type: 'door',
          is_passable: true,
          is_discovered: true,
        },
      ],
    },
  };

  context.getVisualConnections = methods.getVisualConnections.bind(context);
  context.parseVisualHexId = methods.parseVisualHexId.bind(context);
  context.getConnectionRoomId = methods.getConnectionRoomId.bind(context);
  context.getConnectionHex = methods.getConnectionHex.bind(context);
  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const description = methods.describeConnectionAtHex.call(context, 4, 5);
  const capabilities = methods.resolveNavigationCapabilities.call(context);

  assert(description === null, 'Connection hover details ignore legacy payload connections when canonical topology is absent');
  assert(Array.isArray(capabilities) && capabilities.length === 0, 'Navigation capabilities no longer fall back to legacy room/hex connections');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      occupants: {
        party: [],
        entities: [
          {
            occupant_id: 'occ-1',
            occupant_type: 'npc',
            content_id: 'archivist',
            room_id: 'visual-room',
            placement: { q: 1, r: 2 },
            label: 'Archivist',
            presentation: { badge: 'ally' },
          },
        ],
      },
    },
    dungeonData: {},
    entityManager: null,
  };

  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.getEntitiesAtHex = () => [];
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const labels = methods.describeEntitiesAtHex.call(context, 1, 2);
  assert(Array.isArray(labels) && labels[0] === 'Archivist (ally)', 'Hex entity descriptions prefer canonical occupants before raw payload fallback');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {
      occupants: {
        party: [],
        entities: [
          {
            occupant_id: 'occ-hidden',
            occupant_type: 'npc',
            content_id: 'hidden_sneak',
            room_id: 'visual-room',
            placement: { q: 1, r: 2 },
            label: 'Hidden Sneak',
            visible: false,
            state: { hidden: true },
            presentation: { badge: 'enemy' },
          },
          {
            occupant_id: 'occ-detected',
            occupant_type: 'npc',
            content_id: 'detected_sneak',
            room_id: 'visual-room',
            placement: { q: 1, r: 2 },
            label: 'Detected Sneak',
            visible: true,
            state: { hidden: true, detected: true },
            presentation: { badge: 'enemy' },
          },
        ],
      },
    },
    dungeonData: {},
    entityManager: null,
  };

  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.getEntitiesAtHex = () => [];
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const labels = methods.describeEntitiesAtHex.call(context, 1, 2);
  assert(Array.isArray(labels) && labels.length === 1 && labels[0] === 'Detected Sneak (enemy)', 'Hex entity descriptions honor hidden/detected canonical occupant visibility');
}

{
  const context = {
    activeRoomId: 'visual-room',
    mapVisualState: {},
    dungeonData: {
      entities: [
        {
          entity_type: 'npc',
          placement: { room_id: 'visual-room', hex: { q: 1, r: 2 } },
          entity_ref: { content_id: 'legacy_guard' },
          state: { metadata: { display_name: 'Legacy Guard' } },
        },
      ],
    },
    entityManager: null,
  };

  context.hasVisualOccupants = methods.hasVisualOccupants.bind(context);
  context.getVisualOccupants = methods.getVisualOccupants.bind(context);
  context.isVisualOccupantVisible = methods.isVisualOccupantVisible.bind(context);
  context.getEntitiesAtHex = () => [];
  context.resolveActiveRoomId = methods.resolveActiveRoomId.bind(context);

  const labels = methods.describeEntitiesAtHex.call(context, 1, 2);
  assert(Array.isArray(labels) && labels.length === 0, 'Hex entity descriptions do not fall back to legacy payload entities');
}

{
  const panel = {
    elements: {
      npcPortraitsPanel: {},
      npcPortraitsName: { textContent: '' },
      npcPortraitsMeta: { textContent: '' },
      npcPortraitsStatus: { textContent: '' },
      npcPortraitsPlaceholderText: { textContent: '' },
      npcPortraitsGrid: {
        innerHTML: '',
        hidden: false,
        children: [],
        closest() {
          return null;
        },
      },
    },
    stateManager: {
      hexmap: {
        dungeonData: {
          rooms: {
            room_a: {
              room_id: 'room_a',
              name: 'Payload Room Name',
            },
          },
        },
        getVisualRooms() {
          return {
            room_a: {
              room_id: 'room_a',
              name: 'Canonical Room Name',
            },
          };
        },
        resolveActiveRoomId() {
          return 'room_a';
        },
      },
    },
    buildRoomPortraitEntries() {
      return [];
    },
    formatPortraitsMeta(room, count) {
      return `${room?.name || 'unknown'}:${count}`;
    },
  };

  panel._el = panel.elements;
  methods.loadRoomPortraitsPanel.call(panel);

  assert(panel.elements.npcPortraitsName.textContent === 'Canonical Room Name', 'Portrait panel prefers canonical room names');
  assert(panel.elements.npcPortraitsMeta.textContent === 'Canonical Room Name:0', 'Portrait panel meta uses canonical room data');
}

{
  const panel = {
    elements: {
      npcPortraitsPanel: {},
      npcPortraitsName: { textContent: '' },
      npcPortraitsMeta: { textContent: '' },
      npcPortraitsStatus: { textContent: '' },
    },
    stateManager: {
      hexmap: {
        dungeonData: {
          rooms: {
            legacy_room: { room_id: 'legacy_room', name: 'Legacy Room' },
          },
        },
        getVisualRooms() {
          return {};
        },
        resolveActiveRoomId() {
          return 'legacy_room';
        },
        getActiveRoomData() {
          return null;
        },
      },
    },
    buildRoomPortraitEntries() {
      return [];
    },
    formatPortraitsMeta(room, count) {
      return `${room?.name || 'unknown'}:${count}`;
    },
  };

  panel._el = panel.elements;
  methods.loadRoomPortraitsPanel.call(panel);

  assert(panel.elements.npcPortraitsName.textContent === 'Current room', 'Portrait panel does not revive legacy payload-only room names');
  assert(panel.elements.npcPortraitsMeta.textContent === 'unknown:0', 'Portrait panel meta stays empty-state when canonical room data is absent');
}

{
  const warmedChats = [];
  const warmedViews = [];
  const panel = {
    stateManager: {
      hexmap: {
        characterData: { id: 42 },
        dungeonData: { connections: [] },
        resolveCampaignId() {
          return 77;
        },
        resolveActiveRoomId() {
          return 'room_a';
        },
        getVisualConnections() {
          return [
            { from_room_id: 'room_a', to_room_id: 'room_b', is_passable: true },
            { from_room_id: 'room_c', to_room_id: 'room_a', is_passable: true },
          ];
        },
        getConnectionRoomId(connection, side) {
          return side === 'from' ? connection.from_room_id : connection.to_room_id;
        },
      },
    },
    fetchRoomChatHistoryForContext(context) {
      warmedChats.push(context);
      return Promise.resolve();
    },
    bus: {
      emit(event, payload) {
        if (event === 'room:view-prefetch-requested') {
          warmedViews.push(payload);
        }
      },
    },
  };

  methods.prefetchConnectedRoomContext.call(panel, 2);

  assert(warmedChats.length === 2, 'Connected-room prefetch warms chat context for canonical-only adjacent rooms');
  assert(warmedChats.some((entry) => entry.roomId === 'room_b' && entry.campaignId === 77 && entry.characterId === 42), 'Connected-room prefetch includes outgoing canonical neighbors');
  assert(warmedChats.some((entry) => entry.roomId === 'room_c' && entry.campaignId === 77 && entry.characterId === 42), 'Connected-room prefetch includes incoming canonical neighbors');
  assert(warmedViews.length === 2, 'Connected-room prefetch warms room views for canonical-only adjacent rooms');
  assert(warmedViews.some((entry) => entry.campaignId === 77 && entry.roomId === 'room_b'), 'Connected-room prefetch warms outgoing canonical room views');
  assert(warmedViews.some((entry) => entry.campaignId === 77 && entry.roomId === 'room_c'), 'Connected-room prefetch warms incoming canonical room views');
}

// ── Portrait panel — canonical occupant cutover ──────────────────────────────

{
  // PC and NPC occupants are returned for the matching room from canonical state.
  const context = {
    stateManager: {
      hexmap: {
        mapVisualState: {
          occupants: {
            party: [
              {
                occupant_id: 'pc-1',
                occupant_type: 'player_character',
                content_id: 'hero',
                room_id: 'room-a',
                label: 'Hero',
                visible: true,
                presentation: { portrait_url: 'https://example.com/hero.png', role: '', is_merchant: false },
              },
            ],
            entities: [
              {
                occupant_id: 'npc-1',
                occupant_type: 'npc',
                content_id: 'guard',
                room_id: 'room-a',
                label: 'Guard',
                visible: true,
                presentation: { portrait_url: null, role: 'guard', is_merchant: false },
              },
              {
                occupant_id: 'npc-2',
                occupant_type: 'npc',
                content_id: 'shadow',
                room_id: 'room-b',
                label: 'Shadow',
                visible: true,
                presentation: { portrait_url: null, role: '', is_merchant: false },
              },
            ],
          },
        },
        hasVisualOccupants: methods.hasVisualOccupants,
        getVisualOccupants: methods.getVisualOccupants,
        isVisualOccupantVisible: methods.isVisualOccupantVisible,
        getObjectDefinition() { return null; },
        resolveActiveRoomId() { return 'room-a'; },
      },
    },
  };

  const entries = methods.buildRoomPortraitEntries.call(context, 'room-a');
  assert(entries.length === 2, 'Portrait entries includes PC and NPC from active room');
  const pc = entries.find((e) => e.entityId === 'pc-1');
  const npc = entries.find((e) => e.entityId === 'npc-1');
  assert(pc?.kind === 'PC', 'PC occupant mapped to PC kind');
  assert(npc?.kind === 'NPC', 'NPC occupant mapped to NPC kind');
  assert(pc?.portraitUrl === 'https://example.com/hero.png', 'Portrait URL sourced from canonical presentation');
  assert(npc?.summary === 'guard', 'NPC role sourced from canonical presentation.role');
  assert(entries[0].kind === 'PC', 'PCs sorted before NPCs in portrait entries');
}

{
  // Occupants from a different room are excluded.
  const context = {
    stateManager: {
      hexmap: {
        mapVisualState: {
          occupants: {
            party: [],
            entities: [
              {
                occupant_id: 'npc-other',
                occupant_type: 'npc',
                content_id: 'traveler',
                room_id: 'room-b',
                label: 'Traveler',
                visible: true,
                presentation: { portrait_url: null, role: '', is_merchant: false },
              },
            ],
          },
        },
        hasVisualOccupants: methods.hasVisualOccupants,
        getVisualOccupants: methods.getVisualOccupants,
        isVisualOccupantVisible: methods.isVisualOccupantVisible,
        getObjectDefinition() { return null; },
        resolveActiveRoomId() { return 'room-a'; },
      },
    },
  };

  const entries = methods.buildRoomPortraitEntries.call(context, 'room-a');
  assert(entries.length === 0, 'Occupants in other rooms excluded from portrait entries');
}

{
  // Hidden occupants (visible: false) are excluded.
  const context = {
    stateManager: {
      hexmap: {
        mapVisualState: {
          occupants: {
            party: [],
            entities: [
              {
                occupant_id: 'npc-hidden',
                occupant_type: 'npc',
                content_id: 'ghost',
                room_id: 'room-a',
                label: 'Ghost',
                visible: false,
                state: { hidden: true },
                presentation: { portrait_url: null, role: '', is_merchant: false },
              },
            ],
          },
        },
        hasVisualOccupants: methods.hasVisualOccupants,
        getVisualOccupants: methods.getVisualOccupants,
        isVisualOccupantVisible: methods.isVisualOccupantVisible,
        getObjectDefinition() { return null; },
        resolveActiveRoomId() { return 'room-a'; },
      },
    },
  };

  const entries = methods.buildRoomPortraitEntries.call(context, 'room-a');
  assert(entries.length === 0, 'Hidden occupants excluded from portrait entries');
}

// ── Merchant panel — canonical is_merchant cutover ───────────────────────────

{
  // Merchant occupants (is_merchant: true) are returned; non-merchants are excluded.
  const context = {
    stateManager: {
      hexmap: {
        mapVisualState: {
          occupants: {
            party: [],
            entities: [
              {
                occupant_id: 'npc-merchant',
                occupant_type: 'npc',
                content_id: 'blacksmith',
                room_id: 'room-a',
                label: 'Anvil',
                visible: true,
                presentation: { portrait_url: 'https://example.com/anvil.png', role: 'blacksmith', is_merchant: true },
              },
              {
                occupant_id: 'npc-guard',
                occupant_type: 'npc',
                content_id: 'guard',
                room_id: 'room-a',
                label: 'Guard',
                visible: true,
                presentation: { portrait_url: null, role: 'guard', is_merchant: false },
              },
            ],
          },
        },
        hasVisualOccupants: methods.hasVisualOccupants,
        getVisualOccupants: methods.getVisualOccupants,
        isVisualOccupantVisible: methods.isVisualOccupantVisible,
        resolveActiveRoomId() { return 'room-a'; },
      },
    },
  };

  context._cachedOccupants = context.stateManager.hexmap.mapVisualState.occupants.entities;
  context._buildMerchantEntriesFromOccupants = methods._buildMerchantEntriesFromOccupants;
  context.renderMerchantPanel = () => {};
  const entries = methods.buildRoomMerchantEntries.call(context, 'room-a');
  assert(entries.length === 1, 'Merchant panel returns only is_merchant occupants');
  assert(entries[0].entityId === 'npc-merchant', 'Correct merchant occupant returned');
  assert(entries[0].name === 'Anvil', 'Merchant name sourced from canonical label');
  assert(entries[0].summary === 'blacksmith', 'Merchant summary sourced from canonical presentation.role');
  assert(entries[0].portraitUrl === 'https://example.com/anvil.png', 'Merchant portrait URL from canonical presentation');
}

{
  // No merchants in room returns empty array.
  const context = {
    stateManager: {
      hexmap: {
        mapVisualState: {
          occupants: {
            party: [],
            entities: [
              {
                occupant_id: 'npc-guard',
                occupant_type: 'npc',
                content_id: 'guard',
                room_id: 'room-a',
                label: 'Guard',
                visible: true,
                presentation: { portrait_url: null, role: 'guard', is_merchant: false },
              },
            ],
          },
        },
        hasVisualOccupants: methods.hasVisualOccupants,
        getVisualOccupants: methods.getVisualOccupants,
        isVisualOccupantVisible: methods.isVisualOccupantVisible,
        resolveActiveRoomId() { return 'room-a'; },
      },
    },
  };

  context._cachedOccupants = context.stateManager.hexmap.mapVisualState.occupants.entities;
  context._buildMerchantEntriesFromOccupants = methods._buildMerchantEntriesFromOccupants;
  context.renderMerchantPanel = () => {};
  const entries = methods.buildRoomMerchantEntries.call(context, 'room-a');
  assert(entries.length === 0, 'Merchant panel returns empty when no merchants in room');
}

{
  // Merchant in different room is excluded.
  const context = {
    stateManager: {
      hexmap: {
        mapVisualState: {
          occupants: {
            party: [],
            entities: [
              {
                occupant_id: 'npc-far-merchant',
                occupant_type: 'npc',
                content_id: 'trader',
                room_id: 'room-b',
                label: 'Trader',
                visible: true,
                presentation: { portrait_url: null, role: 'trader', is_merchant: true },
              },
            ],
          },
        },
        hasVisualOccupants: methods.hasVisualOccupants,
        getVisualOccupants: methods.getVisualOccupants,
        isVisualOccupantVisible: methods.isVisualOccupantVisible,
        resolveActiveRoomId() { return 'room-a'; },
      },
    },
  };

  context._cachedOccupants = context.stateManager.hexmap.mapVisualState.occupants.entities;
  context._buildMerchantEntriesFromOccupants = methods._buildMerchantEntriesFromOccupants;
  context.renderMerchantPanel = () => {};
  const entries = methods.buildRoomMerchantEntries.call(context, 'room-a');
  assert(entries.length === 0, 'Merchant in different room excluded from merchant panel');
}

{
  const context = { parseVisualHexId: methods.parseVisualHexId };
  const hex = methods.getConnectionHex.call(context, {
    from_hex_id: '8e754e64992d6df',
    from: { room_id: 'room-a', q: 2, r: -1 },
  }, 'from');
  assert(hex?.q === 2 && hex?.r === -1, 'connection coordinates do not depend on parsing H3 cell IDs');
}

console.log('\n============================================');
console.log(`Passed: ${passed}`);
console.log(`Failed: ${failed}`);

if (failed > 0) {
  process.exit(1);
}
