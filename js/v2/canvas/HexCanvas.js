/**
 * @file canvas/HexCanvas.js
 *
 * PIXI.js application setup, hex grid rendering, and coordinate math.
 *
 * Scene layer contract (deterministic z-order):
 *   background   |  5  | world  | Room art
 *   hex          | 10  | world  | Terrain base hexes
 *   grid         | 20  | world  | Grid lines, coordinates
 *   props        | 25  | world  | Static scene props
 *   object       | 30  | world  | Entity tokens
 *   fx           | 35  | world  | Fog, lighting, FX
 *   ui           | 40  | world  | World-space UI overlays
 *   interaction  | 45  | world  | Hit areas, pointer capture
 *   hud          | 50  | screen | Fixed HUD (compass, banner)
 *
 * World-space layers (5–45) move together on pan/zoom.
 * Screen-space layers (50+) stay fixed.
 *
 * Fires bus events:
 *   canvas:hex-hovered  — { q, r }
 *   canvas:hex-out      — { q, r }
 *   canvas:hex-clicked  — { q, r, button }
 *   canvas:hex-released — { q, r } (pointer released over a hex)
 *   canvas:port-clicked — { placementId, portId, kind, q, r, edge, button }
 *                         (level-map port markers only, see _renderMapAggregate)
 *   canvas:port-released — { placementId, portId } (pointer released over a
 *                         level-map port marker)
 *   canvas:zoom-changed — { scale }
 *
 * Scene API:
 *   setScene({ scene, renderer }) — replace the canonical scene
 *   applyPatch(patch, scene)      — apply a validated scene patch
 *   setViewport(camera, size)     — apply a canonical camera
 *   render(options)               — explicitly render a scene
 */

/* global PIXI */


const MIN_VISUAL_ELEVATION_FT = -20;
const MAX_VISUAL_ELEVATION_FT = 20;
const ELEVATION_SCREEN_PX_PER_FT = 0.75;
const ELEVATION_Z_ORDER_STRIDE = 10000000;

// Injected renderer distance check. GameShell wires it from the shared
// h3-scope-status-utils module; without it nothing is evicted.
const shouldEvictH3District = (districtId, activeDistrictIds, distanceFn, margin) => (
  typeof globalThis.ForsetiH3ScopeStatusUtils?.shouldEvictH3District === 'function'
    ? globalThis.ForsetiH3ScopeStatusUtils.shouldEvictH3District(districtId, activeDistrictIds, distanceFn, margin) === true
    : false
);

export class HexCanvas {
  /**
   * @param {HTMLElement} container
   * @param {import('../GameEventBus').GameEventBus} bus
   * @param {object} config
   * @param {number} [config.hexSize=30]
   * @param {number} [config.gridWidth=20]
   * @param {number} [config.gridHeight=20]
   * @param {number} [config.minZoom=0.5]
   * @param {number} [config.maxZoom=3.0]
   * @param {number} [config.backgroundColor=0x1a1a2e]
   */
  constructor(container, bus, config = {}) {
    this.container = container;
    this.bus = bus;
    this.config = {
      hexSize: config.hexSize ?? 30,
      gridWidth: config.gridWidth ?? 20,
      gridHeight: config.gridHeight ?? 20,
      minZoom: config.minZoom ?? 0.5,
      maxZoom: config.maxZoom ?? 3.0,
      backgroundColor: config.backgroundColor ?? 0x1a1a2e,
      showCoordinates: config.showCoordinates ?? false,
      showGrid: config.showGrid ?? true,
      showHexIndicators: config.showHexIndicators ?? true,
      interactivePassiveScope: config.interactivePassiveScope ?? false,
      stagePanEnabled: config.stagePanEnabled ?? true,
      wheelZoomEnabled: config.wheelZoomEnabled ?? true,
      wheelZoomHandler: typeof config.wheelZoomHandler === 'function'
        ? config.wheelZoomHandler
        : null,
    };

    /** @type {PIXI.Application|null} */
    this.app = null;

    // World-space layer containers (pan/zoom together)
    this.backgroundContainer = null;
    this.hexContainer = null;
    this.gridContainer = null;
    this.propsContainer = null;
    this._terrainTextures = new Map();
    this.objectContainer = null;
    this.fxContainer = null;
    this.uiContainer = null;
    this.interactionContainer = null;

    // Screen-space HUD (fixed)
    this.hudContainer = null;

    /** @type {PIXI.Container|null} Banner container in HUD */
    this._roomBanner = null;
    this.currentRoom = null;
    this.currentRoomId = null;
    this.currentMapVisualState = null;
    this._stairHexesByRoom = new Map();
    this._renderedRoomCellPositions = new Map();
    this.currentDisplayResolution = 14;
    this._resolutionSelect = null;
    /** @type {PIXI.Container|null} Hexes leaving the loaded scope, fading out. */
    this._fadeOutContainer = null;
    this._renderedHexByPosition = new Map();
    this._renderedHexByH3 = new Map();
    this._hexFades = new Set();
    this._hexFadeTick = null;

    /**
     * Level-map aggregate from the additive `map:changed` contract. When set it
     * takes precedence over currentRoom in generateHexGrid(). The Room Editor
     * and the gameplay Map tab never emit map:changed, so their rendering path
     * is untouched. The canvas knows nothing about dungeons, drafts, or
     * commands: every hex here is already in level space.
     * @type {{mapId: string|null, placements: Array, ports: Array, objects: Array, links: Array, occupancy: object}|null}
     */
    this.currentMap = null;
    this.geographicCells = null;
    this._scene = null;
    this._rendererPayload = null;

    this._unsubs = [];
    // H3 streaming scope renderer state: district outline layer, ready-scope
    // districts, post-swap eviction bookkeeping and renderer-only memory.
    this._h3DistrictLayer = null;
    this._h3RenderedDistricts = new Map();
    this._h3EvictedCount = 0;
    /** Renderer-only cache of evicted district hexes (never persistent state). */
    this._h3EvictedDistrictMemory = new Map();
    this._h3DistanceFn = typeof config.h3Distance === 'function' ? config.h3Distance : null;
    this._lastRoomTransitionId = '';
    this._wheelHandler = null;
    this._leaveHandler = null;
    this._contextMenuHandler = null;
    this._panEnabled = true;
    this._invalidWaypointMarker = null;
    this._invalidWaypointTimer = null;

    // World-space hover inspector UI
    this._hoverHexOutline = null;
    this._hoverHexTooltip = null;
    this._hoverHexTooltipBg = null;
    this._hoverHexTooltipText = null;
    this._movementBandOverlay = null;
    this._sourceMapSerial = 0;
    this._hexVisualOffsets = new Map();
  }

  // ---------------------------------------------------------------------------
  // Public: lifecycle
  // ---------------------------------------------------------------------------

  /** Initialize PIXI app, build scene layers, generate initial hex grid. */
  init() {
    if (!window.PIXI) {
      console.warn('[HexCanvas] PIXI not loaded — canvas will not initialize');
      return;
    }

    this._initPixiApp();
    this._hoverHexOutline = null;
    this._hoverHexTooltip = null;
    this._hoverHexTooltipBg = null;
    this._hoverHexTooltipText = null;
    this._buildSceneLayers();
    this._bindH3ScopeStatus();
    this._setupPanZoom();
    this._contextMenuHandler = (event) => this._handleContextMenuEvent(event);
    this.container?.addEventListener('contextmenu', this._contextMenuHandler);
    this.generateHexGrid();
    this.drawCompassRose();

  }

  destroy() {
    this._sourceMapSerial += 1;
    this._stopHexFades();
    this._unsubs.forEach((fn) => fn());
    this._unsubs = [];
    this._hoverHexOutline = null;
    this._hoverHexTooltip = null;
    this._hoverHexTooltipBg = null;
    this._hoverHexTooltipText = null;

    if (this.app) {
      if (this._wheelHandler) {
        this.app.view.removeEventListener('wheel', this._wheelHandler);
      }
      if (this._leaveHandler) {
        this.app.view.removeEventListener('mouseleave', this._leaveHandler);
      }
      if (this._contextMenuHandler) {
        this.container?.removeEventListener('contextmenu', this._contextMenuHandler);
      }
      if (this._invalidWaypointTimer !== null) {
        globalThis.clearTimeout(this._invalidWaypointTimer);
        this._invalidWaypointTimer = null;
      }
      this._invalidWaypointMarker?.destroy?.({ children: true });
      this._invalidWaypointMarker = null;
      this.app.destroy(true, { children: true, texture: true, baseTexture: true });
      this.app = null;
    }
  }

  // ---------------------------------------------------------------------------
  // Public: world manipulation (called by GameShell for pan/zoom)
  // ---------------------------------------------------------------------------

  /**
   * Move all world-space layers together (pan).
   * @param {number} x
   * @param {number} y
   */
  setWorldPosition(x, y) {
    for (const layer of this._worldLayers()) {
      layer.x = x;
      layer.y = y;
    }
  }

  /**
   * Scale all world-space layers together (zoom).
   * @param {number} scale
   */
  setWorldScale(scale) {
    for (const layer of this._worldLayers()) {
      layer.scale.set(scale);
    }
    this._scaleMapRoomLabels(scale);
  }

  setWorldRotation(radians) {
    const rotation = Number(radians);
    if (!Number.isFinite(rotation)) {
      throw new Error(`[HexCanvas] setWorldRotation requires a finite number, got ${radians}`);
    }
    for (const layer of this._worldLayers()) {
      layer.rotation = rotation;
    }
  }

  getWorldScale() {
    return Number(this.hexContainer?.scale?.x || 1);
  }

  getWorldPosition() {
    return {
      x: Number(this.hexContainer?.x || 0),
      y: Number(this.hexContainer?.y || 0),
    };
  }

  zoomBy(factor) {
    const next = Math.min(
      this.config.maxZoom,
      Math.max(this.config.minZoom, this.getWorldScale() * Number(factor || 1)),
    );
    this.setWorldScale(next);
    this.bus.emit('canvas:zoom-changed', { scale: next });
    return next;
  }

  panBy(x, y) {
    const position = this.getWorldPosition();
    this.setWorldPosition(position.x + Number(x || 0), position.y + Number(y || 0));
    return this.getWorldPosition();
  }

  /**
   * Keeps level-map room names readable when zoomed out: a label grows as the
   * map shrinks, up to four times its drawn size.
   */
  _scaleMapRoomLabels(scale) {
    const size = Math.min(4, Math.max(1, 1 / (Number(scale) || 1)));
    (this.propsContainer?.children || []).forEach((child) => {
      if (child.name === 'mapRoomLabel') {
        child.scale.set(size);
      }
    });
  }

  setPanEnabled(enabled) {
    this._panEnabled = enabled !== false;
  }

  _handleContextMenuEvent(event) {
    const view = this.app?.view;
    if (event?.target && view && event.target !== view && !view.contains?.(event.target)) {
      return;
    }
    event?.preventDefault?.();
    const rect = view?.getBoundingClientRect?.();
    const screen = this.app?.renderer?.screen;
    if (!rect || !screen || rect.width <= 0 || rect.height <= 0) return false;
    const globalX = (event.clientX - rect.left) * (screen.width / rect.width);
    const globalY = (event.clientY - rect.top) * (screen.height / rect.height);
    const axial = this.globalToAxial(globalX, globalY);
    if (!axial) return false;
    this.bus.emit('canvas:hex-contextmenu', {
      q: axial.q,
      r: axial.r,
      clientX: event.clientX,
      clientY: event.clientY,
    });
    return true;
  }

  globalToWorldPoint(globalX, globalY) {
    if (!this.hexContainer || !window.PIXI || !Number.isFinite(Number(globalX)) || !Number.isFinite(Number(globalY))) {
      return null;
    }
    const point = new PIXI.Point(Number(globalX), Number(globalY));
    const local = this.hexContainer.toLocal(point);
    return {
      x: Number(local?.x || 0),
      y: Number(local?.y || 0),
    };
  }

  globalToAxial(globalX, globalY) {
    const worldPoint = this.globalToWorldPoint(globalX, globalY);
    if (!worldPoint) {
      return null;
    }
    return this.pixelToVisualAxial(worldPoint.x, worldPoint.y);
  }

  /**
   * Resize the PIXI renderer to the current container box.
   *
   * Hidden-tab initialization can produce stale canvas dimensions; this
   * method rebinds renderer geometry once the map panel is visible.
   */
  resizeToContainer() {
    if (!this.app || !this.container) {
      return;
    }

    const width = Math.max(1, Number(this.container.clientWidth || 800));
    const height = Math.max(1, Number(this.container.clientHeight || 600));
    const previousWidth = Number(this.app.screen?.width || width);
    const previousHeight = Number(this.app.screen?.height || height);
    if (width === previousWidth && height === previousHeight) {
      return;
    }

    const previousCenterX = previousWidth / 2;
    const previousCenterY = previousHeight / 2;
    const anchorLayer = this.hexContainer;
    const previousOffsetX = Number(anchorLayer?.x || 0) - previousCenterX;
    const previousOffsetY = Number(anchorLayer?.y || 0) - previousCenterY;

    this.app.renderer.resize(width, height);
    this.app.stage.hitArea = this.app.screen;

    const nextCenterX = width / 2;
    const nextCenterY = height / 2;
    this.setWorldPosition(nextCenterX + previousOffsetX, nextCenterY + previousOffsetY);
    this.drawCompassRose();
  }

  /**
   * Display already projected native geographic cell boundaries.
   */
  setGeographicCells(cells) {
    if (!Array.isArray(cells) || cells.some((cell) => !cell.id
      || !Array.isArray(cell.center) || cell.center.length !== 2 || !cell.center.every(Number.isFinite)
      || !Array.isArray(cell.vertices) || cell.vertices.length < 3
      || cell.vertices.some((point) => !Array.isArray(point) || point.length !== 2
        || !point.every(Number.isFinite)))) {
      throw new Error('Invalid geographic cell geometry.');
    }
    this.geographicCells = cells;
    this.generateHexGrid();
  }

  /**
   * Replace the complete scene and optional renderer-only payload.
   * Renderer payload is reserved for geometry that is not in map-scene-v1.
   */
  setScene({ scene, renderer = null } = {}) {
    if (!scene || typeof scene !== 'object') {
      throw new Error('[HexCanvas] setScene requires a scene');
    }
    this._scene = scene;
    this._rendererPayload = renderer && typeof renderer === 'object' ? renderer : null;
    this._h3ScopeStatus = null;
    this.currentMapVisualState = renderer?.mapVisualState
      && typeof renderer.mapVisualState === 'object'
      ? renderer.mapVisualState
      : null;
    const scopeResolution = Number(this.currentMapVisualState?.map_meta?.h3_scope?.display_resolution || 14);
    this.currentDisplayResolution = scopeResolution === 9 ? 9 : 14;

    // Snapshot districts currently rendered so the post-swap eviction can
    // release only leaving renderer memory (never persistent state).
    const leavingDistricts = new Map();
    for (const hex of Array.from(this.hexContainer?.children || [])) {
      const data = hex?.roomHexData || {};
      const district = data.h3_r10 || data.district_id || data.h3_index_res9;
      if (!district) continue;
      const key = String(district);
      if (!leavingDistricts.has(key)) leavingDistricts.set(key, []);
      leavingDistricts.get(key).push(hex);
    }
    if (leavingDistricts.size > 0) this._h3LeavingDistricts = leavingDistricts;

    if (renderer?.geographicCells !== undefined) {
      this.setGeographicCells(renderer.geographicCells);
      return;
    }

    this.geographicCells = null;
    const getList = (value) => Array.isArray(value) ? value : [];
    const cells = getList(scene.cells);
    if (this.currentMapVisualState?.map_meta?.h3_scope) {
      this.currentRoom = null;
      this.currentRoomId = String(
        this.currentMapVisualState.map_meta.active_room_id
        || scene.sceneId
        || scene.scene_id
        || ''
      );
    } else if (cells.length > 0) {
      this.currentRoom = {
        room_id: scene.sceneId || scene.scene_id || null,
        name: scene.sceneId || scene.scene_id || null,
        hexes: cells.map((cell) => {
          const match = /^axial:(-?\d+),(-?\d+)$/.exec(String(cell.cell_key || ''));
          if (!match) return null;
          return {
            q: Number(match[1]),
            r: Number(match[2]),
            terrain_type: cell.terrain_type,
            visible: cell.visible !== false,
            is_visible: cell.visible !== false,
          };
        }).filter(Boolean),
      };
      this.currentRoomId = String(scene.sceneId || scene.scene_id || '');
    } else {
      this.currentRoom = null;
      this.currentRoomId = null;
    }

    if (renderer?.mapAggregate && typeof renderer.mapAggregate === 'object') {
      this.currentMap = renderer.mapAggregate;
    } else {
      this.currentMap = null;
    }
    this.generateHexGrid();
  }

  /** Apply a scene patch envelope to a scene-backed renderer. */
  applyPatch(patch, scene = null) {
    if (!patch || typeof patch !== 'object') {
      throw new Error('[HexCanvas] applyPatch requires a patch');
    }
    if (!this._scene && !scene) {
      throw new Error('[HexCanvas] applyPatch requires setScene() first');
    }
    if (scene) {
      this._scene = scene;
    }
    const operations = Array.isArray(patch.operations) ? patch.operations : [];
    for (const operation of operations) {
      if (operation.op === 'set_camera') {
        this.setViewport(operation.camera);
        this.bus.emit('canvas:zoom-changed', {
          scale: Number(operation.camera?.zoom || 1),
        });
      } else if (operation.op === 'set_asset' && operation.asset?.kind === 'terrain') {
        const key = String(operation.asset.asset_key || '').replace(/^terrain:/, '');
        if (operation.asset.status === 'available' && operation.asset.url) {
          this._terrainTextures.set(key, operation.asset.url);
          this.generateHexGrid();
        }
      }
    }
  }

