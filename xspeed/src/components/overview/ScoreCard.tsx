import { useEffect, useState } from 'react';
import { Monitor, Smartphone, ArrowRight } from 'lucide-react';
import { __ } from '../../i18n';
import { api } from '../../api/client';
import { ScoreRing } from '../ScoreRing';
import { relativeTime } from './format';

/**
 * Performance score for the Overview hero (DESIGN.md §24.31).
 *
 * Read-only by construction: it reads the score the site has already
 * recorded and NEVER starts a scan. A scan is an external call that takes
 * up to two minutes, so it stays an explicit action on the Score panel;
 * this card links there rather than owning it.
 *
 * The xSpeed Scan is the only source (#878). It measures mobile AND desktop
 * on every run, so both sides of the toggle come from one report. A site
 * that has never scanned shows the empty state: a PageSpeed / GTmetrix run
 * still sitting in the Score history is not a grade, and showing it here
 * graded the site with a tool the dashboard no longer offers.
 */

/**
 * The scan's own Lighthouse pair, narrowed to what this card reads.
 */
interface ScanStatusResponse {
  latest?: {
    measured?: {
      lighthouse?: number | null;
      lighthouse_desktop?: number | null;
      lighthouse_mobile?: number | null;
    } | null;
    ts?: number;
  } | null;
  /** 'unreadable': a report was stored but could not be read back (#468). */
  stored?: 'none' | 'ok' | 'unreadable';
}

type Strategy = 'desktop' | 'mobile';

/** A score older than this is shown, but flagged as no longer current. */
const STALE_AFTER_DAYS = 30;

function StrategyToggle({
  value,
  onChange,
}: {
  value: Strategy;
  onChange: (s: Strategy) => void;
}) {
  const opts: Array<{ id: Strategy; label: string; Icon: typeof Monitor }> = [
    { id: 'desktop', label: __('Desktop'), Icon: Monitor },
    { id: 'mobile', label: __('Mobile'), Icon: Smartphone },
  ];

  return (
    <div
      className="inline-flex rounded-control border border-line p-0.5"
      role="group"
      aria-label={__('Score strategy')}
    >
      {opts.map(({ id, label, Icon }) => {
        const active = value === id;
        return (
          <button
            key={id}
            type="button"
            onClick={() => onChange(id)}
            aria-pressed={active}
            // Icon-only: the hero slot is tight, and the selected strategy is
            // already named in the detail line under the ring. The label lives
            // on as the accessible name and the tooltip.
            aria-label={label}
            title={label}
            // Without labels the only "which one is on?" cue is this chip, so
            // it carries the primary tint rather than a near-invisible paper
            // swap: at 13px an icon two shades of grey apart reads as neither.
            className={`inline-flex items-center justify-center rounded-[5px] p-1 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary ${
              active
                ? 'bg-primary-tint text-primary'
                : 'text-faint hover:text-ink-soft'
            }`}
          >
            <Icon size={13} aria-hidden="true" />
          </button>
        );
      })}
    </div>
  );
}

