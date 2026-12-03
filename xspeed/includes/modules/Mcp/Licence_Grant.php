<?php
/**
 * The one-time grant that lets the connected service run a licence command
 * a person approved there (#954).
 *
 * Over MCP, `licences activate` and `licences otp` need the `configure`
 * scope and `licences deactivate` waits for the owner's approval in
 * wp-admin. `licences set-key` (#973) takes no other route: it runs only
 * with a grant, on WP-CLI too. A grant the connected service signs for one licence action,
 * after a person approves it there, stands in for either. This class does
 * not know how a grant is signed: it asks the same
 * `xspeed_plugin_install_grant_valid` filter that plugin installs ask,
 * which answers false until a verifier hooks it. A grant is claimed on this
 * site before the change, so it works once.
 *
 * Mirrors Install_Grant from the plugin commands (#953), with the same
 * filter, the same claim rows and the same error codes, so one verifier
 * and one claim table serve both.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

use XSpeed\Request_Token;

defined( 'ABSPATH' ) || exit;

final class Licence_Grant {

	/** Grant actions, one per command. */
	public const ACTIVATE   = 'licence_activate';
	public const OTP        = 'licence_otp';
	public const DEACTIVATE = 'licence_deactivate';
	public const SET_KEY    = 'licence_set_key';

	/** Option-name prefix for claimed grants, shared with plugin installs. */
	private const CLAIM_PREFIX = 'xspeed_pgrant_';

	/** How long a claim is kept. A grant older than this has expired at the signer anyway. */
	private const CLAIM_TTL = DAY_IN_SECONDS;

	/** Longest grant accepted. A signed token is far shorter; this caps what reaches the filter. */
	private const MAX_LENGTH = 4096;

	/**
	 * Check a grant for one action on one licence.
	 *
	 * The grant is checked exactly as sent. A grant is compared byte for
	 * byte by its signer, so one with padding, a trailing newline or any
	 * other change is refused here, never trimmed into the valid one.
	 *
	 * @param mixed                $grant   The grant the caller sent.
	 * @param string               $action  One of the constants above.
	 * @param int                  $item_id Store item id of the licence.
	 * @param array<string,string> $context What the signer bound besides the
	 *                                      licence: see context().
	 * @return true|\WP_Error
	 */
	public static function verify( $grant, string $action, int $item_id, array $context = array() ) {
		if ( '' === $grant ) {
			return new \WP_Error(
				'grant_required',
				__( 'This change needs a one-time grant from the connected service, and none was sent.', 'xspeed' )
			);
		}
		if ( $item_id <= 0 || ! self::well_formed( $grant ) ) {
			return new \WP_Error( 'grant_invalid', __( 'The grant is not valid for this change.', 'xspeed' ) );
		}

		/** This filter is documented in docs/guides/hooks-and-filters.md. */
		$valid = apply_filters( 'xspeed_plugin_install_grant_valid', false, $grant, $action, (string) $item_id, $context );
		if ( true !== $valid ) {
			return new \WP_Error( 'grant_invalid', __( 'The grant is not valid for this change.', 'xspeed' ) );
		}

		return true;
	}

	/**
	 * What a grant for this call is signed over besides the licence.
	 *
	 * A grant for activate or set-key binds the key: `key_sha256`, the
	 * lowercase hex SHA-256 of --key exactly as sent. Without it, a grant the
	 * connected service issued for one key would let whoever holds it store
	 * or activate another. Submitting an emailed code binds that code the
	 * same way (`code_sha256`). Deactivate and an OTP resend bind nothing
	 * more, as before.
	 *
	 * @param string              $action     One of the constants above.
	 * @param array<string,mixed> $options    Named options.
	 * @param string              $cli_action otp only: "resend" or ''.
	 * @return array<string,string>
	 */
	public static function context( string $action, array $options, string $cli_action = '' ): array {
		$raw = static function ( string $name ) use ( $options ): string {
			return isset( $options[ $name ] ) && is_scalar( $options[ $name ] ) ? (string) $options[ $name ] : '';
		};
		if ( self::ACTIVATE === $action || self::SET_KEY === $action ) {
			return array( 'key_sha256' => hash( 'sha256', $raw( 'key' ) ) );
		}
		if ( self::OTP === $action && 'resend' !== strtolower( trim( $cli_action ) ) ) {
			return array( 'code_sha256' => hash( 'sha256', $raw( 'code' ) ) );
		}
		return array();
	}

	/**
	 * The --grant option exactly as sent: '' when it was left out, null
	 * when it was sent without a value (a bare `--grant` on WP-CLI is
	 * `true`, `--grant=` is '') or as something other than a string, so
	 * the caller refuses it rather than reading it as no grant (#957).
	 *
	 * @param array<string,mixed> $options Named options.
	 */
	public static function option( array $options ): ?string {
		if ( ! array_key_exists( 'grant', $options ) || null === $options['grant'] ) {
			return '';
		}

		return is_string( $options['grant'] ) && '' !== $options['grant'] ? $options['grant'] : null;
	}

	/**
	 * Whether the value has a grant's shape in full, through the same exact
	 * check every other token uses (Request_Token, #958).
	 *
	 * @param mixed $grant The grant as sent.
	 */
	private static function well_formed( $grant ): bool {
		return '' !== Request_Token::exact( $grant, '/\A[A-Za-z0-9._~+\/=-]{1,' . self::MAX_LENGTH . '}\z/' );
	}

	/**
	 * Check a grant, then mark it used. Refuses one already used.
	 *
	 * @param mixed                $grant   The grant the caller sent.
	 * @param string               $action  One of the constants above.
	 * @param int                  $item_id Store item id of the licence.
	 * @param array<string,string> $context From context().
	 * @return true|\WP_Error
	 */
	public static function verify_and_claim( $grant, string $action, int $item_id, array $context = array() ) {
		$valid = self::verify( $grant, $action, $item_id, $context );
		if ( true !== $valid ) {
			return $valid;
		}

		return self::claim( (string) $grant );
	}

	/**
	 * The `grant_approves` callback for a command's cli_commands() entry:
	 * true when the call's --grant is valid for this action on its --item.
	 * Checks only; the command claims the grant when it runs.
	 *
	 * @param string $action One of the constants above.
	 * @return callable( string, array, array ): bool
	 */
	public static function approves( string $action ): callable {
		return static function ( string $cli_action, array $positional, array $options ) use ( $action ): bool {
			unset( $positional );
			$grant = self::option( $options );
			// The item id is trimmed the way Licence_Commands reads --item, so
			// the gate and the command bind the grant to the same licence. It
			// is a number, not a secret.
			$item = isset( $options['item'] ) && is_scalar( $options['item'] ) ? trim( (string) $options['item'] ) : '';
			if ( null === $grant || '' === $grant || ! ctype_digit( $item ) ) {
				return false;
			}

			return true === self::verify( $grant, $action, (int) $item, self::context( $action, $options, $cli_action ) );
		};
	}

	/**
	 * Mark a grant as used, or refuse when it already was.
	 *
	 * The INSERT is the claim: the option name is unique, so exactly one
	 * concurrent caller gets a row and every other one gets zero.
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

		// The exact grant verify() accepted: it allows no padding to trim.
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
