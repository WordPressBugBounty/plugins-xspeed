import { useEffect, useRef, type Dispatch, type MutableRefObject, type SetStateAction } from 'react';

/**
 * Settings saves that have been sent and not yet answered, by module.
 *
 * A screen left while its save was still answering, and opened again before
 * the answer came, was seeded from the app's snapshot, which still held the
 * old value; the next change on it then saved the old value back (R13). A
 * screen seeds from the snapshot with these values on top, and takes the
 * answer when it lands.
 */
type Patch = Record<string, unknown>;
type Entry = { id: number; patch: Patch };
type Settled = { slug: string; patch: Patch; saved: Patch | null; owner: object };
/** How a save ended. `unknown`: no answer came and the stored row could not be read. */
export type SaveOutcome = { ok: true; saved: Patch } | { ok: false; error: unknown; unknown: boolean };

const inflight = new Map<string, Entry[]>();
const listeners = new Set<(event: Settled) => void>();
let seq = 0;

/*
 * The newest value sent for each field, by module. Two saves can answer in
 * the other order, and the older answer carries the field as it was before
 * the newer save: written into the screen and the app snapshot, it showed a
 * value no longer stored (xspeed-pro#452). An answer is read with these on
 * top for every field a later save sent.
 */
const newest = new Map<string, Map<string, { id: number; value: unknown }>>();

/*
 * Fields a screen on this page has sent, by module. The next page after a
 * reload sends an undone change again when an older save lands after it, but
 * never over a change made on that page since.
 */
const touched: Map<string, Set<string>> = (() => {
  // Shared with the add-on's copy of this file, whose screens save too.
  const g = globalThis as { __xspeedTouchedSaves?: Map<string, Set<string>> };
  g.__xspeedTouchedSaves ??= new Map<string, Set<string>>();
  return g.__xspeedTouchedSaves;
})();

/** Owner of the saves the next page sends again; they do not count as touched. */
const RESEND_OWNER = {};

/** Screens that are gone, with the name a failure is reported under. */
const left = new WeakMap<object, string>();

let readStored: ((slug: string) => Promise<unknown>) | null = null;

/**
 * How a save that got no usable answer is checked: the module's stored row,
 * read again. Without it a save whose answer was lost after the server
 * stored it was reported as not saved, and the screen went back to the old
 * value (xspeed-pro#452).
 */
export function configureStoredReader(read: ((slug: string) => Promise<unknown>) | null): void {
  readStored = read;
}

const isRow = (v: unknown): v is Patch => Boolean(v) && typeof v === 'object' && !Array.isArray(v);

function freshen(slug: string, id: number, saved: Patch): Patch {
  const fields = newest.get(slug);
  if (!fields) return saved;
  let out = saved;
  for (const [key, rec] of fields) {
    if (rec.id > id && !same(out[key], rec.value)) {
      out = out === saved ? { ...saved } : out;
      out[key] = rec.value;
    }
  }
  return out;
}

/** The stored row when it holds every field of `patch`, null when it does not, undefined when it cannot be read. */
async function confirmStored(slug: string, patch: Patch): Promise<Patch | null | undefined> {
  if (!readStored) return undefined;
  try {
    const row = await readStored(slug);
    if (!isRow(row)) return undefined;
    return Object.keys(patch).every((k) => same(row[k], patch[k])) ? row : null;
  } catch {
    return undefined;
  }
}

/**
 * Runs a save of `patch` for `slug` and says how it ended. A run that rejects,
 * or resolves to something that is not a row (the quick-leave save answers
 * undefined when it failed), is checked against the stored row first.
 */
