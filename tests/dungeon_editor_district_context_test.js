const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { stripModuleSyntax } = require('./helpers/js-module');

globalThis.DungeonCrawlerPlacementTransform = {
  hexKey: (hex) => `${Number(hex.q)}:${Number(hex.r)}`,
};
const source = stripModuleSyntax(fs.readFileSync(
  path.resolve(__dirname, '../js/v2/editor/DungeonEditorShell.js'),
  'utf8',
));
const DungeonEditorShell = new Function(
  `${source}\nreturn DungeonEditorShell;`,
)();

function makeShell() {
  const shell = Object.create(DungeonEditorShell.prototype);
  shell.settings = {};
  shell.urls = { districtContext: '/api/drafts/{draft_id}/district-context' };
  shell.model = {
    kind: 'district',
    draft_id: 'draft-primary',
    metadata: { world_id: 'world-1', level_id: 0 },
    base_hexes: [{ q: 0, r: 0, terrain_type: 'wall', elevation_ft: 0 }],
    occupancy: { '0:0': [] },
  };
  shell._dom = {
    districtContext: {},
    districtContextSummary: {},
    districtContextList: {},
    districtContextRetry: {},
  };
  shell._renderDistrictContext = () => {};
  shell._emitMap = () => {};
  shell._districtContext = null;
  shell._districtContextKey = '';
  shell._districtContextRequest = 0;
  shell._districtContextLoading = false;
  shell._districtContextError = '';
  shell._districtContextVisible = null;
  return shell;
}

async function run() {
  const shell = makeShell();
  let resolveRequest;
  const requested = [];
  shell._getJson = (url) => {
    requested.push(url);
    return new Promise((resolve) => {
      resolveRequest = resolve;
    });
  };

  shell._prepareDistrictContext(shell.model);
  assert.equal(requested.length, 1);
  assert.equal(requested[0], '/api/drafts/draft-primary/district-context');
  assert.equal(shell._districtContextLoading, true);

  resolveRequest({
    data: {
      contexts: [
        { dungeon_id: 'north', name: 'North', color: '#f59e0b', base_hexes: [{ q: 1, r: 0 }] },
        { dungeon_id: 'south', name: 'South', color: '#38bdf8', base_hexes: [{ q: 0, r: 1 }] },
        { dungeon_id: 'broken', name: 'Broken', color: '#a78bfa', base_hexes: [], error: 'district_origin_missing' },
      ],
    },
  });
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(shell._districtContextLoading, false);
  assert.deepEqual(
    Array.from(shell._districtContextVisible).sort(),
    ['north', 'south'],
    'only available context layers are enabled by default',
  );
  assert.deepEqual(
    shell._visibleDistrictContexts().map((context) => context.dungeon_id),
    ['north', 'south'],
  );

  shell._districtContextVisible.delete('north');
  assert.deepEqual(
    shell._visibleDistrictContexts().map((context) => context.dungeon_id),
    ['south'],
  );

  assert.equal(shell._isDistrictContextHex({ q: 0, r: 1 }), true);
  assert.equal(shell._isDistrictContextHex({ q: 0, r: 0 }), false, 'primary base hex is editable');
  shell.model.occupancy['1:1'] = ['room-1'];
  assert.equal(shell._isDistrictContextHex({ q: 1, r: 1 }), false, 'owned hexes are not context');

  let rejectRequest;
  const nextShell = makeShell();
  nextShell._getJson = () => new Promise((_, reject) => {
    rejectRequest = reject;
  });
  nextShell._prepareDistrictContext(nextShell.model);
  rejectRequest(new Error('network down'));
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(nextShell._districtContextLoading, false);
  assert.equal(nextShell._districtContextError, 'network down');
  assert.deepEqual(nextShell._visibleDistrictContexts(), []);

  const source = fs.readFileSync(
    path.join(__dirname, '../js/v2/editor/DungeonEditorShell.js'),
    'utf8',
  );
  assert.match(source, /readOnly:\s*true/, 'context layers must be marked read-only');
  assert.match(source, /projection\.placements\s*=\s*\[\.\.\.contextLayers,\s*\.\.\.projection\.placements\]/);
  assert.match(source, /_prepareDistrictContext\(model\);/);

  await verifyReadOnlyContextLayerRendering();
  console.log('dungeon editor district context test passed');
}

async function verifyReadOnlyContextLayerRendering() {
  class FakeGraphics {
    beginFill() {}
    lineStyle() {}
    drawRoundedRect() {}
    drawPolygon() {}
    endFill() {}
    moveTo() {}
    lineTo() {}
  }
  class FakeText {
    constructor(text) {
      this.text = text;
      this.width = 40;
      this.height = 12;
      this.anchor = { set() {} };
    }
  }
  class FakeContainer {
    constructor() {
      this.children = [];
      this.scale = { x: 1 };
      this.eventMode = 'none';
      this.position = { set() {} };
    }
    addChild(child) {
      this.children.push(child);
    }
    sortChildren() {}
  }
  global.window = { PIXI: { Graphics: FakeGraphics, Text: FakeText, Container: FakeContainer } };
  global.PIXI = global.window.PIXI;

  const canvasSource = fs.readFileSync(
    path.join(__dirname, '../js/v2/canvas/HexCanvas.js'),
    'utf8',
  );
  const moduleUrl = `data:text/javascript;base64,${Buffer.from(canvasSource).toString('base64')}`;
  const { HexCanvas } = await import(moduleUrl);
  const canvas = new HexCanvas(null, null, { hexSize: 24 });
  canvas.hexContainer = new FakeContainer();
  canvas.propsContainer = new FakeContainer();
  canvas.elevationVisualOffset = () => 0;
  canvas._scaleMapRoomLabels = () => {};
  const drawnPlacementIds = [];
  canvas._createHex = (q, r, size, style, mapHex) => {
    drawnPlacementIds.push(mapHex.placement_id);
    return {};
  };
  canvas._renderMapAggregate({
    placements: [
      {
        placementId: 'district-context:north',
        baseLayer: false,
        readOnly: true,
        displayLabel: 'North district',
        tint: 0xf59e0b,
        hexes: [{ q: 2, r: 0, terrain_type: 'floor', elevation_ft: 0 }],
      },
      {
        placementId: null,
        baseLayer: true,
        displayLabel: 'Wall',
        hexes: [{ q: 0, r: 0, terrain_type: 'wall', elevation_ft: 0 }],
      },
    ],
    occupancy: {},
    links: [],
    ports: [],
    objects: [],
  }, 24);

  const labels = canvas.propsContainer.children.filter((child) => child.name === 'mapRoomLabel');
  assert.equal(labels.length, 1, 'read-only context layer must not draw a map room label');
  assert.equal(labels[0].children[1].text, 'Wall');
  assert.deepEqual(
    drawnPlacementIds,
    ['district-context:north', null],
    'primary base layer draws after context layers so it stays in front',
  );
}

run().catch((error) => {
  console.error(error);
  process.exit(1);
});
