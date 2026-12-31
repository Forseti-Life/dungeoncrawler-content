const assert = require('assert');
const fs = require('fs');
const path = require('path');

const shell = fs.readFileSync(
  path.join(__dirname, '../js/v2/GameShell.js'),
  'utf8'
);
assert(shell.includes('this._actorQueuedMoves ??= new Map()'));
assert(shell.includes('this._actorWaitingMoves ??= new Map()'));
assert(shell.includes('{ suppressNativeMovementRefresh: true }'));
assert(shell.includes("moveLog('scope-refresh-requested', finalClientPlacement)"));
assert(shell.includes('await this.syncCoordinatorStateFromServer('));
assert(shell.includes("moveLog('runtime-state-hydrated'"));
assert(shell.includes("moveLog('authoritative-refresh-required'"));
assert(!shell.includes("source: 'prediction'"));
assert(!shell.includes('_reapplyPredictedMove'));
assert(shell.includes('_resumeH3WaitingMoves'));
assert(!shell.includes('Waiting for server confirmation to move'));
assert(!shell.includes('showPendingMove?.(entity, q, r)'));
assert(!shell.includes('clearPendingMove?.(entity, movementConfirmed)'));
assert(shell.includes('move confirmed.'));
assert(shell.includes("retryable ? 'Move paused' : 'Move rejected'"));
assert(shell.includes('this._actorMovesPending ??= new Set()'));

console.log('movement path animation feedback contract passed');
