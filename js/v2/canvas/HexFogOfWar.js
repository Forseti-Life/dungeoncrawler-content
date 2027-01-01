/**
 * @file canvas/HexFogOfWar.js
 *
 * Renders vision radius and fog-of-war overlay on the hex grid.
 *
 * The fog overlay is a PIXI.Graphics in the fxContainer that darkens
 * any hex outside the selected entity's visible set.
 *
 * Visibility algorithm:
 *   1. Enumerate all already-rendered hex tiles in hexContainer
 *   2. If the tile has line-of-sight from the actor origin → visible
 *   3. Actor's own hex is always visible
 *
 * Line-of-sight: delegated to the shell's single LOS rule (only hexes whose
 * projected objects carry blocks_sight=true — walls — block vision).
 *
 * Sensory overlays use the server-provided hearing and scent range profiles
 * and apply the same line-of-sight rule before drawing a subtle tint.
 *
 * Fog is always drawn from the launch player character (the viewer), not
 * the selected entity.
 *
 * Subscribes to bus events:
 *   entity:moved          — recalculate when the viewer moves
 *   canvas:grid-rendered  — recalculate after the hex grid is rebuilt
 *   room:changed          — recalculate for the new room
 *   room:entities-changed — recalculate when entities are (re)loaded
 *
 * Fires no bus events (rendering only).
 */

/* global PIXI */

/** Cube-coordinate distance */
function hexDistance(q1, r1, q2, r2) {
  return Math.max(Math.abs(q1 - q2), Math.abs(r1 - r2), Math.abs((q1 + r1) - (q2 + r2)));
}

const MAX_CLIENT_SIGHT_HEXES = 20;

export class HexFogOfWar {
  /**
   * @param {import('./HexCanvas').HexCanvas} hexCanvas
   * @param {import('../GameEventBus').GameEventBus} bus
   * @param {(fromQ:number, fromR:number, toQ:number, toR:number) => boolean} hasLineOfSight
   */
  constructor(
    hexCanvas,
    bus,
    hasLineOfSight,
    resolveViewer,
    resolveSightKeys = null,
    resolveSensoryArea = null,
    resolveRenderedActorPosition = null,
  ) {
    if (typeof hasLineOfSight !== 'function' || typeof resolveViewer !== 'function') {
      throw new TypeError('HexFogOfWar requires the shell hasLineOfSight rule and viewer resolver.');
    }
    this.hexCanvas = hexCanvas;
    this.bus = bus;
    this._hasLineOfSight = hasLineOfSight;
    this._resolveViewer = resolveViewer;
    this._resolveSightKeys = typeof resolveSightKeys === 'function'
      ? resolveSightKeys
      : null;
    this._resolveSensoryArea = typeof resolveSensoryArea === 'function'
      ? resolveSensoryArea
      : this._resolveSightKeys;
    this._resolveRenderedActorPosition = typeof resolveRenderedActorPosition === 'function'
      ? resolveRenderedActorPosition
      : null;
    /** @type {PIXI.Graphics|null} Active fog overlay */
    this._fogOverlay = null;
    /** @type {PIXI.Graphics|null} Active hearing/scent overlay */
    this._sensoryOverlay = null;
    /** @type {PIXI.Graphics|null} Active unexplored overlay */
    this._unexploredOverlay = null;
    this._discoveredH3ByViewer = new Map();
    this._lastActorCellKey = '';
    this._movementActive = false;
    this._unsubs = [];
    this._enabled = true;
    this._refreshAnimationFrame = null;
    this._refreshTimeout = null;
    this._refreshGeneration = 0;
    this._calculating = false;
    this._activeDiscovered = null;
    this._lineOfSightCache = new Map();
    this._deferredRefreshViewer = null;
    this._deferredRefreshTimer = null;
    this._pendingViewedLevelRefresh = false;
  }

