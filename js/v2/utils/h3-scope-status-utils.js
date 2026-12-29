/**
 * @file
 * Normalizes the server h3_scope streaming status contract for the client.
 *
 * Statuses include discover, queued, loading, copying, indexed, connectorizing,
 * ready, blocked, failed, not_applicable, and the legacy missing state.
 * The server is the only authority; the client never infers district
 * membership from an absent hex.
 */

export const H3_SCOPE_STATUSES = [
  'discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing',
  'ready', 'blocked', 'failed', 'not_applicable', 'missing',
];
export const H3_PREPARING_STATUSES = ['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'];
const H3_SCOPE_STATUS_PRIORITY = ['connectorizing', 'copying', 'indexed', 'loading', 'queued', 'discover', 'failed', 'blocked', 'missing'];

const _isH3RetryState = (status) => H3_PREPARING_STATUSES.includes(status);

function _normalizeH3ScopeStatusValue(value) {
  const status = String(value || '').trim().toLowerCase().replace(/[\s-]+/g, '_');
  if (status === 'na' || status === 'n/a') return 'not_applicable';
  return H3_SCOPE_STATUSES.includes(status) ? status : '';
}

/** True when the server is still preparing the target scope. */
export function isH3PreparingStatus(value) {
  const status = _normalizeH3ScopeStatusValue(value);
  return H3_PREPARING_STATUSES.includes(status);
}

/**
 * Plain-language explanation of what a non-ready district status depends on.
 * Used for status strip text and disabled map controls.
 */
export function explainH3ScopeDependency(status) {
  const state = _normalizeH3ScopeStatusValue(typeof status === 'string' ? status : status?.status);
  if (state === 'discover' || state === 'queued' || state === 'copying') {
    return 'The server is preparing the canonical district. Map actions unlock when the district is ready.';
  }
  if (state === 'loading' || state === 'indexed' || state === 'connectorizing') {
    return 'Loading the canonical district from the server. Map actions unlock when the district is ready.';
  }
  if (state === 'failed') {
    return 'Preparation failed on the server. Retry to request the map again.';
  }
  if (state === 'blocked') {
    return 'Blocked by the server (missing dependency). This area cannot be prepared right now.';
  }
  if (state === 'missing') {
    return 'No district data exists for this area yet. It must be generated before it can be entered.';
  }
  if (state === 'not_applicable') {
    return 'Not applicable on this map (no district layer here).';
  }
  return 'Ready.';
}

/** Compact plain label for a district state, including vertical N/A. */
export function h3ScopeStatusLabel(status) {
  const state = _normalizeH3ScopeStatusValue(typeof status === 'string' ? status : status?.status);
  switch (state) {
    case 'discover': return 'Discover';
    case 'queued': return 'Queued';
    case 'loading': return 'Loading';
    case 'copying': return 'Copying';
    case 'indexed': return 'Indexed';
    case 'connectorizing': return 'Connectorizing';
    case 'ready': return 'Ready';
    case 'failed': return 'Failed';
    case 'blocked': return 'Blocked';
    case 'missing': return 'Missing';
    case 'not_applicable': return 'N/A';
    default: return '';
  }
}

function _firstDefined(...values) {
  for (const value of values) {
    if (value !== undefined && value !== null && value !== '') return value;
  }
  return null;
}

