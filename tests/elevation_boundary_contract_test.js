const assert = require('assert');
const fs = require('fs');
const path = require('path');

const canvas = fs.readFileSync(
  path.join(__dirname, '../js/v2/canvas/HexCanvas.js'),
  'utf8'
);
const resolver = fs.readFileSync(
  path.join(__dirname, '../src/Service/MovementResolverService.php'),
  'utf8'
);

assert(canvas.includes('_renderH3ElevationBoundaries(mapVisualState, renderedCells, hexSize);'));
assert(canvas.includes('[1, 0],'));
assert(canvas.includes('[-1, 1],'));
assert(canvas.includes('${roomId}:${Number(hex.q)}:${Number(hex.r)}'));
assert(canvas.includes('0xef4444'));
assert(canvas.includes('Math.abs(neighborElevation - fromElevation) < 10'));
assert(resolver.includes('abs($nextElevation - $currentElevation) > 5'));
assert(resolver.includes("block_elevation_threshold_cells"));
assert(resolver.includes("abs($nextElevation) >= 10.0"));
assert(resolver.includes("allow_target_elevation_transition"));
assert(resolver.includes('non-traversable elevation border'));

console.log('elevation boundary contract passed');
