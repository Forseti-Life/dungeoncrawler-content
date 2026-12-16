'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const statusCard = read('js/v2/editor/EditorDraftStatusCard.js');
const dungeonShell = read('js/v2/editor/DungeonEditorShell.js');
const roomShell = read('js/v2/editor/RoomEditorShell.js');

assert(
  statusCard.includes('const assigned = Number(finding?.stage);'),
  'Stage findings are grouped by the server-assigned finding.stage.',
);
assert(
  statusCard.includes('editor_finding_stage_missing:'),
  'A finding without a server-assigned stage fails loudly.',
);
assert(
  statusCard.includes('list.dataset.editorStageFindings = \'\';'),
  'Each stage finding list is marked for availability updates.',
);
assert(
  statusCard.includes('notice.dataset.editorWarningNotice = \'\';')
    && statusCard.includes('notice.setAttribute(\'role\', \'status\');'),
  'Each stage finding list renders a status notice for busy explanations.',
);
assert(
  statusCard.includes('renderWarningReview(reviewLink, status);'),
  'Warning review link is still rendered unconditionally.',
);
assert(
  statusCard.includes('const root = link?.closest?.(\'.editor-page\') || null;')
    && statusCard.includes('root.querySelectorAll(\'[data-editor-stage-findings]\')'),
  'Inline warning availability applies to every stage finding list.',
);
assert(
  statusCard.includes('typeof options.onWarningDecision === \'function\'')
    && statusCard.includes('!!options.warningBusy')
    && statusCard.includes('!!options.pendingWarningIds?.has?.(id)'),
  'Warning accept/reopen actions require a decision handler and busy state.',
);
assert(
  !statusCard.includes('districtFindingStage')
    && !statusCard.includes('renderInlineWarningReview')
    && !statusCard.includes('inlineWarnings'),
  'Obsolete inline warning fallback and regex stage grouping are removed.',
);

[dungeonShell, roomShell].forEach((shell, index) => {
  const label = index === 0 ? 'DungeonEditorShell.js' : 'RoomEditorShell.js';
  assert(
    shell.includes("import { renderEditorDraftStatus, setInlineWarningAvailability } from './EditorDraftStatusCard.js?v=20261216-stage-findings-1';"),
    `${label} imports the stage-aware status card.`,
  );
  assert(
    !shell.includes('inlineWarnings'),
    `${label} no longer disables inline stage warnings.`,
  );
  assert(
    shell.includes('findings: status?.findings || this._gm?.context?.validation_summary?.findings || []'),
    `${label} passes server-assigned stage findings to the status card.`,
  );
  assert(
    shell.includes("setInlineWarningAvailability("),
    `${label} updates inline warning availability while busy.`,
  );
  assert(
    !shell.includes("['Validation'"),
    `${label} no longer duplicates the validation summary row in GM context.`,
  );
});

assert(
  dungeonShell.includes("'Waiting on the district editor to finish its current operation.'"),
  'Dungeon editor busy state explains why stage findings are disabled.',
);
assert(
  dungeonShell.includes('onWarningDecision: (id, accepted, snapshot) => this._decideWarning(id, accepted, snapshot)'),
  'Dungeon editor keeps warning decisions wired to the server.',
);
assert(
  roomShell.includes('onReportFinding: (finding) => this._reportFinding(finding)'),
  'Room editor exposes per-finding GM reports.',
);
assert(
  roomShell.includes('`Fix this room validation ${severity}. Finding details: ${JSON.stringify(details)}`'),
  'Room editor reports include the finding context.',
);
assert(
  roomShell.includes("this.container.querySelectorAll('[data-editor-finding-report]').forEach((button) => {")
    && roomShell.includes("'Waiting on the room editor to finish its current operation.'"),
  'Room editor busy state disables finding reports with an explanation.',
);

console.log('=== Editor sidebar stage findings contract ===\nAll editor sidebar stage findings checks passed.');