export function trackSaveOutcome(slug: string, patch: Patch, owner: object, run: Promise<unknown>): Promise<SaveOutcome> {
  const entry: Entry = { id: ++seq, patch: { ...patch } };
  inflight.set(slug, [...(inflight.get(slug) ?? []), entry]);
  const fields = newest.get(slug) ?? new Map<string, { id: number; value: unknown }>();
  for (const [key, value] of Object.entries(entry.patch)) fields.set(key, { id: entry.id, value });
  newest.set(slug, fields);
  if (owner !== RESEND_OWNER) {
    const keys = touched.get(slug) ?? new Set<string>();
    for (const key of Object.keys(entry.patch)) keys.add(key);
    touched.set(slug, keys);
  }

  const settle = (saved: Patch | null): Patch | null => {
    const answer = saved ? freshen(slug, entry.id, saved) : null;
    const rest = (inflight.get(slug) ?? []).filter((e) => e.id !== entry.id);
    if (rest.length) inflight.set(slug, rest);
    else inflight.delete(slug);
    const mine = newest.get(slug);
    if (mine) {
      if (!rest.length) newest.delete(slug);
      else if (!saved) {
        // A refused save leaves the field as it was: an older answer may be right again.
        for (const [key, rec] of mine) if (rec.id === entry.id) mine.delete(key);
      }
    }
    listeners.forEach((fn) => fn({ slug, patch: entry.patch, saved: answer, owner }));
    return answer;
  };
  const failed = async (error: unknown, answered: boolean): Promise<SaveOutcome> => {
    const stored = await confirmStored(slug, entry.patch);
    if (stored) return { ok: true, saved: settle(stored) as Patch };
    settle(null);
    // A refusal the server answered was not stored; no answer at all may have been.
    return { ok: false, error, unknown: undefined === stored && !answered };
  };
  return run.then(
    (value) => (isRow(value) ? { ok: true as const, saved: settle(value) as Patch } : failed(new Error('Save failed'), false)),
    (error: unknown) => failed(error, !noAnswer(error)),
  );
}

/** A fetch that got no response at all: offline, refused, aborted or timed out. */
function noAnswer(error: unknown): boolean {
  if (error instanceof TypeError) return true;
  const name = (error as { name?: unknown } | null)?.name;
  return name === 'AbortError' || name === 'TimeoutError';
}

/** Error of a save that got no answer and whose stored row could not be read. */
export class SaveOutcomeUnknownError extends Error {
  readonly unknown = true;
}

/** Whether a save failure left it unknown if the change was stored. */
export function isOutcomeUnknown(error: unknown): boolean {
  return error instanceof SaveOutcomeUnknownError;
}

/** Runs a save of `patch` for `slug`; `owner` is the screen that sent it. */
export function trackSave<T>(slug: string, patch: Patch, owner: object, run: Promise<T>): Promise<T> {
  return trackSaveOutcome(slug, patch, owner, run).then((outcome) => {
    if (outcome.ok) return outcome.saved as unknown as T;
    // The screen that sent it is gone, so the app says it on the next one;
    // a save already sent when the screen was left failed in silence (#452).
    if (left.has(owner)) reportLeaveSaveFailed(left.get(owner), outcome.unknown);
    if (outcome.unknown) {
      const message = outcome.error instanceof Error ? outcome.error.message : 'Save failed';
      throw new SaveOutcomeUnknownError(message);
    }
    throw outcome.error;
  });
}

const queues = new Map<string, Promise<void>>();

/** How long a save waits for the one before it before it goes anyway. */
export const ORDER_WAIT_MS = 15000;

/**
 * Sends a save of `slug` once the saves sent before it for the same module
 * have answered. Two saves on their way at once could reach the server in
 * the other order: a change undone while its save was still on its way was
 * stored first, and the older save then stored the undone value over it,
 * while the screen showed the final one (#452). A save that never answers
 * holds the next one back for ORDER_WAIT_MS at most.
 */
export function sendInOrder<T>(slug: string, send: () => Promise<T>): Promise<T> {
  const before = queues.get(slug);
  const go = () => send();
  let run: Promise<T>;
  if (!before) {
    // Sent at once, as before: a save made as the screen goes away goes out
    // while it is still there.
    try {
      run = Promise.resolve(go());
    } catch (e) {
      run = Promise.reject(e);
    }
  } else {
    const waited = new Promise<void>((resolve) => {
      const timer = setTimeout(resolve, ORDER_WAIT_MS);
      void before.then(() => {
        clearTimeout(timer);
        resolve();
      });
    });
    run = waited.then(go);
  }
  const tail = run.then(
    () => undefined,
    () => undefined,
  );
  queues.set(slug, tail);
  void tail.then(() => {
    if (queues.get(slug) === tail) queues.delete(slug);
  });
  return run;
}

