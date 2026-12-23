/**
 * @file Shared hex math for MapScene display geometry.
 *
 * Matches HexCanvas geometry conventions for flat_top hexes:
 *   x = size * 1.5 * q
 *   y = size * (sqrt(3) / 2 * q + sqrt(3) * r)
 *
 * Both pointy_top and flat_top are supported. H3 cells require an explicit
 * display-coordinate resolver (h3ToAxial) supplied by the surface adapter.
 */

/** Supported hex orientation values. */
export const ORIENTATIONS = Object.freeze(['pointy_top', 'flat_top']);

const SQRT3 = Math.sqrt(3);
const AXIAL_CELL_KEY_PATTERN = /^axial:-?[0-9]+,-?[0-9]+$/;
const H3_CELL_KEY_PATTERN = /^h3:[0-9a-f]{15}$/;

function assertFiniteNumber(value, label) {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    throw new Error(`MapGeometry: ${label} must be a finite number, got ${String(value)}`);
  }
}

function assertPositiveNumber(value, label) {
  assertFiniteNumber(value, label);
  if (value <= 0) {
    throw new Error(`MapGeometry: ${label} must be > 0, got ${value}`);
  }
}

function assertOrientation(orientation) {
  if (!ORIENTATIONS.includes(orientation)) {
    throw new Error(`MapGeometry: unsupported orientation "${String(orientation)}"`);
  }
}

/**
 * Round fractional axial coordinates using cube rounding, matching HexCanvas.roundAxial.
 *
 * @param {number} q
 * @param {number} r
 * @returns {{q: number, r: number}}
 */
export function roundAxial(q, r) {
  assertFiniteNumber(q, 'q');
  assertFiniteNumber(r, 'r');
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
  return { q: rq === 0 ? 0 : rq, r: rr === 0 ? 0 : rr };
}

/**
 * Convert axial coordinates to world pixel coordinates.
 *
 * @param {number} q
 * @param {number} r
 * @param {number} hexSize
 * @param {'pointy_top'|'flat_top'} [orientation='flat_top']
 * @returns {{x: number, y: number}}
 */
export function axialToPixel(q, r, hexSize, orientation = 'flat_top') {
  assertFiniteNumber(q, 'q');
  assertFiniteNumber(r, 'r');
  assertPositiveNumber(hexSize, 'hexSize');
  assertOrientation(orientation);
  if (orientation === 'flat_top') {
    return {
      x: hexSize * (1.5 * q),
      y: hexSize * ((SQRT3 / 2) * q + SQRT3 * r),
    };
  }
  return {
    x: hexSize * SQRT3 * (q + r / 2),
    y: hexSize * 1.5 * r,
  };
}

/**
 * Convert world pixel coordinates to the nearest axial cell.
 *
 * @param {number} x
 * @param {number} y
 * @param {number} hexSize
 * @param {'pointy_top'|'flat_top'} [orientation='flat_top']
 * @returns {{q: number, r: number}}
 */
export function pixelToAxial(x, y, hexSize, orientation = 'flat_top') {
  assertFiniteNumber(x, 'x');
  assertFiniteNumber(y, 'y');
  assertPositiveNumber(hexSize, 'hexSize');
  assertOrientation(orientation);
  let q;
  let r;
  if (orientation === 'flat_top') {
    q = (2 / 3 * x) / hexSize;
    r = (-1 / 3 * x + SQRT3 / 3 * y) / hexSize;
  } else {
    q = (SQRT3 / 3 * x - 1 / 3 * y) / hexSize;
    r = (2 / 3 * y) / hexSize;
  }
  return roundAxial(q, r);
}

/**
 * Build the canonical axial cell key.
 *
 * @param {number} q
 * @param {number} r
 * @returns {string}
 */
export function axialCellKey(q, r) {
  if (!Number.isInteger(q) || !Number.isInteger(r)) {
    throw new Error(`MapGeometry: axial cell key requires integer q,r, got ${q},${r}`);
  }
  return `axial:${q},${r}`;
}

