import type { SchemaField } from '../../types';

/**
 * The Object Cache page's grouping of its settings, and the pure rules the
 * panel draws from. Kept apart from the component so they can be tested
 * without rendering it.
 */

/** The fields most sites set once: which server, where, and how to log in. */
export const CONNECTION_KEYS = [
  'backend',
  'redis_host',
  'redis_port',
  'redis_user',
  'redis_password',
  'redis_database',
  'memcached_host',
  'memcached_port',
] as const;

/** Rarely changed; folded inside Advanced. */
export const ADVANCED_KEYS = [
  'redis_scheme',
  'redis_tls_verify',
  'redis_tls_ca',
  'redis_tls_cert',
  'redis_tls_key',
  'redis_topology',
  'redis_servers',
  'redis_sentinel_service',
  'key_prefix',
] as const;

/** Tuning almost no site needs; a second fold at the foot of Advanced. */
export const MORE_KEYS = [
  'redis_client',
  'connection_timeout',
  'read_timeout',
  'persistent',
  'maxttl',
  'serializer',
] as const;

const CONNECTION = new Set<string>(CONNECTION_KEYS);
const ADVANCED = new Set<string>(ADVANCED_KEYS);
const MORE = new Set<string>(MORE_KEYS);

export type FieldGroup = 'connection' | 'advanced' | 'more' | 'other';

export function groupOf(key: string): FieldGroup {
  if (CONNECTION.has(key)) return 'connection';
  if (ADVANCED.has(key)) return 'advanced';
  if (MORE.has(key)) return 'more';
  return 'other';
}

/** One line under each label, about the setting itself. The schema's longer text sits behind the info button. */
export const SHORT_HELP: Record<string, string> = {
  backend: 'What your host provides.',
  redis_host: 'Usually 127.0.0.1 when Redis runs on this server.',
  redis_port: 'Usually 6379.',
  redis_user: 'Only if your host gave you one.',
  redis_password: 'Leave blank if there is none.',
  redis_database: '0 to 15. Each site on a shared server needs its own.',
  memcached_host: 'Usually 127.0.0.1 when Memcached runs on this server.',
  memcached_port: 'Usually 11211.',
  redis_scheme: 'Whether the connection to Redis is encrypted.',
  redis_tls_verify: 'Turn off only for a self-signed certificate.',
  redis_tls_ca: 'The CA file your provider gave you. Optional.',
  redis_tls_cert: 'Only if Redis asks for a client certificate.',
  redis_tls_key: 'Leave blank if the certificate file holds the key.',
  redis_topology: 'How your Redis servers are arranged. Most sites use One server.',
  redis_servers: 'host:port, separated by commas.',
  redis_sentinel_service: 'Usually mymaster.',
  key_prefix: 'Leave blank unless your host gave you one.',
  redis_client: 'The PHP code that talks to Redis.',
  connection_timeout: 'How long to wait for the server before giving up.',
  read_timeout: 'How long to wait for an answer once connected.',
  persistent: 'Reuse one connection across page loads.',
  maxttl: 'Values saved with no expiry expire after this. 0 for never.',
  serializer: 'How values are written. igbinary is smaller.',
};

/** Shorter option names than the schema's, where the schema's crowd the control. */
export const OPTION_LABELS: Record<string, Record<string, string>> = {
  redis_topology: { standalone: 'One server', replication: 'Primary + replicas', sentinel: 'Sentinel', cluster: 'Cluster' },
  redis_client: { auto: 'Automatic (recommended)', phpredis: 'phpredis', relay: 'Relay', builtin: 'Built-in' },
  serializer: { php: 'PHP', igbinary: 'igbinary' },
};

