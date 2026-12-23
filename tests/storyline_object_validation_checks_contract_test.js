/**
 * @file
 * Contract checks for storyline builder object validation checks and creative prompts.
 *
 * Run with: node tests/storyline_object_validation_checks_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const css = fs.readFileSync(path.resolve(__dirname, '../css/editor-page.css'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

console.log('\n=== Storyline builder object validation checks ===');

const helperStart = script.indexOf('// ---- Object validation check helpers ----');
const helperEnd = script.indexOf('function parseCommaList(', helperStart);
const helperSource = helperStart >= 0 && helperEnd > helperStart
  ? script.slice(helperStart, helperEnd)
  : '';
const helpers = helperSource
  ? new Function(`${helperSource}\nreturn {
      normalizeValidationChecks,
      summarizeValidationChecks,
      validationCheckDetail,
      validationCheckStateLabel,
      validationResolutionLabel,
      validationRouteLabel,
      validationCheckMetaParts,
      validationCheckSummaryText,
      validationCheckOutstandingText,
      isCreativeUserInputCheck,
      validationCheckBlocksPublish,
      imageTargetsForRow,
      inheritedImagePreview,
      hierarchyRowForObject,
      validationPercentForRow,
      collectValidationSeverityEntries,
      creativeActionItemsFromState,
      assistantWorklistPlan,
    };`)()
  : null;

assert(Boolean(helpers), 'validation check helper block is extractable');

if (helpers) {
  const checks = helpers.normalizeValidationChecks([
    {
      check_id: 'image:actor:a1',
      check_type: 'image',
      label: 'Actor image',
      detail: 'Generate an actor portrait.',
      state: 'warn',
      blocks_publish: false,
      counts_toward_completion: true,
      route: 'image_editor',
      resolution: 'creative',
      finding_code: 'generated_image_missing',
    },
    {
      check_id: 'canon:objective:o1',
      check_type: 'canonical',
      label: 'Canonical objective link',
      detail: 'Resolve the canonical objective.',
      state: 'fail',
      blocks_publish: true,
      route: 'objective_editor',
      resolution: 'automated',
    },
    {
      check_id: 'identity:institution:i1',
      check_type: 'identity',
      label: 'Institution identity',
      detail: 'Name the institution.',
      state: 'fail',
      blocks_publish: true,
      route: 'institution_editor',
      resolution: 'creative',
    },
    {
      check_id: 'image:institution:i1',
      check_type: 'image',
      label: 'Institution image',
      detail: 'Background institution is not published.',
      state: 'na',
      applicable: false,
      blocks_publish: false,
      resolution: 'creative',
    },
    {
      check_id: 'flow:actor:a1',
      check_type: 'flow',
      label: 'Actor flow',
      detail: 'Actor flow needs a path.',
      state: 'warn',
      blocks_publish: false,
      resolution: 'creative',
    },
  ]);

  assert(
    checks.length === 5
      && checks[0].state === 'fail'
      && checks[1].state === 'fail'
      && checks[2].check_id === 'flow:actor:a1'
      && checks[3].check_id === 'image:actor:a1'
      && checks[4].state === 'na',
    'checks sort fails first, warnings after fails, structural before images, N/A last',
  );
  assert(
    helpers.validationCheckStateLabel('pass') === 'Pass'
      && helpers.validationCheckStateLabel('warn') === 'Warning'
      && helpers.validationCheckStateLabel('na') === 'N/A'
      && helpers.validationCheckStateLabel('fail') === 'Fail',
    'check states map to display labels including N/A',
  );
  assert(
    helpers.validationResolutionLabel('creative') === 'Creative input needed'
      && helpers.validationResolutionLabel('automated') === 'Automatic check'
      && helpers.validationResolutionLabel('editorial') === 'Editorial review',
    'resolution labels distinguish creative, automated, and editorial checks',
  );
  assert(
    helpers.validationRouteLabel('image_editor') === 'Image editor'
      && helpers.validationCheckMetaParts({ state: 'warn', resolution: 'creative', route: 'image_editor', blocks_publish: false }).join(' | ') === 'Creative input needed | Route: Image editor | Publishing allowed'
      && helpers.validationCheckMetaParts({ state: 'fail', resolution: 'automated', blocks_publish: true }).includes('Blocks publishing'),
    'check meta shows resolution, route, and publish impact',
  );

  const summary = helpers.summarizeValidationChecks(checks);
  assert(
    summary.total === 4
      && summary.passed === 0
      && summary.errors.length === 2
      && summary.warnings.length === 2
      && summary.notApplicable.length === 1
      && summary.naReasons[0].reason === 'Background institution is not published.'
      && summary.percent === 0,
    'percentages exclude N/A checks while still exposing their reasons',
  );
  assert(
    helpers.validationCheckDetail({ state: 'na', detail: '' }) === 'Not applicable.',
    'N/A checks without detail display a fallback reason',
  );

  const partial = helpers.summarizeValidationChecks([
    { check_id: 'a', state: 'pass' },
    { check_id: 'b', state: 'pass' },
    { check_id: 'c', state: 'pass' },
    { check_id: 'd', state: 'pass' },
    { check_id: 'e', state: 'pass' },
    { check_id: 'f', state: 'pass' },
    { check_id: 'g', state: 'fail' },
  ]);
  assert(partial.percent === 86 && partial.percent < 100, 'incomplete checks cap percentage below 100');
  const complete = helpers.summarizeValidationChecks([
    { check_id: 'a', state: 'pass' },
    { check_id: 'b', state: 'pass', counts_toward_completion: false },
  ]);
  assert(complete.percent === 100 && complete.total === 1, 'all passing counted checks reach 100 percent');
  const naOnly = helpers.summarizeValidationChecks([{ check_id: 'a', state: 'na' }]);
  assert(naOnly.percent === 100 && naOnly.total === 0, 'all-N/A checks do not penalize completion');

  const imageCheck = checks.find((check) => check.check_id === 'image:actor:a1');
  const objectiveCheck = checks.find((check) => check.check_id === 'canon:objective:o1');
  const institutionCheck = checks.find((check) => check.check_id === 'identity:institution:i1');
  const flowCheck = checks.find((check) => check.check_id === 'flow:actor:a1');
  assert(
    helpers.validationCheckBlocksPublish(imageCheck) === false
      && helpers.validationCheckBlocksPublish(objectiveCheck) === true
      && imageCheck.blocks_publish === false,
    'warnings allow publishing while blocking fails stop it',
  );
  assert(
    helpers.isCreativeUserInputCheck(imageCheck) === true
      && helpers.isCreativeUserInputCheck(institutionCheck) === true
      && helpers.isCreativeUserInputCheck(flowCheck) === false
      && helpers.isCreativeUserInputCheck(objectiveCheck) === false
      && helpers.isCreativeUserInputCheck(checks[4]) === false
      && helpers.isCreativeUserInputCheck({ ...imageCheck, state: 'pass' }) === false,
    'only non-flow creative findings become user input requests',
  );
  assert(
    helpers.validationCheckSummaryText(summary) === '0/4 checks passed · 2 errors · 2 warnings · 1 N/A'
      && helpers.validationCheckSummaryText(naOnly) === '0/0 checks passed · 1 N/A'
      && helpers.validationCheckSummaryText({ checks: [] }) === 'No validation checks available yet.',
    'summary text indicates check counts and N/A entries',
  );
  assert(
    helpers.validationCheckOutstandingText(partial).includes('6/7 passed')
      && helpers.validationCheckOutstandingText(partial).includes('g')
      && helpers.validationCheckOutstandingText(complete) === 'Validation checks: 1/1 passed.',
    'outstanding summary names unfinished checks',
  );

  const legacyChecks = helpers.normalizeValidationChecks({ has_goal: true, has_rewards: false });
  assert(
    legacyChecks.length === 2
      && legacyChecks.some((check) => check.check_id === 'has_goal' && check.check_type === 'legacy' && check.state === 'pass')
      && legacyChecks.some((check) => check.check_id === 'has_rewards' && check.check_type === 'legacy' && check.state === 'fail'),
    'legacy boolean validation maps remain readable',
  );

  const imageRow = {
    actor_id: 'a1',
    image_check: {
      check_id: 'image:actor:a1',
      check_type: 'image',
      label: 'Actor image',
      state: 'warn',
      resolution: 'creative',
      finding_code: 'generated_image_missing',
      evidence: {
        targets: [
          { type: 'actor', id: 'a1', role: 'primary' },
          { type: 'actor', id: 'a2', role: 'secondary' },
        ],
      },
    },
  };
  const actorRow = {
    objective_id: 'o1',
    validation_checks: [
      { check_id: 'canon:objective:o1', check_type: 'canonical', state: 'fail', resolution: 'automated', evidence: { targets: [{ type: 'quest', id: 't1' }] } },
      { check_id: 'image:objective:o1', check_type: 'image', state: 'warn', resolution: 'creative', evidence: { targets: [{ type: 'room', id: 'r1', role: 'scene' }] } },
    ],
  };
  assert(
    helpers.imageTargetsForRow(imageRow, 'actor').length === 2
      && helpers.imageTargetsForRow(actorRow, 'objective')[0].type === 'room',
    'image targets are read from direct image checks and validation evidence',
  );
  const cache = new Map([['actor:a2', '/img/a2.png']]);
  const inherited = helpers.inheritedImagePreview(imageRow, 'actor', cache);
  assert(
    inherited.url === '/img/a2.png'
      && inherited.key === 'actor:a2'
      && inherited.inherited === true
      && inherited.target.role === 'secondary',
    'inherited previews reuse an already cached target image',
  );
  const pendingFresh = helpers.inheritedImagePreview(
    { objective_id: 'o1', image_check: { evidence: { targets: [{ type: 'room', id: 'r1' }] } } },
    'objective',
    new Map(),
  );
  assert(
    pendingFresh.url === ''
      && pendingFresh.pendingKeys.join(',') === 'room:r1',
    'uncached fetchable image targets are queued for loading',
  );
  assert(
    inherited.pendingKeys.length === 0,
    'cached inherited image targets need no fetch',
  );

  const passingActorChecks = ['canon', 'dependency', 'flow', 'image'].map((checkType) => ({
    check_id: `${checkType}:actor:a1`,
    state: 'pass',
    applicable: true,
    counts_toward_completion: true,
  }));
  const hierarchy = {
    actors: [{ actor_id: 'a1', completion_percent: 0, validation_checks: passingActorChecks }],
    objectives: [actorRow],
  };
  assert(
    helpers.hierarchyRowForObject(hierarchy, 'actor', 'a1')?.actor_id === 'a1'
      && helpers.hierarchyRowForObject(hierarchy, 'objective', 'missing') === null
      && helpers.validationPercentForRow(hierarchy.actors[0]) === 100
      && helpers.validationPercentForRow(actorRow) === 0,
    'hierarchy rows resolve validation percentages for object cards',
  );

  const validationState = {
    hierarchy: {
      actors: [{ actor_id: 'a1', validation_checks: checks }],
      institutions: [{ institution_id: 'i1', validation_checks: [institutionCheck] }],
      objectives: [actorRow],
      creative_findings: [],
    },
    next_steps: [],
    missing_content: ['At least one district binding'],
  };
  const validation = {
    errors: [
      { code: 'storyline_objective_canonical_missing', message: 'Objective needs canonical link.', resolution: 'automated' },
      { code: 'na_finding', message: 'N/A finding', state: 'na' },
    ],
    warnings: [
      { code: 'generated_image_missing', message: 'Actor image missing.', resolution: 'creative', route: 'image_editor' },
      { code: 'unresolved_flow', message: 'Unresolved flow noise.', resolution: 'automated' },
    ],
    stages: [
      {
        stage: 'objectives',
        findings: [
          { code: 'na_stage_finding', message: 'N/A stage finding', state: 'na', severity: 'warning' },
        ],
      },
    ],
  };
  const creative = helpers.creativeActionItemsFromState(validationState, validation);
  assert(
    creative.some((item) => item.code === 'generated_image_missing' && item.is_image === true)
      && creative.some((item) => item.entity_type === 'institution' && item.code === '')
      && !creative.some((item) => item.message === 'Unresolved flow noise.')
      && !creative.some((item) => item.message === 'Actor flow needs a path.'),
    'creative action list includes only creative findings and excludes flow noise',
  );
  const uniqueCreative = helpers.creativeActionItemsFromState(
    {
      hierarchy: {
        actors: [],
        institutions: [],
        objectives: [],
        creative_findings: [
          { entity_type: 'actor', entity_id: 'a1', prompt: 'Describe the actor.', resolution: 'creative' },
          { entity_type: 'actor', entity_id: 'a1', prompt: 'Describe the actor.', resolution: 'creative' },
          { entity_type: 'actor', entity_id: 'a2', prompt: 'Fixed automatically.', resolution: 'automated' },
        ],
      },
    },
    { errors: [], warnings: [], stages: [] },
  );
  assert(
    uniqueCreative.length === 1 && uniqueCreative[0].message === 'Describe the actor.',
    'creative action items dedupe repeated prompts and skip automated findings',
  );

  const plan = helpers.assistantWorklistPlan(validationState, validation);
  assert(
    plan.creativeCount > 0
      && plan.missingCount === 1
      && plan.systemErrors.some((entry) => entry.message === 'Objective needs canonical link.')
      && !plan.systemErrors.some((entry) => entry.message === 'N/A finding')
      && plan.systemWarnings.some((entry) => entry.message === 'Unresolved flow noise.')
      && !plan.systemWarnings.some((entry) => entry.message === 'Actor image missing.')
      && !plan.systemWarnings.some((entry) => entry.message === 'N/A stage finding'),
    'assistant worklist separates creative prompts from system errors and excludes N/A findings',
  );

  const placementMessage = "Objective 'objective-enter-blackroot-camp' has no location target.";
  const placementPlan = helpers.assistantWorklistPlan(
    { hierarchy: { actors: [], institutions: [], objectives: [], creative_findings: [] }, missing_content: [], next_steps: [] },
    {
      errors: [
        { code: 'storyline_objective_placement_invalid', message: placementMessage, route: 'draft_operation', resolution: 'automated' },
        { code: 'na_placement', state: 'na', message: "Objective 'objective-skipped' has no location target." },
        { code: 'storyline_objective_canonical_missing', message: 'Objective needs canonical link.', resolution: 'automated' },
      ],
      warnings: [],
      stages: [],
    },
  );
  assert(
    placementPlan.creative.some((entry) => entry.message === placementMessage
      && entry.code === 'storyline_objective_placement_invalid'
      && entry.route === 'draft_operation'
      && entry.resolution === 'creative'
      && entry.blocks_publish === true)
      && !placementPlan.creative.some((entry) => entry.message === "Objective 'objective-skipped' has no location target.")
      && !placementPlan.systemErrors.some((entry) => entry.message === placementMessage)
      && placementPlan.systemErrors.some((entry) => entry.message === 'Objective needs canonical link.'),
    'assistant worklist promotes placement errors into grounded prompts and leaves automated errors as system work',
  );

  const severityEntries = helpers.collectValidationSeverityEntries(
    {
      warnings: [
        { code: 'generated_image_missing', message: 'Image missing.', route: 'image_editor' },
        { code: 'structure', message: 'Structure warning.' },
      ],
    },
    'warning',
  );
  assert(
    severityEntries.map((entry) => entry.message).join(' | ') === 'Structure warning. | Image missing.',
    'warning ordering keeps structural findings before image findings',
  );
}

assert(
  script.includes('gm-storyline-wizard__compact-object-no-image')
    && script.includes("'No image yet'")
    && script.includes('renderValidationCheckDetails')
    && script.includes('dataset.objectChecks')
    && script.includes('mountObjectPreview')
    && script.includes('objectValidationRow')
    && script.includes('validationCheckStateLabel')
    && script.includes('creativeActionItemsFromState')
    && script.includes('assistantWorklistPlan')
    && script.includes('dataset.creativePrompts')
    && script.includes('gm-storyline-wizard__outline-objective')
    && script.includes('gm-storyline-wizard__outline-objectives')
    && script.includes('gm-storyline-wizard__assistant-needs-input'),
  'builder renders check details, N/A states, inherited previews, and creative prompts',
);

assert(
  css.includes('.editor-page--storyline-editor .editor-page__check-state--na')
    && css.includes('.editor-page--storyline-editor .editor-page__check-row--warn')
    && css.includes('.editor-page--storyline-editor .editor-page__check-row--fail')
    && css.includes('.editor-page--storyline-editor .gm-storyline-wizard__compact-object-no-image')
    && css.includes('.editor-page--storyline-editor .gm-storyline-wizard__outline-objective')
    && css.includes('.editor-page--storyline-editor .gm-storyline-wizard__outline-card header')
    && css.includes('.editor-page--storyline-editor .gm-storyline-wizard__assistant-needs-input'),
  'editor styles scope check rows, N/A pills, preview placeholders, and creative prompt lists',
);

process.exitCode = failed ? 1 : 0;
