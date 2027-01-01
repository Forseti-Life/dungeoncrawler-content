/**
 * @file
 * Canonical Dungeon Editor browser shell (slices 3-5: placements, links, regions).
 *
 * Normative specification:
 * copilot-hq 20260904-dc-canonical-dungeon-editor-architecture/
 *   02-target-architecture.md, 03-interface-design.md
 *
 * Responsibilities:
 *   - create or load a dungeon draft through the JSON API;
 *   - resolve every placement's room-local geometry into level space with the
 *     shared placementTransform (the same function the server uses);
 *   - drive every change through POST .../commands and re-render only
 *     from the server's response ("server-confirmed state only");
 *   - hand already-transformed geometry to HexCanvas via `map:changed`;
 *   - render the author drawer (room library, placements, inspector,
 *     validation) and the GM assistant panel (dungeon_editor surface).
 *
 * Rules carried over from the Room Editor:
 *   - the shell never keeps state the server did not confirm; every render
 *     starts from the server read model;
 *   - the shell never does placement math outside placementTransform.js;
 *   - HexCanvas knows nothing about dungeons, drafts, or commands.
 *
 * Link legality is decided by the server. A link joins an exit port to an
 * entry port on another placement; the rooms may sit anywhere on the level.
 * The shell only pre-computes which ports a gesture may end on.
 * Publication is available only through the server readiness and publish routes.
 */

import { GameEventBus } from '../GameEventBus.js?v=20261129-terrain-texture-wire-1';
import { HexCanvas } from '../canvas/HexCanvas.js?v=20270101-los-viewed-cell-2';
import './placementTransform.js?v=20261129-terrain-texture-wire-1';
import { projectDungeonMap } from './DungeonMapProjection.js?v=20261222-blank-district-publication-1';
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
import { renderEditorDraftStatus, setInlineWarningAvailability } from './EditorDraftStatusCard.js?v=20270101-direction-labels-1';
import {
  TERRAIN_TYPES,
  LIGHTING_LEVELS,
  formatTerrainLabel,
} from './terrainTypes.js?v=20261225-gate7-1';
import { MapAssetClient } from '../map/MapAssetClient.js?v=20261225-gate7-1';
import { MapController } from '../map/MapController.js?v=20261225-gate7-1';
import { DungeonEditorSurfaceAdapter } from '../map/DungeonEditorSurfaceAdapter.js?v=20261227-ground-precedence-1';

const transform = globalThis.DungeonCrawlerPlacementTransform;
if (!transform) {
  throw new Error('placement_transform_unavailable');
}

const LINK_KINDS = ['hallway', 'archway', 'door', 'hatch', 'portcullis', 'secret_door', 'magical_barrier', 'collapsed', 'bridge', 'one_way_drop'];
const LINK_DIRECTIONS = ['bidirectional', 'one_way'];
const LINK_STATES = ['open', 'closed', 'locked', 'barred', 'trapped', 'triggered', 'destroyed'];

const PLACEMENT_TINTS = [
  0x60a5fa, 0x34d399, 0xfbbf24, 0xf472b6, 0xa78bfa, 0xfb923c, 0x2dd4bf, 0xe879f9,
];

