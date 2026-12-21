'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const statusCard = read('js/v2/editor/EditorDraftStatusCard.js');
const dungeonShell = read('js/v2/editor/DungeonEditorShell.js');
const roomShell = read('js/v2/editor/RoomEditorShell.js');
const chatClient = read('js/v2/editor/EditorGmChatClient.js');
const storylineBuilder = read('js/gm-storyline-builder.js');
const characterChat = read('js/character-creation-gm-chat.js');
const authorTools = read('templates/dungeon-editor-author-tools.html.twig');

assert(
  chatClient.includes('bindEditorGmComposer')
    && chatClient.includes("event.key === 'ArrowUp'")
    && chatClient.includes('rememberEditorGmMessage'),
  'The shared GM composer remembers sent messages and restores the last one on ArrowUp.',
);
assert(
  dungeonShell.includes('bindEditorGmComposer')
    && roomShell.includes('bindEditorGmComposer')
    && storylineBuilder.includes('bindEditorGmComposer')
    && characterChat.includes('bindEditorGmComposer'),
  'Editor, storyline, and character GM harness composers use shared Enter/ArrowUp behavior.',
);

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
    shell.includes("import { renderEditorDraftStatus, setInlineWarningAvailability }")
      && shell.includes("from './EditorDraftStatusCard.js?v="),
    `${label} imports the stage-aware status card.`,
  );
  assert(
    !shell.includes('inlineWarnings'),
    `${label} no longer disables inline stage warnings.`,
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
  roomShell.includes('findings: status?.findings || this._gm?.context?.validation_summary?.findings || []'),
  'RoomEditorShell.js passes server-assigned stage findings to the status card.',
);
assert(
  dungeonShell.includes('findings: this._allFindings(status)'),
  'DungeonEditorShell.js merges every server finding source before rendering stages.',
);
assert(
  [
    'status?.findings',
    'this._gm?.context?.validation_summary?.findings',
    'this.model?.validation?.findings',
    'this.draft?.validation?.findings',
    'this.publicationReadiness?.blockers',
    'this.publicationReadiness?.validation?.findings',
  ].every((source) => dungeonShell.includes(source)),
  'Dungeon editor stage findings include readiness blockers and draft/model validation sources.',
);
const shellTemplate = read('templates/editor-page-shell.html.twig');
const dungeonTemplate = read('templates/dungeon-editor.html.twig');
const roomTemplate = read('templates/room-editor.html.twig');
assert(
  shellTemplate.includes('status_title|default')
    && shellTemplate.includes('data-editor-status-scope')
    && shellTemplate.includes('data-editor-status-note'),
  'The shared status card supports a scoped heading, scope hint, and cap note.',
);
assert(
  dungeonTemplate.includes("status_title: 'District status'|t")
    && dungeonTemplate.includes('including an incorporated rooms completion stage.'),
  'The district editor labels its status card as district completion with incorporated rooms.',
);
assert(
  roomTemplate.includes("status_title: 'Room status'|t"),
  'The room editor labels its status card as room completion.',
);
assert(
  statusCard.includes('status.room_completion_percent'),
  'The status card reports incorporated room completion percentage.',
);
assert(
  !authorTools.includes('data-dungeon-editor-validation')
    && !authorTools.includes('data-dungeon-editor-validation-list'),
  'Authoring tools no longer renders a separate validation list.',
);
assert(
  authorTools.includes('<p class="room-editor__validation-item" data-dungeon-editor-publish-readiness role="status" aria-live="polite">'),
  'Authoring tools keeps only a status paragraph for publication readiness.',
);
assert(
  dungeonShell.includes('data-dungeon-editor-publish-readiness')
    || dungeonShell.includes('publishReadiness'),
  'Dungeon editor updates the publication readiness status paragraph.',
);
assert(
  !dungeonShell.includes('validationList')
    && !dungeonShell.includes('_renderValidation')
    && !dungeonShell.includes('_validationFindingItem')
    && !dungeonShell.includes('data-dungeon-editor-validation'),
  'Dungeon editor no longer renders validation outside the stages list.',
);
assert(
  dungeonShell.includes("5: '[data-dungeon-editor-room-library]'")
    && dungeonShell.includes("6: '[data-dungeon-editor-publication]'")
    && !dungeonShell.includes('_stageRow(5)')
    && !dungeonShell.includes('stage === 5'),
  'Stage 5 navigates to the publication section now that the validation stage is gone.',
);
assert(
  dungeonShell.includes('editor-page__stage-trigger')
    && dungeonShell.includes('node.hasAttribute(\'data-editor-stage-findings\')')
    && dungeonShell.includes('button.append(...children.filter((node) => !stageFindings.includes(node)))')
    && dungeonShell.includes('row.insertBefore(button, row.firstChild)'),
  'Stage buttons leave finding lists as siblings so finding actions stay interactive.',
);
assert(
  dungeonShell.includes('Resolve ${blockers.length === 1 ? \'it\' : \'them\'} in the stages list.'),
  'Publication readiness directs blockers to the stages list.',
);
assert(
  dungeonShell.includes('[rejected] ${finding.message}${where} (${finding.code})${more}')
    && dungeonShell.includes("this._setStatus(`${prefix}: ${err?.message || 'Unknown error'}${code}${detail}`, 'error')"),
  'Rejected findings are surfaced in the editor status text.',
);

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

assert(
  statusCard.includes('stage.incomplete_checks')
    && statusCard.includes("checks.dataset.editorStageChecks = '';")
    && statusCard.includes("[data-editor-stage-findings], [data-editor-stage-checks]"),
  'Incomplete stage checks render under their stage and are cleared on rerender.',
);
assert(
  dungeonShell.includes("node.hasAttribute('data-editor-stage-checks')")
    && dungeonShell.includes('button.append(...children.filter((node) => !stageFindings.includes(node)))'),
  'Stage buttons leave incomplete check lists as siblings outside the trigger button.',
);
assert(
  statusCard.includes("typeof options.onEditCheckField === 'function'")
    && statusCard.includes('edit.dataset.editorCheckField = field;')
    && statusCard.includes('options.onEditCheckField(Number(stage.stage), field, check)'),
  'Incomplete checks with a field render a button that opens that metadata field.',
);
assert(
  statusCard.includes("typeof options.onReportCheck === 'function'")
    && statusCard.includes('ask.dataset.editorCheckReport = String(check?.id || \'\');')
    && statusCard.includes("ask.textContent = 'Ask the GM to fill it in';")
    && statusCard.includes('options.onReportCheck(Number(stage.stage), check)'),
  'Incomplete checks expose a report action to have the GM fill them in.',
);
assert(
  dungeonShell.includes('onEditCheckField: (stage, field) => this._openAuthoringStage(stage, field)')
    && dungeonShell.includes('onReportCheck: (stage, check) => this._reportCheck(stage, check)')
    && dungeonShell.includes('Complete stage ${Number(stage)} district authoring check:'),
  'Dungeon editor wires incomplete check actions to the metadata field and GM.',
);

console.log('=== Editor sidebar stage findings contract ===\nAll editor sidebar stage findings checks passed.');