/**
 * The fields a save of `values` has to send: those that differ from the last
 * stored copy, and those that differ from what the saves still on their way
 * will store. A change undone while its save was still answering equalled
 * the last stored copy, so nothing was sent and the save on its way stored
 * the undone value (#452).
 */
export function patchFor(slug: string, values: Patch, baseline: string): Patch {
  const out = changedFields(values, baseline);
  const entries = inflight.get(slug);
  if (!entries) return out;
  // What those saves will leave stored: the last value sent for each field.
  const expected = entries.reduce<Patch>((acc, e) => ({ ...acc, ...e.patch }), {});
  for (const [key, sent] of Object.entries(expected)) {
    if (key in values && !same(values[key], sent)) out[key] = values[key];
  }
  return out;
}

/** The settings a screen opens with: what is stored, plus what is on its way. */
export function seedSettings(slug: string, settings: Patch): Patch {
  const entries = inflight.get(slug);
  if (!entries) return settings;
  return entries.reduce<Patch>((acc, e) => ({ ...acc, ...e.patch }), { ...settings });
}

/** Test hook. */
export function resetInflightSaves(): void {
  inflight.clear();
  listeners.clear();
  newest.clear();
  touched.clear();
  queues.clear();
  readStored = null;
}

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

/**
 * Lets a screen that opened with another screen's save still on its way take
 * the answer: the stored value when it was saved, the value from before when
 * it was refused. A field changed here since is left alone.
 */
export function useInflightAnswers(
  slug: string,
  owner: object,
  stored: () => Patch,
  setValues: Dispatch<SetStateAction<Patch>>,
  lastApplied: MutableRefObject<string>,
): void {
  const storedRef = useRef(stored);
  storedRef.current = stored;
  useEffect(() => {
    const onSettled = (event: Settled) => {
      if (event.slug !== slug || event.owner === owner) return;
      const answer = event.saved ?? storedRef.current();
      const apply = (current: Patch) => {
        let next = current;
        for (const [key, sent] of Object.entries(event.patch)) {
          if (same(current[key], sent) && !same(current[key], answer[key])) {
            next = next === current ? { ...current } : next;
            next[key] = answer[key];
          }
        }
        return next;
      };
      if (lastApplied.current) {
        try {
          lastApplied.current = JSON.stringify(apply(JSON.parse(lastApplied.current) as Patch));
        } catch {
          // A baseline that does not parse is replaced by the next save.
        }
      }
      setValues(apply);
    };
    listeners.add(onSettled);
    return () => {
      listeners.delete(onSettled);
    };
  }, [slug, owner, setValues, lastApplied]);
}

/**
 * The fields of `values` that differ from the last stored copy (`baseline`,
 * as JSON). A save that posts the whole row writes back whatever the screen
 * opened with, so a value stored meanwhile, by a save whose answer was lost
 * or by another screen, was overwritten (R13). With no baseline, every field.
 */
export function changedFields(values: Patch, baseline: string): Patch {
  let stored: Patch | null = null;
  try {
    stored = baseline ? (JSON.parse(baseline) as Patch) : null;
  } catch {
    stored = null;
  }
  if (!stored) return { ...values };
  const out: Patch = {};
  for (const [key, value] of Object.entries(values)) {
    if (!same(value, stored[key])) out[key] = value;
  }
  return out;
}

/** Event the app shows as a message on whatever screen is open. */
export const SAVE_FAILED_EVENT = 'xspeed:save-failed';

/**
 * A save sent as a screen was left failed. The screen is gone, so the app
 * says it on the next one; it went unnoticed before (R13). `unknown`: no
 * answer came and the stored row could not be read, so the change may have
 * been stored; "was not saved" was wrong then (#452).
 */
export function reportLeaveSaveFailed(label?: string, unknown = false): void {
  if (typeof window === 'undefined') return;
  window.dispatchEvent(new CustomEvent(SAVE_FAILED_EVENT, { detail: { label: label ?? '', unknown } }));
}

/** Session key naming the modules a save was sent for as the page went away. */
export const LEAVE_SAVES_KEY = 'xspeed_leave_saves';

/**
 * A save sent as the last page went away: the module and what it stores.
 * `race`: fields an older save, still on its way then, sent another value
 * for; it can land after this one.
 */
export type LeaveSave = { slug: string; patch: Patch; race?: string[] };

