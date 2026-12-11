<?php
/**
 * Compat_Rules — compatibility rules delivered as a signed file, so a fix
 * for a script that breaks under Defer JS or Delay JS reaches sites
 * without a plugin release (#1048).
 *
 * The built-in rules (Minify_Filters' floors, Delay_Compat's theme list)
 * always apply. A downloaded file can only ADD to them: every rule it
 * carries ends in "leave this script alone", and nothing here can lift a
 * built-in floor or turn a feature on. A file is used only when its Ed25519
 * signature checks out against a key pinned in this class, its format is
 * one this code knows, and its version is not older than the newest one
 * this site has accepted. Anything else is ignored, and the last verified
 * file (or the built-in rules alone) keeps working.
 *
 * Downloading is opt-in (the `compat-rules` module's `remote_rules`
 * setting, off by default): with it off this class makes no HTTP request.
 * The file format is in docs/guides/compat-rules.md.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Compat_Rules {

	/** Where the accepted rules and the last check live. Autoloaded: read on front-end pages. */
	public const OPTION = 'xspeed_compat_rules';

	/** Weekly refresh, and the one-off refresh after an update. */
	public const CRON_HOOK = 'xspeed_compat_rules_refresh';

	/** Settings slug of the module that owns the opt-in. */
	public const MODULE = 'compat-rules';

	/**
	 * Where the signed file is published. Filter `xspeed_compat_rules_url`
	 * points a site somewhere else (a mirror, a staging list).
	 */
	public const DEFAULT_URL = 'https://app.xspeedcache.com/compat-rules/v1/rules.json';

	/** The only file format this code reads. A higher one needs a newer plugin. */
	public const FORMAT = 1;

	/** Largest file accepted, in bytes. The real list is a few KB. */
	public const MAX_BYTES = 262144;

	/**
	 * Highest version a file may carry. The Hub raises it by one per
	 * publication, and a site refuses anything lower than the highest it has
	 * accepted, even after downloads are turned off and on. A huge version
	 * signed by mistake would therefore block every later normal file on
	 * every site, so it is refused before it can become that floor.
	 */
	public const MAX_VERSION = 1000000;

	/** Most script tokens one file may add. */
	public const MAX_JS_TOKENS = 500;

	/**
	 * Public keys that may sign the file, by key id (first 16 hex characters
	 * of the key's SHA-256). Two ids may live here during a key rotation.
	 * `XSPEED_COMPAT_RULES_PUBLIC_KEY` in wp-config.php adds one more, for a
	 * self-hosted list; a plugin filter cannot, so a plugin that can only
	 * reach options or filters cannot swap the trust root.
	 */
	private const PINNED_KEYS = array(
		'7c5cc1949e1e9479' => 'fSrGuOhgKdW1fitr254dZ5tZ3AV28yK0sgpt7qMQ99Q=',
	);

	/**
	 * Per-request memo of the rules in force. Null = not read yet.
	 *
	 * @var array{js_exclude:string[],theme_live_handles:array<string,string[]>}|null
	 */
	private static $active = null;

	/** Clear the per-request memo (tests, and after a refresh). */
	public static function reset(): void {
		self::$active = null;
	}

	/** Whether the site owner turned downloading on. */
	public static function enabled(): bool {
		$opts = Settings_Manager::get( self::MODULE );
		return ! empty( $opts['remote_rules'] );
	}

	/**
	 * Script handles or URL substrings that are never deferred or delayed,
	 * from the accepted file. Empty when downloading is off.
	 *
	 * @return string[]
	 */
	public static function js_exclusions(): array {
		return self::active()['js_exclude'];
	}

	/**
	 * Script handles the given theme (template slug) needs live under Delay
	 * JS, from the accepted file.
	 *
	 * @param string $template Template slug (get_template()).
	 * @return string[]
	 */
	public static function theme_live_handles( string $template ): array {
		return self::active()['theme_live_handles'][ $template ] ?? array();
	}

	/**
	 * @return array{js_exclude:string[],theme_live_handles:array<string,string[]>}
	 */
	private static function active(): array {
		if ( null !== self::$active ) {
			return self::$active;
		}
		$empty = array(
			'js_exclude'         => array(),
			'theme_live_handles' => array(),
		);
		if ( ! function_exists( 'get_option' ) || ! self::enabled() ) {
			self::$active = $empty;
			return self::$active;
		}
		$state = self::state();
		// Stored rules were validated when accepted; validate again so a
		// hand-edited row cannot carry anything the schema would refuse.
		$rules        = is_array( $state['rules'] ?? null ) ? self::validate_rules( $state['rules'] ) : null;
		self::$active = is_array( $rules ) ? $rules : $empty;
		return self::$active;
	}

	/**
	 * The stored state, with every key present.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$raw = get_option( self::OPTION, array() );
		return self::normalize( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * @param array<string,mixed> $raw Stored row.
	 * @return array<string,mixed>
	 */
	private static function normalize( array $raw ): array {
		return array_merge(
			array(
				'version'        => 0,
				'issued'         => '',
				'key_id'         => '',
				'hash'           => '',
				'rules'          => null,
				'accepted_at'    => 0,
				'checked_at'     => 0,
				'last_result'    => '',
				'last_error'     => '',
				'max_version'    => 0,
				'plugin_version' => '',
			),
			$raw
		);
	}

	/**
	 * Every key this site trusts, by key id.
	 *
	 * @return array<string,string> key id => raw 32-byte public key.
	 */
	public static function trusted_keys(): array {
		$keys = array();
		$b64  = self::PINNED_KEYS;
		if ( defined( 'XSPEED_COMPAT_RULES_PUBLIC_KEY' ) && is_string( XSPEED_COMPAT_RULES_PUBLIC_KEY ) && '' !== XSPEED_COMPAT_RULES_PUBLIC_KEY ) {
			$raw = base64_decode( XSPEED_COMPAT_RULES_PUBLIC_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a public key, not code.
			if ( is_string( $raw ) && 32 === strlen( $raw ) ) {
				$b64[ self::key_id( $raw ) ] = XSPEED_COMPAT_RULES_PUBLIC_KEY;
			}
		}
		foreach ( $b64 as $id => $encoded ) {
			$raw = base64_decode( (string) $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a public key, not code.
			if ( is_string( $raw ) && 32 === strlen( $raw ) ) {
				$keys[ (string) $id ] = $raw;
			}
		}
		return $keys;
	}

	/**
	 * Key id of a raw public key.
	 *
	 * @param string $public_key Raw 32-byte key.
	 */
	public static function key_id( string $public_key ): string {
		return substr( hash( 'sha256', $public_key ), 0, 16 );
	}

	/**
	 * Check a downloaded file's envelope and signature, and return its
	 * payload. Pure: no options, no HTTP.
	 *
	 * @param string               $body Response body.
	 * @param array<string,string> $keys Key id => raw public key.
	 * @return array{payload:array<string,mixed>,key_id:string,hash:string}|string The payload, or an error code.
	 */
	public static function open( string $body, array $keys ) {
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return 'too_large';
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return 'no_sodium';
		}
		$envelope = json_decode( $body, true );
		if ( ! is_array( $envelope ) || ! is_string( $envelope['key_id'] ?? null ) || ! is_string( $envelope['payload'] ?? null ) || ! is_string( $envelope['signature'] ?? null ) ) {
			return 'not_signed';
		}
		$key = $keys[ $envelope['key_id'] ] ?? null;
		if ( null === $key ) {
			return 'unknown_key';
		}
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- signed data, decoded strictly; never executed.
		$payload   = base64_decode( $envelope['payload'], true );
		$signature = base64_decode( $envelope['signature'], true );
		// phpcs:enable
		if ( ! is_string( $payload ) || ! is_string( $signature ) || 64 !== strlen( $signature ) ) {
			return 'bad_signature';
		}
		try {
			$valid = sodium_crypto_sign_verify_detached( $signature, $payload, $key );
		} catch ( \Throwable $e ) {
			$valid = false;
		}
		if ( ! $valid ) {
			return 'bad_signature';
		}
		$data = json_decode( $payload, true );
		if ( ! is_array( $data ) ) {
			return 'bad_format';
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) ) {
			return 'unsupported_format';
		}
		if ( ! is_int( $data['version'] ?? null ) || $data['version'] < 1 ) {
			return 'bad_format';
		}
		if ( $data['version'] > self::MAX_VERSION ) {
			return 'version_out_of_range';
		}
		return array(
			'payload' => $data,
			'key_id'  => $envelope['key_id'],
			'hash'    => hash( 'sha256', $payload ),
		);
	}

	/**
	 * Validate the `rules` object. Strict: one bad entry rejects the whole
	 * file, because a signed file that breaks the schema is a publishing
	 * mistake, and applying part of it would hide that. Keys this version
	 * does not know are ignored, so a newer list still works here.
	 *
	 * @param mixed $rules Decoded `rules` object.
	 * @return array{js_exclude:string[],theme_live_handles:array<string,string[]>}|null
	 */
	public static function validate_rules( $rules ): ?array {
		if ( ! is_array( $rules ) ) {
			return null;
		}
		$js = $rules['js_exclude'] ?? array();
		if ( ! is_array( $js ) || count( $js ) > self::MAX_JS_TOKENS || array_values( $js ) !== $js ) {
			return null;
		}
		foreach ( $js as $token ) {
			// Printable ASCII with no spaces, 4 to 200 characters. A token
			// is a substring match, so a short one ("js") would keep every
			// script on the site eager.
			if ( ! is_string( $token ) || ! preg_match( '/^[\x21-\x7E]{4,200}$/', $token ) ) {
				return null;
			}
		}
		$themes = $rules['theme_live_handles'] ?? array();
		if ( ! is_array( $themes ) || count( $themes ) > 100 ) {
			return null;
		}
		$clean_themes = array();
		foreach ( $themes as $template => $handles ) {
			if ( ! is_string( $template ) || ! preg_match( '/^[a-z0-9_-]{1,64}$/', $template ) ) {
				return null;
			}
			if ( ! is_array( $handles ) || count( $handles ) > 50 || array_values( $handles ) !== $handles ) {
				return null;
			}
			foreach ( $handles as $handle ) {
				if ( ! is_string( $handle ) || ! preg_match( '/^[A-Za-z0-9_.-]{1,100}$/', $handle ) ) {
					return null;
				}
			}
			$clean_themes[ $template ] = array_values( array_unique( $handles ) );
		}
		return array(
			'js_exclude'         => array_values( array_unique( $js ) ),
			'theme_live_handles' => $clean_themes,
		);
	}

	/** The URL the file is downloaded from. */
	public static function url(): string {
		/**
		 * Filter: where the signed compatibility rules file is downloaded
		 * from. Must be HTTPS. The file must still be signed by a trusted key.
		 *
		 * @param string $url Default URL.
		 */
		return (string) apply_filters( 'xspeed_compat_rules_url', self::DEFAULT_URL );
	}

	/**
	 * Download, verify and store the rules file.
	 *
	 * Makes no HTTP request while downloading is off. On any failure the
	 * stored rules are left as they were, so the last verified file and the
	 * built-in rules keep working.
	 *
	 * @return array{result:string,version:int,error:string}
	 */
	public static function refresh(): array {
		if ( ! self::enabled() ) {
			return array( 'result' => 'off', 'version' => 0, 'error' => '' );
		}
		// The download runs unlocked: it can take the full timeout. The
		// decision is made afterwards against the state as it is now, so a
		// slower request that started first cannot replace a newer file
		// another request accepted while this one waited.
		$body  = self::fetch_body();
		$error = null;
		$state = self::locked(
			static function () use ( $body, &$error ) {
				$state = self::fresh_state();
				$error = self::is_error_code( $body ) ? $body : self::apply_body( $body, $state );
				$state['checked_at']     = time();
				$state['plugin_version'] = defined( 'XSPEED_VERSION' ) ? (string) XSPEED_VERSION : '';
				if ( is_string( $error ) ) {
					$state['last_result'] = 'error';
					$state['last_error']  = $error;
				} else {
					$state['last_result'] = $error['result'];
					$state['last_error']  = '';
					$state                = array_merge( $state, $error['state'] );
				}
				update_option( self::OPTION, $state, true );
				return $state;
			}
		);
		self::reset();

		if ( is_array( $error ) && 'updated' === $error['result'] ) {
			/**
			 * Fires after a new compatibility rules file was accepted.
			 *
			 * @param int                 $version Accepted version.
			 * @param array<string,mixed> $rules   Validated rules.
			 */
			do_action( 'xspeed_compat_rules_updated', (int) $state['version'], $state['rules'] );
			// Cached pages were built with the old rules; the fix only
			// reaches visitors once they are rebuilt.
			if ( class_exists( Cache::class ) ) {
				Cache::purge_all( 'compatibility rules updated' );
			}
		}

		return array(
			'result'  => (string) $state['last_result'],
			'version' => (int) $state['version'],
			'error'   => (string) $state['last_error'],
		);
	}

	/**
	 * Error codes fetch_body() returns in place of a body. A body is JSON,
	 * so it never equals one of these.
	 */
	private static function is_error_code( string $value ): bool {
		return in_array( $value, array( 'no_sodium', 'not_https', 'http_error', 'redirected' ), true )
			|| 1 === preg_match( '/^http_\d{3}$/', $value );
	}

	/**
	 * The stored state read from the database, past any copy this request
	 * loaded earlier: another request may have accepted a newer file since.
	 *
	 * @return array<string,mixed>
	 */
	public static function fresh_state(): array {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) && isset( $wpdb->options ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see another request's write, which this request's option cache does not.
			$row = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION ) );
			if ( is_string( $row ) ) {
				$raw = maybe_unserialize( $row );
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				return self::normalize( is_array( $raw ) ? $raw : array() );
			}
		}
		return self::state();
	}

	/**
	 * Run $fn with the rules state locked, so two refreshes cannot both
	 * read, decide and write. MySQL GET_LOCK, named per site table prefix;
	 * where the database has none (SQLite) it runs unlocked. A lock that
	 * stays busy past the wait runs $fn anyway: the decision inside reads
	 * the newest state, so only an exact overlap is left uncovered.
	 *
	 * @param callable $fn Work to do.
	 * @return mixed The return of $fn.
	 */
	private static function locked( callable $fn ) {
		global $wpdb;
		$name = null;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			$name = substr( ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . self::OPTION, 0, 64 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock has no WordPress API, and must not be cached.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 15 ) );
			if ( '1' !== (string) $got ) {
				$name = null;
			}
		}
		try {
			return $fn();
		} finally {
			if ( null !== $name ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases the lock taken above.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}
	}

	/**
	 * Download the file.
	 *
	 * @return string The response body, or an error code (see is_error_code()).
	 */
	private static function fetch_body(): string {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return 'no_sodium';
		}
		$url = self::url();
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return 'not_https';
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES + 1,
				// No site address in the user agent: the request says which
				// plugin version asks and nothing about the site.
				'user-agent'          => 'xSpeed/' . ( defined( 'XSPEED_VERSION' ) ? XSPEED_VERSION : '0' ) . ' compat-rules',
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'http_error';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 300 && $code < 400 ) {
			// Redirects are never followed, so the server was reached and
			// sent the site somewhere else.
			return 'redirected';
		}
		if ( 200 !== $code ) {
			return 'http_' . $code;
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Verify a body and work out the new state. Pure apart from reading
	 * the trusted keys, so tests drive it without HTTP.
	 *
	 * @param string              $body  Response body.
	 * @param array<string,mixed> $state Current state.
	 * @return array{result:string,state:array<string,mixed>}|string
	 */
	public static function apply_body( string $body, array $state ) {
		$opened = self::open( $body, self::trusted_keys() );
		if ( is_string( $opened ) ) {
			return $opened;
		}
		$payload = $opened['payload'];
		$version = (int) $payload['version'];
		$max     = max( (int) ( $state['max_version'] ?? 0 ), (int) ( $state['version'] ?? 0 ) );
		if ( $version < $max ) {
			// An older signed file served again (a stale mirror, or a replay)
			// must not undo rules this site already has.
			return 'older_version';
		}
		if ( $version === $max && $max > 0 ) {
			$known = (string) ( $state['hash'] ?? '' );
			if ( '' !== $known && ! hash_equals( $known, $opened['hash'] ) ) {
				return 'same_version_changed';
			}
			if ( is_array( $state['rules'] ?? null ) ) {
				return array( 'result' => 'unchanged', 'state' => array() );
			}
			// Same file as before downloading was turned off: take it again.
		}
		$rules = self::validate_rules( $payload['rules'] ?? null );
		if ( null === $rules ) {
			return 'bad_rules';
		}
		return array(
			'result' => 'updated',
			'state'  => array(
				'version'     => $version,
				'issued'      => is_string( $payload['issued'] ?? null ) ? substr( $payload['issued'], 0, 40 ) : '',
				'key_id'      => $opened['key_id'],
				'hash'        => $opened['hash'],
				'rules'       => $rules,
				'accepted_at' => time(),
				'max_version' => $version,
			),
		);
	}

	/**
	 * Drop the downloaded rules, keeping the highest version seen so an
	 * older file is still refused if downloading is turned back on.
	 */
	public static function clear(): void {
		$state = self::state();
		update_option(
			self::OPTION,
			array(
				'max_version' => max( (int) $state['max_version'], (int) $state['version'] ),
				'hash'        => (string) $state['hash'],
			),
			true
		);
		self::reset();
	}

	/** Start the weekly refresh, if it is not already scheduled. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS * 7, 'weekly', self::CRON_HOOK );
		}
	}

	/**
	 * Check soon, in the background, instead of inside the request that
	 * turned downloads on: against a slow server a settings save would
	 * otherwise wait the full timeout. WP-Cron runs the event on the next
	 * request to the site, such as the dashboard reloading after the save.
	 */
	public static function schedule_now(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( 'enable' ) ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, array( 'enable' ) );
		}
	}

	/**
	 * Stop every scheduled refresh: the weekly one and the one-off checks
	 * after an update or a turn-on, which carry arguments
	 * wp_clear_scheduled_hook() would not match.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/** A plain sentence for an error code, for the dashboard and the CLI. */
	public static function error_text( string $code ): string {
		$map = array(
			'no_sodium'            => __( 'This server cannot check signatures (PHP sodium is missing), so no file is used.', 'xspeed' ),
			'not_https'            => __( 'The rules address is not HTTPS, so it was not contacted.', 'xspeed' ),
			'http_error'           => __( 'The rules server could not be reached.', 'xspeed' ),
			'redirected'           => __( 'The rules server redirected the request. Redirects are not followed, so nothing was downloaded.', 'xspeed' ),
			'version_out_of_range' => __( 'The file\'s version number is higher than any real version and the file was ignored.', 'xspeed' ),
			'too_large'            => __( 'The file was larger than allowed and was ignored.', 'xspeed' ),
			'not_signed'           => __( 'The file was not signed and was ignored.', 'xspeed' ),
			'unknown_key'          => __( 'The file was signed with a key this site does not trust and was ignored.', 'xspeed' ),
			'bad_signature'        => __( 'The file\'s signature did not match and the file was ignored.', 'xspeed' ),
			'bad_format'           => __( 'The file could not be read and was ignored.', 'xspeed' ),
			'unsupported_format'   => __( 'The file needs a newer version of xSpeed and was ignored.', 'xspeed' ),
			'older_version'        => __( 'The file is older than the rules this site already has and was ignored.', 'xspeed' ),
			'same_version_changed' => __( 'The file changed without a new version number and was ignored.', 'xspeed' ),
			'bad_rules'            => __( 'The file contained a rule this site cannot accept and was ignored.', 'xspeed' ),
		);
		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}
		if ( 0 === strpos( $code, 'http_' ) ) {
			/* translators: %s: HTTP status code. */
			return sprintf( __( 'The rules server answered HTTP %s.', 'xspeed' ), substr( $code, 5 ) );
		}
		return $code;
	}

	/**
	 * Status for the dashboard, Health and the CLI.
	 *
	 * @return array{enabled:bool,source:string,version:int,issued:string,accepted_at:int,checked_at:int,last_result:string,last_error:string,js_exclude:int,theme_live:int,rules:int,url:string}
	 */
	public static function status(): array {
		$enabled = self::enabled();
		$state   = self::state();
		$rules   = is_array( $state['rules'] ) ? self::validate_rules( $state['rules'] ) : null;
		$remote  = $enabled && is_array( $rules );
		return array(
			'enabled'     => $enabled,
			'source'      => $remote ? 'downloaded' : 'built-in',
			'version'     => $remote ? (int) $state['version'] : 0,
			'issued'      => $remote ? (string) $state['issued'] : '',
			'accepted_at' => $remote ? (int) $state['accepted_at'] : 0,
			'checked_at'  => (int) $state['checked_at'],
			'last_result' => (string) $state['last_result'],
			'last_error'  => (string) $state['last_error'],
			'js_exclude'  => $remote ? count( $rules['js_exclude'] ) : 0,
			// Theme handles kept live under Delay JS are rules too: a file
			// with only those must not read as adding nothing.
			'theme_live'  => $remote ? (int) array_sum( array_map( 'count', $rules['theme_live_handles'] ) ) : 0,
			'rules'       => $remote ? count( $rules['js_exclude'] ) + (int) array_sum( array_map( 'count', $rules['theme_live_handles'] ) ) : 0,
			'url'         => self::url(),
		);
	}
}
