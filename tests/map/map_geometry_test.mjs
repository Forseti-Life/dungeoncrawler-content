import test from 'node:test';
import assert from 'node:assert/strict';
import {
  ORIENTATIONS,
  axialCellKey,
  axialToPixel,
  cellBounds,
  cellKeyBounds,
  cellsBounds,
  fitBounds,
  hexCorners,
  h3CellKey,
  parseCellKey,
  pixelToAxial,
  resolveCellAxial,
  roundAxial,
} from '../../js/v2/map/MapGeometry.js';

const SQRT3 = Math.sqrt(3);

test('roundAxial applies cube rounding and validates numbers', () => {
  assert.deepEqual(roundAxial(0.4, -0.2), { q: 0, r: 0 });
  assert.deepEqual(roundAxial(0.6, 0.2), { q: 1, r: 0 });
  assert.deepEqual(roundAxial(0.5, -0.5), { q: 1, r: -1 });
  assert.deepEqual(roundAxial(-1.2, 0.7), { q: -1, r: 1 });
  assert.throws(() => roundAxial('1', 0), /MapGeometry: q must be a finite number/);
  assert.throws(() => roundAxial(0, NaN), /MapGeometry: r must be a finite number/);
});

test('axialToPixel matches documented formulas for both orientations', () => {
  assert.deepEqual([...ORIENTATIONS], ['pointy_top', 'flat_top']);
  const flat = axialToPixel(2, -1, 10, 'flat_top');
  assert.ok(Math.abs(flat.x - 30) < 1e-9);
  assert.ok(Math.abs(flat.y - 10 * ((SQRT3 / 2) * 2 + SQRT3 * -1)) < 1e-9);
  const pointy = axialToPixel(2, -1, 10, 'pointy_top');
  assert.ok(Math.abs(pointy.x - 10 * SQRT3 * (2 - 0.5)) < 1e-9);
  assert.ok(Math.abs(pointy.y - -15) < 1e-9);
  const defaulted = axialToPixel(1, 2, 10);
  assert.deepEqual(defaulted, axialToPixel(1, 2, 10, 'flat_top'));
  assert.throws(() => axialToPixel(0, 0, 0, 'flat_top'), /hexSize must be > 0/);
  assert.throws(() => axialToPixel(0, 0, 10, 'sideways'), /unsupported orientation "sideways"/);
});

test('pixelToAxial round-trips cell centers in both orientations', () => {
  for (const orientation of ORIENTATIONS) {
    for (const [q, r] of [[0, 0], [3, -2], [-4, 1], [7, 5]]) {
      const pixel = axialToPixel(q, r, 24, orientation);
      assert.deepEqual(pixelToAxial(pixel.x, pixel.y, 24, orientation), { q, r });
    }
  }
  assert.throws(() => pixelToAxial(0, 0, -1), /hexSize must be > 0/);
  assert.throws(() => pixelToAxial(NaN, 0, 10), /MapGeometry: x must be a finite number/);
});

test('cell keys build and parse canonically', () => {
  assert.equal(axialCellKey(0, 0), 'axial:0,0');
  assert.equal(axialCellKey(-3, 12), 'axial:-3,12');
  assert.throws(() => axialCellKey(1.5, 0), /axial cell key requires integer q,r/);
  const h3 = '8928308280fffff';
  assert.equal(h3CellKey(h3), `h3:${h3}`);
  assert.throws(() => h3CellKey('xyz'), /invalid H3 index "xyz"/);
  assert.deepEqual(parseCellKey('axial:-3,12'), { domain: 'axial', q: -3, r: 12 });
  assert.deepEqual(parseCellKey(`h3:${h3}`), { domain: 'h3', h3 });
  assert.throws(() => parseCellKey(42), /cell key must be a string, got number/);
  assert.throws(() => parseCellKey('axial:1.5,2'), /invalid cell key/);
  assert.throws(() => parseCellKey('hex:1,2'), /invalid cell key/);
});

test('resolveCellAxial handles q/r, cell_ref, cell_key, and H3 resolver', () => {
  const h3 = '8928308280fffff';
  const options = { h3ToAxial: (index) => ({ q: 4, r: -2, echo: index }) };
  assert.deepEqual(resolveCellAxial({ q: 2, r: 3 }), { q: 2, r: 3 });
  assert.deepEqual(resolveCellAxial({ cell_ref: { domain: 'axial', axial: { q: -1, r: 4 } } }), { q: -1, r: 4 });
  assert.deepEqual(resolveCellAxial({ cell_key: 'axial:5,-6' }), { q: 5, r: -6 });
  assert.deepEqual(resolveCellAxial({ cell_ref: { domain: 'h3', h3 } }, options), { q: 4, r: -2 });
  assert.deepEqual(resolveCellAxial({ cell_key: `h3:${h3}` }, options), { q: 4, r: -2 });
  assert.throws(() => resolveCellAxial({ cell_key: `h3:${h3}` }), /requires an explicit h3ToAxial resolver/);
  assert.throws(() => resolveCellAxial({ cell_key: `h3:${h3}` }, { h3ToAxial: () => null }), /h3ToAxial returned no coordinates/);
  assert.throws(() => resolveCellAxial({ cell_key: `h3:${h3}` }, { h3ToAxial: () => ({ q: Infinity, r: 0 }) }), /h3ToAxial\.q must be a finite number/);
  assert.throws(() => resolveCellAxial(null), /cell must be an object/);
  assert.throws(() => resolveCellAxial({ cell_ref: { domain: 'polar' } }), /unsupported cell_ref domain "polar"/);
  assert.throws(() => resolveCellAxial({ foo: 1 }), /cell does not contain q\/r, cell_ref, or cell_key/);
  assert.throws(() => resolveCellAxial({ q: 1 }), /cell\.r must be a finite number/);
});

