import { __ } from '../i18n';
import { isOutcomeUnknown } from './inflightSaves';

/**
 * What a failed settings save says. A save that got no answer may still have
 * been stored, and "Save failed" told the user to redo a change the server
 * already held (xspeed-pro#452).
 */
export function saveFailureMessage(e: unknown): string {
  if (isOutcomeUnknown(e)) return unknownSaveMessage();
  return e instanceof Error ? e.message : __('Save failed');
}

function unknownSaveMessage(): string {
  return __('No answer came back, so this change may not have been saved. Reload the page to check.');
}

/**
 * Whether a save error, or the message a panel keeps for it, says the
 * outcome is not known. The save toast said "your change was not saved"
 * under a panel line that said it may have been (#452).
 */
export function isUnknownSaveFailure(error: unknown): boolean {
  return isOutcomeUnknown(error) || (typeof error === 'string' && error === unknownSaveMessage());
}