/** One line under a choice, about the option that is selected now. */
export const OPTION_HELP: Record<string, Record<string, string>> = {
  backend: {
    redis: 'The usual choice. Most hosts offer Redis.',
    memcached: 'Only if your host offers Memcached and not Redis.',
  },
  redis_scheme: {
    tcp: 'Plain connection. Fine on the same server or a private network.',
    tls: 'Encrypted. Most managed Redis services need it.',
  },
  redis_topology: {
    standalone: 'One Redis server does everything.',
    replication: 'Writes go to the primary, reads to a replica.',
    sentinel: 'Sentinels say which server is the primary.',
    cluster: 'Several servers share the keys.',
  },
  redis_client: {
    auto: 'Uses phpredis when PHP has it, otherwise the built-in client.',
    phpredis: 'The phpredis PHP extension. Fastest when installed.',
    relay: 'The Relay extension. Only if your host installed it.',
    builtin: 'xSpeed’s own client. Works everywhere.',
  },
  serializer: {
    php: 'PHP’s own format. Works everywhere.',
    igbinary: 'Smaller values. Needs the igbinary PHP extension; without it xSpeed writes PHP’s format.',
  },
};

/** Past this many options a choice is a dropdown; up to it, a segmented control. */
export const SEGMENTED_MAX = 2;

function normalise(spec: SchemaField | undefined, value: unknown): string {
  if (spec?.type === 'bool') return value === undefined || value === null ? '' : String(Boolean(value));
  return value === undefined || value === null ? '' : String(value);
}

/** Whether a value is the schema default, treating 1 and "1" alike. A field with no default never counts as changed. */
export function isDefault(spec: SchemaField | undefined, value: unknown): boolean {
  if (!spec || !Object.prototype.hasOwnProperty.call(spec, 'default')) return true;
  return normalise(spec, value) === normalise(spec, spec.default);
}

/**
 * Visible fields of a folded group whose value is not the default, in schema
 * order. `ignore` drops a field whose non-default value nobody chose, such as
 * the key prefix xSpeed fills in itself on enable.
 */
export function advancedChanges(
  visible: Array<[string, SchemaField]>,
  values: Record<string, unknown>,
  ignore: (key: string) => boolean = () => false,
  group: FieldGroup = 'advanced'
): Array<{ key: string; label: string }> {
  return visible
    .filter(([key, spec]) => groupOf(key) === group && !ignore(key) && !isDefault(spec, values[key]))
    .map(([key, spec]) => ({ key, label: spec.label ?? key }));
}

/** The schema fields whose draft value differs from the saved one. */
export function draftChanges(
  schema: Record<string, SchemaField>,
  saved: Record<string, unknown>,
  draft: Record<string, unknown>
): string[] {
  return Object.keys(schema).filter((key) => normalise(schema[key], saved[key]) !== normalise(schema[key], draft[key]));
}

export interface ConnectionTest {
  ok: boolean;
  message: string;
  backend?: string;
  latency_ms?: number | null;
}

export type ApplyResult<T> =
  | { saved: true; test: ConnectionTest; result: T }
  | { saved: false; test: ConnectionTest | null; reason: string };

/**
 * Test the draft, and save it only when the test passes. Saving a connection
 * the server refuses would point a live cache at nothing; the panel used to
 * autosave every keystroke of the host while the drop-in was serving pages.
 */
export async function testThenSave<T>(
  draft: Record<string, unknown>,
  test: (draft: Record<string, unknown>) => Promise<ConnectionTest>,
  save: (draft: Record<string, unknown>) => Promise<T>
): Promise<ApplyResult<T>> {
  let result: ConnectionTest;
  try {
    result = await test(draft);
  } catch (e) {
    return { saved: false, test: null, reason: `Not saved: the connection test did not run (${e instanceof Error ? e.message : String(e)}).` };
  }
  if (!result || !result.ok) {
    const message = (result?.message ?? '').trim();
    const why = message ? ` ${message}${/[.!?]$/.test(message) ? '' : '.'}` : '';
    return { saved: false, test: result ?? null, reason: `Not saved: the connection test failed.${why} Your current settings are unchanged.` };
  }
  return { saved: true, test: result, result: await save(draft) };
}

export interface FlushLike {
  caller: string;
  cause: string;
}

