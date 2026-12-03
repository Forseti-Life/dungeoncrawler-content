import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  isLevelUpAvailable,
  levelUpLabel,
} from '../js/v2/utils/level-up-ui-utils.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const template = read('templates/hexmap-v2.html.twig');
const actionRail = read('js/v2/panels/ActionRailPanel.js');
const character = read('js/v2/panels/CharacterPanel.js');
const roomView = read('js/v2/panels/RoomViewPanel.js');
const chat = read('js/v2/panels/ChatPanel.js');

assert.equal(isLevelUpAvailable({
  progressionStatus: { levelUpAvailable: true },
}), true);
assert.equal(levelUpLabel('Burasco'), 'Burasco: level up available');
assert.match(template, /chat-level-up-pinned/);
assert.match(template, /action-rail-level-up-banner/);
assert.match(template, /char-level-up-banner/);
assert.match(actionRail, /actionRailLevelUpBanner/);
assert.match(actionRail, /\/characters\/\$\{target\.characterId\}/);
assert.match(character, /character:level-up-readiness/);
assert.match(character, /levelUpCharacterId/);
assert.match(roomView, /levelUpAvailable/);
assert.match(roomView, /actor-level-up-banner--portrait/);
assert.match(chat, /renderLevelUpPinnedMessage/);
assert.match(chat, /chat-level-up-pinned/);

console.log('Level-up visibility contract passed.');
