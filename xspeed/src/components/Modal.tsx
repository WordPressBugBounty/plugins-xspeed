import { useCallback, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';
import { __ } from '../i18n';
import { useEscapeWpStackingContext } from '../hooks/useEscapeWpStackingContext';
import { useLayer } from './layers';

/**
 * Modal — a focused interruption the user has to answer or dismiss.
 *
 * DESIGN.md §24.26. Reach for it only when the task genuinely blocks what the
 * user was doing (connect before we can run your test); anything that can live
 * inline should live inline.
 *
 * Accessibility, all of which a hand-rolled div gets wrong:
 *
 *  - `role="dialog"` + `aria-modal` + a label, so a screen reader announces it
 *    as a dialog rather than reading it as part of the page behind.
 *  - Focus moves INTO the dialog on open and RETURNS to the trigger on close,
 *    so a keyboard user isn't dumped at the top of the document.
 *  - Tab is trapped inside. Without this, tabbing walks off into the page
 *    behind the scrim, which is invisible but still focusable.
 *  - Escape closes, bound at the document level so it works wherever focus is.
 *  - Background scroll is locked, or the page creeps under the dialog on
 *    trackpads.
 *
 * Portalled into `#xspeed-app`, NOT `document.body`. Tailwind here is built
 * with `important: '#xspeed-app'`, which prefixes every utility with that
 * ancestor selector — so a node outside it gets NO styling at all. Portalling
 * to the body rendered this unstyled and inline, below the page footer, which
 * is exactly how it shipped broken once. `InfoPopover` portals the same way
 * for the same reason.
 *
 * The portal still matters: it escapes any ancestor with `overflow: hidden`
 * or a `transform`, either of which would clip a fixed child or break its
 * positioning outright.
 *
 * Two presentations, ONE implementation. `variant="drawer"` slides a tall panel
 * in from the right instead of centring a card; everything above — portal,
 * focus trap, focus return, Escape, scroll lock, press-started-outside — is
 * identical and is exactly why this is a variant rather than a second overlay
 * component. A second implementation would mean a second focus trap to keep
 * correct forever. Defaults are unchanged, so existing callers are untouched.
 */
export function Modal({
  open,
  onClose,
  title,
  children,
  /** Hide the ✕ and ignore backdrop clicks — for a step that must resolve. */
  dismissible = true,
  labelledBy,
  variant = 'center',
  size = 'md',
  footer,
}: {
  open: boolean;
  onClose: () => void;
  title: string;
  children: React.ReactNode;
  dismissible?: boolean;
  labelledBy?: string;
  /** `center` = the original card. `drawer` = right-hand slide-over. */
  variant?: 'center' | 'drawer';
  /**
   * Panel width. `md` is the historical `max-w-md` — do not change it.
   * `video` sizes the panel to a 16:9 player that fits the viewport height,
   * with no body padding, so the video runs edge to edge (§24.59).
   */
  size?: 'md' | 'lg' | 'xl' | 'workspace' | 'video' | 'sheet';
  /**
   * Drawer only: actions pinned under the scrolling body, so Save stays on
   * screen however long the form is (§24.29).
   */
  footer?: React.ReactNode;
}) {
  const dialogRef = useRef<HTMLDivElement>(null);
  const drawer = variant === 'drawer';
  /*
   * A drawer slides in and out (§24.29), so it stays mounted for the length
   * of the slide after `open` goes false. While it slides out it is inert and
   * hidden from assistive tech: as far as anyone can tell it is closed. The
   * centred card has no motion and mounts exactly when `open` says.
   */
  const [shown, setShown] = useState(open);
  const [entered, setEntered] = useState(false);
  useEffect(() => {
    if (!drawer) return;
    if (open) {
      setShown(true);
      const raf = window.requestAnimationFrame(() => setEntered(true));
      return () => window.cancelAnimationFrame(raf);
    }
    setEntered(false);
    const still = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (still) {
      setShown(false);
      return;
    }
    const t = window.setTimeout(() => setShown(false), SLIDE_MS);
    return () => window.clearTimeout(t);
  }, [open, drawer]);
  const mounted = drawer ? open || shown : open;
  const closing = drawer && !open && shown;
  // React 18 has no `inert` prop; set the attribute so nothing in a sliding-out
  // drawer can take focus or a click.
  useEffect(() => {
    const el = dialogRef.current;
    if (!el) return;
    if (closing) el.setAttribute('inert', '');
    else el.removeAttribute('inert');
  }, [closing]);
  /** The element focused before we opened, so we can hand focus back. */
  const restoreRef = useRef<HTMLElement | null>(null);

  // A select, info popover or menu opened from inside the dialog is a layer
  // above it: its Escape and its clicks are not the dialog's. (§24.66)
  const isTop = useLayer(open);

  const close = useCallback(() => {
    if (dismissible) onClose();
  }, [dismissible, onClose]);

  // Remember the trigger, then move focus into the dialog.
  useEffect(() => {
    if (!open) return;
    restoreRef.current = document.activeElement as HTMLElement | null;

    // rAF so the node exists and the browser has painted before we focus it —
    // focusing during the same frame is unreliable in Safari.
    const raf = window.requestAnimationFrame(() => {
      const first = dialogRef.current?.querySelector<HTMLElement>(FOCUSABLE);
      (first ?? dialogRef.current)?.focus();
    });

    return () => {
      window.cancelAnimationFrame(raf);
      // Returning focus is what makes Escape feel like "back" rather than
      // "lost". Guard isConnected: the trigger may have unmounted.
      const el = restoreRef.current;
      if (el && el.isConnected) el.focus();
    };
  }, [open]);

  // Escape at the document level — works even when focus is on the scrim.
  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        if (!isTop()) return;
        e.stopPropagation();
        close();
      }
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [open, close, isTop]);

  // Lock background scroll. Restores the previous value rather than clearing,
  // so we don't stomp on a lock something else set.
  useEffect(() => {
    if (!open) return;
    const previous = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => {
      document.body.style.overflow = previous;
    };
  }, [open]);

  // Escape WP's stacking context — see the hook for why this is needed. Held
  // through a drawer's slide out, or the admin menu paints over it mid-slide.
  useEscapeWpStackingContext(mounted);

  if (!mounted) return null;

  /** Keep Tab inside the dialog. */
  const onKeyDown = (e: React.KeyboardEvent) => {
    if (e.key !== 'Tab') return;
    const nodes = dialogRef.current?.querySelectorAll<HTMLElement>(FOCUSABLE);
    if (!nodes || nodes.length === 0) return;
    const first = nodes[0];
    const last = nodes[nodes.length - 1];
    if (!first || !last) return;

    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  };

  // `md` reproduces the original class exactly, so a caller that passes neither
  // prop renders byte-identically to before this variant existed.
  const video = size === 'video';
  const width = {
    md: 'max-w-md',
    lg: 'max-w-2xl',
    xl: 'max-w-4xl',
    workspace: 'max-w-5xl',
    video: 'my-auto shrink-0 overflow-hidden',
    // A form panel: about 560px, never past 90% of the screen, and the whole
    // screen below the `sm` breakpoint (640px).
    sheet: 'max-w-none sm:max-w-[min(560px,90vw)]',
  }[size];

  return createPortal(
    <div
      className={
        drawer
          // items-stretch + justify-end pins the panel to the right edge, full
          // height. No padding: the drawer meets the viewport edges, where the
          // centred card deliberately keeps a gutter.
          ? 'fixed inset-0 z-[100000] flex items-stretch justify-end pt-[var(--wp-admin--admin-bar--height,32px)]'
          : video
            // Top-aligned and scrollable, with the panel centred by my-auto:
            // on a screen shorter than the 200px-minimum player plus its
            // header and footer, the person can scroll to Close and the
            // footer instead of losing them off both edges.
            ? 'fixed inset-0 z-[100000] flex items-start justify-center overflow-y-auto p-4'
            : 'fixed inset-0 z-[100000] flex items-center justify-center p-4'
      }
      onMouseDown={(e) => {
        if (closing || !isTop()) return;
        // Close only when the press STARTS outside the panel, so a drag that
        // began on text inside doesn't dismiss when released on the scrim.
        if (dialogRef.current && !dialogRef.current.contains(e.target as Node)) {
          close();
        }
      }}
    >
      <div
        className={
          drawer
            // Below the WordPress admin bar, which stays as it was: dimming it
            // read as the bar having gone. A press on it still closes, since
            // the transparent wrapper sits over it.
            ? `fixed inset-x-0 bottom-0 top-[var(--wp-admin--admin-bar--height,32px)] bg-black/40 transition-opacity duration-200 ease-out motion-reduce:transition-none ${entered ? 'opacity-100' : 'opacity-0'}`
            : 'fixed inset-0 bg-black/40'
        }
        aria-hidden="true"
      />

      <div
        ref={dialogRef}
        role="dialog"
        aria-hidden={closing ? true : undefined}
        aria-modal="true"
        aria-label={labelledBy ? undefined : title}
        aria-labelledby={labelledBy}
        tabIndex={-1}
        onKeyDown={onKeyDown}
        // The panel is as wide as a 16:9 player whose height leaves room for
        // the header and footer, so Close stays on screen on short displays.
        style={video ? { maxWidth: 'min(900px, max(300px, calc((100vh - 180px) * 16 / 9)))' } : undefined}
        className={
          drawer
            // Rounded on the leading edge only — the trailing edge is the
            // viewport. min-h-0 + flex-col is what lets the BODY scroll while
            // the header stays put; without it the whole panel scrolls and the
            // close button leaves the screen on tall content.
            ? `relative flex h-full w-full ${width} flex-col overflow-hidden rounded-l-card border-l border-y border-line bg-paper shadow-xl focus:outline-none transition-transform duration-200 ease-out motion-reduce:transition-none ${entered ? 'translate-x-0' : 'translate-x-full'}`
            : `relative w-full ${width} rounded-card border border-line bg-paper shadow-xl focus:outline-none`
        }
      >
        <div
          className={
            drawer
              ? 'flex items-start gap-3 border-b border-line px-5 py-4 shrink-0'
              : video
              ? 'flex items-start gap-3 px-5 py-4'
              : 'flex items-start gap-3 px-5 pt-5'
          }
        >
          <h2 className="flex-1 text-[15px] font-medium text-ink">{title}</h2>
          {dismissible && (
            <button
              type="button"
              onClick={onClose}
              aria-label={__('Close')}
              className="-mr-1 -mt-1 shrink-0 rounded p-1 text-muted hover:text-ink hover:bg-panel transition-colors"
            >
              <X size={16} />
            </button>
          )}
        </div>

        <div className={drawer ? 'min-h-0 flex-1 overflow-y-auto overscroll-contain p-5' : video ? '' : 'px-5 pb-5 pt-3'}>
          {children}
        </div>
        {drawer && footer ? (
          <div className="shrink-0 border-t border-line bg-paper px-5 py-3">{footer}</div>
        ) : null}
      </div>
    </div>,
    // Fall back to body only if the app root is somehow absent — an unstyled
    // dialog is bad, but no dialog at all is worse.
    document.getElementById('xspeed-app') ?? document.body,
  );
}

/**
 * What counts as focusable for the trap.
 *
 * `:not([disabled])` matters: a disabled button is skipped by the browser's
 * own Tab order, so including it here would trap focus on an element the user
 * can never reach.
 */
/** How long a drawer takes to slide, matching `duration-200` above. */
const SLIDE_MS = 200;

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
