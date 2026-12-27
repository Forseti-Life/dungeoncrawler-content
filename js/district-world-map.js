import { HexCanvas } from './v2/canvas/HexCanvas.js?v=20261227-movement-overlay-dispose-1';
import { GameEventBus } from './v2/GameEventBus.js';
import { MapController } from './v2/map/MapController.js?v=20261225-gate7-1';
import { WorldSurfaceAdapter } from './v2/map/WorldSurfaceAdapter.js?v=20261227-world-camera-center-1';

const maps = new WeakMap();

function hexWidthMiles(boundary) {
  let maxDistance = 0;
  for (let i = 0; i < boundary.length; i++) {
    for (let j = i + 1; j < boundary.length; j++) {
      const a = boundary[i];
      const b = boundary[j];
      const latitude = Math.sin((b.latitude_radians - a.latitude_radians) / 2);
      const longitude = Math.sin((b.longitude_radians - a.longitude_radians) / 2);
      const haversine = latitude * latitude
        + Math.cos(a.latitude_radians) * Math.cos(b.latitude_radians) * longitude * longitude;
      const distance = 2 * 3958.7613 * Math.asin(Math.sqrt(Math.max(0, Math.min(1, haversine))));
      maxDistance = Math.max(maxDistance, distance);
    }
  }
  if (!Number.isFinite(maxDistance) || maxDistance <= 0) throw new Error('Invalid H3 boundary for map scale.');
  return maxDistance;
}

/**
 * Project native H3 vertices azimuthally around the selected location.
 */
export function projectDistrictGeometry(geometry, origin = geometry[0]?.center) {
  if (!Array.isArray(geometry) || geometry.length === 0) return [];
  const { latitude, longitude } = origin;
  const lat0 = latitude * Math.PI / 180;
  const lon0 = longitude * Math.PI / 180;
  const project = (lat, lon) => {
    const delta = lon - lon0;
    const x = Math.cos(lat) * Math.sin(delta);
    const y = -(Math.cos(lat0) * Math.sin(lat) - Math.sin(lat0) * Math.cos(lat) * Math.cos(delta));
    const distance = Math.hypot(x, y);
    const dot = Math.sin(lat0) * Math.sin(lat) + Math.cos(lat0) * Math.cos(lat) * Math.cos(delta);
    if (distance < 1e-15) return dot < 0 ? [0, Math.PI] : [0, 0];
    const scale = Math.atan2(distance, dot) / distance;
    return [x * scale, y * scale];
  };
  return geometry.map((cell) => ({
    ...cell,
    h3_cell: cell.h3_cell,
    source: cell,
    vertices: cell.boundary.map((point) => project(point.latitude_radians, point.longitude_radians)),
    center: project(cell.center.latitude * Math.PI / 180, cell.center.longitude * Math.PI / 180),
  }));
}

function unprojectDistrictPoint(x, y, origin) {
  const distance = Math.hypot(x, y);
  if (distance > Math.PI) return null;
  if (distance < 1e-15) return origin;
  const lat0 = origin.latitude * Math.PI / 180;
  const lon0 = origin.longitude * Math.PI / 180;
  const north = -y;
  const latitude = Math.asin(Math.max(-1, Math.min(1,
    Math.cos(distance) * Math.sin(lat0) + north * Math.sin(distance) * Math.cos(lat0) / distance)));
  const longitude = lon0 + Math.atan2(x * Math.sin(distance),
    distance * Math.cos(lat0) * Math.cos(distance) - north * Math.sin(lat0) * Math.sin(distance));
  return { latitude: latitude * 180 / Math.PI, longitude: ((longitude * 180 / Math.PI + 540) % 360) - 180 };
}

function pointInPolygon(x, y, vertices) {
  let inside = false;
  for (let i = 0, j = vertices.length - 1; i < vertices.length; j = i++) {
    const [xi, yi] = vertices[i];
    const [xj, yj] = vertices[j];
    if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) inside = !inside;
  }
  return inside;
}