  /** Apply a MapScene camera directly to the world-space layers. */
  setViewport(camera, viewportSize = null) {
    if (!camera || typeof camera !== 'object') {
      throw new Error('[HexCanvas] setViewport requires a camera');
    }
    const size = viewportSize
      || (this.app?.screen?.width > 0 && this.app?.screen?.height > 0
        ? { width: this.app.screen.width, height: this.app.screen.height }
        : camera.viewport_size);
    if (!camera.center || !size) {
      throw new Error('[HexCanvas] setViewport requires camera.center and viewport size');
    }
    const zoom = Number(camera.zoom);
    if (!Number.isFinite(zoom) || zoom <= 0) {
      throw new Error(`[HexCanvas] setViewport requires zoom > 0, got ${camera.zoom}`);
    }
    const rotation = Number(camera.rotation_degrees || 0) * Math.PI / 180;
    this.setWorldRotation(-rotation);
    this.setWorldScale(zoom);
    this.setWorldPosition(
      size.width / 2 - zoom * (camera.center.x * Math.cos(rotation) + camera.center.y * Math.sin(rotation)),
      size.height / 2 - zoom * (-camera.center.x * Math.sin(rotation) + camera.center.y * Math.cos(rotation)),
    );
  }

  /** Explicit scene render entry point. */
  render({ scene = this._scene, renderer = this._rendererPayload } = {}) {
    if (scene) {
      this.setScene({ scene, renderer });
    }
  }

  // ---------------------------------------------------------------------------
  // Public: hex grid
  // ---------------------------------------------------------------------------

  /**
   * (Re)generate the full hex grid.
   * Clears existing hexes, emits no bus events.
   */
  generateHexGrid() {
    if (!this.hexContainer) return;
    if (this.nativeScopeRefreshPending) return;

    this.hexContainer.sortableChildren = true;
    this._stairHexesByRoom = new Map();
    this._renderedRoomCellPositions = new Map();
    const roomHexes = _getRoomHexes(this.currentRoom);
    const roomHexIndex = _indexRoomHexes(roomHexes);
    const roomId = String(this.currentRoomId || '');
    this._stairHexesByRoom.set('', roomHexIndex);
    if (roomId) {
      this._stairHexesByRoom.set(roomId, roomHexIndex);
    }

    const mapSerial = ++this._sourceMapSerial;
    if (this._h3ScopeStatus) this._h3ScopeStatus = null;
    this._h3RenderedDistricts = new Map();
    this._geographicHoverGraphic = null;
    this._renderedHexByPosition = new Map();
    this._renderedHexByH3 = new Map();
    this.backgroundContainer?.removeChildren().forEach((child) => child.destroy({ children: true }));
    const previousHexes = this.hexContainer.removeChildren();
    this._hexVisualOffsets.clear();
    this.gridContainer.removeChildren().forEach((child) => child.destroy({ children: true }));
    this.propsContainer?.removeChildren().forEach((child) => child.destroy({ children: true }));
    this._hideHexHoverInfo();

    try {
      this._renderHexGrid(mapSerial);
    }
    finally {
      this.hexContainer.sortChildren?.();
      this._crossFadeHexes(previousHexes);
      this._unloadStaleChunks();
    }
    this._syncH3DistrictOverlay();
    if (!this._h3ScopeStatus && !this.nativeScopeRefreshPending) {
      this._evictFarH3DistrictsAfterSwap?.();
    }
    this.bus?.emit('canvas:grid-rendered', { mapSerial });
  }

  /** Keep the last accepted scene interactive while a new scope loads. */
  setSceneRefreshPending(pending) {
    const next = Boolean(pending);
    if (this.nativeScopeRefreshPending === next) return;
    this.nativeScopeRefreshPending = next;
    this._syncH3DistrictOverlay();
  }

  _setNativeScopeRefreshPending(pending) {
    this.nativeScopeRefreshPending = Boolean(pending);
    this.generateHexGrid();
  }

  _renderHexGrid(mapSerial) {
    const { hexSize, gridWidth, gridHeight } = this.config;

    if (Array.isArray(this.geographicCells)) {
      this._renderGeographicCells(this.geographicCells);
      return;
    }

    if (this.currentMap) {
      this._renderMapAggregate(this.currentMap, hexSize);
      return;
    }

    if (this.currentDisplayResolution === 9 && this.currentMapVisualState?.map_meta?.h3_scope) {
      this._renderH3DistrictView(this.currentMapVisualState, hexSize);
      return;
    }

    if (this.currentMapVisualState?.map_meta?.h3_scope) {
      this._renderH3TacticalScope(this.currentMapVisualState, hexSize, mapSerial);
      return;
    }

    const roomHexes = _getRoomHexes(this.currentRoom);
    const sourceMap = this.currentRoom?.source_map;
    const aligned = Boolean(sourceMap?.alignment && roomHexes.length);
    const illustrated = Boolean(sourceMap?.display_mode === 'illustrative_background' && roomHexes.length);

    if (roomHexes.length) {
      if (Number(this.config.batchRoomHexesAt || 0) > 0
        && roomHexes.length >= Number(this.config.batchRoomHexesAt)
        && roomHexes.every((hex) => Number(hex?.elevation_ft || 0) === 0)) {
        this._renderRoomHexBatches(roomHexes, hexSize);
        if (aligned) {
          this._renderSourceMap(sourceMap, roomHexes, mapSerial);
        }
        else if (illustrated) {
          this._renderOriginalBackground(sourceMap, roomHexes, mapSerial);
        }
        return;
      }
      roomHexes.forEach((roomHex) => {
        const style = this._resolveTerrainHexStyle(roomHex);
        const terrain = String(roomHex.terrain_type || '').toLowerCase();
        if (illustrated && roomHex.is_visible !== false && roomHex.is_discovered !== false) {
          style.fillAlpha = Math.min(style.fillAlpha, 0.22);
        } else if (aligned && (terrain === 'floor' || terrain.endsWith('_floor'))
          && style.fillColor === DEFAULT_HEX_STYLE.fillColor
          && style.fillAlpha === DEFAULT_HEX_STYLE.fillAlpha
          && roomHex.is_visible !== false && roomHex.is_discovered !== false) {
          style.fillAlpha = 0.15;
        }
        this._createHex(
          Number(roomHex.q),
          Number(roomHex.r),
          hexSize,
          style,
          roomHex,
        );
      });
      if (aligned) {
        this._renderSourceMap(sourceMap, roomHexes, mapSerial);
      } else if (illustrated) {
        this._renderOriginalBackground(sourceMap, roomHexes, mapSerial);
      }

      return;
    }

    for (let q = -Math.floor(gridWidth / 2); q < Math.ceil(gridWidth / 2); q += 1) {
      for (let r = -Math.floor(gridHeight / 2); r < Math.ceil(gridHeight / 2); r += 1) {
        this._createHex(q, r, hexSize, _resolveHexStyleForCanvas(DEFAULT_HEX_STYLE, this.config), null);
      }
    }
  }

  _renderGeographicCells(cells) {
    cells.forEach((cell) => {
      const style = cell.roomHex ? _resolveRoomHexStyle(cell.roomHex) : {
        ...DEFAULT_HEX_STYLE,
        fillColor: cell.fillColor,
        lineColor: 0x536d79,
        lineWidth: 1.5,
      };
      this._createHex(null, null, this.config.hexSize, {
        ...style,
        lineColor: cell.selected ? 0xbb4f11 : style.lineColor,
        lineWidth: cell.selected ? 3 : style.lineWidth,
      }, { geographic_h3_cell: cell.id, geographic_hovered: cell.hovered }, {
        position: { x: cell.center[0], y: cell.center[1] },
        vertices: cell.vertices.map(([x, y]) => [x - cell.center[0], y - cell.center[1]]),
      });
      if (cell.roomHex) {
        const radius = Math.max(...cell.vertices.map(([x, y]) => Math.hypot(x - cell.center[0], y - cell.center[1])));
        this._renderHexAttributeIndicators({ x: cell.center[0], y: cell.center[1] }, radius, cell.roomHex);
      }
    });
  }

  static _hexFadeKey(hex) {
    if (!hex?.hexData) return null;
    const cell = String(hex.roomHexData?.hex_id || hex.roomHexData?.h3_index_res9 || '').trim().toLowerCase();
    return cell || `${hex.hexData.q}:${hex.hexData.r}`;
  }

  /**
   * Fade in hexes that entered the rendered scope and fade out hexes that
   * left it; hexes present before and after swap without animation.
   */
  _crossFadeHexes(previousHexes) {
    const previousKeys = new Map();
    previousHexes.forEach((hex) => {
      const key = HexCanvas._hexFadeKey(hex);
      if (key) previousKeys.set(key, hex);
    });
    const nextKeys = new Set();
    this.hexContainer.children.forEach((hex) => {
      const key = HexCanvas._hexFadeKey(hex);
      if (!key) return;
      nextKeys.add(key);
      if (previousKeys.size && !previousKeys.has(key)) {
        hex.alpha = 0;
        this._startHexFade(hex, 1);
      }
    });
    previousHexes.forEach((hex) => {
      const key = HexCanvas._hexFadeKey(hex);
      if (!key || nextKeys.has(key) || !this._fadeOutContainer || this.hexContainer.children.length === 0) {
        this._cancelHexFade(hex);
        hex.destroy({ children: true });
        return;
      }
      hex.eventMode = 'none';
      hex.interactive = false;
      this._fadeOutContainer.addChild(hex);
      this._startHexFade(hex, 0);
    });
  }

  /**
   * Unload faded-out hexes whose H3 chunk is no longer part of the rendered
   * scope as soon as the new scope is committed. Only renderer memory is
   * released; the server payload and visual state are left untouched.
   */
  _unloadStaleChunks() {
    const container = this._fadeOutContainer;
    if (!container || !this.currentMapVisualState?.map_meta?.h3_scope) return;
    const activeChunks = new Set();
    this.hexContainer?.children?.forEach((hex) => {
      const chunk = hex?.roomHexData?.h3_chunk_res11;
      if (chunk) activeChunks.add(String(chunk));
    });
    if (activeChunks.size === 0) return;
    const stale = [];
    (container.children || []).slice().forEach((hex) => {
      const chunk = hex?.roomHexData?.h3_chunk_res11;
      if (!chunk || activeChunks.has(String(chunk))) return;
      stale.push(hex);
    });
    const staleChunks = new Set();
    const staleDistricts = new Set();
    stale.forEach((hex) => {
      const data = hex?.roomHexData || {};
      if (data.h3_chunk_res11) staleChunks.add(String(data.h3_chunk_res11));
      const district = data.h3_r10 || data.district_id || data.h3_index_res9;
      if (district) staleDistricts.add(String(district));
      this._cancelHexFade(hex);
      container.removeChild?.(hex);
      hex.destroy?.({ children: true });
    });
    if (stale.length > 0) {
      this.bus?.emit?.('map:h3-stage-event', {
        type: 'renderer-unload',
        cells: stale.length,
        chunks: Array.from(staleChunks),
        districts: Array.from(staleDistricts),
        reason: 'stale_chunk',
      });
    }
    if (container.children?.length === 0 && this._hexFades.size === 0) {
      this._stopHexFades();
    }
  }

  _startHexFade(hex, target) {
    this._cancelHexFade(hex);
    const fade = { hex, from: hex.alpha, target, elapsed: 0 };
    this._hexFades.add(fade);
    hex._dcFade = fade;
    if (!this._hexFadeTick && this.app?.ticker) {
      this._hexFadeTick = () => this._advanceHexFades(this.app.ticker.deltaMS);
      this.app.ticker.add(this._hexFadeTick);
    }
  }

  _cancelHexFade(hex) {
    if (hex?._dcFade) {
      this._hexFades.delete(hex._dcFade);
      hex._dcFade = null;
    }
  }

  _advanceHexFades(deltaMS) {
    const duration = Number(this.config.hexFadeMs || 900);
    this._hexFades.forEach((fade) => {
      if (fade.hex.destroyed) {
        this._hexFades.delete(fade);
        return;
      }
      fade.elapsed += deltaMS;
      const t = Math.min(1, fade.elapsed / duration);
      const eased = t * t * (3 - 2 * t);
      fade.hex.alpha = fade.from + (fade.target - fade.from) * eased;
      if (t < 1) return;
      this._hexFades.delete(fade);
      fade.hex._dcFade = null;
      if (fade.target === 0) {
        fade.hex.destroy({ children: true });
      }
    });
    if (this._hexFades.size === 0) this._stopHexFades();
  }

  _stopHexFades() {
    if (this._hexFadeTick && this.app?.ticker) {
      this.app.ticker.remove(this._hexFadeTick);
    }
    this._hexFadeTick = null;
    this._hexFades.clear();
  }

  _renderRoomHexBatches(roomHexes, hexSize) {
    const groups = new Map();
    roomHexes.forEach((roomHex) => {
      const style = this._resolveTerrainHexStyle(roomHex);
      const terrain = String(roomHex.terrain_type || '').toLowerCase();
      if (!roomHex.building_footprint && this.currentRoom?.source_map?.display_mode === 'illustrative_background'
        && roomHex.is_visible !== false
        && roomHex.is_discovered !== false) {
        style.fillAlpha = Math.min(style.fillAlpha, 0.22);
      }

      else if (Boolean(this.currentRoom?.source_map?.alignment) && (terrain === 'floor' || terrain.endsWith('_floor'))
        && style.fillColor === DEFAULT_HEX_STYLE.fillColor
        && style.fillAlpha === DEFAULT_HEX_STYLE.fillAlpha) {
        style.fillAlpha = 0.15;
      }
      const key = [
        style.fillColor,
        style.fillAlpha,
        style.lineWidth,
        style.lineColor,
        style.lineAlpha,
        style.texture?.uid || style.texture?.cacheId || '',
      ].join(':');
      const group = groups.get(key) || { style, hexes: [] };
      group.hexes.push(roomHex);
      groups.set(key, group);
    });
    groups.forEach(({ style, hexes }) => {
      const layer = new PIXI.Graphics();
      this._beginHexFill(layer, style, hexSize);
      layer.lineStyle(style.lineWidth, style.lineColor, style.lineAlpha);
      hexes.forEach((roomHex) => {
        const pos = this.axialToPixel(Number(roomHex.q), Number(roomHex.r), hexSize);
        for (let index = 0; index < 6; index++) {
          const angle = (Math.PI / 3) * index;
          const x = pos.x + (hexSize * Math.cos(angle));
          const y = pos.y + (hexSize * Math.sin(angle));
          index === 0 ? layer.moveTo(x, y) : layer.lineTo(x, y);
        }
        layer.closePath();
      });
      layer.endFill();
      layer.zIndex = Number.MAX_SAFE_INTEGER;
      layer.eventMode = 'static';
      this.hexContainer.addChild(layer);
    });
  }

  _syncResolutionControl() {
    if (!this._resolutionSelect) {
      return;
    }
    const hasNativeScope = Boolean(this.currentMapVisualState?.map_meta?.h3_scope);
    const control = this._resolutionSelect.closest('.hexmap-resolution-control');
    if (control) {
      control.hidden = !hasNativeScope;
    }
    if (hasNativeScope) {
      this._resolutionSelect.value = String(this.currentDisplayResolution);
      const status = control?.querySelector('[data-status="map-resolution"]');
      const streamingState = status?.dataset?.statusState || '';
      if (status && this.currentDisplayResolution === 14 && !streamingState) {
        status.textContent = 'Tactical view (r14); neighboring cells are shaded.';
      }
    }
  }

  // ---------------------------------------------------------------------------
  // H3 streaming scope: district overlay, render stats, post-swap eviction
  // ---------------------------------------------------------------------------

  _bindH3ScopeStatus() {
    if (!this.bus?.on) return;
    const off = this.bus.on('map:h3-scope-status', (status) => {
      const incoming = status && typeof status === 'object' ? { ...status } : null;
      const state = String(incoming?.status || 'ready').toLowerCase();
      const alreadyReady = this._h3ScopeStatus === null && state === 'ready';
      this._h3ScopeStatus = incoming;
      // Only redraw the overlay when the status actually changes; emitting
      // ready during normal rendering must not recurse into a new grid render.
      if (alreadyReady && !this.nativeScopeRefreshPending) return;
      this._syncH3DistrictOverlay();
      if (alreadyReady && !this.nativeScopeRefreshPending) this._evictFarH3DistrictsAfterSwap?.();
    });
    if (typeof off === 'function') this._unsubs.push(off);
  }

  _clearH3DistrictOverlay() {
    const layer = this._h3DistrictLayer;
    if (!layer?.removeChildren) return;
    layer.removeChildren().forEach((child) => child?.destroy?.({ children: true }));
  }

  /**
   * Draws district outlines and labels for the ready scope from server-emitted
   * district metadata only. Hidden while the scope is preparing/pending.
   */
  _syncH3DistrictOverlay() {
    this._clearH3DistrictOverlay();
    const layer = this._h3DistrictLayer;
    if (!layer) return;
    if (this.currentMapVisualState?.map_meta?.h3_scope?.full_district === true) {
      this._renderH3StatusDistrictOverlays(layer);
      return;
    }
    const districts = this._collectRenderedDistrictOverlays();
    this._h3RenderedDistricts = new Map();
    if (districts.length > 0) {
      districts.forEach((district) => {
        this._h3RenderedDistricts.set(district.id, district.hexes || []);
      });
    }
    const state = String(this._h3ScopeStatus?.status || 'ready').toLowerCase();
    if (this.nativeScopeRefreshPending || ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(state)) {
      layer.visible = false;
      return;
    }
    if (districts.length === 0) {
      // No rendered districts; draw the server-emitted per-district outlines.
      this._renderH3StatusDistrictOverlays(layer);
      return;
    }
    layer.visible = true;
    const hexSize = Number(this.config?.hexSize || 30);
    const scale = hexSize / 30;
    districts.forEach((district) => {
      const color = this._h3DistrictStatusColor(district.status);
      const bounds = district.bounds;
      const outline = new PIXI.Graphics();
      outline.eventMode = 'none';
      outline.lineStyle(2 * scale, color, 0.9);
      if (bounds && bounds.width > 0 && bounds.height > 0) {
        outline.drawRoundedRect(bounds.x, bounds.y, bounds.width, bounds.height, 6 * scale);
      }
      layer.addChild(outline);
      const label = new PIXI.Text(`District ${district.id}${district.status ? ` - ${this._h3DistrictStatusLabel(district.status)}` : ''}`, {
        fontFamily: 'Arial',
        fontSize: Math.max(9, 9 * Math.min(scale, 1.4)),
        fill: color,
        align: 'center',
        stroke: 0x111827,
        strokeThickness: 3,
      });
      label.anchor?.set?.(0.5, 0);
      label.x = bounds ? bounds.x + bounds.width / 2 : 0;
      label.y = bounds ? bounds.y + 4 : 0;
      label.eventMode = 'none';
      layer.addChild(label);
    });
  }

