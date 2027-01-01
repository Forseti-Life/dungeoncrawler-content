const STORAGE_KEY = 'dc:debug:subsystems';
const ALL_SUBSYSTEM = '*';

const SUBSYSTEM_PATTERNS = [
  ['los', /(?:\blos\b|line[- ]of[- ]sight|visibility|fog|sight)/i],
  ['movement', /(?:movement|move(?:ment)?|navigation|navigate|click movement|actor-motion)/i],
  ['combat', /(?:combat|encounter|phase\s?manager|turn\s?management|action[\s-]rail)/i],
  ['runtime', /(?:game\s?coordinator|runtime|snapshot|sync|event[\s-]stream)/i],
  ['chat', /\bchat\b/i],
  ['quest', /\bquest\b/i],
  ['inventory', /\binventory\b/i],
  ['merchant', /\bmerchant\b/i],
  ['map', /(?:canvas|hexcanvas|hex\s?input|render\s?system|hexmap|\bmap\b)/i],
  ['boot', /(?:init|bootstrap|loaded|entrypoint|payload ready|module loaded)/i],
];

function normalize(value) {
  return [...new Set(String(value || '')
    .split(/[,\s]+/)
    .map((entry) => entry.trim().toLowerCase())
    .filter(Boolean))];
}

export function classifyDebugSubsystem(args = []) {
  const text = args
    .slice(0, 2)
    .map((value) => typeof value === 'string' || typeof value === 'number'
      ? String(value)
      : '')
    .join(' ');
  const match = SUBSYSTEM_PATTERNS.find(([, pattern]) => pattern.test(text));
  return match ? match[0] : 'general';
}

export function createClientDebug({
  consoleRef = globalThis.console,
  storage = globalThis.window?.localStorage || null,
  query = globalThis.window?.location?.search || '',
} = {}) {
  const original = {
    log: consoleRef?.log?.bind(consoleRef),
    info: consoleRef?.info?.bind(consoleRef),
    debug: consoleRef?.debug?.bind(consoleRef),
  };
  let installed = false;
  let active = new Set();
  let persistenceEnabled = true;

  const readQuery = () => {
    try {
      return new URLSearchParams(query).get('dc_debug');
    } catch {
      return null;
    }
  };
  const stored = storage?.getItem?.(STORAGE_KEY) || '';
  const requested = readQuery();
  active = new Set(normalize(
    requested !== null ? requested : (stored || ALL_SUBSYSTEM)
  ));

  const save = () => {
    if (!persistenceEnabled) return;
    try {
      if (active.size) storage?.setItem?.(STORAGE_KEY, [...active].join(','));
      else storage?.removeItem?.(STORAGE_KEY);
    } catch {
      persistenceEnabled = false;
    }
  };
  const enabled = (subsystem) => active.has(ALL_SUBSYSTEM) || active.has(subsystem);
  const filter = (method) => {
    if (!installed || !original[method]) return () => {};
    return (...args) => {
      if (enabled(classifyDebugSubsystem(args))) {
        original[method](...args);
      }
    };
  };
  const install = () => {
    if (installed || !consoleRef) return api;
    installed = true;
    consoleRef.log = filter('log');
    consoleRef.info = filter('info');
    consoleRef.debug = filter('debug');
    return api;
  };
  const restore = () => {
    if (!installed) return;
    consoleRef.log = original.log;
    consoleRef.info = original.info;
    consoleRef.debug = original.debug;
    installed = false;
  };
  const api = {
    install,
    restore,
    set(value) {
      active = new Set(normalize(value));
      save();
      return this.status();
    },
    enable(...subsystems) {
      normalize(subsystems.join(' ')).forEach((subsystem) => active.add(subsystem));
      save();
      return this.status();
    },
    disable(...subsystems) {
      normalize(subsystems.join(' ')).forEach((subsystem) => active.delete(subsystem));
      save();
      return this.status();
    },
    all() {
      return this.set(ALL_SUBSYSTEM);
    },
    off() {
      return this.set('');
    },
    isEnabled(subsystem) {
      return enabled(String(subsystem || '').trim().toLowerCase());
    },
    status() {
      return {
        active: [...active],
        subsystemNames: [
          'movement',
          'los',
          'combat',
          'runtime',
          'chat',
          'quest',
          'inventory',
          'merchant',
          'map',
          'boot',
          'general',
          ALL_SUBSYSTEM,
        ],
      };
    },
    storageKey: STORAGE_KEY,
  };
  return api;
}

export function installClientDebug() {
  if (!globalThis.console) return null;
  const existing = globalThis.window?.dcDebug || null;
  if (existing?.status && existing?.install) return existing;
  const debug = createClientDebug().install();
  if (globalThis.window) globalThis.window.dcDebug = debug;
  return debug;
}

if (globalThis.window?.document) {
  installClientDebug();
}
