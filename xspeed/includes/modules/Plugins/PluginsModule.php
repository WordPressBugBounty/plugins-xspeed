<?php
/**
 * Plugins module: `wp xspeed plugins`, which installs, activates,
 * deactivates, updates and removes other plugins.
 *
 * The connected service uses this to manage plugins across its sites. The
 * module has no settings and no dashboard panel; it is a CLI and MCP
 * command, like the Settings module. The rules live in Plugin_Manager and
 * Install_Grant.
 *
 * Tier: Free. It names no product; which plugins to install is the
 * caller's choice, within the sources Plugin_Manager allows.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Plugins;

defined( 'ABSPATH' ) || exit;

use XSpeed\Module;

final class PluginsModule extends Module {

	public const SLUG    = 'plugins';
	public const TIER    = self::TIER_FREE;
	public const VERSION = '1.0.0';

	public const ACTIONS = array( 'status', 'list', 'install', 'activate', 'deactivate', 'update', 'remove' );

	/**
	 * The class that builds the plugin inventory (#952). `plugins list` is
	 * served here because WP-CLI cannot register `xspeed plugins list` beside
	 * a parent `xspeed plugins` command: every `wp` call fatals.
	 */
	public const INVENTORY_CLASS = '\\XSpeed\\Modules\\Mcp\\Plugin_Inventory';

	/**
	 * No settings. The one hook checks grants signed by the connected
	 * service, so a remote install can run once a person approved it there.
	 */
	public function boot(): void {
		Grant_Verifier::register();
	}

	public function settings_schema(): array {
		return array();
	}

	public function ui_metadata(): array {
		return array_merge(
			parent::ui_metadata(),
			array(
				'label' => __( 'Plugins', 'xspeed' ),
				'group' => 'tools',
			)
		);
	}

	public function cli_commands(): array {
		return array(
			array(
				'name'      => 'xspeed plugins',
				/*
				 * install and update are `write`, not `destructive`: a
				 * destructive action waits for a click in this site's
				 * wp-admin, and a remote install is approved by a person on
				 * the connected service instead. That approval arrives as the
				 * one-time grant Plugin_Manager requires on every remote
				 * install, update and network change, so the connection
				 * token alone still cannot install anything.
				 *
				 * activate and deactivate are `destructive`, like remove:
				 * switching another plugin on or off is a change the owner
				 * has to ask for (IMPLEMENTATION.md §6.5), and a write token
				 * is not that. A grant or the owner's click approves one.
				 */
				'risk'      => array(
					''           => 'read',
					'status'     => 'read',
					'list'       => 'read',
					'install'    => 'write',
					'activate'   => 'destructive',
					'deactivate' => 'destructive',
					'update'     => 'write',
					'remove'     => 'destructive',
				),
				// For activate, deactivate and remove, a one-time grant for
				// that exact change approves it in place of the wp-admin
				// click. Mcp_Tools asks this before filing an approval request.
				'grant_approves' => array( $this, 'grant_approves' ),
				// On multisite, what the person an MCP call acts for must be
				// allowed to do here (Mcp_Principal). Checked before the
				// command runs and again inside it.
				'capabilities'   => array( self::class, 'capabilities' ),
				'callback'  => array( $this, 'cli_handler' ),
				'shortdesc' => 'Install, activate, deactivate, update or remove a plugin.',
				'ai_hint'   => 'Manage the plugins on this site. Read which plugins are installed and active (list, format=json for every field), install a plugin from wordpress.org (slug) or an allowed package host (package + sha256), or activate, deactivate, update or remove an installed plugin. Install, update and network changes need a one-time grant that only a person can issue from the connected service, so an assistant cannot run them on its own. Activate, deactivate and remove run with such a grant, or wait for the site owner to approve them in wp-admin. Remove deletes the plugin and its own uninstall may delete its data. Every refusal starts with a reason code.',
				'synopsis'  => array(
					array(
						'type'        => 'positional',
						'name'        => 'action',
						'description' => 'status, list, install, activate, deactivate, update or remove.',
						'optional'    => true,
						'options'     => self::ACTIONS,
					),
					array(
						'type'        => 'positional',
						'name'        => 'plugin',
						'description' => 'The installed plugin, by folder ("akismet") or file ("akismet/akismet.php"). Not used by install.',
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'slug',
						'description' => 'install: the wordpress.org slug.',
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'package',
						'description' => 'install or update: an HTTPS package URL on an allowed host.',
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'sha256',
						'description' => 'The SHA-256 of the package file, in hex. Required with --package.',
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'grant',
						'description' => 'The one-time grant for this change. Required over MCP for install, update, --network and --with-deps; for activate, deactivate and remove it replaces the site owner\'s approval.',
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'network',
						'description' => 'activate, deactivate, update or remove for the whole multisite network. Required to deactivate, update or remove a network-active plugin.',
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'with-deps',
						'description' => 'activate: install and activate missing Requires Plugins from wordpress.org first.',
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'force',
						'description' => 'activate or update from WP-CLI on the server: go ahead when the homepage and REST API were already failing before the change, so the health check cannot judge it. Ignored over MCP.',
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'format',
						'description' => 'table (default) or json.',
						'optional'    => true,
						'options'     => array( 'table', 'json' ),
					),
				),
			),
		);
	}

	/**
	 * `wp xspeed plugins <action> [<plugin>]`.
	 *
	 * @param array<int, string>   $args  Positional args.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function cli_handler( array $args, array $assoc ): void {
		$action = strtolower( trim( (string) ( $args[0] ?? 'status' ) ) );
		$target = (string) ( $args[1] ?? '' );
		$json   = 'json' === ( $assoc['format'] ?? 'table' );

		$opts = array(
			'slug'      => (string) ( $assoc['slug'] ?? '' ),
			'package'   => (string) ( $assoc['package'] ?? '' ),
			'sha256'    => (string) ( $assoc['sha256'] ?? '' ),
			'grant'     => (string) ( $assoc['grant'] ?? '' ),
			'network'   => self::flag( $assoc['network'] ?? false ),
			'with_deps' => self::flag( $assoc['with-deps'] ?? ( $assoc['with_deps'] ?? false ) ),
			'force'     => self::flag( $assoc['force'] ?? false ),
		);

		if ( 'list' === $action ) {
			$this->print_list( $json );
			return;
		}

		$result = self::run( $this->manager(), $action, $target, $opts );

		if ( is_wp_error( $result ) ) {
			if ( $json ) {
				\WP_CLI::log( (string) wp_json_encode( self::error_payload( $result ) ) );
			} else {
				$data = $result->get_error_data();
				foreach ( array( 'missing', 'inactive', 'rolled_back' ) as $key ) {
					if ( is_array( $data ) && ! empty( $data[ $key ] ) ) {
						\WP_CLI::log( sprintf( '%s: %s', $key, implode( ', ', array_map( 'strval', $data[ $key ] ) ) ) );
					}
				}
			}
			// The code leads the message so a caller that only sees the
			// error string can still branch on it.
			\WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
			return;
		}

		if ( $json ) {
			\WP_CLI::log( (string) wp_json_encode( array( 'ok' => true ) + $result ) );
			return;
		}

		if ( 'status' === $action ) {
			foreach ( $result as $key => $value ) {
				\WP_CLI::log( sprintf( '%-14s %s', $key, is_array( $value ) ? implode( ', ', $value ) : ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value ) ) );
			}
			return;
		}

		if ( 'remove' === $action ) {
			\WP_CLI::warning( __( 'The removed plugin\'s uninstall routine may have deleted its settings and data.', 'xspeed' ) );
		}
		\WP_CLI::success( (string) ( $result['message'] ?? '' ) );
	}

	/**
	 * Every plugin on the site, from the inventory class.
	 *
	 * @param string $class Inventory class; tests pass a stand-in.
	 * @return array<int, array<string, mixed>>|\WP_Error list_unavailable when the class is missing.
	 */
	public static function inventory_rows( string $class = self::INVENTORY_CLASS ) {
		if ( ! class_exists( $class ) || ! is_callable( array( $class, 'rows' ) ) ) {
			return new \WP_Error( 'list_unavailable', __( 'This version of xSpeed cannot list plugins yet.', 'xspeed' ) );
		}
		return (array) call_user_func( array( $class, 'rows' ) );
	}

	/**
	 * The inventory's own rendering, one line per entry.
	 *
	 * @param string $class  Inventory class; tests pass a stand-in.
	 * @param string $format table or json.
	 * @return string[]
	 */
	public static function render_lines( string $class, string $format ): array {
		return explode( "\n", (string) call_user_func( array( $class, 'render' ), $format ) );
	}

	/**
	 * `wp xspeed plugins list`, in the same output the inventory's own
	 * command printed, so the Hub reads it unchanged whichever ships it.
	 *
	 * @param bool $json --format=json.
	 */
	private function print_list( bool $json ): void {
		$rows = self::inventory_rows();
		if ( is_wp_error( $rows ) ) {
			\WP_CLI::error( $rows->get_error_code() . ': ' . $rows->get_error_message() );
			return;
		}
		// The inventory renders its own output when it can, so the two
		// commands that print it never drift apart.
		if ( is_callable( array( self::INVENTORY_CLASS, 'render' ) ) ) {
			foreach ( self::render_lines( self::INVENTORY_CLASS, $json ? 'json' : 'table' ) as $line ) {
				\WP_CLI::line( $line );
			}
			return;
		}
		if ( $json ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		if ( array() === $rows ) {
			\WP_CLI::log( 'No plugins found.' );
			return;
		}
		\WP_CLI::log( sprintf( '%-32s %-15s %-12s %-12s %-14s %s', 'slug', 'status', 'version', 'update', 'source', 'requires' ) );
		foreach ( $rows as $row ) {
			$requires = (array) ( $row['requires_plugins'] ?? array() );
			\WP_CLI::log(
				sprintf(
					'%-32s %-15s %-12s %-12s %-14s %s',
					(string) ( $row['slug'] ?? '' ),
					(string) ( $row['status'] ?? '' ),
					'' === (string) ( $row['version'] ?? '' ) ? '-' : (string) $row['version'],
					! empty( $row['update_available'] ) ? (string) ( $row['new_version'] ?? '' ) : '-',
					(string) ( $row['source'] ?? '' ),
					array() === $requires ? '-' : implode( ',', array_map( 'strval', $requires ) )
				)
			);
		}
	}

	/**
	 * Capabilities an MCP call of this action needs from the person it acts
	 * for. Nothing on a single site, where nothing changes; on multisite the
	 * map in Plugin_Manager::required_caps().
	 *
	 * @param string               $action     The classified action.
	 * @param array<int, string>   $positional Positional args after the action.
	 * @param array<string, mixed> $options    Named options.
	 * @return string[]
	 */
	public static function capabilities( string $action, array $positional, array $options ): array {
		unset( $positional );
		if ( ! is_multisite() ) {
			return array();
		}
		return Plugin_Manager::required_caps(
			$action,
			self::flag( $options['network'] ?? false ),
			self::flag( $options['with-deps'] ?? ( $options['with_deps'] ?? false ) )
		);
	}

	/**
	 * Whether the call's grant approves this destructive action over MCP.
	 *
	 * @param string               $action     The classified action.
	 * @param array<int, string>   $positional Positional args after the action.
	 * @param array<string, mixed> $options    Named options.
	 */
	public function grant_approves( string $action, array $positional, array $options ): bool {
		$target  = (string) ( $positional[0] ?? '' );
		$grant   = is_scalar( $options['grant'] ?? null ) ? (string) $options['grant'] : '';
		$manager = new Plugin_Manager( true );
		if ( 'remove' === $action ) {
			return $manager->remove_grant_valid( $target, $grant, self::flag( $options['network'] ?? false ) );
		}
		if ( 'activate' === $action || 'deactivate' === $action ) {
			return $manager->toggle_grant_valid( $action, $target, $grant, self::flag( $options['network'] ?? false ) );
		}
		return false;
	}

	/**
	 * Dispatch one action.
	 *
	 * @param Plugin_Manager       $manager Engine.
	 * @param string               $action  Action name.
	 * @param string               $target  Plugin slug or file.
	 * @param array<string, mixed> $opts    Parsed options.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run( Plugin_Manager $manager, string $action, string $target, array $opts ) {
		if ( 'status' === $action ) {
			return $manager->status();
		}
		if ( 'list' === $action ) {
			$rows = self::inventory_rows();
			return is_wp_error( $rows ) ? $rows : array( 'plugins' => $rows );
		}
		if ( 'install' === $action ) {
			if ( '' !== trim( $target ) ) {
				return new \WP_Error( 'source_invalid', __( 'install takes --slug or --package, not a plugin name.', 'xspeed' ) );
			}
			return $manager->install( $opts );
		}
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return new \WP_Error( 'action_invalid', __( 'Unknown action. Use status, list, install, activate, deactivate, update or remove.', 'xspeed' ) );
		}
		if ( '' === trim( $target ) ) {
			return new \WP_Error( 'target_invalid', __( 'Name the plugin to change.', 'xspeed' ) );
		}
		return $manager->{$action}( $target, $opts );
	}

	/**
	 * A grant is needed unless this is a real WP-CLI run on the server.
	 * The MCP bridge runs these callbacks without the WP_CLI constant, and
	 * Mcp_Tools::in_dispatch() covers a bridge call made from inside WP-CLI.
	 */
	private function manager(): Plugin_Manager {
		$in_mcp = class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) && \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch();
		$local  = defined( 'WP_CLI' ) && WP_CLI && ! $in_mcp;
		return new Plugin_Manager( ! $local );
	}

	/**
	 * The JSON shape of a refusal. A package URL can carry a licence key, so
	 * nothing from the request is echoed back.
	 *
	 * @param \WP_Error $error Refusal.
	 * @return array<string, mixed>
	 */
	public static function error_payload( \WP_Error $error ): array {
		$data = $error->get_error_data();
		return array(
			'ok'      => false,
			'reason'  => $error->get_error_code(),
			'message' => $error->get_error_message(),
			'data'    => is_array( $data ) ? $data : new \stdClass(),
		);
	}

	/** @param mixed $value Flag value from WP-CLI or an MCP argument. */
	private static function flag( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}
}