  _collectRenderedDistrictOverlays() {
    const hexes = Array.isArray(this.hexContainer?.children) ? this.hexContainer.children : [];
    const byDistrict = new Map();
    hexes.forEach((hex) => {
      const data = hex?.roomHexData || {};
      const district = data.h3_r10 || data.district_id || data.h3_index_res9;
      if (!district) return;
      const key = String(district);
      const entry = byDistrict.get(key) || { id: key, status: 'ready', hexes: [], bounds: null };
      entry.hexes.push(hex);
      const x = Number(hex?.position?.x || 0);
      const y = Number(hex?.position?.y || 0);
      const size = Number(hex?.hexSize || this.config?.hexSize || 30);
      if (!entry.bounds) entry.bounds = { x: x - size, y: y - size, width: size * 2, height: size * 2 };
      entry.bounds.x = Math.min(entry.bounds.x, x - size);
      entry.bounds.y = Math.min(entry.bounds.y, y - size);
      entry.bounds.width = Math.max(entry.bounds.x + entry.bounds.width, x + size) - entry.bounds.x;
      entry.bounds.height = Math.max(entry.bounds.y + entry.bounds.height, y + size) - entry.bounds.y;
      byDistrict.set(key, entry);
    });
    return Array.from(byDistrict.values());
  }

