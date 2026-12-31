import assert from 'node:assert/strict';
import { GameCoordinatorApi } from '../js/game-coordinator/GameCoordinatorApi.js';

class FakeEventSource {
  static created = null;
  listeners = new Map();
  closed = false;
  constructor(url) {
    this.url = url;
    FakeEventSource.created = this;
  }
  addEventListener(name, listener) {
    this.listeners.set(name, listener);
  }
  close() {
    this.closed = true;
  }
  emit(name, value) {
    this.listeners.get(name)?.(value);
  }
}

const previous = globalThis.EventSource;
globalThis.EventSource = FakeEventSource;
try {
  const api = new GameCoordinatorApi(7);
  const received = [];
  const stream = api.openEventStream({
    since: 42,
    onEvent: (event) => received.push(event),
  });
  assert.equal(stream.url, '/api/game/7/events/stream?since=42');
  stream.emit('game-delta', { data: JSON.stringify({ id: 43, type: 'actor_moved' }) });
  assert.equal(received.length, 1);
  assert.equal(received[0].id, 43);
  stream.close();
  assert.equal(stream.closed, true);
} finally {
  globalThis.EventSource = previous;
}

console.log('game_event_stream_transport_test: ok');
