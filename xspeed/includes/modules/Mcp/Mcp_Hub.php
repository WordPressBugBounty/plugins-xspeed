<?php
/**
 * xSpeed Hub — the site side of the multi-site hub attach flow.
 *
 * The Hub (xspeedcache.com) lets one AI connection manage many sites. A
 * site is always attached FROM the plugin (the admin has proof of
 * ownership here). Two methods, both surfaced in the MCP Server panel's
 * "xSpeed Hub" card:
 *
 *   Method 1 — Token: the plugin surfaces this site's URL + its MCP
 *   `site_token`; the admin pastes both into their xspeedcache.com
 *   account. The Hub then presents that token back to us on every call
 *   (X-XSpeed-MCP-Token, validated by Mcp_Auth) — identical to the
 *   per-site broker credential, so nothing new is trusted.
 *
 *   Method 2 — OAuth (one click): redirect to the Hub to log in + approve.
 *   Lands with the OAuth front door (Phase 4). Not wired here yet.
 *
 * This class holds ONLY the hub-link bookkeeping (which account this site
 * reports being attached to, for the panel's status line). The credential
 * itself is the existing Mcp_Pairing::site_token() — we do not mint a
 * second secret.
 *
 * State lives in its own option so it is orthogonal to the per-site
 * pairing state (disconnecting one never disturbs the other).
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

use XSpeed\Score_Store;

final class Mcp_Hub {

	/** Option key holding hub-link state (separate from pairing state). */
	public const OPTION = 'xspeed_module_mcp_hub';

	/** Per-user meta key holding THIS admin's hub connection state. A WP site
	 * can have many admins, each managing it from their own hub account, so
	 * the connection is per-user, not site-wide. On multisite user meta is
	 * shared by the network, so the key carries the blog's table prefix
	 * (link_key()): a link made on one site says nothing about another. */
	public const USER_META = 'xspeed_hub_link';

	/** Per-blog marker: the network-wide links from before link_key() were sorted out here. */
	public const LINKS_MIGRATED_OPTION = 'xspeed_hub_links_per_blog';

	/**
	 * Site-level mirror of "any admin attached" — '1'/'0'. Maintained by
	 * every attach/detach path so the public scan-signals route answers from
	 * one option row instead of scanning users. See site_attached().
	 */
	public const SITE_ATTACHED_OPTION = 'xspeed_hub_site_attached';

	/*
	 * What proved a link, stored as `proof` in the hub-link meta. A link
	 * without one came from the Hub answering by URL alone, which another
	 * install on the same local URL also gets (xspeed-hub#370).
	 */

	/** Our own signed attach nonce came back. */
	public const PROOF_NONCE = 'nonce';

	/** A connect code the Hub started was redeemed with its PKCE verifier. */
	public const PROOF_CODE = 'code';

	/** The Hub matched this site's own token (`verified: true`). */
	public const PROOF_HUB = 'hub';

	/** Default hub dashboard base — where the user manages their account. */
	public const DEFAULT_HUB_URL = 'https://app.xspeedcache.com';

	/**
	 * The hub dashboard base URL. Overridable via the XSPEED_HUB_URL
	 * constant (wp-config.php) and the `xspeed_hub_url` filter so dev /
	 * self-hosted deployments can point elsewhere.
	 */
	public static function hub_url(): string {
		$url = self::DEFAULT_HUB_URL;
		if ( defined( 'XSPEED_HUB_URL' ) && is_string( constant( 'XSPEED_HUB_URL' ) ) && '' !== constant( 'XSPEED_HUB_URL' ) ) {
			$url = (string) constant( 'XSPEED_HUB_URL' );
		}
		/** Filter the xSpeed Hub base URL. */
		$url = (string) apply_filters( 'xspeed_hub_url', $url );
		return untrailingslashit( $url );
	}

	/**
	 * Hub-link state for the CURRENT admin (per-user). Falls back to the legacy
	 * site-wide option for sites attached before the per-user migration, so an
	 * existing connection still shows until re-attached.
	 *
	 * @param int|null $user_id Which user (defaults to the current user).
	 * @return array{attached:bool,account_email:string,attached_at:int}
	 */
	public static function state( ?int $user_id = null ): array {
		$user_id = $user_id ?? get_current_user_id();
		$stored  = $user_id ? self::read_link( $user_id ) : array();

		// Backward-compat: fall back to the old site-wide option if this user
		// has no per-user record yet (pre-1.1 attach).
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			$legacy = get_option( self::OPTION, array() );
			$stored = is_array( $legacy ) ? $legacy : array();
		}

		return array(
			'attached'      => ! empty( $stored['attached'] ),
			'account_email' => isset( $stored['account_email'] ) ? (string) $stored['account_email'] : '',
			'attached_at'   => isset( $stored['attached_at'] ) ? (int) $stored['attached_at'] : 0,
		);
	}

	/**
	 * Site-level Hub answer: is ANY admin on this site attached?
	 *
	 * `state()` is per-user because the attach credential belongs to the
	 * admin who approved it — but "is this SITE managed through the Hub" is
	 * a site-level fact, and it is what the public scan-signals route
	 * reports. The answer is a mirror option maintained by every attach and
	 * detach path, so the unauthenticated route reads one option row and
	 * never scans users. A bounded user scan was the first implementation
	 * and it answered WRONGLY: WP_User_Query orders by user_login, so an
	 * attached admin sorting past the bound was invisible.
	 *
	 * Sites attached before the mirror existed have no option row yet; that
	 * one absent-row case recomputes (over only the users carrying the
	 * hub-link meta — a handful of admins, never the whole user table) and
	 * writes the mirror, so the scan runs once per site ever.
	 *
	 * The answer does not depend on the linked admin still being able to
	 * manage options. It drives the token push, the scan notices and whether
	 * xSpeed Scan reports are unlisted, and the Hub still holds a working
	 * connection after a demotion. Only the grant key needs a capable admin,
	 * and reading the key checks that itself (#958 review).
	 *
	 * @return bool
	 */
	public static function site_attached(): bool {
		$legacy = get_option( self::OPTION, array() );
		if ( is_array( $legacy ) && ! empty( $legacy['attached'] ) ) {
			return true;
		}
		$mirror = get_option( self::SITE_ATTACHED_OPTION, false );
		if ( false !== $mirror ) {
			return '1' === $mirror;
		}
		return self::refresh_site_attached();
	}

	/**
	 * Whether this user's Hub link counts for the grant key: they carry an
	 * attached link here and can still manage options here. On multisite
	 * they must also be a network administrator, because the key signs
	 * plugin changes every site in the network runs.
	 *
	 * @param int $user_id The user.
	 */
	public static function link_counts( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$stored = self::read_link( $user_id );
		if ( ! is_array( $stored ) || empty( $stored['attached'] ) || ! user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		return ! is_multisite() || is_super_admin( $user_id );
	}

	/**
	 * The user-meta key holding Hub links for a blog: the plain key on a
	 * single site, the blog-prefixed one on multisite.
	 *
	 * @param int $blog_id Blog; 0 for the current one.
	 */
	public static function link_key( int $blog_id = 0 ): string {
		if ( ! is_multisite() ) {
			return self::USER_META;
		}
		global $wpdb;
		$prefix = is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' )
			? (string) $wpdb->get_blog_prefix( $blog_id > 0 ? $blog_id : null )
			: '';
		return $prefix . self::USER_META;
	}

	/**
	 * The Hub account email this user's own link on this site names; '' when
	 * they have no attached link here. Unlike state(), the old site-wide
	 * record does not count: it belongs to no one in particular.
	 *
	 * @param int $user_id The user.
	 */
	public static function linked_account( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$stored = self::read_link( $user_id );
		if ( ! is_array( $stored ) || empty( $stored['attached'] ) ) {
			return '';
		}
		return isset( $stored['account_email'] ) ? (string) $stored['account_email'] : '';
	}

	/**
	 * One user's Hub link on this site, raw.
	 *
	 * @param int $user_id The user.
	 * @return mixed
	 */
	private static function read_link( int $user_id ) {
		self::migrate_links();
		return get_user_meta( $user_id, self::link_key(), true );
	}

	/**
	 * Delete one user's Hub link on a site.
	 *
	 * @param int $user_id The user.
	 * @param int $blog_id Blog; 0 for the current one.
	 */
	private static function delete_link( int $user_id, int $blog_id = 0 ): void {
		delete_user_meta( $user_id, self::link_key( $blog_id ) );
	}

	/**
	 * Move the network-wide links written before link_key() to this site,
	 * once per site.
	 *
	 * The old key did not say which site a link was made on. Only a site
	 * whose own attached mirror recorded an attach could have had one, so
	 * the links are copied only there, and only for users who still belong
	 * to it. Elsewhere they are dropped; the admin connects that site again.
	 * The old key stays for the other sites still to sort theirs out.
	 */
	private static function migrate_links(): void {
		static $done = array();
		if ( ! is_multisite() ) {
			return;
		}
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( isset( $done[ $blog ] ) ) {
			return;
		}
		$done[ $blog ] = true;
		if ( '1' === get_option( self::LINKS_MIGRATED_OPTION, '' ) ) {
			return;
		}
		if ( '1' === get_option( self::SITE_ATTACHED_OPTION, false ) ) {
			$key   = self::link_key();
			$users = get_users(
				array(
					'meta_key' => self::USER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- scans only the few rows carrying this meta, once per site.
					'fields'   => 'ids',
					'blog_id'  => 0,
				)
			);
			foreach ( $users as $user_id ) {
				$user_id = (int) $user_id;
				$legacy  = get_user_meta( $user_id, self::USER_META, true );
				if ( ! is_array( $legacy ) || empty( $legacy['attached'] ) || '' !== get_user_meta( $user_id, $key, true ) ) {
					continue;
				}
				if ( ! is_super_admin( $user_id ) && ! is_user_member_of_blog( $user_id ) ) {
					continue;
				}
				update_user_meta( $user_id, $key, $legacy );
			}
		}
		update_option( self::LINKS_MIGRATED_OPTION, '1', false );
	}

	/**
	 * Whether any user carrying the hub-link meta has a link that counts.
	 * Unlike site_attached(), the old site-wide record does not count: it has
	 * no user whose access could be checked.
	 */
	public static function admin_link_exists(): bool {
		foreach ( self::linked_user_ids() as $user_id ) {
			if ( self::link_counts( $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The Hub accounts this site's administrators linked through an attach
	 * the site itself checked: the signed nonce came back (PROOF_NONCE) or a
	 * connect code was redeemed with its verifier (PROOF_CODE). Lowercased
	 * account emails, at most 20.
	 *
	 * A PROOF_HUB link is left out on purpose: it records whatever account
	 * the Hub matched to this site's token, and anyone holding the token can
	 * paste it into their own workspace. A link with no proof predates proofs
	 * and cannot say which. On a network only super admins count, because
	 * only they can install plugins on any blog, and plugin management is
	 * what these accounts are trusted with (xspeed-hub#732).
	 *
	 * @return string[]
	 */
	public static function admin_proven_accounts(): array {
		return array_keys( self::admin_proven_links() );
	}

	/**
	 * The administrator behind the first proven account: the owner a key
	 * delivered for these accounts is stored under, so on a network it is a
	 * super admin Hub_Grant_Key::owner_qualifies() accepts. 0 when none.
	 */
	public static function admin_proven_owner(): int {
		$links = self::admin_proven_links();
		return array() === $links ? 0 : (int) reset( $links );
	}

	/**
	 * Proven account email => the administrator who linked it, first link
	 * per account. See admin_proven_accounts().
	 *
	 * @return array<string,int>
	 */
	private static function admin_proven_links(): array {
		$multisite = function_exists( 'is_multisite' ) && is_multisite();
		$out       = array();
		foreach ( self::linked_user_ids() as $user_id ) {
			if ( ! self::link_counts( $user_id ) ) {
				continue;
			}
			if ( $multisite && ! ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) ) {
				continue;
			}
			$stored = get_user_meta( $user_id, self::USER_META, true );
			$proof  = is_array( $stored ) && is_string( $stored['proof'] ?? null ) ? $stored['proof'] : '';
			if ( self::PROOF_NONCE !== $proof && self::PROOF_CODE !== $proof ) {
				continue;
			}
			$email = strtolower( trim( is_string( $stored['account_email'] ?? null ) ? $stored['account_email'] : '' ) );
			if ( '' === $email || strlen( $email ) > 320 || 1 !== preg_match( '/\A[^@\s]+@[^@\s]+\z/', $email ) ) {
				continue;
			}
			if ( ! isset( $out[ $email ] ) ) {
				$out[ $email ] = (int) $user_id;
			}
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Users with an attached Hub link who belong to this site: members of
	 * the current blog, plus super admins on multisite, who manage every
	 * blog without being a member of it. get_users() alone lists only
	 * members, so a super admin's attach of a subsite they had not joined
	 * read as no link at all and the new key was deleted at once (#958
	 * review).
	 *
	 * @return int[]
	 */
	private static function linked_user_ids(): array {
		// Unbounded over users CARRYING the hub-link meta (the JOIN
		// restricts to those rows — a handful of admins, not the user
		// table). Deliberately no 'number' cap: a cap plus WP_User_Query's
		// user_login ordering is exactly the wrong-answer bug this mirror
		// replaced.
		self::migrate_links();
		$args = array(
			'meta_key' => self::link_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- scans only the few rows carrying this meta.
			'fields'   => 'ids',
		);
		$multisite = is_multisite();
		if ( $multisite ) {
			// Every blog's users; membership is checked below.
			$args['blog_id'] = 0;
		}
		$out = array();
		foreach ( get_users( $args ) as $user_id ) {
			$user_id = (int) $user_id;
			$stored  = get_user_meta( $user_id, self::link_key(), true );
			if ( ! is_array( $stored ) || empty( $stored['attached'] ) ) {
				continue;
			}
			if ( $multisite && ! is_super_admin( $user_id ) && ! is_user_member_of_blog( $user_id ) ) {
				continue;
			}
			$out[] = $user_id;
		}
		return $out;
	}

	/**
	 * Recompute the site-level attached mirror from the per-user records and
	 * persist it. Called by every path that changes attachment state, and
	 * lazily by site_attached() for pre-mirror installs.
	 *
	 * @return bool The recomputed answer.
	 */
	public static function refresh_site_attached(): bool {
		$legacy   = get_option( self::OPTION, array() );
		$user_ids = self::linked_user_ids();
		$linked   = array() !== array_filter( $user_ids, array( self::class, 'link_counts' ) );
		$attached = ( is_array( $legacy ) && ! empty( $legacy['attached'] ) ) || array() !== $user_ids;
		update_option( self::SITE_ATTACHED_OPTION, $attached ? '1' : '0', false );
		if ( ! $attached ) {
			// Every detach path ends here. A change made earlier in this
			// request must not go out once the site is detached.
			Plugins_Changed::forget();
		}
		// Every path that ends a link (disconnect, user deletion, removal from
		// a blog, demotion, the Hub saying not attached) lands here. With no
		// capable admin link left the Hub may no longer approve plugin
		// changes, so its key goes too. The site still reads attached while a
		// linked user remains, capable or not, as it did before keys existed.
		// The old site-wide record also counts as attached, but not for the
		// key: it names no user whose access could be checked, and keeping the key for it let old grants
		// work again after a promotion (#958 QA round 4). Promoting the user
		// back does not bring the key back: only a new attach carries one.
		if ( ! $linked ) {
			Hub_Grant_Key::clear();
		}
		return $attached;
	}

	/**
	 * A user's roles or capabilities changed (set_user_role, add_user_role,
	 * remove_user_role, revoked_super_admin, profile_update). Recompute
	 * when that user carries a Hub link, so demoting the last linked admin
	 * ends the Hub's permission exactly as deleting them does.
	 *
	 * @param int|mixed $user_id The user whose access changed.
	 */
	public static function handle_capability_change( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$stored = self::read_link( $user_id );
		if ( is_array( $stored ) && ! empty( $stored['attached'] ) ) {
			self::refresh_site_attached();
		}
	}

	/**
	 * added_, updated_ and deleted_user_meta: WP_User::add_cap(),
	 * remove_cap() and remove_all_caps() fire no role action; they only
	 * write the `{prefix}capabilities` meta.
	 *
	 * @param mixed  $meta_id  Unused.
	 * @param int    $user_id  The user.
	 * @param string $meta_key The meta key written.
	 */
	public static function handle_user_meta_change( $meta_id, $user_id, $meta_key ): void {
		unset( $meta_id );
		if ( is_string( $meta_key ) && 'capabilities' === substr( $meta_key, -12 ) ) {
			self::handle_capability_change( $user_id );
		}
	}

	/**
	 * A user is being removed from this site (multisite Users → Remove).
	 *
	 * remove_user_from_blog is core's ONLY removal action and it fires
	 * BEFORE WP drops the user — there is no post-removal hook — so a plain
	 * recompute here would still count the departing admin and keep the
	 * mirror stale. Clear their own hub-link record first (the right
	 * cleanup regardless: their attachment to this site is ending), then
	 * recompute over whoever remains, so a second attached admin keeps the
	 * site reading attached.
	 *
	 * @param int       $user_id The user being removed from the site.
	 * @param int|mixed $blog_id The site they leave; core has switched to it.
	 */
	public static function handle_user_removed( $user_id, $blog_id = 0 ): void {
		self::delete_link( (int) $user_id, is_numeric( $blog_id ) ? (int) $blog_id : 0 );
		self::refresh_site_attached();
	}

	/**
	 * Public snapshot for the dashboard "xSpeed Hub" card.
	 *
	 * Includes the paste-in values for Method 1 (this site's URL + token)
	 * and a link to the hub dashboard. The token is admin-only (the whole
	 * REST route is gated by manage_options in McpModule).
	 *
	 * @return array<string,mixed>
	 */
	public static function public_status( ?int $user_id = null ): array {
		$state    = self::state( $user_id );
		$is_local = self::is_local_site();
		return array(
			'attached'            => $state['attached'],
			'account_email'       => $state['account_email'],
			'attached_at'         => $state['attached_at'],
			'site_url'            => Mcp_Pairing::absolute( home_url( '/' ) ),
			// Method 1 paste-in credential — the existing per-site token.
			// Empty until generate_token() (or a per-site Connect) mints one.
			// Hidden from a site admin on multisite when it belongs to a
			// network administrator (Mcp_Pairing::may_hold()).
			'site_token'          => Mcp_Pairing::token_visible() ? Mcp_Pairing::site_token() : '',
			// True when that token exists but is withheld, so the panel can say
			// why instead of offering an empty Copy.
			'token_hidden'        => ! Mcp_Pairing::token_visible() && '' !== Mcp_Pairing::site_token(),
			'hub_url'             => self::hub_url(),
			// Where the user goes to paste the URL + token (Add site form).
			'add_site_url'        => self::hub_url() . '/sites/add',
			// Method 2 (OAuth attach) — one-click redirect with a fresh nonce.
			// None on a local site: the Hub refuses it (xspeed-hub#370).
			'attach_url'          => $is_local ? '' : self::attach_url(),
			// Non-public site: the Connect surfaces explain why it cannot
			// connect and point at this site's own MCP server instead.
			'is_local'            => $is_local,
			// Reasons this site should not be disconnected right now, so the
			// card can warn BEFORE the click rather than after the POST.
			'disconnect_blockers' => self::disconnect_blockers(),
		);
	}

	/**
	 * Reasons disconnecting this site would cost the owner something.
	 *
	 * Disconnect is not local bookkeeping: it POSTs to the Hub. Anything that
	 * stops working when the link goes — a feature this site drives THROUGH
	 * the Hub connection — is a fact only the feature knows, so this is a
	 * filter and nothing here knows what any blocker is about.
	 *
	 * A blocker is `array( 'code' => string, 'message' => string )`. `code`
	 * is a slug for the UI to key on; `message` is one sentence shown to the
	 * admin verbatim. Entries that are not that shape are dropped rather than
	 * repaired — a half-read warning is worse than none.
	 *
	 * @return array<int,array{code:string,message:string}>
	 */
	public static function disconnect_blockers(): array {
		$raw = apply_filters( 'xspeed_hub_disconnect_blockers', array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$code    = isset( $entry['code'] ) && is_scalar( $entry['code'] )
				? sanitize_key( (string) $entry['code'] )
				: '';
			$message = isset( $entry['message'] ) && is_scalar( $entry['message'] )
				? trim( wp_strip_all_tags( (string) $entry['message'] ) )
				: '';
			if ( '' === $code || '' === $message ) {
				continue;
			}
			$out[] = array(
				'code'    => $code,
				'message' => $message,
			);
		}

		return $out;
	}

	/**
	 * Method 1 — ensure a site_token exists and return the paste-in values.
	 *
	 * Reuses Mcp_Pairing::connect() so the Hub credential is the SAME token
	 * the per-site path uses (no second secret, no drift). Idempotent: if a
	 * token already exists it is reused, not rotated, so an already-attached
	 * hub keeps working.
	 *
	 * @return array<string,mixed> Public status including site_url + site_token.
	 */
	public static function generate_token(): array {
		if ( '' === Mcp_Pairing::site_token() ) {
			// Mint (read-write by default) so the token exists to hand over.
			Mcp_Pairing::connect( false );
		}
		// public_status() leaves the token out for an admin who may not hold it.
		return self::public_status();
	}

	/**
	 * Method 2 (OAuth attach) — the one-click flow.
	 *
	 * The admin clicks "Connect via OAuth" in the Hub tab. We mint a
	 * short-lived signed nonce and redirect the browser to the hub's
	 * /attach page carrying { site_url, nonce }. The hub (after the user
	 * logs into their account) calls BACK to this site's
	 * /xspeed/v1/mcp/attach with the nonce; verify_attach_nonce() checks
	 * it and hands the hub the site_token. Because the nonce is HMAC-signed
	 * with this site's secret AND minting is admin-only, only a site admin
	 * can start an attach — no token is ever pasted or shown.
	 */

	/** Nonce validity window (seconds). */
	private const NONCE_TTL = 600;

	/** Option-name prefix of a spent attach nonce (Request_Token::claim_once()). */
	private const NONCE_CLAIM_PREFIX = 'xspeed_hubnc_';

	/** An attach nonce as mint_attach_nonce() writes it: time.user.hmac. */
	public const ATTACH_NONCE_PATTERN = '/\A[0-9]{1,12}\.[0-9]{1,20}\.[a-f0-9]{64}\z/';

	/** Per-site signing secret for attach nonces (derived from WP salts). */
	private static function nonce_secret(): string {
		return wp_hash( 'xspeed_hub_attach|' . self::site_url_canonical() );
	}

	/** Canonical site URL used in the nonce + sent to the hub. */
	public static function site_url_canonical(): string {
		return untrailingslashit( home_url( '/' ) );
	}

	/**
	 * Heuristic: is this site NOT publicly reachable from the internet?
	 *
	 * The Hub refuses to attach such a site (xspeed-hub#370): it could never
	 * reach it, so the link stayed pending with nothing working, and a local
	 * URL such as wp.test is shared by other people's installs. The Connect
	 * surfaces hide Connect here and point at this site's own MCP server.
	 * The suffix list matches the Hub's isLocalSite(), so neither side
	 * refuses a site the other offers.
	 *
	 * True when the host is localhost, a local-dev TLD or a private or
	 * loopback IP, or a bare hostname on a site WP calls local.
	 */
	public static function is_local_site(): bool {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = strtolower( $host );

		if ( 'localhost' === $host ) {
			return true;
		}
		// Local-dev TLDs (sandbox .sb, Local by Flywheel .local, *.test) and
		// names that never resolve publicly. Not .dev: it is a public TLD.
		foreach ( array( '.sb', '.test', '.local', '.localhost', '.internal', '.lan', '.home', '.example', '.invalid' ) as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		// Loopback / private-range IP literal (10/8, 172.16/12, 192.168/16, 127/8).
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return ! filter_var(
				$host,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			);
		}

		/*
		 * WP_ENVIRONMENT_TYPE is deliberately NOT trusted on its own.
		 *
		 * It describes a WORKFLOW — local / development / staging /
		 * production — not whether the internet can reach this site. Plenty
		 * of real, publicly served sites are marked 'local' by their stack:
		 * our own xsdev.1wp.site does exactly that, and told every visitor
		 * "this site looks local" on a public HTTPS domain.
		 *
		 * The hostname above is the honest signal. This only corroborates it,
		 * for a site whose name gives nothing away (an IP-less internal
		 * hostname on a private network, say) — and only when the name is
		 * also not a public FQDN.
		 */
		if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			// A dotted name that resolves publicly is reachable whatever the
			// environment type claims; a bare hostname ("wordpress", "web")
			// is not resolvable from outside and genuinely is local.
			return false === strpos( $host, '.' );
		}

		return false;
	}

	/**
	 * Mint a signed, time-bound attach nonce. Format: <ts>.<uid>.<hmac>.
	 * Admin-only (the REST route that calls this is gated by manage_options).
	 * The minting admin's user ID is embedded so the (WP-userless) attach
	 * callback can record the connection PER-USER — each admin sees their own
	 * "Connected via <their account>" status.
	 */
	public static function mint_attach_nonce(): string {
		/*
		 * Deliberately does NOT create a credential.
		 *
		 * This used to call Mcp_Pairing::connect( false ) here so a site_token
		 * would exist "to hand over on the callback". But this runs on a READ:
		 * public_status() embeds attach_url(), attach_url() mints a nonce, and
		 * public_status() is what the dashboard bootstrap, the Overview, the
		 * MCP drawer and GET /mcp/hub all call. The result was that merely
		 * opening xSpeed established a live read-write MCP connection nobody
		 * asked for — the site reported `connected` before the user had gone
		 * anywhere near an AI client.
		 *
		 * The token is only ever CONSUMED in verify_attach_nonce(), which runs
		 * when the Hub calls back after the user has clicked through, signed in
		 * and approved. Minting it there keeps this function pure and keeps
		 * credential creation on a path the user actually walked. The nonce
		 * itself needs no token: nonce_secret() is derived from the site URL.
		 */
		$ts   = time();
		$uid  = get_current_user_id();
		$hmac = hash_hmac( 'sha256', $ts . '.' . $uid, self::nonce_secret() );
		return $ts . '.' . $uid . '.' . $hmac;
	}

	/**
	 * Verify an attach nonce (constant-time, within TTL). On success returns
	 * the paste-in values (site_url + site_token) plus the minting admin's
	 * user ID; on failure returns null. Called by the token-authless
	 * /mcp/attach route. Works once per nonce.
	 *
	 * @return array{site_url:string,site_token:string,user_id:int}|null
	 */
	public static function verify_attach_nonce( string $nonce ): ?array {
		$uid = self::check_attach_nonce( $nonce );
		if ( null === $uid ) {
			return null;
		}

		/*
		 * One credential per nonce. The nonce rides in a browser URL (history,
		 * referrer, logs) and stays signed for NONCE_TTL, so without this
		 * anyone who saw it could call /mcp/attach in that window and get the
		 * site token. The marker outlives the nonce, so it is never re-usable.
		 */
		// A marker from before the atomic claim still spends its nonce.
		if ( false !== get_transient( 'xspeed_hubn_' . hash( 'sha256', $nonce ) ) ) {
			return null;
		}
		// Claimed with one INSERT, so two callbacks racing with the same
		// nonce cannot both read "unspent" and both get the token.
		if ( ! \XSpeed\Request_Token::claim_once( self::NONCE_CLAIM_PREFIX, $nonce, 2 * self::NONCE_TTL ) ) {
			return null;
		}

		return self::grant_attach_credential( $uid );
	}

	/**
	 * The minting admin's user id when the nonce is ours, signed and unexpired;
	 * null otherwise. Hands out nothing, so the browser-return handler can
	 * use it after the Hub has already spent the nonce on the callback.
	 */
	public static function check_attach_nonce( string $nonce ): ?int {
		if ( 1 !== preg_match( self::ATTACH_NONCE_PATTERN, $nonce ) ) {
			return null;
		}
		$parts = explode( '.', $nonce, 3 );
		if ( 3 !== count( $parts ) ) {
			return null;
		}
		list( $ts, $uid, $hmac ) = $parts;
		if ( ! ctype_digit( (string) $ts ) || ! ctype_digit( (string) $uid ) ) {
			return null;
		}
		if ( abs( time() - (int) $ts ) > self::NONCE_TTL ) {
			return null; // expired
		}
		$expected = hash_hmac( 'sha256', $ts . '.' . $uid, self::nonce_secret() );
		if ( ! hash_equals( $expected, (string) $hmac ) ) {
			return null; // bad signature
		}
		return (int) $uid;
	}

	/**
	 * Hand the Hub this site's credential, once an attach has been proved:
	 * by a valid nonce (verify_attach_nonce()) or by a redeemed connect code
	 * (Mcp_Hub_Connect::redeem_code()).
	 *
	 * @param int $user_id The admin who started or approved the attach.
	 * @return array{site_url:string,site_token:string,user_id:int}
	 */
	public static function grant_attach_credential( int $user_id ): array {
		/*
		 * Only NOW mint the credential the callback hands over — after a valid
		 * nonce or a redeemed connect code has proved an admin went through the
		 * Hub and approved. This is the one point in the attach flow where the
		 * user has unambiguously asked to connect, so it is where the token is
		 * created; minting it earlier (at nonce time) meant a page render could
		 * do it. An invalid nonce or code never reaches this.
		 *
		 * connect() reuses an existing token, so a re-attach or a duplicate
		 * callback is idempotent and never rotates a paired client's secret.
		 */
		if ( '' === Mcp_Pairing::site_token() ) {
			Mcp_Pairing::connect( false, $user_id );
		} elseif ( ! Mcp_Pairing::may_hold( $user_id ) ) {
			/*
			 * On multisite the token belongs to a network administrator and
			 * acts with their authority. A site admin's attach must not hand
			 * it to their Hub, so they get a token of their own. That ends
			 * the old token's clients, as Rotate would.
			 */
			Mcp_Pairing::rotate( null, $user_id );
		}

		/*
		 * The Hub checks the token it is about to receive by calling this
		 * site with it. If its earlier checks with an old token locked it out,
		 * that check gets a 429 and the Hub keeps the old token, so the site
		 * could never be connected again. An admin started this attach; let
		 * every client try again.
		 */
		Mcp_Rate_Limiter::reset_all();

		return array(
			'site_url'   => self::site_url_canonical(),
			'site_token' => Mcp_Pairing::site_token(),
			'user_id'    => $user_id,
		);
	}

	/**
	 * The URL to redirect the admin to for OAuth attach. Carries the site
	 * URL + a fresh nonce; the hub reads these, logs the user in, and calls
	 * back to confirm.
	 */
	/**
	 * Self-heal: ask the Hub whether THIS site (by its own token) is attached,
	 * and reconcile the local per-user state. This makes the "Connected" badge
	 * reliable even if the attach callback never fired (failed/slow/cached) —
	 * the Hub is the source of truth. Cached in a short transient so the panel
	 * doesn't make an outbound call on every render.
	 *
	 * @param bool $force Skip the cache (e.g. right after a Connect attempt).
	 */
	public static function reconcile_with_hub( bool $force = false ): void {
		$token = Mcp_Pairing::site_token();
		if ( '' === $token ) {
			return; // no token minted yet → definitely not attached
		}

		$cache_key = 'xspeed_hub_reconcile';
		if ( ! $force && false !== get_transient( $cache_key ) ) {
			return; // reconciled recently
		}

		$url  = add_query_arg(
			array( 'site_url' => rawurlencode( self::site_url_canonical() ) ),
			self::hub_url() . '/api/site/attached'
		);
		$resp = wp_remote_get(
			$url,
			array(
				'timeout'     => 8,
				// The site token is a bearer for this site's whole Hub link, and
				// it rides in a header — WordPress re-sends headers on a
				// redirect, so following one would hand the token to whatever
				// host the response points at. Nothing legitimate about the Hub
				// answers with a 3xx, so treat one as the failure it is.
				'redirection' => 0,
				'headers'     => array( 'X-XSpeed-Site-Token' => $token ),
			)
		);
		// Cache for 5 min regardless — don't hammer the Hub on transient errors.
		set_transient( $cache_key, 1, 5 * MINUTE_IN_SECONDS );

		if ( is_wp_error( $resp ) || 200 !== wp_remote_retrieve_response_code( $resp ) ) {
			return; // leave local state as-is on any error
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $body ) ) {
			return;
		}

		$uid = get_current_user_id();
		if ( empty( $body['attached'] ) && $uid && ! empty( self::state( $uid )['attached'] ) && self::keep_link_after_resync() ) {
			return;
		}
		$verified = $body['verified'] ?? null;
		if ( ! empty( $body['attached'] ) && false === $verified ) {
			/*
			 * The Hub matched a pending row by URL only. Another install on
			 * the same local URL (wp.test, localhost) gets the same answer, so
			 * it proves nothing about this site and carries no email. A link
			 * recorded from that answer before the Hub said so holds another
			 * person's email, and goes. (xspeed-hub#370)
			 */
			if ( $uid ) {
				self::drop_unproven_link( $uid );
			}
		} elseif ( ! empty( $body['attached'] ) ) {
			// Any sync in flight has landed; the next mismatch deserves a new one.
			delete_transient( self::RESYNC_SENT );
			// The Hub says attached — mark THIS admin connected if not already.
			// A Hub from before #370 sends no `verified`, so no proof is stored.
			$state = self::state( $uid );
			if ( empty( $state['attached'] ) ) {
				self::mark_attached( (string) ( $body['account_email'] ?? '' ), $uid, true === $verified ? self::PROOF_HUB : '' );
			} elseif ( true === $verified && isset( $body['account_emails'] ) && is_array( $body['account_emails'] ) ) {
				self::heal_account_email( $uid, $state['account_email'], $body['account_emails'] );
			}
		} elseif ( $uid ) {
			// The Hub says NOT attached (e.g. removed on the dashboard) — clear
			// any stale local "connected" so the badge doesn't lie.
			$state = self::state( $uid );
			if ( ! empty( $state['attached'] ) ) {
				self::delete_link( $uid );
				self::refresh_site_attached();
			}
		}
	}

	/**
	 * Replace a stored Hub account email that WordPress damaged on an older
	 * connect.
	 *
	 * The Hub used to give a second workspace the owner's address with
	 * `+ws<id>` after the domain. sanitize_email() drops that `+`, so the site
	 * showed the result as "Connected as" and sent it back to scope a detach.
	 * The Hub now lists `local+ws<id>@domain`. Only an exact damaged form of
	 * exactly one listed address is replaced, so a stranger's address can
	 * never be adopted. The record keeps everything else, including its proof.
	 *
	 * @param int          $user_id    The admin whose link is checked.
	 * @param string       $stored     The email state() returned for them.
	 * @param array<mixed> $hub_emails The Hub's current addresses for this site.
	 */
	private static function heal_account_email( int $user_id, string $stored, array $hub_emails ): void {
		$healed = self::undamaged_hub_email( $stored, $hub_emails );
		if ( '' === $healed ) {
			return;
		}

		$record = $user_id ? get_user_meta( $user_id, self::USER_META, true ) : array();
		if ( is_array( $record ) && ! empty( $record ) ) {
			$record['account_email'] = $healed;
			update_user_meta( $user_id, self::USER_META, $record );
			return;
		}

		// state() fell back to the site-wide record, so that is where the
		// damaged address lives.
		$legacy = get_option( self::OPTION, array() );
		if ( is_array( $legacy ) && ! empty( $legacy['attached'] ) ) {
			$legacy['account_email'] = $healed;
			update_option( self::OPTION, $legacy );
		}
	}

	/**
	 * The one Hub address that `$stored` is a damaged copy of, or ''.
	 *
	 * For a Hub address `local+ws<id>@domain` the damaged copies are
	 * `local@domain+ws<id>` (the old address as the Hub sent it) and
	 * `local@domainws<id>` (what sanitize_email() made of it). Case is ignored.
	 *
	 * @param string       $stored     The stored email.
	 * @param array<mixed> $hub_emails The Hub's current addresses for this site.
	 * @return string
	 */
	private static function undamaged_hub_email( string $stored, array $hub_emails ): string {
		$stored = strtolower( $stored );
		if ( '' === $stored ) {
			return '';
		}

		$matches = array();
		foreach ( $hub_emails as $hub_email ) {
			if ( ! is_string( $hub_email ) ) {
				continue;
			}
			$key = strtolower( $hub_email );
			if ( $key === $stored ) {
				return ''; // Already correct.
			}
			if ( ! preg_match( '/^(.+)\+ws([^@+]+)@([^@]+)$/', $key, $m ) ) {
				continue;
			}
			$base = $m[1] . '@' . $m[3];
			if ( $stored === $base . 'ws' . $m[2] || $stored === $base . '+ws' . $m[2] ) {
				$matches[ $key ] = $hub_email;
			}
		}
		if ( 1 !== count( $matches ) ) {
			return '';
		}

		$healed = sanitize_email( (string) reset( $matches ) );
		return strtolower( $healed ) === (string) key( $matches ) ? $healed : '';
	}

	/**
	 * Clear this admin's hub link if nothing proved it.
	 *
	 * Links recorded before proof was stored also have none, so a genuine
	 * local link made before then is cleared once and the admin connects
	 * again. The legacy site-wide option is left alone: reconcile never
	 * wrote it.
	 *
	 * @param int $user_id The admin whose link is checked.
	 */
	private static function drop_unproven_link( int $user_id ): void {
		$stored = self::read_link( $user_id );
		if ( ! is_array( $stored ) || empty( $stored['attached'] ) || ! empty( $stored['proof'] ) ) {
			return;
		}
		self::delete_link( $user_id );
		self::refresh_site_attached();
	}

	/**
	 * When the last token sync was sent (unix time), kept for 30 minutes so
	 * reconcile sends at most one sync per window.
	 */
	private const RESYNC_SENT = 'xspeed_hub_resync_sent';

	/** How long the Hub gets to check a synced token before its silence counts. */
	private const RESYNC_GRACE = 2 * MINUTE_IN_SECONDS;

	/**
	 * Send this site's current token to the Hub.
	 *
	 * The Hub keeps a copy of the token and presents it on every call. Rotate,
	 * a Connect after Disconnect, or a reinstall replace the token here but
	 * not there, and every Hub check then failed with "token invalid" until
	 * the site was attached again.
	 *
	 * The Hub answers straight away (202) and checks the token afterwards by
	 * calling this site with it. It stores the token only if this site
	 * accepts it as the pairing token, so waiting here never holds a PHP
	 * worker the Hub's check needs.
	 *
	 * Only for a site that was attached: an unattached site makes no call.
	 *
	 * @return int The Hub's HTTP status, or 0 when no call was made or it failed.
	 */
	public static function push_token_to_hub(): int {
		$token = Mcp_Pairing::site_token();
		if ( '' === $token || ! self::site_attached() ) {
			return 0;
		}
		// The Hub checks this token by calling back with it. Its failures with
		// the old token must not lock that check out (see verify_attach_nonce()).
		Mcp_Rate_Limiter::reset_all();
		$resp = wp_remote_post(
			self::hub_url() . '/api/site/token',
			array(
				'timeout'     => 5,
				// Like every other Hub call: a redirect would carry the
				// site token to wherever it points. (#1065)
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'        => 'application/json',
					'X-XSpeed-Site-Token' => $token,
				),
				'body'        => wp_json_encode( array( 'site_url' => self::site_url_canonical() ) ),
			)
		);
		return is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );
	}

	/** Mcp_Pairing::TOKEN_CHANGED_ACTION listener. */
	public static function on_token_changed(): void {
		$code = self::push_token_to_hub();
		if ( $code >= 200 && $code < 300 ) {
			set_transient( self::RESYNC_SENT, time(), 30 * MINUTE_IN_SECONDS );
		}
		delete_transient( 'xspeed_hub_reconcile' );
	}

	/**
	 * The Hub no longer recognises this site's token, but this admin's link
	 * says attached. Decide whether the link stands.
	 *
	 * Only a 404 means the Hub has dropped the site. A timeout, a 429 or a
	 * 5xx says nothing about the link, and clearing it on those is how a
	 * connected site used to lose its badge. The Hub checks a synced token
	 * after it answers, so a sync sent in the last RESYNC_GRACE seconds is
	 * still pending. One sent earlier that has not restored the link ends
	 * it, so a site the Hub will not accept does not show Connected for ever.
	 *
	 * @return bool True to keep the link.
	 */
	private static function keep_link_after_resync(): bool {
		$sent = get_transient( self::RESYNC_SENT );
		if ( false !== $sent ) {
			return time() - (int) $sent < self::RESYNC_GRACE;
		}
		$code = self::push_token_to_hub();
		if ( 404 === $code ) {
			return false;
		}
		if ( $code >= 200 && $code < 300 ) {
			set_transient( self::RESYNC_SENT, time(), 30 * MINUTE_IN_SECONDS );
		}
		return true;
	}

	/**
	 * One-click attach redirect (Method 2). The Hub logs the user in, approves,
	 * calls back to this site's /attach route to record the link, then bounces
	 * the browser to `return_url` so the user lands back in the plugin without
	 * navigating manually.
	 *
	 * @param string $return_url Where the Hub should send the browser after a
	 *                           successful attach. Defaults to the dashboard.
	 *                           Callers pass the wizard URL during onboarding so
	 *                           the user returns mid-flow. Must be a local admin
	 *                           URL — we never hand the Hub an off-site redirect.
	 * @param array<string, string> $upgrade `upgrade_state` and `upgrade_return`
	 *                           from Hub_Permission_Upgrade, passed through
	 *                           as they came; the Hub checks both.
	 */
	public static function attach_url( string $return_url = '', array $upgrade = array() ): string {
		$args = array(
			'site_url' => self::site_url_canonical(),
			'nonce'    => self::mint_attach_nonce(),
		);
		// Prefill hint only — the current admin's email, so a brand-new user
		// can create/sign into their Hub account in one click without typing.
		// The Hub NEVER trusts this for auth; it only pre-populates the field
		// and still requires the user to verify (magic-link / Google).
		$email = self::current_admin_email();
		if ( '' !== $email ) {
			$args['email'] = $email;
		}
		// Where to send the user after they approve. Constrained to a local
		// admin URL so a tampered value can't turn this into an open redirect.
		$args['return_url'] = self::safe_return_url( $return_url );
		foreach ( array( 'upgrade_state', 'upgrade_return' ) as $key ) {
			if ( isset( $upgrade[ $key ] ) && '' !== $upgrade[ $key ] ) {
				$args[ $key ] = (string) $upgrade[ $key ];
			}
		}
		return self::hub_url() . '/attach?' . http_build_query( $args );
	}

	/**
	 * Sanitize a caller-supplied return URL down to a safe, local admin URL.
	 * Falls back to the dashboard for anything off-site or empty, so the value
	 * we hand the Hub can never become an open redirect back into this site.
	 */
	private static function safe_return_url( string $return_url ): string {
		$default = admin_url( 'admin.php?page=' . \XSpeed\Admin::PAGE_SLUG );
		if ( '' === $return_url ) {
			return $default;
		}
		// wp_validate_redirect() returns the fallback for any host not in the
		// allowed list (defaults to this site's host), so an attacker-supplied
		// absolute URL to another domain collapses to the dashboard.
		return wp_validate_redirect( $return_url, $default );
	}

	/** The logged-in admin's email (used only as a Hub sign-in prefill hint). */
	private static function current_admin_email(): string {
		$user = wp_get_current_user();
		if ( $user && ! empty( $user->user_email ) && is_email( $user->user_email ) ) {
			return (string) $user->user_email;
		}
		$admin = get_option( 'admin_email' );
		return is_string( $admin ) && is_email( $admin ) ? $admin : '';
	}

	/**
	 * Record that this site is attached to a hub account, PER USER. Called
	 * from the attach callback with the minting admin's user id (from the
	 * nonce), so each admin gets their own status. Bookkeeping only.
	 *
	 * @param string   $account_email The hub account the site was attached to.
	 * @param int|null $user_id       The admin who attached (defaults to current).
	 * @param string   $proof         What proved the attach: one of the PROOF_*
	 *                                constants, or '' when nothing did.
	 */
	public static function mark_attached( string $account_email, ?int $user_id = null, string $proof = '' ): array {
		$user_id = $user_id ?? get_current_user_id();
		if ( $user_id ) {
			update_user_meta(
				$user_id,
				self::link_key(),
				array(
					'attached'      => true,
					'account_email' => sanitize_email( $account_email ),
					'attached_at'   => time(),
					'proof'         => $proof,
				)
			);
		}
		// Attaching makes the site-level answer unconditionally yes.
		update_option( self::SITE_ATTACHED_OPTION, '1', false );
		// Bust the reconcile cache so a reconnect reflects immediately (not the
		// stale 'not attached' cached during the disconnected window).
		delete_transient( 'xspeed_hub_reconcile' );
		return self::public_status( $user_id );
	}

	/**
	 * Disconnect the CURRENT admin from the hub: clear their per-user link.
	 * Other admins' connections are untouched. Does NOT rotate the site_token
	 * (still used by the per-site connection). Rotating no longer cuts the
	 * Hub off either: the new token is sent to the Hub (push_token_to_hub()),
	 * so removing the site from the Hub is what ends its access.
	 *
	 * Refuses while `disconnect_blockers()` is non-empty and the caller has
	 * not acknowledged them: it returns `blocked => true` plus the blockers
	 * and changes nothing — no POST, no deletions. The check sits HERE and
	 * not in the REST handler so every caller (the card, the route, a future
	 * CLI path) is covered by the same veto.
	 *
	 * @param bool $acknowledged The caller has shown the blockers to a human
	 *                           who chose to continue anyway.
	 */
	public static function disconnect( bool $acknowledged = false ): array {
		$user_id = get_current_user_id();

		$blockers = self::disconnect_blockers();
		if ( ! $acknowledged && array() !== $blockers ) {
			return array(
				'blocked'  => true,
				'blockers' => $blockers,
			) + self::public_status( $user_id );
		}

		$state = $user_id ? self::state( $user_id ) : array();
		$email = isset( $state['account_email'] ) ? (string) $state['account_email'] : '';

		// Detach from the Hub for THIS admin's account only (multi-admin: other
		// admins who attached keep their link). The site token proves ownership;
		// account_email scopes the removal.
		$token = Mcp_Pairing::site_token();
		if ( '' !== $token && '' !== $email ) {
			wp_remote_post(
				self::hub_url() . '/api/site/detach',
				array(
					'timeout'     => 8,
					// Never follow a redirect with the site token attached — see
					// reconcile_with_hub(). A detach that answers 3xx simply
					// fails; the local state is cleared below either way.
					'redirection' => 0,
					'headers'     => array(
						'Content-Type'        => 'application/json',
						'X-XSpeed-Site-Token' => $token,
					),
					'body'    => wp_json_encode(
						array(
							'site_url'      => self::site_url_canonical(),
							'account_email' => $email,
						)
					),
				)
			);
		}

		if ( $user_id ) {
			self::delete_link( $user_id );
		}

		/*
		 * Also clear the legacy site-wide option. state() falls back to it when
		 * a user has no per-user record, so deleting only the user meta left
		 * that fallback intact — disconnect() returned attached:true and the
		 * card stayed "Connected", making the button look broken. Anyone who
		 * attached before 1.1 (or via the redirect-return handler, which writes
		 * the option) hit this. (FBS-84086)
		 *
		 * The option is a single site-wide record, not per-admin, so there is
		 * no other admin's link being discarded here — the per-user meta above
		 * is what scopes multi-admin, and each admin's own meta is untouched.
		 */
		delete_option( self::OPTION );

		// Other admins may still be attached — recompute rather than assume no.
		// With none left, the recompute also deletes the grant key.
		self::refresh_site_attached();

		// Bust the reconcile cache so the next status read reflects reality
		// immediately (not the stale 'attached' cached before disconnect).
		delete_transient( 'xspeed_hub_reconcile' );
		return self::public_status( $user_id );
	}

	/**
	 * Ask the Hub to run a GTmetrix test for this site.
	 *
	 * The Hub owns the GTmetrix account, the credits and the quota — this site
	 * only proves who it is, with the same site_token it uses everywhere else.
	 * That is the whole point of the feature: the site owner needs no GTmetrix
	 * account and no API key.
	 *
	 * Returns the Hub's decoded body on success (a run row plus the remaining
	 * allowance). On failure returns a WP_Error whose CODE is stable and
	 * machine-readable, so the UI can respond to "you're out of tests this
	 * month" differently from "this site isn't verified" instead of printing
	 * whatever sentence came back.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function gtmetrix_test() {
		return self::hub_request( 'POST', '/api/site/gtmetrix/test' );
	}

	/**
	 * Ask the Hub to run a PageSpeed Insights audit for this site.
	 *
	 * The PSI twin of gtmetrix_test(): the Hub holds a real Google API key, so
	 * routing the audit through it is what makes a keyless site's test work —
	 * an unkeyed call straight to Google shares one anonymous per-IP pool with
	 * every other unkeyed caller and refuses with "Quota exceeded" under any
	 * real load (issue #426).
	 *
	 * The Hub answers 202 with a run row and audits in the background; the
	 * result arrives via psi_runs().
	 *
	 * @param string $strategy 'mobile', 'desktop' or 'both'.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function psi_test( string $strategy = 'mobile' ) {
		$strategy = in_array( $strategy, array( 'mobile', 'desktop', 'both' ), true ) ? $strategy : 'mobile';
		return self::hub_request( 'POST', '/api/site/psi/test', array( 'strategy' => $strategy ) );
	}

	/**
	 * PSI runs for this site, finished ones copied into the local history.
	 *
	 * The polling half of psi_test() — that route answers before the audit
	 * runs, so without this the plugin would never learn the score.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function psi_runs() {
		$result = self::hub_request( 'GET', '/api/site/psi/runs' );
		if ( ! is_wp_error( $result ) ) {
			self::store_hub_results( $result );
		}
		return $result;
	}

	/**
	 * Recent Hub-run tests for this site, plus the remaining allowance.
	 *
	 * Polled while a run is in flight, and read once on load so the button can
	 * show the count before anyone presses anything.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function gtmetrix_runs() {
		$result = self::hub_request( 'GET', '/api/site/gtmetrix/runs' );
		if ( ! is_wp_error( $result ) ) {
			self::store_hub_results( $result );
		}
		return $result;
	}

	/**
	 * Where finished scans' ids wait for the Hub, oldest first. Autoload off.
	 *
	 * Holds a list of `{scan_id, queued, attempts}`. The first build of #762
	 * stored a single entry on its own; queued_scan_notices() still reads it.
	 */
	public const SCAN_NOTICE_OPTION = 'xspeed_hub_scan_notice';

	/** The single cron event that sends them. */
	public const SCAN_NOTICE_HOOK = 'xspeed_hub_scan_notice';

	/**
	 * How many ids wait at most. Scans are started by hand, so more than a
	 * few unsent means the Hub has been away for a while; the oldest go.
	 */
	public const SCAN_NOTICE_MAX = 5;

	/**
	 * After this long with no attempt, WP-Cron is not running here and the
	 * next admin page load sends the notices instead.
	 */
	private const SCAN_NOTICE_STALE = 10 * MINUTE_IN_SECONDS;

	/**
	 * Tell the Hub, soon, that this site finished an xSpeed Scan.
	 *
	 * Only the id goes: the Hub fetches the report from the engine itself and
	 * checks its host, so a score sent from here would not be trusted anyway.
	 * The call runs from a single cron event, not here, because this runs
	 * inside the scan screen's poll and a slow or absent Hub must not slow it.
	 *
	 * Ids queue instead of replacing each other: a "before" scan whose notice
	 * is still unsent when the "after" scan finishes is often the baseline
	 * the Hub compares against. A fully cached site can go a long time
	 * without a request that reaches PHP, so WP-Cron is started here
	 * (spawn_cron() does not wait for it) rather than left for a visitor.
	 *
	 * @param string $scan_id The engine's scan id.
	 */
	public static function queue_scan_notice( string $scan_id ): void {
		if ( '' === $scan_id || '' === Mcp_Pairing::site_token() || ! self::site_attached() ) {
			return;
		}
		$queue = self::queued_scan_notices( get_option( self::SCAN_NOTICE_OPTION ) );
		if ( ! in_array( $scan_id, array_column( $queue, 'scan_id' ), true ) ) {
			$queue[] = array(
				'scan_id'  => $scan_id,
				'queued'   => time(),
				'attempts' => 0,
			);
			update_option( self::SCAN_NOTICE_OPTION, array_slice( $queue, -self::SCAN_NOTICE_MAX ), false );
		}
		if ( ! wp_next_scheduled( self::SCAN_NOTICE_HOOK ) ) {
			wp_schedule_single_event( time(), self::SCAN_NOTICE_HOOK );
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Send every waiting scan id to the Hub (the cron event's handler).
	 *
	 * The queue is deleted before the calls, so a cron run and an admin page
	 * load that arrive together send each id once. An id goes back only when
	 * the Hub could not be reached or was busy (no answer, 429, 5xx), and
	 * only for one more try. Any other answer is final: a 404 is a Hub
	 * without the route yet, and a refusal will not change on a retry. The
	 * run stops at the first unreachable or busy answer, and the ids it did
	 * not reach go back unchanged.
	 *
	 * @return int 200 when the Hub took every id sent, otherwise the first
	 *             failing HTTP status, or 0 when nothing was sent or the Hub
	 *             was unreachable.
	 */
	public static function send_scan_notice(): int {
		$queue = self::take_scan_notices();
		if ( array() === $queue ) {
			return 0;
		}

		$result = 200;
		$keep   = array();
		foreach ( $queue as $i => $notice ) {
			$status = self::post_scan_notice( $notice['scan_id'] );
			if ( 200 === $status ) {
				continue;
			}
			if ( 200 === $result ) {
				$result = $status;
			}
			if ( 0 === $status || 429 === $status || $status >= 500 ) {
				if ( 0 === $notice['attempts'] ) {
					$notice['attempts'] = 1;
					$keep[]             = $notice;
				}
				$keep = array_merge( $keep, array_slice( $queue, $i + 1 ) );
				break;
			}
		}

		if ( array() !== $keep ) {
			self::requeue_scan_notices( $keep );
		}
		return $result;
	}

	/**
	 * POST one scan id to the Hub.
	 *
	 * @return int 200 when the Hub took it, the Hub's HTTP status when it did
	 *             not, or 0 when the Hub was unreachable.
	 */
	private static function post_scan_notice( string $scan_id ): int {
		$result = self::hub_request(
			'POST',
			'/api/site/scan',
			array( 'scanId' => $scan_id ),
			array( 'timeout' => 5 )
		);
		if ( ! is_wp_error( $result ) ) {
			return 200;
		}

		$data   = $result->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		self::debug_log( sprintf( 'Hub scan notice for %s failed: %s (HTTP %d)', $scan_id, $result->get_error_code(), $status ) );
		return $status;
	}

	/**
	 * admin_init: send notices the cron event did not deliver.
	 *
	 * Two cases reach here: a cron attempt failed and left one retry, or
	 * WP-Cron never ran. This is the last try, so it does not wait for the
	 * answers and the admin page does not wait for the Hub.
	 */
	public static function maybe_retry_scan_notice(): void {
		$queue = self::queued_scan_notices( get_option( self::SCAN_NOTICE_OPTION ) );
		if ( array() === $queue ) {
			return;
		}
		$due = false;
		foreach ( $queue as $notice ) {
			if ( $notice['attempts'] > 0 || time() - $notice['queued'] >= self::SCAN_NOTICE_STALE ) {
				$due = true;
				break;
			}
		}
		if ( ! $due ) {
			return; // The cron event still has them.
		}

		$queue = self::take_scan_notices();
		if ( array() === $queue ) {
			return;
		}
		wp_clear_scheduled_hook( self::SCAN_NOTICE_HOOK );
		foreach ( $queue as $notice ) {
			self::hub_request(
				'POST',
				'/api/site/scan',
				array( 'scanId' => $notice['scan_id'] ),
				array(
					'timeout'  => 3,
					'blocking' => false,
				)
			);
		}
	}

	/**
	 * Tell the Hub which plugins changed, so it reads the plugin list again
	 * (#952). Plugins_Changed decides when; this only sends.
	 *
	 * The request does not wait for the answer: it runs on shutdown, often
	 * after a wp-admin action, and a slow Hub must not hold that worker. A
	 * failed ping is not retried here because the Hub's daily pass reads the
	 * list anyway.
	 *
	 * @param array<int,string> $slugs Plugin slugs. Nothing else goes.
	 */
	/** Where the plugin tells the Hub it was deactivated (#986). */
	public const DEACTIVATED_PATH = '/api/site/deactivated';

	/**
	 * Tell the Hub this plugin was deactivated (#986).
	 *
	 * Without it the Hub learned at its next daily check, got a 404 and listed
	 * the site as unreachable, the same as a site that is down, and fired the
	 * outage alert. Only an attached site sends it, without waiting for the
	 * answer, so a slow or absent Hub never holds up the deactivation. The
	 * token is kept, so turning the plugin back on needs no new connect.
	 */
	public static function post_deactivated(): void {
		if ( '' === Mcp_Pairing::site_token() || ! self::site_attached() ) {
			return;
		}
		self::hub_request(
			'POST',
			self::DEACTIVATED_PATH,
			array(),
			array(
				'timeout'  => Plugins_Changed::ping_timeout(),
				'blocking' => false,
			)
		);
	}

	public static function post_plugins_changed( array $slugs ): void {
		if ( array() === $slugs || ! self::site_attached() ) {
			return;
		}
		self::hub_request(
			'POST',
			Plugins_Changed::PATH,
			array( 'changed' => array_values( $slugs ) ),
			array(
				'timeout'  => Plugins_Changed::ping_timeout(),
				'blocking' => false,
			)
		);
	}

	/**
	 * Remove the waiting notices and return them, or an empty list when there
	 * is none to send: none stored, another request took them first, or the
	 * site is no longer attached.
	 *
	 * @return array<int,array{scan_id:string,queued:int,attempts:int}>
	 */
	private static function take_scan_notices(): array {
		$queue = self::queued_scan_notices( get_option( self::SCAN_NOTICE_OPTION ) );
		if ( array() === $queue ) {
			return array();
		}
		if ( ! delete_option( self::SCAN_NOTICE_OPTION ) ) {
			return array();
		}
		if ( '' === Mcp_Pairing::site_token() || ! self::site_attached() ) {
			return array();
		}
		return $queue;
	}

	/**
	 * Put unsent notices back ahead of any queued while they were being
	 * sent, keeping the cap.
	 *
	 * @param array<int,array{scan_id:string,queued:int,attempts:int}> $keep
	 */
	private static function requeue_scan_notices( array $keep ): void {
		$queue = $keep;
		$seen  = array_column( $keep, 'scan_id' );
		foreach ( self::queued_scan_notices( get_option( self::SCAN_NOTICE_OPTION ) ) as $notice ) {
			if ( ! in_array( $notice['scan_id'], $seen, true ) ) {
				$queue[] = $notice;
				$seen[]  = $notice['scan_id'];
			}
		}
		update_option( self::SCAN_NOTICE_OPTION, array_slice( $queue, -self::SCAN_NOTICE_MAX ), false );
	}

	/**
	 * Read the stored queue, oldest first, without duplicates.
	 *
	 * Also reads the single entry an earlier version stored, so an id
	 * waiting through an update is still sent.
	 *
	 * @param mixed $raw The option's value.
	 * @return array<int,array{scan_id:string,queued:int,attempts:int}>
	 */
	private static function queued_scan_notices( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		if ( isset( $raw['scan_id'] ) ) {
			$raw = array( $raw );
		}
		$queue = array();
		$seen  = array();
		foreach ( $raw as $notice ) {
			if ( ! is_array( $notice ) || empty( $notice['scan_id'] ) || ! is_string( $notice['scan_id'] ) ) {
				continue;
			}
			if ( in_array( $notice['scan_id'], $seen, true ) ) {
				continue;
			}
			$seen[]  = $notice['scan_id'];
			$queue[] = array(
				'scan_id'  => $notice['scan_id'],
				'queued'   => (int) ( $notice['queued'] ?? 0 ),
				'attempts' => (int) ( $notice['attempts'] ?? 0 ),
			);
		}
		return array_slice( $queue, -self::SCAN_NOTICE_MAX );
	}

	/** Write to the PHP error log, only when WP_DEBUG is on. */
	private static function debug_log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated diagnostic.
			error_log( '[xspeed] ' . $message );
		}
	}

	/**
	 * Copy any finished Hub runs into THIS SITE's own score history.
	 *
	 * The Hub stores the result too, but that is its copy, not ours. Without
	 * this the plugin would have to ask the Hub every time it wanted to draw
	 * a score it already paid for — and a site that later disconnects would
	 * lose its history entirely. The run belongs to the site.
	 *
	 * Idempotent: the Hub reports a finished run on every poll after it
	 * completes, so each result is matched on provider + timestamp and stored
	 * once.
	 *
	 * @param array<string,mixed> $payload Decoded /site/gtmetrix/runs body.
	 */
	private static function store_hub_results( array $payload ): void {
		$runs = isset( $payload['runs'] ) && is_array( $payload['runs'] ) ? $payload['runs'] : array();
		if ( empty( $runs ) ) {
			return;
		}

		foreach ( $runs as $run ) {
			if ( ! is_array( $run ) || 'done' !== ( $run['status'] ?? '' ) ) {
				continue;
			}
			$r = isset( $run['result'] ) && is_array( $run['result'] ) ? $run['result'] : array();
			if ( empty( $r ) ) {
				continue;
			}

			// The Hub works in milliseconds; the plugin's history is seconds.
			$ts        = isset( $r['ran_at'] ) ? (int) round( ( (int) $r['ran_at'] ) / 1000 ) : 0;
			$remote_id = isset( $run['id'] ) ? (string) $run['id'] : '';
			// Keyed on the Hub's run id, not the timestamp: a retry and the
			// original delivery can differ by milliseconds and both looked
			// new, so one test appeared twice in the history.
			if ( $ts <= 0 || '' === $remote_id || Score_Store::exists_remote( $remote_id ) ) {
				continue;
			}

			// The runs table is shared between providers on the Hub too — a
			// PSI run must not be recorded as a GTmetrix row.
			$provider = 'psi' === ( $run['provider'] ?? '' ) ? 'psi' : 'gtmetrix';

			Score_Store::insert(
				array(
					'ok'         => true,
					'provider'   => $provider,
					'ts'         => $ts,
					'url'        => (string) ( $r['url'] ?? '' ),
					'strategy'   => (string) ( $r['strategy'] ?? ( 'psi' === $provider ? 'mobile' : 'desktop' ) ),
					'score'      => $r['score'] ?? null,
					'metrics'    => array(
						'lcp'  => $r['lcp'] ?? null,
						'fcp'  => $r['fcp'] ?? null,
						'cls'  => $r['cls'] ?? null,
						'tbt'  => $r['tbt'] ?? null,
						'si'   => $r['si'] ?? null,
						'ttfb' => $r['ttfb'] ?? null,
					),
					'report_url' => $r['report_url'] ?? null,
					'remote_id'  => $remote_id,
					// What the report said to fix — stored here so the panel
					// can show it without sending anyone to GTmetrix's page.
					'opportunities' => $r['opportunities'] ?? null,
				),
				'hub'
			);
		}
	}

	/**
	 * Shared transport for the two calls above.
	 *
	 * Kept private and shared because the interesting part — turning an HTTP
	 * failure into a stable error code — must behave identically for both. A
	 * divergence there would show up as the UI handling a quota error on one
	 * path and not the other.
	 *
	 * @param string              $method    HTTP method.
	 * @param string              $path      Path under the hub base URL.
	 * @param array<string,mixed> $body      Extra POST body fields beside site_url.
	 * @param array<string,mixed> $transport `timeout` and `blocking` overrides,
	 *                                       for calls that must not hold a request.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function hub_request( string $method, string $path, array $body = array(), array $transport = array() ) {
		$token = Mcp_Pairing::site_token();
		if ( '' === $token ) {
			return new \WP_Error(
				'not_connected',
				__( 'Connect this site to xSpeed Hub to run a free speed test.', 'xspeed' )
			);
		}

		$site_url = self::site_url_canonical();
		$args     = array(
			// A GTmetrix test takes a minute, but the Hub answers as soon as it
			// has ACCEPTED the job — this waits for that handshake only.
			'timeout'     => 15,
			// Never follow a redirect with the site token attached — see
			// reconcile_with_hub(). A 3xx falls through to the non-2xx branch
			// below and becomes a hub_error the panel can show.
			'redirection' => 0,
			'headers'     => array( 'X-XSpeed-Site-Token' => $token ),
		);
		$args = array_merge( $args, array_intersect_key( $transport, array_flip( array( 'timeout', 'blocking' ) ) ) );

		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( array_merge( array( 'site_url' => $site_url ), $body ) );
			$resp                            = wp_remote_post( self::hub_url() . $path, $args );
		} else {
			$resp = wp_remote_get(
				add_query_arg( array( 'site_url' => rawurlencode( $site_url ) ), self::hub_url() . $path ),
				$args
			);
		}

		if ( is_wp_error( $resp ) ) {
			return new \WP_Error(
				'hub_unreachable',
				__( 'Could not reach xSpeed Hub. Please try again.', 'xspeed' )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$body = is_array( $body ) ? $body : array();

		if ( $code >= 200 && $code < 300 ) {
			return $body;
		}

		// Prefer the Hub's own error code — it is already stable and specific
		// (site_not_verified, gtmetrix_quota_exceeded, gtmetrix_run_active,
		// gtmetrix_not_configured). Fall back to the status class so an
		// unexpected response still produces something the UI can branch on.
		$code_key = isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : '';
		if ( '' === $code_key ) {
			$code_key = 401 === $code ? 'not_connected' : 'hub_error';
		}

		$message = isset( $body['message'] ) && is_string( $body['message'] ) && '' !== $body['message']
			? $body['message']
			: __( 'The test could not be started.', 'xspeed' );

		// Carry the quota numbers through on a 429 so the panel can say
		// "0 of 5 left" rather than just refusing.
		$data = array( 'status' => $code );
		foreach ( array( 'used', 'limit', 'quota', 'run' ) as $key ) {
			if ( isset( $body[ $key ] ) ) {
				$data[ $key ] = $body[ $key ];
			}
		}

		return new \WP_Error( $code_key, $message, $data );
	}
}
