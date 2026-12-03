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
