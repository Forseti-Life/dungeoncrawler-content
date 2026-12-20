import { HexCanvas } from './v2/canvas/HexCanvas.js?v=20261215-room-objects-map-1';
import { GameEventBus } from './v2/GameEventBus.js';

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
 * Bind district data to the existing shared editor canvas.
 */
export function renderDistrictMap(container, { geometry, exploreGeometry = [], districtGroups = [], selected, hovered = '', resolution = 10, storylineDistrictIds = [], fitSelection = false, onSelect, onExplore = () => {}, onExploreCancel = () => {}, showCellList = true, hostLabel = 'H3 map', cellListSummary = 'Select a cell by H3 index', cellListLabel = 'Select a district cell', cellLabel = null, cellFill = null }) {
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
    const canvas = new HexCanvas(host, bus, {
      gridWidth: 0, gridHeight: 0, minZoom: 0.1, maxZoom: 8, backgroundColor: 0xe8f2f7,
    });
    canvas.init();
    const scale = document.createElement('div');
    scale.className = 'district-world-map__scale';
    host.append(scale);
    state = { bus, canvas, host, cells, scale, geometryKey: '', bounds: null, pendingFit: false, onSelect, onExplore, onExploreCancel };
    maps.set(container, state);
    bus.on('canvas:geographic-cell-selected', ({ h3_cell }) => state.onSelect(h3_cell));
    const pointForEvent = (event) => {
      if (!state.origin || !state.factor) return null;
      const rect = canvas.app.view.getBoundingClientRect();
      const position = canvas.getWorldPosition();
      const scale = canvas.getWorldScale();
      const x = ((event.clientX - rect.left) * canvas.app.screen.width / rect.width - position.x) / scale;
      const y = ((event.clientY - rect.top) * canvas.app.screen.height / rect.height - position.y) / scale;
      if (state.polygons.some((vertices) => pointInPolygon(x, y, vertices))) return null;
      return unprojectDistrictPoint(x / state.factor, y / state.factor, state.origin);
    };
    host.addEventListener('pointermove', (event) => {
      clearTimeout(state.exploreTimer);
      if (state.resolution !== 10 || event.buttons) return;
      const point = pointForEvent(event);
      if (point) state.exploreTimer = setTimeout(() => state.onExplore(point, false), 150);
      else state.onExploreCancel();
    });
    host.addEventListener('pointerdown', (event) => {
      clearTimeout(state.exploreTimer);
      if (event.button !== 0) return;
      const point = pointForEvent(event);
      if (point) state.onExplore(point, true);
    });
    host.addEventListener('pointerleave', () => {
      clearTimeout(state.exploreTimer);
      state.onExploreCancel();
    });
    const fit = () => {
      if (!state.bounds || !host.clientWidth || !host.clientHeight) {
        state.pendingFit = true;
        return;
      }
      canvas.resizeToContainer();
      const fitted = districtMapFit(state.bounds, state.focus, canvas.app.screen, canvas.config.minZoom, canvas.config.maxZoom);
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
      if (!host.clientWidth || !host.clientHeight) return;
      canvas.resizeToContainer();
      if (state.pendingFit) fit();
    });
    state.observer.observe(host);
  }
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
  state.canvas.config.maxZoom = Math.max(8, 100 / radius);
  const geometryKey = geometry.map((cell) => cell.h3_cell).join(':');
  const focused = state.cells?.contains(document.activeElement)
    ? document.activeElement.getAttribute('data-h3-cell') : null;
  state.cells?.replaceChildren();
  const drawable = projected.map((cell) => {
    const occupants = districtGroups.filter((district) => district.h3_cell === cell.h3_cell);
    const occupancy = occupants.length ? [...new Set(occupants.map((district) => `${district.name} (${district.map_context_id || 'no context'})${storylineDistrictIds.includes(district.dungeon_id) ? ' (linked)' : ''}`))].join(', ')
      : 'no visible district; availability checked on creation';
    const isSelected = cell.h3_cell === selected;
    if (state.cells) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = `district-world-map__cell${resolution <= 10 && occupants.length ? ' is-occupied' : ''}${isSelected ? ' is-selected' : ''}`;
      button.setAttribute('data-h3-cell', cell.h3_cell);
      button.setAttribute('aria-pressed', String(isSelected));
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
  state.polygons = drawable.map((cell) => cell.vertices);
  state.canvas.setGeographicCells(drawable);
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
  clearTimeout(state.exploreTimer);
  state.observer.disconnect();
  state.canvas.destroy();
  state.bus.destroy();
  maps.delete(container);
}
