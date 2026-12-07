/**
 * @file panels/ChatPanel.js
 *
 * Client-side chat interface (submission + display only).
 *
 * Scope:
 * - Collect player input and submit it to server chat endpoints.
 * - Render only server-provided transcript lines and metadata.
 * - Show local UX status (loading/errors/queue state) without inventing
 *   authoritative room or turn state.
 *
 * Non-scope:
 * - Does not own turn order, round progression, actor legality, or encounter
 *   state transitions. Those are server-authoritative.
 */

import { ChatSessionApi } from '../../ChatSessionApi.js?v=20261207-sensory-chat-2';
import { escapeQuestHtml } from '../utils/quest-utils.js';
import { describeResolutionOutcome } from '../utils/action-result-utils.js?v=20261204-effect-removal-summary-1';
import { levelUpSheetHref } from '../utils/level-up-ui-utils.js';

// --- parseGm* helpers (module-level in original hexmap.js, used internally) ---

function parseGmLocationRequest(message) {
  const trimmed = String(message ?? '').trim();
  const match = trimmed.match(/^\/(?:generate-location|location)\s+(.+)$/i);
  if (!match) {
    return '';
  }
  return String(match[1] ?? '').trim();
}

function parseGmRoomRequest(message) {
  const trimmed = String(message ?? '').trim();
  const match = trimmed.match(/^\/(?:generate-room|room)\s+([a-z_][a-z0-9_-]*)(?:\s+([a-z_][a-z0-9_-]*))?(?:\s+([a-z_][a-z0-9_-]*))?$/i);
  if (!match) {
    return null;
  }
  return {
    roomType: String(match[1] || 'chamber').toLowerCase(),
    terrainType: String(match[2] || 'stone_floor').toLowerCase(),
    roomSize: String(match[3] || 'medium').toLowerCase(),
  };
}

function parseGmQuestRequest(message) {
  const trimmed = String(message ?? '').trim();
  const match = trimmed.match(/^\/(?:generate-quests|quests)(?:\s+(\d+))?$/i);
  if (!match) {
    return null;
  }
  return {
    count: Math.max(1, Math.min(5, Number(match[1] || 3))),
  };
}

function parseGmDungeonRequest(message) {
  const trimmed = String(message ?? '').trim();
  const match = trimmed.match(/^\/(?:generate-dungeon|dungeon)\s+(-?\d+)\s+(-?\d+)(?:\s+(.+))?$/i);
  if (!match) {
    return null;
  }

  const extra = String(match[3] || '').trim();
  let partyLevel = null;
  let theme = '';
  if (extra) {
    const parts = extra.split(/\s+/);
    if (/^\d+$/.test(parts[0] || '')) {
      partyLevel = Math.max(1, Math.min(20, Number(parts.shift())));
    }
    theme = parts.join(' ').trim();
  }

  return {
    locationX: Number(match[1]),
    locationY: Number(match[2]),
    partyLevel,
    theme,
  };
}

// ---------------------------------------------------------------------------

export class ChatPanel {
  constructor(container, bus) {
    this.container = container;
    this.bus = bus;
    this._unsubs = [];
    this._el = {};
    this.stateManager = null;
    this.dungeonData = null;
    this.activeSessionView = 'room';
    this._chatCache = new Map();
    this.pendingChatRequests = new Map();
    // Channel / multi-view state
    this.activeChannel = 'room';
    this.channels = { room: { key: 'room', label: 'Room', type: 'room', active: true } };
    // View-state caches
    this.chatViewStateCache = new Map();
    this.roomChatCache = new Map();
    this.sessionViewCache = new Map();
    this.roomChatInflight = new Map();
    this.sessionViewInflight = new Map();
    // Development default: keep all transcript lines and disable temporary/removal flows.
    this.disableTemporaryChatLines = true;
    this.chatCacheTtlMs = 15000;
    this.chatSessionApi = null;
    this.roomChatBusy = false;
    this.roomChatQueueDraining = false;
    this.roomChatDeferredMessages = [];
    this.currentRoomLabel = '';
    this.currentRoomDescription = '';
    this._lastRoomTransitionId = '';
    this._occupantPresenceRoomId = '';
    this._occupantPresenceKnownIds = new Set();
    this._occupantPresenceEntries = [];
    this._occupantPresenceInitialized = false;
    this._occupantPresenceHistoryRenderedRoomId = '';
    this._speakerPortraitByName = new Map();
    this._roomHistoryRequestSequence = 0;
    this._roomHistoryLastShellRequestToken = 0;
    this._roomHistoryHasEncounterTranscript = false;
    // The canonical monotonic event cursor is owned by the coordinator's
    // RuntimeStateStore, not by ChatPanel. Room chat and system log project the
    // one committed cursor space. ChatPanel independently records the cursor
    // each of its two sibling projections has actually advanced to so a real
    // (not tautological) zero-gap convergence assertion can be made.
    /** @type {number} highest canonical event id rendered into room chat */
    this._roomProjectedEventCursor = 0;
    /** @type {number} cursor from which the system-log projection was refreshed */
    this._systemLogProjectedEventCursor = 0;
    this._mapInitiativeFeedPlaceholderText = 'Narrative and action updates appear here.';
    // Window channel handler. Canonical id-bearing events are owned by the
    // coordinator `runtime:events-batch` signal (which drives BOTH the room and
    // system-log projections from one accepted cursor); this window channel only
    // renders locally-synthesized events that carry no canonical id (e.g. shell
    // in-room movement/hazard lines), so a canonical event is never rendered
    // twice into room chat.
    this._handleGameEvents = (event) => {
      const raw = Array.isArray(event?.detail?.events) ? event.detail.events : [];
      const nonCanonical = raw.filter((gameEvent) => {
        const id = Number(gameEvent?.id);
        return !(Number.isFinite(id) && id > 0);
      });
      if (nonCanonical.length === 0) {
        return;
      }
      this.handleGameEvents({ detail: { events: nonCanonical } });
    };
  }

  init(dungeonData, stateManager) {
    this.dungeonData = dungeonData || {};
    this.stateManager = stateManager || {};
    const id = (k) => document.getElementById(k);
    this._el = {
      chatShell:                  id('hexmap-chat'),
      chatPanelTitle:             id('chat-panel-title'),
      chatLog:                    id('chat-log'),
      mapInitiativeChatLog:       id('map-initiative-chat-log'),
      chatSummary:                id('chat-summary'),
      chatInput:                  id('chat-input'),
      chatSend:                   id('chat-send'),
      chatForm:                   id('chat-form'),
      chatChannelTabs:            id('chat-channel-tabs'),
      chatChannelIndicator:       id('chat-channel-indicator'),
      chatChannelLabel:           id('chat-channel-label'),
      chatSessionTabs:            id('chat-session-tabs'),
      chatQuickActions:           id('chat-quick-actions'),
      levelUpPinned:              id('chat-level-up-pinned'),
      levelUpPinnedLabel:         document.querySelector(
        '#chat-level-up-pinned [data-level-up-label]'
      ),
      levelUpSheetLink:           id('chat-level-up-sheet-link'),
    };
    const nullKeys = Object.entries(this._el).filter(([,v]) => !v).map(([k]) => k);
    console.log('[ChatPanel] init', { container: !!this.container, nullEl: nullKeys.length, nullKeys: nullKeys.join(',') || 'none' });
    this._subscribe();
    if (typeof window !== 'undefined') {
      window.addEventListener('dungeoncrawler:game-events', this._handleGameEvents);
    }
    this.setupChatLog();
    this.setupChannelTabs();
    this.setupSessionViewTabs();
    this.refreshChatPanelTitle();
  }

  destroy() {
    this._unsubs.forEach((fn) => fn());
    this._unsubs = [];
    if (typeof window !== 'undefined') {
      window.removeEventListener('dungeoncrawler:game-events', this._handleGameEvents);
    }
  }

  _subscribe() {
    this._unsubs.push(
      this.bus.on('chat:history-loaded',   (d) => this.renderRoomChatHistory(d)),
      this.bus.on('chat:message-received',  (d) => this.handleBusChatMessageReceived(d)),
      this.bus.on('chat:system-message',    (d) => this.handleBusSystemMessage(d)),
      this.bus.on('chat:choice-prompt',     (d) => this.handleChoicePrompt(d)),
      this.bus.on('room:changed', (d) => this.handleRoomChanged(d)),
      this.bus.on('room:occupants-membership-changed', (d) => this.handleRoomOccupantsChanged(d)),
      // Legacy compatibility event during bus migration.
      this.bus.on('room:occupants-changed', (d) => this.handleRoomOccupantsChanged(d)),
      this.bus.on('runtime:state-committed', (d) => this.handleRuntimeStateCommitted(d)),
      this.bus.on('runtime:events-batch', (d) => this.handleCoordinatorEventBatch(d)),
      this.bus.on('inventory:changed', (d) => this.handleCharacterContextChanged(d)),
      this.bus.on('character:level-up-readiness', (d) => {
        this.renderLevelUpPinnedMessage(d);
      }),
      this.bus.on('session:view-data', (d) => {
        if (d?.view && d?.data) this.renderSessionViewData(d.view, d.data);
      }),
    );
  }

  renderLevelUpPinnedMessage(payload = {}) {
    const pinned = this._el.levelUpPinned;
    const label = this._el.levelUpPinnedLabel;
    const link = this._el.levelUpSheetLink;
    if (!pinned || !label || !link) return;
    const available = Boolean(payload?.available);
    const characterId = Number(payload?.characterId || 0);
    pinned.hidden = !available || characterId <= 0;
    if (pinned.hidden) return;
    const actorName = String(payload?.actorName || 'Actor').trim();
    label.textContent =
      `${actorName} is ready to level up.`;
    const campaignId = Number(
      payload?.campaignId
      || this.stateManager?.hexmap?.resolveCampaignId?.()
      || 0
    ) || 0;
    link.href = String(payload?.sheetHref || '').trim()
      || levelUpSheetHref(characterId, campaignId);
    link.setAttribute(
      'aria-label',
      `Open ${actorName}'s character sheet to level up`
    );
  }

  handleRuntimeStateCommitted(payload = {}) {
    const snapshot = payload?.snapshot && typeof payload.snapshot === 'object'
      ? payload.snapshot
      : null;
    const cursor = Number(snapshot?.eventCursor ?? 0);
    if (!Number.isFinite(cursor) || cursor <= 0) {
      return;
    }
    if (cursor <= this._systemLogProjectedEventCursor) {
      return;
    }
    // System log stays server-hydrated, but its refresh/invalidation is driven
    // strictly by the canonical committed cursor — ChatPanel never owns a
    // second cursor space. A committed snapshot advances both projections'
    // cursor space; room chat itself renders from event batches (below), so on a
    // pure state commit we advance the system-log projection to the committed
    // cursor and converge the room projection cursor to the same committed
    // value.
    this._refreshSystemLogProjection(cursor);
    if (cursor > this._roomProjectedEventCursor) {
      this._roomProjectedEventCursor = cursor;
    }
    this._assertUnifiedProjectionCursors();
  }

  /**
   * Handle the one canonical coordinator event-batch signal.
   *
   * Newly accepted (deduplicated) events update BOTH sibling projections from
   * the same accepted cursor: the room-chat projection renders the batch, and
   * the system-log projection is invalidated/refreshed from the identical
   * cursor. The two projected cursors are recorded independently so the
   * zero-gap convergence assertion is meaningful.
   *
   * @param {object} payload
   */
  handleCoordinatorEventBatch(payload = {}) {
    const events = Array.isArray(payload?.events) ? payload.events : [];
    const acceptedCursor = Number(payload?.cursor ?? 0);
    const activeRoomId = String(this.getChatContext()?.roomId || '').trim();

    if (events.length > 0) {
      // Order by canonical event id so the two projections cannot describe
      // different world moments. handleGameEvents records the room projection
      // cursor independently (max rendered canonical id).
      const orderedEvents = [...events].sort(
        (a, b) => Number(a?.id || 0) - Number(b?.id || 0),
      );
      this.handleGameEvents({ detail: { events: orderedEvents } }, { activeRoomId });
    }

    if (Number.isFinite(acceptedCursor) && acceptedCursor > 0) {
      this._refreshSystemLogProjection(acceptedCursor);
    }

    this._assertUnifiedProjectionCursors();
  }

  /**
   * Invalidate/refresh the system-log sibling projection from an accepted
   * cursor and record the cursor it advanced to (independent of the room
   * projection cursor).
   *
   * @param {number} cursor
   * @private
   */
  _refreshSystemLogProjection(cursor) {
    const normalized = Number(cursor);
    if (!Number.isFinite(normalized) || normalized <= this._systemLogProjectedEventCursor) {
      return;
    }
    this._systemLogProjectedEventCursor = normalized;
    this.invalidateChatCaches({ sessionViews: ['system-log'] });
    if (this.activeSessionView === 'system-log') {
      void this.loadSessionViewMessages('system-log', { force: true });
    }
  }

  /**
   * Emit the room-chat vs system-log zero-gap assertion using the two
   * independently recorded projection cursors (never the same value twice).
   *
   * @private
   */
  _assertUnifiedProjectionCursors() {
    const coordinator = this.stateManager?.hexmap?.gameCoordinator || null;
    return coordinator?.assertUnifiedEventCursor?.(
      this._roomProjectedEventCursor,
      this._systemLogProjectedEventCursor,
    );
  }

  handleRoomChanged(payload = {}) {
    const transitionId = String(payload?.transition?.id || '').trim();
    if (transitionId && transitionId === this._lastRoomTransitionId) {
      return;
    }
    if (transitionId) {
      this._lastRoomTransitionId = transitionId;
    }
    const roomName = String(payload?.roomName || payload?.room?.name || '').trim();
    const roomDescription = String(
      payload?.roomDescription
      || payload?.room?.description
      || payload?.room?.summary
      || ''
    ).trim();
    const roomId = String(payload?.roomId || payload?.room?.room_id || payload?.room?.id || '').trim();
    if (roomName) {
      this.currentRoomLabel = roomName;
    }
    this.currentRoomDescription = roomDescription;
    if (roomId && roomId !== this._occupantPresenceRoomId) {
      this._occupantPresenceRoomId = roomId;
      this._occupantPresenceKnownIds = new Set();
      this._occupantPresenceEntries = [];
      this._occupantPresenceInitialized = false;
      this._occupantPresenceHistoryRenderedRoomId = '';
      this._speakerPortraitByName = new Map();
      this.clearRoomOccupantPresenceLines();
      this.clearMapInitiativeFeed();
    }
    this.refreshChatPanelTitle();
  }

  handleRoomOccupantsChanged(payload = {}) {
    const contextRoomId = String(this.getChatContext()?.roomId || '').trim();
    const roomId = String(payload?.roomId || contextRoomId || '').trim();
    if (!roomId) {
      return;
    }

    const normalizedEntries = this.normalizeRoomOccupantPresenceEntries(payload?.occupants || []);
    const normalizedIds = new Set(normalizedEntries.map((entry) => entry.id));
    if (roomId !== this._occupantPresenceRoomId) {
      this._occupantPresenceRoomId = roomId;
      this._occupantPresenceKnownIds = new Set();
      this._occupantPresenceInitialized = false;
      this.clearRoomOccupantPresenceLines();
    }

    this._occupantPresenceEntries = normalizedEntries;

    const enteringEntries = this._occupantPresenceInitialized
      ? normalizedEntries.filter((entry) => !this._occupantPresenceKnownIds.has(entry.id))
      : normalizedEntries;

    if (this.activeSessionView === 'room' && this.activeChannel === 'room') {
      const shouldRenderInitialPresent = (
        this._occupantPresenceHistoryRenderedRoomId === roomId
        && normalizedEntries.length > 0
        && !this.hasRoomOccupantPresenceLines(roomId, 'present')
      );
      if (shouldRenderInitialPresent) {
        this.renderCurrentRoomOccupantsAsPresent();
      }
      if (this._occupantPresenceInitialized && enteringEntries.length > 0) {
        this.renderRoomOccupantPresenceSnapshot(enteringEntries, 'Entered', roomId);
      }
    }

    this.enforceRoomOccupantPortraitSizing();
    this.decorateSpeakerPortraitsInChatLog();
    this._occupantPresenceKnownIds = normalizedIds;
    this._occupantPresenceInitialized = true;
  }

  handleCharacterContextChanged(payload = {}) {
    const characterId = Number(payload?.characterId || 0) || null;
    if (!characterId) {
      return;
    }

    this.invalidateChatCaches({ room: true, sessionViews: ['gm-private'] });

    if (this.activeSessionView === 'room') {
      void this.loadChatHistory({ force: true });
      return;
    }

    if (this.activeSessionView === 'gm-private') {
      void this.loadSessionViewMessages('gm-private', { force: true });
    }
  }

  handleBusChatMessageReceived(payload = {}) {
    const line = payload?.line ?? payload;
    if (!line?.speaker || !line?.message) {
      return;
    }

    const target = this.buildChatRenderTarget({
      view: line?.view || payload?.view || 'room',
      channelKey: line?.channel || line?.channelKey || payload?.channel || payload?.channelKey || 'room',
      context: payload?.context || line?.context,
    });

    this.appendChatLineToTarget(target, line.speaker, line.message, line.type || 'npc', {
      ...line.options,
      ...line,
      suppressRemember: false,
    });
  }

  handleBusSystemMessage(payload = {}) {
    if (!payload?.text) {
      return;
    }

    const hasExplicitTarget = Boolean(
      payload?.view
      || payload?.channel
      || payload?.channelKey
      || payload?.context
    );

    if (hasExplicitTarget) {
      const target = this.buildChatRenderTarget({
        view: payload?.view || 'room',
        channelKey: payload?.channel || payload?.channelKey || 'room',
        context: payload?.context,
      });
      this.appendChatLineToTarget(target, payload.speaker || 'System', payload.text, payload.kind || 'system', {
        source: payload.source || 'system-bus',
        authority: payload.authority || 'authoritative',
        messageClass: payload.messageClass || 'authoritative_transcript',
      });
      return;
    }

    const systemTarget = this.buildChatRenderTarget({
      view: 'system-log',
      channelKey: 'system-log',
      context: payload?.context,
    });
    this.appendChatLineToTarget(systemTarget, payload.speaker || 'System', payload.text, payload.kind || 'system', {
      source: payload.source || 'local-ui',
      authority: payload.authority || 'local',
      messageClass: payload.messageClass || 'local_ui_notice',
    });
  }

