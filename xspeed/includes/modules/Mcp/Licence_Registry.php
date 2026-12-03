<?php
/**
 * Read and act on the licences other plugins register on this site (#954).
 *
 * Plugins built on the WPDeveloper licensing library (2.4 and later) add
 * their licence to the `wpdeveloper_licensing_registry` filter: an array
 * keyed by store item id, each entry holding the plugin, a name and the
 * callables status(), activate( $key ), submit_otp( $code ), resend_otp(),
 * deactivate() and recheck(). xSpeed knows no product. It reads the filter,
 * checks the shape, calls the callables and passes on what they return.
 *
 * Each plugin bundles its own copy of the library, so an entry's callables
 * belong to code xSpeed does not control. Every call is guarded, and only
 * a fixed set of scalar status fields is passed on, so nothing the copy adds
 * later (or a key by mistake) reaches the CLI, MCP or the Hub.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

final class Licence_Registry {

	/** The filter every copy of the licensing library adds its licence to. */
	public const FILTER = 'wpdeveloper_licensing_registry';

	/** The filter an add-on hooks to store a key the connected service activated (#973). */
	public const SET_KEY_FILTER = 'xspeed_licence_set_key';

	/** The callables an entry must carry. */
	private const CALLABLES = array( 'status', 'activate', 'submit_otp', 'resend_otp', 'deactivate', 'recheck' );

	/** Status fields passed on, and nothing else. */
	private const STATUS_FIELDS = array(
		'status',
		'masked_key',
		'expires',
		'site_count',
		'license_limit',
		'activations_left',
		'verified_at',
		'is_stale',
		'pending_otp',
	);

	/**
	 * Every valid registered entry, keyed by item id, in item id order.
	 *
	 * @return array<int,array{item_id:int,name:string,plugin:string,callables:array<string,callable>}>
	 */
	public static function entries(): array {
		// The licensing library owns this hook, so it carries that library's prefix, not ours.
		$raw = apply_filters( 'wpdeveloper_licensing_registry', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $entry ) {
			$clean = self::clean_entry( $entry );
			if ( null !== $clean && ! isset( $out[ $clean['item_id'] ] ) ) {
				$out[ $clean['item_id'] ] = $clean;
			}
		}
		ksort( $out );

		return $out;
	}

	/**
	 * One entry by item id.
	 *
	 * @param int $item_id Store item id.
	 * @return array{item_id:int,name:string,plugin:string,callables:array<string,callable>}|null
	 */
	public static function entry( int $item_id ): ?array {
		return self::entries()[ $item_id ] ?? null;
	}

	/**
	 * Hand a key the connected service already activated at the store to the
	 * add-on that owns the item, through `xspeed_licence_set_key` (#973).
	 *
	 * The add-on stores the key as activated without the store's activate
	 * call, which is the call that emails a code, and then runs or schedules
	 * its usual licence check. A callback answers null to leave the item to
	 * others, an array `{ result?, status? }` when it stored the key, or a
	 * WP_Error (data `type`, and `status` when it has one) when it did not.
	 *
	 * @param int    $item_id Store item id.
	 * @param string $key     The licence key.
	 * @return array Licence_Registry::run()'s shapes; `status` on a failure
	 *               only when the add-on sent one.
	 */
	public static function set_key( int $item_id, string $key ): array {
		$entry = self::entry( $item_id ) ?? array(
			'item_id' => $item_id,
			'name'    => '',
			'plugin'  => '',
		);

		if ( ! has_filter( self::SET_KEY_FILTER ) ) {
			return self::set_key_unsupported( $entry );
		}

		try {
			/** This filter is documented in docs/guides/hooks-and-filters.md. */
			$answer = apply_filters( self::SET_KEY_FILTER, null, $item_id, $key );
		} catch ( \Throwable $e ) {
			return self::failure( $entry, 'licence_error', 'connection', self::scrub( $e->getMessage(), $key ) );
		}

		if ( null === $answer ) {
			return self::set_key_unsupported( $entry );
		}

		if ( is_wp_error( $answer ) ) {
			$data    = $answer->get_error_data();
			$type    = is_array( $data ) && isset( $data['type'] ) && 'connection' === $data['type'] ? 'connection' : 'license';
			$code    = sanitize_key( (string) $answer->get_error_code() );
			$failure = self::failure( $entry, '' === $code ? 'unknown' : $code, $type, self::scrub( (string) $answer->get_error_message(), $key ) );
			// The key may be stored even though the store refused it, so the
			// caller sees the state it left, as recheck does.
			if ( is_array( $data ) && isset( $data['status'] ) && is_array( $data['status'] ) ) {
				$failure['status'] = self::set_key_status( $entry, $data['status'] );
			}
			return $failure;
		}

		if ( ! is_array( $answer ) ) {
			return self::failure( $entry, 'invalid_response', 'connection', 'The add-on gave an answer xSpeed cannot read.' );
		}

		$result = isset( $answer['result'] ) && is_string( $answer['result'] ) && '' !== sanitize_key( $answer['result'] ) ? sanitize_key( $answer['result'] ) : 'key_set';

		return array(
			'ok'      => true,
			'item_id' => $item_id,
			'result'  => $result,
			'status'  => self::set_key_status( $entry, isset( $answer['status'] ) && is_array( $answer['status'] ) ? $answer['status'] : array() ),
		);
	}

	/** The refusal when no add-on stores keys for this item. */
	private static function set_key_unsupported( array $entry ): array {
		return self::failure(
			$entry,
			'licence_set_key_unsupported',
			'license',
			__( 'No plugin on this site can store an activated key for this item. Update the plugin that owns it, or activate the key with `licences activate`.', 'xspeed' )
		);
	}

	/**
	 * A status row for set_key(): the registry's own when the item is
	 * registered, so the shape matches `list`, else the fields the add-on
	 * sent, cleaned the same way.
	 *
	 * @param array                $entry A clean entry, or the bare item id, name and plugin.
	 * @param array<string,mixed>  $raw   The status the add-on sent.
	 */
	private static function set_key_status( array $entry, array $raw ): array {
		if ( isset( $entry['callables'] ) ) {
			return self::status( $entry );
		}

		return array(
			'item_id' => $entry['item_id'],
			'name'    => $entry['name'],
			'plugin'  => $entry['plugin'],
		) + self::clean_status( $raw );
	}

	/**
	 * The licence state of one entry, from the site's stored data only.
	 *
	 * @param array $entry A clean entry.
	 * @return array<string,mixed> item_id, name, plugin, then STATUS_FIELDS, grace and error.
	 */
	public static function status( array $entry ): array {
		$base = array(
			'item_id' => $entry['item_id'],
			'name'    => $entry['name'],
			'plugin'  => $entry['plugin'],
		);

		try {
			$raw = call_user_func( $entry['callables']['status'] );
		} catch ( \Throwable $e ) {
			$raw = null;
		}

		if ( ! is_array( $raw ) ) {
			return $base + array(
				'status'           => 'unknown',
				'masked_key'       => '',
				'expires'          => null,
				'grace'            => null,
				'site_count'       => null,
				'license_limit'    => null,
				'activations_left' => null,
				'verified_at'      => null,
				'is_stale'         => true,
				'pending_otp'      => false,
				'error'            => array(
					'code' => 'invalid_response',
					'type' => 'connection',
				),
			);
		}

		return $base + self::clean_status( $raw );
	}

	/**
	 * Run one action on an entry and normalise the answer.
	 *
	 * @param array  $entry  A clean entry.
	 * @param string $action One of activate, submit_otp, resend_otp, deactivate, recheck.
	 * @param string $arg    The key (activate) or the code (submit_otp).
	 * @return array{ok:bool,item_id:int,result?:string,status?:array,code?:string,type?:string,message?:string}
	 */
	public static function run( array $entry, string $action, string $arg = '' ): array {
		if ( ! in_array( $action, self::CALLABLES, true ) || 'status' === $action ) {
			return self::failure( $entry, 'invalid_action', 'license', 'Unknown action.' );
		}

		try {
			$callable = $entry['callables'][ $action ];
			$answer   = in_array( $action, array( 'activate', 'submit_otp' ), true )
				? call_user_func( $callable, $arg )
				: call_user_func( $callable );
		} catch ( \Throwable $e ) {
			return self::failure( $entry, 'licence_error', 'connection', self::scrub( $e->getMessage(), $arg ) );
		}

		if ( is_wp_error( $answer ) ) {
			$data = $answer->get_error_data();
			$type = is_array( $data ) && isset( $data['type'] ) && 'connection' === $data['type'] ? 'connection' : 'license';
			$code = (string) $answer->get_error_code();

			return self::failure(
				$entry,
				'' === $code ? 'unknown' : sanitize_key( $code ),
				$type,
				self::scrub( (string) $answer->get_error_message(), $arg )
			);
		}

		if ( ! is_array( $answer ) || ! isset( $answer['result'] ) || ! is_string( $answer['result'] ) ) {
			return self::failure( $entry, 'invalid_response', 'connection', 'The licensing library gave an answer xSpeed cannot read.' );
		}

		return array(
			'ok'      => true,
			'item_id' => $entry['item_id'],
			'result'  => sanitize_key( $answer['result'] ),
			// Read again rather than trusting the answer's own copy, so the
			// shape is always the one status() gives.
			'status'  => self::status( $entry ),
		);
	}

	/**
	 * Fill the `licence` field of `wp xspeed plugins list` (#952) for a plugin
	 * that registered a licence. Hooked to `xspeed_plugin_licence_state`.
	 *
	 * Leaves a value another callback already set alone. Carries no key, not
	 * even the masked one: the row is a plugin list, not a licence screen.
	 *
	 * @param mixed  $licence Value so far (null: unknown).
	 * @param string $file    Plugin file, e.g. `my-plugin/my-plugin.php`.
	 * @return mixed
	 */
	public static function plugin_licence_state( $licence, $file = '' ) {
		if ( null !== $licence || ! is_string( $file ) || '' === $file ) {
			return $licence;
		}

		foreach ( self::entries() as $entry ) {
			if ( $entry['plugin'] !== $file ) {
				continue;
			}
			$status = self::status( $entry );

			return array(
				'item_id'       => $status['item_id'],
				'status'        => $status['status'],
				'expires'       => $status['expires'],
				'in_grace'      => is_array( $status['grace'] ) ? $status['grace']['in_grace'] : false,
				'site_count'    => $status['site_count'],
				'license_limit' => $status['license_limit'],
				'verified_at'   => $status['verified_at'],
			);
		}

		return $licence;
	}

	/**
	 * Check one raw entry from the filter.
	 *
	 * @param mixed $entry Raw entry.
	 * @return array{item_id:int,name:string,plugin:string,callables:array<string,callable>}|null
	 */
	private static function clean_entry( $entry ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}
		$item_id = isset( $entry['item_id'] ) && is_numeric( $entry['item_id'] ) ? (int) $entry['item_id'] : 0;
		if ( $item_id <= 0 ) {
			return null;
		}

		$callables = array();
		foreach ( self::CALLABLES as $name ) {
			if ( ! isset( $entry[ $name ] ) || ! is_callable( $entry[ $name ] ) ) {
				return null;
			}
			$callables[ $name ] = $entry[ $name ];
		}

		return array(
			'item_id'   => $item_id,
			'name'      => isset( $entry['name'] ) && is_string( $entry['name'] ) ? sanitize_text_field( $entry['name'] ) : '',
			'plugin'    => isset( $entry['plugin'] ) && is_string( $entry['plugin'] ) ? $entry['plugin'] : '',
			'callables' => $callables,
		);
	}

	/**
	 * Keep the known status fields, each as a scalar or null.
	 *
	 * @param array<string,mixed> $raw What the entry's status() returned.
	 * @return array<string,mixed>
	 */
	private static function clean_status( array $raw ): array {
		$out = array();
		foreach ( self::STATUS_FIELDS as $field ) {
			$value = $raw[ $field ] ?? null;
			if ( is_bool( $value ) || is_int( $value ) || null === $value ) {
				$out[ $field ] = $value;
			} elseif ( is_scalar( $value ) ) {
				$out[ $field ] = sanitize_text_field( (string) $value );
			} else {
				$out[ $field ] = null;
			}
		}

		$out['status']      = '' === (string) $out['status'] ? 'unknown' : sanitize_key( (string) $out['status'] );
		$out['masked_key']  = self::is_masked( (string) $out['masked_key'] ) ? (string) $out['masked_key'] : '';
		$out['is_stale']    = (bool) $out['is_stale'];
		$out['pending_otp'] = (bool) $out['pending_otp'];

		$grace        = $raw['grace'] ?? null;
		$out['grace'] = is_array( $grace ) && isset( $grace['until'] ) && is_numeric( $grace['until'] )
			? array(
				'in_grace' => ! empty( $grace['in_grace'] ),
				'until'    => (int) $grace['until'],
			)
			: null;

		$error        = $raw['error'] ?? null;
		$out['error'] = is_array( $error ) && isset( $error['code'] ) && is_scalar( $error['code'] )
			? array(
				'code' => sanitize_key( (string) $error['code'] ),
				'type' => isset( $error['type'] ) && 'connection' === $error['type'] ? 'connection' : 'license',
			)
			: null;

		return $out;
	}

	/**
	 * Whether a value really is masked. A copy that put the key in this field
	 * by mistake must not have it passed on: at least half of it must be `*`.
	 */
	private static function is_masked( string $value ): bool {
		if ( '' === $value ) {
			return false;
		}

		return substr_count( $value, '*' ) * 2 >= strlen( $value );
	}

	/**
	 * Plain text for a message, with the value the caller sent (a key or a
	 * code) removed. Library messages carry HTML, and a plugin's message or
	 * exception can repeat the value it was given.
	 *
	 * Every occurrence is replaced, whatever the length. A value under four
	 * characters is replaced only where it stands as a whole token, so a
	 * mistyped "abc" goes but the words around it stay readable.
	 */
	public static function scrub( string $message, string $arg ): string {
		$message = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $message ) ) );
		$arg     = trim( $arg );
		if ( '' === $arg ) {
			return $message;
		}

		if ( strlen( $arg ) >= 4 ) {
			return str_replace( $arg, '[redacted]', $message );
		}

		return (string) preg_replace( '/(?<![A-Za-z0-9])' . preg_quote( $arg, '/' ) . '(?![A-Za-z0-9])/', '[redacted]', $message );
	}

	/**
	 * A failed action.
	 *
	 * @return array{ok:false,item_id:int,code:string,type:string,message:string}
	 */
	private static function failure( array $entry, string $code, string $type, string $message ): array {
		return array(
			'ok'      => false,
			'item_id' => $entry['item_id'],
			'code'    => $code,
			'type'    => $type,
			'message' => $message,
		);
	}
}
