/**
 * @file
 * GameCoordinatorApi — unified API client for the Game Coordinator server endpoints.
 *
 * Replaces direct combat API calls with a single coherent interface that speaks
 * the unified action protocol: { type, actor, target, params, client_state_version }.
 *
 * All methods return Promises resolving to the server response JSON.
 */

const jsonHeaders = {
  'Content-Type': 'application/json',
  'Accept': 'application/json',
  'X-Requested-With': 'XMLHttpRequest',
};

/**
 * GET request returning parsed JSON.
 * @param {string} url
 * @returns {Promise<object>}
 */
async function getJson(url, options = {}) {
  const res = await fetch(url, {
    method: 'GET',
    headers: { 'Accept': 'application/json' },
    credentials: 'include',
    signal: options.signal,
  });
  if (!res.ok) {
    const text = await res.text();
    throw new Error(`GET ${url} failed ${res.status}: ${text}`);
  }
  const ct = res.headers.get('content-type') || '';
  return ct.includes('application/json') ? res.json() : {};
}

/**
 * POST request with JSON body.
 * @param {string} url
 * @param {object} body
 * @returns {Promise<object>}
 */
async function postJson(url, body) {
  const res = await fetch(url, {
    method: 'POST',
    headers: jsonHeaders,
    credentials: 'include',
    body: JSON.stringify(body || {}),
  });
  const ct = res.headers.get('content-type') || '';
  const raw = await res.text();
  let parsed = null;
  if (ct.includes('application/json') && raw) {
    try {
      parsed = JSON.parse(raw);
    } catch (_err) {
      parsed = null;
    }
  }

  if (!res.ok) {
    const detail = (parsed && typeof parsed === 'object')
      ? JSON.stringify(parsed)
      : raw;
    const err = new Error(`POST ${url} failed ${res.status}: ${detail}`);
    err.status = res.status;
    if (parsed && typeof parsed === 'object') {
      err.payload = parsed;
    }
    throw err;
  }

  return ct.includes('application/json') && parsed && typeof parsed === 'object' ? parsed : {};
}

export class GameCoordinatorApi {
  /**
   * @param {number} campaignId
   */
  constructor(campaignId) {
    this.campaignId = campaignId;
    this.baseUrl = `/api/game/${campaignId}`;
  }

  // =========================================================================
  // Core Coordinator Endpoints
  // =========================================================================

  /**
   * Send a player action intent to the server.
   *
   * @param {string} type - Action type (move, strike, search, interact, talk, etc.)
   * @param {string} actor - Actor entity_instance_id
   * @param {object} [params={}] - Action-specific parameters
   * @param {object} [options={}] - Additional options
   * @param {string} [options.target] - Target entity_instance_id
   * @param {number} [options.stateVersion] - Client's current state_version for optimistic concurrency
   * @returns {Promise<object>} Server response { success, game_state, events, available_actions, ... }
   */
  async sendAction(type, actor, params = {}, options = {}) {
    const payload = {
      type,
      actor,
      params,
    };
    if (options.target) {
      payload.target = options.target;
    }
    if (options.stateVersion != null) {
      payload.client_state_version = options.stateVersion;
    }
    return postJson(`${this.baseUrl}/action`, payload);
  }

  /**
   * Get the full game state from the server.
   *
   * @param {object} [options={}]
   * @param {string} [options.actor] - Preferred runtime actor instance id
   * @param {number} [options.characterId] - Fallback campaign character id
   * @returns {Promise<object>} { success, game_state, available_actions, event_log_cursor }
   */
  async getState(options = {}) {
    const params = new URLSearchParams();
    if (options.actor) {
      params.set('actor', String(options.actor));
    }
    if (options.characterId != null && Number(options.characterId) > 0) {
      params.set('character_id', String(Number(options.characterId)));
    }
    const query = params.toString();
    return getJson(`${this.baseUrl}/state${query ? `?${query}` : ''}`, {
      signal: options.signal,
    });
  }

  /**
   * Manually trigger a phase transition.
   *
   * @param {string} targetPhase - Target phase (currently encounter only)
   * @param {object} [context={}] - Transition context (e.g. encounter_context)
   * @returns {Promise<object>} { success, game_state, events }
   */
  async transitionPhase(targetPhase, context = {}) {
    return postJson(`${this.baseUrl}/transition`, {
      target_phase: targetPhase,
      context,
    });
  }

