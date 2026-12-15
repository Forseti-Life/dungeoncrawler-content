/**
 * @file
 * The left column of an editor page: stages, current state and links.
 *
 * Renders the server's status projection (context_snapshot.current_state)
 * into editor-page-shell.html.twig. Nothing here is computed client-side.
 */

function listItems(list, nodes, emptyText) {
  if (!list) return;
  if (!nodes.length) {
    const none = document.createElement('li');
    none.textContent = emptyText;
    list.replaceChildren(none);
    return;
  }
  list.replaceChildren(...nodes.map((node) => {
    const item = document.createElement('li');
    item.append(...[].concat(node));
    return item;
  }));
}

function link(href, text) {
  const anchor = document.createElement('a');
  anchor.href = href;
  anchor.textContent = text;
  return anchor;
}

function adjoiningDistrictLink(row, options) {
  const relationship = row.relationship === 'level'
    ? `Level ${Number(row.level_id)}`
    : `Border ${Number(row.position)}`;
  const name = row.exists
    ? (row.name || row.dungeon_id)
    : `${relationship} district`;
  const url = new URL(options.worldEditorUrl || '/dungeoncrawler/world-editor', window.location.href);
  url.searchParams.set('cell', row.h3_cell);
  url.searchParams.set('context', row.map_context_id || '');
  url.searchParams.set('world_id', row.world_id);
  url.searchParams.set('level_id', String(row.level_id));
  url.searchParams.set('name', name);
  if (options.storylineDraftId) {
    url.searchParams.set('storyline_draft_id', options.storylineDraftId);
    url.searchParams.set('adjoining_action', '1');
  }
  return [
    link(url.toString(), row.exists ? `Open ${name}` : `Create district ${relationship}`),
    ` · ${relationship}`,
  ];
}

/**
 * The card shown when a placed definition's entry is hovered or focused.
 */
function contentCard(entry) {
  const card = document.createElement('span');
  card.className = 'editor-page__content-card';
  card.setAttribute('role', 'tooltip');
  const description = String(entry.description || '').trim();
  [
    [entry.name, 'strong'],
    [[entry.family, entry.category && entry.category !== entry.family ? entry.category : ''].filter(Boolean).join(' · '), 'span'],
    [description.length > 220 ? `${description.slice(0, 217)}…` : description, 'span'],
    [entry.valid === false
      ? `Validation: ${entry.error_count || 0} error(s), ${entry.warning_count || 0} warning(s)`
      : (entry.warning_count ? `Validation: ${entry.warning_count} warning(s)` : 'Validation: valid'), 'span'],
    [`Placed ${entry.count} time${entry.count === 1 ? '' : 's'} in this room`, 'span'],
    [`Library id: ${entry.definition_id}`, 'span'],
  ].forEach(([text, tag]) => {
    if (!text) return;
    const row = document.createElement(tag);
    row.textContent = text;
    card.appendChild(row);
  });
  return card;
}

function linkedEntity(entry, href, kind, onRevalidate) {
  const anchor = link(href, entry.name);
  if (!onRevalidate) {
    return anchor;
  }

  function roomBindingRows(bindings) {
    return bindings.map((binding) => {
      const row = document.createElement('span');
      const anchor = link(
        `/dungeoncrawler/room-editor/${encodeURIComponent(binding.room_id)}`,
        binding.name || binding.room_id,
      );
      const usage = document.createElement('small');
      usage.textContent = ` · ${[binding.binding_chapter_id, binding.binding_scene_id].filter(Boolean).join(' · ') || 'storyline binding'} · ${Number(binding.completion_percent || 0)}%`;
      row.append(anchor, usage);
      return row;
    });
  }
  const group = document.createElement('span');
  group.className = 'editor-page__linked-entity';
  const status = document.createElement('small');
  status.className = 'editor-page__linked-status';
  const linkedStatus = (row) => {
    const current = row.valid
      ? `Valid · ${Number(row.completion_percent || 0)}%`
      : `${Number(row.error_count || 0)} error(s) · ${Number(row.completion_percent || 0)}%`;
    if (row.source === 'pinned_version') {
      return `${current} · pinned version`;
    }
    const pinned = Number(row.pinned_completion_percent);
    return Number.isFinite(pinned) && pinned !== Number(row.completion_percent || 0)
      ? `${current} · pinned ${pinned}%`
      : current;
  };
  status.textContent = linkedStatus(entry);
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'btn btn-secondary btn-sm';
  button.textContent = 'Revalidate';
  button.dataset.revalidateKind = kind;
  button.dataset.revalidateId = kind === 'room' ? entry.room_id : entry.dungeon_id;
  button.addEventListener('click', async () => {
    button.disabled = true;
    button.textContent = 'Validating…';
    try {
      const result = await onRevalidate(kind, button.dataset.revalidateId);
      const row = result?.rooms?.[0] || result?.dungeons?.[0] || null;
      status.textContent = row ? linkedStatus(row) : 'Validation complete';
    }
    catch (error) {
      status.textContent = `Failed: ${error.message}`;
    }
    finally {
      button.disabled = false;
      button.textContent = 'Revalidate';
    }
  });
  group.append(anchor, status, button);
  return group;
}

