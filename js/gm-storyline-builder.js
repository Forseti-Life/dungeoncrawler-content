import {
  appendEditorGmMessage,
  appendEditorGmNextSteps,
  buildEditorGmRequest,
  editorGmMessageClass,
  renderEditorGmClarification,
  renderEditorGmToolCalls,
  shouldSubmitEditorGmKey,
  bindEditorGmComposer,
  rememberEditorGmMessage,
} from './v2/editor/EditorGmChatClient.js?v=20261221-chat-history-1';
import { StorylineFlowGraph } from './v2/editor/StorylineFlowGraph.js?v=20261119-object-editor-cleanup-1';

(function (Drupal, once, drupalSettings) {
  'use strict';

  function parseLines(raw) {
    return String(raw || '')
      .split('\n')
      .map((line) => line.trim())
      .filter((line) => line !== '');
  }

  function plainTextFromEncoded(value) {
    const textarea = document.createElement('textarea');
    textarea.innerHTML = String(value || '');
    return textarea.value;
  }

  function scopedFindingStep(finding) {
    const refType = String(finding?.object_ref?.type || finding?.entity_type || '').toLowerCase();
    if (['task', 'approach', 'objective', 'choice', 'branch', 'branch_choice', 'decision'].includes(refType)) return 2;
    if (refType === 'institution') return 3;
    if (['actor', 'contact'].includes(refType)) return 4;
    if (['district', 'room', 'dungeon'].includes(refType)) return 5;
    if (refType === 'world') return 5;
    if (refType === 'item') return 6;
    const path = String(finding?.path || '');
    if (path.startsWith('/process_flow') || path.startsWith('/objectives')) return 2;
    if (path.startsWith('/institutions')) return 3;
    if (path.startsWith('/actors')) return 4;
    if (path.startsWith('/districts') || path.startsWith('/rooms') || path.startsWith('/dungeons')) return 5;
    if (path.startsWith('/world')) return 5;
    if (path.startsWith('/items')) return 6;
    return 7;
  }

  function matchReviewableWarning(status, message, finding) {
    const rows = status?.reviewable_warnings || {};
    const findingId = String(finding?.id || '');
    if (findingId && Object.prototype.hasOwnProperty.call(rows, findingId)) {
      return [findingId, rows[findingId]];
    }
    const entries = Object.entries(rows);
    const exact = entries.filter(([, row]) => String(row?.message || '').trim() === String(message).trim());
    const code = String(finding?.code || '');
    return exact.find(([, row]) => !code || !row?.code || String(row.code) === code) || exact[0] || [];
  }

  function validationFindingsForStep(status, step) {
    const normalizeMessage = (value) => String(value || '')
      .trim()
      .toLowerCase()
      .replace(/^error:\s*/u, '')
      .replace(/^warning:\s*/u, '')
      .replace(/\s+/gu, ' ');
    const stages = Array.isArray(status?.validation_stages) ? status.validation_stages : [];
    const mapping = {
      1: ['schema', 'definition_completeness'],
      2: ['questline_progression', 'narrative_analysis', 'navigation_progression', 'objective_control_chain', 'task_contracts', 'objective_playability', 'authored_questline_edges'],
      3: ['actor_character_sheets'],
      4: ['actor_character_sheets'],
      5: ['district_contracts', 'authored_room_district_bindings', 'district_room_validation', 'world_placement'],
      6: ['cross_references', 'entity_type_contracts', 'entity_linkage'],
      7: [],
      8: [],
    };
    const ownedStages = new Set(Object.values(mapping).flat());
    mapping[7] = stages
      .map((stage) => String(stage?.stage || ''))
      .filter((stage) => stage && !ownedStages.has(stage));
    const messages = [];
    stages.filter((stage) => (mapping[step] || []).includes(String(stage?.stage || ''))).forEach((stage) => {
      const findingsByMessage = new Map();
      (stage.findings || []).forEach((finding) => {
        if (finding && typeof finding === 'object' && typeof finding.message === 'string') {
          findingsByMessage.set(finding.message, finding);
        }
      });
      const stageMessages = new Set();
      (stage.errors || []).forEach((message) => {
        stageMessages.add(normalizeMessage(message));
        messages.push({
          severity: 'error',
          message,
          finding: findingsByMessage.get(String(message)) || null,
        });
      });
      (stage.warnings || []).forEach((message) => {
        stageMessages.add(normalizeMessage(message));
        messages.push({
          severity: 'warning',
          message,
          finding: findingsByMessage.get(String(message)) || null,
        });
      });
      // Accepted or scoped findings stay visible even when the server filters
      // them out of the plain warnings list.
      findingsByMessage.forEach((finding, message) => {
        if (stageMessages.has(normalizeMessage(message))) return;
        messages.push({
          severity: finding.severity === 'error' ? 'error' : 'warning',
          message,
          finding,
        });
      });
    });
    Object.values(status?.reviewable_warnings || {}).forEach((row) => {
      if (typeof row?.message !== 'string') return;
      const message = row.message;
      if (Number(step) !== 7 && scopedFindingStep(row) !== Number(step)) return;
      if (messages.some((entry) => String(entry.message).trim() === message.trim())) return;
      messages.push({ severity: 'warning', message, finding: row });
    });
    const filtered = Number(step) === 3
      ? messages.filter(({ message }) => /institution/i.test(message))
      : Number(step) === 4
        ? messages.filter(({ message }) => !/institution/i.test(message))
        : messages;
    return Array.from(new Map(filtered.map((finding) => [
      `${finding.severity}:${finding.message}`,
      finding,
    ])).values());
  }

  function renderCurrentState(status, elements) {
    const current = status && typeof status === 'object' ? status : {};
    const {
      percent: storylineStatusPercent,
      progress: storylineStatusProgress,
      validity: storylineStatusValidity,
      attestation: storylineStatusAttestation,
      focus: storylineStatusFocus,
      counts: storylineStatusCounts,
      tabs: storylineStatusTabs,
      pending: storylineStatusPending,
      missing: storylineStatusMissing,
      next: storylineStatusNext,
    } = elements;
    elements.setWarningStatus?.(current);
    const percent = Number(current.completion_percent || 0);
    if (storylineStatusPercent) {
      storylineStatusPercent.textContent = `${percent}%`;
    }
    if (storylineStatusProgress) {
      storylineStatusProgress.value = percent;
      storylineStatusProgress.textContent = `${percent}%`;
    }
    if (storylineStatusValidity) {
      storylineStatusValidity.textContent = current.draft_id
        ? current.canonical_valid
          ? `Valid · ${Number(current.warning_count || 0)} warnings`
          : `${Number(current.error_count || 0)} validation errors`
        : 'No draft';
    }
    if (storylineStatusAttestation) {
      storylineStatusAttestation.textContent = !current.draft_id
        ? 'Not evaluated'
        : current.object_publication_attestation === 'published'
          ? 'Published; publication attestation complete.'
          : current.object_publication_attestation === 'draft_changes_pending'
            ? '0% published; draft changes are not published.'
            : 'Not verified; full publication checks are not yet available.';
    }
    if (storylineStatusFocus) {
      const currentStage = Number(current.current_stage || 1);
      const stageRows = Array.isArray(current.stages) ? current.stages : [];
      const activeStage = stageRows.find((row) => Number(row?.stage || 0) === currentStage);
      storylineStatusFocus.textContent = current.draft_id
        ? (activeStage
          ? `Stage ${currentStage} of 8: ${String(activeStage.label || '')}`
          : `Stage ${currentStage} of 8`)
        : 'Stage 1 of 8: Title, Description, Premise';
    }
    if (storylineStatusCounts) {
      const counts = current.counts || {};
      storylineStatusCounts.textContent = `${Number(counts.scenes || 0)} scenes · ${Number(counts.conflicts || 0)} conflicts · ${Number(counts.narrative_beats_complete || 0)}/6 beats authored · ${Number(counts.adventure_requirements_complete || 0)}/4 adventure requirements authored · ${Number(counts.progression_checks_deferred || 0)} checks deferred`;
    }
    if (storylineStatusTabs) {
      const stages = new Map(
        (Array.isArray(current.stages) ? current.stages : [])
          .map((stage) => [Number(stage.stage || 0), stage]),
      );
      storylineStatusTabs.forEach((tab) => {
        const step = Number(tab.getAttribute('data-step-tab') || 0);
        const stage = stages.get(step);
        const currentStage = Number(current.current_stage || 1);
        const copy = tab.querySelector('.character-setup-page__tab-copy');
        let status = copy?.querySelector('[data-step-tab-status]');
        if (copy && !status) {
          status = document.createElement('span');
          status.className = 'character-setup-page__tab-status';
          status.setAttribute('data-step-tab-status', '');
          copy.appendChild(status);
        }
        const complete = stage?.complete === true;
        tab.classList.toggle('is-complete', complete);
        tab.classList.toggle('is-active', step === currentStage);
        if (step === currentStage) {
          tab.setAttribute('aria-current', 'step');
        } else {
          tab.removeAttribute('aria-current');
        }
        if (status) {
          if (stage) {
            let statusText = `${Number(stage.completion_percent || 0)}% · ${complete ? 'Complete' : (step === currentStage ? 'Current' : 'In progress')}`;
            if (step === 7) {
              const acceptedWarnings = Number(current.accepted_warning_count || 0);
              const openWarnings = Number(current.open_warning_count || 0);
              const totalWarnings = acceptedWarnings + openWarnings;
              if (Number(current.error_count || 0) === 0 && totalWarnings > 0) {
                statusText += ` · ${acceptedWarnings}/${totalWarnings} warnings reviewed`;
              }
            }
            status.textContent = statusText;
          } else {
            status.textContent = step === 8
              ? (current.canonical_valid ? 'Ready to review' : 'Review pending')
              : 'Not started';
          }
        }
      });
    }
    if (storylineStatusNext) {
      storylineStatusNext.replaceChildren();
      const normalizeStep = (value) => {
        const text = String(value || '').trim();
        if (text === '') return '';
        if (/^How should I address the next validation error/i.test(text)) {
          return 'Resolve the first validation error listed under the current stage worklist.';
        }
        if (/^How should I handle the next validation warning/i.test(text)) {
          return 'Resolve or accept the first validation warning listed under the current stage worklist.';
        }
        if (/^Is the updated storyline ready for canonical review/i.test(text)) {
          return 'Run final validation and publish when no blocking errors remain.';
        }
        return text;
      };
      const nextSteps = Array.isArray(current.next_steps) ? current.next_steps.map(normalizeStep).filter(Boolean) : [];
      const values = current.draft_id
        ? (nextSteps.length > 0
          ? nextSteps
          : [Number(current.error_count || 0) > 0
            ? 'Resolve the first validation error listed under the current stage worklist.'
            : Number(current.warning_count || 0) > 0
              ? 'Resolve or accept the first validation warning listed under the current stage worklist.'
              : 'Run final validation and publish when no blocking errors remain.'])
        : ['Create or load a draft.'];
      values.forEach((value) => {
        const item = document.createElement('li');
        item.textContent = value;
        storylineStatusNext.appendChild(item);
      });
    }
    if (storylineStatusMissing) {
      storylineStatusMissing.replaceChildren();
      const missing = (Array.isArray(current.checklist) ? current.checklist : [])
        .filter((check) => check?.deferrable === true
          && check.complete !== true
          && check.deferred !== true);
      const values = current.draft_id
        ? (missing.length > 0 ? missing : [{ label: 'All recommended content is authored or deferred.' }])
        : ['Create or load a draft.'];
      values.forEach((check) => {
        const item = document.createElement('li');
        if (typeof check === 'string') {
          item.textContent = check;
          storylineStatusMissing.appendChild(item);
          return;
        }
        const row = document.createElement('span');
        row.className = 'gm-storyline-status__recommendation';
        const label = document.createElement('span');
        label.textContent = String(check.label || '');
        row.appendChild(label);
        if (check.id && elements.onDeferRecommended) {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-sm gm-storyline-status__defer';
          button.textContent = 'Defer';
          button.dataset.deferContentId = check.id;
          button.disabled = false;
          button.addEventListener('click', () => elements.onDeferRecommended(check, current));
          row.appendChild(button);
        }
        item.appendChild(row);
        const recommendation = String(check.recommendation || '').trim()
          || validationGuidanceForLabel(check.label);
        if (recommendation) {
          const guidance = document.createElement('p');
          guidance.className = 'gm-storyline-status__guidance';
          guidance.textContent = recommendation;
          item.appendChild(guidance);
        }
        storylineStatusMissing.appendChild(item);
      });
    }
    if (storylineStatusPending) {
      const pending = Array.isArray(current.pending_publication) ? current.pending_publication : [];
      storylineStatusPending.replaceChildren();
      if (pending.length === 0) {
        const item = document.createElement('li');
        item.textContent = current.draft_id
          ? 'No draft objects are pending publication.'
          : 'Create or load a draft.';
        storylineStatusPending.appendChild(item);
      }
      pending.forEach((entry) => {
        const item = document.createElement('li');
        item.textContent = String(
          entry?.message
          || `${entry?.entity_type || 'Object'} ${entry?.entity_id || ''} is pending publication.`,
        ).trim();
        storylineStatusPending.appendChild(item);
      });
    }
    elements.refreshSiteProgress?.();
    elements.refreshValidationSections?.(current);
    elements.refreshWorldStatus?.(current);
    elements.refreshObjectLists?.();
  }

  // ---- Object validation check helpers ----
  const validationObjectKinds = {
    actor: ['actors', 'actor_id'],
    dungeon: ['dungeons', 'dungeon_id'],
    room: ['rooms', 'room_id'],
    item: ['items', 'item_id'],
    institution: ['institutions', 'institution_id'],
    task: ['tasks', 'task_id'],
    objective: ['objectives', 'objective_id'],
  };

  function normalizeValidationCheckState(value) {
    const state = String(value ?? '').trim().toLowerCase();
    if (['pass', 'passed', 'ok', 'complete', 'completed', 'valid', 'true'].includes(state)) return 'pass';
    if (['warn', 'warning', 'warned'].includes(state)) return 'warn';
    if (['na', 'n/a', 'not_applicable', 'not-applicable', 'skipped', 'deferred'].includes(state)) return 'na';
    return 'fail';
  }

  function humanizeValidationCheckKey(value) {
    const clean = String(value || '').replace(/^[a-z_]+:/i, '').replace(/[_:-]+/g, ' ').trim();
    return clean ? clean.charAt(0).toUpperCase() + clean.slice(1) : '';
  }

  function humanizeOutlineId(value, fallback = '') {
    const raw = String(value || '').trim();
    if (!raw) return fallback;
    const machinePrefixes = new Set(['storyline', 'draft', 'quest', 'task', 'objective', 'approach', 'way', 'choice', 'decision', 'scene', 'chapter', 'room', 'item']);
    const tokens = raw
      .replace(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/gi, ' ')
      .split(/[-_\s]+/)
      .filter(Boolean);
    const isMachineSuffix = (token) => /^[0-9a-f]{4,}$/i.test(token)
      && (/[a-f]/i.test(token) || token.length >= 6);
    if (tokens.length && isMachineSuffix(tokens[tokens.length - 1])) {
      tokens.pop();
    }
    while (tokens.length > 1 && machinePrefixes.has(tokens[0].toLowerCase()) && !/^\d+$/.test(tokens[1])) {
      tokens.shift();
    }
    const clean = tokens.join(' ');
    if (!clean) return fallback;
    return clean.charAt(0).toUpperCase() + clean.slice(1);
  }

  function humanizeOutlineLabel(value, fallback = '') {
    const humanized = humanizeOutlineId(value, '');
    if (!humanized || /^\d+$/.test(humanized) || /^(?=.*\d)[0-9a-f]{6,}$/i.test(humanized)) {
      return fallback;
    }
    return humanized;
  }

  function plainValidationMessage(message, finding = null) {
    const raw = String(message || '').trim();
    if (!raw) return '';
    const code = String(finding?.code || '');
    const missingPin = raw.match(/^Linked quest '([^']+)' is missing a pinned canonical quest version\.?$/u);
    const unavailablePin = raw.match(/^Linked quest '([^']+)' pinned version '([^']+)' is unavailable in canonical quest publications\.?$/u);
    if (code === 'linked_quest_pin_unavailable' || missingPin || unavailablePin) {
      const questId = String(finding?.quest_id || missingPin?.[1] || unavailablePin?.[1] || '').trim();
      const questName = questId ? humanizeOutlineLabel(questId, questId) : 'A linked quest';
      if (unavailablePin || /pinned version '.*' is unavailable/i.test(raw)) {
        const version = String(finding?.version || unavailablePin?.[2] || '').trim();
        return `Linked quest "${questName}" refers to published version ${version || 'unknown'}, which is no longer available. Republish that quest or update the link to an available version.`;
      }
      return `Linked quest "${questName}" does not record which published version of the quest the storyline uses. Save and validate the draft so the storyline owns the quest, or ask the GM to replace the stale quest link with the current task quest.`;
    }
    const pinMatch = code.match(/_(pin_missing|pin_invalid|pin_quarantined|pin_retired|target_pin_missing|target_pin_invalid)$/u);
    if (pinMatch) {
      const pinIssue = pinMatch[1];
      const family = String(finding?.family || '').trim().toLowerCase() || (
        code.includes('item') ? 'item'
          : code.includes('actor') ? 'actor'
            : code.includes('task') ? 'task'
              : code.includes('quest') ? 'quest'
                : 'linked object'
      );
      const rawId = String(
        finding?.item_id || finding?.actor_id || finding?.task_id || finding?.quest_id || finding?.target_id || '',
      ).trim();
      const label = rawId
        ? `The ${family} "${humanizeOutlineLabel(rawId, rawId)}"`
        : `The ${family}`;
      const version = String(finding?.version || '').trim() || 'unknown';
      if (pinIssue === 'pin_missing' || pinIssue === 'target_pin_missing') {
        return `${label} does not record which published version is used. Republish the ${family} or save and validate the draft so its version can be pinned.`;
      }
      if (pinIssue === 'pin_quarantined') {
        return `${label} refers to published version ${version}, which is quarantined. Republish the ${family} or update the link to an available version.`;
      }
      if (pinIssue === 'pin_retired') {
        return `${label} refers to published version ${version}, which is retired. Update the link to an available version and validate the draft again.`;
      }
      return `${label} refers to published version ${version}, which cannot be resolved. Republish the ${family} or update the link to an available version.`;
    }
    return raw;
  }

  function formatPublicationFailureMessage(raw, findings = []) {
    const text = String(raw || '').trim()
      .replace(/^Publication failed:\s*/i, '')
      .replace(/^Storyline definition failed validation:\s*/i, '');
    if (!text) return 'Publication failed.';
    const findingsByMessage = new Map();
    (Array.isArray(findings) ? findings : []).forEach((finding) => {
      if (finding && typeof finding === 'object' && typeof finding.message === 'string') {
        findingsByMessage.set(finding.message.trim(), finding);
      }
    });
    const parts = text.split(/\s*;\s*(?=Linked quest |Quest |Actor |District |Scene |Objective |Item |Institution |Published |Pinned |The |\[)/u);
    return Array.from(new Set(parts.map((part) => plainValidationMessage(part, findingsByMessage.get(part.trim()))).filter(Boolean)))
      .join(' ');
  }

  const validationStageLabels = {
    schema: 'Storyline structure',
    definition_completeness: 'Definition completeness',
    cross_references: 'Cross references',
    questline_progression: 'Quest progression',
    narrative_analysis: 'Narrative analysis',
    navigation_progression: 'Navigation progression',
    objective_control_chain: 'Objective control chain',
    entity_type_contracts: 'Entity type contracts',
    task_contracts: 'Quest contracts',
    objective_playability: 'Objective playability',
    entity_linkage: 'Entity links',
    district_contracts: 'District contracts',
    authored_room_district_bindings: 'Room and district bindings',
    storyline_dependencies: 'Storyline dependencies',
    actor_character_sheets: 'Actor sheets',
    district_room_validation: 'District and room validation',
    world_placement: 'World placement',
    authored_questline_edges: 'Questline connections',
    id_integrity: 'Identifier integrity',
    draft_materialization: 'Draft materialization',
    status_refresh: 'Status refresh',
    validation: 'Validation',
    stage_two_flow: 'Flow checks',
    draft_save: 'Draft save',
    warning_review: 'Warning review',
  };

  function validationStageLabel(value) {
    const key = String(value || '').trim().toLowerCase();
    if (!key || key === 'unknown_stage') return 'Validation';
    if (Object.hasOwn(validationStageLabels, key)) return validationStageLabels[key];
    return humanizeValidationCheckKey(key) || 'Validation';
  }

  function validationCheckIsImage(check) {
    const type = String(check?.check_type || check?.type || '').toLowerCase();
    const checkId = String(check?.check_id || check?.id || '');
    const code = String(check?.finding_code || check?.code || '').toLowerCase();
    return type === 'image'
      || code === 'generated_image_missing'
      || checkId.startsWith('image:');
  }

  function validationCheckIsFlow(check) {
    const type = String(check?.check_type || check?.type || '').toLowerCase();
    const checkId = String(check?.check_id || check?.id || '');
    const code = String(check?.finding_code || check?.code || '').toLowerCase();
    return type === 'flow'
      || checkId.startsWith('flow:')
      || checkId.startsWith('canonical:flow:')
      || /(^|_)flow(_|$)/.test(code);
  }

  function validationCheckIsLegacy(checkOrType) {
    const check = typeof checkOrType === 'string' ? { check_type: checkOrType } : checkOrType;
    return String(check?.check_type || check?.type || '').toLowerCase() === 'legacy';
  }

  function normalizeValidationCheckResolution(raw) {
    const value = String(raw || '').trim().toLowerCase();
    return ['creative', 'automated', 'editorial'].includes(value) ? value : '';
  }

  function validationCheckResolution(check) {
    if (!check) return null;
    const explicit = normalizeValidationCheckResolution(check.resolution);
    if (explicit) return explicit;
    if (validationCheckIsImage(check) && check.state !== 'na' && !validationCheckIsLegacy(check)) return 'creative';
    return null;
  }

  function normalizeValidationCheck(entry, index, legacyKey) {
    if (!entry || typeof entry !== 'object') {
      return null;
    }
    const legacyBoolean = typeof entry.legacyValue === 'boolean';
    const rawState = entry.state ?? entry.status;
    let state;
    if (rawState !== undefined && rawState !== null && String(rawState) !== '') {
      state = normalizeValidationCheckState(rawState);
    } else if (entry.applicable === false) {
      state = 'na';
    } else if (legacyBoolean) {
      state = entry.legacyValue ? 'pass' : 'fail';
    } else if (typeof entry.passed === 'boolean') {
      state = entry.passed ? 'pass' : 'fail';
    } else if (typeof entry.valid === 'boolean') {
      state = entry.valid ? 'pass' : 'fail';
    } else if (entry.severity !== undefined) {
      const severity = String(entry.severity || '').toLowerCase();
      state = severity === 'warning' || severity === 'warn' || severity === 'info' ? 'warn' : 'fail';
    } else {
      state = 'fail';
    }
    const checkId = String(entry.check_id || entry.id || entry.check || legacyKey || `check:${index}`);
    const explicitLabel = String(entry.label || entry.title || entry.name || '').trim();
    const label = explicitLabel
      || (legacyBoolean ? String(legacyKey || checkId) : humanizeValidationCheckKey(checkId) || humanizeValidationCheckKey(entry.check_type || entry.type))
      || 'Validation check';
    const detail = String(entry.detail || entry.message || entry.description || '').trim();
    const applicable = entry.applicable === false || state === 'na' ? false : true;
    const check = {
      check_id: checkId,
      check_type: String(entry.check_type || entry.type || (legacyBoolean ? 'legacy' : '')).trim(),
      label,
      detail,
      state,
      applicable,
      blocks_publish: entry.blocks_publish === true
        ? true
        : (entry.blocks_publish === false ? false : state === 'fail' && !legacyBoolean && entry.severity === undefined),
      counts_toward_completion: entry.counts_toward_completion === false || state === 'na'
        ? false
        : entry.counts_toward_completion === true || legacyBoolean || state !== 'na',
      source: String(entry.source || '').trim(),
      evidence: entry.evidence && typeof entry.evidence === 'object' && !Array.isArray(entry.evidence) ? entry.evidence : {},
      finding_code: String(entry.finding_code || entry.code || '').trim(),
      route: String(entry.route || '').trim(),
      resolution: normalizeValidationCheckResolution(entry.resolution) || null,
      order: index,
      legacy: legacyBoolean,
    };
    check.resolution = validationCheckResolution(check);
    return check;
  }

  function validationCheckSortWeight(check) {
    const stateWeight = check.state === 'fail' ? 0 : (check.state === 'warn' ? 1 : (check.state === 'pass' ? 2 : 3));
    const imageWeight = validationCheckIsImage(check) ? 1 : 0;
    const resolutionWeight = check.resolution === 'creative' ? 1 : 0;
    return stateWeight * 1000 + imageWeight * 100 + resolutionWeight * 10;
  }

  function normalizeValidationChecks(source) {
    let raw = source;
    if (raw && !Array.isArray(raw) && typeof raw === 'object') {
      if (raw.validation_checks && typeof raw.validation_checks === 'object') {
        raw = raw.validation_checks;
      } else if (Array.isArray(raw.findings)) {
        raw = raw.findings;
      }
    }
    if (!raw || typeof raw !== 'object') {
      return [];
    }
    let normalized = [];
    if (Array.isArray(raw)) {
      normalized = raw.map((entry, index) => normalizeValidationCheck(entry, index));
    } else {
      normalized = Object.entries(raw).map(([key, value], index) => {
        if (value && typeof value === 'object' && !Array.isArray(value)) {
          return normalizeValidationCheck({ check_id: key, ...value }, index);
        }
        return normalizeValidationCheck({ check_id: key, check_type: 'legacy', legacyValue: value === true }, index);
      });
    }
    return normalized
      .filter(Boolean)
      .sort((left, right) => validationCheckSortWeight(left) - validationCheckSortWeight(right) || left.order - right.order);
  }

  function validationCheckLabel(check) {
    return String(check?.label || check?.check_id || check?.finding_code || '').trim();
  }

  function validationCheckDetail(check) {
    const detail = String(check?.detail || '').trim();
    if (check?.state === 'na' && !detail) {
      return 'Not applicable.';
    }
    return detail;
  }

  function summarizeValidationChecks(source) {
    const checks = normalizeValidationChecks(source);
    const notApplicable = checks.filter((check) => check.state === 'na' || check.applicable === false);
    const counted = checks.filter((check) => check.state !== 'na' && check.applicable !== false && check.counts_toward_completion !== false);
    const passedChecks = counted.filter((check) => check.state === 'pass');
    const errors = checks.filter((check) => check.state === 'fail');
    const warnings = checks.filter((check) => check.state === 'warn');
    const total = counted.length;
    const passed = passedChecks.length;
    const percent = total === 0 ? 100 : (passed === total ? 100 : Math.min(99, Math.round((100 * passed) / total)));
    const outstanding = checks.filter((check) => check.state === 'fail' || check.state === 'warn');
    return {
      checks,
      counted,
      total,
      passed,
      percent,
      errors,
      warnings,
      outstanding,
      failed: outstanding.map(validationCheckLabel),
      notApplicable,
      naReasons: notApplicable.map((check) => ({ label: validationCheckLabel(check), reason: validationCheckDetail(check) })),
    };
  }

  function validationCheckPrompt(check) {
    return String(check?.detail || check?.label || check?.finding_code || '').trim();
  }

  function validationCheckStateLabel(state) {
    if (state === 'pass') return 'Pass';
    if (state === 'warn') return 'Warning';
    if (state === 'na') return 'N/A';
    return 'Fail';
  }

  function validationResolutionLabel(resolution) {
    const value = String(resolution || '').toLowerCase();
    if (value === 'creative') return 'Creative input needed';
    if (value === 'automated') return 'Automatic check';
    if (value === 'editorial') return 'Editorial review';
    return '';
  }

  function validationRouteLabel(route) {
    const value = String(route || '').trim();
    if (!value) return '';
    const words = value.replace(/[_:-]+/g, ' ').trim();
    if (!words) return '';
    return `${words.charAt(0).toUpperCase()}${words.slice(1)}`;
  }

  function validationCheckMetaParts(check) {
    const parts = [];
    const resolutionLabel = validationResolutionLabel(check?.resolution);
    if (resolutionLabel) parts.push(resolutionLabel);
    const routeLabel = validationRouteLabel(check?.route);
    if (routeLabel) parts.push(`Route: ${routeLabel}`);
    if (check?.state === 'fail' && check?.blocks_publish === true) {
      parts.push('Blocks publishing');
    } else if (check?.state === 'warn' && check?.blocks_publish === false) {
      parts.push('Publishing allowed');
    }
    return parts;
  }

  function validationCheckSummaryText(summary) {
    if (!summary || !summary.checks?.length) return 'No validation checks available yet.';
    const parts = [`${summary.passed}/${summary.total} checks passed`];
    if (summary.errors.length) parts.push(`${summary.errors.length} ${summary.errors.length === 1 ? 'error' : 'errors'}`);
    if (summary.warnings.length) parts.push(`${summary.warnings.length} ${summary.warnings.length === 1 ? 'warning' : 'warnings'}`);
    if (summary.notApplicable.length) parts.push(`${summary.notApplicable.length} N/A`);
    return parts.join(' · ');
  }

  function validationCheckOutstandingText(summary) {
    if (!summary?.total) {
      return summary?.outstanding?.length
        ? `Outstanding: ${summary.failed.join(', ')}.`
        : '';
    }
    return summary.outstanding.length
      ? `Validation checks: ${summary.passed}/${summary.total} passed. Outstanding: ${summary.failed.join(', ')}.`
      : `Validation checks: ${summary.passed}/${summary.total} passed.`;
  }

  function isCreativeUserInputCheck(check) {
    if (!check || check.state === 'pass' || check.state === 'na' || check.applicable === false) return false;
    if (validationCheckIsFlow(check)) return false;
    return validationCheckResolution(check) === 'creative';
  }

  function validationCheckBlocksPublish(check) {
    return check?.state === 'fail' && check?.blocks_publish === true;
  }

  function normalizeImageTargetType(value) {
    const raw = String(value || '').trim().toLowerCase();
    if (raw === 'location' || raw === 'scene') return 'room';
    if (raw === 'npc') return 'actor';
    if (raw === 'quest') return 'task';
    if (raw === 'district') return 'dungeon';
    return raw;
  }

  function normalizeImageTarget(target) {
    if (typeof target === 'string') {
      const [type, ...rest] = target.split(':');
      const normalizedType = normalizeImageTargetType(type);
      const id = rest.join(':').trim();
      return normalizedType && id ? { type: normalizedType, id, role: '', state: '', reason: '' } : null;
    }
    if (!target || typeof target !== 'object') return null;
    const type = normalizeImageTargetType(target.type ?? target.family ?? target.target_type);
    const id = String(target.id ?? target.target_id ?? target.object_id ?? '').trim();
    if (!type || !id) return null;
    return {
      type,
      id,
      role: String(target.role || '').trim(),
      state: String(target.state || '').trim(),
      reason: String(target.reason || target.reason_code || '').trim(),
    };
  }

  function imageTargetCacheKey(target) {
    const normalized = normalizeImageTarget(target);
    return normalized ? `${normalized.type}:${normalized.id}` : '';
  }

  function validationCheckIsImageTargetFetchable(target) {
    const normalized = normalizeImageTarget(target);
    return Boolean(normalized) && ['room', 'dungeon', 'actor', 'item', 'institution'].includes(normalized.type);
  }

  function imageTargetsForRow(row, kind) {
    if (row && typeof row === 'object' && row.image_check) {
      const directTargets = normalizeValidationChecks([row.image_check])[0]?.evidence?.targets;
      if (Array.isArray(directTargets)) {
        return directTargets.map(normalizeImageTarget).filter(Boolean);
      }
    }
    const imageCheck = normalizeValidationChecks(row).find((check) => validationCheckIsImage(check));
    const targets = imageCheck?.evidence?.targets;
    if (Array.isArray(targets)) {
      return targets.map(normalizeImageTarget).filter(Boolean);
    }
    if (kind === 'actor' || kind === 'institution' || kind === 'item') {
      const field = kind === 'actor' ? 'actor_id' : (kind === 'institution' ? 'institution_id' : 'item_id');
      const id = String(row?.[field] || '').trim();
      return id ? [{ type: kind, id, role: '', state: '', reason: '' }] : [];
    }
    return [];
  }

  function inheritedImagePreview(row, kind, cache) {
    const targets = imageTargetsForRow(row, kind);
    let firstKey = '';
    let firstTarget = null;
    const pendingKeys = [];
    for (const target of targets) {
      const key = imageTargetCacheKey(target);
      if (!key) continue;
      if (!firstKey) {
        firstKey = key;
        firstTarget = target;
      }
      if (typeof cache?.get === 'function') {
        const cached = cache.get(key);
        if (typeof cached === 'string' && cached) {
          return { url: cached, key, target, inherited: true, targets, pendingKeys: [] };
        }
        if (cached === null) continue;
      }
      if (validationCheckIsImageTargetFetchable(target) && !pendingKeys.includes(key)) {
        pendingKeys.push(key);
      }
    }
    return {
      url: '',
      key: firstKey,
      target: firstTarget,
      inherited: false,
      targets,
      pendingKeys,
    };
  }

  function hierarchyRowForObject(hierarchy, kind, id) {
    const keys = validationObjectKinds[kind];
    if (!keys) return null;
    const [group, field] = keys;
    const targetId = String(id ?? '').trim();
    if (!targetId) return null;
    const rows = Array.isArray(hierarchy?.[group]) ? hierarchy[group] : [];
    return rows.find((entry) => String(entry?.[field] || '') === targetId) || null;
  }

  function validationPercentForRow(row) {
    if (!row) return 0;
    const summary = summarizeValidationChecks(row);
    if (summary.total > 0) {
      return summary.percent;
    }
    const raw = row.completion_percent;
    if (raw !== undefined && raw !== null && raw !== '' && Number.isFinite(Number(raw))) {
      return Number(raw);
    }
    return 0;
  }

  function collectValidationSeverityEntries(validation, severity, formatFinding, isImageEntry) {
    const format = typeof formatFinding === 'function'
      ? formatFinding
      : (finding) => String(typeof finding === 'string' ? finding : (finding?.message || finding?.code || finding?.path || '')).trim();
    const imageTest = typeof isImageEntry === 'function'
      ? isImageEntry
      : (entry) => {
        const finding = entry?.finding || {};
        const message = String(entry?.message || '').toLowerCase();
        const code = String(finding?.code || '').toLowerCase();
        const route = String(finding?.route || '').toLowerCase();
        return code === 'generated_image_missing' || route === 'image_editor'
          || message.includes('generated image') || message.includes('visual coverage');
      };
    const stages = Array.isArray(validation?.stages) ? validation.stages : [];
    const plural = `${severity}s`;
    const entries = [];
    const isNotApplicable = (finding) => finding && typeof finding === 'object'
      && (String(finding.state || '').toLowerCase() === 'na' || finding.applicable === false);
    (Array.isArray(validation?.[plural]) ? validation[plural] : []).forEach((finding) => {
      if (isNotApplicable(finding)) return;
      const formatted = format(finding);
      if (formatted) {
        entries.push({ message: formatted, finding: finding && typeof finding === 'object' ? finding : null });
      }
    });
    stages.forEach((stage) => {
      (Array.isArray(stage?.findings) ? stage.findings : [])
        .filter((finding) => String(finding?.severity || '') === severity)
        .forEach((finding) => {
          if (isNotApplicable(finding)) return;
          const formatted = format(finding);
          if (formatted) {
            entries.push({ message: formatted, finding });
          }
        });
      (Array.isArray(stage?.[plural]) ? stage[plural] : []).forEach((finding) => {
        const formatted = format(finding);
        if (formatted) {
          entries.push({ message: formatted, finding: null });
        }
      });
    });
    const unique = [];
    const seen = new Set();
    entries.forEach((entry) => {
      const key = String(entry?.message || '').trim();
      if (!key || seen.has(key)) return;
      seen.add(key);
      unique.push(entry);
    });
    if (severity === 'warning') {
      unique.sort((left, right) => {
        const leftImage = imageTest(left);
        const rightImage = imageTest(right);
        if (leftImage === rightImage) return 0;
        return leftImage ? 1 : -1;
      });
    }
    return unique;
  }

  function validationGuidanceForFinding(finding, message) {
    const code = String(finding?.finding_code || finding?.code || '').trim();
    const raw = String(message || finding?.message || '').trim();
    if (!code && !raw) return '';
    if (/\bOptions:/i.test(raw)) return '';
    if (code === 'task_unlock_target_unknown'
      || /references unknown unlocks_after task|references unknown unlocks?_(?:to|after) task/i.test(raw)) {
      const match = raw.match(/references unknown \w+ task '([^']+)'/i);
      const target = match ? match[1] : '';
      return target
        ? `Needed: every unlocks_after entry must be one existing task ID. Recommendation: remove the combined or stale ID "${target}" and reference each prerequisite task separately (or model the order through task choices/branch effects), then revalidate.`
        : 'Needed: every unlocks_after entry must be one existing task ID. Recommendation: remove the combined or stale ID and reference each prerequisite task separately (or model the order through task choices/branch effects), then revalidate.';
    }
    if (code === 'orphan_reference' || /does not match any (task|scene|actor|item|institution|location|district|room|objective|conflict|chapter|approach)/i.test(raw)) {
      return 'Needed: this reference must point to a draft object that still exists. Recommendation: use Locate reference to find the pointer, then repoint it to an existing ID or Clear reference if it is stale; if the target was deleted, recreate it or update the flow that depended on it.';
    }
    if (code === 'task_failure_strands_story'
      || /is an escort.*failed task opens nothing|failed task opens nothing after it/i.test(raw)) {
      const match = raw.match(/Task '([^']+)' is an escort/i);
      const taskId = match ? match[1] : '<task-id>';
      return `Needed: a defined story path for when this escort task fails. Recommendation: add a storyline-wide choice with no source task whose trigger is {subject_type: task, subject_id: ${taskId}, measure: failed} leading to a follow-up task; if a dead-end is intended, accept or defer the warning.`;
    }
    if (code === 'storyline_entry_location_missing' || /Needed: an Entry location for this storyline/i.test(raw)) {
      return 'Needed: an Entry location for this storyline. Recommendation: attach a district in Step 5 (Districts), choose that district or one of its rooms as the Entry location, then open the district in the District Editor, right-click the tactical hex where the party starts, and check "Campaign start location".';
    }
    if (code === 'storyline_entry_location_invalid' || /must be an attached required district or one of its rooms/i.test(raw)) {
      const match = raw.match(/Entry location "([^"]+)"/i);
      const target = match ? ` "${match[1]}"` : '';
      return `Needed: the Entry location${target} must be an attached required district or one of its rooms. Recommendation: attach the district that contains the party starting point in Step 5 (Districts), then choose that district or one of its rooms as the Entry location.`;
    }
    if (code === 'district_campaign_start_location_missing' || /Campaign start location on district/i.test(raw)) {
      const match = raw.match(/district "([^"]+)"/i);
      const target = match ? ` on district "${match[1]}"` : '';
      return `Needed: a Campaign start location${target} so this storyline can start the party there. Recommendation: open the district in the District Editor, right-click the tactical hex where the party starts, and check "Campaign start location".`;
    }
    if (code === 'institution_seat_missing' || /has no seat reference/i.test(raw)) {
      return 'Needed: a district or placed room to serve as this institution\'s seat. Recommendation: choose an existing district or placed room in the institution editor, or create and place a district/room first; defer the warning if the seat is intentionally undefined.';
    }
    if (code === 'institution_seat_unknown' || /which is not a district or placed room/i.test(raw)) {
      return 'Needed: the seat must reference a district or placed room that exists in this storyline. Recommendation: set the seat to an existing district/placed room, or create the missing location first and then select it; clear the seat and defer if it is intentionally undefined.';
    }
    if (code === 'institution_leader_missing' || /has no leader reference/i.test(raw)) {
      return 'Needed: an existing cast member (actor) who leads this institution. Recommendation: choose a cast member in the institution editor, or add the leader to the cast first; defer the warning if the role is intentionally vacant.';
    }
    if (code === 'institution_leader_unknown' || /not in this storyline's cast/i.test(raw)) {
      return 'Needed: the leader must reference an actor in this storyline\'s cast. Recommendation: add the actor to the cast, choose a different cast member, or clear the leader and defer the warning if the role is intentionally vacant.';
    }
    if (code === 'institution_leader_not_member' || /does not belong to it/i.test(raw)) {
      return 'Needed: the institution leader must belong to that institution. Recommendation: give the cast member an affiliation to the institution with standing leader, or choose a member of the institution as leader.';
    }
    if (code === 'storyline_institution_flow_unlinked' || /How does this institution affect the story\?/i.test(raw)) {
      return 'Needed: say how this institution matters to the story. Recommendation: link it to a scene, task, or actor in the story flow, or mark it as background worldbuilding if it should not drive scenes; you can also answer the question here and the GM will record your intent.';
    }
    if (/district binding/i.test(raw)) {
      return 'Needed: at least one district bound to this storyline so locations can be placed. Recommendation: open the World Editor to select or create a district, or defer this item if districts are not needed yet.';
    }
    return '';
  }

  function validationGuidanceForLabel(label) {
    const text = String(label || '').trim();
    if (!text) return '';
    if (/^Every institution has a leader reference$/i.test(text)) {
      return 'Needed: a cast member designated as each institution\'s leader. Recommendation: pick an existing cast member, add a new actor to the cast first, or defer this item if the role is intentionally vacant.';
    }
    if (/^Every institution has a seat reference$/i.test(text)) {
      return 'Needed: a district or placed room designated as each institution\'s seat. Recommendation: pick an existing district or placed room, create a district/room first, or defer this item if the seat is intentionally undefined.';
    }
    if (/^Every institution has a cast member$/i.test(text)) {
      return 'Needed: at least one cast member affiliated with every institution. Recommendation: add a cast member affiliation to the institution, or defer this item if the institution is background only.';
    }
    if (/^Every new cast member is tied to an institution$/i.test(text)) {
      return 'Needed: an institution affiliation for every cast member. Recommendation: assign each cast member to an existing institution, create an institution first if needed, or defer this item if a cast member is intentionally unaffiliated.';
    }
    if (/^At least one district binding$/i.test(text)) {
      return 'Needed: at least one district bound to this storyline. Recommendation: open the World Editor to select or create a district, or defer this item if districts are not needed yet.';
    }
    if (/^Every placed room has district and scene bindings$/i.test(text)) {
      return 'Needed: a district and scene binding for each placed room. Recommendation: bind the room to an existing district and scene in the World Editor, or defer this item if the placement is intentionally unbound.';
    }
    return '';
  }

  function creativeActionItemText(item) {
    const message = String(item?.message || '').trim();
    const type = String(item?.entity_type || '').trim();
    const id = String(item?.entity_id || '').trim();
    if (!type || !id) return message;
    const label = `${type.charAt(0).toUpperCase()}${type.slice(1)} "${id}"`;
    return message ? `${label}: ${message}` : label;
  }

  function parseImageGenerationTarget(rawMessage) {
    const text = String(rawMessage || '');
    const match = text.match(/\b(room|dungeon|institution):([A-Za-z0-9._-]+)/iu);
    if (!match) {
      return null;
    }
    return {
      kind: String(match[1] || '').toLowerCase(),
      objectId: String(match[2] || ''),
    };
  }

  function imageGenerationTargetForEntry(entry) {
    const directKind = String(entry?.entity_type || '').toLowerCase();
    const directId = String(entry?.entity_id || '').trim();
    const code = String(entry?.code || '').trim();
    if (code !== 'generated_image_missing') {
      return null;
    }
    if (directKind === 'room' && directId !== '' && Object.hasOwn(objectLabels.room || {}, directId)) {
      return { kind: directKind, objectId: directId };
    }
    if (directKind === 'dungeon' && directId !== '' && Object.hasOwn(objectLabels.dungeon || {}, directId)) {
      return { kind: directKind, objectId: directId };
    }
    if (directKind === 'institution' && directId !== '') {
      return { kind: directKind, objectId: directId };
    }
    return parseImageGenerationTarget(entry?.message || '');
  }

  function imageGenerationTargetForFinding(finding, fallbackMessage = '') {
    const code = String(finding?.finding_code || finding?.code || '').trim();
    if (code !== 'generated_image_missing') {
      return parseImageGenerationTarget(finding?.message || fallbackMessage);
    }
    const refType = String(finding?.object_ref?.type || '').toLowerCase();
    const refId = String(finding?.object_ref?.id || finding?.object_ref?.object_id || '').trim();
    if (refType === 'room' && refId !== '' && Object.hasOwn(objectLabels.room || {}, refId)) {
      return { kind: refType, objectId: refId };
    }
    if (refType === 'dungeon' && refId !== '' && Object.hasOwn(objectLabels.dungeon || {}, refId)) {
      return { kind: refType, objectId: refId };
    }
    if (refType === 'institution' && refId !== '') {
      return { kind: refType, objectId: refId };
    }
    const targetType = String(finding?.target_type || '').toLowerCase();
    const targetId = String(finding?.target_id || '').trim();
    if (targetType === 'room' && targetId !== '' && Object.hasOwn(objectLabels.room || {}, targetId)) {
      return { kind: targetType, objectId: targetId };
    }
    if (targetType === 'dungeon' && targetId !== '' && Object.hasOwn(objectLabels.dungeon || {}, targetId)) {
      return { kind: targetType, objectId: targetId };
    }
    return parseImageGenerationTarget(finding?.message || fallbackMessage);
  }

  function creativeActionItemsFromState(state, validation) {
    const hierarchy = state?.hierarchy || {};
    const items = [];
    const seen = new Set();
    const push = (entry) => {
      const message = String(entry.message || '').trim();
      if (!message) return;
      const key = `${entry.entity_type || ''}:${entry.entity_id || ''}:${entry.code || ''}:${message}`;
      if (seen.has(key)) return;
      seen.add(key);
      items.push({
        entity_type: String(entry.entity_type || ''),
        entity_id: String(entry.entity_id || ''),
        message,
        code: String(entry.code || ''),
        route: String(entry.route || ''),
        state: entry.state === 'fail' ? 'fail' : 'warn',
        is_image: entry.is_image === true,
        resolution: 'creative',
        blocks_publish: entry.blocks_publish === true,
      });
    };
    const creativeFindings = Array.isArray(hierarchy.creative_findings)
      ? hierarchy.creative_findings
      : (Array.isArray(state?.creative_findings) ? state.creative_findings : []);
    creativeFindings.forEach((finding) => {
      if (!finding || typeof finding !== 'object') return;
      const resolution = String(finding.resolution || 'creative').toLowerCase();
      if (resolution !== 'creative') return;
      const code = String(finding.finding_code || finding.code || '');
      const route = String(finding.route || '');
      push({
        entity_type: finding.entity_type,
        entity_id: finding.entity_id,
        message: finding.prompt || finding.message || finding.detail || '',
        code,
        route,
        state: String(finding.severity || '').toLowerCase() === 'error' ? 'fail' : 'warn',
        is_image: code === 'generated_image_missing',
        blocks_publish: finding.blocks_publish === true,
      });
    });
    Object.entries(validationObjectKinds).forEach(([kind, [group, field]]) => {
      const rows = Array.isArray(hierarchy?.[group]) ? hierarchy[group] : [];
      rows.forEach((row) => {
        if (!row || typeof row !== 'object') return;
        normalizeValidationChecks(row).forEach((check) => {
          if (!isCreativeUserInputCheck(check)) return;
          push({
            entity_type: row.entity_type || kind,
            entity_id: row[field] || '',
            message: validationCheckPrompt(check),
            code: check.finding_code,
            route: check.route,
            state: check.state,
            is_image: validationCheckIsImage(check),
            blocks_publish: validationCheckBlocksPublish(check),
          });
        });
      });
    });
    const pushCreativeFinding = (finding, stageName) => {
      if (!finding || typeof finding !== 'object') return;
      if (String(finding.resolution || '').toLowerCase() !== 'creative') return;
      const check = normalizeValidationCheck(finding, 0);
      if (!check || !isCreativeUserInputCheck(check)) return;
      push({
        entity_type: finding.entity_type || stageName || '',
        entity_id: finding.entity_id || '',
        message: validationCheckPrompt(check),
        code: check.finding_code,
        route: check.route,
        state: check.state,
        is_image: validationCheckIsImage(check),
        blocks_publish: check.blocks_publish === true,
      });
    };
    ['errors', 'warnings'].forEach((severity) => {
      (Array.isArray(validation?.[severity]) ? validation[severity] : []).forEach((finding) => {
        pushCreativeFinding(finding, '');
      });
    });
    const stages = Array.isArray(validation?.stages) ? validation.stages : [];
    stages.forEach((stage) => {
      (Array.isArray(stage?.findings) ? stage.findings : []).forEach((finding) => {
        if (!finding || typeof finding !== 'object') return;
        if (String(finding.resolution || '').toLowerCase() !== 'creative') return;
        const check = normalizeValidationCheck(finding, 0);
        if (!check || !isCreativeUserInputCheck(check)) return;
        push({
          entity_type: finding.entity_type || stage.stage || '',
          entity_id: finding.entity_id || '',
          message: validationCheckPrompt(check),
          code: check.finding_code,
          route: check.route,
          state: check.state,
          is_image: validationCheckIsImage(check),
          blocks_publish: check.blocks_publish === true,
        });
      });
    });
    return items.sort((left, right) => Number(left.is_image) - Number(right.is_image));
  }

  function assistantWorklistPlan(state, validation, formatFinding, isImageEntry) {
    const creative = creativeActionItemsFromState(state, validation);
    const errors = collectValidationSeverityEntries(validation, 'error', formatFinding, isImageEntry);
    const warnings = collectValidationSeverityEntries(validation, 'warning', formatFinding, isImageEntry);
    const placementCodes = new Set(['storyline_objective_placement_invalid', 'storyline_task_placement_invalid', 'scene_location_missing']);
    const isPlacementInput = (entry) => {
      const finding = entry?.finding && typeof entry.finding === 'object' ? entry.finding : null;
      const code = String(finding?.code || finding?.finding_code || '');
      const message = String(entry?.message || '');
      const placementMessage = /has no (location|goal|actor|item) target|not linked to a district|has no resolvable (spatial )?placement/i.test(message);
      if (!placementCodes.has(code) && !(finding && placementMessage) && !placementMessage) return false;
      if (finding && (String(finding.state || '').toLowerCase() === 'na' || finding.applicable === false)) return false;
      return true;
    };
    errors.forEach((entry) => {
      if (!isPlacementInput(entry)) return;
      if (creative.some((item) => item.message === entry.message)) return;
      creative.push({
        entity_type: '',
        entity_id: '',
        message: String(entry.message || '').trim(),
        code: String(entry.finding?.code || entry.finding?.finding_code || ''),
        route: String(entry.finding?.route || 'draft_operation'),
        state: 'fail',
        is_image: false,
        resolution: 'creative',
        blocks_publish: true,
      });
    });
    const creativeMessages = new Set(creative.map((item) => item.message));
    const isCreativeEntry = (entry) => {
      if (creativeMessages.has(entry.message)) return true;
      const finding = entry.finding && typeof entry.finding === 'object' ? entry.finding : null;
      return Boolean(finding) && String(finding.resolution || '').toLowerCase() === 'creative';
    };
    const systemErrors = errors.filter((entry) => !isCreativeEntry(entry));
    const systemWarnings = warnings.filter((entry) => !isCreativeEntry(entry));
    const missing = (Array.isArray(state?.missing_content) ? state.missing_content : [])
      .map((entry) => {
        if (typeof entry === 'string') return entry.trim();
        if (entry && typeof entry === 'object') return String(entry.message || entry.label || entry.code || '').trim();
        return '';
      })
      .filter(Boolean);
    const current = (Array.isArray(state?.next_steps) ? state.next_steps : [])
      .map((step) => (typeof step === 'string' ? step.trim() : String(step?.message || '').trim()))
      .find(Boolean) || '';
    const systemCount = systemErrors.length + systemWarnings.length;
    return {
      creative,
      missing,
      systemErrors,
      systemWarnings,
      systemCount,
      current,
      creativeCount: creative.length,
      missingCount: missing.length,
    };
  }

  function parseCommaList(raw) {
    return String(raw || '')
      .split(',')
      .map((value) => value.trim())
      .filter((value) => value !== '');
  }

  // A way's reveal_when, authored as "objective:ID" or "event:TYPE:REF".
  function parseApproachReveal(text) {
    const [kind, ...rest] = String(text || '').split(':')
      .map((part) => part.trim());
    if (kind === 'objective' && rest.length === 1 && rest[0]) {
      return { objective_id: rest[0] };
    }
    if (kind === 'event' && rest.length === 2 && rest[0] && rest[1]) {
      return { touchpoint: { objective_type: rest[0], ref: rest[1] } };
    }
    return null;
  }

  function formatApproachReveal(reveal) {
    if (!reveal || typeof reveal !== 'object') {
      return '';
    }
    if (reveal.objective_id) {
      return `objective:${reveal.objective_id}`;
    }
    if (reveal.touchpoint) {
      return `event:${reveal.touchpoint.objective_type}:${reveal.touchpoint.ref}`;
    }
    return '';
  }

  function parseObjectiveChildren(raw) {
    if (Array.isArray(raw)) {
      return raw;
    }
    const text = String(raw ?? '').trim();
    if (text === '') {
      return [];
    }
    try {
      const parsed = JSON.parse(text);
      return Array.isArray(parsed) ? parsed : null;
    } catch (error) {
      return null;
    }
  }

  function collectObjectiveChildIds(raw) {
    const children = parseObjectiveChildren(raw);
    if (!Array.isArray(children)) {
      return [];
    }
    return children.flatMap((child) => (
      child && typeof child === 'object' && !Array.isArray(child)
        ? [String(child.objective_id || '').trim(), ...collectObjectiveChildIds(child.children)]
        : []
    )).filter((value) => value !== '');
  }

  function objectiveNodeIsValid(node) {
    if (!node || typeof node !== 'object' || Array.isArray(node)) {
      return false;
    }
    const type = String(node.type || '').trim();
    if (type === '' || String(node.description || '').trim() === '') {
      return false;
    }
    if (type !== 'composite') {
      return true;
    }
    const children = parseObjectiveChildren(node.children);
    return Array.isArray(children) && children.length > 0 && children.every(objectiveNodeIsValid);
  }

  function parseStateChanges(raw) {
    return parseLines(raw).map((line) => {
      const [key = '', operation = '', ...valueParts] = line.split('|').map((part) => part.trim());
      const rawValue = valueParts.join('|').trim();
      let value = rawValue;
      if (rawValue !== '') {
        try {
          value = JSON.parse(rawValue);
        } catch (error) {
          value = rawValue;
        }
      }
      return { key, operation, value };
    });
  }

  function formatStateChanges(changes) {
    return (Array.isArray(changes) ? changes : []).map((change) => {
      const value = typeof change?.value === 'string'
        ? JSON.stringify(change.value)
        : JSON.stringify(change?.value ?? '');
      return `${String(change?.key || '')} | ${String(change?.operation || '')} | ${value}`;
    }).join('\n');
  }

  function sanitizeIdentifier(value) {
    const raw = String(value || '').trim().toLowerCase();
    if (raw === '') {
      return '';
    }
    let normalized = raw;
    if (typeof normalized.normalize === 'function') {
      normalized = normalized.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
    }
    return normalized
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .replace(/-{2,}/g, '-');
  }

  const IDENTIFIER_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
  const IDENTIFIER_MAX_LENGTH = 96;

  function boundedIdentifier(value) {
    const normalized = sanitizeIdentifier(value);
    if (normalized.length <= IDENTIFIER_MAX_LENGTH) {
      return normalized;
    }
    return normalized.slice(0, IDENTIFIER_MAX_LENGTH).replace(/-+$/g, '');
  }

  function isValidIdentifier(value) {
    return value.length >= 2
      && value.length <= IDENTIFIER_MAX_LENGTH
      && IDENTIFIER_PATTERN.test(value);
  }

  function createIdentifierAllocator(existing = []) {
    const used = new Set(
      (Array.isArray(existing) ? existing : [])
        .map((value) => String(value || '').trim())
        .filter((value) => value !== '')
    );
    return (preferred, fallbackPrefix = 'id') => {
      let base = boundedIdentifier(preferred);
      if (!isValidIdentifier(base)) {
        base = boundedIdentifier(fallbackPrefix);
      }
      if (!isValidIdentifier(base)) {
        base = 'id';
      }
      let candidate = base;
      let suffix = 2;
      while (used.has(candidate)) {
        const suffixText = `-${suffix}`;
        const stem = base
          .slice(0, IDENTIFIER_MAX_LENGTH - suffixText.length)
          .replace(/-+$/g, '') || 'id';
        candidate = `${stem}${suffixText}`;
        suffix += 1;
      }
      used.add(candidate);
      return candidate;
    };
  }

  Drupal.behaviors.gmStorylineBuilder = {
    attach(context) {
      const roots = [
        ...(context instanceof Element && context.matches('[data-gm-storyline-wizard]') ? [context] : []),
        ...Array.from(context.querySelectorAll?.('[data-gm-storyline-wizard]') || []),
      ].filter((wizard) => wizard.dataset.gmStorylineInitialized !== 'true');
      roots.forEach((wizard) => {
        wizard.dataset.gmStorylineInitialized = 'true';
        // The page heading is the name of the storyline being edited.
        const storylineIdField = wizard.querySelector('[data-field="storyline_id"]');
        if (storylineIdField && storylineIdField.value.trim() === '') {
          storylineIdField.dataset.autoDerived = 'true';
        }
        const showStorylineName = () => {
          const title = (wizard.querySelector('[data-field="storyline_title"]')?.value || '').trim();
          const heading = document.querySelector('[data-storyline-heading]');
          if (heading) {
            heading.textContent = title || 'New storyline';
          }
          if (storylineIdField && storylineIdField.dataset.autoDerived === 'true') {
            storylineIdField.value = sanitizeIdentifier(title);
          }
        };
        wizard.querySelector('[data-field="storyline_title"]')?.addEventListener('input', showStorylineName);
        const syncEntryBrokerVisibility = () => {
          const path = wizard.querySelector('[data-field="storyline_entry_introduction_path"]')?.value || 'direct';
          const brokerField = wizard.querySelector('[data-entry-broker-field]');
          if (brokerField) {
            brokerField.hidden = path !== 'brokered';
          }
        };
        wizard.querySelector('[data-field="storyline_entry_introduction_path"]')?.addEventListener('change', syncEntryBrokerVisibility);
        const stepTabs = Array.from(document.querySelectorAll('[data-step-tab]'));
        const stepPanels = Array.from(wizard.querySelectorAll('[data-step-panel]'));
        const titleEl = document.querySelector('[data-gm-storyline-active-step-title]');
        const metaEl = document.querySelector('[data-gm-storyline-active-step-meta]');
        const reviewSummaryEl = wizard.querySelector('[data-storyline-review-summary]');
        const validateBtn = wizard.querySelector('[data-gm-template-validate]');
        const publishBtn = wizard.querySelector('[data-gm-template-publish]');
        const publishStatusEl = wizard.querySelector('[data-gm-template-publish-status]');
        const validationSummaryEl = wizard.querySelector('[data-gm-template-validation-summary]');
        const validationListEl = wizard.querySelector('[data-gm-template-validation-list]');
        const analysisSummaryEl = wizard.querySelector('[data-gm-template-analysis-summary]');
        const analysisGraphEl = wizard.querySelector('[data-gm-template-analysis-graph]');
        const storylineFlowGraph = analysisGraphEl ? new StorylineFlowGraph(analysisGraphEl) : null;
        const fields = Array.from(wizard.querySelectorAll('[data-field]'));
        const maxStep = stepPanels.length;
        const settings = drupalSettings?.dungeoncrawlerGmStorylineBuilder || {};
        const initialFields = settings.initialFields || {};
        const assistantSettings = settings.assistant || {};
        const draftsSettings = settings.drafts || {};
        const publishSettings = settings.publish || {};
        const objectEditorTemplates = settings.objectEditors || {};
        const dungeonStatusUrlTemplate = settings.dungeonStatusUrlTemplate || '';
        const actorPortraitUrlTemplate = settings.actorPortraitUrlTemplate || '';
        const objectImageUrlTemplate = settings.objectImageUrlTemplate || '';
        const storylineObjectImageUrlTemplate = settings.storylineObjectImageUrlTemplate || '';
        const objectLabels = settings.objectLabels || {};
        const objectImagePreviewCache = new Map();
        const objectImagePreviewPromises = new Map();
        const storylineStepTabs = document.querySelector('[data-gm-storyline-step-tabs]');

        const assistantPanel = wizard.querySelector('[data-gm-assistant-panel]');
        const assistantStatus = wizard.querySelector('[data-gm-assistant-status]');
        const assistantLog = wizard.querySelector('[data-gm-assistant-log]');
        const assistantInput = wizard.querySelector('[data-gm-assistant-input]');
        const assistantSend = wizard.querySelector('[data-gm-assistant-send]');
        const resumeWorkButton = document.createElement('button');
        const assistantBusyControls = new Map();
        resumeWorkButton.type = 'button';
        resumeWorkButton.className = 'btn btn-secondary btn-sm';
        resumeWorkButton.textContent = 'Resume saved work';
        resumeWorkButton.hidden = true;
        assistantSend?.parentElement.appendChild(resumeWorkButton);
        resumeWorkButton.addEventListener('click', () => askAssistant('Resume saved work'));
        const stopWorkButton = document.createElement('button');
        stopWorkButton.type = 'button';
        stopWorkButton.className = 'btn btn-secondary btn-sm';
        stopWorkButton.textContent = 'Stop saved work';
        stopWorkButton.hidden = true;
        assistantSend?.parentElement.appendChild(stopWorkButton);
        stopWorkButton.addEventListener('click', () => askAssistant('Stop saved work'));
        const skipWorkButton = document.createElement('button');
        skipWorkButton.type = 'button';
        skipWorkButton.className = 'btn btn-secondary btn-sm';
        skipWorkButton.textContent = 'Skip this step';
        skipWorkButton.hidden = true;
        assistantSend?.parentElement.appendChild(skipWorkButton);
        skipWorkButton.addEventListener('click', () => askAssistant('Skip this step of the saved work'));
        const draftCreateBtn = wizard.querySelector('[data-gm-draft-create]');
        const draftSaveBtn = wizard.querySelector('[data-gm-draft-save]');
        const draftDeleteBtn = wizard.querySelector('[data-gm-draft-delete]');
        const draftPicker = wizard.querySelector('[data-gm-draft-picker]');
        const draftCountEl = wizard.querySelector('[data-gm-draft-count]');
        const draftRevisionPicker = wizard.querySelector('[data-gm-draft-revision]');
        const draftStatusEl = wizard.querySelector('[data-gm-draft-status]');
        const editorPage = wizard.closest('[data-storyline-editor]');
        const loadStateEl = editorPage?.querySelector('[data-storyline-editor-load-state]');
        const loadLabelEl = editorPage?.querySelector('[data-storyline-editor-load-label]');
        const storylineStatusPercent = document.querySelector('[data-storyline-status-percent]');
        const storylineStatusProgress = document.querySelector('[data-storyline-status-progress]');
        const storylineStatusValidity = document.querySelector('[data-storyline-status-validity]');
        const storylineStatusAttestation = document.querySelector('[data-storyline-status-attestation]');
        const storylineStatusFocus = document.querySelector('[data-storyline-status-focus]');
        const storylineStatusCounts = document.querySelector('[data-storyline-status-counts]');
        const storylineStatusNext = document.querySelector('[data-storyline-status-next]');
        const storylineStatusPending = document.querySelector('[data-storyline-status-pending]');
        const storylineStatusMissing = document.querySelector('[data-storyline-status-missing]');
        const storylineStatusElements = {
          setWarningStatus: (status) => { storylineWarningStatus = status; },
          onDeferRecommended: (check, status) => deferRecommendedContent(check, status),
          recommendedBusy: false,
          isRecommendedDeferredDisabled: (status) => (
            storylineLoading
            || assistantBusy
            || draftDirty
            || !draftCanEdit
            || Number(status?.revision) !== draftRevision
          ),
          recommendedDisabledReason: (status) => {
            if (storylineLoading) return 'Waiting on the storyline editor to finish loading.';
            if (assistantBusy) return 'Waiting on the Game Master Agent or server operation.';
            if (draftDirty) return 'Save the storyline changes before deferring content.';
            if (!draftCanEdit) return 'Open the current editable storyline draft.';
            if (Number(status?.revision) !== draftRevision) return 'Waiting on the server to refresh the current draft revision.';
            return '';
          },
          percent: storylineStatusPercent,
          progress: storylineStatusProgress,
          validity: storylineStatusValidity,
          attestation: storylineStatusAttestation,
          focus: storylineStatusFocus,
          counts: storylineStatusCounts,
          next: storylineStatusNext,
          pending: storylineStatusPending,
          tabs: stepTabs,
          missing: storylineStatusMissing,
          refreshObjectLists: () => {
            refreshCompactObjectRows();
            refreshObjectEditorLinks();
          },
          refreshValidationSections: (status) => renderSectionValidation(status),
          refreshWorldStatus: (status) => renderWorldPlacementStatus(status),
          refreshSiteProgress: () => refreshSiteProgress(true),
        };

        const collections = {
          chapters: ['chapter_id', 'order', 'title', 'summary', 'themes'],
          scenes: ['chapter_id', 'scene_id', 'order', 'title', 'summary', 'entry_text', 'trigger', 'trigger_condition', 'room_ids', 'central_conflict', 'dramatic_function', 'themes', 'character_ids', 'foreshadows_scene_id'],
          conflict_entries: ['conflict_id', 'title', 'actor_ids', 'introduced_scene_id', 'escalation_scene_ids', 'resolved_scene_id', 'resolved_scene_ids', 'open_thread_scene_ids', 'status'],
          relationship_entries: ['scene_id', 'source_actor_id', 'target_actor_id', 'before', 'after', 'reason'],
          task_entries: ['task_id', 'goal_id', 'chapter_id', 'scene_id', 'status', 'goal_text', 'gm_notes', 'unlocks_to', 'prerequisite_mode'],
          approach_entries: ['approach_id', 'task_id', 'label', 'visibility', 'outcome_label', 'reveal_when', 'objective_ids', 'reward_xp', 'reward_gold', 'target_task_id', 'target_scene_id', 'terminal', 'decision_choice_id'],
          branch_choice_entries: ['decision_id', 'source_task_id', 'choice_id', 'label', 'trigger_type', 'trigger_interaction', 'trigger_condition', 'trigger_source_id', 'trigger_when', 'effect_summary', 'target_task_id', 'target_scene_id', 'terminal', 'approach_id'],
          branch_actor_effect_entries: ['choice_id', 'actor_id', 'interaction', 'reaction', 'effect', 'state_changes'],
          branch_environment_effect_entries: ['choice_id', 'target_type', 'target_id', 'effect', 'state_changes'],
          branch_storyline_effect_entries: ['choice_id', 'target_type', 'target_id', 'source_actor_id', 'operation', 'effect', 'follow_up_required', 'state_changes'],
          objective_entries: ['objective_id', 'task_id', 'approach_id', 'type', 'next_step', 'target', 'target_label', 'target_aliases', 'requires_check', 'item', 'location', 'location_id', 'wayfinding_hint', 'search_narration', 'destination', 'kind', 'metric', 'description', 'required', 'children'],
          institution_entries: ['domain', 'name', 'description', 'purpose', 'seat_id', 'leader_actor_id', 'parent_institution_id'],
          actor_entries: ['contact_id', 'actor_id', 'role', 'display_name', 'motivation', 'dialogue', 'knowledge', 'attitude', 'alignment', 'availability', 'chapter_id', 'scene_id', 'location_id'],
          dungeon_entries: ['dungeon_id', 'chapter_id', 'purpose', 'entrance_room'],
          room_entries: ['dungeon_id', 'chapter_id', 'scene_id', 'room_id', 'narrative'],
          item_entries: ['item_id', 'purpose', 'acquisition', 'chapter_id', 'scene_id', 'quest_id', 'actor_id', 'prerequisite_ids', 'reward', 'quantity', 'storyline_location_h3', 'inventory_actor_id', 'storage_object_id'],
        };

        const collectionIdentityFields = {
          chapters: 'chapter_id',
          scenes: 'scene_id',
          conflict_entries: 'conflict_id',
          task_entries: 'task_id',
          approach_entries: 'approach_id',
          branch_choice_entries: 'choice_id',
          objective_entries: 'objective_id',
          actor_entries: 'contact_id',
          dungeon_entries: 'dungeon_id',
          room_entries: 'room_id',
          item_entries: 'item_id',
        };

        function dedupeCollectionRows(collection, rows) {
          if (!Array.isArray(rows) || rows.length === 0) {
            return [];
          }
          const signatureFields = collection === 'dungeon_entries'
            ? ['dungeon_id', 'chapter_id', 'purpose', 'entrance_room']
            : collection === 'room_entries'
              ? ['dungeon_id', 'chapter_id', 'scene_id', 'room_id', 'narrative']
              : null;
          if (!signatureFields) {
            return rows;
          }
          const seen = new Set();
          return rows.filter((row) => {
            if (!row || typeof row !== 'object') {
              return false;
            }
            const signature = JSON.stringify(signatureFields.map((field) => String(row[field] ?? '').trim()));
            if (seen.has(signature)) {
              return false;
            }
            seen.add(signature);
            return true;
          });
        }

        let activeStep = 1;
        let csrfToken = '';
        let draftId = '';
        let currentStorylinePayload = {};
        let draftRevision = 0;
        let viewedRevision = null;
        let draftCurrentRevision = 0;
        let draftLifecycle = '';
        let draftTemplateId = '';
        let draftDirty = false;
        let draftMetadata = {};
        let draftQuestDefaults = null;
        let draftCanEdit = false;
        let storylineLoading = false;
        let storylineWarningStatus = null;
        let warningNeedsRefresh = false;
        let warningQueueActive = false;
        let warningGeneration = 0;
        const warningQueue = [];
        const pendingWarningIds = new Set();
        let recommendedContentBusy = false;
        const recommendedDeferQueue = [];
        let recommendedDeferRunning = false;
        const dungeonEditorHref = (template, id) => {
          const href = String(template || '').replace('{object_id}', encodeURIComponent(String(id || '')));
          if (!href || !draftId) {
            return href;
          }
          return `${href}${href.includes('?') ? '&' : '?'}storyline_draft_id=${encodeURIComponent(draftId)}`;
        };
        const isDraftScopedObjectId = (value) => String(value || '').startsWith('draft-');
        const hierarchyItemRows = () => {
          const rows = new Map();
          (storylineWarningStatus?.hierarchy?.items || []).forEach((row) => {
            const id = String(row?.item_id || '').trim();
            if (id) rows.set(id, row);
          });
          return rows;
        };
        const itemCreateContext = (dependency) => {
          if (!dependency || typeof dependency !== 'object') {
            return { action: null, row: null };
          }
          const nested = dependency.create_action && typeof dependency.create_action === 'object'
            ? dependency.create_action
            : null;
          const direct = dependency.action === 'create_item' || Object.hasOwn(dependency, 'item_id')
            ? dependency
            : null;
          return { action: nested || direct, row: dependency };
        };
        const itemHasCanonicalRealization = (row) => {
          if (!row || typeof row !== 'object') return false;
          const canonical = row.canonical_state;
          if (canonical === true) return true;
          if (canonical && typeof canonical === 'object') {
            if (canonical.canonical_realization === true || canonical.sufficient === true
              || canonical.canonical === true || canonical.resolved === true
              || canonical.valid === true || canonical.missing_definition === false
              || String(canonical.canonical_version ?? '').trim()) {
              return true;
            }
          }
          if (typeof canonical === 'string') {
            const state = canonical.trim().toLowerCase();
            if (['canonical_realization', 'canonical', 'sufficient', 'resolved'].includes(state)) return true;
          }
          if (row.canonical_realization === true || row.canonical === true
            || row.has_canonical === true || row.canonical_valid === true
            || row.states?.canonical_realization === true || row.states?.canonical === true
            || String(row.canonical_version ?? '').trim()) {
            return true;
          }
          if (row.canonical_item && typeof row.canonical_item === 'object'
            && (row.canonical_item.valid === true
              || String(row.canonical_item.item_id || row.canonical_item.definition_id || '').trim())) {
            return true;
          }
          const state = String(row.state || '').trim().toLowerCase();
          if (['canonical_realization', 'canonical', 'sufficient'].includes(state)) return true;
          return row.draft_spec_present !== true && row.missing_definition === false;
        };
        const itemCreateHref = (id, name, purpose, questId, dependent, dependency) => {
          const template = String(objectEditorTemplates.itemCreate || '');
          if (!template || !id) {
            return '';
          }
          const url = new URL(template, window.location.origin);
          const { action, row } = itemCreateContext(dependency);
          const cleanPurpose = String(purpose || '').trim()
            || String(action?.purpose || '').trim()
            || String(row?.purpose || '').trim();
          const fallbackName = cleanPurpose.replace(/[.\s]+$/, '').slice(0, 200);
          url.searchParams.set('item_id', String(id));
          url.searchParams.set('name', String(name || '').trim() || fallbackName || String(id));
          if (cleanPurpose) url.searchParams.set('description', cleanPurpose);
          url.searchParams.set('item_type', dependent ? 'quest_item' : 'collectible_item');
          url.searchParams.set('level', '1');
          url.searchParams.set('rarity', 'common');
          url.searchParams.set('schema_version', '1.0.0');
          const association = String(questId || '').trim();
          if (association) url.searchParams.set('quest_association', association);
          const identity = String(action?.identity || row?.identity || '').trim();
          if (identity) url.searchParams.set('identity', identity);
          const demand = action?.demand ?? row?.demand;
          if (demand !== undefined && demand !== null && String(demand).trim() !== '') {
            url.searchParams.set('demand', String(demand));
          }
          const taskId = String(action?.task_id || row?.task_id || '').trim();
          if (taskId) url.searchParams.set('task_id', taskId);
          const objectiveId = String(action?.objective_id || row?.objective_id || '').trim();
          if (objectiveId) url.searchParams.set('objective_id', objectiveId);
          const referringPath = String(action?.referring_path || row?.referring_path
            || (Array.isArray(row?.referring_paths) ? row.referring_paths[0] : '') || '').trim();
          if (referringPath) url.searchParams.set('referring_path', referringPath);
          const requiredByRows = Array.isArray(action?.required_by)
            ? action.required_by
            : (Array.isArray(row?.required_by) ? row.required_by : []);
          const requiredBy = requiredByRows.map((entry) => {
            if (typeof entry === 'string') return entry.trim();
            if (!entry || typeof entry !== 'object') return '';
            const task = String(entry.task_id || '').trim();
            const objective = String(entry.objective_id || '').trim();
            if (task && objective) return `${task}:${objective}`;
            return task || objective;
          }).filter(Boolean);
          if (requiredBy.length) url.searchParams.set('required_by', requiredBy.join(','));
          if (draftId) {
            const builderPath = window.location.pathname.startsWith('/game-master/storyline-builder')
              ? window.location.pathname
              : '/game-master/storyline-builder';
            const destination = new URL(builderPath, window.location.origin);
            destination.searchParams.set('draft_id', draftId);
            if (objectiveId) destination.searchParams.set('objective_id', objectiveId);
            if (taskId) destination.searchParams.set('task_id', taskId);
            if (referringPath) destination.searchParams.set('referring_path', referringPath);
            url.searchParams.set('destination', `${destination.pathname}${destination.search}`);
          }
          return url.toString();
        };
        const itemEditHref = (id, dependency) => {
          const template = String(objectEditorTemplates.item || '');
          if (!template || !id) {
            return '';
          }
          let href = template.replace('{object_id}', encodeURIComponent(String(id)));
          if (!/\/edit(?:[?#]|$)/.test(href)) {
            href = `${href.replace(/[/?#]+$/u, '')}/edit`;
          }
          const url = new URL(href, window.location.origin);
          const { action, row } = itemCreateContext(dependency);
          const questAssociation = String(row?.quest_id || row?.quest_association || '').trim();
          if (questAssociation) url.searchParams.set('quest_association', questAssociation);
          const storylineId = String(wizard.querySelector('[data-field="storyline_id"]')?.value || '').trim();
          if (storylineId) url.searchParams.set('storyline_id', storylineId);
          const storylineTitle = String(wizard.querySelector('[data-field="storyline_title"]')?.value || '').trim();
          if (storylineTitle) url.searchParams.set('storyline_title', storylineTitle);
          const storylineDescription = String(wizard.querySelector('[data-field="storyline_description"]')?.value || '').trim();
          if (storylineDescription) url.searchParams.set('storyline_description', storylineDescription);
          const taskId = String(action?.task_id || row?.task_id || '').trim();
          if (taskId) url.searchParams.set('task_id', taskId);
          const objectiveId = String(action?.objective_id || row?.objective_id || '').trim();
          if (objectiveId) url.searchParams.set('objective_id', objectiveId);
          const referringPath = String(action?.referring_path || row?.referring_path
            || (Array.isArray(row?.referring_paths) ? row.referring_paths[0] : '') || '').trim();
          if (referringPath) url.searchParams.set('referring_path', referringPath);
          const chapterId = String(row?.chapter_id || '').trim();
          if (chapterId) url.searchParams.set('chapter_id', chapterId);
          const sceneId = String(row?.scene_id || '').trim();
          if (sceneId) url.searchParams.set('scene_id', sceneId);
          const storylineLocationH3 = String(
            row?.storyline_location_h3 || row?.location_h3 || row?.h3_index || row?.h3_reference || ''
          ).trim();
          if (storylineLocationH3) {
            url.searchParams.set('storyline_location_h3', storylineLocationH3);
            url.searchParams.set('location_h3', storylineLocationH3);
          }
          const inventoryActorId = String(row?.inventory_actor_id || '').trim();
          if (inventoryActorId) url.searchParams.set('inventory_actor_id', inventoryActorId);
          const storageObjectId = String(row?.storage_object_id || '').trim();
          if (storageObjectId) url.searchParams.set('storage_object_id', storageObjectId);
          if (draftId) {
            const builderPath = window.location.pathname.startsWith('/game-master/storyline-builder')
              ? window.location.pathname
              : '/game-master/storyline-builder';
            const destination = new URL(builderPath, window.location.origin);
            destination.searchParams.set('draft_id', draftId);
            if (objectiveId) destination.searchParams.set('objective_id', objectiveId);
            if (taskId) destination.searchParams.set('task_id', taskId);
            if (referringPath) destination.searchParams.set('referring_path', referringPath);
            url.searchParams.set('destination', `${destination.pathname}${destination.search}`);
          }
          return url.toString();
        };
        function refreshStorylineImagePanel() {
          const panel = wizard.querySelector('[data-storyline-image-panel]');
          if (!panel || !draftId || !objectImageUrlTemplate) return;
          panel.dataset.endpoint = objectImageUrlTemplate
            .replace('{draft_id}', encodeURIComponent(draftId))
            .replace('{kind}', 'storyline')
            .replace('{object_id}', encodeURIComponent(draftId));
          if (!csrfToken) {
            fetchCsrfToken()
              .then((token) => {
                csrfToken = token;
                panel.dataset.csrfToken = csrfToken;
                Drupal.dungeoncrawlerObjectImagePanel?.refresh(panel);
              })
              .catch(() => {
                const status = panel.querySelector('[data-object-image-status]');
                if (status) status.textContent = 'CSRF token unavailable.';
              });
            return;
          }
          panel.dataset.csrfToken = csrfToken;
          Drupal.dungeoncrawlerObjectImagePanel?.refresh(panel);
        }
        // Actor relationships are managed on the actor graph page; this form
        // carries them through a save untouched.
        let actorRelationships = [];
        // The saved draft's institutions: only these have an ID, so only these
        // can be chosen as a parent, in a stance, or on a cast member.
        let savedInstitutions = [];
        // The saved record each row or sub-row was loaded from, so fields the
        // form does not show survive a save.
        const rowSource = new WeakMap();
        const institutionImageState = new WeakMap();
        let draftIsOwner = false;
        let draftLibrary = new Map();
        let assistantBusy = false;
        let conversationRestored = false;
        const linkedDungeonStatuses = new Map();
        let storylineRoomsByDistrict = new Map();
        const expandedDistrictRoomLists = new Set();

        const stepLabels = {
          1: 'Title, Description, Premise',
          2: 'Journal/Task Objective Flow',
          3: 'Institutions',
          4: 'Actors Framework',
          5: 'Districts, Rooms & World Placement',
          6: 'Items Framework',
          7: 'Automatic Validation',
          8: 'Review Storyline',
        };

        function setDraftStatus(text) {
          if (draftStatusEl) {
            draftStatusEl.textContent = text;
          }
        }

        function setStorylineLoadState(text, state = 'loading') {
          if (loadLabelEl) {
            loadLabelEl.textContent = text;
          }
          if (loadStateEl) {
            loadStateEl.dataset.loadState = state;
          }
          const loading = state === 'loading';
          storylineLoading = loading;
          wizard.setAttribute('aria-busy', String(loading));
          wizard.inert = loading;
          updateWarningAvailability();
        }

        function updateDraftUrl() {
          if (!draftId) {
            return;
          }
          const url = new URL(window.location.href);
          url.searchParams.set('draft_id', draftId);
          url.searchParams.delete('template_id');
          if (viewedRevision === null) {
            url.searchParams.delete('revision');
          } else {
            url.searchParams.set('revision', String(viewedRevision));
          }
          window.history.replaceState({}, '', url);
        }

        function markDraftDirty() {
          draftDirty = true;
          setDraftStatus(draftId ? `Unsaved changes (draft ${draftId.slice(0, 8)}, rev ${draftRevision})` : 'Unsaved changes');
          updateWarningAvailability();
          refreshIdentityActionAvailability();
        }

        function setPublishStatus(text, state = 'idle') {
          if (publishStatusEl) {
            publishStatusEl.textContent = text;
            publishStatusEl.dataset.state = state;
          }
        }

        function setPublishBusy(busy) {
          wizard.setAttribute('data-publishing', busy ? 'true' : 'false');
          if (publishBtn) {
            publishBtn.disabled = busy || !draftCanEdit;
            publishBtn.textContent = busy ? 'Publishing…' : 'Publish storyline';
            publishBtn.setAttribute('aria-busy', busy ? 'true' : 'false');
          }
          if (validateBtn) {
            validateBtn.disabled = busy || !draftCanEdit;
          }
        }

        function renderValidationResult(validation) {
          if (validationSummaryEl) {
            validationSummaryEl.textContent = '';
          }
          if (validationListEl) {
            validationListEl.innerHTML = '';
          }
          if (!validation || typeof validation !== 'object') {
            return;
          }
          const stages = Array.isArray(validation?.stages) ? validation.stages : [];
          const stageErrors = stages.filter((stage) => !stage?.valid);
          const warningCount = stages.reduce((count, stage) => count + Number(stage?.warning_count || 0), 0);
          if (validationSummaryEl) {
            validationSummaryEl.textContent = `${Number(validation.error_count || 0)} errors • ${Number(validation.warning_count ?? warningCount)} warnings • ${stages.length - stageErrors.length}/${stages.length} validation stages passed`;
            validationSummaryEl.classList.toggle('has-errors', Number(validation.error_count || 0) > 0);
          }
          if (!validationListEl) {
            return;
          }
          const reviewableWarnings = storylineWarningStatus?.reviewable_warnings
            && typeof storylineWarningStatus.reviewable_warnings === 'object'
            ? storylineWarningStatus.reviewable_warnings
            : (validation?.reviewable_warnings && typeof validation.reviewable_warnings === 'object' ? validation.reviewable_warnings : {});
          const appendWarningAction = (warningItem, message, finding) => {
            const warning = matchReviewableWarning({ reviewable_warnings: reviewableWarnings }, message, finding);
            if (!warning.length) return;
            const [warningId, row] = warning;
            const action = document.createElement('button');
            action.type = 'button';
            action.className = 'btn btn-secondary btn-sm';
            action.dataset.sectionWarningAction = '';
            action.dataset.editorWarningId = warningId;
            action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning';
            const availability = warningAvailability();
            action.disabled = availability.disabled || pendingWarningIds.has(warningId);
            if (availability.disabled) action.title = availability.notice;
            action.addEventListener('click', () => decideWarning(warningId, row.accepted, storylineWarningStatus));
            warningItem.append(document.createTextNode(' '), action);
          };
          if (stages.length === 0) {
            const item = document.createElement('li');
            item.className = 'gm-storyline-wizard__validation-item';
            item.textContent = 'No stage findings returned.';
            validationListEl.appendChild(item);
            if (Object.keys(reviewableWarnings).length === 0) return;
          }
          const renderedWarnings = new Set();
          stages.forEach((stage) => {
            const stageName = validationStageLabel(stage?.stage);
            const stageItem = document.createElement('li');
            stageItem.className = `gm-storyline-wizard__validation-item gm-storyline-wizard__validation-item--${stage?.valid ? 'ok' : 'error'}`;
            stageItem.textContent = `${stageName}: ${stage?.valid ? 'pass' : 'fail'} (${Number(stage?.error_count || 0)} error${Number(stage?.error_count || 0) === 1 ? '' : 's'})`;
            validationListEl.appendChild(stageItem);
            const findings = Array.isArray(stage?.findings) ? stage.findings : [];
            const findForMessage = (message) => findings.find(
              (finding) => String(finding?.message || '').trim() === String(message).trim(),
            ) || null;
            const renderedMessages = new Set();
            if (!stage?.valid && Array.isArray(stage?.errors)) {
              stage.errors.forEach((error) => {
                const message = typeof error === 'string' ? error : String(error?.message || error || '');
                renderedMessages.add(message.trim());
                const errorItem = document.createElement('li');
                errorItem.className = 'gm-storyline-wizard__validation-item gm-storyline-wizard__validation-item--error';
                errorItem.textContent = `↳ ${stageName}: ${plainValidationMessage(message, findForMessage(message))}`;
                validationListEl.appendChild(errorItem);
              });
            }
            if (Array.isArray(stage?.warnings)) {
              stage.warnings.forEach((warning) => {
                const message = typeof warning === 'string' ? warning : String(warning?.message || warning || '');
                renderedMessages.add(message.trim());
                renderedWarnings.add(message.trim());
                const warningItem = document.createElement('li');
                warningItem.className = 'gm-storyline-wizard__validation-item gm-storyline-wizard__validation-item--warning';
                const warningFinding = findForMessage(message);
                warningItem.textContent = `↳ ${stageName}: ${plainValidationMessage(message, warningFinding)}`;
                appendWarningAction(warningItem, message, warningFinding);
                validationListEl.appendChild(warningItem);
              });
            }
            findings.forEach((finding) => {
              if (!finding || typeof finding !== 'object' || typeof finding.message !== 'string') return;
              const message = finding.message;
              if (!message.trim() || renderedMessages.has(message.trim())) return;
              renderedMessages.add(message.trim());
              const isError = finding.severity === 'error';
              const findingItem = document.createElement('li');
              findingItem.className = `gm-storyline-wizard__validation-item gm-storyline-wizard__validation-item--${isError ? 'error' : 'warning'}`;
              findingItem.textContent = `↳ ${stageName}: ${plainValidationMessage(message, finding)}`;
              if (!isError) {
                renderedWarnings.add(message.trim());
                appendWarningAction(findingItem, message, finding);
              }
              validationListEl.appendChild(findingItem);
            });
          });
          const stageForMessage = (message) => {
            const candidates = [
              ...stages,
              ...(Array.isArray(storylineWarningStatus?.validation_stages) ? storylineWarningStatus.validation_stages : []),
            ];
            const match = candidates.find((stage) => [
              ...(Array.isArray(stage?.warnings) ? stage.warnings : []),
              ...(Array.isArray(stage?.errors) ? stage.errors : []),
              ...(Array.isArray(stage?.findings) ? stage.findings.map((finding) => finding?.message) : []),
            ].some((candidate) => String(typeof candidate === 'string' ? candidate : candidate?.message || '').trim() === message.trim()));
            return match ? validationStageLabel(match.stage) : validationStageLabels.warning_review;
          };
          Object.entries(reviewableWarnings).forEach(([warningId, row]) => {
            const message = String(row?.message || '').trim();
            if (!message || renderedWarnings.has(message)) return;
            renderedWarnings.add(message);
            const stageName = stageForMessage(message);
            const warningItem = document.createElement('li');
            warningItem.className = 'gm-storyline-wizard__validation-item gm-storyline-wizard__validation-item--warning';
            warningItem.textContent = `↳ ${stageName}: ${row.message}`;
            appendWarningAction(warningItem, row.message, { ...row, id: warningId });
            validationListEl.appendChild(warningItem);
          });
        }

        async function renderNarrativeAnalysis(analysis) {
          if (analysisSummaryEl) {
            analysisSummaryEl.textContent = '';
          }
          if (!analysis || typeof analysis !== 'object' || !storylineFlowGraph) {
            return;
          }
          const metrics = analysis.metrics || {};
          if (analysisSummaryEl) {
            analysisSummaryEl.textContent = `${Number(metrics.chapter_count || 0)} chapters • ${Number(metrics.scene_count || 0)} scenes • ${Number(metrics.actor_count || 0)} actors • ${Number(metrics.conflict_count || 0)} conflicts • ${Number(metrics.branch_decision_count || 0)} decisions • ${Number(metrics.branch_choice_count || 0)} choices`;
          }
          await storylineFlowGraph.render(analysis.graph);
        }

        function setAssistantStatus(text) {
          if (!assistantStatus) {
            return;
          }
          const message = String(text || '').trim();
          assistantStatus.textContent = message;
          assistantStatus.hidden = message === '';
          if (message !== '' && assistantLog) {
            assistantLog.appendChild(assistantStatus);
            assistantLog.scrollTop = assistantLog.scrollHeight;
          }
        }

        function setAssistantBusy(busy) {
          assistantBusy = busy;
          assistantPanel?.setAttribute('aria-busy', busy ? 'true' : 'false');
          if (busy) {
            wizard.querySelectorAll('input, textarea, select, button').forEach((control) => {
              if (!assistantBusyControls.has(control)) {
                assistantBusyControls.set(control, control.disabled);
              }
              control.disabled = true;
            });
          } else {
            assistantBusyControls.forEach((disabled, control) => {
              control.disabled = disabled;
            });
            assistantBusyControls.clear();
            applyDraftOwnershipState();
          }
          if (assistantSend) {
            assistantSend.disabled = busy || !draftCanEdit;
          }
          resumeWorkButton.disabled = busy || !draftCanEdit;
          stopWorkButton.disabled = busy;
          skipWorkButton.disabled = busy || !draftCanEdit;
          wizard.querySelectorAll('[data-gm-assistant-prompt]').forEach((button) => {
            button.disabled = busy;
          });
          updateWarningAvailability();
          refreshIdentityActionAvailability();
        }

        function applyWorkActionButtons(progress) {
          const actions = Array.isArray(progress?.allowed_actions) ? progress.allowed_actions : [];
          const canResume = actions.includes('resume');
          const canCancel = actions.includes('cancel');
          const canSkip = actions.includes('skip');
          resumeWorkButton.hidden = !canResume;
          stopWorkButton.hidden = !canCancel;
          skipWorkButton.hidden = !canSkip;
          resumeWorkButton.disabled = assistantBusy || !draftCanEdit || !canResume;
          stopWorkButton.disabled = assistantBusy || !canCancel;
          skipWorkButton.disabled = assistantBusy || !draftCanEdit || !canSkip;
        }

        function summarizeWorkFailure(progress) {
          const failure = progress?.failure || {};
          const firstFinding = Array.isArray(failure.findings) ? failure.findings.find((row) => row?.message) : null;
          const detail = firstFinding?.message || failure.error || 'A saved work batch failed validation.';
          const label = String(failure.label || '').trim();
          const attempts = Number(progress?.failed_attempts || 0);
          const maxAttempts = Number(progress?.max_failed_attempts || 0);
          const prefix = label ? `Saved batch paused at ${label}.` : 'Saved batch paused.';
          if (progress?.allowed_actions?.includes('resume')) {
            return `${prefix} ${detail} (attempt ${attempts} of ${maxAttempts}).`;
          }
          return `${prefix} ${detail} Attempts are exhausted; stop saved work and rephrase the request.`;
        }

        function resolveDraftUrl(template, id) {
          if (!template || !id) {
            return '';
          }
          return template.replace('{draft_id}', encodeURIComponent(id));
        }

        function resolveStorylineImageUrl(target) {
          if (!storylineObjectImageUrlTemplate || !draftId || !target?.kind || !target?.objectId) {
            return '';
          }
          return storylineObjectImageUrlTemplate
            .replace('{draft_id}', encodeURIComponent(draftId))
            .replace('{kind}', encodeURIComponent(String(target.kind)))
            .replace('{object_id}', encodeURIComponent(String(target.objectId)));
        }

        async function generateStorylineTargetImage(target) {
          const endpoint = resolveStorylineImageUrl(target);
          if (!endpoint) {
            throw new Error('storyline_image_url_unavailable');
          }
          if (!csrfToken) {
            csrfToken = await fetchCsrfToken();
          }
          const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': csrfToken,
            },
            body: '{}',
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            throw new Error(payload?.error?.message || payload?.error?.code || `storyline_image_${response.status}`);
          }
          return payload?.data || {};
        }

        async function fetchCsrfToken() {
          const response = await fetch('/session/token', { credentials: 'same-origin' });
          if (!response.ok) {
            throw new Error(`token_${response.status}`);
          }
          return (await response.text()).trim();
        }

        function entriesFromCollection(collection, keys) {
          const rows = wizard.querySelectorAll(`[data-rows="${collection}"] .gm-storyline-wizard__row`);
          const templateRow = wizard.querySelector(`[data-row-template="${collection}"]`)
            ?.content.querySelector('.gm-storyline-wizard__row');
          return Array.from(rows).map((row) => {
            const item = {};
            keys.forEach((key) => {
              item[key] = fieldValue(row.querySelector(`[data-col-field="${key}"]`)).trim();
            });
            return { row, item };
          }).filter(({ row, item }) => {
            const source = rowSource.get(row);
            const hasNoSavedValues = !source || (
              typeof source === 'object'
              && !Array.isArray(source)
              && Object.keys(source).length === 0
            );
            const untouchedPlaceholder = hasNoSavedValues && Boolean(templateRow)
              && Object.entries(item).every(([key, value]) => {
                const field = row.querySelector(`[data-col-field="${key}"]`);
                if (field?.dataset.autoDerived === 'true') {
                  return true;
                }
                const templateField = templateRow.querySelector(`[data-col-field="${key}"]`);
                return !templateField || value === fieldValue(templateField).trim();
              });
            if (untouchedPlaceholder) {
              return false;
            }
            return Object.entries(item).some(([key, value]) => {
              if (value === '' || (collection === 'conflict_entries' && key === 'status' && value === 'active')) {
                return false;
              }
              const field = row.querySelector(`[data-col-field="${key}"]`);
              return field?.dataset.autoDerived !== 'true';
            });
          });
        }

        function listFromCollection(collection, keys) {
          return entriesFromCollection(collection, keys).map(({ item }) => item);
        }

        // The saved record with the form's values over it. A field left empty
        // that the record never had stays absent.
        function withEdits(source, edited) {
          const result = { ...source };
          Object.entries(edited).forEach(([key, value]) => {
            if (value !== '' || key in source) {
              result[key] = value;
            }
          });
          return result;
        }

        function institutionOptionLabel(institution) {
          const template = wizard.querySelector('[data-row-template="institution_entries"]')
            ?.content.querySelector('[data-col-field="domain"]');
          const option = Array.from(template?.options || [])
            .find((candidate) => candidate.value === institution.domain);
          const kind = option?.dataset.short || option?.textContent?.trim() || institution.domain || 'Institution';
          return `${institution.name || institution.institution_id || 'Institution'} (${kind})`;
        }

        function fillInstitutionOptions(scope, excludedId) {
          scope.querySelectorAll('select[data-institution-options]').forEach((select) => {
            const current = select.value;
            const placeholder = select.querySelector('option[value=""]');
            Array.from(select.options).forEach((option) => {
              if (option !== placeholder) {
                option.remove();
              }
            });
            savedInstitutions
              .filter((institution) => institution.institution_id && institution.institution_id !== excludedId)
              .forEach((institution) => {
                const option = document.createElement('option');
                option.value = institution.institution_id;
                option.textContent = institutionOptionLabel(institution);
                select.appendChild(option);
              });
            if (current && !Array.from(select.options).some((option) => option.value === current)) {
              select.add(new Option(`${current} (current)`, current));
            }
            select.value = current;
          });
        }

        function persistRowField(row, key, value) {
          if (!row || !value) {
            return;
          }
          const field = row.querySelector(`[data-col-field="${key}"]`);
          if (field instanceof HTMLInputElement && field.value.trim() === '') {
            field.value = value;
            field.dataset.autoDerived = 'true';
          }
        }

        function persistCollectionField(collection, keys, index, key, value) {
          persistRowField(rowsForCollection(collection)[index], key, value);
        }

        function populateReferenceSelect(select, entries, options = {}) {
          if (!(select instanceof HTMLSelectElement)) {
            return;
          }
          const currentValues = select.multiple
            ? Array.from(select.selectedOptions).map((option) => option.value).filter(Boolean)
            : (select.value ? [select.value] : []);
          const { includeBlank = true, blankLabel = '', context = '' } = options;
          const signature = JSON.stringify([currentValues, includeBlank, blankLabel, context, entries]);
          if (select.dataset.referenceSignature === signature) {
            return;
          }
          select.dataset.referenceSignature = signature;
          const seen = new Set();
          const normalized = [];
          (entries || []).forEach((entry) => {
            const value = Array.isArray(entry) ? String(entry[0] ?? '') : '';
            const label = Array.isArray(entry) ? String(entry[1] ?? value) : '';
            if (!value || seen.has(value)) {
              return;
            }
            seen.add(value);
            normalized.push([value, label]);
          });
          select.replaceChildren();
          if (includeBlank) {
            select.add(new Option(blankLabel || select.dataset.blankLabel || '—', ''));
          }
          normalized.forEach(([value, label]) => select.add(new Option(label, value)));
          currentValues.forEach((current) => {
            if (!seen.has(current)) {
              seen.add(current);
              select.add(new Option(`${current} (current)`, current));
            }
          });
          if (select.multiple) {
            const selected = new Set(currentValues);
            Array.from(select.options).forEach((option) => {
              option.selected = selected.has(option.value);
            });
            return;
          }
          select.value = currentValues[0] || '';
        }

        function referenceOptions(blueprint) {
          const actors = blueprint?.objects?.actors?.generation_specs || [];
          const dungeons = blueprint?.objects?.dungeons?.generation_specs || [];
          const rooms = blueprint?.objects?.rooms?.generation_specs || [];
          const scenes = blueprint?.process_flow?.scenes || [];
          const chapters = blueprint?.process_flow?.chapters || [];
          const tasks = blueprint?.process_flow?.tasks || [];
          const choices = blueprint?.process_flow?.branch_choices || [];
          const objectives = blueprint?.process_flow?.objectives || [];
          const conflicts = blueprint?.process_flow?.conflicts || [];
          const items = blueprint?.objects?.items?.generation_specs || [];
          const institutions = blueprint?.objects?.institutions || [];
          const actorOptions = actors.map((actor) => [actor.actor_id, actor.display_name || actor.role || actor.actor_id]);
          const dungeonOptions = dungeons.map((dungeon) => [dungeon.dungeon_id, `${dungeon.purpose || 'District'} (district)`]);
          const roomOptions = rooms.map((room) => [room.room_id, `${room.narrative || room.room_id} (room)`]);
          const itemOptions = items.map((item) => [item.item_id, item.purpose || item.reward || item.item_id]);
          const storylineId = String(blueprint?.storyline_id || '').trim();
          const storylineOptions = [
            ...(storylineId ? [[storylineId, blueprint?.storyline_title || storylineId]] : []),
            ['storyline', 'Entire storyline'],
          ];
          return {
            actors: actorOptions,
            rooms: roomOptions,
            districts: dungeonOptions,
            places: [...dungeonOptions, ...roomOptions],
            items: itemOptions,
            objective_targets: [...actorOptions, ...itemOptions, ...roomOptions],
            storyline: storylineOptions,
            scenes: scenes.map((scene) => [scene.scene_id, scene.title || scene.summary || scene.scene_id]),
            chapters: chapters.map((chapter) => [chapter.chapter_id, chapter.title || chapter.chapter_id]),
            tasks: tasks.map((task) => [task.task_id, task.goal?.text || task.gm_notes || task.task_id]),
            choices: choices.map((choice) => [choice.choice_id, choice.label || choice.choice_id]),
            objectives: objectives.map((objective) => [objective.objective_id, objective.title || objective.description || objective.objective_id]),
            conflicts: conflicts.map((conflict) => [conflict.conflict_id, conflict.title || conflict.conflict_id]),
            institutions: institutions
              .filter((institution) => institution && institution.institution_id)
              .map((institution) => [institution.institution_id, institutionOptionLabel(institution)]),
          };
        }

        // Options that depend on a sibling field (an effect target_type, an objective type).
        const contextListFor = {
          target_id: {
            room: 'rooms',
            district: 'districts',
            location: 'places',
            world: 'world',
            task: 'tasks',
            scene: 'scenes',
            conflict: 'conflicts',
            chapter: 'chapters',
            storyline: 'storyline',
          },
          target: {
            interact: 'objective_targets',
            investigate: 'objective_targets',
            kill: 'objective_targets',
          },
          location: {
            explore: 'places',
            interact: 'places',
            investigate: 'places',
            kill: 'places',
            collect: 'places',
            escort: 'places',
          },
          destination: {
            escort: 'places',
          },
        };

        function referenceContextValue(select) {
          const contextField = select.dataset.referenceContext;
          if (!contextField) {
            return '';
          }
          const scope = select.closest('.gm-storyline-wizard__row, .gm-storyline-wizard__subrow') || select.parentElement;
          if (!scope) {
            return '';
          }
          const field = scope.querySelector(`[data-col-field="${contextField}"], [data-sub-field="${contextField}"]`);
          return field ? fieldValue(field).trim() : '';
        }

        function refreshReferenceSelects(blueprint) {
          if (!wizard) {
            return;
          }
          const options = referenceOptions(blueprint);
          const keyFor = {
            actor_ids: 'actors',
            character_ids: 'actors',
            actor_id: 'actors',
            source_actor_id: 'actors',
            target_actor_id: 'actors',
            trigger_source_id: 'actors',
            leader_actor_id: 'actors',
            storyline_entry_actor: 'actors',
            storyline_entry_broker: 'actors',
            entry_actor_id: 'actors',
            entry_broker_id: 'actors',
            storyline_entry_location: 'places',
            entry_location_id: 'places',
            location_id: 'places',
            seat_id: 'places',
            room_ids: 'rooms',
            room_id: 'rooms',
            dungeon_id: 'districts',
            entrance_room: 'rooms',
            scene_id: 'scenes',
            introduced_scene_id: 'scenes',
            escalation_scene_ids: 'scenes',
            resolved_scene_id: 'scenes',
            resolved_scene_ids: 'scenes',
            open_thread_scene_ids: 'scenes',
            foreshadows_scene_id: 'scenes',
            target_scene_id: 'scenes',
            chapter_id: 'chapters',
            task_id: 'tasks',
            source_task_id: 'tasks',
            target_task_id: 'tasks',
            unlocks_to: 'tasks',
            quest_id: 'tasks',
            objective_id: 'objectives',
            objective_ids: 'objectives',
            decision_choice_id: 'choices',
            choice_id: 'choices',
            conflict_id: 'conflicts',
            item: 'items',
            item_id: 'items',
            prerequisite_ids: 'items',
            location: 'places',
            destination: 'places',
            institution_id: 'institutions',
            toward_institution_id: 'institutions',
            parent_institution_id: 'institutions',
          };
          wizard.querySelectorAll('select[data-reference-key]').forEach((select) => {
            const key = select.dataset.referenceKey;
            let listKey = keyFor[key];
            let context = '';
            if (select.dataset.referenceContext) {
              const contextValue = referenceContextValue(select);
              context = `${select.dataset.referenceContext}:${contextValue}`;
              const mapped = (contextListFor[key] || {})[contextValue];
              if (mapped === 'world') {
                populateReferenceSelect(select, [['world', 'World']], {
                  includeBlank: true,
                  blankLabel: select.dataset.blankLabel || '',
                  context,
                });
                return;
              }
              if (mapped) {
                listKey = mapped;
              }
            }
            if (!listKey || !options[listKey]) {
              return;
            }
            const multiple = select.multiple || key.endsWith('_ids') && key !== 'room_id' && key !== 'item_id';
            if (multiple) {
              const current = new Set(Array.from(select.selectedOptions).map((option) => option.value).filter(Boolean));
              populateReferenceSelect(select, options[listKey], { includeBlank: false, context });
              Array.from(select.options).forEach((option) => {
                option.selected = current.has(option.value);
              });
              return;
            }
            populateReferenceSelect(select, options[listKey], {
              includeBlank: key !== 'storyline_entry_introduction_path',
              blankLabel: select.dataset.blankLabel || '',
              context,
            });
          });
        }

        // Sub-rows of a row: an institution's stances, an actor's affiliations.
        function addSubRow(row, kind, seed = {}) {
          const subrow = wizard.querySelector(`[data-subrow-template="${kind}"]`)
            .content.querySelector('.gm-storyline-wizard__subrow').cloneNode(true);
          // An institution holds no stance toward itself.
          fillInstitutionOptions(subrow, kind === 'stances' ? (rowSource.get(row).institution_id || '') : '');
          subrow.querySelectorAll('[data-sub-field]').forEach((field) => {
            const value = seed[field.getAttribute('data-sub-field')];
            if (value != null) {
              field.value = String(value);
            }
          });
          rowSource.set(subrow, seed);
          row.querySelector(`[data-subrows="${kind}"] [data-subrow-list]`).appendChild(subrow);
          return subrow;
        }

        function subRowsOf(row, kind) {
          return Array.from(row.querySelectorAll(`[data-subrows="${kind}"] .gm-storyline-wizard__subrow`)).map((subrow) => {
            const edited = {};
            subrow.querySelectorAll('[data-sub-field]').forEach((field) => {
              edited[field.getAttribute('data-sub-field')] = fieldValue(field).trim();
            });
            return { source: rowSource.get(subrow), edited };
          });
        }

        function institutionsFromForm() {
          return Array.from(wizard.querySelectorAll('[data-rows="institution_entries"] .gm-storyline-wizard__row')).map((row) => {
            const source = rowSource.get(row);
            const edited = {};
            collections.institution_entries.forEach((key) => {
              edited[key] = fieldValue(row.querySelector(`[data-col-field="${key}"]`)).trim();
            });
            const stances = subRowsOf(row, 'stances')
              .filter((stance) => stance.edited.toward_institution_id !== '' || stance.edited.reason !== '')
              .map((stance) => withEdits(stance.source, stance.edited));
            if (stances.length === 0 && Object.values(edited).every((value) => value === '')) {
              return null;
            }
            const institution = withEdits(source, edited);
            if (stances.length > 0 || 'stances' in source) {
              institution.stances = stances;
            }
            return institution;
          }).filter((institution) => institution !== null);
        }

        function affiliationsFromRow(row) {
          return subRowsOf(row, 'affiliations')
            .filter((affiliation) => affiliation.edited.institution_id !== '')
            .map(({ source, edited }) => withEdits(source, {
              institution_id: edited.institution_id,
              // Member is the standing of an affiliation that states none.
              standing: edited.standing === 'member' && !('standing' in source) ? '' : edited.standing,
            }));
        }

        const collectionHeadlineContracts = {
          chapters: { label: 'Chapter', name: ['title', 'chapter_id'] },
          scenes: { label: 'Scene', name: ['title', 'scene_id'] },
          conflict_entries: { label: 'Conflict', name: ['title', 'conflict_id'] },
          relationship_entries: { label: 'Relationship', name: ['source_actor_id', 'target_actor_id'], separator: ' → ' },
          task_entries: { label: 'Quest', name: ['goal_text', 'task_id'], category: 'status' },
          approach_entries: { label: 'Way', name: ['label', 'approach_id'] },
          branch_choice_entries: { label: 'Choice', name: ['label', 'choice_id'] },
          branch_actor_effect_entries: { label: 'Actor effect', name: ['actor_id', 'choice_id'], separator: ' · ' },
          branch_environment_effect_entries: { label: 'Environment effect', name: ['target_id', 'choice_id'], separator: ' · ' },
          branch_storyline_effect_entries: { label: 'Storyline effect', name: ['target_id', 'choice_id'], separator: ' · ' },
          objective_entries: { label: 'Objective', name: ['description', 'objective_id'], category: 'type' },
          institution_entries: { label: 'Institution', name: ['name', 'institution_id'], category: 'domain' },
          actor_entries: { label: 'Actor', name: ['display_name', 'actor_id', 'contact_id'], category: 'role' },
          dungeon_entries: { label: 'District', name: ['dungeon_id'] },
          room_entries: { label: 'Room', name: ['room_id'] },
          item_entries: { label: 'Item', name: ['item_id'], category: 'purpose' },
        };

        function collectionHeadlineValue(row, fields, separator = ' · ', humanizeIds = true) {
          const values = fields
            .map((field) => {
              const raw = row.querySelector(`[data-col-field="${field}"]`)?.value.trim() || '';
              if (!raw) return '';
              return humanizeIds && field.endsWith('_id') ? humanizeOutlineLabel(raw, '') : raw;
            })
            .filter(Boolean);
          return values.length > 1 && separator === ' · '
            ? values[0]
            : values.join(separator);
        }

        function collectionCategoryValue(row, field) {
          if (!field) return '';
          const control = row.querySelector(`[data-col-field="${field}"]`);
          if (control instanceof HTMLSelectElement) {
            const option = control.selectedOptions[0];
            return option?.dataset.short || option?.textContent?.trim() || '';
          }
          return control?.value.trim() || '';
        }

        function updateCollectionRowHeadline(collection, row) {
          const contract = collectionHeadlineContracts[collection];
          if (!contract || !row) return;
          let headline = row.querySelector(':scope > .gm-storyline-wizard__row-headline');
          if (!headline) {
            headline = document.createElement('header');
            headline.className = 'gm-storyline-wizard__row-headline';
            const label = document.createElement('span');
            label.className = 'gm-storyline-wizard__row-category';
            const name = document.createElement('h4');
            name.className = 'gm-storyline-wizard__row-name';
            headline.append(label, name);
            row.prepend(headline);
          }
          const siblings = Array.from(row.parentElement?.children || []);
          const fallback = `${contract.label} ${Math.max(1, siblings.indexOf(row) + 1)}`;
          const rawId = collectionHeadlineValue(row, contract.name, contract.separator, false);
          const id = collectionHeadlineValue(row, contract.name, contract.separator);
          const kind = collection === 'dungeon_entries'
            ? 'dungeon'
            : (collection === 'room_entries' ? 'room' : '');
          const name = kind && Object.hasOwn(objectLabels[kind] || {}, rawId)
            ? String(objectLabels[kind][rawId] || '').trim()
            : id;
          const bindingContext = collection === 'room_entries'
            ? [
              collectionCategoryValue(row, 'chapter_id'),
              collectionCategoryValue(row, 'scene_id'),
            ].filter(Boolean).map((value) => humanizeOutlineLabel(value, '')).filter(Boolean).join(' · ')
            : '';
          const category = collectionCategoryValue(row, contract.category);
          headline.querySelector('.gm-storyline-wizard__row-category').textContent = category
            ? `${contract.label} · ${category}`
            : contract.label;
          const displayName = `${name || fallback}${bindingContext ? ` · ${bindingContext}` : ''}`;
          headline.querySelector('.gm-storyline-wizard__row-name').textContent = displayName;
          updateCollectionObjectMedia(collection, row, displayName);
        }

        function updateCollectionObjectMedia(collection, row, fallbackLabel) {
          if (!['actor_entries', 'dungeon_entries', 'room_entries', 'institution_entries', 'item_entries'].includes(collection)) return;
          const kind = collection === 'actor_entries'
            ? 'actor'
            : (collection === 'dungeon_entries'
              ? 'dungeon'
              : (collection === 'room_entries'
                ? 'room'
                : (collection === 'item_entries'
                  ? 'item'
                  : (collection === 'institution_entries'
                    ? 'institution'
                    : (collection === 'task_entries' ? 'task' : 'objective')))));
          const idField = {
            actor: 'actor_id',
            dungeon: 'dungeon_id',
            room: 'room_id',
            item: 'item_id',
            institution: 'institution_id',
            task: 'task_id',
            objective: 'objective_id',
          }[kind] || 'institution_id';
          const id = (row.querySelector(`[data-col-field="${idField}"]`)?.value || '').trim();
          const isDraftScoped = isDraftScopedObjectId(id);
          row.classList.add('gm-storyline-wizard__row--compact-object');
          const compact = row.querySelector(':scope > .gm-storyline-wizard__compact-object')
            || document.createElement('div');
          compact.className = 'gm-storyline-wizard__compact-object';
          const editorTemplate = String(objectEditorTemplates[kind] || '');
          const compactHref = id && !isDraftScoped && editorTemplate
            ? (kind === 'dungeon' ? dungeonEditorHref(editorTemplate, id) : editorTemplate.replace('{object_id}', encodeURIComponent(id)))
            : (kind === 'institution' && draftId
              ? `/game-master/storyline-builder/institution/${encodeURIComponent(id)}?draft_id=${encodeURIComponent(draftId)}`
              : '');
          const compactLabel = fallbackLabel || id || kind;
          const compactPercent = bindingValidationPercent(kind, id, row);
          const hierarchyRow = objectValidationRow(kind, id, row);
          const checkSummary = summarizeValidationChecks(hierarchyRow || {});
          const compactLink = document.createElement(compactHref ? 'a' : 'span');
          compactLink.className = 'gm-storyline-wizard__compact-object-link';
          if (compactHref) {
            compactLink.href = compactHref;
            compactLink.target = '_blank';
            compactLink.rel = 'noopener';
            compactLink.textContent = `Open ${compactLabel}`;
          } else {
            compactLink.textContent = compactLabel;
          }
          const compactScore = document.createElement('strong');
          compactScore.className = 'gm-storyline-wizard__compact-object-score';
          compactScore.textContent = `${compactPercent}%`;
          if (checkSummary.total > 0 || checkSummary.outstanding.length > 0) {
            compactScore.setAttribute(
              'aria-label',
              checkSummary.total > 0
                ? `${compactPercent}% validation complete (${checkSummary.passed}/${checkSummary.total} checks passed)`
                : `${compactPercent}% validation complete (${checkSummary.warnings.length} warnings)`,
            );
            compactScore.title = validationCheckOutstandingText(checkSummary);
          } else {
            compactScore.setAttribute('aria-label', `${compactPercent}% validation complete`);
          }
          const compactPreview = document.createElement('span');
          compactPreview.className = 'gm-storyline-wizard__compact-object-preview';
          const compactRowSource = rowSource.get(row) || {};
          const inheritedPreview = inheritedImagePreview(hierarchyRow, kind, objectImagePreviewCache);
          const renderPreview = (url, alt) => {
            const image = document.createElement('img');
            image.src = url;
            image.alt = alt;
            compactPreview.replaceChildren(image);
            compactPreview.classList.remove('is-empty');
          };
          const renderNoImage = (message = 'No image yet') => {
            const placeholder = document.createElement('span');
            placeholder.className = 'gm-storyline-wizard__compact-object-no-image';
            placeholder.textContent = message;
            compactPreview.replaceChildren(placeholder);
            compactPreview.classList.add('is-empty');
          };
          const setMediaStatus = (message = '') => {
            compactPreview.title = message;
          };
          let imageState = null;
          if (kind === 'institution') {
            imageState = institutionImageState.get(row);
            if (!imageState || imageState.id !== id) {
              imageState = { id, previewUrl: '', versions: [], loaded: false, error: '', request: 0 };
              institutionImageState.set(row, imageState);
            }
          }
          const portraitUrl = kind === 'actor' ? String(compactRowSource.portrait_url || '') : '';
          const institutionPreview = imageState ? String(imageState.previewUrl || '') : '';
          const ownKey = `${kind}:${id}`;
          if (portraitUrl) {
            renderPreview(portraitUrl, `${compactLabel} portrait`);
          } else if (institutionPreview) {
            renderPreview(institutionPreview, `${compactLabel} image`);
          } else if (String(compact.dataset.imageUrl || '')) {
            renderPreview(String(compact.dataset.imageUrl), `${compactLabel} image`);
          } else if (inheritedPreview.url) {
            renderPreview(inheritedPreview.url, `${compactLabel} image`);
          } else if (!isDraftScoped && id && objectImagePreviewCache.get(ownKey)) {
            compact.dataset.imageUrl = String(objectImagePreviewCache.get(ownKey));
            renderPreview(compact.dataset.imageUrl, `${compactLabel} ${kind === 'actor' ? 'portrait' : 'image'}`);
          } else {
            renderNoImage(imageState && imageState.error ? 'Image history failed' : 'No image yet');
            const pendingKeys = [];
            if (!isDraftScoped && id && objectImageUrlTemplate && !objectImagePreviewCache.has(ownKey)) {
              pendingKeys.push(ownKey);
            }
            inheritedPreview.pendingKeys.forEach((key) => {
              if (!pendingKeys.includes(key) && !objectImagePreviewCache.has(key)) pendingKeys.push(key);
            });
            const pendingKeyString = pendingKeys.join('|');
            if (pendingKeys.length && objectImageUrlTemplate && compact.dataset.previewPending !== pendingKeyString) {
              compact.dataset.previewPending = pendingKeyString;
              (async () => {
                for (const key of pendingKeys) {
                  const url = await loadObjectImagePreview(key);
                  if (!url) continue;
                  if (!compact.isConnected) return;
                  if (key === ownKey) compact.dataset.imageUrl = url;
                  renderPreview(url, `${compactLabel} ${kind === 'actor' ? 'portrait' : 'image'}`);
                  return;
                }
              })();
            }
          }

          const mediaControls = [];
          const canEditDraft = draftCanEdit && viewedRevision === null;
          if (kind === 'actor' && canEditDraft) {
            const generate = document.createElement('button');
            generate.type = 'button';
            generate.className = 'btn btn-secondary btn-sm';
            generate.textContent = portraitUrl ? 'Regenerate portrait' : 'Generate portrait';
            generate.addEventListener('click', async () => {
              const actorId = (row.querySelector('[data-col-field="actor_id"]')?.value || '').trim();
              if (!draftId || !actorId || !actorPortraitUrlTemplate) {
                setMediaStatus('Load a saved actor before generating a portrait.');
                return;
              }
              generate.disabled = true;
              generate.textContent = 'Waiting on image provider…';
              setMediaStatus('Generating portrait…');
              try {
                if (!csrfToken) csrfToken = await fetchCsrfToken();
                const response = await fetch(
                  actorPortraitUrlTemplate
                    .replace('{draft_id}', encodeURIComponent(draftId))
                    .replace('{actor_id}', encodeURIComponent(actorId)),
                  {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': csrfToken },
                  },
                );
                const body = await response.json().catch(() => ({}));
                if (!response.ok) {
                  throw new Error(body?.error?.message || body?.error?.code || `portrait_${response.status}`);
                }
                const returnedUrl = String(body?.data?.portrait_url || '');
                if (!returnedUrl) throw new Error('portrait_url_missing');
                const source = rowSource.get(row) || {};
                source.portrait_url = returnedUrl;
                rowSource.set(row, source);
                if (Number.isFinite(Number(body?.data?.draft_revision))) {
                  draftRevision = Number(body.data.draft_revision);
                }
                setMediaStatus('Portrait generated.');
                updateCollectionObjectMedia(collection, row, fallbackLabel);
              }
              catch (error) {
                generate.disabled = false;
                generate.textContent = portraitUrl ? 'Regenerate portrait' : 'Generate portrait';
                generate.title = `Portrait generation failed: ${error.message}`;
                setMediaStatus(`Portrait generation failed: ${error.message}`);
              }
            });
            mediaControls.push(generate);
          }
          else if (kind === 'institution') {
            if (canEditDraft) {
              const generate = document.createElement('button');
              generate.type = 'button';
              generate.className = 'btn btn-secondary btn-sm';
              generate.textContent = institutionPreview ? 'Regenerate image' : 'Generate image';
              generate.addEventListener('click', async () => {
                const objectId = (row.querySelector('[data-col-field="institution_id"]')?.value || '').trim();
                if (!draftId || !objectId || !objectImageUrlTemplate) {
                  setMediaStatus('Save the institution before generating an image.');
                  return;
                }
                let state = institutionImageState.get(row);
                if (!state || state.id !== objectId) {
                  state = { id: objectId, previewUrl: '', versions: [], loaded: true, error: '', request: 0 };
                  institutionImageState.set(row, state);
                }
                generate.disabled = true;
                generate.textContent = 'Waiting on image provider…';
                setMediaStatus('Generating institution image…');
                const request = ++state.request;
                try {
                  if (!csrfToken) csrfToken = await fetchCsrfToken();
                  const response = await fetch(
                    objectImageUrlTemplate
                      .replace('{draft_id}', encodeURIComponent(draftId))
                      .replace('{kind}', 'institution')
                      .replace('{object_id}', encodeURIComponent(objectId)),
                    {
                      method: 'POST',
                      credentials: 'same-origin',
                      headers: { 'X-CSRF-Token': csrfToken },
                    },
                  );
                  const body = await response.json().catch(() => ({}));
                  if (!response.ok) {
                    throw new Error(body?.error?.message || body?.error?.code || `institution_image_${response.status}`);
                  }
                  if (typeof body?.data?.preview_url !== 'string' || !Array.isArray(body?.data?.versions)) {
                    throw new Error('institution_image_response_invalid');
                  }
                  if (institutionImageState.get(row) === state && state.request === request) {
                    state.previewUrl = body.data.preview_url;
                    state.versions = body.data.versions;
                    state.error = '';
                    state.loaded = true;
                  }
                  setMediaStatus('Institution image generated.');
                  updateCollectionObjectMedia(collection, row, fallbackLabel);
                }
                catch (error) {
                  generate.disabled = false;
                  generate.textContent = institutionPreview ? 'Regenerate image' : 'Generate image';
                  generate.title = `Institution image generation failed: ${error.message}`;
                  setMediaStatus(`Institution image generation failed: ${error.message}`);
                }
              });
              mediaControls.push(generate);
            }
            const versionSelect = document.createElement('select');
            versionSelect.className = 'form-select form-select-sm';
            versionSelect.setAttribute('aria-label', 'Institution image version');
            versionSelect.setAttribute('data-institution-image-version', '');
            (imageState?.versions || []).forEach((version) => {
              const option = document.createElement('option');
              option.value = version.url;
              option.textContent = `Version ${version.version_number}${version.is_primary ? ' (current)' : ''}`;
              versionSelect.appendChild(option);
            });
            if (imageState?.previewUrl) versionSelect.value = imageState.previewUrl;
            versionSelect.hidden = (imageState?.versions || []).length < 2;
            versionSelect.addEventListener('change', () => {
              if (!versionSelect.value) return;
              compact.dataset.imageUrl = versionSelect.value;
              renderPreview(versionSelect.value, `${compactLabel} image`);
            });
            mediaControls.push(versionSelect);
          }

          const unlink = document.createElement('button');
          unlink.type = 'button';
          unlink.className = 'btn btn-secondary btn-sm';
          unlink.dataset.removeRow = '';
          unlink.textContent = 'Unlink';
          unlink.title = `Remove ${compactLabel} from this storyline without deleting the object.`;
          const checkDetails = checkSummary.checks.length ? renderValidationCheckDetails(kind, checkSummary) : null;
          compact.replaceChildren(...[compactPreview, compactLink, compactScore, ...mediaControls, unlink, checkDetails].filter(Boolean));
          const activeVersionSelect = compact.querySelector('[data-institution-image-version]');
          if (activeVersionSelect && imageState?.previewUrl) activeVersionSelect.value = imageState.previewUrl;
          if (!compact.parentElement) {
            row.insertBefore(compact, row.querySelector(':scope > .gm-storyline-wizard__row-headline')?.nextSibling || null);
          }
          if (kind === 'institution' && imageState && id && !imageState.loaded && !isDraftScoped && objectImageUrlTemplate) {
            imageState.loaded = true;
            const request = ++imageState.request;
            const historyUrl = objectImageUrlTemplate
              .replace('{draft_id}', encodeURIComponent(draftId))
              .replace('{kind}', 'institution')
              .replace('{object_id}', encodeURIComponent(id));
            fetch(historyUrl, { credentials: 'same-origin' })
              .then(async (response) => {
                const body = await response.json().catch(() => ({}));
                if (response.status === 404) return null;
                if (!response.ok) {
                  throw new Error(body?.error?.message || body?.error?.code || `image_history_${response.status}`);
                }
                if (typeof body?.data?.preview_url !== 'string' || !Array.isArray(body?.data?.versions)) {
                  throw new Error('institution_image_history_response_invalid');
                }
                return body;
              })
              .then((body) => {
                if (!body || institutionImageState.get(row) !== imageState || imageState.request !== request || !row.isConnected) return;
                imageState.previewUrl = body.data.preview_url;
                imageState.versions = body.data.versions;
                imageState.error = '';
                updateCollectionObjectMedia(collection, row, fallbackLabel);
              })
              .catch((error) => {
                if (institutionImageState.get(row) !== imageState || imageState.request !== request || !row.isConnected) return;
                imageState.error = error.message;
                setMediaStatus(`Institution image history failed: ${error.message}`);
              });
          }
        }

        function objectValidationRow(kind, id, domRow) {
          const keys = validationObjectKinds[kind];
          if (!keys) return null;
          const [group, field] = keys;
          const targetId = String(id || '').trim();
          if (!targetId) return null;
          const rows = storylineWarningStatus?.hierarchy?.[group] || [];
          if (kind === 'room' && domRow && typeof domRow.querySelector === 'function') {
            const binding = rows.find((entry) => (
              String(entry?.room_id || '') === targetId
              && String(entry?.binding_dungeon_id || '') === String(domRow.querySelector('[data-col-field="dungeon_id"]')?.value || '').trim()
              && String(entry?.binding_chapter_id || '') === String(domRow.querySelector('[data-col-field="chapter_id"]')?.value || '').trim()
              && String(entry?.binding_scene_id || '') === String(domRow.querySelector('[data-col-field="scene_id"]')?.value || '').trim()
            ));
            if (binding) return binding;
          }
          return rows.find((entry) => String(entry?.[field] || '') === targetId) || null;
        }

        function objectValidationPercent(kind, id) {
          return validationPercentForRow(objectValidationRow(kind, id));
        }

        function validationCheckSummary(kind, id, domRow) {
          const row = objectValidationRow(kind, id, domRow);
          const summary = summarizeValidationChecks(row || {});
          return { ...summary, row };
        }

        function itemValidationCheckSummary(itemId) {
          const summary = validationCheckSummary('item', itemId);
          return { passed: summary.passed, total: summary.total, failed: summary.failed };
        }

        function renderValidationCheckDetails(kind, summary) {
          const details = document.createElement('details');
          details.className = 'editor-page__check-details gm-storyline-wizard__compact-object-checks';
          details.dataset.objectChecks = kind;
          const summaryLabel = document.createElement('summary');
          summaryLabel.className = 'editor-page__check-summary';
          summaryLabel.textContent = validationCheckSummaryText(summary);
          details.appendChild(summaryLabel);
          if (summary.checks.length) {
            const list = document.createElement('ul');
            list.className = 'editor-page__check-list';
            summary.checks.forEach((check) => {
              const item = document.createElement('li');
              item.className = `editor-page__check-row editor-page__check-row--${check.state}`;
              const state = document.createElement('span');
              state.className = `editor-page__check-state editor-page__check-state--${check.state}`;
              state.textContent = validationCheckStateLabel(check.state);
              const body = document.createElement('div');
              body.className = 'editor-page__check-body';
              const label = document.createElement('strong');
              label.className = 'editor-page__check-label';
              label.textContent = validationCheckLabel(check);
              body.appendChild(label);
              const detail = validationCheckDetail(check);
              if (detail) {
                const detailNode = document.createElement('span');
                detailNode.className = 'editor-page__check-detail';
                detailNode.textContent = detail;
                body.appendChild(detailNode);
              }
              const metaParts = validationCheckMetaParts(check);
              if (metaParts.length) {
                const meta = document.createElement('span');
                meta.className = 'editor-page__check-meta';
                meta.textContent = metaParts.join(' · ');
                body.appendChild(meta);
              }
              item.append(state, body);
              list.appendChild(item);
            });
            details.appendChild(list);
          }
          return details;
        }

        function loadObjectImagePreview(key) {
          if (objectImagePreviewPromises.has(key)) {
            return objectImagePreviewPromises.get(key);
          }
          const [targetKind, ...rest] = key.split(':');
          const targetId = rest.join(':');
          const historyUrl = objectImageUrlTemplate
            .replace('{draft_id}', encodeURIComponent(draftId))
            .replace('{kind}', targetKind)
            .replace('{object_id}', encodeURIComponent(targetId));
          const promise = (async () => {
            try {
              const response = await fetch(historyUrl, { credentials: 'same-origin' });
              if (response.status === 404) {
                objectImagePreviewCache.set(key, null);
                objectImagePreviewPromises.delete(key);
                return null;
              }
              if (!response.ok) {
                objectImagePreviewPromises.delete(key);
                return null;
              }
              const body = await response.json().catch(() => null);
              const url = String(body?.data?.preview_url || '');
              objectImagePreviewCache.set(key, url || null);
              objectImagePreviewPromises.delete(key);
              return url || null;
            } catch (error) {
              objectImagePreviewPromises.delete(key);
              return null;
            }
          })();
          objectImagePreviewPromises.set(key, promise);
          return promise;
        }

        function mountObjectPreview(container, kind, id, hierarchyRow, label) {
          container.replaceChildren();
          const inherited = inheritedImagePreview(hierarchyRow, kind, objectImagePreviewCache);
          const renderImage = (url) => {
            const image = document.createElement('img');
            image.src = url;
            image.alt = `${label} image`;
            container.replaceChildren(image);
            container.classList.remove('is-empty');
          };
          const renderPlaceholder = () => {
            const placeholder = document.createElement('span');
            placeholder.className = 'gm-storyline-wizard__compact-object-no-image';
            placeholder.textContent = 'No image yet';
            container.replaceChildren(placeholder);
            container.classList.add('is-empty');
          };
          if (inherited.url) {
            renderImage(inherited.url);
          } else {
            renderPlaceholder();
          }
          const pendingKeys = inherited.pendingKeys.filter((key) => !objectImagePreviewCache.has(key));
          if (!pendingKeys.length || !objectImageUrlTemplate) {
            return;
          }
          (async () => {
            for (const key of pendingKeys) {
              const url = await loadObjectImagePreview(key);
              if (url) {
                if (container.isConnected) {
                  renderImage(url);
                }
                return;
              }
            }
          })();
        }

        function refreshCompactObjectRows() {
          ['actor_entries', 'dungeon_entries', 'room_entries', 'institution_entries', 'item_entries'].forEach((collection) => {
            const rows = wizard.querySelector(`[data-rows="${collection}"]`);
            refreshCollectionHeadlines(rows, collection);
          });
          renderQuestOutline();
        }

        function bindingValidationPercent(kind, id, row) {
          if (kind !== 'room') {
            return objectValidationPercent(kind, id);
          }
          const binding = (storylineWarningStatus?.hierarchy?.rooms || []).find((entry) => (
            String(entry?.room_id || '') === id
            && String(entry?.binding_dungeon_id || '') === String(row.querySelector('[data-col-field="dungeon_id"]')?.value || '').trim()
            && String(entry?.binding_chapter_id || '') === String(row.querySelector('[data-col-field="chapter_id"]')?.value || '').trim()
            && String(entry?.binding_scene_id || '') === String(row.querySelector('[data-col-field="scene_id"]')?.value || '').trim()
          ));
          return binding ? Number(binding.completion_percent || 0) : objectValidationPercent(kind, id);
        }

        const identityFindingCodes = new Set([
          'draft_id_malformed',
          'draft_id_reserved_word',
          'draft_id_duplicate',
          'draft_id_tombstoned',
        ]);

        const identityRepairCollections = {
          chapters: { kind: 'chapter', field: 'chapter_id' },
          scenes: { kind: 'scene', field: 'scene_id' },
          task_entries: { kind: 'task', field: 'task_id' },
          approach_entries: { kind: 'approach', field: 'approach_id' },
          branch_choice_entries: { kind: 'choice', field: 'choice_id' },
          objective_entries: { kind: 'objective', field: 'objective_id' },
          item_entries: { kind: 'item', field: 'item_id' },
        };

        function identityTombstones() {
          const raw = Array.isArray(draftMetadata?.tombstones) ? draftMetadata.tombstones : [];
          return raw
            .filter((entry) => entry && typeof entry === 'object'
              && String(entry.kind || '').trim() !== ''
              && String(entry.id || '').trim() !== '')
            .map((entry) => ({ kind: String(entry.kind).trim(), id: String(entry.id).trim() }));
        }

        function identityRepairBlockReason() {
          if (!draftId) return 'Load or create a storyline draft first.';
          if (!draftCanEdit) return 'Open the editable storyline working draft first.';
          if (draftLifecycle !== 'editing') return 'Open the editing draft before changing identifiers.';
          if (draftDirty) return 'Save the storyline changes before renaming or removing identifiers.';
          if (assistantBusy) return 'Wait for the GM Agent to finish before changing identifiers.';
          return '';
        }

        function refreshIdentityActionAvailability() {
          if (!wizard) return;
          const buttons = wizard.querySelectorAll('[data-row-rename-identity], [data-row-remove-identity], [data-section-identity-rename], [data-section-identity-remove]');
          buttons.forEach((button) => {
            const reason = identityRepairBlockReason();
            button.disabled = reason !== '';
            button.title = reason;
          });
        }

        function makeIdentityActionButton(label, dataAttribute, value = '') {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-secondary btn-sm';
          button.setAttribute(dataAttribute, value);
          button.textContent = label;
          const reason = identityRepairBlockReason();
          button.disabled = reason !== '';
          button.title = reason;
          return button;
        }

        function makeUnlockedActionButton(label, dataAttribute) {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-secondary btn-sm';
          button.setAttribute(dataAttribute, '');
          button.textContent = label;
          return button;
        }

        function renderSectionValidation(status) {
          for (let step = 1; step <= 8; step += 1) {
            const panel = wizard.querySelector(`[data-step-panel="${step}"]`);
            if (!panel) continue;
            let section = panel.querySelector(':scope > [data-section-validation]');
            if (!section) {
              section = document.createElement('aside');
              section.dataset.sectionValidation = '';
              section.className = 'gm-storyline-wizard__section-validation';
              panel.insertBefore(section, panel.querySelector(':scope > .gm-storyline-wizard__actions'));
            }
            const unique = validationFindingsForStep(status, step);
            section.replaceChildren();
            section.hidden = unique.length === 0;
            if (!unique.length) continue;
            if (step === 7) {
              const acceptedWarnings = Number(status?.accepted_warning_count || 0);
              const openWarnings = Number(status?.open_warning_count || 0);
              const totalWarnings = acceptedWarnings + openWarnings;
              if (Number(status?.error_count || 0) === 0 && totalWarnings > 0) {
                const note = document.createElement('p');
                note.className = 'gm-storyline-wizard__section-validation-note';
                note.textContent = `Automatic validation is ${Number(status?.stages?.find((row) => Number(row?.stage || 0) === 7)?.completion_percent || 0)}% because warning review is ${acceptedWarnings}/${totalWarnings}.`;
                section.appendChild(note);
              }
            }
            const heading = document.createElement('strong');
            heading.textContent = `${unique.length} validation ${unique.length === 1 ? 'finding' : 'findings'}`;
            const list = document.createElement('ul');
            unique.forEach(({ severity, message, finding }) => {
              const item = document.createElement('li');
              item.className = `gm-storyline-wizard__section-validation-item gm-storyline-wizard__section-validation-item--${severity}`;
              const label = document.createElement('strong');
              label.textContent = severity === 'error' ? 'Error: ' : 'Warning: ';
              const placementFinding = String(finding?.code || '') === 'storyline_objective_placement_invalid'
                || String(finding?.code || '') === 'storyline_task_placement_invalid'
                || String(finding?.code || '') === 'scene_location_missing'
                || /has no (location|actor|item|goal) target|not linked to a district/i.test(String(message || ''));
              const displayMessage = placementFinding
                ? formatAssistantFinding({...finding, message, severity})
                : plainTextFromEncoded(message);
              item.append(label, document.createTextNode(displayMessage));
              const findingGuidance = validationGuidanceForFinding(finding, message);
              if (findingGuidance) {
                const guidanceNote = document.createElement('div');
                guidanceNote.className = 'gm-storyline-wizard__validation-guidance';
                guidanceNote.textContent = findingGuidance;
                item.appendChild(guidanceNote);
              }
              if (severity === 'warning') {
                const imageTarget = imageGenerationTargetForFinding(finding, message);
                if (imageTarget && resolveStorylineImageUrl(imageTarget)) {
                  const generate = document.createElement('button');
                  generate.type = 'button';
                  generate.className = 'btn btn-secondary btn-sm';
                  generate.textContent = 'Generate image';
                  if (!draftCanEdit) {
                    generate.disabled = true;
                    generate.title = 'Open an editable draft to generate this image.';
                  }
                  generate.addEventListener('click', async () => {
                    generate.disabled = true;
                    generate.textContent = 'Generating image…';
                    setDraftStatus(`Waiting on image provider and server generation for ${imageTarget.kind}:${imageTarget.objectId}...`);
                    try {
                      await generateStorylineTargetImage(imageTarget);
                      setDraftStatus(`Generated image for ${imageTarget.kind}:${imageTarget.objectId}.`);
                      lastDraftStatusRefreshAt = 0;
                      await refreshCurrentDraftState();
                    } catch (error) {
                      setDraftStatus(`Image generation failed: ${error?.message || 'unknown error'}`);
                    } finally {
                      generate.disabled = !draftCanEdit;
                      generate.textContent = 'Generate image';
                    }
                  });
                  item.append(document.createTextNode(' '), generate);
                }
                const warning = matchReviewableWarning(status, message, finding);
                if (warning.length) {
                  const [warningId, row] = warning;
                  const action = document.createElement('button');
                  action.type = 'button';
                  action.className = 'btn btn-secondary btn-sm';
                  action.dataset.sectionWarningAction = '';
                  action.dataset.editorWarningId = warningId;
                  action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning';
                  const availability = warningAvailability();
                  action.disabled = availability.disabled;
                  if (availability.disabled) action.title = availability.notice;
                  action.addEventListener('click', () => decideWarning(warningId, row.accepted, status));
                  item.append(document.createTextNode(' '), action);
                }
              } else {
                const code = String(finding?.code || '');
                const kind = String(finding?.entity_type || '');
                const entityId = String(finding?.entity_id || '');
                if (identityFindingCodes.has(code) && kind && entityId) {
                  const rename = makeIdentityActionButton('Rename…', 'data-section-identity-rename');
                  rename.addEventListener('click', () => {
                    renameDraftIdentity(kind, entityId, String(finding?.suggestion || ''));
                  });
                  const remove = makeIdentityActionButton('Remove…', 'data-section-identity-remove');
                  remove.addEventListener('click', () => removeDraftIdentity(kind, entityId));
                  item.append(document.createTextNode(' '), rename, document.createTextNode(' '), remove);
                } else if (code === 'orphan_reference') {
                  const pointer = String(finding?.path || '');
                  const target = findPointerTarget(pointer);
                  if (target) {
                    const locate = makeUnlockedActionButton('Locate reference', 'data-section-orphan-locate');
                    locate.addEventListener('click', () => locateReferenceTarget(pointer));
                    item.append(document.createTextNode(' '), locate);
                    if (isScalarPointer(pointer) && target.field) {
                      const clear = makeUnlockedActionButton('Clear reference', 'data-section-orphan-clear');
                      clear.addEventListener('click', () => clearOrphanReference(pointer));
                      item.append(document.createTextNode(' '), clear);
                    }
                  }
                }
                const action = document.createElement('button');
                action.type = 'button';
                action.className = 'btn btn-secondary btn-sm';
                action.textContent = 'Report to GM';
                const reportMessage = placementFinding
                  ? formatAssistantFinding({...finding, message, severity})
                  : message;
                action.addEventListener('click', () => askAssistant(`Fix this storyline validation error: ${reportMessage}`));
                item.append(document.createTextNode(' '), action);
              }
              list.appendChild(item);
            });
            section.append(heading, list);
          }
          const tombstonePanel = wizard.querySelector('[data-step-panel="7"]');
          const tombstoneSection = tombstonePanel?.querySelector(':scope > [data-section-validation]');
          const tombstones = identityTombstones();
          if (!tombstoneSection || !tombstones.length) return;
          tombstoneSection.hidden = false;
          const tombstoneHeading = document.createElement('strong');
          tombstoneHeading.textContent = `${tombstones.length} tombstoned ${tombstones.length === 1 ? 'identifier' : 'identifiers'}`;
          const tombstoneList = document.createElement('ul');
          tombstoneList.dataset.identityTombstones = '';
          tombstones.forEach((tombstone) => {
            const item = document.createElement('li');
            item.className = 'gm-storyline-wizard__section-validation-item';
            item.textContent = `${tombstone.kind}: ${tombstone.id} was deleted and cannot be reused.`;
            tombstoneList.appendChild(item);
          });
          tombstoneSection.append(tombstoneHeading, tombstoneList);
        }

        function pointerSegments(pointer) {
          const clean = String(pointer || '').trim();
          if (!clean.startsWith('/')) return [];
          return clean.slice(1).split('/').map((segment) => segment.replace(/~1/g, '/').replace(/~0/g, '~'));
        }

        function isScalarPointer(pointer) {
          const segments = pointerSegments(pointer);
          if (!segments.length) return false;
          return !/^\d+$/.test(segments[segments.length - 1]);
        }

        function rowsForCollection(collection) {
          return Array.from(wizard.querySelectorAll(`[data-rows="${collection}"] .gm-storyline-wizard__row`));
        }

        function rowField(row, field) {
          if (!row || !field) return null;
          return row.querySelector(`[data-col-field="${field}"]`);
        }

        function fieldValue(field) {
          if (!field) return '';
          if (field instanceof HTMLSelectElement && field.multiple) {
            return Array.from(field.selectedOptions)
              .map((option) => option.value)
              .filter((value) => value !== '')
              .join(', ');
          }
          return String(field.value || '');
        }

        function setFieldValue(field, value) {
          if (!field) return;
          const raw = value == null ? '' : String(value);
          if (field instanceof HTMLSelectElement) {
            const values = field.multiple
              ? raw.split(',').map((part) => part.trim()).filter(Boolean)
              : (raw === '' ? [] : [raw]);
            values.forEach((item) => {
              if (!Array.from(field.options).some((option) => option.value === item)) {
                field.add(new Option(`${item} (current)`, item));
              }
            });
            if (field.multiple) {
              const selected = new Set(values);
              Array.from(field.options).forEach((option) => {
                option.selected = selected.has(option.value);
              });
              return;
            }
            field.value = raw;
            return;
          }
          field.value = raw;
        }

        const OBJECTIVE_TYPE_FIELDS = {
          collect: ['item', 'location', 'wayfinding_hint', 'required'],
          kill: ['target', 'target_label', 'target_aliases', 'location', 'wayfinding_hint', 'required'],
          investigate: ['target', 'target_label', 'target_aliases', 'location', 'wayfinding_hint', 'required'],
          explore: ['location', 'wayfinding_hint', 'search_narration'],
          escort: ['destination', 'location', 'wayfinding_hint', 'children'],
          interact: ['target', 'target_label', 'target_aliases', 'location', 'wayfinding_hint', 'requires_check'],
          composite: ['children'],
        };
        const OBJECTIVE_TYPE_CLEAR_FIELDS = [
          'target', 'target_label', 'target_aliases', 'item', 'location', 'location_id',
          'destination', 'required', 'requires_check', 'search_narration', 'wayfinding_hint',
          'children', 'metric',
        ];

        function syncObjectiveTypeFields(row, { clear = false } = {}) {
          if (!row) return;
          const typeSelect = rowField(row, 'type');
          const typeValue = fieldValue(typeSelect).trim();
          const typeOption = Array.from(typeSelect?.options || []).find((option) => option.value === typeValue);
          const completionKind = typeOption?.dataset.completionKind || '';
          setFieldValue(rowField(row, 'kind'), completionKind);
          if (clear) {
            OBJECTIVE_TYPE_CLEAR_FIELDS.forEach((key) => setFieldValue(rowField(row, key), ''));
          }
          const visibleFields = new Set(['task_id', 'type', 'description', 'next_step', ...(OBJECTIVE_TYPE_FIELDS[typeValue] || [])]);
          const hasTarget = fieldValue(rowField(row, 'target')).trim() !== '';
          if (!hasTarget) {
            ['target_label', 'target_aliases', 'requires_check'].forEach((key) => visibleFields.delete(key));
          }
          const hasLocation = fieldValue(rowField(row, 'location')).trim() !== '';
          if (!hasLocation) {
            visibleFields.delete('wayfinding_hint');
          }
          row.querySelectorAll('[data-col-field]').forEach((field) => {
            const name = field.dataset.colField || '';
            const visible = visibleFields.has(name);
            field.hidden = !visible;
            field.style.display = visible ? '' : 'none';
            if (name === 'children') {
              const details = field.closest('details');
              if (details) {
                details.hidden = !visible;
                details.style.display = visible ? '' : 'none';
              }
            }
          });
        }

        function findPointerTarget(pointer) {
          const segments = pointerSegments(pointer);
          if (segments.length < 3) return null;
          let row = null;
          let field = '';
          let collection = '';
          if (segments[0] === 'process_flow' && segments[1] === 'chapters') {
            collection = 'chapters';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          } else if (segments[0] === 'process_flow' && segments[1] === 'scenes') {
            collection = 'scenes';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          } else if (segments[0] === 'process_flow' && segments[1] === 'journal_entries') {
            collection = 'scenes';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          } else if (segments[0] === 'process_flow' && segments[1] === 'conflicts') {
            collection = 'conflict_entries';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          } else if (segments[0] === 'process_flow' && segments[1] === 'tasks' && segments[3] === 'approaches') {
            collection = 'approach_entries';
            const taskRow = rowsForCollection('task_entries')[Number(segments[2])] || null;
            const taskId = String(rowField(taskRow, 'task_id')?.value || '').trim();
            const approachRows = rowsForCollection(collection);
            const matching = taskId
              ? approachRows.filter((candidate) => String(rowField(candidate, 'task_id')?.value || '').trim() === taskId)
              : [];
            row = matching[Number(segments[4])] || approachRows[Number(segments[4])] || null;
            field = segments[5] || '';
          } else if (segments[0] === 'process_flow' && segments[1] === 'tasks') {
            collection = 'task_entries';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
            if (field === 'goal' && segments[4] === 'goal_id') field = 'goal_id';
          } else if (segments[0] === 'process_flow' && segments[1] === 'objectives') {
            collection = 'objective_entries';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          } else if (segments[0] === 'process_flow' && segments[1] === 'branch_choices') {
            collection = 'branch_choice_entries';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          } else if (segments[0] === 'objects' && segments[2] === 'generation_specs') {
            const map = { items: 'item_entries', actors: 'actor_entries', rooms: 'room_entries', dungeons: 'dungeon_entries' };
            collection = map[segments[1]] || '';
            if (collection) {
              row = rowsForCollection(collection)[Number(segments[3])] || null;
              field = segments.length >= 5 ? segments[4] : '';
            }
          } else if (segments[0] === 'objects' && segments[1] === 'institutions') {
            collection = 'institution_entries';
            row = rowsForCollection(collection)[Number(segments[2])] || null;
            field = segments.length >= 4 ? segments[3] : '';
          }
          if (!row) return null;
          const nonNumeric = segments.filter((segment) => !/^\d+$/.test(segment));
          const candidates = [field, nonNumeric[nonNumeric.length - 1], ...nonNumeric.slice().reverse()];
          let resolved = null;
          for (const candidate of candidates) {
            if (!candidate) continue;
            const found = rowField(row, candidate);
            if (found) {
              resolved = found;
              break;
            }
          }
          return { collection, row, field: resolved };
        }

        function locateReferenceTarget(pointer) {
          const target = findPointerTarget(pointer);
          if (!target) {
            setDraftStatus(`Reference ${pointer} has no inline field in this builder.`);
            return false;
          }
          const panel = target.row.closest('[data-step-panel]');
          if (panel?.dataset.stepPanel) {
            activateStep(panel.dataset.stepPanel);
          }
          const focusTarget = target.field || target.row;
          if (typeof focusTarget.scrollIntoView === 'function') {
            focusTarget.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          target.row.setAttribute('data-identity-located', '');
          window.setTimeout(() => target.row.removeAttribute('data-identity-located'), 2000);
          if (typeof focusTarget.focus === 'function') {
            focusTarget.focus();
          }
          setDraftStatus(`Located reference ${pointer}.`);
          return true;
        }

        function clearOrphanReference(pointer) {
          const target = findPointerTarget(pointer);
          if (!target || !isScalarPointer(pointer) || !target.field) {
            setDraftStatus(`Reference ${pointer} cannot be cleared inline.`);
            return false;
          }
          target.field.value = '';
          markDraftDirty();
          setDraftStatus(`Cleared reference ${pointer}; save the draft to remove the finding.`);
          return true;
        }

        async function applySavedDraft(draft) {
          if (!draft || typeof draft !== 'object') {
            throw new Error('draft_payload_missing');
          }
          draftRevision = Number(draft.revision || 0);
          viewedRevision = null;
          draftCanEdit = draft.can_edit === true;
          draftIsOwner = draft.is_owner === true;
          draftLifecycle = String(draft.status || '');
          draftTemplateId = String(draft.published_template_id || draft.source_template_id || '');
          draftDirty = false;
          statusRefreshFailed = false;
          applyDraftOwnershipState();
          updateDraftUrl();
          refreshStorylineImagePanel();
          hydrateFromPayload(draft.payload || {});
          renderCurrentState(draft.current_state, storylineStatusElements);
          renderDraftValidationSnapshot(draft.current_state);
          refreshPreview();
          await refreshDraftPicker();
          await refreshRevisionPicker();
          return draft;
        }

        async function postIdentityRequest(templateKey, body) {
          const template = String(draftsSettings[templateKey] || '').trim();
          if (!template) {
            throw new Error(`${templateKey} unavailable`);
          }
          if (!draftId) {
            throw new Error('draft_id_missing');
          }
          const url = resolveDraftUrl(template, draftId);
          if (!url) {
            throw new Error(`${templateKey} URL unavailable`);
          }
          if (!csrfToken) {
            csrfToken = await fetchCsrfToken();
          }
          const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(body),
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            const error = new Error(payload?.error?.message || payload?.error?.code || `identity_${response.status}`);
            error.status = response.status;
            error.code = String(payload?.error?.code || '');
            error.findings = Array.isArray(payload?.error?.findings) ? payload.error.findings : [];
            throw error;
          }
          return payload?.data || {};
        }

        function identityErrorDetail(error) {
          const findings = Array.isArray(error?.findings) ? error.findings : [];
          const details = findings
            .map((finding) => String(finding?.message || finding?.code || '').trim())
            .filter(Boolean);
          const message = String(error?.message || 'unknown error').trim();
          if (!details.length) return message;
          return details.includes(message) ? message : `${message} (${details.join('; ')})`;
        }

        async function renameDraftIdentity(kind, oldId, suggestion = '') {
          const reason = identityRepairBlockReason();
          if (reason) {
            setDraftStatus(`Cannot rename identifier: ${reason}`);
            return false;
          }
          const cleanKind = String(kind || '').trim();
          const cleanOld = String(oldId || '').trim();
          if (!cleanKind || !cleanOld) {
            setDraftStatus('Enter an identifier before renaming it.');
            return false;
          }
          const suggested = String(suggestion || '').trim() || cleanOld;
          const entered = window.prompt(`New ${cleanKind} ID`, suggested);
          if (entered === null) {
            setDraftStatus('Identifier rename cancelled.');
            return false;
          }
          const newId = String(entered).trim();
          if (!newId) {
            setDraftStatus('Identifier rename cancelled: enter a new identifier.');
            return false;
          }
          if (newId === cleanOld) {
            setDraftStatus('Identifier rename cancelled: the new identifier matches the current one.');
            return false;
          }
          try {
            setDraftStatus(`Renaming ${cleanKind} "${cleanOld}"…`);
            const data = await postIdentityRequest('renameIdentityUrlTemplate', {
              expected_revision: draftRevision,
              kind: cleanKind,
              old_id: cleanOld,
              new_id: newId,
            });
            await applySavedDraft(data.draft);
            const renamed = data.renamed && typeof data.renamed === 'object' ? data.renamed : {};
            const finalNew = String(renamed.new_id || newId);
            const referrers = Number(data.referrers || 0);
            const rewritten = Number(data.references_rewritten || 0);
            setDraftStatus(`Renamed ${cleanKind} "${cleanOld}" to "${finalNew}"; rewrote ${rewritten} references across ${referrers} referrers.`);
            return true;
          } catch (error) {
            const detail = identityErrorDetail(error);
            setDraftStatus(`Identifier rename failed: ${detail}.`);
            return false;
          }
        }

        async function removeDraftIdentity(kind, id) {
          const reason = identityRepairBlockReason();
          if (reason) {
            setDraftStatus(`Cannot remove identifier: ${reason}`);
            return false;
          }
          const cleanKind = String(kind || '').trim();
          const cleanId = String(id || '').trim();
          if (!cleanKind || !cleanId) {
            setDraftStatus('Enter an identifier before removing it.');
            return false;
          }
          if (!window.confirm(`Remove ${cleanKind} "${cleanId}" from this draft? Deleted identifiers are tombstoned and cannot be reused.`)) {
            setDraftStatus('Identifier removal cancelled.');
            return false;
          }
          try {
            setDraftStatus(`Removing ${cleanKind} "${cleanId}"…`);
            let mode = '';
            let data;
            try {
              data = await postIdentityRequest('removeIdentityUrlTemplate', {
                expected_revision: draftRevision,
                kind: cleanKind,
                id: cleanId,
                mode,
              });
            } catch (error) {
              if (error?.code !== 'storyline_draft_delete_requires_unlink_resolution') {
                throw error;
              }
              const choice = window.prompt('This identifier is still referenced. Type "delete" to unlink references and delete it, or "keep" to unlink references and keep it:', '');
              if (choice === null) {
                setDraftStatus('Identifier removal cancelled.');
                return false;
              }
              const keyword = String(choice).trim().toLowerCase();
              if (keyword === 'delete') {
                mode = 'unlink_and_delete';
              } else if (keyword === 'keep') {
                mode = 'unlink_and_keep';
              } else {
                setDraftStatus('Identifier removal cancelled: no unlink resolution chosen.');
                return false;
              }
              data = await postIdentityRequest('removeIdentityUrlTemplate', {
                expected_revision: draftRevision,
                kind: cleanKind,
                id: cleanId,
                mode,
              });
            }
            await applySavedDraft(data.draft);
            const removed = data.removed && typeof data.removed === 'object' ? data.removed : {};
            const tombstones = Array.isArray(data.tombstones) ? data.tombstones : [];
            const unlinked = Number(data.referrers_unlinked || 0);
            const findings = Array.isArray(data.findings) ? data.findings : [];
            const findingText = findings
              .map((finding) => String(finding?.message || finding?.code || '').trim())
              .filter(Boolean)
              .join('; ');
            const findingSuffix = findingText ? ` Immediate findings: ${findingText}` : '';
            setDraftStatus(`Removed ${cleanKind} "${cleanId}" (${String(removed.mode || mode || 'deleted')}); unlinked ${unlinked} references; ${tombstones.length} tombstones.${findingSuffix}`);
            return true;
          } catch (error) {
            const detail = identityErrorDetail(error);
            setDraftStatus(`Identifier removal failed: ${detail}.`);
            return false;
          }
        }

        function identityFieldTombstoneWarning(kind, value) {
          const clean = String(value || '').trim();
          if (!clean) return '';
          const match = identityTombstones().find((tombstone) => tombstone.kind === kind && tombstone.id === clean);
          return match ? `Identifier "${match.id}" (${match.kind}) was deleted from this draft and cannot be reused.` : '';
        }

        function renderWorldPlacementStatus(status) {
          const panel = wizard.querySelector('[data-storyline-world-status]');
          if (!panel) return;
          const world = status?.world || {};
          const districts = Array.isArray(world.districts) ? world.districts : [];
          panel.replaceChildren();
          const heading = document.createElement('strong');
          heading.textContent = `${Number(world.completion_percent || 0)}% world placement`;
          panel.appendChild(heading);
          const list = document.createElement('ul');
          if (!districts.length) {
            const item = document.createElement('li');
            item.textContent = 'No districts are attached to this storyline.';
            list.appendChild(item);
          }
          districts.forEach((district) => {
            const item = document.createElement('li');
            item.className = 'gm-storyline-wizard__world-row';
            const preview = document.createElement('span');
            preview.className = 'gm-storyline-wizard__world-preview';
            const label = document.createElement('a');
            label.className = 'gm-storyline-wizard__world-link';
            const districtId = String(district.dungeon_id || '');
            label.textContent = Object.hasOwn(objectLabels.dungeon || {}, districtId)
              ? objectLabels.dungeon[districtId]
              : humanizeOutlineLabel(districtId, 'District');
            const editorTemplate = String(objectEditorTemplates.dungeon || '');
            if (districtId && editorTemplate) {
              label.href = dungeonEditorHref(editorTemplate, districtId);
              label.target = '_blank';
              label.rel = 'noopener';
            }
            const score = document.createElement('strong');
            score.textContent = `${Number(district.completion_percent || 0)}%`;
            const details = document.createElement('small');
            details.textContent = district.placed ? 'Placed' : 'Not placed';
            item.append(preview, label, details, score);
            if (district.conflicts?.length) {
              const conflictNames = [...new Set(district.conflicts.map((conflict) => {
                const conflictId = String(conflict || '').trim();
                if (Object.hasOwn(objectLabels.dungeon || {}, conflictId)) {
                  return objectLabels.dungeon[conflictId];
                }
                return humanizeOutlineLabel(conflictId, 'another district');
              }))];
              item.appendChild(document.createTextNode(` · conflicts with ${conflictNames.join(', ')}`));
            }
            if (districtId && objectImageUrlTemplate) {
              const imageUrl = objectImageUrlTemplate
                .replace('{draft_id}', encodeURIComponent(draftId))
                .replace('{kind}', 'dungeon')
                .replace('{object_id}', encodeURIComponent(districtId));
              fetch(imageUrl, { credentials: 'same-origin' })
                .then((response) => response.ok ? response.json() : null)
                .then((body) => {
                  const url = String(body?.data?.preview_url || '');
                  if (!url || !item.isConnected) return;
                  const image = document.createElement('img');
                  image.src = url;
                  image.alt = `${label.textContent} district image`;
                  preview.replaceChildren(image);
                })
                .catch(() => {});
            }
            list.appendChild(item);
          });
          panel.appendChild(list);
        }

        function refreshCollectionHeadlines(container, collection) {
          Array.from(container?.children || []).forEach((row) => updateCollectionRowHeadline(collection, row));
        }

        function addCollectionRow(collection, seed = {}) {
          const template = wizard.querySelector(`[data-row-template="${collection}"]`);
          const target = wizard.querySelector(`[data-rows="${collection}"]`);
          if (!template || !target) {
            return null;
          }
          const prototype = template.content?.querySelector('.gm-storyline-wizard__row');
          const row = prototype instanceof Element ? prototype.cloneNode(true) : null;
          if (row) {
            rowSource.set(row, seed);
            fillInstitutionOptions(row, seed.institution_id || '');
            Object.entries(seed).forEach(([key, value]) => {
              const input = row.querySelector(`[data-col-field="${key}"]`);
              if (input) {
                setFieldValue(input, Array.isArray(value) ? value.join(', ') : value);
              }
            });
            row.querySelectorAll('[data-subrows]').forEach((container) => {
              const kind = container.getAttribute('data-subrows');
              (Array.isArray(seed[kind]) ? seed[kind] : []).forEach((entry) => addSubRow(row, kind, entry));
            });
            if (collection === 'objective_entries') {
              syncObjectiveTypeFields(row, { clear: false });
            }
            const remove = row.querySelector('[data-remove-row]');
            if (remove) {
              const moveUp = document.createElement('button');
              moveUp.type = 'button';
              moveUp.className = 'btn btn-secondary btn-sm';
              moveUp.setAttribute('data-row-up', '');
              moveUp.textContent = 'Move up';
              const moveDown = document.createElement('button');
              moveDown.type = 'button';
              moveDown.className = 'btn btn-secondary btn-sm';
              moveDown.setAttribute('data-row-down', '');
              moveDown.textContent = 'Move down';
              const duplicate = document.createElement('button');
              duplicate.type = 'button';
              duplicate.className = 'btn btn-secondary btn-sm';
              duplicate.setAttribute('data-row-duplicate', collection);
              duplicate.textContent = 'Duplicate';
              const identitySpec = identityRepairCollections[collection];
              if (identitySpec) {
                const rename = makeIdentityActionButton('Rename ID…', 'data-row-rename-identity', identitySpec.kind);
                rename.dataset.rowIdentityCollection = collection;
                const removeIdentity = makeIdentityActionButton('Remove ID…', 'data-row-remove-identity', identitySpec.kind);
                removeIdentity.dataset.rowIdentityCollection = collection;
                remove.before(moveUp, moveDown, duplicate, rename, removeIdentity);
                const identityField = rowField(row, identitySpec.field);
                if (identityField) {
                  identityField.addEventListener('input', () => {
                    const warning = identityFieldTombstoneWarning(identitySpec.kind, identityField.value);
                    if (warning) {
                      setDraftStatus(`Tombstone warning: ${warning}`);
                    }
                  });
                }
              } else {
                remove.before(moveUp, moveDown, duplicate);
              }
            }
          }
          if (row) {
            target.appendChild(row);
            updateCollectionRowHeadline(collection, row);
          }
          return row || null;
        }

        function duplicateCollectionRow(collection, row) {
          const values = {};
          collections[collection]?.forEach((key) => {
            values[key] = fieldValue(row.querySelector(`[data-col-field="${key}"]`));
          });
          const identityField = collectionIdentityFields[collection];
          if (identityField && values[identityField]) {
            const base = `${values[identityField]}-copy`;
            const existing = new Set(
              Array.from(wizard.querySelectorAll(`[data-rows="${collection}"] [data-col-field="${identityField}"]`))
                .map((field) => field.value)
            );
            let candidate = base;
            let suffix = 2;
            while (existing.has(candidate)) {
              candidate = `${base}-${suffix}`;
              suffix += 1;
            }
            values[identityField] = candidate;
          }
          addCollectionRow(collection, values);
        }

        function refreshRowOrder(container) {
          Array.from(container.children).forEach((row, index) => {
            const order = row.querySelector('[data-col-field="order"]');
            if (order) {
              order.value = String(index + 1);
            }
          });
          const collection = container.getAttribute('data-rows');
          refreshCollectionHeadlines(container, collection);
        }

        function clearCollection(collection) {
          const target = wizard.querySelector(`[data-rows="${collection}"]`);
          if (target) {
            target.innerHTML = '';
          }
        }

        function buildBlueprint() {
          const get = (key) => (wizard.querySelector(`[data-field="${key}"]`)?.value || '').trim();
          const storylineId = get('storyline_id') || sanitizeIdentifier(get('storyline_title')) || 'storyline';
          const defaultChapterId = `${storylineId}-chapter`;
          const relationshipChanges = listFromCollection('relationship_entries', collections.relationship_entries);
          const actorEffects = listFromCollection('branch_actor_effect_entries', collections.branch_actor_effect_entries);
          const environmentEffects = listFromCollection('branch_environment_effect_entries', collections.branch_environment_effect_entries);
          const storylineEffects = listFromCollection('branch_storyline_effect_entries', collections.branch_storyline_effect_entries);
          const chapterDraftRows = listFromCollection('chapters', collections.chapters);
          const sceneDraftRows = listFromCollection('scenes', collections.scenes);
          const chapterIdFor = createIdentifierAllocator(chapterDraftRows.map((chapter) => chapter.chapter_id));
          const sceneIdFor = createIdentifierAllocator(sceneDraftRows.map((scene) => scene.scene_id));
          const scenesBase = sceneDraftRows.map((scene, index) => {
            const scene_id = scene.scene_id || sceneIdFor(scene.title || scene.summary || `scene-${index + 1}`, `${storylineId}-scene`);
            persistCollectionField('scenes', collections.scenes, index, 'scene_id', scene_id);
            return {
              ...scene,
              scene_id,
              chapter_id: scene.chapter_id || defaultChapterId,
            };
          });
          const primarySceneId = scenesBase[0]?.scene_id || '';
          const resolvedRelationshipChanges = relationshipChanges.map((change) => ({
            ...change,
            scene_id: change.scene_id || primarySceneId,
          }));
          const qualifiedTriggers = ['storyline_entry', 'previous_scene_complete'];
          const scenes = scenesBase.map((scene, index) => {
            const declaredTrigger = qualifiedTriggers.includes(scene.trigger) ? scene.trigger : '';
            const condition = String(scene.trigger_condition || '').trim();
            return {
              chapter_id: scene.chapter_id,
              scene_id: scene.scene_id,
              order: Number(scene.order) || index + 1,
              title: scene.title || '',
              summary: scene.summary || '',
              entry_text: scene.entry_text || '',
              trigger: {
                type: declaredTrigger || (index === 0 ? 'storyline_entry' : 'previous_scene_complete'),
                ...(condition ? { condition } : {}),
              },
              room_ids: parseCommaList(scene.room_ids),
              character_ids: parseCommaList(scene.character_ids),
              central_conflict: scene.central_conflict || '',
              dramatic_function: scene.dramatic_function || '',
              themes: parseCommaList(scene.themes),
              foreshadows_scene_id: scene.foreshadows_scene_id || '',
              relationship_changes: resolvedRelationshipChanges
                .filter((change) => change.scene_id === scene.scene_id)
                .map(({ scene_id, ...change }) => change),
            };
          });
          const authoredChapters = chapterDraftRows.map((chapter, index) => {
            const chapter_id = chapter.chapter_id || chapterIdFor(chapter.title || `chapter-${index + 1}`, `${storylineId}-chapter`);
            persistCollectionField('chapters', collections.chapters, index, 'chapter_id', chapter_id);
            const order = Number(chapter.order) || index + 1;
            return {
              chapter_id,
              order,
              title: chapter.title || `Chapter ${order}`,
              summary: chapter.summary || '',
              themes: parseCommaList(chapter.themes),
            };
          });
          const chapterIds = new Set(authoredChapters.map((chapter) => chapter.chapter_id));
          const chapters = authoredChapters.slice();
          scenes.forEach((scene) => {
            if (chapterIds.has(scene.chapter_id)) {
              return;
            }
            chapterIds.add(scene.chapter_id);
            const order = chapters.length + 1;
            chapters.push({
              chapter_id: scene.chapter_id,
              order,
              title: `Chapter ${order}`,
              summary: '',
              themes: [],
            });
          });
          const taskEntries = entriesFromCollection('task_entries', collections.task_entries);
          const taskDraftRows = taskEntries.map(({ row, item }) => withEdits(rowSource.get(row) || {}, item));
          const taskIdFor = createIdentifierAllocator(taskDraftRows.map((task) => task.task_id));
          const tasks = taskDraftRows.map((task, index) => {
            const {
              goal_id: goalId,
              goal_text: goalText,
              gm_notes: gmNotes,
              unlocks_to: leadsTo,
              prerequisite_mode: rejoin,
              quest_type: questType,
              level_min: levelMin,
              level_max: levelMax,
              estimated_duration_minutes: durationMinutes,
              tags,
              reward_xp: rewardXp,
              reward_gold: rewardGold,
              assignment_mode: assignmentMode,
              ...rest
            } = task;
            const taskId = task.task_id || taskIdFor(task.status || task.scene_id || `task-${index + 1}`, `${storylineId}-task`);
            persistCollectionField('task_entries', collections.task_entries, index, 'task_id', taskId);
            if (goalText) {
              persistCollectionField('task_entries', collections.task_entries, index, 'goal_id', goalId || `goal-${taskId}`);
            }
            const questMetadata = {};
            if (String(questType || '').trim() !== '') questMetadata.quest_type = String(questType).trim();
            if (/^\d+$/.test(String(levelMin || '').trim()) && Number(levelMin) >= 1 && Number(levelMin) <= 20) questMetadata.level_min = Number(levelMin);
            if (/^\d+$/.test(String(levelMax || '').trim()) && Number(levelMax) >= 1 && Number(levelMax) <= 20) questMetadata.level_max = Number(levelMax);
            if (/^[1-9]\d*$/.test(String(durationMinutes || '').trim())) questMetadata.estimated_duration_minutes = Number(durationMinutes);
            const tagList = parseCommaList(tags);
            if (tagList.length > 0) questMetadata.tags = tagList;
            const reward = {};
            if (/^\d+$/.test(String(rewardXp || '').trim())) reward.xp = Number(rewardXp);
            if (/^\d+$/.test(String(rewardGold || '').trim())) reward.gold = Number(rewardGold);
            if (Object.keys(reward).length > 0) questMetadata.rewards = reward;
            return {
              ...rest,
              ...(Object.keys(questMetadata).length > 0 ? { quest_metadata: questMetadata } : {}),
              ...(assignmentMode ? { assignment: { mode: assignmentMode } } : {}),
              // Written only when the author set them; otherwise the list order and "any" apply.
              ...(String(leadsTo || '').trim() ? { unlocks_to: String(leadsTo).split(',').map((id) => id.trim()).filter(Boolean) } : {}),
              ...(rejoin === 'all' ? { prerequisite_mode: 'all' } : {}),
              task_id: taskId,
              chapter_id: task.chapter_id || defaultChapterId,
              scene_id: task.scene_id || primarySceneId,
              // A quest has a goal only when the author wrote one.
              ...(goalText ? {
                goal: {
                  goal_id: goalId || `goal-${taskId}`,
                  text: goalText,
                  completion: 'any_approach',
                },
                gm_notes: gmNotes,
              } : {}),
              approaches: [],
            };
          });
          const taskAliasById = new Map();
          taskDraftRows.forEach((rawTask, index) => {
            const derivedId = tasks[index]?.task_id;
            if (!derivedId) {
              return;
            }
            if (rawTask.task_id) {
              taskAliasById.set(rawTask.task_id, derivedId);
            }
            taskAliasById.set(derivedId, derivedId);
          });
          tasks.forEach((task) => {
            if (Array.isArray(task.unlocks_to)) {
              Object.assign(task, { unlocks_to: task.unlocks_to.map((id) => taskAliasById.get(id) || id) });
            }
          });
          const choiceEntries = entriesFromCollection('branch_choice_entries', collections.branch_choice_entries);
          const choiceDraftRows = choiceEntries.map(({ item }) => item);
          const decisionIdFor = createIdentifierAllocator(choiceDraftRows.map((choice) => choice.decision_id));
          const choiceIdFor = createIdentifierAllocator(choiceDraftRows.map((choice) => choice.choice_id));
          const branchChoices = [];
          const choiceIdAliases = new Map();
          const resolvedChoices = choiceEntries
            .filter(({ item: choice }) => [
              'decision_id',
              'source_task_id',
              'choice_id',
              'label',
              'trigger_condition',
              'trigger_source_id',
              'effect_summary',
              'target_task_id',
              'target_scene_id',
            ].some((key) => choice[key] !== ''))
            .map(({ item: choice, row: choiceRow }, index) => ({
              choice,
              choiceRow,
              index,
              resolvedChoiceId: choice.choice_id
                || choiceIdFor(choice.label || choice.trigger_condition || `choice-${index + 1}`, `${storylineId}-choice`),
            }));
          resolvedChoices.forEach(({ choice, resolvedChoiceId }) => {
            if (choice.choice_id) {
              choiceIdAliases.set(choice.choice_id, resolvedChoiceId);
            }
            choiceIdAliases.set(resolvedChoiceId, resolvedChoiceId);
          });
          resolvedChoices
            .forEach(({ choice, choiceRow, index, resolvedChoiceId }) => {
              const matchesChoice = (effect) => {
                if (effect.choice_id === '') {
                  return resolvedChoices.length === 1;
                }
                const normalized = choiceIdAliases.get(effect.choice_id) || effect.choice_id;
                return normalized === resolvedChoiceId;
              };
              const resolvedDecisionId = choice.decision_id || decisionIdFor(choice.source_task_id || choice.label || `decision-${index + 1}`, `${storylineId}-decision`);
              persistRowField(choiceRow, 'decision_id', resolvedDecisionId);
              persistRowField(choiceRow, 'choice_id', resolvedChoiceId);
              branchChoices.push({
                decision_id: resolvedDecisionId,
                source_task_id: taskAliasById.get(choice.source_task_id) || choice.source_task_id,
                choice_id: resolvedChoiceId,
                label: choice.label,
                ...(choice.approach_id ? { approach_id: choice.approach_id } : {}),
                trigger: {
                  type: choice.trigger_type,
                  condition: choice.trigger_condition,
                  interaction: choice.trigger_interaction,
                  source_id: choice.trigger_source_id,
                  // A measurable story state, kept as written.
                  ...(String(choice.trigger_when || '').trim() ? { when: JSON.parse(choice.trigger_when) } : {}),
                },
                effects: {
                  summary: choice.effect_summary,
                  actors: actorEffects
                    .filter(matchesChoice)
                    .map(({ choice_id, state_changes, ...effect }) => ({
                      ...effect,
                      state_changes: parseStateChanges(state_changes),
                    })),
                  environment: environmentEffects
                    .filter(matchesChoice)
                    .map(({ choice_id, state_changes, ...effect }) => ({
                      ...effect,
                      state_changes: parseStateChanges(state_changes),
                    })),
                  storyline: storylineEffects
                    .filter(matchesChoice)
                    .map(({ choice_id, state_changes, follow_up_required, ...effect }) => ({
                      ...effect,
                      follow_up_required: follow_up_required === 'true',
                      state_changes: parseStateChanges(state_changes),
                    })),
                },
                target_task_id: taskAliasById.get(choice.target_task_id) || choice.target_task_id,
                target_scene_id: choice.terminal === 'true'
                  ? choice.target_scene_id
                  : choice.target_scene_id || primarySceneId,
                terminal: choice.terminal === 'true',
              });
            });
          const conflictDraftRows = listFromCollection('conflict_entries', collections.conflict_entries);
          const conflictIdFor = createIdentifierAllocator(conflictDraftRows.map((conflict) => conflict.conflict_id));
          const objectiveDraftRows = listFromCollection('objective_entries', collections.objective_entries);
          const objectiveIdFor = createIdentifierAllocator([
            ...objectiveDraftRows.map((objective) => objective.objective_id),
            ...objectiveDraftRows.flatMap((objective) => collectObjectiveChildIds(objective.children)),
          ]);
          const normalizeChildObjective = (raw, index) => {
            if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
              return null;
            }
            const child = {};
            ['type', 'next_step', 'search_narration', 'target', 'target_label', 'item', 'location', 'location_id', 'wayfinding_hint', 'destination', 'requires_check', 'kind', 'metric', 'description'].forEach((key) => {
              if (raw[key] !== undefined && raw[key] !== null) {
                child[key] = String(raw[key]).trim();
              }
            });
            child.objective_id = String(raw.objective_id || '').trim()
              || objectiveIdFor(child.description || child.metric || `child-${index + 1}`, `${storylineId}-objective`);
            const targetAliases = Array.isArray(raw.target_aliases)
              ? raw.target_aliases.map((alias) => String(alias).trim()).filter((alias) => alias !== '')
              : parseCommaList(raw.target_aliases);
            if (targetAliases.length > 0) {
              child.target_aliases = targetAliases;
            }
            if (raw.required !== undefined && raw.required !== null) {
              child.required = typeof raw.required === 'boolean' ? raw.required : String(raw.required).trim();
            }
            const nestedChildren = parseObjectiveChildren(raw.children);
            if (Array.isArray(nestedChildren) && nestedChildren.length > 0) {
              const normalizedNested = nestedChildren
                .map((nested, nestedIndex) => normalizeChildObjective(nested, nestedIndex))
                .filter(Boolean);
              if (normalizedNested.length > 0) {
                child.children = normalizedNested;
              }
            }
            return child;
          };
          const resolvedObjectives = objectiveDraftRows.map((objective, index) => {
            const { approach_id: stagedApproachId, children: rawChildren, ...fields } = objective;
            const parsedChildren = parseObjectiveChildren(rawChildren);
            const resolvedChildren = Array.isArray(parsedChildren)
              ? parsedChildren.map((child, childIndex) => normalizeChildObjective(child, childIndex)).filter(Boolean)
              : [];
            const resolved = {
              ...fields,
              objective_id: objective.objective_id || objectiveIdFor(objective.description || objective.metric || `objective-${index + 1}`, `${storylineId}-objective`),
              target_aliases: parseCommaList(objective.target_aliases),
              staged_approach_id: stagedApproachId,
            };
            persistCollectionField('objective_entries', collections.objective_entries, index, 'objective_id', resolved.objective_id);
            if (resolvedChildren.length > 0) {
              resolved.children = resolvedChildren;
            }
            return resolved;
          });
          const actorEntries = entriesFromCollection('actor_entries', collections.actor_entries);
          const actorDraftRows = actorEntries.map(({ row, item }) => withEdits(rowSource.get(row) || {}, item));
          const actorIdFor = createIdentifierAllocator(actorDraftRows.map((actor) => actor.actor_id));
          const contactIdFor = createIdentifierAllocator(actorDraftRows.map((actor) => actor.contact_id));
          const actors = actorDraftRows.map((actor, index) => {
            const actor_id = actor.actor_id || actorIdFor(actor.display_name || actor.role || `actor-${index + 1}`, `${storylineId}-actor`);
            const contact_id = actor.contact_id || contactIdFor(`contact-${actor_id}`, `${storylineId}-contact`);
            persistRowField(actorEntries[index].row, 'actor_id', actor_id);
            persistRowField(actorEntries[index].row, 'contact_id', contact_id);
            return {
              ...actor,
              actor_id,
              contact_id,
              chapter_id: actor.chapter_id || defaultChapterId,
              scene_id: actor.scene_id || primarySceneId,
            };
          });
          const dungeonDraftRows = dedupeCollectionRows(
            'dungeon_entries',
            listFromCollection('dungeon_entries', collections.dungeon_entries),
          );
          const dungeonIdFor = createIdentifierAllocator(dungeonDraftRows.map((dungeon) => dungeon.dungeon_id));
          const dungeons = dungeonDraftRows.map((dungeon, index) => {
            const dungeon_id = dungeon.dungeon_id || dungeonIdFor(dungeon.purpose || `dungeon-${index + 1}`, `${storylineId}-dungeon`);
            persistCollectionField('dungeon_entries', collections.dungeon_entries, index, 'dungeon_id', dungeon_id);
            return {
              ...dungeon,
              dungeon_id,
              chapter_id: dungeon.chapter_id || defaultChapterId,
            };
          });
          const primaryDungeonId = dungeons[0]?.dungeon_id || '';
          const roomDraftRows = dedupeCollectionRows(
            'room_entries',
            listFromCollection('room_entries', collections.room_entries),
          );
          const roomIdFor = createIdentifierAllocator(roomDraftRows.map((room) => room.room_id));
          const roomById = new Map();
          roomDraftRows.forEach((room, index) => {
            const room_id = room.room_id || roomIdFor(room.narrative || room.scene_id || `room-${index + 1}`, `${storylineId}-room`);
            persistCollectionField('room_entries', collections.room_entries, index, 'room_id', room_id);
            if (!roomById.has(room_id)) {
              roomById.set(room_id, {
                ...room,
                room_id,
                chapter_id: room.chapter_id || defaultChapterId,
                scene_id: room.scene_id || primarySceneId,
                dungeon_id: room.dungeon_id || primaryDungeonId,
              });
              return;
            }
            const existing = roomById.get(room_id);
            roomById.set(room_id, {
              ...existing,
              dungeon_id: existing.dungeon_id || room.dungeon_id || primaryDungeonId,
              chapter_id: existing.chapter_id || room.chapter_id || defaultChapterId,
              scene_id: existing.scene_id || room.scene_id || primarySceneId,
              narrative: existing.narrative || room.narrative || '',
            });
          });
          const rooms = Array.from(roomById.values());
          const itemEntries = entriesFromCollection('item_entries', collections.item_entries);
          const itemDraftRows = itemEntries.map(({ row, item }) => {
            const source = rowSource.get(row) || {};
            const merged = withEdits(source, item);
            const quantity = String(merged.quantity ?? '').trim();
            if (quantity === '') {
              delete merged.quantity;
            } else if (/^[1-9]\d*$/.test(quantity)) {
              merged.quantity = Number(quantity);
            }
            const storyline_location_h3 = String(merged.storyline_location_h3 ?? '').trim();
            if (storyline_location_h3 === '') {
              delete merged.storyline_location_h3;
            } else {
              merged.storyline_location_h3 = storyline_location_h3;
            }
            const inventory_actor_id = String(merged.inventory_actor_id ?? '').trim();
            if (inventory_actor_id === '') {
              delete merged.inventory_actor_id;
            } else {
              merged.inventory_actor_id = inventory_actor_id;
            }
            const storage_object_id = String(merged.storage_object_id ?? '').trim();
            if (storage_object_id === '') {
              delete merged.storage_object_id;
            } else {
              merged.storage_object_id = storage_object_id;
            }
            return merged;
          });
          const itemIdFor = createIdentifierAllocator(itemDraftRows.map((item) => item.item_id));
          const items = itemDraftRows.map((item, index) => {
            const item_id = item.item_id || itemIdFor(item.purpose || item.reward || `item-${index + 1}`, `${storylineId}-item`);
            persistRowField(itemEntries[index]?.row, 'item_id', item_id);
            return {
            ...item,
            item_id,
            chapter_id: item.chapter_id || defaultChapterId,
            scene_id: item.scene_id || primarySceneId,
            actor_id: item.actor_id || actors[0]?.actor_id || '',
            };
          });
          const taskById = new Map(tasks.map((task) => [task.task_id, task]));
          taskDraftRows.forEach((rawTask, index) => {
            const task = tasks[index];
            if (task && rawTask.task_id && !taskById.has(rawTask.task_id)) {
              taskById.set(rawTask.task_id, task);
            }
          });
          const approachEntries = entriesFromCollection('approach_entries', collections.approach_entries);
          const approachDraftRows = approachEntries.map(({ item }) => item);
          const approachIdFor = createIdentifierAllocator(approachDraftRows.map((approach) => approach.approach_id));
          const resolvedApproaches = [];
          approachEntries
            .filter(({ item: approach }) => [
              'approach_id',
              'task_id',
              'label',
              'visibility',
              'outcome_label',
              'reveal_when',
              'objective_ids',
              'reward_xp',
              'reward_gold',
              'target_task_id',
              'target_scene_id',
              'decision_choice_id',
            ].some((key) => approach[key] !== ''))
            .forEach(({ item: approach, row }) => {
              const task = taskById.get(approach.task_id);
              if (!task) {
                return;
              }
              const approach_id = approach.approach_id
                || approachIdFor(approach.label || `${task.task_id}-way`, `${task.task_id}-way`);
              persistRowField(row, 'approach_id', approach_id);
              const objectiveIds = parseCommaList(approach.objective_ids);
              const savedRewards = rowSource.get(row)?.rewards;
              let rewards;
              if (approach.reward_xp !== '' || approach.reward_gold !== '' || savedRewards) {
                rewards = { ...(savedRewards || {}) };
                if (approach.reward_xp !== '') {
                  rewards.xp = Number(approach.reward_xp);
                } else {
                  delete rewards.xp;
                }
                if (approach.reward_gold !== '') {
                  rewards.gold = Number(approach.reward_gold);
                } else {
                  delete rewards.gold;
                }
                if (!Object.hasOwn(rewards, 'items')) {
                  rewards.items = [];
                }
              }
              const revealText = String(approach.reveal_when || '').trim();
              const revealWhen = revealText ? parseApproachReveal(revealText) : null;
              approach.target_task_id = taskAliasById.get(approach.target_task_id) || approach.target_task_id;
              const emitted = {
                approach_id,
                label: approach.label,
                visibility: approach.visibility,
                outcome_label: approach.outcome_label,
                objective_ids: objectiveIds,
                ...(revealWhen ? { reveal_when: revealWhen } : {}),
                ...(rewards ? { rewards } : {}),
                target_task_id: approach.target_task_id,
                target_scene_id: approach.target_scene_id,
                terminal: approach.terminal === 'true',
                decision_choice_id: approach.decision_choice_id || null,
              };
              if (emitted.decision_choice_id && choiceIdAliases.has(emitted.decision_choice_id)) {
                emitted.decision_choice_id = choiceIdAliases.get(emitted.decision_choice_id);
              }
              resolvedApproaches.push({
                approach: emitted,
                objectiveIds,
                stagedId: approach.approach_id || approach_id,
                task,
              });
            });
          resolvedApproaches.forEach((entry) => {
            if (!entry.stagedId) {
              return;
            }
            resolvedObjectives.forEach((objective) => {
              if ((objective.staged_approach_id === entry.stagedId
                || objective.staged_approach_id === entry.approach.approach_id)
                && !entry.objectiveIds.includes(objective.objective_id)) {
                entry.objectiveIds.push(objective.objective_id);
              }
            });
          });
          const objectiveAliasById = new Map();
          objectiveDraftRows.forEach((rawObjective, index) => {
            const derivedId = resolvedObjectives[index]?.objective_id;
            if (!derivedId) {
              return;
            }
            if (rawObjective.objective_id) {
              objectiveAliasById.set(rawObjective.objective_id, derivedId);
            }
            objectiveAliasById.set(derivedId, derivedId);
          });
          resolvedApproaches.forEach((entry) => {
            entry.objectiveIds = entry.objectiveIds.map((id) => objectiveAliasById.get(id) || id);
            entry.approach.objective_ids = entry.objectiveIds;
          });
          const objectiveOwner = new Map();
          resolvedApproaches.forEach((entry) => {
            entry.objectiveIds.forEach((objectiveId) => {
              if (!objectiveOwner.has(objectiveId)) {
                objectiveOwner.set(objectiveId, entry.task.task_id);
              }
            });
          });
          const cleanObjectiveRow = (input) => {
            const row = { ...input };
            if (row.type === '') {
              delete row.type;
            }
            if (Array.isArray(row.children)) {
              const children = row.children.map(cleanObjectiveRow);
              if (children.length > 0) {
                row.children = children;
              } else {
                delete row.children;
              }
            } else {
              delete row.children;
            }
            return row;
          };
          const objectives = resolvedObjectives.map((objective) => {
            const { staged_approach_id: stagedApproachId, ...fields } = objective;
            const row = {
              ...fields,
              task_id: objectiveOwner.get(objective.objective_id) || fields.task_id || '',
            };
            return cleanObjectiveRow(row);
          });
          resolvedApproaches.forEach((entry) => {
            entry.task.approaches.push(entry.approach);
          });
          const approachById = new Map(
            resolvedApproaches.map((entry) => [entry.approach.approach_id, entry.approach]),
          );
          resolvedApproaches.forEach((entry) => {
            if (entry.stagedId && !approachById.has(entry.stagedId)) {
              approachById.set(entry.stagedId, entry.approach);
            }
          });
          const choiceById = new Map();
          branchChoices.forEach((choice) => {
            if (choice.choice_id) {
              choiceById.set(choice.choice_id, choice);
            }
          });
          choiceIdAliases.forEach((resolvedId, rawId) => {
            if (choiceById.has(resolvedId)) {
              choiceById.set(rawId, choiceById.get(resolvedId));
            }
          });
          approachById.forEach((approach) => {
            const linkedChoice = approach.decision_choice_id
              ? choiceById.get(approach.decision_choice_id)
              : null;
            if (linkedChoice && !linkedChoice.approach_id) {
              linkedChoice.approach_id = approach.approach_id;
            }
          });
          branchChoices.forEach((choice) => {
            const linkedApproach = choice.approach_id
              ? approachById.get(choice.approach_id)
              : null;
            if (linkedApproach && !linkedApproach.decision_choice_id) {
              linkedApproach.decision_choice_id = choice.choice_id;
            }
          });
          const aliasMapFor = (rawRows, resolvedRows, field) => {
            const aliases = new Map();
            rawRows.forEach((raw, index) => {
              const derivedId = resolvedRows[index]?.[field];
              if (!derivedId) {
                return;
              }
              if (raw[field]) {
                aliases.set(raw[field], derivedId);
              }
              aliases.set(derivedId, derivedId);
            });
            return aliases;
          };
          const chapterAliasById = aliasMapFor(chapterDraftRows, authoredChapters, 'chapter_id');
          chapters.forEach((chapter) => chapterAliasById.set(chapter.chapter_id, chapter.chapter_id));
          const sceneAliasById = aliasMapFor(sceneDraftRows, scenesBase, 'scene_id');
          const actorAliasById = aliasMapFor(actorDraftRows, actors, 'actor_id');
          const dungeonAliasById = aliasMapFor(dungeonDraftRows, dungeons, 'dungeon_id');
          const roomAliasById = aliasMapFor(roomDraftRows, rooms, 'room_id');
          const itemAliasById = aliasMapFor(itemDraftRows, items, 'item_id');
          const remapId = (aliases, value) => aliases.get(value) || value;
          resolvedRelationshipChanges.forEach((change) => {
            change.scene_id = remapId(sceneAliasById, change.scene_id);
          });
          scenes.forEach((scene) => {
            scene.chapter_id = remapId(chapterAliasById, scene.chapter_id);
            scene.room_ids = scene.room_ids.map((id) => remapId(roomAliasById, id));
            scene.character_ids = scene.character_ids.map((id) => remapId(actorAliasById, id));
            scene.foreshadows_scene_id = remapId(sceneAliasById, scene.foreshadows_scene_id);
            scene.relationship_changes = resolvedRelationshipChanges
              .filter((change) => change.scene_id === scene.scene_id)
              .map(({ scene_id, ...change }) => change);
          });
          tasks.forEach((task) => {
            task.chapter_id = remapId(chapterAliasById, task.chapter_id);
            task.scene_id = remapId(sceneAliasById, task.scene_id);
          });
          const remapObjectiveFields = (objective) => {
            ['task_id'].forEach((key) => {
              if (objective[key]) {
                objective[key] = remapId(taskAliasById, objective[key]);
              }
            });
            ['item'].forEach((key) => {
              if (objective[key]) {
                objective[key] = remapId(itemAliasById, objective[key]);
              }
            });
            ['location_id', 'location'].forEach((key) => {
              if (objective[key]) {
                objective[key] = remapId(roomAliasById, remapId(dungeonAliasById, objective[key]));
              }
            });
            if (Array.isArray(objective.children)) {
              objective.children.forEach(remapObjectiveFields);
            }
          };
          objectives.forEach(remapObjectiveFields);
          const remapAny = (value) => remapId(
            actorAliasById,
            remapId(roomAliasById, remapId(dungeonAliasById, remapId(itemAliasById, remapId(sceneAliasById, remapId(chapterAliasById, remapId(taskAliasById, remapId(objectiveAliasById, value))))))),
          );
          branchChoices.forEach((choice) => {
            choice.source_task_id = remapId(taskAliasById, choice.source_task_id);
            choice.target_task_id = remapId(taskAliasById, choice.target_task_id);
            choice.target_scene_id = remapId(sceneAliasById, choice.target_scene_id);
            choice.trigger.source_id = remapAny(choice.trigger.source_id);
            choice.effects.actors.forEach((effect) => {
              effect.actor_id = remapId(actorAliasById, effect.actor_id);
              effect.choice_id = remapId(choiceIdAliases, effect.choice_id);
            });
            choice.effects.environment.forEach((effect) => {
              effect.target_id = remapAny(effect.target_id);
              effect.choice_id = remapId(choiceIdAliases, effect.choice_id);
            });
            choice.effects.storyline.forEach((effect) => {
              effect.target_id = remapAny(effect.target_id);
              effect.source_actor_id = remapId(actorAliasById, effect.source_actor_id);
              effect.choice_id = remapId(choiceIdAliases, effect.choice_id);
            });
          });
          resolvedApproaches.forEach((entry) => {
            entry.approach.target_task_id = remapId(taskAliasById, entry.approach.target_task_id);
            entry.approach.target_scene_id = remapId(sceneAliasById, entry.approach.target_scene_id);
            entry.approach.objective_ids = entry.approach.objective_ids.map((id) => remapId(objectiveAliasById, id));
          });
          actors.forEach((actor) => {
            actor.chapter_id = remapId(chapterAliasById, actor.chapter_id);
            actor.scene_id = remapId(sceneAliasById, actor.scene_id);
            actor.location_id = remapAny(actor.location_id);
          });
          dungeons.forEach((dungeon) => {
            dungeon.chapter_id = remapId(chapterAliasById, dungeon.chapter_id);
            dungeon.entrance_room = remapId(roomAliasById, dungeon.entrance_room);
          });
          rooms.forEach((room) => {
            room.dungeon_id = remapId(dungeonAliasById, room.dungeon_id);
            room.chapter_id = remapId(chapterAliasById, room.chapter_id);
            room.scene_id = remapId(sceneAliasById, room.scene_id);
          });
          items.forEach((item) => {
            item.chapter_id = remapId(chapterAliasById, item.chapter_id);
            item.scene_id = remapId(sceneAliasById, item.scene_id);
            item.quest_id = remapId(taskAliasById, item.quest_id);
            item.actor_id = remapId(actorAliasById, item.actor_id);
            if (item.inventory_actor_id) {
              item.inventory_actor_id = remapId(actorAliasById, item.inventory_actor_id);
            }
            if (Array.isArray(item.prerequisite_ids)) {
              item.prerequisite_ids = item.prerequisite_ids.map((id) => remapId(itemAliasById, id));
            }
          });
          actorRelationships.forEach((relationship) => {
            relationship.scene_id = remapId(sceneAliasById, relationship.scene_id);
            relationship.source_actor_id = remapId(actorAliasById, relationship.source_actor_id);
            relationship.target_actor_id = remapId(actorAliasById, relationship.target_actor_id);
          });
          const conflictList = (value) => (Array.isArray(value) ? value : parseCommaList(value));
          const remapConflict = (conflict) => ({
            ...conflict,
            actor_ids: conflictList(conflict.actor_ids).map((id) => remapId(actorAliasById, id)),
            introduced_scene_id: remapId(sceneAliasById, conflict.introduced_scene_id),
            escalation_scene_ids: conflictList(conflict.escalation_scene_ids).map((id) => remapId(sceneAliasById, id)),
            resolved_scene_id: remapId(sceneAliasById, conflict.resolved_scene_id),
            resolved_scene_ids: conflictList(conflict.resolved_scene_ids).map((id) => remapId(sceneAliasById, id)),
            open_thread_scene_ids: conflictList(conflict.open_thread_scene_ids).map((id) => remapId(sceneAliasById, id)),
          });
          return {
            schema_version: 'journal-model-v1',
            storyline_id: storylineId,
            title: get('storyline_title'),
            description: get('storyline_description'),
            premise: get('storyline_premise'),
            level_range: get('storyline_level_range'),
            tags: parseCommaList(get('storyline_tags')),
            player_hook: get('storyline_player_hook'),
            entry_actor_id: get('storyline_entry_actor'),
            entry_broker_id: get('storyline_entry_broker'),
            entry_introduction_path: get('storyline_entry_introduction_path') || 'direct',
            entry_location_id: get('storyline_entry_location'),
            ending: get('storyline_ending'),
            ...(Object.keys(draftMetadata).length ? { metadata: draftMetadata } : {}),
            process_flow: {
              chapters,
              scenes,
              tasks,
              ...(draftQuestDefaults && Object.keys(draftQuestDefaults).length ? { quest_defaults: draftQuestDefaults } : {}),
              branch_choices: branchChoices,
              objectives,
              conflicts: conflictDraftRows.map((conflict, index) => ({
                ...conflict,
                conflict_id: (() => {
                  const conflictId = conflict.conflict_id || conflictIdFor(conflict.title || `conflict-${index + 1}`, `${storylineId}-conflict`);
                  persistCollectionField('conflict_entries', collections.conflict_entries, index, 'conflict_id', conflictId);
                  return conflictId;
                })(),
                actor_ids: parseCommaList(conflict.actor_ids),
                escalation_scene_ids: parseCommaList(conflict.escalation_scene_ids),
                resolved_scene_ids: parseCommaList(conflict.resolved_scene_ids),
                open_thread_scene_ids: parseCommaList(conflict.open_thread_scene_ids),
              })).map(remapConflict),
              narrative_architecture: {
                deferred_checks: Array.from(wizard.querySelectorAll('[data-defer-check]:checked'))
                  .map((field) => field.getAttribute('data-defer-check')),
                beats: {
                  inciting_incident: {
                    disruption: get('narrative_inciting_disruption'),
                    stakes: get('narrative_inciting_stakes'),
                  },
                  threshold_of_no_return: {
                    crossing: get('narrative_threshold_crossing'),
                    point_of_no_return: get('narrative_point_of_no_return'),
                  },
                  progressive_complications: {
                    road_of_trials: get('narrative_road_of_trials'),
                    midpoint_shift: get('narrative_midpoint_shift'),
                  },
                  crisis: {
                    dark_night: get('narrative_dark_night'),
                    psychological_pivot: get('narrative_psychological_pivot'),
                  },
                  climax: {
                    central_confrontation: get('narrative_central_confrontation'),
                    premise_resolution: get('narrative_premise_resolution'),
                  },
                  denouement: {
                    new_equilibrium: get('narrative_new_equilibrium'),
                    internal_shift: get('narrative_internal_shift'),
                  },
                },
                adventure_requirements: {
                  physical_quest: get('adventure_physical_quest'),
                  antagonistic_force: get('adventure_antagonistic_force'),
                  mentor_guide: get('adventure_mentor_guide'),
                  boon_macguffin: get('adventure_boon_macguffin'),
                },
              },
            },
            objects: {
              actors: {
                generation_specs: actors.map((actor, index) => {
                  const { affiliations: saved, ...source } = rowSource.get(actorEntries[index].row);
                  const affiliations = affiliationsFromRow(actorEntries[index].row);
                  // No alignment chosen is no alignment field.
                  if (!actor.alignment) {
                    delete actor.alignment;
                    delete source.alignment;
                  }
                  return affiliations.length > 0 || saved !== undefined
                    ? { ...source, ...actor, affiliations }
                    : { ...source, ...actor };
                }),
                relationships: actorRelationships.filter((relationship) => {
                  const ids = actors.map((actor) => actor.actor_id);
                  return ids.includes(relationship.source_actor_id) && ids.includes(relationship.target_actor_id);
                }),
                validation_criteria: parseLines(get('actor_validation')),
              },
              dungeons: {
                generation_specs: dungeons,
              },
              rooms: {
                generation_specs: rooms,
                validation_criteria: parseLines(get('room_validation')),
              },
              items: {
                generation_specs: items,
                validation_criteria: parseLines(get('item_validation')),
              },
              institutions: institutionsFromForm(),
            },
            orchestration: {
              generation: parseLines(get('generation_orchestration')),
              validation: parseLines(get('validation_orchestration')),
            },
          };
        }

        // Suggestions for the ID fields that name a place or a cast member.
        function refreshReferenceLists(blueprint) {
          const lists = {
            places: [
              ...blueprint.objects.rooms.generation_specs.map((room) => [room.room_id, 'Room']),
              ...blueprint.objects.dungeons.generation_specs.map((dungeon) => [dungeon.dungeon_id, 'Site']),
            ],
            cast: blueprint.objects.actors.generation_specs.map((actor) => [actor.actor_id, actor.display_name]),
          };
          Object.entries(lists).forEach(([name, entries]) => {
            const list = wizard.querySelector(`[data-reference-list="${name}"]`);
            if (!list) {
              return;
            }
            // Rebuilding an open suggestion list on every keystroke closes it.
            const signature = JSON.stringify(entries);
            if (list.dataset.signature === signature) {
              return;
            }
            list.dataset.signature = signature;
            list.replaceChildren(...entries.map(([value, label]) => {
              const option = document.createElement('option');
              option.value = value;
              option.label = label;
              return option;
            }));
          });
        }

        function unlinkStorylineRoomBindings(districtId, roomId) {
          const roomRows = wizard.querySelector('[data-rows="room_entries"]');
          if (!roomRows) {
            return 0;
          }
          const rows = Array.from(roomRows.querySelectorAll('.gm-storyline-wizard__row'));
          let removed = 0;
          rows.forEach((row) => {
            const rowDistrict = String(row.querySelector('[data-col-field="dungeon_id"]')?.value || '').trim();
            const rowRoom = String(row.querySelector('[data-col-field="room_id"]')?.value || '').trim();
            if (rowDistrict === districtId && rowRoom === roomId) {
              row.remove();
              removed += 1;
            }
          });
          if (removed > 0) {
            refreshCollectionHeadlines(roomRows, 'room_entries');
            markDraftDirty();
            refreshObjectEditorLinks();
            if (activeStep === maxStep) {
              refreshPreview();
            }
          }
          return removed;
        }

        function unlinkStorylineDistrict(districtId) {
          let removed = 0;
          const dungeonRows = wizard.querySelector('[data-rows="dungeon_entries"]');
          if (dungeonRows) {
            Array.from(dungeonRows.querySelectorAll('.gm-storyline-wizard__row')).forEach((row) => {
              const rowDistrict = String(row.querySelector('[data-col-field="dungeon_id"]')?.value || '').trim();
              if (rowDistrict === districtId) {
                row.remove();
                removed += 1;
              }
            });
            if (removed > 0) {
              refreshCollectionHeadlines(dungeonRows, 'dungeon_entries');
            }
          }
          const roomRows = wizard.querySelector('[data-rows="room_entries"]');
          if (roomRows) {
            let roomRemoved = 0;
            Array.from(roomRows.querySelectorAll('.gm-storyline-wizard__row')).forEach((row) => {
              const rowDistrict = String(row.querySelector('[data-col-field="dungeon_id"]')?.value || '').trim();
              if (rowDistrict === districtId) {
                row.remove();
                roomRemoved += 1;
              }
            });
            if (roomRemoved > 0) {
              refreshCollectionHeadlines(roomRows, 'room_entries');
              removed += roomRemoved;
            }
          }
          if (removed > 0) {
            markDraftDirty();
            refreshObjectEditorLinks();
            if (activeStep === maxStep) {
              refreshPreview();
            }
          }
          return removed;
        }

        function renderSiteProgress() {
          const roomStatusText = (room) => {
            const warnings = Number(room?.warning_count || 0);
            const validity = room?.valid
              ? 'Valid'
              : `${Number(room?.error_count || 0)} error(s)`;
            return `${Number(room?.completion_percent || 0)}% · ${validity}${warnings > 0 ? ` · ${warnings} warning(s)` : ''}`;
          };
          const appendRoomRow = (list, districtId, roomId, roomName, statusText, allowActions) => {
            const item = document.createElement('li');
            item.className = 'gm-storyline-step__district-room';
            item.dataset.storylineDistrictRoomId = roomId;
            const roomLink = document.createElement('a');
            const roomTemplate = String(objectEditorTemplates.room || '/dungeoncrawler/room-editor/{object_id}');
            roomLink.href = roomTemplate.replace('{object_id}', encodeURIComponent(roomId));
            roomLink.target = '_blank';
            roomLink.rel = 'noopener';
            roomLink.textContent = roomName || roomId || 'Unnamed room';
            item.appendChild(roomLink);
            const statusRow = document.createElement('small');
            statusRow.className = 'gm-storyline-step__district-room-status';
            statusRow.dataset.storylineDistrictRoomStatus = '';
            statusRow.textContent = statusText;
            item.appendChild(statusRow);
            if (allowActions) {
              const unlink = document.createElement('button');
              unlink.type = 'button';
              unlink.className = 'btn btn-secondary btn-sm';
              unlink.dataset.storylineRoomUnlink = '';
              unlink.textContent = 'Unlink';
              unlink.disabled = !draftCanEdit || assistantBusy;
              unlink.addEventListener('click', () => {
                if (!draftCanEdit) {
                  setDraftStatus('Open an editable working draft before unlinking rooms.');
                  return;
                }
                const removed = unlinkStorylineRoomBindings(districtId, roomId);
                if (removed > 0) {
                  setDraftStatus(`Unlinked ${removed} room placement row(s) for ${roomId}. Unsaved changes.`);
                } else {
                  setDraftStatus(`No editable room placement rows found for ${roomId}.`);
                }
              });
              item.appendChild(unlink);
              const report = document.createElement('button');
              report.type = 'button';
              report.className = 'btn btn-secondary btn-sm';
              report.dataset.storylineRoomReport = '';
              report.textContent = 'Ask GM where to place';
              report.disabled = assistantBusy;
              report.addEventListener('click', () => {
                const draftPrompt = `Room ${roomId} is linked in storyline step 5 and currently unplaced. Clarify exactly which district it belongs in and where it should be placed (district id, chapter/scene binding, and intended placement location).`;
                activateStep(5);
                if (assistantInput) {
                  assistantInput.value = draftPrompt;
                  assistantInput.focus();
                } else if (navigator.clipboard?.writeText) {
                  navigator.clipboard.writeText(draftPrompt).catch(() => {});
                }
                setDraftStatus('Drafted a GM clarification message. Review and send when ready.');
                pushAssistantLog('system', 'Prepared GM clarification draft for this unplaced room. Review it in the prompt box, then press Send.');
              });
              item.appendChild(report);
            }
            list.appendChild(item);
          };
          const renderDistrictRooms = (districtId, status, state) => {
            const list = Array.from(storylineStepTabs?.querySelectorAll('[data-storyline-district-rooms]') || [])
              .find((row) => row.dataset.storylineDistrictRooms === districtId);
            if (!list) {
              return;
            }
            const linked = storylineRoomsByDistrict.get(districtId) || [];
            const rooms = Array.isArray(status?.rooms) ? status.rooms : [];
            const byId = new Map(
              rooms
                .map((room) => [String(room?.room_id || '').trim(), room])
                .filter(([id]) => id !== ''),
            );
            const roomIsPlacedInDungeon = (room) => {
              if (!room || typeof room !== 'object') return false;
              if (Object.prototype.hasOwnProperty.call(room, 'placed_in_dungeon')) {
                return room.placed_in_dungeon === true;
              }
              return true;
            };
            const canConfirmPlacement = byId.size > 0;
            const linkedIds = new Set();
            const placed = [];
            const unplaced = [];
            linked.forEach((entry) => {
              linkedIds.add(entry.roomId);
              if (byId.has(entry.roomId) && roomIsPlacedInDungeon(byId.get(entry.roomId))) {
                const placedRoom = byId.get(entry.roomId);
                placed.push({
                  roomId: entry.roomId,
                  roomName: String(placedRoom?.name || '').trim() || entry.roomName,
                  statusText: roomStatusText(placedRoom),
                  storylineLinked: true,
                });
                return;
              }
              if (byId.has(entry.roomId)) {
                const room = byId.get(entry.roomId);
                unplaced.push({
                  roomId: entry.roomId,
                  roomName: String(room?.name || '').trim() || entry.roomName,
                  statusText: `Linked in storyline · not placed in district${entry.context ? ` · ${entry.context}` : ''}${room ? ` · ${roomStatusText(room)}` : ''}.`,
                  actionable: true,
                });
                return;
              }
              const statusText = state === 'loading'
                ? `Linked in storyline · checking district placement status${entry.context ? ` · ${entry.context}` : ''}.`
                : canConfirmPlacement
                  ? `Unplaced · linked in storyline${entry.context ? ` · ${entry.context}` : ''}.`
                  : `Linked in storyline · placement pending${entry.context ? ` · ${entry.context}` : ''}.`;
              unplaced.push({
                roomId: entry.roomId,
                roomName: entry.roomName,
                statusText,
                actionable: canConfirmPlacement,
              });
            });
            if (canConfirmPlacement) {
              byId.forEach((room, roomId) => {
                if (linkedIds.has(roomId)) {
                  return;
                }
                if (!roomIsPlacedInDungeon(room)) {
                  return;
                }
                placed.push({
                  roomId,
                  roomName: String(room?.name || '').trim() || roomId,
                  statusText: `Placed in district · ${roomStatusText(room)}`,
                  storylineLinked: false,
                });
              });
            }
            list.replaceChildren();
            if (!placed.length && !unplaced.length) {
              const empty = document.createElement('li');
              empty.textContent = state === 'error'
                ? 'Room status unavailable.'
                : 'No rooms linked in storyline.';
              list.appendChild(empty);
              return;
            }
            const districtName = String(status?.name || districtId).trim() || districtId;
            const storylinePlaced = placed.filter((entry) => entry.storylineLinked);
            const otherPlaced = placed.filter((entry) => !entry.storylineLinked);
            const placedHeading = document.createElement('li');
            placedHeading.className = 'gm-storyline-step__district-group-heading';
            placedHeading.textContent = `Storyline rooms in ${districtName}`;
            list.appendChild(placedHeading);
            if (storylinePlaced.length) {
              storylinePlaced.forEach((entry) => appendRoomRow(
                list,
                districtId,
                entry.roomId,
                entry.roomName,
                entry.statusText,
                false,
              ));
            } else {
              const nonePlaced = document.createElement('li');
              nonePlaced.textContent = `No storyline rooms placed in ${districtName}.`;
              list.appendChild(nonePlaced);
            }
            if (otherPlaced.length) {
              const otherHeading = document.createElement('li');
              otherHeading.className = 'gm-storyline-step__district-group-heading';
              otherHeading.textContent = `Other rooms in ${districtName}`;
              list.appendChild(otherHeading);
              otherPlaced.forEach((entry) => appendRoomRow(
                list,
                districtId,
                entry.roomId,
                entry.roomName,
                entry.statusText,
                false,
              ));
            }
            const unplacedHeading = document.createElement('li');
            unplacedHeading.className = 'gm-storyline-step__district-group-heading';
            unplacedHeading.textContent = 'Unplaced storyline rooms';
            list.appendChild(unplacedHeading);
            if (unplaced.length) {
              unplaced.forEach((entry) => appendRoomRow(
                list,
                districtId,
                entry.roomId,
                entry.roomName,
                entry.statusText,
                entry.actionable,
              ));
            } else {
              const noneUnplaced = document.createElement('li');
              noneUnplaced.textContent = 'No unplaced rooms.';
              list.appendChild(noneUnplaced);
            }
          };
          storylineStepTabs?.querySelectorAll('[data-storyline-site-progress]').forEach((progress) => {
            const districtId = String(progress.dataset.storylineSiteProgress || '');
            const result = linkedDungeonStatuses.get(districtId);
            if (!result || result.state === 'loading') {
              progress.textContent = 'Loading progress. Waiting on the server...';
              progress.title = 'Checking the latest accessible draft or published version.';
              renderDistrictRooms(districtId, null, 'loading');
              return;
            }
            if (result.state === 'error') {
              progress.textContent = `Progress failed: ${result.error}`;
              progress.title = 'Site progress could not be loaded. Return to this page to retry.';
              renderDistrictRooms(districtId, null, 'error');
              return;
            }
            const status = result.data;
            const source = {
              active_draft: 'Draft',
              published: 'Published',
              missing: 'Missing',
            }[status.source];
            progress.textContent = `${status.completion_percent}% · ${source}`;
            progress.title = `${source === 'Draft' ? 'Current draft' : source === 'Published' ? 'Published version' : 'Missing site'} · ${status.completion_percent}% complete`;
            renderDistrictRooms(districtId, status, 'ready');
          });
        }

        async function loadSiteProgress(dungeonId, refresh) {
          const existing = linkedDungeonStatuses.get(dungeonId);
          const now = Date.now();
          if (existing && existing.state === 'error'
            && Number(existing.nextRetryAt || 0) > now) {
            return;
          }
          if (existing && (!refresh || existing.state === 'loading')) {
            return;
          }
          if (navigator.onLine === false) {
            linkedDungeonStatuses.set(dungeonId, {
              state: 'error',
              error: 'offline_waiting_on_network',
              nextRetryAt: Date.now() + SITE_PROGRESS_TRANSPORT_RETRY_MS,
            });
            renderSiteProgress();
            return;
          }
          const result = { state: 'loading' };
          linkedDungeonStatuses.set(dungeonId, result);
          renderSiteProgress();
          try {
            if (!dungeonStatusUrlTemplate) {
              throw new Error('dungeon_status_url_unavailable');
            }
            const url = dungeonStatusUrlTemplate.replace('{dungeon_id}', encodeURIComponent(dungeonId));
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(60000) });
            const payload = await response.json();
            if (!response.ok) {
              throw new Error(payload?.error?.code || `site_progress_${response.status}`);
            }
            const status = payload?.data;
            if (status?.dungeon_id !== dungeonId
              || !Number.isFinite(status.completion_percent)
              || status.completion_percent < 0 || status.completion_percent > 100
              || !['active_draft', 'published', 'missing'].includes(status.source)) {
              throw new Error('site_progress_response_invalid');
            }
            result.data = status;
            result.state = 'ready';
          } catch (error) {
            result.error = error.message;
            result.state = 'error';
            result.nextRetryAt = Date.now()
              + (isTransportFailure(error) ? SITE_PROGRESS_TRANSPORT_RETRY_MS : SITE_PROGRESS_RETRY_MS);
          }
          renderSiteProgress();
        }

        function refreshSiteProgress(refresh = false) {
          const ids = new Set(Array.from(
            storylineStepTabs?.querySelectorAll('[data-storyline-site-progress]') || [],
            (progress) => progress.dataset.storylineSiteProgress,
          ));
          ids.forEach((id) => loadSiteProgress(id, refresh));
          renderSiteProgress();
        }

        const STATUS_REFRESH_RETRY_MS = 30000;
        const STATUS_TRANSPORT_RETRY_MS = 120000;
        const SITE_PROGRESS_RETRY_MS = 30000;
        const SITE_PROGRESS_TRANSPORT_RETRY_MS = 120000;
        let refreshingDraftStatus = false;
        let lastDraftStatusRefreshAt = 0;
        let nextDraftStatusRetryAt = 0;
        let statusRefreshFailed = false;

        function isTransportFailure(error) {
          const message = String(error?.message || '').toLowerCase();
          return message.includes('failed to fetch')
            || message.includes('networkerror')
            || message.includes('err_address_unreachable')
            || message.includes('load failed')
            || message.includes('network error');
        }

        function statusValidationSummary(status) {
          const stages = Array.isArray(status?.validation_stages) ? status.validation_stages : [];
          return {
            valid: status?.canonical_valid === true,
            error_count: Number(status?.error_count || 0),
            warning_count: Number(status?.warning_count || 0),
            stages,
          };
        }

        function renderDraftValidationSnapshot(status, validationOverride) {
          const validation = validationOverride && typeof validationOverride === 'object'
            ? validationOverride
            : statusValidationSummary(status);
          renderValidationResult(validation);
          renderAssistantQuestionWorklist({
            current_state: status && typeof status === 'object' ? status : {},
            validation_summary: validation,
          });
        }

        function renderStatusRefreshFailure(message) {
          statusRefreshFailed = true;
          const failure = {
            draft_id: draftId,
            revision: draftRevision,
            canonical_valid: false,
            error_count: 1,
            warning_count: 0,
            refresh_error: message,
            validation_stages: [{
              stage: 'status_refresh',
              route: 'draft_operation',
              valid: false,
              error_count: 1,
              warning_count: 0,
              errors: [message],
              warnings: [],
              pending_publication: [],
              findings: [{ code: 'status_refresh_failed', severity: 'error', message, path: '', object_ref: null, actions: [] }],
            }],
            stages: [],
            checklist: [],
            missing_content: ['Draft status refresh failed. Reload the page to retrieve current findings.'],
          };
          renderValidationResult(statusValidationSummary(failure));
          renderCurrentState(failure, storylineStatusElements);
          setDraftStatus('Draft status refresh failed. Reload the page to retrieve current findings.');
        }

        async function refreshCurrentDraftState() {
          if (refreshingDraftStatus || !draftId || viewedRevision !== null || draftDirty || assistantBusy || storylineLoading) {
            return;
          }
          const now = Date.now();
          if (now - lastDraftStatusRefreshAt < 10000 || now < nextDraftStatusRetryAt) {
            return;
          }
          if (navigator.onLine === false) {
            nextDraftStatusRetryAt = Date.now() + STATUS_TRANSPORT_RETRY_MS;
            setDraftStatus('Waiting on network/server connectivity before draft status can refresh.');
            return;
          }
          const loadUrl = resolveDraftUrl(draftsSettings.loadUrlTemplate, draftId);
          if (!loadUrl) {
            return;
          }
          refreshingDraftStatus = true;
          lastDraftStatusRefreshAt = Date.now();
          const requestedDraftId = draftId;
          const requestedRevision = draftRevision;
          try {
            const response = await fetch(loadUrl, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(60000) });
            if (!response.ok) {
              if (draftId === requestedDraftId && viewedRevision === null && !draftDirty) {
                nextDraftStatusRetryAt = Date.now() + STATUS_REFRESH_RETRY_MS;
                renderStatusRefreshFailure(`Draft status refresh failed (HTTP ${response.status}). Reload the page to retrieve current findings.`);
              }
              return;
            }
            const payload = await response.json().catch(() => ({}));
            const draft = payload?.data || {};
            if (draftId !== requestedDraftId || draftId === '' || viewedRevision !== null || draftDirty) {
              return;
            }
            if (Number(draft.revision || 0) !== requestedRevision) {
              return;
            }
            renderCurrentState(draft.current_state, storylineStatusElements);
            renderDraftValidationSnapshot(draft.current_state);
            statusRefreshFailed = false;
            nextDraftStatusRetryAt = 0;
          } catch (error) {
            if (draftId === requestedDraftId && viewedRevision === null && !draftDirty) {
              nextDraftStatusRetryAt = Date.now()
                + (isTransportFailure(error) ? STATUS_TRANSPORT_RETRY_MS : STATUS_REFRESH_RETRY_MS);
              renderStatusRefreshFailure(`Draft status refresh failed: ${error?.message || 'network error'}. Reload the page to retrieve current findings.`);
              if (isTransportFailure(error)) {
                setDraftStatus('Waiting on network/server connectivity before retrying draft status refresh.');
              }
            }
          } finally {
            refreshingDraftStatus = false;
          }
        }

        function refreshStatusOnReturn() {
          refreshSiteProgress(true);
          refreshCurrentDraftState();
        }

        function refreshObjectEditorLinks() {
          if (!storylineStepTabs) {
            return;
          }
          const stageLinks = new Map(Array.from(storylineStepTabs.querySelectorAll('[data-storyline-stage-links]'), (list) => {
            list.replaceChildren();
            list.hidden = true;
            return [Number(list.dataset.storylineStageLinks), list];
          }));
          const appendStageLink = (stage, item) => {
            const list = stageLinks.get(stage);
            list.appendChild(item);
            list.hidden = false;
          };
          const addDistrictItem = document.createElement('li');
          const addDistrictLink = document.createElement('a');
          const worldSource = wizard.querySelector('[data-storyline-world-link] a');
          if (worldSource?.href) {
            const worldUrl = new URL(worldSource.href, window.location.href);
            if (draftId) worldUrl.searchParams.set('storyline_draft_id', draftId);
            addDistrictLink.href = worldUrl.toString();
          } else {
            addDistrictLink.href = '/dungeoncrawler/world-editor';
            if (draftId) addDistrictLink.href += `?storyline_draft_id=${encodeURIComponent(draftId)}`;
          }
          addDistrictLink.textContent = 'Add district';
          addDistrictLink.addEventListener('click', (event) => {
            event.preventDefault();
            activateStep(5);
            const destination = new URL(addDistrictLink.href, window.location.href);
            Promise.resolve().then(async () => {
              if (!draftId || draftDirty) await saveDraft();
              destination.searchParams.set('storyline_draft_id', draftId);
              window.location.assign(destination.toString());
            }).catch((error) => setDraftStatus(`Cannot open district selector: ${error.message}`));
          });
          addDistrictItem.appendChild(addDistrictLink);
          appendStageLink(5, addDistrictItem);
          const blueprint = buildBlueprint();
          refreshReferenceLists(blueprint);
          refreshReferenceSelects(blueprint);
          // Storylines link to the site editor; room work stays inside the
          // Dungeon GM's delegated Room Editor workflow.
          const labelFor = (kind, id) => Object.hasOwn(objectLabels[kind] || {}, id) ? objectLabels[kind][id] : id;
          const primaryDistrictId = String(storylineWarningStatus?.primary_district_id || '')
            || String(blueprint.objects?.dungeons?.generation_specs?.find((row) => !row?.optional)?.dungeon_id || '').trim();
          const itemContextById = new Map();
          (blueprint.process_flow?.objectives || []).forEach((objective) => {
            const itemId = String(objective?.item || '').trim();
            if (!itemId || itemContextById.has(itemId)) {
              return;
            }
            itemContextById.set(itemId, {
              task_id: String(objective?.task_id || '').trim(),
              objective_id: String(objective?.objective_id || '').trim(),
              chapter_id: String(objective?.chapter_id || '').trim(),
              scene_id: String(objective?.scene_id || '').trim(),
              room_id: String(objective?.location_id || objective?.location || objective?.destination || '').trim(),
              location_h3: String(objective?.location_h3 || objective?.h3_index || '').trim(),
              referring_path: '',
            });
          });
          const objects = [
            ...(blueprint.objects?.dungeons?.generation_specs || []).map((dungeon) => {
              const id = String(dungeon.dungeon_id || '').trim();
              return {
                kind: 'dungeon',
                id,
                label: labelFor('dungeon', id),
                primary: id === primaryDistrictId,
              };
            }),
            ...(blueprint.objects?.items?.generation_specs || []).map((item) => {
              const id = String(item.item_id || '').trim();
              const purpose = String(item.purpose || item.description || '').trim();
              const name = String(item.name || '').trim() || purpose.replace(/[.\s]+$/, '').slice(0, 200);
              const context = itemContextById.get(id) || {};
              return {
                kind: 'item',
                id,
                label: labelFor('item', id),
                name,
                purpose,
                questId: String(item.quest_id || '').trim(),
                task_id: String(context.task_id || '').trim(),
                objective_id: String(context.objective_id || '').trim(),
                chapter_id: String(context.chapter_id || '').trim(),
                scene_id: String(context.scene_id || '').trim(),
                room_id: String(context.room_id || '').trim(),
                location_h3: String(context.location_h3 || '').trim(),
                referring_path: String(context.referring_path || '').trim(),
              };
            }),
          ];
          const itemRows = hierarchyItemRows();
          storylineRoomsByDistrict = new Map();
          (blueprint.objects?.rooms?.generation_specs || []).forEach((room) => {
            const districtId = String(room?.dungeon_id || '').trim();
            const roomId = String(room?.room_id || '').trim();
            if (!districtId || !roomId) {
              return;
            }
            const roomName = String(room?.narrative || '').trim() || labelFor('room', roomId) || roomId;
            const context = [room?.chapter_id, room?.scene_id]
              .map((value) => String(value || '').trim())
              .map((value) => humanizeOutlineLabel(value, value))
              .filter(Boolean)
              .join(' · ');
            storylineRoomsByDistrict.set(
              districtId,
              [...(storylineRoomsByDistrict.get(districtId) || []), { roomId, roomName, context }],
            );
          });
          const pendingItemDependency = (id) => {
            const row = itemRows.get(id);
            if (!row || itemHasCanonicalRealization(row)) return false;
            const action = row.create_action;
            if (action && typeof action === 'object' && String(action.action || '') === 'create_item') {
              return true;
            }
            return row.dependent === true || (Array.isArray(row.required_by) && row.required_by.length > 0);
          };
          const itemCreateAvailable = (id) => Boolean(objectEditorTemplates.itemCreate)
            && Boolean(itemCreateHref(id, '', '', '', false));
          const unique = new Map();
          objects.forEach((object) => {
            if (!object.id) return;
            if (object.kind === 'dungeon') {
              unique.set(`${object.kind}:${object.id}`, object);
              return;
            }
            if (objectEditorTemplates[object.kind]) {
              unique.set(`${object.kind}:${object.id}`, object);
              return;
            }
            if (object.kind === 'item' && pendingItemDependency(object.id) && itemCreateAvailable(object.id)) {
              unique.set(`${object.kind}:${object.id}`, object);
            }
          });
          const districtLinks = wizard.querySelector('[data-storyline-district-links]');
          if (districtLinks) {
            districtLinks.replaceChildren();
            unique.forEach((object) => {
              if (object.kind !== 'dungeon') return;
              const item = document.createElement('li');
              const href = dungeonEditorHref(objectEditorTemplates.dungeon, object.id);
              const link = document.createElement(href ? 'a' : 'span');
              if (href) link.href = href;
              link.textContent = `${object.primary ? 'Primary district' : 'Optional district'}: ${object.label}`;
              item.appendChild(link);
              districtLinks.appendChild(item);
            });
            const districtCount = districtLinks.children.length;
            if (!districtLinks.children.length) {
              const empty = document.createElement('li');
              empty.textContent = 'No districts or sites linked to this storyline.';
              districtLinks.appendChild(empty);
            }
            const addItem = document.createElement('li');
            addItem.className = 'gm-storyline-wizard__district-link-add';
            const addLink = document.createElement('a');
            const worldUrl = new URL(addDistrictLink.href, window.location.href);
            if (draftId) worldUrl.searchParams.set('storyline_draft_id', draftId);
            addLink.href = worldUrl.toString();
            addLink.textContent = districtCount > 0
              ? 'Add another district'
              : 'Add a district';
            addLink.addEventListener('click', (event) => {
              event.preventDefault();
              activateStep(5);
              const destination = new URL(addLink.href, window.location.href);
              Promise.resolve().then(async () => {
                if (!draftId || draftDirty) await saveDraft();
                destination.searchParams.set('storyline_draft_id', draftId);
                window.location.assign(destination.toString());
              }).catch((error) => setDraftStatus(`Cannot open district selector: ${error.message}`));
            });
            addItem.appendChild(addLink);
            districtLinks.appendChild(addItem);
          }
          const sceneCount = (blueprint.process_flow?.scenes || []).length;
          if (sceneCount > 0 && draftId && draftsSettings.sceneReviewUrl) {
            const sceneItem = document.createElement('li');
            const sceneLink = document.createElement('a');
            const sceneUrl = new URL(draftsSettings.sceneReviewUrl, window.location.origin);
            sceneUrl.searchParams.set('draft_id', draftId);
            sceneLink.href = sceneUrl.toString();
            sceneLink.target = '_blank';
            sceneLink.rel = 'noopener';
            sceneLink.textContent = `Scenes in order (${sceneCount})`;
            sceneLink.title = 'Open every scene of the saved draft on one page, in story order';
            sceneItem.appendChild(sceneLink);
            appendStageLink(2, sceneItem);
          }
          const actorCount = (blueprint.objects?.actors?.generation_specs || []).length;
          const institutionCount = blueprint.objects.institutions.length;
          if (institutionCount > 0 && draftId) {
            blueprint.objects.institutions
              .filter((institution) => institution?.institution_id)
              .forEach((institution) => {
                const institutionItem = document.createElement('li');
                const institutionLink = document.createElement('a');
                institutionLink.href = `/game-master/storyline-builder/institution/${encodeURIComponent(institution.institution_id)}?draft_id=${encodeURIComponent(draftId)}`;
                institutionLink.target = '_blank';
                institutionLink.rel = 'noopener';
                institutionLink.textContent = `Edit institution: ${institution.name || institution.institution_id}`;
                institutionLink.title = 'Open the dedicated institution editor';
                institutionItem.appendChild(institutionLink);
                appendStageLink(3, institutionItem);
              });
          }
          if (institutionCount > 0 && draftId && draftsSettings.institutionReviewUrl) {
            const institutionReviewItem = document.createElement('li');
            const institutionReviewLink = document.createElement('a');
            const institutionReviewUrl = new URL(draftsSettings.institutionReviewUrl, window.location.origin);
            institutionReviewUrl.searchParams.set('draft_id', draftId);
            institutionReviewLink.href = institutionReviewUrl.toString();
            institutionReviewLink.target = '_blank';
            institutionReviewLink.rel = 'noopener';
            institutionReviewLink.textContent = `Institutions and their members (${institutionCount})`;
            institutionReviewLink.title = 'Open every institution of the saved draft with the cast tied to it, and the cast tied to none';
            institutionReviewItem.appendChild(institutionReviewLink);
            appendStageLink(3, institutionReviewItem);
          }
          if (actorCount > 0 && draftId && draftsSettings.actorGraphUrl) {
            const graphItem = document.createElement('li');
            const graphLink = document.createElement('a');
            const graphUrl = new URL(draftsSettings.actorGraphUrl, window.location.origin);
            graphUrl.searchParams.set('draft_id', draftId);
            graphLink.href = graphUrl.toString();
            graphLink.target = '_blank';
            graphLink.rel = 'noopener';
            graphLink.textContent = `Actors and relationships (${actorCount})`;
            graphLink.title = 'Open the affiliation and relationship graph; each actor there links to its review page';
            graphItem.appendChild(graphLink);
            appendStageLink(4, graphItem);
          }
          const pendingItemIds = new Set(
            (storylineWarningStatus?.hierarchy?.items || [])
              .filter((row) => row && row.pending_publication === true)
              .map((row) => String(row.item_id || '').trim())
              .filter(Boolean),
          );
          const itemValidationBadge = (itemId) => {
            const badge = document.createElement('small');
            badge.className = 'editor-page__linked-status';
            const percent = Number(objectValidationPercent('item', itemId) || 0);
            const checks = itemValidationCheckSummary(itemId);
            badge.textContent = checks.total > 0
              ? `${percent}% validated (${checks.passed}/${checks.total} checks)`
              : `${percent}% validated`;
            if (checks.total > 0) {
              badge.title = checks.failed.length
                ? `Outstanding checks: ${checks.failed.join(', ')}`
                : 'All item validation checks passed.';
            }
            return badge;
          };
          const itemImageBadge = (itemId, itemLabel) => {
            const key = `item:${itemId}`;
            const cached = objectImagePreviewCache.get(key);
            const row = itemRows.get(itemId) || {};
            const placement = [row.chapter_id, row.scene_id, row.quest_id].filter(Boolean).join(' / ');
            const instanceCount = Number(row.instance_count || 0);
            const placementNote = placement ? `Placement: ${placement}.` : 'Placement not set.';
            const instanceNote = instanceCount > 0 ? `Instances: ${instanceCount}.` : '';
            const renderImage = (url) => {
              const image = document.createElement('img');
              image.className = 'editor-page__linked-thumb';
              image.src = url;
              image.alt = `${itemLabel} image`;
              image.title = `${instanceNote} ${placementNote}`.trim();
              return image;
            };
            if (typeof cached === 'string' && cached) {
              return renderImage(cached);
            }
            const placeholder = document.createElement('small');
            placeholder.className = 'editor-page__linked-status';
            placeholder.textContent = 'No image yet';
            placeholder.title = `${instanceNote} ${placementNote}`.trim();
            if (!isDraftScopedObjectId(itemId) && objectImageUrlTemplate && !objectImagePreviewCache.has(key)) {
              loadObjectImagePreview(key).then((url) => {
                if (url && placeholder.isConnected) {
                  placeholder.replaceWith(renderImage(url));
                }
              });
            }
            return placeholder;
          };
          unique.forEach((object) => {
            const item = document.createElement('li');
            const itemRow = object.kind === 'item' ? itemRows.get(object.id) : null;
            if (object.kind === 'item' && (isDraftScopedObjectId(object.id) || pendingItemIds.has(object.id))) {
              item.className = 'editor-page__linked-entity';
              if (!itemHasCanonicalRealization(itemRow)) {
                const dependency = pendingItemDependency(object.id);
                const createHref = dependency
                  ? itemCreateHref(object.id, object.name, object.purpose, object.questId, true, itemRow)
                  : '';
                if (createHref) {
                  const create = document.createElement('a');
                  create.className = 'editor-page__linked-create';
                  create.href = createHref;
                  create.target = '_blank';
                  create.rel = 'noopener';
                  create.textContent = `Item: ${object.name || object.label} — create canonical item`;
                  create.title = `Create the canonical item ${object.id}, required by this storyline's tasks or quests. The form is prefilled from the item spec.`;
                  create.dataset.editorShortcut = `${object.kind}:${object.id}`;
                  item.append(create, itemValidationBadge(object.id), itemImageBadge(object.id, object.label));
                  appendStageLink(6, item);
                  return;
                }
                const pending = document.createElement('span');
                pending.className = 'editor-page__linked-pending';
                pending.textContent = `Item: ${object.label} — pending publication`;
                pending.title = `The canonical item for ${object.id} is created when this storyline is published. Edit its item row in the Items Framework step.`;
                pending.dataset.editorShortcut = `${object.kind}:${object.id}`;
                item.append(pending, itemValidationBadge(object.id), itemImageBadge(object.id, object.label));
                appendStageLink(6, item);
                return;
              }
            }
            const href = object.kind === 'dungeon'
              ? dungeonEditorHref(objectEditorTemplates[object.kind], object.id)
              : object.kind === 'item'
                ? itemEditHref(object.id, itemRow || object)
              : String(objectEditorTemplates[object.kind]).replace('{object_id}', encodeURIComponent(object.id));
            const linkLabel = object.kind === 'dungeon'
              ? `${object.primary ? 'Primary district' : 'Optional district'}: ${object.label}`
              : `Item: ${object.label}`;
            const linkTitle = object.kind === 'dungeon'
              ? object.primary
                ? `Open the required primary district, ${object.id}, in the District Editor.`
                : `Open optional district ${object.id}; adjacent district links are not required by the storyline.`
              : (() => {
                const context = [itemRow?.chapter_id, itemRow?.scene_id, itemRow?.quest_id]
                  .map((value) => String(value || '').trim())
                  .filter(Boolean)
                  .join(' / ');
                return context
                  ? `Edit item ${object.id} for this storyline placement (${context}) in the Item Editor.`
                  : `Edit item ${object.id} in the Item Editor.`;
              })();
            const link = href
              ? document.createElement('a')
              : document.createElement('span');
            if (href) {
              link.href = href;
              link.target = '_blank';
              link.rel = 'noopener';
            }
            link.textContent = linkLabel;
            link.title = linkTitle;
            link.dataset.editorShortcut = `${object.kind}:${object.id}`;
            item.appendChild(link);
            if (object.kind === 'dungeon') {
              item.className = 'editor-page__linked-entity gm-storyline-step__district';
              const progress = document.createElement('small');
              progress.className = 'editor-page__linked-status';
              progress.dataset.storylineSiteProgress = object.id;
              const roomsDetails = document.createElement('details');
              roomsDetails.className = 'gm-storyline-step__district-rooms-details';
              roomsDetails.dataset.storylineDistrictRoomsDetails = object.id;
              roomsDetails.open = expandedDistrictRoomLists.has(object.id);
              roomsDetails.addEventListener('toggle', () => {
                if (roomsDetails.open) {
                  expandedDistrictRoomLists.add(object.id);
                } else {
                  expandedDistrictRoomLists.delete(object.id);
                }
              });
              const districtHeading = document.createElement('summary');
              districtHeading.className = 'gm-storyline-step__district-heading';
              districtHeading.textContent = `Rooms in ${object.label}`;
              const rooms = document.createElement('ul');
              rooms.className = 'gm-storyline-step__district-rooms';
              rooms.dataset.storylineDistrictRooms = object.id;
              const linkedRooms = storylineRoomsByDistrict.get(object.id) || [];
              if (!linkedRooms.length) {
                const empty = document.createElement('li');
                empty.textContent = 'No rooms linked in storyline.';
                rooms.appendChild(empty);
              } else {
                linkedRooms.forEach((room) => {
                  const row = document.createElement('li');
                  row.className = 'gm-storyline-step__district-room';
                  row.dataset.storylineDistrictRoomId = room.roomId;
                  const roomLink = document.createElement('a');
                  const roomTemplate = String(objectEditorTemplates.room || '/dungeoncrawler/room-editor/{object_id}');
                  roomLink.href = roomTemplate.replace('{object_id}', encodeURIComponent(room.roomId));
                  roomLink.target = '_blank';
                  roomLink.rel = 'noopener';
                  roomLink.textContent = room.roomName;
                  row.appendChild(roomLink);
                  const statusRow = document.createElement('small');
                  statusRow.className = 'gm-storyline-step__district-room-status';
                  statusRow.dataset.storylineDistrictRoomStatus = '';
                  statusRow.textContent = room.context
                    ? `Linked in storyline · ${room.context}`
                    : 'Linked in storyline';
                  row.appendChild(statusRow);
                  rooms.appendChild(row);
                });
              }
              link.className = 'gm-storyline-step__district-link';
              roomsDetails.append(districtHeading, rooms);
              const usage = (draftsSettings.districtUsage?.[object.id] || [])
                .filter((story) => String(story?.draft_id || '') !== String(draftId || ''));
              const districtActions = document.createElement('div');
              districtActions.className = 'gm-storyline-step__district-actions';
              if (usage.length) {
                const names = [...new Set(usage.map((story) => String(story?.title || 'Untitled storyline').trim()).filter(Boolean))];
                const shared = document.createElement('small');
                shared.className = 'gm-storyline-wizard__district-share';
                shared.textContent = `Shared with: ${names.join(', ')}`;
                districtActions.appendChild(shared);
              }
              const unlink = document.createElement('button');
              unlink.type = 'button';
              unlink.className = 'btn btn-secondary btn-sm';
              unlink.textContent = 'Unlink district';
              unlink.disabled = !draftCanEdit || assistantBusy;
              unlink.addEventListener('click', () => {
                if (!draftCanEdit) {
                  setDraftStatus('Open an editable working draft before unlinking districts.');
                  return;
                }
                if (!window.confirm(`Unlink district "${object.label}" from this storyline?`)) {
                  return;
                }
                const removed = unlinkStorylineDistrict(object.id);
                if (removed > 0) {
                  setDraftStatus(`Unlinked district ${object.label} and its linked bindings (${removed} row(s)). Unsaved changes.`);
                } else {
                  setDraftStatus(`No editable district bindings found for ${object.label}.`);
                }
              });
              districtActions.appendChild(unlink);
              item.replaceChildren(link, progress, roomsDetails, districtActions);
            } else if (object.kind === 'item') {
              item.className = 'editor-page__linked-entity';
              item.append(itemValidationBadge(object.id), itemImageBadge(object.id, object.label));
            }
            appendStageLink(object.kind === 'dungeon' ? 5 : 6, item);
          });
          refreshSiteProgress();
        }

        function refreshPreview() {
          if (!reviewSummaryEl) {
            return;
          }
          const blueprint = buildBlueprint();
          const title = document.createElement('h4');
          title.textContent = blueprint.title || 'Untitled storyline';
          const premise = document.createElement('p');
          premise.textContent = blueprint.premise || blueprint.description || 'Add a premise to describe the adventure.';
          const counts = document.createElement('dl');
          counts.className = 'gm-storyline-wizard__review-counts';
          for (const [label, rows] of [
            ['Chapters', blueprint.process_flow.chapters],
            ['Scenes', blueprint.process_flow.scenes],
            ['Quests', blueprint.process_flow.tasks],
            ['Choices', blueprint.process_flow.branch_choices],
            ['Institutions', blueprint.objects.institutions],
            ['Actors', blueprint.objects.actors.generation_specs],
            ['Districts', blueprint.objects.dungeons.generation_specs],
          ]) {
            const card = document.createElement('div');
            const term = document.createElement('dt');
            term.textContent = label;
            const value = document.createElement('dd');
            value.textContent = String(rows.length);
            card.append(term, value);
            counts.appendChild(card);
          }
          reviewSummaryEl.replaceChildren(title, premise, counts);
        }

        function hydrateFromPayload(payload) {
          currentStorylinePayload = payload && typeof payload === 'object' && !Array.isArray(payload)
            ? payload
            : {};
          if (!payload || typeof payload !== 'object') {
            return;
          }
          draftMetadata = payload.metadata && typeof payload.metadata === 'object' && !Array.isArray(payload.metadata)
            ? payload.metadata
            : {};
          draftQuestDefaults = payload?.process_flow?.quest_defaults
            && typeof payload.process_flow.quest_defaults === 'object'
            && !Array.isArray(payload.process_flow.quest_defaults)
            ? payload.process_flow.quest_defaults
            : null;
          actorRelationships = Array.isArray(payload?.objects?.actors?.relationships) ? payload.objects.actors.relationships : [];
          savedInstitutions = Array.isArray(payload?.objects?.institutions) ? payload.objects.institutions : [];
          const setField = (key, value) => {
            const field = wizard.querySelector(`[data-field="${key}"]`);
            if (field) {
              setFieldValue(field, value == null ? '' : String(value));
            }
          };
          setField('storyline_id', payload.storyline_id || '');
          if (storylineIdField) {
            storylineIdField.dataset.autoDerived = String(payload.storyline_id || '').trim() === '' ? 'true' : 'false';
          }
          setField('storyline_title', payload.title || '');
          showStorylineName();
          setField('storyline_description', payload.description || '');
          setField('storyline_premise', payload.premise || '');
          setField('storyline_level_range', payload.level_range || '');
          setField('storyline_tags', Array.isArray(payload.tags) ? payload.tags.join(', ') : (payload.tags || ''));
          setField('storyline_player_hook', payload.player_hook || '');
          setField('storyline_entry_actor', payload.entry_actor_id || '');
          setField('storyline_entry_broker', payload.entry_broker_id || '');
          setField('storyline_entry_introduction_path', payload.entry_introduction_path || 'direct');
          setField('storyline_entry_location', payload.entry_location_id || '');
          syncEntryBrokerVisibility();
          setField('storyline_ending', payload.ending || '');
          const architecture = payload?.process_flow?.narrative_architecture || {};
          const deferredChecks = new Set(architecture.deferred_checks || []);
          wizard.querySelectorAll('[data-defer-check]').forEach((field) => {
            field.checked = deferredChecks.has(field.getAttribute('data-defer-check'));
          });
          setField('narrative_inciting_disruption', architecture?.beats?.inciting_incident?.disruption || '');
          setField('narrative_inciting_stakes', architecture?.beats?.inciting_incident?.stakes || '');
          setField('narrative_threshold_crossing', architecture?.beats?.threshold_of_no_return?.crossing || '');
          setField('narrative_point_of_no_return', architecture?.beats?.threshold_of_no_return?.point_of_no_return || '');
          setField('narrative_road_of_trials', architecture?.beats?.progressive_complications?.road_of_trials || '');
          setField('narrative_midpoint_shift', architecture?.beats?.progressive_complications?.midpoint_shift || '');
          setField('narrative_dark_night', architecture?.beats?.crisis?.dark_night || '');
          setField('narrative_psychological_pivot', architecture?.beats?.crisis?.psychological_pivot || '');
          setField('narrative_central_confrontation', architecture?.beats?.climax?.central_confrontation || '');
          setField('narrative_premise_resolution', architecture?.beats?.climax?.premise_resolution || '');
          setField('narrative_new_equilibrium', architecture?.beats?.denouement?.new_equilibrium || '');
          setField('narrative_internal_shift', architecture?.beats?.denouement?.internal_shift || '');
          setField('adventure_physical_quest', architecture?.adventure_requirements?.physical_quest || '');
          setField('adventure_antagonistic_force', architecture?.adventure_requirements?.antagonistic_force || '');
          setField('adventure_mentor_guide', architecture?.adventure_requirements?.mentor_guide || '');
          setField('adventure_boon_macguffin', architecture?.adventure_requirements?.boon_macguffin || '');
          setField('actor_validation', (payload?.objects?.actors?.validation_criteria || []).join('\n'));
          setField('room_validation', (payload?.objects?.rooms?.validation_criteria || []).join('\n'));
          setField('item_validation', (payload?.objects?.items?.validation_criteria || []).join('\n'));
          setField('generation_orchestration', (payload?.orchestration?.generation || []).join('\n'));
          setField('validation_orchestration', (payload?.orchestration?.validation || []).join('\n'));

          const branchChoices = Array.isArray(payload?.process_flow?.branch_choices)
            ? payload.process_flow.branch_choices
            : [];
          const taskList = Array.isArray(payload?.process_flow?.tasks)
            ? payload.process_flow.tasks
            : [];
          const objectiveList = Array.isArray(payload?.process_flow?.objectives)
            ? payload.process_flow.objectives
            : [];
          const objectiveApproach = new Map();
          taskList.forEach((task) => {
            (Array.isArray(task?.approaches) ? task.approaches : []).forEach((approach) => {
              [].concat(approach?.objective_ids || []).forEach((objectiveId) => {
                if (objectiveId && !objectiveApproach.has(objectiveId)) {
                  objectiveApproach.set(objectiveId, approach?.approach_id || '');
                }
              });
            });
          });
          const payloadFlow = payload?.process_flow || {};
          const payloadScenes = Array.isArray(payloadFlow.scenes) && payloadFlow.scenes.length > 0
            ? payloadFlow.scenes
            : (Array.isArray(payloadFlow.journal_entries) ? payloadFlow.journal_entries : []);
          const chapterRows = (Array.isArray(payloadFlow.chapters) ? payloadFlow.chapters : []).map((chapter, index) => ({
            chapter_id: chapter?.chapter_id || '',
            order: chapter?.order == null ? String(index + 1) : String(chapter.order),
            title: chapter?.title || '',
            summary: chapter?.summary || '',
            themes: Array.isArray(chapter?.themes) ? chapter.themes.join(', ') : (chapter?.themes || ''),
          }));
          const sceneRows = payloadScenes.map((scene, index) => {
            const rawTrigger = scene?.trigger;
            const triggerObject = rawTrigger && typeof rawTrigger === 'object' ? rawTrigger : null;
            const rawType = String(triggerObject ? (triggerObject.type || '') : (rawTrigger || '')).trim();
            const qualified = rawType === 'storyline_entry' || rawType === 'previous_scene_complete';
            const condition = triggerObject
              ? String(triggerObject.condition || triggerObject.ref_id || '').trim()
              : (qualified ? '' : rawType);
            return {
              chapter_id: scene?.chapter_id || '',
              scene_id: scene?.scene_id || '',
              order: scene?.order == null ? String(index + 1) : String(scene.order),
              title: scene?.title || '',
              summary: scene?.summary || '',
              entry_text: scene?.entry_text || '',
              trigger: qualified ? rawType : (index === 0 ? 'storyline_entry' : 'previous_scene_complete'),
              trigger_condition: condition,
              room_ids: Array.isArray(scene?.room_ids) ? scene.room_ids.join(', ') : (scene?.room_ids || ''),
              central_conflict: scene?.central_conflict || '',
              dramatic_function: scene?.dramatic_function || '',
              themes: Array.isArray(scene?.themes) ? scene.themes.join(', ') : (scene?.themes || ''),
              character_ids: Array.isArray(scene?.character_ids) ? scene.character_ids.join(', ') : (scene?.character_ids || ''),
              foreshadows_scene_id: scene?.foreshadows_scene_id || '',
            };
          });
          const map = [
            ['chapters', chapterRows],
            ['scenes', sceneRows],
            ['relationship_entries', payloadScenes.flatMap((entry) => (
              Array.isArray(entry?.relationship_changes)
                ? entry.relationship_changes.map((change) => ({ scene_id: entry.scene_id || '', ...change }))
                : []
            ))],
            ['conflict_entries', (payload?.process_flow?.conflicts || []).map((conflict) => ({
              ...conflict,
              actor_ids: Array.isArray(conflict?.actor_ids) ? conflict.actor_ids.join(', ') : (conflict?.actor_ids || ''),
              escalation_scene_ids: Array.isArray(conflict?.escalation_scene_ids) ? conflict.escalation_scene_ids.join(', ') : (conflict?.escalation_scene_ids || ''),
              resolved_scene_ids: (conflict.resolved_scene_ids || []).join(', '),
              open_thread_scene_ids: (conflict.open_thread_scene_ids || []).join(', '),
            }))],
            ['task_entries', taskList.map((task) => ({
              ...task,
              goal_id: task?.goal?.goal_id || '',
              goal_text: task?.goal?.text || '',
              gm_notes: task?.gm_notes || '',
              quest_type: task?.quest_metadata?.quest_type || '',
              level_min: String(task?.quest_metadata?.level_min ?? ''),
              level_max: String(task?.quest_metadata?.level_max ?? ''),
              estimated_duration_minutes: String(task?.quest_metadata?.estimated_duration_minutes ?? ''),
              tags: [].concat(task?.quest_metadata?.tags || []).join(', '),
              reward_xp: String(task?.quest_metadata?.rewards?.xp ?? ''),
              reward_gold: String(task?.quest_metadata?.rewards?.gold ?? ''),
              assignment_mode: task?.assignment?.mode || 'available',
              unlocks_to: Array.isArray(task?.unlocks_to) ? task.unlocks_to.join(', ') : (task?.unlocks_to || ''),
              prerequisite_mode: task?.prerequisite_mode === 'all' ? 'all' : 'any',
            }))],
            ['approach_entries', taskList.flatMap((task) => (
              (Array.isArray(task?.approaches) ? task.approaches : []).map((approach) => ({
                ...approach,
                approach_id: approach?.approach_id || '',
                task_id: task?.task_id || '',
                label: approach?.label || '',
                visibility: approach?.visibility || 'known',
                outcome_label: approach?.outcome_label || '',
                reveal_when: formatApproachReveal(approach?.reveal_when),
                objective_ids: [].concat(approach?.objective_ids || []).join(', '),
                reward_xp: String(approach?.rewards?.xp ?? ''),
                reward_gold: String(approach?.rewards?.gold ?? ''),
                target_task_id: approach?.target_task_id || '',
                target_scene_id: approach?.target_scene_id || '',
                terminal: approach?.terminal === true || approach?.terminal === 'true' ? 'true' : 'false',
                decision_choice_id: approach?.decision_choice_id || '',
              }))
            ))],
            ['branch_choice_entries', branchChoices.map((choice) => ({
              ...choice,
              decision_id: choice?.decision_id || '',
              source_task_id: choice?.source_task_id || '',
              choice_id: choice?.choice_id || '',
              label: choice?.label || '',
              trigger_type: choice?.trigger?.type || 'player_choice',
              trigger_interaction: choice?.trigger?.interaction || 'other',
              trigger_condition: choice?.trigger?.condition || '',
              trigger_source_id: choice?.trigger?.source_id || '',
              trigger_when: choice?.trigger?.when ? JSON.stringify(choice.trigger.when) : '',
              effect_summary: choice?.effects?.summary || '',
              target_task_id: choice?.target_task_id || '',
              target_scene_id: choice?.target_scene_id || '',
              terminal: choice?.terminal ? 'true' : 'false',
              approach_id: choice?.approach_id || '',
            }))],
            ['branch_actor_effect_entries', branchChoices.flatMap((choice) => (
              Array.isArray(choice?.effects?.actors)
                ? choice.effects.actors.map((effect) => ({
                  choice_id: choice.choice_id || '',
                  ...effect,
                  state_changes: formatStateChanges(effect?.state_changes),
                }))
                : []
            ))],
            ['branch_environment_effect_entries', branchChoices.flatMap((choice) => (
              Array.isArray(choice?.effects?.environment)
                ? choice.effects.environment.map((effect) => ({
                  choice_id: choice.choice_id || '',
                  ...effect,
                  state_changes: formatStateChanges(effect?.state_changes),
                }))
                : []
            ))],
            ['branch_storyline_effect_entries', branchChoices.flatMap((choice) => (
              Array.isArray(choice?.effects?.storyline)
                ? choice.effects.storyline.map((effect) => ({
                  choice_id: choice.choice_id || '',
                  ...effect,
                  follow_up_required: effect?.follow_up_required ? 'true' : 'false',
                  state_changes: formatStateChanges(effect?.state_changes),
                }))
                : []
            ))],
            ['objective_entries', objectiveList.map((objective) => ({
              ...objective,
              approach_id: objectiveApproach.get(objective?.objective_id || '') || '',
              target_aliases: Array.isArray(objective.target_aliases) ? objective.target_aliases.join(', ') : (objective.target_aliases || ''),
              children: Array.isArray(objective?.children) && objective.children.length > 0
                ? JSON.stringify(objective.children)
                : '',
            }))],
            ['institution_entries', savedInstitutions],
            ['actor_entries', payload?.objects?.actors?.generation_specs || []],
            ['dungeon_entries', payload?.objects?.dungeons?.generation_specs || []],
            ['room_entries', payload?.objects?.rooms?.generation_specs || []],
            ['item_entries', payload?.objects?.items?.generation_specs || []],
          ];
          map.forEach(([collection, rows]) => {
            clearCollection(collection);
            const normalizedRows = collection === 'dungeon_entries' || collection === 'room_entries'
              ? dedupeCollectionRows(collection, Array.isArray(rows) ? rows : [])
              : (Array.isArray(rows) ? rows : []);
            if (normalizedRows.length > 0) {
              normalizedRows.forEach((row) => addCollectionRow(collection, row && typeof row === 'object' ? row : {}));
            } else if (collection !== 'approach_entries') {
              addCollectionRow(collection, {});
            }
          });
          refreshObjectEditorLinks();
          renderChapterSceneManager();
        }

        async function createDraft(preserveFields = false, selectedTemplateId = '') {
          if (!draftsSettings.createUrl) {
            setDraftStatus('Draft API unavailable');
            setStorylineLoadState('Cannot create storyline: draft API unavailable.', 'error');
            return;
          }
          try {
            setStorylineLoadState('Creating storyline. Waiting on the server...');
            setDraftStatus('Creating draft…');
            if (!csrfToken) {
              csrfToken = await fetchCsrfToken();
            }
            const params = new URLSearchParams(window.location.search);
            const queryTemplateId = selectedTemplateId || (params.get('template_id') || '').trim();
            const response = await fetch(draftsSettings.createUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
              },
              body: JSON.stringify({
                template_id: queryTemplateId,
              }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              throw new Error(payload?.error?.code || `create_${response.status}`);
            }
            const draft = payload?.data || {};
            const resumedExisting = draft.resumed_existing === true;
            if (preserveFields && resumedExisting && draftDirty
              && !window.confirm('A draft is already in progress. Open it and discard the unsaved changes currently on this page?')) {
              setDraftStatus('Existing draft not opened; your unsaved changes remain on this page.');
              setStorylineLoadState('Existing draft not opened.', 'idle');
              return;
            }
            draftId = String(draft.draft_id || '');
            draftRevision = Number(draft.revision || 0);
            viewedRevision = null;
            draftCanEdit = draft.can_edit !== false;
            draftIsOwner = draft.is_owner === true;
            draftLifecycle = String(draft.status || '');
            draftTemplateId = String(draft.published_template_id || draft.source_template_id || '');
            draftDirty = preserveFields && !resumedExisting;
            applyDraftOwnershipState();
            updateDraftUrl();
            refreshStorylineImagePanel();
            if (resumedExisting || (!preserveFields && queryTemplateId !== '')) {
              hydrateFromPayload(draft.payload || {});
            }
            refreshPreview();
            setDraftStatus(`Draft ${draftId.slice(0, 8)} ready (rev ${draftRevision})`);
            await refreshDraftPicker();
            await refreshRevisionPicker();
            initAssistant();
            setStorylineLoadState('Storyline loaded.', 'ready');
            return { resumedExisting };
          } catch (error) {
            setDraftStatus(`Draft create failed: ${error.message}`);
            setStorylineLoadState(`Storyline creation failed: ${error.message}`, 'error');
          }
        }

        async function loadDraftById(existingDraftId, requestedRevision = null) {
          const loadUrl = resolveDraftUrl(draftsSettings.loadUrlTemplate, existingDraftId);
          if (!loadUrl) {
            setDraftStatus('Draft load URL unavailable');
            setStorylineLoadState('Cannot load storyline: draft load URL unavailable.', 'error');
            return;
          }
          try {
            setStorylineLoadState('Loading storyline data. Waiting on the server...');
            setDraftStatus('Loading draft…');
            const response = await fetch(loadUrl, { credentials: 'same-origin', cache: 'no-store' });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              throw new Error(payload?.error?.code || `load_${response.status}`);
            }
            const draft = payload?.data || {};
            draftId = String(draft.draft_id || existingDraftId);
            draftRevision = Number(draft.revision || 0);
            viewedRevision = null;
            draftCanEdit = draft.can_edit === true;
            draftIsOwner = draft.is_owner === true;
            draftLifecycle = String(draft.status || '');
            draftTemplateId = String(draft.published_template_id || draft.source_template_id || '');
            draftDirty = false;
            applyDraftOwnershipState();
            updateDraftUrl();
            refreshStorylineImagePanel();
            setStorylineLoadState('Rendering storyline data...');
            hydrateFromPayload(draft.payload || {});
            renderCurrentState(draft.current_state, storylineStatusElements);
            renderDraftValidationSnapshot(draft.current_state);
            refreshPreview();
            const redirected = String(draft.redirected_from_draft_id || '');
            setDraftStatus(redirected
              ? `Recovered retired draft ${redirected.slice(0, 8)} as active draft ${draftId.slice(0, 8)} (rev ${draftRevision}).`
              : (draftCanEdit
                ? `Loaded shared draft ${draftId.slice(0, 8)} (rev ${draftRevision}); last updated by ${draft.updated_by_name || 'unknown editor'}.`
                : `Viewing ${draftLifecycle} snapshot ${draftId.slice(0, 8)} (rev ${draftRevision}).`));
            if (draftCanEdit) {
              initAssistant();
            } else {
              setAssistantStatus('This snapshot is read-only. Open its working draft to edit or use the GM.');
            }
            setStorylineLoadState('Loading storyline revision history...');
            await refreshRevisionPicker();
            if (requestedRevision !== null && Number(requestedRevision) !== draftRevision) {
              await loadDraftRevision(Number(requestedRevision));
            } else {
              setStorylineLoadState('Storyline loaded.', 'ready');
            }
          } catch (error) {
            setDraftStatus(`Draft load failed: ${error.message}`);
            setStorylineLoadState(`Storyline load failed: ${error.message}`, 'error');
          }
        }

        async function loadDraftRevision(revision) {
          const template = draftsSettings.revisionUrlTemplate || '';
          const revisionUrl = resolveDraftUrl(template, draftId).replace('{revision}', encodeURIComponent(String(revision)));
          if (!revisionUrl) {
            setDraftStatus('Draft revision URL unavailable');
            setStorylineLoadState('Cannot load storyline revision: revision URL unavailable.', 'error');
            return;
          }
          try {
            setStorylineLoadState(`Loading storyline revision ${revision}. Waiting on the server...`);
            setDraftStatus(`Loading revision ${revision}…`);
            const response = await fetch(revisionUrl, { credentials: 'same-origin' });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              throw new Error(payload?.error?.code || `revision_${response.status}`);
            }
            const draft = payload?.data || {};
            draftRevision = Number(draft.revision || revision);
            viewedRevision = draftRevision;
            draftCanEdit = false;
            draftIsOwner = draft.is_owner === true;
            draftCurrentRevision = Number(draft.current_revision || draft.revision);
            draftLifecycle = String(draft.status || '');
            draftTemplateId = String(draft.published_template_id || draft.source_template_id || '');
            draftDirty = false;
            hydrateFromPayload(draft.payload || {});
            refreshPreview();
            applyDraftOwnershipState();
            updateDraftUrl();
            if (draftRevisionPicker) {
              draftRevisionPicker.value = String(draftRevision);
            }
            setDraftStatus(`Viewing immutable revision ${draftRevision}. Restore it as a new revision without changing the saved history.`);
            setAssistantStatus('Historical revisions are read-only. Return to the current revision to use the GM.');
            setStorylineLoadState(`Storyline revision ${revision} loaded.`, 'ready');
          } catch (error) {
            setDraftStatus(`Draft revision load failed: ${error.message}`);
            setStorylineLoadState(`Storyline revision load failed: ${error.message}`, 'error');
          }
        }

        async function saveDraft() {
          if (!draftId) {
            const created = await createDraft(true);
            if (!draftId) {
              throw new Error('storyline_draft_create_failed');
            }
            if (created?.resumedExisting) {
              return;
            }
          }
          if (!draftCanEdit) {
            if (viewedRevision !== null && draftLifecycle === 'editing') {
              draftRevision = draftCurrentRevision;
            } else if (draftLifecycle === 'published' && draftTemplateId) {
              await createDraft(false, draftTemplateId);
              return;
            } else {
              throw new Error('storyline_draft_not_editable');
            }
          }
          const saveUrl = resolveDraftUrl(draftsSettings.saveUrlTemplate, draftId);
          if (!saveUrl) {
            setDraftStatus('Draft save URL unavailable');
            throw new Error('storyline_draft_save_url_unavailable');
          }
          try {
            setDraftStatus('Saving draft…');
            if (!csrfToken) {
              csrfToken = await fetchCsrfToken();
            }
            const response = await fetch(saveUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
              },
              body: JSON.stringify({
                expected_revision: draftRevision,
                payload: buildBlueprint(),
              }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              const error = new Error(payload?.error?.message || payload?.error?.code || `save_${response.status}`);
              error.findings = payload?.error?.findings;
              throw error;
            }
            const draft = payload?.data || {};
            draftRevision = Number(draft.revision || draftRevision);
            viewedRevision = null;
            draftCanEdit = true;
            draftIsOwner = draft.is_owner === true;
            draftLifecycle = String(draft.status || '');
            draftDirty = false;
            // The saved payload carries the institution IDs the server derived.
            hydrateFromPayload(draft.payload);
            if (draft.current_state && typeof draft.current_state === 'object') {
              renderCurrentState(draft.current_state, storylineStatusElements);
              renderDraftValidationSnapshot(draft.current_state);
            }
            applyDraftOwnershipState();
            updateDraftUrl();
            setDraftStatus(`Saved draft ${draftId.slice(0, 8)} (rev ${draftRevision})`);
            await refreshDraftPicker();
            await refreshRevisionPicker();
          } catch (error) {
            setDraftStatus(`Draft save failed: ${error.message}`);
            throw error;
          }
        }

        function applyDraftOwnershipState() {
            if (draftSaveBtn) {
              draftSaveBtn.textContent = draftCanEdit || !draftId
                ? 'Save draft'
                : (viewedRevision !== null && draftLifecycle === 'editing' ? 'Restore as New Revision' : 'Open Working Draft');
              draftSaveBtn.disabled = draftLifecycle === 'archived';
            }
            if (assistantSend) {
              assistantSend.disabled = !draftCanEdit || assistantBusy;
            }
            if (publishBtn) {
              publishBtn.disabled = !draftCanEdit;
            }
            if (validateBtn) {
              validateBtn.disabled = !draftCanEdit;
            }
            if (draftDeleteBtn) {
              draftDeleteBtn.disabled = !draftIsOwner || !draftId;
            }
            if (assistantBusy) {
              setAssistantBusy(true);
            }
            updateWarningAvailability();
            refreshIdentityActionAvailability();
          }

        async function refreshDraftPicker() {
            if (!draftPicker || !draftsSettings.listUrl) {
              return;
            }
            const response = await fetch(draftsSettings.listUrl, { credentials: 'same-origin' });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              throw new Error(payload?.error?.code || `draft_list_${response.status}`);
            }
            const drafts = Array.isArray(payload?.data) ? payload.data : [];
            draftLibrary = new Map(drafts
              .filter((draft) => draft.selector_type === 'draft' && draft.draft_id)
              .map((draft) => [String(draft.draft_id), draft]));
            if (draftCountEl) {
              draftCountEl.textContent = `${drafts.length} ${drafts.length === 1 ? 'storyline' : 'storylines'}`;
            }
            draftPicker.replaceChildren(new Option('Load a storyline…', ''));
            drafts.forEach((draft) => {
              const selectorType = draft.selector_type || 'draft';
              if (selectorType === 'template') {
                const option = new Option(`${draft.title || 'Untitled'} · Published`, `template:${draft.template_id || ''}`);
                draftPicker.appendChild(option);
                return;
              }
              const updater = `Updated by ${draft.updated_by_name || 'unknown editor'}`;
              const source = draftLibrary.get(String(draft.source_draft_id || ''));
              const lineage = source
                ? ` · derived from ${source.title || 'Untitled'}`
                : '';
              const option = new Option(`${draft.title || 'Untitled'} · Active draft · ${updater}${lineage}`, `draft:${String(draft.draft_id || '')}`);
              option.selected = String(draft.draft_id || '') === draftId;
              draftPicker.appendChild(option);
            });
        }

        async function refreshRevisionPicker() {
            if (!draftRevisionPicker) {
              return;
            }
            draftRevisionPicker.replaceChildren(new Option('Current draft', ''));
            draftRevisionPicker.disabled = true;
            if (!draftId || !draftsSettings.revisionsUrlTemplate) {
              return;
            }
            const revisionsUrl = resolveDraftUrl(draftsSettings.revisionsUrlTemplate, draftId);
            const response = await fetch(revisionsUrl, { credentials: 'same-origin' });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              throw new Error(payload?.error?.code || `revision_list_${response.status}`);
            }
            const revisions = Array.isArray(payload?.data) ? payload.data : [];
            const current = revisions.find((revision) => revision.is_current);
            draftRevisionPicker.options[0].textContent = `Active draft · save ${Number(current?.revision || draftRevision || 0)} · ${current?.updated_by_name || 'unknown editor'}`;
            draftRevisionPicker.value = viewedRevision === null ? '' : String(viewedRevision);
        }

        async function deleteCurrentDraft() {
          if (!draftId || !draftIsOwner || !draftsSettings.deleteUrlTemplate) {
            return;
          }
          if (!window.confirm('Permanently delete this active draft? Published canonical storylines are not deleted.')) {
            return;
          }
          if (!csrfToken) {
            csrfToken = await fetchCsrfToken();
          }
          setDraftStatus('Deleting draft…');
          const deleteUrl = resolveDraftUrl(draftsSettings.deleteUrlTemplate, draftId);
          const response = await fetch(deleteUrl, {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
              'X-CSRF-Token': csrfToken,
            },
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            setDraftStatus(`Draft delete failed: ${payload?.error?.code || `delete_${response.status}`}`);
            return;
          }
          const url = new URL(window.location.href);
          url.searchParams.delete('draft_id');
          url.searchParams.delete('revision');
          window.location.assign(url);
        }

        async function validateTemplateDraft() {
          if (!publishSettings.validateUrlTemplate) {
            setPublishStatus('Draft validation API unavailable');
            return null;
          }
          try {
            await saveDraft();
            const validateUrl = resolveDraftUrl(publishSettings.validateUrlTemplate, draftId);
            if (!validateUrl) {
              setPublishStatus('Validation URL unavailable');
              return null;
            }
            setPublishStatus('Validating storyline draft…');
            if (!csrfToken) {
              csrfToken = await fetchCsrfToken();
            }
            const response = await fetch(validateUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
              },
              body: JSON.stringify({
                expected_revision: draftRevision,
              }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              const error = new Error(payload?.error?.message || payload?.error?.code || `validate_${response.status}`);
              error.findings = Array.isArray(payload?.error?.findings) ? payload.error.findings : [];
              throw error;
            }
            const validation = payload?.data || {};
            renderValidationResult(validation);
            await renderNarrativeAnalysis(validation.analysis);
            if (validation.valid) {
              setPublishStatus('Validation passed. Review the storyline, then publish when ready.');
            } else {
              setPublishStatus(`Validation failed with ${Number(validation.error_count || 0)} contract error(s).`);
            }
            return validation;
          } catch (error) {
            const errors = Array.isArray(error.findings)
              ? error.findings.map((finding) => String(finding.message || finding.code || '').trim()).filter(Boolean)
              : [];
            const failureMessage = String(error?.message || 'unknown error');
            const failureErrors = errors.length ? errors : [failureMessage];
            renderValidationResult({
              error_count: failureErrors.length,
              warning_count: 0,
              stages: [{ stage: 'draft_save', valid: false, error_count: failureErrors.length, errors: failureErrors }],
              findings: Array.isArray(error.findings) ? error.findings : [],
            });
            setPublishStatus(`Validation could not complete: ${formatPublicationFailureMessage(failureMessage, error.findings)}`, 'error');
            renderCurrentState(null, storylineStatusElements);
            return null;
          }
        }

        async function publishTemplate() {
          if (!publishSettings.publishUrlTemplate) {
            setPublishStatus('Template publish API unavailable', 'error');
            return;
          }
          setPublishBusy(true);
          setPublishStatus(`Publishing revision ${draftRevision}: saving, validating, and creating the canonical storyline…`, 'working');
          try {
            const validation = await validateTemplateDraft();
            if (validation === null) {
              return;
            }
            if (!validation?.valid) {
              setPublishStatus(
                `Publication stopped: validation found ${Number(validation?.error_count || 0)} error(s). Review the details above.`,
                'error',
              );
              return;
            }
            const publishUrl = resolveDraftUrl(publishSettings.publishUrlTemplate, draftId);
            if (!publishUrl) {
              setPublishStatus('Publish URL unavailable', 'error');
              return;
            }
            setPublishStatus('Validation passed. Publishing the canonical storyline and recording final signoff…', 'working');
            if (!csrfToken) {
              csrfToken = await fetchCsrfToken();
            }
            const response = await fetch(publishUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
              },
              body: JSON.stringify({
                expected_revision: draftRevision,
              }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              const error = new Error(payload?.error?.message || payload?.error?.code || `publish_${response.status}`);
              error.findings = Array.isArray(payload?.error?.findings) ? payload.error.findings : [];
              throw error;
            }
            const templateId = payload?.data?.template_id || 'unknown';
            const receipt = payload?.data?.publication_receipt || {};
            draftTemplateId = templateId;
            await loadDraftById(draftId);
            setDraftStatus(`Published storyline ${templateId}; final signoff recorded for revision ${Number(receipt.draft_revision || draftRevision)}.`);
            setPublishStatus(`Published ${templateId}. Final signoff recorded for revision ${Number(receipt.draft_revision || draftRevision)}.`, 'success');
          } catch (error) {
            const failureText = formatPublicationFailureMessage(error.message, error.findings);
            const failureErrors = Array.isArray(error.findings) && error.findings.length
              ? error.findings.map((finding) => String(finding.message || finding.code || '').trim()).filter(Boolean)
              : [String(error.message || 'Publication failed.')];
            renderValidationResult({
              error_count: failureErrors.length,
              warning_count: 0,
              stages: [{ stage: 'draft_save', valid: false, error_count: failureErrors.length, errors: failureErrors }],
              findings: Array.isArray(error.findings) ? error.findings : [],
            });
            setPublishStatus(`Publication failed: ${failureText}`, 'error');
          } finally {
            setPublishBusy(false);
          }
        }

        // Conversation entries are rendered by the client every editor's
        // agent shares (EditorGmChatClient.js).
        function pushAssistantLog(kind, text) {
          if (text) {
            appendEditorGmMessage(assistantLog, kind, text);
          }
        }

        // The Storyline GM does not change sites or rooms: it hands the
        // author the shortcut into the editor whose GM does.
        function pushAssistantEditorShortcut(result) {
          const route = String(result?.route || '').trim();
          if (!assistantLog || !route || !['dungeon', 'room', 'world'].includes(result?.kind)) {
            return;
          }
          const editorName = result.kind === 'world'
            ? 'World Editor'
            : (result.kind === 'dungeon' ? 'District Editor' : 'Room Editor');
          const item = document.createElement('li');
          item.className = editorGmMessageClass('assistant');
          const link = document.createElement('a');
          link.href = route;
          link.target = '_blank';
          link.rel = 'noopener';
          link.className = 'btn btn-secondary btn-sm';
          link.textContent = result.kind === 'world'
            ? 'Open the World Editor to select a district'
            : (result.id ? `Open ${result.id} in the ${editorName}` : `Open the ${editorName}`);
          const note = document.createElement('span');
          note.textContent = result.kind === 'world'
            ? ' Select an unused R10 cell; creating it will bind the new district to this storyline and open the District Editor.'
            : ` Its GM does this work. Site shortcuts are under Districts & Room Placements in the process steps.`;
          item.append(link, note);
          assistantLog.appendChild(item);
          assistantLog.scrollTop = assistantLog.scrollHeight;
          const shortcut = result.id && storylineStepTabs
            ? Array.from(storylineStepTabs.querySelectorAll('a')).find((candidate) => candidate.dataset.editorShortcut === `${result.kind}:${result.id}`)
            : null;
          if (shortcut) {
            shortcut.style.fontWeight = '700';
            shortcut.scrollIntoView({ block: 'nearest' });
          }
        }

        function pushAssistantToolCalls(toolCalls) {
          renderEditorGmToolCalls(assistantLog, toolCalls);
        }

        function pushAssistantNextSteps(nextSteps) {
          appendEditorGmNextSteps(assistantLog, nextSteps);
        }

        function formatAssistantFinding(finding) {
          const simplify = (raw) => {
            const text = String(raw || '').trim();
            if (!text) {
              return '';
            }
            let readable = text;
            Object.entries(objectLabels.dungeon || {}).forEach(([districtId, districtName]) => {
              if (districtId && districtName) {
                readable = readable.split(districtId).join(String(districtName));
              }
            });
            if (readable.startsWith('[DCV_NAV_CONNECTOR_SOURCE_INVALID]')) {
              return 'A progression connector points to an unknown source actor. Link it to an authored quest giver/contact.';
            }
            if (readable.startsWith('[entity_type_contracts:item]')) {
              return 'An item reference is not linked to the canonical item registry. Re-link it in Items Framework.';
            }
            if (/missing its trigger source|names no objective as its trigger source|has no objective set as its trigger/iu.test(readable)) {
              const choices = Array.isArray(currentStorylinePayload?.process_flow?.branch_choices)
                ? currentStorylinePayload.process_flow.branch_choices
                : [];
              const quotedLabel = (readable.match(/Choice "([^"]+)"/iu) || [])[1] || '';
              const choice = choices.find((entry) => (
                readable.includes(String(entry?.choice_id || ''))
                || readable.includes(String(entry?.decision_id || ''))
                || (quotedLabel !== '' && String(entry?.label || '') === quotedLabel)
              )) || (choices.length === 1 ? choices[0] : null);
              const task = (Array.isArray(currentStorylinePayload?.process_flow?.tasks)
                ? currentStorylinePayload.process_flow.tasks
                : []).find((entry) => String(entry?.task_id || '') === String(choice?.source_task_id || ''));
              const objectiveId = String(task?.approaches?.find((entry) => (
                String(entry?.approach_id || '') === String(choice?.approach_id || '')
              ))?.objective_ids?.[0] || '');
              const objective = (Array.isArray(currentStorylinePayload?.process_flow?.objectives)
                ? currentStorylinePayload.process_flow.objectives
                : []).find((entry) => String(entry?.objective_id || '') === objectiveId);
              const choiceLabel = choice?.label || 'This choice';
              const objectiveLabel = String(objective?.description || '')
                .trim().replace(/[.!?]+$/u, '')
                || (objectiveId ? humanizeOutlineLabel(objectiveId, 'objective') : '');
              return objectiveLabel
                ? `Choice "${choiceLabel}" is missing the objective that completes it. Next action: set its trigger source to objective "${objectiveLabel}".`
                : `Choice "${choiceLabel}" is missing the objective that completes it. Next action: choose an objective from its task and set it as the trigger source.`;
            }
            return readable
              .replace(/^\[[A-Z0-9_:-]+\]\s*/u, '')
              .replace(/progression_connectors\[\d+\]/gu, 'progression connector')
              .replace(/asset_references\[\d+\]/gu, 'reference');
          };
          if (typeof finding === 'string') {
            return simplify(finding);
          }
          if (!finding || typeof finding !== 'object') {
            return '';
          }
          const code = String(finding.code || '');
          if (code === 'quest_metadata_default_used' || code === 'quest_metadata_invalid') {
            const taskId = String(finding.task_id || finding.entity_id || finding.object_ref?.id || '').trim();
            const task = (Array.isArray(drupalSettings?.gmStoryline?.tasks)
              ? drupalSettings.gmStoryline.tasks
              : []).find((row) => String(row?.task_id || '') === taskId);
            const taskName = task?.goal?.text
              || task?.name
              || task?.goal_text
              || (taskId ? humanizeOutlineLabel(taskId, 'Task') : 'This task');
            return `Task "${taskName}" needs quest metadata. Set quest type module_story, a level range, duration, rewards, prerequisites, and story impact as applicable. Use quest_defaults for shared values or task.quest_metadata for this task only.`;
          }
          if (code === 'linked_quest_pin_unavailable') {
            return `${plainValidationMessage(finding.message, finding)} Options: save and validate the draft so the storyline owns the quest, ask the GM to replace the stale quest link with the current task quest, or skip this finding.`;
          }
          if (code === 'storyline_objective_placement_invalid' || code === 'scene_location_missing') {
            const rawMessage = String(finding.message || '').trim();
            const unboundScene = code === 'scene_location_missing'
              || /unbound scene|not linked to a district/i.test(rawMessage);
            const linkedIds = (Array.isArray(currentStorylinePayload?.objects?.dungeons?.generation_specs)
              ? currentStorylinePayload.objects.dungeons.generation_specs
              : []).map((row) => String(row?.dungeon_id || '').trim()).filter(Boolean);
            const linkedNames = linkedIds.map((id) => String(objectLabels.dungeon?.[id] || '').trim()).filter(Boolean);
            const districtNames = [...new Set([
              ...linkedNames,
              ...Object.values(objectLabels.dungeon || {}).map((name) => String(name || '').trim()).filter(Boolean),
            ])].slice(0, 4);
            const districtText = linkedNames.length === 1
              ? ` This storyline already uses "${linkedNames[0]}". Link the scene to that district.`
              : districtNames.length
                ? ` Suggested existing districts: ${districtNames.join(', ')}.`
                : ' No districts are available yet; create one in the World Editor.';
            if (unboundScene) {
              const sceneId = String(finding.scene_id || '').trim();
              const sceneName = sceneId
                ? (() => {
                    const scene = (Array.isArray(drupalSettings?.gmStoryline?.scenes)
                      ? drupalSettings.gmStoryline.scenes
                      : []).find((row) => String(row?.scene_id || '') === sceneId);
                    return scene?.title || scene?.name || humanizeOutlineLabel(sceneId, 'Unbound Scene');
                  })()
                : 'Unbound scene';
              return `Scene "${sceneName}" needs a district.${districtText} Next action: ask the GM to link it, or create a district in the World Editor.`;
            }
            const objectiveId = String(finding.entity_id || (rawMessage.match(/Objective '([^']+)'/u) || [])[1] || '').trim();
            const objectiveName = objectiveId ? humanizeOutlineLabel(objectiveId, 'Objective') : 'This objective';
            let detail = simplify(rawMessage);
            if (objectiveId) {
              detail = detail.split(objectiveId).join(objectiveName);
            }
            if (!detail) {
              detail = `Objective "${objectiveName}" has no resolvable placement target.`;
            }
            let options = 'pick an existing room or district, create a new district or room, or skip this finding';
            if (/has no location target/i.test(rawMessage)) {
              options = 'pick an existing room or district, create a new district or room, or mark the task non-spatial with "spatial": false';
            }
            else if (/already names/i.test(rawMessage)) {
              options = 'apply the deterministic placement fix to copy that target into the missing location field, choose a different location, or skip this finding';
            }
            else if (/no actor target|targets actor '|\bActor '/i.test(rawMessage)) {
              options = 'pick an existing actor, create a new actor, or skip this finding';
            }
            else if (/no item target|targets item '|\bItem '/i.test(rawMessage)) {
              options = 'pick an existing item, create a new item, or skip this finding';
            }
            else if (/no location, actor, or item placement|non-spatial/i.test(rawMessage)) {
              options = 'mark the task non-spatial with "spatial": false, add a room or actor placement, or skip this finding';
            }
            else if (/has no placed seat/i.test(rawMessage)) {
              options = 'place the institution seat in a reachable room, choose a different institution, or skip this finding';
            }
            else if (/Composite child|evaluable composite children/i.test(rawMessage)) {
              options = 'fix the child objective placement first, or skip this finding';
            }
            const existing = /no actor target|targets actor '|\bActor '/i.test(rawMessage) || /no item target|targets item '|\bItem '/i.test(rawMessage)
              ? ''
              : districtText;
            return `${detail}${existing} Options: ${options}.`;
          }
          return simplify(finding.message || finding.code || finding.path || '');
        }

        function isImageGenerationFinding(entry) {
          const finding = entry?.finding || {};
          const message = String(entry?.message || '').toLowerCase();
          const code = String(finding?.code || '').toLowerCase();
          const route = String(finding?.route || '').toLowerCase();
          return code === 'generated_image_missing'
            || route === 'image_editor'
            || message.includes('generated image')
            || message.includes('visual coverage');
        }

        function collectValidationMessages(validation, severity) {
          return collectValidationSeverityEntries(validation, severity, formatAssistantFinding, isImageGenerationFinding)
            .map((entry) => entry.message);
        }

        function renderAssistantQuestionWorklist(contextSnapshot) {
          if (!assistantLog || !contextSnapshot) {
            return;
          }
          assistantLog.querySelectorAll('[data-gm-question-worklist]').forEach((node) => node.remove());
          const state = contextSnapshot?.current_state || {};
          const validation = contextSnapshot?.validation_summary || {};
          const plan = assistantWorklistPlan(state, validation, formatAssistantFinding, isImageGenerationFinding);
          const creativeSeen = new Set();
          const creative = [...plan.creative].sort((left, right) => {
            const leftRaw = /draft-[0-9a-f-]+-(?:scene|task|objective|choice|decision)-/iu.test(String(left?.message || ''));
            const rightRaw = /draft-[0-9a-f-]+-(?:scene|task|objective|choice|decision)-/iu.test(String(right?.message || ''));
            return Number(leftRaw) - Number(rightRaw);
          }).filter((entry) => {
            const code = String(entry?.code || '').trim();
            const entityId = String(entry?.entity_id || '').trim();
            const message = String(entry?.message || '').trim();
            let key = code !== '' && entityId !== '' ? `${code}:${entityId}` : message;
            if (/Scene .+ not linked to a district|Scene .+ needs a district/iu.test(message)) {
              const rawScene = (message.match(/Scene ["']([^"']+)["']/iu) || [])[1] || '';
              const scene = (Array.isArray(currentStorylinePayload?.process_flow?.scenes)
                ? currentStorylinePayload.process_flow.scenes
                : []).find((row) => (
                  rawScene === String(row?.scene_id || '')
                  || rawScene === String(row?.title || row?.name || '')
                ));
              const sceneName = scene?.title || scene?.name || rawScene;
              key = `scene-location:${String(sceneName).trim().toLowerCase()}`;
            }
            if (!key || creativeSeen.has(key)) return false;
            creativeSeen.add(key);
            return true;
          });
          const missing = plan.missing;
          const errorEntries = plan.systemErrors;
          const warningEntries = plan.systemWarnings;
          const errors = errorEntries.map((entry) => entry.message);
          const warnings = warningEntries.map((entry) => entry.message);
          const creativeTexts = creative.map((entry) => creativeActionItemText(entry));
          if (missing.length === 0 && creative.length === 0 && errors.length === 0 && warnings.length === 0 && !plan.current) {
            return;
          }
          const item = document.createElement('li');
          item.className = 'gm-storyline-wizard__assistant-item gm-storyline-wizard__assistant-item--assistant gm-storyline-wizard__assistant-question-worklist';
          item.dataset.gmQuestionWorklist = 'true';

          const firstCreative = creative[0] || null;
          const creativePrompt = (entry) => {
            if (entry?.is_image) {
              return Drupal.t(
                'Creative direction needed for storyline image. Provide art direction (subject, style, mood), or say "use default art direction" to auto-generate.'
              );
            }
            return Drupal.t('Needs your input: @message', {'@message': creativeActionItemText(entry)});
          };
          let current = String(plan.current || '').replace(/^(?:Validation finding|Validation warning):\s*/u, '');
          if (current === 'How should I address the next validation error shown in the worklist?') {
            if (errors.length > 0) {
              current = Drupal.t(
                'Validation finding: @message Options: ask the GM to fix this finding now, skip to the next finding, or switch focus to warnings.',
                {'@message': errors[0]},
              );
            }
            else if (firstCreative) {
              current = creativePrompt(firstCreative);
            }
          }
          if (current === 'How should I handle the next validation warning shown in the worklist?') {
            if (warnings.length > 0) {
              if (warnings[0].toLowerCase().includes('generated image') || warnings[0].toLowerCase().includes('visual coverage')) {
                current = Drupal.t(
                  'Creative direction needed for storyline image. Provide art direction (subject, style, mood), or say "use default art direction" to auto-generate.'
                );
              }
              else {
                current = Drupal.t(
                  'Validation warning: @message Options: ask the GM to fix this warning, accept it under Review warnings, or continue story changes.',
                  {'@message': warnings[0]},
                );
              }
            }
            else if (firstCreative) {
              current = creativePrompt(firstCreative);
            }
          }
          if (!current && firstCreative) {
            current = creativePrompt(firstCreative);
          }
          if (current) {
            const question = document.createElement('p');
            const label = document.createElement('strong');
            const creativeLead = current.startsWith('Needs your input:') || current.startsWith('Creative direction needed');
            label.textContent = current.startsWith('Validation finding:') || current.startsWith('Validation warning:')
              ? Drupal.t('Next validation item')
              : (creativeLead ? Drupal.t('Needs your input') : Drupal.t('Current question'));
            const displayCurrent = current.replace(/^(?:Validation finding|Validation warning):\s*/u, '');
            question.append(label, document.createElement('br'), document.createTextNode(plainTextFromEncoded(displayCurrent)));
            item.appendChild(question);
            let currentGuidance = '';
            const matchingEntry = (entries) => entries.find((entry) => {
              const text = String(entry?.message || '').trim();
              return text !== '' && (current === text || current.includes(text) || text.includes(current));
            });
            if (current.startsWith('Validation finding:')) {
              const entry = matchingEntry(errorEntries) || errorEntries[0];
              if (entry) {
                currentGuidance = validationGuidanceForFinding(entry.finding, entry.message);
              }
            }
            else if (current.startsWith('Validation warning:')) {
              const entry = matchingEntry(warningEntries) || warningEntries[0];
              if (entry) {
                currentGuidance = validationGuidanceForFinding(entry.finding, entry.message);
              }
            }
            else if (creativeLead && firstCreative) {
              const creativeMatch = creative.find((entry) => {
                const text = creativeActionItemText(entry);
                return text !== '' && (current === text || current.includes(text) || text.includes(current));
              }) || firstCreative;
              currentGuidance = validationGuidanceForFinding(creativeMatch, creativeActionItemText(creativeMatch));
            }
            else {
              currentGuidance = validationGuidanceForLabel(current);
            }
            if (currentGuidance) {
              const guidance = document.createElement('p');
              guidance.className = 'gm-storyline-wizard__assistant-guidance';
              guidance.textContent = currentGuidance;
              item.appendChild(guidance);
            }
          }
          const supplementalCreative = creative.map((entry, index) => ({
            entry,
            value: creativeTexts[index],
          })).filter(({ value }) => {
            if (!value) return false;
            if (!current) return true;
            return value !== current && !current.includes(value) && !value.includes(current);
          });
          if (supplementalCreative.length > 0) {
            const needsInput = document.createElement('div');
            needsInput.className = 'gm-storyline-wizard__assistant-needs-input';
            needsInput.dataset.creativePrompts = String(supplementalCreative.length);
            const heading = document.createElement('strong');
            heading.textContent = Drupal.t('Other input needed (@count)', {'@count': supplementalCreative.length});
            const list = document.createElement('ul');
            list.className = 'gm-storyline-wizard__assistant-input-list';
            supplementalCreative.forEach(({ value, entry }) => {
              const line = document.createElement('li');
              line.textContent = value;
              if (entry?.route) {
                line.dataset.route = entry.route;
              }
              const entryGuidance = validationGuidanceForFinding(entry, value);
              if (entryGuidance) {
                const guidanceNote = document.createElement('p');
                guidanceNote.className = 'gm-storyline-wizard__assistant-guidance';
                guidanceNote.textContent = entryGuidance;
                line.appendChild(guidanceNote);
              }
              if (entry?.is_image) {
                const target = imageGenerationTargetForEntry(entry);
                const generate = document.createElement('button');
                generate.type = 'button';
                generate.className = 'btn btn-secondary btn-sm';
                generate.textContent = Drupal.t('Generate image');
                const status = document.createElement('small');
                status.className = 'editor-page__linked-status';
                status.style.display = 'block';
                status.style.marginTop = '0.25rem';
                const unavailableReason = !draftCanEdit
                  ? Drupal.t('Open an editable draft to generate this image.')
                  : (!target || !resolveStorylineImageUrl(target))
                    ? Drupal.t('Image target unavailable for this entry.')
                    : '';
                generate.disabled = Boolean(unavailableReason);
                if (unavailableReason) {
                  generate.title = unavailableReason;
                  status.textContent = unavailableReason;
                }
                generate.addEventListener('click', async () => {
                  if (!target) {
                    status.textContent = Drupal.t('Image target unavailable for this entry.');
                    return;
                  }
                  generate.disabled = true;
                  generate.textContent = Drupal.t('Generating image…');
                  status.textContent = Drupal.t('Waiting on image provider and server generation…');
                  try {
                    await generateStorylineTargetImage(target);
                    status.textContent = Drupal.t('Image generated for @kind:@id.', {
                      '@kind': target.kind,
                      '@id': target.objectId,
                    });
                    setDraftStatus(`Generated image for ${target.kind}:${target.objectId}.`);
                    lastDraftStatusRefreshAt = 0;
                    await refreshCurrentDraftState();
                  } catch (error) {
                    status.textContent = Drupal.t('Image generation failed: @message', {
                      '@message': String(error?.message || 'unknown error'),
                    });
                  } finally {
                    generate.disabled = Boolean(unavailableReason);
                    generate.textContent = Drupal.t('Generate image');
                  }
                });
                line.append(document.createTextNode(' '), generate, status);
              }
              list.appendChild(line);
            });
            needsInput.append(heading, list);
            item.appendChild(needsInput);
          }
          if (missing[0] === 'At least one district binding') {
            const source = wizard.querySelector('[data-storyline-world-link] a');
            if (source?.href) {
              const url = new URL(source.href, window.location.href);
              if (draftId) {
                url.searchParams.set('storyline_draft_id', draftId);
              }
              const link = document.createElement('a');
              link.href = url.toString();
              link.className = 'btn btn-primary btn-sm';
              link.textContent = Drupal.t('Open World Editor to select a district');
              item.appendChild(link);
            }
          }

          const remaining = document.createElement('details');
          remaining.className = 'gm-storyline-wizard__assistant-question-remaining';
          const summary = document.createElement('summary');
          summary.textContent = Drupal.t(
            'Remaining work: @content minimum-content items, @creative creative prompts, @errors errors, @warnings warnings',
            {
              '@content': missing.length,
              '@creative': creativeTexts.length,
              '@errors': errors.length,
              '@warnings': warnings.length,
            },
          );
          remaining.appendChild(summary);

          const addSection = (title, values, guidanceFor) => {
            if (values.length === 0) {
              return;
            }
            const section = document.createElement('div');
            const heading = document.createElement('strong');
            heading.textContent = Drupal.t(title);
            const list = document.createElement('ol');
            values.forEach((value, index) => {
              const line = document.createElement('li');
              line.textContent = value;
              const guidanceText = typeof guidanceFor === 'function' ? guidanceFor(index, value) : '';
              if (guidanceText) {
                const guidanceNote = document.createElement('p');
                guidanceNote.className = 'gm-storyline-wizard__assistant-guidance';
                guidanceNote.textContent = guidanceText;
                line.appendChild(guidanceNote);
              }
              list.appendChild(line);
            });
            section.append(heading, list);
            remaining.appendChild(section);
          };

          addSection(`Minimum content still needed (${missing.length})`, missing, (index, value) => validationGuidanceForLabel(value));
          addSection(`Needs your input (${creativeTexts.length})`, creativeTexts, (index, value) => validationGuidanceForFinding(creative[index], value));
          addSection(`Automatic checks to resolve (${errors.length})`, errors, (index, value) => validationGuidanceForFinding(errorEntries[index]?.finding, value));
          addSection(`Warnings to review (${warnings.length})`, warnings, (index, value) => validationGuidanceForFinding(warningEntries[index]?.finding, value));
          item.appendChild(remaining);
          assistantLog.appendChild(item);
          assistantLog.scrollTop = assistantLog.scrollHeight;
        }

        function summarizeAssistantResult(result) {
          if (!result || typeof result !== 'object') {
            return 'The GM tool returned no result.';
          }
          if (typeof result.assistant_response === 'string' && result.assistant_response.trim() !== '') {
            const lines = [result.assistant_response.trim()];
            const resultFindings = Array.isArray(result.findings) ? result.findings : [];
            resultFindings.slice(0, 5).forEach((finding) => {
              if (!finding || typeof finding !== 'object') return;
              const text = plainValidationMessage(String(finding.message || finding.code || '').trim(), finding);
              if (text) lines.push(`• ${text}`);
            });
            if (resultFindings.length > 5) {
              lines.push(`…and ${resultFindings.length - 5} more finding(s).`);
            }
            return lines.join('\n');
          }
          if (result.schema_version === 'storyline-draft-status-v1') {
            const counts = result.counts || {};
            const lines = [
              `Current state: ${Number(result.completion_percent || 0)}% complete.`,
              result.canonical_valid
                ? `Canonical validation passes with ${Number(result.warning_count || 0)} warnings.`
                : `Canonical validation has ${Number(result.error_count || 0)} errors and ${Number(result.warning_count || 0)} warnings.`,
              `Content: ${Number(counts.scenes || 0)} scenes, ${Number(counts.tasks || 0)} tasks, ${Number(counts.objectives || 0)} objectives, ${Number(counts.conflicts || 0)} conflicts, ${Number(counts.institutions || 0)} institutions, ${Number(counts.actors || 0)} actors, ${Number(counts.dungeons || 0)} districts, ${Number(counts.rooms || 0)} placed rooms, and ${Number(counts.items || 0)} items.`,
              Number(result.current_stage || 1) <= 7
                ? `Current focus: Stage ${Number(result.current_stage || 1)}.`
                : 'All authoring stages are complete; final review is next.',
            ];
            const missing = Array.isArray(result.missing_content) ? result.missing_content : [];
            if (missing.length > 0) {
              lines.push(`${missing.length} minimum-content checks remain open.`);
            }
            else {
              lines.push('All minimum content checks are satisfied.');
            }
            return lines.join('\n');
          }
          if (result.schema_version === 'storyline-synopsis-v1') {
            const lines = [
              result.qualifies_as_story
                ? 'This draft has enough connected structure to qualify as a story.'
                : 'There is not enough here to qualify as a complete story yet.',
            ];
            if (result.synopsis) {
              lines.push('', 'Current concept', String(result.synopsis));
            }
            if (result.objective) {
              lines.push('', 'Overall objective', String(result.objective));
            }
            const chapterCount = Number(result.chapter_count || 0);
            const sceneCount = Number(result.scene_count || 0);
            const conflictCount = Number(result.conflict_count || 0);
            lines.push(
              '',
              'Structure',
              result.act_structure_defined
                ? `${chapterCount} defined acts containing ${sceneCount} scenes.`
                : `No formal act structure is defined. The draft currently has ${chapterCount} chapter${chapterCount === 1 ? '' : 's'} containing ${sceneCount} scene${sceneCount === 1 ? '' : 's'}.`,
              `${conflictCount} explicit conflict${conflictCount === 1 ? '' : 's'} ${conflictCount === 1 ? 'is' : 'are'} defined.`,
            );
            const gaps = Array.isArray(result.gaps) ? result.gaps : [];
            if (gaps.length > 0) {
              lines.push('', `Still needed for complete story shape: ${gaps.join(', ')}.`);
            }
            return lines.join('\n');
          }
          if (result.schema_version === 'storyline-definition-preview-v1') {
            const overview = result.overview || {};
            const counts = overview.counts || {};
            const lines = [
              String(overview.title || 'Current storyline'),
              '',
              'Overall objective',
              String(overview.objective || 'No overall objective has been defined yet.'),
              '',
              'Story overview',
              String(overview.synopsis || 'No storyline synopsis has been defined yet.'),
            ];
            if (overview.opening) {
              lines.push(
                '',
                overview.quest_giver ? `Opening with ${overview.quest_giver}` : 'Opening',
                String(overview.opening),
              );
            }
            lines.push(
              '',
              'Current structure',
              `${Number(counts.scenes || 0)} scenes, ${Number(counts.tasks || 0)} tasks, ${Number(counts.conflicts || 0)} conflicts, ${Number(counts.actors || 0)} actors, ${Number(counts.dungeons || 0)} districts, ${Number(counts.rooms || 0)} placed rooms, and ${Number(counts.items || 0)} items.`,
            );
            const missing = Array.isArray(overview.missing_content) ? overview.missing_content : [];
            if (missing.length > 0) {
              lines.push('', `Still undefined: ${missing.join(', ')}.`);
            }
            return lines.join('\n');
          }
          if (typeof result.valid === 'boolean') {
            const errors = Array.isArray(result.errors) ? result.errors : [];
            const warnings = Array.isArray(result.warnings) ? result.warnings : [];
            const errorCount = Number(result.error_count ?? errors.length);
            const warningCount = Number(result.warning_count ?? warnings.length);
            const lines = [
              result.valid
                ? `Review complete: the storyline is valid with ${warningCount} warning${warningCount === 1 ? '' : 's'}.`
                : `Review complete: the storyline is not ready. It has ${errorCount} error${errorCount === 1 ? '' : 's'} and ${warningCount} warning${warningCount === 1 ? '' : 's'}.`,
            ];
            const failedStages = (Array.isArray(result.stages) ? result.stages : [])
              .filter((stage) => stage?.valid === false)
              .map((stage) => String(stage.stage || 'unknown'));
            if (failedStages.length > 0) {
              lines.push(`Failing validation stages: ${failedStages.join(', ')}.`);
            }
            const findings = [
              ...errors.map(formatAssistantFinding),
              ...(Array.isArray(result.stages) ? result.stages : [])
                .flatMap((stage) => Array.isArray(stage?.errors) ? stage.errors.map(formatAssistantFinding) : []),
              ...warnings.map(formatAssistantFinding),
              ...(Array.isArray(result.stages) ? result.stages : [])
                .flatMap((stage) => Array.isArray(stage?.warnings) ? stage.warnings.map(formatAssistantFinding) : []),
            ].filter((finding, index, all) => finding && all.indexOf(finding) === index);
            findings.slice(0, 8).forEach((finding) => lines.push(`• ${finding}`));
            if (findings.length > 8) {
              lines.push(`• ${findings.length - 8} additional finding${findings.length - 8 === 1 ? '' : 's'} are shown in the validation section.`);
            }
            return lines.join('\n');
          }
          if (typeof result.ready === 'boolean') {
            const blockers = Array.isArray(result.blockers) ? result.blockers : [];
            const lines = [
              result.ready
                ? 'Creation readiness review complete: the storyline is ready for final canonical review.'
                : `Creation readiness review complete: ${blockers.length} blocker${blockers.length === 1 ? '' : 's'} remain.`,
            ];
            blockers.slice(0, 8).forEach((blocker) => {
              const finding = formatAssistantFinding(blocker);
              if (finding) lines.push(`• ${finding}`);
            });
            return lines.join('\n');
          }
          if (Array.isArray(result.by_code)) {
            const lines = [
              `Findings review complete: ${Number(result.error_count || 0)} errors and ${Number(result.warning_count || 0)} warnings.`,
            ];
            result.by_code.slice(0, 8).forEach((group) => {
              lines.push(`• ${group.code}: ${group.count} (${group.severity})`);
            });
            return lines.join('\n');
          }
          if (typeof result.summary === 'string' && result.summary.trim() !== '') {
            return result.summary.trim();
          }
          if (typeof result.reasoning === 'string' && result.reasoning.trim() !== '') {
            return result.reasoning.trim();
          }
          if (typeof result.tool === 'string' && result.tool !== '') {
            return `${result.tool} completed.`;
          }
          return `GM task completed.\n${JSON.stringify(result, null, 2)}`;
        }

        function restoreConversation(messages) {
          if (conversationRestored || !Array.isArray(messages)) {
            return;
          }
          conversationRestored = true;
          messages.forEach((message) => {
            const metadata = message?.metadata || {};
            if (metadata.editor_gm_role === 'author') {
              pushAssistantLog('user', String(message.message || ''));
              return;
            }
            const response = metadata.editor_gm_response;
            const result = response?.tool_result;
            if (!result || typeof result !== 'object') {
              return;
            }
            pushAssistantToolCalls(response?.tool_calls || result?.tool_calls || []);
            if (result.intent === 'clarification') {
              const options = Array.isArray(result.options) ? result.options : [];
              const lines = [String(result.question || 'Choose a direction.')];
              options.forEach((option, index) => {
                lines.push(`${index + 1}. ${String(option.label || '')}: ${String(option.description || '')}`);
              });
              pushAssistantLog('assistant', lines.join('\n'));
            }
            else {
              pushAssistantLog('assistant', summarizeAssistantResult(result));
              pushAssistantNextSteps(result.next_steps);
            }
          });
        }

        function showAssistantChoices(question, options) {
          if (!assistantLog || !Array.isArray(options) || options.length !== 3) {
            throw new Error('assistant_three_options_required');
          }
          const choiceList = renderEditorGmClarification(assistantLog, { intent: 'clarification', question, options }, {
            onSelectOption: (selection) => askAssistant(selection),
          });
          const hint = document.createElement('p');
          hint.textContent = Drupal.t('These are suggestions. Choose one below, or tell the GM to combine them, use several as separate outcomes, or take a different direction.');
          choiceList.firstElementChild.after(hint);
        }

        async function initAssistant(announce = true) {
          if (!assistantPanel || !assistantSettings.describeUrlTemplate) {
            return;
          }
          if (!draftId) {
            setAssistantStatus('Create or load a draft to activate assistant context.');
            return;
          }
          if (!draftCanEdit) {
            setAssistantStatus('Open the current working draft to use the GM.');
            return;
          }
          const describeUrl = resolveDraftUrl(assistantSettings.describeUrlTemplate, draftId);
          if (!describeUrl) {
            setAssistantStatus('Assistant context URL unavailable');
            return;
          }
          try {
            const generation = warningGeneration;
            setAssistantStatus('Loading assistant context…');
            if (!csrfToken) {
              csrfToken = await fetchCsrfToken();
            }
            const response = await fetch(`${describeUrl}?profile=editing`, {
              credentials: 'same-origin',
              signal: AbortSignal.timeout(60000),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
              throw new Error(payload?.error?.code || `describe_${response.status}`);
            }
            setAssistantStatus(draftCanEdit
              ? ''
              : 'This published snapshot is read-only. Open its working draft to continue editing.');
            if (generation === warningGeneration && !warningQueueActive) {
              renderCurrentState(payload?.data?.context_snapshot?.current_state, storylineStatusElements);
            }
            const activeWork = payload?.data?.context_snapshot?.authoring_workflow?.bounded_work?.active_work;
            if (activeWork) {
              applyWorkActionButtons(activeWork);
            } else {
              resumeWorkButton.hidden = true;
              stopWorkButton.hidden = true;
              skipWorkButton.hidden = true;
            }
            const closedWork = payload?.data?.context_snapshot?.authoring_workflow?.bounded_work?.closed_work;
            if (closedWork) {
              const notDone = (closedWork.not_done || []).filter(Boolean);
              setAssistantStatus(`Saved work from revision ${closedWork.job_revision} was closed: the draft has changed since (now revision ${closedWork.draft_revision}). What it saved is kept.${notDone.length ? ` Not done: ${notDone.join('; ')}.` : ''}`);
            } else if (activeWork?.status === 'paused') {
              setAssistantStatus(summarizeWorkFailure(activeWork));
            }
            renderValidationResult(payload?.data?.context_snapshot?.validation_summary);
            await renderNarrativeAnalysis(payload?.data?.context_snapshot?.narrative_analysis);
            restoreConversation(payload?.data?.conversation);
            renderAssistantQuestionWorklist(payload?.data?.context_snapshot);
            if (announce) {
              const manifest = payload?.data?.context_snapshot?.tools;
              const familyCount = Object.values(manifest?.families || {})
                .reduce((count, tools) => count + (Array.isArray(tools) ? tools.length : 0), 0);
              const toolCount = Number(manifest?.tool_count ?? familyCount);
              if (toolCount > 0) {
                pushAssistantLog('system', `Assistant connected to storyline builder GM tools (${toolCount}).`);
              } else {
                pushAssistantLog('error', 'Assistant context loaded, but the Game Master Agent tool manifest is unavailable. Reload before sending a request.');
              }
            }
          } catch (error) {
            setAssistantStatus('');
            pushAssistantLog('error', `Assistant setup failed: ${error.message}`);
          }
        }

        async function sendAssistantIntent(intent) {
          const executeUrl = resolveDraftUrl(assistantSettings.executeUrlTemplate, draftId);
          if (!executeUrl) {
            throw new Error('assistant_execute_url_unavailable');
          }
          if (!csrfToken) {
            csrfToken = await fetchCsrfToken();
          }
          const response = await fetch(executeUrl, {
            method: 'POST',
            credentials: 'same-origin',
            signal: AbortSignal.timeout(120000),
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(buildEditorGmRequest({
              toolId: 'storyline_builder',
              draftId,
              intent,
            })),
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            const findings = Array.isArray(payload?.error?.findings) ? payload.error.findings : [];
            const baseError = payload?.error?.message || payload?.error?.code || `http_${response.status}`;
            const err = findings.length
              ? formatPublicationFailureMessage(baseError, findings)
              : String(baseError);
            throw new Error(String(err));
          }
          return payload;
        }

        function warningAvailability() {
          if (warningNeedsRefresh) {
            return { disabled: true, notice: 'The server may still be processing the decision. Reload the page before trying again.' };
          }
          if (statusRefreshFailed) {
            return { disabled: true, notice: 'Draft status refresh failed. Reload the page before reviewing warnings.' };
          }
          if (storylineLoading || (assistantBusy && !warningQueueActive)) {
            return { disabled: true, notice: 'Waiting on the storyline editor and server to finish the current operation.' };
          }
          if (!draftCanEdit || viewedRevision !== null) {
            return { disabled: true, notice: 'Open the current editable storyline draft to review warnings.' };
          }
          if (draftDirty) {
            return { disabled: true, notice: 'Save your storyline changes before reviewing warnings.' };
          }
          if (storylineWarningStatus?.draft_id !== draftId || storylineWarningStatus?.revision !== draftRevision) {
            return { disabled: true, notice: 'Waiting on the server to refresh the current warning list.' };
          }
          return {
            disabled: false,
            notice: warningQueueActive ? 'Waiting on the server to save warning decisions. You can queue other warnings.' : '',
            pendingWarningIds,
          };
        }

        function updateWarningAvailability() {
          const state = warningAvailability();
          wizard.querySelectorAll('[data-section-warning-action]').forEach((button) => {
            button.disabled = state.disabled
              || pendingWarningIds.has(button.dataset.editorWarningId);
            button.title = state.notice || '';
          });
        }

        async function decideWarning(id, accepted, snapshot) {
          if (warningAvailability().disabled || snapshot !== storylineWarningStatus || pendingWarningIds.has(id)) return;
          warningQueue.push({ id, accepted });
          pendingWarningIds.add(id);
          if (warningQueueActive) {
            updateWarningAvailability();
            return;
          }
          warningQueueActive = true;
          warningGeneration += 1;
          setAssistantBusy(true);
          let message = '';
          try {
            while (warningQueue.length) {
              const next = warningQueue[0];
              const current = storylineWarningStatus;
              if (current?.draft_id !== draftId || current?.revision !== draftRevision
                || current.reviewable_warnings?.[next.id]?.accepted !== next.accepted) {
                throw new Error('The draft or warning changed.');
              }
              const payload = await sendAssistantIntent({
                type: 'tool_call',
                tool_name: 'decide_storyline_warning',
                arguments: {
                  expected_revision: current.revision,
                  warning_id: next.id,
                  expected_accepted: next.accepted,
                  expected_warning_ids: Object.keys(current.reviewable_warnings),
                  decision: next.accepted ? 'reopen' : 'accept',
                },
              });
              const result = payload?.data?.tool_result;
              if (result?.warning_id !== next.id || result?.decision !== (next.accepted ? 'reopen' : 'accept') || !result.current_state) {
                throw new Error('The server did not confirm the warning decision.');
              }
              warningQueue.shift();
              pendingWarningIds.delete(next.id);
              warningGeneration += 1;
              renderCurrentState(result.current_state, storylineStatusElements);
              renderDraftValidationSnapshot(result.current_state, result.validation_summary);
              message = result.assistant_response;
            }
          } catch (error) {
            warningNeedsRefresh = true;
            const remaining = warningQueue.length;
            message = `Warning decision failed: ${error.message}. ${remaining} decision(s) could not be confirmed. The server may still be processing; reload before trying again.`;
            warningQueue.length = 0;
            pendingWarningIds.clear();
          } finally {
            warningQueueActive = false;
            setAssistantBusy(false);
          }
          if (message) setAssistantStatus(message);
        }

        async function processRecommendedDeferQueue() {
          if (recommendedDeferRunning) return;
          recommendedDeferRunning = true;
          try {
            while (recommendedDeferQueue.length > 0) {
              const batch = recommendedDeferQueue.splice(0);
              const deferIds = new Set(batch.map((entry) => entry.id));
              const saveUrl = resolveDraftUrl(draftsSettings.saveUrlTemplate, draftId);
              if (!saveUrl) {
                throw new Error('storyline_draft_save_url_unavailable');
              }
              if (!csrfToken) {
                csrfToken = await fetchCsrfToken();
              }

              const saveDeferrals = async (checkIds, expectedRevision) => fetch(saveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                  'Content-Type': 'application/json',
                  'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify({
                  expected_revision: expectedRevision,
                  deferred_check_ids: checkIds,
                }),
              });

              const response = await saveDeferrals(Array.from(deferIds), draftRevision);
              const result = await response.json().catch(() => ({}));
              if (!response.ok) {
                throw new Error(result?.error?.message || result?.error?.code || `defer_${response.status}`);
              }
              const saved = result?.data;
              if (!saved?.payload) {
                throw new Error('The server did not confirm the deferred content update.');
              }
              draftRevision = Number(saved.revision ?? draftRevision);
              draftDirty = false;
              hydrateFromPayload(saved.payload);
              await refreshCurrentDraftState();
              const labels = batch.map((entry) => entry.label).filter(Boolean).join(', ');
              setDraftStatus(labels ? `Deferred “${labels}” (rev ${draftRevision})` : `Deferred content (rev ${draftRevision})`);
            }
          } catch (error) {
            setAssistantStatus(`Could not defer recommended content: ${error.message}`);
            pushAssistantLog('error', `Recommended content was not deferred: ${error.message}`);
            await refreshCurrentDraftState();
          } finally {
            recommendedDeferRunning = false;
          }
        }

        async function deferRecommendedContent(check, snapshot) {
          if (!draftId || !draftCanEdit || !check?.id) {
            setAssistantStatus('Open an editable storyline draft before deferring content.');
            return;
          }
          const deferred = (Array.isArray(snapshot.checklist) ? snapshot.checklist : [])
            .filter((row) => row?.deferrable === true && row.deferred === true)
            .map((row) => String(row.id));
          if (!deferred.includes(check.id)) {
            deferred.push(check.id);
          }

          const optimistic = {
            ...snapshot,
            checklist: (Array.isArray(snapshot.checklist) ? snapshot.checklist : []).map((row) => (
              row?.id === check.id ? { ...row, deferred: true, complete: false } : row
            )),
          };
          renderCurrentState(optimistic, storylineStatusElements);
          setDraftStatus(`Deferred “${check.label}”`);
          setAssistantStatus('');

          recommendedDeferQueue.push({ id: check.id, label: check.label });
          void processRecommendedDeferQueue();
        }

        async function refreshSceneReview() {
          if (!wizard.hasAttribute('data-scene-review-editor')) {
            return;
          }
          const response = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });
          if (!response.ok) {
            throw new Error(`scene_review_${response.status}`);
          }
          const documentCopy = new DOMParser().parseFromString(await response.text(), 'text/html');
          for (const selector of ['.scene-review', '[data-scene-review-index]']) {
            const current = document.querySelector(selector);
            const updated = documentCopy.querySelector(selector);
            if (!current || !updated) {
              throw new Error('scene_review_content_missing');
            }
            current.replaceWith(updated);
          }
        }

        async function askAssistant(message) {
          if (!assistantSettings.executeUrlTemplate || !assistantLog || assistantBusy) {
            return false;
          }
          const prompt = String(message || '').trim();
          if (!prompt) {
            return false;
          }
          pushAssistantLog('user', prompt);
          setAssistantBusy(true);
          setAssistantStatus('Waiting on the Game Master Agent to respond…');
          let succeeded = false;
          let lastWorkProgress = null;
          let sceneNeedsRefresh = false;
          try {
            if (!draftId) {
              await createDraft(true);
            }
            if (!draftId) {
              throw new Error('assistant_draft_required');
            }
            if (!draftCanEdit) {
              setAssistantStatus('Opening an editable working draft before continuing…');
              await saveDraft();
              setAssistantStatus('Waiting on the Game Master Agent to respond…');
            }
            if (draftDirty) {
              setAssistantStatus('Saving your changes before the Game Master Agent responds…');
              await saveDraft();
              setAssistantStatus('Waiting on the Game Master Agent to respond…');
            }
            const selectedScene = wizard.hasAttribute('data-scene-review-editor') && /^#scene-\d+$/.test(window.location.hash)
              ? document.getElementById(window.location.hash.slice(1))?.getAttribute('data-scene-id')
              : '';
            const utterance = selectedScene
              ? `${prompt}\nCurrent scene in view: ${selectedScene}. Use it when the request refers to the current scene.`
              : prompt;
            let payload;
            try {
              payload = await sendAssistantIntent({
                type: 'natural_language',
                utterance,
                author_message: prompt,
              });
            } catch (error) {
              const message = String(error?.message || '');
              const needsEditableDraft = message.includes('storyline_draft_not_editable')
                || message.toLowerCase().includes('storyline draft not editable');
              if (!needsEditableDraft) {
                throw error;
              }
              setAssistantStatus('Opening the editable working draft and retrying your request…');
              await saveDraft();
              payload = await sendAssistantIntent({
                type: 'natural_language',
                utterance,
                author_message: prompt,
              });
            }
            let batches = 0;
            while (payload?.data?.tool_result?.work_progress?.status === 'running') {
              const progress = payload.data.tool_result.work_progress;
              lastWorkProgress = progress;
              const declaredTotal = Math.max(1, Number(progress?.total_steps || 1));
              if (++batches > declaredTotal) {
                throw new Error('Saved work exceeded its declared continuation limit.');
              }
              applyWorkActionButtons(progress);
              const saved = payload.data.tool_result.saved;
              if (saved) {
                sceneNeedsRefresh = true;
                draftRevision = Number(saved.revision);
                draftDirty = false;
                hydrateFromPayload(saved.payload);
                refreshPreview();
                setAssistantBusy(true);
                setDraftStatus(`GM saved batch ${progress.step}/${progress.total_steps} (rev ${draftRevision})`);
              }
              renderCurrentState(payload.data.context_snapshot?.current_state, storylineStatusElements);
              renderDraftValidationSnapshot(
                payload.data.context_snapshot?.current_state,
                payload.data.context_snapshot?.validation_summary,
              );
              setAssistantStatus(`Game Master Agent saved ${progress.step}/${progress.total_steps} batches. Continuing the next batch…`);
              payload = await sendAssistantIntent({
                type: 'tool_call',
                tool_name: 'apply_storyline_work',
                arguments: {
                  job_id: progress.job_id,
                  step: progress.step,
                  expected_revision: progress.expected_revision,
                },
              });
            }
            const finalProgress = payload?.data?.tool_result?.work_progress;
            if (finalProgress) {
              lastWorkProgress = finalProgress;
              applyWorkActionButtons(finalProgress);
            } else {
              resumeWorkButton.hidden = true;
              stopWorkButton.hidden = true;
              skipWorkButton.hidden = true;
            }
            const result = payload?.data?.tool_result || {};
            const notes = payload?.data?.messages || [];
            pushAssistantToolCalls(payload?.data?.tool_calls || result?.tool_calls || []);
            if (result?.intent === 'clarification') {
              showAssistantChoices(String(result.question || 'Choose a direction.'), result.options || []);
              setAssistantStatus('Waiting on your decision before the Game Master Agent continues.');
            } else {
              const saved = result?.saved;
              if (saved && typeof saved === 'object') {
                sceneNeedsRefresh = true;
                draftRevision = Number(saved.revision || draftRevision);
                draftDirty = false;
                hydrateFromPayload(saved.payload || {});
                refreshPreview();
                setDraftStatus(`GM updated draft ${draftId.slice(0, 8)} (rev ${draftRevision})`);
              }
              if (result?.publication_receipt) {
                draftLifecycle = 'published';
                draftTemplateId = String(result.publication_receipt.template_id);
                draftCanEdit = false;
                draftDirty = false;
                applyDraftOwnershipState();
                setDraftStatus(`Published storyline ${draftTemplateId}; final signoff recorded.`);
              }
              renderCurrentState(payload?.data?.context_snapshot?.current_state, storylineStatusElements);
              renderDraftValidationSnapshot(
                payload?.data?.context_snapshot?.current_state,
                payload?.data?.context_snapshot?.validation_summary,
              );
              if (result?.work_progress?.status === 'paused') {
                setAssistantStatus(summarizeWorkFailure(result.work_progress));
              } else {
                setAssistantStatus('');
              }
            }
            if (result?.intent !== 'clarification') {
              pushAssistantLog('assistant', summarizeAssistantResult(result));
              pushAssistantEditorShortcut(result);
              pushAssistantNextSteps(result?.next_steps);
            }
            if (result?.intent !== 'clarification' && Array.isArray(notes)) {
              notes.filter((notice) => notice?.level !== 'success').slice(0, 2).forEach((notice) => {
                if (notice?.text) {
                  pushAssistantLog('assistant', String(notice.text));
                }
              });
            }
            renderAssistantQuestionWorklist(payload?.data?.context_snapshot);
            succeeded = true;
          } catch (error) {
            await initAssistant(false);
            if (lastWorkProgress) {
              applyWorkActionButtons(lastWorkProgress);
            }
            setAssistantStatus('');
            pushAssistantLog('error', `Assistant request failed: ${error.message}`);
          } finally {
            setAssistantBusy(false);
            if (sceneNeedsRefresh) {
              try {
                await refreshSceneReview();
              } catch (error) {
                pushAssistantLog('error', `The draft was saved, but the scene view could not refresh: ${error.message}. Reload the page.`);
              }
            }
          }
          return succeeded;
        }

        function activateStep(step) {
          const next = Math.max(1, Math.min(maxStep, Number(step) || 1));
          activeStep = next;

          stepPanels.forEach((panel) => {
            const panelStep = Number(panel.getAttribute('data-step-panel') || '0');
            panel.hidden = panelStep !== activeStep;
          });

          stepTabs.forEach((tab) => {
            const tabStep = Number(tab.getAttribute('data-step-tab') || '0');
            tab.disabled = false;
            tab.setAttribute('aria-disabled', 'false');
            tab.classList.toggle('is-active', tabStep === activeStep);
            tab.setAttribute('aria-selected', tabStep === activeStep ? 'true' : 'false');
          });

          if (titleEl) {
            titleEl.textContent = `Step ${activeStep} · ${stepLabels[activeStep] || 'Wizard'}`;
          }
          if (metaEl) {
            metaEl.textContent = `Step ${activeStep} of ${maxStep}`;
          }
          if (activeStep === maxStep) {
            refreshPreview();
          }
        }

        stepTabs.forEach((tab) => {
          tab.disabled = false;
          tab.setAttribute('aria-disabled', 'false');
          tab.addEventListener('click', (event) => {
            event.preventDefault();
            activateStep(tab.getAttribute('data-step-tab'));
          });
        });

        wizard.querySelectorAll('[data-add-row]').forEach((button) => {
          button.addEventListener('click', (event) => {
            event.preventDefault();
            const collection = button.getAttribute('data-add-row') || '';
            const row = addCollectionRow(collection);
            markDraftDirty();
            refreshObjectEditorLinks();
            row?.querySelector('input, select, textarea')?.focus();
            const label = button.closest('.gm-storyline-wizard__collection-header')?.querySelector('h4')?.textContent?.trim() || 'collection';
            setDraftStatus(`Added a row to ${label}. Unsaved changes.`);
            if (activeStep === maxStep) {
              refreshPreview();
            }
          });
        });

        wizard.addEventListener('click', (event) => {
          const target = event.target instanceof Element ? event.target : null;
          if (!target) {
            return;
          }
          const tab = target.closest('[data-step-tab]');
          if (tab) {
            event.preventDefault();
            activateStep(tab.getAttribute('data-step-tab'));
            return;
          }
          const next = target.closest('[data-step-next]');
          if (next) {
            event.preventDefault();
            activateStep(next.getAttribute('data-step-next'));
            return;
          }
          const back = target.closest('[data-step-back]');
          if (back) {
            event.preventDefault();
            activateStep(back.getAttribute('data-step-back'));
            return;
          }
          const addSub = target.closest('[data-add-subrow]');
          const removeSub = target.closest('[data-remove-subrow]');
          if (addSub || removeSub) {
            event.preventDefault();
            if (addSub) {
              const container = addSub.closest('[data-subrows]');
              addSubRow(container.closest('.gm-storyline-wizard__row'), container.getAttribute('data-subrows')).querySelector('select').focus();
            } else {
              removeSub.closest('.gm-storyline-wizard__subrow').remove();
            }
            markDraftDirty();
            return;
          }
          const renameIdentityRow = target.closest('[data-row-rename-identity]');
          const removeIdentityRow = target.closest('[data-row-remove-identity]');
          if (renameIdentityRow || removeIdentityRow) {
            event.preventDefault();
            const trigger = renameIdentityRow || removeIdentityRow;
            const row = trigger.closest('.gm-storyline-wizard__row');
            const collection = trigger.getAttribute('data-row-identity-collection') || '';
            const spec = identityRepairCollections[collection];
            const kind = renameIdentityRow
              ? (trigger.getAttribute('data-row-rename-identity') || '')
              : (trigger.getAttribute('data-row-remove-identity') || '');
            const field = rowField(row, spec?.field || '');
            const id = String(field?.value || '').trim();
            if (!spec || !kind || !id) {
              setDraftStatus(renameIdentityRow
                ? 'Enter an identifier before renaming it.'
                : 'Enter an identifier before removing it.');
              return;
            }
            if (renameIdentityRow) {
              renameDraftIdentity(kind, id);
            } else {
              removeDraftIdentity(kind, id);
            }
            return;
          }
          const removeRow = target.closest('[data-remove-row]');
          if (removeRow) {
            event.preventDefault();
            const row = removeRow.closest('.gm-storyline-wizard__row');
            const container = row?.parentElement;
            if (container?.getAttribute('data-rows') === 'dungeon_entries') {
              const districtId = String(row?.querySelector('[data-col-field="dungeon_id"]')?.value || '').trim();
              if (districtId) {
                if (!draftCanEdit) {
                  setDraftStatus('Open an editable working draft before unlinking districts.');
                  return;
                }
                if (!window.confirm(`Unlink district "${humanizeOutlineLabel(districtId, districtId)}" from this storyline?`)) {
                  return;
                }
                const removed = unlinkStorylineDistrict(districtId);
                if (removed > 0) {
                  setDraftStatus(`Unlinked district ${districtId} and its linked bindings (${removed} row(s)). Unsaved changes.`);
                }
                return;
              }
            }
            row?.remove();
            if (container) {
              refreshCollectionHeadlines(container, container.getAttribute('data-rows'));
            }
            markDraftDirty();
            refreshObjectEditorLinks();
            if (activeStep === maxStep) {
              refreshPreview();
            }
            return;
          }
          const moveUp = target.closest('[data-row-up]');
          const moveDown = target.closest('[data-row-down]');
          if (moveUp || moveDown) {
            event.preventDefault();
            const row = target.closest('.gm-storyline-wizard__row');
            const container = row?.parentElement;
            const sibling = moveUp ? row?.previousElementSibling : row?.nextElementSibling;
            if (row && container && sibling) {
              if (moveUp) {
                container.insertBefore(row, sibling);
              } else {
                container.insertBefore(sibling, row);
              }
              refreshRowOrder(container);
              markDraftDirty();
              const movedCollection = container.getAttribute('data-rows');
              if (movedCollection === 'chapters' || movedCollection === 'scenes') {
                scheduleChapterSceneManager();
                scheduleQuestOutline();
              }
            }
            return;
          }
          const duplicateRow = target.closest('[data-row-duplicate]');
          if (duplicateRow) {
            event.preventDefault();
            const row = duplicateRow.closest('.gm-storyline-wizard__row');
            const collection = duplicateRow.getAttribute('data-row-duplicate') || '';
            if (row && collections[collection]) {
              duplicateCollectionRow(collection, row);
              markDraftDirty();
              refreshObjectEditorLinks();
            }
            return;
          }
          const assistantPrompt = target.closest('[data-gm-assistant-prompt]');
          if (assistantPrompt) {
            event.preventDefault();
            askAssistant(assistantPrompt.getAttribute('data-gm-assistant-prompt') || '');
            return;
          }
          const toolLink = target.closest('a.gm-storyline-wizard__tool-chip');
          if (toolLink && toolLink.closest('[data-storyline-world-link]')) {
            event.preventDefault();
            if (draftId && !draftCanEdit) {
              if (draftLifecycle === 'published' && draftTemplateId && viewedRevision === null) {
                const destination = new URL(toolLink.href, window.location.href);
                destination.searchParams.set('storyline_template_id', draftTemplateId);
                window.location.assign(destination.toString());
                return;
              }
              setDraftStatus('Open an editable working draft before linking districts.');
              return;
            }
            const destination = new URL(toolLink.href, window.location.href);
            Promise.resolve().then(async () => {
              if (!draftId || draftDirty) await saveDraft();
              destination.searchParams.set('storyline_draft_id', draftId);
              window.location.assign(destination.toString());
            }).catch((error) => setDraftStatus(`Cannot open World Editor: ${error.message}`));
            return;
          }
          if (toolLink && draftDirty) {
            event.preventDefault();
            const destination = new URL(toolLink.href, window.location.href);
            saveDraft().then(() => {
              destination.searchParams.set('storyline_draft_id', draftId);
              destination.searchParams.set('return', window.location.href);
              window.location.assign(destination.toString());
            }).catch(() => {});
          }
        });

        fields.forEach((field) => {
          field.addEventListener('input', () => {
            markDraftDirty();
            if (activeStep === maxStep) {
              refreshPreview();
            }
          });
        });

        // Quest cards: one per quest, showing and editing goal -> ways ->
        // results. Every control is bound to a field of the underlying row, so
        // the rows remain the single thing that is saved.
        const questOutlineEl = wizard.querySelector('[data-quest-outline]');
        const outlineRows = (collection) => Array.from(wizard.querySelectorAll(`[data-rows="${collection}"] .gm-storyline-wizard__row`));
        const rowValue = (row, key) => fieldValue(row.querySelector(`[data-col-field="${key}"]`)).trim();
        const setRowValue = (row, key, value) => {
          const field = row.querySelector(`[data-col-field="${key}"]`);
          if (field) {
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
          }
        };
        const outlineEl = (tag, className, text) => {
          const el = document.createElement(tag);
          if (className) el.className = className;
          if (text != null) el.textContent = text;
          return el;
        };
        const outlineButton = (text, onClick, className = 'btn btn-secondary btn-sm') => {
          const button = outlineEl('button', className, text);
          button.type = 'button';
          button.addEventListener('click', onClick);
          return button;
        };
        const showRow = (row) => {
          const details = row.closest('details');
          if (details) details.open = true;
          row.scrollIntoView({ behavior: 'smooth', block: 'center' });
          row.querySelector('input, select, textarea')?.focus({ preventScroll: true });
        };
        // A labelled control in a card that edits one field of one row.
        const boundField = (labelText, row, key, focusKey, options = {}) => {
          const label = outlineEl('label', `gm-storyline-wizard__card-field${options.wide ? ' gm-storyline-wizard__card-field--wide' : ''}`);
          label.append(outlineEl('span', '', labelText));
          let control;
          if (options.choices) {
            control = document.createElement('select');
            control.className = 'form-select';
            options.choices.forEach(([value, text]) => control.add(new Option(text, value)));
          } else {
            control = document.createElement('input');
            control.type = options.type || 'text';
            control.className = 'form-text';
            if (options.placeholder) control.placeholder = options.placeholder;
            if (options.type === 'number') control.min = '0';
          }
          control.value = rowValue(row, key);
          control.dataset.outlineFocus = focusKey;
          control.addEventListener('input', () => {
            setRowValue(row, key, control.value);
            options.onInput?.(control.value);
          });
          label.append(control);
          if (options.help) label.append(outlineEl('small', 'gm-storyline-wizard__outline-meta', options.help));
          return label;
        };
        const visibilityChoices = [
          ['known', 'Known to players from the start'],
          ['discoverable', 'Hidden until discovered'],
          ['secret', 'Secret until used'],
        ];
        // Q16 chapter and scene manager: card-based add/rename/reorder/delete
        // over the chapters and scenes rows, with per-scene hosted task links
        // and completeness. Every control writes back to the row collections
        // so the rows stay the single source of truth for saving.
        const SCENE_TRIGGER_CHOICES = [
          ['storyline_entry', 'Begin the storyline'],
          ['previous_scene_complete', 'Complete the previous scene'],
        ];
        let chapterSceneManagerEl = null;
        let storyStructureEl = null;
        let storyStructureRawEl = null;
        let chapterSceneManagerBound = false;
        let editingChapterIndex = -1;
        let blockedDeleteChapterIndex = -1;
        let chapterSceneManagerTimer = null;
        const openSceneAnnotations = new Set();

        const managerChapterLabel = (chapterRow, index) => rowValue(chapterRow, 'title')
          || humanizeOutlineLabel(rowValue(chapterRow, 'chapter_id'), `Chapter ${index + 1}`);
        const managerSceneLabel = (sceneRow, index) => rowValue(sceneRow, 'title')
          || humanizeOutlineLabel(rowValue(sceneRow, 'scene_id'), `Scene ${index + 1}`);
        const chapterRowsOf = () => outlineRows('chapters');
        const sceneRowsOf = () => outlineRows('scenes');
        const managerButton = (text, action, attrs = {}, className = 'btn btn-secondary btn-sm') => {
          const button = outlineEl('button', className, text);
          button.type = 'button';
          button.setAttribute('data-manager-action', action);
          Object.entries(attrs).forEach(([name, value]) => button.setAttribute(name, String(value)));
          return button;
        };

        function openQuestCard(taskId) {
          if (questOutlineEl && taskId) {
            const card = Array.from(wizard.querySelectorAll('[data-quest-card]'))
              .find((candidate) => candidate.getAttribute('data-quest-card') === taskId);
            if (card) {
              card.scrollIntoView({ behavior: 'smooth', block: 'center' });
              card.querySelector('input, select, button')?.focus({ preventScroll: true });
              return;
            }
          }
          const row = outlineRows('task_entries').find((candidate) => rowValue(candidate, 'task_id') === taskId);
          if (row) showRow(row);
        }

        function ensureStoryStructureWorkspace() {
          if (storyStructureEl?.isConnected && storyStructureRawEl?.isConnected) {
            return storyStructureEl;
          }
          const anchor = wizard.querySelector('[data-collection="chapters"]');
          if (!anchor?.parentNode) {
            return null;
          }
          const parent = anchor.parentNode;
          storyStructureEl = outlineEl('section', 'gm-storyline-wizard__story-structure');
          storyStructureEl.setAttribute('data-story-structure', '');
          const intro = outlineEl('div', 'gm-storyline-wizard__story-structure-intro');
          intro.append(
            outlineEl('h4', 'gm-storyline-wizard__section-title', 'Story structure'),
            outlineEl('p', '', 'Build from the story down: chapter → scene → quest goal → way → completion objectives → branch and effects → outcome or next task.'),
          );
          const path = outlineEl('ol', 'gm-storyline-wizard__story-breadcrumb');
          ['Chapter', 'Scene', 'Quest goal', 'Way', 'Objective criteria', 'Branch / effects', 'Outcome / next'].forEach((label) => {
            path.append(outlineEl('li', '', label));
          });
          intro.append(path);
          storyStructureEl.append(intro);
          const links = anchor.closest('[data-step-panel]')?.querySelector('.gm-storyline-wizard__link-chips');
          if (links?.parentNode) {
            links.parentNode.insertBefore(storyStructureEl, links.nextSibling);
          } else {
            parent.insertBefore(storyStructureEl, anchor);
          }

          storyStructureRawEl = outlineEl('details', 'gm-storyline-wizard__advanced gm-storyline-wizard__raw-structure');
          const summary = document.createElement('summary');
          summary.textContent = 'Advanced raw story rows (IDs, conflicts, and relationships)';
          storyStructureRawEl.append(summary);
          parent.insertBefore(storyStructureRawEl, anchor);
          ['chapters', 'scenes', 'conflict_entries', 'relationship_entries'].forEach((collection) => {
            const node = wizard.querySelector(`[data-collection="${collection}"]`);
            if (node) storyStructureRawEl.append(node);
          });
          const questOutline = questOutlineEl?.closest('.gm-storyline-wizard__quest-outline');
          if (questOutline) {
            questOutline.querySelector('h4') && (questOutline.querySelector('h4').textContent = 'Goals, objectives, branches, and outcomes');
            const helper = questOutline.querySelector('p');
            if (helper) {
              helper.textContent = 'Each goal defines one or more ways to succeed. Each way names its completion objectives, optional branch and effects, and the outcome or next task.';
            }
            storyStructureEl.append(questOutline);
          }
          return storyStructureEl;
        }

        function ensureChapterSceneManager() {
          if (chapterSceneManagerEl && chapterSceneManagerEl.isConnected) {
            return chapterSceneManagerEl;
          }
          const structure = ensureStoryStructureWorkspace();
          if (!structure) {
            return null;
          }
          chapterSceneManagerEl = outlineEl('section', 'gm-storyline-wizard__chapter-manager');
          chapterSceneManagerEl.setAttribute('data-chapter-scene-manager', '');
          const questOutline = structure.querySelector('.gm-storyline-wizard__quest-outline');
          structure.insertBefore(chapterSceneManagerEl, questOutline || null);
          if (!chapterSceneManagerBound) {
            chapterSceneManagerBound = true;
            chapterSceneManagerEl.addEventListener('click', handleChapterSceneManagerClick);
            chapterSceneManagerEl.addEventListener('input', handleChapterSceneManagerInput);
            chapterSceneManagerEl.addEventListener('change', handleChapterSceneManagerChange);
            chapterSceneManagerEl.addEventListener('toggle', (event) => {
              const details = event.target;
              if (!(details instanceof HTMLDetailsElement) || !details.isConnected) return;
              if (!details.matches('.gm-storyline-wizard__scene-annotations')) return;
              const key = details.getAttribute('data-scene-key') || '';
              if (details.open) {
                openSceneAnnotations.add(key);
              } else {
                openSceneAnnotations.delete(key);
              }
            }, true);
          }
          return chapterSceneManagerEl;
        }

        function handleChapterSceneManagerClick(event) {
          const trigger = event.target instanceof Element
            ? event.target.closest('[data-manager-action]')
            : null;
          if (!trigger) return;
          event.preventDefault();
          const action = trigger.getAttribute('data-manager-action') || '';
          const chapters = chapterRowsOf();
          const scenes = sceneRowsOf();
          const chapterIndex = Number(trigger.getAttribute('data-chapter-index'));
          const sceneIndex = Number(trigger.getAttribute('data-scene-index'));
          const chapterRow = Number.isInteger(chapterIndex) ? chapters[chapterIndex] || null : null;
          const sceneRow = Number.isInteger(sceneIndex) ? scenes[sceneIndex] || null : null;

          if (action === 'add-chapter') {
            const allocate = createIdentifierAllocator(chapters.map((row) => rowValue(row, 'chapter_id')));
            const chapterId = allocate('chapter', 'chapter');
            const row = addCollectionRow('chapters', {
              chapter_id: chapterId,
              order: chapters.length + 1,
              title: '',
              summary: '',
              themes: '',
            });
            if (row?.parentElement) refreshRowOrder(row.parentElement);
            editingChapterIndex = chapters.length;
            blockedDeleteChapterIndex = -1;
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            chapterSceneManagerEl?.querySelector(`[data-manager-focus="chapter:${editingChapterIndex}:title"]`)?.focus();
            setDraftStatus('Added a chapter. Unsaved changes.');
            return;
          }
          if (action === 'rename-chapter') {
            editingChapterIndex = editingChapterIndex === chapterIndex ? -1 : chapterIndex;
            blockedDeleteChapterIndex = -1;
            renderChapterSceneManager();
            if (editingChapterIndex === chapterIndex) {
              chapterSceneManagerEl?.querySelector(`[data-manager-focus="chapter:${chapterIndex}:title"]`)?.focus();
            }
            return;
          }
          if (action === 'move-chapter-up' || action === 'move-chapter-down') {
            if (!chapterRow?.parentElement) return;
            const container = chapterRow.parentElement;
            const sibling = action === 'move-chapter-up' ? chapterRow.previousElementSibling : chapterRow.nextElementSibling;
            if (!sibling) return;
            if (action === 'move-chapter-up') {
              container.insertBefore(chapterRow, sibling);
            } else {
              container.insertBefore(sibling, chapterRow);
            }
            refreshRowOrder(container);
            editingChapterIndex = -1;
            blockedDeleteChapterIndex = -1;
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            return;
          }
          if (action === 'delete-chapter') {
            if (!chapterRow) return;
            const chapterId = rowValue(chapterRow, 'chapter_id');
            const ownedScenes = scenes.filter((row) => rowValue(row, 'chapter_id') === chapterId);
            if (ownedScenes.length > 0) {
              blockedDeleteChapterIndex = chapterIndex;
              editingChapterIndex = -1;
              renderChapterSceneManager();
              return;
            }
            chapterRow.remove();
            editingChapterIndex = -1;
            blockedDeleteChapterIndex = -1;
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            setDraftStatus('Deleted the chapter. Unsaved changes.');
            return;
          }
          if (action === 'cancel-delete') {
            blockedDeleteChapterIndex = -1;
            renderChapterSceneManager();
            return;
          }
          if (action === 'reassign-delete') {
            const sourceRow = chapters[blockedDeleteChapterIndex] || null;
            if (!sourceRow) return;
            const sourceId = rowValue(sourceRow, 'chapter_id');
            const targetSelect = chapterSceneManagerEl?.querySelector('[data-manager-reassign]');
            const targetIndex = Number(targetSelect?.value);
            const targetRow = targetSelect && targetSelect.value !== '' ? chapters[targetIndex] || null : null;
            if (!targetRow || targetRow === sourceRow) {
              setDraftStatus('Choose a different chapter to move these scenes to.');
              return;
            }
            const targetChapterId = rowValue(targetRow, 'chapter_id');
            let movedScenes = 0;
            scenes.forEach((row) => {
              if (rowValue(row, 'chapter_id') === sourceId) {
                setRowValue(row, 'chapter_id', targetChapterId);
                movedScenes += 1;
              }
            });
            outlineRows('task_entries').forEach((taskRow) => {
              if (rowValue(taskRow, 'chapter_id') === sourceId) {
                setRowValue(taskRow, 'chapter_id', targetChapterId);
              }
            });
            sourceRow.remove();
            blockedDeleteChapterIndex = -1;
            editingChapterIndex = -1;
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            setDraftStatus(`Moved ${movedScenes} scene(s) and deleted the chapter. Unsaved changes.`);
            return;
          }
          if (action === 'add-scene') {
            if (!chapterRow) return;
            const chapterId = rowValue(chapterRow, 'chapter_id');
            const allocate = createIdentifierAllocator(scenes.map((row) => rowValue(row, 'scene_id')));
            const sceneId = allocate('scene', 'scene');
            const newScene = addCollectionRow('scenes', {
              chapter_id: chapterId,
              scene_id: sceneId,
              order: scenes.length + 1,
              title: '',
              trigger: scenes.length === 0 ? 'storyline_entry' : 'previous_scene_complete',
              trigger_condition: '',
              room_ids: '',
            });
            if (newScene?.parentElement) refreshRowOrder(newScene.parentElement);
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            setDraftStatus('Added a scene. Unsaved changes.');
            return;
          }
          if (action === 'add-task-scene') {
            if (!sceneRow) return;
            const sceneId = rowValue(sceneRow, 'scene_id');
            const chapterId = rowValue(sceneRow, 'chapter_id');
            addCollectionRow('task_entries', {
              chapter_id: chapterId,
              scene_id: sceneId,
              status: 'available',
              goal_text: '',
              assignment_mode: 'available',
              prerequisite_mode: 'any',
            });
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            setDraftStatus('Added a goal to this scene. Enter what the players are trying to achieve.');
            return;
          }
          if (action === 'move-scene-up' || action === 'move-scene-down') {
            if (!sceneRow?.parentElement) return;
            const container = sceneRow.parentElement;
            const chapterId = rowValue(sceneRow, 'chapter_id');
            const chapterScenes = scenes.filter((row) => rowValue(row, 'chapter_id') === chapterId);
            const position = chapterScenes.indexOf(sceneRow);
            if (action === 'move-scene-up' && position > 0) {
              container.insertBefore(sceneRow, chapterScenes[position - 1]);
            } else if (action === 'move-scene-down' && position >= 0 && position < chapterScenes.length - 1) {
              container.insertBefore(chapterScenes[position + 1], sceneRow);
            } else {
              return;
            }
            refreshRowOrder(container);
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            return;
          }
          if (action === 'delete-scene') {
            if (!sceneRow) return;
            sceneRow.remove();
            markDraftDirty();
            refreshObjectEditorLinks();
            scheduleQuestOutline();
            renderChapterSceneManager();
            setDraftStatus('Deleted the scene. Unsaved changes.');
            return;
          }
          if (action === 'open-scene-row') {
            if (sceneRow) showRow(sceneRow);
          }
        }

        function handleChapterSceneManagerInput(event) {
          const field = event.target instanceof Element
            ? event.target.closest('[data-manager-field]')
            : null;
          if (!field) return;
          const key = field.getAttribute('data-manager-field') || '';
          if (field.hasAttribute('data-chapter-index')) {
            const row = chapterRowsOf()[Number(field.getAttribute('data-chapter-index'))];
            if (row) setRowValue(row, key, field.value);
          } else if (field.hasAttribute('data-scene-index')) {
            const row = sceneRowsOf()[Number(field.getAttribute('data-scene-index'))];
            if (row) setRowValue(row, key, field.value);
          }
        }

        function handleChapterSceneManagerChange(event) {
          const field = event.target instanceof Element
            ? event.target.closest('[data-manager-field]')
            : null;
          if (!field) return;
          const key = field.getAttribute('data-manager-field') || '';
          const isChapterField = field.hasAttribute('data-chapter-index');
          const rows = isChapterField ? chapterRowsOf() : sceneRowsOf();
          const index = Number(field.getAttribute(isChapterField ? 'data-chapter-index' : 'data-scene-index'));
          const row = rows[index];
          if (!row) return;
          setRowValue(row, key, field.value);
          markDraftDirty();
          refreshObjectEditorLinks();
          if (key === 'trigger') {
            renderChapterSceneManager();
            scheduleQuestOutline();
          } else {
            scheduleChapterSceneManager();
          }
        }

        function renderSceneCard(
          sceneRow,
          sceneIndex,
          chapters,
          scenes,
          taskRows,
          isTaskPlayable,
          tasksInScene,
        ) {
          const sceneId = rowValue(sceneRow, 'scene_id');
          const card = outlineEl('article', 'gm-storyline-wizard__scene-card');
          card.setAttribute('data-scene-card', '');
          card.setAttribute('data-scene-id', sceneId);
          const hostedTasks = tasksInScene(sceneRow);
          const playableCount = hostedTasks.filter(isTaskPlayable).length;
          const header = outlineEl('header', 'gm-storyline-wizard__scene-header');
          const completeness = outlineEl(
            'span',
            'gm-storyline-wizard__scene-completeness',
            `${hostedTasks.length} tasks · ${playableCount} playable`,
          );
          completeness.setAttribute('data-scene-completeness', '');
          header.append(
            outlineEl('strong', 'gm-storyline-wizard__scene-title', managerSceneLabel(sceneRow, scenes.indexOf(sceneRow))),
            completeness,
            managerButton('Move up', 'move-scene-up', { 'data-scene-index': sceneIndex }),
            managerButton('Move down', 'move-scene-down', { 'data-scene-index': sceneIndex }),
            managerButton('Edit fields', 'open-scene-row', { 'data-scene-index': sceneIndex }),
            managerButton('Delete', 'delete-scene', { 'data-scene-index': sceneIndex }),
          );
          card.append(header);

          const sceneTextInput = (key, label, focusKey, placeholder = '', help = '') => {
            const field = outlineEl('label', 'gm-storyline-wizard__card-field');
            field.append(outlineEl('span', '', label));
            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-text';
            input.value = rowValue(sceneRow, key);
            if (placeholder) input.placeholder = placeholder;
            input.setAttribute('data-manager-field', key);
            input.setAttribute('data-scene-index', String(sceneIndex));
            input.setAttribute('data-manager-focus', focusKey);
            field.append(input);
            if (help) field.append(outlineEl('small', 'gm-storyline-wizard__outline-meta', help));
            return field;
          };

          const fields = outlineEl('div', 'gm-storyline-wizard__manager-fields');
          fields.append(
            sceneTextInput('title', 'Scene title', `scene:${sceneIndex}:title`),
            sceneTextInput('summary', 'Scene summary', `scene:${sceneIndex}:summary`),
          );
          const triggerField = outlineEl('label', 'gm-storyline-wizard__card-field');
          triggerField.append(outlineEl('span', '', 'Scene trigger'));
          const triggerSelect = document.createElement('select');
          triggerSelect.className = 'form-select';
          triggerSelect.setAttribute('data-manager-field', 'trigger');
          triggerSelect.setAttribute('data-scene-index', String(sceneIndex));
          triggerSelect.setAttribute('data-manager-focus', `scene:${sceneIndex}:trigger`);
          triggerSelect.append(new Option('Default trigger', ''));
          SCENE_TRIGGER_CHOICES.forEach(([value, text]) => triggerSelect.append(new Option(text, value)));
          const currentTrigger = rowValue(sceneRow, 'trigger');
          triggerSelect.value = SCENE_TRIGGER_CHOICES.some(([value]) => value === currentTrigger) ? currentTrigger : '';
          triggerField.append(triggerSelect);
          fields.append(triggerField);

          const condition = rowValue(sceneRow, 'trigger_condition');
          if (currentTrigger === 'previous_scene_complete' || condition !== '') {
            const conditionField = outlineEl('label', 'gm-storyline-wizard__card-field');
            conditionField.append(outlineEl('span', '', 'Trigger condition or reference'));
            const conditionInput = document.createElement('input');
            conditionInput.type = 'text';
            conditionInput.className = 'form-text';
            conditionInput.value = condition;
            conditionInput.placeholder = 'condition or scene reference (optional)';
            conditionInput.setAttribute('data-trigger-condition', '');
            conditionInput.setAttribute('data-manager-field', 'trigger_condition');
            conditionInput.setAttribute('data-scene-index', String(sceneIndex));
            conditionInput.setAttribute('data-manager-focus', `scene:${sceneIndex}:trigger_condition`);
            const datalist = document.createElement('datalist');
            datalist.id = `gm-storyline-scene-refs-${sceneIndex}`;
            scenes.forEach((otherRow) => {
              const otherId = rowValue(otherRow, 'scene_id');
              if (otherId && otherId !== sceneId) {
                const option = document.createElement('option');
                option.value = otherId;
                option.label = humanizeOutlineLabel(otherId, otherId);
                datalist.append(option);
              }
            });
            conditionInput.setAttribute('list', datalist.id);
            conditionField.append(conditionInput, datalist);
            fields.append(conditionField);
          }
          fields.append(sceneTextInput('room_ids', 'Room bindings (comma separated room IDs)', `scene:${sceneIndex}:room_ids`, 'room-id-1, room-id-2'));
          card.append(fields);

          const annotations = document.createElement('details');
          annotations.className = 'gm-storyline-wizard__scene-annotations';
          annotations.setAttribute('data-scene-annotations', '');
          const sceneKey = sceneId || `scene-${sceneIndex}`;
          annotations.setAttribute('data-scene-key', sceneKey);
          if (openSceneAnnotations.has(sceneKey)) annotations.open = true;
          const annotationsSummary = document.createElement('summary');
          annotationsSummary.textContent = 'Narrative annotations';
          annotations.append(annotationsSummary);
          const annotationFields = outlineEl('div', 'gm-storyline-wizard__manager-fields');
          annotationFields.append(
            sceneTextInput('entry_text', 'Entry text', `scene:${sceneIndex}:entry_text`),
            sceneTextInput('central_conflict', 'Central conflict', `scene:${sceneIndex}:central_conflict`),
            sceneTextInput('dramatic_function', 'Dramatic function', `scene:${sceneIndex}:dramatic_function`),
            sceneTextInput('themes', 'Themes (comma separated)', `scene:${sceneIndex}:themes`),
            sceneTextInput('character_ids', 'Actors in this scene (comma-separated actor IDs)', `scene:${sceneIndex}:character_ids`, 'actor-id-1, actor-id-2', 'Saved as actor IDs so the scene stays linked to each actor.'),
            sceneTextInput('foreshadows_scene_id', 'Foreshadows scene (scene ID)', `scene:${sceneIndex}:foreshadows_scene_id`, 'scene-id', 'Optional: ID of the scene this one foreshadows.'),
          );
          annotations.append(annotationFields);
          card.append(annotations);

          const hosted = outlineEl('div', 'gm-storyline-wizard__scene-hosted');
          hosted.setAttribute('data-scene-task-host', '');
          hosted.append(outlineEl('h5', '', `Goals and tasks in this scene (${hostedTasks.length})`));
          if (hostedTasks.length === 0) {
            hosted.append(outlineEl('p', 'gm-storyline-wizard__outline-meta', 'No goal or task is assigned to this scene yet.'));
          } else {
            hosted.append(outlineEl('p', 'gm-storyline-wizard__outline-meta', 'Quest cards below show the goal, objectives, ways or branches, and outcomes in order.'));
          }
          hosted.append(managerButton(
            'Add goal / task here',
            'add-task-scene',
            { 'data-scene-index': sceneIndex },
            'btn btn-primary btn-sm',
          ));
          card.append(hosted);
          return card;
        }

        function renderChapterSceneManager() {
          const manager = ensureChapterSceneManager();
          if (!manager) return;
          const focusKey = manager.contains(document.activeElement)
            ? document.activeElement.getAttribute('data-manager-focus')
            : null;
          const chapters = chapterRowsOf();
          const scenes = sceneRowsOf();
          const taskRows = outlineRows('task_entries');
          const approachRows = outlineRows('approach_entries');
          const objectiveRows = outlineRows('objective_entries');
          if (editingChapterIndex >= chapters.length) editingChapterIndex = -1;
          if (blockedDeleteChapterIndex >= chapters.length) blockedDeleteChapterIndex = -1;

          const objectivesByTask = new Map();
          objectiveRows.forEach((row) => {
            const taskId = rowValue(row, 'task_id');
            if (!objectivesByTask.has(taskId)) objectivesByTask.set(taskId, []);
            objectivesByTask.get(taskId).push(row);
          });
          const approachesByTask = new Map();
          approachRows.forEach((row) => {
            const taskId = rowValue(row, 'task_id');
            if (!approachesByTask.has(taskId)) approachesByTask.set(taskId, []);
            approachesByTask.get(taskId).push(row);
          });
          const isObjectiveValid = (row) => {
            const type = rowValue(row, 'type');
            if (type === '' || rowValue(row, 'description') === '') {
              return false;
            }
            if (type !== 'composite') {
              return true;
            }
            const children = parseObjectiveChildren(rowValue(row, 'children'));
            return Array.isArray(children) && children.length > 0 && children.every(objectiveNodeIsValid);
          };
          // Approximates QuestStructureValidatorService task playability: a goal,
          // at least one valid objective, and each approach naming objectives of
          // this task.
          const isTaskPlayable = (taskRow) => {
            if (rowValue(taskRow, 'goal_text') === '') return false;
            const taskId = rowValue(taskRow, 'task_id');
            if (!taskId) return false;
            const taskObjectives = (objectivesByTask.get(taskId) || [])
              .filter((row) => rowValue(row, 'objective_id') !== '');
            const validIds = new Set(taskObjectives
              .filter(isObjectiveValid)
              .map((row) => rowValue(row, 'objective_id')));
            if (taskObjectives.length === 0 || validIds.size === 0) return false;
            if (taskObjectives.some((row) => !isObjectiveValid(row))) return false;
            const taskApproaches = approachesByTask.get(taskId) || [];
            if (taskApproaches.length === 0) return true;
            return taskApproaches.every((approachRow) => {
              const ids = rowValue(approachRow, 'objective_ids')
                .split(',')
                .map((part) => part.trim())
                .filter(Boolean);
              return ids.length > 0 && ids.every((id) => validIds.has(id));
            });
          };
          const tasksInScene = (sceneRow) => {
            const sceneId = rowValue(sceneRow, 'scene_id');
            const chapterId = rowValue(sceneRow, 'chapter_id');
            return taskRows.filter((taskRow) => {
              const taskScene = rowValue(taskRow, 'scene_id');
              if (sceneId !== '') return taskScene === sceneId;
              return taskScene === '' && rowValue(taskRow, 'chapter_id') === chapterId;
            });
          };

          const fragment = document.createDocumentFragment();
          const heading = outlineEl('div', 'gm-storyline-wizard__collection-header');
          heading.append(
            outlineEl('h4', '', 'Chapters and scenes'),
            managerButton('Add chapter', 'add-chapter', {}, 'btn btn-secondary btn-sm'),
          );
          fragment.append(heading);
          fragment.append(outlineEl(
            'p',
            'gm-storyline-wizard__outline-meta',
            'Chapters hold ordered scenes. Delete is blocked while a chapter still contains scenes unless they are reassigned.',
          ));

          const chapterIds = new Set(chapters.map((row) => rowValue(row, 'chapter_id')));
          chapters.forEach((chapterRow, chapterIndex) => {
            const chapterId = rowValue(chapterRow, 'chapter_id');
            const chapterScenes = scenes.filter((sceneRow) => rowValue(sceneRow, 'chapter_id') === chapterId);
            const chapterCard = outlineEl('article', 'gm-storyline-wizard__chapter-card');
            chapterCard.setAttribute('data-chapter-card', '');
            chapterCard.setAttribute('data-chapter-id', chapterId);
            const chapterHeader = outlineEl('header', 'gm-storyline-wizard__chapter-header');
            chapterHeader.append(
              outlineEl('strong', 'gm-storyline-wizard__chapter-title', managerChapterLabel(chapterRow, chapterIndex)),
              outlineEl('span', 'gm-storyline-wizard__outline-meta', `${chapterScenes.length} scene${chapterScenes.length === 1 ? '' : 's'}`),
              managerButton('Add scene', 'add-scene', { 'data-chapter-index': chapterIndex }),
              managerButton('Rename', 'rename-chapter', { 'data-chapter-index': chapterIndex }),
              managerButton('Move up', 'move-chapter-up', { 'data-chapter-index': chapterIndex }),
              managerButton('Move down', 'move-chapter-down', { 'data-chapter-index': chapterIndex }),
              managerButton('Delete', 'delete-chapter', { 'data-chapter-index': chapterIndex }),
            );
            chapterCard.append(chapterHeader);

            if (editingChapterIndex === chapterIndex) {
              const editor = outlineEl('div', 'gm-storyline-wizard__manager-fields');
              [['title', 'Chapter title'], ['summary', 'Chapter summary'], ['themes', 'Themes (comma separated)']].forEach(([key, label]) => {
                const field = outlineEl('label', 'gm-storyline-wizard__card-field');
                field.append(outlineEl('span', '', label));
                const input = document.createElement('input');
                input.type = 'text';
                input.className = 'form-text';
                input.value = rowValue(chapterRow, key);
                input.setAttribute('data-manager-field', key);
                input.setAttribute('data-chapter-index', String(chapterIndex));
                input.setAttribute('data-manager-focus', `chapter:${chapterIndex}:${key}`);
                field.append(input);
                editor.append(field);
              });
              editor.append(managerButton('Done', 'rename-chapter', { 'data-chapter-index': chapterIndex }, 'btn btn-primary btn-sm'));
              chapterCard.append(editor);
            }

            if (blockedDeleteChapterIndex === chapterIndex) {
              const notice = outlineEl('div', 'gm-storyline-wizard__manager-notice');
              notice.setAttribute('data-chapter-delete-blocked', '');
              notice.append(outlineEl(
                'p',
                '',
                `“${managerChapterLabel(chapterRow, chapterIndex)}” still contains ${chapterScenes.length} scene(s). Reassign them to another chapter before deleting it.`,
              ));
              const actions = outlineEl('div', 'gm-storyline-wizard__card-actions');
              const reassign = document.createElement('select');
              reassign.className = 'form-select';
              reassign.setAttribute('data-manager-reassign', '');
              reassign.append(new Option('Choose a chapter…', ''));
              chapters.forEach((otherRow, otherIndex) => {
                if (otherIndex === chapterIndex) return;
                reassign.append(new Option(managerChapterLabel(otherRow, otherIndex), String(otherIndex)));
              });
              actions.append(
                reassign,
                managerButton('Reassign scenes and delete', 'reassign-delete', {}, 'btn btn-primary btn-sm'),
                managerButton('Cancel', 'cancel-delete'),
              );
              notice.append(actions);
              chapterCard.append(notice);
            }

            const sceneList = outlineEl('div', 'gm-storyline-wizard__scene-list');
            chapterScenes.forEach((sceneRow) => {
              const sceneIndexInRows = scenes.indexOf(sceneRow);
              sceneList.append(renderSceneCard(
                sceneRow,
                sceneIndexInRows,
                chapters,
                scenes,
                taskRows,
                isTaskPlayable,
                tasksInScene,
              ));
            });
            if (chapterScenes.length === 0) {
              sceneList.append(outlineEl('p', 'gm-storyline-wizard__outline-meta', 'No scenes in this chapter yet.'));
            }
            chapterCard.append(sceneList);
            fragment.append(chapterCard);
          });

          const orphanScenes = scenes.filter((sceneRow) => !chapterIds.has(rowValue(sceneRow, 'chapter_id')));
          if (orphanScenes.length > 0) {
            const orphanCard = outlineEl('article', 'gm-storyline-wizard__chapter-card gm-storyline-wizard__chapter-card--unassigned');
            const orphanHeader = outlineEl('header', 'gm-storyline-wizard__chapter-header');
            orphanHeader.append(
              outlineEl('strong', 'gm-storyline-wizard__chapter-title', 'Scenes without a chapter'),
              outlineEl('span', 'gm-storyline-wizard__outline-meta', `${orphanScenes.length} scene(s)`),
            );
            orphanCard.append(orphanHeader);
            const orphanList = outlineEl('div', 'gm-storyline-wizard__scene-list');
            orphanScenes.forEach((sceneRow) => {
              const sceneIndexInRows = scenes.indexOf(sceneRow);
              orphanList.append(renderSceneCard(
                sceneRow,
                sceneIndexInRows,
                chapters,
                scenes,
                taskRows,
                isTaskPlayable,
                tasksInScene,
              ));
            });
            orphanCard.append(orphanList);
            fragment.append(orphanCard);
          }

          if (chapters.length === 0 && scenes.length === 0) {
            fragment.append(outlineEl('p', 'gm-storyline-wizard__outline-meta', 'No chapters or scenes yet. Add a chapter to begin.'));
          }

          manager.replaceChildren(fragment);
          if (focusKey) {
            const next = manager.querySelector(`[data-manager-focus="${focusKey}"]`);
            if (next) {
              next.focus();
              if (next instanceof HTMLInputElement) {
                try {
                  next.setSelectionRange(next.value.length, next.value.length);
                } catch (error) {
                  // Non-text inputs cannot select a range.
                }
              }
            }
            scheduleQuestOutline();
          }
        }

        function scheduleChapterSceneManager() {
          clearTimeout(chapterSceneManagerTimer);
          chapterSceneManagerTimer = setTimeout(renderChapterSceneManager, 150);
        }

        function renderQuestOutline() {
          if (!questOutlineEl) {
            return;
          }
          wizard.querySelectorAll('[data-nested-quest-card]').forEach((card) => card.remove());
          const focusKey = questOutlineEl.contains(document.activeElement) ? document.activeElement.dataset.outlineFocus : null;
          const questRows = outlineRows('task_entries');
          const choiceRows = outlineRows('branch_choice_entries');
          const approachRows = outlineRows('approach_entries');
          const objectiveRows = outlineRows('objective_entries');
          const questIds = questRows.map((row) => rowValue(row, 'task_id')).filter(Boolean);
          const splitIds = (value) => String(value || '')
            .split(',').map((part) => part.trim()).filter(Boolean);
          const objectiveClaimCount = new Map();
          approachRows.forEach((row) => {
            splitIds(rowValue(row, 'objective_ids')).forEach((objectiveId) => {
              objectiveClaimCount.set(objectiveId, (objectiveClaimCount.get(objectiveId) || 0) + 1);
            });
          });
          const effectCount = (choiceId) => ['branch_actor_effect_entries', 'branch_environment_effect_entries', 'branch_storyline_effect_entries']
            .reduce((total, collection) => total + outlineRows(collection).filter((row) => choiceId !== '' && rowValue(row, 'choice_id') === choiceId).length, 0);
          const chapterRows = outlineRows('chapters');
          const sceneRows = outlineRows('scenes');
          const rowMatching = (rows, key, value) => (value ? rows.find((row) => rowValue(row, key) === value) : null);
          const sceneHostForQuest = (questRow) => {
            const sceneId = rowValue(questRow, 'scene_id');
            if (!sceneId || !chapterSceneManagerEl) {
              return null;
            }
            const sceneCard = Array.from(chapterSceneManagerEl.querySelectorAll('[data-scene-card]'))
              .find((card) => card.getAttribute('data-scene-id') === sceneId);
            return sceneCard?.querySelector('[data-scene-task-host]') || null;
          };
          const questLabelFor = (questRow) => {
            const taskId = rowValue(questRow, 'task_id');
            const goal = rowValue(questRow, 'goal_text');
            if (goal) return goal;
            const approach = approachRows.find((row) => rowValue(row, 'task_id') === taskId && (rowValue(row, 'label') || rowValue(row, 'outcome_label')));
            if (approach) return rowValue(approach, 'label') || rowValue(approach, 'outcome_label');
            if (!taskId) return '(new quest: give it an ID)';
            return humanizeOutlineId(taskId, 'Quest');
          };
          const taskLabelFor = (taskId) => {
            if (!taskId) return '';
            const row = rowMatching(questRows, 'task_id', taskId);
            return row ? questLabelFor(row) : humanizeOutlineId(taskId, 'Quest');
          };
          const choiceLabelFor = (choiceRow) => rowValue(choiceRow, 'label')
            || humanizeOutlineId(rowValue(choiceRow, 'choice_id'), 'Unnamed choice');
          const choiceLabelForId = (choiceId) => {
            const row = rowMatching(choiceRows, 'choice_id', choiceId);
            return row ? choiceLabelFor(row) : humanizeOutlineId(choiceId, 'Unknown choice');
          };
          const approachLabelForId = (approachId) => {
            const row = rowMatching(approachRows, 'approach_id', approachId);
            const label = row ? (rowValue(row, 'label') || rowValue(row, 'outcome_label')) : '';
            return label || humanizeOutlineId(approachId, 'Unknown way');
          };
          const objectiveLabelFor = (objectiveRow) => rowValue(objectiveRow, 'description')
            || humanizeOutlineId(rowValue(objectiveRow, 'objective_id'), 'Unnamed objective');
          const objectiveLabelForId = (objectiveId) => {
            const row = rowMatching(objectiveRows, 'objective_id', objectiveId);
            return row ? objectiveLabelFor(row) : humanizeOutlineId(objectiveId, 'Unknown objective');
          };
          const sceneLabelFor = (sceneRow) => rowValue(sceneRow, 'title')
            || humanizeOutlineId(rowValue(sceneRow, 'scene_id'), 'Unnamed scene');
          const sceneLabelForId = (sceneId) => {
            const row = rowMatching(sceneRows, 'scene_id', sceneId);
            return row ? sceneLabelFor(row) : humanizeOutlineId(sceneId, 'Unknown scene');
          };
          const chapterLabelFor = (chapterRow, fallbackIndex) => rowValue(chapterRow, 'title')
            || humanizeOutlineId(rowValue(chapterRow, 'chapter_id'))
            || `Chapter ${fallbackIndex + 1}`;
          questOutlineEl.replaceChildren();

          questRows.forEach((questRow, questIndex) => {
            const questId = rowValue(questRow, 'task_id');
            const card = outlineEl('article', 'gm-storyline-wizard__outline-card');
            card.setAttribute('data-quest-card', questId);
            const header = document.createElement('header');
            const validation = outlineEl(
              'span',
              'gm-storyline-wizard__compact-object-score',
              `${objectValidationPercent('task', questId)}%`,
            );
            const taskSummary = validationCheckSummary('task', questId);
            if (taskSummary.total > 0 || taskSummary.outstanding.length > 0) {
              validation.setAttribute(
                'aria-label',
                taskSummary.total > 0
                  ? `${objectValidationPercent('task', questId)}% validation complete (${taskSummary.passed}/${taskSummary.total} checks passed)`
                  : `${objectValidationPercent('task', questId)}% validation complete (${taskSummary.warnings.length} warnings)`,
              );
              validation.title = validationCheckOutstandingText(taskSummary);
            }
            const questHeaderNodes = [];
            if (questId) {
              const questPreview = document.createElement('span');
              questPreview.className = 'gm-storyline-wizard__compact-object-preview gm-storyline-wizard__outline-object-preview';
              mountObjectPreview(questPreview, 'task', questId, objectValidationRow('task', questId), questLabelFor(questRow));
              questHeaderNodes.push(questPreview);
            }
            questHeaderNodes.push(
              outlineEl('strong', '', questLabelFor(questRow)),
              validation,
              outlineButton('Open quest editor', () => showRow(questRow)),
              outlineButton('Unlink', () => {
                questRow.remove();
                markDraftDirty();
                renderQuestOutline();
              }, 'btn btn-secondary btn-sm'),
            );
            header.append(...questHeaderNodes);
            if (taskSummary.checks.length) {
              header.append(renderValidationCheckDetails('task', taskSummary));
            }
            const attachedObjectives = questId
              ? objectiveRows.filter((row) => rowValue(row, 'task_id') === questId)
              : [];
            if (attachedObjectives.length) {
              const attachedApproachRows = questId
                ? approachRows.filter((row) => rowValue(row, 'task_id') === questId)
                : [];
              if (attachedApproachRows.length > 0) {
                // Ways below show the exact objective subset claimed by each
                // approach; show the task-level list only when no ways exist.
                header.append(outlineEl(
                  'span',
                  'gm-storyline-wizard__outline-meta',
                  `${attachedObjectives.length} completion objective${attachedObjectives.length === 1 ? '' : 's'} linked through the ways below`,
                ));
              } else {
              const objectiveList = document.createElement('div');
              objectiveList.className = 'gm-storyline-wizard__outline-objectives';
              attachedObjectives.forEach((objectiveRow) => {
                const objectiveId = rowValue(objectiveRow, 'objective_id');
                const objectiveLabel = objectiveLabelFor(objectiveRow);
                const line = document.createElement('div');
                line.className = 'gm-storyline-wizard__outline-objective';
                line.dataset.objectiveCard = objectiveId;
                const objectivePreview = document.createElement('span');
                objectivePreview.className = 'gm-storyline-wizard__compact-object-preview gm-storyline-wizard__outline-object-preview';
                mountObjectPreview(
                  objectivePreview,
                  'objective',
                  objectiveId,
                  objectValidationRow('objective', objectiveId),
                  objectiveLabel,
                );
                const objectivePercent = objectValidationPercent('objective', objectiveId);
                const objectiveSummary = validationCheckSummary('objective', objectiveId);
                const objectiveScore = outlineEl('span', 'gm-storyline-wizard__compact-object-score', `${objectivePercent}%`);
                if (objectiveSummary.total > 0 || objectiveSummary.outstanding.length > 0) {
                  objectiveScore.setAttribute(
                    'aria-label',
                    objectiveSummary.total > 0
                      ? `${objectivePercent}% validation complete (${objectiveSummary.passed}/${objectiveSummary.total} checks passed)`
                      : `${objectivePercent}% validation complete (${objectiveSummary.warnings.length} warnings)`,
                  );
                  objectiveScore.title = validationCheckOutstandingText(objectiveSummary);
                }
                line.append(objectivePreview, outlineEl('strong', '', objectiveLabel), objectiveScore);
                if (objectiveSummary.checks.length) {
                  line.append(renderValidationCheckDetails('objective', objectiveSummary));
                }
                objectiveList.append(line);
              });
              header.append(objectiveList);
              }
            }
            card.append(header);

            const goalText = rowValue(questRow, 'goal_text');
            const questFields = outlineEl('div', 'gm-storyline-wizard__card-fields');
            if (!questId) {
              questFields.append(boundField('Quest ID', questRow, 'task_id', `q${questIndex}:task_id`, { placeholder: 'clear-the-mill' }));
            }
            const chapterRowsForScene = chapterRows;
            const sceneRowsForScene = sceneRows;
            const sceneField = outlineEl('label', 'gm-storyline-wizard__card-field gm-storyline-wizard__card-field--wide');
            sceneField.append(outlineEl('span', '', 'Scene (grouped by chapter)'));
            const sceneSelect = document.createElement('select');
            sceneSelect.className = 'form-select';
            sceneSelect.setAttribute('data-task-scene-select', '');
            sceneSelect.dataset.outlineFocus = `q${questIndex}:scene_id`;
            sceneSelect.append(new Option('No scene', ''));
            chapterRowsForScene.forEach((chapterRow, chapterIdx) => {
              const chapterId = rowValue(chapterRow, 'chapter_id');
              const group = document.createElement('optgroup');
              group.label = chapterLabelFor(chapterRow, chapterIdx);
              sceneRowsForScene.forEach((sceneRow) => {
                if (rowValue(sceneRow, 'chapter_id') !== chapterId) return;
                const value = rowValue(sceneRow, 'scene_id');
                const label = sceneLabelFor(sceneRow);
                group.append(new Option(label, value));
              });
              if (group.children.length) sceneSelect.append(group);
            });
            const knownChapterIds = new Set(chapterRowsForScene.map((row) => rowValue(row, 'chapter_id')));
            const ungroupedScenes = sceneRowsForScene.filter((row) => !knownChapterIds.has(rowValue(row, 'chapter_id')));
            if (ungroupedScenes.length) {
              const group = document.createElement('optgroup');
              group.label = 'Unassigned scenes';
              ungroupedScenes.forEach((sceneRow) => {
                const value = rowValue(sceneRow, 'scene_id');
                group.append(new Option(sceneLabelFor(sceneRow), value));
              });
              sceneSelect.append(group);
            }
            const currentSceneId = rowValue(questRow, 'scene_id');
            if (currentSceneId && !sceneRowsForScene.some((row) => rowValue(row, 'scene_id') === currentSceneId)) {
              sceneSelect.append(new Option(`${sceneLabelForId(currentSceneId)} (missing scene)`, currentSceneId));
            }
            sceneSelect.value = currentSceneId;
            sceneSelect.addEventListener('change', () => {
              markDraftDirty();
              const chosenScene = outlineRows('scenes')
                .find((row) => sceneSelect.value !== '' && rowValue(row, 'scene_id') === sceneSelect.value);
              if (chosenScene) {
                const chosenChapterId = rowValue(chosenScene, 'chapter_id');
                if (chosenChapterId) setRowValue(questRow, 'chapter_id', chosenChapterId);
              }
              refreshObjectEditorLinks();
              scheduleChapterSceneManager();
            });
            sceneField.append(sceneSelect);
            questFields.append(sceneField);
            const createSceneActions = outlineEl('div', 'gm-storyline-wizard__card-actions');
            const createSceneButton = outlineButton('Create scene here', () => {
              const chapterRowsNow = outlineRows('chapters');
              const sceneRowsNow = outlineRows('scenes');
              let targetChapterId = rowValue(questRow, 'chapter_id') || (chapterRowsNow[0] ? rowValue(chapterRowsNow[0], 'chapter_id') : '') || '';
              if (!targetChapterId) {
                const allocateChapter = createIdentifierAllocator(chapterRowsNow.map((row) => rowValue(row, 'chapter_id')));
                targetChapterId = allocateChapter('chapter', 'chapter');
                const newChapterRow = addCollectionRow('chapters', {
                  chapter_id: targetChapterId,
                  order: chapterRowsNow.length + 1,
                  title: '',
                  summary: '',
                  themes: '',
                });
                if (newChapterRow?.parentElement) refreshRowOrder(newChapterRow.parentElement);
              }
              const allocateScene = createIdentifierAllocator(sceneRowsNow.map((row) => rowValue(row, 'scene_id')));
              const sceneId = allocateScene(`${rowValue(questRow, 'task_id') || 'quest'}-scene`, 'scene');
              const newSceneRow = addCollectionRow('scenes', {
                chapter_id: targetChapterId,
                scene_id: sceneId,
                order: sceneRowsNow.length + 1,
                title: '',
                trigger: sceneRowsNow.length === 0 ? 'storyline_entry' : 'previous_scene_complete',
                trigger_condition: '',
                room_ids: '',
              });
              if (newSceneRow?.parentElement) {
                refreshRowOrder(newSceneRow.parentElement);
              }
              setRowValue(questRow, 'scene_id', sceneId);
              if (targetChapterId) setRowValue(questRow, 'chapter_id', targetChapterId);
              markDraftDirty();
              refreshObjectEditorLinks();
              renderChapterSceneManager();
              renderQuestOutline();
            });
            createSceneButton.setAttribute('data-create-scene-here', '');
            createSceneActions.append(createSceneButton);
            questFields.append(createSceneActions);
            questFields.append(
              boundField('Goal — what the players are trying to achieve', questRow, 'goal_text', `q${questIndex}:goal_text`, {
                wide: true,
                placeholder: 'End the goblin threat to the mill',
                help: goalText ? '' : 'Leave empty for a quest that is finished by completing all of its objectives.',
              }),
            );
            if (goalText) {
              questFields.append(
                boundField('GM notes — never shown to players', questRow, 'gm_notes', `q${questIndex}:gm_notes`, { wide: true }),
              );
            }
            card.append(questFields);

            const own = questId ? approachRows.filter((row) => rowValue(row, 'task_id') === questId) : [];
            const ownChoices = questId ? choiceRows.filter((row) => rowValue(row, 'source_task_id') === questId) : [];
            // What this quest leads to, by the same rule the engine uses.
            if (questId) {
              const choiceTarget = (choiceRow) => {
                if (rowValue(choiceRow, 'terminal') === 'true') {
                  return '';
                }
                const target = rowValue(choiceRow, 'target_task_id');
                if (target) {
                  return target;
                }
                const linkedApproach = approachRows.find((row) => rowValue(row, 'approach_id') === rowValue(choiceRow, 'approach_id'));
                return linkedApproach && rowValue(linkedApproach, 'terminal') !== 'true'
                  ? rowValue(linkedApproach, 'target_task_id')
                  : '';
              };
              const leadsTo = (id) => {
                const choices = choiceRows.filter((row) => rowValue(row, 'source_task_id') === id);
                const wayTargets = approachRows
                  .filter((row) => rowValue(row, 'task_id') === id && rowValue(row, 'decision_choice_id') === '' && rowValue(row, 'terminal') !== 'true')
                  .map((row) => rowValue(row, 'target_task_id'))
                  .filter((target) => target && target !== id);
                if (choices.length) {
                  const targets = choices.map(choiceTarget).filter((target) => target && target !== id);
                  return { how: 'by its choices', ids: [...new Set([...targets, ...wayTargets])] };
                }
                const unlinkedWays = approachRows.filter((row) => rowValue(row, 'task_id') === id && rowValue(row, 'decision_choice_id') === '');
                if (unlinkedWays.length) {
                  return { how: 'by its ways', ids: [...new Set(wayTargets)] };
                }
                const row = questRows.find((candidate) => rowValue(candidate, 'task_id') === id);
                const written = String(rowValue(row, 'unlocks_to') || '').split(',').map((part) => part.trim()).filter(Boolean);
                if (written.length) {
                  return { how: 'set on this quest', ids: written };
                }
                const next = questIds[questIds.indexOf(id) + 1];
                return { how: 'next in the list', ids: next ? [next] : [] };
              };
              const next = leadsTo(questId);
              const before = questIds.filter((id) => id !== questId && leadsTo(id).ids.includes(questId));
              const anytime = choiceRows.filter((row) => rowValue(row, 'source_task_id') === '' && choiceTarget(row) === questId);
              const flow = outlineEl('div', 'gm-storyline-wizard__card-fields');
              flow.append(outlineEl('p', 'gm-storyline-wizard__outline-meta', [
                questIndex === 0 ? 'Starts the story.' : (before.length ? `Comes after: ${before.map(taskLabelFor).join(', ')}.` : (anytime.length ? '' : 'Nothing leads here.')),
                anytime.length ? `Opened at any time by: ${anytime.map(choiceLabelFor).join(', ')}.` : '',
                next.ids.length ? `Leads to: ${next.ids.map(taskLabelFor).join(', ')} (${next.how}).` : (next.how === 'by its choices' ? 'Its choices end the storyline.' : 'Leads nowhere further: finishing it ends the story.'),
              ].filter(Boolean).join(' ')));
              if (!ownChoices.length && !own.length) {
                flow.append(boundField('Leads to', questRow, 'unlocks_to', `q${questIndex}:unlocks_to`, {
                  placeholder: 'blank: the next quest in the list',
                  help: 'Quest IDs, comma separated. Only success opens what follows.',
                }));
              }
              if (before.length > 1) {
                flow.append(boundField('Several quests lead here', questRow, 'prerequisite_mode', `q${questIndex}:prerequisite_mode`, {
                  choices: [['any', 'Opens after any one of them'], ['all', 'Opens only after all of them']],
                }));
              }
              card.append(flow);
            }
            const ways = own;
            const decisions = ownChoices.filter((row) => {
              const approachId = rowValue(row, 'approach_id');
              return !approachId || !ways.some((wayRow) => rowValue(wayRow, 'approach_id') === approachId);
            });
            const leadsToChoices = [
              ...questIds.filter((id) => id !== questId).map((id) => [id, `Leads to ${taskLabelFor(id)}`]),
              ['', 'Ends the storyline'],
            ];
            const problems = [];
            const questObjectiveIds = objectiveRows
              .filter((row) => rowValue(row, 'task_id') === questId)
              .map((row) => rowValue(row, 'objective_id'))
              .filter(Boolean);
            const questObjectiveSet = new Set(questObjectiveIds);

            ways.forEach((wayRow) => {
              const wayId = rowValue(wayRow, 'approach_id');
              const name = rowValue(wayRow, 'label') || humanizeOutlineId(wayId) || 'A way';
              const linkedChoiceId = rowValue(wayRow, 'decision_choice_id');
              if (linkedChoiceId) {
                const linkedChoice = choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId);
                if (!linkedChoice) {
                  problems.push(`“${name}” links to decision choice “${choiceLabelForId(linkedChoiceId)}”, which does not exist.`);
                } else if (rowValue(linkedChoice, 'approach_id') !== wayId) {
                  problems.push(`“${name}” links to decision choice “${choiceLabelForId(linkedChoiceId)}”, but that choice does not point back at this way.`);
                }
              }
              if (!rowValue(wayRow, 'label')) problems.push('A way has no text for players.');
              if (!rowValue(wayRow, 'visibility')) problems.push(`“${name}” has no visibility for players.`);
              if (rowValue(wayRow, 'visibility') === 'discoverable') {
                const reveal = rowValue(wayRow, 'reveal_when');
                if (!reveal) {
                  problems.push(`“${name}” is hidden until discovered but has no “discovered when”.`);
                } else if (!parseApproachReveal(reveal)) {
                  problems.push(`“${name}” has a “discovered when” that is not objective:ID or event:TYPE:REF.`);
                }
              }
              if (!rowValue(wayRow, 'outcome_label')) problems.push(`“${name}” has no outcome text for players.`);
              splitIds(rowValue(wayRow, 'objective_ids')).forEach((objectiveId) => {
                if (!questObjectiveSet.has(objectiveId)) {
                  problems.push(`“${name}” names objective “${objectiveLabelForId(objectiveId)}”, which is not an objective of this quest.`);
                }
              });
            });
            ownChoices.forEach((choiceRow) => {
              const approachId = rowValue(choiceRow, 'approach_id');
              if (!approachId) return;
              const linkedWay = ways.find((row) => rowValue(row, 'approach_id') === approachId);
              if (!linkedWay) {
                problems.push(`A decision choice points at way “${approachLabelForId(approachId)}”, which this quest does not have.`);
              } else if (rowValue(linkedWay, 'decision_choice_id') !== rowValue(choiceRow, 'choice_id')) {
                problems.push(`A decision choice points at way “${approachLabelForId(approachId)}”, but that way does not point back at the choice.`);
              }
            });
            if (goalText && !ways.length) {
              problems.push('This goal has no way of achieving it. Add a way.');
            }
            if (goalText && ways.length && !ways.some((row) => rowValue(row, 'visibility') === 'known')) {
              problems.push('Players start with no known way forward. Make one way known.');
            }
            if (!goalText && ways.length) {
              problems.push('A way is authored for this quest, but this quest has no goal.');
            }
            if (goalText || ways.length) {
              if (!questObjectiveIds.length) {
                problems.push('This quest has no objectives. Add at least one objective in the Objectives list.');
              }
              questObjectiveIds.forEach((objectiveId) => {
                const count = objectiveClaimCount.get(objectiveId) || 0;
                if (count === 0) {
                  problems.push(`Objective “${objectiveLabelForId(objectiveId)}” is not named by any way of this quest.`);
                } else if (count > 1) {
                  problems.push(`Objective “${objectiveLabelForId(objectiveId)}” is named by more than one way; each objective belongs to one way.`);
                }
              });
            }

            if (goalText || ways.length) {
              card.append(outlineEl('h5', '', 'Ways of achieving it (any one)'));
              ways.forEach((wayRow) => {
                const index = approachRows.indexOf(wayRow);
                const wayVisibility = rowValue(wayRow, 'visibility');
                const way = outlineEl('div', `gm-storyline-wizard__way gm-storyline-wizard__way--${wayVisibility}`);
                const fields = outlineEl('div', 'gm-storyline-wizard__card-fields');
                fields.append(
                  boundField('Way, as players read it', wayRow, 'label', `w${index}:label`, { wide: true, placeholder: 'Persuade Chief Grubnak to leave' }),
                  boundField('Who knows about it', wayRow, 'visibility', `w${index}:visibility`, { choices: visibilityChoices }),
                );
                if (wayVisibility === 'discoverable') {
                  fields.append(boundField('Discovered when', wayRow, 'reveal_when', `w${index}:reveal_when`, {
                    placeholder: 'event:interact:captured_goblin',
                    help: 'objective:ID (that objective completes) or event:TYPE:REF (for example event:interact:actor-id).',
                  }));
                }
                fields.append(
                  boundField('Achieved by objectives', wayRow, 'objective_ids', `w${index}:objective_ids`, {
                    placeholder: 'blank: the Game Master judges it',
                    help: 'Objective IDs of this quest, comma separated.',
                  }),
                  boundField('Outcome players read afterwards', wayRow, 'outcome_label', `w${index}:outcome_label`, { wide: true, placeholder: 'The goblins left peacefully' }),
                  boundField('Reward XP', wayRow, 'reward_xp', `w${index}:reward_xp`, { type: 'number', placeholder: 'quest reward' }),
                  boundField('Reward gold', wayRow, 'reward_gold', `w${index}:reward_gold`, { type: 'number', placeholder: 'quest reward' }),
                );
                const linkedChoiceId = rowValue(wayRow, 'decision_choice_id');
                const linkedChoice = linkedChoiceId
                  ? choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId)
                  : null;
                const linkedObjectiveRows = splitIds(rowValue(wayRow, 'objective_ids'))
                  .map((objectiveId) => rowMatching(objectiveRows, 'objective_id', objectiveId))
                  .filter(Boolean);
                const criteria = outlineEl('section', 'gm-storyline-wizard__story-node gm-storyline-wizard__story-node--objectives');
                criteria.append(outlineEl('h6', '', 'Completion objectives'));
                if (linkedObjectiveRows.length === 0) {
                  criteria.append(outlineEl(
                    'p',
                    'gm-storyline-wizard__outline-meta',
                    'No objective is assigned to this way yet. Without one, the game cannot tell when this way completes.',
                  ));
                } else {
                  linkedObjectiveRows.forEach((objectiveRow) => {
                    const objectiveId = rowValue(objectiveRow, 'objective_id');
                    const objectiveLine = outlineEl('div', 'gm-storyline-wizard__story-objective');
                    objectiveLine.append(
                      outlineEl('strong', '', objectiveLabelFor(objectiveRow)),
                      outlineEl(
                        'span',
                        'gm-storyline-wizard__outline-meta',
                        `${rowValue(objectiveRow, 'type') || 'objective'} · ${rowValue(objectiveRow, 'location_id') || rowValue(objectiveRow, 'target') || rowValue(objectiveRow, 'item') || 'completion target needed'}`,
                      ),
                      outlineButton('Edit objective', () => showRow(objectiveRow)),
                    );
                    objectiveLine.dataset.objectiveCard = objectiveId;
                    criteria.append(objectiveLine);
                  });
                }
                way.append(criteria);
                const leadsTo = boundField('Then', wayRow, 'target_task_id', `w${index}:target_task_id`, {
                  choices: leadsToChoices,
                  onInput: (value) => {
                    setRowValue(wayRow, 'terminal', value === '' ? 'true' : 'false');
                    const linkedChoice = linkedChoiceId
                      ? choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId)
                      : null;
                    if (linkedChoice) {
                      setRowValue(linkedChoice, 'target_task_id', value);
                      setRowValue(linkedChoice, 'terminal', value === '' ? 'true' : 'false');
                    }
                  },
                });
                leadsTo.querySelector('select').value = rowValue(wayRow, 'terminal') === 'true' ? '' : rowValue(wayRow, 'target_task_id');
                fields.append(leadsTo);
                way.append(fields);

                const branch = outlineEl('section', 'gm-storyline-wizard__story-node gm-storyline-wizard__story-node--branch');
                branch.append(outlineEl('h6', '', 'Branch / trigger and effects'));
                if (linkedChoice) {
                  const triggerText = rowValue(linkedChoice, 'trigger_type')
                    || (rowValue(linkedChoice, 'trigger_when') ? 'story state' : 'decision');
                  const sourceObjectiveId = rowValue(linkedChoice, 'trigger_source_id');
                  branch.append(
                    outlineEl('strong', '', choiceLabelFor(linkedChoice)),
                    outlineEl(
                      'p',
                      'gm-storyline-wizard__outline-meta',
                      `${triggerText}${sourceObjectiveId ? ` when “${objectiveLabelForId(sourceObjectiveId)}” completes` : ' · trigger source still needed'}. ${effectCount(linkedChoiceId)} effect(s).`,
                    ),
                    outlineButton('Edit branch', () => showRow(linkedChoice)),
                  );
                } else {
                  branch.append(outlineEl(
                    'p',
                    'gm-storyline-wizard__outline-meta',
                    'No branch is linked. Completing this way follows its “Then / outcome” target directly.',
                  ));
                }
                way.append(branch);

                const actions = outlineEl('div', 'gm-storyline-wizard__card-actions');
                const consequences = linkedChoiceId ? effectCount(linkedChoiceId) : 0;
                actions.append(
                  outlineEl('span', 'gm-storyline-wizard__outline-meta', linkedChoiceId ? (consequences ? `${consequences} consequence(s) authored` : 'No consequences authored') : 'No linked story decision'),
                  outlineButton('All fields', () => showRow(wayRow)),
                );
                if (linkedChoiceId) {
                  actions.append(outlineButton('Unlink decision', () => {
                    const linkedChoice = choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId);
                    if (linkedChoice) setRowValue(linkedChoice, 'approach_id', '');
                    setRowValue(wayRow, 'decision_choice_id', '');
                    markDraftDirty();
                    renderQuestOutline();
                  }));
                }
                actions.append(outlineButton('Delete', () => {
                  if (linkedChoiceId) {
                    const linkedChoice = choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId);
                    if (linkedChoice) setRowValue(linkedChoice, 'approach_id', '');
                  }
                  wayRow.remove();
                  markDraftDirty();
                  renderQuestOutline();
                }));
                way.append(actions);
                card.append(way);
              });
            }
            problems.forEach((problem) => card.append(outlineEl('p', 'gm-storyline-wizard__outline-problem', `⚠ ${problem}`)));

            const orphanApproaches = approachRows.filter((row) => {
              const approachId = rowValue(row, 'approach_id');
              const taskId = rowValue(row, 'task_id');
              return approachId !== '' && !questIds.includes(taskId);
            });
            if (orphanApproaches.length) {
              card.append(outlineEl('h5', '', 'Ways not attached to a quest'));
              orphanApproaches.forEach((wayRow) => {
                const line = outlineEl('div', 'gm-storyline-wizard__card-actions');
                line.append(
                  outlineEl('strong', '', rowValue(wayRow, 'label') || humanizeOutlineId(rowValue(wayRow, 'approach_id'), 'Unnamed way')),
                  outlineEl('span', 'gm-storyline-wizard__outline-meta', `quest ${taskLabelFor(rowValue(wayRow, 'task_id')) || '?'}`),
                  outlineButton('All fields', () => showRow(wayRow)),
                  outlineButton('Delete', () => {
                    const linkedChoiceId = rowValue(wayRow, 'decision_choice_id');
                    if (linkedChoiceId) {
                      const linkedChoice = choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId);
                      if (linkedChoice) setRowValue(linkedChoice, 'approach_id', '');
                    }
                    wayRow.remove();
                    markDraftDirty();
                    renderQuestOutline();
                  }),
                );
                card.append(line);
              });
            }

            const orphanObjectives = objectiveRows.filter((row) => {
              const objectiveId = rowValue(row, 'objective_id');
              const taskId = rowValue(row, 'task_id');
              return objectiveId !== '' && !questIds.includes(taskId);
            });
            if (orphanObjectives.length) {
              card.append(outlineEl('h5', '', 'Objectives not attached to a quest'));
              orphanObjectives.forEach((objectiveRow) => {
                const line = outlineEl('div', 'gm-storyline-wizard__card-actions');
                const orphanId = rowValue(objectiveRow, 'objective_id');
                const orphanLabel = objectiveLabelFor(objectiveRow);
                const orphanPreview = document.createElement('span');
                orphanPreview.className = 'gm-storyline-wizard__compact-object-preview gm-storyline-wizard__outline-object-preview';
                mountObjectPreview(orphanPreview, 'objective', orphanId, objectValidationRow('objective', orphanId), orphanLabel);
                const orphanPercent = objectValidationPercent('objective', orphanId);
                const orphanSummary = validationCheckSummary('objective', orphanId);
                const orphanScore = outlineEl('span', 'gm-storyline-wizard__compact-object-score', `${orphanPercent}%`);
                if (orphanSummary.total > 0 || orphanSummary.outstanding.length > 0) {
                  orphanScore.setAttribute(
                    'aria-label',
                    orphanSummary.total > 0
                      ? `${orphanPercent}% validation complete (${orphanSummary.passed}/${orphanSummary.total} checks passed)`
                      : `${orphanPercent}% validation complete (${orphanSummary.warnings.length} warnings)`,
                  );
                  orphanScore.title = validationCheckOutstandingText(orphanSummary);
                }
                line.append(
                  orphanPreview,
                  outlineEl('strong', '', orphanLabel),
                  outlineEl('span', 'gm-storyline-wizard__outline-meta', `objective ${objectiveLabelForId(orphanId) || '?'}; quest ${taskLabelFor(rowValue(objectiveRow, 'task_id')) || '?'}`),
                  orphanScore,
                  outlineButton('All fields', () => showRow(objectiveRow)),
                  outlineButton('Delete', () => {
                    objectiveRow.remove();
                    markDraftDirty();
                    renderQuestOutline();
                  }),
                );
                if (orphanSummary.checks.length) {
                  line.append(renderValidationCheckDetails('objective', orphanSummary));
                }
                card.append(line);
              });
            }

            if (questId && goalText) {
              card.append(outlineButton('Add a way', () => {
                const nextQuestId = questIds[questIds.indexOf(questId) + 1] || '';
                const allocate = createIdentifierAllocator(approachRows.map((row) => rowValue(row, 'approach_id')));
                const approachId = allocate(`${questId}-way`, `${questId}-way`);
                addCollectionRow('approach_entries', {
                  approach_id: approachId,
                  task_id: questId,
                  visibility: 'known',
                  label: '',
                  outcome_label: '',
                  objective_ids: '',
                  target_task_id: nextQuestId,
                  terminal: nextQuestId ? 'false' : 'true',
                  decision_choice_id: '',
                });
                markDraftDirty();
                renderQuestOutline();
              }, 'btn btn-primary btn-sm'));
            }

            if (decisions.length) {
              card.append(outlineEl('h5', '', 'Other story decisions on this quest'));
              const choiceTargetForDecision = (choiceRow) => {
                if (rowValue(choiceRow, 'terminal') === 'true') {
                  return '';
                }
                const target = rowValue(choiceRow, 'target_task_id');
                if (target) {
                  return target;
                }
                const choiceId = rowValue(choiceRow, 'choice_id');
                const linkedApproach = approachRows.find((row) =>
                  rowValue(row, 'decision_choice_id') === choiceId
                  || rowValue(row, 'decision_choice_id') === rowValue(choiceRow, 'decision_choice_id')
                );
                return linkedApproach && rowValue(linkedApproach, 'terminal') !== 'true'
                  ? rowValue(linkedApproach, 'target_task_id')
                  : '';
              };
              decisions.forEach((choiceRow) => {
                const line = outlineEl('div', 'gm-storyline-wizard__card-actions');
                line.append(
                  outlineEl('strong', '', choiceLabelFor(choiceRow)),
                  outlineEl('span', 'gm-storyline-wizard__outline-meta', `decision ${humanizeOutlineId(rowValue(choiceRow, 'decision_id')) || '?'}; ${rowValue(choiceRow, 'terminal') === 'true' ? 'ends the storyline' : `leads to ${taskLabelFor(choiceTargetForDecision(choiceRow)) || '?'}`}`),
                  outlineButton('All fields', () => showRow(choiceRow)),
                );
                if (goalText) {
                  line.append(outlineButton('Make this a way of achieving the goal', () => {
                    const allocate = createIdentifierAllocator(approachRows.map((row) => rowValue(row, 'approach_id')));
                    const choiceId = rowValue(choiceRow, 'choice_id');
                    const approachId = allocate(`${questId}-${choiceId || 'way'}`, `${questId}-way`);
                    addCollectionRow('approach_entries', {
                      approach_id: approachId,
                      task_id: questId,
                      label: rowValue(choiceRow, 'label'),
                      visibility: 'known',
                      outcome_label: '',
                      objective_ids: '',
                      target_task_id: rowValue(choiceRow, 'target_task_id'),
                      terminal: rowValue(choiceRow, 'terminal') === 'true' ? 'true' : 'false',
                      decision_choice_id: choiceId,
                    });
                    setRowValue(choiceRow, 'approach_id', approachId);
                    markDraftDirty();
                    renderQuestOutline();
                  }));
                }
                card.append(line);
              });
            }
            const sceneHost = sceneHostForQuest(questRow);
            if (sceneHost) {
              card.classList.add('gm-storyline-wizard__outline-card--nested');
              card.setAttribute('data-nested-quest-card', '');
              sceneHost.querySelectorAll('.gm-storyline-wizard__outline-meta').forEach((note) => {
                if (note.parentElement === sceneHost) note.remove();
              });
              sceneHost.append(card);
            } else {
              questOutlineEl.append(card);
            }
          });

          if (!questOutlineEl.querySelector('[data-quest-card]')) {
            questOutlineEl.append(outlineEl(
              'p',
              'gm-storyline-wizard__outline-meta',
              'No unassigned goals. All goals are shown inside their scenes above.',
            ));
          }
          questOutlineEl.append(outlineButton('Add a quest', () => {
            const row = addCollectionRow('task_entries');
            markDraftDirty();
            renderQuestOutline();
            questOutlineEl.querySelector(`[data-outline-focus="q${outlineRows('task_entries').indexOf(row)}:task_id"]`)?.focus();
          }, 'btn btn-primary btn-sm'));

          if (focusKey) {
            wizard.querySelector(`[data-outline-focus="${focusKey}"]`)?.focus();
          }
        }
        let questOutlineTimer = null;
        const scheduleQuestOutline = () => {
          clearTimeout(questOutlineTimer);
          questOutlineTimer = setTimeout(renderQuestOutline, 150);
        };
        ['task_entries', 'approach_entries', 'objective_entries', 'branch_choice_entries', 'branch_actor_effect_entries', 'branch_environment_effect_entries', 'branch_storyline_effect_entries'].forEach((collection) => {
          const target = wizard.querySelector(`[data-rows="${collection}"]`);
          if (target) {
            new MutationObserver(scheduleQuestOutline).observe(target, { childList: true });
          }
        });
        // A finished edit (leaving a field, picking an option) redraws the
        // cards; typing does not, so the field being typed in keeps its caret.
        wizard.addEventListener('change', scheduleQuestOutline);
        renderChapterSceneManager();
        renderQuestOutline();
        ['chapters', 'scenes', 'task_entries'].forEach((collection) => {
          const target = wizard.querySelector(`[data-rows="${collection}"]`);
          if (target) {
            new MutationObserver(scheduleChapterSceneManager).observe(target, { childList: true });
          }
        });

        wizard.addEventListener('input', (event) => {
          // Typing in a row redraws the cards; typing in a card must not.
          if (!(questOutlineEl && questOutlineEl.contains(document.activeElement))) {
            scheduleQuestOutline();
          }
          if (event.target instanceof Element && event.target.closest('[data-rows="chapters"], [data-rows="scenes"]')) {
            scheduleChapterSceneManager();
          }
          if (event.target instanceof Element && event.target.closest('.gm-storyline-wizard__row') && activeStep === maxStep) {
            refreshPreview();
          }
          if (event.target instanceof Element && event.target.closest('.gm-storyline-wizard__row')) {
            const row = event.target.closest('.gm-storyline-wizard__row');
            const collection = row.closest('[data-rows]')?.getAttribute('data-rows');
            updateCollectionRowHeadline(collection, row);
            markDraftDirty();
            refreshObjectEditorLinks();
          }
        });
        wizard.addEventListener('change', (event) => {
          if (event.target instanceof Element && event.target.matches('[data-defer-check]')) {
            markDraftDirty();
          }
          const row = event.target instanceof Element
            ? event.target.closest('.gm-storyline-wizard__row')
            : null;
          if (row) {
            updateCollectionRowHeadline(row.closest('[data-rows]')?.getAttribute('data-rows'), row);
          }
          if (row && event.target instanceof Element && row.closest('[data-rows]')?.getAttribute('data-rows') === 'objective_entries') {
            if (event.target.matches('select[data-col-field="type"]')) {
              syncObjectiveTypeFields(row, { clear: true });
            } else if (event.target.matches('select[data-col-field="location"], select[data-col-field="destination"]')) {
              setFieldValue(rowField(row, 'location_id'), '');
              if (!fieldValue(rowField(row, 'location')).trim()) {
                setFieldValue(rowField(row, 'wayfinding_hint'), '');
              }
              syncObjectiveTypeFields(row, { clear: false });
            } else if (event.target.matches('select[data-col-field="target"]')) {
              if (!fieldValue(rowField(row, 'target')).trim()) {
                ['target_label', 'target_aliases', 'requires_check'].forEach((key) => setFieldValue(rowField(row, key), ''));
              }
              syncObjectiveTypeFields(row, { clear: false });
            }
          }
          scheduleChapterSceneManager();
          if (event.target instanceof Element && event.target.matches('select[data-reference-key], input[data-col-field], textarea[data-col-field]')) {
            refreshObjectEditorLinks();
          }
        });
        [['[data-defer-all]', true], ['[data-restore-all]', false]].forEach(([selector, checked]) => {
          wizard.querySelector(selector)?.addEventListener('click', () => {
            wizard.querySelectorAll('[data-defer-check]').forEach((field) => {
              field.checked = checked;
            });
            markDraftDirty();
          });
        });

        draftCreateBtn?.addEventListener('click', () => createDraft(true));
        draftPicker?.addEventListener('change', () => {
          const selectedValue = String(draftPicker.value || '');
          if (selectedValue.startsWith('draft:')) {
            loadDraftById(selectedValue.slice(6));
          } else if (selectedValue.startsWith('template:')) {
            createDraft(false, selectedValue.slice(9));
          }
        });
        draftRevisionPicker?.addEventListener('change', () => {
          const selectedRevision = Number(draftRevisionPicker.value || 0);
          if (selectedRevision > 0) {
            loadDraftRevision(selectedRevision);
          } else if (draftId) {
            loadDraftById(draftId);
          }
        });
        draftDeleteBtn?.addEventListener('click', deleteCurrentDraft);
        draftSaveBtn?.addEventListener('click', async () => {
          await saveDraft();
          await initAssistant(false);
        });
        validateBtn?.addEventListener('click', () => validateTemplateDraft());
        publishBtn?.addEventListener('click', () => publishTemplate());

        if (assistantSend && assistantInput) {
          const submitAssistantMessage = () => {
            if (assistantBusy) {
              return;
            }
            const message = assistantInput.value;
            if (!message.trim()) {
              return;
            }
            rememberEditorGmMessage(assistantInput);
            assistantInput.value = '';
            askAssistant(message);
          };
          assistantSend.addEventListener('click', submitAssistantMessage);
          bindEditorGmComposer(assistantInput, submitAssistantMessage);
        }

        Object.entries(initialFields).forEach(([key, value]) => {
          const field = wizard.querySelector(`[data-field="${key}"]`);
          if (!field) {
            return;
          }
          if (Array.isArray(value)) {
            setFieldValue(field, value.join('\n'));
            return;
          }
          setFieldValue(field, value == null ? '' : String(value));
        });

        Object.keys(collections).forEach((collection) => {
          if (collection === 'approach_entries') return;
          const exists = wizard.querySelector(`[data-rows="${collection}"] .gm-storyline-wizard__row`);
          if (!exists) {
            addCollectionRow(collection, {});
          }
        });

        initAssistant();
        setDraftStatus('No draft loaded');
        setPublishStatus('');
        renderValidationResult(null);
        refreshPreview();
        refreshObjectEditorLinks();
        const params = new URLSearchParams(window.location.search);
        refreshDraftPicker().catch((error) => setDraftStatus(`Draft list failed: ${error.message}`));
        const existingDraftId = (params.get('draft_id') || '').trim();
        const requestedRevision = Number(params.get('revision') || 0);
        if (existingDraftId) {
          loadDraftById(existingDraftId, requestedRevision > 0 ? requestedRevision : null);
        } else if ((params.get('template_id') || '').trim() && draftsSettings.createUrl) {
          createDraft();
        } else {
          setStorylineLoadState('Create or load a storyline to begin.', 'idle');
        }

        activateStep(1);
        window.addEventListener('focus', refreshStatusOnReturn);
        document.addEventListener('visibilitychange', () => {
          if (document.visibilityState === 'visible') {
            refreshStatusOnReturn();
          }
        });
        window.addEventListener('online', () => {
          nextDraftStatusRetryAt = 0;
          refreshStatusOnReturn();
        });
        window.addEventListener('beforeunload', (event) => {
          if (!draftDirty) {
            return;
          }
          event.preventDefault();
          event.returnValue = '';
        });
      });
    },
  };
})(Drupal, once, drupalSettings);
