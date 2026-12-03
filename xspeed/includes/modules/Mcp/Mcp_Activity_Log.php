<?php
/**
 * Mcp_Activity_Log — audit trail of every MCP tool call.
 *
 * The site's whole AI story rests on the admin being able to answer
 * "what did the assistant actually do to my site?". Settings mutations
 * already land in the change log via Settings_Manager, but that only
 * covers writes to the schema — a purge, a benchmark, a preloader run,
 * or a read of the site's settings leaves no trace at all. This is the
 * record for all of them.
 *
 * Storage is an OPTION, not a transient, and deliberately so: an audit
 * trail that an object-cache flush can evaporate is not an audit trail.
 * Autoload is off (it's only read by the panel/REST/CLI) and the ring is
 * capped at MAX_ENTRIES so the row can't grow without bound.
 *
 * Entry shape:
 *   [ ts => int, tool => string, args => string, ok => bool,
 *     error => string, scope => 'read'|'write', channel => string ]
 *
 * `args` is a short human-readable summary, never the raw argument
 * array — tool arguments can carry long option blobs, and an audit row
 * needs to stay glanceable (and small). Values are truncated to
 * ARGS_MAX chars in total.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

final class Mcp_Activity_Log {

	public const OPTION      = 'xspeed_mcp_activity';
	public const MAX_ENTRIES = 200;
	public const ARGS_MAX    = 200;

	/** Placeholder written in place of a credential-looking value. */
	public const REDACTED = '[redacted]';

	/**
	 * Argument names whose VALUE must never reach the log.
	 *
	 * The audit trail is read in the dashboard, included in support
	 * snapshots, and lives in a database row that gets copied into
	 * staging and backups. A tool call that sets a Cloudflare API token
	 * or a license key would otherwise write that secret verbatim into
	 * all three. Matching is a case-insensitive substring test on the
	 * argument NAME, so `api_key`, `gtmetrix_api_key`, and `apiKey` all
	 * hit the same rule — the row still records that the key was set,
	 * just not what it was set to.
	 *
	 * @var string[]
	 */
	private const SECRET_KEY_HINTS = array(
		'token',
		'secret',
		'password',
		'passwd',
		'_pass',
		'api_key',
		'apikey',
		'access_key',
		'private_key',
		'license',
		'licence',
		'credential',
		'auth',
		'nonce',
		'signature',
		// A plugin install grant authorises one install; a package URL can
		// carry a licence key in its query string.
		'grant',
		'package',
	);

	/**
	 * True when an argument name looks like it carries a credential.
	 *
	 * Deliberately generous: a false positive costs one unreadable audit
	 * value, a false negative writes a live secret to the database.
	 */
	public static function is_secret_key( string $key ): bool {
		// An inline flag arrives as `--license-key`, an option as
		// `license_key`; both must hit the same rules.
		$needle = str_replace( '-', '_', ltrim( strtolower( $key ), '-' ) );

		// A bare `key` is almost always a credential in this catalog's
		// argument shapes, and so is a name that ends in one
		// (`license_key`). `cache_key_salt_enabled` ends in a setting name
		// and stays readable.
		if ( 'key' === $needle || '_key' === substr( $needle, -4 ) ) {
			return true;
		}

		foreach ( self::SECRET_KEY_HINTS as $hint ) {
			if ( false !== strpos( $needle, $hint ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hide the secrets inside free text: the value of a credential-looking
	 * flag (`--grant=<v>`, `--key <v>`, `license_key=<v>`) and the query
	 * string of any URL, which is where a package link carries its licence.
	 *
	 * run_command takes the whole command line as one string, so a caller
	 * can put `--grant=...` or `licences set-key --item=123 --key=ABC` there
	 * instead of in `options`. Matching by argument name alone never sees
	 * those values. A flag's value is the whole shell word, including quoted
	 * pieces joined to bare text and escaped quotes. A following flag is
	 * never taken as the value, so `--key --item=1` leaves `--item=1` alone.
	 *
	 * Run it before any truncation: a cut value can still hold most of a key.
	 *
	 * @param string $text Command line, positional argument or other free text.
	 */
	public static function redact_text( string $text ): string {
		return self::redact_with( $text, false );
	}

	/**
	 * redact_text() for a sentence that quotes a command line, such as a
	 * refusal or approval notice (Miu, #975 round 6).
	 *
	 * A message wraps the action in quotes and goes on after it, so the
	 * quote that closes `"xspeed … --key=[redacted]"` is not the start of
	 * the value. Here a value already masked is left as it is, a quoted
	 * piece with a space in it counts only where the value starts with it,
	 * and an unclosed quote ends at the next space instead of running to
	 * the end of the text. Only the credential word is replaced, and the
	 * explanation, approval id and instructions after it stay. Pass the
	 * message through Mcp_Activity_Log::scrub_values() first, so the exact
	 * values the call carried are gone whatever their form.
	 *
	 * @param string $text Message text.
	 */
	public static function redact_text_in_message( string $text ): string {
		return self::redact_with( $text, true );
	}

	/**
	 * Replace the query string of every URL in the text, which is where a
	 * package link carries its licence.
	 *
	 * @param string $text Free text.
	 * @return string|null Null when the pattern fails.
	 */
	private static function redact_url_queries( string $text ): ?string {
		return preg_replace(
			'~\b([a-z][a-z0-9+.\-]*://[^\s?#"\']*)\?[^\s#"\']*~i',
			'$1?' . self::REDACTED,
			$text
		);
	}

	/**
	 * The passes redact_text() and redact_text_in_message() share.
	 *
	 * @param string $text       Text to mask.
	 * @param bool   $in_message Whether the text is a message around the command.
	 */
	private static function redact_with( string $text, bool $in_message ): string {
		if ( '' === $text ) {
			return $text;
		}

		// A message keeps its links whole, since the owner has to follow the
		// wp-admin one it carries. A secret-named query parameter is still
		// masked by the `name=value` pass below.
		if ( ! $in_message ) {
			$text = self::redact_url_queries( $text );
		}

		// `--name=value` and `--name value`.
		if ( null !== $text && false !== strpos( $text, '-' ) ) {
			$text = preg_replace_callback(
				self::inline_pattern( $in_message ),
				static function ( array $m ): string {
					if ( isset( $m[2] ) && '=' === $m[2] ) {
						return $m[1] . '=' . self::REDACTED;
					}
					return $m[1] . $m[4] . self::REDACTED;
				},
				$text
			);
		}

		// `name=value` with no dashes, a query parameter included. In a
		// message a bare value stops at a quote, so the quote that closes
		// the action stays.
		if ( null !== $text ) {
			$text = preg_replace_callback(
				$in_message
					? '~(?<![\w\-.])([a-z][\w\-]*)(=)("[^"]*"|\'[^\']*\'|[^\s&"\']+)~i'
					: '~(?<![\w\-.])([a-z][\w\-]*)(=)("[^"]*"|\'[^\']*\'|[^\s&]+)~i',
				static function ( array $m ): string {
					return self::is_secret_key( $m[1] ) ? $m[1] . $m[2] . self::REDACTED : $m[0];
				},
				$text
			);
		}

		// A regex failure must not hand back the original secret.
		return null === $text ? self::REDACTED : $text;
	}

	/**
	 * Arguments with every secret replaced: values under a
	 * credential-looking key, the value after a credential-looking flag in
	 * a positional list (`['--grant', '<v>']`), and secrets inside strings
	 * (see redact_text()). Keys and shape are kept so the reader still sees
	 * what was sent.
	 *
	 * @param mixed $value Decoded argument, or the whole argument array.
	 * @return mixed
	 */
	public static function redact( $value ) {
		if ( is_string( $value ) ) {
			return self::redact_text( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$hide_next = false;
		foreach ( $value as $key => $item ) {
			if ( $hide_next ) {
				$hide_next = false;
				if ( is_scalar( $item ) ) {
					$value[ $key ] = self::REDACTED;
					continue;
				}
			}
			if ( is_string( $key ) && self::is_secret_key( $key ) ) {
				$value[ $key ] = self::REDACTED;
				continue;
			}
			if ( is_int( $key ) && is_string( $item ) && 1 === preg_match( '~^--?[a-z][\w\-]*$~i', $item ) && self::is_secret_key( $item ) ) {
				$hide_next = true;
				continue;
			}
			$value[ $key ] = self::redact( $item );
		}

		return $value;
	}

	/**
	 * Hints that mark a CLI flag NAME as carrying a credential, on top of
	 * SECRET_KEY_HINTS. `pass` covers `--pass`, `--password`, `--passwd`;
	 * `licence` is the spelling the licences commands use.
	 *
	 * @var string[]
	 */
	private const SECRET_FLAG_HINTS = array( 'key', 'licence', 'pass' );

	/**
	 * The pattern redact_text() and secret_values() share: a
	 * credential-looking flag (group 1) and its value, either `=` (group 2)
	 * plus the value (group 3), or whitespace (group 4) plus the value
	 * (group 5). With $in_message, the narrower value
	 * redact_text_in_message() describes.
	 *
	 * @param bool $in_message Whether the text is a message around the command.
	 */
	private static function inline_pattern( bool $in_message = false ): string {
		static $patterns = array();
		if ( ! isset( $patterns[ $in_message ? 1 : 0 ] ) ) {
			$hints = array_unique( array_merge( self::SECRET_KEY_HINTS, self::SECRET_FLAG_HINTS ) );
			$hints = array_map(
				static function ( string $hint ): string {
					return preg_quote( $hint, '/' );
				},
				$hints
			);
			$flag  = '(?<![\w-])(--?[\w-]*(?:' . implode( '|', $hints ) . ')[\w-]*)';
			if ( $in_message ) {
				// The mask on its own, not followed by more of the word.
				$masked = preg_quote( self::REDACTED, '/' ) . '(?![\w-])';
				// A closed quote, spaces allowed, only where the value starts.
				$lead = '(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|["\'][^\s"\']*)';
				// Later pieces never cross a space.
				$piece = '(?:"(?:[^"\s\\\\]|\\\\.)*"|\'[^\'\s]*\'|\\\\.|[^\s"\'\\\\]+)';
				$value = '(?:' . $masked . '|' . $lead . $piece . '*|' . $piece . '+)';

				$patterns[1] = '/' . $flag . '(?:(=)(' . $value . '?)|(\s+)(?!-)(' . $value . '))/i';
			} else {
				// One shell word: quoted and bare pieces joined with no space
				// between them, so `"a"SECRET` and `a\"SECRET` go whole (Miu,
				// #975 round 2). An unclosed quote runs to the end of the text.
				$word = '(?:"(?:[^"\\\\]|\\\\.)*"?|\'[^\']*\'?|\\\\.|[^\s"\'\\\\]+)';

				$patterns[0] = '/' . $flag . '(?:(=)(' . $word . '*)|(\s+)(?!-)(' . $word . '+))/i';
			}
		}
		return $patterns[ $in_message ? 1 : 0 ];
	}

	/**
	 * Shortest value scrub_values() replaces. A shorter one would blank
	 * ordinary words out of a reply, and no real credential is that short;
	 * redact_text() still masks it where it follows its flag.
	 */
	private const SCRUB_MIN = 6;

	/**
	 * Every credential value a call carried, so a reply that echoes one
	 * back, whole or as a bare word, can be scrubbed (#975).
	 *
	 * Two sources: the value of each credential-looking flag inside any
	 * string (`--key=ABC` in a run_command line), as written and with its
	 * quotes and escapes removed, and the value under each credential-looking
	 * argument name. A bare `key` is left out of the second: the objcache
	 * commands use it for a setting name, and Licence_Registry already
	 * scrubs a licence key passed that way out of what it sends back.
	 *
	 * @param mixed $args Decoded tool arguments, or any part of them.
	 * @return string[] Longest first, each at least SCRUB_MIN long.
	 */
	public static function secret_values( $args ): array {
		$found = array();
		$walk  = static function ( $value, string $name ) use ( &$walk, &$found ): void {
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $item ) {
					$walk( $item, is_string( $key ) ? $key : $name );
				}
				// Positional args are one command line split into words, so
				// `["--key", "ABC"]` is the flag and its value.
				$words = array_filter( $value, 'is_string' );
				if ( count( $words ) > 1 && array_values( $value ) === $value ) {
					$walk( implode( ' ', $words ), '' );
				}
				return;
			}
			if ( ! is_string( $value ) ) {
				return;
			}
			if ( '' !== $name && 'key' !== strtolower( $name ) && self::is_secret_key( $name ) ) {
				$found[] = $value;
			}
			if ( false === strpos( $value, '-' ) || ! preg_match_all( self::inline_pattern(), $value, $matches, PREG_SET_ORDER ) ) {
				return;
			}
			foreach ( $matches as $m ) {
				$raw = isset( $m[2] ) && '=' === $m[2] ? (string) $m[3] : (string) ( $m[5] ?? '' );
				$found[] = $raw;
				// The same word as a shell reads it, and its space-separated
				// pieces, since the bridge splits a command line on spaces.
				$bare    = (string) preg_replace( '/\\\\(.)/s', '$1', str_replace( array( '"', "'" ), '', $raw ) );
				$found[] = $bare;
				foreach ( preg_split( '/\s+/', $raw ) ?: array() as $piece ) {
					$found[] = $piece;
				}
			}
		};
		$walk( $args, '' );

		$found = array_values(
			array_unique(
				array_filter(
					array_map( 'trim', $found ),
					static function ( string $value ): bool {
						return strlen( $value ) >= self::SCRUB_MIN;
					}
				)
			)
		);
		usort(
			$found,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return $found;
	}

	/**
	 * $secrets plus every secret the site stores, longest first, for a reply
	 * about to leave through MCP. A backstop: the output paths mask secrets
	 * themselves, and a stored password the object-cache snippet printed in
	 * full went out because nothing checked the reply. (#1065)
	 *
	 * @param string[] $secrets From secret_values().
	 * @return string[]
	 */
	public static function with_stored_secrets( array $secrets ): array {
		if ( ! class_exists( '\\XSpeed\\Settings_Manager' ) || ! class_exists( '\\XSpeed\\Module_Registry' ) ) {
			return $secrets;
		}
		try {
			$stored = \XSpeed\Settings_Manager::stored_secret_values( self::SCRUB_MIN );
		} catch ( \Throwable $e ) {
			return $secrets;
		}
		$all = array_values( array_unique( array_merge( $secrets, $stored ) ) );
		usort(
			$all,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return $all;
	}

	/**
	 * Replace each of $secrets, in any letter case, everywhere in $data:
	 * a string, or every string inside an array (#975).
	 *
	 * @param mixed    $data    Reply, message or payload.
	 * @param string[] $secrets From secret_values().
	 * @return mixed $data with the values replaced.
	 */
	public static function scrub_values( $data, array $secrets ) {
		if ( empty( $secrets ) ) {
			return $data;
		}
		if ( is_string( $data ) ) {
			return str_ireplace( $secrets, self::REDACTED, $data );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = self::scrub_values( $value, $secrets );
			}
		}
		return $data;
	}

	/**
	 * Condense a decoded argument array into one short, readable line.
	 *
	 * Pure — no WP, no I/O — so the truncation contract is unit-testable.
	 * Scalars render as `key=value`; arrays/objects collapse to a shape
	 * hint (`key=[3 items]`) because an audit row should say that a list
	 * was passed, not reproduce it. Values under a credential-looking key
	 * render as `key=[redacted]` — see SECRET_KEY_HINTS. A credential flag
	 * inside a string value has its value redacted by redact_text().
	 *
	 * @param array<string,mixed> $args Decoded tool arguments.
	 */
	public static function summarize_args( array $args ): string {
		if ( empty( $args ) ) {
			return '';
		}

		$parts = array();
		foreach ( $args as $key => $value ) {
			$key = (string) $key;

			if ( self::is_secret_key( $key ) ) {
				// Redact before any type branch. Arrays already collapse
				// to a count and leak nothing, but a secret under a
				// scalar key would otherwise be written verbatim.
				$rendered = self::REDACTED;
			} elseif ( is_bool( $value ) ) {
				$rendered = $value ? 'true' : 'false';
			} elseif ( is_scalar( $value ) || null === $value ) {
				// Redact before truncating, so a cut can't leave half a secret.
				$rendered = self::redact_text( (string) $value );
				if ( strlen( $rendered ) > 60 ) {
					$rendered = substr( $rendered, 0, 57 ) . '...';
				}
			} elseif ( is_array( $value ) ) {
				$count    = count( $value );
				$rendered = sprintf( '[%d item%s]', $count, 1 === $count ? '' : 's' );
			} else {
				$rendered = '{object}';
			}

			$parts[] = $key . '=' . $rendered;
		}

		$summary = implode( ' ', $parts );

		return strlen( $summary ) > self::ARGS_MAX
			? substr( $summary, 0, self::ARGS_MAX - 3 ) . '...'
			: $summary;
	}

	/**
	 * Append one call to the ring. Never throws — an audit write must not
	 * be able to fail the tool call it is describing.
	 *
	 * @param array<string,mixed> $args    Decoded tool arguments.
	 * @param string              $error   Error message when the call failed.
	 * @param string              $scope   'read' or 'write'.
	 * @param string              $channel Transport that carried the call.
	 */
	public static function record(
		string $tool,
		array $args,
		bool $ok,
		string $error = '',
		string $scope = 'write',
		string $channel = 'mcp'
	): void {
		try {
			$entries = self::entries();

			array_unshift(
				$entries,
				array(
					'ts'      => time(),
					// An unknown tool's name is whatever the caller sent.
					'tool'    => sanitize_key( self::redact_text( (string) self::scrub_values( $tool, self::secret_values( $args ) ) ) ),
					'args'    => self::summarize_args( $args ),
					'ok'      => $ok,
					// An "Unknown command" refusal echoes the command line back.
					// A refusal can echo a credential the call carried, as a
					// flag or as a bare word (#975).
					// No one follows a link from the log, so URL queries go too.
					'error'   => $ok ? '' : substr( (string) self::redact_url_queries( self::redact_text_in_message( (string) self::scrub_values( $error, self::secret_values( $args ) ) ) ), 0, 200 ),
					'scope'   => 'read' === $scope ? 'read' : 'write',
					'channel' => sanitize_key( $channel ),
				)
			);

			if ( count( $entries ) > self::MAX_ENTRIES ) {
				$entries = array_slice( $entries, 0, self::MAX_ENTRIES );
			}

			update_option( self::OPTION, $entries, false );
		} catch ( \Throwable $e ) {
			// An audit-trail failure must never surface as a tool failure.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'xSpeed MCP activity log write failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-gated diagnostic.
			}
		}
	}

	/**
	 * Newest-first entries. Defensive shape coercion so a hand-edited or
	 * partially-written option can never break the panel.
	 *
	 * @param int $limit Max entries to return; 0 means all.
	 * @return array<int,array{ts:int,tool:string,args:string,ok:bool,error:string,scope:string,channel:string}>
	 */
	public static function entries( int $limit = 0 ): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['ts'], $entry['tool'] ) ) {
				continue;
			}
			$out[] = array(
				'ts'      => (int) $entry['ts'],
				'tool'    => (string) $entry['tool'],
				'args'    => isset( $entry['args'] ) ? (string) $entry['args'] : '',
				'ok'      => ! empty( $entry['ok'] ),
				'error'   => isset( $entry['error'] ) ? (string) $entry['error'] : '',
				'scope'   => isset( $entry['scope'] ) && 'read' === $entry['scope'] ? 'read' : 'write',
				'channel' => isset( $entry['channel'] ) ? (string) $entry['channel'] : 'mcp',
			);
		}

		if ( $limit > 0 && count( $out ) > $limit ) {
			$out = array_slice( $out, 0, $limit );
		}

		return $out;
	}

	/**
	 * Roll-up for the panel header: total calls, failures, last call time,
	 * and the most-used tool. Computed from the ring rather than stored,
	 * so it can never disagree with the rows shown underneath it.
	 *
	 * @return array{total:int,failed:int,last_ts:int,top_tool:string}
	 */
	public static function summary(): array {
		$entries = self::entries();

		$failed = 0;
		$counts = array();
		foreach ( $entries as $entry ) {
			if ( ! $entry['ok'] ) {
				++$failed;
			}
			$tool            = $entry['tool'];
			$counts[ $tool ] = isset( $counts[ $tool ] ) ? $counts[ $tool ] + 1 : 1;
		}

		$top_tool = '';
		if ( ! empty( $counts ) ) {
			arsort( $counts );
			$top_tool = (string) array_key_first( $counts );
		}

		return array(
			'total'    => count( $entries ),
			'failed'   => $failed,
			'last_ts'  => empty( $entries ) ? 0 : $entries[0]['ts'],
			'top_tool' => $top_tool,
		);
	}

	/**
	 * Wipe the audit trail.
	 *
	 * Refused while an MCP tool call is being dispatched. The whole point
	 * of the trail is to answer "what did the assistant do to my site?",
	 * and `run_command("mcp activity", …, {"clear": true})` let the
	 * assistant answer that question with a blank page — an audit log the
	 * audited party can erase is not one. Clearing stays available to a
	 * human from the dashboard button and from real WP-CLI, neither of
	 * which runs inside a dispatch.
	 *
	 * @return bool True when the log was cleared, false when refused.
	 */
	public static function clear(): bool {
		if ( Mcp_Tools::in_dispatch() ) {
			self::record(
				'mcp_activity_clear',
				array(),
				false,
				'Refused: the audit trail cannot be cleared from an MCP tool call.',
				'write',
				'mcp'
			);
			return false;
		}

		delete_option( self::OPTION );
		return true;
	}
}
