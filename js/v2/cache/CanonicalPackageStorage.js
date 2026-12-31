export class CanonicalPackageStorage {
  constructor() {
    this.databaseName = 'forseti-canonical-cache';
    this.schemaVersion = 1;
    this.storeName = 'projections';
  }

  async open() {
    if (this.databasePromise) {
      return this.databasePromise;
    }
    if (typeof indexedDB === 'undefined') {
      return null;
    }
    this.databasePromise = new Promise((resolve, reject) => {
      const request = indexedDB.open(this.databaseName, this.schemaVersion);
      request.onupgradeneeded = () => {
        const database = request.result;
        if (!database.objectStoreNames.contains(this.storeName)) {
          const store = database.createObjectStore(this.storeName, { keyPath: 'projection_key' });
          store.createIndex('source_version', ['source_dungeon_id', 'source_version_id']);
          store.createIndex('district', ['world_id', 'level_id', 'district_h3']);
          store.createIndex('last_used_at', 'last_used_at');
        }
      };
      request.onerror = () => reject(request.error);
      request.onsuccess = () => resolve(request.result);
    });
    return this.databasePromise;
  }

  async get(projectionKey) {
    try {
      const database = await this.open();
      if (!database) return { status: 'unavailable', reason: 'indexeddb_unavailable' };
      const value = await new Promise((resolve, reject) => {
        const transaction = database.transaction(this.storeName, 'readonly');
        const request = transaction.objectStore(this.storeName).get(projectionKey);
        request.onerror = () => reject(request.error);
        request.onsuccess = () => resolve(request.result || null);
      });
      return value
        ? { status: 'hit', record: value }
        : { status: 'miss' };
    } catch (error) {
      return { status: 'unavailable', reason: error?.message || String(error) };
    }
  }

  async put(record) {
    const database = await this.open();
    if (!database) return { status: 'unavailable', reason: 'indexeddb_unavailable' };
    try {
      await new Promise((resolve, reject) => {
        const transaction = database.transaction(this.storeName, 'readwrite');
        transaction.onerror = () => reject(transaction.error);
        transaction.oncomplete = () => resolve();
        transaction.objectStore(this.storeName).put({
          ...record,
          created_at: Number(record.created_at || Date.now()),
          last_used_at: Date.now(),
        });
      });
      return { status: 'stored' };
    } catch (error) {
      return { status: 'unavailable', reason: error?.message || String(error) };
    }
  }

  async touch(record) {
    if (!record) return;
    await this.put({ ...record, last_used_at: Date.now() });
  }

  async delete(projectionKey) {
    const database = await this.open();
    if (!database) return;
    await new Promise((resolve, reject) => {
      const transaction = database.transaction(this.storeName, 'readwrite');
      transaction.onerror = () => reject(transaction.error);
      transaction.oncomplete = () => resolve();
      transaction.objectStore(this.storeName).delete(projectionKey);
    });
  }

  async clear() {
    const database = await this.open();
    if (!database) return;
    await new Promise((resolve, reject) => {
      const transaction = database.transaction(this.storeName, 'readwrite');
      transaction.onerror = () => reject(transaction.error);
      transaction.oncomplete = () => resolve();
      transaction.objectStore(this.storeName).clear();
    });
  }

  async prune({ maxEntries = 64, maxBytes = 64 * 1024 * 1024, keepKeys = [] } = {}) {
    const database = await this.open();
    if (!database) return;
    const records = await new Promise((resolve, reject) => {
      const transaction = database.transaction(this.storeName, 'readonly');
      const request = transaction.objectStore(this.storeName).getAll();
      request.onerror = () => reject(request.error);
      request.onsuccess = () => resolve(request.result || []);
    });
    const retained = new Set((keepKeys || []).map(String));
    let entries = records.length;
    let bytes = records.reduce((sum, record) => sum + Number(record.byte_size || 0), 0);
    records.sort((a, b) => Number(a.last_used_at || 0) - Number(b.last_used_at || 0));
    for (const record of records) {
      if (entries <= maxEntries && bytes <= maxBytes) break;
      if (retained.has(String(record.projection_key))) continue;
      await new Promise((resolve, reject) => {
        const transaction = database.transaction(this.storeName, 'readwrite');
        transaction.onerror = () => reject(transaction.error);
        transaction.oncomplete = () => resolve();
        transaction.objectStore(this.storeName).delete(record.projection_key);
      });
      entries -= 1;
      bytes -= Number(record.byte_size || 0);
    }
  }
}
