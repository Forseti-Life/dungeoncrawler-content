export function isLevelUpAvailable(state = null) {
  if (!state || typeof state !== 'object') return false;
  return Boolean(
    state.levelUpAvailable
    ?? state.level_up_available
    ?? state.progressionStatus?.levelUpAvailable
    ?? state.progression_status?.levelUpAvailable
  );
}

export function levelUpLabel(name = '') {
  const actor = String(name || '').trim();
  return actor
    ? `${actor}: level up available`
    : 'Level up available';
}

export function levelUpSheetHref(characterId, campaignId = 0) {
  const normalizedCharacterId = Number(characterId || 0) || 0;
  if (normalizedCharacterId <= 0) return '';
  const normalizedCampaignId = Number(campaignId || 0) || 0;
  const basePath = `/characters/${normalizedCharacterId}`;
  return normalizedCampaignId > 0
    ? `${basePath}?campaign_id=${normalizedCampaignId}`
    : basePath;
}
