export class CampaignDeltaApplier {
  static async apply(runtimeStateStore, event, { applyActorMove = null } = {}) {
    const data = event?.data && typeof event.data === 'object' ? event.data : {};
    if (String(data.schema_version || '') !== 'campaign-delta-v1'
      || String(data.delta_type || '') !== 'actor_move') {
      return { applied: false, reason: 'not_authoritative_delta' };
    }
    const revision = Number(data.state_revision);
    if (!Number.isSafeInteger(revision) || revision < 0) {
      throw new Error('campaign_delta_invalid_revision');
    }
    const previous = Number(runtimeStateStore?.getAppliedRevision?.(String(data.actor_id || '')) || 0);
    if (previous > revision) {
      return { applied: false, reason: 'stale_revision', revision };
    }
    if (previous === revision && previous !== 0) {
      return { applied: false, reason: 'duplicate_revision', revision };
    }
    if (typeof applyActorMove === 'function') {
      const appliedToView = await applyActorMove({
        actorId: String(data.actor_id || ''),
        fromH3: String(data.from_h3 || '').toLowerCase(),
        toH3: String(data.to_h3 || '').toLowerCase(),
        worldId: String(data.world_id || ''),
        levelId: Number(data.level_id || 0),
        dungeonId: String(data.dungeon_id || ''),
        localHex: data.local_hex && typeof data.local_hex === 'object' ? data.local_hex : null,
        path: Array.isArray(data.path) ? data.path.map((value) => String(value).toLowerCase()) : [],
        idempotencyKey: String(data.idempotency_key || ''),
        revision,
      });
      if (appliedToView === false) {
        return { applied: false, reason: 'actor_not_mounted', revision };
      }
    }
    runtimeStateStore?.commitAppliedRevision?.(revision, event.id, String(data.actor_id || ''));
    return { applied: true, revision, eventId: Number(event.id || 0) };
  }
}
