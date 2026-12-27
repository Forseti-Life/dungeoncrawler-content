/**
 * @file editor/RoomEditorShell.js
 *
 * Canonical Room Editor shell.
 *
 * Composes the shared GameEventBus and HexCanvas primitives with a
 * self-contained authoring UI: header actions, a searchable placeable
 * catalog, editing tools, and an inspector/validation panel.
 *
 * This module owns NO shared renderer logic beyond what HexCanvas already
 * exposes publicly (room:changed grid rendering, objectContainer layer,
 * axial/pixel math, movement-band overlay reused for hex selection).
 * Placement tokens are drawn here with plain PIXI.Graphics because the
 * canonical room-placement schema is not an ECS entity and must not be
 * routed through GameShell's gameplay orchestration.
 *
 * Server authority contract (see RoomEditorController / RoomEditorService):
 *   POST  create   { room_id|null }                       -> { data: draft }
 *   GET   draft     /{draft_id}                           -> { data: draft }
 *   POST  command   /{draft_id}/commands                  -> { data: { command_id, draft, idempotent } }
 *   POST  validate  /{draft_id}/validate                  -> { data: validation_result }
 *   POST  publish   /{draft_id}/publish                   -> { data: publication_result }
 *   GET   catalog    ?family=&search=&limit=&offset=      -> { data: catalog_page }
 *
 * Every mutation is an explicit, revisioned command. Local state is only
 * ever updated from a confirmed server response — there is no optimistic
 * local-success fallback. Failures surface verbatim (code + message) in
 * the status/validation area.
 *
 * Fires no bus events beyond what HexCanvas consumes (room:changed).
 */

/* global PIXI */

import { GameEventBus } from '../GameEventBus.js?v=20261129-terrain-texture-wire-1';
import { HexCanvas } from '../canvas/HexCanvas.js?v=20261227-movement-overlay-dispose-1';
import { SpriteService } from '../../SpriteService.js?v=20261227-runtime-recovery-1';
import './placementTransform.js?v=20261129-terrain-texture-wire-1';
import { projectDungeonMap } from './DungeonMapProjection.js?v=20261215-room-objects-map-1';
import {
  appendEditorGmMessage,
  bindEditorGmPrompts,
  buildEditorGmRequest,
  describeEditorGmToolCall,
  parseEditorGmMessage,
  renderEditorGmClarification,
  renderEditorGmProposal,
  renderEditorGmToolCalls,
  renderEditorGmToolset,
  restoreEditorGmConversation,
  selectEditorGmTool,
  shouldSubmitEditorGmKey,
  bindEditorGmComposer,
  rememberEditorGmMessage,
} from './EditorGmChatClient.js?v=20261221-chat-history-1';
import { renderEditorDraftStatus, setInlineWarningAvailability } from './EditorDraftStatusCard.js?v=20261222-district-room-dedup-1';
import { MapAssetClient } from '../map/MapAssetClient.js?v=20261225-gate7-1';
import { MapController } from '../map/MapController.js?v=20261225-gate7-1';
import { RoomSurfaceAdapter } from '../map/RoomSurfaceAdapter.js?v=20261225-gate7-1';
import {
  TERRAIN_TYPES,
  LIGHTING_LEVELS,
  formatTerrainLabel,
} from './terrainTypes.js?v=20261225-gate7-1';

const transform = globalThis.DungeonCrawlerPlacementTransform;
if (!transform) {
  throw new Error('placement_transform_unavailable');
}

const FAMILIES = ['actor', 'item', 'obstacle', 'trap', 'hazard'];
const SOLID_FAMILIES = ['actor', 'obstacle'];

const FAMILY_COLORS = {
  actor: 0x22c55e,
  item: 0xf59e0b,
  obstacle: 0x6b7280,
  trap: 0xa855f7,
  hazard: 0xf97316,
};

const ROOM_TYPES = [
  'corridor', 'chamber', 'cavern', 'hall', 'shrine', 'vault', 'lair', 'nest',
  'workshop', 'library', 'prison', 'throne_room', 'armory', 'pantry', 'garden',
  'pool', 'mine', 'crypt', 'laboratory', 'barracks', 'marketplace', 'arena',
  'boss_chamber', 'entrance', 'exit', 'stairwell', 'crossroads', 'dead_end',
  'trap_room', 'puzzle_room', 'vault_room', 'safe_room', 'street',
];

const SIZE_CATEGORIES = ['tiny', 'small', 'medium', 'large', 'huge', 'gargantuan', 'district'];

/** Facing index to compass name, as the token notch is drawn (0 is north, clockwise). */
const FACING_NAMES = ['N', 'NE', 'SE', 'S', 'SW', 'NW'];

const TOOLS = ['select', 'add_hex', 'remove_hex', 'terrain', 'elevation', 'place', 'entry_port', 'exit_port'];

/** Generate an RFC 4122 v4 UUID without requiring crypto.randomUUID. */
function uuidv4() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  const bytes = new Uint8Array(16);
  if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
    crypto.getRandomValues(bytes);
  } else {
    for (let i = 0; i < 16; i += 1) {
      bytes[i] = Math.floor(Math.random() * 256);
    }
  }
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0'));
  return `${hex[0]}${hex[1]}${hex[2]}${hex[3]}-${hex[4]}${hex[5]}-${hex[6]}${hex[7]}-${hex[8]}${hex[9]}-${hex[10]}${hex[11]}${hex[12]}${hex[13]}${hex[14]}${hex[15]}`;
}

function debounce(fn, wait) {
  let timer = null;
  return (...args) => {
    if (timer) {
      clearTimeout(timer);
    }
    timer = setTimeout(() => fn(...args), wait);
  };
}

function clearElement(el) {
  while (el && el.firstChild) {
    el.removeChild(el.firstChild);
  }
}

function makeEl(tag, className, text) {
  const el = document.createElement(tag);
  if (className) {
    el.className = className;
  }
  if (text !== undefined && text !== null) {
    el.textContent = text;
  }
  return el;
}

function makeOption(value, label, selected) {
  const option = document.createElement('option');
  option.value = value;
  option.textContent = label;
  if (selected) {
    option.selected = true;
  }
  return option;
}

export class RoomEditorShell {
  /**
   * @param {HTMLElement} container Root element carrying [data-room-editor].
   * @param {object} settings drupalSettings.dungeoncrawlerContent.roomEditor
   */
  constructor(container, settings = {}) {
    this.container = container;
    this.settings = settings && typeof settings === 'object' ? settings : {};
    this.urls = this.settings.urls || {};
    this.csrfToken = String(this.settings.csrfToken || '');

    this.bus = new GameEventBus();
    this.hexCanvas = null;
    this.mapController = null;
    this._mapAssetClient = null;
    this._mapSyncSerial = 0;

    /** @type {object|null} Current room-editor draft (room-editor-draft-v1). */
    this.draft = null;
    this.tool = 'select';
    this.selection = null; // Room, hex, placement, or room-local port selection.
    this._selectedCatalogDefinition = null;

    // Copy/paste (Ctrl+C / Ctrl+V) clipboard for placements. Stores only the
    // instance_id of the copied placement (re-resolved against the live
    // draft at paste time via _findPlacement) rather than a snapshot, so a
    // paste always reflects the object's current facing/overrides/etc. even
    // if it was edited after being copied. `_lastHoverAxial` tracks the most
    // recent hex the pointer was over on the canvas (updated on every stage
    // pointermove, independent of drag state) so Ctrl+V can paste at the
    // cursor position; it falls back to a nearby free hex when the pointer
    // hasn't been over the canvas yet.
    this._clipboard = null;
    this._lastHoverAxial = null;

    this._history = []; // stack of applied forward command ids
    this._redoStack = []; // stack of { undoCommandId, forwardCommandId }

    this.catalog = { items: [], total: 0, limit: 40, offset: 0, family: '', search: '' };
    this._catalogEntryCache = new Map(); // "family:definition_id" -> normalized definition (inspector lookups)

    // Canonical-library artwork. Reuses the same lookup-only sprite cache
    // service the gameplay map uses (js/SpriteService.js) so any object that
    // already has a generated/uploaded image renders that image instead of
    // the family-colored placeholder circle - in both the catalog list and
    // on the canvas. Deliberately uses fetchOne()/GET (lookup-only) rather
    // than the batch-resolve endpoint, which auto-generates missing images
    // server-side: the room editor should only ever *display* existing art,
    // never trigger generation as a side effect of opening the editor.
    this._sprites = new SpriteService();
    this._spriteTextureCache = new Map(); // "family:definition_id" -> PIXI.Texture | 'missing' | 'pending'
    this._catalogSpriteResolveInFlight = false;

    this._busy = false;
    this._waitingOnGenerator = false;
    this._hexMenu = null;
    this._hexSaveQueue = [];
    this._hexSaveRunning = false;
    this._dom = {};
    this._keydownHandler = null;
    this._stageClickHandler = null;
    this._stageMoveHandler = null;
    this._stageUpHandler = null;
    this._canvasLeaveDragHandler = null;
    this._resizeObserver = null;

    // Catalog-to-canvas drag-drop gesture state (see _bindCatalogDragSource).
    this._catalogDragCleanup = null;

    // Transient drag-to-move gesture state for placement tokens. Never
    // written into `draft.room` directly — only the confirmed `move_object`
    // command response mutates room state; this just drives the live token
    // visual while the pointer is down (see _beginPlacementDrag/_handlePlacementDragMove).
    this._dragState = null;
    this._districtContext = null;
    this._districtLoadSerial = 0;
    this._pan = null;
    this._suppressContextMenuUntil = 0;
    this._panMove = (event) => this._onMapPanMove(event);
    this._panEnd = (event) => this._onMapPanEnd(event);
    this._panStart = (event) => this._onMapPanStart(event);
    this._closeHexMenuOutside = (event) => {
      if (this._hexMenu && !this._hexMenu.contains(event.target)) {
        this._closeHexMenu();
      }
    };
    this._closeHexMenuOutside = (event) => {
      if (this._hexMenu && !this._hexMenu.contains(event.target)) {
        this._closeHexMenu();
      }
    };
  }

  // ---------------------------------------------------------------------------
  // Lifecycle
  // ---------------------------------------------------------------------------

  init() {
    this._bindDom();
    this._bindHeaderEvents();
    this._bindToolbarEvents();
    this._bindCatalogEvents();
    this._bindInspectorEvents();
    this._bindAuthorDrawerEvents();
    this._bindGmEvents();
    this._appendGmMessage(
      'assistant',
      'Welcome to the Room Editor GM. Building a playable room is hard; describe what you want to create, edit, inspect, or validate, and I will help you use the same room-authoring capabilities available in this interface.',
    );
    this._initCanvas();
    this._bindViewportControls();
    this._setTool('select');
    this._renderInspector();
    this._loadCatalog(true);

    this._keydownHandler = (event) => this._handleKeydown(event);
    this._dom.selectionBar?.addEventListener('click', (event) => {
      const action = event.target.closest('[data-room-editor-selection-action]')?.getAttribute('data-room-editor-selection-action');
      if (this.selection?.type === 'district_placement'
        && (action === 'rotate-ccw' || action === 'rotate-cw')) {
        this._rotateDistrictSelection(action === 'rotate-cw' ? 1 : -1);
      }
      else if (action === 'rotate-ccw' || action === 'rotate-cw') {
        this._rotateSelection(action === 'rotate-cw' ? 1 : -1);
      } else if (action === 'remove' && this.selection?.type === 'placement') {
        this._sendCommand('remove_object', { instance_id: this.selection.instanceId });
      } else if (action === 'remove' && this.selection?.type === 'port') {
        this._sendCommand(`remove_${this.selection.family}_port`, { port_id: this.selection.portId });
      }
    });
    document.addEventListener('keydown', this._keydownHandler);

    const initialDraftId = new URLSearchParams(window.location.search).get('draft_id');
    const initialRoomId = this.settings.selectedRoomId || null;
    if (initialDraftId) {
      this._setLoadState('Loading room draft…', 'loading');
      this._runExclusive(async () => {
        const result = await this._getJson(this._urlFor('draft', initialDraftId));
        if (result.data.status === 'active') {
          this._setDraft(result.data, 'Resumed room draft.');
          return;
        }
        const roomId = result.data.room_id || initialRoomId;
        const openUrl = String(this.urls.open || '').replace('{room_id}', encodeURIComponent(roomId));
        const opened = await this._getJson(openUrl);
        this._setDraft(opened.data, `Opened published room "${roomId}" read-only. Edit a field to start a draft.`);
      });
    } else if (initialRoomId) {
      this.loadRoom(initialRoomId);
    } else {
      this._setLoadState('Choose a room to begin.', 'idle');
      this._setStatus('Select a room to edit, or start a new one.', 'info');
      this._refreshGmContext();
    }
  }

  destroy() {
    if (this._keydownHandler) {
      document.removeEventListener('keydown', this._keydownHandler);
      this._keydownHandler = null;
    }
    if (this._resizeObserver) {
      this._resizeObserver.disconnect();
      this._resizeObserver = null;
    }
    if (this.hexCanvas?.app?.stage) {
      if (this._stageClickHandler) {
        this.hexCanvas.app.stage.off('pointerdown', this._stageClickHandler);
      }
      if (this._stageMoveHandler) {
        this.hexCanvas.app.stage.off('pointermove', this._stageMoveHandler);
      }
      if (this._stageUpHandler) {
        this.hexCanvas.app.stage.off('pointerup', this._stageUpHandler);
        this.hexCanvas.app.stage.off('pointerupoutside', this._stageUpHandler);
      }
    }
    if (this.hexCanvas?.app?.view && this._canvasLeaveDragHandler) {
      this.hexCanvas.app.view.removeEventListener('mouseleave', this._canvasLeaveDragHandler);
    }
    this._stageClickHandler = null;
    this._stageMoveHandler = null;
    this._stageUpHandler = null;
    this._canvasLeaveDragHandler = null;
    window.removeEventListener('pointermove', this._panMove);
    window.removeEventListener('pointerup', this._panEnd, true);
    window.removeEventListener('pointercancel', this._panEnd, true);
    this._dom.canvasContainer?.removeEventListener('pointerdown', this._panStart, true);
    document.removeEventListener('pointerdown', this._closeHexMenuOutside);
    this._closeHexMenu();
    document.removeEventListener('pointerdown', this._closeHexMenuOutside);
    this._closeHexMenu();
    this._dragState = null;
    this._districtLoadSerial += 1;
    this._districtContext = null;
    this._mapSyncSerial = (this._mapSyncSerial || 0) + 1;
    const controller = this.mapController;
    this.mapController = null;
    this._mapAssetClient = null;
    if (controller) {
      controller.dispose().catch((error) => {
        console.warn('[RoomEditor] map controller teardown failed', error);
      });
    }
    if (this._catalogDragCleanup) {
      this._catalogDragCleanup();
      this._catalogDragCleanup = null;
    }
    this.hexCanvas?.destroy();
    this.hexCanvas = null;
    this.bus.destroy();
  }

  // ---------------------------------------------------------------------------
  // DOM binding
  // ---------------------------------------------------------------------------

  _bindDom() {
    const q = (selector) => this.container.querySelector(selector);
    this._dom = {
      status: q('[data-room-editor-status]'),
      placePreview: q('[data-room-editor-place-preview]'),
      placeImage: q('[data-room-editor-place-image]'),
      placeImageTrigger: q('[data-room-editor-place-image-trigger]'),
      placePlaceholder: q('[data-room-editor-place-placeholder]'),
      placeStatus: q('[data-room-editor-place-status]'),
      placeVersion: q('[data-room-editor-place-version]'),
      placeVersionField: q('[data-room-editor-place-version-field]'),
      placePromote: q('[data-room-editor-place-promote]'),
      placeImageBtn: q('[data-room-editor-action="place-image"]'),
      metadataForm: q('[data-room-editor-metadata-form]'),
      metadataElevation: q('[data-room-editor-meta-elevation]'),
      roomSelect: q('[data-room-editor-room-select]'),
      historySelect: q('[data-room-editor-history-select]'),
      undoBtn: q('[data-room-editor-action="undo"]'),
      selectionBar: q('[data-room-editor-selection-bar]'),
      selectionName: q('[data-room-editor-selection-name]'),
      redoBtn: q('[data-room-editor-action="redo"]'),
      newRoomBtn: q('[data-room-editor-action="new-room"]'),
      loadRoomBtn: q('[data-room-editor-action="load-room"]'),
      loadHistoryBtn: q('[data-room-editor-action="load-history"]'),
      saveBtn: q('[data-room-editor-action="save"]'),
      trimBtn: q('[data-room-editor-action="trim-to-room"]'),
      publishBtn: q('[data-room-editor-action="publish"]'),
      validateBtn: q('[data-room-editor-action="validate"]'),
      validateProfile: q('[data-room-editor-validate-profile]'),
      publishVersion: q('[data-room-editor-publish-version]'),
      publishNote: q('[data-room-editor-publish-note]'),
      toolbar: q('[data-room-editor-toolbar]'),
      terrainValue: q('[data-room-editor-terrain-value]'),
      terrainImagePanel: q('[data-room-editor-terrain-image-panel]'),
      terrainImageName: q('[data-room-editor-terrain-image-name]'),
      terrainImageDescription: q('[data-room-editor-terrain-image-description]'),
      elevationValue: q('[data-room-editor-elevation-value]'),
      canvasContainer: q('[data-room-editor-canvas]'),
      catalogSearch: q('[data-room-editor-catalog-search]'),
      catalogFamily: q('[data-room-editor-catalog-family]'),
      catalogList: q('[data-room-editor-catalog-list]'),
      catalogEmpty: q('[data-room-editor-catalog-empty]'),
      catalogMoreBtn: q('[data-room-editor-action="catalog-more"]'),
      catalogSelectedLabel: q('[data-room-editor-catalog-selected]'),
      catalogCreateBtn: q('[data-room-editor-action="catalog-create-definition"]'),
      catalogEditBtn: q('[data-room-editor-action="catalog-edit-definition"]'),
      generatePrompt: q('[data-room-editor-generation-prompt]'),
      generateTheme: q('[data-room-editor-generation-theme]'),
      generateSize: q('[data-room-editor-generation-size]'),
      generateMinHexes: q('[data-room-editor-generation-min-hexes]'),
      generateMaxHexes: q('[data-room-editor-generation-max-hexes]'),
      generateSeed: q('[data-room-editor-generation-seed]'),
      generateBtn: q('[data-room-editor-action="generate-room-layout"]'),
      defGenFamily: q('[data-room-editor-defgen-family]'),
      defGenPrompt: q('[data-room-editor-defgen-prompt]'),
      defGenSubtype: q('[data-room-editor-defgen-subtype]'),
      defGenLevel: q('[data-room-editor-defgen-level]'),
      defGenBtn: q('[data-room-editor-action="generate-canonical-definition"]'),
      inspectorBody: q('[data-room-editor-inspector-body]'),
      validationList: q('[data-room-editor-validation-list]'),
      workspace: q('[data-room-editor-workspace]'),
      authorDrawer: q('[data-room-editor-author-drawer]'),
      authorDrawerToggle: q('[data-room-editor-action="toggle-author-drawer"]'),
      gmPanel: q('[data-room-editor-gm-panel]'),
      gmState: q('[data-room-editor-gm-state]'),
      gmStatus: q('[data-room-editor-gm-status]'),
      gmContext: q('[data-room-editor-gm-context]'),
      gmContextToggle: q('[data-room-editor-action="gm-toggle-context"]'),
      gmTools: q('[data-room-editor-gm-tools]'),
      gmToolsToggle: q('[data-room-editor-action="gm-toggle-tools"]'),
      gmTranscript: q('[data-room-editor-gm-transcript]'),
      gmPlan: q('[data-room-editor-gm-plan]'),
      gmPlanList: q('[data-room-editor-gm-plan-list]'),
      gmApplyPlanBtn: q('[data-room-editor-action="gm-apply-plan"]'),
      gmPreviewPlanBtn: q('[data-room-editor-action="gm-preview-plan"]'),
      gmDiscardPlanBtn: q('[data-room-editor-action="gm-discard-plan"]'),
      gmForm: q('[data-room-editor-gm-form]'),
      gmInput: q('[data-room-editor-gm-input]'),
      gmDryRun: q('[data-room-editor-gm-dry-run]'),
    };
    TERRAIN_TYPES.forEach((value) => {
      this._dom.terrainValue?.appendChild(makeOption(value, formatTerrainLabel(value), value === 'stone_floor'));
    });
    this._dom.terrainValue?.addEventListener('change', () => {
      this._syncTerrainImagePanel(this._dom.terrainValue.value);
    });
    this._syncTerrainImagePanel(this._dom.terrainValue?.value || 'stone_floor');
    const populate = (selector, values) => {
      const select = this._dom.metadataForm?.querySelector(selector);
      if (!select) return;
      values.forEach((value) => select.appendChild(makeOption(value, formatTerrainLabel(value))));
    };
    populate('[data-room-editor-meta="room_type"]', ROOM_TYPES);
    populate('[data-room-editor-meta="size_category"]', SIZE_CATEGORIES);
    populate('[data-room-editor-meta="terrain_type"]', TERRAIN_TYPES);
  }

  _syncTerrainImagePanel(terrainType) {
    const panel = this._dom.terrainImagePanel;
    const template = String(this.urls.objectImage || '');
    const label = formatTerrainLabel(terrainType);
    const displayName = label ? label[0].toUpperCase() + label.slice(1) : 'Terrain tile';
    if (this._dom.terrainImageName) {
      this._dom.terrainImageName.textContent = displayName;
    }
    if (this._dom.terrainImageDescription) {
      this._dom.terrainImageDescription.textContent = `Shared generated terrain tile for canonical ${displayName.toLowerCase()} hexes.`;
    }
    if (!panel || !template) return;
    panel.dataset.endpoint = template
      .replace('{kind}', 'terrain')
      .replace('{object_id}', encodeURIComponent(terrainType));
    panel.dataset.csrfToken = this.settings.csrfToken || '';
    Drupal.dungeoncrawlerObjectImagePanel?.refresh(panel);
  }

  async _loadTerrainTextures() {
    await this._syncMapTerrainScene();
  }

