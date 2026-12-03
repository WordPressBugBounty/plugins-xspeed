<?php
/**
 * Checks a plugin or licence grant signed by the connected service.
 *
 * Install_Grant asks the `xspeed_plugin_install_grant_valid` filter whether a
 * grant allows one change. This class answers it for grants in the connected
 * service's format (version 1, below). The service signs a grant for one
 * site, one action and one target after a person approves the change there.
 *
 * Format: `<payload>.<signature>`, both base64url without padding. The payload
 * is a JSON object:
 *
 *   v       1
 *   site    this site's address, without the scheme (see normalize_site())
 *   action  install, update, activate, deactivate, remove, licence_activate,
 *           licence_otp, licence_deactivate or licence_set_key (#973)
 *   target  the slug, the package sha256 or the plugin file
 *   ctx     hex sha256 of the canonical JSON of the context (context_hash())
 *   nonce   16 to 64 base64url characters
 *   iat     issued at, unix seconds
 *   exp     expires at, unix seconds, at most MAX_TTL after iat
 *
 * The signature is HMAC-SHA256 over the payload's base64url text, keyed with
 * the 32-byte grant key the service sent in an attach callback
 * (Hub_Grant_Key). Nothing derived from the connection token is accepted:
 * that token can sit in an AI client, and an AI client must not be able to
 * sign its own grants. With no grant key stored, or with no admin attached to
 * the service, every grant is refused (Hub_Grant_Key::key() answers '').
 *
 * Single use is not checked here: Install_Grant::claim() records every grant
 * before the change runs.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Plugins;

defined( 'ABSPATH' ) || exit;

use XSpeed\Modules\Mcp\Hub_Grant_Key;
use XSpeed\Modules\Mcp\Mcp_Hub;

final class Grant_Verifier {

	/** Payload version this class reads. */
	public const VERSION = 1;

	/** Longest life a grant may claim, in seconds. */
	public const MAX_TTL = 600;

	/** Clock difference allowed between this site and the signer, in seconds. */
	public const SKEW = 60;

	/** Actions a grant can name. */
	private const ACTIONS = array( 'install', 'update', 'activate', 'deactivate', 'remove', 'licence_activate', 'licence_otp', 'licence_deactivate', 'licence_set_key' );

	/** Hook the filter. Called from PluginsModule::boot(). */
	public static function register(): void {
		add_filter( 'xspeed_plugin_install_grant_valid', array( self::class, 'filter' ), 10, 5 );
	}

	/**
	 * The filter callback. A grant in another format is left to other
	 * checkers; a grant in this format is true only when every check passes.
	 *
	 * @param mixed                $valid   What earlier callbacks decided.
	 * @param mixed                $grant   The grant.
	 * @param mixed                $action  The action.
	 * @param mixed                $target  The target.
	 * @param mixed                $context The context.
	 * @return mixed
	 */
	public static function filter( $valid, $grant = '', $action = '', $target = '', $context = array() ) {
		if ( ! is_string( $grant ) || ! self::is_ours( $grant ) ) {
			return $valid;
		}
		return self::verify(
			$grant,
			is_string( $action ) ? $action : '',
			is_string( $target ) ? $target : '',
			is_array( $context ) ? $context : array(),
			Hub_Grant_Key::key(),
			Mcp_Hub::site_url_canonical(),
			time()
		);
	}

	/** Whether the grant has this format's shape: two base64url parts. */
	public static function is_ours( string $grant ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_-]{20,3000}\.[A-Za-z0-9_-]{43}\z/', $grant );
	}

	/**
	 * Check one grant. Pure, so it is tested without WordPress.
	 *
	 * @param string               $grant      The grant.
	 * @param string               $action     The action the command is about to run.
	 * @param string               $target     The target the command resolved.
	 * @param array<string, mixed> $context    The context the command passes.
	 * @param string               $key        The raw 32-byte grant key; '' when none is stored.
	 * @param string               $site_url   This site's address.
	 * @param int                  $now        Unix seconds.
	 */
	public static function verify( string $grant, string $action, string $target, array $context, string $key, string $site_url, int $now ): bool {
		if ( 32 !== strlen( $key ) || ! self::is_ours( $grant ) ) {
			return false;
		}
		list( $body, $sig ) = explode( '.', $grant, 2 );

		$expected = self::b64url( hash_hmac( 'sha256', $body, $key, true ) );
		if ( ! hash_equals( $expected, $sig ) ) {
			return false;
		}

		$json = self::b64url_decode( $body );
		if ( null === $json ) {
			return false;
		}
		$p = json_decode( $json, true );
		if ( ! is_array( $p ) ) {
			return false;
		}

		$iat = $p['iat'] ?? null;
		$exp = $p['exp'] ?? null;
		if ( 1 !== ( $p['v'] ?? null ) || ! is_int( $iat ) || ! is_int( $exp ) ) {
			return false;
		}
		if ( $exp <= $now || $exp <= $iat || $exp - $iat > self::MAX_TTL || $iat > $now + self::SKEW ) {
			return false;
		}
		if ( ! is_string( $p['nonce'] ?? null ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{16,64}\z/', $p['nonce'] ) ) {
			return false;
		}

		foreach ( array( 'site', 'action', 'target', 'ctx' ) as $field ) {
			if ( ! is_string( $p[ $field ] ?? null ) ) {
				return false;
			}
		}
		if ( ! in_array( $action, self::ACTIONS, true ) || ! hash_equals( $action, $p['action'] ) ) {
			return false;
		}
		if ( '' === $target || ! hash_equals( $target, $p['target'] ) ) {
			return false;
		}
		if ( ! hash_equals( self::context_hash( $context ), $p['ctx'] ) ) {
			return false;
		}
		$site = self::normalize_site( $site_url );
		return '' !== $site && hash_equals( $site, $p['site'] );
	}

	/**
	 * Hex sha256 of the context's canonical JSON: object keys sorted at every
	 * level, lists kept in order, no spaces, slashes and non-ASCII unescaped.
	 * The top level is always an object, so an empty context is `{}`.
	 *
	 * @param array<string, mixed> $context The context.
	 */
	public static function context_hash( array $context ): string {
		return hash( 'sha256', self::canonical( $context, true ) );
	}

	/**
	 * Canonical JSON of one value.
	 *
	 * @param mixed $value     The value.
	 * @param bool  $as_object Encode an array as an object even when it is a list.
	 */
	public static function canonical( $value, bool $as_object = false ): string {
		if ( is_array( $value ) ) {
			$is_list = array() === $value ? ! $as_object : ( ! $as_object && array_keys( $value ) === range( 0, count( $value ) - 1 ) );
			if ( $is_list ) {
				return '[' . implode( ',', array_map( static fn( $v ) => self::canonical( $v ), $value ) ) . ']';
			}
			ksort( $value, SORT_STRING );
			$parts = array();
			foreach ( $value as $k => $v ) {
				$parts[] = self::json( (string) $k ) . ':' . self::canonical( $v );
			}
			return '{' . implode( ',', $parts ) . '}';
		}
		return self::json( $value );
	}

	/**
	 * A site address without its scheme: lower-case host, a port only when it
	 * is not 80 or 443, and the path without a trailing slash. Empty when the
	 * address has no host.
	 *
	 * @param string $url The address.
	 */
	public static function normalize_site( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$out = strtolower( rtrim( (string) $parts['host'], '.' ) );
		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ) {
			$out .= ':' . (int) $parts['port'];
		}
		return $out . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	}

	/**
	 * JSON for one scalar.
	 *
	 * @param mixed $value Scalar or null.
	 */
	private static function json( $value ): string {
		return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private static function b64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encodes a signature, not code.
	}

	private static function b64url_decode( string $text ): ?string {
		$raw = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the grant payload, not code.
		return false === $raw ? null : $raw;
	}
}