/**
 * Build the canonical H3 cell key.
 *
 * @param {string} h3Index
 * @returns {string}
 */
export function h3CellKey(h3Index) {
  const key = `h3:${String(h3Index)}`;
  if (!H3_CELL_KEY_PATTERN.test(key)) {
    throw new Error(`MapGeometry: invalid H3 index "${String(h3Index)}"`);
  }
  return key;
}

/**
 * Parse a cell key into its domain-specific coordinates.
 *
 * @param {string} cellKey
 * @returns {{domain: 'axial', q: number, r: number}|{domain: 'h3', h3: string}}
 */
export function parseCellKey(cellKey) {
  if (typeof cellKey !== 'string') {
    throw new Error(`MapGeometry: cell key must be a string, got ${typeof cellKey}`);
  }
  if (AXIAL_CELL_KEY_PATTERN.test(cellKey)) {
    const [q, r] = cellKey.slice('axial:'.length).split(',').map(Number);
    if (!Number.isInteger(q) || !Number.isInteger(r)) {
      throw new Error(`MapGeometry: invalid axial cell key "${cellKey}"`);
    }
    return { domain: 'axial', q, r };
  }
  if (H3_CELL_KEY_PATTERN.test(cellKey)) {
    return { domain: 'h3', h3: cellKey.slice('h3:'.length) };
  }
  throw new Error(`MapGeometry: invalid cell key "${cellKey}"`);
}

/**
 * Resolve a scene cell, cell_ref, or axial coordinate object to axial display coordinates.
 *
 * @param {{q: number, r: number}|{cell_ref: object}|{cell_key: string}} cell
 * @param {{h3ToAxial?: (h3Index: string) => {q: number, r: number}}} [options]
 * @returns {{q: number, r: number}}
 */
export function resolveCellAxial(cell, options = {}) {
  if (!cell || typeof cell !== 'object') {
    throw new Error('MapGeometry: cell must be an object');
  }
  if (typeof cell.q === 'number' || typeof cell.r === 'number') {
    assertFiniteNumber(cell.q, 'cell.q');
    assertFiniteNumber(cell.r, 'cell.r');
    return { q: cell.q, r: cell.r };
  }
  if (cell.cell_ref) {
    const ref = cell.cell_ref;
    if (ref.domain === 'axial' && ref.axial) {
      assertFiniteNumber(ref.axial.q, 'cell_ref.axial.q');
      assertFiniteNumber(ref.axial.r, 'cell_ref.axial.r');
      return { q: ref.axial.q, r: ref.axial.r };
    }
    if (ref.domain === 'h3' && typeof ref.h3 === 'string') {
      return resolveH3Axial(ref.h3, options);
    }
    throw new Error(`MapGeometry: unsupported cell_ref domain "${String(ref.domain)}"`);
  }
  if (typeof cell.cell_key === 'string') {
    const parsed = parseCellKey(cell.cell_key);
    if (parsed.domain === 'axial') {
      return { q: parsed.q, r: parsed.r };
    }
    return resolveH3Axial(parsed.h3, options);
  }
  throw new Error('MapGeometry: cell does not contain q/r, cell_ref, or cell_key');
}

function resolveH3Axial(h3Index, options) {
  if (typeof options.h3ToAxial !== 'function') {
    throw new Error(
      `MapGeometry: H3 cell "${h3Index}" requires an explicit h3ToAxial resolver; H3 conversion is not bundled`,
    );
  }
  const axial = options.h3ToAxial(h3Index);
  if (!axial || typeof axial !== 'object') {
    throw new Error(`MapGeometry: h3ToAxial returned no coordinates for "${h3Index}"`);
  }
  assertFiniteNumber(axial.q, 'h3ToAxial.q');
  assertFiniteNumber(axial.r, 'h3ToAxial.r');
  return { q: axial.q, r: axial.r };
}

