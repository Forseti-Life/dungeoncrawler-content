function finiteNumber(value) {
  const number = Number(value);
  return Number.isFinite(number) ? number : null;
}

function sentence(value) {
  const text = String(value || '').replace(/\s+/g, ' ').trim();
  if (!text) return '';
  return /[.!?]$/.test(text) ? text : `${text}.`;
}

export function getResolutionEnvelope(payload = null) {
  const envelope = payload?.result?.resolution_envelope
    || payload?.resolution_envelope
    || null;
  if (
    !envelope
    || envelope.contract_version !== 'combat.resolution_envelope.v1'
    || envelope.kind !== 'combat_resolution_envelope'
    || !Array.isArray(envelope.packets)
  ) {
    return null;
  }
  return envelope;
}

export function describeResolutionOutcome(
  payload = null,
  options = {}
) {
  const envelope = options.envelope || getResolutionEnvelope(payload);
  if (!envelope) return '';
  const result = envelope.result && typeof envelope.result === 'object'
    ? envelope.result
    : {};
  const packets = envelope.packets.filter(
    (packet) => packet && typeof packet === 'object'
  );
  const resolveName = typeof options.resolveTarget === 'function'
    ? options.resolveTarget
    : (value) => String(value || '');
  const parts = [];

  const degree = String(
    result.degree
    || result.degree_of_success
    || result.outcome
    || result.save_result
    || ''
  ).replace(/_/g, ' ').trim();
  const total = finiteNumber(
    result.total
    ?? result.attack_total
    ?? result.check_total
    ?? result.save_total
  );
  const roll = finiteNumber(
    result.roll
    ?? result.d20
    ?? result.attack_roll
    ?? result.save_roll
  );
  if (degree || total !== null || roll !== null) {
    const checkParts = [];
    if (degree) checkParts.push(degree);
    if (roll !== null) checkParts.push(`d20 ${Math.floor(roll)}`);
    if (total !== null) checkParts.push(`total ${Math.floor(total)}`);
    parts.push(sentence(`Check: ${checkParts.join(', ')}`));
  }

  const damagePackets = packets.filter(
    (packet) => String(packet.kind || '').toLowerCase()
      === 'damage_application'
  );
  damagePackets.forEach((packet) => {
    const amount = finiteNumber(packet.amount);
    if (amount === null) return;
    const type = String(packet.damage_type || 'damage')
      .replace(/_/g, ' ')
      .trim();
    const targetRef = String(packet.target_entity_ref || '').trim();
    const target = resolveName(targetRef) || targetRef;
    const metadata = packet.metadata
      && typeof packet.metadata === 'object'
      ? packet.metadata
      : {};
    const adjustments = [];
    const resistance = finiteNumber(
      metadata.resistance_applied
      ?? metadata.resistance
      ?? metadata.resistance_reduction
    );
    const weakness = finiteNumber(
      metadata.weakness_applied
      ?? metadata.weakness
    );
    const healed = finiteNumber(metadata.healing_applied);
    const before = finiteNumber(
      metadata.amount_before_resistance
      ?? metadata.original_amount
      ?? metadata.raw_amount
    );
    if (metadata.immune === true || metadata.is_immune === true) {
      adjustments.push('immune');
    }
    if (resistance !== null && resistance > 0) {
      adjustments.push(`resistance ${Math.floor(resistance)}`);
    }
    if (weakness !== null && weakness > 0) {
      adjustments.push(`weakness ${Math.floor(weakness)}`);
    }
    const amountText = Math.floor(amount);
    const beforeText = before !== null && before !== amount
      ? `${Math.floor(before)} rolled to `
      : '';
    const targetText = target ? ` to ${target}` : '';
    parts.push(sentence(
      `${beforeText}${amountText} ${type} applied${targetText}${
        adjustments.length ? ` (${adjustments.join(', ')})` : ''
      }`
    ));
    if (healed !== null && healed > 0) {
      parts.push(sentence(
        `${Math.floor(healed)} healing applied${target ? ` to ${target}` : ''}`
      ));
    }
  });

  const effects = options.includeEffects === false ? [] : packets.filter(
    (packet) => String(packet.kind || '').toLowerCase()
      === 'state_effect_change'
      && !['removed', 'expired', 'cleared'].includes(
        String(packet.change_type || '').toLowerCase()
      )
  );
  const effectLabels = [];
  effects.forEach((packet) => {
    const name = String(packet.effect_name || packet.effect_id || '')
      .replace(/_/g, ' ')
      .trim();
    if (!name) return;
    const targetRef = String(packet.target_entity_ref || '').trim();
    const target = resolveName(targetRef) || targetRef;
    const label = target ? `${name} on ${target}` : name;
    if (!effectLabels.includes(label)) effectLabels.push(label);
  });
  if (effectLabels.length) {
    parts.push(sentence(`Effects: ${effectLabels.join(', ')}`));
  }
  const removedEffectLabels = [];
  packets.forEach((packet) => {
    if (String(packet.kind || '').toLowerCase()
      !== 'state_effect_change'
      || !['removed', 'expired', 'cleared'].includes(
        String(packet.change_type || '').toLowerCase()
      )) {
      return;
    }
    const name = String(packet.effect_name || packet.effect_id || '')
      .replace(/_/g, ' ')
      .trim();
    if (!name) return;
    const targetRef = String(packet.target_entity_ref || '').trim();
    const target = resolveName(targetRef) || targetRef;
    const label = target ? `${name} on ${target}` : name;
    if (!removedEffectLabels.includes(label)) {
      removedEffectLabels.push(label);
    }
  });
  if (removedEffectLabels.length) {
    parts.push(sentence(
      `Effects removed: ${removedEffectLabels.join(', ')}`
    ));
  }

  const resources = result.resources
    && typeof result.resources === 'object'
    ? result.resources
    : null;
  if (resources) {
    const entries = [];
    ['spell_slots', 'focus_points', 'actions_remaining'].forEach((key) => {
      const value = resources[key] ?? resources[key.replaceAll('_', '')];
      if (value !== undefined) {
        entries.push(
          `${key.replaceAll('_', ' ')} ${String(value)}`
        );
      }
    });
    if (entries.length) parts.push(sentence(`Resources: ${entries.join(', ')}`));
  }
  return parts.join(' ');
}

export function buildActionPreview(button = null) {
  if (!button?.dataset) return '';
  const parts = [];
  const label = String(
    button.dataset.actionLabel
    || button.textContent
    || 'action'
  ).trim();
  const cost = Number(button.dataset.actionCost);
  if (Number.isFinite(cost) && cost > 0) {
    parts.push(`${cost} action${cost === 1 ? '' : 's'}`);
  }
  const target = String(button.dataset.targetName || '').trim();
  if (target) parts.push(`target ${target}`);
  const spell = String(button.dataset.spellName || '').trim();
  if (spell) parts.push(`spell ${spell}`);
  const targeting = String(button.dataset.targeting || '').replace(/_/g, ' ').trim();
  if (targeting && !['none', 'self'].includes(targeting)) {
    parts.push(`${targeting} targeting`);
  }
  return `${label}${parts.length ? `: ${parts.join('; ')}` : ''}.`;
}