export function districtMapFit(bounds, focus, viewport, minZoom, maxZoom) {
  const [x, y] = focus;
  const halfWidth = Math.max(x - bounds.minX, bounds.minX + bounds.width - x);
  const halfHeight = Math.max(y - bounds.minY, bounds.minY + bounds.height - y);
  const scale = Math.max(minZoom, Math.min(maxZoom,
    Math.min(viewport.width / (2 * halfWidth), viewport.height / (2 * halfHeight)) * 0.88));
  return { scale, x: viewport.width / 2 - x * scale, y: viewport.height / 2 - y * scale };
}

/**
 * Group storyline titles by every district they reference.
 */
export function buildStorylinesByDistrict(options = []) {
  const groups = new Map();
  if (!Array.isArray(options)) return new Map();
  options.forEach((option) => {
    if (!option || typeof option !== 'object') return;
    const identity = option.selector_type === 'template'
      ? option.template_id
      : (option.published_template_id || option.source_template_id || option.storyline_id || option.draft_id);
    if (!identity) return;
    let group = groups.get(identity);
    if (!group) {
      group = { title: option.title || 'Untitled storyline', template: option.selector_type === 'template', districtIds: new Set() };
      groups.set(identity, group);
    } else if (!group.template && option.selector_type === 'template') {
      group.title = option.title || group.title;
      group.template = true;
    }
    const districtIds = Array.isArray(option.district_ids) ? option.district_ids : [];
    districtIds.forEach((districtId) => {
      if (typeof districtId === 'string' && districtId) group.districtIds.add(districtId);
    });
  });
  const byDistrict = new Map();
  groups.forEach((group) => {
    group.districtIds.forEach((districtId) => {
      if (!byDistrict.has(districtId)) byDistrict.set(districtId, []);
      const titles = byDistrict.get(districtId);
      if (!titles.includes(group.title)) titles.push(group.title);
    });
  });
  return byDistrict;
}

/**
 * Resolve hover details for the districts occupying a map cell.
 */
export function districtHoverRows(occupants = [], storylinesByDistrict = new Map()) {
  const rows = [];
  const seen = new Set();
  (Array.isArray(occupants) ? occupants : []).forEach((district, index) => {
    if (!district) return;
    const context = district.map_context_id || '';
    const key = `${district.dungeon_id || district.name || index}:${context}`;
    if (seen.has(key)) return;
    seen.add(key);
    const allStorylines = storylinesByDistrict instanceof Map
      ? storylinesByDistrict.get(district.dungeon_id)
      : storylinesByDistrict?.[district.dungeon_id];
    const storylines = (Array.isArray(allStorylines) ? allStorylines : [])
      .filter((title, titleIndex, titles) => typeof title === 'string' && title && titles.indexOf(title) === titleIndex);
    rows.push({ name: district.name || 'Unnamed district', context, storylines });
  });
  return rows;
}

function hoverText(rows) {
  return rows.map((row) => {
    const title = row.context ? `${row.name} (${row.context})` : row.name;
    const storylines = row.storylines.length ? row.storylines.join(', ') : 'none';
    return `${title}\nStorylines based here: ${storylines}`;
  }).join('\n\n');
}

/**
 * Keep the cursor-following tooltip beside the pointer without clipping it
 * against the viewport edges.
 */
export function districtHoverPosition(cursorX, cursorY, width, height, viewportWidth, viewportHeight) {
  const offset = 16;
  const padding = 10;
  let left = cursorX + offset;
  let top = cursorY + offset;
  if (left + width > viewportWidth - padding) left = cursorX - width - offset;
  if (top + height > viewportHeight - padding) top = cursorY - height - offset;
  left = Math.min(Math.max(padding, left), Math.max(padding, viewportWidth - padding - width));
  top = Math.min(Math.max(padding, top), Math.max(padding, viewportHeight - padding - height));
  return { left, top };
}

/**
 * Build the world surface mount settings consumed by WorldSurfaceAdapter.
 */
