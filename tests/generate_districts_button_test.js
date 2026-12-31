/**
 * @file
 * Focused tests for the HUD "Generate Districts" button:
 *  - nearest ungenerated district selection (axial distance)
 *  - button enable/disable state
 *  - generation POST contract and loading transition
 *
 * Run with:
 *   node tests/generate_districts_button_test.js
 */

const fs = require('fs');
const path = require('path');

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

function extractMethod(source, anchor, name) {
  const start = source.indexOf(anchor);
  if (start < 0) throw new Error(`Could not find method anchor: ${anchor}`);
  let signatureDepth = 0;
  let signatureEnd = -1;
  for (let index = start; index < source.length; index += 1) {
    if (source[index] === '(') signatureDepth += 1;
    if (source[index] === ')') {
      signatureDepth -= 1;
      if (signatureDepth === 0) {
        signatureEnd = index;
        break;
      }
    }
  }
  const bodyStart = source.indexOf('{', signatureEnd + 1);
  let depth = 0;
  for (let index = bodyStart; index < source.length; index += 1) {
    if (source[index] === '{') depth += 1;
    if (source[index] === '}') {
      depth -= 1;
      if (depth === 0) {
        const header = source.slice(start, bodyStart).trim();
        const argsStart = header.indexOf('(');
        const argsEnd = header.lastIndexOf(')');
        const args = header.slice(argsStart + 1, argsEnd);
        const asyncPrefix = header.startsWith('async ') ? 'async ' : '';
        return `${asyncPrefix}function ${name}(${args}) ${source.slice(bodyStart, index + 1)}`;
      }
    }
  }
  throw new Error(`Could not find method end: ${anchor}`);
}

