import {
  appendEditorGmMessage,
  bindEditorGmComposer,
  bindEditorGmPrompts,
  buildEditorGmRequest,
  describeEditorGmToolCall,
  parseEditorGmMessage,
  rememberEditorGmMessage,
  renderEditorGmToolCalls,
  renderEditorGmToolset,
  selectEditorGmTool,
} from './v2/editor/EditorGmChatClient.js?v=20261225-world-gm-3';

(function (Drupal, once, drupalSettings) {
  'use strict';

  function setState(el, text, isError = false) {
    if (!el) return;
    el.textContent = text;
    el.classList.toggle('is-error', !!isError);
  }

  function renderContext(target, context) {
    if (!target) return;
    target.replaceChildren();
    const snapshot = context || {};
    const list = document.createElement('dl');
    list.className = 'room-editor__gm-context-list';
    const rows = [
      ['Surface', String(snapshot.surface_id || 'editor_suite')],
      ['Validation profile', String(snapshot.validation_profile || 'editing')],
      ['Natural language', snapshot.assistant?.natural_language_available ? 'available' : 'tool call only'],
      ['Tools', String(Object.values(snapshot.tools?.families || {}).reduce((sum, tools) => sum + tools.length, 0))],
    ];
    rows.forEach(([label, value]) => {
      const dt = document.createElement('dt');
      dt.textContent = label;
      const dd = document.createElement('dd');
      dd.textContent = value;
      list.append(dt, dd);
    });
    target.append(list);
  }

  async function readJson(response) {
    let payload = {};
    try {
      payload = await response.json();
    } catch (_error) {}
    if (!response.ok) {
      throw new Error(payload?.error?.message || `GM request failed (${response.status})`);
    }
    return payload;
  }

  Drupal.behaviors.worldGmAgent = {
    attach(context) {
      once('worldGmAgent', '[data-world-gm-agent]', context).forEach((root) => {
        const settings = drupalSettings.dungeoncrawlerWorldGm || {};
        const q = (selector) => root.querySelector(selector);
        let form = q('[data-world-gm-form]');
        if (!form) {
          form = document.createElement('form');
          form.dataset.worldGmForm = '';
          form.className = 'gm-storyline-wizard__assistant-composer';
          root.append(form);
        }
        let input = q('[data-world-gm-input]');
        if (!input) {
          input = document.createElement('textarea');
          input.dataset.worldGmInput = '';
          input.rows = 4;
          input.className = 'form-textarea';
          form.append(input);
        }
        let send = q('[data-world-gm-action="gm-send"]');
        if (!send) {
          send = document.createElement('button');
          send.type = 'submit';
          send.dataset.worldGmAction = 'gm-send';
          send.className = 'btn btn-primary';
          send.textContent = 'Send to GM';
          form.append(send);
        }
        let contextBody = q('[data-world-gm-context]');
        if (!contextBody) {
          contextBody = document.createElement('div');
          contextBody.dataset.worldGmContext = '';
          contextBody.hidden = true;
          root.append(contextBody);
        }
        let toolsBody = q('[data-world-gm-tools]');
        if (!toolsBody) {
          toolsBody = document.createElement('div');
          toolsBody.dataset.worldGmTools = '';
          toolsBody.hidden = true;
          root.append(toolsBody);
        }
        let contextToggle = q('[data-world-gm-action="gm-toggle-context"]');
        if (!contextToggle) {
          contextToggle = document.createElement('button');
          contextToggle.type = 'button';
          contextToggle.dataset.worldGmAction = 'gm-toggle-context';
          contextToggle.textContent = 'What the GM sees';
          contextToggle.setAttribute('aria-expanded', 'false');
          root.append(contextToggle);
        }
        let toolsToggle = q('[data-world-gm-action="gm-toggle-tools"]');
        if (!toolsToggle) {
          toolsToggle = document.createElement('button');
          toolsToggle.type = 'button';
          toolsToggle.dataset.worldGmAction = 'gm-toggle-tools';
          toolsToggle.textContent = 'Toolset';
          toolsToggle.setAttribute('aria-expanded', 'false');
          root.append(toolsToggle);
        }
        let state = q('[data-world-gm-state]');
        if (!state) {
          state = document.createElement('span');
          state.dataset.worldGmState = '';
          state.setAttribute('role', 'status');
          state.textContent = 'Idle';
          root.append(state);
        }
        let transcript = q('[data-world-gm-transcript]');
        if (!transcript) {
          transcript = document.createElement('ol');
          transcript.dataset.worldGmTranscript = '';
          root.append(transcript);
        }
        const dom = {
          state,
          transcript,
          form,
          input,
          contextBody,
          toolsBody,
          contextToggle,
          toolsToggle,
        };
        const missing = Object.entries(dom).filter(([, element]) => !element).map(([name]) => name);
        if (missing.length) {
          throw new Error(`World GM markup contract missing: ${missing.join(', ')}`);
        }
        let gmContext = null;
        let gmManifest = null;
        let busy = false;

        if (!settings.enabled) {
          setState(dom.state, 'Sign in to use GM Agent tools.');
          dom.input.disabled = true;
          dom.form.querySelector('[data-world-gm-action="gm-send"]').disabled = true;
          return;
        }

        const setBusy = (value) => {
          busy = value;
          dom.form.querySelector('[data-world-gm-action="gm-send"]').disabled = value;
          dom.input.disabled = value;
          root.toggleAttribute('aria-busy', value);
        };

        const updateContextAndTools = (contextSnapshot) => {
          gmContext = contextSnapshot || gmContext;
          gmManifest = gmContext?.tools || gmManifest;
          renderContext(dom.contextBody, gmContext);
          renderEditorGmToolset(dom.toolsBody, gmManifest);
        };

        const fetchContext = async () => {
          setState(dom.state, 'Loading GM context...');
          const separator = settings.gmUrl.includes('?') ? '&' : '?';
          const payload = await readJson(await fetch(`${settings.gmUrl}${separator}profile=editing`, {
            credentials: 'same-origin',
          }));
          const envelope = payload?.data || {};
          updateContextAndTools(envelope.context_snapshot || null);
          setState(dom.state, 'Ready');
        };

        const sendIntent = async (intent, label) => {
          if (busy) {
            appendEditorGmMessage(dom.transcript, 'error', 'Another GM request is still running.');
            return;
          }
          const skipMessages = new Set();
          if (intent?.type === 'tool_call' && intent.tool_name) {
            const notice = describeEditorGmToolCall(intent.tool_name, intent.arguments || {});
            appendEditorGmMessage(dom.transcript, 'tool', notice);
            skipMessages.add(notice);
          }
          setBusy(true);
          setState(dom.state, `Running ${label}...`);
          try {
            const body = buildEditorGmRequest({
              toolId: 'editor_suite',
              intent,
            });
            const payload = await readJson(await fetch(settings.gmUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': settings.csrfToken || '',
              },
              body: JSON.stringify(body),
            }));
            const envelope = payload?.data || {};
            updateContextAndTools(envelope.context_snapshot || null);
            renderEditorGmToolCalls(
              dom.transcript,
              envelope.tool_calls || envelope.tool_result?.tool_calls || [],
              { skipMessages },
            );
            appendEditorGmMessage(
              dom.transcript,
              'assistant',
              envelope.tool_result?.assistant_response || `${label} complete.`,
              envelope.tool_result || {},
            );
            setState(dom.state, 'Ready');
          } catch (error) {
            appendEditorGmMessage(dom.transcript, 'error', `${label} failed: ${error.message}`);
            setState(dom.state, 'Request failed.', true);
          } finally {
            setBusy(false);
          }
        };

        const submitMessage = async () => {
          const raw = String(dom.input.value || '').trim();
          if (!raw) return;
          rememberEditorGmMessage(dom.input);
          let parsed;
          try {
            parsed = parseEditorGmMessage(raw, gmManifest);
          } catch (error) {
            appendEditorGmMessage(dom.transcript, 'error', error.message);
            return;
          }
          if (parsed.kind === 'natural_language' && !gmContext?.assistant?.natural_language_available) {
            appendEditorGmMessage(dom.transcript, 'error', 'Natural-language requests are unavailable. Run a tool directly.');
            return;
          }
          appendEditorGmMessage(dom.transcript, 'user', raw);
          dom.input.value = '';
          const intent = parsed.kind === 'natural_language'
            ? { type: 'natural_language', utterance: parsed.utterance, author_message: parsed.utterance }
            : { type: 'tool_call', tool_name: parsed.toolName, arguments: parsed.args };
          await sendIntent(intent, parsed.kind === 'natural_language' ? 'assistant' : parsed.toolName);
        };

        dom.form.addEventListener('submit', (event) => {
          event.preventDefault();
          submitMessage();
        });
        bindEditorGmComposer(dom.input, submitMessage);
        bindEditorGmPrompts(root, dom.input, submitMessage);
        root.addEventListener('click', (event) => {
          if (selectEditorGmTool(event, dom.input)) return;
          const action = event.target.closest('[data-world-gm-action]')?.getAttribute('data-world-gm-action');
          if (action === 'gm-toggle-context') {
            const open = dom.contextBody.hasAttribute('hidden');
            dom.contextBody.toggleAttribute('hidden', !open);
            dom.contextToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
          }
          if (action === 'gm-toggle-tools') {
            const open = dom.toolsBody.hasAttribute('hidden');
            dom.toolsBody.toggleAttribute('hidden', !open);
            dom.toolsToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
          }
        });

        appendEditorGmMessage(
          dom.transcript,
          'assistant',
          'World GM ready. Ask for grounded map/editor guidance using the standard harness.',
        );
        fetchContext().catch((error) => {
          appendEditorGmMessage(dom.transcript, 'error', `Could not load GM context: ${error.message}`);
          setState(dom.state, 'Context unavailable.', true);
        });
      });
    },
  };
})(Drupal, once, drupalSettings);
