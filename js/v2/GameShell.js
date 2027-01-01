/**
 * @file GameShell.js
 *
 * Top-level orchestrator for hexmap-v2.
 *
 * Responsibilities:
 *   - Parse Drupal settings into a structured launch context
 *   - Instantiate GameEventBus, ECS, canvas modules, systems, and panels
 *   - Wire ECS system callbacks → bus events (no direct callbacks between modules)
 *   - Delegate all sub-domain logic to owned modules
 *
 * NOT responsible for:
 *   - Rendering (HexCanvas owns that)
 *   - DOM manipulation (panels own that)
 *   - Game rules (systems own that)
 *   - Authoritative game-state decisions (server engine owns that)
 *
 * Authority boundary:
 *   - This shell is a projection/runtime host for server-authored state.
 *   - Do not add client-side rule engines that reinterpret encounter or
 *     navigation legality. Consume server contracts and render/dispatch only.
 *
 * @see GameEventBus
 * @see canvas/HexCanvas
 * @see systems/EncounterSystem
 */
import { GameEventBus } from './GameEventBus.js';
import { HexCanvas } from './canvas/HexCanvas.js?v=20270101-los-performance-1';
import { classifyH3Scope, classifyDistrictMoveFailure, h3CanonicalActionLabel, h3StageProgressSummary, h3JourneyTuple } from './utils/h3-scope-status-utils.js?v=20261231-r14-scope-decisions-1';
import { HexTokenRenderer } from './canvas/HexTokenRenderer.js?v=20270101-rendered-click-occupancy-1';
import { HexFogOfWar } from './canvas/HexFogOfWar.js?v=20270101-client-destination-1';
import { HexInputHandler } from './canvas/HexInputHandler.js?v=20270101-rendered-click-occupancy-1';
import { EncounterSystem } from './systems/EncounterSystem.js?v=20270101-los-calculation-status-1';
import { NavigationSystem } from './systems/NavigationSystem.js?v=20270101-los-calculation-status-1';
import { PlayerAutomation } from './systems/PlayerAutomation.js?v=20260608-v2-chat-persistence-dev-1';
import { QuestSystem } from './systems/QuestSystem.js?v=20260608-v2-quest-summary-merge-2';
import { MerchantPanel } from './panels/MerchantPanel.js?v=20270101-los-calculation-status-1';
import { CombatPanel } from './panels/CombatPanel.js?v=20261211-hydration-simplify-1';
import { ActionRailPanel } from './panels/ActionRailPanel.js?v=20270101-los-calculation-status-1';
import { ChatPanel } from './panels/ChatPanel.js?v=20261212-clean-transcript-1';
import { QuestPanel } from './panels/QuestPanel.js?v=20261115-quest-goals-4';
import { InventoryPanel } from './panels/InventoryPanel.js?v=20270101-los-calculation-status-1';
import { CharacterPanel } from './panels/CharacterPanel.js?v=20261208-campaign-ownership-1';
import { RoomViewPanel } from './panels/RoomViewPanel.js?v=20261204-level-up-instance-links-1';
import { StatusPanel } from './panels/StatusPanel.js?v=20270101-no-los-refresh-graphic-1';
import { normalizeInventoryState } from './utils/inventory-utils.js';
import { normalizeQuestSummaryPayload } from './utils/quest-utils.js?v=20261115-quest-goals-4';
import { normalizeAuthoritativeStateActorRef } from './utils/authoritative-state-utils.js';
import { GameShellFetchBridge } from './shell/GameShellFetchBridge.js?v=20261231-surface-walking-5';
import { GameShellCampaignSettingsCoordinator } from './shell/GameShellCampaignSettingsCoordinator.js?v=20261207-storyline-attachment-1';
import { GameShellTargetPickController } from './shell/GameShellTargetPickController.js';
import { GameShellQuestCoordinator } from './shell/GameShellQuestCoordinator.js?v=20261214-district-visibility-1';
import { GameShellRoomGenerationCoordinator } from './shell/GameShellRoomGenerationCoordinator.js';
import { SpriteService } from '../SpriteService.js?v=20261227-runtime-recovery-1';
import { CanonicalScopeResolver } from './scope/CanonicalScopeResolver.js?v=20270101-boot-performance-1';

import { GameCoordinator } from '../game-coordinator/GameCoordinator.js?v=20270101-los-calculation-status-1';
import {
  EntityManager,
  PositionComponent,
  RenderComponent,
  IdentityComponent,
  MovementComponent,
  StatsComponent,
  ActionsComponent,
  CombatComponent,
  RenderSystem,
  MovementSystem,
  TurnManagementSystem,
  CombatSystem,
} from '../ecs/index.js?v=20270101-planar-level-target-1';
import {
  _getPresentationObjectDefinitions,
  _getVisualOccupants,
  _getVisualActorRoster,
  _getEntityDisplayName,
  _isVisualOccupantVisible,
  _parseVisualHexId,
  _getConnectionRoomId,
  _getConnectionHex,
  _getActiveRoomData,
  _getActiveRoomHex,
  _buildActiveRoomOccupantSummary,
  _getObjectDefinition,
  _buildObstacleMobilityProfile,
  _getObstacleMobilityAtHex,
  _getAxialLine,
  _resolveEntityPositionForViewedLevel,
  _hasLineOfSight,
  _hexBlocksSight,
  _getHostileTargets,
  _normalizeAuthoritativeNavigationCapability,
  _normalizeHexPayload,
  _findLaunchPlayerEntity,
  _preloadSpriteUrls,
  _flattenQuestObjectives,
  _isPlainObject,
  _hasMeaningfulValue,
  _mergeRoomMetadata,
  _buildRoomSubtitle,
  _buildRoomConnections,
  _buildRenderableEntityBlueprints,
  _buildVisualOccupantIndex,
  _resolveVisualOccupant,
  _normalizeRenderableEntityType,
  _normalizeRenderableEntityTeam,
  _buildRenderableEntityKey,
  _buildRenderableProjectionKey,
  _buildLogicalActorIdentityKey,
  _buildRuntimeBundleQueryForRoom,
} from './shell/GameShellProjectionHelpers.js?v=20270101-shared-level-los-1';
import { MapAssetClient } from './map/MapAssetClient.js?v=20261225-gate7-1';
import { MapController } from './map/MapController.js?v=20261231-r14-scope-zoom-clamp-1';
import { GameplaySurfaceAdapter, GAMEPLAY_DEFAULT_HEX_SIZE } from './map/GameplaySurfaceAdapter.js?v=20261231-surface-walking-1';
import { MapScene } from './map/MapScene.js';
/** Canvas config defaults — matches old hexmap behavior.config */
const DEFAULT_CANVAS_CONFIG = {
  hexSize: 30,
  gridWidth: 20,
  gridHeight: 20,
  minZoom: 0.5,
  maxZoom: 3.0,
  defaultVisionRange: 8,
  backgroundColor: 0x1a1a2e,
  serverStateSyncIntervalMs: 3000,
};
const HEXMAP_UI_BUILD_VERSION = '20270101-native-h3-movement-authority-1';
export class GameShell {
  /**
   * @param {HTMLElement} container - Root DOM container for hexmap-v2
   * @param {object} rawSettings    - drupalSettings.dungeoncrawlerContent subset
   */
  constructor(container, rawSettings = {}) {
    console.info('[GameShell] module loaded', {
      version: HEXMAP_UI_BUILD_VERSION,
    });
    this.container = container;

    /** Parsed launch context from Drupal settings */
    this.launchContext = rawSettings.hexmapLaunchContext || {};
    /** Full dungeon payload (room graph, entity instances, quest data) */
    this.dungeonData = rawSettings.hexmapDungeonData || {};
    /** Canonical visual bootstrap state from MapVisualStateProjector */
    this.mapVisualState = rawSettings.map_visual_state || {};
    /** Launch character summary for initial sheet hydration */
    this.launchCharacter = rawSettings.hexmapLaunchCharacter || {};
    /** Quest summary payload for initial QuestPanel render */
    this.questSummary = rawSettings.hexmapQuestSummary || {};
    /** Server-side bootstrap timing breakdown for current page load */
    this.bootstrapPerf = rawSettings.hexmapBootstrapPerf || {};

    this.currentUserId = Number(rawSettings.userId || rawSettings.user?.uid || 0);
    this.campaignAccess = this._normalizeCampaignAccess(rawSettings.campaignAccess || {});
    this.activeCampaignMode = this.campaignAccess.current_mode || this.campaignAccess.default_mode || 'player';
    this.activeRoomId = null;
    this._syncActiveRoomAuthorityFromRuntimePayload();
    this.characterData = this.launchCharacter;
    this.spriteService = new SpriteService();
    this.canonicalScopeResolver = new CanonicalScopeResolver();
    this._canonicalScopeReady = false;
    this._hexmapShim = null;
    this._stateManagerShim = null;
    this._domUnsubs = [];
    this._busUnsubs = [];
    this._inventoryRefreshSequence = 0;
    this._characterRefreshSequence = 0;
    this._nativeScopeRefreshPending = false;
    this._followPlayer = true;
    this._lastRosterRuntimeRefreshAt = 0;
    this.reset();

    // Sub-module handles — populated in init()
    this.bus = null;

    /** @type {{ app: import('./canvas/HexCanvas').HexCanvas, tokens: HexTokenRenderer, fog: HexFogOfWar, input: HexInputHandler }} */
    this.canvas = null;

    /** @type {MapController|null} */
    this.mapController = null;
    /** @type {MapAssetClient|null} */
    this._mapAssetClient = null;
    this._gameplayMapSyncSerial = 0;
    this._lastGameplayMapSyncKey = '';
    /** @type {object|null} Normalized server h3_scope streaming status. */
    this._h3ScopeStatus = null;
    this._h3ScopePollTimer = null;
    this._h3ScopeMapSwitchPending = false;
    this._h3CountdownInterval = null;
    this._h3StripControlsBound = false;
    this._h3LastRuntimeQuery = null;
    this._h3StatusShown = false;
    this._h3LastStageByDistrict = new Map();
    this._undefinedDistrictPromptDismissed = new Set();
    this._h3RecentEvents = [];
    this._h3VisitedR10s = new Set();
    this._h3ExpectedR10s = null;
    this._h3RetryAfterMissing = false;

    /** @type {{ encounter: EncounterSystem, navigation: NavigationSystem, automation: PlayerAutomation, quest: QuestSystem }} */
    this.systems = {};

    /** @type {{ merchant: MerchantPanel, combat: CombatPanel, actionRail: ActionRailPanel, chat: ChatPanel, quest: QuestPanel, inventory: InventoryPanel, character: CharacterPanel, roomView: RoomViewPanel, status: StatusPanel }} */
    this.panels = {};

    /** @type {GameCoordinator|null} */
    this.gameCoordinator = null;
    this._encounterHydrationReady = false;
    /** @type {GameShellFetchBridge|null} */
    this.fetchBridge = null;
    /** @type {GameShellCampaignSettingsCoordinator|null} */
    this.campaignSettingsCoordinator = new GameShellCampaignSettingsCoordinator(this);
    /** @type {GameShellTargetPickController|null} */
    this.targetPickController = new GameShellTargetPickController(this);
    /** @type {GameShellQuestCoordinator|null} */
    this.questCoordinator = new GameShellQuestCoordinator(this);
    /** @type {GameShellRoomGenerationCoordinator|null} */
    this.roomGenerationCoordinator = new GameShellRoomGenerationCoordinator(this);

    // ECS — populated in _initECS()
    this.entityManager = null;
    this.renderSystem = null;
    this.movementSystem = null;
    this.combatSystem = null;
    this.turnManagementSystem = null;

    /** @type {Array} Latest flat occupant list for the active room (used by merchant stock loader) */
    this._currentOccupants = [];
    /** @type {Set<string>} authoritative actor movement requests currently in flight */
    this._actorMovesPending = new Set();
    /** @type {Map<string, object>} latest unsent move per actor */
    this._actorQueuedMoves = new Map();
    /** @type {Map<string, object>} moves waiting on exact district gameplay data */
    this._actorWaitingMoves = new Map();
    /** @type {Map<string, number>} merchantRef → request token (prevent stale responses) */
    this._merchantRequestTokens = new Map();
    /** @type {number} room-view request token */
    this._roomViewRequestToken = 0;
    /** @type {Map<string, Promise>} in-flight room view requests keyed by campaignId:roomId */
    this._roomViewInflight = new Map();
    /** @type {string|null} last fetched view key */
    this._roomViewLastKey = null;
    /** @type {boolean} current room view has gallery content */
    this._roomViewHasContent = false;
    /** @type {number|null} pending retry timer */
    this._roomViewRetryTimer = null;
    /** @type {Map<string, number>} room-view key -> retry window start ms */
    this._roomViewRetryStartedAt = new Map();
    /** @type {number} total room-view retry window before hard failure */
    this._roomViewRetryWindowMs = 180000;
    /** @type {boolean} chat history already loaded for this session */
    this._chatHistoryLoaded = false;
    /** @type {number} monotonic chat-history request sequence */
    this._chatHistoryRequestToken = 0;
    /** @type {{transitionId:string, roomId:string, campaignId:number, characterId:number|null, mapId:string}|null} */
    this._pendingRoomEntryAcknowledgement = null;
    /** @type {Set<string>} transition-scoped acknowledgement requests already sent */
    this._completedRoomEntryAcknowledgements = new Set();
    /** @type {string} active acknowledgement request key */
    this._roomEntryAcknowledgementInflightKey = '';
    /** @type {string} currently active tab id */
    this.activeGameShellTab = 'map';
    /** @type {boolean} settings panel hydration guard */
    this._campaignSettingsLoaded = false;
    /** @type {boolean} settings panel fetch lock */
    this._campaignSettingsLoading = false;
    /** @type {object|null} last settings payload */
    this._campaignSettingsPayload = null;
    /** @type {Set<string>} dedupe set for missing navigation capability contract warnings */
    this._missingNavigationExitsWarnings = new Set();
    /** @type {{ sourceRef: Array|null, sourceLength: number, normalized: Array, byRoom: Map<string, Array> }} */
    this._navigationCapabilitiesCache = {
      sourceRef: null,
      sourceLength: 0,
      normalized: [],
      byRoom: new Map(),
    };
    /** @type {number} monotonic room transition sequence */
    this._roomTransitionSequence = 0;
    /** @type {string} last processed external room transition id */
    this._lastExternalRoomTransitionId = '';
    /** @type {HTMLDivElement|null} map right-click context menu */
    this._hexContextMenuEl = null;
    /** @type {Function|null} global context menu dismiss handler */
    this._hexContextMenuDismissHandler = null;
    /** @type {{ actionKey:string, button:HTMLButtonElement, promptLabel:string, allowedKinds:string[], sourceSurface:string }|null} */
    this._targetPickSession = null;
    /** @type {HTMLElement|null} */
    this._targetPickPromptEl = null;
    /** @type {Function|null} */
    this._authoritativeGameEventsHandler = null;
  }

  /**
   * Refresh quest journal state from the server and emit the canonical summary.
   *
   * @returns {Promise<boolean>}
   *   TRUE when refreshed successfully; otherwise FALSE.
   */
  async refreshQuestJournalFromApi(context = {}) {
    return this.questCoordinator?.refreshQuestJournalFromApi(context);
  }

  /**
   * Apply quest updates from authoritative chat payloads.
   * First refreshes from quest-journal API; falls back to local merge if needed.
   *
   * @param {Array} questUpdates
   * @returns {Promise<boolean>}
   */
  async applyQuestUpdates(questUpdates = []) {
    return this.questCoordinator?.applyQuestUpdates(questUpdates);
  }

  /**
   * Initialize all sub-modules. Called from Drupal.behaviors.hexMapV2.attach.
   * Order: bus → ECS → canvas → systems → panels → emit game:init
   */
  init() {
    const clientInitStartedAt = globalThis.performance?.now?.() ?? Date.now();
    this.bus = new GameEventBus();
    this._initECS();
    this._initCanvas();
    this._initSystems();
    this._initPanels();
    this._setNativeScopeRefreshPending(true, 'Loading canonical map scope...');
    this._applyCampaignModeGates();
    this._bindMapControls();
    this._bindInteractionEvents();
    this.setupFullscreenToggle();
    // Portrait textures load asynchronously, often after the token layer has
    // already rendered. Re-emit the entity set when one lands so map tokens
    // pick up the same art the chat tab shows instead of keeping placeholders.
    if (!this._spriteTextureReadyUnsub) {
      this._spriteTextureReadyUnsub = this.spriteService?.onTextureReady?.(() => {
        this._scheduleTokenSpriteRefresh();
      }) || null;
    }
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function' && !this._authoritativeGameEventsHandler) {
      this._authoritativeGameEventsHandler = (customEvent = {}) => {
        const events = Array.isArray(customEvent?.detail?.events) ? customEvent.detail.events : [];
        this._projectAuthoritativeMovementEvents(events);
      };
      window.addEventListener('dungeoncrawler:game-events', this._authoritativeGameEventsHandler);
    }

    // Build flat quests array with objectives flattened from phases
    const allQuests = [
      ...(Array.isArray(this.questSummary?.active) ? this.questSummary.active : []),
      ...(Array.isArray(this.questSummary?.offers) ? this.questSummary.offers : []),
      ...(Array.isArray(this.questSummary?.leads)  ? this.questSummary.leads  : []),
    ].map((q) => ({ ...q, objectives: _flattenQuestObjectives(q) }));

    const launchCharacterId = this.launchCharacter?.id ?? this.launchContext?.character_id ?? null;
    const launchCampaignId = Number(
      this.launchContext?.campaign_id
      || this.launchCharacter?.campaignId
      || this.launchCharacter?.campaign_id
      || 0
    ) || null;
    const launchInventoryContext = {
      characterId: launchCharacterId,
      campaignId: launchCampaignId,
      inventory: this.launchCharacter?.inventory ?? {
        items: this.launchCharacter?.inventory?.items ?? [],
        currency: this.launchCharacter?.currency ?? this.launchCharacter?.inventory?.currency ?? {},
      },
      equipment: Array.isArray(this.launchCharacter?.equipment) ? this.launchCharacter.equipment : [],
      currency: this.launchCharacter?.currency ?? this.launchCharacter?.inventory?.currency ?? {},
      abilities: this.launchCharacter?.abilities ?? this.launchCharacter?.data?.abilities ?? {},
    };

    this.currentCharacterInventoryContext = launchInventoryContext;

    this.bus.emit('game:init', {
      launchContext: this.launchContext,
      // Canonical keys panels expect
      character:     this.launchCharacter,
      inventory:     launchInventoryContext.inventory,
      inventoryContext: launchInventoryContext,
      quests: allQuests,
      // Raw payloads for systems that need full context
      launchCharacter: this.launchCharacter,
      questSummary:  this.questSummary,
      dungeonData:   this.dungeonData,
      mapVisualState: this.mapVisualState,
      activeRoomId:  this.activeRoomId,
    });
    this._emitInitialRoomState();
    this._syncActiveRoomEntities();
    void this._syncGameplayMapScene?.();
    this._initApiHandlers();
    this._syncInitialActiveTabState();
    this._initGameCoordinator();
    void this._hydrateCanonicalBootstrap()
      .then(() => this.bus?.emit?.('game:initial-load-ready'))
      .catch((error) => {
        console.error('[GameShell] manifest-first hydration failed', error);
        this._setNativeScopeRefreshPending(false);
        this.bus?.emit?.('game:initial-load-ready', { error: true });
      });
    void this._triggerPendingRoomGeneration();
    this._recordClientPerformance('shell_init_ms', Number((
      (globalThis.performance?.now?.() ?? Date.now()) - clientInitStartedAt
    ).toFixed(2)));
  }

  async _hydrateCanonicalBootstrap() {
    const hydrationStartedAt = globalThis.performance?.now?.() ?? Date.now();
    const canonicalScope = await this.canonicalScopeResolver.resolveActiveScope({
      campaign_id: String(this.launchContext?.campaign_id || this.resolveCampaignId() || ''),
      character_id: String(this.launchContext?.character_id || ''),
      display_resolution: String(this.launchContext?.display_resolution || 14),
    });
    const scopeResolvedAt = globalThis.performance?.now?.() ?? Date.now();
    this._canonicalScope = canonicalScope;
    this._refreshMovementSurfaceIndex?.();
    this._runtimeBundlePayload = {
      launch_context: this.launchContext,
      dungeon_payload: this.dungeonData,
      map_visual_state: this.mapVisualState,
      launch_character: this.launchCharacter,
      quest_summary: this.questSummary,
    };
    const actorLevel = Number(canonicalScope?.manifest?.active_level_id);
    if (this._followActorView !== false && Number.isInteger(actorLevel)) {
      this._viewedLevelId = actorLevel;
    }
    const merged = this.canonicalScopeResolver.mergeBundle(
      this._runtimeBundlePayload,
      canonicalScope,
      { viewedLevelId: this._viewedLevelId },
    );
    const mergedAt = globalThis.performance?.now?.() ?? Date.now();
    this._canonicalScopeReady = true;
    this.applyRuntimeStateBundle(merged);
    this._setNativeScopeRefreshPending(false);
    const completedAt = globalThis.performance?.now?.() ?? Date.now();
    this._recordClientPerformance('canonical_boot', {
      canonical_scope_ms: Number((scopeResolvedAt - hydrationStartedAt).toFixed(2)),
      merge_ms: Number((mergedAt - scopeResolvedAt).toFixed(2)),
      apply_ms: Number((completedAt - mergedAt).toFixed(2)),
      total_ms: Number((completedAt - hydrationStartedAt).toFixed(2)),
      ...(canonicalScope?.metrics || {}),
    });
    return merged;
  }

  _recordClientPerformance(stage, value) {
    const snapshot = globalThis.dcPerf || (globalThis.dcPerf = {});
    snapshot.hexmap ||= {
      server: this.bootstrapPerf || {},
    };
    if (value && typeof value === 'object') {
      snapshot.hexmap[stage] = { ...value, recorded_at: Date.now() };
    } else {
      snapshot.hexmap[stage] = value;
    }
    console.info('[GameShell] boot performance', {
      stage,
      value,
    });
    this.bus?.emit?.('map:performance', { subsystem: 'boot', stage, value });
    return snapshot.hexmap;
  }

  _syncInitialActiveTabState() {
    const shell = this.container?.closest?.('[data-game-shell]')
      || this.container?.querySelector?.('[data-game-shell]')
      || (typeof document !== 'undefined' ? document.querySelector('[data-game-shell]') : null)
      || null;
    const activeTab = shell?.dataset?.gameShellActive || '';
    console.log('[GameShell] _syncInitialActiveTabState', {
      activeTab: activeTab || null,
      shellFound: Boolean(shell),
    });
    if (!activeTab) {
      return;
    }

    window.dispatchEvent(new CustomEvent('dungeoncrawler:game-shell-tab-changed', {
      detail: {
        tabId: activeTab,
        source: 'gameshell-init-sync',
      },
    }));
  }

  _initGameCoordinator() {
    const campaignId = Number(this.resolveCampaignId?.() || this.launchContext?.campaign_id || 0) || 0;
    if (campaignId <= 0 || !this.canUseServerCombatApi()) {
      this.gameCoordinator = null;
      return;
    }

    const hexmapShim = this._buildHexmapShim();
    this.gameCoordinator = new GameCoordinator(campaignId, hexmapShim);
    const coordinatorRequestId = `encounter-bootstrap-${campaignId}-${Date.now()}`;
    this.bus?.emit?.('game:backend-request-start', {
      requestId: coordinatorRequestId,
      label: 'Loading available actions...',
      source: 'encounter-bootstrap',
    });
    if (this.bootstrapPerf && typeof console !== 'undefined' && typeof console.info === 'function') {
      console.info('[GameShell] hexmap bootstrap timings (ms)', this.bootstrapPerf);
    }
    this.gameCoordinator.init()
      .then(async () => {
        this._encounterHydrationReady = true;
        const authoritativeRoomId = String(this.gameCoordinator?.phaseManager?.activeRoomId || '').trim();
        if (authoritativeRoomId && authoritativeRoomId !== this.activeRoomId) {
          // Keep room authority and navigation capabilities atomic: coordinator
          // bootstrap room changes must be hydrated from canonical visual-state.
          try {
            await this.loadRuntimeStateBundle(
              this.buildRuntimeBundleQueryForRoom(authoritativeRoomId, {
                startQ: this.launchContext?.start_q,
                startR: this.launchContext?.start_r,
              }),
            );
          } catch (error) {
            console.warn('[GameShell] Coordinator bootstrap room sync failed; suppressing unsynchronized room activation', {
              authoritativeRoomId,
              activeRoomId: this.activeRoomId || null,
              status: Number(error?.status || 0) || null,
              code: String(error?.code || '').trim() || null,
              message: error?.message || error,
            });
          }
        }
        this.panels?.actionRail?.refreshActionRail?.();
        if (this.activeGameShellTab === 'merchant') {
          await this._loadMerchantStock();
        }
      })
      .catch((error) => {
        console.warn('GameCoordinator init failed; coordinator-driven action dispatch disabled:', error?.message || error);
        this.gameCoordinator = null;
        this.panels?.actionRail?.refreshActionRail?.();
      })
      .finally(() => {
        this.bus?.emit?.('game:backend-request-end', {
          requestId: coordinatorRequestId,
          source: 'encounter-bootstrap',
        });
      });
  }

  buildRuntimeBundleQueryForRoom(roomId = '', options = {}) {
    return _buildRuntimeBundleQueryForRoom(this, roomId, options);
  }

  /**
   * Emit room:changed and room:occupants-changed for the active room on startup,
   * using the bootstrapped mapVisualState from Drupal settings.
   * @private
   */
  _emitInitialRoomState() {
    const roomId = this.activeRoomId;
    if (!roomId) return;
    this._synchronizePartyOccupantsToRoom(roomId);

    const visualRooms = this.mapVisualState?.topology?.rooms ?? {};
    const room = _mergeRoomMetadata(visualRooms[roomId] ?? null, {}, roomId);
    const roomName = room?.name ?? roomId;
    this._activeRoomData = room ?? null;
    const roomHexes = Array.isArray(room?.hexes) ? room.hexes : [];
    const roomObjectCount = roomHexes.reduce((count, hex) => count + (Array.isArray(hex?.objects) ? hex.objects.length : 0), 0);
    console.info('[GameShell] active room resolved', {
      roomId,
      roomName,
      hasRoom: !!room,
      hasDescription: Boolean(String(room?.description ?? '').trim()),
      descriptionLength: String(room?.description ?? '').trim().length,
      hexCount: roomHexes.length,
      objectCount: roomObjectCount,
      connectionCount: _buildRoomConnections(roomId, this.mapVisualState).length,
      mapMetaActiveRoomId: this.mapVisualState?.map_meta?.active_room_id ?? null,
    });

    const occupantsData = this.mapVisualState?.occupants ?? {};
    const partyOccupants = (Array.isArray(occupantsData.party) ? occupantsData.party : [])
      .map((o) => ({ ...o, is_party: true }));
    const entityOccupants = Array.isArray(occupantsData.entities) ? occupantsData.entities : [];
    const allOccupants = [...partyOccupants, ...entityOccupants];
    const roomOccupants = allOccupants.filter(
      (o) => String(o?.room_id ?? '') === roomId && o?.state?.hidden !== true,
    );

    this._currentOccupants = roomOccupants;
    console.log('[GameShell] _emitInitialOccupants', {
      total: allOccupants.length,
      forRoom: roomOccupants.length,
      npcsWithPortrait: roomOccupants.filter((o) => o?.presentation?.portrait_url).length,
      npcSample: roomOccupants.filter((o) => o?.occupant_type === 'npc').map((o) => ({ name: o?.label, portrait: o?.presentation?.portrait_url ? o.presentation.portrait_url.slice(-40) : null })),
      playerPlacementSample: roomOccupants
        .filter((o) => String(o?.occupant_type ?? '') === 'player_character' || o?.is_party === true)
        .map((o) => ({
          label: o?.label ?? null,
          actorRef: o?.occupant_ref ?? o?.actor_ref ?? null,
          roomId: o?.room_id ?? null,
          placement: o?.placement ?? null,
          source: o?.source ?? null,
        })),
    });
    this._emitCanonicalRoomChanged({
      roomId,
      roomName,
      room,
      occupants: roomOccupants,
      source: 'shell-initial-state',
      phase: 'bootstrap',
      loadData: false,
    });
  }

  _nextRoomTransitionId(source = 'shell', phase = 'applied') {
    this._roomTransitionSequence += 1;
    return `room-transition-${source}-${phase}-${this._roomTransitionSequence}`;
  }

  _emitCanonicalRoomChanged({
    roomId,
    roomName = '',
    room = null,
    occupants = null,
    source = 'shell',
    phase = 'applied',
    transitionId = '',
    loadData = true,
    forceView = false,
    preserveView = false,
  } = {}) {
    const normalizedRoomId = String(roomId || '').trim();
    if (!normalizedRoomId) {
      return;
    }

    const resolvedRoom = _mergeRoomMetadata(
      this.mapVisualState?.topology?.rooms?.[normalizedRoomId] ?? null,
      room || {},
      normalizedRoomId,
    );
    const resolvedRoomName = String(roomName || resolvedRoom?.name || normalizedRoomId).trim() || normalizedRoomId;
    const transition = {
      id: String(transitionId || '').trim() || this._nextRoomTransitionId(source, phase),
      source,
      phase,
      roomId: normalizedRoomId,
      timestamp: Date.now(),
    };
    this._chatHistoryLoaded = false;
    this._undefinedDistrictPromptDismissed?.clear?.();
    this.activeRoomId = normalizedRoomId;
    this._synchronizePartyOccupantsToRoom(normalizedRoomId);
    if (this.mapVisualState && typeof this.mapVisualState === 'object') {
      if (!this.mapVisualState.map_meta || typeof this.mapVisualState.map_meta !== 'object') {
        this.mapVisualState.map_meta = {};
      }
      this.mapVisualState.map_meta.active_room_id = normalizedRoomId;
    }
    this._activeRoomData = resolvedRoom;
    this._setStateValue('activeRoomId', normalizedRoomId);
    this._clearRoomViewRetry();
    this._roomViewLastKey = null;
    this._roomViewHasContent = false;
    this._merchantStockLoading = false;
    this._pendingRoomEntryAcknowledgement = {
      transitionId: transition.id,
      roomId: normalizedRoomId,
      campaignId: Number(this.launchContext?.campaign_id || 0) || 0,
      characterId: Number(
        this.resolveLaunchCharacterRuntimeContext?.().characterId
        || this.launchCharacter?.id
        || this.launchContext?.character_id
        || 0
      ) || null,
      mapId: String(
        this.dungeonData?.map_id
        || this.launchContext?.map_id
        || ''
      ).trim(),
    };

    this.bus.emit('room:changed', {
      roomId: normalizedRoomId,
      roomName: resolvedRoomName,
      room: resolvedRoom,
      sceneImageUrl: resolvedRoom?.image_url ?? null,
      connections: _buildRoomConnections(normalizedRoomId, this.mapVisualState),
      mapVisualState: this.mapVisualState,
      displayResolution: Number(this.mapVisualState?.map_meta?.h3_scope?.display_resolution || 14),
      responders: [],
      transition,
      _source: 'shell',
    });
    this.bus.emit('room:transitioned', {
      roomId: normalizedRoomId,
      roomName: resolvedRoomName,
      room: resolvedRoom,
      transition,
      source,
      phase,
      _source: 'shell',
    });

    const resolvedOccupants = Array.isArray(occupants)
      ? occupants
      : this.getVisualOccupants().filter((entry) => String(entry?.room_id || '') === normalizedRoomId && this.isVisualOccupantVisible(entry));
    this._currentOccupants = resolvedOccupants;
    const resolvedActorRoster = this.getActiveRoomActorRoster(normalizedRoomId);
    this.bus.emit('room:occupants-membership-changed', {
      roomId: normalizedRoomId,
      roomName: resolvedRoomName,
      occupants: resolvedOccupants,
      transition,
      _source: 'shell',
    });
    // Compatibility event retained during staged bus-migration.
    this.bus.emit('room:occupants-changed', {
      roomId: normalizedRoomId,
      roomName: resolvedRoomName,
      occupants: resolvedOccupants,
      transition,
      _source: 'shell',
    });
    this.bus.emit('room:actor-roster-changed', {
      roomId: normalizedRoomId,
      roomName: resolvedRoomName,
      actorRoster: {
        schema_version: String(this.mapVisualState?.actor_roster?.schema_version || 'actor-roster-v1'),
        room_id: normalizedRoomId,
        default_filter: String(this.mapVisualState?.actor_roster?.default_filter || 'party'),
        available_filters: Array.isArray(this.mapVisualState?.actor_roster?.available_filters)
          ? this.mapVisualState.actor_roster.available_filters
          : ['all', 'party', 'allied', 'hostile', 'neutral', 'hazard'],
        sort_modes: Array.isArray(this.mapVisualState?.actor_roster?.sort_modes)
          ? this.mapVisualState.actor_roster.sort_modes
          : ['alpha', 'initiative'],
        entries: resolvedActorRoster,
      },
      transition,
      _source: 'shell',
    });

    this._syncActiveRoomEntities(normalizedRoomId);
    void this._syncGameplayMapScene?.();
    if (!loadData) {
      return;
    }
    this._loadChatHistory();
    this._loadRoomView({ force: Boolean(forceView), preserveExisting: Boolean(preserveView) });
    this.prefetchConnectedRoomContext();
  }

  /**
   * If the dungeon payload signals an ungenerated room, auto-trigger location
   * generation so the player lands in the correct room after dungeon-switching
   * to a quest destination that hasn't been created yet.
   * @private
   */
  async _triggerPendingRoomGeneration() {
    return this.roomGenerationCoordinator?.triggerPendingRoomGeneration();
  }


  _initApiHandlers() {
    // Tab change → trigger appropriate API load
    this._tabChangedHandler = (e) => this._onTabChanged(e.detail?.tabId ?? '');
    window.addEventListener('dungeoncrawler:game-shell-tab-changed', this._tabChangedHandler);

    // Chat submit → POST to server, emit response lines
    this.bus.on('user:chat-submitted', (data) => this._handleChatSubmit(data));

    this.fetchBridge?.destroy?.();
    this.fetchBridge = new GameShellFetchBridge(this);
    this.fetchBridge.register();

    // Session message submit from ChatPanel non-room view
    this.bus.on('user:session-message-submitted', (d) => this._postSessionViewMessage(d));

    this.bus.on('user:target-pick-requested', (data) => this._beginTargetPickSession(data || {}));

    // Bridge: entity:select-request (from stateManager shim / HexInputHandler) →
    // resolve entity from ECS and emit entity:selected for CharacterPanel etc.
    this.bus.on('entity:select-request', ({ id } = {}) => {
      if (!id) {
        this._setStateValue('selectedEntity', null);
        this.bus.emit('entity:deselected');
        return;
      }
      const entity = this.entityManager?.getEntity(id) ?? null;
      if (entity) {
        this._setStateValue('selectedEntity', entity);
        this.syncLaunchCharacterRuntimeFromEntity(entity);
        this.bus.emit('entity:selected', { entity });
      } else {
        console.warn('[GameShell] entity:select-request — entity not found in ECS:', id);
      }
    });

    this.bus.on('entity:deselected', () => {
      this._setStateValue('selectedEntity', null);
      if (this._targetPickSession && this._targetPickSession.sourceSurface !== 'map-click') {
        this._clearTargetPickSession('selection-cleared');
      }
    });

    // CharacterPanel requests inventory refresh from API
    this.bus.on('character:inventory-refresh-requested', (ctx) => {
      if (ctx) void this.refreshCharacterInventoryFromApi(ctx);
      if (this.activeGameShellTab === 'merchant' && this._encounterHydrationReady) {
        void this._loadMerchantStock(true);
      }
    });
    this.bus.on('character:runtime-state-refresh-requested', (payload = {}) => {
      const context = (payload && typeof payload.context === 'object') ? payload.context : payload;
      const reason = String(payload?.reason || 'character-panel-runtime-refresh').trim() || 'character-panel-runtime-refresh';
      void this.refreshCharacterRuntimeState(context, reason);
    });

    // Character/quest UI requests canonical quest journal refresh.
    this.bus.on('quest:refresh-requested', (ctx) => {
      void this.refreshQuestJournalFromApi(ctx || {});
    });

    this.bus.on('inventory:changed', (ctx) => {
      if (!ctx?.characterId) {
        return;
      }
      this.currentCharacterInventoryContext = {
        ...(this.currentCharacterInventoryContext || {}),
        ...ctx,
      };
    });

    // Compatibility bridge for any non-shell room:changed producer.
    this.bus.on('room:changed', ({ roomId, roomName, room, occupants, _source, transition } = {}) => {
      if (this._targetPickSession) {
        this._clearTargetPickSession('room-changed');
      }
      if (_source === 'shell' || !roomId) {
        return;
      }
      const transitionId = String(transition?.id || '').trim();
      if (transitionId && transitionId === this._lastExternalRoomTransitionId) {
        return;
      }
      if (transitionId) {
        this._lastExternalRoomTransitionId = transitionId;
      }
      this._emitCanonicalRoomChanged({
        roomId,
        roomName,
        room,
        occupants,
        source: String(transition?.source || _source || 'external-event'),
        phase: 'event-relay',
        transitionId: String(transition?.id || '').trim(),
        forceView: false,
        preserveView: false,
      });
    });

    this.bus.on('combat:state-changed', ({ state, statusRaw } = {}) => {
      const raw = String(statusRaw || '').trim().toLowerCase();
      const normalized = String(state || '').trim().toLowerCase();
      const active = ['active', 'in_progress', 'rolling_initiative'].includes(normalized)
        || ['active', 'setup', 'rolling_initiative', 'paused'].includes(raw);
      this._setStateValue('combatActive', active);
      if (!active) {
        if (this._targetPickSession) {
          this._clearTargetPickSession('combat-inactive');
        }
        this._setStateValue('encounterId', null);
        this._setStateValue('serverCombatMode', false);
      }
    });

    this.bus.on('combat:turn-changed', ({ entity } = {}) => {
      if (!this._targetPickSession) {
        return;
      }
      const turnActorRef = this.getEntityInstanceRef(entity);
      const sessionActorRef = String(this._targetPickSession?.actorRef || '').trim();
      if (turnActorRef && sessionActorRef && turnActorRef === sessionActorRef) {
        return;
      }
      this._clearTargetPickSession('turn-changed');
    });

    this.bus.on('game:state-refreshed', ({ phaseSnapshot } = {}) => {
      if (!this._targetPickSession) {
        return;
      }
      const sessionActorRef = String(this._targetPickSession?.actorRef || '').trim();
      const snapshotActorRef = String(
        phaseSnapshot?.actionContract?.actor_id
        || phaseSnapshot?.turn?.entity
        || ''
      ).trim();
      if (!snapshotActorRef || (sessionActorRef && sessionActorRef === snapshotActorRef)) {
        return;
      }
      this._clearTargetPickSession('state-refreshed');
    });

    // Load chat history and room view on startup
    this._loadChatHistory();
    this._loadRoomView();
  }

  /**
   * Handle top-level game-shell tab activation.
   * @param {string} tabId
   * @private
   */
  _onTabChanged(tabId) {
    const prevTab = this.activeGameShellTab;
    this.activeGameShellTab = tabId;
    console.log('[GameShell] _onTabChanged', { tabId, prevTab });
    if (tabId === 'map') this._refreshMapCanvasViewport();
    if (tabId === 'view')      this._loadRoomView({ preserveExisting: this._roomViewHasContent });
    if (tabId === 'merchant' && this._encounterHydrationReady) {
      this._loadMerchantStock();
    }
    else if (tabId === 'merchant') {
      this.panels?.merchant?.setMerchantStatus?.(
        'Waiting for the authoritative encounter state before loading merchant stock.',
        'pending',
      );
    }
    if (tabId !== 'view' && prevTab === 'view') this._clearRoomViewRetry();
    if (tabId === 'chat' && !this._chatHistoryLoaded) this._loadChatHistory();
    if (tabId === 'party' || tabId === 'character') {
      const charId = this.launchCharacter?.id ?? this.launchContext?.character_id ?? null;
      console.log('[GameShell] party tab → sheet-requested', { charId });
      if (charId) {
        this.bus.emit('character:sheet-requested', { characterId: charId });
        const now = Date.now();
        if ((now - this._lastRosterRuntimeRefreshAt) > 1000) {
          this._lastRosterRuntimeRefreshAt = now;
          void this.loadCharacterFromApi(charId);
        }
      }
      const questRefreshContext = typeof this.panels?.character?.buildQuestRefreshContext === 'function'
        ? this.panels.character.buildQuestRefreshContext('game-shell-party-tab-open')
        : {};
      void this.refreshQuestJournalFromApi(questRefreshContext);
    }
    if (tabId === 'settings') {
      if (!this._campaignSettingsLoaded) {
        void this._loadCampaignSettings();
      } else if (this._campaignSettingsPayload) {
        this._renderCampaignSettings(this._campaignSettingsPayload);
      }
    }
  }

  /**
   * Load campaign settings payload for the settings tab.
   */
  async _loadCampaignSettings(force = false) {
    return this.campaignSettingsCoordinator?.loadCampaignSettings(force);
  }

  /**
   * Render settings payload into the settings tab.
   */
  _renderCampaignSettings(payload) {
    this.campaignSettingsCoordinator?.renderCampaignSettings(payload);
  }

  /**
   * Persist user mode preference in campaign settings.
   */
  async _setCampaignMode(mode) {
    return this.campaignSettingsCoordinator?.setCampaignMode(mode);
  }

  _normalizeCampaignAccess(input = {}) {
    if (this.campaignSettingsCoordinator?.normalizeCampaignAccess) {
      return this.campaignSettingsCoordinator.normalizeCampaignAccess(input);
    }
    const access = input && typeof input === 'object' ? input : {};
    const canUseGmMode = access.can_use_gm_mode === true;
    const canUsePlayerMode = access.can_use_player_mode !== false;
    const defaultMode = String(access.default_mode || (canUseGmMode ? 'gm' : 'player')).trim().toLowerCase() === 'gm'
      ? 'gm'
      : 'player';
    let currentMode = String(access.current_mode || defaultMode).trim().toLowerCase() === 'gm'
      ? 'gm'
      : 'player';
    if (currentMode === 'gm' && !canUseGmMode) {
      currentMode = 'player';
    }
    if (currentMode === 'player' && !canUsePlayerMode && canUseGmMode) {
      currentMode = 'gm';
    }
    return {
      campaign_id: Number(access.campaign_id || this.launchContext?.campaign_id || 0) || 0,
      can_use_player_mode: canUsePlayerMode,
      can_use_gm_mode: canUseGmMode,
      default_mode: defaultMode,
      current_mode: currentMode,
      playable_principals: Array.isArray(access.playable_principals) ? access.playable_principals : [],
      gm_principals: Array.isArray(access.gm_principals) ? access.gm_principals : [],
    };
  }

  _applyCampaignModeGates() {
    this.campaignSettingsCoordinator?.applyCampaignModeGates();
  }

  /**
   * Persist campaign member role assignment.
   */
  async _updateCampaignMemberRole(memberUid, role) {
    return this.campaignSettingsCoordinator?.updateCampaignMemberRole(memberUid, role);
  }

  /**
   * Ensure canvas geometry is refreshed when the map panel becomes visible.
   */
  _refreshMapCanvasViewport() {
    const canvas = this.canvas?.app;
    if (!canvas || typeof canvas.resizeToContainer !== 'function') {
      return;
    }

    const applyResize = () => {
      canvas.resizeToContainer();
      if (this._followPlayer) this._focusPlayer();
    };

    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(() => {
        window.requestAnimationFrame(applyResize);
      });
      return;
    }
    applyResize();
  }

  _handleRoomViewRefreshIntent(options = {}, eventName = 'room:view-refresh-intent') {
    this.fetchBridge?.handleRoomViewRefreshIntent(options, eventName);
  }

  /**
   * Load chat history for the active room and emit chat:history-loaded.
   * @private
   */
  async _loadChatHistory() {
    return this.fetchBridge?.loadChatHistory();
  }

  _isPlainObject(value) {
    return _isPlainObject(value);
  }

  _mergeRoomMetadata(visualRoom, apiRoom, roomId) {
    return _mergeRoomMetadata(visualRoom, apiRoom, roomId);
  }

  queueRoomEntryAcknowledgement({ campaignId = null, roomId = '', characterId = null, mapId = '' } = {}) {
    const pending = this._pendingRoomEntryAcknowledgement;
    const normalizedRoomId = String(roomId || '').trim();
    const normalizedCampaignId = Number(campaignId || 0) || 0;
    if (!pending || !normalizedCampaignId || !normalizedRoomId) {
      return;
    }
    if (pending.campaignId !== normalizedCampaignId || pending.roomId !== normalizedRoomId) {
      return;
    }
    if (String(this.activeRoomId || '').trim() !== normalizedRoomId) {
      return;
    }

    const requestKey = [
      pending.transitionId,
      pending.roomId,
      Number(characterId || pending.characterId || 0) || 0,
    ].join(':');
    if (this._completedRoomEntryAcknowledgements.has(requestKey) || this._roomEntryAcknowledgementInflightKey === requestKey) {
      return;
    }

    this._roomEntryAcknowledgementInflightKey = requestKey;
    void this.requestRoomEntryAcknowledgement({
      requestKey,
      campaignId: normalizedCampaignId,
      roomId: normalizedRoomId,
      characterId: Number(characterId || pending.characterId || 0) || null,
      mapId: String(mapId || pending.mapId || '').trim(),
      transitionId: pending.transitionId,
    });
  }

  async requestRoomEntryAcknowledgement({ requestKey = '', campaignId = 0, roomId = '', characterId = null, mapId = '', transitionId = '' } = {}) {
    try {
      const response = await fetch(
        `/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/chat/entry-acknowledgement`,
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
          body: JSON.stringify({
            character_id: characterId,
            map_id: mapId,
            transition_id: transitionId,
          }),
        },
      );
      if (!response.ok) {
        return;
      }
      const result = await response.json().catch(() => ({}));
      if (!result?.success) {
        return;
      }
      if (String(this.activeRoomId || '').trim() !== roomId) {
        return;
      }
      this._completedRoomEntryAcknowledgements.add(requestKey);
      if (!result?.data?.acknowledged) {
        return;
      }
      void this._loadChatHistory();
    } catch (_) {
      // Entry acknowledgement is best-effort and must never block room load.
    } finally {
      if (this._roomEntryAcknowledgementInflightKey === requestKey) {
        this._roomEntryAcknowledgementInflightKey = '';
      }
    }
  }

  /**
   * POST a player chat message and emit the server's response lines.
   * @param {{ message: string, channel: string }} data
   * @private
   */
  async _handleChatSubmit({ message = '', channel = 'room' } = {}) {
    const campaignId = this.launchContext?.campaign_id;
    const roomId     = this.activeRoomId;
    const charId     = this.launchCharacter?.id ?? this.launchContext?.character_id;
    const speaker    = this.launchCharacter?.name ?? 'Player';
    if (!campaignId || !roomId || !message.trim()) return;
    const requestId = `chat-submit-${Date.now()}`;

    this.bus.emit('game:backend-request-start', {
      requestId,
      label: 'Waiting for narrator response...',
      source: 'chat-submit',
    });

    try {
      const resp = await fetch(
        `/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/chat`,
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
          body: JSON.stringify({
            speaker,
            message: message.trim(),
            type: 'player',
            character_id: charId ?? null,
            channel,
            stream: false,
          }),
        },
      );
      if (!resp.ok) {
        this.bus.emit('game:server-unavailable', { message: `Server error (${resp.status})` });
        return;
      }
      const result = await resp.json().catch(() => ({}));
      if (!result?.success) return;

      this.bus.emit('game:server-available');

      // Render the server-authoritative player message (no local fabrication).
      const primary = result.data?.message;
      if (primary?.speaker && primary?.message) {
        this.bus.emit('chat:message-received', {
          line: {
            speaker: primary.speaker,
            message: primary.message,
            type: primary.type ?? 'player',
            channel: primary.channel ?? channel,
          },
          channel: primary.channel ?? channel,
        });
      }

      // Render any additional server-provided lines (GM narration, NPC replies, system)
      (result.data?.messages ?? []).forEach((msg) => {
        if (!msg?.speaker || !msg?.message) return;
        this.bus.emit('chat:message-received', {
          line: {
            speaker: msg.speaker,
            message: msg.message,
            type: msg.type ?? 'npc',
            channel: msg.channel ?? channel,
          },
          channel: msg.channel ?? channel,
        });
      });

      // Relay any quest progress updates — merge into local summary and emit full summary
      const questUpdates = Array.isArray(result.data?.quest_updates) ? result.data.quest_updates : [];
      if (questUpdates.length > 0) {
        await this.applyQuestUpdates(questUpdates);
        const launchCharacterId = this.resolveLaunchCharacterStateId();
        if (launchCharacterId > 0) {
          await this.loadCharacterFromApi(launchCharacterId);
        }
      }

      // Notify ChatPanel the turn is complete
      this.bus.emit('chat:turn-status-changed', { status: 'idle' });

      // Refresh view tab if open (AI may have generated a new scene image)
      this._loadRoomView({ force: true, preserveExisting: true });
    } catch (_) {
      this.bus.emit('game:server-unavailable', { message: 'Server unreachable. Please check your connection.' });
    } finally {
      this.bus.emit('game:backend-request-end', { requestId, source: 'chat-submit' });
    }
  }

  /**
   * Handle session view message post from ChatPanel.
   * Routes to the appropriate API based on active session view.
   * @private
   */
  async _postSessionViewMessage({ characterName, message, characterId } = {}) {
    const campaignId = this.launchContext?.campaign_id;
    if (!campaignId || !message?.trim()) return;
    const speaker = characterName ?? this.launchCharacter?.name ?? 'Player';
    // Optimistic echo
    this.bus.emit('chat:message-received', {
      line: { speaker, message: message.trim(), type: 'player', channel: 'session' },
      channel: 'session',
    });
    // Full implementation deferred to full ChatPanel session-view sprint;
    // for now emit turn-status-changed to unblock the UI
    this.bus.emit('chat:turn-status-changed', { status: 'idle' });
  }

  async fetchSessionViewData(view, options = {}) {
    const chatPanel = this.panels?.chat || null;
    if (!chatPanel || typeof chatPanel.fetchSessionViewData !== 'function') {
      throw new Error('ChatPanel session view data adapter unavailable.');
    }
    return chatPanel.fetchSessionViewData(view, options);
  }

  async fetchRoomChatHistoryForContext(context = {}, options = {}) {
    const chatPanel = this.panels?.chat || null;
    if (chatPanel && typeof chatPanel.fetchRoomChatHistoryForContext === 'function') {
      return chatPanel.fetchRoomChatHistoryForContext(context, options);
    }

    const campaignId = Number(context?.campaignId || 0);
    const roomId = String(context?.roomId || '').trim();
    const characterId = Number(context?.characterId || 0) || null;
    const mapId = String(context?.mapId || '').trim();
    const channelKey = String(options?.channelKey || 'room').trim() || 'room';
    if (!campaignId || !roomId) {
      return null;
    }

    let url = `/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/chat?channel=${encodeURIComponent(channelKey)}`;
    if (mapId) {
      url += `&map_id=${encodeURIComponent(mapId)}`;
    }
    if (characterId) {
      url += `&character_id=${characterId}`;
    }

    const response = await fetch(url, {
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
      credentials: 'same-origin',
    });
    if (response.status === 403) {
      return null;
    }
    if (!response.ok) {
      throw new Error(`HTTP ${response.status}`);
    }
    return response.json();
  }

  async fetchRoomViewPayload(campaignId, roomId, options = {}) {
    const numericCampaignId = Number(campaignId || 0);
    const normalizedRoomId = String(roomId || '').trim();
    if (!numericCampaignId || !normalizedRoomId) {
      return null;
    }

    const response = await fetch(
      `/api/campaign/${encodeURIComponent(numericCampaignId)}/room/${encodeURIComponent(normalizedRoomId)}/view-image`,
      {
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      },
    );
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result?.success || !result?.data) {
      throw new Error(result?.error || result?.message || `Room view unavailable (${response.status})`);
    }
    return result.data;
  }

  /**
   * Fetch room view images and emit room:changed with sceneImageUrl.
   * @private
   */
  async _loadRoomView(options = {}) {
    return this.fetchBridge?.loadRoomView(options);
  }

  _scheduleRoomViewRetry(roomId, viewKey) {
    this.fetchBridge?.scheduleRoomViewRetry(roomId, viewKey);
  }

  _clearRoomViewRetry() {
    this.fetchBridge?.clearRoomViewRetry();
  }

  /**
   * Fetch merchant context metadata for all merchant occupants in the room and
   * emit decoration + merchant-specific refresh events.
   * @private
   */
  async _loadMerchantStock() {
    return this.fetchBridge?.loadMerchantStock();
  }

  async __loadMerchantStockImpl() {
    return this.fetchBridge?.loadMerchantStockImpl();
  }

  /**
   * Create ECS entity manager and systems; wire callbacks → bus events.
   * @private
   */
  _initECS() {
    const bus = this.bus;
    this.entityManager = new EntityManager();

    // RenderSystem: phase 2 will pass PIXI containers once HexCanvas is init'd
    this.renderSystem = new RenderSystem(this.entityManager, null, {
      hex: null,
      object: null,
      ui: null,
    });
    this.entityManager.addSystem(this.renderSystem);

    this.movementSystem = new MovementSystem(this.entityManager);
    this.movementSystem.setMovementGridResolver((q, r) => this._resolveClientMovementCell(q, r));
    this.movementSystem.setSurfaceGraphResolver({
      key: (node) => this._movementSurfaceKey(node),
      cell: (node) => this._movementSurfaceCell(node),
      cost: (node) => this._movementSurfaceCost(node),
      neighbors: (node, end) => this._movementSurfaceNeighbors(node, end),
      heuristic: (node, end) => this.movementSystem.hexDistance(node.q, node.r, end.q, end.r),
    });
    this.entityManager.addSystem(this.movementSystem);

    this.combatSystem = new CombatSystem(this.entityManager);
    this.combatSystem.onAttack((attackData) => {
      bus.emit('combat:attack-performed', attackData);
    });
    this.combatSystem.onDamage((damageData) => {
      bus.emit('combat:damage-dealt', damageData);
    });
    this.entityManager.addSystem(this.combatSystem);

    this.turnManagementSystem = new TurnManagementSystem(this.entityManager);
    this.turnManagementSystem.onTurnChange((entity, turnIndex, totalTurns) => {
      const identity = entity?.getComponent?.('IdentityComponent') || null;
      const combat = entity?.getComponent?.('CombatComponent') || null;
      const actions = entity?.getComponent?.('ActionsComponent') || null;
      const movement = entity?.getComponent?.('MovementComponent') || null;
      const launchPlayer = this.findLaunchPlayerEntity?.() || null;
      bus.emit('combat:turn-changed', {
        entity,
        turnIndex,
        totalTurns,
        name: identity?.name || entity?.name || entity?.actorName || 'Unknown combatant',
        actions,
        movement,
        hasReaction: typeof actions?.hasReactionAvailable === 'function'
          ? actions.hasReactionAvailable()
          : Boolean(actions?.hasReaction),
        team: combat?.team || null,
        isPlayersTurn: Boolean(entity && launchPlayer && entity.id === launchPlayer.id),
      });
    });
    this.turnManagementSystem.onRoundChange?.((roundNumber) => {
      bus.emit('combat:round-changed', { roundNumber });
    });
    this.turnManagementSystem.onCombatStateChange?.((state) => {
      bus.emit('combat:state-changed', {
        state,
        statusRaw: this.turnManagementSystem.getEncounterStatus?.() || null,
        roundNumber: this.turnManagementSystem.currentRound || 0,
        turnIndex: this.turnManagementSystem.currentTurnIndex,
        totalTurns: Array.isArray(this.turnManagementSystem.initiativeOrder) ? this.turnManagementSystem.initiativeOrder.length : 0,
      });
    });
    this.turnManagementSystem.onOrderChange?.((order = []) => {
      bus.emit('combat:order-changed', { order });
    });
    this.entityManager.addSystem(this.turnManagementSystem);
  }

  /**
   * Hydrate ECS entities for the active room so the V2 canvas can render
   * authored room artifacts and occupants on the map tab.
   * @param {string|null} roomId
   * @private
   */
  _syncActiveRoomEntities(roomId = null) {
    if (!this.entityManager || !this.bus) {
      return;
    }
    if (this._actorMovesPending?.size > 0) {
      return;
    }

    const activeRoomId = String(roomId || this.activeRoomId || '').trim();
    if (!activeRoomId) {
      this.entityManager.clear();
      this.bus.emit('room:entities-changed', { roomId: null, entities: [] });
      return;
    }
    if (Number(this.mapVisualState?.map_meta?.h3_scope?.display_resolution || 14) === 9) {
      this.entityManager.clear();
      this.bus.emit('room:entities-changed', { roomId: activeRoomId, entities: [] });
      return;
    }

    const blueprints = _buildRenderableEntityBlueprints(
      this.dungeonData,
      activeRoomId,
      this.launchCharacter,
      this.mapVisualState,
    );
    _preloadSpriteUrls(
      this.spriteService,
      blueprints,
      this.getPresentationObjectDefinitions(),
      this.launchCharacter,
    );

    this.entityManager.clear();

    blueprints.forEach((blueprint) => {
      const entity = this.entityManager.createEntity();
      entity.instanceId = blueprint.instanceId || null;
      entity.placement = {
        room_id: blueprint.roomId,
        hex: { q: blueprint.q, r: blueprint.r },
      };
      if (blueprint.h3Index) {
        entity.placement.h3Index = String(blueprint.h3Index).trim().toLowerCase();
        entity.placement.h3_index_res14 = entity.placement.h3Index;
      }
      entity.placement.level_id = Number(this.mapVisualState?.map_meta?.h3_scope?.level_id ?? 0);
      entity.dcEntityRef = blueprint.entityRef || blueprint.instanceId || blueprint.contentId || null;
      entity.dcContentId = blueprint.contentId || null;
      entity.dcCharacterId = blueprint.characterId || null;
      entity.dcStatePayload = blueprint.state || null;
      entity.dcEntityPayload = blueprint.source || null;
      entity.state = blueprint.state || null;
      // Carried directly on the entity (not a formal ECS component) so the
      // map token renderer can show the unconscious/dead badge and hover
      // condition list without needing a dedicated component + system for
      // what is purely presentational, read-only combat metadata.
      entity.dcIsDefeated = Boolean(blueprint.isDefeated);
      entity.dcConditions = Array.isArray(blueprint.conditions) ? blueprint.conditions : [];

      const position = new PositionComponent(blueprint.q, blueprint.r);
      position.roomId = blueprint.roomId;
      entity.addComponent('PositionComponent', position);
      entity.addComponent(
        'IdentityComponent',
        new IdentityComponent(blueprint.name, blueprint.entityType, blueprint.description || ''),
      );

      const render = new RenderComponent(blueprint.render.spriteKey || null);
      render.scale = Number.isFinite(blueprint.render.scale) ? blueprint.render.scale : 1;
      render.orientation = blueprint.render.orientation || 'n';
      render.objectCategory = blueprint.render.objectCategory || null;
      render.objectColor = blueprint.render.objectColor || null;
      render.visible = blueprint.hidden !== true;
      entity.addComponent('RenderComponent', render);

      const stats = new StatsComponent({
        maxHp: blueprint.stats.maxHp,
        currentHp: blueprint.stats.currentHp,
        ac: blueprint.stats.ac,
        perception: blueprint.stats.perception,
        speed: blueprint.stats.speed,
      });
      entity.addComponent('StatsComponent', stats);

      if (blueprint.combatCapable) {
        entity.addComponent('MovementComponent', new MovementComponent(blueprint.stats.speed));
        entity.addComponent('ActionsComponent', new ActionsComponent(blueprint.actionsPerTurn));
        const combatComponent = new CombatComponent({
          team: blueprint.team,
          initiativeBonus: blueprint.initiativeBonus,
          attackBonus: blueprint.attackBonus,
        });
        combatComponent.isDefeated = Boolean(blueprint.isDefeated);
        entity.addComponent('CombatComponent', combatComponent);
      }
    });

    this.entityManager.invalidateQueryCache();
    this.bus.emit('entity:deselected');
    this.bus.emit('room:entities-changed', {
      roomId: activeRoomId,
      entities: this.entityManager.getEntitiesWith('PositionComponent', 'RenderComponent'),
    });

    const objectDefinitions = this.getPresentationObjectDefinitions();
    const spriteDungeonData = {
      ...(this.dungeonData && typeof this.dungeonData === 'object' ? this.dungeonData : {}),
      object_definitions: objectDefinitions,
    };
    const campaignId = this.resolveCampaignId();
    void this.spriteService?.resolveAndApply?.(
      this.entityManager,
      this.renderSystem,
      spriteDungeonData,
      activeRoomId,
      campaignId,
    ).finally(() => {
      this.bus?.emit('room:entities-changed', {
        roomId: activeRoomId,
        entities: this.entityManager?.getEntitiesWith?.('PositionComponent', 'RenderComponent') || [],
      });
    });
  }

  /**
   * Create canvas modules and wire them to the bus.
   * Phase 2 fills HexCanvas with real PIXI rendering; stubs safe for now.
   * @private
   */
  _initCanvas() {
    const canvasContainer = this.container.querySelector('[data-hexmap-canvas]') ?? this.container;
    const hexCanvas = new HexCanvas(canvasContainer, this.bus, {
      ...DEFAULT_CANVAS_CONFIG,
      interactivePassiveScope: true,
      stagePanEnabled: false,
      wheelZoomHandler: ({ point, deltaY }) => {
        const interaction = this.mapController?.getInteraction?.();
        if (!interaction) return false;
        try {
          return interaction.handleWheel(point, deltaY).changed === true;
        }
        catch (error) {
          console.warn('[GameShell] centralized map zoom failed', error);
          return false;
        }
      },
    });
    hexCanvas.init();

    // Update RenderSystem with real PIXI containers now that canvas is initialized
    if (this.renderSystem && hexCanvas.objectContainer) {
      this.renderSystem.containers = {
        hex: hexCanvas.hexContainer,
        object: hexCanvas.objectContainer,
        ui: hexCanvas.uiContainer,
      };
    }

    const resolveRenderedEntityPosition = (entity, fallbackPosition) => {
      const h3 = String(this.getEntityH3?.(entity) || '').trim().toLowerCase();
      const rendered = h3 ? hexCanvas.findHexByH3?.(h3) : null;
      const q = Number(rendered?.hexData?.q);
      const r = Number(rendered?.hexData?.r);
      return Number.isSafeInteger(q) && Number.isSafeInteger(r)
        ? { q, r }
        : fallbackPosition;
    };
    const resolveRenderedTokenPosition = (entity, fallbackPosition) => {
      const h3 = String(this.getEntityH3?.(entity) || '').trim().toLowerCase();
      const renderedPosition = resolveRenderedEntityPosition(entity, null);
      const viewedLevel = Number(
        this._viewedLevelId
        ?? this.mapVisualState?.map_meta?.h3_scope?.viewed_level_id
        ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
      );
      return _resolveEntityPositionForViewedLevel(
        entity,
        fallbackPosition,
        renderedPosition,
        h3,
        viewedLevel,
        this.mapVisualState?.map_meta?.h3_scope?.level_id,
        this._resolveSharedVerticalH14s(),
      );
    };
    const resolveLosActorPosition = (entity, fallbackPosition) => {
      const entityLevel = Number(
        entity?.placement?.level_id
        ?? entity?.dcStatePayload?.placement?.level_id
        ?? entity?.dcEntityPayload?.placement?.level_id
        ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
      );
      const viewedLevel = Number(
        this._viewedLevelId
        ?? this.mapVisualState?.map_meta?.h3_scope?.viewed_level_id
        ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
      );
      const renderedPosition = resolveRenderedEntityPosition(entity, null);
      if (!renderedPosition) return null;
      if (entityLevel === viewedLevel) {
        return { ...renderedPosition, actorLevelOnView: true };
      }
      const h3 = String(this.getEntityH3?.(entity) || '').trim().toLowerCase();
      return this._resolveSharedVerticalH14s().has(h3)
        ? { ...renderedPosition, actorLevelOnView: false }
        : null;
    };

    const tokens = new HexTokenRenderer(hexCanvas, this.bus, {
      isActor: (entity) => this.isActorEntity(entity) || this.isFollowerLikeEntity(entity),
      canDragEntity: (entity) => this.canDragEntityOnMap(entity),
      resolveEntityPosition: resolveRenderedTokenPosition,
      onDragStart: (entity) => {
        this.selectEntity(entity, { suppressCoordinatorResync: true });
        this.showMovementHighlightBandsForEntity(entity);
      },
      onDragEnd: () => this.clearMovementHighlightBands(),
      onTokenSelected: (entity) => {
        if (this._targetPickSession) {
          const pos = entity?.getComponent?.('PositionComponent') || null;
          const q = Number(pos?.q);
          const r = Number(pos?.r);
          if (Number.isFinite(q) && Number.isFinite(r)) {
            const consumed = this._handleTargetPickHexClick(Number(q), Number(r), [entity]);
            if (consumed) {
              return;
            }
          }
        }
        this.selectEntity(entity, {
          suppressCoordinatorResync: Boolean(this._targetPickSession),
        });
      },
      onDropEntity: (payload) => this.handleMapActorDrop(payload),
    });
    tokens.init();

    const fog = new HexFogOfWar(
      hexCanvas,
      this.bus,
      (fromQ, fromR, toQ, toR) => this.hasLineOfSight(fromQ, fromR, toQ, toR),
      () => this.findLaunchPlayerEntity(),
      (entity) => {
        const area = this.launchCharacter?.perception_area
          || entity?.dcStatePayload?.perception_area
          || entity?.perception_area
          || null;
        return area && typeof area === 'object' ? area : null;
      },
      (entity) => {
        const area = this.launchCharacter?.perception_area
          || entity?.dcStatePayload?.perception_area
          || entity?.perception_area
          || null;
        return area && typeof area === 'object' ? area : null;
      },
      resolveLosActorPosition,
    );
    fog.init();

    const input = new HexInputHandler(
      hexCanvas,
      this.bus,
      (q, r) => tokens.getEntitiesAtHex(q, r),
    );
    input.init();

    this.canvas = { app: hexCanvas, tokens, fog, input };
  }

  /**
   * Build a stable dedupe key for the gameplay map scene sync.
   * @private
   */
  _buildGameplayMapSyncKey(visualState, hexSize, campaignId) {
    const mapMeta = _isPlainObject(visualState?.map_meta) ? visualState.map_meta : {};
    const topology = _isPlainObject(visualState?.topology) ? visualState.topology : {};
    const districtId = String(mapMeta.district_id ?? '').trim();
    const objectRefs = new Set();
    const objectCategories = ['item', 'obstacle', 'trap', 'hazard', 'actor'];
    const appendHexObjects = (hexes) => {
      if (!Array.isArray(hexes)) return;
      hexes.forEach((hex) => {
        const objects = Array.isArray(hex?.objects) ? hex.objects : [];
        objects.forEach((object) => {
          if (!_isPlainObject(object)) return;
          const objectId = String(object.object_id ?? object.object_instance_id ?? '').trim();
          if (objectId === '') return;
          const category = String(object.category ?? 'item').trim().toLowerCase();
          const targetType = objectCategories.includes(category) ? category : 'item';
          let reference = String(object.object_ref ?? '').trim();
          if (reference === '') {
            reference = `${targetType}:${objectId}`;
          }
          else if (!reference.includes(':')) {
            reference = `${targetType}:${reference}`;
          }
          objectRefs.add(reference);
        });
      });
    };

    let topologyKey;
    if (districtId !== '') {
      const rawHexes = topology.hexes ?? (topology.district?.hexes) ?? [];
      const hexes = Array.isArray(rawHexes) ? rawHexes : [];
      appendHexObjects(hexes);
      topologyKey = {
        district_hexes: hexes.map((hex) => [
          String(hex?.h3_index_res14 ?? hex?.h3_index ?? hex?.hex_id ?? '').trim().toLowerCase(),
          String(hex?.terrain_type ?? '').trim().toLowerCase(),
        ]),
      };
    }
    else {
      const rawRooms = topology.rooms;
      const roomEntries = [];
      if (Array.isArray(rawRooms)) {
        rawRooms.forEach((room, index) => {
          if (!_isPlainObject(room)) return;
          roomEntries.push([String(room.room_id ?? index), room]);
        });
      }
      else if (_isPlainObject(rawRooms)) {
        Object.entries(rawRooms).forEach(([roomKey, room]) => {
          if (!_isPlainObject(room)) return;
          roomEntries.push([String(room.room_id ?? roomKey), room]);
        });
      }
      topologyKey = {
        rooms: roomEntries.map(([roomKey, room]) => {
          const hexes = Array.isArray(room.hexes) ? room.hexes : [];
          appendHexObjects(hexes);
          return {
            room_id: roomKey,
            source_map: room.source_map ?? null,
            hexes: hexes.map((hex) => [
              hex?.q ?? null,
              hex?.r ?? null,
              String(hex?.terrain_type ?? '').trim().toLowerCase(),
            ]),
          };
        }),
      };
    }

    return JSON.stringify({
      campaignId,
      hexSize,
      mapMeta: {
        campaign_id: mapMeta.campaign_id ?? null,
        dungeon_level_id: mapMeta.dungeon_level_id ?? null,
        map_id: mapMeta.map_id ?? null,
        active_room_id: mapMeta.active_room_id ?? null,
        district_id: districtId,
      },
      topology: topologyKey,
      object_refs: Array.from(objectRefs).sort(),
      h3_scope: (() => {
        const scope = _isPlainObject(mapMeta.h3_scope) ? mapMeta.h3_scope : null;
        if (!scope) return null;
        const status = classifyH3Scope([scope]);
        return {
          status: status.status,
          h3_chunk_res11: scope.h3_chunk_res11 ?? null,
          version: status.version ?? null,
          loading: status.status === 'loading' ? [status.job ?? null, status.source ?? null] : null,
        };
      })(),
    });
  }

  /**
   * Synchronize the gameplay map scene and terrain textures through shared
   * map services. Never throws; failed syncs leave the existing canvas intact.
   * @private
   */
  async _syncGameplayMapScene() {
    if (this._canonicalScopeReady !== true
      && this.mapVisualState?.map_meta?.h3_scope) {
      return;
    }
    try {
      const hexCanvas = this.canvas?.app;
      if (!hexCanvas || typeof hexCanvas.setTerrainTextures !== 'function') {
        return;
      }
      const visualState = this.mapVisualState;
      if (!_isPlainObject(visualState)) {
        return;
      }
      this._reportH3ScopeDelivery?.(visualState);
      const mapMeta = _isPlainObject(visualState.map_meta) ? visualState.map_meta : {};
      const topology = _isPlainObject(visualState.topology) ? visualState.topology : {};
      const districtId = String(mapMeta.district_id ?? '').trim();
      const rawRooms = topology.rooms;
      const hasRooms = Array.isArray(rawRooms)
        ? rawRooms.length > 0
        : (_isPlainObject(rawRooms) && Object.keys(rawRooms).length > 0);
      if (districtId === '' && !hasRooms) {
        return;
      }

      const configHexSize = Number(hexCanvas?.config?.hexSize);
      const hexSize = Number.isFinite(configHexSize) && configHexSize >= 0.01
        ? configHexSize
        : GAMEPLAY_DEFAULT_HEX_SIZE;
      const rawCampaign = Number(
        this.resolveCampaignId?.()
        ?? this.launchContext?.campaign_id
        ?? visualState?.map_meta?.campaign_id
        ?? 0
      );
      const campaignId = Number.isFinite(rawCampaign) && rawCampaign >= 0
        ? Math.trunc(rawCampaign)
        : 0;
      const syncKey = this._buildGameplayMapSyncKey(visualState, hexSize, campaignId);
      if (syncKey === this._lastGameplayMapSyncKey) {
        return;
      }

      const serial = (this._gameplayMapSyncSerial || 0) + 1;
      this._gameplayMapSyncSerial = serial;
      this._lastGameplayMapSyncKey = syncKey;

      const previous = this.mapController;
      // Stage the new scene without touching the live HexCanvas; the previous
      // controller keeps rendering the current scope until the swap commits.
      let stagedScene = null;
      let stagedViewport = null;
      let stagedCommitted = false;
      let stagedPatches = [];
      const stagedCanvas = {
        get app() {
          return hexCanvas.app;
        },
        get config() {
          return hexCanvas.config;
        },
        get container() {
          return hexCanvas.container;
        },
        init(...args) {
          return typeof hexCanvas.init === 'function' ? hexCanvas.init(...args) : undefined;
        },
        setScene(payload) {
          if (stagedCommitted) {
            hexCanvas.setScene?.(payload);
            return;
          }
          stagedScene = {
            scene: payload?.scene ?? null,
            renderer: payload?.renderer ?? null,
          };
          stagedPatches = [];
        },
        setViewport(camera, size) {
          if (stagedCommitted) {
            hexCanvas.setViewport?.(camera, size);
            return;
          }
          stagedViewport = { camera, size };
        },
        applyPatch(patch, scene) {
          if (stagedCommitted) {
            hexCanvas.applyPatch?.(patch, scene);
            return;
          }
          stagedPatches.push({ patch, scene });
        },
        // The shared HexCanvas is owned by GameShell, not by a controller.
        destroy() {},
        commitSceneSwap() {
          if (stagedCommitted) return;
          stagedCommitted = true;
          if (stagedScene) {
            hexCanvas.setScene?.(stagedScene);
          }
          if (stagedViewport) {
            hexCanvas.setViewport?.(stagedViewport.camera, stagedViewport.size);
          }
          const pending = stagedPatches;
          stagedPatches = [];
          pending.forEach(({ patch, scene }) => hexCanvas.applyPatch?.(patch, scene));
        },
      };

      const host = this.container?.querySelector?.('[data-hexmap-canvas]')
        ?? this.container
        ?? hexCanvas.container
        ?? null;
      if (!host) {
        console.warn('[GameShell] map scene initialization failed: canvas host unavailable');
        if (serial === this._gameplayMapSyncSerial && this._lastGameplayMapSyncKey === syncKey) {
          this._lastGameplayMapSyncKey = '';
        }
        return;
      }

      let controller = null;
      try {
        if (!this._mapAssetClient) {
          this._mapAssetClient = new MapAssetClient();
        }
        const mountSettings = {
          visualState,
          hexSize,
          revision: 1,
          campaignId,
        };
        const viewportWidth = Number(host?.clientWidth);
        const viewportHeight = Number(host?.clientHeight);
        if (Number.isFinite(viewportWidth) && viewportWidth > 0) {
          mountSettings.viewportWidth = viewportWidth;
        }
        if (Number.isFinite(viewportHeight) && viewportHeight > 0) {
          mountSettings.viewportHeight = viewportHeight;
        }
        const adapter = new GameplaySurfaceAdapter();
        controller = new MapController(adapter, {
          assetClient: this._mapAssetClient,
          canvasBus: this.bus,
          canvasFactory: () => stagedCanvas,
          rendererPayload: { mapVisualState: visualState },
          resolveAssetContext: (scene) => (
            scene?.coordinateSystem?.domain === 'h3' ? 'district' : 'room'
          ),
          resolveSourceMap: (scene) => {
            const layer = typeof scene?.getLayer === 'function'
              ? scene.getLayer('source_art')
              : (Array.isArray(scene?.layers)
                ? scene.layers.find((candidate) => candidate?.id === 'source_art')
                : null);
            const assetKey = layer?.asset_key;
            return typeof assetKey === 'string' && assetKey.length > 0 ? assetKey : null;
          },
        });
        await controller.init(host, mountSettings);
      }
      catch (error) {
        console.warn('[GameShell] map scene initialization failed', error);
        if (controller) {
          try {
            await controller.dispose();
          }
          catch (disposeError) {
            console.warn('[GameShell] failed map controller dispose failed', disposeError);
          }
        }
        if (serial === this._gameplayMapSyncSerial && this._lastGameplayMapSyncKey === syncKey) {
          this._lastGameplayMapSyncKey = '';
        }
        return;
      }
      if (serial !== this._gameplayMapSyncSerial) {
        try {
          await controller.dispose();
        }
        catch (error) {
          console.warn('[GameShell] stale map controller dispose failed', error);
        }
        return;
      }
      try {
        const previousScope = hexCanvas.currentMapVisualState?.map_meta?.h3_scope || {};
        const previousR10 = String(previousScope.h3_r10 || previousScope.district_r10 || '');
        const previousChunk = String(previousScope.h3_chunk_res11 || '');
        const nextScope = visualState?.map_meta?.h3_scope || {};
        const nextR10 = String(nextScope.h3_r10 || nextScope.district_r10 || '');
        const nextChunk = String(nextScope.h3_chunk_res11 || '');
        stagedCanvas.commitSceneSwap();
        if (previousR10 !== nextR10 || previousChunk !== nextChunk) {
          this.bus?.emit?.('map:h3-stage-event', {
            type: 'scope-swap',
            fromR10: previousR10,
            toR10: nextR10,
            fromChunk: previousChunk,
            toChunk: nextChunk,
            districtR10s: Array.isArray(nextScope.district_r10s) ? nextScope.district_r10s : null,
          });
        }
      }
      catch (error) {
        console.warn('[GameShell] map scene swap failed', error);
        try {
          await controller.dispose();
        }
        catch (disposeError) {
          console.warn('[GameShell] failed map controller dispose failed', disposeError);
        }
        if (serial === this._gameplayMapSyncSerial && this._lastGameplayMapSyncKey === syncKey) {
          this._lastGameplayMapSyncKey = '';
        }
        return;
      }
      this.mapController = controller;
      if (previous && previous !== controller) {
        try {
          await previous.dispose();
        }
        catch (error) {
          console.warn('[GameShell] map controller dispose failed', error);
        }
      }
      if (this._followPlayer) {
        this._focusPlayer(this._pendingFocusH3 || '');
        this._pendingFocusH3 = '';
      }

      try {
        await controller.refreshAssets();
      }
      catch (error) {
        console.warn('[GameShell] map asset refresh failed', error);
      }
      if (serial !== this._gameplayMapSyncSerial || this.mapController !== controller) {
        return;
      }
      try {
        await controller.applyTerrainTextures(hexCanvas);
      }
      catch (error) {
        console.warn('[GameShell] terrain texture update failed', error);
      }
    }
    catch (error) {
      console.warn('[GameShell] map scene sync failed', error);
    }
  }

  _focusPlayer(actorH3Override = '') {
    const canvas = this.canvas?.app;
    if (!canvas?.app?.screen || this._nativeScopeRefreshPending) return false;

    let hex;
    let position;
    const scope = this.mapVisualState?.map_meta?.h3_scope;
    if (scope && Number(scope.display_resolution || 14) === 9) {
      const room = this.mapVisualState?.topology?.rooms?.[this.resolveActiveRoomId()];
      const actorCell = room?.hexes?.find((cell) => cell.hex_id === scope.h3_index_res14);
      if (!actorCell?.h3_index_res9) return false;
      hex = canvas.hexContainer?.children.find((child) =>
        child.roomHexData?.h3_index_res9 === actorCell.h3_index_res9);
    } else {
      const player = this.findLaunchPlayerEntity();
      const actorPosition = player?.getComponent?.('PositionComponent');
      if (!actorPosition || !Number.isInteger(actorPosition.q) || !Number.isInteger(actorPosition.r)) return false;
      const visualPosition = this._actorMovesPending?.size > 0
        ? this.canvas?.tokens?.getRenderedPosition?.(player)
        : null;
      if (visualPosition && Number.isFinite(visualPosition.x) && Number.isFinite(visualPosition.y)) {
        position = visualPosition;
      }
      const actorH3 = String(
        actorH3Override
        || this.getEntityH3?.(player)
        || ''
      ).trim().toLowerCase();
      if (this._actorMovesPending?.size === 0) {
        console.info('[GameShell] movement focus trace', {
          playerId: player?.id || null,
          playerRef: this.getEntityInstanceRef(player),
          launchCharacterId: this.resolveLaunchCharacterStateId(),
          actorH3,
          actorH3Override: String(actorH3Override || '').trim().toLowerCase() || null,
          viewedLevelId: this._viewedLevelId,
          actorLevelId: Number(
            player?.placement?.level_id
            ?? player?.dcStatePayload?.placement?.level_id
            ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
          ),
        });
      }
      if (!position) {
        hex = actorH3 ? canvas.findHexByH3?.(actorH3) : null;
        if (!hex && canvas.currentMapVisualState?.map_meta?.h3_scope?.full_district === true) {
          return false;
        }
        position = hex ? null : this.canvas?.tokens?.getRenderedPosition(player);
        hex = hex || canvas.findHexByCoords(actorPosition.q, actorPosition.r);
      }
    }
    if (!position && !hex) return false;
    position = position || { x: hex.x, y: hex.y };
    const scale = canvas.getWorldScale();
    const viewport = this.mapController?.getViewport?.();
    if (viewport) {
      const camera = viewport.getCamera();
      viewport.applyCamera({
        ...camera,
        center: { x: position.x, y: position.y },
        focus: null,
        fit_mode: 'manual',
      });
      return true;
    }
    canvas.setWorldPosition(
      canvas.app.screen.width / 2 - position.x * scale,
      canvas.app.screen.height / 2 - position.y * scale,
    );
    return true;
  }

  _bindCanvasResizeObserver() {
    const wrapper = this.canvas?.app?.container;
    if (!wrapper || this._canvasResizeObserver) return;
    let frame = 0;
    this._canvasResizeObserver = new ResizeObserver(() => {
      if (frame) return;
      frame = window.requestAnimationFrame(() => {
        frame = 0;
        this.canvas.app.resizeToContainer();
        if (this._followPlayer) this._focusPlayer();
      });
    });
    this._canvasResizeObserver.observe(wrapper);
  }

  _bindRightDragPan() {
    const canvas = this.canvas?.app;
    const view = canvas?.app?.view;
    if (!view) return;
    let drag = null;
    const onDown = (event) => {
      if (event.button !== 2 || drag) return;
      const rect = view.getBoundingClientRect();
      const x = (event.clientX - rect.left) * canvas.app.screen.width / rect.width;
      const y = (event.clientY - rect.top) * canvas.app.screen.height / rect.height;
      const coords = canvas.globalToAxial(x, y);
      drag = {
        pointerId: event.pointerId,
        startX: event.clientX,
        startY: event.clientY,
        lastX: event.clientX,
        lastY: event.clientY,
        moved: false,
        hex: coords ? canvas.findHexByCoords(coords.q, coords.r) : null,
        clientX: event.clientX,
        clientY: event.clientY,
      };
      event.preventDefault();
      event.stopImmediatePropagation();
      view.setPointerCapture(event.pointerId);
    };
    const onMove = (event) => {
      if (!drag || event.pointerId !== drag.pointerId) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      if (!drag.moved && Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY) >= 5) {
        drag.moved = true;
        this.bus.emit('canvas:pan-started');
      }
      if (drag.moved) {
        const rect = view.getBoundingClientRect();
        const deltaX = (event.clientX - drag.lastX) * canvas.app.screen.width / rect.width;
        const deltaY = (event.clientY - drag.lastY) * canvas.app.screen.height / rect.height;
        const interaction = this.mapController?.getInteraction?.();
        if (interaction) {
          interaction.panBy(deltaX, deltaY);
        }
        else {
          canvas.panBy(deltaX, deltaY);
        }
        drag.lastX = event.clientX;
        drag.lastY = event.clientY;
      }
    };
    const finish = (event) => {
      if (!drag || event.pointerId !== drag.pointerId) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      const completed = drag;
      drag = null;
      if (view.hasPointerCapture(event.pointerId)) view.releasePointerCapture(event.pointerId);
      if (event.type === 'pointerup' && !completed.moved && this.isLiveCombatEncounterActive()
        && canvas.currentDisplayResolution !== 9 && completed.hex?.hexData) {
        this.bus.emit('canvas:hex-clicked', {
          ...completed.hex.hexData,
          roomHex: completed.hex.roomHexData,
          button: 2,
          clientX: completed.clientX,
          clientY: completed.clientY,
        });
      }
    };
    const cancel = () => { drag = null; };
    view.addEventListener('pointerdown', onDown, true);
    window.addEventListener('pointermove', onMove, true);
    window.addEventListener('pointerup', finish, true);
    window.addEventListener('pointercancel', finish, true);
    view.addEventListener('lostpointercapture', cancel);
    window.addEventListener('blur', cancel);
    this._domUnsubs.push(() => {
      view.removeEventListener('pointerdown', onDown, true);
      window.removeEventListener('pointermove', onMove, true);
      window.removeEventListener('pointerup', finish, true);
      window.removeEventListener('pointercancel', finish, true);
      view.removeEventListener('lostpointercapture', cancel);
      window.removeEventListener('blur', cancel);
    });
  }

  _promptMissingDistrictFromScope(normalized = null, districtRows = null) {
    const rows = Array.isArray(districtRows)
      ? districtRows
      : (Array.isArray(normalized?.districtStates) ? normalized.districtStates : []);
    const missingRow = rows.find((entry) => {
      const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
      return String(entry?.status || '').trim().toLowerCase() === 'missing'
        && (entry?.generation_required === true || raw?.generation_required === true);
    }) || null;
    if (!missingRow && String(normalized?.status || '').trim().toLowerCase() !== 'missing') return;
    const missingRaw = missingRow?.raw && typeof missingRow.raw === 'object'
      ? missingRow.raw
      : (missingRow || normalized?.district || normalized);
    const actorId = normalized?.actorId
      || this.launchCharacter?.instanceId
      || this.launchCharacter?.instance_id
      || null;
    const targetH3 = String(
      missingRow?.targetH3
      || missingRaw?.targetH3
      || missingRaw?.target_h3
      || missingRaw?.h3_index_res14
      || normalized?.targetH3
      || ''
    ).trim() || null;
    this._promptUndefinedDistrict?.({
      ...(normalized || {}),
      auto: true,
      status: 'missing',
      district: {
        ...missingRaw,
        generation_required: missingRaw?.generation_required ?? missingRow?.generation_required,
        generation_available: missingRaw?.generation_available ?? missingRow?.generation_available,
        provisional_cost: missingRaw?.provisional_cost ?? missingRow?.provisional_cost,
      },
      actorId,
      targetH3,
    });
  }

  _resolveMapActorId(normalized = null) {
    return String(
      normalized?.actorId
      || this.launchCharacter?.instanceId
      || this.launchCharacter?.instance_id
      || this._h3ScopeStatus?.actorId
      || ''
    ).trim() || null;
  }

  _districtDirectionLabel(entry = null) {
    const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
    if (!raw || typeof raw !== 'object') return '';
    const vertical = raw.vertical === true
      || raw.is_vertical === true
      || raw.vertical === 'vertical';
    if (vertical) {
      const explicit = String(raw.direction || raw.vertical_direction || '').trim().toLowerCase();
      if (['up', 'above'].includes(explicit)) return 'Above';
      if (['down', 'below'].includes(explicit)) return 'Below';
      const targetLevel = Number(raw.level_id);
      const currentLevel = Number(
        this.mapVisualState?.map_meta?.h3_scope?.level_id
        ?? this.launchContext?.position_level_id
        ?? 0,
      );
      if (Number.isFinite(targetLevel) && Number.isFinite(currentLevel)
        && targetLevel !== currentLevel) {
        return targetLevel > currentLevel ? 'Above' : 'Below';
      }
    }

    const qValue = entry?.q ?? raw.q;
    const rValue = entry?.r ?? raw.r;
    const q = Number(qValue);
    const r = Number(rValue);
    if (!Number.isFinite(q) || !Number.isFinite(r) || (q === 0 && r === 0)) {
      return '';
    }
    const angle = Math.atan2(
      (Math.sqrt(3) / 2) * (q + 2 * r),
      1.5 * q,
    ) * (180 / Math.PI);
    if (angle >= -60 && angle < 0) return 'NE';
    if (angle >= 0 && angle < 60) return 'SE';
    if (angle >= 60 && angle < 120) return 'S';
    if (angle >= 120 || angle < -150) return 'SW';
    if (angle >= -150 && angle < -120) return 'NW';
    return 'N';
  }

  _districtDisplayLabel(entry = null, direction = '') {
    const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
    const candidates = [
      raw?.name,
      raw?.district_name,
      entry?.name,
      entry?.district_name,
    ];
    for (const value of candidates) {
      const label = String(value || '').trim();
      if (label && !/^unknown(?: district)?$/i.test(label)) {
        return label;
      }
    }
    return `${direction || 'Pending'} district`;
  }

  _closestUngeneratedDistrict() {
    const rows = Array.isArray(this._h3DistrictStates) ? this._h3DistrictStates : [];
    let best = null;
    let bestDistance = Infinity;
    rows.forEach((entry) => {
      if (!entry || typeof entry !== 'object') return;
      const raw = entry.raw && typeof entry.raw === 'object' ? entry.raw : entry;
      const status = String(entry.status || '').trim().toLowerCase();
      const missingGeneration = status === 'missing'
        && (entry.generation_required === true || raw.generation_required === true)
        && entry.generation_available !== false
        && raw.generation_available !== false;
      const retryableFailure = status === 'failed'
        && (entry.retryable === true || raw.retryable === true)
        && String(entry.generation_path || raw.generation_path || '').trim().toLowerCase() === 'forest_level0';
      if (!missingGeneration && !retryableFailure) return;
      const targetH3 = String(
        entry.targetH3
        || raw.targetH3
        || raw.target_h3
        || raw.h3_index_res14
        || ''
      ).trim();
      if (!/^[0-9a-f]{15}$/i.test(targetH3)) return;
      const qValue = entry.q ?? raw.q;
      const rValue = entry.r ?? raw.r;
      const q = qValue === null || qValue === undefined || qValue === '' ? NaN : Number(qValue);
      const r = rValue === null || rValue === undefined || rValue === '' ? NaN : Number(rValue);
      const distance = Number.isFinite(q) && Number.isFinite(r)
        ? (Math.abs(q) + Math.abs(r) + Math.abs(q + r)) / 2
        : Infinity;
      if (best === null || distance < bestDistance) {
        best = { ...entry, raw, targetH3, q, r, distance };
        bestDistance = distance;
      }
    });
    return best;
  }

  _syncGenerateDistrictsButton() {
    if (typeof document === 'undefined') return;
    this._syncSharedH14LevelButton?.();
    const button = document.getElementById('generate-districts');
    if (!button) return;
    const actorId = this._resolveMapActorId?.();
    const candidate = this._closestUngeneratedDistrict?.();
    const busy = this._districtGenerationPending === true;
    const direction = String(this._districtGenerationDirection || '').trim()
      || this._districtDirectionLabel?.(candidate)
      || 'pending direction';
    const candidateLabel = direction === 'pending direction'
      ? 'district pending location'
      : this._districtDisplayLabel?.(candidate, direction) || `${direction} district`;
    button.hidden = !candidate && !busy;
    button.disabled = busy || !actorId || !candidate;
    button.setAttribute?.('aria-busy', busy ? 'true' : 'false');
    if (busy) {
      button.textContent = `Generating ${direction}…`;
      button.title = `Queuing district generation toward ${direction}.`;
    }
    else if (!candidate) {
      button.textContent = 'Generate Districts';
      button.title = 'No ungenerated district is in range.';
    }
    else if (String(candidate.status || '').trim().toLowerCase() === 'failed') {
      button.textContent = `Retry District — ${direction}`;
      button.title = `Retry ${candidateLabel} generation`;
    }
    else {
      button.textContent = `Generate District — ${direction}`;
      button.title = `Generate ${candidateLabel}`;
    }
  }

  _resolveSharedH14LevelCapability(q = null, r = null, h3 = '', direction = null) {
    const scope = this.mapVisualState?.map_meta?.h3_scope || {};
    const currentLevel = Number(this._viewedLevelId ?? scope.level_id ?? NaN);
    if (!Number.isInteger(currentLevel)) {
      return null;
    }
    const currentH3 = String(
      h3
      || this._canonicalScope?.manifest?.actor_h3
      || this.launchCharacter?.placement?.h3_index_res14
      || this.launchCharacter?.placement?.h3Index
      || scope.h3_index_res14
      || ''
    ).trim().toLowerCase();
    const canonicalScope = this._canonicalScope && typeof this._canonicalScope === 'object'
      ? this._canonicalScope
      : {};
    const projections = [
      ...Object.values(canonicalScope.activeProjections || {}),
      ...Object.values(canonicalScope.cachedProjections || {}),
    ];
    const worldId = String(scope.world_id || canonicalScope.manifest?.world_id || '').trim();
    const matchesLevel = (value) => Number.isInteger(Number(value ?? NaN))
      && Number(value) !== currentLevel;
    const canonicalCandidates = projections.filter((projection) => {
      const targetLevel = Number(projection?.level_id);
      if (!matchesLevel(targetLevel)
        || (direction === 'lower' && targetLevel >= currentLevel)
        || (direction === 'upper' && targetLevel <= currentLevel)
        || (worldId && projection.world_id !== worldId)) {
        return false;
      }
        const projectionHexes = Array.isArray(projection?.layout?.hexes)
          ? projection.layout.hexes
          : [];
        return projectionHexes.some((hex) => String(
          hex?.h3_index_res14 || hex?.hex_id || ''
        ).trim().toLowerCase() === currentH3);
    });
    const canonicalProjection = canonicalCandidates.sort((left, right) => (
      Math.abs(Number(left.level_id) - currentLevel)
      - Math.abs(Number(right.level_id) - currentLevel)
    ))[0] || null;
    if (canonicalProjection) {
      const targetMapId = String(
        canonicalProjection.runtime_dungeon_id
        || canonicalProjection.surface_id
        || ''
      ).trim();
      return {
        available: true,
        origin_hex: { q: Number(q), r: Number(r) },
        target_h3_index_res14: currentH3,
        world_id: String(canonicalProjection.world_id || scope.world_id || '').trim(),
        target_level_id: Number(canonicalProjection.level_id),
        target_room_id: targetMapId,
        destination_dungeon_id: targetMapId,
        dungeon_switch: { map_id: targetMapId, world_id: String(canonicalProjection.world_id || scope.world_id || '').trim() },
        source: 'canonical_shared_h14',
      };
    }
    return null;
  }

  _syncSharedH14LevelButton() {
    if (typeof document === 'undefined') return;
    const lowerButton = document.getElementById('switch-map-level-lower');
    const upperButton = document.getElementById('switch-map-level-upper');
    if (!lowerButton && !upperButton) return;
    const entity = this.findLaunchPlayerEntity?.() || null;
    const position = entity?.getComponent?.('PositionComponent') || null;
    const currentCell = position
      ? this.canvas?.app?.findHexByCoords?.(Number(position.q), Number(position.r))?.roomHexData
      : null;
    const h3 = String(
      this.getEntityH3?.(entity)
      || currentCell?.hex_id
      || currentCell?.h3_index_res14
      || currentCell?.h3_index
      || this._canonicalScope?.manifest?.actor_h3
      || this.launchCharacter?.placement?.h3_index_res14
      || this.launchCharacter?.placement?.h3Index
      || this.mapVisualState?.map_meta?.h3_scope?.h3_index_res14
      || ''
    ).trim().toLowerCase();
    for (const [button, direction] of [[lowerButton, 'lower'], [upperButton, 'upper']]) {
      if (!button) continue;
      const capability = h3
        ? this._resolveSharedH14LevelCapability(position?.q ?? null, position?.r ?? null, h3, direction)
        : null;
      button.hidden = !capability;
      button.disabled = !capability
        || !position
        || this._actorMovesPending?.has?.(this.getEntityInstanceRef?.(entity)) === true;
      if (capability) {
        button.textContent = direction === 'lower' ? 'View Lower Level' : 'View Upper Level';
        button.title = `${button.textContent} without moving the actor`;
        button.setAttribute?.('aria-busy', button.disabled ? 'true' : 'false');
      }
    }
  }

  async _switchSharedH14Level(direction = null) {
    const entity = this.findLaunchPlayerEntity?.() || null;
    const position = entity?.getComponent?.('PositionComponent') || null;
    if (!entity || !position) {
      return false;
    }
    const targetHex = this.canvas?.app?.findHexByCoords?.(position.q, position.r)?.roomHexData || null;
    const h3 = String(
      this.getEntityH3?.(entity)
      || targetHex?.hex_id
      || targetHex?.h3_index_res14
      || targetHex?.h3_index
      || this._canonicalScope?.manifest?.actor_h3
      || this.launchCharacter?.placement?.h3_index_res14
      || this.mapVisualState?.map_meta?.h3_scope?.h3_index_res14
      || ''
    ).trim().toLowerCase();
    const capability = this._resolveSharedH14LevelCapability(position.q, position.r, h3, direction);
    if (!capability) {
      return false;
    }
    const actorLevel = Number(this.mapVisualState?.map_meta?.h3_scope?.level_id);
    this._pendingFocusH3 = h3;
    this._viewedLevelId = Number(capability.target_level_id);
    this._followActorView = this._viewedLevelId === actorLevel;
    const gridRendered = this._waitForCanvasGridRender();
    this._applyViewedLevel();
    await gridRendered;
    this._syncSharedH14LevelButton();
    if (this._followPlayer) this._focusPlayer(h3);
    return true;
  }

  _waitForCanvasGridRender(timeoutMs = 5000) {
    if (!this.bus?.on) return Promise.resolve(false);
    return new Promise((resolve) => {
      let timer = null;
      const unsubscribe = this.bus.on('canvas:grid-rendered', () => {
        if (timer !== null) globalThis.clearTimeout(timer);
        unsubscribe();
        resolve(true);
      });
      timer = globalThis.setTimeout(() => {
        unsubscribe();
        resolve(false);
      }, timeoutMs);
    });
  }

  _applyViewedLevel() {
    if (!this._runtimeBundlePayload || !this._canonicalScope) return false;
    const merged = this.canonicalScopeResolver.mergeBundle(
      this._runtimeBundlePayload,
      this._canonicalScope,
      { viewedLevelId: this._viewedLevelId },
    );
    return this._applyCachedViewedLevel(merged);
  }

  _applyCachedViewedLevel(merged) {
    const visualState = merged?.map_visual_state;
    const hexCanvas = this.canvas?.app;
    const host = this.container?.querySelector?.('[data-hexmap-canvas]')
      ?? this.container
      ?? hexCanvas?.container
      ?? null;
    if (!visualState || !hexCanvas || !host) {
      throw new Error('The cached viewed level is unavailable for the active movement.');
    }
    const adapter = new GameplaySurfaceAdapter();
    adapter.mount(host, {
      visualState,
      hexSize: Number(hexCanvas?.config?.hexSize || GAMEPLAY_DEFAULT_HEX_SIZE),
      revision: 1,
      campaignId: this.resolveCampaignId?.() || 0,
      ...(Number.isFinite(Number(host?.clientWidth)) && Number(host.clientWidth) > 0
        ? { viewportWidth: Number(host.clientWidth) }
        : {}),
      ...(Number.isFinite(Number(host?.clientHeight)) && Number(host.clientHeight) > 0
        ? { viewportHeight: Number(host.clientHeight) }
        : {}),
    });
    const scene = new MapScene(adapter.loadScene());
    this.mapVisualState = visualState;
    hexCanvas.setScene({
      scene,
      renderer: { mapVisualState: visualState },
    });
    this.bus?.emit?.('canvas:viewed-level-changed', {
      viewedLevelId: this._viewedLevelId,
      actorLevelId: Number(visualState?.map_meta?.h3_scope?.level_id),
    });
    console.info('[GameShell] movement level view switched from cache', {
      viewedLevelId: this._viewedLevelId,
      sceneId: scene?.sceneId || scene?.scene_id || null,
      cellCount: Array.isArray(scene?.cells) ? scene.cells.length : 0,
    });
    return true;
  }

  _resolveSharedVerticalH14s() {
    const scope = this._canonicalScope;
    if (!scope) return new Set();
    if (this._sharedVerticalH14Scope === scope && this._sharedVerticalH14s instanceof Set) {
      return this._sharedVerticalH14s;
    }
    const levelsByH3 = new Map();
    const projections = {
      ...(scope?.activeProjections || {}),
      ...(scope?.cachedProjections || {}),
    };
    for (const projection of Object.values(projections)) {
      const levelId = Number(projection?.level_id);
      if (!Number.isInteger(levelId)) continue;
      for (const hex of (Array.isArray(projection?.layout?.hexes) ? projection.layout.hexes : [])) {
        const h3 = String(hex?.h3_index_res14 || hex?.hex_id || '').trim().toLowerCase();
        if (!h3) continue;
        let levels = levelsByH3.get(h3);
        if (!levels) {
          levels = new Set();
          levelsByH3.set(h3, levels);
        }
        levels.add(levelId);
      }
    }
    this._sharedVerticalH14Scope = scope;
    this._sharedVerticalH14s = new Set(
      [...levelsByH3.entries()]
        .filter(([, levels]) => levels.size > 1)
        .map(([h3]) => h3),
    );
    return this._sharedVerticalH14s;
  }

  async _generateClosestUngeneratedDistrict() {
    if (this._districtGenerationPending) return;
    const actorId = this._resolveMapActorId?.();
    const candidate = this._closestUngeneratedDistrict?.();
    const direction = this._districtDirectionLabel?.(candidate) || 'unknown direction';
    if (!actorId || !candidate) {
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'info',
        text: actorId ? 'No ungenerated district is in range.' : 'Unable to generate a district: the player actor is unavailable.',
      });
      this._syncGenerateDistrictsButton?.();
      return;
    }
    this._districtGenerationPending = true;
    this._districtGenerationDirection = direction;
    this._syncGenerateDistrictsButton?.();
    try {
      const campaignId = this.resolveCampaignId();
      const response = await fetch(`/api/campaign/${campaignId}/entity/${encodeURIComponent(actorId)}/district/generate`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify({ targetH3: candidate.targetH3, acknowledge: true }),
      });
      const result = await response.json();
      if (response.status === 409 && result?.district && typeof result.district === 'object') {
        const nextStatus = String(result.district.status || 'missing').trim().toLowerCase() || 'missing';
        this._applyH3ScopeStatus?.({
          status: nextStatus,
          district: result.district,
          retryAfter: result.district.retryAfter ?? 2,
          message: `${direction} district: ${result.error || result.message || 'state changed before generation was queued'}.`,
          h3_r10: result.district.h3_r10 || result.district.district_id,
          actorId,
          targetH3: result.district.targetH3 || candidate.targetH3,
        });
        return;
      }
      if (!response.ok || !result?.success) {
        throw new Error(`${direction} district: ${result?.error || 'Unable to queue generation.'}`);
      }
      this._applyH3ScopeStatus?.({
        status: String(result.district?.status || 'loading').trim().toLowerCase() || 'loading',
        district: result.district,
        retryAfter: result.district?.retryAfter ?? 2,
        message: String(result.district?.status || '').toLowerCase() === 'ready'
          ? `${direction} district is ready.`
          : `${direction} district generating — please wait.`,
        h3_r10: result.district?.h3_r10,
        actorId,
        targetH3: result.district?.targetH3 || candidate.targetH3,
      });
    } catch (error) {
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: error.message || `${direction} district: unable to queue generation.`,
      });
    } finally {
      this._districtGenerationPending = false;
      this._districtGenerationDirection = '';
      this._syncGenerateDistrictsButton?.();
    }
  }

  _promptUndefinedDistrict(scope = null) {
    const district = scope?.district;
    if (this._undefinedDistrictPromptOpen || scope?.status !== 'missing'
      || district?.generation_required !== true || district?.generation_available === false
      || !scope?.actorId || !scope?.targetH3) return;
    const autoPrompt = scope?.auto === true;
    const promptKey = String(scope.targetH3 || district?.h3_r10 || '').trim();
    if (autoPrompt && promptKey && this._undefinedDistrictPromptDismissed?.has(promptKey)) return;
    this._undefinedDistrictPromptOpen = true;
    const cost = String(district.provisional_cost?.label || 'Cost is not yet available');
    const direction = this._districtDirectionLabel?.(district) || 'unknown direction';
    this.bus.emit('chat:choice-prompt', {
      speaker: 'System',
      text: `The ${direction} district has not been created yet. Generate it? ${cost}.`,
      choices: [
        { id: 'generate', label: `Generate ${direction}` },
        { id: 'cancel', label: 'Cancel' },
      ],
      onChoice: async (choice) => {
        this._undefinedDistrictPromptOpen = false;
        if (choice !== 'generate') {
          if (autoPrompt && promptKey) {
            if (!this._undefinedDistrictPromptDismissed) this._undefinedDistrictPromptDismissed = new Set();
            this._undefinedDistrictPromptDismissed.add(promptKey);
          }
          return;
        }
        try {
          const campaignId = this.resolveCampaignId();
          const response = await fetch(`/api/campaign/${campaignId}/entity/${encodeURIComponent(scope.actorId)}/district/generate`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify({ targetH3: scope.targetH3, acknowledge: true }),
          });
          const result = await response.json();
          if (response.status === 409 && result?.district && typeof result.district === 'object') {
            const nextStatus = String(result.district.status || 'missing').trim().toLowerCase() || 'missing';
            this._applyH3ScopeStatus?.({
              status: nextStatus,
              district: result.district,
              retryAfter: result.district.retryAfter ?? 2,
              message: `${direction} district: ${result.error || result.message || 'state changed before generation was queued'}.`,
              h3_r10: result.district.h3_r10 || result.district.district_id,
              actorId: scope.actorId,
              targetH3: result.district.targetH3 || scope.targetH3,
            });
            return;
          }
          if (!response.ok || !result?.success) throw new Error(result?.error || 'Unable to queue generation.');
          const nextStatus = String(result.district?.status || 'loading').trim().toLowerCase() || 'loading';
          this._applyH3ScopeStatus?.({ status: nextStatus, district: result.district, retryAfter: result.district?.retryAfter ?? 2,
            message: nextStatus === 'ready' ? `${direction} district is ready.` : `${direction} district generating — please wait.`, h3_r10: result.district?.h3_r10 });
        } catch (error) {
          this.bus.emit('chat:system-message', { speaker: 'System', kind: 'error', text: error.message || `${direction} district: unable to queue generation.` });
        }
      },
    });
  }

  _isH3ScopeLoading() {
    return ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(this._h3ScopeStatus?.status);
  }

  _isH3ScopePreparing() {
    return ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(this._h3ScopeStatus?.status);
  }

  _h3ScopeWaitingMessage(status = null) {
    const source = status || this._h3ScopeStatus || null;
    return String(source?.message || '').trim()
      || 'The destination district is loading. Waiting for the map before moving.';
  }

  _h3ScopeWaitingExplanation() {
    return `Actions requiring the destination district are waiting on server data. ${this._h3ScopeWaitingMessage()}`;
  }

  _h3ScopeStatusText(status) {
    const state = String(status?.status || '').trim().toLowerCase();
    const message = String(status?.message || '').trim();
    const stageLabels = {
      discover: 'Discovering canonical district',
      queued: 'Canonical district queued for preparation',
      loading: 'Loading canonical district',
      copying: 'Copying canonical district',
      indexed: 'Indexing canonical district',
      connectorizing: 'Connectorizing canonical district',
      failed: 'Canonical district failed to load',
      blocked: 'Canonical district is blocked',
      missing: 'Canonical district is missing',
      not_applicable: (status?.vertical === true || status?.is_vertical === true || status?.vertical === 'vertical')
        ? 'Not applicable on this map (vertical area)'
        : 'Not applicable on this map.',
    };
    const label = stageLabels[state] || '';
    if (state === 'ready') return '';
    return message ? `${label || state}: ${message}` : label;
  }

  _showH3ScopeStatus(status) {
    const state = String(status?.status || '').trim().toLowerCase();
    const statusElement = this.container?.querySelector?.('[data-status="map-resolution"]') || null;
    if (!statusElement) return;
    if (typeof statusElement.dataset === 'object' && statusElement.dataset !== null) {
      statusElement.dataset.statusState = state && state !== 'ready' ? state : '';
    }
    if (state && state !== 'ready') {
      statusElement.textContent = this._h3ScopeStatusText(status);
      this._h3StatusShown = true;
    } else if (this._h3StatusShown) {
      statusElement.textContent = 'Tactical view (r14): click a hex to move or pick a tactical target.';
      this._h3StatusShown = false;
    }
  }

  _clearH3ScopePoll() {
    this._h3ScopePollActive = false;
    if (this._h3ScopePollTimer) {
      globalThis.clearTimeout(this._h3ScopePollTimer);
      this._h3ScopePollTimer = null;
    }
  }

  _scheduleH3ScopePoll(delayMs = 2000) {
    if (this._h3ScopeMapSwitchPending) {
      return null;
    }
    this._clearH3ScopePoll?.();
    this._h3ScopePollActive = true;
    const wait = Math.max(0, Number(delayMs));
    const timeout = Number.isFinite(wait) ? wait : 2000;
    this._h3ScopePollTimer = globalThis.setTimeout(() => {
      this._h3ScopePollTimer = null;
      if (this._nativeScopeDestroyed) return;
      if (this._h3ScopePollActive !== true && this._isH3ScopeLoading?.() !== true) return;
      const query = { ...(this._h3LastRuntimeQuery || {}) };
      Promise.resolve()
        .then(() => this.loadRuntimeStateBundle(query))
        .catch((error) => {
          console.warn('[GameShell] H3 scope status poll failed', error);
          if (error?.status === 403) {
            this._clearH3ScopePoll?.();
            return;
          }
          if (!this._h3ScopeRefreshRunning
            && !this._h3ScopeMapSwitchPending
            && (this._h3ScopePollActive === true || this._isH3ScopeLoading?.() === true)) {
            this._scheduleH3ScopePoll(timeout);
          }
        });
    }, timeout);
    return this._h3ScopePollTimer;
  }

  _reportH3ScopeDelivery(visualState) {
    const scope = visualState?.map_meta?.h3_scope;
    if (!scope || typeof scope !== 'object') return;
    const states = Object.values(scope.streaming_status || {});
    const deliveredHexCount = Object.values(visualState?.topology?.rooms || {})
      .reduce((total, room) => total + (Array.isArray(room?.hexes) ? room.hexes.length : 0), 0);
    const readyCount = states.filter((entry) => entry?.status === 'ready').length;
    const missingCount = states.filter((entry) => entry?.status === 'missing').length;
    const districtDecisions = Array.isArray(scope.district_load_decisions)
      ? scope.district_load_decisions
      : [];
    const deliveryKey = [
      scope.district_r10 || '',
      scope.full_district === true ? 'full' : 'chunk',
      states.length,
      districtDecisions.map((entry) => `${entry?.level_id ?? ''}:${entry?.district_id || ''}:${entry?.decision || ''}:${entry?.r14_count ?? 0}`).join(','),
      deliveredHexCount,
      readyCount,
      missingCount,
    ].join('|');
    if (this._h3LastDeliveryKey === deliveryKey) return;
    this._h3LastDeliveryKey = deliveryKey;
    const delivery = {
      origin: scope.district_r10 || null,
      scopeMode: scope.scope_mode || (scope.full_district === true ? 'district_ring' : 'chunk'),
      districtCount: districtDecisions.length || states.length,
      expectedR14Count: Number(scope.r14_hex_count || 0),
      cachedR14Count: Number(scope.cached_r14_hex_count || 0),
      readyCount,
      missingCount,
      roomCount: Object.keys(visualState?.topology?.rooms || {}).length,
      h14Count: deliveredHexCount,
      droppedR14Count: Math.max(0, Number(scope.r14_hex_count || 0) - deliveredHexCount),
      districtDecisions,
    };
    console.info('[GameShell] H3 scope delivered', delivery);
    if (delivery.droppedR14Count > 0) {
      console.debug('[GameShell] H3 scope dropped R14 geometry', {
        expected: delivery.expectedR14Count,
        delivered: delivery.h14Count,
        dropped: delivery.droppedR14Count,
        districts: districtDecisions,
      });
    }
    for (const decision of districtDecisions) {
      console.info('[GameShell] H3 district scope decision', decision);
    }
    this.bus?.emit?.('map:h3-scope-delivery', delivery);
  }

  _applyH3ScopeStatus(status) {
    if (!status) return null;
    const normalized = typeof status === 'string'
      ? { status: status, message: '', retryAfter: null, source: null, version: null, job: null }
      : { ...status };
    const state = String(normalized.status || '').trim().toLowerCase() || 'ready';
    normalized.status = state;
    const scopeOrigin = String(
      this.mapVisualState?.map_meta?.h3_scope?.district_r10
      || this.mapVisualState?.map_meta?.h3_scope?.h3_r10
      || '',
    ).trim();
    const directDistrict = String(
      normalized.h3_r10
      || normalized.district_id
      || normalized.district?.h3_r10
      || normalized.district?.district_id
      || '',
    ).trim();
    const blocking = typeof normalized.blocking === 'boolean'
      ? normalized.blocking
      : (scopeOrigin && directDistrict ? directDistrict === scopeOrigin : true);
    normalized.blocking = blocking;
    if (!Array.isArray(normalized.districtStates) && normalized.district && typeof normalized.district === 'object') {
      const serverDistrict = normalized.district;
      const districtId = serverDistrict.h3_r10 || serverDistrict.district_id || '';
      normalized.districtStates = [{
        ...serverDistrict,
        ...(serverDistrict.status ? {} : { status: state }),
        ...(districtId ? { district: districtId } : {}),
        vertical: serverDistrict.vertical === true || serverDistrict.is_vertical === true || serverDistrict.vertical === 'vertical',
        ...(serverDistrict.vertical === true || serverDistrict.is_vertical === true || serverDistrict.vertical === 'vertical' ? { is_vertical: true } : {}),
        raw: serverDistrict,
      }];
    }
    const previous = this._h3ScopeStatus;
    this._h3ScopeStatus = state === 'ready' || !blocking ? null : normalized;
    this._showH3ScopeStatus?.(normalized);
    this._renderH3ScopeStrip?.(normalized, normalized.districtStates || normalized.districts || null);
    this.bus?.emit?.('map:h3-scope-status', normalized);

    const districtRows = Array.isArray(normalized.districtStates) ? normalized.districtStates : [];
    const stageRows = districtRows.length > 0
      ? districtRows
      : (normalized.h3_r10 || normalized.district_id ? [normalized] : []);
    stageRows.forEach((entry) => {
      const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
      const district = String(entry?.district || entry?.h3_r10 || raw?.h3_r10 || raw?.district_id || '').trim();
      const districtState = String(entry?.status || '').trim().toLowerCase();
      const stageSummary = h3StageProgressSummary({ raw, stages: entry?.stages ?? raw?.stages, stage: entry?.stage ?? raw?.stage });
      const stageKey = `${districtState}|${stageSummary.current || ''}`;
      if (!district || !districtState || this._h3LastStageByDistrict?.get(district) === stageKey) return;
      this._h3LastStageByDistrict?.set(district, stageKey);
      this.bus?.emit?.('map:h3-stage-event', {
        type: 'district-stage',
        district,
        name: String(raw?.name || entry?.name || ''),
        state: districtState,
        stage: entry?.stage ?? raw?.stage ?? stageSummary.current ?? null,
        stages: Array.isArray(entry?.stages) ? entry.stages : (Array.isArray(raw?.stages) ? raw.stages : null),
        stageSummary: stageSummary.gap ? null : stageSummary.text,
        sourceId: String(raw?.source_id || entry?.source || ''),
      });
    });

    if (['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(state)) {
      const key = `${state}|${normalized.message || ''}|${normalized.job || ''}|${normalized.source || ''}`;
      if (!previous || previous.status !== state || this._h3ScopeStatusKey !== key) {
        this._h3ScopeStatusKey = key;
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: 'info',
          view: 'room',
          channel: 'room',
          text: this._h3ScopeStatusText?.(normalized) || 'The server is preparing the canonical district.',
        });
      }
      const retryAfter = Number(normalized.retryAfter);
      const suppliedRetryAfter = normalized.retryAfter !== null
        && normalized.retryAfter !== undefined
        && Number.isFinite(retryAfter)
        && retryAfter >= 0;
      this._h3RetryAfterMissing = !suppliedRetryAfter;
      const waitSeconds = suppliedRetryAfter ? retryAfter : 2;
      this._startH3RetryCountdown?.(waitSeconds);
      this._scheduleH3ScopePoll?.(waitSeconds * 1000);
    } else if (state === 'failed' || state === 'blocked') {
      this._clearH3ScopePoll?.();
      this._stopH3RetryCountdown?.();
      this._h3ScopeStatusKey = '';
      const verb = state === 'blocked' ? 'Canonical district blocked' : 'Canonical district failed';
      const message = String(normalized.message || '').trim();
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        view: 'room',
        channel: 'room',
        text: `${verb}${message ? `: ${message}` : '.'}${blocking ? ' Actions requiring this district are waiting on server data; the current map remains available.' : ' Nearby districts remain available.'}`,
      });
    } else if (state === 'missing') {
      this._clearH3ScopePoll?.();
      this._stopH3RetryCountdown?.();
      this._h3ScopeStatusKey = '';
      this._promptMissingDistrictFromScope?.(normalized, districtRows);
    } else if (state === 'not_applicable') {
      this._clearH3ScopePoll?.();
      this._stopH3RetryCountdown?.();
      this._h3ScopeStatusKey = '';
    } else {
      this._clearH3ScopePoll?.();
      this._stopH3RetryCountdown?.();
      this._h3ScopeStatusKey = '';
    }
    return normalized;
  }

  _enterH3ScopeLoading({ message = '', retryAfter, source = null, version = null, job = null, ...envelope } = {}) {
    const wait = Number(retryAfter);
    return this._applyH3ScopeStatus?.({
      ...envelope,
      status: 'loading',
      message: String(message || '').trim(),
      ...(retryAfter !== undefined ? { retryAfter: Number.isFinite(wait) && wait > 0 ? wait : retryAfter } : {}),
      source,
      version,
      job,
    });
  }

  _resumeH3WaitingMoves(districtStates = []) {
    const waitingMoves = this._actorWaitingMoves ?? new Map();
    const readyDistricts = new Set(
      (Array.isArray(districtStates) ? districtStates : [])
        .filter((entry) => String(entry?.status || '').trim().toLowerCase() === 'ready')
        .map((entry) => String(
          entry?.district
          || entry?.h3_r10
          || entry?.r10
          || entry?.raw?.h3_r10
          || entry?.raw?.district_id
          || ''
        ).trim())
        .filter(Boolean),
    );
    for (const [actorId, waiting] of waitingMoves.entries()) {
      if (!waiting?.districtR10 || !readyDistricts.has(waiting.districtR10)) {
        continue;
      }
      const currentActorId = this.getEntityInstanceRef?.(waiting.entity) || '';
      waitingMoves.delete(actorId);
      if (actorId !== currentActorId
        || this.isLiveCombatEncounterActive?.()) {
        continue;
      }
      void this.moveEntityWithinRoom(
        waiting.entity,
        waiting.roomId,
        waiting.q,
        waiting.r,
        waiting.targetHex,
      );
    }
  }

  _bindH3ScopeStripControls() {
    if (this._h3StripControlsBound || typeof document === 'undefined') return;
    this._h3StripControlsBound = true;
    const strip = document.getElementById('map-h3-nearby-status');
    const diagnostics = document.getElementById('map-h3-diagnostics');
    const retry = strip?.querySelector?.('[data-h3-strip-retry]') || null;
    const cancel = strip?.querySelector?.('[data-h3-strip-cancel]') || null;
    const toggle = strip?.querySelector?.('[data-h3-strip-diagnostics-toggle]') || null;
    const inspectHead = strip?.querySelector?.('[data-h3-strip-inspect]') || null;
    const onInspectHead = () => {
      this._openH3ScopeInspect?.(this._h3InspectDistrict || null);
    };
    const onRetry = () => {
      if (this._nativeScopeDestroyed) return;
      const query = { ...(this._h3LastRuntimeQuery || {}) };
      this._clearH3ScopePoll?.();
      Promise.resolve()
        .then(() => this.loadRuntimeStateBundle(query))
        .catch((error) => console.warn('[GameShell] H3 scope retry failed', error));
    };
    const onCancel = () => {
      this._clearH3ScopePoll?.();
      this._stopH3RetryCountdown?.();
      this._h3ScopeStatusKey = '';
    };
    const onToggle = () => {
      if (!diagnostics) return;
      const nextHidden = diagnostics.hidden !== true ? true : false;
      diagnostics.hidden = nextHidden;
      if (toggle) {
        toggle.setAttribute('aria-expanded', nextHidden ? 'false' : 'true');
      }
      if (!nextHidden && typeof this._updateH3ScopeDiagnostics === 'function') {
        this._updateH3ScopeDiagnostics(this._h3ScopeStatus || { status: 'ready' }, this.mapVisualState?.map_meta?.h3_scope || null);
      }
    };
    retry?.addEventListener?.('click', onRetry);
    cancel?.addEventListener?.('click', onCancel);
    toggle?.addEventListener?.('click', onToggle);
    inspectHead?.addEventListener?.('click', onInspectHead);
    this._domUnsubs.push(() => {
      retry?.removeEventListener?.('click', onRetry);
      cancel?.removeEventListener?.('click', onCancel);
      toggle?.removeEventListener?.('click', onToggle);
      inspectHead?.removeEventListener?.('click', onInspectHead);
    });
  }

  _renderH3ScopeStrip(status = null, districtStates = null) {
    const state = String(status?.status || 'ready').trim().toLowerCase() || 'ready';
    const states = Array.isArray(districtStates)
      ? districtStates
      : Object.values(status?.districts && typeof status.districts === 'object' ? status.districts : {});
    if (states.length === 0 && (status?.h3_r10 || status?.district_id)) states.push(status);
    const replace = status?.replaceDistrictStates === true
      || (state === 'ready' && Array.isArray(districtStates));
    const merged = new Map();
    states.forEach((entry) => {
      const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
      const key = String(entry?.district || entry?.h3_r10 || raw?.h3_r10 || raw?.district_id || '').trim();
      if (key) merged.set(key, entry);
    });
    if (!replace) {
      (Array.isArray(this._h3DistrictStates) ? this._h3DistrictStates : []).forEach((entry) => {
        const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
        const key = String(entry?.district || entry?.h3_r10 || raw?.h3_r10 || raw?.district_id || '').trim();
        if (key && !merged.has(key)) merged.set(key, entry);
      });
    }
    states.splice(0, states.length, ...merged.values());
    this._h3DistrictStates = states.slice();
    this._syncGenerateDistrictsButton?.();
    if (typeof document === 'undefined') return;
    const strip = document.getElementById('map-h3-nearby-status');
    if (!strip) return;
    strip.dataset.state = state;
    const labels = {
      discover: 'Discover', queued: 'Queued', loading: 'Loading', copying: 'Copying',
      indexed: 'Indexed', connectorizing: 'Connectorizing', ready: 'Ready',
      failed: 'Failed', blocked: 'Blocked', missing: 'Missing', not_applicable: 'N/A',
    };
    const icons = {
      discover: '⌕', queued: '◷', loading: '↻', copying: '▧', indexed: '▦',
      connectorizing: '↔', ready: '✓', blocked: '⛔', failed: '✕',
      missing: '?', not_applicable: '↕', unknown: '!',
    };
    const summary = strip.querySelector('[data-h3-strip-summary]');
    if (summary) {
      if (state === 'ready') {
        const verticalCount = states.filter((entry) => {
          const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
          return String(entry?.status || '').toLowerCase() === 'not_applicable'
            && (entry?.vertical === true || raw?.vertical === true || raw?.is_vertical === true || raw?.vertical === 'vertical');
        }).length;
        summary.textContent = verticalCount > 0
          ? `Nearby map ready. ${verticalCount} vertical district${verticalCount === 1 ? '' : 's'} N/A on this map.`
          : 'Nearby map ready.';
      } else {
        summary.textContent = this._h3ScopeStatusText?.(status) || `${labels[state] || state}`;
      }
    }
    const list = strip.querySelector('[data-h3-strip-list]');
    if (list) {
      list.textContent = '';
      if (Array.isArray(list.children)) list.children.length = 0;
      states.forEach((entry) => {
        if (!entry || typeof entry !== 'object') return;
        const raw = entry.raw && typeof entry.raw === 'object' ? entry.raw : entry;
        const entryState = String(entry.status || '').trim().toLowerCase() || 'unknown';
        const knownState = Object.prototype.hasOwnProperty.call(labels, entryState);
        const district = String(entry.district || entry.h3_r10 || raw.h3_r10 || raw.district_id || '').trim();
        const name = String(raw.name || entry.name || '').trim();
        const canonicalSourceKind = String(raw.canonical_source_kind || '').trim();
        const provenanceKind = canonicalSourceKind.toLowerCase().replace(/-/g, '_');
        const generationPath = String(raw.generation_path || '').trim();
        const sourceId = String(raw.source_id || '').trim();
        const sourceVersion = String(raw.source_version_id || '').trim();
        const jobKey = String(raw.job_key || '').trim();
        const sourceReason = String(raw.canonical_source_reason || '').trim();
        const canonicalLabel = h3CanonicalActionLabel({ status: entryState, raw, canonicalSourceKind, canonicalPackageAction: entry.canonicalPackageAction, canonicalAction: entry.canonicalAction, sourceMode: entry.sourceMode, generationPath });
        const stageSummary = h3StageProgressSummary({ raw, stages: entry.stages, stage: entry.stage });
        const explicitVertical = entry.vertical === true || entry.is_vertical === true || raw.vertical === true || raw.is_vertical === true || raw.vertical === 'vertical';
        const attachmentIds = Array.isArray(raw.storyline_attachment_ids) ? raw.storyline_attachment_ids : [];
        const attachmentLabels = Array.isArray(raw.storyline_attachment_labels) ? raw.storyline_attachment_labels : [];
        const realizedRooms = raw.realized_rooms ?? raw.realized_room_count ?? entry.realizedRooms ?? entry.realizedRoomCount;
        const realizedCells = raw.realized_cells ?? raw.realized_cell_count ?? entry.realizedCells ?? entry.realizedCellCount;
        const retryAfterPresent = Object.prototype.hasOwnProperty.call(raw, 'retryAfter')
          || Object.prototype.hasOwnProperty.call(raw, 'retry_after');
        const retryAfter = Object.prototype.hasOwnProperty.call(raw, 'retryAfter') ? raw.retryAfter : raw.retry_after;
        const retryablePresent = Object.prototype.hasOwnProperty.call(raw, 'retryable');
        const retryable = raw.retryable;
        const rendererStats = this.canvas?.app?.getRenderStats?.() || this.canvas?.getRenderStats?.() || null;
        const rendered = rendererStats?.renderedByDistrict?.[district] || { roomCount: 0, cellCount: 0 };
        const gaps = [];
        [
          ['name', Boolean(name)],
          ['source_id', Object.prototype.hasOwnProperty.call(raw, 'source_id')],
          ['canonical_source_kind', Boolean(canonicalSourceKind)],
          ['generation_path', Object.prototype.hasOwnProperty.call(raw, 'generation_path')
            && (raw.generation_path !== null || provenanceKind === 'storyline_authored')],
          ['room_id (rendered rooms)', rendered.roomCount !== null],
          ['canonical_source_reason', Boolean(sourceReason)],
          ['realized_rooms', Object.prototype.hasOwnProperty.call(raw, 'realized_rooms')],
          ['realized_cells', Object.prototype.hasOwnProperty.call(raw, 'realized_cells')],
          ['status', Object.prototype.hasOwnProperty.call(raw, 'status')],
        ].forEach(([field, present]) => { if (!present) gaps.push(field); });
        if (canonicalLabel.gap) gaps.push(canonicalLabel.gap);
        if (stageSummary.gap) gaps.push('stages');
        if (!retryAfterPresent) gaps.push('retryAfter');
        if (!retryablePresent) gaps.push('retryable');

        const row = document.createElement('div');
        row.className = 'hexmap-h3-strip__district';
        row.setAttribute('role', 'listitem');
        row.dataset.state = knownState ? entryState : 'unknown';
        const head = document.createElement('div');
        head.className = 'hexmap-h3-strip__district-head';
        const icon = document.createElement('span');
        icon.className = 'hexmap-h3-strip__icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = icons[entryState] || icons.unknown;
        const title = document.createElement('strong');
        title.textContent = name || district || 'R10 name and identifier unavailable';
        const stateLabel = document.createElement('span');
        stateLabel.className = 'hexmap-h3-strip__state';
        const explicitlyVertical = explicitVertical;
        stateLabel.textContent = knownState
          ? `${labels[entryState]}${entryState === 'not_applicable' && explicitlyVertical ? ' (vertical)' : ''}`
          : 'State unavailable';
        head.appendChild(icon);
        head.appendChild(title);
        head.appendChild(stateLabel);
        row.appendChild(head);

        const provenanceLabel = canonicalLabel.label;
        const details = document.createElement('p');
        details.className = 'hexmap-h3-strip__details';
        details.textContent = `${provenanceLabel} · Canonical source kind: ${canonicalSourceKind || 'not supplied'} · Canonical source ID: ${sourceId || (Object.prototype.hasOwnProperty.call(raw, 'source_id') ? 'not assigned' : 'not supplied')}${sourceVersion ? ` · Version: ${sourceVersion}` : ''}${jobKey ? ` · Job: ${jobKey}` : ''}${generationPath ? ` · Generation path: ${generationPath}` : (Object.prototype.hasOwnProperty.call(raw, 'generation_path') && provenanceKind === 'storyline_authored' ? ' · Generation path: not applicable' : '')}`;
        row.appendChild(details);

        const provenance = document.createElement('p');
        provenance.className = 'hexmap-h3-strip__details';
        const attachments = [];
        if (attachmentIds.length) attachments.push(`Storyline attachment IDs: ${attachmentIds.map(String).join(', ')}`);
        if (attachmentLabels.length) attachments.push(`Labels: ${attachmentLabels.map(String).join(', ')}`);
        provenance.textContent = `Canonical source reason: ${sourceReason || 'not supplied'}${attachments.length ? ` · ${attachments.join(' · ')}` : ''}`;
        row.appendChild(provenance);

        const counts = document.createElement('p');
        counts.className = 'hexmap-h3-strip__details';
        const renderRooms = rendered.roomCount;
        const renderCells = rendered.cellCount;
        counts.textContent = `Realized rooms/cells: ${realizedRooms ?? '—'} / ${realizedCells ?? '—'} · Rendered rooms/cells: ${renderRooms ?? '—'} / ${renderCells ?? '—'}`;
        row.appendChild(counts);

        const retry = document.createElement('p');
        retry.className = 'hexmap-h3-strip__details';
        const retryValue = retryAfter === null || retryAfter === undefined || retryAfter === '' ? 'not scheduled' : `${retryAfter}s`;
        retry.textContent = `Retry: ${retryablePresent ? (retryable === true ? 'available' : 'not available') : 'not supplied'} · After: ${retryAfterPresent ? retryValue : 'not supplied'}`;
        row.appendChild(retry);

        const stagesLine = document.createElement('p');
        stagesLine.className = 'hexmap-h3-strip__details hexmap-h3-strip__stages';
        stagesLine.dataset.stages = stageSummary.current || '';
        stagesLine.textContent = stageSummary.text;
        row.appendChild(stagesLine);

        const recentEvent = Array.isArray(this._h3RecentEvents)
          ? (this._h3RecentEvents.find((event) => {
            const text = String(event?.text || '').toLowerCase();
            return district && text.includes(district.toLowerCase());
          }) || this._h3RecentEvents[0] || null)
          : null;
        const tuple = document.createElement('p');
        tuple.className = 'hexmap-h3-strip__details hexmap-h3-strip__tuple';
        tuple.textContent = h3JourneyTuple({
          name: name || district,
          provenance: canonicalLabel.explicit ? provenanceLabel : `${provenanceLabel} (explicit server action missing)`,
          stage: stageSummary.gap ? (entry.stage || entryState) : stageSummary.current,
          realizedRooms,
          realizedCells,
          renderedRooms: renderRooms,
          renderedCells: renderCells,
          retry: retryablePresent ? (retryable === true ? (retryAfterPresent && retryAfter !== null && retryAfter !== undefined ? `available (${retryAfter}s)` : 'available') : 'not available') : 'not supplied',
          event: recentEvent?.text || (recentEvent?.type ? String(recentEvent.type) : 'none this session'),
        });
        tuple.title = 'District: name · provenance · stage · realized rooms · realized cells · rendered rooms · rendered cells · retry · recent event';
        row.appendChild(tuple);

        const inspect = document.createElement('button');
        inspect.type = 'button';
        inspect.className = 'hexmap-h3-strip__inspect';
        inspect.setAttribute('data-h3-strip-inspect', district);
        inspect.setAttribute('aria-label', `Inspect diagnostics for ${name || district || 'district'}`);
        inspect.textContent = 'Inspect';
        if (typeof inspect.addEventListener === 'function') {
          inspect.addEventListener('click', (event) => {
            event?.preventDefault?.();
            event?.stopPropagation?.();
            this._h3InspectDistrict = district;
            this._openH3ScopeInspect?.(district);
          });
        }
        row.appendChild(inspect);

        const actorId = this.launchCharacter?.instanceId || this.launchCharacter?.instance_id;
        const generationRequired = raw.generation_required === true || entry.generation_required === true;
        const generationAvailable = raw.generation_available ?? entry.generation_available;
        const targetH3 = String(
          entry.targetH3
          || raw.targetH3
          || raw.target_h3
          || raw.h3_index_res14
          || ''
        ).trim();
        if (entryState === 'missing' && generationRequired) {
          const canGenerate = generationAvailable !== false && Boolean(actorId) && Boolean(targetH3);
          const generate = document.createElement('button');
          generate.type = 'button';
          generate.className = 'hexmap-h3-strip__action';
          generate.textContent = 'Generate…';
          generate.setAttribute('data-h3-strip-generate', targetH3 || district);
          generate.disabled = !canGenerate;
          if (canGenerate) {
            generate.addEventListener('click', () => this._promptUndefinedDistrict?.({
              status: 'missing',
              district: {
                ...raw,
                generation_required: true,
                generation_available: true,
                provisional_cost: raw.provisional_cost ?? entry.provisional_cost,
              },
              actorId,
              targetH3,
            }));
          }
          row.appendChild(generate);
          if (!canGenerate) {
            let blockedReason = 'Generate unavailable: waiting on the server for the generation target.';
            if (generationAvailable === false) {
              blockedReason = 'Generate unavailable: the server reports generation is not available for this district (requires a level 0 campaign district with no active encounter).';
            } else if (!actorId) {
              blockedReason = 'Generate unavailable: waiting on the active character.';
            } else if (!targetH3) {
              blockedReason = 'Generate unavailable: waiting on the server generation target.';
            }
            const blocked = document.createElement('p');
            blocked.className = 'hexmap-h3-strip__dependency';
            blocked.setAttribute('data-h3-strip-generate-blocked', district || '');
            blocked.textContent = blockedReason;
            row.appendChild(blocked);
          }
        }

        if (gaps.length) {
          const gap = document.createElement('p');
          gap.className = 'hexmap-h3-strip__contract-gap';
          gap.textContent = `Server contract gap: missing ${gaps.join(', ')}.`;
          row.appendChild(gap);
        }
        if (entry.message) row.title = String(entry.message);
        list.appendChild(row);
      });
    }
    const counting = ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(state);
    const retry = strip.querySelector('[data-h3-strip-retry]');
    if (retry) {
      retry.hidden = counting || (status?.retryable !== true && state !== 'failed' && state !== 'blocked' && state !== 'missing');
    }
    const cancel = strip.querySelector('[data-h3-strip-cancel]');
    if (cancel) cancel.hidden = !counting;
    const dependency = strip.querySelector('[data-h3-strip-dependency]');
    if (dependency) {
      if (counting) {
        dependency.hidden = false;
        dependency.textContent = `${this._h3ScopeStatusText?.(status) || 'Canonical district preparation is in progress.'} Actions requiring this district wait for server data; the current map remains available.`;
      } else if (state === 'failed' || state === 'blocked') {
        dependency.hidden = false;
        dependency.textContent = state === 'blocked'
          ? 'This district is blocked by the server. Actions requiring it cannot proceed; the current map remains available. Retry or change resolution.'
          : 'The canonical district failed to load on the server. Actions requiring it cannot proceed; the current map remains available. Retry or change resolution.';
      } else if (state === 'missing') {
        dependency.hidden = false;
        dependency.textContent = 'The server reports no canonical district for this area. A district must be generated before it can be entered.';
      } else {
        dependency.hidden = true;
        dependency.textContent = '';
      }
    }
    this._updateH3ScopeDiagnostics?.(status || { status: state }, this.mapVisualState?.map_meta?.h3_scope || null);
  }

  _openH3ScopeInspect(district = null, status = null) {
    if (typeof document === 'undefined') return;
    const state = status || this._h3ScopeStatus || { status: 'ready' };
    const states = Object.values(state?.districts && typeof state.districts === 'object' ? state.districts : {});
    const fallbackDistrict = district
      || states.map((entry) => entry?.district || entry?.h3_r10 || entry?.raw?.h3_r10 || '').find(Boolean)
      || state?.h3_r10 || state?.district_id || '';
    this._updateH3ScopeDiagnostics?.(state, this.mapVisualState?.map_meta?.h3_scope || null);
    const panel = document.getElementById('map-h3-diagnostics') || document.getElementById('map-h3-nearby-status-diagnostics');
    if (panel) panel.hidden = false;
    const toggle = document.getElementById('map-h3-nearby-status')?.querySelector?.('[data-h3-strip-diagnostics-toggle]');
    if (toggle) toggle.setAttribute('aria-expanded', 'true');
    if (fallbackDistrict && typeof document.querySelector === 'function') {
      const r10 = document.querySelector('[data-h3-diag="r10"]');
      if (r10) r10.textContent = String(fallbackDistrict);
    }
  }

  _startH3RetryCountdown(seconds = 2) {
    this._stopH3RetryCountdown?.();
    if (typeof document === 'undefined') return;
    const strip = document.getElementById('map-h3-nearby-status');
    const countdown = strip?.querySelector?.('[data-h3-strip-countdown]') || null;
    if (!countdown) return;
    let remaining = Math.max(0, Math.ceil(Number(seconds) || 0));
    countdown.hidden = false;
    countdown.textContent = this._h3RetryAfterMissing
      ? `Client check in ${remaining}s (server retryAfter missing)`
      : `Retrying in ${remaining}s`;
    this._h3CountdownInterval = globalThis.setInterval(() => {
      remaining -= 1;
      if (remaining <= 0) {
        countdown.textContent = this._h3RetryAfterMissing ? 'Checking (client interval)' : 'Retrying…';
        this._stopH3RetryCountdown?.({ keepText: true });
        return;
      }
      countdown.textContent = this._h3RetryAfterMissing
        ? `Client check in ${remaining}s (server retryAfter missing)`
        : `Retrying in ${remaining}s`;
    }, 1000);
  }

  _stopH3RetryCountdown({ keepText = false } = {}) {
    if (this._h3CountdownInterval) {
      globalThis.clearInterval(this._h3CountdownInterval);
      this._h3CountdownInterval = null;
    }
    if (!keepText && typeof document !== 'undefined') {
      const countdown = document.getElementById('map-h3-nearby-status')?.querySelector?.('[data-h3-strip-countdown]') || null;
      if (countdown) {
        countdown.hidden = true;
        countdown.textContent = '';
      }
    }
  }

  _recordH3StageEvent(event = {}) {
    if (!event || typeof event !== 'object') return;
    const type = String(event.type || '').trim();
    const district = String(event.district || '').trim();
    const state = String(event.state || '').trim().toLowerCase();
    const fromR10 = String(event.fromR10 || '').trim();
    const toR10 = String(event.toR10 || '').trim();
    const fromChunk = String(event.fromChunk || '').trim();
    const toChunk = String(event.toChunk || '').trim();
    const cells = Number.isFinite(Number(event.cells)) ? Number(event.cells) : null;
    let text = '';
    if (type === 'district-stage') {
      const stageLabels = { discover: 'Discover', queued: 'Queued', loading: 'Loading', copying: 'Copying', indexed: 'Indexed', connectorizing: 'Connectorizing', ready: 'Ready', blocked: 'Blocked', failed: 'Failed', not_applicable: 'N/A', missing: 'Missing' };
      text = `${String(event.name || district || 'R10 district')} · ${stageLabels[state] || 'State unavailable'}`;
    } else if (type === 'scope-swap') {
      text = `Scope swap: ${fromR10 || 'unknown'} → ${toR10 || 'unknown'}${fromChunk || toChunk ? ` · chunks ${fromChunk || 'unknown'} → ${toChunk || 'unknown'}` : ''}`;
      if (toR10) this._h3VisitedR10s?.add(toR10);
      this._h3ExpectedR10s = Array.isArray(event.districtR10s)
        ? Array.from(new Set(event.districtR10s.map((id) => String(id || '').trim()).filter(Boolean)))
        : null;
      this._renderH3JourneyProgress?.();
    } else if (type === 'renderer-unload') {
      const chunkCount = Array.isArray(event.chunks) ? event.chunks.length : 0;
      const districtCount = Array.isArray(event.districts) ? event.districts.length : 0;
      const eviction = event.reason === 'r10_plus_2_eviction' ? ' (+2 R10 rings)' : '';
      text = `Renderer unload${eviction}: ${cells ?? 'unknown'} cells, ${chunkCount} chunks, ${districtCount} districts`;
    } else {
      return;
    }
    const record = { type, text, at: new Date().toLocaleTimeString() };
    this._h3RecentEvents = [record, ...(this._h3RecentEvents || [])].slice(0, 5);
    if (typeof document === 'undefined') return;
    const panel = document.getElementById('map-h3-diagnostics');
    const list = panel?.querySelector?.('[data-h3-events]') || null;
    if (list) {
      list.textContent = '';
      if (Array.isArray(list.children)) list.children.length = 0;
      this._h3RecentEvents.forEach((item) => {
        const row = document.createElement('li');
        row.textContent = `${item.at} · ${item.text}`;
        list.appendChild(row);
      });
    }
  }

  _renderH3JourneyProgress(scope = null) {
    const currentScope = scope || this.mapVisualState?.map_meta?.h3_scope || {};
    const expected = Array.isArray(this._h3ExpectedR10s)
      ? this._h3ExpectedR10s
      : (Array.isArray(currentScope.district_r10s) ? Array.from(new Set(currentScope.district_r10s.map((id) => String(id || '').trim()).filter(Boolean))) : null);
    const visited = this._h3VisitedR10s instanceof Set ? this._h3VisitedR10s : new Set();
    const count = expected ? expected.filter((id) => visited.has(id)).length : visited.size;
    const progress = expected ? `Visited ${count}/${expected.length} R10 scopes this session` : `Visited ${count}/? R10 scopes this session`;
    if (typeof document === 'undefined') return;
    const strip = document.getElementById('map-h3-nearby-status');
    const progressElement = strip?.querySelector?.('[data-h3-strip-progress]');
    if (progressElement) progressElement.textContent = progress;
    const panel = document.getElementById('map-h3-diagnostics');
    const journey = panel?.querySelector?.('[data-h3-diag="journey"]');
    if (journey) journey.textContent = progress;
    const gap = panel?.querySelector?.('[data-h3-journey-gap]');
    if (gap) {
      gap.hidden = expected !== null;
      gap.textContent = expected === null
        ? 'Server contract gap: district_r10s is missing; visited-scope denominator is unavailable.'
        : '';
    }
  }

  _updateH3ScopeDiagnostics(status = null, scope = null) {
    if (typeof document === 'undefined') return;
    const panel = document.getElementById('map-h3-diagnostics');
    if (!panel || panel.hidden === true) return;
    const rawScope = scope || this.mapVisualState?.map_meta?.h3_scope || {};
    const set = (key, value) => {
      const el = panel.querySelector(`[data-h3-diag="${key}"]`);
      if (el) el.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
    };
    const states = Array.isArray(status?.districtStates) ? status.districtStates : [];
    const firstDistrict = states[0] || {};
    set('r10', rawScope.district_r10 ?? status?.h3_r10 ?? firstDistrict.h3_r10 ?? firstDistrict.district ?? '');
    set('chunk', rawScope.h3_chunk_res11 ?? status?.h3_chunk_res11 ?? '');
    set('source', status?.source ?? firstDistrict.source ?? rawScope.source_id ?? '');
    set('version', status?.version ?? firstDistrict.version ?? rawScope.source_version_id ?? '');
    set('job', status?.job ?? firstDistrict.job ?? rawScope.job_key ?? '');
    const render = this.canvas?.app?.getRenderStats?.() || this.canvas?.getRenderStats?.() || null;
    set('render', render ? `${render.districtCount ?? 0} districts / ${render.hexCount ?? 0} cells / ${render.chunkCount ?? 0} chunks` : '');
    set('render-counts', render ? `${render.renderedRoomCount ?? '—'} rooms / ${render.hexCount ?? 0} cells` : '');
    set('evicted', render ? `${render.evictedCount ?? 0} · R10 +1 ring threshold` : '');
    this._renderH3JourneyProgress?.(rawScope);
    const eventList = panel.querySelector('[data-h3-events]');
    if (eventList && this._h3RecentEvents?.length && eventList.children?.length === 0) {
      this._h3RecentEvents.forEach((item) => {
        const row = document.createElement('li');
        row.textContent = `${item.at} · ${item.text}`;
        eventList.appendChild(row);
      });
    }
  }

  _movePlayerToHex(q, r, roomHex = null) {
    const actor = this.findLaunchPlayerEntity();
    const activeRoomId = String(this.resolveActiveRoomId() || '').trim();
    const actorRoomId = String(
      actor?.dcStatePayload?.placement?.room_id
      || actor?.dcStatePayload?.state?.placement?.room_id
      || ''
    ).trim();
    const canMoveActor = this.canMoveEntityOnMap(actor);
    console.info('[GameShell] click movement trace', {
      stage: 'exploration-eligibility',
      actor: actor?.id || null,
      actorRef: actor ? this.getEntityInstanceRef(actor) : null,
      actorRoomId,
      activeRoomId,
      entityType: actor?.dcEntityType || actor?.getComponent?.('IdentityComponent')?.entityType || null,
      launchCharacterId: this.resolveLaunchCharacterStateId?.() || null,
      actorCharacterId: actor ? this.getEntityCharacterId(actor) : null,
      liveCombat: this.isLiveCombatEncounterActive(),
      canMoveActor,
    });
    if (!canMoveActor) {
      this.bus.emit('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: 'The player actor is unavailable or cannot be moved.',
      });
      return;
    }
    void this.moveEntityWithinRoom(actor, activeRoomId, q, r, roomHex);
  }

  _bindMapControls() {
    this._domUnsubs.forEach((fn) => fn());
    this._domUnsubs = [];

    const bindClick = (id, handler) => {
      const element = document.getElementById(id);
      if (!element) {
        return;
      }
      element.addEventListener('click', handler);
      this._domUnsubs.push(() => element.removeEventListener('click', handler));
    };

    bindClick('toggle-coordinates', () => {
      const enabled = !Boolean(this._getStateValue('showCoordinates'));
      this._setStateValue('showCoordinates', enabled);
      this.bus?.emit('canvas:coordinates-toggled', { enabled });
    });

    bindClick('toggle-grid', () => {
      const enabled = !Boolean(this._getStateValue('showGrid'));
      this._setStateValue('showGrid', enabled);
      this.bus?.emit('canvas:grid-toggled', { enabled });
    });

    bindClick('toggle-fog', () => {
      const enabled = !Boolean(this._getStateValue('showFog'));
      this._setStateValue('showFog', enabled);
      this.bus?.emit('canvas:fog-toggled', { enabled });
    });

    bindClick('reset-view', () => {
      this.bus?.emit('canvas:reset-view');
      this._followPlayer = true;
      this._focusPlayer();
    });

    bindClick('refocus-player', () => {
      this._followPlayer = true;
      if (!this._focusPlayer()) {
        this.bus?.emit('chat:system-message', {
          speaker: 'System',
          kind: 'error',
          text: 'Unable to focus the map: the player position is unavailable.',
        });
      }
    });

    bindClick('generate-districts', () => {
      void this._generateClosestUngeneratedDistrict?.();
    });
    bindClick('switch-map-level-lower', () => {
      void this._switchSharedH14Level?.('lower');
    });
    bindClick('switch-map-level-upper', () => {
      void this._switchSharedH14Level?.('upper');
    });
    this._syncGenerateDistrictsButton?.();

    this._bindRightDragPan();
    this._bindCanvasResizeObserver();
    if (typeof this._bindH3ScopeStripControls === 'function') {
      this._bindH3ScopeStripControls();
    }

    const onKeydown = (event) => {
      if (event.key === 'Escape') {
        if (this._targetPickSession) {
          this._clearTargetPickSession('escape');
        }
        return;
      }
      const directions = {
        q: [-1, 0],
        w: [0, -1],
        e: [1, -1],
        a: [-1, 1],
        s: [0, 1],
        d: [1, 0],
      };
      const direction = directions[String(event.key).toLowerCase()];
      const mapPanel = this.container.querySelector('#game-panel-map');
      const target = event.target;
      if (!direction || event.defaultPrevented || event.repeat || event.isComposing
        || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
        || target?.isContentEditable || target?.closest?.('input, textarea, select, [contenteditable="true"], [role="textbox"]')
        || !mapPanel || mapPanel.hidden || this._targetPickSession || this.isLiveCombatEncounterActive()) {
        return;
      }
      event.preventDefault();
      if (this.canvas?.app?.currentDisplayResolution !== 14) {
        this.bus.emit('chat:system-message', {
          speaker: 'System', kind: 'error', text: 'Switch to Tactical (r14) to move the player.',
        });
        return;
      }
      const position = this.findLaunchPlayerEntity()?.getComponent?.('PositionComponent');
      if (!position || !Number.isInteger(position.q) || !Number.isInteger(position.r)) {
        this.bus.emit('chat:system-message', {
          speaker: 'System', kind: 'error', text: 'The player position is unavailable.',
        });
        return;
      }
      const q = position.q + direction[0];
      const r = position.r + direction[1];
      const hex = this.canvas?.app?.findHexByCoords(q, r);
      // Always submit H3 moves; whether a district exists is decided by the
      // server's h3_scope status, never by client-side hex presence.
      this._movePlayerToHex(q, r, hex?.roomHexData ?? null);
    };
    window.addEventListener('keydown', onKeydown);
    this._domUnsubs.push(() => window.removeEventListener('keydown', onKeydown));
  }

  _bindInteractionEvents() {
    this._busUnsubs.forEach((fn) => fn());
    this._busUnsubs = [];

    this._busUnsubs.push(
      this.bus.on('map:h3-stage-event', (event) => this._recordH3StageEvent(event)),
      this.bus.on('canvas:hex-contextmenu', ({ q, r, clientX, clientY } = {}) => {
        if (!Number.isFinite(Number(q)) || !Number.isFinite(Number(r))) return;
        if (!this._isExploredWaypoint(Number(q), Number(r))) {
          this._rejectInvalidWaypoint(Number(q), Number(r), 'Unexplored hexes are not valid targets.');
          return;
        }
        this.setSelectedHex(Number(q), Number(r), { emitDetails: false });
        this._showHexContextMenuForHex(Number(q), Number(r), {
          clientX: Number(clientX),
          clientY: Number(clientY),
          hasOccupants: this.getEntitiesAtHex(Number(q), Number(r)).length > 0,
        });
      }),
      this.bus.on('canvas:pan-started', () => {
        this._followPlayer = false;
        this._hideHexContextMenu();
      }),
      this.bus.on('entity:moved', ({ entity } = {}) => {
        const player = this.findLaunchPlayerEntity();
        if (this._actorMovesPending?.size === 0
          && this._followPlayer
          && player
          && entity?.id === player.id) {
          this._focusPlayer();
        }
      }),
      this.bus.on('canvas:actor-motion', ({ entity } = {}) => {
        const player = this.findLaunchPlayerEntity();
        if (this._followPlayer && player && entity?.id === player.id) this._focusPlayer();
        this._syncSharedH14LevelButton?.();
      }),
      this.bus.on('room:entities-changed', () => {
        if (this._followPlayer) this._focusPlayer();
      }),
      this.bus.on('canvas:grid-rendered', () => {
        if (this._followPlayer) this._focusPlayer(this._pendingFocusH3 || '');
      }),
      this.bus.on('map:scope-refresh-pending', ({ pending } = {}) => {
        if (!pending && this._followPlayer) this._focusPlayer();
      }),
      this.bus.on('map:resolution-requested', ({ resolution } = {}) => {
        const requestedResolution = Number(resolution);
        const acceptedResolution = Number(this.mapVisualState?.map_meta?.h3_scope?.display_resolution || 14);
        if (![9, 14].includes(requestedResolution)) {
          this.bus.emit('map:resolution-rejected', {
            acceptedResolution,
            message: 'Only r14 Tactical and r9 District views are supported.',
          });
          return;
        }
        if (!this.mapVisualState?.map_meta?.h3_scope) {
          this.bus.emit('map:resolution-rejected', {
            acceptedResolution,
            message: 'This map does not provide an authorized H3 resolution view.',
          });
          return;
        }
        if (this._targetPickSession) {
          this.bus.emit('map:resolution-rejected', {
            acceptedResolution,
            message: 'Finish or cancel target selection before changing map resolution.',
          });
          return;
        }
        const requestSequence = (this._h3ResolutionRequestSequence || 0) + 1;
        this._h3ResolutionRequestSequence = requestSequence;
        const request = this.loadRuntimeStateBundle({
          map_id: this.dungeonData?.map_id || this.launchContext?.map_id,
          display_resolution: requestedResolution,
        });
        void request.then(() => {
          if (requestSequence !== this._h3ResolutionRequestSequence) {
            return;
          }
          const status = this.container.querySelector('[data-status="map-resolution"]');
          if (status) {
            status.textContent = requestedResolution === 9
              ? 'Showing District view (r9).'
              : 'Showing Tactical view (r14); neighboring cells are shaded.';
          }
        }).catch((error) => {
          this._encounterHydrationReady = false;
          if (requestSequence !== this._h3ResolutionRequestSequence) {
            return;
          }
          const currentAcceptedResolution = Number(
            this.mapVisualState?.map_meta?.h3_scope?.display_resolution || acceptedResolution,
          );
          const message = this._nativeScopeRefreshPending
            ? 'Unable to load the requested resolution; the current map remains available. Change resolution to retry.'
            : `Unable to load requested map resolution; still showing r${currentAcceptedResolution}.`;
          this.bus.emit('map:resolution-rejected', {
            acceptedResolution: currentAcceptedResolution,
            message,
          });
          this.bus.emit('chat:system-message', { speaker: 'System', kind: 'error', text: message });
          const status = this.container.querySelector('[data-status="map-resolution"]');
          if (status) {
            status.textContent = message;
          }
          console.error('[GameShell] H3 display resolution request failed:', error);
        });
      }),

      this.bus.on('runtime:state-committed', ({ snapshot, syncHealth } = {}) => {
        this._syncEncounterPlacementsFromRuntimeSnapshot(snapshot);
        this._syncSharedH14LevelButton?.();
        this._applyRuntimeSyncHealth(
          syncHealth || this._getStateValue('runtimeSyncHealth') || 'healthy',
          { snapshot },
        );
        this._reportPanelRendersForCommittedSnapshot(snapshot?.snapshotId || null);
      }),

      this.bus.on('canvas:district-selected', () => {
        if (this._h3ScopeStatus && this._h3ScopeStatus.status !== 'ready') {
          return;
        }
        const status = this.container.querySelector('[data-status="map-resolution"]');
        if (status) {
          status.textContent = 'District view is for overview. Switch to Tactical (r14) to move or pick a tactical target.';
        }
      }),

      this.bus.on('runtime:sync-health-changed', ({ syncHealth, reason } = {}) => {
        this._applyRuntimeSyncHealth(syncHealth || 'healthy', { reason });
      }),

      this.bus.on('hex:hovered', ({ q, r } = {}) => {
        this._setStateValue('hoveredHex', Number.isFinite(Number(q)) && Number.isFinite(Number(r)) ? { q: Number(q), r: Number(r) } : null);
        this.bus.emit('hex:details', this.getHexDetail(q, r));
      }),

      this.bus.on('hex:out', () => {
        this._setStateValue('hoveredHex', null);
      }),

      this.bus.on('hex:door-clicked', ({ button = 0, roomHex = null } = {}) => {
        if (Number(button) !== 0 || this._targetPickSession
          || roomHex?.is_visible === false) {
          return;
        }
        if (!this._isExploredWaypoint(Number(roomHex?.q), Number(roomHex?.r))) {
          this._rejectInvalidWaypoint(Number(roomHex?.q), Number(roomHex?.r), 'Unexplored doors are not valid targets.');
          return;
        }
        const doors = Array.isArray(roomHex?.objects)
          ? roomHex.objects.filter((object) => object?.category === 'door')
          : [];
        if (doors.length === 1) {
          void this.toggleHexDoorObject(doors[0]);
        }
      }),

      this.bus.on('hex:clicked', ({ q, r, button = 0, clientX = null, clientY = null, entities = [], roomHex = null } = {}) => {
        console.info('[GameShell] click movement trace', {
          stage: 'received',
          q,
          r,
          button: Number(button),
          h3: roomHex?.hex_id || roomHex?.h3_index_res14 || roomHex?.h3_index || null,
          passive: roomHex?.h3_scope_passive === true,
          visible: roomHex?.is_visible !== false,
          entityCount: Array.isArray(entities) ? entities.length : 0,
          targetPick: Boolean(this._targetPickSession),
          liveCombat: this.isLiveCombatEncounterActive(),
        });
        if (!Number.isFinite(Number(q)) || !Number.isFinite(Number(r))) {
          return;
        }
        if (!this._isExploredWaypoint(Number(q), Number(r))) {
          this._rejectInvalidWaypoint(Number(q), Number(r), 'Unexplored hexes are not valid waypoints.');
          return;
        }

        if (roomHex?.h3_scope_passive && this._targetPickSession) {
          return;
        }

        if (this._targetPickSession && Number(button) !== 2) {
          const consumed = this._handleTargetPickHexClick(Number(q), Number(r), entities);
          if (consumed) {
            return;
          }
        }

        const hexEntities = roomHex?.h3_scope_passive
          ? []
          : (Array.isArray(entities) ? entities : this.getEntitiesAtHex(q, r));
        if (Number(button) === 2) {
          this.setSelectedHex(q, r, { emitDetails: false });
          this._showHexContextMenuForHex(Number(q), Number(r), {
            clientX: Number(clientX),
            clientY: Number(clientY),
            hasOccupants: hexEntities.length > 0,
          });
          return;
        }
        this._hideHexContextMenu();

        const hex = roomHex || this.getActiveRoomHex?.(q, r);
        console.info('[GameShell] click movement trace', {
          stage: 'resolved',
          q: Number(q),
          r: Number(r),
          h3: hex?.hex_id || hex?.h3_index_res14 || hex?.h3_index || null,
          doorCount: Array.isArray(hex?.objects)
            ? hex.objects.filter((object) => object?.category === 'door').length
            : 0,
          occupantCount: hexEntities.length,
        });
        const doors = Array.isArray(hex?.objects)
          ? hex.objects.filter((object) => object?.category === 'door')
          : [];
        if (doors.length === 1) {
          void this.toggleHexDoorObject(doors[0]);
          return;
        }

        if (Number(button) === 0 && !this._targetPickSession
          && hexEntities.length === 0
          && (hex?.is_visible !== false || roomHex?.h3_scope_passive === true)) {
          if (this.isLiveCombatEncounterActive()) {
            const actor = this.findLaunchPlayerEntity?.() || null;
            const position = actor?.getComponent?.('PositionComponent') || null;
            const distance = position && this.movementSystem?.hexDistance
              ? this.movementSystem.hexDistance(
                Number(position.q),
                Number(position.r),
                Number(q),
                Number(r),
              )
              : 2;
            const actionType = distance === 1 ? 'step' : 'stride';
            console.info('[GameShell] click movement trace', {
              stage: 'dispatch-combat',
              actionType,
              targetH3: hex?.hex_id || hex?.h3_index_res14 || hex?.h3_index || null,
            });
            void this._executeHexMovementAction(actionType, Number(q), Number(r), hex);
          }
          else {
            console.info('[GameShell] click movement trace', {
              stage: 'dispatch-exploration',
              targetH3: hex?.hex_id || hex?.h3_index_res14 || hex?.h3_index || null,
            });
            this._movePlayerToHex(Number(q), Number(r), hex ?? null);
          }
          return;
        }

        this.setSelectedHex(q, r, { emitDetails: false });
        if (hexEntities.length === 1) {
          this.selectEntity(hexEntities[0]);
        } else if (hexEntities.length > 1) {
          const selectedEntityId = this._getStateValue('selectedEntity')?.id || null;
          const occupants = hexEntities.map((entity) => ({
            entityId: entity.id,
            name: _getEntityDisplayName(entity),
            typeLabel: String(entity.getComponent?.('IdentityComponent')?.entityType || entity?.dcEntityType || 'entity'),
            teamLabel: entity.getComponent?.('CombatComponent')?.team || null,
            canSelect: true,
            isSelected: selectedEntityId === entity.id,
          }));
          this.bus.emit('hex:contents', {
            q: Number(q),
            r: Number(r),
            occupants,
            onChoose: (entityId) => this.selectEntity(entityId),
          });
        } else {
          this.deselectEntity();
        }

        this.bus.emit('hex:details', this.getHexDetail(q, r));
      }),
    );
  }

  activateGameShellTab(tabId = '') {
    const requestedTab = String(tabId || '').trim();
    if (!requestedTab) {
      return;
    }
    const shell = this.container?.closest?.('[data-game-shell]')
      || this.container?.querySelector?.('[data-game-shell]')
      || (typeof document !== 'undefined' ? document.querySelector('[data-game-shell]') : null)
      || null;
    if (!(shell instanceof HTMLElement)) {
      return;
    }
    shell.dispatchEvent(new CustomEvent('dungeoncrawler:activate-tab', {
      detail: { tabId: requestedTab },
    }));
  }

  _cloneActionButtonForTargetPick(button) {
    return this.targetPickController?.cloneActionButtonForTargetPick(button);
  }

  _normalizeTargetPickKindsForAction(actionKey = '', button = null) {
    return this.targetPickController?.normalizeTargetPickKindsForAction(actionKey, button);
  }

  _setTargetPickOverlay(active = false, promptLabel = 'Pick target') {
    this.targetPickController?.setTargetPickOverlay(active, promptLabel);
  }

  _clearTargetPickSession(reason = 'cleared') {
    this.targetPickController?.clearTargetPickSession(reason);
  }

  _beginTargetPickSession({ actionKey = '', button = null, promptLabel = '' } = {}) {
    if (Number(this.mapVisualState?.map_meta?.h3_scope?.display_resolution || 14) === 9) {
      const message = 'District view is for overview. Switch to Tactical (r14) to pick a target.';
      const status = this.container.querySelector('[data-status="map-resolution"]');
      if (status) {
        status.textContent = message;
      }
      this.bus?.emit('chat:system-message', { speaker: 'System', kind: 'info', text: message });
      return;
    }
    this.targetPickController?.beginTargetPickSession({ actionKey, button, promptLabel });
  }

  _resolveTargetPickActorRef(button = null) {
    return this.targetPickController?.resolveTargetPickActorRef(button);
  }

  _resolveEntityByInstanceRef(actorRef = '') {
    return this.targetPickController?.resolveEntityByInstanceRef(actorRef);
  }

  _isHostileEntityTarget(entity, actorEntity) {
    return this.targetPickController?.isHostileEntityTarget(entity, actorEntity);
  }

  _isAllyEntityTarget(entity, actorEntity) {
    return this.targetPickController?.isAllyEntityTarget(entity, actorEntity);
  }

  _resolvePrimaryHexEntity(q, r, provided = []) {
    return this.targetPickController?.resolvePrimaryHexEntity(q, r, provided);
  }

  _handleTargetPickHexClick(q, r, providedEntities = []) {
    return this.targetPickController?.handleTargetPickHexClick(q, r, providedEntities);
  }

  _appendTargetPickSelection(session, selection) {
    return this.targetPickController?.appendTargetPickSelection(session, selection);
  }

  _applyLegacySelectionDataset(button, selection) {
    this.targetPickController?.applyLegacySelectionDataset(button, selection);
  }

  /**
   * Create game systems and wire them to the bus.
   * Phase 4–8 fill these in; stubs safe for now.
   * @private
   */
  _initSystems() {
    const stateManager = this._buildStateManagerShim();
    this.systems.navigation = new NavigationSystem(this, this.bus);
    this.systems.navigation.init(this.dungeonData, stateManager);

    this.systems.encounter = new EncounterSystem(this, this.bus);
    this.systems.encounter.init(this.dungeonData, stateManager);

    this.systems.automation = new PlayerAutomation(this, this.bus);
    this.systems.automation.init(this.dungeonData, stateManager);

    this.systems.quest = new QuestSystem(this, this.bus);
    this.systems.quest.init();
  }

  /**
   * Build a lightweight shim that satisfies the `stateManager.hexmap` interface
   * used by ported panel methods. Returns an object with the most-used accessors.
   * Missing methods degrade gracefully via optional chaining at call sites.
   * @private
   */
  _buildHexmapShim() {
    if (this._hexmapShim) {
      return this._hexmapShim;
    }

    const shell = this;
    const resolveRuntimeCharacterId = () => Number(
      shell.launchCharacter?.id
      || shell.launchContext?.character_id
      || 0
    ) || null;
    const resolveRuntimeInstanceId = () => {
      const explicitInstanceId = String(
        shell.launchCharacter?.instanceId
        || shell.launchCharacter?.instance_id
        || ''
      ).trim();
      if (explicitInstanceId) {
        return explicitInstanceId;
      }

      const campaignId = Number(shell.launchContext?.campaign_id || 0) || null;
      const canonicalCharacterId = Number(
        shell.launchCharacter?.sheet_character_id
        || shell.launchCharacter?.character_id
        || shell.launchContext?.character_id
        || 0
      ) || null;
      return campaignId && canonicalCharacterId ? `pc-${campaignId}-${canonicalCharacterId}` : null;
    };
    this._hexmapShim = {
      // Core resolution
      resolveCampaignId:   () => shell.resolveCampaignId(),
      resolveActiveRoomId: () => shell.resolveActiveRoomId(),
      resolveLaunchCharacterStateId: resolveRuntimeCharacterId,
      resolveLaunchCharacterRuntimeContext: () => shell.resolveLaunchCharacterRuntimeContext(),
      findLaunchPlayerEntity: () => shell.findLaunchPlayerEntity(),
      selectEntity: (entityOrId) => shell.selectEntity(entityOrId),
      deselectEntity: () => shell.deselectEntity(),
      setActiveRoom: (roomId) => shell.setActiveRoom(roomId),
      updateLaunchLocationContext: (roomId, q, r) => shell.updateLaunchLocationContext(roomId, q, r),
      persistLaunchLocationContext: (roomId, q, r, entityRef = null) => shell.persistLaunchLocationContext(roomId, q, r, entityRef),
      loadCharacterFromApi: (characterId) => shell.loadCharacterFromApi(characterId),
      syncLaunchCharacterRuntimeFromEntity: (entity) => shell.syncLaunchCharacterRuntimeFromEntity(entity),
      // Data refs (live values via getters for freshness)
      get dungeonData()    { return shell.dungeonData; },
      get launchContext()  { return shell.launchContext; },
      get characterData()  { return shell.launchCharacter; },
      get launchCharacter(){ return shell.launchCharacter; },
      get entityManager()  { return shell.entityManager; },
      get movementSystem() { return shell.movementSystem; },
      get combatSystem()   { return shell.combatSystem; },
      get turnManagementSystem() { return shell.turnManagementSystem; },
      get gameCoordinator() { return shell.gameCoordinator; },
      get bus() { return shell.bus; },
      // Occupant queries
      hasVisualOccupants:  () => shell.hasVisualOccupants(),
      getVisualOccupants:  () => shell.getVisualOccupants(),
      getVisualActorRoster: () => shell.getVisualActorRoster(),
      getActiveRoomActorRoster: (roomId = null) => shell.getActiveRoomActorRoster(roomId),
      getVisualRooms:      () => shell.getVisualRooms(),
      getPresentationObjectDefinitions: () => shell.getPresentationObjectDefinitions(),
      getVisualConnections: () => shell.getVisualConnections(),
      parseVisualHexId:    (hexId) => shell.parseVisualHexId(hexId),
      getConnectionRoomId: (connection, side) => shell.getConnectionRoomId(connection, side),
      getConnectionHex:    (connection, side) => shell.getConnectionHex(connection, side),
      getActiveRoomData:   () => shell.getActiveRoomData(),
      getActiveRoomHex:    (q, r) => shell.getActiveRoomHex(q, r),
      getEntitiesAtHex:    (q, r) => shell.getEntitiesAtHex(q, r),
      buildActiveRoomOccupantSummary: () => shell.buildActiveRoomOccupantSummary(),
      isVisualOccupantVisible: (occupant) => shell.isVisualOccupantVisible(occupant),
      getObjectDefinition: (contentId) => shell.getObjectDefinition(contentId),
      getObstacleMobilityAtHex: (q, r) => shell.getObstacleMobilityAtHex(q, r),
      spriteService: shell.spriteService,
      // Entity interaction
      // Navigation / automation stubs
      resolveNavigationCapabilities: (roomId) => shell.resolveNavigationCapabilities(roomId),
      resolveNavigationCapabilityAtHex: (q, r) => shell.resolveNavigationCapabilityAtHex(q, r),
      getPlayerAutomationState:      () => null,
      buildPlayerAutomationProfile:  () => ({ character_id: resolveRuntimeCharacterId() }),
      startPlayerAutomation:         () => {},
      stopPlayerAutomation:          () => {},
      // Combat
      startCombat:         () => shell.systems.encounter?.startCombat?.(),
      endCombat:           () => shell.systems.encounter?.endCombat?.(),
      endTurn:             () => shell.systems.encounter?.endCurrentTurn?.(),
      getHostileTargets:   (actor) => shell.getHostileTargets(actor),
      hasLineOfSight:      (fromQ, fromR, toQ, toR) => shell.hasLineOfSight(fromQ, fromR, toQ, toR),
      performCombatAction: (options) => shell.performCombatAction(options),
      applyQuestUpdates: (questUpdates = []) => shell.applyQuestUpdates(questUpdates),
      refreshQuestJournalFromApi: () => shell.refreshQuestJournalFromApi(),
      // Inner stateManager.get used by ActionRailPanel
      stateManager: {
        get: (key) => shell._getStateValue(key),
        set: (key, value) => shell._setStateValue(key, value),
      },
    };

    return this._hexmapShim;
  }

  _buildStateManagerShim() {
    if (this._stateManagerShim) {
      return this._stateManagerShim;
    }

    const shell = this;
    this._stateManagerShim = {
      hexmap: this._buildHexmapShim(),
      get(key) {
        return shell._getStateValue(key);
      },
      set(key, value) {
        return shell._setStateValue(key, value);
      },
      // Shared runtime-snapshot projection mechanism. Tabs read the one
      // committed snapshot id and report the snapshot they actually rendered
      // through this single owner instead of holding panel-local authority.
      getCommittedSnapshotId() {
        return shell._getStateValue('runtimeSnapshotId');
      },
      reportRenderedSnapshot(panelName, snapshotId) {
        shell.gameCoordinator?.notePanelRender?.(panelName, snapshotId);
      },
      isGameplayMutationBlockedBySync() {
        return shell.isGameplayMutationBlockedBySync();
      },
      guardGameplayMutation(actionLabel) {
        return shell.guardGameplayMutation(actionLabel);
      },
    };

    return this._stateManagerShim;
  }

  _getStateValue(key) {
    switch (key) {
      case 'activeRoomId':
        return this.resolveActiveRoomId();
      default:
        return this.state?.[key] ?? null;
    }
  }

  _setStateValue(key, value) {
    if (!this.state || typeof this.state !== 'object') {
      this.reset();
    }
    this.state[key] = value;
    return value;
  }

  /**
   * Create panels and wire them to the bus.
   * Phase 4–9 fill these in; stubs safe for now.
   * @private
   */
  _initPanels() {
    const c = this.container;
    const bus = this.bus;
    const panel = (sel) => {
      // querySelector only searches descendants; also check if container itself matches
      const el = c.querySelector(sel) ?? (c.matches?.(sel) ? c : null);
      if (!el) console.warn('[GameShell] panel container NOT FOUND:', sel);
      return el ?? c;
    };
    const stateManager = this._buildStateManagerShim();
    const hexmap = stateManager.hexmap;

    console.log('[GameShell] _initPanels start', { dungeonData: !!this.dungeonData, launchCharacter: !!this.launchCharacter });

    this.panels.merchant   = new MerchantPanel(panel('[data-panel="merchant"]'), bus);
    this.panels.combat     = new CombatPanel(panel('[data-panel="combat"]'), bus);
    this.panels.actionRail = new ActionRailPanel(panel('[data-panel="action-rail"]'), bus);
    this.panels.chat       = new ChatPanel(panel('[data-panel="chat"]'), bus);
    this.panels.quest      = new QuestPanel(panel('[data-panel="quest"]'), bus);
    this.panels.inventory  = new InventoryPanel(panel('[data-panel="inventory"]'), bus);
    this.panels.character  = new CharacterPanel(panel('[data-panel="character"]'), bus);
    this.panels.roomView   = new RoomViewPanel(panel('[data-panel="room-view"]'), bus);
    this.panels.status     = new StatusPanel(panel('[data-panel="status"]'), bus);

    this.panels.merchant.init(this.dungeonData, stateManager, this.panels.inventory);
    this.panels.actionRail.init(this.dungeonData, stateManager);
    this.panels.chat.init(this.dungeonData, stateManager);
    this.panels.inventory.init(this.dungeonData, stateManager);
    this.panels.character.init(this.dungeonData, stateManager);
    // Panels with no-arg init
    this.panels.combat.init(this.dungeonData, stateManager);
    this.panels.quest.init();
    this.panels.roomView.init(this.dungeonData, stateManager);
    this.panels.status.init();

    console.log('[GameShell] _initPanels complete');
  }

  /**
   * Tear down all sub-modules in reverse init order.
   * Called from Drupal.behaviors.hexMapV2.detach.
   */
  destroy() {
    this._nativeScopeDestroyed = true;
    if (this._h3ScopePollTimer) {
      globalThis.clearTimeout(this._h3ScopePollTimer);
      this._h3ScopePollTimer = null;
    }
    if (this._h3CountdownInterval) {
      globalThis.clearInterval(this._h3CountdownInterval);
      this._h3CountdownInterval = null;
    }
    this._runtimeStateRequestSequence = (this._runtimeStateRequestSequence || 0) + 1;
    this._clearTargetPickSession('destroy');
    if (this._tabChangedHandler) {
      window.removeEventListener('dungeoncrawler:game-shell-tab-changed', this._tabChangedHandler);
      this._tabChangedHandler = null;
    }
    if (this._authoritativeGameEventsHandler) {
      window.removeEventListener('dungeoncrawler:game-events', this._authoritativeGameEventsHandler);
      this._authoritativeGameEventsHandler = null;
    }

    this.fetchBridge?.destroy?.();
    this.fetchBridge = null;

    Object.values(this.panels).forEach((p) => p?.destroy?.());
    Object.values(this.systems).forEach((s) => s?.destroy?.());
    this._domUnsubs.forEach((fn) => fn());
    this._domUnsubs = [];
    this._busUnsubs.forEach((fn) => fn());
    this._busUnsubs = [];
    this._gameplayMapSyncSerial = (this._gameplayMapSyncSerial || 0) + 1;
    const mapController = this.mapController;
    this.mapController = null;
    this._mapAssetClient = null;
    this._lastGameplayMapSyncKey = '';
    if (mapController?.state === 'initialized') {
      mapController.dispose().catch((error) => {
        console.warn('[GameShell] map controller dispose failed', error);
      });
    }
    this.canvas?.input?.destroy?.();
    this.canvas?.fog?.destroy?.();
    this.canvas?.tokens?.destroy?.();
    this.canvas?.app?.destroy?.();
    this.gameCoordinator?.destroy?.();
    this.gameCoordinator = null;
    this.bus?.destroy?.();
    this._hideHexContextMenu();
    if (typeof this._hexContextMenuDismissHandler === 'function') {
      document.removeEventListener('pointerdown', this._hexContextMenuDismissHandler, true);
      this._hexContextMenuDismissHandler = null;
    }

    this._currentOccupants = [];
    this._merchantRequestTokens.clear();
    if (typeof this._spriteTextureReadyUnsub === 'function') {
      this._spriteTextureReadyUnsub();
      this._spriteTextureReadyUnsub = null;
    }
    if (this._tokenSpriteRefreshHandle) {
      window.clearTimeout(this._tokenSpriteRefreshHandle);
      this._tokenSpriteRefreshHandle = null;
    }
    this.entityManager = null;
    this.canvas = null;
    this.systems = {};
    this.panels = {};
    this.bus = null;
  }

  _ensureHexContextMenu() {
    if (this._hexContextMenuEl && this._hexContextMenuEl.isConnected) {
      return this._hexContextMenuEl;
    }
    const menu = document.createElement('div');
    menu.className = 'hexmap-context-menu';
    menu.hidden = true;
    menu.setAttribute('role', 'menu');
    menu.setAttribute('aria-label', 'Hex actions');
    this.container.appendChild(menu);
    this._hexContextMenuEl = menu;

    if (typeof this._hexContextMenuDismissHandler !== 'function') {
      this._hexContextMenuDismissHandler = (event) => {
        const root = this._hexContextMenuEl;
        if (!root || root.hidden) {
          return;
        }
        if (event?.target instanceof Node && root.contains(event.target)) {
          return;
        }
        this._hideHexContextMenu();
      };
      document.addEventListener('pointerdown', this._hexContextMenuDismissHandler, true);
    }

    return menu;
  }

  _hideHexContextMenu() {
    if (!this._hexContextMenuEl) {
      return;
    }
    this._hexContextMenuEl.hidden = true;
    this._hexContextMenuEl.innerHTML = '';
  }

  _isExploredWaypoint(q, r) {
    const fog = this.canvas?.fog;
    return typeof fog?.isExploredAtHex === 'function'
      ? fog.isExploredAtHex(q, r)
      : false;
  }

  _rejectInvalidWaypoint(q, r, reason = 'Invalid waypoint.') {
    this.canvas?.app?.showInvalidWaypoint?.(q, r);
    this.bus?.emit?.('map:invalid-waypoint', { q, r, reason });
    console.debug('[GameShell] movement invalid waypoint', { q, r, reason });
  }

  _resolveHexMovementOption(actionType, q, r) {
    const normalizedAction = String(actionType || '').trim().toLowerCase();
    const snapshot = this.gameCoordinator?.phaseManager?.getSnapshot?.() || {};
    const liveEncounterActive = Number(snapshot?.encounterId || 0) > 0;
    const availableActions = Array.isArray(snapshot?.availableActions) ? snapshot.availableActions : [];
    const actionAvailable = availableActions.includes(normalizedAction);
    const selectedActor = this._getStateValue('selectedEntity') || null;
    const actor = this.canMoveEntityOnMap(selectedActor)
      ? selectedActor
      : (this.findLaunchPlayerEntity?.() || null);
    const actorPos = actor?.getComponent?.('PositionComponent') || null;
    const movement = actor?.getComponent?.('MovementComponent') || null;
    const movementSystem = this.movementSystem || null;

    if (!actionAvailable) {
      return { available: false, reason: `${normalizedAction} is not available this turn.`, path: null, pathHexes: null, pathFeet: null };
    }
    if (!actor || !actorPos || !movement || !movementSystem) {
      return { available: false, reason: 'Movement context is unavailable.', path: null, pathHexes: null, pathFeet: null };
    }

    const occupants = this.getEntitiesAtHex(q, r);
    if (Array.isArray(occupants) && occupants.length > 0) {
      return { available: false, reason: 'Destination hex is occupied.', path: null, pathHexes: null, pathFeet: null };
    }

    const movementRemaining = Number(movement?.movementRemaining);
    const movementSpeed = Number(movement?.movementSpeed ?? movement?.movementRemaining);
    const hexCost = Number(movement?.hexMovementCost || 5);
    const movementBudgetFeet = liveEncounterActive ? movementRemaining : movementSpeed;
    const maxHexes = Number.isFinite(movementBudgetFeet) && Number.isFinite(hexCost) && hexCost > 0
      ? Math.floor(Math.max(0, movementBudgetFeet) / hexCost)
      : 0;

    const path = movementSystem.findPath(
      Number(actorPos.q),
      Number(actorPos.r),
      Number(q),
      Number(r),
      Math.max(0, maxHexes),
    );
    const pathHexes = Array.isArray(path) ? Math.max(0, path.length - 1) : null;
    const pathFeet = pathHexes !== null && Number.isFinite(hexCost) ? pathHexes * hexCost : null;

    if (!path || pathHexes === null) {
      return { available: false, reason: 'No reachable path within current movement range.', path, pathHexes, pathFeet };
    }
    if (normalizedAction === 'step' && pathHexes !== 1) {
      return { available: false, reason: 'Step requires a destination exactly 1 hex away.', path, pathHexes, pathFeet };
    }
    if (pathHexes < 1) {
      return { available: false, reason: 'Destination is your current hex.', path, pathHexes, pathFeet };
    }

    return { available: true, reason: '', path, pathHexes, pathFeet };
  }

  _resolveHexOrientOption(q, r) {
    const selectedActor = this._getStateValue('selectedEntity') || null;
    const actor = this.canMoveEntityOnMap(selectedActor)
      ? selectedActor
      : (this.findLaunchPlayerEntity?.() || null);
    const position = actor?.getComponent?.('PositionComponent') || null;
    if (!actor || !position) {
      return { available: false, reason: 'Actor position is unavailable.', facing: null, orientation: '' };
    }
    const actorLevel = Number(
      actor?.placement?.level_id
      ?? actor?.dcStatePayload?.placement?.level_id
      ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
    );
    const viewedLevel = Number(
      this._viewedLevelId
      ?? this.mapVisualState?.map_meta?.h3_scope?.viewed_level_id
      ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
    );
    if (Number.isInteger(actorLevel) && Number.isInteger(viewedLevel) && actorLevel !== viewedLevel) {
      return { available: false, reason: 'Return to the actor level before orienting.', facing: null, orientation: '' };
    }
    const facing = this._facingForMovementDelta(
      Number(q) - Number(position.q),
      Number(r) - Number(position.r),
    );
    if (!Number.isInteger(facing)) {
      return { available: false, reason: 'Choose an adjacent hex to orient toward.', facing: null, orientation: '' };
    }
    return {
      available: true,
      reason: '',
      facing,
      orientation: this._orientationForFacing(facing),
    };
  }

  async _executeHexOrientation(q, r) {
    const option = this._resolveHexOrientOption(q, r);
    if (!option.available) return false;
    const actor = this._getStateValue('selectedEntity') || this.findLaunchPlayerEntity?.();
    if (!this.canMoveEntityOnMap(actor)) return false;
    const position = actor?.getComponent?.('PositionComponent') || null;
    const campaignId = this.resolveCampaignId();
    const actorId = this.getEntityInstanceRef(actor);
    const h3 = String(this.getEntityH3?.(actor) || '').trim().toLowerCase();
    if (!position || !campaignId || !actorId || !h3) return false;
    const previousRender = actor?.getComponent?.('RenderComponent');
    const previousOrientation = String(previousRender?.orientation || '').trim();
    const previousFacing = Number(
      actor?.placement?.facing
      ?? actor?.dcStatePayload?.placement?.facing
      ?? 0
    );
    this._hideHexContextMenu();
    this.applyLocalEntityPlacement(
      actor,
      String(this.resolveActiveRoomId() || ''),
      Number(position.q),
      Number(position.r),
      h3,
      {
        suppressNativeMovementRefresh: true,
        levelId: Number(actor?.placement?.level_id ?? this.mapVisualState?.map_meta?.h3_scope?.level_id),
        facing: option.facing,
        orientation: option.orientation,
      },
    );
    try {
      const response = await fetch(`/api/campaign/${campaignId}/entity/${encodeURIComponent(actorId)}/move`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
          moveId: globalThis.crypto?.randomUUID?.()
            || `orient-${Date.now()}-${Math.random().toString(16).slice(2)}`,
          actorId,
          targetH3: h3,
          path: [h3],
          path_steps: [{
            h14: h3,
            levelId: Number(actor?.placement?.level_id ?? this.mapVisualState?.map_meta?.h3_scope?.level_id),
            worldId: String(this.mapVisualState?.map_meta?.h3_scope?.world_id || '').trim(),
          }],
          facing: option.facing,
          orientation: option.orientation,
        }),
      });
      const payload = await response.json().catch(() => null);
      if (!response.ok || !payload?.success) {
        throw new Error(payload?.error || payload?.message || 'Unable to orient the actor.');
      }
      return true;
    }
    catch (error) {
      this.applyLocalEntityPlacement(
        actor,
        String(this.resolveActiveRoomId() || ''),
        Number(position.q),
        Number(position.r),
        h3,
        {
          suppressNativeMovementRefresh: true,
          facing: Number.isInteger(previousFacing) ? previousFacing : 0,
          orientation: previousOrientation || this._orientationForFacing(previousFacing),
        },
      );
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: error?.message || 'Unable to orient the actor.',
      });
      return false;
    }
  }

  async _executeHexMovementAction(actionType, q, r, clickedHex = null) {
    if (this.isLiveCombatEncounterActive()) {
      const targetHex = clickedHex || this.getActiveRoomHex(Number(q), Number(r));
      const targetH3 = String(
        targetHex?.hex_id
        || targetHex?.h3_index_res14
        || targetHex?.h3_index
        || ''
      ).trim().toLowerCase();
      const selectedActor = this._getStateValue('selectedEntity') || null;
      const actor = this.canMoveEntityOnMap(selectedActor)
        ? selectedActor
        : (this.findLaunchPlayerEntity?.() || null);
      if (!actor || !targetH3 || !this.canMoveEntityOnMap(actor)) {
        console.info('[GameShell] click movement trace', {
          stage: 'combat-blocked',
          actor: actor?.id || null,
          targetH3: targetH3 || null,
          canMoveActor: Boolean(actor && this.canMoveEntityOnMap(actor)),
          refreshPending: this._nativeScopeRefreshPending === true,
        });
        return;
      }
      this._hideHexContextMenu();
      const actorPosition = actor?.getComponent?.('PositionComponent') || null;
      const movement = actor?.getComponent?.('MovementComponent') || null;
      const path = actorPosition && this.movementSystem?.findPath
        ? this.movementSystem.findPath(
          Number(actorPosition.q),
          Number(actorPosition.r),
          Number(q),
          Number(r),
          64,
        )
        : null;
      const distanceFt = Array.isArray(path)
        ? Math.max(0, path.length - 1) * Number(movement?.hexMovementCost || 5)
        : null;
      const result = await this.performCombatAction({
        actionType,
        actorId: actor.id,
        characterId: this.getEntityCharacterId(actor) || null,
        actionCost: 1,
        distanceFt,
        targetHex: {
          q: Number(q),
          r: Number(r),
          h3_index_res14: targetH3,
        },
      });
      console.info('[GameShell] click movement trace', {
        stage: 'combat-result',
        targetH3,
        success: result?.success === true,
        error: result?.error || null,
      });
      return;
    }

    const selectedActor = this._getStateValue('selectedEntity') || null;
    const actor = this.canMoveEntityOnMap(selectedActor)
      ? selectedActor
      : (this.findLaunchPlayerEntity?.() || null);
    this._hideHexContextMenu();
    if (!this.canMoveEntityOnMap(actor)) {
      return;
    }
    const roomId = String(this.resolveActiveRoomId() || '').trim();
    await this.moveEntityWithinRoom(actor, roomId, Number(q), Number(r), clickedHex);
  }

  _showHexContextMenuForHex(q, r, options = {}) {
    const menu = this._ensureHexContextMenu();
    const stride = this._resolveHexMovementOption('stride', q, r);
    const step = this._resolveHexMovementOption('step', q, r);
    const orient = this._resolveHexOrientOption(q, r);
    const canShowMovement = stride.available || step.available || !!stride.reason || !!step.reason;
    if (!canShowMovement && !orient.available) {
      this._hideHexContextMenu();
      return;
    }

    const renderButton = (label, actionType, state) => {
      const disabledAttr = state.available ? '' : ' disabled aria-disabled="true"';
      const meta = Number.isFinite(state.pathHexes)
        ? `<span class="hexmap-context-menu__item-meta">${state.pathHexes} hex${state.pathHexes === 1 ? '' : 'es'}${state.pathFeet !== null ? ` (${state.pathFeet} ft)` : ''}</span>`
        : '';
      return `
        <button type="button" class="hexmap-context-menu__item" data-hex-action="${actionType}"${disabledAttr}>
          <span class="hexmap-context-menu__item-label">${label}</span>
          ${meta}
          ${state.available ? '' : `<span class="hexmap-context-menu__item-reason">${state.reason || 'Unavailable'}</span>`}
        </button>
      `;
    };

    menu.innerHTML = `
      <div class="hexmap-context-menu__title">Hex ${q}, ${r}</div>
      ${renderButton('Move here (Stride)', 'stride', stride)}
      ${renderButton('Move carefully (Step)', 'step', step)}
      ${renderButton(`Orient ${orient.orientation.toUpperCase() || ''}`.trim(), 'orient', orient)}
    `;
    menu.hidden = false;

    const rect = this.container.getBoundingClientRect();
    const clientX = Number(options?.clientX);
    const clientY = Number(options?.clientY);
    const menuX = Number.isFinite(clientX) ? clientX - rect.left : 24;
    const menuY = Number.isFinite(clientY) ? clientY - rect.top : 24;
    menu.style.left = `${Math.max(8, menuX)}px`;
    menu.style.top = `${Math.max(8, menuY)}px`;

    menu.querySelectorAll('[data-hex-action]').forEach((node) => {
      node.addEventListener('click', async (event) => {
        const action = String(event.currentTarget?.getAttribute('data-hex-action') || '').trim();
        if (!action) {
          return;
        }
        if (action === 'orient') {
          await this._executeHexOrientation(q, r);
          return;
        }
        await this._executeHexMovementAction(action, q, r);
      });
    });
  }

  updateFullscreenViewportMetrics(container = null) {
    const target = container || document.getElementById('hexmap-container');
    if (!target) {
      return null;
    }

    const viewportHeight = Math.max(
      0,
      Math.round(
        window.visualViewport?.height
        || window.innerHeight
        || document.documentElement?.clientHeight
        || 0,
      ),
    );
    const tabs = target.querySelector('.game-shell__tabs');
    const headerHeight = tabs
      ? Math.max(0, Math.round(tabs.getBoundingClientRect().height))
      : 0;
    const bodyHeight = Math.max(0, viewportHeight - headerHeight - 16);

    target.style.setProperty('--dc-fullscreen-height', `${viewportHeight}px`);
    target.style.setProperty('--dc-fullscreen-header-height', `${headerHeight}px`);
    target.style.setProperty('--dc-fullscreen-body-height', `${bodyHeight}px`);
    target.dataset.fullscreenCompact = viewportHeight <= 820 ? 'true' : 'false';

    return {
      viewportHeight,
      headerHeight,
      bodyHeight,
    };
  }

  // --- ported from hexmap.js ---
  clearFullscreenViewportMetrics(container = null) {
    const target = container || document.getElementById('hexmap-container');
    if (!target) {
      return;
    }

    target.style.removeProperty('--dc-fullscreen-height');
    target.style.removeProperty('--dc-fullscreen-header-height');
    target.style.removeProperty('--dc-fullscreen-body-height');
    delete target.dataset.fullscreenCompact;
  }

  // --- ported from hexmap.js ---
  setupFullscreenToggle() {
    const btn = document.getElementById('fullscreen-toggle');
    if (!btn || btn.dataset.bound === 'true') {
      return;
    }
    const tabActions = btn.closest('.game-shell__tab-actions');
    let buildBadge = document.getElementById('ui-build-version-badge');
    if (!buildBadge && tabActions) {
      buildBadge = document.createElement('span');
      buildBadge.id = 'ui-build-version-badge';
      buildBadge.className = 'game-shell__build-version-badge';
      tabActions.appendChild(buildBadge);
    }
    if (buildBadge) {
      buildBadge.textContent = `UI v${HEXMAP_UI_BUILD_VERSION}`;
      buildBadge.setAttribute('title', 'UI build version');
    }

    const updateFullscreenButton = (button, isFullscreen) => {
      const label = button.querySelector('[data-fullscreen-label]');
      const icon = button.querySelector('[data-fullscreen-icon]');
      if (label) {
        label.textContent = isFullscreen ? 'Exit Fullscreen' : 'Enter Fullscreen';
      }
      if (icon) {
        icon.textContent = isFullscreen ? '⛌' : '⛶';
      }
      button.setAttribute('title', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
      button.setAttribute('aria-pressed', isFullscreen ? 'true' : 'false');
    };

    const syncFullscreenMetrics = () => {
      const container = document.getElementById('hexmap-container');
      if (!container || !container.classList.contains('fullscreen')) {
        return;
      }
      this.updateFullscreenViewportMetrics(container);
    };

    if (!window.__dcFullscreenMetricsBound) {
      window.addEventListener('resize', syncFullscreenMetrics);
      if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', syncFullscreenMetrics);
        window.visualViewport.addEventListener('scroll', syncFullscreenMetrics);
      }
      window.__dcFullscreenMetricsBound = true;
    }

    btn.dataset.bound = 'true';
    btn.addEventListener('click', () => {
      const container = document.getElementById('hexmap-container');
      if (!container) {
        return;
      }

      const isFullscreen = document.fullscreenElement !== null;

      if (isFullscreen) {
        // Exit fullscreen
        document.exitFullscreen().catch(() => {});
        updateFullscreenButton(btn, false);
        container.classList.remove('fullscreen');
        this.clearFullscreenViewportMetrics(container);
      } else {
        // Enter fullscreen
        this.updateFullscreenViewportMetrics(container);
        container.requestFullscreen().catch(() => {});
        updateFullscreenButton(btn, true);
        container.classList.add('fullscreen');
      }
    });

    // Listen for fullscreen change events (e.g., user presses Esc)
    document.addEventListener('fullscreenchange', () => {
      const btn = document.getElementById('fullscreen-toggle');
      const isFullscreen = document.fullscreenElement !== null;
      if (btn) {
        updateFullscreenButton(btn, isFullscreen);
        const container = document.getElementById('hexmap-container');
        if (container) {
          container.classList.toggle('fullscreen', isFullscreen);
          if (isFullscreen) {
            this.updateFullscreenViewportMetrics(container);
          } else {
            this.clearFullscreenViewportMetrics(container);
          }
        }
      }
    });

    updateFullscreenButton(btn, document.fullscreenElement !== null);
  }

  // --- ported from hexmap.js ---
  resolveCampaignId() {
    return Number(this.launchContext?.campaign_id || 0) || null;
  }

  async loadRuntimeStateBundle(query = {}) {
    // Canonical runtime contract comes from the server. Client must hydrate
    // from this payload, not locally reconstruct game state.
    if (typeof fetch !== 'function') {
      throw new Error('Runtime state API is unavailable in this environment.');
    }
    this._h3LastRuntimeQuery = { ...(query || {}) };

    const params = new URLSearchParams();
    const numericCampaignId = Number(query.campaign_id || query.campaignId || this.resolveCampaignId() || 0);
    const numericCharacterId = Number(query.character_id || query.characterId || this.launchContext?.character_id || 0);
    const roomId = String(query.room_id || query.roomId || '').trim();
    const mapId = String(query.map_id || query.mapId || '').trim();
    const dungeonLevelId = String(query.dungeon_level_id ?? query.dungeonLevelId ?? '').trim();
    const nextRoomId = String(query.next_room_id || query.nextRoomId || '').trim();
    const displayResolution = Number(
      query.display_resolution
      ?? this.mapVisualState?.map_meta?.h3_scope?.display_resolution
      ?? this.launchContext?.display_resolution
      ?? 14,
    );

    if (!numericCampaignId) {
      throw new Error('Campaign id is required to load runtime state.');
    }
    if (![9, 14].includes(displayResolution)) {
      throw new Error('Runtime state requires a designated H3 display resolution (9 or 14).');
    }

    const h3MovementSequence = this.mapVisualState?.map_meta?.h3_scope
      ? (this._h3MovementSequence || 0)
      : null;
    const scopeQuery = {
      campaign_id: String(numericCampaignId),
      character_id: String(numericCharacterId),
      display_resolution: String(displayResolution),
    };
    const forceManifest = query.force_manifest === true
      || query.forceManifest === true
      || query.refresh_manifest === true;
    let canonicalScope = await this.canonicalScopeResolver.resolveActiveScope({
      ...scopeQuery,
      ...(forceManifest ? { force_manifest: true } : {}),
    });
    this._canonicalScope = canonicalScope;
    this._refreshMovementSurfaceIndex?.();
    params.set('manifest_version', canonicalScope.manifest.manifest_version);
    params.set('scope_projection', 'manifest_first');

    params.set('campaign_id', String(numericCampaignId));
    if (numericCharacterId > 0) {
      params.set('character_id', String(numericCharacterId));
    }
    if (roomId) {
      params.set('room_id', roomId);
    }
    if (mapId) {
      params.set('map_id', mapId);
    }
    params.set('display_resolution', String(displayResolution));
    if (dungeonLevelId) {
      params.set('dungeon_level_id', dungeonLevelId);
    }
    if (nextRoomId) {
      params.set('next_room_id', nextRoomId);
    }

    const requestSequence = (this._runtimeStateRequestSequence || 0) + 1;
    this._runtimeStateRequestSequence = requestSequence;
    const requestId = `runtime-state-${numericCampaignId}:${roomId || this.activeRoomId || 'current'}:${requestSequence}`;
    const reportBackendWait = query.report_backend_wait !== false;
    if (reportBackendWait) {
      this.bus?.emit?.('game:backend-request-start', {
        requestId,
        label: 'Refreshing map state...',
        source: 'runtime-state',
      });
    }
    try {
      let response;
      let payload;
      let manifestRefreshAttempted = false;
      do {
        response = await fetch(`/api/map/visual-state?${params.toString()}`, {
          method: 'GET',
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'include',
        });
        payload = await response.json().catch(() => ({}));
        if (response.status === 409
          && String(payload?.error || payload?.code || '').trim().toLowerCase() === 'scope_manifest_changed'
          && manifestRefreshAttempted === false) {
          manifestRefreshAttempted = true;
          canonicalScope = await this.canonicalScopeResolver.resolveActiveScope({
            ...scopeQuery,
            force_manifest: true,
          });
          this._canonicalScope = canonicalScope;
          this._refreshMovementSurfaceIndex?.();
          params.set('manifest_version', canonicalScope.manifest.manifest_version);
          continue;
        }
        break;
      } while (true);
      if (requestSequence !== this._runtimeStateRequestSequence) {
        const error = new Error('Runtime state request was superseded by a newer request.');
        error.code = 'runtime_state_superseded';
        throw error;
      }
      if (h3MovementSequence != null && h3MovementSequence !== (this._h3MovementSequence || 0)) {
        const error = new Error('The actor moved while the H3 map was loading.');
        error.code = 'h3_actor_moved_during_hydration';
        throw error;
      }
      const bundleScopeEnvelope = payload?.map_visual_state?.map_meta?.h3_scope && typeof payload.map_visual_state.map_meta.h3_scope === 'object'
        ? payload.map_visual_state.map_meta.h3_scope
        : (payload?.h3_scope && typeof payload.h3_scope === 'object' ? payload.h3_scope : null);
      let bundleScopeStatus = '';
      if (bundleScopeEnvelope) {
        const candidate = String(bundleScopeEnvelope.status || bundleScopeEnvelope.streaming_status || '').trim().toLowerCase();
        if (['loading', 'queued', 'failed', 'blocked', 'missing'].includes(candidate)) {
          bundleScopeStatus = candidate;
        } else if (bundleScopeEnvelope.streaming_status && typeof bundleScopeEnvelope.streaming_status === 'object') {
          const values = Object.values(bundleScopeEnvelope.streaming_status)
            .map((entry) => String(entry?.status || entry || '').trim().toLowerCase());
          bundleScopeStatus = values.includes('loading') ? 'loading'
            : (values.includes('queued') ? 'queued'
              : (values.includes('failed') ? 'failed'
                : (values.includes('blocked') ? 'blocked' : (values.includes('missing') ? 'missing' : ''))));
        }
      }
      if ((!response.ok || !payload?.success) && bundleScopeEnvelope && bundleScopeStatus) {
        // The server returned an authoritative bundle whose map scope is still
        // streaming: apply it as a scope status update instead of failing.
        this._runtimeBundlePayload = payload;
        const actorLevel = Number(canonicalScope?.manifest?.active_level_id);
        if (this._followActorView !== false && Number.isInteger(actorLevel)) {
          this._viewedLevelId = actorLevel;
        }
        this.applyRuntimeStateBundle(this.canonicalScopeResolver.mergeBundle(
          payload,
          canonicalScope,
          { viewedLevelId: this._viewedLevelId },
        ));
        return payload;
      }
      if (!response.ok || !payload?.success) {
        rollbackOptimistic();
        const error = new Error(payload?.error || payload?.message || 'Unable to load runtime state.');
        error.status = Number(response.status || 0);
        error.code = String(payload?.code || payload?.error || '').trim().toLowerCase();
        error.retryAfter = Number(
          payload?.retry_after ?? payload?.retryAfter ?? response.headers?.get?.('Retry-After') ?? 0,
        ) || 0;
        error.retryable = payload?.retryable === true;
        error.payload = payload;
        throw error;
      }
      this._runtimeBundlePayload = payload;
      const actorLevel = Number(canonicalScope?.manifest?.active_level_id);
      if (this._followActorView !== false && Number.isInteger(actorLevel)) {
        this._viewedLevelId = actorLevel;
      }
      const merged = this.canonicalScopeResolver.mergeBundle(
        payload,
        canonicalScope,
        { viewedLevelId: this._viewedLevelId },
      );
      this.applyRuntimeStateBundle(merged);
      return merged;
    } finally {
      if (reportBackendWait) {
        this.bus?.emit?.('game:backend-request-end', { requestId, source: 'runtime-state' });
      }
    }
  }

  applyRuntimeStateBundle(bundle = {}) {
    // Apply authoritative bundle as-is. This is a state projection/update, not
    // a client simulation step.
    const previousRoomId = this.resolveActiveRoomId?.() || this.activeRoomId || '';
    const previousMapId = String(
      this.dungeonData?.map_id
      || this.dungeonData?.dungeon_id
      || this.launchContext?.map_id
      || ''
    ).trim();
    const launchContext = bundle?.launch_context && typeof bundle.launch_context === 'object'
      ? bundle.launch_context
      : {};
    const dungeonPayload = bundle?.dungeon_payload && typeof bundle.dungeon_payload === 'object'
      ? bundle.dungeon_payload
      : {};
    const visualState = bundle?.map_visual_state && typeof bundle.map_visual_state === 'object'
      ? bundle.map_visual_state
      : {};
    const launchCharacter = bundle?.launch_character && typeof bundle.launch_character === 'object'
      ? bundle.launch_character
      : {};
    const questSummary = bundle?.quest_summary && typeof bundle.quest_summary === 'object'
      ? normalizeQuestSummaryPayload(bundle.quest_summary)
      : null;
    if (Object.keys(launchContext).length > 0) {
      this.launchContext = {
        ...this.launchContext,
        ...launchContext,
      };
    }
    if (Object.keys(dungeonPayload).length > 0) {
      this.dungeonData = dungeonPayload;
      this._navigationCapabilitiesCache = {
        sourceRef: null,
        sourceLength: 0,
        normalized: [],
        byRoom: new Map(),
      };
    }
    if (Object.keys(launchCharacter).length > 0) {
      this.launchCharacter = launchCharacter;
      this.characterData = launchCharacter;
    }
    if (questSummary) {
      this.questSummary = questSummary;
      this.bus?.emit?.('quest:progress-updated', { questSummary });
    }

    // Consume the server h3_scope status contract. While the scope is not
    // ready, keep the currently rendered map scope untouched and surface the
    // streaming state instead of swapping or clearing the canvas.
    const rawScope = visualState?.map_meta?.h3_scope && typeof visualState.map_meta.h3_scope === 'object'
      ? visualState.map_meta.h3_scope
      : null;
    const scopeEnvelopes = [];
    const collectScopeEnvelopes = (container) => {
      if (!container) return;
      const list = Array.isArray(container) ? container : Object.values(container);
      list.forEach((entry) => {
        if (!entry || typeof entry !== 'object') return;
        if (entry.status || entry.streaming_status !== undefined) {
          scopeEnvelopes.push(entry);
        }
        if (Array.isArray(entry.districts)) {
          entry.districts.forEach((district) => {
            if (district && typeof district === 'object') scopeEnvelopes.push(district);
          });
        }
        if (Array.isArray(entry.chunks)) {
          entry.chunks.forEach((chunk) => {
            if (chunk && typeof chunk === 'object' && Array.isArray(chunk.districts)) {
              chunk.districts.forEach((district) => {
                if (district && typeof district === 'object') scopeEnvelopes.push(district);
              });
            }
          });
        }
        if (entry.envelope && typeof entry.envelope === 'object') scopeEnvelopes.push(entry.envelope);
      });
    };
    if (rawScope) {
      collectScopeEnvelopes(rawScope.streaming_status);
      collectScopeEnvelopes(rawScope.chunk_status);
      collectScopeEnvelopes(rawScope.chunks_status);
      if (!rawScope.streaming_status && !rawScope.chunk_status && rawScope.status) {
        scopeEnvelopes.push(rawScope);
      }
      if (rawScope.h3_scope_status) {
        collectScopeEnvelopes(rawScope.h3_scope_status);
      }
    }
    if (bundle?.h3_scope_status) {
      collectScopeEnvelopes(bundle.h3_scope_status);
    }
    const originR10 = String(rawScope?.district_r10 || '').trim();
    const blockingEnvelope = (envelope) => {
      if (typeof envelope?.blocking === 'boolean') return envelope.blocking;
      const district = String(envelope?.h3_r10 || envelope?.district_id || envelope?.district || '').trim();
      return Boolean(originR10 && district && district === originR10);
    };
    const envelopeStatuses = scopeEnvelopes
      .filter((envelope) => blockingEnvelope(envelope))
      .filter((envelope) => !(envelope?.status === 'missing' && envelope?.generation_required === true))
      .map((envelope) => String(envelope?.status || '').trim().toLowerCase())
      .filter(Boolean);
    const scopeStatus = ['loading', 'queued', 'discover', 'copying', 'indexed', 'connectorizing', 'failed', 'blocked', 'missing']
      .find((candidate) => envelopeStatuses.includes(candidate)) || 'ready';
    const explicitRetryable = (envelope) => (typeof envelope?.retryable === 'boolean' ? envelope.retryable : null);
    const explicitRetryAfter = (envelope) => {
      const supplied = envelope?.retryAfter ?? envelope?.retry_after ?? null;
      if (supplied === null || supplied === undefined || supplied === '') return null;
      const value = Number(supplied);
      return Number.isFinite(value) && value >= 0 ? value : null;
    };
    const explicitCoord = (value) => {
      if (value === null || value === undefined || value === '') return null;
      const number = Number(value);
      return Number.isFinite(number) ? number : null;
    };
    const isExplicitVertical = (envelope) => envelope?.vertical === true || envelope?.is_vertical === true || envelope?.vertical === 'vertical';
    const districtStates = scopeEnvelopes
      .map((envelope) => {
        const entryState = String(envelope?.status || '').trim().toLowerCase();
        if (!entryState) return null;
        const district = envelope.h3_r10 ?? envelope.district_id ?? envelope.r10 ?? envelope.district ?? null;
        const explicitVertical = isExplicitVertical(envelope);
        return {
          district,
          r10: district,
          status: entryState,
          vertical: explicitVertical,
          ...(explicitVertical ? { is_vertical: true } : {}),
          message: String(envelope.message || '').trim(),
          source: envelope.source_id ?? envelope.source ?? null,
          version: envelope.source_version_id ?? envelope.version ?? null,
          job: envelope.job_key ?? envelope.job ?? null,
          retryAfter: explicitRetryAfter(envelope),
          retryable: explicitRetryable(envelope),
          name: envelope.name ?? envelope.district_name ?? null,
          district_name: envelope.district_name ?? null,
          source_mode: envelope.source_mode ?? null,
          canonical_source_kind: envelope.canonical_source_kind ?? null,
          canonical_action: envelope.canonical_action ?? null,
          canonical_package_action: envelope.canonical_package_action ?? null,
          generation_path: envelope.generation_path ?? null,
          scope_role: envelope.scope_role ?? null,
          blocking: typeof envelope.blocking === 'boolean' ? envelope.blocking : blockingEnvelope(envelope),
          canonical_source_reason: envelope.canonical_source_reason ?? null,
          storyline_refs: Array.isArray(envelope.storyline_refs) ? envelope.storyline_refs : null,
          storyline_attachment_ids: Array.isArray(envelope.storyline_attachment_ids) ? envelope.storyline_attachment_ids : null,
          storyline_attachment_labels: Array.isArray(envelope.storyline_attachment_labels) ? envelope.storyline_attachment_labels : null,
          realized_rooms: envelope.realized_rooms ?? envelope.realized_room_count ?? null,
          realized_cells: envelope.realized_cells ?? envelope.realized_cell_count ?? null,
          realized_room_count: envelope.realized_room_count ?? null,
          realized_cell_count: envelope.realized_cell_count ?? null,
          stage: envelope.stage ?? null,
          stages: Array.isArray(envelope.stages) ? envelope.stages : null,
          generation_required: envelope.generation_required === true,
          generation_available: typeof envelope.generation_available === 'boolean' ? envelope.generation_available : null,
          provisional_cost: envelope.provisional_cost && typeof envelope.provisional_cost === 'object' ? envelope.provisional_cost : null,
          targetH3: typeof envelope.targetH3 === 'string' ? envelope.targetH3.trim() : null,
          q: explicitCoord(envelope.q),
          r: explicitCoord(envelope.r),
          h3_chunk_res11: envelope.h3_chunk_res11 ?? null,
          raw: envelope,
        };
      })
      .filter(Boolean);
    this._resumeH3WaitingMoves?.(districtStates);
    if (rawScope) this._reportH3ScopeDelivery?.(visualState);
    if (rawScope && scopeStatus !== 'ready') {
      const pickEnvelope = () => scopeEnvelopes
        .filter(blockingEnvelope)
        .find((envelope) => String(envelope?.status || '').trim().toLowerCase() === scopeStatus)
        || scopeEnvelopes.find(blockingEnvelope)
        || scopeEnvelopes[0]
        || {};
      const envelope = pickEnvelope();
      const picked = districtStates.find((entry) => entry.raw === envelope) || null;
      const scopeStatusObject = {
        status: scopeStatus,
        message: String(envelope?.message || rawScope?.message || '').trim(),
        retryAfter: explicitRetryAfter(envelope) ?? explicitRetryAfter(rawScope),
        retryable: explicitRetryable(envelope) ?? explicitRetryable(rawScope),
        source: envelope?.source_id ?? envelope?.source ?? rawScope?.source_id ?? rawScope?.source ?? null,
        version: envelope?.source_version_id ?? envelope?.version ?? rawScope?.source_version_id ?? rawScope?.version ?? null,
        job: envelope?.job_key ?? envelope?.job ?? rawScope?.job_key ?? rawScope?.job ?? null,
        h3_chunk_res11: rawScope?.h3_chunk_res11 ?? envelope?.h3_chunk_res11 ?? null,
        h3_r10: rawScope?.district_r10 ?? envelope?.h3_r10 ?? envelope?.district_id ?? null,
        vertical: isExplicitVertical(envelope) || isExplicitVertical(rawScope),
        ...(isExplicitVertical(envelope) || isExplicitVertical(rawScope) ? { is_vertical: true } : {}),
        stage: envelope?.stage ?? null,
        stages: Array.isArray(envelope?.stages) ? envelope.stages : null,
        canonical_action: envelope?.canonical_action ?? null,
        canonical_package_action: envelope?.canonical_package_action ?? null,
        source_mode: envelope?.source_mode ?? null,
        canonical_source_kind: envelope?.canonical_source_kind ?? null,
        generation_path: envelope?.generation_path ?? null,
        scope_role: envelope?.scope_role ?? null,
        blocking: typeof envelope?.blocking === 'boolean' ? envelope.blocking : blockingEnvelope(envelope),
        actorId: this.launchCharacter?.instanceId || this.launchCharacter?.instance_id || null,
        targetH3: typeof envelope?.targetH3 === 'string' ? envelope.targetH3.trim() : null,
        districtStates,
      };
      this._applyH3ScopeStatus?.(scopeStatusObject);
      if (this._nativeScopeRefreshPending !== true) {
        this._nativeScopeRefreshPending = true;
      }
      return;
    }
    if (rawScope) {
      this._h3ScopeStatus = null;
      this._clearH3ScopePoll?.();
      this._stopH3RetryCountdown?.();
      const hasDistrictStates = districtStates.length > 0;
      if (this._h3StatusShown || this._h3ScopeStatusKey || hasDistrictStates) {
        this._h3ScopeStatusKey = '';
        this._showH3ScopeStatus?.({ status: 'ready' });
      }
      this._renderH3ScopeStrip?.({ status: 'ready', districtStates, replaceDistrictStates: true }, districtStates);
      this._updateH3ScopeDiagnostics?.({ status: 'ready', districtStates }, rawScope);
      this._promptMissingDistrictFromScope?.({ districtStates }, districtStates);
      this.bus?.emit?.('map:h3-scope-status', { status: 'ready', districtStates });
      const pendingRing = districtStates.find((entry) => (
        entry?.blocking === false
        && ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(String(entry?.status || ''))
      ));
      if (pendingRing) {
        const retryAfter = Number(pendingRing.retryAfter);
        this._scheduleH3ScopePoll?.(
          Number.isFinite(retryAfter) && retryAfter >= 0 ? retryAfter * 1000 : 2000,
        );
      }
    }

    this.launchContext = {
      ...this.launchContext,
      ...launchContext,
    };
    if (Object.keys(visualState).length > 0) {
      this.mapVisualState = visualState;
    }
    this._syncActiveRoomAuthorityFromRuntimePayload();
    const authoritativeScope = this.mapVisualState?.map_meta?.h3_scope;
    const authoritativeMapId = String(
      authoritativeScope?.dungeon_id
      || this.dungeonData?.map_id
      || this.dungeonData?.dungeon_id
      || ''
    ).trim();
    const authoritativeRoomId = String(
      authoritativeScope?.room_id
      || this.mapVisualState?.map_meta?.active_room_id
      || this.activeRoomId
      || ''
    ).trim();
    const mapContextChanged = (
      (authoritativeMapId && authoritativeMapId !== previousMapId)
      || (authoritativeRoomId && authoritativeRoomId !== previousRoomId)
    );
    if (authoritativeMapId) {
      this.launchContext = {
        ...(this.launchContext || {}),
        map_id: authoritativeMapId,
        room_id: authoritativeRoomId || this.launchContext?.room_id || '',
      };
      if (typeof window !== 'undefined' && window.history?.replaceState && window.location) {
        const params = new URLSearchParams(window.location.search);
        params.set('map_id', authoritativeMapId);
        if (authoritativeRoomId) {
          params.set('room_id', authoritativeRoomId);
        }
        params.delete('dungeon_level_id');
        window.history.replaceState(
          {},
          '',
          `${window.location.pathname}?${params.toString()}${window.location.hash || ''}`,
        );
      }
      console.info('[GameShell] authoritative district synchronized', {
        mapId: authoritativeMapId,
        roomId: authoritativeRoomId,
        worldId: authoritativeScope?.world_id || null,
        levelId: authoritativeScope?.level_id ?? null,
      });
    }
    this._emitInitialRoomState();
    this._syncActiveRoomEntities(this.activeRoomId);
    void this._syncGameplayMapScene?.();
    if (mapContextChanged) {
      this._chatHistoryLoaded = false;
      this._loadChatHistory();
      this._loadRoomView({ force: true, preserveExisting: true });
    }
    if (Array.isArray(this.dungeonData?.navigation_capabilities)) {
      this.bus?.emit('navigation:capabilities-updated', {
        roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
        capabilityCount: this.dungeonData.navigation_capabilities.length,
      });
    }
    if (typeof this.panels?.actionRail?.invalidateActionRail === 'function') {
      this.panels.actionRail.invalidateActionRail(['room', 'navigation', 'character', 'inventory', 'quest', 'header']);
    } else if (typeof this.panels?.actionRail?.queueActionRailRefresh === 'function') {
      this.panels.actionRail.queueActionRailRefresh();
    } else {
      this.panels?.actionRail?.refreshActionRail?.();
    }
    if (visualState?.map_meta?.h3_scope) {
      this._h3PendingDestinationScope = null;
    }
    if (this._nativeScopeRefreshPending && visualState?.map_meta?.h3_scope) {
      this._setNativeScopeRefreshPending(false);
    }
    this._syncGenerateDistrictsButton?.();
  }

  async syncCoordinatorStateFromServer(expectedRoomId = '', runtimeContext = {}) {
    // Keep client coordinator aligned with authoritative server state after any
    // bundle swap to avoid local drift in phase/version snapshots.
    if (!this.gameCoordinator?.api?.getState || !this.gameCoordinator?.applyAuthoritativeUpdate) {
      return false;
    }

    let requestId = null;
    let syncKey = null;
    let ownsSyncLock = false;
    try {
      const fallbackRuntimeContext = this.resolveLaunchCharacterRuntimeContext?.() || {};
      const actorRef = String(
        runtimeContext?.actor
        || fallbackRuntimeContext?.instanceId
        || ''
      ).trim();
      const characterId = Number(
        runtimeContext?.characterId
        || fallbackRuntimeContext?.characterId
        || 0
      ) || null;
      syncKey = [
        String(expectedRoomId || this.resolveActiveRoomId?.() || this.activeRoomId || '').trim(),
        actorRef,
        String(characterId || ''),
      ].join('|');
      if (this._coordinatorStateSyncInFlightKey === syncKey) {
        this._coordinatorStateSyncQueuedRequest = {
          expectedRoomId,
          runtimeContext: { ...(runtimeContext || {}) },
          syncKey,
        };
        return false;
      }
      this._coordinatorStateSyncInFlightKey = syncKey;
      ownsSyncLock = true;
      const reportBackendWait = runtimeContext?.reportBackendWait === true;
      if (reportBackendWait) {
        requestId = `coordinator-sync-${syncKey}-${Date.now()}`;
        this.bus?.emit?.('game:backend-request-start', {
          requestId,
          label: 'Waiting on server to synchronize this room and actor. Responses and actions may be delayed...',
          source: 'runtime-sync',
          priority: 10,
        });
      }

      const requestActorRef = normalizeAuthoritativeStateActorRef(actorRef, { runtimeContext: fallbackRuntimeContext });
      const abortController = typeof AbortController === 'function' ? new AbortController() : null;
      let syncTimeout = null;
      const stateRequest = this.gameCoordinator.api.getState({
        actor: requestActorRef || undefined,
        characterId: characterId || undefined,
        signal: abortController?.signal,
      });
      const timeoutRequest = new Promise((resolve, reject) => {
        syncTimeout = setTimeout(() => {
          abortController?.abort?.();
          reject(new Error('coordinator_state_sync_timeout'));
        }, 8000);
      });
      let state;
      try {
        state = await Promise.race([stateRequest, timeoutRequest]);
      } finally {
        if (syncTimeout !== null) clearTimeout(syncTimeout);
      }
      const responseActorRef = String(
        state?.action_contract?.actor_id
        ?? state?.game_state?.turn?.entity
        ?? state?.game_state?.encounter_presentation?.current_entity_id
        ?? ''
      ).trim();
      const canonicalExpectedRoomId = String(
        expectedRoomId
        || this.resolveActiveRoomId?.()
        || this.activeRoomId
        || ''
      ).trim();
      const serverRoomId = String(
        state?.active_room_id
        ?? state?.game_state?.active_room_id
        ?? ''
      ).trim();
      if (state?.success) {
        if (serverRoomId && canonicalExpectedRoomId && serverRoomId !== canonicalExpectedRoomId) {
          this.bus?.emit?.('chat:system-message', {
            kind: 'system',
            text: 'Server synchronization returned an older room state. Your current view was kept; refresh if it remains out of sync.',
          });
          console.warn('[GameShell] Skipping stale coordinator resync snapshot after runtime bundle apply', {
            expectedRoomId: canonicalExpectedRoomId,
            serverRoomId,
          });
          return false;
        }
        if (actorRef && responseActorRef && responseActorRef !== actorRef) {
          this.bus?.emit?.('chat:system-message', {
            kind: 'system',
            text: 'Server synchronization returned a different actor state. Your selected actor was kept; refresh if responses remain delayed.',
          });
          console.warn('[GameShell] Skipping stale coordinator resync snapshot after actor context changed', {
            requestedActorRef: actorRef,
            responseActorRef,
          });
          return false;
        }
        this.gameCoordinator.applyAuthoritativeUpdate(state);
        return true;
      }
      this.gameCoordinator?.runtimeStateStore?.noteSyncFailure?.({
        code: 'coordinator_state_sync_failed',
        error: state?.error || 'unknown',
        expectedRoomId: canonicalExpectedRoomId || null,
      });
    } catch (error) {
      this.gameCoordinator?.runtimeStateStore?.noteSyncFailure?.({
        code: 'coordinator_state_sync_fetch_error',
        error: error?.message || String(error || ''),
        expectedRoomId: String(expectedRoomId || '').trim() || null,
      });
      console.warn('[GameShell] Failed to resync coordinator state after runtime bundle apply', error);
    } finally {
      if (requestId) {
        this.bus?.emit?.('game:backend-request-end', { requestId, source: 'runtime-sync' });
      }
      if (ownsSyncLock && this._coordinatorStateSyncInFlightKey === syncKey) {
        this._coordinatorStateSyncInFlightKey = null;
        const queued = this._coordinatorStateSyncQueuedRequest;
        this._coordinatorStateSyncQueuedRequest = null;
        if (queued?.syncKey === syncKey) {
          void this.syncCoordinatorStateFromServer(
            queued.expectedRoomId,
            queued.runtimeContext,
          );
        }
      }
    }
    return false;
  }

  // --- ported from hexmap.js ---
  resolveActiveRoomId() {
    const rooms = this.mapVisualState?.topology?.rooms;
    const roomKeys = rooms && typeof rooms === 'object' ? Object.keys(rooms) : [];
    const candidates = [
      String(this.mapVisualState?.map_meta?.active_room_id || '').trim(),
      String(this.activeRoomId || '').trim(),
      String(this.state?.activeRoomId || '').trim(),
      String(this.launchContext?.room_id || '').trim(),
    ].filter(Boolean);

    if (roomKeys.length === 0) {
      return candidates[0] || null;
    }

    for (const candidate of candidates) {
      if (Object.prototype.hasOwnProperty.call(rooms, candidate)) {
        return candidate;
      }
    }

    return roomKeys[0] || null;
  }

  _syncActiveRoomAuthorityFromRuntimePayload() {
    const rooms = this.mapVisualState?.topology?.rooms;
    const roomKeys = rooms && typeof rooms === 'object' ? Object.keys(rooms) : [];
    const runtimeRoomId = String(
      this.dungeonData?.active_room_id
      || this.dungeonData?.current_room_id
      || ''
    ).trim();
    const runtimeRoomIsKnown = runtimeRoomId !== '' && (
      roomKeys.length === 0
      || Object.prototype.hasOwnProperty.call(rooms, runtimeRoomId)
    );
    if (runtimeRoomIsKnown) {
      if (!this.mapVisualState || typeof this.mapVisualState !== 'object') {
        this.mapVisualState = {};
      }
      if (!this.mapVisualState.map_meta || typeof this.mapVisualState.map_meta !== 'object') {
        this.mapVisualState.map_meta = {};
      }
      this.mapVisualState.map_meta.active_room_id = runtimeRoomId;
    } else if (runtimeRoomId !== '') {
      console.warn('[GameShell] Ignoring runtime active_room_id not present in visual topology', {
        runtimeRoomId,
        knownRoomIds: roomKeys.slice(0, 20),
      });
    }
    this.activeRoomId = this.resolveActiveRoomId();
  }

  // --- ported from hexmap.js ---
  getVisualRooms() {
    const rooms = this.mapVisualState?.topology?.rooms;
    return rooms && typeof rooms === 'object' ? rooms : {};
  }

  // --- ported from hexmap.js ---
  getPresentationObjectDefinitions() {
    return _getPresentationObjectDefinitions(this.mapVisualState, this.dungeonData);
  }

  // --- ported from hexmap.js ---
  hasVisualOccupants() {
    return Array.isArray(this.mapVisualState?.occupants?.party)
      || Array.isArray(this.mapVisualState?.occupants?.entities);
  }

  // --- ported from hexmap.js ---
  getVisualOccupants() {
    return _getVisualOccupants(this.mapVisualState);
  }

  getVisualActorRoster() {
    return _getVisualActorRoster(this.mapVisualState);
  }

  getActiveRoomActorRoster(roomId = null) {
    const normalizedRoomId = String(roomId || this.resolveActiveRoomId() || '').trim();
    if (!normalizedRoomId) {
      return [];
    }
    return this.getVisualActorRoster().filter((entry) => String(entry?.room_id || '').trim() === normalizedRoomId);
  }

  // --- ported from hexmap.js ---
  isVisualOccupantVisible(occupant) {
    return _isVisualOccupantVisible(occupant, this.resolveActiveRoomId());
  }

  // --- ported from hexmap.js ---
  getVisualConnections() {
    return Array.isArray(this.mapVisualState?.topology?.connections)
      ? this.mapVisualState.topology.connections
      : [];
  }

  // --- ported from hexmap.js ---
  parseVisualHexId(hexId) {
    return _parseVisualHexId(hexId);
  }

  // --- ported from hexmap.js ---
  getConnectionRoomId(connection, side) {
    return _getConnectionRoomId(connection, side);
  }

  // --- ported from hexmap.js ---
  getConnectionHex(connection, side) {
    return _getConnectionHex(connection, side);
  }

  // --- ported from hexmap.js ---
  getActiveRoomData() {
    return _getActiveRoomData(this.getVisualRooms(), this.resolveActiveRoomId());
  }

  // --- ported from hexmap.js ---
  getActiveRoomHex(q, r) {
    return _getActiveRoomHex(this.getActiveRoomData(), q, r);
  }

  // --- ported from hexmap.js ---
  buildActiveRoomOccupantSummary() {
    return _buildActiveRoomOccupantSummary(
      this.resolveActiveRoomId(),
      this.getVisualOccupants(),
      (occupant) => this.isVisualOccupantVisible(occupant),
    );
  }

  // --- ported from hexmap.js ---
  getObjectDefinition(contentId) {
    return _getObjectDefinition(contentId, this.mapVisualState, this.dungeonData);
  }

  // --- ported from hexmap.js ---
  buildObstacleMobilityProfile(objectDefinition, metadata = {}, contentId = '') {
    return _buildObstacleMobilityProfile(objectDefinition, metadata, contentId);
  }

  // --- ported from hexmap.js ---
  getObstacleMobilityAtHex(q, r) {
    return _getObstacleMobilityAtHex(
      this.getActiveRoomData(),
      this.getPresentationObjectDefinitions(),
      q,
      r,
    );
  }

  // --- ported from hexmap.js ---
  resolveTerrainKey(obstacleProfile, inActiveRoom) {
    if (obstacleProfile?.isWall && !obstacleProfile.passable && !obstacleProfile.movable) {
      return 'wall';
    }
    if (!inActiveRoom) {
      return 'outside';
    }

    const room = this.getActiveRoomData();
    const terrainType = typeof room?.terrain?.type === 'string'
      ? String(room.terrain.type).toLowerCase()
      : '';
    if (terrainType.includes('wood') || terrainType.includes('tavern') || terrainType.includes('plank')) {
      return 'wooden_floor';
    }
    if (terrainType.includes('stone') || terrainType.includes('dungeon') || terrainType.includes('cave')) {
      return 'stone_floor';
    }
    return 'floor';
  }

  // --- ported from hexmap.js ---
  describePassability(obstacleProfile, inActiveRoom) {
    if (obstacleProfile) {
      if (!obstacleProfile.passable && !obstacleProfile.movable) {
        return 'Impassable (fixed)';
      }
      if (!obstacleProfile.passable && obstacleProfile.movable) {
        return 'Impassable (movable)';
      }
      if (obstacleProfile.passable && obstacleProfile.movable) {
        return 'Passable (movable)';
      }
      return 'Passable';
    }
    return inActiveRoom ? 'Open floor' : 'Outside active room';
  }

  // --- ported from hexmap.js ---
  getAxialLine(fromQ, fromR, toQ, toR) {
    return _getAxialLine(fromQ, fromR, toQ, toR, this.movementSystem);
  }

  // --- ported from hexmap.js ---
  hasLineOfSight(fromQ, fromR, toQ, toR) {
    const canvas = this.canvas?.app;
    if (canvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true
      && typeof canvas.getTacticalRoomHex === 'function') {
      const line = this.getAxialLine(fromQ, fromR, toQ, toR);
      let previous = canvas.getTacticalRoomHex(fromQ, fromR);
      for (let index = 1; index < line.length; index += 1) {
        const point = line[index];
        const hex = canvas.getTacticalRoomHex(point.q, point.r);
        if (!hex) return false;
        const isTarget = index === line.length - 1;
        const previousElevation = Number(previous?.elevation_ft ?? 0);
        const elevation = Number(hex.elevation_ft ?? 0);
        if (Math.abs(elevation - previousElevation) > 10) {
          return false;
        }
        const cell = this._normalizeMovementCell(hex, point.q, point.r);
        if (!isTarget && (
          String(hex.terrain_type || '').toLowerCase() === 'wall'
          || cell?.blocksSight === true
        )) {
          return false;
        }
        previous = hex;
      }
      return true;
    }
    return _hasLineOfSight(
      fromQ,
      fromR,
      toQ,
      toR,
      (q, r) => _hexBlocksSight(this.getActiveRoomData(), q, r),
      this.movementSystem,
    );
  }

  // --- ported from hexmap.js ---
  getHostileTargets(actor) {
    return _getHostileTargets(actor, this.entityManager, this.movementSystem, (fromQ, fromR, toQ, toR) => this.hasLineOfSight(fromQ, fromR, toQ, toR));
  }

  // --- ported from hexmap.js ---
  describeEntitiesAtHex(q, r) {
    const labels = [];
    const liveEntities = this.getEntitiesAtHex(q, r);
    liveEntities.forEach((entity) => {
      const identity = entity.getComponent?.('IdentityComponent');
      const combat = entity.getComponent?.('CombatComponent');
      const teamLabel = combat?.team ? ` (${combat.team})` : '';
      labels.push(`${identity?.name || _getEntityDisplayName(entity)}${teamLabel}`);
    });
    if (labels.length) {
      return labels;
    }

    if (!this.hasVisualOccupants()) {
      return labels;
    }

    this.getVisualOccupants()
      .filter((candidate) => {
        if (String(candidate?.room_id || '') !== String(this.resolveActiveRoomId() || '')) {
          return false;
        }
        if (!this.isVisualOccupantVisible(candidate)) {
          return false;
        }
        return Number(candidate?.placement?.q) === Number(q) && Number(candidate?.placement?.r) === Number(r);
      })
      .forEach((candidate) => {
        const label = String(candidate?.label || candidate?.content_id || candidate?.occupant_id || '').trim();
        if (!label) {
          return;
        }
        const team = String(candidate?.presentation?.badge || '').trim();
        labels.push(team ? `${label} (${team})` : label);
      });

    return labels;
  }

  // --- ported from hexmap.js ---
  getObjectLabelAtHex(q, r) {
    const liveEntity = this.getEntitiesAtHex(q, r)[0] || null;
    const liveIdentity = liveEntity?.getComponent?.('IdentityComponent');
    if (liveIdentity?.name) {
      return liveIdentity.name;
    }

    const roomHex = this.getActiveRoomHex(q, r);
    if (roomHex && Array.isArray(roomHex.objects) && roomHex.objects.length) {
      const object = roomHex.objects.find((candidate) => candidate && typeof candidate === 'object') || roomHex.objects[0];
      if (object?.label) {
        return object.label;
      }
      const objectId = String(object?.object_id || '').trim();
      const definition = this.getObjectDefinition(objectId);
      if (definition?.label) {
        return definition.label;
      }
      if (objectId) {
        return objectId.replace(/[_-]+/g, ' ');
      }
    }

    return null;
  }

  // --- ported from hexmap.js ---
  getObjectIdAtHex(q, r) {
    const roomHex = this.getActiveRoomHex(q, r);
    if (roomHex && Array.isArray(roomHex.objects) && roomHex.objects.length) {
      const object = roomHex.objects.find((candidate) => candidate && typeof candidate === 'object') || roomHex.objects[0];
      const objectId = String(object?.object_id || '').trim();
      if (objectId) {
        return objectId;
      }
    }
    return null;
  }

  // --- ported from hexmap.js ---
  describeObjectsAtHex(hex, q, r) {
    const labels = [];

    if (hex && Array.isArray(hex.objects)) {
      hex.objects.forEach((object) => {
        if (object?.label) {
          labels.push(object.label);
        } else if (object?.object_id) {
          labels.push(String(object.object_id).replace(/[_-]+/g, ' '));
        }
      });
    }

    const obstacleLabel = this.getObstacleMobilityAtHex(q, r) ? this.getObjectLabelAtHex(q, r) : null;
    if (obstacleLabel && !labels.includes(obstacleLabel)) {
      labels.push(obstacleLabel);
    }

    return labels;
  }

  // --- ported from hexmap.js ---
  describeConnectionAtHex(q, r) {
    const connections = this.getVisualConnections();
    if (!connections.length) {
      return null;
    }

    const activeRoomId = String(this.resolveActiveRoomId() || '');
    const match = connections.find((connection) => {
      const fromHex = this.getConnectionHex(connection, 'from');
      const toHex = this.getConnectionHex(connection, 'to');
      return (fromHex && this.getConnectionRoomId(connection, 'from') === activeRoomId && Number(fromHex.q) === Number(q) && Number(fromHex.r) === Number(r))
        || (toHex && this.getConnectionRoomId(connection, 'to') === activeRoomId && Number(toHex.q) === Number(q) && Number(toHex.r) === Number(r));
    });
    if (!match) {
      return null;
    }

    const targetRoom = this.getConnectionRoomId(match, 'to') === activeRoomId
      ? this.getConnectionRoomId(match, 'from')
      : this.getConnectionRoomId(match, 'to');
    const status = [];
    status.push(match.is_passable ? 'passable' : 'blocked');
    if (match.is_discovered) {
      status.push('discovered');
    }

    return `${match.type || 'connection'} -> ${targetRoom || 'unknown'} (${status.join(', ')})`;
  }

  // --- ported from hexmap.js ---
  resolveNavigationCapabilities(roomId = null) {
    // Navigation capability source-of-truth is the campaign navigation service.
    // If this contract is missing, fail closed rather than inferring legality.
    const activeRoomId = String(roomId || this.resolveActiveRoomId() || '').trim();
    const capabilities = Array.isArray(this.dungeonData?.navigation_capabilities)
      ? this.dungeonData.navigation_capabilities
      : [];
    if (!Array.isArray(this.dungeonData?.navigation_capabilities)) {
      if (activeRoomId === '') {
        return [];
      }
      if (!this._missingNavigationExitsWarnings.has(activeRoomId)) {
        this._missingNavigationExitsWarnings.add(activeRoomId);
        console.warn('[Navigation] Missing authoritative campaign navigation capabilities for active room', {
          activeRoomId,
          dungeonDataKeys: this.dungeonData && typeof this.dungeonData === 'object' ? Object.keys(this.dungeonData) : [],
        });
      }
      return [];
    }

    const cache = this._navigationCapabilitiesCache || {
      sourceRef: null,
      sourceLength: 0,
      normalized: [],
      byRoom: new Map(),
    };
    const sourceLength = capabilities.length;
    const cacheIsCurrent = cache.sourceRef === capabilities && cache.sourceLength === sourceLength;
    if (!cacheIsCurrent) {
      cache.sourceRef = capabilities;
      cache.sourceLength = sourceLength;
      cache.normalized = capabilities
        .map((capability) => _normalizeAuthoritativeNavigationCapability(capability, activeRoomId))
        .filter((capability) =>
          capability.target_h3_index_res14
          && capability.world_id
          && Number.isInteger(Number(capability.target_level_id))
        );
      cache.byRoom = new Map();
      this._navigationCapabilitiesCache = cache;
    }
    const normalizedCapabilities = cache.normalized;
    if (activeRoomId === '') {
      return normalizedCapabilities;
    }

    if (cache.byRoom.has(activeRoomId)) {
      return cache.byRoom.get(activeRoomId);
    }

    const roomScopedCapabilities = normalizedCapabilities.filter((capability) => {
      const originRoomId = String(capability?.origin_room_id || '').trim();
      return originRoomId === '' || originRoomId === activeRoomId;
    });
    if (roomScopedCapabilities.length > 0 || normalizedCapabilities.length === 0) {
      cache.byRoom.set(activeRoomId, roomScopedCapabilities);
      return roomScopedCapabilities;
    }

    const explicitOriginRoomIds = Array.from(new Set(
      normalizedCapabilities
        .map((capability) => String(capability?.origin_room_id || '').trim())
        .filter(Boolean)
    ));
    if (explicitOriginRoomIds.length > 0) {
      console.warn('[Navigation] Refusing stale navigation capabilities for mismatched active room', {
        activeRoomId,
        capabilityOriginRoomIds: explicitOriginRoomIds,
        capabilityCount: normalizedCapabilities.length,
      });
      cache.byRoom.set(activeRoomId, []);
      return [];
    }

    // Unscoped capability payloads are still usable when the server omitted
    // per-room origin ids; keep those visible rather than blanking the menu.
    cache.byRoom.set(activeRoomId, normalizedCapabilities);
    return normalizedCapabilities;
  }

  // Resolves the H3 cell to submit for a map click, even when the destination
  // hex is not rendered in the current client scope. Prefers rendered hex data,
  // then an available server navigation capability whose origin matches (q, r).
  _resolveTargetH3ForCoords(q, r, hex = null) {
    const fromHex = String(
      hex?.hex_id
      || hex?.h3_index_res14
      || hex?.h3_index
      || ''
    ).trim().toLowerCase();
    if (fromHex) return fromHex;
    const capability = this.resolveNavigationCapabilityAtHex?.(q, r) || null;
    return String(
      capability?.target_h3_index_res14
      || capability?.target_h3
      || ''
    ).trim().toLowerCase();
  }

  // --- ported from hexmap.js ---
  resolveNavigationCapabilityAtHex(q, r) {
    return this.resolveNavigationCapabilities(this.resolveActiveRoomId()).find((capability) => {
      const originHex = capability?.origin_hex;
      return capability?.available
        && originHex
        && Number(originHex.q) === Number(q)
        && Number(originHex.r) === Number(r);
    }) || null;
  }

  // --- ported from hexmap.js ---
  findLaunchPlayerEntity() {
    return _findLaunchPlayerEntity(this.entityManager, this.launchContext, this.resolveLaunchCharacterStateId());
  }

  // --- ported from hexmap.js ---
  resolveLaunchCharacterStateId() {
    return Number(
      this.launchCharacter?.id
      || this.launchCharacter?.characterId
      || this.launchContext?.character_id
      || 0,
    ) || 0;
  }

  // --- ported from hexmap.js ---
  resolveLaunchCharacterRuntimeContext() {
    const selectedEntity = this._getStateValue('selectedEntity');
    const selectedCharacterId = Number(selectedEntity?.dcCharacterId || selectedEntity?.dcStatePayload?.metadata?.character_id || 0);
    const launchCharacterId = this.resolveLaunchCharacterStateId();
    const selectedInstanceId = selectedEntity?.dcEntityRef || selectedEntity?.dcEntityInstanceId || null;
    const selectedIsLaunchActor = launchCharacterId > 0 && selectedCharacterId === launchCharacterId;
    const launchCharacterInstanceId = this.launchCharacter?.instanceId || this.launchCharacter?.instance_id || null;
    const authoritativeInstanceId = launchCharacterInstanceId || (selectedIsLaunchActor ? selectedInstanceId : null);
    return {
      campaignId: this.resolveCampaignId(),
      characterId: selectedIsLaunchActor
        ? (selectedCharacterId || launchCharacterId || null)
        : (launchCharacterId || null),
      instanceId: selectedIsLaunchActor
        ? (selectedInstanceId || authoritativeInstanceId)
        : authoritativeInstanceId,
      roomId: this.resolveActiveRoomId(),
      questSummary: this.questSummary && typeof this.questSummary === 'object' ? this.questSummary : {},
    };
  }

  // --- ported from hexmap.js ---
  syncLaunchCharacterRuntimeFromEntity(entity) {
    if (!entity || !this.launchCharacter) {
      return;
    }

    const launchCharacterId = this.resolveLaunchCharacterStateId();
    const entityCharacterId = Number(entity?.dcCharacterId || entity?.dcStatePayload?.metadata?.character_id || 0);
    if (launchCharacterId <= 0 || entityCharacterId !== launchCharacterId) {
      return;
    }

    this.launchCharacter = {
      ...this.launchCharacter,
      instanceId: this.launchCharacter?.instanceId || entity?.dcEntityRef || null,
      instance_id: this.launchCharacter?.instance_id || entity?.dcEntityRef || null,
    };
    this.characterData = this.launchCharacter;
  }

  // --- ported from hexmap.js ---
  selectEntity(entityOrId, options = {}) {
    if (!entityOrId) {
      this.deselectEntity();
      return;
    }

    const entity = typeof entityOrId === 'object'
      ? entityOrId
      : (this.entityManager?.getEntity?.(entityOrId) || null);
    if (!entity) {
      return;
    }

    const suppressCoordinatorResync = options?.suppressCoordinatorResync === true;
    const selectedEntity = this._getStateValue('selectedEntity');
    if (selectedEntity?.id === entity?.id && suppressCoordinatorResync) {
      return;
    }

    this._setStateValue('selectedEntity', entity);
    this.syncLaunchCharacterRuntimeFromEntity(entity);
    this.bus?.emit('entity:selected', { entity });
    if (!suppressCoordinatorResync && this.canResyncCoordinatorForSelectedEntity(entity)) {
      void this.syncCoordinatorStateFromServer(this.resolveActiveRoomId() || '', {
        actor: this.getEntityInstanceRef(entity),
        characterId: this.getEntityCharacterId(entity) || null,
        reportBackendWait: false,
      });
    }
  }

  getEntityInstanceRef(entity) {
    return String(
      entity?.dcEntityRef
      || entity?.dcEntityInstanceId
      || entity?.instanceId
      || entity?.id
      || ''
    ).trim();
  }

  getEntityH3(entity) {
    const candidates = [
      entity?.placement?.h3Index,
      entity?.placement?.h3_index_res14,
      entity?.dcStatePayload?.placement?.h3_index_res14,
      entity?.dcStatePayload?.placement?.hex?.h3_index_res14,
      entity?.dcStatePayload?.position?.h3_index_res14,
      entity?.dcStatePayload?.state?.placement?.h3_index_res14,
      entity?.dcStatePayload?.state?.placement?.hex?.h3_index_res14,
      entity?.dcEntityPayload?.placement?.h3_index_res14,
      entity?.dcEntityPayload?.placement?.hex?.h3_index_res14,
      entity?.dcEntityPayload?.position?.h3_index_res14,
      entity?.dcEntityPayload?.state?.placement?.h3_index_res14,
      entity?.dcEntityPayload?.state?.placement?.hex?.h3_index_res14,
      entity?.state?.placement?.h3_index_res14,
      entity?.state?.placement?.hex?.h3_index_res14,
    ];
    const payloadH3 = candidates.map((value) => String(value || '').trim().toLowerCase())
      .find(Boolean);
    if (payloadH3) {
      return payloadH3;
    }
    const position = entity?.getComponent?.('PositionComponent') || null;
    if (Number.isInteger(position?.q) && Number.isInteger(position?.r)) {
      return String(
        this.canvas?.app?.findHexByCoords?.(position.q, position.r)?.roomHexData?.hex_id
        || ''
      ).trim().toLowerCase();
    }
    return '';
  }

  getEntityCharacterId(entity) {
    return Number(
      entity?.dcCharacterId
      || entity?.dcStatePayload?.metadata?.character_id
      || entity?.dcStatePayload?.state?.metadata?.character_id
      || 0
    ) || 0;
  }

  getEntityMetadata(entity) {
    return entity?.dcStatePayload?.metadata
      || entity?.dcStatePayload?.state?.metadata
      || entity?.dcEntityPayload?.state?.metadata
      || entity?.dcEntityPayload?.metadata
      || {};
  }

  isFollowerLikeEntity(entity) {
    const metadata = this.getEntityMetadata(entity);
    const followerKind = String(metadata?.follower_kind || metadata?.bond_contract?.follower_kind || '').trim().toLowerCase();
    const roleKind = String(
      metadata?.role
      || metadata?.bond_contract?.role
      || entity?.dcStatePayload?.role
      || entity?.dcStatePayload?.state?.role
      || ''
    ).trim().toLowerCase();
    const entityRef = this.getEntityInstanceRef(entity).toLowerCase();
    return followerKind === 'familiar'
      || followerKind === 'companion'
      || followerKind === 'follower'
      || roleKind.includes('familiar')
      || roleKind.includes('companion')
      || roleKind.includes('follower')
      || entityRef.startsWith('familiar-')
      || entityRef.startsWith('companion-')
      || entityRef.startsWith('follower-');
  }

  isControlledFollowerEntity(entity) {
    if (!this.isFollowerLikeEntity(entity)) {
      return false;
    }

    const metadata = this.getEntityMetadata(entity);
    const launchCharacterId = this.resolveLaunchCharacterStateId();
    const ownerSourceCharacterId = Number(metadata?.owner_source_character_id || metadata?.bond_contract?.owner_source_character_id || 0) || 0;
    const ownerCharacterId = Number(metadata?.owner_character_id || metadata?.bond_contract?.owner_character_id || 0) || 0;
    return launchCharacterId > 0 && (ownerSourceCharacterId === launchCharacterId || ownerCharacterId === launchCharacterId);
  }

  isActorEntity(entity) {
    const entityType = String(entity?.dcEntityType || entity?.dcStatePayload?.entity_type || entity?.getComponent?.('IdentityComponent')?.entityType || '').trim().toLowerCase();
    return ['player_character', 'pc', 'npc', 'creature', 'character'].includes(entityType);
  }

  isLiveCombatEncounterActive() {
    const snapshot = this.gameCoordinator?.phaseManager?.getSnapshot?.() || null;
    const encounterId = Number(
      snapshot?.encounterId
      || this.gameCoordinator?.phaseManager?.encounterId
      || this._getStateValue('encounterId')
      || 0
    ) || 0;
    const phase = String(snapshot?.phase || '').trim().toLowerCase();
    const mode = String(snapshot?.encounterContext?.mode || '').trim().toLowerCase();
    // Encounter liveness is read only from the authoritative coordinator
    // snapshot. There is no second client encounter-state surface to consult;
    // the legacy ECS TurnManagementSystem default ('idle') is never fed server
    // state in the v2 shell and must not veto an authoritative snapshot.
    const presentationStatus = String(
      snapshot?.encounterPresentation?.status
      ?? ''
    ).trim().toLowerCase();

    if ((phase && phase !== 'encounter') || mode === 'room_scene') {
      return false;
    }
    if (presentationStatus && !['active', 'in_progress', 'setup', 'rolling_initiative', 'paused'].includes(presentationStatus)) {
      return false;
    }
    return encounterId > 0;
  }

  isCombatDragActorTurn(entity) {
    if (!this.isLiveCombatEncounterActive() || !entity) {
      return true;
    }
    const turnActorRef = String(this.gameCoordinator?.phaseManager?.turn?.entity || '').trim();
    const entityRef = this.getEntityInstanceRef(entity);
    return turnActorRef !== '' && entityRef !== '' && turnActorRef === entityRef;
  }

  canMoveEntityOnMap(entity) {
    if (!entity) {
      return false;
    }

    const followerLike = this.isFollowerLikeEntity(entity);
    if (!this.isActorEntity(entity) && !followerLike) {
      return false;
    }

    const entityRoomId = String(entity?.dcStatePayload?.placement?.room_id || entity?.dcStatePayload?.state?.placement?.room_id || this.resolveActiveRoomId() || '').trim();
    const activeRoomId = String(this.resolveActiveRoomId() || '').trim();
    const nativeH3Scope = Boolean(this.mapVisualState?.map_meta?.h3_scope);
    if (!nativeH3Scope && entityRoomId !== activeRoomId) {
      return false;
    }

    const canUseGmMode = this.campaignAccess?.can_use_gm_mode === true;
    const isGmMode = String(this.activeCampaignMode || this.campaignAccess?.current_mode || 'player').trim().toLowerCase() === 'gm';
    if (canUseGmMode && isGmMode) {
      return this.isCombatDragActorTurn(entity);
    }

    const launchCharacterId = this.resolveLaunchCharacterStateId();
    const canDragAsPlayer = (
      launchCharacterId > 0 && this.getEntityCharacterId(entity) === launchCharacterId
    ) || this.isControlledFollowerEntity(entity);
    if (!canDragAsPlayer) {
      return false;
    }

    return this.isCombatDragActorTurn(entity);
  }

  canDragEntityOnMap(entity) {
    return this.canMoveEntityOnMap(entity);
  }

  canResyncCoordinatorForSelectedEntity(entity) {
    if (!entity) {
      return false;
    }
    const launchCharacterId = this.resolveLaunchCharacterStateId();
    const matchesLaunchCharacter = launchCharacterId > 0 && this.getEntityCharacterId(entity) === launchCharacterId;
    return matchesLaunchCharacter;
  }

  resolveMapDragDropValidation(entity, targetQ, targetR) {
    const q = Number(targetQ);
    const r = Number(targetR);
    if (!Number.isFinite(q) || !Number.isFinite(r)) {
      return { valid: false, reason: 'Drop target is not a valid hex.' };
    }

    if (this.mapVisualState?.map_meta?.h3_scope && !this.isLiveCombatEncounterActive()) {
      const roomHex = this.canvas?.app?.findHexByCoords(q, r)?.roomHexData;
      if (!roomHex?.hex_id || roomHex.is_visible === false) {
        return { valid: false, reason: 'The destination hex is not visible in the current map.' };
      }
      return { valid: true, reason: '' };
    }

    const roomHex = this.getActiveRoomHex(q, r);
    if (!roomHex) {
      return { valid: false, reason: 'Drag movement must stay within the active room.' };
    }

    const obstacleProfile = this.getObstacleMobilityAtHex(q, r);
    if (obstacleProfile && obstacleProfile.passable === false) {
      return { valid: false, reason: 'Destination hex is blocked.' };
    }

    const entityId = entity?.id ?? null;
    const occupants = this.getEntitiesAtHex(q, r).filter((candidate) => candidate && candidate.id !== entityId);
    if (occupants.length > 0) {
      return { valid: false, reason: 'Destination hex is occupied.' };
    }

    return { valid: true, reason: '' };
  }

  applyLocalEntityPlacement(entity, roomId, q, r, h3Index = '', options = {}) {
    if (!entity) {
      return;
    }

    const position = entity.getComponent?.('PositionComponent') || null;
    if (position?.setHex) {
      position.setHex(Number(q), Number(r));
    } else if (position) {
      position.q = Number(q);
      position.r = Number(r);
    }

    if (entity?.placement && typeof entity.placement === 'object') {
      entity.placement.roomId = roomId;
      entity.placement.q = Number(q);
      entity.placement.r = Number(r);
      if (Number.isInteger(options.levelId)) {
        entity.placement.level_id = Number(options.levelId);
      }
      if (Number.isInteger(options.facing)) {
        entity.placement.facing = Number(options.facing);
      }
      if (typeof options.orientation === 'string' && options.orientation) {
        entity.placement.orientation = options.orientation;
      }
      if (h3Index) {
        entity.placement.h3Index = h3Index;
        entity.placement.h3_index_res14 = h3Index;
      }
    }

    const payloadCandidates = [
      entity?.dcStatePayload,
      entity?.dcEntityPayload,
    ];
    payloadCandidates.forEach((payload) => {
      if (!payload || typeof payload !== 'object') {
        return;
      }
      if (!payload.placement || typeof payload.placement !== 'object') {
        payload.placement = {};
      }
      payload.placement.room_id = roomId;
      payload.placement.hex = { q: Number(q), r: Number(r) };
      if (Number.isInteger(options.levelId)) {
        payload.placement.level_id = Number(options.levelId);
      }
      if (Number.isInteger(options.facing)) {
        payload.placement.facing = Number(options.facing);
      }
      if (typeof options.orientation === 'string' && options.orientation) {
        payload.placement.orientation = options.orientation;
        if (payload.state && typeof payload.state === 'object') {
          payload.state.metadata ||= {};
          payload.state.metadata.orientation = options.orientation;
        }
      }
      const projectedH3 = h3Index
        || String(payload?.placement?.h3_index_res14 || payload?.placement?.hex?.h3_index_res14 || payload?.position?.h3_index_res14 || '').trim().toLowerCase();
      if (projectedH3) {
        payload.placement.h3_index_res14 = projectedH3;
        payload.placement.hex.h3_index_res14 = projectedH3;
        if (payload.position && typeof payload.position === 'object') {
          payload.position.h3_index_res14 = projectedH3;
        }
      }
      if (payload.state && typeof payload.state === 'object') {
        if (!payload.state.placement || typeof payload.state.placement !== 'object') {
          payload.state.placement = {};
        }
        payload.state.placement.room_id = roomId;
        payload.state.placement.hex = { q: Number(q), r: Number(r) };
        if (Number.isInteger(options.levelId)) {
          payload.state.placement.level_id = Number(options.levelId);
        }
        if (Number.isInteger(options.facing)) {
          payload.state.placement.facing = Number(options.facing);
        }
        if (typeof options.orientation === 'string' && options.orientation) {
          payload.state.placement.orientation = options.orientation;
        }
      }
    });
    if (typeof options.orientation === 'string' && options.orientation) {
      const render = entity.getComponent?.('RenderComponent');
      if (render) render.orientation = options.orientation;
    }

    this.bus?.emit('entity:moved', { entity });
    this.setSelectedHex(Number(q), Number(r), { emitDetails: false });
    if (this.getEntityCharacterId(entity) === this.resolveLaunchCharacterStateId()) {
      this.updateLaunchLocationContext(roomId, Number(q), Number(r));
    }
    if (!options.suppressNativeMovementRefresh) {
      this._onNativeActorMovement(entity, roomId, Number(q), Number(r));
    }
  }

  _onNativeActorMovement(entity, roomId, q, r) {
    if (!this.mapVisualState?.map_meta?.h3_scope || this._nativeScopeDestroyed) {
      return;
    }

    const characterId = Number(this.getEntityCharacterId(entity) || 0);
    const selectedId = Number(this.resolveLaunchCharacterStateId() || 0);
    const instanceId = String(this.getEntityInstanceRef(entity) || '').trim();
    const selectedInstance = String(this.launchCharacter?.instance_id || this.launchCharacter?.instanceId || '').trim();
    if (!(characterId > 0 && characterId === selectedId)
      && !(instanceId && selectedInstance && instanceId === selectedInstance)) {
      if (String(roomId) !== String(this.resolveActiveRoomId() || '')) {
        const player = this.findLaunchPlayerEntity();
        const position = player?.getComponent?.('PositionComponent');
        if (!position || !Number.isInteger(position.q) || !Number.isInteger(position.r)) {
          this._setNativeScopeRefreshPending(true, 'Map refresh required: player position is unavailable.');
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System', kind: 'error', text: 'Unable to refresh the map: player position is unavailable.',
          });
          return;
        }
        const loadedRooms = this.mapVisualState?.topology?.rooms || {};
        if (Object.prototype.hasOwnProperty.call(loadedRooms, String(roomId))) {
          this._h3LatestActorPosition = { roomId, q, r };
          return;
        }
        this._h3MovementSequence = (this._h3MovementSequence || 0) + 1;
        this._h3LatestActorPosition = { roomId: this.resolveActiveRoomId(), q: position.q, r: position.r };
        this._h3ForceRefresh = true;
        void this._refreshNativeScopeAfterMovement();
      }

      return;
    }
    const loadedRooms = this.mapVisualState?.topology?.rooms || {};
    if (Object.prototype.hasOwnProperty.call(loadedRooms, String(roomId))) {
      this._h3LatestActorPosition = { roomId, q, r };
      return;
    }
    this._h3MovementSequence = (this._h3MovementSequence || 0) + 1;
    this._h3LatestActorPosition = { roomId, q, r };
    void this._refreshNativeScopeAfterMovement();
  }

  _prepareCombatMovementDestinationRefresh({
    actionType = '',
    targetQ = null,
    targetR = null,
    targetH3 = '',
    response = null,
    actorEntity = null,
  } = {}) {
    const normalizedAction = String(actionType || '').trim();
    if (!['step', 'stride'].includes(normalizedAction)) {
      return null;
    }
    const scope = this.mapVisualState?.map_meta?.h3_scope || null;
    if (!scope || this._nativeScopeDestroyed) {
      return null;
    }

    const payload = response && typeof response === 'object' ? response : null;
    const placement = payload?.result?.placement && typeof payload.result.placement === 'object'
      ? payload.result.placement
      : null;
    const mutationH3 = Array.isArray(payload?.mutations)
      ? payload.mutations.map((mutation) => mutation?.placement?.h3_index_res14).find(Boolean)
      : '';
    const h3 = String(
      targetH3
      || placement?.h3_index_res14
      || mutationH3
      || ''
    ).trim().toLowerCase();

    const parsedQ = Number(targetQ ?? placement?.local_hex?.q);
    const parsedR = Number(targetR ?? placement?.local_hex?.r);
    const hasCoords = Number.isFinite(parsedQ) && Number.isFinite(parsedR);
    const activeRoomId = String(this.resolveActiveRoomId() || '').trim();
    const activeHex = hasCoords ? this.getActiveRoomHex(parsedQ, parsedR) : null;
    const normalizedH3 = h3 || String(activeHex?.hex_id || activeHex?.h3_index_res14 || '').trim().toLowerCase();
    const capabilities = this.resolveNavigationCapabilities(activeRoomId);
    const capability = (hasCoords ? this.resolveNavigationCapabilityAtHex(parsedQ, parsedR) : null)
      || capabilities.find((candidate) => {
        const candidateTargetH3 = String(
          candidate?.target_h3_index_res14 || candidate?.target_h3 || ''
        ).trim().toLowerCase();
        return candidateTargetH3 !== '' && normalizedH3 !== '' && candidateTargetH3 === normalizedH3;
      })
      || null;

    const placementLevelRaw = placement?.level_id;
    const placementLevelId = (placementLevelRaw !== undefined
      && placementLevelRaw !== null
      && String(placementLevelRaw).trim() !== ''
      && Number.isFinite(Number(placementLevelRaw)))
      ? Number(placementLevelRaw)
      : null;
    const capabilityLevelRaw = capability?.target_level_id;
    const capabilityLevelId = (capabilityLevelRaw !== undefined
      && capabilityLevelRaw !== null
      && String(capabilityLevelRaw).trim() !== ''
      && Number.isFinite(Number(capabilityLevelRaw)))
      ? Number(capabilityLevelRaw)
      : null;
    const destinationLevelId = placementLevelId !== null ? placementLevelId : capabilityLevelId;
    const destinationWorldId = String(placement?.world_id || capability?.world_id || '').trim();
    const destinationMapId = String(
      capability?.dungeon_switch?.map_id
      || capability?.destination_dungeon_id
      || capability?.destination_id
      || placement?.dungeon_id
      || ''
    ).trim();

    const currentLevelId = (scope.level_id !== undefined
      && scope.level_id !== null
      && String(scope.level_id).trim() !== ''
      && Number.isFinite(Number(scope.level_id)))
      ? Number(scope.level_id)
      : null;
    const currentWorldId = String(scope.world_id || '').trim();
    const currentMapId = String(
      scope.dungeon_id || this.dungeonData?.map_id || this.launchContext?.map_id || ''
    ).trim();

    const levelChanged = destinationLevelId !== null
      && currentLevelId !== null
      && destinationLevelId !== currentLevelId;
    const worldChanged = destinationWorldId !== ''
      && currentWorldId !== ''
      && destinationWorldId !== currentWorldId;
    const mapChanged = destinationMapId !== ''
      && currentMapId !== ''
      && destinationMapId !== currentMapId;
    if (!levelChanged && !worldChanged && !mapChanged) {
      return null;
    }

    const targetRoomId = String(
      placement?.room_id
      || capability?.target_room_id
      || capability?.targetRoomId
      || activeHex?.room_id
      || activeRoomId
    ).trim();
    const labelEntity = actorEntity || this._getStateValue('selectedEntity') || this.findLaunchPlayerEntity?.() || null;
    const actorLabel = String(_getEntityDisplayName(labelEntity) || '').trim() || 'Character';

    return {
      q: hasCoords ? parsedQ : null,
      r: hasCoords ? parsedR : null,
      h3: normalizedH3,
      targetRoomId: targetRoomId || activeRoomId,
      destinationMapId: destinationMapId || currentMapId,
      destinationLevelId,
      levelChanged: levelChanged || worldChanged,
      actorLabel,
    };
  }

  _prepareCombatMovementRefresh(context = {}) {
    const prepared = this._prepareCombatMovementDestinationRefresh(context);
    if (!prepared) {
      return null;
    }
    this._h3PendingDestinationScope = {
      map_id: prepared.destinationMapId,
      dungeon_level_id: prepared.destinationLevelId,
    };
    this._h3ForceRefresh = true;
    if (prepared.levelChanged) {
      const levelSuffix = Number.isFinite(Number(prepared.destinationLevelId))
        ? ` ${Number(prepared.destinationLevelId)}`
        : '';
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'info',
        text: `${prepared.actorLabel} changed elevation. Refreshing level${levelSuffix}.`,
      });
    }
    console.info('[GameShell] combat movement destination scope prepared', {
      actionType: String(context?.actionType || ''),
      destinationMapId: prepared.destinationMapId || null,
      destinationLevelId: prepared.destinationLevelId,
      targetH3: prepared.h3 || null,
    });
    return prepared;
  }

  _scheduleCombatMovementRefresh(prepared, { q = null, r = null, roomId = '' } = {}) {
    if (!prepared) {
      return;
    }
    this._h3MovementSequence = (this._h3MovementSequence || 0) + 1;
    this._h3LatestActorPosition = {
      roomId: String(roomId || prepared.targetRoomId || this.resolveActiveRoomId() || '').trim(),
      q: Number.isFinite(Number(q ?? prepared.q)) ? Number(q ?? prepared.q) : 0,
      r: Number.isFinite(Number(r ?? prepared.r)) ? Number(r ?? prepared.r) : 0,
      h3Index: String(prepared.h3 || '').toLowerCase(),
    };
    void this._refreshNativeScopeAfterMovement();
  }

  _setNativeScopeRefreshPending(pending, message = '') {
    const nextPending = Boolean(pending);
    const changed = nextPending !== this._nativeScopeRefreshPending;
    this._nativeScopeRefreshPending = nextPending;
    // The canvas keeps the current map visible while a refresh is pending;
    // only its non-map overlays (tokens/effects/selection) are hidden.
    this.canvas?.setSceneRefreshPending?.(nextPending);

    if (changed) {
      console.info('[GameShell] movement scope pending changed', {
        pending: nextPending,
        message,
      });
      this.bus?.emit('map:scope-refresh-pending', { pending: nextPending });
    }
    if (message) {
      const status = this.container.querySelector('[data-status="map-resolution"]');
      if (status) {
        status.textContent = String(message);
      }
    }
  }

  async _refreshNativeScopeAfterMovement() {
    if (this._h3ScopeRefreshRunning || this._nativeScopeDestroyed) {
      if (!this._nativeScopeDestroyed) {
        this._h3ScopeRefreshRerun = true;
      }
      return;
    }
    this._clearH3ScopePoll?.();
    this._h3ScopeRefreshRunning = true;
    this._h3ScopeRefreshRerun = false;
    try {
      while (!this._nativeScopeDestroyed) {
        const position = this._h3LatestActorPosition;
        const scope = this.mapVisualState?.map_meta?.h3_scope;
        if (!position || !scope) {
          return;
        }
        const destinationScope = this._h3PendingDestinationScope || null;
        const target = String(position.roomId) === String(this.resolveActiveRoomId() || '')
          ? this.getActiveRoomHex(position.q, position.r)
          : null;
        const sameRoom = String(position.roomId ?? '') === String(this.resolveActiveRoomId() || '');
        const fullDistrictScope = scope.full_district === true || scope.scope_mode === 'district_ring';
        const chunkChanged = !fullDistrictScope && Boolean(target?.h3_chunk_res11)
          && target.h3_chunk_res11 !== scope.h3_chunk_res11;
        if (!destinationScope
          && !this._h3ForceRefresh
          && !chunkChanged
          && sameRoom
          && target?.h3_chunk_res11
          && target.h3_chunk_res11 === scope.h3_chunk_res11) {
          return;
        }
        const movementSequence = this._h3MovementSequence;
        const motion = this.canvas?.tokens?.waitForMotion?.(this.findLaunchPlayerEntity());
        if (motion && typeof motion.then === 'function') {
          await motion;
        }
        if (movementSequence !== this._h3MovementSequence) continue;
        if (this._nativeScopeDestroyed) return;
        this._h3ForceRefresh = false;
        const wasPending = this._nativeScopeRefreshPending === true;
        if (!wasPending && (chunkChanged || !sameRoom || destinationScope)) {
          // The previous chunk's tokens no longer describe the destination scope;
          // drop their presentation and selection while the old renderer stays
          // visible until the authoritative bundle arrives.
          this.bus?.emit?.('room:entities-changed', {
            roomId: String(position.roomId ?? '') || null,
            entities: [],
          });
          this._setStateValue?.('selectedHex', null);
        }
        this._setNativeScopeRefreshPending(true);
        try {
          const refreshQuery = {
            map_id: destinationScope?.map_id || this.dungeonData?.map_id || this.launchContext?.map_id,
            refresh_manifest: true,
          };
          if (destinationScope && Number.isFinite(Number(destinationScope.dungeon_level_id))) {
            refreshQuery.dungeon_level_id = destinationScope.dungeon_level_id;
          }
          console.info('[GameShell] movement scope refresh start', {
            movementSequence,
            roomId: position.roomId,
            q: position.q,
            r: position.r,
            destinationMapId: refreshQuery.map_id || null,
            destinationLevelId: refreshQuery.dungeon_level_id ?? null,
          });
          await this.loadRuntimeStateBundle(refreshQuery);
          this._h3PendingDestinationScope = null;
          if (movementSequence !== this._h3MovementSequence) {
            continue;
          }
          // Pending stays set until applyRuntimeStateBundle accepts the
          // authoritative scope; a bundle that is still streaming keeps the
          // scope paused instead of re-enabling actions on stale data.
          console.info('[GameShell] movement scope refresh complete', { movementSequence });
        } catch (error) {
          if (movementSequence !== this._h3MovementSequence) {
            continue;
          }
          if (error?.code === 'h3_actor_moved_during_hydration') {
            continue;
          }
          if (error?.code === 'runtime_state_superseded') {
            console.warn('[GameShell] H3 scope refresh superseded by newer runtime state.');
            return;
          }
          const refreshFailurePayload = error?.payload && typeof error.payload === 'object' ? error.payload : null;
          const refreshFailureCode = String(error?.code || refreshFailurePayload?.code || '').trim().toLowerCase();
          if (refreshFailureCode === 'district_loading' || refreshFailureCode === 'district_queued' || refreshFailureCode === 'district_generating') {
            const waitingStatus = refreshFailureCode === 'district_queued' ? 'queued' : 'loading';
            const serverRetryAfter = error?.retryAfter ?? refreshFailurePayload?.retryAfter ?? refreshFailurePayload?.retry_after;
            const retryAfterValue = Number(serverRetryAfter);
            const suppliedRetryAfter = serverRetryAfter !== undefined && serverRetryAfter !== null
              && Number.isFinite(retryAfterValue) && retryAfterValue > 0;
            const waitSeconds = suppliedRetryAfter ? retryAfterValue : 2;
            const waitingMessage = String(refreshFailurePayload?.message || refreshFailurePayload?.error || error?.message || '').trim();
            const waitingDistrict = refreshFailurePayload?.district || {};
            const scopeOrigin = String(
              this.mapVisualState?.map_meta?.h3_scope?.district_r10
              || this.mapVisualState?.map_meta?.h3_scope?.h3_r10
              || '',
            ).trim();
            const waitingR10 = String(
              waitingDistrict?.h3_r10
              || waitingDistrict?.district_id
              || refreshFailurePayload?.district_id
              || '',
            ).trim();
            const waitingBlocking = typeof waitingDistrict?.blocking === 'boolean'
              ? waitingDistrict.blocking
              : (!scopeOrigin || !waitingR10 || waitingR10 === scopeOrigin);
            waitingDistrict.blocking = waitingBlocking;
            const waitingEnvelope = {
              status: waitingStatus,
              blocking: waitingBlocking,
              message: waitingMessage,
              ...(suppliedRetryAfter ? { retryAfter: retryAfterValue } : {}),
              ...(typeof refreshFailurePayload?.retryable === 'boolean' ? { retryable: refreshFailurePayload.retryable } : {}),
              ...(waitingDistrict.source_id !== undefined ? { source_id: waitingDistrict.source_id } : {}),
              ...(waitingDistrict.source_id !== undefined ? { source: waitingDistrict.source_id } : {}),
              ...(waitingDistrict.source_version_id !== undefined ? { source_version_id: waitingDistrict.source_version_id } : {}),
              ...(waitingDistrict.source_version_id !== undefined ? { version: waitingDistrict.source_version_id } : {}),
              ...(waitingDistrict.job_key !== undefined ? { job_key: waitingDistrict.job_key } : {}),
              ...(waitingDistrict.job_key !== undefined ? { job: waitingDistrict.job_key } : {}),
              ...(waitingDistrict.h3_r10 !== undefined ? { h3_r10: waitingDistrict.h3_r10 } : {}),
              ...(refreshFailurePayload?.district_id !== undefined ? { district_id: refreshFailurePayload.district_id } : {}),
              ...(waitingDistrict.status ? { district: waitingDistrict } : {}),
              ...(waitingDistrict.stage !== undefined ? { stage: waitingDistrict.stage } : {}),
              ...(Array.isArray(waitingDistrict.stages) ? { stages: waitingDistrict.stages } : {}),
              ...(waitingDistrict.canonical_action !== undefined ? { canonical_action: waitingDistrict.canonical_action } : {}),
              ...(waitingDistrict.canonical_package_action !== undefined ? { canonical_package_action: waitingDistrict.canonical_package_action } : {}),
              ...(waitingDistrict.source_mode !== undefined ? { source_mode: waitingDistrict.source_mode } : {}),
            };
            if (waitingStatus === 'queued') {
              this._applyH3ScopeStatus?.(waitingEnvelope);
            } else {
              this._enterH3ScopeLoading?.(waitingEnvelope);
            }
            this._setNativeScopeRefreshPending(
              waitingBlocking,
              waitingStatus === 'queued'
                ? `District queued; ${waitingBlocking ? 'actions requiring this district are waiting on server data.' : 'the current district remains available.'}`
                : `District loading; ${waitingBlocking ? 'actions requiring this district are waiting on server data.' : 'the current district remains available.'}`,
            );
            return;
          }
          if (refreshFailureCode === 'district_failed' || refreshFailureCode === 'district_blocked') {
            const nextStatus = refreshFailureCode === 'district_blocked' ? 'blocked' : 'failed';
            const failureMessage = String(refreshFailurePayload?.message || refreshFailurePayload?.error || error?.message || '').trim();
            const failedDistrict = refreshFailurePayload?.district && typeof refreshFailurePayload.district === 'object' ? refreshFailurePayload.district : null;
            const scopeOrigin = String(
              this.mapVisualState?.map_meta?.h3_scope?.district_r10
              || this.mapVisualState?.map_meta?.h3_scope?.h3_r10
              || '',
            ).trim();
            const failedR10 = String(
              failedDistrict?.h3_r10
              || failedDistrict?.district_id
              || refreshFailurePayload?.district_id
              || '',
            ).trim();
            const failureBlocking = typeof failedDistrict?.blocking === 'boolean'
              ? failedDistrict.blocking
              : (!scopeOrigin || !failedR10 || failedR10 === scopeOrigin);
            this._applyH3ScopeStatus?.({
              status: nextStatus,
              blocking: failureBlocking,
              message: failureMessage,
              ...(typeof refreshFailurePayload?.retryable === 'boolean' ? { retryable: refreshFailurePayload.retryable } : {}),
              source: refreshFailurePayload?.district?.source_id ?? null,
              version: refreshFailurePayload?.district?.source_version_id ?? null,
              job: refreshFailurePayload?.district?.job_key ?? null,
              h3_r10: refreshFailurePayload?.district?.h3_r10 ?? refreshFailurePayload?.district_id ?? null,
              ...(failedDistrict ? { district: failedDistrict } : {}),
              ...(failedDistrict?.stage !== undefined ? { stage: failedDistrict.stage } : {}),
              ...(Array.isArray(failedDistrict?.stages) ? { stages: failedDistrict.stages } : {}),
            });
            this._h3PendingDestinationScope = null;
            this._h3ForceRefresh = true;
            this._setNativeScopeRefreshPending(
              failureBlocking,
              nextStatus === 'blocked'
                ? `District blocked; ${failureBlocking ? 'actions requiring this district cannot proceed.' : 'the current district remains available.'}`
                : `District failed to load; ${failureBlocking ? 'actions requiring this district cannot proceed.' : 'the current district remains available.'} Retry when ready.`,
            );
            return;
          }
          if (refreshFailureCode === 'district_not_applicable' || refreshFailureCode === 'district_not_applicable_vertical') {
            const notApplicableMessage = String(refreshFailurePayload?.message || refreshFailurePayload?.error || error?.message || '').trim();
            const naDistrict = refreshFailurePayload?.district && typeof refreshFailurePayload.district === 'object' ? refreshFailurePayload.district : null;
            const naVertical = refreshFailureCode === 'district_not_applicable_vertical'
              || naDistrict?.vertical === true
              || naDistrict?.is_vertical === true
              || refreshFailurePayload?.vertical === true
              || refreshFailurePayload?.is_vertical === true;
            this._applyH3ScopeStatus?.({
              status: 'not_applicable',
              message: notApplicableMessage,
              source: refreshFailurePayload?.district?.source_id ?? null,
              version: refreshFailurePayload?.district?.source_version_id ?? null,
              job: refreshFailurePayload?.district?.job_key ?? null,
              h3_r10: refreshFailurePayload?.district?.h3_r10 ?? refreshFailurePayload?.district_id ?? null,
              vertical: naVertical,
              ...(naVertical ? { is_vertical: true } : {}),
              ...(naDistrict ? { district: naDistrict } : {}),
              ...(naDistrict?.stage !== undefined ? { stage: naDistrict.stage } : {}),
              ...(Array.isArray(naDistrict?.stages) ? { stages: naDistrict.stages } : {}),
              ...(naDistrict?.canonical_action !== undefined ? { canonical_action: naDistrict.canonical_action } : {}),
              ...(naDistrict?.canonical_package_action !== undefined ? { canonical_package_action: naDistrict.canonical_package_action } : {}),
              ...(naDistrict?.source_mode !== undefined ? { source_mode: naDistrict.source_mode } : {}),
            });
            this._h3PendingDestinationScope = null;
            this._h3ForceRefresh = true;
            this._setNativeScopeRefreshPending(
              true,
              'Not applicable on this map (vertical area); the current map remains available.',
            );
            return;
          }
          console.error('[GameShell] H3 scope refresh failed:', error);
          this._h3PendingDestinationScope = null;
          this._h3ForceRefresh = true;
          this._setNativeScopeRefreshPending(
            true,
            'Map refresh failed; the current map remains available. Change resolution to retry.',
          );
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System',
            kind: 'error',
            text: 'Unable to refresh the nearby map after movement.',
          });
          return;
        }
        if (movementSequence === this._h3MovementSequence) {
          return;
        }
      }
    } finally {
      this._h3ScopeRefreshRunning = false;
      if (this._h3ScopeRefreshRerun && !this._nativeScopeDestroyed) {
        this._h3ScopeRefreshRerun = false;
        void this._refreshNativeScopeAfterMovement();
      }
    }
  }

  _resolveEntityForAuthoritativeRef(actorRef = '') {
    const normalizedRef = String(actorRef || '').trim();
    if (!normalizedRef || !this.entityManager) {
      return null;
    }

    const turnResolved = this.turnManagementSystem?.resolveEntityFromServerId?.(normalizedRef) || null;
    if (turnResolved) {
      return turnResolved;
    }

    return this.entityManager.getEntitiesWith('PositionComponent').find((entity) => (
      String(this.getEntityInstanceRef(entity) || '').trim() === normalizedRef
      || String(entity?.dcEntityInstanceId || '').trim() === normalizedRef
      || String(entity?.id || '').trim() === normalizedRef
    )) || null;
  }

  _emitActiveRoomEntitiesChanged() {
    if (!this.bus || !this.entityManager) {
      return;
    }

    this.bus.emit('room:entities-changed', {
      roomId: String(this.resolveActiveRoomId() || this.activeRoomId || '').trim() || null,
      entities: this.entityManager.getEntitiesWith('PositionComponent', 'RenderComponent'),
    });
  }

  _syncEncounterPlacementsFromRuntimeSnapshot(snapshot = null) {
    const gameState = snapshot?.gameState && typeof snapshot.gameState === 'object'
      ? snapshot.gameState
      : null;
    const initiativeOrder = Array.isArray(gameState?.initiative_order) ? gameState.initiative_order : [];
    if (!this.entityManager || initiativeOrder.length === 0) {
      return;
    }

    let applied = false;
    for (const participant of initiativeOrder) {
      if (!participant || typeof participant !== 'object') {
        continue;
      }

      const actorRef = String(participant.entity_id || '').trim();
      const selectedActorRef = String(
        this.launchCharacter?.instance_id
        || this.launchCharacter?.instanceId
        || ''
      ).trim();
      if (actorRef === selectedActorRef) {
        continue;
      }
      const roomId = String(
        participant.room_id
        || gameState?.active_room_id
        || snapshot?.activeRoomId
        || this.resolveActiveRoomId()
        || this.activeRoomId
        || ''
      ).trim();
      const h3 = String(participant.position_h3 || participant.h3_index_res14 || '').trim().toLowerCase();
      let q = NaN;
      let r = NaN;
      if (h3) {
        for (const room of Object.values(this.mapVisualState?.topology?.rooms || {})) {
          const hex = Array.isArray(room?.hexes)
            ? room.hexes.find((entry) => String(entry?.h3_index_res14 || entry?.h3_index || '').trim().toLowerCase() === h3)
            : null;
          if (hex && Number.isFinite(Number(hex.q)) && Number.isFinite(Number(hex.r))) {
            q = Number(hex.q);
            r = Number(hex.r);
            break;
          }
        }
      }
      if (!actorRef || !roomId || !Number.isFinite(q) || !Number.isFinite(r)) {
        continue;
      }

      const entity = this._resolveEntityForAuthoritativeRef(actorRef);
      if (!entity) {
        continue;
      }

      const position = entity.getComponent?.('PositionComponent') || null;
      const currentRoomId = String(entity?.placement?.room_id || position?.roomId || '').trim();
      if (currentRoomId === roomId && Number(position?.q) === q && Number(position?.r) === r) {
        continue;
      }

      this.applyLocalEntityPlacement(entity, roomId, q, r);
      applied = true;
    }

    if (applied) {
      this._emitActiveRoomEntitiesChanged();
    }
  }

  async applyAuthoritativeMovementDelta(delta = {}) {
    const actorId = String(delta.actorId || '').trim();
    const targetH3 = String(delta.toH3 || '').trim().toLowerCase();
    if (!actorId || !targetH3) {
      throw new Error('campaign_actor_move_delta_invalid');
    }
    if (this._actorMovesPending?.has?.(actorId)) {
      return true;
    }
    const entity = (this.entityManager?.getAllEntities?.() || [])
      .find((candidate) => this.getEntityInstanceRef(candidate) === actorId)
      || (String(this.launchCharacter?.instance_id || '') === actorId ? this.findLaunchPlayerEntity?.() : null);
    if (!entity) {
      return false;
    }
    const rendered = this.canvas?.app?.findHexByH3?.(targetH3);
    const roomId = String(
      delta.dungeonId
      || rendered?.roomHexData?.room_id
      || entity?.placement?.room_id
      || ''
    ).trim();
    if (!roomId) {
      return false;
    }
    const q = Number(rendered?.hexData?.q ?? rendered?.roomHexData?.q ?? delta.localHex?.q);
    const r = Number(rendered?.hexData?.r ?? rendered?.roomHexData?.r ?? delta.localHex?.r);
    if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r)) {
      return false;
    }
    this.applyLocalEntityPlacement(entity, roomId, q, r, targetH3, {
      suppressNativeMovementRefresh: true,
    });
    return true;
  }

  _projectAuthoritativeMovementEvents(events = []) {
    if (!Array.isArray(events) || events.length === 0 || !this.entityManager) {
      return;
    }

    const movementTypes = new Set(['stride', 'step', 'crawl', 'climb', 'swim', 'fly', 'leap', 'sneak', 'burrow', 'forced_movement']);
    let applied = false;
    for (const event of events) {
      if (!event || typeof event !== 'object') {
        continue;
      }

      const rawType = String(event.type || '').trim().toLowerCase();
      const normalizedType = rawType.startsWith('npc_') ? rawType.slice(4) : rawType;
      if (!movementTypes.has(normalizedType)) {
        continue;
      }

      const data = event.data && typeof event.data === 'object' ? event.data : {};
      const resolutionEnvelope = data?.resolution_envelope && typeof data.resolution_envelope === 'object'
        ? data.resolution_envelope
        : null;
      if (
        !resolutionEnvelope
        || resolutionEnvelope.contract_version !== 'combat.resolution_envelope.v1'
        || resolutionEnvelope.kind !== 'combat_resolution_envelope'
        || !Array.isArray(resolutionEnvelope.packets)
      ) {
        throw new Error(`combat_movement_projection_contract_violation:${normalizedType}:resolution_envelope`);
      }
      const movementPacket = resolutionEnvelope.packets.find(
        (packet) => packet
          && typeof packet === 'object'
          && String(packet.kind || '').trim().toLowerCase() === 'movement_resolution'
      ) || null;
      if (!movementPacket) {
        throw new Error(`combat_movement_projection_contract_violation:${normalizedType}:movement_packet`);
      }
      const actorRef = String(movementPacket?.actor_entity_ref || event.actor || '').trim();
      const toHex = movementPacket?.to_hex && typeof movementPacket.to_hex === 'object'
        ? movementPacket.to_hex
        : null;
      const roomId = String(
        data?.room_id
        || movementPacket?.metadata?.room_id
        || this.resolveActiveRoomId()
        || this.activeRoomId
        || ''
      ).trim();
      const q = Number(toHex?.q);
      const r = Number(toHex?.r);
      const h3Index = String(toHex?.h3_index_res14 || toHex?.h3_index || '').trim().toLowerCase();
      if (!actorRef || !roomId || !Number.isFinite(q) || !Number.isFinite(r)) {
        continue;
      }

      const entity = this._resolveEntityForAuthoritativeRef(actorRef);
      if (!entity) {
        continue;
      }

      this.applyLocalEntityPlacement(entity, roomId, q, r, h3Index);
      applied = true;
    }

    if (applied) {
      this._emitActiveRoomEntitiesChanged();
    }
  }

  buildCombatDragMovementPlan(entity, targetQ, targetR) {
    const position = entity?.getComponent?.('PositionComponent') || null;
    const movement = entity?.getComponent?.('MovementComponent') || null;
    if (!position || !movement || !this.movementSystem?.findPath) {
      return { valid: false, reason: 'Combat movement context is unavailable.' };
    }
    if (!this.isCombatDragActorTurn(entity)) {
      return { valid: false, reason: 'Only the active turn actor can drag-move during combat.' };
    }

    const actionsRemaining = Number(this.gameCoordinator?.phaseManager?.turn?.actions_remaining ?? movement?.actionsRemaining ?? 0);
    const movementSpeed = Number(movement?.movementSpeed ?? movement?.movementRemaining);
    const hexCost = 5;
    if (!Number.isFinite(actionsRemaining) || actionsRemaining <= 0) {
      return { valid: false, reason: 'No movement actions remain.' };
    }
    if (!Number.isFinite(movementSpeed) || movementSpeed <= 0) {
      return { valid: false, reason: 'Actor has no movement speed.' };
    }

    const maxHexes = Math.floor((movementSpeed * actionsRemaining) / hexCost);
    const path = this.movementSystem.findPath(
      Number(position.q),
      Number(position.r),
      Number(targetQ),
      Number(targetR),
      Math.max(0, maxHexes),
    );
    const pathHexes = Array.isArray(path) ? Math.max(0, path.length - 1) : null;
    if (pathHexes === null) {
      return { valid: false, reason: 'No reachable combat path to that hex.' };
    }
    if (pathHexes < 1) {
      return { valid: true, noop: true };
    }
    if (pathHexes === 1) {
      return {
        valid: true,
        actionType: 'step',
        actionCost: 1,
        distanceFt: hexCost,
      };
    }

    const distanceFt = pathHexes * hexCost;
    const actionCost = Math.ceil(distanceFt / movementSpeed);
    if (actionCost > actionsRemaining) {
      return {
        valid: false,
        reason: `Movement requires ${actionCost} actions but only ${actionsRemaining} remain.`,
      };
    }

    return {
      valid: true,
      actionType: 'stride',
      actionCost,
      distanceFt,
    };
  }

  buildMovementHighlightBands(entity) {
    const position = entity?.getComponent?.('PositionComponent') || null;
    const movement = entity?.getComponent?.('MovementComponent') || null;
    const activeRoom = this.getActiveRoomData();
    if (!position || !movement || !this.movementSystem || !Array.isArray(activeRoom?.hexes)) {
      return null;
    }

    const movementSpeed = Number(movement?.movementSpeed ?? movement?.movementRemaining);
    const hexCost = 5;
    const combatActionsRemaining = Number(this.gameCoordinator?.phaseManager?.turn?.actions_remaining ?? 0) || 0;
    const maxActions = this.isLiveCombatEncounterActive()
      ? Math.max(0, Math.min(3, combatActionsRemaining))
      : 1;
    const maxHexes = Number.isFinite(movementSpeed) && movementSpeed > 0
      ? Math.floor((movementSpeed * maxActions) / hexCost)
      : 0;
    if (maxHexes <= 0) {
      return null;
    }

    const bands = { step: [], stride1: [], stride2: [], stride3: [] };
    const maxStrideOneHexes = Math.max(1, Math.floor(movementSpeed / hexCost));

    activeRoom.hexes.forEach((hex) => {
      const q = Number(hex?.q);
      const r = Number(hex?.r);
      if (!Number.isFinite(q) || !Number.isFinite(r)) {
        return;
      }
      if (q === Number(position.q) && r === Number(position.r)) {
        return;
      }

      const validation = this.resolveMapDragDropValidation(entity, q, r);
      if (!validation.valid) {
        return;
      }

      const path = this.movementSystem.findPath(
        Number(position.q),
        Number(position.r),
        q,
        r,
        Math.max(0, maxHexes),
      );
      const pathHexes = Array.isArray(path) ? Math.max(0, path.length - 1) : null;
      if (pathHexes === null || pathHexes < 1) {
        return;
      }

      if (pathHexes === 1) {
        bands.step.push({ q, r });
        return;
      }

      const actionBand = Math.ceil(pathHexes / maxStrideOneHexes);
      if (actionBand === 1) {
        bands.stride1.push({ q, r });
      } else if (actionBand === 2) {
        bands.stride2.push({ q, r });
      } else if (actionBand === 3) {
        bands.stride3.push({ q, r });
      }
    });

    return bands;
  }

  showMovementHighlightBandsForEntity(entity) {
    const bands = this.buildMovementHighlightBands(entity);
    this._setStateValue('movementRange', bands);
    this.canvas?.app?.renderMovementBandOverlay?.(bands || {});
  }

  clearMovementHighlightBands() {
    this._setStateValue('movementRange', null);
    this.canvas?.app?.clearMovementBandOverlay?.();
  }

  _refreshMovementSurfaceIndex() {
    const byKey = new Map();
    const byCoord = new Map();
    const byH14 = new Map();
    const scope = this._canonicalScope && typeof this._canonicalScope === 'object'
      ? this._canonicalScope
      : {};
    const projections = [
      ...Object.values(scope.activeProjections || {}),
      ...Object.values(scope.cachedProjections || {}),
    ];
    for (const projection of projections) {
      const levelId = Number(projection?.level_id);
      const worldId = String(projection?.world_id || '').trim();
      const surfaceId = String(projection?.runtime_dungeon_id || projection?.surface_id || '').trim();
      if (!Number.isInteger(levelId) || !worldId || !surfaceId) continue;
      for (const hex of (Array.isArray(projection?.layout?.hexes) ? projection.layout.hexes : [])) {
        const h14 = String(hex?.h3_index_res14 || hex?.hex_id || '').trim().toLowerCase();
        const q = Number(hex?.h3_tactical_q ?? hex?.q);
        const r = Number(hex?.h3_tactical_r ?? hex?.r);
        if (!h14 || !Number.isFinite(q) || !Number.isFinite(r)) continue;
        const node = {
          h14,
          worldId,
          levelId,
          surfaceId,
          q,
          r,
          cell: hex,
        };
        const key = this._movementSurfaceKey(node);
        if (byKey.has(key)) {
          continue;
        }
        byKey.set(key, node);
        const coordKey = `${q}:${r}`;
        if (!byCoord.has(coordKey)) byCoord.set(coordKey, []);
        byCoord.get(coordKey).push(node);
        if (!byH14.has(h14)) byH14.set(h14, []);
        byH14.get(h14).push(node);
      }
    }
    this._movementSurfaceIndex = { byKey, byCoord, byH14 };
  }

  _movementSurfaceKey(node) {
    const levelId = Number(node?.levelId);
    const h14 = String(node?.h14 || '').trim().toLowerCase();
    return Number.isInteger(levelId) && h14 ? `${levelId}:${h14}` : '';
  }

  _actorMovementSurfaceNode(entity) {
    const h14 = String(this.getEntityH3?.(entity) || '').trim().toLowerCase();
    const positionLevel = entity?.dcStatePayload?.placement?.level_id
      ?? entity?.dcEntityPayload?.placement?.level_id
      ?? entity?.placement?.level_id
      ?? this.mapVisualState?.map_meta?.h3_scope?.level_id;
    const levelId = Number(positionLevel);
    return Number.isInteger(levelId) && h14
      ? this._movementSurfaceIndex?.byKey?.get(`${levelId}:${h14}`) || null
      : null;
  }

  _movementSurfaceForTarget(targetH3, targetHex = null) {
    const h14 = String(targetH3 || '').trim().toLowerCase();
    const candidates = this._movementSurfaceIndex?.byH14?.get(h14) || [];
    if (candidates.length === 1) return candidates[0];
    const roomId = String(targetHex?.room_id || this.resolveActiveRoomId?.() || '').trim();
    const levelId = Number(targetHex?.level_id ?? targetHex?.levelId ?? this.mapVisualState?.map_meta?.h3_scope?.level_id);
    return candidates.find((node) => (
      (!roomId || node.surfaceId === roomId)
      && (!Number.isInteger(levelId) || node.levelId === levelId)
    )) || null;
  }

  _normalizeMovementCell(cell, q, r) {
    if (!cell) return null;
    const impassableTerrain = new Set([
      'void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air',
    ]);
    const difficultTerrain = new Set([
      'natural_earth', 'natural_rock', 'rubble', 'mud', 'shallow_water', 'sand', 'ice', 'snow',
    ]);
    const greaterDifficultTerrain = new Set(['deep_water', 'thick_mud', 'dense_rubble']);
    const terrainType = String(cell.terrain_type || '').trim().toLowerCase();
    const movementObjects = Array.isArray(cell.movementObjects)
      ? cell.movementObjects
      : (Array.isArray(cell.objects) ? cell.objects : []);
    const objectBlocked = movementObjects.some((object) => (
      object?.passable === false || object?.blocks_movement === true
    ));
    const blocksSight = cell.blocks_sight === true || movementObjects.some((object) => (
      object?.blocks_sight === true || object?.opaque === true
    ));
    const passable = !impassableTerrain.has(terrainType)
      && (!Object.prototype.hasOwnProperty.call(cell, 'passable') || Boolean(cell.passable))
      && !objectBlocked;
    const movementCost = greaterDifficultTerrain.has(terrainType)
      ? 3
      : (difficultTerrain.has(terrainType) ? 2 : 1);
    const elevation = Number(cell.elevation_ft);
    return {
      passable,
      blocksSight,
      movementCost,
      elevationFt: Number.isFinite(elevation) ? elevation : null,
      h3: String(cell.h3_index_res14 || cell.hex_id || cell.h3_index || '').trim().toLowerCase(),
      q: Number(q),
      r: Number(r),
    };
  }

  _movementSurfaceCell(node) {
    const indexCell = node?.cell || null;
    const rendered = node?.h14
      ? this.canvas?.app?.findHexByH3?.(node.h14)?.roomHexData
      : null;
    const renderedLevel = Number(
      rendered?.level_id
      ?? this._viewedLevelId
      ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
    );
    return this._normalizeMovementCell(
      rendered && renderedLevel === node.levelId
        ? rendered
        : indexCell,
      node?.q,
      node?.r,
    );
  }

  _movementSurfaceCost(node) {
    const cell = this._movementSurfaceCell(node);
    if (!cell?.passable || !Number.isFinite(cell.elevationFt)) return Infinity;
    const occupantBuckets = this.mapVisualState?.occupants || {};
    const occupants = [
      ...(Array.isArray(occupantBuckets.party) ? occupantBuckets.party : []),
      ...(Array.isArray(occupantBuckets.entities) ? occupantBuckets.entities : []),
    ];
    for (const occupant of occupants) {
      const h14 = String(
        occupant?.h3_index_res14
        || occupant?.placement?.h3_index_res14
        || occupant?.placement?.h3Index
        || occupant?.hex_id
        || ''
      ).trim().toLowerCase();
      const roomId = String(occupant?.room_id || occupant?.placement?.room_id || '').trim();
      if (h14 === node.h14 && roomId === node.surfaceId
        && String(occupant?.occupant_id || occupant?.instance_id || '').trim()
          !== String(this.resolveLaunchCharacterStateId?.() || '')) {
        return Infinity;
      }
    }
    const entities = this.entityManager?.getEntitiesWith?.('PositionComponent', 'IdentityComponent') || [];
    for (const entity of entities) {
      if (String(this.getEntityH3?.(entity) || '').trim().toLowerCase() !== node.h14) continue;
      const identity = entity.getComponent('IdentityComponent');
      const level = Number(
        entity?.dcStatePayload?.placement?.level_id
        ?? entity?.placement?.level_id
        ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
      );
      if (level === node.levelId && identity?.blocksMovement?.()) return Infinity;
    }
    return cell.movementCost;
  }

  _isSharedLevelTransition(source, candidate) {
    if (!source || !candidate
      || source.worldId !== candidate.worldId
      || source.levelId === candidate.levelId
      || source.h14 !== candidate.h14
      || source.q !== candidate.q
      || source.r !== candidate.r) {
      return false;
    }
    const sourceCell = this._movementSurfaceCell(source);
    const candidateCell = this._movementSurfaceCell(candidate);
    if (!sourceCell?.passable || !candidateCell?.passable
      || !Number.isFinite(sourceCell.elevationFt)
      || !Number.isFinite(candidateCell.elevationFt)) {
      return false;
    }
    const sourceElevation = Number(sourceCell.elevationFt);
    const candidateElevation = Number(candidateCell.elevationFt);
    return Math.abs(candidateElevation - sourceElevation) <= 5
      || (sourceElevation === -20 && candidateElevation === 0)
      || (sourceElevation === 0 && candidateElevation === -20);
  }

  _movementSurfaceNeighbors(node, destination = null) {
    const source = this._movementSurfaceCell(node);
    if (!source || !Number.isFinite(source.elevationFt)) return [];
    const out = [];
    const destinationLevelId = Number(destination?.levelId);
    const sharedLevelCandidates = (
      this._movementSurfaceIndex?.byH14?.get(node.h14) || []
    ).filter((candidate) => (
      candidate.worldId === node.worldId
      && candidate.levelId !== node.levelId
      && Number.isInteger(destinationLevelId)
      && candidate.levelId === destinationLevelId
      && candidate.q === node.q
      && candidate.r === node.r
    ));
    for (const candidate of sharedLevelCandidates) {
      if (!this._isSharedLevelTransition(node, candidate)) continue;
      out.push(candidate);
    }
    for (const { q: dq, r: dr } of this.movementSystem.hexDirections) {
      const candidates = this._movementSurfaceIndex?.byCoord?.get(`${node.q + dq}:${node.r + dr}`) || [];
      for (const candidate of candidates) {
        if (candidate.h14 === node.h14) continue;
        if (candidate.worldId !== node.worldId) continue;
        if (candidate.levelId !== node.levelId) {
          if (!Number.isInteger(destinationLevelId)
            || candidate.levelId !== destinationLevelId) {
            continue;
          }
          const sharedOnCurrentLevel = (
            this._movementSurfaceIndex?.byH14?.get(candidate.h14) || []
          ).some((shared) => (
            shared.worldId === candidate.worldId
            && shared.levelId === node.levelId
            && shared.q === candidate.q
            && shared.r === candidate.r
          ));
          if (!sharedOnCurrentLevel) continue;
        }
        const next = this._movementSurfaceCell(candidate);
        if (!next || !Number.isFinite(next.elevationFt)) continue;
        if (next.passable === false) continue;
        if (Math.abs(next.elevationFt - source.elevationFt) > 5) continue;
        out.push(candidate);
      }
    }
    return out;
  }

  _resolveClientMovementCell(q, r) {
    const rendered = this.canvas?.app?.findHexByCoords?.(Number(q), Number(r)) || null;
    const cell = rendered?.roomHexData || null;
    return this._normalizeMovementCell(cell, Number(q), Number(r));
  }

  _facingForMovementDelta(deltaQ, deltaR) {
    const key = `${Number(deltaQ)}:${Number(deltaR)}`;
    const facing = {
      '0:-1': 0,
      '1:-1': 1,
      '1:0': 2,
      '0:1': 3,
      '-1:1': 4,
      '-1:0': 5,
    }[key];
    return Number.isInteger(facing) ? facing : null;
  }

  _orientationForFacing(facing) {
    return ['n', 'ne', 'se', 's', 'sw', 'nw'][Number(facing)] || '';
  }

  _buildClientMovementPath(entity, targetQ, targetR, targetH3, targetHex = null) {
    const position = entity?.getComponent?.('PositionComponent') || null;
    if (!position || !this.movementSystem?.findPath) {
      throw new Error('Client movement planning is unavailable.');
    }
    const start = this._actorMovementSurfaceNode(entity);
    const target = this._movementSurfaceForTarget(targetH3, targetHex);
    let coordinatePath = null;
    if (start && target && start.levelId === target.levelId) {
      coordinatePath = this.movementSystem.findSurfacePath(start, target);
    }
    else if (start && target) {
      const sourceTransitions = [];
      for (const [h3, candidates] of this._movementSurfaceIndex?.byH14 || []) {
        const sourceNode = candidates.find((candidate) => (
          candidate.h14 === h3
          && candidate.worldId === start.worldId
          && candidate.levelId === start.levelId
        ));
        const targetNode = candidates.find((candidate) => (
          candidate.h14 === h3
          && candidate.worldId === target.worldId
          && candidate.levelId === target.levelId
          && candidate.q === sourceNode?.q
          && candidate.r === sourceNode?.r
        ));
        if (!sourceNode || !targetNode) continue;
        const sourceCell = this._movementSurfaceCell(sourceNode);
        const targetCell = this._movementSurfaceCell(targetNode);
        if (!sourceCell?.passable || !targetCell?.passable
          || !Number.isFinite(sourceCell.elevationFt)
          || !Number.isFinite(targetCell.elevationFt)
          || Math.abs(targetCell.elevationFt - sourceCell.elevationFt) > 5) {
          continue;
        }
        sourceTransitions.push({
          h3,
          sourceNode,
          targetNode,
          distance: this.movementSystem.hexDistance(
            start.q,
            start.r,
            sourceNode.q,
            sourceNode.r,
          ),
        });
      }
      sourceTransitions.sort((left, right) => (
        left.distance - right.distance
        || left.h3.localeCompare(right.h3)
      ));
      const closest = sourceTransitions.find((transition) => {
        const sourcePath = this.movementSystem.findSurfacePath(start, transition.sourceNode);
        if (!Array.isArray(sourcePath) || sourcePath.length === 0) return false;
        transition.sourcePath = sourcePath;
        return true;
      }) || null;
      if (closest) {
        const targetPath = this.movementSystem.findSurfacePath(closest.targetNode, target);
        if (Array.isArray(targetPath) && targetPath.length > 0) {
          coordinatePath = [...closest.sourcePath, ...targetPath];
        }
      }
    }
    else {
      coordinatePath = this.movementSystem.findPath(
        Number(position.q),
        Number(position.r),
        Number(targetQ),
        Number(targetR),
      );
    }
    const endpoint = coordinatePath?.at?.(-1) || null;
    if (endpoint && start && target
      && endpoint.levelId === target.levelId
      && endpoint.h14 === target.h14) {
      const endpointCell = this._movementSurfaceCell(endpoint);
      const lowerBoundary = (
        this._movementSurfaceIndex?.byH14?.get(String(target.h14 || '').trim().toLowerCase())
        || []
      ).find((candidate) => (
        candidate.levelId < endpoint.levelId
        && endpointCell?.elevationFt === -20
        && this._isSharedLevelTransition(endpoint, candidate)
      ));
      if (lowerBoundary) coordinatePath = [...coordinatePath, lowerBoundary];
    }
    if (!Array.isArray(coordinatePath) || coordinatePath.length === 0) {
      throw new Error('No reachable client route exists for this destination.');
    }
    let previousStep = null;
    const pathSteps = coordinatePath.map((step) => {
      const h3 = String(step.h14 || '').trim().toLowerCase();
      if (!h3 && start && target) {
        throw new Error(`Client route cell ${step.q},${step.r} has no canonical H3 identity.`);
      }
      if (!h3) {
        const cell = this._resolveClientMovementCell(step.q, step.r);
        const pathStep = {
          h14: String(cell?.h3 || '').trim().toLowerCase(),
          levelId: Number(this.mapVisualState?.map_meta?.h3_scope?.level_id),
          worldId: String(this.mapVisualState?.map_meta?.h3_scope?.world_id || '').trim(),
        };
        const facing = previousStep
          ? this._facingForMovementDelta(Number(step.q) - Number(previousStep.q), Number(step.r) - Number(previousStep.r))
          : null;
        if (Number.isInteger(facing)) {
          pathStep.facing = facing;
          pathStep.orientation = this._orientationForFacing(facing);
        }
        previousStep = { q: step.q, r: step.r };
        return pathStep;
      }
      const pathStep = { h14: h3, levelId: step.levelId, worldId: step.worldId };
      const facing = previousStep
        ? this._facingForMovementDelta(Number(step.q) - Number(previousStep.q), Number(step.r) - Number(previousStep.r))
        : null;
      if (Number.isInteger(facing)) {
        pathStep.facing = facing;
        pathStep.orientation = this._orientationForFacing(facing);
      }
      previousStep = { q: step.q, r: step.r };
      return pathStep;
    });
    const path = pathSteps.map((step) => step.h14);
    if (path.at(-1) !== String(targetH3 || '').trim().toLowerCase()) {
      throw new Error('The client route does not end at the requested destination.');
    }
    const destinationNode = coordinatePath.at(-1) || null;
    const destination = start && target && destinationNode
      ? {
          worldId: String(destinationNode.worldId || '').trim(),
          levelId: Number(destinationNode.levelId),
          dungeonId: String(destinationNode.surfaceId || '').trim(),
          roomId: String(destinationNode.surfaceId || '').trim(),
          q: Number(destinationNode.q),
          r: Number(destinationNode.r),
        }
      : null;
    if (destination && (
      !destination.worldId
      || !Number.isInteger(destination.levelId)
      || !destination.dungeonId
      || !destination.roomId
      || !Number.isSafeInteger(destination.q)
      || !Number.isSafeInteger(destination.r)
    )) {
      return { path, pathSteps: start && target ? pathSteps : null, destination: null };
    }
    return { path, pathSteps: start && target ? pathSteps : null, destination };
  }

  async moveEntityWithinRoom(entity, roomId, q, r) {
    const targetHex = arguments[4] ?? null;
    const explicitLevelCapability = arguments[5] ?? null;
    const lifecycleStartedAt = typeof performance !== 'undefined' && performance.now
      ? performance.now()
      : Date.now();
    let lifecycleStageAt = lifecycleStartedAt;
    const lifecycleTimings = {};
    const markLifecycle = (stage) => {
      const now = typeof performance !== 'undefined' && performance.now
        ? performance.now()
        : Date.now();
      lifecycleTimings[`${stage}_ms`] = Number((now - lifecycleStageAt).toFixed(3));
      lifecycleTimings[`${stage}_total_ms`] = Number((now - lifecycleStartedAt).toFixed(3));
      lifecycleStageAt = now;
    };
    const campaignId = this.resolveCampaignId();
    const instanceId = this.getEntityInstanceRef(entity);
    console.info('[GameShell] movement', {
      stage: 'preflight',
      actorId: instanceId || null,
      campaignId: Number(campaignId || 0),
      roomId: String(roomId || '').trim() || null,
      targetQ: Number(q),
      targetR: Number(r),
    });
    if (!campaignId || !roomId || !instanceId) {
      return false;
    }
    const actorMovesPending = this._actorMovesPending ??= new Set();
    const actorQueuedMoves = this._actorQueuedMoves ??= new Map();
    const actorWaitingMoves = this._actorWaitingMoves ??= new Map();
    const hex = targetHex
      ?? this.canvas?.app?.findHexByCoords(Number(q), Number(r))?.roomHexData;
    const targetH3 = String(
      explicitLevelCapability?.target_h3_index_res14
      || this._resolveTargetH3ForCoords?.(q, r, hex)
      || hex?.hex_id || hex?.h3_index_res14 || hex?.h3_index
      || ''
    ).trim().toLowerCase();
    if (!targetH3) {
      this._rejectInvalidWaypoint(q, r, 'The selected hex is not a valid movement destination.');
      return false;
    }
    if (!explicitLevelCapability && hex?.is_visible === false && hex?.h3_scope_passive !== true) {
      this._rejectInvalidWaypoint(q, r, 'The selected hex is not currently visible.');
      return false;
    }
    if (!this._isExploredWaypoint(q, r)) {
      this._rejectInvalidWaypoint(q, r, 'Unexplored hexes are not valid waypoints.');
      return false;
    }
    const moveIntent = {
      entity,
      roomId: String(roomId || hex?.room_id || '').trim(),
      q: Number(q),
      r: Number(r),
      targetHex: hex,
      targetH3,
      levelCapability: explicitLevelCapability,
    };
    actorWaitingMoves.delete(instanceId);
    if (actorMovesPending.has(instanceId)) {
      actorQueuedMoves.set(instanceId, moveIntent);
      return true;
    }
    let movementConfirmed = false;
    const moveId = globalThis.crypto?.randomUUID?.()
      || `move-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    const moveLog = (stage, details = {}) => {
      console.info('[GameShell] movement', {
        moveId,
        stage,
        actorId: instanceId,
        campaignId,
        ...details,
      });
    };
    const waitForMoveMotion = async (movingEntity = entity) => {
      if (!this.canvas?.tokens?.waitForMotion) {
        moveLog('motion-skip', { reason: 'renderer_has_no_wait' });
        return;
      }
      let timer = null;
      const result = await Promise.race([
        this.canvas.tokens.waitForMotion(movingEntity).then(() => 'complete'),
        new Promise((resolve) => {
          timer = globalThis.setTimeout(() => resolve('timeout'), 5000);
        }),
      ]);
      if (timer !== null) {
        globalThis.clearTimeout(timer);
      }
      moveLog('motion-wait-finished', { result });
      if (result === 'timeout') {
        console.warn('[GameShell] movement animation wait timed out', { moveId, actorId: instanceId });
      }
    };
    actorMovesPending.add(instanceId);
    this.bus?.emit?.('canvas:movement-active', { entity, active: true });
    this._syncSharedH14LevelButton?.();
    moveLog('pending-added');
    const originalPosition = entity?.getComponent?.('PositionComponent') || null;
    const originalPlacement = originalPosition ? {
      roomId: String(roomId || '').trim(),
      q: Number(originalPosition.q),
      r: Number(originalPosition.r),
      h3: this.getEntityH3(entity),
      levelId: Number(
        entity?.placement?.level_id
        ?? entity?.dcStatePayload?.placement?.level_id
        ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
      ),
    } : null;
    let optimisticPlacement = null;
    let optimisticMovementCommitted = false;
    const originalViewedLevel = this._viewedLevelId;
    const originalFollowActorView = this._followActorView;
    const rollbackOptimistic = () => {
      if (optimisticPlacement && originalPlacement) {
        const rollbackEntity = this.findLaunchPlayerEntity?.() || entity;
        this.applyLocalEntityPlacement(
          rollbackEntity,
          originalPlacement.roomId,
          originalPlacement.q,
          originalPlacement.r,
          originalPlacement.h3,
          {
            suppressNativeMovementRefresh: true,
            levelId: originalPlacement.levelId,
          },
        );
      }
      if (this._viewedLevelId !== originalViewedLevel) {
        this._viewedLevelId = originalViewedLevel;
        this._followActorView = originalFollowActorView;
        this._applyViewedLevel?.();
      }
      optimisticPlacement = null;
    };
    try {
      let requestBody;
      if (this.mapVisualState?.map_meta?.h3_scope) {
        const levelCapability = explicitLevelCapability || null;
        if (levelCapability && (
          this.getEntityH3(entity) !== targetH3
          || levelCapability.target_h3_index_res14 !== targetH3
        )) {
          throw new Error('A shared-hex level switch must start at the actor’s current H14 cell.');
        }
        const surfaceRoute = levelCapability ? {
          path: [targetH3],
          pathSteps: null,
        } : this._buildClientMovementPath(entity, q, r, targetH3, hex);
        const path = surfaceRoute.path;
        const finalPathStep = surfaceRoute.pathSteps?.at?.(-1) || null;
        let destination = levelCapability ? {
          worldId: String(levelCapability.world_id || '').trim(),
          levelId: Number(levelCapability.target_level_id),
          dungeonId: String(
            levelCapability.dungeon_switch?.map_id
            || levelCapability.destination_dungeon_id
            || levelCapability.target_room_id
            || ''
          ).trim(),
          roomId: String(levelCapability.target_room_id || '').trim(),
          q: Number(q),
          r: Number(r),
        } : surfaceRoute.destination;
        const destinationWorldId = String(
          destination?.worldId
          || finalPathStep?.worldId
          || this.mapVisualState?.map_meta?.h3_scope?.world_id
          || ''
        ).trim();
        const destinationLevelId = Number(
          destination?.levelId
          ?? finalPathStep?.levelId
          ?? this.mapVisualState?.map_meta?.h3_scope?.level_id
        );
        if (!destinationWorldId || !Number.isInteger(destinationLevelId)) {
          throw new TypeError('The client movement destination requires world and level data.');
        }
        destination = {
          worldId: destinationWorldId,
          levelId: destinationLevelId,
          ...(destination?.dungeonId ? { dungeonId: String(destination.dungeonId).trim() } : {}),
          ...(destination?.roomId ? { roomId: String(destination.roomId).trim() } : {}),
          ...(Number.isSafeInteger(destination?.q) ? { q: Number(destination.q) } : {}),
          ...(Number.isSafeInteger(destination?.r) ? { r: Number(destination.r) } : {}),
        };
        requestBody = {
          moveId,
          actorId: instanceId,
          targetH3,
          path,
          ...(Array.isArray(surfaceRoute.pathSteps) ? { path_steps: surfaceRoute.pathSteps } : {}),
          ...(Number.isInteger(finalPathStep?.facing)
            ? { facing: finalPathStep.facing, orientation: finalPathStep.orientation }
            : {}),
          ...(destination ? { destination } : {}),
        };
        moveLog('client-path-ready', { stepCount: path.length });
      } else {
        throw new Error('Native H3 movement scope is unavailable.');
      }
      markLifecycle('target_resolve');
      moveLog('request-ready', requestBody);
      const actorLabel = _getEntityDisplayName(entity);
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'info',
        text: `Moving ${actorLabel}…`,
      });
      const requestController = new AbortController();
      const requestTimeout = globalThis.setTimeout(() => requestController.abort(), 30000);
      const responsePromise = fetch(`/api/campaign/${campaignId}/entity/${encodeURIComponent(instanceId)}/move`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        signal: requestController.signal,
        body: JSON.stringify(requestBody),
      }).finally(() => globalThis.clearTimeout(requestTimeout));
      if (!explicitLevelCapability) {
        const actorLevelId = Number(this.mapVisualState?.map_meta?.h3_scope?.level_id);
        const plannedSteps = (Array.isArray(requestBody.path) ? requestBody.path : [])
          .map((h3, index) => ({
            h3: String(h3 || '').trim().toLowerCase(),
            levelId: Number(requestBody.path_steps?.[index]?.levelId ?? actorLevelId),
            facing: requestBody.path_steps?.[index]?.facing,
            orientation: requestBody.path_steps?.[index]?.orientation,
          }));
        let optimisticPathComplete = plannedSteps.length > 0;
        const movingEntity = this.findLaunchPlayerEntity?.() || entity;
        let renderedSegment = [];
        const animateRenderedSegment = async () => {
          if (renderedSegment.length === 0) return true;
          const finalStep = renderedSegment.at(-1);
          const animatePath = this.canvas?.tokens?.animatePath;
          if (typeof animatePath === 'function') {
            const timeoutMs = Math.max(
              5000,
              Math.min(15000, renderedSegment.length * 1200),
            );
            let animationTimer = null;
            const outcome = await Promise.race([
              Promise.resolve(animatePath.call(
                this.canvas.tokens,
                movingEntity,
                renderedSegment,
              )).then(() => 'complete'),
              new Promise((resolve) => {
                animationTimer = globalThis.setTimeout(
                  () => resolve('timeout'),
                  timeoutMs,
                );
              }),
            ]);
            if (animationTimer !== null) {
              globalThis.clearTimeout(animationTimer);
            }
            if (outcome === 'timeout') {
              this.canvas.tokens.cancelMotion?.(movingEntity);
              moveLog('path-animation-timeout', {
                stepCount: renderedSegment.length,
                timeoutMs,
              });
              console.warn('[GameShell] movement path animation timed out', {
                moveId,
                actorId: instanceId,
                stepCount: renderedSegment.length,
                timeoutMs,
              });
            }
          }
          else {
            for (const step of renderedSegment) {
              this.applyLocalEntityPlacement(
                movingEntity,
                step.roomId,
                step.q,
                step.r,
                step.h3,
                {
                  suppressNativeMovementRefresh: true,
                  levelId: step.levelId,
                  facing: step.facing,
                  orientation: step.orientation,
                },
              );
              await waitForMoveMotion(movingEntity);
            }
          }
          this.applyLocalEntityPlacement(
            movingEntity,
            finalStep.roomId,
            finalStep.q,
            finalStep.r,
            finalStep.h3,
            {
              suppressNativeMovementRefresh: true,
              levelId: finalStep.levelId,
              facing: finalStep.facing,
              orientation: finalStep.orientation,
            },
          );
          optimisticPlacement = {
            roomId: finalStep.roomId,
            q: finalStep.q,
            r: finalStep.r,
            h3Index: finalStep.h3,
            levelId: finalStep.levelId,
          };
          moveLog('optimistic-path-segment-complete', {
            stepCount: renderedSegment.length,
            finalH3: finalStep.h3,
            levelId: finalStep.levelId,
          });
          renderedSegment = [];
          return true;
        };
        for (const plannedStep of plannedSteps) {
          if (Number.isInteger(plannedStep.levelId)
            && plannedStep.levelId !== this._viewedLevelId) {
            if (!(await animateRenderedSegment())) {
              optimisticPathComplete = false;
              break;
            }
            const position = movingEntity?.getComponent?.('PositionComponent') || null;
            const currentH3 = this.getEntityH3(movingEntity);
            if (position && currentH3) {
              this.applyLocalEntityPlacement(
                movingEntity,
                String(this.resolveActiveRoomId() || roomId),
                Number(position.q),
                Number(position.r),
                currentH3,
                {
                  suppressNativeMovementRefresh: true,
                  levelId: plannedStep.levelId,
                },
              );
            }
            this._viewedLevelId = plannedStep.levelId;
            this._followActorView = plannedStep.levelId === actorLevelId;
            const gridRendered = this._waitForCanvasGridRender();
            this._applyViewedLevel?.();
            await gridRendered;
            moveLog('optimistic-view-level-changed', {
              levelId: plannedStep.levelId,
              h3: plannedStep.h3,
            });
          }
          const rendered = this.canvas?.app?.findHexByH3(plannedStep.h3);
          const stepData = rendered?.roomHexData || null;
          const stepQ = Number(rendered?.hexData?.q ?? stepData?.q);
          const stepR = Number(rendered?.hexData?.r ?? stepData?.r);
          if (!stepData || !Number.isSafeInteger(stepQ) || !Number.isSafeInteger(stepR)) {
            optimisticPathComplete = false;
            moveLog('optimistic-path-step-unloaded', {
              h3: plannedStep.h3,
              levelId: plannedStep.levelId,
            });
            break;
          }
          const step = {
            h3: plannedStep.h3,
            q: stepQ,
            r: stepR,
            roomId: String(stepData.room_id || roomId).trim(),
            levelId: plannedStep.levelId,
            facing: plannedStep.facing,
            orientation: plannedStep.orientation,
          };
          renderedSegment.push(step);
        }
        if (optimisticPathComplete) await animateRenderedSegment();
        if (optimisticPathComplete) {
          moveLog('optimistic-path-complete', {
            stepCount: plannedSteps.length,
            finalH3: optimisticPlacement?.h3Index || null,
          });
          optimisticMovementCommitted = true;
        }
        else {
          rollbackOptimistic();
          moveLog('optimistic-path-skipped', {
            reason: 'client-path-level-or-cell-unavailable',
            stepCount: plannedSteps.length,
          });
        }
      }
      if (optimisticMovementCommitted && optimisticPlacement) {
        movementConfirmed = true;
        this._onNativeActorMovement(
          this.findLaunchPlayerEntity?.() || entity,
          optimisticPlacement.roomId,
          optimisticPlacement.q,
          optimisticPlacement.r,
        );
        void responsePromise
          .then((response) => {
            moveLog('background-persist-complete', {
              status: response.status,
              ok: response.ok,
            });
          })
          .catch((error) => {
            console.warn('[GameShell] background movement persistence failed', error);
          });
        moveLog('client-position-accepted', {
          h3: optimisticPlacement.h3Index,
          levelId: optimisticPlacement.levelId,
        });
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: 'system',
          text: `${actorLabel} move confirmed.`,
        });
        return true;
      }
      const response = await responsePromise;
      moveLog('response-received', {
        status: response.status,
        ok: response.ok,
      });
      markLifecycle('server_fetch');
      const payload = await response.json().catch(() => null);
      moveLog('response-parsed', payload);
      markLifecycle('response_parse');
      if (!response.ok || !payload?.success) {
        const rejection = String(payload?.error || payload?.message || '').trim();
        const retryable = payload?.retryable === true;
        const rejectionCode = String(payload?.code || '').trim().toLowerCase();
        const districtEnvelope = payload?.district && typeof payload.district === 'object' ? payload.district : {};
        if (rejectionCode === 'district_loading' || rejectionCode === 'district_generating') {
          const retryAfterValue = payload?.retryAfter ?? payload?.retry_after ?? districtEnvelope?.retryAfter;
          const retryAfterNumber = Number(retryAfterValue);
          const suppliedRetryAfter = retryAfterValue !== undefined && retryAfterValue !== null
            && Number.isFinite(retryAfterNumber) && retryAfterNumber >= 0;
          this._enterH3ScopeLoading?.({
            message: rejection || String(districtEnvelope?.message || '').trim(),
            ...(suppliedRetryAfter ? { retryAfter: retryAfterNumber } : {}),
            district: districtEnvelope,
            source: districtEnvelope?.source_id ?? districtEnvelope?.source ?? null,
            version: districtEnvelope?.source_version_id ?? districtEnvelope?.version ?? null,
            job: districtEnvelope?.job_key ?? districtEnvelope?.job ?? null,
          });
          actorWaitingMoves.set(instanceId, {
            ...moveIntent,
            moveId,
            districtR10: String(
              payload?.retryCursor?.districtId
              || districtEnvelope?.h3_r10
              || districtEnvelope?.district_id
              || ''
            ).trim(),
          });
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System',
            kind: 'info',
            text: rejection
              ? `Move paused (${response.status}): ${rejection}`
              : (rejectionCode === 'district_generating'
                ? `Move paused (${response.status}): District Generating — please wait.`
                : `Move paused (${response.status}): the destination district is loading.`),
          });
          return false;
        }
        if (rejectionCode === 'district_queued') {
          const retryAfterValue = payload?.retryAfter ?? payload?.retry_after ?? districtEnvelope?.retryAfter;
          const retryAfterNumber = Number(retryAfterValue);
          const suppliedRetryAfter = retryAfterValue !== undefined && retryAfterValue !== null
            && Number.isFinite(retryAfterNumber) && retryAfterNumber >= 0;
          this._applyH3ScopeStatus?.({
            status: 'queued',
            message: rejection || String(districtEnvelope?.message || '').trim(),
            ...(suppliedRetryAfter ? { retryAfter: retryAfterNumber } : {}),
            ...(typeof payload?.retryable === 'boolean' ? { retryable: payload.retryable } : {}),
            district: districtEnvelope,
            source: districtEnvelope?.source_id ?? districtEnvelope?.source ?? null,
            version: districtEnvelope?.source_version_id ?? districtEnvelope?.version ?? null,
            job: districtEnvelope?.job_key ?? districtEnvelope?.job ?? null,
            h3_r10: districtEnvelope?.h3_r10 ?? districtEnvelope?.district_id ?? null,
          });
          actorWaitingMoves.set(instanceId, {
            ...moveIntent,
            moveId,
            districtR10: String(
              payload?.retryCursor?.districtId
              || districtEnvelope?.h3_r10
              || districtEnvelope?.district_id
              || ''
            ).trim(),
          });
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System',
            kind: 'info',
            text: rejection
              ? `Move paused (${response.status}): ${rejection}`
              : `Move paused (${response.status}): the destination district is queued.`,
          });
          return false;
        }
        if (rejectionCode === 'district_not_applicable' || rejectionCode === 'district_not_applicable_vertical') {
          const naVertical = rejectionCode === 'district_not_applicable_vertical'
            || districtEnvelope?.vertical === true
            || districtEnvelope?.is_vertical === true
            || payload?.vertical === true
            || payload?.is_vertical === true;
          this._applyH3ScopeStatus?.({
            status: 'not_applicable',
            message: rejection || String(districtEnvelope?.message || '').trim(),
            source: districtEnvelope?.source_id ?? districtEnvelope?.source ?? null,
            version: districtEnvelope?.source_version_id ?? districtEnvelope?.version ?? null,
            job: districtEnvelope?.job_key ?? districtEnvelope?.job ?? null,
            h3_r10: districtEnvelope?.h3_r10 ?? districtEnvelope?.district_id ?? null,
            vertical: naVertical,
            ...(naVertical ? { is_vertical: true } : {}),
            ...(Object.keys(districtEnvelope || {}).length > 0 ? { district: districtEnvelope } : {}),
          });
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System',
            kind: 'error',
            text: rejection
              ? `Move rejected (not applicable): ${rejection}`
              : `Move rejected (${response.status}): that target is not applicable on this map.`,
          });
          return false;
        }
        if (rejectionCode === 'active_encounter') {
          void this.syncCoordinatorStateFromServer(roomId, { reportBackendWait: false });
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System',
            kind: 'info',
            text: rejection || 'Combat is active. Use the turn movement action.',
          });
          return false;
        }
        if (rejectionCode === 'district_failed' || rejectionCode === 'district_blocked' || rejectionCode === 'district_missing') {
          const nextStatus = rejectionCode === 'district_blocked'
            ? 'blocked'
            : (rejectionCode === 'district_missing' ? 'missing' : 'failed');
          this._applyH3ScopeStatus?.({
            status: nextStatus,
            message: rejection || String(districtEnvelope?.message || '').trim(),
            retryAfter: payload?.retryAfter ?? payload?.retry_after ?? districtEnvelope?.retryAfter ?? null,
            retryable: retryable,
            source: districtEnvelope?.source_id ?? districtEnvelope?.source ?? null,
            version: districtEnvelope?.source_version_id ?? districtEnvelope?.version ?? null,
            job: districtEnvelope?.job_key ?? districtEnvelope?.job ?? null,
            h3_r10: districtEnvelope?.h3_r10 ?? districtEnvelope?.district_id ?? null,
            actorId: instanceId,
            targetH3: requestBody.targetH3,
            ...(Object.keys(districtEnvelope || {}).length > 0 ? { district: districtEnvelope } : {}),
          });
          this.bus?.emit?.('chat:system-message', {
            speaker: 'System',
            kind: 'error',
            text: rejection
              ? `Move rejected (${response.status}): ${rejection}`
              : `Move rejected by the server (${response.status}).`,
          });
          return false;
        }
        console.warn('[GameShell] room move rejected', { status: response.status, code: rejectionCode || null });
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: retryable ? 'info' : 'error',
          text: rejection
            ? `${retryable ? 'Move paused' : 'Move rejected'} (${response.status}): ${rejection}`
            : `Move rejected by the server (${response.status}).`,
        });
        return false;
      }

      const responseActorId = String(payload?.data?.actorId || '').trim();
      const responseMoveId = String(payload?.data?.moveId || '').trim();
      const responseRequestedTargetH3 = String(payload?.data?.requestedTargetH3 || '').trim().toLowerCase();
      const responseTargetH3 = String(payload?.data?.targetH3 || '').trim().toLowerCase();
      const responseWorldId = String(payload?.data?.worldId || '').trim();
      const responseLevelId = Number(payload?.data?.levelId ?? NaN);
      const scopeLevelRaw = this.mapVisualState?.map_meta?.h3_scope?.level_id;
      const parsedScopeLevelId = (scopeLevelRaw !== undefined && scopeLevelRaw !== null && String(scopeLevelRaw).trim() !== '')
        ? Number(scopeLevelRaw)
        : Number(this.launchContext?.position_level_id ?? 0);
      const currentLevelId = Number.isFinite(parsedScopeLevelId) ? parsedScopeLevelId : 0;
      const expectedTargetH3 = String(requestBody.targetH3 || '').trim().toLowerCase();
      if (responseMoveId !== moveId
        || responseActorId !== instanceId
        || responseRequestedTargetH3 !== expectedTargetH3
        || !responseTargetH3) {
        throw new Error('The server returned a result for a different movement request.');
      }
      if (requestBody.destination && (
        responseLevelId !== requestBody.destination.levelId
        || responseWorldId !== requestBody.destination.worldId
        || responseTargetH3 !== expectedTargetH3
      )) {
        throw new Error('The level switch returned a different world, level, or H14 cell.');
      }
      const stateRevision = Number(payload?.data?.stateRevision);
      const deltaEventId = Number(payload?.data?.delta?.id);
      if (Number.isSafeInteger(stateRevision)) {
        this.gameCoordinator?.runtimeStateStore?.commitAppliedRevision?.(
          stateRevision,
          Number.isSafeInteger(deltaEventId) ? deltaEventId : 0,
          instanceId,
        );
      }
      const path = Array.isArray(payload?.data?.path) ? payload.data.path : [];
      const finalH3 = responseTargetH3;
      const levelChanged = Number.isInteger(responseLevelId) && responseLevelId !== currentLevelId;
      const destinationCapability = levelChanged
        ? (explicitLevelCapability || this.resolveNavigationCapabilityAtHex(q, r)
          || this.resolveNavigationCapabilities(this.resolveActiveRoomId()).find((capability) => {
            const targetH3 = String(capability?.target_h3_index_res14 || capability?.target_h3 || '').trim().toLowerCase();
            return targetH3 !== '' && targetH3 === responseTargetH3;
          })
          || null)
        : null;
      const destinationMapId = String(
        destinationCapability?.dungeon_switch?.map_id
        || destinationCapability?.destination_dungeon_id
        || destinationCapability?.destination_id
        || ''
      ).trim();
      const targetMapId = String(payload?.data?.mapId || '').trim();
      const currentMapId = String(
        this.mapVisualState?.map_meta?.h3_scope?.dungeon_id
        || this.dungeonData?.map_id
        || this.launchContext?.map_id
        || ''
      ).trim();
      const mapChanged = targetMapId !== '' && targetMapId !== currentMapId;
      // A shared-hex switch has no planar motion. The destination scope
      // places the actor at that H14 using its own render coordinates.
      let finalClientPlacement = optimisticPlacement;
      const animateOnCurrentLevel = !finalClientPlacement && !(explicitLevelCapability && levelChanged);
      const animationStepCount = animateOnCurrentLevel ? Math.max(path.length, 1) : 0;
      let requiresAuthoritativeRefresh = false;
      moveLog('animation-start', { animationStepCount, finalH3 });
      if (animateOnCurrentLevel) {
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: 'info',
          text: `Server confirmed ${actorLabel}'s move. Animating ${animationStepCount} ${animationStepCount === 1 ? 'hex' : 'hexes'}.`,
        });
      }
      if (animateOnCurrentLevel && path.length > 0) {
        lifecycleTimings.path_step_ms = [];
        for (const [pathIndex, step] of path.entries()) {
          const stepStartedAt = typeof performance !== 'undefined' && performance.now
            ? performance.now()
            : Date.now();
          const stepH3 = String(step || '').trim().toLowerCase();
          const stepLevelId = Number(requestBody.path_steps?.[pathIndex]?.levelId ?? currentLevelId);
          const movingEntity = this.findLaunchPlayerEntity?.() || entity;
          if (Number.isInteger(stepLevelId) && stepLevelId !== this._viewedLevelId) {
            const position = movingEntity?.getComponent?.('PositionComponent') || null;
            const currentH3 = this.getEntityH3(movingEntity);
            if (position && currentH3) {
              this.applyLocalEntityPlacement(
                movingEntity,
                String(this.resolveActiveRoomId() || roomId),
                Number(position.q),
                Number(position.r),
                currentH3,
                {
                  suppressNativeMovementRefresh: true,
                  levelId: stepLevelId,
                },
              );
            }
            this._viewedLevelId = stepLevelId;
            this._followActorView = stepLevelId === currentLevelId;
            const gridRendered = this._waitForCanvasGridRender();
            this._applyViewedLevel?.();
            await gridRendered;
          }
          const renderedHex = this.canvas?.app?.findHexByH3(stepH3);
          const stepData = renderedHex?.roomHexData || null;
          const stepQ = Number(renderedHex?.hexData?.q ?? stepData?.q);
          const stepR = Number(renderedHex?.hexData?.r ?? stepData?.r);
          const stepRoomId = String(stepData?.room_id || roomId).trim();
          if (!stepH3) {
            throw new Error(`The movement path hex ${stepH3 || 'unknown'} is not loaded.`);
          }
          if (!stepData || !Number.isFinite(stepQ) || !Number.isFinite(stepR)) {
            requiresAuthoritativeRefresh = true;
            moveLog('path-step-skipped-unloaded', { h3: stepH3 });
            continue;
          }
          moveLog('path-step-start', { h3: stepH3, q: stepQ, r: stepR, roomId: stepRoomId });
          this.applyLocalEntityPlacement(
            movingEntity,
            stepRoomId || roomId,
            stepQ,
            stepR,
            stepH3,
            {
              suppressNativeMovementRefresh: true,
              levelId: stepLevelId,
              facing: requestBody.path_steps?.[pathIndex]?.facing,
              orientation: requestBody.path_steps?.[pathIndex]?.orientation,
            }
          );
          finalClientPlacement = {
            roomId: stepRoomId || roomId,
            q: stepQ,
            r: stepR,
            h3Index: stepH3,
          };
          await waitForMoveMotion(movingEntity);
          moveLog('path-step-complete', { h3: stepH3 });
          const stepNow = typeof performance !== 'undefined' && performance.now
            ? performance.now()
            : Date.now();
          lifecycleTimings.path_step_ms.push(Number((stepNow - stepStartedAt).toFixed(3)));
        }
      } else if (animateOnCurrentLevel) {
        const renderedHex = this.canvas?.app?.findHexByH3(finalH3);
        const finalData = renderedHex?.roomHexData || null;
        const finalQ = Number(renderedHex?.hexData?.q ?? finalData?.q);
        const finalR = Number(renderedHex?.hexData?.r ?? finalData?.r);
        if (!finalData || !Number.isFinite(finalQ) || !Number.isFinite(finalR)) {
          requiresAuthoritativeRefresh = true;
          moveLog('destination-skipped-unloaded', { h3: finalH3 });
        }
        else {
          const movingEntity = this.findLaunchPlayerEntity?.() || entity;
          this.applyLocalEntityPlacement(
            movingEntity,
            String(finalData.room_id || roomId),
            finalQ,
            finalR,
            finalH3,
            {
              suppressNativeMovementRefresh: true,
              levelId: responseLevelId,
              facing: requestBody.facing,
              orientation: requestBody.orientation,
            }
          );
          finalClientPlacement = {
            roomId: String(finalData.room_id || roomId),
            q: finalQ,
            r: finalR,
            h3Index: finalH3,
          };
          await waitForMoveMotion(movingEntity);
        }
      }
      movementConfirmed = true;
      if (mapChanged || (explicitLevelCapability && levelChanged)) {
        const refreshMapId = targetMapId || destinationMapId || currentMapId;
        this._h3MovementSequence = (this._h3MovementSequence || 0) + 1;
        this._h3LatestActorPosition = {
          roomId: finalClientPlacement?.roomId || this.resolveActiveRoomId() || roomId,
          q: finalClientPlacement?.q ?? 0,
          r: finalClientPlacement?.r ?? 0,
          h3Index: finalH3,
        };
        this._h3PendingDestinationScope = {
          map_id: refreshMapId,
          dungeon_level_id: responseLevelId,
        };
        this._h3ForceRefresh = true;
        moveLog('map-switch-refresh-required', {
          finalH3,
          targetMapId: refreshMapId,
          targetLevelId: responseLevelId,
          renderedH3: finalClientPlacement?.h3Index || null,
        });
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: 'info',
          text: `${actorLabel} moved to a different map. Refreshing the destination layer.`,
        });
        this._h3ScopeMapSwitchPending = true;
        this._clearH3ScopePoll?.();
        void (async () => {
          try {
            await this.loadRuntimeStateBundle({
              map_id: refreshMapId,
              dungeon_level_id: Number.isInteger(responseLevelId) ? responseLevelId : undefined,
              force: true,
              refresh_manifest: true,
              reason: 'native-movement-map-switch',
              report_backend_wait: false,
            });
          } catch (refreshError) {
            moveLog('map-switch-refresh-failed', {
              code: refreshError?.code || null,
              status: refreshError?.status || null,
              error: refreshError?.message || String(refreshError),
            });
            this.bus?.emit?.('chat:system-message', {
              speaker: 'System',
              kind: 'info',
              text: `${actorLabel}'s move was accepted. The destination map is still refreshing.`,
            });
          } finally {
            this._h3ScopeMapSwitchPending = false;
            if (this._isH3ScopeLoading?.()) {
              const retryAfter = Number(this._h3ScopeStatus?.retryAfter);
              this._scheduleH3ScopePoll?.(
                Number.isFinite(retryAfter) && retryAfter >= 0 ? retryAfter * 1000 : 2000,
              );
            }
          }
        })();
      }
      else if (levelChanged
        || requiresAuthoritativeRefresh
        || !finalClientPlacement
        || finalClientPlacement.h3Index !== finalH3) {
        this._h3MovementSequence = (this._h3MovementSequence || 0) + 1;
        this._h3LatestActorPosition = {
          roomId: finalClientPlacement?.roomId || this.resolveActiveRoomId() || roomId,
          q: finalClientPlacement?.q ?? 0,
          r: finalClientPlacement?.r ?? 0,
          h3Index: finalH3,
        };
        this._h3PendingDestinationScope = levelChanged
          ? {
            map_id: destinationMapId || currentMapId,
            dungeon_level_id: responseLevelId,
          }
          : null;
        this._h3ForceRefresh = true;
        void this._refreshNativeScopeAfterMovement();
        moveLog('authoritative-refresh-required', {
          finalH3,
          worldId: responseWorldId || null,
          levelId: responseLevelId,
          renderedH3: finalClientPlacement?.h3Index || null,
        });
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: 'info',
          text: levelChanged
            ? `${actorLabel} changed elevation. Refreshing level ${responseLevelId}.`
            : `${actorLabel} moved outside the current map slice. Refreshing the authoritative map.`,
        });
      }
      else {
        this._onNativeActorMovement(
          entity,
          finalClientPlacement.roomId,
          finalClientPlacement.q,
          finalClientPlacement.r
        );
        moveLog('scope-refresh-requested', finalClientPlacement);
      }
      void this.syncCoordinatorStateFromServer(
        levelChanged ? (this.resolveActiveRoomId() || roomId) : (finalClientPlacement?.roomId || roomId),
        {
          actor: instanceId,
          characterId: this.getEntityCharacterId(entity) || undefined,
          reportBackendWait: false,
        },
      ).then((runtimeHydrated) => {
        moveLog('runtime-state-hydrated', {
          hydrated: runtimeHydrated,
          finalH3,
        });
      });
      moveLog('accepted', { finalH3, pathStepCount: path.length });
      markLifecycle('path_animation');
      lifecycleTimings.server_stage_timings_ms = payload?.data?.stageTimingsMs || null;
      lifecycleTimings.total_ms = Number((
        (typeof performance !== 'undefined' && performance.now ? performance.now() : Date.now()) - lifecycleStartedAt
      ).toFixed(3));
      console.info('[GameShell] move lifecycle timings', lifecycleTimings);
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'system',
        text: `${actorLabel} move confirmed.`,
      });
      return true;
    } catch (error) {
      rollbackOptimistic();
      this._rejectInvalidWaypoint(q, r, error?.message || 'Invalid waypoint.');
      moveLog('failed', { error: error?.message || String(error) });
      console.warn('[GameShell] room move failed', error);
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: error?.message || 'Unable to move the actor.',
      });
      return false;
    } finally {
      this.bus?.emit?.('canvas:movement-active', {
        entity,
        active: false,
        deferRefresh: Boolean(
          this._h3ForceRefresh
          || this._h3ScopeMapSwitchPending
          || this._nativeScopeRefreshPending
        ),
      });
      actorMovesPending.delete(instanceId);
      this._syncSharedH14LevelButton?.();
      moveLog('released', {
        pendingRemaining: actorMovesPending.size,
        movementConfirmed,
      });
      const queuedMove = actorQueuedMoves.get(instanceId);
      if (queuedMove) {
        actorWaitingMoves.delete(instanceId);
      }

      if (queuedMove) {
        actorQueuedMoves.delete(instanceId);
        globalThis.queueMicrotask?.(() => {
          void this.moveEntityWithinRoom(
            queuedMove.entity,
            queuedMove.roomId,
            queuedMove.q,
            queuedMove.r,
            queuedMove.targetHex,
            queuedMove.levelCapability,
          );
        });
        if (typeof globalThis.queueMicrotask !== 'function') {
          void Promise.resolve().then(() => this.moveEntityWithinRoom(
            queuedMove.entity,
            queuedMove.roomId,
            queuedMove.q,
            queuedMove.r,
            queuedMove.targetHex,
            queuedMove.levelCapability,
          ));
        }
      }
    }
  }

  async handleMapActorDrop({ entity = null, sourceQ = 0, sourceR = 0, targetQ = 0, targetR = 0 } = {}) {
    const rejectDrop = (reason) => {
      console.warn('[GameShell] map actor drop rejected', { reason, targetQ, targetR });
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: String(reason || '').trim() || 'That move is not allowed.',
      });
      return false;
    };

    if (!this.canDragEntityOnMap(entity)) {
      return rejectDrop(
        this.isLiveCombatEncounterActive() && !this.isCombatDragActorTurn(entity)
          ? 'You can only move an actor on its own turn.'
          : 'You are not allowed to move this actor.'
      );
    }

    const validation = this.resolveMapDragDropValidation(entity, targetQ, targetR);
    if (!validation.valid) {
      return rejectDrop(validation.reason);
    }

    if (Number(sourceQ) === Number(targetQ) && Number(sourceR) === Number(targetR)) {
      return true;
    }

    if (this.isLiveCombatEncounterActive()) {
      const combatPlan = this.buildCombatDragMovementPlan(entity, targetQ, targetR);
      if (!combatPlan.valid) {
        return rejectDrop(combatPlan.reason);
      }
      if (combatPlan.noop) {
        return true;
      }
      const result = await this.performCombatAction({
        actionType: combatPlan.actionType || 'stride',
        actorId: entity?.id,
        characterId: this.getEntityCharacterId(entity) || null,
        targetHex: { q: Number(targetQ), r: Number(targetR) },
        actionCost: combatPlan.actionCost,
        distanceFt: combatPlan.distanceFt,
      });
      if (!result?.success) {
        return rejectDrop('The server rejected that combat movement.');
      }
      return true;
    }

    return this.moveEntityWithinRoom(entity, String(this.resolveActiveRoomId() || ''), Number(targetQ), Number(targetR));
  }

  // --- ported from hexmap.js ---
  async toggleHexDoorObject(door) {
    if (this._doorInteractionPending) return;
    const actor = this.findLaunchPlayerEntity();
    const context = this.resolveLaunchCharacterRuntimeContext();
    const actorId = actor?.id || context.instanceId;
    const placement = door?.placement;
    if (!actorId || !placement?.room_id || !placement?.hex_id
      || !Number.isSafeInteger(placement.q) || !Number.isSafeInteger(placement.r)
      || !door?.object_instance_id || typeof door.passable !== 'boolean') {
      this.bus.emit('chat:system-message', {
        speaker: 'System', kind: 'error', text: 'Door or player hex data is unavailable.',
      });
      return;
    }
    this._doorInteractionPending = true;
    try {
      const result = await this.performCombatAction({
        actionType: 'interact',
        actorId,
        characterId: context.characterId,
        targetId: door.object_instance_id,
        interactionType: door.passable ? 'close_door' : 'open_door',
        actionCost: 1,
        door: placement,
      });
      if (!result?.success) {
        this.bus.emit('chat:system-message', {
          speaker: 'System', kind: 'error', text: result?.error || 'The door interaction was rejected.',
        });
        return;
      }
      try {
        await this.loadRuntimeStateBundle({
          map_id: this.dungeonData?.map_id || this.launchContext?.map_id,
          display_resolution: 14,
        });
      } catch (error) {
        console.error('[GameShell] Door refresh failed', error);
        this.bus.emit('chat:system-message', {
          speaker: 'System', kind: 'error', text: 'The door changed, but the map could not be refreshed.',
        });
      }
    } catch (error) {
      console.error('[GameShell] Door interaction failed', error);
      this.bus.emit('chat:system-message', {
        speaker: 'System', kind: 'error', text: 'The door interaction failed.',
      });
    } finally {
      this._doorInteractionPending = false;
    }
  }

  // --- ported from hexmap.js ---
  setSelectedHex(q, r, options = {}) {
    const nextHex = Number.isFinite(Number(q)) && Number.isFinite(Number(r))
      ? { q: Number(q), r: Number(r) }
      : null;
    this._setStateValue('selectedHex', nextHex);
    if (nextHex && options.emitDetails !== false) {
      this.bus?.emit('hex:details', this.getHexDetail(nextHex.q, nextHex.r));
    }
  }

  // --- ported from hexmap.js ---
  getEntitiesAtHex(q, r) {
    const renderedEntities = this.canvas?.tokens?.getEntitiesAtHex?.(
      Number(q),
      Number(r),
    );
    if (Array.isArray(renderedEntities)) {
      return renderedEntities;
    }
    if (!this.entityManager?.getEntitiesWith) {
      return [];
    }

    const activeRoomId = this.resolveActiveRoomId();
    return this.entityManager.getEntitiesWith('PositionComponent').filter((entity) => {
      const position = entity?.getComponent?.('PositionComponent');
      return position
        && Number(position.q) === Number(q)
        && Number(position.r) === Number(r)
        && String(position.roomId || position.room_id || activeRoomId) === String(activeRoomId);
    });
  }

  // --- ported from hexmap.js ---
  getHexDetail(q, r) {
    const activeRoom = this.getActiveRoomData();
    if (!activeRoom) {
      return null;
    }

    const activeRoomHex = this.getActiveRoomHex(q, r);
    const inRoom = Boolean(activeRoomHex);
    const obstacleProfile = this.getObstacleMobilityAtHex(q, r);
    const terrainKey = this.resolveTerrainKey(obstacleProfile, inRoom);
    const roomTerrain = typeof activeRoom?.terrain?.type === 'string'
      ? String(activeRoom.terrain.type).trim()
      : '';
    const terrainLabel = roomTerrain && roomTerrain !== 'unknown'
      ? `${terrainKey} (${roomTerrain})`
      : terrainKey;

    return {
      q: Number(q),
      r: Number(r),
      roomId: this.resolveActiveRoomId(),
      roomName: inRoom ? (activeRoom?.name || this.resolveActiveRoomId()) : `${activeRoom?.name || this.resolveActiveRoomId()} (outside footprint)`,
      isEntry: Boolean(activeRoomHex?.is_entry),
      isVisible: inRoom ? activeRoomHex?.is_visible !== false : false,
      isDiscovered: inRoom ? activeRoomHex?.is_discovered !== false : false,
      terrain: terrainLabel,
      lighting: typeof activeRoom?.lighting === 'string' ? activeRoom.lighting : 'unknown',
      elevationFt: inRoom && Number.isFinite(Number(activeRoomHex?.elevation_ft)) ? Number(activeRoomHex.elevation_ft) : null,
      passability: this.describePassability(obstacleProfile, inRoom),
      entities: this.describeEntitiesAtHex(q, r),
      objects: this.describeObjectsAtHex(activeRoomHex, q, r),
      objectCount: Array.isArray(activeRoomHex?.objects) ? activeRoomHex.objects.length : 0,
      connection: this.describeConnectionAtHex(q, r),
    };
  }

  // --- ported from hexmap.js ---
  deselectEntity() {
    this._setStateValue('selectedEntity', null);
    this.bus?.emit('entity:deselected');
  }

  // --- ported from hexmap.js ---
  setActiveRoom(roomId, options = {}) {
    const normalizedRoomId = String(roomId || '').trim();
    if (!normalizedRoomId) {
      return;
    }
    const loadData = options?.loadData !== false;
    const source = String(options?.source || 'set-active-room').trim() || 'set-active-room';
    const phase = String(options?.phase || 'navigation-apply').trim() || 'navigation-apply';
    const room = _mergeRoomMetadata(this.getVisualRooms()[normalizedRoomId] || null, {}, normalizedRoomId);
    const occupants = this.getVisualOccupants().filter(
      (occupant) => String(occupant?.room_id || '') === normalizedRoomId && this.isVisualOccupantVisible(occupant)
    );
    this._emitCanonicalRoomChanged({
      roomId: normalizedRoomId,
      roomName: room?.name ?? normalizedRoomId,
      room,
      occupants,
      source,
      phase,
      loadData,
    });
  }

  _synchronizePartyOccupantsToRoom(roomId) {
    const normalizedRoomId = String(roomId || '').trim();
    if (!normalizedRoomId || !Array.isArray(this.mapVisualState?.occupants?.party)) {
      return;
    }
    const partyOffsets = [
      { q: 0, r: 0 },
      { q: 1, r: 0 }, { q: -1, r: 0 }, { q: 0, r: 1 }, { q: 0, r: -1 }, { q: 1, r: -1 }, { q: -1, r: 1 },
    ];
    const anchorQ = Number.isFinite(Number(this.launchContext?.start_q))
      ? Number(this.launchContext.start_q)
      : Number(this.mapVisualState.occupants.party?.[0]?.placement?.q || 0);
    const anchorR = Number.isFinite(Number(this.launchContext?.start_r))
      ? Number(this.launchContext.start_r)
      : Number(this.mapVisualState.occupants.party?.[0]?.placement?.r || 0);
    this.mapVisualState.occupants.party = this.mapVisualState.occupants.party.map((occupant, index) => {
      const offset = partyOffsets[index] || partyOffsets[index % partyOffsets.length];
      const existingQ = Number(occupant?.placement?.q);
      const existingR = Number(occupant?.placement?.r);
      const hasExistingPlacement = Number.isFinite(existingQ) && Number.isFinite(existingR);
      return {
        ...occupant,
        room_id: normalizedRoomId,
        visible: occupant?.state?.hidden === true ? false : true,
        placement: {
          ...(occupant?.placement || {}),
          q: hasExistingPlacement ? existingQ : (anchorQ + offset.q),
          r: hasExistingPlacement ? existingR : (anchorR + offset.r),
        },
      };
    });
  }

  // --- ported from hexmap.js ---
  updateLaunchLocationContext(roomId, q = null, r = null) {
    const nextRoomId = roomId || this.resolveActiveRoomId();
    if (!nextRoomId) {
      return;
    }

    this.launchContext = {
      ...(this.launchContext || {}),
      room_id: nextRoomId,
    };

    if (q != null && Number.isFinite(Number(q))) {
      this.launchContext.start_q = Number(q);
    }
    if (r != null && Number.isFinite(Number(r))) {
      this.launchContext.start_r = Number(r);
    }

    if (typeof window === 'undefined' || !window.location || !window.history?.replaceState) {
      return;
    }

    const params = new URLSearchParams(window.location.search);
    const campaignId = this.resolveCampaignId();
    const characterId = Number(this.launchContext?.character_id || 0);
    if (campaignId) {
      params.set('campaign_id', String(campaignId));
    }
    if (characterId > 0) {
      params.set('character_id', String(characterId));
    }
    params.set('room_id', String(nextRoomId));
    params.delete('start_q');
    params.delete('start_r');

    window.history.replaceState({}, '', `${window.location.pathname}?${params.toString()}`);
  }

  // --- ported from hexmap.js ---
  persistLaunchLocationContext(roomId, q = null, r = null, entityRef = null) {
    const campaignId = this.resolveCampaignId();
    const nextRoomId = roomId || this.resolveActiveRoomId();
    const resolvedEntityRef = entityRef
      || this.launchCharacter?.instanceId
      || this.launchCharacter?.instance_id
      || null;
    const launchEntityRef = this.launchCharacter?.instanceId
      || this.launchCharacter?.instance_id
      || null;
    const isLaunchActor = Boolean(resolvedEntityRef && launchEntityRef
      && String(resolvedEntityRef) === String(launchEntityRef));

    if (!campaignId || !nextRoomId || !resolvedEntityRef) {
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: 'Cannot save an actor position without campaign, room, and actor identities.',
      });
      return Promise.resolve(false);
    }
    if (q == null || r == null || !Number.isInteger(Number(q)) || !Number.isInteger(Number(r))) {
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: 'Cannot save an actor position without a native H3 resolution.',
      });
      return Promise.resolve(false);
    }
    const hex = this.canvas?.app?.findHexByCoords(Number(q), Number(r))?.roomHexData;
    const targetH3 = String(hex?.hex_id || '').trim().toLowerCase();
    if (!targetH3) {
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: 'Cannot save an actor position because it has no canonical H3 identity.',
      });
      return Promise.resolve(false);
    }
    const rawActor = (Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [])
      .find((candidate) => String(
        candidate?.instance_id || candidate?.entity_instance_id || candidate?.id || ''
      ).trim() === resolvedEntityRef) || null;
    const actorEntity = this._resolveEntityForAuthoritativeRef(resolvedEntityRef) || rawActor;
    if (!actorEntity) {
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: 'Cannot save an actor position without its current H3 and dungeon scope.',
      });
      return Promise.resolve(false);
    }

    return fetch(`/api/campaign/${campaignId}/entity/${encodeURIComponent(resolvedEntityRef)}/move`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      body: JSON.stringify({
        moveId: globalThis.crypto?.randomUUID?.()
          || `move-${Date.now()}-${Math.random().toString(16).slice(2)}`,
        actorId: resolvedEntityRef,
        targetH3,
      }),
    })
      .then(async (response) => {
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload?.success) {
          throw new Error(
            payload?.error || `Entity move persist failed (${response.status}).`
          );
        }
        if (String(payload?.data?.actorId || '') !== resolvedEntityRef
          || String(payload?.data?.moveId || '') === ''
          || String(payload?.data?.requestedTargetH3 || '').toLowerCase() !== targetH3) {
          throw new Error('Entity move persist returned a different movement result.');
        }
        if (isLaunchActor && String(this.resolveActiveRoomId() || '').trim() === String(nextRoomId).trim()) {
          this.updateLaunchLocationContext(nextRoomId, q, r);
        }
        return true;
      })
      .catch((err) => {
        console.warn('[Location] Entity move persist failed:', err);
        this.bus?.emit?.('chat:system-message', {
          speaker: 'System',
          kind: 'error',
          text: 'Unable to save the actor room position.',
        });
        return false;
      });
  }

  /**
   * Re-emit the current entity set so token sprites pick up newly loaded
   * textures. Coalesced because a room's portraits resolve independently and
   * would otherwise trigger one full token rebuild per image.
   */
  _scheduleTokenSpriteRefresh() {
    if (this._tokenSpriteRefreshHandle) {
      return;
    }
    const schedule = (typeof window !== 'undefined' && typeof window.setTimeout === 'function')
      ? window.setTimeout
      : setTimeout;
    this._tokenSpriteRefreshHandle = schedule(() => {
      this._tokenSpriteRefreshHandle = null;
      if (!this.bus || !this.entityManager) {
        return;
      }
      this.bus.emit('room:entities-changed', {
        roomId: this.resolveActiveRoomId(),
        entities: this.entityManager.getEntitiesWith('PositionComponent', 'RenderComponent'),
      });
    }, 0);
  }

  // --- ported from hexmap.js ---
  canUseServerCombatApi() {
    return typeof fetch === 'function' && this.currentUserId > 0 && this.resolveCampaignId() !== null;
  }

  // --- ported from hexmap.js ---
  notifyServerUnavailable() {
    console.error('Unable to connect to server. Please try again.');
  }

  /**
   * Single shell-level runtime-sync-health gate + projection.
   *
   * This is the one place the shell reacts to coordinator sync-health changes.
   * It owns the visible banner/overlay, marks each runtime panel container with
   * the current sync health, and broadcasts one shared `shell:sync-health`
   * projection that runtime panels consume consistently. Panels do NOT each
   * re-derive blocking logic; the shared gate owns it.
   *
   * - Every sync state is informational for the client. Server reconciliation
   *   never blocks view, movement, targeting, or action controls.
   *
   * @param {string} syncHealth
   * @param {object} [detail]
   * @private
   */
  _applyRuntimeSyncHealth(syncHealth = 'healthy', detail = {}) {
    const requested = ['healthy', 'resyncing', 'degraded', 'read_only_desynced'].includes(syncHealth)
      ? syncHealth
      : 'degraded';
    const normalized = requested === 'read_only_desynced' ? 'degraded' : requested;
    const previous = String(this._getStateValue('runtimeSyncHealth') || 'healthy');
    this._setStateValue('runtimeSyncHealth', normalized);

    const snapshotId = String(this._getStateValue('runtimeSnapshotId') || '').trim() || null;
    const gameplayBlocked = false;

    this._renderRuntimeSyncBanner(normalized);

    // Mark every runtime panel container so a single shared CSS rule can gate
    // gameplay controls without per-panel blocking code.
    const root = this.container?.querySelector?.('[data-game-shell]')
      || this.container?.closest?.('[data-game-shell]')
      || (this.container?.matches?.('[data-game-shell]') ? this.container : null);
    if (root) {
      root.dataset.runtimeSyncHealth = normalized;
      root.classList.remove('game-shell--read-only-desynced');
      root.classList.toggle('game-shell--degraded', normalized === 'degraded');
      root.querySelectorAll('.game-shell__panel, .game-shell__action-rail').forEach((panelEl) => {
        panelEl.dataset.runtimeSyncHealth = normalized;
      });
    }

    // One shared projection event, consumed consistently by runtime panels.
    this.bus?.emit?.('shell:sync-health', {
      syncHealth: normalized,
      previousSyncHealth: previous,
      snapshotId,
      gameplayBlocked,
      reason: detail?.reason || null,
    });
  }

  /**
   * Compatibility surface for consumers of the old sync gate. Client
   * interaction is never blocked by server synchronization.
   *
   * @returns {boolean}
   */
  isGameplayMutationBlockedBySync() {
    return false;
  }

  /**
   * Compatibility guard for gameplay mutation callers. Server synchronization
   * remains background-only and therefore never asks the caller to abort.
   *
   * @param {string} [actionLabel]
   * @returns {boolean} Always false; synchronization cannot block interaction.
   */
  guardGameplayMutation(actionLabel = 'gameplay actions') {
    return false;
  }

  /**
   * Shell-owned render-telemetry projection.
   *
   * On every committed snapshot the shell verifiably reports, per in-scope
   * active runtime panel that is actually mounted, the snapshot id that panel is
   * now rendering — via the single shared `reportRenderedSnapshot` owner. This
   * keeps the render-mismatch drift metric fed without each panel re-deriving
   * snapshot authority, and ensures the shared helper is never left unused.
   *
   * @param {string|null} committedSnapshotId
   * @private
   */
  _reportPanelRendersForCommittedSnapshot(committedSnapshotId) {
    const snapshotId = String(committedSnapshotId || '').trim();
    if (!snapshotId) {
      return;
    }
    const shim = this._buildStateManagerShim();
    if (typeof shim?.reportRenderedSnapshot !== 'function') {
      return;
    }
    // Map each in-scope active runtime panel to its live instance so only
    // mounted panels are reported.
    const inScopePanels = {
      Combat: this.panels?.combat,
      Character: this.panels?.character,
      Quest: this.panels?.quest,
      RoomView: this.panels?.roomView || this.panels?.room,
      Chat: this.panels?.chat,
      ActionRail: this.panels?.actionRail,
    };
    for (const [panelName, instance] of Object.entries(inScopePanels)) {
      if (!instance) {
        continue;
      }
      // A panel exposes its own last-rendered snapshot id when it tracks one;
      // otherwise it renders from the committed snapshot on this projection.
      const renderedId = typeof instance.getRenderedSnapshotId === 'function'
        ? (String(instance.getRenderedSnapshotId() || '').trim() || snapshotId)
        : snapshotId;
      shim.reportRenderedSnapshot(panelName, renderedId);
    }
  }

  /**
   * Ensure the shell-level sync banner exists and reflects the current health.
   * @private
   */
  _renderRuntimeSyncBanner(syncHealth) {
    const root = this.container?.querySelector?.('[data-game-shell]')
      || this.container?.closest?.('[data-game-shell]')
      || (this.container?.matches?.('[data-game-shell]') ? this.container : null);
    if (!root || typeof document === 'undefined') {
      return;
    }
    let banner = root.querySelector('#game-shell-sync-banner');
    if (syncHealth === 'healthy') {
      if (banner) {
        banner.hidden = true;
        banner.textContent = '';
      }
      return;
    }
    if (!banner) {
      banner = document.createElement('div');
      banner.id = 'game-shell-sync-banner';
      banner.className = 'game-shell__sync-banner';
      banner.setAttribute('role', 'status');
      banner.setAttribute('aria-live', 'polite');
      const tabs = root.querySelector('.game-shell__tabs');
      if (tabs && tabs.parentNode) {
        tabs.parentNode.insertBefore(banner, tabs.nextSibling);
      } else {
        root.insertBefore(banner, root.firstChild);
      }
    }
    banner.dataset.runtimeSyncHealth = syncHealth;
    banner.hidden = false;
    banner.textContent = syncHealth === 'resyncing'
      ? 'Synchronizing authoritative server state in the background. Client controls remain available.'
      : 'Server state is resynchronizing in the background. Client controls remain available.';
  }

  // --- adapted from hexmap.js ---
  async performCombatAction(options = {}) {
    const encounterId = Number(
      this.gameCoordinator?.phaseManager?.encounterId
      || this._getStateValue('encounterId')
      || 0
    ) || null;
    const actionType = String(options?.actionType || '').trim();
    if (!actionType) {
      console.error('[GameShell] performCombatAction missing actionType', { options });
      return null;
    }
    // Shared shell-level sync gate: read-only-desynced hard-blocks authoritative
    // gameplay mutation with a visible explanation naming the resync dependency.
    if (!this.canUseServerCombatApi()) {
      console.error('[GameShell] performCombatAction unavailable: combat API disabled', { actionType });
      return null;
    }
    const isDoorAction = actionType === 'interact'
      && ['open_door', 'close_door'].includes(options?.interactionType);
    if (!encounterId && !isDoorAction) {
      console.error('[GameShell] performCombatAction missing encounterId', { actionType, options });
      this.bus?.emit?.('chat:system-message', {
        speaker: 'System',
        kind: 'error',
        text: 'Encounter contract error: missing encounter ID for a turn-based action. Refresh the room state.',
      });
      return null;
    }

    const actorEntity = this.entityManager?.getEntity?.(options.actorId) || null;
    const actorRef = this.getEntityInstanceRef(actorEntity) || String(options.actorId || '').trim();
    if (!actorRef) {
      return null;
    }

    const coordinator = this.gameCoordinator || null;
    const campaignId = this.resolveCampaignId();
    if (!coordinator?.api || !campaignId) {
      console.error('[GameShell] performCombatAction unavailable: coordinator not initialized', { actionType, campaignId });
      return null;
    }
    const runtimeCharacterId = Number(options?.characterId || this.resolveLaunchCharacterRuntimeContext?.().characterId || 0) || null;

    const params = {
      action_cost: Number(options?.actionCost || 0) || 0,
      distance_ft: Number.isFinite(Number(options?.distanceFt)) ? Number(options.distanceFt) : null,
      character_id: Number(options?.characterId || 0) || null,
      target_hex: options?.targetHex ?? null,
      to_hex: options?.targetHex ?? null,
      target_h3: String(
        options?.targetHex?.h3_index_res14
        || options?.targetHex?.h3_index
        || options?.targetHex?.hex_id
        || ''
      ).trim().toLowerCase() || null,
      destination_hex: options?.destinationHex ?? null,
      interaction_type: options?.interactionType ?? null,
      door_room_id: options?.door?.room_id ?? null,
      door_hex_id: options?.door?.hex_id ?? null,
      door_q: options?.door?.q ?? null,
      door_r: options?.door?.r ?? null,
      message: options?.message ?? null,
      skill_name: options?.skillName ?? null,
      skill_bonus: Number.isFinite(Number(options?.skillModifier)) ? Number(options.skillModifier) : null,
      feat_id: options?.featId ?? null,
      feat_name: options?.featName ?? null,
      spell_id: options?.spellId ?? null,
      spell_name: options?.spellName ?? null,
      spell_level: Number.isFinite(Number(options?.spellLevel)) ? Number(options.spellLevel) : null,
      is_focus_spell: options?.isFocusSpell === true,
      item: options?.item ?? null,
    };

    let targetRef = null;
    if (options?.targetId != null) {
      const targetEntity = this.entityManager?.getEntity?.(options.targetId) || null;
      targetRef = String(
        targetEntity?.dcEntityRef
        || targetEntity?.instanceId
        || options.targetId
        || ''
      ).trim() || null;
    }

    const refreshAuthoritativeState = async () => {
      if (!coordinator?.api?.getState || !coordinator?.applyAuthoritativeUpdate) {
        return false;
      }
      try {
        const fallbackRuntimeContext = this.resolveLaunchCharacterRuntimeContext?.() || {};
        const requestActorRef = normalizeAuthoritativeStateActorRef(actorRef, { runtimeContext: fallbackRuntimeContext });
        const state = await coordinator.api.getState({
          actor: requestActorRef || undefined,
          characterId: runtimeCharacterId,
        });
        if (state?.success) {
          coordinator.applyAuthoritativeUpdate(state);
          return true;
        }
      } catch (refreshErr) {
        console.warn('[GameShell] performCombatAction authoritative refresh failed', refreshErr);
      }
      return false;
    };

    const sendWithCurrentStateVersion = () => coordinator.api.sendAction(actionType, actorRef, params, {
      target: targetRef || undefined,
      stateVersion: coordinator.phaseManager?.stateVersion,
    });

    let data = null;
    try {
      data = await sendWithCurrentStateVersion();
    } catch (err) {
      const payload = err?.payload && typeof err.payload === 'object' ? err.payload : null;
      const errorText = String(payload?.error || err?.message || '').trim();
      if (payload && /State version mismatch/i.test(errorText)) {
        coordinator.applyAuthoritativeUpdate?.(payload);
        void refreshAuthoritativeState();
        console.warn('[GameShell] performCombatAction rejected on stale client state', {
          actionType,
          error: payload?.error,
          result: payload?.result,
        });
        return isDoorAction ? payload : null;
      } else if (payload) {
        void refreshAuthoritativeState();
        console.warn('[GameShell] performCombatAction rejected', {
          actionType,
          error: payload?.error,
          result: payload?.result,
        });
        return isDoorAction ? payload : null;
      } else {
        console.error('[GameShell] performCombatAction coordinator call failed', err);
        this.notifyServerUnavailable();
        return null;
      }
    }

    if (!data?.success) {
      console.warn('[GameShell] performCombatAction rejected', { actionType, error: data?.error, result: data?.result });
      return isDoorAction ? data : null;
    }

    const combatDestinationRefresh = ['step', 'stride'].includes(actionType)
      ? this._prepareCombatMovementRefresh({
        actionType,
        targetQ: options?.targetHex?.q,
        targetR: options?.targetHex?.r,
        targetH3: options?.targetHex?.h3_index_res14 || options?.targetHex?.h3_index || '',
        response: data,
        actorEntity,
      })
      : null;
    coordinator.applyAuthoritativeUpdate?.(data);
    if (
      actorEntity
      && ['step', 'stride'].includes(actionType)
      && Number.isFinite(Number(options?.targetHex?.q))
      && Number.isFinite(Number(options?.targetHex?.r))
    ) {
      this.applyLocalEntityPlacement(
        actorEntity,
        String(this.resolveActiveRoomId() || ''),
        Number(options.targetHex.q),
        Number(options.targetHex.r),
        String(options.targetHex.h3_index_res14 || options.targetHex.h3_index || '').trim().toLowerCase(),
        combatDestinationRefresh ? { suppressNativeMovementRefresh: true } : {},
      );
    }
    if (combatDestinationRefresh) {
      this._scheduleCombatMovementRefresh(combatDestinationRefresh, {
        q: options?.targetHex?.q,
        r: options?.targetHex?.r,
        roomId: combatDestinationRefresh.targetRoomId,
      });
    }
    const questUpdates = Array.isArray(data?.quest_updates) ? data.quest_updates : [];
    if (questUpdates.length > 0) {
      await this.applyQuestUpdates(questUpdates);
      const launchCharacterId = this.resolveLaunchCharacterStateId();
      if (launchCharacterId > 0) {
        await this.loadCharacterFromApi(launchCharacterId);
      }
    }
    if (data?.game_state?.encounter_id) {
      this._setStateValue('encounterId', data.game_state.encounter_id);
    }
    if (encounterId) this._setStateValue('serverCombatMode', true);
    return data;
  }

  // --- adapted from hexmap.js ---
  async loadCharacterFromApi(characterId) {
    if (!characterId || !this.bus) {
      return null;
    }

    const resolvedCharacterId = Number(characterId) || 0;
    if (resolvedCharacterId <= 0) {
      return null;
    }

    this.bus?.emit('character:sheet-requested', { characterId: resolvedCharacterId });

    const requestSequence = ++this._characterRefreshSequence;
    const runtimeContext = this.resolveLaunchCharacterRuntimeContext();
    const query = new URLSearchParams();
    if (runtimeContext.campaignId) {
      query.set('campaignId', String(runtimeContext.campaignId));
    }
    if (runtimeContext.instanceId) {
      query.set('instanceId', String(runtimeContext.instanceId));
    }

    const requestUrl = `/api/character/${encodeURIComponent(resolvedCharacterId)}/state${query.toString() ? `?${query.toString()}` : ''}`;

    try {
      const response = await fetch(requestUrl, {
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });
      const result = await response.json().catch(() => ({}));
      if (!response.ok || !result?.success || !result?.data) {
        throw new Error(result?.error || `Character state refresh failed (${response.status}).`);
      }
      if (requestSequence !== this._characterRefreshSequence) {
        return null;
      }

      const hydrated = result.data;
      this.launchCharacter = {
        ...hydrated,
        id: Number(hydrated.characterId || hydrated.id || resolvedCharacterId) || resolvedCharacterId,
        instanceId: hydrated.instanceId || runtimeContext.instanceId || this.launchCharacter?.instanceId || null,
        instance_id: hydrated.instanceId || runtimeContext.instanceId || this.launchCharacter?.instance_id || null,
      };
      this.characterData = this.launchCharacter;
      this.syncLaunchCharacterRuntimeFromEntity(this._getStateValue('selectedEntity'));
      this.bus?.emit('character:updated', { launchCharacter: this.launchCharacter });

      if (resolvedCharacterId === this.resolveLaunchCharacterStateId()) {
        await this.refreshCharacterInventoryFromApi({
          ...this.resolveLaunchCharacterRuntimeContext(),
          characterId: resolvedCharacterId,
        });
      }

      return this.launchCharacter;
    } catch (error) {
      console.error('[GameShell] loadCharacterFromApi failed', error);
      return null;
    }
  }

  async refreshCharacterRuntimeState(context = {}, reason = 'character-panel-runtime-refresh') {
    const launchCharacterId = this.resolveLaunchCharacterStateId();
    const runtimeCharacterId = Number(
      context?.runtimeCharacterId
      || context?.sheetCharacterId
      || context?.characterId
      || this.launchCharacter?.id
      || this.launchContext?.character_id
      || 0
    ) || 0;
    if (runtimeCharacterId <= 0 || launchCharacterId <= 0 || runtimeCharacterId !== launchCharacterId) {
      return null;
    }

    const now = Date.now();
    if ((now - this._lastRosterRuntimeRefreshAt) < 350) {
      return null;
    }
    this._lastRosterRuntimeRefreshAt = now;
    const refreshed = await this.loadCharacterFromApi(runtimeCharacterId);
    if (!refreshed) {
      console.debug('[GameShell] runtime state refresh returned empty payload', {
        reason,
        runtimeCharacterId,
      });
    }
    return refreshed;
  }

  // --- ported from hexmap.js ---
  async refreshCharacterInventoryFromApi(context) {
    if (!context?.characterId || typeof fetch !== 'function') {
      return;
    }

    const requestSequence = ++this._inventoryRefreshSequence;

    const params = new URLSearchParams();
    if (context.campaignId) {
      params.set('campaign_id', String(context.campaignId));
    }
    if (context.instanceId) {
      params.set('instance_id', String(context.instanceId));
    }
    const requestUrl = `/api/inventory/character/${encodeURIComponent(context.characterId)}${params.toString() ? `?${params.toString()}` : ''}`;

    try {
      const response = await fetch(requestUrl, {
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });
      const result = await response.json().catch(() => ({}));
      if (!response.ok || !result?.success || !result?.inventory) {
        throw new Error(result?.error || result?.message || 'Inventory refresh failed.');
      }
      if (requestSequence !== this._inventoryRefreshSequence) {
        return;
      }

      const currentContext = this.currentCharacterInventoryContext;
      if (!currentContext || String(currentContext.characterId || '') !== String(context.characterId || '') || Number(currentContext.campaignId || 0) !== Number(context.campaignId || 0)) {
        return;
      }

      const nextInventory = normalizeInventoryState(result.inventory || {}, currentContext.currency || context.currency || {});
      this.currentCharacterInventoryContext = {
        ...currentContext,
        inventory: nextInventory,
        currency: nextInventory.currency || currentContext.currency || context.currency || {},
      };
      // Emit bus event so InventoryPanel and MerchantPanel react
      this.bus?.emit('inventory:changed', {
        ...this.currentCharacterInventoryContext,
        inventory: nextInventory,
        currency: nextInventory.currency || currentContext.currency || context.currency || {},
        characterId: context.characterId,
        campaignId: context.campaignId || currentContext.campaignId || null,
      });
      if (this.activeGameShellTab === 'merchant') {
        this.panels?.merchant?.loadMerchantPanel?.(true);
      }
    } catch (error) {
      console.error('Character inventory refresh failed', error);
    }
  }

  // --- ported from hexmap.js ---
  prefetchConnectedRoomContext(limit = 2) {
    const campaignId    = this.launchContext?.campaign_id ?? null;
    const currentRoomId = this.activeRoomId ?? null;
    const characterId   = Number(this.launchCharacter?.id || 0) || null;
    const mapId         = String(
      this.dungeonData?.map_id
      || this.launchContext?.map_id
      || this.stateManager?.get?.('mapId')
      || ''
    ).trim() || null;
    const connections   = Array.isArray(this.dungeonData?.connections) ? this.dungeonData.connections : [];
    if (!campaignId || !currentRoomId || !connections.length) {
      return;
    }

    const nextRoomIds = [];
    connections.forEach((connection) => {
      if (connection?.is_passable === false) {
        return;
      }
      const fromRoomId = connection?.from_room;
      const toRoomId   = connection?.to_room;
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
      void this.fetchRoomViewPayload(campaignId, roomId).catch((error) => {
        console.debug(`Skipped connected-room view warm for ${roomId}:`, error?.message || error);
      });
    });
  }

  // --- ported from hexmap.js ---
  prefetchSessionViews(views = ['narrative', 'party', 'gm-private', 'system-log']) {
    views.forEach((view) => {
      if (!view || view === this.activeSessionView || view === 'room') {
        return;
      }
      void this.fetchSessionViewData(view).catch((error) => {
        console.debug(`Skipped prefetch for ${view}:`, error?.message || error);
      });
    });
  }

  // --- ported from hexmap.js ---
  reset() {
    this._targetPickSession = null;
    this.state = {
      selectedEntity: null,
      selectedHex: null,
      hoveredHex: null,
      activeRoomId: this.activeRoomId || this.launchContext?.room_id || null,
      movementRange: null,
      movementRangeOverlay: null,
      combatActive: false,
      encounterId: null,
      runtimeSnapshotId: null,
      runtimeSyncHealth: 'healthy',
      serverCombatMode: false,
      attackTarget: null,
      draggedObject: null,
      assetsLoaded: false,
      showCoordinates: false,
      showGrid: true,
      showFog: true,
      fogOverlay: null,
      visibleHexes: null
    };
  }
}
