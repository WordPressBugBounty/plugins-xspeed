<?php
/**
 * "Upgrade permission" from xSpeed Hub (#665, #958).
 *
 * A site connected before the Hub could manage plugins holds no grant key
 * (Hub_Grant_Key). The key travels only in the attach callback, which needs
 * a site admin in a browser, so the Hub sends the person here:
 *
 *   wp-admin/admin-post.php?action=xspeed_hub_permission_upgrade&state=…&return=…
 *
 * This checks that the person is an administrator (a network administrator
 * on multisite, the only kind a grant key is kept for) and that the link was
 * started from the Hub account their own link here names, then sends them on
 * to the Hub's attach page with a fresh signed nonce, passing `state` and
 * `return` through unchanged. There is no WordPress nonce: the Hub's state is
 * the CSRF guard. It is single use, bound to the Hub user, workspace and
 * site, and checked by the Hub, so this page cannot approve anything by
 * itself. The `account` check binds the flow to the admin who is already
 * connected: a link made from someone else's Hub account stops here, even if
 * this browser is signed in to that account on the Hub. The attach callback
 * that follows stores the key as on any connect.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

use XSpeed\Request_Token;

final class Hub_Permission_Upgrade {

	/** The admin-post action the Hub links to. */
	public const ACTION = 'xspeed_hub_permission_upgrade';

	/**
	 * Sent with every answer from this action. A release without the action
	 * still answers admin-post.php, with an empty page, so the Hub probes for
	 * this header before it sends a person here.
	 */
	public const MARKER_HEADER = 'X-XSpeed-Permission-Upgrade';

	/** The Hub's state: 32 bytes, base64url without padding. */
	private const STATE_PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

	/** Hook the action. Called from McpModule::boot(). */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'handle_signed_out' ) );
	}

	/**
	 * The state and return URL from the request, exactly as sent. Read-only:
	 * the values are only passed on to the Hub, which checks them. A value
	 * that is not already in its exact shape reads as '' so it fails
	 * validation like any other bad link. Nothing is repaired: a state in
	 * `<b>` tags or with a trailing newline was once stripped into a valid
	 * one and sent through login or to attach (#958 QA round 6). An array
	 * (`return[]=…`) also reads as ''; esc_url_raw() on an array is a fatal.
	 *
	 * @return array{state:string,return:string,account:string}
	 */
	public static function request_args(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the Hub's single-use state is the CSRF guard; nothing here changes the site.
		$get = $_GET;
		return array(
			'state'   => Request_Token::field( $get, 'state', self::STATE_PATTERN ),
			'return'  => self::exact_url( isset( $get['return'] ) ? wp_unslash( $get['return'] ) : '' ),
			'account' => self::exact_email( isset( $get['account'] ) ? wp_unslash( $get['account'] ) : '' ),
		);
	}

	/**
	 * The Hub account's email when sanitize_email() would leave it as it is
	 * and it is an email, '' otherwise.
	 *
	 * @param mixed $email The value as sent, already unslashed.
	 */
	private static function exact_email( $email ): string {
		if ( ! is_string( $email ) || 1 !== preg_match( '/\A[^\s<>"\x00-\x1f\x7f]{3,254}\z/', $email ) ) {
			return '';
		}
		return sanitize_email( $email ) === $email && is_email( $email ) ? $email : '';
	}

	/**
	 * The URL when esc_url_raw() would leave it as it is, '' otherwise.
	 *
	 * @param mixed $url The value as sent, already unslashed.
	 */
	private static function exact_url( $url ): string {
		if ( ! is_string( $url ) || 1 !== preg_match( '/\A[^\s<>"\x00-\x1f\x7f]+\z/', $url ) ) {
			return '';
		}
		return esc_url_raw( $url ) === $url ? $url : '';
	}

	/**
	 * Whether the link carries a well-formed state and a return URL on the Hub.
	 *
	 * @param array{state?:string,return?:string} $args From request_args().
	 */
	public static function is_valid( array $args ): bool {
		return 1 === preg_match( self::STATE_PATTERN, (string) ( $args['state'] ?? '' ) ) && self::is_hub_url( (string) ( $args['return'] ?? '' ) );
	}

	/** Whether a URL is on the configured Hub's origin (scheme, host and port). */
	public static function is_hub_url( string $url ): bool {
		$hub  = wp_parse_url( Mcp_Hub::hub_url() );
		$part = wp_parse_url( $url );
		if ( ! is_array( $hub ) || ! is_array( $part ) || empty( $part['host'] ) || empty( $part['scheme'] ) ) {
			return false;
		}
		$origin = static function ( array $u ): string {
			$scheme = strtolower( (string) ( $u['scheme'] ?? '' ) );
			$port   = isset( $u['port'] ) ? (int) $u['port'] : ( 'https' === $scheme ? 443 : 80 );
			return $scheme . '://' . strtolower( (string) ( $u['host'] ?? '' ) ) . ':' . $port;
		};
		return in_array( strtolower( (string) $part['scheme'] ), array( 'http', 'https' ), true ) && $origin( $hub ) === $origin( $part );
	}

	/**
	 * What to do with this request: send the admin to the Hub, or stop with
	 * a sentence. Kept apart from handle() so it can be tested without exit.
	 *
	 * @param array{state:string,return:string} $args From request_args().
	 * @return array{redirect?:string,message?:string,status?:int,link?:string}
	 */
	public static function decide( array $args ): array {
		// The link first, so a bad link reads the same to everyone, signed in
		// or out and whatever their role (#958 QA round 4).
		if ( ! self::is_valid( $args ) ) {
			return array(
				'message' => self::invalid_message(),
				'status'  => 400,
			);
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return array(
				'message' => __( 'Only an administrator of this site can upgrade the Hub permission.', 'xspeed' ),
				'status'  => 403,
				// Lets the Hub record this site and go on to the next one.
				'link'    => self::error_link( $args, 'not_admin' ),
			);
		}
		if ( Mcp_Hub::is_local_site() ) {
			return array(
				'message' => __( 'xSpeed Hub cannot reach a local site, so it cannot manage plugins here.', 'xspeed' ),
				'status'  => 400,
			);
		}
		if ( is_multisite() && ! is_super_admin() ) {
			return array(
				'message' => __( 'On a multisite network only a network administrator can let xSpeed Hub manage plugins.', 'xspeed' ),
				'status'  => 403,
				'link'    => self::error_link( $args, 'not_network_admin' ),
			);
		}
		$linked = Mcp_Hub::linked_account( get_current_user_id() );
		if ( '' === $linked ) {
			return array(
				'message' => __( 'Your account on this site is not connected to xSpeed Hub. Connect it from the xSpeed dashboard first.', 'xspeed' ),
				'status'  => 409,
				'link'    => self::error_link( $args, 'not_linked' ),
			);
		}
		if ( '' === $args['account'] || strtolower( $linked ) !== strtolower( $args['account'] ) ) {
			return array(
				// Name the account this admin is connected to, so a person with two
				// Hub logins knows which one to use (xspeed-hub#788). Only their own
				// link is shown; the link's account came from the URL and is not.
				'message' => sprintf(
					/* translators: %s: the xSpeed Hub account email this user is connected to. */
					__( 'This link was started from a different xSpeed Hub account. Your account here is connected to xSpeed Hub as %s. Sign in to xSpeed Hub with that account and upgrade from there, or connect this site to the other account from the xSpeed dashboard. Nothing was changed.', 'xspeed' ),
					$linked
				),
				'status'  => 409,
				'link'    => self::error_link( $args, 'account_mismatch' ),
			);
		}
		return array(
			'redirect' => Mcp_Hub::attach_url(
				'',
				array(
					'upgrade_state'  => $args['state'],
					'upgrade_return' => $args['return'],
				)
			),
		);
	}

	/**
	 * The Hub's return URL with the outcome, so it can record this site and
	 * go on to the next one.
	 *
	 * @param array{state:string,return:string} $args From request_args().
	 * @param string                            $code The reason.
	 */
	private static function error_link( array $args, string $code ): string {
		return add_query_arg(
			array(
				'upgrade_state' => rawurlencode( $args['state'] ),
				'upgrade_error' => $code,
			),
			$args['return']
		);
	}

	/** admin_post_{action}: a signed-in user. */
	public static function handle(): void {
		self::send_marker();
		$next = self::decide( self::request_args() );
		if ( isset( $next['redirect'] ) ) {
			// The Hub is a different host, so wp_safe_redirect() would refuse it.
			wp_redirect( $next['redirect'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the Hub URL is our own constant or the XSPEED_HUB_URL setting.
			exit;
		}
		$die = array( 'response' => (int) ( $next['status'] ?? 400 ) );
		if ( isset( $next['link'] ) ) {
			$die['link_url']  = esc_url( $next['link'] );
			$die['link_text'] = __( 'Back to xSpeed Hub', 'xspeed' );
		}
		wp_die( esc_html( (string) ( $next['message'] ?? '' ) ), esc_html__( 'xSpeed Hub', 'xspeed' ), $die );
	}

	/**
	 * Where a signed-out person comes back to after the WordPress login: this
	 * same action, with the state and return URL encoded again.
	 */
	public static function login_return_url(): string {
		$args = self::request_args();
		$query = array(
			'action' => self::ACTION,
			'state'  => rawurlencode( $args['state'] ),
			'return' => rawurlencode( $args['return'] ),
		);
		if ( '' !== $args['account'] ) {
			$query['account'] = rawurlencode( $args['account'] );
		}
		return add_query_arg( $query, admin_url( 'admin-post.php' ) );
	}

	/**
	 * admin_post_nopriv_{action}: WordPress login first, then back here. A
	 * link that could never pass stops now with the page a signed-in admin
	 * would get, rather than sending the person through the login for it.
	 */
	public static function handle_signed_out(): void {
		self::send_marker();
		if ( ! self::is_valid( self::request_args() ) ) {
			self::die_invalid();
		}
		wp_safe_redirect( wp_login_url( self::login_return_url() ) );
		exit;
	}

	/** Mark the response, before wp_die() or a redirect sends anything. */
	private static function send_marker(): void {
		if ( ! headers_sent() ) {
			header( self::MARKER_HEADER . ': 1' );
		}
	}

	/** What a person with a link that is not valid reads. */
	private static function invalid_message(): string {
		return __( 'This upgrade link is not valid. Start it again from xSpeed Hub.', 'xspeed' );
	}

	/** The 400 page for a link that is not valid, signed in or out. */
	private static function die_invalid(): void {
		wp_die(
			esc_html( self::invalid_message() ),
			esc_html__( 'xSpeed Hub', 'xspeed' ),
			array( 'response' => 400 )
		);
	}
}