/*
 * A save sent as the page is reloaded can reach the server after the reload
 * has read the settings, so the reloaded screen showed the value from before
 * it (#452). The module and the values are noted for the next page, which
 * reads the row again until it holds them.
 */
function noteLeaveSave(slug: string, patch: Patch, race: string[] = []): void {
  try {
    const raw = window.sessionStorage.getItem(LEAVE_SAVES_KEY);
    const list = raw ? (JSON.parse(raw) as Array<{ slug: string; at: number; patch?: Patch; race?: string[] }>) : [];
    list.push({ slug, at: Date.now(), patch, ...(race.length ? { race } : {}) });
    window.sessionStorage.setItem(LEAVE_SAVES_KEY, JSON.stringify(list.slice(-20)));
  } catch {
    // No session storage: the next page shows what it read.
  }
}

/**
 * Takes the saves sent as the last page went away, within `maxAgeMs`, one
 * per module with the values of its later saves on top.
 */
export function takeLeaveSaves(maxAgeMs = 20000): LeaveSave[] {
  try {
    const raw = window.sessionStorage.getItem(LEAVE_SAVES_KEY);
    window.sessionStorage.removeItem(LEAVE_SAVES_KEY);
    const list = raw ? (JSON.parse(raw) as Array<{ slug: string; at: number; patch?: unknown; race?: unknown }>) : [];
    const now = Date.now();
    const bySlug = new Map<string, Patch>();
    const raceBySlug = new Map<string, Set<string>>();
    for (const e of list) {
      if (!e || typeof e.slug !== 'string' || !(now - Number(e.at) < maxAgeMs)) continue;
      bySlug.set(e.slug, { ...(bySlug.get(e.slug) ?? {}), ...(isRow(e.patch) ? e.patch : {}) });
      if (Array.isArray(e.race)) {
        const keys = raceBySlug.get(e.slug) ?? new Set<string>();
        for (const k of e.race) if (typeof k === 'string') keys.add(k);
        raceBySlug.set(e.slug, keys);
      }
    }
    return [...bySlug].map(([slug, patch]) => {
      const race = [...(raceBySlug.get(slug) ?? [])].filter((k) => k in patch);
      return race.length ? { slug, patch, race } : { slug, patch };
    });
  } catch {
    return [];
  }
}

/** When the next page reads a module's row again, in ms after it starts. */
export const LEAVE_SAVE_CHECKS = [800, 1500, 3000, 5000, 8000, 12000, 20000];

/** How often the next page sends one module's undone change again, at most. */
const RESEND_LIMIT = 3;

/**
 * Reads each module's row again until it holds what its leave save sent, or
 * the last check has passed. The save can land seconds after the reloaded
 * page has read the settings; a single read 1.5 s in missed a slower one
 * (#452). Resolves once every row holds its values or time is up.
 *
 * A save with `race` fields was sent as the page went away while an older
 * save of another value was still on its way. The page going away cannot
 * wait for that one, so the older save could be stored last: a change undone
 * just before a reload was shown undone and stored as it was before the undo
 * (#452). For those fields the rows are read until the last check, and the
 * final value is sent again (`resend`) whenever the row no longer holds it,
 * unless a screen on this page has sent the field since.
 */
export async function waitForLeaveSaves(
  saves: LeaveSave[],
  wait: (ms: number) => Promise<void> = (ms) => new Promise((r) => setTimeout(r, ms)),
  resend?: (slug: string, patch: Patch) => Promise<unknown>,
): Promise<void> {
  let open = saves.filter((s) => Object.keys(s.patch).length > 0);
  const sentAgain = new Map<string, number>();
  let elapsed = 0;
  for (const at of LEAVE_SAVE_CHECKS) {
    if (open.length === 0) return;
    await wait(at - elapsed);
    elapsed = at;
    const rows = await Promise.all(open.map((s) => readRow(s.slug)));
    const next: LeaveSave[] = [];
    for (let i = 0; i < open.length; i++) {
      const save = open[i];
      const row = rows[i];
      const racing = resend ? (save.race ?? []).filter((k) => !touched.get(save.slug)?.has(k)) : [];
      if (racing.length === 0) {
        if (!(row && Object.keys(save.patch).every((k) => same(row[k], save.patch[k])))) next.push(save);
        continue;
      }
      // The older save can still land: keep reading until the last check.
      next.push(save);
      if (!row) continue;
      const lost = racing.filter((k) => !same(row[k], save.patch[k]));
      const count = sentAgain.get(save.slug) ?? 0;
      if (lost.length === 0 || count >= RESEND_LIMIT || !resend) continue;
      sentAgain.set(save.slug, count + 1);
      const patch = Object.fromEntries(lost.map((k) => [k, save.patch[k]]));
      const send = resend;
      await trackSaveOutcome(save.slug, patch, RESEND_OWNER, sendInOrder(save.slug, () => send(save.slug, patch)));
    }
    open = next;
  }
}