  _renderH3StatusDistrictOverlays(layer) {
    const status = this._h3ScopeStatus;
    const state = String(status?.status || 'ready').toLowerCase();
    const preparing = ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].includes(state);
    layer.visible = !this.nativeScopeRefreshPending && !preparing;
    if (!layer.visible) return;
    const districts = Array.isArray(status?.districtStates) ? status.districtStates : [];
    if (districts.length === 0) {
      layer.visible = false;
      return;
    }
    const hexSize = Number(this.config?.hexSize || 30);
    const scale = hexSize / 30;
    districts.forEach((district) => {
      if (!district || district.status === 'ready' || district.status === 'not_applicable') return;
      const q = Number(district.q ?? district.point?.q);
      const r = Number(district.r ?? district.point?.r);
      const id = String(district.district || district.h3_r10 || '').trim();
      if (!id) return;
      const pos = Number.isFinite(q) && Number.isFinite(r) ? this.axialToPixel(q, r, hexSize) : null;
      const color = this._h3DistrictStatusColor(district.status);
      const outline = new PIXI.Graphics();
      outline.eventMode = 'none';
      outline.lineStyle(2 * scale, color, 0.9);
      if (pos) {
        this._drawHexPath(outline, pos.x, pos.y, hexSize * 0.92);
      } else {
        outline.drawRoundedRect(-10 * scale, -10 * scale, 20 * scale, 20 * scale, 4 * scale);
      }
      layer.addChild(outline);
      if (!pos) return;
      const labelText = `District ${id} - ${this._h3DistrictStatusLabel(district.status)}`;
      const label = new PIXI.Text(labelText, {
        fontFamily: 'Arial',
        fontSize: Math.max(9, 9 * Math.min(scale, 1.4)),
        fill: color,
        align: 'center',
        stroke: 0x111827,
        strokeThickness: 3,
      });
      label.anchor?.set?.(0.5, 1);
      label.x = pos.x;
      label.y = pos.y - hexSize * 0.72;
      label.eventMode = 'none';
      layer.addChild(label);
    });
  }

  _h3DistrictStatusColor(status) {
    switch (String(status || '').toLowerCase()) {
      case 'discover':
      case 'queued':
      case 'loading':
      case 'copying':
      case 'indexed':
      case 'connectorizing': return 0xd69e2e;
      case 'failed':
      case 'blocked': return 0xdc2626;
      case 'missing': return 0xb45309;
      default: return 0x64748b;
    }
  }

  _h3DistrictStatusLabel(status) {
    const state = String(status || '').toLowerCase();
    if (state === 'not_applicable') return 'N/A';
    if (!state) return 'Unknown';
    return state.charAt(0).toUpperCase() + state.slice(1);
  }

  /** Renderer-owned counts for the currently visible H3 scope. */
  getRenderStats() {
    const children = Array.isArray(this.hexContainer?.children) ? this.hexContainer.children : [];
    const hexes = children.filter((child) => child?.roomHexData);
    const fogBatches = children.filter((child) => child?.h3ScopePassiveFogBatch === true);
    const chunks = new Set();
    const districts = new Set();
    const roomIds = new Set();
    let missingRoomId = false;
    const renderedByDistrict = new Map();
    hexes.forEach((hex) => {
      const data = hex?.roomHexData || {};
      const chunk = data.h3_chunk_res11;
      if (chunk) chunks.add(String(chunk));
      const district = data.h3_r10 || data.district_id || data.h3_index_res9;
      if (district) {
        const key = String(district);
        districts.add(key);
        const counts = renderedByDistrict.get(key) || { cellCount: 0, roomIds: new Set(), missingRoomId: false };
        counts.cellCount += 1;
        if (data.room_id !== undefined && data.room_id !== null && String(data.room_id) !== '') {
          counts.roomIds.add(String(data.room_id));
          roomIds.add(String(data.room_id));
        } else {
          counts.missingRoomId = true;
          missingRoomId = true;
        }
        renderedByDistrict.set(key, counts);
      }
    });
    let batchedHexCount = 0;
    fogBatches.forEach((batch) => {
      batchedHexCount += Number(batch.h3ScopePassiveFogCellCount || 0);
      (batch.h3ScopePassiveFogChunks || []).forEach((chunk) => chunks.add(String(chunk)));
      Object.entries(batch.h3ScopePassiveFogDistrictCounts || {}).forEach(([district, count]) => {
        if (!district) return;
        districts.add(district);
        const counts = renderedByDistrict.get(district) || { cellCount: 0, roomIds: new Set(), missingRoomId: false };
        counts.cellCount += Number(count || 0);
        (batch.h3ScopePassiveFogRoomIds || []).forEach((roomId) => {
          counts.roomIds.add(String(roomId));
          roomIds.add(String(roomId));
        });
        renderedByDistrict.set(district, counts);
      });
    });
    const status = this._h3ScopeStatus || {};
    const districtStates = Array.isArray(status.districtStates) ? status.districtStates : [];
    const stateDistricts = districtStates
      .filter((entry) => entry && (entry.status === 'ready' || !entry.status))
      .map((entry) => String(entry.district || entry.h3_r10 || ''))
      .filter(Boolean);
    const scope = this.currentMapVisualState?.map_meta?.h3_scope || {};
    const renderedByDistrictObject = {};
    renderedByDistrict.forEach((counts, district) => {
      renderedByDistrictObject[district] = {
        cellCount: counts.cellCount,
        roomCount: counts.missingRoomId ? null : counts.roomIds.size,
      };
    });
    return {
      hexCount: hexes.length + batchedHexCount,
      individualHexCount: hexes.length,
      batchedHexCount,
      chunkCount: chunks.size,
      districtCount: districts.size + stateDistricts.filter((id) => !districts.has(id)).length,
      renderedRoomCount: missingRoomId ? null : roomIds.size,
      renderedDistricts: Array.from(districts),
      renderedByDistrict: renderedByDistrictObject,
      scopeR10: scope.h3_r10 || scope.district_r10 || null,
      scopeChunk: scope.h3_chunk_res11 || null,
      source: status.source ?? scope.source_id ?? scope.source ?? null,
      version: status.version ?? scope.source_version_id ?? null,
      job: status.job ?? scope.job_key ?? null,
      evictedCount: Number(this._h3EvictedCount || 0),
      evictedDistrictCount: Number(this._h3EvictedCount || 0),
      evictedDistricts: Array.from(this._h3EvictedDistrictMemory?.keys?.() || []),
    };
  }

  _setH3DistanceFn(fn) {
    this._h3DistanceFn = typeof fn === 'function' ? fn : null;
  }

  /**
   * Post-swap renderer memory release: districts visible before the scope
   * swapped are evicted when they are outside the R10 + 1 ring from
   * every currently active district. Persistent state is never touched; only
   * renderer-held hexes are dropped from memory.
   */
  _evictFarH3DistrictsAfterSwap() {
    const rendered = this._h3LeavingDistricts instanceof Map && this._h3LeavingDistricts.size > 0
      ? new Map(this._h3LeavingDistricts)
      : (this._h3RenderedDistricts instanceof Map ? new Map(this._h3RenderedDistricts) : new Map());
    this._h3LeavingDistricts = null;
    const activeHexes = Array.isArray(this.hexContainer?.children) ? this.hexContainer.children : [];
    const activeDistricts = new Map();
    activeHexes.forEach((hex) => {
      const data = hex?.roomHexData || {};
      const district = data.h3_r10 || data.district_id || data.h3_index_res9;
      if (!district) return;
      const key = String(district);
      const list = activeDistricts.get(key) || [];
      list.push(hex);
      activeDistricts.set(key, list);
    });
    const scope = this.currentMapVisualState?.map_meta?.h3_scope || {};
    const scopeR10 = scope.h3_r10 || scope.district_r10 || null;
    if (scopeR10) {
      const key = String(scopeR10);
      if (!activeDistricts.has(key)) activeDistricts.set(key, []);
    }
    const activeCenter = String(
      scopeR10
      || scope.district_id
      || scope.h3_chunk_res11
      || this.currentRoomId
      || ''
    );

    // Anything leaving the fade container that is beyond R10+1 from the
    // active scope center is released from renderer memory after the swap.
    const leaving = rendered.size > 0
      ? rendered
      : (this._h3EvictedDistrictMemory instanceof Map ? new Map() : new Map());
    let evictedCount = 0;
    let evictedCells = 0;
    const evictedDistricts = new Set();
    const activeKeys = new Set(Array.from(activeDistricts.keys()).map((key) => String(key)));
    const evict = (districtId, hexes) => {
      const districtKey = String(districtId || '');
      if (!districtKey || activeKeys.has(districtKey) || !activeCenter) return;
      if (!shouldEvictH3District(districtKey, [String(activeCenter)], this._h3DistanceFn)) return;
      let released = 0;
      (hexes || []).forEach((hex) => {
        if (activeHexes.includes(hex)) return;
        this._cancelHexFade?.(hex);
        hex?.parent?.removeChild?.(hex);
        hex?.destroy?.({ children: true });
        released += 1;
      });
      this._h3EvictedDistrictMemory.set(districtKey, released);
      if (released > 0) {
        evictedDistricts.add(districtKey);
        evictedCells += released;
        evictedCount += 1;
      }
    };
    leaving.forEach((hexes, districtId) => evict(String(districtId || ''), hexes));
    // Faded hexes still in the fade container belong to leaving districts.
    const fadeChildren = Array.from(this._fadeOutContainer?.children || []);
    if (fadeChildren.length > 0) {
      const byDistrict = new Map();
      fadeChildren.forEach((hex) => {
        const data = hex?.roomHexData || {};
        const district = data.h3_r10 || data.district_id || data.h3_index_res9;
        if (!district) return;
        const key = String(district);
        const list = byDistrict.get(key) || [];
        list.push(hex);
        byDistrict.set(key, list);
      });
      byDistrict.forEach((hexes, districtId) => evict(districtId, hexes));
    }
    if (evictedCount > 0) {
      this._h3EvictedCount = Number(this._h3EvictedCount || 0) + evictedCount;
      const unloadEvent = {
        type: 'renderer-unload',
        cells: evictedCells,
        chunks: [],
        districts: Array.from(evictedDistricts),
        reason: 'outside_plus_1_r14_scope',
      };
      console.info('[HexCanvas] H3 district unload', unloadEvent);
      this.bus?.emit?.('map:h3-stage-event', unloadEvent);
    }
  }

  _renderH3TacticalScope(mapVisualState, hexSize, mapSerial) {
    const scope = mapVisualState?.map_meta?.h3_scope;
    const rooms = mapVisualState?.topology?.rooms;
    if (!scope || !rooms || typeof rooms !== 'object') {
      throw new Error('h3_tactical_scope_contract_violation:topology_rooms');
    }
    this._renderedTacticalCells = new Map();

    const actorCell = String(scope.h3_index_res14 || '').trim().toLowerCase();
    const activeRoomId = String(mapVisualState?.map_meta?.active_room_id || '').trim();
    const renderRoomId = String(scope.viewed_room_id || activeRoomId).trim();
    const viewedLevel = Number(scope.viewed_level_id ?? scope.level_id);
    const renderRooms = Object.fromEntries(Object.entries(rooms).filter(([roomId, room]) => {
      if (roomId === renderRoomId || !Number.isInteger(viewedLevel)) return true;
      const levelId = Number(room?.hexes?.[0]?.level_id);
      return Number.isInteger(levelId) && levelId === viewedLevel;
    }));
    const activeRoom = renderRooms[renderRoomId];
    const activeHexes = Array.isArray(activeRoom?.hexes) ? activeRoom.hexes : [];
    this._stairHexesByRoom = new Map(
      Object.entries(renderRooms).map(([roomId, room]) => [
        roomId,
        _indexRoomHexes(Array.isArray(room?.hexes) ? room.hexes : []),
      ]),
    );
    const actorHex = activeHexes.find((hex) => String(hex?.hex_id || '').trim().toLowerCase() === actorCell);
    const referenceHex = actorHex || activeHexes[0];
    if (!actorCell || !renderRoomId || !referenceHex) {
      throw new Error('h3_tactical_scope_contract_violation:actor_cell');
    }

    const referenceLocalQ = Number(referenceHex.q);
    const referenceLocalR = Number(referenceHex.r);
    const referenceLevelQ = referenceHex.h3_tactical_q;
    const referenceLevelR = referenceHex.h3_tactical_r;
    if (![referenceLocalQ, referenceLocalR, referenceLevelQ, referenceLevelR].every(Number.isSafeInteger)) {
      throw new Error(`h3_tactical_scope_contract_violation:reference_coordinates:${actorCell}`);
    }

    const rotation = this._resolveH3LevelRotation(activeHexes);
    const inverseRotation = (6 - rotation) % 6;
    const renderedCells = new Map();
    const renderedPositions = new Map();
    const roomCells = new Map();

    Object.entries(renderRooms).forEach(([roomId, room]) => {
      const hexes = Array.isArray(room?.hexes) ? room.hexes : [];
      hexes.forEach((hex) => {
        const hexId = String(hex?.hex_id || '').trim().toLowerCase();
        const levelQ = hex?.h3_tactical_q;
        const levelR = hex?.h3_tactical_r;
        if (!hexId || !Number.isSafeInteger(levelQ) || !Number.isSafeInteger(levelR)) {
          throw new Error(`h3_tactical_scope_contract_violation:cell:${roomId}:${hex?.hex_id || 'unknown'}`);
        }
        const localQ = Number(hex.q);
        const localR = Number(hex.r);
        if (!Number.isSafeInteger(localQ) || !Number.isSafeInteger(localR)) {
          throw new Error(`h3_tactical_scope_contract_violation:cell_coordinates:${roomId}:${hexId}`);
        }

        const relative = this._rotateH3Axial(levelQ - referenceLevelQ, levelR - referenceLevelR, inverseRotation);
        const q = referenceLocalQ + relative.q;
        const r = referenceLocalR + relative.r;
        if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r)) {
          throw new Error(`h3_tactical_scope_contract_violation:render_coordinates:${hexId}`);
        }
        const positionKey = `${q}:${r}`;
        const positionedCell = renderedPositions.get(positionKey);
        if (positionedCell && positionedCell !== hexId) {
          throw new Error(`h3_tactical_scope_contract_violation:overlapping_cells:${positionKey}`);
        }
        renderedPositions.set(positionKey, hexId);
        const roomCellKey = `${roomId}:${localQ}:${localR}`;
        const previousRoomCell = roomCells.get(roomCellKey);
        if (previousRoomCell && previousRoomCell !== hexId) {
          throw new Error(`h3_tactical_scope_contract_violation:duplicate_room_cell:${roomCellKey}`);
        }
        roomCells.set(roomCellKey, hexId);
        this._renderedRoomCellPositions.set(roomCellKey, { q, r });

        const existing = renderedCells.get(hexId);
        if (existing) {
          if (existing.q !== q || existing.r !== r) {
            throw new Error(`h3_tactical_scope_contract_violation:conflicting_cell_position:${hexId}`);
          }
          const existingIsViewed = existing.roomHex.room_id === renderRoomId;
          if (roomId === renderRoomId) {
            existing.roomHex = {
              ...hex,
              movementObjects: Array.isArray(hex.objects) ? [...hex.objects] : [],
              objects: hex.is_visible === false ? [] : (Array.isArray(hex.objects) ? [...hex.objects] : []),
              room_id: roomId,
              h3_scope_passive: false,
            };
            return;
          }
          if (existingIsViewed) {
            return;
          }
          const seenObjects = new Set(
            existing.roomHex.objects.map((object) => String(object?.object_instance_id || '').trim()).filter(Boolean),
          );
          const movementObjects = Array.isArray(existing.roomHex.movementObjects)
            ? existing.roomHex.movementObjects
            : [];
          const seenMovementObjects = new Set(
            movementObjects.map((object) => String(object?.object_instance_id || '').trim()).filter(Boolean),
          );
          (Array.isArray(hex.objects) ? hex.objects : []).forEach((object) => {
            const objectId = String(object?.object_instance_id || '').trim();
            if (!objectId || !seenMovementObjects.has(objectId)) {
              movementObjects.push(object);
              if (objectId) {
                seenMovementObjects.add(objectId);
              }
            }
          });
          existing.roomHex.movementObjects = movementObjects;
          (hex.is_visible === false ? [] : (Array.isArray(hex.objects) ? hex.objects : [])).forEach((object) => {
            const objectId = String(object?.object_instance_id || '').trim();
            if (!objectId || !seenObjects.has(objectId)) {
              existing.roomHex.objects.push(object);
              if (objectId) {
                seenObjects.add(objectId);
              }
            }
          });
          existing.roomHex.is_visible = existing.roomHex.is_visible || hex.is_visible !== false;
          existing.roomHex.is_discovered = existing.roomHex.is_discovered || hex.is_discovered !== false;
          return;
        }

        renderedCells.set(hexId, {
          q,
          r,
          roomHex: {
            ...hex,
            movementObjects: Array.isArray(hex.objects) ? [...hex.objects] : [],
            objects: hex.is_visible === false ? [] : (Array.isArray(hex.objects) ? [...hex.objects] : []),
            room_id: roomId,
            h3_scope_passive: roomId !== renderRoomId,
          },
        });
      });
    });

    renderedCells.forEach(({ q, r, roomHex }) => {
      const positionKey = `${q}:${r}`;
      this._renderedTacticalCells.set(positionKey, roomHex);
      const style = this._resolveTerrainHexStyle(roomHex);
      this._createHex(q, r, hexSize, style, roomHex);
    });
    console.info('[HexCanvas] H3 tactical scope rendered', {
      origin: String(scope?.district_r10 || scope?.h3_r10 || ''),
      roomCount: Object.keys(rooms).length,
      tacticalHexes: renderedCells.size,
      individualHexes: renderedCells.size,
      batchedFogHexes: 0,
    });
    this._renderH3TacticalConnections(mapVisualState, roomCells, renderedCells, hexSize);
    this._renderH3ElevationBoundaries(mapVisualState, renderedCells, hexSize);

    const seenOccupants = new Set();
    const occupantGroups = mapVisualState?.occupants || {};
    const occupants = [
      ...(Array.isArray(occupantGroups.party) ? occupantGroups.party : []),
      ...(Array.isArray(occupantGroups.entities) ? occupantGroups.entities : []),
    ];
    occupants.forEach((occupant) => {
      if (occupant?.visible === false) {
        return;
      }
      const roomId = String(occupant?.room_id || '').trim();
      if (!roomId || roomId === activeRoomId) {
        return;
      }
      const placement = occupant?.placement?.hex || occupant?.placement || occupant?.position || {};
      const q = Number(placement.q);
      const r = Number(placement.r);
      if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r)) {
        throw new Error(`h3_tactical_scope_contract_violation:occupant_coordinates:${roomId}`);
      }
      const cellId = roomCells.get(`${roomId}:${q}:${r}`);
      const cell = cellId ? renderedCells.get(cellId) : null;
      if (!cell) {
        throw new Error(`h3_tactical_scope_contract_violation:occupant_cell:${roomId}:${q}:${r}`);
      }
      const occupantId = String(
        occupant?.occupant_id || occupant?.character_id || occupant?.instance_id || '',
      ).trim();
      if (occupantId && seenOccupants.has(occupantId)) {
        return;
      }
      if (occupantId) {
        seenOccupants.add(occupantId);
      }
      const position = this.axialToPixel(cell.q, cell.r, hexSize);
      const label = new PIXI.Text(String(occupant?.label || occupantId || 'Actor'), {
        fontFamily: 'Arial',
        fontSize: Math.max(8, Math.min(12, hexSize * 0.2)),
        fill: 0xffffff,
        fontWeight: 'bold',
        align: 'center',
      });
      label.anchor?.set?.(0.5);
      label.x = position.x;
      label.y = position.y + hexSize * 0.34;
      label.eventMode = 'none';
      this.propsContainer?.addChild(label);
    });

    const sourceRoomHexes = _getRoomHexes(this.currentRoom);
    const sourceMap = this.currentRoom?.source_map;
    const scopedActiveCoordinates = new Set(activeHexes.map((hex) => `${Number(hex.q)}:${Number(hex.r)}`));
    const activeRoomFullyScoped = sourceRoomHexes.length === activeHexes.length
      && sourceRoomHexes.every((hex) => scopedActiveCoordinates.has(`${Number(hex.q)}:${Number(hex.r)}`));
    if (activeRoomFullyScoped && sourceRoomHexes.length && sourceMap?.alignment) {
      this._renderSourceMap(sourceMap, sourceRoomHexes, mapSerial);
    } else if (activeRoomFullyScoped && sourceRoomHexes.length && sourceMap?.display_mode === 'illustrative_background') {
      this._renderOriginalBackground(sourceMap, sourceRoomHexes, mapSerial);
    }
  }

  getTacticalRoomHex(q, r) {
    return this._renderedTacticalCells?.get(`${Number(q)}:${Number(r)}`) || null;
  }

  _renderH3TacticalConnections(mapVisualState, roomCells, renderedCells, hexSize) {
    const connections = mapVisualState?.topology?.connections;
    if (!Array.isArray(connections)) {
      throw new Error('h3_tactical_scope_contract_violation:connections');
    }

    const lines = [];
    connections.forEach((connection) => {
      if (!connection || connection.is_discovered === false) {
        return;
      }
      const from = connection.from && typeof connection.from === 'object' ? connection.from : {};
      const to = connection.to && typeof connection.to === 'object' ? connection.to : {};
      const fromRoomId = String(connection.from_room_id || from.room_id || '').trim();
      const toRoomId = String(connection.to_room_id || to.room_id || '').trim();
      const fromQ = Number(from.q);
      const fromR = Number(from.r);
      const toQ = Number(to.q);
      const toR = Number(to.r);
      if (!fromRoomId || !toRoomId
        || ![fromQ, fromR, toQ, toR].every(Number.isSafeInteger)) {
        return;
      }
      const fromCellId = roomCells.get(`${fromRoomId}:${fromQ}:${fromR}`);
      const toCellId = roomCells.get(`${toRoomId}:${toQ}:${toR}`);
      const fromCell = fromCellId ? renderedCells.get(fromCellId) : null;
      const toCell = toCellId ? renderedCells.get(toCellId) : null;
      if (!fromCell || !toCell
        || fromCell.roomHex.is_visible === false || toCell.roomHex.is_visible === false) {
        return;
      }
      lines.push([fromCell, toCell, connection.is_passable !== false]);
    });

    if (lines.length === 0) {
      return;
    }
    const overlay = new PIXI.Graphics();
    overlay.eventMode = 'none';
    lines.forEach(([fromCell, toCell, passable]) => {
      const from = this.axialToPixel(fromCell.q, fromCell.r, hexSize);
      const to = this.axialToPixel(toCell.q, toCell.r, hexSize);
      from.y += this.elevationVisualOffset(fromCell.roomHex?.elevation_ft);
      to.y += this.elevationVisualOffset(toCell.roomHex?.elevation_ft);
      if (passable) {
        overlay.lineStyle(3, 0x22c55e, 0.75);
        overlay.moveTo(from.x, from.y);
        overlay.lineTo(to.x, to.y);
        return;
      }

      const deltaX = to.x - from.x;
      const deltaY = to.y - from.y;
      const distance = Math.hypot(deltaX, deltaY);
      if (distance === 0) {
        return;
      }
      const midpointX = (from.x + to.x) / 2;
      const midpointY = (from.y + to.y) / 2;
      const perpendicularX = -deltaY / distance;
      const perpendicularY = deltaX / distance;
      const halfEdge = hexSize / 2;
      overlay.lineStyle(4, 0xef4444, 0.95);
      overlay.moveTo(
        midpointX + perpendicularX * halfEdge,
        midpointY + perpendicularY * halfEdge
      );
      overlay.lineTo(
        midpointX - perpendicularX * halfEdge,
        midpointY - perpendicularY * halfEdge
      );
    });
    overlay.zIndex = Number.MAX_SAFE_INTEGER;
    this.hexContainer.addChild(overlay);
  }

  _renderH3ElevationBoundaries(mapVisualState, renderedCells, hexSize) {
    const roomHexByAxial = new Map();
    const presentationRooms = mapVisualState?.presentation?.rooms;
    const roomPayloads = Array.isArray(presentationRooms)
      ? presentationRooms
      : (Array.isArray(mapVisualState?.rooms) ? mapVisualState.rooms : []);
    const topologyRooms = mapVisualState?.topology?.rooms;
    const topologyPayloads = Array.isArray(topologyRooms)
      ? topologyRooms
      : (topologyRooms && typeof topologyRooms === 'object'
        ? Object.entries(topologyRooms).map(([roomId, room]) => (
          room && typeof room === 'object' ? { ...room, room_id: room.room_id || room.id || roomId } : null
        ))
        : []);
    [...roomPayloads, ...topologyPayloads].forEach((room) => {
      if (!room || !Array.isArray(room.hexes)) return;
      const roomId = String(room.room_id || room.id || '').trim();
      const axial = room.source_map?.alignment?.level_origin || null;
      room.hexes.forEach((hex) => {
        if (!hex) return;
        const nativeQ = Number(hex.q);
        const nativeR = Number(hex.r);
        const coordinatePairs = [[nativeQ, nativeR]];
        if (axial && Number.isFinite(Number(axial.q)) && Number.isFinite(Number(axial.r))) {
          coordinatePairs.push([nativeQ + Number(axial.q), nativeR + Number(axial.r)]);
        }
        coordinatePairs.forEach(([q, r]) => {
          if (!Number.isFinite(q) || !Number.isFinite(r)) return;
          roomHexByAxial.set(`${roomId}:${q}:${r}`, {
            ...hex,
            room_id: roomId,
          });
        });
      });
    });

    const overlay = new PIXI.Graphics();
    overlay.eventMode = 'none';

    const offsets = [
      [1, 0],
      [1, -1],
      [0, -1],
      [-1, 0],
      [-1, 1],
      [0, 1],
    ];
    renderedCells.forEach((cell) => {
      const q = Number(cell?.q);
      const r = Number(cell?.r);
      const roomId = String(cell?.roomHex?.room_id || '').trim();
      const fromHex = roomHexByAxial.get(`${roomId}:${q}:${r}`) || cell?.roomHex;
      const fromElevation = Number(fromHex?.elevation_ft);
      if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r) || !Number.isFinite(fromElevation)) {
        return;
      }
      offsets.forEach(([dq, dr]) => {
        const neighborKey = `${roomId}:${q + dq}:${r + dr}`;
        const neighborHex = roomHexByAxial.get(neighborKey);
        const neighborElevation = Number(neighborHex?.elevation_ft);
        if (!neighborHex || !Number.isFinite(neighborElevation)) {
          return;
        }
        if (Math.abs(neighborElevation - fromElevation) < 10) {
          return;
        }
        const from = this.axialToPixel(q, r, hexSize);
        const to = this.axialToPixel(q + dq, r + dr, hexSize);
        const fromOffsetY = Number(this.elevationVisualOffset?.(fromElevation)) || 0;
        const toOffsetY = Number(this.elevationVisualOffset?.(neighborElevation)) || 0;
        from.y += fromOffsetY;
        to.y += toOffsetY;
        const deltaX = to.x - from.x;
        const deltaY = to.y - from.y;
        const distance = Math.hypot(deltaX, deltaY);
        if (distance === 0) return;
        const midpointX = (from.x + to.x) / 2;
        const midpointY = (from.y + to.y) / 2;
        const perpendicularX = -deltaY / distance;
        const perpendicularY = deltaX / distance;
        overlay.lineStyle(4, 0xef4444, 0.95);
        overlay.moveTo(
          midpointX + perpendicularX * (hexSize / 2),
          midpointY + perpendicularY * (hexSize / 2)
        );
        overlay.lineTo(
          midpointX - perpendicularX * (hexSize / 2),
          midpointY - perpendicularY * (hexSize / 2)
        );
      });
    });
    if (!(overlay.commands || []).some((cmd) => Array.isArray(cmd) && cmd[0] === 'lineTo')) {
      return;
    }
    overlay.zIndex = Number.MAX_SAFE_INTEGER;
    this.hexContainer.addChild(overlay);
  }

  _resolveH3LevelRotation(activeHexes) {
    const validHexes = activeHexes.filter((hex) => (
      Number.isSafeInteger(Number(hex?.q))
      && Number.isSafeInteger(Number(hex?.r))
      && Number.isSafeInteger(hex?.h3_tactical_q)
      && Number.isSafeInteger(hex?.h3_tactical_r)
    ));
    if (validHexes.length !== activeHexes.length || validHexes.length < 2) {
      throw new Error('h3_tactical_scope_contract_violation:active_room_coordinates');
    }

    const origin = validHexes[0];
    const candidates = [0, 1, 2, 3, 4, 5].filter((steps) => validHexes.every((hex) => {
      const local = this._rotateH3Axial(
        Number(hex.q) - Number(origin.q),
        Number(hex.r) - Number(origin.r),
        steps,
      );
      return local.q === hex.h3_tactical_q - origin.h3_tactical_q
        && local.r === hex.h3_tactical_r - origin.h3_tactical_r;
    }));
    if (candidates.length !== 1) {
      throw new Error('h3_tactical_scope_contract_violation:active_room_rotation');
    }
    return candidates[0];
  }

  _rotateH3Axial(q, r, steps) {
    for (let index = 0; index < steps; index += 1) {
      [q, r] = [-r, q + r];
    }
    return { q, r };
  }

  _renderH3DistrictView(mapVisualState, hexSize) {
    const rooms = mapVisualState?.topology?.rooms;
    if (!rooms || typeof rooms !== 'object') {
      throw new Error('h3_district_view_contract_violation:topology_rooms');
    }
    const districts = new Map();
    const childToDistrict = new Map();
    Object.entries(rooms).forEach(([roomId, room]) => {
      const hexes = Array.isArray(room?.hexes) ? room.hexes : [];
      hexes.forEach((hex) => {
        const districtId = String(hex?.h3_index_res9 || '').trim();
        const q = Number(hex?.h3_local_q);
        const r = Number(hex?.h3_local_r);
        if (!districtId || !Number.isInteger(q) || !Number.isInteger(r)) {
          throw new Error(`h3_district_view_contract_violation:cell:${roomId}:${hex?.hex_id || 'unknown'}`);
        }
        const district = districts.get(districtId) || {
          h3_index_res9: districtId,
          q,
          r,
          terrain_type: 'district',
          lighting: 'unknown',
          elevation_ft: 0,
          is_visible: false,
          is_discovered: false,
          objects: [],
          object_instance_ids: new Set(),
          district_actors: [],
          district_actor_ids: new Set(),
        };
        if (district.q !== q || district.r !== r) {
          throw new Error(`h3_district_view_contract_violation:conflicting_local_position:${districtId}`);
        }
        district.is_visible = district.is_visible || hex.is_visible !== false;
        district.is_discovered = district.is_discovered || hex.is_discovered !== false;
        if (hex.is_visible !== false && Array.isArray(hex.objects)) {
          hex.objects.forEach((object) => {
            const objectInstanceId = String(object?.object_instance_id || '').trim();
            if (objectInstanceId && district.object_instance_ids.has(objectInstanceId)) {
              return;
            }
            if (objectInstanceId) {
              district.object_instance_ids.add(objectInstanceId);
            }
            district.objects.push(object);
          });
        }
        districts.set(districtId, district);
        childToDistrict.set(`${roomId}:${Number(hex.q)}:${Number(hex.r)}`, districtId);
      });
    });

    const occupantGroups = mapVisualState?.occupants || {};
    const occupants = [
      ...(Array.isArray(occupantGroups.party) ? occupantGroups.party : []),
      ...(Array.isArray(occupantGroups.entities) ? occupantGroups.entities : []),
    ];
    occupants.forEach((occupant) => {
      const roomId = String(occupant?.room_id || '').trim();
      const placement = occupant?.placement?.hex || occupant?.placement || occupant?.position || {};
      const q = Number(placement?.q);
      const r = Number(placement?.r);
      if (!roomId || !Number.isInteger(q) || !Number.isInteger(r)) {
        return;
      }
      const districtId = childToDistrict.get(`${roomId}:${q}:${r}`);
      if (!districtId) {
        throw new Error(`h3_district_view_contract_violation:occupant_cell:${roomId}:${q}:${r}`);
      }
      const district = districts.get(districtId);
      const actorId = String(
        occupant?.occupant_id
        || occupant?.character_id
        || occupant?.instance_id
        || '',
      ).trim();
      if (actorId && district.district_actor_ids.has(actorId)) {
        return;
      }
      if (actorId) {
        district.district_actor_ids.add(actorId);
      }
      district.district_actors.push(String(occupant?.label || occupant?.name || 'Actor'));
    });

    const districtHexes = Array.from(districts.values());
    districtHexes.forEach((district) => {
      const style = {
        ...DEFAULT_HEX_STYLE,
        fillColor: 0x334155,
        fillAlpha: district.is_discovered ? 0.9 : 0.45,
        lineColor: 0x94a3b8,
        lineAlpha: 0.8,
      };
      const position = this.axialToPixel(district.q, district.r, hexSize);
      this._createHex(district.q, district.r, hexSize, style, district);
      if (district.district_actors.length > 0) {
        const actorLabel = new PIXI.Text(district.district_actors.join(', '), {
          fontFamily: 'Arial',
          fontSize: Math.max(8, Math.min(12, hexSize * 0.2)),
          fill: 0xffffff,
          fontWeight: 'bold',
          align: 'center',
        });
        actorLabel.anchor?.set?.(0.5);
        actorLabel.x = position.x;
        actorLabel.y = position.y + hexSize * 0.34;
        actorLabel.eventMode = 'none';
        this.propsContainer?.addChild(actorLabel);
      }
    });
  }

  async _renderOriginalBackground(map, roomHexes, serial) {
    let textures;
    try {
      textures = await Promise.all(
        [map.background_url, ...map.tiles.map((tile) => tile.url)].map((url) => PIXI.Assets.load(url)),
      );
    } catch (error) {
      if (serial !== this._sourceMapSerial) return;
      console.error('[HexCanvas] Original background image failed to load', error);
      this.bus.emit('canvas:source-map-error', { error });
      return;
    }
    if (serial !== this._sourceMapSerial || !this.backgroundContainer) return;
    if (!textures[0].width || !textures[0].height
      || !Number.isFinite(map.width_px) || map.width_px <= 0
      || !Number.isFinite(map.height_px) || map.height_px <= 0) {
      throw new Error('Original background bitmap has invalid dimensions');
    }
    const centers = roomHexes.map((hex) => this.axialToPixel(Number(hex.q), Number(hex.r)));
    const x0 = Math.min(...centers.map((center) => center.x)) - this.config.hexSize;
    const x1 = Math.max(...centers.map((center) => center.x)) + this.config.hexSize;
    const y0 = Math.min(...centers.map((center) => center.y)) - this.config.hexSize;
    const y1 = Math.max(...centers.map((center) => center.y)) + this.config.hexSize;
    const art = new PIXI.Container();
    const sprite = new PIXI.Sprite(textures[0]);
    sprite.width = map.width_px;
    sprite.height = map.height_px;
    art.addChild(sprite);
    map.tiles.forEach((tile, index) => {
      const overlay = new PIXI.Sprite(textures[index + 1]);
      overlay.width = tile.width;
      overlay.height = tile.height;
      overlay.anchor.set(0.5);
      overlay.position.set(tile.x + tile.width / 2, tile.y + tile.height / 2);
      overlay.rotation = tile.rotation * Math.PI / 180;
      overlay.alpha = tile.alpha;
      art.addChild(overlay);
    });
    art.pivot.set(map.width_px / 2, map.height_px / 2);
    art.position.set((x0 + x1) / 2, (y0 + y1) / 2);
    art.scale.set(Math.max((x1 - x0) / map.width_px, (y1 - y0) / map.height_px));
    const mask = new PIXI.Graphics();
    roomHexes.filter((hex) => hex.is_visible !== false && hex.is_discovered !== false).forEach((hex) => {
      const center = this.hexVisualPosition(Number(hex.q), Number(hex.r));
      mask.beginFill(0xffffff);
      mask.drawPolygon(this._createHexPolygonPoints(center.x, center.y, this.config.hexSize));
      mask.endFill();
    });
    this.backgroundContainer.addChild(art, mask);
    art.mask = mask;
  }

  async _renderSourceMap(map, roomHexes, serial) {
    let textures;
    try {
      textures = await Promise.all(
        [map.background_url, ...map.tiles.map((tile) => tile.url)].map((url) => PIXI.Assets.load(url)),
      );
    } catch (error) {
      if (serial !== this._sourceMapSerial) return;
      this.hexContainer.removeChildren().forEach((child) => child.destroy({ children: true }));
      this._renderedHexByPosition.clear();
      this._renderedHexByH3.clear();
      this._hexVisualOffsets.clear();
      roomHexes.forEach((hex) => this._createHex(
        Number(hex.q), Number(hex.r), this.config.hexSize,
        _resolveHexStyleForCanvas(_resolveRoomHexStyle(hex), this.config), hex,
      ));
      console.error('[HexCanvas] Source map image failed to load', error);
      this.bus.emit('canvas:source-map-error', { error });
      return;
    }
    if (serial !== this._sourceMapSerial || !this.backgroundContainer) return;
    if (textures[0].width !== map.background_width_px || textures[0].height !== map.background_height_px) {
      throw new Error('Source map bitmap dimensions do not match the staged asset');
    }

    const art = new PIXI.Container();
    const alignment = map.alignment;
    art.pivot.set(alignment.origin_x_px, alignment.origin_y_px);
    art.scale.set(this.config.hexSize / alignment.source_hex_radius_px);
    art.rotation = alignment.rotation_degrees * Math.PI / 180;

    const background = new PIXI.Sprite(textures[0]);
    background.scale.set(map.width_px / textures[0].width);
    art.addChild(background);
    map.tiles.forEach((tile, index) => {
      const sprite = new PIXI.Sprite(textures[index + 1]);
      sprite.width = tile.width;
      sprite.height = tile.height;
      sprite.anchor.set(0.5);
      sprite.position.set(tile.x + tile.width / 2, tile.y + tile.height / 2);
      sprite.rotation = tile.rotation * Math.PI / 180;
      sprite.alpha = tile.alpha;
      art.addChild(sprite);
    });

    const mask = new PIXI.Graphics();
    roomHexes.filter((hex) => hex.is_visible !== false && hex.is_discovered !== false).forEach((hex) => {
      const center = this.hexVisualPosition(Number(hex.q), Number(hex.r));
      mask.beginFill(0xffffff);
      mask.drawPolygon(this._createHexPolygonPoints(center.x, center.y, this.config.hexSize));
      mask.endFill();
    });
    this.backgroundContainer.addChild(art, mask);
    art.mask = mask;
  }

  /**
   * Render a level-map aggregate: footprints, ports, room objects, and links.
   *
   * Layers, bottom to top, inside the world container so pan/zoom apply
   * uniformly: footprint hexes (hexContainer), port markers, link lines, and
   * placed room object tokens (propsContainer). A hex claimed by more than one
   * placement is drawn in the overlap style regardless of terrain; the author
   * must see it.
   *
   * @param {{placements: Array, ports: Array, objects: Array, links: Array, occupancy: object}} map
   * @param {number} hexSize
   */
  _renderMapAggregate(map, hexSize) {
    this.hexContainer.sortableChildren = true;
    const occupancy = map.occupancy || {};
    const placementLabelAnchors = [];
    const placementLayerPriority = (placement) => {
      if (placement?.readOnly === true) return 0;
      return placement?.baseLayer === true ? 1 : 2;
    };
    const orderedPlacements = [...map.placements].sort((a, b) =>
      placementLayerPriority(a) - placementLayerPriority(b));
    orderedPlacements.forEach((placement, index) => {
      const tint = _placementTint(placement, index);
      const hexes = Array.isArray(placement?.hexes) ? placement.hexes : [];
      let sumX = 0;
      let sumY = 0;
      let count = 0;
      hexes.forEach((hex) => {
        const q = Number(hex?.q);
        const r = Number(hex?.r);
        if (!Number.isInteger(q) || !Number.isInteger(r)) {
          return;
        }
        const center = this.axialToPixel(q, r, hexSize);
        sumX += center.x;
        sumY += center.y + this.elevationVisualOffset(hex?.elevation_ft);
        count += 1;
        const claimants = occupancy[`${q}:${r}`];
        const overlapping = Array.isArray(claimants) && claimants.length > 1;
        const terrainStyle = _resolveRoomHexStyle(hex);
        const style = overlapping
          ? MAP_OVERLAP_HEX_STYLE
          : placement?.baseLayer
            ? terrainStyle
            : {
                ...terrainStyle,
                fillColor: _blendColor(terrainStyle.fillColor, tint, 0.18),
                lineColor: tint,
              };
        const mapHex = {
          ...hex,
          hex_id: `${placement.placementId || placement.placement_id || index}:${q}:${r}`,
          placement_id: placement.placementId || placement.placement_id || null,
          placement_label: placement.displayLabel || placement.roomName || placement.label || null,
        };
        const graphic = this._createHex(q, r, hexSize, _resolveHexStyleForCanvas(style, this.config), mapHex);
        graphic.mapHexData = mapHex;
      });
      if (count > 0 && placement?.readOnly !== true) {
        const rawLabel = String(
          placement?.displayLabel
          || placement?.roomName
          || placement?.label
          || placement?.placementId
          || placement?.placement_id
          || `Room ${index + 1}`,
        ).trim();
        const label = rawLabel.length > 48 ? `${rawLabel.slice(0, 45)}…` : rawLabel;
        placementLabelAnchors.push({
          text: label || `Room ${index + 1}`,
          x: sumX / count,
          y: sumY / count,
          tint,
        });
      }
    });
    this.hexContainer.sortChildren?.();

    if (!this.propsContainer) {
      return;
    }
    const overlay = new PIXI.Graphics();
    overlay.name = 'mapAggregateOverlay';
    overlay.eventMode = 'none';
    map.links.forEach((link) => {
      const from = link?.from;
      const to = link?.to;
      if (!from || !to) {
        return;
      }
      const a = this.axialToPixel(Number(from.q), Number(from.r), hexSize);
      const b = this.axialToPixel(Number(to.q), Number(to.r), hexSize);
      a.y += this.elevationVisualOffset(from?.elevation_ft);
      b.y += this.elevationVisualOffset(to?.elevation_ft);
      overlay.lineStyle(3, link?.kind === 'secret_door' ? 0xa855f7 : 0xf8fafc, 0.9);
      overlay.moveTo(a.x, a.y);
      overlay.lineTo(b.x, b.y);
    });
    this.propsContainer.addChild(overlay);

    placementLabelAnchors.forEach((anchor) => {
      const wrap = new PIXI.Container();
      wrap.name = 'mapRoomLabel';
      wrap.eventMode = 'none';
      wrap.position.set(anchor.x, anchor.y);

      const text = new PIXI.Text(anchor.text, {
        fontFamily: 'Arial',
        fontSize: 12,
        fill: 0xf8fafc,
        fontWeight: 'bold',
        align: 'center',
      });
      if (text.anchor && typeof text.anchor.set === 'function') {
        text.anchor.set(0.5);
      }

      const padX = 8;
      const padY = 4;
      const width = text.width + (padX * 2);
      const height = text.height + (padY * 2);
      const bg = new PIXI.Graphics();
      bg.lineStyle(1, anchor.tint, 0.95);
      bg.beginFill(0x0f172a, 0.82);
      bg.drawRoundedRect(-width / 2, -height / 2, width, height, 6);
      bg.endFill();

      wrap.addChild(bg);
      wrap.addChild(text);
      this.propsContainer.addChild(wrap);
    });
    this._scaleMapRoomLabels(this.propsContainer.scale.x);

    // Each port marker is its own hit target so the shell can drive the
    // click-to-link gesture without hit-testing geometry itself.
    map.ports.forEach((port) => {
      const q = Number(port?.q);
      const r = Number(port?.r);
      const edge = Number(port?.edge);
      if (!Number.isInteger(q) || !Number.isInteger(r) || !Number.isInteger(edge)) {
        return;
      }
      const center = this.axialToPixel(q, r, hexSize);
      // Edge e faces EDGE_DIRECTIONS[e]; marker sits on that edge's midpoint.
      const angle = (Math.PI / 3) * edge + Math.PI / 6;
      const x = center.x + Math.cos(angle) * hexSize * 0.8;
      const elevationOffset = this.elevationVisualOffset(port?.elevation_ft);
      const y = center.y + elevationOffset + Math.sin(angle) * hexSize * 0.8;
      const isEntry = port?.kind === 'entry';
      const color = isEntry ? 0x38bdf8 : (port?.linked ? 0x22c55e : 0xf59e0b);
      const marker = new PIXI.Graphics();
      marker.name = 'mapPortMarker';
      const highlight = MAP_PORT_HIGHLIGHT[port?.highlight] || null;
      if (highlight) {
        marker.lineStyle(3, highlight, 0.95);
        marker.drawCircle(x, y, hexSize * 0.32);
      }
      marker.lineStyle(2, color, 1);
      if (isEntry || port?.linked) {
        marker.beginFill(color, 0.9);
      } else {
        marker.beginFill(color, 0.001);
      }
      marker.drawCircle(x, y, hexSize * 0.18);
      marker.endFill();
      marker.hitArea = new PIXI.Circle(x, y, hexSize * 0.3);
      marker.eventMode = 'static';
      marker.cursor = 'pointer';
      marker.on('pointerdown', (event) => {
        this.bus.emit('canvas:port-clicked', {
          placementId: port.placementId,
          portId: port.portId,
          kind: port.kind,
          q,
          r,
          edge,
          button: event.data?.button ?? 0,
        });
      });
      marker.on('pointerup', () => {
        this.bus.emit('canvas:port-released', { placementId: port.placementId, portId: port.portId });
      });
      this.propsContainer.addChild(marker);
    });
    (map.objects || []).forEach((object) => {
      const family = String(object?.family || '');
      if (!family) {
        throw new Error(`map_object_family_missing:${object?.instanceId || '?'}`);
      }
      const color = MAP_OBJECT_FAMILY_COLORS[family] ?? MAP_OBJECT_FAMILY_FALLBACK;
      const hexes = Array.isArray(object?.hexes) ? object.hexes : [];
      if (hexes.length === 0) {
        throw new Error(`map_object_hexes_missing:${object?.instanceId || '?'}`);
      }
      if (hexes.length > 1) {
        const token = new PIXI.Graphics();
        token.name = 'mapObjectToken';
        token.eventMode = 'none';
        token.lineStyle(1, 0x0f172a, 0.9);
        token.beginFill(color, 0.8);
        hexes.forEach((hex) => {
          const center = this.axialToPixel(Number(hex.q), Number(hex.r), hexSize);
          const y = center.y + this.elevationVisualOffset(hex?.elevation_ft ?? object?.elevation_ft);
          token.drawPolygon(this.hexPolygonPoints(center.x, y, hexSize * 0.96));
        });
        token.endFill();
        this.propsContainer.addChild(token);
        return;
      }
      const anchor = this.axialToPixel(Number(object.q), Number(object.r), hexSize);
      const token = new PIXI.Container();
      token.name = 'mapObjectToken';
      token.eventMode = 'none';
      token.position.set(anchor.x, anchor.y + this.elevationVisualOffset(object?.elevation_ft));
      if (family === 'actor' && String(object?.portraitUrl || '').trim() !== '') {
        const portrait = new PIXI.Sprite(PIXI.Texture.from(String(object.portraitUrl)));
        portrait.name = 'mapActorPortrait';
        portrait.anchor?.set?.(0.5);
        portrait.width = hexSize * 0.64;
        portrait.height = hexSize * 0.64;
        const portraitMask = new PIXI.Graphics();
        portraitMask.beginFill(0xffffff);
        portraitMask.drawCircle(0, 0, hexSize * 0.32);
        portraitMask.endFill();
        portrait.mask = portraitMask;
        token.addChild(portraitMask);
        token.addChild(portrait);
      }
      const face = new PIXI.Graphics();
      face.lineStyle(1.5, 0x0f172a, 1);
      face.beginFill(color, 0.9);
      face.drawCircle(0, 0, hexSize * 0.32);
      face.endFill();
      face.beginFill(0x0f172a, 0.9);
      const facing = Number(object?.facing || 0);
      const angle = (Math.PI / 3) * facing - Math.PI / 2;
      const tip = hexSize * 0.32;
      const base = hexSize * 0.14;
      face.drawPolygon([
        Math.cos(angle) * tip, Math.sin(angle) * tip,
        Math.cos(angle + 2.5) * base, Math.sin(angle + 2.5) * base,
        Math.cos(angle - 2.5) * base, Math.sin(angle - 2.5) * base,
      ]);
      face.endFill();
      token.addChild(face);
      const labelText = family === 'actor'
        ? String(object?.name || family.slice(0, 1).toUpperCase() || '?').trim()
        : family.slice(0, 1).toUpperCase() || '?';
      const label = new PIXI.Text(labelText, {
        fontFamily: 'Arial',
        fontSize: Math.max(10, hexSize * 0.28),
        fill: 0xf8fafc,
        fontWeight: 'bold',
      });
      label.anchor?.set?.(0.5);
      token.addChild(label);
      this.propsContainer.addChild(token);
    });
  }

  /**
   * Draws or clears the link rubber-band in the fx layer.
   */
  _renderMapLinkPreview(preview) {
    if (this._linkPreviewOverlay) {
      this._linkPreviewOverlay.destroy();
      this._linkPreviewOverlay = null;
    }
    const from = preview?.from;
    const to = preview?.to;
    if (!from || !to || !this.fxContainer || !window.PIXI) {
      return;
    }
    const hexSize = this.config.hexSize;
    const a = this.axialToPixel(Number(from.q), Number(from.r), hexSize);
    const b = this.axialToPixel(Number(to.q), Number(to.r), hexSize);
    const overlay = new PIXI.Graphics();
    overlay.eventMode = 'none';
    overlay.lineStyle(3, 0xfacc15, 0.9);
    overlay.moveTo(a.x, a.y);
    overlay.lineTo(b.x, b.y);
    overlay.beginFill(0xfacc15, 0.9);
    overlay.drawCircle(b.x, b.y, hexSize * 0.2);
    overlay.endFill();
    this._linkPreviewOverlay = overlay;
    this.fxContainer.addChild(overlay);
  }

  /**
   * Draws or clears the drag ghost in the fx layer.
   */
  _renderMapGhost(ghost) {
    if (this._ghostOverlay) {
      this._ghostOverlay.destroy();
      this._ghostOverlay = null;
    }
    const hexes = Array.isArray(ghost?.hexes) ? ghost.hexes : [];
    if (!hexes.length || !this.fxContainer || !window.PIXI) {
      return;
    }
    const hexSize = this.config.hexSize;
    const color = ghost.valid === false ? 0xef4444 : 0x22c55e;
    const overlay = new PIXI.Graphics();
    overlay.eventMode = 'none';
    hexes.forEach((hex) => {
      const q = Number(hex?.q);
      const r = Number(hex?.r);
      if (!Number.isInteger(q) || !Number.isInteger(r)) {
        return;
      }
      const center = this.axialToPixel(q, r, hexSize);
      overlay.lineStyle(2, color, 0.95);
      overlay.beginFill(color, 0.35);
      overlay.drawPolygon(this._createHexPolygonPoints(center.x, center.y, hexSize));
      overlay.endFill();
    });
    this._ghostOverlay = overlay;
    this.fxContainer.addChild(overlay);
  }

  /**
   * Find a rendered hex PIXI.Graphics by axial coordinates.
   * @param {number} q
   * @param {number} r
   * @returns {PIXI.Graphics|null}
   */
  findHexByCoords(q, r) {
    return this._renderedHexByPosition?.get(`${Number(q)}:${Number(r)}`) || null;
  }

  getRenderedHexesInRange(q, r, radius) {
    const originQ = Number(q);
    const originR = Number(r);
    const range = Number(radius);
    if (!Number.isSafeInteger(originQ)
      || !Number.isSafeInteger(originR)
      || !Number.isSafeInteger(range)
      || range < 0) {
      throw new TypeError('[HexCanvas] rendered hex range requires integer q/r and a non-negative integer radius.');
    }
    const hexes = [];
    for (let dq = -range; dq <= range; dq += 1) {
      const drMin = Math.max(-range, -dq - range);
      const drMax = Math.min(range, -dq + range);
      for (let dr = drMin; dr <= drMax; dr += 1) {
        const hex = this._renderedHexByPosition.get(`${originQ + dq}:${originR + dr}`);
        if (hex) hexes.push(hex);
      }
    }
    return hexes;
  }

  findHexByH3(h3Index) {
    const normalizedH3 = String(h3Index || '').trim().toLowerCase();
    if (!normalizedH3) {
      return null;
    }
    return this._renderedHexByH3?.get(normalizedH3) || null;
  }

  /**
   * Redraw a hex with a new style without removing it.
   * @param {PIXI.Graphics} hex
   * @param {number} fillColor
   * @param {number} lineWidth
   * @param {number} lineColor
   * @param {number} [alpha=1]
   */
  drawHexStyle(hex, fillColor, lineWidth, lineColor, alpha = 1) {
    hex.clear();
    hex.beginFill(fillColor, alpha);
    hex.lineStyle(lineWidth, lineColor, 1);
    this._drawHexShape(hex, this.config.hexSize);
    hex.endFill();
  }

  clearMovementBandOverlay() {
    const overlay = this._movementBandOverlay;
    this._movementBandOverlay = null;
    if (!overlay) {
      return;
    }
    if (overlay.parent && !overlay.parent.destroyed) {
      overlay.parent.removeChild(overlay);
    }
    if (!overlay.destroyed && overlay.geometry) {
      overlay.destroy({ children: true });
    }
  }

  renderMovementBandOverlay(bands = {}) {
    this.clearMovementBandOverlay();
    if (!this.uiContainer || !window.PIXI) {
      return;
    }

    const overlay = new PIXI.Graphics();
    overlay.name = 'movementBandOverlay';
    overlay.eventMode = 'none';
    overlay.zIndex = 405;
    [
      { key: 'step', fill: 0x38bdf8, line: 0xe0f2fe, alpha: 0.42 },
      { key: 'stride1', fill: 0x22c55e, line: 0xbbf7d0, alpha: 0.34 },
      { key: 'stride2', fill: 0xf59e0b, line: 0xfef3c7, alpha: 0.30 },
      { key: 'stride3', fill: 0xef4444, line: 0xfee2e2, alpha: 0.28 },
    ].forEach(({ key, fill, line, alpha }) => {
      const hexes = Array.isArray(bands?.[key]) ? bands[key] : [];
      hexes.forEach((hex) => {
        const q = Number(hex?.q);
        const r = Number(hex?.r);
        if (!Number.isFinite(q) || !Number.isFinite(r)) {
          return;
        }
        const pos = this.axialToPixel(q, r, this.config.hexSize);
        const offsetY = this._hexVisualOffsets.get(`${q}:${r}`) || 0;
        pos.y += offsetY;
        overlay.beginFill(fill, alpha);
        overlay.lineStyle(2, line, Math.min(1, alpha + 0.2));
        overlay.drawPolygon(this._createHexPolygonPoints(pos.x, pos.y, this.config.hexSize * 0.92));
        overlay.endFill();
      });
    });

    this.uiContainer.addChild(overlay);
    this._movementBandOverlay = overlay;
  }

  // ---------------------------------------------------------------------------
  // Public: HUD
  // ---------------------------------------------------------------------------

  /**
   * Draw the compass rose in the bottom-right HUD corner.
   * Safe to call multiple times — clears and redraws.
   */
  drawCompassRose() {
    if (!this.hudContainer || !this.app) return;

    // Remove prior compass if any
    const prev = this.hudContainer.getChildByName('compass');
    if (prev) {
      this.hudContainer.removeChild(prev);
      prev.destroy({ children: true });
    }

    const root = new PIXI.Container();
    root.name = 'compass';

    const cx = this.app.screen.width - 50;
    const cy = this.app.screen.height - 55;
    const r = 22;
    const edgeDirections = [
      { key: 'N', angle: -Math.PI / 2, color: 0xe53e3e },
      { key: 'NE', angle: -Math.PI / 6, color: 0xa0aec0 },
      { key: 'SE', angle: Math.PI / 6, color: 0xa0aec0 },
      { key: 'S', angle: Math.PI / 2, color: 0xa0aec0 },
      { key: 'SW', angle: (5 * Math.PI) / 6, color: 0xa0aec0 },
      { key: 'NW', angle: -(5 * Math.PI) / 6, color: 0xa0aec0 },
    ];

    const g = new PIXI.Graphics();
    // Background disc
    g.beginFill(0x1a202c, 0.7);
    g.drawCircle(cx, cy, r + 6);
    g.endFill();
    g.lineStyle(1, 0x4a5568, 0.8);
    g.drawCircle(cx, cy, r + 6);
    // Hex orientation guide (flat-top)
    g.lineStyle(1, 0x64748b, 0.45);
    for (let i = 0; i < 6; i++) {
      const angle = (Math.PI / 3) * i;
      const x = cx + r * Math.cos(angle);
      const y = cy + r * Math.sin(angle);
      i === 0 ? g.moveTo(x, y) : g.lineTo(x, y);
    }
    g.closePath();
    // Direction arrows
    edgeDirections.forEach(({ angle, color }) => {
      const tipX = cx + Math.cos(angle) * (r + 2);
      const tipY = cy + Math.sin(angle) * (r + 2);
      const baseCx = cx + Math.cos(angle) * (r - 6);
      const baseCy = cy + Math.sin(angle) * (r - 6);
      const perpX = -Math.sin(angle) * 4;
      const perpY = Math.cos(angle) * 4;
      g.beginFill(color);
      g.drawPolygon([tipX, tipY, baseCx + perpX, baseCy + perpY, baseCx - perpX, baseCy - perpY]);
      g.endFill();
    });
    root.addChild(g);

    // Cardinal labels (centred on a constant radius so all are equidistant)
    const labelStyle = { fontFamily: 'Arial', fontSize: 11, fill: 0xe2e8f0, fontWeight: 'bold' };
    const labelRadius = r + 14;
    edgeDirections.forEach(({ key, angle }) => {
      const label = new PIXI.Text(key, labelStyle);
      if (label.anchor && typeof label.anchor.set === 'function') {
        label.anchor.set(0.5);
      }
      label.x = cx + Math.cos(angle) * labelRadius;
      label.y = cy + Math.sin(angle) * labelRadius;
      root.addChild(label);
    });

    this.hudContainer.addChild(root);
  }

  /**
   * Show (or update) the room name banner at the top of the canvas HUD.
   * @param {string} roomName
   * @param {string|null} [subtitle]
   */
  showRoomBanner(roomName, subtitle = null) {
    if (!this.hudContainer || !this.app) return;

    if (this._roomBanner) {
      this.hudContainer.removeChild(this._roomBanner);
      this._roomBanner.destroy({ children: true });
      this._roomBanner = null;
    }

    const container = new PIXI.Container();
    const screenW = this.app.screen.width;

    const bg = new PIXI.Graphics();
    bg.beginFill(0x1a202c, 0.85);
    bg.drawRoundedRect(10, 8, screenW - 20, subtitle ? 46 : 32, 6);
    bg.endFill();
    container.addChild(bg);

    const title = new PIXI.Text(roomName, {
      fontFamily: 'Arial',
      fontSize: 16,
      fontWeight: 'bold',
      fill: 0xf7fafc,
    });
    title.x = 20;
    title.y = 12;
    container.addChild(title);

    if (subtitle) {
      const sub = new PIXI.Text(subtitle, { fontFamily: 'Arial', fontSize: 11, fill: 0xa0aec0 });
      sub.x = 20;
      sub.y = 32;
      container.addChild(sub);
    }

    this.hudContainer.addChild(container);
    this._roomBanner = container;
  }

  // ---------------------------------------------------------------------------
  // Public: hex coordinate math
  // ---------------------------------------------------------------------------

  /**
   * Convert flat-top axial coordinates to pixel position (relative to world center).
   * @param {number} q
   * @param {number} r
   * @param {number} [size]
   * @returns {{ x: number, y: number }}
   */
  axialToPixel(q, r, size = this.config.hexSize) {
    return {
      x: size * (1.5 * q),
      y: size * (Math.sqrt(3) / 2 * q + Math.sqrt(3) * r),
    };
  }

  /**
   * Convert pixel position to axial coordinates (snapped to nearest hex).
   * @param {number} x
   * @param {number} y
   * @param {number} [size]
   * @returns {{ q: number, r: number }}
   */
  pixelToAxial(x, y, size = this.config.hexSize) {
    const q = (2 / 3 * x) / size;
    const r = (-1 / 3 * x + Math.sqrt(3) / 3 * y) / size;
    return this.roundAxial(q, r);
  }

  pixelToVisualAxial(x, y, size = this.config.hexSize) {
    const children = this.hexContainer?.children || [];
    for (let index = children.length - 1; index >= 0; index -= 1) {
      const hex = children[index];
      const q = Number(hex?.hexData?.q);
      const r = Number(hex?.hexData?.r);
      if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r)) {
        continue;
      }
      const localX = Number(x) - Number(hex.x);
      const absoluteX = Math.abs(localX);
      if (absoluteX > size) {
        continue;
      }
      const halfHeight = absoluteX <= size / 2
        ? Math.sqrt(3) / 2 * size
        : Math.sqrt(3) * (size - absoluteX);
      const visualOffset = Number(hex.visualElevationOffset || 0);
      const topY = Number(hex.y);
      const baseY = topY - visualOffset;
      const minimumY = Math.min(topY, baseY) - halfHeight;
      const maximumY = Math.max(topY, baseY) + halfHeight;
      if (Number(y) >= minimumY && Number(y) <= maximumY) {
        return { q, r };
      }
    }
    return this.pixelToAxial(x, y, size);
  }

  elevationVisualOffset(elevationFt) {
    const elevation = Number(elevationFt);
    const bounded = Number.isFinite(elevation)
      ? Math.max(MIN_VISUAL_ELEVATION_FT, Math.min(MAX_VISUAL_ELEVATION_FT, elevation))
      : 0;
    return -bounded * ELEVATION_SCREEN_PX_PER_FT;
  }

  elevationZIndex(elevationFt, positionY = 0) {
    const elevation = Number(elevationFt);
    const bounded = Number.isFinite(elevation)
      ? Math.max(MIN_VISUAL_ELEVATION_FT, Math.min(MAX_VISUAL_ELEVATION_FT, elevation))
      : 0;
    const rank = bounded - MIN_VISUAL_ELEVATION_FT;
    const y = Number(positionY);
    return rank * ELEVATION_Z_ORDER_STRIDE + (Number.isFinite(y) ? y : 0);
  }

  _shadeColor(color, factor) {
    const numeric = Number(color) || 0;
    const red = Math.min(255, Math.round(((numeric >> 16) & 0xff) * factor));
    const green = Math.min(255, Math.round(((numeric >> 8) & 0xff) * factor));
    const blue = Math.min(255, Math.round((numeric & 0xff) * factor));
    return (red << 16) | (green << 8) | blue;
  }

  getHexVisualOffset(q, r) {
    return Number(this._hexVisualOffsets.get(`${Number(q)}:${Number(r)}`) || 0);
  }

  hexVisualPosition(q, r, size = this.config.hexSize) {
    const position = this.axialToPixel(Number(q), Number(r), size);
    position.y += this.getHexVisualOffset(q, r);
    return position;
  }

  /**
   * Round fractional axial coordinates to the nearest integer hex.
   * @param {number} q
   * @param {number} r
   * @returns {{ q: number, r: number }}
   */
  roundAxial(q, r) {
    const s = -q - r;
    let rq = Math.round(q);
    let rr = Math.round(r);
    const rs = Math.round(s);
    const qDiff = Math.abs(rq - q);
    const rDiff = Math.abs(rr - r);
    const sDiff = Math.abs(rs - s);
    if (qDiff > rDiff && qDiff > sDiff) {
      rq = -rr - rs;
    } else if (rDiff > sDiff) {
      rr = -rq - rs;
    }
    return { q: rq, r: rr };
  }

  // ---------------------------------------------------------------------------
  // Private: PIXI initialization
  // ---------------------------------------------------------------------------

  _initPixiApp() {
    this.app = new PIXI.Application({
      width: this.container.clientWidth || 800,
      height: this.container.clientHeight || 600,
      backgroundColor: this.config.backgroundColor,
      antialias: true,
      resolution: window.devicePixelRatio || 1,
      autoDensity: true,
    });
    if (this.container.firstChild) {
      this.container.insertBefore(this.app.view, this.container.firstChild);
    } else {
      this.container.appendChild(this.app.view);
    }
    this.app.stage.interactive = true;
    this.app.stage.hitArea = this.app.screen;
  }

  _buildSceneLayers() {
    const stage = this.app.stage;
    stage.sortableChildren = true;

    const makeLayer = (zIndex) => {
      const c = new PIXI.Container();
      c.zIndex = zIndex;
      stage.addChild(c);
      return c;
    };

    this.backgroundContainer = makeLayer(5);
    this._fadeOutContainer   = makeLayer(9);
    this.hexContainer        = makeLayer(10);
    this._h3DistrictLayer    = makeLayer(12);
    this.gridContainer       = makeLayer(20);
    this.propsContainer      = makeLayer(25);
    this.objectContainer     = makeLayer(30);
    this.fxContainer         = makeLayer(35);
    this.uiContainer         = makeLayer(40);
    this.interactionContainer = makeLayer(45);
    this.hudContainer        = makeLayer(50);

    // Interaction layer needs to capture pointer events
    this.interactionContainer.eventMode = 'passive';
    this.interactionContainer.interactiveChildren = true;

    // Center world-space layers
    const cx = this.app.screen.width / 2;
    const cy = this.app.screen.height / 2;
    for (const layer of this._worldLayers()) {
      layer.x = cx;
      layer.y = cy;
    }
  }

  _setupPanZoom() {
    let isDragging = false;
    let dragStart = { x: 0, y: 0 };
    const bus = this.bus;
    const cfg = this.config;

    this.app.stage.on('pointerdown', (e) => {
      if (!this.config.stagePanEnabled || !this._panEnabled || (e?.target && e.target !== this.app.stage)) {
        return;
      }
      isDragging = true;
      dragStart = { x: e.data.global.x, y: e.data.global.y };
    });
    this.app.stage.on('pointerup', () => { isDragging = false; });
    this.app.stage.on('pointerupoutside', () => { isDragging = false; });
    this.app.stage.on('pointermove', (e) => {
      if (!isDragging || !this._panEnabled) return;
      const dx = e.data.global.x - dragStart.x;
      const dy = e.data.global.y - dragStart.y;
      this.setWorldPosition(this.hexContainer.x + dx, this.hexContainer.y + dy);
      dragStart = { x: e.data.global.x, y: e.data.global.y };
    });

    if (cfg.wheelZoomEnabled !== false) {
      this._wheelHandler = (e) => {
        e.preventDefault();
        const rect = this.app.view.getBoundingClientRect();
        if (cfg.wheelZoomHandler?.({
          point: {
            x: e.clientX - rect.left,
            y: e.clientY - rect.top,
          },
          deltaY: e.deltaY,
          event: e,
        }) === true) {
          return;
        }
        const delta = e.deltaY < 0 ? 1.1 : 0.9;
        const currentScale = this.hexContainer.scale.x;
        const newScale = Math.min(
          cfg.maxZoom,
          Math.max(cfg.minZoom, currentScale * delta),
        );
        if (newScale === currentScale) return;
        this.setWorldScale(newScale);
        bus.emit('canvas:zoom-changed', { scale: newScale });
      };
      this.app.view.addEventListener('wheel', this._wheelHandler, { passive: false });
    }

    this._leaveHandler = () => { isDragging = false; };
    this.app.view.addEventListener('mouseleave', this._leaveHandler);
  }

  // ---------------------------------------------------------------------------
  // Private: hex creation
  // ---------------------------------------------------------------------------

  spawnClickRadiation(clientX, clientY, q, r) {
    if (typeof document === 'undefined') {
      return;
    }

    let x = Number(clientX);
    let y = Number(clientY);
    if (!Number.isFinite(x) || !Number.isFinite(y)) {
      const hexPosition = this.axialToPixel(Number(q), Number(r), this.config.hexSize);
      if (hexPosition) {
        const rect = this.app?.view?.getBoundingClientRect?.();
        x = (rect?.left ?? 0) + this.hexContainer.x + hexPosition.x;
        y = (rect?.top ?? 0) + this.hexContainer.y + hexPosition.y;
      }
    }
    if (!Number.isFinite(x) || !Number.isFinite(y)) {
      return;
    }
    const radiation = document.createElement('span');
    radiation.className = 'hex-click-radiation';
    radiation.style.left = `${x}px`;
    radiation.style.top = `${y}px`;
    radiation.setAttribute('aria-hidden', 'true');
    document.body.appendChild(radiation);
    window.setTimeout(() => radiation.remove(), 650);
  }

  showInvalidWaypoint(q, r) {
    const container = this.fxContainer;
    if (!container || !window.PIXI) return;
    if (this._invalidWaypointTimer !== null) {
      globalThis.clearTimeout(this._invalidWaypointTimer);
      this._invalidWaypointTimer = null;
    }
    if (this._invalidWaypointMarker) {
      this._invalidWaypointMarker.parent?.removeChild?.(this._invalidWaypointMarker);
      this._invalidWaypointMarker.destroy?.({ children: true });
      this._invalidWaypointMarker = null;
    }
    const pos = this.hexVisualPosition(Number(q), Number(r), this.config.hexSize);
    if (!pos) return;
    const marker = new PIXI.Graphics();
    const arm = Math.max(12, this.config.hexSize * 0.42);
    marker.lineStyle(5, 0xef4444, 1);
    marker.drawCircle(pos.x, pos.y, arm * 1.25);
    marker.moveTo(pos.x - arm, pos.y - arm);
    marker.lineTo(pos.x + arm, pos.y + arm);
    marker.moveTo(pos.x + arm, pos.y - arm);
    marker.lineTo(pos.x - arm, pos.y + arm);
    marker.endFill();
    container.addChild(marker);
    this._invalidWaypointMarker = marker;
    this._invalidWaypointTimer = globalThis.setTimeout(() => {
      marker.parent?.removeChild?.(marker);
      marker.destroy?.({ children: true });
      if (this._invalidWaypointMarker === marker) {
        this._invalidWaypointMarker = null;
      }
      this._invalidWaypointTimer = null;
    }, 900);
  }

  /**
   * Create a single hex PIXI.Graphics at (q, r) and wire pointer events → bus.
   * @param {number} q
   * @param {number} r
   * @param {number} size
   */
  _createHex(q, r, size, style = null, roomHex = null, geometry = null) {
    const hex = new PIXI.Graphics();
    const pos = geometry?.position || this.axialToPixel(q, r, size);
    const resolvedStyle = style || DEFAULT_HEX_STYLE;
    const elevation = Number(roomHex?.elevation_ft);
    const boundedElevation = Number.isFinite(elevation)
      ? Math.max(MIN_VISUAL_ELEVATION_FT, Math.min(MAX_VISUAL_ELEVATION_FT, elevation))
      : 0;
    const visualOffset = this.elevationVisualOffset(boundedElevation);
    const flatPolygon = geometry ? null : this._createHexPolygonPoints(0, 0, size);
    const polygon = geometry
      ? geometry.vertices
      : Array.from({ length: flatPolygon.length / 2 }, (_, index) => [
          flatPolygon[index * 2],
          flatPolygon[index * 2 + 1],
        ]);
    if (visualOffset !== 0) {
      const depth = -visualOffset;
      const steps = Math.max(1, Math.ceil(Math.abs(depth) / 2));
      const baseColor = Number(resolvedStyle.fillColor ?? resolvedStyle.fill ?? 0x475569);
      for (let step = steps; step >= 1; step--) {
        const offsetY = depth * step / steps;
        const sidePolygon = polygon.map((point) => [point[0], point[1] + offsetY]).flat();
        hex.beginFill(
          this._shadeColor(baseColor, boundedElevation >= 0 ? 0.58 : 0.72),
          Math.min(1, resolvedStyle.fillAlpha ?? 1),
        );
        hex.drawPolygon(sidePolygon);
        hex.endFill();
      }
    }

    this._beginHexFill(hex, resolvedStyle, size);
    hex.lineStyle(resolvedStyle.lineWidth, resolvedStyle.lineColor, resolvedStyle.lineAlpha);
    if (geometry) {
      hex.drawPolygon(geometry.vertices.flat());
    } else {
      this._drawHexShape(hex, size);
    }
    hex.endFill();

    hex.x = pos.x;
    hex.y = pos.y + visualOffset;
    hex.hexData = { q, r };
    hex.roomHexData = roomHex;
    if (q !== null && r !== null
      && Number.isSafeInteger(Number(q)) && Number.isSafeInteger(Number(r))) {
      if (!(this._renderedHexByPosition instanceof Map)) {
        this._renderedHexByPosition = new Map();
      }
      this._renderedHexByPosition.set(`${Number(q)}:${Number(r)}`, hex);
    }
    const h3Index = String(
      roomHex?.hex_id
      || roomHex?.h3_index_res14
      || roomHex?.h3_index
      || ''
    ).trim().toLowerCase();
    if (h3Index) {
      if (!(this._renderedHexByH3 instanceof Map)) {
        this._renderedHexByH3 = new Map();
      }
      this._renderedHexByH3.set(h3Index, hex);
    }
    hex.visualElevationOffset = visualOffset;
    this._hexVisualOffsets.set(`${Number(q)}:${Number(r)}`, visualOffset);
    hex.zIndex = this.elevationZIndex(boundedElevation, pos.y);

    // PIXI v7 pointer contract: use eventMode for hit testing.
    const passiveScopeHex = roomHex?.h3_scope_passive === true;
    const visibleDoor = passiveScopeHex && roomHex?.is_visible !== false
      && Array.isArray(roomHex?.objects)
      && roomHex.objects.some((object) => object?.category === 'door');
    const interactive = !passiveScopeHex || visibleDoor
      || Boolean(this.config?.interactivePassiveScope);
    hex.eventMode = interactive ? 'static' : 'none';
    hex.cursor = interactive ? 'pointer' : 'default';
    hex.interactive = interactive;
    hex.buttonMode = interactive;

    let geographicHover = null;
    if (roomHex?.geographic_h3_cell && geometry) {
      geographicHover = new PIXI.Graphics();
      geographicHover.eventMode = 'none';
      geographicHover.beginFill(0x38bdf8, 0.35);
      geographicHover.lineStyle(3, 0x38bdf8, 1);
      geographicHover.drawPolygon(geometry.vertices.flat());
      geographicHover.endFill();
      geographicHover.visible = Boolean(roomHex.geographic_hovered);
      if (geographicHover.visible) this._geographicHoverGraphic = geographicHover;
      hex.addChild(geographicHover);
    }

    if (interactive) {
      hex.on('pointerover', () => {
        if (geographicHover) {
          if (this._geographicHoverGraphic && this._geographicHoverGraphic !== geographicHover) {
            this._geographicHoverGraphic.visible = false;
          }
          this._geographicHoverGraphic = geographicHover;
          geographicHover.visible = true;
          return;
        }
        this._showHexHoverInfo(q, r, roomHex);
        if (this.currentDisplayResolution === 9) {
          this.bus.emit('canvas:district-hovered', { h3_index_res9: roomHex?.h3_index_res9 || null });
        } else if (!passiveScopeHex) {
          this.bus.emit('canvas:hex-hovered', { q, r });
        }
      });
      hex.on('pointerout',  () => {
        if (geographicHover) {
          geographicHover.visible = false;
          if (this._geographicHoverGraphic === geographicHover) this._geographicHoverGraphic = null;
          return;
        }
        this._hideHexHoverInfo();
        if (this.currentDisplayResolution !== 9 && !passiveScopeHex) {
          this.bus.emit('canvas:hex-out', { q, r });
        }
      });
      hex.on('pointerdown', (event) => {
        if (roomHex?.geographic_h3_cell) {
          this.bus.emit('canvas:geographic-cell-selected', { h3_cell: roomHex.geographic_h3_cell });
          return;
        }
        if (this.currentDisplayResolution === 9) {
          this.bus.emit('canvas:district-selected', {
            h3_index_res9: roomHex?.h3_index_res9 || null,
          });
          return;
        }
        const originalEvent = event?.data?.originalEvent || null;
        const clientX = Number(originalEvent?.clientX);
        const clientY = Number(originalEvent?.clientY);
        console.info('[HexCanvas] click movement trace', {
          stage: 'pointerdown',
          q,
          r,
          h3: roomHex?.hex_id || roomHex?.h3_index_res14 || roomHex?.h3_index || null,
          passive: roomHex?.h3_scope_passive === true,
          visible: roomHex?.is_visible !== false,
          button: event.data?.button ?? 0,
        });
        this.spawnClickRadiation(
          Number.isFinite(clientX) ? clientX : null,
          Number.isFinite(clientY) ? clientY : null,
          q,
          r,
        );
        this.bus.emit('canvas:hex-clicked', {
          q,
          r,
          button: event.data?.button ?? 0,
          clientX: Number.isFinite(clientX) ? clientX : null,
          clientY: Number.isFinite(clientY) ? clientY : null,
          roomHex,
        });
      });
      hex.on('pointerup', () => {
        if (roomHex?.geographic_h3_cell) return;
        if (this.currentDisplayResolution !== 9 && !passiveScopeHex) {
          this.bus.emit('canvas:hex-released', { q, r });
        }
      });
    }

    this.hexContainer.addChild(hex);
    if (!roomHex?.geographic_h3_cell) {
      this._renderHexAttributeIndicators(pos, size, roomHex, visualOffset);
    }

    if (resolvedStyle.showCoordinates) {
      const label = new PIXI.Text(`${q},${r}`, {
        fontFamily: 'Arial',
        fontSize: 10,
        fill: 0x718096,
        align: 'center',
      });
      label.anchor.set(0.5);
      label.x = pos.x;
      label.y = pos.y + visualOffset;
      this.gridContainer.addChild(label);
      hex.hexCoordText = label;
    }
    return hex;
  }

  async setTerrainTextures(textures) {
    const next = new Map();
    const entries = Array.from((textures instanceof Map ? textures : new Map(Object.entries(textures))).entries());
    const failures = [];
    await Promise.all(entries.map(async ([terrain, url]) => {
      if (!url) {
        return;
      }
      const key = String(terrain).trim().toLowerCase();
      try {
        const texture = await PIXI.Assets.load(String(url));
        if (texture?.baseTexture) {
          texture.baseTexture.wrapMode = PIXI.WRAP_MODES.REPEAT;
        }
        next.set(key, texture);
      }
      catch (error) {
        failures.push(`${key || '(empty)'}: ${error?.message || String(error)}`);
      }
    }));
    if (failures.length > 0) {
      throw new Error(`[HexCanvas] failed to load terrain texture(s): ${failures.join('; ')}`);
    }
    this._terrainTextures = next;
    this.generateHexGrid();
  }

  _resolveTerrainHexStyle(roomHex) {
    const style = _resolveHexStyleForCanvas(_resolveRoomHexStyle(roomHex), this.config);
    if (roomHex?.building_footprint === true) {
      return style;
    }
    const terrainKey = String(roomHex?.terrain_type || '').trim().toLowerCase();
    const texture = this._terrainTextures.get(terrainKey);
    return texture ? { ...style, texture } : style;
  }

  _resolveStairSlope(roomHex) {
    const roomId = String(roomHex?.room_id || this.currentRoomId || '');
    const roomHexes = this._stairHexesByRoom.get(roomId) || this._stairHexesByRoom.get('');
    return roomHexes ? _deriveStairSlopeNeighbors(roomHex, roomHexes) : null;
  }

  _resolveStairSlopeTarget(roomHex, higherHex, size) {
    if (this.currentDisplayResolution === 9 || Array.isArray(this.geographicCells)) {
      return null;
    }
    const roomId = String(roomHex?.room_id || this.currentRoomId || '');
    const rendered = this._renderedRoomCellPositions.get(`${roomId}:${higherHex.q}:${higherHex.r}`);
    const q = Number(rendered?.q ?? higherHex.q);
    const r = Number(rendered?.r ?? higherHex.r);
    return Number.isSafeInteger(q) && Number.isSafeInteger(r)
      ? this.hexVisualPosition(q, r, size)
      : null;
  }

  _beginHexFill(graphics, style, size) {
    const texture = style?.texture;
    if (texture?.baseTexture?.valid && texture.width > 0 && texture.height > 0) {
      graphics.beginTextureFill({
        texture,
        alpha: style.fillAlpha,
        matrix: new PIXI.Matrix().scale((size * 2) / texture.width, (size * 2) / texture.height),
      });
      return;
    }
    graphics.beginFill(style.fillColor, style.fillAlpha);
  }

  _renderHexAttributeIndicators(pos, size, roomHex = null, visualOffset = 0) {
    if (!this.propsContainer || !window.PIXI || !roomHex) {
      return;
    }

    const terrainType = String(roomHex?.terrain_type || '').toLowerCase();
    const isStairs = terrainType === 'stairs'
      || terrainType === 'stairs_up'
      || terrainType === 'stairs_down';
    const slope = isStairs ? this._resolveStairSlope(roomHex) : null;
    const slopeTarget = slope ? this._resolveStairSlopeTarget(roomHex, slope.higher, size) : null;
    const hasVerticalMarker = terrainType === 'open_air' || Boolean(slopeTarget);
    if (!this.config.showHexIndicators && !hasVerticalMarker) {
      return;
    }

    const isDiscovered = roomHex?.is_discovered !== false;
    const isVisible = roomHex?.is_visible !== false;
    const isEntry = roomHex?.is_entry === true;

    const objects = Array.isArray(roomHex?.objects) ? roomHex.objects : [];
    const objectCount = objects.length;

    const elev = Number(roomHex?.elevation_ft);
    const hasElevation = Number.isFinite(elev) && Math.abs(elev) >= 0.5;

    const alpha = !isDiscovered ? 0.55 : (isVisible ? 0.95 : 0.7);

    const root = new PIXI.Container();
    root.x = pos.x;
    root.y = pos.y + visualOffset;
    root.eventMode = 'none';

    if (!isDiscovered) {
      const badge = new PIXI.Graphics();
      badge.beginFill(0x0b1020, 0.8);
      badge.lineStyle(1, 0x94a3b8, 0.35);
      badge.drawCircle(0, 0, Math.max(10, size * 0.18));
      badge.endFill();

      const text = new PIXI.Text('?', {
        fontFamily: 'Arial',
        fontSize: Math.max(12, size * 0.22),
        fill: 0xe2e8f0,
        fontWeight: 'bold',
      });
      text.anchor?.set?.(0.5);

      root.addChild(badge);
      root.addChild(text);

      this.propsContainer.addChild(root);
      return;
    }

    if (terrainType === 'open_air' || slopeTarget) {
      const radius = Math.max(9, size * 0.2);
      const directionColor = terrainType === 'open_air' ? 0xef4444 : 0x4ade80;
      const deltaX = terrainType === 'open_air' ? 0 : slopeTarget.x - pos.x;
      const deltaY = terrainType === 'open_air' ? 1 : slopeTarget.y - pos.y;
      const length = Math.hypot(deltaX, deltaY) || 1;
      const directionX = deltaX / length;
      const directionY = deltaY / length;
      const badge = new PIXI.Graphics();
      badge.lineStyle(1.5, directionColor, alpha);
      badge.beginFill(0x0f172a, 0.92 * alpha);
      badge.drawCircle(0, 0, radius);
      badge.endFill();

      const arrow = new PIXI.Graphics();
      const tipX = directionX * radius * 0.45;
      const tipY = directionY * radius * 0.45;
      const baseX = tipX - directionX * radius * 0.3;
      const baseY = tipY - directionY * radius * 0.3;
      const headWidth = radius * 0.34;
      const perpendicularX = -directionY;
      const perpendicularY = directionX;
      arrow.lineStyle(2, directionColor, alpha);
      arrow.moveTo(-directionX * radius * 0.35, -directionY * radius * 0.35);
      arrow.lineTo(tipX, tipY);
      arrow.moveTo(baseX + perpendicularX * headWidth, baseY + perpendicularY * headWidth);
      arrow.lineTo(tipX, tipY);
      arrow.lineTo(baseX - perpendicularX * headWidth, baseY - perpendicularY * headWidth);
      root.addChild(badge);
      root.addChild(arrow);
    }

    if (!this.config.showHexIndicators) {
      this.propsContainer.addChild(root);
      return;
    }

    if (!isVisible) {
      const g = new PIXI.Graphics();
      g.lineStyle(2, 0x94a3b8, 0.55 * alpha);
      g.drawCircle(-size * 0.48, -size * 0.48, Math.max(6, size * 0.11));
      root.addChild(g);
    }

    if (isEntry) {
      const g = new PIXI.Graphics();
      g.lineStyle(1, 0x0b1020, 0.55 * alpha);
      g.beginFill(0x22c55e, 0.9 * alpha);
      const tipY = -size * 0.18;
      const baseY = size * 0.14;
      const halfW = size * 0.16;
      g.drawPolygon([0, tipY, -halfW, baseY, halfW, baseY]);
      g.endFill();
      root.addChild(g);
    }

    if (objectCount > 0) {
      const label = objectCount > 9 ? '9+' : String(objectCount);
      const g = new PIXI.Graphics();
      g.beginFill(0xa855f7, 0.9 * alpha);
      g.lineStyle(1, 0x0b1020, 0.55 * alpha);
      g.drawCircle(size * 0.48, -size * 0.48, Math.max(8, size * 0.13));
      g.endFill();

      const text = new PIXI.Text(label, {
        fontFamily: 'Arial',
        fontSize: Math.max(10, size * 0.18),
        fill: 0x0b1020,
        fontWeight: 'bold',
      });
      text.anchor?.set?.(0.5);
      text.x = size * 0.48;
      text.y = -size * 0.48;

      root.addChild(g);
      root.addChild(text);
    }

    if (hasElevation) {
      const sign = elev > 0 ? '+' : '';
      const text = new PIXI.Text(`${sign}${Math.round(elev)}ft`, {
        fontFamily: 'Arial',
        fontSize: Math.max(9, size * 0.16),
        fill: 0xe2e8f0,
        fontWeight: 'bold',
      });
      text.anchor?.set?.(0, 1);
      text.x = -size * 0.58;
      text.y = size * 0.58;
      text.alpha = 0.95 * alpha;
      root.addChild(text);
    }

    this.propsContainer.addChild(root);
  }

  _ensureHexHoverUI() {
    if (!window.PIXI || !this.uiContainer) {
      return;
    }

    const liveOutline = this._hoverHexOutline
      && !this._hoverHexOutline.destroyed
      && this._hoverHexOutline.parent === this.uiContainer;
    if (!liveOutline) {
      this._hoverHexOutline = null;
      const outline = new PIXI.Graphics();
      outline.name = 'hoverHexOutline';
      outline.visible = false;
      outline.eventMode = 'none';
      this.uiContainer.addChild(outline);
      this._hoverHexOutline = outline;
    }

    const liveTooltip = this._hoverHexTooltip
      && !this._hoverHexTooltip.destroyed
      && this._hoverHexTooltip.parent === this.uiContainer
      && this._hoverHexTooltipBg
      && !this._hoverHexTooltipBg.destroyed
      && this._hoverHexTooltipText
      && !this._hoverHexTooltipText.destroyed;
    if (!liveTooltip) {
      this._hoverHexTooltip = null;
      this._hoverHexTooltipBg = null;
      this._hoverHexTooltipText = null;
      const tooltip = new PIXI.Container();
      tooltip.name = 'hoverHexTooltip';
      tooltip.visible = false;
      tooltip.eventMode = 'none';

      const bg = new PIXI.Graphics();
      bg.name = 'bg';
      bg.eventMode = 'none';

      const text = new PIXI.Text('', {
        fontFamily: 'Arial',
        fontSize: 12,
        fill: 0xffffff,
        align: 'left',
      });
      text.name = 'text';
      text.eventMode = 'none';

      tooltip.addChild(bg);
      tooltip.addChild(text);
      this.uiContainer.addChild(tooltip);

      this._hoverHexTooltip = tooltip;
      this._hoverHexTooltipBg = bg;
      this._hoverHexTooltipText = text;
    }
  }

  _showHexHoverInfo(q, r, roomHex = null) {
    this._ensureHexHoverUI();

    if (!this._hoverHexOutline) {
      return;
    }

    const qNum = Number(q);
    const rNum = Number(r);
    if (!Number.isFinite(qNum) || !Number.isFinite(rNum)) {
      this._hideHexHoverInfo();
      return;
    }

    const hexSize = Number(this.config?.hexSize || 30);
    const pos = this.hexVisualPosition(qNum, rNum, hexSize);

    const outline = this._hoverHexOutline;
    outline.clear();
    outline.lineStyle(3, 0xfbbf24, 0.9);
    this._drawHexShape(outline, hexSize);
    outline.x = pos.x;
    outline.y = pos.y;
    outline.visible = true;

    // Hover debug tooltip disabled by request (code kept, commented out).
    /*
    const fallbackHexId = this.currentRoomId ? `${this.currentRoomId}:${qNum}:${rNum}` : `${qNum}:${rNum}`;
    const hexId = String(roomHex?.h3_index_res9 || roomHex?.hex_id || fallbackHexId);
    const terrainType = String(roomHex?.terrain_type || 'unknown').trim().toLowerCase() || 'unknown';
    const isStairs = ['stairs', 'stairs_up', 'stairs_down'].includes(terrainType.toLowerCase());
    const slope = isStairs ? this._resolveStairSlope(roomHex) : null;
    const stairAccess = isStairs
      ? slope ? ' (slope follows adjacent elevations)' : ' (slope direction undetermined)'
      : terrainType.toLowerCase() === 'open_air' ? ' (20+ ft fall)' : '';
    const lighting = String(roomHex?.lighting || 'unknown');
    const elevation = Number.isFinite(Number(roomHex?.elevation_ft)) ? Number(roomHex.elevation_ft) : 0;
    const flags = [
      roomHex?.is_entry === true ? 'entry' : null,
      roomHex?.is_visible === true ? 'visible' : null,
      roomHex?.is_discovered === true ? 'discovered' : null,
    ].filter(Boolean).join(', ');
    const objectCount = Array.isArray(roomHex?.objects) ? roomHex.objects.length : 0;
    const districtActors = Array.isArray(roomHex?.district_actors) ? roomHex.district_actors : [];
    const districtObjectNames = Array.isArray(roomHex?.objects)
      ? roomHex.objects.map((object) => String(object?.label || object?.name || object?.title || '').trim()).filter(Boolean)
      : [];

    const text = this._hoverHexTooltipText;
    text.text = this.currentDisplayResolution === 9
      ? [
        `district: ${hexId}`,
        `objects: ${districtObjectNames.join(', ') || (objectCount ? `${objectCount} placed` : 'none visible')}`,
        `actors: ${districtActors.join(', ') || 'none visible'}`,
        'Coverage: loaded area only',
      ].join('\n')
      : [
        `hex: ${hexId}`,
        `q=${qNum} r=${rNum}${flags ? ` (${flags})` : ''}`,
        `terrain=${terrainType}${stairAccess} | light=${lighting} | elev_ft=${elevation}`,
        `objects=${objectCount}`,
      ].join('\n');
    text.x = 10;
    text.y = 8;

    const bg = this._hoverHexTooltipBg;
    const paddingX = 12;
    const paddingY = 10;
    const width = Math.max(140, text.width + paddingX * 2);
    const height = Math.max(44, text.height + paddingY * 2);
    bg.clear();
    bg.beginFill(0x0b1020, 0.86);
    bg.lineStyle(1, 0xffffff, 0.18);
    bg.drawRoundedRect(0, 0, width, height, 8);
    bg.endFill();

    const tooltip = this._hoverHexTooltip;
    tooltip.x = pos.x + hexSize * 0.65;
    tooltip.y = pos.y - hexSize * 0.75;
    tooltip.visible = true;
    */
  }

  _hideHexHoverInfo() {
    if (this._hoverHexOutline
      && !this._hoverHexOutline.destroyed
      && this._hoverHexOutline.parent === this.uiContainer) {
      this._hoverHexOutline.visible = false;
      this._hoverHexOutline.clear();
    }
    else {
      this._hoverHexOutline = null;
    }
    if (this._hoverHexTooltip
      && !this._hoverHexTooltip.destroyed
      && this._hoverHexTooltip.parent === this.uiContainer) {
      this._hoverHexTooltip.visible = false;
    }
    else {
      this._hoverHexTooltip = null;
      this._hoverHexTooltipBg = null;
      this._hoverHexTooltipText = null;
    }
  }

  /**
   * Draw flat-top hexagon vertices on a Graphics object (no fill/line state set).
   * @param {PIXI.Graphics} g
   * @param {number} size
   */
  _drawHexShape(g, size) {
    for (let i = 0; i < 6; i++) {
      const angle = (Math.PI / 3) * i;
      const x = size * Math.cos(angle);
      const y = size * Math.sin(angle);
      i === 0 ? g.moveTo(x, y) : g.lineTo(x, y);
    }
    g.closePath();
  }

  _createHexPolygonPoints(centerX, centerY, size) {
    const points = [];
    for (let i = 0; i < 6; i += 1) {
      const angle = (Math.PI / 3) * i;
      points.push(
        centerX + size * Math.cos(angle),
        centerY + size * Math.sin(angle),
      );
    }
    return points;
  }

  hexPolygonPoints(centerX, centerY, size = this.config.hexSize) {
    return this._createHexPolygonPoints(centerX, centerY, size);
  }

  // ---------------------------------------------------------------------------
  // Private: helpers
  // ---------------------------------------------------------------------------

  /** @returns {PIXI.Container[]} All world-space (pan/zoom) layers */
  _worldLayers() {
    return [
      this.backgroundContainer,
      this._fadeOutContainer,
      this.hexContainer,
      this._h3DistrictLayer,
      this.gridContainer,
      this.propsContainer,
      this.objectContainer,
      this.fxContainer,
      this.uiContainer,
      this.interactionContainer,
    ].filter(Boolean);
  }
}