function _normalizeEnvelope(entry, fallbackKey = null) {
  if (!entry || typeof entry !== 'object') return null;
  const status = _normalizeH3ScopeStatusValue(entry.status);
  if (!status) return null;
  const retryAfterRaw = _firstDefined(entry.retryAfter, entry.retry_after, entry.retryAfterSeconds);
  const retryAfterNumber = Number(retryAfterRaw);
  const retryAfter = retryAfterRaw !== null && Number.isFinite(retryAfterNumber) && retryAfterNumber >= 0
    ? retryAfterNumber
     : null;
  const message = String(_firstDefined(entry.message, '') || '').trim();
  return {
    status,
    district: String(_firstDefined(entry.h3_r10, entry.district_id, fallbackKey, '') || ''),
    canonicalDistrict: String(_firstDefined(entry.canonical_district_id, '') || ''),
    source: _firstDefined(entry.source, entry.source_id, entry.canonical_district_id),
    version: _firstDefined(entry.version, entry.source_version_id),
    job: _firstDefined(entry.job, entry.job_key),
    name: _firstDefined(entry.name),
    canonicalSourceKind: _firstDefined(entry.canonical_source_kind),
    generationPath: _firstDefined(entry.generation_path),
    canonicalSourceReason: _firstDefined(entry.canonical_source_reason),
    storylineAttachmentIds: Array.isArray(entry.storyline_attachment_ids) ? entry.storyline_attachment_ids : null,
    storylineAttachmentLabels: Array.isArray(entry.storyline_attachment_labels) ? entry.storyline_attachment_labels : null,
    realizedRooms: _firstDefined(entry.realized_rooms, entry.realized_room_count),
    realizedCells: _firstDefined(entry.realized_cells, entry.realized_cell_count),
    realizedRoomCount: _firstDefined(entry.realized_room_count, entry.realized_rooms),
    realizedCellCount: _firstDefined(entry.realized_cell_count, entry.realized_cells),
    sourceMode: _firstDefined(entry.source_mode),
    canonicalAction: _firstDefined(entry.canonical_action),
    canonicalPackageAction: _firstDefined(entry.canonical_package_action),
    stage: _firstDefined(entry.stage),
    stages: _normalizeStages(entry.stages),
    storylineRefs: Array.isArray(entry.storyline_refs) ? entry.storyline_refs : null,
    districtName: _firstDefined(entry.district_name),
    h3: _firstDefined(entry.h3),
    h3ChunkRes11: _firstDefined(entry.h3_chunk_res11),
    vertical: entry.vertical === true || entry.is_vertical === true || entry.vertical === 'vertical',
    retryAfter,
    retryable: typeof entry.retryable === 'boolean'
      ? entry.retryable
      : (_isH3RetryState(status) || status === 'failed'),
    retryableExplicit: typeof entry.retryable === 'boolean',
    message,
    raw: entry,
  };
}

/** Ordered job-ledger stages reported by the server, mirrored client-side for display only. */
export const H3_DISTRICT_STAGES = ['discover', 'queued', 'copying', 'indexed', 'connectorizing', 'ready'];

function _normalizeStages(stages) {
  if (!Array.isArray(stages)) return null;
  return stages
    .filter((item) => item && typeof item === 'object' && item.stage)
    .map((item) => ({
      stage: String(item.stage).trim().toLowerCase(),
      state: String(item.state || 'pending').trim().toLowerCase(),
    }));
}

function _collectEntriesFromMap(statuses, out, keyName = null) {
  if (!statuses) return;
  if (Array.isArray(statuses)) {
    for (const entry of statuses) {
      if (entry && typeof entry === 'object') {
        if (Array.isArray(entry.districts)) {
          for (const district of entry.districts) {
            const normalized = _normalizeEnvelope(district);
            if (normalized) out.push(normalized);
          }
          continue;
        }
        const normalized = _normalizeEnvelope(entry, keyName ? entry[keyName] : null);
        if (normalized) out.push(normalized);
      }
    }
    return;
  }
  if (typeof statuses === 'object') {
    for (const [key, entry] of Object.entries(statuses)) {
      if (!entry || typeof entry !== 'object') continue;
      if (Array.isArray(entry.districts)) {
        for (const district of entry.districts) {
          const normalized = _normalizeEnvelope(district, key);
          if (normalized) out.push(normalized);
        }
        continue;
      }
      const normalized = _normalizeEnvelope(entry, key);
      if (normalized) out.push(normalized);
    }
  }
}

/**
 * Classifies one or more h3_scope payloads into a single client status.
 *
 * @param {Array<object|string|null|undefined>} sources
 *   Any of: h3_scope object, h3_scope_status payload, status string.
 * @return {object}
 *   {status, message, retryAfter, retryable, source, version, job, districts, chunks}
 */
/**
 * Explicit canonical label for one district envelope. Prefers canonical server
 * fields (canonical_package_action, canonical_action, source_mode) and only
 * falls back to legacy fixture naming when those fields are absent.
 *
 * @return {{label: string, explicit: boolean, gap: string}}
 */
