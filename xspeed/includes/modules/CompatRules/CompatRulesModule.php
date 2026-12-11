<?php
/**
 * Compatibility rules — the opt-in, status and commands for the signed
 * rules file that Compat_Rules downloads (#1048).
 *
 * Free: the rules keep Free's own Defer JS and Delay JS from breaking a
 * site, so the fix for that breakage cannot sit behind a licence.
 *
 * The switch is a consent field: the site owner turns it on from the
 * dashboard or real WP-CLI, and an MCP call can only turn it off, because
 * turning it on starts a weekly request to a server outside the site.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\CompatRules;

defined( 'ABSPATH' ) || exit;

use XSpeed\Compat_Rules;
use XSpeed\Module;

final class CompatRulesModule extends Module {

	public const SLUG    = 'compat-rules';
	public const TIER    = self::TIER_FREE;
	public const VERSION = '1.0.0';

	public function ui_metadata(): array {
		return array(
			'label'       => __( 'Compatibility rules', 'xspeed' ),
			'icon'        => 'Shield',
			'description' => __( 'Get fixes for scripts that break under Defer JS or Delay JS between plugin updates.', 'xspeed' ),
			'group'       => 'tools',
		);
	}

	public function settings_schema(): array {
		return array(
			'remote_rules' => array(
				'type'        => 'bool',
				'default'     => false,
				// Turning it on contacts an outside server; only the owner may.
				'consent'     => true,
				'label'       => __( 'Download compatibility rule updates', 'xspeed' ),
				'description' => __( 'Once a week, and after each xSpeed update, downloads from app.xspeedcache.com a signed list of scripts that must never be deferred or delayed. Only the xSpeed version is sent. The list can only keep more scripts unchanged; the rules built into xSpeed always apply.', 'xspeed' ),
			),
		);
	}

	public function is_active(): ?bool {
		return Compat_Rules::enabled();
	}

	public function boot(): void {
		add_action( Compat_Rules::CRON_HOOK, array( Compat_Rules::class, 'refresh' ) );
		add_action( 'xspeed_settings_saved', array( $this, 'on_saved' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'maybe_schedule' ) );
	}

	/**
	 * Follow the switch: on starts the weekly check and checks now, off
	 * stops it and drops the downloaded rules.
	 *
	 * @param string              $slug  Module whose settings were saved.
	 * @param array<string,mixed> $clean Settings as stored.
	 */
	public function on_saved( $slug, $clean ): void {
		if ( self::SLUG !== $slug || ! is_array( $clean ) ) {
			return;
		}
		Compat_Rules::reset();
		if ( ! empty( $clean['remote_rules'] ) ) {
			Compat_Rules::schedule();
			// Re-saving with the switch already on must not download again.
			// The first download runs in the background, so the save does
			// not wait on the rules server.
			if ( self::needs_first_check() ) {
				Compat_Rules::schedule_now();
			}
			return;
		}
		Compat_Rules::unschedule();
		Compat_Rules::clear();
	}

	/** On, but nothing has been downloaded and accepted yet. */
	private static function needs_first_check(): bool {
		$state = Compat_Rules::state();
		return 0 === (int) $state['checked_at'] || ! is_array( $state['rules'] );
	}

	/**
	 * Keep the weekly event booked, and check once after an update: a new
	 * version may read rules the old one ignored. Covers every way of
	 * updating, including uploading a zip, which fires no upgrader hook
	 * this plugin could rely on.
	 */
	public function maybe_schedule(): void {
		if ( ! Compat_Rules::enabled() ) {
			return;
		}
		Compat_Rules::schedule();
		$checked_with = (string) Compat_Rules::state()['plugin_version'];
		if ( defined( 'XSPEED_VERSION' ) && XSPEED_VERSION !== $checked_with && ! wp_next_scheduled( Compat_Rules::CRON_HOOK, array( 'update' ) ) ) {
			wp_schedule_single_event( time() + 60, Compat_Rules::CRON_HOOK, array( 'update' ) );
		}
	}

	public function deactivate(): void {
		Compat_Rules::unschedule();
	}

	/**
	 * The rules source, version and last check, above the switch.
	 *
	 * @return array[]
	 */
	public function ui_notices(): array {
		$s = Compat_Rules::status();
		if ( ! $s['enabled'] ) {
			return array(
				array(
					'tone'  => 'info',
					'title' => __( 'Using the rules built into xSpeed', 'xspeed' ),
					'body'  => __( 'Nothing is downloaded. Turn on the switch below to receive fixes between updates.', 'xspeed' ),
				),
			);
		}
		if ( ! $s['checked_at'] ) {
			return array(
				array(
					'tone'  => 'info',
					'title' => __( 'Using the rules built into xSpeed', 'xspeed' ),
					'body'  => __( 'The first download runs in the background. Reload this page in a moment to see the result.', 'xspeed' ),
				),
			);
		}
		$checked = $this->when( $s['checked_at'] );
		$body    = 'downloaded' === $s['source']
			? sprintf(
				/* translators: 1: rules version, 2: number of script rules, 3: when the file was accepted, 4: when the site last checked. */
				_n( 'Version %1$d adds %2$d script rule to the built-in rules: matching scripts are never deferred or delayed. Accepted %3$s. Last checked %4$s.', 'Version %1$d adds %2$d script rules to the built-in rules: matching scripts are never deferred or delayed. Accepted %3$s. Last checked %4$s.', $s['rules'], 'xspeed' ),
				$s['version'],
				$s['rules'],
				$this->when( $s['accepted_at'] ),
				$checked
			)
			/* translators: %s: when the site last checked. */
			: sprintf( __( 'No downloaded rules are in use; the built-in rules apply. Last checked %s.', 'xspeed' ), $checked );

		$notices = array(
			array(
				'tone'  => 'downloaded' === $s['source'] ? 'success' : 'info',
				'title' => 'downloaded' === $s['source']
					/* translators: %d: rules version. */
					? sprintf( __( 'Using downloaded rules, version %d', 'xspeed' ), $s['version'] )
					: __( 'Using the rules built into xSpeed', 'xspeed' ),
				'body'  => $body,
			),
		);
		if ( 'error' === $s['last_result'] ) {
			$notices[] = array(
				'tone'  => 'warn',
				'title' => __( 'The last check was rejected', 'xspeed' ),
				'body'  => Compat_Rules::error_text( $s['last_error'] ) . ' ' . (
					'downloaded' === $s['source']
						/* translators: %d: rules version still in use. */
						? sprintf( __( 'Version %d stays in use.', 'xspeed' ), $s['version'] )
						: __( 'The built-in rules stay in use.', 'xspeed' )
				),
			);
		}
		return $notices;
	}

	/**
	 * "5 minutes ago" for a timestamp.
	 *
	 * @param int $ts Unix time.
	 */
	private function when( int $ts ): string {
		if ( $ts <= 0 ) {
			return __( 'never', 'xspeed' );
		}
		/* translators: %s: human time difference, such as "5 mins". */
		return sprintf( __( '%s ago', 'xspeed' ), human_time_diff( $ts, time() ) );
	}

	public function cli_commands(): array {
		return array(
			array(
				'name'      => 'xspeed compat-rules',
				'risk'      => array(
					''        => 'read',
					'status'  => 'read',
					'refresh' => 'write',
					'enable'  => 'owner',
					'disable' => 'write',
				),
				'callback'  => array( $this, 'cli_handler' ),
				'shortdesc' => 'Show, refresh, or turn on or off the downloaded compatibility rules.',
				'ai_hint'   => 'Which compatibility rules (scripts never deferred or delayed) this site uses: built-in only, or a signed downloaded list, with its version and last check. Use when a script broke under Delay JS or Defer JS and you want to know whether the published fix has reached this site; refresh checks now.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'optional' => true,
						'options'  => array( 'status', 'refresh', 'enable', 'disable' ),
					),
				),
			),
		);
	}

	/**
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function cli_handler( $args = array(), $assoc_args = array() ): void {
		unset( $assoc_args );
		$action = isset( $args[0] ) ? (string) $args[0] : 'status';

		if ( 'enable' === $action || 'disable' === $action ) {
			$first = 'enable' === $action && ( ! Compat_Rules::enabled() || self::needs_first_check() );
			$this->update_settings( array( 'remote_rules' => 'enable' === $action ) );
			// A command can wait for the server, and its output should say
			// what was downloaded, so it checks now instead of in the
			// background.
			if ( $first && Compat_Rules::enabled() ) {
				wp_clear_scheduled_hook( Compat_Rules::CRON_HOOK, array( 'enable' ) );
				$r = Compat_Rules::refresh();
				if ( 'error' === $r['result'] ) {
					\WP_CLI::warning( $r['error'] . ': ' . Compat_Rules::error_text( $r['error'] ) );
				}
			}
		} elseif ( 'refresh' === $action ) {
			if ( ! Compat_Rules::enabled() ) {
				\WP_CLI::error( 'Downloaded rules are off, so nothing was downloaded. Turn them on with: wp xspeed compat-rules enable' );
				return;
			}
			$r = Compat_Rules::refresh();
			if ( 'error' === $r['result'] ) {
				\WP_CLI::warning( $r['error'] . ': ' . Compat_Rules::error_text( $r['error'] ) );
			}
		} elseif ( 'status' !== $action ) {
			\WP_CLI::error( "Unknown action '{$action}'. Use status, refresh, enable or disable." );
			return;
		}

		$s = Compat_Rules::status();
		\WP_CLI::log( 'download:     ' . ( $s['enabled'] ? 'on' : 'off' ) );
		\WP_CLI::log( 'source:       ' . $s['source'] );
		\WP_CLI::log( 'version:      ' . ( $s['version'] ? (string) $s['version'] : '-' ) );
		\WP_CLI::log( 'issued:       ' . ( '' !== $s['issued'] ? $s['issued'] : '-' ) );
		\WP_CLI::log( 'scripts:      ' . $s['js_exclude'] );
		\WP_CLI::log( 'theme rules:  ' . $s['theme_live'] );
		\WP_CLI::log( 'accepted:     ' . ( $s['accepted_at'] ? gmdate( 'Y-m-d H:i:s', $s['accepted_at'] ) . ' UTC' : '-' ) );
		\WP_CLI::log( 'last checked: ' . ( $s['checked_at'] ? gmdate( 'Y-m-d H:i:s', $s['checked_at'] ) . ' UTC' : '-' ) );
		\WP_CLI::log( 'last result:  ' . ( '' !== $s['last_result'] ? $s['last_result'] : '-' ) . ( '' !== $s['last_error'] ? ' (' . $s['last_error'] . ')' : '' ) );
		\WP_CLI::log( 'url:          ' . $s['url'] );
	}
}
