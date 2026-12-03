<?php
/**
 * Install, activate, deactivate, update and remove plugins for `xspeed plugins`.
 *
 * Installing a plugin runs code on the site, so every path here refuses
 * first and writes last. Packages come from two places only:
 *
 * - wordpress.org, by slug, through plugins_api().
 * - An HTTPS URL on a host in package_hosts(), with the sha256 of the file.
 *   Each redirect is checked against the same list, and the hash is checked
 *   before the file is unpacked.
 *
 * Every refusal or failure is a WP_Error whose code is a stable reason the
 * caller can act on. docs/api/cli.md lists them.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Plugins;

defined( 'ABSPATH' ) || exit;

class Plugin_Manager {

	/**
	 * Hosts a package URL may use when no filter changes the list.
	 * Extend it with `xspeed_plugin_package_hosts`.
	 */
	public const DEFAULT_PACKAGE_HOSTS = array( 'api.wpdeveloper.com', 'store.wpdeveloper.com' );

	/** Where wordpress.org serves plugin zips. A slug install refuses any other download link. */
	public const WPORG_DOWNLOAD_HOST = 'downloads.wordpress.org';

	/** Redirects followed for a package URL, each one checked again. */
	public const MAX_REDIRECTS = 5;

	/** Largest package downloaded, in bytes. */
	public const MAX_PACKAGE_BYTES = 104857600;

	/** WP_Upgrader lock that keeps two plugin changes from running at once. */
	public const LOCK = 'xspeed_plugins';

	/** Seconds after which a lock left by a request that died is taken over. */
	private const LOCK_TIMEOUT = 15 * MINUTE_IN_SECONDS;

	/** Seconds each health check request may take. */
	private const HEALTH_TIMEOUT = 10;

	/** Bytes of each health check answer read. A fatal prints well inside this. */
	private const HEALTH_MAX_BYTES = 524288;

	/** What PHP and WordPress print when a request dies on an error. */
	private const FATAL_MARKERS = array(
		'fatal'    => '#(?:<b>\s*)?(?:PHP\s+)?Fatal\s+error(?:\s*</b>)?\s*:#i',
		'parse'    => '#(?:<b>\s*)?(?:PHP\s+)?Parse\s+error(?:\s*</b>)?\s*:#i',
		'uncaught' => '#\bUncaught\s+[A-Za-z_\\\\]*(?:Error|Exception)\b#',
		'trace'    => '#\bStack\s+trace:#i',
		'critical' => '#There has been a critical error on (?:this|your) website#i',
		'wp_die'   => '#class=["\']?wp-die-message#i',
	);

	/** Bytes of each answer searched for those markers. A fatal prints well inside this. */
	private const FATAL_SCAN_BYTES = 65536;

	/**
	 * True when the call came from outside the server (MCP), which is when a
	 * grant is required. Someone at the server's shell can run `wp plugin
	 * install` already, so a grant would protect nothing there.
	 *
	 * @var bool
	 */
	private $remote;

	public function __construct( bool $remote = true ) {
		$this->remote = $remote;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Commands
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Install a plugin without activating it.
	 *
	 * @param array<string, mixed> $opts slug | package + sha256, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function install( array $opts ) {
		return $this->locked( fn() => $this->do_install( $opts ) );
	}

	/**
	 * install() under the lock.
	 *
	 * @param array<string, mixed> $opts slug | package + sha256, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function do_install( array $opts ) {
		$source = $this->source( $opts );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( 'slug' === $source['type'] && null !== $this->find_by_slug( $source['slug'] ) ) {
			return new \WP_Error(
				'already_installed',
				sprintf(
					/* translators: %s: plugin slug. */
					__( '%s is already installed. Use update to change its version.', 'xspeed' ),
					$source['slug']
				)
			);
		}

		$allowed = $this->check_principal( 'install', false, false, $opts );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$ready = $this->can_modify_files();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$grant = $this->check_grant( $opts, 'install', $source['target'], $source['context'] );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}

		$package = $this->fetch( $source );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$claimed = $this->claim_grant( $opts );
		if ( is_wp_error( $claimed ) ) {
			$this->discard( $package, $source );
			return $claimed;
		}

		$this->take_baseline();
		$file = $this->run_install( $package['package'], false, null );
		$this->discard( $package, $source );
		if ( is_wp_error( $file ) ) {
			return $this->upgrader_error( $file, 'install_failed' );
		}

		$health = $this->health_check();
		if ( is_wp_error( $health ) ) {
			// Nothing new is running, so there is nothing to switch off; the
			// caller still has to know the site was not answering after it.
			return $this->with_data( $health, array( 'plugin' => $file, 'rolled_back' => false ) );
		}

		return array(
			'action'  => 'install',
			'plugin'  => $file,
			'active'  => false,
			'already_failing' => $this->already_failing(),
			'message' => sprintf(
				/* translators: 1: plugin file, 2: what the health check showed. */
				__( 'Installed %1$s. It is not active yet. %2$s', 'xspeed' ),
				$file,
				$this->health_note()
			),
		);
	}

	/**
	 * Activate an installed plugin, after its dependencies.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   network, with_deps, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function activate( string $target, array $opts ) {
		return $this->locked( fn() => $this->do_activate( $target, $opts ) );
	}

	/**
	 * activate() under the lock.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   network, with_deps, grant, force.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function do_activate( string $target, array $opts ) {
		$file = $this->resolve( $target );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$network = ! empty( $opts['network'] );
		$scope   = $this->check_network( $file, $network, 'activate' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		if ( $network ? is_plugin_active_for_network( $file ) : is_plugin_active( $file ) ) {
			return array(
				'action'  => 'activate',
				'plugin'  => $file,
				'active'  => true,
				'changed' => false,
				'message' => sprintf(
					/* translators: %s: plugin file. */
					__( '%s is already active.', 'xspeed' ),
					$file
				),
			);
		}

		$deps      = $this->dependency_state( $file );
		$with_deps = ! empty( $opts['with_deps'] );
		if ( ( ! empty( $deps['missing'] ) || ! empty( $deps['inactive'] ) ) && ! $with_deps ) {
			return new \WP_Error(
				'dependencies_missing',
				sprintf(
					/* translators: %s: comma-separated plugin slugs. */
					__( 'This plugin needs other plugins first: %s. Install and activate them, or run again with --with-deps.', 'xspeed' ),
					implode( ', ', array_merge( $deps['missing'], $deps['inactive'] ) )
				),
				array(
					'missing'  => $deps['missing'],
					'inactive' => $deps['inactive'],
				)
			);
		}

		$allowed = $this->check_principal( 'activate', $network, $with_deps && ! empty( $deps['missing'] ), $opts );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// A network change or a dependency install needs a grant even after
		// the owner approved the call in wp-admin, because it reaches past
		// this one site or puts new code on it. A plain activate was
		// approved by the MCP gate, by a grant or by the owner, and a grant
		// it carries still has to fit.
		$needs_grant = $network || ( $with_deps && ! empty( $deps['missing'] ) ) || self::carries_grant( $opts );
		if ( $needs_grant ) {
			$grant = $this->check_grant( $opts, 'activate', $file, self::grant_context( 'activate', $network, $deps['missing'] ) );
			if ( is_wp_error( $grant ) ) {
				return $grant;
			}
			if ( ! empty( $deps['missing'] ) ) {
				$ready = $this->can_modify_files();
				if ( is_wp_error( $ready ) ) {
					return $ready;
				}
			}
		}

		// Before the grant is used up: a refusal here leaves it valid.
		$this->take_baseline();
		$blind = $this->refuse_blind_check( $opts );
		if ( is_wp_error( $blind ) ) {
			return $blind;
		}

		if ( $needs_grant ) {
			$claimed = $this->claim_grant( $opts );
			if ( is_wp_error( $claimed ) ) {
				return $claimed;
			}
		}

		$changed = array();
		foreach ( $deps['missing'] as $slug ) {
			$dep_file = $this->install_dependency( $slug );
			if ( is_wp_error( $dep_file ) ) {
				return $this->rollback( $changed, $network, $dep_file );
			}
			$deps['inactive'][] = $dep_file;
		}
		foreach ( $deps['inactive'] as $dep ) {
			$dep_file = $this->resolve( $dep );
			if ( is_wp_error( $dep_file ) ) {
				return $this->rollback( $changed, $network, $dep_file );
			}
			$done = $this->activate_file( $dep_file, $network );
			if ( is_wp_error( $done ) ) {
				return $this->rollback( $changed, $network, $done );
			}
			$changed[] = $dep_file;
		}

		$done = $this->activate_file( $file, $network );
		if ( is_wp_error( $done ) ) {
			return $this->rollback( $changed, $network, $done );
		}
		$changed[] = $file;

		$health = $this->health_check();
		if ( is_wp_error( $health ) ) {
			return $this->rollback( $changed, $network, $health );
		}

		return array(
			'action'       => 'activate',
			'plugin'       => $file,
			'active'       => true,
			'changed'      => true,
			'network'      => $network,
			'dependencies' => array_values( array_diff( $changed, array( $file ) ) ),
			'already_failing' => $this->already_failing(),
			'message'      => sprintf(
				/* translators: 1: plugin file, 2: what the health check showed. */
				__( 'Activated %1$s. %2$s', 'xspeed' ),
				$file,
				$this->health_note()
			),
		);
	}

	/**
	 * Deactivate a plugin.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   network, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function deactivate( string $target, array $opts ) {
		return $this->locked( fn() => $this->do_deactivate( $target, $opts ) );
	}

	/**
	 * deactivate() under the lock.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   network, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function do_deactivate( string $target, array $opts ) {
		$file = $this->resolve( $target );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$network = ! empty( $opts['network'] );
		$scope   = $this->check_network( $file, $network, 'deactivate' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$active = $network ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
		if ( ! $active ) {
			return array(
				'action'  => 'deactivate',
				'plugin'  => $file,
				'active'  => false,
				'changed' => false,
				'message' => sprintf(
					/* translators: %s: plugin file. */
					__( '%s is already inactive.', 'xspeed' ),
					$file
				),
			);
		}

		$allowed = $this->check_principal( 'deactivate', $network, false, $opts );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( $network || self::carries_grant( $opts ) ) {
			$grant = $this->check_grant( $opts, 'deactivate', $file, self::grant_context( 'deactivate', $network ) );
			if ( is_wp_error( $grant ) ) {
				return $grant;
			}
			$claimed = $this->claim_grant( $opts );
			if ( is_wp_error( $claimed ) ) {
				return $claimed;
			}
		}

		deactivate_plugins( $file, false, $network );

		return array(
			'action'  => 'deactivate',
			'plugin'  => $file,
			'active'  => false,
			'changed' => true,
			'network' => $network,
			'message' => sprintf(
				/* translators: %s: plugin file. */
				__( 'Deactivated %s.', 'xspeed' ),
				$file
			),
		);
	}

	/**
	 * Update an installed plugin.
	 *
	 * Without --package the update must be one wordpress.org offers. A
	 * package from anywhere else comes with --package and --sha256, under
	 * the same rules as install.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   package + sha256, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function update( string $target, array $opts ) {
		return $this->locked( fn() => $this->do_update( $target, $opts ) );
	}

	/**
	 * update() under the lock.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   package + sha256, network, grant, force.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function do_update( string $target, array $opts ) {
		$file = $this->resolve( $target );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$from_package = '' !== trim( (string) ( $opts['package'] ?? '' ) );
		if ( '' !== trim( (string) ( $opts['slug'] ?? '' ) ) ) {
			return new \WP_Error( 'source_invalid', __( 'update takes the plugin to update and, for a package, --package and --sha256. --slug is for install.', 'xspeed' ) );
		}

		// New code in a network-active plugin runs on every site in the
		// network, so an update of one is a network change: it needs
		// --network and a grant issued for the network, like activate and
		// deactivate. Checked before anything is looked up or downloaded.
		$network = ! empty( $opts['network'] );
		if ( $network && ! is_multisite() ) {
			return new \WP_Error( 'network_unavailable', __( '--network only works on a multisite network.', 'xspeed' ) );
		}
		if ( ! $network && is_multisite() && is_plugin_active_for_network( $file ) ) {
			return new \WP_Error( 'network_flag_required', __( 'This plugin is active across the network, so updating it changes every site. Run it again with --network and a network grant.', 'xspeed' ) );
		}

		$allowed = $this->check_principal( 'update', $network, false, $opts );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$source = null;
		if ( $from_package ) {
			$source = $this->source( $opts );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			$target_id = $source['target'];
			$context   = $source['context'] + array(
				'plugin'  => $file,
				'network' => $network,
			);
		} else {
			$offer = $this->wporg_update_offer( $file );
			if ( is_wp_error( $offer ) ) {
				return $offer;
			}
			$target_id = $file;
			$context   = array(
				'host'        => self::WPORG_DOWNLOAD_HOST,
				'new_version' => $offer,
				'network'     => $network,
			);
		}

		$ready = $this->can_modify_files();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$grant = $this->check_grant( $opts, 'update', $target_id, $context );
		if ( is_wp_error( $grant ) ) {
			return $grant;
		}

		$package = null;
		if ( null !== $source ) {
			$package = $this->fetch( $source );
			if ( is_wp_error( $package ) ) {
				return $package;
			}
		}

		// Before the grant is used up: a refusal here leaves it valid.
		$this->take_baseline();
		$blind = $this->refuse_blind_check( $opts );
		if ( is_wp_error( $blind ) ) {
			if ( null !== $package ) {
				$this->discard( $package, $source );
			}
			return $blind;
		}

		$claimed = $this->claim_grant( $opts );
		if ( is_wp_error( $claimed ) ) {
			if ( null !== $package ) {
				$this->discard( $package, $source );
			}
			return $claimed;
		}

		$was_network = is_plugin_active_for_network( $file );
		$was_active  = $was_network || is_plugin_active( $file );

		if ( null !== $package ) {
			// $file is passed so the upgrader refuses a package for another
			// plugin before it copies anything over that plugin's folder.
			$done = $this->run_install( $package['package'], true, $file );
			$this->discard( $package, $source );
			if ( ! is_wp_error( $done ) && $done !== $file ) {
				// The package unpacked into another plugin's folder. It came
				// from an allowed host with a matching hash, so it is what the
				// signer meant to send, but the caller asked about $file.
				return new \WP_Error(
					'package_plugin_mismatch',
					sprintf(
						/* translators: 1: plugin file the package installed, 2: plugin file asked for. */
						__( 'The package installed %1$s, not %2$s.', 'xspeed' ),
						$done,
						$file
					),
					array( 'plugin' => $done )
				);
			}
		} else {
			$done = $this->run_upgrade( $file );
		}
		if ( is_wp_error( $done ) ) {
			return $this->upgrader_error( $done, 'update_failed' );
		}

		// Core's upgrader deactivates an active plugin while it replaces the
		// files and leaves the reactivation to the admin screen's redirect.
		// Nothing redirects here, so switch it back on as it was.
		if ( $was_active && ! $this->is_active( $file, $was_network ) ) {
			$back = $this->activate_file( $file, $was_network );
			if ( is_wp_error( $back ) ) {
				return $this->with_data( $back, array( 'updated' => true, 'active' => false ) );
			}
		}

		$health = $this->health_check();
		if ( is_wp_error( $health ) ) {
			return $this->rollback( $was_active ? array( $file ) : array(), $was_network, $health );
		}

		$active = $this->is_active( $file, $was_network );
		return array(
			'action'  => 'update',
			'plugin'  => $file,
			'active'  => $active,
			'network' => $was_network,
			'already_failing' => $this->already_failing(),
			'message' => sprintf(
				/* translators: 1: plugin file, 2: "It is active." or "It is not active.", 3: what the health check showed. */
				__( 'Updated %1$s. %2$s %3$s', 'xspeed' ),
				$file,
				$active ? __( 'It is active.', 'xspeed' ) : __( 'It is not active.', 'xspeed' ),
				$this->health_note()
			),
		);
	}

	/**
	 * Whether a plugin is active, read from the options now.
	 *
	 * @param string $file    Plugin file.
	 * @param bool   $network Ask about network activation.
	 */
	private function is_active( string $file, bool $network ): bool {
		if ( function_exists( 'wp_cache_delete' ) ) {
			// active_plugins can be answered from a stale object cache entry.
			wp_cache_delete( 'alloptions', 'options' );
		}
		return $network ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
	}

	/**
	 * Deactivate a plugin and delete its files.
	 *
	 * @param string               $target Slug or plugin file.
	 * Over MCP a remove is approved either by the site owner in wp-admin or
	 * by a one-time grant (see remove_grant_valid()). A call that carries a
	 * grant is held to it even after an owner approval, so a grant is never
	 * sent and then ignored.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   network, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function remove( string $target, array $opts ) {
		return $this->locked( fn() => $this->do_remove( $target, $opts ) );
	}

	/**
	 * remove() under the lock.
	 *
	 * @param string               $target Slug or plugin file.
	 * @param array<string, mixed> $opts   network, grant.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function do_remove( string $target, array $opts ) {
		$file = $this->resolve( $target );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$ready = $this->can_modify_files();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		// Removing a network-active plugin switches it off on every site,
		// so it is a network change: it needs --network and a grant issued
		// for the network, like deactivate and update. Checked before the
		// grant is looked at or anything changes.
		$network = ! empty( $opts['network'] );
		if ( $network && ! is_multisite() ) {
			return new \WP_Error( 'network_unavailable', __( '--network only works on a multisite network.', 'xspeed' ) );
		}
		if ( ! $network && is_multisite() && is_plugin_active_for_network( $file ) ) {
			return new \WP_Error( 'network_flag_required', __( 'This plugin is active across the network, so removing it changes every site. Run it again with --network and a network grant.', 'xspeed' ) );
		}

		$allowed = $this->check_principal( 'remove', $network, false, $opts );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( $network || self::carries_grant( $opts ) ) {
			$grant = $this->check_grant( $opts, 'remove', $file, self::remove_context( $network ) );
			if ( is_wp_error( $grant ) ) {
				return $grant;
			}
			$claimed = $this->claim_grant( $opts );
			if ( is_wp_error( $claimed ) ) {
				return $claimed;
			}
		}

		if ( is_plugin_active_for_network( $file ) ) {
			deactivate_plugins( $file, true, true );
		}
		if ( is_plugin_active( $file ) ) {
			deactivate_plugins( $file, true, false );
		}

		$deleted = $this->run_delete( $file );
		if ( is_wp_error( $deleted ) ) {
			return $this->upgrader_error( $deleted, 'delete_failed' );
		}

		return array(
			'action'  => 'remove',
			'plugin'  => $file,
			'message' => sprintf(
				/* translators: %s: plugin file. */
				__( 'Removed %s. Its own uninstall routine ran, and it may have deleted the plugin\'s data.', 'xspeed' ),
				$file
			),
		);
	}

	/**
	 * Whether a grant approves removing this target, so the MCP gate can
	 * skip the wp-admin approval. Only checks; remove() claims the grant
	 * when it runs. A target this command refuses anyway (this plugin, a
	 * must-use plugin, one not installed) is never approved here, so the
	 * call falls back to the owner's approval and then to the refusal.
	 *
	 * @param string $target  Slug or plugin file, as the call names it.
	 * @param string $grant   The grant the call carries.
	 * @param bool   $network Whether the call passes --network.
	 */
	public function remove_grant_valid( string $target, string $grant, bool $network = false ): bool {
		if ( '' === trim( $grant ) ) {
			return false;
		}
		$this->load_admin();
		$file = $this->resolve( $target );
		if ( is_wp_error( $file ) ) {
			return false;
		}
		// A network-active plugin without --network is refused by remove(),
		// so no grant approves it here.
		if ( ! $network && is_multisite() && is_plugin_active_for_network( $file ) ) {
			return false;
		}
		return true === Install_Grant::verify( $grant, 'remove', $file, self::remove_context( $network ) );
	}

	/**
	 * The context a remove grant is signed with. A site remove keeps the
	 * empty context it always had; a network remove binds network: true,
	 * so a grant issued for one site cannot remove a plugin network-wide.
	 *
	 * @param bool $network Whether the call passes --network.
	 * @return array<string, mixed>
	 */
	public static function remove_context( bool $network ): array {
		return $network ? array( 'network' => true ) : array();
	}

	/**
	 * Whether a grant approves activating or deactivating this target, so
	 * the MCP gate can skip the wp-admin approval. Only checks, against the
	 * same context activate() and deactivate() check again before they
	 * claim the grant. A target either command refuses (this plugin, a
	 * must-use plugin, one not installed) is never approved here.
	 *
	 * @param string $action  activate or deactivate.
	 * @param string $target  Slug or plugin file, as the call names it.
	 * @param string $grant   The grant the call carries.
	 * @param bool   $network Whether the call passes --network.
	 */
	public function toggle_grant_valid( string $action, string $target, string $grant, bool $network ): bool {
		if ( '' === trim( $grant ) || ! in_array( $action, array( 'activate', 'deactivate' ), true ) ) {
			return false;
		}
		$this->load_admin();
		$file = $this->resolve( $target );
		if ( is_wp_error( $file ) ) {
			return false;
		}
		$missing = 'activate' === $action ? $this->dependency_state( $file )['missing'] : array();
		return true === Install_Grant::verify( $grant, $action, $file, self::grant_context( $action, $network, $missing ) );
	}

	/**
	 * The context a grant for activate or deactivate is signed with. The
	 * signer binds exactly these keys, so both the gate and the command
	 * build it here.
	 *
	 * @param string   $action       activate or deactivate.
	 * @param bool     $network      Whether the change is network-wide.
	 * @param string[] $dependencies activate only: the missing dependency slugs.
	 * @return array<string, mixed>
	 */
	public static function grant_context( string $action, bool $network, array $dependencies = array() ): array {
		if ( 'activate' === $action ) {
			return array(
				'network'      => $network,
				'dependencies' => array_values( array_map( 'strval', $dependencies ) ),
			);
		}
		return array( 'network' => $network );
	}

	/** @param array<string, mixed> $opts Holds grant. */
	private static function carries_grant( array $opts ): bool {
		return '' !== trim( (string) ( $opts['grant'] ?? '' ) );
	}

	/**
	 * What this site allows, for `xspeed plugins status`.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$this->load_admin();
		$files = $this->can_modify_files();

		$hub_key = class_exists( '\\XSpeed\\Modules\\Mcp\\Hub_Grant_Key' );
		$out     = array(
			'file_changes'  => is_wp_error( $files ) ? $files->get_error_code() : 'allowed',
			'package_hosts' => $this->package_hosts(),
			'grant_checker' => has_filter( 'xspeed_plugin_install_grant_valid' ) ? 'present' : 'none',
			// Whether the Hub holds a key here. The key itself is never shown.
			'hub_installs'  => $hub_key ? \XSpeed\Modules\Mcp\Hub_Grant_Key::installs_state() : 'off',
			'multisite'     => is_multisite(),
		);
		if ( $hub_key && 'off' === $out['hub_installs'] ) {
			$out['hub_installs_hint'] = \XSpeed\Modules\Mcp\Hub_Grant_Key::installs_hint();
		}
		return $out;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Sources
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Hosts a package URL may use.
	 *
	 * @return string[]
	 */
	public function package_hosts(): array {
		/**
		 * Hosts `xspeed plugins install --package` may download from.
		 *
		 * HTTPS on port 443 only, whatever this list holds. Each redirect
		 * must land on a host in the list too.
		 *
		 * @param string[] $hosts Lowercase host names.
		 */
		$hosts = apply_filters( 'xspeed_plugin_package_hosts', self::DEFAULT_PACKAGE_HOSTS );
		$out   = array();
		foreach ( (array) $hosts as $host ) {
			$host = strtolower( trim( (string) $host ) );
			if ( '' !== $host && preg_match( '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $host ) ) {
				$out[] = $host;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Validate where a package comes from, before anything is fetched.
	 *
	 * @param array<string, mixed> $opts slug | package + sha256.
	 * @return array<string, mixed>|\WP_Error type, slug|url, sha256, target, context.
	 */
	private function source( array $opts ) {
		$slug    = strtolower( trim( (string) ( $opts['slug'] ?? '' ) ) );
		$package = trim( (string) ( $opts['package'] ?? '' ) );

		if ( ( '' === $slug ) === ( '' === $package ) ) {
			return new \WP_Error( 'source_invalid', __( 'Give exactly one of --slug (wordpress.org) or --package with --sha256.', 'xspeed' ) );
		}

		if ( '' !== $slug ) {
			if ( strlen( $slug ) > 200 || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
				return new \WP_Error( 'slug_invalid', __( 'That is not a wordpress.org plugin slug.', 'xspeed' ) );
			}
			if ( $this->is_self( $slug ) ) {
				return $this->self_error();
			}
			return array(
				'type'    => 'slug',
				'slug'    => $slug,
				'target'  => $slug,
				'context' => array( 'host' => self::WPORG_DOWNLOAD_HOST ),
			);
		}

		$sha = strtolower( trim( (string) ( $opts['sha256'] ?? '' ) ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $sha ) ) {
			return new \WP_Error( 'package_hash_required', __( 'A package needs --sha256 with the 64-character hex SHA-256 of the file.', 'xspeed' ) );
		}

		$host = $this->check_package_url( $package );
		if ( is_wp_error( $host ) ) {
			return $host;
		}

		return array(
			'type'    => 'package',
			'url'     => $package,
			'sha256'  => $sha,
			'target'  => $sha,
			'context' => array( 'host' => $host ),
		);
	}

	/**
	 * Check one package URL: HTTPS, port 443, an allowed host, no credentials.
	 *
	 * @param string $url URL to check.
	 * @return string|\WP_Error The host, lowercased.
	 */
	public function check_package_url( string $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'package_url_invalid', __( 'The package address is not a valid URL.', 'xspeed' ) );
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return new \WP_Error( 'package_https_required', __( 'Packages are only downloaded over HTTPS.', 'xspeed' ) );
		}
		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );
		if ( ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) || ! in_array( $host, $this->package_hosts(), true ) ) {
			return new \WP_Error(
				'package_host_not_allowed',
				sprintf(
					/* translators: %s: host name. */
					__( 'Packages from %s are not allowed on this site.', 'xspeed' ),
					$host
				),
				array( 'host' => $host )
			);
		}
		return $host;
	}

	/**
	 * Get a local or wordpress.org package for the upgrader.
	 *
	 * @param array<string, mixed> $source From source().
	 * @return array{package:string,temp:bool}|\WP_Error
	 */
	private function fetch( array $source ) {
		if ( 'slug' === $source['type'] ) {
			$link = $this->wporg_download_link( $source['slug'] );
			return is_wp_error( $link ) ? $link : array(
				'package' => $link,
				'temp'    => false,
			);
		}

		$file = $this->download( (string) $source['url'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$actual = hash_file( 'sha256', $file );
		if ( false === $actual || ! hash_equals( (string) $source['sha256'], strtolower( $actual ) ) ) {
			wp_delete_file( $file );
			return new \WP_Error( 'package_hash_mismatch', __( 'The downloaded package does not match --sha256, so it was deleted without being unpacked.', 'xspeed' ) );
		}

		return array(
			'package' => $file,
			'temp'    => true,
		);
	}

	/**
	 * Download a package to a temp file, checking every redirect hop.
	 *
	 * Redirects are followed here rather than by the HTTP API, which would
	 * follow them without asking whether the next host is allowed.
	 *
	 * @param string $url First URL, already checked.
	 * @return string|\WP_Error Temp file path.
	 */
	private function download( string $url ) {
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( $hop > 0 ) {
				$host = $this->check_package_url( $url );
				if ( is_wp_error( $host ) ) {
					return new \WP_Error(
						'package_redirect_refused',
						__( 'The package address redirected somewhere packages are not allowed from.', 'xspeed' ),
						array( 'reason' => $host->get_error_code() ) + (array) $host->get_error_data()
					);
				}
			}

			$temp = wp_tempnam( 'xspeed-plugin' );
			if ( ! is_string( $temp ) || '' === $temp ) {
				return new \WP_Error( 'filesystem_not_writable', __( 'Could not create a temporary file for the download.', 'xspeed' ) );
			}

			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 60,
					'redirection'         => 0,
					'stream'              => true,
					'filename'            => $temp,
					'limit_response_size' => self::MAX_PACKAGE_BYTES,
					'sslverify'           => true,
				)
			);

			if ( is_wp_error( $response ) ) {
				wp_delete_file( $temp );
				return new \WP_Error( 'package_download_failed', __( 'The package could not be downloaded.', 'xspeed' ), array( 'detail' => $response->get_error_code() ) );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				wp_delete_file( $temp );
				$next = $this->absolute_location( (string) wp_remote_retrieve_header( $response, 'location' ), $url );
				if ( '' === $next ) {
					return new \WP_Error( 'package_redirect_refused', __( 'The package address redirected without a usable location.', 'xspeed' ) );
				}
				$url = $next;
				continue;
			}

			if ( 200 !== $code ) {
				wp_delete_file( $temp );
				return new \WP_Error( 'package_download_failed', __( 'The package could not be downloaded.', 'xspeed' ), array( 'status' => $code ) );
			}

			return $temp;
		}

		return new \WP_Error( 'package_redirect_refused', __( 'The package address redirected too many times.', 'xspeed' ) );
	}

	/**
	 * Turn a Location header into an absolute URL, or '' when it can't be.
	 *
	 * @param string $location Header value.
	 * @param string $base     URL that answered with it.
	 */
	private function absolute_location( string $location, string $base ): string {
		$location = trim( $location );
		if ( '' === $location || preg_match( '/[\r\n]/', $location ) ) {
			return '';
		}
		// Core's resolver handles every relative form ("file.zip", "../x",
		// "?v=2"). The result goes through check_package_url() like any
		// other hop, so resolving never widens what may be fetched.
		if ( class_exists( '\\WP_Http' ) && method_exists( '\\WP_Http', 'make_absolute_url' ) ) {
			$absolute = \WP_Http::make_absolute_url( $location, $base );
			return is_string( $absolute ) ? $absolute : '';
		}
		return self::resolve_relative( $location, $base );
	}

	/**
	 * RFC 3986 reference resolution, for when WP_Http is not loaded.
	 *
	 * @param string $location Location header value.
	 * @param string $base     URL that answered with it.
	 */
	public static function resolve_relative( string $location, string $base ): string {
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $location ) ) {
			return $location;
		}
		$parts = wp_parse_url( $base );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		if ( 0 === strpos( $location, '//' ) ) {
			return $parts['scheme'] . ':' . $location;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path   = (string) ( $parts['path'] ?? '/' );

		if ( 0 === strpos( $location, '?' ) ) {
			return $origin . $path . $location;
		}
		$suffix = '';
		$cut    = strcspn( $location, '?#' );
		if ( $cut < strlen( $location ) ) {
			$suffix   = substr( $location, $cut );
			$location = substr( $location, 0, $cut );
		}
		$merged = 0 === strpos( $location, '/' )
			? $location
			: substr( $path, 0, (int) strrpos( $path, '/' ) + 1 ) . $location;

		$out = array();
		foreach ( explode( '/', $merged ) as $segment ) {
			if ( '..' === $segment ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
			} elseif ( '.' !== $segment ) {
				$out[] = $segment;
			}
		}
		$resolved = implode( '/', $out );
		if ( '' === $resolved || '/' !== $resolved[0] ) {
			$resolved = '/' . ltrim( $resolved, '/' );
		}
		if ( preg_match( '#/\.{1,2}$#', $merged ) ) {
			$resolved = rtrim( $resolved, '/' ) . '/';
		}
		return $origin . $resolved . $suffix;
	}

	/**
	 * The wordpress.org download link for a slug, after checking it exists.
	 *
	 * @param string $slug Validated slug.
	 * @return string|\WP_Error
	 */
	private function wporg_download_link( string $slug ) {
		$info = $this->plugin_information( $slug );
		if ( is_wp_error( $info ) ) {
			// plugins_api() puts the transport error in the data; a slug the
			// directory does not know comes back with a message and no data.
			$unreachable = null !== $info->get_error_data();
			return $unreachable
				? new \WP_Error( 'wporg_unreachable', __( 'wordpress.org could not be reached to look up the plugin.', 'xspeed' ) )
				: new \WP_Error(
					'slug_not_found',
					sprintf(
						/* translators: %s: plugin slug. */
						__( 'wordpress.org has no plugin with the slug %s.', 'xspeed' ),
						$slug
					)
				);
		}

		$info_slug = is_object( $info ) && isset( $info->slug ) ? strtolower( (string) $info->slug ) : '';
		$link      = is_object( $info ) && isset( $info->download_link ) ? (string) $info->download_link : '';
		$parts     = wp_parse_url( $link );
		if (
			$info_slug !== $slug
			|| ! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| self::WPORG_DOWNLOAD_HOST !== strtolower( (string) ( $parts['host'] ?? '' ) )
		) {
			return new \WP_Error( 'slug_not_found', __( 'wordpress.org did not return a download for that slug.', 'xspeed' ) );
		}

		return $link;
	}

	/**
	 * The update wordpress.org offers for an installed plugin.
	 *
	 * @param string $file Plugin file.
	 * @return string|\WP_Error The new version.
	 */
	private function wporg_update_offer( string $file ) {
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		$updates = get_site_transient( 'update_plugins' );
		$offer   = is_object( $updates ) && isset( $updates->response[ $file ] ) ? $updates->response[ $file ] : null;
		if ( ! is_object( $offer ) || empty( $offer->package ) ) {
			return new \WP_Error( 'no_update_available', __( 'No update is offered for this plugin.', 'xspeed' ) );
		}

		$parts = wp_parse_url( (string) $offer->package );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| self::WPORG_DOWNLOAD_HOST !== strtolower( (string) ( $parts['host'] ?? '' ) )
		) {
			// Another updater put this offer in. Without a hash there is no way
			// to know the file is the one its signer meant, so it has to come
			// through --package with --sha256 instead.
			return new \WP_Error( 'package_host_not_allowed', __( 'This update is not from wordpress.org. Send it with --package and --sha256.', 'xspeed' ) );
		}

		// The offer sits under the plugin's file in a transient any updater
		// can write, so its package must be this plugin's own zip
		// (/plugin/<folder>.<version>.zip). A single-file plugin has no
		// folder to match, and the unpacked check in run_upgrade() needs one.
		$dir  = dirname( $file );
		$path = (string) ( $parts['path'] ?? '' );
		if ( '.' === $dir || 0 !== strpos( $path, '/plugin/' . $dir . '.' ) ) {
			return new \WP_Error(
				'package_plugin_mismatch',
				sprintf(
					/* translators: %s: plugin file. */
					__( 'The update offered for %s is not that plugin\'s package from wordpress.org. Nothing was changed.', 'xspeed' ),
					$file
				)
			);
		}

		return isset( $offer->new_version ) ? (string) $offer->new_version : '';
	}

	/** Delete a downloaded temp file. A wordpress.org link was never on disk. */
	private function discard( array $package, array $source ): void {
		unset( $source );
		if ( ! empty( $package['temp'] ) && is_string( $package['package'] ) && is_file( $package['package'] ) ) {
			wp_delete_file( $package['package'] );
		}
	}

	/*
	 * ---------------------------------------------------------------------
	 * Checks
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Whether this site lets plugin files be written right now.
	 *
	 * @return true|\WP_Error
	 */
	private function can_modify_files() {
		if ( ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) || ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'xspeed_plugins' ) ) ) {
			return new \WP_Error( 'file_mods_disallowed', __( 'This site does not allow plugin files to be changed (DISALLOW_FILE_MODS).', 'xspeed' ) );
		}

		$method = function_exists( 'get_filesystem_method' ) ? get_filesystem_method( array(), WP_PLUGIN_DIR ) : 'direct';
		if ( 'direct' === $method ) {
			if ( ! wp_is_writable( WP_PLUGIN_DIR ) ) {
				return new \WP_Error( 'filesystem_not_writable', __( 'The plugins folder is not writable.', 'xspeed' ) );
			}
		} elseif ( ! ( defined( 'FTP_HOST' ) && defined( 'FTP_USER' ) ) ) {
			// No one is here to type FTP details into a form, so only
			// credentials set in wp-config.php can work.
			return new \WP_Error( 'filesystem_not_writable', __( 'This site needs file-access credentials to change plugins, and none are set in wp-config.php.', 'xspeed' ) );
		}

		if ( function_exists( 'WP_Filesystem' ) && ! WP_Filesystem() ) {
			return new \WP_Error( 'filesystem_not_writable', __( 'WordPress could not open the file system to change plugins.', 'xspeed' ) );
		}

		return true;
	}

	/**
	 * Refuse network changes that were not asked for, or can't happen here.
	 *
	 * @param string $file    Plugin file.
	 * @param bool   $network Whether --network was passed.
	 * @param string $action  activate or deactivate.
	 * @return true|\WP_Error
	 */
	private function check_network( string $file, bool $network, string $action ) {
		if ( $network && ! is_multisite() ) {
			return new \WP_Error( 'network_unavailable', __( '--network only works on a multisite network.', 'xspeed' ) );
		}
		if ( $network || ! is_multisite() ) {
			return true;
		}

		$network_only = 'activate' === $action && function_exists( 'is_network_only_plugin' ) && is_network_only_plugin( $file );
		$network_on   = 'deactivate' === $action && is_plugin_active_for_network( $file );
		if ( $network_only || $network_on ) {
			return new \WP_Error( 'network_flag_required', __( 'This changes the plugin for the whole network. Run it again with --network and a network grant.', 'xspeed' ) );
		}

		return true;
	}

	/**
	 * Capabilities an action needs on multisite from the person a remote
	 * call acts for. Install, update and remove change files every site in
	 * the network runs, which core keeps to network administrators; switching
	 * a plugin on or off for one site needs `activate_plugins`, which follows
	 * the network's "Plugins menu" setting; anything with --network needs
	 * `manage_network_plugins`.
	 *
	 * @param string $action        install, activate, deactivate, update or remove.
	 * @param bool   $network       --network.
	 * @param bool   $installs_deps activate installs missing dependencies.
	 * @return string[]
	 */
	public static function required_caps( string $action, bool $network, bool $installs_deps = false ): array {
		$map = array(
			'install'    => array( 'install_plugins' ),
			'update'     => array( 'update_plugins' ),
			'remove'     => array( 'delete_plugins' ),
			'activate'   => array( 'activate_plugins' ),
			'deactivate' => array( 'activate_plugins' ),
		);
		if ( ! isset( $map[ $action ] ) ) {
			return array();
		}
		$caps = $map[ $action ];
		if ( $installs_deps ) {
			$caps[] = 'install_plugins';
		}
		if ( $network ) {
			$caps[] = 'manage_network_plugins';
		}
		return $caps;
	}

	/**
	 * On multisite, refuse a remote change the person behind the call may
	 * not make here (Mcp_Principal). A local WP-CLI run is the server's own
	 * authority and a single site is unchanged.
	 *
	 * @param string               $action        Action.
	 * @param bool                 $network       --network.
	 * @param bool                 $installs_deps activate installs dependencies.
	 * @param array<string, mixed> $opts          Holds grant.
	 * @return true|\WP_Error
	 */
	private function check_principal( string $action, bool $network, bool $installs_deps, array $opts ) {
		if ( ! $this->remote || ! is_multisite() ) {
			return true;
		}
		$caps = self::required_caps( $action, $network, $installs_deps );
		if ( ! class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Principal' ) ) {
			return new \WP_Error( 'capability_required', __( 'On a multisite network this change needs a network administrator.', 'xspeed' ), array( 'capabilities' => $caps ) );
		}
		if ( \XSpeed\Modules\Mcp\Mcp_Principal::can( $caps, self::carries_grant( $opts ) ) ) {
			return true;
		}
		return \XSpeed\Modules\Mcp\Mcp_Principal::refusal( $caps );
	}

	/**
	 * Run one change while holding the plugin lock, so two changes cannot
	 * interleave (one upgrader replacing files the other is activating).
	 *
	 * @param callable $change The change.
	 * @return mixed|\WP_Error The change's answer, or busy.
	 */
	private function locked( callable $change ) {
		$this->load_admin();
		if ( ! $this->acquire_lock() ) {
			return new \WP_Error( 'busy', __( 'Another plugin change is running on this site. Try again in a minute.', 'xspeed' ) );
		}
		try {
			return $change();
		} finally {
			$this->release_lock();
		}
	}

	/** Take the lock; false when another change holds it. */
	protected function acquire_lock(): bool {
		if ( ! class_exists( '\\WP_Upgrader' ) || ! method_exists( '\\WP_Upgrader', 'create_lock' ) ) {
			return true;
		}
		return (bool) \WP_Upgrader::create_lock( self::LOCK, self::LOCK_TIMEOUT );
	}

	/** Give the lock back. */
	protected function release_lock(): void {
		if ( class_exists( '\\WP_Upgrader' ) && method_exists( '\\WP_Upgrader', 'release_lock' ) ) {
			\WP_Upgrader::release_lock( self::LOCK );
		}
	}

	/**
	 * Refuse a change the health check could not judge: neither the
	 * homepage nor the REST API answered before it, so a change that breaks
	 * the site would look like one that did not. A local WP-CLI run may go
	 * ahead with --force; a remote call never does.
	 *
	 * @param array<string, mixed> $opts Holds force.
	 * @return true|\WP_Error
	 */
	private function refuse_blind_check( array $opts ) {
		if ( ! is_array( $this->baseline ) || array() === $this->baseline || in_array( true, $this->baseline, true ) ) {
			return true;
		}
		if ( ! $this->remote && ! empty( $opts['force'] ) ) {
			return true;
		}
		return new \WP_Error(
			'health_check_unavailable',
			__( 'Neither the homepage nor the REST API answered before the change, so there is no way to tell whether it breaks the site. Nothing was changed. Fix the loopback request first, or run it from WP-CLI on the server with --force.', 'xspeed' ),
			array( 'already_failing' => $this->already_failing() )
		);
	}

	/**
	 * Check the grant when the call is remote. A local WP-CLI run needs none.
	 *
	 * @param array<string, mixed> $opts    Holds grant.
	 * @param string               $action  Grant action.
	 * @param string               $target  Grant target.
	 * @param array<string, mixed> $context Grant context.
	 * @return true|\WP_Error
	 */
	private function check_grant( array $opts, string $action, string $target, array $context ) {
		if ( ! $this->remote ) {
			return true;
		}
		return Install_Grant::verify( (string) ( $opts['grant'] ?? '' ), $action, $target, $context );
	}

	/**
	 * Use up the grant, as the last step before the write.
	 *
	 * @param array<string, mixed> $opts Holds grant.
	 * @return true|\WP_Error
	 */
	protected function claim_grant( array $opts ) {
		if ( ! $this->remote ) {
			return true;
		}
		return Install_Grant::claim( (string) ( $opts['grant'] ?? '' ) );
	}

	/**
	 * Health of each loopback check before the change, so a check that was
	 * already failing is not blamed on the plugin. Null until take_baseline().
	 *
	 * @var array<string, true|string|int>|null
	 */
	private $baseline = null;

	/** Record how the homepage and REST root answer before a change. */
	protected function take_baseline(): void {
		$this->baseline_markers = array();
		$this->taking_baseline  = true;
		try {
			$this->baseline = $this->probe();
		} finally {
			$this->taking_baseline = false;
		}
	}

	/**
	 * Error markers each check already showed before the change. A theme
	 * that prints "fatal error:" in its own content would otherwise make
	 * every change look like it broke the site.
	 *
	 * @var array<string, string[]>
	 */
	private $baseline_markers = array();

	/** @var bool True while the baseline probe runs. */
	private $taking_baseline = false;

	/**
	 * PHP and WordPress error markers in an answer, plain text or HTML.
	 *
	 * A plugin that fails after headers went out leaves a 200 and the raw
	 * "Fatal error: Uncaught ..." text, with or without PHP's <b> wrapper,
	 * so the markers are matched in both forms.
	 *
	 * @param string $body Response body.
	 * @return string[] Marker names found.
	 */
	public static function error_markers( string $body ): array {
		$body  = substr( $body, 0, self::FATAL_SCAN_BYTES );
		$found = array();
		foreach ( self::FATAL_MARKERS as $name => $pattern ) {
			if ( preg_match( $pattern, $body ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Load the homepage and the REST root once each.
	 *
	 * A check passes on a 2xx answer with no printed PHP fatal; the REST
	 * root must also be JSON. Anything else is a reason string or a status.
	 *
	 * @return array{home: true|string|int, rest: true|string|int}
	 */
	protected function probe(): array {
		$out    = array();
		$checks = array(
			'home' => home_url( '/' ),
			'rest' => function_exists( 'rest_url' ) ? rest_url() : home_url( '/wp-json/' ),
		);
		foreach ( $checks as $name => $url ) {
			// A query string the page cache does not know keeps this from
			// being answered by a copy made before the change.
			$url      .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'xspeed-health=' . time();
			$response  = wp_remote_get(
				$url,
				array(
					'timeout'             => self::HEALTH_TIMEOUT,
					'redirection'         => 3,
					'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, read the way Site Health reads it.
					'headers'             => array( 'Cache-Control' => 'no-cache' ),
					'limit_response_size' => self::HEALTH_MAX_BYTES,
				)
			);
			if ( is_wp_error( $response ) ) {
				$out[ $name ] = $response->get_error_code();
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				$out[ $name ] = $code;
				continue;
			}
			// With display_errors on, PHP prints a fatal and the status stays
			// 200, so the status alone passed a site that was down.
			$body = is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
			$markers = self::error_markers( $body );
			if ( $this->taking_baseline ) {
				$this->baseline_markers[ $name ] = $markers;
			} elseif ( array() !== array_diff( $markers, $this->baseline_markers[ $name ] ?? array() ) ) {
				$out[ $name ] = 'php_error';
				continue;
			}
			if ( 'rest' === $name && ! is_array( json_decode( $body, true ) ) ) {
				$out[ $name ] = 'not_json';
				continue;
			}
			$out[ $name ] = true;
		}
		return $out;
	}

	/**
	 * Compare the checks after a change with the baseline.
	 *
	 * Only a check that passed before and fails now counts against the
	 * change. A check that was already failing is reported, not blamed.
	 *
	 * @return true|\WP_Error health_check_failed, with what failed in the data.
	 */
	protected function health_check() {
		$after  = $this->probe();
		$before = is_array( $this->baseline ) ? $this->baseline : array_fill_keys( array_keys( $after ), true );
		$failed = array();
		foreach ( $after as $name => $state ) {
			if ( true === ( $before[ $name ] ?? true ) && true !== $state ) {
				$failed[ $name ] = $state;
			}
		}
		$this->last_probe = $after;

		if ( empty( $failed ) ) {
			return true;
		}

		return new \WP_Error(
			'health_check_failed',
			__( 'After the change, the homepage or the REST API stopped answering.', 'xspeed' ),
			array(
				'failed'          => $failed,
				'already_failing' => $this->already_failing(),
			)
		);
	}

	/**
	 * The last health_check() result, for the success message.
	 *
	 * @var array<string, true|string|int>
	 */
	private $last_probe = array();

	/**
	 * Checks that were failing before the change.
	 *
	 * @return array<string, string|int>
	 */
	private function already_failing(): array {
		$out = array();
		foreach ( (array) $this->baseline as $name => $state ) {
			if ( true !== $state ) {
				$out[ $name ] = $state;
			}
		}
		return $out;
	}

	/**
	 * One sentence on what the health check actually showed, so a success
	 * message never claims a check that was not made.
	 */
	private function health_note(): string {
		$failing = $this->already_failing();
		$ok      = array();
		foreach ( $this->last_probe as $name => $state ) {
			if ( true === $state ) {
				$ok[] = $name;
			}
		}
		$names = array(
			'home' => __( 'homepage', 'xspeed' ),
			'rest' => __( 'REST API', 'xspeed' ),
		);
		$list  = static function ( array $keys ) use ( $names ): string {
			return implode( ' ' . __( 'and', 'xspeed' ) . ' ', array_map( static fn( $k ) => $names[ $k ] ?? $k, $keys ) );
		};

		$note = empty( $ok )
			? __( 'Neither the homepage nor the REST API answered normally, before or after.', 'xspeed' )
			: sprintf(
				/* translators: %s: "homepage", "REST API", or both joined by "and". */
				__( 'The %s answered after the change.', 'xspeed' ),
				$list( $ok )
			);
		if ( ! empty( $failing ) && ! empty( $ok ) ) {
			$note .= ' ' . sprintf(
				/* translators: %s: "homepage", "REST API", or both joined by "and". */
				__( 'The %s was already failing before the change, so it was not used to judge it.', 'xspeed' ),
				$list( array_keys( $failing ) )
			);
		}
		return $note;
	}

	/**
	 * Undo the activations this run made, newest first, and return the cause.
	 *
	 * @param string[]  $files   Plugin files this run activated or updated.
	 * @param bool      $network Whether they were network-activated.
	 * @param \WP_Error $cause   The failure being reported.
	 */
	private function rollback( array $files, bool $network, \WP_Error $cause ): \WP_Error {
		$rolled = array();
		foreach ( array_reverse( $files ) as $file ) {
			deactivate_plugins( $file, true, $network );
			$rolled[] = $file;
		}

		$data = array( 'rolled_back' => $rolled );
		if ( 'health_check_failed' === $cause->get_error_code() && ! empty( $rolled ) ) {
			$after                = $this->health_check();
			$data['site_answers'] = ! is_wp_error( $after );
		}

		return $this->with_data( $cause, $data );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Plugins on disk
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Find an installed plugin by slug or file, refusing ones this command never touches.
	 *
	 * @param string $target Slug ("akismet") or file ("akismet/akismet.php").
	 * @return string|\WP_Error Plugin file.
	 */
	public function resolve( string $target ) {
		$target = trim( $target );
		if ( '' === $target || strlen( $target ) > 200 || false !== strpos( $target, '..' )
			|| ! preg_match( '#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+\.php)?$#', $target ) ) {
			return new \WP_Error( 'target_invalid', __( 'Name the plugin by its folder ("akismet") or file ("akismet/akismet.php").', 'xspeed' ) );
		}

		$slug = false !== strpos( $target, '/' ) ? dirname( $target ) : preg_replace( '/\.php$/', '', $target );
		if ( $this->is_self( (string) $slug ) ) {
			return $this->self_error();
		}

		$plugins = (array) get_plugins();
		if ( isset( $plugins[ $target ] ) ) {
			return $target;
		}

		$matches = array();
		foreach ( array_keys( $plugins ) as $file ) {
			$file = (string) $file;
			if ( dirname( $file ) === $target || $file === $target . '.php' ) {
				$matches[] = $file;
			}
		}
		if ( 1 === count( $matches ) ) {
			return $matches[0];
		}
		if ( count( $matches ) > 1 ) {
			return new \WP_Error( 'target_ambiguous', __( 'More than one plugin matches. Name the plugin file instead.', 'xspeed' ), array( 'matches' => $matches ) );
		}

		if ( $this->is_mu_plugin( $target ) ) {
			return new \WP_Error( 'mu_plugin', __( 'Must-use plugins are managed on the server, not with this command.', 'xspeed' ) );
		}

		return new \WP_Error(
			'not_installed',
			sprintf(
				/* translators: %s: plugin slug or file. */
				__( '%s is not installed.', 'xspeed' ),
				$target
			)
		);
	}

	/**
	 * The installed plugin file whose folder is $slug, or null.
	 *
	 * @param string $slug Folder name.
	 */
	private function find_by_slug( string $slug ): ?string {
		foreach ( array_keys( (array) get_plugins() ) as $file ) {
			if ( dirname( (string) $file ) === $slug || (string) $file === $slug . '.php' ) {
				return (string) $file;
			}
		}
		return null;
	}

	/** @param string $target Slug or file. */
	private function is_mu_plugin( string $target ): bool {
		if ( ! function_exists( 'get_mu_plugins' ) ) {
			return false;
		}
		$name = false !== strpos( $target, '/' ) ? basename( $target ) : $target;
		foreach ( array_keys( (array) get_mu_plugins() ) as $file ) {
			$file = (string) $file;
			if ( $file === $name || $file === $name . '.php' ) {
				return true;
			}
		}
		return defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR . '/' . $target );
	}

	/**
	 * Whether a slug is this plugin's own folder. A remote call must never
	 * switch off or delete the plugin it is talking through.
	 *
	 * @param string $slug Folder name.
	 */
	private function is_self( string $slug ): bool {
		$own = defined( 'XSPEED_FILE' ) ? dirname( plugin_basename( XSPEED_FILE ) ) : 'xspeed';
		if ( '.' === $own || '' === $own ) {
			$own = 'xspeed';
		}
		return strtolower( $slug ) === strtolower( $own );
	}

	private function self_error(): \WP_Error {
		return new \WP_Error( 'self_target', __( 'This command does not change the plugin that runs it. Do that in wp-admin.', 'xspeed' ) );
	}

	/**
	 * Plugins named in Requires Plugins that are missing or inactive.
	 *
	 * @param string $file Plugin file.
	 * @return array{missing:string[],inactive:string[]}
	 */
	public function dependency_state( string $file ): array {
		$plugins = (array) get_plugins();
		$header  = (string) ( $plugins[ $file ]['RequiresPlugins'] ?? '' );
		$out     = array(
			'missing'  => array(),
			'inactive' => array(),
		);
		foreach ( explode( ',', $header ) as $slug ) {
			$slug = strtolower( trim( $slug ) );
			if ( '' === $slug || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
				continue;
			}
			$dep = $this->find_by_slug( $slug );
			if ( null === $dep ) {
				$out['missing'][] = $slug;
			} elseif ( ! is_plugin_active( $dep ) && ! is_plugin_active_for_network( $dep ) ) {
				$out['inactive'][] = $slug;
			}
		}
		$out['missing']  = array_values( array_unique( $out['missing'] ) );
		$out['inactive'] = array_values( array_unique( $out['inactive'] ) );
		return $out;
	}

	/**
	 * Install one wordpress.org dependency under the grant already claimed.
	 *
	 * @param string $slug Dependency slug.
	 * @return string|\WP_Error Plugin file.
	 */
	private function install_dependency( string $slug ) {
		if ( $this->is_self( $slug ) ) {
			return $this->self_error();
		}
		$link = $this->wporg_download_link( $slug );
		if ( is_wp_error( $link ) ) {
			return $this->with_data( $link, array( 'dependency' => $slug ) );
		}
		$file = $this->run_install( $link, false, null );
		if ( is_wp_error( $file ) ) {
			return $this->with_data( $this->upgrader_error( $file, 'install_failed' ), array( 'dependency' => $slug ) );
		}
		return $file;
	}

	/**
	 * Activate one file, catching what it throws while it loads.
	 *
	 * @param string $file    Plugin file.
	 * @param bool   $network Network-wide.
	 * @return true|\WP_Error
	 */
	protected function activate_file( string $file, bool $network ) {
		try {
			ob_start();
			$result = activate_plugin( $file, '', $network, false );
		} catch ( \Throwable $e ) {
			$result = new \WP_Error( 'activation_failed', $e->getMessage() );
		} finally {
			ob_end_clean();
		}

		if ( is_wp_error( $result ) ) {
			return new \WP_Error(
				'activation_failed',
				sprintf(
					/* translators: %s: plugin file. */
					__( '%s could not be activated.', 'xspeed' ),
					$file
				),
				array(
					'plugin' => $file,
					'detail' => $result->get_error_code(),
				)
			);
		}
		return true;
	}

	/*
	 * ---------------------------------------------------------------------
	 * WordPress upgrader seams (overridden in tests)
	 * ---------------------------------------------------------------------
	 */

	/** Load the admin files the upgrader and plugin functions live in. */
	protected function load_admin(): void {
		foreach ( array( 'plugin.php', 'file.php', 'misc.php', 'plugin-install.php', 'class-wp-upgrader.php' ) as $name ) {
			$path = ABSPATH . 'wp-admin/includes/' . $name;
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	}

	/**
	 * Ask wordpress.org about a slug.
	 *
	 * @param string $slug Validated slug.
	 * @return object|\WP_Error
	 */
	protected function plugin_information( string $slug ) {
		if ( ! function_exists( 'plugins_api' ) ) {
			return new \WP_Error( 'wporg_unreachable', '', array( 'detail' => 'plugins_api_missing' ) );
		}
		return plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections'    => false,
					'reviews'     => false,
					'banners'     => false,
					'icons'       => false,
					'screenshots' => false,
				),
			)
		);
	}

	/**
	 * Run Plugin_Upgrader::install() quietly.
	 *
	 * The unpacked package is checked in `upgrader_source_selection`, which
	 * runs after the zip is extracted to the upgrade folder and before
	 * anything is copied into wp-content/plugins. A package for the wrong
	 * plugin is refused there, so no other plugin's files are touched.
	 *
	 * @param string      $package   Local file or wordpress.org URL.
	 * @param bool        $overwrite Replace the plugin's folder when it exists (update from a package).
	 * @param string|null $expected  The plugin file the package must contain, for an update.
	 * @return string|\WP_Error The installed plugin file.
	 */
	protected function run_install( string $package, bool $overwrite, ?string $expected = null ) {
		if ( ! class_exists( '\\Plugin_Upgrader' ) || ! class_exists( '\\WP_Ajax_Upgrader_Skin' ) ) {
			return new \WP_Error( 'install_failed', __( 'The WordPress upgrader is not available.', 'xspeed' ) );
		}
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$guard    = $this->source_guard( $expected );
		// After core's own check at 10, which already rejects a package with no plugin in it.
		add_filter( 'upgrader_source_selection', $guard, 20 );
		ob_start();
		try {
			$result = $upgrader->install( $package, array( 'overwrite_package' => $overwrite ) );
		} finally {
			ob_end_clean();
			remove_filter( 'upgrader_source_selection', $guard, 20 );
		}
		return $this->upgrader_outcome( $result, $skin, $upgrader, 'install_failed' );
	}

	/**
	 * The `upgrader_source_selection` callback for one run: passes the
	 * unpacked folder on only when check_package_source() accepts it.
	 *
	 * @param string|null $expected The plugin file an update must replace; null for an install.
	 */
	protected function source_guard( ?string $expected ): \Closure {
		return function ( $source ) use ( $expected ) {
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			$ok = $this->check_package_source( (string) $source, $expected );
			return is_wp_error( $ok ) ? $ok : $source;
		};
	}

	/**
	 * Check an unpacked package before WordPress copies it into place.
	 *
	 * @param string      $source   The package's top folder in the upgrade directory.
	 * @param string|null $expected For an update, the plugin file it must replace; null for an install.
	 * @return true|\WP_Error
	 */
	public function check_package_source( string $source, ?string $expected ) {
		$folder = basename( rtrim( $source, '/\\' ) );
		if ( '' === $folder || '.' === $folder || $this->is_self( $folder ) ) {
			return $this->self_error();
		}

		if ( null === $expected ) {
			// An install never replaces anything. Core refuses an existing
			// folder too, but only after this filter; refusing here keeps
			// the answer the same whatever core does later.
			if ( is_dir( trailingslashit( WP_PLUGIN_DIR ) . $folder ) ) {
				return new \WP_Error(
					'already_installed',
					sprintf(
						/* translators: %s: plugin folder. */
						__( 'The package is for %s, which is already installed. Use update.', 'xspeed' ),
						$folder
					)
				);
			}
			return true;
		}

		$want_dir = dirname( $expected );
		if ( '.' === $want_dir || $folder !== $want_dir || ! is_file( trailingslashit( $source ) . basename( $expected ) ) ) {
			return new \WP_Error(
				'package_plugin_mismatch',
				sprintf(
					/* translators: 1: folder the package contains, 2: plugin file asked for. */
					__( 'The package contains %1$s, not %2$s. Nothing was changed.', 'xspeed' ),
					$folder,
					$expected
				),
				array( 'package_folder' => $folder )
			);
		}
		return true;
	}

	/**
	 * Run Plugin_Upgrader::upgrade() quietly.
	 *
	 * @param string $file Plugin file.
	 * @return string|\WP_Error The plugin file.
	 */
	protected function run_upgrade( string $file ) {
		if ( ! class_exists( '\\Plugin_Upgrader' ) || ! class_exists( '\\WP_Ajax_Upgrader_Skin' ) ) {
			return new \WP_Error( 'update_failed', __( 'The WordPress upgrader is not available.', 'xspeed' ) );
		}
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		// The same check an update from a package gets: the unpacked zip must
		// be this plugin's folder holding this plugin's file, or nothing is
		// copied over it.
		$guard = $this->source_guard( $file );
		add_filter( 'upgrader_source_selection', $guard, 20 );
		ob_start();
		try {
			$result = $upgrader->upgrade( $file );
		} finally {
			ob_end_clean();
			remove_filter( 'upgrader_source_selection', $guard, 20 );
		}
		$outcome = $this->upgrader_outcome( $result, $skin, $upgrader, 'update_failed' );
		return is_wp_error( $outcome ) ? $outcome : $file;
	}

	/**
	 * Delete a plugin's files; its uninstall routine runs first.
	 *
	 * @param string $file Plugin file.
	 * @return true|\WP_Error
	 */
	protected function run_delete( string $file ) {
		ob_start();
		try {
			$result = delete_plugins( array( $file ) );
		} finally {
			ob_end_clean();
		}
		if ( true === $result ) {
			return true;
		}
		return is_wp_error( $result ) ? $result : new \WP_Error( 'delete_failed', __( 'The plugin files could not be deleted.', 'xspeed' ) );
	}

	/**
	 * Read what the upgrader and its skin reported.
	 *
	 * @param mixed  $result   Return of install() or upgrade().
	 * @param object $skin     The skin.
	 * @param object $upgrader The upgrader.
	 * @param string $code     Reason to report a plain false with.
	 * @return string|\WP_Error Plugin file.
	 */
	private function upgrader_outcome( $result, $skin, $upgrader, string $code ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$errors = method_exists( $skin, 'get_errors' ) ? $skin->get_errors() : null;
		if ( $errors instanceof \WP_Error && method_exists( $errors, 'has_errors' ) && $errors->has_errors() ) {
			return $errors;
		}
		if ( true !== $result ) {
			return new \WP_Error( $code, __( 'WordPress could not finish the change.', 'xspeed' ) );
		}
		$file = (string) $upgrader->plugin_info();
		return '' === $file ? new \WP_Error( $code, __( 'The package did not contain a plugin.', 'xspeed' ) ) : $file;
	}

	/**
	 * Map an upgrader error onto this command's reasons.
	 *
	 * @param \WP_Error $error From the upgrader.
	 * @param string    $code  Reason for anything without a closer match.
	 */
	private function upgrader_error( \WP_Error $error, string $code ): \WP_Error {
		$detail = (string) $error->get_error_code();
		if ( 'folder_exists' === $detail ) {
			return new \WP_Error( 'already_installed', __( 'A plugin with that folder is already installed. Use update.', 'xspeed' ) );
		}
		if ( in_array( $detail, array( 'fs_unavailable', 'fs_error', 'no_credentials', 'fs_no_plugins_dir' ), true ) ) {
			return new \WP_Error( 'filesystem_not_writable', __( 'WordPress could not write to the plugins folder.', 'xspeed' ), array( 'detail' => $detail ) );
		}
		if ( in_array( $detail, self::OWN_REASONS, true ) ) {
			return $error;
		}
		return new \WP_Error( $code, $error->get_error_message(), array( 'detail' => $detail ) );
	}

	/** Reasons this class reports itself, passed through unchanged. */
	private const OWN_REASONS = array( 'install_failed', 'update_failed', 'delete_failed', 'slug_not_found', 'wporg_unreachable', 'package_plugin_mismatch', 'already_installed', 'self_target' );

	/**
	 * The same error with more data merged in.
	 *
	 * @param \WP_Error            $error Error to extend.
	 * @param array<string, mixed> $data  Extra keys.
	 */
	private function with_data( \WP_Error $error, array $data ): \WP_Error {
		$existing = $error->get_error_data();
		return new \WP_Error(
			$error->get_error_code(),
			$error->get_error_message(),
			array_merge( is_array( $existing ) ? $existing : array(), $data )
		);
	}
}
