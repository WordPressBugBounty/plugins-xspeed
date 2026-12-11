import { useEffect } from 'react';
import { HealthCard } from './HealthCard';
import { HealthHero } from './HealthHero';
import { Tabs, TabPanels, type TabItem } from '../Tabs';
import { ProSlot } from '../../upsell/ProSlot';
import { ProTabBody } from '../../upsell/ProTabBody';
import { useTier } from '../../upsell/useTier';
import type { PanelProps } from '../customPanels';

/**
 * Health host page (FBS-83633 restructure).
 *
 * One page for the data xSpeed has about the site:
 *
 *   - a Recommendations action card at the top (config scan → apply)
 *   - two tabs, one per data source:
 *       Overview — xSpeed cache diagnostics (Free) + Analytics trends (Pro)
 *       Visitors — RUM beacon, real-user metrics and the Core Web Vitals
 *                  health read built on them (Pro)
 *
 * There is no PageSpeed tab any more (#878): the dashboard shows only
 * xSpeed Scan for site grading, under Health & insights → xSpeed Scan.
 * Performance Health moved to Visitors, because it reads RUM, not PageSpeed.
 *
 * Each Pro sub-part is a ProSlot: the real Pro panel when licensed, a
 * LockedSection teaser otherwise. The tab bar binds to the compound URL
 * hash (#health/<tab>) so a tab is deep-linkable; an old #health/pagespeed
 * link falls back to the default tab.
 */

const TAB_ITEMS: TabItem[] = [
  // "Overview" not "Cache" — a "Cache" tab under Health collides with the
  // Cache sidebar page. These tabs are conceptual groupings of several
  // modules (each searchable by its own label), so they stay curated.
  { key: 'cache', label: 'Overview' },
  { key: 'visitors', label: 'Visitors', locked: true },
];
const DEFAULT_TAB = 'cache';

export function HealthPanel({ module, onSaved, subtab, onSubtabChange, getModule }: PanelProps) {
  const tier = useTier();
  const isPro = tier === 'pro' || tier === 'trial';

  // Pro unlocks the Visitors tab (real panels, not teasers).
  const items = TAB_ITEMS.map((t) => ({
    ...t,
    locked: t.locked && !isPro,
  }));
  const valid = new Set(items.map((t) => t.key));

  // Active tab from the compound hash, clamped to a visible key so a stale
  // or hand-typed #health/xyz (including the retired #health/pagespeed)
  // falls back to the default rather than a blank body.
  const active = subtab && valid.has(subtab) ? subtab : DEFAULT_TAB;

  // Normalize an out-of-range hash back to the default once, so the URL
  // and the rendered tab agree (and back/forward stays sane).
  useEffect(() => {
    if (subtab && subtab !== active) onSubtabChange?.(DEFAULT_TAB);
  }, [subtab, active, onSubtabChange]);

  return (
    <div className="space-y-5">
      {/* Redesign v2 — hit-ratio ring + key metrics (incl. cache coverage). */}
      <HealthHero getModule={getModule} />

      {/* Recommendations — an action surface (scan config, one-click
          apply), so it's a card at the top, not a tab. */}
      <ProSlot panel="RecommendationsPanel" slug="recommendations" getModule={getModule} onSaved={onSaved} />

      <Tabs items={items} value={active} onChange={(k) => onSubtabChange?.(k)} idBase="health" />

      <TabPanels active={active} idBase="health">
        {active === 'cache' && (
          <div className="space-y-5">
            {/* xSpeed's own cache diagnostics — Free. */}
            <HealthCard module={module} />
            {/* Analytics trend charts read the same cache data — Pro. */}
            <ProSlot panel="AnalyticsPanel" slug="analytics" getModule={getModule} onSaved={onSaved} />
          </div>
        )}

        {active === 'visitors' && (
          <ProTabBody demo="health-visitors">
            <div className="space-y-5">
              {/* RUM beacon config + per-metric real-user summary — Pro. */}
              <ProSlot panel="RumPanel" slug="rum" getModule={getModule} onSaved={onSaved} />
              {/* CWV composite health + AI anomaly read, from the same RUM data — Pro. */}
              <ProSlot panel="PerformanceHealthPanel" slug="performance-health" getModule={getModule} onSaved={onSaved} />
            </div>
          </ProTabBody>
        )}

      </TabPanels>
    </div>
  );
}