  handleChoicePrompt(payload = {}) {
    const choices = Array.isArray(payload?.choices) ? payload.choices : [];
    if (!payload?.text || choices.length === 0 || typeof payload.onChoice !== 'function') {
      throw new Error('chat:choice-prompt requires text, choices, and an onChoice callback.');
    }
    const lines = [];
    const render = (log) => {
      const line = document.createElement('div');
      line.className = 'chat-line chat-line--system chat-line--choice-prompt';
      const speaker = document.createElement('span');
      speaker.className = 'chat-line__speaker';
      speaker.textContent = `${payload.speaker || 'System'}:`;
      const message = document.createElement('span');
      message.className = 'chat-line__message';
      message.textContent = payload.text;
      const actions = document.createElement('div');
      actions.className = 'chat-line__choices';
      choices.forEach((choice) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-secondary chat-line__choice';
        button.textContent = choice.label;
        button.addEventListener('click', () => {
          lines.forEach((node) => node.querySelectorAll('button').forEach((b) => { b.disabled = true; }));
          payload.onChoice(choice.id);
        });
        actions.appendChild(button);
      });
      line.append(speaker, message, actions);
      const placeholder = log.firstElementChild;
      if (log.children.length === 1 && String(placeholder?.textContent || '').trim() === this._mapInitiativeFeedPlaceholderText) {
        log.removeChild(placeholder);
      }
      log.appendChild(line);
      log.scrollTop = log.scrollHeight;
      lines.push(line);
    };
    const mapLog = this._el?.mapInitiativeChatLog || document.getElementById('map-initiative-chat-log');
    if (mapLog) render(mapLog);
    if (this._el?.chatLog && this.activeSessionView === 'room') render(this._el.chatLog);
  }

  setupChatLog() {
    const form = this._el.chatForm;
    const input = this._el.chatInput;
    const log = this._el.chatLog;

    if (!form || !input || !log || form.dataset.bound === 'true') {
      return;
    }

    form.dataset.bound = 'true';
    let isSubmitting = false;

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
    
      // Prevent duplicate in-flight submissions across all chat views.
      if (isSubmitting) {
        return;
      }

      const message = input.value.trim();
      if (!message) {
        return;
      }

      // Validate message length (matches backend limit)
      if (message.length > 2000) {
        this.appendChatLine('System', 'Message too long (max 2000 characters)', 'system', {
          source: 'local-ui',
          authority: 'local',
          messageClass: 'local_ui_notice',
        });
        return;
      }

      // Get context from state manager
      const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
      const characterData = this.stateManager?.hexmap?.characterData || {};
      const characterName = characterData.name || 'You';
      const characterId = this.resolveActiveChatCharacterId();

      if (!campaignId) {
        this.appendChatLine('System', 'Unable to send message: No active campaign', 'system', {
          source: 'local-ui',
          authority: 'local',
          messageClass: 'local_ui_notice',
        });
        return;
      }

      // Clear input immediately for better UX
      input.value = '';

      // Route to the correct handler based on active session view.
      if (this.activeSessionView !== 'room') {
        isSubmitting = true;
        const sendButton = this._el.chatSend;
        const originalText = sendButton?.textContent;
        if (sendButton) {
          sendButton.disabled = true;
          sendButton.textContent = 'Sending...';
        }
        try {
          await this.postSessionViewMessage(characterName, message, characterId);
        } catch (error) {
          console.error('Failed to send session message:', error);
          this.appendChatLine('System', `Failed to send: ${error.message}`, 'system', {
            source: 'local-ui',
            authority: 'local',
            messageClass: 'local_ui_notice',
          });
          input.value = message;
        } finally {
          isSubmitting = false;
          if (sendButton) {
            sendButton.disabled = false;
            sendButton.textContent = originalText || 'Send';
          }
        }
        return;
      }

      isSubmitting = true;
      const sendButton = this._el.chatSend;
      const originalText = sendButton?.textContent;
      if (sendButton) {
        sendButton.disabled = true;
        sendButton.textContent = 'Sending...';
      }
      try {
        await this.submitRoomChatMessage(message, {
          speaker: characterName,
          characterId,
          campaignId,
          roomId,
          channelKey: this.activeChannel || 'room',
        });
      } catch (error) {
        if (error.message.includes('403')) {
          console.warn('Chat message send denied (permission)');
        } else if (this.isRoomNotReadyError(error)) {
          this.appendChatLine('System', 'Room is still loading. Try again in a moment.', 'system', {
            source: 'local-ui',
            authority: 'local',
            messageClass: 'local_ui_notice',
          });
          input.value = message;
        } else if (/not your turn/i.test(error.message)) {
          this.appendChatLine('System', error.message, 'system', {
            source: 'local-ui',
            authority: 'local',
            messageClass: 'local_ui_notice',
          });
          input.value = message;
        } else {
          console.error('Failed to send chat message:', error);
          this.appendChatLine('System', `Failed to send message: ${error.message}`, 'system', {
            source: 'local-ui',
            authority: 'local',
            messageClass: 'local_ui_notice',
          });
          input.value = message;
        }
      } finally {
        isSubmitting = false;
        if (sendButton) {
          sendButton.disabled = false;
          sendButton.textContent = originalText || 'Send';
        }
      }
    });

    // Chat history will be loaded when room becomes active
    // (via state subscription or explicit call from room change handler)
  }

  resolveActiveChatCharacterId() {
    const hexmap = this.stateManager?.hexmap || null;
    const launchContextCharacterId = Number(hexmap?.launchContext?.character_id || 0);
    const runtimeContext = hexmap?.resolveLaunchCharacterRuntimeContext?.() || null;
    const runtimeCharacterId = Number(runtimeContext?.characterId || 0);
    if (launchContextCharacterId > 0 && runtimeCharacterId > 0 && runtimeCharacterId !== launchContextCharacterId) {
      return launchContextCharacterId;
    }
    if (runtimeCharacterId > 0) {
      return runtimeCharacterId;
    }
    if (launchContextCharacterId > 0) {
      return launchContextCharacterId;
    }

    const characterData = hexmap?.characterData || {};
    return Number(
      hexmap?.launchCharacter?.id
      || hexmap?.launchCharacter?.characterId
      || hexmap?.launchCharacter?.character_id
      || characterData.id
      || characterData.characterId
      || characterData.character_id
      || 0
    ) || null;
  }

  async submitRoomChatMessage(message, options = {}) {
    const trimmedMessage = typeof message === 'string' ? message.trim() : '';
    if (!trimmedMessage) {
      throw new Error('Message is required.');
    }
    if (trimmedMessage.length > 2000) {
      throw new Error('Message too long (max 2000 characters)');
    }

    const campaignId = options.campaignId || this.stateManager?.hexmap?.resolveCampaignId?.() || null;
    const roomId = options.roomId || this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
    const characterData = this.stateManager?.hexmap?.characterData || {};
    const characterName = options.speaker || characterData.name || 'You';
    const characterId = options.characterId ?? this.resolveActiveChatCharacterId();
    const activeChannelKey = options.channelKey || 'room';

    if (!campaignId) {
      throw new Error('Unable to send message: No active campaign');
    }
    if (!roomId) {
      throw new Error('Unable to send message: No active room');
    }

    const clientRequestId = options.clientRequestId || `chat-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const chatTarget = this.buildChatRenderTarget({
      view: 'room',
      channelKey: activeChannelKey,
      context: {
        campaignId,
        roomId,
        characterId,
      },
    });
    const queueOnly = this.roomChatBusy || this.roomChatQueueDraining;
    if (queueOnly) {
      throw new Error('Wait for the current turn response to finish before sending another room message.');
    }
    const pendingResponder = this.resolvePendingResponder(trimmedMessage, {
      channelKey: activeChannelKey,
      roomId,
      target: chatTarget,
    });
    const pendingRequest = this.buildPendingChatRequest(clientRequestId, characterName, trimmedMessage, roomId, {
      includePlayer: true,
      includePlaceholder: false,
      placeholderSpeaker: activeChannelKey === 'room' ? 'Narrator' : pendingResponder.speaker,
      placeholderType: pendingResponder.type,
      target: chatTarget,
    });

    this.prefetchSessionViews();
    this.bus.emit('room:view-refresh-intent', {
      roomId,
      force: true,
      preserveExisting: true,
      reason: 'chat-submit-start',
    });

    try {
      if (!queueOnly) {
        this.roomChatBusy = true;
      }
      if (queueOnly) {
        this.roomChatDeferredMessages.push({
          requestId: clientRequestId,
          speaker: characterName,
          message: trimmedMessage,
          roomId,
          campaignId,
          characterId,
          channel: activeChannelKey,
          pendingRequest,
          target: chatTarget,
        });
        this.updateQueuedChatStatus(this.roomChatDeferredMessages.length);
        return {
          success: true,
          data: {
            queued: true,
          },
        };
      }
      return await this.postChatMessage(campaignId, roomId, characterName, trimmedMessage, characterId, {
        clientRequestId,
        pendingRequest,
        channelKey: activeChannelKey,
        context: chatTarget.context,
        target: chatTarget,
      });
    } catch (error) {
      this.settlePendingChatRequest(pendingRequest, {
        removePlayer: false,
      });
      throw error;
    } finally {
      if (!queueOnly) {
        if (this.roomChatDeferredMessages.length > 0) {
          this.roomChatQueueDraining = true;
          this.roomChatBusy = false;
          try {
            await this.flushDeferredRoomMessages(campaignId, roomId, characterId);
          } finally {
            this.roomChatBusy = false;
            this.roomChatQueueDraining = false;
          }
        } else {
          this.roomChatBusy = false;
        }
      }
    }
  }

  async postChatMessage(campaignId, roomId, speaker, message, characterId = null, options = {}) {
    const supportsStreaming = typeof ReadableStream !== 'undefined';
    const chatTarget = this.buildChatRenderTarget(options.target || {
      view: 'room',
      channelKey: options.channelKey,
      context: options.context,
    });
    const roomChannel = (chatTarget.channelKey || 'room') === 'room';
    const shouldStream = supportsStreaming && !options.suppressGm;
    const useStreamTransport = shouldStream && !roomChannel;
    const responseMode = options.responseMode || 'actor_scoped';
    const includeLegacyOverlay = typeof options.includeLegacyOverlay === 'boolean'
      ? options.includeLegacyOverlay
      : false;
    const backendRequestId = options.clientRequestId || `chat-${Date.now()}`;
    this.bus.emit('game:backend-request-start', {
      requestId: backendRequestId,
      label: 'Waiting for narrator response...',
      source: 'chat',
    });

    try {
      const response = await fetch(
        `/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/chat`,
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
          body: JSON.stringify({
            speaker,
            message,
            type: 'player',
            character_id: characterId,
            channel: chatTarget.channelKey,
            stream: useStreamTransport,
            client_request_id: options.clientRequestId || '',
            suppress_gm: Boolean(options.suppressGm),
            continue_gm: Boolean(options.continueGm),
            response_mode: responseMode,
            include_legacy_overlay: includeLegacyOverlay,
          }),
        }
      );

      if (!response.ok) {
        const result = await response.json().catch(() => ({}));
        const errorCode = String(result?.error_code || result?.debug?.error_code || '').trim().toLowerCase();
        const resultError = String(result?.error || '').trim();
        const roomNotReady = (
          errorCode === 'room_not_ready' ||
          (response.status === 409 && /active room|encounter actor|room chat/i.test(resultError))
        );
        if (roomNotReady) {
          const roomNotReadyError = new Error('Room is still loading. Try again in a moment.');
          roomNotReadyError.code = 'room_not_ready';
          roomNotReadyError.status = response.status;
          throw roomNotReadyError;
        }
        const debugId = String(result?.debug?.debug_id || '').trim();
        const debugClass = String(result?.debug?.exception_class || '').trim();
        const debugMessage = String(result?.debug?.message || '').trim();
        if (result?.debug?.exception_class || result?.debug?.message) {
          console.error(`[RoomChat] JSON POST debug ${debugClass || 'Error'}: ${debugMessage || '(no message)'}`, {
            requestId: options.clientRequestId || null,
            roomId,
            campaignId,
            characterId,
            debug: result.debug,
          });
        }
        let errorText = result.error || `HTTP ${response.status}`;
        if (debugClass || debugMessage) {
          const details = [debugClass, debugMessage].filter(Boolean).join(': ');
          if (details && !errorText.includes(details)) {
            errorText += ` [${details}]`;
          }
        }
        if (debugId && !errorText.includes(debugId)) {
          errorText += ` [debug ${debugId}]`;
        }
        throw new Error(errorText);
      }

      const contentType = response.headers.get('content-type') || '';
      if (useStreamTransport && contentType.includes('application/x-ndjson') && response.body?.getReader) {
        return await this.consumeStreamedChatResponse(response, {
          ...options,
          target: chatTarget,
        });
      }

      const result = await response.json();
      if (!result.success) {
        throw new Error(result.error || 'Unknown error');
      }
      const responseData = this.resolveAuthoritativeRoomChatData(result.data || result);

      this.stateManager?.hexmap?.gameCoordinator?.applyAuthoritativeUpdate?.(responseData);
      const pending = options.pendingRequest || null;
      if (pending) {
        this.settlePendingChatRequest(pending, {
          removePlayer: false,
        });
      } else {
        this.appendChatLineToTarget(chatTarget, speaker, message, 'player', {
          ...(responseData?.message || {}),
          source: 'room-response',
          authority: 'authoritative',
          messageClass: 'authoritative_transcript',
        });
      }

      if (responseData?.turn_logs?.length) {
        for (const logMsg of responseData.turn_logs) {
          if (!this.shouldRenderTurnLogLine(logMsg, chatTarget)) {
            continue;
          }
          this.appendChatLineToTarget(chatTarget, logMsg.speaker || 'System', logMsg.message || '', logMsg.type || 'system', {
            ...logMsg,
            source: 'room-response',
            authority: 'authoritative',
            messageClass: 'authoritative_transcript',
          });
        }
      }

      if (responseData?.gm_response) {
        this.renderPendingGmResponse(pending, responseData.gm_response);
      } else if (!options.suppressGm && !options.continueGm) {
        await this.loadChatHistory({ force: true });
      }

      if (responseData?.npc_interjections?.length) {
        for (const npcMsg of responseData.npc_interjections) {
          const sequenceIndex = Number(npcMsg.sequence_index);
          this.appendChatLineToTarget(chatTarget, npcMsg.speaker, npcMsg.message, 'npc', {
            ...npcMsg,
            sourceMessageId: Number.isFinite(sequenceIndex) ? sequenceIndex : undefined,
            source: 'room-response',
            authority: 'authoritative',
            messageClass: 'authoritative_transcript',
          });
        }
      }

      const questHexmap = this.stateManager?.hexmap || null;
      let questJournalRefreshed = false;
      if (responseData?.quest_updates?.length) {
        await questHexmap?.applyQuestUpdates?.(responseData.quest_updates);
        questJournalRefreshed = true;
      }

      if (!questJournalRefreshed && typeof questHexmap?.refreshQuestJournalFromApi === 'function') {
        await questHexmap.refreshQuestJournalFromApi();
      }

      const completedCharacterId = Number(
        questHexmap?.launchContext?.character_id
        || questHexmap?.launchCharacter?.id
        || questHexmap?.characterData?.id
        || 0
      ) || null;
      if (completedCharacterId) {
        const inventoryContext = this.stateManager?.hexmap?.uiManager?.currentCharacterInventoryContext;
        if (inventoryContext && String(inventoryContext.characterId || '') === String(completedCharacterId)) {
          await this.stateManager?.hexmap?.uiManager?.refreshCharacterInventoryFromApi?.({
            ...inventoryContext,
            campaignId: questHexmap?.resolveCampaignId?.() || Number(questHexmap?.launchContext?.campaign_id || 0) || null,
          });
        }
        await questHexmap?.loadCharacterFromApi?.(completedCharacterId);
        await questHexmap?.refreshQuestJournalFromApi?.();
      }

      if (responseData?.navigation?.target_room_id) {
        this.handleNavigationResult(responseData.navigation);
      }

      const pinnedRoomId = this.resolvePinnedChatRoomTarget(chatTarget?.context?.roomId, roomId);
      if (pinnedRoomId) {
        this.bus.emit('room:view-refresh-intent', {
          roomId: pinnedRoomId,
          force: true,
          preserveExisting: true,
          reason: 'chat-response-complete',
        });
      }

      this.invalidateChatCaches({
        room: true,
        sessionViews: ['party', 'gm-private', 'system-log'],
      });
      options.onPrimaryResponse?.(result);
      this.logChatTimingSummary({ ...result, data: responseData }, pending);
      this.prefetchSessionViews();
      return result;
    } finally {
      this.bus.emit('game:backend-request-end', { requestId: backendRequestId, source: 'chat' });
    }
  }

  resolveAuthoritativeRoomChatData(resultData = {}) {
    const data = resultData && typeof resultData === 'object' ? resultData : {};
    const actorResponse = data.actor_response && typeof data.actor_response === 'object'
      ? data.actor_response
      : null;
    if (!actorResponse) {
      return data;
    }

    // Prefer actor-scoped projection surfaces while preserving any additional
    // top-level compatibility data for transition-mode consumers.
    const runtimeSnapshot = actorResponse.runtime_snapshot || data.runtime_snapshot || null;
    return {
      ...data,
      ...actorResponse,
      runtime_snapshot: runtimeSnapshot,
      snapshot_id: actorResponse.snapshot_id
        ?? data.snapshot_id
        ?? runtimeSnapshot?.snapshot_id
        ?? runtimeSnapshot?.game_state?.snapshot_id
        ?? null,
      state_version: actorResponse.state_version
        ?? data.state_version
        ?? runtimeSnapshot?.state_version
        ?? runtimeSnapshot?.game_state?.state_version
        ?? null,
      event_cursor: actorResponse.event_cursor
        ?? data.event_cursor
        ?? actorResponse.event_log_cursor
        ?? data.event_log_cursor
        ?? runtimeSnapshot?.event_cursor
        ?? runtimeSnapshot?.event_log_cursor
        ?? runtimeSnapshot?.game_state?.event_cursor
        ?? runtimeSnapshot?.game_state?.event_log_cursor
        ?? null,
      event_log_cursor: actorResponse.event_log_cursor
        ?? data.event_log_cursor
        ?? runtimeSnapshot?.event_log_cursor
        ?? runtimeSnapshot?.game_state?.event_log_cursor
        ?? null,
      available_actions: actorResponse.available_actions ?? data.available_actions ?? null,
      action_contract: actorResponse.action_contract ?? data.action_contract ?? null,
      action_option_families: actorResponse.action_option_families ?? data.action_option_families ?? null,
    };
  }

  isRoomNotReadyError(error) {
    if (!error) {
      return false;
    }
    const code = String(error.code || '').trim().toLowerCase();
    if (code === 'room_not_ready') {
      return true;
    }
    const message = String(error.message || '').trim().toLowerCase();
    return (
      message.includes('room is still loading') ||
      (message.includes('http 409') && (
        message.includes('active room') ||
        message.includes('encounter actor') ||
        message.includes('room chat')
      ))
    );
  }

  setupChannelTabs() {
    const tabContainer = this._el.chatChannelTabs;
    if (!tabContainer) return;

    tabContainer.addEventListener('click', (e) => {
      const tab = e.target.closest('.chat-channel-tab');
      if (!tab) return;

      const channelKey = tab.dataset.channel;
      if (!channelKey || channelKey === this.activeChannel) return;

      this.switchChannel(channelKey);
    });
  }

  renderChannelTabs() {
    const container = this._el.chatChannelTabs;
    if (!container) return;

    container.innerHTML = '';

    for (const [key, ch] of Object.entries(this.channels)) {
      if (!(ch.active ?? true)) continue;

      const tab = document.createElement('button');
      tab.className = 'chat-channel-tab';
      if (key === this.activeChannel) {
        tab.classList.add('chat-channel-tab--active');
      }
      tab.dataset.channel = key;
      tab.title = ch.description || ch.label || key;
      tab.textContent = ch.label || key;

      // Add close button for non-room channels.
      if (key !== 'room') {
        const close = document.createElement('span');
        close.className = 'chat-channel-tab__close';
        close.textContent = '\u00D7';
        close.title = 'Close channel';
        close.addEventListener('click', (e) => {
          e.stopPropagation();
          this.closeChannel(key);
        });
        tab.appendChild(close);
      }

      container.appendChild(tab);
    }
  }

  resolvePinnedChatRoomId() {
    const activeRoomId = String(this.stateManager?.hexmap?.resolveActiveRoomId?.() || '').trim();
    if (activeRoomId) {
      return activeRoomId;
    }

    const launchRoomId = String(this.stateManager?.hexmap?.launchContext?.room_id || '').trim();
    if (launchRoomId) {
      return launchRoomId;
    }

    if (typeof window !== 'undefined' && window.location?.search) {
      const urlRoomId = String(new URLSearchParams(window.location.search).get('room_id') || '').trim();
      if (urlRoomId) {
        return urlRoomId;
      }
    }

    return this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
  }

  resolvePinnedChatRoomTarget(preferredRoomId = null, fallbackRoomId = null) {
    const preferred = String(preferredRoomId || '').trim();
    if (preferred) {
      return preferred;
    }

    const pinned = this.resolvePinnedChatRoomId();
    if (pinned) {
      return pinned;
    }

    const fallback = String(fallbackRoomId || '').trim();
    return fallback || null;
  }

  getChatContext() {
    const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
    const roomId = this.resolvePinnedChatRoomId();
    const characterId = this.resolveActiveChatCharacterId();
    const mapId = String(
      this.stateManager?.hexmap?.dungeonData?.map_id
      || this.stateManager?.hexmap?.launchContext?.map_id
      || this.stateManager?.hexmap?.stateManager?.get?.('mapId')
      || ''
    ).trim();

    return {
      campaignId,
      roomId,
      characterId,
      mapId: mapId || null,
    };
  }

  isChatCacheFresh(entry, ttlMs = this.chatCacheTtlMs) {
    return Boolean(entry && (Date.now() - entry.storedAt) < ttlMs);
  }

  setCachedChatPayload(store, key, payload) {
    if (!key) {
      return payload;
    }
    store.set(key, {
      storedAt: Date.now(),
      payload,
    });
    return payload;
  }

  getCachedChatPayload(store, key, ttlMs = this.chatCacheTtlMs) {
    if (!key) {
      return null;
    }
    const entry = store.get(key);
    return this.isChatCacheFresh(entry, ttlMs) ? entry.payload : null;
  }

  buildRoomChatCacheKey(context = null, channelKey = null) {
    const resolved = context || this.getChatContext();
    if (!resolved.campaignId || !resolved.roomId) {
      return '';
    }
    return [
      'room',
      resolved.campaignId,
      resolved.roomId,
      resolved.mapId || '',
      resolved.characterId || 0,
      channelKey || this.activeChannel || 'room',
    ].join(':');
  }

  buildSessionViewCacheKey(view, context = null) {
    const resolved = context || this.getChatContext();
    if (!resolved.campaignId || !view || view === 'room') {
      return '';
    }

    switch (view) {
      case 'gm-private':
        if (!resolved.characterId) {
          return '';
        }
        return ['session', view, resolved.campaignId, resolved.characterId].join(':');

      case 'party':
      case 'system-log':
        return ['session', view, resolved.campaignId].join(':');

      default:
        return '';
    }
  }

  buildChatViewStateKey(view = this.activeSessionView, context = null, channelKey = null) {
    const resolved = context || this.getChatContext();
    if (!resolved.campaignId || !view) {
      return '';
    }

    if (view === 'room') {
      if (!resolved.roomId) {
        return '';
      }
      return [
        'view',
        'room',
        resolved.campaignId,
        resolved.roomId,
        resolved.characterId || 0,
        this.resolveChatChannelKey(view, channelKey),
      ].join(':');
    }

    return this.buildSessionViewCacheKey(view, resolved);
  }

  /**
   * Read the canonical committed event cursor owned by the coordinator's
   * RuntimeStateStore. ChatPanel does not own an event cursor; it projects the
   * single committed cursor space so room chat and system log can never drift.
   *
   * @returns {number}
   */
  getCoordinatorEventCursor() {
    const coordinator = this.stateManager?.hexmap?.gameCoordinator || null;
    const snapshotCursor = Number(coordinator?.runtimeStateStore?.getSnapshot?.()?.eventCursor ?? NaN);
    if (Number.isFinite(snapshotCursor) && snapshotCursor >= 0) {
      return snapshotCursor;
    }
    const coordinatorCursor = Number(coordinator?.eventCursor ?? NaN);
    return Number.isFinite(coordinatorCursor) && coordinatorCursor >= 0 ? coordinatorCursor : 0;
  }

  resolveChatChannelKey(view = this.activeSessionView, channelKey = null) {
    const normalizedView = String(view || this.activeSessionView || 'room').trim() || 'room';
    const explicitChannel = String(channelKey || '').trim();
    if (explicitChannel) {
      return explicitChannel;
    }
    if (normalizedView === 'room') {
      return String(this.activeChannel || 'room').trim() || 'room';
    }
    return normalizedView;
  }

  buildChatLineContentKey(line = {}) {
    const normalized = this.normalizeChatLineRecord(line);
    return [
      normalized.speaker,
      normalized.type,
      normalized.message,
    ].join('|');
  }

  buildChatLineExactKey(line = {}) {
    const normalized = this.normalizeChatLineRecord(line);
    if (normalized.messageId) {
      return `message:${normalized.messageId}`;
    }
    if (normalized.sourceMessageId) {
      return `source:${normalized.sourceMessageId}`;
    }
    if (normalized.sequenceIndex) {
      return `sequence:${normalized.sequenceIndex}`;
    }
    if (normalized.lineId) {
      return `line:${normalized.lineId}`;
    }
    return `content:${this.buildChatLineContentKey(normalized)}`;
  }

  normalizeChatLineRecord(line = {}) {
    const normalizedView = String(line.view || this.activeSessionView || 'room').trim() || 'room';
    const normalizedChannel = this.resolveChatChannelKey(normalizedView, line.channel || line.channelKey);
    const normalizedSource = String(line.source || '').trim() || 'local-ui';
    const normalizedAuthority = String(line.authority || '').trim()
      || (normalizedSource.startsWith('local') ? 'local' : 'authoritative');
    let normalizedMessageClass = String(line.messageClass || '').trim()
      || (normalizedAuthority === 'authoritative' ? 'authoritative_transcript' : 'local_ui_notice');
    const normalizedMessage = String(line.message || '').trim();
    if (normalizedMessageClass === 'authoritative_transcript') {
      if (/^Objective completed\b/i.test(normalizedMessage)) {
        normalizedMessageClass = 'quest_objective_completion';
      } else if (/^Quest completed\b/i.test(normalizedMessage)) {
        normalizedMessageClass = 'quest_completion';
      }
    }

    const turnPrompt = Boolean(line.turnPrompt || line.turn_prompt);
    const transient = (this.disableTemporaryChatLines !== false)
      ? false
      : (Boolean(line.transient) && !turnPrompt);

    return {
      speaker: String(line.speaker || ''),
      message: String(line.message || ''),
      type: String(line.type || 'npc'),
      transient,
      persistent: typeof line.persistent === 'boolean' ? line.persistent : !transient,
      lineId: String(line.lineId || ''),
      messageId: Number.isFinite(Number(line.messageId)) ? Number(line.messageId) : null,
      sourceMessageId: Number.isFinite(Number(line.sourceMessageId)) ? Number(line.sourceMessageId) : null,
      originMessageId: Number.isFinite(Number(line.originMessageId)) ? Number(line.originMessageId) : null,
      sequenceIndex: Number.isFinite(Number(line.sequenceIndex ?? line.sequence_index)) ? Number(line.sequenceIndex ?? line.sequence_index) : null,
      created: Number.isFinite(Number(line.created)) ? Number(line.created) : 0,
      source: normalizedSource,
      authority: normalizedAuthority,
      messageClass: normalizedMessageClass,
      channel: normalizedChannel,
      view: normalizedView,
      requestId: String(line.requestId || ''),
      eventId: String(line.eventId || ''),
      internalLog: Boolean(line.internalLog || line.internal_log),
      turnPrompt,
      turnRole: String(line.turnRole || line.turn_role || ''),
      turnName: String(line.turnName || line.turn_name || ''),
      turnIndex: Number.isFinite(Number(line.turnIndex ?? line.turn_index)) ? Number(line.turnIndex ?? line.turn_index) : null,
      initiativeTotal: Number.isFinite(Number(line.initiativeTotal ?? line.initiative_total)) ? Number(line.initiativeTotal ?? line.initiative_total) : null,
      initiativeRoll: Number.isFinite(Number(line.initiativeRoll ?? line.initiative_roll)) ? Number(line.initiativeRoll ?? line.initiative_roll) : null,
      initiativeModifier: Number.isFinite(Number(line.initiativeModifier ?? line.initiative_modifier)) ? Number(line.initiativeModifier ?? line.initiative_modifier) : null,
    };
  }

  mergeChatLineRecord(existing = {}, incoming = {}) {
    const base = this.normalizeChatLineRecord(existing);
    const next = this.normalizeChatLineRecord(incoming);
    return {
      ...base,
      ...next,
      speaker: next.speaker || base.speaker,
      message: next.message || base.message,
      type: next.type || base.type,
      transient: base.transient && next.transient,
      lineId: next.lineId || base.lineId,
      messageId: next.messageId || base.messageId,
      sourceMessageId: next.sourceMessageId || base.sourceMessageId,
      originMessageId: next.originMessageId || base.originMessageId,
      sequenceIndex: next.sequenceIndex || base.sequenceIndex,
      created: next.created || base.created || 0,
      persistent: next.persistent || base.persistent,
      source: next.source || base.source,
      authority: next.authority || base.authority,
      messageClass: next.messageClass || base.messageClass,
      channel: next.channel || base.channel,
      view: next.view || base.view,
      requestId: next.requestId || base.requestId,
      eventId: next.eventId || base.eventId,
    };
  }

  findEquivalentLocalPlayerEchoRecordIndex(records = [], incoming = {}) {
    const normalizedIncoming = this.normalizeChatLineRecord(incoming);
    if (normalizedIncoming.type !== 'player' || normalizedIncoming.transient) {
      return -1;
    }

    const transcript = this.extractEncounterTranscriptBody(normalizedIncoming.message);
    if (!transcript) {
      return -1;
    }

    const bodyKey = this.normalizeChatComparableText(transcript.body);
    if (!bodyKey) {
      return -1;
    }
    const speakerKey = this.normalizeChatComparableText(normalizedIncoming.speaker || transcript.actor || '');

    for (let index = records.length - 1; index >= 0; index -= 1) {
      const candidate = this.normalizeChatLineRecord(records[index]);
      if (candidate.transient || candidate.type !== 'player') {
        continue;
      }
      if (this.extractEncounterTranscriptBody(candidate.message)) {
        continue;
      }

      const candidateBodyKey = this.normalizeChatComparableText(candidate.message);
      if (!candidateBodyKey || candidateBodyKey !== bodyKey) {
        continue;
      }

      const candidateSpeakerKey = this.normalizeChatComparableText(candidate.speaker || '');
      if (
        speakerKey
        && candidateSpeakerKey
        && candidateSpeakerKey !== speakerKey
        && !String(candidate.lineId || '').startsWith('chat-player-')
      ) {
        continue;
      }

      const looksLikeLocalEcho = candidate.authority === 'local'
        || candidate.messageClass === 'local_ui_notice'
        || String(candidate.lineId || '').startsWith('chat-player-');
      if (looksLikeLocalEcho) {
        return index;
      }
    }

    return -1;
  }

  hasCanonicalTranscriptOrder(line = {}) {
    const normalized = this.normalizeChatLineRecord(line);
    return normalized.sequenceIndex !== null
      || normalized.eventId !== ''
      || normalized.messageId !== null
      || normalized.sourceMessageId !== null;
  }

  normalizeChatLineRecords(lines = [], options = {}) {
    return (Array.isArray(lines) ? lines : []).map((line) => this.normalizeChatLineRecord({
      ...line,
      ...options,
      speaker: line?.speaker,
      message: line?.message,
      type: line?.type,
      transient: typeof line?.transient === 'boolean' ? line.transient : options.transient,
      persistent: typeof line?.persistent === 'boolean' ? line.persistent : options.persistent,
      lineId: line?.lineId,
      messageId: line?.messageId,
      sourceMessageId: line?.sourceMessageId,
      sequenceIndex: line?.sequenceIndex ?? line?.sequence_index,
      created: line?.created,
      source: line?.source || options.source,
      authority: line?.authority || options.authority,
      messageClass: line?.messageClass || options.messageClass,
      channel: line?.channel || line?.channelKey || options.channel || options.channelKey,
      view: line?.view || options.view,
      requestId: line?.requestId || options.requestId,
      eventId: line?.eventId || options.eventId,
    }));
  }

  mergeRememberedChatLines(existingLines = [], incomingLines = []) {
    const merged = (Array.isArray(existingLines) ? existingLines : [])
      .map((line) => this.normalizeChatLineRecord(line))
      .filter((line) => line.message !== '');

    (Array.isArray(incomingLines) ? incomingLines : []).forEach((line) => {
      const normalized = this.normalizeChatLineRecord(line);
      if (!normalized.message) {
        return;
      }

      const exactKey = this.buildChatLineExactKey(normalized);
      const exactIndex = merged.findIndex((candidate) => this.buildChatLineExactKey(candidate) === exactKey);
      if (exactIndex !== -1) {
        merged[exactIndex] = this.mergeChatLineRecord(merged[exactIndex], normalized);
        return;
      }

      const localEchoIndex = this.findEquivalentLocalPlayerEchoRecordIndex(merged, normalized);
      if (localEchoIndex !== -1) {
        merged[localEchoIndex] = this.mergeChatLineRecord(merged[localEchoIndex], normalized);
        return;
      }

      const contentKey = this.buildChatLineContentKey(normalized);
      const contentIndex = merged.findIndex((candidate) => {
        if (candidate.transient || normalized.transient) {
          return false;
        }
        return this.buildChatLineContentKey(candidate) === contentKey;
      });
      if (contentIndex !== -1) {
        merged[contentIndex] = this.mergeChatLineRecord(merged[contentIndex], normalized);
        return;
      }

      merged.push(normalized);
    });

    return merged.filter((line) => !line.transient && line.message !== '');
  }

  getRememberedChatLines(view = this.activeSessionView, options = {}) {
    const key = this.buildChatViewStateKey(view, options.context, options.channelKey);
    if (!key) {
      return [];
    }
    return this.chatViewStateCache.get(key) || [];
  }

  rememberChatLines(view = this.activeSessionView, lines = [], options = {}) {
    const key = this.buildChatViewStateKey(view, options.context, options.channelKey);
    if (!key) {
      return [];
    }
    const existing = options.replace ? [] : (this.chatViewStateCache.get(key) || []);
    const merged = this.mergeRememberedChatLines(existing, lines);
    this.chatViewStateCache.set(key, merged);
    return merged;
  }

  syncCurrentChatViewState(view = this.activeSessionView, options = {}) {
    const lines = this.collectRenderedChatMessages();
    this.rememberChatLines(view, lines, {
      ...options,
      replace: true,
    });
  }

  invalidateChatCaches({ room = false, sessionViews = [] } = {}) {
    if (room) {
      const context = this.getChatContext();
      const roomPrefix = ['room', context.campaignId || '', context.roomId || ''].join(':');
      for (const key of this.roomChatCache.keys()) {
        if (key.startsWith(roomPrefix)) {
          this.roomChatCache.delete(key);
        }
      }
    }

    if (Array.isArray(sessionViews) && sessionViews.length > 0) {
      const context = this.getChatContext();
      for (const view of sessionViews) {
        const key = this.buildSessionViewCacheKey(view, context);
        if (key) {
          this.sessionViewCache.delete(key);
        }
      }
    }
  }

  invalidateCrossViewChatCaches(options = {}) {
    this.invalidateChatCaches({
      room: options?.room === true,
      sessionViews: ['party', 'gm-private', 'system-log'],
    });
  }

  renderRoomChatHistory(result) {
    if (!result?.success || !result.data?.messages) {
      console.warn('[ChatPanel] renderRoomChatHistory: bad result', { success: result?.success, hasMessages: !!result?.data?.messages });
      this._roomHistoryHasEncounterTranscript = false;
      return;
    }
    const requestToken = Number(result?.requestToken || 0);
    if (requestToken > 0 && requestToken < this._roomHistoryLastShellRequestToken) {
      return;
    }
    if (requestToken > 0) {
      this._roomHistoryLastShellRequestToken = requestToken;
    }

    const context = this.getChatContext();
    const activeRoomId = String(context?.roomId || '').trim();
    const payloadRoomId = String(result?.roomId || result?.data?.roomId || result?.data?.room_id || '').trim();
    if (activeRoomId && payloadRoomId && payloadRoomId !== activeRoomId) {
      console.info('[ChatPanel] Ignored stale room chat history payload', {
        activeRoomId,
        payloadRoomId,
      });
      return;
    }

    const incoming = result.data.messages.map((msg, index) => {
      const timestamp = String(msg.timestamp || '').trim();
      const created = timestamp !== '' ? Date.parse(timestamp) || 0 : 0;
      const sequenceIndex = Number(msg.sequence_index);
      if (!Number.isInteger(sequenceIndex) || sequenceIndex <= 0) {
        throw new Error(`room-chat-history-v1 contract violation: missing valid sequence_index at message ${index}`);
      }
      return {
        speaker: msg.speaker,
        message: msg.message,
        type: msg.type,
        lineId: timestamp !== '' ? `${timestamp}:${index}` : `room-history:${index}:${msg.speaker || ''}:${msg.type || ''}`,
        sourceMessageId: sequenceIndex,
        created,
        source: 'room-history',
        authority: 'authoritative',
        messageClass: String(msg.message_class || '').trim() || 'authoritative_transcript',
        channel: this.activeChannel,
        view: 'room',
      };
    });
    const clarifiedIncoming = this.clarifyLeadingQuestNarratorTiming(incoming);
    this._roomHistoryHasEncounterTranscript = clarifiedIncoming.some((line) => this.isEncounterTranscriptLikeLine(line));

    const merged = this.rememberChatLines('room', clarifiedIncoming, {
      context,
      channelKey: this.activeChannel,
    });
    console.log('[ChatPanel] renderRoomChatHistory:render', { incoming: clarifiedIncoming.length, merged: merged.length });
    this.renderChatLineRecords(merged, 'room', {
      context,
      channelKey: this.activeChannel,
    });

    this.updateChatSummary(merged, {
      emptyText: 'Quick summary: No one has said anything in this room yet.',
    });

    const historyRoomId = String(activeRoomId || payloadRoomId || this._occupantPresenceRoomId || '').trim();
    if (historyRoomId) {
      this._occupantPresenceHistoryRenderedRoomId = historyRoomId;
    }
    if (
      historyRoomId
      && this._occupantPresenceEntries.length > 0
      && !this.hasRoomOccupantPresenceLines(historyRoomId, 'present')
    ) {
      this.renderCurrentRoomOccupantsAsPresent();
    }

    this.scrollChatToBottom({ defer: true });
  }

  renderCurrentRoomOccupantsAsPresent() {
    if (this.activeSessionView !== 'room' || this.activeChannel !== 'room') {
      return;
    }
    const roomId = String(this.getChatContext()?.roomId || this._occupantPresenceRoomId || '').trim();
    if (!roomId) {
      return;
    }
    if (this._occupantPresenceRoomId !== roomId) {
      this._occupantPresenceRoomId = roomId;
    }
    this.clearRoomOccupantPresenceLines(roomId, 'present');
    if (this._occupantPresenceEntries.length > 0) {
      this.renderRoomOccupantPresenceHeader(this._occupantPresenceEntries, roomId);
    }
    this.enforceRoomOccupantPortraitSizing();
    this.decorateSpeakerPortraitsInChatLog();
  }

  normalizeRoomOccupantPresenceEntries(occupants = []) {
    if (!Array.isArray(occupants)) {
      return [];
    }
    const normalized = [];
    const seen = new Set();
    occupants.forEach((occupant) => {
      if (!occupant || typeof occupant !== 'object') {
        return;
      }
      const rawType = String(occupant?.occupant_type || '').trim().toLowerCase();
      const isActor = rawType === 'npc' || rawType === 'player_character' || rawType === 'player' || occupant?.is_party === true;
      if (!isActor) {
        return;
      }
      if (occupant?.state?.hidden === true) {
        return;
      }

      const id = String(
        occupant?.occupant_id
        || occupant?.entity_id
        || occupant?.entity_ref
        || occupant?.content_id
        || occupant?.label
        || ''
      ).trim();
      if (!id || seen.has(id)) {
        return;
      }
      seen.add(id);

      const name = String(
        occupant?.label
        || occupant?.presentation?.display_name
        || occupant?.state?.metadata?.display_name
        || occupant?.state?.metadata?.name
        || occupant?.name
        || id
      ).trim() || id;
      const portraitUrl = String(
        occupant?.presentation?.portrait_url
        || occupant?.presentation?.portrait
        || occupant?.state?.metadata?.portrait_url
        || occupant?.state?.metadata?.portrait
        || ''
      ).trim();
      const kind = rawType === 'npc' ? 'NPC' : 'PC';

      normalized.push({
        id,
        name,
        kind,
        portraitUrl,
      });
    });

    normalized.sort((left, right) => {
      if (left.kind !== right.kind) {
        return left.kind === 'PC' ? -1 : 1;
      }
      return left.name.localeCompare(right.name);
    });
    return normalized;
  }

  renderRoomOccupantPresenceSnapshot(entries = [], status = 'Present', roomId = '') {
    if (this.activeSessionView !== 'room' || this.activeChannel !== 'room') {
      return;
    }
    if (!Array.isArray(entries) || entries.length === 0) {
      return;
    }
    const normalizedStatus = status === 'Entered' ? 'Entered' : 'Present';
    entries.forEach((entry) => {
      const stableId = `room-occupant-presence:${roomId}:${entry.id}:${normalizedStatus.toLowerCase()}`;
      const lineId = normalizedStatus === 'Present'
        ? stableId
        : `${stableId}:${Date.now()}:${Math.random().toString(36).slice(2, 7)}`;
      const line = this.appendChatLine(entry.name, normalizedStatus, 'system', {
        lineId,
        source: 'room-occupants',
        authority: 'local',
        messageClass: 'room_occupant_presence',
        channel: 'room',
        view: 'room',
        suppressRemember: true,
      });
      this.decorateRoomOccupantPresenceLine(line, entry, normalizedStatus, roomId);
    });
  }

  renderRoomOccupantPresenceHeader(entries = [], roomId = '') {
    if (!Array.isArray(entries) || entries.length === 0) {
      return;
    }
    const line = this.appendChatLine('', '', 'system', {
      lineId: `room-occupant-presence:${roomId}:present-header`,
      source: 'room-occupants',
      authority: 'local',
      messageClass: 'room_occupant_presence',
      channel: 'room',
      view: 'room',
      suppressRemember: true,
    });
    if (!(line instanceof HTMLElement)) {
      return;
    }
    line.classList.add('chat-line--occupant-presence', 'chat-line--occupant-presence-header');
    line.dataset.occupantPresence = '1';
    line.dataset.occupantRoomId = String(roomId || '');
    line.dataset.occupantStatus = 'present';

    const messageEl = line.querySelector('.chat-line__message');
    if (!(messageEl instanceof HTMLElement)) {
      return;
    }
    const messageContainer = document.createElement('div');
    messageContainer.className = 'chat-line__message chat-line__message--occupant-presence chat-line__message--occupant-presence-header';
    messageEl.replaceWith(messageContainer);

    const roomName = String(this.currentRoomLabel || '').trim();
    const roomDescription = String(this.currentRoomDescription || '').trim();

    if (roomName) {
      const titleEl = document.createElement('div');
      titleEl.className = 'chat-line__occupant-room-title';
      titleEl.textContent = roomName;
      messageContainer.appendChild(titleEl);
    }
    if (roomDescription) {
      const descriptionEl = document.createElement('div');
      descriptionEl.className = 'chat-line__occupant-room-description';
      descriptionEl.textContent = roomDescription;
      messageContainer.appendChild(descriptionEl);
    }

    const gridEl = document.createElement('div');
    gridEl.className = 'chat-line__occupant-grid';
    const columnCount = (typeof window !== 'undefined' && Number(window.innerWidth || 0) >= 980) ? 3 : 2;
    gridEl.style.display = 'grid';
    gridEl.style.gridTemplateColumns = `repeat(${columnCount}, minmax(0, 1fr))`;
    gridEl.style.gap = '8px';
    gridEl.style.width = '100%';
    gridEl.style.maxWidth = '100%';
    gridEl.style.boxSizing = 'border-box';
    entries.forEach((entry) => {
      const cardEl = document.createElement('div');
      cardEl.className = 'chat-line__occupant-card';
      cardEl.style.width = '100%';
      cardEl.style.minWidth = '0';

      const thumb = document.createElement('span');
      thumb.className = 'chat-line__occupant-thumb';
      if (entry?.portraitUrl) {
        const image = document.createElement('img');
        image.className = 'chat-line__occupant-thumb-image';
        image.src = entry.portraitUrl;
        image.alt = `${entry.name || 'Actor'} portrait`;
        thumb.appendChild(image);
      } else {
        const placeholder = document.createElement('span');
        placeholder.className = 'chat-line__occupant-thumb-placeholder';
        placeholder.textContent = String(entry?.name || '?').trim().charAt(0).toUpperCase() || '?';
        thumb.appendChild(placeholder);
      }

      const nameEl = document.createElement('span');
      nameEl.className = 'chat-line__occupant-name';
      nameEl.textContent = String(entry?.name || '').trim();

      cardEl.appendChild(thumb);
      cardEl.appendChild(nameEl);
      gridEl.appendChild(cardEl);
    });
    messageContainer.appendChild(gridEl);
    this.placeOccupantPresenceHeaderBeforeTranscript(line);
  }

  placeOccupantPresenceHeaderBeforeTranscript(line) {
    if (!(line instanceof HTMLElement) || line.dataset?.occupantPresence !== '1') {
      return;
    }
    const log = this._el?.chatLog;
    if (!log || line.parentElement !== log) {
      return;
    }
    const firstTranscriptLine = Array.from(log.children).find((candidate) => (
      candidate instanceof HTMLElement
      && candidate !== line
      && candidate.dataset?.occupantPresence !== '1'
    ));
    if (firstTranscriptLine instanceof HTMLElement) {
      log.insertBefore(line, firstTranscriptLine);
    }
  }

  decorateRoomOccupantPresenceLine(line, entry, status, roomId) {
    if (!(line instanceof HTMLElement)) {
      return;
    }
    if (line.querySelector('.chat-line__occupant-thumb')) {
      return;
    }

    line.classList.add('chat-line--occupant-presence');
    line.dataset.occupantPresence = '1';
    line.dataset.occupantRoomId = String(roomId || '');
    line.dataset.occupantStatus = String(status || '').toLowerCase();
    line.dataset.occupantRef = String(entry?.id || '');

    const thumb = document.createElement('span');
    thumb.className = 'chat-line__occupant-thumb';
    thumb.style.width = '60px';
    thumb.style.height = '60px';
    thumb.style.minWidth = '60px';
    thumb.style.minHeight = '60px';
    thumb.style.maxWidth = '60px';
    thumb.style.maxHeight = '60px';
    thumb.style.flex = '0 0 60px';
    if (entry?.portraitUrl) {
      const image = document.createElement('img');
      image.className = 'chat-line__occupant-thumb-image';
      image.src = entry.portraitUrl;
      image.alt = `${entry.name || 'Actor'} portrait`;
      image.width = 60;
      image.height = 60;
      image.style.width = '60px';
      image.style.height = '60px';
      image.style.minWidth = '60px';
      image.style.minHeight = '60px';
      image.style.maxWidth = '60px';
      image.style.maxHeight = '60px';
      image.style.objectFit = 'cover';
      image.style.display = 'block';
      image.style.flex = '0 0 60px';
      thumb.appendChild(image);
    } else {
      const placeholder = document.createElement('span');
      placeholder.className = 'chat-line__occupant-thumb-placeholder';
      placeholder.textContent = String(entry?.name || '?').trim().charAt(0).toUpperCase() || '?';
      thumb.appendChild(placeholder);
    }

    const messageEl = line.querySelector('.chat-line__message');
    if (messageEl) {
      messageEl.classList.add('chat-line__message--occupant-presence');
    }
    const speakerEl = line.querySelector('.chat-line__speaker');
    if (speakerEl) {
      line.insertBefore(thumb, speakerEl);
    } else {
      line.prepend(thumb);
    }
  }

  clearRoomOccupantPresenceLines(roomId = '', status = '') {
    const log = this._el?.chatLog;
    if (!log) {
      return;
    }
    const normalizedRoomId = String(roomId || '').trim();
    const normalizedStatus = String(status || '').trim().toLowerCase();
    Array.from(log.querySelectorAll('.chat-line[data-occupant-presence="1"]')).forEach((line) => {
      const lineRoomId = String(line?.dataset?.occupantRoomId || '').trim();
      const lineStatus = String(line?.dataset?.occupantStatus || '').trim().toLowerCase();
      if (normalizedRoomId && lineRoomId && lineRoomId !== normalizedRoomId) {
        return;
      }
      if (normalizedStatus && lineStatus !== normalizedStatus) {
        return;
      }
      line.remove();
    });
  }

  hasRoomOccupantPresenceLines(roomId = '', status = '') {
    const log = this._el?.chatLog;
    if (!log) {
      return false;
    }
    const normalizedRoomId = String(roomId || '').trim();
    const normalizedStatus = String(status || '').trim().toLowerCase();
    const selector = normalizedStatus
      ? `.chat-line[data-occupant-presence="1"][data-occupant-status="${normalizedStatus}"]`
      : '.chat-line[data-occupant-presence="1"]';
    return Array.from(log.querySelectorAll(selector)).some((line) => {
      if (!normalizedRoomId) {
        return true;
      }
      const lineRoomId = String(line?.dataset?.occupantRoomId || '').trim();
      return lineRoomId === normalizedRoomId;
    });
  }

  enforceRoomOccupantPortraitSizing() {
    const log = this._el?.chatLog;
    if (!log) {
      return;
    }
    Array.from(log.querySelectorAll('[data-occupant-presence="1"] .chat-line__occupant-thumb')).forEach((thumb) => {
      thumb.style.width = '60px';
      thumb.style.height = '60px';
      thumb.style.minWidth = '60px';
      thumb.style.minHeight = '60px';
      thumb.style.maxWidth = '60px';
      thumb.style.maxHeight = '60px';
      thumb.style.flex = '0 0 60px';
    });
    Array.from(log.querySelectorAll('[data-occupant-presence="1"] .chat-line__occupant-thumb-image')).forEach((image) => {
      image.width = 60;
      image.height = 60;
      image.style.width = '60px';
      image.style.height = '60px';
      image.style.minWidth = '60px';
      image.style.minHeight = '60px';
      image.style.maxWidth = '60px';
      image.style.maxHeight = '60px';
      image.style.objectFit = 'cover';
      image.style.display = 'block';
      image.style.flex = '0 0 60px';
    });
  }

  resolveSpeakerPortraitEntry(speaker = '', type = 'npc', lineRecord = {}) {
    const normalizedSpeaker = this.normalizeChatComparableText(speaker);
    if (!normalizedSpeaker) {
      return null;
    }
    if (normalizedSpeaker === 'system' || normalizedSpeaker === 'narrator' || normalizedSpeaker === 'game master' || normalizedSpeaker === 'gm') {
      return null;
    }
    if (String(type || '').trim().toLowerCase() === 'system' && normalizedSpeaker !== 'you') {
      return null;
    }
    if (String(lineRecord?.messageClass || '').trim().toLowerCase() === 'room_occupant_presence') {
      return null;
    }

    const occupantMatches = this._occupantPresenceEntries.filter((entry) => (
      this.normalizeChatComparableText(entry?.name || '') === normalizedSpeaker
    ));
    if (occupantMatches.length > 0) {
      const cachedPortraitUrl = String(this._speakerPortraitByName.get(normalizedSpeaker) || '').trim();
      if (cachedPortraitUrl) {
        const cachedMatch = occupantMatches.find((entry) => String(entry?.portraitUrl || '').trim() === cachedPortraitUrl);
        if (cachedMatch) {
          return cachedMatch;
        }
      }

      const bestMatch = [...occupantMatches].sort((left, right) => {
        const leftPortrait = String(left?.portraitUrl || '').trim();
        const rightPortrait = String(right?.portraitUrl || '').trim();
        if (leftPortrait && !rightPortrait) {
          return -1;
        }
        if (!leftPortrait && rightPortrait) {
          return 1;
        }
        const leftId = String(left?.id || '').trim();
        const rightId = String(right?.id || '').trim();
        return leftId.localeCompare(rightId);
      })[0];

      const chosenPortrait = String(bestMatch?.portraitUrl || '').trim();
      if (chosenPortrait) {
        this._speakerPortraitByName.set(normalizedSpeaker, chosenPortrait);
      }
      return bestMatch;
    }

    const hexmap = this.stateManager?.hexmap || {};
    const characterData = hexmap?.characterData || {};
    const launchCharacter = hexmap?.launchCharacter || {};
    const activeName = String(characterData?.name || launchCharacter?.name || '').trim();
    const activeNameKey = this.normalizeChatComparableText(activeName);
    const activePortrait = String(
      characterData?.portrait_url
      || characterData?.portrait
      || launchCharacter?.portrait_url
      || launchCharacter?.portrait
      || ''
    ).trim();

    if (
      activePortrait
      && (normalizedSpeaker === 'you' || (activeNameKey && normalizedSpeaker === activeNameKey))
    ) {
      this._speakerPortraitByName.set(normalizedSpeaker, activePortrait);
      return {
        name: activeName || speaker,
        portraitUrl: activePortrait,
      };
    }
    return null;
  }

  decorateSpeakerPortraitLine(line, lineRecord = {}) {
    if (!(line instanceof HTMLElement)) {
      return;
    }
    if (line.dataset?.occupantPresence === '1') {
      return;
    }

    const portraitEntry = this.resolveSpeakerPortraitEntry(
      lineRecord?.speaker || line?.dataset?.speaker || '',
      lineRecord?.type || line?.dataset?.type || 'npc',
      lineRecord,
    );
    if (!portraitEntry) {
      line.querySelector('.chat-line__speaker-portrait')?.remove();
      line.classList.remove('chat-line--with-speaker-portrait');
      return;
    }

    let thumb = line.querySelector(':scope > .chat-line__speaker-portrait');
    if (!(thumb instanceof HTMLElement)) {
      thumb = document.createElement('span');
      thumb.className = 'chat-line__speaker-portrait';
    }
    thumb.style.width = '60px';
    thumb.style.height = '60px';
    thumb.style.minWidth = '60px';
    thumb.style.minHeight = '60px';
    thumb.style.maxWidth = '60px';
    thumb.style.maxHeight = '60px';
    thumb.style.flex = '0 0 60px';

    const speakerEl = line.querySelector('.chat-line__speaker');
    if (speakerEl && thumb.parentElement !== line) {
      line.insertBefore(thumb, speakerEl);
    } else if (!speakerEl && thumb.parentElement !== line) {
      line.prepend(thumb);
    }

    if (portraitEntry?.portraitUrl) {
      let image = thumb.querySelector(':scope > .chat-line__speaker-portrait-image');
      if (!(image instanceof HTMLImageElement)) {
        thumb.innerHTML = '';
        image = document.createElement('img');
        image.className = 'chat-line__speaker-portrait-image';
        thumb.appendChild(image);
      }
      const targetSrc = String(portraitEntry.portraitUrl || '').trim();
      const currentSrc = String(image.getAttribute('src') || '').trim();
      if (targetSrc && currentSrc !== targetSrc) {
        image.src = targetSrc;
      }
      image.alt = `${portraitEntry?.name || lineRecord?.speaker || 'Speaker'} portrait`;
      image.width = 60;
      image.height = 60;
      image.style.width = '60px';
      image.style.height = '60px';
      image.style.minWidth = '60px';
      image.style.minHeight = '60px';
      image.style.maxWidth = '60px';
      image.style.maxHeight = '60px';
      image.style.objectFit = 'cover';
      image.style.display = 'block';
      image.style.flex = '0 0 60px';
    } else {
      let placeholder = thumb.querySelector(':scope > .chat-line__speaker-portrait-placeholder');
      if (!(placeholder instanceof HTMLElement)) {
        thumb.innerHTML = '';
        placeholder = document.createElement('span');
        placeholder.className = 'chat-line__speaker-portrait-placeholder';
        thumb.appendChild(placeholder);
      }
      placeholder.textContent = String(portraitEntry?.name || lineRecord?.speaker || '?').trim().charAt(0).toUpperCase() || '?';
    }

    line.classList.add('chat-line--with-speaker-portrait');
  }

  decorateSpeakerPortraitsInChatLog() {
    const log = this._el?.chatLog;
    if (!log) {
      return;
    }
    Array.from(log.querySelectorAll('.chat-line')).forEach((line) => {
      this.decorateSpeakerPortraitLine(line, {
        speaker: String(line?.dataset?.speaker || ''),
        type: String(line?.dataset?.type || 'npc'),
        messageClass: String(line?.dataset?.messageClass || ''),
      });
    });
    this.enforceSpeakerPortraitSizing();
  }

  enforceSpeakerPortraitSizing() {
    const log = this._el?.chatLog;
    if (!log) {
      return;
    }
    Array.from(log.querySelectorAll('.chat-line__speaker-portrait')).forEach((thumb) => {
      thumb.style.width = '60px';
      thumb.style.height = '60px';
      thumb.style.minWidth = '60px';
      thumb.style.minHeight = '60px';
      thumb.style.maxWidth = '60px';
      thumb.style.maxHeight = '60px';
      thumb.style.flex = '0 0 60px';
    });
    Array.from(log.querySelectorAll('.chat-line__speaker-portrait-image')).forEach((image) => {
      image.width = 60;
      image.height = 60;
      image.style.width = '60px';
      image.style.height = '60px';
      image.style.minWidth = '60px';
      image.style.minHeight = '60px';
      image.style.maxWidth = '60px';
      image.style.maxHeight = '60px';
      image.style.objectFit = 'cover';
      image.style.display = 'block';
      image.style.flex = '0 0 60px';
    });
  }

  async loadChannels() {
    const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
    const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
    const characterId = this.resolveActiveChatCharacterId();

    if (!campaignId || !roomId) return null;

    try {
      const url = `/api/campaign/${campaignId}/room/${roomId}/channels${characterId ? '?character_id=' + characterId : ''}`;
      const response = await fetch(url, {
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });
      if (!response.ok) return null;

      const result = await response.json();
      if (!result.success || !result.data) return null;

      this.channels = result.data.channels || { room: { key: 'room', label: 'Room', type: 'room', active: true } };
      this.renderChannelTabs();
      return this.channels;
    } catch (err) {
      console.error('Failed to load channels:', err);
      return null;
    }
  }

  async openChannel(targetEntity, targetName, sourceAbility = 'whisper') {
    const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
    const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
    const characterId = this.resolveActiveChatCharacterId();

    if (!campaignId || !roomId) return;

    const channelKey = sourceAbility === 'whisper'
      ? `whisper:${targetEntity}`
      : `spell:${sourceAbility}:${targetEntity}`;

    try {
      const response = await fetch(`/api/campaign/${campaignId}/room/${roomId}/channels`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
          channel_key: channelKey,
          opened_by: String(characterId),
          target_entity: targetEntity,
          target_name: targetName,
          source_ability: sourceAbility,
        }),
      });

      const result = await response.json();
      if (result.success && result.data?.channel) {
        await this.loadChannels();
        if (!this.channels?.[channelKey]) {
          this.channels[channelKey] = result.data.channel;
          this.renderChannelTabs();
        }
        this.switchChannel(channelKey);
      } else {
        this.appendChatLine('System', result.data?.error || result.error || 'Unable to open channel.', 'system', {
          source: 'local-ui',
          authority: 'local',
          messageClass: 'local_ui_notice',
        });
      }
    } catch (err) {
      console.error('Failed to open channel:', err);
      this.appendChatLine('System', 'Failed to open channel.', 'system', {
        source: 'local-ui',
        authority: 'local',
        messageClass: 'local_ui_notice',
      });
    }
  }

  async closeChannel(channelKey) {
    if (channelKey === 'room') return;

    const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
    const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
    if (!campaignId || !roomId) return;

    try {
      const wasActiveChannel = this.activeChannel === channelKey;
      const response = await fetch(`/api/campaign/${campaignId}/room/${roomId}/channels/${encodeURIComponent(channelKey)}`, {
        method: 'DELETE',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });
      if (!response.ok) {
        throw new Error(`Failed to close channel (${response.status}).`);
      }

      await this.loadChannels();
      if (wasActiveChannel) {
        this.switchChannel('room');
      }
    } catch (err) {
      console.error('Failed to close channel:', err);
    }
  }

  async consumeStreamedChatResponse(response, options = {}) {
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let completeResult = null;
    let primaryReleased = false;
    const pending = options.pendingRequest || null;
    const chatTarget = pending?.target || this.buildChatRenderTarget(options.target || {
      view: 'room',
      channelKey: options.channelKey,
      context: options.context,
    });
    const releasePrimary = (payload = null) => {
      if (primaryReleased) return;
      primaryReleased = true;
      options.onPrimaryResponse?.(payload);
    };

    while (true) {
      const { value, done } = await reader.read();
      buffer += decoder.decode(value || new Uint8Array(), { stream: !done });

      let newlineIndex = buffer.indexOf('\n');
      while (newlineIndex !== -1) {
        const line = buffer.slice(0, newlineIndex).trim();
        buffer = buffer.slice(newlineIndex + 1);

        if (line) {
          let event;
          try {
            event = JSON.parse(line);
          } catch (error) {
            console.warn('Skipping invalid streamed chat event', error);
            event = null;
          }

          if (event) {
            if (event.type === 'player_ack' && event.data) {
              if (pending) {
                const playerLine = this.isChatTargetVisible(pending.target) ? this.findChatLineById(pending.playerLineId) : null;
                if (playerLine) {
                  this.appendChatLine(event.data.speaker || 'You', event.data.message || '', event.data.type || 'player', {
                    ...event.data,
                    replaceLine: playerLine,
                    lineId: pending.playerLineId,
                    pending: false,
                    transient: false,
                    source: 'room-stream',
                    authority: 'authoritative',
                    messageClass: 'authoritative_transcript',
                  });
                }
              } else {
                this.appendChatLineToTarget(chatTarget, event.data.speaker || 'You', event.data.message || '', event.data.type || 'player', {
                  ...event.data,
                  source: 'room-stream',
                  authority: 'authoritative',
                  messageClass: 'authoritative_transcript',
                });
              }
            } else if (event.type === 'thinking' && event.data) {
              const thinkingSpeaker = event.data.speaker || '';
              this.updatePendingChatProgress(
                pending,
                event.data.message || 'Game Master is thinking...',
                event.data.phase || '',
                {
                  speaker: thinkingSpeaker,
                  role: thinkingSpeaker === 'Narrator'
                    ? 'Narrator'
                    : (thinkingSpeaker === 'Initiative Order' ? 'Initiative Order' : ''),
                }
              );
            } else if (event.type === 'gm_response' && event.data) {
              this.renderPendingGmResponse(pending, event.data);
              releasePrimary(event.data);
            } else if (event.type === 'system_message' && event.data) {
              if (!this.shouldRenderTurnLogLine(event.data, chatTarget)) {
                newlineIndex = buffer.indexOf('\n');
                continue;
              }
              this.appendChatLineToTarget(chatTarget, event.data.speaker || 'System', event.data.message || '', event.data.type || 'system', {
                ...event.data,
                source: 'room-stream',
                authority: 'authoritative',
                messageClass: 'authoritative_transcript',
              });
              const turnRole = String(event.data.turn_role || '').trim().toLowerCase();
              const turnName = String(event.data.turn_name || '').trim();
              if (pending && turnName && ['narrator', 'gm', 'npc'].includes(turnRole)) {
                pending.progressPhase = 'speaking';
                pending.progressSpeaker = turnName;
                pending.progressRole = turnRole === 'gm'
                  ? 'GM'
                  : (turnRole === 'narrator' ? 'Narrator' : 'NPC');
              }
            } else if (event.type === 'npc_interjection' && event.data) {
              const sequenceIndex = Number(event.data.sequence_index);
              this.appendChatLineToTarget(chatTarget, event.data.speaker, event.data.message, event.data.type || 'npc', {
                ...event.data,
                sourceMessageId: Number.isFinite(sequenceIndex) ? sequenceIndex : undefined,
                source: 'room-stream',
                authority: 'authoritative',
                messageClass: 'authoritative_transcript',
              });
            } else if (event.type === 'complete') {
              const questHexmap = this.stateManager?.hexmap || null;
              const questCampaignId = questHexmap?.resolveCampaignId?.() || Number(questHexmap?.launchContext?.campaign_id || 0) || null;
              const questCharacterId = Number(questHexmap?.launchContext?.character_id || 0);
              console.log('[ChatPanel] Quest journal debug: streamed complete event received', {
                campaignId: questCampaignId,
                characterId: questCharacterId,
                eventKeys: event.data && typeof event.data === 'object' ? Object.keys(event.data) : [],
              });
              completeResult = {
                success: true,
                data: event.data || {},
              };
              this.stateManager?.hexmap?.gameCoordinator?.applyAuthoritativeUpdate?.(completeResult.data || completeResult);
              console.log('[ChatPanel] Quest journal debug: streamed complete payload summary', {
                campaignId: questCampaignId,
                characterId: questCharacterId,
                hasQuestUpdatesArray: Array.isArray(completeResult.data?.quest_updates),
                questUpdateCount: Array.isArray(completeResult.data?.quest_updates) ? completeResult.data.quest_updates.length : null,
                hasRefreshQuestJournal: typeof questHexmap?.refreshQuestJournalFromApi === 'function',
                hasGmResponse: Boolean(completeResult.data?.gm_response),
                hasNpcInterjections: Array.isArray(completeResult.data?.npc_interjections) ? completeResult.data.npc_interjections.length : 0,
              });
              if (completeResult.data?.navigation?.target_room_id) {
                this.handleNavigationResult(completeResult.data.navigation);
              }
              let questJournalRefreshed = false;
              if (Array.isArray(completeResult.data?.quest_updates) && completeResult.data.quest_updates.length > 0) {
                console.log('[ChatPanel] Quest journal debug: streamed room chat received quest updates', {
                  campaignId: questCampaignId,
                  characterId: questCharacterId,
                  questUpdateCount: completeResult.data.quest_updates.length,
                  questIds: completeResult.data.quest_updates.map((update) => update?.quest_id || update?.quest_key || update?.quest_name || 'unknown'),
                });
                await questHexmap?.applyQuestUpdates?.(completeResult.data.quest_updates);
                console.log('[ChatPanel] Quest journal debug: streamed quest update application finished', {
                  campaignId: questCampaignId,
                  characterId: questCharacterId,
                  questUpdateCount: completeResult.data.quest_updates.length,
                });
                questJournalRefreshed = true;
              }
              if (!questJournalRefreshed && typeof questHexmap?.refreshQuestJournalFromApi === 'function') {
                console.log('[ChatPanel] Quest journal debug: streamed room chat had no quest updates, refreshing journal from API', {
                  campaignId: questCampaignId,
                  characterId: questCharacterId,
                });
                await questHexmap.refreshQuestJournalFromApi();
                console.log('[ChatPanel] Quest journal debug: streamed fallback journal refresh finished', {
                  campaignId: questCampaignId,
                  characterId: questCharacterId,
                });
              }
              const completedCharacterId = Number(
                questHexmap?.launchContext?.character_id
                || questHexmap?.launchCharacter?.id
                || questHexmap?.characterData?.id
                || 0
              ) || null;
              if (completedCharacterId) {
                const inventoryContext = this.stateManager?.hexmap?.uiManager?.currentCharacterInventoryContext;
                if (inventoryContext && String(inventoryContext.characterId || '') === String(completedCharacterId)) {
                  await this.stateManager?.hexmap?.uiManager?.refreshCharacterInventoryFromApi?.({
                    ...inventoryContext,
                    campaignId: questCampaignId,
                  });
                }
                await questHexmap?.loadCharacterFromApi?.(completedCharacterId);
                await questHexmap?.refreshQuestJournalFromApi?.();
              }
              this.settlePendingChatRequest(pending, {
                removePlayer: false,
              });
              releasePrimary(completeResult);
            } else if (event.type === 'error') {
              console.error('[RoomChat] streamed error event', {
                requestId: pending?.requestId || null,
                roomId: pending?.roomId || chatTarget?.context?.roomId || null,
                campaignId: chatTarget?.context?.campaignId || null,
                status: Number(event.status || event?.debug?.status || 0) || null,
                error: event.error || event?.data?.error || null,
                debug: event.debug || null,
                event,
              });
              this.settlePendingChatRequest(pending, {
                removePlayer: false,
              });
              releasePrimary();
              const errorMessage = event.error || event?.data?.error || 'An error occurred';
              const debugId = String(event?.debug?.debug_id || '').trim();
              const error = new Error(debugId ? `${errorMessage} [debug ${debugId}]` : errorMessage);
              error.status = Number(event.status || event?.debug?.status || 0) || null;
              error.streamEvent = event;
              throw error;
            }
          }
        }

        newlineIndex = buffer.indexOf('\n');
      }

      if (done) {
        break;
      }
    }

    releasePrimary(completeResult);
    if (!completeResult) {
      throw new Error('Incomplete streamed chat response');
    }

    const pinnedRoomId = this.resolvePinnedChatRoomTarget(chatTarget?.context?.roomId);
    if (pinnedRoomId) {
      this.bus.emit('room:view-refresh-intent', {
        roomId: pinnedRoomId,
        force: true,
        preserveExisting: true,
        reason: 'chat-stream-complete',
      });
    }

    this.invalidateChatCaches({
      room: true,
      sessionViews: ['party', 'gm-private', 'system-log'],
    });
    this.logChatTimingSummary(completeResult, pending);
    this.prefetchSessionViews();
    return completeResult;
  }

  buildChatRenderTarget(options = {}) {
    const normalizedView = String(options.view || this.activeSessionView || 'room').trim() || 'room';
    const context = options.context || this.getChatContext();
    return {
      view: normalizedView,
      channelKey: this.resolveChatChannelKey(normalizedView, options.channelKey),
      context: {
        campaignId: context?.campaignId || null,
        roomId: context?.roomId || null,
        characterId: context?.characterId || null,
      },
    };
  }

  isSameChatContext(left = {}, right = {}) {
    return String(left?.campaignId || '') === String(right?.campaignId || '')
      && String(left?.roomId || '') === String(right?.roomId || '')
      && String(left?.characterId || '') === String(right?.characterId || '');
  }

  isChatTargetVisible(target = {}) {
    const normalizedTarget = this.buildChatRenderTarget(target);
    if ((normalizedTarget.view || 'room') !== this.activeSessionView) {
      return false;
    }
    if (!this.isSameChatContext(normalizedTarget.context, this.getChatContext())) {
      return false;
    }
    if ((normalizedTarget.view || 'room') !== 'room') {
      return true;
    }
    return (normalizedTarget.channelKey || 'room') === (this.activeChannel || 'room');
  }

  appendChatLineToTarget(target, speaker, message, type = 'npc', options = {}) {
    const normalizedTarget = this.buildChatRenderTarget(target);
    const lineRecord = this.normalizeChatLineRecord({
      ...options,
      speaker,
      message,
      type,
      channel: options.channel || options.channelKey || normalizedTarget.channelKey,
      view: options.view || normalizedTarget.view,
    });

    let line = null;
    if (this.isChatTargetVisible(normalizedTarget)) {
      line = this.appendChatLine(lineRecord.speaker, lineRecord.message, lineRecord.type, {
        ...options,
        ...lineRecord,
        suppressRemember: true,
      });
    }

    if (!lineRecord.transient) {
      this.rememberChatLines(normalizedTarget.view, [{
        ...lineRecord,
        channel: normalizedTarget.channelKey,
        view: normalizedTarget.view,
      }], {
        context: normalizedTarget.context,
        channelKey: normalizedTarget.channelKey,
      });
    }

    if (this.shouldMirrorToMapInitiativeFeed(normalizedTarget, lineRecord)) {
      this.appendMapInitiativeFeedLine(lineRecord);
    }

    return line;
  }

  shouldMirrorToMapInitiativeFeed(target = {}, lineRecord = {}) {
    const lineType = String(lineRecord?.type || '').trim().toLowerCase();
    const systemLikeLine = lineType === 'system' || lineType === 'gm';
    const roomFeedLine = target?.view === 'room' && target?.channelKey === 'room';
    const globalSystemLine = target?.view === 'system-log' && systemLikeLine;

    return !lineRecord?.transient
      && (roomFeedLine || globalSystemLine);
  }

  clearMapInitiativeFeed() {
    const mapLog = this._el?.mapInitiativeChatLog || document.getElementById('map-initiative-chat-log');
    if (!mapLog) {
      return;
    }
    this._el.mapInitiativeChatLog = mapLog;
    mapLog.innerHTML = `<div class="chat-line chat-line--system">${this._mapInitiativeFeedPlaceholderText}</div>`;
  }

  appendMapInitiativeFeedLine(lineRecord = {}) {
    const mapLog = this._el?.mapInitiativeChatLog || document.getElementById('map-initiative-chat-log');
    if (!mapLog) {
      return;
    }
    this._el.mapInitiativeChatLog = mapLog;

    // REQ (2026-09-01 RCA, campaign 928): keys are namespaced by id space so a
    // room-history sequence index can never collide with a chat message row id.
    // originMessageId wins over messageId: the same logical event is persisted
    // once per chat session (room / system_log / dungeon / campaign) with
    // distinct row ids but a shared origin, and the map feed mirrors more than
    // one of those views.
    const feedKey = (() => {
      if (lineRecord?.eventId) {
        return `event:${String(lineRecord.eventId).trim()}`;
      }
      if (lineRecord?.originMessageId) {
        return `msg:${String(lineRecord.originMessageId).trim()}`;
      }
      if (lineRecord?.messageId) {
        return `msg:${String(lineRecord.messageId).trim()}`;
      }
      if (lineRecord?.sourceMessageId) {
        return `seq:${String(lineRecord.sourceMessageId).trim()}`;
      }
      if (lineRecord?.lineId) {
        return `line:${String(lineRecord.lineId).trim()}`;
      }
      return '';
    })();
    const displayMessage = this.formatEncounterChatMessage(
      lineRecord?.speaker || '',
      lineRecord?.message || '',
      lineRecord?.type || 'system',
      lineRecord
    );
    const normalizedMessage = this.normalizeChatComparableText(displayMessage);
    if (!normalizedMessage) {
      return;
    }
    const semanticKey = [
      this.normalizeChatComparableText(lineRecord?.speaker || ''),
      String(lineRecord?.type || 'system').trim().toLowerCase(),
      normalizedMessage,
    ].join('|');
    const incomingSource = String(lineRecord?.source || '').trim().toLowerCase();
    const isAuthoritativeTranscript = String(lineRecord?.authority || '').trim() === 'authoritative'
      && String(lineRecord?.messageClass || '').trim() === 'authoritative_transcript';
    if (feedKey) {
      const hasDuplicate = Array.from(mapLog.children || []).some((node) => String(node?.dataset?.mapFeedKey || '') === feedKey);
      if (hasDuplicate) {
        return;
      }
    }
    if (semanticKey) {
      const recentLines = Array.from(mapLog.querySelectorAll('.chat-line')).slice(-3);
      const hasSemanticDuplicate = recentLines.some((node) => {
        if (String(node?.dataset?.mapFeedSemanticKey || '') !== semanticKey) {
          return false;
        }
        if (!isAuthoritativeTranscript) {
          return true;
        }
        const existingSource = String(node?.dataset?.mapFeedSource || '').trim().toLowerCase();
        const dualIngestSources = new Set(['room-history', 'encounter-event']);
        return dualIngestSources.has(existingSource) && dualIngestSources.has(incomingSource);
      });
      if (hasSemanticDuplicate) {
        return;
      }
    }

    const line = document.createElement('div');
    line.className = `chat-line chat-line--${lineRecord?.type || 'system'}`;
    if (feedKey) {
      line.dataset.mapFeedKey = feedKey;
    }
    if (semanticKey) {
      line.dataset.mapFeedSemanticKey = semanticKey;
    }
    if (incomingSource) {
      line.dataset.mapFeedSource = incomingSource;
    }
    if (lineRecord?.speaker) {
      const speakerEl = document.createElement('span');
      speakerEl.className = 'chat-line__speaker';
      speakerEl.textContent = `${lineRecord.speaker}:`;
      line.appendChild(speakerEl);
    }
    const textEl = document.createElement('span');
    textEl.className = 'chat-line__message';
    textEl.textContent = displayMessage;
    line.appendChild(textEl);
    const firstLine = mapLog.firstElementChild;
    if (
      firstLine
      && String(firstLine?.textContent || '').trim() === this._mapInitiativeFeedPlaceholderText
      && mapLog.children.length === 1
    ) {
      mapLog.removeChild(firstLine);
    }
    mapLog.appendChild(line);

    while ((mapLog.children?.length || 0) > 120) {
      mapLog.removeChild(mapLog.firstElementChild);
    }
    mapLog.scrollTop = mapLog.scrollHeight;
  }

  resolveMessageClassCssToken(messageClass = '') {
    return String(messageClass || '')
      .trim()
      .toLowerCase()
      .replace(/[^a-z0-9_-]+/g, '-')
      .replace(/-+/g, '-')
      .replace(/^-|-$/g, '');
  }

  appendChatLine(speaker, message, type = 'npc', options = {}) {
    const log = this._el.chatLog;
    if (!log) {
      return null;
    }

    const lineRecord = this.normalizeChatLineRecord({
      ...options,
      speaker,
      message,
      type,
    });
    const displayMessage = this.formatEncounterChatMessage(lineRecord.speaker, lineRecord.message, lineRecord.type, lineRecord);
    const localPlayerEcho = this.findMatchingLocalPlayerEchoLine(log, lineRecord, displayMessage);
    let resolvedOptions = localPlayerEcho
      ? {
          ...options,
          replaceLine: localPlayerEcho,
        }
      : options;
    const hasAuthoritativeIdentity = Boolean(lineRecord.messageId || lineRecord.sourceMessageId || lineRecord.eventId);
    if (!resolvedOptions.replaceLine && hasAuthoritativeIdentity) {
      const existingByIdentity = Array.from(log.querySelectorAll('.chat-line')).find((candidate) => {
        const candidateMessageId = String(candidate?.dataset?.messageId || '').trim();
        const candidateSourceMessageId = String(candidate?.dataset?.sourceMessageId || '').trim();
        const candidateEventId = String(candidate?.dataset?.eventId || '').trim();
        if (lineRecord.messageId && candidateMessageId === String(lineRecord.messageId)) {
          return true;
        }
        if (lineRecord.sourceMessageId && candidateSourceMessageId === String(lineRecord.sourceMessageId)) {
          return true;
        }
        return Boolean(lineRecord.eventId && candidateEventId !== '' && candidateEventId === lineRecord.eventId);
      });
      if (existingByIdentity) {
        return existingByIdentity;
      }
    }
    const isAuthoritativeTranscript = lineRecord.authority === 'authoritative'
      && lineRecord.messageClass === 'authoritative_transcript';
    const shouldMergeEncounterEventIntoRoomHistory = isAuthoritativeTranscript
      && lineRecord.source === 'encounter-event'
      && !resolvedOptions.replaceLine;
    if (shouldMergeEncounterEventIntoRoomHistory) {
      const existingRoomHistoryTranscript = Array.from(log.querySelectorAll('.chat-line'))
        .reverse()
        .find((candidate) => (
          candidate?.dataset?.transient !== '1'
          && String(candidate?.dataset?.source || '') === 'room-history'
          && String(candidate?.dataset?.speaker || '') === (lineRecord.speaker || '')
          && String(candidate?.dataset?.message || '') === (displayMessage || '')
          && String(candidate?.dataset?.type || 'npc') === (lineRecord.type || 'npc')
          && String(candidate?.dataset?.authority || '') === 'authoritative'
          && String(candidate?.dataset?.messageClass || '') === 'authoritative_transcript'
        ));
      if (existingRoomHistoryTranscript) {
        resolvedOptions = {
          ...options,
          replaceLine: existingRoomHistoryTranscript,
        };
      }
    }
    if (!resolvedOptions.replaceLine && !hasAuthoritativeIdentity && !lineRecord.lineId && isAuthoritativeTranscript) {
      const existingByTranscriptContent = Array.from(log.querySelectorAll('.chat-line'))
        .reverse()
        .find((candidate) => (
          candidate?.dataset?.transient !== '1'
          && String(candidate?.dataset?.speaker || '') === (lineRecord.speaker || '')
          && String(candidate?.dataset?.message || '') === (displayMessage || '')
          && String(candidate?.dataset?.type || 'npc') === (lineRecord.type || 'npc')
          && String(candidate?.dataset?.authority || '') === 'authoritative'
          && String(candidate?.dataset?.messageClass || '') === 'authoritative_transcript'
        ));
      if (existingByTranscriptContent) {
        return existingByTranscriptContent;
      }
    }
    const existingLine = resolvedOptions.replaceLine || (lineRecord.lineId ? this.findChatLineById(lineRecord.lineId) : null);
    if (!existingLine && !lineRecord.lineId) {
      const lastLine = log.lastElementChild;
      if (
        lastLine
        && lastLine.dataset?.speaker === (lineRecord.speaker || '')
        && lastLine.dataset?.message === (displayMessage || '')
        && lastLine.dataset?.type === (lineRecord.type || 'npc')
        && lastLine.dataset?.transient !== '1'
      ) {
        return lastLine;
      }
    }
    const line = existingLine || document.createElement('div');
    line.innerHTML = '';
    line.className = `chat-line chat-line--${lineRecord.type}`;
    line.classList.toggle('chat-line--pending', Boolean(resolvedOptions.pending));
    line.classList.toggle('chat-line--turn-prompt', Boolean(lineRecord.turnPrompt));
    const messageClassToken = this.resolveMessageClassCssToken(lineRecord.messageClass);
    if (messageClassToken !== '') {
      line.classList.add(`chat-line--message-class-${messageClassToken}`);
    }

    if (lineRecord.speaker) {
      const name = document.createElement('span');
      name.className = 'chat-line__speaker';
      name.textContent = `${lineRecord.speaker}:`;
      line.appendChild(name);
    }

    const text = document.createElement('span');
    text.className = 'chat-line__message';
    text.textContent = displayMessage;
    line.appendChild(text);
    this.decorateSpeakerPortraitLine(line, lineRecord);
    line.dataset.speaker = lineRecord.speaker || '';
    line.dataset.message = displayMessage || '';
    line.dataset.type = lineRecord.type || 'npc';
    if (lineRecord.lineId) {
      line.dataset.lineId = lineRecord.lineId;
    } else {
      delete line.dataset.lineId;
    }
    if (lineRecord.messageId) {
      line.dataset.messageId = String(lineRecord.messageId);
    } else {
      delete line.dataset.messageId;
    }
    if (lineRecord.sourceMessageId) {
      line.dataset.sourceMessageId = String(lineRecord.sourceMessageId);
    } else {
      delete line.dataset.sourceMessageId;
    }
    if (lineRecord.created) {
      line.dataset.created = String(lineRecord.created);
    } else {
      delete line.dataset.created;
    }
    line.dataset.transient = lineRecord.transient ? '1' : '0';
    line.dataset.persistent = lineRecord.persistent ? '1' : '0';
    line.dataset.source = lineRecord.source;
    line.dataset.authority = lineRecord.authority;
    line.dataset.messageClass = lineRecord.messageClass;
    line.dataset.turnPrompt = lineRecord.turnPrompt ? '1' : '0';
    line.dataset.channel = lineRecord.channel;
    line.dataset.view = lineRecord.view;
    if (lineRecord.requestId) {
      line.dataset.requestId = lineRecord.requestId;
    } else {
      delete line.dataset.requestId;
    }
    if (lineRecord.eventId) {
      line.dataset.eventId = lineRecord.eventId;
    } else {
      delete line.dataset.eventId;
    }

    if (!existingLine) {
      log.appendChild(line);
    }
    this.scrollChatToBottom();
    this.updateChatSummary();
    if (!lineRecord.transient && !options.suppressRemember) {
      this.syncCurrentChatViewState();
    }
    return line;
  }

  normalizeChatComparableText(value = '') {
    return String(value || '')
      .trim()
      .toLowerCase()
      .replace(/[“”"']/g, '')
      .replace(/\s+/g, ' ')
      .replace(/[.!?]+$/g, '')
      .trim();
  }

  extractEncounterTranscriptBody(message = '') {
    const text = String(message || '').trim();
    const match = text.match(/^Round\s+(?:\d+|\?)\s*:\s*(?:Turn\s+(?:\d+|\?)\s*:\s*)?(?:Actor\s+)?([^:]+)\s*:\s*(.+)$/i);
    if (!match) {
      return null;
    }
    const actor = String(match[1] || '').trim();
    const body = String(match[2] || '').trim();
    if (!actor || !body) {
      return null;
    }
    return { actor, body };
  }

  findMatchingLocalPlayerEchoLine(log, lineRecord = {}, displayMessage = '') {
    const isAuthoritativePlayer = lineRecord.type === 'player'
      && lineRecord.authority === 'authoritative'
      && lineRecord.messageClass === 'authoritative_transcript';
    if (!isAuthoritativePlayer) {
      return null;
    }

    const transcript = this.extractEncounterTranscriptBody(displayMessage);
    if (!transcript) {
      return null;
    }

    const speakerKey = this.normalizeChatComparableText(lineRecord.speaker);
    const transcriptBodyKey = this.normalizeChatComparableText(transcript.body);
    if (!transcriptBodyKey) {
      return null;
    }

    return Array.from(log.querySelectorAll('.chat-line'))
      .reverse()
      .find((candidate) => {
        if (
          String(candidate?.dataset?.type || '') !== 'player'
          || String(candidate?.dataset?.authority || '') !== 'local'
          || String(candidate?.dataset?.messageClass || '') !== 'local_ui_notice'
        ) {
          return false;
        }
        const candidateSpeakerKey = this.normalizeChatComparableText(candidate?.dataset?.speaker || '');
        if (
          speakerKey
          && candidateSpeakerKey
          && candidateSpeakerKey !== speakerKey
          && !String(candidate?.dataset?.lineId || '').startsWith('chat-player-')
        ) {
          return false;
        }
        const candidateMessageKey = this.normalizeChatComparableText(candidate?.dataset?.message || '');
        return candidateMessageKey !== '' && candidateMessageKey === transcriptBodyKey;
      }) || null;
  }

  clarifyLeadingQuestNarratorTiming(lines = []) {
    if (!Array.isArray(lines) || lines.length === 0) {
      return [];
    }
    const hasLaterPlayerTurn = lines.some((line, index) => index > 0 && String(line?.type || '') === 'player');
    if (!hasLaterPlayerTurn) {
      return lines;
    }

    const adjusted = [...lines];
    for (let index = 0; index < adjusted.length; index += 1) {
      const line = adjusted[index] || {};
      if (String(line.speaker || '') !== 'Narrator') {
        break;
      }
      const messageClass = String(line.messageClass || '').trim();
      if (messageClass !== 'quest_completion' && messageClass !== 'quest_objective_completion') {
        break;
      }
      const message = String(line.message || '').trim();
      if (message === '' || /^Earlier:\s+/i.test(message)) {
        continue;
      }
      adjusted[index] = {
        ...line,
        message: `Earlier: ${message}`,
      };
    }

    return adjusted;
  }

  shouldRenderTurnLogLine(logLine = {}, target = null) {
    if (!logLine || typeof logLine !== 'object') {
      return false;
    }
    const normalizedTarget = this.buildChatRenderTarget(target || {
      view: this.activeSessionView || 'room',
      channelKey: this.activeChannel || 'room',
      context: this.getChatContext(),
    });
    if (normalizedTarget.view !== 'room') {
      return true;
    }
    if (Boolean(logLine.internal_log || logLine.internalLog)) {
      return false;
    }
    if (Boolean(logLine.turn_prompt || logLine.turnPrompt)) {
      return false;
    }
    return true;
  }

  formatEncounterChatMessage(speaker, message, type = 'npc', options = {}) {
    const text = String(message || '').trim();
    if (text === '') {
      return '';
    }
    const isAuthoritativeTranscript = String(options?.messageClass || '').trim() === 'authoritative_transcript'
      || String(options?.authority || '').trim() === 'authoritative';
    if (!isAuthoritativeTranscript) {
      return text;
    }
    const transcript = this.extractEncounterTranscriptBody(text);
    if (!transcript) {
      return text;
    }
    return transcript.body || text;
  }

  resolveEncounterChatContext(speaker = '', options = {}) {
    const hexmap = this.stateManager?.hexmap || null;
    const snapshot = hexmap?.gameCoordinator?.phaseManager?.getSnapshot?.() || {};
    const gameState = hexmap?.dungeonData?.game_state || this.dungeonData?.game_state || {};
    const phase = String(snapshot.phase || gameState.phase || '').toLowerCase();
    if (phase !== 'encounter' && !options.encounterEvent) {
      return null;
    }
    const data = options.event?.data || {};

    const rawRound = Number(options.round ?? data.round ?? snapshot.round ?? gameState.round);
    const round = Number.isFinite(rawRound) && rawRound > 0 ? rawRound : '?';

    const actorId = String(options.actorId || options.event?.actor || data.entity_id || snapshot.turn?.entity || gameState.turn?.entity || '').trim();
    const explicitSpeaker = String(speaker || '').trim();
    const actorName = String(options.actorName || data.actor_name || data.actor || explicitSpeaker || this.resolveEncounterActorName(actorId) || 'Narrator').trim();

    const turnIndex = Number(options.turnIndex ?? data.turn_index ?? snapshot.turn?.index ?? gameState.turn?.index);
    const turn = Number.isFinite(turnIndex) && turnIndex >= 0 ? turnIndex + 1 : '?';
    const totalTurns = Number(
      options.totalTurns
      ?? data.total_turns
      ?? (Array.isArray(gameState.initiative_order) ? gameState.initiative_order.length : NaN)
    );

    return {
      round,
      turn,
      turnIndex: Number.isFinite(turnIndex) ? turnIndex : null,
      totalTurns: Number.isFinite(totalTurns) ? totalTurns : null,
      actorId,
      actorName: actorName || 'Narrator',
    };
  }

  isCurrentTurnStartEvent(event = {}, activeCharacterName = '') {
    const normalizedCharacterName = String(activeCharacterName || '').trim().toLowerCase();
    if (!normalizedCharacterName) {
      return false;
    }
    const eventType = String(event?.type || '').trim().toLowerCase();
    if (eventType !== 'turn_start') {
      return false;
    }

    const data = event?.data || {};
    const actorId = String(event?.actor || data?.entity_id || '').trim();
    const actorName = String(data?.actor_name || data?.actor || this.resolveEncounterActorName(actorId) || '').trim().toLowerCase();
    if (!actorName || actorName !== normalizedCharacterName) {
      return false;
    }

    const snapshot = this.stateManager?.hexmap?.gameCoordinator?.phaseManager?.getSnapshot?.() || {};
    const snapshotTurnActor = String(snapshot?.actionContract?.actor_id || snapshot?.turn?.entity || '').trim();
    const eventRound = Number(data?.round);
    const snapshotRound = Number(snapshot?.round);

    if (snapshotTurnActor && actorId && snapshotTurnActor !== actorId) {
      return false;
    }
    if (Number.isFinite(eventRound) && eventRound > 0 && Number.isFinite(snapshotRound) && snapshotRound > 0 && eventRound !== snapshotRound) {
      return false;
    }

    return true;
  }

  resolveEncounterActorName(actorId = '') {
    const id = String(actorId || '').trim();
    if (!id) {
      return '';
    }
    const hexmap = this.stateManager?.hexmap || null;
    const entities = Array.isArray(hexmap?.dungeonData?.entities)
      ? hexmap.dungeonData.entities
      : (Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : []);
    const normalize = (value) => String(value || '').trim();
    for (const entity of entities) {
      const metadata = entity?.state?.metadata || {};
      const keys = [
        entity?.entity_instance_id,
        entity?.instance_id,
        entity?.id,
        entity?.entity_id,
        entity?.entity_ref?.content_id,
        entity?.entity_ref?.id,
        metadata.entity_ref,
        metadata.entity_id,
      ].map(normalize).filter(Boolean);
      if (!keys.includes(id)) {
        continue;
      }
      return normalize(metadata.display_name || metadata.name || entity?.display_name || entity?.name || entity?.entity_ref?.content_id || id);
    }
    const initiativeOrder = Array.isArray(hexmap?.dungeonData?.game_state?.initiative_order)
      ? hexmap.dungeonData.game_state.initiative_order
      : [];
    const participant = initiativeOrder.find((entry) => normalize(entry?.entity_id) === id || normalize(entry?.participant_ref) === id);
    return normalize(participant?.name || '');
  }

  resolveEncounterActorRoomId(actorId = '') {
    const id = String(actorId || '').trim();
    if (!id) {
      return '';
    }
    const hexmap = this.stateManager?.hexmap || null;
    const entities = Array.isArray(hexmap?.dungeonData?.entities)
      ? hexmap.dungeonData.entities
      : (Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : []);
    const normalize = (value) => String(value || '').trim();
    for (const entity of entities) {
      const metadata = entity?.state?.metadata || {};
      const keys = [
        entity?.entity_instance_id,
        entity?.instance_id,
        entity?.id,
        entity?.entity_id,
        entity?.entity_ref?.content_id,
        entity?.entity_ref?.id,
        metadata.entity_ref,
        metadata.entity_id,
      ].map(normalize).filter(Boolean);
      if (!keys.includes(id)) {
        continue;
      }
      const resolvedRoomId = normalize(
        entity?.room_id
        || entity?.placement?.room_id
        || entity?.state?.room_id
        || metadata?.room_id
      );
      if (resolvedRoomId) {
        return resolvedRoomId;
      }
    }
    return '';
  }

  resolveEncounterEventRoomId(event = {}) {
    const data = event?.data || {};
    const normalize = (value) => String(value || '').trim();
    const directRoomId = normalize(
      data?.room_id
      || data?.active_room_id
      || data?.target_room_id
      || data?.to_room
      || data?.from_room
      || event?.room_id
    );
    if (directRoomId) {
      return directRoomId;
    }
    return this.resolveEncounterActorRoomId(String(event?.actor || data?.entity_id || '').trim());
  }

  shouldRenderEncounterEventForRoom(gameEvent = {}, activeRoomId = '') {
    const normalizedActiveRoomId = String(activeRoomId || '').trim();
    if (!normalizedActiveRoomId) {
      return true;
    }
    const eventType = String(gameEvent?.type || '').trim().toLowerCase();
    const eventRoomId = this.resolveEncounterEventRoomId(gameEvent);
    if (eventRoomId) {
      return eventRoomId === normalizedActiveRoomId;
    }
    if (eventType === 'search') {
      return false;
    }
    return true;
  }

  isEncounterTranscriptLikeLine(line = {}) {
    const normalizedLine = this.normalizeChatLineRecord(line);
    if (normalizedLine.authority !== 'authoritative') {
      return false;
    }

    const message = String(normalizedLine.message || '').trim();
    if (message === '') {
      return false;
    }

    const encounterPrefixRegex = /^Round\s+(?:\d+|\?)\s*:\s*Turn\s+(?:\d+|\?)\s*:\s*(?:Actor\s+)?[^:]+:/i;
    if (encounterPrefixRegex.test(message)) {
      return true;
    }

    return [
      /^A cold .+\bchamber\b/i,
      /^Round\s+\d+\s+begins\.$/i,
      /^[^.]+['’]s turn begins\.$/i,
      /^[^.]+\s+moves toward\s+[^.]+(?:\s+from\s+\(-?\d+,\s*-?\d+\)\s+to\s+\(-?\d+,\s*-?\d+\))?\.$/i,
      /^[^.]+\s+repositions(?:\s+from\s+\(-?\d+,\s*-?\d+\)\s+to\s+\(-?\d+,\s*-?\d+\))?\.$/i,
      /^[^.]+\s+attacks(?:\s+[^.]+)?\.$/i,
      /^[^.]+\s+chooses not to act\.$/i,
      /^[^.]+\s+chooses not to take any further actions\.$/i,
    ].some((pattern) => pattern.test(message));
  }

  handleGameEvents(event, options = {}) {
    const events = Array.isArray(event?.detail?.events) ? event.detail.events : [];
    const characterData = this.stateManager?.hexmap?.characterData || {};
    const activeCharacterName = String(characterData?.name || '').trim();
    const normalizeName = (value) => String(value || '').trim().toLowerCase();
    const activeRoomId = String(options?.activeRoomId || this.getChatContext()?.roomId || '').trim();
    let maxRenderedCanonicalId = 0;

    for (const gameEvent of events) {
      if (!this.shouldRenderEncounterEventForRoom(gameEvent, activeRoomId)) {
        continue;
      }
      const canonicalId = Number(gameEvent?.id);
      if (Number.isFinite(canonicalId) && canonicalId > maxRenderedCanonicalId) {
        maxRenderedCanonicalId = canonicalId;
      }
      const eventType = String(gameEvent?.type || '').trim().toLowerCase();

      const chatLine = this.buildEncounterEventChatLine(gameEvent);
      if (chatLine) {
        this.appendChatLineToTarget({ view: 'room', channelKey: 'room' }, chatLine.speaker, chatLine.message, chatLine.type, {
          lineId: chatLine.lineId,
          created: chatLine.created,
          encounterEvent: true,
          event: gameEvent,
          round: Number.isFinite(chatLine.round) ? chatLine.round : undefined,
          actorId: chatLine.actorId,
          actorName: chatLine.actorName,
          source: chatLine.source,
          authority: chatLine.authority,
          messageClass: chatLine.messageClass,
          eventId: chatLine.eventId,
        });
      }

      if (gameEvent && this.isCurrentTurnStartEvent(gameEvent, activeCharacterName)) {
        const rawRound = Number(gameEvent?.data?.round);
        const fallbackRound = Number.isFinite(rawRound) ? rawRound : (Number.isFinite(chatLine?.round) ? chatLine.round : NaN);
        const promptLineId = gameEvent.id
          ? `turn-prompt-${gameEvent.id}`
          : `turn-prompt-${Number.isFinite(fallbackRound) ? fallbackRound : 'unknown'}-${normalizeName(activeCharacterName)}`;

        this.appendChatLineToTarget(
          { view: 'room', channelKey: this.activeChannel || 'room', context: this.getChatContext() },
          'System',
          `It's your turn, ${activeCharacterName}.`,
          'system',
          {
            lineId: promptLineId,
            source: 'encounter-event',
            authority: 'authoritative',
            messageClass: 'authoritative_transcript',
            encounterEvent: true,
            event: gameEvent,
            round: Number.isFinite(fallbackRound) ? fallbackRound : undefined,
            actorName: 'System',
            turn_prompt: true,
            turn_role: 'player',
            turn_name: activeCharacterName,
            eventId: String(gameEvent.id || ''),
          }
        );
      }
    }

    // Record the room-chat projection cursor independently (highest canonical
    // event id actually rendered into room chat) for the zero-gap assertion.
    if (maxRenderedCanonicalId > this._roomProjectedEventCursor) {
      this._roomProjectedEventCursor = maxRenderedCanonicalId;
    }
  }

  buildEncounterEventChatLine(event = {}) {
    const type = String(event.type || '').trim();
    const data = event.data || {};
    const round = Number(data.round);
    const actorId = String(event.actor || data.entity_id || '').trim();
    const actorName = String(data.actor_name || data.actor || '').trim()
      || this.resolveEncounterActorName(actorId)
      || this.extractActorNameFromNarration(event.narration)
      || 'Narrator';
    const lineId = event.id
      ? `encounter-event-${event.id}`
      : `encounter-event-${type}-${Number.isFinite(round) ? round : 'unknown'}-${actorId || 'narrator'}-${String(event.narration || '').slice(0, 32)}`;
    const timestamp = String(event.timestamp || '').trim();
    const created = timestamp !== '' ? Date.parse(timestamp) || 0 : 0;
    const narration = typeof event.narration === 'string' ? event.narration.trim() : '';
    const message = narration || this.buildEncounterEventFallbackMessage(type, data, actorName, event);
    if (!message) {
      return null;
    }

    const lineType = (type === 'round_start' || type === 'turn_start') ? 'system' : 'gm';
    const isNarratorEvent = lineType === 'system'
      || actorName === 'Narrator'
      || type === 'search'
      || type === 'room_entered'
      || /^You\s+(?:notice|find|spot|search)\b/i.test(message);
    const speaker = isNarratorEvent ? 'Narrator' : actorName;

    return {
      speaker,
      message,
      type: lineType,
      lineId,
      created,
      round,
      actorId,
      actorName,
      source: 'encounter-event',
      authority: 'authoritative',
      messageClass: 'authoritative_transcript',
      eventId: String(event.id || ''),
    };
  }

  buildEncounterEventFallbackMessage(type = '', data = {}, actorName = 'Narrator', event = {}) {
    const normalizedType = String(type || '').trim().toLowerCase();
    const targetId = String(event?.target || data?.target || '').trim();
    const targetName = targetId ? this.resolveEncounterActorName(targetId) : '';
    const resolutionEnvelope = (data?.resolution_envelope && typeof data.resolution_envelope === 'object') ? data.resolution_envelope : null;
    const canonicalActionTypes = new Set([
      'end_turn', 'auto_end_turn', 'choose_not_to_act', 'npc_choose_not_to_act',
      'stride', 'step', 'crawl', 'climb', 'swim', 'fly', 'leap', 'sneak',
      'burrow', 'strike', 'skill', 'feat', 'interact', 'talk', 'cast_spell',
      'grapple', 'trip', 'shove', 'hazard_triggered', 'party_recovery_action',
    ]);
    if (canonicalActionTypes.has(normalizedType) || data?.execution_request !== undefined) {
      if (
        !resolutionEnvelope
        || resolutionEnvelope.contract_version !== 'combat.resolution_envelope.v1'
        || resolutionEnvelope.kind !== 'combat_resolution_envelope'
        || !Array.isArray(resolutionEnvelope.packets)
      ) {
        throw new Error(`combat_projection_contract_violation:${normalizedType}:resolution_envelope`);
      }
    }
    const resolutionPackets = Array.isArray(resolutionEnvelope?.packets)
      ? resolutionEnvelope.packets.filter((packet) => packet && typeof packet === 'object')
      : [];
    const findResolutionPacket = (kind) => resolutionPackets.find((packet) => String(packet?.kind || '').trim().toLowerCase() === kind) || null;
    const damagePacket = findResolutionPacket('damage_application');
    const movementPacket = findResolutionPacket('movement_resolution');
    const stateEffectPacket = findResolutionPacket('state_effect_change');
    const stateEffectPackets = resolutionPackets
      .filter((packet) => String(packet?.kind || '').trim().toLowerCase() === 'state_effect_change')
      .filter((packet) => packet && typeof packet === 'object');
    if (stateEffectPacket && !stateEffectPackets.includes(stateEffectPacket)) {
      stateEffectPackets.push(stateEffectPacket);
    }
    const reactionPacket = findResolutionPacket('reaction_resolution');
    const actionCost = Number(data?.action_cost);
    const actionsRemaining = Number(data?.actions_remaining);
    const costSuffix = Number.isFinite(actionCost) && actionCost > 0 ? ` (AP -${actionCost})` : '';
    const remainingSuffix = Number.isFinite(actionsRemaining)
      ? ` (${Math.max(0, actionsRemaining)} AP left)`
      : '';
    const conditionApplications = [];
    const appliedConditionChangeTypes = new Set(['', 'applied', 'added', 'gained', 'inflicted', 'set']);
    for (const packet of stateEffectPackets) {
      const changeType = String(packet?.change_type || '').trim().toLowerCase();
      if (!appliedConditionChangeTypes.has(changeType)) {
        continue;
      }
      const conditionName = String(packet?.effect_name || '').trim().toLowerCase();
      if (!conditionName) {
        continue;
      }
      const conditionTargetRef = String(packet?.target_entity_ref || '').trim();
      const conditionTargetName = conditionTargetRef
        ? this.resolveEncounterActorName(conditionTargetRef) || conditionTargetRef
        : (targetName || '');
      conditionApplications.push({
        condition: conditionName.replace(/_/g, ' '),
        target: conditionTargetName,
      });
    }
    const uniqueConditionApplications = [];
    const seenConditionApplications = new Set();
    for (const application of conditionApplications) {
      const key = `${String(application.condition || '').trim().toLowerCase()}|${String(application.target || '').trim().toLowerCase()}`;
      if (!key || seenConditionApplications.has(key)) {
        continue;
      }
      seenConditionApplications.add(key);
      uniqueConditionApplications.push(application);
    }
    const conditionSuffix = uniqueConditionApplications.length === 0
      ? ''
      : uniqueConditionApplications.length === 1
        ? ` ${uniqueConditionApplications[0].condition} applied${uniqueConditionApplications[0].target ? ` to ${uniqueConditionApplications[0].target}` : ''}.`
        : ` Conditions applied: ${uniqueConditionApplications
          .map((application) => application.target ? `${application.condition} to ${application.target}` : application.condition)
          .join(', ')}.`;
    const dispositionChange = data?.disposition_change && typeof data.disposition_change === 'object'
      ? data.disposition_change
      : null;
    const beforeDisposition = dispositionChange?.before && typeof dispositionChange.before === 'object'
      ? dispositionChange.before
      : null;
    const afterDisposition = dispositionChange?.after && typeof dispositionChange.after === 'object'
      ? dispositionChange.after
      : null;
    const beforeAttitude = String(beforeDisposition?.attitude || '').trim().toLowerCase();
    const afterAttitude = String(afterDisposition?.attitude || '').trim().toLowerCase();
    const beforeScore = Number(beforeDisposition?.score);
    const afterScore = Number(afterDisposition?.score);
    const hasDispositionScore = Number.isFinite(beforeScore) && Number.isFinite(afterScore);
    const hasDispositionText = beforeAttitude !== '' || afterAttitude !== '';
    const dispositionSuffix = dispositionChange && (hasDispositionText || hasDispositionScore)
      ? ` Disposition: ${beforeAttitude || 'unknown'} → ${afterAttitude || 'unknown'}${hasDispositionScore ? ` (${Math.floor(beforeScore)} → ${Math.floor(afterScore)})` : ''}.`
      : '';
    const stanceChange = data?.stance_change && typeof data.stance_change === 'object'
      ? data.stance_change
      : (data?.stance_transition && typeof data.stance_transition === 'object' ? data.stance_transition : null);
    const stanceAction = String(stanceChange?.stance_action || '').trim().toLowerCase();
    const stanceId = String(stanceChange?.stance_id || stanceChange?.after_stance || '').trim().toLowerCase();
    const stanceSuffix = stanceChange && (stanceAction !== '' || stanceId !== '')
      ? ` Stance: ${stanceAction !== '' ? stanceAction : 'updated'}${stanceId !== '' ? ` ${stanceId.replace(/_/g, ' ')}` : ''}.`
      : '';
    const behaviorSuffix = `${conditionSuffix}${dispositionSuffix}${stanceSuffix}`;
    const resolutionOutcome = describeResolutionOutcome(
      { resolution_envelope: resolutionEnvelope },
      {
        includeEffects: false,
        resolveTarget: (targetRef) => targetRef
          ? this.resolveEncounterActorName(targetRef) || targetRef
          : '',
      }
    );

    const movementToHex = movementPacket?.to_hex;
    const toHex = movementToHex && typeof movementToHex === 'object'
      ? [movementToHex.q, movementToHex.r].every((value) => Number.isFinite(Number(value)))
        ? ` to (${Number(movementToHex.q)}, ${Number(movementToHex.r)})`
        : ''
      : '';

    switch (normalizedType) {
      case 'round_start':
        return Number.isFinite(Number(data?.round)) ? `Round ${Number(data.round)} begins.` : 'A new round begins.';
      case 'turn_start':
        return `${actorName}'s turn begins.`;
      case 'end_turn':
      case 'auto_end_turn':
        return `${actorName} ends their turn.${remainingSuffix}`;
      case 'choose_not_to_act':
      case 'npc_choose_not_to_act':
        return `${actorName} chooses not to act.${remainingSuffix}`;
      case 'stride':
      case 'step':
      case 'crawl':
      case 'climb':
      case 'swim':
      case 'fly':
      case 'leap':
      case 'sneak':
      case 'burrow':
        return `${actorName} uses ${normalizedType.replace(/_/g, ' ')}${toHex}.${costSuffix}${remainingSuffix}`;
      case 'strike':
      case 'skill':
      case 'feat':
      case 'interact':
      case 'talk': {
        const targetSuffix = targetName ? ` on ${targetName}` : '';
        const damageSuffix = resolutionOutcome ? ` ${resolutionOutcome}` : '';
        const reactionSuffix = normalizedType === 'strike'
          && String(reactionPacket?.outcome || '').toLowerCase() === 'resolved'
          && String(reactionPacket?.reaction_type || '').trim() !== ''
          ? ` ${String(reactionPacket.reaction_type).replace(/_/g, ' ')} resolved.`
          : '';
        return `${actorName} uses ${normalizedType.replace(/_/g, ' ')}${targetSuffix}.${costSuffix}${remainingSuffix}${damageSuffix}${reactionSuffix}${behaviorSuffix}`;
      }
      case 'cast_spell': {
        const spellName = String(data?.spell || '').trim();
        const spellLabel = spellName !== '' ? spellName : 'a spell';
        const targetLabel = targetName || String(data?.target_name || '').trim();
        const targetSuffix = targetLabel ? ` on ${targetLabel}` : '';
        const damageSuffix = resolutionOutcome ? ` ${resolutionOutcome}` : '';
        return `${actorName} casts ${spellLabel}${targetSuffix}.${costSuffix}${remainingSuffix}${damageSuffix}${behaviorSuffix}`;
      }
      case 'grapple': {
        return `${actorName} uses grapple${targetName ? ` on ${targetName}` : ''}.${costSuffix}${remainingSuffix}${behaviorSuffix}`;
      }
      case 'trip': {
        return `${actorName} uses trip${targetName ? ` on ${targetName}` : ''}.${costSuffix}${remainingSuffix}${behaviorSuffix}`;
      }
      case 'shove': {
        const pushedFeet = Number(movementPacket?.distance_ft);
        const forcedToHex = movementPacket?.to_hex && typeof movementPacket.to_hex === 'object'
          ? movementPacket.to_hex
          : null;
        const movedTo = forcedToHex && [forcedToHex.q, forcedToHex.r].every((value) => Number.isFinite(Number(value)))
          ? ` to (${Number(forcedToHex.q)}, ${Number(forcedToHex.r)})`
          : '';
        const moveSuffix = Number.isFinite(pushedFeet) && pushedFeet > 0
          ? ` pushed ${Math.floor(pushedFeet)} ft${movedTo}.`
          : '';
        const hazardDamage = Number(damagePacket?.amount);
        const hazardDamageSuffix = Number.isFinite(hazardDamage) && hazardDamage > 0
          ? ` ${Math.floor(hazardDamage)} ${String(damagePacket?.damage_type || 'damage').trim()} from hazard.`
          : '';
        return `${actorName} uses shove${targetName ? ` on ${targetName}` : ''}.${costSuffix}${remainingSuffix}${moveSuffix}${hazardDamageSuffix}${behaviorSuffix}`;
      }
      case 'hazard_triggered': {
        const hazard = (data?.hazard && typeof data.hazard === 'object') ? data.hazard : {};
        const hazardName = String(hazard?.name || data?.name || 'Hazard').trim() || 'Hazard';
        const effect = hazard?.effect && typeof hazard.effect === 'object' ? hazard.effect : {};
        const effectDescription = String(effect?.description || '').trim();
        const resolvedDamage = Number(damagePacket?.amount);
        const damageText = Number.isFinite(resolvedDamage) && resolvedDamage > 0
          ? String(Math.floor(resolvedDamage))
          : '';
        const damageType = String(damagePacket?.damage_type || '').trim();
        const suffixParts = [];
        if (effectDescription) {
          suffixParts.push(effectDescription);
        }
        if (damageText) {
          suffixParts.push(`${damageText}${damageType ? ` ${damageType}` : ''}`.trim());
        }
        const suffix = suffixParts.length > 0 ? ` ${suffixParts.join(' ')}` : '';
        return `${hazardName} triggers on ${actorName}.${suffix}`;
      }
      case 'party_recovery_action': {
        const healed = Array.isArray(resolutionEnvelope?.result?.healed)
          ? resolutionEnvelope.result.healed.map((name) => String(name || '').trim()).filter(Boolean)
          : [];
        return healed.length > 0
          ? `${healed.join(' and ')} recover to full health.`
          : `${actorName} calls for the party to recover, but nobody needs healing.`;
      }
      default:
        break;
    }

    if (Number.isFinite(actionCost) && actionCost > 0) {
      return `${actorName} uses ${normalizedType.replace(/_/g, ' ')}.${costSuffix}${remainingSuffix}`;
    }
    return '';
  }

  extractActorNameFromNarration(narration = '') {
    const text = String(narration || '').trim();
    if (text === '') {
      return '';
    }
    const turnMatch = text.match(/^(.+?)'s turn begins\.$/i);
    if (turnMatch?.[1]) {
      return turnMatch[1].trim();
    }
    const endMatch = text.match(/^(.+?)\s+(?:ends their turn|chooses not to act|takes no action)\.?$/i);
    if (endMatch?.[1]) {
      return endMatch[1].trim();
    }
    return '';
  }

  findChatLineById(lineId) {
    if (!lineId || !this._el.chatLog) {
      return null;
    }
    return Array.from(this._el.chatLog.querySelectorAll('.chat-line'))
      .find((line) => line.dataset.lineId === lineId) || null;
  }

  removeChatLineById(lineId) {
    if (this.disableTemporaryChatLines !== false) {
      return;
    }
    const line = this.findChatLineById(lineId);
    if (!line) {
      return;
    }
    line.remove();
    this.updateChatSummary();
    this.syncCurrentChatViewState();
  }

  removeRememberedChatLineById(target, lineId) {
    if (this.disableTemporaryChatLines !== false) {
      return;
    }
    if (!lineId) {
      return;
    }
    const normalizedTarget = this.buildChatRenderTarget(target);
    const key = this.buildChatViewStateKey(
      normalizedTarget.view,
      normalizedTarget.context,
      normalizedTarget.channelKey
    );
    if (!key) {
      return;
    }
    const existing = this.chatViewStateCache.get(key) || [];
    const filtered = existing.filter((line) => line?.lineId !== lineId);
    if (filtered.length === existing.length) {
      return;
    }
    this.chatViewStateCache.set(key, filtered);
  }

  updateQueuedChatStatus(count = 0) {
    if (count <= 0) {
      this.appendChatLine('System', 'Queued room messages delivered.', 'system', {
        lineId: 'chat-gm-queue-status',
        pending: false,
        transient: false,
        source: 'local-ui',
        authority: 'local',
        messageClass: 'local_ui_notice',
      });
      return;
    }
    const label = count === 1
      ? '1 message queued for the next response turn.'
      : `${count} messages queued for the next response turn.`;
    this.appendChatLine('System', label, 'system', {
      lineId: 'chat-gm-queue-status',
      pending: true,
      transient: false,
      source: 'local-ui',
      authority: 'local',
      messageClass: 'local_ui_notice',
    });
  }

  buildPendingChatRequest(requestId, speaker, message, roomId, options = {}) {
    const includePlayer = options.includePlayer !== false;
    const includePlaceholder = options.includePlaceholder !== false;
    const placeholderText = options.placeholderText || '...';
    const placeholderSpeaker = options.placeholderSpeaker || 'Game Master';
    const placeholderType = options.placeholderType || 'npc';
    const target = this.buildChatRenderTarget(options.target || {
      context: options.context,
      channelKey: options.channelKey,
      view: options.view,
    });
    const startedAt = (typeof performance !== 'undefined' && typeof performance.now === 'function')
      ? performance.now()
      : Date.now();
    const playerLineId = `chat-player-${requestId}`;
    const gmProgressLineId = `chat-gm-progress-${requestId}`;
    const gmResponseLineId = `chat-gm-${requestId}`;
    const trimmedPlayerMessage = String(message || '').trim();
    const pendingPlayerMessage = trimmedPlayerMessage;

    if (includePlayer) {
      this.appendChatLineToTarget(target, speaker, pendingPlayerMessage, 'player', {
        lineId: playerLineId,
        pending: true,
        source: 'local-ui',
        authority: 'local',
        messageClass: 'local_ui_notice',
        requestId,
      });
    }
    if (includePlaceholder) {
      this.appendChatLineToTarget(target, placeholderSpeaker, placeholderText, placeholderType, {
        lineId: gmProgressLineId,
        pending: true,
        transient: false,
        source: 'room-stream',
        authority: 'authoritative',
        messageClass: 'authoritative_progress',
        requestId,
      });
    }
    const pending = {
      requestId,
      roomId,
      startedAt,
      playerLineId: includePlayer ? playerLineId : '',
      gmProgressLineId: includePlaceholder ? gmProgressLineId : '',
      gmResponseLineId,
      target,
      placeholderSpeaker,
      placeholderType,
      progressPhase: '',
      progressText: '',
      progressSpeaker: '',
      progressRole: '',
      progressLineIds: includePlaceholder ? [gmProgressLineId] : [],
      progressLineCounter: includePlaceholder ? 1 : 0,
      lastProgressSignature: includePlaceholder ? `${placeholderSpeaker}::${placeholderText}` : '',
    };
    this.pendingChatRequests.set(requestId, pending);
    this.syncPendingChatIndicator?.();
    return pending;
  }

  settlePendingChatRequest(pending, options = {}) {
    if (!pending) {
      return;
    }
    const canRemoveLines = this.disableTemporaryChatLines === false;
    if (options.removePlayer && canRemoveLines) {
      if (this.isChatTargetVisible(pending.target)) {
        this.removeChatLineById(pending.playerLineId);
      } else {
        this.removeRememberedChatLineById(pending.target, pending.playerLineId);
      }
    } else if (pending.playerLineId) {
      const playerLine = this.isChatTargetVisible(pending.target) ? this.findChatLineById(pending.playerLineId) : null;
      if (playerLine) {
        playerLine.classList.remove('chat-line--pending');
        playerLine.dataset.transient = '0';
      }
    }
    if (Array.isArray(pending.progressLineIds) && this.isChatTargetVisible(pending.target)) {
      pending.progressLineIds.forEach((lineId) => {
        const progressLine = this.findChatLineById(lineId);
        if (!progressLine) {
          return;
        }
        progressLine.classList.remove('chat-line--pending');
        progressLine.dataset.transient = '0';
      });
    }

    this.pendingChatRequests.delete(pending.requestId);
    this.syncPendingChatIndicator?.();
  }

  syncPendingChatIndicator() {
    const log = this._el?.chatLog || null;
    if (!log) {
      return;
    }

    const hasVisiblePending = Array.from(this.pendingChatRequests.values()).some((pending) => (
      pending && this.isChatTargetVisible(pending.target)
    ));

    if (hasVisiblePending) {
      log.dataset.chatPending = '1';
    } else {
      delete log.dataset.chatPending;
    }
  }

  updatePendingChatProgress(pending, text, phase = '', actor = {}) {
    if (!pending) {
      return;
    }
    let nextText = text || '...';
    const progressSpeaker = String(actor.speaker || pending.progressSpeaker || pending.placeholderSpeaker || 'Game Master').trim();
    const progressRole = String(actor.role || pending.progressRole || '').trim();
    if (progressSpeaker && progressSpeaker !== 'Game Master') {
      nextText = String(nextText).replace(/\bGame Master\b/g, progressSpeaker);
    }
    const progressSignature = `${phase || ''}::${progressSpeaker}::${nextText}`;
    if (pending.lastProgressSignature === progressSignature) {
      pending.progressPhase = phase || '';
      pending.progressText = nextText;
      pending.progressSpeaker = progressSpeaker;
      pending.progressRole = progressRole;
      return;
    }
    const progressBaseLineId = pending.gmProgressLineId || `chat-gm-progress-${pending.requestId}`;
    const progressLineId = pending.progressLineCounter > 0
      ? `${progressBaseLineId}-${pending.progressLineCounter}`
      : progressBaseLineId;
    this.appendChatLineToTarget(
      pending.target,
      progressSpeaker || 'Game Master',
      nextText,
      pending.placeholderType || 'npc',
      {
        lineId: progressLineId,
        pending: true,
        transient: false,
        source: 'room-stream',
        authority: 'authoritative',
        messageClass: 'authoritative_progress',
        requestId: pending.requestId,
      }
    );
    const line = this.isChatTargetVisible(pending.target) ? this.findChatLineById(progressLineId) : null;
    if (line) {
      if (phase) {
        line.dataset.phase = phase;
      } else {
        delete line.dataset.phase;
      }
    }
    pending.progressPhase = phase || '';
    pending.progressText = nextText;
    pending.progressSpeaker = progressSpeaker;
    pending.progressRole = progressRole;
    pending.progressLineIds = Array.isArray(pending.progressLineIds) ? pending.progressLineIds : [];
    pending.progressLineIds.push(progressLineId);
    pending.progressLineCounter = Number.isFinite(Number(pending.progressLineCounter))
      ? Number(pending.progressLineCounter) + 1
      : 1;
    pending.lastProgressSignature = progressSignature;
  }

  renderPendingGmResponse(pending, response) {
    if (!response) {
      return;
    }
    const visibleMessage = this.resolveVisibleGmResponseMessage(response);
    this.appendChatLineToTarget(pending?.target || null, response.speaker || 'Game Master', visibleMessage, response.type || 'npc', {
      ...response,
      lineId: pending?.gmResponseLineId || '',
      pending: false,
      transient: false,
      source: 'room-stream',
      authority: 'authoritative',
      messageClass: 'authoritative_transcript',
      requestId: pending?.requestId || '',
    });
    if (pending) {
      pending.progressPhase = 'responding';
      pending.progressText = visibleMessage;
      pending.progressSpeaker = response.speaker || 'Game Master';
      pending.progressRole = 'GM';
    }
  }

  resolveVisibleGmResponseMessage(response = {}) {
    const directMessage = String(response.message || response.text || response.narrative || response.gm_payload?.narrative || '').trim();
    if (directMessage) {
      return directMessage;
    }

    const actionNames = Array.isArray(response.mechanical_actions)
      ? response.mechanical_actions
        .map((action) => String(action?.name || action?.type || '').trim())
        .filter(Boolean)
      : [];
    if (actionNames.length) {
      return `Game Master update: resolved ${actionNames.join(', ')}.`;
    }

    return 'Game Master update: the situation shifts.';
  }

  normalizeResponderLookupText(value) {
    return String(value || '')
      .toLowerCase()
      .replace(/[^a-z0-9\s]/g, ' ')
      .replace(/\s+/g, ' ')
      .trim();
  }

  resolvePendingResponder(message, options = {}) {
    const channelKey = options.channelKey || this.activeChannel || 'room';
    if (channelKey !== 'room') {
      return { speaker: 'Game Master', type: 'npc' };
    }

    const normalizedMessage = this.normalizeResponderLookupText(message);
    if (normalizedMessage) {
      for (const npcName of this.getActiveRoomNpcResponderNames(options.roomId)) {
        const normalizedNpcName = this.normalizeResponderLookupText(npcName);
        if (!normalizedNpcName) {
          continue;
        }
        const matcher = new RegExp(`(^|\\s)${normalizedNpcName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(\\s|$)`, 'i');
        if (matcher.test(normalizedMessage)) {
          return { speaker: npcName, type: 'npc' };
        }
      }
    }

    return { speaker: 'Game Master', type: 'npc' };
  }

  async flushDeferredRoomMessages(campaignId, roomId, characterId = null) {
    if (this.roomChatBusy || !this.roomChatDeferredMessages.length) {
      return;
    }
    const nextDeferred = this.roomChatDeferredMessages.shift() || null;
    this.updateQueuedChatStatus(this.roomChatDeferredMessages.length);
    if (!nextDeferred) {
      return;
    }

    this.roomChatBusy = true;
    const targetChannel = nextDeferred.channel || 'room';
    const targetRoomId = nextDeferred.roomId || roomId;
    const targetCampaignId = nextDeferred.campaignId || campaignId;
    const targetCharacterId = nextDeferred.characterId ?? characterId;
    const targetContext = {
      campaignId: targetCampaignId,
      roomId: targetRoomId,
      characterId: targetCharacterId,
    };
    const target = nextDeferred.target || this.buildChatRenderTarget({
      view: 'room',
      channelKey: targetChannel,
      context: targetContext,
    });
    const requestId = nextDeferred.requestId || `chat-followup-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const pendingRequest = nextDeferred.pendingRequest || this.buildPendingChatRequest(
      requestId,
      nextDeferred.speaker || '',
      nextDeferred.message || '',
      targetRoomId,
      {
        includePlayer: true,
        includePlaceholder: false,
        placeholderSpeaker: 'Narrator',
        placeholderType: 'npc',
        target,
      }
    );

    try {
      await this.postChatMessage(
        targetCampaignId,
        targetRoomId,
        nextDeferred.speaker || 'You',
        nextDeferred.message || '',
        targetCharacterId,
        {
          clientRequestId: requestId,
          pendingRequest,
          channelKey: targetChannel,
          context: targetContext,
          target,
        }
      );
    } catch (error) {
      console.error('Failed to send queued room turn:', error);
      this.settlePendingChatRequest(pendingRequest, {
        removePlayer: false,
      });
      this.appendChatLine('System', `Failed to send queued turn: ${error.message}`, 'system', {
        source: 'local-ui',
        authority: 'local',
        messageClass: 'local_ui_notice',
      });
    } finally {
      this.roomChatBusy = false;
      if (this.roomChatDeferredMessages.length > 0) {
        this.updateQueuedChatStatus(this.roomChatDeferredMessages.length);
        void this.flushDeferredRoomMessages(targetCampaignId, targetRoomId, targetCharacterId);
      }
    }
  }

  logChatTimingSummary(result, pending = null) {
    const timing = result?.data?.timing || null;
    const debugTrace = result?.data?.debug_trace || null;
    const invocationTiming = result?.data?.invocation_timing || null;
    const elapsedMs = pending
      ? Math.round(((typeof performance !== 'undefined' && typeof performance.now === 'function')
        ? performance.now()
        : Date.now()) - pending.startedAt)
      : null;
    const totalMs = Number(timing?.total_ms ?? debugTrace?.total_ms ?? elapsedMs ?? 0);
    const gmStage = Array.isArray(debugTrace?.stages)
      ? debugTrace.stages.find((stage) => stage?.stage === 'gm.total' || stage?.stage === 'generate_gm_reply')
      : null;
    const cacheStage = Array.isArray(debugTrace?.stages)
      ? debugTrace.stages.find((stage) => stage?.stage === 'gm.response_cache')
      : null;
    const cacheHit = timing?.cache_hit ?? cacheStage?.meta?.cache_hit ?? cacheStage?.meta?.hit ?? null;
    console.info('[RoomChat] response telemetry', {
      requestId: pending?.requestId || result?.data?.client_request_id || null,
      roomId: pending?.roomId || this.stateManager?.hexmap?.resolveActiveRoomId?.() || null,
      turnLogKey: result?.data?.turn_log_key || result?.data?.turn_harness?.turn_log_key || null,
      totalMs,
      gmMs: timing?.gm_ms ?? gmStage?.duration_ms ?? null,
      cacheHit,
      stageCount: timing?.stage_count ?? (Array.isArray(debugTrace?.stages) ? debugTrace.stages.length : 0),
      invocationTiming,
    });
  }

  scrollChatToBottom(options = {}) {
    const log = this._el.chatLog;
    if (!log) {
      return;
    }

    const apply = () => {
      log.scrollTop = log.scrollHeight;
    };

    apply();
    if (options.defer) {
      requestAnimationFrame(() => requestAnimationFrame(apply));
    }
  }

  collectRenderedChatMessages() {
    const log = this._el.chatLog;
    if (!log) {
      return [];
    }

    return Array.from(log.querySelectorAll('.chat-line'))
      .map((line) => this.normalizeChatLineRecord({
        transient: line.dataset.transient === '1',
        persistent: line.dataset.persistent !== '0',
        speaker: line.dataset.speaker || '',
        message: line.dataset.message || line.textContent || '',
        type: line.dataset.type || 'npc',
        lineId: line.dataset.lineId || '',
        messageId: line.dataset.messageId || null,
        sourceMessageId: line.dataset.sourceMessageId || null,
        created: line.dataset.created || 0,
        source: line.dataset.source || '',
        authority: line.dataset.authority || '',
        messageClass: line.dataset.messageClass || '',
        channel: line.dataset.channel || '',
        view: line.dataset.view || '',
        requestId: line.dataset.requestId || '',
        eventId: line.dataset.eventId || '',
      }))
      .filter((line) => !line.transient);
  }

  updateChatSummary(messages = null, options = {}) {
    const summary = this._el.chatSummary;
    if (!summary) {
      return;
    }

    const source = Array.isArray(messages) ? messages : this.collectRenderedChatMessages();
    const normalized = source
      .map((msg) => ({
        speaker: String(msg?.speaker || '').trim(),
        message: String(msg?.message || '').trim(),
        type: String(msg?.type || '').trim().toLowerCase(),
      }))
      .filter((msg) => msg.message !== '');

    if (!normalized.length) {
      summary.textContent = options.emptyText || 'Quick summary: No conversation yet.';
      return;
    }

    const conversational = normalized.filter((msg) => msg.type !== 'system');
    const focus = (conversational.length ? conversational : normalized).slice(-3);
    const snippets = focus.map((msg) => {
      const speakerLabel = msg.speaker || (msg.type === 'player' ? 'You' : 'System');
      return `${speakerLabel}: ${this.truncateChatSummaryText(msg.message, 70)}`;
    });

    summary.textContent = `Quick summary: ${snippets.join(' | ')}`;
  }

  truncateChatSummaryText(message, maxLength = 70) {
    const text = String(message || '').replace(/\s+/g, ' ').trim();
    if (text.length <= maxLength) {
      return text;
    }
    return `${text.slice(0, Math.max(0, maxLength - 1)).trimEnd()}…`;
  }

  renderChatLineRecords(lines = [], view = this.activeSessionView, options = {}) {
    const log = this._el.chatLog;
    console.log('[ChatPanel] renderChatLineRecords', { lineCount: lines?.length ?? 0, view, hasLog: !!log });
    if (log) {
      log.innerHTML = '';
    }

    const normalizedLines = this.normalizeChatLineRecords(lines, {
      view,
      channel: options.channelKey || (view === 'room' ? this.activeChannel : view),
    });

    normalizedLines.forEach((line, index) => {
      const requiresCanonicalOrder = line.view === 'room'
        && line.authority === 'authoritative'
        && line.messageClass === 'authoritative_transcript';
      if (requiresCanonicalOrder && !this.hasCanonicalTranscriptOrder(line)) {
        throw new Error(`room-chat-transcript-v1 contract violation: missing canonical order metadata at line ${index}`);
      }
    });

    const sortedLines = normalizedLines;

    sortedLines.forEach((line) => {
      this.appendChatLine(line.speaker, line.message, line.type, {
        lineId: line.lineId,
        transient: line.transient,
        persistent: line.persistent,
        messageId: line.messageId,
        sourceMessageId: line.sourceMessageId,
        created: line.created,
        source: line.source,
        authority: line.authority,
        messageClass: line.messageClass,
        channel: line.channel,
        view: line.view,
        requestId: line.requestId,
        eventId: line.eventId,
        suppressRemember: true,
      });
    });

    this.rememberChatLines(view, sortedLines, {
      context: options.context,
      channelKey: options.channelKey,
      replace: true,
    });
    this.decorateSpeakerPortraitsInChatLog();
  }

  switchChannel(channelKey) {
    this.activeChannel = channelKey;

    const tabContainer = this._el.chatChannelTabs;
    if (tabContainer) {
      tabContainer.querySelectorAll('.chat-channel-tab').forEach((tab) => {
        tab.classList.toggle('chat-channel-tab--active', tab.dataset.channel === channelKey);
      });
    }

    const channel = this.channels[channelKey];
    let channelType = 'room';
    let indicatorIcon = '📢';
    let indicatorText = 'Room — Everyone can hear';

    if (channel && channelKey !== 'room') {
      const targetName = channel.target_name || channel.label || 'NPC';
      const ability = channel.source_ability || 'whisper';
      if (channelKey.startsWith('spell:')) {
        channelType = 'spell';
        indicatorIcon = '✨';
        indicatorText = `${channel.label || ability} — Magical link with ${targetName}`;
      } else {
        channelType = 'whisper';
        indicatorIcon = '🗣';
        indicatorText = `Whisper — Private with ${targetName}`;
      }
    }

    const indicator = this._el.chatChannelIndicator;
    if (indicator) {
      indicator.dataset.channelType = channelType;
      const iconEl = indicator.querySelector('.channel-indicator__icon');
      if (iconEl) iconEl.textContent = indicatorIcon;
    }
    const label = this._el.chatChannelLabel;
    if (label) label.textContent = indicatorText;

    const log = this._el.chatLog;
    if (log) log.dataset.channelType = channelType;

    const input = this._el.chatInput;
    if (input) {
      if (channelKey === 'room') {
        input.placeholder = 'Say something to the room...';
      } else {
        const targetName = channel?.target_name || channel?.label || 'NPC';
        input.placeholder = `${channel?.source_ability || 'Whisper'} to ${targetName}...`;
      }
    }

    if (this.activeSessionView === 'room') {
      if (typeof this.loadChatHistory === 'function') {
        this.loadChatHistory();
      } else if (typeof this.loadSessionViewMessages === 'function') {
        this.loadSessionViewMessages('room', { channelKey });
      }
    }
    this.syncPendingChatIndicator?.();
  }

  handleNavigationResult(nav) {
    if (!nav) {
      console.error('[Navigation] navigation payload not available');
      return;
    }
    this.bus.emit('navigation:apply-result', { navigation: nav, source: 'chat-panel' });
  }

  buildActiveRoomNpcTurnOrder(roomId = null) {
    const hexmap = this.stateManager?.hexmap;
    const activeRoomId = roomId || hexmap?.resolveActiveRoomId?.() || null;
    const entities = Array.isArray(hexmap?.dungeonData?.entities) ? hexmap.dungeonData.entities : [];
    const initiativeOrder = Array.isArray(hexmap?.dungeonData?.game_state?.initiative_order)
      ? hexmap.dungeonData.game_state.initiative_order
      : [];
    const roomNpcs = entities.filter((entity) => (
      (entity?.placement?.room_id || null) === activeRoomId
      && String(entity?.entity_type || '').toLowerCase() === 'npc'
    ));
    const candidateMaps = new Map();
    const normalizeName = (value) => String(value || '').trim().toLowerCase();
    roomNpcs.forEach((entity) => {
      const metadata = entity?.state?.metadata || {};
      const displayName = String(metadata.display_name || metadata.name || entity?.display_name || entity?.name || '').trim();
      const keys = [
        entity?.instance_id,
        entity?.entity_instance_id,
        entity?.id,
        entity?.entity_id,
        entity?.entity_ref?.content_id,
        entity?.entity_ref?.id,
        metadata.entity_ref,
        metadata.entity_id,
        displayName,
      ];
      keys.forEach((key) => {
        const normalizedKey = normalizeName(key);
        if (normalizedKey && !candidateMaps.has(normalizedKey)) {
          candidateMaps.set(normalizedKey, entity);
        }
      });
    });

    const orderedTurns = [];
    const seenNames = new Set();
    initiativeOrder.forEach((participant) => {
      if (!participant || typeof participant !== 'object') {
        return;
      }
      const participantRoomId = String(participant.room_id || participant?.placement?.room_id || '').trim();
      if (activeRoomId && participantRoomId && participantRoomId !== activeRoomId) {
        return;
      }
      const matchedEntity = [
        participant.entity_ref,
        participant.entity_id,
        participant.participant_ref,
        participant.name,
      ].map(normalizeName).filter(Boolean).map((key) => candidateMaps.get(key)).find(Boolean) || null;
      if (!matchedEntity) {
        return;
      }
      const metadata = matchedEntity?.state?.metadata || {};
      const displayName = String(metadata.display_name || metadata.name || matchedEntity?.display_name || matchedEntity?.name || '').trim();
      const normalizedDisplayName = normalizeName(displayName);
      if (!displayName || seenNames.has(normalizedDisplayName)) {
        return;
      }
      seenNames.add(normalizedDisplayName);
      orderedTurns.push({
        role: 'npc',
        name: displayName,
        initiative: Number.isFinite(Number(participant?.initiative_total))
          ? Number(participant.initiative_total)
          : null,
      });
    });

    roomNpcs.forEach((entity) => {
      const metadata = entity?.state?.metadata || {};
      const displayName = String(metadata.display_name || metadata.name || entity?.display_name || entity?.name || '').trim();
      const normalizedDisplayName = normalizeName(displayName);
      if (!displayName || seenNames.has(normalizedDisplayName)) {
        return;
      }
      seenNames.add(normalizedDisplayName);
      orderedTurns.push({
        role: 'npc',
        name: displayName,
        initiative: null,
      });
    });

    return orderedTurns;
  }

  getActiveRoomNpcResponderNames(roomId = null) {
    return this.buildActiveRoomNpcTurnOrder(roomId)
      .map((turn) => String(turn?.name || '').trim())
      .filter(Boolean)
      .sort((left, right) => right.length - left.length);
  }

  prefetchSessionViews(views = ['party', 'gm-private']) {
    views.forEach((view) => {
      if (!view || view === this.activeSessionView || view === 'room') {
        return;
      }
      if (typeof this.fetchSessionViewData !== 'function') {
        return;
      }
      void this.fetchSessionViewData(view).catch((error) => {
        console.debug(`Skipped prefetch for ${view}:`, error?.message || error);
      });
    });
  }

  switchSessionView(view) {
    this.activeSessionView = view;

    const container = this._el.chatSessionTabs || this._el.chatViewTabs;
    if (container) {
      container.querySelectorAll('.session-view-tab').forEach((tab) => {
        tab.classList.toggle('session-view-tab--active', tab.dataset.view === view);
      });
    }

    const channelTabs = this._el.chatChannelTabs;
    const channelIndicator = this._el.chatChannelIndicator;
    const quickActions = this._el.chatQuickActions;
    if (channelTabs) channelTabs.style.display = view === 'room' ? '' : 'none';
    if (channelIndicator) channelIndicator.style.display = view === 'room' ? '' : 'none';
    if (quickActions) quickActions.style.display = view === 'room' ? '' : 'none';

    const titles = {
      room: this.resolveRoomDialogueTitle(),
      party: 'Party Chat',
      'gm-private': 'GM Secret',
      'system-log': 'System',
    };
    if (this._el.chatPanelTitle) {
      this._el.chatPanelTitle.textContent = titles[view] || 'Chat';
    }

    const log = this._el.chatLog;
    if (log) {
      if (view === 'room') {
        const channelType = this.activeChannel === 'room' ? 'room'
          : this.activeChannel.startsWith('spell:') ? 'spell' : 'whisper';
        log.dataset.channelType = channelType;
        delete log.dataset.viewType;
      } else {
        delete log.dataset.channelType;
        log.dataset.viewType = view;
      }
    }

    const input = this._el.chatInput;
    const sendBtn = this._el.chatSend || this._el.chatSubmit;
    const isReadOnly = view === 'system-log';

    if (input) {
      input.disabled = isReadOnly;
      const placeholders = {
        room: 'Say something to the room...',
        party: 'Whisper to your party...',
        'gm-private': 'Message the GM directly. The GM should answer here and use /location, /room, /quests, /dungeon to resolve issues.',
        'system-log': 'System messages, dice rolls, checks, and mechanical output appear here automatically...',
      };
      input.placeholder = placeholders[view] || '';
    }
    if (sendBtn) sendBtn.disabled = isReadOnly;

    this.loadSessionViewMessages(view);
    this.syncPendingChatIndicator?.();
  }

  resolveRoomDialogueTitle() {
    const roomName = String(this.currentRoomLabel || this.resolveActiveRoomNameFromState()).trim();
    return roomName || 'Room Dialogue';
  }

  resolveActiveRoomNameFromState() {
    const hexmap = this.stateManager?.hexmap;
    const activeRoomId = String(hexmap?.resolveActiveRoomId?.() || '').trim();
    if (!activeRoomId) {
      return '';
    }
    const visualRooms = typeof hexmap?.getVisualRooms === 'function' ? hexmap.getVisualRooms() : {};
    const activeRoom = visualRooms && typeof visualRooms === 'object' ? visualRooms[activeRoomId] : null;
    return String(activeRoom?.name || activeRoom?.title || activeRoomId).trim();
  }

  refreshChatPanelTitle() {
    if (!this._el?.chatPanelTitle) {
      return;
    }
    if (this.activeSessionView !== 'room') {
      return;
    }
    this._el.chatPanelTitle.textContent = this.resolveRoomDialogueTitle();
  }

  renderSessionViewData(view, data) {
    const context = this.getChatContext();
    const incomingMessages = Array.isArray(data?.messages) ? data.messages : [];
    const isSystemLogMessage = (msg = {}) => {
      const messageType = String(msg.message_type || msg.type || '').trim().toLowerCase();
      const speakerType = String(msg.speaker_type || '').trim().toLowerCase();
      const metadata = msg?.metadata && typeof msg.metadata === 'object' ? msg.metadata : {};
      const diceRolls = Array.isArray(metadata.dice_rolls) ? metadata.dice_rolls : [];

      if (['system', 'mechanical', 'dice_roll', 'dice', 'check', 'roll'].includes(messageType)) {
        return true;
      }
      if (speakerType === 'system' && messageType !== 'dialogue' && messageType !== 'narrative') {
        return true;
      }
      if (diceRolls.length > 0) {
        return true;
      }

      return Number.isFinite(Number(metadata.roll))
        || Number.isFinite(Number(metadata.total))
        || Number.isFinite(Number(metadata.dc))
        || typeof metadata.check === 'string';
    };
    const scopedMessages = view === 'system-log'
      ? incomingMessages.filter((msg) => isSystemLogMessage(msg))
      : incomingMessages;

    if (scopedMessages.length > 0) {
      const incoming = scopedMessages.map((msg) => ({
        speaker: msg.speaker,
        message: msg.message,
        type: this.resolveSessionLineType(msg, view),
        messageId: msg.id || null,
        sourceMessageId: msg.source_message_id || null,
        // REQ (2026-09-01 RCA, campaign 928 duplicate action log): all persisted
        // copies of one logical event (room copy + system_log copy + feed-up
        // copies) share one origin. Dedupe must key on that origin, not on the
        // per-session row id, or the same event renders once per session view.
        originMessageId: msg.source_message_id || msg.id || null,
        created: msg.created || 0,
        source: `session-view:${view}`,
        authority: 'authoritative',
        messageClass: String(msg?.metadata?.message_class || '').trim() || 'authoritative_transcript',
        channel: view,
        view,
      }));
      const merged = this.rememberChatLines(view, incoming, {
        context,
        replace: view === 'system-log',
      });
      this.renderChatLineRecords(merged, view, { context });
      this.updateChatSummary(merged, {
        emptyText: 'Quick summary: No messages in this view yet.',
      });
    } else {
      const emptyMessages = {
        'party': 'No party chatter yet. Say something!',
        'gm-private': 'No GM messages yet. Messages here go straight to the GM, and the GM should answer here while using tools to resolve issues.',
        'system-log': 'No system messages yet.',
      };
      if (view === 'system-log') {
        this.rememberChatLines(view, [], { context, replace: true });
      }
      const remembered = this.getRememberedChatLines(view, { context });
      if (remembered.length > 0) {
        this.renderChatLineRecords(remembered, view, { context });
        this.updateChatSummary(remembered, {
          emptyText: 'Quick summary: No messages in this view yet.',
        });
      } else {
        this.renderChatLineRecords([], view, { context });
        this.appendChatLine('System', emptyMessages[view] || 'No messages.', 'system', {
          source: 'local-ui',
          authority: 'local',
          messageClass: 'local_ui_notice',
          channel: view,
          view,
          suppressRemember: true,
        });
        this.updateChatSummary([], {
          emptyText: 'Quick summary: No messages in this view yet.',
        });
      }
    }
    this.scrollChatToBottom({ defer: true });
  }

  setupSessionViewTabs() {
    const container = this._el.chatSessionTabs;
    if (!container) return;

    container.addEventListener('click', (e) => {
      const tab = e.target.closest('.session-view-tab');
      if (!tab) return;

      const view = tab.dataset.view;
      if (!view || view === this.activeSessionView) return;

      this.switchSessionView(view);
    });
  }

  resolveSessionLineType(msg, view) {
    if (msg.speaker_type === 'system') return 'system';
    if (msg.speaker_type === 'narrator') return 'narrator';
    if (msg.speaker_type === 'gm') return 'gm';
    if (msg.message_type === 'mechanical' || msg.message_type === 'dice_roll') return 'mechanical';
    if (view === 'gm-private') return msg.speaker_type === 'player' ? 'secret' : 'gm';
    if (msg.speaker_type === 'player') return 'player';
    return 'npc';
  }

  async loadSessionViewMessages(view, options = {}) {
    if (view === 'room') {
      await this.loadChatHistory(options);
      return;
    }

    const context = this.getChatContext();
    if (!context.campaignId) return;

    if (view === 'gm-private' && !context.characterId) {
      const log = this._el.chatLog;
      if (log) log.innerHTML = '';
      this.appendChatLine('System', 'No character selected.', 'system', {
        source: 'local-ui',
        authority: 'local',
        messageClass: 'local_ui_notice',
        channel: view,
        view,
      });
      return;
    }

    // Emit request; GameShell handles the fetch and emits session:view-data back
    this.bus.emit('user:session-view-requested', { view, options });
  }

  async loadChatHistory(options = {}) {
    const context = this.getChatContext();

    if (!context.campaignId || !context.roomId) {
      return;
    }
    const requestSequence = ++this._roomHistoryRequestSequence;

    try {
      const result = await this.fetchRoomChatHistory(options);
      if (requestSequence !== this._roomHistoryRequestSequence) {
        return;
      }
      if (result?.success && result.data?.messages) {
        this.renderRoomChatHistory(result);
        if ((this.activeChannel || 'room') === 'room') {
          if (!this._roomHistoryHasEncounterTranscript) {
            this.renderPersistedEncounterEventHistory();
          }
        }
        this.prefetchSessionViews();
        this.prefetchConnectedRoomContext();
      }
    } catch (error) {
      console.error('Failed to load chat history:', error);
    }
  }

  async fetchRoomChatHistory(options = {}) {
    return this.fetchRoomChatHistoryForContext(this.getChatContext(), options);
  }

  async fetchRoomChatHistoryForContext(context, options = {}) {
    const { force = false } = options;
    const channelKey = options.channelKey || this.activeChannel || 'room';

    if (!this.roomChatCache) {
      this.roomChatCache = new Map();
    }

    if (!this.roomChatInflight) {
      this.roomChatInflight = new Map();
    }
    if (!Number.isFinite(this.chatCacheTtlMs)) {
      this.chatCacheTtlMs = 15000;
    }

    if (!context.campaignId || !context.roomId) {
      return null;
    }

    const cacheKey = this.buildRoomChatCacheKey(context, channelKey);
    if (!force) {
      const cached = this.getCachedChatPayload(this.roomChatCache, cacheKey);
      if (cached) {
        return cached;
      }
      if (this.roomChatInflight.has(cacheKey)) {
        return this.roomChatInflight.get(cacheKey);
      }
    }

    const request = (async () => {
      let url = `/api/campaign/${context.campaignId}/room/${context.roomId}/chat?channel=${encodeURIComponent(channelKey)}`;
      if (context.mapId) {
        url += `&map_id=${encodeURIComponent(context.mapId)}`;
      }
      if (context.characterId) {
        url += `&character_id=${context.characterId}`;
      }
      const response = await fetch(url, {
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });

      if (response.status === 403) {
        console.warn('Chat access denied for campaign:', context.campaignId);
        return null;
      }

      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }

      const result = await response.json();
      if (result?.success && result.data?.messages) {
        this.setCachedChatPayload(this.roomChatCache, cacheKey, result);
      }
      return result;
    })();

    this.roomChatInflight.set(cacheKey, request);

    try {
      return await request;
    } finally {
      if (this.roomChatInflight.get(cacheKey) === request) {
        this.roomChatInflight.delete(cacheKey);
      }
    }
  }

  /**
   * Project the persisted encounter transcript from the coordinator's single
   * committed event stream.
   *
   * ChatPanel no longer polls `/api/game/{id}/events` directly. The coordinator
   * owns the one canonical cursor and its event buffer; ChatPanel renders that
   * buffer as an idempotent projection (dedup by canonical event id). If the
   * coordinator's authoritative event stream is unavailable, that is a runtime
   * sync failure — it is reported to the RuntimeStateStore and surfaced through
   * sync health rather than swallowed with a console warning.
   */
  renderPersistedEncounterEventHistory() {
    const context = this.getChatContext();
    if (!context.campaignId || !context.roomId) {
      return;
    }
    const coordinator = this.stateManager?.hexmap?.gameCoordinator || null;
    if (!coordinator || typeof coordinator.getRecentEvents !== 'function') {
      coordinator?.runtimeStateStore?.noteSyncFailure?.({
        code: 'chat_encounter_projection_unavailable',
        source: 'chat-panel',
        roomId: String(context.roomId || '').trim(),
      });
      return;
    }
    const events = coordinator.getRecentEvents(200) || [];
    if (events.length === 0) {
      return;
    }
    // Ordering metadata is derived from canonical event ids/sequence, so the
    // room chat and system-log projections cannot describe different world
    // moments.
    const orderedEvents = [...events].sort(
      (a, b) => Number(a?.id || 0) - Number(b?.id || 0),
    );
    this.handleGameEvents({ detail: { events: orderedEvents } }, {
      activeRoomId: String(context.roomId || '').trim(),
    });
  }

  async postSessionViewMessage(speaker, message, characterId) {
    const api = this.ensureChatSessionApi();
    if (!api) return;

    try {
      switch (this.activeSessionView) {
        case 'party': {
          const partyLine = this.appendChatLine(speaker, message, 'player', {
            source: 'session-local:party',
            authority: 'local',
            messageClass: 'local_ui_notice',
            channel: 'party',
            view: 'party',
          });
          const partyResult = await api.postPartyChat(speaker, message, String(characterId || ''));
          if (partyLine && partyResult?.message_id) {
            partyLine.dataset.messageId = String(partyResult.message_id);
            this.syncCurrentChatViewState('party');
          }
          this.invalidateCrossViewChatCaches();
          break;
        }

        case 'gm-private': {
          if (!characterId) {
            this.appendChatLine('System', 'No character selected.', 'system', {
              source: 'local-ui',
              authority: 'local',
              messageClass: 'local_ui_notice',
              channel: 'gm-private',
              view: 'gm-private',
            });
            return;
          }
          const requestedRoom = parseGmRoomRequest(message);
          if (requestedRoom) {
            const originRoomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
            const dungeonData = this.stateManager?.hexmap?.dungeonData || {};
            if (!originRoomId || !dungeonData?.level_id || !dungeonData?.map_id) {
              this.appendChatLine('System', 'Missing dungeon context for procedural room generation.', 'system', {
                source: 'local-ui',
                authority: 'local',
                messageClass: 'local_ui_notice',
                channel: 'gm-private',
                view: 'gm-private',
              });
              return;
            }
            this.appendChatLine(speaker, message, 'secret', {
              source: 'session-local:gm-private',
              authority: 'local',
              messageClass: 'local_ui_notice',
              channel: 'gm-private',
              view: 'gm-private',
            });
            const roomResult = await api.requestRoomGeneration({
              origin_room_id: originRoomId,
              level_id: dungeonData.level_id,
              room_type: requestedRoom.roomType,
              terrain_type: requestedRoom.terrainType,
              room_size: requestedRoom.roomSize,
              character_id: characterId,
              speaker,
              gm_private_message: message,
            });
            if (roomResult?.message) {
              this.appendChatLine('Game Master', roomResult.message, 'gm', {
                source: 'session-action',
                authority: 'authoritative',
                messageClass: 'authoritative_transcript',
                channel: 'gm-private',
                view: 'gm-private',
              });
            }
            if (roomResult?.navigation?.target_room_id) {
              this.handleNavigationResult(roomResult.navigation);
            }
            this.invalidateCrossViewChatCaches();
            break;
          }

          const requestedQuests = parseGmQuestRequest(message);
          if (requestedQuests) {
            const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
            if (!roomId) {
              this.appendChatLine('System', 'No active room available for quest generation.', 'system', {
                source: 'local-ui',
                authority: 'local',
                messageClass: 'local_ui_notice',
                channel: 'gm-private',
                view: 'gm-private',
              });
              return;
            }
            this.appendChatLine(speaker, message, 'secret', {
              source: 'session-local:gm-private',
              authority: 'local',
              messageClass: 'local_ui_notice',
              channel: 'gm-private',
              view: 'gm-private',
            });
            const questResult = await api.requestLocationQuests({
              room_id: roomId,
              count: requestedQuests.count,
              character_id: characterId,
              speaker,
              gm_private_message: message,
            });
            if (questResult?.message) {
              this.appendChatLine('Game Master', questResult.message, 'gm', {
                source: 'session-action',
                authority: 'authoritative',
                messageClass: 'authoritative_transcript',
                channel: 'gm-private',
                view: 'gm-private',
              });
            }
            await this.stateManager?.hexmap?.refreshQuestJournalFromApi?.();
            this.invalidateCrossViewChatCaches();
            break;
          }

          const requestedDungeon = parseGmDungeonRequest(message);
          if (requestedDungeon) {
            this.appendChatLine(speaker, message, 'secret', {
              source: 'session-local:gm-private',
              authority: 'local',
              messageClass: 'local_ui_notice',
              channel: 'gm-private',
              view: 'gm-private',
            });
            const dungeonResult = await api.generateDungeon({
              location_x: requestedDungeon.locationX,
              location_y: requestedDungeon.locationY,
              party_level: requestedDungeon.partyLevel || 1,
              theme: requestedDungeon.theme || undefined,
              character_id: characterId,
              speaker,
              gm_private_message: message,
            });
            const dungeonName = dungeonResult?.name || dungeonResult?.data?.name || dungeonResult?.dungeon_id || 'new dungeon';
            this.appendChatLine('Game Master', `Generated dungeon site: ${dungeonName}.`, 'gm', {
              source: 'session-action',
              authority: 'authoritative',
              messageClass: 'authoritative_transcript',
              channel: 'gm-private',
              view: 'gm-private',
            });
            this.invalidateCrossViewChatCaches();
            break;
          }

          const requestedDestination = parseGmLocationRequest(message);
          if (requestedDestination) {
            const originRoomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
            if (!originRoomId) {
              this.appendChatLine('System', 'No active room available for location generation.', 'system', {
                source: 'local-ui',
                authority: 'local',
                messageClass: 'local_ui_notice',
                channel: 'gm-private',
                view: 'gm-private',
              });
              return;
            }
            this.appendChatLine(speaker, message, 'secret', {
              source: 'session-local:gm-private',
              authority: 'local',
              messageClass: 'local_ui_notice',
              channel: 'gm-private',
              view: 'gm-private',
            });
            const locationResult = await api.requestLocationGeneration({
              destination: requestedDestination,
              origin_room_id: originRoomId,
              character_id: characterId,
              speaker,
              gm_private_message: message,
            });
            if (locationResult?.message) {
              this.appendChatLine('Game Master', locationResult.message, 'gm', {
                source: 'session-action',
                authority: 'authoritative',
                messageClass: 'authoritative_transcript',
                channel: 'gm-private',
                view: 'gm-private',
              });
            }
            if (locationResult?.navigation?.target_room_id) {
              this.handleNavigationResult(locationResult.navigation);
            }
            this.invalidateCrossViewChatCaches();
            break;
          }

          const gmPrivateLine = this.appendChatLine(speaker, message, 'secret', {
            source: 'session-local:gm-private',
            authority: 'local',
            messageClass: 'local_ui_notice',
            channel: 'gm-private',
            view: 'gm-private',
          });
          const gmPrivateResult = await api.postGmPrivate(characterId, speaker, message);
          if (gmPrivateLine && gmPrivateResult?.message_id) {
            gmPrivateLine.dataset.messageId = String(gmPrivateResult.message_id);
            this.syncCurrentChatViewState('gm-private');
          }
          this.invalidateCrossViewChatCaches();
          break;
        }

        case 'system-log':
          return;
      }
    } catch (err) {
      console.error(`Failed to post to ${this.activeSessionView}:`, err);
      this.appendChatLine('System', `Failed to send: ${err.message}`, 'system', {
        source: 'local-ui',
        authority: 'local',
        messageClass: 'local_ui_notice',
        channel: this.activeSessionView,
        view: this.activeSessionView,
      });
    }

    this.prefetchSessionViews();
  }

  navigateToDungeonContext(dungeonSwitch) {
    // Chat panel delegates navigation intent to the unified runtime path.
    // It does not own routing/rule logic and must not mutate URL context.
    if (!this.bus) {
      console.error('[Navigation] event bus unavailable for dungeon switch');
      return;
    }
    this.bus.emit('user:navigate-dungeon', { dungeonSwitch });
  }

  ensureChatSessionApi() {
    const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
    if (!campaignId) return null;

    if (!this.chatSessionApi || this.chatSessionApi.campaignId !== campaignId) {
      this.chatSessionApi = new ChatSessionApi(campaignId);
    }
    return this.chatSessionApi;
  }

  async fetchSessionViewData(view, options = {}) {
    const { force = false } = options;
    const context = this.getChatContext();
    const cacheKey = this.buildSessionViewCacheKey(view, context);
    const shouldCache = true;
    const cacheTtlMs = view === 'system-log' ? 3000 : this.chatCacheTtlMs;
    if (!cacheKey) {
      return null;
    }

    if (!this.sessionViewCache) {
      this.sessionViewCache = new Map();
    }
    if (!this.sessionViewInflight) {
      this.sessionViewInflight = new Map();
    }
    if (!Number.isFinite(this.chatCacheTtlMs)) {
      this.chatCacheTtlMs = 15000;
    }

    if (!force && shouldCache) {
      const cached = this.getCachedChatPayload(this.sessionViewCache, cacheKey, cacheTtlMs);
      if (cached) {
        return cached;
      }
      if (this.sessionViewInflight.has(cacheKey)) {
        return this.sessionViewInflight.get(cacheKey);
      }
    }

    const api = this.ensureChatSessionApi();
    if (!api) {
      return null;
    }

    const request = (async () => {
      let data = null;

      switch (view) {
        case 'party':
          data = await api.getPartyChat({
            limit: 50,
            characterId: context.characterId,
          });
          break;

        case 'gm-private':
          data = await api.getGmPrivate(context.characterId, { limit: 50 });
          break;

        case 'system-log':
          data = await api.getSystemLog({ limit: 100 });
          break;
      }

      if (shouldCache) {
        this.setCachedChatPayload(this.sessionViewCache, cacheKey, data || { messages: [] });
      }
      return data;
    })();

    if (shouldCache) {
      this.sessionViewInflight.set(cacheKey, request);
    }

    try {
      return await request;
    } finally {
      if (shouldCache && this.sessionViewInflight.get(cacheKey) === request) {
        this.sessionViewInflight.delete(cacheKey);
      }
    }
  }

  prefetchConnectedRoomContext(limit = 2) {
    const hexmap = this.stateManager?.hexmap;
    const campaignId = hexmap?.resolveCampaignId?.() || null;
    const currentRoomId = hexmap?.resolveActiveRoomId?.() || null;
    const characterId = Number(hexmap?.characterData?.id || 0) || null;
    const mapId = String(
      hexmap?.dungeonData?.map_id
      || hexmap?.launchContext?.map_id
      || hexmap?.stateManager?.get?.('mapId')
      || ''
    ).trim() || null;
    const connections = typeof hexmap?.getVisualConnections === 'function'
      ? hexmap.getVisualConnections()
      : (Array.isArray(hexmap?.dungeonData?.connections) ? hexmap.dungeonData.connections : []);
    if (!campaignId || !currentRoomId || !connections.length) {
      return;
    }

    const nextRoomIds = [];
    connections.forEach((connection) => {
      if (connection?.is_passable === false) {
        return;
      }
      const fromRoomId = typeof hexmap?.getConnectionRoomId === 'function'
        ? hexmap.getConnectionRoomId(connection, 'from')
        : connection?.from_room;
      const toRoomId = typeof hexmap?.getConnectionRoomId === 'function'
        ? hexmap.getConnectionRoomId(connection, 'to')
        : connection?.to_room;
      if (fromRoomId === currentRoomId && toRoomId) {
        nextRoomIds.push(String(toRoomId));
      } else if (toRoomId === currentRoomId && fromRoomId) {
        nextRoomIds.push(String(fromRoomId));
      }
    });

    Array.from(new Set(nextRoomIds)).filter(Boolean).slice(0, limit).forEach((roomId) => {
      const context = { campaignId, roomId, characterId, mapId };
      void this.fetchRoomChatHistoryForContext(context, { channelKey: 'room' }).catch((error) => {
        console.debug(`Skipped connected-room chat warm for ${roomId}:`, error?.message || error);
      });
      this.bus.emit('room:view-prefetch-requested', { campaignId, roomId });
    });
  }

}