function placementTint(index, count) {
  if (count <= PLACEMENT_TINTS.length) return PLACEMENT_TINTS[index];
  const hue = ((index * 137.508) + 210) % 360;
  const saturation = 0.68;
  const lightness = 0.56 + ((index % 3) * 0.04);
  const chroma = (1 - Math.abs((2 * lightness) - 1)) * saturation;
  const section = hue / 60;
  const second = chroma * (1 - Math.abs((section % 2) - 1));
  let r = 0;
  let g = 0;
  let b = 0;
  if (section < 1) [r, g] = [chroma, second];
  else if (section < 2) [r, g] = [second, chroma];
  else if (section < 3) [g, b] = [chroma, second];
  else if (section < 4) [g, b] = [second, chroma];
  else if (section < 5) [r, b] = [second, chroma];
  else [r, b] = [chroma, second];
  const match = lightness - (chroma / 2);
  return (Math.round((r + match) * 255) << 16)
    | (Math.round((g + match) * 255) << 8)
    | Math.round((b + match) * 255);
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

function hexColor(int) {
  return `#${int.toString(16).padStart(6, '0')}`;
}

function cssColorToInt(value, fallback = 0x94a3b8) {
  const raw = String(value || '').trim().replace(/^#/, '');
  if (!/^[0-9a-f]{6}$/i.test(raw)) {
    return fallback;
  }
  return parseInt(raw, 16);
}

function sanitizeIdentifier(value) {
  const raw = String(value || '').trim().toLowerCase();
  if (!raw) {
    return '';
  }
  let normalized = raw;
  if (typeof normalized.normalize === 'function') {
    normalized = normalized.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
  }
  return normalized
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .replace(/-{2,}/g, '-');
}

function nextAvailableIdentifier(preferred, existing, fallback = 'id') {
  const base = sanitizeIdentifier(preferred) || sanitizeIdentifier(fallback) || 'id';
  const used = new Set((Array.isArray(existing) ? existing : [])
    .map((value) => String(value || '').trim())
    .filter((value) => value !== ''));
  let candidate = base;
  let suffix = 2;
  while (used.has(candidate)) {
    candidate = `${base}-${suffix}`;
    suffix += 1;
  }
  return candidate;
}

export class DungeonEditorShell {
  /**
   * @param {HTMLElement} container Root element carrying [data-dungeon-editor].
   * @param {object} settings drupalSettings.dungeoncrawlerContent.dungeonEditor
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

    /** @type {object|null} dungeon-editor-draft-v1 */
    this.draft = null;
    /** @type {object|null} dungeon-editor-read-model-v1 */
    this.model = null;
    /** @type {Array} Published room library entries. */
    this.roomLibrary = [];
    /** @type {object|null} Publication readiness from the server. */
    this.publicationReadiness = null;
    /** @type {string|null} Selected placement_id. */
    this.selectedPlacementId = null;
    /** @type {string|null} Selected link_id (exclusive with the others). */
    this.selectedLinkId = null;
    /** @type {string|null} Selected region_id (exclusive with the others). */
    this.selectedRegionId = null;
    /**
     * Link gesture (click-click or press-drag-release). from = the level-space
     * port it started on, exit or entry; legal = keys ("placementId:portId")
     * of free ports of the other kind on other placements; to = the chosen
     * port, awaiting kind/direction/state.
     * @type {{from: object, legal: Set<string>, to: object|null}|null}
     */
    this._linking = null;

    this._dom = {};
    this._resizeObserver = null;
    this._busy = false;
    this._submittingGm = false;
    this._gmPendingMessage = null;
    this._draftLoadPromise = null;
    this._warningQueue = [];
    this._warningQueueActive = false;
    this._warningNeedsRefresh = false;
    this._pendingWarningIds = new Set();
    this._waitingOnGenerator = false;
    this._generationProfileDraftId = '';
    this._generationProfileTouched = false;
    this._generationRoomCountTouched = false;
    /** @type {HTMLElement|null} */
    this._hexMenu = null;
    this._hexSaveQueue = [];
    this._hexSaveRunning = false;
    this._hexSaveTraceTargets = new Map();
    this._lastGmError = null;
    /** @type {object|null} Read-only adjacent district context payload. */
    this._districtContext = null;
    this._districtContextKey = '';
    this._districtContextRequest = 0;
    this._districtContextLoading = false;
    this._districtContextError = '';
    /** @type {Set<string>|null} Enabled context dungeon ids. */
    this._districtContextVisible = null;

    /**
     * Active drag, or null. kind is 'place' (from the library) or 'move'
     * (an existing placement). Only the server-confirmed model is ever
     * rendered as truth; the drag only drives the ghost.
     */
    this._drag = null;
    /** @type {string[]} Forward command ids in apply order (undo targets). */
    this._history = [];
    /** @type {string[]} Undo command ids in apply order (redo targets). */
    this._redoStack = [];
    this._windowMove = (event) => this._onDragMove(event);
    this._windowUp = (event) => this._onDragEnd(event);
    this._keydown = (event) => this._onKeydown(event);
    this._linkMove = (event) => this._onLinkPointerMove(event);
    this._pan = null;
    this._suppressContextMenuUntil = 0;
    this._panMove = (event) => this._onMapPanMove(event);
    this._panEnd = (event) => this._onMapPanEnd(event);
    this._panStart = (event) => this._onMapPanStart(event);
    this._contextMenu = (event) => this._onMapContextMenu(event);
    this._fullscreenChange = () => this._syncFullscreen();
    /** Kind, direction and state for the next link; only kind stays explicit. */
    this._lastLinkChoice = {
      direction: 'bidirectional',
      default_state: 'open',
    };
  }

  // ---------------------------------------------------------------------------
  // Lifecycle
  // ---------------------------------------------------------------------------

  init() {
    this._bindDom();
    this._bindHeaderEvents();
    this._bindAuthorDrawerEvents();
    this._bindGmEvents();
    this._appendGmMessage(
      'assistant',
      'Welcome to the District Editor GM. Describe the district or dungeon you want to create, edit, inspect, or validate, and I will help you use the authoring capabilities available in this interface.',
    );
    this._bindAuthoringEvents();
    this._initCanvas();
    this._bindViewportControls();
    this._loadRoomLibrary();

    const initialDungeonId = this.settings.selectedDungeonId || null;
    const initialDraftId = new URLSearchParams(window.location.search).get('draft_id');
    if (initialDraftId) {
      this._setLoadState('Loading dungeon draft…', 'loading');
      this._trackDraftLoad(this._createOrLoadDraft(null, initialDraftId));
    } else if (initialDungeonId) {
      this.loadDungeon(initialDungeonId);
    } else {
      this._setLoadState('Choose a dungeon to begin.', 'idle');
      this._setStatus('Select a dungeon to view, or start a new one.', 'info');
      this._syncDungeonLoadState();
    }
  }

  destroy() {
    this._stopLoadProgress();
    window.removeEventListener('pointermove', this._windowMove);
    window.removeEventListener('pointerup', this._windowUp);
    window.removeEventListener('pointercancel', this._windowUp);
    document.removeEventListener('keydown', this._keydown);
    window.removeEventListener('pointermove', this._linkMove);
    window.removeEventListener('pointermove', this._panMove);
    window.removeEventListener('pointerup', this._panEnd, true);
    window.removeEventListener('pointercancel', this._panEnd, true);
    this._dom.canvasContainer?.removeEventListener('pointerdown', this._panStart, true);
    this._dom.canvasContainer?.removeEventListener('contextmenu', this._contextMenu);
    document.removeEventListener('fullscreenchange', this._fullscreenChange);
    document.removeEventListener('pointerdown', this._closeHexMenuOutside);
    this._closeHexMenu();
    if (this._resizeObserver) {
      this._resizeObserver.disconnect();
      this._resizeObserver = null;
    }
    this._mapSyncSerial = (this._mapSyncSerial || 0) + 1;
    const controller = this.mapController;
    this.mapController = null;
    this._mapAssetClient = null;
    if (controller) {
      controller.dispose().catch((error) => {
        console.warn('[DungeonEditor] map scene dispose failed', error);
      });
    }
    this.hexCanvas?.destroy();
    this.hexCanvas = null;
    this.bus.destroy();
  }

  // ---------------------------------------------------------------------------
  // Public API
  // ---------------------------------------------------------------------------

  async loadDungeon(dungeonId) {
    return this._trackDraftLoad(this._createOrLoadDraft(dungeonId ? String(dungeonId) : null));
  }

  async newDungeon() {
    return this._trackDraftLoad(this._createOrLoadDraft(null));
  }

  _trackDraftLoad(promise) {
    const tracked = Promise.resolve(promise);
    this._draftLoadPromise = tracked;
    this._setGmState('Waiting on the district editor to finish loading…');
    const clear = () => {
      if (this._draftLoadPromise === tracked) {
        this._draftLoadPromise = null;
      }
    };
    tracked.then(clear, clear);
    return tracked;
  }

  /**
   * Re-reads the draft's read model from the server and re-renders.
   */
  async refresh({ loadToken = null, preserveViewport = false } = {}) {
    if (!this.draft?.draft_id) {
      const dungeonId = String(this.draft?.dungeon_id || this.model?.dungeon_id || '');
      if (dungeonId && this.urls.open) {
        const response = await this._getJson(
          String(this.urls.open).replace('{dungeon_id}', encodeURIComponent(dungeonId)),
        );
        const nextDraftId = String(response.data?.draft_id || response.data?.model?.draft_id || '');
        const currentDraftId = String(this.draft?.draft_id || '');
        if (currentDraftId && nextDraftId && currentDraftId !== nextDraftId) {
          return;
        }
        this.draft = response.data;
        const previousDraftId = String(this.model?.draft_id || '');
        if (nextDraftId && previousDraftId && nextDraftId !== previousDraftId) {
          this._resetDraftScopedState();
        }
        this._setModel(response.data?.model || null);
      }
      return;
    }
    const requestedDraftId = String(this.draft.draft_id);
    const url = this._draftUrl('describe');
    this._hexSaveTrace('refresh-start', {
      url,
      draftId: requestedDraftId,
      beforeRevision: this.model?.revision ?? this.draft?.revision ?? null,
      pendingTraceTargets: this._hexSaveTraceTargets.size,
    });
    const response = await this._getJson(url, loadToken);
    const currentDraftId = String(this.draft?.draft_id || '');
    const incomingDraftId = String(response?.data?.draft_id || '');
    if (
      currentDraftId !== requestedDraftId
      || (incomingDraftId && incomingDraftId !== requestedDraftId)
    ) {
      this._hexSaveTrace('refresh-draft-stale-ignored', {
        requestedDraftId,
        currentDraftId,
        incomingDraftId,
      });
      return;
    }
    if (loadToken) {
      this._stopLoadProgress();
      await this._showRenderingProgress(response.data);
    }
    this._hexSaveTrace('refresh-received', {
      draftId: incomingDraftId || requestedDraftId,
      revision: response?.data?.revision ?? null,
      placements: (response?.data?.placements || []).length,
    });
    const incomingRevision = Number(response?.data?.revision ?? 0);
    const localRevision = Number(this.model?.revision ?? 0);
    const localDraftId = String(this.model?.draft_id || '');
    const switchedDraft = Boolean(localDraftId && localDraftId !== (incomingDraftId || requestedDraftId));
    if (switchedDraft) {
      this._resetDraftScopedState();
    }
    if (!switchedDraft && incomingRevision < localRevision) {
      this._hexSaveTrace('refresh-stale-ignored', {
        draftId: incomingDraftId || requestedDraftId,
        incomingRevision,
        localRevision,
      });
      return;
    }
    this._syncDraftStateFromModel(response.data);
    this._logHexReadModel(response.data);
    this._overlayPendingHexEdits(response.data);
    this._setModel(response.data, { preserveViewport });
    if (this._gmRefreshPromise) {
      await this._gmRefreshPromise;
    }
  }

  /**
   * Issues one command and replaces the whole model from the response.
   *
   * On any failure the last server-confirmed model is re-rendered, so a
   * rejected move visibly snaps back. A revision conflict reloads the draft.
   *
   * @returns {Promise<object|null>} The command result, or null if rejected.
   */
  async applyCommand(type, payload) {
    if (!this.model || this._busy) {
      return null;
    }
    try {
      if (!await this._ensureMutableDraft()) return null;
      const command = {
        command_id: crypto.randomUUID(),
        expected_revision: this.model.revision,
        type,
        payload,
        issued_at: new Date().toISOString(),
      };
      const response = await this._postJson(this._draftUrl('command'), command);
      const result = response.data;
      if (type === 'undo') {
        this._redoStack.push(command.command_id);
      } else if (type === 'redo') {
        this._history.push(command.command_id);
      } else {
        this._history.push(command.command_id);
        this._redoStack = [];
      }
      this.draft = result.draft;
      this._setModel(result.model, {
        preserveViewport: type === 'set_district_hex_properties'
          || type === 'set_storyline_start_location'
          || type === 'set_storyline_item_location',
      });
      this._setStatus(`${type.replace(/_/g, ' ')} applied - revision ${result.result_revision}.`, 'info');
      return result;
    } catch (err) {
      const prefix = `${type.replace(/_/g, ' ')} rejected`;
      if (this._isDraftStateConflictError(err)) {
        await this.refresh().catch(() => {});
        this._setStatus(this._draftStateErrorMessage(err, prefix), 'error');
      } else {
        this._showError(err, prefix);
        this._emitMap();
      }
      return null;
    } finally {
      this._setBusy(false);
      this._updateHistoryButtons();
    }
  }

  async undo() {
    const target = this._history[this._history.length - 1];
    if (!target) {
      return null;
    }
    const result = await this.applyCommand('undo', { target_command_id: target });
    if (result) {
      this._history.pop();
    }
    return result;
  }

  async redo() {
    const target = this._redoStack[this._redoStack.length - 1];
    if (!target) {
      return null;
    }
    const result = await this.applyCommand('redo', { target_command_id: target });
    if (result) {
      this._redoStack.pop();
    }
    return result;
  }

  async refreshPublicationReadiness() {
    if (!this.draft?.draft_id || this.draft.status !== 'active' || !this.urls.publishReadiness) {
      this.publicationReadiness = null;
      this._renderPublicationReadiness();
      this._renderStageStatus();
      return null;
    }
    const draftId = this.draft.draft_id;
    const revision = this.model?.revision;
    try {
      const response = await this._getJson(this._draftUrl('publishReadiness'));
      if (this.draft?.draft_id !== draftId || this.draft?.status !== 'active' || this.model?.revision !== revision) return null;
      this.publicationReadiness = response.data;
      this._renderPublicationReadiness();
      this._renderStageStatus();
      return response.data;
    } catch (err) {
      if (this.draft?.draft_id !== draftId || this.draft?.status !== 'active' || this.model?.revision !== revision) return null;
      this.publicationReadiness = null;
      this._renderPublicationReadiness(err);
      this._renderStageStatus();
      return null;
    }
  }

  async publish() {
    if (!this.model || this._busy) {
      return null;
    }
    if (this.draft?.status && this.draft.status !== 'active') {
      const message = this.draft.status === 'published'
        ? 'This draft has already been published and is no longer editable. Reload the editor or start a new draft to make more changes.'
        : `Only active dungeon drafts can be published (current status: ${this.draft.status}).`;
      this._setPublishFeedback(message, 'error');
      this._setStatus(message, 'error');
      return null;
    }
    if (this._hexSaveRunning || this._hexSaveQueue.length > 0) {
      this._setStatus('Saving local hex edits before publishing…', 'info');
      try {
        await this._waitForHexSaveQueue();
        await this.refreshPublicationReadiness();
      }
      catch (error) {
        this._setStatus(error?.message || 'Could not finish saving hex edits before publishing.', 'error');
        this._setPublishFeedback(
          error?.message || 'Could not finish saving hex edits before publishing.',
          'error',
        );
        return null;
      }
    }
    if (!this.publicationReadiness?.ready) {
      this._setPublishFeedback('Resolve publication blockers before publishing.', 'warning');
      this._setStatus('Resolve publication blockers before publishing.', 'warning');
      return null;
    }
    const version = String(this._dom.publishVersion?.value || '').trim();
    if (!version) {
      this._setPublishFeedback('The automatic version is not ready yet.', 'error');
      this._setStatus('Version is required before publishing.', 'error');
      return null;
    }
    this._setPublishFeedback(`Publishing ${version}… Saving the draft and compiling the district.`, 'info');
    this._setBusy(true);
    if (this._dom.publishButton) {
      this._dom.publishButton.textContent = 'Publishing…';
    }
    try {
      const response = await this._postJson(this._draftUrl('publish'), {
        expected_revision: this.model.revision,
        expected_base_version_id: this.draft?.base_version_id || null,
        version,
        publication_note: String(this._dom.publishNote?.value || ''),
      });
      const result = response.data;
      this.draft = result.model ? {
        ...this.draft,
        status: result.model.status,
        base_version_id: result.model.base_version_id ?? this.draft?.base_version_id ?? null,
        published_version_id: result.published_version_id,
        validation: result.model.validation ?? null,
      } : this.draft;
      this._setModel(result.model);
      if (this._gmRefreshPromise) {
        await this._gmRefreshPromise.catch(() => {});
        if (this._gm?.context?.current_state) {
          this.draft = {
            ...this.draft,
            authoring_status: this._gm.context.current_state,
          };
          this._renderStageStatus();
        }
      }
      if (this._dom.publishedVersion) {
        this._dom.publishedVersion.textContent = result.published_version_id;
        this._dom.publishedVersion.hidden = false;
      }
      this._setStatus(`Published dungeon version ${result.version} (${result.published_version_id}).`, 'info');
      this._setPublishFeedback(
        `Published ${result.version}. Canonical version ${result.published_version_id} is live.`,
        'success',
      );
      await this._loadDungeonHistory(result.dungeon_id);
      return result;
    } catch (err) {
      if (this._isDraftStateConflictError(err)) {
        await this.refresh().catch(() => {});
        const message = this._draftStateErrorMessage(err, 'Publish failed');
        this._setPublishFeedback(message, 'error');
        this._setStatus(message, 'error');
      } else {
        this._setPublishFeedback(
          this._draftStateErrorMessage(err, 'Publish failed'),
          'error',
        );
        this._showError(err, 'Publish rejected');
      }
      await this.refreshPublicationReadiness();
      return null;
    } finally {
      this._setBusy(false);
      if (this._dom.publishButton) {
        this._dom.publishButton.textContent = 'Publish';
      }
    }
  }

  _setPublishFeedback(message, level = 'info') {
    if (!this._dom.publishStatus) {
      return;
    }
    this._dom.publishStatus.textContent = String(message || '');
    this._dom.publishStatus.dataset.statusLevel = level;
    this._dom.publishStatus.hidden = !message;
  }

  _draftUrl(key) {
    return String(this.urls[key] || '').replace('{draft_id}', encodeURIComponent(this.draft.draft_id));
  }

  // ---------------------------------------------------------------------------
  // DOM binding
  // ---------------------------------------------------------------------------

  _bindDom() {
    const root = this.container;
    const q = (selector) => root.querySelector(selector);
    this._dom = {
      status: q('[data-dungeon-editor-status]'),
      placeImage: q('[data-dungeon-editor-place-image]'),
      placeImageTrigger: q('[data-dungeon-editor-place-image-trigger]'),
      placePlaceholder: q('[data-dungeon-editor-place-placeholder]'),
      placeStatus: q('[data-dungeon-editor-place-status]'),
      placeVersion: q('[data-dungeon-editor-place-version]'),
      placeVersionField: q('[data-dungeon-editor-place-version-field]'),
      placePromote: q('[data-dungeon-editor-place-promote]'),
      placeImageBtn: q('[data-dungeon-editor-action="place-image"]'),
      description: q('[data-dungeon-editor-description]'),
      editDescription: q('[data-dungeon-editor-action="edit-description"]'),
      revision: q('[data-dungeon-editor-revision]'),
      dungeonSelect: q('[data-dungeon-editor-dungeon-select]'),
      historySelect: q('[data-dungeon-editor-history-select]'),
      historyBtn: q('[data-dungeon-editor-action="load-history"]'),
      loadBtn: q('[data-dungeon-editor-action="load-dungeon"]'),
      newBtn: q('[data-dungeon-editor-action="new-dungeon"]'),
      recenterBtn: q('[data-dungeon-editor-action="recenter"]'),
      undoBtn: q('[data-dungeon-editor-action="undo"]'),
      redoBtn: q('[data-dungeon-editor-action="redo"]'),
      selectionBar: q('[data-dungeon-editor-selection-bar]'),
      selectionName: q('[data-dungeon-editor-selection-name]'),
      selectionRoomLink: q('[data-dungeon-editor-selection-room-link]'),
      metadataForm: q('[data-dungeon-editor-metadata-form]'),
      districtContext: q('[data-dungeon-editor-district-context]'),
      districtContextSummary: q('[data-dungeon-editor-district-context-summary]'),
      districtContextList: q('[data-dungeon-editor-district-context-list]'),
      districtContextRetry: q('[data-dungeon-editor-district-context-retry]'),
      workspace: q('[data-dungeon-editor-workspace]'),
      authorDrawer: q('[data-dungeon-editor-author-drawer]'),
      authorDrawerToggle: q('[data-dungeon-editor-action="toggle-author-drawer"]'),
      canvasContainer: q('[data-dungeon-editor-canvas]'),
      mapView: q('[data-dungeon-editor-map-view]'),
      regenerationOverlay: q('[data-dungeon-editor-regeneration-overlay]'),
      fullscreenButton: q('[data-dungeon-editor-viewport="fullscreen"]'),
      roomList: q('[data-dungeon-editor-room-list]'),
      roomListEmpty: q('[data-dungeon-editor-room-list-empty]'),
      generatePrompt: q('[data-dungeon-editor-generation-prompt]'),
      generatePromptField: q('[data-dungeon-editor-generation-prompt-field]'),
      generateTheme: q('[data-dungeon-editor-generation-theme]'),
      generateProfile: q('[data-dungeon-editor-generation-profile]'),
      generateDependencies: q('[data-dungeon-editor-generation-dependencies]'),
      generateReadiness: q('[data-dungeon-editor-generation-readiness]'),
      generateRoomCount: q('[data-dungeon-editor-generation-room-count]'),
      generateRoomCountField: q('[data-dungeon-editor-generation-room-count-field]'),
      generateSeed: q('[data-dungeon-editor-generation-seed]'),
      generateSeedField: q('[data-dungeon-editor-generation-seed-field]'),
      generateOpenings: q('[data-dungeon-editor-generation-openings]'),
      groundProfile: q('[data-dungeon-editor-ground-profile]'),
      groundSeed: q('[data-dungeon-editor-ground-seed]'),
      groundDistribution: q('[data-dungeon-editor-ground-distribution]'),
      groundDistributionField: q('[data-dungeon-editor-ground-distribution-field]'),
      groundWallPercent: q('[data-dungeon-editor-ground-wall-percent]'),
      groundWallPercentField: q('[data-dungeon-editor-ground-wall-percent-field]'),
      groundGrassPercent: q('[data-dungeon-editor-ground-grass-percent]'),
      groundGrassPercentField: q('[data-dungeon-editor-ground-grass-percent-field]'),
      groundCaveSummary: q('[data-dungeon-editor-ground-cave-summary]'),
      groundRouteSummary: q('[data-dungeon-editor-ground-route-summary]'),
      groundRouteWidth: q('[data-dungeon-editor-ground-route-width]'),
      generateOpenAbove: q('[data-dungeon-editor-generation-open-above]'),
      generateOpenBelow: q('[data-dungeon-editor-generation-open-below]'),
      generateBtn: q('[data-dungeon-editor-action="generate-dungeon-layout"]'),
      regenerateDistrictBtn: q('[data-dungeon-editor-action="regenerate-district-ground"]'),
      generateStatus: q('[data-dungeon-editor-generation-status]'),
      reviewGeneratedPlanBtn: q('[data-dungeon-editor-action="review-generated-plan"]'),
      placementList: q('[data-dungeon-editor-placement-list]'),
      placementEmpty: q('[data-dungeon-editor-placement-empty]'),
      contentsList: q('[data-dungeon-editor-contents-list]'),
      inspectorBody: q('[data-dungeon-editor-inspector-body]'),
      linkList: q('[data-dungeon-editor-link-list]'),
      linkEmpty: q('[data-dungeon-editor-link-empty]'),
      regionList: q('[data-dungeon-editor-region-list]'),
      regionEmpty: q('[data-dungeon-editor-region-empty]'),
      regionForm: q('[data-dungeon-editor-region-form]'),
      publishForm: q('[data-dungeon-editor-publish-form]'),
      publishVersion: q('[data-dungeon-editor-publish-version]'),
      publishVersionLabel: q('[data-dungeon-editor-publish-version-label]'),
      publishNote: q('[data-dungeon-editor-publish-note]'),
      publishButton: q('[data-dungeon-editor-action="publish"]'),
      publishShortcutButton: q('[data-dungeon-editor-action="open-publication"]'),
      publishReadiness: q('[data-dungeon-editor-publish-readiness]'),
      publishStatus: q('[data-dungeon-editor-publish-status]'),
      publishedVersion: q('[data-dungeon-editor-published-version]'),
      gmPanel: q('[data-dungeon-editor-gm-panel]'),
      gmState: q('[data-dungeon-editor-gm-state]'),
      gmStatus: q('[data-dungeon-editor-gm-status]'),
      gmContext: q('[data-dungeon-editor-gm-context]'),
      gmContextToggle: q('[data-dungeon-editor-action="gm-toggle-context"]'),
      gmTools: q('[data-dungeon-editor-gm-tools]'),
      gmToolsToggle: q('[data-dungeon-editor-action="gm-toggle-tools"]'),
      gmTranscript: q('[data-dungeon-editor-gm-transcript]'),
      gmPlan: q('[data-dungeon-editor-gm-plan]'),
      gmPlanList: q('[data-dungeon-editor-gm-plan-list]'),
      gmApplyPlanBtn: q('[data-dungeon-editor-action="gm-apply-plan"]'),
      gmPreviewPlanBtn: q('[data-dungeon-editor-action="gm-preview-plan"]'),
      gmDiscardPlanBtn: q('[data-dungeon-editor-action="gm-discard-plan"]'),
      gmForm: q('[data-dungeon-editor-gm-form]'),
      gmInput: q('[data-dungeon-editor-gm-input]'),
      gmDryRun: q('[data-dungeon-editor-gm-dry-run]'),
      gmSend: q('[data-dungeon-editor-action="gm-send"]'),
    };
  }

  _bindViewportControls() {
    this.container.querySelectorAll('[data-dungeon-editor-viewport]').forEach((button) => {
      button.addEventListener('click', () => this._runViewportAction(button.dataset.dungeonEditorViewport));
    });
    this._dom.canvasContainer?.addEventListener('pointerdown', this._panStart, true);
    this._dom.canvasContainer?.addEventListener('contextmenu', this._contextMenu);
    document.addEventListener('fullscreenchange', this._fullscreenChange);
    this._syncFullscreen();
  }

  _onMapPanStart(event) {
    if (!this.hexCanvas || ![0, 2].includes(event.button)) return;
    const axial = this._pointerToAxial(event.clientX, event.clientY);
    if (!axial) return;
    if (event.button === 0 && this._movablePlacementAt(axial)) {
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
      this._pan.selected.set(transform.hexKey(axial), axial);
      this.hexCanvas.renderMovementBandOverlay({ step: [axial] });
    }
    this._dom.canvasContainer.setAttribute('data-panning', 'true');
    window.addEventListener('pointermove', this._panMove);
    window.addEventListener('pointerup', this._panEnd, true);
    window.addEventListener('pointercancel', this._panEnd, true);
  }

  _onMapContextMenu(event) {
    event.preventDefault();
    if (Date.now() < this._suppressContextMenuUntil) return;
    const axial = this._pointerToAxial(event.clientX, event.clientY);
    if (!axial) return;
    this._openHexProperties(axial.q, axial.r, event.clientX, event.clientY);
  }

  _onMapPanMove(event) {
    if (!this._pan || event.pointerId !== this._pan.pointerId) return;
    if (Math.hypot(event.clientX - this._pan.x, event.clientY - this._pan.y) > 2) {
      this._pan.moved = true;
    }
    if (this._pan.mode === 'pan') {
      this.hexCanvas.panBy(event.clientX - this._pan.x, event.clientY - this._pan.y);
    } else {
      const axial = this._pointerToAxial(event.clientX, event.clientY);
      if (axial) {
        this._pan.selected.set(transform.hexKey(axial), axial);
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
    this._dom.canvasContainer.removeAttribute('data-panning');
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

  _movablePlacementAt(axial) {
    const claimants = this.model?.occupancy?.[transform.hexKey(axial)];
    if (!Array.isArray(claimants) || claimants.length === 0) {
      return null;
    }
    const nested = claimants.filter((id) => !this._isDistrictGround(id));
    const pickable = (nested.length ? nested : claimants)
      .slice()
      .sort((a, b) => this._placementHexes(a).size - this._placementHexes(b).size);
    const placement = (this.model?.placements || [])
      .find((candidate) => candidate.placement_id === pickable[0]);
    return placement?.resolved && !this._isDistrictGround(placement.placement_id)
      ? placement
      : null;
  }

  async _toggleFullscreen() {
    try {
      if (document.fullscreenElement === this._dom.mapView) {
        await document.exitFullscreen();
      } else if (this._dom.mapView?.requestFullscreen) {
        await this._dom.mapView.requestFullscreen();
      } else {
        this._setStatus('Fullscreen is not supported by this browser.', 'warning');
      }
    } catch (error) {
      this._setStatus(`Unable to change fullscreen mode: ${error.message}`, 'error');
    }
  }

  _syncFullscreen() {
    const button = this._dom.fullscreenButton;
    if (!button) return;
    const active = document.fullscreenElement === this._dom.mapView;
    button.textContent = active ? 'Exit fullscreen' : 'Fullscreen';
    button.setAttribute('aria-pressed', active ? 'true' : 'false');
    window.requestAnimationFrame(() => this.hexCanvas?.resizeToContainer());
  }

  _runViewportAction(action) {
    if (action === 'fullscreen') {
      return this._toggleFullscreen();
    }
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
    else if (action === 'recenter') this._fitMapToView();
  }

  _bindHeaderEvents() {
    this._dom.placeImageBtn?.addEventListener('click', () => this._refreshPlaceImage(true));
    this._dom.editDescription?.addEventListener('click', () => this._openAuthoringStage(1, 'description'));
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
        if (this._dom.placeStatus) this._dom.placeStatus.textContent = `Showing image ${option.textContent}.`;
      }
    });
    this._dom.placePromote?.addEventListener('click', () => this._promotePlaceImage());
    this._dom.generateTheme?.addEventListener('change', () => {
      this._generationProfileTouched = true;
      this._renderGenerationReadiness();
    });
    this._dom.generateRoomCount?.addEventListener('input', () => {
      this._generationRoomCountTouched = true;
    });
    this._dom.dungeonSelect?.addEventListener('change', () => this._syncDungeonLoadState());
    this._dom.historyBtn?.addEventListener('click', () => this._loadHistorySelection());
    this._dom.loadBtn?.addEventListener('click', () => {
      const id = this._dom.dungeonSelect?.value || '';
      if (!id) {
        this._setStatus('Choose a dungeon first.', 'warning');
        return;
      }
      this.loadDungeon(id);
    });
    this._dom.newBtn?.addEventListener('click', () => this.newDungeon());
    this._dom.publishShortcutButton?.addEventListener('click', () => {
      this._setAuthorDrawerOpen(true);
      this._dom.publishForm?.scrollIntoView({ block: 'center', behavior: 'smooth' });
      this._dom.publishNote?.focus({ preventScroll: true });
    });
    this._dom.recenterBtn?.addEventListener('click', () => {
      if (!this.model) {
        this._setStatus('Load a dungeon before recentering the map.', 'warning');
        return;
      }
      this._fitMapToView();
      this._setStatus('Map recentered.', 'info');
    });
    this._dom.districtContextList?.addEventListener('change', (event) => {
      const input = event.target.closest('[data-district-context-toggle]');
      if (!input || !this._districtContextVisible) return;
      const dungeonId = String(input.getAttribute('data-district-context-toggle') || '');
      if (!dungeonId) return;
      if (input.checked) {
        this._districtContextVisible.add(dungeonId);
      } else {
        this._districtContextVisible.delete(dungeonId);
      }
      this._emitMap();
    });
    this._dom.districtContextRetry?.addEventListener('click', () => {
      if (!this.model || this.model.kind !== 'district' || !this.model.draft_id) return;
      const worldId = String(this.model.metadata?.world_id ?? '');
      const levelId = String(this.model.metadata?.level_id ?? '');
      const key = `${this.model.draft_id}|${worldId}|${levelId}|${String(this.model.district_tuple || '')}`;
      this._districtContextKey = key;
      this._districtContextLoading = true;
      this._districtContextError = '';
      this._renderDistrictContext();
      this._loadDistrictContext(key, String(this.model.draft_id));
    });
    this._renderGenerationReadiness();
  }

  _bindAuthorDrawerEvents() {
    this._setAuthorDrawerOpen(false);
    this._dom.authorDrawerToggle?.addEventListener('click', () => {
      const open = this._dom.authorDrawerToggle.getAttribute('aria-expanded') === 'true';
      this._setAuthorDrawerOpen(!open);
    });
    this._dom.placementList?.addEventListener('click', (event) => {
      const item = event.target.closest('[data-placement-id]');
      if (item) {
        this._selectPlacement(item.getAttribute('data-placement-id'));
      }
    });
    this._dom.linkList?.addEventListener('click', (event) => {
      const item = event.target.closest('[data-link-id]');
      if (item) {
        this._selectLink(item.getAttribute('data-link-id'));
      }
    });
    this._dom.regionList?.addEventListener('click', (event) => {
      const item = event.target.closest('[data-region-id]');
      if (item) {
        this._selectRegion(item.getAttribute('data-region-id'));
      }
    });
    this._dom.regionForm?.addEventListener('submit', (event) => {
      event.preventDefault();
      if (!this.model) {
        return;
      }
      const form = this._dom.regionForm;
      const requestedName = String(form.elements.name.value).trim();
      const regionId = nextAvailableIdentifier(
        requestedName,
        (this.model.regions || []).map((region) => region.region_id),
        'region'
      );
      const name = requestedName || `Region ${(this.model.regions || []).length + 1}`;
      this.applyCommand('add_region', { region_id: regionId, name, placement_ids: [] }).then((result) => {
        if (result) {
          form.reset();
          this._selectRegion(regionId);
        }
      });
    });
    this._dom.publishForm?.addEventListener('submit', (event) => {
      event.preventDefault();
      this.publish();
    });
  }

  _bindAuthoringEvents() {
    this._dom.undoBtn?.addEventListener('click', () => this.undo());
    this._dom.redoBtn?.addEventListener('click', () => this.redo());

    // Library drag starts on the row, not on the link into the Room Editor.
    this._dom.roomList?.addEventListener('pointerdown', (event) => {
      if (event.button !== 0 || event.target.closest('a')) {
        return;
      }
      const item = event.target.closest('[data-room-id]');
      if (!item || !this.model) {
        return;
      }
      const room = this.roomLibrary.find((r) => r.version_id === item.getAttribute('data-version-id'));
      if (!room || !Array.isArray(room.footprint) || !room.footprint.length) {
        return;
      }
      event.preventDefault();
      item.setAttribute('data-dragging', 'true');
      this._beginDrag({
        kind: 'place',
        roomId: room.room_id,
        versionId: room.version_id,
        footprint: room.footprint.map((h) => ({ q: Number(h.q), r: Number(h.r) })),
        anchor: { q: Number(room.footprint[0].q), r: Number(room.footprint[0].r) },
        rotation: 0,
        item,
        candidate: null,
      });
    });

    this._dom.metadataForm?.addEventListener('change', (event) => {
      const field = event.target.closest('[data-dungeon-editor-meta]');
      if (!field || !this.model) {
        return;
      }
      const key = field.getAttribute('data-dungeon-editor-meta');
      const integerField = ['depth', 'level_id', 'ceiling_height_ft'].includes(key);
      const value = ['level_id', 'ceiling_height_ft'].includes(key) ? Number(field.value)
        : key === 'depth' ? Number.parseInt(field.value, 10)
          : String(field.value);
      if (integerField && (!Number.isInteger(value) || (['level_id', 'ceiling_height_ft'].includes(key) && field.value.trim() === ''))) {
        this._setStatus(`${key === 'depth' ? 'Depth' : key === 'level_id' ? 'Level ID' : 'Ceiling height'} must be a whole number.`, 'error');
        this._renderMetadataForm();
        return;
      }
      const metadataField = ['map_context_id', 'world_id', 'level_id', 'ceiling_height_ft'].includes(key);
      const current = metadataField ? this.model.metadata?.[key] ?? '' : this.model[key];
      if (String(current) === String(value)) {
        return;
      }
      const changes = metadataField ? { metadata: { [key]: value } } : { [key]: value };
      this.applyCommand('set_dungeon_metadata', { changes }).then((result) => {
        if (!result) {
          this._renderMetadataForm();
        }
      });
    });

    [this._dom.inspectorBody, this._dom.selectionBar].forEach((el) => el?.addEventListener('click', (event) => {
      const button = event.target.closest('[data-inspector-action]');
      if (!button) {
        return;
      }
      this._runInspectorAction(button.getAttribute('data-inspector-action'));
    }));
    this._dom.inspectorBody?.addEventListener('change', (event) => {
      const field = event.target.closest('[data-inspector-field]');
      if (!field) {
        return;
      }
      this._runInspectorField(field.getAttribute('data-inspector-field'), field);
    });

    document.addEventListener('keydown', this._keydown);
    document.addEventListener('pointerdown', this._closeHexMenuOutside);
  }

  _onKeydown(event) {
    if (!this.model || this._busy) {
      return;
    }
    const target = event.target;
    if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT' || target.isContentEditable)) {
      return;
    }
    if (event.key === 'Escape' && this._linking) {
      event.preventDefault();
      this._cancelLinking('Linking cancelled.');
      return;
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z') {
      event.preventDefault();
      if (event.shiftKey) {
        this.redo();
      } else {
        this.undo();
      }
      return;
    }
    const placement = this._selectedPlacement();
    if (!placement) {
      return;
    }
    if (event.key === '[' || event.key === ']') {
      event.preventDefault();
      const delta = event.key === ']' ? 1 : 5;
      this.applyCommand('rotate_room_placement', {
        placement_id: placement.placement_id,
        rotation_steps: (placement.rotation_steps + delta) % 6,
      });
    } else if (event.key === 'Delete' || event.key === 'Backspace') {
      event.preventDefault();
      this.applyCommand('remove_room_placement', { placement_id: placement.placement_id });
    }
  }

  /**
   * True for a district's fixed ground layer.
   */
  _isDistrictGround(placementId) {
    if (this.model?.kind !== 'district') {
      return false;
    }
    const placement = (this.model.placements || []).find((p) => p.placement_id === placementId);
    return placement?.room?.room_type === 'street' || placement?.room?.size_category === 'district';
  }

  _selectedPlacement() {
    return (this.model?.placements || []).find((p) => p.placement_id === this.selectedPlacementId) || null;
  }

  _runInspectorAction(action) {
    if (action.startsWith('link-')) {
      this._runLinkAction(action);
      return;
    }
    if (action.startsWith('region-')) {
      this._runRegionAction(action);
      return;
    }
    const placement = this._selectedPlacement();
    if (!placement) {
      return;
    }
    switch (action) {
      case 'rotate-ccw':
        this.applyCommand('rotate_room_placement', { placement_id: placement.placement_id, rotation_steps: (placement.rotation_steps + 5) % 6 });
        break;
      case 'rotate-cw':
        this.applyCommand('rotate_room_placement', { placement_id: placement.placement_id, rotation_steps: (placement.rotation_steps + 1) % 6 });
        break;
      case 'toggle-entrance':
        this.applyCommand('set_placement_metadata', { placement_id: placement.placement_id, changes: { is_level_entrance: !placement.is_level_entrance } });
        break;
      case 'remove':
        this.applyCommand('remove_room_placement', { placement_id: placement.placement_id });
        break;
      case 'retarget': {
        const select = this._dom.inspectorBody?.querySelector('[data-inspector-field="version"]');
        const versionId = select?.value;
        if (versionId && versionId !== placement.version_id) {
          this.applyCommand('retarget_room_placement', { placement_id: placement.placement_id, version_id: versionId });
        }
        break;
      }
      default:
        break;
    }
  }

  _runInspectorField(field, input) {
    if (field.startsWith('link-')) {
      this._runLinkField(field, input);
      return;
    }
    if (field.startsWith('region-')) {
      this._runRegionField(field, input);
      return;
    }
    const placement = this._selectedPlacement();
    if (!placement) {
      return;
    }
    if (field === 'label') {
      const label = String(input.value).trim();
      if (label && label !== placement.label) {
        this.applyCommand('set_placement_metadata', { placement_id: placement.placement_id, changes: { label } });
      } else {
        input.value = placement.label;
      }
    } else if (field === 'tags') {
      const tags = Array.from(new Set(String(input.value).split(',').map((t) => t.trim()).filter(Boolean)));
      if (JSON.stringify(tags) !== JSON.stringify(placement.tags)) {
        this.applyCommand('set_placement_metadata', { placement_id: placement.placement_id, changes: { tags } });
      }
    }
  }

  // ---------------------------------------------------------------------------
  // Drag and drop (03-interface-design.md "Drag and drop")
  // ---------------------------------------------------------------------------

  _beginDrag(drag) {
    this._drag = drag;
    this.container.setAttribute('data-dragging', 'true');
    this.hexCanvas?.setPanEnabled(false);
    window.addEventListener('pointermove', this._windowMove);
    window.addEventListener('pointerup', this._windowUp);
    window.addEventListener('pointercancel', this._windowUp);
  }

  /**
   * Axial hex under a client-space pointer, or null when off-canvas.
   */
  _pointerToAxial(clientX, clientY) {
    const canvas = this._dom.canvasContainer?.querySelector('canvas');
    if (!canvas || !this.hexCanvas) {
      return null;
    }
    const rect = canvas.getBoundingClientRect();
    if (clientX < rect.left || clientX > rect.right || clientY < rect.top || clientY > rect.bottom) {
      return null;
    }
    const screen = this.hexCanvas?.app?.renderer?.screen;
    const scaleX = Number(screen?.width) > 0 ? Number(screen.width) / rect.width : 1;
    const scaleY = Number(screen?.height) > 0 ? Number(screen.height) / rect.height : 1;
    const axial = this.hexCanvas.globalToAxial(
      (clientX - rect.left) * scaleX,
      (clientY - rect.top) * scaleY,
    );
    if (!axial || !Number.isFinite(axial.q) || !Number.isFinite(axial.r)) {
      return null;
    }
    return { q: Math.round(axial.q), r: Math.round(axial.r) };
  }

  /**
   * Candidate origin for a drag: the hex under the pointer minus the anchor's
   * rotated room-local offset, so the grabbed hex stays under the cursor.
   */
  _candidateOrigin(drag, axial) {
    const rotated = transform.rotate(drag.anchor.q, drag.anchor.r, drag.rotation);
    return { q: axial.q - rotated.q, r: axial.r - rotated.r };
  }

  _ghostFor(drag, origin) {
    const spec = { origin, rotation_steps: drag.rotation };
    const hexes = drag.footprint.map((hex) => transform.toLevel(hex, spec));
    const candidateHexes = new Set(hexes.map((hex) => transform.hexKey(hex)));
    const occupancy = this.model?.occupancy || {};
    const own = drag.kind === 'move' ? drag.placementId : null;
    const valid = hexes.every((hex) => {
      const claimants = occupancy[transform.hexKey(hex)];
      return !Array.isArray(claimants) || claimants.every((id) => (
        id === own || this._isNestedWithPlacement(candidateHexes, id)
      ));
    });
    return { hexes, valid };
  }

  _placementHexes(placementId) {
    const placement = (this.model?.placements || []).find((candidate) => candidate.placement_id === placementId);
    if (!placement?.resolved) {
      return new Set();
    }
    return new Set((placement.room?.hexes || []).map((hex) => transform.hexKey(
      transform.toLevel(hex, placement),
    )));
  }

  _isNestedWithPlacement(candidateHexes, placementId) {
    const other = this._placementHexes(placementId);
    if (!candidateHexes.size || !other.size || candidateHexes.size === other.size) {
      return false;
    }
    const [smaller, larger] = candidateHexes.size < other.size
      ? [candidateHexes, other]
      : [other, candidateHexes];
    return [...smaller].every((key) => larger.has(key));
  }

  _onDragMove(event) {
    const drag = this._drag;
    if (!drag) {
      return;
    }
    const axial = this._pointerToAxial(event.clientX, event.clientY);
    if (!axial) {
      drag.candidate = null;
      this.bus.emit('map:ghost', null);
      return;
    }
    const origin = this._candidateOrigin(drag, axial);
    if (drag.candidate && drag.candidate.q === origin.q && drag.candidate.r === origin.r) {
      return;
    }
    drag.candidate = origin;
    this.bus.emit('map:ghost', this._ghostFor(drag, origin));
  }

  _onDragEnd(event) {
    const drag = this._drag;
    if (!drag) {
      return;
    }
    this._drag = null;
    this.container.removeAttribute('data-dragging');
    drag.item?.removeAttribute('data-dragging');
    this.hexCanvas?.setPanEnabled(true);
    window.removeEventListener('pointermove', this._windowMove);
    window.removeEventListener('pointerup', this._windowUp);
    window.removeEventListener('pointercancel', this._windowUp);
    this.bus.emit('map:ghost', null);

    if (event.type === 'pointercancel') {
      return;
    }
    // A press and release in place is a click, whatever the page did under
    // the pointer in between: it selects and never moves.
    const start = drag.kind === 'move' ? drag.startClient : null;
    if (start && Number.isFinite(start.x) && Number.isFinite(start.y)
      && Math.hypot(event.clientX - start.x, event.clientY - start.y) < 6) {
      this._selectPlacement(drag.placementId);
      return;
    }
    const axial = this._pointerToAxial(event.clientX, event.clientY);
    const origin = axial ? this._candidateOrigin(drag, axial) : drag.candidate;
    if (!origin) {
      return;
    }
    if (drag.kind === 'place') {
      this.applyCommand('place_room', {
        room_id: drag.roomId,
        version_id: drag.versionId,
        origin,
        rotation_steps: 0,
      }).then((result) => {
        if (result?.placement_id) {
          this._selectPlacement(result.placement_id);
        }
      });
      return;
    }
    if (origin.q === drag.origin.q && origin.r === drag.origin.r) {
      this._selectPlacement(drag.placementId);
      return;
    }
    this.applyCommand('move_room_placement', { placement_id: drag.placementId, origin });
  }

  _setAuthorDrawerOpen(open) {
    if (this._dom.authorDrawer) {
      this._dom.authorDrawer.hidden = Boolean(this._dom.authorDrawerToggle) && !open;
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
    this._dom.gmSend?.addEventListener('click', (event) => {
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
    this._dom.generateBtn?.addEventListener('click', () => this._generateDungeonLayout());
    this._dom.regenerateDistrictBtn?.addEventListener('click', () => this._regenerateDistrictGround());
    this._dom.regenerationOverlay?.addEventListener('contextmenu', (event) => event.preventDefault());
    this._dom.reviewGeneratedPlanBtn?.addEventListener('click', () => {
      this._dom.gmPlan?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      this._dom.gmPlan?.querySelector('button')?.focus?.({ preventScroll: true });
    });

    this._setGmState('Load or create a dungeon to ground the assistant.');
  }

  _toggleDisclosure(button, body) {
    const open = button.getAttribute('aria-expanded') === 'true';
    button.setAttribute('aria-expanded', open ? 'false' : 'true');
    if (body) {
      body.hidden = open;
    }
  }

  // ---------------------------------------------------------------------------
  // Canvas
  // ---------------------------------------------------------------------------

  async _loadTerrainTextures() {
    await this._syncMapTerrainScene();
  }

  /**
   * Build the shared dungeon map scene from the current model and push its
   * terrain textures onto HexCanvas through MapController.
   *
   * Never throws: scene/asset refresh failures are logged and leave the
   * canvas untouched. Stale runs are discarded whenever the model or draft
   * changes or another sync starts.
   */
  async _syncMapTerrainScene() {
    const draft = this.draft;
    const model = this.model;
    const hexCanvas = this.hexCanvas;
    if (!model || !hexCanvas) {
      return;
    }
    if (typeof hexCanvas.setTerrainTextures !== 'function') {
      return;
    }
    const contextId = String(model.draft_id || model.dungeon_id || '').trim();
    if (!contextId) {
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
        console.warn('[DungeonEditor] map scene dispose failed', error);
      }
    }
    if (serial !== this._mapSyncSerial || this.model !== model || this.draft !== draft) {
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
      const rawRevision = Number(model?.revision ?? draft?.revision);
      const revision = Number.isInteger(rawRevision) && rawRevision >= 0 ? rawRevision : 0;
      const rawCampaign = Number(model?.campaign_id ?? draft?.campaign_id ?? 0);
      const campaignId = Number.isInteger(rawCampaign) && rawCampaign >= 0 ? rawCampaign : 0;
      const viewportWidth = Number(host?.clientWidth);
      const viewportHeight = Number(host?.clientHeight);
      const mountSettings = {
        canvasDungeon: model,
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
      const adapter = new DungeonEditorSurfaceAdapter();
      controller = new MapController(adapter, {
        assetClient: this._mapAssetClient,
        canvasBus: this.bus,
        canvasFactory: () => hexCanvas,
      });
      await controller.init(host, mountSettings);
    }
    catch (error) {
      console.warn('[DungeonEditor] map scene initialization failed', error);
      return;
    }
    if (serial !== this._mapSyncSerial || this.model !== model || this.draft !== draft) {
      try {
        await controller.dispose();
      }
      catch (error) {
        console.warn('[DungeonEditor] stale map controller dispose failed', error);
      }
      return;
    }
    this.mapController = controller;

    try {
      await controller.refreshAssets();
    }
    catch (error) {
      console.warn('[DungeonEditor] map asset refresh failed', error);
    }
    if (serial !== this._mapSyncSerial || this.model !== model || this.draft !== draft || this.mapController !== controller) {
      return;
    }
    try {
      await controller.applyTerrainTextures(hexCanvas);
    }
    catch (error) {
      console.warn('[DungeonEditor] terrain texture sync failed', error);
    }
  }

  _initCanvas() {
    if (!this._dom.canvasContainer) {
      return;
    }
    this.hexCanvas = new HexCanvas(this._dom.canvasContainer, this.bus, {
      hexSize: 24,
      minZoom: 0.01,
      showGrid: true,
      showHexIndicators: false,
    });
    this.hexCanvas.init();
    this.hexCanvas.setPanEnabled(false);
    this.bus.on('canvas:hex-clicked', ({ q, r, button, clientX, clientY }) => this._handleHexClick(q, r, button, clientX, clientY));
    this.bus.on('canvas:port-clicked', (port) => this._handlePortClick(port));
    this.bus.on('canvas:port-released', (port) => {
      const key = `${port.placementId}:${port.portId}`;
      const level = this._linking && !this._linking.to && this._linking.legal.has(key)
        ? this._levelPorts().find((p) => p.key === key)
        : null;
      if (level) {
        this._chooseLinkTarget(level);
      }
    });
    this.bus.on('canvas:hex-released', ({ q, r }) => {
      if (this._linking && !this._linking.to) {
        this._linkToHex(Number(q), Number(r));
      }
    });
    this.bus.on('canvas:grid-rendered', ({ mapSerial } = {}) => {
      this._hexSaveTrace('canvas-grid-rendered', {
        mapSerial,
        pendingTraceTargets: this._hexSaveTraceTargets.size,
        modelRevision: this.model?.revision ?? null,
      });
    });
    window.addEventListener('pointermove', this._linkMove);

    if (typeof ResizeObserver !== 'undefined') {
      this._resizeObserver = new ResizeObserver(() => {
        window.requestAnimationFrame(() => {
          this.hexCanvas?.resizeToContainer();
          this._fitMapToView();
        });
      });
      this._resizeObserver.observe(this._dom.canvasContainer);
    }
  }

  _handleHexClick(q, r, button = 0, clientX = null, clientY = null) {
    if (button === 2) {
      this._openHexProperties(Number(q), Number(r), clientX, clientY);
      return;
    }
    if (button !== 0 || this._pan) return;
    if (this._linking) {
      if (this._linking.to || !this._linkToHex(Number(q), Number(r))) {
        this._cancelLinking('Linking cancelled.');
      }
      return;
    }
    const axial = { q: Number(q), r: Number(r) };
    const claimants = this.model?.occupancy?.[transform.hexKey(axial)];
    if (!Array.isArray(claimants) || !claimants.length) {
      return;
    }
    // Pick the smallest nested room on top, and only select its ground
    // container when no room covers the hex.
    const nested = claimants.filter((id) => !this._isDistrictGround(id));
    const pickable = (nested.length ? nested : claimants)
      .slice()
      .sort((a, b) => this._placementHexes(a).size - this._placementHexes(b).size);
    const placementId = pickable.includes(this.selectedPlacementId) ? this.selectedPlacementId : pickable[0];
    this._selectPlacement(placementId);
    const placement = this._selectedPlacement();
    // The street is the ground the buildings stand on; it never moves.
    if (button !== 0 || this._busy || !placement?.resolved || this._drag || this._isDistrictGround(placement.placement_id)) {
      return;
    }
    // Anchor = the grabbed hex in room-local space, so it tracks the cursor.
    const spec = { origin: placement.origin, rotation_steps: placement.rotation_steps };
    const anchor = transform.toRoomLocal(axial, spec);
    this._beginDrag({
      kind: 'move',
      placementId: placement.placement_id,
      origin: { ...placement.origin },
      rotation: placement.rotation_steps,
      footprint: placement.room.hexes.map((h) => ({ q: h.q, r: h.r })),
      anchor,
      item: null,
      candidate: null,
      startClient: { x: clientX, y: clientY },
    });
  }

  _closeHexMenuOutside = (event) => {
    if (this._hexMenu && !this._hexMenu.contains(event.target)) {
      this._closeHexMenu();
    }
  };

  _closeHexMenu() {
    this._hexMenu?.remove();
    this._hexMenu = null;
    this.hexCanvas?.clearMovementBandOverlay();
  }

  _openHexProperties(q, r, clientX, clientY) {
    this._openHexSelectionProperties([{ q: Number(q), r: Number(r) }], clientX, clientY);
  }

  _hexEditTarget(axial) {
    const claimants = this.model?.occupancy?.[transform.hexKey(axial)];
    if (!Array.isArray(claimants) || claimants.length === 0) {
      if (this.model?.kind === 'district' && Array.isArray(this.model?.base_hexes)) {
        const baseHex = this.model.base_hexes.find((hex) => (
          Number(hex?.q) === Number(axial.q)
          && Number(hex?.r) === Number(axial.r)
        ));
        if (baseHex) {
          return {
            placement: {
              placement_id: '',
              room_id: 'district-base',
              origin: { q: 0, r: 0 },
              rotation_steps: 0,
              resolved: true,
              room: {
                name: 'District wall',
                hexes: this.model.base_hexes,
              },
            },
            local: { q: Number(axial.q), r: Number(axial.r) },
            roomHex: baseHex,
            axial,
          };
        }
      }
      return null;
    }
    const nested = claimants.filter((id) => !this._isDistrictGround(id));
    const placementId = (nested.length ? nested : claimants)
      .slice()
      .sort((a, b) => this._placementHexes(a).size - this._placementHexes(b).size)[0];
    const placement = (this.model.placements || []).find((row) => row.placement_id === placementId);
    if (!placement?.resolved) return null;
    const local = transform.toRoomLocal(axial, {
      origin: placement.origin,
      rotation_steps: placement.rotation_steps,
    });
    const roomHex = (placement.room.hexes || [])
      .find((hex) => transform.hexKey(hex) === transform.hexKey(local));
    return roomHex ? { placement, local, roomHex, axial } : null;
  }

  _openHexSelectionProperties(selection, clientX, clientY) {
    this._closeHexMenu();
    if (!this.model) return;
    const targets = Array.from(new Map(selection.map((hex) => [
      transform.hexKey(hex),
      this._hexEditTarget(hex),
    ])).values()).filter(Boolean);
    if (targets.length === 0) {
      if (selection.length && selection.every((hex) => this._isDistrictContextHex(hex))) {
        this._setStatus('Adjacent district context is read-only.', 'info');
      } else {
        this._setStatus('No canonical room owns the selected hexes.', 'warning');
      }
      return;
    }
    this.hexCanvas.renderMovementBandOverlay({
      step: targets.map((target) => target.axial),
    });
    const { placement, local, roomHex } = targets[0];

    const menu = makeEl('div', 'dungeon-editor__hex-menu');
    menu.setAttribute('role', 'dialog');
    menu.setAttribute('aria-label', `Edit ${targets.length} hex${targets.length === 1 ? '' : 'es'}`);
    const title = makeEl('strong', 'dungeon-editor__hex-menu-title',
      targets.length === 1
        ? `Hex (${targets[0].axial.q}, ${targets[0].axial.r})`
        : `${targets.length} hexes selected`);
    const roomLabel = makeEl('small', null, `${placement.room.name || placement.room_id} · room-local (${local.q}, ${local.r})`);
    const form = document.createElement('form');
    const terrainLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    terrainLabel.appendChild(makeEl('span', null, 'Terrain'));
    const terrain = document.createElement('select');
    TERRAIN_TYPES.forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = formatTerrainLabel(value);
      option.selected = value === roomHex.terrain_type;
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
    elevation.value = String(Number(roomHex.elevation_ft || 0));
    elevationLabel.appendChild(elevation);

    const lightingLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    lightingLabel.appendChild(makeEl('span', null, 'Lighting'));
    const lighting = document.createElement('select');
    LIGHTING_LEVELS.forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = value.replace(/_/g, ' ');
      option.selected = value === (roomHex.lighting || 'bright_light');
      lighting.appendChild(option);
    });
    lightingLabel.appendChild(lighting);

    const itemLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    itemLabel.appendChild(makeEl('span', null, 'Storyline item'));
    const itemSelect = document.createElement('select');
    const unplaced = document.createElement('option');
    unplaced.value = '';
    unplaced.textContent = '(Unplaced)';
    itemSelect.appendChild(unplaced);

    const targetAxial = targets[0]?.axial || { q: Number(q), r: Number(r) };
    const projectedItemIds = new Set(
      (Array.isArray(this.model?.storyline_items) ? this.model.storyline_items : [])
        .filter((item) => Number(item?.q) === Number(targetAxial.q)
          && Number(item?.r) === Number(targetAxial.r))
        .map((item) => String(item?.item_id || '').trim())
        .filter(Boolean),
    );
    const projectedTargetItems = (Array.isArray(this.model?.storyline_items) ? this.model.storyline_items : [])
      .filter((item) => projectedItemIds.has(String(item?.item_id || '').trim()));
    const targetH3 = String(projectedTargetItems[0]?.h3_index || '').toLowerCase();
    const storylineCatalog = this.settings.storylineItems || {};
    const storylineItems = (Array.isArray(storylineCatalog.items) ? storylineCatalog.items : [])
      .slice()
      .sort((a, b) => {
        const aUnplaced = String(a?.placement_label || '(Unplaced)').trim() === '(Unplaced)';
        const bUnplaced = String(b?.placement_label || '(Unplaced)').trim() === '(Unplaced)';
        if (aUnplaced !== bUnplaced) return aUnplaced ? -1 : 1;
        return String(a?.name || a?.item_id || '').localeCompare(String(b?.name || b?.item_id || ''));
      });
    storylineItems.forEach((item) => {
      const itemId = String(item.item_id || '').trim();
      if (!itemId) return;
      const name = String(item.name || itemId).trim();
      const placement = String(item.placement_label || '(Unplaced)').trim();
      const option = document.createElement('option');
      option.value = itemId;
      option.textContent = `${name} — ${placement}`;
      if (projectedItemIds.has(itemId)) {
        option.selected = true;
      }
      itemSelect.appendChild(option);
    });
    itemSelect.dataset.initialItemId = itemSelect.value;
    itemLabel.appendChild(itemSelect);
    if (targetH3) {
      itemLabel.appendChild(makeEl('small', 'dungeon-editor__hex-menu-note', `R14 H3: ${targetH3}`));
    }

    const actorLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
    actorLabel.appendChild(makeEl('span', null, 'Storyline actor'));
    const actorSelect = document.createElement('select');
    actorSelect.className = 'dungeon-editor__hex-menu-select';
    const actorUnplaced = document.createElement('option');
    actorUnplaced.value = '';
    actorUnplaced.textContent = '(Unplaced)';
    actorSelect.appendChild(actorUnplaced);
    const projectedActorIds = new Set(
      (Array.isArray(this.model?.storyline_actors) ? this.model.storyline_actors : [])
        .filter((actor) => Number(actor?.q) === Number(targetAxial.q)
          && Number(actor?.r) === Number(targetAxial.r))
        .map((actor) => String(actor?.actor_id || '').trim())
        .filter(Boolean),
    );
    const actorCatalog = this.settings.storylineActors || {};
    (Array.isArray(actorCatalog.actors) ? actorCatalog.actors : [])
      .slice()
      .sort((a, b) => String(a?.name || a?.actor_id || '').localeCompare(String(b?.name || b?.actor_id || '')))
      .forEach((actor) => {
        const actorId = String(actor?.actor_id || '').trim();
        if (!actorId) return;
        const option = document.createElement('option');
        option.value = actorId;
        option.textContent = `${String(actor.name || actorId)} — ${String(actor.placement_label || '(Unplaced)')}`;
        if (projectedActorIds.has(actorId)) option.selected = true;
        actorSelect.appendChild(option);
      });
    actorSelect.dataset.initialActorId = actorSelect.value;
    actorLabel.appendChild(actorSelect);

    let startLocationLabel = null;
    let startLocationToggle = null;
    let startLocationAlready = false;
    if (this.model?.kind === 'district') {
      const targetAxialForStart = targets[0]?.axial || { q: local.q, r: local.r };
      const currentStart = this.model?.start_location || null;
      startLocationAlready = Boolean(currentStart
        && Number(currentStart.q) === Number(targetAxialForStart.q)
        && Number(currentStart.r) === Number(targetAxialForStart.r));
      startLocationLabel = makeEl('label', 'dungeon-editor__hex-menu-field');
      const caption = makeEl('span', null, 'Campaign start location');
      startLocationLabel.appendChild(caption);
      if (targets.length === 1) {
        startLocationToggle = document.createElement('input');
        startLocationToggle.type = 'checkbox';
        startLocationToggle.checked = startLocationAlready;
        startLocationToggle.disabled = startLocationAlready;
        startLocationLabel.appendChild(startLocationToggle);
        if (startLocationAlready) {
          startLocationLabel.appendChild(makeEl('small', 'dungeon-editor__hex-menu-note',
            'This hex is the current campaign start location.'));
        }
        else if (currentStart?.tactical_hex_id) {
          startLocationLabel.appendChild(makeEl('small', 'dungeon-editor__hex-menu-note',
            `Current: ${currentStart.tactical_hex_id}`));
        }
      }
      else {
        startLocationLabel.appendChild(makeEl('small', 'dungeon-editor__hex-menu-note',
          'Select a single hex to set the campaign start location.'));
      }
    }

    const note = makeEl('small', 'dungeon-editor__hex-menu-note',
      'Edits stay in this district draft and are applied when the district is published.');
    const actions = makeEl('div', 'dungeon-editor__hex-menu-actions');
    const cancel = makeEl('button', 'btn btn-secondary btn-sm', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', () => this._closeHexMenu());
    const save = makeEl('button', 'btn btn-primary btn-sm', 'Save hex');
    save.type = 'submit';
    actions.append(cancel, save);
    form.append(terrainLabel, elevationLabel, lightingLabel, itemLabel, actorLabel);
    if (startLocationLabel) {
      form.append(startLocationLabel);
    }
    form.append(note, actions);
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const elevationValue = Number(elevation.value);
      if (!Number.isInteger(elevationValue) || elevationValue < -20 || elevationValue > 20) {
        this._setStatus('Elevation must be a whole number from -20 to 20.', 'error');
        return;
      }
      await this._waitForHexSaveQueue();
      let itemPlacementChanged = false;
      if (startLocationToggle && startLocationToggle.checked && !startLocationAlready) {
        const target = targets[0];
        save.disabled = true;
        save.textContent = 'Saving…';
        this._setStatus('Setting the campaign start location…', 'info');
        const result = await this.applyCommand('set_storyline_start_location', {
          placement_id: target.placement.placement_id,
          q: target.local.q,
          r: target.local.r,
        });
        if (!result) {
          save.disabled = false;
          save.textContent = 'Save hex';
          return;
        }
        this._setStatus('Campaign start location set.', 'success');
      }
      const selectedItemId = String(itemSelect.value || '').trim();
      const initialItemId = String(itemSelect.dataset.initialItemId || '').trim();
      if (selectedItemId !== initialItemId) {
        if (!selectedItemId) {
          this._setStatus('The (Unplaced) option cannot clear or remove an item placement here.', 'error');
          return;
        }
        const storylineCatalog = this.settings.storylineItems || {};
        const storylineDraftId = String(this.settings.selectedStorylineDraftId || '').trim();
        const storylineRevision = Number(storylineCatalog.revision || 0);
        if (!storylineDraftId) {
          this._setStatus('A storyline draft is required to place items.', 'error');
          return;
        }
        const target = targets[0];
        save.disabled = true;
        save.textContent = 'Saving…';
        this._setStatus('Saving storyline item placement to the district and storyline drafts…', 'info');
        const result = await this.applyCommand('set_storyline_item_location', {
          storyline_draft_id: storylineDraftId,
          storyline_revision: storylineRevision,
          item_id: selectedItemId,
          placement_id: target.placement.placement_id,
          q: target.local.q,
          r: target.local.r,
        });
        if (!result) {
          save.disabled = false;
          save.textContent = 'Save hex';
          return;
        }
        itemPlacementChanged = true;
        this._setStatus('Saved storyline item placement to the district and storyline drafts.', 'success');
        const placedItem = (Array.isArray(result?.model?.storyline_items) ? result.model.storyline_items : [])
          .find((item) => String(item?.item_id || '').trim() === selectedItemId);
        const targetH3 = String(placedItem?.h3_index || '').toLowerCase();
        const localItems = Array.isArray(storylineCatalog.items) ? storylineCatalog.items : [];
        localItems.forEach((item) => {
          if (!item || typeof item !== 'object') return;
          const itemId = String(item.item_id || '').trim();
          if (itemId === selectedItemId) {
            item.storyline_location_h3 = targetH3 || null;
            item.inventory_actor_id = null;
            item.storage_object_id = null;
            item.placement_label = targetH3 ? `Hex — ${targetH3}` : '(Unplaced)';
          }
          else if (itemId && String(item.storyline_location_h3 || '').toLowerCase() === targetH3) {
            item.storyline_location_h3 = null;
            item.placement_label = '(Unplaced)';
          }
        });
        storylineCatalog.revision = Number(storylineCatalog.revision || 0) + 1;
        this.settings.storylineItems = storylineCatalog;
      }
      const selectedActorId = String(actorSelect.value || '').trim();
      const initialActorId = String(actorSelect.dataset.initialActorId || '').trim();
      if (selectedActorId !== initialActorId) {
        if (!selectedActorId) {
          this._setStatus('The (Unplaced) option cannot clear or remove an actor placement here.', 'error');
          return;
        }
        const storylineCatalog = this.settings.storylineActors || {};
        const storylineDraftId = String(this.settings.selectedStorylineDraftId || '').trim();
        const storylineRevision = Number(storylineCatalog.revision || 0);
        if (!storylineDraftId) {
          this._setStatus('A storyline draft is required to place actors.', 'error');
          return;
        }
        const target = targets[0];
        save.disabled = true;
        save.textContent = 'Saving…';
        this._setStatus('Saving storyline actor placement…', 'info');
        const result = await this.applyCommand('set_storyline_actor_location', {
          storyline_draft_id: storylineDraftId,
          storyline_revision: storylineRevision,
          actor_id: selectedActorId,
          placement_id: target.placement.placement_id,
          q: target.local.q,
          r: target.local.r,
        });
        if (!result) {
          save.disabled = false;
          save.textContent = 'Save hex';
          return;
        }
        const actorCatalog = this.settings.storylineActors || {};
        const localActors = Array.isArray(actorCatalog.actors) ? actorCatalog.actors : [];
        const targetH3 = String(
          (Array.isArray(result?.model?.storyline_actors) ? result.model.storyline_actors : [])
            .find((actor) => String(actor?.actor_id || '').trim() === selectedActorId)?.h3_index || '',
        ).toLowerCase();
        localActors.forEach((actor) => {
          if (!actor || typeof actor !== 'object') return;
          const actorId = String(actor.actor_id || '').trim();
          if (actorId === selectedActorId) {
            actor.storyline_location_h3 = targetH3 || null;
            actor.placement_label = targetH3 ? `Hex — ${targetH3}` : '(Unplaced)';
          }
        });
        actorCatalog.revision = Number(actorCatalog.revision || 0) + 1;
        this.settings.storylineActors = actorCatalog;
        this._setStatus('Saved storyline actor placement.', 'success');
      }
      const changes = {
        terrain_type: terrain.value,
        elevation_ft: elevationValue,
        lighting: lighting.value,
      };
      const pending = targets.flatMap((target) => {
        if (changes.terrain_type === target.roomHex.terrain_type
          && changes.elevation_ft === Number(target.roomHex.elevation_ft || 0)
          && changes.lighting === (target.roomHex.lighting || 'bright_light')) {
          return [];
        }
        return [{
          args: {
            placement_id: target.placement.placement_id,
            q: target.local.q,
            r: target.local.r,
            ...changes,
          },
          axial: target.axial,
        }];
      });
      if (pending.length === 0) {
        this._closeHexMenu();
        const startChanged = Boolean(startLocationToggle && startLocationToggle.checked && !startLocationAlready);
        this._setStatus(startChanged
          ? 'Campaign start location set.'
          : (itemPlacementChanged ? 'Storyline item placement applied.' : 'No hex properties changed.'), 'info');
        return;
      }
      this._hexSaveTrace('selection-submit', {
        selectedCount: targets.length,
        changedCount: pending.length,
        changes,
      });
      this._closeHexMenu();
      this._queueHexEdits(pending);
    });
    menu.append(title, roomLabel, form);
    document.body.appendChild(menu);
    this._hexMenu = menu;
    const width = 320;
    const x = Number.isFinite(clientX) ? clientX : window.innerWidth / 2;
    const y = Number.isFinite(clientY) ? clientY : window.innerHeight / 2;
    menu.style.left = `${Math.max(8, Math.min(window.innerWidth - width - 8, x + 8))}px`;
    menu.style.top = `${Math.max(8, Math.min(window.innerHeight - menu.offsetHeight - 8, y + 8))}px`;
    terrain.focus();
  }

  _queueHexEdits(items) {
    if (!Array.isArray(items) || items.length === 0) {
      return;
    }
    const queued = items.map(({ args, axial }) => {
      const key = `${args.placement_id}:${Number(args.q)}:${Number(args.r)}`;
      this._hexSaveTraceTargets.set(key, {
        placementId: String(args.placement_id),
        q: Number(args.q),
        r: Number(args.r),
        desired: {
          terrain_type: args.terrain_type ?? null,
          elevation_ft: args.elevation_ft ?? null,
          lighting: args.lighting ?? null,
        },
        queuedAt: Date.now(),
      });
      return { args, axial, attempts: 0 };
    });
    this._hexSaveQueue.push(...queued);
    this._hexSaveTrace('queue-add', {
      count: queued.length,
      queueLength: this._hexSaveQueue.length,
      hexes: queued.map((item) => item.axial),
    });
    this._applyOptimisticHexEdits(queued);
    this._setStatus(`Updated ${queued.length} hex${queued.length === 1 ? '' : 'es'} locally; saving the batch in the background…`, 'info');
    this._drainHexSaveQueue();
  }

  _applyOptimisticHexEdits(items) {
    if (!this.model) {
      return;
    }
    let changed = 0;
    items.forEach(({ args }) => {
      const placement = (this.model.placements || [])
        .find((candidate) => candidate?.placement_id === args.placement_id);
      const hex = (placement?.room?.hexes || [])
        .find((candidate) => Number(candidate.q) === Number(args.q)
          && Number(candidate.r) === Number(args.r));
      if (!hex) return;
      ['terrain_type', 'elevation_ft', 'lighting'].forEach((field) => {
        if (args[field] !== undefined && args[field] !== null) {
          hex[field] = args[field];
        }
      });
      changed += 1;
    });
    this._hexSaveTrace('optimistic-map-update', {
      count: items.length,
      matched: changed,
      revision: this.model.revision ?? null,
    });
    if (changed > 0) {
      this._emitMap();
    }
  }

  async _drainHexSaveQueue() {
    if (this._hexSaveRunning || this._hexSaveQueue.length === 0) return;
    if (this._busy) {
      window.setTimeout(() => this._drainHexSaveQueue(), 100);
      return;
    }
    this._hexSaveRunning = true;
    const batch = this._hexSaveQueue.splice(0);
    const batchDraftId = String(this.draft?.draft_id || '');
    const promotingPublishedDraft = !batchDraftId || this.draft?.status === 'published';
    let targetDraftId = batchDraftId;
    const expectedRevision = Number(this.model?.revision ?? this.draft?.revision ?? 0);
    this._hexSaveTrace('request-start', {
      draftId: batchDraftId,
      count: batch.length,
      hexes: batch.map((item) => item.axial),
      expectedRevision,
      attempt: Math.max(...batch.map((item) => item.attempts)),
      remainingQueue: 0,
    });
    try {
      if (!await this._ensureMutableDraft()) {
        throw new Error('The district draft is not editable.');
      }
      const activeDraftId = String(this.draft?.draft_id || '');
      const draftScopeChanged = activeDraftId !== batchDraftId;
      if (draftScopeChanged && !(promotingPublishedDraft && activeDraftId)) {
        this._clearTraceTargetsForBatch(batch);
        return;
      }
      targetDraftId = activeDraftId;
      let revision = draftScopeChanged
        ? Number(this.model?.revision ?? this.draft?.revision ?? 0)
        : expectedRevision;
      const commands = batch.map(({ args }) => {
        const command = {
          command_id: crypto.randomUUID(),
          expected_revision: revision,
          type: 'set_district_hex_properties',
          payload: {
            placement_id: args.placement_id,
            q: Number(args.q),
            r: Number(args.r),
            changes: {
              ...(args.terrain_type !== undefined ? { terrain_type: args.terrain_type } : {}),
              ...(args.elevation_ft !== undefined ? { elevation_ft: Number(args.elevation_ft) } : {}),
              ...(args.lighting !== undefined ? { lighting: args.lighting } : {}),
            },
          },
          issued_at: new Date().toISOString(),
        };
        revision++;
        return command;
      });
      if (String(this.draft?.draft_id || '') !== targetDraftId) {
        this._clearTraceTargetsForBatch(batch);
        return;
      }
      const response = await this._postJson(this._draftUrl('command'), { commands });
      if (String(this.draft?.draft_id || '') !== targetDraftId) {
        this._clearTraceTargetsForBatch(batch);
        return;
      }
      const result = response.data;
      this.draft = result.draft;
      this._setModel(result.model, { preserveViewport: true });
      this._hexSaveTrace('request-result', {
        count: batch.length,
        succeeded: true,
        succeededCount: batch.length,
        finalRevision: result.result_revision ?? this.model?.revision ?? null,
        currentModelRevision: this.model?.revision ?? null,
        error: null,
      });
      this._clearTraceTargetsForBatch(batch);
      this._setStatus(`Saved ${batch.length} hex edit${batch.length === 1 ? '' : 's'}.`, 'success');
    } catch (error) {
      this._clearTraceTargetsForBatch(batch);
      if (targetDraftId && String(this.draft?.draft_id || '') !== targetDraftId) {
        return;
      }
      let droppedCount = 0;
      if (this._isDraftStateConflictError(error)) {
        const dropped = this._hexSaveQueue.splice(0);
        droppedCount = dropped.length;
        if (droppedCount > 0) {
          this._clearTraceTargetsForBatch(dropped);
        }
        await this.refresh().catch(() => {});
      }
      const droppedNote = droppedCount > 0
        ? ` ${droppedCount} queued hex edit${droppedCount === 1 ? '' : 's'} discarded to prevent a retry loop.`
        : '';
      const message = `Hex batch save failed: ${this._draftStateErrorMessage(error, 'unknown error')}${droppedNote}`;
      this._setStatus(message, 'error');
      this._appendGmMessage('error', message);
    } finally {
      this._hexSaveRunning = false;
      this._hexSaveTrace('request-finished', {
        count: batch.length,
        queueLength: this._hexSaveQueue.length,
        modelRevision: this.model?.revision ?? null,
      });
      if (this._hexSaveQueue.length > 0) {
        this._setStatus(`${this._hexSaveQueue.length} newer hex edit(s) still queued.`, 'info');
        window.setTimeout(() => this._drainHexSaveQueue(), 0);
      }
    }
  }

  async _waitForHexSaveQueue() {
    const startedAt = Date.now();
    while (this._hexSaveRunning || this._hexSaveQueue.length > 0) {
      if (Date.now() - startedAt > 120000) {
        throw new Error('Hex edits are still syncing. Wait for the background save to finish, then publish again.');
      }
      await new Promise((resolve) => window.setTimeout(resolve, 100));
    }
  }

  _hexSaveTrace(stage, detail = {}) {
    console.info('[DungeonEditorShell:hex-edit]', stage, {
      at: new Date().toISOString(),
      draftId: this.draft?.draft_id || null,
      ...detail,
    });
  }

  _logHexReadModel(model) {
    if (this._hexSaveTraceTargets.size === 0 || !model) {
      return;
    }
    const results = [];
    for (const [key, target] of this._hexSaveTraceTargets) {
      const placement = (model.placements || [])
        .find((candidate) => candidate?.placement_id === target.placementId);
      const hex = (placement?.room?.hexes || [])
        .find((candidate) => Number(candidate.q) === target.q && Number(candidate.r) === target.r);
      const actual = hex
        ? {
            terrain_type: hex.terrain_type ?? null,
            elevation_ft: hex.elevation_ft ?? null,
            lighting: hex.lighting ?? null,
          }
        : null;
      const matched = actual && Object.entries(target.desired).every(([field, value]) => (
        value === null || actual[field] === value
      ));
      results.push({
        target: key,
        desired: target.desired,
        actual,
        matched,
      });
      if (matched) {
        this._hexSaveTraceTargets.delete(key);
      }
    }
    this._hexSaveTrace('read-model-projected', {
      revision: model.revision ?? null,
      checked: results.length,
      matched: results.filter((row) => row.matched).length,
      pending: results.filter((row) => !row.matched).length,
      samples: results.filter((row) => !row.matched).concat(
        results.filter((row) => row.matched),
      ).slice(0, 8),
    });
  }

  _overlayPendingHexEdits(model) {
    if (this._hexSaveTraceTargets.size === 0 || !model) {
      return;
    }
    let overlaid = 0;
    for (const target of this._hexSaveTraceTargets.values()) {
      const placement = (model.placements || [])
        .find((candidate) => candidate?.placement_id === target.placementId);
      const hex = (placement?.room?.hexes || [])
        .find((candidate) => Number(candidate.q) === target.q && Number(candidate.r) === target.r);
      if (!hex) continue;
      Object.entries(target.desired).forEach(([field, value]) => {
        if (value !== null) {
          hex[field] = value;
        }
      });
      overlaid += 1;
    }
    this._hexSaveTrace('pending-local-overlay', {
      overlaid,
      pendingTraceTargets: this._hexSaveTraceTargets.size,
      revision: model.revision ?? null,
    });
  }

  _clearTraceTargetsForBatch(batch) {
    batch.forEach(({ args }) => {
      const key = `${args.placement_id}:${Number(args.q)}:${Number(args.r)}`;
      const target = this._hexSaveTraceTargets.get(key);
      if (!target) return;
      const sameDesired = Object.entries(target.desired).every(([field, value]) => (
        value === (args[field] ?? null)
      ));
      if (sameDesired) {
        this._hexSaveTraceTargets.delete(key);
      }
    });
  }

  _prepareDistrictContext(model) {
    if (!this._dom.districtContext) return;
    if (!model || model.kind !== 'district' || !model.draft_id) {
      this._districtContextRequest += 1;
      this._districtContext = null;
      this._districtContextKey = '';
      this._districtContextLoading = false;
      this._districtContextError = '';
      this._districtContextVisible = null;
      this._renderDistrictContext();
      return;
    }
    const worldId = String(model.metadata?.world_id ?? '');
    const levelId = String(model.metadata?.level_id ?? '');
    const key = `${model.draft_id}|${worldId}|${levelId}|${String(model.district_tuple || '')}`;
    if (key === this._districtContextKey) {
      this._renderDistrictContext();
      return;
    }
    this._districtContextKey = key;
    this._districtContext = null;
    this._districtContextVisible = null;
    this._districtContextError = '';
    this._districtContextLoading = true;
    this._renderDistrictContext();
    this._loadDistrictContext(key, String(model.draft_id));
  }

  async _loadDistrictContext(key, draftId) {
    const template = String(this.urls.districtContext || '');
    if (!template) {
      this._districtContextLoading = false;
      this._districtContextError = 'Adjacent district context URL is unavailable.';
      this._renderDistrictContext();
      return;
    }
    const request = ++this._districtContextRequest;
    try {
      const response = await this._getJson(
        template.replace('{draft_id}', encodeURIComponent(draftId)),
      );
      if (request !== this._districtContextRequest || key !== this._districtContextKey) {
        return;
      }
      const data = response?.data && Array.isArray(response.data.contexts)
        ? response.data
        : { contexts: [] };
      this._districtContext = data;
      this._districtContextVisible = new Set(
        data.contexts
          .filter((context) => !context?.error && Array.isArray(context?.base_hexes) && context.base_hexes.length)
          .map((context) => String(context.dungeon_id)),
      );
      this._districtContextLoading = false;
      this._districtContextError = '';
    } catch (error) {
      if (request !== this._districtContextRequest || key !== this._districtContextKey) {
        return;
      }
      this._districtContextLoading = false;
      this._districtContextError = error?.message
        ? String(error.message)
        : 'Unable to load adjacent same-level districts.';
    }
    this._renderDistrictContext();
    this._emitMap();
  }

  _visibleDistrictContexts() {
    if (this.model?.kind !== 'district' || !this._districtContext) {
      return [];
    }
    const visible = this._districtContextVisible;
    return (this._districtContext.contexts || []).filter((context) => {
      if (!context || context.error || !Array.isArray(context.base_hexes) || !context.base_hexes.length) {
        return false;
      }
      return visible ? visible.has(String(context.dungeon_id)) : true;
    });
  }

  _isDistrictContextHex(axial) {
    if (this.model?.kind !== 'district') {
      return false;
    }
    const key = transform.hexKey(axial);
    const claimants = this.model?.occupancy?.[key];
    if (Array.isArray(claimants) && claimants.length) {
      return false;
    }
    if (Array.isArray(this.model.base_hexes) && this.model.base_hexes.some((hex) => (
      Number(hex?.q) === Number(axial.q) && Number(hex?.r) === Number(axial.r)
    ))) {
      return false;
    }
    return this._visibleDistrictContexts().some((context) => context.base_hexes.some((hex) => (
      Number(hex?.q) === Number(axial.q) && Number(hex?.r) === Number(axial.r)
    )));
  }

  _renderDistrictContext() {
    const section = this._dom.districtContext;
    if (!section) return;
    const isDistrict = this.model?.kind === 'district' && !!this.model?.draft_id;
    section.hidden = !isDistrict;
    const summary = this._dom.districtContextSummary;
    const list = this._dom.districtContextList;
    clearElement(list);
    if (!isDistrict) {
      if (summary) summary.textContent = '';
      return;
    }
    const levelId = Number(this.model?.metadata?.level_id ?? 0);
    const worldId = String(this.model?.metadata?.world_id ?? '').trim() || 'unknown world';
    const header = `Adjacent same-level districts · ${worldId} · level ${levelId}`;
    if (this._districtContextLoading) {
      if (summary) summary.textContent = `${header} · loading…`;
      return;
    }
    if (this._districtContextError) {
      if (summary) summary.textContent = `${header} · ${this._districtContextError}`;
      return;
    }
    const contexts = Array.isArray(this._districtContext?.contexts) ? this._districtContext.contexts : [];
    if (contexts.length === 0) {
      if (summary) summary.textContent = `${header} · none found`;
      return;
    }
    const available = contexts.filter((context) => (
      !context?.error && Array.isArray(context?.base_hexes) && context.base_hexes.length
    )).length;
    if (summary) {
      summary.textContent = `${header} · ${available} found${available === contexts.length ? '' : ` (${contexts.length - available} unavailable)`}`;
    }
    contexts.forEach((context) => {
      const dungeonId = String(context?.dungeon_id || '');
      const unavailable = !!context?.error || !Array.isArray(context?.base_hexes) || !context.base_hexes.length;
      const item = makeEl('label', 'dungeon-editor__district-context-item');
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.setAttribute('data-district-context-toggle', dungeonId);
      checkbox.checked = unavailable
        ? false
        : (this._districtContextVisible ? this._districtContextVisible.has(dungeonId) : true);
      checkbox.disabled = unavailable;
      const swatch = makeEl('span', 'dungeon-editor__district-context-swatch');
      swatch.style.background = String(context?.color || '#94a3b8');
      const name = makeEl('span', 'dungeon-editor__district-context-name', String(context?.name || dungeonId));
      const details = [];
      if (context?.status) {
        details.push(String(context.status));
      }
      if (unavailable) {
        details.push(context?.error ? `unavailable: ${context.error}` : 'unavailable');
      } else if (Number(context?.alignment?.skipped || context?.alignment_error_count || 0) > 0) {
        details.push(`${Number(context.alignment?.skipped || context.alignment_error_count)} cells skipped`);
      }
      const meta = makeEl(
        'span',
        'dungeon-editor__district-context-meta',
        details.join(' · '),
      );
      item.append(checkbox, swatch, name, meta);
      list.appendChild(item);
    });
  }

  /**
   * Projects the read model into the `map:changed` contract.
   *
   * Every hex and port is transformed here with the shared module. The
   * server has already computed occupancy with its own transformer; both are
   * pinned to the same fixture vectors, so they cannot disagree without a
   * test failing first.
   */
  _emitMap() {
    if (!this.model) {
      this.bus.emit('map:changed', { mapId: null, placements: null });
      return;
    }
    const projection = projectDungeonMap(this.model, {
      baseLayer: (placement) => this._isDistrictGround(placement.placement_id),
      tint: (index, count) => placementTint(index, count),
      occupancy: this._conflictOccupancy(),
      portHighlight: (key) => this._portHighlight(key),
    });
    if (this.model.kind === 'district'
      && Array.isArray(this.model.base_hexes)
      && this.model.base_hexes.length) {
      const representedHexes = new Set();
      projection.placements
        .filter((placement) => placement?.baseLayer)
        .forEach((placement) => {
          (placement.hexes || []).forEach((hex) => {
            representedHexes.add(`${Number(hex.q)}:${Number(hex.r)}`);
          });
        });
      const uncoveredBaseHexes = this.model.base_hexes.filter((hex) => (
        !representedHexes.has(`${Number(hex.q)}:${Number(hex.r)}`)
      ));
      if (uncoveredBaseHexes.length > 0) {
        projection.placements.push({
          placementId: null,
          baseLayer: true,
          label: 'Wall',
          roomName: 'Wall',
          displayLabel: 'Wall',
          tint: 0x475569,
          hexes: uncoveredBaseHexes,
        });
      }
    }
    const contextLayers = this._visibleDistrictContexts().map((context) => ({
      placementId: `district-context:${context.dungeon_id}`,
      baseLayer: false,
      readOnly: true,
      label: String(context.name || context.dungeon_id),
      roomName: String(context.name || context.dungeon_id),
      displayLabel: String(context.name || context.dungeon_id),
      tint: cssColorToInt(context.color, 0x94a3b8),
      hexes: context.base_hexes,
    }));
    if (contextLayers.length) {
      projection.placements = [...contextLayers, ...projection.placements];
    }
    this._hexSaveTrace('map-projected', {
      revision: this.model.revision ?? null,
      placements: projection.placements.length,
      hexes: projection.placements.reduce(
        (count, placement) => count + (placement?.hexes?.length || 0),
        0,
      ),
      pendingTraceTargets: this._hexSaveTraceTargets.size,
    });
    this.bus.emit('map:changed', {
      mapId: this.model.draft_id,
      placements: projection.placements,
      ports: projection.ports,
      objects: projection.objects,
      links: projection.links,
      occupancy: projection.occupancy,
    });
    this._loadTerrainTextures().catch((error) => {
      console.warn('[DungeonEditor] terrain texture sync failed', error);
    });
  }

  /**
   * Occupancy as the canvas should flag it: the street is ground a building
   * overlays by design, so it never counts as a claim in a district.
   */
  _conflictOccupancy() {
    const occupancy = this.model.occupancy || {};
    const out = {};
    Object.entries(occupancy).forEach(([key, ids]) => {
      out[key] = ids.filter((id, index) => ids.some((other, otherIndex) => (
        otherIndex !== index && !this._isNestedWithPlacement(this._placementHexes(id), other)
      )));
    });
    return out;
  }

  _fitMapToView() {
    if (!this.hexCanvas?.app || !this.model) {
      return;
    }
    const hexSize = Number(this.hexCanvas.config.hexSize || 24);
    const keys = this.model.kind === 'district' && Array.isArray(this.model.base_hexes)
      ? this.model.base_hexes.map((hex) => `${Number(hex.q)}:${Number(hex.r)}`)
      : Object.keys(this.model.occupancy || {});
    if (keys.length === 0) {
      this.hexCanvas.setWorldScale(1);
      const w = Number(this.hexCanvas.app.screen?.width || 800);
      const h = Number(this.hexCanvas.app.screen?.height || 600);
      this.hexCanvas.setWorldPosition(w / 2, h / 2);
      return;
    }
    const bounds = keys.reduce((acc, key) => {
      const [q, r] = key.split(':').map(Number);
      const p = this.hexCanvas.hexVisualPosition(q, r, hexSize);
      return {
        minX: Math.min(acc.minX, p.x - hexSize),
        maxX: Math.max(acc.maxX, p.x + hexSize),
        minY: Math.min(acc.minY, p.y - hexSize),
        maxY: Math.max(acc.maxY, p.y + hexSize),
      };
    }, { minX: Infinity, maxX: -Infinity, minY: Infinity, maxY: -Infinity });
    const screenWidth = Number(this.hexCanvas.app.screen?.width || 800);
    const screenHeight = Number(this.hexCanvas.app.screen?.height || 600);
    const padding = 80;
    const fit = Math.min(
      (screenWidth - padding) / Math.max(1, bounds.maxX - bounds.minX),
      (screenHeight - padding) / Math.max(1, bounds.maxY - bounds.minY),
    );
    const scale = Math.max(this.hexCanvas.config.minZoom, Math.min(this.hexCanvas.config.maxZoom, Number.isFinite(fit) ? fit : 1));
    const centerX = (bounds.minX + bounds.maxX) / 2;
    const centerY = (bounds.minY + bounds.maxY) / 2;
    this.hexCanvas.setWorldScale(scale);
    this.hexCanvas.setWorldPosition((screenWidth / 2) - (centerX * scale), (screenHeight / 2) - (centerY * scale));
  }

  // ---------------------------------------------------------------------------
  // Draft lifecycle
  // ---------------------------------------------------------------------------

  async _createOrLoadDraft(dungeonId, draftId = null, publishedVersionId = null) {
    if (this._busy) {
      return;
    }
    this._setBusy(true);
    this._setLoadState(draftId ? 'Loading dungeon draft…' : dungeonId ? `Loading dungeon ${dungeonId}…` : 'Creating dungeon draft…', 'loading');
    this._setStatus(draftId ? 'Loading dungeon draft...' : dungeonId ? `Loading ${dungeonId}...` : 'Creating a new dungeon draft...', 'info');
    const loadToken = this.urls.loadProgress ? crypto.randomUUID() : null;
    if (loadToken) this._startLoadProgress(loadToken);
    try {
      const response = draftId
        ? await this._getJson(this.urls.draft.replace('{draft_id}', encodeURIComponent(draftId)), loadToken)
        : dungeonId
          ? await this._getJson(`${String(this.urls.open || '').replace('{dungeon_id}', encodeURIComponent(dungeonId))}${publishedVersionId ? `?published=1&version_id=${encodeURIComponent(publishedVersionId)}` : ''}`, loadToken)
          : await this._postJson(this.urls.create, { kind: 'district' }, loadToken);
      const previousDraftId = String(this.draft?.draft_id || this.model?.draft_id || '');
      const nextDraftId = String(response.data?.draft_id || response.data?.model?.draft_id || '');
      this.draft = response.data;
      if (previousDraftId && nextDraftId && previousDraftId !== nextDraftId) {
        this._resetDraftScopedState();
      } else {
        this._history = [];
        this._redoStack = [];
      }
      if (this.draft?.draft_id) {
        await this.refresh({ loadToken });
      }
      else {
        this._stopLoadProgress();
        await this._showRenderingProgress(this.draft?.model);
        this._setModel(this.draft?.model || null);
      }
      this._setLoadState('Loading dungeon image…', 'loading');
      await this._refreshPlaceImage();
      this._setStatus(
        this.draft?.status === 'published'
          ? `${this.model.name} - published read-only; edit to start a draft. ${this.model.placements.length} placement(s).`
          : `${this.model.name} - draft revision ${this.model.revision}, ${this.model.placements.length} placement(s).`,
        'info',
      );
      await this._loadDungeonHistory(this.model.dungeon_id);
      this._setLoadState('Dungeon ready.', 'ready');
    } catch (err) {
      this._setLoadState('Dungeon load failed.', 'error');
      this._showError(err, draftId ? 'Could not load dungeon draft' : dungeonId ? `Could not load ${dungeonId}` : 'Could not create draft');
      this._syncDungeonLoadState();
    } finally {
      this._stopLoadProgress();
      this._setBusy(false);
    }
  }

  async _loadDungeonHistory(dungeonId) {
    if (!this._dom.historySelect || !dungeonId || !this.urls.open) return;
    const select = this._dom.historySelect;
    select.replaceChildren(new Option('Current dungeon', ''));
    try {
      const url = String(this.urls.open).replace('{dungeon_id}', encodeURIComponent(dungeonId));
      const response = await this._getJson(`${url}?history=1`);
      (response?.data?.items || []).forEach((item) => {
        select.appendChild(new Option(item.label, `${item.kind}:${item.id}`));
      });
    } catch (error) {
      this._showError(error, 'Dungeon history unavailable');
    }
  }

  async _loadHistorySelection() {
    const selected = String(this._dom.historySelect?.value || '');
    const separator = selected.indexOf(':');
    const dungeonId = String(this.draft?.dungeon_id || this.model?.dungeon_id || '');
    if (!dungeonId) {
      this._setStatus('Load a dungeon first.', 'error');
      return;
    }
    if (separator < 1) return this.loadDungeon(dungeonId);
    const kind = selected.slice(0, separator);
    const id = selected.slice(separator + 1);
    if (kind === 'draft') return this._trackDraftLoad(this._createOrLoadDraft(dungeonId, id));
    if (kind === 'published_version') return this._trackDraftLoad(this._createOrLoadDraft(dungeonId, null, id));
    this._setStatus('The selected dungeon history entry is invalid.', 'error');
  }

  async _ensureMutableDraft() {
    if (this.draft?.draft_id && this.draft.status === 'active') {
      return this.draft;
    }
    if (this.draft?.draft_id && this.draft.status !== 'published') {
      throw new Error('Only active or published dungeon drafts can be edited.');
    }
    const dungeonId = String(this.draft?.dungeon_id || this.model?.dungeon_id || '');
    if (!dungeonId) {
      this._setStatus('Dungeon identity is required before editing.', 'error');
      return null;
    }
    const response = await this._postJson(this.urls.create, { dungeon_id: dungeonId });
    this._resetDraftScopedState();
    this.draft = response.data;
    await this.refresh();
    this._setStatus('Started an editable draft from the published dungeon.', 'info');
    await this._loadDungeonHistory(dungeonId);
    return this.draft;
  }

  _setLoadState(text, state = 'loading', work = null) {
    const container = this.container?.querySelector('[data-dungeon-editor-load-state]');
    const label = this.container?.querySelector('[data-dungeon-editor-load-label]');
    const progress = this.container?.querySelector('[data-dungeon-editor-load-progress]');
    if (label) label.textContent = text;
    if (container) container.dataset.loadState = state;
    if (progress) {
      if (work && Number.isFinite(work.total) && work.total > 0) {
        progress.max = work.total;
        progress.value = Math.max(0, Math.min(work.completed, work.total));
        progress.setAttribute('aria-valuetext', `${progress.value.toLocaleString()} of ${work.total.toLocaleString()} hexes`);
      } else {
        progress.removeAttribute('value');
        progress.removeAttribute('aria-valuetext');
      }
    }
  }

  _startLoadProgress(token) {
    this._stopLoadProgress();
    const run = { active: true, controller: new AbortController(), timer: null };
    this._loadProgressRun = run;
    const poll = async () => {
      try {
        const baseUrl = String(this.urls.loadProgress);
        const url = `${baseUrl}${baseUrl.includes('?') ? '&' : '?'}load_progress_token=${encodeURIComponent(token)}`;
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: run.controller.signal });
        if (!response.ok) throw new Error(`Progress request failed with status ${response.status}.`);
        const progress = (await response.json()).data;
        if (!run.active) return;
        if (progress && progress.phase !== 'preparing') {
          if (!['validating', 'mapping'].includes(progress.phase)
            || !Number.isInteger(progress.completed) || !Number.isInteger(progress.total)
            || progress.completed < 0 || progress.completed > progress.total
            || !Number.isInteger(progress.rooms) || progress.rooms < 0) {
            throw new Error('Invalid dungeon load progress response.');
          }
          const action = progress.phase === 'validating' ? 'Validating' : 'Mapping';
          const percent = progress.total > 0 ? ` (${Math.floor((progress.completed / progress.total) * 100)}%)` : '';
          this._setLoadState(
            `${action} ${progress.completed.toLocaleString()} of ${progress.total.toLocaleString()} hexes${percent} across ${progress.rooms.toLocaleString()} rooms…`,
            'loading',
            progress,
          );
        }
      } catch (error) {
        if (!run.active || error.name === 'AbortError') return;
        console.warn('[DungeonEditorShell] Load progress unavailable:', error);
        this._setLoadState('Waiting on the server to prepare the dungeon; progress is unavailable.', 'loading');
      }
      if (run.active) run.timer = setTimeout(poll, 350);
    };
    run.timer = setTimeout(poll, 100);
  }

  _stopLoadProgress() {
    const run = this._loadProgressRun;
    if (!run) return;
    run.active = false;
    clearTimeout(run.timer);
    run.controller.abort();
    this._loadProgressRun = null;
  }

  async _showRenderingProgress(model) {
    const placements = Array.isArray(model?.placements) ? model.placements : [];
    const hexes = placements.reduce((sum, placement) => sum + (placement.room?.hexes?.length || 0), 0);
    this._setLoadState(`Rendering ${hexes.toLocaleString()} hexes across ${placements.length.toLocaleString()} rooms…`, 'loading');
    await new Promise((resolve) => {
      const timeout = setTimeout(resolve, 120);
      requestAnimationFrame(() => requestAnimationFrame(() => {
        clearTimeout(timeout);
        resolve();
      }));
    });
  }

  async _refreshPlaceImage(generate = false) {
    const button = this._dom.placeImageBtn;
    const status = this._dom.placeStatus;
    if (generate && this._busy) {
      if (status) status.textContent = 'Wait for the current dungeon operation to finish.';
      return;
    }
    if (generate) {
      this._setBusy(true);
      if (button) button.textContent = 'Preparing image request…';
    } else {
      if (this._dom.placeImageTrigger) this._dom.placeImageTrigger.hidden = true;
      if (this._dom.placePlaceholder) this._dom.placePlaceholder.hidden = false;
      this._renderPlaceImageVersions([]);
      if (status) status.textContent = 'Loading dungeon image…';
    }
    try {
      const dungeonId = String(this.draft?.dungeon_id || this.draft?.dungeon?.dungeon_id || this.model?.dungeon_id || '');
      if (!dungeonId) throw new Error('Load a dungeon before requesting an image.');
      if (generate && !this.draft?.draft_id) {
        if (status) status.textContent = 'Creating an editable dungeon draft for image generation…';
        if (!await this._ensureMutableDraft()) throw new Error('Unable to create an editable dungeon draft.');
      }
      const template = this.draft?.draft_id ? this.urls.placeImage : this.urls.objectImage;
      if (!template) throw new Error('The dungeon image endpoint is unavailable.');
      const url = this.draft?.draft_id
        ? template.replace('{draft_id}', encodeURIComponent(this.draft.draft_id))
        : template.replace('{kind}', 'dungeon').replace('{object_id}', encodeURIComponent(dungeonId));
      if (generate) {
        if (button) button.textContent = 'Waiting on image provider…';
        if (status) status.textContent = 'Waiting on the image provider to generate the dungeon overview…';
      }
      const response = generate
        ? await this._postJson(url, {})
        : await this._getJson(url);
      const previewUrl = String(response?.data?.preview_url || '');
      if (generate && !previewUrl) throw new Error('The image provider returned no preview URL.');
      this._renderPlaceImageVersions(response?.data?.versions || [], previewUrl);
      if (previewUrl && this._dom.placeImage) {
        this._dom.placeImage.src = previewUrl;
        if (this._dom.placeImageTrigger) this._dom.placeImageTrigger.hidden = false;
        if (this._dom.placePlaceholder) this._dom.placePlaceholder.hidden = true;
        if (status) status.textContent = generate ? 'Dungeon image generated and saved.' : 'Current dungeon image.';
        if (button) button.textContent = 'Regenerate image';
      } else {
        if (this._dom.placeImageTrigger) this._dom.placeImageTrigger.hidden = true;
        if (this._dom.placePlaceholder) this._dom.placePlaceholder.hidden = false;
        if (status) status.textContent = 'Generate an overview image for this dungeon.';
        if (button) button.textContent = 'Generate image';
      }
    } catch (error) {
      if (status) status.textContent = `Dungeon image failed: ${error.message}`;
      if (button) button.textContent = 'Generate / Regenerate image';
    } finally {
      if (generate) this._setBusy(false);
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
      option.dataset.imageUuid = String(version.image_uuid || '');
      const number = Number(version.version_number || 1);
      const created = Number(version.created || 0);
      const date = created ? new Date(created * 1000).toLocaleString() : '';
      option.textContent = `Version ${number}${version.is_primary ? ' (current)' : ''}${date ? ` - ${date}` : ''}`;
      select.appendChild(option);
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
    const dungeonId = String(this.draft?.dungeon?.dungeon_id || this.model?.dungeon_id || '');
    try {
      if (!imageUuid || !template || !dungeonId) throw new Error('Select an image version and load a dungeon first.');
      const response = await this._postJson(
        template.replace('{kind}', 'dungeon').replace('{object_id}', encodeURIComponent(dungeonId)),
        { action: 'promote', image_uuid: imageUuid },
      );
      const url = String(response?.data?.preview_url || '');
      this._renderPlaceImageVersions(response?.data?.versions || [], url);
      if (url && this._dom.placeImage) this._dom.placeImage.src = url;
      if (this._dom.placeStatus) this._dom.placeStatus.textContent = 'Selected dungeon image is now current as a new version.';
    } catch (error) {
      if (this._dom.placeStatus) this._dom.placeStatus.textContent = `Dungeon image promotion failed: ${error.message}`;
    }
  }

  _dungeonOption(dungeonId) {
    const id = String(dungeonId || '').trim();
    if (!id) {
      return null;
    }
    return (this.settings.dungeons || []).find((dungeon) => String(dungeon.dungeon_id || '') === id) || null;
  }

  _syncDungeonLoadState() {
    const id = this._dom.dungeonSelect?.value || '';
    const selected = this._dungeonOption(id);
    if (this._dom.loadBtn) {
      this._dom.loadBtn.disabled = !id;
      this._dom.loadBtn.title = !id ? 'Choose a dungeon to load.' : '';
    }
    if (selected && !selected.published_version_id && !selected.has_active_draft) {
      this._setStatus(`${selected.name} has no published editor version yet; loading it starts an editor draft.`, 'info');
    } else if (selected && selected.has_active_draft && !selected.published_version_id) {
      this._setStatus(`${selected.name} has an active editor draft and can be loaded.`, 'info');
    }
  }

  _resetDraftScopedState() {
    this._history = [];
    this._redoStack = [];
    this._hexSaveQueue = [];
    this._hexSaveTraceTargets = this._hexSaveTraceTargets instanceof Map
      ? this._hexSaveTraceTargets
      : new Map();
    this._hexSaveTraceTargets.clear();
    this.selectedPlacementId = null;
    this.selectedLinkId = null;
    this.selectedRegionId = null;
    this._linking = null;
    this._districtContext = null;
    this._districtContextKey = '';
    this._districtContextRequest = Number(this._districtContextRequest || 0) + 1;
    this._districtContextLoading = false;
    this._districtContextError = '';
    this._districtContextVisible = null;
    this.publicationReadiness = null;
    this._warningQueue = [];
    this._pendingWarningIds = this._pendingWarningIds instanceof Set
      ? this._pendingWarningIds
      : new Set();
    this._pendingWarningIds.clear();
    if (this.container) {
      this.container.toggleAttribute('data-linking', false);
      this.bus?.emit('map:link-preview', null);
    }
    if (this._dom?.districtContext) {
      this._renderDistrictContext();
    }
  }

  _syncDraftStateFromModel(model) {
    if (!model || !this.draft) return;
    const has = (key) => Object.prototype.hasOwnProperty.call(model, key);
    this.draft = {
      ...this.draft,
      ...(has('status') && model.status ? { status: model.status } : {}),
      ...(has('revision') ? { revision: model.revision } : {}),
      ...(has('base_version_id') ? { base_version_id: model.base_version_id } : {}),
      ...(has('published_version_id') ? { published_version_id: model.published_version_id } : {}),
    };
  }

  _isDraftStateConflictError(err) {
    const code = String(err?.code || '').split(':')[0];
    return err?.status === 409
      || code === 'revision_conflict'
      || code === 'base_version_conflict'
      || code === 'dungeon_draft_not_active';
  }

  _draftStateErrorMessage(err, fallback = 'Request failed') {
    const code = String(err?.code || '').split(':')[0];
    if (code === 'dungeon_draft_not_active') {
      return `${fallback}: this draft has already been published and is no longer editable. Reloaded the latest state; start a new draft to make more changes.`;
    }
    if (code === 'revision_conflict') {
      return `${fallback}: this draft changed in another tab or session. Reloaded the latest state; review and try again.`;
    }
    if (code === 'base_version_conflict') {
      return `${fallback}: the published dungeon changed since this draft was opened. Reloaded the latest state; review and try again.`;
    }
    return `${fallback}: ${err?.message || 'Unknown error'}`;
  }

  _setModel(model, { preserveViewport = false } = {}) {
    this._syncDraftStateFromModel(model);
    this.model = model;
    if (this.selectedPlacementId && !model.placements.some((p) => p.placement_id === this.selectedPlacementId)) {
      this.selectedPlacementId = null;
    }
    if (this.selectedLinkId && !(model.port_links || []).some((l) => l.link_id === this.selectedLinkId)) {
      this.selectedLinkId = null;
    }
    if (this.selectedRegionId && !(model.regions || []).some((r) => r.region_id === this.selectedRegionId)) {
      this.selectedRegionId = null;
    }
    if (this._linking) {
      // Geometry may have changed underneath the gesture; recompute or drop.
      const from = this._levelPorts().find((p) => p.key === this._linking.from.key && !p.linked);
      this._linking = from ? { from, legal: this._linkTargets(from), to: null } : null;
      this.container.toggleAttribute('data-linking', !!this._linking);
      this.bus.emit('map:link-preview', null);
    }
    if (this._dom.revision) {
      const streetHexCount = (model.placements || [])
        .filter((placement) => placement?.room?.room_type === 'street')
        .reduce((count, placement) => count + (placement.room?.hexes?.length || 0), 0);
      const hexCount = streetHexCount || Object.keys(model.occupancy || {}).length;
      this._dom.revision.textContent = `rev ${model.revision} · ${hexCount.toLocaleString()} hexes · ${model.placements.length} rooms · ${(model.port_links || []).length} links`;
    }
    if (this._dom.recenterBtn) {
      this._dom.recenterBtn.disabled = false;
    }
    this._prepareDistrictContext(model);
    this._emitMap();
    if (!preserveViewport) {
      this._fitMapToView();
    }
    this._renderMetadataForm();
    this._renderPlacementList();
    this._renderContentsList();
    this._renderLinkList();
    this._renderRegionList();
    this._renderInspector();
    this._renderSelectionBar();
    this._renderPublicationReadiness();
    this._renderStageStatus();
    this.refreshPublicationReadiness();
    this._gmRefreshPromise = this._refreshGmContext();
    this._updateHistoryButtons();
  }

  _renderMetadataForm() {
    if (this._dom.description) {
      this._dom.description.textContent = this.model
        ? String(this.model.description || '').trim() || 'No description yet.'
        : 'Load a dungeon to see its description.';
    }
    if (this._dom.editDescription) this._dom.editDescription.disabled = !this.model;
    const form = this._dom.metadataForm;
    if (!form) {
      return;
    }
    form.querySelectorAll('[data-dungeon-editor-district-identity]').forEach((field) => {
      const label = field.closest('label');
      if (label) label.hidden = this.model?.kind !== 'district';
    });
    form.querySelectorAll('[data-dungeon-editor-dungeon-only]').forEach((field) => {
      field.hidden = this.model?.kind === 'district';
    });
    const tupleField = form.querySelector('[data-dungeon-editor-district-tuple]');
    const tupleValue = form.querySelector('[data-dungeon-editor-district-tuple-value]');
    if (tupleField) tupleField.hidden = this.model?.kind !== 'district';
    if (tupleValue) {
      tupleValue.value = this.model?.district_tuple || '';
    }
    form.querySelectorAll('[data-dungeon-editor-meta]').forEach((field) => {
      const key = field.getAttribute('data-dungeon-editor-meta');
      const metadataField = ['map_context_id', 'world_id', 'level_id', 'ceiling_height_ft'].includes(key);
      const districtOnly = ['world_id', 'level_id', 'ceiling_height_ft'].includes(key);
      const currentValue = this.model
        ? (metadataField ? this.model.metadata?.[key] : this.model[key])
        : '';
      const defaultCeiling = Number(this.model?.metadata?.level_id ?? 0) === 0 ? '1000' : '15';
      field.value = key === 'ceiling_height_ft'
        && this.model?.kind === 'district'
        && currentValue == null
        ? defaultCeiling
        : String(currentValue ?? '');
      field.disabled = !this.model || (districtOnly && this.model.kind !== 'district');
      if (key === 'ceiling_height_ft') {
        const levelId = Number(this.model?.metadata?.level_id ?? 0);
        field.min = levelId < 0 ? '1' : '2';
        field.max = levelId === 0 ? '' : '20';
      }
    });
  }

  _openAuthoringStage(stage, field = null) {
    const selectors = {
      1: '[data-dungeon-editor-metadata]',
      2: '[data-dungeon-editor-room-library]',
      3: '[data-dungeon-editor-links]',
      4: '[data-dungeon-editor-contents]',
      5: '[data-dungeon-editor-room-library]',
      6: '[data-dungeon-editor-publication]',
    };
    const section = this.container.querySelector(selectors[stage]);
    if (!section) {
      this._setStatus('The selected authoring section is unavailable.', 'error');
      return;
    }
    if (stage !== 1) this._setAuthorDrawerOpen(true);
    if (stage === 1) {
      const details = section.querySelector('details');
      if (details) details.open = true;
    }
    section.scrollIntoView({ block: 'center', behavior: 'smooth' });
    const target = field
      ? section.querySelector(`[data-dungeon-editor-meta="${field}"]`)
      : section;
    if (target) {
      if (!target.hasAttribute('tabindex') && target === section) target.setAttribute('tabindex', '-1');
      target.focus({ preventScroll: true });
    }
  }

  _makeStagesInteractive(status) {
    const list = this.container.querySelector('[data-editor-status-stages]');
    if (!list || !status?.stages) return;
    Array.from(list.children).forEach((row, index) => {
      const stage = status.stages[index];
      if (!stage) return;
      if (Array.from(row.children).some((child) => child.classList?.contains('editor-page__stage-trigger'))) return;
      const active = row.classList.contains('is-active');
      const complete = row.classList.contains('is-complete');
      const button = document.createElement('button');
      button.type = 'button';
      button.className = `character-setup-page__tab editor-page__stage-trigger${active ? ' is-active' : ''}`;
      if (row.hasAttribute('aria-current')) button.setAttribute('aria-current', row.getAttribute('aria-current'));
      const children = Array.from(row.childNodes);
      const stageFindings = children.filter((node) => (
        node.nodeType === 1
          && (node.hasAttribute('data-editor-stage-findings') || node.hasAttribute('data-editor-stage-checks'))
      ));
      button.append(...children.filter((node) => !stageFindings.includes(node)));
      row.className = `editor-page__stage${active ? ' is-active' : ''}${complete ? ' is-complete' : ''}`;
      row.removeAttribute('aria-current');
      button.addEventListener('click', () => this._openAuthoringStage(stage.stage));
      row.insertBefore(button, row.firstChild);
    });
  }

  _renderContentsList() {
    const list = this._dom.contentsList;
    if (!list) return;
    clearElement(list);
    const placements = this.model?.placements || [];
    if (!placements.length) {
      list.appendChild(makeEl('p', 'room-editor__hint', 'No rooms are placed yet.'));
      return;
    }
    placements.forEach((placement) => {
      const group = makeEl('div');
      const roomLink = makeEl('a', 'dungeon-editor__item-link', this._placementName(placement));
      roomLink.href = this._roomEditorHref(placement.room_id);
      roomLink.target = '_blank';
      roomLink.rel = 'noopener';
      group.appendChild(roomLink);
      if (!placement.resolved) {
        group.appendChild(makeEl('p', 'room-editor__hint', 'Pinned room version could not be resolved.'));
      } else if (!placement.room.contents.length) {
        group.appendChild(makeEl('p', 'room-editor__hint', 'No objects placed in this room.'));
      } else {
        const objects = makeEl('ul');
        placement.room.contents.forEach((entry) => {
          const item = makeEl('li');
          const link = makeEl('a', null, entry.name);
          link.href = `/dungeoncrawler/canonical-library/${encodeURIComponent(entry.family)}/${encodeURIComponent(entry.definition_id)}`;
          item.append(link, document.createTextNode(` (${entry.family}${entry.count > 1 ? ` ×${entry.count}` : ''})`));
          objects.appendChild(item);
        });
        group.appendChild(objects);
      }
      list.appendChild(group);
    });
  }

  _updateHistoryButtons() {
    if (this._dom.undoBtn) {
      this._dom.undoBtn.disabled = this._busy || !this.model || this._history.length === 0;
    }
    if (this._dom.redoBtn) {
      this._dom.redoBtn.disabled = this._busy || !this.model || this._redoStack.length === 0;
    }
  }

  _selectPlacement(placementId) {
    this.selectedPlacementId = placementId || null;
    this.selectedLinkId = null;
    this.selectedRegionId = null;
    this._renderSelection();
  }

  _selectLink(linkId) {
    this.selectedLinkId = linkId || null;
    this.selectedPlacementId = null;
    this.selectedRegionId = null;
    this._renderSelection();
  }

  _selectRegion(regionId) {
    this.selectedRegionId = regionId || null;
    this.selectedPlacementId = null;
    this.selectedLinkId = null;
    this._renderSelection();
  }

  _renderSelection() {
    this._renderPlacementList();
    this._renderLinkList();
    this._renderRegionList();
    this._renderInspector();
    this._renderSelectionBar();
  }

  /**
   * The always-visible controls for the selected room: rotate, entrance,
   * remove, and the way into the Room Editor.
   */
  _renderSelectionBar() {
    const bar = this._dom.selectionBar;
    if (!bar) {
      return;
    }
    const placement = this._selectedPlacement();
    if (this._dom.selectionName) {
      this._dom.selectionName.textContent = placement
        ? `Selected: ${this._placementName(placement)}${placement.is_level_entrance ? ' (entrance)' : ''} · rotated ${placement.rotation_steps * 60}°`
        : 'No room selected. Click a room on the map.';
    }
    bar.querySelectorAll('[data-inspector-action]').forEach((button) => {
      button.disabled = !placement || this._busy;
      if (button.getAttribute('data-inspector-action') === 'toggle-entrance') {
        button.textContent = placement?.is_level_entrance ? 'Unset entrance' : 'Set as entrance';
      }
    });
    const link = this._dom.selectionRoomLink;
    if (link) {
      // Hidden without leaving the layout, so selecting never moves the map.
      link.style.visibility = placement ? 'visible' : 'hidden';
      link.href = placement
        ? this._roomEditorHref(placement.room_id)
        : '#';
    }
  }

  _roomEditorHref(roomId) {
    const base = String(this.urls.roomEditor || '#').replace('{room_id}', encodeURIComponent(roomId));
    const dungeonId = String(this.model?.dungeon_id || this.settings.selectedDungeonId || '').trim();
    if (!dungeonId || base === '#') {
      return base;
    }
    const separator = base.includes('?') ? '&' : '?';
    const storylineDraftId = String(this.settings.selectedStorylineDraftId || '').trim();
    return `${base}${separator}dungeon_id=${encodeURIComponent(dungeonId)}${storylineDraftId ? `&storyline_draft_id=${encodeURIComponent(storylineDraftId)}` : ''}`;
  }

  _placementName(placement) {
    return (placement.resolved && String(placement.room?.name || '').trim()) || placement.label || placement.placement_id;
  }

  _selectedLink() {
    return (this.model?.port_links || []).find((l) => l.link_id === this.selectedLinkId) || null;
  }

  _selectedRegion() {
    return (this.model?.regions || []).find((r) => r.region_id === this.selectedRegionId) || null;
  }

  _placementLabel(placementId) {
    const placement = (this.model?.placements || []).find((p) => p.placement_id === placementId);
    return placement ? this._placementName(placement) : placementId;
  }

  // ---------------------------------------------------------------------------
  // Click-to-link gesture (03-interface-design.md "Linking ports")
  // ---------------------------------------------------------------------------

  /**
   * Every resolved port in level space, keyed "placementId:portId".
   */
  _levelPorts() {
    const linked = new Set((this.model?.port_links || []).map((l) => `${l.from.placement_id}:${l.from.port_id}`));
    const ports = [];
    (this.model?.placements || []).forEach((placement) => {
      if (!placement.resolved) {
        return;
      }
      const spec = { origin: placement.origin, rotation_steps: placement.rotation_steps };
      placement.room.ports.forEach((port) => {
        const level = transform.toLevelPort({ q: port.q, r: port.r }, port.edge, spec);
        const key = `${placement.placement_id}:${port.port_id}`;
        ports.push({
          key,
          placementId: placement.placement_id,
          portId: port.port_id,
          label: this._placementName(placement),
          kind: port.kind,
          q: level.q,
          r: level.r,
          edge: level.edge,
          linked: port.kind === 'exit' && linked.has(key),
        });
      });
    });
    return ports;
  }

  /**
   * Ports a link from this port may end on: free ports of the other kind on
   * any other placement, wherever that room sits. An exit carries one link.
   */
  _linkTargets(from) {
    const wanted = from.kind === 'exit' ? 'entry' : 'exit';
    const legal = new Set();
    this._levelPorts().forEach((port) => {
      if (port.kind === wanted && port.placementId !== from.placementId && !port.linked) {
        legal.add(port.key);
      }
    });
    return legal;
  }

  _portHighlight(key) {
    if (!this._linking) {
      return null;
    }
    if (key === this._linking.from.key) {
      return 'source';
    }
    return this._linking.legal.has(key) ? 'legal' : null;
  }

  /**
   * The pending link's ends in command order: exit first, entry second.
   */
  _linkEnds() {
    const { from, to } = this._linking;
    return from.kind === 'exit' ? { exit: from, entry: to } : { exit: to, entry: from };
  }

  _handlePortClick(port) {
    if (!this.model || this._busy || this._drag || port.button !== 0) {
      return;
    }
    const key = `${port.placementId}:${port.portId}`;
    const level = this._levelPorts().find((p) => p.key === key);
    if (!level) {
      return;
    }
    if (!this._linking) {
      if (level.linked) {
        const link = (this.model.port_links || []).find((l) => l.from.placement_id === level.placementId && l.from.port_id === level.portId);
        this._selectLink(link?.link_id || null);
        return;
      }
      this._linking = { from: level, legal: this._linkTargets(level), to: null };
      this.container.setAttribute('data-linking', 'true');
      this._emitMap();
      const wanted = level.kind === 'exit' ? 'entry' : 'exit';
      const count = this._linking.legal.size;
      this._setStatus(
        count
          ? `Connecting ${level.kind} "${level.portId}" on ${level.label}: drag or click onto another room, or onto one of its ${count} highlighted ${wanted} port(s). The rooms do not need to touch. Esc cancels.`
          : `No other room has a free ${wanted} port to connect ${level.kind} "${level.portId}" on ${level.label} to. Ports are added in the Room Editor. Esc cancels.`,
        count ? 'info' : 'warning',
      );
      return;
    }
    if (key === this._linking.from.key) {
      this._cancelLinking('Linking cancelled.');
      return;
    }
    if (!this._linking.legal.has(key)) {
      const from = this._linking.from;
      let reason = `"${level.portId}" on ${level.label} already has a connection.`;
      if (level.placementId === from.placementId) {
        reason = 'A connection joins two different rooms.';
      } else if (level.kind === from.kind) {
        reason = `"${level.portId}" on ${level.label} is also an ${level.kind} port; a connection joins an exit to an entry.`;
      }
      this._setStatus(reason, 'error');
      return;
    }
    this._chooseLinkTarget(level);
  }

  /**
   * Ends the gesture on a room rather than a port: the free port of the
   * wanted kind nearest the hex. True when the hex belonged to another room.
   */
  _linkToHex(q, r) {
    const from = this._linking.from;
    const claimants = this.model?.occupancy?.[transform.hexKey({ q, r })];
    const others = (Array.isArray(claimants) ? claimants : []).filter((id) => id !== from.placementId);
    if (!others.length) {
      return false;
    }
    const distance = (p) => (Math.abs(p.q - q) + Math.abs(p.r - r) + Math.abs((p.q + p.r) - (q + r))) / 2;
    const ports = this._levelPorts()
      .filter((p) => others.includes(p.placementId) && this._linking.legal.has(p.key))
      .sort((a, b) => distance(a) - distance(b));
    if (ports.length) {
      this._chooseLinkTarget(ports[0]);
    } else {
      this._setStatus(
        `${this._placementLabel(others[0])} has no free ${from.kind === 'exit' ? 'entry' : 'exit'} port to connect to. Ports are added in the Room Editor.`,
        'warning',
      );
    }
    return true;
  }

  _chooseLinkTarget(target) {
    this._linking.to = target;
    this.bus.emit('map:link-preview', null);
    this.selectedPlacementId = null;
    this.selectedLinkId = null;
    this.selectedRegionId = null;
    this._setAuthorDrawerOpen(true);
    this._renderSelection();
    this._dom.inspectorBody?.scrollIntoView({ block: 'nearest' });
    const { exit, entry } = this._linkEnds();
    this._setStatus(`Connecting ${exit.label} to ${entry.label}: choose the kind, direction and default state in the Inspector, then press Create link.`, 'info');
  }

  /**
   * Rubber-band from the starting port to the hex under the pointer.
   */
  _onLinkPointerMove(event) {
    if (!this._linking || this._linking.to) {
      return;
    }
    const axial = this._pointerToAxial(event.clientX, event.clientY);
    const from = this._linking.from;
    this.bus.emit('map:link-preview', axial ? { from: { q: from.q, r: from.r }, to: axial } : null);
  }

  _cancelLinking(message) {
    if (!this._linking) {
      return;
    }
    this._linking = null;
    this.container.removeAttribute('data-linking');
    this.bus.emit('map:link-preview', null);
    this._emitMap();
    this._renderInspector();
    if (message) {
      this._setStatus(message, 'info');
    }
  }

  _runLinkAction(action) {
    if (action === 'link-cancel') {
      this._cancelLinking('Linking cancelled.');
      return;
    }
    if (action === 'link-create') {
      const pending = this._linking;
      if (!pending?.to) {
        return;
      }
      const body = this._dom.inspectorBody;
      const kind = body?.querySelector('[data-link-new="kind"]')?.value || '';
      const direction = body?.querySelector('[data-link-new="direction"]')?.value || '';
      const defaultState = body?.querySelector('[data-link-new="default_state"]')?.value || '';
      if (!kind || !direction || !defaultState) {
        this._setStatus('Kind, direction and default state are all required; nothing is assumed.', 'error');
        return;
      }
      const { exit, entry } = this._linkEnds();
      this.applyCommand('link_ports', {
        from: { placement_id: exit.placementId, port_id: exit.portId },
        to: { placement_id: entry.placementId, port_id: entry.portId },
        kind,
        direction,
        default_state: defaultState,
      }).then((result) => {
        if (result) {
          this._lastLinkChoice = { kind, direction, default_state: defaultState };
          this._linking = null;
          this.container.removeAttribute('data-linking');
          const created = (result.model.port_links || []).find((l) => l.from.placement_id === exit.placementId && l.from.port_id === exit.portId);
          this._selectLink(created?.link_id || null);
          this._emitMap();
        }
      });
      return;
    }
    const link = this._selectedLink();
    if (!link) {
      return;
    }
    if (action === 'link-unlink') {
      this.applyCommand('unlink_ports', { link_id: link.link_id });
    }
  }

  _runLinkField(field, input) {
    const link = this._selectedLink();
    if (!link) {
      return;
    }
    const key = field.slice('link-'.length);
    let value;
    if (key === 'travel_cost') {
      value = Number.parseInt(input.value, 10);
      if (!Number.isInteger(value)) {
        this._setStatus('Travel cost must be a whole number.', 'error');
        input.value = String(link.travel_cost);
        return;
      }
    } else if (key === 'tags') {
      value = Array.from(new Set(String(input.value).split(',').map((t) => t.trim()).filter(Boolean)));
    } else {
      value = String(input.value);
    }
    if (JSON.stringify(value) === JSON.stringify(link[key])) {
      return;
    }
    this.applyCommand('update_port_link', { link_id: link.link_id, changes: { [key]: value } }).then((result) => {
      if (!result) {
        this._renderInspector();
      }
    });
  }

  _runRegionAction(action) {
    const region = this._selectedRegion();
    if (!region) {
      return;
    }
    if (action === 'region-remove') {
      this.applyCommand('remove_region', { region_id: region.region_id });
    }
  }

  _runRegionField(field, input) {
    const region = this._selectedRegion();
    if (!region) {
      return;
    }
    const key = field.slice('region-'.length);
    let value;
    if (key === 'placement_ids') {
      const boxes = this._dom.inspectorBody?.querySelectorAll('[data-inspector-field="region-placement_ids"]') || [];
      value = Array.from(boxes).filter((box) => box.checked).map((box) => box.value);
    } else if (key === 'ambient_hazard_level') {
      value = Number.parseInt(input.value, 10);
      if (!Number.isInteger(value)) {
        this._setStatus('Hazard level must be a whole number.', 'error');
        input.value = String(region.ambient_hazard_level);
        return;
      }
    } else {
      value = String(input.value);
      if (key === 'name' && !value.trim()) {
        this._setStatus('A region needs a name.', 'error');
        input.value = region.name;
        return;
      }
    }
    if (JSON.stringify(value) === JSON.stringify(region[key])) {
      return;
    }
    this.applyCommand('update_region', { region_id: region.region_id, changes: { [key]: value } }).then((result) => {
      if (!result) {
        this._renderInspector();
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Drawer rendering
  // ---------------------------------------------------------------------------

  async _loadRoomLibrary() {
    try {
      const response = await this._getJson(this.urls.rooms);
      this.roomLibrary = Array.isArray(response.data) ? response.data : [];
    } catch (err) {
      this.roomLibrary = [];
      this._showError(err, 'Could not load the room library');
    }
    this._renderRoomLibrary();
  }

  _renderRoomLibrary() {
    const list = this._dom.roomList;
    if (!list) {
      return;
    }
    clearElement(list);
    if (this._dom.roomListEmpty) {
      this._dom.roomListEmpty.hidden = this.roomLibrary.length > 0;
    }
    this.roomLibrary.forEach((room) => {
      const item = makeEl('li', 'dungeon-editor__room-item');
      item.setAttribute('data-room-id', room.room_id);
      item.setAttribute('data-version-id', room.version_id);
      const swatch = makeEl('span', 'dungeon-editor__swatch');
      swatch.style.background = '#475569';
      const label = makeEl('span');
      const link = makeEl('a', 'dungeon-editor__item-link', room.name);
      link.href = this._roomEditorHref(room.room_id);
      link.target = '_blank';
      link.rel = 'noopener';
      label.appendChild(link);
      const meta = makeEl('span', 'dungeon-editor__item-meta', `v${room.version} · ${room.hex_count} hex · ${room.exit_port_count} exit`);
      item.append(swatch, label, meta);
      list.appendChild(item);
    });
  }

  _renderPlacementList() {
    const list = this._dom.placementList;
    if (!list) {
      return;
    }
    clearElement(list);
    const placements = this.model?.placements || [];
    if (this._dom.placementEmpty) {
      this._dom.placementEmpty.hidden = placements.length > 0;
    }
    placements.forEach((placement, index) => {
      const item = makeEl('li', 'dungeon-editor__placement-item');
      item.setAttribute('data-placement-id', placement.placement_id);
      item.setAttribute('aria-selected', placement.placement_id === this.selectedPlacementId ? 'true' : 'false');
      const swatch = makeEl('span', 'dungeon-editor__swatch');
      swatch.style.background = hexColor(placementTint(index, placements.length));
      const label = makeEl('span', null, `${placement.label}${placement.is_level_entrance ? ' (entrance)' : ''}`);
      const meta = makeEl(
        'span',
        'dungeon-editor__item-meta',
        placement.resolved
          ? `(${placement.origin.q}, ${placement.origin.r}) · ${placement.rotation_steps * 60}°`
          : 'unresolved version',
      );
      item.append(swatch, label, meta);
      list.appendChild(item);
    });
  }

  _renderLinkList() {
    const list = this._dom.linkList;
    if (!list) {
      return;
    }
    clearElement(list);
    const links = this.model?.port_links || [];
    if (this._dom.linkEmpty) {
      this._dom.linkEmpty.hidden = !this.model || links.length > 0;
    }
    links.forEach((link) => {
      const item = makeEl('li', 'dungeon-editor__link-item');
      item.setAttribute('data-link-id', link.link_id);
      item.setAttribute('aria-selected', link.link_id === this.selectedLinkId ? 'true' : 'false');
      const label = makeEl('span', null, `${this._placementLabel(link.from.placement_id)}:${link.from.port_id} → ${this._placementLabel(link.to.placement_id)}:${link.to.port_id}`);
      const meta = makeEl('span', 'dungeon-editor__item-meta', `${link.kind} · ${link.direction} · ${link.default_state}`);
      item.append(label, meta);
      list.appendChild(item);
    });
  }

  _renderRegionList() {
    const list = this._dom.regionList;
    if (!list) {
      return;
    }
    clearElement(list);
    const regions = this.model?.regions || [];
    if (this._dom.regionEmpty) {
      this._dom.regionEmpty.hidden = !this.model || regions.length > 0;
    }
    if (this._dom.regionForm) {
      Array.from(this._dom.regionForm.elements).forEach((el) => { el.disabled = !this.model; });
    }
    regions.forEach((region) => {
      const item = makeEl('li', 'dungeon-editor__region-item');
      item.setAttribute('data-region-id', region.region_id);
      item.setAttribute('aria-selected', region.region_id === this.selectedRegionId ? 'true' : 'false');
      const label = makeEl('span', null, region.name);
      const meta = makeEl('span', 'dungeon-editor__item-meta', `${region.region_id} · ${region.placement_ids.length} room(s)`);
      item.append(label, meta);
      list.appendChild(item);
    });
  }

  _renderInspector() {
    const body = this._dom.inspectorBody;
    if (!body) {
      return;
    }
    clearElement(body);
    if (!this.model) {
      body.appendChild(makeEl('p', 'room-editor__hint', 'Load or create a dungeon to begin.'));
      return;
    }
    if (this._linking?.to) {
      this._renderPendingLinkInspector(body);
      return;
    }
    const link = this._selectedLink();
    if (link) {
      this._renderLinkInspector(body, link);
      return;
    }
    const region = this._selectedRegion();
    if (region) {
      this._renderRegionInspector(body, region);
      return;
    }
    const placement = (this.model?.placements || []).find((p) => p.placement_id === this.selectedPlacementId);
    if (!placement) {
      const generatedBy = this.model?.metadata?.generated_by;
      if (generatedBy) {
        body.appendChild(makeEl('p', 'room-editor__hint', `Generated by ${generatedBy.model || 'unknown model'} with seed ${generatedBy.seed ?? '?'}.`));
      }
      body.appendChild(makeEl('p', 'room-editor__hint', 'Select a placement, link or region to inspect it.'));
      return;
    }
    const dl = makeEl('dl', 'dungeon-editor__inspector-grid');
    const rows = [
      ['Label', placement.label],
      ['Room', placement.resolved ? placement.room.name : placement.room_id],
      ['Room id', placement.room_id],
      ['Version', placement.version_id],
      ['Origin', `q=${placement.origin.q} r=${placement.origin.r}`],
      ['Rotation', `${placement.rotation_steps} step(s) = ${placement.rotation_steps * 60}°`],
      ['Entrance', placement.is_level_entrance ? 'yes' : 'no'],
      ['Footprint', placement.resolved ? `${placement.room.hex_count} hexes` : 'unresolved'],
      ['Ports', placement.resolved ? `${placement.room.ports.length}` : 'unresolved'],
      ['Tags', placement.tags.length ? placement.tags.join(', ') : '-'],
    ];
    rows.forEach(([term, value]) => {
      dl.appendChild(makeEl('dt', null, term));
      dl.appendChild(makeEl('dd', null, String(value)));
    });
    body.appendChild(dl);

    const labelField = makeEl('label', 'room-editor__field', 'Label ');
    const labelInput = document.createElement('input');
    labelInput.type = 'text';
    labelInput.maxLength = 200;
    labelInput.value = placement.label;
    labelInput.setAttribute('data-inspector-field', 'label');
    labelField.appendChild(labelInput);
    body.appendChild(labelField);

    const tagsField = makeEl('label', 'room-editor__field', 'Tags (comma separated) ');
    const tagsInput = document.createElement('input');
    tagsInput.type = 'text';
    tagsInput.value = placement.tags.join(', ');
    tagsInput.setAttribute('data-inspector-field', 'tags');
    tagsField.appendChild(tagsInput);
    body.appendChild(tagsField);

    const versions = this.roomLibrary.filter((room) => room.room_id === placement.room_id);
    if (versions.length) {
      const versionField = makeEl('label', 'room-editor__field', 'Published version ');
      const select = document.createElement('select');
      select.setAttribute('data-inspector-field', 'version');
      versions.forEach((room) => {
        const option = document.createElement('option');
        option.value = room.version_id;
        option.textContent = `v${room.version} (${room.hex_count} hex)`;
        option.selected = room.version_id === placement.version_id;
        select.appendChild(option);
      });
      if (!versions.some((room) => room.version_id === placement.version_id)) {
        const option = document.createElement('option');
        option.value = placement.version_id;
        option.textContent = `${placement.version_id} (pinned, not in library)`;
        option.selected = true;
        select.appendChild(option);
      }
      versionField.appendChild(select);
      body.appendChild(versionField);
    }

    const actions = makeEl('div', 'dungeon-editor__inspector-actions');
    const action = (name, text, extraClass = '') => {
      const btn = makeEl('button', `room-editor__button ${extraClass}`.trim(), text);
      btn.type = 'button';
      btn.setAttribute('data-inspector-action', name);
      return btn;
    };
    actions.append(
      action('rotate-ccw', '⟲ 60°'),
      action('rotate-cw', '⟳ 60°'),
      action('toggle-entrance', placement.is_level_entrance ? 'Unset entrance' : 'Set as entrance'),
    );
    if (versions.length) {
      actions.appendChild(action('retarget', 'Retarget to selected version'));
    }
    actions.appendChild(action('remove', 'Remove', 'room-editor__button--danger'));
    body.appendChild(actions);
  }

  /**
   * @param {string} attribute 'data-inspector-field' (edits fire commands on
   *   change) or 'data-link-new' (collected only when "Create link" is pressed).
   */
  _inspectorSelect(attribute, field, options, selected, placeholder = null) {
    const select = document.createElement('select');
    select.setAttribute(attribute, field);
    if (placeholder) {
      const option = document.createElement('option');
      option.value = '';
      option.textContent = placeholder;
      option.selected = true;
      select.appendChild(option);
    }
    options.forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = value.replace(/_/g, ' ');
      option.selected = value === selected;
      select.appendChild(option);
    });
    return select;
  }

  _inspectorField(labelText, control) {
    const field = makeEl('label', 'room-editor__field', `${labelText} `);
    field.appendChild(control);
    return field;
  }

  _inspectorButton(name, text, extraClass = '') {
    const btn = makeEl('button', `room-editor__button ${extraClass}`.trim(), text);
    btn.type = 'button';
    btn.setAttribute('data-inspector-action', name);
    return btn;
  }

  /**
   * Kind remains explicit; ordinary links start open and bidirectional.
   */
  _renderPendingLinkInspector(body) {
    const { exit: from, entry: to } = this._linkEnds();
    const last = this._lastLinkChoice;
    body.appendChild(makeEl('p', 'room-editor__eyebrow', 'New link'));
    const dl = makeEl('dl', 'dungeon-editor__inspector-grid');
    [
      ['From', `${from.label} : ${from.portId} @ (${from.q}, ${from.r}) edge ${from.edge}`],
      ['To', `${to.label} : ${to.portId} @ (${to.q}, ${to.r}) edge ${to.edge}`],
    ].forEach(([term, value]) => {
      dl.appendChild(makeEl('dt', null, term));
      dl.appendChild(makeEl('dd', null, value));
    });
    body.appendChild(dl);
    body.appendChild(this._inspectorField('Kind', this._inspectorSelect('data-link-new', 'kind', LINK_KINDS, last.kind, last.kind ? null : '- choose -')));
    body.appendChild(this._inspectorField('Direction', this._inspectorSelect('data-link-new', 'direction', LINK_DIRECTIONS, last.direction, last.direction ? null : '- choose -')));
    body.appendChild(this._inspectorField('Default state', this._inspectorSelect('data-link-new', 'default_state', LINK_STATES, last.default_state, last.default_state ? null : '- choose -')));
    const actions = makeEl('div', 'dungeon-editor__inspector-actions');
    actions.append(this._inspectorButton('link-create', 'Create link'), this._inspectorButton('link-cancel', 'Cancel'));
    body.appendChild(actions);
  }

  _renderLinkInspector(body, link) {
    body.appendChild(makeEl('p', 'room-editor__eyebrow', 'Link'));
    const dl = makeEl('dl', 'dungeon-editor__inspector-grid');
    [
      ['From', `${this._placementLabel(link.from.placement_id)} : ${link.from.port_id}`],
      ['To', `${this._placementLabel(link.to.placement_id)} : ${link.to.port_id}`],
      ['Link id', link.link_id],
    ].forEach(([term, value]) => {
      dl.appendChild(makeEl('dt', null, term));
      dl.appendChild(makeEl('dd', null, value));
    });
    body.appendChild(dl);
    body.appendChild(this._inspectorField('Kind', this._inspectorSelect('data-inspector-field', 'link-kind', LINK_KINDS, link.kind)));
    body.appendChild(this._inspectorField('Direction', this._inspectorSelect('data-inspector-field', 'link-direction', LINK_DIRECTIONS, link.direction)));
    body.appendChild(this._inspectorField('Default state', this._inspectorSelect('data-inspector-field', 'link-default_state', LINK_STATES, link.default_state)));
    const cost = document.createElement('input');
    cost.type = 'number';
    cost.min = '0';
    cost.max = '100';
    cost.step = '1';
    cost.value = String(link.travel_cost);
    cost.setAttribute('data-inspector-field', 'link-travel_cost');
    body.appendChild(this._inspectorField('Travel cost', cost));
    const description = document.createElement('textarea');
    description.rows = 2;
    description.maxLength = 2000;
    description.value = link.description;
    description.setAttribute('data-inspector-field', 'link-description');
    body.appendChild(this._inspectorField('Description', description));
    const tags = document.createElement('input');
    tags.type = 'text';
    tags.value = link.tags.join(', ');
    tags.setAttribute('data-inspector-field', 'link-tags');
    body.appendChild(this._inspectorField('Tags (comma separated)', tags));
    const actions = makeEl('div', 'dungeon-editor__inspector-actions');
    actions.appendChild(this._inspectorButton('link-unlink', 'Unlink', 'room-editor__button--danger'));
    body.appendChild(actions);
  }

  _renderRegionInspector(body, region) {
    body.appendChild(makeEl('p', 'room-editor__eyebrow', `Region ${region.region_id}`));
    const name = document.createElement('input');
    name.type = 'text';
    name.maxLength = 200;
    name.value = region.name;
    name.setAttribute('data-inspector-field', 'region-name');
    body.appendChild(this._inspectorField('Name', name));
    const description = document.createElement('textarea');
    description.rows = 2;
    description.maxLength = 4000;
    description.value = region.description;
    description.setAttribute('data-inspector-field', 'region-description');
    body.appendChild(this._inspectorField('Description', description));
    const hazard = document.createElement('input');
    hazard.type = 'number';
    hazard.min = '0';
    hazard.max = '10';
    hazard.step = '1';
    hazard.value = String(region.ambient_hazard_level);
    hazard.setAttribute('data-inspector-field', 'region-ambient_hazard_level');
    body.appendChild(this._inspectorField('Ambient hazard level', hazard));

    body.appendChild(makeEl('p', 'room-editor__hint', 'Rooms in this region'));
    const list = makeEl('ul', 'dungeon-editor__checklist');
    (this.model.placements || []).forEach((placement) => {
      const item = makeEl('li');
      const label = makeEl('label');
      const box = document.createElement('input');
      box.type = 'checkbox';
      box.value = placement.placement_id;
      box.checked = region.placement_ids.includes(placement.placement_id);
      box.setAttribute('data-inspector-field', 'region-placement_ids');
      label.append(box, makeEl('span', null, placement.label));
      item.appendChild(label);
      list.appendChild(item);
    });
    body.appendChild(list);
    const actions = makeEl('div', 'dungeon-editor__inspector-actions');
    actions.appendChild(this._inspectorButton('region-remove', 'Remove region', 'room-editor__button--danger'));
    body.appendChild(actions);
  }

  _roomLinksForFinding(finding) {
    const placements = Array.isArray(this.model?.placements) ? this.model.placements : [];
    const byPlacementId = new Map(placements.map((placement) => [
      String(placement?.placement_id || placement?.placementId || ''),
      placement,
    ]));
    const byRoomId = new Map();
    placements.forEach((placement) => {
      const roomId = String(placement?.room_id || placement?.roomId || '').trim();
      if (roomId) byRoomId.set(roomId, placement);
    });
    const subjects = Array.isArray(finding?.subjects) ? finding.subjects : [];
    const rooms = [];
    const seen = new Set();
    subjects.forEach((subject) => {
      const subjectRoomId = String(subject?.room_id || '').trim();
      const placementId = String(subject?.placement_id || subject?.placementId || '').trim();
      const placement = (subjectRoomId && byRoomId.get(subjectRoomId))
        || (placementId && byPlacementId.get(placementId))
        || null;
      const roomId = String(
        subjectRoomId
        || placement?.room_id
        || placement?.roomId
        || '',
      ).trim();
      if (!roomId || seen.has(roomId)) return;
      seen.add(roomId);
      rooms.push({
        room_id: roomId,
        label: placement?.room?.name || placement?.label || roomId,
        href: this._roomEditorHref(roomId),
      });
    });
    return rooms;
  }

  _reportFinding(finding) {
    const severity = finding?.severity === 'warning' ? 'warning' : 'error';
    const details = {
      code: finding?.code || 'unknown',
      severity,
      message: finding?.message || 'Unknown district validation finding.',
      route: finding?.route || null,
      subjects: Array.isArray(finding?.subjects) ? finding.subjects : [],
      hex: finding?.hex || null,
      pointer: finding?.pointer || null,
    };
    return this._submitNaturalLanguageMessage(
      `Fix this district validation ${severity}. Finding details: ${JSON.stringify(details)}`,
    );
  }

  _reportCheck(stage, check) {
    const label = String(check?.label || check?.id || 'authoring check');
    const detail = String(check?.detail || '').trim();
    const field = String(check?.field || '').trim();
    const context = detail ? ` (${detail})` : '';
    const field_request = field ? ` Set the ${field} field to a suitable value.` : '';
    return this._submitNaturalLanguageMessage(
      `Complete stage ${Number(stage)} district authoring check: ${label}${context}.${field_request}`,
    );
  }

  _renderPublicationReadiness(err = null) {
    const status = this._dom.publishReadiness;
    if (!status) {
      return;
    }
    if (!this.model) {
      status.className = 'room-editor__validation-item';
      status.textContent = 'Load a draft before publishing.';
      if (this._dom.publishButton) {
        this._dom.publishButton.disabled = true;
      }
      return;
    }
    status.className = 'room-editor__validation-item';
    if (err) {
      status.classList.add('room-editor__validation-item--error');
      status.textContent = `${err.message || 'Readiness unavailable'} (${err.code || 'readiness_unavailable'})`;
    } else if (!this.draft?.draft_id || this.draft.status === 'published') {
      status.textContent = 'Edit the published dungeon to start a draft before publishing.';
    } else if (!this.publicationReadiness) {
      status.textContent = 'Checking publication readiness...';
    } else if (this.publicationReadiness.ready) {
      status.classList.add('room-editor__validation-item--ok');
      status.textContent = 'Ready to publish.';
      if (this._dom.publishVersion) {
        this._dom.publishVersion.value = this.publicationReadiness.suggested_version || '1.0.0';
      }
      if (this._dom.publishVersionLabel) {
        this._dom.publishVersionLabel.textContent = `Next: ${this._dom.publishVersion?.value || this.publicationReadiness.suggested_version || '1.0.0'}.`;
      }
    } else {
      const blockers = this.publicationReadiness.blockers || [];
      status.classList.add('room-editor__validation-item--error');
      status.textContent = blockers.length === 0
        ? 'Publication readiness is not satisfied.'
        : `${blockers.length} publication ${blockers.length === 1 ? 'blocker remains' : 'blockers remain'}. Resolve ${blockers.length === 1 ? 'it' : 'them'} in the stages list.`;
    }
    if (this._dom.publishButton) {
      this._dom.publishButton.disabled = this._busy || !this.publicationReadiness?.ready || !this.model;
    }
    if (this._dom.publishShortcutButton) {
      this._dom.publishShortcutButton.disabled = this._busy || !this.model;
      this._dom.publishShortcutButton.title = this.publicationReadiness?.ready
        ? `Ready to publish as ${this.publicationReadiness.suggested_version || '1.0.0'}.`
        : 'Open publication readiness and resolve blockers.';
    }
  }

  // ---------------------------------------------------------------------------
  // GM assistant (dungeon_editor surface of the editor GM harness)
  // ---------------------------------------------------------------------------

  /**
   * Re-grounds the assistant on the server's view of the draft. The panel never
   * keeps its own copy of draft state: every turn is grounded from the same
   * draft the manual tools mutate, through the same DungeonEditorService.
   */
  async _refreshGmContext() {
    if (!this._gm || !this.draft?.draft_id || !this.urls.gm) {
      if (this._gm) {
        this._gm.context = null;
        this._gm.manifest = null;
      }
      this._renderGmContext();
      if (this.draft?.status === 'published' && this.model?.dungeon_id) {
        this._setGmState('Published district loaded. Send a request to start an editable draft.');
      }
      return;
    }
    const url = `${this._draftUrl('gm')}?profile=${encodeURIComponent(this._gmProfile())}`;
    const draftId = this.draft.draft_id;
    try {
      const result = await this._getJson(url);
      if (this.draft?.draft_id !== draftId) return;
      this._gm.context = result?.data?.context_snapshot || null;
      this._gm.manifest = this._gm.context?.tools || null;
      if (this._gm.restoredDraftId !== this.draft.draft_id) {
        this._gm.restoredDraftId = this.draft.draft_id;
        restoreEditorGmConversation(this._dom.gmTranscript, result?.data?.conversation, {
          onSelectOption: (selectionText) => this._submitNaturalLanguageMessage(selectionText),
        });
      }
      this._renderGmContext();
      this._renderGmToolset();
      this._renderGenerationReadiness();
      this._setGmState(`Grounded on revision ${this._gm.context?.draft?.revision ?? '?'}.`);
    } catch (err) {
      if (this.draft?.draft_id !== draftId) return;
      this._gm.context = null;
      this._gm.manifest = null;
      this._renderGmContext();
      this._renderGmToolset();
      this._renderGenerationReadiness();
      this._setGmState(`Context unavailable: ${err?.message || 'unknown error'}${err?.code ? ` (${err.code})` : ''}`, 'error');
    }
  }

  _gmProfile() {
    return 'editing';
  }

  _generationToolAvailable() {
    const families = this._gm?.manifest?.families;
    if (!families || typeof families !== 'object') {
      return null;
    }
    return Object.values(families).some((tools) => Array.isArray(tools)
      && tools.some((tool) => (tool?.name || tool?.tool_name) === 'generate_site'));
  }

  _generationControlBlocker() {
    if (!this.urls.gm) {
      return 'The Dungeon Editor server endpoint is not configured.';
    }
    if (this._generationToolAvailable() === false) {
      return String(this.settings.selectedStorylineDraftId || '').trim()
        ? 'The Dungeon Editor server has not advertised storyline site generation.'
        : 'The Dungeon Editor server has not advertised the canonical layout-generation tool.';
    }
    return '';
  }

  _regenerationToolAvailable() {
    const families = this._gm?.manifest?.families;
    if (!families || typeof families !== 'object') {
      return null;
    }
    return Object.values(families).some((tools) => Array.isArray(tools)
      && tools.some((tool) => (tool?.name || tool?.tool_name) === 'regenerate_district_ground'));
  }

  _renderGenerationReadiness() {
    this._syncGenerationControls();
    const select = this._dom?.generateTheme;
    const profile = String(select?.value || 'dungeon').trim() || 'dungeon';
    const selectedOption = select?.selectedOptions?.[0];
    const profileLabel = String(selectedOption?.textContent || profile).trim() || profile;
    if (this._dom?.generateProfile) {
      this._dom.generateProfile.textContent = `Selected profile: ${profileLabel}.`;
    }

    const blocker = this._generationControlBlocker();
    const status = this._dom?.generateReadiness;
    if (status) {
      const providerError = this._lastGmError && /generation_provider/.test(String(this._lastGmError.code || this._lastGmError.message || ''));
      if (blocker) {
        status.textContent = `${blocker} The Actor Editor owns actor creation, and canonical generation also requires a configured provider.`;
        status.dataset.statusLevel = 'error';
      } else if (this._busy) {
        status.textContent = 'Generation is temporarily disabled while the Dungeon Editor server processes this request. Actor authoring stays in the Actor Editor; the canonical provider runs server-side.';
        status.dataset.statusLevel = 'info';
      } else if (providerError) {
        status.textContent = 'The server reported a canonical generation provider dependency failure. Check provider configuration before retrying; actors remain owned by the Actor Editor.';
        status.dataset.statusLevel = 'error';
      } else {
        const toolAvailable = this._generationToolAvailable();
        status.textContent = toolAvailable === true
          ? `${String(this.settings.selectedStorylineDraftId || '').trim() ? 'The storyline site generator' : 'The canonical layout generator'} is available. Provider readiness is checked when generation runs; actors are managed separately in the Actor Editor.`
          : 'Server and provider readiness are not verified until generation runs. Actors are managed separately in the Actor Editor.';
        status.dataset.statusLevel = toolAvailable === true ? 'success' : 'info';
      }
    }
    if (this._dom?.generateBtn) {
      this._dom.generateBtn.disabled = this._busy || !!blocker;
      this._dom.generateBtn.title = blocker || (this._busy
        ? 'Waiting for the Dungeon Editor server to finish the current operation.'
        : 'Generate a preview using the selected profile and canonical generation provider.');
    }

    if (this._dom?.regenerateDistrictBtn) {
      const toolAvailable = this._regenerationToolAvailable();
      const isDistrict = String(this.draft?.dungeon?.kind || this.model?.kind || '').trim() === 'district';
      const hasDistrictIdentity = Boolean(
        this.draft?.dungeon_id
        || this.model?.dungeon_id
        || this.settings?.selectedDungeonId
      );
      const regenerationBlocker = !hasDistrictIdentity
        ? 'Load a district first.'
        : (!isDistrict ? 'Regeneration is available only for district drafts.' : '')
          || (toolAvailable === false ? 'The server has not advertised district regeneration.' : '');
      this._dom.regenerateDistrictBtn.disabled = this._busy || !!regenerationBlocker;
      this._dom.regenerateDistrictBtn.title = regenerationBlocker
        || 'Replace the generated district ground and keep authored room placements.';
    }
  }

  _syncGenerationControls() {
    const storylineScoped = String(this.settings.selectedStorylineDraftId || '').trim() !== '';
    const setFieldVisibility = (field, visible) => {
      if (field) field.hidden = !visible;
      field?.querySelectorAll?.('input, textarea, select').forEach((control) => {
        control.disabled = !visible;
      });
    };

    setFieldVisibility(this._dom.generatePromptField, true);
    setFieldVisibility(this._dom.generateRoomCountField, true);
    setFieldVisibility(this._dom.generateSeedField, true);
    setFieldVisibility(this._dom.generateOpenings, storylineScoped);
    if (this._dom.generateRoomCount) {
      if (storylineScoped && !this._generationRoomCountTouched) {
        this._dom.generateRoomCount.value = '';
        this._dom.generateRoomCount.placeholder = 'Derived from story';
        this._dom.generateRoomCount.min = '1';
      }
      else if (!storylineScoped && this._dom.generateRoomCount.value === '') {
        this._dom.generateRoomCount.value = '3';
        this._dom.generateRoomCount.placeholder = '';
        this._dom.generateRoomCount.min = '3';
      }
    }

    const select = this._dom.generateTheme;
    if (select) {
      const draftId = String(this.model?.draft_id || this.draft?.draft_id || '');
      if (draftId !== this._generationProfileDraftId) {
        this._generationProfileDraftId = draftId;
        this._generationProfileTouched = false;
      }
      const modelProfile = String(
        this.model?.metadata?.site_generation_profile_id
        || (this.model?.kind === 'district'
          ? (Number(this.model?.metadata?.level_id) === 0 ? 'forest' : 'cave')
          : this.model?.theme)
        || 'forest',
      ).trim().toLowerCase();
      const desiredProfile = Array.from(select.options).some((option) => option.value === modelProfile)
        ? modelProfile
        : 'forest';
      const desiredOption = Array.from(select.options).find((option) => option.value === desiredProfile);
      const selectedProfile = desiredOption && !desiredOption.disabled
        ? desiredProfile
        : (Array.from(select.options).find((option) => !option.disabled)?.value || '');
      if (!this._generationProfileTouched && selectedProfile && selectedProfile !== select.value) {
        select.value = selectedProfile;
      }
    }
    if (this._dom.groundProfile) {
      const levelId = Number(this.model?.metadata?.level_id);
      const requiredProfile = Number.isInteger(levelId) ? (levelId === 0 ? 'forest' : 'cave') : 'forest';
      Array.from(this._dom.groundProfile.options).forEach((option) => {
        option.disabled = option.textContent.includes('(planned)')
          || (option.value !== requiredProfile);
      });
      this._dom.groundProfile.value = requiredProfile;
      const isForest = requiredProfile === 'forest';
      [this._dom.groundDistributionField, this._dom.groundWallPercentField, this._dom.groundGrassPercentField]
        .forEach((field) => {
          if (field) field.hidden = !isForest;
        });
      if (this._dom.groundCaveSummary) {
        this._dom.groundCaveSummary.hidden = isForest;
      }
      if (this._dom.groundRouteSummary) {
        this._dom.groundRouteSummary.textContent = isForest
          ? 'Default route terrain: Dirt.'
          : 'Default route terrain: Rough stone.';
      }
    }

    if (this._dom.generateBtn) {
      this._dom.generateBtn.textContent = storylineScoped
        ? 'Generate site'
        : 'Generate site';
    }
    if (this._dom.generateDependencies) {
      this._dom.generateDependencies.textContent = storylineScoped
        ? 'Generation builds from the linked context. Explicit prompt, seed, room-count, and site-profile values override compatible derived defaults; actor and object behavior remains profile/context-derived.'
        : 'Generation uses the selected profile on the Dungeon Editor server and requires a configured canonical generation provider. Actors are owned by the Character / Actor Editor; this layout plan does not create actors.';
    }
  }

  _currentStatus() {
    return this._gm?.context?.current_state ?? this.draft?.authoring_status ?? null;
  }

  _allFindings(status) {
    const sources = [
      status?.findings,
      this._gm?.context?.validation_summary?.findings,
      this.model?.validation?.findings,
      this.draft?.validation?.findings,
      this.publicationReadiness?.blockers,
      this.publicationReadiness?.validation?.findings,
    ];
    const seen = new Set();
    const findings = [];
    sources.flatMap((source) => (Array.isArray(source) ? source : [])).forEach((finding) => {
      if (!finding || finding.severity === 'info') {
        return;
      }
      const key = JSON.stringify([
        finding.code || '',
        finding.severity || '',
        finding.message || '',
        finding.route || '',
        finding.pointer || '',
        finding.hex ? `${finding.hex.q},${finding.hex.r}` : '',
        finding.subjects || null,
        finding.stage ?? null,
      ]);
      if (seen.has(key)) {
        return;
      }
      seen.add(key);
      findings.push(finding);
    });
    return findings;
  }

  _statusCardOptions(status) {
    const storylineDraftId = String(this.settings.selectedStorylineDraftId || '').trim();
    const attachDistrictUrl = this.urls.attachDistrict || '/api/dungeon-editor/districts/attach';
    return {
      storylineDraftId,
      storylineDraftEditable: this.settings.selectedStorylineDraftEditable === true,
      worldEditorUrl: this.urls.worldEditor || '/dungeoncrawler/world-editor',
      districtEditorUrl: this.urls.districtEditor || '/dungeoncrawler/dungeon-editor/{dungeon_id}',
      attachDistrictUrl,
      onAttachDistrict: async (row, destination) => {
        if (!storylineDraftId) {
          throw new Error('storyline_draft_required');
        }
        this._setStatus(`Attaching ${row.name || row.dungeon_id} to the storyline…`);
        await this._postJson(attachDistrictUrl, {
          dungeon_id: row.dungeon_id,
          storyline_draft_id: storylineDraftId,
        });
        window.location.assign(destination);
      },
      onAdjoiningDistrictError: (error) => {
        this._showError(error, 'Could not attach adjoining district');
      },
      findings: this._allFindings(status),
      warningBusy: this._warningNeedsRefresh || (this._busy && !this._warningQueueActive),
      warningNotice: this._warningNeedsRefresh
        ? 'The server may still be processing a warning decision. Reload the page before trying again.'
        : (this._warningQueueActive
          ? 'Waiting on the server to save warning decisions. You can queue other warnings.'
          : ''),
      pendingWarningIds: this._pendingWarningIds,
      onWarningDecision: (id, accepted, snapshot) => this._decideWarning(id, accepted, snapshot),
      onReportFinding: (finding) => this._reportFinding(finding),
      onEditCheckField: (stage, field) => this._openAuthoringStage(stage, field),
      onReportCheck: (stage, check) => this._reportCheck(stage, check),
      roomLinksForFinding: (finding) => this._roomLinksForFinding(finding),
      onRevalidate: async (kind, id) => {
        if (kind !== 'room') {
          return null;
        }
        const envelope = await this._invokeGmTool('revalidate_child_rooms', {
          room_id: id,
          profile: 'editing',
        }, false);
        if (!envelope) {
          throw new Error('validation_request_failed');
        }
        const result = envelope?.tool_result || null;
        const refreshed = result?.rooms?.find((row) => row.room_id === id) || null;
        const rooms = this._gm.context?.current_state?.rooms;
        if (refreshed && Array.isArray(rooms)) {
          this._gm.context.current_state.rooms = rooms.map((room) => (
            room.room_id === id ? { ...room, ...refreshed } : room
          ));
          this._renderGmContext();
        }
        return result;
      },
    };
  }

  _renderStageStatus(status = this._currentStatus()) {
    renderEditorDraftStatus(this._dom.gmStatus, status, this._statusCardOptions(status));
    this._makeStagesInteractive(status);
  }

  _renderGmContext() {
    const body = this._dom.gmContext;
    if (!body) {
      return;
    }
    clearElement(body);
    const context = this._gm?.context;
    const status = this._currentStatus();
    this._renderStageStatus(status);
    if (!context) {
      body.appendChild(makeEl('p', 'room-editor__hint', 'No grounded context loaded.'));
      return;
    }
    const list = makeEl('ul', 'room-editor__gm-context-list');
    const rows = [
      ['Dungeon', `${context.dungeon?.name || '(unnamed)'} [${context.draft?.dungeon_id || 'unbound'}]`],
      ['Revision', String(context.draft?.revision ?? '?')],
      ['Status', String(context.draft?.status || '?')],
      ['Placements', String(context.dungeon?.placement_count ?? 0)],
      ['Entrances', String((context.dungeon?.level_entrances || []).length)],
      ['Links', String(context.dungeon?.port_link_count ?? 0)],
      ['Regions', String(context.dungeon?.region_count ?? 0)],
      ['Published', context.publication?.has_published_version ? 'yes' : 'no'],
      ['Authority', context.authority_boundary?.mutation_gateway || '?'],
    ];
    rows.forEach(([label, value]) => {
      list.appendChild(makeEl('li', null, `${label}: ${value}`));
    });
    body.appendChild(list);
  }

  /**
   * Renders the server-declared toolset. The manifest is authoritative: the
   * panel never invents tool names, so assistant parity with the manual editor
   * is always exactly what the surface registry exposes.
   */
  _renderGmToolset() {
    renderEditorGmToolset(this._dom.gmTools, this._gm?.manifest);
  }

  _setGmState(text, level = 'info') {
    if (this._dom.gmState) {
      this._dom.gmState.textContent = text;
      this._dom.gmState.setAttribute('data-status-level', level);
    }
  }

  _appendGmMessage(kind, text, detail) {
    return appendEditorGmMessage(this._dom.gmTranscript, kind, text, detail);
  }

  /**
   * Classifies one composer submission.
   *
   * A message whose first token is a registered tool name is an explicit tool
   * call (`<tool_name> {json arguments}`). Anything else is a natural-language
   * intent, which the harness routes according to the author's request.
   */
  _parseGmMessage(raw) {
    return parseEditorGmMessage(raw, this._gm?.manifest);
  }

  async _submitGmMessage() {
    const raw = String(this._dom.gmInput?.value || '').trim();
    rememberEditorGmMessage(this._dom.gmInput);
    if (!raw) {
      this._setGmState('Enter a message before sending.', 'warning');
      this._dom.gmInput?.focus();
      return;
    }
    if (this._submittingGm) {
      this._setGmState('Already sending this request to the GM…', 'info');
      return;
    }
    if (this._busy) {
      this._setGmState('Waiting for the current district operation to finish…', 'warning');
      return;
    }
    this._submittingGm = true;
    if (this._dom.gmSend) {
      this._dom.gmSend.disabled = true;
      this._dom.gmSend.textContent = 'Sending to GM…';
    }
    this._dom.gmPanel?.setAttribute('aria-busy', 'true');
    this._appendGmMessage('user', raw);
    if (this._dom.gmInput) {
      this._dom.gmInput.value = '';
    }
    this._setGmPendingMessage('Waiting on the Game Master Agent to respond…');
    this._setGmState('Waiting on the Game Master Agent to respond…', 'info');
    try {
      return await this._submitGmMessageRequest(raw);
    }
    finally {
      this._submittingGm = false;
      this._clearGmPendingMessage();
      this._dom.gmPanel?.setAttribute('aria-busy', 'false');
      if (this._dom.gmSend) {
        this._dom.gmSend.disabled = this._busy;
        this._dom.gmSend.textContent = 'Send to GM';
      }
    }
  }

  async _submitGmMessageRequest(raw) {
    if (this._draftLoadPromise) {
      this._setGmState('Waiting on the district editor to finish loading…');
      await this._draftLoadPromise;
    }
    if (this.draft?.status === 'published' || (!this.draft?.draft_id && this.model?.dungeon_id)) {
      this._setGmPendingMessage('Starting an editable district draft…');
      this._setGmState('Starting an editable district draft…', 'info');
      try {
        await this._trackDraftLoad(this._ensureMutableDraft());
      } catch (error) {
        this._appendGmMessage(
          'error',
          `Could not start an editable draft: ${error?.message || 'unknown error'}`,
        );
        return;
      }
    }
    if (!this.draft?.draft_id) {
      const fallbackDungeonId = this._dom.dungeonSelect?.value || this.settings.selectedDungeonId || '';
      if (fallbackDungeonId) {
        await this.loadDungeon(fallbackDungeonId);
      }
    }
    if (!this.draft?.draft_id && this._isDungeonCreationRequest(raw)) {
      this._setGmPendingMessage('Starting a new district draft for this request…');
      this._setGmState('Starting a new district draft for this request…', 'info');
      try {
        await this.newDungeon();
      } catch (error) {
        this._appendGmMessage(
          'error',
          `Could not start a new district draft: ${error?.message || 'unknown error'}`,
        );
        return;
      }
    }
    if (!this.draft?.draft_id) {
      this._appendGmMessage('error', 'Load or create a dungeon before using the assistant.');
      return;
    }
    if (this._gmRefreshPromise) {
      this._setGmPendingMessage('Loading Game Master Agent tools…');
      await this._gmRefreshPromise;
    }
    if (!this._gm?.context) {
      this._setGmPendingMessage('Loading Game Master Agent context…');
      await this._refreshGmContext();
    }
    let parsed = null;
    try {
      parsed = this._parseGmMessage(raw);
    } catch (err) {
      this._appendGmMessage('error', err.message);
      return;
    }
    if (parsed.kind === 'natural_language' && !this._gm.context?.assistant?.natural_language_available) {
      this._appendGmMessage('error', 'Natural-language requests are unavailable. Run a tool directly, e.g. "validate_dungeon".');
      return;
    }
    if (parsed.kind === 'natural_language') {
      await this._sendGmRequest({ type: 'natural_language', utterance: parsed.utterance }, false, 'assistant');
      return;
    }
    await this._invokeGmTool(parsed.toolName, parsed.args, !!this._dom.gmDryRun?.checked);
  }

  _isDungeonCreationRequest(raw) {
    const text = String(raw || '').trim().toLowerCase();
    if (!text) {
      return false;
    }
    const createVerb = /\b(?:create|new|start|build|make)\b/u.test(text);
    if (!createVerb) {
      return false;
    }
    return /\b(?:district|dungeon|site|map|village|town|cottage|road)\b/u.test(text);
  }

  async _submitNaturalLanguageMessage(utterance) {
    const prompt = String(utterance || '').trim();
    if (!prompt) {
      return;
    }
    this._appendGmMessage('user', prompt);
    await this._sendGmRequest({ type: 'natural_language', utterance: prompt }, false, 'assistant');
  }

  async _invokeGmTool(toolName, args, dryRun, background = false) {
    return this._sendGmRequest(
      { type: 'tool_call', tool_name: toolName, arguments: args || {} },
      !!dryRun,
      toolName,
      background,
    );
  }

  _setGmPendingMessage(text) {
    if (this._gmPendingMessage?.parentElement) {
      this._gmPendingMessage.textContent = text;
      this._dom.gmTranscript?.scrollTo?.({
        top: this._dom.gmTranscript.scrollHeight,
        behavior: 'smooth',
      });
      return this._gmPendingMessage;
    }
    this._gmPendingMessage = this._appendGmMessage('tool', text);
    return this._gmPendingMessage;
  }

  _clearGmPendingMessage() {
    this._gmPendingMessage?.remove();
    this._gmPendingMessage = null;
  }

  async _regenerateDistrictGround() {
    const traceId = globalThis.crypto?.randomUUID?.()
      || `regenerate-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    if (this._draftLoadPromise) {
      try {
        await this._draftLoadPromise;
      } catch (error) {
        this._setStatus(`District load failed: ${error?.message || 'unknown error'}`, 'error');
        return null;
      }
    }
    if (this._busy) {
      this._setStatus('Wait for the current district operation to finish.', 'info');
      return null;
    }
    if (!window.confirm('Regenerate the district ground now? Existing generated ground will be replaced; authored room placements will be kept.')) {
      console.info('[DungeonEditor][Regenerate]', { traceId, stage: 'cancelled' });
      return null;
    }
    console.info('[DungeonEditor][Regenerate]', {
      traceId,
      stage: 'click',
      draftId: this.draft?.draft_id || null,
      dungeonId: this.draft?.dungeon_id || this.model?.dungeon_id || null,
      revision: this.draft?.revision ?? this.model?.revision ?? null,
    });
    this._setRegenerationOverlay(true);
    try {
      if (this.draft?.status === 'published' || !this.draft?.draft_id) {
        console.info('[DungeonEditor][Regenerate]', { traceId, stage: 'create-editable-draft' });
        const editable = await this._trackDraftLoad(this._ensureMutableDraft());
        if (!editable?.draft_id) {
          throw new Error('The district could not be opened as an editable draft.');
        }
      }
      const revision = Number(this.draft?.revision ?? this.model?.revision);
      if (!Number.isInteger(revision)) {
        throw new Error('The district draft revision is unavailable.');
      }
      const wallPercent = Number.parseInt(this._dom.groundWallPercent?.value || '20', 10);
      const grassPercent = Number.parseInt(this._dom.groundGrassPercent?.value || '40', 10);
      if (wallPercent + grassPercent > 100) {
        throw new Error('Wall and grass percentages must total 100% or less.');
      }
      this._setGenerationFeedback('Regenerating district ground…', 'info');
      console.info('[DungeonEditor][Regenerate]', {
        traceId,
        stage: 'gm-tool-request',
        draftId: this.draft.draft_id,
        revision,
      });
      const envelope = await this._invokeGmTool(
        'regenerate_district_ground',
        {
          expected_revision: revision,
          trace_id: traceId,
          ...(this._dom.groundSeed?.value !== '' ? { seed: Number.parseInt(this._dom.groundSeed.value, 10) } : {}),
          distribution: String(this._dom.groundDistribution?.value || 'clustered'),
          wall_percent: wallPercent,
          grass_percent: grassPercent,
          route_width: Number.parseInt(this._dom.groundRouteWidth?.value || '3', 10),
        },
        false,
      );
      if (!envelope) {
        throw this._lastGmError || new Error('District regeneration failed.');
      }
      console.info('[DungeonEditor][Regenerate]', {
        traceId,
        stage: 'gm-tool-response',
        revision: envelope.tool_result?.revision ?? null,
        generationSeed: envelope.tool_result?.generation_seed || null,
      });
      await this.refresh({ preserveViewport: true });
      await this._refreshPlaceImage();
      const ground = (this.model?.placements || [])
        .map((placement) => placement?.room)
        .find((room) => room?.room_type === 'street');
      const terrainCounts = (ground?.hexes || []).reduce((counts, hex) => {
        const terrain = String(hex?.terrain_type || 'unknown');
        counts[terrain] = (counts[terrain] || 0) + 1;
        return counts;
      }, {});
      console.info('[DungeonEditor][Regenerate]', {
        traceId,
        stage: 'refresh-complete',
        revision: this.model?.revision ?? null,
        placementVersion: (this.model?.placements || [])[0]?.version_id || null,
        terrainCounts,
      });
      const result = envelope.tool_result || {};
      const removed = Number(result.removed_ground_placements || 0);
      const variation = String(result.generation_seed || '').slice(0, 8);
      const message = `Forest district regenerated at revision ${result.revision ?? '?'}`
        + `${variation ? ` (variation ${variation})` : ''}.`
        + ` ${removed} prior generated placement${removed === 1 ? '' : 's'} replaced.`
        + ' Display is now showing the active draft.';
      this._setGenerationFeedback(message, 'success');
      this._setStatus(message, 'success');
      return envelope;
    } catch (error) {
      const message = error?.message || 'District regeneration failed.';
      console.error('[DungeonEditor][Regenerate]', {
        traceId,
        stage: 'failed',
        message,
        code: error?.code || null,
      });
      this._setGenerationFeedback(message, 'error');
      this._setStatus(message, 'error');
      return null;
    } finally {
      this._setRegenerationOverlay(false);
    }
  }

  async _generateDungeonLayout() {
    const prompt = String(this._dom.generatePrompt?.value || '').trim();
    const storylineDraftId = String(this.settings.selectedStorylineDraftId || '').trim();
    if (!prompt && !storylineDraftId) {
      const message = 'Enter a generation prompt first.';
      this._setStatus(message, 'error');
      this._setGenerationFeedback(message, 'error');
      return null;
    }
    const args = {
      prompt,
      theme: String(this._dom.generateTheme?.value || '').trim(),
    };
    const roomCount = String(this._dom.generateRoomCount?.value || '').trim();
    if (roomCount !== '') {
      args.room_count = Number.parseInt(roomCount, 10);
    }
    const seed = String(this._dom.generateSeed?.value || '').trim();
    if (seed !== '') {
      args.seed = Number.parseInt(seed, 10);
    }
    const levelOpenings = [];
    if (this._dom.generateOpenAbove?.checked) {
      levelOpenings.push('above');
    }
    if (this._dom.generateOpenBelow?.checked) {
      levelOpenings.push('below');
    }
    if (levelOpenings.length > 0 && !storylineDraftId) {
      const message = 'Adjacent level openings require a storyline-linked dungeon site. Select a storyline draft, then generate.';
      this._setStatus(message, 'error');
      this._setGenerationFeedback(message, 'error');
      return null;
    }
    const startedAt = Date.now();
    const fail = (message, error = null) => {
      const failure = error instanceof Error
        ? error
        : new Error(String(error?.message || message));
      this._lastGmError = failure;
      this._setStatus(message, 'error');
      this._setGenerationFeedback(message, 'error');
      return null;
    };
    if (this._dom.reviewGeneratedPlanBtn) {
      this._dom.reviewGeneratedPlanBtn.hidden = true;
    }
    if (this._draftLoadPromise) {
      this._setGenerationFeedback('Waiting for the dungeon editor to finish loading…', 'info');
      try {
        await this._draftLoadPromise;
      } catch (error) {
        return fail(`Dungeon editor load failed: ${error?.message || 'unknown error'}`, error);
      }
    }
    if (this._busy) {
      return fail('Another editor operation is still running. Wait for it to finish, then generate the plan.');
    }
    const hasDungeonIdentity = () => Boolean(this.draft?.dungeon_id || this.model?.dungeon_id);
    const needsEditableDraft = () => this.draft?.status === 'published'
      || (!this.draft?.draft_id && hasDungeonIdentity());
    const startEditableDraft = async () => {
      this._setGenerationFeedback('Starting an editable dungeon draft…', 'info');
      this._setBusy(true);
      try {
        const draft = await this._trackDraftLoad(this._ensureMutableDraft());
        if (!draft?.draft_id) {
          return fail('Dungeon identity is required before generating a layout.');
        }
        return draft;
      } catch (error) {
        return fail(`Could not start an editable draft: ${error?.message || 'unknown error'}`, error);
      } finally {
        this._setBusy(false);
      }
    };
    try {
      if (needsEditableDraft()) {
        const ensured = await startEditableDraft();
        if (!ensured) return null;
      }
      if (!this.draft?.draft_id) {
        const fallbackDungeonId = this._dom.dungeonSelect?.value || this.settings.selectedDungeonId || '';
        if (fallbackDungeonId) {
          this._setGenerationFeedback(`Loading dungeon ${fallbackDungeonId}…`, 'info');
          await this.loadDungeon(fallbackDungeonId);
          if (needsEditableDraft()) {
            const ensured = await startEditableDraft();
            if (!ensured) return null;
          }
        }
      }
      if (!this.draft?.draft_id) {
        return fail('Load or create a dungeon before generating a layout.');
      }
      this._setGenerationFeedback('Saving pending hex edits before generating…', 'info');
      try {
        await this._waitForHexSaveQueue();
      } catch (error) {
        return fail(
          `Pending hex edits could not be saved before generation: ${error?.message || 'unknown error'}`,
          error,
        );
      }
      if (this._busy) {
        return fail('Another editor operation is still running. Wait for it to finish, then generate the plan.');
      }
      this._waitingOnGenerator = true;
      this._setGenerationFeedback('Selecting published rooms and checking connections…', 'info');
      if (storylineDraftId) {
        this._setGenerationFeedback('Building the site from the storyline brief…', 'info');
      }
      const progressTimer = window.setInterval(() => {
        const elapsed = Math.max(1, Math.round((Date.now() - startedAt) / 1000));
        this._setGenerationFeedback(
          storylineDraftId
            ? `Building the storyline site… ${elapsed}s elapsed.`
            : `Generating the dungeon plan… ${elapsed}s elapsed.`,
          'info',
        );
      }, 5000);
      try {
        this._lastGmError = null;
        return await this._generateSite(storylineDraftId, args, startedAt);
      } catch (error) {
        return fail(error?.message || 'Dungeon generation failed.', error);
      } finally {
        window.clearInterval(progressTimer);
        this._waitingOnGenerator = false;
      }
    } catch (error) {
      return fail(error?.message || 'Dungeon generation failed.', error);
    }
  }

  async _generateSite(storylineDraftId, args, startedAt) {
    // A storyline is optional context. Every round goes through the same site
    // tool and applies to the active district draft.
    const maxRounds = 32;
    const theme = String(this._dom.generateTheme?.value || '').trim();
    const levelOpenings = [];
    if (this._dom.generateOpenAbove?.checked) {
      levelOpenings.push('above');
    }
    if (this._dom.generateOpenBelow?.checked) {
      levelOpenings.push('below');
    }
    for (let round = 0; round < maxRounds; round += 1) {
      const revision = Number.isInteger(this.draft?.revision)
        ? this.draft.revision
        : Number(this.model?.revision);
      if (!Number.isInteger(revision)) {
        throw new Error('The dungeon draft revision is unavailable. Reload and try again.');
      }
      const toolArguments = {
        expected_revision: revision,
        profile_id: String(args.theme || theme || 'dungeon').trim(),
        prompt: String(args.prompt || '').trim(),
      };
      if (storylineDraftId) {
        toolArguments.context_source = 'storyline';
        toolArguments.context_id = storylineDraftId;
      }
      if (Number.isInteger(args.room_count)) {
        toolArguments.room_count = args.room_count;
      }
      if (Number.isInteger(args.seed)) {
        toolArguments.seed = args.seed;
      }
      if (levelOpenings.length > 0) {
        toolArguments.level_openings = levelOpenings;
      }
      const envelope = await this._invokeGmTool('generate_site', toolArguments, false);
      if (!envelope) {
        throw this._lastGmError || new Error('Dungeon generation failed.');
      }
      const result = envelope.tool_result || {};
      if (result.state === 'building_rooms') {
        const built = Array.isArray(result.rooms_built_now) ? result.rooms_built_now.length : 0;
        const waiting = Array.isArray(result.rooms_waiting) ? result.rooms_waiting.length : 0;
        const elapsed = Math.max(1, Math.round((Date.now() - startedAt) / 1000));
        const next = typeof result.next_step === 'string' ? result.next_step.trim() : '';
        const progress = `Built ${built} story room${built === 1 ? '' : 's'} in ${elapsed}s.`
          + `${waiting > 0 ? ` ${waiting} still queued.` : ''}${next ? ` ${next}` : ''}`;
        this._setGenerationFeedback(progress, 'info');
        if (Number.isInteger(result.final_revision) && this.draft) {
          this.draft.revision = result.final_revision;
        }
        continue;
      }
      if (result.state === 'laid_out') {
        const placed = Number.isInteger(result.placed_rooms) ? result.placed_rooms : 0;
        const valid = result.is_valid === true;
        const findings = Array.isArray(envelope.validation?.findings)
          ? envelope.validation.findings.length
          : 0;
        const elapsed = Math.max(1, Math.round((Date.now() - startedAt) / 1000));
        const findingText = valid
          ? ' Publication checks pass.'
          : (findings > 0
            ? ` ${findings} validation finding${findings === 1 ? ' requires' : 's require'} review.`
            : ' Validation findings require review.');
        const next = typeof result.next_step === 'string' && result.next_step.trim() !== ''
          ? ` ${result.next_step.trim()}`
          : '';
        const transitions = Array.isArray(result.level_openings?.transitions)
          ? result.level_openings.transitions
          : [];
        const openingText = transitions.length > 0
          ? ` Adjacent openings: ${transitions.map((transition) => `${transition.direction} level ${transition.target_level_id} (${transition.created ? 'created' : 'connected'})`).join(', ')}.`
          : '';
        const siteLabel = storylineDraftId ? 'Story site' : 'Site';
        const message = `${siteLabel} laid out in ${elapsed}s: ${placed} room${placed === 1 ? '' : 's'} placed.${findingText}${openingText}${next}`;
        this._setGenerationFeedback(message, 'success');
        this._setStatus(message, 'success');
        return envelope;
      }
      throw new Error(typeof result.next_step === 'string' && result.next_step.trim() !== ''
        ? result.next_step.trim()
        : 'Dungeon generation returned an unexpected result.');
    }
    throw new Error('The site is still building rooms. Run Generate again to continue.');
  }

  _setGenerationFeedback(message, level = 'info') {
    if (!this._dom.generateStatus) {
      return;
    }
    this._dom.generateStatus.textContent = String(message || '');
    this._dom.generateStatus.dataset.statusLevel = level;
    this._dom.generateStatus.hidden = !message;
  }

  _setRegenerationOverlay(active) {
    const locked = Boolean(active);
    if (this._dom.regenerationOverlay) {
      this._dom.regenerationOverlay.hidden = !locked;
    }
    this._dom.mapView?.setAttribute('aria-busy', locked ? 'true' : 'false');
    this.container.toggleAttribute('data-regenerating', locked);
  }

  /**
   * Posts one request envelope and folds the response into shared editor state.
   *
   * A mutating tool goes through the same DungeonEditorService authority as
   * manual editing, so after it reports a new revision the read model is
   * re-fetched exactly as it is after a manual command.
   */
  async _sendGmRequest(intent, dryRun, label, background = false) {
    if (!this.draft?.draft_id) {
      const message = 'Load or create a dungeon before using the assistant.';
      this._lastGmError = new Error(message);
      this._appendGmMessage('error', message);
      return null;
    }
    if (!this.urls.gm) {
      const message = 'Editor GM harness endpoint is not configured.';
      this._lastGmError = new Error(message);
      this._appendGmMessage('error', message);
      return null;
    }
    if (this._busy && !background) {
      const message = 'Another request is still running.';
      this._lastGmError = new Error(message);
      this._appendGmMessage('error', message);
      return null;
    }
    const body = buildEditorGmRequest({
      toolId: 'dungeon_editor',
      draftId: this.draft.draft_id,
      validationProfile: this._gmProfile(),
      scope: {
        storyline_draft_id: String(this.settings.selectedStorylineDraftId || '').trim(),
      },
      intent,
      dryRun,
    });

    if (!background) {
      this._dom.gmPanel?.setAttribute('aria-busy', 'true');
      this._setGmPendingMessage('Game Master Agent response pending…');
    }
    const requestText = String(intent?.utterance || intent?.author_message || '').trim();
    const roomDelegatePending = intent?.type === 'natural_language'
      && /\b(?:rooms?|option\s+\d+|continuation|create|build)\b/i.test(requestText);
    const progressMessage = !background && roomDelegatePending
      ? this._appendGmMessage('tool', 'Room Agent is working on this request…')
      : null;
    const skipToolMessages = new Set();
    if (!background && intent?.type === 'tool_call' && intent.tool_name) {
      const initialToolMessage = describeEditorGmToolCall(intent.tool_name, intent.arguments || {});
      this._appendGmMessage('tool', initialToolMessage);
      skipToolMessages.add(initialToolMessage);
    }

    if (!background) {
      this._setBusy(true);
      const generatorLabel = label === 'generate_dungeon_layout' || label === 'build_site_from_story_brief';
      this._setGmState(generatorLabel ? 'Waiting on generator (LLM)…' : `Running ${label}...`);
    }
    let envelope = null;
    try {
      const result = await this._postJson(this._draftUrl('gm'), body);
      envelope = result?.data || {};
    } catch (err) {
      this._clearGmPendingMessage();
      if (!background) this._dom.gmPanel?.setAttribute('aria-busy', 'false');
      progressMessage?.remove();
      if (!background) this._setBusy(false);
      this._lastGmError = err;
      if (progressMessage) {
        progressMessage.textContent = 'Room Agent finished processing this request.';
        progressMessage.classList.add('editor-gm-agent__message--complete');
      }
      this._appendGmMessage('error', `${label} failed: ${err?.message || 'unknown error'}${err?.code ? ` (${err.code})` : ''}`, err?.findings || undefined);
      this._setGmState('Last request failed.', 'error');
      if (err?.status === 409 || err?.code === 'district_draft_revision_conflict') {
        await this.refresh().catch(() => {});
      }
      return null;
    }
    this._clearGmPendingMessage();
    if (!background) this._dom.gmPanel?.setAttribute('aria-busy', 'false');
    this._lastGmError = null;
    if (!background) this._setBusy(false);

    this._gm.context = envelope.context_snapshot || this._gm.context;
    this._gm.manifest = this._gm.context?.tools || this._gm.manifest;
    if (background) {
      const applied = envelope.tool_result?.final_revision;
      if (Number.isInteger(applied) && !dryRun && applied !== this.model?.revision) {
        this.model.revision = applied;
        if (this.draft) {
          this.draft.revision = applied;
        }
        if (this._dom.revision) {
          const hexCount = Object.keys(this.model?.occupancy || {}).length;
          this._dom.revision.textContent = `rev ${applied} · ${hexCount.toLocaleString()} hexes · ${this.model.placements.length} rooms · ${(this.model.port_links || []).length} links`;
        }
      }
      return envelope;
    }
    this._renderGmContext();
    this._renderGmToolset();
    renderEditorGmToolCalls(
      this._dom.gmTranscript,
      envelope.tool_calls || envelope.tool_result?.tool_calls || [],
      { skipMessages: skipToolMessages },
    );

    if (Array.isArray(envelope.command_plan) && envelope.command_plan.length) {
      this._setGmPlan(envelope.command_plan);
    }
    if (envelope.tool_result?.intent === 'clarification') {
      renderEditorGmClarification(this._dom.gmTranscript, envelope.tool_result, {
        onSelectOption: (selectionText) => this._submitNaturalLanguageMessage(selectionText),
      });
    } else if (typeof envelope.tool_result?.assistant_response === 'string' && envelope.tool_result.assistant_response.trim() !== '') {
      this._appendGmMessage('assistant', envelope.tool_result.assistant_response.trim(), envelope.tool_result);
    } else {
      this._appendGmMessage(dryRun ? 'info' : 'success', `${label} → ${envelope.route_family}`, envelope.tool_result);
    }
    this._renderGmProposal(envelope.tool_result);
    if (!envelope.tool_result?.assistant_response && envelope.tool_result?.intent !== 'clarification') {
      (envelope.messages || []).forEach((message) => {
        this._appendGmMessage(message.level === 'error' ? 'error' : 'info', message.text);
      });
    }

    const applied = envelope.tool_result?.final_revision;
    if (envelope.tool_result?.tool === 'decide_dungeon_warnings' && envelope.tool_result.saved && !dryRun) {
      await this.refresh().catch((err) => this._showError(err, 'Reload after warning review failed'));
    } else if (Number.isInteger(applied) && !dryRun && applied !== this.model?.revision) {
      // Assistant-applied commands join the same undo history as manual ones.
      (envelope.tool_result.receipts || []).forEach((receipt) => {
        if (receipt.command_type === 'undo') {
          this._redoStack.push(receipt.command_id);
        } else {
          this._history.push(receipt.command_id);
          if (receipt.command_type !== 'redo') {
            this._redoStack = [];
          }
        }
      });
      this._setStatus(`Assistant applied ${label} (revision ${applied}).`, 'info');
      await this.refresh().catch((err) => this._showError(err, 'Reload after assistant apply failed'));
    } else {
      this._setGmState(`Grounded on revision ${this._gm.context?.draft?.revision ?? '?'}.`);
    }
    return envelope;
  }

  /**
   * Renders an approval affordance for a mutating tool the assistant proposed
   * but is not allowed to run. Approval re-sends the call as an explicit
   * tool_call intent, so the mutation is always author-authorised.
   */
  _renderGmProposal(result) {
    renderEditorGmProposal(this._dom.gmTranscript, result, {
      onApprove: (proposal) => this._invokeGmTool(proposal.tool_name, proposal.arguments || {}, false),
    });
  }

  _setGmPlan(plan) {
    this._gm.plan = plan;
    const panel = this._dom.gmPlan;
    const list = this._dom.gmPlanList;
    if (!panel || !list) {
      return;
    }
    clearElement(list);
    if (!plan || !plan.length) {
      panel.hidden = true;
      return;
    }
    plan.forEach((step) => {
      list.appendChild(makeEl('li', null, `${step.command_type}: ${step.rationale || ''}`));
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
   * so the author approves on evidence rather than on the rationale text.
   */
  async _previewGmPlan() {
    if (!this._gm.plan?.length) {
      this._appendGmMessage('error', 'There is no proposed plan to preview.');
      return;
    }
    await this._invokeGmTool('preview_command_plan', {
      commands: this._gmPlanCommands(),
      profile: this._gmProfile(),
    }, false);
  }

  async _applyGmPlan() {
    if (!this._gm.plan?.length) {
      this._appendGmMessage('error', 'There is no proposed plan to apply.');
      return;
    }
    const commands = this._gmPlanCommands().map(({ type, payload }) => ({ type, payload }));
    const result = await this._invokeGmTool('apply_dungeon_commands', {
      expected_revision: this._gm.context?.draft?.revision ?? this.model?.revision,
      commands,
    }, false);
    if (result) {
      this._setGmPlan(null);
    }
  }

  // ---------------------------------------------------------------------------
  // Status / transport
  // ---------------------------------------------------------------------------

  async _decideWarning(id, accepted, snapshot) {
    const state = this._gm.context?.current_state ?? this.draft?.authoring_status ?? null;
    if (this._warningNeedsRefresh
      || (!this._warningQueueActive && this._busy)
      || !this.draft?.draft_id
      || this.draft.draft_id !== snapshot?.draft_id
      || snapshot?.revision !== state?.revision
      || snapshot?.reviewable_warnings?.[id]?.accepted !== accepted
      || this._pendingWarningIds.has(id)) {
      return;
    }
    this._pendingWarningIds.add(id);
    const expectedAccepted = Boolean(accepted);
    const optimisticAccepted = !expectedAccepted;
    const optimisticState = typeof structuredClone === 'function'
      ? structuredClone(state)
      : JSON.parse(JSON.stringify(state));
    if (optimisticState?.reviewable_warnings?.[id]) {
      optimisticState.reviewable_warnings[id].accepted = optimisticAccepted;
    }
    if (this.draft) {
      this.draft.authoring_status = optimisticState;
    }
    if (this._gm.context) {
      this._gm.context.current_state = optimisticState;
    }
    this._renderGmContext();
    const notice = this.container.querySelector('[data-editor-warning-notice]');
    const message = optimisticAccepted ? 'Warning accepted. Saving in background.' : 'Warning reopened. Saving in background.';
    if (notice) notice.textContent = message;
    this._setStatus(message, 'info');

    const persist = async () => {
      const response = await this._postJson(this._draftUrl('warningDecision'), {
        expected_revision: snapshot.revision,
        warning_ids: Object.keys(state.reviewable_warnings || {}),
        warning_id: id,
        expected_accepted: expectedAccepted,
        decision: optimisticAccepted ? 'accept' : 'reopen',
      });
      const result = response.data;
      if (!result?.saved || result?.current_state?.reviewable_warnings?.[id]?.accepted !== optimisticAccepted) {
        throw new Error('The server did not confirm the warning decision.');
      }
      const serverState = result.current_state;
      const localState = this._gm.context?.current_state ?? this.draft?.authoring_status ?? {};
      const mergedState = {
        ...serverState,
        reviewable_warnings: {
          ...(serverState.reviewable_warnings || {}),
        },
      };
      for (const pendingId of this._pendingWarningIds) {
        const localWarning = localState?.reviewable_warnings?.[pendingId];
        if (localWarning && mergedState.reviewable_warnings[pendingId]) {
          mergedState.reviewable_warnings[pendingId] = {
            ...mergedState.reviewable_warnings[pendingId],
            accepted: Boolean(localWarning.accepted),
          };
        }
      }
      if (this.draft) {
        this.draft.authoring_status = mergedState;
      }
      if (this._gm.context) {
        this._gm.context.current_state = mergedState;
      }
      if (notice) notice.textContent = result.assistant_response || 'Warning decision saved.';
      this._setStatus(result.assistant_response || 'Warning decision saved.', 'info');
    };
    // The local decision is authoritative for the player interaction. Server
    // persistence runs without blocking the editor or waiting on GM context.
    void persist().catch((error) => {
      this._warningNeedsRefresh = true;
      const failure = `Warning was ${optimisticAccepted ? 'accepted' : 'reopened'} locally, but saving failed: ${error.message}. Refresh before publishing.`;
      if (notice) notice.textContent = failure;
      this._showError(error, 'Warning background save failed');
    }).finally(() => {
      this._pendingWarningIds.delete(id);
      this._renderGmContext();
    });
  }

  _setBusy(busy) {
    this._busy = busy;
    [this._dom.loadBtn, this._dom.newBtn, this._dom.dungeonSelect, this._dom.historyBtn, this._dom.historySelect, this._dom.publishButton, this._dom.publishShortcutButton, this._dom.generateBtn, this._dom.regenerateDistrictBtn, this._dom.gmSend].forEach((el) => {
      if (el) {
        el.disabled = busy;
      }
    });
    if (this._dom.placeImageBtn) this._dom.placeImageBtn.disabled = busy || !this.model;
    this.container.querySelectorAll('[data-editor-finding-report]').forEach((button) => {
      button.disabled = busy;
    });
    setInlineWarningAvailability(
      this.container.querySelector('[data-editor-warning-review]'),
      busy && !this._warningQueueActive,
      this._warningQueueActive
        ? 'Waiting on the server to save warning decisions. You can queue other warnings.'
        : (busy ? 'Waiting on the district editor to finish its current operation.' : ''),
    );
    if (this._dom.generateBtn) {
      const storylineScoped = String(this.settings.selectedStorylineDraftId || '').trim() !== '';
      this._dom.generateBtn.textContent = busy && this._waitingOnGenerator
        ? 'Waiting on generator (LLM)…'
        : 'Generate site';
    }
    if (this._dom.reviewGeneratedPlanBtn && busy) {
      this._dom.reviewGeneratedPlanBtn.hidden = true;
    }
    this._updateHistoryButtons();
    this._renderSelectionBar();
    this._renderPublicationReadiness();
    this._renderGenerationReadiness();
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
    const rejected = Array.isArray(err?.findings) ? err.findings : [];
    let detail = '';
    if (rejected.length > 0) {
      const finding = rejected[0];
      const where = finding.hex ? ` @ (${finding.hex.q}, ${finding.hex.r})` : (finding.pointer ? ` at ${finding.pointer}` : '');
      const more = rejected.length > 1 ? ` (+${rejected.length - 1} more)` : '';
      detail = ` [rejected] ${finding.message}${where} (${finding.code})${more}`;
    }
    this._setStatus(`${prefix}: ${err?.message || 'Unknown error'}${code}${detail}`, 'error');
    console.error('[DungeonEditorShell]', err);
  }

  async _getJson(url, loadToken = null) {
    const res = await fetch(this._loadUrl(url, loadToken), {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      cache: 'no-store',
    });
    return this._parseResponse(res);
  }

  async _postJson(url, body, loadToken = null) {
    const res = await fetch(this._loadUrl(url, loadToken), {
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

  _loadUrl(url, token) {
    if (!token) return url;
    return `${url}${url.includes('?') ? '&' : '?'}load_token=${encodeURIComponent(token)}`;
  }

  async _parseResponse(res) {
    let json = null;
    try {
      json = await res.json();
    } catch (_err) {
      json = null;
    }
    if (!res.ok) {
      const err = new Error(json?.error?.message || `Request failed with status ${res.status}.`);
      err.code = json?.error?.code || `http_${res.status}`;
      err.status = res.status;
      err.findings = json?.error?.findings || null;
      throw err;
    }
    return json || {};
  }
}