const DEFAULT_HEX_STYLE = {
  fillColor: 0x2d3748,
  fillAlpha: 1,
  lineColor: 0x4a5568,
  lineAlpha: 1,
  lineWidth: 1,
  showCoordinates: false,
};

const TERRAIN_HEX_STYLES = {
  stone_floor: { fillColor: 0x64748b, lineColor: 0xcbd5e1 },
  rough_stone: { fillColor: 0x475569, lineColor: 0x94a3b8 },
  smooth_stone: { fillColor: 0x94a3b8, lineColor: 0xe2e8f0 },
  dirt: { fillColor: 0x8b5a2b, lineColor: 0xd6a56d },
  grass: { fillColor: 0x3f7d20, lineColor: 0xa3e635 },
  mud: { fillColor: 0x4b3228, lineColor: 0x80604b },
  sand: { fillColor: 0xd6b35d, lineColor: 0xf5d88a },
  snow: { fillColor: 0xe9f3f8, lineColor: 0xa5c3d2 },
  water_shallow: { fillColor: 0x1d4ed8, lineColor: 0x93c5fd },
  water_deep: { fillColor: 0x1e3a8a, lineColor: 0x60a5fa },
  ice: { fillColor: 0xa5f3fc, lineColor: 0xe0faff },
  lava: { fillColor: 0x9a3412, lineColor: 0xf97316 },
  fungal_growth: { fillColor: 0x2f855a, lineColor: 0x86efac },
  bone: { fillColor: 0xd6d3d1, lineColor: 0xfafaf9 },
  crystal: { fillColor: 0x7e22ce, lineColor: 0xc084fc },
  metal_grate: { fillColor: 0x3f3f46, lineColor: 0xa1a1aa },
  wooden_floor: { fillColor: 0x7c4a2d, lineColor: 0xd39a6b },
  carpet: { fillColor: 0x7f1d4b, lineColor: 0xf472b6 },
  rubble: { fillColor: 0x57534e, lineColor: 0xa8a29e },
  stairs: { fillColor: 0x14532d, lineColor: 0x4ade80 },
  noplatform: { fillColor: 0x0b1020, lineColor: 0x64748b },
  open_air: { fillColor: 0x111827, lineColor: 0xef4444 },
  void: { fillColor: 0x0b1020, lineColor: 0x334155 },
  wall: { fillColor: 0x1f2937, lineColor: 0x94a3b8 },
  fence: { fillColor: 0x8d6e63, lineColor: 0xd7ccc8 },
};

