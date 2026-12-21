import './placementTransform.js?v=20261129-terrain-texture-wire-1';

const transform = globalThis.DungeonCrawlerPlacementTransform;
if (!transform) {
  throw new Error('placement_transform_unavailable');
}

/**
 * Projects one dungeon read model into the HexCanvas map contract.
 */
export function projectDungeonMap(model, {
  coordinateSpec = null,
  basePlacementId = null,
  baseLayer = () => false,
  tint = () => 0x64748b,
  occupancy = null,
  portHighlight = () => null,
} = {}) {
  const placements = [];
  const ports = [];
  const objects = [];
  const portIndex = new Map();
  const projectedPlacements = new Map();
  const linkedExitPorts = new Set((model?.port_links || [])
    .map((link) => `${link.from.placement_id}:${link.from.port_id}`));
  const projectedOccupancy = {};
  const toMapHex = (level) => coordinateSpec ? transform.toRoomLocal(level, coordinateSpec) : level;
  const toMapEdge = (edge) => coordinateSpec
    ? transform.rotateEdge(Number(edge), 6 - Number(coordinateSpec.rotation_steps || 0))
    : Number(edge);

  (model?.placements || []).forEach((placement, index) => {
    const spec = {
      origin: { ...placement.origin },
      rotation_steps: Number(placement.rotation_steps || 0),
    };
    const roomName = placement.resolved ? String(placement?.room?.name || '').trim() : '';
    const displayLabel = roomName || String(placement?.label || placement?.placement_id || '').trim();
    const localHexes = placement.resolved
      ? (placement.room.hexes || []).map((hex) => {
          const level = transform.toLevel({ q: Number(hex.q), r: Number(hex.r) }, spec);
          return { ...hex, ...toMapHex(level) };
        })
      : [];
    const isBase = basePlacementId === placement.placement_id || baseLayer(placement);
    projectedPlacements.set(placement.placement_id, {
      placement,
      spec,
      localHexes,
      isBase,
    });
    placements.push({
      placementId: placement.placement_id,
      baseLayer: isBase,
      label: placement.label,
      roomName,
      displayLabel,
      tint: tint(index, model.placements.length, placement),
      hexes: localHexes,
    });
    if (occupancy === null && !isBase) {
      localHexes.forEach((hex) => {
        const key = transform.hexKey(hex);
        projectedOccupancy[key] = [...(projectedOccupancy[key] || []), placement.placement_id];
      });
    }
    if (placement.resolved) {
      (placement.room.ports || []).forEach((port) => {
        const level = transform.toLevelPort(
          { q: Number(port.q), r: Number(port.r) },
          Number(port.edge),
          spec,
        );
        const local = toMapHex(level);
        const roomHex = localHexes.find((hex) => (
          Number(hex.q) === Number(local.q) && Number(hex.r) === Number(local.r)
        ));
        const key = `${placement.placement_id}:${port.port_id}`;
        const entry = {
          placementId: placement.placement_id,
          portId: port.port_id,
          kind: port.kind,
          q: local.q,
          r: local.r,
          edge: toMapEdge(level.edge),
          linked: port.kind === 'exit' && linkedExitPorts.has(key),
          highlight: portHighlight(key),
          elevation_ft: Number(roomHex?.elevation_ft || 0),
        };
        ports.push(entry);
        portIndex.set(key, entry);
      });
      (placement.room.objects || []).forEach((object) => {
        const anchor = {
          q: Number(object?.anchor_hex?.q),
          r: Number(object?.anchor_hex?.r),
        };
        if (!Number.isInteger(anchor.q) || !Number.isInteger(anchor.r)) {
          throw new Error(`map_object_anchor_invalid:${placement.placement_id}:${object?.instance_id || '?'}`);
        }
        const footprint = Array.isArray(object?.footprint) ? object.footprint : [];
        if (footprint.length === 0) {
          throw new Error(`map_object_footprint_missing:${placement.placement_id}:${object?.instance_id || '?'}`);
        }
        const objectSpec = {
          origin: anchor,
          rotation_steps: Number(object?.facing || 0),
        };
        const anchorMap = toMapHex(transform.toLevel(anchor, spec));
        const anchorHex = localHexes.find((hex) => (
          Number(hex.q) === Number(anchorMap.q) && Number(hex.r) === Number(anchorMap.r)
        ));
        const hexes = footprint.map((offset) => {
          const local = transform.toLevel(
            { q: Number(offset.q), r: Number(offset.r) },
            objectSpec,
          );
          const mapped = toMapHex(transform.toLevel(local, spec));
          const roomHex = localHexes.find((hex) => (
            Number(hex.q) === Number(mapped.q) && Number(hex.r) === Number(mapped.r)
          ));
          return {
            q: Number(mapped.q),
            r: Number(mapped.r),
            elevation_ft: Number(roomHex?.elevation_ft || 0),
          };
        });
        objects.push({
          placementId: placement.placement_id,
          instanceId: object.instance_id,
          family: object.family,
          definitionId: object.definition_id,
          name: object.name,
          facing: toMapEdge((Number(object?.facing || 0) + spec.rotation_steps) % 6),
          q: Number(anchorMap.q),
          r: Number(anchorMap.r),
          elevation_ft: Number(anchorHex?.elevation_ft || 0),
          hexes,
        });
      });
    }
  });

  (model?.storyline_items || []).forEach((item) => {
    const q = Number(item?.q);
    const r = Number(item?.r);
    if (!Number.isInteger(q) || !Number.isInteger(r)) {
      throw new Error(`storyline_item_map_position_invalid:${item?.item_id || '?'}`);
    }
    const itemId = String(item?.item_id || '').trim();
    if (!itemId) {
      throw new Error('storyline_item_map_identity_missing');
    }
    let elevation = 0;
    for (const placement of projectedPlacements.values()) {
      const hex = placement.localHexes.find((candidate) => (
        Number(candidate.q) === q && Number(candidate.r) === r
      ));
      if (hex) {
        elevation = Number(hex.elevation_ft || 0);
        break;
      }
    }
    const name = String(item?.name || itemId).trim() || itemId;
    objects.push({
      placementId: null,
      instanceId: `storyline-item:${itemId}`,
      family: 'item',
      definitionId: itemId,
      name,
      facing: 0,
      q,
      r,
      elevation_ft: elevation,
      hexes: [{ q, r, elevation_ft: elevation }],
    });
  });

  (model?.storyline_actors || []).forEach((actor) => {
    const q = Number(actor?.q);
    const r = Number(actor?.r);
    if (!Number.isInteger(q) || !Number.isInteger(r)) {
      throw new Error(`storyline_actor_map_position_invalid:${actor?.actor_id || '?'}`);
    }
    const actorId = String(actor?.actor_id || '').trim();
    if (!actorId) {
      throw new Error('storyline_actor_map_identity_missing');
    }
    let elevation = 0;
    for (const placement of projectedPlacements.values()) {
      const hex = placement.localHexes.find((candidate) => (
        Number(candidate.q) === q && Number(candidate.r) === r
      ));
      if (hex) {
        elevation = Number(hex.elevation_ft || 0);
        break;
      }
    }
    const name = String(actor?.name || actorId).trim() || actorId;
    const portraitUrl = String(actor?.portrait_url || '').trim();
    objects.push({
      placementId: null,
      instanceId: `storyline-actor:${actorId}`,
      family: 'actor',
      definitionId: actorId,
      name,
      portraitUrl,
      facing: 0,
      q,
      r,
      elevation_ft: elevation,
      hexes: [{ q, r, elevation_ft: elevation }],
    });
  });

  const start = model?.start_location || null;
  if (start && Number.isInteger(Number(start.q)) && Number.isInteger(Number(start.r))) {
    const q = Number(start.q);
    const r = Number(start.r);
    let elevation = 0;
    for (const placement of projectedPlacements.values()) {
      const hex = placement.localHexes.find((candidate) => (
        Number(candidate.q) === q && Number(candidate.r) === r
      ));
      if (hex) {
        elevation = Number(hex.elevation_ft || 0);
        break;
      }
    }
    objects.push({
      placementId: null,
      instanceId: 'district-start-location',
      family: 'start',
      definitionId: String(start.district_id || 'district-start-location'),
      name: 'Campaign start location',
      facing: 0,
      q,
      r,
      elevation_ft: elevation,
      hexes: [{ q, r, elevation_ft: elevation }],
    });
  }

  const links = (model?.port_links || []).map((link) => {
    const from = portIndex.get(`${link.from.placement_id}:${link.from.port_id}`);
    const to = portIndex.get(`${link.to.placement_id}:${link.to.port_id}`);
    return from && to ? { linkId: link.link_id, kind: link.kind, direction: link.direction, from, to } : null;
  }).filter(Boolean);

  return {
    placements,
    ports,
    objects,
    links,
    occupancy: occupancy === null ? projectedOccupancy : occupancy,
    projectedPlacements,
  };
}
