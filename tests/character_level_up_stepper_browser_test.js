const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const base = process.env.WIZARD_BASE_URL
  || 'https://dungeoncrawler.forseti.life';
const site = '/var/www/html/dungeoncrawler';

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

async function main() {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  try {
    const page = await browser.newPage({
      viewport: { width: 1440, height: 1200 },
    });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(drush('user:login', '--uid=1', '--no-browser'));
    await page.goto(base + '/characters/8215');
    await page.waitForFunction(() =>
      document.querySelectorAll(
        '[data-dc-progression-steps] button'
      ).length === 3
    );
    const completedCards = page.locator(
      '.dc-sheet__progression-completed-card'
    );
    if (await completedCards.count()) {
      assert.equal(await completedCards.count(), 3);
      assert.match(
        await page.locator(
          '[data-dc-progression-levels]'
        ).textContent(),
        /Picked:/
      );
      assert.equal(
        await page.locator(
          '[data-dc-progression-status]'
        ).innerText(),
        'Completed'
      );
      assert.ok(await page.locator(
        '.dc-sheet__progression-level'
      ).count() > 0);
      assert.ok(await page.locator(
        '.dc-sheet__progression-level-summary'
      ).count() > 0);
      assert.ok(await page.locator(
        '.dc-sheet__progression-level-reset button'
      ).count() > 0);
      assert.ok(await page.locator(
        '.dc-sheet__feat-item.dc-sheet__card-entry'
      ).count() > 0);
      assert.ok(await page.getByRole(
        'heading',
        { name: 'Features' }
      ).count() > 0);
      assert.equal(await page.getByText(
        'Class Features',
        { exact: true }
      ).count(), 0);
      assert.equal(await page.getByText(
        'Quest Payload',
        { exact: true }
      ).count(), 0);
      const spellSection = page.locator(
        '.dc-sheet__section'
      ).filter({ has: page.getByRole(
        'heading',
        { name: 'Spellcasting', exact: true }
      ) });
      assert.equal(await spellSection.getByText(
        'Metamagic Feats',
        { exact: true }
      ).count(), 0);
      const featSection = page.locator(
        '.dc-sheet__section'
      ).filter({ has: page.getByRole(
        'heading',
        { name: 'Feats', exact: true }
      ) });
      assert.ok(await page.locator(
        '.dc-sheet__progression-tree-label--solo'
      ).count() > 0);
      assert.ok(await page.locator(
        '.dc-sheet__expandable-description'
      ).count() > 0);
      assert.equal(
        await page.locator(
          '[data-dc-debug-section]:visible'
        ).count(),
        0
      );
      assert.ok(await page.locator(
        '.dc-sheet__location-badge'
      ).count() > 0);
      assert.ok(await page.locator(
        '[data-dc-psychology-radar] svg'
      ).count() > 0);
      assert.equal(await page.locator(
        '.dc-sheet__psychology-radar-point'
      ).count(), 5);
      assert.equal(await page.locator(
        '.dc-sheet__psychology-radar-value'
      ).count(), 5);
      assert.equal(
        await page.locator(
          '.dc-sheet__psychology-radar-zero'
        ).textContent(),
        '0'
      );
      assert.equal(
        await page.locator(
          '[data-dc-psychology-radar] ' +
          '.dc-sheet__psychology-radar-legend ' +
          '[data-psychology-axis]'
        ).count(),
        5
      );
      assert.equal(
        await page.locator(
          '.dc-sheet__psychology-radar-label'
        ).count(),
        0
      );
      assert.equal(
        await page.locator(
          '[data-psychology-axis] strong'
        ).first().textContent(),
        '82/100'
      );
      await page.locator(
        '[data-psychology-axis] summary'
      ).first().click();
      assert.match(
        await page.locator(
          '[data-psychology-axis] p'
        ).first().innerText(),
        /0 = Impulse; 100 = Caution/
      );
      assert.ok(await page.locator(
        '.dc-sheet__build-summary .dc-sheet__resource-card'
      ).count() >= 4);
      assert.match(
        await page.locator(
          '.dc-sheet__build-summary'
        ).innerText(),
        /Conjuration/
      );
      assert.match(
        await page.locator(
          '.dc-sheet__build-summary'
        ).innerText(),
        /Familiar/
      );
      assert.ok(await page.locator(
        '.dc-sheet__spell-resource-grid ' +
        '.dc-sheet__resource-card'
      ).count() >= 8);
      assert.match(
        await page.locator(
          '.dc-sheet__spell-resource-grid'
        ).innerText(),
        /Known Spells/i
      );
      assert.match(
        await page.locator(
          '.dc-sheet__spell-resource-grid'
        ).innerText(),
        /Prepared Spells/i
      );
      const unknownSpells = page.locator(
        '[data-dc-spell-known-block] ' +
        '.dc-sheet__unknown-spells'
      );
      assert.equal(
        await unknownSpells.getAttribute('open'),
        null
      );
      await unknownSpells.locator(
        ':scope > summary'
      ).click();
      assert.ok(await unknownSpells.getByRole('button', {
        name: 'Learn',
        exact: true,
      }).count() > 0);
      assert.match(
        await page.locator(
          '[data-dc-progression-steps]'
        ).innerText(),
        /Picked:/
      );
      assert.deepEqual(errors, []);
      console.log(
        'Completed level-up choices remain visible as picked cards.'
      );
      return;
    }
    await page.waitForFunction(() =>
      document.querySelectorAll(
        '.dc-sheet__progression-option'
      ).length > 0
    );
    assert.equal(
      await page.locator(
        '[data-dc-progression-choices] select:visible'
      ).count(),
      0
    );
    assert.equal(
      await page.locator(
        '[data-dc-progression-choices] ' +
        '[data-choice-type="branch_choice"] > ' +
        'button.dc-btn-primary:visible, ' +
        '[data-dc-progression-choices] ' +
        '[data-choice-type="skill_increase"] > ' +
        'button.dc-btn-primary:visible'
      ).count(),
      0
    );
    const overview = await page.locator(
      '[data-dc-progression-overview]'
    ).innerText();
    assert.match(overview, /Target class Wizard/);
    assert.match(overview, /Target level 2/);
    const futureLevels = await page.locator(
      '.dc-sheet__progression-option-meta'
    ).allInnerTexts();
    assert.equal(
      futureLevels.some((meta) =>
        /Level (?:[3-9]|1\d|20)\b/.test(meta)
      ),
      false
    );
    assert.ok(await page.locator(
      '.dc-sheet__progression-option--tree-root'
    ).count() > 0);
    assert.ok(await page.locator(
      '.dc-sheet__progression-tree-start-button'
    ).count() > 0);
    assert.ok(await page.locator(
      '.dc-sheet__progression-option--solo'
    ).count() > 0);
    assert.ok(await page.getByText(
      'Solo Skill',
      { exact: true }
    ).count() > 0);
    const progressionStepsText = await page.locator(
      '[data-dc-progression-steps]'
    ).innerText();
    assert.ok(progressionStepsText.includes('Not picked'));
    if (await page.locator(
      '.dc-sheet__progression-step--complete'
    ).count()) {
      assert.ok(progressionStepsText.includes('Picked:'));
    }
    const expandableTree = page.locator(
      '.dc-sheet__progression-tree-start-button:visible'
    ).first();
    await expandableTree.waitFor();
    assert.equal(
      await page.locator(
        '.dc-sheet__progression-skill-tree:visible'
      ).count(),
      0
    );
    await expandableTree.click();
    assert.equal(await page.locator(
      '.dc-sheet__progression-skill-tree:visible ' +
      '.dc-sheet__progression-skill-tree-node, ' +
      '.dc-sheet__progression-skill-tree:visible ' +
      '.dc-sheet__progression-skill-tree-empty'
    ).count() > 0, true);
    const expands = page.getByRole('button', {
      name: 'Expand description',
    });
    assert.ok(await expands.count() > 0);
    assert.equal(
      await page.locator(
        '.dc-sheet__progression-option-description:visible'
      ).count(),
      0
    );
    await expands.first().click();
    assert.equal(
      await page.locator(
        '.dc-sheet__progression-option-description:visible'
      ).count(),
      1
    );
    const unavailableToggle = page.getByRole('button', {
      name: /^Expand Unavailable \(/,
    }).first();
    await unavailableToggle.waitFor();
    assert.equal(
      await page.locator(
        '.dc-sheet__progression-unavailable-options:visible'
      ).count(),
      0
    );
    await unavailableToggle.click();
    assert.ok(await page.locator(
      '.dc-sheet__progression-unavailable-options:visible'
    ).count() > 0);
    assert.ok(await page.locator(
      '.dc-sheet__progression-unavailable-options ' +
      '.dc-sheet__progression-option-reasons:visible'
    ).count() > 0);

    const stepLabels = await page.locator(
      '[data-dc-progression-steps] button'
    ).allInnerTexts();
    assert.match(stepLabels[0], /^1\. Class Feat/);
    assert.match(stepLabels[1], /^2\. Skill Feat/);
    assert.match(stepLabels[2], /^3\. Arcane Bond/);
    const branch = page.locator(
      '[data-choice-type="branch_choice"]'
    );
    if (await branch.count()) {
      await expectText(branch, /Bonded Item/);
      await expectText(branch, /Familiar/);
      await branch.getByRole('button', {
        name: 'Expand description',
      }).first().click();
      await expectText(branch, /Drain Bonded Item/);
    }
    const unresolvedSkill = page.locator(
      '[data-slot-type="skill_feat"]'
    );
    if (await unresolvedSkill.count()) {
      assert.ok(await unresolvedSkill.locator(
        'xpath=ancestor::div[@class="dc-sheet__progression-choice"]'
      ).locator('.dc-sheet__progression-option').count() > 50);
    }
    assert.deepEqual(errors, []);
    console.log(
      'Character level-up stepper shows all decisions and option details.'
    );
  }
  finally {
    await browser.close();
  }
}

async function expectText(locator, regex) {
  assert.match(await locator.innerText(), regex);
}

main().catch((error) => {
  console.error(error.stack || error);
  process.exitCode = 1;
});
