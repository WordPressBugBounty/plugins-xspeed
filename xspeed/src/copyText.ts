/**
 * The one clipboard write every Copy control goes through.
 *
 * Resolves true only when non-empty text reached the clipboard, so a caller
 * can show "Copied" on that and nothing else. An empty value is refused
 * without touching the clipboard: a panel whose credential is withheld from
 * this viewer (a network administrator's MCP token, seen by a site
 * administrator) used to write zero bytes and still say "Copied", which
 * leaves the user pasting nothing.
 */
export async function copyText(value: string | null | undefined): Promise<boolean> {
  if (typeof value !== 'string' || value.trim() === '') return false;
  try {
    await navigator.clipboard.writeText(value);
    return true;
  } catch {
    // Older browsers and non-secure contexts reject the API.
    return false;
  }
}

/** Whether a value is worth offering a Copy control for. */
export function canCopy(value: string | null | undefined): boolean {
  return typeof value === 'string' && value.trim() !== '';
}
