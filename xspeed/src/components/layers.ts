import { useCallback, useEffect, useRef } from 'react';

/**
 * Overlay layers: what sits above what, and which one a key or a click
 * belongs to. DESIGN.md §24.66.
 *
 * A dialog (Modal, drawer) sits at `dialog`. Anything that floats out of a
 * control (info popover, select menu, menu, tooltip) portals into
 * #xspeed-app with `position: fixed` and must sit above a dialog it was
 * opened from, or it opens unseen behind the scrim: the info button in the
 * Object Cache settings drawer took focus and showed nothing.
 */
export const LAYER_Z = {
  dialog: 100000,
  floating: 100001,
  palette: 100002,
} as const;

const stack: symbol[] = [];

/**
 * Register an open overlay and ask whether it is the topmost one.
 *
 * Every overlay listens for Escape (and the dialog for a press outside it)
 * on the document, so one key reached all of them: Escape in an open select
 * closed the drawer under it too. Only the topmost layer acts.
 */
export function useLayer(open: boolean): () => boolean {
  const token = useRef(Symbol('layer'));
  useEffect(() => {
    if (!open) return;
    const t = token.current;
    stack.push(t);
    return () => {
      // Leave the stack after the event that closed this layer has finished
      // reaching every listener. React flushes a keydown's re-render and
      // effects before the event bubbles on to the document, so removing
      // here at once let the same Escape that closed the palette also find
      // the drawer under it on top, and close that too.
      window.setTimeout(() => {
        const i = stack.lastIndexOf(t);
        if (i !== -1) stack.splice(i, 1);
      }, 0);
    };
  }, [open]);
  return useCallback(() => stack[stack.length - 1] === token.current, []);
}

/** For tests: how many layers are open. */
export function openLayerCount(): number {
  return stack.length;
}
