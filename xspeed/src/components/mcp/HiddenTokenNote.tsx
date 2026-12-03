import { ShieldCheck } from 'lucide-react';
import { __ } from '../../i18n';

/**
 * Shown in place of a connection recipe or token when the token belongs to
 * someone this viewer may not act as: on multisite, a network
 * administrator's token seen by a site administrator
 * (`Mcp_Pairing::may_hold()`). The fields arrive empty, so a Copy there
 * would write nothing; this says why and what to do instead.
 */
export function HiddenTokenNote() {
  return (
    <div
      role="note"
      className="flex items-start gap-2 rounded-md border border-line bg-panel px-3 py-2 text-[12px] text-muted"
    >
      <ShieldCheck size={14} className="mt-0.5 shrink-0 text-primary" aria-hidden="true" />
      <span>
        {__(
          'This connection belongs to the network administrator, so its token is hidden. Ask them for it, or press Rotate in the MCP panel to connect with a token of your own. Rotating disconnects every app that uses their token.',
        )}
      </span>
    </div>
  );
}