/**
 * Compute corner vertices for a hex centered at (centerX, centerY).
 *
 * Flat-top vertices start at angle 0, matching HexCanvas.hexPolygonPoints.
 *
 * @param {number} centerX
 * @param {number} centerY
 * @param {number} hexSize
 * @param {'pointy_top'|'flat_top'} [orientation='flat_top']
 * @returns {Array<{x: number, y: number}>}
 */
export function hexCorners(centerX, centerY, hexSize, orientation = 'flat_top') {
  assertFiniteNumber(centerX, 'centerX');
  assertFiniteNumber(centerY, 'centerY');
  assertPositiveNumber(hexSize, 'hexSize');
  assertOrientation(orientation);
  const angleOffset = orientation === 'flat_top' ? 0 : Math.PI / 6;
  const corners = [];
  for (let i = 0; i < 6; i += 1) {
    const angle = angleOffset + (Math.PI / 3) * i;
    corners.push({
      x: centerX + hexSize * Math.cos(angle),
      y: centerY + hexSize * Math.sin(angle),
    });
  }
  return corners;
}

/**
 * Bounding box for a single axial cell.
 *
 * @param {{q: number, r: number}} axial
 * @param {number} hexSize
 * @param {'pointy_top'|'flat_top'} [orientation='flat_top']
 * @returns {{min_x: number, min_y: number, max_x: number, max_y: number, width: number, height: number, center: {x: number, y: number}}}
 */
export function cellBounds(axial, hexSize, orientation = 'flat_top') {
  if (!axial || typeof axial !== 'object') {
    throw new Error('MapGeometry: cellBounds requires an axial {q, r} object');
  }
  assertFiniteNumber(axial.q, 'axial.q');
  assertFiniteNumber(axial.r, 'axial.r');
  assertPositiveNumber(hexSize, 'hexSize');
  assertOrientation(orientation);
  const center = axialToPixel(axial.q, axial.r, hexSize, orientation);
  const halfWidth = orientation === 'flat_top' ? hexSize : (SQRT3 / 2) * hexSize;
  const halfHeight = orientation === 'flat_top' ? (SQRT3 / 2) * hexSize : hexSize;
  return Object.freeze({
    min_x: center.x - halfWidth,
    min_y: center.y - halfHeight,
    max_x: center.x + halfWidth,
    max_y: center.y + halfHeight,
    width: halfWidth * 2,
    height: halfHeight * 2,
    center: Object.freeze({ x: center.x, y: center.y }),
  });
}

/**
 * Bounding box for a cell key, resolving H3 display coordinates when needed.
 *
 * @param {string} cellKey
 * @param {number} hexSize
 * @param {'pointy_top'|'flat_top'} [orientation='flat_top']
 * @param {{h3ToAxial?: (h3Index: string) => {q: number, r: number}}} [options]
 * @returns {{min_x: number, min_y: number, max_x: number, max_y: number, width: number, height: number, center: {x: number, y: number}}}
 */
export function cellKeyBounds(cellKey, hexSize, orientation = 'flat_top', options = {}) {
  return cellBounds(resolveCellAxial({ cell_key: cellKey }, options), hexSize, orientation);
}

/**
 * Bounding box for an array of scene cells or cell keys.
 *
 * @param {Array<object|string>} cells
 * @param {number} hexSize
 * @param {'pointy_top'|'flat_top'} [orientation='flat_top']
 * @param {{h3ToAxial?: (h3Index: string) => {q: number, r: number}}} [options]
 * @returns {{min_x: number, min_y: number, max_x: number, max_y: number, width: number, height: number}}
 */
