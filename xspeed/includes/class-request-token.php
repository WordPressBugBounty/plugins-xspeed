<?php
/**
 * A security token read from a request exactly as it was sent (#665, #958).
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitizing a token before checking it turns altered input into a valid
 * token: sanitize_text_field() strips `<b>…</b>` and the padding around a
 * value, sanitize_key() lower-cases it, trim() drops a trailing newline. A
 * token is compared byte for byte, so one that is not already in its exact
 * shape is refused, never repaired.
 */
final class Request_Token {

	/**
	 * The value when it is a string that matches the pattern in full; ''
	 * otherwise.
	 *
	 * @param mixed  $value   The value as sent, already unslashed.
	 * @param string $pattern Anchored with \A and \z: `$` also matches before
	 *                        a trailing newline.
	 */
	public static function exact( $value, string $pattern ): string {
		return is_string( $value ) && 1 === preg_match( $pattern, $value ) ? $value : '';
	}

	/**
	 * One field of a request array ($_GET, $_POST) through exact().
	 *
	 * @param array<string, mixed> $source  The request array.
	 * @param string               $name    The field.
	 * @param string               $pattern See exact().
	 */
	public static function field( array $source, string $name, string $pattern ): string {
		return isset( $source[ $name ] ) ? self::exact( wp_unslash( $source[ $name ] ), $pattern ) : '';
	}

	/**
	 * Whether a value is a string that sanitize_text_field() would leave as
	 * it is: no tags, no padding, no line breaks, no percent-encoded octets.
	 * For a token with no fixed shape, such as an OAuth client's `state`.
	 *
	 * @param mixed $value The value as sent, already unslashed.
	 */
	public static function is_plain_text( $value ): bool {
		return is_string( $value ) && sanitize_text_field( $value ) === $value;
	}

	/**
	 * Spend a one-time token: true for exactly one caller, false for every
	 * other one and when nothing could be recorded.
	 *
	 * The INSERT is the claim. The option name is unique, so of two requests
	 * carrying the same token one gets a row and the other gets none. Reading
	 * a marker and then writing it let both pass in the gap between.
	 *
	 * @param string $prefix Option-name prefix for this kind of token.
	 * @param string $token  The token, hashed into the option name.
	 * @param int    $ttl    Seconds the claim is kept; longer than the token lives.
	 */
	public static function claim_once( string $prefix, string $token, int $ttl ): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || '' === $token ) {
			return false;
		}
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options have no TTL; these rows are never read through the options API.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
				$wpdb->esc_like( $prefix ) . '%',
				$now
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the claim needs the server's rows-affected count; no cache can answer it.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$prefix . hash( 'sha256', $token ),
				(string) ( $now + max( 1, $ttl ) )
			)
		);
		return 1 === (int) $inserted;
	}
}