export function buildWorldSurfaceMountSettings({
  geometry = [], exploreGeometry = [], districtGroups = [], storylinesByDistrict = new Map(),
  worldId = '', campaignId = 0, viewportWidth = 0, viewportHeight = 0,
}) {
  const cells = [];
  const seenCells = new Set();
  const centers = new Map();
  [...geometry, ...exploreGeometry].forEach((cell) => {
    if (!cell?.h3_cell || seenCells.has(cell.h3_cell)) return;
    seenCells.add(cell.h3_cell);
    cells.push(cell);
    const center = cell.center;
    if (center && Number.isFinite(center.latitude) && Number.isFinite(center.longitude)) {
      centers.set(cell.h3_cell, center);
    }
  });
  const features = cells.map((cell) => {
    const occupants = districtGroups.filter((district) => district.h3_cell === cell.h3_cell);
    const titles = new Set();
    districtHoverRows(occupants, storylinesByDistrict).forEach((row) => {
      row.storylines.forEach((title) => titles.add(title));
    });
    const center = centers.get(cell.h3_cell);
    const properties = {
      h3_index: cell.h3_cell,
      count: center ? titles.size : 0,
    };
    if (center) {
      properties.center = { latitude: center.latitude, longitude: center.longitude };
    }
    return { type: 'Feature', properties };
  });
  const districts = [];
  const seen = new Set();
  districtGroups.forEach((group) => {
    const center = centers.get(group.district_h3_cell) || centers.get(group.h3_cell);
    if (!center || !Number.isFinite(center.latitude) || !Number.isFinite(center.longitude)) return;
    const identity = String(group.dungeon_id || group.name || '').trim();
    if (!identity) return;
    const key = `${identity}:${center.latitude}:${center.longitude}`;
    if (seen.has(key)) return;
    seen.add(key);
    districts.push({
      dungeon_id: group.dungeon_id || identity,
      name: group.name || group.dungeon_id || identity,
      latitude: center.latitude,
      longitude: center.longitude,
    });
  });
  const contextId = String(worldId || '').trim() || 'world';
  const normalizedCampaign = Number.isInteger(campaignId) && campaignId >= 0 ? campaignId : 0;
  const settings = {
    contextId,
    campaignId: normalizedCampaign,
    world: {
      world_id: contextId,
      campaign_id: normalizedCampaign,
      resolutions: { 14: { type: 'FeatureCollection', features } },
      districts,
    },
  };
  if (Number.isFinite(viewportWidth) && viewportWidth > 0) settings.viewportWidth = viewportWidth;
  if (Number.isFinite(viewportHeight) && viewportHeight > 0) settings.viewportHeight = viewportHeight;
  return settings;
}

let worldSceneSequence = 0;

function disposeWorldController(controller, message) {
  if (!controller) return;
  Promise.resolve()
    .then(() => controller.dispose())
    .catch((error) => console.warn(message, error));
}

function syncWorldScene(state, container, baseSettings) {
  const sceneKey = JSON.stringify({
    contextId: baseSettings.contextId,
    campaignId: baseSettings.campaignId,
    world: baseSettings.world,
    rendererPayload: baseSettings.rendererPayload,
  });
  const ready = state.mapController?.state === 'initialized' && state.sceneKey === sceneKey;
  const pending = state.mapPendingKey === sceneKey;
  if (ready || pending) return;
  worldSceneSequence += 1;
  const serial = ++state.mapSyncSerial;
  const previous = state.mapController;
  state.mapController = null;
  state.canvas = null;
  state.sceneKey = sceneKey;
  state.mapPendingKey = sceneKey;
  state.mapPendingSerial = serial;
  disposeWorldController(previous, '[district-world-map] map scene dispose failed');
  const rendererPayload = baseSettings.rendererPayload;
  const controller = new MapController(new WorldSurfaceAdapter(), {
    canvasBus: state.bus,
    canvasOptions: {
      gridWidth: 0,
      gridHeight: 0,
      minZoom: 0.1,
      maxZoom: state.maxZoom || 8,
      backgroundColor: 0xe8f2f7,
    },
    rendererPayload,
    canvasFactory: (host, bus, canvasOptions) => new HexCanvas(host, bus, canvasOptions),
  });
  const mountSettings = { ...baseSettings };
  delete mountSettings.rendererPayload;
  controller.init(state.host, {
    ...mountSettings,
    revision: Math.max(serial, worldSceneSequence),
  }).then(() => {
    if (maps.get(container) !== state || state.mapSyncSerial !== serial || state.sceneKey !== sceneKey) {
      disposeWorldController(controller, '[district-world-map] stale map controller dispose failed');
      return;
    }
    state.mapController = controller;
    state.canvas = controller.getCanvas();
    if (state.canvas?.config) {
      state.canvas.config.maxZoom = state.maxZoom || state.canvas.config.maxZoom;
    }
    state.mapPendingKey = '';
    state.mapPendingSerial = 0;
    if (state.pendingFit) state.fit?.();
  }).catch((error) => {
    if (maps.get(container) !== state || state.mapSyncSerial !== serial || state.sceneKey !== sceneKey) return;
    state.mapPendingKey = '';
    state.mapPendingSerial = 0;
    state.sceneKey = '';
    console.warn('[district-world-map] map scene initialization failed', error);
  });
}

