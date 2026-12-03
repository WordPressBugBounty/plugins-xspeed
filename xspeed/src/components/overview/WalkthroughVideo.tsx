import { ExternalLink, Play } from 'lucide-react';
import { __ } from '../../i18n';
import { Modal } from '../Modal';

/**
 * The setup walkthrough on the Overview (#962): a poster card with six
 * chapters, and a player that opens at the chosen chapter.
 *
 * Nothing loads from YouTube with the page. The poster ships with the plugin
 * (assets/walkthrough-poster.webp), and the youtube-nocookie.com iframe exists
 * only while the player is open. Modal unmounts its children on close, which
 * removes the iframe and stops playback.
 */
export const WALKTHROUGH_VIDEO_ID = '6jX1Ri61z44';
const WATCH_URL = `https://www.youtube.com/watch?v=${WALKTHROUGH_VIDEO_ID}`;
const LENGTH = '5:14';

/** Chapter start times in seconds, taken from the video's transcript. */
const CHAPTERS: Array<{ at: number; label: string }> = [
  { at: 14, label: __("Check your site's speed with xSpeed Scan") },
  { at: 64, label: __('Install and activate the free version') },
  { at: 120, label: __('Unlock xSpeed Pro') },
  { at: 176, label: __('Connect xSpeed Hub') },
  { at: 215, label: __('Connect your AI assistant') },
  { at: 250, label: __('Let AI fix the slow stuff') },
];

function clock(seconds: number): string {
  const m = Math.floor(seconds / 60);
  const s = seconds % 60;
  return `${m}:${s < 10 ? '0' : ''}${s}`;
}

function posterUrl(): string {
  const base = window.XSpeedConfig?.assetsUrl;
  return base ? `${base}walkthrough-poster.webp` : '';
}

export function WalkthroughVideo({ onPlay }: { onPlay: (start: number) => void }) {
  const poster = posterUrl();
  const title = __('How to Speed Up Your Site with AI');

  return (
    <section aria-label={__('Video walkthrough')}>
      <h2 className="mb-3 text-[14px] font-semibold text-ink">{__('Video walkthrough')}</h2>
      <div className="walkthrough rounded-card border border-line bg-paper">
        <div className="walkthrough-grid">
          <button
            type="button"
            onClick={() => onPlay(0)}
            aria-label={__('Play the xSpeed Cache walkthrough, 5 minutes 14 seconds')}
            className="walkthrough-poster group relative aspect-video w-full min-w-0 self-center overflow-hidden rounded-control bg-[#05070D] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
          >
            {poster && (
              <img
                src={poster}
                alt=""
                width={960}
                height={540}
                loading="lazy"
                decoding="async"
                className="block h-full w-full object-cover"
              />
            )}
            <span className="absolute inset-0 grid place-items-center">
              <span className="grid h-[52px] w-[52px] place-items-center rounded-full bg-primary text-on-primary shadow-[0_0_0_5px_rgba(255,255,255,.22)] transition-transform duration-150 group-hover:scale-110 motion-reduce:transition-none">
                <Play size={22} fill="currentColor" aria-hidden="true" />
              </span>
            </span>
            <span className="absolute bottom-2 right-2 rounded bg-black/85 px-1.5 py-0.5 text-[11px] font-semibold text-white">
              {LENGTH}
            </span>
          </button>

          <div className="walkthrough-intro flex min-w-0 flex-wrap items-center gap-x-5 gap-y-3">
            <div className="min-w-0 flex-[1_1_260px]">
              <h3 className="mb-1 font-display text-[18px] font-semibold leading-snug text-ink">{title}</h3>
              <p className="text-[13px] text-ink-soft">
                {__('Watch the full walkthrough in about 5 minutes, or jump to the step you need.')}
              </p>
            </div>
            <button
              type="button"
              onClick={() => onPlay(0)}
              className="inline-flex items-center gap-2 whitespace-nowrap rounded-control border border-primary bg-primary px-3 py-2 text-[13px] font-semibold text-on-primary shadow-primary-glow transition-colors hover:border-primary-hover hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
            >
              <Play size={12} fill="currentColor" aria-hidden="true" />
              {__('Watch setup guide')}
            </button>
          </div>

          <div className="walkthrough-chapters-box">
          <ul className="walkthrough-chapters">
            {CHAPTERS.map((c) => (
              <li key={c.at} className="min-w-0">
                <button
                  type="button"
                  onClick={() => onPlay(c.at)}
                  className="flex h-full min-h-[44px] w-full min-w-0 items-center gap-3 rounded-control border border-line px-3 py-2 text-left text-[13px] text-ink-soft transition-colors hover:bg-panel hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                >
                  <span className="w-[42px] shrink-0 rounded bg-primary-tint py-0.5 text-center text-[11px] font-semibold tabular-nums text-on-tint">
                    {clock(c.at)}
                  </span>
                  <span className="min-w-0">{c.label}</span>
                </button>
              </li>
            ))}
          </ul>
          </div>
        </div>
      </div>
    </section>
  );
}

/**
 * The player. `start` is null while closed. The iframe is created here, on
 * open, and never before: no YouTube request happens until the person asks.
 */
export function WalkthroughPlayer({ start, onClose }: { start: number | null; onClose: () => void }) {
  const open = start !== null;
  const params = new URLSearchParams({ autoplay: '1', rel: '0' });
  if (start) params.set('start', String(start));
  const src = `https://www.youtube-nocookie.com/embed/${WALKTHROUGH_VIDEO_ID}?${params.toString()}`;
  const watch = start ? `${WATCH_URL}&t=${start}s` : WATCH_URL;

  return (
    <Modal open={open} onClose={onClose} title={__('How to Speed Up Your Site with AI')} size="video">
      {/* 200px is YouTube's minimum player height, so the video never goes below it. */}
      <div className="relative aspect-video min-h-[200px] w-full bg-[#05070D]">
        {open && (
          <iframe
            src={src}
            title={__('xSpeed Cache walkthrough video')}
            className="absolute inset-0 h-full w-full border-0"
            allow="autoplay; fullscreen; encrypted-media; picture-in-picture"
            allowFullScreen
            // A no-referrer policy makes YouTube refuse the embed (Error 153).
            referrerPolicy="strict-origin-when-cross-origin"
          />
        )}
      </div>
      {/* After the iframe on purpose: Modal's Tab trap cycles between the first
          and last focusable nodes, so a link after the player is what lets a
          keyboard user Tab into it. */}
      <div className="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
        <span className="text-[12px] text-muted">
          {start ? `${__('Starts at')} ${clock(start)}` : __('Video hosted on YouTube')}
        </span>
        <a
          href={watch}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center gap-2 rounded-control border border-line-strong bg-paper px-3 py-1.5 text-[13px] font-medium text-ink-soft transition-colors hover:bg-panel hover:text-ink"
        >
          {__('Watch on YouTube')}
          <ExternalLink size={14} aria-hidden="true" />
        </a>
      </div>
    </Modal>
  );
}
