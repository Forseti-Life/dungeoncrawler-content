import {
  appendEditorGmMessage,
  bindEditorGmComposer,
  bindEditorGmPrompts,
  buildEditorGmRequest,
  describeEditorGmToolCall,
  parseEditorGmMessage,
  rememberEditorGmMessage,
  renderEditorGmClarification,
  renderEditorGmProposal,
  renderEditorGmToolCalls,
  renderEditorGmToolset,
  restoreEditorGmConversation,
  selectEditorGmTool,
} from './v2/editor/EditorGmChatClient.js?v=20261221-chat-history-1';

(function (Drupal, drupalSettings, once) {
  'use strict';

  const INSTITUTION_FIELDS = [
    'domain',
    'name',
    'description',
    'purpose',
    'background',
    'seat_id',
    'leader_actor_id',
    'parent_institution_id',
  ];

  class InstitutionEditorController {
    constructor(root, settings) {
      this.root = root;
      this.settings = {
        draftId: String(settings.draftId || ''),
        institutionId: String(settings.institutionId || ''),
        loadUrl: String(settings.loadUrl || ''),
        saveUrl: String(settings.saveUrl || ''),
        csrfToken: String(settings.csrfToken || ''),
        gmDescribeUrl: String(settings.gmDescribeUrl || ''),
        gmExecuteUrl: String(settings.gmExecuteUrl || ''),
      };
      if (!this.settings.loadUrl || !this.settings.saveUrl) {
        throw new Error('institution_editor_urls_missing');
      }
      if (!this.settings.csrfToken) {
        throw new Error('institution_editor_csrf_token_missing');
      }
      this.payload = null;
      this.revision = 0;
      this.institution = null;
      this._handlers = [];
      this._busy = false;
      this._gm = { context: null, manifest: null, proposal: null };
      this._conversationRestored = false;
      this._cacheDom();
    }

    _cacheDom() {
      const q = (selector) => this.root.querySelector(selector);
      this._dom = {
        form: q('[data-institution-editor-form]'),
        status: q('[data-institution-editor-status]'),
        stances: q('[data-institution-stances]'),
        stancesEmpty: q('[data-institution-stances-empty]'),
        stanceTemplate: q('[data-institution-stance-template]'),
        addStance: q('[data-institution-add-stance]'),
        gmState: q('[data-institution-editor-gm-state]'),
        gmTranscript: q('[data-institution-editor-gm-transcript]'),
        gmInput: q('[data-institution-editor-gm-input]'),
        gmForm: q('[data-institution-editor-gm-form]'),
        gmContext: q('[data-institution-editor-gm-context]'),
        gmTools: q('[data-institution-editor-gm-tools]'),
        gmPlan: q('[data-institution-editor-gm-plan]'),
        gmPlanList: q('[data-institution-editor-gm-plan-list]'),
      };
      Object.entries(this._dom).forEach(([key, element]) => {
        if (!element) {
          throw new Error(`institution_editor_dom_missing:${key}`);
        }
      });
      this._dom.fields = {};
      INSTITUTION_FIELDS.forEach((name) => {
        const field = q(`[data-institution-field="${name}"]`);
        if (!field) {
          throw new Error(`institution_editor_field_missing:${name}`);
        }
        this._dom.fields[name] = field;
      });
    }

    async init() {
      this._bindEvents();
      this._initGm();
      await this._loadDraft();
      if (this.settings.gmDescribeUrl) {
        await this._refreshGmContext();
      } else {
        this._setGmState('Game Master Agent endpoint is not configured.', 'error');
      }
    }

    destroy() {
      this._handlers.forEach(({ element, type, handler }) => {
        element.removeEventListener(type, handler);
      });
      this._handlers = [];
    }

    _on(element, type, handler) {
      element.addEventListener(type, handler);
      this._handlers.push({ element, type, handler });
    }

    _setStatus(text, level = 'info') {
      this._dom.status.textContent = text;
      this._dom.status.dataset.statusLevel = level;
    }

    async _readJsonResponse(response) {
      const payload = await response.json().catch(() => ({}));
      if (!response.ok || payload.error) {
        const error = new Error(payload.error?.message || `HTTP ${response.status}`);
        error.status = response.status;
        error.code = payload.error?.code;
        error.findings = payload.error?.findings;
        throw error;
      }
      return payload;
    }

    _formatError(error) {
      const detail = error?.findings ? ` ${JSON.stringify(error.findings)}` : '';
      return `${error.message}${error.code ? ` (${error.code})` : ''}${detail}`;
    }

    async _loadDraft() {
      this._setStatus('Loading institution draft…');
      const data = await this._fetchJson(this.settings.loadUrl).then((payload) => payload.data);
      this._hydrate(data);
      this._setStatus(`Loaded institution draft revision ${this.revision}.`, 'success');
    }

    _hydrate(data) {
      if (!data || typeof data.payload !== 'object' || data.payload === null) {
        throw new Error('institution_editor_draft_payload_missing');
      }
      this.payload = data.payload;
      this.revision = Number(data.revision || 0);
      const institutions = Array.isArray(this.payload?.objects?.institutions)
        ? this.payload.objects.institutions
        : [];
      const institution = institutions.find((item) => item?.institution_id === this.settings.institutionId);
      if (!institution) {
        throw new Error(`institution_not_found:${this.settings.institutionId}`);
      }
      this.institution = institution;
      this._populateFields(institution);
      this._populateStances(institution);
    }

    _ensureOption(select, value, label) {
      if (!value) return;
      const exists = Array.from(select.options).some((option) => option.value === value);
      if (!exists) {
        select.add(new Option(label || value, value));
      }
    }

    _populateFields(institution) {
      INSTITUTION_FIELDS.forEach((name) => {
        const element = this._dom.fields[name];
        const value = institution[name] ?? '';
        if (element.type === 'checkbox') {
          element.checked = value === true;
          return;
        }
        if (element.tagName === 'SELECT') {
          this._ensureOption(element, value, value);
        }
        element.value = value;
      });
    }

    _stanceRow(stance = {}) {
      const fragment = this._dom.stanceTemplate.content.cloneNode(true);
      const row = fragment.querySelector('[data-institution-stance]');
      if (!row) {
        throw new Error('institution_editor_stance_template_missing_row');
      }
      const toward = row.querySelector('[data-stance-toward]');
      const attitude = row.querySelector('[data-stance-attitude]');
      const reason = row.querySelector('[data-stance-reason]');
      if (!toward || !attitude || !reason) {
        throw new Error('institution_editor_stance_template_incomplete');
      }
      this._ensureOption(toward, stance.toward_institution_id || '', stance.toward_institution_id || '');
      toward.value = stance.toward_institution_id || '';
      attitude.value = stance.attitude || 'indifferent';
      reason.value = stance.reason || '';
      return row;
    }

    _populateStances(institution) {
      const stances = Array.isArray(institution.stances) ? institution.stances : [];
      this._dom.stances.replaceChildren();
      stances.forEach((stance) => {
        this._dom.stances.appendChild(this._stanceRow(stance));
      });
      this._syncStancesEmpty();
    }

    _syncStancesEmpty() {
      const rows = this._dom.stances.querySelectorAll('[data-institution-stance]');
      this._dom.stancesEmpty.hidden = rows.length > 0;
    }

    _collectStances() {
      return Array.from(this._dom.stances.querySelectorAll('[data-institution-stance]'))
        .map((row) => ({
          toward_institution_id: row.querySelector('[data-stance-toward]').value,
          attitude: row.querySelector('[data-stance-attitude]').value,
          reason: row.querySelector('[data-stance-reason]').value.trim(),
        }))
        .filter((stance) => stance.toward_institution_id);
    }

    _applyFormToInstitution() {
      if (!this.payload || !this.institution) {
        throw new Error('institution_not_loaded');
      }
      this.institution.domain = this._dom.fields.domain.value;
      this.institution.name = this._dom.fields.name.value.trim();
      this.institution.description = this._dom.fields.description.value.trim();
      this.institution.purpose = this._dom.fields.purpose.value.trim();
      this.institution.background = this._dom.fields.background.checked === true;
      this.institution.seat_id = this._dom.fields.seat_id.value;
      this.institution.leader_actor_id = this._dom.fields.leader_actor_id.value;
      this.institution.parent_institution_id = this._dom.fields.parent_institution_id.value;
      this.institution.stances = this._collectStances();
      const institutions = Array.isArray(this.payload.objects.institutions)
        ? this.payload.objects.institutions
        : [];
      const index = institutions.findIndex((item) => item?.institution_id === this.settings.institutionId);
      if (index < 0) {
        throw new Error(`institution_not_found:${this.settings.institutionId}`);
      }
      institutions[index] = this.institution;
      this.payload.objects.institutions = institutions;
    }

    async _save() {
      this._applyFormToInstitution();
      this._setStatus('Saving institution…');
      const saved = await this._postJson(this.settings.saveUrl, {
        expected_revision: this.revision,
        payload: this.payload,
      }).then((payload) => payload.data);
      this._hydrate(saved);
      this._setStatus(`Saved institution revision ${this.revision}.`, 'success');
    }

    async _fetchJson(url) {
      const response = await fetch(url, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      });
      return this._readJsonResponse(response);
    }

    async _postJson(url, body) {
      const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-Token': this.settings.csrfToken,
        },
        body: JSON.stringify(body),
      });
      return this._readJsonResponse(response);
    }

    _bindEvents() {
      this._on(this._dom.form, 'submit', (event) => {
        event.preventDefault();
        this._save().catch((error) => {
          this._setStatus(`Could not save: ${this._formatError(error)}`, 'error');
        });
      });
      this._on(this._dom.addStance, 'click', () => {
        this._dom.stances.appendChild(this._stanceRow());
        this._syncStancesEmpty();
      });
      this._on(this._dom.stances, 'click', (event) => {
        const remove = event.target.closest('[data-remove-stance]');
        if (!remove) return;
        const row = remove.closest('[data-institution-stance]');
        if (!row) return;
        row.remove();
        this._syncStancesEmpty();
      });
    }

    _initGm() {
      appendEditorGmMessage(
        this._dom.gmTranscript,
        'assistant',
        'I can review this institution, explain its fields, or apply validated changes to the storyline draft.',
      );
      bindEditorGmPrompts(this.root, this._dom.gmInput, () => this._submitGmMessage());
      this._on(this._dom.gmForm, 'submit', (event) => {
        event.preventDefault();
        this._submitGmMessage();
      });
      this._on(this.root, 'click', (event) => {
        if (selectEditorGmTool(event, this._dom.gmInput)) return;
        const button = event.target.closest('[data-institution-editor-action]');
        const action = button?.getAttribute('data-institution-editor-action');
        if (action === 'gm-toggle-context') {
          this._toggle(button, this._dom.gmContext);
          return;
        }
        if (action === 'gm-toggle-tools') {
          this._toggle(button, this._dom.gmTools);
          return;
        }
        if (action === 'gm-send') {
          this._submitGmMessage();
        }
        if (action === 'gm-preview-institution') {
          this._previewProposal();
        }
        if (action === 'gm-apply-institution') {
          this._applyProposal();
        }
        if (action === 'gm-discard-institution') {
          this._gm.proposal = null;
          this._dom.gmPlan.hidden = true;
        }
      });
      bindEditorGmComposer(this._dom.gmInput, () => this._submitGmMessage());
    }

    _toggle(button, body) {
      if (!button || !body) return;
      const expanded = button.getAttribute('aria-expanded') === 'true';
      button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
      body.hidden = expanded;
    }

    _appendGmMessage(kind, text, detail = null) {
      appendEditorGmMessage(this._dom.gmTranscript, kind, text, detail);
    }

    _setGmState(text, level = 'info') {
      this._dom.gmState.textContent = text;
      this._dom.gmState.dataset.statusLevel = level;
    }

    _describeUrl() {
      const url = new URL(this.settings.gmDescribeUrl, window.location.origin);
      url.searchParams.set('profile', 'editing');
      if (this.settings.institutionId) {
        url.searchParams.set('institution_id', this.settings.institutionId);
      }
      return url.toString();
    }

    async _refreshGmContext() {
      try {
        const result = await this._fetchJson(this._describeUrl());
        const data = result?.data || {};
        this._gm.context = data.context_snapshot || null;
        this._gm.manifest = this._gm.context?.tools || null;
        if (!this._conversationRestored) {
          restoreEditorGmConversation(this._dom.gmTranscript, data.conversation);
          if (data.pending_editor_proposal) {
            this._renderProposal(data.pending_editor_proposal);
          }
          this._conversationRestored = true;
        }
        this._renderGmContext();
        this._renderGmToolset();
        if (!this._gm.context) {
          this._setGmState('No grounded context available.', 'error');
          return;
        }
        if (!this._gm.manifest) {
          this._setGmState('Context loaded, but the tool manifest is unavailable.', 'error');
          return;
        }
        this._setGmState('Grounded on the active storyline draft.', 'success');
      } catch (error) {
        this._appendGmMessage('error', `Could not load Game Master context: ${this._formatError(error)}`);
        this._setGmState('Context unavailable.', 'error');
      }
    }

    _renderGmContext() {
      const container = this._dom.gmContext;
      container.replaceChildren();
      const context = this._gm.context;
      if (!context) {
        const hint = document.createElement('p');
        hint.className = 'room-editor__hint';
        hint.textContent = 'No grounded context loaded.';
        container.appendChild(hint);
        return;
      }
      const summary = context.validation_summary || {};
      const state = context.current_state || {};
      const rows = [
        ['Surface', context.tool_id || 'institution_editor'],
        ['Institution', context.institution?.name || this.settings.institutionId],
        ['Draft', context.draft?.draft_id || this.settings.draftId],
        ['Revision', context.draft?.revision ?? 'unavailable'],
        ['Validation', `${summary.error_count ?? 0} errors, ${summary.warning_count ?? 0} warnings`],
        ['Completion', state.completion_percent !== undefined ? `${state.completion_percent}%` : 'unavailable'],
        ['May mutate from natural language', context.assistant?.natural_language_may_mutate ? 'yes, with validation and approval' : 'never'],
        ['Authority', context.authority_boundary?.publish_authority || context.authority_boundary?.draft_source_of_truth || 'unavailable'],
      ];
      const list = document.createElement('dl');
      list.className = 'room-editor__gm-context-list';
      rows.forEach(([label, value]) => {
        const dt = document.createElement('dt');
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.textContent = String(value ?? 'unavailable');
        list.append(dt, dd);
      });
      container.appendChild(list);
    }

    _renderGmToolset() {
      renderEditorGmToolset(this._dom.gmTools, this._gm.manifest);
    }

    _renderProposal(result) {
      const proposal = result?.proposed_execution;
      if (!proposal) return;
      this._gm.proposal = proposal;
      const list = this._dom.gmPlanList;
      list.replaceChildren();
      const operations = Array.isArray(proposal.arguments?.operations)
        ? proposal.arguments.operations
        : [];
      if (operations.length > 0) {
        operations.forEach((operation) => {
          const kind = operation?.op || operation?.operation || operation?.type || 'operation';
          const target = operation?.institution?.institution_id
            || operation?.target?.institution_id
            || operation?.institution_id
            || operation?.target
            || '';
          const entry = document.createElement('li');
          entry.textContent = `${kind}${target ? `: ${target}` : ''}`;
          list.appendChild(entry);
        });
      } else if (proposal.tool_name) {
        const entry = document.createElement('li');
        entry.textContent = `${proposal.tool_name} (${proposal.authority || 'proposal'})`;
        list.appendChild(entry);
      } else {
        const entry = document.createElement('li');
        entry.textContent = 'No operations.';
        list.appendChild(entry);
      }
      this._dom.gmPlan.hidden = false;
      this._dom.gmPlan.focus?.();
    }

    async _previewProposal() {
      const proposal = this._gm.proposal;
      if (!proposal?.tool_name) {
        this._appendGmMessage('error', 'There is no proposed institution update to preview.');
        return;
      }
      const toolName = proposal.tool_name === 'validate_canonical_definition'
        ? proposal.tool_name
        : (proposal.tool_name.startsWith('validate_') ? proposal.tool_name : 'validate_draft');
      const args = toolName === 'validate_draft'
        ? { profile: 'editing' }
        : (proposal.arguments || {});
      await this._sendGmRequest({
        type: 'tool_call',
        tool_name: toolName,
        arguments: args,
      }, false, 'preview_institution_update');
    }

    async _applyProposal() {
      const proposal = this._gm.proposal;
      if (!proposal?.tool_name) {
        this._appendGmMessage('error', 'There is no proposed institution update to apply.');
        return;
      }
      const envelope = await this._sendGmRequest({
        type: 'tool_call',
        tool_name: proposal.tool_name,
        arguments: proposal.arguments || {},
      }, false, proposal.tool_name);
      if (envelope) {
        this._gm.proposal = null;
        this._dom.gmPlan.hidden = true;
        await this._refreshGmContext();
      }
    }

    async _submitNaturalLanguageMessage(message) {
      this._dom.gmInput.value = message;
      return this._submitGmMessage();
    }

    async _submitGmMessage() {
      if (this._busy) return false;
      const raw = String(this._dom.gmInput.value || '').trim();
      if (!raw) {
        this._appendGmMessage('error', 'Enter a request, or a tool name to run directly.');
        this._setGmState('Enter a request first.', 'error');
        return false;
      }
      rememberEditorGmMessage(this._dom.gmInput);
      let parsed;
      try {
        parsed = parseEditorGmMessage(raw, this._gm.manifest);
      } catch (error) {
        this._appendGmMessage('error', error.message);
        this._setGmState('Request was not understood.', 'error');
        return false;
      }
      if (parsed.kind === 'natural_language' && !this._gm.context?.assistant?.natural_language_available) {
        this._appendGmMessage('error', 'Natural language requests are unavailable for this draft; pick a tool from the toolset instead.');
        this._setGmState('Natural language unavailable.', 'error');
        return false;
      }
      this._appendGmMessage('user', raw);
      this._dom.gmInput.value = '';
      const intent = parsed.kind === 'natural_language'
        ? { type: 'natural_language', utterance: parsed.utterance, author_message: raw }
        : { type: 'tool_call', tool_name: parsed.toolName, arguments: parsed.args };
      const label = parsed.kind === 'natural_language' ? 'Game Master request' : `Tool ${parsed.toolName}`;
      return this._sendGmRequest(intent, false, label);
    }

    async _sendGmRequest(intent, dryRun, label) {
      if (this._busy) return false;
      const skipToolMessages = new Set();
      if (intent.type === 'tool_call') {
        const message = describeEditorGmToolCall(intent.tool_name, intent.arguments || {});
        this._appendGmMessage('tool', message);
        skipToolMessages.add(message);
      }
      this._busy = true;
      this._setGmState(`Running ${label}…`, 'info');
      try {
        const body = buildEditorGmRequest({
          toolId: 'institution_editor',
          draftId: this.settings.draftId,
          scope: { institution_id: this.settings.institutionId },
          intent,
          dryRun,
        });
        const result = await this._postJson(this.settings.gmExecuteUrl, body);
        const envelope = result?.data || {};
        const toolResult = envelope.tool_result || {};
        if (envelope.context_snapshot) {
          this._gm.context = envelope.context_snapshot;
          if (envelope.context_snapshot.tools) {
            this._gm.manifest = envelope.context_snapshot.tools;
            this._renderGmContext();
            this._renderGmToolset();
          }
        }
        renderEditorGmToolCalls(
          this._dom.gmTranscript,
          envelope.tool_calls || toolResult.tool_calls || [],
          { skipMessages: skipToolMessages },
        );
        if (toolResult.intent === 'clarification') {
          renderEditorGmClarification(this._dom.gmTranscript, toolResult, {
            onSelectOption: (selectionText) => this._submitNaturalLanguageMessage(selectionText),
          });
          this._setGmState('Waiting on your decision.', 'info');
        } else if (typeof toolResult.assistant_response === 'string' && toolResult.assistant_response.trim() !== '') {
          this._appendGmMessage('assistant', toolResult.assistant_response.trim(), toolResult);
          this._setGmState('Response received.', 'success');
        } else if (toolResult.intent) {
          this._appendGmMessage('success', `${label} → ${toolResult.intent}`);
          this._setGmState('Request completed.', 'success');
        } else if (envelope.route_family) {
          this._appendGmMessage('success', `${label} → ${envelope.route_family}`);
          this._setGmState('Request completed.', 'success');
        } else {
          this._appendGmMessage('success', `${label} completed.`);
          this._setGmState('Request completed.', 'success');
        }
        if (toolResult.intent !== 'clarification') {
          this._renderProposal(toolResult);
          const saved = toolResult.saved || envelope.saved;
          if (saved && typeof saved === 'object' && saved.payload) {
            this._hydrate(saved);
            this._refreshGmContext();
            this._setStatus(`Game Master Agent saved draft revision ${this.revision}.`, 'success');
          }
          if (typeof toolResult.assistant_response !== 'string' || toolResult.assistant_response.trim() === '') {
            (Array.isArray(envelope.messages) ? envelope.messages : [])
              .filter((notice) => notice?.level !== 'success' && notice?.text)
              .forEach((notice) => {
                this._appendGmMessage(notice.level === 'error' ? 'error' : 'info', String(notice.text));
              });
          }
        }
        return envelope;
      } catch (error) {
        this._appendGmMessage('error', `${label} failed: ${this._formatError(error)}`, error.findings);
        this._setGmState('Last request failed.', 'error');
        return false;
      } finally {
        this._busy = false;
      }
    }
  }

  Drupal.behaviors.institutionEditor = {
    attach(context, settings) {
      once('institution-editor', '[data-institution-editor]', context).forEach((root) => {
        const editorSettings = settings?.dungeoncrawlerInstitutionEditor
          || drupalSettings?.dungeoncrawlerInstitutionEditor
          || {};
        const controller = new InstitutionEditorController(root, editorSettings);
        root.dungeoncrawlerInstitutionEditor = controller;
        controller.init().catch((error) => {
          const status = root.querySelector('[data-institution-editor-status]');
          if (status) {
            status.textContent = `Could not initialize institution editor: ${error.message}`;
            status.dataset.statusLevel = 'error';
          }
          console.error('Institution editor initialization failed', error);
          throw error;
        });
      });
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') return;
      once.remove('institution-editor', '[data-institution-editor]', context).forEach((root) => {
        root.dungeoncrawlerInstitutionEditor?.destroy();
        delete root.dungeoncrawlerInstitutionEditor;
      });
    },
  };
})(Drupal, drupalSettings, once);