export function cellsBounds(cells, hexSize, orientation = 'flat_top', options = {}) {
  if (!Array.isArray(cells) || cells.length === 0) {
    throw new Error('MapGeometry: cellsBounds requires a non-empty cell array');
  }
  let minX = Infinity;
  let minY = Infinity;
  let maxX = -Infinity;
  let maxY = -Infinity;
  for (const entry of cells) {
    const resolved = typeof entry === 'string'
      ? resolveCellAxial({ cell_key: entry }, options)
      : resolveCellAxial(entry, options);
    const bounds = cellBounds(resolved, hexSize, orientation);
    minX = Math.min(minX, bounds.min_x);
    minY = Math.min(minY, bounds.min_y);
    maxX = Math.max(maxX, bounds.max_x);
    maxY = Math.max(maxY, bounds.max_y);
  }
  return Object.freeze({
    min_x: minX,
    min_y: minY,
    max_x: maxX,
    max_y: maxY,
    width: maxX - minX,
    height: maxY - minY,
  });
}

/**
 * Compute camera center and zoom that fits bounds inside a viewport.
 *
 * @param {{min_x: number, min_y: number, max_x: number, max_y: number}} bounds
 * @param {number} viewportWidth
 * @param {number} viewportHeight
 * @param {number} [padding=0]
 * @param {{rotation_degrees?: number, minZoom?: number, maxZoom?: number}} [options]
 * @returns {{center: {x: number, y: number}, zoom: number}}
 */
export function fitBounds(bounds, viewportWidth, viewportHeight, padding = 0, options = {}) {
  if (!bounds || typeof bounds !== 'object') {
    throw new Error('MapGeometry: fitBounds requires a bounds object');
  }
  assertFiniteNumber(bounds.min_x, 'bounds.min_x');
  assertFiniteNumber(bounds.min_y, 'bounds.min_y');
  assertFiniteNumber(bounds.max_x, 'bounds.max_x');
  assertFiniteNumber(bounds.max_y, 'bounds.max_y');
  if (bounds.min_x > bounds.max_x || bounds.min_y > bounds.max_y) {
    throw new Error('MapGeometry: fitBounds received inverted bounds');
  }
  assertFiniteNumber(viewportWidth, 'viewportWidth');
  assertFiniteNumber(viewportHeight, 'viewportHeight');
  if (viewportWidth <= 0 || viewportHeight <= 0) {
    throw new Error(`MapGeometry: fitBounds requires positive viewport size, got ${viewportWidth}x${viewportHeight}`);
  }
  assertFiniteNumber(padding, 'padding');
  if (padding < 0) {
    throw new Error(`MapGeometry: fitBounds padding must be >= 0, got ${padding}`);
  }
  const availableWidth = viewportWidth - padding * 2;
  const availableHeight = viewportHeight - padding * 2;
  if (availableWidth <= 0 || availableHeight <= 0) {
    throw new Error(
      `MapGeometry: padding ${padding} leaves no drawable area in viewport ${viewportWidth}x${viewportHeight}`,
    );
  }
  const width = bounds.max_x - bounds.min_x;
  const height = bounds.max_y - bounds.min_y;
  if (width <= 0 || height <= 0) {
    throw new Error(`MapGeometry: fitBounds requires positive bounds extent, got ${width}x${height}`);
  }
  const rotation = options.rotation_degrees ?? 0;
  assertFiniteNumber(rotation, 'rotation_degrees');
  const rad = (rotation * Math.PI) / 180;
  const cos = Math.abs(Math.cos(rad));
  const sin = Math.abs(Math.sin(rad));
  const rotatedWidth = width * cos + height * sin;
  const rotatedHeight = width * sin + height * cos;
  let zoom = Math.min(availableWidth / rotatedWidth, availableHeight / rotatedHeight);
  const minZoom = options.minZoom ?? 0.01;
  const maxZoom = options.maxZoom ?? 100;
  assertPositiveNumber(minZoom, 'minZoom');
  assertPositiveNumber(maxZoom, 'maxZoom');
  if (minZoom > maxZoom) {
    throw new Error(`MapGeometry: minZoom ${minZoom} exceeds maxZoom ${maxZoom}`);
  }
  zoom = Math.min(maxZoom, Math.max(minZoom, zoom));
  return {
    center: { x: (bounds.min_x + bounds.max_x) / 2, y: (bounds.min_y + bounds.max_y) / 2 },
    zoom,
  };
}