async function main() {
  const source = fs.readFileSync(path.resolve(__dirname, '../js/v2/GameShell.js'), 'utf8');
  const methods = [
    ['_resolveMapActorId(normalized = null) {', 'resolveMapActorId'],
    ['_districtDirectionLabel(entry = null) {', 'districtDirectionLabel'],
    ['_districtDisplayLabel(entry = null, direction = \'\') {', 'districtDisplayLabel'],
    ['_closestUngeneratedDistrict() {', 'closestUngeneratedDistrict'],
    ['_syncGenerateDistrictsButton() {', 'syncGenerateDistrictsButton'],
    ['async _generateClosestUngeneratedDistrict() {', 'generateClosestUngeneratedDistrict'],
  ];
  const factory = new Function(`
    ${methods.map(([anchor, name]) => extractMethod(source, anchor, name)).join('\n')}
    return { ${methods.map(([, name]) => name).join(', ')} };
  `);
  const impl = factory();

  const button = {
    disabled: false,
    hidden: false,
    title: '',
    attributes: {},
    setAttribute(name, value) { this.attributes[name] = String(value); },
  };
  const ids = { 'generate-districts': button };
  global.document = { getElementById: (id) => ids[id] || null };

  const makeShell = () => {
    const shell = {
      launchCharacter: { instanceId: 'actor-1' },
      _h3DistrictStates: [
        { district: 'far', status: 'missing', generation_required: true, generation_available: true, targetH3: '8a2a134d4d9ffff', q: 3, r: 0, raw: { q: 3, r: 0 } },
        { district: 'near', status: 'missing', generation_required: true, generation_available: true, targetH3: '8a2a134d4d9fffe', q: 1, r: 0, raw: { q: 1, r: 0 } },
        { district: 'diag', status: 'missing', generation_required: true, generation_available: true, targetH3: '8a2a134d4d9fffd', q: 5, r: 0, raw: { q: 5, r: 0 } },
        { district: 'disabled', status: 'missing', generation_required: true, generation_available: false, targetH3: '8a2a134d4d9fffc', q: 0, r: 0, raw: { q: 0, r: 0 } },
        { district: 'ready', status: 'ready', raw: {} },
      ],
      _h3ScopeStatus: null,
      _districtGenerationPending: false,
      _isH3ScopeLoading: () => false,
      resolveCampaignId: () => '1558',
      bus: { events: [], emit(name, payload) { this.events.push({ name, payload }); } },
      applied: [],
      _applyH3ScopeStatus(status) { this.applied.push(status); },
    };
    for (const [, name] of methods) shell[`_${name}`] = impl[name].bind(shell);
    return shell;
  };

  console.log('\n=== Generate Districts button ===');
  const shell = makeShell();
  const nearest = shell._closestUngeneratedDistrict();
  assert(nearest?.district === 'near' && nearest.targetH3 === '8a2a134d4d9fffe', 'picks closest ungenerated valid district by axial distance');
  shell.mapVisualState = { map_meta: { h3_scope: { level_id: 0 } } };
  assert(
    shell._districtDirectionLabel({ q: 0, r: -1 }) === 'N'
      && shell._districtDirectionLabel({ q: 1, r: -1 }) === 'NE'
      && shell._districtDirectionLabel({ q: 1, r: 0 }) === 'SE'
      && shell._districtDirectionLabel({ q: 0, r: 1 }) === 'S'
      && shell._districtDirectionLabel({ q: -1, r: 1 }) === 'SW'
      && shell._districtDirectionLabel({ q: -1, r: 0 }) === 'NW'
      && shell._districtDirectionLabel({ vertical: true, level_id: 1 }) === 'Above'
      && shell._districtDirectionLabel({ vertical: true, level_id: -1 }) === 'Below',
    'district direction labels match the map orientation and vertical level',
  );
  assert(
    shell._districtDisplayLabel({ name: 'Unknown District' }, 'NE') === 'NE district',
    'unknown server names fall back to the directional district label',
  );

  shell._syncGenerateDistrictsButton();
  assert(button.disabled === false && button.title.includes('SE district') && button.textContent.includes('SE'),
    'button enables with candidate and names its direction');

  shell._h3ScopeStatus = { status: 'loading' };
  shell._isH3ScopeLoading = () => true;
  shell._syncGenerateDistrictsButton();
  assert(button.disabled === false && button.attributes['aria-busy'] === 'false', 'button remains available while another district loads');

  shell._h3ScopeStatus = null;
  shell._isH3ScopeLoading = () => false;
  shell._h3DistrictStates = [];
  shell._syncGenerateDistrictsButton();
  assert(button.disabled === true && button.hidden === true
    && button.title.includes('No ungenerated district'), 'button hides without candidates');

  shell._h3DistrictStates = [{
    district: 'retry-me',
    status: 'failed',
    retryable: true,
    generation_path: 'forest_level0',
    targetH3: '8a2a134d4d9fffe',
    q: 1,
    r: 0,
    raw: { q: 1, r: 0 },
  }];
  shell._syncGenerateDistrictsButton();
  assert(button.disabled === false && button.title.includes('Retry SE district')
    && button.textContent.includes('Retry District — SE'),
  'failed forest district exposes a directional retry action');

  const requestShell = makeShell();
  let request = null;
  const previousFetch = global.fetch;
  global.fetch = async (url, options) => {
    request = { url, options };
    return { ok: true, status: 202, async json() { return { success: true, district: { h3_r10: 'r10-near', targetH3: '8a2a134d4d9fffe', retryAfter: 3 } }; } };
  };
  await requestShell._generateClosestUngeneratedDistrict();
  assert(request.url === '/api/campaign/1558/entity/actor-1/district/generate'
    && request.options.method === 'POST'
    && JSON.parse(request.options.body).targetH3 === '8a2a134d4d9fffe'
    && JSON.parse(request.options.body).acknowledge === true, 'button posts acknowledged r14 target for closest district');
  assert(requestShell.applied.length === 1
    && requestShell.applied[0].status === 'loading'
    && requestShell.applied[0].message === 'SE district generating — please wait.'
    && requestShell.applied[0].retryAfter === 3, 'successful queue enters loading state');

  requestShell.applied = [];
  global.fetch = async () => ({ ok: true, status: 202, async json() { return { success: true, queued: true, message: 'District Generating — please wait.' }; } });
  await requestShell._generateClosestUngeneratedDistrict();
  assert(requestShell.applied.length === 1 && requestShell.applied[0].status === 'loading'
    && requestShell.applied[0].message === 'SE district generating — please wait.', 'busy 202 without district still enters loading state');

  requestShell.applied = [];
  global.fetch = async () => ({
    ok: true,
    status: 202,
    async json() {
      return {
        success: true,
        queued: false,
        district: { status: 'ready', h3_r10: 'r10-near', targetH3: '8a2a134d4d9fffe' },
      };
    },
  });
  await requestShell._generateClosestUngeneratedDistrict();
  assert(requestShell.applied.length === 1
    && requestShell.applied[0].status === 'ready'
    && requestShell.applied[0].message.includes('ready'),
  'stale generate request reconciles to ready without forcing another loading state');

  requestShell.applied = [];
  requestShell.bus.events = [];
  global.fetch = async () => ({
    ok: false,
    status: 409,
    async json() {
      return {
        success: false,
        code: 'district_generation_ineligible',
        error: 'This district no longer requires generation.',
        district: {
          status: 'loading',
          h3_r10: 'r10-near',
          targetH3: '8a2a134d4d9fffe',
          retryAfter: 2,
        },
      };
    },
  });
  await requestShell._generateClosestUngeneratedDistrict();
  assert(requestShell.applied.length === 1
    && requestShell.applied[0].status === 'loading'
    && requestShell.applied[0].h3_r10 === 'r10-near'
    && !requestShell.bus.events.some((event) => event.payload?.kind === 'error'),
  'stale generation click reconciles to loading instead of reporting a looped 409');

  requestShell.applied = [];
  requestShell.bus.events = [];
  global.fetch = async () => ({ ok: false, status: 409, async json() { return { success: false, error: 'District generation is unavailable here.' }; } });
  await requestShell._generateClosestUngeneratedDistrict();
  assert(requestShell.bus.events.some((event) => event.name === 'chat:system-message' && event.payload.kind === 'error'
    && event.payload.text.includes('unavailable')), 'failed queue emits error chat message');
  global.fetch = previousFetch;

  console.log(`\nPassed: ${passed}\nFailed: ${failed}`);
  process.exit(failed === 0 ? 0 : 1);
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