/** "xSpeed Cache (plugin)" from "plugin: xSpeed Cache", in the words an admin reads. */
export function flushWho(caller: string): string {
  const c = (caller || '').trim();
  if (c === '' || c === 'unknown') return 'Unknown code';
  const m = /^(plugin|theme|mu-plugin|drop-in):\s*(.+)$/i.exec(c);
  if (m) return `${m[2]} (${m[1].toLowerCase()})`;
  return c;
}

/** "during a scheduled task (WP-Cron)" from "WP-Cron", keeping the hook name. */
export function flushWhy(cause: string): string {
  let c = (cause || '').trim();
  let hook = '';
  const h = /\s\(([^()]+)\)$/.exec(c);
  if (h) {
    hook = h[1];
    c = c.slice(0, h.index).trim();
  }
  let text: string;
  if (c === '') text = '';
  else if (c === 'WP-Cron') text = 'during a scheduled task (WP-Cron)';
  else if (c.startsWith('WP-CLI: ')) text = `by the command ${c.slice('WP-CLI: '.length)}`;
  else {
    const r = /^([A-Z]+)\s+REST\s+(.+)$/.exec(c);
    const p = /^([A-Z]+)\s+(\/.*)$/.exec(c);
    if (r) text = `from a REST request to ${r[2]}`;
    else if (p) text = `from a ${p[1] === 'GET' ? 'visit to' : `${p[1]} request to`} ${p[2]}`;
    else text = c;
  }
  if (hook) text = text ? `${text}, on ${hook}` : `on ${hook}`;
  return text;
}

/** What each drop-in reason means, in the words the status card uses. */
export const REASON_TEXT: Record<string, string> = {
  backoff: 'Redis did not answer a moment ago, so pages skip it for a few seconds and then try again.',
  timeout: 'Redis accepted the connection but did not answer within the read timeout.',
  connect_failed: 'Could not connect to the cache server.',
  auth_failed: 'Redis refused the username or password.',
  select_failed: 'Redis refused the database number.',
  connection_lost: 'The connection to Redis dropped.',
  stale_after_outage: 'Redis is back, but it would not clear what it held from before the outage, so pages skip it until it does.',
  tls_failed: 'The TLS connection to Redis failed, so pages run without the object cache. Check the CA file and that the certificate names the Redis host.',
  sentinel_failed: 'No sentinel said which server is the primary. Check the sentinel list and the service name.',
  cluster_failed: 'No cluster node said which server holds this site’s keys. Check the server list.',
  topology_changed: 'The cluster moved this site’s keys or is failing over. The next page asks it again.',
  topology_unavailable: 'xSpeed could not load the code it needs for TLS, Sentinel or Cluster. Reinstall the plugin.',
};

/** The backend's name as the status card writes it. */
export const backendName = (backend: string | undefined): string =>
  backend === 'memcached' ? 'Memcached' : 'Redis';

/**
 * Reasons either backend can give. Their text names Redis; for Memcached it
 * names Memcached, so an outage there does not send the admin to Redis. The
 * other reasons (TLS, Sentinel, Cluster, ACL, database) exist only for Redis.
 */
const ANY_BACKEND_REASONS = ['backoff', 'timeout', 'connection_lost', 'stale_after_outage'];

/** The status card's sentence for a drop-in reason, naming the backend in use. */
export const reasonText = (reason: string, backend: string | undefined): string => {
  const text = REASON_TEXT[reason] ?? reason;
  return ANY_BACKEND_REASONS.includes(reason) ? text.replace(/\bRedis\b/g, backendName(backend)) : text;
};

/**
 * The note for an Enable the server refused. Its message starts "Could not
 * enable:" and may end without a full stop, which ran two sentences
 * together. (#1071)
 */
export const refusedEnableMessage = (serverMessage: string): string => {
  const why = serverMessage.replace(/^Could not enable:\s*/i, '').trim();
  return `Not enabled. ${/[.!?]$/.test(why) ? why : `${why}.`} Nothing was saved.`;
};