function buildHoverSections(rows) {
  return rows.map((row) => {
    const section = document.createElement('div');
    section.className = 'district-world-map__hover-district';

    const heading = document.createElement('div');
    heading.className = 'district-world-map__hover-heading';
    const marker = document.createElement('span');
    marker.className = 'district-world-map__hover-marker';
    marker.setAttribute('aria-hidden', 'true');
    const headingText = document.createElement('div');
    headingText.className = 'district-world-map__hover-heading-text';
    const title = document.createElement('div');
    title.className = 'district-world-map__hover-title';
    title.textContent = row.name;
    headingText.append(title);
    if (row.context) {
      const context = document.createElement('div');
      context.className = 'district-world-map__hover-context';
      context.textContent = row.context;
      headingText.append(context);
    }
    heading.append(marker, headingText);

    const storylineSection = document.createElement('div');
    storylineSection.className = 'district-world-map__hover-section';
    const label = document.createElement('div');
    label.className = 'district-world-map__hover-label';
    label.textContent = 'Storylines based here';
    const storylines = document.createElement('div');
    storylines.className = 'district-world-map__hover-storylines';
    if (row.storylines.length) {
      row.storylines.forEach((storylineTitle) => {
        const chip = document.createElement('span');
        chip.className = 'district-world-map__hover-storyline';
        chip.textContent = storylineTitle;
        storylines.append(chip);
      });
    } else {
      storylines.classList.add('is-empty');
      storylines.textContent = 'No linked storylines yet';
    }
    storylineSection.append(label, storylines);
    section.append(heading, storylineSection);
    return section;
  });
}

/**
 * Bind district data to the existing shared editor canvas.
 */
