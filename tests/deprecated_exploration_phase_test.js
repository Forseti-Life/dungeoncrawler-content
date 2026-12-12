const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const coordinator = fs.readFileSync(path.join(root, 'src/Service/GameCoordinatorService.php'), 'utf8');
const controller = fs.readFileSync(path.join(root, 'src/Controller/GameCoordinatorController.php'), 'utf8');
const browserCoordinator = fs.readFileSync(path.join(root, 'js/game-coordinator/GameCoordinator.js'), 'utf8');
const phaseManager = fs.readFileSync(path.join(root, 'js/game-coordinator/PhaseManager.js'), 'utf8');
const coordinatorApi = fs.readFileSync(path.join(root, 'js/game-coordinator/GameCoordinatorApi.js'), 'utf8');
const encounterHandler = require('./helpers/php-source.js').readEncounterPhaseHandlerSource();
const campaignClock = fs.readFileSync(path.join(root, 'src/Service/CampaignClockService.php'), 'utf8');
const campaignTimeResolver = fs.readFileSync(path.join(root, 'src/Service/CampaignTimeResolverService.php'), 'utf8');
const explorationHandler = fs.readFileSync(path.join(root, 'js/game-coordinator/phases/ExplorationPhaseHandler.js'), 'utf8');
const navigationSystem = fs.readFileSync(path.join(root, 'js/v2/systems/NavigationSystem.js'), 'utf8');
const actionRailPanel = fs.readFileSync(path.join(root, 'js/v2/panels/ActionRailPanel.js'), 'utf8');
const chatPanel = fs.readFileSync(path.join(root, 'js/v2/panels/ChatPanel.js'), 'utf8');
const navigatePanel = fs.readFileSync(path.join(root, 'js/v2/services/action-rail-navigate-panel-service.js'), 'utf8');
const install = fs.readFileSync(path.join(root, 'dungeoncrawler_content.install'), 'utf8');
const docs = fs.readFileSync(path.join(root, 'GAMEPLAY_ORCHESTRATION_ARCHITECTURE.md'), 'utf8');
const readme = fs.readFileSync(path.join(root, 'README.md'), 'utf8');

let passed = 0;
let failed = 0;

function assert(condition, label) {
  if (condition) {
    passed++;
    console.log(`  ✓ ${label}`);
  } else {
    failed++;
    console.log(`  ✗ FAIL: ${label}`);
  }
}

console.log('\n=== Deprecated exploration phase guardrails ===');

assert(
  coordinator.includes("protected const DEFAULT_ACTIVE_PHASE = 'encounter';")
    && coordinator.includes("'phase' => self::DEFAULT_ACTIVE_PHASE"),
  'new game state defaults to encounter, not exploration'
);

assert(
  coordinator.includes("protected const DEPRECATED_PHASES = ['exploration'];")
    && !coordinator.includes("$this->phaseHandlers['exploration'] = $exploration_handler;"),
  'ExplorationPhaseHandler remains available for reuse but is not registered as an active phase'
);

assert(
  coordinator.includes("Phase '$target_phase' is deprecated and disabled")
    && coordinator.includes("'encounter' => []")
    && !coordinator.includes("'encounter' => ['exploration']")
    && !coordinator.includes("'downtime' => ['encounter']"),
  'transition endpoint rejects exploration and the live runtime no longer advertises downtime transitions'
);

assert(
  coordinator.includes('enterRoomFramework(NULL, $room_id')
    && encounterHandler.includes("GameEventLogger::buildEvent('room_entered', 'encounter'")
    && !coordinator.includes("GameEventLogger::buildEvent('room_entered', 'exploration'"),
  'coordinator bootstraps initial room entry through encounter framework, not exploration events'
);

assert(
  !coordinator.includes("'phase' => $game_state['phase'] ?? 'exploration'")
    && !coordinator.includes("'exploration' => $game_state['exploration'] ?? NULL"),
  'client game-state payload no longer defaults or exposes an active exploration phase'
);

assert(
  controller.includes('Manually transition to a supported game phase.')
    && !controller.includes('"target_phase": "downtime",'),
  'transition endpoint documentation no longer presents downtime-era examples'
);

assert(
  browserCoordinator.includes('this.deprecatedExplorationActions = new ExplorationPhaseHandler(deps);')
    && !browserCoordinator.includes('this.phaseHandlers.exploration = new ExplorationPhaseHandler(deps);')
    && !browserCoordinator.includes('this.phaseHandlers.downtime = new DowntimePhaseHandler(deps);')
    && !phaseManager.includes("encounter: ['downtime']")
    && coordinatorApi.includes('Target phase (currently encounter only)'),
  'legacy browser coordinator also keeps exploration helper code out of active phase registration'
);

assert(
  docs.includes('`ExplorationPhaseHandler` is deprecated for active runtime routing')
    && docs.includes('Room entry immediately uses the encounter framework.')
    && readme.includes('The exploration phase is deprecated and disabled for active runtime routing;'),
  'documentation states exploration phase is deprecated and inactive'
);

