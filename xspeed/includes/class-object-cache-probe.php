<?php
/**
 * Object_Cache_Probe: count the Redis commands of one page request.
 *
 * The switch summary compares commands per request before and after a
 * switch. A server-wide counter (INFO commandstats) counts every other
 * client of the server too, so it is not used. Instead one loopback request
 * to the home page carries a short-lived signed token; at the end of that
 * request the object cache's own Redis connection is asked for CLIENT INFO,
 * whose `tot-cmds` field is the number of commands Redis ran for that
 * connection. With a fresh connection per request that is the request's
 * count. The number goes back in an HTML comment at the end of the page,
 * only for a request with a valid token. (#936)
 *
 * xSpeed's drop-in opens a fresh connection for a probed request even when
 * persistent connections are on; it sends the same AUTH, SELECT and PING
 * on a reused connection, so the count is the same. No count is given, with
 * the reason, when another cache keeps a persistent connection (its count
 * includes earlier requests), when the Redis server does not report
 * `tot-cmds`, or when the cache gives no way to reach its connection.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Object_Cache_Probe {

	/** Query argument that carries the token. */
	public const QUERY = 'xspeed_oc_probe';

	/** Seconds a token stays valid. */
	private const WINDOW = 120;

	/** Seconds the loopback request may take. */
	private const TIMEOUT = 5;

	/** Marker of the comment the probed request appends. */
	private const MARKER = 'xspeed-oc-probe';

	/**
	 * A token for a request made now: the time and its HMAC.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function token( int $time ): string {
		return $time . '.' . hash_hmac( 'sha256', 'xspeed-oc-probe|' . $time, wp_salt( 'nonce' ) );
	}

	/**
	 * Whether a token is ours and recent.
	 *
	 * @param string $token Token from the request.
	 * @return bool
	 */
	public static function valid( string $token ): bool {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		$time = (int) $parts[0];
		if ( abs( time() - $time ) > self::WINDOW ) {
			return false;
		}
		return hash_equals( self::token( $time ), $token );
	}

	/**
	 * On a probed request, keep page caches out of it and report at the end.
	 * Hooked on `init`.
	 */
	public static function listen(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is its own HMAC check; nothing is changed.
		$token = isset( $_GET[ self::QUERY ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY ] ) ) : '';
		if ( '' === $token || ! self::valid( $token ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared constant every page cache honours.
		}
		nocache_headers();
		// After every other shutdown callback, before wp_cache_close().
		add_action( 'shutdown', array( __CLASS__, 'report' ), PHP_INT_MAX );
	}

	/** Shutdown of a probed request: append the count. */
	public static function report(): void {
		echo "\n<!-- " . self::MARKER . ' ' . wp_json_encode( self::count_current() ) . " -->\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON of ints and fixed reason codes.
	}

	/**
	 * Commands this request has sent on the object cache's connection.
	 *
	 * @return array{commands:?int,reason:string,cache?:string} `cache` is
	 *         xspeed or other: which object cache served the request.
	 */
	public static function count_current(): array {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! is_object( $cache ) || ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return self::none( 'no_persistent_cache' );
		}
		$raw        = null;
		$persistent = false;
		$ours       = $cache instanceof \XSpeed_Object_Cache;
		if ( $ours && method_exists( $cache, 'is_persistent' ) && ! $cache->is_persistent() ) {
			// The drop-in keeps the flag on while it has no backend.
			return self::none( 'no_persistent_cache' );
		}
		try {
			if ( $ours && method_exists( $cache, 'redis_client_info' ) ) {
				// xSpeed's drop-in opens a fresh connection for this request,
				// even with persistent connections on.
				$raw = $cache->redis_client_info();
			} elseif ( method_exists( $cache, 'client' ) && method_exists( $cache, 'config' ) ) {
				// A cache that exposes its Redis client and its config, as the
				// one a switch comes from does.
				$client     = $cache->client();
				$config     = $cache->config();
				$persistent = is_object( $config ) && ! empty( $config->persistent );
				$raw        = is_object( $client ) ? $client->rawCommand( 'CLIENT', 'INFO' ) : null;
			} else {
				return self::none( 'no_access' );
			}
		} catch ( \Throwable $e ) {
			return self::none( 'no_access' );
		}
		if ( $persistent ) {
			return self::none( 'persistent' );
		}
		return self::parse( is_string( $raw ) ? $raw : '' ) + array( 'cache' => $ours ? 'xspeed' : 'other' );
	}

	/**
	 * The command count in a CLIENT INFO reply. CLIENT INFO itself is not in
	 * it: Redis counts a command once it has run.
	 *
	 * @param string $raw CLIENT INFO reply.
	 * @return array{commands:?int,reason:string}
	 */
	public static function parse( string $raw ): array {
		if ( '' === $raw ) {
			return self::none( 'no_access' );
		}
		if ( ! preg_match( '/(?:^|\s)tot-cmds=(\d+)(?:\s|$)/', $raw, $m ) ) {
			return self::none( 'not_reported' );
		}
		return array(
			'commands' => (int) $m[1],
			'reason'   => '',
		);
	}

	/**
	 * Request the home page with a token and read its count.
	 *
	 * @return array{commands:?int,reason:string,at:int}
	 */
	public static function measure_home(): array {
		$url      = add_query_arg( self::QUERY, rawurlencode( self::token( time() ) ), home_url( '/' ) );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => self::TIMEOUT,
				'sslverify'  => false,
				'user-agent' => Preloader::user_agent(),
				'headers'    => Self_Traffic::headers(),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return self::none( 'unreachable' ) + array( 'at' => time() );
		}
		return self::read( (string) wp_remote_retrieve_body( $response ) ) + array( 'at' => time() );
	}

	/**
	 * The count a probed page carries.
	 *
	 * @param string $body Response body.
	 * @return array{commands:?int,reason:string}
	 */
	public static function read( string $body ): array {
		if ( ! preg_match_all( '/<!-- ' . self::MARKER . ' (\{[^<>]*\}) -->/', $body, $m ) ) {
			return self::none( 'no_report' );
		}
		$data = json_decode( (string) end( $m[1] ), true );
		if ( ! is_array( $data ) ) {
			return self::none( 'no_report' );
		}
		$commands = isset( $data['commands'] ) && is_int( $data['commands'] ) ? $data['commands'] : null;
		return array(
			'commands' => $commands,
			'reason'   => null === $commands ? sanitize_key( (string) ( $data['reason'] ?? 'no_report' ) ) : '',
			'cache'    => 'xspeed' === ( $data['cache'] ?? '' ) ? 'xspeed' : 'other',
		);
	}

	/**
	 * No count, and why.
	 *
	 * @param string $reason Reason code.
	 * @return array{commands:null,reason:string}
	 */
	private static function none( string $reason ): array {
		return array(
			'commands' => null,
			'reason'   => $reason,
		);
	}
}