export function renderDistrictMap(container, { geometry, exploreGeometry = [], districtGroups = [], selected, hovered = '', resolution = 10, storylineDistrictIds = [], fitSelection = false, onSelect, onExplore = () => {}, onExploreCancel = () => {}, showCellList = true, hostLabel = 'H3 map', cellListSummary = 'Select a cell by H3 index', cellListLabel = 'Select a district cell', cellLabel = null, cellFill = null, storylinesByDistrict = new Map(), worldId = '', campaignId = 0 }) {
  if (!geometry.length) return;
  let state = maps.get(container);
  if (!state) {
    container.replaceChildren();
    if (!window.PIXI) {
      container.textContent = 'The shared map canvas is unavailable: PIXI failed to load.';
      return;
    }
    const controls = document.createElement('div');
    controls.className = 'district-world-map__controls';
    controls.setAttribute('role', 'group');
    controls.setAttribute('aria-label', 'District map navigation');
    const host = document.createElement('div');
    host.className = 'district-world-map';
    host.setAttribute('aria-label', hostLabel);
    let cells = null;
    if (showCellList) {
      const cellList = document.createElement('details');
      cellList.className = 'district-world-map__cell-list';
      const summary = document.createElement('summary');
      summary.textContent = cellListSummary;
      cells = document.createElement('div');
      cells.className = 'district-world-map__cells';
      cells.setAttribute('role', 'group');
      cells.setAttribute('aria-label', cellListLabel);
      cellList.append(summary, cells);
      container.append(controls, host, cellList);
    } else {
      container.append(controls, host);
    }
    const bus = new GameEventBus();
    const canvas = {
      get app() { return state?.canvas?.app || null; },
      get config() { return state?.canvas?.config || { minZoom: 0.1, maxZoom: 8 }; },
      init() { return state?.canvas?.init?.(); },
      resizeToContainer() { return state?.canvas?.resizeToContainer?.(); },
      zoomBy(factor) { return state?.canvas?.zoomBy?.(factor); },
      panBy(x, y) { return state?.canvas?.panBy?.(x, y); },
      setWorldScale(scale) { return state?.canvas?.setWorldScale?.(scale); },
      setWorldPosition(x, y) { return state?.canvas?.setWorldPosition?.(x, y); },
      setGeographicCells(cells) { return state?.canvas?.setGeographicCells?.(cells); },
      getWorldPosition() { return state?.canvas?.getWorldPosition?.() || { x: 0, y: 0 }; },
      getWorldScale() { return state?.canvas?.getWorldScale?.() || 1; },
    };
    const scale = document.createElement('div');
    scale.className = 'district-world-map__scale';
    const tooltip = document.createElement('div');
    tooltip.className = 'district-world-map__hover';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.hidden = true;
    host.append(scale);
    document.body.append(tooltip);
    state = { bus, canvas: null, host, cells, scale, tooltip, geometryKey: '', bounds: null, pendingFit: false, maxZoom: 8, onSelect, onExplore, onExploreCancel, polygons: [], hoverDetails: new Map(), hoveredCellId: null, onWindowScroll: null, mapController: null, mapSyncSerial: 0, mapPendingKey: '', mapPendingSerial: 0, sceneKey: '' };
    maps.set(container, state);
    bus.on('canvas:geographic-cell-selected', ({ h3_cell }) => state.onSelect(h3_cell));
    const pointForEvent = (event) => {
      const app = canvas.app;
      if (!state.origin || !state.factor || !app?.view || !app?.screen) return null;
      const rect = app.view.getBoundingClientRect();
      if (!rect.width || !rect.height) return null;
      const position = canvas.getWorldPosition();
      const scale = canvas.getWorldScale();
      const x = ((event.clientX - rect.left) * app.screen.width / rect.width - position.x) / scale;
      const y = ((event.clientY - rect.top) * app.screen.height / rect.height - position.y) / scale;
      if (state.polygons.some((polygon) => pointInPolygon(x, y, polygon.vertices))) return null;
      return unprojectDistrictPoint(x / state.factor, y / state.factor, state.origin);
    };
    const cellForEvent = (event) => {
      if (!state.origin || !state.factor || !state.polygons.length || !canvas.app?.view) return null;
      const rect = canvas.app.view.getBoundingClientRect();
      if (!rect.width || !rect.height) return null;
      const position = canvas.getWorldPosition();
      const scale = canvas.getWorldScale();
      const x = ((event.clientX - rect.left) * canvas.app.screen.width / rect.width - position.x) / scale;
      const y = ((event.clientY - rect.top) * canvas.app.screen.height / rect.height - position.y) / scale;
      for (let index = state.polygons.length - 1; index >= 0; index--) {
        if (pointInPolygon(x, y, state.polygons[index].vertices)) return state.polygons[index].id;
      }
      return null;
    };
    const hideHover = () => {
      state.hoveredCellId = null;
      state.tooltip.hidden = true;
    };
    const showHover = (event) => {
      const cellId = cellForEvent(event);
      const rows = cellId ? state.hoverDetails.get(cellId) : null;
      if (!rows?.length) {
        hideHover();
        return;
      }
      if (state.hoveredCellId !== cellId) {
        state.hoveredCellId = cellId;
        state.tooltip.replaceChildren(...buildHoverSections(rows));
        state.tooltip.hidden = false;
      }
      const width = state.tooltip.offsetWidth || 0;
      const height = state.tooltip.offsetHeight || 0;
      const position = districtHoverPosition(event.clientX, event.clientY, width, height, window.innerWidth, window.innerHeight);
      state.tooltip.style.left = `${position.left}px`;
      state.tooltip.style.top = `${position.top}px`;
    };
    host.addEventListener('pointermove', (event) => {
      clearTimeout(state.exploreTimer);
      if (event.buttons) {
        hideHover();
        return;
      }
      showHover(event);
      if (state.resolution !== 10) return;
      const point = pointForEvent(event);
      if (point) state.exploreTimer = setTimeout(() => state.onExplore(point, false), 150);
      else state.onExploreCancel();
    });
    host.addEventListener('pointerdown', (event) => {
      clearTimeout(state.exploreTimer);
      hideHover();
      if (event.button !== 0) return;
      const point = pointForEvent(event);
      if (point) state.onExplore(point, true);
    });
    host.addEventListener('pointerleave', () => {
      clearTimeout(state.exploreTimer);
      hideHover();
      state.onExploreCancel();
    });
    state.hideHover = hideHover;
    state.onWindowScroll = hideHover;
    window.addEventListener('scroll', state.onWindowScroll, true);
    const fit = () => {
      const app = canvas.app;
      if (!state.bounds || !host.clientWidth || !host.clientHeight || !app?.screen) {
        state.pendingFit = true;
        return;
      }
      canvas.resizeToContainer();
      const fitted = districtMapFit(state.bounds, state.focus, app.screen, canvas.config.minZoom, canvas.config.maxZoom);
      canvas.setWorldScale(fitted.scale);
      canvas.setWorldPosition(fitted.x, fitted.y);
      state.pendingFit = false;
    };
    state.fit = fit;
    [
      ['Zoom in', () => canvas.zoomBy(1.25)],
      ['Zoom out', () => canvas.zoomBy(0.8)],
      ['Pan left', () => canvas.panBy(60, 0)],
      ['Pan right', () => canvas.panBy(-60, 0)],
      ['Pan up', () => canvas.panBy(0, 60)],
      ['Pan down', () => canvas.panBy(0, -60)],
      ['Reset view', fit],
    ].forEach(([label, action]) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = label;
      button.addEventListener('click', action);
      controls.append(button);
    });
    state.observer = new ResizeObserver(() => {
      if (!host.clientWidth || !host.clientHeight || !canvas.app) return;
      canvas.resizeToContainer();
      if (state.pendingFit) fit();
    });
    state.observer.observe(host);
  }
  const host = state.host;
  state.onSelect = onSelect;
  state.onExplore = onExplore;
  state.onExploreCancel = onExploreCancel;
  state.resolution = resolution;
  const projected = projectDistrictGeometry(geometry);
  const points = projected.flatMap((cell) => cell.vertices);
  const xs = points.map((point) => point[0]);
  const ys = points.map((point) => point[1]);
  const minX = Math.min(...xs);
  const minY = Math.min(...ys);
  const width = Math.max(...xs) - minX;
  const height = Math.max(...ys) - minY;
  if (!(width > 0 && height > 0)) throw new Error('Invalid H3 district geometry.');
  const factor = 300 / Math.max(width, height);
  state.origin = geometry[0].center;
  state.factor = factor;
  const baseIds = new Set(geometry.map((cell) => cell.h3_cell));
  const extra = exploreGeometry.filter((cell) => !baseIds.has(cell.h3_cell));
  projected.push(...projectDistrictGeometry(extra, state.origin));
  const scaleCell = [...geometry, ...extra].find((cell) => cell.h3_cell === selected);
  if (scaleCell) {
    const miles = hexWidthMiles(scaleCell.boundary);
    const decimals = miles < 1 ? 3 : (miles < 10 ? 2 : 1);
    state.scale.textContent = `R${resolution} hex ≈ ${miles.toLocaleString(undefined, { maximumFractionDigits: decimals })} mi across`;
  } else {
    state.scale.textContent = 'Select a hex for scale';
  }
  state.bounds = { minX: minX * factor, minY: minY * factor, width: width * factor, height: height * factor };
  const focus = projected.find((cell) => cell.h3_cell === selected) || projected[0];
  state.focus = focus.center.map((coordinate) => coordinate * factor);
  const radius = Math.max(...focus.vertices.map(([x, y]) => Math.hypot(x - focus.center[0], y - focus.center[1]))) * factor;
  state.maxZoom = Math.max(8, 100 / radius);
  if (state.canvas?.config) {
    state.canvas.config.maxZoom = state.maxZoom;
  }
  const geometryKey = geometry.map((cell) => cell.h3_cell).join(':');
  const focused = state.cells?.contains(document.activeElement)
    ? document.activeElement.getAttribute('data-h3-cell') : null;
  state.cells?.replaceChildren();
  state.hideHover?.();
  const hoverDetails = new Map();
  const drawable = projected.map((cell) => {
    const occupants = districtGroups.filter((district) => district.h3_cell === cell.h3_cell);
    const occupancy = occupants.length ? [...new Set(occupants.map((district) => `${district.name} (${district.map_context_id || 'no context'})${storylineDistrictIds.includes(district.dungeon_id) ? ' (linked)' : ''}`))].join(', ')
      : 'no visible district; availability checked on creation';
    const hoverRows = districtHoverRows(occupants, storylinesByDistrict);
    const hoverSummary = hoverRows.length ? hoverText(hoverRows) : '';
    if (hoverSummary) hoverDetails.set(cell.h3_cell, hoverRows);
    const isSelected = cell.h3_cell === selected;
    if (state.cells) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = `district-world-map__cell${resolution <= 10 && occupants.length ? ' is-occupied' : ''}${isSelected ? ' is-selected' : ''}`;
      button.setAttribute('data-h3-cell', cell.h3_cell);
      button.setAttribute('aria-pressed', String(isSelected));
      if (hoverSummary) button.title = hoverSummary;
      button.textContent = cellLabel ? cellLabel(cell.source, { occupants, selected: isSelected, resolution }) : `${cell.h3_cell}: ${occupancy}`;
      button.addEventListener('click', () => state.onSelect(cell.h3_cell));
      state.cells.append(button);
    }
    const fillColor = cellFill
      ? cellFill(cell.source, { occupants, selected: isSelected, resolution })
      : (resolution <= 10 ? (occupants.length ? 0xffffff : 0x263445) : 0xcbd5e1);
    return {
      id: cell.h3_cell,
      center: cell.center.map((value) => value * factor),
      vertices: cell.vertices.map(([x, y]) => [x * factor, y * factor]),
      fillColor,
      roomHex: null,
      selected: isSelected,
      hovered: cell.h3_cell === hovered,
    };
  });
  state.hoverDetails = hoverDetails;
  state.polygons = drawable.map((cell) => ({ id: cell.id, vertices: cell.vertices }));
  const worldSettings = buildWorldSurfaceMountSettings({
    geometry,
    exploreGeometry,
    districtGroups,
    storylinesByDistrict,
    worldId,
    campaignId,
    viewportWidth: host.clientWidth,
    viewportHeight: host.clientHeight,
  });
  worldSettings.rendererPayload = { geographicCells: drawable };
  syncWorldScene(state, container, worldSettings);
  if (focused && state.cells) {
    Array.from(state.cells.children).find((cell) => cell.getAttribute('data-h3-cell') === focused)?.focus();
  }
  if (geometryKey !== state.geometryKey || fitSelection) {
    state.geometryKey = geometryKey;
    state.fit();
  }
}

export function destroyDistrictMap(container) {
  const state = maps.get(container);
  if (!state) return;
  state.mapSyncSerial += 1;
  state.mapPendingKey = '';
  state.mapPendingSerial = 0;
  state.sceneKey = '';
  const controller = state.mapController;
  state.mapController = null;
  state.canvas = null;
  disposeWorldController(controller, '[district-world-map] map scene dispose failed');
  clearTimeout(state.exploreTimer);
  window.removeEventListener('scroll', state.onWindowScroll, true);
  state.tooltip.remove();
  state.observer.disconnect();
  state.bus.destroy();
  maps.delete(container);
}
