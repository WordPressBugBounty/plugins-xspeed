<?php
/**
 * The one-time grant a remote plugin install, update or network change
 * needs, and that can stand in for the owner's approval of a remove.
 *
 * A connection token proves which client is calling, not that a person
 * asked for code to be put on the site. Installing a plugin runs code, so a
 * remote call also carries a grant: a value the connected service signs for
 * one run after a person approves it there. This class does not know how a
 * grant is signed. It asks the `xspeed_plugin_install_grant_valid` filter,
 * which answers false until something that can check the signature hooks
 * it, so a site with no verifier refuses every remote install.
 *
 * A grant is also claimed on this site before the write, so the same value
 * cannot run twice even if the verifier does not track use.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Plugins;

use XSpeed\Request_Token;

defined( 'ABSPATH' ) || exit;

final class Install_Grant {

	/** Option-name prefix for claimed grants. */
	private const CLAIM_PREFIX = 'xspeed_pgrant_';

	/** How long a claim is kept. A grant older than this has expired at the signer anyway. */
	private const CLAIM_TTL = DAY_IN_SECONDS;

	/** Longest grant accepted. A signed token is far shorter; this caps what reaches the filter. */
	private const MAX_LENGTH = 4096;

	/**
	 * Check a grant for one action on one target.
	 *
	 * @param string               $grant   The grant the caller sent.
	 * @param string               $action  install, update, activate, deactivate or remove.
	 * @param string               $target  The slug, the plugin file, or the package's sha256.
	 * @param array<string, mixed> $context Extra facts the signer may have bound: network, host, dependencies.
	 * @return true|\WP_Error
	 */
	public static function verify( string $grant, string $action, string $target, array $context = array() ) {
		// Checked exactly as sent: a grant with padding or a trailing newline
		// is refused, not trimmed into a valid one (#958 QA round 6).
		if ( '' === $grant ) {
			return new \WP_Error(
				'grant_required',
				__( 'This change needs a one-time grant from the connected service, and none was sent.', 'xspeed' )
			);
		}
		if ( '' === Request_Token::exact( $grant, '/\A[A-Za-z0-9._~+\/=-]{1,' . self::MAX_LENGTH . '}\z/' ) ) {
			return new \WP_Error( 'grant_invalid', __( 'The grant is not valid for this change.', 'xspeed' ) );
		}

		/**
		 * Decide whether a grant allows one plugin change.
		 *
		 * Return true only after checking the grant's signature, its expiry,
		 * and that it was issued for exactly this action and target. Any
		 * other value refuses the change.
		 *
		 * @param bool                 $valid   False by default.
		 * @param string               $grant   The grant the caller sent.
		 * @param string               $action  install, update, activate, deactivate or remove.
		 * @param string               $target  Slug, plugin file, or package sha256.
		 * @param array<string, mixed> $context network (bool), host, dependencies (string[]).
		 */
		$valid = apply_filters( 'xspeed_plugin_install_grant_valid', false, $grant, $action, $target, $context );
		if ( true !== $valid ) {
			return new \WP_Error( 'grant_invalid', __( 'The grant is not valid for this change.', 'xspeed' ) );
		}

		return true;
	}

	/**
	 * Mark a grant as used, or refuse when it already was.
	 *
	 * The INSERT is the claim: the option name is unique, so exactly one
	 * concurrent caller gets a row and every other one gets zero. A read
	 * before the write would let two requests carrying the same grant both
	 * pass.
	 *
	 * @param string $grant The verified grant.
	 * @return true|\WP_Error
	 */
	public static function claim( string $grant ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return new \WP_Error( 'grant_invalid', __( 'The grant could not be recorded as used, so it was not accepted.', 'xspeed' ) );
		}

		self::purge_expired();

		$name = self::CLAIM_PREFIX . hash( 'sha256', $grant );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the claim needs the server's rows-affected count; no cache can answer it.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				(string) time()
			)
		);

		if ( 1 !== (int) $inserted ) {
			return new \WP_Error( 'grant_used', __( 'This grant was already used. Each grant allows one change.', 'xspeed' ) );
		}

		return true;
	}

	/** Drop claims old enough that their grants can no longer verify. */
	private static function purge_expired(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options have no TTL; these rows are never read through the options API.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
				$wpdb->esc_like( self::CLAIM_PREFIX ) . '%',
				time() - self::CLAIM_TTL
			)
		);
	}
}
