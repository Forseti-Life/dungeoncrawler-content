/**
 * Isolated actor graph regression with original fixtures and mocked draft APIs.
 * Run: node tests/storyline_actor_graph_browser_test.js
 */
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

async function main() {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const errors = [];
  try {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    page.on('pageerror', error => errors.push(error.message));
    const keeper = { actor_id: 'keeper', contact_id: 'keeper', role: 'host', display_name: 'Keeper' };
    const creature = {
      actor_id: 'swarm', contact_id: 'swarm', role: 'creature',
      display_name: 'Drain Swarm', class: 'creature', location_id: 'cistern',
      affiliations: [],
    };
    const placed = {
      actor_id: 'swarm', definition_id: 'swarm', display_name: 'Drain Swarm',
      cast_spec: creature,
      placed_in_rooms: [
        { room_id: 'cistern', name: 'Cistern' },
        { room_id: 'cellar', name: 'Cellar' },
      ],
    };
    let stored = {
      can_edit: true, revision: 1,
      payload: { objects: { actors: { generation_specs: [keeper], relationships: [] }, institutions: [] } },
    };
    let rejectSave = false;
    let saveCalls = 0;
    await page.route('http://graph.test/**', async route => {
      const request = route.request();
      const pathname = new URL(request.url()).pathname;
      if (pathname === '/') {
        return route.fulfill({ contentType: 'text/html', body: `
          <main data-actor-graph-root>
            <div data-actor-graph-group></div><p data-actor-graph-status></p>
            <div data-actor-graph-canvas></div><aside data-actor-graph-panel></aside>
          </main>` });
      }
      if (pathname === '/session/token') return route.fulfill({ body: 'fixture-token' });
      if (pathname === '/portrait/keeper' && request.method() === 'POST') {
        stored = {
          ...stored,
          revision: stored.revision + 1,
          payload: {
            ...stored.payload,
            objects: {
              ...stored.payload.objects,
              actors: {
                ...stored.payload.objects.actors,
                generation_specs: stored.payload.objects.actors.generation_specs.map(spec => (
                  spec.actor_id === 'keeper'
                    ? { ...spec, portrait_url: '/files/keeper-generated.webp' }
                    : spec
                )),
              },
            },
          },
        };
        return route.fulfill({ json: { data: {
          actor_id: 'keeper', portrait_url: '/files/keeper-generated.webp',
          draft_revision: stored.revision, draft_status: 'editing',
        } } });
      }
      if (pathname === '/save') {
        saveCalls += 1;
        if (rejectSave) return route.fulfill({ status: 409, json: { error: { code: 'storyline_draft_not_editable' } } });
        const body = request.postDataJSON();
        assert.equal(body.expected_revision, stored.revision);
        stored = { ...stored, revision: stored.revision + 1, payload: body.payload };
      }
      return route.fulfill({ json: { data: stored } });
    });
    async function open() {
      await page.goto('http://graph.test/');
      await page.addScriptTag({ path: '/var/www/html/dungeoncrawler/web/core/assets/vendor/once/once.min.js' });
      await page.evaluate(placed => {
        window.Drupal = { behaviors: {} };
        window.drupalSettings = { dungeoncrawlerStorylineActorGraph: {
          domains: { kin: 'Family' }, derivedDomains: { profession: 'Class' },
          attitudes: ['indifferent', 'hostile'], placedActors: [placed],
          loadUrl: '/load', saveUrl: '/save',
          actorUrlTemplate: '/actor/{actor_id}', portraitUrlTemplate: '/portrait/{actor_id}',
        } };
      }, placed);
      await page.addScriptTag({ path: path.resolve(__dirname, '../js/gm-storyline-actor-graph.js') });
      await page.evaluate(() => Drupal.behaviors.gmStorylineActorGraph.attach(document));
      await page.waitForFunction(() => document.querySelector('[data-actor-graph-status]').textContent.includes('Draft revision'));
    }
    const panel = page.locator('[data-actor-graph-panel]');
    async function selectSwarm() {
      await page.locator('svg').getByText('Drain Swarm', { exact: true }).click();
    }

    await open();
    assert.equal(await page.locator('svg').getByText('Keeper', { exact: true }).count(), 1);
    await selectSwarm();
    assert.equal(await panel.getByRole('link', { name: 'Cistern', exact: true }).count(), 1);
    assert.equal(await panel.getByRole('link', { name: 'Cellar', exact: true }).count(), 1);

    // Failed inclusion must not strand an unsaved creature in the local cast.
    rejectSave = true;
    await panel.getByRole('button', { name: 'Include creature in storyline cast', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('[data-actor-graph-status]').classList.contains('is-error'));
    assert.equal(stored.payload.objects.actors.generation_specs.length, 1);
    assert.equal(await panel.getByRole('button', { name: 'Include creature in storyline cast', exact: true }).count(), 1);

    rejectSave = false;
    await panel.getByRole('button', { name: 'Include creature in storyline cast', exact: true }).click();
    await panel.getByRole('button', { name: 'Add relationship', exact: true }).waitFor();
    assert.deepEqual(stored.payload.objects.actors.generation_specs[1], creature);
    assert.equal(await page.locator('svg').getByText('Drain Swarm', { exact: true }).count(), 1);
    await panel.getByLabel('Other actor', { exact: true }).selectOption('keeper');
    await panel.getByLabel('Attitude toward the other actor').selectOption('hostile');
    await panel.getByRole('button', { name: 'Add relationship', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('[data-actor-graph-status]').textContent.includes('Saved as revision 3'));
    assert.deepEqual(stored.payload.objects.actors.relationships, [
      { source_actor_id: 'swarm', target_actor_id: 'keeper', attitude: 'hostile' },
    ]);

    // A generated portrait persists into the local draft without another save.
    const savesBeforePortrait = saveCalls;
    await page.locator('svg').getByText('Keeper', { exact: true }).click();
    await panel.getByRole('button', { name: 'Generate portrait', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('[data-actor-graph-status]').textContent === "Keeper's portrait was generated.");
    assert.equal(saveCalls, savesBeforePortrait);
    assert.equal(stored.revision, 4);
    assert.equal(stored.payload.objects.actors.generation_specs[0].portrait_url, '/files/keeper-generated.webp');
    assert.equal(await panel.locator('img[alt="Keeper portrait"]').getAttribute('src'), '/files/keeper-generated.webp');

    await open();
    await selectSwarm();
    assert.equal(await panel.getByRole('link', { name: 'Cellar', exact: true }).count(), 1);
    assert.equal(await panel.getByRole('button', { name: 'Add relationship', exact: true }).count(), 1);
    await page.getByLabel('Group by', { exact: true }).selectOption('location');
    assert.equal(await page.locator('svg').getByText('Cistern (1)', { exact: true }).count(), 1);
    stored.can_edit = false;
    await open();
    await selectSwarm();
    assert.equal(await panel.getByRole('button', { name: 'Add relationship', exact: true }).count(), 0);
    assert.deepEqual(errors, []);
    console.log('PASS: creature inclusion, save failure rollback, canonical relationships, portrait persistence, placement retention and location grouping');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
