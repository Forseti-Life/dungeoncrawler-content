/**
 * End-to-end character progression and spell-management browser coverage.
 *
 * Run from the module:
 *   node tests/character_progression_browser_test.js
 */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const base = process.env.WIZARD_BASE_URL || 'https://dungeoncrawler.forseti.life';
const site = '/var/www/html/dungeoncrawler';

function drush(...args) {
  return execFileSync(
    site + '/vendor/bin/drush',
    ['--root=' + site + '/web', '--uri=' + base, ...args],
    { cwd: site, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
  ).trim();
}

function quotePhpString(value) {
  return "'" + String(value).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
}

async function main() {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  drush('cr', '--quiet');
  const classes = [
    'fighter', 'barbarian', 'champion', 'monk', 'ranger', 'rogue',
    'swashbuckler', 'gunslinger', 'inventor', 'magus', 'summoner',
    'cleric', 'wizard', 'druid', 'witch', 'bard', 'sorcerer', 'oracle',
    'investigator', 'alchemist',
  ];
  let fixtureIds = [];
  const createCode = `
    $classes = ${JSON.stringify(classes)};
    $db = \\Drupal::database();
    $leveling = \\Drupal::service('dungeoncrawler_content.character_leveling');
    $ids = [];
    foreach ($classes as $class) {
      $level = $class === 'monk' ? 6 : 1;
      $tradition = in_array($class, ['bard','sorcerer','oracle'], TRUE) ? 'divine'
        : (in_array($class, ['wizard','magus'], TRUE) ? 'arcane'
        : (in_array($class, ['cleric'], TRUE) ? 'divine' : ''));
      $casting = in_array($class, ['bard','sorcerer','oracle','summoner'], TRUE)
        ? 'spontaneous'
        : (in_array($class, ['cleric','wizard','witch','druid','magus'], TRUE)
          ? 'prepared'
          : '');
      $subclass = $class === 'summoner' ? 'angel' : ($class === 'magus' ? 'inexorable-iron' : '');
      $data = [
        'step' => 8,
        'name' => 'UI Progression ' . $class,
        'level' => $level,
        'class' => $class,
        'basicInfo' => [
          'name' => 'UI Progression ' . $class,
          'level' => $level,
          'experiencePoints' => $level * 1000,
          'class' => $class,
          'subclass' => $subclass,
        ],
        'abilities' => [
          'strength' => 14, 'dexterity' => 14, 'constitution' => 14,
          'intelligence' => 14, 'wisdom' => 14, 'charisma' => 14,
        ],
        'skills' => [
          'arcana' => 'trained', 'crafting' => 'trained',
          'medicine' => 'trained', 'perception' => 'trained',
        ],
        'subclass' => $subclass,
        'features' => ['classFeatures' => [], 'feats' => [], 'featSelections' => []],
        'resources' => ['hitPoints' => ['current' => 20, 'max' => 20, 'temporary' => 0]],
        'spells' => $casting !== '' ? [
          'tradition' => $tradition,
          'casting_type' => $casting,
          'slots' => ['cantrips' => 5, 'first' => 2],
          'cantrips' => ['detect-magic'],
          'first_level' => ['magic-missile', 'mage-armor'],
          'spell_repertoire' => [],
          'prepared_spells' => [],
          'signature_spells' => [],
        ] : [],
        'lifecycle_state' => 'ready_library',
      ];
      $id = (int) $db->insert('dc_campaign_characters')->fields([
        'uuid' => \\Drupal::service('uuid')->generate(),
        'campaign_id' => 0,
        'character_id' => 0,
        'instance_id' => \\Drupal::service('uuid')->generate(),
        'uid' => 1,
        'name' => $data['name'],
        'level' => $level,
        'ancestry' => 'human',
        'class' => $class,
        'hp_current' => 20,
        'hp_max' => 20,
        'armor_class' => 12,
        'experience_points' => $level * 1000,
        'position_h3' => '',
        'position_world_id' => '',
        'position_level_id' => 0,
        'type' => 'pc',
        'lifecycle_state' => 'ready_library',
        'status' => 1,
        'created' => time(),
        'changed' => time(),
        'character_data' => json_encode($data, JSON_UNESCAPED_SLASHES),
      ])->execute();
      $leveling->adminForceLevelUp((string) $id);
      $ids[$class] = $id;
    }
    $id = (int) $db->insert('dc_campaign_characters')->fields([
      'uuid' => \\Drupal::service('uuid')->generate(),
      'campaign_id' => 0,
      'character_id' => 0,
      'instance_id' => \\Drupal::service('uuid')->generate(),
      'uid' => 1,
      'name' => 'UI Skill Progression',
      'level' => 2,
      'ancestry' => 'human',
      'class' => 'investigator',
      'hp_current' => 20,
      'hp_max' => 20,
      'armor_class' => 12,
      'experience_points' => 2000,
      'position_h3' => '',
      'position_world_id' => '',
      'position_level_id' => 0,
      'type' => 'pc',
      'lifecycle_state' => 'ready_library',
      'status' => 1,
      'created' => time(),
      'changed' => time(),
      'character_data' => json_encode([
        'step' => 8,
        'basicInfo' => [
          'name' => 'UI Skill Progression',
          'level' => 2,
          'experiencePoints' => 2000,
          'class' => 'investigator',
          'subclass' => 'empiricism',
        ],
        'subclass' => 'empiricism',
        'abilities' => [
          'strength' => 10, 'dexterity' => 14, 'constitution' => 14,
          'intelligence' => 18, 'wisdom' => 14, 'charisma' => 10,
        ],
        'skills' => ['arcana' => 'trained', 'society' => 'trained'],
        'features' => ['classFeatures' => [], 'feats' => []],
        'resources' => ['hitPoints' => ['current' => 20, 'max' => 20]],
      ], JSON_UNESCAPED_SLASHES),
    ])->execute();
    $leveling->adminForceLevelUp((string) $id);
    $ids['skill_fixture'] = $id;
    echo json_encode($ids);
  `;
  try {
    const ids = JSON.parse(drush('php:eval', createCode));
    fixtureIds = Object.values(ids);
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.goto(drush('user:login', '--uid=1', '--no-browser'));
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));

    for (const classId of classes) {
      await page.goto(base + '/characters/' + ids[classId]);
      const branch = page.locator(
        '[data-choice-type="branch_choice"] [data-progression-control="branch-choice"]'
      );
      await branch.first().waitFor({ state: 'attached' });
      assert.ok(
        await branch.first().locator('option').count() > 0,
        `${classId} must expose legal branch options`
      );
      let remaining = await branch.count();
      const branchCount = remaining;
      for (let safety = 0; safety < branchCount; safety++) {
        await branch.first().waitFor({ state: 'attached' });
        const current = branch.first();
        const field = await current.getAttribute('data-branch-field');
        assert.ok(field, `${classId} branch field is attached`);
        const optionButton = current.locator(
          'xpath=..'
        ).locator('[data-option-choose]').first();
        await optionButton.waitFor();
        const response = page.waitForResponse((response) =>
          response.url().includes('/level-up/branch-choice')
          && response.request().method() === 'POST'
        );
        await optionButton.click();
        assert.equal((await response).status(), 200);
        await page.waitForFunction((count) =>
          document.querySelectorAll(
            '[data-choice-type="branch_choice"] [data-progression-control="branch-choice"]'
          ).length < count,
          remaining
        );
        remaining = await branch.count();
      }
    }

    await page.goto(base + '/characters/' + ids.wizard);
    const featChoice = page.locator(
      '[data-slot-type="class_feat"][data-progression-control="feat-choice"]'
    );
    await featChoice.waitFor();
    await featChoice.selectOption('cantrip-expansion-wizard');
    const cantripParams = page.locator(
      '[data-choice-type="feat_choice"] select[data-param-name="selected_cantrips"]'
    );
    await cantripParams.waitFor();
    const cantripIds = await cantripParams.locator('option').evaluateAll(
      (options) => options.slice(0, 2).map((option) => option.value)
    );
    assert.equal(cantripIds.length, 2);
    await cantripParams.selectOption(cantripIds);
    await cantripParams.focus();
    assert.equal(
      await cantripParams.evaluate((element) => element === document.activeElement),
      true
    );
    const featResponses = await Promise.all([
      page.waitForResponse((response) =>
        response.url().includes('/level-up/feat')
        && response.request().method() === 'POST'
      ),
      cantripParams.locator(
        'xpath=ancestor::div[@class="dc-sheet__progression-choice"]'
      ).getByRole('button', { name: /apply feat/i }).click(),
    ]);
    assert.equal(
      featResponses[0].status(),
      200,
      await featResponses[0].text()
    );

    await page.reload();
    await page.locator('[data-dc-character-progression]').waitFor();
    assert.equal(
      await page.locator(
        '[data-slot-type="class_feat"][data-progression-control="feat-choice"]'
      ).count(),
      0,
      'A reloaded page must not reoffer the already-applied feat slot.'
    );

    await page.goto(base + '/characters/' + ids.skill_fixture);
    const skill = page.locator(
      '[data-progression-control="skill-increase"]'
    );
    await skill.waitFor();
    await page.waitForFunction(() =>
      Array.from(
        document.querySelectorAll(
          '[data-progression-control="skill-increase"] option'
        )
      ).some((option) => !option.disabled)
    );
    assert.ok(await skill.locator('option:not([disabled])').count() > 0);
    await skill.selectOption('arcana');
    await Promise.all([
      page.waitForResponse((response) =>
        response.url().includes('/level-up/skill-increase')
        && response.request().method() === 'POST'
        && response.status() === 200
      ),
      skill.locator('xpath=ancestor::div').getByRole('button', {
        name: /apply skill increase/i,
      }).click(),
    ]);

    await page.goto(base + '/characters/' + ids.wizard);
    const spellRoot = page.locator('[data-dc-spell-management]');
    await spellRoot.waitFor();
    const prepare = spellRoot.getByRole('button', {
      name: 'Prepare',
      exact: true,
    }).first();
    await prepare.waitFor();
    await Promise.all([
      page.waitForResponse((response) =>
        response.url().includes('/spell-management')
        && response.request().method() === 'POST'
        && response.status() === 200
      ),
      prepare.click(),
    ]);
    await spellRoot.locator(
      '[data-dc-spell-management-message]'
    ).filter({ hasText: /completed|Preparation updated/i }).waitFor();
    await page.reload();
    await page.locator('[data-dc-spell-management]').waitFor();
    await page.waitForFunction(() =>
      document.querySelector(
        '[data-dc-spell-management-summary]'
      )?.textContent.includes('prepared: 1')
    );
    await page.setViewportSize({ width: 390, height: 844 });
    assert.ok(
      await page.evaluate(() =>
        document.documentElement.scrollWidth <= window.innerWidth + 1
      ),
      'Character progression and spell management must not overflow mobile.'
    );
    assert.deepEqual(pageErrors, []);
    console.log('Character progression browser workflow passed for 20 classes.');
  }
  finally {
    await browser.close();
    if (fixtureIds.length) {
      const idList = fixtureIds.join(',');
      drush('php:eval', `
        $db = \\Drupal::database();
        $ids = [${idList}];
        $db->delete('dc_character_advancement')->condition('character_id', $ids, 'IN')->execute();
        $db->delete('dc_campaign_characters')->condition('id', $ids, 'IN')->condition('uid', 1)->execute();
      `);
    }
  }
}

main().catch((error) => {
  console.error(error.stack || error);
  process.exitCode = 1;
});
