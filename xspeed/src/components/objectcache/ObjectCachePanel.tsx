import { useResolvedSettings } from '../useResolvedSettings';
import { createContext, useContext, useEffect, useRef, useState } from 'react';
import { Server, RefreshCw, Trash2, Copy, CheckCircle2, AlertCircle, Power, Plug, ChevronDown, Settings } from 'lucide-react';
import { Toggle } from '../Toggle';
import { Callout } from '../Callout';
import { api } from '../../api/client';
import { reconcileSaved } from '../reconcileSaved';
import { renderField } from '../ModulePanel';
import { DefinedInConfig, HeldBySetting } from '../DefinedInConfig';
import { OverrideConfirm } from '../OverrideConfirm';
import { InlineConfirm } from '../InlineConfirm';
import type { SchemaField, SettingOrigin } from '../../types';
import type { PanelProps } from '../customPanels';
import { canCopy, copyText } from '../../copyText';
import { PanelCards } from '../panelCards';
import { useVisibleFields } from '../fieldVisibility';
import { InfoPopover } from '../InfoPopover';
import { Select } from '../Select';
import { Modal } from '../Modal';
import { FIELD_SCROLL_EVENT, requestFieldScroll, takeFieldRequest } from '../scrollToField';
import { OPTION_HELP, OPTION_LABELS, SEGMENTED_MAX, SHORT_HELP, advancedChanges, backendName, draftChanges, flushWhy, flushWho, groupOf, reasonText, refusedEnableMessage, testThenSave } from './objectCacheForm';

interface DropinSyncFailure {
  attempts: number;
  last_attempt: number;
  next_retry: number;
  last_error: string;
}

/** `insights` carries the activity card after the flush, so it redraws without a reload. */
type FlushResponse = ({ ok: true; scope?: 'site' | 'network' } | { ok: false; reason?: 'permission_denied' | 'failed' }) & { insights?: Insights | null };

interface DetectResponse {
  drop_in_installed: boolean;
  dropin_sync?: DropinSyncFailure | null;
  /** Installed AND carrying our tag — false when another plugin owns it. */
  drop_in_is_ours?: boolean;
  drop_in_path: string;
  drop_in_label: string;
  backend: string;
  wp_cache_active: boolean;
  class_available: Record<string, boolean>;
  /**
   * Present only when the backend connects but REFUSES WRITES — a key prefix
   * outside an ACL namespace (NOPERM) is the case that matters. Everything
   * else here reads healthy in that state, which is why the panel said
   * "Redis ready" over a cache that stored nothing. (#398)
   */
  write_probe?: { ok: false; message: string; at: number };
  /**
   * Who owns a foreign drop-in and how a switch to xSpeed would go. `refuse`
   * means we cannot switch safely and `reason` says where to turn it off.
   * (#686)
   */
  owner?: {
    state: 'none' | 'ours' | 'foreign';
    label: string;
    plugin: string;
    /** The owning plugin is active (a replace then means its object cache is off). */
    active?: boolean;
    strategy: 'deactivate' | 'feature_off' | 'replace' | 'refuse' | '';
    reason: string;
    plan: string[];
  } | null;
  /** The plugin a switch replaced, which Disable can put back. */
  /** turn_on_at: a switch by 1.4.x saved its object cache off; where to turn it back on. */
  previous_owner?: { label: string; turn_on_at?: string } | null;
  /** Why the running drop-in is not using its backend, '' when it is. (#934) */
  reason?: string;
  /** WP_REDIS_DISABLED or XSPEED_OC_DISABLED when one is set. (#934) */
  disabled_by?: string;
  /** Unix time of the next connection attempt after a failure, 0 when none is pending. */
  backoff_until?: number;
  /** What the reason is about, such as the OpenSSL error for tls_failed. (#938) */
  reason_detail?: string;
  /** During a backoff, the reason of the failure that started it. (#938) */
  backoff_reason?: string;
  /** How the running drop-in reached Redis this request. (#938) */
  topology?: { mode: string; node: string; replica: string; tls: boolean } | null;
  /** The last write Redis refused, in the last day. (#977) */
  write_refused?: { reason: string; at: number; server?: string } | null;
  /** Another plugin's drop-in, or none, where xSpeed's was installed. (#934) */
  replaced?: { state: 'replaced' | 'missing'; label: string } | null;
  /** Which keys of WP_REDIS_CONFIG a switch carries over. Never values. */
  redis_config?: RedisConfigSummary | null;
  /** Before/after numbers of the last switch, and the clean-up it offers. */
  switch_summary?: SwitchSummary | null;
  /** Sampled hit ratio and the flush log (#937). */
  insights?: Insights;
  /**
   * A site administrator of a network: the shared connection is read-only
   * and Flush clears this site only. (#1081)
   */
  network_locked?: boolean;
}

interface FlushEntry {
  t: number;
  scope: 'full' | 'group';
  group: string;
  ok: boolean;
  vetoed: boolean;
  cause: string;
  caller: string;
}

interface Insights {
  ratio: number | null;
  samples: number;
  ms_per_request: number | null;
  calls_per_request: number | null;
  commands_per_request?: number | null;
  /** Keys Redis evicted in the last hour; null until two readings exist. */
  evicted_per_hour?: number | null;
  flushes: FlushEntry[];
}

interface RedisConfigSummary {
  from: string;
  /** Keys whose value the switch uses. */
  carried: string[];
  not_carried: string[];
  /** Keys a saved field replaces: the switch uses the saved value. */
  saved_wins?: string[];
  blockers: string[];
  /** The old plugin's prefix. */
  prefix: string;
  /** What the switch will connect to, from the same resolver it runs on. */
  server?: string;
  database?: number;
  key_prefix?: string;
}

interface Measure {
  backend: string;
  hits: number;
  misses: number;
  ratio: number | null;
  keys: number | null;
  /** Redis used_memory in bytes. */
  memory?: number | null;
  /** Median round trip of a few PINGs, in milliseconds. */
  latency_ms?: number | null;
  /** Redis commands of one home page request, from that request's own connection. */
  commands?: CommandCount | null;
  at: number;
}

interface CommandCount {
  commands: number | null;
  /** Why there is no count: persistent, not_reported, unreachable, no_report, no_access, old_cache. */
  reason: string;
}

interface WarmUp {
  status: 'queued' | 'done';
  at: number;
  limit: number;
  urls?: number;
  warmed?: number;
  failed?: number;
}

interface SwitchSummary {
  label: string;
  prefix: string;
  before: Measure;
  after: Measure;
  can_clean: boolean;
  needs_confirm: boolean;
  error_file: boolean;
  /** What the clean-up runs did so far: keys is the total over every run. */
  cleanup: null | {
    at: number;
    reached: boolean;
    done: boolean;
    keys: number;
    last: number;
    /** xSpeed's own keys the last run kept, when it shares the old prefix or database. */
    skipped?: number;
    /** Why Redis refused the last run's deletes, '' when it did not. */
    error?: string;
  };
  /** Where the old plugin kept its keys, as recorded at the switch. */
  source?: { server: string; database: number; prefix: string } | null;
  warm?: WarmUp | null;
  /** xSpeed's count, taken once the warm-up is done. */
  after_commands?: CommandCount | null;
}

interface CleanupResponse {
  ok: boolean;
  message: string;
  done: boolean;
  code?: string;
  switch_summary?: SwitchSummary | null;
}

const BACKOFF_NAMED = ['tls_failed', 'sentinel_failed', 'cluster_failed', 'auth_failed'];

const TOPOLOGY_LABEL: Record<string, string> = {
  replication: 'primary with replicas',
  sentinel: 'Sentinel',
  cluster: 'Cluster',
};

// Past tense: the record is the last refusal, which may be over. (#1071)
const REFUSAL_TEXT: Record<string, string> = {
  oom: 'Redis was out of memory and its policy refused new data (noeviction). xSpeed freed old cache generations straight away.',
  readonly: 'Redis was a read-only replica, as during a failover.',
  noperm: 'The Redis user was not allowed to write these keys (NOPERM). Check the Cache Key Prefix.',
  error: 'Redis answered the write with an error.',
};

interface TestResponse {
  ok: boolean;
  backend: string;
  message: string;
  latency_ms: number | null;
}

interface EnableResponse {
  ok: boolean;
  message: string;
  needs_takeover?: boolean;
  /** Disable only: whether the previous plugin came back, when asked to. */
  restored?: boolean | null;
  /** Disable only: xSpeed is off, and the admin turns the previous plugin's object cache back on. */
  pending?: boolean;
  steps: Record<string, boolean>;
  test?: TestResponse;
  detect: DetectResponse;
}


/*
 * Nothing on this page autosaves. Every field changes where the live cache
 * points or how it behaves, and an autosave of a half-typed host repointed a
 * serving drop-in at nothing. Edits stay a draft until "Test and save" passes
 * the connection test. The draft also keeps a password manager's fill-in of
 * the Redis username and password out of wp-config.php until the admin
 * accepts it. (#700)
 */
const CREDENTIAL_KEYS = ['redis_user', 'redis_password'] as const;

