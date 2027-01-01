const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
  path.resolve(__dirname, '../js/v2/canvas/HexCanvas.js'),
  'utf8',
);
const HexCanvas = new Function(
  `${source.replace('export class HexCanvas', 'class HexCanvas')}; return HexCanvas;`,
)();
const gameShellSource = fs.readFileSync(
  path.resolve(__dirname, '../js/v2/GameShell.js'),
  'utf8',
);
const normalizeCellStart = gameShellSource.indexOf('  _normalizeMovementCell(cell, q, r) {');
const normalizeCellEnd = gameShellSource.indexOf('\n  _movementSurfaceCell(', normalizeCellStart);
const hasLosStart = gameShellSource.indexOf('  hasLineOfSight(fromQ, fromR, toQ, toR) {');
const hasLosEnd = gameShellSource.indexOf('\n  getHostileTargets(', hasLosStart);
const FullDistrictLosShell = new Function(`
  return class {
    ${gameShellSource.slice(normalizeCellStart, normalizeCellEnd)}
    ${gameShellSource.slice(hasLosStart, hasLosEnd)}
  };
`)();

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed += 1;
    console.log(`  ✓ ${message}`);
  } else {
    failed += 1;
    console.error(`  ✗ ${message}`);
  }
}

class Text {
  constructor(text) {
    this.text = text;
    this.anchor = { set() {} };
  }
}

{
  const canvas = Object.create(HexCanvas.prototype);
  canvas._renderedRoomCellPositions = new Map();
  canvas.currentRoomId = 'viewed';
  canvas.propsContainer = { addChild: () => {} };
  canvas.hexContainer = { addChild: () => {} };
  canvas.axialToPixel = (q, r) => ({ x: q * 10, y: r * 10 });
  canvas._createHex = () => {};
  canvas._resolveTerrainHexStyle = () => ({ fillAlpha: 1, lineAlpha: 1 });
  canvas._renderSourceMap = () => {};
  canvas._renderH3TacticalConnections = () => {};
  canvas._renderH3ElevationBoundaries = () => {};
  canvas._renderH3TacticalScope({
    map_meta: {
      active_room_id: 'actor-room',
      h3_scope: {
        h3_index_res14: 'actor-a',
        viewed_room_id: 'viewed',
      },
    },
    topology: {
      rooms: {
        viewed: {
          hexes: [
            { hex_id: 'shared-a', q: 0, r: 0, h3_tactical_q: 10, h3_tactical_r: 20, blocks_sight: false, objects: [] },
            { hex_id: 'shared-b', q: 1, r: 0, h3_tactical_q: 11, h3_tactical_r: 20, blocks_sight: true, objects: [{ object_id: 'wall', blocks_sight: true }] },
            { hex_id: 'shared-c', q: 2, r: 0, h3_tactical_q: 12, h3_tactical_r: 20, blocks_sight: false, objects: [] },
          ],
        },
        'actor-room': {
          hexes: [
            { hex_id: 'shared-a', q: 0, r: 0, h3_tactical_q: 10, h3_tactical_r: 20, blocks_sight: false, objects: [] },
            { hex_id: 'shared-b', q: 1, r: 0, h3_tactical_q: 11, h3_tactical_r: 20, blocks_sight: false, objects: [] },
            { hex_id: 'shared-c', q: 2, r: 0, h3_tactical_q: 12, h3_tactical_r: 20, blocks_sight: false, objects: [] },
          ],
        },
      },
      connections: [],
    },
    occupants: { entities: [] },
  }, 30, 1);
  assert(
    canvas.getTacticalRoomHex(1, 0)?.blocks_sight === true,
    'viewed-layer cell data wins same-H14 collisions for LOS',
  );
}

