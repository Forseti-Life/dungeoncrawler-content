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
const pageSource = controller.slice(controller.indexOf('public function page(): array'));
const surface = pageSource.match(/'surface' => '([^']*)'/)[1];
const wizardSource = controller.slice(controller.indexOf('private function buildWizardMarkup(): string'));
const wizard = wizardSource.match(/return <<<HTML\n([\s\S]*?)\nHTML;/)[1]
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
    async function open({ query = '?draft_id=fixture', failure = false } = {}) {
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
              <aside>${stages}</aside>
              <h2 data-storyline-heading>New storyline</h2>
              ${wizard}
            </main>
            <script>
              window.Drupal = { behaviors: {}, t: value => value };
              window.once = () => [];
              window.drupalSettings = { dungeoncrawlerGmStorylineBuilder: {
                drafts: {
                  loadUrlTemplate: '/draft/{draft_id}', revisionsUrlTemplate: '/history/{draft_id}', revisionUrlTemplate: '/revision/{draft_id}/{revision}',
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
              draft_id: 'fixture', revision: 3, can_edit: false, status: 'published',
              payload: {
                title: 'The Lantern Road',
                objects: {
                  institutions: [{ institution_id: 'lantern-guild', name: 'Lantern Guild' }],
                  actors: { generation_specs: [{ actor_id: 'mira', display_name: 'Mira' }] },
                  dungeons: { generation_specs: [
                    { dungeon_id: 'lantern-watch' }, { dungeon_id: 'river-vault' }, { dungeon_id: 'unreviewed-site' },
                  ] },
                  items: { generation_specs: [
                    { item_id: 'lantern-key' }, { item_id: 'trail-charm' }, { item_id: 'lantern-key' },
                  ] },
                },
                process_flow: { journal_entries: [{ scene_id: 'arrival', title: 'Arrival' }] },
              },
              current_state: {
                draft_id: 'fixture', completion_percent: 67, canonical_valid: true,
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
      assert.match(await success.page.locator('[data-storyline-site-progress="lantern-watch"]').textContent(), /Loading progress. Waiting on the server/);
      success.siteGate.release();
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-site-progress="lantern-watch"]').textContent === '72% · Draft');
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-site-progress="unreviewed-site"]').textContent.startsWith('Progress failed:'));
      for (const [stage, label, route] of [
        [2, 'Scenes in order (1)', '/review/scenes?draft_id=fixture'],
        [3, 'Institutions and their members (1)', '/review/institutions?draft_id=fixture'],
        [4, 'Actors and relationships (1)', '/review/actors?draft_id=fixture'],
        [5, 'Site: Lantern Watch', '/dungeon/lantern-watch?storyline_draft_id=fixture'],
        [6, 'Item: lantern-key', '/items/lantern-key/edit'],
        [6, 'Item: trail-charm', '/items/trail-charm/edit'],
      ]) {
        const group = success.page.locator(`[data-storyline-stage-links="${stage}"]`);
        const link = group.getByRole('link', { name: label, exact: true });
        assert.equal(await group.isVisible(), true);
        assert.equal(new URL(await link.getAttribute('href'), 'http://builder.test').href, `http://builder.test${route}`);
        assert.equal(await link.getAttribute('target'), '_blank');
        assert.equal(await link.evaluate(el => el.closest('button')), null);
        assert.equal(await group.evaluate(el => el.parentElement.querySelector('[data-step-tab]').dataset.stepTab), String(stage));
      }
      assert.equal(await success.page.locator('[data-storyline-stage-links="5"]').getByRole('button').count(), 0);
      assert.equal(await success.page.locator('[data-storyline-site-progress="lantern-watch"]').textContent(), '72% · Draft');
      assert.equal(await success.page.locator('[data-storyline-site-progress="river-vault"]').textContent(), '100% · Published');
      assert.equal(await success.page.locator('[data-storyline-site-progress="unreviewed-site"]').textContent(), 'Progress failed: fixture_site_unavailable');
      assert.equal(await success.page.locator('[data-storyline-stage-links="6"]').getByRole('link').count(), 2);
      assert.equal(await success.page.locator('[data-storyline-stage-links="6"]').getByRole('button').count(), 0);
      await success.page.locator('[data-step-tab="3"]').click();
      assert.equal(await success.page.locator('[data-step-panel="3"]').isVisible(), true);
      assert.equal(await success.page.locator('[data-storyline-stage-links="2"]').getByRole('link').isVisible(), true);
      success.setSiteStatus({ completion_percent: 100, source: 'published' });
      await success.page.evaluate(() => window.dispatchEvent(new Event('focus')));
      await success.page.waitForFunction(() => document.querySelector('[data-storyline-site-progress="lantern-watch"]').textContent === '100% · Published');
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
    } finally { await idle.close(); }

    assert.deepEqual(errors, []);
    console.log('PASS: loading lifecycle, stage/item links, fresh site progress over stale summary, status failure, focus refresh, step navigation and empty state.');
  } finally {
    await browser.close();
  }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