function stageRow(stage, current) {
  const state = stage.complete ? 'Done' : (stage.stage === current ? 'Now' : 'Open');
  const row = document.createElement('li');
  row.className = `character-setup-page__tab editor-page__stage${stage.stage === current ? ' is-active' : ''}${stage.complete ? ' is-complete' : ''}`;
  if (stage.stage === current) row.setAttribute('aria-current', 'step');
  const number = document.createElement('span');
  number.className = 'character-setup-page__tab-number';
  number.textContent = String(stage.stage);
  const copy = document.createElement('span');
  copy.className = 'character-setup-page__tab-copy';
  const name = document.createElement('span');
  name.className = 'character-setup-page__tab-name';
  name.textContent = stage.label;
  const detail = document.createElement('span');
  detail.className = 'character-setup-page__tab-description';
  detail.textContent = `${stage.complete_checks} of ${stage.total_checks} checks`;
  copy.append(name, detail);
  const badge = document.createElement('span');
  badge.className = 'editor-page__stage-state';
  badge.textContent = state;
  row.append(number, copy, badge);
  return row;
}

function districtFindingStage(finding) {
  const code = String(finding?.code || '');
  const path = String(finding?.path || '');
  if (/identity|description|theme|name/.test(code) || /\/(?:name|description|theme)/.test(path)) return 1;
  if (/level_transition|stair/.test(code)) return 3;
  if (/placement|room.*missing|room.*unresolved|room_validation|overlap|bounds|district_(?:street|building|infill|footprint|standard|r10|h3)/.test(code)) return 2;
  if (/entrance|exit|port|link|reach|connector/.test(code)) return 3;
  if (/contents|encounter|empty/.test(code)) return 4;
  if (/story_room_not_placed/.test(code)) return 2;
  if (/story_entrance/.test(code)) return 3;
  if (/publish|surface/.test(code)) return 6;
  return 5;
}

function renderStageFindings(page, status, options) {
  const stages = page.querySelector('[data-editor-status-stages]');
  if (!stages) return;
  stages.querySelectorAll('[data-editor-stage-findings]').forEach((row) => row.remove());
  const findings = (Array.isArray(options.findings) ? options.findings : [])
    .filter((finding) => finding && finding.severity !== 'info');
  status?.stages?.forEach((stage) => {
    const tab = Array.from(stages.children).find((row) => (
      Number(row.querySelector('.character-setup-page__tab-number')?.textContent || 0) === Number(stage.stage)
    ));
    if (!tab) return;
    const rows = findings.filter((finding) => districtFindingStage(finding) === Number(stage.stage));
    if (!rows.length) return;
    const list = document.createElement('ul');
    list.className = 'editor-page__stage-findings';
    list.dataset.editorStageFindings = '';
    rows.forEach((finding) => {
      const item = document.createElement('li');
      item.className = `editor-page__stage-finding editor-page__stage-finding--${finding.severity}`;
      const text = document.createElement('span');
      text.textContent = `${finding.severity === 'error' ? 'Error' : 'Warning'}: ${finding.message}`;
      item.appendChild(text);
      const warning = Object.entries(status.reviewable_warnings || {})
        .find(([, row]) => String(row?.message || '') === String(finding.message || ''));
      const action = document.createElement('button');
      action.type = 'button';
      action.className = 'btn btn-secondary btn-sm';
      action.disabled = !!options.warningBusy;
      if (finding.severity === 'warning' && warning) {
        const [id, row] = warning;
        action.dataset.editorWarningAction = '';
        action.dataset.editorWarningId = id;
        action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning';
        action.addEventListener('click', () => options.onWarningDecision?.(id, row.accepted, status));
        item.appendChild(action);
      }
      if (options.onReportFinding
        && (finding.severity === 'error' || finding.severity === 'warning')) {
        const report = document.createElement('button');
        report.type = 'button';
        report.className = 'btn btn-secondary btn-sm';
        report.dataset.editorFindingReport = '';
        report.disabled = !!options.warningBusy;
        report.textContent = finding.severity === 'error'
          ? 'Report this error to the GM'
          : 'Report this warning to the GM';
        report.addEventListener('click', () => options.onReportFinding?.(finding));
        item.appendChild(document.createTextNode(' '));
        item.appendChild(report);
      }
      const roomLinks = typeof options.roomLinksForFinding === 'function'
        ? options.roomLinksForFinding(finding)
        : [];
      if (Array.isArray(roomLinks)) {
        roomLinks.forEach((room) => {
          if (!room?.href) return;
          const link = document.createElement('a');
          link.className = 'btn btn-secondary btn-sm dungeon-editor__finding-room-link';
          link.href = room.href;
          link.target = '_blank';
          link.rel = 'noopener';
          link.textContent = `Open ${room.label || room.room_id || 'room'} in Room Editor`;
          item.append(document.createTextNode(' '), link);
        });
      }
      list.appendChild(item);
    });
    tab.appendChild(list);
  });
}