const MAP_PORT_HIGHLIGHT = { source: 0xfacc15, legal: 0x22c55e, illegal: 0xef4444 };

const MAP_OBJECT_FAMILY_COLORS = {
  actor: 0x22c55e,
  item: 0xf59e0b,
  obstacle: 0x6b7280,
  trap: 0xa855f7,
  hazard: 0xf97316,
};
const MAP_OBJECT_FAMILY_FALLBACK = 0x94a3b8;

const MAP_OVERLAP_HEX_STYLE = {
  fillColor: 0xdc2626,
  fillAlpha: 0.95,
  lineColor: 0xfecaca,
  lineAlpha: 1,
  lineWidth: 2,
  showCoordinates: false,
};

const MAP_PLACEMENT_TINTS = [
  0x60a5fa, 0x34d399, 0xfbbf24, 0xf472b6, 0xa78bfa, 0xfb923c, 0x2dd4bf, 0xe879f9,
];

function _placementTint(placement, index) {
  const explicit = Number(placement?.tint);
  if (Number.isInteger(explicit) && explicit >= 0 && explicit <= 0xffffff) {
    return explicit;
  }
  return MAP_PLACEMENT_TINTS[index % MAP_PLACEMENT_TINTS.length];
}

function _blendColor(base, tint, weight) {
  const mix = (shift) => {
    const a = (base >> shift) & 0xff;
    const b = (tint >> shift) & 0xff;
    return Math.round(a * (1 - weight) + b * weight) & 0xff;
  };
  return (mix(16) << 16) | (mix(8) << 8) | mix(0);
}