{
  const renderedCells = new Map([
    ['0:0', { h3_index_res14: 'actor', elevation_ft: 0, terrain_type: 'floor' }],
    ['1:0', { h3_index_res14: 'wall', elevation_ft: 0, blocks_sight: true, terrain_type: 'floor' }],
    ['2:0', { h3_index_res14: 'target', elevation_ft: 0, terrain_type: 'floor' }],
  ]);
  const actorSurface = { h14: 'actor', worldId: 'world', levelId: 0 };
  const losShell = new FullDistrictLosShell();
  losShell.canvas = {
    app: {
      currentMapVisualState: { map_meta: { h3_scope: { full_district: true, level_id: 0 } } },
      getTacticalRoomHex: (q, r) => renderedCells.get(`${q}:${r}`) || null,
    },
  };
  losShell.getAxialLine = () => [{ q: 0, r: 0 }, { q: 1, r: 0 }, { q: 2, r: 0 }];
  losShell.findLaunchPlayerEntity = () => ({ id: 'actor' });
  losShell._actorMovementSurfaceNode = () => actorSurface;
  losShell._movementSurfaceIndex = {
    byCoord: new Map([
      ['1:0', [{ h14: 'alternate-wall', worldId: 'world', levelId: -1 }]],
      ['2:0', [{ h14: 'alternate-target', worldId: 'world', levelId: -1 }]],
    ]),
  };
  losShell._movementSurfaceCell = () => ({
    passable: true,
    blocksSight: false,
    elevationFt: 0,
  });
  assert(
    losShell.hasLineOfSight(0, 0, 2, 0) === false,
    'full-district LOS cannot bypass a viewed-layer blocker through another movement surface',
  );
  renderedCells.set('1:0', { h3_index_res14: 'clear', elevation_ft: 0, terrain_type: 'floor' });
  assert(losShell.hasLineOfSight(0, 0, 2, 0) === true,
    'full-district LOS continues through clear loaded cells without a range cap');
  renderedCells.delete('1:0');
  assert(losShell.hasLineOfSight(0, 0, 2, 0) === false,
    'full-district LOS stops at the first unloaded tactical cell');
}

const pointerHandlers = {};
class Graphics {
  constructor() {
    this.commands = [];
  }
  lineStyle(...args) { this.commands.push(['lineStyle', ...args]); }
  moveTo(...args) { this.commands.push(['moveTo', ...args]); }
  lineTo(...args) { this.commands.push(['lineTo', ...args]); }
  endFill() {}
  on(name, callback) {
    pointerHandlers[name] = callback;
  }
}

global.PIXI = { Graphics, Text };

console.log('\n=== H3 resolution canvas ===');