/**
 * @param {Element} card   The element holding the data-editor-status-* parts.
 * @param {object|null} status  The status projection, or null with no draft.
 */
export function renderWarningReview(link, status) {
  if (!link) return;
  const url = status?.warning_review_url;
  link.hidden = !url;
  if (url) {
    link.href = url;
    link.textContent = `Review warnings (${status.open_warning_count} open, ${status.accepted_warning_count} accepted)`;
  } else {
    link.removeAttribute('href');
  }
}

export function setInlineWarningAvailability(link, disabled, notice) {
  const section = link?.parentElement?.nextElementSibling;
  if (!section?.hasAttribute('data-editor-inline-warnings')) return;
  section.querySelectorAll('[data-editor-warning-action], [data-editor-finding-report]').forEach((button) => {
    button.disabled = disabled;
  });
  const message = section.querySelector('[data-editor-warning-notice]');
  if (message) message.textContent = notice || 'Accepted warnings remain visible and can be reopened. Errors cannot be accepted.';
}

export function renderInlineWarningReview(reviewLink, status, options = {}) {
  renderWarningReview(reviewLink, status);
  if (!reviewLink || !options.onWarningDecision) return;
  let inlineWarnings = reviewLink.parentElement.nextElementSibling;
  if (!inlineWarnings?.hasAttribute('data-editor-inline-warnings')) {
    inlineWarnings = document.createElement('div');
    inlineWarnings.dataset.editorInlineWarnings = '';
    reviewLink.parentElement.insertAdjacentElement('afterend', inlineWarnings);
  }
  const warnings = Object.entries(status?.reviewable_warnings || {});
  inlineWarnings.hidden = warnings.length === 0;
  inlineWarnings.replaceChildren();
  if (!warnings.length) return;
  reviewLink.hidden = true;
  const heading = document.createElement('strong');
  heading.textContent = 'Warnings';
  const notice = document.createElement('p');
  notice.dataset.editorWarningNotice = '';
  notice.setAttribute('role', 'status');
  const list = document.createElement('ul');
  warnings.forEach(([id, warning]) => {
    const item = document.createElement('li');
    const message = document.createElement('span');
    message.textContent = warning.message;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-secondary btn-sm';
    button.dataset.editorWarningAction = '';
    button.dataset.editorWarningId = id;
    button.textContent = warning.accepted ? 'Reopen warning' : 'Accept warning';
    button.addEventListener('click', () => options.onWarningDecision(id, warning.accepted, status));
    item.append(message, document.createTextNode(' '), button);
    if (options.onReportFinding) {
      const finding = (options.findings || []).find((row) => (
        row?.severity === 'warning' && row.message === warning.message
      )) || { severity: 'warning', message: warning.message };
      const report = document.createElement('button');
      report.type = 'button';
      report.className = 'btn btn-secondary btn-sm';
      report.dataset.editorFindingReport = '';
      report.textContent = 'Report this warning to the GM';
      report.addEventListener('click', () => options.onReportFinding(finding));
      item.append(document.createTextNode(' '), report);
    }
    list.appendChild(item);
  });
  inlineWarnings.append(heading, notice, list);
  setInlineWarningAvailability(reviewLink, !!options.disabled, options.notice);
  if (options.pendingWarningIds) {
    inlineWarnings.querySelectorAll('[data-editor-warning-action]').forEach((button) => {
      if (options.pendingWarningIds.has(button.dataset.editorWarningId)) button.disabled = true;
    });
  }
}