function _getRoomHexes(room = null) {
  return Array.isArray(room?.hexes)
    ? room.hexes.filter((hex) => Number.isFinite(Number(hex?.q)) && Number.isFinite(Number(hex?.r)))
    : [];
}

const AXIAL_NEIGHBOR_OFFSETS = [
  [1, 0],
  [1, -1],
  [0, -1],
  [-1, 0],
  [-1, 1],
  [0, 1],
];

function _indexRoomHexes(roomHexes) {
  return new Map(roomHexes.map((hex) => [`${Number(hex.q)}:${Number(hex.r)}`, hex]));
}

function _deriveStairSlopeNeighbors(roomHex, roomHexByAxial) {
  const q = Number(roomHex?.q);
  const r = Number(roomHex?.r);
  const elevation = Number(roomHex?.elevation_ft);
  if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r) || !Number.isFinite(elevation)) {
    return null;
  }

  let higher = null;
  let lower = null;
  let higherDifference = Infinity;
  let lowerDifference = Infinity;
  let higherTie = false;
  let lowerTie = false;

  AXIAL_NEIGHBOR_OFFSETS.forEach(([dq, dr]) => {
    const neighbor = roomHexByAxial.get(`${q + dq}:${r + dr}`);
    const neighborElevation = Number(neighbor?.elevation_ft);
    if (!neighbor || !Number.isFinite(neighborElevation)) {
      return;
    }

    const difference = neighborElevation - elevation;
    if (difference > 0 && difference < higherDifference) {
      higher = neighbor;
      higherDifference = difference;
      higherTie = false;
    } else if (difference > 0 && difference === higherDifference) {
      higherTie = true;
    } else if (difference < 0 && -difference < lowerDifference) {
      lower = neighbor;
      lowerDifference = -difference;
      lowerTie = false;
    } else if (difference < 0 && -difference === lowerDifference) {
      lowerTie = true;
    }
  });

  return higher && lower && !higherTie && !lowerTie ? { higher, lower } : null;
}

