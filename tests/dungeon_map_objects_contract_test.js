'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

require(path.join(root, 'js/v2/editor/placementTransform.js'));
const transform = globalThis.DungeonCrawlerPlacementTransform;

class Graphics {
  constructor() {
    this.polygons = [];
    this.circles = [];
    this.children = [];
    this.name = '';
  }
  beginFill() {}
  lineStyle() {}
  drawPolygon(points) { this.polygons.push(Array.from(points).flat()); }
  drawCircle(x, y, radius) { this.circles.push({ x, y, radius }); }
  drawRoundedRect() {}
  moveTo() {}
  lineTo() {}
  closePath() {}
  endFill() {}
  on() {}
  addChild(child) { this.children.push(child); }
}

class Container {
  constructor() {
    this.children = [];
    this.position = { set(x, y) { this.x = x; this.y = y; }, x: 0, y: 0 };
    this.scale = { x: 1, y: 1, set(x, y) { this.x = x; this.y = y; } };
    this.name = '';
  }
  addChild(child) { this.children.push(child); }
}

class Text extends Container {
  constructor(text) {
    super();
    this.text = text;
    this.anchor = { set() {} };
  }
}

class Circle {
  constructor(x, y, radius) { this.x = x; this.y = y; this.radius = radius; }
}

const PIXI = { Graphics, Container, Text, Circle };
global.window = { PIXI };
global.PIXI = PIXI;

(async () => {
  const projectionSource = read('js/v2/editor/DungeonMapProjection.js')
    .replace(/^import ['"]\.\/placementTransform\.js[^'"]*['"];\s*$/m, '');
  const projectionUrl = `data:text/javascript;base64,${Buffer.from(projectionSource).toString('base64')}`;
  const { projectDungeonMap } = await import(projectionUrl);

  const model = {
    port_links: [],
    placements: [{
      placement_id: '83d3e2be-16dc-461f-b453-5e361559755e',
      resolved: true,
      origin: { q: 19, r: -2 },
      rotation_steps: 0,
      label: 'Eastern Rock Chamber',
      room: {
        name: 'Eastern Rock Chamber',
        hexes: [
          { q: 0, r: 0 },
          { q: 2, r: 2, elevation_ft: 5 },
          { q: 3, r: 1 },
        ],
        ports: [],
        objects: [
          {
            instance_id: '7dee970d-fbcb-4b0a-84b3-ce071a204d06',
            family: 'trap',
            definition_id: '61d7eb57-29cf-4483-aa4b-46e681f46827',
            name: 'Simple Arrow Trap',
            anchor_hex: { q: 2, r: 2 },
            footprint: [{ q: 0, r: 0 }],
            facing: 0,
          },
          {
            instance_id: 'eb7677e1-d23e-4fd1-93ee-12be505d9a61',
            family: 'obstacle',
            definition_id: 'acid_spill',
            name: 'Acid Spill',
            anchor_hex: { q: 3, r: 1 },
            footprint: [{ q: 0, r: 0 }],
            facing: 2,
          },
        ],
      },
    }],
  };

  const projection = projectDungeonMap(model);
  assert.strictEqual(projection.objects.length, 2);
  const trap = projection.objects[0];
  const acid = projection.objects[1];
  assert.deepStrictEqual({ q: trap.q, r: trap.r }, { q: 21, r: 0 });
  assert.deepStrictEqual({ q: acid.q, r: acid.r }, { q: 22, r: -1 });
  assert.strictEqual(trap.family, 'trap');
  assert.strictEqual(trap.name, 'Simple Arrow Trap');
  assert.strictEqual(trap.elevation_ft, 5);
  assert.deepStrictEqual(trap.hexes, [{ q: 21, r: 0, elevation_ft: 5 }]);
  assert.strictEqual(acid.facing, 2);
  assert.strictEqual(acid.hexes[0].elevation_ft, 0);

  const rotated = projectDungeonMap({
    port_links: [],
    placements: [{
      ...model.placements[0],
      rotation_steps: 1,
      room: {
        ...model.placements[0].room,
        hexes: [
          { q: 0, r: 0 },
          transform.toLevel({ q: 2, r: 2 }, { origin: { q: 0, r: 0 }, rotation_steps: 1 }),
        ],
      },
    }],
  });
  const expectedRotated = transform.toLevel(
    { q: 2, r: 2 },
    { origin: { q: 19, r: -2 }, rotation_steps: 1 },
  );
  assert.deepStrictEqual(
    { q: rotated.objects[0].q, r: rotated.objects[0].r },
    expectedRotated,
    'room object anchor follows the placement transform into level space',
  );

  const sourceModel = read('src/Service/DungeonEditorService.php');
  assert.ok(sourceModel.includes("'objects' => $this->roomObjects($room)"), 'read model exposes room objects');
  const dungeonShell = read('js/v2/editor/DungeonEditorShell.js');
  const roomShell = read('js/v2/editor/RoomEditorShell.js');
  assert.ok(dungeonShell.includes('objects: projection.objects'), 'Dungeon Editor maps room objects');
  assert.ok(roomShell.includes('objects: projection.objects'), 'Room Editor district map maps room objects');

  const canvasSource = read('js/v2/canvas/HexCanvas.js')
    .replace(/^import .*$/gm, '');
  const canvasUrl = `data:text/javascript;base64,${Buffer.from(canvasSource).toString('base64')}`;
  const { HexCanvas } = await import(canvasUrl);
  const canvas = new HexCanvas(null, null, { hexSize: 24 });
  canvas.hexContainer = { children: [], sortChildren() {}, addChild(child) { this.children.push(child); } };
  canvas.propsContainer = new Container();
  canvas._hexVisualOffsets = new Map();
  canvas._renderMapAggregate({
    placements: [{
      placementId: 'p1',
      displayLabel: 'Eastern Rock Chamber',
      hexes: [{ q: 21, r: 0, elevation_ft: 5 }, { q: 22, r: -1 }],
    }],
    ports: [],
    links: [],
    occupancy: {},
    objects: [
      trap,
      {
        ...acid,
        hexes: [
          { q: 22, r: -1, elevation_ft: 0 },
          { q: 23, r: -1, elevation_ft: 0 },
        ],
      },
    ],
  }, 24);
  const tokens = canvas.propsContainer.children.filter((child) => child.name === 'mapObjectToken');
  assert.strictEqual(tokens.length, 2);
  const single = tokens[0];
  assert.strictEqual(single.children[1].text, 'T');
  const expectedCenter = canvas.axialToPixel(21, 0, 24);
  assert.strictEqual(single.position.x, expectedCenter.x);
  assert.strictEqual(single.position.y, expectedCenter.y + canvas.elevationVisualOffset(5));
  const multi = tokens[1];
  assert.ok(multi.polygons.length >= 2, 'multi-hex room object fills each footprint hex');

  console.log('dungeon map objects contract passed');
})().catch((error) => {
  console.error(error);
  process.exit(1);
});
