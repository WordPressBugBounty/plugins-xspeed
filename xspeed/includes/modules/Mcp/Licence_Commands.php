<?php
/**
 * `wp xspeed licences …`: list and manage the licences other plugins
 * register on this site (#954).
 *
 * Generic over Licence_Registry: no product is named here. The Hub reads
 * these as MCP tools, so every command takes --format=json and prints one
 * JSON object or array; a failure prints its JSON first and then fails with
 * "<code>: <message>", where the code is the licensing library's own.
 *
 * The key is an input only. It is never printed, and Mcp_Activity_Log and
 * Mcp_Approvals redact an argument named `key`.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

use XSpeed\Request_Token;

defined( 'ABSPATH' ) || exit;

final class Licence_Commands {

	/** Seconds between two rechecks of one licence. */
	public const RECHECK_INTERVAL = 60;

	/** Option-name prefix of the per-licence recheck slot. The value is when it was taken. */
	public const RECHECK_SLOT = 'xspeed_licence_recheck_';

	/**
	 * The command specs, for McpModule::cli_commands().
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function specs(): array {
		$format = array(
			'name'        => 'format',
			'type'        => 'assoc',
			'optional'    => true,
			'description' => 'table (default) or json (for scripts and the Hub).',
			'options'     => array( 'table', 'json' ),
		);
		$item   = array(
			'name'        => 'item',
			'type'        => 'assoc',
			'description' => 'Store item id of the licence, from `licences list`.',
		);
		$grant  = array(
			'name'        => 'grant',
			'type'        => 'assoc',
			'optional'    => true,
			// An optional value, so WP-CLI hands a bare `--grant` to the
			// command as `true` for claim_grant() to refuse. With a required
			// value WP-CLI drops the flag after a warning and the command
			// ran as if no grant had been sent (#957).
			'value'       => array(
				'name'     => 'grant',
				'optional' => true,
			),
			'description' => 'A one-time grant from the connected service for this change to this licence. Over MCP it replaces the configure scope (activate, otp) or the site owner\'s approval (deactivate). Works once.',
		);

		return array(
			array(
				'name'      => 'xspeed licences list',
				'risk'      => 'read',
				'callback'  => array( self::class, 'cli_list' ),
				'shortdesc' => 'List the licences plugins on this site have registered: item id, plugin, status, masked key, expiry, grace, seats and when the store last confirmed it.',
				'ai_hint'   => 'Read which licensed plugins this site has and the state of each licence. Reads stored data only and makes no outside call. The key is never shown, only a masked form. Pass format=json for the full rows.',
				'synopsis'  => array( $format ),
			),
			array(
				'name'      => 'xspeed licences activate',
				'risk'           => 'write',
				// The key is a credential, so an MCP call needs the explicit
				// `configure` grant, as writing any other credential does, or
				// a one-time grant for this licence from the connected service.
				'configure'      => true,
				'grant_approves' => Licence_Grant::approves( Licence_Grant::ACTIVATE ),
				'capabilities'   => array( self::class, 'capabilities' ),
				'callback'       => array( self::class, 'cli_activate' ),
				'shortdesc' => 'Activate a licence key for one registered plugin. Answers activated, required_otp (the store emailed a code) or the store\'s reason.',
				'ai_hint'   => 'Activate a licence key on this site for the plugin with this item id, using one seat of the licence. Returns result "activated", or "required_otp" when the store emailed a code to the licence owner (then call xspeed_licences_otp with that code), or the store\'s reason code such as no_activations_left, expired, revoked or item_name_mismatch. Needs the configure scope or a one-time grant. Never repeat the key back to the user.',
				'synopsis'  => array(
					$item,
					array(
						'name'        => 'key',
						'type'        => 'assoc',
						'description' => 'The licence key. Never printed or logged.',
					),
					$grant,
					$format,
				),
			),
			array(
				'name'           => 'xspeed licences otp',
				'risk'           => 'write',
				// Finishes the activation the key started, so it is held to
				// the same rule.
				'configure'      => true,
				'grant_approves' => Licence_Grant::approves( Licence_Grant::OTP ),
				'capabilities'   => array( self::class, 'capabilities' ),
				'callback'       => array( self::class, 'cli_otp' ),
				'shortdesc' => 'Finish an activation the store held for an emailed code, or ask for the code again with "resend".',
				'ai_hint'   => 'Finish a licence activation that answered required_otp: pass the code the licence owner received by email. With action "resend" the store emails a new code instead. Works only within an hour of the activation. Needs the configure scope or a one-time grant.',
				'synopsis'  => array(
					array(
						'name'        => 'action',
						'type'        => 'positional',
						'optional'    => true,
						'description' => 'Leave out to submit --code; "resend" to have the code emailed again.',
						'options'     => array( 'resend' ),
					),
					$item,
					array(
						'name'        => 'code',
						'type'        => 'assoc',
						'optional'    => true,
						'description' => 'The code from the email. Required unless the action is resend.',
					),
					$grant,
					$format,
				),
			),
			array(
				'name'           => 'xspeed licences deactivate',
				'risk'           => 'destructive',
				// A one-time grant for this licence replaces the owner's
				// click in wp-admin; the command claims it when it runs.
				'grant_approves' => Licence_Grant::approves( Licence_Grant::DEACTIVATE ),
				'capabilities'   => array( self::class, 'capabilities' ),
				'callback'       => array( self::class, 'cli_deactivate' ),
				'shortdesc' => 'Deactivate the licence of one registered plugin on this site, freeing its seat.',
				'ai_hint'   => 'Deactivate the licence on this site for the plugin with this item id. The seat goes back to the licence and the plugin\'s licensed features stop here until a key is activated again. Waits for the site owner\'s approval unless a one-time grant for this licence is passed.',
				'synopsis'  => array( $item, $grant, $format ),
			),
			array(
				'name'           => 'xspeed licences set-key',
				'risk'           => 'write',
				// Takes a credential like activate, and the grant is what lets
				// it skip the store's activation, so it is never run without
				// one (cli_set_key()).
				'configure'      => true,
				'grant_approves' => Licence_Grant::approves( Licence_Grant::SET_KEY ),
				'capabilities'   => array( self::class, 'capabilities' ),
				'callback'       => array( self::class, 'cli_set_key' ),
				'shortdesc'      => 'Store a licence key the connected service already activated at the store, without activating it again. Needs a one-time grant.',
				'ai_hint'        => 'Hand a licence key that xSpeed Hub already activated for this site at the store to the plugin with this item id. The plugin stores it as activated without the store\'s activation call, so no code is emailed, then checks it with the store. Returns result "key_set" and the licence status, or the store\'s reason (such as invalid or site_inactive) when the check refuses the key, or licence_set_key_unsupported when no plugin here can take a key this way. Always needs a one-time grant for licence_set_key on this item. Never repeat the key back to the user.',
				'synopsis'       => array(
					$item,
					array(
						'name'        => 'key',
						'type'        => 'assoc',
						'description' => 'The licence key, already activated for this site. Never printed or logged.',
					),
					array(
						'name'        => 'grant',
						'type'        => 'assoc',
						'description' => 'A one-time grant from the connected service for licence_set_key on this item. Required, also on WP-CLI. Works once.',
					),
					$format,
				),
			),
			array(
				'name'      => 'xspeed licences recheck',
				'risk'      => 'read',
				'callback'  => array( self::class, 'cli_recheck' ),
				'shortdesc' => 'Ask the store for the current state of one licence now. At most once a minute per licence.',
				'ai_hint'   => 'Ask the licence store for the current state of one licence (expired, renewed, seats) instead of the stored one. Changes nothing on the licence. Allowed once a minute per licence.',
				'synopsis'  => array( $item, $format ),
			),
		);
	}

	/** Capability a licence change needs from the person an MCP call acts for, on multisite. */
	public const NETWORK_CAPABILITY = 'manage_network_options';

	/**
	 * The `capabilities` declaration of the licence write commands. A licence
	 * key and its seats belong to whoever runs the network, so on multisite
	 * an MCP call that activates, deactivates or sets one acts for a network
	 * administrator. Nothing on a single site.
	 *
	 * @return string[]
	 */
	public static function capabilities(): array {
		return is_multisite() ? array( self::NETWORK_CAPABILITY ) : array();
	}

	/**
	 * Inside an MCP call on multisite, refuse unless the person it acts for
	 * may change licences here. The dispatcher checks this first; this is
	 * the second check, where the change is made. WP-CLI on the server is
	 * not an MCP call and passes.
	 *
	 * @param int   $item_id Store item id.
	 * @param array $assoc   Named options.
	 */
	private static function require_principal( int $item_id, array $assoc ): void {
		if ( ! is_multisite() || ! Mcp_Tools::in_dispatch() ) {
			return;
		}
		$grant = Licence_Grant::option( $assoc );
		if ( Mcp_Principal::can( self::capabilities(), is_string( $grant ) && '' !== $grant ) ) {
			return;
		}
		$refusal = Mcp_Principal::refusal( self::capabilities() );
		self::fail( self::refusal( $item_id, 'capability_required', $refusal->get_error_message() ), $assoc );
	}

	/**
	 * `wp xspeed licences list`.
	 *
	 * @param array $args  Positional args (unused).
	 * @param array $assoc --format.
	 */
	public static function cli_list( array $args, array $assoc ): void {
		unset( $args );
		$rows = array();
		foreach ( Licence_Registry::entries() as $entry ) {
			$rows[] = Licence_Registry::status( $entry );
		}

		if ( self::json( $assoc ) ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}

		if ( array() === $rows ) {
			\WP_CLI::log( __( 'No plugin on this site has registered a licence.', 'xspeed' ) );
			return;
		}

		\WP_CLI::log( sprintf( '%-9s %-34s %-15s %-22s %-20s %-9s %s', 'item', 'plugin', 'status', 'key', 'expires', 'seats', 'verified' ) );
		foreach ( $rows as $row ) {
			\WP_CLI::log(
				sprintf(
					'%-9d %-34s %-15s %-22s %-20s %-9s %s',
					$row['item_id'],
					'' === $row['plugin'] ? '-' : $row['plugin'],
					$row['status'] . ( is_array( $row['grace'] ) && $row['grace']['in_grace'] ? ' (grace)' : '' ),
					'' === $row['masked_key'] ? '-' : $row['masked_key'],
					null === $row['expires'] ? '-' : (string) $row['expires'],
					self::seats( $row ),
					null === $row['verified_at'] ? '-' : gmdate( 'Y-m-d H:i', (int) $row['verified_at'] ) . ' UTC'
				)
			);
		}
	}

	/**
	 * `wp xspeed licences activate --item=<id> --key=<key>`.
	 *
	 * @param array $args  Positional args (unused).
	 * @param array $assoc --item, --key, --format.
	 */
	public static function cli_activate( array $args, array $assoc ): void {
		unset( $args );
		$entry = self::entry_or_fail( $assoc );
		// Trimmed on purpose: a person types or pastes this key, and the
		// store, not xSpeed, decides whether it is valid. The licensing
		// library's own activation form trims it the same way.
		$key = isset( $assoc['key'] ) && is_scalar( $assoc['key'] ) ? trim( (string) $assoc['key'] ) : '';
		if ( '' === $key ) {
			self::fail( self::refusal( $entry['item_id'], 'empty_license', __( 'Pass the licence key with --key.', 'xspeed' ) ), $assoc );
		}

		self::require_principal( $entry['item_id'], $assoc );
		self::claim_grant( $entry, Licence_Grant::ACTIVATE, $assoc, Licence_Grant::context( Licence_Grant::ACTIVATE, $assoc ) );
		$outcome = Licence_Registry::run( $entry, 'activate', $key );
		unset( $key );

		if ( ! $outcome['ok'] ) {
			self::fail( $outcome, $assoc );
		}

		if ( 'required_otp' === $outcome['result'] ) {
			self::done(
				$outcome,
				$assoc,
				sprintf(
					/* translators: %d: item id. */
					__( 'The store emailed a code to the licence owner. Finish with: wp xspeed licences otp --item=%d --code=<code>', 'xspeed' ),
					$entry['item_id']
				)
			);
			return;
		}

		self::done( $outcome, $assoc, self::state_line( __( 'Activated', 'xspeed' ), $outcome['status'] ) );
	}

	/**
	 * `wp xspeed licences otp --item=<id> --code=<code>` and
	 * `wp xspeed licences otp resend --item=<id>`.
	 *
	 * @param array $args  [ 'resend' ] or empty.
	 * @param array $assoc --item, --code, --format.
	 */
	public static function cli_otp( array $args, array $assoc ): void {
		$action = isset( $args[0] ) ? strtolower( trim( (string) $args[0] ) ) : '';
		if ( '' !== $action && 'resend' !== $action ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: the action given. */
					__( 'Unknown action "%s". Leave it out to submit --code, or use "resend".', 'xspeed' ),
					$action
				)
			);
		}
		$entry = self::entry_or_fail( $assoc );

		if ( 'resend' !== $action && '' === ( isset( $assoc['code'] ) && is_scalar( $assoc['code'] ) ? trim( (string) $assoc['code'] ) : '' ) ) {
			self::fail( self::refusal( $entry['item_id'], 'invalid_otp', __( 'Pass the code from the email with --code.', 'xspeed' ) ), $assoc );
		}
		self::require_principal( $entry['item_id'], $assoc );
		self::claim_grant( $entry, Licence_Grant::OTP, $assoc, Licence_Grant::context( Licence_Grant::OTP, $assoc, $action ) );

		if ( 'resend' === $action ) {
			$outcome = Licence_Registry::run( $entry, 'resend_otp' );
			if ( ! $outcome['ok'] ) {
				self::fail( $outcome, $assoc );
			}
			self::done( $outcome, $assoc, __( 'The store emailed a new code to the licence owner.', 'xspeed' ) );
			return;
		}

		// Trimmed on purpose, like the key: a person copies this code from
		// an email, and the store checks it. The library's own code form
		// trims it the same way.
		$code = isset( $assoc['code'] ) && is_scalar( $assoc['code'] ) ? trim( (string) $assoc['code'] ) : '';
		if ( '' === $code ) {
			self::fail( self::refusal( $entry['item_id'], 'invalid_otp', __( 'Pass the code from the email with --code.', 'xspeed' ) ), $assoc );
		}

		$outcome = Licence_Registry::run( $entry, 'submit_otp', $code );
		if ( ! $outcome['ok'] ) {
			self::fail( $outcome, $assoc );
		}
		self::done( $outcome, $assoc, self::state_line( __( 'Activated', 'xspeed' ), $outcome['status'] ) );
	}

	/**
	 * `wp xspeed licences deactivate --item=<id>`.
	 *
	 * @param array $args  Positional args (unused).
	 * @param array $assoc --item, --format.
	 */
	public static function cli_deactivate( array $args, array $assoc ): void {
		unset( $args );
		$entry = self::entry_or_fail( $assoc );
		self::require_principal( $entry['item_id'], $assoc );
		self::claim_grant( $entry, Licence_Grant::DEACTIVATE, $assoc );
		$outcome = Licence_Registry::run( $entry, 'deactivate' );
		if ( ! $outcome['ok'] ) {
			self::fail( $outcome, $assoc );
		}
		self::done(
			$outcome,
			$assoc,
			sprintf(
				/* translators: %d: item id. */
				__( 'Deactivated the licence for item %d. Its seat is free.', 'xspeed' ),
				$entry['item_id']
			)
		);
	}

	/**
	 * `wp xspeed licences set-key --item=<id> --key=<key> --grant=<grant>` (#973).
	 *
	 * The item need not be in the registry: the add-on that owns it answers
	 * the `xspeed_licence_set_key` filter, and the registry only shapes the
	 * status when it has the item.
	 *
	 * @param array $args  Positional args (unused).
	 * @param array $assoc --item, --key, --grant, --format.
	 */
	public static function cli_set_key( array $args, array $assoc ): void {
		unset( $args );
		$item_id = self::item_id_or_fail( $assoc );
		// Not trimmed, unlike activate's --key: this key comes from the
		// connected service, which activated exactly this string, and the
		// add-on stores it as activated before the store confirms it. A
		// changed copy is refused, not repaired into another key.
		$key = isset( $assoc['key'] ) && is_string( $assoc['key'] ) ? $assoc['key'] : '';
		if ( '' === $key ) {
			self::fail( self::refusal( $item_id, 'empty_license', __( 'Pass the licence key with --key.', 'xspeed' ) ), $assoc );
		}
		if ( ! self::is_exact_key( $key ) ) {
			self::fail( self::refusal( $item_id, 'invalid_key_format', __( 'The licence key was not sent exactly as the connected service activated it.', 'xspeed' ) ), $assoc );
		}

		// Never without a grant, whichever route the call took: the grant is
		// the connected service's word that the seat is already activated.
		self::require_principal( $item_id, $assoc );
		$grant   = Licence_Grant::option( $assoc );
		$claimed = Licence_Grant::verify_and_claim( $grant, Licence_Grant::SET_KEY, $item_id, Licence_Grant::context( Licence_Grant::SET_KEY, $assoc ) );
		if ( true !== $claimed ) {
			self::fail( self::refusal( $item_id, (string) $claimed->get_error_code(), (string) $claimed->get_error_message() ), $assoc );
		}

		$outcome = Licence_Registry::set_key( $item_id, $key );
		unset( $key );

		if ( ! $outcome['ok'] ) {
			self::fail( $outcome, $assoc );
		}
		self::done( $outcome, $assoc, self::state_line( __( 'Key stored for', 'xspeed' ), $outcome['status'] ) );
	}

	/**
	 * Whether a key is printable ASCII with no spaces, line breaks, tags or
	 * percent signs, in full: sanitize_text_field() would leave it as it is.
	 * Through the same exact check every other token uses (Request_Token, #958).
	 *
	 * @param string $key The key as sent.
	 */
	private static function is_exact_key( string $key ): bool {
		return '' !== Request_Token::exact( $key, '/\A[\x21-\x7E]{1,255}\z/' ) && false === strpbrk( $key, '<>%' );
	}

	/**
	 * `wp xspeed licences recheck --item=<id>`.
	 *
	 * @param array $args  Positional args (unused).
	 * @param array $assoc --item, --format.
	 */
	public static function cli_recheck( array $args, array $assoc ): void {
		unset( $args );
		$entry = self::entry_or_fail( $assoc );

		// Taken before the request, so calls that arrive while it runs wait too.
		$wait = self::claim_recheck_slot( $entry['item_id'] );
		if ( $wait > 0 ) {
			$refusal                = self::refusal(
				$entry['item_id'],
				'recheck_too_soon',
				sprintf(
					/* translators: %d: seconds. */
					__( 'This licence was checked less than a minute ago. Try again in %d seconds.', 'xspeed' ),
					$wait
				)
			);
			$refusal['retry_after'] = $wait;
			self::fail( $refusal, $assoc );
		}

		$outcome = Licence_Registry::run( $entry, 'recheck' );
		if ( ! $outcome['ok'] ) {
			// A store answer such as "expired" is still a finished check:
			// carry the state it left, so the caller sees both.
			if ( 'license' === $outcome['type'] ) {
				$outcome['status'] = Licence_Registry::status( $entry );
			}
			self::fail( $outcome, $assoc );
		}
		self::done( $outcome, $assoc, self::state_line( __( 'Checked', 'xspeed' ), $outcome['status'] ) );
	}

	/**
	 * Take this licence's recheck slot for the next minute.
	 *
	 * A read followed by a write let concurrent calls all read "free" and
	 * all run: 8 at once ran the store check two or three times. The INSERT
	 * is the claim instead: the option name is unique, so exactly one caller
	 * gets the row. A slot older than a minute is taken over by a DELETE
	 * that names its old value, so of two callers that both find it stale,
	 * only one removes it and gets the next INSERT.
	 *
	 * @param int $item_id Store item id.
	 * @return int 0 when the slot is ours, else seconds until it frees.
	 */
	private static function claim_recheck_slot( int $item_id ): int {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return self::RECHECK_INTERVAL;
		}

		$name = self::RECHECK_SLOT . $item_id;
		$now  = time();

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the claim needs the server's rows-affected count; no cache can answer it.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$name,
					(string) $now
				)
			);
			if ( 1 === (int) $inserted ) {
				return 0;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the slot is read where it was written, never through the options cache.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null === $value ) {
				// Freed between our INSERT and this read: try the INSERT again.
				continue;
			}
			$taken = (int) $value;
			$wait  = self::RECHECK_INTERVAL - ( $now - $taken );
			if ( $taken > 0 && $wait > 0 ) {
				return min( self::RECHECK_INTERVAL, $wait );
			}

			// Stale (or unreadable): only the caller whose DELETE still sees
			// the value it read may try the INSERT again.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional delete; its rows-affected count decides who takes over.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
					$name,
					(string) $value
				)
			);
			if ( 1 !== (int) $deleted ) {
				return self::RECHECK_INTERVAL;
			}
		}

		return self::RECHECK_INTERVAL;
	}

	/**
	 * The item id --item names, or a failure.
	 *
	 * @param array $assoc Named options.
	 */
	private static function item_id_or_fail( array $assoc ): int {
		$raw     = isset( $assoc['item'] ) && is_scalar( $assoc['item'] ) ? trim( (string) $assoc['item'] ) : '';
		$item_id = ctype_digit( $raw ) ? (int) $raw : 0;
		if ( $item_id <= 0 ) {
			self::fail( self::refusal( 0, 'unknown_item', __( 'Pass the licence\'s item id with --item. `wp xspeed licences list` shows them.', 'xspeed' ) ), $assoc );
		}

		return $item_id;
	}

	/**
	 * The entry named by --item, or a failure.
	 *
	 * @param array $assoc Named options.
	 * @return array A clean registry entry.
	 */
	private static function entry_or_fail( array $assoc ): array {
		$item_id = self::item_id_or_fail( $assoc );
		$entry = Licence_Registry::entry( $item_id );
		if ( null === $entry ) {
			self::fail(
				self::refusal(
					$item_id,
					'unknown_item',
					sprintf(
						/* translators: %d: item id. */
						__( 'No plugin on this site has registered a licence with item id %d. `wp xspeed licences list` shows the ones that have.', 'xspeed' ),
						$item_id
					)
				),
				$assoc
			);
		}

		return $entry;
	}

	/**
	 * When the call carries --grant, check it for this action on this
	 * licence and mark it used, or fail. Without --grant nothing happens:
	 * the scope or approval check before the command already decided.
	 *
	 * Claimed before the change, so a grant sent twice runs once even when
	 * the first call fails at the store.
	 *
	 * @param array                $entry   A clean registry entry.
	 * @param string               $action  A Licence_Grant action.
	 * @param array                $assoc   Named options.
	 * @param array<string,string> $context Licence_Grant::context() for the call.
	 */
	private static function claim_grant( array $entry, string $action, array $assoc, array $context = array() ): void {
		// Exactly as sent: a grant of spaces or with a trailing newline is
		// refused by verify_and_claim(), not trimmed into "no grant" or into
		// the signed one.
		$grant = Licence_Grant::option( $assoc );
		if ( '' === $grant ) {
			return;
		}

		$claimed = Licence_Grant::verify_and_claim( $grant, $action, $entry['item_id'], $context );
		if ( true !== $claimed ) {
			self::fail( self::refusal( $entry['item_id'], (string) $claimed->get_error_code(), (string) $claimed->get_error_message() ), $assoc );
		}
	}

	/**
	 * A failure xSpeed itself decided, in Licence_Registry::run()'s shape.
	 *
	 * @return array{ok:false,item_id:int,code:string,type:string,message:string}
	 */
	private static function refusal( int $item_id, string $code, string $message ): array {
		return array(
			'ok'      => false,
			'item_id' => $item_id,
			'code'    => $code,
			'type'    => 'license',
			'message' => $message,
		);
	}

	/**
	 * Print a failure and stop. JSON callers get the object first, then the
	 * command fails with "<code>: <message>" either way.
	 *
	 * @param array $outcome Failure shape.
	 * @param array $assoc   Named options.
	 */
	private static function fail( array $outcome, array $assoc ): void {
		if ( self::json( $assoc ) ) {
			\WP_CLI::line( (string) wp_json_encode( $outcome ) );
		}
		\WP_CLI::error( $outcome['code'] . ': ' . $outcome['message'] );
	}

	/**
	 * Print a success.
	 *
	 * @param array  $outcome Success shape.
	 * @param array  $assoc   Named options.
	 * @param string $message Line for people.
	 */
	private static function done( array $outcome, array $assoc, string $message ): void {
		if ( self::json( $assoc ) ) {
			\WP_CLI::line( (string) wp_json_encode( $outcome ) );
			return;
		}
		\WP_CLI::success( $message );
	}

	/** "Activated item 123: valid, expires 2027-01-31 23:59:59, 2/5 seats." */
	private static function state_line( string $verb, array $status ): string {
		$parts = array( $status['status'] );
		if ( null !== $status['expires'] ) {
			/* translators: %s: expiry date as the store sent it, or "lifetime". */
			$parts[] = sprintf( __( 'expires %s', 'xspeed' ), (string) $status['expires'] );
		}
		if ( '-' !== self::seats( $status ) ) {
			/* translators: %s: seats used and allowed, e.g. "2/5". */
			$parts[] = sprintf( __( '%s seats', 'xspeed' ), self::seats( $status ) );
		}

		return sprintf( '%1$s item %2$d: %3$s.', $verb, $status['item_id'], implode( ', ', $parts ) );
	}

	/** Seats as "used/limit", "used/unlimited" or "-". */
	private static function seats( array $status ): string {
		if ( null === $status['site_count'] ) {
			return '-';
		}
		$limit = $status['license_limit'];
		if ( null === $limit ) {
			$limit = '?';
		} elseif ( 'unlimited' === $limit || 0 === $limit ) {
			// The store reports an unlimited licence as a limit of 0.
			$limit = 'unlimited';
		}

		return $status['site_count'] . '/' . $limit;
	}

	/** Whether the caller asked for JSON. */
	private static function json( array $assoc ): bool {
		return isset( $assoc['format'] ) && 'json' === $assoc['format'];
	}
}
