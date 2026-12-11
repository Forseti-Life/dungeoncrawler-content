/**
 * @file
 * Hex map rendering with PixiJS + ECS architecture.
 */

// Import ECS modules
import { EntityManager, PositionComponent, RenderComponent, IdentityComponent, EntityType, RenderSystem, MovementComponent, StatsComponent, MovementSystem, MovementMode, ActionsComponent, ActionType, ActionCost, CombatComponent, Team, TurnManagementSystem, CombatState, CombatSystem, AttackResult } from './ecs/index.js';
import combatApi from './hexmap-api.js';
import { HexmapStateSync } from './HexmapStateSync.js';
import { GameCoordinator } from './game-coordinator/GameCoordinator.js?v=20261129-pinned-state-identity-1';
import { ChatSessionApi } from './ChatSessionApi.js';
import { SpriteService } from './SpriteService.js';

// Ensure Drupal and once are available
/* global Drupal, once, PIXI */

(function (Drupal, once) {
  'use strict';

  const QUEST_SUMMARY_SCHEMA_VERSION = 'quest-summary-v2';
  const QUEST_UPDATE_SCHEMA_VERSION = 'quest-update-v1';

  function resolveQuestTitle(quest) {
    if (!quest || typeof quest !== 'object') {
      return 'Unknown Quest';
    }
    return quest.title || quest.quest_name || quest.name || quest.quest_key || quest.quest_id || quest.id || 'Unknown Quest';
  }

  function formatNavigationLocationTitle(dungeonName, roomName) {
    const dungeon = String(dungeonName || '').trim();
    const room = String(roomName || '').trim();
    if (dungeon && room) {
      return `${dungeon} — ${room}`;
    }
    return room || dungeon || 'Destination';
  }

  function normalizeQuestObjectivePayload(objective) {
    if (!objective || typeof objective !== 'object') {
      return null;
    }

    const objectiveId = String(objective.objective_id || '').trim();
    const description = String(objective.description || objectiveId || '').trim();
    const type = String(objective.type || '').trim();
    if (!objectiveId || !description || !type) {
      return null;
    }

    const normalized = {
      objective_id: objectiveId,
      type,
      description,
      completed: Boolean(objective.completed),
    };
    if (objective.next_step != null && String(objective.next_step).trim()) {
      normalized.next_step = String(objective.next_step).trim();
    }

    if (objective.current != null) {
      normalized.current = Math.max(0, Number(objective.current || 0));
    }
    if (objective.target_count != null) {
      normalized.target_count = Math.max(0, Number(objective.target_count || 0));
    }
    if (objective.target != null && String(objective.target).trim()) {
      normalized.target = String(objective.target).trim();
    }
    if (objective.item != null && String(objective.item).trim()) {
      normalized.item = String(objective.item).trim();
    }
    if (objective.location != null && String(objective.location).trim()) {
      normalized.location = String(objective.location).trim();
    }
    if (objective.location_id != null && String(objective.location_id).trim()) {
      normalized.location_id = String(objective.location_id).trim();
    }
    if (objective.destination != null && String(objective.destination).trim()) {
      normalized.destination = String(objective.destination).trim();
    }
    if (objective.destination_id != null && String(objective.destination_id).trim()) {
      normalized.destination_id = String(objective.destination_id).trim();
    }
    if (objective.npc_id != null && Number.isFinite(Number(objective.npc_id))) {
      normalized.npc_id = Math.max(0, Number(objective.npc_id));
    }
    if (objective.discovered != null) {
      normalized.discovered = Boolean(objective.discovered);
    }
    if (objective.arrived != null) {
      normalized.arrived = Boolean(objective.arrived);
    }
    if (objective.revealed != null) {
      normalized.revealed = Boolean(objective.revealed);
    }
    if (objective.completion_criteria && typeof objective.completion_criteria === 'object') {
      normalized.completion_criteria = normalizeQuestCompletionCriteriaPayload(objective.completion_criteria);
    }
    if (Array.isArray(objective.depends_on)) {
      normalized.depends_on = objective.depends_on
        .map((dependencyId) => String(dependencyId || '').trim())
        .filter((dependencyId) => dependencyId);
    } else if (objective.depends_on != null && String(objective.depends_on).trim()) {
      normalized.depends_on = [String(objective.depends_on).trim()];
    } else {
      normalized.depends_on = [];
    }
    if (Array.isArray(objective.children)) {
      normalized.children = objective.children
        .map(normalizeQuestObjectivePayload)
        .filter(Boolean);
    }

    return normalized;
  }

  function normalizeQuestPhasePayload(phase, fallbackPhase = 1) {
    if (!phase || typeof phase !== 'object') {
      return null;
    }

    return {
      phase: Math.max(1, Number(phase.phase || fallbackPhase || 1)),
      objectives: (Array.isArray(phase.objectives) ? phase.objectives : [])
        .map(normalizeQuestObjectivePayload)
        .filter(Boolean),
    };
  }

  function normalizeQuestEntryPayload(quest) {
    if (!quest || typeof quest !== 'object') {
      return null;
    }

    const questId = String(quest.quest_id || quest.id || '').trim();
    const questKey = String(quest.quest_key || quest.source_template_id || questId).trim();
    const questName = String(quest.quest_name || quest.title || quest.name || questId).trim();
    const title = String(quest.title || questName || questKey).trim();
    if (!questId || !questKey || !questName || !title) {
      return null;
    }

    const parseArray = (value) => {
      if (Array.isArray(value)) {
        return value;
      }
      if (typeof value !== 'string' || !value.trim()) {
        return [];
      }
      try {
        const decoded = JSON.parse(value);
        return Array.isArray(decoded) ? decoded : [];
      } catch (error) {
        return [];
      }
    };
    const parseObject = (value) => {
      if (value && typeof value === 'object' && !Array.isArray(value)) {
        return value;
      }
      if (typeof value !== 'string' || !value.trim()) {
        return {};
      }
      try {
        const decoded = JSON.parse(value);
        return decoded && typeof decoded === 'object' && !Array.isArray(decoded) ? decoded : {};
      } catch (error) {
        return {};
      }
    };

    const storyline = quest.storyline && typeof quest.storyline === 'object'
      ? quest.storyline
      : {
          storyline_id: quest.storyline_id,
          chapter_id: quest.storyline_chapter_id,
          scene_id: quest.storyline_scene_id,
        };

    return {
      quest_id: questId,
      quest_key: questKey,
      source_template_id: quest.source_template_id == null || quest.source_template_id === '' ? null : String(quest.source_template_id),
      title,
      quest_name: questName,
      status: String(quest.status || 'lead').trim() || 'lead',
      current_phase: Math.max(1, Number(quest.current_phase || 1)),
      generated_objectives: parseArray(quest.generated_objectives)
        .map((phase, index) => normalizeQuestPhasePayload(phase, index + 1))
        .filter(Boolean),
      objective_states: parseArray(quest.objective_states)
        .map((phase, index) => normalizeQuestPhasePayload(phase, index + 1))
        .filter(Boolean),
      generated_rewards: parseObject(quest.generated_rewards),
      quest_data: parseObject(quest.quest_data),
      location_id: quest.location_id == null || quest.location_id === '' ? null : String(quest.location_id),
      storyline: {
        storyline_id: storyline.storyline_id == null || storyline.storyline_id === '' ? null : String(storyline.storyline_id),
        chapter_id: storyline.chapter_id == null || storyline.chapter_id === '' ? null : String(storyline.chapter_id),
        scene_id: storyline.scene_id == null || storyline.scene_id === '' ? null : String(storyline.scene_id),
      },
    };
  }

  function normalizeQuestSummaryPayload(payload) {
    const source = payload && typeof payload === 'object' ? payload : {};
    const schemaVersion = String(source.schema_version || '').trim();
    if (schemaVersion && schemaVersion !== QUEST_SUMMARY_SCHEMA_VERSION) {
      console.warn(`Quest summary schema ${schemaVersion} may not be fully compatible. Expected ${QUEST_SUMMARY_SCHEMA_VERSION}.`);
    } else if (!schemaVersion) {
      console.warn(`Quest summary payload missing schema_version. Assuming ${QUEST_SUMMARY_SCHEMA_VERSION}.`);
    }

    const active = (Array.isArray(source.active) ? source.active : [])
      .map(normalizeQuestEntryPayload)
      .filter(Boolean);
    const offers = (Array.isArray(source.offers) ? source.offers : [])
      .map(normalizeQuestEntryPayload)
      .filter(Boolean);
    const leads = (Array.isArray(source.leads) ? source.leads : [])
      .map(normalizeQuestEntryPayload)
      .filter(Boolean);
    const completed = (Array.isArray(source.completed) ? source.completed : [])
      .map(normalizeQuestEntryPayload)
      .filter(Boolean);
    const managementTree = (Array.isArray(source.management_tree) ? source.management_tree : [])
      .map(normalizeQuestManagementNpcPayload)
      .filter(Boolean);

    return {
      schema_version: QUEST_SUMMARY_SCHEMA_VERSION,
      location_id: String(source.location_id || '').trim(),
      active,
      offers,
      leads,
      completed,
      management_tree: managementTree,
      counts: {
        active: active.length,
        offers: offers.length,
        leads: leads.length,
        completed: completed.length,
      },
    };
  }

  function normalizeQuestManagementLocation(location) {
    const source = location && typeof location === 'object'
      ? location
      : { id: location, label: location };
    const id = source.id == null || String(source.id).trim() === '' ? null : String(source.id).trim();
    const label = source.label == null || String(source.label).trim() === ''
      ? (id ? String(id).replace(/[_-]+/g, ' ').replace(/\b\w/g, (char) => char.toUpperCase()) : null)
      : String(source.label).trim();
    return { id, label };
  }

  function normalizeQuestManagementAccess(access) {
    const source = access && typeof access === 'object' ? access : {};
    const sortBucket = String(source.sort_bucket || 'unclear').trim() || 'unclear';
    const sortRank = Number.isFinite(Number(source.sort_rank))
      ? Number(source.sort_rank)
      : ({ current: 0, ready: 1, completed: 2, blocked: 3, unclear: 4 }[sortBucket] ?? 4);
    return {
      is_clear: Boolean(source.is_clear),
      is_accessible: Boolean(source.is_accessible),
      sort_bucket: sortBucket,
      sort_rank: sortRank,
    };
  }

  function normalizeQuestCompletionCriteriaPayload(criteria) {
    const source = criteria && typeof criteria === 'object' ? criteria : {};
    const kind = String(source.kind || 'flag').trim() || 'flag';
    const normalized = {
      kind,
      metric: String(source.metric || 'completed').trim() || 'completed',
      description: String(source.description || 'Complete this objective.').trim() || 'Complete this objective.',
    };

    if (kind === 'count') {
      normalized.target_count = Math.max(1, Number(source.target_count || 1));
    } else {
      normalized.required_value = source.required_value == null ? true : Boolean(source.required_value);
    }

    return normalized;
  }

  function normalizeQuestManagementObjectivePayload(objective) {
    if (!objective || typeof objective !== 'object') {
      return null;
    }

    const objectiveId = String(objective.objective_id || '').trim();
    const description = String(objective.description || objectiveId || '').trim();
    const type = String(objective.type || '').trim();
    if (!objectiveId || !description || !type) {
      return null;
    }

    const normalized = {
      objective_id: objectiveId,
      phase: Math.max(1, Number(objective.phase || 1)),
      type,
      description,
      completed: Boolean(objective.completed),
      revealed: objective.revealed == null ? undefined : Boolean(objective.revealed),
      location: normalizeQuestManagementLocation(objective.location),
      next_step: String(objective.next_step || description).trim(),
      access: normalizeQuestManagementAccess(objective.access),
    };

    ['current', 'target_count'].forEach((field) => {
      if (objective[field] != null && Number.isFinite(Number(objective[field]))) {
        normalized[field] = Math.max(0, Number(objective[field]));
      }
    });
    ['item', 'target'].forEach((field) => {
      if (objective[field] != null && String(objective[field]).trim()) {
        normalized[field] = String(objective[field]).trim();
      }
    });
    if (objective.completion_criteria && typeof objective.completion_criteria === 'object') {
      normalized.completion_criteria = normalizeQuestCompletionCriteriaPayload(objective.completion_criteria);
    }
    if (Array.isArray(objective.depends_on)) {
      normalized.depends_on = objective.depends_on
        .map((dependencyId) => String(dependencyId || '').trim())
        .filter((dependencyId) => dependencyId);
    } else if (objective.depends_on != null && String(objective.depends_on).trim()) {
      normalized.depends_on = [String(objective.depends_on).trim()];
    } else {
      normalized.depends_on = [];
    }
    normalized.children = (Array.isArray(objective.children) ? objective.children : [])
      .map(normalizeQuestManagementObjectivePayload)
      .filter(Boolean);

    return normalized;
  }

  function normalizeQuestManagementQuestPayload(quest) {
    if (!quest || typeof quest !== 'object') {
      return null;
    }

    const questId = String(quest.quest_id || '').trim();
    const questName = String(quest.quest_name || quest.title || questId).trim();
    if (!questId || !questName) {
      return null;
    }

    return {
      ...quest,
      quest_id: questId,
      quest_name: questName,
      title: String(quest.title || questName).trim(),
      status: String(quest.status || 'lead').trim() || 'lead',
      location: normalizeQuestManagementLocation(quest.location),
      next_step: String(quest.next_step || questName).trim(),
      access: normalizeQuestManagementAccess(quest.access),
      objectives: (Array.isArray(quest.objectives) ? quest.objectives : [])
        .map(normalizeQuestManagementObjectivePayload)
        .filter(Boolean),
    };
  }

  function normalizeQuestManagementStorylinePayload(storyline) {
    if (!storyline || typeof storyline !== 'object') {
      return null;
    }

    const storylineId = String(storyline.storyline_id || '').trim();
    const name = String(storyline.name || storylineId).trim();
    if (!storylineId || !name) {
      return null;
    }

    return {
      ...storyline,
      storyline_id: storylineId,
      name,
      status: String(storyline.status || 'available').trim() || 'available',
      synopsis: String(storyline.synopsis || '').trim(),
      location: normalizeQuestManagementLocation(storyline.location || storyline.lead_location),
      next_step: String(storyline.next_step || name).trim(),
      access: normalizeQuestManagementAccess(storyline.access),
      quests: (Array.isArray(storyline.quests) ? storyline.quests : [])
        .map(normalizeQuestManagementQuestPayload)
        .filter(Boolean),
    };
  }

  function normalizeQuestManagementNpcPayload(npc) {
    if (!npc || typeof npc !== 'object') {
      return null;
    }

    const npcId = String(npc.npc_id || '').trim();
    const npcName = String(npc.npc_name || npcId).trim();
    if (!npcId || !npcName) {
      return null;
    }

    return {
      ...npc,
      npc_id: npcId,
      npc_name: npcName,
      role: String(npc.role || 'quest_giver').trim() || 'quest_giver',
      location: normalizeQuestManagementLocation(npc.location),
      next_step: String(npc.next_step || npcName).trim(),
      access: normalizeQuestManagementAccess(npc.access),
      storylines: (Array.isArray(npc.storylines) ? npc.storylines : [])
        .map(normalizeQuestManagementStorylinePayload)
        .filter(Boolean),
    };
  }

  function formatQuestManagementLocation(location) {
    if (!location || typeof location !== 'object') {
      return 'Unknown location';
    }
    return String(location.label || location.id || 'Unknown location').trim() || 'Unknown location';
  }

  function formatQuestManagementAccess(access) {
    const normalized = normalizeQuestManagementAccess(access);
    switch (normalized.sort_bucket) {
      case 'current':
        return 'Current location';
      case 'ready':
        return 'Ready';
      case 'completed':
        return 'Completed';
      case 'blocked':
        return 'Blocked';
      default:
        return 'Unclear';
    }
  }

  function formatQuestCompletionCriteria(criteria) {
    const normalized = normalizeQuestCompletionCriteriaPayload(criteria);
    return normalized.description;
  }

  function renderQuestTreeNodeHtml(options) {
    const {
      itemClass,
      title,
      metaLines = [],
      bodyHtml = '',
      titlePrefix = '',
    } = options;
    const titleHtml = titlePrefix
      ? `${escapeQuestHtml(titlePrefix)} ${escapeQuestHtml(title)}`
      : escapeQuestHtml(title);
    const summaryHtml = metaLines
      .filter((line) => line && String(line).trim() !== '')
      .map((line) => `<div class="quest-status">${escapeQuestHtml(line)}</div>`)
      .join('');

    return `<li class="${itemClass}">
      <details class="quest-tree-node" data-quest-collapsible>
        <summary class="quest-tree-node__summary">
          <strong class="quest-title">${titleHtml}</strong>
          ${summaryHtml}
        </summary>
        <div class="quest-tree-node__content">${bodyHtml}</div>
      </details>
    </li>`;
  }

  function renderQuestManagementObjectiveHtml(objective) {
    const progress = objective.current != null && objective.target_count != null
      ? ` (${escapeQuestHtml(objective.current)}/${escapeQuestHtml(objective.target_count)})`
      : '';
    const details = [objective.item, objective.target].filter(Boolean).join(' · ');
    const detailLines = [
      `Location: ${formatQuestManagementLocation(objective.location)} · ${formatQuestManagementAccess(objective.access)}`,
      `Next: ${objective.next_step || 'Review this objective.'}`,
    ];
    if (details) {
      detailLines.push(`Detail: ${details}`);
    }
    if (objective.completion_criteria) {
      const completionCriteria = formatQuestCompletionCriteria(objective.completion_criteria);
      detailLines.push(completionCriteria.toLowerCase().startsWith('complete when')
        ? completionCriteria
        : `Complete when: ${completionCriteria}`);
    }
    const childrenHtml = Array.isArray(objective.children) && objective.children.length > 0
      ? `<ul class="quest-objectives">${objective.children.map(renderQuestManagementObjectiveHtml).join('')}</ul>`
      : '';
    return renderQuestTreeNodeHtml({
      itemClass: `quest-objective quest-objective--tree quest-objective--${escapeQuestHtml(objective.access.sort_bucket)}`,
      title: `${objective.completed ? '✅' : '⬜'} ${objective.description}${progress}`,
      metaLines: detailLines,
      bodyHtml: childrenHtml || '<div class="quest-status">No nested objectives.</div>',
    });
  }

  function renderQuestManagementQuestHtml(quest) {
    const objectiveHtml = (Array.isArray(quest.objectives) ? quest.objectives : []).map(renderQuestManagementObjectiveHtml).join('');
    return renderQuestTreeNodeHtml({
      itemClass: `quest-entry quest-entry--quest quest-entry--${escapeQuestHtml(quest.access.sort_bucket)}`,
      title: quest.quest_name,
      titlePrefix: '📜',
      metaLines: [
        `Status: ${quest.status} · Location: ${formatQuestManagementLocation(quest.location)} · ${formatQuestManagementAccess(quest.access)}`,
        `Next: ${quest.next_step || 'Review this quest.'}`,
      ],
      bodyHtml: `<ul class="quest-objectives">${objectiveHtml || '<li class="quest-objective">No objectives recorded.</li>'}</ul>`,
    });
  }

  function renderQuestManagementStorylineHtml(storyline) {
    const questHtml = (Array.isArray(storyline.quests) ? storyline.quests : []).map(renderQuestManagementQuestHtml).join('');
    return renderQuestTreeNodeHtml({
      itemClass: `quest-entry quest-entry--storyline quest-entry--${escapeQuestHtml(storyline.access.sort_bucket)}`,
      title: storyline.name,
      titlePrefix: '🧭',
      metaLines: [
        `Status: ${storyline.status} · Location: ${formatQuestManagementLocation(storyline.location)} · ${formatQuestManagementAccess(storyline.access)}`,
        `Next: ${storyline.next_step || 'Review this storyline.'}`,
        ...(storyline.synopsis ? [storyline.synopsis] : []),
      ],
      bodyHtml: `<ul class="quest-objectives">${questHtml || '<li class="quest-objective">No storyline quests recorded.</li>'}</ul>`,
    });
  }

  function renderQuestManagementNpcHtml(npc) {
    const storylineHtml = (Array.isArray(npc.storylines) ? npc.storylines : []).map(renderQuestManagementStorylineHtml).join('');
    return renderQuestTreeNodeHtml({
      itemClass: `quest-entry quest-entry--npc quest-entry--${escapeQuestHtml(npc.access.sort_bucket)}`,
      title: npc.npc_name,
      titlePrefix: '👤',
      metaLines: [
        `Location: ${formatQuestManagementLocation(npc.location)} · ${formatQuestManagementAccess(npc.access)}`,
        `Next: ${npc.next_step || 'Review available leads.'}`,
      ],
      bodyHtml: `<ul class="quest-objectives">${storylineHtml || '<li class="quest-objective">No storyline leads available.</li>'}</ul>`,
    });
  }

  function normalizeQuestUpdatePayload(update) {
    if (!update || typeof update !== 'object') {
      return null;
    }

    const schemaVersion = String(update.schema_version || '').trim();
    if (schemaVersion && schemaVersion !== QUEST_UPDATE_SCHEMA_VERSION) {
      console.warn(`Quest update schema ${schemaVersion} may not be fully compatible. Expected ${QUEST_UPDATE_SCHEMA_VERSION}.`);
    }

    const questId = String(update.quest_id || '').trim();
    const questName = String(update.quest_name || questId).trim();
    const type = String(update.type || '').trim();
    const source = String(update.source || '').trim();
    if (!questId || !questName || !['quest_started', 'quest_surfaced'].includes(type)) {
      return null;
    }

    return {
      schema_version: QUEST_UPDATE_SCHEMA_VERSION,
      type,
      quest_id: questId,
      quest_name: questName,
      status: String(update.status || 'active').trim() || 'active',
      objectives: (Array.isArray(update.objectives) ? update.objectives : [])
        .map((objective) => String(objective || '').trim())
        .filter(Boolean),
      source: source || 'available_quest',
      storyline_id: update.storyline_id == null || update.storyline_id === '' ? null : String(update.storyline_id),
    };
  }

  function escapeQuestHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function escapeTooltipAttr(value) {
    return escapeQuestHtml(value);
  }

  function slugifyTooltipKey(value) {
    return String(value ?? '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }

  function uniqueTooltipStrings(values) {
    return Array.from(new Set((Array.isArray(values) ? values : [])
      .map(value => String(value ?? '').trim())
      .filter(Boolean)));
  }

  function flattenTooltipBuckets(value) {
    if (Array.isArray(value)) {
      return value;
    }
    if (!value || typeof value !== 'object') {
      return [];
    }
    return Object.values(value).flatMap(entry => Array.isArray(entry) ? entry : []);
  }

  function tooltipSourceMatches(candidate, sourceId) {
    if (!candidate || !sourceId) {
      return false;
    }

    function buildConditionTooltipModel(condition, projectedTooltips = {}) {
      const raw = (condition && typeof condition === 'object') ? condition : { name: String(condition || 'Condition') };
      const rawCode = String(raw.condition_type || raw.id || raw.name || 'condition');
      const code = rawCode.trim().toLowerCase().replace(/[\s-]+/g, '_');
      const projected = projectedTooltips && typeof projectedTooltips === 'object'
        ? projectedTooltips[code]
        : null;
      if (raw.tooltip && typeof raw.tooltip === 'object') {
        return {
          name: String(raw.tooltip.name || raw.name || raw.condition_type || raw.id || 'Condition').trim() || 'Condition',
          type: String(raw.tooltip.type || 'condition'),
          desc: String(raw.tooltip.desc || 'Active condition or effect.'),
          stats: Array.isArray(raw.tooltip.stats) ? raw.tooltip.stats : [],
          effects: Array.isArray(raw.tooltip.effects) ? raw.tooltip.effects : [],
          notes: Array.isArray(raw.tooltip.notes) ? raw.tooltip.notes : [],
        };
      }
      if (projected && typeof projected === 'object') {
        return {
          name: String(projected.name || raw.name || raw.condition_type || raw.id || 'Condition').trim() || 'Condition',
          type: String(projected.type || 'condition'),
          desc: String(projected.desc || 'Active condition or effect.'),
          stats: Array.isArray(projected.stats) ? projected.stats : [],
          effects: Array.isArray(projected.effects) ? projected.effects : [],
          notes: Array.isArray(projected.notes) ? projected.notes : [],
        };
      }
      const name = String(raw.name || raw.condition_type || raw.id || 'Condition').trim() || 'Condition';
      const stats = [];
      const effects = [];
      const notes = [];
      const desc = String(raw.description || '').trim();

      if (raw.duration) {
        notes.push(`Duration: ${String(raw.duration).replace(/_/g, ' ')}`);
      }
      if (raw.source) {
        notes.push(`Source: ${raw.source}`);
      }
      if (raw.value !== undefined && raw.value !== null && raw.value !== '') {
        effects.push(`Value: ${raw.value}`);
      }

      return {
        name,
        type: 'condition',
        desc: desc || 'Active condition or effect.',
        stats,
        effects,
        notes,
      };
    }

    function renderConditionTooltipEntry(condition, projectedTooltips = {}) {
      const tooltip = buildConditionTooltipModel(condition, projectedTooltips);
      const nameHtml = escapeTooltipAttr(tooltip.name);
      return `<li class="condition-entry" data-tooltip-enabled="true" data-tooltip-name="${nameHtml}" data-tooltip-type="${escapeTooltipAttr(tooltip.type)}" data-tooltip-desc="${escapeTooltipAttr(tooltip.desc)}" data-tooltip-stats="${escapeTooltipAttr(JSON.stringify(tooltip.stats))}" data-tooltip-effects="${escapeTooltipAttr(JSON.stringify(tooltip.effects))}" data-tooltip-notes="${escapeTooltipAttr(JSON.stringify(tooltip.notes))}">${nameHtml}</li>`;
    }
    return candidate === sourceId || candidate.indexOf(`${sourceId}-`) === 0;
  }

  function formatTooltipActionCost(actionCost) {
    if (actionCost == null || actionCost === '') {
      return '';
    }
    if (typeof actionCost === 'number') {
      return `${actionCost} action${actionCost === 1 ? '' : 's'}`;
    }
    return String(actionCost).replace(/_/g, ' ');
  }

  function parseGmLocationRequest(message) {
    const trimmed = String(message ?? '').trim();
    const match = trimmed.match(/^\/(?:generate-location|location)\s+(.+)$/i);
    if (!match) {
      return '';
    }
    return String(match[1] ?? '').trim();
  }

  function parseGmRoomRequest(message) {
    const trimmed = String(message ?? '').trim();
    const match = trimmed.match(/^\/(?:generate-room|room)\s+([a-z_][a-z0-9_-]*)(?:\s+([a-z_][a-z0-9_-]*))?(?:\s+([a-z_][a-z0-9_-]*))?$/i);
    if (!match) {
      return null;
    }
    return {
      roomType: String(match[1] || 'chamber').toLowerCase(),
      terrainType: String(match[2] || 'stone_floor').toLowerCase(),
      roomSize: String(match[3] || 'medium').toLowerCase(),
    };
  }

  function parseGmQuestRequest(message) {
    const trimmed = String(message ?? '').trim();
    const match = trimmed.match(/^\/(?:generate-quests|quests)(?:\s+(\d+))?$/i);
    if (!match) {
      return null;
    }
    return {
      count: Math.max(1, Math.min(5, Number(match[1] || 3))),
    };
  }

  function parseGmDungeonRequest(message) {
    const trimmed = String(message ?? '').trim();
    const match = trimmed.match(/^\/(?:generate-dungeon|dungeon)\s+(-?\d+)\s+(-?\d+)(?:\s+(.+))?$/i);
    if (!match) {
      return null;
    }

    const extra = String(match[3] || '').trim();
    let partyLevel = null;
    let theme = '';
    if (extra) {
      const parts = extra.split(/\s+/);
      if (/^\d+$/.test(parts[0] || '')) {
        partyLevel = Math.max(1, Math.min(20, Number(parts.shift())));
      }
      theme = parts.join(' ').trim();
    }

    return {
      locationX: Number(match[1]),
      locationY: Number(match[2]),
      partyLevel,
      theme,
    };
  }

  function extractQuestPhases(quest) {
    if (!quest || typeof quest !== 'object') {
      return [];
    }
    if (Array.isArray(quest.generated_objectives) && quest.generated_objectives.length > 0) {
      return quest.generated_objectives;
    }
    if (Array.isArray(quest.objective_states) && quest.objective_states.some(phase => phase && Array.isArray(phase.objectives))) {
      return quest.objective_states;
    }
    return [];
  }

  function buildObjectiveStateIndex(quest) {
    const index = {};
    if (!quest || !Array.isArray(quest.objective_states)) {
      return index;
    }

    for (const entry of quest.objective_states) {
      if (!entry || typeof entry !== 'object') {
        continue;
      }

      if (Array.isArray(entry.objectives)) {
        addObjectiveStatesToIndex(index, entry.objectives);
        continue;
      }

      const objectiveId = entry.objective_id;
      if (!objectiveId) {
        continue;
      }
      index[objectiveId] = {
        current: Number(entry.current || 0),
        target: Number(entry.target || entry.target_count || 1),
        description: entry.description || objectiveId,
        completed: Boolean(entry.completed),
      };
    }

    return index;
  }

  function addObjectiveStatesToIndex(index, objectives) {
    for (const objective of (Array.isArray(objectives) ? objectives : [])) {
      const objectiveId = objective?.objective_id;
      if (objectiveId) {
        index[objectiveId] = {
          current: Number(objective.current || 0),
          target: Number(objective.target_count || 1),
          description: objective.description || objectiveId,
          completed: Boolean(objective.completed),
        };
      }
      if (Array.isArray(objective?.children) && objective.children.length > 0) {
        addObjectiveStatesToIndex(index, objective.children);
      }
    }
  }

  function mergeObjectiveProgress(baseObjective, objectiveIndex) {
    const objectiveId = baseObjective?.objective_id;
    const merged = {
      objective_id: objectiveId,
      type: baseObjective?.type || '',
      description: baseObjective?.description || objectiveId || '',
      next_step: baseObjective?.next_step || '',
      completion_criteria: baseObjective?.completion_criteria || null,
      target_count: Number(baseObjective?.target_count || 1),
      current: Number(baseObjective?.current || 0),
      completed: Boolean(baseObjective?.completed),
    };

    if (objectiveId && objectiveIndex[objectiveId]) {
      const state = objectiveIndex[objectiveId];
      merged.current = Math.max(merged.current, Number(state.current || 0));
      merged.target_count = Number(merged.target_count || state.target || 1);
      if (!baseObjective?.description) {
        merged.description = state.description || merged.description;
      }
      if (!merged.next_step && state.next_step) {
        merged.next_step = state.next_step;
      }
      if (!merged.completion_criteria && state.completion_criteria) {
        merged.completion_criteria = state.completion_criteria;
      }
      merged.completed = merged.completed || Boolean(state.completed) || merged.current >= merged.target_count;
    } else {
      merged.completed = merged.completed || merged.current >= merged.target_count;
    }

    return merged;
  }

  function flattenQuestObjectives(objectives, options = {}) {
    const includeCompleted = Boolean(options.includeCompleted);
    const flattened = [];
    for (const objective of (Array.isArray(objectives) ? objectives : [])) {
      if (!objective || typeof objective !== 'object') {
        continue;
      }

      if (Array.isArray(objective.children) && objective.children.length > 0) {
        flattened.push(...flattenQuestObjectives(objective.children, options));
        continue;
      }

      if (!includeCompleted && objective.completed) {
        continue;
      }

      flattened.push(objective);
    }

    return flattened;
  }

  function incrementObjectiveProgressInTree(objectives, objectiveId, increment) {
    for (const objective of (Array.isArray(objectives) ? objectives : [])) {
      if (!objective || typeof objective !== 'object') {
        continue;
      }
      if (objective.objective_id === objectiveId) {
        objective.current = (objective.current || 0) + increment;
        return true;
      }
      if (incrementObjectiveProgressInTree(objective.children, objectiveId, increment)) {
        return true;
      }
    }
    return false;
  }

  function getSpellRankNumber(rankKey) {
    const normalized = String(rankKey ?? '')
      .trim()
      .toLowerCase()
      .replace(/[\s-]+/g, '_');
    const directMap = {
      cantrip: 0,
      cantrips: 0,
      first: 1,
      first_level: 1,
      second: 2,
      second_level: 2,
      third: 3,
      third_level: 3,
      fourth: 4,
      fourth_level: 4,
      fifth: 5,
      fifth_level: 5,
      sixth: 6,
      sixth_level: 6,
      seventh: 7,
      seventh_level: 7,
      eighth: 8,
      eighth_level: 8,
      ninth: 9,
      ninth_level: 9,
      tenth: 10,
      tenth_level: 10,
    };
    if (Object.prototype.hasOwnProperty.call(directMap, normalized)) {
      return directMap[normalized];
    }
    const digitMatch = normalized.match(/^(\d{1,2})(?:st|nd|rd|th)?(?:_level)?$/);
    if (digitMatch) {
      return Number(digitMatch[1]);
    }
    const levelMatch = normalized.match(/^level_(\d{1,2})$/);
    if (levelMatch) {
      return Number(levelMatch[1]);
    }
    return null;
  }

  function formatOrdinalRank(rank) {
    const numericRank = Number(rank);
    if (!Number.isFinite(numericRank)) {
      return String(rank ?? '');
    }
    const mod100 = numericRank % 100;
    if (mod100 >= 11 && mod100 <= 13) {
      return `${numericRank}th`;
    }
    switch (numericRank % 10) {
      case 1:
        return `${numericRank}st`;
      case 2:
        return `${numericRank}nd`;
      case 3:
        return `${numericRank}rd`;
      default:
        return `${numericRank}th`;
    }
  }

  function formatSpellRankLabel(rankOrKey, { longForm = false } = {}) {
    const rank = typeof rankOrKey === 'number' ? rankOrKey : getSpellRankNumber(rankOrKey);
    if (rank === 0) {
      return 'Cantrips';
    }
    if (rank == null) {
      return String(rankOrKey ?? '');
    }
    const ordinal = formatOrdinalRank(rank);
    return longForm ? `${ordinal} Level` : ordinal;
  }

  function normalizeDisplayedSpellSlots(runtimeSlots, slotDisplay) {
    const normalizedSlots = {};

    if (runtimeSlots && typeof runtimeSlots === 'object') {
      Object.entries(runtimeSlots).forEach(([slotKey, slotState]) => {
        const rank = getSpellRankNumber(slotKey);
        if (rank == null || rank === 0) {
          return;
        }
        const max = Math.max(0, Number(slotState?.max ?? slotState?.current ?? 0));
        const current = Math.max(0, Math.min(Number(slotState?.current ?? max), max || Number(slotState?.current ?? 0)));
        normalizedSlots[String(rank)] = { current, max };
      });
    }

    if (slotDisplay && typeof slotDisplay === 'object') {
      Object.entries(slotDisplay).forEach(([slotKey, slotCount]) => {
        const rank = getSpellRankNumber(slotKey);
        if (rank == null || rank === 0) {
          return;
        }
        const max = Math.max(0, Number(slotCount ?? 0));
        if (max <= 0) {
          return;
        }
        const existing = normalizedSlots[String(rank)] || {};
        const current = Math.max(0, Math.min(Number(existing.current ?? existing.max ?? max), max));
        normalizedSlots[String(rank)] = { current, max };
      });
    }

    return Object.fromEntries(
      Object.entries(normalizedSlots).sort(([a], [b]) => Number(a) - Number(b))
    );
  }

  function collectSpellRankGroups(spells) {
    if (!spells || typeof spells !== 'object') {
      return [];
    }
    const innateFeatSpells = Array.isArray(spells.featAugments?.innate_spells)
      ? spells.featAugments.innate_spells.map((entry) => ({
        ...entry,
        id: entry?.spell_id || entry?.id || '',
        name: entry?.spell_name || entry?.spell_id || entry?.name || '',
        rank: 0,
      }))
      : [];
    const grouped = new Map();
    const getSpellIdentity = (spell) => {
      if (typeof spell === 'string') {
        return spell;
      }
      if (!spell || typeof spell !== 'object') {
        return String(spell ?? '');
      }
      return String(spell.spell_id || spell.id || spell.name || spell.spell_name || JSON.stringify(spell));
    };
    const appendSpells = (entries, fallbackRank = null) => {
      if (!Array.isArray(entries) || entries.length === 0) {
        return;
      }
      entries.forEach((entry) => {
        const spell = entry && typeof entry === 'object' && entry.spell && typeof entry.spell === 'object'
          ? entry.spell
          : entry;
        const rank = getSpellRankNumber(
          spell?.rank
          ?? spell?.level
          ?? spell?.spell_level
          ?? spell?.cast_at_level
          ?? entry?.rank
          ?? entry?.level
          ?? fallbackRank
        );
        if (rank == null) {
          return;
        }
        if (!grouped.has(rank)) {
          grouped.set(rank, []);
        }
        const bucket = grouped.get(rank);
        const spellIdentity = getSpellIdentity(spell);
        if (!bucket.some((existing) => getSpellIdentity(existing) === spellIdentity)) {
          bucket.push(spell);
        }
      });
    };
    const appendRankedCollection = (collection, fallbackRank = null) => {
      if (!collection) {
        return;
      }
      if (Array.isArray(collection)) {
        appendSpells(collection, fallbackRank);
        return;
      }
      if (typeof collection !== 'object') {
        return;
      }
      Object.entries(collection).forEach(([rankKey, entries]) => {
        appendSpells(entries, getSpellRankNumber(rankKey) ?? fallbackRank);
      });
    };

    Object.entries(spells).forEach(([groupKey, groupSpells]) => {
      if (!Array.isArray(groupSpells) || groupSpells.length === 0) {
        return;
      }
      const rank = getSpellRankNumber(groupKey);
      if (rank == null) {
        return;
      }
      appendSpells(groupSpells, rank);
    });
    appendSpells(spells.cantrips, 0);
    appendSpells(spells.focusSpells);
    appendSpells(spells.preparedSpells);
    appendSpells(spells.knownSpells);
    appendRankedCollection(spells.spellbook, 1);
    appendRankedCollection(spells.spellsKnown ?? spells.spells_known);
    appendSpells(innateFeatSpells, 0);

    return Array.from(grouped.entries())
      .map(([rank, rankSpells]) => ({
        rank,
        label: formatSpellRankLabel(rank, { longForm: rank !== 0 }),
        spells: rankSpells,
      }))
      .sort((a, b) => a.rank - b.rank);
  }

  function normalizeSpellcastingData(spells, ...sources) {
    if (!spells || typeof spells !== 'object') {
      return {};
    }
    const sourcePool = [spells, ...sources].filter((entry) => entry && typeof entry === 'object');
    const pickArray = (...values) => {
      for (const value of values) {
        if (Array.isArray(value) && value.length > 0) {
          return value;
        }
      }
      return [];
    };
    const pickObject = (...values) => {
      for (const value of values) {
        if (value && typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length > 0) {
          return value;
        }
      }
      return {};
    };
    const topLevelSpellbook = pickObject(...sourcePool.map((entry) => entry.spellbook));
    const topLevelKnownSpells = pickObject(
      ...sourcePool.map((entry) => entry.spellsKnown),
      ...sourcePool.map((entry) => entry.spells_known)
    );
    return {
      ...spells,
      tradition: spells.tradition || spells.spellcastingTradition || spells.spellcasting_tradition || '',
      casting_ability: spells.casting_ability || spells.castingAbility || spells.key_ability || '',
      slots: spells.slots || spells.spellSlots || spells.spell_slots || {},
      first_level: pickArray(
        spells.first_level,
        spells.firstLevel,
        Array.isArray(spells.spellbook) ? spells.spellbook : null,
        ...sourcePool.map((entry) => entry.first_level),
        ...sourcePool.map((entry) => entry.firstLevel),
        ...sourcePool.map((entry) => entry.spells_first),
        ...sourcePool.map((entry) => Array.isArray(entry.spellbook) ? entry.spellbook : null)
      ),
      spellbook: pickObject(spells.spellbook, topLevelSpellbook),
      spellsKnown: pickObject(spells.spellsKnown, spells.spells_known, topLevelKnownSpells),
    };
  }

  const CANONICAL_SLOT_FRAMEWORKS = {
    humanoid: {
      main_hand: { label: 'Main Hand', category: 'held', count: 1 },
      off_hand: { label: 'Off Hand', category: 'held', count: 1 },
      armor: { label: 'Armor', category: 'worn', count: 1 },
      shield: { label: 'Shield', category: 'worn', count: 1 },
      head: { label: 'Head', category: 'worn', count: 1 },
      eyes: { label: 'Eyes', category: 'worn', count: 1 },
      neck: { label: 'Neck', category: 'worn', count: 1 },
      shoulders: { label: 'Shoulders / Cloak', category: 'worn', count: 1 },
      body: { label: 'Body / Clothing', category: 'worn', count: 1 },
      chest: { label: 'Chest / Shirt', category: 'worn', count: 1 },
      belt: { label: 'Belt', category: 'worn', count: 1 },
      wrists: { label: 'Wrists / Bracers', category: 'worn', count: 1 },
      hands: { label: 'Hands / Gloves', category: 'worn', count: 1 },
      feet: { label: 'Feet / Footwear', category: 'worn', count: 1 },
      ring: { label: 'Ring', category: 'worn', count: 2 },
      worn: { label: 'Generic Worn', category: 'worn', count: null },
    },
    quadruped: {
      head: { label: 'Head', category: 'worn', count: 1 },
      neck: { label: 'Neck', category: 'worn', count: 1 },
      body: { label: 'Body', category: 'worn', count: 1 },
      legs: { label: 'Legs', category: 'worn', count: 4 },
      worn: { label: 'Generic Worn', category: 'worn', count: null },
    },
    bird: {
      head: { label: 'Head', category: 'worn', count: 1 },
      body: { label: 'Body', category: 'worn', count: 1 },
      wings: { label: 'Wings', category: 'worn', count: 2 },
      worn: { label: 'Generic Worn', category: 'worn', count: null },
    },
  };

  function normalizeInventoryBodyShape(bodyShape = '') {
    const normalized = String(bodyShape || '').trim().toLowerCase();
    return Object.prototype.hasOwnProperty.call(CANONICAL_SLOT_FRAMEWORKS, normalized) ? normalized : 'humanoid';
  }

  function cloneSlotFramework(bodyShape = 'humanoid') {
    const framework = CANONICAL_SLOT_FRAMEWORKS[normalizeInventoryBodyShape(bodyShape)] || CANONICAL_SLOT_FRAMEWORKS.humanoid;
    return Object.fromEntries(Object.entries(framework).map(([slotKey, definition]) => [slotKey, { ...definition }]));
  }

  function buildEmptySlotState(bodyShape = 'humanoid') {
    const framework = cloneSlotFramework(bodyShape);
    const state = {};
    Object.entries(framework).forEach(([slotKey, definition]) => {
      if (definition.count === null) {
        state[slotKey] = [];
        return;
      }
      if (definition.count === 1) {
        state[slotKey] = null;
        return;
      }
      state[slotKey] = Array.from({ length: definition.count }, () => null);
    });
    state.unassigned = [];
    return state;
  }

  function normalizeWornSlotName(slot = '') {
    const normalized = String(slot || '').trim().toLowerCase();
    if (!normalized) {
      return '';
    }
    const aliasMap = {
      headwear: 'head',
      eyewear: 'eyes',
      necklace: 'neck',
      cloak: 'shoulders',
      bracelet: 'wrists',
      bracer: 'wrists',
      gloves: 'hands',
      shirt: 'chest',
      tabard: 'chest',
      pants: 'body',
      leggings: 'body',
      legwear: 'body',
      boots: 'feet',
      shoe: 'feet',
      shoes: 'feet',
    };
    const canonical = aliasMap[normalized] || normalized;
    return [
      'head',
      'eyes',
      'neck',
      'shoulders',
      'body',
      'chest',
      'legs',
      'belt',
      'wrists',
      'hands',
      'feet',
      'ring',
      'worn',
      'wings',
    ].includes(canonical) ? canonical : '';
  }

  function normalizeEquippedSlotKey(slotKey = '', bodyShape = 'humanoid') {
    const normalized = String(slotKey || '').trim().toLowerCase();
    if (!normalized) {
      return '';
    }
    if (['main_hand', 'off_hand', 'armor', 'shield'].includes(normalized)) {
      return normalized;
    }
    const wornSlot = normalizeWornSlotName(normalized);
    if (!wornSlot) {
      return '';
    }
    const framework = cloneSlotFramework(bodyShape);
    return Object.prototype.hasOwnProperty.call(framework, wornSlot) ? wornSlot : '';
  }

  function normalizeEquippedSlotIndex(slotIndex) {
    if (slotIndex === null || slotIndex === undefined || slotIndex === '') {
      return null;
    }
    const normalized = Number(slotIndex);
    if (!Number.isInteger(normalized) || normalized < 0) {
      return null;
    }
    return normalized;
  }

  function resolveExplicitWornSlot(item) {
    const metadata = item?.inventory_metadata || {};
    return normalizeWornSlotName(metadata.worn_slot || item?.worn_slot || '');
  }

  function deriveHandSlotsRequired(item) {
    const metadata = item?.inventory_metadata || {};
    if (metadata.hand_slots_required !== undefined && metadata.hand_slots_required !== null && metadata.hand_slots_required !== '') {
      return Math.max(0, Math.min(2, Number(metadata.hand_slots_required) || 0));
    }
    if (item?.hand_slots_required !== undefined && item?.hand_slots_required !== null && item?.hand_slots_required !== '') {
      return Math.max(0, Math.min(2, Number(item.hand_slots_required) || 0));
    }
    return ({
      '2': 2,
      '1': 1,
      '1+': 1,
    })[String(item?.hands || '')] || 0;
  }

  function assignSingleSlot(slotState, slotKey, reference) {
    if (!Object.prototype.hasOwnProperty.call(slotState, slotKey)) {
      slotState.unassigned.push(reference);
      return;
    }
    if (slotState[slotKey] === null) {
      slotState[slotKey] = reference;
      return;
    }
    slotState.unassigned.push(reference);
  }

  function assignHeldItem(slotState, reference, handsRequired) {
    const requiredHands = Math.max(1, Math.min(2, handsRequired || 0));
    if (!Object.prototype.hasOwnProperty.call(slotState, 'main_hand') || !Object.prototype.hasOwnProperty.call(slotState, 'off_hand')) {
      slotState.unassigned.push(reference);
      return;
    }
    if (requiredHands === 2) {
      if (slotState.main_hand === null && slotState.off_hand === null) {
        slotState.main_hand = reference;
        slotState.off_hand = reference;
        return;
      }
      slotState.unassigned.push(reference);
      return;
    }
    if (slotState.main_hand === null) {
      slotState.main_hand = reference;
      return;
    }
    if (slotState.off_hand === null) {
      slotState.off_hand = reference;
      return;
    }
    slotState.unassigned.push(reference);
  }

  function assignHeldItemToPreferredSlot(slotState, reference, handsRequired, preferredSlot) {
    const requiredHands = Math.max(1, Math.min(2, handsRequired || 0));
    if (!Object.prototype.hasOwnProperty.call(slotState, 'main_hand') || !Object.prototype.hasOwnProperty.call(slotState, 'off_hand')) {
      slotState.unassigned.push(reference);
      return;
    }
    if (requiredHands === 2) {
      if (slotState.main_hand === null && slotState.off_hand === null) {
        slotState.main_hand = reference;
        slotState.off_hand = reference;
        return;
      }
      slotState.unassigned.push(reference);
      return;
    }
    if (slotState[preferredSlot] === null) {
      slotState[preferredSlot] = reference;
      return;
    }
    const fallbackSlot = preferredSlot === 'main_hand' ? 'off_hand' : 'main_hand';
    if (slotState[fallbackSlot] === null) {
      slotState[fallbackSlot] = reference;
      return;
    }
    slotState.unassigned.push(reference);
  }

  function assignExplicitSlot(slotState, framework, reference, equipSlot, handsRequired, slotKey, slotIndex = null) {
    if (['main_hand', 'off_hand'].includes(slotKey)) {
      assignHeldItemToPreferredSlot(slotState, reference, handsRequired, slotKey);
      return;
    }
    if (!Object.prototype.hasOwnProperty.call(framework, slotKey) || !Object.prototype.hasOwnProperty.call(slotState, slotKey)) {
      slotState.unassigned.push(reference);
      return;
    }
    if (equipSlot === 'shield' && slotKey !== 'shield') {
      slotState.unassigned.push(reference);
      return;
    }
    if (equipSlot === 'armor' && !['armor', 'body'].includes(slotKey)) {
      slotState.unassigned.push(reference);
      return;
    }
    if (Array.isArray(slotState[slotKey])) {
      if (framework[slotKey]?.count !== null) {
        if (slotIndex !== null && Object.prototype.hasOwnProperty.call(slotState[slotKey], slotIndex) && slotState[slotKey][slotIndex] === null) {
          slotState[slotKey][slotIndex] = reference;
          return;
        }
        for (let index = 0; index < slotState[slotKey].length; index += 1) {
          if (slotState[slotKey][index] === null) {
            slotState[slotKey][index] = reference;
            return;
          }
        }
        slotState.unassigned.push(reference);
        return;
      }
      slotState[slotKey].push(reference);
      return;
    }
    assignSingleSlot(slotState, slotKey, reference);
  }

  function assignItemToSlotState(slotState, framework, item, bodyShape = 'humanoid') {
    if (!item || typeof item !== 'object') {
      return;
    }
    const metadata = item.inventory_metadata || {};
    const reference = { ...item };
    const equipSlot = String(metadata.equip_slot || item?.equip_slot || '').trim().toLowerCase();
    const explicitSlotKey = normalizeEquippedSlotKey(item?.equipped_slot_key || '', bodyShape);
    const explicitSlotIndex = normalizeEquippedSlotIndex(item?.equipped_slot_index);
    const handsRequired = deriveHandSlotsRequired(item);

    if (explicitSlotKey) {
      assignExplicitSlot(slotState, framework, reference, equipSlot, handsRequired, explicitSlotKey, explicitSlotIndex);
      return;
    }
    if (equipSlot === 'held') {
      assignHeldItem(slotState, reference, handsRequired);
      return;
    }
    if (equipSlot === 'armor') {
      if (Object.prototype.hasOwnProperty.call(framework, 'armor')) {
        assignSingleSlot(slotState, 'armor', reference);
        return;
      }
      if (Object.prototype.hasOwnProperty.call(framework, 'body')) {
        assignSingleSlot(slotState, 'body', reference);
        return;
      }
      slotState.unassigned.push(reference);
      return;
    }
    if (equipSlot === 'shield') {
      if (Object.prototype.hasOwnProperty.call(framework, 'shield')) {
        assignSingleSlot(slotState, 'shield', reference);
        return;
      }
      slotState.unassigned.push(reference);
      return;
    }

    let wornSlot = resolveExplicitWornSlot(item) || 'worn';
    if (!Object.prototype.hasOwnProperty.call(framework, wornSlot)) {
      wornSlot = 'worn';
    }
    if (!Object.prototype.hasOwnProperty.call(slotState, wornSlot)) {
      slotState.unassigned.push(reference);
      return;
    }
    if (Array.isArray(slotState[wornSlot])) {
      if (framework[wornSlot]?.count !== null) {
        for (let index = 0; index < slotState[wornSlot].length; index += 1) {
          if (slotState[wornSlot][index] === null) {
            slotState[wornSlot][index] = reference;
            return;
          }
        }
        slotState.unassigned.push(reference);
        return;
      }
      slotState[wornSlot].push(reference);
      return;
    }
    assignSingleSlot(slotState, wornSlot, reference);
  }

  function synthesizeInventorySlots(rawInventory = {}, carried = [], worn = {}, bodyShape = 'humanoid') {
    const normalizedBodyShape = normalizeInventoryBodyShape(bodyShape);
    const slotFramework = cloneSlotFramework(normalizedBodyShape);
    const slotState = buildEmptySlotState(normalizedBodyShape);
    const wornItems = [
      ...(Array.isArray(worn?.weapons) ? worn.weapons : []),
      ...(Array.isArray(worn?.accessories) ? worn.accessories : []),
      ...(worn?.armor ? [worn.armor] : []),
      ...(worn?.shield ? [worn.shield] : []),
    ];
    wornItems.forEach((item) => assignItemToSlotState(slotState, slotFramework, item, normalizedBodyShape));
    return {
      bodyShape: normalizedBodyShape,
      slotFramework,
      slotState,
      carried: Array.isArray(carried) ? carried : [],
      rawInventory,
    };
  }

  function normalizeInventoryState(rawInventory, fallbackCurrency = {}) {
    if (Array.isArray(rawInventory)) {
      const synthesized = synthesizeInventorySlots({}, rawInventory, {}, 'humanoid');
      return {
        carried: synthesized.carried,
        worn: {},
        equipped: [],
        stashed: [],
        currency: fallbackCurrency,
        totalBulk: null,
        bodyShape: synthesized.bodyShape,
        slotFramework: synthesized.slotFramework,
        slotState: synthesized.slotState,
      };
    }
    if (!rawInventory || typeof rawInventory !== 'object') {
      const synthesized = synthesizeInventorySlots({}, [], {}, 'humanoid');
      return {
        carried: [],
        worn: {},
        equipped: [],
        stashed: [],
        currency: fallbackCurrency,
        totalBulk: null,
        bodyShape: synthesized.bodyShape,
        slotFramework: synthesized.slotFramework,
        slotState: synthesized.slotState,
      };
    }
    const carried = Array.isArray(rawInventory.carried) ? rawInventory.carried : [];
    const worn = rawInventory.worn && typeof rawInventory.worn === 'object' ? rawInventory.worn : {};
    const bodyShape = normalizeInventoryBodyShape(rawInventory.bodyShape || rawInventory.body_shape || 'humanoid');
    const hasSlotFramework = rawInventory.slotFramework && typeof rawInventory.slotFramework === 'object' && Object.keys(rawInventory.slotFramework).length > 0;
    const hasSlotState = rawInventory.slotState && typeof rawInventory.slotState === 'object' && Object.keys(rawInventory.slotState).length > 0;
    const synthesized = (!hasSlotFramework || !hasSlotState)
      ? synthesizeInventorySlots(rawInventory, carried, worn, bodyShape)
      : null;
    return {
      carried,
      worn,
      equipped: Array.isArray(rawInventory.equipped) ? rawInventory.equipped : [],
      stashed: Array.isArray(rawInventory.stashed) ? rawInventory.stashed : [],
      currency: rawInventory.currency && typeof rawInventory.currency === 'object'
        ? rawInventory.currency
        : fallbackCurrency,
      totalBulk: Number.isFinite(Number(rawInventory.totalBulk ?? rawInventory.total_bulk))
        ? Number(rawInventory.totalBulk ?? rawInventory.total_bulk)
        : null,
      bodyShape,
      slotFramework: hasSlotFramework ? rawInventory.slotFramework : synthesized.slotFramework,
      slotState: hasSlotState ? rawInventory.slotState : synthesized.slotState,
    };
  }

  function normalizeSkillsList(skills) {
    if (Array.isArray(skills)) {
      return skills.map((skill) => {
        if (skill && typeof skill === 'object') {
          return {
            ...skill,
            name: skill.name || skill.label || skill.id || 'Skill',
            modifier: Number(skill.modifier ?? skill.bonus ?? 0),
            proficiency: skill.proficiency || skill.proficiencyRank || skill.rank || '',
          };
        }
        return {
          name: String(skill || 'Skill'),
          modifier: 0,
          proficiency: '',
        };
      });
    }
    if (!skills || typeof skills !== 'object') {
      return [];
    }
    return Object.entries(skills).map(([name, skillState]) => ({
      name,
      modifier: Number(
        (skillState && typeof skillState === 'object')
          ? (skillState.bonus ?? skillState.modifier ?? 0)
          : 0
      ),
      proficiency: (skillState && typeof skillState === 'object')
        ? (skillState.proficiencyRank || skillState.proficiency || skillState.rank || '')
        : String(skillState || ''),
    }));
  }

  function collectCharacterSkillEntries(source) {
    const state = source?.data || source || {};
    const features = state.features || source?.features || {};
    const featTraining = features.featTraining || {};
    const conditionalSkillMods = Array.isArray(features?.featConditionalModifiers?.skills)
      ? features.featConditionalModifiers.skills
      : [];

    const skillMap = new Map();
    const upsert = (entry) => {
      const name = String(entry?.name || '').trim();
      if (!name) {
        return;
      }
      const key = name.toLowerCase();
      const existing = skillMap.get(key) || { name, modifier: 0, proficiency: '' };
      const nextModifier = Number(entry?.modifier ?? existing.modifier ?? 0);
      const nextProficiency = entry?.proficiency || existing.proficiency || '';
      skillMap.set(key, {
        name,
        modifier: Number.isFinite(nextModifier) ? nextModifier : 0,
        proficiency: nextProficiency,
      });
    };

    normalizeSkillsList(state.skills || source?.skills || []).forEach(upsert);

    if (Array.isArray(featTraining.skills)) {
      featTraining.skills.forEach((name) => {
        upsert({ name, modifier: 0, proficiency: 'trained' });
      });
    }

    if (Array.isArray(featTraining.lore)) {
      featTraining.lore.forEach((name) => {
        upsert({ name: `${name} Lore`, modifier: 0, proficiency: 'trained' });
      });
    }

    conditionalSkillMods.forEach((entry) => {
      const targetName = String(entry?.target || entry?.skill || entry?.name || '').trim();
      if (!targetName) {
        return;
      }
      const modifier = Number(entry?.modifier ?? entry?.value ?? 0);
      const existing = skillMap.get(targetName.toLowerCase()) || { name: targetName, modifier: 0, proficiency: '' };
      upsert({
        name: existing.name,
        modifier: (Number.isFinite(existing.modifier) ? existing.modifier : 0) + (Number.isFinite(modifier) ? modifier : 0),
        proficiency: existing.proficiency,
      });
    });

    return Array.from(skillMap.values());
  }

  function formatInventoryItemList(items) {
    if (!Array.isArray(items) || items.length === 0) {
      return '';
    }
    return items
      .map((item) => {
        const itemName = item?.name || item;
        const itemId = item?.item_id || item?.id || '';
        const qty = item?.quantity || 1;
        const qtyLabel = qty > 1 ? ` x${qty}` : '';
        const equipped = item?.equipped ? ' <span class="item-tag equipped">E</span>' : '';
        const type = item?.type || item?.category || '';
        const bulk = item?.bulk != null ? item.bulk : '';
        const desc = item?.description || '';
        return `<li data-item-id="${itemId}" data-type="${type}" data-qty="${qty}" data-bulk="${bulk}" data-desc="${String(desc).replace(/"/g, '&quot;')}">${itemName}${qtyLabel}${equipped}</li>`;
      })
      .join('');
  }

  function collectWornInventoryItems(worn = {}) {
    return [
      ...(Array.isArray(worn.weapons) ? worn.weapons : []),
      ...(Array.isArray(worn.accessories) ? worn.accessories : []),
      ...(worn.armor ? [worn.armor] : []),
      ...(worn.shield ? [worn.shield] : []),
    ].filter((item) => item && typeof item === 'object');
  }

  function collectInventoryItems(inventory, equipment = []) {
    const normalizedInventory = normalizeInventoryState(inventory);
    const items = [
      ...collectWornInventoryItems(normalizedInventory.worn).map((item) => ({ ...item, __inventoryLocation: 'worn' })),
      ...normalizedInventory.carried.map((item) => ({ ...item, __inventoryLocation: 'carried' })),
      ...normalizedInventory.equipped.map((item) => ({ ...item, __inventoryLocation: 'equipped' })),
      ...normalizedInventory.stashed.map((item) => ({ ...item, __inventoryLocation: 'stashed' })),
      ...(Array.isArray(equipment) ? equipment.map((item) => ({ ...item, __inventoryLocation: item?.location || 'carried' })) : []),
    ];

    const dedupe = new Map();
    items.forEach((item) => {
      if (!item || typeof item !== 'object') {
        return;
      }
      const key = String(item.item_instance_id || `${item.item_id || item.id || item.name || 'item'}:${item.__inventoryLocation || 'carried'}`);
      if (!dedupe.has(key)) {
        dedupe.set(key, item);
      }
    });

    return Array.from(dedupe.values());
  }

  function resolveInventoryFilterType(item) {
    if (!item || typeof item !== 'object') {
      return 'misc';
    }
    if (isWeaponItem(item)) {
      return 'weapon';
    }
    const equipSlot = String(item?.inventory_metadata?.equip_slot || item?.equip_slot || '').toLowerCase();
    const itemType = String(item?.item_type || item?.type || item?.category || '').toLowerCase();
    if (equipSlot === 'armor' || equipSlot === 'shield' || ['armor', 'shield'].includes(itemType)) {
      return 'armor';
    }
    if (isConsumableItem(item)) {
      return 'consumable';
    }
    if (item?.inventory_metadata?.container || itemType.includes('gear') || itemType.includes('tool') || itemType.includes('utility')) {
      return 'utility';
    }
    return 'misc';
  }

  function getSlotLabel(slotKey, definition, slotIndex = null) {
    const baseLabel = String(definition?.label || slotKey || 'Slot');
    return slotIndex == null ? baseLabel : `${baseLabel} ${slotIndex + 1}`;
  }

  function findItemSlotAssignment(slotState, item) {
    const itemInstanceId = String(item?.item_instance_id || '');
    const itemId = String(item?.item_id || item?.id || '');
    if (!slotState || typeof slotState !== 'object') {
      return null;
    }

    for (const [slotKey, slotValue] of Object.entries(slotState)) {
      if (slotKey === 'unassigned') {
        continue;
      }
      if (Array.isArray(slotValue)) {
        for (let index = 0; index < slotValue.length; index += 1) {
          const entry = slotValue[index];
          if (!entry || typeof entry !== 'object') {
            continue;
          }
          if ((itemInstanceId && String(entry.item_instance_id || '') === itemInstanceId) || (!itemInstanceId && itemId && String(entry.item_id || '') === itemId)) {
            return { slotKey, slotIndex: index, entry };
          }
        }
        continue;
      }
      if (slotValue && typeof slotValue === 'object') {
        if ((itemInstanceId && String(slotValue.item_instance_id || '') === itemInstanceId) || (!itemInstanceId && itemId && String(slotValue.item_id || '') === itemId)) {
          return { slotKey, slotIndex: null, entry: slotValue };
        }
      }
    }

    return null;
  }

  function getCompatibleSlotOptions(item, inventory) {
    const framework = inventory?.slotFramework || {};
    const slotState = inventory?.slotState || {};
    const metadata = item?.inventory_metadata || {};
    const equipSlot = String(metadata.equip_slot || item?.equip_slot || '').toLowerCase();
    const preferredWornSlot = String(metadata.worn_slot || item?.worn_slot || '').toLowerCase();
    const handSlotsRequired = Math.max(0, Number(metadata.hand_slots_required ?? item?.hand_slots_required ?? 0));
    const explicitlyEquippable = Boolean(metadata.equippable ?? item?.equippable);
    const hasEquipHint = explicitlyEquippable || equipSlot !== '' || preferredWornSlot !== '' || handSlotsRequired > 0;
    const currentAssignment = findItemSlotAssignment(slotState, item);
    const options = [];

    const canUseSlot = (slotKey, slotIndex = null) => {
      if (!Object.prototype.hasOwnProperty.call(framework, slotKey)) {
        return false;
      }
      if (currentAssignment && currentAssignment.slotKey === slotKey && currentAssignment.slotIndex === slotIndex) {
        return true;
      }
      const slotValue = slotState[slotKey];
      if (Array.isArray(slotValue)) {
        if (slotIndex == null || !Object.prototype.hasOwnProperty.call(slotValue, slotIndex)) {
          return false;
        }
        return !slotValue[slotIndex];
      }
      return !slotValue;
    };

    const pushSlotOptions = (slotKey) => {
      if (!Object.prototype.hasOwnProperty.call(framework, slotKey)) {
        return;
      }
      const definition = framework[slotKey] || {};
      const count = definition.count;
      if (count == null) {
        options.push({ slotKey, slotIndex: null, label: getSlotLabel(slotKey, definition) });
        return;
      }
      if (count === 1) {
        if (canUseSlot(slotKey, null)) {
          options.push({ slotKey, slotIndex: null, label: getSlotLabel(slotKey, definition) });
        }
        return;
      }
      for (let index = 0; index < count; index += 1) {
        if (canUseSlot(slotKey, index)) {
          options.push({ slotKey, slotIndex: index, label: getSlotLabel(slotKey, definition, index) });
        }
      }
    };

    if (equipSlot === 'held') {
      if (handSlotsRequired >= 2) {
        if (canUseSlot('main_hand', null) && canUseSlot('off_hand', null)) {
          options.push({ slotKey: 'main_hand', slotIndex: null, label: 'Both Hands' });
        }
        return options;
      }
      if (canUseSlot('main_hand', null)) {
        options.push({ slotKey: 'main_hand', slotIndex: null, label: 'Main Hand' });
      }
      if (canUseSlot('off_hand', null)) {
        options.push({ slotKey: 'off_hand', slotIndex: null, label: 'Off Hand' });
      }
      return options;
    }

    if (equipSlot === 'armor') {
      if (Object.prototype.hasOwnProperty.call(framework, 'armor')) {
        pushSlotOptions('armor');
      } else {
        pushSlotOptions('body');
      }
      return options;
    }

    if (equipSlot === 'shield') {
      pushSlotOptions('shield');
      return options;
    }

    if (!hasEquipHint) {
      return options;
    }

    const resolvedWornSlot = preferredWornSlot || 'worn';
    if (Object.prototype.hasOwnProperty.call(framework, resolvedWornSlot)) {
      pushSlotOptions(resolvedWornSlot);
    } else {
      pushSlotOptions('worn');
    }

    return options;
  }

  function renderInventorySlotGrid(inventory, feedback = null) {
    const framework = inventory?.slotFramework || {};
    const slotState = inventory?.slotState || {};
    const entries = [];
    const highlightedSlotKey = String(feedback?.slotKey || '').trim();
    const highlightedSlotIndex = Number.isInteger(feedback?.slotIndex) ? feedback.slotIndex : null;
    const slotTone = String(feedback?.tone || '').trim();
    const buildUnequipButton = (occupant, slotKey, slotIndex = null) => {
      const itemInstanceId = String(occupant?.item_instance_id || '').trim();
      if (!itemInstanceId) {
        return '';
      }
      const slotIndexAttr = Number.isInteger(slotIndex) ? ` data-slot-index="${slotIndex}"` : '';
      return `
        <div class="inventory-slot__actions">
          <button
            type="button"
            class="inventory-slot__button"
            data-inventory-action="unequip"
            data-item-instance-id="${escapeTooltipAttr(itemInstanceId)}"
            data-item-id="${escapeTooltipAttr(occupant?.item_id || '')}"
            data-item-name="${escapeTooltipAttr(occupant?.name || occupant?.item_id || 'Item')}"
            data-slot-key="${escapeTooltipAttr(slotKey)}"${slotIndexAttr}
          >Unequip</button>
        </div>
      `;
    };

    Object.entries(framework).forEach(([slotKey, definition]) => {
      const count = definition?.count;
      const isSlotHighlighted = highlightedSlotKey !== '' && highlightedSlotKey === slotKey;
      if (count == null) {
        const assigned = Array.isArray(slotState[slotKey]) ? slotState[slotKey].filter(Boolean) : [];
        entries.push(`
          <div class="inventory-slot${isSlotHighlighted ? ` inventory-slot--highlight inventory-slot--highlight-${escapeTooltipAttr(slotTone || 'info')}` : ''}">
            <div class="inventory-slot__label">${escapeTooltipAttr(getSlotLabel(slotKey, definition))}</div>
            <div class="inventory-slot__item">${assigned.length ? escapeTooltipAttr(assigned.map((entry) => entry?.name || entry?.item_id || 'Item').join(', ')) : 'Empty'}</div>
            <div class="inventory-slot__meta">${assigned.length ? `${assigned.length} assigned` : 'Available'}</div>
          </div>
        `);
        return;
      }

      if (count === 1) {
        const occupant = slotState[slotKey];
        entries.push(`
          <div class="inventory-slot${occupant ? '' : ' inventory-slot--empty'}${isSlotHighlighted ? ` inventory-slot--highlight inventory-slot--highlight-${escapeTooltipAttr(slotTone || 'info')}` : ''}">
            <div class="inventory-slot__label">${escapeTooltipAttr(getSlotLabel(slotKey, definition))}</div>
            <div class="inventory-slot__item">${escapeTooltipAttr(occupant?.name || occupant?.item_id || 'Empty')}</div>
            <div class="inventory-slot__meta">${occupant ? escapeTooltipAttr(occupant.equip_slot || 'Equipped') : 'Available'}</div>
            ${occupant ? buildUnequipButton(occupant, slotKey) : ''}
          </div>
        `);
        return;
      }

      for (let index = 0; index < count; index += 1) {
        const occupant = Array.isArray(slotState[slotKey]) ? slotState[slotKey][index] : null;
        const isIndexedSlotHighlighted = isSlotHighlighted && highlightedSlotIndex === index;
        entries.push(`
          <div class="inventory-slot${occupant ? '' : ' inventory-slot--empty'}${isIndexedSlotHighlighted ? ` inventory-slot--highlight inventory-slot--highlight-${escapeTooltipAttr(slotTone || 'info')}` : ''}">
            <div class="inventory-slot__label">${escapeTooltipAttr(getSlotLabel(slotKey, definition, index))}</div>
            <div class="inventory-slot__item">${escapeTooltipAttr(occupant?.name || occupant?.item_id || 'Empty')}</div>
            <div class="inventory-slot__meta">${occupant ? escapeTooltipAttr(occupant.equip_slot || 'Equipped') : 'Available'}</div>
            ${occupant ? buildUnequipButton(occupant, slotKey, index) : ''}
          </div>
        `);
      }
    });

    return entries.join('') || '<div class="inventory-slot inventory-slot--empty">No slot data loaded</div>';
  }

  function renderInventoryPanelList(items, inventory, feedback = null) {
    if (!Array.isArray(items) || items.length === 0) {
      return '<li class="inventory-panel__empty">No items in inventory</li>';
    }

    return items.map((item) => {
      const itemName = item?.name || item?.item_id || item?.id || 'Item';
      const itemId = item?.item_id || item?.id || '';
      const itemInstanceId = item?.item_instance_id || '';
      const qty = Math.max(1, Number(item?.quantity ?? 1));
      const bulk = item?.bulk != null ? String(item.bulk) : '';
      const desc = item?.description || item?.desc || '';
      const type = resolveInventoryFilterType(item);
      const icon = { weapon: 'W', armor: 'A', consumable: 'C', utility: 'U', misc: 'M' }[type] || 'I';
      const assignment = findItemSlotAssignment(inventory?.slotState || {}, item);
      const assignmentLabel = assignment
        ? getSlotLabel(assignment.slotKey, inventory?.slotFramework?.[assignment.slotKey] || { label: assignment.slotKey }, assignment.slotIndex)
        : '';
      const slotOptions = getCompatibleSlotOptions(item, inventory);
      const canAssign = Boolean(itemInstanceId) && slotOptions.length > 0;
      const isWorn = String(item?.__inventoryLocation || item?.location || '') === 'worn';
      const isFeedbackItem = String(feedback?.itemInstanceId || '') !== '' && String(feedback?.itemInstanceId || '') === String(itemInstanceId);
      const feedbackTone = String(feedback?.tone || '').trim();
      const isPending = isFeedbackItem && feedbackTone === 'pending';
      const locationLabel = isWorn ? `Equipped${assignmentLabel ? ` · ${assignmentLabel}` : ''}` : String(item?.__inventoryLocation || item?.location || 'carried').replace(/_/g, ' ');
      const optionMarkup = slotOptions.map((option) => {
        const value = `${option.slotKey}::${option.slotIndex == null ? '' : option.slotIndex}`;
        const selected = (assignment && assignment.slotKey === option.slotKey && assignment.slotIndex === option.slotIndex)
          || (!assignment && slotOptions[0] === option)
          ? ' selected'
          : '';
        return `<option value="${escapeTooltipAttr(value)}"${selected}>${escapeTooltipAttr(option.label)}</option>`;
      }).join('');
      const assignButtonLabel = isPending && feedback?.action === 'assign' ? 'Assigning...' : 'Assign';
      const unequipButtonLabel = isPending && feedback?.action === 'unequip' ? 'Unequipping...' : 'Unequip';
      const assignButtonsMarkup = slotOptions.map((option, index) => {
        const slotButtonLabel = slotOptions.length === 1 ? `Assign to ${option.label}` : option.label;
        return `
          <button
            type="button"
            class="inv-item__button${index === 0 ? ' inv-item__button--primary' : ''}"
            data-inventory-action="assign"
            data-item-instance-id="${escapeTooltipAttr(itemInstanceId)}"
            data-item-id="${escapeTooltipAttr(itemId)}"
            data-item-name="${escapeTooltipAttr(itemName)}"
            data-slot-key="${escapeTooltipAttr(option.slotKey)}"
            data-slot-label="${escapeTooltipAttr(option.label)}"${option.slotIndex == null ? '' : ` data-slot-index="${escapeTooltipAttr(option.slotIndex)}"`}
            ${isPending ? ' disabled' : ''}
          >${escapeTooltipAttr(isPending && feedback?.action === 'assign' && index === 0 ? assignButtonLabel : slotButtonLabel)}</button>
        `;
      }).join('');
      const actionMarkup = !itemInstanceId
        ? '<span class="inv-item__status">Static item</span>'
        : (canAssign
          ? `
            ${assignButtonsMarkup}
            <select class="inv-item__slot-select" data-slot-select hidden aria-hidden="true"${isPending ? ' disabled' : ''}>
              ${optionMarkup}
            </select>
            ${isWorn ? `<button type="button" class="inv-item__button" data-inventory-action="unequip" data-item-instance-id="${escapeTooltipAttr(itemInstanceId)}" data-item-id="${escapeTooltipAttr(itemId)}" data-item-name="${escapeTooltipAttr(itemName)}"${isPending ? ' disabled' : ''}>${unequipButtonLabel}</button>` : ''}
          `
          : (isWorn
            ? `<button type="button" class="inv-item__button" data-inventory-action="unequip" data-item-instance-id="${escapeTooltipAttr(itemInstanceId)}" data-item-id="${escapeTooltipAttr(itemId)}" data-item-name="${escapeTooltipAttr(itemName)}"${isPending ? ' disabled' : ''}>${unequipButtonLabel}</button>`
            : '<span class="inv-item__status">No valid slot</span>'));

      return `
        <li
          class="inv-item${isWorn ? ' inv-item--equipped' : ''}${isPending ? ' inv-item--pending' : ''}${isFeedbackItem && feedbackTone === 'success' ? ' inv-item--highlight-success' : ''}${isFeedbackItem && feedbackTone === 'error' ? ' inv-item--highlight-error' : ''}"
          data-type="${escapeTooltipAttr(type)}"
          data-item-id="${escapeTooltipAttr(itemId)}"
          data-item-instance-id="${escapeTooltipAttr(itemInstanceId)}"
          data-desc="${escapeTooltipAttr(desc)}"
          data-bulk="${escapeTooltipAttr(bulk)}"
          data-tooltip-type="${escapeTooltipAttr(type)}"
        >
          <span class="inv-item__icon">${icon}</span>
          <div class="inv-item__info">
            <div class="inv-item__name">${escapeTooltipAttr(itemName)}${qty > 1 ? ` ×${qty}` : ''}</div>
            <div class="inv-item__meta">${escapeTooltipAttr(locationLabel)}${bulk ? ` · Bulk ${escapeTooltipAttr(bulk)}` : ''}</div>
          </div>
          <div class="inv-item__actions">
            ${actionMarkup}
          </div>
        </li>
      `;
    }).join('');
  }

  function isConsumableItem(item) {
    if (!item || typeof item !== 'object') {
      return false;
    }
    const searchSpace = [
      item.type,
      item.category,
      item.subtype,
      item.traits,
      item.name,
    ]
      .flatMap((value) => Array.isArray(value) ? value : [value])
      .filter(Boolean)
      .join(' ')
      .toLowerCase();

    return [
      'consumable',
      'potion',
      'elixir',
      'bomb',
      'scroll',
      'oil',
      'mutagen',
      'talisman',
      'wand',
      'ammo',
      'ammunition',
      'food',
      'ration',
      'water',
      'waterskin',
    ].some((keyword) => searchSpace.includes(keyword));
  }

  function extractConsumableItems(inventory, equipment = []) {
    const normalizedInventory = normalizeInventoryState(inventory);
    const worn = normalizedInventory.worn || {};
    const wornItems = [
      ...(Array.isArray(worn.weapons) ? worn.weapons : []),
      ...(Array.isArray(worn.accessories) ? worn.accessories : []),
      ...(worn.armor ? [worn.armor] : []),
    ];
    return [...normalizedInventory.carried, ...wornItems, ...(Array.isArray(equipment) ? equipment : [])]
      .filter((item) => item && typeof item === 'object')
      .filter(isConsumableItem);
  }

  function isWeaponItem(item) {
    if (!item || typeof item !== 'object') {
      return false;
    }
    const searchSpace = [
      item.type,
      item.category,
      item.subtype,
      item.group,
      item.weapon_group,
      item.traits,
      item.name,
      item.damage,
    ]
      .flatMap((value) => Array.isArray(value) ? value : [value])
      .filter(Boolean)
      .join(' ')
      .toLowerCase();

    return ['weapon', 'strike', 'bow', 'blade', 'hammer', 'sword', 'axe', 'spear', 'crossbow'].some((keyword) => searchSpace.includes(keyword));
  }

  function extractReadyWeapons(inventory, equipment = []) {
    const normalizedInventory = normalizeInventoryState(inventory);
    const worn = normalizedInventory.worn || {};
    const wornWeapons = (Array.isArray(worn.weapons) ? worn.weapons : [])
      .filter((item) => item && typeof item === 'object')
      .map((item) => ({ ...item, __ready: true, __source: 'equipped' }));
    const packedWeapons = [...normalizedInventory.carried, ...(Array.isArray(equipment) ? equipment : [])]
      .filter((item) => item && typeof item === 'object')
      .filter(isWeaponItem)
      .map((item) => ({
        ...item,
        __ready: Boolean(item.equipped || item.readied || item.ready || item.worn),
        __source: item.equipped || item.readied || item.ready || item.worn ? 'equipped' : 'carried',
      }));
    const dedupe = new Map();
    [...wornWeapons, ...packedWeapons].forEach((item) => {
      const key = String(item?.item_id || item?.id || item?.name || '').trim().toLowerCase();
      if (!key || dedupe.has(key)) {
        return;
      }
      dedupe.set(key, item);
    });

    const allWeapons = Array.from(dedupe.values());
    const readyWeapons = allWeapons.filter((item) => item.__ready);
    return (readyWeapons.length ? readyWeapons : allWeapons).map((item) => ({
      id: item.item_id || item.id || item.name || 'weapon',
      name: item.name || item.item_id || 'Weapon',
      damage: item.damage || item.weapon_damage || '',
      traits: Array.isArray(item.traits) ? item.traits.join(', ') : (item.traits || ''),
      description: item.description || item.desc || '',
      sourceLabel: item.__source === 'equipped' ? 'Ready' : 'Carried',
    }));
  }

  function resolveConsumableHealing(item) {
    const candidates = [
      item?.healing?.amount,
      item?.healing_amount,
      item?.heal_amount,
      item?.healing,
      item?.effects?.healing,
    ];

    for (const candidate of candidates) {
      const numeric = Number(candidate);
      if (Number.isFinite(numeric) && numeric > 0) {
        return numeric;
      }
    }

    return 0;
  }

  function getActionRailCost(rawValue, fallback = 1) {
    if (typeof rawValue === 'number' && Number.isFinite(rawValue)) {
      return Math.max(0, Math.min(3, rawValue));
    }
    const normalized = String(rawValue ?? '').trim().toLowerCase();
    if (normalized === '') {
      return fallback;
    }
    if (normalized === 'free' || normalized === 'reaction' || normalized === '0') {
      return 0;
    }
    const numeric = Number(normalized);
    if (Number.isFinite(numeric)) {
      return Math.max(0, Math.min(3, numeric));
    }
    return fallback;
  }

  function formatActionRailCost(cost) {
    const numericCost = Number(cost);
    if (!Number.isFinite(numericCost)) {
      return '';
    }
    if (numericCost <= 0) {
      return 'Free';
    }
    return `${numericCost} action${numericCost === 1 ? '' : 's'}`;
  }

  function getActionRailRemainingActions(context) {
    const remaining = Number(context?.actions?.actionsRemaining);
    return Number.isFinite(remaining) ? Math.max(0, remaining) : null;
  }

  function buildActionRailEntrySummary(parts) {
    return (Array.isArray(parts) ? parts : [])
      .map((part) => String(part ?? '').trim())
      .filter(Boolean)
      .join(' • ');
  }

  function estimateInventoryBulk(items) {
    if (!Array.isArray(items) || items.length === 0) {
      return 0;
    }
    let total = 0;
    items.forEach((item) => {
      const qty = Math.max(1, Number(item?.quantity ?? 1));
      const rawBulk = item?.bulk;
      if (rawBulk == null || rawBulk === '') {
        return;
      }
      if (typeof rawBulk === 'number') {
        total += rawBulk * qty;
        return;
      }
      const normalized = String(rawBulk).trim().toLowerCase();
      if (normalized === 'l') {
        total += 0.1 * qty;
        return;
      }
      const numeric = Number(normalized);
      if (Number.isFinite(numeric)) {
        total += numeric * qty;
      }
    });
    return total;
  }

  function formatBulkValue(value) {
    const numeric = Number(value);
    if (!Number.isFinite(numeric)) {
      return '0';
    }
    return Number.isInteger(numeric) ? String(numeric) : numeric.toFixed(1).replace(/\.0$/, '');
  }

  function extractRuntimeResourcesFromEntityState(statePayload, baseResources = {}) {
    if (!statePayload || typeof statePayload !== 'object') {
      return null;
    }

    const nextResources = { ...(baseResources || {}) };
    const nestedState = statePayload.state && typeof statePayload.state === 'object'
      ? statePayload.state
      : {};
    let hasChanges = false;

    const slotSource = (statePayload.spell_slots && typeof statePayload.spell_slots === 'object')
      ? statePayload.spell_slots
      : ((nestedState.spell_slots && typeof nestedState.spell_slots === 'object') ? nestedState.spell_slots : null);
    if (slotSource) {
      const spellSlots = {};
      Object.entries(slotSource).forEach(([slotKey, slotState]) => {
        const rank = getSpellRankNumber(slotKey);
        if (rank == null || rank === 0) {
          return;
        }
        const max = Math.max(0, Number(slotState?.max ?? 0));
        const used = Math.max(0, Number(slotState?.used ?? 0));
        spellSlots[String(rank)] = {
          current: Math.max(0, max - used),
          max,
        };
      });
      if (Object.keys(spellSlots).length > 0) {
        nextResources.spellSlots = {
          ...normalizeDisplayedSpellSlots(baseResources?.spellSlots, null),
          ...spellSlots,
        };
        hasChanges = true;
      }
    }

    const focusCurrent = statePayload.focus_points ?? nestedState.focus_points;
    if (focusCurrent != null && Number.isFinite(Number(focusCurrent))) {
      const current = Math.max(0, Number(focusCurrent));
      const existingFocus = (baseResources && typeof baseResources.focusPoints === 'object')
        ? baseResources.focusPoints
        : {};
      nextResources.focusPoints = {
        ...existingFocus,
        current,
        max: Math.max(current, Number(existingFocus.max ?? current)),
      };
      hasChanges = true;
    }

    return hasChanges ? nextResources : null;
  }

  /**
   * UIManager — [THIN-CLIENT: shell UI + chat adapter]
   *
   * Responsibilities (presentation only):
   *   - DOM interactions and UI updates for the hexmap shell
   *   - Chat adapter: rendering messages, managing channels, submitting chat
   *
   * NOT responsible for:
   *   - Gameplay rules or state mutations (GameCoordinator owns that)
   *   - Server state polling (HexmapStateSync owns that)
   *   - API calls for combat actions (hexmap-api.js owns that)
   */
  class UIManager {
    constructor(stateManager = null) {
      this.stateManager = stateManager;
      this.elements = {};
      this.embeddedCharacterSheetUrl = null;
      this.lastServerMessageAt = 0;
      this.serverMessageCooldownMs = 3000;
      this.lastRoomViewKey = null;
      this.roomViewRequestToken = 0;
      this.roomViewCache = new Map();
      this.roomViewInflight = new Map();
      this.roomViewCacheTtlMs = 60000;
      this.roomViewPendingCacheTtlMs = 2000;
      this.roomViewRefreshCooldownMs = 2500;
      this.roomViewRetryDelayMs = 3000;
      this.roomViewRetryTimer = null;
      this.roomViewRetryStartedAt = new Map();
      this.roomViewRetryWindowMs = 180000;
      this.pendingChatRequests = new Map();
      this.lastChatTurnStatusKey = '';
      this.roomTurnSequenceCache = new Map();
      this.roomChatBusy = false;
      this.roomChatQueueDraining = false;
      this.roomChatDeferredMessages = [];
      // Channel state
      this.activeChannel = 'room';
      this.channels = { room: { key: 'room', label: 'Room', type: 'room', active: true } };
      // Session view state
      this.activeSessionView = 'room'; // room | narrative | party | gm-private | system-log
      /** @type {ChatSessionApi|null} */
      this.chatSessionApi = null;
      this.chatCacheTtlMs = 15000;
      this.roomChatCache = new Map();
      this.roomChatInflight = new Map();
      this.sessionViewCache = new Map();
      this.sessionViewInflight = new Map();
      this.chatViewStateCache = new Map();
      this.activeActionRailCategory = null;
      this.actionRailFilters = {};
      this.actionRailDescriptionsCollapsed = true;
      this.activeGameShellTab = 'map';
      this.navigateLocationGroups = [];
      this.navigateLocationsCampaignId = null;
      this.navigateLocationsInflight = null;
      this.navigateActiveRoom = null;
      this.actionRailRealClockTimer = null;
      this.actionRailAutomationTogglePending = false;
      this.currentCharacterInventoryContext = null;
      this.currentMerchantRoomId = null;
      this.currentMerchantRef = null;
      this.currentMerchantCandidates = [];
      this.currentMerchantContext = null;
      this.currentMerchantStatus = { tone: 'info', message: 'Waiting for a merchant in the active room.' };
      this.currentMerchantFilterText = '';
      this.currentMerchantCatalogSearch = { query: '', roomId: null, merchantRef: null, status: 'idle', results: [], error: '' };
      this.merchantPanelRequestToken = 0;
      this.merchantCatalogSearchRequestToken = 0;
      this.merchantPanelRetryTimer = null;
      this.merchantPanelRetryAttempts = 0;
      this.inventoryActionStatusTimer = null;
      this.setupActionFooterToggle();
      this.setupFullscreenToggle();
      this.cacheElements();
      this.activeGameShellTab = this.resolveInitialGameShellTab();
      this.setupPartyRailHandlers();
      this.setupInventoryPanelActions();
      this.setupMerchantPanelActions();
      this.setupGameShellTabEffects();
      this.refreshActiveGameShellTab({ force: true });
      this.setupChatLog();
      this.setupChannelTabs();
      this.setupSessionViewTabs();
      this.setupActionRail();
      this.syncChatTurnStatus();
    }

    /**
     * Ensure the action footer exists in the DOM even if the template is missing it.
     */
    ensureActionFooter() {
        return;
    }

    setupActionFooterToggle() {
      const footer = document.getElementById('action-footer');
      if (!footer) {
        return;
      }

      const toggle = footer.querySelector('#action-footer-toggle');
      if (toggle && toggle.dataset.bound !== 'true') {
        toggle.dataset.bound = 'true';
        toggle.addEventListener('click', () => {
          const collapsed = footer.classList.toggle('collapsed');
          toggle.textContent = collapsed ? 'Actions ▸' : 'Actions ▾';
        });
      }

      const sections = footer.querySelectorAll('.action-section');
      sections.forEach((section) => {
        const header = section.querySelector('.action-section__header');
        const body = section.querySelector('.action-section__body');
        if (!header || !body || header.dataset.bound === 'true') {
          return;
        }
        header.dataset.bound = 'true';
        header.addEventListener('click', () => {
          const collapsed = section.classList.toggle('collapsed');
          const chevron = section.querySelector('.action-section__chevron');
          if (chevron) {
            chevron.textContent = collapsed ? '▸' : '▾';
          }
        });
      });

      this.applyInitialSectionState(footer, sections);
    }

    applyInitialSectionState(footer, sections) {
      if (!footer || footer.dataset.initialStateApplied === 'true') {
        return;
      }

      const isMobile = window.matchMedia && window.matchMedia('(max-width: 900px)').matches;
      if (isMobile && sections && sections.length) {
        sections.forEach((section) => {
          section.classList.add('collapsed');
          const chevron = section.querySelector('.action-section__chevron');
          if (chevron) {
            chevron.textContent = '▸';
          }
        });
      }

      footer.dataset.initialStateApplied = 'true';
    }

    refreshActiveGameShellTab(options = {}) {
      const force = Boolean(options.force);

      if (this.activeGameShellTab === 'view') {
        this.clearMerchantPanelRetry();
        this.loadActiveRoomView(null, { force, preserveExisting: !force });
      } else if (this.activeGameShellTab === 'portraits') {
        this.clearMerchantPanelRetry();
        this.loadRoomPortraitsPanel();
      } else if (this.activeGameShellTab === 'merchant') {
        this.loadMerchantPanel(force);
      } else {
        this.clearMerchantPanelRetry();
      }
    }

    updateFullscreenViewportMetrics(container = null) {
      const target = container || document.getElementById('hexmap-container');
      if (!target) {
        return null;
      }

      const viewportHeight = Math.max(
        0,
        Math.round(
          window.visualViewport?.height
          || window.innerHeight
          || document.documentElement?.clientHeight
          || 0,
        ),
      );
      const tabs = target.querySelector('.game-shell__tabs');
      const headerHeight = tabs
        ? Math.max(0, Math.round(tabs.getBoundingClientRect().height))
        : 0;
      const bodyHeight = Math.max(0, viewportHeight - headerHeight - 16);

      target.style.setProperty('--dc-fullscreen-height', `${viewportHeight}px`);
      target.style.setProperty('--dc-fullscreen-header-height', `${headerHeight}px`);
      target.style.setProperty('--dc-fullscreen-body-height', `${bodyHeight}px`);
      target.dataset.fullscreenCompact = viewportHeight <= 820 ? 'true' : 'false';

      return {
        viewportHeight,
        headerHeight,
        bodyHeight,
      };
    }

    clearFullscreenViewportMetrics(container = null) {
      const target = container || document.getElementById('hexmap-container');
      if (!target) {
        return;
      }

      target.style.removeProperty('--dc-fullscreen-height');
      target.style.removeProperty('--dc-fullscreen-header-height');
      target.style.removeProperty('--dc-fullscreen-body-height');
      delete target.dataset.fullscreenCompact;
    }

    setupFullscreenToggle() {
      const btn = document.getElementById('fullscreen-toggle');
      if (!btn || btn.dataset.bound === 'true') {
        return;
      }

      const updateFullscreenButton = (button, isFullscreen) => {
        const label = button.querySelector('[data-fullscreen-label]');
        const icon = button.querySelector('[data-fullscreen-icon]');
        if (label) {
          label.textContent = isFullscreen ? 'Exit Fullscreen' : 'Enter Fullscreen';
        }
        if (icon) {
          icon.textContent = isFullscreen ? '⛌' : '⛶';
        }
        button.setAttribute('title', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
        button.setAttribute('aria-pressed', isFullscreen ? 'true' : 'false');
      };

      const syncFullscreenMetrics = () => {
        const container = document.getElementById('hexmap-container');
        if (!container || !container.classList.contains('fullscreen')) {
          return;
        }
        this.updateFullscreenViewportMetrics(container);
      };

      if (!window.__dcFullscreenMetricsBound) {
        window.addEventListener('resize', syncFullscreenMetrics);
        if (window.visualViewport) {
          window.visualViewport.addEventListener('resize', syncFullscreenMetrics);
          window.visualViewport.addEventListener('scroll', syncFullscreenMetrics);
        }
        window.__dcFullscreenMetricsBound = true;
      }

      btn.dataset.bound = 'true';
      btn.addEventListener('click', () => {
        const container = document.getElementById('hexmap-container');
        if (!container) {
          return;
        }

        const isFullscreen = document.fullscreenElement !== null;

        if (isFullscreen) {
          // Exit fullscreen
          document.exitFullscreen().catch(() => {});
          updateFullscreenButton(btn, false);
          container.classList.remove('fullscreen');
          this.clearFullscreenViewportMetrics(container);
        } else {
          // Enter fullscreen
          this.updateFullscreenViewportMetrics(container);
          container.requestFullscreen().catch(() => {});
          updateFullscreenButton(btn, true);
          container.classList.add('fullscreen');
        }
      });

      // Listen for fullscreen change events (e.g., user presses Esc)
      document.addEventListener('fullscreenchange', () => {
        const btn = document.getElementById('fullscreen-toggle');
        const isFullscreen = document.fullscreenElement !== null;
        if (btn) {
          updateFullscreenButton(btn, isFullscreen);
          const container = document.getElementById('hexmap-container');
          if (container) {
            container.classList.toggle('fullscreen', isFullscreen);
            if (isFullscreen) {
              this.updateFullscreenViewportMetrics(container);
            } else {
              this.clearFullscreenViewportMetrics(container);
            }
          }
        }
      });

      updateFullscreenButton(btn, document.fullscreenElement !== null);
    }

    /**
     * Cache frequently accessed DOM elements.
     */
    cacheElements() {
      this.elements = {
        hoveredHex: document.getElementById('hovered-hex'),
        hoveredObject: document.getElementById('hovered-object'),
        selectedHex: document.getElementById('selected-hex'),
        currentRound: document.getElementById('current-round'),
        initiativeList: document.getElementById('initiative-list'),
        combatControls: document.getElementById('combat-controls'),
        startCombatBtn: document.getElementById('start-combat'),
        endCombatBtn: document.getElementById('end-combat'),
        initiativeTracker: document.getElementById('initiative-tracker'),
        entityInfoPanel: document.getElementById('entity-info-panel'),
        entityName: document.getElementById('entity-name'),
        entityType: document.getElementById('entity-type'),
        entityImageWrap: document.getElementById('entity-image-wrap'),
        entityImage: document.getElementById('entity-image'),
        entitySummary: document.getElementById('entity-summary'),
        entityDescription: document.getElementById('entity-description'),
        entityKnownDetails: document.getElementById('entity-known-details'),
        entityTeam: document.getElementById('entity-team'),
        entityHp: document.getElementById('entity-hp'),
        entityAc: document.getElementById('entity-ac'),
        entityActions: document.getElementById('entity-actions'),
        entityMovement: document.getElementById('entity-movement'),
        zoomLevel: document.getElementById('zoom-level'),
        hexDetailRoom: document.getElementById('hex-detail-room'),
        hexDetailTerrain: document.getElementById('hex-detail-terrain'),
        hexDetailElevation: document.getElementById('hex-detail-elevation'),
        hexDetailLighting: document.getElementById('hex-detail-lighting'),
        hexDetailPassability: document.getElementById('hex-detail-passability'),
        hexDetailObjects: document.getElementById('hex-detail-objects'),
        hexDetailEntities: document.getElementById('hex-detail-entities'),
        hexDetailConnection: document.getElementById('hex-detail-connection'),
        selectedHexContentsSummary: document.getElementById('selected-hex-contents-summary'),
        selectedHexContentsEmpty: document.getElementById('selected-hex-contents-empty'),
        selectedHexContentsList: document.getElementById('selected-hex-contents-list'),

        // Turn clarity HUD
        turnHud: document.getElementById('turn-hud'),
        turnOwner: document.getElementById('turn-owner'),
        turnActionSummary: document.getElementById('turn-action-summary'),
        turnMoveSummary: document.getElementById('turn-move-summary'),
        turnReaction: document.getElementById('turn-reaction'),
        turnActionChips: document.getElementById('turn-action-chips'),
        actionInstruction: document.getElementById('action-instruction'),
        actionMenu: document.getElementById('action-menu'),
        actionMoveBtn: document.getElementById('action-move'),
        actionAttackBtn: document.getElementById('action-attack'),
        actionInteractBtn: document.getElementById('action-interact'),
        actionTalkBtn: document.getElementById('action-talk'),
        endTurnBtn: document.getElementById('end-turn'),
        actionRail: document.getElementById('hexmap-action-rail'),
        actionRailActorName: document.getElementById('action-rail-actor-name'),
        actionRailStatus: document.getElementById('action-rail-status'),
        actionRailAutomationToggle: document.getElementById('action-rail-automate-toggle'),
        actionRailAutomationMeta: document.getElementById('action-rail-automation-meta'),
        actionRailRealClock: document.getElementById('action-rail-real-clock'),
        actionRailRealClockMeta: document.getElementById('action-rail-real-clock-meta'),
        actionRailCampaignClock: document.getElementById('action-rail-campaign-clock'),
        actionRailCampaignClockMeta: document.getElementById('action-rail-campaign-clock-meta'),
        actionRailCategories: document.getElementById('action-rail-categories'),
        actionRailPanelTitle: document.getElementById('action-rail-panel-title'),
        actionRailPanelChip: document.getElementById('action-rail-panel-chip'),
        actionRailPanelBody: document.getElementById('action-rail-panel-body'),

        // Character sheet panel
        characterSheetEmbedWrap: document.getElementById('char-sheet-embed-wrap'),
        characterSheetEmbed: document.getElementById('char-sheet-embed'),
        characterSheetLegacy: document.getElementById('char-sheet-legacy'),
        characterPortraitWrap: document.getElementById('char-portrait-wrap'),
        characterPortrait: document.getElementById('char-portrait'),
        characterName: document.getElementById('char-name'),
        characterType: document.getElementById('char-type'),
        characterSubtitle: document.getElementById('char-subtitle'),
        characterPersonalityWrap: document.getElementById('char-personality-wrap'),
        characterPersonality: document.getElementById('char-personality'),
        characterBackstoryWrap: document.getElementById('char-backstory-wrap'),
        characterBackstory: document.getElementById('char-backstory'),
        characterFullSheetLink: document.getElementById('char-full-sheet-link'),
        characterAncestry: document.getElementById('char-ancestry'),
        characterLevel: document.getElementById('char-level'),
        characterHp: document.getElementById('char-hp'),
        characterAc: document.getElementById('char-ac'),
        characterHero: document.getElementById('char-hero'),
        characterSpeed: document.getElementById('char-speed'),
        characterPerception: document.getElementById('char-perception'),
        characterXp: document.getElementById('char-xp'),
        characterStr: document.getElementById('char-str'),
        characterStrMod: document.getElementById('char-str-mod'),
        characterDex: document.getElementById('char-dex'),
        characterDexMod: document.getElementById('char-dex-mod'),
        characterCon: document.getElementById('char-con'),
        characterConMod: document.getElementById('char-con-mod'),
        characterInt: document.getElementById('char-int'),
        characterIntMod: document.getElementById('char-int-mod'),
        characterWis: document.getElementById('char-wis'),
        characterWisMod: document.getElementById('char-wis-mod'),
        characterCha: document.getElementById('char-cha'),
        characterChaMod: document.getElementById('char-cha-mod'),
        characterFort: document.getElementById('char-fort'),
        characterRef: document.getElementById('char-ref'),
        characterWill: document.getElementById('char-will'),
        characterSkills: document.getElementById('char-skills'),
        characterConditions: document.getElementById('char-conditions'),
        characterGp: document.getElementById('char-gp'),
        characterSp: document.getElementById('char-sp'),
        characterCp: document.getElementById('char-cp'),
        characterInventory: document.getElementById('char-inventory'),
        inventoryPp: document.getElementById('inv-pp'),
        inventoryGp: document.getElementById('inv-gp'),
        inventoryEp: document.getElementById('inv-ep'),
        inventorySp: document.getElementById('inv-sp'),
        inventoryCp: document.getElementById('inv-cp'),
        inventoryBulkCurrent: document.getElementById('inv-bulk-current'),
        inventoryBulkMax: document.getElementById('inv-bulk-max'),
        inventorySlotGrid: document.getElementById('inv-slot-grid'),
        inventoryItemList: document.getElementById('inv-item-list'),
        inventoryActionStatus: document.getElementById('inv-action-status'),
        characterFeatures: document.getElementById('char-features'),
        characterSpellsSection: document.getElementById('char-spells-section'),
        characterSpellMeta: document.getElementById('char-spell-meta'),
        characterSpells: document.getElementById('char-spells'),

        // Dialog log & chat
        chatLog: document.getElementById('chat-log'),
        chatSummary: document.getElementById('chat-summary'),
        chatForm: document.getElementById('chat-form'),
        chatInput: document.getElementById('chat-input'),
        chatSend: document.getElementById('chat-send'),
        chatChannelTabs: document.getElementById('chat-channel-tabs'),
        chatChannelIndicator: document.getElementById('chat-channel-indicator'),
        chatChannelLabel: document.getElementById('chat-channel-label'),
        chatSessionTabs: document.getElementById('chat-session-tabs'),
        chatPanelTitle: document.getElementById('chat-panel-title'),
        chatTurnStatus: document.getElementById('chat-turn-status'),
        chatTurnRole: document.getElementById('chat-turn-role'),
        chatTurnName: document.getElementById('chat-turn-name'),
        chatTurnMeta: document.getElementById('chat-turn-meta'),
        chatTurnCurrentRoundLabel: document.getElementById('chat-turn-current-round-label'),
        chatTurnCurrentRoundOrder: document.getElementById('chat-turn-current-round-order'),
        chatTurnNextRoundLabel: document.getElementById('chat-turn-next-round-label'),
        chatTurnNextRoundOrder: document.getElementById('chat-turn-next-round-order'),
        chatShell: document.getElementById('hexmap-chat'),

        // Generated room view panel
        roomViewPanel: document.getElementById('room-view-panel'),
        roomViewName: document.getElementById('room-view-name'),
        roomViewMeta: document.getElementById('room-view-meta'),
        roomViewStatus: document.getElementById('room-view-status'),
        roomViewGallery: document.getElementById('room-view-gallery'),
        roomViewPlaceholder: document.getElementById('room-view-placeholder'),
        roomViewPlaceholderText: document.getElementById('room-view-placeholder-text'),
        roomViewCardTemplate: document.getElementById('room-view-card-template'),
        npcPortraitsPanel: document.getElementById('npc-portraits-panel'),
        npcPortraitsName: document.getElementById('npc-portraits-name'),
        npcPortraitsMeta: document.getElementById('npc-portraits-meta'),
        npcPortraitsStatus: document.getElementById('npc-portraits-status'),
        npcPortraitsGrid: document.getElementById('npc-portraits-grid'),
        npcPortraitsPlaceholder: document.getElementById('npc-portraits-placeholder'),
        npcPortraitsPlaceholderText: document.getElementById('npc-portraits-placeholder-text'),
        merchantPanel: document.getElementById('merchant-trade-panel'),
        merchantPanelName: document.getElementById('merchant-panel-name'),
        merchantPanelSummary: document.getElementById('merchant-panel-summary'),
        merchantPanelPortraitWrap: document.getElementById('merchant-panel-portrait-wrap'),
        merchantPanelPortrait: document.getElementById('merchant-panel-portrait'),
        merchantPanelStatus: document.getElementById('merchant-panel-status'),
        merchantPanelCurrency: document.getElementById('merchant-player-currency'),
        merchantPanelGrid: document.getElementById('merchant-panel-grid'),
        merchantPanelEmpty: document.getElementById('merchant-panel-empty'),
        merchantEntitySelect: document.getElementById('merchant-entity-select'),
        merchantItemFilter: document.getElementById('merchant-item-filter'),
        merchantBackroomSearch: document.getElementById('merchant-backroom-search'),
        merchantStockList: document.getElementById('merchant-stock-list'),
        merchantSellList: document.getElementById('merchant-sell-list'),

        // Quest journal panel
        questJournal: document.getElementById('quest-journal'),
        questList: document.getElementById('quest-list'),
        questCount: document.getElementById('quest-count'),
        questExpandAll: document.getElementById('quest-expand-all'),
        questCollapseAll: document.getElementById('quest-collapse-all'),
        questConfirmationCount: document.getElementById('quest-confirmation-count'),
        questConfirmationList: document.getElementById('quest-confirmation-list')
      };

      this.setupCharacterSheetSections();
      this.setupQuestJournalControls();
    }

    setupQuestJournalControls() {
      const expandButton = this.elements.questExpandAll;
      const collapseButton = this.elements.questCollapseAll;
      const questJournal = this.elements.questJournal;
      if (!expandButton || !collapseButton || !questJournal) {
        return;
      }

      if (questJournal.dataset.toggleBound !== 'true') {
        questJournal.dataset.toggleBound = 'true';
        questJournal.addEventListener('toggle', (event) => {
          if (event.target && event.target.matches && event.target.matches('details[data-quest-collapsible]')) {
            this.updateQuestJournalControlState();
          }
        }, true);
      }

      if (expandButton.dataset.bound !== 'true') {
        expandButton.dataset.bound = 'true';
        expandButton.addEventListener('click', () => {
          this.setQuestJournalExpansion(true);
        });
      }

      if (collapseButton.dataset.bound !== 'true') {
        collapseButton.dataset.bound = 'true';
        collapseButton.addEventListener('click', () => {
          this.setQuestJournalExpansion(false);
        });
      }

      this.updateQuestJournalControlState();
    }

    setQuestJournalExpansion(expanded) {
      const list = this.elements.questList;
      if (!list) {
        return;
      }

      list.querySelectorAll('details[data-quest-collapsible]').forEach((node) => {
        node.open = expanded;
      });
      this.updateQuestJournalControlState();
    }

    updateQuestJournalControlState() {
      const list = this.elements.questList;
      const expandButton = this.elements.questExpandAll;
      const collapseButton = this.elements.questCollapseAll;
      if (!list || !expandButton || !collapseButton) {
        return;
      }

      const nodes = Array.from(list.querySelectorAll('details[data-quest-collapsible]'));
      const hasNodes = nodes.length > 0;
      const openCount = nodes.filter((node) => node.open).length;

      expandButton.disabled = !hasNodes || openCount === nodes.length;
      collapseButton.disabled = !hasNodes || openCount === 0;
    }

    setupInventoryPanelActions() {
      if (typeof document === 'undefined' || document.body?.dataset.inventoryActionBound === 'true') {
        return;
      }

      document.body.dataset.inventoryActionBound = 'true';
      this.logInventoryActionTrace('handler-bound', {
        scope: 'document',
        panelSelector: '#sidebar-panel-inventory',
      });
      document.addEventListener('click', (event) => {
        const panel = event.target.closest('#sidebar-panel-inventory');
        if (!panel) {
          return;
        }

        const button = event.target.closest('[data-inventory-action]');
        const row = event.target.closest('.inv-item');
        this.logInventoryActionTrace('raw-click', {
          targetTag: event.target?.tagName || null,
          targetText: String(event.target?.textContent || '').trim().slice(0, 80) || null,
          hasActionButton: Boolean(button),
          action: button?.dataset?.inventoryAction || null,
          itemInstanceId: button?.dataset?.itemInstanceId || row?.dataset?.itemInstanceId || null,
          itemId: button?.dataset?.itemId || row?.dataset?.itemId || null,
          slotKey: button?.dataset?.slotKey || null,
          panelVisible: panel.offsetParent !== null,
        });
        if (button) {
          event.preventDefault();
          this.logInventoryActionTrace('capture-dispatch', {
            action: button.dataset?.inventoryAction || null,
            itemInstanceId: button.dataset?.itemInstanceId || row?.dataset?.itemInstanceId || null,
            itemId: button.dataset?.itemId || row?.dataset?.itemId || null,
            slotKey: button.dataset?.slotKey || null,
          });
          this.dispatchInventoryAction(button);
        }
      }, true);
    }

    setupMerchantPanelActions() {
      if (typeof document === 'undefined' || document.body?.dataset.merchantPanelBound === 'true') {
        return;
      }

      document.body.dataset.merchantPanelBound = 'true';
      this.logMerchantPanelTrace('handler-bound', {
        scope: 'document',
        panelSelector: '#game-panel-merchant',
      });
      document.addEventListener('change', (event) => {
        if (event.target?.id !== 'merchant-entity-select') {
          return;
        }
        this.currentMerchantRef = event.target.value || null;
        this.currentMerchantContext = null;
        this.resetMerchantCatalogSearch();
        this.logMerchantPanelTrace('merchant-selected', {
          merchantRef: this.currentMerchantRef,
        });
        this.loadMerchantPanel(true);
      });

      document.addEventListener('input', (event) => {
        if (event.target?.id !== 'merchant-item-filter') {
          return;
        }
        this.currentMerchantFilterText = String(event.target.value || '').trim();
        this.logMerchantPanelTrace('filter-changed', {
          query: this.currentMerchantFilterText || null,
        });
        this.resetMerchantCatalogSearch();
        this.renderMerchantPanel(this.currentMerchantContext);
      });

      document.addEventListener('click', (event) => {
        const panel = event.target.closest('#game-panel-merchant');
        if (!panel) {
          return;
        }
        const backroomButton = event.target.closest('[data-merchant-backroom-search]');
        if (backroomButton) {
          event.preventDefault();
          this.triggerMerchantCatalogSearch();
          return;
        }
        const button = event.target.closest('[data-merchant-action]');
        if (!button) {
          return;
        }
        event.preventDefault();
        this.logMerchantPanelTrace('trade-click', {
          action: button.dataset.merchantAction || null,
          itemId: button.dataset.itemId || null,
          itemInstanceId: button.dataset.itemInstanceId || null,
          merchantRef: this.currentMerchantRef,
        });
        this.dispatchMerchantAction(button);
      });
    }

    logMerchantPanelTrace(stage, details = {}) {
      console.log('[MerchantPanel]', {
        stage,
        timestamp: new Date().toISOString(),
        ...details,
      });
    }

    clearMerchantPanelRetry() {
      if (this.merchantPanelRetryTimer) {
        window.clearTimeout(this.merchantPanelRetryTimer);
        this.merchantPanelRetryTimer = null;
      }
      this.merchantPanelRetryAttempts = 0;
    }

    resetMerchantCatalogSearch() {
      this.currentMerchantCatalogSearch = {
        query: '',
        roomId: null,
        merchantRef: null,
        status: 'idle',
        results: [],
        error: '',
      };
    }

    async triggerMerchantCatalogSearch() {
      const context = this.currentMerchantContext;
      const merchant = context?.merchant || null;
      const roomId = this.currentMerchantRoomId || null;
      const merchantRef = this.currentMerchantRef || null;
      const filterText = String(this.currentMerchantFilterText || '').trim().toLowerCase();
      const stock = Array.isArray(context?.stock) ? context.stock : [];
      const filteredStock = filterText
        ? stock.filter((item) => this.buildMerchantItemSearchText(item).includes(filterText))
        : stock;
      const sellableInventory = Array.isArray(context?.player?.sellable_inventory) ? context.player.sellable_inventory : [];
      const filteredSellableInventory = filterText
        ? sellableInventory.filter((item) => this.buildMerchantItemSearchText(item).includes(filterText))
        : sellableInventory;

      if (!merchant || !roomId || !merchantRef || !filterText || filteredStock.length > 0 || filteredSellableInventory.length > 0 || typeof fetch !== 'function') {
        return;
      }

      this.currentMerchantCatalogSearch = {
        query: filterText,
        roomId,
        merchantRef,
        status: 'loading',
        results: [],
        error: '',
      };
      this.renderMerchantPanel(this.currentMerchantContext);
      await this.loadMerchantCatalogSearch(filterText, roomId, merchantRef);
    }

    async loadMerchantCatalogSearch(query, roomId, merchantRef) {
      const hexmap = this.stateManager?.hexmap || null;
      const campaignId = Number(hexmap?.resolveCampaignId?.() || 0);
      if (!campaignId || !roomId || !merchantRef || !query) {
        this.resetMerchantCatalogSearch();
        this.renderMerchantPanel(this.currentMerchantContext);
        return;
      }

      const requestToken = ++this.merchantCatalogSearchRequestToken;
      try {
        const params = new URLSearchParams({ query });
        const response = await fetch(`/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/merchant/${encodeURIComponent(merchantRef)}/search?${params.toString()}`, {
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
        });
        const result = await response.json().catch(() => ({}));
        if (requestToken !== this.merchantCatalogSearchRequestToken) {
          return;
        }
        if (!response.ok || !result?.success) {
          throw new Error(result?.error || 'Merchant catalog search failed.');
        }

        this.currentMerchantCatalogSearch = {
          query,
          roomId,
          merchantRef,
          status: Array.isArray(result?.items) && result.items.length > 0 ? 'loaded' : 'not_found',
          results: Array.isArray(result?.items) ? result.items : [],
          error: '',
        };
      } catch (error) {
        if (requestToken !== this.merchantCatalogSearchRequestToken) {
          return;
        }
        this.currentMerchantCatalogSearch = {
          query,
          roomId,
          merchantRef,
          status: 'error',
          results: [],
          error: error?.message || 'Merchant catalog search failed.',
        };
      }

      this.renderMerchantPanel(this.currentMerchantContext);
    }

    scheduleMerchantPanelRetry(reason = 'room-pending') {
      if (typeof window === 'undefined') {
        return;
      }
      if (this.merchantPanelRetryTimer || this.activeGameShellTab !== 'merchant') {
        return;
      }
      if (this.merchantPanelRetryAttempts >= 8) {
        this.logMerchantPanelTrace('load-retry-aborted', {
          reason,
          attempts: this.merchantPanelRetryAttempts,
        });
        return;
      }

      this.merchantPanelRetryAttempts += 1;
      const attempt = this.merchantPanelRetryAttempts;
      this.logMerchantPanelTrace('load-retry-scheduled', {
        reason,
        attempt,
      });
      this.merchantPanelRetryTimer = window.setTimeout(() => {
        this.merchantPanelRetryTimer = null;
        this.loadMerchantPanel(true);
      }, 500);
    }

    setupGameShellTabEffects() {
      if (typeof window === 'undefined') {
        return;
      }

      window.addEventListener('dungeoncrawler:game-shell-tab-changed', (event) => {
        const requestedTab = typeof event?.detail?.tabId === 'string' ? event.detail.tabId : '';
        if (!requestedTab || this.activeGameShellTab === requestedTab) {
          return;
        }

        this.activeGameShellTab = requestedTab;
        this.logMerchantPanelTrace('tab-changed-event', {
          tabId: requestedTab,
        });

        this.refreshActiveGameShellTab();
        if (requestedTab === 'map') {
          this.scheduleMapViewportResize();
        }
      });
    }

    scheduleMapViewportResize() {
      this.stateManager?.hexmap?.scheduleMapViewportResize?.();
    }

    resizeMapViewportToContainer() {
      this.stateManager?.hexmap?.resizeMapViewportToContainer?.();
    }

    resolveInitialGameShellTab() {
      const shell = document.querySelector('[data-game-shell]');
      if (!shell) {
        return 'map';
      }

      const validTabs = Array.from(shell.querySelectorAll('[data-game-tab]'))
        .map((tab) => (typeof tab.dataset.gameTab === 'string' ? tab.dataset.gameTab.trim() : ''))
        .filter((tabId) => tabId !== '');
      if (!validTabs.length) {
        return 'map';
      }

      const normalize = (tabId) => {
        const requestedTab = typeof tabId === 'string' ? tabId.trim() : '';
        if (requestedTab !== '' && validTabs.includes(requestedTab)) {
          return requestedTab;
        }

        const defaultTab = typeof shell.dataset.gameShellDefault === 'string' ? shell.dataset.gameShellDefault.trim() : '';
        if (defaultTab !== '' && validTabs.includes(defaultTab)) {
          return defaultTab;
        }

        return validTabs[0];
      };

      const storedTab = typeof window !== 'undefined' && window.localStorage
        ? window.localStorage.getItem('dc_game_shell_surface')
        : null;
      if (storedTab !== null) {
        return normalize(storedTab);
      }

      const activeTab = shell.dataset.gameShellActive
        || shell.querySelector('.game-shell__tab--active')?.dataset?.gameTab
        || shell.querySelector('[data-game-tab][aria-selected="true"]')?.dataset?.gameTab;
      return normalize(activeTab);
    }

    resolveActiveMerchantCharacterId() {
      const hexmap = this.stateManager?.hexmap || null;
      const candidates = [
        this.currentCharacterInventoryContext?.characterId,
        hexmap?.launchContext?.character_id,
        hexmap?.launchCharacter?.id,
        hexmap?.launchCharacter?.character_id,
      ];

      for (const candidate of candidates) {
        const numeric = Number(candidate || 0);
        if (Number.isFinite(numeric) && numeric > 0) {
          return numeric;
        }
      }

      return null;
    }

    entityLooksMerchant(entity) {
      if (!entity || String(entity?.entity_type || '').trim().toLowerCase() !== 'npc') {
        return false;
      }

      const metadata = entity?.state?.metadata || {};
      const descriptor = [
        metadata.display_name,
        metadata.name,
        metadata.role,
        metadata.occupation,
        metadata.description,
        metadata.content_id,
        metadata.runtime_entity_id,
        entity?.state?.content_id,
        entity?.state?.runtime_entity_id,
        entity?.entity_ref?.content_id,
        entity?.entity_instance_id,
        entity?.instance_id,
        entity?.id,
      ].map((value) => String(value || '').toLowerCase()).join(' ');

      return [
        'merchant',
        'vendor',
        'shop',
        'shopkeeper',
        'barkeep',
        'bartender',
        'keeper',
        'innkeeper',
        'tavern',
        'bar',
        'blacksmith',
        'smith',
        'armorer',
        'apothecary',
        'alchemist',
        'herbalist',
        'trader',
      ].some((keyword) => descriptor.includes(keyword))
        || Boolean(entity?.state?.merchant_enabled || entity?.state?.merchant?.enabled || entity?.state?.merchant_stock);
    }

    buildRoomMerchantEntries(roomId = null) {
      const hexmap = this.stateManager?.hexmap || null;
      const resolvedRoomId = roomId || hexmap?.resolveActiveRoomId?.() || null;
      if (!resolvedRoomId) {
        return [];
      }

      const canonicalOccupants = typeof hexmap?.getVisualOccupants === 'function'
        ? hexmap.getVisualOccupants()
        : [];
      const merchantOccupants = canonicalOccupants.filter((occupant) => {
        if (String(occupant?.room_id || '') !== resolvedRoomId) {
          return false;
        }
        if (hexmap?.isVisualOccupantVisible?.(occupant) === false) {
          return false;
        }
        return occupant?.presentation?.is_merchant === true;
      });

      if (merchantOccupants.length === 0) {
        return [];
      }

      const entries = [];
      const seen = new Set();
      merchantOccupants.forEach((occupant) => {
        const entityId = String(occupant?.occupant_id || '').trim();
        if (!entityId || seen.has(entityId)) {
          return;
        }
        seen.add(entityId);

        entries.push({
          entityId,
          name: String(occupant?.label || entityId).trim(),
          summary: String(occupant?.presentation?.role || 'Merchant').trim(),
          portraitUrl: occupant?.presentation?.portrait_url || '',
        });
      });

      entries.sort((left, right) => left.name.localeCompare(right.name));
      return entries;
    }

    buildMerchantItemSearchText(item = {}) {
      const catalogItem = item?.catalog_item && typeof item.catalog_item === 'object' ? item.catalog_item : {};
      return [
        item?.name,
        item?.item_id,
        item?.type,
        item?.subtype,
        item?.bulk,
        item?.level,
        item?.description,
        item?.source,
        item?.blocked_message,
        catalogItem?.description,
        catalogItem?.type,
        catalogItem?.subtype,
      ]
        .map((value) => String(value || '').trim().toLowerCase())
        .filter(Boolean)
        .join(' ');
    }

    buildMerchantPanelSummaryText(merchant = null, selectedMerchantEntry = null) {
      const fallbackText = 'Choose a merchant in the active room to browse stock and sell inventory.';
      const summary = String(merchant?.summary || merchant?.role || selectedMerchantEntry?.summary || '').trim();
      const merchantClass = this.resolveMerchantClassLabel(merchant, selectedMerchantEntry);
      const waresLabel = this.resolveMerchantWaresLabel(merchant);
      if (!merchantClass && !waresLabel) {
        return summary || fallbackText;
      }

      const detailParts = [];
      if (merchantClass) {
        detailParts.push(`Merchant class: ${merchantClass}`);
      }
      if (waresLabel) {
        detailParts.push(`Wares: ${waresLabel}`);
      }
      const detailText = detailParts.join(' · ');
      if (!detailText) {
        return summary || fallbackText;
      }

      if (!summary) {
        return detailText;
      }

      return summary.toLowerCase() === detailText.toLowerCase()
        ? detailText
        : `${summary} · ${detailText}`;
    }

    resolveMerchantClassLabel(merchant = null, selectedMerchantEntry = null) {
      const directLabel = String(merchant?.profile_label || '').trim();
      if (directLabel) {
        return directLabel;
      }

      const profileKey = String(merchant?.profile || '').trim();
      if (profileKey) {
        return profileKey
          .replace(/[_-]+/g, ' ')
          .replace(/\b\w/g, (char) => char.toUpperCase());
      }

      return String(merchant?.role || selectedMerchantEntry?.summary || '').trim();
    }

    resolveMerchantWaresLabel(merchant = null) {
      const directLabel = String(merchant?.wares_label || '').trim();
      if (directLabel) {
        return directLabel;
      }

      if (Array.isArray(merchant?.wares_types) && merchant.wares_types.length > 0) {
        return merchant.wares_types
          .map((value) => String(value || '').trim())
          .filter(Boolean)
          .map((value) => value.replace(/[_-]+/g, ' ').replace(/\b\w/g, (char) => char.toUpperCase()))
          .join(', ');
      }

      return '';
    }

    buildMerchantItemMetaHtml(item = {}, options = {}) {
      const {
        quantityLabel = '',
        availabilityLabel = '',
        descriptionOverride = '',
      } = options;
      const catalogItem = item?.catalog_item && typeof item.catalog_item === 'object' ? item.catalog_item : {};
      const summaryParts = [
        item?.type,
        item?.subtype,
        item?.bulk ? `Bulk ${item.bulk}` : '',
        item?.level ? `Lvl ${item.level}` : '',
        quantityLabel,
        availabilityLabel,
        item?.source ? `Source ${item.source}` : '',
      ].filter(Boolean);
      const description = String(descriptionOverride || item?.description || catalogItem?.description || '').trim();
      return [
        summaryParts.length > 0 ? `<div class="merchant-item__meta">${escapeQuestHtml(summaryParts.join(' · '))}</div>` : '',
        description ? `<div class="merchant-item__meta">${escapeQuestHtml(description)}</div>` : '',
      ].filter(Boolean).join('');
    }

    resolveMerchantCategoryLabel(item = {}) {
      const type = String(item?.type || item?.item_type || '').trim();
      const subtype = String(item?.subtype || '').trim();
      const rawLabel = subtype || type || 'miscellaneous';
      return rawLabel
        .replace(/[_-]+/g, ' ')
        .replace(/\b\w/g, (char) => char.toUpperCase());
    }

    groupMerchantItemsByCategory(items = []) {
      const groups = new Map();
      items.forEach((item) => {
        const categoryLabel = this.resolveMerchantCategoryLabel(item);
        if (!groups.has(categoryLabel)) {
          groups.set(categoryLabel, []);
        }
        groups.get(categoryLabel).push(item);
      });

      return Array.from(groups.entries())
        .sort(([left], [right]) => left.localeCompare(right))
        .map(([label, entries]) => ({ label, entries }));
    }

    renderMerchantStockItemHtml(item = {}) {
      return `<article class="merchant-item">
        <div class="merchant-item__copy">
          <div class="merchant-item__name">${escapeQuestHtml(item.name || item.item_id || 'Item')}</div>
          ${this.buildMerchantItemMetaHtml(item, {
            availabilityLabel: Number.isInteger(item.quantity_available) ? `Qty ${item.quantity_available}` : '',
          })}
        </div>
        <div class="merchant-item__actions">
          <span class="merchant-item__price">${escapeQuestHtml(item.price_label || '0 cp')}</span>
          <button type="button" class="btn btn-primary btn-sm" data-merchant-action="buy" data-item-id="${escapeTooltipAttr(item.item_id || '')}">Buy</button>
        </div>
      </article>`;
    }

    renderMerchantSellItemHtml(item = {}) {
      const disabled = item.blocked ? ' disabled aria-disabled="true"' : '';
      const buttonLabel = item.blocked ? 'Blocked' : 'Sell';
      return `<article class="merchant-item">
        <div class="merchant-item__copy">
          <div class="merchant-item__name">${escapeQuestHtml(item.name || item.item_id || 'Item')}</div>
          ${this.buildMerchantItemMetaHtml(item, {
            quantityLabel: item.quantity > 1 ? `Qty ${item.quantity}` : '',
            descriptionOverride: item.blocked ? (item.blocked_message || 'Cannot sell') : '',
          })}
        </div>
        <div class="merchant-item__actions">
          <span class="merchant-item__price">${escapeQuestHtml(item.offer_label || '0 cp')}</span>
          <button type="button" class="btn btn-secondary btn-sm" data-merchant-action="sell" data-item-instance-id="${escapeTooltipAttr(item.item_instance_id || '')}"${disabled}>${escapeQuestHtml(buttonLabel)}</button>
        </div>
      </article>`;
    }

    renderMerchantGroupedListHtml(items = [], emptyText, renderItem) {
      if (!Array.isArray(items) || items.length === 0) {
        return `<div class="merchant-trade-card__empty">${escapeQuestHtml(emptyText)}</div>`;
      }

      return this.groupMerchantItemsByCategory(items).map((group) => {
        return `<details class="merchant-category-group">
          <summary class="merchant-category-group__summary">
            <span class="merchant-category-group__label">${escapeQuestHtml(group.label)}</span>
            <span class="merchant-category-group__count">${escapeQuestHtml(String(group.entries.length))}</span>
          </summary>
          <div class="merchant-category-group__items">
            ${group.entries.map((item) => renderItem.call(this, item)).join('')}
          </div>
        </details>`;
      }).join('');
    }

    setMerchantStatus(message, tone = 'info') {
      this.currentMerchantStatus = {
        tone,
        message: message || '',
      };
      if (this.elements.merchantPanelStatus) {
        this.elements.merchantPanelStatus.textContent = message || '';
        this.elements.merchantPanelStatus.dataset.tone = tone;
      }
    }

    syncMerchantContextIntoInventoryPanel(context) {
      const player = context?.player || {};
      const characterId = Number(player.character_id || 0);
      if (!characterId || !player.inventory || !this.currentCharacterInventoryContext) {
        return;
      }

      if (Number(this.currentCharacterInventoryContext.characterId || 0) !== characterId) {
        return;
      }

      const inventory = normalizeInventoryState(player.inventory || {}, player.currency || this.currentCharacterInventoryContext.currency || {});
      this.currentCharacterInventoryContext = {
        ...this.currentCharacterInventoryContext,
        inventory,
        currency: inventory.currency || player.currency || this.currentCharacterInventoryContext.currency || {},
      };
      this.renderInventoryPanel(this.currentCharacterInventoryContext);
    }

    async dispatchMerchantAction(button) {
      const hexmap = this.stateManager?.hexmap || null;
      const campaignId = Number(hexmap?.resolveCampaignId?.() || 0);
      const roomId = hexmap?.resolveActiveRoomId?.() || null;
      const merchantRef = this.currentMerchantRef;
      if (!campaignId || !roomId || !merchantRef) {
        this.setMerchantStatus('Merchant context is not ready yet.', 'error');
        return;
      }

      const action = button.dataset.merchantAction || '';
      const payload = {
        action,
        character_id: this.resolveActiveMerchantCharacterId(),
        quantity: Number(button.dataset.quantity || 1) || 1,
      };
      if (button.dataset.itemId) {
        payload.item_id = button.dataset.itemId;
      }
      if (button.dataset.itemInstanceId) {
        payload.item_instance_id = button.dataset.itemInstanceId;
      }

      this.logMerchantPanelTrace('trade-submit', {
        action,
        campaignId,
        roomId,
        merchantRef,
        payload,
      });
      this.setMerchantStatus('Submitting trade...', 'pending');

      try {
        const response = await fetch(`/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/merchant/${encodeURIComponent(merchantRef)}/transaction`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
          body: JSON.stringify(payload),
        });
        const result = await response.json().catch(() => ({}));
        if (!result || typeof result !== 'object') {
          throw new Error('Merchant trade failed.');
        }

        this.logMerchantPanelTrace('trade-response', {
          action,
          merchantRef,
          ok: response.ok,
          success: Boolean(result.success),
          status: result.status || null,
          message: result.message || result.error || null,
        });
        this.currentMerchantContext = result.context || this.currentMerchantContext;
        this.renderMerchantPanel(this.currentMerchantContext);
        this.syncMerchantContextIntoInventoryPanel(this.currentMerchantContext);
        if (!response.ok || !result.success) {
          this.setMerchantStatus(result.error || result.message || 'Merchant trade failed.', 'error');
          return;
        }
        this.setMerchantStatus(result.message || 'Trade complete.', 'success');
      } catch (error) {
        this.logMerchantPanelTrace('trade-error', {
          action,
          merchantRef,
          error: error?.message || String(error),
        });
        this.setMerchantStatus(error?.message || 'Merchant trade failed.', 'error');
      }
    }

    async loadMerchantPanel(force = false) {
      const hexmap = this.stateManager?.hexmap || null;
      const campaignId = Number(hexmap?.resolveCampaignId?.() || 0);
      const roomId = hexmap?.resolveActiveRoomId?.() || null;
      const merchantEntries = this.buildRoomMerchantEntries(roomId);
      const previousRoomId = this.currentMerchantRoomId;

      if (previousRoomId && roomId && previousRoomId !== roomId) {
        this.currentMerchantContext = null;
        this.resetMerchantCatalogSearch();
      }

      this.currentMerchantRoomId = roomId;
      this.currentMerchantCandidates = merchantEntries;
      if (roomId) {
        this.clearMerchantPanelRetry();
      }
      this.logMerchantPanelTrace('load-start', {
        force,
        campaignId,
        roomId,
        previousRoomId,
        currentMerchantRef: this.currentMerchantRef,
        candidateRefs: merchantEntries.map((entry) => entry.entityId),
        candidateNames: merchantEntries.map((entry) => entry.name),
      });
      this.renderMerchantPanel(this.currentMerchantContext);

      if (!campaignId || !roomId || merchantEntries.length === 0 || typeof fetch !== 'function') {
        this.currentMerchantContext = null;
        this.resetMerchantCatalogSearch();
        this.renderMerchantPanel(null);
        this.logMerchantPanelTrace('load-skipped', {
          force,
          campaignId,
          roomId,
          merchantCount: merchantEntries.length,
          hasFetch: typeof fetch === 'function',
        });
        if (campaignId && !roomId) {
          this.setMerchantStatus('Loading room merchant context...', 'pending');
          this.scheduleMerchantPanelRetry('room-pending');
          return;
        }
        this.setMerchantStatus(merchantEntries.length === 0 ? 'No merchant is present in this room.' : 'Merchant context is unavailable.', 'info');
        return;
      }

      const currentChoiceValid = merchantEntries.some((entry) => entry.entityId === this.currentMerchantRef);
      if (!currentChoiceValid) {
        this.currentMerchantRef = merchantEntries[0]?.entityId || null;
      }
      if (!this.currentMerchantRef) {
        this.currentMerchantContext = null;
        this.resetMerchantCatalogSearch();
        this.renderMerchantPanel(null);
        return;
      }

      if (!force && this.currentMerchantContext?.merchant?.merchant_ref === this.currentMerchantRef && previousRoomId === roomId) {
        this.renderMerchantPanel(this.currentMerchantContext);
        return;
      }

      const params = new URLSearchParams();
      const characterId = this.resolveActiveMerchantCharacterId();
      if (characterId) {
        params.set('character_id', String(characterId));
      }

      const requestToken = ++this.merchantPanelRequestToken;
      this.logMerchantPanelTrace('load-request', {
        requestToken,
        force,
        campaignId,
        roomId,
        merchantRef: this.currentMerchantRef,
        characterId,
        url: `/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/merchant/${encodeURIComponent(this.currentMerchantRef)}${params.toString() ? `?${params.toString()}` : ''}`,
      });
      this.setMerchantStatus('Loading merchant stock...', 'pending');
      try {
        const response = await fetch(`/api/campaign/${encodeURIComponent(campaignId)}/room/${encodeURIComponent(roomId)}/merchant/${encodeURIComponent(this.currentMerchantRef)}${params.toString() ? `?${params.toString()}` : ''}`, {
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
        });
        const result = await response.json().catch(() => ({}));
        if (requestToken !== this.merchantPanelRequestToken) {
          return;
        }
        if (!response.ok || !result?.success || !result?.context) {
          throw new Error(result?.error || result?.message || 'Merchant context failed to load.');
        }

        this.logMerchantPanelTrace('load-success', {
          requestToken,
          merchantRef: this.currentMerchantRef,
          merchantName: result?.context?.merchant?.name || null,
          stockCount: Array.isArray(result?.context?.stock) ? result.context.stock.length : 0,
          sellableCount: Array.isArray(result?.context?.player?.sellable_inventory) ? result.context.player.sellable_inventory.length : 0,
        });
        this.currentMerchantContext = result.context;
        this.renderMerchantPanel(this.currentMerchantContext);
        this.setMerchantStatus('Ready to trade.', 'info');
      } catch (error) {
        if (requestToken !== this.merchantPanelRequestToken) {
          return;
        }
        this.logMerchantPanelTrace('load-error', {
          requestToken,
          merchantRef: this.currentMerchantRef,
          error: error?.message || String(error),
        });
        this.currentMerchantContext = null;
        this.resetMerchantCatalogSearch();
        this.renderMerchantPanel(null);
        this.setMerchantStatus(error?.message || 'Merchant context failed to load.', 'error');
      }
    }

    renderMerchantPanel(context = null) {
      const merchantEntries = Array.isArray(this.currentMerchantCandidates) ? this.currentMerchantCandidates : [];
      const merchant = context?.merchant || null;
      const selectedMerchantEntry = merchantEntries.find((entry) => entry.entityId === this.currentMerchantRef) || merchantEntries[0] || null;
      const player = context?.player || {};
      const stock = Array.isArray(context?.stock) ? context.stock : [];
      const sellableInventory = Array.isArray(player?.sellable_inventory) ? player.sellable_inventory : [];
      const filterText = String(this.currentMerchantFilterText || '').trim().toLowerCase();
      const filteredStock = filterText
        ? stock.filter((item) => this.buildMerchantItemSearchText(item).includes(filterText))
        : stock;
      const filteredSellableInventory = filterText
        ? sellableInventory.filter((item) => this.buildMerchantItemSearchText(item).includes(filterText))
        : sellableInventory;
      const searchState = this.currentMerchantCatalogSearch || {};
      const hasContext = Boolean(context && merchant);
      const fallbackSearchApplies = filterText
        && filteredStock.length === 0
        && filteredSellableInventory.length === 0
        && searchState.query === filterText
        && searchState.roomId === this.currentMerchantRoomId
        && searchState.merchantRef === this.currentMerchantRef;
      const showBackroomButton = hasContext && filterText && filteredStock.length === 0 && filteredSellableInventory.length === 0 && searchState.status !== 'loaded';
      const fallbackStock = fallbackSearchApplies && searchState.status === 'loaded' && Array.isArray(searchState.results)
        ? searchState.results
        : filteredStock;
      let stockEmptyText = filterText ? 'No stock items match the current search.' : 'No stock is listed for this merchant.';
      if (fallbackSearchApplies && searchState.status === 'loading') {
        stockEmptyText = 'No stock items match the current search. Searching the backroom...';
      } else if (fallbackSearchApplies && searchState.status === 'not_found') {
        stockEmptyText = 'No stock items match the current search, and the backroom search came up empty.';
      } else if (fallbackSearchApplies && searchState.status === 'error') {
        stockEmptyText = `No stock items match the current search. ${searchState.error || 'Backroom search failed.'}`;
      }
      this.logMerchantPanelTrace('render', {
        merchantRef: this.currentMerchantRef,
        merchantName: merchant?.name || null,
        merchantCount: merchantEntries.length,
        stockCount: fallbackStock.length,
        sellableCount: filteredSellableInventory.length,
        filterText: filterText || null,
        hasContext: Boolean(context && merchant),
      });

      if (this.elements.merchantEntitySelect) {
        const options = merchantEntries.length > 0
          ? merchantEntries.map((entry) => `<option value="${escapeTooltipAttr(entry.entityId)}"${entry.entityId === this.currentMerchantRef ? ' selected' : ''}>${escapeQuestHtml(entry.name)}</option>`)
          : ['<option value="">No merchant available</option>'];
        this.elements.merchantEntitySelect.innerHTML = options.join('');
        this.elements.merchantEntitySelect.disabled = merchantEntries.length === 0;
      }

      if (this.elements.merchantPanelName) {
        this.elements.merchantPanelName.textContent = merchant?.name || selectedMerchantEntry?.name || 'No merchant selected';
      }
      if (this.elements.merchantPanelSummary) {
        this.elements.merchantPanelSummary.textContent = this.buildMerchantPanelSummaryText(merchant, selectedMerchantEntry);
      }
      if (this.elements.merchantPanelPortraitWrap && this.elements.merchantPanelPortrait) {
        const merchantPortraitUrl = String(merchant?.portrait_url || merchant?.portrait || selectedMerchantEntry?.portraitUrl || '').trim();
        if (merchantPortraitUrl) {
          const merchantName = merchant?.name || selectedMerchantEntry?.name || 'Merchant';
          this.elements.merchantPanelPortrait.src = merchantPortraitUrl;
          this.elements.merchantPanelPortrait.alt = `${merchantName} portrait`;
          this.elements.merchantPanelPortraitWrap.hidden = false;
        } else {
          this.elements.merchantPanelPortrait.removeAttribute('src');
          this.elements.merchantPanelPortrait.alt = '';
          this.elements.merchantPanelPortraitWrap.hidden = true;
        }
      }
      if (this.elements.merchantPanelCurrency) {
        this.elements.merchantPanelCurrency.textContent = `Party coin: ${player?.currency_label || '0 cp'}`;
      }
      if (this.elements.merchantItemFilter) {
        this.elements.merchantItemFilter.value = this.currentMerchantFilterText || '';
        this.elements.merchantItemFilter.disabled = !hasContext;
      }
      if (this.elements.merchantBackroomSearch) {
        this.elements.merchantBackroomSearch.hidden = !showBackroomButton;
        this.elements.merchantBackroomSearch.disabled = searchState.status === 'loading';
        this.elements.merchantBackroomSearch.textContent = searchState.status === 'loading'
          ? 'Searching the backroom...'
          : 'Search the backroom';
      }
      if (this.elements.merchantPanelGrid) {
        this.elements.merchantPanelGrid.hidden = !hasContext;
      }
      if (this.elements.merchantPanelEmpty) {
        this.elements.merchantPanelEmpty.hidden = hasContext;
        if (!hasContext) {
          this.elements.merchantPanelEmpty.textContent = merchantEntries.length > 0
            ? 'Select a merchant to load trade details.'
            : 'No merchant context is active for this room yet.';
        }
      }

      if (this.elements.merchantStockList) {
        this.elements.merchantStockList.innerHTML = this.renderMerchantGroupedListHtml(
          fallbackStock,
          stockEmptyText,
          this.renderMerchantStockItemHtml
        );
      }

      if (this.elements.merchantSellList) {
        this.elements.merchantSellList.innerHTML = this.renderMerchantGroupedListHtml(
          filteredSellableInventory,
          filterText ? 'No sellable items match the current search.' : 'No sellable inventory is available for the active character.',
          this.renderMerchantSellItemHtml
        );
      }
    }

    dispatchInventoryAction(button) {
      this.handleInventoryAction(button).catch((error) => {
        console.error('Inventory action failed', error);
        this.setInventoryActionStatus(error?.message || 'Inventory action failed.', 'error', { persist: true });
      });
    }

    resolveInventoryActionContext(button) {
      const context = this.currentCharacterInventoryContext;
      const action = String(button?.dataset?.inventoryAction || '').trim();
      const row = button?.closest?.('.inv-item') || null;
      const slotSelect = row?.querySelector?.('[data-slot-select]') || null;
      const slotKey = String(button?.dataset?.slotKey || '').trim();
      const slotLabel = String(button?.dataset?.slotLabel || '').trim();
      const slotIndexRaw = button?.dataset?.slotIndex;
      const slotIndex = slotIndexRaw !== undefined && slotIndexRaw !== '' && Number.isFinite(Number(slotIndexRaw))
        ? Number(slotIndexRaw)
        : null;
      const itemName = String(
        button?.dataset?.itemName
        || row?.querySelector('.inv-item__name')?.textContent
        || row?.dataset?.itemName
        || 'Item'
      ).trim();
      const itemId = String(button?.dataset?.itemId || row?.dataset?.itemId || '').trim();
      let itemInstanceId = String(button?.dataset?.itemInstanceId || row?.dataset?.itemInstanceId || '').trim();

      if (!itemInstanceId && context?.inventory) {
        const inventory = normalizeInventoryState(context.inventory || {}, context.currency || {});
        const candidates = [];
        const pushCandidate = (item, location, candidateSlotKey = null, candidateSlotIndex = null) => {
          if (!item || typeof item !== 'object') {
            return;
          }
          candidates.push({
            itemInstanceId: String(item.item_instance_id || '').trim(),
            itemId: String(item.item_id || item.id || '').trim(),
            itemName: String(item.name || '').trim(),
            location,
            slotKey: candidateSlotKey,
            slotIndex: Number.isInteger(candidateSlotIndex) ? candidateSlotIndex : null,
          });
        };

        const worn = inventory.worn && typeof inventory.worn === 'object' ? inventory.worn : {};
        const slotState = inventory.slotState && typeof inventory.slotState === 'object' ? inventory.slotState : {};
        (Array.isArray(worn.weapons) ? worn.weapons : []).forEach((item) => pushCandidate(item, 'worn'));
        (Array.isArray(worn.accessories) ? worn.accessories : []).forEach((item) => pushCandidate(item, 'worn'));
        if (worn.armor) {
          pushCandidate(worn.armor, 'worn', 'armor', null);
        }
        if (worn.shield) {
          pushCandidate(worn.shield, 'worn', 'shield', null);
        }
        (Array.isArray(inventory.carried) ? inventory.carried : []).forEach((item) => pushCandidate(item, 'carried'));
        (Array.isArray(inventory.equipped) ? inventory.equipped : []).forEach((item) => pushCandidate(item, 'equipped'));
        (Array.isArray(inventory.stashed) ? inventory.stashed : []).forEach((item) => pushCandidate(item, 'stashed'));

        Object.entries(slotState).forEach(([candidateSlotKey, slotValue]) => {
          if (Array.isArray(slotValue)) {
            slotValue.forEach((entry, index) => {
              pushCandidate(entry, 'worn', candidateSlotKey, index);
            });
            return;
          }
          pushCandidate(slotValue, 'worn', candidateSlotKey, null);
        });

        const desiredLocation = action === 'unequip' ? 'worn' : '';
        const exactMatch = candidates.find((candidate) => (
          candidate.itemInstanceId !== ''
          && (!desiredLocation || candidate.location === desiredLocation)
          && (!itemId || candidate.itemId === itemId)
          && (!itemName || candidate.itemName === itemName)
          && (!slotKey || candidate.slotKey === slotKey)
          && (slotIndex === null || candidate.slotIndex === slotIndex)
        ));
        const fallbackMatch = candidates.find((candidate) => (
          candidate.itemInstanceId !== ''
          && (!desiredLocation || candidate.location === desiredLocation)
          && (!itemId || candidate.itemId === itemId)
        ));
        itemInstanceId = exactMatch?.itemInstanceId || fallbackMatch?.itemInstanceId || '';
      }

      return {
        action,
        row,
        slotSelect,
        itemName,
        itemId,
        itemInstanceId,
        slotKey: slotKey || null,
        slotLabel: slotLabel || null,
        slotIndex,
      };
    }

    resolveInventoryAssignSelection(actionContext) {
      const { slotKey, slotIndex, slotLabel, slotSelect } = actionContext;
      let selectedSlotKey = slotKey;
      let selectedSlotIndex = slotIndex;

      if (!selectedSlotKey) {
        const selectedValue = String(
          slotSelect?.value
          || slotSelect?.selectedOptions?.[0]?.value
          || slotSelect?.options?.[0]?.value
          || ''
        );
        const [resolvedSlotKey, resolvedSlotIndex] = selectedValue.split('::');
        selectedSlotKey = resolvedSlotKey;
        selectedSlotIndex = resolvedSlotIndex !== undefined && resolvedSlotIndex !== '' ? Number(resolvedSlotIndex) : null;
      }

      if (!selectedSlotKey) {
        throw new Error('Choose a slot first.');
      }

      const selectedSlotLabel = String(
        slotLabel
        || slotSelect?.selectedOptions?.[0]?.textContent
        || slotSelect?.options?.[slotSelect?.selectedIndex ?? 0]?.textContent
        || selectedSlotKey
      ).trim();

      return {
        selectedSlotKey,
        selectedSlotIndex,
        selectedSlotLabel,
      };
    }

    setInventoryActionStatus(message = '', tone = 'info', options = {}) {
      const status = this.elements.inventoryActionStatus;
      if (!status) {
        return;
      }

      if (this.inventoryActionStatusTimer) {
        window.clearTimeout(this.inventoryActionStatusTimer);
        this.inventoryActionStatusTimer = null;
      }

      const nextMessage = String(message || '').trim();
      status.hidden = nextMessage === '';
      status.textContent = nextMessage;
      status.classList.toggle('inventory-panel__status--pending', tone === 'pending' && nextMessage !== '');
      status.classList.toggle('inventory-panel__status--success', tone === 'success' && nextMessage !== '');
      status.classList.toggle('inventory-panel__status--error', tone === 'error' && nextMessage !== '');

      if (nextMessage !== '' && !options.persist && tone !== 'pending') {
        this.inventoryActionStatusTimer = window.setTimeout(() => {
          this.setInventoryActionStatus('', 'info', { persist: true });
        }, 2400);
      }
    }

    logInventoryActionTrace(stage, details = {}, level = 'info') {
      const payload = {
        stage: String(stage || '').trim() || 'unknown',
        timestamp: new Date().toISOString(),
        ...(details && typeof details === 'object' ? details : {}),
      };

      const globalScope = typeof globalThis !== 'undefined'
        ? globalThis
        : (typeof window !== 'undefined' ? window : null);
      if (globalScope) {
        if (!Array.isArray(globalScope.dcInventoryActionLog)) {
          globalScope.dcInventoryActionLog = [];
        }
        globalScope.dcInventoryActionLog.push(payload);
      }

      const consoleMethod = level === 'error'
        ? 'error'
        : (level === 'warn' ? 'warn' : 'info');
      if (typeof console !== 'undefined' && typeof console[consoleMethod] === 'function') {
        console[consoleMethod]('[InventoryAction]', payload);
      }

      return payload;
    }

    async handleInventoryAction(button) {
      const context = this.currentCharacterInventoryContext;
      if (!context?.characterId) {
        throw new Error('No character is selected.');
      }

      const actionContext = this.resolveInventoryActionContext(button);
      const {
        row,
        itemInstanceId,
        action,
        itemName,
        slotSelect,
        slotKey,
        slotLabel,
        slotIndex,
      } = actionContext;
      if (!itemInstanceId || !action) {
        throw new Error('Missing inventory item context.');
      }

      const payload = {
        location: action === 'unequip' ? 'carried' : 'worn',
      };
      let selectedSlotLabel = '';
      if (context.campaignId) {
        payload.campaignId = context.campaignId;
      }
      if (action === 'assign') {
        const resolvedAssignTarget = this.resolveInventoryAssignSelection(actionContext);
        selectedSlotLabel = resolvedAssignTarget.selectedSlotLabel;
        payload.equippedSlotKey = resolvedAssignTarget.selectedSlotKey;
        if (resolvedAssignTarget.selectedSlotIndex !== undefined && resolvedAssignTarget.selectedSlotIndex !== null && resolvedAssignTarget.selectedSlotIndex !== '') {
          payload.equippedSlotIndex = Number(resolvedAssignTarget.selectedSlotIndex);
        }
      }

      this.logInventoryActionTrace('click', {
        action,
        characterId: context.characterId,
        campaignId: context.campaignId || null,
        itemInstanceId,
        itemId: actionContext.itemId || null,
        itemName,
        slotKey: action === 'assign' ? (payload.equippedSlotKey || null) : slotKey,
        slotIndex: action === 'assign'
          ? (Number.isInteger(payload.equippedSlotIndex) ? payload.equippedSlotIndex : null)
          : slotIndex,
        source: row ? 'inventory-list' : 'inventory-slot',
      });

      this.currentCharacterInventoryContext = {
        ...context,
        inventoryActionFeedback: {
          tone: 'pending',
          action,
          itemInstanceId,
          slotKey: action === 'assign' ? (payload.equippedSlotKey || null) : slotKey,
          slotIndex: action === 'assign'
            ? (Number.isInteger(payload.equippedSlotIndex) ? payload.equippedSlotIndex : null)
            : slotIndex,
          message: action === 'assign'
            ? `${itemName} -> ${selectedSlotLabel || 'selected slot'}`
            : `${itemName} -> carried inventory`,
        },
      };
      this.renderInventoryPanel(this.currentCharacterInventoryContext);

      try {
        this.logInventoryActionTrace('request', {
          action,
          characterId: context.characterId,
          campaignId: context.campaignId || null,
          itemInstanceId,
          itemId: actionContext.itemId || null,
          itemName,
          payload: { ...payload },
        });
        const response = await fetch(`/api/inventory/character/${encodeURIComponent(context.characterId)}/item/${encodeURIComponent(itemInstanceId)}/location`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
          body: JSON.stringify(payload),
        });
        const result = await response.json().catch(() => ({}));

        if (!response.ok || !result?.success) {
          throw new Error(result?.error || result?.message || 'Inventory update failed.');
        }

        const nextInventory = normalizeInventoryState(result.inventory || {}, context.currency || {});
        this.logInventoryActionTrace('success', {
          action,
          characterId: context.characterId,
          campaignId: context.campaignId || null,
          itemInstanceId,
          itemId: actionContext.itemId || null,
          itemName,
          responseMessage: result?.message || null,
          location: payload.location,
          slotKey: action === 'assign' ? (payload.equippedSlotKey || null) : slotKey,
          slotIndex: action === 'assign' && Number.isInteger(payload.equippedSlotIndex) ? payload.equippedSlotIndex : slotIndex,
        });
        this.currentCharacterInventoryContext = {
          ...this.currentCharacterInventoryContext,
          inventory: nextInventory,
          currency: nextInventory.currency || context.currency || {},
          inventoryActionFeedback: {
            tone: 'success',
            action,
            itemInstanceId,
            slotKey: action === 'assign' ? (payload.equippedSlotKey || null) : slotKey,
            slotIndex: action === 'assign' && Number.isInteger(payload.equippedSlotIndex) ? payload.equippedSlotIndex : slotIndex,
            message: action === 'assign'
              ? `${itemName} assigned to ${selectedSlotLabel || 'selected slot'}.`
              : `${itemName} moved back to carried inventory.`,
          },
        };
        this.renderInventoryPanel(this.currentCharacterInventoryContext);
      } catch (error) {
        this.logInventoryActionTrace('failure', {
          action,
          characterId: context.characterId,
          campaignId: context.campaignId || null,
          itemInstanceId,
          itemId: actionContext.itemId || null,
          itemName,
          location: payload.location,
          slotKey: action === 'assign' ? (payload.equippedSlotKey || null) : slotKey,
          slotIndex: action === 'assign'
            ? (Number.isInteger(payload.equippedSlotIndex) ? payload.equippedSlotIndex : null)
            : slotIndex,
          error: error?.message || 'Inventory update failed.',
        }, 'error');
        this.currentCharacterInventoryContext = {
          ...context,
          inventoryActionFeedback: {
            tone: 'error',
            action,
            itemInstanceId,
            slotKey: action === 'assign' ? (payload.equippedSlotKey || null) : slotKey,
            slotIndex: action === 'assign'
              ? (Number.isInteger(payload.equippedSlotIndex) ? payload.equippedSlotIndex : null)
              : slotIndex,
            message: error?.message || 'Inventory update failed.',
          },
        };
        this.renderInventoryPanel(this.currentCharacterInventoryContext);
        throw error;
      }
    }

    async refreshCharacterInventoryFromApi(context) {
      if (!context?.characterId || typeof fetch !== 'function') {
        return;
      }

      const params = new URLSearchParams();
      if (context.campaignId) {
        params.set('campaign_id', String(context.campaignId));
      }
      const requestUrl = `/api/inventory/character/${encodeURIComponent(context.characterId)}${params.toString() ? `?${params.toString()}` : ''}`;

      try {
        const response = await fetch(requestUrl, {
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'same-origin',
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok || !result?.success || !result?.inventory) {
          throw new Error(result?.error || result?.message || 'Inventory refresh failed.');
        }

        const currentContext = this.currentCharacterInventoryContext;
        if (!currentContext || String(currentContext.characterId || '') !== String(context.characterId || '') || Number(currentContext.campaignId || 0) !== Number(context.campaignId || 0)) {
          return;
        }

        const nextInventory = normalizeInventoryState(result.inventory || {}, currentContext.currency || context.currency || {});
        this.currentCharacterInventoryContext = {
          ...currentContext,
          inventory: nextInventory,
          currency: nextInventory.currency || currentContext.currency || context.currency || {},
        };
        this.renderInventoryPanel(this.currentCharacterInventoryContext);
        if (this.activeGameShellTab === 'merchant') {
          this.loadMerchantPanel(true);
        }
      } catch (error) {
        console.error('Character inventory refresh failed', error);
      }
    }

    renderInventoryPanel(context) {
      const inventory = normalizeInventoryState(context?.inventory || {}, context?.currency || {});
      const items = collectInventoryItems(inventory, context?.equipment || []);
      const summaryHtml = formatInventoryItemList(items);
      const feedback = context?.inventoryActionFeedback || null;
      const panelHtml = renderInventoryPanelList(items, inventory, feedback);
      const currency = inventory.currency || context?.currency || {};
      const abilities = context?.abilities || {};
      const totalBulk = inventory.totalBulk ?? estimateInventoryBulk(items);
      const bulkMax = Math.max(5, Number(this.elements.inventoryBulkMax?.textContent || 0), Number(abilities.strength || abilities.str || 0));

      if (this.elements.characterInventory) {
        this.elements.characterInventory.innerHTML = summaryHtml || '<li class="inventory-empty">No items</li>';
      }
      if (this.elements.inventoryPp) this.elements.inventoryPp.textContent = currency.pp || 0;
      if (this.elements.inventoryGp) this.elements.inventoryGp.textContent = currency.gp || 0;
      if (this.elements.inventoryEp) this.elements.inventoryEp.textContent = currency.ep || 0;
      if (this.elements.inventorySp) this.elements.inventorySp.textContent = currency.sp || 0;
      if (this.elements.inventoryCp) this.elements.inventoryCp.textContent = currency.cp || 0;
      if (this.elements.inventoryBulkCurrent) this.elements.inventoryBulkCurrent.textContent = formatBulkValue(totalBulk);
      if (this.elements.inventoryBulkMax) this.elements.inventoryBulkMax.textContent = formatBulkValue(bulkMax);
      if (this.elements.inventorySlotGrid) {
        this.elements.inventorySlotGrid.innerHTML = renderInventorySlotGrid(inventory, feedback);
      }
      if (this.elements.inventoryItemList) {
        this.elements.inventoryItemList.innerHTML = panelHtml;
      }
      this.setInventoryActionStatus(feedback?.message || '', feedback?.tone || 'info', { persist: true });
      this.logInventoryActionTrace('panel-render', {
        characterId: context?.characterId || null,
        campaignId: context?.campaignId || null,
        itemCount: items.length,
        carriedCount: Array.isArray(inventory.carried) ? inventory.carried.length : 0,
        wornCount: collectWornInventoryItems(inventory.worn).length,
        assignButtonCount: this.elements.inventoryItemList?.querySelectorAll?.('[data-inventory-action="assign"]')?.length || 0,
        unequipButtonCount: (this.elements.inventoryItemList?.querySelectorAll?.('[data-inventory-action="unequip"]')?.length || 0)
          + (this.elements.inventorySlotGrid?.querySelectorAll?.('[data-inventory-action="unequip"]')?.length || 0),
      });

      if (typeof window !== 'undefined') {
        window.dcInventoryPanelManaged = true;
        window.dcRefreshInventoryPanel = () => {
          if (!this.currentCharacterInventoryContext) {
            return false;
          }
          this.renderInventoryPanel(this.currentCharacterInventoryContext);
          return true;
        };
        if (typeof window.dcAttachTooltips === 'function' && this.elements.inventoryItemList) {
          window.dcAttachTooltips(this.elements.inventoryItemList);
        }
        if (typeof window.dcApplyInventoryFilter === 'function') {
          window.dcApplyInventoryFilter();
        }
      }
    }

    setupActionRail() {
      const categories = this.elements.actionRailCategories;
      const panelBody = this.elements.actionRailPanelBody;
      const automationToggle = this.elements.actionRailAutomationToggle;
      this.updateActionRailClocks();
      if (!this.actionRailRealClockTimer) {
        this.actionRailRealClockTimer = window.setInterval(() => {
          this.updateActionRailClocks();
        }, 1000);
      }
      if (!categories || categories.dataset.bound === 'true') {
        this.refreshActionRail();
        return;
      }

      if (automationToggle && automationToggle.dataset.bound !== 'true') {
        automationToggle.dataset.bound = 'true';
        automationToggle.addEventListener('click', () => {
          this.handleActionRailAutomationToggle();
        });
      }

      categories.dataset.bound = 'true';
      categories.addEventListener('click', (event) => {
        const button = event.target instanceof HTMLElement
          ? event.target.closest('[data-action-rail-category], [data-action-rail-direct]')
          : null;
        if (!(button instanceof HTMLButtonElement) || button.disabled) {
          return;
        }

        const directAction = button.dataset.actionRailDirect || '';
        const category = button.dataset.actionRailCategory || '';
        if (directAction) {
          this.activeActionRailCategory = null;
          this.handleActionRailDirectAction(directAction, button);
          this.refreshActionRail();
          return;
        }

        if (category) {
          this.activeActionRailCategory = this.activeActionRailCategory === category ? null : category;
          this.refreshActionRail();
        }
      });

      if (panelBody) {
        panelBody.addEventListener('click', (event) => {
          const toggle = event.target instanceof HTMLElement
            ? event.target.closest('[data-action-rail-toggle-descriptions]')
            : null;
          if (toggle instanceof HTMLButtonElement) {
            this.actionRailDescriptionsCollapsed = !this.actionRailDescriptionsCollapsed;
            this.syncActionRailPanelState();
            return;
          }
          const button = event.target instanceof HTMLElement
            ? event.target.closest('[data-action-rail-execute]')
            : null;
          if (!(button instanceof HTMLButtonElement) || button.disabled) {
            return;
          }
          this.handleActionRailPanelAction(button);
        });
        panelBody.addEventListener('input', (event) => {
          const input = event.target instanceof HTMLElement
            ? event.target.closest('[data-action-rail-filter]')
            : null;
          if (!(input instanceof HTMLInputElement)) {
            return;
          }
          const category = input.dataset.actionRailFilterCategory || this.activeActionRailCategory || '';
          this.actionRailFilters[category] = input.value || '';
          this.syncActionRailPanelState();
        });
      }

      this.refreshActionRail();
    }

    refreshActionRail() {
      const categories = this.elements.actionRailCategories;
      const panelTitle = this.elements.actionRailPanelTitle;
      const panelChip = this.elements.actionRailPanelChip;
      const panelBody = this.elements.actionRailPanelBody;
      const actorName = this.elements.actionRailActorName;
      const status = this.elements.actionRailStatus;
      const automationToggle = this.elements.actionRailAutomationToggle;
      const automationMeta = this.elements.actionRailAutomationMeta;
      const hexmap = this.stateManager?.hexmap || null;

      if (!categories || !panelBody || !actorName || !status) {
        return;
      }

      const context = this.getActionRailContext();
      const maybeWakeAutomation = () => {
        if (context.automationState?.active) {
          hexmap?.queuePlayerAutomationStep?.('action-rail-refresh');
        }
      };
      actorName.textContent = context.actorLabel;
      status.textContent = context.statusLabel;
      if (automationToggle) {
        const automationActive = Boolean(context.automationState?.active);
        const automationBusy = Boolean(context.automationState?.inflight || this.actionRailAutomationTogglePending);
        const canToggle = automationActive || context.canAutomate;
        const toggleDisabled = !canToggle || (!automationActive && automationBusy);
        automationToggle.disabled = toggleDisabled;
        automationToggle.setAttribute('aria-disabled', toggleDisabled ? 'true' : 'false');
        automationToggle.setAttribute('aria-pressed', automationActive ? 'true' : 'false');
        automationToggle.textContent = automationActive ? 'Stop automation' : (automationBusy ? 'Thinking…' : 'Suggest next move');
        automationToggle.classList.toggle('action-rail__automation-toggle--active', automationActive);
      }
      if (automationMeta) {
        automationMeta.textContent = context.automationState?.statusLabel
          || 'Draft and send the next in-character room chat line.';
      }
      this.updateActionRailClocks(context);

      categories.querySelectorAll('[data-action-rail-category], [data-action-rail-direct]').forEach((button) => {
        const nextButton = /** @type {HTMLButtonElement} */ (button);
        const category = nextButton.dataset.actionRailCategory || '';
        const directAction = nextButton.dataset.actionRailDirect || '';
        const disabled = this.isActionRailButtonDisabled(category || directAction, context);
        nextButton.disabled = disabled;
        nextButton.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        nextButton.classList.toggle('action-rail__category--active', Boolean(category) && this.activeActionRailCategory === category);
      });

      if (!this.activeActionRailCategory) {
        if (panelTitle) {
          panelTitle.textContent = 'Quick actions';
        }
        if (panelChip) {
          panelChip.textContent = context.encounterActive ? 'Encounter' : 'Direct';
        }
        panelBody.innerHTML = this.renderActionRailEmptyState(context);
        maybeWakeAutomation();
        return;
      }

      const panel = this.buildActionRailPanel(this.activeActionRailCategory, context);
      if (panelTitle) {
        panelTitle.textContent = panel.title;
      }
      if (panelChip) {
        panelChip.textContent = panel.chip;
      }
      panelBody.innerHTML = panel.html;
      if (context.automationState?.active) {
        panelBody.querySelectorAll('[data-action-rail-execute]').forEach((entry) => {
          if (entry instanceof HTMLButtonElement) {
            entry.disabled = true;
            entry.setAttribute('aria-disabled', 'true');
          }
        });
      }
      this.syncActionRailPanelState();
      maybeWakeAutomation();
    }

    getActionRailContext() {
      const hexmap = this.stateManager?.hexmap || null;
      const selected = this.stateManager?.get?.('selectedEntity') || null;
      const current = hexmap?.turnManagementSystem?.getCurrentTurnEntity?.() || null;
      const phaseSnapshot = hexmap?.gameCoordinator?.phaseManager?.getSnapshot?.() || {};
      const encounterActive = phaseSnapshot?.phase === 'encounter'
        || Boolean(hexmap?.stateManager?.get?.('encounterId'));
      const hasServerTurn = Boolean(phaseSnapshot?.turn?.entity);
      const launchPlayer = hexmap?.findLaunchPlayerEntity?.() || null;
      const actor = launchPlayer || (!hasServerTurn ? (selected || current || null) : null);
      const state = hexmap?.launchCharacter || hexmap?.characterData || {};
      const basicInfo = state?.basicInfo || {};
      const actorName = basicInfo.name || state?.name || actor?.getComponent?.('IdentityComponent')?.name || 'No actor selected';
      const runtimeContext = hexmap?.resolveLaunchCharacterRuntimeContext?.() || {};
      const automationProfile = hexmap?.buildPlayerAutomationProfile?.() || {};
      const automationState = hexmap?.getPlayerAutomationState?.() || {};
      const runtimeGameState = hexmap?.dungeonData?.game_state || {};
      const actions = actor?.getComponent?.('ActionsComponent') || null;
      const movement = actor?.getComponent?.('MovementComponent') || null;
      const serverActionsRemaining = Number(phaseSnapshot?.turn?.actions_remaining);
      const actionText = Number.isFinite(serverActionsRemaining)
        ? `${serverActionsRemaining}/3 actions`
        : (actions ? `${actions.actionsRemaining}/${actions.maxActions ?? actions.actionsRemaining} actions` : null);
      const movementText = movement && Number.isFinite(movement.movementRemaining)
        ? `${movement.movementRemaining} ft move`
        : null;
      const currentTurnLabel = current?.getComponent?.('IdentityComponent')?.name || actorName;
      const contractActorRef = String(phaseSnapshot?.actionContract?.actor_id || '').trim();
      const serverTurnEntity = String(
        phaseSnapshot?.turn?.entity
        || phaseSnapshot?.actionContract?.current_turn_entity
        || ''
      ).trim();
      const directActorRef = String(
        actor?.dcEntityRef
        || actor?.dcEntityInstanceId
        || runtimeContext?.instanceId
        || ''
      ).trim();
      const availableActions = Array.isArray(phaseSnapshot?.availableActions) ? phaseSnapshot.availableActions : [];
      const hasTurnScopedAction = availableActions.some((entry) => [
        'end_turn',
        'choose_not_to_act',
        'strike',
        'stride',
        'cast_spell',
        'interact',
        'search',
        'skill',
        'feat',
        'consume_item',
        'talk',
      ].includes(String(entry || '').trim()));
      const actorRef = directActorRef
        || contractActorRef
        || ((hasServerTurn && hasTurnScopedAction && serverTurnEntity) ? serverTurnEntity : '')
        || null;
      const isActorTurn = !hasServerTurn
        || !serverTurnEntity
        || (Boolean(actorRef) && serverTurnEntity === actorRef);
      const characterId = Number(
        state?.characterId
        || state?.id
        || runtimeContext?.characterId
        || hexmap?.launchContext?.character_id
        || 0
      ) || 0;
      const baseStatus = buildActionRailEntrySummary([
        encounterActive ? 'Encounter active' : 'Exploration ready',
        hasServerTurn ? (isActorTurn ? 'Active turn' : `${currentTurnLabel}'s turn`) : '',
        actionText,
        movementText,
      ]) || 'Select your character to unlock direct actions.';
      const campaignClock = phaseSnapshot?.campaignClock
        || phaseSnapshot?.gameTime
        || runtimeGameState?.campaign_clock
        || runtimeGameState?.game_time
        || null;
      const timedActivities = Array.isArray(phaseSnapshot?.timedActivities)
        ? phaseSnapshot.timedActivities
        : (Array.isArray(runtimeGameState?.timed_activities) ? runtimeGameState.timed_activities : []);

      return {
        hexmap,
        state,
        actor,
        actorRef,
        actorLabel: actorName,
        characterId,
        runtimeContext,
        phaseSnapshot,
        campaignClock,
        timedActivities,
        encounterActive,
        hasServerTurn,
        isActorTurn,
        selectedEntity: selected,
        availableActions,
        actionContract: phaseSnapshot?.actionContract || null,
        automationState,
        canAutomate: Boolean(
          runtimeContext?.campaignId
          && Number(automationProfile?.character_id || 0) > 0
          && String(runtimeContext?.roomId || hexmap?.resolveActiveRoomId?.() || '').trim() !== ''
        ),
        actions,
        movement,
        statusLabel: buildActionRailEntrySummary([
          baseStatus,
          automationState?.inflight ? 'Running next autonomous step' : '',
          automationState?.lastError ? 'Automation failed' : '',
        ]) || baseStatus,
      };
    }

    formatRealWorldClock(now = new Date()) {
      const localLabel = new Intl.DateTimeFormat(undefined, {
        dateStyle: 'medium',
        timeStyle: 'medium',
      }).format(now);
      const timezoneLabel = new Intl.DateTimeFormat(undefined, {
        timeZoneName: 'short',
      }).formatToParts(now).find((part) => part.type === 'timeZoneName')?.value || 'Local time';

      return {
        value: localLabel,
        meta: timezoneLabel,
      };
    }

    formatCampaignClock(clock) {
      if (!clock || typeof clock !== 'object') {
        return {
          value: 'Unavailable',
          meta: 'Advances when actions consume time',
        };
      }

      const timezone = typeof clock.timezone === 'string' && clock.timezone.trim() !== ''
        ? clock.timezone.trim()
        : 'UTC';
      const datetime = typeof clock.datetime === 'string' ? clock.datetime : '';
      const parsedDate = datetime ? new Date(datetime) : null;
      const hasValidDate = parsedDate instanceof Date && !Number.isNaN(parsedDate.getTime());
      const fallbackValue = [clock.date, clock.time, timezone].filter(Boolean).join(' ');
      const formattedValue = hasValidDate
        ? new Intl.DateTimeFormat(undefined, {
          dateStyle: 'medium',
          timeStyle: 'medium',
          timeZone: timezone,
        }).format(parsedDate)
        : (fallbackValue || 'Unavailable');
      const metaParts = [clock.weekday, clock.season, timezone].filter(Boolean);

      return {
        value: formattedValue,
        meta: metaParts.join(' • ') || 'Campaign time',
      };
    }

    updateActionRailClocks(context = null) {
      const realClock = this.elements.actionRailRealClock;
      const realClockMeta = this.elements.actionRailRealClockMeta;
      const campaignClock = this.elements.actionRailCampaignClock;
      const campaignClockMeta = this.elements.actionRailCampaignClockMeta;

      if (realClock || realClockMeta) {
        const realWorld = this.formatRealWorldClock();
        if (realClock) {
          realClock.textContent = `Realworld Time: ${realWorld.value}`;
        }
        if (realClockMeta) {
          realClockMeta.textContent = realWorld.meta;
        }
      }

      if (campaignClock || campaignClockMeta) {
        const resolvedContext = context || this.getActionRailContext();
        const campaign = this.formatCampaignClock(resolvedContext?.campaignClock || null);
        if (campaignClock) {
          campaignClock.textContent = `Campaign Time: ${campaign.value}`;
        }
        if (campaignClockMeta) {
          const activeCount = Array.isArray(resolvedContext?.timedActivities)
            ? resolvedContext.timedActivities.filter((activity) => activity?.status === 'active').length
            : 0;
          campaignClockMeta.textContent = activeCount > 0
            ? `${campaign.meta} • ${activeCount} active timed activit${activeCount === 1 ? 'y' : 'ies'}`
            : campaign.meta;
        }
      }
    }

    isActionRailButtonDisabled(actionKey, context) {
      if (context.automationState?.active) {
        return true;
      }

      if (!context.characterId) {
        return true;
      }

      if (actionKey === 'end-turn') {
        return !context.encounterActive;
      }

      if (actionKey === 'search') {
        if (!context.actorRef || context.isActorTurn === false) {
          return true;
        }
        if (context.encounterActive) {
          const remainingActions = getActionRailRemainingActions(context);
          return remainingActions !== null && remainingActions < 1;
        }
        return false;
      }

      if (actionKey === 'attack') {
        return !context.actor;
      }

      return false;
    }

    isActionRailExecutionDisabled(actionCost, context, disabled = false) {
      if (disabled) {
        return true;
      }

      if (!context?.encounterActive) {
        return false;
      }

      if (context.isActorTurn === false) {
        return true;
      }

      const remainingActions = getActionRailRemainingActions(context);
      if (remainingActions === null) {
        return false;
      }

      return getActionRailCost(actionCost, 1) > remainingActions;
    }

    async handleActionRailAutomationToggle() {
      if (this.actionRailAutomationTogglePending) {
        return;
      }

      const hexmap = this.stateManager?.hexmap || null;
      if (!hexmap) {
        return;
      }

      const automationState = hexmap.getPlayerAutomationState?.() || {};
      if (automationState.active) {
        hexmap.stopPlayerAutomation?.('manual');
        this.refreshActionRail();
        return;
      }

      this.actionRailAutomationTogglePending = true;
      this.refreshActionRail();
      try {
        await hexmap.startPlayerAutomation?.();
      } finally {
        this.actionRailAutomationTogglePending = false;
        this.refreshActionRail();
      }
    }

    renderActionRailEmptyState(context) {
      if (!context.characterId) {
        return `<div class="action-rail__empty"><p>Select or load a character to enable direct action buttons.</p></div>`;
      }

      return `<div class="action-rail__empty"><p>Choose Attack, Navigate, Search, Spells, Consumables, Skills, or Feats to open direct action buttons for ${escapeQuestHtml(context.actorLabel)}.</p></div>`;
    }

    buildActionRailPanel(category, context) {
      const builders = {
        attack: () => this.buildAttackActionRailPanel(context),
        navigate: () => this.buildNavigateActionRailPanel(context),
        search: () => this.buildSearchActionRailPanel(context),
        spells: () => this.buildSpellActionRailPanel(context),
        consumables: () => this.buildConsumableActionRailPanel(context),
        skills: () => this.buildSkillActionRailPanel(context),
        feats: () => this.buildFeatActionRailPanel(context),
      };
      const builder = builders[category];
      if (!builder) {
        return {
          title: 'Quick actions',
          chip: 'Direct',
          html: this.renderActionRailEmptyState(context),
        };
      }
      return builder();
    }

    syncActionRailPanelState() {
      const panelBody = this.elements.actionRailPanelBody;
      if (!panelBody || !this.activeActionRailCategory) {
        return;
      }
      const category = this.activeActionRailCategory;
      const entries = Array.from(panelBody.querySelectorAll('.action-rail__entry'));
      const groups = Array.from(panelBody.querySelectorAll('.action-rail__group'));
      const standaloneEntries = entries.filter((entry) => !entry.closest('.action-rail__group'));
      const activeFilter = this.normalizeActionRailSearchText(this.actionRailFilters[category] || '');
      let toolbar = panelBody.querySelector('[data-action-rail-toolbar]');
      if (!(toolbar instanceof HTMLElement)) {
        toolbar = document.createElement('div');
        toolbar.dataset.actionRailToolbar = 'true';
        toolbar.className = 'action-rail__toolbar';
        toolbar.innerHTML = `
          <label class="action-rail__filter">
            <span class="action-rail__filter-label">Filter options</span>
            <input
              type="search"
              class="action-rail__filter-input"
              data-action-rail-filter="true"
              data-action-rail-filter-category="${escapeTooltipAttr(category)}"
              placeholder="Filter actions, targets, or locations"
              autocomplete="off"
            />
          </label>
          <button
            type="button"
            class="action-rail__toggle-descriptions"
            data-action-rail-toggle-descriptions="true"
            aria-pressed="false"
          >Hide descriptions</button>
        `;
        panelBody.prepend(toolbar);
      }

      const filterInput = toolbar.querySelector('[data-action-rail-filter]');
      if (filterInput instanceof HTMLInputElement && filterInput.value !== (this.actionRailFilters[category] || '')) {
        filterInput.value = this.actionRailFilters[category] || '';
      }

      const toggleButton = toolbar.querySelector('[data-action-rail-toggle-descriptions]');
      if (toggleButton instanceof HTMLButtonElement) {
        toggleButton.setAttribute('aria-pressed', this.actionRailDescriptionsCollapsed ? 'true' : 'false');
        toggleButton.textContent = this.actionRailDescriptionsCollapsed ? 'Show descriptions' : 'Hide descriptions';
      }

      panelBody.classList.toggle('action-rail__panel-body--descriptions-collapsed', this.actionRailDescriptionsCollapsed);

      let visibleEntries = 0;
      groups.forEach((group) => {
        const label = this.normalizeActionRailSearchText(group.querySelector('.action-rail__group-label')?.textContent || '');
        let groupVisibleEntries = 0;
        group.querySelectorAll('.action-rail__entry').forEach((entry) => {
          if (!(entry instanceof HTMLElement)) {
            return;
          }
          const haystack = entry.dataset.actionRailSearch || this.normalizeActionRailSearchText(entry.textContent || '');
          const matches = !activeFilter || haystack.includes(activeFilter) || label.includes(activeFilter);
          entry.hidden = !matches;
          if (matches) {
            groupVisibleEntries += 1;
            visibleEntries += 1;
          }
        });
        group.hidden = groupVisibleEntries === 0;
      });

      standaloneEntries.forEach((entry) => {
        if (!(entry instanceof HTMLElement)) {
          return;
        }
        const haystack = entry.dataset.actionRailSearch || this.normalizeActionRailSearchText(entry.textContent || '');
        const matches = !activeFilter || haystack.includes(activeFilter);
        entry.hidden = !matches;
        if (matches) {
          visibleEntries += 1;
        }
      });

      let emptyState = panelBody.querySelector('[data-action-rail-filter-empty]');
      if (!(emptyState instanceof HTMLElement)) {
        emptyState = document.createElement('div');
        emptyState.dataset.actionRailFilterEmpty = 'true';
        emptyState.className = 'action-rail__empty action-rail__empty--filtered';
        emptyState.innerHTML = '<p>No actions match the current filter.</p>';
        panelBody.append(emptyState);
      }
      emptyState.hidden = !(activeFilter && entries.length > 0 && visibleEntries === 0);
    }

    normalizeActionRailSearchText(value = '') {
      return String(value)
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
    }

    buildAttackActionRailPanel(context) {
      const weapons = extractReadyWeapons(context.state?.inventory || {}, context.state?.equipment || []);
      const availableTargets = this.collectAttackTargets(context);

      if (!weapons.length) {
        return {
          title: 'Attack options',
          chip: 'No weapons',
          html: `<div class="action-rail__empty"><p>No ready weapons are available for ${escapeQuestHtml(context.actorLabel)}.</p></div>`,
        };
      }

      if (!context.actor) {
        return {
          title: 'Attack options',
          chip: 'No attacker',
          html: `<div class="action-rail__empty"><p>Select or load a character to enable attacks.</p></div>`,
        };
      }

      if (!availableTargets.length) {
        return {
          title: 'Attack options',
          chip: 'No targets',
          html: `<div class="action-rail__empty"><p>${context.encounterActive ? 'No hostile targets are currently available for attack.' : 'No other room occupants are currently available to target.'}</p></div>`,
        };
      }

      const sections = weapons.map((weapon) => {
        const entries = availableTargets.map(({ target, distance, teamLabel = '' }) => {
          const targetName = target?.getComponent?.('IdentityComponent')?.name || 'Target';
          const summaryParts = [
            weapon.sourceLabel,
            weapon.damage || '',
            teamLabel,
            Number.isFinite(distance) ? `${distance} hex` : '',
            context.encounterActive ? formatActionRailCost(1) : 'Starts combat',
          ];
          return this.renderActionRailEntry({
            execute: 'attack',
            title: targetName,
            summary: buildActionRailEntrySummary(summaryParts),
            meta: buildActionRailEntrySummary([
              weapon.traits || '',
              weapon.description || '',
            ]),
            disabled: this.isActionRailExecutionDisabled(1, context),
            dataset: {
              targetId: String(target?.id || ''),
              targetName,
              weaponId: String(weapon.id || ''),
              weaponName: weapon.name,
            },
            actionLabel: context.encounterActive ? 'Strike target' : 'Start combat',
          });
        }).join('');

        return `<section class="action-rail__group"><p class="action-rail__group-label">${escapeQuestHtml(weapon.name || 'Weapon')}</p>${entries}</section>`;
      }).join('');

      return {
        title: 'Attack options',
        chip: `${weapons.length} weapon${weapons.length === 1 ? '' : 's'} / ${availableTargets.length} target${availableTargets.length === 1 ? '' : 's'}`,
        html: sections,
      };
    }

    collectAttackTargets(context) {
      const actor = context.actor;
      const hexmap = context.hexmap;
      if (!actor || !hexmap?.entityManager) {
        return [];
      }

      if (context.encounterActive) {
        const hostileTargets = Array.isArray(hexmap.getHostileTargets?.(actor))
          ? hexmap.getHostileTargets(actor)
          : [];
        return hostileTargets.filter(({ target }) => {
          const check = hexmap?.combatSystem?.canAttack?.(actor, target);
          return check ? check.canAttack !== false : true;
        }).map(({ target, distance }) => ({
          target,
          distance,
          teamLabel: this.describeCombatantTeam(target),
        }));
      }

      const actorPos = actor.getComponent?.('PositionComponent');
      const candidates = hexmap.entityManager.getEntitiesWith('CombatComponent', 'StatsComponent', 'PositionComponent', 'IdentityComponent') || [];
      return candidates
        .filter((candidate) => {
          if (!candidate || candidate.id === actor.id) {
            return false;
          }
          const identity = candidate.getComponent?.('IdentityComponent');
          const stats = candidate.getComponent?.('StatsComponent');
          const pos = candidate.getComponent?.('PositionComponent');
          if (!identity?.isCreature?.() || !stats?.isAlive?.() || !pos || !actorPos) {
            return false;
          }
          return hexmap.hasLineOfSight(actorPos.q, actorPos.r, pos.q, pos.r);
        })
        .map((target) => {
          const pos = target.getComponent?.('PositionComponent');
          const distance = actorPos && pos ? hexmap.movementSystem?.hexDistance?.(actorPos.q, actorPos.r, pos.q, pos.r) : null;
          return {
            target,
            distance,
            teamLabel: this.describeCombatantTeam(target),
          };
        })
        .sort((left, right) => {
          const leftName = left.target?.getComponent?.('IdentityComponent')?.name || '';
          const rightName = right.target?.getComponent?.('IdentityComponent')?.name || '';
          return leftName.localeCompare(rightName);
        });
    }

    describeCombatantTeam(entity) {
      const combat = entity?.getComponent?.('CombatComponent');
      const rawTeam = String(combat?.team || '').trim();
      if (!rawTeam) {
        return '';
      }
      return rawTeam.charAt(0).toUpperCase() + rawTeam.slice(1);
    }

    buildNavigateActionRailPanel(context) {
      const groups = this.collectNavigateLocationGroups(context);
      const visualRooms = typeof context?.hexmap?.getVisualRooms === 'function' ? context.hexmap.getVisualRooms() : {};
      const rooms = visualRooms && typeof visualRooms === 'object' ? visualRooms : {};
      const activeRoomId = String(context?.hexmap?.resolveActiveRoomId?.() || '').trim();
      const activeRoom = activeRoomId && rooms[activeRoomId] ? rooms[activeRoomId] : null;
      const currentLocationLabel = activeRoomId
        ? formatNavigationLocationTitle(
          String(context?.hexmap?.dungeonData?.name || context?.hexmap?.dungeonData?.dungeon_name || context?.hexmap?.launchContext?.dungeon_name || ''),
          String(activeRoom?.name || activeRoom?.title || activeRoomId).trim()
        )
        : '';

      if (!groups.length) {
        return {
          title: 'Navigate',
          chip: currentLocationLabel ? `Current: ${currentLocationLabel}` : 'No routes',
          html: currentLocationLabel
            ? `<div class="action-rail__current-location"><p class="action-rail__current-location-label">📍 You are here: <strong>${escapeQuestHtml(currentLocationLabel)}</strong></p></div><div class="action-rail__empty"><p>No room exits are available yet.</p></div>`
            : `<div class="action-rail__empty"><p>No room exits are available yet.</p></div>`,
        };
      }

      const entryCount = groups.reduce((total, group) => total + group.locations.length, 0);
      const currentLocationHtml = currentLocationLabel
        ? `<div class="action-rail__current-location"><p class="action-rail__current-location-label">📍 You are here: <strong>${escapeQuestHtml(currentLocationLabel)}</strong></p></div>`
        : '';
      const html = currentLocationHtml + groups.map((group) => {
        const entries = group.locations.map((location) => this.renderActionRailEntry({
          execute: 'navigate',
          title: group.key === 'room-exits'
            ? location.roomName
            : formatNavigationLocationTitle(location.dungeonName || group.dungeonName, location.roomName),
          summary: buildActionRailEntrySummary([
            location.statusLabel || group.dungeonName || group.title,
            location.lastVisitedLabel,
          ]),
          meta: location.meta,
          disabled: location.disabled === true || location.navigable === false,
          dataset: {
            roomId: location.roomId,
            roomName: location.roomName,
            connectionId: location.connectionId,
            originQ: location.originQ,
            originR: location.originR,
            mapId: location.mapId || group.mapId || '',
            dungeonLevelId: location.dungeonLevelId || group.dungeonLevelId || '',
          },
          actionLabel: location.navigable === false ? 'Unavailable' : 'Travel here',
        })).join('');
        return `<section class="action-rail__group"><p class="action-rail__group-label">${escapeQuestHtml(group.title || group.dungeonName || 'Destinations')}</p>${entries}</section>`;
      }).join('');

      return {
        title: 'Navigate',
        chip: currentLocationLabel ? `Current: ${currentLocationLabel}` : `${entryCount} destination${entryCount === 1 ? '' : 's'}`,
        html,
      };
    }

    dedupeNavigateGroups(groups) {
      const seen = new Set();
      return (Array.isArray(groups) ? groups : [])
        .map((group) => {
          const filteredLocations = (Array.isArray(group?.locations) ? group.locations : []).filter((location) => {
            const roomId = String(location?.roomId || '').trim();
            if (!roomId) {
              return false;
            }
            const mapId = String(location?.mapId || group?.mapId || '').trim();
            const key = `${mapId}:${roomId}`;
            if (seen.has(key)) {
              return false;
            }
            seen.add(key);
            return true;
          });
          return {
            ...group,
            locations: filteredLocations,
          };
        })
        .filter((group) => Array.isArray(group.locations) && group.locations.length > 0);
    }

    collectNavigateLocationGroups(context) {
      const hexmap = context.hexmap;
      const activeRoomId = String(hexmap?.resolveActiveRoomId?.() || '').trim();
      const capabilities = typeof hexmap?.resolveNavigationCapabilities === 'function'
        ? hexmap.resolveNavigationCapabilities(activeRoomId)
        : [];
      const currentMapId = String(hexmap?.dungeonData?.map_id || hexmap?.launchContext?.map_id || hexmap?.stateManager?.get?.('mapId') || this.stateManager?.get?.('mapId') || '').trim();
      const currentDungeonLevelId = String(hexmap?.dungeonData?.level_id || hexmap?.launchContext?.dungeon_level_id || '').trim();
      const currentDungeonName = String(hexmap?.dungeonData?.name || hexmap?.dungeonData?.dungeon_name || hexmap?.launchContext?.dungeon_name || '').trim();

      const exits = (Array.isArray(capabilities) ? capabilities : [])
        .map((capability) => {
          const targetRoomId = String(capability?.target_room_id || '').trim();
          const connectionId = String(capability?.connection_id || '').trim();
          const isSyntheticSelfExit = targetRoomId === activeRoomId && connectionId.toLowerCase().endsWith(':self-exit');
          if (!targetRoomId || isSyntheticSelfExit) {
            return null;
          }
          const destinationType = String(capability?.destination_type || 'room').trim().toLowerCase() || 'room';
          const connectionType = String(capability?.type || '').trim().toLowerCase();
          const distanceValue = Number.isFinite(Number(capability?.distance)) ? Math.max(0, Math.trunc(Number(capability.distance))) : 0;
          const blockedReason = String(capability?.blocked_reason || '').trim().toLowerCase();
          const isDiscovered = Object.prototype.hasOwnProperty.call(capability || {}, 'is_discovered')
            ? Boolean(capability.is_discovered)
            : true;
          const navigable = capability?.available !== false;
          if (!isDiscovered) {
            return null;
          }
          const roomName = String(capability?.target_room_name || targetRoomId).trim() || targetRoomId;

          return {
            roomId: targetRoomId,
            roomName,
            statusLabel: navigable ? 'Exit' : 'Unavailable',
            lastVisitedLabel: 'Linked from current room',
            meta: [
              `Destination: ${destinationType === 'road' ? 'Road' : 'Room'}`,
              `Distance: ${connectionType === 'road_network' && distanceValue > 0 ? `road ${distanceValue}` : distanceValue}`,
              !navigable && blockedReason ? `Blocked: ${blockedReason.replace(/_/g, ' ')}` : '',
              capability?.type ? `Connection: ${String(capability.type).replace(/_/g, ' ')}` : '',
            ].filter(Boolean).join(' '),
            navigable,
            connectionId,
            originQ: capability?.origin_hex?.q ?? '',
            originR: capability?.origin_hex?.r ?? '',
            mapId: currentMapId,
            dungeonLevelId: currentDungeonLevelId,
          };
        })
        .filter(Boolean)
        .sort((a, b) => {
          const aUnavailable = a.navigable === false ? 1 : 0;
          const bUnavailable = b.navigable === false ? 1 : 0;
          if (aUnavailable !== bUnavailable) {
            return aUnavailable - bUnavailable;
          }
          return String(a.roomName || '').localeCompare(String(b.roomName || ''));
        });

      if (!exits.length) {
        return [];
      }

      return [{
        key: 'room-exits',
        title: 'Room exits',
        dungeonName: currentDungeonName || 'Room exits',
        mapId: currentMapId,
        dungeonLevelId: currentDungeonLevelId,
        locations: exits,
      }];
    }

    resolveQuestSummaryForNavigation(context = {}) {
      const hexmap = context?.hexmap || null;
      const runtimeQuestSummary = context?.runtimeContext?.questSummary;
      if (runtimeQuestSummary && typeof runtimeQuestSummary === 'object') {
        return runtimeQuestSummary;
      }
      if (hexmap?.questData && typeof hexmap.questData === 'object') {
        return hexmap.questData;
      }
      if (hexmap?.questSummary && typeof hexmap.questSummary === 'object') {
        return hexmap.questSummary;
      }
      return {};
    }

    buildSearchActionRailPanel(context) {
      const disabled = context.encounterActive
        ? this.isActionRailExecutionDisabled(1, context)
        : !context.actorRef;
      const entries = [this.renderActionRailEntry({
        execute: 'search',
        title: 'Search the room',
        summary: buildActionRailEntrySummary([
          'Perception',
          context.encounterActive ? formatActionRailCost(1) : '10 minutes',
        ]),
        meta: 'Run a room-level Perception check and ask the narrator to reveal any newly unlocked sensory details, clues, hazards, or hidden objects.',
        disabled,
        actionLabel: 'Search',
      })];
      return {
        title: 'Search',
        chip: 'Perception',
        html: entries.join(''),
      };
    }

    buildSpellActionRailPanel(context) {
      const spells = normalizeSpellcastingData(context.state?.spells || {}, context.state || {});
      const rankGroups = collectSpellRankGroups(spells);
      const runtimeSlots = normalizeDisplayedSpellSlots(context.state?.resources?.spellSlots, spells.slots);
      const entries = [];

      rankGroups.forEach(({ rank, label, spells: rankSpells }) => {
        rankSpells.forEach((spell) => {
          const spellId = typeof spell === 'string' ? spell : (spell.spell_id || spell.id || '');
          const spellName = typeof spell === 'string'
            ? spell.replace(/_/g, ' ')
            : (spell.spell_name || spell.name || spellId || 'Spell');
          const slotState = rank > 0 ? runtimeSlots[String(rank)] || null : null;
          const isFocusSpell = Boolean(spell?.is_focus_spell || spell?.focus || spell?.focus_spell);
          const remaining = isFocusSpell
            ? Number(context.state?.resources?.focusPoints?.current ?? 0)
            : Number(slotState?.current ?? 0);
          const disabled = rank > 0 && !isFocusSpell ? remaining <= 0 : false;
          const actionCost = getActionRailCost(spell?.action_cost ?? spell?.actions ?? spell?.cast_actions, 2);
          entries.push(this.renderActionRailEntry({
            execute: 'spell',
            title: spellName,
            summary: buildActionRailEntrySummary([
              rank === 0 ? 'Cantrip' : label,
              spell?.tradition ? `${String(spell.tradition).replace(/^./, (char) => char.toUpperCase())}` : '',
              isFocusSpell ? `Focus ${remaining}` : (slotState ? `Slots ${slotState.current}/${slotState.max}` : ''),
              formatActionRailCost(actionCost),
            ]),
            meta: typeof spell === 'object' ? (spell.description || spell.desc || '') : '',
            disabled: this.isActionRailExecutionDisabled(actionCost, context, disabled),
            dataset: {
              spellId,
              spellName,
              spellLevel: String(rank),
              isFocusSpell: isFocusSpell ? '1' : '0',
              actionCost: String(actionCost),
            },
          }));
        });
      });

      return {
        title: 'Spell actions',
        chip: `${entries.length} loaded`,
        html: entries.length
          ? entries.join('')
          : `<div class="action-rail__empty"><p>No spell actions are available for this character.</p></div>`,
      };
    }

    buildConsumableActionRailPanel(context) {
      const items = extractConsumableItems(context.state?.inventory || {}, context.state?.equipment || []);
      const entries = items.map((item) => {
        const itemId = item.id || item.item_id || item.name || '';
        const quantity = Number(item.quantity || 1);
        const actionCost = getActionRailCost(item.action_cost ?? item.actions, 1);
        return this.renderActionRailEntry({
          execute: 'consumable',
          title: item.name || itemId || 'Consumable',
          summary: buildActionRailEntrySummary([
            item.type || item.category || 'Consumable',
            quantity > 1 ? `x${quantity}` : '',
            formatActionRailCost(actionCost),
          ]),
          meta: item.consumable_stats?.effect || item.effect || item.description || item.desc || '',
          disabled: this.isActionRailExecutionDisabled(actionCost, context),
          dataset: {
            itemId: String(itemId),
            actionCost: String(actionCost),
          },
        });
      });

      return {
        title: 'Consumables',
        chip: `${entries.length} ready`,
        html: entries.length
          ? entries.join('')
          : `<div class="action-rail__empty"><p>No consumables are currently available.</p></div>`,
      };
    }

    buildSkillActionRailPanel(context) {
      const skills = collectCharacterSkillEntries(context.state)
        .sort((a, b) => Number(b.modifier || 0) - Number(a.modifier || 0));
      const entries = skills.map((skill) => {
        const modifier = Number(skill.modifier || 0);
        return this.renderActionRailEntry({
          execute: 'skill',
          title: String(skill.name || 'Skill').replace(/_/g, ' '),
          summary: buildActionRailEntrySummary([
            modifier >= 0 ? `+${modifier}` : `${modifier}`,
            skill.proficiency || 'untrained',
            context.encounterActive ? formatActionRailCost(1) : 'Direct log',
          ]),
          meta: context.encounterActive
            ? 'Resolve this skill directly without using chat.'
            : 'Logs the declared skill action directly in the shell.',
          disabled: this.isActionRailExecutionDisabled(1, context),
          dataset: {
            skillName: String(skill.name || ''),
            skillModifier: String(modifier),
          },
        });
      });

      return {
        title: 'Skill actions',
        chip: `${entries.length} skills`,
        html: entries.length
          ? entries.join('')
          : `<div class="action-rail__empty"><p>No skill actions are available yet.</p></div>`,
      };
    }

    buildFeatActionRailPanel(context) {
      const features = context.state?.features || {};
      const featActions = flattenTooltipBuckets(context.state?.actions?.availableActions?.feat || features?.featEffects?.available_actions || {});
      const fallbackFeats = [
        ...(Array.isArray(features.ancestryFeatures) ? features.ancestryFeatures : []),
        ...(Array.isArray(features.classFeatures) ? features.classFeatures : []),
        ...(Array.isArray(features.feats) ? features.feats : []),
      ];

      const actionEntries = featActions.length > 0
        ? featActions.map((action) => ({
          title: action.name || 'Feat action',
          summary: buildActionRailEntrySummary([
            action.source_feat || '',
            formatActionRailCost(getActionRailCost(action.action_cost, 1)),
            action.uses_remaining != null && action.uses_max != null ? `${action.uses_remaining}/${action.uses_max} uses` : '',
          ]),
          meta: action.description || '',
          dataset: {
            featName: action.name || 'Feat action',
            featId: action.id || action.source_feat || '',
            actionCost: String(getActionRailCost(action.action_cost, 1)),
          },
        }))
        : fallbackFeats.map((feat) => ({
          title: feat.name || String(feat || 'Feat'),
          summary: buildActionRailEntrySummary([
            feat.type || 'feat',
            feat.level ? `Lv ${feat.level}` : '',
            context.encounterActive ? formatActionRailCost(1) : 'Direct log',
          ]),
          meta: feat.description || feat.desc || feat.benefit || '',
          dataset: {
            featName: feat.name || String(feat || 'Feat'),
            featId: feat.id || slugifyTooltipKey(feat.name || String(feat || 'feat')),
            actionCost: '1',
          },
        }));

      const entries = actionEntries.map((entry) => this.renderActionRailEntry({
        execute: 'feat',
        title: entry.title,
        summary: entry.summary,
        meta: entry.meta,
        disabled: this.isActionRailExecutionDisabled(entry.dataset.actionCost, context),
        dataset: entry.dataset,
      }));

      return {
        title: 'Feat actions',
        chip: `${entries.length} available`,
        html: entries.length
          ? entries.join('')
          : `<div class="action-rail__empty"><p>No direct feat actions are currently available.</p></div>`,
      };
    }

    renderActionRailEntry({ execute, title, summary = '', meta = '', disabled = false, dataset = {}, actionLabel = 'Use action' }) {
      const searchText = this.normalizeActionRailSearchText([title, summary, meta, actionLabel].filter(Boolean).join(' '));
      const encodedDataset = Object.entries(dataset)
        .map(([key, value]) => ` data-${key.replace(/[A-Z]/g, (match) => `-${match.toLowerCase()}`)}="${escapeTooltipAttr(value)}"`)
        .join('');
      return `<article class="action-rail__entry" data-action-rail-search="${escapeTooltipAttr(searchText)}">
        <div class="action-rail__entry-top">
          <div>
            <p class="action-rail__entry-title">${escapeQuestHtml(title)}</p>
            ${summary ? `<p class="action-rail__entry-summary">${escapeQuestHtml(summary)}</p>` : ''}
          </div>
        </div>
        ${meta ? `<p class="action-rail__entry-meta">${escapeQuestHtml(meta)}</p>` : ''}
        <button type="button" class="btn btn-action action-rail__entry-action" data-action-rail-execute="${escapeTooltipAttr(execute)}"${encodedDataset}${disabled ? ' disabled aria-disabled="true"' : ''}>${escapeQuestHtml(actionLabel)}</button>
      </article>`;
    }

    handleActionRailDirectAction(actionKey, button = null) {
      const context = this.getActionRailContext();
      const hexmap = context.hexmap;
      if (!hexmap) {
        return;
      }
      if (actionKey === 'end-turn') {
        hexmap.endTurn?.();
        return;
      }
      if (actionKey === 'search') {
        this.executeDirectSearch(button);
        return;
      }

      const guidance = {
      };
      this.appendChatLine('System', guidance[actionKey] || 'That action is not available right now.', 'system');
    }

    handleActionRailPanelAction(button) {
      const actionType = button.dataset.actionRailExecute || '';
      if (actionType === 'spell') {
        this.executeDirectSpell(button);
        return;
      }
      if (actionType === 'attack') {
        this.executeDirectAttack(button);
        return;
      }
      if (actionType === 'consumable') {
        this.executeDirectConsumable(button);
        return;
      }
      if (actionType === 'skill') {
        this.executeDirectSkill(button);
        return;
      }
      if (actionType === 'feat') {
        this.executeDirectFeat(button);
        return;
      }
      if (actionType === 'interact') {
        this.executeDirectInteract(button);
        return;
      }
      if (actionType === 'search') {
        this.executeDirectSearch(button);
        return;
      }
      if (actionType === 'navigate') {
        this.executeDirectNavigate(button);
      }
    }

    beginActionRailRequest(button) {
      if (!(button instanceof HTMLButtonElement)) {
        return false;
      }
      if (button.dataset.actionRailPending === '1') {
        return false;
      }
      button.dataset.actionRailPending = '1';
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
      return true;
    }

    endActionRailRequest(button) {
      if (!(button instanceof HTMLButtonElement)) {
        return;
      }
      delete button.dataset.actionRailPending;
      button.disabled = false;
      button.removeAttribute('aria-busy');
    }

    async executeDirectSpell(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
      const context = this.getActionRailContext();
      const hexmap = context.hexmap;
      if (!hexmap || !context.characterId) {
        return;
      }

      const spellName = button.dataset.spellName || 'spell';
      const payload = {
        spellId: button.dataset.spellId || '',
        spellName,
        spellLevel: Number(button.dataset.spellLevel || 0),
        isFocusSpell: button.dataset.isFocusSpell === '1',
        actionCost: getActionRailCost(button.dataset.actionCost, 2),
      };

      if (context.encounterActive && context.actor) {
        const response = await hexmap.performCombatAction({
          actorId: context.actor.id,
          actionType: 'cast_spell',
          actionCost: payload.actionCost,
          characterId: context.characterId,
          spellId: payload.spellId,
          spellName: payload.spellName,
          spellLevel: payload.spellLevel,
          isFocusSpell: payload.isFocusSpell,
        });
        if (response) {
          this.appendChatLine('System', response.action_result?.summary || `${context.actorLabel} casts ${spellName}.`, 'system');
          hexmap.loadCharacterFromApi(context.characterId);
        }
        return;
      }

      const runtimeContext = context.runtimeContext || {};
      if (runtimeContext.campaignId && context.actorRef && hexmap) {
        const response = await fetch(`/api/game/${runtimeContext.campaignId}/action`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'include',
          body: JSON.stringify({
            type: 'cast_spell',
            actor: context.actorRef,
            params: {
              spell_id: payload.spellId,
              spell_name: payload.spellName,
              spell_level: payload.spellLevel,
              cast_at_level: payload.spellLevel,
              is_focus_spell: payload.isFocusSpell,
              is_cantrip: payload.spellLevel === 0,
              character_id: context.characterId,
            },
          }),
        });
        const data = await response.json();
        if (!response.ok || !data.success) {
          this.appendChatLine('System', data.error || data.result?.error || `Unable to cast ${spellName}.`, 'system');
          return;
        }

        this.appendChatLine('System', `${context.actorLabel} casts ${spellName}.`, 'system');
        if (typeof data.narration === 'string' && data.narration.trim()) {
          this.appendChatLine('Game Master', data.narration.trim(), 'gm');
        }
        hexmap.loadCharacterFromApi(context.characterId);
        return;
      }

      const response = await fetch(`/api/character/${context.characterId}/cast-spell`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'include',
        body: JSON.stringify({
          spellId: payload.spellId,
          level: payload.spellLevel,
          isFocusSpell: payload.isFocusSpell,
          campaignId: runtimeContext.campaignId || null,
          instanceId: runtimeContext.instanceId || null,
        }),
      });
      const data = await response.json();
      if (!response.ok || !data.success) {
        this.appendChatLine('System', data.error || `Unable to cast ${spellName}.`, 'system');
        return;
      }

      this.appendChatLine('System', `${context.actorLabel} casts ${spellName}.`, 'system');
      hexmap.loadCharacterFromApi(context.characterId);
      } finally {
        this.endActionRailRequest(button);
      }
    }

    async executeDirectInteract(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
        const context = this.getActionRailContext();
        const hexmap = context.hexmap;
        const actor = context.actor;
        if (!hexmap || !actor) {
          return;
        }

        const targetQ = Number(button.dataset.targetQ);
        const targetR = Number(button.dataset.targetR);
        const hasTargetHex = Number.isFinite(targetQ) && Number.isFinite(targetR);
        const targetEntityId = button.dataset.targetEntityId || '';
        const targetName = button.dataset.targetName || 'target';
        let targetEntity = null;
        if (targetEntityId && hexmap.entityManager?.getEntitiesWith) {
          const candidates = hexmap.entityManager.getEntitiesWith('PositionComponent', 'IdentityComponent');
          targetEntity = candidates.find((entity) => {
            const instanceId = String(entity?.dcEntityInstanceId || entity?.instanceId || '');
            return String(entity?.id || '') === targetEntityId || instanceId === targetEntityId;
          }) || null;
        }
        if (!targetEntity && hasTargetHex && hexmap.getLiveEntitiesAtHex) {
          targetEntity = hexmap.getLiveEntitiesAtHex(targetQ, targetR)?.[0] || null;
        }

        if (targetEntity) {
          hexmap.selectEntity?.(actor);
          this.showEntityInfo(targetEntity);
        }

        if (!hasTargetHex) {
          this.appendChatLine('System', `Inspect ${targetName} in the room view or on the map for more detail.`, 'system');
          return;
        }

        hexmap.refreshSelectedHexContents?.(targetQ, targetR);

        const actorPos = actor.getComponent?.('PositionComponent');
        const distance = actorPos && hexmap.movementSystem?.hexDistance
          ? hexmap.movementSystem.hexDistance(actorPos.q, actorPos.r, targetQ, targetR)
          : null;

        if (distance !== null && distance > 1) {
          this.appendChatLine('System', `${targetName} is in hex (${targetQ}, ${targetR}). Move adjacent to use ${button.dataset.actionLabel || 'that interaction'}.`, 'system');
          return;
        }

        const interacted = hexmap.performInteractAtHex(actor, targetQ, targetR, targetEntity || undefined);
        if (!interacted) {
          this.appendChatLine('System', `No direct interaction resolved for ${targetName}. Inspect it or move closer if needed.`, 'system');
        }
      } finally {
        this.endActionRailRequest(button);
      }
    }

    async executeDirectSearch(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
        const context = this.getActionRailContext();
        const hexmap = context.hexmap;
        const runtimeContext = context.runtimeContext || {};
        const phaseSnapshot = context.phaseSnapshot
          || hexmap?.gameCoordinator?.phaseManager?.getSnapshot?.()
          || {};
        const campaignId = runtimeContext.campaignId || hexmap?.resolveCampaignId?.() || null;
        let actorRef = String(
          context.actorRef
          || phaseSnapshot?.actionContract?.actor_id
          || phaseSnapshot?.turn?.entity
          || ''
        ).trim();
        if (!hexmap || !campaignId) {
          this.appendChatLine('System', 'Search requires an active campaign room.', 'system');
          return;
        }

        const characterId = Number.parseInt(
          String(context.characterId || runtimeContext.characterId || ''),
          10
        );

        const response = await fetch(`/api/game/${campaignId}/action`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          credentials: 'include',
          body: JSON.stringify({
            type: 'search',
            actor: actorRef,
            params: {
              search_mode: 'explicit',
              ...(Number.isFinite(characterId) && characterId > 0 ? { character_id: characterId } : {}),
            },
          }),
        });
        const data = await response.json();
        if (!response.ok || !data.success) {
          this.appendChatLine('System', data.error || data.result?.error || 'Unable to search this room.', 'system');
          return;
        }

        if (typeof data.narration === 'string' && data.narration.trim()) {
          this.appendChatLine('Game Master', data.narration.trim(), 'gm');
        }
        hexmap.gameCoordinator?.applyAuthoritativeUpdate?.(data);
        hexmap.gameCoordinator?.getActiveHandler?.()?._syncTurnManagement?.(data);
        this.invalidateChatCaches({ sessionViews: ['system-log'] });
        this.prefetchSessionViews(['system-log']);
        const searchDiscoveries = Array.isArray(data?.result?.discoveries)
          ? data.result.discoveries
          : (Array.isArray(data?.discoveries) ? data.discoveries : []);
        if (searchDiscoveries.length > 0) {
          await hexmap.loadCharacterFromApi?.(context.characterId);
          await hexmap.refreshQuestJournalFromApi?.();
        }
        this.refreshActionRail();
      } finally {
        this.endActionRailRequest(button);
      }
    }

    async executeDirectAttack(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
        const context = this.getActionRailContext();
        const hexmap = context.hexmap;
        const targetId = Number(button.dataset.targetId || 0);
        const weaponId = String(button.dataset.weaponId || '').trim();
        const weaponName = button.dataset.weaponName || 'weapon';

        if (!hexmap || !context.actor || !targetId) {
          this.appendChatLine('System', 'Attack options require an active character and target.', 'system');
          return;
        }

        let target = hexmap.entityManager?.getEntity?.(targetId) || null;
        if (!target) {
          this.appendChatLine('System', 'That target is no longer available.', 'system');
          return;
        }

        if (!context.encounterActive) {
          const combatState = await hexmap.startCombat?.();
          if (!combatState || !hexmap.stateManager?.get?.('encounterId')) {
            this.appendChatLine('System', 'Unable to start combat for that attack.', 'system');
            return;
          }

          target = hexmap.entityManager?.getEntity?.(targetId) || target;
          const currentTurnEntity = hexmap.turnManagementSystem?.getCurrentTurnEntity?.() || null;
          if (!currentTurnEntity || currentTurnEntity.id !== context.actor.id) {
            const actingName = currentTurnEntity?.getComponent?.('IdentityComponent')?.name || 'another combatant';
            this.appendChatLine('System', `Combat begins and initiative is rolled. It is ${actingName}'s turn.`, 'system');
            this.refreshActionRail();
            return;
          }
        }

        await hexmap.performAttack?.(context.actor, target, {
          weaponId,
          weaponName,
        });
        this.refreshActionRail();
      } finally {
        this.endActionRailRequest(button);
      }
    }

    async executeDirectNavigate(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      let pendingNavigationRequest = null;
      try {
        const context = this.getActionRailContext();
        const hexmap = context.hexmap;
        const roomId = String(button.dataset.roomId || '').trim();
        const roomName = button.dataset.roomName || roomId || 'that room';
        const rawOriginQ = String(button.dataset.originQ || '').trim();
        const rawOriginR = String(button.dataset.originR || '').trim();
        const originQ = rawOriginQ !== '' ? Number(rawOriginQ) : null;
        const originR = rawOriginR !== '' ? Number(rawOriginR) : null;
        const mapId = String(button.dataset.mapId || '').trim();
        const dungeonLevelId = String(button.dataset.dungeonLevelId || '').trim();
        this.appendChatLine('System', `Navigating to ${roomName}.`, 'system');

        const runtimeContext = context.runtimeContext || {};
        const currentRoomId = String(runtimeContext.roomId || hexmap?.resolveActiveRoomId?.() || '').trim();
        if (currentRoomId) {
          const requestId = `navigation-${Date.now()}-${roomId || 'room'}`;
          const campaignId = Number(runtimeContext.campaignId || hexmap?.resolveCampaignId?.() || 0) || null;
          const characterId = Number(context.characterId || runtimeContext.characterId || 0) || null;
          const target = this.buildChatRenderTarget({
            view: 'room',
            channelKey: 'room',
            context: {
              campaignId,
              roomId: currentRoomId,
              characterId,
            },
          });
          pendingNavigationRequest = this.buildPendingChatRequest(requestId, 'System', '', currentRoomId, {
            includePlayer: false,
            includePlaceholder: true,
            placeholderSpeaker: 'System',
            placeholderType: 'system',
            placeholderText: '⏳ Server response pending...',
            target,
          });
        }

        this.appendChatLine(
          'System',
          `Navigation clicked: ${roomName}${mapId ? ` [${mapId}]` : ''}${dungeonLevelId ? ` (${dungeonLevelId})` : ''}.`,
          'system'
        );

        if (!hexmap || !roomId) {
          return;
        }

        const currentMapId = String(hexmap?.dungeonData?.map_id || hexmap?.launchContext?.map_id || this.stateManager?.get?.('mapId') || '').trim();
        let changed = false;
        if (Number.isFinite(originQ) && Number.isFinite(originR)) {
          this.appendChatLine('System', `Resolving navigation through the current hex route to ${roomName}.`, 'system');
          changed = Boolean(hexmap.tryTransitionAtHex?.(originQ, originR));
        } else if (hexmap?.getVisualRooms?.()?.[roomId] && (!mapId || !currentMapId || mapId === currentMapId)) {
          this.appendChatLine('System', `Navigating to visited room ${roomName}.`, 'system');
          changed = Boolean(hexmap.navigateToVisitedRoom?.(roomId));
        } else if (mapId && typeof this.navigateToDungeonContext === 'function') {
          this.appendChatLine('System', `Switching to dungeon context for ${roomName}.`, 'system');
          this.navigateToDungeonContext({
            map_id: mapId,
            dungeon_level_id: dungeonLevelId,
            room_id: roomId,
            next_room_id: '',
          });
          changed = true;
        }
        if (!changed) {
          this.appendChatLine('System', 'That destination is not navigable right now.', 'system');
          return;
        }

        this.refreshActionRail();
      } finally {
        if (pendingNavigationRequest) {
          this.settlePendingChatRequest(pendingNavigationRequest, { removePlayer: false });
        }
        this.endActionRailRequest(button);
      }
    }

    async executeDirectConsumable(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
      const context = this.getActionRailContext();
      const hexmap = context.hexmap;
      const items = extractConsumableItems(context.state?.inventory || {}, context.state?.equipment || []);
      const item = items.find((entry) => String(entry.id || entry.item_id || entry.name || '') === String(button.dataset.itemId || ''));

      if (!hexmap || !context.characterId || !item) {
        return;
      }

      const actionCost = getActionRailCost(button.dataset.actionCost, 1);
      const itemLabel = item.name || 'consumable';

      if (context.encounterActive && context.actor) {
        const response = await hexmap.performCombatAction({
          actorId: context.actor.id,
          actionType: 'consume_item',
          actionCost,
          characterId: context.characterId,
          item,
        });
        if (response) {
          this.appendChatLine('System', response.action_result?.summary || `${context.actorLabel} uses ${itemLabel}.`, 'system');
          hexmap.loadCharacterFromApi(context.characterId);
        }
        return;
      }

      const runtimeContext = context.runtimeContext || {};
      const response = await fetch(`/api/character/${context.characterId}/inventory`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'include',
        body: JSON.stringify({
          action: 'consume',
          item,
          campaignId: runtimeContext.campaignId || null,
          instanceId: runtimeContext.instanceId || null,
        }),
      });
      const data = await response.json();
      if (!response.ok || !data.success) {
        this.appendChatLine('System', data.error || `Unable to use ${itemLabel}.`, 'system');
        return;
      }

      this.appendChatLine('System', data.actionSummary || `${context.actorLabel} uses ${itemLabel}.`, 'system');
      hexmap.loadCharacterFromApi(context.characterId);
      } finally {
        this.endActionRailRequest(button);
      }
    }

    async executeDirectSkill(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
      const context = this.getActionRailContext();
      const skillName = String(button.dataset.skillName || '').replace(/_/g, ' ');
      const skillModifier = Number(button.dataset.skillModifier || 0);
      const label = `${skillName}${Number.isFinite(skillModifier) ? ` (${skillModifier >= 0 ? '+' : ''}${skillModifier})` : ''}`;

      if (context.encounterActive && context.actor && context.hexmap) {
        const response = await context.hexmap.performCombatAction({
          actorId: context.actor.id,
          actionType: 'skill',
          actionCost: 1,
          skillName,
          skillModifier,
        });
        if (response) {
          this.appendChatLine('System', response.action_result?.summary || `${context.actorLabel} uses ${label}.`, 'system');
        }
        return;
      }

      const runtimeContext = context.runtimeContext || {};
      const response = await fetch(`/api/character/${context.characterId}/actions`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'include',
        body: JSON.stringify({
          actionType: 'skill',
          actionName: skillName,
          summary: `${context.actorLabel} uses ${label}.`,
          source: 'action_rail',
          payload: {
            skillName,
            skillModifier,
          },
          campaignId: runtimeContext.campaignId || null,
          instanceId: runtimeContext.instanceId || null,
        }),
      });
      const data = await response.json();
      if (!response.ok || !data.success) {
        this.appendChatLine('System', data.error || `Unable to use ${label}.`, 'system');
        return;
      }

      this.appendChatLine('System', data.action?.summary || `${context.actorLabel} uses ${label}.`, 'system');
      context.hexmap?.loadCharacterFromApi(context.characterId);
      } finally {
        this.endActionRailRequest(button);
      }
    }

    async executeDirectFeat(button) {
      if (!this.beginActionRailRequest(button)) {
        return;
      }

      try {
      const context = this.getActionRailContext();
      const featName = button.dataset.featName || 'feat action';
      const actionCost = getActionRailCost(button.dataset.actionCost, 1);

      if (context.encounterActive && context.actor && context.hexmap) {
        const response = await context.hexmap.performCombatAction({
          actorId: context.actor.id,
          actionType: 'feat',
          actionCost,
          featId: button.dataset.featId || '',
          featName,
        });
        if (response) {
          this.appendChatLine('System', response.action_result?.summary || `${context.actorLabel} uses ${featName}.`, 'system');
        }
        return;
      }

      const runtimeContext = context.runtimeContext || {};
      const response = await fetch(`/api/character/${context.characterId}/actions`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'include',
        body: JSON.stringify({
          actionType: 'feat',
          actionName: featName,
          summary: `${context.actorLabel} uses ${featName}.`,
          source: 'action_rail',
          payload: {
            featId: button.dataset.featId || '',
            featName,
            actionCost,
          },
          campaignId: runtimeContext.campaignId || null,
          instanceId: runtimeContext.instanceId || null,
        }),
      });
      const data = await response.json();
      if (!response.ok || !data.success) {
        this.appendChatLine('System', data.error || `Unable to use ${featName}.`, 'system');
        return;
      }

      this.appendChatLine('System', data.action?.summary || `${context.actorLabel} uses ${featName}.`, 'system');
      context.hexmap?.loadCharacterFromApi(context.characterId);
      } finally {
        this.endActionRailRequest(button);
      }
    }

    formatRoomViewMeta(room) {
      if (!room || typeof room !== 'object') {
        return 'Waiting for room context...';
      }

      return [
        room.room_type ? String(room.room_type).replace(/_/g, ' ') : '',
        room.size_category ? String(room.size_category).replace(/_/g, ' ') : '',
        room.terrain ? String(room.terrain).replace(/_/g, ' ') : '',
        room.lighting ? `lighting: ${String(room.lighting).replace(/_/g, ' ')}` : '',
      ].filter(Boolean).join(' • ') || 'Current room scene';
    }

    formatPortraitsMeta(room, entryCount = 0) {
      const summary = entryCount > 0
        ? `${entryCount} room portrait${entryCount === 1 ? '' : 's'}`
        : 'Portraits for PCs and NPCs in the active room.';
      if (!room || typeof room !== 'object') {
        return summary;
      }

      return [
        summary,
        room.room_type ? String(room.room_type).replace(/_/g, ' ') : '',
        room.size_category ? String(room.size_category).replace(/_/g, ' ') : '',
      ].filter(Boolean).join(' • ');
    }

    updateRoomViewPanel(room, state = {}) {
      const {
        statusLabel = 'Idle',
        placeholderText = 'Room transition imagery will appear here.',
        entries = [],
        preserveChatBackground = false,
      } = state;

      if (this.elements.roomViewName) {
        this.elements.roomViewName.textContent = room?.name || 'Current room';
      }
      if (this.elements.roomViewMeta) {
        this.elements.roomViewMeta.textContent = this.formatRoomViewMeta(room);
      }
      if (this.elements.roomViewStatus) {
        this.elements.roomViewStatus.textContent = statusLabel;
      }
      if (this.elements.roomViewPlaceholderText) {
        this.elements.roomViewPlaceholderText.textContent = placeholderText;
      }

      if (this.elements.roomViewGallery) {
        this.elements.roomViewGallery.innerHTML = '';
        this.elements.roomViewGallery.hidden = entries.length === 0;
        entries.forEach((entry) => {
          const card = this.buildRoomViewCard(entry, room);
          if (card) {
            this.elements.roomViewGallery.appendChild(card);
          }
        });
      }
      if (this.elements.roomViewPlaceholder) {
        this.elements.roomViewPlaceholder.hidden = entries.length > 0;
      }

      const sceneImageSrc = this.resolveRoomViewImageSrc(entries);
      if (sceneImageSrc || !preserveChatBackground) {
        this.setChatPanelSceneBackground(sceneImageSrc, room);
      }
    }

    resolveRoomViewImageSrc(entries = []) {
      if (!Array.isArray(entries)) {
        return '';
      }
      const firstImageEntry = entries.find((entry) => entry?.entry_type === 'establishing' && Boolean(entry?.image?.url || entry?.image?.data_uri))
        || entries.find((entry) => Boolean(entry?.image?.url || entry?.image?.data_uri));
      return firstImageEntry?.image?.url || firstImageEntry?.image?.data_uri || '';
    }

    setChatPanelSceneBackground(imageSrc = '', room = null) {
      const chatShell = this.elements.chatShell;
      if (!chatShell) {
        return;
      }

      const normalizedImageSrc = typeof imageSrc === 'string' ? imageSrc.trim() : '';
      if (!normalizedImageSrc) {
        chatShell.style.removeProperty('--chat-scene-image');
        chatShell.style.removeProperty('background-image');
        chatShell.style.removeProperty('background-position');
        chatShell.style.removeProperty('background-size');
        chatShell.style.removeProperty('background-repeat');
        chatShell.dataset.sceneReady = 'false';
        chatShell.removeAttribute('data-scene-room');
        return;
      }

      chatShell.style.setProperty('--chat-scene-image', `url(${JSON.stringify(normalizedImageSrc)})`);
      chatShell.style.backgroundImage = `linear-gradient(180deg, rgba(6, 10, 18, 0.22) 0%, rgba(6, 10, 18, 0.54) 55%, rgba(6, 10, 18, 0.72) 100%), url(${JSON.stringify(normalizedImageSrc)})`;
      chatShell.style.backgroundPosition = 'center';
      chatShell.style.backgroundSize = 'cover';
      chatShell.style.backgroundRepeat = 'no-repeat';
      chatShell.dataset.sceneReady = 'true';
      if (room?.name) {
        chatShell.dataset.sceneRoom = String(room.name);
      } else {
        chatShell.removeAttribute('data-scene-room');
      }
    }

    buildRoomPortraitEntries(roomId = null) {
      const hexmap = this.stateManager?.hexmap || null;
      const resolvedRoomId = roomId || hexmap?.resolveActiveRoomId?.() || null;
      if (!resolvedRoomId) {
        return [];
      }

      const canonicalOccupants = typeof hexmap?.getVisualOccupants === 'function'
        ? hexmap.getVisualOccupants()
        : [];
      const roomOccupants = canonicalOccupants.filter((occupant) => {
        if (String(occupant?.room_id || '') !== resolvedRoomId) {
          return false;
        }
        const rawType = String(occupant?.occupant_type || '').trim().toLowerCase();
        if (!['npc', 'player_character', 'player'].includes(rawType) && occupant?.is_party !== true) {
          return false;
        }
        return hexmap?.isVisualOccupantVisible?.(occupant) !== false;
      });

      if (roomOccupants.length === 0) {
        return [];
      }

      const entries = [];
      const seen = new Set();
      roomOccupants.forEach((occupant) => {
        const entityId = String(occupant?.occupant_id || '').trim();
        if (!entityId || seen.has(entityId)) {
          return;
        }
        seen.add(entityId);

        const contentId = String(occupant?.content_id || '').trim();
        const objectDefinition = contentId ? hexmap?.getObjectDefinition?.(contentId) : null;
        const portraitSpriteId = contentId ? `portrait_${contentId}` : null;
        const fallbackPortraitSpriteId = typeof objectDefinition?.visual?.sprite_id === 'string'
          && objectDefinition.visual.sprite_id.startsWith('portrait_')
          ? objectDefinition.visual.sprite_id
          : null;
        const portraitUrl = occupant?.presentation?.portrait_url
          || (portraitSpriteId ? hexmap?.spriteService?.getCachedUrl?.(portraitSpriteId) : null)
          || (fallbackPortraitSpriteId ? hexmap?.spriteService?.getCachedUrl?.(fallbackPortraitSpriteId) : null)
          || null;
        const name = String(occupant?.label || objectDefinition?.label || contentId || 'Unknown').trim();
        const rawType = String(occupant?.occupant_type || '').trim().toLowerCase();
        const kind = rawType === 'npc' ? 'NPC' : 'PC';
        const summary = String(occupant?.presentation?.role || objectDefinition?.description || '').trim();

        entries.push({
          entityId,
          name,
          kind,
          portraitUrl,
          summary,
        });
      });

      entries.sort((a, b) => {
        if (a.kind !== b.kind) {
          return a.kind === 'PC' ? -1 : 1;
        }
        return a.name.localeCompare(b.name);
      });
      return entries;
    }

    buildRoomPortraitCard(entry = {}) {
      const card = document.createElement('article');
      card.className = 'npc-portrait-card';

      const frame = document.createElement('div');
      frame.className = 'npc-portrait-card__frame';
      if (entry.portraitUrl) {
        const image = document.createElement('img');
        image.className = 'npc-portrait-card__image';
        image.src = entry.portraitUrl;
        image.alt = `${entry.name || 'Room occupant'} portrait`;
        frame.appendChild(image);
      } else {
        const placeholder = document.createElement('div');
        placeholder.className = 'npc-portrait-card__placeholder';
        placeholder.textContent = String(entry.name || '?').trim().charAt(0).toUpperCase() || '?';
        frame.appendChild(placeholder);
      }

      const name = document.createElement('h4');
      name.className = 'npc-portrait-card__name';
      name.textContent = entry.name || 'Unknown';

      const meta = document.createElement('p');
      meta.className = 'npc-portrait-card__meta';
      meta.textContent = entry.kind || 'Room occupant';

      const summary = document.createElement('p');
      summary.className = 'npc-portrait-card__summary';
      summary.textContent = entry.summary || 'No additional summary available.';

      card.append(frame, name, meta, summary);
      return card;
    }

    loadRoomPortraitsPanel(roomId = null) {
      if (!this.elements.npcPortraitsPanel) {
        return;
      }

      const hexmap = this.stateManager?.hexmap || null;
      const resolvedRoomId = roomId || hexmap?.resolveActiveRoomId?.() || null;
      const visualRooms = typeof hexmap?.getVisualRooms === 'function' ? hexmap.getVisualRooms() : {};
      const room = resolvedRoomId
        ? visualRooms[resolvedRoomId] || null
        : hexmap?.getActiveRoomData?.() || null;
      const entries = this.buildRoomPortraitEntries(resolvedRoomId);

      if (this.elements.npcPortraitsName) {
        this.elements.npcPortraitsName.textContent = room?.name || 'Current room';
      }
      if (this.elements.npcPortraitsMeta) {
        this.elements.npcPortraitsMeta.textContent = this.formatPortraitsMeta(room, entries.length);
      }
      if (this.elements.npcPortraitsStatus) {
        this.elements.npcPortraitsStatus.textContent = entries.length > 0 ? `${entries.length} Loaded` : 'Unavailable';
      }
      if (this.elements.npcPortraitsPlaceholderText) {
        this.elements.npcPortraitsPlaceholderText.textContent = entries.length > 0
          ? ''
          : 'No PC or NPC portraits are available for the active room yet.';
      }
      if (this.elements.npcPortraitsGrid) {
        this.elements.npcPortraitsGrid.innerHTML = '';
        this.elements.npcPortraitsGrid.hidden = entries.length === 0;
        entries.forEach((entry) => {
          this.elements.npcPortraitsGrid.appendChild(this.buildRoomPortraitCard(entry));
        });
      }
      if (this.elements.npcPortraitsPlaceholder) {
        this.elements.npcPortraitsPlaceholder.hidden = entries.length > 0;
      }
    }

    activateGameShellTab(tabId) {
      const requestedTab = typeof tabId === 'string' ? tabId.trim() : '';
      if (!requestedTab) {
        return;
      }

      const shell = document.querySelector('[data-game-shell]');
      if (!shell) {
        return;
      }

      const matched = Array.from(shell.querySelectorAll('[data-game-tab]'))
        .some((tab) => tab.dataset.gameTab === requestedTab);
      if (!matched) {
        return;
      }

      shell.dispatchEvent(new CustomEvent('dungeoncrawler:activate-tab', {
        detail: { tabId: requestedTab },
      }));
    }

    buildRoomViewCard(entry, room) {
      const template = this.elements.roomViewCardTemplate;
      const imageSrc = entry?.image?.url || entry?.image?.data_uri || '';
      if (!template || !imageSrc) {
        return null;
      }

      const fragment = template.content?.cloneNode(true);
      if (!fragment) {
        return null;
      }

      const article = fragment.querySelector('.room-view-card');
      const eyebrow = fragment.querySelector('.room-view-card__eyebrow');
      const title = fragment.querySelector('.room-view-card__title');
      const status = fragment.querySelector('.room-view-card__status');
      const image = fragment.querySelector('.room-view-card__image');

      if (eyebrow) {
        eyebrow.textContent = entry?.message_window?.label || 'Scene snapshot';
      }
      if (title) {
        title.textContent = entry?.title || room?.name || 'Generated Scene';
      }
      if (status) {
        status.textContent = entry?.mode === 'cache' ? 'Cached' : 'Generated';
      }
      if (image) {
        image.src = imageSrc;
        image.alt = entry?.title
          ? `${entry.title} for ${room?.name || 'current room'}`
          : 'Generated room scene';
      }

      return article;
    }

    buildRoomViewCacheKey(campaignId, roomId) {
      if (!campaignId || !roomId) {
        return '';
      }
      return ['room-view', campaignId, roomId].join(':');
    }

    getCachedRoomViewPayload(cacheKey) {
      if (!cacheKey) {
        return null;
      }
      const entry = this.roomViewCache.get(cacheKey);
      if (!entry) {
        return null;
      }
      const ttlMs = Number.isFinite(entry.ttlMs) ? entry.ttlMs : this.roomViewCacheTtlMs;
      if ((Date.now() - entry.storedAt) >= ttlMs) {
        this.roomViewCache.delete(cacheKey);
        return null;
      }
      return entry.payload || null;
    }

    resolveRoomViewCacheTtlMs(payload) {
      const status = String(payload?.status || '').toLowerCase();
      return status === 'pending'
        ? this.roomViewPendingCacheTtlMs
        : this.roomViewCacheTtlMs;
    }

    setCachedRoomViewPayload(cacheKey, payload) {
      if (!cacheKey) {
        return payload;
      }
      const ttlMs = this.resolveRoomViewCacheTtlMs(payload);
      this.roomViewCache.set(cacheKey, {
        storedAt: Date.now(),
        ttlMs,
        payload,
      });
      return payload;
    }

    clearRoomViewRetry() {
      if (this.roomViewRetryTimer) {
        window.clearTimeout(this.roomViewRetryTimer);
        this.roomViewRetryTimer = null;
      }
    }

    getRoomViewRetryDeadline(viewKey) {
      const now = Date.now();
      if (!this.roomViewRetryStartedAt.has(viewKey)) {
        this.roomViewRetryStartedAt.set(viewKey, now);
      }
      return Number(this.roomViewRetryStartedAt.get(viewKey) || now) + this.roomViewRetryWindowMs;
    }

    clearRoomViewRetryWindow(viewKey) {
      if (viewKey) {
        this.roomViewRetryStartedAt.delete(viewKey);
      }
    }

    getRoomViewRetryRemainingSeconds(viewKey) {
      const remainingMs = Math.max(0, this.getRoomViewRetryDeadline(viewKey) - Date.now());
      return Math.max(1, Math.ceil(remainingMs / 1000));
    }

    scheduleRoomViewRetry(roomId, viewKey) {
      this.clearRoomViewRetry();
      this.roomViewRetryTimer = window.setTimeout(() => {
        this.roomViewRetryTimer = null;
        if (this.lastRoomViewKey !== viewKey) {
          return;
        }
        this.loadActiveRoomView(roomId, {
          force: true,
          preserveExisting: true,
        });
      }, this.roomViewRetryDelayMs);
    }

    async fetchRoomViewPayload(campaignId, roomId, options = {}) {
      const { force = false } = options;
      const cacheKey = this.buildRoomViewCacheKey(campaignId, roomId);
      if (this.roomViewInflight.has(cacheKey)) {
        return this.roomViewInflight.get(cacheKey);
      }

      const cacheEntry = cacheKey ? this.roomViewCache.get(cacheKey) : null;
      const cacheAgeMs = cacheEntry ? (Date.now() - cacheEntry.storedAt) : Number.POSITIVE_INFINITY;
      const cacheTtlMs = cacheEntry && Number.isFinite(cacheEntry.ttlMs)
        ? cacheEntry.ttlMs
        : this.roomViewCacheTtlMs;
      if (cacheEntry && cacheAgeMs < cacheTtlMs) {
        if (!force || cacheAgeMs < this.roomViewRefreshCooldownMs) {
          return cacheEntry.payload || null;
        }
      }

      const request = (async () => {
        const response = await fetch(`/api/campaign/${campaignId}/room/${encodeURIComponent(roomId)}/view-image`);
        const result = await response.json();
        if (!response.ok || !result?.success || !result?.data) {
          throw new Error(result?.error || 'Room view generation failed.');
        }
        return this.setCachedRoomViewPayload(cacheKey, result.data);
      })();

      this.roomViewInflight.set(cacheKey, request);
      try {
        return await request;
      } finally {
        this.roomViewInflight.delete(cacheKey);
      }
    }

    async loadActiveRoomView(roomId = null, options = {}) {
      if (!this.elements.roomViewPanel) {
        return;
      }

      const force = Boolean(options.force);
      const preserveExisting = Boolean(options.preserveExisting);
      const hexmap = this.stateManager?.hexmap;
      const campaignId = hexmap?.resolveCampaignId?.() || null;
      const resolvedRoomId = roomId || hexmap?.resolveActiveRoomId?.() || null;
      const room = hexmap?.getActiveRoomData?.() || null;

      if (!campaignId || !resolvedRoomId) {
        this.clearRoomViewRetry();
        this.lastRoomViewKey = null;
        this.updateRoomViewPanel(room, {
          statusLabel: 'Unavailable',
          placeholderText: 'Room view images need an active campaign room.',
        });
        return;
      }

      const viewKey = `${campaignId}:${resolvedRoomId}`;
      if (!force
        && this.lastRoomViewKey === viewKey
        && this.elements.roomViewGallery
        && !this.elements.roomViewGallery.hidden
        && this.elements.roomViewGallery.childElementCount > 0) {
        return;
      }

      this.lastRoomViewKey = viewKey;
      const requestToken = ++this.roomViewRequestToken;
      const hasExistingGallery = Boolean(
        preserveExisting
        && this.elements.roomViewGallery
        && !this.elements.roomViewGallery.hidden
        && this.elements.roomViewGallery.childElementCount > 0
      );
      if (hasExistingGallery) {
        if (this.elements.roomViewStatus) {
          this.elements.roomViewStatus.textContent = 'Refreshing';
        }
      } else {
        this.updateRoomViewPanel(room, {
          statusLabel: 'Generating',
          placeholderText: 'Loading the latest room scene gallery...',
          preserveChatBackground: hasExistingGallery,
        });
      }

      try {
        const payload = await this.fetchRoomViewPayload(campaignId, resolvedRoomId, { force });
        if (requestToken !== this.roomViewRequestToken) {
          return;
        }
        const payloadRoom = payload.room || room;
        const entries = Array.isArray(payload.entries) ? payload.entries.filter((entry) => {
          const src = entry?.image?.url || entry?.image?.data_uri || '';
          return Boolean(src);
        }) : [];
        const generationAvailable = payload.available !== false;
        const retryDeadline = this.getRoomViewRetryDeadline(viewKey);
        const retryStillOpen = entries.length === 0 && Date.now() < retryDeadline;
        const statusLabel = entries.length > 0
          ? `${entries.length} Scene${entries.length === 1 ? '' : 's'}`
          : (retryStillOpen ? 'Generating' : 'Unavailable');
        const placeholderText = entries.length > 0
          ? ''
          : (retryStillOpen
            ? `Room scene is not ready yet — retrying automatically for up to ${this.getRoomViewRetryRemainingSeconds(viewKey)} more seconds.`
            : (payload.message || 'No room view image is available yet.'));

        this.updateRoomViewPanel(payloadRoom, {
          statusLabel,
          placeholderText,
          entries,
        });
        if (entries.length > 0) {
          this.clearRoomViewRetryWindow(viewKey);
          this.clearRoomViewRetry();
        } else if (Date.now() < retryDeadline && (generationAvailable || String(payload?.status || '').toLowerCase() === 'pending' || String(payload?.status || '').toLowerCase() === 'unavailable')) {
          this.scheduleRoomViewRetry(resolvedRoomId, viewKey);
        } else {
          this.clearRoomViewRetryWindow(viewKey);
          this.clearRoomViewRetry();
        }
      } catch (error) {
        this.clearRoomViewRetry();
        if (requestToken !== this.roomViewRequestToken) {
          return;
        }
        this.updateRoomViewPanel(room, {
          statusLabel: 'Unavailable',
          placeholderText: error?.message || 'Room view generation failed.',
        });
      }
    }

    /**
     * Bind delegated click/keyboard handlers on the initiative list for party-rail card selection.
     * Called once from constructor; works with dynamically replaced card HTML.
     */
    setupPartyRailHandlers() {
      const list = this.elements.initiativeList;
      if (!list) return;

      list.addEventListener('click', (e) => {
        const card = e.target.closest('.rail-card[data-entity-id]');
        if (!card) return;
        const entityId = card.dataset.entityId;
        const hexmap = this.stateManager?.hexmap;
        if (!hexmap || !entityId) return;
        const entity = hexmap.entityManager?.getEntity(entityId);
        if (entity) hexmap.selectEntity(entity);
      });

      list.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const card = e.target.closest('.rail-card[data-entity-id]');
        if (card) card.click();
      });
    }

    /**
     * Setup collapsible character sheet sections.
     */
    setupCharacterSheetSections() {
      const sectionHeaders = document.querySelectorAll('.character-sheet__section .section-header');
      sectionHeaders.forEach(header => {
        if (header.classList.contains('section-header--static')) return;
        if (header.dataset.bound === 'true') return;
        header.dataset.bound = 'true';

        header.addEventListener('click', () => {
          const section = header.closest('.character-sheet__section');
          const sectionName = header.dataset.section;
          const body = section.querySelector(`.section-body[data-section="${sectionName}"]`);
          const toggle = header.querySelector('.section-toggle');

          if (!body || !toggle) return;

          const isCollapsed = section.classList.contains('collapsed');

          if (isCollapsed) {
            section.classList.remove('collapsed');
            body.style.display = '';
            toggle.textContent = '▾';
          } else {
            section.classList.add('collapsed');
            body.style.display = 'none';
            toggle.textContent = '▸';
          }
        });
      });
    }

    /**
     * Update hovered hex display.
     */
    updateHoveredHex(q, r) {
      if (this.elements.hoveredHex) {
        this.elements.hoveredHex.textContent = q !== null ? `(${q}, ${r})` : 'None';
      }
    }

    /**
     * Update hovered object label display.
     */
    updateHoveredObject(label) {
      if (this.elements.hoveredObject) {
        this.elements.hoveredObject.textContent = label || 'None';
      }
    }

    /**
     * Update selected hex display.
     */
    updateSelectedHex(q, r) {
      if (this.elements.selectedHex) {
        this.elements.selectedHex.textContent = `(${q}, ${r})`;
      }
    }

    /**
     * Update current turn display.
     */
    updateCurrentTurn(name, actions, movement, hasReaction, team = null, isPlayersTurn = false) {
      if (this.elements.currentTurn) {
        const turnLabel = isPlayersTurn ? 'Your turn' : (team ? `${team} turn` : 'Turn');
        const reactionBadge = hasReaction ? '<span class="pill pill-positive">Reaction ready</span>' : '<span class="pill pill-muted">Reaction spent</span>';
        this.elements.currentTurn.innerHTML = `
          <div class="turn-name">${name}</div>
          <div class="turn-sub">
            <span class="pill pill-strong">${turnLabel}</span>
            ${reactionBadge}
          </div>`;
      }

      if (this.elements.turnOwner) {
        this.elements.turnOwner.textContent = isPlayersTurn ? 'Your turn' : (team ? `${team} turn` : 'Awaiting combat');
      }

      const maxActions = actions ? actions.maxActions + (actions.actionBonus || 0) : null;
      if (this.elements.turnActionSummary) {
        const remaining = actions ? `${actions.actionsRemaining}/${maxActions} actions` : 'Actions: -';
        this.elements.turnActionSummary.textContent = remaining;
      }

      if (this.elements.turnMoveSummary) {
        const moveText = movement && Number.isFinite(movement.movementRemaining)
          ? `${movement.movementRemaining} ft left`
          : 'Movement: -';
        this.elements.turnMoveSummary.textContent = moveText;
      }

      if (this.elements.turnReaction) {
        this.elements.turnReaction.textContent = hasReaction ? 'Reaction ready' : 'Reaction spent';
        this.elements.turnReaction.classList.toggle('pill-positive', !!hasReaction);
        this.elements.turnReaction.classList.toggle('pill-muted', !hasReaction);
      }

      if (this.elements.turnActionChips) {
        const canAct = actions ? actions.actionsRemaining > 0 : false;
        const moveLeft = movement ? movement.movementRemaining > 0 : false;
        this.elements.turnActionChips.innerHTML = `
          <span class="chip ${moveLeft ? 'chip-live' : 'chip-dim'}">Navigate</span>
          <span class="chip ${canAct ? 'chip-live' : 'chip-dim'}">Strike</span>
          <span class="chip ${canAct ? 'chip-live' : 'chip-dim'}">Search</span>
          <span class="chip chip-live">Talk</span>
          <span class="chip chip-end">End Turn</span>`;
      }

      if (this.elements.actionInstruction) {
        if (!isPlayersTurn) {
          this.elements.actionInstruction.textContent = 'Watching enemy turn...';
        } else if (actions && actions.actionsRemaining > 0) {
          this.elements.actionInstruction.textContent = 'Select a hostile target to attack or click a blue hex to navigate.';
        } else if (movement && movement.movementRemaining > 0) {
          this.elements.actionInstruction.textContent = 'Navigate to a blue hex, then end turn.';
        } else {
          this.elements.actionInstruction.textContent = 'No actions left — end your turn.';
        }
      }

      this.renderActionButtons(actions, movement, isPlayersTurn);
    }

    /**
     * Update action mode buttons and instruction text.
     */
    updateActionMode(mode, { canAct = false, canInteract = false, moveLeft = 0, isPlayersTurn = false } = {}) {
      const { actionMoveBtn, actionAttackBtn, actionInteractBtn, actionInstruction } = this.elements;

      const setActive = (btn, active) => {
        if (!btn) return;
        btn.classList.toggle('btn-active', !!active);
      };

      setActive(actionMoveBtn, mode === 'move');
      setActive(actionAttackBtn, mode === 'attack');
      setActive(actionInteractBtn, mode === 'search');

      if (actionMoveBtn) {
        actionMoveBtn.title = isPlayersTurn
          ? (moveLeft > 0 ? `${moveLeft} ft remaining` : 'No movement left')
          : 'Not your turn';
      }
      if (actionAttackBtn) {
        actionAttackBtn.title = isPlayersTurn
          ? (canAct ? 'Click an enemy to attack' : 'No actions remaining')
          : 'Not your turn';
      }
      if (actionInteractBtn) {
        actionInteractBtn.title = isPlayersTurn
          ? (canInteract ? 'Search the room for clues, hidden objects, hazards, and sensory details' : 'No search actions available')
          : 'Not your turn';
      }

      if (actionInstruction) {
        if (!isPlayersTurn) {
          actionInstruction.textContent = 'Watching enemy turn...';
        } else if (mode === 'move') {
          actionInstruction.textContent = moveLeft > 0 ? `Click a blue hex to navigate (${moveLeft} ft left).` : 'No movement left; switch to attack or end turn.';
        } else if (mode === 'search') {
          actionInstruction.textContent = canInteract ? 'Search runs a room-level Perception check for new details.' : 'No search actions remaining; attack, move, or end turn.';
        } else {
          actionInstruction.textContent = canAct ? 'Select a hostile target to attack.' : 'No actions remaining; move or end turn.';
        }
      }
    }

    renderActionButtons(actions, movement, isPlayersTurn) {
      const { actionMoveBtn, actionAttackBtn, actionInteractBtn, actionTalkBtn, endTurnBtn } = this.elements;
      const maxActions = actions ? actions.maxActions + (actions.actionBonus || 0) : null;
      const actionsRemaining = actions ? actions.actionsRemaining : 0;
      const actionRailContext = this.getActionRailContext?.() || null;
      const canSearchExplorationRoom = Boolean(
        actionRailContext
        && !actionRailContext.encounterActive
        && actionRailContext.actorRef
        && !actionRailContext.automationState?.active
      );
      const canAct = !!(isPlayersTurn && actions && actions.canAct !== false && actionsRemaining > 0);
      const canMove = !!(isPlayersTurn && movement && Number.isFinite(movement.movementRemaining) && movement.movementRemaining > 0);
      const canInteract = canAct || canSearchExplorationRoom;

      const applyDisabledState = (button, disabled) => {
        if (!button) {
          return;
        }
        button.classList.toggle('btn-disabled', !!disabled);
        button.disabled = !!disabled;
        button.setAttribute('aria-disabled', disabled ? 'true' : 'false');
      };

      if (actionMoveBtn) {
        const moveLabel = movement && Number.isFinite(movement.movementRemaining)
          ? `Navigate (${movement.movementRemaining} ft)`
          : 'Navigate';
        actionMoveBtn.textContent = moveLabel;
        applyDisabledState(actionMoveBtn, !canMove);
      }

      if (actionAttackBtn) {
        const attackLabel = maxActions !== null
          ? `Attack (${actionsRemaining}/${maxActions})`
          : 'Attack';
        actionAttackBtn.textContent = attackLabel;
        applyDisabledState(actionAttackBtn, !canAct);
      }

      if (actionInteractBtn) {
        actionInteractBtn.textContent = maxActions !== null
          ? `Search (${actionsRemaining}/${maxActions})`
          : 'Search';
        applyDisabledState(actionInteractBtn, !canInteract);
      }

      if (actionTalkBtn) {
        actionTalkBtn.textContent = 'Talk (Free)';
        applyDisabledState(actionTalkBtn, !isPlayersTurn && !canSearchExplorationRoom);
      }

      if (endTurnBtn) {
        applyDisabledState(endTurnBtn, !isPlayersTurn);
      }

      this.refreshActionRail();
    }

    /**
     * Update round display.
     */
    updateRound(roundNumber) {
      if (this.elements.currentRound) {
        this.elements.currentRound.textContent = `Round ${roundNumber}`;
      }
    }

    /**
     * Update initiative tracker with rich party-rail participant cards.
     * Each card shows: initiative badge, name, team badge, HP bar, and (for the
     * active combatant) action-pip state.  Enemy HP is shown as a coloured state
     * bar only; player-team HP is shown with exact values.
     * Clicking a card selects the corresponding entity on the board.
     */
    updateInitiativeTracker(initiativeOrder) {
      if (!this.elements.initiativeList) return;

      const resolveBooleanFlag = (value) => {
        if (typeof value === 'boolean') return value;
        if (typeof value === 'number') return value > 0;
        const normalized = String(value ?? '').trim().toLowerCase();
        if (!normalized) return false;
        if (['1', 'true', 'yes', 'y'].includes(normalized)) return true;
        if (['0', 'false', 'no', 'n', 'null', 'undefined'].includes(normalized)) return false;
        return Boolean(value);
      };

      let html = '';
      initiativeOrder.forEach((data) => {
        const combat = data.entity?.getComponent('CombatComponent');
        const stats = data.entity?.getComponent('StatsComponent');
        const actions = data.entity?.getComponent('ActionsComponent');
        const team = combat?.team || 'neutral';
        const teamLabels = { player: 'Player', enemy: 'Enemy', ally: 'Ally', neutral: 'NPC' };
        const teamLabel = teamLabels[team] || team;

        // HP bar — exact values only for player team (AC-004 visibility rule)
        let hpHtml = '';
        if (stats && stats.maxHp > 0) {
          const pct = Math.max(0, Math.min(100, Math.round((stats.currentHp / stats.maxHp) * 100)));
          let hpStateClass = 'hp-bar--healthy';
          if (pct <= 0) hpStateClass = 'hp-bar--defeated';
          else if (pct <= 25) hpStateClass = 'hp-bar--critical';
          else if (pct <= 50) hpStateClass = 'hp-bar--bloodied';
          const hpLabel = team === 'player' ? `${stats.currentHp}/${stats.maxHp}` : '';
          hpHtml = `<div class="rail-card__hp-wrap" title="${hpLabel || 'HP status'}">
              <div class="rail-card__hp-track"><div class="rail-card__hp-bar ${hpStateClass}" style="width:${pct}%"></div></div>
              ${hpLabel ? `<span class="rail-card__hp-label">${hpLabel}</span>` : ''}
            </div>`;
        }

        // Action pips — only shown on active combatant (AC-001 compact status cues)
        let actionsHtml = '';
        if (resolveBooleanFlag(data.isCurrent) && actions) {
          const maxA = actions.maxActions || 3;
          let pips = '';
          for (let i = 0; i < maxA; i++) {
            const spent = i >= actions.actionsRemaining;
            pips += `<span class="rail-card__pip ${spent ? 'pip--spent' : 'pip--ready'}" title="${spent ? 'Action spent' : 'Action ready'}"></span>`;
          }
          const rxClass = actions.hasReaction ? 'pip--reaction-ready' : 'pip--reaction-spent';
          pips += `<span class="rail-card__pip rail-card__pip--reaction ${rxClass}" title="${actions.hasReaction ? 'Reaction ready' : 'Reaction spent'}">R</span>`;
          actionsHtml = `<div class="rail-card__actions">${pips}</div>`;
        }

        const isCurrent = resolveBooleanFlag(data.isCurrent);
        const isDefeated = resolveBooleanFlag(data.isDefeated);
        const activeClass = isCurrent ? 'rail-card--active' : '';
        const defeatedClass = isDefeated ? 'rail-card--defeated' : '';
        html += `<div class="initiative-item rail-card ${activeClass} ${defeatedClass}" data-entity-id="${data.entityId}" role="button" tabindex="0" aria-label="${data.name}${isCurrent ? ' — active turn' : ''}">
            <div class="rail-card__header">
              <span class="rail-card__init">${data.initiative}</span>
              <span class="rail-card__name">${data.name}</span>
              <span class="rail-card__team-badge rail-card__team--${team}">${teamLabel}</span>
            </div>
            ${hpHtml}
            ${actionsHtml}
          </div>`;
      });
      this.elements.initiativeList.innerHTML = html;
    }

    /**
     * Update combat controls visibility.
     */
    updateCombatControls(combatState) {
      const isInactive = (combatState === CombatState.INACTIVE || combatState === CombatState.ENDED);

      if (this.elements.startCombatBtn) {
        this.elements.startCombatBtn.style.display = isInactive ? 'inline-block' : 'none';
      }
      if (this.elements.endTurnBtn) {
        this.elements.endTurnBtn.style.display = isInactive ? 'none' : 'inline-block';
      }
      if (this.elements.endCombatBtn) {
        this.elements.endCombatBtn.style.display = isInactive ? 'none' : 'inline-block';
      }
      if (this.elements.initiativeTracker) {
        this.elements.initiativeTracker.style.display = isInactive ? 'none' : 'block';
      }

      if (this.elements.turnHud) {
        this.elements.turnHud.classList.toggle('hud-inactive', isInactive);
      }
      if (this.elements.turnOwner) {
        this.elements.turnOwner.textContent = isInactive ? 'No active combat' : 'Active encounter';
      }

      this.refreshActionRail();
    }

    /**
     * Show entity info panel.
     */
    showEntityInfo(entity) {
      if (!this.elements.entityInfoPanel) return;

      this.elements.entityInfoPanel.classList.remove('dc-is-hidden');
      this.elements.entityInfoPanel.style.display = 'block';
      this.elements.entityInfoPanel.setAttribute('aria-hidden', 'false');

      const hexmap = this.stateManager?.hexmap || null;
      const identity = entity.getComponent('IdentityComponent');
      const stats = entity.getComponent('StatsComponent');
      const combat = entity.getComponent('CombatComponent');
      const actions = entity.getComponent('ActionsComponent');
      const movement = entity.getComponent('MovementComponent');
      const render = entity.getComponent('RenderComponent');
      const metadata = entity?.dcStatePayload?.metadata || {};
      const contentId = entity?.dcContentId || entity?.entity_ref?.content_id || null;
      const objectDefinition = hexmap?.getObjectDefinition?.(contentId) || null;
      const spriteId = metadata.sprite_id || objectDefinition?.visual?.sprite_id || render?.spriteKey || null;
      const imageUrl = metadata.portrait_url || metadata.portrait || (spriteId ? hexmap?.spriteService?.getCachedUrl?.(spriteId) : null) || null;
      const displayType = objectDefinition?.category || identity?.entityType || '-';
      const teamLabel = combat?.team || metadata.team || '-';
      const description = metadata.description || objectDefinition?.description || metadata.item_description || '';
      const movementValue = Number.isFinite(movement?.movementRemaining)
        ? `${movement.movementRemaining} ft`
        : (Number.isFinite(movement?.speed) ? `${movement.speed} ft` : (Number.isFinite(metadata?.movement_speed) ? `${metadata.movement_speed} ft` : '-'));
      const knownSummary = [
        metadata.role,
        metadata.item_name,
        objectDefinition?.label && objectDefinition?.label !== identity?.name ? objectDefinition.label : null,
        displayType && displayType !== identity?.entityType ? displayType : null,
      ].filter(Boolean)[0] || 'Known details';
      const knownDetails = [];

      if (teamLabel && teamLabel !== '-') {
        knownDetails.push(`Team: ${teamLabel}`);
      }
      if (objectDefinition?.category) {
        knownDetails.push(`Category: ${objectDefinition.category}`);
      }
      if (metadata.role) {
        knownDetails.push(`Role: ${metadata.role}`);
      }
      if (metadata.collectible === true) {
        knownDetails.push('Collectible');
      }
      if (typeof metadata.movable === 'boolean') {
        knownDetails.push(metadata.movable ? 'Movable' : 'Fixed in place');
      }
      if (typeof metadata.passable === 'boolean') {
        knownDetails.push(metadata.passable ? 'Passable' : 'Blocks movement');
      }
      if (Array.isArray(objectDefinition?.traits) && objectDefinition.traits.length) {
        knownDetails.push(`Traits: ${objectDefinition.traits.join(', ')}`);
      }

      if (this.elements.entityName) {
        this.elements.entityName.textContent = identity?.name || 'Unknown';
      }
      if (this.elements.entityType) {
        this.elements.entityType.textContent = displayType;
      }
      if (this.elements.entityImageWrap && this.elements.entityImage) {
        if (imageUrl) {
          this.elements.entityImage.src = imageUrl;
          this.elements.entityImage.alt = `${identity?.name || 'Entity'} portrait`;
          this.elements.entityImageWrap.classList.remove('dc-is-hidden');
        } else {
          this.elements.entityImage.removeAttribute('src');
          this.elements.entityImage.alt = '';
          this.elements.entityImageWrap.classList.add('dc-is-hidden');
        }
      }
      if (this.elements.entitySummary) {
        this.elements.entitySummary.textContent = knownSummary;
      }
      if (this.elements.entityDescription) {
        this.elements.entityDescription.textContent = description || 'No additional details are known yet.';
      }
      if (this.elements.entityKnownDetails) {
        if (knownDetails.length) {
          this.elements.entityKnownDetails.innerHTML = knownDetails
            .map((detail) => `<li>${detail}</li>`)
            .join('');
        } else {
          this.elements.entityKnownDetails.innerHTML = '<li>No additional details are known yet.</li>';
        }
      }
      if (this.elements.entityTeam) {
        this.elements.entityTeam.textContent = teamLabel;
      }
      if (this.elements.entityHp) {
        this.elements.entityHp.textContent = stats ? `${stats.currentHp}/${stats.maxHp}` : '-';
      }
      if (this.elements.entityAc) {
        this.elements.entityAc.textContent = stats?.ac || '-';
      }
      if (this.elements.entityActions) {
        this.elements.entityActions.textContent = actions ? actions.getActionDisplay?.() || `${actions.actionsRemaining}/${actions.maxActions ?? actions.actionsRemaining} actions` : '-';
      }
      if (this.elements.entityMovement) {
        this.elements.entityMovement.textContent = movementValue;
      }

      // NOTE: Character sheet (character* elements) is only populated by
      // showLaunchCharacter() with the PC's full data.  Do NOT overwrite it
      // here — this method fires for every selected entity including NPCs.
    }

    /**
     * Display character sheet from either legacy launchCharacter or full API state.
     */
    showLaunchCharacter(launchCharacter) {
      if (!launchCharacter || typeof launchCharacter !== 'object') {
        return;
      }

      console.log('showLaunchCharacter received:', launchCharacter);

      // Support both legacy format and new API state format
      const state = launchCharacter.data || launchCharacter;
      const basicInfo = state.basicInfo || {};
      const abilities = state.abilities || {};
      const resources = state.resources || {};
      const defenses = state.defenses || {};
      const conditions = state.conditions || [];
      const skills = collectCharacterSkillEntries(launchCharacter);
      const features = state.features || {};
      const feats = state.feats || []; // Direct feats array from legacy format
      const equipment = state.equipment || [];
      const fallbackCurrency = state.currency || launchCharacter.currency || {
        gp: state.gold || launchCharacter.gold || 0,
        sp: 0,
        cp: 0,
      };
      const inventory = normalizeInventoryState(
        state.inventory || resources.inventory || launchCharacter.inventory || {},
        fallbackCurrency
      );
      const spells = normalizeSpellcastingData(state.spells || launchCharacter.spells || {}, state, launchCharacter);
      const saves = state.saves || defenses.savingThrows || {};
      const featEffects = features.featEffects || {};
      const featActions = flattenTooltipBuckets(state.actions?.availableActions?.feat || featEffects.available_actions || {});
      const featAugments = flattenTooltipBuckets(spells.featAugments || featEffects.spell_augments || {});
      const featSelections = Array.isArray(features.featSelectionGrants) ? features.featSelectionGrants : [];
      const featNotes = Array.isArray(featEffects.notes) ? featEffects.notes : [];
      const featTodoReview = Array.isArray(features.featTodoReview) ? features.featTodoReview : [];
      const featTraining = features.featTraining || {};
      const featConditionalModifiers = features.featConditionalModifiers || {};
      const featRestResources = flattenTooltipBuckets(resources.featResources || {});
      
      // Normalize ability scores (support both short 'str' and long 'strength' keys)
      const normalizeAbilities = (abs) => ({
        strength: abs.strength || abs.str || 10,
        dexterity: abs.dexterity || abs.dex || 10,
        constitution: abs.constitution || abs.con || 10,
        intelligence: abs.intelligence || abs.int || 10,
        wisdom: abs.wisdom || abs.wis || 10,
        charisma: abs.charisma || abs.cha || 10,
      });
      const normalizedAbilities = normalizeAbilities(abilities);
      const firstNonEmptyText = (...values) => {
        for (const value of values) {
          if (typeof value === 'string' && value.trim()) {
            return value.trim();
          }
          if (Array.isArray(value)) {
            const nested = firstNonEmptyText(...value);
            if (nested) {
              return nested;
            }
          }
        }
        return '';
      };

      // Basic info
      const name = basicInfo.name || state.name || launchCharacter.name || 'Selected character';
      const ancestry = basicInfo.ancestry || state.ancestry || launchCharacter.ancestry || '';
      const heritage = state.heritage || launchCharacter.heritage || '';
      const characterClass = basicInfo.class || state.class || launchCharacter.class || '';
      const background = state.background || launchCharacter.background || '';
      const personalityInfo = (state.personality && typeof state.personality === 'object') ? state.personality : {};
      const launchPersonality = (launchCharacter.personality && typeof launchCharacter.personality === 'object') ? launchCharacter.personality : {};
      const personalityText = firstNonEmptyText(
        basicInfo.personality,
        personalityInfo.personality,
        Array.isArray(personalityInfo.traits) ? personalityInfo.traits[0] : '',
        launchPersonality.personality,
        Array.isArray(launchPersonality.traits) ? launchPersonality.traits[0] : '',
        state.personality,
        launchCharacter.personality
      );
      const backstoryText = firstNonEmptyText(
        basicInfo.backstory,
        personalityInfo.backstory,
        launchPersonality.backstory,
        state.backstory,
        launchCharacter.backstory
      );
      const level = Number(basicInfo.level || state.level || launchCharacter.level || 0);
      const speed = Number(state.speed || launchCharacter.speed || 25);
      const characterId = state.characterId || state.id || launchCharacter.characterId || launchCharacter.id || null;
      const sheetCharacterId = state.sheet_character_id || state.character_id || state.characterId || launchCharacter.sheet_character_id || launchCharacter.character_id || launchCharacter.characterId || characterId || null;
      
      // Resources
      const hpCurrent = Number(resources.hitPoints?.current ?? state.hp_current ?? launchCharacter.hp_current ?? 0);
      const hpMax = Number(resources.hitPoints?.max ?? state.hp_max ?? launchCharacter.hp_max ?? 0);
      const heroCurrent = Number(resources.heroPoints?.current ?? state.hero_points ?? launchCharacter.hero_points ?? 1);
      const heroMax = Number(resources.heroPoints?.max ?? 3);
      const armorClass = Number(defenses.armorClass?.base ?? defenses.armorClass ?? state.armor_class ?? launchCharacter.armor_class ?? 0);
      const xp = Number(basicInfo.experiencePoints ?? state.experience_points ?? 0);
      
      // Perception
      const perception = Number(defenses.perception?.base ?? state.perception ?? launchCharacter.perception ?? 0);
      const currency = inventory.currency || fallbackCurrency;

      // Calculate ability modifiers
      const calcMod = (score) => {
        const mod = Math.floor((score - 10) / 2);
        return mod >= 0 ? `+${mod}` : `${mod}`;
      };
      const formatMod = (val) => val >= 0 ? `+${val}` : `${val}`;

      // Portrait
      const portraitUrl = state.portrait_url || state.portrait || launchCharacter.portrait_url || launchCharacter.portrait || null;
      if (this.elements.characterPortrait && this.elements.characterPortraitWrap) {
        if (portraitUrl) {
          this.elements.characterPortrait.src = portraitUrl;
          this.elements.characterPortrait.alt = `${name} portrait`;
          this.elements.characterPortraitWrap.style.display = '';
        } else {
          this.elements.characterPortraitWrap.style.display = 'none';
        }
      }

      // Update basic info
      if (this.elements.characterName) this.elements.characterName.textContent = name;
      if (this.elements.characterType) {
        const subtitleParts = [ancestry, characterClass].filter(Boolean);
        this.elements.characterType.textContent = subtitleParts.length ? subtitleParts.join(' ') : 'Type —';
      }
      // Subtitle line: heritage, background
      if (this.elements.characterSubtitle) {
        const subtitleDetails = [];
        if (heritage) subtitleDetails.push(heritage.charAt(0).toUpperCase() + heritage.slice(1));
        if (background) subtitleDetails.push(`Background: ${background}`);
        if (subtitleDetails.length) {
          this.elements.characterSubtitle.textContent = subtitleDetails.join(' · ');
          this.elements.characterSubtitle.style.display = '';
        }
        else {
          this.elements.characterSubtitle.textContent = '';
          this.elements.characterSubtitle.style.display = 'none';
        }
      }
      if (this.elements.characterPersonality && this.elements.characterPersonalityWrap) {
        this.elements.characterPersonality.textContent = personalityText;
        this.elements.characterPersonalityWrap.style.display = personalityText ? '' : 'none';
      }
      if (this.elements.characterBackstory && this.elements.characterBackstoryWrap) {
        this.elements.characterBackstory.textContent = backstoryText;
        this.elements.characterBackstoryWrap.style.display = backstoryText ? '' : 'none';
      }
      // "View Full Sheet" link
      if (this.elements.characterFullSheetLink && sheetCharacterId) {
        const campaignId = Number(this.resolveCampaignId?.() || 0) || 0;
        this.elements.characterFullSheetLink.href = campaignId > 0
          ? `/characters/${sheetCharacterId}?campaign_id=${campaignId}`
          : `/characters/${sheetCharacterId}`;
        this.elements.characterFullSheetLink.style.display = '';
      }
      this.showEmbeddedCharacterSheet(sheetCharacterId);
      if (this.elements.characterAncestry) this.elements.characterAncestry.textContent = ancestry || '—';
      if (this.elements.characterLevel) this.elements.characterLevel.textContent = level > 0 ? `Lvl ${level}` : 'Lvl —';

      // Update core stats
      if (this.elements.characterHp) {
        this.elements.characterHp.textContent = Number.isFinite(hpCurrent) && Number.isFinite(hpMax) ? `${hpCurrent}/${hpMax}` : '-';
      }
      if (this.elements.characterAc) {
        this.elements.characterAc.textContent = armorClass > 0 ? `${armorClass}` : '-';
      }
      if (this.elements.characterHero) {
        this.elements.characterHero.textContent = `${heroCurrent}/${heroMax}`;
      }
      if (this.elements.characterSpeed) {
        this.elements.characterSpeed.textContent = `${speed} ft`;
      }
      if (this.elements.characterPerception) {
        this.elements.characterPerception.textContent = formatMod(perception);
      }
      if (this.elements.characterXp) {
        this.elements.characterXp.textContent = xp;
      }

      // Update ability scores
      const abilityPairs = [
        ['Str', normalizedAbilities.strength],
        ['Dex', normalizedAbilities.dexterity],
        ['Con', normalizedAbilities.constitution],
        ['Int', normalizedAbilities.intelligence],
        ['Wis', normalizedAbilities.wisdom],
        ['Cha', normalizedAbilities.charisma]
      ];

      abilityPairs.forEach(([name, score]) => {
        const valueEl = this.elements[`character${name}`];
        const modEl = this.elements[`character${name}Mod`];
        if (valueEl) valueEl.textContent = score;
        if (modEl) modEl.textContent = calcMod(score);
      });

      // Update saving throws (prefer pre-computed saves from server)
      if (this.elements.characterFort) {
        const fort = saves.fortitude?.base ?? saves.fortitude ?? defenses.fortitude?.base ?? defenses.fortitude ?? 0;
        this.elements.characterFort.textContent = formatMod(fort);
      }
      if (this.elements.characterRef) {
        const ref = saves.reflex?.base ?? saves.reflex ?? defenses.reflex?.base ?? defenses.reflex ?? 0;
        this.elements.characterRef.textContent = formatMod(ref);
      }
      if (this.elements.characterWill) {
        const will = saves.will?.base ?? saves.will ?? defenses.will?.base ?? defenses.will ?? 0;
        this.elements.characterWill.textContent = formatMod(will);
      }

      // Update skills
      if (this.elements.characterSkills) {
        if (Array.isArray(skills) && skills.length > 0) {
          this.elements.characterSkills.innerHTML = skills
            .map(skill => {
              const name = skill.name || skill;
              const bonus = skill.modifier !== undefined ? (skill.modifier >= 0 ? `+${skill.modifier}` : skill.modifier) : '';
              const prof = skill.proficiency ? `<span class="skill-prof">${skill.proficiency}</span>` : '';
              return `<li><span>${name}</span>${prof}<span>${bonus}</span></li>`;
            })
            .join('');
        } else {
          this.elements.characterSkills.innerHTML = '<li class="skills-empty">No skills</li>';
        }
      }

      // Update conditions
      if (this.elements.characterConditions) {
        const conditionTooltips = state?.effectiveState?.sources?.condition_tooltips
          || state?.effectiveState?.sources?.conditionTooltips
          || {};
        if (Array.isArray(conditions) && conditions.length > 0) {
          this.elements.characterConditions.innerHTML = conditions
            .map((condition) => renderConditionTooltipEntry(condition, conditionTooltips))
            .join('');
        } else {
          this.elements.characterConditions.innerHTML = '<li class="conditions-empty">No conditions</li>';
        }
      }

      // Update currency
      if (this.elements.characterGp) this.elements.characterGp.textContent = currency.gp || 0;
      if (this.elements.characterSp) this.elements.characterSp.textContent = currency.sp || 0;
      if (this.elements.characterCp) this.elements.characterCp.textContent = currency.cp || 0;

      const activeCampaignId = Number(
        this.stateManager?.hexmap?.resolveCampaignId?.()
        || this.stateManager?.hexmap?.launchContext?.campaign_id
        || state.campaignId
        || launchCharacter.campaignId
        || 0
      ) || null;

      this.currentCharacterInventoryContext = {
        characterId,
        campaignId: activeCampaignId,
        inventory,
        equipment,
        currency,
        abilities: normalizedAbilities,
      };
      this.renderInventoryPanel(this.currentCharacterInventoryContext);
      this.refreshCharacterInventoryFromApi(this.currentCharacterInventoryContext);
      if (this.activeGameShellTab === 'merchant') {
        this.loadMerchantPanel(true);
      }

      // Update features & feats (with type badges)
      if (this.elements.characterFeatures) {
        const ancestryFeatures = features.ancestryFeatures || [];
        const classFeatures = features.classFeatures || [];
        // Use nested features.feats if available, fall back to the top-level
        // feats array from the legacy PHP payload.
        const featList = features.feats || feats || [];
        const allFeatures = [...ancestryFeatures, ...classFeatures, ...featList];
        
        if (allFeatures.length > 0) {
          this.elements.characterFeatures.innerHTML = allFeatures
            .map(feat => {
              const featName = feat.name || feat;
              const featNameHtml = escapeTooltipAttr(featName);
              const featDescription = feat.description || feat.desc || feat.benefit || '';
              const featTraits = Array.isArray(feat.traits) ? feat.traits.join(', ') : (feat.traits || '');
              const featStats = [];
              const featEffectsList = [];
              const featMods = [];
              const featNotesList = [];
              const featId = feat.id || slugifyTooltipKey(featName);
              const featTypeLabel = feat.type ? String(feat.type) : 'feature';
              if (feat.type) featStats.push({ label: 'Type', value: feat.type });
              if (feat.level) featStats.push({ label: 'Level', value: `Lv ${feat.level}` });

              featActions
                .filter(action => tooltipSourceMatches(action?.id, featId))
                .forEach(action => {
                  const actionLabel = formatTooltipActionCost(action.action_cost);
                  featEffectsList.push(`${action.name || featName}${actionLabel ? ` (${actionLabel})` : ''}: ${action.description || 'No description.'}`);
                  if (action.uses_remaining != null || action.uses_max != null) {
                    featMods.push({
                      stat: action.name || 'Uses',
                      val: `${action.uses_remaining ?? 0}/${action.uses_max ?? action.uses_remaining ?? 0} remaining`,
                    });
                  }
                });

              featAugments
                .filter(augment => tooltipSourceMatches(augment?.id, featId))
                .forEach(augment => {
                  featEffectsList.push(`${augment.name || 'Spell Augment'}: ${augment.description || 'Augments spellcasting.'}`);
                  if (augment.range_bonus_feet != null) {
                    featMods.push({ stat: 'Range', val: `+${augment.range_bonus_feet} ft` });
                  }
                  if (augment.area_multiplier != null) {
                    featMods.push({ stat: 'Area', val: `x${augment.area_multiplier}` });
                  }
                  if (augment.spell_level != null) {
                    featMods.push({ stat: 'Spell Level', val: augment.spell_level });
                  }
                  if (augment.casting) {
                    featMods.push({ stat: 'Casting', val: String(augment.casting).replace(/_/g, ' ') });
                  }
                  if (augment.tradition) {
                    featMods.push({ stat: 'Tradition', val: augment.tradition });
                  }
                });

              featSelections
                .filter(selection => selection?.source_feat === featId)
                .forEach(selection => {
                  featEffectsList.push(selection.description || `${selection.count || 1} pending selections required.`);
                  featMods.push({
                    stat: 'Selection',
                    val: `${selection.count || 1} ${selection.status || 'pending'}`.replace(/_/g, ' '),
                  });
                });

              featRestResources
                .filter(resource => tooltipSourceMatches(resource?.id, featId))
                .forEach(resource => {
                  featMods.push({
                    stat: resource.name || 'Uses',
                    val: `${resource.remaining ?? 0}/${resource.max ?? 0} (${String(resource.reset_on || 'rest').replace(/_/g, ' ')})`,
                  });
                });

              if (Array.isArray(featTraining.skills) && featTraining.skills.length > 0 && featTypeLabel === 'skill') {
                featEffectsList.push(`Training grants: ${featTraining.skills.join(', ')}.`);
              }
              if (Array.isArray(featTraining.lore) && featTraining.lore.length > 0 && featTypeLabel === 'skill') {
                featEffectsList.push(`Lore grants: ${featTraining.lore.join(', ')}.`);
              }
              if (Array.isArray(featTraining.weapons) && featTraining.weapons.length > 0 && featTypeLabel !== 'skill') {
                featTraining.weapons.forEach(weaponGrant => {
                  const examples = Array.isArray(weaponGrant.examples) && weaponGrant.examples.length > 0
                    ? ` (${weaponGrant.examples.join(', ')})`
                    : '';
                  featEffectsList.push(`Weapon training: ${weaponGrant.group || 'weapon group'} ${weaponGrant.proficiency || ''}${examples}.`.trim());
                });
              }
              if (Array.isArray(featTraining.proficiencies) && featTraining.proficiencies.length > 0) {
                featTraining.proficiencies.forEach(prof => {
                  featMods.push({
                    stat: prof.category || 'Proficiency',
                    val: `${prof.target || 'target'}: ${prof.rank || 'trained'}`,
                  });
                });
              }

              Object.entries(featConditionalModifiers || {}).forEach(([category, entries]) => {
                if (!Array.isArray(entries)) {
                  return;
                }
                entries
                  .filter(entry => tooltipSourceMatches(entry?.id || entry?.source_feat, featId))
                  .forEach(entry => {
                    featMods.push({
                      stat: category.replace(/_/g, ' '),
                      val: entry.description || entry.value || entry.modifier || entry.outcome || 'conditional effect',
                    });
                  });
              });

              featNotes
                .filter(note => {
                  const normalized = String(note ?? '').toLowerCase();
                  return normalized.includes(String(featName).toLowerCase()) || normalized.includes(featId);
                })
                .forEach(note => featNotesList.push(note));

              featTodoReview.forEach(entry => {
                if (typeof entry === 'string' && entry.includes(featId)) {
                  featNotesList.push(`Review pending: ${entry}`);
                } else if (entry && typeof entry === 'object' && tooltipSourceMatches(entry.id || entry.source_feat, featId)) {
                  featNotesList.push(`Review pending: ${entry.reason || entry.description || featId}`);
                }
              });

              if (feat.benefit && feat.benefit !== featDescription) {
                featEffectsList.push(`Benefit: ${feat.benefit}`);
              }
              const featTypeKey = typeof feat.type === 'string'
                ? feat.type.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
                : '';
              const featType = feat.type ? `<span class="feat-type feat-type--${featTypeKey}">${escapeTooltipAttr(feat.type)}</span>` : '';
              const featLevel = feat.level ? `<span class="feat-level">Lv ${escapeTooltipAttr(feat.level)}</span>` : '';
              return `<li class="feat-entry feat-entry--detail" data-tooltip-enabled="true" data-tooltip-name="${featNameHtml}" data-tooltip-type="${escapeTooltipAttr(featTypeLabel)} feat" data-tooltip-desc="${escapeTooltipAttr(featDescription)}" data-tooltip-traits="${escapeTooltipAttr(featTraits)}" data-tooltip-stats="${escapeTooltipAttr(JSON.stringify(featStats))}" data-tooltip-effects="${escapeTooltipAttr(JSON.stringify(uniqueTooltipStrings(featEffectsList)))}" data-tooltip-mods="${escapeTooltipAttr(JSON.stringify(featMods))}" data-tooltip-notes="${escapeTooltipAttr(JSON.stringify(uniqueTooltipStrings(featNotesList)))}">${featType}${featNameHtml}${featLevel}</li>`;
            })
            .join('');
          window.dcAttachTooltips?.(this.elements.characterFeatures);
        } else {
          this.elements.characterFeatures.innerHTML = '<li class="features-empty">No features</li>';
        }
      }

      // Update spellcasting section
      if (this.elements.characterSpellsSection && this.elements.characterSpells) {
        const rankGroups = collectSpellRankGroups(spells);
        const hasSpells = rankGroups.length > 0 || Boolean(spells.tradition || spells.casting_ability);
        this.elements.characterSpellsSection.style.display = hasSpells ? '' : 'none';
        if (hasSpells) {
          const runtimeSlots = normalizeDisplayedSpellSlots(resources?.spellSlots, spells.slots);
          // Spell meta info
          if (this.elements.characterSpellMeta) {
            const metaParts = [];
            if (spells.tradition) metaParts.push(`Tradition: ${spells.tradition}`);
            if (spells.casting_ability) metaParts.push(`Ability: ${spells.casting_ability.toUpperCase()}`);
            const slotParts = Object.entries(runtimeSlots)
              .sort(([a], [b]) => Number(a) - Number(b))
              .map(([k, slot]) => {
                const label = formatSpellRankLabel(Number(k));
                const current = Number(slot?.current ?? slot?.max ?? 0);
                const max = Number(slot?.max ?? current);
                return `${label}: ${current}/${max}`;
              });
            if (spells.slots?.cantrips) {
              slotParts.unshift(`cantrips: ${spells.slots.cantrips}`);
            }
            if (slotParts.length === 0 && spells.slots) {
              Object.entries(spells.slots).forEach(([k, v]) => {
                if (k !== 'cantrips') {
                  slotParts.push(`${k}: ${v}`);
                }
              });
            }
            if (slotParts.length > 0) {
              metaParts.push(`Slots: ${slotParts.join(', ')}`);
            }
            this.elements.characterSpellMeta.innerHTML = metaParts.map(p => `<span class="spell-meta-item">${p}</span>`).join('');
          }
          // Spell list
          const spellEntries = [];
          rankGroups.forEach(({ rank, label, spells: rankSpells }) => {
            const slotState = rank > 0 ? runtimeSlots[String(rank)] || null : null;
            const headerLabel = rank > 0 && slotState
              ? `${label} - Slots ${slotState.current}/${slotState.max}`
              : label;
            spellEntries.push(`<li class="spell-rank-header">${escapeQuestHtml(headerLabel)}</li>`);
            rankSpells.forEach(s => {
              const spellId = typeof s === 'string' ? s : (s.id || s.spell_id || '');
              const spellName = typeof s === 'string' ? s.replace(/_/g, ' ') : (s.name || s);
              const spellNameHtml = escapeTooltipAttr(spellName);
              const spellDescription = typeof s === 'object' ? (s.description || s.desc || '') : '';
              const spellTraits = typeof s === 'object'
                ? (Array.isArray(s.traits) ? s.traits.join(', ') : (s.traits || ''))
                : '';
              const spellStats = rank === 0
                ? [
                  { label: 'Rank', value: 'Cantrip' },
                  { label: 'Cast Rank', value: Math.max(1, Math.ceil(level / 2)) },
                  ...(spells.tradition ? [{ label: 'Tradition', value: spells.tradition }] : []),
                  ...(spells.casting_ability ? [{ label: 'Ability', value: spells.casting_ability.toUpperCase() }] : []),
                ]
                : [
                  { label: 'Rank', value: label },
                  ...(slotState ? [{ label: 'Slots', value: `${slotState.current}/${slotState.max}` }] : []),
                  ...(spells.tradition ? [{ label: 'Tradition', value: spells.tradition }] : []),
                  ...(spells.casting_ability ? [{ label: 'Ability', value: spells.casting_ability.toUpperCase() }] : []),
                ];
              const spellType = rank === 0 ? 'cantrip spell' : 'spell';
              spellEntries.push(`<li class="spell-entry spell-entry--detail" data-tooltip-enabled="true" data-tooltip-resolver="spell" data-item-id="${escapeTooltipAttr(spellId)}" data-tooltip-name="${spellNameHtml}" data-tooltip-type="${spellType}" data-tooltip-desc="${escapeTooltipAttr(spellDescription)}" data-tooltip-traits="${escapeTooltipAttr(spellTraits)}" data-tooltip-stats="${escapeTooltipAttr(JSON.stringify(spellStats))}">${spellNameHtml}</li>`);
            });
          });
          this.elements.characterSpells.innerHTML = spellEntries.length > 0
            ? spellEntries.join('')
            : '<li class="spells-empty">No spells</li>';
          window.dcAttachTooltips?.(this.elements.characterSpells);
        } else {
          this.elements.characterSpellsSection.style.display = 'none';
        }
      }

      this.refreshActionRail();
    }

    /**
     * Display the canonical /characters/{id} sheet inline in the hexmap panel.
     */
    showEmbeddedCharacterSheet(characterId) {
      if (!characterId) {
        return;
      }

      if (this.elements.characterSheetEmbedWrap) {
        this.elements.characterSheetEmbedWrap.style.display = 'none';
      }
      if (this.elements.characterSheetEmbed) {
        this.elements.characterSheetEmbed.removeAttribute('src');
      }
      if (this.elements.characterSheetLegacy) {
        this.elements.characterSheetLegacy.style.display = '';
      }
    }

    /**
     * Hide entity info panel.
     */
    hideEntityInfo() {
      if (this.elements.entityInfoPanel) {
        this.elements.entityInfoPanel.classList.add('dc-is-hidden');
        this.elements.entityInfoPanel.style.display = 'none';
        this.elements.entityInfoPanel.setAttribute('aria-hidden', 'true');
      }
    }

    /**
     * Update zoom level display.
     */
    updateZoomLevel(scale) {
      if (this.elements.zoomLevel) {
        const zoomPercent = Math.round(scale * 100);
        this.elements.zoomLevel.textContent = `${zoomPercent}%`;
      }
    }

    /**
     * Update hovered hex detail panel.
     * @param {Object|null} details - Detail payload for the hovered hex.
     */
    updateHexDetails(details) {
      const fallback = {
        room: 'None',
        terrain: 'Unknown',
        elevation: '-',
        lighting: 'Unknown',
        passability: 'Unknown',
        objects: 'None',
        entities: 'None',
        connection: 'None'
      };

      const payload = details ? {
        room: details.roomName || fallback.room,
        terrain: details.terrain || fallback.terrain,
        elevation: Number.isFinite(details.elevationFt) ? `${details.elevationFt} ft` : fallback.elevation,
        lighting: details.lighting || fallback.lighting,
        passability: details.passability || fallback.passability,
        objects: Array.isArray(details.objects) && details.objects.length ? details.objects.join(', ') : fallback.objects,
        entities: Array.isArray(details.entities) && details.entities.length ? details.entities.join(', ') : fallback.entities,
        connection: details.connection || fallback.connection
      } : fallback;

      const map = {
        hexDetailRoom: payload.room,
        hexDetailTerrain: payload.terrain,
        hexDetailElevation: payload.elevation,
        hexDetailLighting: payload.lighting,
        hexDetailPassability: payload.passability,
        hexDetailObjects: payload.objects,
        hexDetailEntities: payload.entities,
        hexDetailConnection: payload.connection
      };

      Object.entries(map).forEach(([key, value]) => {
        if (this.elements[key]) {
          this.elements[key].textContent = value;
        }
      });
    }

    /**
     * Render an exact list of everything occupying the selected hex.
     * @param {Array<Object>} occupants - Occupant view models
     * @param {number|null} q - Selected q
     * @param {number|null} r - Selected r
     * @param {(entityId:number, mode:string)=>void} onChoose - Click callback
     */
    updateSelectedHexContents(occupants, q, r, onChoose) {
      const summary = this.elements.selectedHexContentsSummary;
      const empty = this.elements.selectedHexContentsEmpty;
      const list = this.elements.selectedHexContentsList;
      if (!summary || !empty || !list) {
        return;
      }

      const hasCoords = Number.isFinite(q) && Number.isFinite(r);
      summary.textContent = hasCoords
        ? `Hex (${q}, ${r}) contains ${occupants.length} entr${occupants.length === 1 ? 'y' : 'ies'}.`
        : 'Click a hex to inspect everything on it.';

      list.innerHTML = '';

      if (!occupants.length) {
        empty.style.display = '';
        return;
      }

      empty.style.display = 'none';

      occupants.forEach((occupant) => {
        const row = document.createElement('div');
        row.className = 'hex-contents-item';
        if (occupant.isSelected) {
          row.classList.add('is-selected');
        }

        const meta = document.createElement('div');
        meta.className = 'hex-contents-item__meta';

        const name = document.createElement('div');
        name.className = 'hex-contents-item__name';
        name.textContent = occupant.name;

        const detail = document.createElement('div');
        detail.className = 'hex-contents-item__detail';
        detail.textContent = `${occupant.typeLabel}${occupant.teamLabel ? ` • ${occupant.teamLabel}` : ''}`;

        meta.appendChild(name);
        meta.appendChild(detail);

        const actions = document.createElement('div');
        actions.className = 'hex-contents-item__actions';

        const inspectBtn = document.createElement('button');
        inspectBtn.type = 'button';
        inspectBtn.className = 'hex-contents-item__button hex-contents-item__button--secondary';
        inspectBtn.textContent = 'Inspect';
        inspectBtn.addEventListener('click', () => onChoose(occupant.entityId, 'inspect'));
        actions.appendChild(inspectBtn);

        if (occupant.canSelect) {
          const selectBtn = document.createElement('button');
          selectBtn.type = 'button';
          selectBtn.className = 'hex-contents-item__button';
          selectBtn.textContent = occupant.isSelected ? 'Selected' : 'Select';
          selectBtn.addEventListener('click', () => onChoose(occupant.entityId, 'select'));
          actions.appendChild(selectBtn);
        }

        row.appendChild(meta);
        row.appendChild(actions);
        list.appendChild(row);
      });
    }

    /**
     * Initialize the dialog log and chat input.
     */
    setupChatLog() {
      const form = this.elements.chatForm;
      const input = this.elements.chatInput;
      const log = this.elements.chatLog;

      if (!form || !input || !log || form.dataset.bound === 'true') {
        return;
      }

      form.dataset.bound = 'true';
      let isSubmitting = false;

      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        
        // Prevent double submission for non-room views only.
        if (this.activeSessionView !== 'room' && isSubmitting) {
          return;
        }

        const message = input.value.trim();
        if (!message) {
          return;
        }

        // Validate message length (matches backend limit)
        if (message.length > 2000) {
          this.appendChatLine('System', 'Message too long (max 2000 characters)', 'system');
          return;
        }

        // Get context from state manager
        const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
        const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
        const characterData = this.stateManager?.hexmap?.characterData || {};
        const characterName = characterData.name || 'You';
        const characterId = this.resolveActiveChatCharacterId();

        if (!campaignId) {
          this.appendChatLine('System', 'Unable to send message: No active campaign', 'system');
          return;
        }

        // Clear input immediately for better UX
        input.value = '';

        // Route to the correct handler based on active session view.
        if (this.activeSessionView !== 'room') {
          isSubmitting = true;
          const sendButton = this.elements.chatSend;
          const originalText = sendButton?.textContent;
          if (sendButton) {
            sendButton.disabled = true;
            sendButton.textContent = 'Sending...';
          }
          try {
            await this.postSessionViewMessage(characterName, message, characterId);
          } catch (error) {
            console.error('Failed to send session message:', error);
            this.appendChatLine('System', `Failed to send: ${error.message}`, 'system');
            input.value = message;
          } finally {
            isSubmitting = false;
            if (sendButton) {
              sendButton.disabled = false;
              sendButton.textContent = originalText || 'Send';
            }
          }
          return;
        }

        try {
          await this.submitRoomChatMessage(message, {
            speaker: characterName,
            characterId,
            campaignId,
            roomId,
            channelKey: this.activeChannel || 'room',
          });
        } catch (error) {
          if (error.message.includes('403')) {
            console.warn('Chat message send denied (permission)');
          } else if (/not your turn/i.test(error.message)) {
            this.appendChatLine('System', error.message, 'system');
            input.value = message;
          } else {
            console.error('Failed to send chat message:', error);
            this.appendChatLine('System', `Failed to send message: ${error.message}`, 'system');
            input.value = message;
          }
        }
      });

      // Chat history will be loaded when room becomes active
      // (via state subscription or explicit call from room change handler)
    }

    resolveActiveChatCharacterId() {
      const hexmap = this.stateManager?.hexmap || null;
      const runtimeContext = hexmap?.resolveLaunchCharacterRuntimeContext?.() || null;
      const runtimeCharacterId = Number(runtimeContext?.characterId || 0);
      if (runtimeCharacterId > 0) {
        return runtimeCharacterId;
      }

      const characterData = hexmap?.characterData || {};
      return Number(
        characterData.id
        || characterData.characterId
        || characterData.character_id
        || hexmap?.launchCharacter?.id
        || hexmap?.launchCharacter?.characterId
        || hexmap?.launchCharacter?.character_id
        || hexmap?.launchContext?.character_id
        || 0
      ) || null;
    }

    async submitRoomChatMessage(message, options = {}) {
      const trimmedMessage = typeof message === 'string' ? message.trim() : '';
      if (!trimmedMessage) {
        throw new Error('Message is required.');
      }
      if (trimmedMessage.length > 2000) {
        throw new Error('Message too long (max 2000 characters)');
      }

      const campaignId = options.campaignId || this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      const roomId = options.roomId || this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
      const characterData = this.stateManager?.hexmap?.characterData || {};
      const characterName = options.speaker || characterData.name || 'You';
      const characterId = options.characterId ?? this.resolveActiveChatCharacterId();
      const activeChannelKey = options.channelKey || 'room';

      if (!campaignId) {
        throw new Error('Unable to send message: No active campaign');
      }
      if (!roomId) {
        throw new Error('Unable to send message: No active room');
      }

      const clientRequestId = options.clientRequestId || `chat-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
      const chatTarget = this.buildChatRenderTarget({
        view: 'room',
        channelKey: activeChannelKey,
        context: {
          campaignId,
          roomId,
          characterId,
        },
      });
      const queueOnly = this.roomChatBusy || this.roomChatQueueDraining;
      const pendingResponder = this.resolvePendingResponder(trimmedMessage, {
        channelKey: activeChannelKey,
        roomId,
        target: chatTarget,
      });
      const pendingRequest = this.buildPendingChatRequest(clientRequestId, characterName, trimmedMessage, roomId, {
        includePlayer: true,
        includePlaceholder: !queueOnly,
        placeholderText: '...',
        placeholderSpeaker: activeChannelKey === 'room' ? 'Narrator' : pendingResponder.speaker,
        placeholderType: pendingResponder.type,
        target: chatTarget,
      });

      this.prefetchSessionViews();
      if (this.loadActiveRoomView) {
        this.loadActiveRoomView(roomId, { force: true, preserveExisting: true });
      }

      try {
        if (!queueOnly) {
          this.roomChatBusy = true;
        }
        if (queueOnly) {
          this.roomChatDeferredMessages.push({
            requestId: clientRequestId,
            speaker: characterName,
            message: trimmedMessage,
            roomId,
            campaignId,
            characterId,
            channel: activeChannelKey,
            pendingRequest,
            target: chatTarget,
          });
          this.updateQueuedChatStatus(this.roomChatDeferredMessages.length);
          return {
            success: true,
            data: {
              queued: true,
            },
          };
        }
        return await this.postChatMessage(campaignId, roomId, characterName, trimmedMessage, characterId, {
          clientRequestId,
          pendingRequest,
          channelKey: activeChannelKey,
          context: chatTarget.context,
          target: chatTarget,
        });
      } catch (error) {
        this.settlePendingChatRequest(pendingRequest, {
          removePlayer: true,
          removePlaceholder: true,
        });
        throw error;
      } finally {
        if (!queueOnly) {
          if (this.roomChatDeferredMessages.length > 0) {
            this.roomChatQueueDraining = true;
            this.roomChatBusy = false;
            try {
              await this.flushDeferredRoomMessages(campaignId, roomId, characterId);
            } finally {
              this.roomChatBusy = false;
              this.roomChatQueueDraining = false;
            }
          } else {
            this.roomChatBusy = false;
          }
        }
      }
    }

    // ===================================================================
    // Channel management
    // ===================================================================

    /**
     * Set up channel tab click handlers.
     */
    setupChannelTabs() {
      const tabContainer = this.elements.chatChannelTabs;
      if (!tabContainer) return;

      tabContainer.addEventListener('click', (e) => {
        const tab = e.target.closest('.chat-channel-tab');
        if (!tab) return;

        const channelKey = tab.dataset.channel;
        if (!channelKey || channelKey === this.activeChannel) return;

        this.switchChannel(channelKey);
      });
    }

    /**
     * Switch to a different chat channel and reload messages.
     */
    switchChannel(channelKey) {
      this.activeChannel = channelKey;

      // Update tab active state.
      const tabContainer = this.elements.chatChannelTabs;
      if (tabContainer) {
        tabContainer.querySelectorAll('.chat-channel-tab').forEach(tab => {
          tab.classList.toggle('chat-channel-tab--active', tab.dataset.channel === channelKey);
        });
      }

      // Determine channel type and label for indicators.
      const channel = this.channels[channelKey];
      let channelType = 'room';
      let indicatorIcon = '\u{1F4E2}';
      let indicatorText = 'Room \u2014 Everyone can hear';

      if (channel && channelKey !== 'room') {
        const targetName = channel.target_name || channel.label || 'NPC';
        const ability = channel.source_ability || 'whisper';
        if (channelKey.startsWith('spell:')) {
          channelType = 'spell';
          indicatorIcon = '\u2728';
          indicatorText = `${channel.label || ability} \u2014 Magical link with ${targetName}`;
        } else {
          channelType = 'whisper';
          indicatorIcon = '\u{1F5E3}';
          indicatorText = `Whisper \u2014 Private with ${targetName}`;
        }
      }

      // Update channel indicator banner.
      const indicator = this.elements.chatChannelIndicator;
      if (indicator) {
        indicator.dataset.channelType = channelType;
        const iconEl = indicator.querySelector('.channel-indicator__icon');
        if (iconEl) iconEl.textContent = indicatorIcon;
      }
      const label = this.elements.chatChannelLabel;
      if (label) label.textContent = indicatorText;

      // Color-code the chat log border.
      const log = this.elements.chatLog;
      if (log) log.dataset.channelType = channelType;

      // Update input placeholder.
      const input = this.elements.chatInput;
      if (input) {
        if (channelKey === 'room') {
          input.placeholder = 'Say something to the room...';
        } else {
          const targetName = channel?.target_name || channel?.label || 'NPC';
          input.placeholder = `${channel?.source_ability || 'Whisper'} to ${targetName}...`;
        }
      }

      // Reload chat history for this channel.
      this.loadChatHistory();
      this.syncChatTurnStatus();
    }

    /**
     * Load channels for the current room and render tabs.
     */
    async loadChannels() {
      const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
      const characterId = this.resolveActiveChatCharacterId();

      if (!campaignId || !roomId) return;

      try {
        const url = `/api/campaign/${campaignId}/room/${roomId}/channels${characterId ? '?character_id=' + characterId : ''}`;
        const response = await fetch(url);
        if (!response.ok) return;

        const result = await response.json();
        if (!result.success || !result.data) return;

        this.channels = result.data.channels || { room: { key: 'room', label: 'Room', type: 'room', active: true } };
        this.renderChannelTabs();
      } catch (err) {
        console.error('Failed to load channels:', err);
      }
    }

    /**
     * Render channel tabs from the current channels state.
     */
    renderChannelTabs() {
      const container = this.elements.chatChannelTabs;
      if (!container) return;

      container.innerHTML = '';

      for (const [key, ch] of Object.entries(this.channels)) {
        if (!(ch.active ?? true)) continue;

        const tab = document.createElement('button');
        tab.className = 'chat-channel-tab';
        if (key === this.activeChannel) {
          tab.classList.add('chat-channel-tab--active');
        }
        tab.dataset.channel = key;
        tab.title = ch.description || ch.label || key;
        tab.textContent = ch.label || key;

        // Add close button for non-room channels.
        if (key !== 'room') {
          const close = document.createElement('span');
          close.className = 'chat-channel-tab__close';
          close.textContent = '\u00D7';
          close.title = 'Close channel';
          close.addEventListener('click', (e) => {
            e.stopPropagation();
            this.closeChannel(key);
          });
          tab.appendChild(close);
        }

        container.appendChild(tab);
      }
    }

    /**
     * Open a new channel (e.g. from clicking "Talk" on an NPC entity).
     */
    async openChannel(targetEntity, targetName, sourceAbility = 'whisper') {
      const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
      const characterId = this.resolveActiveChatCharacterId();

      if (!campaignId || !roomId) return;

      const channelKey = sourceAbility === 'whisper'
        ? `whisper:${targetEntity}`
        : `spell:${sourceAbility}:${targetEntity}`;

      try {
        const response = await fetch(`/api/campaign/${campaignId}/room/${roomId}/channels`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: JSON.stringify({
            channel_key: channelKey,
            opened_by: String(characterId),
            target_entity: targetEntity,
            target_name: targetName,
            source_ability: sourceAbility,
          }),
        });

        const result = await response.json();
        if (result.success && result.data?.channel) {
          // Add to local channels and render.
          this.channels[channelKey] = result.data.channel;
          this.renderChannelTabs();
          // Switch to the new channel.
          this.switchChannel(channelKey);
        } else {
          this.appendChatLine('System', result.data?.error || result.error || 'Unable to open channel.', 'system');
        }
      } catch (err) {
        console.error('Failed to open channel:', err);
        this.appendChatLine('System', 'Failed to open channel.', 'system');
      }
    }

    /**
     * Close a channel.
     */
    async closeChannel(channelKey) {
      if (channelKey === 'room') return;

      const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
      if (!campaignId || !roomId) return;

      try {
        await fetch(`/api/campaign/${campaignId}/room/${roomId}/channels/${encodeURIComponent(channelKey)}`, {
          method: 'DELETE',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        // Remove from local state and switch to room if we were on it.
        delete this.channels[channelKey];
        this.renderChannelTabs();
        if (this.activeChannel === channelKey) {
          this.switchChannel('room');
        }
      } catch (err) {
        console.error('Failed to close channel:', err);
      }
    }

    resolvePinnedChatRoomId() {
      const activeRoomId = String(this.stateManager?.hexmap?.resolveActiveRoomId?.() || '').trim();
      if (activeRoomId) {
        return activeRoomId;
      }

      const launchRoomId = String(this.stateManager?.hexmap?.launchContext?.room_id || '').trim();
      if (launchRoomId) {
        return launchRoomId;
      }

      if (typeof window !== 'undefined' && window.location?.search) {
        const urlRoomId = String(new URLSearchParams(window.location.search).get('room_id') || '').trim();
        if (urlRoomId) {
          return urlRoomId;
        }
      }

      return this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
    }

    resolvePinnedChatRoomTarget(preferredRoomId = null, fallbackRoomId = null) {
      const preferred = String(preferredRoomId || '').trim();
      if (preferred) {
        return preferred;
      }

      const pinned = this.resolvePinnedChatRoomId();
      if (pinned) {
        return pinned;
      }

      const fallback = String(fallbackRoomId || '').trim();
      return fallback || null;
    }

    getChatContext() {
      const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      const roomId = this.resolvePinnedChatRoomId();
      const characterId = this.resolveActiveChatCharacterId();
      const mapId = String(
        this.stateManager?.hexmap?.dungeonData?.map_id
        || this.stateManager?.hexmap?.launchContext?.map_id
        || this.stateManager?.hexmap?.stateManager?.get?.('mapId')
        || ''
      ).trim();

      return {
        campaignId,
        roomId,
        characterId,
        mapId: mapId || null,
      };
    }

    isChatCacheFresh(entry) {
      return Boolean(entry && (Date.now() - entry.storedAt) < this.chatCacheTtlMs);
    }

    getCachedChatPayload(store, key) {
      if (!key) {
        return null;
      }
      const entry = store.get(key);
      return this.isChatCacheFresh(entry) ? entry.payload : null;
    }

    setCachedChatPayload(store, key, payload) {
      if (!key) {
        return payload;
      }
      store.set(key, {
        storedAt: Date.now(),
        payload,
      });
      return payload;
    }

    buildRoomChatCacheKey(context = null, channelKey = null) {
      const resolved = context || this.getChatContext();
      if (!resolved.campaignId || !resolved.roomId) {
        return '';
      }
      return [
        'room',
        resolved.campaignId,
        resolved.roomId,
        resolved.mapId || '',
        resolved.characterId || 0,
        channelKey || this.activeChannel || 'room',
      ].join(':');
    }

    buildSessionViewCacheKey(view, context = null) {
      const resolved = context || this.getChatContext();
      if (!resolved.campaignId || !view || view === 'room') {
        return '';
      }

      switch (view) {
        case 'narrative':
          if (!resolved.characterId || !resolved.roomId) {
            return '';
          }
          return ['session', view, resolved.campaignId, resolved.characterId, resolved.roomId].join(':');

        case 'gm-private':
          if (!resolved.characterId) {
            return '';
          }
          return ['session', view, resolved.campaignId, resolved.characterId].join(':');

        case 'party':
        case 'system-log':
          return ['session', view, resolved.campaignId].join(':');

        default:
          return '';
      }
    }

    buildChatViewStateKey(view = this.activeSessionView, context = null, channelKey = null) {
      const resolved = context || this.getChatContext();
      if (!resolved.campaignId || !view) {
        return '';
      }

      if (view === 'room') {
        if (!resolved.roomId) {
          return '';
        }
        return [
          'view',
          'room',
          resolved.campaignId,
          resolved.roomId,
          resolved.characterId || 0,
          channelKey || this.activeChannel || 'room',
        ].join(':');
      }

      return this.buildSessionViewCacheKey(view, resolved);
    }

    normalizeChatLineRecord(line = {}) {
      return {
        speaker: String(line.speaker || ''),
        message: String(line.message || ''),
        type: String(line.type || 'npc'),
        transient: Boolean(line.transient),
        lineId: String(line.lineId || ''),
        messageId: Number.isFinite(Number(line.messageId)) ? Number(line.messageId) : null,
        sourceMessageId: Number.isFinite(Number(line.sourceMessageId)) ? Number(line.sourceMessageId) : null,
        created: Number.isFinite(Number(line.created)) ? Number(line.created) : 0,
        messageClass: String(line.messageClass || '').trim(),
      };
    }

    normalizeChatComparableText(value = '') {
      return String(value || '')
        .trim()
        .toLowerCase()
        .replace(/[“”"']/g, '')
        .replace(/\s+/g, ' ')
        .replace(/[.!?]+$/g, '')
        .trim();
    }

    extractEncounterTranscriptBody(message = '') {
      const text = String(message || '').trim();
      const match = text.match(/^Round\s+(?:\d+|\?)\s*:\s*(?:Turn\s+(?:\d+|\?)\s*:\s*)?(?:Actor\s+)?([^:]+)\s*:\s*(.+)$/i);
      if (!match) {
        return null;
      }
      const actor = String(match[1] || '').trim();
      const body = String(match[2] || '').trim();
      if (!actor || !body) {
        return null;
      }
      return { actor, body };
    }

    findEquivalentLocalPlayerEchoRecordIndex(records = [], incoming = {}) {
      const normalizedIncoming = this.normalizeChatLineRecord(incoming);
      if (normalizedIncoming.type !== 'player' || normalizedIncoming.transient) {
        return -1;
      }

      const transcript = this.extractEncounterTranscriptBody(normalizedIncoming.message);
      if (!transcript) {
        return -1;
      }
      const bodyKey = this.normalizeChatComparableText(transcript.body);
      if (!bodyKey) {
        return -1;
      }
      const speakerKey = this.normalizeChatComparableText(normalizedIncoming.speaker || transcript.actor || '');

      for (let index = records.length - 1; index >= 0; index -= 1) {
        const candidate = this.normalizeChatLineRecord(records[index]);
        if (candidate.transient || candidate.type !== 'player') {
          continue;
        }
        if (this.extractEncounterTranscriptBody(candidate.message)) {
          continue;
        }

        const candidateBodyKey = this.normalizeChatComparableText(candidate.message);
        if (!candidateBodyKey || candidateBodyKey !== bodyKey) {
          continue;
        }

        const candidateSpeakerKey = this.normalizeChatComparableText(candidate.speaker || '');
        if (
          speakerKey
          && candidateSpeakerKey
          && candidateSpeakerKey !== speakerKey
          && !String(candidate.lineId || '').startsWith('chat-player-')
        ) {
          continue;
        }

        const looksLikeLocalEcho = String(candidate.lineId || '').startsWith('chat-player-');
        if (looksLikeLocalEcho) {
          return index;
        }
      }

      return -1;
    }

    buildChatLineContentKey(line = {}) {
      const normalized = this.normalizeChatLineRecord(line);
      return [
        normalized.speaker,
        normalized.type,
        normalized.message,
      ].join('|');
    }

    buildChatLineExactKey(line = {}) {
      const normalized = this.normalizeChatLineRecord(line);
      if (normalized.messageId) {
        return `message:${normalized.messageId}`;
      }
      if (normalized.sourceMessageId) {
        return `source:${normalized.sourceMessageId}`;
      }
      if (normalized.lineId) {
        return `line:${normalized.lineId}`;
      }
      return `content:${this.buildChatLineContentKey(normalized)}`;
    }

    mergeChatLineRecord(existing = {}, incoming = {}) {
      const base = this.normalizeChatLineRecord(existing);
      const next = this.normalizeChatLineRecord(incoming);
      return {
        ...base,
        ...next,
        speaker: next.speaker || base.speaker,
        message: next.message || base.message,
        type: next.type || base.type,
        transient: base.transient && next.transient,
        lineId: next.lineId || base.lineId,
        messageId: next.messageId || base.messageId,
        sourceMessageId: next.sourceMessageId || base.sourceMessageId,
        created: next.created || base.created || 0,
        messageClass: next.messageClass || base.messageClass,
      };
    }

    mergeRememberedChatLines(existingLines = [], incomingLines = []) {
      const merged = (Array.isArray(existingLines) ? existingLines : [])
        .map((line) => this.normalizeChatLineRecord(line))
        .filter((line) => line.message !== '');

      (Array.isArray(incomingLines) ? incomingLines : []).forEach((line) => {
        const normalized = this.normalizeChatLineRecord(line);
        if (!normalized.message) {
          return;
        }

        const exactKey = this.buildChatLineExactKey(normalized);
        const exactIndex = merged.findIndex((candidate) => this.buildChatLineExactKey(candidate) === exactKey);
        if (exactIndex !== -1) {
          merged[exactIndex] = this.mergeChatLineRecord(merged[exactIndex], normalized);
          return;
        }

        const localEchoIndex = this.findEquivalentLocalPlayerEchoRecordIndex(merged, normalized);
        if (localEchoIndex !== -1) {
          merged[localEchoIndex] = this.mergeChatLineRecord(merged[localEchoIndex], normalized);
          return;
        }

        const contentKey = this.buildChatLineContentKey(normalized);
        const contentIndex = merged.findIndex((candidate) => {
          if (candidate.transient || normalized.transient) {
            return false;
          }
          return this.buildChatLineContentKey(candidate) === contentKey;
        });
        if (contentIndex !== -1) {
          merged[contentIndex] = this.mergeChatLineRecord(merged[contentIndex], normalized);
          return;
        }

        merged.push(normalized);
      });

      return merged.filter((line) => !line.transient && line.message !== '');
    }

    getRememberedChatLines(view = this.activeSessionView, options = {}) {
      const key = this.buildChatViewStateKey(view, options.context, options.channelKey);
      if (!key) {
        return [];
      }
      return this.chatViewStateCache.get(key) || [];
    }

    rememberChatLines(view = this.activeSessionView, lines = [], options = {}) {
      const key = this.buildChatViewStateKey(view, options.context, options.channelKey);
      if (!key) {
        return [];
      }
      const existing = options.replace ? [] : (this.chatViewStateCache.get(key) || []);
      const merged = this.mergeRememberedChatLines(existing, lines);
      this.chatViewStateCache.set(key, merged);
      return merged;
    }

    syncCurrentChatViewState(view = this.activeSessionView, options = {}) {
      const lines = this.collectRenderedChatMessages();
      this.rememberChatLines(view, lines, {
        ...options,
        replace: true,
      });
    }

    renderChatLineRecords(lines = [], view = this.activeSessionView, options = {}) {
      const log = this.elements.chatLog;
      if (log) {
        log.innerHTML = '';
      }

      lines.forEach((line) => {
        this.appendChatLine(line.speaker, line.message, line.type, {
          lineId: line.lineId,
          transient: line.transient,
          messageId: line.messageId,
          sourceMessageId: line.sourceMessageId,
          created: line.created,
          messageClass: line.messageClass,
          suppressRemember: true,
        });
      });

      this.rememberChatLines(view, lines, {
        context: options.context,
        channelKey: options.channelKey,
        replace: true,
      });
    }

    invalidateChatCaches({ room = false, sessionViews = [] } = {}) {
      if (room) {
        const context = this.getChatContext();
        const roomPrefix = ['room', context.campaignId || '', context.roomId || ''].join(':');
        for (const key of this.roomChatCache.keys()) {
          if (key.startsWith(roomPrefix)) {
            this.roomChatCache.delete(key);
          }
        }
      }

      if (Array.isArray(sessionViews) && sessionViews.length > 0) {
        const context = this.getChatContext();
        for (const view of sessionViews) {
          const key = this.buildSessionViewCacheKey(view, context);
          if (key) {
            this.sessionViewCache.delete(key);
          }
        }
      }
    }

    async fetchRoomChatHistory(options = {}) {
      return this.fetchRoomChatHistoryForContext(this.getChatContext(), options);
    }

    async fetchRoomChatHistoryForContext(context, options = {}) {
      const { force = false } = options;
      const channelKey = options.channelKey || this.activeChannel || 'room';

      if (!context.campaignId || !context.roomId) {
        return null;
      }

      const cacheKey = this.buildRoomChatCacheKey(context, channelKey);
      if (!force) {
        const cached = this.getCachedChatPayload(this.roomChatCache, cacheKey);
        if (cached) {
          return cached;
        }
        if (this.roomChatInflight.has(cacheKey)) {
          return this.roomChatInflight.get(cacheKey);
        }
      }

      const request = (async () => {
        let url = `/api/campaign/${context.campaignId}/room/${context.roomId}/chat?channel=${encodeURIComponent(channelKey)}`;
        if (context.mapId) {
          url += `&map_id=${encodeURIComponent(context.mapId)}`;
        }
        if (context.characterId) {
          url += `&character_id=${context.characterId}`;
        }
        const response = await fetch(url);

        if (response.status === 403) {
          console.warn('Chat access denied for campaign:', context.campaignId);
          return null;
        }

        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }

        const result = await response.json();
        if (result?.success && result.data?.messages) {
          this.setCachedChatPayload(this.roomChatCache, cacheKey, result);
        }
        return result;
      })();

      this.roomChatInflight.set(cacheKey, request);

      try {
        return await request;
      } finally {
        if (this.roomChatInflight.get(cacheKey) === request) {
          this.roomChatInflight.delete(cacheKey);
        }
      }
    }

    renderRoomChatHistory(result) {
      if (!result?.success || !result.data?.messages) {
        return;
      }

      const context = this.getChatContext();
      this.rememberRoomTurnSequence(result.data?.turn_sequence || [], context, this.activeChannel);
      const incoming = result.data.messages.map((msg, index) => {
        const timestamp = String(msg.timestamp || '').trim();
        const created = timestamp !== '' ? Date.parse(timestamp) || 0 : 0;
        return {
          speaker: msg.speaker,
          message: msg.message,
          type: msg.type,
          lineId: timestamp !== '' ? `${timestamp}:${index}` : `room-history:${index}:${msg.speaker || ''}:${msg.type || ''}`,
          created,
          messageClass: String(msg.message_class || '').trim(),
        };
      });
      const merged = this.rememberChatLines('room', incoming, {
        context,
        channelKey: this.activeChannel,
      });
      this.renderChatLineRecords(merged, 'room', {
        context,
        channelKey: this.activeChannel,
      });

      this.updateChatSummary(merged, {
        emptyText: 'Quick summary: No one has said anything in this room yet.',
      });

      if (merged.length === 0 && result.data.messages.length === 0) {
        const roomData = this.stateManager?.hexmap?.getActiveRoomData?.() || null;
        if (roomData?.name) {
          const terrain = roomData.terrain?.type ? roomData.terrain.type.replace(/_/g, ' ') : '';
          const lighting = roomData.lighting && roomData.lighting !== 'normal' ? ` | Lighting: ${roomData.lighting}` : '';
          const size = roomData.size_category && roomData.size_category !== 'medium' ? ` | ${roomData.size_category}` : '';
          const subtitle = [terrain, lighting, size].filter(Boolean).join('').replace(/^\s*\|\s*/, '');
          const meta = subtitle ? ` (${subtitle})` : '';
          this.appendChatLine('System', `📍 ${roomData.name}${meta}`, 'system');
        }
        if (roomData?.description) {
          this.appendChatLine('System', roomData.description, 'system');
        } else {
          this.appendChatLine('System', 'Welcome to the room. Start a conversation!', 'system');
        }
        const occupantSummary = this.stateManager?.hexmap?.buildActiveRoomOccupantSummary?.() || '';
        if (occupantSummary) {
          this.appendChatLine('System', occupantSummary, 'system');
        }
      }

      this.scrollChatToBottom({ defer: true });
      this.syncChatTurnStatus();
      if (this.loadActiveRoomView) {
        const pinnedRoomId = this.resolvePinnedChatRoomTarget(context.roomId);
        if (pinnedRoomId) {
          this.loadActiveRoomView(pinnedRoomId, { force: true });
        }
      }
    }

    async loadChatHistory(options = {}) {
      const context = this.getChatContext();

      if (!context.campaignId || !context.roomId) {
        return;
      }

      try {
        const result = await this.fetchRoomChatHistory(options);
        if (result?.success && result.data?.messages) {
          this.renderRoomChatHistory(result);
          this.prefetchSessionViews();
          this.prefetchConnectedRoomContext();
        }
      } catch (error) {
        console.error('Failed to load chat history:', error);
        // Don't show error message in chat, just log to console
        // The chat interface will still work for new messages
      }
    }

    async postChatMessage(campaignId, roomId, speaker, message, characterId = null, options = {}) {
      const supportsStreaming = typeof ReadableStream !== 'undefined';
      const shouldStream = supportsStreaming && !options.suppressGm;
      const chatTarget = this.buildChatRenderTarget(options.target || {
        view: 'room',
        channelKey: options.channelKey,
        context: options.context,
      });
      const response = await fetch(`/api/campaign/${campaignId}/room/${roomId}/chat`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({
          speaker,
          message,
          type: 'player',
          character_id: characterId,
          channel: chatTarget.channelKey,
          stream: shouldStream,
          client_request_id: options.clientRequestId || '',
          suppress_gm: Boolean(options.suppressGm),
          continue_gm: Boolean(options.continueGm),
        }),
      });

      if (!response.ok) {
        const result = await response.json().catch(() => ({}));
        throw new Error(result.error || `HTTP ${response.status}`);
      }

      const contentType = response.headers.get('content-type') || '';
      if (contentType.includes('application/x-ndjson') && response.body?.getReader) {
        return await this.consumeStreamedChatResponse(response, {
          ...options,
          target: chatTarget,
        });
      }

      const result = await response.json();
      if (!result.success) {
        throw new Error(result.error || 'Unknown error');
      }
      this.stateManager?.hexmap?.gameCoordinator?.applyAuthoritativeUpdate?.(result.data || result);
      if (Array.isArray(result.data?.turn_sequence)) {
        this.rememberRoomTurnSequence(result.data.turn_sequence, chatTarget.context, chatTarget.channelKey);
      }

      const pending = options.pendingRequest || null;
      if (pending) {
        this.settlePendingChatRequest(pending, {
          removePlayer: false,
          removePlaceholder: !result.data?.gm_response,
        });
      } else {
        this.appendChatLineToTarget(chatTarget, speaker, message, 'player');
      }

      const willReloadHistory = !result.data?.gm_response && !options.suppressGm && !options.continueGm;
      const npcInterjections = Array.isArray(result.data?.npc_interjections) ? result.data.npc_interjections : [];

      // Interleave NPC interjections directly after the matching harness "current speaker" log
      // so the live chat window matches the logical turn order without requiring a refresh.
      const pendingNpcBySpeaker = (!willReloadHistory && npcInterjections.length)
        ? npcInterjections.reduce((map, npcMsg) => {
          const key = String(npcMsg?.speaker || '').trim().toLowerCase();
          if (!key) return map;
          if (!map.has(key)) map.set(key, []);
          map.get(key).push(npcMsg);
          return map;
        }, new Map())
        : null;

      if (result.data?.turn_logs?.length) {
        for (const logMsg of result.data.turn_logs) {
          this.appendChatLineToTarget(chatTarget, logMsg.speaker || 'System', logMsg.message || '', logMsg.type || 'system');

          if (pendingNpcBySpeaker) {
            const raw = String(logMsg?.message || '');
            const match = raw.match(/Room harness current speaker:\s*(.+?)\.\s*$/i);
            const speakerKey = match?.[1] ? match[1].trim().toLowerCase() : '';
            const batch = speakerKey ? pendingNpcBySpeaker.get(speakerKey) : null;
            if (Array.isArray(batch) && batch.length) {
              for (const npcMsg of batch) {
                this.appendChatLineToTarget(chatTarget, npcMsg.speaker, npcMsg.message, 'npc');
              }
              pendingNpcBySpeaker.delete(speakerKey);
            }
          }
        }
      }

      if (pendingNpcBySpeaker && pendingNpcBySpeaker.size) {
        for (const batch of pendingNpcBySpeaker.values()) {
          for (const npcMsg of batch) {
            this.appendChatLineToTarget(chatTarget, npcMsg.speaker, npcMsg.message, 'npc');
          }
        }
        pendingNpcBySpeaker.clear();
      }

      // If the server returned a GM response, append it directly.
      if (result.data?.gm_response) {
        this.renderPendingGmResponse(pending, result.data.gm_response);
      } else if (!options.suppressGm && !options.continueGm) {
        // Fallback: reload full chat history
        await this.loadChatHistory();
      }

      // If we reloaded history, we must append NPC interjections afterwards (otherwise they'd be wiped).
      if (willReloadHistory && npcInterjections.length) {
        for (const npcMsg of npcInterjections) {
          this.appendChatLineToTarget(chatTarget, npcMsg.speaker, npcMsg.message, 'npc');
        }
      }

      const questHexmap = this.stateManager?.hexmap || null;
      const questCampaignId = questHexmap?.resolveCampaignId?.() || Number(questHexmap?.launchContext?.campaign_id || 0) || null;
      const questCharacterId = Number(questHexmap?.launchContext?.character_id || 0);
      let questJournalRefreshed = false;
      if (result.data?.quest_updates?.length) {
        console.warn('Quest journal debug: room chat received quest updates', {
          campaignId: questCampaignId,
          characterId: questCharacterId,
          questUpdateCount: result.data.quest_updates.length,
          questIds: result.data.quest_updates.map((update) => update?.quest_id || update?.quest_key || update?.quest_name || 'unknown'),
        });
        await questHexmap?.applyQuestUpdates?.(result.data.quest_updates);
        questJournalRefreshed = true;
      }

      if (!questJournalRefreshed && typeof questHexmap?.refreshQuestJournalFromApi === 'function') {
        console.warn('Quest journal debug: room chat response had no quest updates, refreshing journal from API', {
          campaignId: questCampaignId,
          characterId: questCharacterId,
        });
        await questHexmap.refreshQuestJournalFromApi();
      }

      // Handle navigation: if the GM triggered a location change, inject the
      // new room/entities/connections into the live dungeon data and switch.
      if (result.data?.navigation?.target_room_id) {
        this.handleNavigationResult(result.data.navigation);
      }

      const pinnedRoomId = this.resolvePinnedChatRoomTarget(chatTarget?.context?.roomId, roomId);
      if (pinnedRoomId && this.loadActiveRoomView) {
        this.loadActiveRoomView(pinnedRoomId, { force: true, preserveExisting: true });
      }

      this.invalidateChatCaches({
        room: true,
        sessionViews: ['narrative', 'party', 'gm-private', 'system-log'],
      });
      options.onPrimaryResponse?.(result);
      this.logChatTimingSummary(result, pending);
      this.prefetchSessionViews();
      return result;
    }

    async consumeStreamedChatResponse(response, options = {}) {
      const reader = response.body.getReader();
      const decoder = new TextDecoder();
      let buffer = '';
      let completeResult = null;
      let primaryReleased = false;
      const pending = options.pendingRequest || null;
      const chatTarget = pending?.target || this.buildChatRenderTarget(options.target || {
        view: 'room',
        channelKey: options.channelKey,
        context: options.context,
      });
      const releasePrimary = (payload = null) => {
        if (primaryReleased) return;
        primaryReleased = true;
        options.onPrimaryResponse?.(payload);
      };

      while (true) {
        const { value, done } = await reader.read();
        buffer += decoder.decode(value || new Uint8Array(), { stream: !done });

        let newlineIndex = buffer.indexOf('\n');
        while (newlineIndex !== -1) {
          const line = buffer.slice(0, newlineIndex).trim();
          buffer = buffer.slice(newlineIndex + 1);

          if (line) {
            let event;
            try {
              event = JSON.parse(line);
            } catch (error) {
              console.warn('Skipping invalid streamed chat event', error);
              event = null;
            }

            if (event) {
              if (event.type === 'player_ack' && event.data) {
                if (pending) {
                  const playerLine = this.isChatTargetVisible(pending.target) ? this.findChatLineById(pending.playerLineId) : null;
                  if (playerLine) {
                    this.appendChatLine(event.data.speaker || 'You', event.data.message || '', event.data.type || 'player', {
                      replaceLine: playerLine,
                      lineId: pending.playerLineId,
                      pending: false,
                      transient: false,
                    });
                  }
                } else {
                  this.appendChatLineToTarget(chatTarget, event.data.speaker || 'You', event.data.message || '', event.data.type || 'player');
                }
              } else if (event.type === 'thinking' && event.data) {
                const thinkingSpeaker = event.data.phase === 'npc-reactions'
                  ? 'Narrator'
                  : (event.data.speaker || '');
                this.updatePendingChatProgress(
                  pending,
                  event.data.message || 'Game Master is thinking...',
                  event.data.phase || '',
                  {
                    speaker: thinkingSpeaker,
                    role: thinkingSpeaker === 'Narrator' ? 'Narrator' : '',
                  }
                );
              } else if (event.type === 'gm_response' && event.data) {
                this.renderPendingGmResponse(pending, event.data);
                releasePrimary(event.data);
              } else if (event.type === 'system_message' && event.data) {
                this.appendChatLineToTarget(chatTarget, event.data.speaker || 'System', event.data.message || '', event.data.type || 'system');
                const turnRole = String(event.data.turn_role || '').trim().toLowerCase();
                const turnName = String(event.data.turn_name || '').trim();
                if (pending && turnName && ['narrator', 'gm', 'npc'].includes(turnRole)) {
                  pending.progressPhase = 'speaking';
                  pending.progressSpeaker = turnName;
                  pending.progressRole = turnRole === 'gm'
                    ? 'GM'
                    : (turnRole === 'narrator' ? 'Narrator' : 'NPC');
                  this.syncChatTurnStatus();
                }
              } else if (event.type === 'npc_interjection' && event.data) {
                this.appendChatLineToTarget(chatTarget, event.data.speaker, event.data.message, event.data.type || 'npc');
              } else if (event.type === 'complete') {
                const questHexmap = this.stateManager?.hexmap || null;
                const questCampaignId = questHexmap?.resolveCampaignId?.() || Number(questHexmap?.launchContext?.campaign_id || 0) || null;
                const questCharacterId = Number(questHexmap?.launchContext?.character_id || 0);
                console.error('Quest journal debug: streamed complete event received', {
                  campaignId: questCampaignId,
                  characterId: questCharacterId,
                  eventKeys: event.data && typeof event.data === 'object' ? Object.keys(event.data) : [],
                });
                completeResult = {
                  success: true,
                  data: event.data || {},
                };
                this.stateManager?.hexmap?.gameCoordinator?.applyAuthoritativeUpdate?.(completeResult.data || completeResult);
                console.error('Quest journal debug: streamed complete payload summary', {
                  campaignId: questCampaignId,
                  characterId: questCharacterId,
                  hasQuestUpdatesArray: Array.isArray(completeResult.data?.quest_updates),
                  questUpdateCount: Array.isArray(completeResult.data?.quest_updates) ? completeResult.data.quest_updates.length : null,
                  hasRefreshQuestJournal: typeof questHexmap?.refreshQuestJournalFromApi === 'function',
                  hasGmResponse: Boolean(completeResult.data?.gm_response),
                  hasNpcInterjections: Array.isArray(completeResult.data?.npc_interjections) ? completeResult.data.npc_interjections.length : 0,
                });
                if (Array.isArray(completeResult.data?.turn_sequence)) {
                  this.rememberRoomTurnSequence(completeResult.data.turn_sequence, chatTarget.context, chatTarget.channelKey);
                }
                if (completeResult.data?.navigation?.target_room_id) {
                  this.handleNavigationResult(completeResult.data.navigation);
                }
                let questJournalRefreshed = false;
                if (Array.isArray(completeResult.data?.quest_updates) && completeResult.data.quest_updates.length > 0) {
                  console.warn('Quest journal debug: streamed room chat received quest updates', {
                    campaignId: questCampaignId,
                    characterId: questCharacterId,
                    questUpdateCount: completeResult.data.quest_updates.length,
                    questIds: completeResult.data.quest_updates.map((update) => update?.quest_id || update?.quest_key || update?.quest_name || 'unknown'),
                  });
                  await questHexmap?.applyQuestUpdates?.(completeResult.data.quest_updates);
                  console.error('Quest journal debug: streamed quest update application finished', {
                    campaignId: questCampaignId,
                    characterId: questCharacterId,
                    questUpdateCount: completeResult.data.quest_updates.length,
                  });
                  questJournalRefreshed = true;
                }
                if (!questJournalRefreshed && typeof questHexmap?.refreshQuestJournalFromApi === 'function') {
                  console.warn('Quest journal debug: streamed room chat had no quest updates, refreshing journal from API', {
                    campaignId: questCampaignId,
                    characterId: questCharacterId,
                  });
                  await questHexmap.refreshQuestJournalFromApi();
                  console.error('Quest journal debug: streamed fallback journal refresh finished', {
                    campaignId: questCampaignId,
                    characterId: questCharacterId,
                  });
                }
                this.settlePendingChatRequest(pending, {
                  removePlayer: false,
                  removePlaceholder: !Boolean(completeResult.data?.gm_response),
                });
                releasePrimary(completeResult);
              } else if (event.type === 'error') {
                console.error('[RoomChat] streamed error event', {
                  requestId: pending?.requestId || null,
                  roomId: pending?.roomId || chatTarget?.context?.roomId || null,
                  campaignId: chatTarget?.context?.campaignId || null,
                  status: Number(event.status || event?.debug?.status || 0) || null,
                  error: event.error || event?.data?.error || null,
                  debug: event.debug || null,
                  event,
                });
                this.settlePendingChatRequest(pending, {
                  removePlayer: false,
                  removePlaceholder: true,
                });
                releasePrimary();
                const errorMessage = event.error || event?.data?.error || 'An error occurred';
                const debugId = String(event?.debug?.debug_id || '').trim();
                const error = new Error(debugId ? `${errorMessage} [debug ${debugId}]` : errorMessage);
                error.status = Number(event.status || event?.debug?.status || 0) || null;
                error.streamEvent = event;
                throw error;
              }
            }
          }

          newlineIndex = buffer.indexOf('\n');
        }

        if (done) {
          break;
        }
      }

      releasePrimary(completeResult);
      if (!completeResult) {
        throw new Error('Incomplete streamed chat response');
      }

      const pinnedRoomId = this.resolvePinnedChatRoomTarget(chatTarget?.context?.roomId);
      if (pinnedRoomId && this.loadActiveRoomView) {
        this.loadActiveRoomView(pinnedRoomId, { force: true, preserveExisting: true });
      }

      this.invalidateChatCaches({
        room: true,
        sessionViews: ['narrative', 'party', 'gm-private', 'system-log'],
      });
      this.logChatTimingSummary(completeResult, pending);
      this.prefetchSessionViews();
      return completeResult;
    }

    /**
     * Handle a navigate_to_location result from the chat API.
     *
     * [THIN-CLIENT: server-authoritative] — reconciles server-returned room payload
     * into the local dungeonData presentation cache. The room, entities, and connections
     * all originate from the server response (nav.room, nav.entities, nav.connections).
     * This is NOT client-originated state creation.
     *
     * Injects the new room, entities, and connections into the live dungeonData,
     * moves the player entity to the entry hex, and switches the active room.
     *
     * @param {object} nav - Navigation payload from the server:
     *   { target_room_id, destination, room, entities, connections, entry_hex }
     */
    handleNavigationResult(nav) {
      const hexmap = this.stateManager?.hexmap;
      if (!hexmap || !hexmap.dungeonData) {
        console.error('[Navigation] hexmap or dungeonData not available');
        return;
      }

      const targetRoomId = nav.target_room_id;
      const newRoom = nav.room;
      const newEntities = nav.entities || [];
      const newConnections = nav.connections || [];
      // Presentation-only contract: the client must render the server-authored
      // navigation payload as-is and must never synthesize or clear exits locally.
      // Missing navigation_capabilities is a server contract failure, not a client
      // reconciliation case.
      if (!Array.isArray(nav.navigation_capabilities)) {
        throw new Error('Navigation receipt contract violation: navigation_capabilities is required for client rendering.');
      }
      const navigationCapabilities = nav.navigation_capabilities;
      const entryHex = nav.entry_hex || { q: 0, r: 0 };

      console.log('[Navigation] Transitioning to:', targetRoomId, nav.destination);

      if (nav.dungeon_switch?.map_id) {
        this.appendChatLine('System', `🗺️ Traveling to ${nav.destination || targetRoomId}...`, 'system');
        this.navigateToDungeonContext(nav.dungeon_switch);
        return;
      }

      // 1. Inject the new room into dungeonData.rooms (keyed by room_id).
      if (newRoom && targetRoomId) {
        hexmap.dungeonData.rooms[targetRoomId] = newRoom;
      }

      // 2. Append new entities to dungeonData.entities.
      if (!Array.isArray(hexmap.dungeonData.entities)) {
        hexmap.dungeonData.entities = [];
      }
      for (const entity of newEntities) {
        // Avoid duplicates by instance_id.
        const existingIdx = hexmap.dungeonData.entities.findIndex(
          (e) => (e.instance_id || e.entity_instance_id) === (entity.instance_id || entity.entity_instance_id)
        );
        if (existingIdx === -1) {
          hexmap.dungeonData.entities.push(entity);
        }
      }

      // 3. Append new connections to dungeonData.connections.
      if (!Array.isArray(hexmap.dungeonData.connections)) {
        hexmap.dungeonData.connections = [];
      }
      for (const conn of newConnections) {
        // Avoid duplicate connections.
        const connId = conn.connection_id || `${conn.from_room}_${conn.to_room}`;
        const exists = hexmap.dungeonData.connections.some(
          (c) => (c.connection_id || `${c.from_room}_${c.to_room}`) === connId
        );
        if (!exists) {
          hexmap.dungeonData.connections.push(conn);
        }
      }

      // Keep active-room navigation strictly sourced from server navigation service.
      hexmap.dungeonData.navigation_capabilities = navigationCapabilities;

      // 4. Move the full party formation to the destination entry hex.
      const selectedEntity = hexmap.stateManager?.get('selectedEntity');
      const partyFormationOffsets = [
        { q: 0, r: 0 },
        { q: 1, r: 0 }, { q: -1, r: 0 }, { q: 0, r: 1 }, { q: 0, r: -1 }, { q: 1, r: -1 }, { q: -1, r: 1 },
        { q: 2, r: 0 }, { q: -2, r: 0 }, { q: 0, r: 2 }, { q: 0, r: -2 }, { q: 2, r: -1 }, { q: -2, r: 1 },
      ];
      const resolvePartyOffset = (index) => partyFormationOffsets[index] || partyFormationOffsets[index % partyFormationOffsets.length];
      const destinationQ = Number(entryHex.q);
      const destinationR = Number(entryHex.r);

      let anchorEntityRef = String(selectedEntity?.dcEntityRef || '').trim();
      if (Array.isArray(hexmap.dungeonData.entities)) {
        const selectedEntityRef = String(selectedEntity?.dcEntityRef || '').trim();
        const selectedCharacterId = Number(selectedEntity?.dcCharacterId || 0) || null;
        const launchCharacterId = Number(
          hexmap?.launchContext?.character_id
          || hexmap?.launchCharacter?.character_id
          || hexmap?.launchCharacter?.id
          || 0
        ) || null;
        const isPartyEntity = (entity) => {
          const rawType = String(entity?.entity_type || '').trim().toLowerCase();
          const metadata = entity?.state?.metadata || {};
          const entityRef = String(entity?.instance_id || entity?.entity_instance_id || entity?.id || '').trim();
          const entityCharacterId = Number(metadata?.character_id || entity?.character_id || 0) || null;
          if (selectedEntityRef !== '' && entityRef === selectedEntityRef) {
            return true;
          }
          if (selectedCharacterId && entityCharacterId === selectedCharacterId) {
            return true;
          }
          if (launchCharacterId && entityCharacterId === launchCharacterId) {
            return true;
          }
          if (rawType === 'player_character' || rawType === 'player') {
            return true;
          }
          const team = String(metadata?.team || '').trim().toLowerCase();
          return team === 'ally' || team === 'player';
        };
        const partyEntities = hexmap.dungeonData.entities.filter(isPartyEntity);
        partyEntities.sort((left, right) => {
          const leftRef = String(left?.instance_id || left?.entity_instance_id || left?.id || '').trim();
          const rightRef = String(right?.instance_id || right?.entity_instance_id || right?.id || '').trim();
          const leftMeta = left?.state?.metadata || {};
          const rightMeta = right?.state?.metadata || {};
          const leftCharacterId = Number(leftMeta?.character_id || left?.character_id || 0) || null;
          const rightCharacterId = Number(rightMeta?.character_id || right?.character_id || 0) || null;
          if (selectedEntityRef && leftRef === selectedEntityRef) {
            return -1;
          }
          if (selectedEntityRef && rightRef === selectedEntityRef) {
            return 1;
          }
          if (selectedCharacterId && leftCharacterId === selectedCharacterId) {
            return -1;
          }
          if (selectedCharacterId && rightCharacterId === selectedCharacterId) {
            return 1;
          }
          const leftType = String(left?.entity_type || '').trim().toLowerCase();
          const rightType = String(right?.entity_type || '').trim().toLowerCase();
          const leftIsPc = leftType === 'player_character' || leftType === 'player';
          const rightIsPc = rightType === 'player_character' || rightType === 'player';
          if (leftIsPc !== rightIsPc) {
            return leftIsPc ? -1 : 1;
          }
          return leftRef.localeCompare(rightRef);
        });

        partyEntities.forEach((entity, index) => {
          const offset = resolvePartyOffset(index);
          entity.placement = {
            ...(entity?.placement || {}),
            room_id: targetRoomId,
            hex: { q: destinationQ + offset.q, r: destinationR + offset.r },
          };
        });

        if (!anchorEntityRef && partyEntities[0]) {
          anchorEntityRef = String(
            partyEntities[0]?.instance_id
            || partyEntities[0]?.entity_instance_id
            || partyEntities[0]?.id
            || ''
          ).trim();
        }
      }
      if (selectedEntity) {
        // Deselect before room switch.
        hexmap.deselectEntity();
      }

      this.synchronizeVisualStateForNavigation(hexmap, targetRoomId, newRoom, newConnections, entryHex);

      hexmap.persistLaunchLocationContext?.(
        targetRoomId,
        destinationQ,
        destinationR,
        anchorEntityRef || null
      );

      // 5. Show travel notification in chat.
      this.appendChatLine('System', `🗺️ Traveling to ${nav.destination || newRoom?.name || targetRoomId}...`, 'system');

      // 6. Switch to the new room (triggers full re-render, chat reload, banner).
      hexmap.setActiveRoom(targetRoomId);
      hexmap.updateLaunchLocationContext?.(targetRoomId, Number(entryHex.q), Number(entryHex.r));
      this.activateGameShellTab('view');
      if (targetRoomId && this.loadActiveRoomView) {
        this.loadActiveRoomView(targetRoomId, { force: true, preserveExisting: true });
      }

      // 7. Re-select the player entity in the new room.
      const newPlayerEntity = hexmap.findLaunchPlayerEntity();
      if (newPlayerEntity) {
        hexmap.selectEntity(newPlayerEntity);
        if (hexmap.launchCharacter) {
          hexmap.uiManager?.showLaunchCharacter?.(hexmap.launchCharacter);
        }
      }

      console.log('[Navigation] Room switch complete:', targetRoomId);
    }

    synchronizeVisualStateForNavigation(hexmap, targetRoomId, newRoom, newConnections, entryHex) {
      if (!hexmap || !targetRoomId) {
        return;
      }

      if (!hexmap.mapVisualState || typeof hexmap.mapVisualState !== 'object') {
        hexmap.mapVisualState = {};
      }
      const visualState = hexmap.mapVisualState;
      if (!visualState.map_meta || typeof visualState.map_meta !== 'object') {
        visualState.map_meta = {};
      }
      visualState.map_meta.active_room_id = targetRoomId;

      if (!visualState.topology || typeof visualState.topology !== 'object') {
        visualState.topology = {};
      }
      if (!visualState.topology.rooms || typeof visualState.topology.rooms !== 'object') {
        visualState.topology.rooms = {};
      }
      if (newRoom && typeof newRoom === 'object') {
        visualState.topology.rooms[targetRoomId] = newRoom;
      }

      if (!Array.isArray(visualState.topology.connections)) {
        visualState.topology.connections = [];
      }
      for (const conn of Array.isArray(newConnections) ? newConnections : []) {
        const connId = String(conn?.connection_id || `${conn?.from_room || ''}__${conn?.to_room || ''}`).trim();
        if (!connId) {
          continue;
        }
        const exists = visualState.topology.connections.some((candidate) => {
          const candidateId = String(candidate?.connection_id || `${candidate?.from_room || ''}__${candidate?.to_room || ''}`).trim();
          return candidateId === connId;
        });
        if (!exists) {
          visualState.topology.connections.push(conn);
        }
      }

      if (!visualState.occupants || typeof visualState.occupants !== 'object') {
        visualState.occupants = {};
      }
      if (!Array.isArray(visualState.occupants.party)) {
        visualState.occupants.party = [];
      }
      if (!Array.isArray(visualState.occupants.entities)) {
        visualState.occupants.entities = [];
      }

      const toOccupant = (entity) => {
        const placement = entity?.placement || {};
        const hex = placement?.hex || {};
        const roomId = String(placement?.room_id || '').trim();
        if (roomId !== targetRoomId) {
          return null;
        }
        const occupantType = String(entity?.entity_type || '').trim().toLowerCase();
        if (!['npc', 'player_character', 'player'].includes(occupantType)) {
          return null;
        }
        const metadata = entity?.state?.metadata || {};
        const occupantId = String(entity?.instance_id || entity?.entity_instance_id || entity?.id || '').trim();
        if (!occupantId) {
          return null;
        }
        return {
          occupant_id: occupantId,
          occupant_type: occupantType === 'player' ? 'player_character' : occupantType,
          room_id: targetRoomId,
          content_id: String(entity?.entity_ref?.content_id || '').trim(),
          label: String(
            metadata?.display_name
            || metadata?.name
            || entity?.display_name
            || entity?.name
            || occupantId
          ).trim(),
          character_id: Number(metadata?.character_id || entity?.character_id || 0) || null,
          placement: {
            q: Number(hex?.q || entryHex?.q || 0),
            r: Number(hex?.r || entryHex?.r || 0),
            orientation: String(placement?.orientation || metadata?.orientation || 'n').trim().toLowerCase() || 'n',
          },
          visible: entity?.state?.hidden !== true,
          state: entity?.state || {},
          presentation: {
            portrait_url: metadata?.portrait_url || metadata?.portrait || null,
            role: String(metadata?.role || '').trim(),
            badge: String(metadata?.team || '').trim(),
            sprite_id: String(metadata?.sprite_id || '').trim() || null,
          },
        };
      };

      const roomOccupants = (Array.isArray(hexmap.dungeonData?.entities) ? hexmap.dungeonData.entities : [])
        .map(toOccupant)
        .filter(Boolean);
      visualState.occupants.entities = [
        ...visualState.occupants.entities.filter((occupant) => String(occupant?.room_id || '') !== targetRoomId),
        ...roomOccupants,
      ];

      const partyOffsets = [
        { q: 0, r: 0 },
        { q: 1, r: 0 }, { q: -1, r: 0 }, { q: 0, r: 1 }, { q: 0, r: -1 }, { q: 1, r: -1 }, { q: -1, r: 1 },
        { q: 2, r: 0 }, { q: -2, r: 0 }, { q: 0, r: 2 }, { q: 0, r: -2 }, { q: 2, r: -1 }, { q: -2, r: 1 },
      ];
      visualState.occupants.party = visualState.occupants.party.map((occupant, index) => {
        const offset = partyOffsets[index] || partyOffsets[index % partyOffsets.length];
        return {
          ...occupant,
          room_id: targetRoomId,
          placement: {
            ...(occupant?.placement || {}),
            q: Number(entryHex?.q || 0) + offset.q,
            r: Number(entryHex?.r || 0) + offset.r,
          },
        };
      });
    }

    navigateToDungeonContext(dungeonSwitch) {
      if (typeof window === 'undefined' || !window.location) {
        console.error('[Navigation] window.location not available for dungeon switch');
        return;
      }

      const hexmap = this.stateManager?.hexmap;
      const params = new URLSearchParams(window.location.search);
      const campaignId = hexmap?.resolveCampaignId?.() || params.get('campaign_id');
      const characterId = hexmap?.launchContext?.character_id || params.get('character_id');

      if (campaignId) {
        params.set('campaign_id', String(campaignId));
      }
      if (characterId) {
        params.set('character_id', String(characterId));
      }

      params.set('map_id', String(dungeonSwitch.map_id));
      params.set('room_id', String(dungeonSwitch.room_id || dungeonSwitch.target_room_id || ''));
      if (dungeonSwitch.dungeon_level_id) {
        params.set('dungeon_level_id', String(dungeonSwitch.dungeon_level_id));
      }
      if (dungeonSwitch.next_room_id) {
        params.set('next_room_id', String(dungeonSwitch.next_room_id));
      } else {
        params.delete('next_room_id');
      }
      params.delete('start_q');
      params.delete('start_r');

      window.location.assign(`${window.location.pathname}?${params.toString()}`);
    }

    buildChatRenderTarget(options = {}) {
      const context = options.context || this.getChatContext();
      return {
        view: options.view || this.activeSessionView || 'room',
        channelKey: options.channelKey || this.activeChannel || 'room',
        context: {
          campaignId: context?.campaignId || null,
          roomId: context?.roomId || null,
          characterId: context?.characterId || null,
        },
      };
    }

    isSameChatContext(left = {}, right = {}) {
      return String(left?.campaignId || '') === String(right?.campaignId || '')
        && String(left?.roomId || '') === String(right?.roomId || '')
        && String(left?.characterId || '') === String(right?.characterId || '');
    }

    isChatTargetVisible(target = {}) {
      const normalizedTarget = this.buildChatRenderTarget(target);
      if ((normalizedTarget.view || 'room') !== this.activeSessionView) {
        return false;
      }
      if (!this.isSameChatContext(normalizedTarget.context, this.getChatContext())) {
        return false;
      }
      if ((normalizedTarget.view || 'room') !== 'room') {
        return true;
      }
      return (normalizedTarget.channelKey || 'room') === (this.activeChannel || 'room');
    }

    appendChatLineToTarget(target, speaker, message, type = 'npc', options = {}) {
      const normalizedTarget = this.buildChatRenderTarget(target);
      const lineRecord = {
        speaker: speaker || '',
        message: message || '',
        type: type || 'npc',
        transient: Boolean(options.transient),
        lineId: options.lineId || '',
        messageId: Number.isFinite(Number(options.messageId)) ? Number(options.messageId) : null,
        sourceMessageId: Number.isFinite(Number(options.sourceMessageId)) ? Number(options.sourceMessageId) : null,
        created: Number.isFinite(Number(options.created)) ? Number(options.created) : 0,
        messageClass: String(options.messageClass || '').trim(),
      };

      let line = null;
      if (this.isChatTargetVisible(normalizedTarget)) {
        line = this.appendChatLine(speaker, message, type, {
          ...options,
          suppressRemember: true,
        });
      }

      if (!lineRecord.transient) {
        this.rememberChatLines(normalizedTarget.view, [lineRecord], {
          context: normalizedTarget.context,
          channelKey: normalizedTarget.channelKey,
        });
      }

      return line;
    }

    resolveMessageClassCssToken(messageClass = '') {
      return String(messageClass || '')
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9_-]+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
    }

    appendChatLine(speaker, message, type = 'npc', options = {}) {
      const log = this.elements.chatLog;
      if (!log) {
        return null;
      }

      const existingLine = options.replaceLine || (options.lineId ? this.findChatLineById(options.lineId) : null);
      if (!existingLine && !options.lineId) {
        const lastLine = log.lastElementChild;
        if (
          lastLine
          && lastLine.dataset?.speaker === (speaker || '')
          && lastLine.dataset?.message === (message || '')
          && lastLine.dataset?.type === (type || 'npc')
          && lastLine.dataset?.transient !== '1'
        ) {
          return lastLine;
        }
      }
      const line = existingLine || document.createElement('div');
      line.innerHTML = '';
      line.className = `chat-line chat-line--${type}`;
      line.classList.toggle('chat-line--pending', Boolean(options.pending));
      const messageClassToken = this.resolveMessageClassCssToken(options.messageClass);
      if (messageClassToken !== '') {
        line.classList.add(`chat-line--message-class-${messageClassToken}`);
      }

      if (speaker) {
        const name = document.createElement('span');
        name.className = 'chat-line__speaker';
        name.textContent = `${speaker}:`;
        line.appendChild(name);
      }

      const text = document.createElement('span');
      text.textContent = message;
      line.appendChild(text);
      line.dataset.speaker = speaker || '';
      line.dataset.message = message || '';
      line.dataset.type = type || 'npc';
      if (options.lineId) {
        line.dataset.lineId = options.lineId;
      } else {
        delete line.dataset.lineId;
      }
      if (options.messageId) {
        line.dataset.messageId = String(options.messageId);
      } else {
        delete line.dataset.messageId;
      }
      if (options.sourceMessageId) {
        line.dataset.sourceMessageId = String(options.sourceMessageId);
      } else {
        delete line.dataset.sourceMessageId;
      }
      if (options.created) {
        line.dataset.created = String(options.created);
      } else {
        delete line.dataset.created;
      }
      if (options.messageClass) {
        line.dataset.messageClass = String(options.messageClass);
      } else {
        delete line.dataset.messageClass;
      }
      line.dataset.transient = options.transient ? '1' : '0';

      if (!existingLine) {
        log.appendChild(line);
      }
      this.scrollChatToBottom();
      this.updateChatSummary();
      if (!options.transient && !options.suppressRemember) {
        this.syncCurrentChatViewState();
      }
      return line;
    }

    findChatLineById(lineId) {
      if (!lineId || !this.elements.chatLog) {
        return null;
      }
      return Array.from(this.elements.chatLog.querySelectorAll('.chat-line'))
        .find((line) => line.dataset.lineId === lineId) || null;
    }

    removeChatLineById(lineId) {
      const line = this.findChatLineById(lineId);
      if (!line) {
        return;
      }
      line.remove();
      this.updateChatSummary();
      this.syncCurrentChatViewState();
    }

    removeRememberedChatLineById(target, lineId) {
      if (!lineId) {
        return;
      }
      const normalizedTarget = this.buildChatRenderTarget(target);
      const key = this.buildChatViewStateKey(
        normalizedTarget.view,
        normalizedTarget.context,
        normalizedTarget.channelKey
      );
      if (!key) {
        return;
      }
      const existing = this.chatViewStateCache.get(key) || [];
      const filtered = existing.filter((line) => line?.lineId !== lineId);
      if (filtered.length === existing.length) {
        return;
      }
      this.chatViewStateCache.set(key, filtered);
    }

    buildPendingChatRequest(requestId, speaker, message, roomId, options = {}) {
      const includePlayer = options.includePlayer !== false;
      const includePlaceholder = options.includePlaceholder !== false;
      const placeholderText = options.placeholderText || '...';
      const placeholderSpeaker = options.placeholderSpeaker || 'Game Master';
      const placeholderType = options.placeholderType || 'npc';
      const target = this.buildChatRenderTarget(options.target || {
        context: options.context,
        channelKey: options.channelKey,
        view: options.view,
      });
      const startedAt = (typeof performance !== 'undefined' && typeof performance.now === 'function')
        ? performance.now()
        : Date.now();
      const playerLineId = `chat-player-${requestId}`;
      const gmProgressLineId = `chat-gm-progress-${requestId}`;
      const gmResponseLineId = `chat-gm-${requestId}`;
      const encounterPrefixRegex = /^Turn\s+(?:\d+|\?):\s+Round\s+(?:\d+|\?):\s+(?:Actor\s+)?[^:]+:\s+/u;
      const trimmedPlayerMessage = String(message || '').trim();
      const pendingPrefix = speaker === 'Game Master'
        ? 'Turn ?: Round ?: Game Master: '
        : `Turn ?: Round ?: Actor ${speaker}: `;
      const pendingPlayerMessage = encounterPrefixRegex.test(trimmedPlayerMessage)
        ? message
        : `${pendingPrefix}${trimmedPlayerMessage}`;

      const trimmedPlaceholderText = String(placeholderText || '').trim();
      const pendingPlaceholderPrefix = placeholderSpeaker === 'Game Master'
        ? 'Turn ?: Round ?: Game Master: '
        : `Turn ?: Round ?: Actor ${placeholderSpeaker}: `;
      const pendingPlaceholderText = encounterPrefixRegex.test(trimmedPlaceholderText)
        ? placeholderText
        : `${pendingPlaceholderPrefix}${trimmedPlaceholderText || '...'}`;

      if (includePlayer) {
        this.appendChatLineToTarget(target, speaker, pendingPlayerMessage, 'player', {
          lineId: playerLineId,
          pending: true,
        });
      }
      if (includePlaceholder) {
        this.appendChatLineToTarget(target, placeholderSpeaker, pendingPlaceholderText, placeholderType, {
          lineId: gmProgressLineId,
          pending: true,
          transient: true,
        });
      }
      const pending = {
        requestId,
        roomId,
        startedAt,
        playerLineId: includePlayer ? playerLineId : '',
        gmProgressLineId: includePlaceholder ? gmProgressLineId : '',
        gmResponseLineId,
        target,
        placeholderSpeaker,
        placeholderType,
        progressPhase: '',
        progressText: '',
        progressSpeaker: '',
        progressRole: '',
      };
      this.pendingChatRequests.set(requestId, pending);
      this.syncChatTurnStatus();
      return pending;
    }

    updateQueuedChatStatus(count = 0) {
      if (count <= 0) {
        this.removeChatLineById('chat-gm-queue-status');
        return;
      }
      const label = count === 1
        ? '1 message queued for the next response turn.'
        : `${count} messages queued for the next response turn.`;
      this.appendChatLine('System', label, 'system', {
        lineId: 'chat-gm-queue-status',
        pending: true,
        transient: true,
      });
    }

    settlePendingChatRequest(pending, options = {}) {
      if (!pending) {
        return;
      }
      if (options.removePlayer) {
        if (this.isChatTargetVisible(pending.target)) {
          this.removeChatLineById(pending.playerLineId);
        } else {
          this.removeRememberedChatLineById(pending.target, pending.playerLineId);
        }
      } else if (pending.playerLineId) {
        const playerLine = this.isChatTargetVisible(pending.target) ? this.findChatLineById(pending.playerLineId) : null;
        if (playerLine) {
          playerLine.classList.remove('chat-line--pending');
          playerLine.dataset.transient = '0';
        }
      }

      this.removeChatLineById(pending.gmProgressLineId);
      this.pendingChatRequests.delete(pending.requestId);
      this.syncChatTurnStatus();
    }

    updatePendingChatProgress(pending, text, phase = '', actor = {}) {
      if (!pending) {
        return;
      }
      let nextText = text || '...';
      const progressSpeaker = String(actor.speaker || pending.progressSpeaker || pending.placeholderSpeaker || 'Game Master').trim();
      const progressRole = String(actor.role || pending.progressRole || '').trim();
      if (progressSpeaker && progressSpeaker !== 'Game Master') {
        nextText = String(nextText).replace(/\bGame Master\b/g, progressSpeaker);
      }
      this.appendChatLineToTarget(
        pending.target,
        progressSpeaker || 'Game Master',
        nextText,
        pending.placeholderType || 'npc',
        {
          lineId: pending.gmProgressLineId,
          pending: true,
          transient: true,
        }
      );
      const line = this.isChatTargetVisible(pending.target) ? this.findChatLineById(pending.gmProgressLineId) : null;
      if (line) {
        if (phase) {
          line.dataset.phase = phase;
        } else {
          delete line.dataset.phase;
        }
      }
      pending.progressPhase = phase || '';
      pending.progressText = nextText;
      pending.progressSpeaker = progressSpeaker;
      pending.progressRole = progressRole;
      this.syncChatTurnStatus();
    }

    renderPendingGmResponse(pending, response) {
      if (!response) {
        return;
      }
      const visibleMessage = this.resolveVisibleGmResponseMessage(response);
      if (this.isChatTargetVisible(pending?.target || {})) {
        this.removeChatLineById(pending?.gmProgressLineId || '');
      }
      this.appendChatLineToTarget(pending?.target || null, response.speaker || 'Game Master', visibleMessage, response.type || 'npc', {
        lineId: pending?.gmResponseLineId || '',
        pending: false,
        transient: false,
      });
      if (pending) {
        pending.progressPhase = 'responding';
        pending.progressText = visibleMessage;
        pending.progressSpeaker = response.speaker || 'Game Master';
        pending.progressRole = 'GM';
        this.syncChatTurnStatus();
      }
    }

    resolveVisibleGmResponseMessage(response = {}) {
      const directMessage = String(response.message || response.text || response.narrative || response.gm_payload?.narrative || '').trim();
      if (directMessage) {
        return directMessage;
      }

      const actionNames = Array.isArray(response.mechanical_actions)
        ? response.mechanical_actions
          .map((action) => String(action?.name || action?.type || '').trim())
          .filter(Boolean)
        : [];
      if (actionNames.length) {
        return `Game Master update: resolved ${actionNames.join(', ')}.`;
      }

      return 'Game Master update: the situation shifts.';
    }

    getVisiblePendingChatRequest() {
      const pendingEntries = Array.from(this.pendingChatRequests.values());
      for (let index = pendingEntries.length - 1; index >= 0; index -= 1) {
        const pending = pendingEntries[index];
        if (pending && this.isChatTargetVisible(pending.target)) {
          return pending;
        }
      }
      return pendingEntries.length ? pendingEntries[pendingEntries.length - 1] : null;
    }

    getPendingTurnDescriptor(pending) {
      const target = pending?.target || {};
      const rawSpeaker = String(pending?.progressSpeaker || pending?.placeholderSpeaker || '').trim();
      const rawRole = String(pending?.progressRole || '').trim().toLowerCase();
      const normalizedSpeaker = rawSpeaker.toLowerCase();
      const placeholderType = String(pending?.placeholderType || '').trim().toLowerCase();

      if (rawRole === 'narrator') {
        return { role: 'Narrator', name: rawSpeaker || 'Narrator' };
      }
      if (rawRole === 'gm') {
        return { role: 'GM', name: rawSpeaker || 'Game Master' };
      }
      if (rawRole === 'npc') {
        return { role: 'NPC', name: rawSpeaker || 'NPC' };
      }
      if (target.view === 'narrative' || placeholderType === 'narrative') {
        return { role: 'Narrator', name: rawSpeaker || 'Narrator' };
      }
      if (placeholderType === 'player') {
        return { role: 'Character', name: rawSpeaker || 'Character' };
      }
      if (normalizedSpeaker === 'game master' || normalizedSpeaker === 'gm') {
        return { role: 'GM', name: rawSpeaker || 'Game Master' };
      }
      if (normalizedSpeaker === 'narrator') {
        return { role: 'Narrator', name: rawSpeaker || 'Narrator' };
      }
      if (rawSpeaker !== '') {
        return { role: 'NPC', name: rawSpeaker };
      }
      return { role: 'Narrator', name: 'Narrator' };
    }

    buildPendingTurnMeta(pending, descriptor) {
      const phase = String(pending?.progressPhase || '').trim().toLowerCase();
      if (phase === 'reviewing-room') {
        return `${descriptor.role} turn: reviewing the room and your latest input...`;
      }
      if (phase === 'updating-conversation') {
        return `${descriptor.role} turn: updating the conversation state...`;
      }
      if (phase === 'syncing-context') {
        return `${descriptor.role} turn: syncing the scene context...`;
      }
      if (phase === 'checking-reactions') {
        return `${descriptor.role} turn: checking who is active in the scene...`;
      }
      if (phase === 'drafting-response' || phase === 'thinking') {
        return `${descriptor.role} turn: preparing the scene...`;
      }
      if (phase === 'npc-reactions') {
        return `${descriptor.role} turn: acting in initiative order...`;
      }
      if (phase === 'responding' || phase === 'speaking') {
        return `${descriptor.role} turn: responding now...`;
      }
      if (phase === 'queued') {
        return `${descriptor.role} turn: queued for the next response cycle...`;
      }
      return `${descriptor.role} turn in progress.`;
    }

    rememberRoomTurnSequence(turnSequence = [], context = null, channelKey = null) {
      const targetContext = context || this.getChatContext();
      if (!targetContext?.campaignId || !targetContext?.roomId || !this.roomTurnSequenceCache) {
        return;
      }
      const cacheKey = this.buildRoomChatCacheKey(targetContext, channelKey || this.activeChannel || 'room');
      if (!Array.isArray(turnSequence) || turnSequence.length === 0) {
        this.roomTurnSequenceCache.delete(cacheKey);
        return;
      }
      this.roomTurnSequenceCache.set(cacheKey, turnSequence.map((turn) => ({ ...turn })));
    }

    getRememberedRoomTurnSequence(context = null, channelKey = null) {
      const targetContext = context || this.getChatContext();
      if (!targetContext?.campaignId || !targetContext?.roomId || !this.roomTurnSequenceCache) {
        return [];
      }
      const cacheKey = this.buildRoomChatCacheKey(targetContext, channelKey || this.activeChannel || 'room');
      const sequence = this.roomTurnSequenceCache.get(cacheKey);
      return Array.isArray(sequence) ? sequence.map((turn) => ({ ...turn })) : [];
    }

    buildChatRoundOrderLines(pending = null) {
      const target = pending?.target || null;
      const targetContext = target?.context || this.getChatContext();
      const targetChannel = target?.channelKey || this.activeChannel || 'room';
      const rememberedSequence = this.getRememberedRoomTurnSequence(targetContext, targetChannel);
      const npcTurns = rememberedSequence
        .filter((turn) => String(turn?.role || '').toLowerCase() === 'npc')
        .map((turn) => ({
          role: 'npc',
          name: String(turn?.display_name || turn?.turn_name || turn?.actor_ref || 'NPC').trim() || 'NPC',
          initiative: Number.isFinite(Number(turn?.initiative_total)) ? Number(turn.initiative_total) : null,
        }));
      const fallbackNpcTurns = npcTurns.length > 0
        ? npcTurns
        : this.buildActiveRoomNpcTurnOrder(targetContext?.roomId || null);
      const orderedTurns = [
        { role: 'narrator', name: 'Narrator', initiative: null },
        ...(fallbackNpcTurns.length > 0 ? fallbackNpcTurns : [{ role: 'npc', name: 'NPC initiative order', initiative: null }]),
      ];
      const descriptor = pending ? this.getPendingTurnDescriptor(pending) : null;
      const activeRole = String(descriptor?.role || '').trim().toLowerCase();
      const activeName = String(descriptor?.name || '').trim().toLowerCase();

      const formatLines = (activeMatcher = null) => orderedTurns.map((turn, index) => {
        const initiativeSuffix = turn.role === 'npc' && Number.isFinite(turn.initiative)
          ? ` (initiative ${turn.initiative})`
          : '';
        const isActive = typeof activeMatcher === 'function' && activeMatcher(turn, index);
        return `Turn ${index + 1}: ${turn.name}${initiativeSuffix}${isActive ? ' - current' : ''}`;
      }).join('\n');

      return {
        currentRoundLabel: 'Current round order',
        currentRoundOrder: formatLines((turn) => {
          if (activeRole === 'gm') {
            return turn.role === 'gm';
          }
          if (activeRole === 'narrator') {
            return turn.role === 'narrator';
          }
          if (activeRole === 'npc') {
            return turn.role === 'npc' && String(turn.name || '').trim().toLowerCase() === activeName;
          }
          return false;
        }),
        nextRoundLabel: 'Next round order',
        nextRoundOrder: formatLines(),
      };
    }

    buildIdleChatTurnStatus() {
      if (this.activeSessionView !== 'room') {
        return null;
      }
      const roundOrder = this.buildChatRoundOrderLines();
      return {
        role: 'Player',
        name: 'You',
        meta: 'Player turn: write the next line or choose your next action.',
        currentRoundLabel: roundOrder.currentRoundLabel,
        currentRoundOrder: roundOrder.currentRoundOrder,
        nextRoundLabel: roundOrder.nextRoundLabel,
        nextRoundOrder: roundOrder.nextRoundOrder,
      };
    }

    setChatTurnStatus(status = null) {
      const container = this.elements.chatTurnStatus;
      const roleEl = this.elements.chatTurnRole;
      const nameEl = this.elements.chatTurnName;
      const metaEl = this.elements.chatTurnMeta;
      const currentRoundLabelEl = this.elements.chatTurnCurrentRoundLabel;
      const currentRoundOrderEl = this.elements.chatTurnCurrentRoundOrder;
      const nextRoundLabelEl = this.elements.chatTurnNextRoundLabel;
      const nextRoundOrderEl = this.elements.chatTurnNextRoundOrder;
      if (!container || !roleEl || !nameEl || !metaEl) {
        return;
      }

      if (!status) {
        container.hidden = true;
        if (this.lastChatTurnStatusKey !== 'hidden') {
          this.lastChatTurnStatusKey = 'hidden';
          console.info('[RoomChat] current turn', {
            hidden: true,
            view: this.activeSessionView,
            channel: this.activeChannel,
          });
        }
        return;
      }

      roleEl.textContent = status.role || 'System';
      nameEl.textContent = status.name || 'Unknown';
      metaEl.textContent = status.meta || 'Turn in progress.';
      if (currentRoundLabelEl) {
        currentRoundLabelEl.textContent = status.currentRoundLabel || 'Current round order';
      }
      if (currentRoundOrderEl) {
        currentRoundOrderEl.textContent = status.currentRoundOrder || '';
      }
      if (nextRoundLabelEl) {
        nextRoundLabelEl.textContent = status.nextRoundLabel || 'Next round order';
      }
      if (nextRoundOrderEl) {
        nextRoundOrderEl.textContent = status.nextRoundOrder || '';
      }
      container.hidden = false;

      const statusKey = [
        status.role || '',
        status.name || '',
        status.meta || '',
        status.currentRoundLabel || '',
        status.currentRoundOrder || '',
        status.nextRoundLabel || '',
        status.nextRoundOrder || '',
        this.activeSessionView || '',
        this.activeChannel || '',
      ].join('|');
      if (statusKey !== this.lastChatTurnStatusKey) {
        this.lastChatTurnStatusKey = statusKey;
        console.info('[RoomChat] current turn', {
          role: status.role || 'System',
          name: status.name || 'Unknown',
          meta: status.meta || 'Turn in progress.',
          view: this.activeSessionView,
          channel: this.activeChannel,
          pendingRequestId: status.pendingRequestId || null,
        });
      }
    }

    syncChatTurnStatus() {
      const pending = this.getVisiblePendingChatRequest();
      if (!pending) {
        this.setChatTurnStatus(this.buildIdleChatTurnStatus());
        return;
      }

      const descriptor = this.getPendingTurnDescriptor(pending);
      const roundOrder = this.buildChatRoundOrderLines(pending);
      this.setChatTurnStatus({
        role: descriptor.role,
        name: descriptor.name,
        meta: this.buildPendingTurnMeta(pending, descriptor),
        currentRoundLabel: roundOrder.currentRoundLabel,
        currentRoundOrder: roundOrder.currentRoundOrder,
        nextRoundLabel: roundOrder.nextRoundLabel,
        nextRoundOrder: roundOrder.nextRoundOrder,
        pendingRequestId: pending.requestId || '',
      });
    }

    normalizeResponderLookupText(value) {
      return String(value || '')
        .toLowerCase()
        .replace(/[^a-z0-9\s]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
    }

    buildActiveRoomNpcTurnOrder(roomId = null) {
      const hexmap = this.stateManager?.hexmap;
      const activeRoomId = roomId || hexmap?.resolveActiveRoomId?.() || null;
      const entities = Array.isArray(hexmap?.dungeonData?.entities) ? hexmap.dungeonData.entities : [];
      const initiativeOrder = Array.isArray(hexmap?.dungeonData?.game_state?.initiative_order)
        ? hexmap.dungeonData.game_state.initiative_order
        : [];
      const roomNpcs = entities.filter((entity) => (
        (entity?.placement?.room_id || null) === activeRoomId
        && String(entity?.entity_type || '').toLowerCase() === 'npc'
      ));
      const candidateMaps = new Map();
      const normalizeName = (value) => String(value || '').trim().toLowerCase();
      roomNpcs.forEach((entity) => {
        const metadata = entity?.state?.metadata || {};
        const displayName = String(metadata.display_name || metadata.name || entity?.display_name || entity?.name || '').trim();
        const keys = [
          entity?.instance_id,
          entity?.entity_instance_id,
          entity?.id,
          entity?.entity_id,
          entity?.entity_ref?.content_id,
          entity?.entity_ref?.id,
          metadata.entity_ref,
          metadata.entity_id,
          displayName,
        ];
        keys.forEach((key) => {
          const normalizedKey = normalizeName(key);
          if (normalizedKey && !candidateMaps.has(normalizedKey)) {
            candidateMaps.set(normalizedKey, entity);
          }
        });
      });

      const orderedTurns = [];
      const seenNames = new Set();
      initiativeOrder.forEach((participant) => {
        if (!participant || typeof participant !== 'object') {
          return;
        }
        const participantRoomId = String(participant.room_id || participant?.placement?.room_id || '').trim();
        if (activeRoomId && participantRoomId && participantRoomId !== activeRoomId) {
          return;
        }
        const matchedEntity = [
          participant.entity_ref,
          participant.entity_id,
          participant.participant_ref,
          participant.name,
        ].map(normalizeName).filter(Boolean).map((key) => candidateMaps.get(key)).find(Boolean) || null;
        if (!matchedEntity) {
          return;
        }
        const metadata = matchedEntity?.state?.metadata || {};
        const displayName = String(metadata.display_name || metadata.name || matchedEntity?.display_name || matchedEntity?.name || '').trim();
        const normalizedDisplayName = normalizeName(displayName);
        if (!displayName || seenNames.has(normalizedDisplayName)) {
          return;
        }
        seenNames.add(normalizedDisplayName);
        orderedTurns.push({
          role: 'npc',
          name: displayName,
          initiative: Number.isFinite(Number(participant?.initiative_total))
            ? Number(participant.initiative_total)
            : null,
        });
      });

      roomNpcs.forEach((entity) => {
        const metadata = entity?.state?.metadata || {};
        const displayName = String(metadata.display_name || metadata.name || entity?.display_name || entity?.name || '').trim();
        const normalizedDisplayName = normalizeName(displayName);
        if (!displayName || seenNames.has(normalizedDisplayName)) {
          return;
        }
        seenNames.add(normalizedDisplayName);
        orderedTurns.push({
          role: 'npc',
          name: displayName,
          initiative: null,
        });
      });

      return orderedTurns;
    }

    getActiveRoomNpcResponderNames(roomId = null) {
      return this.buildActiveRoomNpcTurnOrder(roomId)
        .map((turn) => String(turn?.name || '').trim())
        .filter(Boolean)
        .sort((left, right) => right.length - left.length);
    }

    resolvePendingResponder(message, options = {}) {
      const channelKey = options.channelKey || this.activeChannel || 'room';
      if (channelKey !== 'room') {
        return { speaker: 'Game Master', type: 'npc' };
      }

      const normalizedMessage = this.normalizeResponderLookupText(message);
      if (normalizedMessage) {
        for (const npcName of this.getActiveRoomNpcResponderNames(options.roomId)) {
          const normalizedNpcName = this.normalizeResponderLookupText(npcName);
          if (!normalizedNpcName) {
            continue;
          }
          const matcher = new RegExp(`(^|\\s)${normalizedNpcName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(\\s|$)`, 'i');
          if (matcher.test(normalizedMessage)) {
            return { speaker: npcName, type: 'npc' };
          }
        }
      }

      return { speaker: 'Game Master', type: 'npc' };
    }

    async flushDeferredRoomMessages(campaignId, roomId, characterId = null) {
      if (this.roomChatBusy || !this.roomChatDeferredMessages.length) {
        return;
      }
      const nextDeferred = this.roomChatDeferredMessages.shift() || null;
      this.updateQueuedChatStatus(this.roomChatDeferredMessages.length);
      if (!nextDeferred) {
        return;
      }
      this.roomChatBusy = true;
      const targetChannel = nextDeferred.channel || 'room';
      const targetRoomId = nextDeferred.roomId || roomId;
      const targetCampaignId = nextDeferred.campaignId || campaignId;
      const targetCharacterId = nextDeferred.characterId ?? characterId;
      const targetContext = {
        campaignId: targetCampaignId,
        roomId: targetRoomId,
        characterId: targetCharacterId,
      };
      const target = nextDeferred.target || this.buildChatRenderTarget({
        view: 'room',
        channelKey: targetChannel,
        context: targetContext,
      });
      const requestId = nextDeferred.requestId || `chat-followup-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
      const pendingRequest = nextDeferred.pendingRequest || this.buildPendingChatRequest(requestId, nextDeferred.speaker || '', nextDeferred.message || '', targetRoomId, {
        includePlayer: true,
        includePlaceholder: true,
        placeholderText: '...',
        placeholderSpeaker: 'Narrator',
        placeholderType: 'npc',
        target,
      });

      try {
        await this.postChatMessage(targetCampaignId, targetRoomId, nextDeferred.speaker || 'You', nextDeferred.message || '', targetCharacterId, {
          clientRequestId: requestId,
          pendingRequest,
          channelKey: targetChannel,
          context: targetContext,
          target,
        });
      } catch (error) {
        console.error('Failed to send queued room turn:', error);
        this.settlePendingChatRequest(pendingRequest, {
          removePlayer: true,
          removePlaceholder: true,
        });
        this.appendChatLine('System', `Failed to send queued turn: ${error.message}`, 'system');
      } finally {
        this.roomChatBusy = false;
        if (this.roomChatDeferredMessages.length > 0) {
          this.updateQueuedChatStatus(this.roomChatDeferredMessages.length);
          void this.flushDeferredRoomMessages(targetCampaignId, targetRoomId, targetCharacterId);
        }
      }
    }

    logChatTimingSummary(result, pending = null) {
      const timing = result?.data?.timing || null;
      const debugTrace = result?.data?.debug_trace || null;
      const elapsedMs = pending
        ? Math.round(((typeof performance !== 'undefined' && typeof performance.now === 'function')
          ? performance.now()
          : Date.now()) - pending.startedAt)
        : null;
      const totalMs = Number(timing?.total_ms ?? debugTrace?.total_ms ?? elapsedMs ?? 0);
      const gmStage = Array.isArray(debugTrace?.stages)
        ? debugTrace.stages.find((stage) => stage?.stage === 'gm.total' || stage?.stage === 'generate_gm_reply')
        : null;
      const cacheStage = Array.isArray(debugTrace?.stages)
        ? debugTrace.stages.find((stage) => stage?.stage === 'gm.response_cache')
        : null;
      const cacheHit = timing?.cache_hit ?? cacheStage?.meta?.cache_hit ?? cacheStage?.meta?.hit ?? null;
      console.info('[RoomChat] response telemetry', {
        requestId: pending?.requestId || result?.data?.client_request_id || null,
        roomId: pending?.roomId || this.stateManager?.hexmap?.resolveActiveRoomId?.() || null,
        turnLogKey: result?.data?.turn_log_key || result?.data?.turn_harness?.turn_log_key || null,
        totalMs,
        gmMs: timing?.gm_ms ?? gmStage?.duration_ms ?? null,
        cacheHit,
        stageCount: timing?.stage_count ?? (Array.isArray(debugTrace?.stages) ? debugTrace.stages.length : 0),
      });
    }

    scrollChatToBottom(options = {}) {
      const log = this.elements.chatLog;
      if (!log) {
        return;
      }

      const apply = () => {
        log.scrollTop = log.scrollHeight;
      };

      apply();
      if (options.defer) {
        requestAnimationFrame(() => requestAnimationFrame(apply));
      }
    }

    collectRenderedChatMessages() {
      const log = this.elements.chatLog;
      if (!log) {
        return [];
      }

      return Array.from(log.querySelectorAll('.chat-line'))
        .map((line) => this.normalizeChatLineRecord({
          transient: line.dataset.transient === '1',
          speaker: line.dataset.speaker || '',
          message: line.dataset.message || line.textContent || '',
          type: line.dataset.type || 'npc',
          lineId: line.dataset.lineId || '',
          messageId: line.dataset.messageId || null,
          sourceMessageId: line.dataset.sourceMessageId || null,
          created: line.dataset.created || 0,
          messageClass: line.dataset.messageClass || '',
        }))
        .filter((line) => !line.transient);
    }

    updateChatSummary(messages = null, options = {}) {
      const summary = this.elements.chatSummary;
      if (!summary) {
        return;
      }

      const source = Array.isArray(messages) ? messages : this.collectRenderedChatMessages();
      const normalized = source
        .map((msg) => ({
          speaker: String(msg?.speaker || '').trim(),
          message: String(msg?.message || '').trim(),
          type: String(msg?.type || '').trim().toLowerCase(),
        }))
        .filter((msg) => msg.message !== '');

      if (!normalized.length) {
        summary.textContent = options.emptyText || 'Quick summary: No conversation yet.';
        return;
      }

      const conversational = normalized.filter((msg) => msg.type !== 'system');
      const focus = (conversational.length ? conversational : normalized).slice(-3);
      const snippets = focus.map((msg) => {
        const speakerLabel = msg.speaker || (msg.type === 'player' ? 'You' : 'System');
        return `${speakerLabel}: ${this.truncateChatSummaryText(msg.message, 70)}`;
      });

      summary.textContent = `Quick summary: ${snippets.join(' | ')}`;
    }

    truncateChatSummaryText(message, maxLength = 70) {
      const text = String(message || '').replace(/\s+/g, ' ').trim();
      if (text.length <= maxLength) {
        return text;
      }
      return `${text.slice(0, Math.max(0, maxLength - 1)).trimEnd()}…`;
    }

    showServerUnavailable(message = 'Unable to connect to server. Please try again.') {
      const now = Date.now();
      if ((now - this.lastServerMessageAt) < this.serverMessageCooldownMs) {
        return;
      }

      this.lastServerMessageAt = now;

      if (this.elements.actionInstruction) {
        this.elements.actionInstruction.textContent = message;
      }

      this.appendChatLine('System', message, 'system');
    }

    // ===================================================================
    // Session view management (multi-tab chat system)
    // ===================================================================

    /**
     * Lazily initialize the ChatSessionApi when campaign is known.
     * @returns {ChatSessionApi|null}
     */
    ensureChatSessionApi() {
      const campaignId = this.stateManager?.hexmap?.resolveCampaignId?.() || null;
      if (!campaignId) return null;

      if (!this.chatSessionApi || this.chatSessionApi.campaignId !== campaignId) {
        this.chatSessionApi = new ChatSessionApi(campaignId);
      }
      return this.chatSessionApi;
    }

    async fetchSessionViewData(view, options = {}) {
      const { force = false } = options;
      const context = this.getChatContext();
      const cacheKey = this.buildSessionViewCacheKey(view, context);
      const shouldCache = view !== 'system-log';
      if (!cacheKey) {
        return null;
      }

      if (!force && shouldCache) {
        const cached = this.getCachedChatPayload(this.sessionViewCache, cacheKey);
        if (cached) {
          return cached;
        }
        if (this.sessionViewInflight.has(cacheKey)) {
          return this.sessionViewInflight.get(cacheKey);
        }
      }

      const api = this.ensureChatSessionApi();
      if (!api) {
        return null;
      }

      const request = (async () => {
        let data = null;

        switch (view) {
          case 'narrative': {
            const dungeonId = this.stateManager?.hexmap?.dungeonData?.id || null;
            data = await api.getCharacterNarrative(context.characterId, {
              dungeonId: dungeonId || undefined,
              roomId: context.roomId || undefined,
              limit: 50,
            });
            break;
          }

          case 'party':
            data = await api.getPartyChat({
              limit: 50,
              characterId: Number(context.characterId || 0),
            });
            break;

          case 'gm-private':
            data = await api.getGmPrivate(context.characterId, { limit: 50 });
            break;

          case 'system-log':
            data = await api.getSystemLog({ limit: 100 });
            break;
        }

        if (shouldCache) {
          this.setCachedChatPayload(this.sessionViewCache, cacheKey, data || { messages: [] });
        }
        return data;
      })();

      if (shouldCache) {
        this.sessionViewInflight.set(cacheKey, request);
      }

      try {
        return await request;
      } finally {
        if (shouldCache && this.sessionViewInflight.get(cacheKey) === request) {
          this.sessionViewInflight.delete(cacheKey);
        }
      }
    }

    renderSessionViewData(view, data) {
      const context = this.getChatContext();

      if (data && data.messages && data.messages.length > 0) {
        const incoming = data.messages.map((msg) => ({
          speaker: msg.speaker,
          message: msg.message,
          type: this.resolveSessionLineType(msg, view),
          messageId: msg.id || null,
          sourceMessageId: msg.source_message_id || null,
          created: msg.created || 0,
          messageClass: String(msg?.metadata?.message_class || '').trim(),
        }));
        const merged = this.rememberChatLines(view, incoming, { context });
        this.renderChatLineRecords(merged, view, { context });
        this.updateChatSummary(merged, {
          emptyText: 'Quick summary: No messages in this view yet.',
        });
      } else {
        const emptyMessages = {
          'narrative': 'Your story in this room has not yet begun...',
          'party': 'No party chatter yet. Say something!',
          'gm-private': 'No secret notes yet. Messages here go straight to the GM, and slash commands reply here too.',
          'system-log': 'No dice rolls yet.',
        };
        const remembered = this.getRememberedChatLines(view, { context });
        if (remembered.length > 0) {
          this.renderChatLineRecords(remembered, view, { context });
          this.updateChatSummary(remembered, {
            emptyText: 'Quick summary: No messages in this view yet.',
          });
        } else {
          this.renderChatLineRecords([], view, { context });
          this.appendChatLine('System', emptyMessages[view] || 'No messages.', 'system', {
            suppressRemember: true,
          });
          this.updateChatSummary([], {
            emptyText: 'Quick summary: No messages in this view yet.',
          });
        }
      }
      this.scrollChatToBottom({ defer: true });
    }

    prefetchSessionViews(views = ['narrative', 'party', 'gm-private', 'system-log']) {
      views.forEach((view) => {
        if (!view || view === this.activeSessionView || view === 'room') {
          return;
        }
        void this.fetchSessionViewData(view).catch((error) => {
          console.debug(`Skipped prefetch for ${view}:`, error?.message || error);
        });
      });
    }

    prefetchConnectedRoomContext(limit = 2) {
      const hexmap = this.stateManager?.hexmap;
      const campaignId = hexmap?.resolveCampaignId?.() || null;
      const currentRoomId = hexmap?.resolveActiveRoomId?.() || null;
      const characterId = Number(hexmap?.characterData?.id || 0) || null;
      const connections = typeof hexmap?.getVisualConnections === 'function'
        ? hexmap.getVisualConnections()
        : (Array.isArray(hexmap?.dungeonData?.connections) ? hexmap.dungeonData.connections : []);
      if (!campaignId || !currentRoomId || !connections.length) {
        return;
      }

      const nextRoomIds = [];
      connections.forEach((connection) => {
        if (connection?.is_passable === false) {
          return;
        }
        const fromRoomId = typeof hexmap?.getConnectionRoomId === 'function'
          ? hexmap.getConnectionRoomId(connection, 'from')
          : connection?.from_room;
        const toRoomId = typeof hexmap?.getConnectionRoomId === 'function'
          ? hexmap.getConnectionRoomId(connection, 'to')
          : connection?.to_room;
        if (fromRoomId === currentRoomId && toRoomId) {
          nextRoomIds.push(String(toRoomId));
        } else if (toRoomId === currentRoomId && fromRoomId) {
          nextRoomIds.push(String(fromRoomId));
        }
      });

      Array.from(new Set(nextRoomIds)).filter(Boolean).slice(0, limit).forEach((roomId) => {
        const context = { campaignId, roomId, characterId };
        void this.fetchRoomChatHistoryForContext(context, { channelKey: 'room' }).catch((error) => {
          console.debug(`Skipped connected-room chat warm for ${roomId}:`, error?.message || error);
        });
        void this.fetchRoomViewPayload(campaignId, roomId).catch((error) => {
          console.debug(`Skipped connected-room view warm for ${roomId}:`, error?.message || error);
        });
      });
    }

    /**
     * Set up click handlers for session view tabs.
     */
    setupSessionViewTabs() {
      const container = this.elements.chatSessionTabs;
      if (!container) return;

      container.addEventListener('click', (e) => {
        const tab = e.target.closest('.session-view-tab');
        if (!tab) return;

        const view = tab.dataset.view;
        if (!view || view === this.activeSessionView) return;

        this.switchSessionView(view);
      });
    }

    /**
     * Switch to a different session view.
     * @param {string} view — room | narrative | party | gm-private | system-log
     */
    switchSessionView(view) {
      this.activeSessionView = view;

      // Update tab active states.
      const container = this.elements.chatSessionTabs;
      if (container) {
        container.querySelectorAll('.session-view-tab').forEach(tab => {
          tab.classList.toggle('session-view-tab--active', tab.dataset.view === view);
        });
      }

      // Show/hide channel sub-tabs and indicator (only for room view).
      const channelTabs = this.elements.chatChannelTabs;
      const channelIndicator = this.elements.chatChannelIndicator;
      const quickActions = this.elements.chatQuickActions;
      if (channelTabs) channelTabs.style.display = view === 'room' ? '' : 'none';
      if (channelIndicator) channelIndicator.style.display = view === 'room' ? '' : 'none';
      if (quickActions) quickActions.style.display = view === 'room' ? '' : 'none';

      // Update panel title.
      const titles = {
        'room': 'Room Dialogue',
        'narrative': 'My Story',
        'party': 'Party Chat',
        'gm-private': 'GM Secret',
        'system-log': 'Dice Log',
      };
      if (this.elements.chatPanelTitle) {
        this.elements.chatPanelTitle.textContent = titles[view] || 'Chat';
      }

      // Update log border color.
      const log = this.elements.chatLog;
      if (log) {
        // Clear channel-type data attr for non-room views.
        if (view === 'room') {
          const channel = this.channels[this.activeChannel];
          const channelType = this.activeChannel === 'room' ? 'room'
            : this.activeChannel.startsWith('spell:') ? 'spell' : 'whisper';
          log.dataset.channelType = channelType;
          delete log.dataset.viewType;
        } else {
          delete log.dataset.channelType;
          log.dataset.viewType = view;
        }
      }

      // Update input placeholder and read-only state.
      const input = this.elements.chatInput;
      const sendBtn = this.elements.chatSend;
      const isReadOnly = view === 'system-log';

      if (input) {
        input.disabled = isReadOnly;
        const placeholders = {
          'room': 'Say something to the room...',
          'narrative': 'Your story unfolds here (read-only)...',
          'party': 'Whisper to your party...',
          'gm-private': 'Send a private note to the GM or use /location, /room, /quests, /dungeon',
          'system-log': 'Dice rolls appear here automatically...',
        };
        input.placeholder = placeholders[view] || '';
      }
      if (sendBtn) sendBtn.disabled = isReadOnly;

      // Load messages for the selected view.
      this.loadSessionViewMessages(view);
      this.syncChatTurnStatus();
    }

    /**
     * Load messages for the given session view.
     * @param {string} view
     */
    async loadSessionViewMessages(view, options = {}) {
      // Room view uses existing legacy loading.
      if (view === 'room') {
        this.loadChatHistory(options);
        return;
      }

      const context = this.getChatContext();
      if (!context.campaignId) return;

      if ((view === 'narrative' || view === 'gm-private') && !context.characterId) {
        const log = this.elements.chatLog;
        if (log) log.innerHTML = '';
        this.appendChatLine('System', 'No character selected.', 'system');
        return;
      }

      try {
        const data = await this.fetchSessionViewData(view, options);
        this.renderSessionViewData(view, data);
      } catch (err) {
        console.error(`Failed to load ${view} messages:`, err);
      }
    }

    /**
     * Determine the CSS line type for a session message.
     * @param {object} msg — formatted message from API
     * @param {string} view — active session view
     * @returns {string} — CSS class suffix
     */
    resolveSessionLineType(msg, view) {
      if (msg.speaker_type === 'system') return 'system';
      if (msg.speaker_type === 'narrator') return 'narrator';
      if (msg.speaker_type === 'gm') return 'gm';
      if (msg.message_type === 'mechanical' || msg.message_type === 'dice_roll') return 'mechanical';
      if (view === 'gm-private') return msg.speaker_type === 'player' ? 'secret' : 'gm';
      if (view === 'narrative') return msg.speaker_type === 'player' ? 'player' : 'narrative';
      if (msg.speaker_type === 'player') return 'player';
      return 'npc';
    }

    /**
     * Post a message from the active session view (non-room views).
     * Called from setupChatLog form handler when activeSessionView !== 'room'.
     *
     * @param {string} speaker
     * @param {string} message
     * @param {string|null} characterId
     */
    async postSessionViewMessage(speaker, message, characterId) {
      const api = this.ensureChatSessionApi();
      if (!api) return;

      try {
        switch (this.activeSessionView) {
          case 'party':
            const partyLine = this.appendChatLine(speaker, message, 'player');
            const partyResult = await api.postPartyChat(speaker, message, String(characterId || ''));
            if (partyLine && partyResult?.message_id) {
              partyLine.dataset.messageId = String(partyResult.message_id);
              this.syncCurrentChatViewState('party');
            }
            this.invalidateChatCaches({ sessionViews: ['party'] });
            break;

          case 'gm-private':
            if (!characterId) {
              this.appendChatLine('System', 'No character selected.', 'system');
              return;
            }
            const requestedRoom = parseGmRoomRequest(message);
            if (requestedRoom) {
              const originRoomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
              const dungeonData = this.stateManager?.hexmap?.dungeonData || {};
              if (!originRoomId || !dungeonData?.level_id || !dungeonData?.map_id) {
                this.appendChatLine('System', 'Missing dungeon context for procedural room generation.', 'system');
                return;
              }
              this.appendChatLine(speaker, message, 'secret');
              const roomResult = await api.requestRoomGeneration({
                origin_room_id: originRoomId,
                level_id: dungeonData.level_id,
                room_type: requestedRoom.roomType,
                terrain_type: requestedRoom.terrainType,
                room_size: requestedRoom.roomSize,
                character_id: characterId,
                speaker,
                gm_private_message: message,
              });
              if (roomResult?.message) {
                this.appendChatLine('Game Master', roomResult.message, 'gm');
              }
              if (roomResult?.navigation?.target_room_id) {
                this.handleNavigationResult(roomResult.navigation);
              }
              this.invalidateChatCaches({ sessionViews: ['gm-private', 'narrative', 'system-log'] });
              break;
            }
            const requestedQuests = parseGmQuestRequest(message);
            if (requestedQuests) {
              const roomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
              if (!roomId) {
                this.appendChatLine('System', 'No active room available for quest generation.', 'system');
                return;
              }
              this.appendChatLine(speaker, message, 'secret');
              const questResult = await api.requestLocationQuests({
                room_id: roomId,
                count: requestedQuests.count,
                character_id: characterId,
                speaker,
                gm_private_message: message,
              });
              if (questResult?.message) {
                this.appendChatLine('Game Master', questResult.message, 'gm');
              }
              await this.stateManager?.hexmap?.refreshQuestJournalFromApi?.();
              this.invalidateChatCaches({ sessionViews: ['gm-private', 'narrative', 'system-log'] });
              break;
            }
            const requestedDungeon = parseGmDungeonRequest(message);
            if (requestedDungeon) {
              this.appendChatLine(speaker, message, 'secret');
              const dungeonResult = await api.generateDungeon({
                location_x: requestedDungeon.locationX,
                location_y: requestedDungeon.locationY,
                party_level: requestedDungeon.partyLevel || 1,
                theme: requestedDungeon.theme || undefined,
                character_id: characterId,
                speaker,
                gm_private_message: message,
              });
              const dungeonName = dungeonResult?.name || dungeonResult?.data?.name || dungeonResult?.dungeon_id || 'new dungeon';
              this.appendChatLine('Game Master', `Generated dungeon site: ${dungeonName}.`, 'gm');
              this.invalidateChatCaches({ sessionViews: ['gm-private', 'system-log'] });
              break;
            }
            const requestedDestination = parseGmLocationRequest(message);
            if (requestedDestination) {
              const originRoomId = this.stateManager?.hexmap?.resolveActiveRoomId?.() || null;
              if (!originRoomId) {
                this.appendChatLine('System', 'No active room available for location generation.', 'system');
                return;
              }
              this.appendChatLine(speaker, message, 'secret');
              const locationResult = await api.requestLocationGeneration({
                destination: requestedDestination,
                origin_room_id: originRoomId,
                character_id: characterId,
                speaker,
                gm_private_message: message,
              });
              if (locationResult?.message) {
                this.appendChatLine('Game Master', locationResult.message, 'gm');
              }
              if (locationResult?.navigation?.target_room_id) {
                this.handleNavigationResult(locationResult.navigation);
              }
              this.invalidateChatCaches({ sessionViews: ['gm-private', 'narrative', 'system-log'] });
              break;
            }
            const gmPrivateLine = this.appendChatLine(speaker, message, 'secret');
            const gmPrivateResult = await api.postGmPrivate(characterId, speaker, message);
            if (gmPrivateLine && gmPrivateResult?.message_id) {
              gmPrivateLine.dataset.messageId = String(gmPrivateResult.message_id);
              this.syncCurrentChatViewState('gm-private');
            }
            this.invalidateChatCaches({ sessionViews: ['gm-private'] });
            break;

          case 'narrative':
            // Narrative is read-only from the player's perspective.
            // The backend generates perception-filtered narration automatically.
            this.appendChatLine('System', 'Your story is narrated by the GM.', 'system');
            return;

          case 'system-log':
            // System log is read-only.
            return;
        }
      } catch (err) {
        console.error(`Failed to post to ${this.activeSessionView}:`, err);
        this.appendChatLine('System', `Failed to send: ${err.message}`, 'system');
      }

      this.prefetchSessionViews();
    }

    /**
     * Render the quest journal panel with active quest objectives.
     * @param {Array} activeQuests - Array of active quest objects.
     */
    renderQuestJournal(questSummary) {
      const list = this.elements.questList;
      const count = this.elements.questCount;
      if (!list) return;

      const summary = Array.isArray(questSummary)
        ? { active: questSummary, management_tree: [] }
        : (questSummary && typeof questSummary === 'object' ? questSummary : { active: [], management_tree: [] });
      const activeQuests = Array.isArray(summary.active) ? summary.active : [];
      const offeredQuests = Array.isArray(summary.offers) ? summary.offers : [];
      const leadQuests = Array.isArray(summary.leads) ? summary.leads : [];
      const completedQuests = Array.isArray(summary.completed) ? summary.completed : [];
      const managementTree = Array.isArray(summary.management_tree) ? summary.management_tree : [];
      console.warn('Quest journal debug: rendering quest journal', {
        activeCount: activeQuests.length,
        offerCount: offeredQuests.length,
        leadCount: leadQuests.length,
        completedCount: completedQuests.length,
        managementTreeCount: managementTree.length,
        activeQuestIds: activeQuests.map((quest) => quest?.quest_id || quest?.quest_key || quest?.id || resolveQuestTitle(quest)),
      });

      if (managementTree.length > 0 && activeQuests.length === 0 && offeredQuests.length === 0 && leadQuests.length === 0 && completedQuests.length === 0) {
        if (count) count.textContent = String(managementTree.length);
        list.innerHTML = managementTree.map(renderQuestManagementNpcHtml).join('');
        this.updateQuestJournalControlState();
        return;
      }

      if (activeQuests.length === 0 && offeredQuests.length === 0 && leadQuests.length === 0 && completedQuests.length === 0) {
        list.innerHTML = '<li class="quest-empty">No active, available, or completed quests</li>';
        if (count) count.textContent = '0';
        this.updateQuestJournalControlState();
        return;
      }

      if (count) count.textContent = String(activeQuests.length + offeredQuests.length + leadQuests.length + completedQuests.length);

      const activeHtml = activeQuests.map(quest => {
        const title = resolveQuestTitle(quest);
        const phases = extractQuestPhases(quest);
        const objectiveIndex = buildObjectiveStateIndex(quest);
        const rawStatus = String(quest.status || '').trim().toLowerCase();
        const status = rawStatus ? rawStatus.charAt(0).toUpperCase() + rawStatus.slice(1) : 'Active';

        let nextStep = '';
        const objectiveRows = [];
        for (const phase of phases) {
          const objectives = flattenQuestObjectives(phase.objectives || [], { includeCompleted: true });
          objectives.forEach(obj => {
            const merged = mergeObjectiveProgress(obj, objectiveIndex);
            if (merged.hidden && !merged.revealed && !merged.completed) {
              return;
            }
            const current = merged.current;
            const target = merged.target_count || 1;
            const completed = merged.completed;
            const icon = completed ? '✅' : '⬜';
            const desc = merged.description || merged.objective_id;
            const progress = merged.type === 'collect' ? ` (${current}/${target})` : '';
            const details = this.renderObjectiveGuidanceLines(merged);
            if (!completed && !nextStep) {
              nextStep = merged.next_step || `${desc}${progress}`;
            }
            objectiveRows.push(`<li class="quest-objective ${completed ? 'quest-objective--done' : ''}">${icon} ${desc}${progress}${details}</li>`);
          });
        }

        let objectiveHtml = objectiveRows.join('');
        if (!objectiveHtml) {
          objectiveHtml = '<li class="quest-objective">✅ All objectives complete</li>';
        }

        return renderQuestTreeNodeHtml({
          itemClass: 'quest-entry quest-entry--quest',
          title,
          titlePrefix: '📜',
          metaLines: [`Status: ${status}`, nextStep ? `Next: ${nextStep}` : 'Next: Review quest completion.'],
          bodyHtml: `<ul class="quest-objectives">${this.renderQuestRewardLine(quest)}${objectiveHtml}</ul>`,
        });
      }).join('');

      const offerHtml = offeredQuests.map((quest) => renderQuestTreeNodeHtml({
        itemClass: 'quest-entry quest-entry--quest',
        title: resolveQuestTitle(quest),
        titlePrefix: '🤝',
        metaLines: ['Status: Offered'],
        bodyHtml: `<ul class="quest-objectives">${this.renderQuestSummaryPreviewLines(quest, 'Quest offered. Review the details and accept it to begin.')}</ul>`,
      })).join('');

      const leadHtml = leadQuests.map((quest) => renderQuestTreeNodeHtml({
        itemClass: 'quest-entry quest-entry--quest',
        title: resolveQuestTitle(quest),
        titlePrefix: '🧭',
        metaLines: ['Status: Lead'],
        bodyHtml: `<ul class="quest-objectives">${this.renderQuestSummaryPreviewLines(quest, this.buildQuestLeadFallbackLine(quest))}</ul>`,
      })).join('');

      const completedHtml = completedQuests.map((quest) => renderQuestTreeNodeHtml({
        itemClass: 'quest-entry quest-entry--quest',
        title: resolveQuestTitle(quest),
        titlePrefix: '✅',
        metaLines: ['Status: Completed'],
        bodyHtml: `<ul class="quest-objectives">${this.renderQuestSummaryPreviewLines(quest, 'Quest complete. Review outcomes and rewards in your journal.')}</ul>`,
      })).join('');

      const activeSectionHtml = activeHtml
        ? `${this.renderQuestSectionLabelHtml('Active Quests')}${activeHtml}`
        : '';
      const availableSectionHtml = offerHtml || leadHtml
        ? `${this.renderQuestSectionLabelHtml('Available Quests')}${offerHtml}${leadHtml}`
        : '';
      const completedSectionHtml = `${this.renderQuestSectionLabelHtml('Completed Quests')}${completedHtml || '<li class="quest-empty">No completed quests yet</li>'}`;

      list.innerHTML = `${activeSectionHtml}${availableSectionHtml}${completedSectionHtml}`;
      this.updateQuestJournalControlState();
    }

    renderQuestSectionLabelHtml(label) {
      return `<li class="quest-section-heading" role="presentation">${label}</li>`;
    }

    renderQuestSummaryPreviewLines(quest, fallbackLine) {
      const rewardLine = this.renderQuestRewardLine(quest);
      const phases = extractQuestPhases(quest);
      const objectiveIndex = buildObjectiveStateIndex(quest);
      const objectives = (Array.isArray(phases) ? phases : [])
        .flatMap((phase) => flattenQuestObjectives(phase.objectives || []))
        .filter((objective) => !objective?.hidden || objective?.revealed || objective?.completed);
      const lines = [rewardLine];
      const objectiveLines = objectives.slice(0, 3).map((objective) => {
        const merged = mergeObjectiveProgress(objective, objectiveIndex);
        const description = String(merged?.description || merged?.objective_id || '').trim();
        const current = Number.isFinite(Number(merged?.current)) ? Number(merged.current) : 0;
        const target = Number.isFinite(Number(merged?.target_count)) ? Number(merged.target_count) : 0;
        const completed = Boolean(merged?.completed);
        const icon = completed ? '✅' : '⬜';
        const progress = String(merged?.type || '').toLowerCase() === 'collect' && target > 0
          ? ` (${current}/${target})`
          : '';
        const details = this.renderObjectiveGuidanceLines(merged);
        return description
          ? `<li class="quest-objective ${completed ? 'quest-objective--done' : ''}">${icon} ${description}${progress}${details}</li>`
          : '';
      }).filter(Boolean);
      if (objectiveLines.length > 0) {
        lines.push(...objectiveLines);
      } else {
        lines.push(`<li class="quest-objective">${fallbackLine}</li>`);
      }
      return lines.join('');
    }

    buildQuestLeadFallbackLine(quest) {
      const defaultLine = 'Quest lead discovered. Follow up with the relevant contact to unlock it.';
      const phases = extractQuestPhases(quest);
      const allObjectives = (Array.isArray(phases) ? phases : [])
        .flatMap((phase) => flattenQuestObjectives(phase.objectives || []));

      const objectiveNextStep = allObjectives
        .map((objective) => String(objective?.next_step || '').trim())
        .find((line) => line);
      if (objectiveNextStep) {
        return `Lead: ${objectiveNextStep}`;
      }

      const objectiveDescription = allObjectives
        .map((objective) => String(objective?.description || objective?.objective_id || '').trim())
        .find((line) => line);
      if (objectiveDescription) {
        return `Lead: ${objectiveDescription}`;
      }

      const variables = quest?.quest_data?.variables && typeof quest.quest_data.variables === 'object'
        ? quest.quest_data.variables
        : {};
      const roomName = String(variables.room_name || '').trim();
      const itemName = String(variables.item_name || '').trim();
      const targetCount = Number(variables.target_count || 0);
      const countText = Number.isFinite(targetCount) && targetCount > 0 ? `${targetCount} ` : '';
      if (roomName && itemName) {
        return `Lead: Search ${roomName} for ${countText}${itemName}, then report back to the quest giver.`;
      }
      if (roomName) {
        return `Lead: Go to ${roomName} and ask the quest contact for details.`;
      }
      return defaultLine;
    }

    renderObjectiveGuidanceLines(objective) {
      const details = [];
      const nextStep = String(objective?.next_step || '').trim();
      if (nextStep) {
        details.push(`Next: ${nextStep}`);
      }
      const criteriaDescription = String(objective?.completion_criteria?.description || '').trim();
      if (criteriaDescription) {
        details.push(criteriaDescription.toLowerCase().startsWith('complete when')
          ? criteriaDescription
          : `Complete when: ${criteriaDescription}`);
      }
      return details.length > 0
        ? `<div class="quest-objective__details">${details.map(line => `<div class="quest-objective__detail">${line}</div>`).join('')}</div>`
        : '';
    }

    renderQuestRewardLine(quest) {
      const rewards = quest?.generated_rewards;
      if (!rewards || typeof rewards !== 'object' || Array.isArray(rewards)) {
        return '<li class="quest-objective quest-objective--reward">🎁 Rewards: Contract missing.</li>';
      }

      const xp = Math.max(0, Number(rewards.xp ?? rewards.experience_points ?? 0));
      const gold = Math.max(0, Number(rewards.gold ?? rewards.gp ?? 0));
      const itemSummary = this.formatQuestRewardItems(rewards.items);

      return `<li class="quest-objective quest-objective--reward">🎁 Rewards: XP ${Math.round(xp)} · Gold ${Math.round(gold)} · Items ${escapeQuestHtml(itemSummary)}</li>`;
    }

    formatQuestRewardItems(items) {
      if (!Array.isArray(items) || items.length === 0) {
        return 'none';
      }

      const labels = items
        .map((item) => this.formatQuestRewardItemLabel(item))
        .filter((label) => label);
      if (labels.length === 0) {
        return 'none';
      }
      if (labels.length <= 2) {
        return labels.join(', ');
      }
      return `${labels.slice(0, 2).join(', ')}, +${labels.length - 2} more`;
    }

    formatQuestRewardItemLabel(item) {
      if (typeof item === 'string' && item.trim() !== '') {
        return this.humanizeQuestRewardItemId(item.trim());
      }
      if (!item || typeof item !== 'object') {
        return '';
      }

      const quantity = Math.max(1, Number(item.quantity ?? item.count ?? 1));
      const itemId = String(item.item_id || item.id || '').trim();
      if (!itemId) {
        return '';
      }
      const itemName = this.humanizeQuestRewardItemId(itemId);
      return quantity > 1 ? `${quantity}x ${itemName}` : itemName;
    }

    humanizeQuestRewardItemId(itemId) {
      const rawId = String(itemId || '').trim();
      if (!rawId) {
        return 'Unknown item';
      }
      const normalized = rawId.startsWith('loot_table:')
        ? rawId.slice('loot_table:'.length)
        : rawId;
      return normalized
        .replace(/[_-]+/g, ' ')
        .replace(/\b\w/g, (char) => char.toUpperCase());
    }

    /**
     * Show a toast notification for quest events.
     * @param {string} message
     * @param {string} type - 'success' | 'info' | 'warning'
     */
    showQuestToast(message, type = 'info') {
      this.appendChatLine('Quest', message, 'system');
    }
  }

  /**
   * StateManager - Centralized state management.
   * Provides a single source of truth for application state.
   */
  class StateManager {
    constructor() {
      this.state = {
        // Selection state
        selectedEntity: null,
        selectedHex: null,
        hoveredHex: null,
        
        // Movement state
        movementRange: null,
        movementRangeOverlay: null,
        
        // Combat state
        combatActive: false,
        serverCombatMode: false,
        attackTarget: null,
        
        // Drag state
        draggedObject: null,
        
        // Flags
        assetsLoaded: false,
        showCoordinates: false,
        showGrid: true
      };
      
      this.listeners = {};
    }

    /**
     * Get state value.
     */
    get(key) {
      return this.state[key];
    }

    /**
     * Set state value and notify listeners.
     */
    set(key, value) {
      const oldValue = this.state[key];
      this.state[key] = value;
      
      // Notify listeners
      if (this.listeners[key]) {
        this.listeners[key].forEach(callback => callback(value, oldValue));
      }
    }

    /**
     * Subscribe to state changes.
     */
    subscribe(key, callback) {
      if (!this.listeners[key]) {
        this.listeners[key] = [];
      }
      this.listeners[key].push(callback);
      
      // Return unsubscribe function
      return () => {
        this.listeners[key] = this.listeners[key].filter(cb => cb !== callback);
      };
    }

    /**
     * Reset all state to defaults.
     */
    reset() {
      this.state = {
        selectedEntity: null,
        selectedHex: null,
        hoveredHex: null,
        movementRange: null,
        movementRangeOverlay: null,
        combatActive: false,
        serverCombatMode: false,
        attackTarget: null,
        draggedObject: null,
        assetsLoaded: false,
        showCoordinates: false,
        showGrid: true,
        showFog: true,
        fogOverlay: null,
        visibleHexes: null
      };
    }
  }

  /**
   * Hex map behavior.
   */
  Drupal.behaviors.hexMap = {
    // Configuration
    config: {
      hexSize: 30,
      gridWidth: 20,
      gridHeight: 20,
      minZoom: 0.5,
      maxZoom: 3.0,
      defaultVisionRange: 8,
      defaultWidth: 800,
      defaultHeight: 600,
      backgroundColor: 0x1a1a2e,
      serverStateSyncIntervalMs: 3000,
    },
    
    // PixiJS containers
    app: null,
    hexContainer: null,
    gridContainer: null,
    objectContainer: null,
    uiContainer: null,
    interactionContainer: null,
    hudContainer: null,
    _roomBanner: null,
    _orientationReferenceOverlay: null,
    _spreadHoverAnchorKey: null,
    _spreadExpandedHexKey: null,
    _spreadClearTimer: null,
    
    // Managers
    uiManager: null,
    stateManager: null,
    
    // ECS architecture
    entityManager: null,
    renderSystem: null,
    movementSystem: null,
    turnManagementSystem: null,
    combatSystem: null,

    // Launch context from campaign/tavern flow.
    launchContext: {},

    // Current user id from drupalSettings.user.uid (0 for anonymous).
    currentUserId: 0,

    // Launch character summary from campaign flow for initial sheet hydration.
    launchCharacter: {},
    lastCharacterStateRequestId: null,
    playerAutomation: null,

    // Canonical visual bootstrap contract.
    mapVisualState: {},

    // Dungeon payload for room-aware rendering and transitions.
    dungeonData: {},
    activeRoomId: null,

    // Cache of sprite_id => URL from server-side generated images.
    spriteService: null,

    // Procedural tile textures for terrain rendering.
    tileTextures: null,
    
    // Cleanup tracking
    eventListeners: [],
    stageListeners: [],
    tickerCallbacks: [],
    stateSubscriptions: [],

    // [THIN-CLIENT: state adapter] — managed by HexmapStateSync
    stateSync: null,

    attach: function (context, settings) {
      const container = once('hexmap-init', '#hexmap-canvas-container', context);
      
      if (container.length === 0) {
        return;
      }

      // Initialize managers
      this.stateManager = new StateManager();
      this.uiManager = new UIManager(this.stateManager);
      this.spriteService = new SpriteService();
      this.stateManager.hexmap = this; // Allow state manager to reference hexmap methods
      this.setupStateSubscriptions();
      
      // Load dungeon data from drupalSettings (populated by HexMapController.php)
      // Data flow: dc_campaign_dungeons.dungeon_data (JSON column) -> HexMapController::normalizeDungeonPayload() -> drupalSettings
      // Schema: dungeon_level.schema.json + hexmap.schema.json + entity_instance.schema.json
      this.launchContext = settings?.dungeoncrawlerContent?.hexmapLaunchContext || {};
      const initialCampaignId = Number(this.launchContext?.campaign_id || 0);
      if (Number.isFinite(initialCampaignId) && initialCampaignId > 0) {
        this.stateManager.set('campaignId', initialCampaignId);
      }
      this.mapVisualState = settings?.dungeoncrawlerContent?.map_visual_state || {};
      this.dungeonData = settings?.dungeoncrawlerContent?.hexmapDungeonData || {};
      this.launchCharacter = settings?.dungeoncrawlerContent?.hexmapLaunchCharacter || {};
      this.characterData = this.launchCharacter;
      this.playerAutomation = {
        active: false,
        inflight: false,
        timerId: null,
        runState: {},
        profile: null,
        lastError: null,
        lastResult: null,
        stopReason: null,
      };

      const queryParams = new URLSearchParams(window.location.search);
      const runtimeLaunchSummary = {
        query: {
          campaign_id: queryParams.get('campaign_id') || null,
          character_id: queryParams.get('character_id') || null,
          dungeon_level_id: queryParams.get('dungeon_level_id') || null,
          map_id: queryParams.get('map_id') || null,
          room_id: queryParams.get('room_id') || null,
        },
        settings: {
          campaign_id: this.launchContext?.campaign_id || null,
          character_id: this.launchContext?.character_id || null,
          dungeon_level_id: this.launchContext?.dungeon_level_id || null,
          map_id: this.launchContext?.map_id || null,
          room_id: this.launchContext?.room_id || null,
        },
        launchCharacter: {
          id: this.launchCharacter?.id || null,
          sheet_character_id: this.launchCharacter?.sheet_character_id || null,
          character_id: this.launchCharacter?.character_id || null,
          instance_id: this.launchCharacter?.instance_id || this.launchCharacter?.instanceId || null,
          name: this.launchCharacter?.name || null,
          class: this.launchCharacter?.class || null,
          ancestry: this.launchCharacter?.ancestry || null,
        },
      };
      console.log('HexMap Init - Launch Context:', this.launchContext);
      console.log('HexMap Init - Launch Character:', this.launchCharacter);
      console.log('HexMap Init - Runtime Launch Summary:', runtimeLaunchSummary);
      console.log('HexMap Init - Has Dungeon Data:', Object.keys(this.dungeonData).length > 0);
      const runtimeActiveRoomId = String(this.dungeonData?.active_room_id || this.dungeonData?.current_room_id || '').trim();
      if (runtimeActiveRoomId) {
        if (!this.mapVisualState || typeof this.mapVisualState !== 'object') {
          this.mapVisualState = {};
        }
        if (!this.mapVisualState.map_meta || typeof this.mapVisualState.map_meta !== 'object') {
          this.mapVisualState.map_meta = {};
        }
        this.mapVisualState.map_meta.active_room_id = runtimeActiveRoomId;
      }
      this.activeRoomId = this.mapVisualState?.map_meta?.active_room_id || this.launchContext?.room_id || null;
      this.currentUserId = Number(settings?.user?.uid || 0);

      this.initPixiApp(container[0]);
      // Screen-space HUD helpers (compass + legend) are safe to render immediately after Pixi init.
      this.drawCompassRose();
      this.showHexIndicatorLegend();

      this.initECS(); // Initialize ECS architecture
      this.generateHexGrid();
      this.setupControls();
      this.setupInteraction();
      this.applyDungeonData();
      this.applyLaunchContext();
      this.initQuestData();

      // [THIN-CLIENT: state adapter] Initialize and start server-state polling.
      this.stateSync = new HexmapStateSync(this);
      this.stateSync.start();

      // Initialize Game Coordinator (Phase 2: server-authoritative game loop).
      const campaignId = this.resolveCampaignId?.() || Number(this.launchContext?.campaign_id || 0);
      if (campaignId > 0 && this.canUseServerCombatApi?.()) {
        this.gameCoordinator = new GameCoordinator(campaignId, this);
        this.gameCoordinator.init()
          .then(() => this.stateSync?.sync({ force: true, silent: true }).catch(() => null))
          .catch(err => {
            console.warn('GameCoordinator init failed; falling back to legacy mode:', err.message);
            this.gameCoordinator = null;
          });
      } else {
        this.gameCoordinator = null;
      }

      try {
        const launchEntitySelected = this.applyLaunchCharacterSelection();
        if (!launchEntitySelected) {
          this.applyLaunchCharacterSummary();
        }
      } catch (error) {
        console.error('Launch character hydration failed; falling back to summary.', error);
        this.applyLaunchCharacterSummary();
      }
      
      // Start game loop and track for cleanup
      const updateCallback = (delta) => this.update(delta);
      this.app.ticker.add(updateCallback);
      this.tickerCallbacks.push(updateCallback);
      this.scheduleMapViewportResize();
    },
    
    /**
     * Detach behavior and cleanup resources.
     */
    detach: function (context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      
      console.log('Cleaning up hexmap resources...');
      
      // Remove ticker callbacks
      this.tickerCallbacks.forEach(callback => {
        if (this.app && this.app.ticker) {
          this.app.ticker.remove(callback);
        }
      });
      this.tickerCallbacks = [];
      
      // Remove event listeners
      this.eventListeners.forEach(({ element, event, handler }) => {
        element.removeEventListener(event, handler);
      });
      this.eventListeners = [];

      // Remove stage listeners
      this.stageListeners.forEach(({ event, handler }) => {
        if (this.app && this.app.stage) {
          this.app.stage.off(event, handler);
        }
      });
      this.stageListeners = [];

      // Unsubscribe state listeners
      this.stateSubscriptions.forEach(unsubscribe => unsubscribe());
      this.stateSubscriptions = [];

      this.stateSync?.stop();
      this.stateSync = null;
      this.stopPlayerAutomation('detach', { silent: true });

      // Cleanup Game Coordinator.
      if (this.gameCoordinator) {
        this.gameCoordinator.destroy();
        this.gameCoordinator = null;
      }
      
      // Cleanup ECS systems
      if (this.entityManager) {
        this.entityManager.removeAllEntities();
        this.entityManager = null;
      }
      
      // Cleanup PixiJS
      const movementRangeOverlay = this.stateManager ? this.stateManager.get('movementRangeOverlay') : null;
      if (movementRangeOverlay) {
        movementRangeOverlay.destroy();
        this.stateManager.set('movementRangeOverlay', null);
      }

      const fogOverlay = this.stateManager ? this.stateManager.get('fogOverlay') : null;
      if (fogOverlay) {
        fogOverlay.destroy();
        this.stateManager.set('fogOverlay', null);
      }
      
      if (this.app) {
        this.app.destroy(true, { children: true, texture: false, baseTexture: false });
        this.app = null;
      }
      
      // Reset state
      if (this.stateManager) {
        this.stateManager.reset();
      }

      this.launchContext = {};
      this.dungeonData = {};
      this.mapVisualState = {};
      this.launchCharacter = {};
      this.activeRoomId = null;
      
      console.log('Hexmap cleanup complete');
    },

    /**
     * Initialize ECS architecture.
     */
    initECS: function () {
      // Store self reference for callbacks
      const self = this;
      
      // Create entity manager
      this.entityManager = new EntityManager();
      
      // Create render system
      this.renderSystem = new RenderSystem(
        this.entityManager,
        this.app,
        {
          hex: this.hexContainer,
          object: this.objectContainer,
          ui: this.uiContainer
        }
      );
      this.renderSystem.setHexSize(this.config.hexSize);
      this.entityManager.addSystem(this.renderSystem);
      
      // Create movement system
      this.movementSystem = new MovementSystem(this.entityManager);
      this.entityManager.addSystem(this.movementSystem);
      
      // Create combat system
      this.combatSystem = new CombatSystem(this.entityManager);
      this.entityManager.addSystem(this.combatSystem);
      
      // Set up combat callbacks
      this.combatSystem.onAttack(function(attackData) {
        self.onAttackPerformed(attackData);
      });
      this.combatSystem.onDamage(function(damageData) {
        self.onDamageDealt(damageData);
      });
      
      // Create turn management system
      this.turnManagementSystem = new TurnManagementSystem(this.entityManager);
      this.entityManager.addSystem(this.turnManagementSystem);
      
      // Set up turn management callbacks
      this.turnManagementSystem.onTurnChange(function(entity, turnIndex, totalTurns) {
        self.onTurnChange(entity, turnIndex, totalTurns);
      });
      this.turnManagementSystem.onRoundChange(function(roundNumber) {
        self.onRoundChange(roundNumber);
      });
      this.turnManagementSystem.onCombatStateChange(function(combatState) {
        self.onCombatStateChange(combatState);
      });
      
      console.log('ECS initialized');
    },
    
    /**
     * Game loop update.
     * @param {number} delta - Time delta from PixiJS ticker
     */
    update: function (delta) {
      // Update all ECS systems
      if (this.entityManager) {
        this.entityManager.update(delta * 16.67); // Convert to milliseconds
      }
    },

    /**
     * Setup state subscriptions for reactive UI updates.
     */
    setupStateSubscriptions: function () {
      this.stateSubscriptions.push(
        this.stateManager.subscribe('showGrid', (value) => {
          if (this.gridContainer) {
            this.gridContainer.visible = value;
          }
        })
      );

      this.stateSubscriptions.push(
        this.stateManager.subscribe('showFog', () => {
          this.refreshFogOfWar();
        })
      );
    },

    scheduleMapViewportResize: function () {
      if (typeof window === 'undefined') {
        return;
      }

      const run = () => this.resizeMapViewportToContainer();
      if (typeof window.requestAnimationFrame === 'function') {
        window.requestAnimationFrame(() => {
          run();
          window.requestAnimationFrame(run);
        });
      } else {
        window.setTimeout(run, 0);
      }
    },

    resizeMapViewportToContainer: function () {
      if (!this.app || !this.app.renderer) {
        return;
      }

      const container = document.getElementById('hexmap-canvas-container');
      if (!container) {
        return;
      }

      const nextWidth = Math.max(0, Math.round(container.clientWidth || 0));
      const nextHeight = Math.max(0, Math.round(container.clientHeight || 0));
      if (nextWidth < 100 || nextHeight < 100) {
        return;
      }

      const prevWidth = Number(this.app.screen?.width || 0);
      const prevHeight = Number(this.app.screen?.height || 0);
      if (prevWidth === nextWidth && prevHeight === nextHeight) {
        return;
      }

      const currentX = Number(this.hexContainer?.x || 0);
      const currentY = Number(this.hexContainer?.y || 0);
      const offsetX = prevWidth > 0 ? currentX - (prevWidth / 2) : 0;
      const offsetY = prevHeight > 0 ? currentY - (prevHeight / 2) : 0;

      this.app.renderer.resize(nextWidth, nextHeight);
      this.setWorldPosition((nextWidth / 2) + offsetX, (nextHeight / 2) + offsetY);
      this.renderOrientationReferenceHex();
      this.refreshFogOfWar();
    },

    /**
     * Set world layer position for all render containers.
     * @param {number} x - X coordinate
     * @param {number} y - Y coordinate
     */
    setWorldPosition: function (x, y) {
      this.backgroundContainer.x = x;
      this.backgroundContainer.y = y;
      this.hexContainer.x = x;
      this.hexContainer.y = y;
      this.gridContainer.x = x;
      this.gridContainer.y = y;
      this.propsContainer.x = x;
      this.propsContainer.y = y;
      this.objectContainer.x = x;
      this.objectContainer.y = y;
      this.fxContainer.x = x;
      this.fxContainer.y = y;
      this.uiContainer.x = x;
      this.uiContainer.y = y;
      if (this.interactionContainer) {
        this.interactionContainer.x = x;
        this.interactionContainer.y = y;
      }
    },

    /**
     * Set world layer scale for all render containers.
     * @param {number} scale - Uniform scale value
     */
    setWorldScale: function (scale) {
      this.backgroundContainer.scale.set(scale);
      this.hexContainer.scale.set(scale);
      this.gridContainer.scale.set(scale);
      this.propsContainer.scale.set(scale);
      this.objectContainer.scale.set(scale);
      this.fxContainer.scale.set(scale);
      this.uiContainer.scale.set(scale);
      if (this.interactionContainer) {
        this.interactionContainer.scale.set(scale);
      }
    },

    /**
     * Clear all ECS entities and related overlays/state.
     */
    clearEntities: function () {
      if (!this.entityManager) {
        return;
      }

      this.clearSpreadInteractionTargets();
      this._spreadHoverAnchorKey = null;

      this.deselectEntity();

      // End any existing combat before wiping entities so turn order resets cleanly.
      if (this.turnManagementSystem) {
        this.turnManagementSystem.endCombat();
      }

      this.entityManager.removeAllEntities();
      this.uiManager.hideEntityInfo();
      this.uiManager.updateCurrentTurn('-', null, null, false, null, false);
      this.uiManager.updateInitiativeTracker([]);
      console.log('Cleared all ECS entities');
    },
    
    /**
     * Turn change callback.
     * @param {Entity} entity - Entity whose turn it is
     * @param {number} turnIndex - Current turn index
     * @param {number} totalTurns - Total turns in round
     */
    onTurnChange: function (entity, turnIndex, totalTurns) {
      const identity = entity.getComponent('IdentityComponent');
      const actions = entity.getComponent('ActionsComponent');
      const movement = entity.getComponent('MovementComponent');
      const combat = entity.getComponent('CombatComponent');
      const name = identity ? identity.name : `Entity ${entity.id}`;
      const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');
      
      console.log(`Turn change: ${name} (${turnIndex + 1}/${totalTurns})`);
      
      // Update UI via UIManager
      this.uiManager.updateCurrentTurn(name, actions, movement, actions?.hasReactionAvailable(), combat?.team, isPlayersTurn);
      this.uiManager.updateInitiativeTracker(this.turnManagementSystem.getInitiativeOrder());
      const moveLeft = movement ? movement.movementRemaining : 0;
      const canAct = actions ? actions.actionsRemaining > 0 : false;
      const actionMode = this.stateManager.get('actionMode') || 'attack';
      this.uiManager.updateActionMode(actionMode, { canAct, canInteract: canAct, moveLeft, isPlayersTurn });
      
      // Auto-select entity on their turn (if player controlled). NPCs are resolved server-side.
      if (combat && combat.isPlayerTeam()) {
        this.selectEntity(entity);
      }
      this.syncTokenBadgeState();
      this.queuePlayerAutomationStep?.('turn-change');
    },
    
    /**
     * Round change callback.
     * @param {number} roundNumber - New round number
     */
    onRoundChange: function (roundNumber) {
      console.log(`Round ${roundNumber} started`);
      this.uiManager.updateRound(roundNumber);
      this.stateManager.set('actionMode', 'attack');
    },
    
    /**
     * Combat state change callback.
     * @param {string} combatState - New combat state
     */
    onCombatStateChange: function (combatState) {
      console.log(`Combat state: ${combatState}`);
      this.stateManager.set('combatActive', combatState === CombatState.IN_PROGRESS || combatState === CombatState.ROLLING_INITIATIVE);
      
      // Update UI
      this.uiManager.updateCombatControls(combatState);
      this.queuePlayerAutomationStep?.(`combat-state:${combatState}`);
    },

    /**
     * Initialize PixiJS application.
     */
    initPixiApp: function (container) {
      // Create PixiJS application
      this.app = new PIXI.Application({
        width: container.clientWidth || this.config.defaultWidth,
        height: container.clientHeight || this.config.defaultHeight,
        backgroundColor: this.config.backgroundColor,
        antialias: true,
        resolution: window.devicePixelRatio || 1,
        autoDensity: true,
      });

      container.appendChild(this.app.view);

      // Scene Layer Contract — deterministic render stack.
      // World-space layers (z 5–45) move with pan/zoom via setWorldPosition/setWorldScale.
      // Screen-space layers (z 50+) remain fixed during pan/zoom.
      //
      // Layer       | zIndex | Space       | Purpose
      // ------------|--------|-------------|------------------------------------------
      // background  |      5 | world       | Room background art, atmosphere assets
      // hex         |     10 | world       | Terrain base hexes
      // grid        |     20 | world       | Grid lines, coordinates, measurement overlays
      // props       |     25 | world       | Static scene props (furniture, obstacles)
      // object      |     30 | world       | Tokens (characters, NPCs, enemies)
      // fx          |     35 | world       | Fog, lighting, move/attack/reveal effects
      // ui          |     40 | world       | Overlays, templates, world-space UI elements
      // interaction |     45 | world       | Hit areas, pointer capture
      // hud         |     50 | screen      | HUD, initiative rail, action buttons

      this.backgroundContainer = new PIXI.Container();
      this.hexContainer = new PIXI.Container();
      this.gridContainer = new PIXI.Container();
      this.propsContainer = new PIXI.Container();
      this.objectContainer = new PIXI.Container();
      this.fxContainer = new PIXI.Container();
      this.uiContainer = new PIXI.Container();
      this.interactionContainer = new PIXI.Container();

      this.app.stage.sortableChildren = true;
      this.backgroundContainer.zIndex = 5;
      this.hexContainer.zIndex = 10;
      this.gridContainer.zIndex = 20;
      this.propsContainer.zIndex = 25;
      this.objectContainer.zIndex = 30;
      this.fxContainer.zIndex = 35;
      this.uiContainer.zIndex = 40;
      this.interactionContainer.zIndex = 45;

      this.app.stage.addChild(this.backgroundContainer);
      this.app.stage.addChild(this.hexContainer);
      this.app.stage.addChild(this.gridContainer);
      this.app.stage.addChild(this.propsContainer);
      this.app.stage.addChild(this.objectContainer);
      this.app.stage.addChild(this.fxContainer);
      this.app.stage.addChild(this.uiContainer);
      this.app.stage.addChild(this.interactionContainer);

      // Center world-space layers
      const cx = this.app.screen.width / 2;
      const cy = this.app.screen.height / 2;
      this.backgroundContainer.x = cx;
      this.backgroundContainer.y = cy;
      this.hexContainer.x = cx;
      this.hexContainer.y = cy;
      this.gridContainer.x = cx;
      this.gridContainer.y = cy;
      this.propsContainer.x = cx;
      this.propsContainer.y = cy;
      this.objectContainer.x = cx;
      this.objectContainer.y = cy;
      this.fxContainer.x = cx;
      this.fxContainer.y = cy;
      this.uiContainer.x = cx;
      this.uiContainer.y = cy;
      this.interactionContainer.x = cx;
      this.interactionContainer.y = cy;

      this.interactionContainer.eventMode = 'passive';
      this.interactionContainer.interactiveChildren = true;

      // Enable interactivity on stage
      this.app.stage.interactive = true;
      this.app.stage.hitArea = this.app.screen;

      // Screen-space HUD — not affected by pan/zoom
      this.hudContainer = new PIXI.Container();
      this.hudContainer.zIndex = 50;
      this.app.stage.addChild(this.hudContainer);

      console.log('PixiJS initialized');
    },

    /**
     * Draw compass rose in the bottom-right corner of the canvas (screen-space).
     */
    drawCompassRose: function () {
      if (!this.hudContainer || !this.app || !window.PIXI) return;

      if (this._compassRose) {
        this.hudContainer.removeChild(this._compassRose);
        this._compassRose.destroy({ children: true });
        this._compassRose = null;
      }

      const container = new PIXI.Container();
      container.name = 'compassRose';
      container.eventMode = 'none';

      const g = new PIXI.Graphics();
      const cx = this.app.screen.width - 50;
      const cy = this.app.screen.height - 55;
      const r = 22;
      const flatEdgeOffset = Math.sin(Math.PI / 3) * r;
      const edgeDirections = [
        { key: 'N', angle: -Math.PI / 2, color: 0xe53e3e },
        { key: 'NE', angle: -Math.PI / 6, color: 0xa0aec0 },
        { key: 'SE', angle: Math.PI / 6, color: 0xa0aec0 },
        { key: 'S', angle: Math.PI / 2, color: 0xa0aec0 },
        { key: 'SW', angle: (5 * Math.PI) / 6, color: 0xa0aec0 },
        { key: 'NW', angle: -(5 * Math.PI) / 6, color: 0xa0aec0 },
      ];

      // Background disc
      g.beginFill(0x1a202c, 0.7);
      g.drawCircle(cx, cy, r + 6);
      g.endFill();
      g.lineStyle(1, 0x4a5568, 0.8);
      g.drawCircle(cx, cy, r + 6);

      // Hex orientation guide (matches map hex orientation: flat-top)
      g.lineStyle(1, 0x64748b, 0.45);
      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = cx + r * Math.cos(angle);
        const y = cy + r * Math.sin(angle);
        if (i === 0) {
          g.moveTo(x, y);
        } else {
          g.lineTo(x, y);
        }
      }
      g.closePath();

      // Direction arrows for edge-centered orientation vectors.
      edgeDirections.forEach(({ angle, color }) => {
        const tipX = cx + Math.cos(angle) * (r + 2);
        const tipY = cy + Math.sin(angle) * (r + 2);
        const baseCx = cx + Math.cos(angle) * (r - 6);
        const baseCy = cy + Math.sin(angle) * (r - 6);
        const perpX = -Math.sin(angle) * 4;
        const perpY = Math.cos(angle) * 4;

        g.beginFill(color);
        g.drawPolygon([
          tipX, tipY,
          baseCx + perpX, baseCy + perpY,
          baseCx - perpX, baseCy - perpY,
        ]);
        g.endFill();
      });

      container.addChild(g);

      // Cardinal labels
      const labelStyle = { fontFamily: 'Arial', fontSize: 11, fill: 0xe2e8f0, fontWeight: 'bold' };
      const labels = edgeDirections.map(({ key, angle }) => ({
        text: key,
        x: cx + Math.cos(angle) * (r + 11),
        y: cy + Math.sin(angle) * (r + 11),
      }));
      labels.forEach(({ text, x, y }) => {
        const label = new PIXI.Text(text, labelStyle);
        label.anchor?.set?.(0.5);
        label.x = x;
        label.y = y;
        container.addChild(label);
      });

      this.hudContainer.addChild(container);
      this._compassRose = container;
    },

    showHexIndicatorLegend: function () {
      if (!this.hudContainer || !this.app || !window.PIXI) {
        return;
      }

      if (this._hexLegendHud) {
        this.hudContainer.removeChild(this._hexLegendHud);
        this._hexLegendHud.destroy({ children: true });
        this._hexLegendHud = null;
      }

      const container = new PIXI.Container();
      container.name = 'hexLegend';
      container.eventMode = 'none';

      const width = 230;
      const height = 128;
      const x = 12;
      const y = Math.max(12, this.app.screen.height - height - 12);
      container.x = x;
      container.y = y;

      const bg = new PIXI.Graphics();
      bg.beginFill(0x0b1020, 0.72);
      bg.lineStyle(1, 0x334155, 0.75);
      bg.drawRoundedRect(0, 0, width, height, 8);
      bg.endFill();
      container.addChild(bg);

      const title = new PIXI.Text('Hex Indicators', {
        fontFamily: 'Arial',
        fontSize: 12,
        fill: 0xe2e8f0,
        fontWeight: 'bold',
      });
      title.x = 10;
      title.y = 8;
      container.addChild(title);

      const lineStyle = {
        fontFamily: 'Arial',
        fontSize: 11,
        fill: 0xcbd5e1,
      };

      const rows = [
        { key: 'entry', label: 'Entry hex', draw: (g) => {
          g.lineStyle(1, 0x0b1020, 0.75);
          g.beginFill(0x22c55e, 0.95);
          g.drawPolygon([0, -6, -6, 6, 6, 6]);
          g.endFill();
        }},
        { key: 'not-visible', label: 'Not visible', draw: (g) => {
          g.lineStyle(2, 0x94a3b8, 0.8);
          g.drawCircle(0, 0, 6);
        }},
        { key: 'not-discovered', label: 'Not discovered', draw: (g, containerRow) => {
          const disk = new PIXI.Graphics();
          disk.beginFill(0x0b1020, 0.85);
          disk.lineStyle(1, 0x94a3b8, 0.45);
          disk.drawCircle(0, 0, 8);
          disk.endFill();
          containerRow.addChild(disk);

          const t = new PIXI.Text('?', {
            fontFamily: 'Arial',
            fontSize: 12,
            fill: 0xe2e8f0,
            fontWeight: 'bold',
          });
          t.anchor?.set?.(0.5);
          containerRow.addChild(t);
        }},
        { key: 'objects', label: 'Object count', draw: (g, containerRow) => {
          const disk = new PIXI.Graphics();
          disk.beginFill(0xa855f7, 0.95);
          disk.lineStyle(1, 0x0b1020, 0.75);
          disk.drawCircle(0, 0, 8);
          disk.endFill();
          containerRow.addChild(disk);

          const t = new PIXI.Text('3', {
            fontFamily: 'Arial',
            fontSize: 11,
            fill: 0x0b1020,
            fontWeight: 'bold',
          });
          t.anchor?.set?.(0.5);
          containerRow.addChild(t);
        }},
        { key: 'elevation', label: 'Elevation', draw: (g, containerRow) => {
          const t = new PIXI.Text('+10ft', {
            fontFamily: 'Arial',
            fontSize: 11,
            fill: 0xe2e8f0,
            fontWeight: 'bold',
          });
          t.anchor?.set?.(0.5);
          containerRow.addChild(t);
        }},
      ];

      const startY = 30;
      const rowH = 18;
      rows.forEach((row, idx) => {
        const rowContainer = new PIXI.Container();
        rowContainer.eventMode = 'none';
        rowContainer.x = 12;
        rowContainer.y = startY + idx * rowH;

        if (row.draw.length <= 1) {
          const icon = new PIXI.Graphics();
          icon.eventMode = 'none';
          row.draw(icon);
          rowContainer.addChild(icon);
        } else {
          const icon = new PIXI.Graphics();
          icon.eventMode = 'none';
          row.draw(icon, rowContainer);
        }

        rowContainer.children.forEach((child) => {
          if (child && typeof child === 'object') {
            child.x = 8;
            child.y = 8;
          }
        });

        const label = new PIXI.Text(row.label, lineStyle);
        label.x = 28;
        label.y = 0;
        rowContainer.addChild(label);
        container.addChild(rowContainer);
      });

      this.hudContainer.addChild(container);
      this._hexLegendHud = container;
    },

    /**
     * Show room name banner as a fixed HUD overlay at the top of the canvas.
     * @param {string} roomName - Room name
     * @param {string} [subtitle] - Optional subtitle (terrain, lighting, etc.)
     */
    showRoomBanner: function (roomName, subtitle) {
      if (!this.hudContainer || !this.app) return;

      // Remove previous banner if any
      if (this._roomBanner) {
        this.hudContainer.removeChild(this._roomBanner);
        this._roomBanner.destroy({ children: true });
        this._roomBanner = null;
      }

      const container = new PIXI.Container();
      const screenW = this.app.screen.width;

      // Background bar
      const bg = new PIXI.Graphics();
      bg.beginFill(0x1a202c, 0.85);
      bg.drawRoundedRect(10, 8, screenW - 20, subtitle ? 46 : 32, 6);
      bg.endFill();
      container.addChild(bg);

      // Room name
      const title = new PIXI.Text(roomName, {
        fontFamily: 'Arial',
        fontSize: 16,
        fontWeight: 'bold',
        fill: 0xf7fafc,
      });
      title.x = 20;
      title.y = 12;
      container.addChild(title);

      // Subtitle (terrain / lighting)
      if (subtitle) {
        const sub = new PIXI.Text(subtitle, {
          fontFamily: 'Arial',
          fontSize: 11,
          fill: 0xa0aec0,
        });
        sub.x = 20;
        sub.y = 32;
        container.addChild(sub);
      }

      this.hudContainer.addChild(container);
      this._roomBanner = container;
    },

    /**
     * Generate hexagonal grid.
     */
    generateHexGrid: function () {
      // Clear existing hexes
      this.hexContainer.removeChildren();
      this.gridContainer.removeChildren();
      this.clearSpreadInteractionTargets();
      this._spreadHoverAnchorKey = null;

      // Reset transient UI state tied to previous hex graphics
      this.stateManager.set('hoveredHex', null);
      this.uiManager.updateHoveredHex(null, null);
      this.uiManager.updateHoveredObject('None');
      if (this.uiManager.elements.selectedHex) {
        this.uiManager.elements.selectedHex.textContent = 'None';
      }
      this.stateManager.set('selectedHex', null);
      this.hideMovementRange();

      const hexSize = this.config.hexSize;
      const width = this.config.gridWidth;
      const height = this.config.gridHeight;

      // Calculate hex dimensions
      const hexWidth = hexSize * 2;
      const hexHeight = Math.sqrt(3) * hexSize;

      // Generate grid (flat-top orientation)
      for (let q = -Math.floor(width / 2); q < Math.ceil(width / 2); q++) {
        for (let r = -Math.floor(height / 2); r < Math.ceil(height / 2); r++) {
          this.createHex(q, r, hexSize);
        }
      }

      // Reapply room/obstacle styling for the rebuilt grid
      this.paintActiveRoom();

      // If an entity remains selected, refresh its movement range overlay with the new grid sizing
      const selectedEntity = this.stateManager.get('selectedEntity');
      if (selectedEntity) {
        this.showMovementRange(selectedEntity);
      }

      this.refreshFogOfWar();
      this.renderOrientationReferenceHex();

      console.log(`Generated ${width}x${height} hex grid`);
    },

    /**
     * Create a single hex.
     */
    createHex: function (q, r, size) {
      const hex = new PIXI.Graphics();
      const pos = this.axialToPixel(q, r, size);

      // Draw hex shape
      hex.beginFill(0x2d3748);
      hex.lineStyle(1, 0x4a5568, 1);
      
      // Draw hexagon (flat-top)
      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = size * Math.cos(angle);
        const y = size * Math.sin(angle);
        
        if (i === 0) {
          hex.moveTo(x, y);
        } else {
          hex.lineTo(x, y);
        }
      }
      hex.closePath();
      hex.endFill();

      // Position hex
      hex.x = pos.x;
      hex.y = pos.y;

      // Store hex data
      hex.hexData = { q, r };

      // Make interactive
      hex.interactive = true;
      hex.buttonMode = true;

      // Event handlers
      hex.on('pointerover', () => this.onHexHover(hex));
      hex.on('pointerout', () => this.onHexOut(hex));
      hex.on('pointerdown', (event) => this.onHexClick(hex, event));

      this.hexContainer.addChild(hex);

      // Add coordinates text if enabled
      if (this.stateManager.get('showCoordinates')) {
        this.addHexCoordinates(hex, q, r, pos);
      }
    },

    /**
     * Add coordinate text to hex.
     */
    addHexCoordinates: function (hex, q, r, pos) {
      const text = new PIXI.Text(`${q},${r}`, {
        fontFamily: 'Arial',
        fontSize: 10,
        fill: 0x718096,
        align: 'center',
      });
      
      text.anchor.set(0.5);
      text.x = pos.x;
      text.y = pos.y;
      text.visible = Boolean(this.stateManager.get('showCoordinates'));
      
      this.gridContainer.addChild(text);
      hex.hexCoordText = text;
    },

    /**
     * Show or hide entity labels for entities located at a specific hex.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @param {boolean} visible - Visibility toggle
     */
    setEntityLabelsForHex: function (q, r, visible) {
      if (!this.entityManager) {
        return;
      }

      // Keep in-world hover labels disabled to avoid screen-filling text.
      // Exact hover/click feedback is provided through the HUD panels and the
      // spread click targets instead of rendering every name over the map.
      this.hideAllEntityLabels();
      const shouldShowLabels = false;

      const entities = this.entityManager.getEntitiesWith('PositionComponent', 'RenderComponent');
      entities.forEach((entity) => {
        const position = entity.getComponent('PositionComponent');
        const render = entity.getComponent('RenderComponent');
        if (!position || !render) {
          return;
        }

        if (position.q === q && position.r === r) {
          render._hoverLabelVisible = shouldShowLabels;
        }
      });
    },

    /**
     * Spread co-located entities apart while hovering a crowded hex.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @param {boolean} active - Whether spread should be active
     */
    setEntitySpreadForHex: function (q, r, active) {
      if (!this.entityManager) {
        return;
      }

      const entities = this.getLiveEntitiesAtHex(q, r);
      if (!entities.length) {
        return;
      }

      const currentHexSize = Number(this.config?.hexSize || 0);
      const spreadRadius = currentHexSize > 0 ? currentHexSize * 1.0 : 30;

      if (!active || entities.length <= 1) {
        entities.forEach((entity) => {
          const render = entity.getComponent('RenderComponent');
          if (!render) {
            return;
          }
          render._spreadOffsetX = 0;
          render._spreadOffsetY = 0;
        });
        if (this._spreadExpandedHexKey === `${q}:${r}`) {
          this._spreadExpandedHexKey = null;
        }
        return;
      }

      entities.forEach((entity, index) => {
        const render = entity.getComponent('RenderComponent');
        if (!render) {
          return;
        }

        const angle = ((Math.PI * 2) / entities.length) * index - (Math.PI / 2);
        render._spreadOffsetX = Math.cos(angle) * spreadRadius;
        render._spreadOffsetY = Math.sin(angle) * spreadRadius;
      });

      this._spreadExpandedHexKey = `${q}:${r}`;
      this.refreshSpreadInteractionTargets(q, r);
    },

    /**
     * Remove temporary click targets for spread entities.
     */
    clearSpreadInteractionTargets: function () {
      if (!this.interactionContainer) {
        return;
      }

      this.interactionContainer.removeChildren().forEach((child) => {
        child.destroy({ children: true });
      });
    },

    /**
     * Build temporary click targets for entities visually spread from a crowded hex.
     * @param {number} q
     * @param {number} r
     */
    refreshSpreadInteractionTargets: function (q, r) {
      this.clearSpreadInteractionTargets();

      if (!this.interactionContainer) {
        return;
      }

      const entities = this.getLiveEntitiesAtHex(q, r);
      if (entities.length <= 1) {
        return;
      }

      const hexKey = `${q}:${r}`;
      entities.forEach((entity) => {
        const render = entity.getComponent('RenderComponent');
        const center = this.getRenderedEntityCenter(entity);
        if (!render || !center) {
          return;
        }

        const spriteWidth = Number(render?.sprite?.width || 0);
        const spriteHeight = Number(render?.sprite?.height || 0);
        const hitRadius = Math.max(
          this.config.hexSize * 0.42,
          spriteWidth * 0.4,
          spriteHeight * 0.4
        );

        const target = new PIXI.Graphics();
        target.beginFill(0xffffff, 0.001);
        target.drawCircle(0, 0, hitRadius);
        target.endFill();
        target.x = center.x;
        target.y = center.y;
        target.zIndex = 9500 + (render.zIndex || 0);
        target.eventMode = 'static';
        target.interactive = true;
        target.cursor = 'pointer';

        target.on('pointerover', () => {
          this._spreadHoverAnchorKey = hexKey;
          this.setEntityLabelsForHex(q, r, true);
          const identity = entity.getComponent('IdentityComponent');
          this.uiManager?.updateHoveredObject(identity?.name || this.getObjectLabelAtHex(q, r));
        });

        target.on('pointerout', () => {
          if (this._spreadHoverAnchorKey === hexKey) {
            this._spreadHoverAnchorKey = null;
          }
          this.scheduleSpreadHoverClear(q, r);
        });

        target.on('pointertap', (event) => {
          if (typeof event?.stopPropagation === 'function') {
            event.stopPropagation();
          }
          this.handleEntityClick(entity, q, r, event);
        });

        this.interactionContainer.addChild(target);
      });
    },

    /**
     * Defer clearing spread state so pointer travel from the hex to a spread item
     * does not immediately collapse the hover layout.
     * @param {number} q
     * @param {number} r
     */
    scheduleSpreadHoverClear: function (q, r) {
      if (this._spreadClearTimer) {
        clearTimeout(this._spreadClearTimer);
      }

      const hexKey = `${q}:${r}`;
      this._spreadClearTimer = setTimeout(() => {
        this._spreadClearTimer = null;

        if (this._spreadHoverAnchorKey === hexKey) {
          return;
        }

        const hoveredHex = this.stateManager.get('hoveredHex');
        if (hoveredHex?.hexData?.q === q && hoveredHex?.hexData?.r === r) {
          return;
        }

        this.clearCrowdedHexHoverState(q, r);
      }, 120);
    },

    /**
     * Collapse temporary crowded-hex hover state and restore idle UI.
     * @param {?number} q
     * @param {?number} r
     */
    clearCrowdedHexHoverState: function (q = null, r = null) {
      if (this._spreadClearTimer) {
        clearTimeout(this._spreadClearTimer);
        this._spreadClearTimer = null;
      }

      const targets = [];
      const addTarget = (targetQ, targetR) => {
        if (!Number.isFinite(targetQ) || !Number.isFinite(targetR)) {
          return;
        }
        const key = `${targetQ}:${targetR}`;
        if (targets.some((target) => target.key === key)) {
          return;
        }
        targets.push({ key, q: targetQ, r: targetR });
      };

      addTarget(q, r);

      const hoveredHex = this.stateManager.get('hoveredHex');
      if (hoveredHex?.hexData) {
        addTarget(hoveredHex.hexData.q, hoveredHex.hexData.r);
      }

      targets.forEach((target) => {
        this.setEntityLabelsForHex(target.q, target.r, false);
        this.setEntitySpreadForHex(target.q, target.r, false);

        const renderedHex = this.findHexByCoords(target.q, target.r);
        if (renderedHex && this.stateManager.get('selectedHex') !== renderedHex) {
          this.resetHexAppearance(renderedHex);
        }
        if (renderedHex?.hexCoordText) {
          renderedHex.hexCoordText.visible = Boolean(this.stateManager.get('showCoordinates'));
        }
      });

      this.clearSpreadInteractionTargets();
      this._spreadHoverAnchorKey = null;
      this.stateManager.set('hoveredHex', null);
      this.uiManager.updateHoveredHex(null, null);
      this.uiManager.updateHoveredObject('None');
      this.uiManager.updateHexDetails(null);
    },

    /**
     * Clear all temporary hover spread offsets.
     */
    clearAllEntitySpreadOffsets: function () {
      if (!this.entityManager) {
        return;
      }

      const entities = this.entityManager.getEntitiesWith('RenderComponent');
      entities.forEach((entity) => {
        const render = entity.getComponent('RenderComponent');
        if (!render) {
          return;
        }
        render._spreadOffsetX = 0;
        render._spreadOffsetY = 0;
      });
    },

    /**
     * Hide all entity labels until hover reveals specific hex labels.
     */
    hideAllEntityLabels: function () {
      if (!this.entityManager) {
        return;
      }

      const entities = this.entityManager.getEntitiesWith('RenderComponent');
      entities.forEach((entity) => {
        const render = entity.getComponent('RenderComponent');
        if (!render) {
          return;
        }
        render._hoverLabelVisible = false;
      });
    },

    /**
     * Convert axial coordinates (q, r) to pixel position.
     */
    axialToPixel: function (q, r, size) {
      const x = size * (3 / 2 * q);
      const y = size * (Math.sqrt(3) / 2 * q + Math.sqrt(3) * r);
      return { x, y };
    },

    /**
     * Convert pixel position to axial coordinates.
     */
    pixelToAxial: function (x, y, size) {
      const q = (2 / 3 * x) / size;
      const r = (-1 / 3 * x + Math.sqrt(3) / 3 * y) / size;
      return this.roundAxial(q, r);
    },

    /**
     * Round fractional axial coordinates to nearest hex.
     */
    roundAxial: function (q, r) {
      const s = -q - r;
      
      let rq = Math.round(q);
      let rr = Math.round(r);
      let rs = Math.round(s);
      
      const qDiff = Math.abs(rq - q);
      const rDiff = Math.abs(rr - r);
      const sDiff = Math.abs(rs - s);
      
      if (qDiff > rDiff && qDiff > sDiff) {
        rq = -rr - rs;
      } else if (rDiff > sDiff) {
        rr = -rq - rs;
      }
      
      return { q: rq, r: rr };
    },

    /**
     * Hex hover event.
     */
    onHexHover: function (hex) {
      if (this._spreadClearTimer) {
        clearTimeout(this._spreadClearTimer);
        this._spreadClearTimer = null;
      }

      const incomingHexKey = hex?.hexData ? `${hex.hexData.q}:${hex.hexData.r}` : null;
      if (this._spreadExpandedHexKey && this._spreadExpandedHexKey !== incomingHexKey) {
        const [prevQ, prevR] = this._spreadExpandedHexKey.split(':').map(Number);
        if (Number.isFinite(prevQ) && Number.isFinite(prevR)) {
          this.setEntityLabelsForHex(prevQ, prevR, false);
          this.setEntitySpreadForHex(prevQ, prevR, false);
        }
        this.clearSpreadInteractionTargets();
      }

      const previousHover = this.stateManager.get('hoveredHex');
      if (previousHover?.hexCoordText) {
        previousHover.hexCoordText.visible = false;
      }
      if (previousHover?.hexData) {
        this.setEntityLabelsForHex(previousHover.hexData.q, previousHover.hexData.r, false);
        this.setEntitySpreadForHex(previousHover.hexData.q, previousHover.hexData.r, false);
        this.clearSpreadInteractionTargets();
      }

      // Highlight hex
      hex.clear();
      hex.beginFill(0x4a5568);
      hex.lineStyle(2, 0xfbbf24, 1);
      
      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = this.config.hexSize * Math.cos(angle);
        const y = this.config.hexSize * Math.sin(angle);
        
        if (i === 0) {
          hex.moveTo(x, y);
        } else {
          hex.lineTo(x, y);
        }
      }
      hex.closePath();
      hex.endFill();

      this.stateManager.set('hoveredHex', hex);
      if (hex.hexCoordText) {
        hex.hexCoordText.visible = true;
      }
      
      // Update UI
      const { q, r } = hex.hexData;
      this._spreadHoverAnchorKey = `${q}:${r}`;
      this.setEntityLabelsForHex(q, r, true);
      this.setEntitySpreadForHex(q, r, true);
      this.uiManager.updateHoveredHex(q, r);
      this.uiManager.updateHoveredObject(this.getObjectLabelAtHex(q, r));
      this.uiManager.updateHexDetails(this.getHexDetail(q, r));
    },

    /**
      this._spreadExpandedHexKey = null;
     * Hex out event.
     */
    onHexOut: function (hex) {
      // Reset hex appearance (unless it's selected)
      if (this.stateManager.get('selectedHex') !== hex) {
        this.resetHexAppearance(hex);
      }

      if (hex?.hexCoordText) {
        const showCoordinates = Boolean(this.stateManager.get('showCoordinates'));
        hex.hexCoordText.visible = showCoordinates;
      }
      if (hex?.hexData) {
        const hexKey = `${hex.hexData.q}:${hex.hexData.r}`;
        if (this._spreadHoverAnchorKey === hexKey) {
          this._spreadHoverAnchorKey = null;
        }
        this.scheduleSpreadHoverClear(hex.hexData.q, hex.hexData.r);
      }

      this.stateManager.set('hoveredHex', null);
    },

    /**
     * Handle an exact entity click, including items and obstacles.
     * @param {Entity} entity
     * @param {number} q
     * @param {number} r
     * @param {PIXI.FederatedPointerEvent|null} pointerEvent
     * @returns {boolean}
     */
    handleEntityClick: function (entity, q, r, pointerEvent = null) {
      if (!entity) {
        return false;
      }

      const selectedEntity = this.stateManager.get('selectedEntity');
      const actionMode = this.stateManager.get('actionMode') || 'attack';

      if (selectedEntity && actionMode === 'interact' && entity.id !== selectedEntity.id) {
        if (this.performInteractAtHex(selectedEntity, q, r, entity)) {
          this.refreshSelectedHexContents(q, r);
          return true;
        }
      }

      if (selectedEntity && entity.id !== selectedEntity.id) {
        const attackerCombat = selectedEntity.getComponent('CombatComponent');
        const targetCombat = entity.getComponent('CombatComponent');

        if (actionMode === 'attack' && attackerCombat && targetCombat && attackerCombat.isHostileTo(targetCombat)) {
          const canAttackCheck = this.combatSystem.canAttack(selectedEntity, entity);
          console.info('Click attack check', { actorId: selectedEntity.id, targetId: entity.id, mode: actionMode, check: canAttackCheck });
          if (!canAttackCheck.canAttack) {
            console.warn('Cannot attack target', canAttackCheck.reason);
            return true;
          }

          this.performAttack(selectedEntity, entity);
          return true;
        }
      }

      if (entity.hasComponent('MovementComponent')) {
        this.selectEntity(entity);
        this.refreshSelectedHexContents(q, r);
        return true;
      }

      this.uiManager.showEntityInfo(entity);
      this.clearCrowdedHexHoverState(q, r);
      if (this.uiManager.elements.actionInstruction) {
        const identity = entity.getComponent('IdentityComponent');
        this.uiManager.elements.actionInstruction.textContent = `Inspecting ${identity?.name || 'entity'} in hex (${q}, ${r}).`;
      }
      this.refreshSelectedHexContents(q, r);
      return true;
    },

    /**
     * Hex click event.
     */
    onHexClick: function (hex, pointerEvent = null) {
      const { q, r } = hex.hexData;

      if (this.playerAutomation?.active) {
        this.notifyAutomationManualLock?.();
        return;
      }

      this.refreshSelectedHexContents(q, r);

      // Game Coordinator intercept — routes clicks to the active phase handler.
      // Falls through to legacy logic if the coordinator doesn't consume the click.
      if (this.gameCoordinator?.isActive() && this.gameCoordinator.handleHexClick(q, r)) {
        return;
      }
      
      // Mode 1: Room transition if hex is a passable room connection endpoint.
      if (this.tryTransitionAtHex(q, r)) {
        return;
      }
      
      // Mode 2: Check if clicking on an entity
      const entitiesAtPos = this.getLiveEntitiesAtHex(q, r);
      const pickedEntity = this.pickEntityAtHexFromPointer(q, r, pointerEvent, entitiesAtPos);
      const selectedEntity = this.stateManager.get('selectedEntity');
      const entitiesToCheck = pickedEntity
        ? [pickedEntity, ...entitiesAtPos.filter((entity) => entity.id !== pickedEntity.id)]
        : entitiesAtPos;

      for (const entity of entitiesToCheck) {
        const pos = entity.getComponent('PositionComponent');
        if (pos.q === q && pos.r === r) {
          if (this.handleEntityClick(entity, q, r, pointerEvent)) {
            return;
          }
        }
      }
      
      // Mode 3: Move selected entity
      const actionMode = this.stateManager.get('actionMode') || 'attack';
      let movementRange = this.stateManager.get('movementRange');

      // If we lost the cached range (e.g., after switching modes), rebuild so clicks still work.
      if (selectedEntity && actionMode === 'move' && (!movementRange || movementRange.size === 0)) {
        this.showMovementRange(selectedEntity);
        movementRange = this.stateManager.get('movementRange');
      }

      if (selectedEntity && movementRange) {
        const hexKey = `${q}_${r}`;
        if (movementRange.has(hexKey)) {
          if (actionMode !== 'move') {
            // Require explicit move mode to avoid accidental moves while targeting.
            this.uiManager.updateActionMode('attack', { canAct: true, canInteract: true, moveLeft: 0, isPlayersTurn: true });
            return;
          }
          // Try to move entity
          const success = this.movementSystem.moveEntity(selectedEntity, q, r);
          if (success) {
            console.log(`Moved entity to (${q}, ${r})`);
            // Refresh movement range after move
            this.showMovementRange(selectedEntity);
            const actions = selectedEntity.getComponent('ActionsComponent');
            const movementComp = selectedEntity.getComponent('MovementComponent');
            const combat = selectedEntity.getComponent('CombatComponent');
            const identity = selectedEntity.getComponent('IdentityComponent');
            const name = identity ? identity.name : `Entity ${selectedEntity.id}`;
            const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');
            if (actions && movementComp) {
              this.uiManager.updateCurrentTurn(name, actions, movementComp, actions.hasReactionAvailable(), combat?.team, isPlayersTurn);
            }
            this.refreshFogOfWar();
          }
          return;
        }
      }

      if (selectedEntity && actionMode === 'interact') {
        const interacted = this.performInteractAtHex(selectedEntity, q, r);
        if (interacted) {
          return;
        }
      }
      
      // Mode 4: Default hex selection
      // Deselect previous hex
      const previousSelectedHex = this.stateManager.get('selectedHex');
      if (previousSelectedHex) {
        this.onHexOut(previousSelectedHex);
      }

      this.setSelectedHex(hex);
      this.refreshSelectedHexContents(q, r);
      
      console.log('Selected hex:', q, r);
    },

    /**
     * Return all live ECS entities on the given hex, sorted top-down by render order.
     * @param {number} q
     * @param {number} r
     * @returns {Array<Entity>}
     */
    getLiveEntitiesAtHex: function (q, r) {
      if (!this.entityManager) {
        return [];
      }

      const entities = this.entityManager.getEntitiesWith('PositionComponent', 'IdentityComponent');
      return entities
        .filter((entity) => {
          const pos = entity.getComponent('PositionComponent');
          return pos?.q === q && pos?.r === r;
        })
        .sort((a, b) => {
          const ar = a.getComponent('RenderComponent');
          const br = b.getComponent('RenderComponent');
          return (br?.zIndex || 0) - (ar?.zIndex || 0);
        });
    },

    /**
     * Resolve an entity's rendered center position, including hover spread.
     * @param {Entity} entity
     * @returns {{x:number, y:number}|null}
     */
    getRenderedEntityCenter: function (entity) {
      if (!entity) {
        return null;
      }

      const position = entity.getComponent('PositionComponent');
      const render = entity.getComponent('RenderComponent');
      if (!position || !render) {
        return null;
      }

      const base = this.axialToPixel(position.q, position.r, this.config.hexSize);
      const offsetX = Number.isFinite(render._spreadOffsetX) ? render._spreadOffsetX : 0;
      const offsetY = Number.isFinite(render._spreadOffsetY) ? render._spreadOffsetY : 0;

      return {
        x: base.x + offsetX,
        y: base.y + offsetY,
      };
    },

    /**
     * Pick the exact rendered entity under the pointer within a crowded hex.
     * @param {number} q
     * @param {number} r
     * @param {PIXI.FederatedPointerEvent|null} pointerEvent
     * @param {Array<Entity>} entitiesAtPos
     * @returns {Entity|null}
     */
    pickEntityAtHexFromPointer: function (q, r, pointerEvent, entitiesAtPos = []) {
      if (!Array.isArray(entitiesAtPos) || !entitiesAtPos.length) {
        return null;
      }

      if (!pointerEvent?.data || !this.objectContainer) {
        return entitiesAtPos[0] || null;
      }

      const localPoint = pointerEvent.data.getLocalPosition(this.objectContainer);
      let bestMatch = null;

      entitiesAtPos.forEach((entity) => {
        const render = entity.getComponent('RenderComponent');
        const center = this.getRenderedEntityCenter(entity);
        if (!render || !center) {
          return;
        }

        const dx = localPoint.x - center.x;
        const dy = localPoint.y - center.y;
        const distance = Math.sqrt((dx * dx) + (dy * dy));
        const spriteWidth = Number(render?.sprite?.width || 0);
        const spriteHeight = Number(render?.sprite?.height || 0);
        const hitRadius = Math.max(
          this.config.hexSize * 0.28,
          spriteWidth * 0.35,
          spriteHeight * 0.35
        );

        if (distance > hitRadius) {
          return;
        }

        if (!bestMatch || distance < bestMatch.distance) {
          bestMatch = { entity, distance };
        }
      });

      return bestMatch?.entity || entitiesAtPos[0] || null;
    },

    /**
     * Build view models for the Selected Hex Contents panel.
     * @param {number} q
     * @param {number} r
     * @returns {Array<Object>}
     */
    getHexOccupantEntries: function (q, r) {
      const selectedEntity = this.stateManager.get('selectedEntity');
      return this.getLiveEntitiesAtHex(q, r).map((entity) => {
        const identity = entity.getComponent('IdentityComponent');
        const combat = entity.getComponent('CombatComponent');
        return {
          entityId: entity.id,
          name: identity?.name || `Entity ${entity.id}`,
          typeLabel: identity?.entityType || 'entity',
          teamLabel: combat?.team || '',
          canSelect: entity.hasComponent('MovementComponent'),
          isSelected: selectedEntity?.id === entity.id,
        };
      });
    },

    /**
     * Refresh the Selected Hex Contents panel for an exact hex.
     * @param {number} q
     * @param {number} r
     */
    refreshSelectedHexContents: function (q, r) {
      if (!this.uiManager) {
        return;
      }

      this.uiManager.updateSelectedHex(q, r);
      const occupants = this.getHexOccupantEntries(q, r);
      this.uiManager.updateSelectedHexContents(occupants, q, r, (entityId, mode) => {
        const entity = this.entityManager?.getEntity(entityId);
        if (!entity) {
          return;
        }

        if (mode === 'select' && entity.hasComponent('MovementComponent')) {
          this.selectEntity(entity);
          return;
        }

        this.uiManager.showEntityInfo(entity);
        if (this.uiManager.elements.actionInstruction) {
          const identity = entity.getComponent('IdentityComponent');
          this.uiManager.elements.actionInstruction.textContent = `Inspecting ${identity?.name || 'entity'} in hex (${q}, ${r}).`;
        }
      });

      if (occupants.length > 1 && this.uiManager.elements.actionInstruction) {
        this.uiManager.elements.actionInstruction.textContent = `Multiple entities occupy hex (${q}, ${r}). Use Selected Hex Contents to inspect or select the exact one you want.`;
      }
    },
    
    /**
     * Create a game entity using ECS architecture.
     * @param {number} q - Hex Q coordinate
     * @param {number} r - Hex R coordinate
     * @param {string} entityType - Entity type from EntityType enum
     * @param {string} name - Entity name
     * @param {string} spriteKey - Optional sprite key
     * @returns {Entity} Created entity
     */
    createEntityObject: function (q, r, entityType, name, spriteKey = null, options = {}) {
      // Create new entity
      const entity = this.entityManager.createEntity();
      
      //Add core components
      entity.addComponent('PositionComponent', new PositionComponent(q, r));
      entity.addComponent('IdentityComponent', new IdentityComponent(name, entityType));
      const renderComp = new RenderComponent(spriteKey);
      const explicitScale = Number(options.scale);
      renderComp.orientation = String(options.orientation || 'n').toLowerCase();
      renderComp.scale = Number.isFinite(explicitScale)
        ? explicitScale
        : (entityType === EntityType.ITEM ? 0.4 : 1.0);
      renderComp.zIndex = this.getEntityRenderZIndex(entityType, q, r);
      if (options.objectCategory) {
        renderComp.objectCategory = options.objectCategory;
      }
      if (options.objectColor) {
        renderComp.objectColor = options.objectColor;
      }
      entity.addComponent('RenderComponent', renderComp);
      
      // Add components based on entity type
      if (entityType === EntityType.CREATURE || entityType === EntityType.PLAYER_CHARACTER || entityType === EntityType.NPC) {
        const statsConfig = options.stats || {};
        const movementSpeed = options.movementSpeed ?? statsConfig.speed ?? 30;
        const actionsPerTurn = options.actionsPerTurn ?? 3;

        // Add stats
        const stats = new StatsComponent({ 
          speed: movementSpeed,
          maxHp: statsConfig.maxHp ?? 20,
          currentHp: statsConfig.currentHp ?? statsConfig.maxHp ?? 20,
          ac: statsConfig.ac ?? 10,
          perception: statsConfig.perception ?? 0
        });
        entity.addComponent('StatsComponent', stats);
        
        // Add movement
        const movement = new MovementComponent(movementSpeed);
        entity.addComponent('MovementComponent', movement);
        
        // Add actions (3-action economy)
        const actions = new ActionsComponent(actionsPerTurn);
        entity.addComponent('ActionsComponent', actions);
        
        // Add combat
        const team = this.resolveTeamPreference(options.team, entityType);
        const combat = new CombatComponent({ 
          team: team,
          initiativeBonus: statsConfig.initiative_bonus ?? options.initiativeBonus ?? 0,
          attackBonus: statsConfig.attack_bonus ?? 0
        });
        entity.addComponent('CombatComponent', combat);
      } else if (entityType === EntityType.ITEM || entityType === EntityType.OBSTACLE) {
        // Items/furniture should be targetable but not join initiative.
        const statsConfig = options.stats || {};
        const stats = new StatsComponent({
          speed: 0,
          maxHp: statsConfig.maxHp ?? 10,
          currentHp: statsConfig.currentHp ?? statsConfig.maxHp ?? 10,
          ac: statsConfig.ac ?? 10,
          perception: statsConfig.perception ?? 0
        });
        entity.addComponent('StatsComponent', stats);
      }
      
      console.log(`Created entity "${name}" (${entityType}) at (${q}, ${r})`);
      return entity;
    },

    /**
     * Compute render ordering so multiple entities can share one hex.
     * Higher values render later/on top.
     *
     * @param {string} entityType - Entity type from EntityType enum
     * @param {number} q - Hex q coordinate
     * @param {number} r - Hex r coordinate
     * @returns {number}
     */
    getEntityRenderZIndex: function (entityType, q, r) {
      const depthBias = ((Number.isFinite(r) ? r : 0) * 100) + (Number.isFinite(q) ? q : 0);
      switch (entityType) {
        case EntityType.OBSTACLE:
          return 1000 + depthBias;
        case EntityType.ITEM:
          return 2000 + depthBias;
        case EntityType.CREATURE:
        case EntityType.NPC:
          return 3000 + depthBias;
        case EntityType.PLAYER_CHARACTER:
          return 4000 + depthBias;
        default:
          return 2500 + depthBias;
      }
    },

    /**
     * Resolve team preference to CombatComponent team value.
     */
    resolveTeamPreference: function (teamPreference, entityType) {
      const normalized = teamPreference ? String(teamPreference).toLowerCase() : null;
      if (normalized === 'player') {
        return Team.PLAYER;
      }
      if (normalized === 'ally') {
        return Team.ALLY;
      }
      if (normalized === 'neutral') {
        return Team.NEUTRAL;
      }
      if (normalized === 'enemy') {
        return Team.ENEMY;
      }

      if (entityType === EntityType.PLAYER_CHARACTER) {
        return Team.PLAYER;
      }
      if (entityType === EntityType.CREATURE) {
        return Team.ENEMY;
      }
      return Team.NEUTRAL;
    },
    
    /**
     * Select an entity for movement.
     * @param {Entity} entity - Entity to select
     */
    selectEntity: function (entity) {
      const previousEntity = this.stateManager.get('selectedEntity');
      if (previousEntity?.id === entity?.id) {
        this.syncLaunchCharacterRuntimeFromEntity(entity);
        this.syncTokenBadgeState();
        return;
      }

      // Deselect previous entity
      if (previousEntity) {
        this.deselectEntity();
      }
      
      this.stateManager.set('selectedEntity', entity);
      // Default to attack mode when a new player entity is selected
      this.stateManager.set('actionMode', 'attack');
      
      // Check if entity can move
      const movement = entity.getComponent('MovementComponent');
      if (!movement) {
        console.warn('Entity has no MovementComponent — selection continues without movement range');
      } else {
        // Calculate and show movement range
        this.showMovementRange(entity);
      }
      
      // Update UI
      const identity = entity.getComponent('IdentityComponent');
      const name = identity ? identity.name : `Entity ${entity.id}`;
      console.log(`Selected entity: ${name}`);
      
      // Show entity info panel via UIManager
      this.uiManager.showEntityInfo(entity);
      this.syncLaunchCharacterRuntimeFromEntity(entity);

      const actions = entity.getComponent('ActionsComponent');
      const combat = entity.getComponent('CombatComponent');
      const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');
      this.uiManager.updateActionMode('attack', {
        canAct: actions ? actions.actionsRemaining > 0 : false,
        canInteract: actions ? actions.actionsRemaining > 0 : false,
        moveLeft: movement ? movement.movementRemaining : 0,
        isPlayersTurn
      });
      this.uiManager.refreshActionRail();
      this.refreshFogOfWar(entity);
      this.syncTokenBadgeState();
    },
    
    /**
     * Deselect currently selected entity.
     */
    deselectEntity: function () {
      const selectedEntity = this.stateManager.get('selectedEntity');
      if (!selectedEntity) {
        return;
      }
      
      // Remove tint from sprite (no-op now — tint is never set, but keep for safety)
      const render = selectedEntity.getComponent('RenderComponent');
      if (render && render.sprite) {
        render.sprite.tint = 0xffffff; // Reset to white
      }
      
      this.stateManager.set('selectedEntity', null);
      this.hideMovementRange();
      this.hideAttackTargets();
      this.hideFogOfWar();
      
      // Hide entity info panel
      this.uiManager.hideEntityInfo();
      this.uiManager.refreshActionRail();
      
      this.syncTokenBadgeState();
      
      console.log('Entity deselected');
    },
    
    /**
     * Sync per-token badge state flags onto all RenderComponents.
     * Sets _isSelected, _isCurrentTurn, _conditions, and _isInteractable on each entity's
     * RenderComponent so RenderSystem can draw rings/badges without coupling to stateManager.
     *
     * Interactable types: item, npc, obstacle.
     */
    syncTokenBadgeState: function () {
      const selectedEntity = this.stateManager.get('selectedEntity');
      const selectedId = selectedEntity ? selectedEntity.id : null;
      const currentTurnEntity = this.turnManagementSystem
        ? this.turnManagementSystem.getCurrentTurnEntity()
        : null;
      const currentTurnId = currentTurnEntity ? currentTurnEntity.id : null;

      const interactableTypes = new Set(['item', 'npc', 'obstacle']);

      const entities = this.entityManager.getAllEntities();
      for (const entity of entities) {
        const render = entity.getComponent('RenderComponent');
        if (!render) {
          continue;
        }

        render._isSelected = entity.id === selectedId;
        render._isCurrentTurn = entity.id === currentTurnId;

        // Conditions: default empty; will be populated from server hydration in future
        if (!Array.isArray(render._conditions)) {
          render._conditions = [];
        }

        const identity = entity.getComponent('IdentityComponent');
        render._isInteractable = identity
          ? interactableTypes.has(identity.entityType)
          : false;
      }
    },

    /**
     * Show movement range overlay for entity.
     * @param {Entity} entity - Entity to show range for
     */
    showMovementRange: function (entity) {
      // Clear existing overlay
      this.hideMovementRange();
      
      // Calculate movement range
      const movementRange = this.movementSystem.calculateMovementRange(entity);
      this.stateManager.set('movementRange', movementRange);

      const movement = entity.getComponent('MovementComponent');
      console.info('Range: movement range calculated', {
        entityId: entity.id,
        movementRemaining: movement?.movementRemaining,
        reachable: movementRange.size
      });
      
      // Create overlay graphics
      const movementRangeOverlay = new PIXI.Graphics();
      
      // Draw reachable hexes
      movementRange.forEach(hexKey => {
        const [q, r] = hexKey.split('_').map(Number);
        const pos = this.axialToPixel(q, r, this.config.hexSize);
        
        movementRangeOverlay.beginFill(0x3b82f6, 0.2); // Blue with transparency
        movementRangeOverlay.lineStyle(2, 0x60a5fa, 0.5);
        
        for (let i = 0; i < 6; i++) {
          const angle = (Math.PI / 3) * i;
          const x = pos.x + this.config.hexSize * Math.cos(angle);
          const y = pos.y + this.config.hexSize * Math.sin(angle);
          
          if (i === 0) {
            movementRangeOverlay.moveTo(x, y);
          } else {
            movementRangeOverlay.lineTo(x, y);
          }
        }
        movementRangeOverlay.closePath();
        movementRangeOverlay.endFill();
      });
      
      // Ensure the overlay never intercepts clicks.
      movementRangeOverlay.interactive = false;
      movementRangeOverlay.eventMode = 'none';
      movementRangeOverlay.zIndex = 9000;

      this.uiContainer.addChild(movementRangeOverlay);
      this.stateManager.set('movementRangeOverlay', movementRangeOverlay);
    },
    
    /**
     * Hide movement range overlay.
     */
    hideMovementRange: function () {
      const movementRangeOverlay = this.stateManager.get('movementRangeOverlay');
      if (movementRangeOverlay) {
        this.uiContainer.removeChild(movementRangeOverlay);
        movementRangeOverlay.destroy();
        this.stateManager.set('movementRangeOverlay', null);
      }
      this.stateManager.set('movementRange', null);
    },

    /**
     * Show hostile targets for attack mode.
     * @param {Entity} actor
     */
    showAttackTargets: function (actor) {
      this.hideAttackTargets();
      const targets = this.getHostileTargets(actor);
      const overlay = new PIXI.Container();
      overlay.zIndex = 9001;

      targets.forEach(({ target }) => {
        const posComp = target.getComponent('PositionComponent');
        if (!posComp) return;
        const pos = this.axialToPixel(posComp.q, posComp.r, this.config.hexSize);
        const radius = this.config.hexSize * 0.9;

        const ring = new PIXI.Graphics();
        ring.beginFill(0xef4444, 0.15);
        ring.lineStyle(2, 0xf97316, 0.9);
        ring.drawCircle(0, 0, radius * 0.6);
        ring.endFill();
        ring.x = pos.x;
        ring.y = pos.y;
        ring.targetId = target.id;
        ring.eventMode = 'static';
        ring.interactive = true;
        ring.cursor = 'pointer';

        ring.on('pointertap', () => {
          const currentActionMode = this.stateManager.get('actionMode');
          const attacker = this.stateManager.get('selectedEntity') || actor;
          if (currentActionMode !== 'attack') {
            console.warn('Tap ignored: not in attack mode');
            return;
          }
          const targetEntity = this.entityManager.getEntity(ring.targetId);
          const canAttackCheck = targetEntity ? this.combatSystem.canAttack(attacker, targetEntity) : { canAttack: false, reason: 'Target missing' };
          console.info('Overlay attack tap', { attackerId: attacker?.id, targetId: ring.targetId, check: canAttackCheck });
          if (!canAttackCheck.canAttack) {
            return;
          }
          this.performAttack(attacker, targetEntity);
        });

        overlay.addChild(ring);
      });

      // Allow pointer events only on target rings so movement clicks pass through elsewhere.
      overlay.eventMode = 'passive';

      this.uiContainer.addChild(overlay);
      this.stateManager.set('attackTargetsOverlay', overlay);

      console.info('Range: attack targets highlighted', {
        actorId: actor.id,
        targets: targets.map(({ target }) => target.id)
      });
    },

    /**
     * Hide attack target overlay.
     */
    hideAttackTargets: function () {
      const overlay = this.stateManager.get('attackTargetsOverlay');
      if (overlay) {
        this.uiContainer.removeChild(overlay);
        overlay.destroy({ children: true });
        this.stateManager.set('attackTargetsOverlay', null);
      }
    },

    /**
     * Refresh fog-of-war overlay for the currently selected or active player actor.
     * @param {Entity|null} actorOverride - Optional explicit actor
     */
    refreshFogOfWar: function (actorOverride = null) {
      const showFog = this.stateManager.get('showFog');
      if (!showFog) {
        this.hideFogOfWar();
        return;
      }

      const selected = actorOverride || this.stateManager.get('selectedEntity');
      const selectedCombat = selected?.getComponent?.('CombatComponent');
      const selectedIsPlayer = selectedCombat?.isPlayerTeam ? selectedCombat.isPlayerTeam() : (selectedCombat?.team === Team.PLAYER || selectedCombat?.team === 'player');

      let actor = selectedIsPlayer ? selected : null;
      if (!actor && this.turnManagementSystem?.getCurrentTurnEntity) {
        const current = this.turnManagementSystem.getCurrentTurnEntity();
        const currentCombat = current?.getComponent?.('CombatComponent');
        const currentIsPlayer = currentCombat?.isPlayerTeam ? currentCombat.isPlayerTeam() : (currentCombat?.team === Team.PLAYER || currentCombat?.team === 'player');
        if (currentIsPlayer) {
          actor = current;
        }
      }

      if (!actor) {
        this.hideFogOfWar();
        return;
      }

      this.renderFogOfWarForEntity(actor);
    },

    /**
     * Hide and destroy fog overlay.
     */
    hideFogOfWar: function () {
      const fogOverlay = this.stateManager.get('fogOverlay');
      if (fogOverlay) {
        this.uiContainer.removeChild(fogOverlay);
        fogOverlay.destroy();
        this.stateManager.set('fogOverlay', null);
      }
      this.stateManager.set('visibleHexes', null);
    },

    /**
     * Return default/derived vision radius for an actor.
     * @param {Entity} actor
     * @returns {number}
     */
    getVisionRangeForEntity: function (actor) {
      const stats = actor?.getComponent?.('StatsComponent');
      const perception = Number(stats?.perception ?? 0);
      const derived = this.config.defaultVisionRange + Math.max(-2, Math.min(2, Math.floor(perception / 4)));
      return Math.max(4, Math.min(12, derived));
    },

    /**
     * Render fog overlay by darkening non-visible hexes.
     * @param {Entity} actor
     */
    renderFogOfWarForEntity: function (actor) {
      this.hideFogOfWar();

      const visibleHexes = this.getVisibleHexSet(actor);
      this.stateManager.set('visibleHexes', visibleHexes);

      const fogOverlay = new PIXI.Graphics();
      fogOverlay.zIndex = 8500;
      fogOverlay.interactive = false;
      fogOverlay.eventMode = 'none';

      this.hexContainer.children.forEach((hex) => {
        const data = hex?.hexData;
        if (!data) {
          return;
        }

        const key = `${data.q}_${data.r}`;
        if (visibleHexes.has(key)) {
          return;
        }

        const pos = this.axialToPixel(data.q, data.r, this.config.hexSize);
        fogOverlay.beginFill(0x020617, 0.72);
        fogOverlay.lineStyle(0, 0x000000, 0);
        for (let i = 0; i < 6; i++) {
          const angle = (Math.PI / 3) * i;
          const x = pos.x + this.config.hexSize * Math.cos(angle);
          const y = pos.y + this.config.hexSize * Math.sin(angle);
          if (i === 0) {
            fogOverlay.moveTo(x, y);
          } else {
            fogOverlay.lineTo(x, y);
          }
        }
        fogOverlay.closePath();
        fogOverlay.endFill();
      });

      this.uiContainer.addChild(fogOverlay);
      this.stateManager.set('fogOverlay', fogOverlay);
    },

    /**
     * Compute visible hex set based on range + line of sight.
     * @param {Entity} actor
     * @returns {Set<string>}
     */
    getVisibleHexSet: function (actor) {
      const visible = new Set();
      const actorPos = actor?.getComponent?.('PositionComponent');
      if (!actorPos) {
        return visible;
      }

      const range = this.getVisionRangeForEntity(actor);
      this.hexContainer.children.forEach((hex) => {
        const data = hex?.hexData;
        if (!data) {
          return;
        }

        const distance = this.movementSystem?.hexDistance
          ? this.movementSystem.hexDistance(actorPos.q, actorPos.r, data.q, data.r)
          : Math.max(Math.abs(actorPos.q - data.q), Math.abs(actorPos.r - data.r), Math.abs((actorPos.q + actorPos.r) - (data.q + data.r)));
        if (distance > range) {
          return;
        }

        if (this.hasLineOfSight(actorPos.q, actorPos.r, data.q, data.r)) {
          visible.add(`${data.q}_${data.r}`);
        }
      });

      visible.add(`${actorPos.q}_${actorPos.r}`);
      return visible;
    },

    /**
     * Determine line of sight using axial interpolation and obstacle checks.
     * @param {number} fromQ
     * @param {number} fromR
     * @param {number} toQ
     * @param {number} toR
     * @returns {boolean}
     */
    hasLineOfSight: function (fromQ, fromR, toQ, toR) {
      if (fromQ === toQ && fromR === toR) {
        return true;
      }

      const line = this.getAxialLine(fromQ, fromR, toQ, toR);
      for (let i = 1; i < line.length - 1; i++) {
        const { q, r } = line[i];
        const obstacle = this.getObstacleMobilityAtHex(q, r);
        if (obstacle && !obstacle.passable) {
          return false;
        }
      }

      return true;
    },

    /**
     * Build axial line coordinates from origin to target.
     * @param {number} fromQ
     * @param {number} fromR
     * @param {number} toQ
     * @param {number} toR
     * @returns {Array<{q:number,r:number}>}
     */
    getAxialLine: function (fromQ, fromR, toQ, toR) {
      const toCube = (q, r) => ({ x: q, z: r, y: -q - r });
      const fromCube = toCube(fromQ, fromR);
      const targetCube = toCube(toQ, toR);
      const distance = this.movementSystem?.hexDistance
        ? this.movementSystem.hexDistance(fromQ, fromR, toQ, toR)
        : Math.max(Math.abs(fromQ - toQ), Math.abs(fromR - toR), Math.abs((fromQ + fromR) - (toQ + toR)));

      const points = [];
      for (let step = 0; step <= distance; step++) {
        const t = distance === 0 ? 0 : step / distance;
        const x = fromCube.x + (targetCube.x - fromCube.x) * t;
        const y = fromCube.y + (targetCube.y - fromCube.y) * t;
        const z = fromCube.z + (targetCube.z - fromCube.z) * t;

        let rx = Math.round(x);
        let ry = Math.round(y);
        let rz = Math.round(z);
        const dx = Math.abs(rx - x);
        const dy = Math.abs(ry - y);
        const dz = Math.abs(rz - z);

        if (dx > dy && dx > dz) {
          rx = -ry - rz;
        } else if (dy > dz) {
          ry = -rx - rz;
        } else {
          rz = -rx - ry;
        }

        points.push({ q: rx, r: rz });
      }

      return points;
    },

    /**
     * Return 6 neighboring axial coordinates for a hex.
     * @param {number} q
     * @param {number} r
     * @returns {Array<{q:number,r:number}>}
     */
    getAdjacentHexes: function (q, r) {
      return [
        { q: q + 1, r },
        { q: q + 1, r: r - 1 },
        { q, r: r - 1 },
        { q: q - 1, r },
        { q: q - 1, r: r + 1 },
        { q, r: r + 1 }
      ];
    },

    /**
     * Find payload-backed obstacle record at hex.
     * @param {number} q
     * @param {number} r
     * @returns {Object|null}
     */
    findObstaclePayloadAtHex: function (q, r) {
      const entities = Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [];
      return entities.find((entity) => {
        if (entity?.entity_type !== 'obstacle') {
          return false;
        }
        const placement = entity?.placement;
        return placement && placement.room_id === this.activeRoomId && Number(placement?.hex?.q) === q && Number(placement?.hex?.r) === r;
      }) || null;
    },

    /**
     * Find ECS obstacle entity at hex.
     * @param {number} q
     * @param {number} r
     * @returns {Entity|null}
     */
    findObstacleEntityAtHex: function (q, r) {
      if (!this.entityManager) {
        return null;
      }

      const entities = this.entityManager.getEntitiesWith('PositionComponent', 'IdentityComponent');
      for (const entity of entities) {
        const pos = entity.getComponent('PositionComponent');
        const identity = entity.getComponent('IdentityComponent');
        if (pos?.q === q && pos?.r === r && identity?.entityType === EntityType.OBSTACLE) {
          return entity;
        }
      }

      return null;
    },

    /**
     * Find room connection touching this hex in the active room.
     * @param {number} q
     * @param {number} r
     * @returns {Object|null}
     */
    findConnectionAtHex: function (q, r) {
      const connections = this.getVisualConnections();
      return connections.find((connection) => {
        const fromHex = this.getConnectionHex(connection, 'from');
        const toHex = this.getConnectionHex(connection, 'to');
        const fromMatch = this.getConnectionRoomId(connection, 'from') === this.activeRoomId &&
          Number(fromHex?.q) === q &&
          Number(fromHex?.r) === r;
        const toMatch = this.getConnectionRoomId(connection, 'to') === this.activeRoomId &&
          Number(toHex?.q) === q &&
          Number(toHex?.r) === r;
        return fromMatch || toMatch;
      }) || null;
    },

    /**
     * Collect obvious room interactables for the action rail.
     * @param {Entity|null} actor
     * @returns {Array<Object>}
     */
    collectInteractableEntriesForActionRail: function (actor = null) {
      const roomId = this.resolveActiveRoomId?.() || this.activeRoomId || null;
      if (!roomId) {
        return [];
      }

      const actorPos = actor?.getComponent?.('PositionComponent') || null;
      const objectDefinitions = this.getPresentationObjectDefinitions();
      const room = this.getActiveRoomData?.() || {};
      const interactables = [];
      const seenKeys = new Set();
      const typeOrder = {
        npc: 1,
        creature: 1,
        item: 2,
        obstacle: 3,
        passage: 4,
        interactable: 5,
      };

      const buildDistanceLabel = (q, r) => {
        if (!actorPos || !Number.isFinite(q) || !Number.isFinite(r)) {
          return '';
        }
        const distance = this.movementSystem?.hexDistance
          ? this.movementSystem.hexDistance(actorPos.q, actorPos.r, q, r)
          : Math.max(Math.abs(actorPos.q - q), Math.abs(actorPos.r - r), Math.abs((actorPos.q + actorPos.r) - (q + r)));
        if (!Number.isFinite(distance)) {
          return '';
        }
        return distance <= 1 ? 'Adjacent' : `${distance} hex away`;
      };

      const pushEntry = (entry) => {
        const key = entry.key || `${entry.typeLabel}:${entry.title}:${entry.q}:${entry.r}`;
        if (seenKeys.has(key)) {
          return;
        }
        seenKeys.add(key);
        interactables.push({
          ...entry,
          distanceLabel: entry.distanceLabel || buildDistanceLabel(entry.q, entry.r),
        });
      };

      const canonicalOccupants = this.hasVisualOccupants?.()
        ? this.getVisualOccupants().filter((occupant) => {
          if (String(occupant?.room_id || '') !== roomId) {
            return false;
          }
          if (!this.isVisualOccupantVisible?.(occupant)) {
            return false;
          }
          const type = String(occupant?.occupant_type || '').toLowerCase();
          return type !== 'player_character' && type !== 'player' && type !== 'pc';
        })
        : [];

      canonicalOccupants.forEach((occupant) => {
        if (!occupant) {
          return;
        }

        const q = Number(occupant?.placement?.q);
        const r = Number(occupant?.placement?.r);
        const contentId = String(occupant?.content_id || '');
        const title = String(
          occupant?.label
          || contentId
          || occupant?.occupant_id
        ).trim();

        if (!title) {
          return;
        }

        const description = String(occupant?.description || occupant?.presentation?.description || '').trim();
        const type = String(occupant?.occupant_type || '').toLowerCase();
        const objectId = contentId || String(occupant?.occupant_id || title);
        const options = [];

        if (type === 'npc') {
          options.push('Talk');
          if (this.questData) {
            options.push('Quest turn-in');
          }
          options.push('Inspect');
        } else {
          options.push('Inspect');
        }

        pushEntry({
          key: `${type}:${objectId}:${q}:${r}`,
          entityId: String(occupant?.occupant_id || ''),
          q,
          r,
          title,
          typeLabel: type || 'interactable',
          optionsLabel: options.join(', '),
          meta: description || `Hex (${q}, ${r})`,
          actionLabel: options[0] || 'Inspect',
          canUse: Boolean(actorPos) && Number.isFinite(q) && Number.isFinite(r) && buildDistanceLabel(q, r) === 'Adjacent',
          sortWeight: typeOrder[type] || 99,
        });
      });

      const roomHexes = Array.isArray(room?.hexes) ? room.hexes : [];
      roomHexes.forEach((hex) => {
        const q = Number(hex?.q);
        const r = Number(hex?.r);
        const objects = Array.isArray(hex?.objects) ? hex.objects : [];
        objects.forEach((object, index) => {
          const objectId = String(object?.object_id || '').trim();
          if (!objectId) {
            return;
          }

          const objectDefinition = objectDefinitions[objectId] || {};
          const category = String(object?.category || objectDefinition?.category || '').toLowerCase();
          const inferredType = (
            object?.collectible === true
            || objectDefinition?.collectible === true
            || ['item', 'loot', 'treasure', 'reward', 'consumable'].some((token) => category.includes(token))
          ) ? 'item' : 'obstacle';
          const title = String(object?.label || objectDefinition?.label || objectId).trim();
          if (!title) {
            return;
          }

          const description = String(object?.description || objectDefinition?.description || '').trim();
          const mobility = inferredType === 'obstacle'
            ? this.buildObstacleMobilityProfile(objectDefinition, object || {}, objectId)
            : null;
          const options = [];
          if (inferredType === 'item') {
            if (object?.collectible === true || objectDefinition?.collectible === true) {
              options.push('Collect');
            }
            options.push('Inspect');
          } else {
            const label = String(title).toLowerCase();
            if (/(door|gate|hatch|portal)/.test(label) && mobility?.passable === false) {
              options.push('Open');
            }
            if (mobility?.movable) {
              options.push('Move');
            }
            options.push('Inspect');
          }

          pushEntry({
            key: `object:${objectId}:${q}:${r}:${index}`,
            entityId: '',
            q,
            r,
            title,
            typeLabel: inferredType,
            optionsLabel: options.join(', '),
            meta: description || `Hex (${q}, ${r})`,
            actionLabel: options[0] || 'Inspect',
            canUse: Boolean(actorPos) && Number.isFinite(q) && Number.isFinite(r) && buildDistanceLabel(q, r) === 'Adjacent',
            sortWeight: typeOrder[inferredType] || 99,
          });
        });
      });

      const connections = this.getVisualConnections();
      connections.forEach((connection) => {
        const fromHex = this.getConnectionHex(connection, 'from');
        const toHex = this.getConnectionHex(connection, 'to');
        const isFrom = this.getConnectionRoomId(connection, 'from') === roomId;
        const isTo = this.getConnectionRoomId(connection, 'to') === roomId;
        if (!isFrom && !isTo) {
          return;
        }

        const hex = isFrom ? (fromHex || {}) : (toHex || {});
        const q = Number(hex?.q);
        const r = Number(hex?.r);
        if (!Number.isFinite(q) || !Number.isFinite(r)) {
          return;
        }

        const destinationRoom = String(isFrom ? (this.getConnectionRoomId(connection, 'to') || '') : (this.getConnectionRoomId(connection, 'from') || ''));
        const title = String(connection?.label || connection?.name || `Passage to ${destinationRoom || 'another room'}`);
        const options = connection?.is_passable === false ? ['Open'] : ['Travel'];

        pushEntry({
          key: `connection:${connection?.connection_id || title}:${q}:${r}`,
          entityId: '',
          q,
          r,
          title,
          typeLabel: 'passage',
          optionsLabel: options.join(', '),
          meta: `Hex (${q}, ${r})${destinationRoom ? ` • ${destinationRoom}` : ''}`,
          actionLabel: options[0],
          canUse: Boolean(actorPos) && buildDistanceLabel(q, r) === 'Adjacent' && connection?.is_passable === false,
          sortWeight: 10,
        });
      });

      const authoredInteractables = Array.isArray(room?.interactables) ? room.interactables : [];
      authoredInteractables.forEach((interactable, index) => {
        const title = typeof interactable === 'string'
          ? interactable
          : String(interactable?.name || interactable?.label || interactable?.id || '');
        if (!title) {
          return;
        }
        pushEntry({
          key: `authored:${title}:${index}`,
          entityId: '',
          q: Number(interactable?.position?.q),
          r: Number(interactable?.position?.r),
          title,
          typeLabel: 'interactable',
          optionsLabel: Array.isArray(interactable?.options) && interactable.options.length
            ? interactable.options.map((option) => String(option?.label || option)).join(', ')
            : 'Inspect',
          meta: String(interactable?.description || ''),
          actionLabel: 'Inspect',
          canUse: false,
          sortWeight: 20,
        });
      });

      return interactables.sort((a, b) => {
        const adjacentA = a.distanceLabel === 'Adjacent' ? 0 : 1;
        const adjacentB = b.distanceLabel === 'Adjacent' ? 0 : 1;
        if (adjacentA !== adjacentB) {
          return adjacentA - adjacentB;
        }
        if ((a.sortWeight || 99) !== (b.sortWeight || 99)) {
          return (a.sortWeight || 99) - (b.sortWeight || 99);
        }
        return String(a.title || '').localeCompare(String(b.title || ''));
      });
    },

    /**
     * Send a generic non-attack action to server combat API and hydrate state.
     * @param {Object} payload
     * @returns {Promise<boolean>}
     */
    performCombatAction: async function (payload = {}) {
      const encounterId = this.stateManager.get('encounterId');
      if (!encounterId) {
        console.info('Combat action skipped; no active encounter id.', payload);
        return null;
      }

      try {
        // Always use mapId from stateManager (captured from startCombat response).
        const mapId = this.stateManager.get('mapId');
        const normalizedPayload = { ...payload };
        const actorRef = this.resolveEncounterParticipantReference(payload.actorId);
        if (actorRef) {
          normalizedPayload.actorId = actorRef;
        }
        const serverState = await combatApi.performAction({
          encounterId,
          ...(mapId ? { mapId } : {}),
          ...normalizedPayload
        });

        if (!serverState) {
          console.error('Combat action returned no state; keeping current client view.');
          this.notifyServerUnavailable();
          return null;
        }

        if (serverState.encounter_id) {
          this.stateManager.set('encounterId', serverState.encounter_id);
        }
        this.cacheEncounterServerState(serverState);

        if (typeof this.turnManagementSystem.hydrateFromServer === 'function') {
          this.stateManager.set('serverCombatMode', true);
          this.turnManagementSystem.hydrateFromServer(serverState);
          this.syncSelectedToCurrentTurn();
        }

        if (serverState.world_delta) {
          this.applyWorldDelta(serverState.world_delta);
        }

        this.invalidateChatCaches({ sessionViews: ['system-log'] });
        this.prefetchSessionViews(['system-log']);

        return serverState;
      } catch (err) {
        console.error('Combat action via API failed; client will not fall back.', err);
        this.notifyServerUnavailable();
        return null;
      }
    },

    /**
     * Apply backend-authoritative world delta returned by combat action API.
     *
     * [THIN-CLIENT: server-authoritative] — reconciles server-originated world state
     * changes (open_passage, open_door, move_object) into the local dungeonData cache.
     * All mutations originate from the server; this method is presentation cache sync only.
     *
     * @param {Object|null} worldDelta
     */
    applyWorldDelta: function (worldDelta) {
      if (!worldDelta || typeof worldDelta !== 'object') {
        return;
      }

      const type = String(worldDelta.type || '');
      const roomId = String(worldDelta.room_id || this.activeRoomId || '');
      const targetHex = worldDelta.target_hex || {};
      const destinationHex = worldDelta.destination_hex || {};
      const visualConnections = Array.isArray(this.mapVisualState?.topology?.connections)
        ? this.mapVisualState.topology.connections
        : [];
      const visualRooms = this.getVisualRooms?.() || {};
      const visualRoom = roomId ? (visualRooms[roomId] || null) : null;
      const sourceHex = Array.isArray(visualRoom?.hexes)
        ? visualRoom.hexes.find((hex) => Number(hex?.q) === Number(targetHex.q) && Number(hex?.r) === Number(targetHex.r)) || null
        : null;
      const destinationRoomHex = Array.isArray(visualRoom?.hexes)
        ? visualRoom.hexes.find((hex) => Number(hex?.q) === Number(destinationHex.q) && Number(hex?.r) === Number(destinationHex.r)) || null
        : null;

      if (type === 'open_passage') {
        const connectionId = worldDelta.connection_id;
        const connections = Array.isArray(this.dungeonData?.connections) ? this.dungeonData.connections : [];
        connections.forEach((connection) => {
          if (connectionId && connection.connection_id !== connectionId) {
            return;
          }

          const fromMatch = connection?.from_room === roomId
            && Number(connection?.from_hex?.q) === Number(targetHex.q)
            && Number(connection?.from_hex?.r) === Number(targetHex.r);
          const toMatch = connection?.to_room === roomId
            && Number(connection?.to_hex?.q) === Number(targetHex.q)
            && Number(connection?.to_hex?.r) === Number(targetHex.r);

          if (!connectionId && !fromMatch && !toMatch) {
            return;
          }

          connection.is_passable = true;
          connection.is_discovered = true;
        });

        visualConnections.forEach((connection) => {
          if (connectionId && connection?.connection_id !== connectionId) {
            return;
          }
          const fromHex = this.getConnectionHex?.(connection, 'from') || {};
          const toHex = this.getConnectionHex?.(connection, 'to') || {};
          const fromMatch = this.getConnectionRoomId?.(connection, 'from') === roomId
            && Number(fromHex?.q) === Number(targetHex.q)
            && Number(fromHex?.r) === Number(targetHex.r);
          const toMatch = this.getConnectionRoomId?.(connection, 'to') === roomId
            && Number(toHex?.q) === Number(targetHex.q)
            && Number(toHex?.r) === Number(targetHex.r);
          if (!connectionId && !fromMatch && !toMatch) {
            return;
          }

          connection.is_passable = true;
          connection.is_discovered = true;
          connection.visibility_state = 'visible';
        });
      }

      if (type === 'open_door') {
        const entities = Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [];
        entities.forEach((entity) => {
          if (entity?.entity_type !== 'obstacle') {
            return;
          }

          const placement = entity?.placement;
          if (!placement || placement.room_id !== roomId) {
            return;
          }

          if (Number(placement?.hex?.q) !== Number(targetHex.q) || Number(placement?.hex?.r) !== Number(targetHex.r)) {
            return;
          }

          entity.state = entity.state || {};
          entity.state.metadata = entity.state.metadata || {};
          entity.state.metadata.passable = true;
        });

        if (sourceHex && Array.isArray(sourceHex.objects)) {
          sourceHex.objects.forEach((object) => {
            object.passable = true;
            object.blocks_movement = false;
          });
        }
      }

      if (type === 'move_object') {
        const entities = Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [];
        entities.forEach((entity) => {
          if (entity?.entity_type !== 'obstacle') {
            return;
          }

          const placement = entity?.placement;
          if (!placement || placement.room_id !== roomId) {
            return;
          }

          if (Number(placement?.hex?.q) !== Number(targetHex.q) || Number(placement?.hex?.r) !== Number(targetHex.r)) {
            return;
          }

          placement.hex.q = Number(destinationHex.q);
          placement.hex.r = Number(destinationHex.r);
        });

        // Move matching ECS obstacle sprite/entity as well.
        const ecsObstacle = this.findObstacleEntityAtHex(Number(targetHex.q), Number(targetHex.r));
        if (ecsObstacle) {
          const pos = ecsObstacle.getComponent('PositionComponent');
          if (pos) {
            pos.q = Number(destinationHex.q);
            pos.r = Number(destinationHex.r);
          }
        }

        if (sourceHex && destinationRoomHex && Array.isArray(sourceHex.objects) && Array.isArray(destinationRoomHex.objects)) {
          const movedObjects = sourceHex.objects.filter((object) =>
            object?.movable === true
            || object?.blocks_movement === true
            || String(object?.category || '').toLowerCase() === 'obstacle'
          );
          if (movedObjects.length) {
            sourceHex.objects = sourceHex.objects.filter((object) => !movedObjects.includes(object));
            destinationRoomHex.objects.push(...movedObjects);
          }
        }
      }

      this.paintActiveRoom();
      this.refreshFogOfWar();
    },

    /**
     * Perform interact action at an adjacent hex (doors, movable obstacles, blocked connections, quest items, NPCs).
     * @param {Entity} actor
     * @param {number} targetQ
     * @param {number} targetR
     * @param {Entity} [targetEntity] - Optional ECS entity at target hex.
     * @returns {boolean}
     */
    performInteractAtHex: function (actor, targetQ, targetR, targetEntity) {
      const actorPos = actor?.getComponent?.('PositionComponent');
      const actorActions = actor?.getComponent?.('ActionsComponent');
      if (!actorPos || !actorActions) {
        return false;
      }

      const combatActive = this.stateManager.get('combatActive');
      if (combatActive && this.turnManagementSystem && !this.turnManagementSystem.isEntityTurn(actor)) {
        return false;
      }

      const distance = this.movementSystem?.hexDistance
        ? this.movementSystem.hexDistance(actorPos.q, actorPos.r, targetQ, targetR)
        : Math.max(Math.abs(actorPos.q - targetQ), Math.abs(actorPos.r - targetR), Math.abs((actorPos.q + actorPos.r) - (targetQ + targetR)));
      if (distance > 1) {
        return false;
      }

      if (!targetEntity) {
        this.performCombatAction({
          actorId: actor.id,
          actionType: 'interact',
          interactionType: 'clear_spell_terrain',
          definitionId: 'spell-scatter-scree',
          actionCost: 1,
          targetId: `${targetQ}:${targetR}`,
          targetHex: { q: targetQ, r: targetR }
        }).then((serverState) => {
          if (serverState?.action_result?.interacted) {
            this.uiManager?.appendChatLine('System', 'Cleared the scatter scree from this hex.', 'system');
          }
        });
        return true;
      }

      // --- Quest item collection ---
      if (targetEntity) {
        const targetState = targetEntity.dcStatePayload || {};
        const metadata = targetState.metadata || {};
        const identity = targetEntity.getComponent?.('IdentityComponent');
        const entityType = identity?.entityType;

        // Collect quest items.
        if (metadata.collectible) {
          this.collectQuestItem(actor, targetEntity, metadata);
          return true;
        }

        // Interact with NPC for quest turn-in.
        if (entityType === EntityType.NPC || entityType === 'npc') {
          const npcRef = targetEntity.dcEntityRef;
          if (npcRef && this.questData) {
            const turnInResult = this.tryQuestTurnIn(actor, npcRef, targetEntity);
            if (turnInResult) {
              return true;
            }
          }
          // Even if no quest turn-in, still allow NPC interaction (talk prompt).
          const npcName = identity?.name || 'NPC';
          const npcEntityRef = npcRef || npcName.toLowerCase().replace(/\s+/g, '_');
          // Open a whisper channel to this NPC.
          if (this.uiManager && this.uiManager.openChannel) {
            this.uiManager.openChannel(npcEntityRef, npcName, 'whisper');
          } else {
            this.uiManager.appendChatLine(npcName, 'Greetings, adventurer! What can I do for you?', 'npc');
          }
          return true;
        }
      }

      const connection = this.findConnectionAtHex(targetQ, targetR);
      if (connection && connection.is_passable === false) {
        this.performCombatAction({
          actorId: actor.id,
          actionType: 'interact',
          interactionType: 'open_passage',
          actionCost: 1,
          targetId: connection.connection_id,
          targetHex: { q: targetQ, r: targetR }
        }).then((serverState) => {
          if (!serverState) {
            return;
          }

          this.applyWorldDelta(serverState.world_delta || null);
          this.uiManager?.appendChatLine('System', serverState.action_result?.summary || 'Interaction completed.', 'system');
          console.info('Interaction: opened room connection', { connectionId: connection.connection_id, q: targetQ, r: targetR });
        });
        return true;
      }

      const obstacleProfile = this.getObstacleMobilityAtHex(targetQ, targetR);
      if (!obstacleProfile) {
        return false;
      }

      if (obstacleProfile.movable) {
        const pushDeltaQ = targetQ - actorPos.q;
        const pushDeltaR = targetR - actorPos.r;
        const preferredDestination = { q: targetQ + pushDeltaQ, r: targetR + pushDeltaR };
        const candidates = [preferredDestination, ...this.getAdjacentHexes(targetQ, targetR)];

        const destination = candidates.find((candidate) => {
          if (!this.isHexInActiveRoom(candidate.q, candidate.r)) {
            return false;
          }
          if (this.getObstacleMobilityAtHex(candidate.q, candidate.r)) {
            return false;
          }

          const occupied = this.entityManager?.getEntitiesWith('PositionComponent', 'IdentityComponent').some((entity) => {
            const pos = entity.getComponent('PositionComponent');
            return pos?.q === candidate.q && pos?.r === candidate.r;
          });

          return !occupied;
        });

        if (!destination) {
          return false;
        }

        this.performCombatAction({
          actorId: actor.id,
          actionType: 'interact',
          interactionType: 'move_object',
          actionCost: 1,
          targetId: this.getObjectIdAtHex(targetQ, targetR) || null,
          targetHex: { q: targetQ, r: targetR },
          destinationHex: destination
        }).then((serverState) => {
          if (!serverState) {
            return;
          }

          this.applyWorldDelta(serverState.world_delta || null);
          this.uiManager?.appendChatLine('System', serverState.action_result?.summary || 'Interaction completed.', 'system');

          console.info('Interaction: moved obstacle', {
            from: { q: targetQ, r: targetR },
            to: destination
          });
        });
        return true;
      }

      if (!obstacleProfile.passable) {
        const label = (this.getObjectLabelAtHex(targetQ, targetR) || '').toLowerCase();
        const isDoorLike = /(door|gate|hatch|portal)/.test(label);

        if (isDoorLike) {
          this.performCombatAction({
            actorId: actor.id,
            actionType: 'interact',
            interactionType: 'open_door',
            actionCost: 1,
            targetId: this.getObjectIdAtHex(targetQ, targetR) || null,
            targetHex: { q: targetQ, r: targetR },
            label
          }).then((serverState) => {
            if (!serverState) {
              return;
            }

            this.applyWorldDelta(serverState.world_delta || null);
            this.uiManager?.appendChatLine('System', serverState.action_result?.summary || 'Interaction completed.', 'system');

            console.info('Interaction: opened door-like obstacle', { q: targetQ, r: targetR, label });
          });
          return true;
        }
      }

      return false;
    },
    
    /**
     * Start combat encounter.
     */
    serializeCombatantsForApi: function () {
      if (!this.entityManager) {
        return [];
      }

      const activeRoomId = this.resolveActiveRoomId();
      const entities = this.entityManager.getEntitiesWith('IdentityComponent', 'CombatComponent', 'StatsComponent', 'PositionComponent');
      return entities.map((entity) => {
        const identity = entity.getComponent('IdentityComponent');
        const combat = entity.getComponent('CombatComponent');
        const stats = entity.getComponent('StatsComponent');
        const position = entity.getComponent('PositionComponent');
        const entityRoomId = entity?.state?.placement?.room_id || entity?.dcStatePayload?.placement?.room_id || null;
        const normalizedTeam = this.normalizeEncounterParticipantTeam(combat?.team || entity?.dcStatePayload?.metadata?.team || '');

        if (!identity?.isCreature?.() || !stats?.isAlive?.()) {
          return null;
        }
        if (activeRoomId && entityRoomId && entityRoomId !== activeRoomId) {
          return null;
        }
        if (normalizedTeam === '') {
          return null;
        }

        return {
          entityId: entity.id,
          entityRef: entity.dcEntityRef || entity.instanceId || null,
          characterId: entity.dcCharacterId || null,
          name: identity?.name || `Entity ${entity.id}`,
          team: normalizedTeam,
          initiative: combat?.getInitiative ? combat.getInitiative() : null,
          initiative_bonus: combat?.initiativeBonus,
          perception: stats?.perception,
          ac: stats?.ac,
          hp: stats?.currentHp,
          max_hp: stats?.maxHp,
          position: position ? { q: position.q, r: position.r } : null,
        };
      }).filter(Boolean);
    },

    /**
     * Resolve campaign id from launch context.
     * @returns {number|null}
     */
    resolveCampaignId: function () {
      const launchCampaignId = Number(this.launchContext?.campaign_id || 0);
      if (Number.isFinite(launchCampaignId) && launchCampaignId > 0) {
        return launchCampaignId;
      }

      const cachedCampaignId = Number(this.stateManager?.get?.('campaignId') || 0);
      if (Number.isFinite(cachedCampaignId) && cachedCampaignId > 0) {
        return cachedCampaignId;
      }

      const settingsCampaignId = Number(window.drupalSettings?.dungeoncrawlerContent?.hexmapLaunchContext?.campaign_id || 0);
      if (Number.isFinite(settingsCampaignId) && settingsCampaignId > 0) {
        return settingsCampaignId;
      }

      const queryCampaignId = Number(new URLSearchParams(window.location.search).get('campaign_id') || 0);
      return Number.isFinite(queryCampaignId) && queryCampaignId > 0 ? queryCampaignId : null;
    },

    /**
     * Resolve active room id for combat API payloads.
     * @returns {string|null}
     */
    resolveActiveRoomId: function () {
      const visualRoomId = this.mapVisualState?.map_meta?.active_room_id
        || Object.keys(this.mapVisualState?.topology?.rooms || {})[0]
        || null;
      return visualRoomId || this.activeRoomId || this.stateManager.get('activeRoomId') || this.launchContext?.room_id || null;
    },

    getVisualRooms: function () {
      const rooms = this.mapVisualState?.topology?.rooms;
      return rooms && typeof rooms === 'object' ? rooms : {};
    },

    getPresentationObjectDefinitions: function () {
      const visualDefinitions = this.mapVisualState?.presentation?.object_definitions;
      return visualDefinitions && typeof visualDefinitions === 'object' ? visualDefinitions : {};
    },

    hasVisualOccupants: function () {
      return Array.isArray(this.mapVisualState?.occupants?.party)
        || Array.isArray(this.mapVisualState?.occupants?.entities);
    },

    getVisualOccupants: function () {
      if (!this.hasVisualOccupants()) {
        return [];
      }

      return [
        ...(Array.isArray(this.mapVisualState?.occupants?.party) ? this.mapVisualState.occupants.party : []),
        ...(Array.isArray(this.mapVisualState?.occupants?.entities) ? this.mapVisualState.occupants.entities : []),
      ];
    },

    isVisualOccupantVisible: function (occupant) {
      if (!occupant) {
        return false;
      }

      const hidden = occupant?.hidden === true || occupant?.state?.hidden === true;
      const detected = occupant?.detected === true || occupant?.state?.detected === true;
      const activeRoomId = String(this.resolveActiveRoomId?.() || '').trim();
      const inActiveRoom = String(occupant?.room_id || '').trim() !== ''
        && String(occupant?.room_id || '').trim() === activeRoomId;

      if (occupant.visible === true) {
        return true;
      }

      if (occupant.visible === false) {
        return false;
      }

      if (hidden && !detected) {
        return false;
      }

      return true;
    },

    getInspectorEntities: function () {
      if (!this.hasVisualOccupants()) {
        return [];
      }

      return this.getVisualOccupants().map((occupant) => ({
        roomId: String(occupant?.room_id || ''),
        q: Number(occupant?.placement?.q),
        r: Number(occupant?.placement?.r),
        entityType: String(occupant?.occupant_type || 'unknown'),
        contentId: String(occupant?.content_id || ''),
        instanceId: String(occupant?.occupant_id || ''),
        displayName: String(occupant?.label || occupant?.content_id || occupant?.occupant_id || 'occupant'),
        team: String(occupant?.presentation?.badge || ''),
        settingState: 'n/a',
      }));
    },

    getVisualConnections: function () {
      return Array.isArray(this.mapVisualState?.topology?.connections)
        ? this.mapVisualState.topology.connections
        : [];
    },

    parseVisualHexId: function (hexId) {
      const normalized = String(hexId || '').trim();
      if (!normalized) {
        return null;
      }

      const segments = normalized.split(':');
      if (segments.length < 3) {
        return null;
      }

      const r = Number(segments.pop());
      const q = Number(segments.pop());
      const roomId = segments.join(':');
      if (!roomId || !Number.isFinite(q) || !Number.isFinite(r)) {
        return null;
      }

      return {
        room_id: roomId,
        q,
        r,
      };
    },

    getConnectionRoomId: function (connection, side) {
      const key = side === 'to' ? 'to' : 'from';
      return String(connection?.[`${key}_room_id`] || connection?.[`${key}_room`] || '').trim() || null;
    },

    getConnectionHex: function (connection, side) {
      const key = side === 'to' ? 'to' : 'from';
      const endpoint = connection?.[key];
      if (endpoint?.q != null && endpoint?.r != null && Number.isFinite(Number(endpoint.q)) && Number.isFinite(Number(endpoint.r))) {
        return endpoint;
      }
      return this.parseVisualHexId(connection?.[`${key}_hex_id`]) || connection?.[`${key}_hex`] || null;
    },

    updateLaunchLocationContext: function (roomId, q = null, r = null) {
      const nextRoomId = roomId || this.resolveActiveRoomId();
      if (!nextRoomId) {
        return;
      }

      this.launchContext = {
        ...(this.launchContext || {}),
        room_id: nextRoomId,
      };

      if (q != null && Number.isFinite(Number(q))) {
        this.launchContext.start_q = Number(q);
      }
      if (r != null && Number.isFinite(Number(r))) {
        this.launchContext.start_r = Number(r);
      }

      if (typeof window === 'undefined' || !window.location || !window.history?.replaceState) {
        return;
      }

      const params = new URLSearchParams(window.location.search);
      const campaignId = this.resolveCampaignId();
      const characterId = Number(this.launchContext?.character_id || 0);
      if (campaignId) {
        params.set('campaign_id', String(campaignId));
      }
      if (characterId > 0) {
        params.set('character_id', String(characterId));
      }
      params.set('room_id', String(nextRoomId));
      params.delete('start_q');
      params.delete('start_r');

      window.history.replaceState({}, '', `${window.location.pathname}?${params.toString()}`);
    },

    persistLaunchLocationContext: function (roomId, q = null, r = null, entityRef = null) {
      const campaignId = this.resolveCampaignId();
      const nextRoomId = roomId || this.resolveActiveRoomId();
      const resolvedEntityRef = entityRef
        || this.launchCharacter?.instanceId
        || this.launchCharacter?.instance_id
        || null;

      if (!campaignId || !nextRoomId || !resolvedEntityRef
        || q == null || r == null || !Number.isInteger(Number(q)) || !Number.isInteger(Number(r))) {
        return;
      }
      const hex = this.canvas?.app?.findHexByCoords(Number(q), Number(r))?.roomHexData;
      const targetH3 = String(hex?.hex_id || '').trim().toLowerCase();
      if (!targetH3) {
        return;
      }
      const actor = (Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [])
        .find((candidate) => String(
          candidate?.instance_id || candidate?.entity_instance_id || candidate?.id || ''
        ).trim() === resolvedEntityRef);
      const startH3 = String(
        actor?.placement?.h3_index_res14
        || actor?.placement?.hex?.h3_index_res14
        || actor?.state?.placement?.h3_index_res14
        || actor?.state?.placement?.hex?.h3_index_res14
        || ''
      ).trim().toLowerCase();
      const dungeonId = String(
        this.mapVisualState?.map_meta?.h3_scope?.dungeon_id
        || this.dungeonData?.map_id
        || this.launchContext?.map_id
        || ''
      ).trim();
      if (!startH3 || !dungeonId) {
        return Promise.resolve(false);
      }

      return fetch(`/api/campaign/${campaignId}/entity/${encodeURIComponent(resolvedEntityRef)}/move`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify({
          moveId: globalThis.crypto?.randomUUID?.()
            || `move-${Date.now()}-${Math.random().toString(16).slice(2)}`,
          actorId: resolvedEntityRef,
          startH3,
          targetH3,
          dungeonId,
        }),
      })
        .then(async (response) => {
          const payload = await response.json().catch(() => null);
          if (!response.ok || !payload?.success) {
            throw new Error(payload?.error || `Entity move persist failed (${response.status}).`);
          }
          if (String(payload?.data?.actorId || '') !== resolvedEntityRef
            || String(payload?.data?.startH3 || '').toLowerCase() !== startH3
            || String(payload?.data?.requestedTargetH3 || '').toLowerCase() !== targetH3) {
            throw new Error('Entity move persist returned a different movement result.');
          }
          return true;
        })
        .catch((err) => {
          console.warn('[Location] Entity move persist failed:', err);
          return false;
        });
    },

    /**
     * Determine whether server combat APIs should be used for this user/session.
     * @returns {boolean}
     */
    canUseServerCombatApi: function () {
      const uid = Number(this.currentUserId || 0);
      return Number.isFinite(uid) && uid > 0;
    },

    getPlayerAutomationTurnReadiness: function () {
      const automation = this.playerAutomation || {};
      if (!automation.active || automation.inflight || !automation.profile?.character_id) {
        return {
          ready: false,
          reason: !automation.active
            ? 'automation-inactive'
            : (automation.inflight ? 'automation-inflight' : 'missing-character'),
          phase: String(this.gameCoordinator?.phaseManager?.currentPhase || '').trim().toLowerCase() || null,
          controlledEntityId: null,
          currentTurnEntityId: null,
        };
      }

      const currentPhase = String(
        this.gameCoordinator?.phaseManager?.currentPhase
        || automation?.lastResult?.response?.game_state?.phase
        || automation?.lastResult?.snapshot?.phase
        || ''
      ).trim().toLowerCase();
      const controlledEntity = this.resolvePlayerAutomationEntity?.(automation.profile) || null;
      const controlledEntityId = String(controlledEntity?.id || '').trim() || null;
      const controlledEntityRef = String(
        controlledEntity?.dcEntityRef
        || controlledEntity?.dcEntityInstanceId
        || automation.profile?.actor_id
        || ''
      ).trim() || null;
      const controlledCharacterId = String(
        controlledEntity?.dcCharacterId
        || controlledEntity?.dcStatePayload?.metadata?.character_id
        || automation.profile?.character_id
        || ''
      ).trim() || null;
      const controlledEntityName = String(
        controlledEntity?.getComponent?.('IdentityComponent')?.name
        || automation.profile?.character_name
        || ''
      ).trim() || null;
      const controlledIds = new Set(
        [controlledEntityId, controlledEntityRef, controlledCharacterId]
          .map((value) => String(value || '').trim())
          .filter(Boolean)
      );

      if (currentPhase !== 'encounter') {
        return {
          ready: true,
          reason: currentPhase || 'non-encounter-phase',
          phase: currentPhase || null,
          controlledEntityId,
          controlledEntityRef,
          controlledEntityName,
          phaseManagerTurnEntityId: null,
          currentTurnEntityRef: null,
          currentTurnEntityName: null,
          currentTurnEntityId: null,
        };
      }

      const phaseManagerTurnEntityId = String(this.gameCoordinator?.phaseManager?.getCurrentTurnEntity?.() || '').trim() || null;
      const currentTurnEntity = this.turnManagementSystem?.getCurrentTurnEntity?.() || null;
      const currentTurnEntityId = String(currentTurnEntity?.id || '').trim() || null;
      const currentTurnEntityRef = String(currentTurnEntity?.dcEntityRef || currentTurnEntity?.dcEntityInstanceId || '').trim() || null;
      const currentTurnEntityCharacterId = String(
        currentTurnEntity?.dcCharacterId
        || currentTurnEntity?.dcStatePayload?.metadata?.character_id
        || ''
      ).trim() || null;
      const currentTurnEntityName = String(currentTurnEntity?.getComponent?.('IdentityComponent')?.name || '').trim() || null;
      const phaseManagerMatches = phaseManagerTurnEntityId && controlledIds.has(phaseManagerTurnEntityId);
      const turnManagementMatches = [currentTurnEntityId, currentTurnEntityRef, currentTurnEntityCharacterId]
        .map((value) => String(value || '').trim())
        .filter(Boolean)
        .some((value) => controlledIds.has(value));

      if (!controlledEntity || !currentTurnEntity) {
        return {
          ready: Boolean(controlledEntity && phaseManagerMatches),
          reason: !controlledEntity
            ? 'missing-controlled-entity'
            : (phaseManagerMatches ? 'player-turn-ready-phase-manager' : 'missing-current-turn-entity'),
          phase: currentPhase,
          controlledEntityId,
          controlledEntityRef,
          controlledEntityName,
          phaseManagerTurnEntityId,
          currentTurnEntityId,
          currentTurnEntityRef,
          currentTurnEntityName,
        };
      }

      return {
        ready: Boolean(phaseManagerMatches || turnManagementMatches),
        reason: phaseManagerMatches
          ? 'player-turn-ready-phase-manager'
          : (turnManagementMatches ? 'player-turn-ready-turn-manager' : 'waiting-for-other-turn'),
        phase: currentPhase,
        controlledEntityId,
        controlledEntityRef,
        controlledEntityName,
        phaseManagerTurnEntityId,
        currentTurnEntityId,
        currentTurnEntityRef,
        currentTurnEntityCharacterId,
        currentTurnEntityTeam: String(currentTurnEntity?.getComponent?.('CombatComponent')?.team || '').trim() || null,
        currentTurnEntityType: String(
          currentTurnEntity?.getComponent?.('IdentityComponent')?.entityType
          || currentTurnEntity?.getComponent?.('IdentityComponent')?.type
          || currentTurnEntity?.dcStatePayload?.entity_type
          || ''
        ).trim() || null,
        currentTurnEntityName,
      };
    },

    isPlayerAutomationTurnReady: function () {
      return this.getPlayerAutomationTurnReadiness().ready;
    },

    getPlayerAutomationState: function () {
      const automation = this.playerAutomation || {};
      const stepCount = Number(automation?.stepCount || 0);
      const lastDecisionReason = String(automation?.lastResult?.decision?.reason || '').trim();
      let statusLabel = 'Draft and send the next in-character room chat line.';

      if (automation?.active) {
        const currentPhase = String(this.gameCoordinator?.phaseManager?.currentPhase || '').trim().toLowerCase();
        statusLabel = buildActionRailEntrySummary([
          automation?.inflight ? 'Drafting next move…' : 'Suggestion active',
          currentPhase === 'encounter' ? 'Turn-based' : 'One-shot',
          stepCount > 0 ? `${stepCount} step${stepCount === 1 ? '' : 's'}` : '',
          !automation?.inflight && lastDecisionReason ? lastDecisionReason : '',
        ]) || 'Automation active';
      } else if (automation?.lastError) {
        statusLabel = String(automation.lastError);
      } else if (automation?.stopReason === 'complete') {
        statusLabel = 'Automation stopped. Last autonomous step completed.';
      }

      return {
        active: Boolean(automation?.active),
        inflight: Boolean(automation?.inflight),
        lastError: automation?.lastError || null,
        stopReason: automation?.stopReason || null,
        stepCount,
        consecutiveWaits: 0,
        consecutiveFailures: 0,
        statusLabel,
      };
    },

    notifyAutomationManualLock: function () {
      const automation = this.playerAutomation || {};
      const now = Date.now();
      const lastNoticeAt = Number(automation?.lastManualInputNoticeAt || 0);
      if (now - lastNoticeAt < 3000) {
        return;
      }

      if (this.playerAutomation) {
        this.playerAutomation.lastManualInputNoticeAt = now;
      }
      this.uiManager?.appendChatLine('System', 'Automation is controlling your character. Stop automation to act manually.', 'system');
    },

    resolvePlayerAutomationEntity: function (profile = null) {
      const actorId = String(profile?.actor_id || '').trim();
      const characterId = Number(
        profile?.character_id
        || this.launchCharacter?.characterId
        || this.launchCharacter?.id
        || this.launchContext?.character_id
        || 0
      ) || 0;
      const entities = this.entityManager?.getEntitiesWith?.('CombatComponent', 'PositionComponent') || [];

      if (actorId) {
        const actorMatch = entities.find((entity) =>
          String(entity?.dcEntityRef || entity?.dcEntityInstanceId || entity?.id || '') === actorId
        );
        if (actorMatch) {
          return actorMatch;
        }
      }

      if (characterId > 0) {
        const characterMatch = entities.find((entity) =>
          Number(entity?.dcCharacterId || entity?.dcStatePayload?.metadata?.character_id || 0) === characterId
        );
        if (characterMatch) {
          return characterMatch;
        }
      }

      return this.findLaunchPlayerEntity?.() || null;
    },

    buildPlayerAutomationProfile: function () {
      const runtimeContext = this.resolveLaunchCharacterRuntimeContext?.() || {};
      const state = this.launchCharacter || this.characterData || {};
      const basicInfo = state?.basicInfo || {};
      const characterId = Number(
        runtimeContext?.characterId
        || state?.characterId
        || state?.character_id
        || state?.sheet_character_id
        || state?.id
        || this.resolveLaunchCharacterStateId?.()
        || this.launchContext?.character_id
        || 0
      ) || 0;
      const characterName = basicInfo?.name || state?.name || 'Autonomous adventurer';
      const selectedEntity = this.stateManager?.get?.('selectedEntity') || null;
      const selectedCharacterId = Number(
        selectedEntity?.dcCharacterId
        || selectedEntity?.dcStatePayload?.metadata?.character_id
        || 0
      ) || 0;
      const launchPlayerEntity = this.findLaunchPlayerEntity?.() || null;
      const controlledEntity = (characterId > 0
        ? this.resolvePlayerAutomationEntity?.({ character_id: characterId })
        : null)
        || (selectedCharacterId > 0 && selectedCharacterId === characterId ? selectedEntity : null)
        || launchPlayerEntity
        || selectedEntity
        || null;
      const actorId = String(
        controlledEntity?.dcEntityRef
        || controlledEntity?.dcEntityInstanceId
        || runtimeContext?.instanceId
        || this.launchContext?.instance_id
        || ''
      ).trim();

      return {
        actor_id: actorId,
        character_id: characterId,
        character_name: characterName,
      };
    },

    requestPlayerAutomationStep: async function (campaignId, profile, runState = {}) {
      const roomId = this.resolveActiveRoomId?.() || '';
      const currentPhase = String(this.gameCoordinator?.phaseManager?.currentPhase || '').trim().toLowerCase();
      const combatActive = Boolean(this.stateManager?.get?.('combatActive'));
      if (currentPhase === 'encounter' || combatActive) {
        return this.requestPlayerAutomationEncounterStep(campaignId, profile, runState);
      }

      return this.requestPlayerAutomationRoomSuggestion(campaignId, roomId, profile, runState);
    },

    requestPlayerAutomationRoomSuggestion: async function (campaignId, roomId, profile, runState = {}) {
      if (!campaignId || !roomId) {
        throw new Error('Automation requires an active campaign room.');
      }
      if (!profile?.character_id) {
        throw new Error('Automation requires a loaded player character.');
      }

      const suggestionResponse = await fetch(`/api/campaign/${campaignId}/room/${roomId}/chat/player-suggestion`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({
          character_id: profile.character_id,
          channel: 'room',
        }),
      });

      if (!suggestionResponse.ok) {
        const failure = await suggestionResponse.json().catch(() => ({}));
        throw new Error(failure.error || `HTTP ${suggestionResponse.status}`);
      }

      const suggestionPayload = await suggestionResponse.json();
      if (!suggestionPayload?.success || !suggestionPayload?.data?.message) {
        throw new Error(suggestionPayload?.error || 'Automation suggestion returned an invalid response.');
      }

      const suggestionMessage = String(suggestionPayload.data.message || '').trim();
      if (!suggestionMessage) {
        throw new Error('Automation suggestion returned an empty message.');
      }

      const chatTarget = this.uiManager?.buildChatRenderTarget?.({
        view: 'room',
        channelKey: 'room',
        context: {
          campaignId,
          roomId,
          characterId: profile.character_id,
        },
      }) || {
        view: 'room',
        channelKey: 'room',
        context: {
          campaignId,
          roomId,
          characterId: profile.character_id,
        },
      };

      if (!this.uiManager || typeof this.uiManager.postChatMessage !== 'function') {
        throw new Error('Automation chat UI is unavailable.');
      }

      const chatResponse = await this.uiManager.postChatMessage(
        campaignId,
        roomId,
        profile.character_name || 'You',
        suggestionMessage,
        profile.character_id,
        {
          channelKey: 'room',
          context: chatTarget.context,
          target: chatTarget,
        }
      );

      const nextRunState = {
        ...runState,
        step_count: Number(runState?.step_count || 0) + 1,
      };
      const responseData = chatResponse?.data && typeof chatResponse.data === 'object'
        ? chatResponse.data
        : {};

      return {
        success: true,
        profile,
        decision: {
          type: 'talk',
          reason: 'Suggested and sent the next room-chat line.',
        },
        response: {
          result: {
            talked: true,
            message: suggestionMessage,
            gm_response: responseData.gm_response || null,
            npc_interjections: Array.isArray(responseData.npc_interjections) ? responseData.npc_interjections : [],
            quest_updates: Array.isArray(responseData.quest_updates) ? responseData.quest_updates : [],
          },
          events: Array.isArray(responseData.events) ? responseData.events : [],
          game_state: responseData.game_state
            || responseData.runtime_snapshot?.game_state
            || responseData.combat_transition?.game_state
            || null,
        },
        run_state: nextRunState,
        ui_already_rendered: true,
      };
    },

    requestPlayerAutomationEncounterStep: async function (campaignId, profile, runState = {}) {
      const actor = this.resolvePlayerAutomationEntity?.(profile) || null;
      const actions = actor?.getComponent?.('ActionsComponent') || null;
      const hostileTargets = actor ? this.getEncounterHostileTargets(actor) : [];
      const primaryTarget = hostileTargets[0]?.target || null;
      const nextRunState = {
        ...runState,
        step_count: Number(runState?.step_count || 0) + 1,
        guardrails: {
          max_consecutive_waits: Number(runState?.guardrails?.max_consecutive_waits || 3),
          max_consecutive_failures: Number(runState?.guardrails?.max_consecutive_failures || 2),
          consecutive_waits: 0,
          consecutive_failures: 0,
        },
      };

      if (!actor) {
        nextRunState.guardrails.consecutive_failures = Number(runState?.guardrails?.consecutive_failures || 0) + 1;
        return {
          success: false,
          profile,
          decision: { type: 'wait', reason: 'No controlled encounter actor is available.' },
          response: null,
          run_state: nextRunState,
          error: 'Automation requires a controlled actor in the active encounter.',
        };
      }

      if ((actions?.actionsRemaining || 0) > 0 && primaryTarget) {
        console.info('[Automation] Using encounter combat action path', {
          campaignId,
          actorId: actor.id,
          targetId: primaryTarget.id,
          targetName: primaryTarget?.getComponent?.('IdentityComponent')?.name || null,
          distance: hostileTargets[0]?.distance ?? null,
        });
        const attackAccepted = await this.performAttack(actor, primaryTarget);
        if (!attackAccepted) {
          nextRunState.guardrails.consecutive_failures = Number(runState?.guardrails?.consecutive_failures || 0) + 1;
        }
        return {
          success: Boolean(attackAccepted),
          profile,
          decision: {
            type: 'intent',
            reason: primaryTarget
              ? `Use the combat attack flow against ${primaryTarget?.getComponent?.('IdentityComponent')?.name || 'the nearest hostile'}.`
              : 'Use the combat attack flow against the nearest hostile.',
          },
          response: {
            success: Boolean(attackAccepted),
            result: {
              attacked: Boolean(attackAccepted),
            },
          },
          run_state: nextRunState,
          error: attackAccepted ? null : 'Encounter attack action was not accepted.',
        };
      }

      console.info('[Automation] Using encounter end-turn path', {
        campaignId,
        actorId: actor.id,
        actionsRemaining: actions?.actionsRemaining ?? null,
        hostileCount: hostileTargets.length,
      });
      await this.endTurn();
      return {
        success: true,
        profile,
        decision: {
          type: 'intent',
          reason: hostileTargets.length > 0
            ? 'No direct combat attack is available from the current position; end the turn safely.'
            : 'No hostile targets remain in reach; end the turn safely.',
        },
        response: {
          success: true,
          result: {
            ended_turn: true,
          },
        },
        run_state: nextRunState,
        error: null,
      };
    },

    maybeAdvancePlayerAutomationEncounterTurn: function (readiness = null, trigger = 'waiting-for-other-turn') {
      const automation = this.playerAutomation || {};
      if (!automation.active || automation.inflight || automation.turnAdvancePending) {
        return false;
      }

      const currentReadiness = readiness || this.getPlayerAutomationTurnReadiness();
      if (currentReadiness?.ready || currentReadiness?.phase !== 'encounter' || currentReadiness?.reason !== 'waiting-for-other-turn') {
        return false;
      }

      const currentTurnEntity = this.turnManagementSystem?.getCurrentTurnEntity?.() || null;
      const currentCombat = currentTurnEntity?.getComponent?.('CombatComponent') || null;
      const currentIdentity = currentTurnEntity?.getComponent?.('IdentityComponent') || null;
      const controlledEntity = this.resolvePlayerAutomationEntity?.(automation.profile) || null;
      const controlledCombat = controlledEntity?.getComponent?.('CombatComponent') || null;
      const currentTurnType = String(currentIdentity?.entityType || currentIdentity?.type || '').trim().toLowerCase();
      const currentTurnRef = String(currentTurnEntity?.dcEntityRef || currentTurnEntity?.dcEntityInstanceId || '').trim();
      const currentTurnCharacterId = Number(
        currentTurnEntity?.dcCharacterId
        || currentTurnEntity?.dcStatePayload?.metadata?.character_id
        || 0
      ) || 0;
      const controlledCharacterId = Number(
        controlledEntity?.dcCharacterId
        || controlledEntity?.dcStatePayload?.metadata?.character_id
        || automation.profile?.character_id
        || 0
      ) || 0;
      const isControlledEntityTurn = Boolean(
        controlledEntity
        && (
          currentTurnEntity?.id === controlledEntity.id
          || (currentTurnRef !== '' && currentTurnRef === String(controlledEntity?.dcEntityRef || controlledEntity?.dcEntityInstanceId || '').trim())
          || (currentTurnCharacterId > 0 && currentTurnCharacterId === controlledCharacterId)
        )
      );
      const currentTurnParticipant = this.getEncounterParticipant?.(currentTurnEntity) || null;
      const controlledParticipant = this.getEncounterParticipant?.(controlledEntity || automation.profile?.actor_id || automation.profile?.character_id) || null;
      const currentTurnTeam = this.normalizeEncounterParticipantTeam?.(
        currentTurnParticipant?.team
        || currentCombat?.team
        || ''
      ) || '';
      const controlledTeam = this.normalizeEncounterParticipantTeam?.(
        controlledParticipant?.team
        || controlledCombat?.team
        || ''
      ) || '';
      const isFriendlyTurnForAutomation = Boolean(
        !isControlledEntityTurn
        && currentTurnTeam !== ''
        && controlledTeam !== ''
        && currentTurnTeam !== 'neutral'
        && controlledTeam !== 'neutral'
        && !this.isEncounterParticipantHostileTo(controlledTeam, currentTurnTeam)
        && !this.isEncounterParticipantHostileTo(currentTurnTeam, controlledTeam)
      );
      const isAlliedTurn = !isControlledEntityTurn && (
        isFriendlyTurnForAutomation
        || (currentTurnType === 'npc'
          && (currentCombat?.isPlayerTeam?.() || currentTurnTeam === String(Team.PLAYER).toLowerCase() || currentTurnTeam === String(Team.ALLY).toLowerCase() || currentTurnTeam === 'player' || currentTurnTeam === 'ally'))
      );

      if (!currentTurnEntity || !isAlliedTurn) {
        if (currentTurnEntity) {
          console.info('[Automation] Encounter turn not auto-advanced', {
            trigger,
            currentTurnEntityId: String(currentTurnEntity?.id || '').trim() || null,
            currentTurnEntityRef: currentTurnRef || null,
            currentTurnCharacterId: currentTurnCharacterId || null,
            currentTurnEntityName: String(currentIdentity?.name || '').trim() || null,
            currentTurnEntityType: currentTurnType || null,
            currentTurnTeam: currentTurnTeam || null,
            controlledEntityId: String(controlledEntity?.id || '').trim() || null,
            controlledEntityRef: String(controlledEntity?.dcEntityRef || controlledEntity?.dcEntityInstanceId || '').trim() || null,
            controlledCharacterId: controlledCharacterId || null,
            controlledTeam: controlledTeam || null,
            currentTurnParticipantTeam: String(currentTurnParticipant?.team || '').trim() || null,
            controlledParticipantTeam: String(controlledParticipant?.team || '').trim() || null,
            isControlledEntityTurn,
            isFriendlyTurnForAutomation,
          });
        }
        if (currentReadiness?.phase === 'encounter' && currentReadiness?.reason === 'waiting-for-other-turn') {
          this.maybeSyncPlayerAutomationEncounterState?.(trigger, {
            currentTurnEntityId: String(currentTurnEntity?.id || '').trim() || null,
            currentTurnEntityRef: currentTurnRef || null,
            currentTurnEntityName: String(currentIdentity?.name || '').trim() || null,
            currentTurnTeam: currentTurnTeam || null,
            controlledEntityId: String(controlledEntity?.id || '').trim() || null,
            controlledEntityRef: String(controlledEntity?.dcEntityRef || controlledEntity?.dcEntityInstanceId || '').trim() || null,
            controlledTeam: controlledTeam || null,
            isControlledEntityTurn,
          });
        }
        return false;
      }

      automation.turnAdvancePending = true;
      console.info('[Automation] Auto-advancing allied NPC turn', {
        trigger,
        currentTurnEntityId: String(currentTurnEntity?.id || '').trim() || null,
        currentTurnEntityRef: String(currentTurnEntity?.dcEntityRef || currentTurnEntity?.dcEntityInstanceId || '').trim() || null,
        currentTurnEntityName: String(currentIdentity?.name || '').trim() || null,
      });

      window.setTimeout(async () => {
        try {
          await this.endTurn();
        } catch (error) {
          console.warn('[Automation] Failed to auto-advance allied NPC turn', {
            trigger,
            error: error instanceof Error ? error.message : error,
          });
        } finally {
          if (this.playerAutomation) {
            this.playerAutomation.turnAdvancePending = false;
          }
          this.uiManager?.refreshActionRail();
        }
      }, 0);

      return true;
    },

    maybeSyncPlayerAutomationEncounterState: function (trigger = 'waiting-for-other-turn', details = {}) {
      const automation = this.playerAutomation || {};
      if (!automation.active || automation.inflight || automation.turnAdvancePending) {
        return false;
      }
      if ((this.gameCoordinator?.phaseManager?.currentPhase || null) !== 'encounter') {
        return false;
      }
      if (typeof this.stateSync?.sync !== 'function') {
        return false;
      }

      const now = Date.now();
      const lastSyncAt = Number(automation.lastEncounterStateSyncAt || 0);
      if (lastSyncAt > 0 && (now - lastSyncAt) < 1000) {
        return false;
      }

      automation.lastEncounterStateSyncAt = now;
      console.info('[Automation] Requesting encounter state sync', {
        trigger,
        roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
        encounterId: this.stateManager?.get?.('encounterId') || null,
        ...details,
      });

      window.setTimeout(async () => {
        try {
          await this.stateSync.sync({ force: true, silent: true });
          console.info('[Automation] Encounter state sync completed', {
            trigger,
            roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
            encounterId: this.stateManager?.get?.('encounterId') || null,
          });
        } catch (error) {
          console.warn('[Automation] Encounter state sync failed', {
            trigger,
            error: error instanceof Error ? error.message : error,
          });
        } finally {
          this.uiManager?.refreshActionRail();
        }
      }, 0);

      return true;
    },

    clearPlayerAutomationTimer: function () {
      if (this.playerAutomation?.timerId) {
        clearTimeout(this.playerAutomation.timerId);
        this.playerAutomation.timerId = null;
      }
    },

    startPlayerAutomation: async function () {
      const automation = this.playerAutomation || {};
      if (automation.active) {
        return true;
      }

      const campaignId = this.resolveCampaignId?.() || Number(this.launchContext?.campaign_id || 0);
      const roomId = this.resolveActiveRoomId?.() || '';
      if (!campaignId || !roomId) {
        this.uiManager?.appendChatLine('System', 'Automation requires an active campaign room.', 'system');
        return false;
      }

      const profile = this.buildPlayerAutomationProfile();
      if (!profile.character_id) {
        this.uiManager?.appendChatLine('System', 'Automation requires a loaded player character.', 'system');
        return false;
      }

      this.playerAutomation = {
        active: true,
        inflight: false,
        timerId: null,
        runState: {},
        profile,
        lastError: null,
        lastResult: null,
        stopReason: null,
        turnAdvancePending: false,
        lastEncounterStateSyncAt: 0,
        lastManualInputNoticeAt: 0,
        lastDecisionSummary: '',
        stepCount: 0,
      };

      console.info('[Automation] Starting player automation', {
        campaignId,
        roomId,
        characterId: profile.character_id,
        characterName: profile.character_name,
        actorId: profile.actor_id,
        selectedEntityId: this.stateManager?.get?.('selectedEntity')?.dcEntityRef || this.stateManager?.get?.('selectedEntity')?.id || null,
        activeSessionView: this.uiManager?.activeSessionView || 'room',
        activeChannel: this.uiManager?.activeChannel || 'room',
        phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
        ...Object.fromEntries(
          Object.entries(this.getPlayerAutomationTurnReadiness()).map(([key, value]) => [`readiness_${key}`, value])
        ),
      });
      const currentPhase = String(this.gameCoordinator?.phaseManager?.currentPhase || '').trim().toLowerCase();
      this.uiManager?.appendChatLine(
        'System',
        currentPhase === 'encounter'
          ? `${profile.character_name || 'Your character'} is now automated.`
          : `Drafting the next move for ${profile.character_name || 'your character'}...`,
        'system'
      );
      this.uiManager?.refreshActionRail();
      this.queuePlayerAutomationStep('automation-start');
      return true;
    },

    stopPlayerAutomation: function (reason = 'manual', options = {}) {
      const { silent = false } = options;
      const automation = this.playerAutomation || {};
      const wasActive = Boolean(automation.active || automation.inflight || automation.timerId);
      console.warn('[Automation] Stopping player automation', {
        reason,
        silent,
        wasActive,
        stepCount: Number(automation?.runState?.step_count || automation?.stepCount || 0),
        phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
        roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
      });
      this.clearPlayerAutomationTimer();

      if (!this.playerAutomation) {
        this.playerAutomation = {};
      }

      this.playerAutomation.active = false;
      this.playerAutomation.inflight = false;
      this.playerAutomation.stopReason = reason;
      this.playerAutomation.lastError = reason && reason !== 'manual' && reason !== 'detach' && reason !== 'complete' ? reason : null;

      if (!silent && wasActive) {
        const message = reason === 'manual'
          ? 'Automation paused. Manual control restored.'
          : reason;
        if (message) {
          this.uiManager?.appendChatLine('System', message, 'system');
        }
      }

      this.uiManager?.refreshActionRail();
    },

    queuePlayerAutomationStep: function (reason = 'state-ready') {
      const readiness = this.getPlayerAutomationTurnReadiness();
      if (!readiness.ready) {
        if (readiness.reason === 'automation-inactive') {
          return;
        }
        this.maybeAdvancePlayerAutomationEncounterTurn(readiness, reason);
        console.info('[Automation] Step queue blocked', {
          trigger: reason,
          ...Object.fromEntries(
            Object.entries(readiness).map(([key, value]) => [`readiness_${key}`, value])
          ),
          stepCount: Number(this.playerAutomation?.runState?.step_count || this.playerAutomation?.stepCount || 0),
          roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
        });
        return;
      }
      console.info('[Automation] Scheduling next step', {
        reason,
        ...Object.fromEntries(
          Object.entries(readiness).map(([key, value]) => [`readiness_${key}`, value])
        ),
        stepCount: Number(this.playerAutomation?.runState?.step_count || this.playerAutomation?.stepCount || 0),
        phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
        roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
      });
      this.clearPlayerAutomationTimer();
      this.playerAutomation.timerId = window.setTimeout(() => {
        this.runPlayerAutomationStep().catch((error) => {
          const message = error instanceof Error ? error.message : 'Automation step failed.';
          this.stopPlayerAutomation(message);
        });
      }, 0);
    },

    describePlayerAutomationResult: function (stepResult = {}) {
      const decision = stepResult?.decision || {};
      const decisionType = String(decision?.type || '').trim();
      const decisionReason = String(decision?.reason || '').trim();
      const result = stepResult?.response?.result || {};
      const actorName = String(this.playerAutomation?.profile?.character_name || 'Automation').trim() || 'Automation';

      if (result?.talked) {
        return '';
      }
      if (result?.searched) {
        return result?.narration
          ? `${actorName} searched the room: ${result.narration}`
          : `${actorName} searched the room.`;
      }
      if (result?.rested) {
        const restType = String(result?.rest_type || 'short').trim();
        return `${actorName} took a ${restType} rest.`;
      }
      if (Array.isArray(stepResult?.response?.events) && stepResult.response.events.some((event) => String(event?.type || '') === 'room_entered')) {
        const roomEnteredEvent = stepResult.response.events.find((event) => String(event?.type || '') === 'room_entered');
        const targetRoomId = String(roomEnteredEvent?.data?.to_room || '').trim();
        return targetRoomId !== ''
          ? `${actorName} moved to room ${targetRoomId}.`
          : `${actorName} moved to a new room.`;
      }
      if (decisionType === 'wait' && decisionReason !== '') {
        return `${actorName} is waiting: ${decisionReason}`;
      }
      if (decisionType === 'stop' && decisionReason !== '') {
        return `${actorName} paused automation: ${decisionReason}`;
      }
      if (decisionReason !== '') {
        return `${actorName}: ${decisionReason}`;
      }
      if (decisionType !== '') {
        return `${actorName}: ${decisionType}.`;
      }
      return '';
    },

    shouldStopPlayerAutomation: function (stepResult) {
      const runState = stepResult?.run_state || {};
      const guardrails = runState?.guardrails || {};
      const consecutiveWaits = Number(guardrails?.consecutive_waits || 0);
      const maxConsecutiveWaits = Number(guardrails?.max_consecutive_waits || 0);
      const consecutiveFailures = Number(guardrails?.consecutive_failures || 0);
      const maxConsecutiveFailures = Number(guardrails?.max_consecutive_failures || 0);

      if (String(stepResult?.decision?.type || '').trim() === 'stop') {
        return String(stepResult?.stop_reason || stepResult?.decision?.reason || 'Automation paused.');
      }
      if (stepResult?.success === false) {
        return stepResult?.error || 'Automation stopped after an invalid autonomous action.';
      }
      if (maxConsecutiveWaits > 0 && consecutiveWaits >= maxConsecutiveWaits) {
        return 'Automation paused after waiting too many turns without progress.';
      }
      if (maxConsecutiveFailures > 0 && consecutiveFailures >= maxConsecutiveFailures) {
        return 'Automation paused after repeated failed actions.';
      }
      return null;
    },

    shouldQueuePlayerAutomationPostStep: function (stepResult = {}) {
      const currentPhase = String(this.gameCoordinator?.phaseManager?.currentPhase || '').trim().toLowerCase();
      if (currentPhase === 'encounter' && stepResult?.response?.result?.ended_turn) {
        return false;
      }
      return true;
    },

    applyPlayerAutomationRoomTransition: function (events = []) {
      const roomEnteredEvent = Array.isArray(events)
        ? events.find((event) => String(event?.type || '') === 'room_entered')
        : null;
      const targetRoomId = String(roomEnteredEvent?.data?.to_room || '').trim();
      if (!targetRoomId || targetRoomId === this.activeRoomId) {
        return false;
      }

      console.info('[Automation] Applying room transition', {
        fromRoomId: this.activeRoomId || null,
        toRoomId: targetRoomId,
        eventCount: Array.isArray(events) ? events.length : 0,
      });

      const controlledEntity = this.resolvePlayerAutomationEntity?.(this.playerAutomation?.profile || null);
      const selectedEntity = this.stateManager?.get('selectedEntity') || null;
      if (controlledEntity && selectedEntity?.id !== controlledEntity.id) {
        this.selectEntity(controlledEntity);
      }

      if (this.navigateToVisitedRoom?.(targetRoomId)) {
        return true;
      }

      if (this.getVisualRooms?.()?.[targetRoomId]) {
        this.setActiveRoom(targetRoomId);
        this.updateLaunchLocationContext?.(targetRoomId);
        return true;
      }

      return false;
    },

    renderPlayerAutomationChatResult: async function (stepResult = {}) {
      const automation = this.playerAutomation || {};
      const talkResult = stepResult?.response?.result || {};
      if (!talkResult?.talked || !talkResult?.message) {
        return;
      }

      const chatContext = this.uiManager?.getChatContext?.() || {};
      const roomId = this.resolveActiveRoomId?.() || this.activeRoomId || '';
      const roomTarget = this.uiManager?.buildChatRenderTarget?.({
        view: 'room',
        channelKey: 'room',
        context: {
          campaignId: chatContext?.campaignId || this.resolveCampaignId?.() || Number(this.launchContext?.campaign_id || 0) || null,
          roomId,
          characterId: chatContext?.characterId || Number(automation.profile?.character_id || 0) || null,
        },
      }) || null;

      const fingerprint = JSON.stringify({
        message: talkResult.message,
        gm: talkResult?.gm_response?.timestamp || talkResult?.gm_response?.message || '',
        npc: Array.isArray(talkResult?.npc_interjections) ? talkResult.npc_interjections.map((entry) => `${entry?.speaker || ''}:${entry?.timestamp || entry?.message || ''}`) : [],
      });
      if (fingerprint !== '' && fingerprint === automation.lastRenderedChatFingerprint) {
        return;
      }
      automation.lastRenderedChatFingerprint = fingerprint;

      console.info('[Automation] Rendering talk result', {
        roomId,
        roomTarget,
        activeSessionView: this.uiManager?.activeSessionView || 'room',
        visibleInCurrentView: typeof this.uiManager?.isChatTargetVisible === 'function'
          ? this.uiManager.isChatTargetVisible(roomTarget)
          : null,
        playerMessage: talkResult.message,
        gmMessageLength: String(talkResult?.gm_response?.message || '').length,
        npcInterjectionCount: Array.isArray(talkResult?.npc_interjections) ? talkResult.npc_interjections.length : 0,
      });

      const playerName = automation.profile?.character_name || 'You';
      this.uiManager?.appendChatLineToTarget?.(roomTarget, playerName, String(talkResult.message), 'player');

      const gmResponse = talkResult?.gm_response || null;
      if (gmResponse?.message) {
        this.uiManager?.appendChatLineToTarget?.(
          roomTarget,
          String(gmResponse.speaker || 'Game Master'),
          String(gmResponse.message),
          String(gmResponse.type || 'npc')
        );
      }

      if (Array.isArray(talkResult?.npc_interjections)) {
        talkResult.npc_interjections.forEach((npcMessage) => {
          if (!npcMessage?.message) {
            return;
          }
          this.uiManager?.appendChatLineToTarget?.(
            roomTarget,
            String(npcMessage.speaker || 'NPC'),
            String(npcMessage.message),
            String(npcMessage.type || 'npc')
          );
        });
      }

      const questHexmap = this.stateManager?.hexmap || null;
      const questCampaignId = questHexmap?.resolveCampaignId?.() || Number(questHexmap?.launchContext?.campaign_id || 0) || null;
      const questCharacterId = Number(questHexmap?.launchContext?.character_id || 0);
      let questJournalRefreshed = false;
      if (Array.isArray(talkResult?.quest_updates) && talkResult.quest_updates.length > 0) {
        console.warn('Quest journal debug: talk action received quest updates', {
          campaignId: questCampaignId,
          characterId: questCharacterId,
          questUpdateCount: talkResult.quest_updates.length,
          questIds: talkResult.quest_updates.map((update) => update?.quest_id || update?.quest_key || update?.quest_name || 'unknown'),
        });
        await questHexmap?.applyQuestUpdates?.(talkResult.quest_updates);
        questJournalRefreshed = true;
      }

      if (!questJournalRefreshed && typeof questHexmap?.refreshQuestJournalFromApi === 'function') {
        console.warn('Quest journal debug: talk action had no quest updates, refreshing journal from API', {
          campaignId: questCampaignId,
          characterId: questCharacterId,
        });
        await questHexmap.refreshQuestJournalFromApi();
      }

      if (this.uiManager?.activeSessionView !== 'room') {
        this.uiManager?.appendChatLine(
          'System',
          `${playerName} posted an automated room turn.`,
          'system'
        );
      }
    },

    applyPlayerAutomationResult: async function (stepResult = {}) {
      const summary = this.describePlayerAutomationResult(stepResult);
      if (summary && summary !== this.playerAutomation?.lastVisibleSummary) {
        this.playerAutomation.lastVisibleSummary = summary;
        this.uiManager?.appendChatLine('System', summary, 'system');
      }

      await this.renderPlayerAutomationChatResult(stepResult);
      if (stepResult?.response?.result?.talked && this.uiManager?.activeSessionView === 'room') {
        this.uiManager?.invalidateChatCaches?.({ room: true });
        await this.uiManager?.loadChatHistory?.({ force: true });
      }

      const eventCount = Array.isArray(stepResult?.response?.events) ? stepResult.response.events.length : 0;
      if (Array.isArray(stepResult?.response?.events) && stepResult.response.events.length > 0) {
        this.applyPlayerAutomationRoomTransition(stepResult.response.events);
      }

      if (typeof this.gameCoordinator?.applyAuthoritativeUpdate === 'function') {
        const updateSource = stepResult?.response?.game_state ? 'response' : (stepResult?.state_sync?.success ? 'state_sync' : 'none');
        console.info('[Automation] Applying authoritative update', {
          source: updateSource,
          eventCount,
          responsePhase: stepResult?.response?.game_state?.phase || null,
          syncPhase: stepResult?.state_sync?.game_state?.phase || null,
        });
        if (stepResult?.response?.game_state) {
          this.gameCoordinator.applyAuthoritativeUpdate(stepResult.response);
        } else if (stepResult?.state_sync?.success) {
          this.gameCoordinator.applyAuthoritativeUpdate(stepResult.state_sync);
        }
      }

      try {
        await this.stateSync?.sync({ force: true, silent: true });
        console.info('[Automation] Background state sync completed', {
          roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
          phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
          eventCount,
        });
      } catch (error) {
        console.warn('[Automation] Background state sync failed', {
          error: error instanceof Error ? error.message : error,
          roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
          phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
        });
      }

      this.uiManager?.refreshActionRail();
    },

    runPlayerAutomationStep: async function () {
      const automation = this.playerAutomation || {};
      if (!automation.active || automation.inflight || !automation.profile?.character_id) {
        return null;
      }

      automation.inflight = true;
      this.uiManager?.refreshActionRail();

      try {
        const campaignId = this.resolveCampaignId?.() || Number(this.launchContext?.campaign_id || 0);
        const roomId = this.resolveActiveRoomId?.() || '';
        if (!campaignId || !roomId) {
          throw new Error('Automation requires an active campaign room.');
        }
        if (!automation.profile?.actor_id) {
          throw new Error('Automation requires a controlled actor in the current room.');
        }

        console.info('[Automation] Sending step request', {
          campaignId,
          roomId,
          actorId: automation.profile.actor_id,
          characterId: automation.profile.character_id,
          runState: {
            stepCount: Number(automation.runState?.step_count || 0),
            visitedRooms: Array.isArray(automation.runState?.memory?.visited_rooms) ? automation.runState.memory.visited_rooms.length : 0,
            searchedRooms: Array.isArray(automation.runState?.memory?.searched_rooms) ? automation.runState.memory.searched_rooms.length : 0,
            talkedEntities: Array.isArray(automation.runState?.memory?.talked_entities) ? automation.runState.memory.talked_entities.length : 0,
            restedRooms: Array.isArray(automation.runState?.memory?.rested_rooms) ? automation.runState.memory.rested_rooms.length : 0,
            waits: Number(automation.runState?.guardrails?.consecutive_waits || 0),
            failures: Number(automation.runState?.guardrails?.consecutive_failures || 0),
          },
          phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
        });

        const stepResult = await this.requestPlayerAutomationStep(
          campaignId,
          automation.profile,
          automation.runState || {}
        );

        const decisionType = String(stepResult?.decision?.type || 'unknown');
        const decisionReason = String(stepResult?.decision?.reason || '').trim();
        const decisionSummary = decisionReason || decisionType;
        console.info('[Automation] Step result', {
          decisionType,
          decisionReason,
          success: stepResult?.success !== false,
          actorId: automation.profile?.actor_id || null,
          responsePhase: stepResult?.response?.game_state?.phase || null,
          snapshotPhase: stepResult?.snapshot?.phase || null,
          talked: Boolean(stepResult?.response?.result?.talked),
          searched: Boolean(stepResult?.response?.result?.searched),
          rested: Boolean(stepResult?.response?.result?.rested),
          narration: stepResult?.response?.result?.narration || null,
          playerMessage: stepResult?.response?.result?.message || null,
          gmMessage: stepResult?.response?.result?.gm_response?.message || null,
          npcInterjectionCount: Array.isArray(stepResult?.response?.result?.npc_interjections) ? stepResult.response.result.npc_interjections.length : 0,
          guardrails: stepResult?.run_state?.guardrails || null,
          stepCount: Number(stepResult?.run_state?.step_count || 0),
          intent: stepResult?.decision?.intent || null,
          decisionMeta: stepResult?.decision?.decision_meta || null,
          talkedEntities: stepResult?.run_state?.memory?.talked_entities || [],
          pendingConversationLead: stepResult?.run_state?.memory?.pending_conversation_lead || null,
          activeNpcLead: stepResult?.run_state?.memory?.active_npc_lead || null,
        });

        automation.lastResult = stepResult;
        automation.runState = stepResult?.run_state || automation.runState || {};
        automation.lastError = null;
        automation.stopReason = null;
        if (decisionSummary !== '' && decisionSummary !== automation.lastDecisionSummary) {
          automation.lastDecisionSummary = decisionSummary;
          if (decisionType === 'wait') {
            this.uiManager?.appendChatLine('System', `Automation waiting: ${decisionSummary}`, 'system');
          }
        }

        if (!automation.active) {
          return stepResult;
        }

        if (!stepResult?.ui_already_rendered) {
          await this.applyPlayerAutomationResult(stepResult);
        }

        automation.stepCount = Number(automation.stepCount || 0) + 1;

        const currentPhase = String(this.gameCoordinator?.phaseManager?.currentPhase || '').trim().toLowerCase();
        if (currentPhase !== 'encounter') {
          this.stopPlayerAutomation('complete', { silent: true });
          this.uiManager?.refreshActionRail();
          return stepResult;
        }

        const stopReason = this.shouldStopPlayerAutomation(stepResult);
        if (stopReason) {
          this.stopPlayerAutomation(stopReason);
          return stepResult;
        }

        if (automation.active && this.shouldQueuePlayerAutomationPostStep(stepResult)) {
          this.queuePlayerAutomationStep('post-step');
        }

        return stepResult;
      } catch (error) {
        const message = error instanceof Error ? error.message : 'Automation step failed.';
        console.error('[Automation] Step execution failed', {
          message,
          stepCount: Number(automation?.runState?.step_count || automation?.stepCount || 0),
          roomId: this.resolveActiveRoomId?.() || this.activeRoomId || null,
          phase: this.gameCoordinator?.phaseManager?.currentPhase || null,
        });
        this.stopPlayerAutomation(message);
        return null;
      } finally {
        if (this.playerAutomation) {
          this.playerAutomation.inflight = false;
        }
        this.uiManager?.refreshActionRail();
      }
    },

    notifyServerUnavailable: function () {
      const message = 'Unable to connect to server. Please try again.';
      if (this.uiManager && typeof this.uiManager.showServerUnavailable === 'function') {
        this.uiManager.showServerUnavailable(message);
      }
    },

    cacheEncounterServerState: function (serverState = null) {
      if (!this.stateManager) {
        return;
      }
      if (!serverState || typeof serverState !== 'object' || !serverState.encounter_id) {
        this.stateManager.set('latestEncounterState', null);
        return;
      }
      this.stateManager.set('latestEncounterState', serverState);
    },

    getEncounterServerState: function () {
      return this.stateManager?.get?.('latestEncounterState') || null;
    },

    collectEncounterParticipantCandidates: function (entityOrRef = null) {
      const candidateValues = [];

      if (entityOrRef && typeof entityOrRef === 'object') {
        candidateValues.push(
          entityOrRef?.dcEntityRef,
          entityOrRef?.dcEntityInstanceId,
          entityOrRef?.dcCharacterId,
          entityOrRef?.dcStatePayload?.metadata?.character_id,
          entityOrRef?.id
        );
      } else {
        candidateValues.push(entityOrRef);
        const entity = this.turnManagementSystem?.resolveEntityFromServerId?.(entityOrRef)
          || this.entityManager?.getEntity?.(entityOrRef)
          || this.entityManager?.getEntity?.(Number(entityOrRef));
        if (entity) {
          candidateValues.push(
            entity?.dcEntityRef,
            entity?.dcEntityInstanceId,
            entity?.dcCharacterId,
            entity?.dcStatePayload?.metadata?.character_id,
            entity?.id
          );
        }
      }

      return [...new Set(
        candidateValues
          .map((value) => String(value ?? '').trim())
          .filter(Boolean)
      )];
    },

    getEncounterParticipant: function (entityOrRef = null) {
      const encounterState = this.getEncounterServerState?.() || null;
      const participants = Array.isArray(encounterState?.participants) ? encounterState.participants : [];
      if (participants.length === 0) {
        return null;
      }

      const normalizedCandidates = this.collectEncounterParticipantCandidates(entityOrRef);
      if (normalizedCandidates.length === 0) {
        return null;
      }
      const canonicalize = (value) => String(value ?? '')
        .trim()
        .toLowerCase()
        .replace(/^runtime:/, '')
        .replace(/^content:/, '')
        .replace(/^character:/, '')
        .replace(/^campaign-character:/, '')
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '');
      const candidateSet = new Set(normalizedCandidates);
      const canonicalCandidateSet = new Set(normalizedCandidates.map((candidate) => canonicalize(candidate)).filter(Boolean));

      for (const entry of participants) {
        if (!entry || typeof entry !== 'object') {
          continue;
        }
        const entryCandidates = [
          entry?.entity_ref,
          entry?.entity_id,
          entry?.id,
          entry?.name,
        ]
          .map((value) => String(value ?? '').trim())
          .filter(Boolean);
        const entityRefRaw = String(entry?.entity_ref ?? '').trim();
        if (entityRefRaw.startsWith('{')) {
          try {
            const decoded = JSON.parse(entityRefRaw);
            const decodedContentId = String(decoded?.content_id ?? '').trim();
            entryCandidates.push(
              String(decoded?.entity_id ?? '').trim(),
              String(decoded?.instance_id ?? '').trim(),
              String(decoded?.entity_instance_id ?? '').trim(),
              String(decoded?.character_id ?? '').trim(),
              decodedContentId,
              decodedContentId ? `npc_${decodedContentId}` : '',
              decodedContentId ? `npc-${decodedContentId}` : '',
              String(decoded?.id ?? '').trim()
            );
          } catch (_error) {
            // Ignore malformed participant entity_ref payloads.
          }
        }
        if (entryCandidates.some((candidate) => candidateSet.has(candidate))) {
          return entry;
        }
        const canonicalEntrySet = new Set(entryCandidates.map((candidate) => canonicalize(candidate)).filter(Boolean));
        if (Array.from(canonicalCandidateSet).some((candidate) => canonicalEntrySet.has(candidate))) {
          return entry;
        }
      }
      return null;
    },

    resolveEncounterParticipantReference: function (entityOrRef = null) {
      const participant = this.getEncounterParticipant?.(entityOrRef) || null;
      if (participant) {
        return String(participant.entity_ref ?? participant.entity_id ?? participant.id ?? '').trim() || null;
      }

      const normalizedCandidates = this.collectEncounterParticipantCandidates(entityOrRef);
      return normalizedCandidates[0] || null;
    },

    normalizeEncounterParticipantTeam: function (team = '') {
      const normalized = String(team || '').trim().toLowerCase();
      if (normalized === String(Team.PLAYER).toLowerCase() || normalized === 'player_character' || normalized === 'pc') {
        return 'player';
      }
      if (normalized === String(Team.ALLY).toLowerCase() || normalized === 'friendly' || normalized === 'companion') {
        return 'ally';
      }
      if (normalized === String(Team.ENEMY).toLowerCase() || normalized === 'hostile' || normalized === 'monster') {
        return 'enemy';
      }
      if (normalized === String(Team.NEUTRAL).toLowerCase()) {
        return 'neutral';
      }
      return normalized;
    },

    isEncounterParticipantHostileTo: function (actorTeam = '', targetTeam = '') {
      const actor = this.normalizeEncounterParticipantTeam?.(actorTeam) || '';
      const target = this.normalizeEncounterParticipantTeam?.(targetTeam) || '';
      if (actor === '' || target === '' || actor === 'neutral' || target === 'neutral') {
        return false;
      }
      if (actor === 'enemy') {
        return target === 'player' || target === 'ally';
      }
      if (actor === 'player' || actor === 'ally') {
        return target === 'enemy';
      }
      return false;
    },

    isHostileEncounterCandidate: function (entity = null) {
      if (!entity || typeof entity !== 'object') {
        return false;
      }

      const rawTeam = this.normalizeEncounterParticipantTeam(
        entity?.state?.metadata?.team
        || entity?.state?.team
        || entity?.team
        || ''
      );
      if (rawTeam === 'enemy') {
        return true;
      }
      if (['neutral', 'ally', 'player'].includes(rawTeam)) {
        return false;
      }

      const contentType = String(
        entity?.content_type
        || entity?.entity_type
        || entity?.entity_ref?.content_type
        || ''
      ).trim().toLowerCase();

      return contentType === 'creature';
    },

    activeRoomHasHostileEncounterCandidates: function (roomId = null) {
      const activeRoomId = roomId || this.resolveActiveRoomId();
      const entities = Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [];
      if (!activeRoomId || entities.length === 0) {
        return false;
      }

      return entities.some((entity) =>
        entity?.placement?.room_id === activeRoomId
        && this.isHostileEncounterCandidate(entity)
      );
    },

    buildCombatStartControls: function (options = {}) {
      const startMode = String(
        options?.startMode
        || (options?.force === true ? 'auto' : 'manual')
      ).trim().toLowerCase() === 'auto'
        ? 'auto'
        : 'manual';
      const campaignId = Number(options?.campaignId || this.resolveCampaignId() || 0) || null;
      const roomId = options?.roomId || this.resolveActiveRoomId() || null;
      const requireHostiles = options?.requireHostiles != null
        ? Boolean(options.requireHostiles)
        : startMode === 'auto';

      return {
        ...options,
        startMode,
        requireHostiles,
        campaignId,
        roomId,
        entities: Array.isArray(options?.entities) ? options.entities : this.serializeCombatantsForApi(),
      };
    },

    evaluateCombatStartControls: function (controls = {}) {
      if (!this.canUseServerCombatApi()) {
        return {
          allowed: false,
          message: 'Combat start skipped; authenticated user is required for server combat APIs.',
        };
      }

      const encounterId = this.stateManager.get('encounterId');
      if (encounterId) {
        return {
          allowed: false,
          message: 'Combat start skipped; encounter already active.',
          details: { encounterId },
        };
      }

      if (!controls.campaignId) {
        return {
          allowed: false,
          message: 'Combat start skipped; campaign context is required for server combat APIs.',
        };
      }

      if (!controls.roomId) {
        return {
          allowed: false,
          message: 'Combat start skipped; active room context is required.',
        };
      }

      if (controls.requireHostiles && !this.activeRoomHasHostileEncounterCandidates(controls.roomId)) {
        return {
          allowed: false,
          message: 'Combat auto-start skipped; no hostile encounter candidates are present in the active room.',
          details: {
            roomId: controls.roomId,
            campaignId: controls.campaignId,
            startMode: controls.startMode,
          },
        };
      }

      return {
        allowed: true,
      };
    },

    getEncounterHostileTargets: function (actor) {
      const actorPos = actor?.getComponent?.('PositionComponent') || null;
      if (!actor || !actorPos) {
        return [];
      }

      const encounterState = this.getEncounterServerState?.() || null;
      const participants = Array.isArray(encounterState?.participants) ? encounterState.participants : [];
      if (participants.length === 0) {
        return this.getHostileTargets(actor);
      }

      const actorRef = this.resolveEncounterParticipantReference(actor);
      const actorParticipant = participants.find((participant) =>
        actorRef !== null && actorRef !== ''
          && (
            actorRef === String(participant?.entity_ref ?? '').trim()
            || actorRef === String(participant?.entity_id ?? '').trim()
            || actorRef === String(participant?.id ?? '').trim()
          )
      );
      const actorTeam = String(
        actorParticipant?.team
        || actor?.getComponent?.('CombatComponent')?.team
        || ''
      ).trim().toLowerCase();

      if (!actorParticipant || actorTeam === '') {
        return this.getHostileTargets(actor);
      }

      const hostileTargets = [];
      participants.forEach((participant) => {
        const participantRef = String(participant?.entity_ref ?? participant?.entity_id ?? participant?.id ?? '').trim();
        const participantTeam = String(participant?.team || '').trim().toLowerCase();
        if (participantRef === '' || participantRef === actorRef || participant?.is_defeated) {
          return;
        }
        if (!this.isEncounterParticipantHostileTo(actorTeam, participantTeam)) {
          return;
        }

        const targetEntity = this.turnManagementSystem?.resolveEntityFromServerId?.(participantRef)
          || this.turnManagementSystem?.resolveEntityFromServerId?.(participant?.entity_id)
          || this.turnManagementSystem?.resolveEntityFromServerId?.(participant?.id)
          || null;
        const targetStats = targetEntity?.getComponent?.('StatsComponent') || null;
        const targetPos = targetEntity?.getComponent?.('PositionComponent') || null;
        if (!targetEntity || !targetPos || (targetStats && !targetStats.isAlive?.())) {
          return;
        }
        if (!this.hasLineOfSight(actorPos.q, actorPos.r, targetPos.q, targetPos.r)) {
          return;
        }

        hostileTargets.push({
          target: targetEntity,
          distance: this.movementSystem.hexDistance(actorPos.q, actorPos.r, targetPos.q, targetPos.r),
          participantRef,
          participantTeam,
        });
      });

      hostileTargets.sort((a, b) => a.distance - b.distance);
      return hostileTargets.length > 0 ? hostileTargets : this.getHostileTargets(actor);
    },

    startCombat: async function (options = {}) {
      console.log('Starting combat (server authoritative)...');

      const controls = this.buildCombatStartControls(options);
      const evaluation = this.evaluateCombatStartControls(controls);
      if (!evaluation.allowed) {
        console.info(evaluation.message, evaluation.details || {
          roomId: controls.roomId,
          campaignId: controls.campaignId,
          startMode: controls.startMode,
        });
        return null;
      }

      const { startMode, requireHostiles, ...requestOptions } = controls;
      const payload = {
        ...requestOptions,
        campaignId: controls.campaignId,
        roomId: controls.roomId,
        entities: controls.entities,
      };

      try {
        const serverState = await combatApi.startCombat(payload);
        if (!serverState) {
          console.error('Combat start returned no state; aborting client start.');
          this.notifyServerUnavailable();
          return null;
        }

        if (serverState.encounter_id) {
          this.stateManager.set('encounterId', serverState.encounter_id);
        }
        this.cacheEncounterServerState(serverState);

        if (serverState.map_id) {
          this.stateManager.set('mapId', serverState.map_id);
          console.log('Captured map_id from startCombat:', serverState.map_id);
        }

        if (typeof this.turnManagementSystem.hydrateFromServer === 'function') {
          this.stateManager.set('serverCombatMode', true);
          if (this.combatSystem && typeof this.combatSystem.setServerResultRequirement === 'function') {
            this.combatSystem.setServerResultRequirement(true);
          }
          this.turnManagementSystem.hydrateFromServer(serverState);
          this.syncSelectedToCurrentTurn();
        }

        if (typeof this.gameCoordinator?.syncCombatEncounterState === 'function') {
          this.gameCoordinator.syncCombatEncounterState(serverState);
        }
        return serverState;
      } catch (err) {
        console.error('Combat start via API failed.', err);
        this.notifyServerUnavailable();
        return null;
      }
    },
    
    /**
     * End current turn.
     */
    endTurn: async function () {
      console.log('Ending turn (server authoritative)...');

      const encounterId = this.stateManager.get('encounterId');
      if (!encounterId) {
        console.info('End turn skipped; no active encounter id.');
        return;
      }

      const currentTurn = this.turnManagementSystem?.getCurrentTurn?.();
      const currentActor = this.turnManagementSystem?.getCurrentTurnEntity?.();
      const currentActorName = currentActor?.getComponent?.('IdentityComponent')?.name || 'Current actor';
      const actorRef = String(
        currentActor?.dcEntityRef
        || currentActor?.dcEntityInstanceId
        || currentTurn?.entityId
        || ''
      ).trim();
      const coordinator = this.gameCoordinator || null;

      if (coordinator?.isActive?.() && actorRef !== '') {
        try {
          const result = await coordinator.api?.endTurn?.(actorRef, coordinator.phaseManager?.stateVersion);
          if (!result?.success) {
            this.uiManager?.appendChatLine('System', result?.error || 'Unable to end the current turn.', 'system');
            return;
          }

          coordinator.applyAuthoritativeUpdate?.(result);
          coordinator.getActiveHandler?.()?._syncTurnManagement?.(result);
          this.syncSelectedToCurrentTurn?.();
          this.uiManager?.appendChatLine('System', `${currentActorName} ends their turn.`, 'system');
          this.uiManager?.refreshActionRail();
          return result;
        } catch (err) {
          console.error('Coordinator turn end failed.', err);
          this.notifyServerUnavailable();
          return;
        }
      }

      const payload = {
        encounterId,
        participantId: currentTurn?.entityId
      };

      try {
        const serverState = await combatApi.endTurn(payload);
        if (!serverState) {
          console.error('End turn returned no state; keeping current client view.');
          this.notifyServerUnavailable();
          return;
        }

        if (serverState.encounter_id) {
          this.stateManager.set('encounterId', serverState.encounter_id);
        }
        this.cacheEncounterServerState(serverState);

        if (typeof this.turnManagementSystem.hydrateFromServer === 'function') {
          this.stateManager.set('serverCombatMode', true);
          this.turnManagementSystem.hydrateFromServer(serverState);
          this.syncSelectedToCurrentTurn();
        }

        this.uiManager?.appendChatLine('System', `${currentActorName} ends their turn.`, 'system');
      } catch (err) {
        console.error('Turn end via API failed.', err);
        this.notifyServerUnavailable();
      }
    },
    
    /**
     * End combat encounter.
     */
    endCombat: async function () {
      console.log('Ending combat (server authoritative)...');

      const encounterId = this.stateManager.get('encounterId');
      if (!encounterId) {
        console.info('End combat skipped; no active encounter id.');
        return;
      }

      const payload = {
        encounterId
      };

      try {
        await combatApi.endCombat(payload);
      } catch (err) {
        console.error('Combat end via API failed.', err);
        this.notifyServerUnavailable();
        return;
      }

      this.turnManagementSystem.endCombat();
      this.stateManager.set('encounterId', null);
      this.stateManager.set('serverCombatMode', false);
      this.cacheEncounterServerState(null);
      if (this.combatSystem && typeof this.combatSystem.setServerResultRequirement === 'function') {
        this.combatSystem.setServerResultRequirement(false);
      }
      if (typeof this.gameCoordinator?.syncCombatEncounterState === 'function') {
        this.gameCoordinator.syncCombatEncounterState({ encounter_id: null, status: 'idle' });
      }
      this.deselectEntity();
    },

    /**
     * Free-action talk without invoking the GM/LLM chat pipeline.
     * @param {Entity} speaker - Speaking entity
     * @param {string} message - Utterance content
     */
    performTalk: async function (speaker, message) {
      if (!speaker || !message) {
        return;
      }

      const actionAccepted = await this.performCombatAction({
        actorId: speaker.id,
        actionType: 'talk',
        actionCost: 0,
        message
      });

      if (!actionAccepted) {
        return;
      }

      const identity = speaker.getComponent('IdentityComponent');
      this.uiManager?.appendChatLine(identity?.name || `Entity ${speaker.id}`, message, 'player');
    },

    /**
     * Perform attack action.
     * @param {Entity} attacker - Attacking entity
     * @param {Entity} target - Target entity
     */
    performAttack: async function (attacker, target, options = {}) {
      const combatActive = this.stateManager.get('combatActive');
      if (combatActive && this.turnManagementSystem) {
        if (!this.turnManagementSystem.isEntityTurn(attacker)) {
          console.warn('Not your turn!', { attackerId: attacker?.id, currentTurn: this.turnManagementSystem?.getCurrentTurnEntity?.()?.id });
          return;
        }
      }

      const encounterId = this.stateManager.get('encounterId');
      if (!encounterId) {
        console.info('Attack skipped; no active encounter id.');
        return;
      }

      const payload = {
        encounterId,
        ...(this.stateManager.get('mapId') ? { mapId: this.stateManager.get('mapId') } : {}),
        attackerId: this.resolveEncounterParticipantReference(attacker),
        targetId: this.resolveEncounterParticipantReference(target),
        action: 'attack',
        weaponId: options.weaponId || null,
        weaponName: options.weaponName || null,
      };

      try {
        const serverState = await combatApi.performAttack(payload);
        if (!serverState) {
          console.error('Attack returned no state; keeping current client view.');
          this.notifyServerUnavailable();
          return;
        }

        if (serverState.encounter_id) {
          this.stateManager.set('encounterId', serverState.encounter_id);
        }
        this.cacheEncounterServerState(serverState);

        if (typeof this.turnManagementSystem.hydrateFromServer === 'function') {
          this.stateManager.set('serverCombatMode', true);
          this.turnManagementSystem.hydrateFromServer(serverState);
          this.syncSelectedToCurrentTurn();
        }

        const actionResult = serverState.action_result || {};
        const projectedResult = {
          result: actionResult.result || actionResult.outcome || (actionResult.hit ? AttackResult.HIT : AttackResult.MISS),
          attackRoll: actionResult.attack_roll,
          attackTotal: actionResult.attack_total,
          damage: Number(actionResult.damage || 0),
          applyDamage: false
        };

        if (this.combatSystem && attacker && target) {
          this.combatSystem.makeAttack(attacker, target, projectedResult);
        }
        const attackerName = attacker?.getComponent?.('IdentityComponent')?.name || 'Attacker';
        const targetName = target?.getComponent?.('IdentityComponent')?.name || 'target';
        const weaponName = actionResult.weapon_name || options.weaponName || 'weapon';
        const hit = Boolean(actionResult.hit);
        const damage = Number(actionResult.damage || 0);
        this.uiManager?.appendChatLine(
          'System',
          hit
            ? `${attackerName} attacks ${targetName} with ${weaponName} for ${damage} damage.`
            : `${attackerName} attacks ${targetName} with ${weaponName} but misses.`,
          'system'
        );
        return true;
      } catch (err) {
        console.error('Attack via API failed; client will not fall back.', err);
        this.notifyServerUnavailable();
        return false;
      }
    },

    /**
     * Get all hostile, alive targets for an entity, sorted by distance.
     * @param {Entity} actor
     * @returns {Array<{target: Entity, distance: number}>}
     */
    getHostileTargets: function (actor) {
      const actorCombat = actor.getComponent('CombatComponent');
      const actorPos = actor.getComponent('PositionComponent');
      if (!actorCombat || !actorPos) {
        return [];
      }

      const candidates = this.entityManager.getEntitiesWith('CombatComponent', 'StatsComponent', 'PositionComponent');
      const hostileTargets = [];

      candidates.forEach((candidate) => {
        if (candidate.id === actor.id) {
          return;
        }

        const targetCombat = candidate.getComponent('CombatComponent');
        const targetStats = candidate.getComponent('StatsComponent');
        const targetPos = candidate.getComponent('PositionComponent');

        if (!targetCombat || !targetPos || !targetStats?.isAlive()) {
          return;
        }

        if (!actorCombat.isHostileTo(targetCombat)) {
          return;
        }

        const distance = this.movementSystem.hexDistance(actorPos.q, actorPos.r, targetPos.q, targetPos.r);
        if (!this.hasLineOfSight(actorPos.q, actorPos.r, targetPos.q, targetPos.r)) {
          return;
        }
        hostileTargets.push({ target: candidate, distance });
      });

      hostileTargets.sort((a, b) => a.distance - b.distance);
      return hostileTargets;
    },

    
    /**
     * Callback when attack is performed.
     * @param {Object} attackData - Attack data
     */
    onAttackPerformed: function (attackData) {
      const attackerName = attackData.attacker.getComponent('IdentityComponent')?.name || 'Attacker';
      const targetName = attackData.target.getComponent('IdentityComponent')?.name || 'Target';
      
      let message = `${attackerName} attacks ${targetName}: `;
      
      if (attackData.result === AttackResult.CRITICAL_HIT) {
        message += `💥 CRITICAL HIT! `;
      } else if (attackData.result === AttackResult.HIT) {
        message += `✓ Hit! `;
      } else if (attackData.result === AttackResult.MISS) {
        message += `✗ Miss! `;
      } else if (attackData.result === AttackResult.CRITICAL_MISS) {
        message += `❌ Critical Miss! `;
      }
      
      if (attackData.damage > 0) {
        message += `${attackData.damage} damage`;
      }
      
      console.log(message);
      
      // Could add floating damage numbers or attack animations here
    },
    
    /**
     * Callback when damage is dealt.
     * @param {Object} damageData - Damage data
     */
    onDamageDealt: function (damageData) {
      const targetName = damageData.target.getComponent('IdentityComponent')?.name || 'Target';
      
      console.log(`${targetName}: ${damageData.remainingHp}/${damageData.maxHp} HP`);
      
      if (damageData.defeated) {
        console.log(`${targetName} has been defeated!`);
        
        // Update sprite to show defeated state (could add death animation)
        const render = damageData.target.getComponent('RenderComponent');
        if (render && render.sprite) {
          render.sprite.alpha = 0.5; // Make semi-transparent
        }
      }
    },

    /**
     * Select the current turn entity (player) after a server hydration so buttons work.
     */
    syncSelectedToCurrentTurn: function () {
      const current = this.turnManagementSystem?.getCurrentTurnEntity?.();
      if (current) {
        const combat = current.getComponent('CombatComponent');
        if (combat && combat.isPlayerTeam && combat.isPlayerTeam()) {
          this.selectEntity(current);
          return;
        }
      }
      // If no player current, clear selection.
      this.deselectEntity();
    },

    /**
     * Load game assets.
     */
    loadAssets: async function (assetList) {
      if (this.stateManager && this.stateManager.get('assetsLoaded')) return;
      
      console.log('Loading assets...');
      
      try {
          this.syncSelectedToCurrentTurn();
        for (const asset of assetList) {
          await PIXI.Assets.load(asset);
        }
        if (this.stateManager) {
          this.stateManager.set('assetsLoaded', true);
        }
        console.log('Assets loaded successfully');
      } catch (error) {
        console.error('Error loading assets:', error);
      }
    },

    /**
     * Setup control handlers.
     */
    setupControls: function () {
      const self = this;

      // Helper to track event listeners for cleanup
      const addTrackedListener = (element, event, handler) => {
        if (element) {
          element.addEventListener(event, handler);
          self.eventListeners.push({ element, event, handler });
        }
      };

      // Grid size selector
      const gridSizeSelect = document.getElementById('grid-size');
      addTrackedListener(gridSizeSelect, 'change', function (e) {
        const size = e.target.value;
        switch (size) {
          case 'small':
            self.config.gridWidth = 10;
            self.config.gridHeight = 10;
            break;
          case 'medium':
            self.config.gridWidth = 20;
            self.config.gridHeight = 20;
            break;
          case 'large':
            self.config.gridWidth = 40;
            self.config.gridHeight = 40;
            break;
        }
        self.generateHexGrid();
      });

      // Hex size slider
      const hexSizeSlider = document.getElementById('hex-size');
      addTrackedListener(hexSizeSlider, 'input', function (e) {
        self.config.hexSize = parseInt(e.target.value);
        const hexSizeValue = document.getElementById('hex-size-value');
        if (hexSizeValue) {
          hexSizeValue.textContent = self.config.hexSize + 'px';
        }
        self.generateHexGrid();
      });

      // Toggle coordinates
      const toggleCoords = document.getElementById('toggle-coordinates');
      addTrackedListener(toggleCoords, 'click', function () {
        const current = self.stateManager.get('showCoordinates');
        self.stateManager.set('showCoordinates', !current);
        self.generateHexGrid();
      });

      // Toggle grid lines
      const toggleGrid = document.getElementById('toggle-grid');
      addTrackedListener(toggleGrid, 'click', function () {
        const current = self.stateManager.get('showGrid');
        const newValue = !current;
        self.stateManager.set('showGrid', newValue);
      });

      // Toggle fog of war
      const toggleFog = document.getElementById('toggle-fog');
      addTrackedListener(toggleFog, 'click', function () {
        const current = self.stateManager.get('showFog');
        const next = !current;
        self.stateManager.set('showFog', next);
        this.textContent = next ? 'Hide Fog of War' : 'Show Fog of War';
      });
      if (toggleFog) {
        toggleFog.textContent = self.stateManager.get('showFog') ? 'Hide Fog of War' : 'Show Fog of War';
      }

      // Reset view
      const resetView = document.getElementById('reset-view');
      addTrackedListener(resetView, 'click', function () {
        self.setWorldScale(1);
        self.setWorldPosition(self.app.screen.width / 2, self.app.screen.height / 2);
        self.uiManager.updateZoomLevel(1);
      });

      // Deselect entity button
      const deselectBtn = document.getElementById('deselect-entity');
      addTrackedListener(deselectBtn, 'click', function () {
        self.deselectEntity();
      });

      const handleWindowResize = () => self.scheduleMapViewportResize();
      addTrackedListener(window, 'resize', handleWindowResize);
      if (window.visualViewport) {
        addTrackedListener(window.visualViewport, 'resize', handleWindowResize);
      }
      
      // Combat controls
      const startCombatBtn = document.getElementById('start-combat');
      addTrackedListener(startCombatBtn, 'click', function () {
        self.startCombat({ startMode: 'manual', requireHostiles: true, reason: 'ui-start-combat' });
      });
      
      const actionMoveBtn = document.getElementById('action-move');
      addTrackedListener(actionMoveBtn, 'click', function () {
        if (this.disabled || this.classList.contains('btn-disabled')) {
          return;
        }

        const selected = self.stateManager.get('selectedEntity');
        const current = self.turnManagementSystem?.getCurrentTurnEntity?.();
        const actor = selected || current || self.findLaunchPlayerEntity?.();
        if (!actor) {
          console.warn('No actor available to move');
          return;
        }

        self.stateManager.set('actionMode', 'move');
        const actions = actor.getComponent('ActionsComponent');
        const movement = actor.getComponent('MovementComponent');
        const combat = actor.getComponent('CombatComponent');
        const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');

        if (actor !== selected) {
          self.stateManager.set('selectedEntity', actor);
          self.uiManager.showEntityInfo(actor);
        }

        console.info('UI: Navigate button clicked', {
          actorId: actor.id,
          actionsRemaining: actions?.actionsRemaining,
          movementRemaining: movement?.movementRemaining
        });

        self.hideAttackTargets?.();
        self.showMovementRange(actor);
        self.uiManager.updateActionMode('move', {
          canAct: actions ? actions.actionsRemaining > 0 : false,
          canInteract: actions ? actions.actionsRemaining > 0 : false,
          moveLeft: movement ? movement.movementRemaining : 0,
          isPlayersTurn
        });
        self.uiManager?.appendChatLine('System', 'Navigate selected. Choose a destination hex.', 'system');
      });

      const actionAttackBtn = document.getElementById('action-attack');
      addTrackedListener(actionAttackBtn, 'click', function () {
        if (this.disabled || this.classList.contains('btn-disabled')) {
          return;
        }

        const selected = self.stateManager.get('selectedEntity');
        const current = self.turnManagementSystem?.getCurrentTurnEntity?.();
        const actor = selected || current || self.findLaunchPlayerEntity?.();
        if (!actor) {
          console.warn('No actor available to attack');
          return;
        }

        self.stateManager.set('actionMode', 'attack');
        const actions = actor.getComponent('ActionsComponent');
        const movement = actor.getComponent('MovementComponent');
        const combat = actor.getComponent('CombatComponent');
        const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');

        console.info('UI: Attack button clicked', {
          actorId: actor.id,
          actionsRemaining: actions?.actionsRemaining,
          movementRemaining: movement?.movementRemaining
        });

        self.hideMovementRange();
        self.showAttackTargets?.(actor);
        self.uiManager.updateActionMode('attack', {
          canAct: actions ? actions.actionsRemaining > 0 : false,
          canInteract: actions ? actions.actionsRemaining > 0 : false,
          moveLeft: movement ? movement.movementRemaining : 0,
          isPlayersTurn
        });
        self.uiManager?.appendChatLine('System', 'Attack selected. Choose a target.', 'system');
      });

      const actionInteractBtn = document.getElementById('action-interact');
      addTrackedListener(actionInteractBtn, 'click', async function () {
        if (this.disabled || this.classList.contains('btn-disabled')) {
          return;
        }

        const selected = self.stateManager.get('selectedEntity');
        const current = self.turnManagementSystem?.getCurrentTurnEntity?.();
        const actor = selected || current || self.findLaunchPlayerEntity?.();
        if (!actor) {
          console.warn('No actor available to interact');
          return;
        }

        self.stateManager.set('actionMode', 'search');
        const actions = actor.getComponent('ActionsComponent');
        const movement = actor.getComponent('MovementComponent');
        const combat = actor.getComponent('CombatComponent');
        const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');

        if (actor !== selected) {
          self.stateManager.set('selectedEntity', actor);
          self.uiManager.showEntityInfo(actor);
        }

        self.hideMovementRange();
        self.hideAttackTargets();
        if (self.uiManager) {
          self.uiManager.activeActionRailCategory = 'search';
          self.uiManager.refreshActionRail();
        }
        self.uiManager.updateActionMode('search', {
          canAct: actions ? actions.actionsRemaining > 0 : false,
          canInteract: actions ? actions.actionsRemaining > 0 : false,
          moveLeft: movement ? movement.movementRemaining : 0,
          isPlayersTurn
        });
        await self.uiManager?.executeDirectSearch(this);
      });

      const actionSearchBtn = document.getElementById('action-search');
      addTrackedListener(actionSearchBtn, 'click', async function () {
        if (this.disabled || this.classList.contains('btn-disabled')) {
          return;
        }

        const selected = self.stateManager.get('selectedEntity');
        const current = self.turnManagementSystem?.getCurrentTurnEntity?.();
        const actor = selected || current || self.findLaunchPlayerEntity?.();
        if (!actor) {
          console.warn('No actor available to search');
          return;
        }

        self.stateManager.set('actionMode', 'search');
        const actions = actor.getComponent('ActionsComponent');
        const movement = actor.getComponent('MovementComponent');
        const combat = actor.getComponent('CombatComponent');
        const isPlayersTurn = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');

        if (actor !== selected) {
          self.stateManager.set('selectedEntity', actor);
          self.uiManager.showEntityInfo(actor);
        }

        self.hideMovementRange();
        self.hideAttackTargets();
        if (self.uiManager) {
          self.uiManager.activeActionRailCategory = 'search';
          self.uiManager.refreshActionRail();
        }
        self.uiManager.updateActionMode('search', {
          canAct: actions ? actions.actionsRemaining > 0 : false,
          canInteract: actions ? actions.actionsRemaining > 0 : false,
          moveLeft: movement ? movement.movementRemaining : 0,
          isPlayersTurn
        });
        await self.uiManager?.executeDirectSearch(this);
      });

      const actionTalkBtn = document.getElementById('action-talk');
      addTrackedListener(actionTalkBtn, 'click', function () {
        if (this.disabled || this.classList.contains('btn-disabled')) {
          return;
        }

        const selected = self.stateManager.get('selectedEntity');
        const current = self.turnManagementSystem?.getCurrentTurnEntity?.();
        const actor = selected || current;
        if (!actor) {
          return;
        }

        const message = window.prompt('What does your character say?', '');
        if (!message || !message.trim()) {
          return;
        }

        self.performTalk(actor, message.trim());
      });

      const endTurnBtn = document.getElementById('end-turn');
      addTrackedListener(endTurnBtn, 'click', function () {
        if (this.disabled || this.classList.contains('btn-disabled')) {
          return;
        }

        self.endTurn();
      });
      
      const endCombatBtn = document.getElementById('end-combat');
      addTrackedListener(endCombatBtn, 'click', function () {
        self.endCombat();
      });
    },

    /**
     * Setup pan and zoom interaction.
     */
    setupInteraction: function () {
      const self = this;
      let isDragging = false;
      let dragStart = { x: 0, y: 0 };

      const addTrackedStageListener = (event, handler) => {
        this.app.stage.on(event, handler);
        this.stageListeners.push({ event, handler });
      };

      // Pan functionality
      addTrackedStageListener('pointerdown', function (e) {
        isDragging = true;
        dragStart = { x: e.data.global.x, y: e.data.global.y };
      });

      addTrackedStageListener('pointerup', function () {
        isDragging = false;
      });

      addTrackedStageListener('pointerupoutside', function () {
        isDragging = false;
      });

      addTrackedStageListener('pointermove', function (e) {
        if (isDragging) {
          const dx = e.data.global.x - dragStart.x;
          const dy = e.data.global.y - dragStart.y;

          const nextX = self.hexContainer.x + dx;
          const nextY = self.hexContainer.y + dy;
          self.setWorldPosition(nextX, nextY);
          
          dragStart = { x: e.data.global.x, y: e.data.global.y };
        }
      });

      // Zoom functionality
      const wheelHandler = function (e) {
        e.preventDefault();
        
        const delta = e.deltaY < 0 ? 1.1 : 0.9;
        const newScale = self.hexContainer.scale.x * delta;
        
        // Limit zoom using config values
        if (newScale > self.config.minZoom && newScale < self.config.maxZoom) {
          self.setWorldScale(newScale);
          
          self.uiManager.updateZoomLevel(newScale);
        }
      };
      
      this.app.view.addEventListener('wheel', wheelHandler);
      this.eventListeners.push({ element: this.app.view, event: 'wheel', handler: wheelHandler });

      const leaveHandler = function () {
        isDragging = false;
        self.clearCrowdedHexHoverState();
      };

      this.app.view.addEventListener('mouseleave', leaveHandler);
      this.eventListeners.push({ element: this.app.view, event: 'mouseleave', handler: leaveHandler });
    },

    /**
     * Find a rendered hex by axial coordinates.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @returns {PIXI.Graphics|null}
     */
    findHexByCoords: function (q, r) {
      const matchingHex = this.hexContainer.children.find((child) => {
        if (!child.hexData) {
          return false;
        }
        return child.hexData.q === q && child.hexData.r === r;
      });

      return matchingHex || null;
    },

    /**
     * Draw a hex with provided style.
     * @param {PIXI.Graphics} hex - Hex graphic
     * @param {number} fillColor - Fill color
     * @param {number} lineWidth - Border width
     * @param {number} lineColor - Border color
     * @param {number} alpha - Fill alpha
     */
    drawHexStyle: function (hex, fillColor, lineWidth, lineColor, alpha = 1) {
      hex.clear();
      hex.beginFill(fillColor, alpha);
      hex.lineStyle(lineWidth, lineColor, 1);

      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = this.config.hexSize * Math.cos(angle);
        const y = this.config.hexSize * Math.sin(angle);

        if (i === 0) {
          hex.moveTo(x, y);
        } else {
          hex.lineTo(x, y);
        }
      }
      hex.closePath();
      hex.endFill();
    },

    /**
     * Draw a hex with a repeating texture fill.
     * @param {PIXI.Graphics} hex - Hex graphic
     * @param {PIXI.Texture} texture - Texture to fill with (should be repeat-wrapped)
     * @param {number} lineWidth - Border width
     * @param {number} lineColor - Border color
     * @param {number} alpha - Fill alpha
     */
    drawHexTexture: function (hex, texture, lineWidth, lineColor, alpha = 1) {
      if (!texture) {
        this.drawHexStyle(hex, 0x2d4b36, lineWidth, lineColor, alpha);
        return;
      }

      hex.clear();

      // Scale the pattern relative to the current hex size.
      const matrix = new PIXI.Matrix();
      const scale = Math.max(0.5, Math.min(2.0, this.config.hexSize / 32));
      matrix.scale(scale, scale);

      hex.beginTextureFill({ texture, matrix, alpha });
      hex.lineStyle(lineWidth, lineColor, 1);

      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = this.config.hexSize * Math.cos(angle);
        const y = this.config.hexSize * Math.sin(angle);

        if (i === 0) {
          hex.moveTo(x, y);
        } else {
          hex.lineTo(x, y);
        }
      }
      hex.closePath();
      hex.endFill();
    },

    /**
     * Return a cached procedural texture for a terrain key.
     * @param {string} key - 'floor' | 'wall' | 'wooden_floor' | 'stone_floor'
     * @returns {PIXI.Texture|null}
     */
    getTileTexture: function (key) {
      if (typeof PIXI === 'undefined') {
        return null;
      }

      if (!this.tileTextures || typeof this.tileTextures !== 'object') {
        this.tileTextures = {};
      }

      if (this.tileTextures[key]) {
        return this.tileTextures[key];
      }

      const canvas = this.generateTileCanvas(key, 64);
      if (!canvas) {
        return null;
      }

      const texture = PIXI.Texture.from(canvas);
      if (texture?.baseTexture && PIXI.WRAP_MODES) {
        texture.baseTexture.wrapMode = PIXI.WRAP_MODES.REPEAT;
      }

      this.tileTextures[key] = texture;
      return texture;
    },

    /**
     * Procedurally generate a small repeating canvas tile.
     * Uses existing palette values already present in hex styling.
     * @param {string} key - 'floor' | 'wall'
     * @param {number} size - Canvas size
     * @returns {HTMLCanvasElement|null}
     */
    generateTileCanvas: function (key, size = 64) {
      if (typeof document === 'undefined') {
        return null;
      }

      const canvas = document.createElement('canvas');
      canvas.width = size;
      canvas.height = size;
      const ctx = canvas.getContext('2d');
      if (!ctx) {
        return null;
      }

      const fill = (hex, alpha = 1) => {
        const value = Number(hex) >>> 0;
        const r = (value >> 16) & 0xff;
        const g = (value >> 8) & 0xff;
        const b = value & 0xff;
        ctx.fillStyle = `rgba(${r}, ${g}, ${b}, ${alpha})`;
      };

      // Deterministic pseudo-random generator (xorshift32) for stable patterns.
      let seed = 0;
      const seedString = `${key}:${size}`;
      for (let i = 0; i < seedString.length; i++) {
        seed = ((seed << 5) - seed + seedString.charCodeAt(i)) | 0;
      }
      const rand = () => {
        seed ^= seed << 13;
        seed ^= seed >> 17;
        seed ^= seed << 5;
        return ((seed >>> 0) % 10000) / 10000;
      };

      if (key === 'floor') {
        // Base: active room floor palette.
        fill(0x2d4b36, 1);
        ctx.fillRect(0, 0, size, size);

        // Subtle plank lines.
        fill(0x4d7a5b, 0.22);
        for (let x = 0; x < size; x += 8) {
          ctx.fillRect(x + 1, 0, 1, size);
        }

        // Light noise speckles.
        fill(0x4d7a5b, 0.18);
        for (let i = 0; i < 120; i++) {
          const x = Math.floor(rand() * size);
          const y = Math.floor(rand() * size);
          ctx.fillRect(x, y, 1, 1);
        }

        return canvas;
      }

      if (key === 'wooden_floor') {
        // Warm tavern wood planks.
        fill(0x5c3d1e, 1);
        ctx.fillRect(0, 0, size, size);

        // Wood grain planks.
        fill(0x7a5325, 0.35);
        for (let x = 0; x < size; x += 10) {
          ctx.fillRect(x, 0, 1, size);
        }

        // Grain streaks.
        fill(0x8b6914, 0.18);
        for (let i = 0; i < 80; i++) {
          const x = Math.floor(rand() * size);
          const y = Math.floor(rand() * size);
          ctx.fillRect(x, y, Math.floor(rand() * 6) + 2, 1);
        }

        // Knots.
        fill(0x3e2007, 0.4);
        for (let i = 0; i < 4; i++) {
          const cx = Math.floor(rand() * size);
          const cy = Math.floor(rand() * size);
          ctx.beginPath();
          ctx.arc(cx, cy, 2, 0, Math.PI * 2);
          ctx.fill();
        }

        return canvas;
      }

      if (key === 'stone_floor') {
        // Dungeon stone tile.
        fill(0x3a3a3a, 1);
        ctx.fillRect(0, 0, size, size);

        // Stone tile grid.
        fill(0x555555, 0.4);
        const tileSize = 16;
        for (let y = 0; y < size; y += tileSize) {
          for (let x = 0; x < size; x += tileSize) {
            const w = tileSize - 2 - Math.floor(rand() * 2);
            const h = tileSize - 2 - Math.floor(rand() * 2);
            ctx.fillRect(x + 1, y + 1, w, h);
          }
        }

        // Cracks.
        fill(0x2a2a2a, 0.3);
        for (let i = 0; i < 6; i++) {
          const x = Math.floor(rand() * size);
          const y = Math.floor(rand() * size);
          ctx.fillRect(x, y, 1, Math.floor(rand() * 8) + 2);
        }

        return canvas;
      }

      if (key === 'wall') {
        // Base: outside/neutral palette already used.
        fill(0x2d3748, 1);
        ctx.fillRect(0, 0, size, size);

        // Stone blocks.
        fill(0x4a5568, 0.42);
        const blockH = 10;
        const blockW = 14;
        for (let y = 0; y < size + blockH; y += blockH) {
          const offset = (Math.floor(y / blockH) % 2) * Math.floor(blockW / 2);
          for (let x = -offset; x < size + blockW; x += blockW) {
            const w = blockW - 2 - Math.floor(rand() * 3);
            const h = blockH - 2 - Math.floor(rand() * 3);
            ctx.fillRect(x + 1, y + 1, w, h);
          }
        }

        // Mortar lines.
        fill(0x4a5568, 0.25);
        for (let i = 0; i < 10; i++) {
          const y = Math.floor(rand() * size);
          ctx.fillRect(0, y, size, 1);
        }

        return canvas;
      }

      return null;
    },

    /**
     * Resolve a terrain texture key for visuals / UI labels.
     * Uses room-level terrain data when available for scene-appropriate tiles.
     * @param {{movable: boolean, passable: boolean, isWall?: boolean}|null} obstacleProfile
     * @param {boolean} inActiveRoom
     * @returns {'floor'|'wooden_floor'|'stone_floor'|'wall'|'outside'}
     */
    resolveTerrainKey: function (obstacleProfile, inActiveRoom) {
      if (obstacleProfile?.isWall && !obstacleProfile.passable && !obstacleProfile.movable) {
        return 'wall';
      }
      if (!inActiveRoom) {
        return 'outside';
      }
      // Use room terrain type to pick a scene-appropriate floor texture.
      const room = this.getActiveRoomData();
      const terrainValues = Array.isArray(room?.terrain)
        ? room.terrain
        : (room?.terrain?.type ? [room.terrain.type] : []);
      const terrainType = terrainValues.map((value) => String(value || '').toLowerCase()).join(' ');
      if (terrainType.includes('wood') || terrainType.includes('tavern') || terrainType.includes('plank')) {
        return 'wooden_floor';
      }
      if (terrainType.includes('stone') || terrainType.includes('dungeon') || terrainType.includes('cave')) {
        return 'stone_floor';
      }
      return 'floor';
    },

    /**
     * Check whether a hex coordinate belongs to the active room.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @returns {boolean}
     */
    isHexInActiveRoom: function (q, r) {
      const room = this.getActiveRoomData();
      if (!room || !Array.isArray(room.hexes)) {
        return false;
      }
      return room.hexes.some((roomHex) => roomHex.q === q && roomHex.r === r);
    },

    /**
     * Reset hex appearance based on active room membership.
     * @param {PIXI.Graphics} hex - Hex graphic
     */
    resetHexAppearance: function (hex) {
      if (!hex?.hexData) {
        return;
      }

      const { q, r } = hex.hexData;
      const obstacleProfile = this.getObstacleMobilityAtHex(q, r);

      if (obstacleProfile) {
        if (obstacleProfile.isWall && !obstacleProfile.passable && !obstacleProfile.movable) {
          // Fixed impassable obstacle: treat as a wall tile.
          this.drawHexTexture(hex, this.getTileTexture('wall'), 2, 0x8b3a3a, 0.95);
          return;
        }

        if (!obstacleProfile.passable && obstacleProfile.movable) {
          const inActiveRoom = this.isHexInActiveRoom(q, r);
          const terrainKey = this.resolveTerrainKey(obstacleProfile, inActiveRoom);
          const terrainTexture = this.getTileTexture(terrainKey);
          if (terrainTexture) {
            this.drawHexTexture(hex, terrainTexture, 2, 0xb7791f, 1);
          } else {
            this.drawHexStyle(hex, 0x7a5325, 2, 0xb7791f, 0.95);
          }
          return;
        }

        if (obstacleProfile.passable && obstacleProfile.movable) {
          this.drawHexStyle(hex, 0x2d5170, 2, 0x4299e1, 0.95);
          return;
        }

        const inActiveRoom = this.isHexInActiveRoom(q, r);
        const terrainKey = this.resolveTerrainKey(obstacleProfile, inActiveRoom);
        const terrainTexture = this.getTileTexture(terrainKey);
        const borderColors = {
          'wooden_floor': { fill: 0x5c3d1e, line: 0x7a5325 },
          'stone_floor': { fill: 0x3a3a3a, line: 0x555555 },
          'floor': { fill: 0x2d4b36, line: 0x4d7a5b },
          'outside': { fill: 0x2d3748, line: 0x4a5568 },
          'wall': { fill: 0x6b2f2f, line: 0x8b3a3a },
        };
        const colors = borderColors[terrainKey] || borderColors['floor'];
        if (terrainTexture) {
          this.drawHexTexture(hex, terrainTexture, 2, colors.line, 1);
        } else {
          this.drawHexStyle(hex, colors.fill, 2, colors.line, 1);
        }
        return;
      }

      if (this.isHexInActiveRoom(q, r)) {
        const terrainKey = this.resolveTerrainKey(null, true);
        const terrainTexture = this.getTileTexture(terrainKey);
        const borderColors = {
          'wooden_floor': { fill: 0x5c3d1e, line: 0x7a5325 },
          'stone_floor': { fill: 0x3a3a3a, line: 0x555555 },
          'floor': { fill: 0x2d4b36, line: 0x4d7a5b },
        };
        const colors = borderColors[terrainKey] || borderColors['floor'];
        if (terrainTexture) {
          this.drawHexTexture(hex, terrainTexture, 2, colors.line, 1);
        } else {
          this.drawHexStyle(hex, colors.fill, 2, colors.line, 1);
        }
      } else {
        this.drawHexStyle(hex, 0x2d3748, 1, 0x4a5568, 1);
      }
    },

    /**
     * Apply selected-hex visuals and state.
     * @param {PIXI.Graphics} hex - Hex graphic
     */
    setSelectedHex: function (hex) {
      if (!hex?.hexData) {
        return;
      }

      this.stateManager.set('selectedHex', hex);
      this.drawHexStyle(hex, 0x3b82f6, 3, 0x60a5fa, 1);

      const { q, r } = hex.hexData;
      this.uiManager.updateSelectedHex(q, r);
    },

    /**
     * Get currently active room payload.
     * @returns {Object|null}
     */
    getActiveRoomData: function () {
      const roomId = this.activeRoomId || this.resolveActiveRoomId?.() || null;
      if (!roomId) {
        return null;
      }

      const visualRoom = this.getVisualRooms()[roomId] || null;
      return visualRoom || null;
    },

    getActiveRoomHex: function (q, r) {
      const room = this.getActiveRoomData();
      if (!room || !Array.isArray(room.hexes)) {
        return null;
      }

      return room.hexes.find((candidate) => Number(candidate?.q) === q && Number(candidate?.r) === r) || null;
    },

    /**
     * Build a summary of named actors visibly present in the active room.
     * @returns {string}
     */
    buildActiveRoomOccupantSummary: function () {
      const roomId = this.activeRoomId || this.resolveActiveRoomId?.() || null;
      if (!roomId) {
        return '';
      }

      const groupedNames = { pc: [], npc: [], creature: [] };
      const seen = new Set();
      const pushGroupedName = (bucket, name) => {
        if (!bucket || !name) {
          return;
        }
        const dedupeKey = `${bucket}:${String(name).toLowerCase()}`;
        if (seen.has(dedupeKey)) {
          return;
        }
        seen.add(dedupeKey);
        groupedNames[bucket].push(name);
      };

      if (this.hasVisualOccupants?.()) {
        const occupants = this.getVisualOccupants().filter((occupant) => {
          if (String(occupant?.room_id || '') !== roomId) {
            return false;
          }
          return this.isVisualOccupantVisible?.(occupant);
        });
        occupants.forEach((occupant) => {
          const rawType = String(occupant?.occupant_type || '').toLowerCase();
          let bucket = '';
          if (rawType === 'player_character' || rawType === 'player' || rawType === 'pc') {
            bucket = 'pc';
          } else if (rawType === 'npc') {
            bucket = 'npc';
          } else if (rawType === 'creature') {
            bucket = 'creature';
          }

          const name = String(occupant?.label || occupant?.content_id || '').trim();
          pushGroupedName(bucket, name);
        });
      }

      const parts = [];
      if (groupedNames.pc.length) {
        parts.push(`Party present: ${groupedNames.pc.join(', ')}`);
      }
      if (groupedNames.npc.length) {
        parts.push(`NPCs present: ${groupedNames.npc.join(', ')}`);
      }
      if (groupedNames.creature.length) {
        parts.push(`Other creatures present: ${groupedNames.creature.join(', ')}`);
      }

      return parts.join('. ');
    },

    /**
     * Color room footprint for active room.
     */
    paintActiveRoom: function () {
      this.hexContainer.children.forEach((hex) => {
        if (!hex?.hexData) {
          return;
        }
        this.resetHexAppearance(hex);
      });

      // Always-on per-hex glyphs (entry/visibility/discovery/objects/elevation).
      this.renderHexAttributeIndicatorsForActiveRoom();
    },

    _ensureHexIndicatorLayer: function () {
      if (!this.propsContainer || !window.PIXI) {
        return null;
      }

      if (this._hexIndicatorLayer) {
        return this._hexIndicatorLayer;
      }

      const layer = new PIXI.Container();
      layer.name = 'hexIndicators';
      layer.eventMode = 'none';
      this.propsContainer.addChild(layer);
      this._hexIndicatorLayer = layer;
      return layer;
    },

    renderHexAttributeIndicatorsForActiveRoom: function () {
      const layer = this._ensureHexIndicatorLayer?.();
      if (!layer) {
        return;
      }

      const room = this.getActiveRoomData?.();
      if (!room || !Array.isArray(room.hexes)) {
        layer.removeChildren();
        return;
      }

      layer.removeChildren();

      const size = Number(this.config?.hexSize || 0) || 30;
      room.hexes.forEach((roomHex) => {
        const q = Number(roomHex?.q);
        const r = Number(roomHex?.r);
        if (!Number.isFinite(q) || !Number.isFinite(r)) {
          return;
        }

        const pos = this.axialToPixel(q, r, size);
        this._renderHexAttributeIndicatorsAt(layer, pos, size, roomHex);
      });
    },

    _renderHexAttributeIndicatorsAt: function (layer, pos, size, roomHex) {
      if (!layer || !pos || !window.PIXI || !roomHex) {
        return;
      }

      const isDiscovered = roomHex?.is_discovered !== false;
      const isVisible = roomHex?.is_visible !== false;
      const isEntry = roomHex?.is_entry === true;

      const objects = Array.isArray(roomHex?.objects) ? roomHex.objects : [];
      const objectCount = objects.length;

      const elev = Number(roomHex?.elevation_ft);
      const hasElevation = Number.isFinite(elev) && Math.abs(elev) >= 0.5;

      const alpha = !isDiscovered ? 0.55 : (isVisible ? 0.95 : 0.7);

      const root = new PIXI.Container();
      root.name = 'hexIndicator';
      root.x = pos.x;
      root.y = pos.y;
      root.eventMode = 'none';

      if (!isDiscovered) {
        const badge = new PIXI.Graphics();
        badge.beginFill(0x0b1020, 0.8);
        badge.lineStyle(1, 0x94a3b8, 0.35);
        badge.drawCircle(0, 0, Math.max(10, size * 0.18));
        badge.endFill();

        const text = new PIXI.Text('?', {
          fontFamily: 'Arial',
          fontSize: Math.max(12, size * 0.22),
          fill: 0xe2e8f0,
          fontWeight: 'bold',
        });
        text.anchor?.set?.(0.5);

        root.addChild(badge);
        root.addChild(text);
        layer.addChild(root);
        return;
      }

      if (!isVisible) {
        const g = new PIXI.Graphics();
        g.lineStyle(2, 0x94a3b8, 0.55 * alpha);
        g.drawCircle(-size * 0.48, -size * 0.48, Math.max(6, size * 0.11));
        root.addChild(g);
      }

      if (isEntry) {
        const g = new PIXI.Graphics();
        g.lineStyle(1, 0x0b1020, 0.55 * alpha);
        g.beginFill(0x22c55e, 0.9 * alpha);
        const tipY = -size * 0.18;
        const baseY = size * 0.14;
        const halfW = size * 0.16;
        g.drawPolygon([0, tipY, -halfW, baseY, halfW, baseY]);
        g.endFill();
        root.addChild(g);
      }

      if (objectCount > 0) {
        const label = objectCount > 9 ? '9+' : String(objectCount);
        const g = new PIXI.Graphics();
        g.beginFill(0xa855f7, 0.9 * alpha);
        g.lineStyle(1, 0x0b1020, 0.55 * alpha);
        g.drawCircle(size * 0.48, -size * 0.48, Math.max(8, size * 0.13));
        g.endFill();

        const text = new PIXI.Text(label, {
          fontFamily: 'Arial',
          fontSize: Math.max(10, size * 0.18),
          fill: 0x0b1020,
          fontWeight: 'bold',
        });
        text.anchor?.set?.(0.5);
        text.x = size * 0.48;
        text.y = -size * 0.48;

        root.addChild(g);
        root.addChild(text);
      }

      if (hasElevation) {
        const sign = elev > 0 ? '+' : '';
        const text = new PIXI.Text(`${sign}${Math.round(elev)}ft`, {
          fontFamily: 'Arial',
          fontSize: Math.max(9, size * 0.16),
          fill: 0xe2e8f0,
          fontWeight: 'bold',
        });
        text.anchor?.set?.(0, 1);
        text.x = -size * 0.58;
        text.y = size * 0.58;
        text.alpha = 0.95 * alpha;
        root.addChild(text);
      }

      layer.addChild(root);
    },

    /**
     * Render active-room entities from dungeon payload.
     */
    renderActiveRoomEntities: function () {
      if (!this.entityManager) {
        return;
      }

      this.clearEntities();
      const entities = Array.isArray(this.dungeonData?.entities) ? this.dungeonData.entities : [];

      entities.forEach((entity) => {
        const placement = entity?.placement;
        if (!placement || placement.room_id !== this.activeRoomId || !placement.hex) {
          return;
        }

        const q = Number(placement.hex.q);
        const r = Number(placement.hex.r);
        if (!Number.isFinite(q) || !Number.isFinite(r)) {
          return;
        }

        const rawType = entity?.entity_type ? String(entity.entity_type).toLowerCase() : '';
        let entityType = EntityType.OBSTACLE;
        if (rawType === 'creature') {
          entityType = EntityType.CREATURE;
        } else if (rawType === 'player_character' || rawType === 'player') {
          entityType = EntityType.PLAYER_CHARACTER;
        } else if (rawType === 'npc') {
          entityType = EntityType.NPC;
        } else if (rawType === 'item') {
          entityType = EntityType.ITEM;
        }

        const metadata = entity?.state?.metadata || {};
        const contentId = entity?.entity_ref?.content_id;
        const objectDefinition = this.getObjectDefinition(contentId);
        const portraitUrl = metadata.portrait_url || metadata.portrait || null;
        const metadataSpriteId = String(metadata.sprite_id || '').trim() || null;
        const launchCharacterId = Number(this.launchContext?.character_id || 0);
        const entityCharacterId = Number(metadata.character_id || entity?.character_id || 0);
        const entityName = metadata.display_name || metadata.name || entity?.display_name ||
          objectDefinition?.label || (contentId ? String(contentId).replace(/[_-]+/g, ' ') : String(entity.entity_type || 'entity'));

        const options = {
          team: metadata.team,
          stats: metadata.stats || {},
          movementSpeed: metadata.movement_speed,
          actionsPerTurn: metadata.actions_per_turn,
          initiativeBonus: metadata.initiative_bonus,
          orientation: placement.orientation || metadata.orientation || 'n',
          objectCategory: objectDefinition?.category || null,
          objectColor: objectDefinition?.visual?.color || null
        };

        const objectDefinitionSpriteId = String(objectDefinition?.visual?.sprite_id || '').trim() || null;
        const portraitSpriteId = contentId ? `portrait_${String(contentId)}` : null;
        const resolvedSpriteId = metadataSpriteId || objectDefinitionSpriteId || (portraitUrl ? portraitSpriteId : null);

        if (contentId && resolvedSpriteId) {
          if (!this.dungeonData.object_definitions || typeof this.dungeonData.object_definitions !== 'object') {
            this.dungeonData.object_definitions = {};
          }

          const existingDef = this.dungeonData.object_definitions[contentId] || {};
          const existingVisual = existingDef.visual && typeof existingDef.visual === 'object' ? existingDef.visual : {};

          this.dungeonData.object_definitions[contentId] = {
            ...existingDef,
            object_id: existingDef.object_id || contentId,
            label: existingDef.label || entityName,
            category: existingDef.category || options.objectCategory || 'creature',
            visual: {
              ...existingVisual,
              sprite_id: resolvedSpriteId
            }
          };
        }

        if (portraitUrl && resolvedSpriteId) {
          this.spriteService.preloadUrl(resolvedSpriteId, portraitUrl);
        }

        if ((entityType === EntityType.CREATURE || entityType === EntityType.NPC || entityType === EntityType.PLAYER_CHARACTER)
          && !options.objectCategory) {
          options.objectCategory = 'creature';
        }

        const created = this.createEntityObject(q, r, entityType, entityName, resolvedSpriteId, options);
        if (created) {
          created.dcEntityRef = entity?.instance_id || entity?.entity_ref?.content_id || null;
          created.dcContentId = contentId || null;
          created.dcCharacterId = Number(metadata.character_id || entity?.character_id || 0) || null;
          created.dcStatePayload = entity?.state || null;
        }
      });

      const resolvedLaunchCharacterId = Number(this.launchContext?.character_id || 0);
      const playerEntitySummary = this.entityManager.getEntitiesWith('IdentityComponent', 'PositionComponent')
        .filter((entity) => entity?.getComponent?.('IdentityComponent')?.entityType === EntityType.PLAYER_CHARACTER)
        .map((entity) => {
          const position = entity.getComponent('PositionComponent');
          const identity = entity.getComponent('IdentityComponent');
          return {
            entityId: entity.id,
            name: identity?.name || entity.name || null,
            dcCharacterId: entity.dcCharacterId || null,
            dcEntityRef: entity.dcEntityRef || null,
            roomId: position?.roomId || entity?.dcStatePayload?.placement?.room_id || null,
            q: position?.q ?? null,
            r: position?.r ?? null,
          };
        });
      console.log('HexMap Init - Player Entity Resolution:', {
        launchCharacterId: resolvedLaunchCharacterId || null,
        launchInstanceId: this.launchCharacter?.instance_id || this.launchCharacter?.instanceId || null,
        playerEntities: playerEntitySummary,
      });

      this.uiManager?.loadRoomPortraitsPanel?.(this.activeRoomId);

      // Auto-enter initiative only once per campaign-backed encounter context.
      const shouldAutoStart = this.turnManagementSystem &&
        this.canUseServerCombatApi() &&
        this.resolveCampaignId() &&
        !this.stateManager.get('encounterId') &&
        !this.stateManager.get('combatActive');

      if (shouldAutoStart) {
        this.startCombat({ startMode: 'auto', requireHostiles: true, reason: 'active-room-render' });
      }

      // Resolve generated sprite images for all object definitions in view.
      this.spriteService.resolveAndApply(
        this.entityManager,
        this.renderSystem,
        this.dungeonData,
        this.activeRoomId,
        this.resolveCampaignId()
      );
    },

    /**
     * Resolve object definition by content ID.
     * @param {string} contentId - Object content ID
     * @returns {Object|null}
     */
    getObjectDefinition: function (contentId) {
      if (!contentId) {
        return null;
      }

      const definitions = this.getPresentationObjectDefinitions();
      if (!definitions || typeof definitions !== 'object') {
        return null;
      }

      return definitions[contentId] || null;
    },

    buildObstacleMobilityProfile: function (objectDefinition, metadata = {}, contentId = '') {
      const definitionMovement = objectDefinition?.movement || {};
      const normalizedContentId = String(contentId || '').toLowerCase();
      const metadataBlocksMovement = (typeof metadata.blocks_movement === 'boolean') ? metadata.blocks_movement : null;
      const definitionBlocksMovement = (typeof definitionMovement.blocks_movement === 'boolean')
        ? definitionMovement.blocks_movement
        : ((typeof objectDefinition?.blocks_movement === 'boolean') ? objectDefinition.blocks_movement : null);
      const movable = (typeof metadata.movable === 'boolean') ? metadata.movable : Boolean(objectDefinition?.movable);
      const passable = (typeof metadata.passable === 'boolean')
        ? metadata.passable
        : (metadataBlocksMovement !== null)
          ? !metadataBlocksMovement
          : (typeof definitionMovement.passable === 'boolean')
            ? definitionMovement.passable
            : (definitionBlocksMovement === true ? false : Boolean(definitionMovement.passable));
      const stackable = (typeof metadata.stackable === 'boolean') ? metadata.stackable : Boolean(objectDefinition?.stackable);
      const indicatorValues = [
        metadata.fixture_type,
        metadata.obstacle_type,
        metadata.category,
        metadata.type,
        objectDefinition?.category,
        objectDefinition?.type,
        objectDefinition?.object_type,
        normalizedContentId,
      ]
        .filter((value) => typeof value === 'string' && value.length)
        .map((value) => value.toLowerCase());
      const tagValues = [
        ...(Array.isArray(objectDefinition?.tags) ? objectDefinition.tags : []),
        ...(Array.isArray(objectDefinition?.traits) ? objectDefinition.traits : []),
      ]
        .filter((value) => typeof value === 'string' && value.length)
        .map((value) => value.toLowerCase());
      const isWall =
        metadata.is_wall === true ||
        indicatorValues.some((value) => value.includes('wall')) ||
        tagValues.some((value) => value === 'wall' || value.includes('boundary_wall') || value.includes('perimeter_wall'));

      return { movable, passable, stackable, isWall };
    },

    /**
     * Get obstacle mobility profile at hex in active room.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @returns {{movable: boolean, passable: boolean, stackable: boolean, isWall: boolean}|null}
     */
    getObstacleMobilityAtHex: function (q, r) {
      const roomHex = this.getActiveRoomHex(q, r);
      const roomObjects = Array.isArray(roomHex?.objects) ? roomHex.objects : [];
      const candidate = roomObjects.find((object) => {
        const objectId = String(object?.object_id || '').trim();
        const category = String(object?.category || this.getObjectDefinition(objectId)?.category || '').toLowerCase();
        const objectDefinition = this.getObjectDefinition(objectId);
        const movement = objectDefinition?.movement || {};
        if (typeof object?.blocks_movement === 'boolean' || typeof object?.passable === 'boolean') {
          return object.blocks_movement === true || object.passable === false;
        }
        return movement.blocks_movement === true
          || movement.passable === false
          || ['obstacle', 'wall', 'barrier', 'barricade', 'door', 'collapsed'].some((token) => category.includes(token));
      });
      if (!candidate) {
        return null;
      }

      const objectId = String(candidate?.object_id || '').trim();
      return this.buildObstacleMobilityProfile(this.getObjectDefinition(objectId), candidate || {}, objectId);
    },

    /**
     * Describe passability text for a hex.
     */
    describePassability: function (obstacleProfile, inActiveRoom) {
      if (obstacleProfile) {
        if (!obstacleProfile.passable && !obstacleProfile.movable) {
          return 'Impassable (fixed)';
        }
        if (!obstacleProfile.passable && obstacleProfile.movable) {
          return 'Impassable (movable)';
        }
        if (obstacleProfile.passable && obstacleProfile.movable) {
          return 'Passable (movable)';
        }
        return 'Passable';
      }

      return inActiveRoom ? 'Open floor' : 'Outside active room';
    },

    /**
     * Describe entities at a hex (live ECS first, then canonical occupants).
     */
    describeEntitiesAtHex: function (q, r) {
      const labels = [];

      if (this.entityManager) {
        const liveEntities = this.entityManager.getEntitiesWith('PositionComponent', 'IdentityComponent', 'CombatComponent');
        liveEntities.forEach((entity) => {
          const pos = entity.getComponent('PositionComponent');
          if (pos?.q !== q || pos?.r !== r) {
            return;
          }
          const identity = entity.getComponent('IdentityComponent');
          const combat = entity.getComponent('CombatComponent');
          const teamLabel = combat?.team ? ` (${combat.team})` : '';
          labels.push(`${identity?.name || 'Entity'}${teamLabel}`);
        });
      }

      if (labels.length) {
        return labels;
      }

      if (this.hasVisualOccupants()) {
        const occupants = this.getVisualOccupants().filter((candidate) => {
          if (String(candidate?.room_id || '') !== this.activeRoomId) {
            return false;
          }
          if (!this.isVisualOccupantVisible?.(candidate)) {
            return false;
          }
          return Number(candidate?.placement?.q) === q && Number(candidate?.placement?.r) === r;
        });

        occupants.forEach((candidate) => {
          const label = String(candidate?.label || candidate?.content_id || candidate?.occupant_id || '').trim();
          if (!label) {
            return;
          }
          const team = String(candidate?.presentation?.badge || '').trim();
          labels.push(team ? `${label} (${team})` : label);
        });
      }

      if (labels.length) {
        return labels;
      }

      return labels;
    },

    /**
     * Describe objects on a hex from room payload and object definitions.
     */
    describeObjectsAtHex: function (hex, q, r) {
      const labels = [];

      if (hex && Array.isArray(hex.objects)) {
        hex.objects.forEach((object) => {
          if (object?.label) {
            labels.push(object.label);
          } else if (object?.object_id) {
            labels.push(String(object.object_id).replace(/[_-]+/g, ' '));
          }
        });
      }

      const obstacleLabel = this.getObstacleMobilityAtHex(q, r) ? this.getObjectLabelAtHex(q, r) : null;
      if (obstacleLabel) {
        labels.push(obstacleLabel);
      }

      return labels;
    },

    /**
     * Describe connection metadata for a hex if present.
     */
    describeConnectionAtHex: function (q, r) {
      const connections = this.getVisualConnections();
      if (!connections.length) {
        return null;
      }

      const match = connections.find((connection) => {
        const fromHex = this.getConnectionHex(connection, 'from');
        const toHex = this.getConnectionHex(connection, 'to');
        return (fromHex && this.getConnectionRoomId(connection, 'from') === this.activeRoomId && Number(fromHex.q) === q && Number(fromHex.r) === r) ||
               (toHex && this.getConnectionRoomId(connection, 'to') === this.activeRoomId && Number(toHex.q) === q && Number(toHex.r) === r);
      });

      if (!match) {
        return null;
      }

      const targetRoom = this.getConnectionRoomId(match, 'to') === this.activeRoomId
        ? this.getConnectionRoomId(match, 'from')
        : this.getConnectionRoomId(match, 'to');
      const status = [];
      status.push(match.is_passable ? 'passable' : 'blocked');
      if (match.is_discovered) {
        status.push('discovered');
      }

      return `${match.type || 'connection'} -> ${targetRoom || 'unknown'} (${status.join(', ')})`;
    },

    /**
     * Build a detail payload for the hovered hex.
     */
    getHexDetail: function (q, r) {
      const room = this.getActiveRoomData();
      if (!room) {
        return null;
      }

      const hex = Array.isArray(room.hexes) ? room.hexes.find((candidate) => Number(candidate.q) === q && Number(candidate.r) === r) : null;
      const inRoom = Boolean(hex);
      const obstacleProfile = this.getObstacleMobilityAtHex(q, r);

       const terrainKey = this.resolveTerrainKey(obstacleProfile, inRoom);
       const roomTerrainValues = Array.isArray(room?.terrain)
         ? room.terrain
         : (room?.terrain?.type ? [room.terrain.type] : []);
       const roomTerrain = roomTerrainValues
         .map((value) => String(value || '').trim())
         .filter((value) => value && value !== 'unknown')
         .join(', ');
       const terrainLabel = roomTerrain ? `${terrainKey} (${roomTerrain})` : terrainKey;

      return {
        roomName: inRoom ? room.name : `${room.name} (outside footprint)` ,
        terrain: terrainLabel,
        elevationFt: inRoom && Number.isFinite(Number(hex?.elevation_ft)) ? Number(hex.elevation_ft) : null,
        lighting: typeof room?.lighting === 'string'
          ? room.lighting
          : (room?.lighting?.level || 'unknown'),
        passability: this.describePassability(obstacleProfile, inRoom),
        objects: this.describeObjectsAtHex(hex, q, r),
        entities: this.describeEntitiesAtHex(q, r),
        connection: this.describeConnectionAtHex(q, r)
      };
    },

    /**
     * Get object label (if any) at a given hex in the active room.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @returns {string|null}
     */
    getObjectLabelAtHex: function (q, r) {
      // Prefer live ECS entities so session-placed objects are labeled
      if (this.entityManager) {
        const liveEntities = this.entityManager.getEntitiesWith('PositionComponent', 'IdentityComponent');
        const match = liveEntities.find((candidate) => {
          const pos = candidate.getComponent('PositionComponent');
          return pos && pos.q === q && pos.r === r;
        });

        if (match) {
          const identity = match.getComponent('IdentityComponent');
          if (identity?.name) {
            return identity.name;
          }
        }
      }

      const roomHex = this.getActiveRoomHex(q, r);
      if (roomHex && Array.isArray(roomHex.objects) && roomHex.objects.length) {
        const object = roomHex.objects.find((candidate) => candidate && typeof candidate === 'object') || roomHex.objects[0];
        if (object?.label) {
          return object.label;
        }
        const objectId = String(object?.object_id || '').trim();
        const definition = this.getObjectDefinition(objectId);
        if (definition?.label) {
          return definition.label;
        }
        if (objectId) {
          return objectId.replace(/[_-]+/g, ' ');
        }
      }

      return null;
    },

    /**
     * Get object identifier (if any) at a given hex in the active room.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @returns {string|null}
     */
    getObjectIdAtHex: function (q, r) {
      const roomHex = this.getActiveRoomHex(q, r);
      if (roomHex && Array.isArray(roomHex.objects) && roomHex.objects.length) {
        const object = roomHex.objects.find((candidate) => candidate && typeof candidate === 'object') || roomHex.objects[0];
        const objectId = String(object?.object_id || '').trim();
        if (objectId) {
          return objectId;
        }
      }

      return null;
    },

    /**
     * Set active room and redraw room content.
     * @param {string} roomId - Target room ID
     */
    setActiveRoom: function (roomId) {
      const visualRoom = this.getVisualRooms()[roomId] || null;
      if (!roomId || !visualRoom) {
        return;
      }

      this.activeRoomId = roomId;
      this.stateManager.set('activeRoomId', roomId);
      this.paintActiveRoom();
      this.renderActiveRoomEntities();
      this.renderOrientationReferenceHex();
      this.refreshFogOfWar();
      if (this.uiManager?.activeGameShellTab === 'merchant') {
        this.uiManager.logMerchantPanelTrace('active-room-refresh', {
          roomId,
        });
        this.uiManager.loadMerchantPanel(true);
      }
      if (this.uiManager?.activeGameShellTab === 'portraits') {
        this.uiManager.loadRoomPortraitsPanel(roomId);
      }
      // Load channels and chat history for the newly active room
      if (this.uiManager) {
        // Reset to room channel on room transition.
        this.uiManager.activeChannel = 'room';
        if (this.uiManager.loadChannels) {
          this.uiManager.loadChannels();
        }
        // Reload the currently active session view.
        if (this.uiManager.activeSessionView === 'room') {
          if (this.uiManager.loadChatHistory) {
            this.uiManager.loadChatHistory();
          }
        } else {
          // Refresh session view (narrative changes per-room).
          this.uiManager.loadSessionViewMessages(this.uiManager.activeSessionView);
        }
        if (this.uiManager.loadActiveRoomView) {
          this.uiManager.loadActiveRoomView(roomId, { force: true });
        }
        this.uiManager.prefetchConnectedRoomContext?.();
      }

      // Display room banner with scene description.
      const room = visualRoom;
      if (room) {
        const terrainValues = Array.isArray(room?.terrain)
          ? room.terrain
          : (room?.terrain?.type ? [room.terrain.type] : []);
        const terrainLabel = terrainValues.length > 0
          ? terrainValues.map((value) => String(value || '').replace(/_/g, ' ')).filter(Boolean).join(', ')
          : '';
        const lightingValue = typeof room?.lighting === 'string'
          ? room.lighting
          : (room?.lighting?.level || '');
        const lightingLabel = lightingValue && lightingValue !== 'normal'
          ? ` | Lighting: ${lightingValue}`
          : '';
        const sizeLabel = room.size_category && room.size_category !== 'medium'
          ? ` | ${room.size_category}`
          : '';
        const subtitle = [terrainLabel, lightingLabel, sizeLabel].filter(Boolean).join('').replace(/^\s*\|\s*/, '');

        // Canvas HUD banner
        if (room.name) {
          this.showRoomBanner(room.name, subtitle || null);
        }

        // Chat log messages are server-authoritative; do not inject local room
        // description/system lines into the transcript.
      }

      this.renderDungeonStateInspector();

      console.log('Active room set:', roomId);
    },

    /**
     * Initialize quest data from drupalSettings and render the quest journal.
     */
    initQuestData: function () {
      const settings = drupalSettings || {};
      this.questData = normalizeQuestSummaryPayload(settings?.dungeoncrawlerContent?.hexmapQuestSummary || {});
      if (this.uiManager) {
        this.uiManager.renderQuestJournal(this.questData);
      }
      console.log('Quest data initialized:', { active: (this.questData.active || []).length, offers: (this.questData.offers || []).length, leads: (this.questData.leads || []).length, completed: (this.questData.completed || []).length, management_tree: (this.questData.management_tree || []).length });
    },

    /**
     * Refresh quest journal from API and re-render active quests.
     */
    refreshQuestJournalFromApi: async function () {
      const campaignId = this.resolveCampaignId();
      if (!campaignId || !this.uiManager) {
        console.warn('Quest journal debug: skipped API refresh', {
          reason: !campaignId ? 'missing_campaign_id' : 'missing_ui_manager',
          campaignId,
          characterId: Number(this.launchContext?.character_id || 0),
        });
        return;
      }

      const characterId = Number(this.launchContext?.character_id || 0);
      const endpoint = characterId > 0
        ? `/api/campaign/${campaignId}/character/${characterId}/quest-journal`
        : `/api/campaign/${campaignId}/quest-journal`;

      try {
        console.warn('Quest journal debug: fetching quest journal from API', {
          campaignId,
          characterId,
          endpoint,
        });
        const response = await fetch(endpoint, {
          method: 'GET',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (!response.ok) {
          console.warn('Quest journal debug: quest journal API request failed', {
            campaignId,
            characterId,
            endpoint,
            status: response.status,
          });
          return;
        }

        const payload = await response.json();
        if (!payload?.success) {
          console.warn('Quest journal debug: quest journal API returned unsuccessful payload', {
            campaignId,
            characterId,
            endpoint,
            payload,
          });
          return;
        }

        if (payload.quest_summary && typeof payload.quest_summary === 'object') {
          this.questData = normalizeQuestSummaryPayload(payload.quest_summary);
        } else {
          const tracking = Array.isArray(payload.tracking)
            ? payload.tracking.map(normalizeQuestEntryPayload).filter(Boolean)
            : [];
          const activeQuests = tracking.filter((quest) => ['active', 'ready_for_turn_in'].includes(String(quest?.status || '').trim().toLowerCase()));
          const offeredQuests = tracking.filter((quest) => String(quest?.status || '').trim().toLowerCase() === 'offered');
          const leadQuests = tracking.filter((quest) => String(quest?.status || '').trim().toLowerCase() === 'lead');
          const completedQuests = tracking.filter((quest) => {
            const status = String(quest?.status || '').trim().toLowerCase();
            const completedAt = Number(quest?.completed_at || 0);
            return status === 'completed' || completedAt > 0;
          });
          this.questData = this.questData || {};
          this.questData.active = activeQuests;
          this.questData.offers = offeredQuests;
          this.questData.leads = leadQuests;
          this.questData.completed = completedQuests;
          this.questData.management_tree = [];
        }

        console.warn('Quest journal debug: quest journal API payload applied', {
          campaignId,
          characterId,
          endpoint,
          trackingCount: Array.isArray(payload.tracking) ? payload.tracking.length : 0,
          activeCount: Array.isArray(this.questData?.active) ? this.questData.active.length : 0,
          completedCount: Array.isArray(this.questData?.completed) ? this.questData.completed.length : 0,
          managementTreeCount: Array.isArray(this.questData?.management_tree) ? this.questData.management_tree.length : 0,
          activeQuestIds: Array.isArray(this.questData?.active)
            ? this.questData.active.map((quest) => quest?.quest_id || quest?.quest_key || quest?.id || resolveQuestTitle(quest))
            : [],
        });
        this.uiManager.renderQuestJournal(this.questData);
      } catch (error) {
        console.warn('Failed to refresh quest journal from API:', error);
      }
    },

    /**
     * Apply quest update payloads from chat responses.
     * @param {Array} questUpdates
     */
    applyQuestUpdates: async function (questUpdates = []) {
      if (!Array.isArray(questUpdates) || questUpdates.length === 0) {
        console.warn('Quest journal debug: applyQuestUpdates skipped empty update list');
        return;
      }

      console.warn('Quest journal debug: applying quest updates', {
        campaignId: this.resolveCampaignId?.(),
        characterId: Number(this.launchContext?.character_id || 0),
        questUpdateCount: questUpdates.length,
        questIds: questUpdates.map((update) => update?.quest_id || update?.quest_key || update?.quest_name || 'unknown'),
      });
      await this.refreshQuestJournalFromApi();

      questUpdates.forEach((update) => {
        const normalizedUpdate = normalizeQuestUpdatePayload(update);
        if (!normalizedUpdate) {
          return;
        }

        const title = String(normalizedUpdate.quest_name || normalizedUpdate.quest_id || 'New quest');
        const objectiveLines = Array.isArray(normalizedUpdate.objectives)
          ? normalizedUpdate.objectives.filter(Boolean).map((line) => `- ${line}`)
          : [];
        const updateLabel = normalizedUpdate.type === 'quest_surfaced'
          ? (normalizedUpdate.status === 'offered' ? 'Quest offered' : 'Quest lead')
          : 'Quest started';
        const toastMessage = objectiveLines.length
          ? `${updateLabel}: ${title}\n${objectiveLines.join('\n')}`
          : `${updateLabel}: ${title}`;
        this.uiManager?.showQuestToast(toastMessage, 'success');
      });
    },

    /**
     * Fetch and render pending quest confirmations.
     */
    refreshQuestConfirmations: async function () {
      const campaignId = this.resolveCampaignId();
      if (!campaignId || !this.uiManager) {
        return;
      }

      const characterId = Number(this.launchContext?.character_id || 0);
      const query = characterId > 0 ? `?character_id=${encodeURIComponent(String(characterId))}` : '';

      try {
        const response = await fetch(`/api/campaign/${campaignId}/quest-confirmations${query}`, {
          method: 'GET',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (!response.ok) {
          this.renderQuestConfirmations([]);
          return;
        }

        const payload = await response.json();
        const confirmations = payload?.success && Array.isArray(payload.confirmations)
          ? payload.confirmations
          : [];
        this.renderQuestConfirmations(confirmations);
      } catch (error) {
        console.warn('Failed to fetch quest confirmations:', error);
        this.renderQuestConfirmations([]);
      }
    },

    /**
     * Render pending confirmation cards and wire resolve actions.
     * @param {Array} confirmations
     */
    renderQuestConfirmations: function (confirmations) {
      const countEl = this.uiManager?.elements?.questConfirmationCount;
      const listEl = this.uiManager?.elements?.questConfirmationList;
      if (!listEl) {
        return;
      }

      const rows = Array.isArray(confirmations) ? confirmations : [];
      if (countEl) {
        countEl.textContent = String(rows.length);
      }

      if (rows.length === 0) {
        listEl.innerHTML = '<li class="quest-empty">No pending confirmations</li>';
        return;
      }

      listEl.innerHTML = rows.map((entry) => {
        const confirmationId = escapeQuestHtml(entry?.confirmation_id || '');
        const prompt = escapeQuestHtml(entry?.prompt || 'Confirm objective mapping');
        const candidates = Array.isArray(entry?.candidates) ? entry.candidates : [];
        const candidateHtml = candidates.map((candidate) => {
          const objectiveId = escapeQuestHtml(candidate?.objective_id || '');
          const label = escapeQuestHtml(candidate?.label || objectiveId || 'Objective');
          const questName = escapeQuestHtml(candidate?.quest_name || candidate?.quest_id || 'Quest');
          return `<li>${label} <span class="quest-status">(${questName})</span></li>`;
        }).join('');

        const approveActions = candidates.map((candidate) => {
          const objectiveId = escapeQuestHtml(candidate?.objective_id || '');
          const label = escapeQuestHtml(candidate?.label || objectiveId || 'objective');
          return `<button class="quest-confirmation-action quest-confirmation-action--approve" data-confirmation-id="${confirmationId}" data-decision="approved" data-objective-id="${objectiveId}">Approve: ${label}</button>`;
        }).join('');

        return `<li class="quest-confirmation-entry" data-confirmation-id="${confirmationId}">
          <div class="quest-confirmation-entry__prompt">${prompt}</div>
          <ul class="quest-confirmation-entry__candidates">${candidateHtml}</ul>
          <div class="quest-confirmation-entry__actions">
            ${approveActions}
            <button class="quest-confirmation-action quest-confirmation-action--reject" data-confirmation-id="${confirmationId}" data-decision="rejected">Reject</button>
          </div>
        </li>`;
      }).join('');

      listEl.querySelectorAll('.quest-confirmation-action').forEach((button) => {
        button.addEventListener('click', async (event) => {
          event.preventDefault();
          const actionButton = event.currentTarget;
          const confirmationId = actionButton.dataset.confirmationId || '';
          const resolution = actionButton.dataset.decision || 'rejected';
          const selectedObjectiveId = actionButton.dataset.objectiveId || null;
          if (!confirmationId) {
            return;
          }

          const entry = actionButton.closest('.quest-confirmation-entry');
          if (entry) {
            entry.querySelectorAll('.quest-confirmation-action').forEach((btn) => {
              btn.disabled = true;
            });
          }

          await this.resolveQuestConfirmation(confirmationId, resolution, selectedObjectiveId);
        });
      });
    },

    /**
     * Resolve one pending confirmation and refresh quest/confirmation state.
     * @param {string} confirmationId
     * @param {'approved'|'rejected'} resolution
     * @param {string|null} selectedObjectiveId
     */
    resolveQuestConfirmation: async function (confirmationId, resolution, selectedObjectiveId = null) {
      const campaignId = this.resolveCampaignId();
      if (!campaignId) {
        return;
      }

      try {
        const response = await fetch(`/api/campaign/${campaignId}/quest-confirmations/${encodeURIComponent(confirmationId)}/resolve`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: JSON.stringify({
            resolution,
            selected_objective_id: selectedObjectiveId,
            resolved_by: 'player',
          }),
        });

        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload?.success) {
          this.uiManager?.appendChatLine('Quest', 'Failed to resolve confirmation.', 'system');
          await this.refreshQuestConfirmations();
          return;
        }

        if (resolution === 'approved') {
          this.uiManager?.showQuestToast('Quest confirmation approved and applied.', 'success');
        } else {
          this.uiManager?.showQuestToast('Quest confirmation rejected.', 'info');
        }

        await this.refreshQuestJournalFromApi();
        await this.refreshQuestConfirmations();
      } catch (error) {
        console.warn('Failed to resolve quest confirmation:', error);
        this.uiManager?.appendChatLine('Quest', 'Unable to resolve confirmation right now.', 'system');
        await this.refreshQuestConfirmations();
      }
    },

    /**
     * Resolve quest metadata for a collectible entity.
     * @param {Object} metadata
     * @param {Entity} itemEntity
     * @returns {{quest_id?: string, objective_id?: string, item_name?: string}}
     */
    resolveCollectibleQuestMetadata: function (metadata = {}, itemEntity = null) {
      const resolved = {
        item_name: metadata.item_name
          || metadata.display_name
          || itemEntity?.getComponent?.('IdentityComponent')?.name
          || 'item',
      };

      const questId = String(metadata.quest_id || '').trim();
      const objectiveId = String(metadata.objective_id || '').trim();
      if (questId && objectiveId) {
        return {
          ...resolved,
          quest_id: questId,
          objective_id: objectiveId,
        };
      }

      const questAssociation = String(metadata.quest_association || '').trim().toLowerCase();
      if (!questAssociation) {
        return resolved;
      }

      const activeQuests = this.questData?.active || [];
      for (const quest of activeQuests) {
        const questKey = String(quest.quest_key || quest.source_template_id || quest.quest_id || quest.id || '').trim().toLowerCase();
        const sourceTemplateId = String(quest.source_template_id || '').trim().toLowerCase();
        if (questKey !== questAssociation && sourceTemplateId !== questAssociation) {
          continue;
        }

        const objectiveIndex = buildObjectiveStateIndex(quest);
        const phases = extractQuestPhases(quest);
        for (const phase of phases) {
          for (const objective of flattenQuestObjectives(phase.objectives || [], { includeCompleted: true })) {
            if (String(objective.type || '').toLowerCase() !== 'collect') {
              continue;
            }
            const merged = mergeObjectiveProgress(objective, objectiveIndex);
            if ((merged.current || 0) >= (merged.target_count || 1)) {
              continue;
            }
            return {
              ...resolved,
              item_name: resolved.item_name || merged.item || 'quest item',
              quest_id: quest.quest_id || quest.id,
              objective_id: objective.objective_id,
            };
          }
        }
      }

      return resolved;
    },

    /**
     * Remove a collected entity from the active world state.
     * @param {Entity} itemEntity
     * @param {Object} metadata
     */
    removeCollectedEntityFromWorld: function (itemEntity, metadata = {}) {
      if (itemEntity?.id != null && this.entityManager) {
        this.entityManager.removeEntity(itemEntity.id);
      }

      const instanceId = itemEntity?.dcEntityRef || metadata.instance_id;
      if (instanceId && Array.isArray(this.dungeonData?.entities)) {
        this.dungeonData.entities = this.dungeonData.entities.filter(
          (entity) => (entity.instance_id || entity.entity_instance_id) !== instanceId
        );
        this.renderDungeonStateInspector();
      }
    },

    /**
     * Collect a room or quest item entity — move to inventory, update quest progress, refresh UI.
     * @param {Entity} actor - The player entity performing the collection.
     * @param {Entity} itemEntity - The collectible ECS entity.
     * @param {Object} metadata - Item entity metadata.
     */
    collectQuestItem: async function (actor, itemEntity, metadata) {
      const campaignId = this.resolveCampaignId();
      if (!campaignId) {
        return;
      }

      const resolvedMetadata = this.resolveCollectibleQuestMetadata(metadata, itemEntity);
      const questId = String(resolvedMetadata.quest_id || '').trim();
      const objectiveId = String(resolvedMetadata.objective_id || '').trim();
      const itemName = resolvedMetadata.item_name || metadata.item_name || 'item';
      const roomItemInstanceId = String(metadata.item_instance_id || '').trim();
      const roomId = String(this.resolveActiveRoomId?.() || this.activeRoomId || '').trim();
      const characterId = Number(this.launchContext?.character_id || actor?.dcCharacterId || 0) || null;
      const entityInstanceId = itemEntity?.dcEntityRef || metadata.instance_id || objectiveId || roomItemInstanceId;

      try {
        if (roomItemInstanceId && roomId && characterId) {
          const pickupResponse = await fetch('/api/inventory/transfer', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({
              sourceOwnerId: roomId,
              sourceOwnerType: 'room',
              destOwnerId: String(characterId),
              destOwnerType: 'character',
              itemInstanceId: roomItemInstanceId,
              quantity: 1,
              campaignId,
            }),
          });
          const pickupResult = await pickupResponse.json().catch(() => ({}));
          if (!pickupResponse.ok || !pickupResult?.success) {
            throw new Error(pickupResult?.error || pickupResult?.message || `Unable to pick up ${itemName}.`);
          }
        }

        this.uiManager.appendChatLine('System', `You picked up: ${itemName}`, 'system');
        this.removeCollectedEntityFromWorld(itemEntity, metadata);

        if (questId && objectiveId) {
          const response = await fetch(`/api/campaign/${campaignId}/quests/${questId}/progress`, {
            method: 'PUT',
            headers: {
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({
              objective_id: objectiveId,
              action: 'collect',
              entity_id: entityInstanceId,
              character_id: characterId,
            }),
          });

          if (response.ok) {
            const result = await response.json();
            if (result.success) {
              console.info('Quest progress updated:', result);
              this.updateLocalQuestProgress(questId, objectiveId, 1);

              const objState = this.getObjectiveState(questId, objectiveId);
              if (objState && objState.current >= objState.target) {
                this.uiManager.showQuestToast(`Objective complete: ${objState.description || objectiveId}`, 'success');

                if (this.isQuestComplete(questId)) {
                  this.uiManager.showQuestToast(`Quest ready for turn-in: ${this.getQuestTitle(questId)}`, 'success');
                }
              }
            }
          } else {
            console.warn('Quest progress API error:', response.status);
          }
        }

        const inventoryContext = this.uiManager?.currentCharacterInventoryContext;
        if (inventoryContext && String(inventoryContext.characterId || '') === String(characterId || '')) {
          await this.uiManager.refreshCharacterInventoryFromApi({
            ...inventoryContext,
            campaignId,
          });
        }

        if (questId) {
          await this.refreshQuestJournalFromApi();
        }
      } catch (error) {
        console.error('Collectible pickup failed:', error);
        this.uiManager.appendChatLine('System', error?.message || `Unable to pick up ${itemName}.`, 'system');
      }
    },

    /**
     * Attempt to turn in a quest to an NPC.
     * @param {Entity} actor - Player entity.
     * @param {string} npcRef - NPC instance_id or entity_ref.
     * @param {Entity} npcEntity - The NPC ECS entity.
     * @returns {boolean} Whether a quest was turned in.
     */
    tryQuestTurnIn: async function (actor, npcRef, npcEntity) {
      const campaignId = this.resolveCampaignId();
      if (!campaignId) return false;

      const activeQuests = this.questData?.active || [];
      const npcIdentity = npcEntity?.getComponent?.('IdentityComponent');
      const npcName = npcIdentity?.name || 'NPC';

      // Find a quest that has all collect objectives complete and an interact
      // objective targeting this NPC type.
      for (const quest of activeQuests) {
        const phases = extractQuestPhases(quest);
        const objectiveIndex = buildObjectiveStateIndex(quest);
        const questId = quest.quest_id || quest.id;
        const questData = quest.quest_data || {};
        const giverNpcId = questData.variables?.giver_npc_id;

        for (const phase of phases) {
          for (const obj of (phase.objectives || [])) {
            if (obj.type !== 'interact') continue;

            // Check if the NPC matches the quest target.
            const target = (obj.target || '').toLowerCase();
            const npcNameLower = npcName.toLowerCase();
            const npcRefLower = (npcRef || '').toLowerCase();
            const matchesTarget = npcNameLower.includes(target) || npcRefLower.includes(target) ||
              (giverNpcId && npcEntity.dcCharacterId === giverNpcId);

            if (!matchesTarget) continue;

            // Check if all collect objectives in earlier phases are complete.
            const allCollectsDone = phases.every(p => {
              return (p.objectives || []).filter(o => o.type === 'collect').every(o => {
                const merged = mergeObjectiveProgress(o, objectiveIndex);
                return merged.current >= (merged.target_count || 1);
              });
            });

            if (!allCollectsDone) {
              this.uiManager.appendChatLine(npcName, `You haven't gathered everything yet. Keep looking!`, 'npc');
              return true;
            }

            // Complete the quest via API.
            this.uiManager.appendChatLine(npcName, `Excellent work! Here is your reward.`, 'npc');

            try {
              const completeRes = await fetch(`/api/campaign/${campaignId}/quests/${questId}/complete`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ character_id: this.launchContext?.character_id, outcome: 'success' }),
              });

              if (completeRes.ok) {
                const completeResult = await completeRes.json();
                console.info('Quest completed:', completeResult);
                const rewards = completeResult?.rewards || quest.generated_rewards || {};
                const xp = Number(rewards.xp ?? rewards.experience_points ?? 0);
                const gold = Number(rewards.gold ?? rewards.gp ?? 0);
                const rewardParts = [];
                if (xp > 0) rewardParts.push(`${Math.round(xp)} XP`);
                if (gold > 0) rewardParts.push(`${Math.round(gold)} gold`);
                this.uiManager.showQuestToast(
                  `Quest complete: ${resolveQuestTitle(quest)}! Rewards: ${rewardParts.join(', ') || 'none'}`,
                  'success'
                );

                // Remove completed quest from local active list.
                this.questData.active = (this.questData.active || []).filter(q => (q.quest_id || q.id) !== questId);
                await this.refreshQuestJournalFromApi();

                const completedCharacterId = Number(
                  this.launchContext?.character_id
                  || this.launchCharacter?.id
                  || this.characterData?.id
                  || 0
                ) || null;

                if (completedCharacterId) {
                  const inventoryContext = this.uiManager?.currentCharacterInventoryContext;
                  if (inventoryContext && String(inventoryContext.characterId || '') === String(completedCharacterId)) {
                    await this.uiManager.refreshCharacterInventoryFromApi({
                      ...inventoryContext,
                      campaignId,
                    });
                  }
                  await this.loadCharacterFromApi(completedCharacterId);
                  await this.refreshQuestJournalFromApi();
                }
              }
            } catch (error) {
              console.error('Quest completion failed:', error);
            }

            return true;
          }
        }
      }

      return false;
    },

    /**
     * Update local quest objective progress.
     * @param {string|number} questId
     * @param {string} objectiveId
     * @param {number} increment
     */
    updateLocalQuestProgress: function (questId, objectiveId, increment) {
      const activeQuests = this.questData?.active || [];
      for (const quest of activeQuests) {
        if ((quest.quest_id || quest.id) != questId) continue;

        const generatedPhases = Array.isArray(quest.generated_objectives) ? quest.generated_objectives : [];
        for (const phase of generatedPhases) {
          incrementObjectiveProgressInTree(phase.objectives || [], objectiveId, increment);
        }

        // Update objective_states (supports flat and nested shapes).
        if (!quest.objective_states) quest.objective_states = [];
        let found = false;

        for (const os of quest.objective_states) {
          if (os && Array.isArray(os.objectives)) {
            found = incrementObjectiveProgressInTree(os.objectives, objectiveId, increment);
            if (found) {
              break;
            }
            continue;
          }

          if (os.objective_id === objectiveId) {
            os.current = (os.current || 0) + increment;
            found = true;
            break;
          }
        }

        if (!found) {
          const firstNestedPhase = quest.objective_states.find(os => os && Array.isArray(os.objectives));
          if (firstNestedPhase) {
            firstNestedPhase.objectives.push({ objective_id: objectiveId, current: increment, target_count: 1, completed: false });
          } else {
            quest.objective_states.push({ objective_id: objectiveId, current: increment });
          }
        }
        break;
      }
    },

    /**
     * Get the current state of a specific objective.
     * @returns {{current: number, target: number, description: string}|null}
     */
    getObjectiveState: function (questId, objectiveId) {
      const activeQuests = this.questData?.active || [];
      for (const quest of activeQuests) {
        if ((quest.quest_id || quest.id) != questId) continue;
        const phases = extractQuestPhases(quest);
        const objectiveIndex = buildObjectiveStateIndex(quest);
        for (const phase of phases) {
          for (const obj of flattenQuestObjectives(phase.objectives || [], { includeCompleted: true })) {
            if (obj.objective_id === objectiveId) {
              const merged = mergeObjectiveProgress(obj, objectiveIndex);
              return { current: merged.current, target: merged.target_count || 1, description: merged.description || '' };
            }
          }
        }

        // Fallback for state-only objectives that don't exist in generated_objectives.
        const fallback = objectiveIndex[objectiveId];
        if (fallback) {
          return { current: fallback.current || 0, target: fallback.target || 1, description: fallback.description || '' };
        }
      }
      return null;
    },

    /**
     * Check if all objectives in a quest are complete.
     * @param {string|number} questId
     * @returns {boolean}
     */
    isQuestComplete: function (questId) {
      const activeQuests = this.questData?.active || [];
      for (const quest of activeQuests) {
        if ((quest.quest_id || quest.id) != questId) continue;
        const phases = extractQuestPhases(quest);
        for (const phase of phases) {
          for (const obj of flattenQuestObjectives(phase.objectives || [], { includeCompleted: true })) {
            if (obj.type === 'interact') continue; // Turn-in objectives checked separately.
            const state = this.getObjectiveState(questId, obj.objective_id);
            if (!state || state.current < state.target) return false;
          }
        }
        return true;
      }
      return false;
    },

    /**
     * Get quest title by ID.
     * @param {string|number} questId
     * @returns {string}
     */
    getQuestTitle: function (questId) {
      const activeQuests = this.questData?.active || [];
      for (const quest of activeQuests) {
        if ((quest.quest_id || quest.id) == questId) return resolveQuestTitle(quest);
      }
      return 'Quest';
    },

    /**
     * Apply dungeon payload and initialize active room view.
     */
    applyDungeonData: function () {
      // Validate schema version for compatibility
      const schemaVersion = this.mapVisualState?.schema_version;
      if (!schemaVersion) {
        console.warn('Map visual state missing schema_version field. Assuming 1.0.0.');
      } else if (schemaVersion !== '1.0.0') {
        console.warn(`Map visual schema version ${schemaVersion} may not be fully compatible. Expected 1.0.0.`);
      }

      const rooms = this.getVisualRooms();
      const roomIds = Object.keys(rooms);
      if (!roomIds.length) {
        return;
      }

      const resolvedRoomId = this.resolveActiveRoomId();
      const nextRoomId = resolvedRoomId && rooms[resolvedRoomId]
        ? resolvedRoomId
        : roomIds[0];
      this.setActiveRoom(nextRoomId);
      this.renderDungeonStateInspector();
    },

    /**
     * Render object definitions and full dungeon JSON state.
     */
    renderDungeonStateInspector: function () {
      const summaryEl = document.getElementById('dungeon-state-summary');
      const gridEl = document.getElementById('dungeon-objects-grid');
      const entitiesSummaryEl = document.getElementById('dungeon-entities-summary');
      const entitiesAnalysisEl = document.getElementById('dungeon-entities-analysis');
      const entitiesGridEl = document.getElementById('dungeon-entities-grid');
      const jsonEl = document.getElementById('dungeon-state-json');

      if (!summaryEl || !gridEl || !entitiesSummaryEl || !entitiesAnalysisEl || !entitiesGridEl || !jsonEl) {
        return;
      }

      const dungeon = (this.mapVisualState && typeof this.mapVisualState === 'object')
        ? this.mapVisualState
        : {};
      const visualRooms = this.getVisualRooms();
      const rooms = visualRooms && typeof visualRooms === 'object' ? visualRooms : {};
      const entities = this.getInspectorEntities();
      const defs = this.getPresentationObjectDefinitions();

      const roomCount = Object.keys(rooms).length;
      const objectCount = Object.keys(defs).length;
      const entityCount = entities.length;
      summaryEl.textContent = `Active room: ${this.activeRoomId || 'n/a'} · Rooms: ${roomCount} · Objects: ${objectCount} · Entities: ${entityCount}`;

      const usageCounts = {};
      const placedObjectIds = [];
      const requiresObjectDefinition = (entityType) => {
        const t = String(entityType || '').toLowerCase();
        return t === 'obstacle' || t === 'item';
      };

      Object.values(rooms).forEach((room) => {
        const hexes = Array.isArray(room?.hexes) ? room.hexes : [];
        hexes.forEach((hex) => {
          const objects = Array.isArray(hex?.objects) ? hex.objects : [];
          objects.forEach((object) => {
            const objectId = String(object?.object_id || '').trim();
            if (!objectId) {
              return;
            }
            placedObjectIds.push(objectId);
          });
        });
      });

      if (placedObjectIds.length) {
        placedObjectIds.forEach((objectId) => {
          usageCounts[objectId] = (usageCounts[objectId] || 0) + 1;
        });
      } else {
        entities.forEach((entity) => {
          if (!requiresObjectDefinition(entity?.entityType)) {
            return;
          }
          const contentId = entity?.contentId;
          if (!contentId) {
            return;
          }
          usageCounts[contentId] = (usageCounts[contentId] || 0) + 1;
        });
      }

      const usedObjectIds = Object.keys(usageCounts);
      const missingDefinitionIds = usedObjectIds.filter((objectId) => !defs[objectId]);
      const usedDefinitionIds = usedObjectIds.filter((objectId) => !!defs[objectId]);
      const unusedDefinitionIds = Object.keys(defs).filter((objectId) => !usageCounts[objectId]);

      const escapeHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

      const entries = usedDefinitionIds
        .map((objectId) => [objectId, defs[objectId]])
        .sort(([, a], [, b]) => {
          const aLabel = String(a?.label || a?.object_id || '');
          const bLabel = String(b?.label || b?.object_id || '');
        return aLabel.localeCompare(bLabel);
      });

      summaryEl.textContent = `Active room: ${this.activeRoomId || 'n/a'} · Rooms: ${roomCount} · Objects Used: ${usedDefinitionIds.length}/${objectCount} · Entities: ${entityCount}`;

      if (!entries.length && !missingDefinitionIds.length) {
        gridEl.innerHTML = '<div class="dungeon-objects-empty">No object definitions available.</div>';
      } else {
        const cards = entries.map(([objectId, definition]) => {
          const label = definition?.label || objectId;
          const category = definition?.category || 'unknown';
          const spriteId = definition?.visual?.sprite_id || 'n/a';
          const color = definition?.visual?.color || '';
          const size = definition?.visual?.size || 'n/a';
          const used = usageCounts[objectId] || 0;
          const colorSwatch = color
            ? `<span class="dungeon-object-color" style="background:${escapeHtml(color)}"></span>`
            : '';

          const spriteLine = spriteId && spriteId !== 'n/a'
            ? `<li><strong>Sprite:</strong> ${escapeHtml(spriteId)}</li>`
            : '';
          const sizeLine = size && size !== 'n/a'
            ? `<li><strong>Size:</strong> ${escapeHtml(size)}</li>`
            : '';
          const colorLine = color
            ? `<li><strong>Color:</strong> ${escapeHtml(color)} ${colorSwatch}</li>`
            : '';

          return `
            <div class="dungeon-object-card">
              <div class="dungeon-object-card__title">
                <span>${escapeHtml(label)}</span>
                <span class="pill pill-muted">${escapeHtml(category)}</span>
              </div>
              <ul class="dungeon-object-card__meta">
                <li><strong>ID:</strong> ${escapeHtml(objectId)}</li>
                ${spriteLine}
                ${sizeLine}
                ${colorLine}
                <li><strong>Used:</strong> ${used} placed</li>
              </ul>
            </div>`;
        });

        const missingCards = missingDefinitionIds.map((objectId) => `
          <div class="dungeon-object-card">
            <div class="dungeon-object-card__title">
              <span>${escapeHtml(objectId)}</span>
              <span class="pill pill-warning">missing definition</span>
            </div>
            <ul class="dungeon-object-card__meta">
              <li><strong>ID:</strong> ${escapeHtml(objectId)}</li>
              <li><strong>Used:</strong> ${usageCounts[objectId] || 0} placed</li>
            </ul>
          </div>
        `);

        const footer = `
          <div class="dungeon-objects-empty">
            ${unusedDefinitionIds.length} unused definitions hidden from this view.
          </div>
        `;

        gridEl.innerHTML = [...cards, ...missingCards, footer].join('');
      }

      const activeRoomEntities = entities.filter((entity) => entity?.roomId === this.activeRoomId);
      entitiesSummaryEl.textContent = `Active room entities: ${activeRoomEntities.length} · Total entities: ${entities.length}`;

      let missingPlacement = 0;
      let missingHex = 0;
      let missingInstance = 0;
      let missingContent = 0;
      let missingTeam = 0;
      let otherRoom = 0;

      entities.forEach((entity) => {
        const roomId = String(entity?.roomId || '');
        const q = Number(entity?.q);
        const r = Number(entity?.r);
        const hasHex = Number.isFinite(q) && Number.isFinite(r);
        const instanceId = String(entity?.instanceId || '');
        const contentId = String(entity?.contentId || '');
        const team = entity?.team;

        if (!roomId) {
          missingPlacement++;
        } else if (roomId !== this.activeRoomId) {
          otherRoom++;
        }
        if (!hasHex) {
          missingHex++;
        }
        if (!instanceId) {
          missingInstance++;
        }
        if (!contentId) {
          missingContent++;
        }
        if (!team) {
          missingTeam++;
        }
      });

      entitiesAnalysisEl.textContent = `Not in active room: ${otherRoom} · Missing placement: ${missingPlacement} · Missing hex: ${missingHex} · Team N/A: ${missingTeam} · Content ID N/A: ${missingContent} · Instance N/A: ${missingInstance}`;

      const sortedEntities = [...entities].sort((a, b) => {
        const roomA = String(a?.roomId || '');
        const roomB = String(b?.roomId || '');
        if (roomA !== roomB) return roomA.localeCompare(roomB);
        const typeA = String(a?.entityType || '');
        const typeB = String(b?.entityType || '');
        if (typeA !== typeB) return typeA.localeCompare(typeB);
        const nameA = String(a?.displayName || a?.contentId || a?.instanceId || '');
        const nameB = String(b?.displayName || b?.contentId || b?.instanceId || '');
        return nameA.localeCompare(nameB);
      });

      if (!sortedEntities.length) {
        entitiesGridEl.innerHTML = '<div class="dungeon-objects-empty">No entities available.</div>';
      } else {
        entitiesGridEl.innerHTML = sortedEntities.map((entity) => {
          const roomId = String(entity?.roomId || 'n/a');
          const q = Number(entity?.q);
          const r = Number(entity?.r);
          const hasHex = Number.isFinite(q) && Number.isFinite(r);
          const entityType = String(entity?.entityType || 'unknown');
          const contentId = String(entity?.contentId || 'n/a');
          const instanceId = String(entity?.instanceId || 'n/a');
          const displayName = entity?.displayName || contentId;
          const team = entity?.team || (entityType === 'obstacle' || entityType === 'item' ? 'n/a (non-combat)' : 'n/a');
          const settingState = entity?.settingState || 'n/a';
          const isActiveRoom = roomId === this.activeRoomId;

          return `
            <div class="dungeon-entity-card ${isActiveRoom ? 'dungeon-entity-card--active-room' : ''}">
              <div class="dungeon-entity-card__title">
                <span>${escapeHtml(displayName)}</span>
                <span class="pill pill-muted">${escapeHtml(entityType)}</span>
              </div>
              <ul class="dungeon-entity-card__meta">
                <li><strong>Instance:</strong> ${escapeHtml(instanceId)}</li>
                <li><strong>Content ID:</strong> ${escapeHtml(contentId)}</li>
                <li><strong>Room:</strong> ${escapeHtml(roomId)}</li>
                <li><strong>Hex:</strong> ${hasHex ? `(${q}, ${r})` : 'n/a'}</li>
                <li><strong>Team:</strong> ${escapeHtml(team)}</li>
                <li><strong>Setting State:</strong> ${escapeHtml(settingState)}</li>
              </ul>
            </div>`;
        }).join('');
      }

      jsonEl.textContent = JSON.stringify(dungeon, null, 2);
    },

    /**
     * Resolve a reasonable entry hex for a previously visited room.
     * @param {string} roomId
     * @returns {{q:number, r:number}}
     */
    resolveVisitedRoomEntryHex: function (roomId) {
      const connections = this.getVisualConnections();
      const connection = connections.find((candidate) => {
        if (!candidate || candidate.is_passable === false) {
          return false;
        }
        return this.getConnectionRoomId(candidate, 'from') === roomId || this.getConnectionRoomId(candidate, 'to') === roomId;
      });

      if (connection) {
        const connectionHex = this.getConnectionRoomId(connection, 'from') === roomId
          ? this.getConnectionHex(connection, 'from')
          : this.getConnectionHex(connection, 'to');
        if (connectionHex && Number.isFinite(Number(connectionHex.q)) && Number.isFinite(Number(connectionHex.r))) {
          return {
            q: Number(connectionHex.q),
            r: Number(connectionHex.r),
          };
        }
      }

      const room = this.getVisualRooms()[roomId] || null;
      const entryHex = Array.isArray(room?.hexes)
        ? room.hexes.find((hex) => hex?.is_entry === true) || room.hexes[0] || null
        : null;
      const startQ = Number(room?.start_q ?? room?.entry_hex?.q ?? room?.spawn_hex?.q ?? entryHex?.q ?? 0);
      const startR = Number(room?.start_r ?? room?.entry_hex?.r ?? room?.spawn_hex?.r ?? entryHex?.r ?? 0);
      return { q: startQ, r: startR };
    },

    /**
     * Switch to a previously visited room in the current dungeon context.
     * @param {string} roomId
     * @returns {boolean}
     */
    navigateToVisitedRoom: function (roomId) {
      const hasTargetRoom = Boolean(this.getVisualRooms()[roomId]);
      if (!roomId || !hasTargetRoom || roomId === this.activeRoomId) {
        return false;
      }

      const nextHex = this.resolveVisitedRoomEntryHex(roomId);
      const selectedEntity = this.stateManager.get('selectedEntity');

      if (selectedEntity && Array.isArray(this.dungeonData?.entities)) {
        const identity = selectedEntity.getComponent?.('IdentityComponent');
        const combat = selectedEntity.getComponent?.('CombatComponent');
        const isPlayer = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');

        if (isPlayer || identity) {
          const entityRef = selectedEntity.dcEntityRef;
          for (const de of this.dungeonData.entities) {
            const deRef = de.instance_id || de.entity_instance_id;
            if (deRef === entityRef || (selectedEntity.dcCharacterId && de?.state?.metadata?.character_id == selectedEntity.dcCharacterId)) {
              de.placement = {
                room_id: roomId,
                hex: { q: Number(nextHex?.q || 0), r: Number(nextHex?.r || 0) },
              };
              break;
            }
          }

          const npcEntities = this.dungeonData.entities.filter((entity) =>
            entity.entity_type === 'npc' && entity?.state?.metadata?.team === 'ally'
          );
          const destQ = Number(nextHex?.q || 0);
          const destR = Number(nextHex?.r || 0);
          const offsets = [{ q: 1, r: 0 }, { q: -1, r: 0 }, { q: 0, r: 1 }, { q: 0, r: -1 }, { q: 1, r: -1 }, { q: -1, r: 1 }];
          npcEntities.forEach((npc, i) => {
            const offset = offsets[i % offsets.length];
            const npcQ = destQ + offset.q;
            const npcR = destR + offset.r;
            npc.placement = {
              room_id: roomId,
              hex: { q: npcQ, r: npcR },
            };
            this.persistLaunchLocationContext(roomId, npcQ, npcR, npc.instance_id || npc.entity_instance_id || null);
          });
        }
      }

      this.persistLaunchLocationContext(roomId, Number(nextHex?.q || 0), Number(nextHex?.r || 0), selectedEntity?.dcEntityRef || null);

      if (selectedEntity) {
        this.deselectEntity();
      }

      this.setActiveRoom(roomId);
      this.updateLaunchLocationContext(roomId, Number(nextHex?.q || 0), Number(nextHex?.r || 0));

      const destinationHex = this.findHexByCoords(Number(nextHex?.q), Number(nextHex?.r));
      if (destinationHex) {
        const previousSelectedHex = this.stateManager.get('selectedHex');
        if (previousSelectedHex && previousSelectedHex !== destinationHex) {
          this.onHexOut(previousSelectedHex);
        }
        this.setSelectedHex(destinationHex);
      }

      const newPlayerEntity = this.findLaunchPlayerEntity();
      if (newPlayerEntity) {
        this.selectEntity(newPlayerEntity);
        if (this.launchCharacter) {
          this.uiManager?.showLaunchCharacter?.(this.launchCharacter);
        }
      }

      return true;
    },

    /**
     * Resolve explicit navigation capabilities for a room from campaign navigation service data.
     * @param {string} [roomId]
     * @returns {Array<object>}
     */
    resolveNavigationCapabilities: function (roomId) {
      const activeRoomId = String(roomId || this.resolveActiveRoomId?.() || this.activeRoomId || '').trim();
      const rawCapabilities = Array.isArray(this.dungeonData?.navigation_capabilities)
        ? this.dungeonData.navigation_capabilities
        : null;
      if (!rawCapabilities) {
        if (!activeRoomId) {
          return [];
        }
        if (!(this._missingNavigationExitsWarnings instanceof Set)) {
          this._missingNavigationExitsWarnings = new Set();
        }
        if (!this._missingNavigationExitsWarnings.has(activeRoomId)) {
          this._missingNavigationExitsWarnings.add(activeRoomId);
          console.warn('[Navigation] Missing authoritative campaign navigation capabilities for active room', {
            activeRoomId,
            dungeonDataKeys: this.dungeonData && typeof this.dungeonData === 'object' ? Object.keys(this.dungeonData) : [],
          });
        }
        return [];
      }

      const normalizeHex = (hex) => {
        if (!hex || typeof hex !== 'object') {
          return null;
        }
        const q = Number(hex.q);
        const r = Number(hex.r);
        if (!Number.isFinite(q) || !Number.isFinite(r)) {
          return null;
        }
        return { q, r };
      };

      const normalizedCapabilities = rawCapabilities
        .map((capability) => {
          const targetRoomId = String(capability?.target_room_id || '').trim();
          const type = String(capability?.type || 'passage').trim() || 'passage';
          const blockedReason = String(capability?.blocked_reason || '').trim();
          const isDiscovered = Object.prototype.hasOwnProperty.call(capability || {}, 'is_discovered')
            ? Boolean(capability.is_discovered)
            : true;
          const isPassable = Object.prototype.hasOwnProperty.call(capability || {}, 'is_passable')
            ? Boolean(capability.is_passable)
            : true;
          const available = typeof capability?.available === 'boolean'
            ? capability.available
            : (blockedReason === '' && Boolean(targetRoomId) && isDiscovered && isPassable);
          const destinationType = String(capability?.destination_type || 'room').trim().toLowerCase() || 'room';
          const destinationId = String(capability?.destination_id || (destinationType === 'room' ? targetRoomId : '')).trim();
          const originHex = normalizeHex(capability?.origin_hex) || normalizeHex(this.getConnectionHex(capability, 'from'));
          const targetHex = normalizeHex(capability?.target_hex) || normalizeHex(this.getConnectionHex(capability, 'to'));

          return {
            connection_id: String(capability?.connection_id || `${activeRoomId || 'unknown'}__${targetRoomId || 'unknown'}`),
            origin_room_id: String(capability?.origin_room_id || activeRoomId || '').trim(),
            target_room_id: targetRoomId,
            target_room_name: String(capability?.target_room_name || capability?.to_room_name || '').trim(),
            destination_type: destinationType,
            destination_id: destinationId,
            type,
            available,
            blocked_reason: blockedReason || (available ? null : 'blocked'),
            is_discovered: isDiscovered,
            is_passable: isPassable,
            bidirectional: Object.prototype.hasOwnProperty.call(capability || {}, 'bidirectional')
              ? Boolean(capability.bidirectional)
              : type !== 'one_way',
            requires_interaction: Object.prototype.hasOwnProperty.call(capability || {}, 'requires_interaction')
              ? Boolean(capability.requires_interaction)
              : !isPassable,
            distance: Number.isFinite(Number(capability?.distance)) ? Math.max(0, Math.trunc(Number(capability.distance))) : 0,
            quest_reference: capability?.quest_reference === true,
            quest_ids: Array.isArray(capability?.quest_ids)
              ? capability.quest_ids.map((value) => String(value || '').trim()).filter(Boolean)
              : [],
            origin_hex: originHex,
            target_hex: targetHex,
            connection: capability,
          };
        })
        .filter((capability) => String(capability?.target_room_id || '').trim() !== '');
      if (!activeRoomId) {
        return normalizedCapabilities;
      }

      const roomScopedCapabilities = normalizedCapabilities.filter((capability) => {
        const originRoomId = String(capability?.origin_room_id || '').trim();
        return originRoomId === '' || originRoomId === activeRoomId;
      });
      if (roomScopedCapabilities.length > 0 || normalizedCapabilities.length === 0) {
        return roomScopedCapabilities;
      }

      // Preserve navigation continuity during brief room/capability skew windows
      // (for example, optimistic room updates before the refreshed bundle lands).
      return normalizedCapabilities;
    },

    /**
     * Resolve one room-transition capability from the clicked hex.
     * @param {number} q
     * @param {number} r
     * @returns {object|null}
     */
    resolveNavigationCapabilityAtHex: function (q, r) {
      return this.resolveNavigationCapabilities(this.activeRoomId).find((capability) => {
        const originHex = capability?.origin_hex;
        return capability?.available
          && originHex
          && Number(originHex.q) === q
          && Number(originHex.r) === r;
      }) || null;
    },

    /**
     * Try to transition to a connected room at a given hex.
     * @param {number} q - Axial q coordinate
     * @param {number} r - Axial r coordinate
     * @returns {boolean}
     */
    tryTransitionAtHex: function (q, r) {
      const capability = this.resolveNavigationCapabilityAtHex(q, r);
      if (!capability) {
        return false;
      }

      const nextRoomId = capability.target_room_id || null;
      const nextHex = capability.target_hex || null;
      const nextH3 = String(capability.target_h3_index_res14 || '').trim();
      const nextWorldId = String(capability.world_id || '').trim();
      const nextLevelId = Number.isInteger(Number(capability.target_level_id))
        ? Number(capability.target_level_id)
        : null;

      // Move the selected player entity's dungeon placement to the destination room/hex
      // so it persists across the room transition and re-renders in the new room.
      const selectedEntity = this.stateManager.get('selectedEntity');
      if (selectedEntity && Array.isArray(this.dungeonData?.entities)) {
        const identity = selectedEntity.getComponent?.('IdentityComponent');
        const combat = selectedEntity.getComponent?.('CombatComponent');
        const isPlayer = combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');

        if (isPlayer) {
          const entityRef = selectedEntity.dcEntityRef;
          // Update the dungeon payload entity placement to the new room.
          for (const de of this.dungeonData.entities) {
            const deRef = de.instance_id || de.entity_instance_id;
            if (deRef === entityRef || (selectedEntity.dcCharacterId && de?.state?.metadata?.character_id == selectedEntity.dcCharacterId)) {
              de.placement = {
                room_id: nextRoomId,
                h3_index_res14: nextH3 || undefined,
                world_id: nextWorldId || undefined,
                level_id: nextLevelId,
                hex: { q: Number(nextHex?.q || 0), r: Number(nextHex?.r || 0) },
              };
              break;
            }
          }

          // Also move ally NPCs to the new room (adjacent hexes).
          const npcEntities = this.dungeonData.entities.filter(e =>
            e.entity_type === 'npc' && e?.state?.metadata?.team === 'ally'
          );
          const destQ = Number(nextHex?.q || 0);
          const destR = Number(nextHex?.r || 0);
          const offsets = [{ q: 1, r: 0 }, { q: -1, r: 0 }, { q: 0, r: 1 }, { q: 0, r: -1 }, { q: 1, r: -1 }, { q: -1, r: 1 }];
          npcEntities.forEach((npc, i) => {
            const offset = offsets[i % offsets.length];
            const npcQ = destQ + offset.q;
            const npcR = destR + offset.r;
            npc.placement = {
              room_id: nextRoomId,
              h3_index_res14: nextH3 || undefined,
              world_id: nextWorldId || undefined,
              level_id: nextLevelId,
              hex: { q: npcQ, r: npcR },
            };
            this.persistLaunchLocationContext(nextRoomId, npcQ, npcR, npc.instance_id || npc.entity_instance_id || null);
          });

        }
      }

      this.persistLaunchLocationContext(nextRoomId, Number(nextHex?.q || 0), Number(nextHex?.r || 0), selectedEntity?.dcEntityRef || null);

      // Deselect current entity before switching rooms (will be re-selected after render).
      if (selectedEntity) {
        this.deselectEntity();
      }

      this.setActiveRoom(nextRoomId);
      this.updateLaunchLocationContext(nextRoomId, Number(nextHex?.q || 0), Number(nextHex?.r || 0));

      const destinationHex = this.findHexByCoords(Number(nextHex?.q), Number(nextHex?.r));
      if (destinationHex) {
        const previousSelectedHex = this.stateManager.get('selectedHex');
        if (previousSelectedHex && previousSelectedHex !== destinationHex) {
          this.onHexOut(previousSelectedHex);
        }
        this.setSelectedHex(destinationHex);
      }

      // Re-select the player entity in the new room after re-render.
      const newPlayerEntity = this.findLaunchPlayerEntity();
      if (newPlayerEntity) {
        this.selectEntity(newPlayerEntity);
        if (this.uiManager && this.launchCharacter) {
          this.uiManager.showLaunchCharacter(this.launchCharacter);
        }
      }

      console.log('Transitioned room:', this.activeRoomId, 'via connection', capability.connection_id);
      return true;
    },

    /**
     * Apply campaign launch context to initialize map state.
     */
    applyLaunchContext: function () {
      const context = this.launchContext || {};
      const hasContext = Boolean(
        (Number(context.campaign_id) > 0) ||
        context.room_id ||
        context.dungeon_level_id ||
        context.map_id
      );

      if (!hasContext) {
        return;
      }

      const startQ = Number.isFinite(Number(context.start_q)) ? Number(context.start_q) : 0;
      const startR = Number.isFinite(Number(context.start_r)) ? Number(context.start_r) : 0;
      const startHex = this.findHexByCoords(startQ, startR);

      if (startHex) {
        const previousSelectedHex = this.stateManager.get('selectedHex');
        if (previousSelectedHex && previousSelectedHex !== startHex) {
          this.onHexOut(previousSelectedHex);
        }
        this.setSelectedHex(startHex);
        this.refreshFogOfWar();
        console.log('Applied launch context start hex:', startQ, startR, context);
      } else {
        console.warn('Launch context start hex not found in current grid:', startQ, startR, context);
      }
    }

    ,

    /**
     * Render an in-map orientation reference on hex 7,2 using side labels.
     * Labels are aligned to flat-top hex edge centers: N, NE, SE, S, SW, NW.
     */
    renderOrientationReferenceHex: function () {
      if (!this.uiContainer) {
        return;
      }

      if (this._orientationReferenceOverlay) {
        this.uiContainer.removeChild(this._orientationReferenceOverlay);
        this._orientationReferenceOverlay.destroy({ children: true });
        this._orientationReferenceOverlay = null;
      }

      const referenceQ = 7;
      const referenceR = 2;
      const referenceHex = this.findHexByCoords(referenceQ, referenceR);
      if (!referenceHex || !this.isHexInActiveRoom(referenceQ, referenceR)) {
        return;
      }

      const overlay = new PIXI.Container();
      overlay.zIndex = 9050;
      overlay.interactive = false;
      overlay.eventMode = 'none';

      const center = this.axialToPixel(referenceQ, referenceR, this.config.hexSize);
      const radius = this.config.hexSize;

      const ring = new PIXI.Graphics();
      ring.lineStyle(2, 0x22c55e, 0.95);
      ring.beginFill(0x22c55e, 0.08);
      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = center.x + radius * Math.cos(angle);
        const y = center.y + radius * Math.sin(angle);
        if (i === 0) {
          ring.moveTo(x, y);
        } else {
          ring.lineTo(x, y);
        }
      }
      ring.closePath();
      ring.endFill();
      overlay.addChild(ring);

      const labels = [
        { text: 'N', angle: -Math.PI / 2, color: 0xe53e3e },
        { text: 'NE', angle: -Math.PI / 6, color: 0xe2e8f0 },
        { text: 'SE', angle: Math.PI / 6, color: 0xe2e8f0 },
        { text: 'S', angle: Math.PI / 2, color: 0xe2e8f0 },
        { text: 'SW', angle: (5 * Math.PI) / 6, color: 0xe2e8f0 },
        { text: 'NW', angle: -(5 * Math.PI) / 6, color: 0xe2e8f0 },
      ];

      labels.forEach(({ text, angle, color }) => {
        const edgeX = center.x + Math.cos(angle) * (radius * 0.88);
        const edgeY = center.y + Math.sin(angle) * (radius * 0.88);

        const tick = new PIXI.Graphics();
        tick.lineStyle(2, color, 0.95);
        tick.moveTo(center.x + Math.cos(angle) * (radius * 0.65), center.y + Math.sin(angle) * (radius * 0.65));
        tick.lineTo(edgeX, edgeY);
        overlay.addChild(tick);

        const label = new PIXI.Text(text, {
          fontFamily: 'Arial',
          fontSize: 10,
          fill: color,
          fontWeight: 'bold',
          stroke: 0x0f172a,
          strokeThickness: 3,
          align: 'center',
        });
        label.anchor.set(0.5);
        label.x = center.x + Math.cos(angle) * (radius * 1.22);
        label.y = center.y + Math.sin(angle) * (radius * 1.22);
        overlay.addChild(label);
      });

      const title = new PIXI.Text('Orientation Ref', {
        fontFamily: 'Arial',
        fontSize: 9,
        fill: 0x86efac,
        fontWeight: 'bold',
        stroke: 0x0f172a,
        strokeThickness: 2,
      });
      title.anchor.set(0.5);
      title.x = center.x;
      title.y = center.y;
      overlay.addChild(title);

      this.uiContainer.addChild(overlay);
      this._orientationReferenceOverlay = overlay;
    }

    ,

    /**
     * Find best player entity candidate for launch hydration.
     * Prefers a player-team entity on the launch start hex.
     * @returns {Entity|null}
     */
    findLaunchPlayerEntity: function () {
      if (!this.entityManager) {
        return null;
      }

      const entities = this.entityManager.getEntitiesWith('PositionComponent');
      if (!Array.isArray(entities) || !entities.length) {
        return null;
      }

      const playerEntities = entities.filter((entity) => {
        const combat = entity.getComponent('CombatComponent');
        if (combat) {
          return combat?.isPlayerTeam ? combat.isPlayerTeam() : (combat?.team === Team.PLAYER || combat?.team === 'player');
        }

        const entityType = String(entity?.dcEntityType || entity?.dcStatePayload?.entity_type || '').toLowerCase();
        const metadata = entity?.dcStatePayload?.state?.metadata || entity?.dcStatePayload?.metadata || {};
        const metadataTeam = String(metadata.team || '').toLowerCase();
        const launchCharacterId = Number(this.resolveLaunchCharacterStateId?.() || 0);
        const campaignCharacterId = Number(metadata.campaign_character_id || metadata.character_id || entity?.dcCharacterId || 0);

        return entityType === 'player_character'
          || metadataTeam === 'player'
          || (launchCharacterId > 0 && campaignCharacterId === launchCharacterId);
      });

      if (!playerEntities.length) {
        return null;
      }

      const preferredPlayerEntities = playerEntities.filter((entity) => {
        const entityRef = String(
          entity?.dcEntityRef ||
          entity?.dcEntityInstanceId ||
          entity?.instanceId ||
          entity?.id ||
          ''
        ).trim().toLowerCase();
        const entityType = String(entity?.dcEntityType || entity?.dcStatePayload?.entity_type || '').trim().toLowerCase();
        const metadata = entity?.dcStatePayload?.state?.metadata || entity?.dcStatePayload?.metadata || {};
        const followerKind = String(metadata?.follower_kind || metadata?.bond_contract?.follower_kind || '').trim().toLowerCase();
        const roleKind = String(
          metadata?.role ||
          metadata?.bond_contract?.role ||
          entity?.dcStatePayload?.role ||
          entity?.dcStatePayload?.state?.role ||
          ''
        ).trim().toLowerCase();
        const isFollowerLike = entityRef.startsWith('familiar-')
          || entityRef.startsWith('companion-')
          || entityRef.startsWith('follower-')
          || followerKind === 'familiar'
          || followerKind === 'companion'
          || followerKind === 'follower'
          || roleKind.includes('familiar')
          || roleKind.includes('companion')
          || roleKind.includes('follower');
        if (isFollowerLike) {
          return false;
        }
        const campaignCharacterId = Number(metadata.campaign_character_id || metadata.character_id || entity?.dcCharacterId || 0);
        return entityType === 'player_character'
          || (launchCharacterId > 0 && campaignCharacterId === launchCharacterId);
      });
      const launchCandidates = preferredPlayerEntities.length ? preferredPlayerEntities : playerEntities;

      const startQ = Number.isFinite(Number(this.launchContext?.start_q)) ? Number(this.launchContext.start_q) : 0;
      const startR = Number.isFinite(Number(this.launchContext?.start_r)) ? Number(this.launchContext.start_r) : 0;
      const onStartHex = launchCandidates.find((entity) => {
        const pos = entity.getComponent('PositionComponent');
        return pos && pos.q === startQ && pos.r === startR;
      });

      return onStartHex || launchCandidates[0] || null;
    }

    ,

    resolveLaunchCharacterStateId: function () {
      return Number(
        this.launchCharacter?.id ||
        this.launchCharacter?.characterId ||
        this.launchCharacter?.character_id ||
        this.launchContext?.character_id ||
        0
      );
    }

    ,

    resolveLaunchCharacterRuntimeContext: function () {
      const selectedEntity = this.stateManager?.get('selectedEntity');
      const selectedCharacterId = Number(selectedEntity?.dcCharacterId || selectedEntity?.dcStatePayload?.metadata?.character_id || 0);
      const launchCharacterId = this.resolveLaunchCharacterStateId();
      const selectedInstanceId = selectedEntity?.dcEntityRef || selectedEntity?.dcEntityInstanceId || null;
      return {
        campaignId: this.resolveCampaignId(),
        characterId: selectedCharacterId || launchCharacterId || null,
        instanceId: launchCharacterId > 0 && selectedCharacterId === launchCharacterId ? selectedInstanceId : (this.launchCharacter?.instanceId || null),
        roomId: this.resolveActiveRoomId(),
      };
    }

    ,

    syncLaunchCharacterRuntimeFromEntity: function (entity) {
      if (!entity || !this.launchCharacter || !this.uiManager) {
        return;
      }

      const launchCharacterId = this.resolveLaunchCharacterStateId();
      const entityCharacterId = Number(entity?.dcCharacterId || entity?.dcStatePayload?.metadata?.character_id || 0);
      if (launchCharacterId <= 0 || entityCharacterId !== launchCharacterId) {
        return;
      }

      const nextResources = extractRuntimeResourcesFromEntityState(
        entity?.dcStatePayload,
        this.launchCharacter?.resources || {}
      );
      if (!nextResources) {
        return;
      }

      this.launchCharacter = {
        ...this.launchCharacter,
        resources: nextResources,
        instanceId: this.launchCharacter?.instanceId || entity?.dcEntityRef || null,
      };
      this.characterData = this.launchCharacter;
      this.uiManager.showLaunchCharacter(this.launchCharacter);
    }

    ,

    applySuccessfulSpellCast: function (entity, result, spellParams = {}) {
      if (!this.launchCharacter || !this.uiManager) {
        return;
      }

      const launchCharacterId = this.resolveLaunchCharacterStateId();
      const entityCharacterId = Number(entity?.dcCharacterId || entity?.dcStatePayload?.metadata?.character_id || 0);
      if (launchCharacterId <= 0 || entityCharacterId !== launchCharacterId) {
        return;
      }

      const castResult = (result && typeof result.result === 'object')
        ? result.result
        : ((result && typeof result.action_result === 'object') ? result.action_result : (result || {}));
      const isFocusSpell = Boolean(castResult.is_focus_spell ?? spellParams.is_focus_spell);
      const slotRank = Number(
        castResult.cast_at_level ??
        spellParams.cast_at_level ??
        castResult.spell_level ??
        spellParams.spell_level ??
        0
      );

      const nextResources = {
        ...(this.launchCharacter?.resources || {}),
        spellSlots: normalizeDisplayedSpellSlots(
          this.launchCharacter?.resources?.spellSlots,
          this.launchCharacter?.spells?.slots
        ),
      };

      if (isFocusSpell) {
        const currentFocus = Number(nextResources.focusPoints?.current ?? nextResources.focusPoints?.max ?? 0);
        const maxFocus = Number(nextResources.focusPoints?.max ?? currentFocus);
        nextResources.focusPoints = {
          current: Math.max(0, currentFocus - 1),
          max: Math.max(0, maxFocus),
        };
      } else if (slotRank > 0) {
        const slotKey = String(slotRank);
        const currentSlot = nextResources.spellSlots?.[slotKey] || { current: 0, max: 0 };
        nextResources.spellSlots = {
          ...(nextResources.spellSlots || {}),
          [slotKey]: {
            current: Math.max(0, Number(currentSlot.current ?? currentSlot.max ?? 0) - 1),
            max: Math.max(0, Number(currentSlot.max ?? currentSlot.current ?? 0)),
          },
        };
      }

      if (entity?.dcStatePayload && typeof entity.dcStatePayload === 'object') {
        const payload = entity.dcStatePayload;
        const nestedState = payload.state && typeof payload.state === 'object' ? payload.state : null;
        const slotSource = (payload.spell_slots && typeof payload.spell_slots === 'object')
          ? payload.spell_slots
          : ((nestedState?.spell_slots && typeof nestedState.spell_slots === 'object') ? nestedState.spell_slots : null);
        if (isFocusSpell) {
          if (payload.focus_points != null) {
            payload.focus_points = Math.max(0, Number(payload.focus_points) - 1);
          } else if (nestedState?.focus_points != null) {
            nestedState.focus_points = Math.max(0, Number(nestedState.focus_points) - 1);
          }
        } else if (slotSource && slotRank > 0) {
          const slotKey = String(slotRank);
          const slotState = slotSource[slotKey] || { max: 0, used: 0 };
          slotSource[slotKey] = {
            ...slotState,
            used: Math.max(0, Number(slotState.used ?? 0) + 1),
          };
        }
      }

      this.launchCharacter = {
        ...this.launchCharacter,
        resources: nextResources,
        instanceId: this.launchCharacter?.instanceId || entity?.dcEntityRef || null,
      };
      this.characterData = this.launchCharacter;
      this.uiManager.showLaunchCharacter(this.launchCharacter);
    }

    ,

    hydrateLaunchCharacterSheet: function () {
      if (!this.uiManager) {
        return;
      }

      const hasAuthoritativeState = Boolean(
        this.launchCharacter?.basicInfo
        || this.launchCharacter?.resources
        || this.launchCharacter?.metadata
      );
      if (hasAuthoritativeState) {
        this.uiManager.showLaunchCharacter(this.launchCharacter);
      }

      const characterStateId = this.resolveLaunchCharacterStateId();
      if (characterStateId > 0 && this.lastCharacterStateRequestId !== characterStateId) {
        this.lastCharacterStateRequestId = characterStateId;
        this.loadCharacterFromApi(characterStateId);
      }
    }

    ,

    /**
     * Select launch player entity to hydrate character sheet.
     * @returns {boolean}
     */
    applyLaunchCharacterSelection: function () {
      this.hydrateLaunchCharacterSheet();

      if (!this.stateManager) {
        return false;
      }

      if (this.stateManager.get('selectedEntity')) {
        return true;
      }

      const hasCampaignContext = Number(this.launchContext?.campaign_id || 0) > 0;
      if (!hasCampaignContext) {
        return false;
      }

      const entity = this.findLaunchPlayerEntity();
      if (!entity) {
        return false;
      }

      this.selectEntity(entity);

      return true;
    }

    ,

    /**
     * Populate character sheet from launch character context when no entity is selected.
     */
    applyLaunchCharacterSummary: function () {
      if (!this.uiManager || !this.stateManager) {
        return;
      }

      if (this.stateManager.get('selectedEntity')) {
        return;
      }

      const hasCampaignContext = Number(this.launchContext?.campaign_id || 0) > 0;

      if (!hasCampaignContext) {
        return;
      }

      this.hydrateLaunchCharacterSheet();
    }

    ,

    /**
     * Load full character state from API and display in character sheet.
     */
    loadCharacterFromApi: function (characterId) {
      if (!characterId || !this.uiManager) {
        return Promise.resolve(null);
      }

      const runtimeContext = this.resolveLaunchCharacterRuntimeContext();
      const query = new URLSearchParams();
      if (runtimeContext.campaignId) {
        query.set('campaignId', String(runtimeContext.campaignId));
      }
      if (runtimeContext.instanceId) {
        query.set('instanceId', runtimeContext.instanceId);
      }
      const url = `/api/character/${characterId}/state${query.toString() ? `?${query.toString()}` : ''}`;
      
      return fetch(url)
        .then(response => {
          if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
          }
          return response.json();
        })
        .then(data => {
          if (data.success && data.data) {
            this.launchCharacter = {
              ...data.data,
              id: Number(data.data.characterId || data.data.id || characterId) || characterId,
              instanceId: data.data.instanceId || runtimeContext.instanceId || null,
            };
            this.characterData = this.launchCharacter;
            this.uiManager.showLaunchCharacter(this.launchCharacter);
            this.syncLaunchCharacterRuntimeFromEntity(this.stateManager?.get('selectedEntity'));
            this.uiManager.refreshActionRail();
          }
        })
        .catch(error => {
          console.log('Character API load optional; demo continues:', error);
          return null;
        });
    }
  };

})(Drupal, once);
