/**
 * @file HexmapNavigation.js
 *
 * Map-tab navigation adapter: room transition reconciliation and authoritative
 * navigation requests for the hexmap runtime.
 */

import { Team } from './ecs/index.js';

export class HexmapNavigation {
  /**
   * @param {object} hexmap - Reference to Drupal.behaviors.hexMap
   */
  constructor(hexmap) {
    this._hexmap = hexmap;
  }

  destroy() {}

  mergeNavigationEntities(entities = []) {
    const hm = this._hexmap;
    if (!Array.isArray(entities) || !entities.length) {
      return;
    }

    if (!Array.isArray(hm.dungeonData.entities)) {
      hm.dungeonData.entities = [];
    }

    entities.forEach((entity) => {
      if (!entity || typeof entity !== 'object') {
        return;
      }

      const entityRef = entity.instance_id || entity.entity_instance_id;
      const existingIdx = hm.dungeonData.entities.findIndex(
        (candidate) => (candidate.instance_id || candidate.entity_instance_id) === entityRef
      );

      if (existingIdx === -1) {
        hm.dungeonData.entities.push(entity);
        return;
      }

      hm.dungeonData.entities[existingIdx] = entity;
    });
  }

  mergeNavigationConnections(connections = []) {
    const hm = this._hexmap;
    if (!Array.isArray(connections) || !connections.length) {
      return;
    }

    if (!Array.isArray(hm.dungeonData.connections)) {
      hm.dungeonData.connections = [];
    }

    connections.forEach((connection) => {
      if (!connection || typeof connection !== 'object') {
        return;
      }

      const connectionId = connection.connection_id || `${connection.from_room}_${connection.to_room}`;
      const existingIdx = hm.dungeonData.connections.findIndex(
        (candidate) => (candidate.connection_id || `${candidate.from_room}_${candidate.to_room}`) === connectionId
      );

      if (existingIdx === -1) {
        hm.dungeonData.connections.push(connection);
        return;
      }

      hm.dungeonData.connections[existingIdx] = connection;
    });
  }

  updateSelectedEntityDungeonPlacement(roomId, entryHex, position = {}) {
    const hm = this._hexmap;
    const selectedEntity = hm.stateManager?.get('selectedEntity');
    if (!selectedEntity || !Array.isArray(hm.dungeonData?.entities)) {
      return;
    }

    const combat = selectedEntity.getComponent?.('CombatComponent');
    const isPlayer = combat?.isPlayerTeam
      ? combat.isPlayerTeam()
      : (combat?.team === Team.PLAYER || combat?.team === 'player');
    if (!isPlayer) {
      return;
    }

    const destination = {
      q: Number(entryHex?.q || 0),
      r: Number(entryHex?.r || 0),
    };
    const entityRef = selectedEntity.dcEntityRef;

    for (const entity of hm.dungeonData.entities) {
      const candidateRef = entity.instance_id || entity.entity_instance_id;
      if (candidateRef === entityRef || (selectedEntity.dcCharacterId && entity?.state?.metadata?.character_id == selectedEntity.dcCharacterId)) {
        entity.placement = {
          room_id: roomId || undefined,
          h3_index_res14: position.h3 || position.h3_index_res14 || undefined,
          world_id: position.worldId || position.world_id || undefined,
          level_id: Number.isInteger(position.levelId) ? position.levelId : (Number.isInteger(position.level_id) ? position.level_id : undefined),
          hex: destination,
        };
        break;
      }
    }
  }

  finalizeRoomTransition(roomId, entryHex, metadata = {}) {
    const hm = this._hexmap;
    const destination = {
      q: Number(entryHex?.q || 0),
      r: Number(entryHex?.r || 0),
    };
    const selectedEntity = hm.stateManager.get('selectedEntity');

    hm.syncLaunchContextUrl(roomId, destination);

    if (selectedEntity) {
      hm.deselectEntity();
    }

    hm.setActiveRoom(roomId);

    const destinationHex = hm.findHexByCoords(destination.q, destination.r);
    if (destinationHex) {
      const previousSelectedHex = hm.stateManager.get('selectedHex');
      if (previousSelectedHex && previousSelectedHex !== destinationHex) {
        hm.onHexOut(previousSelectedHex);
      }
      hm.setSelectedHex(destinationHex);
    }

    const newPlayerEntity = hm.findLaunchPlayerEntity();
    if (newPlayerEntity) {
      hm.selectEntity(newPlayerEntity);
      if (hm.uiManager && hm.launchCharacter) {
        hm.uiManager.showLaunchCharacter(hm.launchCharacter);
      }
    }

    if (typeof hm.stateSync?.sync === 'function') {
      hm.stateSync.sync({ force: true, silent: true }).catch((err) => {
        console.warn('[Navigation] Post-transition state sync failed:', err);
      });
    }

    console.log('[Navigation] Room transition complete:', roomId, metadata);
  }

  applyAuthoritativeNavigation(nav) {
    const hm = this._hexmap;
    const targetH3 = String(
      nav?.target_h3_index_res14
      || nav?.destination?.h3_index_res14
      || nav?.entry_hex?.h3_index_res14
      || ''
    ).trim();
    const worldId = String(nav?.world_id || nav?.destination?.world_id || '').trim();
    const targetLevelId = Number(
      nav?.target_level_id
      ?? nav?.destination?.level_id
      ?? nav?.to_level_id
    );
    if (!targetH3 || !worldId || !Number.isInteger(targetLevelId)) {
      throw new Error('Navigation receipt contract violation: target H3, world_id, and level_id are required.');
    }
    const targetRoomId = String(nav?.target_room_id || '').trim();

    if (!hm.dungeonData || typeof hm.dungeonData !== 'object') {
      hm.dungeonData = {};
    }
    if (!hm.dungeonData.rooms || typeof hm.dungeonData.rooms !== 'object') {
      hm.dungeonData.rooms = {};
    }

    if (nav.room && typeof nav.room === 'object') {
      const contextRoomId = targetRoomId || nav.destination?.room_id || '';
      if (contextRoomId) {
        hm.dungeonData.rooms[contextRoomId] = nav.room;
      }
    }
    // Presentation-only contract: this client adapter must only apply the
    // server-authored navigation payload. Missing navigation_capabilities is a
    // server defect and must not be converted into a local empty-exit state.
    if (!Array.isArray(nav.navigation_capabilities)) {
      throw new Error('Navigation receipt contract violation: navigation_capabilities is required for client rendering.');
    }
    hm.dungeonData.navigation_capabilities = nav.navigation_capabilities;

    this.mergeNavigationEntities(nav.entities || []);
    this.mergeNavigationConnections(nav.connections || []);
    this.updateSelectedEntityDungeonPlacement(targetRoomId, nav.entry_hex || null, {
      h3: targetH3,
      worldId,
      levelId: targetLevelId,
    });
    this.finalizeRoomTransition(targetRoomId, nav.entry_hex || null, {
      source: 'server-navigation',
      destination: nav.destination || null,
    });

    return true;
  }

}

export default HexmapNavigation;
