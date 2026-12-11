<?php
/**
 * Durable_Memo — a remembered answer that an object cache flush keeps.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

/**
 * Expiring values kept in options instead of transients.
 *
 * With a persistent object cache, WordPress keeps transients only in the
 * cache, so every flush throws them away. For an answer that costs a file
 * inspection or a loopback HTTP request, that put the cost back on the next
 * admin page after each flush: the object-cache.php owner check alone was
 * about 120 ms of CPU on a 1 vCPU host (#1187). An option survives a flush,
 * and when the object cache is empty, reading one costs a single query.
 *
 * The lifetimes match the transients these replaced, so an answer is never
 * kept longer than before. Each entry is its own option and is not
 * autoloaded, so pages that don't ask never load it.
 */
final class Durable_Memo {

	/** Option name prefix. uninstall.php removes every name listed in NAMES. */
	public const PREFIX = 'xspeed_memo_';

	/** Every name in use, so uninstall and tests can clear them all. */
	public const NAMES = array( 'object_dropin_owner', 'gzip_active', 'browser_cache_probe' );

	/**
	 * The stored value, or false when there is none or it has expired.
	 *
	 * @param string $name Entry name, without the prefix.
	 * @return mixed
	 */
	public static function get( string $name ) {
		$entry = get_option( self::PREFIX . $name, false );
		if ( ! is_array( $entry ) || ! array_key_exists( 'value', $entry ) || ! isset( $entry['expires'] ) ) {
			return false;
		}
		$expires = (int) $entry['expires'];
		if ( 0 !== $expires && $expires <= time() ) {
			return false;
		}
		return $entry['value'];
	}

	/**
	 * Keep a value for $ttl seconds (0 keeps it until it is replaced or deleted).
	 *
	 * @param string $name  Entry name, without the prefix.
	 * @param mixed  $value Any value but false, which get() uses for "none".
	 * @param int    $ttl   Lifetime in seconds.
	 */
	public static function set( string $name, $value, int $ttl ): void {
		update_option(
			self::PREFIX . $name,
			array(
				'value'   => $value,
				'expires' => $ttl > 0 ? time() + $ttl : 0,
			),
			false
		);
	}

	/**
	 * Forget a value.
	 *
	 * @param string $name Entry name, without the prefix.
	 */
	public static function delete( string $name ): void {
		delete_option( self::PREFIX . $name );
	}
}