export function h3CanonicalActionLabel(entry = {}) {
  const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
  const status = _normalizeH3ScopeStatusValue(_firstDefined(entry?.status, raw?.status));
  const packageAction = String(_firstDefined(raw?.canonical_package_action, entry?.canonicalPackageAction, '') || '').trim().toLowerCase();
  const canonicalAction = String(_firstDefined(raw?.canonical_action, entry?.canonicalAction, '') || '').trim().toLowerCase();
  const sourceMode = String(_firstDefined(raw?.source_mode, entry?.sourceMode, '') || '').trim().toLowerCase();
  const sourceKind = String(_firstDefined(raw?.canonical_source_kind, entry?.canonicalSourceKind, entry?.sourceKind, '') || '').trim().toLowerCase();
  const generationPath = String(_firstDefined(raw?.generation_path, entry?.generationPath, '') || '').trim();
  const kind = sourceKind.replace(/-/g, '_');

  if (packageAction) {
    if (packageAction === 'generation_required') return { label: 'Waiting for generation approval', explicit: true, gap: '' };
    if (packageAction === 'generating_canonical') return { label: 'Generating canonical district', explicit: true, gap: '' };
    if (packageAction === 'loading_existing_canonical') {
      if (status === 'ready') {
        return { label: 'Canonical district ready (existing canonical package)', explicit: true, gap: '' };
      }
      return { label: 'Loading existing canonical district', explicit: true, gap: '' };
    }
  }
  if (canonicalAction) {
    if (canonicalAction === 'generate_canonical') return { label: 'Generating canonical district', explicit: true, gap: '' };
    if (canonicalAction === 'load_existing_canonical') {
      if (status === 'ready') {
        return { label: 'Canonical district ready (existing canonical package)', explicit: true, gap: '' };
      }
      return { label: 'Loading existing canonical district', explicit: true, gap: '' };
    }
    if (canonicalAction === 'not_applicable') return { label: 'Not applicable on this map', explicit: true, gap: '' };
  }
  if (sourceMode) {
    if (sourceMode === 'not_applicable') return { label: 'Not applicable on this map', explicit: true, gap: '' };
    if (sourceMode === 'generated') {
      return { label: ['discover', 'queued', 'copying'].includes(status) ? 'Generating canonical district' : 'Loading existing canonical district', explicit: true, gap: '' };
    }
    if (sourceMode === 'authored_storyline' || sourceMode === 'canonical_existing') {
      return { label: status === 'ready' ? 'Canonical district ready (existing canonical package)' : 'Loading existing canonical district', explicit: true, gap: '' };
    }
  }
  // Legacy / fixture naming fallback; reported as a contract gap because the
  // explicit server fields were absent.
  if (kind === 'storyline_authored' || kind === 'authored_storyline') {
    return { label: 'Storyline-authored canonical district', explicit: false, gap: 'canonical_package_action' };
  }
  if (status === 'loading' || status === 'indexed' || status === 'connectorizing') {
    return { label: 'Loading canonical district', explicit: false, gap: 'canonical_package_action' };
  }
  if ((kind === 'generation' || kind === 'generated' || generationPath) && ['discover', 'queued', 'copying'].includes(status)) {
    return { label: 'Generating canonical district', explicit: false, gap: 'canonical_package_action' };
  }
  if (sourceKind) {
    return { label: `Canonical source kind: ${sourceKind}`, explicit: false, gap: 'canonical_package_action' };
  }
  return { label: 'Canonical source kind not supplied', explicit: false, gap: 'canonical_package_action' };
}

/**
 * Formats the ordered server stage list for one district.
 *
 * @return {{text: string, current: string|null, gap: boolean}}
 */