  init() {
    const refresh = (coverUnexplored = false) => {
      this._lineOfSightCache?.clear();
      if (this._movementActive) return;
      if (coverUnexplored) this._showInitialUnexploredCover();
      this._scheduleRefresh(this._resolveViewer());
    };
    this._unsubs.push(
      this.bus.on('entity:moved', ({ entity } = {}) => {
        if (this._movementActive) return;
        const viewer = this._resolveViewer();
        if (viewer && entity?.id === viewer.id) {
          this._scheduleRefresh(viewer);
        }
      }),
      this.bus.on('canvas:grid-rendered', () => refresh(true)),
      this.bus.on('canvas:viewed-level-changed', () => {
        this._lineOfSightCache?.clear();
        if (this._movementActive) {
          this._pendingViewedLevelRefresh = true;
        }
        this._showInitialUnexploredCover();
        this._scheduleRefresh(this._resolveViewer());
      }),
      this.bus.on('canvas:movement-active', ({ entity, active, deferRefresh = false } = {}) => {
        const viewer = this._resolveViewer();
        if (!viewer || entity?.id !== viewer.id) return;
        this._movementActive = Boolean(active);
        if (!this._movementActive) {
          this._lastActorCellKey = '';
          if (this._pendingViewedLevelRefresh) {
            this._pendingViewedLevelRefresh = false;
            this._showInitialUnexploredCover();
            this._scheduleRefresh(viewer);
          } else if (deferRefresh) {
            this._deferredRefreshViewer = viewer;
            if (this._deferredRefreshTimer !== null) clearTimeout(this._deferredRefreshTimer);
            this._deferredRefreshTimer = setTimeout(() => {
              this._deferredRefreshTimer = null;
              const deferredViewer = this._deferredRefreshViewer;
              this._deferredRefreshViewer = null;
              this._pendingViewedLevelRefresh = false;
              if (deferredViewer) this._scheduleRefresh(deferredViewer);
            }, 2000);
          } else {
            this._scheduleRefresh(viewer);
          }
        }
      }),
      this.bus.on('canvas:fog-toggled', ({ enabled } = {}) => {
        this._enabled = Boolean(enabled);
        if (!this._enabled) {
          this._cancelScheduledRefresh();
          this._clearFog();
          return;
        }
        if (this._movementActive) return;
        refresh();
      })
    );
    this._showInitialUnexploredCover();
    refresh();
  }

  destroy() {
    if (this._deferredRefreshTimer !== null) {
      clearTimeout(this._deferredRefreshTimer);
      this._deferredRefreshTimer = null;
    }
    this._deferredRefreshViewer = null;
    this._pendingViewedLevelRefresh = false;
    this._cancelScheduledRefresh();
    this._clearFog();
    this._unsubs.forEach((fn) => fn());
    this._unsubs = [];
  }

  // ---------------------------------------------------------------------------
  // Private
  // ---------------------------------------------------------------------------

  /**
   * Paint the LOS status before beginning the synchronous PIXI overlay work.
   * Repeated triggers replace the pending calculation so movement never builds
   * a queue of stale visibility renders.
   */
  _scheduleRefresh(entity, positionOverride = null) {
    this._deferredRefreshViewer = null;
    if (this._deferredRefreshTimer !== null) {
      clearTimeout(this._deferredRefreshTimer);
      this._deferredRefreshTimer = null;
    }
    this._cancelScheduledRefresh(false);
    this._setCalculating(true);
    const generation = this._refreshGeneration;
    const run = () => {
      if (generation !== this._refreshGeneration) return;
      this._refreshTimeout = null;
      void this._refresh(entity, positionOverride, generation);
    };
    this._refreshTimeout = setTimeout(run, 0);
  }

  _cancelScheduledRefresh(clearStatus = true) {
    this._refreshGeneration += 1;
    if (this._refreshAnimationFrame !== null) {
      const cancelFrame = globalThis.cancelAnimationFrame
        || globalThis.window?.cancelAnimationFrame
        || null;
      if (typeof cancelFrame === 'function') {
        cancelFrame(this._refreshAnimationFrame);
      }
      this._refreshAnimationFrame = null;
    }
    if (this._refreshTimeout !== null) {
      clearTimeout(this._refreshTimeout);
      this._refreshTimeout = null;
    }
    if (clearStatus) this._setCalculating(false);
  }

  _setCalculating(calculating) {
    const next = Boolean(calculating);
    if (this._calculating === next) return;
    this._calculating = next;
    this.bus?.emit?.('canvas:los-calculating', { active: next });
  }