  /**
   * Build the shared room map scene from the current draft and push its
   * terrain textures onto HexCanvas through MapController.
   *
   * Never throws: scene/asset refresh failures are logged and leave the
   * canvas untouched. Stale runs are discarded whenever the draft changes or
   * another sync starts.
   */
  async _syncMapTerrainScene() {
    const draft = this.draft;
    const room = draft?.room;
    const hexCanvas = this.hexCanvas;
    if (!room || !Array.isArray(room.hexes) || !hexCanvas) {
      return;
    }
    if (typeof hexCanvas.setTerrainTextures !== 'function') {
      return;
    }
    if (!String(room.room_id || '').trim()) {
      return;
    }
    const serial = (this._mapSyncSerial || 0) + 1;
    this._mapSyncSerial = serial;

    const previous = this.mapController;
    this.mapController = null;
    if (previous) {
      try {
        await previous.dispose();
      }
      catch (error) {
        console.warn('[RoomEditor] map controller dispose failed', error);
      }
    }
    if (serial !== this._mapSyncSerial || this.draft !== draft) {
      return;
    }

    let controller = null;
    try {
      if (!this._mapAssetClient) {
        this._mapAssetClient = new MapAssetClient();
      }
      const host = this._dom?.canvasContainer || this.container;
      const configHexSize = Number(hexCanvas?.config?.hexSize);
      const hexSize = Number.isFinite(configHexSize) && configHexSize >= 0.01 ? configHexSize : 32;
      const rawRevision = Number(draft?.revision);
      const revision = Number.isInteger(rawRevision) && rawRevision >= 0 ? rawRevision : 0;
      const rawCampaign = Number(room.campaign_id ?? draft?.campaign_id ?? 0);
      const campaignId = Number.isInteger(rawCampaign) && rawCampaign >= 0 ? rawCampaign : 0;
      const viewportWidth = Number(host?.clientWidth);
      const viewportHeight = Number(host?.clientHeight);
      const mountSettings = {
        canvasRoom: room,
        hexSize,
        revision,
        campaignId,
      };
      if (Number.isFinite(viewportWidth) && viewportWidth > 0) {
        mountSettings.viewportWidth = viewportWidth;
      }
      if (Number.isFinite(viewportHeight) && viewportHeight > 0) {
        mountSettings.viewportHeight = viewportHeight;
      }
      const adapter = new RoomSurfaceAdapter();
      controller = new MapController(adapter, {
        assetClient: this._mapAssetClient,
        canvasBus: this.bus,
        canvasFactory: () => hexCanvas,
      });
      await controller.init(host, mountSettings);
    }
    catch (error) {
      console.warn('[RoomEditor] map scene initialization failed', error);
      return;
    }
    if (serial !== this._mapSyncSerial || this.draft !== draft) {
      try {
        await controller.dispose();
      }
      catch (error) {
        console.warn('[RoomEditor] stale map controller dispose failed', error);
      }
      return;
    }
    this.mapController = controller;

    try {
      await controller.refreshAssets();
    }
    catch (error) {
      console.warn('[RoomEditor] map asset refresh failed', error);
    }
    if (serial !== this._mapSyncSerial || this.draft !== draft || this.mapController !== controller) {
      return;
    }
    try {
      await controller.applyTerrainTextures(hexCanvas);
    }
    catch (error) {
      console.warn('[RoomEditor] terrain texture update failed', error);
    }
  }

  _bindViewportControls() {
    this.container.querySelectorAll('[data-room-editor-viewport]').forEach((button) => {
      button.addEventListener('click', () => this._runViewportAction(button.dataset.roomEditorViewport));
    });
  }

  _runViewportAction(action) {
    if (!this.hexCanvas) {
      return;
    }
    const pan = 72;
    if (action === 'zoom-in') this.hexCanvas.zoomBy(1.2);
    else if (action === 'zoom-out') this.hexCanvas.zoomBy(1 / 1.2);
    else if (action === 'pan-left') this.hexCanvas.panBy(-pan, 0);
    else if (action === 'pan-right') this.hexCanvas.panBy(pan, 0);
    else if (action === 'pan-up') this.hexCanvas.panBy(0, -pan);
    else if (action === 'pan-down') this.hexCanvas.panBy(0, pan);
    else if (action === 'recenter') this._fitRoomToView();
  }

  _bindHeaderEvents() {
    this._dom.placeImageBtn?.addEventListener('click', () => this._refreshPlaceImage(true));
    this._dom.placeImageTrigger?.addEventListener('click', () => {
      if (this._dom.placeImage?.src) {
        window.open(this._dom.placeImage.src, '_blank', 'noopener');
      }
    });
    this._dom.placeVersion?.addEventListener('change', () => {
      const option = this._dom.placeVersion.selectedOptions?.[0];
      const url = String(option?.dataset?.url || '');
      if (url && this._dom.placeImage) {
        this._dom.placeImage.src = url;
        this._dom.placeStatus.textContent = `Showing image ${option.textContent}.`;
      }
    });
    this._dom.placePromote?.addEventListener('click', () => this._promotePlaceImage());
    this._dom.metadataForm?.addEventListener('submit', (event) => {
      event.preventDefault();
      this._saveRoomMetadata();
    });
    this._dom.metadataForm?.addEventListener('change', async (event) => {
      if (this.draft?.draft_id || !this.draft?.read_only) {
        return;
      }
      const control = event.target;
      const controlName = String(control?.dataset?.roomEditorMeta || '');
      const saved = control?.type === 'checkbox' ? control.checked : control?.value;
      const created = await this._runExclusive(() => this._ensureMutableDraft());
      if (!created || !controlName) {
        return;
      }
      const refreshed = this._dom.metadataForm?.querySelector(`[data-room-editor-meta="${controlName}"]`);
      if (!refreshed) {
        return;
      }
      if (refreshed.type === 'checkbox') {
        refreshed.checked = saved;
      }
      else {
        refreshed.value = saved;
      }
    });
    this._dom.newRoomBtn?.addEventListener('click', () => this.createNewRoom());
    this._dom.loadRoomBtn?.addEventListener('click', () => {
      const roomId = this._dom.roomSelect?.value || '';
      if (roomId) {
        this.loadRoom(roomId);
      } else {
        this._setStatus('Choose a room from the list first.', 'error');
      }
    });
    this._dom.loadHistoryBtn?.addEventListener('click', () => this.loadHistorySelection());
    this._dom.undoBtn?.addEventListener('click', () => this.undo());
    this._dom.redoBtn?.addEventListener('click', () => this.redo());
    this._dom.saveBtn?.addEventListener('click', () => this.save());
    this._dom.trimBtn?.addEventListener('click', () => this._sendCommand('trim_to_room', {}));
    this._dom.publishBtn?.addEventListener('click', () => this.publish());
    this._dom.validateBtn?.addEventListener('click', () => {
      this.validate(this._dom.validateProfile?.value || 'editing');
    });
  }

  _bindToolbarEvents() {
    this._dom.terrainImagePanel?.addEventListener('dungeoncrawler:object-image-change', async (event) => {
      const terrainType = String(this._dom.terrainValue?.value || '');
      const url = String(event.detail?.preview_url || '');
      if (!terrainType || !url) {
        return;
      }
      await this._loadTerrainTextures();
    });
    this._dom.toolbar?.querySelectorAll('[data-room-editor-tool]').forEach((btn) => {
      btn.addEventListener('click', () => this._setTool(btn.getAttribute('data-room-editor-tool')));
    });
  }

  _bindCatalogEvents() {
    const debouncedSearch = debounce(() => {
      this.catalog.search = this._dom.catalogSearch?.value.trim() || '';
      this._loadCatalog(true);
    }, 300);
    this._dom.catalogSearch?.addEventListener('input', debouncedSearch);
    this._dom.catalogFamily?.addEventListener('change', () => {
      this.catalog.family = this._dom.catalogFamily?.value || '';
      this._loadCatalog(true);
    });
    this._dom.catalogMoreBtn?.addEventListener('click', () => this._loadCatalog(false));
    this._dom.catalogCreateBtn?.addEventListener('click', () => {
      const family = this.catalog.family || this._dom.defGenFamily?.value || 'obstacle';
      const url = this._canonicalLibraryCreateUrl(family);
      if (url) {
        window.open(url, '_blank', 'noopener');
      } else {
        this._setStatus('Canonical library create route is not configured.', 'error');
      }
    });
    this._dom.catalogEditBtn?.addEventListener('click', () => {
      const selected = this._selectedCatalogDefinition;
      if (!selected) {
        this._setStatus('Select a catalog object first.', 'error');
        return;
      }
      const url = this._canonicalLibraryEditUrl(selected.family, selected.definition_id);
      if (url) {
        window.open(url, '_blank', 'noopener');
      }
    });
  }

  _bindInspectorEvents() {
    // Inspector content is rebuilt on selection change; delegate clicks so
    // handlers survive re-renders.
    this._dom.inspectorBody?.addEventListener('click', (event) => this._handleInspectorClick(event));
  }

  // ---------------------------------------------------------------------------
  // Canvas
  // ---------------------------------------------------------------------------

  _initCanvas() {
    if (!this._dom.canvasContainer) {
      return;
    }
    this.hexCanvas = new HexCanvas(this._dom.canvasContainer, this.bus, {
      hexSize: 32,
      minZoom: 0.01,
      showGrid: true,
      showHexIndicators: true,
      batchRoomHexesAt: 800,
    });
    this.hexCanvas.init();
    this._mapAssetClient = new MapAssetClient();
    this._dom.canvasContainer?.addEventListener('pointerdown', this._panStart, true);
    this.bus.on('room:changed', () => this._renderPlacements());
    this.bus.on('canvas:hex-contextmenu', ({ q, r, clientX, clientY }) => {
      if (Date.now() >= this._suppressContextMenuUntil) {
        this._openHexSelectionProperties([{ q, r }], clientX, clientY);
      }
    });
    this._dom.canvasContainer?.addEventListener('pointerdown', this._panStart, true);
    document.addEventListener('pointerdown', this._closeHexMenuOutside);
    this._bindCanvasResize();

    if (this.hexCanvas.app?.stage) {
      this._stageClickHandler = (event) => this._handleStageClick(event);
      this.hexCanvas.app.stage.on('pointerdown', this._stageClickHandler);
      // Placement drag-to-move: tokens start the gesture (see _renderPlacements),
      // but move/end are tracked on the stage so the drag survives the pointer
      // leaving the token's small hit area mid-gesture. Both placements and
      // entry/exit ports share this dispatcher, distinguished by
      // `this._dragState.kind`.
      this._stageMoveHandler = (event) => this._handleStageDragMove(event);
      this.hexCanvas.app.stage.on('pointermove', this._stageMoveHandler);
      this._stageUpHandler = (event) => this._handleStageDragEnd(event);
      this.hexCanvas.app.stage.on('pointerup', this._stageUpHandler);
      this.hexCanvas.app.stage.on('pointerupoutside', this._stageUpHandler);
    }
    if (this.hexCanvas.app?.view) {
      this._canvasLeaveDragHandler = () => this._cancelStageDrag();
      this.hexCanvas.app.view.addEventListener('mouseleave', this._canvasLeaveDragHandler);
    }
    this._logCanvasDiagnostics('init');
  }

