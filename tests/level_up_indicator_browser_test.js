const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const base = process.env.WIZARD_BASE_URL
  || 'https://dungeoncrawler.forseti.life';
const site = '/var/www/html/dungeoncrawler';
const target =
  base + '/hexmap?campaign_id=1171&character_id=8500'
  + '&dungeon_level_id=&map_id='
  + '1dec7e19-cc20-4626-872d-4d0be58ddc1e';

function drush(...args) {
  return execFileSync(
    site + '/vendor/bin/drush',
    ['--root=' + site + '/web', '--uri=' + base, ...args],
    {
      cwd: site,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    }
  ).trim();
}

async function assertCharacterSheetPopup(page, locator) {
  const [popup] = await Promise.all([
    page.waitForEvent('popup'),
    locator.click(),
  ]);
  await popup.waitForLoadState('domcontentloaded');
  assert.match(popup.url(), /\/characters\/\d+/);
  await popup.close();
}

async function main() {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  try {
    const page = await browser.newPage({
      viewport: { width: 1440, height: 1000 },
    });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(drush('user:login', '--uid=1', '--no-browser'));
    await page.goto(target);

    await page.waitForFunction(() =>
      !document.querySelector('#chat-level-up-pinned')?.hidden
    );
    assert.match(
      await page.locator('#chat-level-up-pinned').innerText(),
      /Burasco/
    );
    assert.equal(
      await page.locator('#action-rail-level-up-banner').isVisible(),
      true
    );
    await assertCharacterSheetPopup(
      page,
      page.locator('#chat-level-up-sheet-link')
    );
    await assertCharacterSheetPopup(
      page,
      page.locator('#action-rail-actor-card')
    );

    await page.getByRole('tab', { name: 'Actor Roster' }).click();
    await page.waitForFunction(() =>
      !document.querySelector('#char-level-up-banner')?.hidden
    );
    await assertCharacterSheetPopup(
      page,
      page.locator('#char-portrait-wrap')
    );

    await page.getByRole('tab', { name: 'View', exact: true }).click();
    await page.waitForFunction(() =>
      document.querySelectorAll(
        '.actor-level-up-banner--portrait'
      ).length > 0
    );
    await assertCharacterSheetPopup(
      page,
      page.locator('.npc-portrait-card').filter({
        has: page.locator('.actor-level-up-banner--portrait'),
      }).first()
    );
    assert.deepEqual(errors, []);
    console.log(
      'Level-up indicators and character-sheet links passed '
      + 'for chat, action bar, actor roster, and View.'
    );
  }
  finally {
    await browser.close();
  }
}

main().catch((error) => {
  console.error(error.stack || error);
  process.exitCode = 1;
});
