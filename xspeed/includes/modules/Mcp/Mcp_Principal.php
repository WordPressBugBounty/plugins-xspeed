<?php
/**
 * Whose authority stands behind the MCP call being run.
 *
 * An MCP request has no WordPress user, so a capability check needs a
 * person to check. That person is:
 *
 * - the owner who approved the call in wp-admin, when it ran on an approval;
 * - otherwise the user the credential belongs to: the admin who minted the
 *   pairing token (Mcp_Pairing::owner_id()) or who authorised the OAuth
 *   grant;
 * - and, for a call carrying a grant from the connected service, the admin
 *   whose attach stored the grant key (Hub_Grant_Key::owner()).
 *
 * On a single site every administrator may already manage plugins, so the
 * check only runs on multisite, where a site administrator is not a network
 * administrator and must not reach plugins shared by the whole network.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

final class Mcp_Principal {

	/**
	 * What a change that reaches every site of a network needs: WordPress
	 * gives it to network administrators only.
	 */
	public const NETWORK_CAPABILITY = 'manage_network_options';

	/** @var int The user the authenticated credential belongs to; 0 when none is known. */
	private static $token_user = 0;

	/** @var int The admin who approved the call now running; 0 when it ran without an approval. */
	private static $approver = 0;

	/** @var bool Whether this request was authenticated as an MCP call. */
	private static $active = false;

	/**
	 * @var int How many xSpeed REST requests or admin actions of a signed-in
	 *          user are running. While one is, that user is the principal
	 *          outside MCP too: a site administrator's dashboard click acts
	 *          for that one site, like their MCP connection does. (#1081)
	 */
	private static $signed_in = 0;

	/**
	 * A request was authenticated: record whose credential it carried.
	 *
	 * @param int $user_id The credential's user, 0 when unknown.
	 */
	public static function begin( int $user_id ): void {
		self::$token_user = max( 0, $user_id );
		self::$approver   = 0;
		self::$active     = true;
	}

	/** Forget the request's credential, as if no MCP call had been made. */
	public static function reset(): void {
		self::$token_user = 0;
		self::$approver   = 0;
		self::$active     = false;
		self::$signed_in  = 0;
	}

	/**
	 * The call now running was approved by this admin (Mcp_Approvals::check()).
	 *
	 * @param int $user_id The approving admin.
	 */
	public static function approved_by( int $user_id ): void {
		self::$approver = max( 0, $user_id );
	}

	/**
	 * A signed-in user's own request to xSpeed starts: their capability
	 * decides network-wide changes until signed_in_end().
	 */
	public static function signed_in_begin(): void {
		++self::$signed_in;
	}

	/** The signed-in user's request finished. */
	public static function signed_in_end(): void {
		self::$signed_in = max( 0, self::$signed_in - 1 );
	}

	/** The call finished: an approval covers that one call only. */
	public static function end_call(): void {
		self::$approver = 0;
	}

	/** The user the current credential belongs to. */
	public static function token_user(): int {
		return self::$token_user;
	}

	/** The admin who approved the call now running, or 0. */
	public static function approver(): int {
		return self::$approver;
	}

	/**
	 * The users whose consent stands behind the current call.
	 *
	 * Outside an MCP request it is the signed-in user. In one, the approver
	 * replaces the credential's user, because the approval is what let the
	 * call run.
	 *
	 * @param bool $with_grant The call carries a grant from the connected service.
	 * @return int[]
	 */
	public static function users( bool $with_grant = false ): array {
		if ( ! self::$active && ! Mcp_Tools::in_dispatch() ) {
			return array( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		}
		$users = array( self::$approver > 0 ? self::$approver : self::$token_user );
		if ( $with_grant ) {
			$users[] = Hub_Grant_Key::owner();
		}
		return array_values( array_unique( array_filter( $users ) ) );
	}

	/**
	 * Whether the current call may use these capabilities. Always true on a
	 * single site, where nothing here changes.
	 *
	 * @param string[] $caps       Capabilities, all required.
	 * @param bool     $with_grant The call carries a grant from the connected service.
	 */
	public static function can( array $caps, bool $with_grant = false ): bool {
		if ( array() === $caps || ! is_multisite() ) {
			return true;
		}
		foreach ( self::users( $with_grant ) as $user_id ) {
			if ( self::user_has( $user_id, $caps ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether one user holds every capability on this site.
	 *
	 * @param int      $user_id The user.
	 * @param string[] $caps    Capabilities.
	 */
	public static function user_has( int $user_id, array $caps ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		foreach ( $caps as $cap ) {
			if ( ! user_can( $user_id, (string) $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the call now running may change something every site of the
	 * network shares: all sites' object cache, the object-cache drop-in, its
	 * connection settings, the page-cache drop-in, the root .htaccess, or
	 * every table of the network.
	 *
	 * A site administrator's MCP connection acts for that one site, so it may
	 * not, and neither may their own dashboard request (signed_in_begin()):
	 * before #1081 the dashboard reached what MCP was refused. A real WP-CLI
	 * run, cron and other work no user asked for keep their behaviour, and a
	 * single site has nothing to share.
	 */
	public static function may_reach_network(): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		if ( self::$active || Mcp_Tools::in_dispatch() ) {
			return self::can( array( self::NETWORK_CAPABILITY ) );
		}
		if ( self::$signed_in > 0 && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			return $user <= 0 || self::user_has( $user, array( self::NETWORK_CAPABILITY ) );
		}
		return true;
	}

	/**
	 * The capabilities a network-wide change needs from the person an MCP
	 * call acts for: none on a single site.
	 *
	 * @return string[]
	 */
	public static function network_capabilities(): array {
		return is_multisite() ? array( self::NETWORK_CAPABILITY ) : array();
	}

	/**
	 * The refusal for a network-wide change the call's principal may not make.
	 *
	 * @param string $what    What the call would have changed, as a sentence fragment.
	 * @param string $instead What the caller can do instead, or ''.
	 */
	public static function network_refusal( string $what, string $instead = '' ): \WP_Error {
		$message = sprintf(
			/* translators: %s: what the refused call would have changed. */
			__( 'On a multisite network, %s reaches every site, so it needs a network administrator. The credential, approval or grant behind this call belongs to someone who cannot make it.', 'xspeed' ),
			$what
		);
		if ( '' !== $instead ) {
			$message .= ' ' . $instead;
		}
		$message .= self::ownerless_hint();
		return new \WP_Error(
			'capability_required',
			$message,
			array(
				'status'       => 403,
				'capabilities' => array( self::NETWORK_CAPABILITY ),
			)
		);
	}

	/**
	 * What to do when the refused call came over a token with no owner.
	 *
	 * A connection made before xSpeed recorded who minted its token acts for
	 * no one, so it is refused every network-wide change. The refusal alone
	 * did not say how to get out of that.
	 */
	private static function ownerless_hint(): string {
		if ( ! self::$active || self::$token_user > 0 || self::$approver > 0 ) {
			return '';
		}
		return ' ' . __( 'This connection\'s token was made before xSpeed recorded who made it, so it acts for no one. A network administrator can press Rotate under AI & agents › MCP Server for a token of their own.', 'xspeed' );
	}

	/**
	 * The refusal for a call whose principal lacks the capabilities.
	 *
	 * @param string[] $caps Capabilities the call needed.
	 */
	public static function refusal( array $caps ): \WP_Error {
		return new \WP_Error(
			'capability_required',
			__( 'On a multisite network this change needs a network administrator. The credential, approval or grant behind this call belongs to someone who cannot make it.', 'xspeed' ) . self::ownerless_hint(),
			array(
				'status'       => 403,
				'capabilities' => array_values( array_map( 'strval', $caps ) ),
			)
		);
	}
}