{
  const canvas = Object.create(HexCanvas.prototype);
  const rendered = [];
  const labels = [];
  canvas.propsContainer = { addChild: (label) => labels.push(label) };
  canvas.axialToPixel = (q, r) => ({ x: q * 10, y: r * 10 });
  canvas._createHex = (q, r, size, style, hex) => rendered.push({ q, r, hex });
  canvas.currentDisplayResolution = 9;
  canvas._renderH3DistrictView({
    topology: {
      rooms: {
        north: {
          hexes: [{
            q: 1,
            r: 0,
            h3_index_res9: '8928308280fffff',
            h3_local_q: 0,
            h3_local_r: 0,
            objects: [{ object_instance_id: 'gate-1', label: 'Gate' }],
          }],
        },
        south: {
          hexes: [{
            q: 2,
            r: 0,
            h3_index_res9: '8928308280fffff',
            h3_local_q: 0,
            h3_local_r: 0,
            objects: [
              { object_instance_id: 'chest-1', label: 'Chest' },
              { object_instance_id: 'gate-1', label: 'Gate' },
            ],
          }],
        },
        fogged: {
          hexes: [{
            q: 4,
            r: 0,
            h3_index_res9: '8928308280fffff',
            h3_local_q: 0,
            h3_local_r: 0,
            is_visible: false,
            is_discovered: true,
            objects: [{ object_instance_id: 'hidden-cache', label: 'Hidden Cache' }],
          }],
        },
      },
    },
    occupants: {
      party: [
        { occupant_id: 'hero-1', room_id: 'north', placement: { q: 1, r: 0 }, label: 'Hero' },
        { occupant_id: 'guide-1', room_id: 'south', placement: { q: 2, r: 0 }, label: 'Guide' },
      ],
      entities: [
        { occupant_id: 'hero-1', room_id: 'north', placement: { q: 1, r: 0 }, label: 'Hero duplicate' },
      ],
    },
  }, 30);

  assert(rendered.length === 1, 'groups scoped room cells by their native r9 H3 ID');
  assert(rendered[0].hex.q === 0 && rendered[0].hex.r === 0, 'uses server-provided H3-local view coordinates');
  assert(rendered[0].hex.objects.length === 2, 'retains visible placed objects in the district group');
  assert(!rendered[0].hex.objects.some((object) => object.object_instance_id === 'hidden-cache'), 'does not reveal objects on hidden cells');
  assert(rendered[0].hex.district_actors.join(',') === 'Hero,Guide', 'retains each visible actor in the district group');
  assert(labels.length === 1 && labels[0].text === 'Hero, Guide', 'shows actors individually in the coarse map view');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  canvas._renderedRoomCellPositions = new Map();
  const rendered = [];
  canvas.currentRoomId = 'viewed';
  canvas.propsContainer = { addChild: () => {} };
  canvas.hexContainer = { addChild: () => {} };
  canvas.axialToPixel = (q, r) => ({ x: q * 10, y: r * 10 });
  canvas._createHex = (q, r, size, style, hex) => rendered.push({ q, r, style, hex });
  canvas._resolveTerrainHexStyle = () => ({ fillAlpha: 1, lineAlpha: 1 });
  canvas._renderSourceMap = () => {};
  canvas._renderH3TacticalScope({
    map_meta: {
      active_room_id: 'actor-room',
      h3_scope: {
        h3_index_res14: 'actor-cell-not-in-view',
        viewed_room_id: 'viewed',
        viewed_level_id: -1,
      },
    },
    topology: {
      rooms: {
        viewed: {
          hexes: [
            { hex_id: 'viewed-a', level_id: -1, q: 0, r: 0, h3_tactical_q: 10, h3_tactical_r: 20, objects: [] },
            { hex_id: 'viewed-b', level_id: -1, q: 1, r: 0, h3_tactical_q: 10, h3_tactical_r: 21, objects: [] },
          ],
        },
        'actor-room': {
          hexes: [
            { hex_id: 'stale-upper', level_id: 0, q: 0, r: 0, h3_tactical_q: 10, h3_tactical_r: 20, objects: [] },
          ],
        },
      },
      connections: [],
    },
    occupants: { entities: [] },
  }, 30, 1);
  assert(rendered.length === 2
    && rendered.every(({ hex }) => hex.level_id === -1),
  'view-only layer excludes stale actor-level rooms while retaining actor authority');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  canvas._renderedRoomCellPositions = new Map();
  const rendered = [];
  const labels = [];
  const overlays = [];
  let sourceMapRenders = 0;
  canvas.currentRoomId = 'active';
  canvas.currentRoom = {
    hexes: [
      { q: 0, r: 0 },
      { q: 1, r: 0 },
      { q: 0, r: 1 },
      { q: 1, r: 1 },
    ],
    source_map: { alignment: {} },
  };
  canvas.propsContainer = { addChild: (label) => labels.push(label) };
  canvas.hexContainer = { addChild: (overlay) => overlays.push(overlay) };
  canvas.axialToPixel = (q, r) => ({ x: q * 10, y: r * 10 });
  canvas._createHex = (q, r, size, style, hex) => rendered.push({ q, r, style, hex });
  canvas._resolveTerrainHexStyle = () => ({ fillAlpha: 1, lineAlpha: 1 });
  canvas._renderSourceMap = () => { sourceMapRenders += 1; };
  canvas._renderH3TacticalScope({
    map_meta: {
      active_room_id: 'active',
      h3_scope: { h3_index_res14: 'actor-cell' },
    },
    topology: {
      rooms: {
        active: {
          hexes: [
            { hex_id: 'actor-cell', q: 0, r: 0, h3_tactical_q: 0, h3_tactical_r: 0, objects: [] },
            { hex_id: 'active-east', q: 1, r: 0, h3_tactical_q: 0, h3_tactical_r: 1, objects: [] },
            { hex_id: 'active-south', q: 0, r: 1, h3_tactical_q: -1, h3_tactical_r: 1, objects: [] },
          ],
        },
        neighbor: {
          hexes: [{
            hex_id: 'neighbor-cell',
            q: 0,
            r: 0,
            level_q: 5,
            level_r: 7,
            h3_tactical_q: 2,
            h3_tactical_r: 0,
            objects: [{ object_instance_id: 'neighbor-object' }],
          }],
        },
        fogged: {
          hexes: [{
            hex_id: 'hidden-cell',
            q: 0,
            r: 0,
            level_q: 5,
            level_r: 7,
            h3_tactical_q: 3,
            h3_tactical_r: 0,
            is_visible: false,
            is_discovered: true,
            objects: [{ object_instance_id: 'hidden-object' }],
          }],
        },
      },
      connections: [
        {
          connection_id: 'visible-door',
          from_room_id: 'active',
          to_room_id: 'neighbor',
          from: { room_id: 'active', q: 1, r: 0 },
          to: { room_id: 'neighbor', q: 0, r: 0 },
          is_discovered: true,
          is_passable: true,
        },
        {
          connection_id: 'hidden-door',
          from_room_id: 'active',
          to_room_id: 'fogged',
          from: { room_id: 'active', q: 0, r: 0 },
          to: { room_id: 'fogged', q: 0, r: 0 },
          is_discovered: true,
          is_passable: true,
        },
      ],
    },
    occupants: {
      entities: [{
        occupant_id: 'neighbor-actor',
        room_id: 'neighbor',
        placement: { q: 0, r: 0 },
        label: 'Neighbor Actor',
        visible: true,
      }],
    },
  }, 30, 1);

  const activeCell = rendered.find(({ hex }) => hex.hex_id === 'active-east');
  const neighborCell = rendered.find(({ hex }) => hex.hex_id === 'neighbor-cell');
  const hiddenCell = rendered.find(({ hex }) => hex.hex_id === 'hidden-cell');
  assert(rendered.length === 5, 'renders all server-scoped tactical cells across rooms');
  assert(activeCell.q === 1 && activeCell.r === 0, 'preserves active-room tactical coordinates');
  assert(neighborCell.q === 2 && neighborCell.r === -2, 'transforms neighboring cells into the active room frame');
  assert(neighborCell.hex.h3_scope_passive === true, 'marks neighboring-room tactical cells as context only');
  assert(neighborCell.style.fillAlpha === 1 && neighborCell.style.lineAlpha === 1, 'neighboring district cells render without a visibility seam');
  assert(neighborCell.hex.objects[0].object_instance_id === 'neighbor-object', 'retains placed objects in neighboring scoped cells');
  assert(hiddenCell.hex.objects.length === 0, 'hides objects on cells that are not currently visible');
  assert(labels.length === 1 && labels[0].text === 'Neighbor Actor', 'shows visible actors in neighboring scoped rooms');
  assert(sourceMapRenders === 0, 'does not draw a full-room source map outside the loaded H3 scope');
  assert(overlays.length === 1 && overlays[0].commands.filter(([kind]) => kind === 'lineTo').length === 1, 'draws only connectors with visible scoped endpoints');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  let renderedTacticalScope = false;
  const emptyLayer = { removeChildren: () => [], children: [] };
  canvas.hexContainer = emptyLayer;
  canvas.gridContainer = emptyLayer;
  canvas.backgroundContainer = emptyLayer;
  canvas.propsContainer = emptyLayer;
  canvas._hexVisualOffsets = new Map();
  canvas._hexFades = new Map();
  canvas.currentMap = null;
  canvas.currentDisplayResolution = 14;
  canvas.currentMapVisualState = { map_meta: { h3_scope: {} } };
  canvas.config = { hexSize: 30, gridWidth: 20, gridHeight: 20 };
  canvas._hideHexHoverInfo = () => {};
  canvas._renderH3TacticalScope = () => { renderedTacticalScope = true; };

  canvas.generateHexGrid();
  assert(renderedTacticalScope, 'routes native r14 maps through the multi-room scoped renderer');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  let clearedChildren = 0;
  let renderedHexes = 0;
  const layer = {
    children: [],
    removeChildren() {
      clearedChildren += 1;
      return [];
    },
  };
  canvas.backgroundContainer = layer;
  canvas.hexContainer = layer;
  canvas.gridContainer = layer;
  canvas.propsContainer = layer;
  canvas._hexVisualOffsets = new Map();
  canvas._hexFades = new Map();
  canvas.currentMap = null;
  canvas.currentRoom = { hexes: [{ q: 0, r: 0 }] };
  canvas.currentDisplayResolution = 14;
  canvas.currentMapVisualState = { map_meta: { h3_scope: {} } };
  canvas.nativeScopeRefreshPending = true;
  canvas.config = { hexSize: 30, gridWidth: 20, gridHeight: 20 };
  canvas._hideHexHoverInfo = () => {};
  canvas._createHex = () => { renderedHexes += 1; };
  canvas._renderH3TacticalScope = () => { renderedHexes += 1; };
  const existingHex = { id: 'existing-map-cell' };
  layer.children.push(existingHex);

  canvas.generateHexGrid();
  assert(clearedChildren === 0 && canvas.hexContainer.children.includes(existingHex), 'preserves the last accepted map while native scope refresh is pending');
  assert(renderedHexes === 0, 'does not render stale H3 data or legacy room fallback while pending');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  const layers = [
    { visible: true },
    { visible: true },
    { visible: true },
    { visible: true },
  ];
  let redraws = 0;
  [canvas.objectContainer, canvas.fxContainer, canvas.uiContainer, canvas.interactionContainer] = layers;
  canvas.generateHexGrid = () => { redraws += 1; };

  canvas._setNativeScopeRefreshPending(true);
  assert(layers.every((layer) => layer.visible === true), 'keeps scene layers interactive while scope data is pending');
  canvas._setNativeScopeRefreshPending(false);
  assert(layers.every((layer) => layer.visible === true), 'restores map layers after scope acceptance');
  assert(redraws === 2, 'redraws on both pending and accepted lifecycle transitions');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  const localCells = [[0, 0], [1, 0], [0, 1], [-1, 1]];
  for (let steps = 0; steps < 6; steps += 1) {
    const activeHexes = localCells.map(([q, r], index) => {
      const level = canvas._rotateH3Axial(q, r, steps);
      return {
        q,
        r,
        h3_tactical_q: level.q + 13,
        h3_tactical_r: level.r - 8,
        hex_id: `cell-${steps}-${index}`,
      };
    });
    assert(
      canvas._resolveH3LevelRotation(activeHexes) === steps,
      `recovers canonical room rotation ${steps} for scoped rendering`,
    );
  }
}

