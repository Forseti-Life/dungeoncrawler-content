/**
 * @file
 * Lightweight regression tests for the hexmap room-chat context helpers.
 *
 * Run with:
 *   node tests/hexmap_chat_context_test.js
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

function extractMethodSource(source, signature, startAt = -1) {
  const start = startAt >= 0 ? startAt : source.indexOf(signature);
  if (start === -1) {
    throw new Error(`Could not find method signature: ${signature}`);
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
    throw new Error(`Could not find opening brace for: ${signature}`);
  }

  let depth = 0;
  const header = source.slice(start, braceStart).trim().replace(/^async\s+/, '');
  const signatureMatch = header.match(/^([A-Za-z0-9_]+)\((.*)\)$/s);
  const methodName = signatureMatch ? signatureMatch[1] : null;
  const methodParams = signatureMatch ? signatureMatch[2] : null;
  if (!methodName || methodParams === null) {
    throw new Error(`Could not parse method signature: ${signature}`);
  }
  const asyncPrefix = source.slice(start, braceStart).trim().startsWith('async ')
    || source.slice(Math.max(0, start - 6), start) === 'async ' ? 'async ' : '';
  for (let index = braceStart; index < source.length; index++) {
    const char = source[index];
    if (char === '{') {
      depth++;
    } else if (char === '}') {
      depth--;
      if (depth === 0) {
        const body = source.slice(braceStart + 1, index);
        return `${asyncPrefix}function ${methodName}(${methodParams}) {${body}}`;
      }
    }
  }

  throw new Error(`Could not find closing brace for: ${signature}`);
}

function extractFunctionExpressionSource(source, anchor, functionName) {
  const start = source.indexOf(anchor);
  if (start === -1) {
    const methodMatch = source.match(new RegExp(`(?:^|\\n)\\s*(?:async\\s+)?${functionName}\\s*\\(`));
    if (!methodMatch) {
      throw new Error(`Could not find v2 method: ${functionName}`);
    }
    const methodStart = methodMatch.index + methodMatch[0].lastIndexOf(functionName);
    return extractMethodSource(source, functionName, methodStart);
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

const source = [
  '../js/v2/panels/ChatPanel.js',
  '../js/v2/panels/InventoryPanel.js',
  '../js/v2/systems/EncounterSystem.js',
  '../js/v2/systems/PlayerAutomation.js',
  '../js/v2/GameShell.js',
].map((file) => fs.readFileSync(path.resolve(__dirname, file), 'utf8')).join('\n');
const normalizeInventoryStateSource = `
function normalizeInventoryState(rawInventory, fallbackCurrency = {}) {
  if (!rawInventory || typeof rawInventory !== 'object') {
    return {
      carried: [],
      worn: {},
      equipped: [],
      stashed: [],
      currency: fallbackCurrency,
      totalBulk: null,
      bodyShape: 'humanoid',
      slotFramework: {},
      slotState: {},
    };
  }
  return {
    carried: Array.isArray(rawInventory.carried) ? rawInventory.carried : [],
    worn: rawInventory.worn && typeof rawInventory.worn === 'object' ? rawInventory.worn : {},
    equipped: Array.isArray(rawInventory.equipped) ? rawInventory.equipped : [],
    stashed: Array.isArray(rawInventory.stashed) ? rawInventory.stashed : [],
    currency: rawInventory.currency && typeof rawInventory.currency === 'object' ? rawInventory.currency : fallbackCurrency,
    totalBulk: null,
    bodyShape: 'humanoid',
    slotFramework: {},
    slotState: {},
  };
}`;
const teamEnumSource = `
const Team = {
  PLAYER: 'player',
  ALLY: 'ally',
  ENEMY: 'enemy',
  NEUTRAL: 'neutral',
};`;
const resolvePinnedRoomSource = extractMethodSource(source, 'resolvePinnedChatRoomId() {');
const resolvePinnedRoomTargetSource = extractMethodSource(source, 'resolvePinnedChatRoomTarget(preferredRoomId = null, fallbackRoomId = null) {');
const resolveActiveChatCharacterIdSource = extractMethodSource(source, 'resolveActiveChatCharacterId() {');
const getChatContextSource = extractMethodSource(source, 'getChatContext() {');
const resolveInventoryActionContextSource = extractMethodSource(source, 'resolveInventoryActionContext(button) {');
const resolveInventoryAssignSelectionSource = extractMethodSource(source, 'resolveInventoryAssignSelection(actionContext) {');
const logInventoryActionTraceSource = extractMethodSource(source, 'logInventoryActionTrace(stage, details = {}, level = \'info\') {');
const handleInventoryActionSource = extractMethodSource(source, 'handleInventoryAction(button) {');
const refreshCharacterInventoryFromApiSource = extractMethodSource(source, 'refreshCharacterInventoryFromApi(context) {');
const resolveActiveRoomIdSource = extractFunctionExpressionSource(source, 'resolveActiveRoomId: function () {', 'resolveActiveRoomId');
const buildRoomChatCacheKeySource = extractMethodSource(source, 'buildRoomChatCacheKey(context = null, channelKey = null) {');
const submitRoomChatMessageSource = extractMethodSource(source, 'submitRoomChatMessage(message, options = {}) {');
const flushDeferredRoomMessagesSource = extractMethodSource(source, 'flushDeferredRoomMessages(campaignId, roomId, characterId = null) {');
const buildActiveRoomNpcTurnOrderSource = extractMethodSource(source, 'buildActiveRoomNpcTurnOrder(roomId = null) {');
const getActiveRoomNpcResponderNamesSource = extractMethodSource(source, 'getActiveRoomNpcResponderNames(roomId = null) {');
const factory = new Function(`${normalizeInventoryStateSource}\n${teamEnumSource}\n${resolvePinnedRoomSource}\n${resolvePinnedRoomTargetSource}\n${resolveActiveChatCharacterIdSource}\n${getChatContextSource}\n${resolveInventoryActionContextSource}\n${resolveInventoryAssignSelectionSource}\n${logInventoryActionTraceSource}\n${handleInventoryActionSource}\n${refreshCharacterInventoryFromApiSource}\n${resolveActiveRoomIdSource}\n${buildRoomChatCacheKeySource}\n${submitRoomChatMessageSource}\n${flushDeferredRoomMessagesSource}\n${buildActiveRoomNpcTurnOrderSource}\n${getActiveRoomNpcResponderNamesSource}\nreturn { normalizeInventoryState, resolvePinnedChatRoomId, resolvePinnedChatRoomTarget, resolveActiveChatCharacterId, getChatContext, resolveInventoryActionContext, resolveInventoryAssignSelection, logInventoryActionTrace, handleInventoryAction, refreshCharacterInventoryFromApi, resolveActiveRoomId, buildRoomChatCacheKey, submitRoomChatMessage, flushDeferredRoomMessages, buildActiveRoomNpcTurnOrder, getActiveRoomNpcResponderNames };`);
const methods = factory();

console.log('\n=== Hexmap room chat context ===');

{
  global.window = {
    location: {
      search: '?campaign_id=28&room_id=room-pinned',
    },
  };
  const context = {
    stateManager: {
      hexmap: {
        launchContext: { room_id: 'room-launch' },
        resolveActiveRoomId: () => 'room-active',
        resolveCampaignId: () => 28,
        characterData: { id: 122 },
      },
    },
  };

  const roomId = methods.resolvePinnedChatRoomId.call(context);
  const roomTarget = methods.resolvePinnedChatRoomTarget.call({
    ...context,
    resolvePinnedChatRoomId: methods.resolvePinnedChatRoomId.bind(context),
  }, '', 'room-fallback');
  const chatContext = methods.getChatContext.call({
    ...context,
    resolvePinnedChatRoomId: methods.resolvePinnedChatRoomId.bind(context),
    resolveActiveChatCharacterId: methods.resolveActiveChatCharacterId.bind(context),
  });

  // Precedence is now canonical-first: the authoritative active room outranks
  // the launch context, which outranks the URL room_id bootstrap hint.
  assert(roomId === 'room-active', 'Active room wins over the URL room hint');
  assert(roomTarget === 'room-active', 'Pinned room target helper prefers the resolved room over fallback');
  assert(chatContext.roomId === 'room-active', 'Chat context uses the authoritative active room');
  assert(chatContext.campaignId === 28, 'Chat context keeps campaign id');
  assert(chatContext.characterId === 122, 'Chat context keeps character id');
}

{
  global.window = {
    location: {
      search: '?campaign_id=28&room_id=room-pinned',
    },
  };
  const context = {
    stateManager: {
      hexmap: {
        launchContext: { room_id: 'room-launch', character_id: 349 },
        resolveActiveRoomId: () => 'room-active',
        resolveCampaignId: () => 28,
        resolveLaunchCharacterRuntimeContext: () => ({ characterId: 324 }),
        characterData: { id: 349 },
      },
    },
  };

  const chatContext = methods.getChatContext.call({
    ...context,
    resolvePinnedChatRoomId: methods.resolvePinnedChatRoomId.bind(context),
    resolveActiveChatCharacterId: methods.resolveActiveChatCharacterId.bind(context),
  });

  assert(chatContext.characterId === 349, 'Chat context keeps the authoritative launch character when runtime character identity conflicts');
}

{
  global.window = {
    location: {
      search: '?campaign_id=28',
    },
  };
  // Launch context is the second tier: used only when there is no
  // authoritative active room.
  const context = {
    stateManager: {
      hexmap: {
        launchContext: { room_id: 'room-launch' },
        resolveActiveRoomId: () => '',
      },
    },
  };

  const roomId = methods.resolvePinnedChatRoomId.call(context);
  assert(roomId === 'room-launch', 'Launch context room wins when there is no active room');

  // URL room_id is the last-resort bootstrap hint.
  global.window = { location: { search: '?campaign_id=28&room_id=room-pinned' } };
  const urlOnlyContext = {
    stateManager: {
      hexmap: {
        launchContext: {},
        resolveActiveRoomId: () => '',
      },
    },
  };
  assert(
    methods.resolvePinnedChatRoomId.call(urlOnlyContext) === 'room-pinned',
    'URL room hint is used when neither active nor launch room is available'
  );
}

{
  global.window = {
    location: {
      search: '',
    },
  };
  const context = {
    stateManager: {
      hexmap: {
        launchContext: {},
        resolveActiveRoomId: () => 'room-active',
      },
    },
  };

  const roomId = methods.resolvePinnedChatRoomId.call(context);
  const roomTarget = methods.resolvePinnedChatRoomTarget.call({
    ...context,
    resolvePinnedChatRoomId: methods.resolvePinnedChatRoomId.bind(context),
  }, 'room-explicit', 'room-fallback');
  assert(roomId === 'room-active', 'Active room remains the fallback when no pinned room exists');
  assert(roomTarget === 'room-explicit', 'Pinned room target helper honors explicit preferred room');
}

(async () => {
  {
    const queuedCalls = [];
    const context = {
      roomChatBusy: true,
      roomChatQueueDraining: false,
      roomChatDeferredMessages: [],
      stateManager: {
        hexmap: {
          resolveCampaignId: () => 77,
          resolveActiveRoomId: () => 'room-queue',
          resolveLaunchCharacterRuntimeContext: () => ({ characterId: 502 }),
          characterData: { id: 501, name: 'Scout' },
        },
      },
      resolveActiveChatCharacterId: methods.resolveActiveChatCharacterId,
      resolvePendingResponder() {
        return { speaker: 'Narrator', type: 'npc' };
      },
      buildChatRenderTarget(target) {
        return target;
      },
      buildPendingChatRequest(requestId, speaker, message, roomId, options = {}) {
        return { requestId, speaker, message, roomId, target: options.target || null };
      },
      prefetchSessionViews() {},
      loadActiveRoomView() {},
      async postChatMessage() {
        queuedCalls.push(Array.from(arguments));
        return { success: true, data: {} };
      },
      settlePendingChatRequest() {
        throw new Error('Queued submit should not settle the pending request immediately.');
      },
      updateQueuedChatStatus(count) {
        this.lastQueuedCount = count;
      },
      flushDeferredRoomMessages: methods.flushDeferredRoomMessages,
    };

    let submitError = null;
    try {
      await methods.submitRoomChatMessage.call(context, 'Check the northern archway.', {});
    } catch (error) {
      submitError = error;
    }

    assert(String(submitError?.message || '').includes('Wait for the current turn response'), 'Busy v2 room chat rejects duplicate submission');
    assert(queuedCalls.length === 0, 'Queued room submit does not post an immediate batched GM continuation');
    assert(context.roomChatDeferredMessages.length === 0, 'Busy v2 room chat does not create a second pending turn');
  }

  {
    const postCalls = [];
    const queueCounts = [];
    const appendedLines = [];
    const context = {
      roomChatBusy: false,
      roomChatDeferredMessages: [
        {
          requestId: 'queued-1',
          speaker: 'Scout',
          message: 'First queued line',
          roomId: 'room-queue',
          campaignId: 77,
          characterId: 501,
          channel: 'room',
          pendingRequest: { requestId: 'queued-1', target: { view: 'room', channelKey: 'room', context: { campaignId: 77, roomId: 'room-queue', characterId: 501 } } },
          target: { view: 'room', channelKey: 'room', context: { campaignId: 77, roomId: 'room-queue', characterId: 501 } },
        },
        {
          requestId: 'queued-2',
          speaker: 'Scout',
          message: 'Second queued line',
          roomId: 'room-queue',
          campaignId: 77,
          characterId: 501,
          channel: 'room',
          pendingRequest: { requestId: 'queued-2', target: { view: 'room', channelKey: 'room', context: { campaignId: 77, roomId: 'room-queue', characterId: 501 } } },
          target: { view: 'room', channelKey: 'room', context: { campaignId: 77, roomId: 'room-queue', characterId: 501 } },
        },
      ],
      updateQueuedChatStatus(count) {
        queueCounts.push(count);
      },
      buildChatRenderTarget(target) {
        return target;
      },
      buildPendingChatRequest(requestId, speaker, message, roomId, options = {}) {
        return { requestId, speaker, message, roomId, target: options.target || null };
      },
      async postChatMessage(...args) {
        postCalls.push(args);
        return { success: true, data: { gm_response: { message: 'Acknowledged.' } } };
      },
      settlePendingChatRequest() {
        throw new Error('Successful queued turn replay should not settle as a failure.');
      },
      appendChatLine(speaker, message, type) {
        appendedLines.push({ speaker, message, type });
      },
      flushDeferredRoomMessages: methods.flushDeferredRoomMessages,
    };

    await methods.flushDeferredRoomMessages.call(context, 77, 'room-queue', 501);
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert(postCalls.length === 2, 'Queued room replay sends each deferred player turn individually');
    assert(postCalls[0][2] === 'Scout' && postCalls[0][3] === 'First queued line', 'First queued turn replays the original speaker and message');
    assert(postCalls[1][2] === 'Scout' && postCalls[1][3] === 'Second queued line', 'Second queued turn replays as its own separate turn');
    assert(queueCounts.includes(1) && queueCounts.includes(0), 'Queued room replay updates the remaining queued-turn count after each turn');
    assert(context.roomChatDeferredMessages.length === 0, 'Queued room replay drains the deferred turn queue completely');
    assert(appendedLines.length === 0, 'Queued room replay does not emit failure system lines on success');
  }

  let inventoryFetchUrl = null;
  global.fetch = async (url, options = {}) => {
    inventoryFetchUrl = url;
    assert(options.credentials === 'same-origin', 'Inventory refresh uses same-origin credentials');
    assert(options.headers['X-Requested-With'] === 'XMLHttpRequest', 'Inventory refresh sends the Drupal XHR header');
    return {
      ok: true,
      async json() {
        return {
          success: true,
          inventory: {
            worn: { weapons: [], armor: null, shield: null, accessories: [] },
            carried: [
              {
                item_instance_id: '267_leather',
                item_id: 'leather',
                name: 'Leather Armor',
                quantity: 1,
                inventory_metadata: {
                  equippable: true,
                  equip_slot: 'armor',
                  worn_slot: null,
                  hand_slots_required: 0,
                  consumable: false,
                  consumes_on_use: false,
                  container: false,
                  stackable: false,
                },
              },
            ],
            equipped: [],
            stashed: [],
            currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
          },
        };
      },
    };
  };

  const renderCalls = [];
  const inventoryContext = {
    _inventoryRefreshSequence: 0,
    currentCharacterInventoryContext: {
      characterId: 267,
      campaignId: 70,
      inventoryActionFeedback: {
        tone: 'success',
        itemInstanceId: '267_leather',
        slotKey: 'armor',
        message: 'Leather Armor assigned to Armor.',
      },
      inventory: {
        worn: { weapons: [], armor: null, shield: null, accessories: [] },
        carried: [],
        equipped: [],
        stashed: [],
        currency: { gp: 0, sp: 0, cp: 0, pp: 0 },
      },
      currency: { gp: 0, sp: 0, cp: 0, pp: 0 },
    },
    bus: {
      emit(event, nextContext) {
        if (event === 'inventory:changed') {
          renderCalls.push(nextContext);
        }
      },
    },
  };

  await methods.refreshCharacterInventoryFromApi.call(inventoryContext, inventoryContext.currentCharacterInventoryContext);
  assert(inventoryFetchUrl === '/api/inventory/character/267?campaign_id=70', 'Inventory refresh requests the live character inventory endpoint');
  assert(renderCalls.length === 1, 'Inventory refresh emits the v2 inventory-changed event for panel rerendering');
  assert(inventoryContext.currentCharacterInventoryContext.inventory.carried[0].name === 'Leather Armor', 'Inventory refresh replaces stale carried items with live inventory data');
  assert(renderCalls[0].inventoryActionFeedback.message === 'Leather Armor assigned to Armor.', 'Inventory refresh preserves the last inventory feedback across rerenders');

  let assignRequestBody = null;
  global.window = {};
  globalThis.dcInventoryActionLog = [];
  global.fetch = async (url, options = {}) => {
    assert(url === '/api/inventory/character/267/item/267_leather/location', 'Inventory assign targets the live item location endpoint');
    assert(options.credentials === 'same-origin', 'Inventory assign uses same-origin credentials');
    assert(options.headers['X-Requested-With'] === 'XMLHttpRequest', 'Inventory assign sends the Drupal XHR header');
    assignRequestBody = JSON.parse(options.body || '{}');
    return {
      ok: true,
      async json() {
        return {
          success: true,
          inventory: {
            worn: {
              weapons: [],
              armor: { item_id: 'leather', name: 'Leather Armor' },
              shield: null,
              accessories: [],
            },
            carried: [],
            equipped: [],
            stashed: [],
            currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
          },
        };
      },
    };
  };

  const assignRenderCalls = [];
  const assignContext = {
    currentCharacterInventoryContext: {
      characterId: 267,
      campaignId: 70,
      inventory: {
        worn: { weapons: [], armor: null, shield: null, accessories: [] },
        carried: [{ item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }],
        equipped: [],
        stashed: [],
        currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
      },
      currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
    },
    renderInventoryPanel(nextContext) {
      assignRenderCalls.push(nextContext);
    },
    resolveInventoryActionContext: methods.resolveInventoryActionContext,
    resolveInventoryAssignSelection: methods.resolveInventoryAssignSelection,
    logInventoryActionTrace: methods.logInventoryActionTrace,
    bus: { emit() {} },
  };
  const assignRow = {
    dataset: {
      itemInstanceId: '267_leather',
    },
    classList: {
      add() {},
      remove() {},
    },
    querySelector(selector) {
      if (selector === '[data-slot-select]') {
        return {
          value: 'armor::',
          disabled: false,
          options: [{ value: 'armor::', textContent: 'Armor' }],
          selectedIndex: 0,
          selectedOptions: [{ textContent: 'Armor' }],
        };
      }
      if (selector === '.inv-item__name') {
        return { textContent: 'Leather Armor' };
      }
      return null;
    },
    querySelectorAll(selector) {
      if (selector === '[data-inventory-action]') {
        return [assignButton];
      }
      return [];
    },
  };
  const assignButton = {
    dataset: {
      inventoryAction: 'assign',
      itemInstanceId: '267_leather',
      itemName: 'Leather Armor',
      slotKey: 'armor',
      slotLabel: 'Armor',
    },
    disabled: false,
    closest(selector) {
      return selector === '.inv-item' ? assignRow : null;
    },
  };

  await methods.handleInventoryAction.call(assignContext, assignButton);
  assert(assignRequestBody.location === 'worn', 'Inventory assign posts a worn location update');
  assert(assignRequestBody.equippedSlotKey === 'armor', 'Inventory assign posts the selected equipment slot');
  assert(assignRenderCalls.length === 2, 'Inventory assign rerenders the panel for pending and success states');
  assert(assignRenderCalls[0].inventoryActionFeedback.tone === 'pending', 'Inventory assign records a pending feedback state before the response returns');
  assert(assignRenderCalls[1].inventoryActionFeedback.tone === 'success', 'Inventory assign records a success feedback state after the response returns');
  assert(assignRenderCalls[1].inventoryActionFeedback.slotKey === 'armor', 'Inventory assign keeps the affected slot in the feedback state');
  assert(globalThis.dcInventoryActionLog.map((entry) => entry.stage).join(',') === 'click,request,success', 'Inventory assign emits click, request, and success trace logs');
  assert(globalThis.dcInventoryActionLog.length === 3, 'Inventory assign stores trace logs on the window for troubleshooting');
  assert(assignContext.currentCharacterInventoryContext.inventory.worn.armor.item_id === 'leather', 'Inventory assign updates the worn armor state after success');

  let fallbackAssignRequestBody = null;
  global.window = {};
  globalThis.dcInventoryActionLog = [];
  global.fetch = async (url, options = {}) => {
    fallbackAssignRequestBody = JSON.parse(options.body || '{}');
    return {
      ok: true,
      async json() {
        return {
          success: true,
          inventory: {
            worn: {
              weapons: [],
              armor: { item_id: 'leather', name: 'Leather Armor' },
              shield: null,
              accessories: [],
            },
            carried: [],
            equipped: [],
            stashed: [],
            currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
          },
        };
      },
    };
  };

  const fallbackAssignContext = {
    currentCharacterInventoryContext: {
      characterId: 267,
      campaignId: 70,
      inventory: {
        worn: { weapons: [], armor: null, shield: null, accessories: [] },
        carried: [{ item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }],
        equipped: [],
        stashed: [],
        currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
      },
      currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
    },
    renderInventoryPanel() {},
    resolveInventoryActionContext: methods.resolveInventoryActionContext,
    resolveInventoryAssignSelection: methods.resolveInventoryAssignSelection,
    logInventoryActionTrace: methods.logInventoryActionTrace,
    bus: { emit() {} },
  };
  const fallbackAssignRow = {
    dataset: {
      itemInstanceId: '267_leather',
    },
    querySelector(selector) {
      if (selector === '[data-slot-select]') {
        return {
          value: '',
          disabled: false,
          options: [{ value: 'armor::', textContent: 'Armor' }],
          selectedIndex: 0,
          selectedOptions: [],
        };
      }
      if (selector === '.inv-item__name') {
        return { textContent: 'Leather Armor' };
      }
      return null;
    },
  };
  const fallbackAssignButton = {
    dataset: {
      inventoryAction: 'assign',
      itemInstanceId: '267_leather',
      itemName: 'Leather Armor',
    },
    closest(selector) {
      return selector === '.inv-item' ? fallbackAssignRow : null;
    },
  };

  await methods.handleInventoryAction.call(fallbackAssignContext, fallbackAssignButton);
  assert(fallbackAssignRequestBody.equippedSlotKey === 'armor', 'Inventory assign falls back to the first slot option when the select value is empty');

  let unequipRequestBody = null;
  global.window = {};
  globalThis.dcInventoryActionLog = [];
  global.fetch = async (url, options = {}) => {
    assert(url === '/api/inventory/character/267/item/267_leather/location', 'Inventory unequip targets the live item location endpoint');
    assert(options.credentials === 'same-origin', 'Inventory unequip uses same-origin credentials');
    assert(options.headers['X-Requested-With'] === 'XMLHttpRequest', 'Inventory unequip sends the Drupal XHR header');
    unequipRequestBody = JSON.parse(options.body || '{}');
    return {
      ok: true,
      async json() {
        return {
          success: true,
          inventory: {
            worn: {
              weapons: [],
              armor: null,
              shield: null,
              accessories: [],
            },
            carried: [{ item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }],
            equipped: [],
            stashed: [],
            currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
          },
        };
      },
    };
  };

  const unequipRenderCalls = [];
  const unequipContext = {
    currentCharacterInventoryContext: {
      characterId: 267,
      campaignId: 70,
      inventory: {
        worn: { weapons: [], armor: { item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }, shield: null, accessories: [] },
        carried: [],
        equipped: [],
        stashed: [],
        currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
      },
      currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
    },
    renderInventoryPanel(nextContext) {
      unequipRenderCalls.push(nextContext);
    },
    resolveInventoryActionContext: methods.resolveInventoryActionContext,
    resolveInventoryAssignSelection: methods.resolveInventoryAssignSelection,
    logInventoryActionTrace: methods.logInventoryActionTrace,
    bus: { emit() {} },
  };
  const unequipRow = {
    dataset: {
      itemInstanceId: '267_leather',
    },
    classList: {
      add() {},
      remove() {},
    },
    querySelector(selector) {
      if (selector === '.inv-item__name') {
        return { textContent: 'Leather Armor' };
      }
      return null;
    },
    querySelectorAll(selector) {
      if (selector === '[data-inventory-action]') {
        return [unequipButton];
      }
      return [];
    },
  };
  const unequipButton = {
    dataset: {
      inventoryAction: 'unequip',
    },
    disabled: false,
    textContent: 'Unequip',
    closest(selector) {
      return selector === '.inv-item' ? unequipRow : null;
    },
  };

  await methods.handleInventoryAction.call(unequipContext, unequipButton);
  assert(unequipRequestBody.location === 'carried', 'Inventory unequip posts a carried location update');
  assert(unequipRenderCalls.length === 2, 'Inventory unequip rerenders the panel for pending and success states');
  assert(unequipRenderCalls[0].inventoryActionFeedback.tone === 'pending', 'Inventory unequip records a pending feedback state before the response returns');
  assert(unequipRenderCalls[1].inventoryActionFeedback.tone === 'success', 'Inventory unequip records a success feedback state after the response returns');
  assert(unequipRenderCalls[1].inventoryActionFeedback.message === 'Leather Armor moved back to carried inventory.', 'Inventory unequip keeps a durable success message after rerender');
  assert(globalThis.dcInventoryActionLog.map((entry) => entry.stage).join(',') === 'click,request,success', 'Inventory unequip emits click, request, and success trace logs');
  assert(unequipContext.currentCharacterInventoryContext.inventory.worn.armor === null, 'Inventory unequip clears the worn armor state after success');
  assert(unequipContext.currentCharacterInventoryContext.inventory.carried[0].item_id === 'leather', 'Inventory unequip restores the item to carried inventory');

  let slotUnequipRequestBody = null;
  global.window = {};
  globalThis.dcInventoryActionLog = [];
  global.fetch = async (url, options = {}) => {
    assert(url === '/api/inventory/character/267/item/267_leather/location', 'Slot unequip targets the live item location endpoint');
    slotUnequipRequestBody = JSON.parse(options.body || '{}');
    return {
      ok: true,
      async json() {
        return {
          success: true,
          inventory: {
            worn: {
              weapons: [],
              armor: null,
              shield: null,
              accessories: [],
            },
            carried: [{ item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }],
            equipped: [],
            stashed: [],
            currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
          },
        };
      },
    };
  };

  const slotUnequipRenderCalls = [];
  const slotUnequipContext = {
    currentCharacterInventoryContext: {
      characterId: 267,
      campaignId: 70,
      inventory: {
        worn: { weapons: [], armor: { item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }, shield: null, accessories: [] },
        carried: [],
        equipped: [],
        stashed: [],
        currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
        slotState: {
          armor: { item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' },
        },
      },
      currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
    },
    renderInventoryPanel(nextContext) {
      slotUnequipRenderCalls.push(nextContext);
    },
    resolveInventoryActionContext: methods.resolveInventoryActionContext,
    resolveInventoryAssignSelection: methods.resolveInventoryAssignSelection,
    logInventoryActionTrace: methods.logInventoryActionTrace,
    bus: { emit() {} },
  };
  const slotUnequipButton = {
    dataset: {
      inventoryAction: 'unequip',
      itemId: 'leather',
      itemName: 'Leather Armor',
      slotKey: 'armor',
    },
    closest() {
      return null;
    },
  };

  await methods.handleInventoryAction.call(slotUnequipContext, slotUnequipButton);
  assert(slotUnequipRequestBody.location === 'carried', 'Slot unequip posts a carried location update');
  assert(slotUnequipRenderCalls.length === 2, 'Slot unequip rerenders the panel for pending and success states');
  assert(slotUnequipRenderCalls[0].inventoryActionFeedback.slotKey === 'armor', 'Slot unequip keeps the affected slot highlighted during pending state');
  assert(globalThis.dcInventoryActionLog.map((entry) => entry.stage).join(',') === 'click,request,success', 'Slot unequip emits click, request, and success trace logs');

  global.window = {};
  globalThis.dcInventoryActionLog = [];
  global.fetch = async () => ({
    ok: false,
    async json() {
      return {
        success: false,
        error: 'Inventory update failed.',
      };
    },
  });
  const failedTraceCalls = [];
  const failedContext = {
    currentCharacterInventoryContext: {
      characterId: 267,
      campaignId: 70,
      inventory: {
        worn: { weapons: [], armor: null, shield: null, accessories: [] },
        carried: [{ item_instance_id: '267_leather', item_id: 'leather', name: 'Leather Armor' }],
        equipped: [],
        stashed: [],
        currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
      },
      currency: { gp: 4, sp: 0, cp: 0, pp: 0 },
    },
    renderInventoryPanel() {},
    resolveInventoryActionContext: methods.resolveInventoryActionContext,
    resolveInventoryAssignSelection: methods.resolveInventoryAssignSelection,
    logInventoryActionTrace: methods.logInventoryActionTrace,
    bus: { emit() {} },
  };

  await methods.handleInventoryAction.call(failedContext, assignButton).catch(() => {});
  globalThis.dcInventoryActionLog.forEach((entry) => {
    failedTraceCalls.push(entry);
  });
  assert(failedTraceCalls.map((entry) => entry.stage).join(',') === 'click,request,failure', 'Inventory failures emit click, request, and failure trace logs');
  assert(failedTraceCalls[2].error === 'Inventory update failed.', 'Inventory failure trace records the returned error message');

  console.log('\n===================================');
  console.log(`Passed: ${passed}`);
  console.log(`Failed: ${failed}`);
  console.log('===================================');
  if (failed === 0) {
    console.log('ALL TESTS PASSED');
  } else {
    console.log('SOME TESTS FAILED');
    process.exitCode = 1;
  }
})().catch((error) => {
  failed++;
  console.error(`  ✗ Unexpected test harness failure: ${error.message}`);
  console.log('\n===================================');
  console.log(`Passed: ${passed}`);
  console.log(`Failed: ${failed}`);
  console.log('===================================');
  console.log('SOME TESTS FAILED');
  process.exitCode = 1;
});
