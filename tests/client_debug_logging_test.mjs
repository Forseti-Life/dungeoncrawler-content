import assert from 'node:assert/strict';
import { classifyDebugSubsystem, createClientDebug } from '../js/v2/logging/ClientDebug.js';

assert.equal(classifyDebugSubsystem(['[GameShell] movement', {}]), 'movement');
assert.equal(classifyDebugSubsystem(['[HexFogOfWar] H14 visibility refreshed', {}]), 'los');
assert.equal(classifyDebugSubsystem(['[CombatSystem] initialized']), 'combat');
assert.equal(classifyDebugSubsystem(['[GameCoordinator] runtime snapshot']), 'runtime');

const output = [];
const values = new Map();
const consoleRef = {
  log: (...args) => output.push(['log', ...args]),
  info: (...args) => output.push(['info', ...args]),
  debug: (...args) => output.push(['debug', ...args]),
  warn: (...args) => output.push(['warn', ...args]),
  error: (...args) => output.push(['error', ...args]),
};
const debug = createClientDebug({
  consoleRef,
  storage: {
    getItem: (key) => values.get(key) || null,
    setItem: (key, value) => values.set(key, value),
    removeItem: (key) => values.delete(key),
  },
}).install();

consoleRef.log('[GameShell] movement hidden');
consoleRef.info('[HexFogOfWar] H14 visibility hidden');
assert.equal(output.length, 2, 'ordinary log/info output is enabled by default');
assert(output.some((entry) => entry[1] === '[GameShell] movement hidden'));
assert(output.some((entry) => entry[1] === '[HexFogOfWar] H14 visibility hidden'));

consoleRef.warn('warning remains visible');
consoleRef.error('error remains visible');
assert.equal(output.length, 4, 'warnings and errors always remain visible');

debug.set('movement');
consoleRef.log('[GameShell] movement visible');
consoleRef.info('[HexFogOfWar] H14 visibility still hidden');
assert(output.some((entry) => entry[1] === '[GameShell] movement visible'));
assert(!output.some((entry) => entry[1] === '[HexFogOfWar] H14 visibility still hidden'));

debug.set('movement,los');
consoleRef.info('[HexFogOfWar] H14 visibility visible');
consoleRef.log('[GameShell] init hidden');
assert(output.some((entry) => entry[1] === '[HexFogOfWar] H14 visibility visible'));
assert(!output.some((entry) => entry[1] === '[GameShell] init hidden'));

debug.all();
consoleRef.log('[GameShell] init visible');
debug.off();
consoleRef.log('[GameShell] movement hidden again');
assert(output.some((entry) => entry[1] === '[GameShell] init visible'));
assert(!output.some((entry) => entry[1] === '[GameShell] movement hidden again'));

console.log('client debug logging test passed');