export function h3StageProgressSummary(entry = {}) {
  const raw = entry?.raw && typeof entry.raw === 'object' ? entry.raw : entry;
  const stages = _normalizeStages(entry?.stages ?? raw?.stages);
  const suppliedStage = String(_firstDefined(raw?.stage, entry?.stage, '') || '').trim().toLowerCase();
  if (!stages || stages.length === 0) {
    return {
      text: suppliedStage
        ? `Stage: ${suppliedStage} (server stage list missing)`
        : 'Stage progress: not supplied by server',
      current: suppliedStage || null,
      gap: true,
    };
  }
  const marks = { completed: '✓', current: '▸', pending: '·', failed: '✕' };
  const currentEntry = stages.find((item) => item.state === 'current')
    || stages.find((item) => item.state === 'failed')
    || null;
  const current = currentEntry ? currentEntry.stage : (stages.every((item) => item.state === 'completed') ? 'ready' : (suppliedStage || null));
  const completedCount = stages.filter((item) => item.state === 'completed').length;
  const chain = stages.map((item) => `${item.stage}: ${item.state}`).join(' · ');
  const headline = current
    ? `Stage: ${current} (${completedCount + (currentEntry ? 1 : 0)}/${stages.length})`
    : `Stage: ${completedCount}/${stages.length} complete`;
  return { text: `${headline}: ${chain}`, current, gap: false };
}

/**
 * Nine-tuple diagnostics line: name · provenance · stage · realized rooms ·
 * realized cells · rendered rooms · rendered cells · retry · recent event.
 */
export function h3JourneyTuple(parts = {}) {
  const pick = (value) => (value === null || value === undefined || value === '' ? '—' : String(value));
  const retry = parts.retry ?? '—';
  const event = parts.event ?? 'none this session';
  return [
    pick(parts.name),
    pick(parts.provenance),
    pick(parts.stage),
    pick(parts.realizedRooms),
    pick(parts.realizedCells),
    pick(parts.renderedRooms),
    pick(parts.renderedCells),
    pick(retry),
    pick(event),
  ].join(' · ');
}


export function classifyH3Scope(sources = []) {
  const entries = [];
  const list = Array.isArray(sources) ? sources : [sources];
  for (const source of list) {
    if (source === null || source === undefined || source === false) continue;
    if (typeof source === 'string' || typeof source === 'boolean' || typeof source === 'number') {
      if (typeof source !== 'string') continue;
      const status = _normalizeH3ScopeStatusValue(source);
      if (status) entries.push({ status, district: '', canonicalDistrict: '', source: null, version: null, job: null, retryAfter: null, retryable: _isH3RetryState(status) || status === 'failed', message: '' });
      continue;
    }
    if (typeof source !== 'object') continue;
    const direct = _normalizeEnvelope(source);
    if (direct) {
      entries.push(direct);
      continue;
    }
    const scope = source.map_meta?.h3_scope ?? source.h3_scope ?? source;
    const explicitStatus = _normalizeH3ScopeStatusValue(
      _firstDefined(source.status, source.h3_scope_status, typeof source.streaming_status === 'string' ? source.streaming_status : null),
    );
    if (explicitStatus) {
      entries.push({ status: explicitStatus, district: '', canonicalDistrict: '', source: null, version: null, job: null, retryAfter: null, retryable: _isH3RetryState(explicitStatus) || explicitStatus === 'failed', message: String(source.message || '').trim() });
    }
    if (scope && typeof scope === 'object') {
      const scopeStatus = _normalizeH3ScopeStatusValue(
        _firstDefined(scope.status, scope.h3_scope_status, typeof scope.streaming_status === 'string' ? scope.streaming_status : null),
      );
      if (scopeStatus) {
        entries.push({ status: scopeStatus, district: '', canonicalDistrict: '', source: _firstDefined(scope.source, scope.source_id), version: _firstDefined(scope.version, scope.source_version_id), job: _firstDefined(scope.job, scope.job_key), retryAfter: null, retryable: _isH3RetryState(scopeStatus) || scopeStatus === 'failed', message: String(scope.message || '').trim() });
      }
      _collectEntriesFromMap(scope.streaming_status, entries);
      _collectEntriesFromMap(scope.chunk_status, entries);
      _collectEntriesFromMap(scope.chunks, entries);
    }
    _collectEntriesFromMap(source.streaming_status, entries);
    _collectEntriesFromMap(source.chunk_status, entries);
  }

  if (entries.length === 0) {
    return { status: 'ready', message: '', retryAfter: null, retryable: false, source: null, version: null, job: null, districts: [], chunks: [] };
  }

  let status = 'ready';
  for (const candidate of H3_SCOPE_STATUS_PRIORITY) {
    if (entries.some((entry) => entry.status === candidate)) {
      status = candidate;
      break;
    }
  }
  if (status === 'ready') {
    const nonReady = entries.filter((entry) => entry.status && entry.status !== 'ready');
    if (nonReady.length > 0 && !entries.some((entry) => entry.status === 'ready' || entry.status === 'not_applicable')) {
      status = nonReady[0].status;
    } else if (nonReady.length > 0 && nonReady.every((entry) => entry.status === 'not_applicable')) {
      status = 'not_applicable';
    }
  }
  const representative = entries.find((entry) => entry.status === status) || entries[0];
  const districts = [];
  const seen = new Set();
  for (const entry of entries) {
    if (!entry.district || seen.has(entry.district)) continue;
    seen.add(entry.district);
    districts.push(entry.district);
  }
  return {
    status,
    message: representative?.message || '',
    retryAfter: representative?.retryAfter ?? null,
    retryable: (H3_PREPARING_STATUSES.includes(status) || status === 'failed') ? true : Boolean(representative?.retryable),
    source: representative?.source ?? null,
    version: representative?.version ?? null,
    job: representative?.job ?? null,
    districts,
  };
}