{
  const canvas = Object.create(HexCanvas.prototype);
  const emitted = [];
  canvas.currentDisplayResolution = 9;
  canvas.bus = { emit: (name, payload) => emitted.push({ name, payload }) };
  canvas.config = { showCoordinates: false };
  canvas.hexContainer = { addChild() {} };
  canvas.gridContainer = { addChild() {} };
  canvas._hexVisualOffsets = new Map();
  canvas._beginHexFill = () => {};
  canvas._drawHexShape = () => {};
  canvas._renderHexAttributeIndicators = () => {};
  canvas.axialToPixel = () => ({ x: 0, y: 0 });

  const hex = canvas._createHex(0, 0, 30, null, { h3_index_res9: '8928308280fffff' });
  pointerHandlers.pointerdown({ data: { button: 0 } });

  assert(hex.roomHexData.h3_index_res9 === '8928308280fffff', 'keeps native r9 identity on rendered cells');
  assert(emitted.length === 1 && emitted[0].name === 'canvas:district-selected', 'district clicks do not emit tactical hex movement selections');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  canvas.currentDisplayResolution = 14;
  canvas.bus = { emit() { throw new Error('passive_scope_cell_emitted_event'); } };
  canvas.config = { showCoordinates: false };
  canvas.hexContainer = { addChild() {} };
  canvas.gridContainer = { addChild() {} };
  canvas._hexVisualOffsets = new Map();
  canvas._beginHexFill = () => {};
  canvas._drawHexShape = () => {};
  canvas._renderHexAttributeIndicators = () => {};
  canvas.axialToPixel = () => ({ x: 0, y: 0 });

  const hex = canvas._createHex(2, -2, 30, null, { h3_scope_passive: true });
  assert(hex.eventMode === 'none' && hex.interactive === false, 'neighboring-room cells cannot trigger tactical actions');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  const events = [];
  canvas.currentDisplayResolution = 14;
  canvas.bus = { emit: (name, payload) => events.push({ name, payload }) };
  canvas.config = { showCoordinates: false };
  canvas.hexContainer = { addChild() {} };
  canvas.gridContainer = { addChild() {} };
  canvas._hexVisualOffsets = new Map();
  canvas._beginHexFill = () => {};
  canvas._drawHexShape = () => {};
  canvas._renderHexAttributeIndicators = () => {};
  canvas.axialToPixel = () => ({ x: 0, y: 0 });
  const roomHex = { h3_scope_passive: true, is_visible: true, objects: [{ category: 'door' }] };
  const hex = canvas._createHex(2, -2, 30, null, roomHex);
  pointerHandlers.pointerdown({ data: { button: 0 } });
  pointerHandlers.pointerup();
  assert(hex.interactive && events.length === 1 && events[0].payload.roomHex === roomHex,
    'visible neighboring doors retain their hex identity on click without emitting a movement release');
  const hidden = canvas._createHex(2, -2, 30, null, { ...roomHex, is_visible: false });
  assert(!hidden.interactive, 'hidden neighboring doors remain non-interactive');
}

{
  const canvas = Object.create(HexCanvas.prototype);
  canvas.currentDisplayResolution = 14;
  canvas.bus = { emit() {} };
  canvas.config = { showCoordinates: false, interactivePassiveScope: true };
  canvas.hexContainer = { addChild() {} };
  canvas.gridContainer = { addChild() {} };
  canvas._hexVisualOffsets = new Map();
  canvas._beginHexFill = () => {};
  canvas._drawHexShape = () => {};
  canvas._renderHexAttributeIndicators = () => {};
  canvas.axialToPixel = () => ({ x: 0, y: 0 });

  const fogged = canvas._createHex(2, -2, 30, null, {
    h3_scope_passive: true,
    is_visible: false,
    is_discovered: false,
  });
  assert(fogged.interactive && fogged.eventMode === 'static',
    'fogged adjacent scope cells remain movement-selectable by the exploration harness');
}

console.log(`\nPassed: ${passed}`);
console.log(`Failed: ${failed}`);

if (failed > 0) {
  process.exit(1);
}
