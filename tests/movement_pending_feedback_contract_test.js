const assert = require('assert');
const fs = require('fs');
const path = require('path');

const shell = fs.readFileSync(
  path.join(__dirname, '../js/v2/GameShell.js'),
  'utf8'
);
const tokens = fs.readFileSync(
  path.join(__dirname, '../js/v2/canvas/HexTokenRenderer.js'),
  'utf8'
);

assert(shell.includes('showPendingMove?.(entity, q, r)'));
assert(shell.includes('clearPendingMove?.(entity, movementConfirmed)'));
assert(shell.includes('{ suppressNativeMovementRefresh: true }'));
assert(shell.includes("moveLog('scope-refresh-requested', finalClientPlacement)"));
assert(shell.includes('await this.syncCoordinatorStateFromServer('));
assert(shell.includes("moveLog('runtime-state-hydrated'"));
assert(shell.includes("moveLog('authoritative-refresh-required'"));
assert(shell.includes('Waiting for server confirmation'));
assert(shell.includes('Server confirmed ${actorLabel}'));
assert(shell.includes('move confirmed.'));
assert(shell.includes('Move rejected (${response.status}): ${rejection}'));
assert(shell.includes('this._actorMovesPending ??= new Set()'));
assert(tokens.includes('showPendingMove(entity, q, r)'));
assert(tokens.includes('pendingMoveIndicator'));
assert(tokens.includes('clearPendingMove(entity, confirmed = false)'));

console.log('movement pending feedback contract passed');