/**
 * R10 offset between two H3 res-10 cell indexes (axial offset in base cells).
 * Accepts either a distance helper or a raw index; returns null when unknown.
 */
export function h3R10Distance(a, b, distanceFn = null) {
  const left = String(a ?? '').trim().toLowerCase();
  const right = String(b ?? '').trim().toLowerCase();
  if (!left || !right) return null;
  if (left === right) return 0;
  if (typeof distanceFn === 'function') {
    try {
      const value = Number(distanceFn(left, right));
      if (Number.isFinite(value)) return value;
    } catch (error) {
      return null;
    }
  }
  return null;
}

/**
 * Renderer eviction boundary: keep the active scope plus this many R10 rings.
 */
export const H3_RENDER_EVICT_RING_MARGIN = 2;

/**
 * Decides whether a leaving district is far enough from the swapped-in scope
 * to release renderer memory. Never touches persistent server state.
 */
export function shouldEvictH3District(districtId, activeDistrictIds, distanceFn = null, margin = H3_RENDER_EVICT_RING_MARGIN) {
  const district = String(districtId ?? '').trim().toLowerCase();
  if (!district) return false;
  const active = Array.from(activeDistrictIds || [])
    .map((id) => String(id ?? '').trim().toLowerCase())
    .filter(Boolean);
  if (active.length === 0) return false;
  if (active.includes(district)) return false;
  if (typeof distanceFn !== 'function') return false;
  const limit = Number.isFinite(Number(margin)) ? Number(margin) : H3_RENDER_EVICT_RING_MARGIN;
  let best = null;
  for (const id of active) {
    const distance = h3R10Distance(district, id, distanceFn);
    if (distance === null) return false;
    if (best === null || distance < best) best = distance;
  }
  return best !== null && best > limit;
}

/**
 * Builds the per-district status list for the persistent nearby status strip
 * and the diagnostics panel. Includes every server-emitted district state
 * (discover/queued/loading/copying/indexed/connectorizing/ready/blocked/failed/not_applicable).
 */
export function collectH3DistrictStatuses(sources = []) {
  const list = Array.isArray(sources) ? sources : [sources];
  const byDistrict = new Map();
  const record = (envelope) => {
    if (!envelope || !envelope.district) return;
    const district = String(envelope.district).trim().toLowerCase();
    const existing = byDistrict.get(district);
    if (!existing) {
      byDistrict.set(district, envelope);
      return;
    }
    const statusRank = (value) => {
      const state = String(value || '').trim().toLowerCase();
      if (state === 'connectorizing') return 11;
      if (state === 'copying') return 10;
      if (state === 'indexed') return 9;
      if (state === 'loading') return 8;
      if (state === 'queued') return 7;
      if (state === 'discover') return 6;
      if (state === 'failed') return 4;
      if (state === 'blocked') return 3;
      if (state === 'missing') return 2;
      if (state === 'ready') return 1;
      return 0;
    };
    if (statusRank(envelope.status) >= statusRank(existing.status)) {
      byDistrict.set(district, envelope);
    }
  };
  for (const source of list) {
    if (!source || typeof source !== 'object') continue;
    const scope = source.map_meta?.h3_scope ?? source.h3_scope ?? source;
    const entries = [];
    if (scope && typeof scope === 'object') {
      _collectEntriesFromMap(scope.streaming_status, entries);
      _collectEntriesFromMap(scope.chunk_status, entries);
      _collectEntriesFromMap(scope.chunks, entries);
    }
    _collectEntriesFromMap(source.streaming_status, entries);
    _collectEntriesFromMap(source.chunk_status, entries);
    _collectEntriesFromMap(source.chunks, entries);
    entries.forEach(record);
  }
  return Array.from(byDistrict.entries()).map(([districtId, envelope]) => ({
    ...envelope,
    district: districtId,
    vertical: envelope.raw?.vertical === true || envelope.raw?.is_vertical === true || envelope.raw?.vertical === 'vertical',
  }));
}