export function ScoreCard({ onOpenScore }: { onOpenScore: () => void }) {
  // undefined while loading; null once the site has answered with no scan.
  const [scan, setScan] = useState<ScanStatusResponse['latest'] | null | undefined>(undefined);
  const [scanLost, setScanLost] = useState(false);
  // Desktop leads: it is the default the product wants people to read first.
  const [strategy, setStrategy] = useState<Strategy>('desktop');

  useEffect(() => {
    let live = true;
    api
      .request<ScanStatusResponse>('/score/scan-status')
      .then((d) => {
        if (!live) return;
        setScan(d.latest ?? null);
        setScanLost(d.stored === 'unreadable');
      })
      // The module can be off, or the route can 403: an empty card, not an
      // error state.
      .catch(() => live && setScan(null));
    return () => {
      live = false;
    };
  }, []);

  /*
   * Both sides read their OWN device's field. `measured.lighthouse` is the
   * graded run, which is desktop on a default scan, so using it for the
   * mobile side reported desktop as mobile. The scan's rubric grade is a
   * different scale and is deliberately not read here.
   */
  const score =
    (strategy === 'desktop'
      ? scan?.measured?.lighthouse_desktop
      : scan?.measured?.lighthouse_mobile) ?? null;
  const scoreTs = score === null ? null : scan?.ts ?? null;
  const loading = scan === undefined;
  const hasScan = !!scan;
  const stale = scoreTs !== null && Date.now() / 1000 - scoreTs > STALE_AFTER_DAYS * 86400;

  // The quiet supporting line: which strategy and how old. Dot-separated
  // facts rather than a sentence.
  const meta = (() => {
    if (loading) return __('Loading…');
    if (score === null && scanLost) return __('Last report unreadable');
    if (score === null) return hasScan ? __('Not measured on this device') : __('Never scanned');
    const age = scoreTs === null ? '' : ` · ${relativeTime(scoreTs)}`;
    return `${strategy === 'desktop' ? __('desktop') : __('mobile')}${age}`;
  })();

  // The bar's target. A score is "good" at 90 in Lighthouse's own banding, so
  // that is the goalpost the bar measures against rather than a bare 100 —
  // filling a bar to 82/100 implies 18 points of work when the real gap is 8.
  const GOOD = 90;
  const pct = score === null ? 0 : Math.min(100, (score / GOOD) * 100);

  const headline = (() => {
    if (loading) return __('Checking your score');
    if (score === null) return __('No score yet');
    if (score >= GOOD) return __('Your site is fast');
    return __('Room to go faster');
  })();

  const subline = (() => {
    if (loading) return __('Reading your latest result.');
    if (score === null && scanLost) return __('The last report could not be read back from the database. Run the scan again.');
    if (score === null && !hasScan) return __('Run an xSpeed Scan to grade this site.');
    if (score === null) return __('Your latest xSpeed Scan did not measure this device.');
    if (stale) return __('Over a month old — may not reflect the site now.');
    return __('Lighthouse performance, from your latest xSpeed Scan.');
  })();

  return (
    <div className="mt-auto flex items-center gap-5">
      {/* Ring leads, at display size with its own caption — the score is the
          headline number of this card, not an ornament beside the text. */}
      <div className="flex flex-col items-center gap-1 shrink-0">
        <ScoreRing
          score={loading ? null : score}
          size={72}
          thickness={3.5}
          label={
            score === null
              ? __('No performance score measured yet')
              : `${__('Performance score')}: ${score} ${__('out of 100')}`
          }
        />
        <span className="text-[10px] font-medium uppercase tracking-wide text-muted">
          {__('Score')}
        </span>
      </div>

      <div className="min-w-0 flex-1">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0">
            <p className="font-display text-[15px] font-semibold text-ink leading-snug">
              {headline}
            </p>
            <p className="mt-0.5 text-[12px] text-ink-soft leading-snug">{subline}</p>
          </div>
          <StrategyToggle value={strategy} onChange={setStrategy} />
        </div>

        {/* The bar is always present, with its content adapting — a slot that
            appears and disappears with the data makes the card jump height
            between the two toggle sides, and the empty rail still reads as
            "there is a scale here, you are not on it yet". */}
        <div
          className="mt-2.5 h-1.5 rounded-pill bg-panel overflow-hidden"
          role="progressbar"
          aria-valuenow={score ?? undefined}
          aria-valuemin={0}
          aria-valuemax={100}
          aria-label={__('Performance score')}
        >
          {/* Brand, not a second colour band. The ring beside it already
              carries Lighthouse's 90/50 verdict (DESIGN.md §24.31), so
              repeating it here spent the card's only brand surface saying
              something the reader has just been told. The bar's job is
              PROGRESS toward the 90 goalpost -- a length, not a judgement --
              and the `good 90+` label below still names the target. */}
          {score !== null && (
            <div
              className="h-full rounded-pill bg-primary"
              style={{ width: `${pct}%` }}
            />
          )}
        </div>
        <div className="mt-1 flex items-center justify-between text-[11px]">
          <span className="text-muted">
            {__('now')}{' '}
            <span className="font-semibold text-ink tabular-nums">
              {score === null ? '—' : score}
            </span>
          </span>
          <span className="text-muted">
            {__('good')} <span className="font-semibold text-success">{GOOD}+</span>
          </span>
        </div>

        {/* Meta line — the supporting facts, deliberately quiet. */}
        <div className="mt-1.5 flex items-center gap-2 text-[11px] text-muted">
          <span className="truncate">{meta}</span>
          {!loading && (
            <button
              type="button"
              onClick={onOpenScore}
              className="shrink-0 ml-auto inline-flex items-center gap-1 font-medium text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary rounded-sm"
            >
              {/* Keyed on the score actually SHOWN on this side. */}
              {score === null ? __('Run a scan') : __('View details')}
              <ArrowRight size={11} aria-hidden="true" />
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