  /**
   * Recompute visible set for the given actor and render fog overlay.
   * If no viewer is loaded yet, fog is cleared.
   * @param {object|null} entity - ECS Entity
   * @private
   */
  async _refresh(entity, positionOverride = null, refreshGeneration = this._refreshGeneration) {
    this._setCalculating(true);
    const refreshStartedAt = globalThis.performance?.now?.() ?? Date.now();
    try {
      const fxContainer = this.hexCanvas?.fxContainer;
      const hexContainer = this.hexCanvas?.hexContainer;
      if (!fxContainer || !hexContainer || !window.PIXI) return;
      if (!this._enabled) {
        this._clearFog();
        return;
      }

      // No launch character loaded yet: nothing to see from.
      if (!entity) {
        this._hideFog();
        return;
      }

      const componentPosition = entity.getComponent?.('PositionComponent');
      const actorPos = this._resolveActorPosition(entity, positionOverride);
      if (!actorPos) {
        if (componentPosition) {
          const discovered = this._resolveDiscoveredHexes(entity, new Set(), hexContainer);
          this._activeDiscovered = discovered;
          const fogOverlay = this._buildFogOverlay(hexContainer, new Set());
          const unexploredOverlay = this._buildUnexploredOverlay(hexContainer, discovered);
          this._hideOverlay(this._sensoryOverlay);
          this._attachOverlay('_fogOverlay', fogOverlay, fxContainer);
          this._attachOverlay('_unexploredOverlay', unexploredOverlay, fxContainer);
          this._orderFogOverlays(fxContainer);
          console.info('[HexFogOfWar] H14 visibility refreshed', {
            actorLevelOnView: false,
            renderedHexes: hexContainer.children.filter((hex) => hex?.hexData).length,
            visibleHexes: 0,
            hearingHexes: 0,
            scentHexes: 0,
            fullDistrictScope: this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true,
          });
        } else {
          this._hideFog();
        }
        return;
      }

      if (actorPos.actorLevelOnView === false) {
        const discovered = this._resolveDiscoveredHexes(entity, new Set(), hexContainer);
        const actorOnlyVisible = new Set([`${actorPos.q}_${actorPos.r}`]);
        this._activeDiscovered = discovered;
        const fogOverlay = this._buildFogOverlay(hexContainer, actorOnlyVisible);
        const unexploredOverlay = this._buildUnexploredOverlay(
          hexContainer,
          discovered,
          actorOnlyVisible,
        );
        this._hideOverlay(this._sensoryOverlay);
        this._attachOverlay('_fogOverlay', fogOverlay, fxContainer);
        this._attachOverlay('_unexploredOverlay', unexploredOverlay, fxContainer);
        this._orderFogOverlays(fxContainer);
        return;
      }

      const fullDistrictScope = this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true;
      const visibleSet = fullDistrictScope
        ? await this._computeVisibleSetAsync(entity, actorPos, hexContainer, refreshGeneration)
        : this._computeVisibleSet(entity, actorPos, hexContainer);
      if (!visibleSet || refreshGeneration !== this._refreshGeneration) {
        return;
      }
      const discovered = this._resolveDiscoveredHexes(entity, visibleSet, hexContainer);
      this._activeDiscovered = discovered;
      const fogOverlay = this._buildFogOverlay(hexContainer, visibleSet);
      const sensorySets = this._computeSensorySets(entity, actorPos, hexContainer);
      const sensoryOverlay = this._buildSensoryOverlay(hexContainer, sensorySets);
      const unexploredOverlay = this._buildUnexploredOverlay(hexContainer, discovered, visibleSet);
      console.info('[HexFogOfWar] H14 visibility refreshed', {
        actorQ: actorPos.q,
        actorR: actorPos.r,
        renderedHexes: hexContainer.children.length,
        visibleHexes: visibleSet.size,
        hearingHexes: sensorySets.hearing.size,
        scentHexes: sensorySets.scent.size,
        unexploredHexes: unexploredOverlay?._hexGraphics?.size || 0,
        fullDistrictScope: this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true,
      });

      this._attachOverlay('_fogOverlay', fogOverlay, fxContainer);
      this._attachOverlay('_sensoryOverlay', sensoryOverlay, fxContainer);
      this._attachOverlay('_unexploredOverlay', unexploredOverlay, fxContainer);
      this._orderFogOverlays(fxContainer);
      const totalMs = (globalThis.performance?.now?.() ?? Date.now()) - refreshStartedAt;
      const metrics = {
        rendered_hexes: hexContainer.children.length,
        visible_hexes: visibleSet.size,
        total_ms: Number(totalMs.toFixed(2)),
      };
      const perf = globalThis.dcPerf || (globalThis.dcPerf = {});
      perf.los = metrics;
      this.bus?.emit?.('map:performance', { subsystem: 'los', ...metrics });
      console.info('[HexFogOfWar] LOS performance', metrics);
    } finally {
      if (refreshGeneration === this._refreshGeneration) {
        this._setCalculating(false);
      }
    }
  }

