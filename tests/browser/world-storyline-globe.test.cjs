const assert = require('node:assert/strict');
const { test } = require('node:test');
const { chromium } = require('playwright');

const url = process.env.WORLD_GLOBE_URL;

test('native H3 caps, picking and selectors on the deployed globe', { skip: !url }, async () => {
  const browser = await chromium.launch({ headless: true, args: ['--no-sandbox'] });
  try {
    const page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
    const errors = [];
    const versions = [];
    let requests = 0;
    let inventory;
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => {
      if (message.type() === 'error') errors.push(message.text());
      if (message.text().includes('world-storyline-globe-')) versions.push(message.text());
    });
    page.on('request', (request) => {
      if (request.url().includes('/api/world/storyline-density')) requests++;
    });
    await page.addInitScript(() => {
      let factory;
      Object.defineProperty(window, 'Globe', {
        configurable: true,
        get: () => factory,
        set: (Original) => {
          factory = function (element, options) {
            const globe = new Original(element, {
              ...options,
              rendererConfig: { ...options.rendererConfig, preserveDrawingBuffer: true },
            });
            window.testGlobe = globe;
            return globe;
          };
        },
      });
    });
    await page.route('**/api/world/storyline-density*', async (route) => {
      const response = await route.fetch();
      const payload = await response.json();
      inventory = payload.resolution_coverage;
      // An original browser-only world exercises selection without writing live records.
      payload.available_worlds.push('Browser fixture');
      payload.world_levels['Browser fixture'] = [2];
      payload.world_storyline_counts['Browser fixture'] = { 2: 1 };
      payload.world_object_counts['Browser fixture'] = { 2: 0 };
      for (const data of Object.values(payload.resolutions)) {
        data.features[0].properties.worlds['Browser fixture'] = {
          2: { count: 1, storylines: [{ template_id: 'browser-fixture', name: 'Globe UI fixture' }] },
        };
      }
      await route.fulfill({ response, json: payload });
    });
    await page.goto(url, { waitUntil: 'networkidle' });
    await page.waitForFunction(() => window.testGlobe?.polygonsData().length > 0);
    const control = (name) => page.locator(`[data-world-storyline-${name}]`);
    const settle = () => page.waitForTimeout(1100);
    await settle();
    assert.equal(await control('world').inputValue(), 'Forseti');
    assert.equal(await control('level').inputValue(), '0');
    assert.equal(await control('resolution').inputValue(), '7');
    assert.equal(await page.locator('.world-storyline-globe__toolbar select').count(), 4);
    assert.equal(await page.locator('.world-storyline-globe__toolbar button').count(), 1);
    const checkCoverage = async (resolution) => {
      const value = inventory[String(resolution)];
      assert.equal(await control('coverage-table').locator('tbody tr').count(), 1);
      const cells = await control('coverage-table').locator(`[data-h3-resolution="${value.resolution}"]`).locator('th, td').allTextContents();
      assert.equal(cells[1], value.globe_cell_count.toLocaleString('en-US'));
      assert.ok(cells[2].startsWith(value.database_cell_count.toLocaleString('en-US')));
      assert.equal(cells[3], value.represented_cell_count.toLocaleString('en-US'));
      assert.equal(cells[4], `${value.coverage_percent.toFixed(15)}%`);
    };
    await checkCoverage(7);
    const markerNames = await page.evaluate(() => window.testGlobe.htmlElementsData().flatMap((marker) => marker.districts.map((district) => district.name)));
    assert.ok(markerNames.includes('North Pole District'));
    assert.ok(markerNames.includes('Absalom City'));
    assert.ok(!markerNames.includes('Absalom Sewer District'));
    assert.ok(await page.evaluate(() => window.testGlobe.htmlElementsData().every((marker) => marker.world_id === 'Forseti' && marker.level_id === 0)));
    await page.waitForFunction(() => [...document.querySelectorAll('.world-storyline-globe__district-label')]
      .some((label) => label.textContent === 'Absalom City' && label.getBoundingClientRect().width > 0));

    const inspect = async () => page.evaluate(() => {
      const globe = window.testGlobe;
      const source = globe.renderer().domElement;
      const copy = document.createElement('canvas');
      copy.width = source.width;
      copy.height = source.height;
      const context = copy.getContext('2d');
      context.drawImage(source, 0, 0);
      const pixels = context.getImageData(0, 0, copy.width, copy.height).data;
      let blue = 0;
      let gray = 0;
      for (let index = 0; index < pixels.length; index += 4) {
        const [r, g, b] = pixels.slice(index, index + 3);
        if (b > r * 1.2 && b > g * 1.1 && b > 70) blue++;
        if (r > 50 && Math.abs(r - g) < 20 && Math.abs(g - b) < 20) gray++;
      }
      return {
        blueRatio: blue / (pixels.length / 4),
        grayRatio: gray / (pixels.length / 4),
        resolutions: [...new Set(globe.polygonsData().map((feature) => feature.properties.resolution))],
      };
    });
    for (const resolution of [5, 7, 13, 14]) {
      await control('resolution').selectOption(String(resolution));
      await control('highest-density').click();
      await settle();
      await control('canvas').scrollIntoViewIfNeeded();
      const pixels = await inspect();
      assert.deepEqual(pixels.resolutions, [resolution]);
      assert.match(await control('coverage').innerText(), new RegExp(`^R${resolution} globe:`));
      await checkCoverage(resolution);
      assert.ok(pixels.blueRatio > 0.001, `R${resolution}: missing blue hex ${JSON.stringify(pixels)}`);
      // Object hotspots can occupy several neighboring cells, unlike a single storyline-origin cap.
      assert.ok(pixels.blueRatio < (resolution === 14 ? 0.5 : 0.3), `R${resolution}: globe-spanning blue cap ${JSON.stringify(pixels)}`);
      assert.ok(pixels.grayRatio > 0.5, `R${resolution}: missing gray background ${JSON.stringify(pixels)}`);
      const points = await page.evaluate(() => {
        const globe = window.testGlobe;
        const box = globe.renderer().domElement.getBoundingClientRect();
        const features = globe.polygonsData();
        const highest = features.reduce((best, feature) => (
          feature.properties.count > (best?.properties.count || 0) ? feature : best
        ), null);
        const point = (feature) => {
          const xy = globe.getScreenCoords(feature.properties.center.latitude, feature.properties.center.longitude);
          return { x: xy.x + box.x, y: xy.y + box.y, localX: xy.x, localY: xy.y, cell: feature.properties.h3_index };
        };
        const empty = features.filter((feature) => feature.properties.count === 0 &&
          Math.abs(feature.properties.center.latitude - highest.properties.center.latitude) < 0.5 &&
          Math.abs(feature.properties.center.longitude - highest.properties.center.longitude) < 0.5
        ).map(point).sort((a, b) => (
          Math.hypot(a.localX - box.width / 2, a.localY - box.height / 2) -
          Math.hypot(b.localX - box.width / 2, b.localY - box.height / 2)
        )).find((p) => (
          p.localX > 50 && p.localX < box.width - 50 && p.localY > 50 && p.localY < box.height - 50
        ));
        return { occupied: point(highest), empty };
      });
      assert.ok(points.empty, `R${resolution}: no visible empty neighbor`);
      await page.evaluate(() => {
        document.querySelector('[data-world-storyline-details]').textContent = 'Click pending';
      });
      await page.mouse.move(points.occupied.x, points.occupied.y);
      await page.waitForTimeout(200);
      await page.mouse.click(points.occupied.x, points.occupied.y);
      await page.waitForTimeout(100);
      assert.match(await control('details').innerText(), new RegExp(points.occupied.cell));
      await page.mouse.move(points.empty.x, points.empty.y);
      await page.waitForTimeout(200);
      await page.mouse.click(points.empty.x, points.empty.y);
      await page.waitForTimeout(100);
      assert.match(await control('details').innerText(), resolution === 14 ? /^0 placed objects/ : /^0 storylines/);
      if (resolution === 14) {
        assert.match(await control('summary').innerText(), /placed objects/);
        assert.match(await control('legend').innerText(), /placed objects/);
        assert.ok(await page.evaluate(() => window.testGlobe.polygonsData().every((feature) => (
          feature.properties.count === (feature.properties.worlds.Forseti?.['0']?.object_count || 0)
        ))));
      }
      await page.screenshot({ path: `/tmp/world-globe-verified-r${resolution}.png` });
      console.log(`R${resolution}:`, pixels);
    }

    await control('resolution').selectOption('7');
    await control('level').selectOption('-1');
    await settle();
    const undergroundNames = await page.evaluate(() => window.testGlobe.htmlElementsData().flatMap((marker) => marker.districts.map((district) => district.name)));
    assert.ok(undergroundNames.includes('Absalom Sewer District'));
    assert.ok(!undergroundNames.includes('North Pole District'));
    assert.match(await control('details').innerText(), /Select a hex/);
    assert.ok(await page.evaluate(() => window.testGlobe.polygonsData().every((feature) => (
      feature.properties.count === (feature.properties.worlds.Forseti?.['-1']?.count || 0)
    ))));
    await control('resolution').selectOption('14');
    await control('highest-density').click();
    await settle();
    assert.ok(await page.evaluate(() => window.testGlobe.polygonsData().every((feature) => (
      feature.properties.count === (feature.properties.worlds.Forseti?.['-1']?.object_count || 0)
    ))));
    assert.match(await control('details').innerText(), /placed objects/);
    await control('resolution').selectOption('7');
    await control('level').selectOption('0');
    await control('zoom').selectOption('1');
    await settle();
    assert.equal(await control('resolution').inputValue(), '7');
    const globalPixels = await inspect();
    assert.ok(globalPixels.blueRatio < 0.01, 'Blue cap covers the global view');
    // Aim at the polar cluster to exercise exact native rings across all longitudes.
    await page.evaluate(() => {
      const globe = window.testGlobe;
      const feature = globe.polygonsData().find((item) => item.properties.center.latitude > 89 && item.properties.count > 0);
      globe.pointOfView({ lat: feature.properties.center.latitude, lng: feature.properties.center.longitude, altitude: 0.0018 }, 0);
    });
    await settle();
    const polarPixels = await inspect();
    await page.screenshot({ path: '/tmp/world-globe-verified-polar.png' });
    assert.ok(polarPixels.blueRatio > 0.001 && polarPixels.blueRatio < 0.3, JSON.stringify(polarPixels));
    assert.ok(await page.evaluate(() => [...document.querySelectorAll('[data-district-family="North Pole"]')]
      .some((marker) => marker.style.display !== 'none' && marker.querySelector('.world-storyline-globe__district-label').textContent.startsWith('North Pole'))));
    await page.evaluate(() => {
      const globe = window.testGlobe;
      const marker = globe.htmlElementsData().find((item) => item.family === 'Absalom' && item.latitude > 39 && item.districts.length > 1);
      globe.pointOfView({ lat: marker.latitude, lng: marker.longitude, altitude: 0.0018 }, 0);
    });
    await settle();
    assert.ok(await page.evaluate(() => [...document.querySelectorAll('[data-district-family="Absalom"] .world-storyline-globe__district-label')]
      .some((label) => {
        const box = label.getBoundingClientRect();
        return label.textContent.includes('districts') && label.title.includes('Absalom Docks') &&
          box.x >= 0 && box.y >= 0 && box.right <= window.innerWidth && box.bottom <= window.innerHeight;
      })));
    await page.mouse.move(20, 20);
    await page.screenshot({ path: '/tmp/world-globe-verified-absalom.png' });
    await control('world').selectOption('Browser fixture');
    await settle();
    assert.equal(await page.evaluate(() => window.testGlobe.htmlElementsData().length), 0);
    assert.equal(await control('level').inputValue(), '2');
    assert.equal(await control('level').locator('option').count(), 1);
    assert.match(await control('summary').innerText(), /1 occupied hexes · 1 unique storylines/);
    assert.equal(await page.evaluate(() => window.testGlobe.polygonsData().filter((feature) => feature.properties.count > 0).length), 1);
    assert.ok(await page.evaluate(() => window.testGlobe.pathsData().length === window.testGlobe.polygonsData().length));
    await control('world').selectOption('Forseti');
    await settle();
    assert.equal(await control('level').inputValue(), '0');
    await control('highest-density').click();
    await settle();
    await page.mouse.move(20, 20);
    await page.screenshot({ path: '/tmp/world-globe-verified-default.png' });
    assert.equal(requests, 1, 'Selector changes must reuse the fetched payload');
    assert.ok(versions.some((version) => version.includes('20261213.12')));
    assert.deepEqual(errors, []);
  }
  finally {
    await browser.close();
  }
});
