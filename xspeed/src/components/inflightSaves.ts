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

const inflight = new Map<string, Entry[]>();
const listeners = new Set<(event: Settled) => void>();
let seq = 0;

/** Runs a save of `patch` for `slug`; `owner` is the screen that sent it. */
export function trackSave<T>(slug: string, patch: Patch, owner: object, run: Promise<T>): Promise<T> {
  const entry: Entry = { id: ++seq, patch: { ...patch } };
  inflight.set(slug, [...(inflight.get(slug) ?? []), entry]);
  const settle = (saved: Patch | null) => {
    const rest = (inflight.get(slug) ?? []).filter((e) => e.id !== entry.id);
    if (rest.length) inflight.set(slug, rest);
    else inflight.delete(slug);
    listeners.forEach((fn) => fn({ slug, patch: entry.patch, saved, owner }));
  };
  return run.then(
    (value) => {
      // The quick-leave save answers undefined when it failed.
      settle(value && typeof value === 'object' ? (value as Patch) : null);
      return value;
    },
    (error) => {
      settle(null);
      throw error;
    },
  );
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
 * says it on the next one; it went unnoticed before (R13).
 */
export function reportLeaveSaveFailed(label?: string): void {
  if (typeof window === 'undefined') return;
  window.dispatchEvent(new CustomEvent(SAVE_FAILED_EVENT, { detail: { label: label ?? '' } }));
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
    const flush = () => {
      const o = ref.current;
      const values = o.pending.current;
      if (!values) return;
      o.pending.current = null;
      if (o.timer.current) window.clearTimeout(o.timer.current);
      const changed = changedFields(values, o.baseline.current);
      if (Object.keys(changed).length === 0) return;
      // Sent now, while the page is still there; a send that throws is a failure.
      let request: Promise<unknown>;
      try {
        request = Promise.resolve(o.send(o.slug, changed)).catch(() => undefined);
      } catch {
        request = Promise.resolve(undefined);
      }
      void trackSave(o.slug, changed, o.owner, request).then((saved) => {
        if (saved && typeof saved === 'object') {
          o.onSaved.current?.(saved as Patch);
        } else {
          reportLeaveSaveFailed(o.label);
        }
      });
    };
    window.addEventListener('pagehide', flush);
    return () => {
      window.removeEventListener('pagehide', flush);
      flush();
    };
    // The slug keys the screen; a new one is a new screen.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [opts.slug]);
}