const BUTTON = 'flex items-center gap-1.5 text-[13px] px-3 py-1.5 rounded border border-line-strong text-ink hover:bg-panel transition-colors disabled:opacity-50';
const BUTTON_PRIMARY = 'flex items-center gap-1.5 text-[13px] px-3 py-1.5 rounded border border-primary bg-primary text-on-primary hover:border-primary-hover hover:bg-primary-hover transition-colors disabled:opacity-40 disabled:cursor-not-allowed';
const BUTTON_DANGER = 'flex items-center gap-1.5 text-[13px] px-3 py-1.5 rounded border border-red-300 dark:border-red-800 text-red-700 dark:text-red-300 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors disabled:opacity-50';
const CARD = 'border border-line bg-paper rounded-lg';

function parseSaved(json: string, fallback: Record<string, unknown>): Record<string, unknown> {
  if (!json) return fallback;
  try {
    return JSON.parse(json) as Record<string, unknown>;
  } catch {
    return fallback;
  }
}

/** "Redis · 127.0.0.1:6379 · database 2 · TLS · primary with replicas" for the status card. */
function serverLine(detect: DetectResponse, saved: Record<string, unknown>): string {
  const t = detect.topology;
  const redis = detect.backend === 'redis';
  const parts = [redis ? 'Redis' : detect.backend === 'memcached' ? 'Memcached' : detect.backend];
  if (t && t.mode !== 'standalone' && TOPOLOGY_LABEL[t.mode]) {
    parts.push(`${TOPOLOGY_LABEL[t.mode]}${t.node ? `, writes to ${t.node}` : ''}${t.replica ? `, reads from ${t.replica}` : ''}`);
  } else if (t && t.node) {
    parts.push(t.node);
  } else if (redis) {
    const host = String(saved.redis_host ?? '');
    parts.push(/^(\/|unix:)/i.test(host) ? host : `${host}:${saved.redis_port ?? 6379}`);
  } else {
    parts.push(`${saved.memcached_host ?? ''}:${saved.memcached_port ?? 11211}`);
  }
  if (redis && String(saved.redis_topology ?? 'standalone') !== 'cluster') parts.push(`database ${saved.redis_database ?? 0}`);
  if (t?.tls) parts.push('TLS');
  return parts.join(' · ');
}

