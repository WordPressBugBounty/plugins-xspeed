<?php
/**
 * The site asks xSpeed Hub for plugin management (xspeed-hub#732).
 *
 * A site connected before the Hub could manage plugins holds no grant key
 * (Hub_Grant_Key). The browser hop (Hub_Permission_Upgrade) still works, but
 * it needs a person in each site's wp-admin. Instead the site asks on its
 * own, over its existing Hub connection, and a workspace member with plugin
 * access approves it on the Hub, for one site or all of them at once.
 *
 * The connection token alone must never be enough to get a key: the MCP
 * Server panel offers it for pasting into other apps. So:
 *
 *  - The site makes an X25519 keypair. The private half stays here,
 *    encrypted at rest like the grant key. The request carries the public
 *    half, a random nonce and an expiry, nothing secret.
 *  - The request names the Hub accounts this site's own administrators
 *    linked through an attach the site checked (Mcp_Hub::admin_proven_accounts()).
 *    The Hub files it only in those workspaces, and the sealed key names the
 *    workspace that approved it. A workspace that only pasted the token is
 *    never one of them, so even when its seal opens here the key is refused.
 *  - A token holder can send a request too, with their own public key. It
 *    is only a pending request: nothing happens until a person approves it,
 *    and the Hub shows each request's key fingerprint and flags a site that
 *    sent two different keys.
 *  - On approval the Hub makes the key and seals it to the request's public
 *    key (X25519, HKDF-SHA256, ChaCha20-Poly1305). The site gets it only in
 *    the answer to its own request to the Hub, opens it with its private
 *    half, and checks the nonce, site URL, expiry and account inside. Anything that
 *    does not open, or names another nonce, is refused and nothing is
 *    stored. Even an approved request sealed to a token holder's key gives
 *    them a key this site never stores, so it signs nothing here.
 *  - The site confirms with an HMAC made with the key itself, so the Hub
 *    starts signing with it only once this site holds it.
 *
 * There is no notice, prompt or page in wp-admin. An administrator loading
 * wp-admin queues the request in the background (at most every
 * ADMIN_INTERVAL); a daily event any request schedules covers the rest.
 *
 * Without the sodium functions or encryption at rest this stays off and the
 * browser hop is the only way.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

use XSpeed\Settings_Manager;

final class Hub_Plugin_Management_Request {

	/** The request in progress: public half, sealed private half and nonce, timings. Not autoloaded. */
	public const OPTION = 'xspeed_hub_pm_request';

	/** Single cron event an admin page load queues, so wp-admin never waits for the Hub. */
	public const HOOK = 'xspeed_hub_pm_request';

	/** Daily cron event for sites no administrator visits. */
	public const DAILY_HOOK = 'xspeed_hub_pm_request_daily';

	/**
	 * When a request last made sure DAILY_HOOK is scheduled, unix seconds.
	 * Autoloaded and a single int, so the check on every request reads
	 * memory and compares one number.
	 */
	public const DAILY_CHECKED_OPTION = 'xspeed_hub_pm_daily_checked';

	/**
	 * The longest site URL the Hub files a request for (its site_url cap).
	 * A longer one is not sent: the Hub would refuse it every time.
	 */
	public const MAX_SITE_URL = 2048;

	/**
	 * The longest sealed key open() reads. The seal carries the site URL in
	 * its JSON, so its size follows MAX_SITE_URL: 2048 characters JSON-escaped
	 * at 6 bytes each at worst, plus an account email of up to 320 likewise
	 * and the fixed fields, base64url-encoded, is about 19 KB; this leaves
	 * room and still bounds the work on a value the Hub sends.
	 */
	public const MAX_SEALED = 32768;

	/** Where the request goes. */
	public const PATH = '/api/site/plugin-management';

	/** Where the site confirms it stored the key. */
	public const DELIVERED_PATH = '/api/site/plugin-management/delivered';

	/** How long one request (keypair and nonce) lives. The Hub caps it the same. */
	public const TTL = 7 * DAY_IN_SECONDS;

	/** How often an admin page load may send the request again. */
	public const ADMIN_INTERVAL = 15 * MINUTE_IN_SECONDS;

	/** How often `xspeed mcp plugin-management sync` may ask. */
	public const SYNC_INTERVAL = MINUTE_IN_SECONDS;

	/** How long the site stays quiet after a 404 (a Hub without the route) or a denial without retry_after. */
	public const BACKOFF = DAY_IN_SECONDS;

	/** HKDF info and the AAD prefix of the sealed key. The Hub uses the same strings. */
	public const SEAL_INFO  = 'xspeed plugin-management v1';
	public const SEAL_AAD   = 'xspeed-pm|v1|';
	public const ACK_PREFIX = 'xspeed-pm-delivered|v1|';

	/** 32 bytes, base64url without padding. */
	private const B64_32 = '/\A[A-Za-z0-9_-]{43}\z/';

	/**
	 * wanted() and the accounts behind it, per blog, for this request only.
	 * Every admin page load asks, and the answer scans the linked users.
	 *
	 * @var array<int,array{wanted:bool,accounts:string[]}>
	 */
	private static array $memo = array();

	/** Hook the cron events and the admin page load. Called from McpModule::boot(). */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::DAILY_HOOK, array( self::class, 'run' ) );
		// Every request, so a site nobody administers still gets its daily
		// event; one autoloaded int decides, at most once a day.
		add_action( 'init', array( self::class, 'maybe_schedule_daily' ), 20 );
		// Late, after the Hub return and connect pages have had their turn.
		add_action( 'admin_init', array( self::class, 'on_admin_init' ), 50 );
	}

	/**
	 * Whether this PHP can make and open a request: X25519, ChaCha20-Poly1305,
	 * HKDF, and the secretbox the private half is stored under.
	 */
	public static function supported(): bool {
		foreach ( array( 'sodium_crypto_scalarmult', 'sodium_crypto_scalarmult_base', 'sodium_crypto_aead_chacha20poly1305_ietf_decrypt', 'hash_hkdf', 'random_bytes' ) as $fn ) {
			if ( ! function_exists( $fn ) ) {
				return false;
			}
		}
		return 'x' !== Settings_Manager::encrypt_for_storage( 'x' );
	}

	/**
	 * Whether this site should be asking: it is connected to the Hub by an
	 * admin who can still manage options, it is not local, it has no usable
	 * grant key, and nothing turned the request off.
	 */
	public static function wanted(): bool {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( ! isset( self::$memo[ $blog ] ) ) {
			$accounts            = self::compute_wanted() ? Mcp_Hub::admin_proven_accounts() : array();
			self::$memo[ $blog ] = array(
				// Only accounts an admin linked can approve; with none there is no one to ask.
				'wanted'   => array() !== $accounts && ! Hub_Grant_Key::stored() && self::filter_allows(),
				'accounts' => $accounts,
			);
		}
		return self::$memo[ $blog ]['wanted'];
	}

	/**
	 * The Hub accounts the request names and the sealed key must name:
	 * Mcp_Hub::admin_proven_accounts(), as wanted() saw it.
	 *
	 * @return string[]
	 */
	public static function accounts(): array {
		self::wanted();
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		return self::$memo[ $blog ]['accounts'] ?? array();
	}

	/** Forget the per-request answers: after a key is stored or cleared, and between tests. */
	public static function reset_cache(): void {
		self::$memo = array();
	}

	/** The cheap checks, before any user is read. */
	private static function compute_wanted(): bool {
		if ( ! self::supported() || '' === Mcp_Pairing::site_token() || Mcp_Hub::is_local_site() ) {
			return false;
		}
		if ( strlen( Mcp_Hub::site_url_canonical() ) > self::MAX_SITE_URL ) {
			return false;
		}
		return Mcp_Hub::site_attached();
	}

	private static function filter_allows(): bool {
		/**
		 * Whether this site may ask xSpeed Hub for plugin management on its own.
		 * Return false to leave "Upgrade permission" on the Hub as the only way.
		 * Documented in docs/guides/hooks-and-filters.md.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'xspeed_hub_plugin_management_request', true );
	}

	/**
	 * admin_init: an administrator is here, so the request goes out soon.
	 * Prints nothing and adds no notice: it only queues the cron event, so
	 * the page never waits for the Hub.
	 */
	public static function on_admin_init(): void {
		if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// The timings first: within the interval or a quiet spell the page
		// reads one option and no user meta.
		$state = self::state();
		$now   = time();
		if ( $now - (int) ( $state['queued_at'] ?? 0 ) < self::ADMIN_INTERVAL || $now < (int) ( $state['quiet_until'] ?? 0 ) ) {
			return;
		}
		if ( empty( $state['ack_due'] ) && ! self::wanted() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( $now + DAY_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
		$state['queued_at'] = $now;
		self::save( $state );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( $now, self::HOOK );
		}
		// A site that turned WP-Cron off runs it from a system cron, and one
		// on ALTERNATE_WP_CRON redirects the visitor to run it: in both the
		// queued event is enough, and a loopback here is what they opted out of.
		if ( self::cron_spawn_allowed() && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * init, on every request: make sure the daily event exists, so a site no
	 * administrator visits still asks. At most once a day per site; on other
	 * requests it reads one autoloaded int. Prints nothing and sends nothing:
	 * it only schedules the event.
	 */
	public static function maybe_schedule_daily(): void {
		$now = time();
		if ( $now - (int) get_option( self::DAILY_CHECKED_OPTION, 0 ) < DAY_IN_SECONDS ) {
			return;
		}
		// Recorded first, so the requests that arrive meanwhile return above.
		update_option( self::DAILY_CHECKED_OPTION, $now, true );
		self::ensure_daily( $now );
	}

	/**
	 * Schedule the daily event when the site should be asking and it is not
	 * scheduled yet. The first run is a minute away, so a site nobody visits
	 * asks the same day; the admin page load queues its own run at once.
	 *
	 * @param int $now Unix time.
	 * @return bool Whether the event is scheduled now.
	 */
	public static function ensure_daily( int $now ): bool {
		if ( wp_next_scheduled( self::DAILY_HOOK ) ) {
			return true;
		}
		if ( ! self::wanted() ) {
			return false;
		}
		return false !== wp_schedule_event( $now + MINUTE_IN_SECONDS, 'daily', self::DAILY_HOOK );
	}

	/**
	 * Check again on the next request, whatever the once-a-day mark says:
	 * after activation and after a Hub attach, when the answer may have
	 * changed.
	 */
	public static function recheck_daily(): void {
		delete_option( self::DAILY_CHECKED_OPTION );
	}

	private static function cron_spawn_allowed(): bool {
		foreach ( array( 'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON' ) as $constant ) {
			if ( defined( $constant ) && constant( $constant ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * `xspeed mcp plugin-management sync`: ask now. The Hub calls it after an
	 * approval so the key arrives without waiting for an admin or the daily
	 * event. Anyone holding the token can call it; it only makes this site
	 * ask, at most every SYNC_INTERVAL.
	 *
	 * @return string What happened, as run() says it, or 'too_soon'.
	 */
	public static function sync_now(): string {
		$state = self::state();
		$now   = time();
		if ( $now - (int) ( $state['synced_at'] ?? 0 ) < self::SYNC_INTERVAL ) {
			return 'too_soon';
		}
		$state['synced_at'] = $now;
		self::save( $state );
		return self::run();
	}

	/**
	 * Send the request, or confirm a key already stored, and act on the
	 * answer. The cron handler.
	 *
	 * @return string pending | approved_pending_ack | installed | denied |
	 *                refused | expired | not_wanted | quiet | hub_unreachable |
	 *                hub_error
	 */
	public static function run(): string {
		$state = self::state();
		if ( ! empty( $state['ack_due'] ) ) {
			return self::retry_ack( $state );
		}
		if ( ! self::wanted() ) {
			// Connected some other way (the browser hop), or no longer
			// connected: the request has nothing left to do.
			if ( array() !== $state ) {
				self::clear();
			}
			if ( Hub_Grant_Key::stored() ) {
				// A key is here, so the daily ask has nothing to do either.
				wp_clear_scheduled_hook( self::DAILY_HOOK );
			}
			return 'not_wanted';
		}
		$now = time();
		if ( $now < (int) ( $state['quiet_until'] ?? 0 ) ) {
			return 'quiet';
		}
		$secret = self::secret( $state );
		if ( null === $secret || $now >= (int) ( $state['expires_at'] ?? 0 ) ) {
			$state  = self::fresh_request( $now, $state );
			$secret = null === $state ? null : self::secret( $state );
			if ( null === $state || null === $secret ) {
				return 'not_wanted';
			}
		}

		$site_url = Mcp_Hub::site_url_canonical();
		$answer   = self::post(
			self::PATH,
			array(
				'site_url'       => $site_url,
				'public_key'     => (string) $state['public_key'],
				'nonce'          => $secret['nonce'],
				'expires_at'     => (int) $state['expires_at'],
				'plugin_version' => defined( 'XSPEED_VERSION' ) ? (string) XSPEED_VERSION : '',
				// Where the Hub may file this: only workspaces an admin here linked.
				'accounts'       => self::accounts(),
			)
		);
		$state['sent_at'] = $now;

		if ( 0 === $answer['code'] ) {
			self::save( $state );
			return 'hub_unreachable';
		}
		if ( 404 === $answer['code'] || 403 === $answer['code'] ) {
			// A Hub without this route, or one that holds no workspace an
			// admin here linked through an attach: ask again tomorrow.
			$state['quiet_until'] = $now + self::BACKOFF;
			self::save( $state );
			return 'hub_error';
		}
		if ( 200 !== $answer['code'] ) {
			self::save( $state );
			return 'hub_error';
		}

		$status = is_string( $answer['body']['status'] ?? null ) ? $answer['body']['status'] : '';
		switch ( $status ) {
			case 'pending':
				self::save( $state );
				return 'pending';
			case 'denied':
				$wait = isset( $answer['body']['retry_after'] ) ? (int) $answer['body']['retry_after'] : self::BACKOFF;
				// The keypair goes: a later request starts fresh.
				self::save( array( 'quiet_until' => $now + max( MINUTE_IN_SECONDS, min( self::TTL, $wait ) ) ) );
				return 'denied';
			case 'expired':
				self::clear();
				return 'expired';
			case 'approved':
				return self::install( $state, $secret, $site_url, $answer['body']['sealed'] ?? null );
			default:
				self::save( $state );
				return 'hub_error';
		}
	}

	/**
	 * Open the sealed key, store it, and confirm to the Hub.
	 *
	 * @param array<string,mixed>             $state    The request.
	 * @param array{sk:string,nonce:string}   $secret   Its private half and nonce.
	 * @param string                          $site_url The URL the request named.
	 * @param mixed                           $sealed   The Hub's sealed key.
	 */
	private static function install( array $state, array $secret, string $site_url, $sealed ): string {
		$key = self::open( $sealed, $secret, (string) $state['public_key'], $site_url, self::accounts(), time() );
		self::reset_cache();
		// Stored under the admin whose proven link named the account, so a
		// network keeps the key only with a super admin behind it (#1009).
		if ( null === $key || ! Hub_Grant_Key::store( $key, Mcp_Hub::admin_proven_owner() ) ) {
			// Not sealed to this request, or not storable: nothing is kept,
			// and the next request starts over with a new keypair.
			self::clear();
			self::debug_log( 'Hub plugin management: the delivered key was refused.' );
			return 'refused';
		}
		// The proof is made now, from the key just opened, so nothing reads
		// the stored key back: only Grant_Verifier does that.
		$ack = array(
			'ack_due'    => true,
			'nonce_enc'  => Settings_Manager::encrypt_for_storage( $secret['nonce'] ),
			'proof_enc'  => Settings_Manager::encrypt_for_storage( self::ack_proof( self::unb64( $key ), $site_url, $secret['nonce'] ) ),
			'expires_at' => (int) $state['expires_at'],
		);
		self::save( $ack );
		return self::retry_ack( $ack );
	}

	/**
	 * Tell the Hub the key is stored, with an HMAC of the nonce made with
	 * the key. Until the Hub has this it does not sign with the key.
	 *
	 * @param array<string,mixed> $state The confirmation still due.
	 */
	private static function retry_ack( array $state ): string {
		$nonce = is_string( $state['nonce_enc'] ?? null ) ? Settings_Manager::decrypt_from_storage( $state['nonce_enc'] ) : '';
		$proof = is_string( $state['proof_enc'] ?? null ) ? Settings_Manager::decrypt_from_storage( $state['proof_enc'] ) : '';
		if ( 1 !== preg_match( self::B64_32, $nonce ) || 1 !== preg_match( self::B64_32, $proof ) || ! Hub_Grant_Key::present() || time() >= (int) ( $state['expires_at'] ?? 0 ) ) {
			// The key went (a disconnect) or the Hub's offer ran out.
			self::clear();
			return 'expired';
		}
		$site_url = Mcp_Hub::site_url_canonical();
		$answer   = self::post(
			self::DELIVERED_PATH,
			array(
				'site_url' => $site_url,
				'nonce'    => $nonce,
				'proof'    => $proof,
			)
		);
		if ( 200 === $answer['code'] ) {
			self::clear();
			// The key is here: nothing is left for the daily event to ask for.
			wp_clear_scheduled_hook( self::DAILY_HOOK );
			return 'installed';
		}
		if ( 404 === $answer['code'] || 409 === $answer['code'] ) {
			// The Hub has no such approved request any more. The key stays
			// stored, but the Hub will not sign with it; Upgrade permission
			// replaces it.
			self::clear();
			return 'hub_error';
		}
		return 'approved_pending_ack';
	}

	/**
	 * The HMAC the Hub checks before it signs with the key.
	 *
	 * @param string $raw_key  The 32-byte grant key.
	 * @param string $site_url The URL the request named.
	 * @param string $nonce    The request's nonce.
	 */
	public static function ack_proof( string $raw_key, string $site_url, string $nonce ): string {
		return self::b64( hash_hmac( 'sha256', self::ACK_PREFIX . $site_url . '|' . $nonce, $raw_key, true ) );
	}

	/**
	 * Open a sealed key: `v1.<ephemeral public>.<iv>.<ciphertext and tag>`,
	 * all base64url. Returns the key (base64url, as Hub_Grant_Key stores it)
	 * only when it opens with this request's private half and the payload
	 * names this request's nonce, this site's URL, an expiry not yet passed
	 * and a Hub account one of this site's admins linked through an attach.
	 * Null otherwise. The account check is what stops a workspace that only
	 * pasted the site token: the Hub could file this site's real request
	 * there, and its seal would open, but its account is not one of these.
	 *
	 * @param mixed                         $sealed     The value as sent.
	 * @param array{sk:string,nonce:string} $secret     The private half (base64url) and nonce.
	 * @param string                        $public_key The request's public half, base64url.
	 * @param string                        $site_url   The URL the request named.
	 * @param string[]                      $accounts   Mcp_Hub::admin_proven_accounts().
	 * @param int                           $now        Unix time.
	 */
	public static function open( $sealed, array $secret, string $public_key, string $site_url, array $accounts, int $now ): ?string {
		if ( ! self::supported() || ! is_string( $sealed ) || strlen( $sealed ) > self::MAX_SEALED ) {
			return null;
		}
		$parts = explode( '.', $sealed );
		if ( 4 !== count( $parts ) || 'v1' !== $parts[0] ) {
			return null;
		}
		$epk = self::unb64( $parts[1] );
		$iv  = self::unb64( $parts[2] );
		$ct  = self::unb64( $parts[3] );
		$sk  = self::unb64( $secret['sk'] );
		$pk  = self::unb64( $public_key );
		if ( 32 !== strlen( $epk ) || 12 !== strlen( $iv ) || strlen( $ct ) < 17 || 32 !== strlen( $sk ) || 32 !== strlen( $pk ) ) {
			return null;
		}
		try {
			$shared = sodium_crypto_scalarmult( $sk, $epk );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
		// A low-order point gives all zeros: anyone could have made it.
		if ( hash_equals( str_repeat( "\0", 32 ), $shared ) ) {
			return null;
		}
		$k = hash_hkdf( 'sha256', $shared, 32, self::SEAL_INFO, $epk . $pk );
		try {
			$plain = sodium_crypto_aead_chacha20poly1305_ietf_decrypt( $ct, self::SEAL_AAD . $site_url, $iv, $k );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
		if ( ! is_string( $plain ) ) {
			return null;
		}
		$payload = json_decode( $plain, true );
		if ( ! is_array( $payload ) || 1 !== ( $payload['v'] ?? null ) ) {
			return null;
		}
		$nonce = $payload['nonce'] ?? null;
		$key   = $payload['key'] ?? null;
		if ( ! is_string( $nonce ) || ! hash_equals( $secret['nonce'], $nonce ) ) {
			return null;
		}
		if ( ( $payload['site_url'] ?? null ) !== $site_url || ! is_int( $payload['exp'] ?? null ) || $payload['exp'] <= $now ) {
			return null;
		}
		$account = $payload['account'] ?? null;
		if ( ! is_string( $account ) || ! in_array( strtolower( $account ), $accounts, true ) ) {
			return null;
		}
		if ( ! is_string( $payload['account_id'] ?? null ) || 1 !== preg_match( '/\A[0-9a-f-]{36}\z/i', $payload['account_id'] ) ) {
			return null;
		}
		return is_string( $key ) && 1 === preg_match( self::B64_32, $key ) ? $key : null;
	}

	/**
	 * What `xspeed mcp plugin-management status` prints. Never the private
	 * half, the nonce or the key.
	 *
	 * @return array{state:string,fingerprint:string,expires_at:int,sent_at:int,quiet_until:int}
	 */
	public static function status(): array {
		$state = self::state();
		$out   = array(
			'state'       => 'off',
			'fingerprint' => is_string( $state['public_key'] ?? null ) ? self::fingerprint( $state['public_key'] ) : '',
			'expires_at'  => (int) ( $state['expires_at'] ?? 0 ),
			'sent_at'     => (int) ( $state['sent_at'] ?? 0 ),
			'quiet_until' => (int) ( $state['quiet_until'] ?? 0 ),
		);
		if ( Hub_Grant_Key::present() && empty( $state['ack_due'] ) ) {
			$out['state'] = 'on';
		} elseif ( ! empty( $state['ack_due'] ) ) {
			$out['state'] = 'confirming';
		} elseif ( ! self::supported() ) {
			$out['state'] = 'unsupported';
		} elseif ( ! self::wanted() ) {
			$out['state'] = 'off';
		} elseif ( time() < $out['quiet_until'] ) {
			$out['state'] = 'waiting';
		} elseif ( $out['sent_at'] > 0 ) {
			$out['state'] = 'requested';
		} else {
			$out['state'] = 'not_sent';
		}
		return $out;
	}

	/**
	 * The fingerprint the Hub shows beside the request: the first 16 bytes
	 * of the public key's SHA-256, in groups of four hex digits.
	 *
	 * @param string $public_key Base64url.
	 */
	public static function fingerprint( string $public_key ): string {
		$raw = self::unb64( $public_key );
		if ( 32 !== strlen( $raw ) ) {
			return '';
		}
		return implode( ' ', str_split( substr( hash( 'sha256', $raw ), 0, 32 ), 4 ) );
	}

	/** Forget the request, its keypair and any confirmation due. */
	public static function clear(): void {
		delete_option( self::OPTION );
		self::reset_cache();
	}

	/** Remove the cron events and the once-a-day mark (deactivation). */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		self::recheck_daily();
	}

	/**
	 * A new keypair and nonce, kept with the timings already recorded.
	 *
	 * @param int                 $now  Unix time.
	 * @param array<string,mixed> $prev The state so far.
	 * @return array<string,mixed>|null Null when the private half could not be stored encrypted.
	 */
	private static function fresh_request( int $now, array $prev ): ?array {
		try {
			$sk    = random_bytes( 32 );
			$pk    = sodium_crypto_scalarmult_base( $sk );
			$nonce = self::b64( random_bytes( 32 ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
		$plain  = (string) wp_json_encode(
			array(
				'sk'    => self::b64( $sk ),
				'nonce' => $nonce,
			)
		);
		$sealed = Settings_Manager::encrypt_for_storage( $plain );
		if ( $sealed === $plain ) {
			return null;
		}
		$state = array(
			'public_key' => self::b64( $pk ),
			'secret'     => $sealed,
			'created_at' => $now,
			'expires_at' => $now + self::TTL,
			'queued_at'  => (int) ( $prev['queued_at'] ?? 0 ),
			'synced_at'  => (int) ( $prev['synced_at'] ?? 0 ),
		);
		self::save( $state );
		return $state;
	}

	/**
	 * The private half and nonce, or null when there is no request or they
	 * cannot be opened (rotated salts).
	 *
	 * @param array<string,mixed> $state The request.
	 * @return array{sk:string,nonce:string}|null
	 */
	private static function secret( array $state ): ?array {
		if ( ! is_string( $state['secret'] ?? null ) || ! is_string( $state['public_key'] ?? null ) ) {
			return null;
		}
		$plain = Settings_Manager::decrypt_from_storage( $state['secret'] );
		if ( $plain === $state['secret'] ) {
			return null;
		}
		$data = json_decode( $plain, true );
		if ( ! is_array( $data ) || ! is_string( $data['sk'] ?? null ) || ! is_string( $data['nonce'] ?? null ) ) {
			return null;
		}
		if ( 1 !== preg_match( self::B64_32, $data['sk'] ) || 1 !== preg_match( self::B64_32, $data['nonce'] ) ) {
			return null;
		}
		return array(
			'sk'    => $data['sk'],
			'nonce' => $data['nonce'],
		);
	}

	/** @return array<string,mixed> */
	private static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/** @param array<string,mixed> $state */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * POST to the Hub with the site token. Waits for the answer: this runs
	 * from cron or WP-CLI, never on an admin page load.
	 *
	 * @param string              $path Under the Hub URL.
	 * @param array<string,mixed> $body JSON body.
	 * @return array{code:int,body:array<string,mixed>}
	 */
	private static function post( string $path, array $body ): array {
		$token = Mcp_Pairing::site_token();
		if ( '' === $token ) {
			return array(
				'code' => 0,
				'body' => array(),
			);
		}
		$resp = wp_remote_post(
			Mcp_Hub::hub_url() . $path,
			array(
				'timeout'     => 10,
				// The token rides in a header; a redirect would hand it on.
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'        => 'application/json',
					'X-XSpeed-Site-Token' => $token,
				),
				'body'        => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return array(
				'code' => 0,
				'body' => array(),
			);
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $resp ),
			'body' => is_array( $decoded ) ? $decoded : array(),
		);
	}

	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encodes key material, not code.
	}

	private static function unb64( string $text ): string {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]*\z/', $text ) ) {
			return '';
		}
		$raw = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes key material, not code.
		return false === $raw ? '' : $raw;
	}

	/** Write to the PHP error log, only when WP_DEBUG is on. Never a key. */
	private static function debug_log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated diagnostic.
			error_log( '[xspeed] ' . $message );
		}
	}
}
