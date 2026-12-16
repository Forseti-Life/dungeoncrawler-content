'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const statusCard = read('js/v2/editor/EditorDraftStatusCard.js');
const dungeonShell = read('js/v2/editor/DungeonEditorShell.js');
const guide = read('src/Service/EditorGm/DungeonValidationTroubleshootingGuide.php');

assert(statusCard.includes('Report this error to the GM'), 'District errors expose a report-to-GM action');
assert(statusCard.includes('Report this warning to the GM'), 'District warnings expose a report-to-GM action');
assert(!dungeonShell.includes('_validationFindingItem'), 'Validation and publication blockers are rendered by the stage status card');
assert(
  dungeonShell.includes('onReportFinding: (finding) => this._reportFinding(finding)'),
  'Stage findings expose the same report-to-GM action',
);
assert(dungeonShell.includes('Finding details: ${JSON.stringify(details)}'), 'Reports preserve the structured finding for the GM');
assert(dungeonShell.includes('_reportFinding(finding)'), 'Every report route is grounded in the exact clicked finding');
assert(guide.includes("'district_level_transition_missing' => 'repair_district_level_transition'"), 'The GM maps the canonical-H3 error to its repair tool');
assert(
  statusCard.includes('Number(finding?.stage)') && !statusCard.includes('districtFindingStage'),
  'Findings render under the server-declared stage with no client code regex mapping',
);

console.log('=== District validation GM reports ===\nAll district report contract assertions passed.');