test('hexCorners and cellBounds produce orientation-correct geometry', () => {
  const flatCorners = hexCorners(100, 50, 10, 'flat_top');
  assert.equal(flatCorners.length, 6);
  assert.ok(Math.abs(flatCorners[0].x - 110) < 1e-9);
  assert.ok(Math.abs(flatCorners[0].y - 50) < 1e-9);
  const pointyCorners = hexCorners(100, 50, 10, 'pointy_top');
  assert.ok(Math.abs(pointyCorners[0].x - (100 + 10 * Math.cos(Math.PI / 6))) < 1e-9);
  assert.ok(Math.abs(pointyCorners[0].y - 55) < 1e-9);

  const flatBounds = cellBounds({ q: 0, r: 0 }, 10, 'flat_top');
  assert.equal(flatBounds.width, 20);
  assert.ok(Math.abs(flatBounds.height - 20 * SQRT3 / 2) < 1e-9);
  assert.ok(Object.isFrozen(flatBounds));
  assert.ok(Object.isFrozen(flatBounds.center));
  const pointyBounds = cellBounds({ q: 1, r: 0 }, 10, 'pointy_top');
  assert.ok(Math.abs(pointyBounds.width - 10 * SQRT3) < 1e-9);
  assert.equal(pointyBounds.height, 20);
  assert.throws(() => cellBounds(null, 10), /cellBounds requires an axial \{q, r\} object/);
  assert.throws(() => cellBounds({ q: NaN, r: 0 }, 10), /axial\.q must be a finite number/);
});

test('cellKeyBounds and cellsBounds resolve H3 and reject empty input', () => {
  const h3 = '8928308280fffff';
  const options = { h3ToAxial: () => ({ q: 0, r: 0 }) };
  assert.deepEqual(
    cellKeyBounds(`h3:${h3}`, 10, 'flat_top', options),
    cellBounds({ q: 0, r: 0 }, 10, 'flat_top'),
  );
  const combined = cellsBounds(
    ['axial:0,0', { q: 1, r: 0 }, { cell_ref: { domain: 'axial', axial: { q: 2, r: 0 } } }],
    10,
    'flat_top',
  );
  const right = cellBounds({ q: 2, r: 0 }, 10, 'flat_top');
  const left = cellBounds({ q: 0, r: 0 }, 10, 'flat_top');
  assert.ok(Math.abs(combined.min_x - left.min_x) < 1e-9);
  assert.ok(Math.abs(combined.max_x - right.max_x) < 1e-9);
  assert.ok(Math.abs(combined.width - (right.max_x - left.min_x)) < 1e-9);
  assert.ok(Object.isFrozen(combined));
  assert.throws(() => cellsBounds([], 10), /cellsBounds requires a non-empty cell array/);
  assert.throws(() => cellsBounds(null, 10), /cellsBounds requires a non-empty cell array/);
});

test('fitBounds computes centered zoom with padding, rotation, and clamping', () => {
  const bounds = { min_x: 0, min_y: 0, max_x: 200, max_y: 100 };
  const fit = fitBounds(bounds, 1000, 600, 50);
  assert.deepEqual(fit.center, { x: 100, y: 50 });
  assert.equal(fit.zoom, 900 / 200);
  const rotated = fitBounds(bounds, 1000, 600, 0, { rotation_degrees: 90 });
  assert.ok(Math.abs(rotated.zoom - 600 / 200) < 1e-9);
  const clampedMin = fitBounds(bounds, 1000, 600, 0, { minZoom: 20 });
  assert.equal(clampedMin.zoom, 20);
  const clampedMax = fitBounds(bounds, 1000, 600, 0, { maxZoom: 2 });
  assert.equal(clampedMax.zoom, 2);
  assert.throws(() => fitBounds(null, 100, 100), /fitBounds requires a bounds object/);
  assert.throws(() => fitBounds(bounds, 1000, 600, -1), /padding must be >= 0/);
  assert.throws(() => fitBounds(bounds, 100, 100, 50), /padding 50 leaves no drawable area/);
  assert.throws(() => fitBounds({ min_x: 10, min_y: 0, max_x: 0, max_y: 10 }, 100, 100), /inverted bounds/);
  assert.throws(() => fitBounds({ min_x: 0, min_y: 0, max_x: 0, max_y: 10 }, 100, 100), /positive bounds extent/);
  assert.throws(() => fitBounds(bounds, 0, 100), /requires positive viewport size/);
  assert.throws(() => fitBounds(bounds, 100, 100, 0, { minZoom: 5, maxZoom: 2 }), /minZoom 5 exceeds maxZoom 2/);
  assert.throws(() => fitBounds(bounds, 100, 100, 0, { rotation_degrees: NaN }), /rotation_degrees must be a finite number/);
});
