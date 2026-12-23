/**
 * Isolated Storyline Builder loading and stage navigation with original data.
 * Run: node tests/storyline_builder_loading_browser_test.js
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '..');
const controller = fs.readFileSync(path.join(root, 'src/Controller/GmStorylineBuilderController.php'), 'utf8');
const shell = fs.readFileSync(path.join(root, 'templates/editor-page-shell.html.twig'), 'utf8');
const stages = controller.match(/private const STAGE_TABS_MARKUP = '([\s\S]*?)';/)[1];
const statusCard = controller.match(/private const STATUS_CARD_MARKUP = '([\s\S]*?)';/)[1];
const pageSource = controller.slice(controller.indexOf('public function page(): array'));
const surface = pageSource.match(/'surface' => '([^']*)'/)[1];
const wizardSource = controller.slice(controller.indexOf('private function buildWizardMarkup(): string'));
const wizard = wizardSource.match(/return <<<HTML\n([\s\S]*?)\nHTML;/)[1]
  .replace('{$world_management}', '<a class="gm-storyline-wizard__tool-chip" href="/world-editor">World Editor</a>')
  .replace(/\{\$\w+\}/g, '');
const loader = surface && pageSource.includes("'thing' =>")
  ? shell.match(/\{% if surface and thing %\}([\s\S]*?)\{% endif %\}/)[1]
    .replaceAll('{{ surface }}', surface).replace(/\{\{[\s\S]*?\}\}/g, 'Loading storyline...')
  : '';

function gate() {
  let release;
  const promise = new Promise(resolve => { release = resolve; });
  return { promise, release };
}

async function main() {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const errors = [];
  try {
    async function open({ query = '?draft_id=fixture', failure = false, editable = false } = {}) {
      const page = await browser.newPage();
      page.setDefaultTimeout(5000);
      page.on('pageerror', error => errors.push(error.message));
      const moduleGate = gate();
      const dataGate = gate();
      const historyGate = gate();
      const siteGate = gate();
      let siteStatus = { completion_percent: 72, source: 'active_draft' };
      let dataRequested = false;
      let historyRequested = false;
      await page.route('http://builder.test/**', async route => {
        const pathname = new URL(route.request().url()).pathname;
        if (pathname === '/') {
          return route.fulfill({ contentType: 'text/html', body: `
            <link rel="stylesheet" href="/css/editor-page.css">
            <link rel="stylesheet" href="/css/character-setup-tabs.css">
            <link rel="stylesheet" href="/css/gm-storyline-builder.css">
            <main data-${surface}>
              <header>${loader}</header>
              <aside>${statusCard}${stages}</aside>
              <h2 data-storyline-heading>New storyline</h2>
              ${wizard}
            </main>
            <script>
              window.Drupal = { behaviors: {}, t: value => value };
              window.once = () => [];
              window.drupalSettings = { dungeoncrawlerGmStorylineBuilder: {
                drafts: {
                  loadUrlTemplate: '/draft/{draft_id}', revisionsUrlTemplate: '/history/{draft_id}', revisionUrlTemplate: '/revision/{draft_id}/{revision}', saveUrlTemplate: '/save/{draft_id}',
                  sceneReviewUrl: '/review/scenes', institutionReviewUrl: '/review/institutions', actorGraphUrl: '/review/actors'
                },
                objectEditors: { dungeon: '/dungeon/{object_id}', item: '/items/{object_id}/edit' },
                dungeonStatusUrlTemplate: '/site/{dungeon_id}?status=1',
                objectLabels: { dungeon: {
                  'lantern-watch': 'Lantern Watch', 'river-vault': 'River Vault', 'unreviewed-site': 'Unreviewed Site'
                } }
              } };
            </script>
            <script type="module">
              import '/js/gm-storyline-builder.js';
              Drupal.behaviors.gmStorylineBuilder.attach(document);
            </script>` });
        }
        if (pathname.startsWith('/js/') || pathname.startsWith('/css/')) {
          if (pathname === '/js/gm-storyline-builder.js') await moduleGate.promise;
          return route.fulfill({
            contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
            body: fs.readFileSync(path.join(root, pathname)),
          });
        }
        if (pathname.startsWith('/draft/')) {
          dataRequested = true;
          await dataGate.promise;
          return route.fulfill(failure
            ? { status: 503, json: { error: { code: 'fixture_unavailable' } } }
            : { json: { data: {
              draft_id: 'fixture', revision: 3, can_edit: editable, status: editable ? 'editing' : 'published',
              payload: {
                title: 'The Lantern Road',
                objects: {
                  institutions: [{ institution_id: 'lantern-guild', name: 'Lantern Guild' }],
                  actors: { generation_specs: [{ actor_id: 'mira', display_name: 'Mira' }] },
                  dungeons: { generation_specs: [
                    { dungeon_id: 'lantern-watch', chapter_id: 'north', purpose: 'watch', entrance_room: 'watch-ground' }, { dungeon_id: 'river-vault' }, { dungeon_id: 'unreviewed-site' },
                  ] },
                  rooms: { generation_specs: [{ dungeon_id: 'lantern-watch', room_id: 'watch-ground', narrative: 'Arrival' }] },
                  items: { generation_specs: [
                    { item_id: 'lantern-key' }, { item_id: 'trail-charm', quantity: '3', room_id: 'watch-ground' }, { item_id: 'lantern-key' },
                  ] },
                },
                process_flow: { journal_entries: [{ scene_id: 'arrival', title: 'Arrival' }] },
              },
              current_state: {
                draft_id: 'fixture', completion_percent: 67, canonical_valid: true,
                completion_scope: 'authoring', object_publication_attestation: 'not_available',
                hierarchy: { dungeons: [
                  { dungeon_id: 'lantern-watch', completion_percent: 100, source: 'published', valid: true },
                  { dungeon_id: 'river-vault', completion_percent: 100, source: 'published', valid: true },
                ] },
              },
            } } });
        }
        if (pathname.startsWith('/history/')) {
          historyRequested = true;
          await historyGate.promise;
          return route.fulfill({ json: { data: [] } });
        }
        if (pathname.startsWith('/revision/')) {
          return route.fulfill({ status: 503, json: { error: { code: 'fixture_revision_unavailable' } } });
        }
        if (pathname === '/session/token') {
          return route.fulfill({ contentType: 'text/plain', body: 'fixture-token' });
        }
        if (pathname === '/world-editor') {
          return route.fulfill({ contentType: 'text/html', body: '<h1>World Editor fixture</h1>' });
        }
        if (pathname.startsWith('/save/')) {
          const submitted = route.request().postDataJSON();
          const sites = submitted.payload.objects.dungeons.generation_specs;
          assert.ok(sites.some(site => site.dungeon_id === 'lantern-watch' && site.chapter_id === 'north' && site.purpose === 'watch' && site.entrance_room === 'watch-ground'));
          assert.ok(submitted.payload.objects.rooms.generation_specs.some(room => room.room_id === 'watch-ground' && room.narrative === 'Arrival'));
          assert.ok(submitted.payload.objects.items.generation_specs.some(item => item.item_id === 'trail-charm' && item.quantity === 3 && item.room_id === 'watch-ground'));
          return route.fulfill({ json: { data: { draft_id: 'fixture', revision: 4, status: 'editing', is_owner: true, payload: submitted.payload } } });
        }
        if (pathname.startsWith('/site/')) {
          await siteGate.promise;
          const dungeonId = pathname.split('/').pop();
          return route.fulfill(dungeonId === 'unreviewed-site'
            ? { status: 503, json: { error: { code: 'fixture_site_unavailable' } } }
            : { json: { data: {
              dungeon_id: dungeonId,
              ...(dungeonId === 'lantern-watch' ? siteStatus : { completion_percent: 100, source: 'published' }),
            } } });
        }
        throw new Error(`Unexpected fixture request: ${pathname}`);
      });
      await page.goto(`http://builder.test/${query}`, { waitUntil: 'commit' });
      const state = page.locator('[data-storyline-editor-load-state]');
      await state.waitFor();
      assert.match(await state.textContent(), /Loading storyline/);
      assert.equal(await page.locator('[data-gm-storyline-wizard]').getAttribute('aria-busy'), 'true');
      assert.equal(await page.locator('[data-gm-storyline-wizard]').evaluate(el => el.inert), true);
      assert.equal(await state.locator('progress').isVisible(), true);
      moduleGate.release();
      await page.waitForFunction(() => document.querySelector('[data-gm-storyline-wizard]').dataset.gmStorylineInitialized === 'true');
      await page.evaluate(() => {
        const wizard = document.querySelector('[data-gm-storyline-wizard]');
        const lists = [...document.querySelectorAll('[data-reference-list]')];
        const panels = [...document.querySelectorAll('[data-step-panel]')];
        if (lists.length !== 2 || lists.some(list => !wizard.contains(list))) {
          throw new Error('Reference lists must render inside the storyline wizard');
        }
        if (panels.length !== 9 || panels.some(panel => !wizard.contains(panel))) {
          throw new Error('All step panels must render inside the storyline wizard');
        }
      });
      return {
        page, state, dataGate, historyGate, siteGate,
        setSiteStatus: status => { siteStatus = status; },
        requested: () => ({ dataRequested, historyRequested }),
        close: async () => { dataGate.release(); historyGate.release(); siteGate.release(); await page.close(); },
      };
    }

    const success = await open();
    try {
      await success.state.filter({ hasText: 'Waiting on the server' }).waitFor();
      assert.equal(success.requested().dataRequested, true);
      assert.equal(await success.state.getAttribute('data-load-state'), 'loading');
      success.dataGate.release();
      await success.state.filter({ hasText: 'Loading storyline revision history' }).waitFor();
      assert.equal(await success.page.locator('[data-field="storyline_title"]').inputValue(), 'The Lantern Road');
      assert.equal(await success.state.locator('progress').isVisible(), true);
      assert.equal(await success.page.locator('[data-gm-storyline-wizard]').evaluate(el => el.inert), true);
      success.historyGate.release();
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-editor-load-state]').dataset.loadState === 'ready');
      assert.equal(await success.state.locator('progress').isVisible(), false);
      assert.equal(await success.page.locator('[data-gm-storyline-wizard]').getAttribute('aria-busy'), 'false');
      assert.equal(await success.page.locator('[data-gm-storyline-wizard]').evaluate(el => el.inert), false);
      assert.equal(await success.page.locator('[data-storyline-status-percent]').textContent(), '67%');
      assert.match(await success.page.locator('[data-storyline-status]').textContent(), /authoring complete/);
      assert.equal(await success.page.locator('[data-storyline-status-attestation]').textContent(), 'Not verified; full publication checks are not yet available.');
      assert.match(await success.page.locator('[data-storyline-site-progress="lantern-watch"]').textContent(), /Loading progress. Waiting on the server/);
      success.siteGate.release();
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-site-progress="lantern-watch"]').textContent === '72% · Draft');
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-site-progress="unreviewed-site"]').textContent.startsWith('Progress failed:'));
      for (const [stage, label, route] of [
        [2, 'Scenes in order (1)', '/review/scenes?draft_id=fixture'],
        [3, 'Institutions and their members (1)', '/review/institutions?draft_id=fixture'],
        [4, 'Actors and relationships (1)', '/review/actors?draft_id=fixture'],
        [5, 'Primary district: Lantern Watch', '/dungeon/lantern-watch?storyline_draft_id=fixture'],
        [7, 'Item: lantern-key', '/items/lantern-key/edit'],
        [7, 'Item: trail-charm', '/items/trail-charm/edit'],
      ]) {
        const group = success.page.locator(`[data-storyline-stage-links="${stage}"]`);
        const link = group.getByRole('link', { name: label, exact: true });
        assert.equal(await group.isVisible(), true);
        assert.equal(new URL(await link.getAttribute('href'), 'http://builder.test').href, `http://builder.test${route}`);
        assert.equal(await link.getAttribute('target'), '_blank');
        assert.equal(await link.evaluate(el => el.closest('button')), null);
        assert.equal(await group.evaluate(el => el.parentElement.querySelector('[data-step-tab]').dataset.stepTab), String(stage));
      }
      const unlinkCount = await success.page.locator('[data-storyline-stage-links="5"]').getByRole('button', { name: 'Unlink' }).count();
      const askPlacementCount = await success.page.locator('[data-storyline-stage-links="5"]').getByRole('button', { name: 'Ask GM where to place' }).count();
      assert.ok([0, 1].includes(unlinkCount));
      assert.ok([0, 1].includes(askPlacementCount));
      assert.equal(await success.page.locator('[data-storyline-site-progress="lantern-watch"]').textContent(), '72% · Draft');
      assert.equal(await success.page.locator('[data-storyline-site-progress="river-vault"]').textContent(), '100% · Published');
      assert.equal(await success.page.locator('[data-storyline-site-progress="unreviewed-site"]').textContent(), 'Progress failed: fixture_site_unavailable');
      const lanternRooms = success.page.locator('[data-storyline-district-rooms-details="lantern-watch"]');
      assert.equal(await lanternRooms.evaluate(el => el.open), false);
      assert.equal(await lanternRooms.locator('summary').textContent(), 'Rooms in Lantern Watch');
      assert.equal(await lanternRooms.locator('[data-storyline-district-rooms="lantern-watch"]').isVisible(), false);
      await lanternRooms.locator('summary').click();
      assert.equal(await lanternRooms.evaluate(el => el.open), true);
      assert.equal(await lanternRooms.locator('[data-storyline-district-rooms="lantern-watch"]').isVisible(), true);
      assert.equal(await success.page.locator('[data-storyline-stage-links="6"]').getByRole('link').count(), 0);
      assert.equal(await success.page.locator('[data-storyline-stage-links="7"]').getByRole('link').count(), 2);
      assert.equal(await success.page.locator('[data-storyline-stage-links="7"]').getByRole('button').count(), 0);
      await success.page.locator('[data-step-tab="3"]').click();
      assert.equal(await success.page.locator('[data-step-panel="3"]').isVisible(), true);
      assert.equal(await success.page.locator('[data-storyline-stage-links="2"]').getByRole('link').isVisible(), true);
      success.setSiteStatus({ completion_percent: 100, source: 'published' });
      await success.page.evaluate(() => window.dispatchEvent(new Event('focus')));
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-site-progress="lantern-watch"]').textContent === '100% · Published');
      const refreshedLanternRooms = success.page.locator('[data-storyline-district-rooms-details="lantern-watch"]');
      assert.equal(await refreshedLanternRooms.evaluate(el => el.open), true);
      assert.equal(await refreshedLanternRooms.locator('[data-storyline-district-rooms="lantern-watch"]').isVisible(), true);
    } finally { await success.close(); }

    const failure = await open({ failure: true });
    try {
      failure.dataGate.release();
      await failure.page.waitForFunction(() => document.querySelector('[data-storyline-editor-load-state]').dataset.loadState === 'error');
      assert.match(await failure.state.textContent(), /Storyline load failed: fixture_unavailable/);
      assert.equal(await failure.state.locator('progress').isVisible(), false);
      assert.equal(await failure.page.locator('[data-gm-storyline-wizard]').evaluate(el => el.inert), false);
    } finally { await failure.close(); }

    const revision = await open({ query: '?draft_id=fixture&revision=1' });
    try {
      revision.dataGate.release();
      revision.historyGate.release();
      await revision.page.waitForFunction(() => document.querySelector('[data-storyline-editor-load-state]').dataset.loadState === 'error');
      assert.match(await revision.state.textContent(), /Storyline revision load failed: fixture_revision_unavailable/);
    } finally { await revision.close(); }

    const idle = await open({ query: '' });
    try {
      await idle.page.waitForFunction(() => document.querySelector('[data-storyline-editor-load-state]').dataset.loadState === 'idle');
      assert.match(await idle.state.textContent(), /Create or load a storyline/);
      assert.equal(idle.requested().dataRequested, false);
      assert.equal(await idle.page.locator('[data-gm-storyline-wizard]').evaluate(el => el.inert), false);
      assert.equal(await idle.page.locator('[data-storyline-stage-links]:visible').count(), 0);
      await idle.page.locator('[data-step-tab="5"]').click();
      assert.match(await idle.page.locator('[data-storyline-district-links]').innerText(), /No districts or sites linked/);
    } finally { await idle.close(); }

    const districts = await open({ editable: true });
    try {
      districts.dataGate.release();
      districts.historyGate.release();
      districts.siteGate.release();
      await districts.page.waitForFunction(() => document.querySelector('[data-storyline-editor-load-state]').dataset.loadState === 'ready');
      await districts.page.locator('[data-step-tab="5"]').click();
      const step = districts.page.locator('[data-step-panel="5"]');
      const links = step.locator('[data-storyline-district-links] a');
      assert.equal(await links.count(), 4);
      assert.equal(await links.first().textContent(), 'Primary district: Lantern Watch');
      assert.equal(await links.first().getAttribute('href'), '/dungeon/lantern-watch?storyline_draft_id=fixture');
      assert.equal(await links.nth(3).textContent(), 'Add another district');
      assert.equal(await step.locator('[data-district-map], [data-district-management]').count(), 0);
      assert.equal(await step.locator('[data-collection="dungeon_entries"]').isVisible(), true);
      assert.equal(await step.locator('[data-collection="room_entries"]').isVisible(), true);
      await districts.page.locator('[data-step-tab="5"]').click();
      const districtStep = districts.page.locator('[data-step-panel="5"]');
      assert.equal(await districtStep.getByRole('link', { name: 'World Editor' }).getAttribute('href'), '/world-editor');
      await districts.page.locator('[data-step-tab="6"]').click();
      const itemRowValues = await districts.page.locator('[data-collection="item_entries"] .gm-storyline-wizard__row').evaluateAll(rows => rows.map(row => ({
        item_id: row.querySelector('[data-col-field="item_id"]').value,
        quantity: row.querySelector('[data-col-field="quantity"]').value,
        room_id: row.querySelector('[data-col-field="room_id"]').value,
      })));
      assert.ok(itemRowValues.some(row => row.item_id === 'trail-charm' && row.quantity === '3' && row.room_id === 'watch-ground'));
      await districts.page.locator('[data-gm-draft-save]').click();
      await districts.page.locator('[data-gm-draft-status]').filter({ hasText: 'Saved draft fixture' }).waitFor();
    } finally { await districts.close(); }

    const navigation = await open({ editable: true });
    try {
      navigation.dataGate.release();
      navigation.historyGate.release();
      navigation.siteGate.release();
      await navigation.page.waitForFunction(() => document.querySelector('[data-storyline-editor-load-state]').dataset.loadState === 'ready');
      await navigation.page.locator('[data-field="storyline_title"]').fill('Edited before map');
      await navigation.page.locator('[data-step-tab="5"]').click();
      const saved = navigation.page.waitForRequest(request => new URL(request.url()).pathname === '/save/fixture');
      await navigation.page.getByRole('link', { name: 'World Editor' }).click();
      const request = await saved;
      assert.equal(request.postDataJSON().payload.title, 'Edited before map');
      await navigation.page.waitForURL('**/world-editor?storyline_draft_id=fixture');
    } finally { await navigation.close(); }

    const map = await browser.newPage();
    map.setDefaultTimeout(5000);
    map.on('pageerror', error => errors.push(error.message));
    const districtRows = [
      { dungeon_id: 'existing', name: 'Existing', h3_cell: 'r10-existing', map_context_id: 'world', world_id: 'Forseti', level_id: 0, status: 'published' },
      { dungeon_id: 'other', name: 'Other context', h3_cell: 'r10-other', map_context_id: 'other', world_id: 'Forseti', level_id: 0, status: 'published' },
    ];
    let revisionNumber = 3;
    let saveRequests = 0;
    let fixturePublished = false;
    let savedPayload = {
      storyline_id: 'fixture-story',
      title: 'Untouched title',
      objects: { dungeons: { generation_specs: [{ dungeon_id: 'earlier', chapter_id: 'first', purpose: 'preserve' }] }, rooms: { generation_specs: [{ room_id: 'room' }] } },
    };
    await map.route('http://world.test/**', async route => {
      const url = new URL(route.request().url());
      const pathname = url.pathname;
      if (pathname === '/') {
        return route.fulfill({ contentType: 'text/html', body: `
          <main data-world-management>
            <select data-world-district><option value="">Select</option></select>
            <input data-world-context><input type="hidden" data-world-id value="Forseti"><input type="hidden" data-world-level value="0">
            <p data-world-status></p><a data-world-open hidden></a>
            <div data-world-storyline-controls hidden><select data-world-storyline><option value="">Select</option></select><a data-world-storyline-open hidden></a></div>
            <p data-world-storyline-status></p><div data-world-storyline-districts></div><div data-world-all-districts></div><div data-world-cell-districts></div>
            <p data-world-selection></p><div data-world-map></div>
            <select data-world-resolution>${[0,1,2,3,4,5,6,7,8,9,10].map(n => `<option value="${n}">${n}</option>`).join('')}</select>
            <input data-world-name>
            ${['resolution-out','resolution-in','show','create'].map(n => `<button data-world-${n}>${n}</button>`).join('')}
          </main>
          <script>
            window.Drupal = { behaviors: {} };
            window.once = (_id, selector, context) => [...context.querySelectorAll(selector)];
            window.drupalSettings = { dungeoncrawlerWorldManagement: {
              locationsUrl: '/locations', createUrl: '/create', editorUrl: '/district/{dungeon_id}', csrfToken: 'token',
              storyline: { listUrl: '/storylines', createUrl: '/story-create', loadUrl: '/draft/{draft_id}', saveUrl: '/save/{draft_id}', editorUrl: '/editor' }
            } };
          </script>
          <script type="module">import '/js/world-management.js'; Drupal.behaviors.dungeoncrawlerWorldManagement.attach(document);</script>` });
      }
      if (pathname === '/js/world-management.js') return route.fulfill({ contentType: 'text/javascript', body: fs.readFileSync(path.join(root, pathname)) });
      if (pathname === '/js/district-world-map.js') return route.fulfill({ contentType: 'text/javascript', body: `
        export function destroyDistrictMap() {}
        export function buildStorylinesByDistrict(options = []) {
          const result = new Map();
          options.forEach(option => {
            const identity = option.selector_type === 'template' ? option.template_id : (option.published_template_id || option.source_template_id || option.storyline_id || option.draft_id);
            (option.district_ids || []).forEach(id => {
              if (!result.has(id)) result.set(id, []);
              const titles = result.get(id);
              const title = option.title || 'Untitled storyline';
              if (!titles.includes(title)) titles.push(title);
            });
          });
          return result;
        }
        export function renderDistrictMap(container, {geometry, onSelect, storylinesByDistrict}) {
          window.__districtMapStorylines = storylinesByDistrict || new Map();
          container.replaceChildren(...geometry.map(cell => {
            const button = document.createElement('button');
            button.textContent = cell.h3_cell;
            button.addEventListener('click', () => onSelect(cell.h3_cell));
            return button;
          }));
        }` });
      if (pathname === '/storylines') return route.fulfill({ json: { data: [
        { selector_type: 'draft', can_edit: true, draft_id: 'fixture', title: 'Fixture storyline', storyline_id: 'fixture-story',
          district_ids: savedPayload.objects.dungeons.generation_specs.map(site => site.dungeon_id) },
        { selector_type: 'draft', can_edit: true, draft_id: 'older', title: 'Older fixture', storyline_id: 'fixture-story',
          district_ids: ['other'] },
        { selector_type: 'draft', can_edit: true, draft_id: 'derived', title: 'Derived', storyline_id: 'different-id',
          source_template_id: 'published-story', district_ids: ['other'] },
        { selector_type: 'template', can_edit: false, template_id: 'published-story', title: 'Published story',
          district_ids: ['existing'], primary_district_id: 'existing' },
        ...(fixturePublished ? [{ selector_type: 'template', template_id: 'fixture-story', title: 'Fixture published',
          district_ids: ['existing'], primary_district_id: 'existing' }] : []),
      ] } });
      if (pathname === '/locations') {
        const resolution = Number(url.searchParams.get('resolution') || 10);
        const cell = resolution === 9 ? 'r9-group' : (url.searchParams.get('cell') || 'r10-existing');
        return route.fulfill({ json: { data: {
          resolution, cell, districts: districtRows,
          district_groups: districtRows.map(d => ({ ...d, district_h3_cell: d.h3_cell, h3_cell: resolution === 9 ? 'r9-group' : d.h3_cell })),
          geometry: (resolution === 10 ? [...new Set([cell, 'r10-new'])] : [cell])
            .map(h3_cell => ({ h3_cell, center: { latitude: 0, longitude: 0 } })), tactical_details: {},
        } } });
      }
      if (pathname === '/draft/fixture') return route.fulfill({ json: { data: { draft_id: 'fixture', can_edit: true, revision: revisionNumber, payload: savedPayload } } });
      if (pathname === '/editor') return route.fulfill({ contentType: 'text/html', body: '<p>Storyline editor</p>' });
      if (pathname === '/district/new') return route.fulfill({ contentType: 'text/html', body: '<p>District editor</p>' });
      if (pathname === '/story-create') {
        assert.equal(route.request().postDataJSON().template_id, 'published-story');
        return route.fulfill({ json: { data: {
          draft_id: 'working', can_edit: true, revision: revisionNumber,
          payload: { storyline_id: 'published-story', objects: { dungeons: { generation_specs: [{ dungeon_id: 'existing', chapter_id: 'chapter' }] } } },
        } } });
      }
      if (pathname === '/save/fixture' || pathname === '/save/working') {
        const request = route.request().postDataJSON();
        assert.equal(request.expected_revision, revisionNumber);
        savedPayload = request.payload;
        revisionNumber += 1;
        saveRequests += 1;
        return route.fulfill({ json: { data: { revision: revisionNumber } } });
      }
      if (pathname === '/create') {
        const request = route.request().postDataJSON();
        assert.equal(request.storyline_draft_id, 'fixture');
        assert.equal(request.expected_storyline_revision, revisionNumber);
        savedPayload.objects.dungeons.generation_specs.push({
          dungeon_id: 'new',
          chapter_id: 'fixture-story-chapter',
          purpose: request.purpose,
        });
        revisionNumber += 1;
        districtRows.push({ dungeon_id: 'new', name: 'New district', h3_cell: 'r10-new', map_context_id: 'world', world_id: 'Forseti', level_id: 0, status: 'draft' });
        return route.fulfill({ json: { data: {
          district: { dungeon_id: 'new', dungeon: { dungeon_id: 'new', name: 'New district' } },
          storyline: { draft_id: 'fixture', result_revision: revisionNumber },
        } } });
      }
      throw new Error(`Unexpected world fixture request: ${pathname}`);
    });
    try {
      await map.goto('http://world.test/?context=world&storyline_draft_id=fixture');
      await map.locator('[data-world-storyline-controls]').waitFor({ state: 'visible' });
      assert.equal(await map.locator('[data-world-storyline-controls]').isVisible(), true);
      const groups = map.locator('.world-editor__storyline-group');
      await groups.nth(2).waitFor();
      assert.equal(await groups.count(), 3);
      assert.match(await groups.nth(1).innerText(), /Fixture storyline · latest draft/);
      assert.doesNotMatch(await groups.nth(1).innerText(), /Other context/);
      assert.match(await groups.nth(2).innerText(), /Derived · latest draft/);
      const hoverStorylines = await map.evaluate(() => Object.fromEntries(window.__districtMapStorylines || []));
      assert.deepEqual(hoverStorylines.existing, ['Published story']);
      assert.ok((hoverStorylines.other || []).includes('Fixture storyline'));
      const editorLink = groups.first().getByRole('link', { name: 'Open Existing' });
      assert.match(await editorLink.getAttribute('href'), /storyline_template_id=published-story/);
      assert.match(await editorLink.getAttribute('href'), /world_cell=r10-existing/);
      await map.locator('[data-world-resolution]').selectOption('9');
      await map.locator('[data-world-selection]').filter({ hasText: 'R9' }).waitFor();
      assert.match(await map.locator('[data-world-cell-districts]').innerText(), /Existing/);
      assert.match(await map.locator('[data-world-cell-districts]').innerText(), /Other context/);
      await map.locator('[data-world-resolution]').selectOption('10');
      await map.locator('[data-world-selection]').filter({ hasText: 'R10 · r10-existing' }).waitFor();
      const attachEditor = map.waitForURL('**/editor?draft_id=fixture');
      await map.locator('[data-world-create]').click();
      await attachEditor;
      assert.deepEqual(savedPayload.objects.dungeons.generation_specs[0], { dungeon_id: 'earlier', chapter_id: 'first', purpose: 'preserve' });
      assert.equal(savedPayload.title, 'Untouched title');
      assert.deepEqual(savedPayload.objects.rooms.generation_specs, [{ room_id: 'room' }]);
      assert.deepEqual(savedPayload.objects.dungeons.generation_specs[1], { dungeon_id: 'existing', chapter_id: 'fixture-story-chapter' });
      assert.equal(revisionNumber, 4);
      assert.equal(saveRequests, 1);
      await map.goto('http://world.test/?context=world&storyline_draft_id=fixture');
      await map.locator('[data-world-selection]').filter({ hasText: 'R10 · r10-existing' }).waitFor();
      const alreadyLinkedEditor = map.waitForURL('**/editor?draft_id=fixture');
      await map.locator('[data-world-create]').click();
      await alreadyLinkedEditor;
      assert.equal(saveRequests, 1);
      assert.equal(revisionNumber, 4);
      await map.goto('http://world.test/?context=world&storyline_draft_id=fixture');
      await map.locator('[data-world-selection]').filter({ hasText: 'R10 · r10-existing' }).waitFor();
      await map.locator('[data-world-resolution]').selectOption('10');
      await map.locator('[data-world-selection]').filter({ hasText: 'R10 ·' }).waitFor();
      await map.locator('[data-world-resolution-out]').click();
      await map.locator('[data-world-selection]').filter({ hasText: 'R9 ·' }).waitFor();
      await map.locator('[data-world-resolution-in]').click();
      await map.locator('[data-world-selection]').filter({ hasText: 'R10 ·' }).waitFor();
      await map.locator('[data-world-map]').getByRole('button', { name: 'r10-new', exact: true }).click();
      await map.locator('[data-world-selection]').filter({ hasText: 'r10-new' }).waitFor();
      await map.locator('[data-world-name]').fill('New district');
      const districtOpened = map.waitForURL('**/district/new**');
      await map.locator('[data-world-create]').click();
      await districtOpened;
      assert.equal(savedPayload.objects.dungeons.generation_specs.at(-1).dungeon_id, 'new');
      await map.goto('http://world.test/?context=world&storyline_draft_id=fixture');
      await map.locator('[data-world-selection]').filter({ hasText: 'r10-existing' }).waitFor();
      const publishedLocated = map.waitForResponse(response => new URL(response.url()).pathname === '/locations'
        && new URL(response.url()).searchParams.get('cell') === 'r10-existing');
      await map.locator('[data-world-storyline]').selectOption('template:published-story');
      await publishedLocated;
      await map.locator('[data-world-selection]').filter({ hasText: 'r10-existing' }).waitFor();
      assert.equal(await map.locator('[data-world-storyline]').inputValue(), 'template:published-story');
      assert.equal(await map.locator('[data-world-storyline-controls]').isVisible(), true);
      assert.equal(await map.locator('[data-world-storyline-districts] a').count(), 4);
      assert.equal(await groups.first().getByRole('link', { name: 'Open Existing' }).count(), 1);
      const shown = map.waitForResponse(response => new URL(response.url()).pathname === '/locations'
        && new URL(response.url()).searchParams.get('cell') === 'r10-existing');
      await groups.first().getByRole('button', { name: 'Show Existing on map' }).click();
      await shown;
      await map.locator('[data-world-selection]').filter({ hasText: 'r10-existing' }).waitFor();
      await map.locator('[data-world-map]').getByRole('button', { name: 'r10-new', exact: true }).click();
      await map.locator('[data-world-selection]').filter({ hasText: 'r10-new' }).waitFor();
      assert.equal(await groups.first().getByRole('link').count(), 1);
      const workingEditor = map.waitForURL('**/editor?draft_id=working');
      await map.locator('[data-world-create]').click();
      await workingEditor;
      assert.equal(savedPayload.objects.dungeons.generation_specs.at(-1).dungeon_id, 'new');
      savedPayload.storyline_id = 'fixture-story';
      fixturePublished = true;
      await map.goto('http://world.test/?context=world&storyline_draft_id=fixture');
      await map.locator('[data-world-selection]').filter({ hasText: 'r10-existing' }).waitFor();
      await map.getByRole('button', { name: 'Fixture published · published' }).waitFor();
      assert.equal(await groups.count(), 3);
      assert.match(await groups.nth(1).innerText(), /Fixture published · published/);
      assert.doesNotMatch(await groups.nth(1).innerText(), /New district/);
    } finally { await map.close(); }

    assert.deepEqual(errors, []);
    console.log('PASS: loading lifecycle, stage/item links, fresh site progress over stale summary, status failure, focus refresh, step navigation and empty state.');
  } finally {
    await browser.close();
  }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