  _resolveActorPosition(entity, positionOverride = null) {
    if (positionOverride) {
      return this._assertPosition(positionOverride);
    }
    const fallback = entity?.getComponent?.('PositionComponent') || null;
    const resolved = this._resolveRenderedActorPosition
      ? this._resolveRenderedActorPosition(entity, fallback)
      : fallback;
    return resolved ? this._assertPosition(resolved) : null;
  }

  _assertPosition(position) {
    const q = Number(position?.q);
    const r = Number(position?.r);
    if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r)) {
      throw new TypeError('[HexFogOfWar] viewer position requires safe integer q/r coordinates.');
    }
    const resolved = { q, r };
    if (position?.actorLevelOnView === false) {
      resolved.actorLevelOnView = false;
    }
    return resolved;
  }

  /**
   * Remove the current fog overlay PIXI.Graphics.
   * @private
   */
  _clearFog() {
    this._destroyOverlay(this._fogOverlay);
    this._destroyOverlay(this._sensoryOverlay);
    this._destroyOverlay(this._unexploredOverlay);
    this._fogOverlay = null;
    this._sensoryOverlay = null;
    this._unexploredOverlay = null;
  }

  _hideFog() {
    this._hideOverlay(this._fogOverlay);
    this._hideOverlay(this._sensoryOverlay);
    this._hideOverlay(this._unexploredOverlay);
  }

  _hideOverlay(overlay) {
    if (!overlay) return;
    this._clearOverlayChildren(overlay);
    overlay._gridToken = null;
    overlay._visibleKeys = new Set();
    overlay._state = new Map();
  }

  _attachOverlay(field, overlay, fxContainer = this.hexCanvas?.fxContainer) {
    if (!overlay || !fxContainer) return overlay;
    const current = this[field];
    if (current && current !== overlay) {
      this._destroyOverlay(current);
    }
    this[field] = overlay;
    if (overlay.parent !== fxContainer) {
      overlay.parent?.removeChild?.(overlay);
      fxContainer.addChild(overlay);
    }
    return overlay;
  }

  _orderFogOverlays(fxContainer = this.hexCanvas?.fxContainer) {
    if (!fxContainer?.children
      || typeof fxContainer.setChildIndex !== 'function'
      || typeof fxContainer.getChildIndex !== 'function') {
      return;
    }
    [
      this._fogOverlay,
      this._sensoryOverlay,
      this._unexploredOverlay,
    ].forEach((overlay) => {
      if (overlay?.parent === fxContainer) {
        fxContainer.setChildIndex(overlay, fxContainer.children.length - 1);
      }
    });
  }

  _showInitialUnexploredCover() {
    const fxContainer = this.hexCanvas?.fxContainer;
    const hexContainer = this.hexCanvas?.hexContainer;
    if (!this._enabled || !fxContainer || !hexContainer || !window.PIXI) return;
    const overlay = this._ensureOverlay('_unexploredOverlay');
    this._clearOverlayChildren(overlay);
    overlay._state = new Map();
    overlay._visibleKeys = new Set();
    for (const child of hexContainer.children) {
      if (!child?.hexData) continue;
      this._setOverlayHex(
        overlay,
        `${child.hexData.q}_${child.hexData.r}`,
        0x000000,
        1,
      );
    }
    overlay._gridToken = null;
    this._attachOverlay('_unexploredOverlay', overlay, fxContainer);
    this._orderFogOverlays(fxContainer);
  }

  _overlayGridToken(hexContainer) {
    const serial = Number(this.hexCanvas?._sourceMapSerial);
    return Number.isSafeInteger(serial) && serial >= 0
      ? `serial:${serial}`
      : hexContainer?.children || null;
  }

  _ensureOverlay(field) {
    const current = this[field];
    if (current) return current;
    const overlay = new PIXI.Container();
    overlay.eventMode = 'none';
    overlay.interactive = false;
    overlay._hexGraphics = new Map();
    overlay._gridToken = null;
    overlay._visibleKeys = new Set();
    overlay._state = new Map();
    return overlay;
  }

  _clearOverlayChildren(overlay) {
    if (!(overlay?._hexGraphics instanceof Map)) return;
    for (const child of overlay._hexGraphics.values()) {
      child.parent?.removeChild?.(child);
      child.destroy?.();
    }
    overlay._hexGraphics.clear();
  }

  _overlayKeyCoordinates(key) {
    const match = /^(-?\d+)_(-?\d+)$/.exec(String(key));
    return match ? { q: Number(match[1]), r: Number(match[2]) } : null;
  }

  _setOverlayHex(overlay, key, color, alpha) {
    const coordinates = this._overlayKeyCoordinates(key);
    if (!coordinates) {
      throw new TypeError(`[HexFogOfWar] invalid overlay coordinate key: ${key}`);
    }
    const signature = `${color}:${alpha}`;
    const existing = overlay._hexGraphics.get(key);
    if (existing && overlay._state.get(key) === signature) return;
    if (existing) {
      existing.parent?.removeChild?.(existing);
      existing.destroy?.();
      overlay._hexGraphics.delete(key);
    }
    const child = new PIXI.Graphics();
    child.interactive = false;
    child.eventMode = 'none';
    this._fillHex(child, coordinates.q, coordinates.r, color, alpha);
    overlay.addChild(child);
    overlay._hexGraphics.set(key, child);
    overlay._state.set(key, signature);
  }

  _removeOverlayHex(overlay, key) {
    const child = overlay?._hexGraphics?.get(key);
    if (child) {
      child.parent?.removeChild?.(child);
      child.destroy?.();
    }
    overlay?._hexGraphics?.delete(key);
    overlay?._state?.delete(key);
  }

  isExploredAtHex(q, r) {
    if (!(this._activeDiscovered instanceof Set)) return false;
    const hex = this._findRenderedHex(q, r);
    return Boolean(hex && this._activeDiscovered.has(this._explorationKey(hex)));
  }

  _destroyOverlay(overlay) {
    if (!overlay) return;
    if (!overlay.destroyed) {
      overlay.parent?.removeChild(overlay);
      overlay.destroy({ children: true });
    }
  }

  /**
   * Build a PIXI.Graphics that darkens all non-visible hexes.
   * @param {PIXI.Container} hexContainer
   * @param {Set<string>} visibleSet - Set of "q_r" keys
   * @returns {PIXI.Graphics}
   * @private
   */
  _buildFogOverlay(hexContainer, visibleSet) {
    const overlay = this._ensureOverlay('_fogOverlay');
    const gridToken = this._overlayGridToken(hexContainer);
    const nextVisible = visibleSet instanceof Set ? visibleSet : new Set();
    if (overlay._gridToken !== gridToken) {
      this._clearOverlayChildren(overlay);
      overlay._state.clear();
      for (const hex of hexContainer.children) {
        const data = hex?.hexData;
        if (!data) continue;
        const key = `${data.q}_${data.r}`;
        if (!nextVisible.has(key)) {
          this._setOverlayHex(overlay, key, 0x020617, 0.72);
        }
      }
    } else {
      const previousVisible = overlay._visibleKeys instanceof Set
        ? overlay._visibleKeys
        : new Set();
      for (const key of previousVisible) {
        if (!nextVisible.has(key)) {
          this._setOverlayHex(overlay, key, 0x020617, 0.72);
        }
      }
      for (const key of nextVisible) {
        if (!previousVisible.has(key)) {
          this._removeOverlayHex(overlay, key);
        }
      }
    }
    overlay._gridToken = gridToken;
    overlay._visibleKeys = new Set(nextVisible);
    return overlay;
  }

  _buildSensoryOverlay(hexContainer, sets) {
    const overlay = this._ensureOverlay('_sensoryOverlay');
    const colors = {
      hearing: 0xfde68a,
      scent: 0x93c5fd,
      overlap: 0x93c5fd,
    };
    const alphas = {
      hearing: 0.055,
      scent: 0.055,
      overlap: 0.075,
    };
    const nextState = new Map();
    const candidates = new Set([
      ...(sets?.hearing || []),
      ...(sets?.scent || []),
      ...(sets?.overlap || []),
    ]);
    for (const key of candidates) {
      const kind = sets.overlap.has(key)
        ? 'overlap'
        : (sets.hearing.has(key) ? 'hearing' : (sets.scent.has(key) ? 'scent' : null));
      if (kind) nextState.set(key, `${colors[kind]}:${alphas[kind]}`);
    }
    const gridToken = this._overlayGridToken(hexContainer);
    if (overlay._gridToken !== gridToken) {
      this._clearOverlayChildren(overlay);
      overlay._state = new Map();
    }
    const keys = new Set([...overlay._state.keys(), ...nextState.keys()]);
    for (const key of keys) {
      const signature = nextState.get(key);
      if (!signature) {
        this._removeOverlayHex(overlay, key);
        continue;
      }
      const [color, alpha] = signature.split(':').map(Number);
      this._setOverlayHex(overlay, key, color, alpha);
    }
    overlay._gridToken = gridToken;
    return overlay;
  }

  _buildUnexploredOverlay(hexContainer, discovered, currentlyVisible = new Set()) {
    const overlay = this._ensureOverlay('_unexploredOverlay');
    const nextVisible = currentlyVisible instanceof Set ? currentlyVisible : new Set();
    const gridToken = this._overlayGridToken(hexContainer);
    if (overlay._gridToken !== gridToken) {
      this._clearOverlayChildren(overlay);
      overlay._state = new Map();
      for (const child of hexContainer.children) {
        if (!child?.hexData
          || discovered.has(this._explorationKey(child))) {
          continue;
        }
        const key = `${child.hexData.q}_${child.hexData.r}`;
        if (!nextVisible.has(key)) {
          this._setOverlayHex(overlay, key, 0x000000, 1);
        }
      }
    } else {
      for (const key of nextVisible) {
        this._removeOverlayHex(overlay, key);
      }
      const previousVisible = overlay._visibleKeys instanceof Set
        ? overlay._visibleKeys
        : new Set();
      const byPosition = this.hexCanvas?._renderedHexByPosition;
      for (const key of previousVisible) {
        if (nextVisible.has(key) || overlay._hexGraphics.has(key)) continue;
        const coordinates = this._overlayKeyCoordinates(key);
        const hex = coordinates
          ? (byPosition?.get(`${coordinates.q}:${coordinates.r}`)
            || this.hexCanvas?.findHexByCoords?.(coordinates.q, coordinates.r))
          : null;
        if (hex && !discovered.has(this._explorationKey(hex))) {
          this._setOverlayHex(overlay, key, 0x000000, 1);
        }
      }
    }
    overlay._gridToken = gridToken;
    overlay._visibleKeys = new Set(nextVisible);
    return overlay;
  }

  _explorationKey(hex) {
    const roomHex = hex?.roomHexData || {};
    const data = hex?.hexData || {};
    const scope = this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope || {};
    const levelId = Number(
      roomHex.level_id
      ?? scope.viewed_level_id
      ?? scope.level_id
      ?? 0
    );
    const h3 = String(
      roomHex.h3_index_res14
      || roomHex.h3_index
      || roomHex.hex_id
      || data.h3_index_res14
      || data.h3_index
      || data.hex_id
      || ''
    ).trim().toLowerCase();
    if (h3) return `${levelId}:${h3}`;
    const roomId = String(roomHex.room_id || '').trim();
    return `${levelId}:${roomId}:${Number(data.q)}:${Number(data.r)}`;
  }

  _resolveDiscoveredHexes(entity, visibleSet, hexContainer) {
    const viewerId = String(entity?.instanceId || entity?.dcEntityRef || entity?.id || '').trim();
    if (!viewerId) return new Set();
    const scope = this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope || {};
    const levelId = Number(
      scope.viewed_level_id
      ?? scope.level_id
      ?? hexContainer?.children?.[0]?.roomHexData?.level_id
      ?? 0
    );
    const cacheKey = `${viewerId}:level:${levelId}`;
    let discovered = this._discoveredH3ByViewer.get(cacheKey);
    if (!discovered) {
      discovered = new Set();
      const storage = typeof window !== 'undefined' ? window.localStorage : null;
      const storageKey = `dc:explored-h14:${viewerId}:level:${levelId}`;
      if (storage) {
        const raw = storage.getItem(storageKey);
        const stored = raw ? JSON.parse(raw) : [];
        if (Array.isArray(stored)) {
          stored.forEach((key) => {
            const normalized = String(key);
            discovered.add(
              normalized.startsWith(`${levelId}:`)
                ? normalized
                : `${levelId}:${normalized}`,
            );
          });
        }
      }
      discovered.storageKey = storageKey;
      this._discoveredH3ByViewer.set(cacheKey, discovered);
    }
    const before = discovered.size;
    for (const positionKey of visibleSet) {
      const coordinates = this._overlayKeyCoordinates(positionKey);
      if (!coordinates) continue;
      const child = this._findRenderedHex(coordinates.q, coordinates.r, hexContainer);
      if (child?.hexData) discovered.add(this._explorationKey(child));
    }
    if (discovered.size !== before && discovered.storageKey && typeof window !== 'undefined' && window.localStorage) {
      const storedKeys = [...discovered]
        .map((key) => String(key).startsWith(`${levelId}:`)
          ? String(key).slice(String(levelId).length + 1)
          : String(key));
      window.localStorage.setItem(discovered.storageKey, JSON.stringify(storedKeys));
    }
    return discovered;
  }

  _fillHex(graphics, q, r, color, alpha) {
    const hexCanvas = this.hexCanvas;
    const hexSize = hexCanvas.config.hexSize;
    const pos = hexCanvas.hexVisualPosition(q, r, hexSize);
    graphics.beginFill(color, alpha);
    graphics.lineStyle(0, 0x000000, 0);
    for (let index = 0; index < 6; index += 1) {
      const angle = (Math.PI / 3) * index;
      const x = pos.x + hexSize * Math.cos(angle);
      const y = pos.y + hexSize * Math.sin(angle);
      index === 0 ? graphics.moveTo(x, y) : graphics.lineTo(x, y);
    }
    graphics.closePath();
    graphics.endFill();
  }

  _computeSensorySets(entity, actorPos, hexContainer) {
    const area = this._resolveSensoryArea
      ? this._resolveSensoryArea(entity)
      : null;
    if (area && !this._areaAppliesToViewedLevel(area)) {
      return { hearing: new Set(), scent: new Set(), overlap: new Set() };
    }
    const hearing = this._computeSenseSet(
      area,
      'hearing',
      'hearing_hex_keys',
      actorPos,
      hexContainer,
    );
    const scent = this._computeSenseSet(
      area,
      'scent',
      'scent_hex_keys',
      actorPos,
      hexContainer,
    );
    const overlap = new Set([...hearing].filter((key) => scent.has(key)));
    return { hearing, scent, overlap };
  }

  _computeSenseSet(area, sense, keyField, actorPos, hexContainer) {
    const result = new Set();
    const rangeFeet = Number(area?.sensory_config?.[sense]?.range_ft);
    const rangeHexes = Number.isFinite(rangeFeet)
      ? Math.max(0, Math.floor(rangeFeet / 5))
      : null;
    const h3Keys = new Set((Array.isArray(area?.[keyField]) ? area[keyField] : [])
      .map((key) => String(key).trim().toLowerCase())
      .filter(Boolean));
    const legacyKeys = new Set((Array.isArray(area?.[keyField]) ? area[keyField] : [])
      .map((key) => {
        const match = /^(-?\d+):(-?\d+)$/.exec(String(key).trim());
        return match ? `${match[1]}_${match[2]}` : '';
      })
      .filter(Boolean));

    const candidates = rangeHexes === null
      ? hexContainer.children
      : this._renderedHexesInRange(actorPos.q, actorPos.r, rangeHexes, hexContainer);
    for (const child of candidates) {
      const data = child?.hexData;
      if (!data) continue;
      const key = `${data.q}_${data.r}`;
      const h3 = String(data.h3_index_res14 || data.h3_index || data.hex_id || '')
        .trim()
        .toLowerCase();
      const inRange = rangeHexes !== null
        ? hexDistance(actorPos.q, actorPos.r, data.q, data.r) <= rangeHexes
        : (h3Keys.has(h3) || legacyKeys.has(key));
      if (inRange
        && this._hasCachedLineOfSight(actorPos.q, actorPos.r, data.q, data.r)) {
        result.add(key);
      }
    }
    return result;
  }

  /**
   * Compute the visible hex set for an entity using range + LOS.
   * @param {object} entity - ECS Entity
   * @param {object} actorPos - PositionComponent
   * @param {PIXI.Container} hexContainer
   * @returns {Set<string>} Set of "q_r" visible hex keys
   * @private
   */
  _computeVisibleSet(entity, actorPos, hexContainer) {
    const visible = new Set();
    this._renderedHexesInRange(
      actorPos.q,
      actorPos.r,
      MAX_CLIENT_SIGHT_HEXES,
      hexContainer,
    ).forEach((hex) => {
      const data = hex?.hexData;
      if (!data) return;
      if (this._hasCachedLineOfSight(actorPos.q, actorPos.r, data.q, data.r)) {
        visible.add(`${data.q}_${data.r}`);
      }
    });

    // Actor's own hex is always visible
    visible.add(`${actorPos.q}_${actorPos.r}`);
    return visible;
  }

  async _computeVisibleSetAsync(entity, actorPos, hexContainer, refreshGeneration = this._refreshGeneration) {
    const visible = new Set();
    const children = this._renderedHexesInRange(
      actorPos.q,
      actorPos.r,
      MAX_CLIENT_SIGHT_HEXES,
      hexContainer,
    );
    const batchSize = 128;
    for (let offset = 0; offset < children.length; offset += batchSize) {
      if (refreshGeneration !== this._refreshGeneration) return null;
      const end = Math.min(children.length, offset + batchSize);
      for (let index = offset; index < end; index += 1) {
        const data = children[index]?.hexData;
        if (!data) continue;
        if (this._hasCachedLineOfSight(actorPos.q, actorPos.r, data.q, data.r)) {
          visible.add(`${data.q}_${data.r}`);
        }
      }
      if (end < children.length) {
        await new Promise((resolve) => setTimeout(resolve, 0));
      }
    }
    visible.add(`${actorPos.q}_${actorPos.r}`);
    return visible;
  }

  _renderedHexesInRange(q, r, radius, hexContainer) {
    if (typeof this.hexCanvas?.getRenderedHexesInRange === 'function') {
      return this.hexCanvas.getRenderedHexesInRange(q, r, radius);
    }
    const children = Array.isArray(hexContainer?.children) ? hexContainer.children : [];
    return children.filter((hex) => (
      hex?.hexData
      && hexDistance(q, r, Number(hex.hexData.q), Number(hex.hexData.r)) <= radius
    ));
  }

  _findRenderedHex(q, r, hexContainer = this.hexCanvas?.hexContainer) {
    if (typeof this.hexCanvas?.findHexByCoords === 'function') {
      return this.hexCanvas.findHexByCoords(Number(q), Number(r));
    }
    return hexContainer?.children?.find((child) => (
      child?.hexData
      && Number(child.hexData.q) === Number(q)
      && Number(child.hexData.r) === Number(r)
    )) || null;
  }

  _areaAppliesToViewedLevel(area) {
    const scope = this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope || null;
    if (!scope) return true;
    const viewedLevel = Number(scope.viewed_level_id ?? scope.level_id);
    const areaLevel = Number(area?.level_id ?? area?.origin?.level_id);
    if (!Number.isInteger(viewedLevel) || !Number.isInteger(areaLevel)) {
      throw new TypeError('[HexFogOfWar] level-scoped perception requires integer viewed and source level IDs.');
    }
    return viewedLevel === areaLevel;
  }

  _hasCachedLineOfSight(fromQ, fromR, toQ, toR) {
    if (!(this._lineOfSightCache instanceof Map)) {
      this._lineOfSightCache = new Map();
    }
    const scope = this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope || {};
    const levelId = Number(scope.viewed_level_id ?? scope.level_id ?? 0);
    const key = `${levelId}:${fromQ}:${fromR}:${toQ}:${toR}`;
    if (this._lineOfSightCache.has(key)) {
      return this._lineOfSightCache.get(key);
    }
    const visible = this._hasLineOfSight(fromQ, fromR, toQ, toR);
    if (this._lineOfSightCache.size >= 10000) {
      this._lineOfSightCache.clear();
    }
    this._lineOfSightCache.set(key, visible);
    return visible;
  }
}
