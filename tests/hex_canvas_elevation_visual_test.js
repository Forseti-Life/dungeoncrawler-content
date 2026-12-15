const assert = require('assert');
const fs = require('fs');
const path = require('path');

class Graphics {
  constructor() {
    this.polygons = [];
    this.children = [];
  }

  beginFill() {}

  lineStyle() {}

  drawPolygon(points) {
    this.polygons.push(Array.from(points).flat());
  }

  moveTo() {}

  lineTo() {}

  closePath() {}

  endFill() {}

  on() {}

  addChild(child) {
    this.children.push(child);
  }
}

global.window = {
  PIXI: { Graphics },
};
global.PIXI = window.PIXI;

(async () => {
  const source = fs.readFileSync(
    path.join(__dirname, '../js/v2/canvas/HexCanvas.js'),
    'utf8',
  );
  const moduleUrl = `data:text/javascript;base64,${Buffer.from(source).toString('base64')}`;
  const { HexCanvas } = await import(moduleUrl);
  const canvas = new HexCanvas(null, null, { hexSize: 32 });

  assert.strictEqual(canvas.elevationVisualOffset(20), -15);
  assert.strictEqual(canvas.elevationVisualOffset(-20), 15);
  assert.strictEqual(canvas.elevationVisualOffset(200), -15);
  assert.strictEqual(canvas.elevationVisualOffset(-50), 15);

  canvas._hexVisualOffsets.set('2:1', -15);
  const visualPosition = canvas.hexVisualPosition(2, 1);
  assert.strictEqual(visualPosition.x, 96);
  assert.ok(Math.abs(visualPosition.y - (32 * Math.sqrt(3) * 2 - 15)) < 1e-9);

  canvas.hexContainer = {
    children: [{
      hexData: { q: 0, r: 0 },
      x: 0,
      y: -15,
      visualElevationOffset: -15,
    }],
  };
  assert.strictEqual(canvas.pixelToAxial(32, -15).q, 1);
  assert.deepStrictEqual(canvas.pixelToVisualAxial(32, -15), { q: 0, r: 0 });

  canvas.hexContainer = {
    children: [],
    addChild(hex) {
      this.children.push(hex);
    },
  };
  canvas.propsContainer = null;
  const hex = canvas._createHex(0, 0, 32, {
    fillColor: 0x64748b,
    fillAlpha: 1,
    lineColor: 0x1e293b,
    lineAlpha: 1,
    lineWidth: 1,
    showCoordinates: false,
  }, { q: 0, r: 0, elevation_ft: 200 });

  assert.strictEqual(hex.y, -15);
  assert.strictEqual(hex.visualElevationOffset, -15);
  assert.ok(hex.polygons.length > 1, 'draws side faces before the top face');
  assert.ok(
    hex.polygons.every((polygon) => polygon.every(Number.isFinite)),
    'all generated polygon points are finite',
  );
  assert.strictEqual(canvas.getHexVisualOffset(0, 0), -15);

  const tokenRendererSource = fs.readFileSync(
    path.join(__dirname, '../js/v2/canvas/HexTokenRenderer.js'),
    'utf8',
  );
  const roomEditorSource = fs.readFileSync(
    path.join(__dirname, '../js/v2/editor/RoomEditorShell.js'),
    'utf8',
  );
  const projectionSource = fs.readFileSync(
    path.join(__dirname, '../js/v2/editor/DungeonMapProjection.js'),
    'utf8',
  );
  assert.ok(tokenRendererSource.includes('hexCanvas.hexVisualPosition(pos.q, pos.r, hexSize)'));
  assert.ok(roomEditorSource.includes('this._hexVisualPosition('));
  assert.ok(projectionSource.includes('elevation_ft: Number(roomHex?.elevation_ft || 0)'));

  console.log('hex canvas elevation visual contract passed');
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
