<?php
/**
 * The key xSpeed Hub signs plugin-change grants with.
 *
 * A grant lets the Hub install or remove a plugin on this site
 * (`xspeed plugins`), so its key must come from a channel only a site admin
 * in a browser can open, or sealed to a keypair only this site holds after a
 * person approved the site's own request (Hub_Plugin_Management_Request). The connection token does not qualify: the MCP
 * Server panel offers it for pasting into AI clients. So the Hub mints 32
 * random bytes and sends them in the attach callback, which runs only after
 * an admin started the attach here (a signed nonce) or approved a connect
 * code. Every connect, whichever way it starts, sends a new key and the old
 * one stops working. Which workspace members may ask for a change is the
 * Hub's role check, made before it signs a grant; there is no separate
 * allow step on this site.
 *
 * Stored encrypted (Settings_Manager's secretbox envelope) in an option that
 * is not autoloaded. Nothing prints it: no panel, REST answer, CLI or MCP
 * output carries it, and only Grant_Verifier reads it. With no key, every
 * grant is refused and the Hub cannot install anything here.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

use XSpeed\Settings_Manager;

final class Hub_Grant_Key {

	/** Option holding the encrypted key. */
	public const OPTION = 'xspeed_hub_grant_key';

	/** Option holding the id of the admin whose attach stored the key. */
	public const OWNER_OPTION = 'xspeed_hub_grant_key_owner';

	/** 32 bytes, base64url without padding, as the Hub sends it. */
	private const PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

	/**
	 * Store a key the Hub sent in an attach callback. False when the value is
	 * not a key, or when it could not be stored encrypted (then nothing is
	 * stored and the Hub keeps installs off for this site).
	 *
	 * On multisite the key signs changes to plugins every site shares, so it
	 * is kept only for a network administrator's attach.
	 *
	 * @param string $encoded The key, base64url.
	 * @param int    $owner   The admin whose attach brought the key.
	 */
	public static function store( string $encoded, int $owner = 0 ): bool {
		// Exactly as sent: a padded key is refused, not trimmed (#958 QA round 6).
		if ( 1 !== preg_match( self::PATTERN, $encoded ) ) {
			return false;
		}
		if ( is_multisite() && ! self::owner_qualifies( $owner ) ) {
			return false;
		}
		$sealed = Settings_Manager::encrypt_for_storage( $encoded );
		if ( $sealed === $encoded ) {
			// No libsodium: refuse rather than keep a signing key in plain text.
			return false;
		}
		delete_option( self::OPTION );
		delete_option( self::OWNER_OPTION );
		// Whether this site still asks for a key was answered for this request.
		Hub_Plugin_Management_Request::reset_cache();
		if ( ! add_option( self::OPTION, $sealed, '', false ) ) {
			return false;
		}
		if ( $owner > 0 ) {
			add_option( self::OWNER_OPTION, (string) $owner, '', false );
		}
		return true;
	}

	/** The admin whose attach stored the key; 0 when none was recorded. */
	public static function owner(): int {
		$owner = get_option( self::OWNER_OPTION, 0 );
		return is_numeric( $owner ) ? max( 0, (int) $owner ) : 0;
	}

	/**
	 * Whether this admin may hold the key on multisite: a network
	 * administrator whose Hub link on this site still counts.
	 *
	 * @param int $user_id The admin.
	 */
	public static function owner_qualifies( int $user_id ): bool {
		return $user_id > 0 && is_super_admin( $user_id ) && Mcp_Hub::link_counts( $user_id );
	}

	/**
	 * The raw 32-byte key, or '' when there is none, it cannot be opened, or
	 * no user who can still manage options is attached to the Hub. Every
	 * path that ends the last link deletes the key, but a key left behind (a
	 * restored backup, a failed delete, a role changed in the database) must
	 * still not approve anything. With no capable admin link it is deleted
	 * here too, so a later promotion cannot bring it back: a role changed in
	 * the database fires no hook. site_attached() does not make this check,
	 * because a demoted admin's site is still connected to the Hub.
	 */
	public static function key(): string {
		if ( ! Mcp_Hub::admin_link_exists() ) {
			self::clear();
			return '';
		}
		// On multisite a site admin's link never carries the key, and the
		// network administrator who brought it must still be one and still
		// be linked here. A revoked super admin fires a hook, a database
		// edit does not, so this is checked on every read.
		if ( is_multisite() && ! self::owner_qualifies( self::owner() ) ) {
			self::clear();
			return '';
		}
		if ( ! Mcp_Hub::site_attached() ) {
			return '';
		}
		$stored = get_option( self::OPTION, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		$encoded = Settings_Manager::decrypt_from_storage( $stored );
		if ( $encoded === $stored || 1 !== preg_match( self::PATTERN, $encoded ) ) {
			return '';
		}
		$raw = base64_decode( strtr( $encoded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the key, not code.
		return ( false === $raw || 32 !== strlen( $raw ) ) ? '' : $raw;
	}

	/**
	 * Whether a key that opens is stored, without the admin-link check key()
	 * makes. Only for a caller that has just made that check itself
	 * (Hub_Plugin_Management_Request::wanted()), so an admin page load scans
	 * the linked users once, not twice. Never a reason to sign or verify.
	 */
	public static function stored(): bool {
		$stored = get_option( self::OPTION, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return false;
		}
		$encoded = Settings_Manager::decrypt_from_storage( $stored );
		return $encoded !== $stored && 1 === preg_match( self::PATTERN, $encoded );
	}

	/** Whether installs from the Hub are on: the site is attached and a usable key is stored. */
	public static function present(): bool {
		return '' !== self::key();
	}

	/** Delete the key: the Hub can no longer change plugins here. */
	public static function clear(): void {
		delete_option( self::OPTION );
		delete_option( self::OWNER_OPTION );
		Hub_Plugin_Management_Request::reset_cache();
	}

	/** `hub_installs` in `xspeed plugins status`: 'allowed' with a usable key, 'off' without one. */
	public static function installs_state(): string {
		return self::present() ? 'allowed' : 'off';
	}

	/**
	 * What to do when installs are off, for `xspeed plugins status`; '' when
	 * they are on. A site connected before the Hub sent keys has none. An
	 * attach brings one (Hub_Permission_Upgrade), or the site asks and a
	 * person approves on the Hub (Hub_Plugin_Management_Request). Over the
	 * site-token channel the key travels only sealed to a keypair the site
	 * made, so a leaked token cannot grant itself installs.
	 */
	public static function installs_hint(): string {
		return self::present() ? '' : __( 'In xSpeed Hub, choose Upgrade permission for this site to manage its plugins from the Hub.', 'xspeed' );
	}
}