  _onMapPanStart(event) {
    if (!this.hexCanvas || ![0, 2].includes(event.button)) return;
    const axial = this._clientPointToAxial(event.clientX, event.clientY);
    if (!axial) return;
    if (event.button === 0 && this._hexHasInteractiveContent(axial.q, axial.r)) {
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    const mode = event.button === 0 ? 'select' : 'pan';
    this._pan = {
      pointerId: event.pointerId,
      button: event.button,
      mode,
      x: event.clientX,
      y: event.clientY,
      start: axial,
      moved: false,
      selected: new Map(),
    };
    if (mode === 'select') {
      this._pan.selected.set(`${axial.q}:${axial.r}`, axial);
      this.hexCanvas.renderMovementBandOverlay({ step: [axial] });
    }
    this._dom.canvasContainer?.setAttribute('data-panning', 'true');
    window.addEventListener('pointermove', this._panMove);
    window.addEventListener('pointerup', this._panEnd, true);
    window.addEventListener('pointercancel', this._panEnd, true);
  }

  _onMapPanMove(event) {
    if (!this._pan || event.pointerId !== this._pan.pointerId) return;
    if (Math.hypot(event.clientX - this._pan.x, event.clientY - this._pan.y) > 2) {
      this._pan.moved = true;
    }
    if (this._pan.mode === 'pan') {
      this.hexCanvas.panBy(event.clientX - this._pan.x, event.clientY - this._pan.y);
    } else {
      const axial = this._clientPointToAxial(event.clientX, event.clientY);
      if (axial) {
        this._pan.selected.set(`${axial.q}:${axial.r}`, axial);
        this.hexCanvas.renderMovementBandOverlay({ step: Array.from(this._pan.selected.values()) });
      }
    }
    this._pan.x = event.clientX;
    this._pan.y = event.clientY;
  }

  _onMapPanEnd(event) {
    if (!this._pan || event.pointerId !== this._pan.pointerId) return;
    event.preventDefault();
    event.stopPropagation();
    const gesture = this._pan;
    this._pan = null;
    this._dom.canvasContainer?.removeAttribute('data-panning');
    window.removeEventListener('pointermove', this._panMove);
    window.removeEventListener('pointerup', this._panEnd, true);
    window.removeEventListener('pointercancel', this._panEnd, true);
    if (gesture.mode === 'select') {
      this._openHexSelectionProperties(Array.from(gesture.selected.values()), event.clientX, event.clientY);
    } else if (gesture.button === 2 && !gesture.moved) {
      this._suppressContextMenuUntil = Date.now() + 250;
      this._openHexSelectionProperties([gesture.start], event.clientX, event.clientY);
    } else {
      this.hexCanvas?.clearMovementBandOverlay();
    }
  }

  _hexHasInteractiveContent(q, r) {
    const key = `${q}:${r}`;
    for (const placement of this.draft?.room?.placements || []) {
      const anchor = placement.anchor_hex || {};
      for (const offset of placement.footprint || []) {
        const rotated = transform.rotate(Number(offset.q || 0), Number(offset.r || 0), Number(placement.facing || 0));
        if (`${Number(anchor.q || 0) + rotated.q}:${Number(anchor.r || 0) + rotated.r}` === key) {
          return true;
        }
      }
    }
    for (const family of ['entry_ports', 'exit_ports']) {
      if ((this.draft?.room?.[family] || []).some((port) => (
        Number(port?.hex?.q) === Number(q) && Number(port?.hex?.r) === Number(r)
      ))) {
        return true;
      }
    }
    return false;
  }

  _bindCanvasResize() {
    if (!this._dom.canvasContainer || typeof ResizeObserver === 'undefined') {
      this._logCanvasDiagnostics('resize-observer-unavailable');
      return;
    }
    this._resizeObserver = new ResizeObserver(() => {
      window.requestAnimationFrame(() => {
        this.hexCanvas?.resizeToContainer();
        this._fitRoomToView();
      });
    });
    this._resizeObserver.observe(this._dom.canvasContainer);
  }

  _clearDistrictContext() {
    this._districtLoadSerial += 1;
    this._districtContext = null;
    this.bus.emit('map:changed', { mapId: null, placements: null });
    this._renderDraftStatus(this._gm?.context?.current_state ?? this.draft?.authoring_status ?? null);
    this._renderInspector();
  }

  _hasDistrictContext(draft = this.draft) {
    return draft?.room?.room_type === 'street'
      && Array.isArray(draft.district_drafts)
      && draft.district_drafts.length > 0
      && Boolean(this.urls.dungeonDescribe);
  }

  _renderDraftStatus(status) {
    const context = this._districtContext;
    const districtRooms = Array.isArray(context?.model?.placements)
      ? context.model.placements.filter(
        (placement) => placement.placement_id !== context.streetPlacement.placement_id,
      )
      : [];
    renderEditorDraftStatus(this._dom.gmStatus, status, {
      districtRooms,
      findings: status?.findings || this._gm?.context?.validation_summary?.findings || [],
      warningBusy: this._busy,
      onReportFinding: (finding) => this._reportFinding(finding),
    });
  }

  async _refreshDistrictContext() {
    if (!this._hasDistrictContext()) {
      return;
    }
    const roomId = String(this.draft?.room?.room_id || '');
    const drafts = this.draft.district_drafts;
    const preferredDungeonId = String(this.settings.selectedDungeonId || '');
    const district = drafts.find((draft) => draft.dungeon_id === preferredDungeonId) || drafts[0];
    const serial = ++this._districtLoadSerial;
    const url = String(this.urls.dungeonDescribe).replace('{draft_id}', encodeURIComponent(district.draft_id));
    const response = await this._getJson(url);
    if (serial !== this._districtLoadSerial || this.draft?.room?.room_id !== roomId) {
      return;
    }
    const model = response?.data || null;
    const streetPlacement = model?.placements?.find((placement) => placement.room_id === roomId && placement.resolved);
    if (!model || !streetPlacement) {
      throw new Error('district_street_projection_unavailable');
    }
    this._districtContext = {
      draftId: district.draft_id,
      dungeonId: district.dungeon_id,
      model,
      streetPlacement,
      streetSpec: {
        origin: { ...streetPlacement.origin },
        rotation_steps: Number(streetPlacement.rotation_steps || 0),
      },
      streetHexes: new Set((streetPlacement.room.hexes || []).map((hex) => transform.hexKey(hex))),
    };

    if (Number(this.draft.revision) === 0 && this.draft.base_version_id !== streetPlacement.version_id) {
      this._setStatus('Refreshing this untouched draft from the district’s pinned terrain version…', 'info');
      await this._sendCommand('restore_published_base', { version_id: streetPlacement.version_id });
      return;
    }
    if (this.draft.base_version_id !== streetPlacement.version_id
      && !this._districtRoomMatchesPinned(streetPlacement)) {
      this._setStatus(
        'This district view uses the dungeon’s pinned terrain, but the room draft has local edits on an older base. Restore the published base or repin the room after publishing.',
        'warning',
      );
    }
    this._emitDistrictMap();
  }

  _districtRoomMatchesPinned(streetPlacement) {
    const draftHexes = Array.isArray(this.draft?.room?.hexes) ? this.draft.room.hexes : [];
    const pinnedHexes = Array.isArray(streetPlacement?.room?.hexes) ? streetPlacement.room.hexes : [];
    if (draftHexes.length !== pinnedHexes.length) {
      return false;
    }
    const draft = new Map(draftHexes.map((hex) => [
      transform.hexKey(hex),
      [hex.terrain_type, Number(hex.elevation_ft || 0), hex.lighting],
    ]));
    return pinnedHexes.every((hex) => {
      const value = draft.get(transform.hexKey(hex));
      return value
        && value[0] === hex.terrain_type
        && value[1] === Number(hex.elevation_ft || 0)
        && value[2] === hex.lighting;
    });
  }

  _emitDistrictMap() {
    const context = this._districtContext;
    if (!context?.model || !context.streetSpec) {
      return;
    }
    const projection = projectDungeonMap(context.model, {
      coordinateSpec: context.streetSpec,
      basePlacementId: context.streetPlacement.placement_id,
      tint: (index) => this._districtPlacementTint(index),
    });
    context.projectedPlacements = projection.projectedPlacements;
    context.occupancy = projection.occupancy;
    this.bus.emit('map:changed', {
      mapId: context.draftId,
      placements: projection.placements,
      ports: projection.ports,
      objects: projection.objects,
      links: projection.links,
      occupancy: projection.occupancy,
    });
    this._renderDraftStatus(this._gm?.context?.current_state ?? this.draft?.authoring_status ?? null);
    this._setLoadState('Room and district placements ready.', 'ready');
    this._renderInspector();
    this._fitRoomToView();
  }

  _districtPlacementTint(index) {
    const colors = [0x38bdf8, 0xf59e0b, 0xa855f7, 0x22c55e, 0xf97316, 0x818cf8];
    return colors[index % colors.length];
  }

  _beginDistrictRoomInteraction(axial, event) {
    const context = this._districtContext;
    if (!context || this._busy || Number(event?.data?.button || 0) !== 0) {
      return false;
    }
    const claimants = context.occupancy?.[transform.hexKey(axial)] || [];
    if (claimants.length === 0) {
      return false;
    }
    const placementId = claimants
      .slice()
      .sort((a, b) => {
        const aCount = context.projectedPlacements.get(a)?.localHexes.length || Infinity;
        const bCount = context.projectedPlacements.get(b)?.localHexes.length || Infinity;
        return aCount - bCount;
      })[0];
    const projected = context.projectedPlacements.get(placementId);
    if (!projected || projected.isBase) {
      return false;
    }
    this.selection = { type: 'district_placement', placementId };
    this._renderInspector();
    const global = event?.data?.global;
    const level = transform.toLevel(
      { q: Number(axial.q), r: Number(axial.r) },
      context.streetSpec,
    );
    this._dragState = {
      kind: 'district_room',
      placementId,
      origin: { ...projected.placement.origin },
      rotation: Number(projected.placement.rotation_steps || 0),
      anchor: transform.toRoomLocal(level, projected.spec),
      footprint: (projected.placement.room.hexes || []).map((hex) => ({
        q: Number(hex.q),
        r: Number(hex.r),
      })),
      currentOrigin: { ...projected.placement.origin },
      startX: Number(global?.x || 0),
      startY: Number(global?.y || 0),
      moved: false,
    };
    this.hexCanvas.setPanEnabled(false);
    return true;
  }

  _districtCandidateOrigin(drag, localAxial) {
    const level = transform.toLevel(
      { q: Number(localAxial.q), r: Number(localAxial.r) },
      this._districtContext.streetSpec,
    );
    const offset = transform.rotate(Number(drag.anchor.q), Number(drag.anchor.r), Number(drag.rotation));
    return { q: level.q - offset.q, r: level.r - offset.r };
  }

  _districtGhostHexes(drag, origin) {
    const spec = { origin, rotation_steps: Number(drag.rotation || 0) };
    return drag.footprint.map((hex) => transform.toRoomLocal(
      transform.toLevel(hex, spec),
      this._districtContext.streetSpec,
    ));
  }

  _handleDistrictRoomDragMove(event) {
    const drag = this._dragState;
    const global = event?.data?.global;
    if (!drag || !global || !this.hexCanvas || !this._districtContext) {
      return;
    }
    const axial = this.hexCanvas.globalToAxial(global.x, global.y);
    if (!axial) {
      return;
    }
    drag.currentOrigin = this._districtCandidateOrigin(drag, {
      q: Math.round(axial.q),
      r: Math.round(axial.r),
    });
    drag.moved = true;
    const hexes = this._districtGhostHexes(drag, drag.currentOrigin);
    const valid = hexes.length > 0
      && hexes.every((hex) => this._districtContext.streetHexes.has(transform.hexKey(hex)));
    this.bus.emit('map:ghost', { hexes, valid });
  }

  _handleDistrictRoomDragEnd(event) {
    const drag = this._dragState;
    if (!drag) {
      return;
    }
    this._dragState = null;
    this.hexCanvas?.setPanEnabled(this.tool === 'select');
    this.bus.emit('map:ghost', null);
    const global = event?.data?.global;
    const clicked = global
      && Math.hypot(global.x - drag.startX, global.y - drag.startY) < 6;
    if (clicked || !drag.moved
      || (drag.currentOrigin.q === drag.origin.q && drag.currentOrigin.r === drag.origin.r)) {
      return;
    }
    this._moveDistrictRoom(drag.placementId, drag.currentOrigin);
  }

  _cancelDistrictRoomDrag() {
    this._dragState = null;
    this.hexCanvas?.setPanEnabled(this.tool === 'select');
    this.bus.emit('map:ghost', null);
    this._emitDistrictMap();
  }

  async _sendDistrictCommand(type, payload, successMessage) {
    const context = this._districtContext;
    if (!context?.draftId || !this.urls.dungeonCommand) {
      this._setStatus('No editable district draft is available for this room.', 'error');
      return null;
    }
    const url = String(this.urls.dungeonCommand).replace('{draft_id}', encodeURIComponent(context.draftId));
    return this._runExclusive(async () => {
      let result;
      try {
        result = await this._postJson(url, {
          command_id: uuidv4(),
          expected_revision: Number(context.model.revision),
          type,
          payload,
          issued_at: new Date().toISOString(),
        });
      }
      catch (error) {
        if (error?.status === 409) {
          const describeUrl = String(this.urls.dungeonDescribe)
            .replace('{draft_id}', encodeURIComponent(context.draftId));
          const refreshed = await this._getJson(describeUrl);
          this._districtContext.model = refreshed.data;
          this._emitDistrictMap();
          this._renderInspector();
        }
        throw error;
      }
      this._districtContext.model = result.data.model;
      this._emitDistrictMap();
      this._renderInspector();
      this._setStatus(successMessage, 'success');
      return result.data;
    });
  }

  async _moveDistrictRoom(placementId, origin) {
    return this._sendDistrictCommand(
      'move_room_placement',
      { placement_id: placementId, origin },
      'Moved the room in the district.',
    );
  }

  async _rotateDistrictSelection(direction) {
    const placementId = this.selection?.type === 'district_placement'
      ? this.selection.placementId
      : null;
    const placement = this._districtContext?.model?.placements?.find(
      (candidate) => candidate.placement_id === placementId,
    );
    if (!placement) {
      return null;
    }
    const rotation = (Number(placement.rotation_steps || 0) + direction + 6) % 6;
    return this._sendDistrictCommand(
      'rotate_room_placement',
      { placement_id: placementId, rotation_steps: rotation },
      `Rotated the room 60° ${direction > 0 ? 'clockwise' : 'counter-clockwise'} in the district.`,
    );
  }

  _fitRoomToView() {
    const hexes = Array.isArray(this.draft?.room?.hexes) ? this.draft.room.hexes : [];
    if (!this.hexCanvas?.app || hexes.length === 0) {
      this._logCanvasDiagnostics('fit-skipped');
      return;
    }
    const hexSize = Number(this.hexCanvas.config.hexSize || 32);
    const points = hexes
      .map((hex) => this.hexCanvas.hexVisualPosition(Number(hex.q), Number(hex.r), hexSize))
      .filter((point) => Number.isFinite(point.x) && Number.isFinite(point.y));
    if (points.length === 0) {
      this._logCanvasDiagnostics('fit-no-valid-points', { hexCount: hexes.length });
      return;
    }
    const bounds = points.reduce((acc, point) => ({
      minX: Math.min(acc.minX, point.x - hexSize),
      maxX: Math.max(acc.maxX, point.x + hexSize),
      minY: Math.min(acc.minY, point.y - hexSize),
      maxY: Math.max(acc.maxY, point.y + hexSize),
    }), { minX: Infinity, maxX: -Infinity, minY: Infinity, maxY: -Infinity });
    const roomWidth = Math.max(1, bounds.maxX - bounds.minX);
    const roomHeight = Math.max(1, bounds.maxY - bounds.minY);
    const screenWidth = Number(this.hexCanvas.app.screen?.width || this._dom.canvasContainer?.clientWidth || 800);
    const screenHeight = Number(this.hexCanvas.app.screen?.height || this._dom.canvasContainer?.clientHeight || 600);
    const padding = 80;
    const fitScale = Math.min(
      (screenWidth - padding) / roomWidth,
      (screenHeight - padding) / roomHeight,
    );
    const scale = Math.max(
      this.hexCanvas.config.minZoom,
      Math.min(this.hexCanvas.config.maxZoom, Number.isFinite(fitScale) ? fitScale : 1),
    );
    const centerX = (bounds.minX + bounds.maxX) / 2;
    const centerY = (bounds.minY + bounds.maxY) / 2;
    this.hexCanvas.setWorldScale(scale);
    this.hexCanvas.setWorldPosition(
      (screenWidth / 2) - (centerX * scale),
      (screenHeight / 2) - (centerY * scale),
    );
    this._logCanvasDiagnostics('fit-applied', { hexCount: hexes.length, bounds, scale });
  }

  _logCanvasDiagnostics(phase, extra = {}) {
    const container = this._dom.canvasContainer;
    const canvas = container?.querySelector('canvas') || null;
    const containerRect = container?.getBoundingClientRect?.();
    const canvasRect = canvas?.getBoundingClientRect?.();
    console.debug('[RoomEditor] canvas diagnostics', {
      phase,
      hasPixi: Boolean(window.PIXI),
      hasHexCanvas: Boolean(this.hexCanvas),
      hasApp: Boolean(this.hexCanvas?.app),
      draftId: this.draft?.draft_id || null,
      roomId: this.draft?.room?.room_id || null,
      hexCount: Array.isArray(this.draft?.room?.hexes) ? this.draft.room.hexes.length : 0,
      container: containerRect ? {
        width: Math.round(containerRect.width),
        height: Math.round(containerRect.height),
      } : null,
      canvas: canvasRect ? {
        width: Math.round(canvasRect.width),
        height: Math.round(canvasRect.height),
        attrWidth: canvas?.width || null,
        attrHeight: canvas?.height || null,
      } : null,
      ...extra,
    });
  }

  _handleStageClick(event) {
    if (!this.draft || this._busy) {
      return;
    }
    const global = event?.data?.global;
    if (!global) {
      return;
    }
    const axial = this.hexCanvas?.globalToAxial(global.x, global.y);
    if (!axial || !Number.isFinite(axial.q) || !Number.isFinite(axial.r)) {
      return;
    }
    if (this.tool === 'select' && this._beginDistrictRoomInteraction(axial, event)) {
      return;
    }
    this._handleHexInteraction(axial.q, axial.r);
  }

  _handleHexInteraction(q, r) {
    switch (this.tool) {
      case 'select':
        this._selectHexAt(q, r);
        break;
      case 'add_hex':
        this._sendCommand('add_hex', { hex: { q, r, terrain_type: 'stone_floor', elevation_ft: 0, lighting: 'bright_light' } });
        break;
      case 'remove_hex':
        this._sendCommand('remove_hex', { hex: { q, r } });
        break;
      case 'terrain': {
        const terrainType = this._dom.terrainValue?.value || 'stone_floor';
        this._sendCommand('set_hex_terrain', { hex: { q, r }, terrain_type: terrainType });
        break;
      }
      case 'elevation': {
        const elevation = Number(this._dom.elevationValue?.value || 0);
        this._sendCommand('set_hex_elevation', { hex: { q, r }, elevation_ft: elevation });
        break;
      }
      case 'place':
        this._placeSelectedDefinitionAt(q, r);
        break;
      case 'entry_port':
        this._addPortAt('entry', q, r);
        break;
      case 'exit_port':
        this._addPortAt('exit', q, r);
        break;
      default:
        break;
    }
  }

  _placeSelectedDefinitionAt(q, r) {
    const definition = this._selectedCatalogDefinition;
    if (!definition) {
      this._setStatus('Select a catalog object before placing.', 'error');
      return;
    }
    const blocker = this._findSolidPlacementAt(q, r);
    if (this._isSolidFamily(definition.family) && blocker) {
      this._showPlacementCollision(q, r, blocker, 'Cannot place object');
      return;
    }
    this._sendCommand('place_object', {
      instance_id: uuidv4(),
      definition_ref: {
        family: definition.family,
        definition_id: definition.definition_id,
        version: definition.definition_version,
      },
      anchor_hex: { q, r },
      facing: 0,
      elevation_ft: 0,
      overrides: {},
    });
  }

  _findRoomHex(q, r) {
    const hexes = Array.isArray(this.draft?.room?.hexes) ? this.draft.room.hexes : [];
    return hexes.find((hex) => Number(hex.q) === Number(q) && Number(hex.r) === Number(r)) || null;
  }

  _findPlacement(instanceId) {
    const placements = Array.isArray(this.draft?.room?.placements) ? this.draft.room.placements : [];
    return placements.find((placement) => placement.instance_id === instanceId) || null;
  }

  _isSolidFamily(family) {
    return SOLID_FAMILIES.includes(String(family || ''));
  }

  _hexVisualPosition(q, r, size = this.hexCanvas?.config?.hexSize) {
    return this.hexCanvas?.hexVisualPosition(Number(q), Number(r), size)
      || { x: 0, y: 0 };
  }

  _placementPreview(placement, anchor, ignoredInstanceId = null) {
    const footprint = Array.isArray(placement.footprint) && placement.footprint.length
      ? placement.footprint : [{ q: 0, r: 0 }];
    const hexes = footprint.map((offset) => transform.toLevel(offset, {
      origin: anchor,
      rotation_steps: Number(placement.facing || 0),
    }));
    const protectedHexes = new Set();
    if (footprint.length > 1) {
      [...(this.draft?.room?.entry_ports || []), ...(this.draft?.room?.exit_ports || [])].forEach((port) => {
        protectedHexes.add(`${port.hex.q}:${port.hex.r}`);
        const outside = transform.neighbor(port.hex, Number(port.edge));
        protectedHexes.add(`${outside.q}:${outside.r}`);
      });
    }
    const valid = hexes.every((hex) => {
      const roomHex = this._findRoomHex(hex.q, hex.r);
      return roomHex
        && !(footprint.length > 1 && (['void', 'wall'].includes(roomHex.terrain_type) || protectedHexes.has(`${hex.q}:${hex.r}`)))
        && !(this._isSolidFamily(placement.definition_ref?.family) && this._findSolidPlacementAt(hex.q, hex.r, ignoredInstanceId));
    });
    return { hexes, valid };
  }

  _findSolidPlacementAt(q, r, ignoredInstanceId = null) {
    const placements = Array.isArray(this.draft?.room?.placements) ? this.draft.room.placements : [];
    return placements.find((placement) => {
      if (ignoredInstanceId && placement.instance_id === ignoredInstanceId) {
        return false;
      }
      return this._isSolidFamily(placement.definition_ref?.family)
        && (placement.footprint || []).some((offset) => {
          const hex = transform.toLevel(offset, {
            origin: placement.anchor_hex,
            rotation_steps: Number(placement.facing || 0),
          });
          return hex.q === Number(q) && hex.r === Number(r);
        });
    }) || null;
  }

  _describePlacement(placement) {
    return [
      placement.definition_ref?.family || 'placement',
      placement.definition_ref?.definition_id || placement.instance_id || 'unknown',
    ].filter(Boolean).join(':');
  }

  _showPlacementCollision(q, r, blocker, prefix = 'Placement collision') {
    const message = `${prefix}: hex (${q}, ${r}) already contains ${this._describePlacement(blocker)}.`;
    this._setStatus(message, 'error');
    console.warn('[RoomEditor] placement collision preflight', {
      q,
      r,
      blocker,
      selectedCatalogDefinition: this._selectedCatalogDefinition,
      selectedPlacement: this.selection?.type === 'placement' ? this._findPlacement(this.selection.instanceId) : null,
    });
  }

  _findPort(family, portId) {
    const bucket = family === 'entry' ? 'entry_ports' : 'exit_ports';
    const ports = Array.isArray(this.draft?.room?.[bucket]) ? this.draft.room[bucket] : [];
    return ports.find((port) => port.port_id === portId) || null;
  }

  _selectHexAt(q, r) {
    const hex = this._findRoomHex(q, r);
    if (!hex) {
      this.selection = null;
      this.hexCanvas?.clearMovementBandOverlay();
      this._setStatus(`No hex at (${q}, ${r}).`, 'info');
      this._renderInspector();
      return;
    }
    this.selection = { type: 'hex', q, r };
    this.hexCanvas?.renderMovementBandOverlay({ step: [{ q, r }] });
    this._renderInspector();
  }

  _selectPlacement(instanceId) {
    if (!this._findPlacement(instanceId)) {
      return;
    }
    this.selection = { type: 'placement', instanceId };
    this.hexCanvas?.clearMovementBandOverlay();
    this._renderInspector();
    this._renderPlacements();
  }

  _selectPort(family, portId) {
    if (!this._findPort(family, portId)) {
      return;
    }
    this.selection = { type: 'port', family, portId };
    this.hexCanvas?.clearMovementBandOverlay();
    this._renderInspector();
    this._renderPlacements();
  }

  _selectRoom() {
    this.selection = { type: 'room' };
    this.hexCanvas?.clearMovementBandOverlay();
    this._renderInspector();
  }

  _renderPlacements() {
    const objectContainer = this.hexCanvas?.objectContainer;
    if (!objectContainer) {
      return;
    }
    objectContainer.sortableChildren = true;
    objectContainer.removeChildren();
    // A redraw replaces every token and marker; a drag in progress is handed
    // the replacement at the end, so what is dragged is what is on screen.
    this._tokens = new Map();
    this._portMarkers = new Map();
    // The hover card follows the token still hovered.
    const hovered = this._hoverKey;
    this._hideObjectHover();
    if (!window.PIXI || !this.draft?.room) {
      return;
    }
    const hexSize = this.hexCanvas.config.hexSize;
    const placements = Array.isArray(this.draft.room.placements) ? this.draft.room.placements : [];
    const selectedId = this.selection?.type === 'placement' ? this.selection.instanceId : null;

    placements.forEach((placement) => {
      const family = String(placement?.definition_ref?.family || '');
      const definitionId = String(placement?.definition_ref?.definition_id || '');
      const color = FAMILY_COLORS[family] ?? 0x94a3b8;
      const pos = this._hexVisualPosition(
        Number(placement.anchor_hex?.q),
        Number(placement.anchor_hex?.r),
        hexSize,
      );
      const isSelected = placement.instance_id === selectedId;

      const token = new PIXI.Container();
      token.x = pos.x;
      token.y = pos.y;
      token.zIndex = pos.y;
      token.eventMode = 'static';
      token.cursor = 'pointer';

      const footprint = Array.isArray(placement.footprint) ? placement.footprint : [];
      const texture = footprint.length > 1 ? null : this._ensureSpriteTexture(family, definitionId);
      if (footprint.length > 1) {
        const body = new PIXI.Graphics();
        body.beginFill(color, 0.8);
        body.lineStyle(isSelected ? 2 : 1, isSelected ? 0xffffff : 0x0f172a, 0.9);
        footprint.forEach((offset) => {
          const hex = transform.toLevel(offset, {
            origin: placement.anchor_hex,
            rotation_steps: Number(placement.facing || 0),
          });
          const point = this._hexVisualPosition(hex.q, hex.r, hexSize);
          body.drawPolygon(this.hexCanvas.hexPolygonPoints(point.x - pos.x, point.y - pos.y, hexSize * 0.96));
        });
        body.endFill();
        token.addChild(body);
      } else if (texture) {
        // Real canonical-library art: sized to fill most of a hex, plus a
        // thin selection ring so it stays visually consistent with the
        // placeholder token style rather than looking unselectable.
        const maxDim = hexSize * 1.5;
        const sourceDim = Math.max(texture.width, texture.height, 1);
        const sprite = new PIXI.Sprite(texture);
        sprite.anchor.set(0.5);
        sprite.scale.set(maxDim / sourceDim);
        token.addChild(sprite);

        if (isSelected) {
          const ring = new PIXI.Graphics();
          ring.lineStyle(3, 0xffffff, 1);
          ring.drawCircle(0, 0, hexSize * 0.42);
          token.addChild(ring);
        }
        // Artwork does not show which way the object faces; a pip does.
        const pipAngle = (Math.PI / 3) * Number(placement.facing || 0) - Math.PI / 2;
        const pip = new PIXI.Graphics();
        pip.beginFill(0xf8fafc, 0.95);
        pip.lineStyle(1, 0x0f172a, 1);
        pip.drawPolygon([
          Math.cos(pipAngle) * hexSize * 0.62, Math.sin(pipAngle) * hexSize * 0.62,
          Math.cos(pipAngle + 0.35) * hexSize * 0.44, Math.sin(pipAngle + 0.35) * hexSize * 0.44,
          Math.cos(pipAngle - 0.35) * hexSize * 0.44, Math.sin(pipAngle - 0.35) * hexSize * 0.44,
        ]);
        pip.endFill();
        token.addChild(pip);
      } else {
        const body = new PIXI.Graphics();
        body.beginFill(color, 0.9);
        body.lineStyle(isSelected ? 3 : 1.5, isSelected ? 0xffffff : 0x0f172a, 1);
        body.drawCircle(0, 0, hexSize * 0.32);
        body.endFill();
        token.addChild(body);

        const facing = Number(placement.facing || 0);
        const angle = (Math.PI / 3) * facing - Math.PI / 2;
        const arrow = new PIXI.Graphics();
        arrow.beginFill(0x0f172a, 0.9);
        arrow.drawPolygon([
          Math.cos(angle) * hexSize * 0.32, Math.sin(angle) * hexSize * 0.32,
          Math.cos(angle + 2.5) * hexSize * 0.14, Math.sin(angle + 2.5) * hexSize * 0.14,
          Math.cos(angle - 2.5) * hexSize * 0.14, Math.sin(angle - 2.5) * hexSize * 0.14,
        ]);
        arrow.endFill();
        token.addChild(arrow);

        const label = new PIXI.Text(family.slice(0, 1).toUpperCase() || '?', {
          fontFamily: 'Arial',
          fontSize: Math.max(10, hexSize * 0.28),
          fill: 0xf8fafc,
          fontWeight: 'bold',
        });
        label.anchor.set(0.5);
        token.addChild(label);
      }

      token.on('pointerover', () => this._showPlacementHover(placement, token));
      token.on('pointerout', () => this._hideObjectHover());
      token.on('pointerdown', (event) => {
        event.stopPropagation();
        this._selectPlacement(placement.instance_id);
        // Selecting redrew the tokens; drag the one now on screen.
        this._beginPlacementDrag(placement, this._tokens.get(placement.instance_id), event);
      });
      this._tokens.set(placement.instance_id, token);
      if (hovered === `placement:${placement.instance_id}`) {
        this._showPlacementHover(placement, token);
      }

      objectContainer.addChild(token);
    });

    [
      ['entry', this.draft.room.entry_ports || [], 0x38bdf8],
      ['exit', this.draft.room.exit_ports || [], 0x2563eb],
    ].forEach(([family, ports, color]) => {
      ports.forEach((port) => {
        const position = this._hexVisualPosition(Number(port.hex?.q), Number(port.hex?.r), hexSize);
        const angle = (Math.PI / 3) * Number(port.edge || 0) + Math.PI / 6;
        const marker = new PIXI.Container();
        marker.x = position.x + Math.cos(angle) * hexSize * 0.68;
        marker.y = position.y + Math.sin(angle) * hexSize * 0.68;
        marker.zIndex = marker.y;
        marker.eventMode = 'static';
        marker.cursor = 'pointer';

        const body = new PIXI.Graphics();
        const selected = this.selection?.type === 'port'
          && this.selection.family === family
          && this.selection.portId === port.port_id;
        body.beginFill(color, 0.95);
        body.lineStyle(selected ? 3 : 1.5, selected ? 0xffffff : 0x0f172a, 1);
        if (family === 'entry') {
          body.drawPolygon([0, -9, 9, 8, -9, 8]);
        } else {
          body.drawRect(-7, -7, 14, 14);
        }
        body.endFill();
        marker.addChild(body);
        marker.on('pointerover', () => this._showPortHover(port, family, marker));
        marker.on('pointerout', () => this._hideObjectHover());
        marker.on('pointerdown', (event) => {
          event.stopPropagation();
          this._selectPort(family, port.port_id);
          this._beginPortDrag(port, family, this._portMarkers.get(`${family}:${port.port_id}`), event);
        });
        this._portMarkers.set(`${family}:${port.port_id}`, marker);
        if (hovered === `port:${family}:${port.port_id}`) {
          this._showPortHover(port, family, marker);
        }
        objectContainer.addChild(marker);
      });
    });
    objectContainer.sortChildren?.();

    const drag = this._dragState;
    const dragged = drag?.kind === 'placement'
      ? this._tokens.get(drag.instanceId)
      : (drag?.kind === 'port' ? this._portMarkers.get(`${drag.family}:${drag.portId}`) : null);
    if (dragged) {
      const previous = drag.kind === 'placement' ? drag.token : drag.marker;
      if (previous && previous !== dragged && drag.moved) {
        dragged.x = previous.x;
        dragged.y = previous.y;
      }
      dragged.alpha = 0.6;
      dragged.cursor = 'grabbing';
      if (drag.kind === 'placement') {
        drag.token = dragged;
      } else {
        drag.marker = dragged;
      }
    }
  }

  // ---------------------------------------------------------------------------
  // Hover card: what the object under the pointer is
  // ---------------------------------------------------------------------------

  /**
   * Shows the card beside a token or port marker. Never shown mid-drag.
   *
   * @param {string} key  Identity of the hovered object, kept across redraws.
   * @param {object} target  The PIXI display object to anchor to.
   * @param {string} title
   * @param {string[]} lines  Empty lines are dropped.
   */
  _showObjectHover(key, target, title, lines) {
    if (this._dragState || !this._dom.canvasContainer || typeof target?.getGlobalPosition !== 'function') {
      return;
    }
    this._hoverKey = key;
    if (!this._hoverCard) {
      this._hoverCard = document.createElement('div');
      this._hoverCard.className = 'room-editor__hover-card';
      this._hoverCard.setAttribute('role', 'tooltip');
      this._dom.canvasContainer.appendChild(this._hoverCard);
    }
    const card = this._hoverCard;
    const heading = document.createElement('strong');
    heading.textContent = title;
    card.replaceChildren(heading, ...lines.filter(Boolean).map((line) => {
      const row = document.createElement('span');
      row.textContent = line;
      return row;
    }));
    const point = target.getGlobalPosition();
    const offset = this.hexCanvas.config.hexSize * 0.5 * (this.hexCanvas.hexContainer?.scale?.x || 1);
    // Flip to the left of the object when it sits in the right half of the map.
    const flip = point.x > this._dom.canvasContainer.clientWidth / 2;
    card.style.left = flip ? '' : `${point.x + offset}px`;
    card.style.right = flip ? `${this._dom.canvasContainer.clientWidth - point.x + offset}px` : '';
    card.style.top = `${Math.max(4, point.y - offset)}px`;
    card.hidden = false;
  }

  _hideObjectHover() {
    this._hoverKey = null;
    if (this._hoverCard) {
      this._hoverCard.hidden = true;
    }
  }

  _showPlacementHover(placement, token) {
    const family = String(placement.definition_ref?.family || '');
    const definitionId = String(placement.definition_ref?.definition_id || '');
    const key = `placement:${placement.instance_id}`;
    const cacheKey = `${family}:${definitionId}`;
    const entry = this._catalogEntryCache.get(cacheKey) || null;
    const description = String(entry?.description || '').trim();
    const overrides = placement.overrides && typeof placement.overrides === 'object' ? placement.overrides : {};
    this._showObjectHover(key, token, entry?.label || definitionId || 'Unknown object', [
      [family ? family[0].toUpperCase() + family.slice(1) : 'Object', entry?.category && entry.category !== family ? entry.category : '']
        .filter(Boolean).join(' · '),
      description.length > 160 ? `${description.slice(0, 157)}…` : description,
      Array.isArray(entry?.tags) && entry.tags.length ? `Tags: ${entry.tags.slice(0, 6).join(', ')}` : '',
      `Hex (${placement.anchor_hex?.q}, ${placement.anchor_hex?.r}) · facing ${FACING_NAMES[Number(placement.facing || 0)] || '?'} · elevation ${Number(placement.elevation_ft || 0)} ft`,
      overrides.hidden ? 'Hidden from players until found' : '',
      `Library id: ${definitionId}${placement.definition_ref?.version ? ` v${placement.definition_ref.version}` : ''}`,
      this.selection?.type === 'placement' && this.selection.instanceId === placement.instance_id
        ? 'Selected: [ and ] turn it, drag to move'
        : 'Click to select, drag to move',
    ]);
    if (!this._catalogEntryCache.has(cacheKey)) {
      // The name and description arrive from the library; refresh if still hovered.
      this._fetchCatalogEntry(family, definitionId).then(() => {
        // Only once the lookup has an answer, or this would ask forever.
        if (this._hoverKey === key && this._catalogEntryCache.has(cacheKey)) {
          this._showPlacementHover(placement, token);
        }
      });
    }
  }

  _showPortHover(port, family, marker) {
    const selected = this.selection?.type === 'port' && this.selection.family === family && this.selection.portId === port.port_id;
    this._showObjectHover(`port:${family}:${port.port_id}`, marker, `${family === 'entry' ? 'Entry port' : 'Exit port'} "${port.port_id}"`, [
      family === 'entry' ? 'A way into this room' : 'A way out of this room',
      `Hex (${port.hex?.q}, ${port.hex?.r}) · edge ${Number(port.edge || 0)}`,
      port.kind ? `Kind: ${String(port.kind).replace(/_/g, ' ')}` : '',
      port.is_default ? 'Default entry for this room' : '',
      String(port.description || '').trim(),
      selected ? 'Selected: details are in Author Tools › Inspector' : 'Click to select, drag to move',
    ]);
  }

  // ---------------------------------------------------------------------------
  // Placement / port drag-to-move
  //
  // Dragging never mutates `draft.room` directly — the token/marker is
  // repositioned purely as a visual preview while the pointer is down, driven
  // by globalToWorldPoint()/globalToAxial() so it tracks correctly under pan/
  // zoom. On drop, a single authoritative command is sent (move_object for
  // placements, update_entry_port/update_exit_port for ports — same command
  // + validation path as the inspector's manual fields), and
  // _renderPlacements() is re-run afterwards so the token always ends up
  // exactly where the confirmed server state says it is - on success that's
  // the new hex, on failure it snaps back to the original hex.
  //
  // A drag is started unconditionally on the token/marker's own pointerdown
  // (which always stopPropagation()s before the stage's tool-driven click
  // handler ever sees the event) — it does not depend on which tool is
  // currently active. Requiring `tool === 'select'` here previously meant
  // that after any catalog interaction left the active tool on 'place' (its
  // normal post-selection/drop state), dragging an already-placed object or
  // port silently did nothing, since the drag state was never created.
  // ---------------------------------------------------------------------------

  _beginPlacementDrag(placement, token, event) {
    if (!this.hexCanvas) {
      return;
    }
    const global = event?.data?.global;
    if (!global) {
      return;
    }
    const grabbedHex = this.hexCanvas.globalToAxial(global.x, global.y);
    const grabbedPoint = this.hexCanvas.globalToWorldPoint(global.x, global.y);
    if (!grabbedHex || !grabbedPoint) {
      return;
    }
    this._dragState = {
      kind: 'placement',
      instanceId: String(placement.instance_id),
      family: String(placement.definition_ref?.family || ''),
      token,
      originQ: Number(placement.anchor_hex?.q),
      originR: Number(placement.anchor_hex?.r),
      currentQ: Number(placement.anchor_hex?.q),
      currentR: Number(placement.anchor_hex?.r),
      grabQ: grabbedHex.q - Number(placement.anchor_hex.q),
      grabR: grabbedHex.r - Number(placement.anchor_hex.r),
      grabX: grabbedPoint.x - token.x,
      grabY: grabbedPoint.y - token.y,
      moved: false,
      startX: global.x,
      startY: global.y,
    };
    token.alpha = 0.6;
    token.cursor = 'grabbing';
    this.hexCanvas.setPanEnabled(false);
  }

  _beginPortDrag(port, family, marker, event) {
    if (!this.hexCanvas) {
      return;
    }
    const global = event?.data?.global;
    if (!global) {
      return;
    }
    const grabbedHex = this.hexCanvas.globalToAxial(global.x, global.y);
    if (!grabbedHex) {
      return;
    }
    this._dragState = {
      kind: 'port',
      portId: String(port.port_id),
      family,
      marker,
      edge: Number(port.edge || 0),
      originQ: Number(port.hex?.q),
      originR: Number(port.hex?.r),
      currentQ: Number(port.hex?.q),
      currentR: Number(port.hex?.r),
      grabQ: grabbedHex.q - Number(port.hex?.q),
      grabR: grabbedHex.r - Number(port.hex?.r),
      moved: false,
      startX: global.x,
      startY: global.y,
    };
    marker.alpha = 0.6;
    marker.cursor = 'grabbing';
    this.hexCanvas.setPanEnabled(false);
  }

  _handleStageDragMove(event) {
    // Track the hex under the pointer on every canvas pointermove (not just
    // during an active drag) so Ctrl+V has a natural "paste here" target.
    const global = event?.data?.global;
    if (global && this.hexCanvas) {
      this._lastHoverAxial = this.hexCanvas.globalToAxial(global.x, global.y);
    }
    if (this._dragState?.kind === 'district_room') {
      this._handleDistrictRoomDragMove(event);
    }
    else if (this._dragState?.kind === 'port') {
      this._handlePortDragMove(event);
    }
    else if (this._dragState) {
      this._handlePlacementDragMove(event);
    }
  }

  _handleStageDragEnd(event) {
    if (this._dragState?.kind === 'district_room') {
      this._handleDistrictRoomDragEnd(event);
    }
    else if (this._dragState?.kind === 'port') {
      this._handlePortDragEnd(event);
    }
    else if (this._dragState) {
      this._handlePlacementDragEnd(event);
    }
  }

  _cancelStageDrag() {
    if (this._dragState?.kind === 'district_room') {
      this._cancelDistrictRoomDrag();
    }
    else if (this._dragState?.kind === 'port') {
      this._cancelPortDrag();
    }
    else if (this._dragState) {
      this._cancelPlacementDrag();
    }
  }

  _handlePlacementDragMove(event) {
    const dragState = this._dragState;
    if (!dragState || !this.hexCanvas) {
      return;
    }
    const global = event?.data?.global;
    if (!global) {
      return;
    }
    const worldPoint = this.hexCanvas.globalToWorldPoint(global.x, global.y);
    if (worldPoint) {
      dragState.token.x = worldPoint.x - dragState.grabX;
      dragState.token.y = worldPoint.y - dragState.grabY;
      dragState.token.zIndex = dragState.token.y;
      dragState.token.parent?.sortChildren?.();
    }
    const axial = this.hexCanvas.globalToAxial(global.x, global.y);
    if (!axial) {
      return;
    }
    dragState.moved = true;
    this._hideObjectHover();
    dragState.currentQ = axial.q - dragState.grabQ;
    dragState.currentR = axial.r - dragState.grabR;
    const placement = this._findPlacement(dragState.instanceId);
    const { hexes, valid } = this._placementPreview(placement, { q: dragState.currentQ, r: dragState.currentR }, dragState.instanceId);
    this.hexCanvas.renderMovementBandOverlay(
      valid ? { step: hexes } : { stride3: hexes },
    );
  }

  _handlePortDragMove(event) {
    const dragState = this._dragState;
    if (!dragState || !this.hexCanvas) {
      return;
    }
    const global = event?.data?.global;
    if (!global) {
      return;
    }
    const hexSize = this.hexCanvas.config.hexSize;
    const angle = (Math.PI / 3) * dragState.edge + Math.PI / 6;
    const worldPoint = this.hexCanvas.globalToWorldPoint(global.x, global.y);
    if (worldPoint) {
      // Keep the marker offset from the hex center along its (unchanged)
      // edge angle, matching how _renderPlacements() positions it, so the
      // marker doesn't visually jump to the raw cursor/hex-center position
      // while dragging.
      dragState.marker.x = worldPoint.x + Math.cos(angle) * hexSize * 0.68;
      dragState.marker.y = worldPoint.y + Math.sin(angle) * hexSize * 0.68;
      dragState.marker.zIndex = dragState.marker.y;
      dragState.marker.parent?.sortChildren?.();
    }
    const axial = this.hexCanvas.globalToAxial(global.x, global.y);
    if (!axial) {
      return;
    }
    dragState.moved = true;
    this._hideObjectHover();
    dragState.currentQ = axial.q - dragState.grabQ;
    dragState.currentR = axial.r - dragState.grabR;
    const valid = Boolean(this._findRoomHex(dragState.currentQ, dragState.currentR));
    this.hexCanvas.renderMovementBandOverlay(
      valid
        ? { step: [{ q: dragState.currentQ, r: dragState.currentR }] }
        : { stride3: [{ q: dragState.currentQ, r: dragState.currentR }] },
    );
  }

  _handlePlacementDragEnd(event) {
    const dragState = this._dragState;
    if (!dragState) {
      return;
    }
    this._dragState = null;
    this.hexCanvas?.setPanEnabled(this.tool === 'select');
    this.hexCanvas?.clearMovementBandOverlay();

    const global = event?.data?.global;
    // A press and release in place is a click, whatever the page did under
    // the pointer in between: it selects and never moves.
    const clicked = global && Math.hypot(global.x - dragState.startX, global.y - dragState.startY) < 6;
    if (global && this.hexCanvas && !clicked) {
      const axial = this.hexCanvas.globalToAxial(global.x, global.y);
      if (axial) {
        dragState.currentQ = axial.q - dragState.grabQ;
        dragState.currentR = axial.r - dragState.grabR;
        dragState.moved = true;
      }
    }
    if (clicked) {
      dragState.moved = false;
    }

    if (!dragState.moved || (dragState.currentQ === dragState.originQ && dragState.currentR === dragState.originR)) {
      this._renderPlacements();
      return;
    }
    this._movePlacementTo(dragState.instanceId, dragState.family, dragState.currentQ, dragState.currentR);
  }

  _handlePortDragEnd(event) {
    const dragState = this._dragState;
    if (!dragState) {
      return;
    }
    this._dragState = null;
    this.hexCanvas?.setPanEnabled(this.tool === 'select');
    this.hexCanvas?.clearMovementBandOverlay();

    const global = event?.data?.global;
    // A press and release in place is a click, whatever the page did under
    // the pointer in between: it selects and never moves.
    const clicked = global && Math.hypot(global.x - dragState.startX, global.y - dragState.startY) < 6;
    if (global && this.hexCanvas && !clicked) {
      const axial = this.hexCanvas.globalToAxial(global.x, global.y);
      if (axial) {
        dragState.currentQ = axial.q - dragState.grabQ;
        dragState.currentR = axial.r - dragState.grabR;
        dragState.moved = true;
      }
    }
    if (clicked) {
      dragState.moved = false;
    }

    if (!dragState.moved || (dragState.currentQ === dragState.originQ && dragState.currentR === dragState.originR)) {
      this._renderPlacements();
      return;
    }
    this._movePortTo(dragState.family, dragState.portId, dragState.currentQ, dragState.currentR);
  }

  _cancelPlacementDrag() {
    if (!this._dragState) {
      return;
    }
    this._dragState = null;
    this.hexCanvas?.setPanEnabled(this.tool === 'select');
    this.hexCanvas?.clearMovementBandOverlay();
    this._renderPlacements();
  }

  _cancelPortDrag() {
    if (!this._dragState) {
      return;
    }
    this._dragState = null;
    this.hexCanvas?.setPanEnabled(this.tool === 'select');
    this.hexCanvas?.clearMovementBandOverlay();
    this._renderPlacements();
  }

  async _movePortTo(family, portId, q, r) {
    if (!this._findRoomHex(q, r)) {
      this._setStatus(`Cannot move port outside the room at (${q}, ${r}).`, 'error');
      this._renderPlacements();
      return;
    }
    const commandType = family === 'entry' ? 'update_entry_port' : 'update_exit_port';
    await this._sendCommand(commandType, { port_id: portId, changes: { hex: { q, r } } });
    this._renderPlacements();
  }

  async _movePlacementTo(instanceId, family, q, r) {
    if (!this._findRoomHex(q, r)) {
      this._setStatus(`Cannot move placement outside the room at (${q}, ${r}).`, 'error');
      this._renderPlacements();
      return;
    }
    const blocker = this._isSolidFamily(family) ? this._findSolidPlacementAt(q, r, instanceId) : null;
    if (blocker) {
      this._showPlacementCollision(q, r, blocker, 'Cannot move placement');
      this._renderPlacements();
      return;
    }
    await this._sendCommand('move_object', { instance_id: instanceId, anchor_hex: { q, r } });
    this._renderPlacements();
  }

  _addPortAt(family, q, r) {
    if (!this._findRoomHex(q, r)) {
      this._setStatus(`Cannot add a port outside the room at (${q}, ${r}).`, 'error');
      return;
    }
    const existing = family === 'entry' ? this.draft.room.entry_ports : this.draft.room.exit_ports;
    let suffix = existing.length + 1;
    let portId = `${family}-${suffix}`;
    while (existing.some((port) => port.port_id === portId)) {
      suffix += 1;
      portId = `${family}-${suffix}`;
    }
    const port = family === 'entry'
      ? {
        port_id: portId,
        hex: { q, r },
        edge: 0,
        label: `Entry ${suffix}`,
        arrival_facing: 3,
        is_default: false,
        tags: [],
      }
      : {
        port_id: portId,
        hex: { q, r },
        edge: 0,
        label: `Exit ${suffix}`,
        kind: 'door',
        direction: 'bidirectional',
        default_state: 'closed',
        destination_hint: null,
        linked_placement_id: null,
        requirements: [],
        tags: [],
      };
    this._sendCommand(`add_${family}_port`, { port });
  }

  // ---------------------------------------------------------------------------
  // Tools
  // ---------------------------------------------------------------------------

  _setTool(tool) {
    if (!TOOLS.includes(tool)) {
      return;
    }
    this.tool = tool;
    this.hexCanvas?.setPanEnabled(tool === 'select');
    this._dom.toolbar?.querySelectorAll('[data-room-editor-tool]').forEach((btn) => {
      const active = btn.getAttribute('data-room-editor-tool') === tool;
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      btn.classList.toggle('room-editor__tool--active', active);
    });
    if (this._dom.terrainValue) {
      this._dom.terrainValue.hidden = tool !== 'terrain';
    }
    if (this._dom.elevationValue) {
      this._dom.elevationValue.hidden = tool !== 'elevation';
    }
  }

  // ---------------------------------------------------------------------------
  // Room lifecycle
  // ---------------------------------------------------------------------------

  async createNewRoom() {
    this._setLoadState('Creating room draft…', 'loading');
    const loaded = await this._runExclusive(async () => {
      const result = await this._postJson(this.urls.create, { room_id: null });
      this._setDraft(result.data, 'Started a new untitled room.');
      return result.data;
    });
    this._setLoadState(loaded ? 'Room ready.' : 'Room creation failed.', loaded ? 'ready' : 'error');
  }

  async loadRoom(roomId) {
    this._setLoadState(`Loading room ${roomId}…`, 'loading');
    const loaded = await this._runExclusive(async () => {
      const openUrl = String(this.urls.open || '').replace('{room_id}', encodeURIComponent(roomId));
      const result = await this._getJson(openUrl);
      this._setDraft(result.data, result.data.read_only
        ? `Opened published room "${roomId}" read-only. Edit a field to start a draft.`
        : `Loaded draft for "${roomId}".`);
      if (this._dom.roomSelect) {
        this._dom.roomSelect.value = roomId;
      }

      return result.data;
    });
    const districtPending = Boolean(loaded && this._hasDistrictContext(loaded));
    this._setLoadState(
      loaded
        ? (districtPending ? 'Loading district room placements…' : 'Room ready.')
        : 'Room load failed.',
      loaded ? (districtPending ? 'loading' : 'ready') : 'error',
    );
  }

  async loadHistorySelection() {
    const selected = String(this._dom.historySelect?.value || '');
    const separator = selected.indexOf(':');
    if (separator < 1) {
      const roomId = String(this.draft?.room_id || this.draft?.room?.room_id || '');
      if (roomId) {
        await this.loadRoom(roomId);
      }
      return;
    }
    const kind = selected.slice(0, separator);
    const id = selected.slice(separator + 1);
    await this._runExclusive(async () => {
      if (kind === 'draft') {
        const result = await this._getJson(this._urlFor('draft', id));
        this._setDraft(result.data, `Loaded draft revision ${result.data.revision}.`);
        return;
      }
      const roomId = String(this.draft?.room_id || this.draft?.room?.room_id || '');
      const url = new URL(
        String(this.urls.open || '').replace('{room_id}', encodeURIComponent(roomId)),
        window.location.origin,
      );
      url.searchParams.set('version_id', id);
      const result = await this._getJson(url.toString());
      this._setDraft(result.data, `Opened published room version read-only.`);
    });
  }

  _setLoadState(text, state = 'loading') {
    const container = this.container?.querySelector('[data-room-editor-load-state]');
    const label = this.container?.querySelector('[data-room-editor-load-label]');
    if (label) label.textContent = text;
    if (container) container.dataset.loadState = state;
  }

  async save() {
    if (!this.draft) {
      this._setStatus('Nothing to save yet.', 'error');
      return;
    }
    if (!this.draft.draft_id) {
      this._setStatus('This published room has no draft to save. Edit a field to start one.', 'info');
      return;
    }
    await this._runExclusive(async () => {
      const url = this._urlFor('draft', this.draft.draft_id);
      const result = await this._getJson(url);
      const server = result.data;
      if (server.payload_hash === this.draft.payload_hash && server.revision === this.draft.revision) {
        this._setStatus(`All changes saved (revision ${this.draft.revision}).`, 'success');
      } else {
        this._setDraft(server, 'Synced local view with the server draft.');
      }
    });
  }

  async validate(profile = 'editing') {
    if (!this.draft) {
      this._setStatus('Load or create a room before validating.', 'error');
      return;
    }
    if (!this.draft.draft_id && this.draft.validation) {
      this._renderValidation(this.draft.validation);
      this._setStatus(
        this.draft.validation.is_valid ? 'Published room is valid.' : `Validation found ${this.draft.validation.counts.error} error(s).`,
        this.draft.validation.is_valid ? 'success' : 'error',
      );
      return;
    }
    await this._runExclusive(async () => {
      const url = this._urlFor('validate', this.draft.draft_id);
      const result = await this._postJson(url, { profile });
      this._renderValidation(result.data);
      this._setStatus(
        result.data.is_valid ? `Validation passed (${profile}).` : `Validation found ${result.data.counts.error} error(s).`,
        result.data.is_valid ? 'success' : 'error',
      );
    });
  }

  async publish() {
    if (!this.draft) {
      this._setStatus('Load or create a room before publishing.', 'error');
      return;
    }
    if (!this.draft.draft_id) {
      this._setStatus('Edit the published room first to create a draft, then publish that draft.', 'info');
      return;
    }
    const version = String(this._dom.publishVersion?.value || '').trim();
    if (!/^\d+\.\d+\.\d+$/.test(version)) {
      this._setStatus('Enter a semantic version (e.g. 1.0.0) before publishing.', 'error');
      return;
    }
    const note = String(this._dom.publishNote?.value || '');
    await this._runExclusive(async () => {
      const url = this._urlFor('publish', this.draft.draft_id);
      const result = await this._postJson(url, {
        expected_revision: this.draft.revision,
        version,
        publication_note: note,
        expected_base_version_id: this.draft.base_version_id,
      });
      const refreshed = Number(result.data.publication_preparation?.changes?.length || 0);
      this._setStatus(
        `Published ${result.data.room_id} as version ${result.data.version}.${refreshed ? ` Refreshed ${refreshed} canonical object pin${refreshed === 1 ? '' : 's'} to current versions.` : ''}`,
        'success',
      );
      this.draft.status = 'published';
      this.draft.published_version_id = result.data.version_id;
      this._renderInspector();
    });
  }

  // ---------------------------------------------------------------------------
  // Commands / undo-redo
  // ---------------------------------------------------------------------------

  async _sendCommand(type, payload) {
    if (!this.draft) {
      this._setStatus('Load or create a room before editing.', 'error');
      return null;
    }
    const commandId = uuidv4();
    return this._runExclusive(async () => {
      await this._ensureMutableDraft();
      const url = this._urlFor('command', this.draft.draft_id);
      const body = {
        command_id: commandId,
        expected_revision: this.draft.revision,
        type,
        payload,
        issued_at: new Date().toISOString(),
      };
      this._logCommandDiagnostics('dispatch', body);
      let result = null;
      try {
        result = await this._postJson(url, body);
      } catch (err) {
        this._logCommandDiagnostics('rejected', body, err);
        throw err;
      }
      this._setDraft(result.data.draft, null);
      this._history = [];
      this._redoStack = [];
      this._setStatus(`Applied ${type} (revision ${this.draft.revision}).`, 'success');
      this._updateHistoryButtons();
      return result.data;
    });
  }

  async _ensureMutableDraft() {
    if (this.draft?.draft_id) {
      return this.draft;
    }
    const roomId = String(this.draft?.room_id || this.draft?.room?.room_id || '');
    if (!roomId) {
      throw new Error('room_id_required');
    }
    const result = await this._postJson(this.urls.create, { room_id: roomId });
    this._setDraft(result.data, 'Started an editable draft from the published room.');
    return result.data;
  }

  async undo() {
    if (!this.draft || this._history.length === 0) {
      this._setStatus('Nothing to undo.', 'info');
      return;
    }
    const forwardCommandId = this._history[this._history.length - 1];
    const undoCommandId = uuidv4();
    await this._runExclusive(async () => {
      const url = this._urlFor('command', this.draft.draft_id);
      const body = {
        command_id: undoCommandId,
        expected_revision: this.draft.revision,
        type: 'undo',
        payload: { target_command_id: forwardCommandId },
        issued_at: new Date().toISOString(),
      };
      const result = await this._postJson(url, body);
      this._history.pop();
      this._redoStack.push({ undoCommandId, forwardCommandId });
      this._setDraft(result.data.draft, 'Undid last change.');
      this._updateHistoryButtons();
    });
  }

  async redo() {
    if (!this.draft || this._redoStack.length === 0) {
      this._setStatus('Nothing to redo.', 'info');
      return;
    }
    const entry = this._redoStack[this._redoStack.length - 1];
    const redoCommandId = uuidv4();
    await this._runExclusive(async () => {
      const url = this._urlFor('command', this.draft.draft_id);
      const body = {
        command_id: redoCommandId,
        expected_revision: this.draft.revision,
        type: 'redo',
        payload: { target_command_id: entry.undoCommandId },
        issued_at: new Date().toISOString(),
      };
      const result = await this._postJson(url, body);
      this._redoStack.pop();
      this._history.push(entry.forwardCommandId);
      this._setDraft(result.data.draft, 'Redid change.');
      this._updateHistoryButtons();
    });
  }

  _updateHistoryButtons() {
    if (this._dom.undoBtn) {
      this._dom.undoBtn.disabled = this._history.length === 0;
    }
    if (this._dom.redoBtn) {
      this._dom.redoBtn.disabled = this._redoStack.length === 0;
    }
  }

  // ---------------------------------------------------------------------------
  // Draft / room state
  // ---------------------------------------------------------------------------

  _setDraft(draft, statusMessage) {
    const previousDraftId = this.draft?.draft_id || null;
    const previousSelection = this.selection;
    this.draft = draft;
    if (draft?.status !== 'active') {
      this._dom.gmTranscript
        ?.querySelectorAll('.editor-gm-agent__message--proposal')
        .forEach((proposal) => proposal.remove());
    }
    this._clearDistrictContext();
    const districtPending = Boolean(draft && this._hasDistrictContext(draft));
    this._setLoadState(
      draft
        ? (districtPending ? 'Loading district room placements…' : 'Room ready.')
        : 'Choose a room to begin.',
      draft ? (districtPending ? 'loading' : 'ready') : 'idle',
    );
    if (previousDraftId !== (draft?.draft_id || null)) {
      this._history = [];
      this._redoStack = [];
      this.selection = null;
      this._clipboard = null;
      this._lastHoverAxial = null;
      this._setGmPlan(null);
      this._updateHistoryButtons();
      const url = new URL(window.location.href);
      if (draft?.draft_id) {
        url.searchParams.set('draft_id', draft.draft_id);
      } else {
        url.searchParams.delete('draft_id');
      }
      window.history.replaceState(null, '', url);
    } else if (previousSelection?.type === 'hex') {
      this.selection = this._findRoomHex(previousSelection.q, previousSelection.r)
        ? previousSelection
        : null;
    } else if (previousSelection?.type === 'placement') {
      this.selection = this._findPlacement(previousSelection.instanceId)
        ? previousSelection
        : null;
    } else if (previousSelection?.type === 'port') {
      this.selection = this._findPort(previousSelection.family, previousSelection.portId)
        ? previousSelection
        : null;
    } else {
      this.selection = previousSelection;
    }
    this.hexCanvas?.clearMovementBandOverlay();
    this._syncRoomMetadataForm();
    this._renderInspector();
    if (draft?.authoring_status) {
      this._renderDraftStatus(draft.authoring_status);
    }
    if (statusMessage) {
      this._setStatus(statusMessage, 'success');
    }
    window.requestAnimationFrame(() => {
      if (this.draft !== draft) {
        return;
      }
      this.bus.emit('room:changed', {
        roomId: draft?.room_id || draft?.room?.room_id || null,
        room: draft?.room || null,
        transition: { id: uuidv4() },
      });
      this.hexCanvas?.resizeToContainer();
      this._fitRoomToView();
      if (this.selection?.type === 'hex') {
        this.hexCanvas?.renderMovementBandOverlay({
          step: [{ q: this.selection.q, r: this.selection.r }],
        });
      }
    });
    window.setTimeout(() => {
      if (this.draft !== draft) {
        return;
      }
      this._refreshPlaceImage();
      this._loadTerrainTextures();
      this._loadRoomHistory(draft?.room_id || draft?.room?.room_id || '');
      this._refreshDistrictContext().catch((error) => {
        this._setLoadState('District room placements failed to load.', 'error');
        this._showError(error, 'District composition could not be loaded');
      });
    }, 0);
    this._refreshGmContext();
  }

  async _loadRoomHistory(roomId) {
    if (!this._dom.historySelect || !roomId || !this.urls.history) {
      return;
    }
    try {
      const url = String(this.urls.history).replace('{room_id}', encodeURIComponent(roomId));
      const result = await this._getJson(url);
      const select = this._dom.historySelect;
      select.replaceChildren(new Option('Current room', ''));
      (result?.data?.items || []).forEach((item) => {
        const option = new Option(String(item.label), `${String(item.kind)}:${String(item.id)}`);
        select.appendChild(option);
      });
    }
    catch (error) {
      this._setStatus(`Room history unavailable: ${error.message}`, 'error');
    }
  }

  _syncRoomMetadataForm() {
    const form = this._dom.metadataForm;
    if (!form) return;
    const room = this.draft?.room || null;
    const fields = Object.fromEntries(Array.from(form.querySelectorAll('[data-room-editor-meta]'))
      .map((control) => [control.dataset.roomEditorMeta, control]));
    const set = (name, value) => {
      const control = fields[name];
      if (!control) return;
      if (control.type === 'checkbox') {
        control.checked = Boolean(value);
      } else {
        control.value = value === null || value === undefined ? '' : String(value);
      }
      control.disabled = !room;
    };
    set('room_id', room?.room_id);
    set('name', room?.name);
    set('description', room?.description);
    set('room_type', room?.room_type);
    set('size_category', room?.size_category);
    set('terrain_type', room?.terrain?.type);
    set('lighting_level', room?.lighting?.level);
    set('ceiling_height_ft', room?.metadata?.ceiling_height_ft);
    set('tags', Array.isArray(room?.metadata?.tags) ? room.metadata.tags.join(', ') : '');
    set('safe_for_rest', room?.gameplay_defaults?.safe_for_rest);
    set('visibility', room?.gameplay_defaults?.visibility);
    set('background_url', room?.metadata?.background?.url);
    set('background_width', room?.metadata?.background?.width);
    set('background_height', room?.metadata?.background?.height);
    set('background_alt', room?.metadata?.background?.alt);
    form.querySelector('button[type="submit"]').disabled = !room || this._busy;
    if (this._dom.metadataElevation) {
      const elevations = (room?.hexes || [])
        .map((hex) => Number(hex.elevation_ft || 0));
      const minimum = elevations.length ? Math.min(...elevations) : 0;
      const maximum = elevations.length ? Math.max(...elevations) : 0;
      this._dom.metadataElevation.textContent = room
        ? `Floor elevation: ${minimum} to ${maximum} ft across ${room.hexes?.length || 0} hexes.`
        : 'Load a room to see floor elevation range.';
    }
  }

  async _saveRoomMetadata() {
    if (!this.draft || !this._dom.metadataForm) return;
    const form = this._dom.metadataForm;
    const value = (name) => String(form.querySelector(`[data-room-editor-meta="${name}"]`)?.value || '').trim();
    const numberOrNull = (name) => {
      const raw = value(name);
      return raw === '' ? null : Number.parseInt(raw, 10);
    };
    const backgroundUrl = value('background_url');
    const background = backgroundUrl
      ? {
          url: backgroundUrl,
          width: numberOrNull('background_width'),
          height: numberOrNull('background_height'),
          alt: value('background_alt'),
        }
      : null;
    await this._sendCommand('set_room_metadata', {
      changes: {
        name: value('name'),
        description: value('description'),
        room_type: value('room_type'),
        size_category: value('size_category'),
        terrain: { type: value('terrain_type') },
        lighting: { level: value('lighting_level') },
        gameplay_defaults: {
          safe_for_rest: Boolean(form.querySelector('[data-room-editor-meta="safe_for_rest"]')?.checked),
          visibility: value('visibility'),
        },
        metadata: {
          ceiling_height_ft: numberOrNull('ceiling_height_ft'),
          tags: value('tags').split(',').map((tag) => tag.trim()).filter(Boolean),
          background,
        },
      },
    });
  }

  async _refreshPlaceImage(generate = false) {
    const image = this._dom.placeImage;
    const placeholder = this._dom.placePlaceholder;
    const status = this._dom.placeStatus;
    const button = this._dom.placeImageBtn;
    if (!this.draft?.draft_id || !this.urls.placeImage) {
      const roomId = String(this.draft?.room_id || this.draft?.room?.room_id || '');
      const objectTemplate = String(this.urls.objectImage || '');
      if (!roomId || !objectTemplate) {
        if (image) image.hidden = true;
        if (placeholder) placeholder.hidden = false;
        return;
      }
      const endpoint = objectTemplate
        .replace('{kind}', 'room')
        .replace('{object_id}', encodeURIComponent(roomId));
      try {
        const response = generate
          ? await fetch(endpoint, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': this.csrfToken,
              },
              body: '{}',
            }).then(async (res) => {
              const data = await res.json();
              if (!res.ok) throw new Error(data?.error?.message || `image_${res.status}`);
              return data;
            })
          : await this._getJson(endpoint);
        const url = String(response?.data?.preview_url || '');
        this._renderPlaceImageVersions(response?.data?.versions || [], url);
        if (image && url) {
          image.src = url;
          this._dom.placeImageTrigger.hidden = false;
          image.hidden = false;
          placeholder.hidden = true;
          status.textContent = 'Current published room image.';
        }
        else {
          if (image) image.hidden = true;
          placeholder.hidden = false;
          status.textContent = 'No room image generated yet.';
        }
      }
      catch (error) {
        status.textContent = `Room image failed: ${error.message}`;
      }
      return;
    }
    button.disabled = generate;
    if (generate) {
      button.textContent = 'Waiting on image provider…';
      status.textContent = 'Generating the room view…';
    }
    try {
      const response = generate
        ? await this._postJson(this._urlFor('placeImage', this.draft.draft_id), {})
        : await this._getJson(this._urlFor('placeImage', this.draft.draft_id));
      const url = String(response?.data?.preview_url || '');
      this._renderPlaceImageVersions(response?.data?.versions || [], url);
      if (image && url) {
        image.src = url;
        this._dom.placeImageTrigger.hidden = false;
        placeholder.hidden = true;
        status.textContent = generate ? 'Room image generated and saved.' : 'Current room image.';
        button.textContent = 'Regenerate image';
      } else {
        if (image) this._dom.placeImageTrigger.hidden = true;
        if (placeholder) placeholder.hidden = false;
        status.textContent = 'Generate an establishing image for this room.';
        button.textContent = 'Generate image';
      }
    } catch (error) {
      status.textContent = `Room image failed: ${error.message}`;
    } finally {
      button.disabled = false;
      if (generate && button.textContent === 'Waiting on image provider…') {
        button.textContent = 'Generate / Regenerate image';
      }
    }
  }

  _renderPlaceImageVersions(versions, selectedUrl = '') {
    const select = this._dom.placeVersion;
    const field = this._dom.placeVersionField;
    if (!select || !field) return;
    const list = Array.isArray(versions) ? versions.filter((item) => item && item.url) : [];
    select.replaceChildren();
    for (const version of list) {
      const option = document.createElement('option');
      option.value = String(version.image_id || version.image_uuid || version.version_number || '');
      option.dataset.url = String(version.url);
      const number = Number(version.version_number || 1);
      const created = Number(version.created || 0);
      const date = created ? new Date(created * 1000).toLocaleString() : '';
      option.textContent = `Version ${number}${version.is_primary ? ' (current)' : ''}${date ? ` - ${date}` : ''}`;
      select.appendChild(option);
      option.dataset.imageUuid = String(version.image_uuid || '');
    }
    field.hidden = list.length < 2;
    if (this._dom.placePromote) this._dom.placePromote.hidden = list.length < 2;
    if (list.length) {
      const match = list.find((item) => item.url === selectedUrl) || list[0];
      select.value = String(match.image_id || match.image_uuid || match.version_number || '');
    }
  }

  async _promotePlaceImage() {
    const imageUuid = this._dom.placeVersion?.selectedOptions?.[0]?.dataset?.imageUuid;
    const template = String(this.urls.objectImage || '');
    const roomId = String(this.draft?.room?.room_id || '');
    if (!imageUuid || !template || !roomId) return;
    const response = await this._postJson(
      template.replace('{kind}', 'room').replace('{object_id}', encodeURIComponent(roomId)),
      { action: 'promote', image_uuid: imageUuid },
    );
    const url = String(response?.data?.preview_url || '');
    this._renderPlaceImageVersions(response?.data?.versions || [], url);
    if (url && this._dom.placeImage) this._dom.placeImage.src = url;
    this._dom.placeStatus.textContent = 'Selected room image is now current as a new version.';
  }

  // ---------------------------------------------------------------------------
  // Catalog
  // ---------------------------------------------------------------------------

  async _loadCatalog(reset) {
    if (reset) {
      this.catalog.offset = 0;
      this.catalog.items = [];
    }
    const params = new URLSearchParams();
    if (this.catalog.family) {
      params.set('family', this.catalog.family);
    }
    if (this.catalog.search) {
      params.set('search', this.catalog.search);
    }
    params.set('limit', String(this.catalog.limit));
    params.set('offset', String(this.catalog.offset));
    try {
      const result = await this._getJson(`${this.urls.catalog}?${params.toString()}`);
      const page = result.data;
      this.catalog.items = reset ? page.definitions : this.catalog.items.concat(page.definitions);
      this.catalog.total = page.total;
      this.catalog.offset = this.catalog.items.length;
      this._renderCatalogList();
    } catch (err) {
      this._showError(err, 'Failed to load catalog');
    }
  }

  _renderCatalogList() {
    const list = this._dom.catalogList;
    if (!list) {
      return;
    }
    clearElement(list);
    this.catalog.items.forEach((definition) => {
      const item = document.createElement('li');
      item.className = 'room-editor__catalog-item';
      item.setAttribute('role', 'option');
      item.tabIndex = 0;
      const isSelected = this._selectedCatalogDefinition
        && this._selectedCatalogDefinition.definition_id === definition.definition_id
        && this._selectedCatalogDefinition.family === definition.family;
      item.setAttribute('aria-selected', isSelected ? 'true' : 'false');
      item.classList.toggle('room-editor__catalog-item--active', isSelected);

      const swatch = document.createElement('span');
      swatch.className = 'room-editor__catalog-swatch';
      const swatchColor = /^#[0-9A-Fa-f]{6}$/.test(definition.visual?.color || '')
        ? definition.visual.color
        : `#${(FAMILY_COLORS[definition.family] ?? 0x94a3b8).toString(16).padStart(6, '0')}`;
      const spriteId = String(definition.visual?.sprite_id || '').trim();
      const spriteUrl = spriteId ? this._sprites.getCachedUrl(spriteId) : null;
      if (spriteUrl) {
        swatch.classList.add('room-editor__catalog-swatch--image');
        swatch.style.backgroundImage = `url("${spriteUrl}")`;
      } else {
        swatch.style.backgroundColor = swatchColor;
      }
      item.appendChild(swatch);

      const text = document.createElement('span');
      text.className = 'room-editor__catalog-text';
      const title = document.createElement('span');
      title.className = 'room-editor__catalog-title';
      title.textContent = definition.label;
      const meta = document.createElement('span');
      meta.className = 'room-editor__catalog-meta';
      meta.textContent = `${definition.family} - ${definition.category}`;
      text.appendChild(title);
      text.appendChild(meta);
      item.appendChild(text);

      const select = () => {
        this._selectedCatalogDefinition = definition;
        this._setTool('place');
        this._renderCatalogList();
        if (this._dom.catalogSelectedLabel) {
          this._dom.catalogSelectedLabel.textContent = `Selected: ${definition.label}`;
        }
        if (this._dom.catalogEditBtn) {
          this._dom.catalogEditBtn.disabled = false;
        }
      };
      item.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          select();
        }
      });
      this._bindCatalogDragSource(item, definition, swatchColor, select);

      list.appendChild(item);
    });
    if (this._dom.catalogEmpty) {
      this._dom.catalogEmpty.hidden = this.catalog.items.length !== 0;
    }
    if (this._dom.catalogMoreBtn) {
      this._dom.catalogMoreBtn.hidden = this.catalog.offset >= this.catalog.total;
    }
    this._resolveCatalogSprites();
  }

  /**
   * Lookup-only (never generates) resolution of canonical-library art for
   * every catalog item currently in the list. Runs at most one batch of
   * lookups at a time; each fetchOne() result is cached in the shared
   * SpriteService instance, so re-renders (search/family filter/"more"
   * paging) only ever look up ids that aren't already cached. Re-renders
   * the catalog list once resolution settles so swatches upgrade to real
   * artwork in place.
   */
  _resolveCatalogSprites() {
    if (this._catalogSpriteResolveInFlight) {
      return;
    }
    const spriteIds = new Set();
    this._catalogSpritesTried ??= new Set();
    this.catalog.items.forEach((definition) => {
      const spriteId = String(definition.visual?.sprite_id || '').trim();
      if (definition.visual?.sprite_explicit === false) {
        return;
      }
      // Each sprite is looked up once. Asking again for one the server does
      // not have re-rendered the list in an endless loop.
      if (spriteId && !this._sprites.isCached(spriteId) && !this._catalogSpritesTried.has(spriteId)) {
        spriteIds.add(spriteId);
      }
    });
    if (spriteIds.size === 0) {
      return;
    }
    this._catalogSpriteResolveInFlight = true;
    spriteIds.forEach((id) => this._catalogSpritesTried.add(id));
    Promise.all(Array.from(spriteIds, (id) => this._sprites.fetchOne(id)))
      .then((urls) => urls.some(Boolean))
      .catch(() => false)
      .then((found) => {
        this._catalogSpriteResolveInFlight = false;
        // Redraw only when artwork actually arrived.
        if (found) {
          this._renderCatalogList();
        }
      });
  }

  // ---------------------------------------------------------------------------
  // Catalog-to-canvas drag-drop
  //
  // A pointerdown on a catalog list item starts a gesture tracked at the
  // document level (the drag needs to travel outside the list, over the canvas).
  // A floating "ghost" swatch follows the cursor the whole way, giving the
  // click-to-hold / drag / release-to-drop visual the user asked for. Short
  // taps (no meaningful pointer movement) fall through to the existing
  // click-to-select behavior instead of being treated as a drag.
  //
  // `select` (the plain-click behavior) is bound here too, rather than in
  // _renderCatalogList, because the browser's compatibility `click` event
  // targets whatever element is under the pointer at release time — NOT
  // necessarily this item (a real drag-out-and-drop releases over the
  // canvas, so no click ever reaches this <li>). A per-item `suppressClick`
  // flag (scoped to this closure, not a shared instance field) prevents a
  // stray click from re-triggering select() only when this exact item's own
  // drag both exceeded the threshold AND still ends with the pointer over
  // this item; it can never leak into an unrelated item's click.
  // ---------------------------------------------------------------------------

  _bindCatalogDragSource(item, definition, swatchColor, select) {
    const DRAG_THRESHOLD_PX = 6;
    let suppressClick = false;
    let activePointerId = null;

    // Arms the click-suppression flag for exactly one event-loop turn. This
    // only ever matters for a gesture that starts AND ends on this same
    // item (a jittery press-drag-release that never leaves the <li>, so the
    // browser's compatibility `click` event still fires on it right after
    // pointerup/pointercancel). A real cross-element drag-drop releases over
    // the canvas, so no click ever reaches this item and the flag is simply
    // never consumed — the setTimeout below guarantees it can't linger and
    // swallow an unrelated, later click on this same item.
    const armSuppressClick = () => {
      suppressClick = true;
      setTimeout(() => {
        suppressClick = false;
      }, 0);
    };

    item.addEventListener('click', (event) => {
      if (suppressClick) {
        suppressClick = false;
        event.stopPropagation();
        return;
      }
      select();
    });

    item.addEventListener('pointerdown', (event) => {
      if (event.button !== 0 && event.pointerType === 'mouse') {
        return;
      }
      // Guard against a stray second pointerdown arriving on this item while
      // a prior gesture (from another pointer/finger) is still in progress —
      // ignore it rather than layering a second set of document listeners.
      if (activePointerId !== null) {
        return;
      }
      activePointerId = event.pointerId;

      // Prevent the browser's native text-selection/drag-image gesture from
      // hijacking the pointer sequence (this was the main cause of
      // inconsistent/"stuck" drags reported by users).
      event.preventDefault();
      try {
        item.setPointerCapture(event.pointerId);
      } catch (_err) {
        // Pointer capture is best-effort; continue without it if unsupported.
      }

      const startX = event.clientX;
      const startY = event.clientY;
      let dragging = false;
      let ghost = null;

      const createGhost = () => {
        const el = document.createElement('div');
        el.className = 'room-editor__drag-ghost';
        const spriteId = String(definition.visual?.sprite_id || '').trim();
        const spriteUrl = spriteId ? this._sprites.getCachedUrl(spriteId) : null;
        if (spriteUrl) {
          el.style.backgroundImage = `url("${spriteUrl}")`;
          el.classList.add('room-editor__drag-ghost--image');
        } else {
          el.style.backgroundColor = swatchColor;
          el.textContent = (definition.label || '?').trim().slice(0, 1).toUpperCase() || '?';
        }
        document.body.appendChild(el);
        return el;
      };

      const moveGhost = (clientX, clientY) => {
        if (ghost) {
          ghost.style.transform = `translate(${clientX}px, ${clientY}px)`;
        }
      };

      const updateHoverPreview = (clientX, clientY) => {
        if (!this.hexCanvas) {
          return;
        }
        const axial = this._clientPointToAxial(clientX, clientY);
        if (!axial) {
          this.hexCanvas.clearMovementBandOverlay();
          return;
        }
        const { hexes, valid } = this._placementPreview({
          definition_ref: { family: definition.family },
          footprint: definition.footprint,
          facing: 0,
        }, axial);
        this.hexCanvas.renderMovementBandOverlay(
          valid ? { step: hexes } : { stride3: hexes },
        );
      };

      const cleanup = () => {
        document.removeEventListener('pointermove', onPointerMove);
        document.removeEventListener('pointerup', onPointerUp);
        document.removeEventListener('pointercancel', onPointerCancel);
        window.removeEventListener('blur', onPointerCancel);
        try {
          item.releasePointerCapture(event.pointerId);
        } catch (_err) {
          // Ignore — capture may already have been released implicitly.
        }
        if (ghost) {
          ghost.remove();
          ghost = null;
        }
        dragging = false;
        activePointerId = null;
        document.body.classList.remove('room-editor__body--dragging');
        this.hexCanvas?.clearMovementBandOverlay();
        this._catalogDragCleanup = null;
      };

      const onPointerMove = (moveEvent) => {
        if (moveEvent.pointerId !== event.pointerId) {
          return;
        }
        const dx = moveEvent.clientX - startX;
        const dy = moveEvent.clientY - startY;
        if (!dragging && Math.hypot(dx, dy) > DRAG_THRESHOLD_PX) {
          dragging = true;
          ghost = createGhost();
          document.body.classList.add('room-editor__body--dragging');
        }
        if (dragging) {
          moveGhost(moveEvent.clientX, moveEvent.clientY);
          updateHoverPreview(moveEvent.clientX, moveEvent.clientY);
        }
      };

      const onPointerUp = (upEvent) => {
        if (upEvent.pointerId !== event.pointerId) {
          return;
        }
        const wasDragging = dragging;
        const dropClientX = upEvent.clientX ?? startX;
        const dropClientY = upEvent.clientY ?? startY;
        cleanup();
        if (wasDragging) {
          armSuppressClick();
          const axial = this._clientPointToAxial(dropClientX, dropClientY);
          if (axial) {
            this._selectedCatalogDefinition = definition;
            this._setTool('place');
            this._renderCatalogList();
            if (this._dom.catalogSelectedLabel) {
              this._dom.catalogSelectedLabel.textContent = `Selected: ${definition.label}`;
            }
            this._placeSelectedDefinitionAt(axial.q, axial.r);
          }
        }
      };

      // Aborts the gesture without attempting a placement — used when the
      // browser takes over the pointer sequence (e.g. native scroll/select
      // takeover) or the window loses focus mid-drag. Critically, this
      // guarantees `cleanup()` always runs, so the document-level listeners
      // never linger and hijack the *next* unrelated click/drag. `blur`
      // carries no pointerId, so it always aborts regardless of which
      // pointer is mid-gesture when focus is lost.
      const onPointerCancel = (cancelEvent) => {
        if (cancelEvent && typeof cancelEvent.pointerId === 'number' && cancelEvent.pointerId !== event.pointerId) {
          return;
        }
        if (dragging) {
          armSuppressClick();
        }
        cleanup();
      };

      document.addEventListener('pointermove', onPointerMove);
      document.addEventListener('pointerup', onPointerUp);
      document.addEventListener('pointercancel', onPointerCancel);
      window.addEventListener('blur', onPointerCancel);
      this._catalogDragCleanup = cleanup;
    });
  }

  /**
   * Converts a DOM client point (e.g. from a catalog drag gesture) into
   * axial hex coordinates, accounting for canvas CSS scaling. Returns null
   * when the point falls outside the canvas element entirely.
   */
  _clientPointToAxial(clientX, clientY) {
    const canvas = this.hexCanvas?.app?.view;
    if (!canvas) {
      return null;
    }
    const rect = canvas.getBoundingClientRect();
    if (clientX < rect.left || clientX > rect.right || clientY < rect.top || clientY > rect.bottom || rect.width === 0 || rect.height === 0) {
      return null;
    }
    const screen = this.hexCanvas?.app?.renderer?.screen;
    const scaleX = Number(screen?.width) > 0 ? Number(screen.width) / rect.width : 1;
    const scaleY = Number(screen?.height) > 0 ? Number(screen.height) / rect.height : 1;
    const x = (clientX - rect.left) * scaleX;
    const y = (clientY - rect.top) * scaleY;
    return this.hexCanvas.globalToAxial(x, y);
  }

  _closeHexMenu() {
    this._hexMenu?.remove();
    this._hexMenu = null;
    this.hexCanvas?.clearMovementBandOverlay();
  }

  _openHexProperties(q, r, clientX, clientY) {
    this._openHexSelectionProperties([{ q: Number(q), r: Number(r) }], clientX, clientY);
  }

  _openHexSelectionProperties(selection, clientX, clientY) {
    this._closeHexMenu();
    const targets = Array.from(new Map(selection.map((axial) => {
      const key = `${Number(axial.q)}:${Number(axial.r)}`;
      return [key, { axial: { q: Number(axial.q), r: Number(axial.r) }, hex: this._findRoomHex(Number(axial.q), Number(axial.r)) }];
    })).values()).filter((target) => target.hex);
    if (!this.draft || targets.length === 0) {
      this._setStatus('No room hexes in the selection.', 'warning');
      return;
    }
    this.hexCanvas.renderMovementBandOverlay({
      step: targets.map((target) => target.axial),
    });
    const hex = targets[0].hex;
    const menu = makeEl('div', 'dungeon-editor__hex-menu');
    menu.setAttribute('role', 'dialog');
    menu.setAttribute('aria-label', `Edit ${targets.length} hex${targets.length === 1 ? '' : 'es'}`);
    menu.appendChild(makeEl('strong', 'dungeon-editor__hex-menu-title',
      targets.length === 1
        ? `Hex (${targets[0].axial.q}, ${targets[0].axial.r})`
        : `${targets.length} hexes selected`));
    menu.appendChild(makeEl('small', null, this.draft.room?.name || this.draft.room_id || 'Room'));
    const form = document.createElement('form');

    const terrainLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    terrainLabel.appendChild(makeEl('span', null, 'Terrain'));
    const terrain = document.createElement('select');
    TERRAIN_TYPES.forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = formatTerrainLabel(value);
      option.selected = value === hex.terrain_type;
      terrain.appendChild(option);
    });
    terrainLabel.appendChild(terrain);

    const elevationLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    elevationLabel.appendChild(makeEl('span', null, 'Elevation (ft)'));
    const elevation = document.createElement('input');
    elevation.type = 'number';
    elevation.min = '-20';
    elevation.max = '20';
    elevation.step = '1';
    elevation.value = String(Number(hex.elevation_ft || 0));
    elevationLabel.appendChild(elevation);

    const lightingLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    lightingLabel.appendChild(makeEl('span', null, 'Lighting'));
    const lighting = document.createElement('select');
    LIGHTING_LEVELS.forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = value.replace(/_/g, ' ');
      option.selected = value === (hex.lighting || 'bright_light');
      lighting.appendChild(option);
    });
    lightingLabel.appendChild(lighting);

    const actions = makeEl('div', 'dungeon-editor__hex-menu-actions');
    const cancel = makeEl('button', 'btn btn-secondary btn-sm', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', () => this._closeHexMenu());
    const save = makeEl('button', 'btn btn-primary btn-sm', 'Save hex');
    save.type = 'submit';
    actions.append(cancel, save);
    form.append(terrainLabel, elevationLabel, lightingLabel, actions);
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const elevationValue = Number(elevation.value);
      if (!Number.isInteger(elevationValue) || elevationValue < -20 || elevationValue > 20) {
        this._setStatus('Elevation must be a whole number from -20 to 20.', 'error');
        return;
      }
      const pending = targets.flatMap((target) => {
        const changes = {};
        if (terrain.value !== target.hex.terrain_type) changes.terrain_type = terrain.value;
        if (elevationValue !== Number(target.hex.elevation_ft || 0)) changes.elevation_ft = elevationValue;
        if (lighting.value !== (target.hex.lighting || 'bright_light')) changes.lighting = lighting.value;
        return Object.keys(changes).length === 0
          ? []
          : [{ payload: { hex: target.axial, changes }, axial: target.axial }];
      });
      if (pending.length === 0) {
        this._closeHexMenu();
        this._setStatus('No hex properties changed.', 'info');
        return;
      }
      this._closeHexMenu();
      pending.forEach(({ payload, axial }) => this._queueHexSave(payload, axial));
    });
    menu.appendChild(form);
    document.body.appendChild(menu);
    this._hexMenu = menu;
    const width = 320;
    const x = Number.isFinite(clientX) ? clientX : window.innerWidth / 2;
    const y = Number.isFinite(clientY) ? clientY : window.innerHeight / 2;
    menu.style.left = `${Math.max(8, Math.min(window.innerWidth - width - 8, x + 8))}px`;
    menu.style.top = `${Math.max(8, Math.min(window.innerHeight - menu.offsetHeight - 8, y + 8))}px`;
    terrain.focus();
  }

  _queueHexSave(payload, axial) {
    this._hexSaveQueue.push({ payload, axial });
    this._setStatus(`Saving hex (${axial.q}, ${axial.r}) in the background…`, 'info');
    this._drainHexSaveQueue();
  }

  async _drainHexSaveQueue() {
    if (this._hexSaveRunning || this._hexSaveQueue.length === 0) return;
    if (this._busy) {
      window.setTimeout(() => this._drainHexSaveQueue(), 100);
      return;
    }
    this._hexSaveRunning = true;
    const { payload, axial } = this._hexSaveQueue.shift();
    try {
      const result = await this._sendCommand('set_hex_properties', payload);
      if (result) this._setStatus(`Hex (${axial.q}, ${axial.r}) updated.`, 'success');
    } finally {
      this._hexSaveRunning = false;
      if (this._hexSaveQueue.length > 0) {
        this._setStatus(`${this._hexSaveQueue.length} hex edit(s) still queued.`, 'info');
        window.setTimeout(() => this._drainHexSaveQueue(), 0);
      }
    }
  }

  // ---------------------------------------------------------------------------
  // Inspector
  // ---------------------------------------------------------------------------

  /**
   * Turns the selected object one step: a placed object changes the way it
   * faces, a port moves to the next side of its hex.
   *
   * @param {number} delta  1 is clockwise, -1 counter-clockwise.
   */
  _rotateSelection(delta) {
    if (this.selection?.type === 'placement') {
      const placement = this._findPlacement(this.selection.instanceId);
      if (placement) {
        this._sendCommand('rotate_object', { instance_id: placement.instance_id, facing: ((Number(placement.facing) || 0) + delta + 6) % 6 });
      }
    } else if (this.selection?.type === 'port') {
      const port = this._findPort(this.selection.family, this.selection.portId);
      if (port) {
        this._sendCommand(`update_${this.selection.family}_port`, { port_id: port.port_id, changes: { edge: ((Number(port.edge) || 0) + delta + 6) % 6 } });
      }
    }
  }

  /**
   * The always-visible controls for the selected object or port.
   */
  _renderSelectionBar() {
    const bar = this._dom.selectionBar;
    if (!bar) {
      return;
    }
    let text = 'Nothing selected. Click an object or a port on the map.';
    let selected = false;
    if (this.selection?.type === 'placement') {
      const placement = this._findPlacement(this.selection.instanceId);
      if (placement) {
        const family = String(placement.definition_ref?.family || '');
        const definitionId = String(placement.definition_ref?.definition_id || '');
        const name = this._catalogEntryCache.get(`${family}:${definitionId}`)?.label || definitionId;
        text = `Selected: ${name} · facing ${FACING_NAMES[Number(placement.facing || 0)] || '?'}`;
        selected = true;
      }
    } else if (this.selection?.type === 'port') {
      const port = this._findPort(this.selection.family, this.selection.portId);
      if (port) {
        text = `Selected: ${this.selection.family} port "${port.port_id}" · side ${Number(port.edge || 0) + 1} of 6`;
        selected = true;
      }
    } else if (this.selection?.type === 'district_placement') {
      const placement = this._districtContext?.model?.placements?.find(
        (candidate) => candidate.placement_id === this.selection.placementId,
      );
      if (placement) {
        text = `Selected district room: ${placement.room?.name || placement.label} · rotation ${Number(placement.rotation_steps || 0) * 60}° · drag to move`;
      }
    }
    if (this._dom.selectionName) {
      this._dom.selectionName.textContent = text;
    }
    bar.querySelectorAll('button').forEach((button) => {
      const districtSelection = this.selection?.type === 'district_placement';
      const action = button.dataset.roomEditorSelectionAction;
      button.disabled = districtSelection
        ? (action === 'remove' || this._busy || !this._districtContext)
        : (!selected || this._busy || !this.draft);
    });
  }

  _renderInspector() {
    this._renderSelectionBar();
    const body = this._dom.inspectorBody;
    if (!body) {
      return;
    }
    clearElement(body);

    if (!this.draft) {
      const hint = document.createElement('p');
      hint.className = 'room-editor__hint';
      hint.textContent = 'Load or create a room to begin editing.';
      body.appendChild(hint);
      return;
    }

    if (!this.selection || this.selection.type === 'room') {
      body.appendChild(this._buildRoomInspector());
      return;
    }
    if (this.selection.type === 'hex') {
      const hex = this._findRoomHex(this.selection.q, this.selection.r);
      if (!hex) {
        body.appendChild(this._buildRoomInspector());
        return;
      }
      body.appendChild(this._buildHexInspector(hex));
      return;
    }
    if (this.selection.type === 'placement') {
      const placement = this._findPlacement(this.selection.instanceId);
      if (!placement) {
        body.appendChild(this._buildRoomInspector());
        return;
      }
      body.appendChild(this._buildPlacementInspector(placement));
      return;
    }
    if (this.selection.type === 'district_placement') {
      const placement = this._districtContext?.model?.placements?.find(
        (candidate) => candidate.placement_id === this.selection.placementId,
      );
      if (!placement) {
        body.appendChild(this._buildRoomInspector());
        return;
      }
      const section = document.createElement('section');
      section.className = 'room-editor__inspector-empty';
      const heading = document.createElement('h3');
      heading.textContent = placement.room?.name || placement.label || 'District room';
      const detail = document.createElement('p');
      detail.textContent = `Placed in ${this._districtContext.dungeonId}. Drag on the map to move it, or use the rotation controls above.`;
      const note = document.createElement('p');
      note.className = 'room-editor__hint';
      note.textContent = 'Movement and rotation are saved to the parent dungeon draft, not to this street room.';
      section.append(heading, detail, note);
      body.appendChild(section);
      return;
    }
    if (this.selection.type === 'port') {
      const port = this._findPort(this.selection.family, this.selection.portId);
      if (!port) {
        body.appendChild(this._buildRoomInspector());
        return;
      }
      body.appendChild(this._buildPortInspector(this.selection.family, port));
    }
  }

  _buildRoomInspector() {
    const room = this.draft.room || {};
    const wrapper = document.createElement('div');
    wrapper.className = 'room-editor__inspector-panel';

    const heading = document.createElement('h3');
    heading.textContent = 'Room';
    wrapper.appendChild(heading);

    const status = document.createElement('p');
    status.className = 'room-editor__hint';
    status.textContent = `Draft ${this.draft.draft_id} - revision ${this.draft.revision} - status ${this.draft.status}`;
    wrapper.appendChild(status);

    const summary = document.createElement('p');
    summary.textContent = `${room.name || room.room_id || 'Untitled room'} - ${room.room_type || 'room'}, ${room.size_category || 'unsized'}. ${room.description || 'No description.'}`;
    wrapper.appendChild(summary);
    if (room.metadata?.generated_by) {
      const provenance = document.createElement('p');
      provenance.className = 'room-editor__hint';
      provenance.textContent = `Generated by ${room.metadata.generated_by.model || 'unknown model'} with seed ${room.metadata.generated_by.seed ?? '?'}.`;
      wrapper.appendChild(provenance);
    }

    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.className = 'room-editor__button';
    editBtn.textContent = 'Edit room metadata';
    editBtn.setAttribute('data-room-editor-inspector-action', 'focus-room-metadata');
    wrapper.appendChild(editBtn);

    wrapper.appendChild(this._buildPortSummary('Entry ports', room.entry_ports || [], 'entry'));
    wrapper.appendChild(this._buildPortSummary('Exit ports', room.exit_ports || [], 'exit'));

    return wrapper;
  }

  _buildPortSummary(titleText, ports, family) {
    const section = document.createElement('section');
    section.className = 'room-editor__port-summary';
    const heading = document.createElement('h4');
    heading.textContent = `${titleText} (${ports.length})`;
    section.appendChild(heading);
    if (ports.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'room-editor__hint';
      empty.textContent = 'None';
      section.appendChild(empty);
    }
    ports.forEach((port) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'room-editor__port-link';
      button.textContent = `${port.label} - (${port.hex?.q}, ${port.hex?.r}), edge ${port.edge}`;
      button.setAttribute('data-room-editor-inspector-action', 'select-port');
      button.dataset.portFamily = family;
      button.dataset.portId = port.port_id;
      section.appendChild(button);
    });
    return section;
  }

  _buildHexInspector(hex) {
    const wrapper = document.createElement('div');
    wrapper.className = 'room-editor__inspector-panel';

    const heading = document.createElement('h3');
    heading.textContent = `Hex (${hex.q}, ${hex.r})`;
    wrapper.appendChild(heading);

    const lighting = document.createElement('p');
    lighting.className = 'room-editor__hint';
    lighting.textContent = `Lighting: ${hex.lighting || 'unknown'} (${LIGHTING_LEVELS.includes(hex.lighting) ? 'canonical' : 'legacy'})`;
    wrapper.appendChild(lighting);

    const terrainChoices = [...TERRAIN_TYPES];
    if (['stairs_up', 'stairs_down'].includes(hex.terrain_type)) {
      terrainChoices.push(hex.terrain_type);
    }
    wrapper.appendChild(this._labeledSelect('hex-terrain', 'Terrain type', terrainChoices, hex.terrain_type || ''));
    const terrainBtn = document.createElement('button');
    terrainBtn.type = 'button';
    terrainBtn.className = 'room-editor__button';
    terrainBtn.textContent = 'Apply terrain';
    terrainBtn.setAttribute('data-room-editor-inspector-action', 'apply-hex-terrain');
    wrapper.appendChild(terrainBtn);

    const elevationField = this._labeledInput('hex-elevation', 'Elevation (ft)', 'number', hex.elevation_ft ?? 0);
    const elevationInput = elevationField.querySelector('input');
    elevationInput.min = '-20';
    elevationInput.max = '20';
    elevationInput.step = '1';
    wrapper.appendChild(elevationField);
    const elevationBtn = document.createElement('button');
    elevationBtn.type = 'button';
    elevationBtn.className = 'room-editor__button';
    elevationBtn.textContent = 'Apply elevation';
    elevationBtn.setAttribute('data-room-editor-inspector-action', 'apply-hex-elevation');
    wrapper.appendChild(elevationBtn);

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'room-editor__button room-editor__button--danger';
    removeBtn.textContent = 'Remove hex';
    removeBtn.setAttribute('data-room-editor-inspector-action', 'remove-hex');
    wrapper.appendChild(removeBtn);

    const addEntryBtn = document.createElement('button');
    addEntryBtn.type = 'button';
    addEntryBtn.className = 'room-editor__button';
    addEntryBtn.textContent = 'Add entry port here';
    addEntryBtn.setAttribute('data-room-editor-inspector-action', 'add-entry-port');
    wrapper.appendChild(addEntryBtn);

    const addExitBtn = document.createElement('button');
    addExitBtn.type = 'button';
    addExitBtn.className = 'room-editor__button';
    addExitBtn.textContent = 'Add exit port here';
    addExitBtn.setAttribute('data-room-editor-inspector-action', 'add-exit-port');
    wrapper.appendChild(addExitBtn);

    return wrapper;
  }

  _buildPlacementInspector(placement) {
    const wrapper = document.createElement('div');
    wrapper.className = 'room-editor__inspector-panel';

    const heading = document.createElement('h3');
    heading.textContent = 'Placement';
    wrapper.appendChild(heading);

    const info = document.createElement('dl');
    info.className = 'room-editor__definition-list';
    const addRow = (term, value) => {
      const dt = document.createElement('dt');
      dt.textContent = term;
      const dd = document.createElement('dd');
      dd.textContent = value;
      info.appendChild(dt);
      info.appendChild(dd);
    };
    addRow('Instance', placement.instance_id);
    addRow('Family', placement.definition_ref?.family || '');
    addRow('Definition', placement.definition_ref?.definition_id || '');
    addRow('Version', placement.definition_ref?.version || '');
    addRow('Anchor', `(${placement.anchor_hex?.q}, ${placement.anchor_hex?.r})`);
    addRow('Facing', String(placement.facing ?? 0));
    addRow('Elevation (ft)', String(placement.elevation_ft ?? 0));
    wrapper.appendChild(info);

    const details = document.createElement('div');
    details.className = 'room-editor__placement-details';
    details.dataset.instanceId = placement.instance_id;
    details.textContent = 'Loading catalog details…';
    wrapper.appendChild(details);
    this._loadPlacementDetails(placement, details);

    wrapper.appendChild(this._labeledInput('placement-q', 'Move to Q', 'number', placement.anchor_hex?.q ?? 0));
    wrapper.appendChild(this._labeledInput('placement-r', 'Move to R', 'number', placement.anchor_hex?.r ?? 0));
    const moveBtn = document.createElement('button');
    moveBtn.type = 'button';
    moveBtn.className = 'room-editor__button';
    moveBtn.textContent = 'Move placement';
    moveBtn.setAttribute('data-room-editor-inspector-action', 'move-placement');
    wrapper.appendChild(moveBtn);

    const rotateBtn = document.createElement('button');
    rotateBtn.type = 'button';
    rotateBtn.className = 'room-editor__button';
    rotateBtn.textContent = 'Rotate 60 deg';
    rotateBtn.setAttribute('data-room-editor-inspector-action', 'rotate-placement');
    wrapper.appendChild(rotateBtn);

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'room-editor__button room-editor__button--danger';
    removeBtn.textContent = 'Remove placement';
    removeBtn.setAttribute('data-room-editor-inspector-action', 'remove-placement');
    wrapper.appendChild(removeBtn);

    return wrapper;
  }

  /**
   * Async-enriches a placement inspector panel with catalog details (name,
   * description, category, tags) and a link to the canonical-library edit
   * page. `detailsEl` is re-checked against the live DOM/selection before
   * mutating it, in case the user re-selected something else while the
   * fetch was in flight.
   */
  async _loadPlacementDetails(placement, detailsEl) {
    const family = placement.definition_ref?.family || '';
    const definitionId = placement.definition_ref?.definition_id || '';
    const entry = await this._fetchCatalogEntry(family, definitionId);
    if (!detailsEl.isConnected || this.selection?.instanceId !== placement.instance_id) {
      return;
    }
    clearElement(detailsEl);

    if (!entry) {
      const missing = document.createElement('p');
      missing.className = 'room-editor__hint';
      missing.textContent = 'Catalog details unavailable for this object.';
      detailsEl.appendChild(missing);
      return;
    }

    const info = document.createElement('dl');
    info.className = 'room-editor__definition-list';
    const addRow = (term, value) => {
      if (!value) {
        return;
      }
      const dt = document.createElement('dt');
      dt.textContent = term;
      const dd = document.createElement('dd');
      dd.textContent = value;
      info.appendChild(dt);
      info.appendChild(dd);
    };
    addRow('Name', entry.label);
    addRow('Category', entry.category);
    addRow('Description', entry.description);
    if (Array.isArray(entry.tags) && entry.tags.length > 0) {
      addRow('Tags', entry.tags.join(', '));
    }
    detailsEl.appendChild(info);

    const editUrl = this._canonicalLibraryEditUrl(family, definitionId);
    if (editUrl) {
      const link = document.createElement('a');
      link.className = 'room-editor__port-link';
      link.href = editUrl;
      link.target = '_blank';
      link.rel = 'noopener';
      link.textContent = 'Edit in canonical library ↗';
      detailsEl.appendChild(link);
    }
  }

  _buildPortInspector(family, port) {
    const wrapper = document.createElement('div');
    wrapper.className = 'room-editor__inspector-panel';
    wrapper.dataset.portFamily = family;
    wrapper.dataset.portId = port.port_id;

    const heading = document.createElement('h3');
    heading.textContent = `${family === 'entry' ? 'Entry' : 'Exit'} port`;
    wrapper.appendChild(heading);
    const id = document.createElement('p');
    id.className = 'room-editor__hint';
    id.textContent = port.port_id;
    wrapper.appendChild(id);
    wrapper.appendChild(this._labeledInput('port-label', 'Label', 'text', port.label || ''));
    wrapper.appendChild(this._labeledInput('port-q', 'Hex Q', 'number', port.hex?.q ?? 0));
    wrapper.appendChild(this._labeledInput('port-r', 'Hex R', 'number', port.hex?.r ?? 0));
    wrapper.appendChild(this._labeledSelect('port-edge', 'Hex edge', ['0', '1', '2', '3', '4', '5'], String(port.edge ?? 0)));

    if (family === 'entry') {
      wrapper.appendChild(this._labeledSelect('port-facing', 'Arrival facing', ['0', '1', '2', '3', '4', '5'], String(port.arrival_facing ?? 0)));
      const defaultField = document.createElement('label');
      defaultField.className = 'room-editor__checkbox';
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.id = 'room-editor-port-default';
      checkbox.checked = Boolean(port.is_default);
      defaultField.appendChild(checkbox);
      defaultField.append(' Default entry');
      wrapper.appendChild(defaultField);
    } else {
      wrapper.appendChild(this._labeledSelect('port-kind', 'Kind', ['hallway', 'archway', 'door', 'hatch', 'portcullis', 'secret_door', 'magical_barrier', 'collapsed', 'bridge', 'one_way_drop'], port.kind));
      wrapper.appendChild(this._labeledSelect('port-direction', 'Direction', ['bidirectional', 'one_way'], port.direction));
      wrapper.appendChild(this._labeledSelect('port-state', 'Default state', ['open', 'closed', 'locked', 'barred', 'trapped', 'triggered', 'destroyed'], port.default_state));
      wrapper.appendChild(this._labeledInput('port-destination', 'Destination hint', 'text', port.destination_hint || ''));
    }

    const applyBtn = document.createElement('button');
    applyBtn.type = 'button';
    applyBtn.className = 'room-editor__button';
    applyBtn.textContent = 'Apply port changes';
    applyBtn.setAttribute('data-room-editor-inspector-action', 'apply-port');
    wrapper.appendChild(applyBtn);

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'room-editor__button room-editor__button--danger';
    removeBtn.textContent = 'Remove port';
    removeBtn.disabled = family === 'entry' && Boolean(port.is_default);
    removeBtn.title = removeBtn.disabled ? 'Choose another default entry before removing this port.' : '';
    removeBtn.setAttribute('data-room-editor-inspector-action', 'remove-port');
    wrapper.appendChild(removeBtn);
    return wrapper;
  }

  _labeledInput(name, labelText, type, value) {
    const field = document.createElement('div');
    field.className = 'room-editor__field';
    const label = document.createElement('label');
    label.setAttribute('for', `room-editor-${name}`);
    label.textContent = labelText;
    const input = document.createElement('input');
    input.type = type;
    input.id = `room-editor-${name}`;
    input.name = name;
    input.value = value;
    field.appendChild(label);
    field.appendChild(input);
    return field;
  }

  _labeledTextarea(name, labelText, value) {
    const field = document.createElement('div');
    field.className = 'room-editor__field';
    const label = document.createElement('label');
    label.setAttribute('for', `room-editor-${name}`);
    label.textContent = labelText;
    const textarea = document.createElement('textarea');
    textarea.id = `room-editor-${name}`;
    textarea.name = name;
    textarea.value = value;
    textarea.rows = 3;
    field.appendChild(label);
    field.appendChild(textarea);
    return field;
  }

  _labeledSelect(name, labelText, options, selectedValue) {
    const field = document.createElement('div');
    field.className = 'room-editor__field';
    const label = document.createElement('label');
    label.setAttribute('for', `room-editor-${name}`);
    label.textContent = labelText;
    const select = document.createElement('select');
    select.id = `room-editor-${name}`;
    select.name = name;
    options.forEach((value) => {
      select.appendChild(makeOption(value, value.replace(/_/g, ' '), value === selectedValue));
    });
    field.appendChild(label);
    field.appendChild(select);
    return field;
  }

  _handleInspectorClick(event) {
    const button = event.target.closest('[data-room-editor-inspector-action]');
    if (!button) {
      return;
    }
    const action = button.getAttribute('data-room-editor-inspector-action');
    const body = this._dom.inspectorBody;
    const val = (name) => body.querySelector(`#room-editor-${name}`)?.value;

    switch (action) {
      case 'focus-room-metadata':
        this._dom.metadataForm?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        this._dom.metadataForm?.querySelector('[data-room-editor-meta="name"]')?.focus();
        break;
      case 'apply-hex-terrain':
        if (this.selection?.type === 'hex') {
          this._sendCommand('set_hex_terrain', {
            hex: { q: this.selection.q, r: this.selection.r },
            terrain_type: val('hex-terrain'),
          });
        }
        break;
      case 'apply-hex-elevation':
        if (this.selection?.type === 'hex') {
          this._sendCommand('set_hex_elevation', {
            hex: { q: this.selection.q, r: this.selection.r },
            elevation_ft: Number(val('hex-elevation')),
          });
        }
        break;
      case 'remove-hex':
        if (this.selection?.type === 'hex') {
          this._sendCommand('remove_hex', { hex: { q: this.selection.q, r: this.selection.r } });
        }
        break;
      case 'add-entry-port':
      case 'add-exit-port':
        if (this.selection?.type === 'hex') {
          this._addPortAt(action === 'add-entry-port' ? 'entry' : 'exit', this.selection.q, this.selection.r);
        }
        break;
      case 'select-port':
        this._selectPort(button.dataset.portFamily, button.dataset.portId);
        break;
      case 'apply-port':
        if (this.selection?.type === 'port') {
          const family = this.selection.family;
          const changes = {
            label: val('port-label'),
            hex: { q: Number(val('port-q')), r: Number(val('port-r')) },
            edge: Number(val('port-edge')),
          };
          if (family === 'entry') {
            changes.arrival_facing = Number(val('port-facing'));
            changes.is_default = Boolean(body.querySelector('#room-editor-port-default')?.checked);
          } else {
            changes.kind = val('port-kind');
            changes.direction = val('port-direction');
            changes.default_state = val('port-state');
            changes.destination_hint = val('port-destination') || null;
          }
          this._sendCommand(`update_${family}_port`, {
            port_id: this.selection.portId,
            changes,
          });
        }
        break;
      case 'remove-port':
        if (this.selection?.type === 'port') {
          this._sendCommand(`remove_${this.selection.family}_port`, {
            port_id: this.selection.portId,
          });
        }
        break;
      case 'move-placement':
        if (this.selection?.type === 'placement') {
          const placement = this._findPlacement(this.selection.instanceId);
          const q = Number(val('placement-q'));
          const r = Number(val('placement-r'));
          const blocker = this._isSolidFamily(placement?.definition_ref?.family)
            ? this._findSolidPlacementAt(q, r, this.selection.instanceId)
            : null;
          if (blocker) {
            this._showPlacementCollision(q, r, blocker, 'Cannot move placement');
            break;
          }
          this._sendCommand('move_object', {
            instance_id: this.selection.instanceId,
            anchor_hex: { q, r },
          });
        }
        break;
      case 'rotate-placement':
        this._rotateSelection(1);
        break;
      case 'remove-placement':
        if (this.selection?.type === 'placement') {
          this._sendCommand('remove_object', { instance_id: this.selection.instanceId });
        }
        break;
      default:
        break;
    }
  }

  // ---------------------------------------------------------------------------
  // Validation panel
  // ---------------------------------------------------------------------------

  _renderValidation(result) {
    const list = this._dom.validationList;
    if (!list || !result) {
      return;
    }
    clearElement(list);
    const findings = result.findings;
    if (findings.length === 0) {
      const item = document.createElement('li');
      item.className = 'room-editor__validation-item room-editor__validation-item--ok';
      item.textContent = 'No issues found.';
      list.appendChild(item);
      return;
    }
    findings.forEach((finding) => {
      const item = document.createElement('li');
      item.className = `room-editor__validation-item room-editor__validation-item--${finding.severity}`;
      item.textContent = `[${finding.severity}] ${finding.message} (${finding.path || finding.code})`;
      list.appendChild(item);
    });
  }

  // ---------------------------------------------------------------------------
  // Keyboard
  // ---------------------------------------------------------------------------

  _handleKeydown(event) {
    const target = event.target;
    const isEditableField = target instanceof HTMLInputElement
      || target instanceof HTMLTextAreaElement
      || target instanceof HTMLSelectElement;
    if (isEditableField) {
      return;
    }
    const isMeta = event.ctrlKey || event.metaKey;
    if (isMeta && !event.shiftKey && event.key.toLowerCase() === 'z') {
      event.preventDefault();
      this.undo();
      return;
    }
    if (isMeta && (event.key.toLowerCase() === 'y' || (event.shiftKey && event.key.toLowerCase() === 'z'))) {
      event.preventDefault();
      this.redo();
      return;
    }
    if (isMeta && event.key.toLowerCase() === 'c') {
      if (this.selection?.type === 'placement') {
        event.preventDefault();
        this._copySelectedPlacement();
      }
      return;
    }
    if (isMeta && event.key.toLowerCase() === 'v') {
      event.preventDefault();
      this._pasteClipboard();
      return;
    }
    if (event.key === '[' || event.key === ']') {
      if (this.selection?.type === 'district_placement') {
        event.preventDefault();
        this._rotateDistrictSelection(event.key === ']' ? 1 : -1);
      }
      else if (this.selection?.type === 'placement' || this.selection?.type === 'port') {
        event.preventDefault();
        this._rotateSelection(event.key === ']' ? 1 : -1);
      }
      return;
    }
    if (event.key === 'Delete' || event.key === 'Backspace') {
      if (this.selection?.type === 'placement') {
        event.preventDefault();
        this._sendCommand('remove_object', { instance_id: this.selection.instanceId });
      } else if (this.selection?.type === 'hex') {
        event.preventDefault();
        this._sendCommand('remove_hex', { hex: { q: this.selection.q, r: this.selection.r } });
      }
    }
  }

  // ---------------------------------------------------------------------------
  // Copy / paste
  //
  // Ctrl+C copies the selected placement's instance_id (not a data snapshot,
  // so a later paste always reflects the object's current state). Ctrl+V
  // duplicates it via the existing duplicate_object command, which already
  // preserves definition_ref/facing/elevation_ft/overrides/state_defaults
  // server-side. The paste target is: the hex currently under the pointer
  // (if it's inside the room and free), otherwise the nearest free hex found
  // by an expanding ring search around the copied object's own anchor hex.
  // Repeated Ctrl+V (no further mouse movement) naturally lands on the next
  // free ring hex each time, so pasting several times in a row fans objects
  // out instead of erroring on "already occupied".
  // ---------------------------------------------------------------------------

  _copySelectedPlacement() {
    const placement = this._findPlacement(this.selection.instanceId);
    if (!placement) {
      return;
    }
    this._clipboard = { instanceId: placement.instance_id };
    this._setStatus(`Copied ${this._describePlacement(placement)}. Press Ctrl+V to paste.`, 'info');
  }

  async _pasteClipboard() {
    if (!this._clipboard) {
      this._setStatus('Nothing to paste — copy an object first (Ctrl+C).', 'error');
      return;
    }
    const source = this._findPlacement(this._clipboard.instanceId);
    if (!source) {
      this._clipboard = null;
      this._setStatus('Cannot paste: the copied object no longer exists.', 'error');
      return;
    }
    const family = String(source.definition_ref?.family || '');
    const target = this._findPasteTargetHex(family, Number(source.anchor_hex?.q), Number(source.anchor_hex?.r));
    if (!target) {
      this._setStatus('Cannot paste: no free hex found near the copied object.', 'error');
      return;
    }
    const newInstanceId = uuidv4();
    const result = await this._sendCommand('duplicate_object', {
      instance_id: source.instance_id,
      new_instance_id: newInstanceId,
      anchor_hex: { q: target.q, r: target.r },
    });
    if (!result) {
      // Command failed (validation error, revision conflict, etc.) — status
      // bar already shows the error from _sendCommand/_runExclusive.
      return;
    }
    // Select the pasted copy so the user can immediately see/drag/nudge it
    // without having to click it manually.
    this.selection = { type: 'placement', instanceId: newInstanceId };
    this._renderInspector();
    this._renderPlacements();
  }

  // Prefers the hex currently under the pointer; otherwise walks outward in
  // hex rings from `originQ,originR` (the copied object's own hex) until it
  // finds a room hex with no solid-family collision. Caps the search at a
  // small ring radius so it can't hang on a fully-packed room.
  _findPasteTargetHex(family, originQ, originR) {
    const isFree = (q, r) => Boolean(this._findRoomHex(q, r))
      && !(this._isSolidFamily(family) && this._findSolidPlacementAt(q, r));

    const hover = this._lastHoverAxial;
    if (hover && isFree(hover.q, hover.r)) {
      return { q: hover.q, r: hover.r };
    }

    const DIRECTIONS = [[1, 0], [1, -1], [0, -1], [-1, 0], [-1, 1], [0, 1]];
    const MAX_RING = 6;
    for (let ring = 1; ring <= MAX_RING; ring += 1) {
      let q = originQ + DIRECTIONS[4][0] * ring;
      let r = originR + DIRECTIONS[4][1] * ring;
      for (let side = 0; side < 6; side += 1) {
        for (let step = 0; step < ring; step += 1) {
          if (isFree(q, r)) {
            return { q, r };
          }
          q += DIRECTIONS[side][0];
          r += DIRECTIONS[side][1];
        }
      }
    }
    return null;
  }

  // ---------------------------------------------------------------------------
  // Author drawer (manual tools) + embedded GM assistant
  // ---------------------------------------------------------------------------

  _bindAuthorDrawerEvents() {
    this._setAuthorDrawerOpen(false);
    this._dom.authorDrawerToggle?.addEventListener('click', () => {
      const open = this._dom.authorDrawerToggle.getAttribute('aria-expanded') === 'true';
      this._setAuthorDrawerOpen(!open);
    });
  }

  _setAuthorDrawerOpen(open) {
    if (this._dom.authorDrawer) {
      this._dom.authorDrawer.hidden = !open;
    }
    this._dom.authorDrawerToggle?.setAttribute('aria-expanded', open ? 'true' : 'false');
    this._dom.workspace?.setAttribute('data-author-drawer-open', open ? 'true' : 'false');
    this.hexCanvas?.resizeToContainer();
  }

  _bindGmEvents() {
    this._gm = { context: null, manifest: null, plan: null };

    bindEditorGmPrompts(this._dom.gmPanel, this._dom.gmInput, () => this._submitGmMessage());
    this._dom.gmContextToggle?.addEventListener('click', () => {
      this._toggleDisclosure(this._dom.gmContextToggle, this._dom.gmContext);
    });
    this._dom.gmToolsToggle?.addEventListener('click', () => {
      this._toggleDisclosure(this._dom.gmToolsToggle, this._dom.gmTools);
    });
    this._dom.gmForm?.addEventListener('submit', (event) => {
      event.preventDefault();
      this._submitGmMessage();
    });
    bindEditorGmComposer(this._dom.gmInput, () => this._submitGmMessage());
    this._dom.gmTools?.addEventListener('click', (event) => {
      selectEditorGmTool(event, this._dom.gmInput);
    });
    this._dom.gmDiscardPlanBtn?.addEventListener('click', () => this._setGmPlan(null));
    this._dom.gmPreviewPlanBtn?.addEventListener('click', () => this._previewGmPlan());
    this._dom.gmApplyPlanBtn?.addEventListener('click', () => this._applyGmPlan());
    this._dom.generateBtn?.addEventListener('click', () => this._generateRoomLayout());
    this._dom.defGenBtn?.addEventListener('click', () => this._generateCanonicalDefinition());

    this._setGmState('Load or create a room to ground the assistant.');
  }

  _toggleDisclosure(button, body) {
    const open = button.getAttribute('aria-expanded') === 'true';
    button.setAttribute('aria-expanded', open ? 'false' : 'true');
    if (body) {
      body.hidden = open;
    }
  }

  /**
   * Refreshes the grounded editor context the assistant reasons over. The
   * assistant never keeps its own copy of draft state: every turn is re-grounded
   * from the same draft the manual tools mutate.
   */
  async _refreshGmContext() {
    if (!this._gm || (!this.urls.gm && !this.urls.gmBootstrap)) {
      return;
    }
    const profile = this._dom.validateProfile?.value || 'editing';
    const groundedDraftId = this.draft?.draft_id || null;
    const groundedRevision = this.draft?.revision;
    const endpoint = this.draft?.draft_id ? this._urlFor('gm', this.draft.draft_id) : this.urls.gmBootstrap;
    const url = `${endpoint}?profile=${encodeURIComponent(profile)}`;
    const roomId = String(this.draft?.room_id || this.draft?.room?.room_id || '');
    const contextUrl = new URL(url, window.location.origin);
    if (!this.draft?.draft_id && roomId) {
      contextUrl.searchParams.set('room_id', roomId);
    }
    try {
      const result = await this._getJson(contextUrl.toString());
      if (groundedDraftId !== (this.draft?.draft_id || null) || groundedRevision !== this.draft?.revision) {
        return;
      }
      this._gm.context = result?.data?.context_snapshot || null;
      this._gm.manifest = this._gm.context?.tools || null;
      if (this.draft?.draft_id && this._gm.restoredDraftId !== this.draft.draft_id) {
        this._gm.restoredDraftId = this.draft.draft_id;
        restoreEditorGmConversation(this._dom.gmTranscript, result?.data?.conversation, {
          onSelectOption: (selectionText) => this._submitNaturalLanguageMessage(selectionText),
        });
      }
      this._renderGmContext();
      this._renderGmToolset();
      this._setGmState(this._gm.context?.draft
        ? `Grounded on revision ${this._gm.context.draft.revision}.`
        : 'Ready to create or load a room draft.');
    } catch (err) {
      this._gm.context = null;
      this._gm.manifest = null;
      this._renderGmContext();
      this._setGmState(`Context unavailable: ${err?.message || 'unknown error'}`, 'error');
    }
  }

  _renderGmContext() {
    const body = this._dom.gmContext;
    if (!body) {
      return;
    }
    body.textContent = '';
    const context = this._gm.context;
    this._renderDraftStatus(context?.current_state ?? this.draft?.authoring_status ?? null);
    if (!context) {
      body.append(makeEl('p', 'room-editor__hint', 'No grounded context loaded.'));
      return;
    }
    const list = makeEl('ul', 'room-editor__gm-context-list');
    const rows = [
      ['Room', `${context.room?.name || '(unnamed)'} [${context.draft?.room_id || 'unbound'}]`],
      ['Revision', String(context.draft?.revision ?? '?')],
      ['Status', String(context.draft?.status || '?')],
      ['Hexes', String(context.room?.hex_count ?? 0)],
      ['Placements', String(context.room?.placement_count ?? 0)],
      ['Ports', `${context.room?.entry_port_count ?? 0} in / ${context.room?.exit_port_count ?? 0} out`],
      ['Published', context.publication?.has_published_version ? 'yes' : 'no'],
      ['Authority', context.authority_boundary?.mutation_gateway || '?'],
    ];
    rows.forEach(([label, value]) => {
      list.append(makeEl('li', null, `${label}: ${value}`));
    });
    body.append(list);
  }

  /**
   * Renders the server-declared toolset. The manifest is authoritative: the
   * panel never invents tool names, so assistant parity with the manual editor
   * is always exactly what the harness registry exposes.
   */
  _renderGmToolset() {
    renderEditorGmToolset(this._dom.gmTools, this._gm.manifest);
  }

  _setGmState(text, level = 'info') {
    if (this._dom.gmState) {
      this._dom.gmState.textContent = text;
      this._dom.gmState.setAttribute('data-status-level', level);
    }
  }

  _appendGmMessage(kind, text, detail) {
    appendEditorGmMessage(this._dom.gmTranscript, kind, text, detail);
  }

  /**
   * Classifies one composer submission.
   *
   * A message whose first token is a registered tool name is treated as an
   * explicit tool call (`<tool_name> {json arguments}`). Anything else is sent
   * as a natural-language intent, which the harness may only answer with a
   * read-only tool run or an explicit proposal — it can never mutate directly.
   */
  _parseGmMessage(raw) {
    return parseEditorGmMessage(raw, this._gm.manifest);
  }

  async _submitGmMessage() {
    const raw = this._dom.gmInput?.value || '';
    rememberEditorGmMessage(this._dom.gmInput);
    let parsed = null;
    try {
      parsed = this._parseGmMessage(raw);
    } catch (err) {
      this._appendGmMessage('error', err.message);
      return;
    }
    if (parsed.kind === 'natural_language' && !this._gm.context?.assistant?.natural_language_available) {
      this._appendGmMessage(
        'error',
        'Natural-language requests are unavailable. Run a tool directly, e.g. "validate_draft".',
      );
      return;
    }
    this._appendGmMessage('user', raw.trim());
    if (this._dom.gmInput) {
      this._dom.gmInput.value = '';
    }

    if (parsed.kind === 'natural_language') {
      await this._sendGmRequest(
        { type: 'natural_language', utterance: parsed.utterance },
        !!this._dom.gmDryRun?.checked,
        'assistant',
      );
      return;
    }
    await this._invokeGmTool(parsed.toolName, parsed.args, !!this._dom.gmDryRun?.checked);
  }

  _reportFinding(finding) {
    const severity = finding?.severity === 'warning' ? 'warning' : 'error';
    const details = {
      code: finding?.code || 'unknown',
      severity,
      message: finding?.message || 'Unknown room validation finding.',
      route: finding?.route || null,
      path: finding?.path || null,
      pointer: finding?.pointer || null,
    };
    return this._submitNaturalLanguageMessage(
      `Fix this room validation ${severity}. Finding details: ${JSON.stringify(details)}`,
    );
  }

  async _submitNaturalLanguageMessage(utterance) {
    const prompt = String(utterance || '').trim();
    if (!prompt) {
      return;
    }
    this._appendGmMessage('user', prompt);
    await this._sendGmRequest({ type: 'natural_language', utterance: prompt }, false, 'assistant');
  }

  /**
   * Executes one harness tool. Mutating tools go through the same
   * RoomEditorService authority as manual editing, so the returned draft is
   * pushed straight into the single shared draft state.
   */
  async _invokeGmTool(toolName, args, dryRun) {
    return this._sendGmRequest(
      { type: 'tool_call', tool_name: toolName, arguments: args || {} },
      !!dryRun,
      toolName,
    );
  }

  async _generateRoomLayout() {
    const prompt = String(this._dom.generatePrompt?.value || '').trim();
    if (!prompt) {
      this._setStatus('Enter a generation prompt first.', 'error');
      return null;
    }
    const args = {
      prompt,
      theme: String(this._dom.generateTheme?.value || '').trim(),
      size_category: String(this._dom.generateSize?.value || 'medium'),
      min_hexes: Number.parseInt(this._dom.generateMinHexes?.value || '16', 10),
      max_hexes: Number.parseInt(this._dom.generateMaxHexes?.value || '32', 10),
    };
    const seed = String(this._dom.generateSeed?.value || '').trim();
    if (seed !== '') {
      args.seed = Number.parseInt(seed, 10);
    }
    this._waitingOnGenerator = true;
    try {
      return await this._invokeGmTool('generate_room_layout', args, false);
    } finally {
      this._waitingOnGenerator = false;
      this._setBusy(false);
    }
  }

  async _generateCanonicalDefinition() {
    const family = String(this._dom.defGenFamily?.value || 'obstacle').trim();
    const prompt = String(this._dom.defGenPrompt?.value || '').trim();
    if (!prompt) {
      this._setStatus('Enter a prompt to generate a canonical library object.', 'error');
      return null;
    }
    const args = { family, prompt };
    const subtype = String(this._dom.defGenSubtype?.value || '').trim();
    const levelRaw = String(this._dom.defGenLevel?.value || '').trim();
    if (levelRaw !== '' && family !== 'obstacle') {
      const level = Number.parseInt(levelRaw, 10);
      if (Number.isInteger(level)) {
        args.level = level;
      }
    }
    if (subtype !== '') {
      if (family === 'obstacle' && ['bar', 'table', 'stool', 'crate', 'door', 'decor', 'wall', 'custom'].includes(subtype)) {
        args.category = subtype;
      } else if (family === 'hazard' && ['simple', 'complex'].includes(subtype)) {
        args.complexity = subtype;
      } else if (family === 'trap') {
        if (['mechanical', 'magical', 'haunt', 'environmental'].includes(subtype)) {
          args.type = subtype;
        } else if (['simple', 'complex'].includes(subtype)) {
          args.complexity = subtype;
        }
      } else if (family === 'actor') {
        args.role = subtype;
      }
    }
    this._waitingOnGenerator = true;
    try {
      return await this._invokeGmTool('generate_canonical_definition', args, false);
    } finally {
      this._waitingOnGenerator = false;
      this._setBusy(false);
    }
  }

  /**
   * Posts one request envelope and folds the response into shared editor state.
   */
  async _sendGmRequest(intent, dryRun, label) {
    if (!this.urls.gm && !this.urls.gmBootstrap) {
      this._appendGmMessage('error', 'Editor GM harness endpoint is not configured.');
      return null;
    }
    const profile = this._dom.validateProfile?.value || 'editing';
    const url = this.draft?.draft_id ? this._urlFor('gm', this.draft.draft_id) : this.urls.gmBootstrap;
    const body = buildEditorGmRequest({
      toolId: 'room_editor',
      draftId: this.draft?.draft_id,
      validationProfile: profile,
      scope: !this.draft?.draft_id && this.draft?.room?.room_id
        ? { room_id: this.draft.room.room_id }
        : null,
      intent,
      dryRun,
    });
    const toolName = label;

    return this._runExclusive(async () => {
      const skipToolMessages = new Set();
      if (intent?.type === 'tool_call' && intent.tool_name) {
        const initialToolMessage = describeEditorGmToolCall(intent.tool_name, intent.arguments || {});
        this._appendGmMessage('tool', initialToolMessage);
        skipToolMessages.add(initialToolMessage);
      }
      this._setGmState((toolName === 'generate_room_layout' || toolName === 'generate_canonical_definition') ? 'Waiting on generator (LLM)…' : `Running ${toolName}...`);
      let envelope = null;
      try {
        const result = await this._postJson(url, body);
        envelope = result?.data || {};
      } catch (err) {
        this._appendGmMessage('error', `${toolName} failed: ${err?.message || 'unknown error'}${err?.code ? ` (${err.code})` : ''}`);
        this._setGmState('Last tool call failed.', 'error');
        return null;
      }
      this._gm.context = envelope.context_snapshot || this._gm.context;
      this._gm.manifest = this._gm.context?.tools || this._gm.manifest;
      this._renderGmContext();
      this._renderGmToolset();
      renderEditorGmToolCalls(
        this._dom.gmTranscript,
        envelope.tool_calls || envelope.tool_result?.tool_calls || [],
        { skipMessages: skipToolMessages },
      );

      const applied = envelope.tool_result?.draft;
      const handoff = Object.hasOwn(envelope.tool_result || {}, 'active_draft_id');
      if (handoff && envelope.tool_result.active_draft_id === null) {
        this._setDraft(null, 'Draft abandoned; its history and published room are preserved.');
      } else if (applied) {
        this._setDraft(applied, null);
        this._setStatus(`Assistant applied ${toolName} (revision ${this.draft.revision}).`, 'success');
      }
      if (['retire_canonical_definition', 'restore_canonical_definition'].includes(envelope.tool_result?.tool)) {
        this._selectedCatalogDefinition = null;
      }
      if ((toolName === 'create_canonical_definition' || toolName === 'update_canonical_definition') && envelope.tool_result?.definition_id) {
        const defFamily = envelope.tool_result.family || '';
        const defId = envelope.tool_result.definition_id;
        this._catalogEntryCache.delete(`${defFamily}:${defId}`);
        this._loadCatalog(true);
        this._setStatus(`Saved ${defFamily}:${defId} (${envelope.tool_result.version || '1.0.0'}) to canonical library.`, 'success');
      }
      if (Array.isArray(envelope.command_plan) && envelope.command_plan.length) {
        this._setGmPlan(envelope.command_plan);
      }
      this._renderValidation(envelope.validation);
      if (envelope.tool_result?.intent === 'clarification') {
        renderEditorGmClarification(this._dom.gmTranscript, envelope.tool_result, {
          onSelectOption: (selectionText) => this._submitNaturalLanguageMessage(selectionText),
        });
      } else if (typeof envelope.tool_result?.assistant_response === 'string' && envelope.tool_result.assistant_response.trim() !== '') {
        this._appendGmMessage('assistant', envelope.tool_result.assistant_response.trim(), envelope.tool_result);
      } else {
        this._appendGmMessage(dryRun ? 'info' : 'success', `${toolName} → ${envelope.route_family}`, envelope.tool_result);
      }
      this._renderGmProposal(envelope.tool_result);
      if (!envelope.tool_result?.assistant_response && envelope.tool_result?.intent !== 'clarification') {
        (envelope.messages || []).forEach((message) => {
          this._appendGmMessage(message.level === 'error' ? 'error' : 'info', message.text);
        });
      }
      this._setGmState(this._gm.context?.draft
        ? `Grounded on revision ${this._gm.context.draft.revision}.`
        : 'Ready to create or load a room draft.');
      return envelope;
    });
  }

  /**
   * Renders an approval affordance for a mutating tool the assistant proposed
   * but is not allowed to run. Approval re-sends the call as an explicit
   * tool_call intent, so the mutation is always author-authorised.
   */
  _renderGmProposal(result) {
    const proposalDraftId = this.draft?.draft_id || null;
    renderEditorGmProposal(this._dom.gmTranscript, result, {
      onApprove: (proposal) => {
        if (this.draft?.status !== 'active') {
          this._appendGmMessage('info', 'This room is no longer an active draft. The previous publish proposal has been cleared.');
          return null;
        }
        if (proposalDraftId !== (this.draft?.draft_id || null)) {
          this._appendGmMessage('error', 'This proposal belongs to another draft. Ask the GM again.');
          return;
        }
        return this._invokeGmTool(proposal.tool_name, proposal.arguments || {}, false);
      },
    });
  }

  _setGmPlan(plan) {
    this._gm.plan = plan;
    const panel = this._dom.gmPlan;
    const list = this._dom.gmPlanList;
    if (!panel || !list) {
      return;
    }
    list.textContent = '';
    if (!plan || !plan.length) {
      panel.hidden = true;
      return;
    }
    plan.forEach((step) => {
      list.append(makeEl('li', null, `${step.command_type}: ${step.rationale || ''}`));
    });
    panel.hidden = false;
  }

  _gmPlanCommands() {
    return (this._gm.plan || []).map((step) => ({
      type: step.command_type,
      payload: step.payload || {},
      rationale: step.rationale || '',
    }));
  }

  /**
   * Projects the proposed plan through the harness without mutating the draft,
   * so the author can approve on evidence rather than on the rationale text.
   */
  async _previewGmPlan() {
    if (!this._gm.plan?.length) {
      this._appendGmMessage('error', 'There is no proposed plan to preview.');
      return;
    }
    await this._invokeGmTool('preview_command_plan', {
      commands: this._gmPlanCommands(),
      profile: this._dom.validateProfile?.value || 'editing',
    }, false);
  }

  async _applyGmPlan() {
    if (!this._gm.plan?.length) {
      this._appendGmMessage('error', 'There is no proposed plan to apply.');
      return;
    }
    const commands = this._gmPlanCommands().map(({ type, payload }) => ({ type, payload }));
    const result = await this._invokeGmTool('apply_room_commands', {
      expected_revision: this.draft?.revision,
      commands,
    }, false);
    if (result) {
      this._setGmPlan(null);
    }
  }

  // ---------------------------------------------------------------------------
  // HTTP + status helpers
  // ---------------------------------------------------------------------------

  _urlFor(key, draftId) {
    const template = this.urls[key] || '';
    return template.replace('{draft_id}', encodeURIComponent(draftId));
  }

  _catalogEntryUrl(family, definitionId) {
    const template = this.urls.catalogEntry || '';
    return template
      .replace('{family}', encodeURIComponent(family))
      .replace('{definition_id}', encodeURIComponent(definitionId));
  }

  _canonicalLibraryEditUrl(family, definitionId) {
    const template = this.urls.canonicalLibraryEdit || '';
    const base = template
      .replace('{family}', encodeURIComponent(family))
      .replace('{definition_id}', encodeURIComponent(definitionId));
    if (!base) {
      return '';
    }
    const returnTo = encodeURIComponent(`${window.location.pathname}${window.location.search}`);
    return `${base}?return_to=${returnTo}`;
  }

  _canonicalLibraryCreateUrl(family) {
    const template = this.urls.canonicalLibraryCreate || '';
    const base = template.replace('{family}', encodeURIComponent(family || 'obstacle'));
    if (!base) {
      return '';
    }
    const returnTo = encodeURIComponent(`${window.location.pathname}${window.location.search}`);
    return `${base}?return_to=${returnTo}`;
  }

  /**
   * Fetches (and caches) the normalized catalog entry for a placement's
   * family/definition_id, used to enrich the inspector with name/description
   * details that placements don't carry inline. Returns null on any failure.
   */
  async _fetchCatalogEntry(family, definitionId) {
    const key = `${family}:${definitionId}`;
    if (this._catalogEntryCache.has(key)) {
      return this._catalogEntryCache.get(key);
    }
    const url = this._catalogEntryUrl(family, definitionId);
    if (!url) {
      return null;
    }
    let entry = null;
    try {
      const result = await this._getJson(url);
      entry = result?.data || null;
    } catch (_err) {
      entry = null;
    }
    this._catalogEntryCache.set(key, entry);
    return entry;
  }

  /**
   * Returns a ready PIXI.Texture for a placement's canonical-library art if
   * one is already cached, or `null` if it isn't ready yet. When `null` is
   * returned, resolution is kicked off in the background (catalog entry ->
   * sprite_id -> lookup-only URL fetch -> image decode) and `_renderPlacements()`
   * is re-run once it settles (found or not), so tokens transparently
   * upgrade from the placeholder circle to real art without the caller
   * having to await anything. Lookup-only: never triggers image generation.
   */
  _ensureSpriteTexture(family, definitionId) {
    const key = `${family}:${definitionId}`;
    if (!family || !definitionId) {
      return null;
    }
    const cached = this._spriteTextureCache.get(key);
    if (cached === 'pending' || cached === 'missing') {
      return null;
    }
    if (cached) {
      return cached;
    }
    this._spriteTextureCache.set(key, 'pending');
    (async () => {
      try {
        const placed = (this.draft?.room?.placements || []).find((placement) =>
          placement?.definition_ref?.family === family
          && placement?.definition_ref?.definition_id === definitionId,
        );
        const snapshotVisual = placed?.definition_snapshot?.placeable?.visual;
        const definition = snapshotVisual ? null : await this._fetchCatalogEntry(family, definitionId);
        const visual = snapshotVisual || definition?.visual || null;
        const spriteId = String(visual?.sprite_id || '').trim();
        if (!spriteId) {
          this._spriteTextureCache.set(key, 'missing');
          return;
        }
        const url = this._sprites.getCachedUrl(spriteId) || await this._sprites.fetchOne(spriteId);
        if (!url) {
          this._spriteTextureCache.set(key, 'missing');
          return;
        }
        const texture = await this._loadImageTexture(url);
        this._spriteTextureCache.set(key, texture || 'missing');
      } catch (_err) {
        this._spriteTextureCache.set(key, 'missing');
      } finally {
        this._renderPlacements();
      }
    })();
    return null;
  }

  /** Decodes an image URL into a PIXI.Texture; resolves null on failure. */
  _loadImageTexture(url) {
    return new Promise((resolve) => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => {
        try {
          resolve(new PIXI.Texture(new PIXI.BaseTexture(img)));
        } catch (_err) {
          resolve(null);
        }
      };
      img.onerror = () => resolve(null);
      img.src = url;
    });
  }

  async _runExclusive(fn) {
    if (this._busy) {
      this._setStatus('Please wait for the current action to finish.', 'info');
      return null;
    }
    this._busy = true;
    this._setBusy(true);
    try {
      return await fn();
    } catch (err) {
      this._showError(err);
      return null;
    } finally {
      this._busy = false;
      this._setBusy(false);
    }
  }

  _setBusy(busy) {
    const controls = [
      this._dom.newRoomBtn, this._dom.loadRoomBtn, this._dom.saveBtn, this._dom.trimBtn, this._dom.publishBtn,
      this._dom.historySelect, this._dom.loadHistoryBtn,
      this._dom.validateBtn, this._dom.roomSelect, this._dom.generateBtn, this._dom.defGenBtn,
    ];
    controls.forEach((el) => {
      if (el) {
        el.disabled = busy;
      }
    });
    if (this._dom.generateBtn) {
      this._dom.generateBtn.textContent = busy && this._waitingOnGenerator ? 'Waiting on generator (LLM)…' : 'Generate room plan';
    }
    if (this._dom.defGenBtn) {
      this._dom.defGenBtn.textContent = busy && this._waitingOnGenerator ? 'Waiting on generator (LLM)…' : 'Generate library object';
    }
    this.container.querySelectorAll('[data-editor-finding-report]').forEach((button) => {
      button.disabled = busy;
    });
    setInlineWarningAvailability(
      this.container.querySelector('[data-editor-warning-review]'),
      busy,
      busy ? 'Waiting on the room editor to finish its current operation.' : '',
    );
    if (!busy) {
      this._updateHistoryButtons();
    }
  }

  async _getJson(url) {
    const res = await fetch(url, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    return this._parseResponse(res);
  }

  async _postJson(url, body) {
    const res = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-Token': this.csrfToken,
      },
      credentials: 'same-origin',
      body: JSON.stringify(body || {}),
    });
    return this._parseResponse(res);
  }

  async _parseResponse(res) {
    let json = null;
    try {
      json = await res.json();
    } catch (_err) {
      json = null;
    }
    if (!res.ok) {
      const code = json?.error?.code || `http_${res.status}`;
      const message = json?.error?.message || `Request failed with status ${res.status}.`;
      const err = new Error(message);
      err.code = code;
      err.status = res.status;
      throw err;
    }
    return json || {};
  }

  _setStatus(message, level = 'info') {
    const el = this._dom.status;
    if (!el) {
      return;
    }
    el.textContent = message;
    el.setAttribute('data-status-level', level);
  }

  _showError(err, prefix = 'Request failed') {
    const code = err?.code ? ` (${err.code})` : '';
    this._setStatus(`${prefix}: ${err?.message || 'Unknown error'}${code}`, 'error');
    console.error('[RoomEditorShell]', err);
  }

  _logCommandDiagnostics(phase, command, error = null) {
    console.info('[RoomEditor] command diagnostics', {
      phase,
      command_id: command?.command_id || null,
      expected_revision: command?.expected_revision ?? null,
      type: command?.type || null,
      payload: command?.payload || null,
      draftId: this.draft?.draft_id || null,
      roomId: this.draft?.room?.room_id || null,
      status: error?.status || null,
      code: error?.code || null,
      message: error?.message || null,
    });
  }
}

export default RoomEditorShell;
