import { useSyncExternalStore, type ComponentType } from 'react';
import { StatusItemBoundary } from './statusItems';

/**
 * Add-on cards inside a Free panel (DESIGN.md §24.60).
 *
 * An add-on registers a component through
 * `window.XSpeedPro.registerPanelCard(host, id, Component)`, and the host
 * panel draws every card registered for its slug below its own content. The
 * add-on decides what the card says; Free names no add-on. Same id replaces,
 * and a card that throws is hidden on its own, as with status items.
 *
 * Each card receives `hostState`: 'on' while the host feature is running,
 * 'off' while it is not. A card whose feature needs the host can then say
 * so in one line instead of explaining each part. A card that ignores the
 * prop renders as before.
 */
export interface PanelCardProps {
  hostState?: 'on' | 'off';
}
export type PanelCardComponent = ComponentType<PanelCardProps>;

interface PanelCard {
  key: string;
  Component: PanelCardComponent;
}

const REGISTRY = new Map<string, Map<string, PanelCard>>();
const CHANGE_EVENT = 'xspeed:panel-cards-changed';
const EMPTY: readonly PanelCard[] = [];
// One stable array per host until it changes, as useSyncExternalStore needs.
const snapshots = new Map<string, readonly PanelCard[]>();
let generation = 0;

export function registerPanelCard(host: string, id: string, component: PanelCardComponent): void {
  if (!host || !id || !component) return;
  const cards = REGISTRY.get(host) ?? new Map<string, PanelCard>();
  generation += 1;
  cards.set(id, { key: `${id}:${generation}`, Component: component });
  REGISTRY.set(host, cards);
  snapshots.set(host, Array.from(cards.values()));
  window.dispatchEvent(new CustomEvent(CHANGE_EVENT, { detail: { host, id } }));
}

function subscribe(onChange: () => void): () => void {
  window.addEventListener(CHANGE_EVENT, onChange);
  return () => window.removeEventListener(CHANGE_EVENT, onChange);
}

/** Every card registered for `host`, drawn in registration order. */
export function PanelCards({ host, state }: { host: string; state?: 'on' | 'off' }) {
  const get = () => snapshots.get(host) ?? EMPTY;
  const cards = useSyncExternalStore(subscribe, get, get);
  return (
    <>
      {cards.map(({ key, Component }) => (
        <StatusItemBoundary key={key} id={`${host}/${key}`}>
          <Component hostState={state} />
        </StatusItemBoundary>
      ))}
    </>
  );
}
