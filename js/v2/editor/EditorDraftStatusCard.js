/**
 * @file
 * The left column of an editor page: current state, stages and links.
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
    : String(row.direction || `Border ${Number(row.position)}`);
  const name = row.exists
    ? (row.name || row.dungeon_id)
    : `${relationship} district`;
  let url;
  if (row.exists) {
    const template = options.districtEditorUrl || '/dungeoncrawler/dungeon-editor/{dungeon_id}';
    url = new URL(template.replace('{dungeon_id}', encodeURIComponent(row.dungeon_id)), window.location.href);
    url.searchParams.set('world_cell', row.h3_cell);
    url.searchParams.set('world_context', row.map_context_id || '');
    url.searchParams.set('world_id', String(row.world_id));
    url.searchParams.set('level_id', String(row.level_id));
    url.searchParams.set('name', name);
  } else {
    url = new URL(options.worldEditorUrl || '/dungeoncrawler/world-editor', window.location.href);
    url.searchParams.set('cell', row.h3_cell);
    url.searchParams.set('context', row.map_context_id || '');
    url.searchParams.set('world_id', row.world_id);
    url.searchParams.set('level_id', String(row.level_id));
    url.searchParams.set('name', name);
  }
  if (options.storylineDraftId) {
    url.searchParams.set('storyline_draft_id', options.storylineDraftId);
  }
  const anchor = link(
    url.toString(),
    row.exists ? `Open ${name}` : `Create district ${relationship}`,
  );
  if (row.exists && options.storylineDraftId && options.storylineDraftEditable
    && options.attachDistrictUrl && typeof options.onAttachDistrict === 'function') {
    anchor.addEventListener('click', async (event) => {
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      event.preventDefault();
      if (anchor.getAttribute('aria-busy') === 'true') {
        return;
      }
      anchor.setAttribute('aria-busy', 'true');
      try {
        await options.onAttachDistrict(row, url.toString());
      }
      catch (error) {
        anchor.removeAttribute('aria-busy');
        if (typeof options.onAdjoiningDistrictError === 'function') {
          options.onAdjoiningDistrictError(error, row);
        }
      }
    });
  }
  return [
    anchor,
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
    if (row.placed_in_dungeon === false) {
      return `Linked in storyline · not placed in district · ${Number(row.completion_percent || 0)}%`;
    }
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
  detail.textContent = `${Number(stage.completion_percent || 0)}% · ${stage.complete_checks} of ${stage.total_checks} checks`;
  copy.append(name, detail);
  const badge = document.createElement('span');
  badge.className = 'editor-page__stage-state';
  badge.textContent = state;
  row.append(number, copy, badge);
  return row;
}

function renderStageFindings(page, status, options) {
  const stages = page.querySelector('[data-editor-status-stages]');
  if (!stages) return;
  stages.querySelectorAll('[data-editor-stage-findings], [data-editor-stage-checks]').forEach((row) => row.remove());
  const findings = (Array.isArray(options.findings) ? options.findings : [])
    .filter((finding) => finding && finding.severity !== 'info');
  status?.stages?.forEach((stage) => {
    const tab = Array.from(stages.children).find((row) => (
      Number(row.querySelector('.character-setup-page__tab-number')?.textContent || 0) === Number(stage.stage)
    ));
    if (!tab) return;
    const rows = findings.filter((finding) => {
      const assigned = Number(finding?.stage);
      if (!Number.isInteger(assigned) || assigned < 1) {
        throw new Error(`editor_finding_stage_missing:${String(finding?.code || '')}`);
      }
      return assigned === Number(stage.stage);
    });
    const incomplete = Array.isArray(stage.incomplete_checks) ? stage.incomplete_checks : [];
    if (!rows.length && !incomplete.length) return;
    if (incomplete.length) {
      const checks = document.createElement('ul');
      checks.className = 'editor-page__stage-checks';
      checks.dataset.editorStageChecks = '';
      incomplete.forEach((check) => {
        const item = document.createElement('li');
        item.className = 'editor-page__stage-check';
        const detail = String(check?.detail || '').trim();
        const text = document.createElement('span');
        text.textContent = `To do: ${check?.label || check?.id || 'Complete this check'}${detail ? ` (${detail})` : ''}`;
        item.appendChild(text);
        const field = String(check?.field || '').trim();
        if (field && typeof options.onEditCheckField === 'function') {
          const edit = document.createElement('button');
          edit.type = 'button';
          edit.className = 'btn btn-secondary btn-sm';
          edit.dataset.editorCheckField = field;
          edit.textContent = `Edit ${field.replace(/_/g, ' ')} field`;
          edit.addEventListener('click', () => options.onEditCheckField(Number(stage.stage), field, check));
          item.append(document.createTextNode(' '), edit);
        }
        if (typeof options.onReportCheck === 'function') {
          const ask = document.createElement('button');
          ask.type = 'button';
          ask.className = 'btn btn-secondary btn-sm';
          ask.dataset.editorCheckReport = String(check?.id || '');
          ask.disabled = !!options.warningBusy;
          ask.textContent = 'Ask the GM to fill it in';
          ask.addEventListener('click', () => options.onReportCheck(Number(stage.stage), check));
          item.append(document.createTextNode(' '), ask);
        }
        checks.appendChild(item);
      });
      tab.appendChild(checks);
    }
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
      if (finding.severity === 'warning' && warning && typeof options.onWarningDecision === 'function') {
        const [id, row] = warning;
        const action = document.createElement('button');
        action.type = 'button';
        action.className = 'btn btn-secondary btn-sm';
        action.disabled = !!options.warningBusy
          || !!options.pendingWarningIds?.has?.(id);
        action.dataset.editorWarningAction = '';
        action.dataset.editorWarningId = id;
        action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning';
        action.addEventListener('click', () => options.onWarningDecision(id, row.accepted, status));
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
    const notice = document.createElement('p');
    notice.dataset.editorWarningNotice = '';
    notice.setAttribute('role', 'status');
    notice.textContent = options.warningNotice
      || 'Accepted warnings remain visible and can be reopened. Errors cannot be accepted.';
    list.appendChild(notice);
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
  const root = link?.closest?.('.editor-page') || null;
  if (!root) return;
  const sections = root.querySelectorAll('[data-editor-stage-findings]');
  if (!sections.length) return;
  sections.forEach((section) => {
    section.querySelectorAll('[data-editor-warning-action], [data-editor-finding-report]').forEach((button) => {
      button.disabled = disabled;
    });
    const message = section.querySelector('[data-editor-warning-notice]');
    if (message) {
      message.textContent = notice
        || 'Accepted warnings remain visible and can be reopened. Errors cannot be accepted.';
    }
  });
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
  renderWarningReview(reviewLink, status);

  const statusNote = part('note');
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
    if (statusNote) {
      statusNote.textContent = '';
      statusNote.hidden = true;
    }
    return;
  }

  const stage = status.stages.find((row) => row.stage === status.current_stage);
  part('percent').textContent = `${status.completion_percent}%`;
  part('progress').value = status.completion_percent;
  part('progress').textContent = `${status.completion_percent}%`;
  if (statusNote) {
    const hasRooms = thing === 'dungeon' && Array.isArray(status.rooms) && status.rooms.length > 0;
    statusNote.hidden = !hasRooms;
    statusNote.textContent = hasRooms
      ? `Incorporated rooms average ${Number(status.room_completion_percent || 0)}% complete.`
      : '';
  }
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
