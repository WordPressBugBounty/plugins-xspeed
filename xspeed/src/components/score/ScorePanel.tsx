import { ScanCard } from './ScanCard';
import type { PanelProps } from '../customPanels';

/**
 * Health & insights → xSpeed Scan.
 *
 * The page shows xSpeed Scan and nothing else (#878). It used to carry a
 * second "Speed test" tab that ran PageSpeed Insights or GTmetrix with a
 * provider picker and API key fields; the dashboard no longer advertises
 * third-party test tools. The runner behind it (`/score/run`, `wp xspeed
 * score`, the MCP speed tools) is unchanged, and its settings are hidden
 * schema fields, so stored keys and history survive.
 *
 * Old `#score/test` and `#score/settings` links land here, because the
 * panel ignores the sub-tab.
 */
export function ScorePanel(_props: PanelProps) {
  return <ScanCard />;
}