assert(
  encounterHandler.includes("'treat_wounds'")
    && encounterHandler.includes("'refocus'")
    && encounterHandler.includes("'repair'")
    && encounterHandler.includes("'daily_preparations'")
    && encounterHandler.includes("safe_for_rest")
    && encounterHandler.includes('isSafeRestAvailable'),
  'encounter runtime exposes safe-room rest actions instead of a downtime phase'
);

assert(
  coordinator.includes("protected const DEFAULT_ACTIVE_PHASE = 'encounter';")
    && encounterHandler.includes("'transition' => [")
    && encounterHandler.includes("Room transition requires params.target_room_id."),
  'encounter phase owns canonical transition action contract'
);

assert(
  encounterHandler.includes("GameEventLogger::buildEvent('round_start'")
    && encounterHandler.includes("GameEventLogger::buildEvent('turn_start'")
    && encounterHandler.includes("'choose_not_to_act' => [")
    && encounterHandler.includes('buildRoomEncounterTurnOrder')
    && encounterHandler.includes('passRoomActorTurn'),
  'every room encounter has round/turn logging and explicit no-action choices'
);

assert(
  !explorationHandler.includes("'room_transition'")
    && !explorationHandler.includes('"room_transition"')
    && explorationHandler.includes("_notifyServer('transition'")
    && navigationSystem.includes("sendAction('transition'")
    && navigationSystem.includes('hexmap.setActiveRoom(nextRoomId, {')
    && !navigationSystem.includes('tryTransitionAtHex?.(')
    && !navigationSystem.includes('navigateToVisitedRoom?.('),
  'reachable browser room navigation sends canonical transition and syncs the new room back into the shell'
);

assert(
  chatPanel.includes('const activeRoomId = String(this.stateManager?.hexmap?.resolveActiveRoomId?.() || \'\').trim();')
    && chatPanel.includes('if (activeRoomId) {')
    && chatPanel.includes('const urlRoomId = String(new URLSearchParams(window.location.search).get(\'room_id\') || \'\').trim();'),
  'chat context now prefers the live active room over the URL pin'
);

// Location labels are no longer merged from a separate "server" vs "live"
// source: they are derived directly from the canonical visual-state snapshot,
// which is the server projection.
assert(
  navigatePanel.includes('const currentLocationLabel = resolveCurrentLocationLabel(context, panel);')
    && navigatePanel.includes("const activeRoomId = String(hexmap?.resolveActiveRoomId?.() || '').trim();")
    && navigatePanel.includes("const visualRooms = typeof hexmap?.getVisualRooms === 'function' ? hexmap.getVisualRooms() : {};")
    && navigatePanel.includes('return formatNavigationLocationTitle(dungeonName, roomName);')
    && actionRailPanel.includes('this.navigateLocationsCampaignId = null;'),
  'navigation labels refresh from the server snapshot after room changes'
);

// The round/actor prefix is now authored server-side; the client recognizes it
// and renders the transcript body, rather than composing the prefix itself.
assert(
  chatPanel.includes("window.addEventListener('dungeoncrawler:game-events'")
    && chatPanel.includes('formatEncounterChatMessage')
    && chatPanel.includes('const encounterPrefixRegex = /^Round\\s+(?:\\d+|\\?)\\s*:\\s*Turn\\s+(?:\\d+|\\?)\\s*:\\s*(?:Actor\\s+)?[^:]+:/i;')
    && chatPanel.includes('const transcript = this.extractEncounterTranscriptBody(text);')
    && !chatPanel.includes('renderPersistedEncounterEventHistory')
    && chatPanel.includes("this.bus.on('runtime:events-batch'")
    && !chatPanel.includes('/api/game/${encodeURIComponent(context.campaignId)}/events?since=${encodeURIComponent(String(sinceCursor))}')
    && chatPanel.includes('responseData?.navigation?.target_room_id')
    && chatPanel.includes('this.handleNavigationResult(responseData.navigation);')
    && chatPanel.includes("case 'round_start':")
    && chatPanel.includes("case 'turn_start':")
    && chatPanel.includes("case 'choose_not_to_act':")
    && chatPanel.includes("case 'npc_choose_not_to_act':")
    && chatPanel.includes("case 'end_turn':"),
    'chat transcript renders visible round/actor prefixes and persisted encounter turn events'
);

assert(
  encounterHandler.includes("'action_type' => 'encounter_round'")
    && encounterHandler.includes("'duration_seconds' => 6 * $round_advances")
    && encounterHandler.includes("'action_type' => 'room_transition'")
    && encounterHandler.includes('DEFAULT_ROOM_TRANSITION_SECONDS = 60')
    && campaignClock.includes("'second' => (int) $date_time->format('s')")
    && campaignTimeResolver.includes("'duration_seconds' => $total_seconds"),
  'campaign time advances by encounter rounds and server-side room travel duration'
);


console.log('\n===================================');
console.log(`Passed: ${passed}`);
console.log(`Failed: ${failed}`);
if (failed > 0) {
  process.exit(1);
}
console.log('ALL TESTS PASSED');