/**
 * Classifies multiple h3_scope payloads and retains per-district statuses.
 * Identical to classifyH3Scope plus `districtStates`.
 */
export function classifyH3ScopeDetailed(sources = []) {
  const summary = classifyH3Scope(sources);
  const districtStates = collectH3DistrictStatuses(sources);
  return { ...summary, districtStates };
}

/**
 * Normalizes a move endpoint district failure payload into a scope status.
 *
 * @param {object|null} payload
 *   Server move failure payload (code: district_loading|district_generating|district_failed|district_blocked|district_missing).
 * @return {object|null}
 */
export function classifyDistrictMoveFailure(payload) {
  if (!payload || typeof payload !== 'object') return null;
  const code = String(payload.code || '').trim().toLowerCase();
  let status = '';
  if (code === 'district_loading' || code === 'district_generating') status = 'loading';
  else if (code === 'district_failed') status = 'failed';
  else if (code === 'district_blocked') status = 'blocked';
  else if (code === 'district_missing') status = 'missing';
  else if (code === 'district_queued') status = 'queued';
  else if (code === 'district_not_applicable' || code === 'district_not_applicable_vertical') status = 'not_applicable';
  if (!status) {
    const district = _normalizeEnvelope(payload.district);
    if (district) status = district.status;
  }
  if (!status) return null;
  const district = _normalizeEnvelope(payload.district) || {};
  const message = String(payload.error || payload.message || district.message || '').trim();
  const retryAfterRaw = _firstDefined(payload.retryAfter, payload.retry_after, district.retryAfter);
  const retryAfter = Number(retryAfterRaw);
  const vertical = status === 'not_applicable' && (
    code === 'district_not_applicable_vertical'
    || payload.vertical === true
    || payload.is_vertical === true
    || payload.vertical === 'vertical'
    || district.vertical === true
    || district.raw?.vertical === true
    || district.raw?.is_vertical === true
  );
  return {
    status,
    message,
    retryAfter: H3_PREPARING_STATUSES.includes(status) && retryAfterRaw !== null
      && Number.isFinite(retryAfter) && retryAfter >= 0 ? retryAfter : null,
    retryable: typeof payload.retryable === 'boolean' ? payload.retryable : null,
    vertical,
    ...(vertical ? { is_vertical: true } : {}),
    source: district.source ?? null,
    version: district.version ?? null,
    job: district.job ?? null,
    stages: district.stages ?? null,
    stage: district.stage ?? null,
    canonicalAction: district.canonicalAction ?? null,
    canonicalPackageAction: district.canonicalPackageAction ?? null,
    districts: district.district ? [district.district] : [],
  };
}

// Expose the pure helpers to classic-script renderers (HexCanvas) without a
// module loader; browsers only, no-op under Node tests.
if (typeof globalThis !== 'undefined' && typeof window !== 'undefined') {
  globalThis.ForsetiH3ScopeStatusUtils = {
    H3_SCOPE_STATUSES,
    H3_PREPARING_STATUSES,
    isH3PreparingStatus,
    explainH3ScopeDependency,
    h3ScopeStatusLabel,
    classifyH3Scope,
    h3R10Distance,
    H3_RENDER_EVICT_RING_MARGIN,
    shouldEvictH3District,
    collectH3DistrictStatuses,
    classifyH3ScopeDetailed,
    classifyDistrictMoveFailure,
    H3_DISTRICT_STAGES,
    h3CanonicalActionLabel,
    h3StageProgressSummary,
    h3JourneyTuple,
  };
}