export function renderEditorDraftStatus(card, status, options = {}) {
  if (!card) return;
  const page = card.closest('.editor-page') || card;
  const part = (name) => page.querySelector(`[data-editor-status-${name}]`);
  const thing = page.classList.contains('editor-page--room-editor') ? 'room' : 'dungeon';
  const districtRooms = (options.districtRooms || []).map((placement) => {
    const roomId = String(placement.room_id || '');
    if (!roomId) {
      throw new Error('district_room_id_missing');
    }
    const roomLink = link(
      `/dungeoncrawler/room-editor/${encodeURIComponent(roomId)}`,
      placement.room?.name || placement.label || roomId,
    );
    const origin = placement.origin || {};
    const details = document.createElement('small');
    details.textContent = ` (District room · (${Number(origin.q || 0)}, ${Number(origin.r || 0)}) · ${Number(placement.rotation_steps || 0) * 60}°)`;
    return [roomLink, details];
  });
  const reviewLink = page.querySelector('[data-editor-warning-review]');
  if (options.inlineWarnings !== false) {
    renderInlineWarningReview(reviewLink, status, {
      onWarningDecision: options.onWarningDecision,
      disabled: options.warningBusy,
      notice: options.warningNotice || (options.warningBusy
        ? 'Waiting on the district editor to finish its current operation.'
        : ''),
      pendingWarningIds: options.pendingWarningIds,
      onReportFinding: options.onReportFinding,
      roomLinksForFinding: options.roomLinksForFinding,
      findings: options.findings,
    });
  }

  if (!status) {
    part('percent').textContent = '0%';
    part('progress').value = 0;
    part('validity').textContent = 'No draft';
    part('stage').textContent = '—';
    part('name').textContent = `No ${thing} loaded`;
    listItems(part('stages'), [], `Load or create a ${thing} to see its stages.`);
    listItems(part('missing'), ['Create or load a draft.'], '');
    listItems(part('links'), [], `Load a ${thing} to see what it links to.`);
    listItems(part('contents'), districtRooms, 'Load a room to see what is placed in it.');
    listItems(part('storylines'), [], 'No storyline uses this yet.');
    listItems(part('adjoining'), [], 'Load a district to see adjoining locations.');
    return;
  }

  const stage = status.stages.find((row) => row.stage === status.current_stage);
  part('percent').textContent = `${status.completion_percent}%`;
  part('progress').value = status.completion_percent;
  part('progress').textContent = `${status.completion_percent}%`;
  part('validity').textContent = status.canonical_valid
    ? `Valid · ${status.warning_count} warnings`
    : `${status.error_count} validation errors`;
  part('stage').textContent = `${status.current_stage} of ${status.stages.length}: ${stage.label}`;
  part('name').textContent = status.name || `Unnamed ${thing}`;
  part('stages').replaceChildren(...status.stages.map((row) => stageRow(row, status.current_stage)));
  renderStageFindings(page, status, options);
  listItems(part('missing'), status.missing_content, 'Nothing: minimum content is complete.');
  // A dungeon lists its rooms; a room lists the dungeons that use it.
  listItems(
    part('links'),
    status.rooms
      ? status.rooms.flatMap((room) => room.binding_key
        ? roomBindingRows([room])
        : [linkedEntity(
          room,
          `/dungeoncrawler/room-editor/${encodeURIComponent(room.room_id)}`,
          'room',
          options.onRevalidate,
        )])
      : (status.dungeons || []).map((dungeon) => link(
          `/dungeoncrawler/dungeon-editor/${encodeURIComponent(dungeon.dungeon_id)}`,
          dungeon.name,
        )),
    status.rooms ? 'No room is placed yet.' : 'No dungeon uses this room yet.',
  );
  // District rooms link to their Room Editors; object contents link to the library.
  listItems(
    part('contents'),
    [
      ...districtRooms,
      ...(status.contents || []).map((entry) => [
        link(`/dungeoncrawler/canonical-library/${encodeURIComponent(entry.family)}/${encodeURIComponent(entry.definition_id)}`, entry.name),
        ` (${entry.family}${entry.count > 1 ? ` ×${entry.count}` : ''}${entry.valid === false ? ' · invalid' : ''})`,
        contentCard(entry),
      ]),
    ],
    'Nothing is placed in this room yet.',
  );
  listItems(
    part('storylines'),
    (status.storylines || []).map((row) => [
      link(`/game-master/storyline-builder/scenes?draft_id=${encodeURIComponent(row.draft_id)}`, row.title || 'Untitled storyline'),
      ` (${row.status})`,
    ]),
    'No storyline uses this yet.',
  );
  listItems(
    part('adjoining'),
    (status.adjoining_districts || []).map((row) => adjoiningDistrictLink(row, options)),
    'This district has no adjoining R10 locations.',
  );
}
