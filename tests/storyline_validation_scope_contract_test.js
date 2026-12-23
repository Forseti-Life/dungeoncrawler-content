/**
 * @file
 * Contract checks for Q13 scoped validation findings and warning review.
 *
 * Run with: node tests/storyline_validation_scope_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const controller = fs.readFileSync(path.resolve(__dirname, '../src/Controller/GmStorylineBuilderController.php'), 'utf8');
const libraries = fs.readFileSync(path.resolve(__dirname, '../dungeoncrawler_content.libraries.yml'), 'utf8');
const modelContract = fs.readFileSync(path.resolve(__dirname, 'storyline_quest_model_contract_test.js'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function sliceBetween(start, end) {
  const from = script.indexOf(start);
  const to = script.indexOf(end, from + start.length);
  if (from === -1 || to === -1) {
    return '';
  }
  return script.slice(from, to);
}

console.log('\n=== Storyline validation scope contract ===');

const helpersSource = sliceBetween('function scopedFindingStep(', 'function renderCurrentState(');
assert(
  helpersSource.includes('function scopedFindingStep(')
    && helpersSource.includes('function matchReviewableWarning(')
    && helpersSource.includes('function validationFindingsForStep('),
  'scoped finding helpers are present before renderCurrentState',
);

let helpers = null;
try {
  helpers = new Function(`${helpersSource}\nreturn { scopedFindingStep, matchReviewableWarning, validationFindingsForStep };`)();
} catch (error) {
  assert(false, `scoped finding helpers evaluate: ${error.message}`);
}
const { scopedFindingStep, matchReviewableWarning, validationFindingsForStep } = helpers || {};

if (helpers) {
  const warningId = 'a'.repeat(64);
  const warningMessage = 'Task has no linked objective';
  const status = {
    validation_stages: [{
      stage: 'task_contracts',
      errors: [],
      warnings: [],
      findings: [{
        code: 'task_missing_objective',
        severity: 'warning',
        path: '/process_flow/tasks/0',
        message: warningMessage,
        object_ref: { type: 'task', id: 'task-1' },
        actions: [{ label: 'Open task', action: 'focus_task', payload: {} }],
      }],
    }],
    reviewable_warnings: {
      [warningId]: {
        id: warningId,
        message: warningMessage,
        code: 'task_missing_objective',
        accepted: true,
      },
    },
  };

  const taskFindings = validationFindingsForStep(status, 2);
  assert(
    taskFindings.some((entry) => entry.severity === 'warning'
      && entry.message === warningMessage
      && entry.finding?.path === '/process_flow/tasks/0'
      && entry.finding?.object_ref?.id === 'task-1'),
    'scoped finding renders in the Stage 2 panel even when omitted from warnings',
  );

  const filteredStatus = {
    validation_stages: [{
      stage: 'actor_character_sheets',
      errors: [],
      warnings: [],
      findings: [{
        code: 'actor_missing_sheet',
        severity: 'warning',
        path: '/actors/0',
        message: 'Institution actor missing sheet',
        object_ref: { type: 'actor', id: 'actor-1' },
      }],
    }],
    reviewable_warnings: {
      [warningId]: {
        id: warningId,
        message: 'Institution actor missing sheet',
        code: 'actor_missing_sheet',
        accepted: true,
      },
    },
  };
  const actorStatus = {
    validation_stages: [{
      stage: 'actor_character_sheets',
      errors: [],
      warnings: [],
      findings: [{
        code: 'actor_missing_sheet',
        severity: 'warning',
        path: '/actors/1',
        message: 'Actor missing character sheet',
        object_ref: { type: 'actor', id: 'actor-2' },
      }],
    }],
    reviewable_warnings: {
      [warningId]: {
        id: warningId,
        message: 'Actor missing character sheet',
        code: 'actor_missing_sheet',
        accepted: true,
      },
    },
  };
  assert(
    validationFindingsForStep(filteredStatus, 3).some((entry) => entry.message === 'Institution actor missing sheet')
      && validationFindingsForStep(actorStatus, 4).some((entry) => entry.message === 'Actor missing character sheet'),
    'accepted warning remains visible in the owning object stage',
  );

  const reviewableOnlyStatus = {
    validation_stages: [{
      stage: 'district_room_validation',
      errors: [],
      warnings: [],
      findings: [],
    }],
    reviewable_warnings: {
      [warningId]: {
        id: warningId,
        message: 'Room is unreachable',
        code: 'room_unreachable',
        accepted: true,
        path: '/districts/0/rooms/0',
      },
    },
  };
  assert(
    validationFindingsForStep(reviewableOnlyStatus, 5).some((entry) => entry.severity === 'warning'
      && entry.message === 'Room is unreachable'
      && entry.finding?.code === 'room_unreachable'),
    'accepted reviewable warning shows in its scoped object stage when server omits it from stage warnings',
  );

  const matched = matchReviewableWarning(
    { reviewable_warnings: { [warningId]: { id: warningId, message: warningMessage, code: '', accepted: true } } },
    warningMessage,
    { code: 'task_missing_objective' },
  );
  const matchedById = matchReviewableWarning(
    { reviewable_warnings: { [warningId]: { id: warningId, message: 'Other copy', code: '', accepted: true } } },
    warningMessage,
    { id: warningId },
  );
  assert(
    matched.length === 2 && matched[0] === warningId && matched[1].accepted === true
      && matchedById.length === 2 && matchedById[0] === warningId,
    'reviewable warning lookup matches by message or finding id',
  );
  assert(
    scopedFindingStep({ object_ref: { type: 'task', id: 'task-1' } }) === 2
      && scopedFindingStep({ path: '/districts/0/rooms/0' }) === 5,
    'scoped finding step follows object_ref and pointer paths',
  );

  const refreshFailure = {
    validation_stages: [{
      stage: 'status_refresh',
      warnings: [],
      errors: ['Draft status refresh failed (HTTP 503). Reload the page to retrieve current findings.'],
      findings: [{
        code: 'status_refresh_failed',
        severity: 'error',
        message: 'Draft status refresh failed (HTTP 503). Reload the page to retrieve current findings.',
      }],
    }],
    reviewable_warnings: {},
  };
  const failureFindings = validationFindingsForStep(refreshFailure, 8);
  assert(
    failureFindings.some((entry) => entry.severity === 'error'
      && entry.message.includes('Draft status refresh failed')),
    'status refresh failure renders as a visible validation error finding',
  );
}

const validationList = sliceBetween('function validationFindingsForStep(', 'function renderCurrentState(');
assert(
  validationList.includes('Object.values(status?.reviewable_warnings || {}).forEach')
    && validationList.includes('row?.accepted !== true')
    && validationList.includes('findingsByMessage.forEach'),
  'step validation keeps accepted and scoped findings alongside stage warnings',
);

const sectionBlock = sliceBetween('function renderSectionValidation(', 'function pointerSegments(');
assert(
  sectionBlock.includes('matchReviewableWarning(status, message, finding)')
    && sectionBlock.includes("action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning';")
    && sectionBlock.includes('decideWarning(warningId, row.accepted, status)'),
  'section validation renders reopen and accept actions for matched reviewable warnings',
);

const validationResult = sliceBetween('function renderValidationResult(', 'async function renderNarrativeAnalysis(');
assert(
  validationResult.includes('reviewableWarnings')
    && validationResult.includes('Object.entries(reviewableWarnings).forEach')
    && validationResult.includes('appendWarningAction(warningItem, row.message')
    && validationResult.includes("action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning';")
    && validationResult.includes('decideWarning(warningId, row.accepted, storylineWarningStatus)')
    && validationResult.includes('const findings = Array.isArray(stage?.findings)'),
  'validation result summary renders stage findings and reopen actions for accepted warnings',
);

const refreshBlock = sliceBetween('async function refreshCurrentDraftState(', 'function refreshStatusOnReturn(');
assert(
  refreshBlock.includes('renderCurrentState(draft.current_state, storylineStatusElements);')
    && refreshBlock.includes('renderStatusRefreshFailure(')
    && refreshBlock.includes('Draft status refresh failed')
    && refreshBlock.includes('response.status')
    && refreshBlock.includes('error?.message')
    && !refreshBlock.includes('Keep the last rendered status'),
  'refresh failure surfaces a visible error instead of retaining stale findings',
);
assert(
  script.includes('function renderStatusRefreshFailure(message)')
    && script.includes("stage: 'status_refresh'")
    && script.includes('refresh_error: message')
    && script.includes('Draft status refresh failed. Reload the page to retrieve current findings.')
    && script.includes('if (statusRefreshFailed)')
    && script.includes("if (statusRefreshFailed) {\n            return { disabled: true, notice: 'Draft status refresh failed. Reload the page before reviewing warnings.' };"),
  'refresh failure replaces stale status findings and blocks stale warning decisions',
);

const validateBlock = sliceBetween('async function validateTemplateDraft(', 'async function publishTemplate(');
assert(
  validateBlock.includes('const failureErrors = errors.length ? errors : [failureMessage];')
    && validateBlock.includes("setPublishStatus(`Validation could not complete: ${failureMessage}`, 'error');")
    && validateBlock.includes('renderCurrentState(null, storylineStatusElements);'),
  'validate failure always renders a visible error and clears stale status findings',
);

assert(
  /gm-storyline-builder:\s*\n\s+version:\s+20261223-placement-validation-prompts-1\b/.test(libraries)
    && /20261223-placement-validation-prompts-1\\b/.test(modelContract),
  'builder library version and contract literal are bumped together for Q14',
);

const step8Start = controller.indexOf('data-step-panel="8"');
const step8End = controller.indexOf('</section>', step8Start);
const step8Panel = step8Start !== -1 && step8End !== -1 ? controller.slice(step8Start, step8End) : '';
assert(
  step8Panel.includes('Step 8 · Automatic Validation')
    && step8Panel.includes('<input type="hidden" data-field="generation_orchestration">')
    && step8Panel.includes('<input type="hidden" data-field="validation_orchestration">')
    && !/<textarea[^>]*data-field="(generation|validation)_orchestration"/.test(step8Panel)
    && step8Panel.includes('data-step-next="9"')
    && !controller.includes('Composition & Validation'),
  'builder Step 8 presents automatic validation without orchestration inputs',
);

process.exitCode = failed ? 1 : 0;