async function readRow(slug: string): Promise<Patch | undefined> {
  if (!readStored) return undefined;
  try {
    const row = await readStored(slug);
    return isRow(row) ? row : undefined;
  } catch {
    return undefined;
  }
}

/**
 * Sends a change still waiting for its debounce when the screen goes away or
 * the page is left: leaving within the debounce dropped it (N5), on every
 * screen that saves on its own (R13). Only the changed fields are sent, the
 * answer reaches the app through `onSaved`, and a failure is reported.
 *
 * @param pending  The values a scheduled save would send, null when none waits.
 * @param timer    The debounce timer, cleared when the save goes now.
 * @param baseline The last stored copy, as JSON.
 * @param send     The save, sent so it survives the page going away; resolves
 *                 to the stored row, or undefined when it failed.
 */
export function useSaveOnLeave(opts: {
  slug: string;
  owner: object;
  label?: string;
  pending: MutableRefObject<Patch | null>;
  timer: MutableRefObject<number | null>;
  baseline: MutableRefObject<string>;
  onSaved: MutableRefObject<((saved: Patch) => void) | undefined>;
  send: (slug: string, patch: Patch) => Promise<unknown>;
}): void {
  const ref = useRef(opts);
  ref.current = opts;
  useEffect(() => {
    const flush = (pageGone: boolean): Patch | null => {
      const o = ref.current;
      const values = o.pending.current;
      if (!values) return null;
      o.pending.current = null;
      if (o.timer.current) window.clearTimeout(o.timer.current);
      const changed = patchFor(o.slug, values, o.baseline.current);
      if (Object.keys(changed).length === 0) return null;
      // A send that throws is a failure. As the page goes away it is sent
      // now, while the page is still there; otherwise after the saves on
      // their way, so it cannot land before them (#452).
      const send = () => {
        try {
          return Promise.resolve(o.send(o.slug, changed)).catch(() => undefined);
        } catch {
          return Promise.resolve(undefined);
        }
      };
      const request: Promise<unknown> = pageGone ? send() : sendInOrder(o.slug, send);
      void trackSaveOutcome(o.slug, changed, o.owner, request).then((outcome) => {
        if (outcome.ok) {
          o.onSaved.current?.(outcome.saved);
        } else {
          reportLeaveSaveFailed(o.label, outcome.unknown);
        }
      });
      return changed;
    };
    const onPageHide = () => {
      // A save already sent and not yet answered can land after the next
      // page has read the settings too; reloading 0.1 s after a change sent
      // it before the page went away, and nothing was noted (#452).
      const slug = ref.current.slug;
      const sending = (inflight.get(slug) ?? []).map((e) => e.patch);
      const sent = flush(true);
      const patches = sent ? [...sending, sent] : sending;
      if (patches.length === 0) return;
      const final = patches.reduce<Patch>((acc, p) => ({ ...acc, ...p }), {});
      // Fields an earlier save sent another value for: it was sent before
      // and can be stored after the final one (#452).
      const race = Object.keys(final).filter((k) => patches.some((p) => k in p && !same(p[k], final[k])));
      noteLeaveSave(slug, final, race);
    };
    window.addEventListener('pagehide', onPageHide);
    // A screen that is opened again is a new owner, so this one stays gone.
    left.delete(opts.owner);
    return () => {
      window.removeEventListener('pagehide', onPageHide);
      // A save this screen already sent reports its failure on the next one.
      left.set(ref.current.owner, ref.current.label ?? '');
      flush(false);
    };
    // The slug keys the screen; a new one is a new screen.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [opts.slug]);
}