function _resolveRoomHexStyle(roomHex = {}) {
  const objects = Array.isArray(roomHex?.objects) ? roomHex.objects : [];
  const objectCategories = objects
    .map((object) => String(object?.category || object?.type || object?.object_type || '').toLowerCase())
    .filter(Boolean);
  const terrain = String(roomHex?.terrain_type || '').toLowerCase();
  const terrainKey = ['stairs_up', 'stairs_down'].includes(terrain)
    ? 'stairs'
    : terrain === 'water' ? 'water_shallow' : terrain;
  const lighting = String(roomHex?.lighting || '').toLowerCase();
  // Movable blockers (barrels, tables) are furniture, not walls.
  const blocked = objects.some((object) => object?.movable !== true && (object?.blocks_movement === true || object?.passable === false));
  const isWall = terrain === 'wall' || blocked || objectCategories.some((category) => ['wall', 'barrier', 'barricade', 'collapsed'].some((token) => category.includes(token)));
  const isDoor = objectCategories.some((category) => category.includes('door'));
  const isHazard = terrain.includes('lava') || terrain.includes('hazard') || objectCategories.some((category) => ['trap', 'hazard'].some((token) => category.includes(token)));

  let style = {
    ...DEFAULT_HEX_STYLE,
    ...(TERRAIN_HEX_STYLES[terrainKey] || {}),
  };

  if (roomHex?.building_footprint === true) {
    style = {
      fillColor: 0x785b4b,
      fillAlpha: 0.96,
      lineColor: 0x3f3029,
      lineAlpha: 1,
      lineWidth: 1,
      showCoordinates: false,
    };
  } else if (isWall) {
    style = {
      fillColor: 0x1f2937,
      fillAlpha: 0.95,
      lineColor: 0x94a3b8,
      lineAlpha: 1,
      lineWidth: 2,
      showCoordinates: false,
    };
  } else if (isDoor) {
    style = {
      fillColor: 0x3f3f46,
      fillAlpha: 0.95,
      lineColor: 0xfbbf24,
      lineAlpha: 1,
      lineWidth: 2,
      showCoordinates: false,
    };
  } else if (isHazard) {
    style = {
      fillColor: 0x7f1d1d,
      fillAlpha: 0.88,
      lineColor: 0xf97316,
      lineAlpha: 1,
      lineWidth: 1.5,
      showCoordinates: false,
    };
  } else if (lighting === 'dark') {
    style = {
      ...style,
      fillColor: _blendColor(style.fillColor, 0x0f172a, 0.55),
      fillAlpha: 0.9,
      lineColor: 0x475569,
      lineAlpha: 1,
      lineWidth: 1,
      showCoordinates: false,
    };
  } else if (lighting === 'dim') {
    style = {
      ...style,
      fillColor: _blendColor(style.fillColor, 0x1e293b, 0.3),
      fillAlpha: 0.92,
      lineColor: 0x64748b,
      lineAlpha: 1,
      lineWidth: 1,
      showCoordinates: false,
    };
  } else if (objects.length > 0) {
    style = {
      ...style,
      fillColor: 0x334155,
      fillAlpha: 0.92,
      lineColor: 0x64748b,
      lineAlpha: 1,
      lineWidth: 1,
      showCoordinates: false,
    };
  }

  const isDiscovered = roomHex?.is_discovered !== false;
  const isVisible = roomHex?.is_visible !== false;

  if (!isDiscovered) {
    return {
      fillColor: 0x0b1020,
      fillAlpha: 0.82,
      lineColor: 0x64748b,
      lineAlpha: 0.85,
      lineWidth: Math.max(0.5, style.lineWidth ?? 1),
      showCoordinates: false,
    };
  }

  if (!isVisible) {
    return {
      ...style,
      fillAlpha: Math.min(style.fillAlpha ?? 1, 0.55),
      lineAlpha: Math.min(style.lineAlpha ?? 1, 0.55),
      lineColor: 0x334155,
    };
  }

  return style;
}

function _resolveHexStyleForCanvas(style = DEFAULT_HEX_STYLE, config = {}) {
  return {
    ...style,
    lineWidth: config.showGrid === false ? 0 : style.lineWidth,
    lineAlpha: config.showGrid === false ? 0 : style.lineAlpha,
    showCoordinates: Boolean(config.showCoordinates),
  };
}