export function ObjectCachePanel({ module, onSaved }: PanelProps) {
  const [settings, setSettings] = useState<Record<string, unknown>>(module.settings);
  // Provenance moves when a field is overridden, so it lives in state rather
  // than being read straight off the descriptor. (#398)
  const [origins, setOrigins] = useState<Record<string, SettingOrigin>>(
    module.setting_origins ?? {}
  );
  const descriptorOrigins = useRef(module.setting_origins);
  descriptorOrigins.current = module.setting_origins;
  useEffect(() => {
    setOrigins(module.setting_origins ?? {});
  }, [module.setting_origins]);
  const [overrideBusy, setOverrideBusy] = useState<string | null>(null);
  const [detect, setDetect] = useState<DetectResponse | null>(null);
  const [snippet, setSnippet] = useState<string>('');
  const [busy, setBusy] = useState<null | 'detect' | 'flush' | 'snippet' | 'test' | 'enable' | 'disable' | 'save' | 'retry-sync' | 'cleanup'>(null);
  const [error, setError] = useState<string | null>(null);
  // The Test and save result, shown beside its own button rather than at the
  // top of the page, where the status card's actions report.
  const [saveError, setSaveError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [test, setTest] = useState<TestResponse | null>(null);
  const [manualNeeded, setManualNeeded] = useState(false);
  // Which consequential action is waiting on an inline confirmation. (#686)
  const [confirming, setConfirming] = useState<null | 'takeover' | 'disable' | 'cleanup'>(null);
  const [copied, setCopied] = useState(false);
  const [drawerOpen, setDrawerOpen] = useState(false);
  // Where focus goes after Disable: the button that turns it back on.
  const enableButton = useRef<HTMLButtonElement>(null);
  const [confirmDiscard, setConfirmDiscard] = useState(false);
  // The question's safe answer, focused when it appears (#1130).
  const keepEditingButton = useRef<HTMLButtonElement>(null);
  // Where focus was when the question came up, given back on Keep editing.
  const focusBeforeDiscard = useRef<HTMLElement | null>(null);
  const [showUser, setShowUser] = useState(false);
  const [moreOpen, setMoreOpen] = useState(false);
  const [flushesOpen, setFlushesOpen] = useState(false);
  const autoOpened = useRef(false);

  // The saved values, as JSON: the baseline the draft is compared with.
  const lastApplied = useRef<string>(JSON.stringify(module.settings));
  useResolvedSettings(module, setSettings, lastApplied);
  // Live mirror so the save response reconciles against current edits, not
  // the snapshot it was sent with (prevents mid-flight keystroke loss).
  const settingsRef = useRef(settings);
  useEffect(() => { settingsRef.current = settings; }, [settings]);

  // Guards the post-revert detect refresh: an admin who reverts and navigates
  // straight away must not have a late response set state on a dead instance.
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);

  const refresh = async () => {
    const originsAtRequest = descriptorOrigins.current;
    setBusy('detect');
    setError(null);
    try {
      // Provenance is re-read here, not just detect + snippet. Enabling writes
      // XSPEED_OC_* constants into wp-config.php, which PINS fields that were
      // editable a moment ago — without this the panel keeps offering them,
      // and the next save gets a 409 on a field it presented as free. (#398)
      const [d, s, o] = await Promise.all([
        api.request<DetectResponse>('/object-cache/detect'),
        api.request<{ snippet: string }>('/object-cache/snippet'),
        api
          .request<Record<string, SettingOrigin>>('/object-cache/origins')
          .catch(() => null),
      ]);
      setDetect(d);
      setSnippet(s?.snippet ?? '');
      if (o && descriptorOrigins.current === originsAtRequest) setOrigins(o);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Detection failed');
    } finally {
      setBusy(null);
    }
  };

  useEffect(() => {
    refresh();
  }, []);

  const set = (key: string, value: unknown) => {
    // The message was about the values that were refused; an edit starts
    // over. (#1071)
    setSaveError(null);
    setSettings((s) => ({ ...s, [key]: value }));
  };

  const saved = parseSaved(lastApplied.current, module.settings);
  const changes = draftChanges(module.schema, saved, settings);

  const setOverride = async (key: string, on: boolean) => {
    setOverrideBusy(key);
    setError(null);
    try {
      const res = await api.request<{
        settings: Record<string, unknown>;
        origins: Record<string, SettingOrigin>;
      }>('/object-cache/override', {
        method: 'POST',
        body: JSON.stringify({ field: key, override: on }),
      });
      setOrigins(res.origins ?? {});
      // Reverting restores the constant's value. It is the stored one now,
      // so it moves into the baseline as well as the field, or the draft bar
      // would offer to "save" a value the server has just set. Only the
      // field that moved: other fields may hold an unsaved edit. (#398)
      const moved = res.settings?.[key];
      if (moved !== undefined) {
        lastApplied.current = JSON.stringify({ ...parseSaved(lastApplied.current, module.settings), [key]: moved });
        setSettings((s) => (Object.is(moved, s[key]) ? { ...s } : { ...s, [key]: moved }));
      }
      setNotice(
        on
          ? 'This setting is now managed here.'
          : 'Reverted to the value in wp-config.php.'
      );
      // A revert removes our define and hands the field back, which can revive
      // a cache that was refusing writes — so the status card and its write
      // probe have to be re-read, or the panel keeps showing the failure that
      // this click just fixed. `mounted` guards navigating away mid-flight. (#398)
      if (!on) {
        try {
          const d = await api.request<DetectResponse>('/object-cache/detect');
          if (mounted.current) setDetect(d);
        } catch {
          /* The revert itself succeeded; a stale card is not worth an error. */
        }
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    } finally {
      setOverrideBusy(null);
    }
  };

  const handleFlush = async () => {
    setBusy('flush');
    setError(null);
    setNotice(null);
    try {
      const res = await api.request<FlushResponse>('/object-cache/flush', { method: 'POST' });
      // The flush (or its veto) is already in the log; redraw the card from it.
      const fresh = res.insights;
      if (fresh && mounted.current) setDetect((d) => (d ? { ...d, insights: fresh } : d));
      if (res.ok) setNotice(res.scope === 'site' ? "This site's object cache was flushed. Other sites keep theirs." : 'Object cache flushed.');
      else setError(res.reason === 'permission_denied'
        ? 'Permission was refused for this key prefix. The object cache could not be cleared.'
        : 'The object cache could not be cleared.');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Flush failed');
    } finally {
      setBusy(null);
    }
  };

  const testConnection = (draft: Record<string, unknown>) =>
    api.request<TestResponse>('/object-cache/test-connection', {
      method: 'POST',
      body: JSON.stringify(draft),
    });

  const handleTest = async () => {
    setBusy('test');
    setError(null);
    setNotice(null);
    setTest(null);
    try {
      const res = await testConnection(settings);
      setTest(res);
      if (!res.ok) setError(res.message);
      // A passing test on the configured server deletes the refused-write
      // record, so re-read detect: the note under the result reads it and
      // otherwise stays until a reload. The server decides whether this test
      // counted; detect only reports it.
      if (res.ok) {
        const d = await api.request<DetectResponse>('/object-cache/detect').catch(() => null);
        if (d && mounted.current) setDetect(d);
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Connection test failed');
    } finally {
      setBusy(null);
    }
  };

  /*
   * Test first, then save, and refuse a draft the test fails. The server
   * also refuses a username or password Redis rejects, with a 422 naming the
   * reason (#700); that arrives here as a thrown error.
   */
  const handleTestAndSave = async () => {
    setBusy('save');
    setSaveError(null);
    setError(null);
    setNotice(null);
    try {
      const outcome = await testThenSave(
        settingsRef.current,
        testConnection,
        async (draft) => ({ sent: draft, saved: await api.updateModuleSettings<Record<string, unknown>>(module.slug, draft) })
      );
      setTest(outcome.test as TestResponse | null);
      if (!outcome.saved) {
        setSaveError(outcome.reason);
        return;
      }
      const { sent, saved: stored } = outcome.result;
      const { next } = reconcileSaved(sent, stored, settingsRef.current);
      const editedInFlight = JSON.stringify(settingsRef.current) !== JSON.stringify(sent);
      lastApplied.current = JSON.stringify(editedInFlight ? { ...next, ...stored } : next);
      setSettings(next);
      // Keep the shared module snapshot current so navigating away and back
      // re-seeds from the saved values, not stale bootstrap data.
      onSaved?.(next);
      setDrawerOpen(false);
      setShowUser(false);
      setNotice(`The connection test passed${outcome.test.latency_ms != null ? ` (${outcome.test.latency_ms} ms)` : ''} and your changes are saved.`);
      await refresh();
      // "Fix connection" is gone once the cache answers, so the dialog has no
      // trigger to hand focus back to; Settings takes its place.
      window.setTimeout(() => {
        if (document.activeElement === document.body || !document.activeElement) {
          document.querySelector<HTMLElement>('[data-testid="object-cache-status"] button[aria-haspopup="dialog"]')?.focus();
        }
      }, 0);
    } catch (e) {
      setSaveError(e instanceof Error ? e.message : 'Save failed');
    } finally {
      setBusy(null);
    }
  };

  const discardDraft = () => {
    setSettings(parseSaved(lastApplied.current, module.settings));
    setSaveError(null);
    setConfirmDiscard(false);
    setDrawerOpen(false);
    setShowUser(false);
  };

  const handleEnable = async (takeover = false) => {
    let failedEnable = '';
    setBusy('enable');
    setError(null);
    setNotice(null);
    setSaveError(null);
    setManualNeeded(false);
    setConfirming(null);
    try {
      // `takeover` is an action, not a setting; the server takes it out of
      // the body before saving the rest as the settings row.
      const res = await api.request<EnableResponse>('/object-cache/enable', {
        method: 'POST',
        body: JSON.stringify(takeover ? { ...settings, takeover: true } : settings),
      });
      setTest(res.test ?? null);
      if (res.ok) {
        setNotice(res.message);
        setDetect(res.detect);
      } else if (!takeover && !res.steps?.drop_in) {
        // The connection test failed before anything was written: what to
        // fix is in Connection settings, so open them with the reason.
        failedEnable = res.message;
      } else {
        setError(res.message);
        // Drop-in installed but wp-config not writable → surface manual snippet.
        if (res.steps.drop_in && !res.steps.wp_config) setManualNeeded(true);
      }
      // The enable call saved whatever the fields held, the draft included,
      // unless its connection test failed first: then nothing was stored,
      // and the footer keeps listing the changes. (#1071)
      if (!failedEnable) lastApplied.current = JSON.stringify(settingsRef.current);
      if (!failedEnable) setDrawerOpen(false);
      await refresh();
      if (failedEnable) {
        setConfirmDiscard(false);
        setDrawerOpen(true);
        // The server's message already starts "Could not enable:". (#1071)
        setSaveError(refusedEnableMessage(failedEnable));
      }
      // The header's On/Off pill reads the module list, which only a save
      // re-reads; enabling or switching changes it without a save. (#687)
      onSaved?.(failedEnable ? parseSaved(lastApplied.current, module.settings) : settingsRef.current);
    } catch (e) {
      // A refused switch is a 409 carrying the reason. The other plugin may
      // have changed since the panel loaded (its object cache turned back
      // on), so redraw from detect, then show why. refresh() clears the error.
      const message = e instanceof Error ? e.message : 'Enable failed';
      await refresh();
      setError(message);
    } finally {
      setBusy(null);
    }
  };

  const handleDisable = async (restore = false) => {
    setBusy('disable');
    setError(null);
    setNotice(null);
    setConfirming(null);
    try {
      const res = await api.request<EnableResponse>('/object-cache/disable', {
        method: 'POST',
        body: JSON.stringify({ restore }),
      });
      setTest(null);
      setManualNeeded(false);
      // After the refresh, which clears the error: the reason a restore did
      // not complete was never shown. It leaves xSpeed running. (#936)
      await refresh();
      // A 1.4.x switch comes back restored false and pending: xSpeed is off
      // as asked, and the message says where to turn the other one back on.
      if (res.restored === false && !res.pending) setError(res.message);
      else setNotice(res.message);
      onSaved?.(parseSaved(lastApplied.current, module.settings));
      // The card switched to Off in place; the next thing to reach for is
      // Enable, and the Disable button that had focus is gone.
      window.setTimeout(() => enableButton.current?.focus(), 0);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Disable failed');
    } finally {
      setBusy(null);
    }
  };

  const handleCleanup = async (confirmUnshared = false) => {
    setBusy('cleanup');
    setError(null);
    setNotice(null);
    setConfirming(null);
    try {
      const res = await api.request<CleanupResponse>('/object-cache/cleanup-previous', {
        method: 'POST',
        body: JSON.stringify({ confirm_unshared: confirmUnshared }),
      });
      if (res.ok) setNotice(res.message);
      else setError(res.message);
      if (detect) setDetect({ ...detect, switch_summary: res.switch_summary ?? null });
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Clean-up failed');
    } finally {
      setBusy(null);
    }
  };

  const handleRetrySync = async () => {
    setBusy('retry-sync');
    setError(null);
    setNotice(null);
    try {
      const result = await api.request<{ ok: boolean; message: string }>('/object-cache/retry-sync', { method: 'POST' });
      if (result.ok) setNotice(result.message);
      else setError(result.message);
      setDetect(await api.request<DetectResponse>('/object-cache/detect'));
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    } finally {
      setBusy(null);
    }
  };

  const handleCopy = async () => {
    if (!canCopy(snippet)) return;
    if (await copyText(snippet)) {
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1500);
    } else {
      setError('Clipboard write blocked — select + copy the snippet manually.');
    }
  };

  const backend = String(settings.backend ?? 'redis');
  // A socket path has no port, and the server ignores redis_port for one, so
  // showing it would invite an edit that changes nothing. Same rule as
  // Redis_Client::socket_path(). (#566)
  const redisSocket = /^(\/|unix:)/i.test(String(settings.redis_host ?? '').trim());
  // Sentinel and Cluster find the server from their own list, so the single
  // host and port would be an edit that changes nothing. (#938)
  const topology = String(settings.redis_topology ?? 'standalone');
  const listedServers = topology === 'sentinel' || topology === 'cluster';
  const visible = useVisibleFields(module.schema, settings, (key, spec) => {
    if (spec.hidden) return false;
    if (backend === 'redis' && (key === 'memcached_host' || key === 'memcached_port')) return false;
    if (backend === 'redis' && redisSocket && key === 'redis_port') return false;
    if (backend === 'redis' && listedServers && (key === 'redis_host' || key === 'redis_port')) return false;
    if (backend === 'redis' && topology === 'cluster' && key === 'redis_database') return false;
    if (backend === 'memcached' && key.startsWith('redis_')) return false;
    return true;
  });

  // A drop-in owned by ANOTHER plugin (W3TC, Redis Object Cache, LiteSpeed)
  // makes wp_cache_active true while xSpeed is running nothing. Reading that
  // as "On" claimed a cache we do not own and put a Disable button on someone
  // else's file.
  const foreignDropin = !!detect?.drop_in_installed && !detect?.drop_in_is_ours;
  const ownerLabel = detect?.owner?.label || detect?.drop_in_label || 'another plugin';
  // A switch is offered unless the server said it cannot be done safely
  // (a hosting platform's drop-in, a must-use plugin, a plugin with no
  // object-cache setting we can turn off). (#686)
  const canSwitch = foreignDropin && !!detect?.owner && detect.owner.strategy !== 'refuse' && detect.owner.strategy !== '';
  const previousOwner = detect?.drop_in_is_ours ? detect?.previous_owner ?? null : null;
  const redisConfig = foreignDropin || !detect?.drop_in_installed ? detect?.redis_config ?? null : null;
  const summary = detect?.drop_in_is_ours ? detect?.switch_summary ?? null : null;
  const ours = !!detect?.drop_in_is_ours;

  const disabledBy = detect?.disabled_by || '';
  const replaced = detect?.replaced ?? null;
  const reason = ours ? detect?.reason || '' : '';
  // A backoff after a failure the user can fix (a certificate, the sentinel
  // list) keeps naming that failure, not only "Redis did not answer". (#938)
  const backoffCause = reason === 'backoff' && BACKOFF_NAMED.includes(detect?.backoff_reason ?? '') ? detect?.backoff_reason ?? '' : '';
  const writeRefused = !!detect?.write_probe && !detect.write_probe.ok;
  const ratioValue = ours ? detect?.insights?.ratio ?? null : null;

  const status = detect
    ? disabledBy && ours
      ? {
          tone: 'warn' as const,
          label: 'Off: turned off in wp-config.php',
          sub: `${disabledBy} is set, so the object cache stores nothing. Remove that line to turn it back on.`,
        }
      : foreignDropin
      ? {
          tone: 'warn' as const,
          label: `Managed by ${ownerLabel}`,
          sub:
            detect.owner?.strategy === 'refuse'
              ? detect.owner.reason
              : detect.owner?.strategy === 'replace'
                ? detect.owner?.active
                  ? `${ownerLabel} has its object cache turned off, but its object-cache.php is still in wp-content. Switching keeps a copy, removes it, and installs xSpeed's. Its other features keep running.`
                  : `${ownerLabel} is not active, but its object-cache.php is still in wp-content. Switching keeps a copy, removes it, and installs xSpeed's.`
                : `${ownerLabel} owns wp-content/object-cache.php. Switching backs up its file, turns its object cache off, then installs xSpeed's, and undoes everything if a step fails. Disable can put it back later.`,
        }
      : // A server that does not answer is named as such first: its write
      // probe fails too, and "check the key prefix" sent admins to the wrong
      // field while the port was the problem.
      reason
        ? {
            tone: 'warn' as const,
            label: 'Not reachable',
            sub: `${reasonText(backoffCause || reason, detect.backend)}${detect.reason_detail ? ` (${detect.reason_detail})` : ''}${backoffCause ? ` Pages skip ${backendName(detect.backend)} for a few seconds before trying again.` : ''}`,
          }
      : // A backend that connects but refuses writes is indistinguishable from
      // a healthy one on every other signal. Reading it as "On" is what let a
      // site pay for a cache that stored nothing, with only the CLI saying so.
      // DESIGN.md §24.37. (#398)
      writeRefused
        ? {
            tone: 'warn' as const,
            label: 'Connected, but storing nothing',
            sub: `${detect.write_probe!.message} Writes are being refused, so nothing is cached. Check the Cache key prefix in Settings, or use the host’s value.`,
          }
        : ours && detect.wp_cache_active
          ? { tone: 'ok' as const, label: 'On', sub: serverLine(detect, saved) }
          : {
              tone: 'off' as const,
              label: 'Off',
              sub: `WordPress uses its built-in cache, which empties on every page load. Enable tests the connection first, then writes the drop-in and wp-config.php for you; the server is in Connection settings.`,
            }
    : null;

  // Re-detect is for a state outside this page's control: another plugin,
  // an unreachable server, a constant in wp-config.php, or a failed read.
  const showRedetect = !detect || foreignDropin || !!reason || writeRefused || !!disabledBy;

  // One layout for every state (DESIGN.md §24.64): the page shows state,
  // actions and activity, and the settings always live in the drawer. An
  // inline form for the Off state made Disable look like it broke the page:
  // the compact card turned into a long form with Enable below the fold.
  const off = !!detect && !detect.drop_in_installed;
  // Only a network administrator may change what every site shares. (#1081)
  const locked = !!detect?.network_locked;
  const advanced = visible.filter(([key]) => groupOf(key) === 'advanced');
  const more = visible.filter(([key]) => groupOf(key) === 'more');
  const others = visible.filter(([key]) => groupOf(key) === 'other');
  const changedMore = advancedChanges(visible, settings, () => false, 'more');
  const userKnown = String(settings.redis_user ?? '') !== '' || String(saved.redis_user ?? '') !== '' || origins.redis_user?.source === 'constant' || !!origins.redis_user?.overriding;
  const connection = visible.filter(([key]) => groupOf(key) === 'connection' && (key !== 'redis_user' || userKnown || showUser));
  // More options opens by itself once, naming the field, when a value in it
  // is not the default. After that the admin's own open or close stands.
  useEffect(() => {
    if (autoOpened.current) return;
    if (changedMore.length > 0) {
      autoOpened.current = true;
      setMoreOpen(true);
    }
  }, [changedMore.length]);

  const openDrawer = () => {
    setSaveError(null);
    setConfirmDiscard(false);
    setDrawerOpen(true);
  };

  // A recommendation, a search result or `?focus=object-cache:settings` can
  // point at a field this page keeps in the drawer or folded away. The
  // request is held until detection says where the field lives, then the
  // drawer or fold opens, the row is scrolled to, and the cursor goes in it.
  const [wanted, setWanted] = useState<string | null>(null);
  useEffect(() => {
    const take = (anchor: string | null) => {
      if (!anchor || !anchor.startsWith(`${module.slug}:`)) return;
      const key = anchor.slice(module.slug.length + 1);
      if (key === 'connection_test' || key === 'credentials') return;
      if (key === 'settings' || key in module.schema) setWanted(key);
    };
    take(takeFieldRequest(`${module.slug}:`));
    // Handled here, so a panel mounted later must not take it again.
    const onRequest = (e: Event) => take(takeFieldRequest(`${module.slug}:`) ?? (e as CustomEvent<{ anchor: string }>).detail?.anchor ?? null);
    window.addEventListener(FIELD_SCROLL_EVENT, onRequest);
    return () => window.removeEventListener(FIELD_SCROLL_EVENT, onRequest);
  }, [module.slug, module.schema]);
  useEffect(() => {
    if (!wanted || !detect) return;
    const key = wanted;
    setWanted(null);
    // The drawer edits the shared connection, which this admin cannot. (#1081)
    if (detect.network_locked) return;
    if (key === 'redis_user') setShowUser(true);
    const group = groupOf(key);
    if (group === 'more') {
      autoOpened.current = true;
      setMoreOpen(true);
    }
    openDrawer();
    if (key === 'settings') return;
    // After the drawer has taken focus for itself (Modal focuses on the next
    // frame), scroll to the row and put the cursor in its control.
    window.setTimeout(() => {
      requestFieldScroll(module.slug, key, false);
      const row = document.querySelector<HTMLElement>(`[data-field-anchor="${module.slug}:${key}"]`);
      row?.querySelector<HTMLElement>('input, button[role="combobox"], button[aria-pressed], button[role="switch"]')?.focus();
    }, 120);
  }, [wanted, detect]);

  const credentialsChanged = changes.some((k) => (CREDENTIAL_KEYS as readonly string[]).includes(k));
  const labelOf = (key: string) => module.schema[key]?.label ?? key;

  const rowProps = (key: string, spec: SchemaField, i: number) => ({
    fieldKey: key,
    anchor: `${module.slug}:${key}`,
    spec,
    value: settings[key],
    onChange: (v: unknown) => set(key, v),
    origin: origins[key],
    overrideBusy: overrideBusy === key,
    onSetOverride: (on: boolean) => setOverride(key, on),
    first: i === 0,
  });

  // Cancel, Escape and the scrim all land here. Unsaved edits get one
  // question first; nothing is thrown away silently.
  // A second Escape or scrim click while the question is up answers it
  // with Keep editing: only the Discard button throws edits away. It used to
  // close the drawer and lose them (#1130).
  const requestClose = () => {
    if (busy === 'save') return;
    if (confirmDiscard) {
      setConfirmDiscard(false);
      return;
    }
    if (changes.length > 0) {
      focusBeforeDiscard.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
      setConfirmDiscard(true);
      return;
    }
    discardDraft();
  };

  useEffect(() => {
    if (confirmDiscard) {
      keepEditingButton.current?.focus();
      return;
    }
    const back = focusBeforeDiscard.current;
    focusBeforeDiscard.current = null;
    if (back && back.isConnected) back.focus();
  }, [confirmDiscard]);

  // Leaving the page (Back, Refresh, a link) with unsaved connection edits
  // asks first, as closing the drawer does.
  const unsaved = drawerOpen && changes.length > 0;
  useEffect(() => {
    if (!unsaved) return undefined;
    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [unsaved]);

  const clientLine = detect
    ? backend === 'redis'
      ? detect.class_available?.Redis
        ? 'phpredis extension'
        : 'xSpeed built-in client, no extension needed'
      : detect.class_available?.Memcached || detect.class_available?.Memcache
        ? 'memcached extension'
        : 'xSpeed built-in client'
    : '';

  const moreFold = (rows: Array<[string, SchemaField]>, changed: Array<{ label: string }>, idle: string) => (
    <div className="border-t border-line">
      <button
        type="button"
        onClick={() => setMoreOpen((o) => !o)}
        aria-expanded={moreOpen}
        aria-controls="xspeed-oc-more"
        className="w-full flex items-start gap-2 px-4 sm:px-5 py-3 text-left hover:bg-panel transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
      >
        <ChevronDown size={14} className={`mt-0.5 shrink-0 text-muted transition-transform duration-150 ${moreOpen ? '' : '-rotate-90'}`} />
        <span className="min-w-0 flex-1">
          <span className="block text-[13px] font-medium text-ink">More options</span>
          <span className="block text-[12px] text-muted mt-0.5">
            {changed.length > 0 ? `Changed from the default: ${changed.map((c) => c.label).join(', ')}.` : idle}
          </span>
        </span>
      </button>
      <div id="xspeed-oc-more" className={moreOpen ? 'border-t border-line' : 'hidden'}>
        {rows.map(([key, spec], i) => <SettingRow key={key} {...rowProps(key, spec, i)} />)}
      </div>
    </div>
  );

  const usernameReveal = backend === 'redis' && !userKnown && !showUser && (
    <div className="px-4 sm:px-5 pb-4 border-t border-line pt-3">
      <button type="button" onClick={() => setShowUser(true)} className="text-[12px] text-on-tint hover:underline">
        My host gave me a username
      </button>
    </div>
  );

  return (
    <div className="space-y-4">
      {replaced && (
        <Callout
          tone="warn"
          title={
            replaced.state === 'replaced'
              ? `Your object cache was replaced by ${replaced.label || 'another plugin'}`
              : "xSpeed's object-cache.php was removed"
          }
          body={
            <span className="block space-y-2">
              <span className="block">
                {replaced.state === 'replaced'
                  ? `xSpeed's object cache was on, and then ${replaced.label || 'another plugin'} put its own object-cache.php in wp-content. xSpeed's settings are unchanged.`
                  : 'xSpeed\'s object cache was on, and then its object-cache.php was deleted. The site is on WordPress\'s built-in cache.'}
              </span>
              {!locked && <button
                type="button"
                onClick={() => handleEnable(replaced.state === 'replaced')}
                disabled={busy !== null}
                className={`inline-flex ${BUTTON_PRIMARY}`}
              >
                {busy === 'enable' ? <RefreshCw size={13} className="animate-spin" /> : <Power size={13} />}
                Put xSpeed&rsquo;s object cache back
              </button>}
            </span>
          }
        />
      )}
      {detect?.write_refused && (
        <Callout
          tone="warn"
          title="Redis refused a write earlier"
          body={`Last refused ${new Date(detect.write_refused.at * 1000).toLocaleString()}${detect.write_refused.server ? ` by ${detect.write_refused.server}` : ''}. ${REFUSAL_TEXT[detect.write_refused.reason] ?? detect.write_refused.reason} This note clears once a connection test on this server stores its probe (Test connection, a save or Enable).`}
        />
      )}
      {detect?.dropin_sync && (
        <Callout
          tone="warn"
          title="Object cache update failed"
          body={
            <span className="block space-y-2">
              {detect.dropin_sync.last_error && <span className="block">{detect.dropin_sync.last_error}</span>}
              <span className="block">{detect.dropin_sync.next_retry === 0
                ? 'Next automatic retry: on the next admin or cron request.'
                : `Next automatic retry: ${new Date(detect.dropin_sync.next_retry * 1000).toLocaleString()}. It runs on an admin or cron request.`}</span>
              {!locked && <button
                type="button"
                onClick={handleRetrySync}
                disabled={busy !== null}
                className={`inline-flex ${BUTTON}`}
              >
                {busy === 'retry-sync' && <RefreshCw size={13} className="animate-spin" />}
                Retry drop-in update
              </button>}
            </span>
          }
        />
      )}

      {locked && (
        <Callout
          tone="info"
          title="Managed by the network administrator"
          body="Every site of this network shares the object cache, so only a network administrator can turn it on or off or change its connection. Flush clears this site's cache only."
        />
      )}

      {/* The one place for state and actions. DESIGN.md §24.64. */}
      <div className={`${CARD} p-4 sm:p-5`} data-testid="object-cache-status">
        <div className="flex items-start gap-3 min-w-0">
          {status?.tone === 'ok' ? (
            <CheckCircle2 size={18} className="text-emerald-500 shrink-0 mt-0.5" />
          ) : status?.tone === 'warn' ? (
            <AlertCircle size={18} className="text-amber-500 shrink-0 mt-0.5" />
          ) : (
            <Server size={18} className="text-muted shrink-0 mt-0.5" />
          )}
          <div className="min-w-0 flex-1">
            <div className="font-medium text-ink">{status ? status.label : 'Detecting…'}</div>
            {status?.sub && <div className="text-[12px] text-muted mt-0.5 break-words">{status.sub}</div>}
            {detect && (
              <div className="text-[12px] text-muted mt-1 flex flex-wrap gap-x-3 gap-y-0.5">
                {ratioValue != null && (
                  <span className="text-ink-soft">
                    <span className="font-medium text-ink">{ratioValue}%</span> of lookups found in the cache
                  </span>
                )}
                {clientLine && <span>Client: {clientLine}</span>}
              </div>
            )}
            {/* Always mounted, so a screen reader announces each result. */}
            <div role="status" aria-live="polite">
            {test && !drawerOpen && (
              <div
                className={`mt-2 inline-flex items-center gap-1.5 text-[12px] px-2 py-1 rounded ${
                  test.ok
                    ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'
                    : 'bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                }`}
              >
                {test.ok ? <CheckCircle2 size={13} /> : <AlertCircle size={13} />}
                {test.message}
                {test.latency_ms != null && test.ok ? ` (${test.latency_ms} ms)` : ''}
              </div>
            )}
            </div>
          </div>
        </div>
        {detect && (
          <div className="mt-3 flex flex-wrap items-center gap-2">
            {off && !locked && (
              <button
                type="button"
                ref={enableButton}
                onClick={() => handleEnable(false)}
                disabled={busy !== null}
                className={BUTTON_PRIMARY}
              >
                {busy === 'enable' ? <RefreshCw size={13} className="animate-spin" /> : <Power size={13} />}
                Enable object cache
              </button>
            )}
            {foreignDropin && canSwitch && !locked && confirming !== 'takeover' && (
              // Hidden while the confirmation is open, which carries its own
              // "Switch to xSpeed" button.
              <button
                type="button"
                onClick={() => setConfirming('takeover')}
                disabled={busy !== null || confirming !== null}
                className={BUTTON_PRIMARY}
              >
                {busy === 'enable' ? <RefreshCw size={13} className="animate-spin" /> : <Power size={13} />}
                Switch to xSpeed
              </button>
            )}
            {ours && reason && !locked && (
              <button type="button" onClick={openDrawer} disabled={busy !== null} aria-haspopup="dialog" className={BUTTON_PRIMARY}>
                <Settings size={13} />
                Fix connection
              </button>
            )}
            {ours && (
              // aria-disabled, not disabled: a disabled button drops keyboard
              // focus to <body> while it runs (#1130).
              <button type="button" onClick={() => { if (busy === null) handleFlush(); }} aria-disabled={busy !== null} className={`${BUTTON} aria-disabled:opacity-50 aria-disabled:cursor-not-allowed`}>
                {busy === 'flush' ? <RefreshCw size={13} className="animate-spin" /> : <Trash2 size={13} />}
                {locked ? 'Flush this site' : 'Flush'}
              </button>
            )}
            {!locked && <button
              type="button"
              onClick={() => { if (busy === null) handleTest(); }}
              // Focus target for the "Object cache is configured but not
              // persisting" recommendation (issue #49).
              data-field-anchor="object-cache:connection_test"
              aria-disabled={busy !== null}
              className={`${BUTTON} aria-disabled:opacity-50 aria-disabled:cursor-not-allowed`}
            >
              {busy === 'test' ? <RefreshCw size={13} className="animate-spin" /> : <Plug size={13} />}
              Test connection
            </button>}
            {!(ours && reason) && !locked && (
              <button
                type="button"
               
                onClick={openDrawer}
                disabled={busy !== null}
                aria-haspopup="dialog"
                // The add-on cards below carry their own links to their own
                // pages; this one opens the connection drawer, and says so.
                aria-label="Connection settings"
                className={BUTTON}
              >
                <Settings size={13} />
                <span className="sm:hidden">Connection</span>
                <span className="hidden sm:inline">Connection settings</span>
              </button>
            )}
            {showRedetect && (
              <button type="button" onClick={refresh} disabled={busy !== null} className={BUTTON}>
                <RefreshCw size={13} className={busy === 'detect' ? 'animate-spin' : ''} />
                Re-detect
              </button>
            )}
            {ours && !locked && (
              <button
                type="button"
                onClick={() => (previousOwner ? setConfirming('disable') : handleDisable(false))}
                disabled={busy !== null}
                className={`${BUTTON_DANGER} sm:ml-auto`}
              >
                {busy === 'disable' ? <RefreshCw size={13} className="animate-spin" /> : <Power size={13} />}
                Disable
              </button>
            )}
          </div>
        )}
        {confirming === 'takeover' && detect?.owner ? (
          <div className="mt-3">
            <InlineConfirm
              tone="warn"
              title={
                detect.owner.strategy === 'replace'
                  ? `Replace the object-cache.php left by ${ownerLabel}?`
                  : `Switch object caching from ${ownerLabel} to xSpeed?`
              }
              body={
                <ol className="list-decimal pl-4 space-y-0.5">
                  {detect.owner.plan.map((step) => (
                    <li key={step}>{step}</li>
                  ))}
                </ol>
              }
              confirmLabel="Switch to xSpeed"
              busy={busy === 'enable'}
              onConfirm={() => handleEnable(true)}
              onCancel={() => setConfirming(null)}
            />
          </div>
        ) : null}
        {confirming === 'disable' && previousOwner ? (
          <div className="mt-3">
            <InlineConfirm
              tone="warn"
              title="Disable xSpeed's object cache?"
              body={
                previousOwner.turn_on_at
                  ? `An earlier xSpeed version turned off ${previousOwner.label}'s object cache when it took over. xSpeed does not change another plugin's settings, so after Disable, turn it back on in ${previousOwner.label} (${previousOwner.turn_on_at}).`
                  : `xSpeed took over from ${previousOwner.label}. Restore puts its object-cache.php back and turns it on again; Disable only leaves the site on WordPress's built-in cache. Restore checks first that ${previousOwner.label}'s metadata key is still in Redis and still matches its config and the WordPress version, since otherwise ${previousOwner.label} empties the whole Redis database on its first load.`
              }
              confirmLabel={
                previousOwner.turn_on_at ? 'Disable xSpeed\'s object cache' : `Disable and restore ${previousOwner.label}`
              }
              // With nothing to hand back, "Disable only" would do the same.
              altLabel={previousOwner.turn_on_at ? undefined : 'Disable only'}
              onAlt={previousOwner.turn_on_at ? undefined : () => handleDisable(false)}
              busy={busy === 'disable'}
              onConfirm={() => handleDisable(true)}
              onCancel={() => setConfirming(null)}
            />
          </div>
        ) : null}
      </div>

      {error && <Callout tone="danger" title="Error" body={error} />}
      {notice && !error && <Callout tone="success" title="Done" body={notice} />}

      {redisConfig && <RedisConfigCard config={redisConfig} />}

      {summary && !locked && (
        <SwitchSummaryCard
          summary={summary}
          busy={busy === 'cleanup'}
          disabled={busy !== null}
          confirming={confirming === 'cleanup'}
          onAsk={() => setConfirming('cleanup')}
          onCancel={() => setConfirming(null)}
          onConfirm={handleCleanup}
        />
      )}

      {manualNeeded && (
      <div className="border border-amber-200 dark:border-amber-800 bg-amber-50/40 dark:bg-amber-900/10 rounded-lg p-4 sm:p-5">
        <div className="flex items-center justify-between gap-3 mb-3">
          <div>
            <div className="font-medium text-ink">Manual step needed — wp-config.php isn’t writable</div>
            <div className="text-[12px] text-muted mt-0.5">
              The drop-in was installed, but xSpeed couldn’t edit wp-config.php automatically. Paste this above the “That’s all, stop editing!” comment to finish.
            </div>
          </div>
          <button
            type="button"
            onClick={handleCopy}
            disabled={!canCopy(snippet)}
            className={BUTTON}
          >
            {copied ? <CheckCircle2 size={13} className="text-emerald-500" /> : <Copy size={13} />}
            {copied ? 'Copied' : 'Copy'}
          </button>
        </div>
        <pre className="text-[11px] leading-relaxed font-mono whitespace-pre-wrap break-all bg-panel text-ink-soft border border-line rounded p-3 max-h-72 overflow-auto">
{snippet || '// Adjust the settings above to generate a snippet.'}
        </pre>
      </div>
      )}

      {ours && detect?.insights && (
        <ActivityCard insights={detect.insights} open={flushesOpen} onToggle={() => setFlushesOpen((o) => !o)} />
      )}

      {/* Add-on cards learn whether the object cache is running, so they
          can say so in one line instead of a sentence per feature (§24.60). */}
      {/* A cache that is on but cannot reach its server is still on: the
          add-on cards then say themselves that it is not connected, instead
          of "Needs the object cache on". (#1071) */}
      <PanelCards host="object-cache" state={ours && !disabledBy ? 'on' : 'off'} />

      <Modal
        open={drawerOpen}
        onClose={requestClose}
        title="Connection settings"
        variant="drawer"
        size="sheet"
        footer={
          <div className="space-y-2">
            {confirmDiscard ? (
              <div className="flex flex-wrap items-center justify-between gap-2" role="alert">
                <span className="text-[13px] text-ink">Discard your changes to {changes.map(labelOf).join(', ')}?</span>
                <span className="flex gap-2">
                  <button type="button" ref={keepEditingButton} onClick={() => setConfirmDiscard(false)} className={BUTTON}>Keep editing</button>
                  <button type="button" onClick={discardDraft} className={BUTTON_DANGER}>Discard</button>
                </span>
              </div>
            ) : (
              <div className="flex flex-wrap items-center justify-end gap-2">
                <span className="mr-auto text-[12px] text-muted min-w-0">
                  {changes.length > 0 ? `Changed: ${changes.map(labelOf).join(', ')}` : 'No changes yet.'}
                </span>
                <button type="button" onClick={requestClose} disabled={busy === 'save'} className={BUTTON}>Cancel</button>
                {off ? (
                  // While the cache is off, the drawer finishes the job: enable
                  // tests the connection with these values, saves them and turns
                  // the cache on, or keeps the drawer open with the reason.
                  <button
                    type="button"
                    onClick={() => handleEnable(false)}
                    disabled={busy !== null}
                    className={BUTTON_PRIMARY}
                  >
                    {busy === 'enable' ? <RefreshCw size={13} className="animate-spin" /> : <Power size={13} />}
                    Save and enable
                  </button>
                ) : (
                  <button
                    type="button"
                    onClick={handleTestAndSave}
                    disabled={busy !== null || changes.length === 0}
                    className={BUTTON_PRIMARY}
                  >
                    {busy === 'save' ? <RefreshCw size={13} className="animate-spin" /> : <Plug size={13} />}
                    Test and save
                  </button>
                )}
              </div>
            )}
          </div>
        }
      >
        <RowFill.Provider value={true}>
        <div data-field-anchor={`${module.slug}:settings`} className="-mx-5 -mt-5">
          {saveError && (
            <div className="px-5 pt-5">
              <Callout tone="danger" title="Not saved" body={saveError.replace(/^Not saved: (\w)/, (_m, c: string) => c.toUpperCase())} />
            </div>
          )}
          {credentialsChanged && (
            <div className="px-5 pt-4 text-[12px] text-muted" data-field-anchor="object-cache:credentials">
              If you did not type the Redis username or password, your browser filled them in: Cancel and discard them.
            </div>
          )}
          <SectionHeading>Connection</SectionHeading>
          {connection.map(([key, spec], i) => <SettingRow key={key} {...rowProps(key, spec, i)} />)}
          {usernameReveal}
          {advanced.length > 0 && <SectionHeading>Encryption, setup and key prefix</SectionHeading>}
          {advanced.map(([key, spec], i) => <SettingRow key={key} {...rowProps(key, spec, i)} />)}
          {others.map(([key, spec]) => <SettingRow key={key} {...rowProps(key, spec, 1)} />)}
          {more.length > 0 && moreFold(more, changedMore, 'Redis client, timeouts and persistent connections. All at their defaults.')}
        </div>
        </RowFill.Provider>
      </Modal>

    </div>
  );
}

/** A small heading between groups of rows in the settings drawer. */
function SectionHeading({ children }: { children: React.ReactNode }) {
  return (
    <div className="px-4 sm:px-5 pt-5 pb-1 text-[11px] uppercase tracking-wider font-medium text-muted border-t border-line first:border-t-0">
      {children}
    </div>
  );
}


/** Hit ratio and time in Redis, with the flush log folded away. DESIGN.md §24.62. */
function ActivityCard({ insights, open, onToggle }: { insights: Insights; open: boolean; onToggle: () => void }) {
  const { ratio, samples, flushes } = insights;
  const evicted = insights.evicted_per_hour;
  return (
    <div className={`${CARD} p-4 sm:p-5`}>
      <div className="font-medium text-ink">Cache activity</div>
      {ratio === null ? (
        <div className="mt-1 text-[12px] text-muted">Numbers appear once about 1 page load in 50 has been sampled.</div>
      ) : (
        <>
          <dl className="m-0 mt-3 grid grid-cols-2 gap-3">
            <div className="rounded-md border border-line px-3 py-2">
              <dt className="text-[11px] uppercase tracking-wider text-muted">Hit ratio</dt>
              <dd className="m-0 mt-0.5 text-[15px] font-semibold text-ink">{ratio}%</dd>
              <dd className="m-0 text-[12px] text-muted">of lookups found in the cache</dd>
            </div>
            <div className="rounded-md border border-line px-3 py-2">
              <dt className="text-[11px] uppercase tracking-wider text-muted">Time in Redis</dt>
              <dd className="m-0 mt-0.5 text-[15px] font-semibold text-ink">{insights.ms_per_request ?? '–'} ms</dd>
              <dd className="m-0 text-[12px] text-muted">per page load</dd>
            </div>
          </dl>
          <div className="mt-2 text-[12px] text-muted">
            From {samples} sampled page {samples === 1 ? 'load' : 'loads'} in the last 6 hours
            {insights.commands_per_request != null ? `, about ${insights.commands_per_request} Redis commands each` : ''}.
          </div>
        </>
      )}
      {evicted != null && (
        <div className={`mt-1 text-[12px] ${evicted > 0 ? 'text-amber-800 dark:text-amber-200' : 'text-muted'}`}>
          {evicted > 0
            ? `Redis evicted ${evicted} keys in the last hour. It is full and drops values the site still uses.`
            : 'No keys evicted in the last hour.'}
        </div>
      )}
      <button
        type="button"
        onClick={onToggle}
        aria-expanded={open}
        aria-controls="xspeed-oc-flushes"
        className="mt-3 inline-flex items-center gap-1 text-[12px] text-on-tint hover:underline"
      >
        <ChevronDown size={14} className={`transition-transform duration-150 ${open ? '' : '-rotate-90'}`} />
        {open ? 'Hide recent flushes' : `Show recent flushes${flushes.length ? ` (${flushes.length})` : ''}`}
      </button>
      <div id="xspeed-oc-flushes" className={open ? '' : 'hidden'}>
        {flushes.length === 0 ? (
          <div className="mt-1 text-[12px] text-muted">No flushes recorded yet.</div>
        ) : (
          <ul className="mt-1 divide-y divide-line">
            {flushes.map((f, i) => {
              const why = flushWhy(f.cause);
              return (
                <li key={i} className="py-2 text-[12px]">
                  <div className="flex flex-wrap items-baseline gap-x-2">
                    <span className="font-medium text-ink">{f.scope === 'group' ? `Group “${f.group}” flushed` : 'Whole cache flushed'}</span>
                    {(f.vetoed || !f.ok) && (
                      <span className="text-amber-800 dark:text-amber-200">{f.vetoed ? 'vetoed' : 'failed'}</span>
                    )}
                    <span className="text-muted tabular-nums">{new Date(f.t * 1000).toLocaleString()}</span>
                  </div>
                  <div className="text-ink-soft min-w-0 break-words">
                    By {flushWho(f.caller)}{why ? `, ${why}` : ''}
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </div>
    </div>
  );
}

/**
 * How wide a row's control may grow: the full width of the drawer body. Kept
 * as a context, false giving a 24rem column, for a surface that draws rows on
 * a wide page. One rule per surface, not per field.
 */
const RowFill = createContext(true);

function SettingRow({
  fieldKey,
  anchor,
  spec,
  value,
  onChange,
  origin,
  overrideBusy,
  onSetOverride,
  first,
}: {
  fieldKey: string;
  anchor: string;
  spec: SchemaField;
  value: unknown;
  onChange: (v: unknown) => void;
  origin?: SettingOrigin;
  overrideBusy?: boolean;
  onSetOverride?: (on: boolean) => void;
  first: boolean;
}) {
  const label = spec.label ?? fieldKey;
  // One line under the label; the schema's full explanation sits behind (i).
  const short = SHORT_HELP[fieldKey];
  const help = short ?? spec.description;
  const more = short && spec.description && spec.description !== short ? spec.description : spec.info;
  // Pinned by a wp-config.php constant: show the effective value, read-only,
  // and name the constant. DESIGN.md §24.35.
  const pinnedTo = origin?.source === 'constant' ? origin.constant : null;
  // Held by another setting (DESIGN.md §24.56): read-only like a pin.
  const heldBy = origin?.source === 'managed' ? origin.managed_by ?? null : null;
  // Taken back deliberately — editable, but still say what it shadows. §24.36.
  const overriding = origin?.overriding ?? null;
  const [confirming, setConfirming] = useState(false);
  // Under a choice, a line about the option picked now, not every option.
  const chosen = spec.type === 'enum' ? OPTION_HELP[fieldKey]?.[String(value)] ?? '' : '';
  // One layout for every row (DESIGN.md §24.64): label and its line on top,
  // the control full width under them. A switch keeps the §10 place on the
  // right, which reads the same at every width.
  const toggle = spec.type === 'bool';
  const fill = useContext(RowFill);
  return (
    <div data-field-anchor={anchor} className={`xspeed-field px-4 sm:px-5 py-4 ${first ? '' : 'border-t border-line'}`}>
      <div className={toggle ? 'flex items-start justify-between gap-3' : ''}>
        <div className="min-w-0">
          <div className="font-medium text-ink inline-flex items-center gap-1.5">
            <span>{label}</span>
            {more && <InfoPopover title={label} body={more} />}
          </div>
          {help && <div className="text-[12px] text-muted mt-0.5">{help}</div>}
          {(pinnedTo || overriding) && (
            <DefinedInConfig
              constant={(pinnedTo ?? overriding) as string}
              overridden={!pinnedTo}
              busy={overrideBusy}
              onOverride={onSetOverride ? () => setConfirming(true) : undefined}
              onRevert={onSetOverride ? () => onSetOverride(false) : undefined}
            />
          )}
          {heldBy && <HeldBySetting by={heldBy} />}
        </div>
        {/* Every box the same width, whichever renderer drew it: the shared
            number and secret inputs carry their own narrow widths. A
            segmented control keeps its natural width. */}
        <div className={toggle ? 'shrink-0' : `mt-2 ${fill ? 'w-full' : 'max-w-sm'} [&_input]:w-full [&_input]:text-left [&>div]:items-stretch`}>
          {renderControl(fieldKey, spec, value, onChange, label, !!pinnedTo || !!heldBy)}
          {chosen && <div className="mt-1 text-[12px] text-muted">{chosen}</div>}
        </div>
      </div>
      {/* Full row width, beneath the label/control pair — the label column is
          narrow and the card needs room for its copy and two buttons. */}
      {confirming && pinnedTo && (
        <div className="mt-3">
          <OverrideConfirm
            constant={pinnedTo}
            busy={overrideBusy}
            onConfirm={() => {
              setConfirming(false);
              onSetOverride?.(true);
            }}
            onCancel={() => setConfirming(false)}
          />
        </div>
      )}
    </div>
  );
}


function renderControl(
  fieldKey: string,
  spec: SchemaField,
  value: unknown,
  onChange: (v: unknown) => void,
  label: string,
  readOnly = false
) {
  switch (spec.type) {
    case 'bool':
      return <Toggle checked={Boolean(value)} onChange={onChange} label={label} disabled={readOnly} />;
    // No local `int` case: this panel hand-rolled its own number input, which
    // silently opted Connection Timeout out of anything the shared renderer
    // adds — the duration hint (#159) among them. Falling through to
    // renderField keeps one implementation of the int control. (QA F2)
    case 'enum': {
      const options = spec.options ?? [];
      const labelOf = (opt: string) => OPTION_LABELS[fieldKey]?.[opt] ?? spec.option_labels?.[opt] ?? opt;
      // One rule for every choice on the page: two options are a segmented
      // control, more are a dropdown as wide as a text input. Four pills sat
      // beside the label on one row and wrapped under it on the next.
      if (options.length > SEGMENTED_MAX) {
        return (
          <div className="w-full">
            <Select
              value={String(value ?? '')}
              options={options.map((opt) => ({ value: opt, label: labelOf(opt) }))}
              onChange={(v) => onChange(v)}
              ariaLabel={label}
              disabled={readOnly}
            />
          </div>
        );
      }
      return (
        <div className="flex flex-wrap gap-1.5" role="group" aria-label={label}>
          {options.map((opt) => {
            const active = value === opt;
            return (
              <button
                key={opt}
                type="button"
                onClick={() => onChange(opt)}
                disabled={readOnly}
                aria-pressed={active}
                // The DESIGN.md §10 recipe, from the role tokens that flip
                // with the theme, as ModulePanel draws the same pills.
                className={`text-[12px] px-2.5 py-1 rounded border transition-colors ${
                  active
                    ? 'bg-primary border-primary text-on-primary'
                    : 'border-line text-ink-soft hover:bg-panel'
                } ${readOnly ? 'opacity-60 cursor-not-allowed' : ''}`}
              >
                {labelOf(opt)}
              </button>
            );
          })}
        </div>
      );
    }
    case 'string':
      return (
        <input
          type="text"
          value={value === undefined || value === null ? '' : String(value)}
          onChange={(e) => onChange(e.target.value)}
          disabled={readOnly}
          className={`w-full${readOnly ? ' opacity-60 cursor-not-allowed' : ''}`}
          autoComplete="off"
          // Password managers skip fields carrying these. Chrome ignores
          // autocomplete="off" on a text field above a password field. (#700)
          data-1p-ignore="true"
          data-lpignore="true"
          data-bwignore="true"
          data-form-type="other"
          aria-label={label}
        />
      );
    default:
      // Everything else — including `secret` (redis_password since #115) —
      // renders through the shared renderer. The old `return null` here is
      // how the password input vanished from this panel (QA B1 round 2).
      return renderField(spec, value, onChange, label, readOnly);
  }
}

const CONFIG_KEY_LABELS: Record<string, string> = {
  url: 'URL',
  scheme: 'scheme',
  host: 'host',
  path: 'socket path',
  socket: 'socket path',
  port: 'port',
  database: 'database',
  username: 'username',
  password: 'password',
  timeout: 'timeout',
  read_timeout: 'read timeout',
  persistent: 'persistent',
  prefix: 'key prefix',
};

/** What a switch reads from WP_REDIS_CONFIG. Key names only, never values. (#936) */
function RedisConfigCard({ config }: { config: RedisConfigSummary }) {
  const names = (keys: string[]) => keys.map((k) => CONFIG_KEY_LABELS[k] ?? k).join(', ');
  if (config.blockers.length > 0) {
    return (
      <Callout
        tone="danger"
        title={`${config.from} cannot be used yet`}
        body={
          <span className="block space-y-1">
            {config.blockers.map((b) => (
              <span key={b} className="block">{b}</span>
            ))}
            <span className="block">Nothing was changed. Keep the current object cache until xSpeed supports this setup.</span>
          </span>
        }
      />
    );
  }
  return (
    <div className="border border-neutral-200 dark:border-neutral-800 bg-white dark:bg-neutral-900 rounded-lg p-4 sm:p-5 text-[13px]">
      <div className="font-medium text-neutral-900 dark:text-neutral-50">Redis settings found in {config.from}</div>
      <div className="text-[12px] text-neutral-500 dark:text-neutral-400 mt-0.5">
        Fields you never saved start from them. Fields you saved stay as saved.
      </div>
      <dl className="mt-3 grid grid-cols-1 sm:grid-cols-[10rem_1fr] gap-x-4 gap-y-1">
        {config.server ? (
          <>
            <dt className="text-neutral-500 dark:text-neutral-400">Switch connects to</dt>
            <dd className="m-0 text-neutral-800 dark:text-neutral-200 break-words">
              {config.server}, database {config.database ?? 0}
            </dd>
          </>
        ) : null}
        {config.key_prefix ? (
          <>
            <dt className="text-neutral-500 dark:text-neutral-400">xSpeed's keys under</dt>
            <dd className="m-0 text-neutral-800 dark:text-neutral-200 break-words">
              {config.key_prefix}
              {config.prefix && config.key_prefix.startsWith(`${config.prefix}:`) ? ', apart from the old ones' : ''}
            </dd>
          </>
        ) : null}
        <dt className="text-neutral-500 dark:text-neutral-400">Carried over</dt>
        <dd className="m-0 text-neutral-800 dark:text-neutral-200 break-words">{names(config.carried) || 'nothing'}</dd>
        {config.saved_wins && config.saved_wins.length > 0 ? (
          <>
            <dt className="text-neutral-500 dark:text-neutral-400">Your saved value used</dt>
            <dd className="m-0 text-neutral-800 dark:text-neutral-200 break-words">{names(config.saved_wins)}</dd>
          </>
        ) : null}
        <dt className="text-neutral-500 dark:text-neutral-400">Not carried over</dt>
        <dd className="m-0 text-neutral-800 dark:text-neutral-200 break-words">{names(config.not_carried) || 'nothing'}</dd>
      </dl>
    </div>
  );
}

function ratio(m: Measure): string {
  return m.ratio == null ? '–' : `${m.ratio}%`;
}

function bytes(n: number | null | undefined): string {
  if (n == null) return '–';
  if (n >= 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(2)} MB`;
  if (n >= 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${n} B`;
}

function ms(n: number | null | undefined): string {
  return n == null ? '–' : `${n} ms`;
}

const COMMAND_REASONS: Record<string, string> = {
  persistent: 'not available: it keeps a persistent connection',
  not_reported: 'not available: this Redis server does not count commands per connection',
  unreachable: 'not available: the home page could not be loaded',
  old_cache: 'not available: the old cache still served the page',
};

function commands(c: CommandCount | null | undefined, pending: boolean): string {
  if (c && c.commands != null) return String(c.commands);
  if (!c) return pending ? 'after the warm-up' : '–';
  return COMMAND_REASONS[c.reason] ?? 'not available';
}

function warmStatus(w: WarmUp | null | undefined): string {
  if (!w) return '';
  if (w.status === 'queued') return `The busiest pages (up to ${w.limit}) are being requested in the background to fill the new cache.`;
  const failed = w.failed ? `, ${w.failed} failed` : '';
  return `Warm-up done: ${w.warmed ?? 0} of ${w.urls ?? 0} pages requested${failed}.`;
}

/** What the old plugin's keys look like now, from what the clean-up runs did. */
function cleanupStatus(summary: SwitchSummary): string {
  const where = summary.prefix ? ` under ${summary.prefix}:` : '';
  const c = summary.cleanup;
  if (!summary.can_clean) return `${summary.label} is active again, so its Redis keys are its live cache and stay.`;
  if (!c) return `${summary.label}'s Redis keys${where} are still in Redis.`;
  if (!c.reached) {
    return c.keys > 0
      ? `The last clean-up could not reach Redis. ${c.keys} keys were deleted before that; the rest${where} are still in Redis.`
      : `The last clean-up could not reach Redis, so nothing was deleted. Its keys${where} are still in Redis.`;
  }
  if (c.error) {
    return `The last clean-up stopped because ${c.error}. ${c.keys} keys were deleted; the rest${where} are still in Redis.`;
  }
  const kept = c.skipped ? ` ${c.skipped} keys there were kept because they are xSpeed's own cache.` : '';
  if (c.done) return `Deleted ${c.keys} Redis keys left by ${summary.label}. None of its cached values are left${where}.${kept}`;
  return `${c.keys} Redis keys deleted so far. More are left${where}; run the clean-up again.${kept}`;
}

function SwitchSummaryCard({
  summary,
  busy,
  disabled,
  confirming,
  onAsk,
  onCancel,
  onConfirm,
}: {
  summary: SwitchSummary;
  busy: boolean;
  disabled: boolean;
  confirming: boolean;
  onAsk: () => void;
  onCancel: () => void;
  onConfirm: (confirmUnshared: boolean) => void;
}) {
  const rows: Array<[string, string, string]> = [
    ['Object cache', summary.before.backend, summary.after.backend],
    ['Hit ratio (one admin request)', ratio(summary.before), ratio(summary.after)],
    ['Keys in the Redis database', summary.before.keys == null ? '–' : String(summary.before.keys), summary.after.keys == null ? '–' : String(summary.after.keys)],
    ['Redis memory used', bytes(summary.before.memory), bytes(summary.after.memory)],
    ['Redis latency (median of 5 PINGs)', ms(summary.before.latency_ms), ms(summary.after.latency_ms)],
    [
      'Redis commands, one home page request',
      commands(summary.before.commands, false),
      commands(summary.after_commands, summary.warm?.status === 'queued'),
    ],
  ];
  const where = summary.source ? ` Its keys: ${summary.source.server}, database ${summary.source.database}.` : '';
  const done = !!summary.cleanup?.reached && summary.cleanup.done;
  return (
    <div className="border border-neutral-200 dark:border-neutral-800 bg-white dark:bg-neutral-900 rounded-lg p-4 sm:p-5 text-[13px]">
      <div className="font-medium text-neutral-900 dark:text-neutral-50">Switched from {summary.label}</div>
      <div className="text-[12px] text-neutral-500 dark:text-neutral-400 mt-0.5">
        Before was measured in the request that made the switch, on {summary.label}'s own Redis database; after is this page load. The first pages after a switch rebuild the cache, so the hit ratio climbs as the site is visited. Commands are what Redis counted on the page request's own connection (CLIENT INFO), not the whole server: before, the second of two home page requests; after, one request once the warm-up is done.{where}
      </div>
      {summary.warm && (
        <div className="text-[12px] text-neutral-600 dark:text-neutral-300 mt-2">{warmStatus(summary.warm)}</div>
      )}
      <div className="mt-3 overflow-x-auto">
        <table className="w-full text-left">
          <thead>
            <tr className="text-[12px] text-neutral-500 dark:text-neutral-400">
              <th className="py-1 pr-3 font-normal"></th>
              <th className="py-1 pr-3 font-normal">Before</th>
              <th className="py-1 font-normal">After</th>
            </tr>
          </thead>
          <tbody>
            {rows.map(([label, before, after]) => (
              <tr key={label} className="border-t border-neutral-100 dark:border-neutral-800">
                <td className="py-1.5 pr-3 text-neutral-500 dark:text-neutral-400">{label}</td>
                <td className="py-1.5 pr-3 text-neutral-800 dark:text-neutral-200">{before}</td>
                <td className="py-1.5 text-neutral-900 dark:text-neutral-50 font-medium">{after}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-neutral-100 dark:border-neutral-800 pt-3">
        <div className="min-w-0 text-[12px] text-neutral-500 dark:text-neutral-400">
          {cleanupStatus(summary)}
          {` xSpeed does not change ${summary.label}'s settings or scheduled events. Delete its Redis keys with the button here first: they go by its key prefix only. Its own uninstall, from the Plugins screen, can empty the whole Redis database, so on a database other sites or apps share, keep ${summary.label} installed and switched off.`}
          {summary.error_file ? ' wp-content/redis-error.php is its error page; xSpeed does not use it.' : ''}
        </div>
        {summary.can_clean && !confirming && (
          <button
            type="button"
            onClick={onAsk}
            disabled={disabled}
            className="flex items-center gap-1.5 text-[13px] px-3 py-1.5 rounded border border-neutral-200 dark:border-neutral-700 text-neutral-700 dark:text-neutral-300 hover:bg-neutral-50 dark:hover:bg-neutral-800 transition-colors disabled:opacity-50"
          >
            {busy ? <RefreshCw size={13} className="animate-spin" /> : <Trash2 size={13} />}
            {done ? 'Clean up again' : `Delete ${summary.label}'s Redis keys`}
          </button>
        )}
      </div>
      {confirming && (
        <div className="mt-3">
          <InlineConfirm
            tone="warn"
            title={`Delete ${summary.label}'s Redis keys?`}
            body={
              summary.needs_confirm
                ? `${summary.label} used no key prefix, so its Redis keys look like any other. Only continue if nothing else uses this Redis database; xSpeed's own keys are kept. Its settings are not touched.`
                : `The Redis keys under ${summary.prefix}:${summary.source ? ` on ${summary.source.server}, database ${summary.source.database},` : ''} are deleted; xSpeed's own cache keys are kept, even under the same prefix. Its settings are not touched. Turning it on again later starts with an empty cache.`
            }
            requireAck={summary.needs_confirm ? 'Nothing else uses this Redis database' : undefined}
            confirmLabel="Delete"
            busy={busy}
            onConfirm={() => onConfirm(summary.needs_confirm)}
            onCancel={onCancel}
          />
        </div>
      )}
    </div>
  );
}
