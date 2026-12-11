<?php
/**
 * Module registry — discovers, boots, and indexes all Modules (Free + Pro).
 *
 * Lifecycle:
 *   plugins_loaded(10)  → Free modules register themselves via
 *                          xspeed_register_modules action
 *   plugins_loaded(20)  → Pro modules register (xspeed-pro hooks later)
 *   plugins_loaded(30)  → Registry resolves dependencies, runs migrations,
 *                          calls boot() on each available module in topo order
 *
 * No call site references concrete module classes directly. Inter-module
 * lookups go through Module_Registry::get($slug). This is the architectural
 * constraint that makes Pro↔Free portability cheap (see IMPLEMENTATION.md
 * §1.3).
 *
 * @package XSpeed
 */

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Module_Registry {

	/**
	 * Registered modules by slug, in registration order. An entry is the
	 * module, or its class name until something first needs the instance
	 * (register_class()).
	 *
	 * @var array<string,Module|string>
	 */
	private static $modules = array();

	/**
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Hooks that make a deferred module boot, by slug. See defer().
	 *
	 * @var array<string,string[]>
	 */
	private static $defer_hooks = array();

	/**
	 * The settings that keep a deferred module waiting past `init`, by slug.
	 * See defer().
	 *
	 * @var array<string,array{fields:array<string,mixed>,migrated:string,row:bool}>
	 */
	private static $defer_off = array();

	/**
	 * Actions a module's boot() may hook that have already run by the time
	 * a deferred module boots. Their callbacks it adds then are called at
	 * once, as they would have been had it booted with the rest.
	 */
	private const LIFECYCLE_HOOKS = array( 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded' );

	/**
	 * Modules whose boot waits for one of their hooks, by slug, each with
	 * the callbacks put on those hooks. See boot_all().
	 *
	 * @var array<string,array<string,callable>>
	 */
	private static $deferred = array();

	/**
	 * Register a Module instance. Idempotent on slug — re-registration is
	 * a programming error and triggers a doing_it_wrong notice.
	 */
	public static function register( Module $module ): void {
		$slug = $module->slug();
		if ( '' === $slug ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Module is missing a SLUG constant.', 'xspeed' ), 'xspeed 1.1.0' );
			return;
		}
		if ( isset( self::$modules[ $slug ] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Module "%s" already registered.', $slug ) ), 'xspeed 1.1.0' );
			return;
		}
		self::$modules[ $slug ] = $module;
	}

	/**
	 * Register a module by class name, built the first time something asks
	 * for it.
	 *
	 * Registering an instance loads the module's file on every request, a
	 * page view included, even when the module never boots on it (#1180).
	 * The slug is passed in because reading the class's SLUG would load it;
	 * the instance must report the same slug.
	 *
	 * @param string $slug  The module's SLUG.
	 * @param string $class A Module subclass with a constructor that takes no
	 *                      arguments.
	 */
	public static function register_class( string $slug, string $class ): void {
		if ( '' === $slug ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Module is missing a SLUG constant.', 'xspeed' ), 'xspeed 1.1.0' );
			return;
		}
		if ( isset( self::$modules[ $slug ] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Module "%s" already registered.', $slug ) ), 'xspeed 1.1.0' );
			return;
		}
		self::$modules[ $slug ] = $class;
	}

	/**
	 * Let a page view boot this module only when one of $hooks runs.
	 *
	 * For a module whose boot() hooks only what a page view never runs:
	 * admin screens, REST, cron, option writes. On a page view boot_all()
	 * puts a callback on each of $hooks at PHP_INT_MIN instead of booting
	 * it, and the first of them to run boots the module; the callbacks its
	 * boot() adds at a later priority of the same hook run in that same
	 * call. Anything that asks the registry for the module boots it too.
	 * Every other request boots it with the rest. $hooks must hold every
	 * hook boot() and its REST routes can add, apart from the actions in
	 * LIFECYCLE_HOOKS (DeferredModuleHooksTest).
	 *
	 * With $off, the module also boots on `init` unless every field in
	 * $off['fields'] reads empty then (Settings_Manager::
	 * declared_fields_empty()). That is for a module that hooks `init` to
	 * check whether its feature is on: switched off, it adds nothing a page
	 * view runs, so it waits for $hooks like any other. A key in
	 * $off['stored'] that the stored row holds on boots it too.
	 *
	 * @param string                                                     $slug  Module slug.
	 * @param string[]                                                   $hooks Hook names.
	 * @param array{fields?:array<string,mixed>,migrated?:string,row?:bool,stored?:string[]} $off  See above.
	 */
	public static function defer( string $slug, array $hooks, array $off = array() ): void {
		self::$defer_hooks[ $slug ] = array_values( array_unique( array_merge( array( 'rest_api_init' ), $hooks ) ) );
		if ( isset( $off['fields'] ) ) {
			self::$defer_off[ $slug ] = array(
				'fields'   => (array) $off['fields'],
				'migrated' => (string) ( $off['migrated'] ?? '' ),
				'row'      => ! empty( $off['row'] ),
				'stored'   => array_values( (array) ( $off['stored'] ?? array() ) ),
			);
		} else {
			unset( self::$defer_off[ $slug ] );
		}
	}

	public static function get( string $slug ): ?Module {
		if ( ! isset( self::$modules[ $slug ] ) ) {
			return null;
		}
		if ( isset( self::$deferred[ $slug ] ) ) {
			self::boot_deferred( $slug );
		}
		return self::instance( $slug );
	}

	public static function has( string $slug ): bool {
		return isset( self::$modules[ $slug ] );
	}

	/**
	 * Slugs of every registered module, in registration order, without
	 * building any of them.
	 *
	 * @return string[]
	 */
	public static function slugs(): array {
		return array_keys( self::$modules );
	}

	/**
	 * Is the module registered AND available on this install (tier check)?
	 * Anything answering false is treated as "doesn't exist" by REST + UI.
	 */
	public static function is_available( string $slug ): bool {
		$m = self::instance( $slug );
		return $m && Tier_Registry::is_available( $m );
	}

	/**
	 * @return array<string,Module>
	 */
	public static function all(): array {
		foreach ( array_keys( self::$deferred ) as $slug ) {
			self::boot_deferred( $slug );
		}
		$out = array();
		foreach ( array_keys( self::$modules ) as $slug ) {
			$module = self::instance( $slug );
			if ( $module ) {
				$out[ $slug ] = $module;
			}
		}
		return $out;
	}

	/**
	 * @return array<string,Module>
	 */
	public static function available(): array {
		return array_filter(
			self::all(),
			static function ( Module $m ) {
				return Tier_Registry::is_available( $m );
			}
		);
	}

	/**
	 * @param string $tier Module::TIER_FREE or Module::TIER_PRO
	 * @return array<string,Module>
	 */
	public static function list_by_tier( string $tier ): array {
		return array_filter(
			self::all(),
			static function ( Module $m ) use ( $tier ) {
				return Tier_Registry::tier_of( $m ) === $tier;
			}
		);
	}

	/**
	 * Boot all available modules in dependency order. Called once during
	 * plugins_loaded. Calling twice is a no-op (guarded).
	 *
	 * Modules whose declared dependencies are missing or unavailable are
	 * SKIPPED with a debug-log notice — they never boot, REST callers see
	 * 404. We do not crash the site over a missing dep.
	 *
	 * On a page view a module registered by class name with defer() hooks
	 * waits for one of them instead (#1180).
	 */
	public static function boot_all(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		$page_view = self::is_page_view();
		$now       = array();
		foreach ( self::$modules as $slug => $entry ) {
			if ( $page_view && is_string( $entry ) && isset( self::$defer_hooks[ $slug ] ) ) {
				self::wait_for_hooks( $slug );
				continue;
			}
			$module = self::instance( $slug );
			if ( $module && Tier_Registry::is_available( $module ) ) {
				$now[ $slug ] = $module;
			}
		}

		foreach ( self::topological_sort( $now ) as $module ) {
			self::boot_module( $module );
		}
	}

	/**
	 * Boot one module: its dependencies checked, its settings migrated, its
	 * hooks, REST routes and CLI commands registered.
	 */
	private static function boot_module( Module $module ): void {
		foreach ( $module->dependencies() as $dep_slug ) {
			if ( ! self::is_available( $dep_slug ) ) {
				self::log( sprintf( 'Module "%s" skipped: missing dependency "%s".', $module->slug(), $dep_slug ) );
				return;
			}
		}

		// Run schema migrations for the stored version → current version.
		Settings_Manager::run_migrations( $module );

		$module->boot();

		// Register REST routes + CLI commands declared by the module. The
		// routes are read on rest_api_init, as Rest_Manager::register_module()
		// hooks them; hooked here so a page view does not load that class.
		add_action(
			'rest_api_init',
			static function () use ( $module ) {
				Rest_Manager::register_routes( $module );
			}
		);
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli_Manager::register_module( $module );
		}
	}

	/**
	 * The module registered under $slug, built from its class name the
	 * first time. Never boots it.
	 */
	private static function instance( string $slug ): ?Module {
		$entry = self::$modules[ $slug ] ?? null;
		if ( ! is_string( $entry ) ) {
			return $entry;
		}
		$module = new $entry();
		if ( ! $module instanceof Module || $module->slug() !== $slug ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Module class "%s" is not the module registered as "%s".', $entry, $slug ) ), 'xspeed 1.5.2' );
			unset( self::$modules[ $slug ] );
			return null;
		}
		self::$modules[ $slug ] = $module;
		return $module;
	}

	/**
	 * Hook the callbacks that boot a deferred module when one of its hooks
	 * runs. Each passes its first argument through, so on a filter it
	 * changes nothing.
	 */
	private static function wait_for_hooks( string $slug ): void {
		$callbacks = array();
		foreach ( self::$defer_hooks[ $slug ] as $hook ) {
			$callbacks[ $hook ] = static function ( $value = null ) use ( $slug ) {
				self::boot_deferred( $slug );
				return $value;
			};
			add_filter( $hook, $callbacks[ $hook ], PHP_INT_MIN, 1 );
		}
		if ( isset( self::$defer_off[ $slug ] ) && ! isset( $callbacks['init'] ) ) {
			$off                 = self::$defer_off[ $slug ];
			$callbacks['init']   = static function () use ( $slug, $off ): void {
				if ( ! Settings_Manager::declared_fields_empty( $slug, $off['fields'], $off['migrated'], $off['row'], $off['stored'] ) ) {
					self::boot_deferred( $slug );
				}
			};
			add_action( 'init', $callbacks['init'], PHP_INT_MIN, 0 );
		}
		self::$deferred[ $slug ] = $callbacks;
	}

	/**
	 * Boot a module that was waiting for one of its hooks, once.
	 */
	private static function boot_deferred( string $slug ): void {
		$callbacks = self::$deferred[ $slug ] ?? null;
		if ( null === $callbacks ) {
			return;
		}
		unset( self::$deferred[ $slug ] );
		$module = self::instance( $slug );
		if ( $module && Tier_Registry::is_available( $module ) ) {
			$before = self::lifecycle_callback_ids();
			self::boot_module( $module );
			self::run_missed_lifecycle( $before );
		}
		// Only now, with the module's own callbacks in place. WordPress
		// empties the running list of a hook whose last callback is
		// removed, and a callback added after that is skipped for the rest
		// of that call: the deferring callback was often the only one on
		// its hook, so the module's filter missed its first run (#1183).
		foreach ( $callbacks as $hook => $callback ) {
			remove_filter( $hook, $callback, PHP_INT_MIN );
		}
	}

	/**
	 * Ids of the callbacks on each LIFECYCLE_HOOKS action.
	 *
	 * @return array<string,array<string,true>>
	 */
	private static function lifecycle_callback_ids(): array {
		global $wp_filter;
		$ids = array();
		foreach ( self::LIFECYCLE_HOOKS as $hook ) {
			$ids[ $hook ] = array();
			$wp_hook      = $wp_filter[ $hook ] ?? null;
			if ( ! $wp_hook instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $wp_hook->callbacks as $callbacks ) {
				foreach ( array_keys( $callbacks ) as $id ) {
					$ids[ $hook ][ $id ] = true;
				}
			}
		}
		return $ids;
	}

	/**
	 * Call the callbacks a late boot added to an action that has already run
	 * past their priority, so the module ends up as booting with the rest
	 * would have left it.
	 *
	 * @param array<string,array<string,true>> $before lifecycle_callback_ids() before the boot.
	 */
	private static function run_missed_lifecycle( array $before ): void {
		global $wp_filter;
		foreach ( self::LIFECYCLE_HOOKS as $hook ) {
			$wp_hook = $wp_filter[ $hook ] ?? null;
			if ( ! $wp_hook instanceof \WP_Hook || ! did_action( $hook ) ) {
				continue;
			}
			// Mid-dispatch, a callback at a later priority still runs.
			$reached = doing_action( $hook ) ? $wp_hook->current_priority() : PHP_INT_MAX;
			if ( false === $reached ) {
				$reached = PHP_INT_MAX;
			}
			$missed = array();
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				if ( $priority > $reached ) {
					continue;
				}
				foreach ( $callbacks as $id => $callback ) {
					if ( ! isset( $before[ $hook ][ $id ] ) ) {
						$missed[ $priority ][] = $callback['function'];
					}
				}
			}
			ksort( $missed );
			foreach ( $missed as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					call_user_func( $callback );
				}
			}
		}
	}

	/**
	 * Whether this request looks like a page view: not wp-admin, AJAX, cron,
	 * WP-CLI or XML-RPC. A REST request looks like one this early, which is
	 * why every deferred module also waits for `rest_api_init`.
	 */
	private static function is_page_view(): bool {
		if ( ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'DOING_AJAX' ) && DOING_AJAX )
			|| ( defined( 'DOING_CRON' ) && DOING_CRON )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ! function_exists( 'is_admin' )
		) {
			return false;
		}
		return ! is_admin();
	}

	/**
	 * Activation hook propagator — calls activate() on every registered
	 * module. Plugin::activate() fills the registry first via
	 * Plugin::ensure_modules_registered(); plugins_loaded has already fired
	 * by the time activate_plugin() includes the plugin, so nothing else
	 * would. Pro modules run their own activation via the xspeed-pro main
	 * file.
	 */
	public static function activate_all(): void {
		foreach ( self::all() as $module ) {
			if ( Tier_Registry::is_available( $module ) ) {
				$module->activate();
			}
		}
	}

	public static function deactivate_all(): void {
		foreach ( self::all() as $module ) {
			if ( Tier_Registry::is_available( $module ) ) {
				$module->deactivate();
			}
		}
	}

	/**
	 * Kahn's algorithm — deterministic topological sort. Modules with no
	 * remaining deps go first; cycles produce a doing_it_wrong notice and
	 * are returned in arbitrary order so the site still boots.
	 *
	 * @param array<string,Module> $modules
	 * @return Module[]
	 */
	private static function topological_sort( array $modules ): array {
		$in_degree = array();
		$adj       = array();

		foreach ( $modules as $slug => $module ) {
			$in_degree[ $slug ] = 0;
			$adj[ $slug ]       = array();
		}
		foreach ( $modules as $slug => $module ) {
			foreach ( $module->dependencies() as $dep ) {
				if ( ! isset( $modules[ $dep ] ) ) {
					continue; // missing-dep modules are caught in boot_all().
				}
				$adj[ $dep ][]        = $slug;
				$in_degree[ $slug ]   = ( $in_degree[ $slug ] ?? 0 ) + 1;
			}
		}

		$queue  = array();
		foreach ( $in_degree as $slug => $deg ) {
			if ( 0 === $deg ) {
				$queue[] = $slug;
			}
		}

		$ordered = array();
		while ( $queue ) {
			$slug      = array_shift( $queue );
			$ordered[] = $modules[ $slug ];
			foreach ( $adj[ $slug ] as $next ) {
				if ( --$in_degree[ $next ] === 0 ) {
					$queue[] = $next;
				}
			}
		}

		if ( count( $ordered ) !== count( $modules ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Circular module dependency detected; boot order is undefined for the offending modules.', 'xspeed' ), 'xspeed 1.1.0' );
			// Append any modules left out (in cycle) so they still get a chance.
			foreach ( $modules as $slug => $module ) {
				if ( ! in_array( $module, $ordered, true ) ) {
					$ordered[] = $module;
				}
			}
		}

		return $ordered;
	}

	private static function log( string $msg ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[xspeed] ' . $msg );
		}
	}
}