  /**
   * Poll for events since a cursor (for timeline/log updating).
   *
   * @param {number} [since=0] - Event ID cursor
   * @returns {Promise<object>} { events: [...], latest_cursor }
   */
  async getEventsSince(since = 0) {
    return getJson(`${this.baseUrl}/events?since=${since}`);
  }

  openEventStream({ since = 0, onEvent, onReconnect, onError } = {}) {
    if (typeof EventSource !== 'function') {
      return null;
    }
    const stream = new EventSource(`${this.baseUrl}/events/stream?since=${encodeURIComponent(String(since))}`);
    stream.addEventListener('game-delta', (message) => {
      try {
        const event = JSON.parse(message.data);
        onEvent?.(event);
      }
      catch (error) {
        onError?.(error);
      }
    });
    stream.addEventListener('open', () => onReconnect?.());
    stream.addEventListener('error', (error) => onError?.(error));
    return stream;
  }

  /**
   * Run one browser-driven player-agent harness step.
   *
   * @param {object} profile
   * @param {object} [runState={}]
   * @returns {Promise<object>}
   */
  async runPlayerAgentStep(profile, runState = {}) {
    return postJson(`${this.baseUrl}/player-agent/step`, {
      profile: profile || {},
      run_state: runState || {},
    });
  }

  // =========================================================================
  // Convenience Methods (typed wrappers around sendAction)
  // =========================================================================

  /**
   * Move an entity to a hex.
   * @param {string} actor - Entity instance ID
   * @param {number} q - Target hex Q
   * @param {number} r - Target hex R
   * @param {number} [stateVersion]
   */
  async move(actor, q, r, stateVersion) {
    return this.sendAction('move', actor, { target_hex: { q, r } }, { stateVersion });
  }

  /**
   * Perform a strike (attack).
   * @param {string} actor - Attacker entity instance ID
   * @param {string} target - Target entity instance ID
   * @param {object} [params={}] - Weapon, etc.
   * @param {number} [stateVersion]
   */
  async strike(actor, target, params = {}, stateVersion) {
    return this.sendAction('strike', actor, params, { target, stateVersion });
  }

  /**
   * Interact with an entity or object.
   * @param {string} actor - Actor entity instance ID
   * @param {string} target - Target entity instance ID
   * @param {string} [interactionType='generic'] - Interaction sub-type
   * @param {number} [stateVersion]
   */
  async interact(actor, target, interactionType = 'generic', stateVersion) {
    return this.sendAction('interact', actor, { interaction_type: interactionType }, { target, stateVersion });
  }

  /**
   * Talk to an NPC or in combat.
   * @param {string} actor
   * @param {string} target
   * @param {string} message
   * @param {number} [stateVersion]
   */
  async talk(actor, target, message, stateVersion) {
    return this.sendAction('talk', actor, { message }, { target, stateVersion });
  }

  /**
   * Search the current area.
   * @param {string} actor
   * @param {number} [stateVersion]
   */
  async search(actor, stateVersion) {
    return this.sendAction('search', actor, { search_mode: 'explicit' }, { stateVersion });
  }

  /**
   * End the current turn (encounter phase).
   * @param {string} actor
   * @param {number} [stateVersion]
   */
  async endTurn(actor, stateVersion) {
    return this.sendAction('end_turn', actor, {}, { stateVersion });
  }

  /**
   * Request a rest action.
   * @param {string} actor
   * @param {string} [restType='short'] - 'short' or 'long'
   * @param {number} [stateVersion]
   */
  async rest(actor, restType = 'short', stateVersion) {
    return this.sendAction('rest', actor, { rest_type: restType }, { stateVersion });
  }

  /**
   * Stride (movement in encounter).
   * @param {string} actor
   * @param {number} q
   * @param {number} r
   * @param {number} [stateVersion]
   */
  async stride(actor, q, r, stateVersion) {
    return this.sendAction('stride', actor, { target_hex: { q, r } }, { stateVersion });
  }

  /**
   * Cast a spell.
   * @param {string} actor
   * @param {string} [target]
   * @param {object} [params={}]
   * @param {number} [stateVersion]
   */
  async castSpell(actor, target, params = {}, stateVersion) {
    return this.sendAction('cast_spell', actor, params, { target, stateVersion });
  }
}

export default GameCoordinatorApi;
